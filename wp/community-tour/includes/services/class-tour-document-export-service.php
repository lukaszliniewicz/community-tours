<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-lookup-service.php';
require_once __DIR__ . '/class-media-storage.php';

/**
 * Owns bounded text/PDF tour export and protected image embedding.
 */
class Community_Tour_Tour_Document_Export_Service {
    private const MAX_PDF_STOPS = 200;
    private const MAX_TEXT_EXPORT_STOPS = 500;
    private const MAX_PDF_SOURCE_TEXT_BYTES = 2 * 1024 * 1024;
    private const MAX_TEXT_EXPORT_BYTES = 4 * 1024 * 1024;
    private const MAX_PDF_HTML_BYTES = 12 * 1024 * 1024;
    private const MAX_PDF_REMOTE_IMAGE_BYTES = 4 * 1024 * 1024;
    private const MAX_PDF_EMBEDDED_IMAGE_BYTES = 6 * 1024 * 1024;
    /** Dompdf leaves out larger background pictures without a word. */
    private const MAX_ENCODED_IMAGE_BYTES = 400 * 1024;
    private const LONG_STOP_CHARACTERS = 1200;
    /** Dompdf's own fonts hold Latin text only. */
    private const PDF_FONT = '"DejaVu Sans", sans-serif';
    private const MAX_PDF_REMOTE_IMAGES = 20;
    private const MAX_PDF_REMOTE_FETCH_SECONDS = 20;
    private const MAX_IMAGE_URLS_PER_LIST = 20;
    private const MAX_IMAGE_PIXELS = 40000000;
    private const COVER_IMAGE_PIXELS = 1200;
    private const CARD_IMAGE_PIXELS = 600;

    private $tour_service;
    private $lookup_service;
    private $pdf_image_cache = array();
    private $pdf_embedded_image_bytes = 0;
    private $pdf_remote_fetch_count = 0;
    private $pdf_remote_fetch_deadline = 0.0;

    public function __construct( $tour_service ) {
        $this->tour_service = $tour_service;
        $this->lookup_service = new Community_Tour_Media_Lookup_Service();
    }

    public function export_tour_document( $request, $access_resolver ) {
        $tour_id = (int) $request['id'];
        $format = $request->get_param('format') === 'pdf' ? 'pdf' : 'text';
        $mode = $request->get_param('mode') === 'compact' ? 'compact' : 'visual';
        $rate_limit = community_tour_rate_limit_request(
            'tour_document_export_' . $format,
            'pdf' === $format ? 2 : 10,
            10 * MINUTE_IN_SECONDS
        );
        if ( is_wp_error( $rate_limit ) ) {
            return $rate_limit;
        }
        $site_limit = community_tour_rate_limit_identity(
            'tour_document_export_' . $format . '_site',
            'site:' . home_url( '/' ),
            'pdf' === $format ? 20 : 100,
            10 * MINUTE_IN_SECONDS
        );
        if ( is_wp_error( $site_limit ) ) {
            return $site_limit;
        }
        
        $tour = $this->tour_service->get_tour( $tour_id );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = call_user_func( $access_resolver, $tour, $request );
        if ( ! $access['can_view'] ) {
            $err_msg = is_user_logged_in() ? __( 'This tour is private and you do not have the required permissions to view it.', 'community-tour' ) : __( 'This tour is private. Please log in to gain access.', 'community-tour' );
            return new WP_Error( 'forbidden', $err_msg, array( 'status' => 403 ) );
        }

        global $wpdb;
        $stop_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}ct_tour_stops WHERE tour_id = %d",
                $tour_id
            )
        );
        $stop_limit = 'pdf' === $format ? self::MAX_PDF_STOPS : self::MAX_TEXT_EXPORT_STOPS;
        if ( $stop_count > $stop_limit ) {
            return new WP_Error( 'export_too_large', __( 'This tour contains too many stops to export safely.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $itinerary = $this->tour_service->get_tour_itinerary( $tour_id );
        if ( is_wp_error( $itinerary ) ) {
            return $itinerary;
        }
        $source_bytes = $this->get_export_source_text_bytes( $tour, $itinerary );
        $source_limit = 'pdf' === $format ? self::MAX_PDF_SOURCE_TEXT_BYTES : self::MAX_TEXT_EXPORT_BYTES;
        if ( $source_bytes > $source_limit ) {
            return new WP_Error( 'export_too_large', __( 'This tour contains too much text to export safely.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $this->pdf_image_cache = array();
        $this->pdf_embedded_image_bytes = 0;
        $this->pdf_remote_fetch_count = 0;
        $this->pdf_remote_fetch_deadline = microtime( true ) + self::MAX_PDF_REMOTE_FETCH_SECONDS;

        if ( $format === 'text' ) {
            $document = $this->build_text_export( $tour, $itinerary );
        } else {
            $document = $this->build_pdf_export( $tour, $itinerary, $mode );
        }
        if ( is_wp_error( $document ) ) {
            return $document;
        }

        $name = sanitize_title( $tour['name'] );
        $name = '' === $name || str_contains( $name, '%' ) ? 'tour-' . $tour_id : $name;
        header( 'Content-Type: ' . ( 'text' === $format ? 'text/plain; charset=utf-8' : 'application/pdf' ) );
        header( 'Content-Disposition: attachment; filename="' . $name . '-itinerary.' . ( 'text' === $format ? 'txt' : 'pdf' ) . '"' );
        header( 'Cache-Control: private, no-store, max-age=0' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a text or PDF download, not HTML
        echo $document;
        exit;
    }

    private function get_export_source_text_bytes( $tour, $itinerary ) {
        $bytes = strlen( (string) ( $tour['name'] ?? '' ) )
            + strlen( (string) ( $tour['description'] ?? '' ) );

        foreach ( (array) $itinerary as $day ) {
            foreach ( array( 'title', 'date_string', 'description' ) as $field ) {
                $bytes += strlen( (string) ( $day[ $field ] ?? '' ) );
            }
            foreach ( (array) ( $day['stops'] ?? array() ) as $stop ) {
                foreach ( array( 'marker_label', 'title', 'location', 'desc', 'start_time', 'end_time', 'time_string' ) as $field ) {
                    $bytes += strlen( (string) ( $stop[ $field ] ?? '' ) );
                }
                $bytes += strlen( wp_json_encode( array( $stop['transit_to_next'] ?? '', $stop['content_sections'] ?? '', $stop['documents'] ?? '' ) ) );
            }
        }

        return $bytes;
    }

    private function build_text_export( $tour, $itinerary ) {
        /* translators: %s: name of the tour, in capitals */
        $text = sprintf( __( 'TOUR ITINERARY: %s', 'community-tour' ), mb_strtoupper( $tour['name'] ) ) . "\n";
        $text .= "====================================================\n\n";

        if ( ! empty( $tour['description'] ) ) {
            $text .= self::plain_text( $tour['description'] ) . "\n\n";
        }

        foreach ( $itinerary as $day ) {
            $text .= "----------------------------------------------------\n";
            $title = ! empty( $day['date_string'] ) ? $day['date_string'] . ' | ' . $day['title'] : $day['title'];
            /* translators: 1: number of the day, 2: its title, in capitals */
            $text .= sprintf( __( 'DAY %1$s: %2$s', 'community-tour' ), $day['day_number'], mb_strtoupper( $title ) ) . "\n";
            $text .= "----------------------------------------------------\n\n";
            if ( ! empty( $day['description'] ) ) {
                $text .= self::plain_text( $day['description'] ) . "\n\n";
            }

            foreach ( $day['stops'] as $stop ) {
                /* translators: 1: number of the stop, 2: its title */
                $text .= sprintf( __( '[Stop %1$s] %2$s', 'community-tour' ), $stop['marker_label'], $stop['title'] ) . "\n";
                $time = self::format_time( $stop );
                if ( $time ) {
                    /* translators: %s: time, or start and end time */
                    $text .= sprintf( __( 'Time: %s', 'community-tour' ), $time ) . "\n";
                }
                if ( ! empty( $stop['location'] ) ) {
                    /* translators: %s: name of a place */
                    $text .= sprintf( __( 'Location: %s', 'community-tour' ), $stop['location'] ) . "\n";
                }
                if ( ! empty( $stop['desc'] ) ) {
                    $text .= __( 'Description:', 'community-tour' ) . "\n" . self::plain_text( $stop['desc'] ) . "\n";
                }
                foreach ( (array) ( $stop['content_sections'] ?? array() ) as $section ) {
                    $text .= "\n" . ( $section['title'] ?? '' ) . "\n" . self::plain_text( $section['content'] ?? '' ) . "\n";
                }
                foreach ( $this->visible_documents( $stop ) as $document ) {
                    /* translators: 1: title of the document, 2: its web address */
                    $text .= sprintf( __( 'Document: %1$s %2$s', 'community-tour' ), $document['title'], $document['url'] ) . "\n";
                }
                $transport = $this->format_transport( $stop );
                if ( $transport ) {
                    $text .= "\n" . __( '>> TRAVEL TO NEXT STOP >>', 'community-tour' ) . "\n";
                    /* translators: %s: how to travel, for example "Bus (20 min)" */
                    $text .= sprintf( __( 'Mode: %s', 'community-tour' ), $transport['summary'] ) . "\n";
                    if ( '' !== $transport['notes'] ) {
                        /* translators: %s: notes on how to travel */
                        $text .= sprintf( __( 'Notes: %s', 'community-tour' ), $transport['notes'] ) . "\n";
                    }
                }

                $text .= "\n";
            }
        }

        return strlen( $text ) > self::MAX_TEXT_EXPORT_BYTES
            ? new WP_Error( 'export_too_large', __( 'This tour contains too much text to export safely.', 'community-tour' ), array( 'status' => 413 ) )
            : $text;
    }

    public static function plain_text( $html ) {
        $text = preg_replace( '#<br\s*/?>|</(?:p|li|h[1-6]|blockquote|div)>#i', "\n", (string) $html );
        $text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

        return trim( preg_replace( "/\n{3,}/", "\n\n", str_replace( "\u{00A0}", ' ', $text ) ) );
    }

    /** See formatStopTime() in tourUtils.js. */
    public static function format_time( $stop ) {
        $time = implode( ' - ', array_unique( array_filter( array( $stop['start_time'] ?? '', $stop['end_time'] ?? '' ) ) ) );
        // Many stops have the same time in the words again.
        if ( empty( $stop['time_string'] ) || trim( $stop['time_string'] ) === $time ) {
            return $time;
        }

        return $time ? "{$time} ({$stop['time_string']})" : $stop['time_string'];
    }

    /**
     * @return array{summary: string, notes: string}|null
     */
    private function format_transport( $stop ) {
        $transport = $stop['transit_to_next'] ?? array();
        if ( ! is_array( $transport ) || empty( $transport['enabled'] ) ) {
            return null;
        }
        $details = array_filter( array( $transport['duration'] ?? '', $transport['provider'] ?? '', $transport['identifier'] ?? '' ) );

        return array(
            'summary' => self::transport_name( (string) ( $transport['mode'] ?? '' ) ) . ( $details ? ' (' . implode( ' - ', $details ) . ')' : '' ),
            'notes'   => (string) ( $transport['notes'] ?? '' ),
        );
    }

    private static function transport_name( $mode ) {
        switch ( $mode ) {
            case '':
                return __( 'Travel', 'community-tour' );
            case 'walk':
                return __( 'Walk', 'community-tour' );
            case 'taxi':
                return __( 'Taxi', 'community-tour' );
            case 'bus':
                return __( 'Bus', 'community-tour' );
            case 'train':
                return __( 'Train', 'community-tour' );
            case 'subway':
                return __( 'Subway', 'community-tour' );
            case 'tram':
                return __( 'Tram', 'community-tour' );
            case 'ferry':
                return __( 'Ferry', 'community-tour' );
            case 'flight':
                return __( 'Flight', 'community-tour' );
            case 'car':
                return __( 'Car', 'community-tour' );
            case 'other':
                return __( 'Other', 'community-tour' );
            default:
                return ucfirst( $mode );
        }
    }

    private function visible_documents( $stop ) {
        return array_filter(
            (array) ( $stop['documents'] ?? array() ),
            static fn( $document ) => ! empty( $document['url'] ) && ( 'public' === ( $document['visibility'] ?? 'public' ) || is_user_logged_in() )
        );
    }

    private function build_pdf_export( $tour, $itinerary, $mode ) {
        if ( ! class_exists( 'Dompdf\Dompdf' ) ) {
            return new WP_Error( 'pdf_not_available', __( 'PDF export is not set up on this site. Please tell the site administrator that the PHP packages of Community Tours are missing.', 'community-tour' ), array( 'status' => 500 ) );
        }

        $html = 'compact' === $mode
            ? $this->build_compact_pdf_html( $tour, $itinerary )
            : $this->build_visual_pdf_html( $tour, $itinerary );
        if ( strlen( $html ) > self::MAX_PDF_HTML_BYTES ) {
            return new WP_Error( 'export_too_large', __( 'This tour is too large for a PDF. Please use the text export instead.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $dompdf = new Dompdf\Dompdf();
        $options = $dompdf->getOptions();
        $options->set( 'isRemoteEnabled', false );
        $dompdf->setOptions( $options );

        $dompdf->loadHtml( $html );
        $dompdf->setPaper( 'A4', 'portrait' );
        $dompdf->render();

        return $dompdf->output();
    }

    private function build_compact_pdf_html( $tour, $itinerary ) {
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>';
        $html .= '@page { margin: 10mm; } ';
        $html .= 'body { font-family: ' . self::PDF_FONT . '; color: #000; line-height: 1.2; font-size: 10px; } ';
        $html .= 'h1 { color: #000; text-align: left; border-bottom: 1px solid #000; padding-bottom: 5px; margin-bottom: 10px; font-size: 16px; } ';
        $html .= 'h2 { color: #000; background-color: #f1f5f9; padding: 5px; margin-top: 15px; border-left: 3px solid #000; font-size: 13px; } ';
        $html .= '.stop { margin-bottom: 10px; padding-bottom: 10px; border-bottom: 1px dashed #ccc; page-break-inside: avoid; } ';
        $html .= '.stop-long { page-break-inside: auto; } ';
        $html .= '.stop-header { font-weight: bold; font-size: 11px; margin-bottom: 2px; } ';
        $html .= '.stop-meta { font-size: 9px; color: #444; margin-bottom: 4px; } ';
        $html .= '.desc { margin-bottom: 4px; font-size: 10px; } ';
        $html .= '.transit { margin-top: 5px; margin-bottom: 5px; padding: 4px; background-color: #f8f8f8; border: 1px solid #ddd; font-size: 9px; } ';
        $html .= '.transit strong { color: #000; } ';
        $html .= 'p { margin: 0 0 8px 0; } ';
        $html .= 'ul, ol { margin: 0 0 8px 0; padding-left: 20px; } ';
        $html .= '</style></head><body>';

        $html .= '<h1>' . esc_html( $tour['name'] ) . '</h1>';

        if ( ! empty( $tour['description'] ) ) {
            $html .= '<div class="desc">' . wp_kses_post( $tour['description'] ) . '</div>';
        }

        foreach ( $itinerary as $day ) {
            $title = ! empty( $day['date_string'] ) ? $day['date_string'] . ' | ' . $day['title'] : $day['title'];
            /* translators: 1: number of the day, 2: its title */
            $html .= '<h2>' . esc_html( sprintf( __( 'Day %1$s: %2$s', 'community-tour' ), $day['day_number'], $title ) ) . '</h2>';
            if ( ! empty( $day['description'] ) ) {
                $html .= '<div class="desc">' . wp_kses_post( $day['description'] ) . '</div>';
            }

            $pair = array();
            foreach ( $day['stops'] as $stop ) {
                $stop_html = $this->generate_stop_html( $stop, 'compact' );
                // A table cell cannot continue on the next page, so a long stop gets the full width.
                if ( mb_strlen( wp_strip_all_tags( $stop_html ) ) > self::LONG_STOP_CHARACTERS ) {
                    $html .= $this->render_compact_row( $pair ) . '<div class="stop stop-long">' . $stop_html . '</div>';
                    $pair = array();
                    continue;
                }
                $pair[] = $stop_html;
                if ( 2 === count( $pair ) ) {
                    $html .= $this->render_compact_row( $pair );
                    $pair = array();
                }
            }
            $html .= $this->render_compact_row( $pair );
        }

        $html .= '</body></html>';

        return $html;
    }

    private function render_compact_row( $stops ) {
        if ( empty( $stops ) ) {
            return '';
        }

        return '<table width="100%" cellpadding="0" cellspacing="0" style="table-layout: fixed;"><tr>'
            . '<td width="50%" valign="top" style="padding-right: 10px;"><div class="stop">' . $stops[0] . '</div></td>'
            . '<td width="50%" valign="top" style="padding-left: 10px;">' . ( isset( $stops[1] ) ? '<div class="stop">' . $stops[1] . '</div>' : '' ) . '</td>'
            . '</tr></table>';
    }

    private function build_visual_pdf_html( $tour, $itinerary ) {
        $total_stops = 0;
        foreach ( $itinerary as $day ) {
            $total_stops += count( $day['stops'] );
        }

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>';
        $html .= '@page { margin: 10mm 10mm 12mm; } ';
        $html .= 'body { font-family: ' . self::PDF_FONT . '; color: #172033; line-height: 1.45; font-size: 10px; margin: 0; background: #eef3f8; } ';
        $html .= 'p { margin: 0 0 6px 0; } ';
        $html .= 'table { border-collapse: separate; border-spacing: 0; } ';
        $html .= '.page-break { page-break-after: always; break-after: page; } ';
        $html .= '.tour-cover { width: 100%; height: 263mm; border-radius: 10px; overflow: hidden; background-color: #0f172a; background-position: center center; background-repeat: no-repeat; background-size: cover; } ';
        $html .= '.tour-cover-cell { padding: 16mm 14mm 14mm; vertical-align: bottom; background-color: rgba(15, 23, 42, 0.44); } ';
        $html .= '.cover-panel { background-color: rgba(15, 23, 42, 0.68); padding: 10mm 9mm 8mm; border: 1px solid rgba(255, 255, 255, 0.16); } ';
        $html .= '.cover-kicker { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1.6px; color: #cbd5f5; margin-bottom: 5mm; } ';
        $html .= '.cover-title { font-size: 28px; line-height: 1.08; font-weight: bold; color: #ffffff; margin-bottom: 4mm; } ';
        $html .= '.cover-meta { font-size: 9px; color: #cbd5e1; margin-bottom: 6mm; } ';
        $html .= '.cover-description { font-size: 11px; line-height: 1.55; color: #e2e8f0; margin-bottom: 7mm; } ';
        $html .= '.cover-stats { width: 100%; } ';
        $html .= '.cover-stat-cell { width: 33.33%; vertical-align: top; } ';
        $html .= '.cover-stat-box { background-color: #ffffff; border-top: 3px solid #f59e0b; padding: 4mm 4.5mm; margin-right: 4mm; } ';
        $html .= '.cover-stat-cell.last .cover-stat-box { margin-right: 0; } ';
        $html .= '.cover-stat-value { font-size: 16px; font-weight: bold; color: #0f172a; margin-bottom: 1mm; } ';
        $html .= '.cover-stat-label { font-size: 8px; font-weight: bold; color: #64748b; text-transform: uppercase; letter-spacing: 1.2px; } ';
        $html .= '.cover-footer { font-size: 8px; font-weight: bold; color: #cbd5e1; letter-spacing: 0.6px; margin-top: 6mm; } ';
        $html .= '.day-block { margin: 0 0 8mm 0; } ';
        $html .= '.day-block--new-page { page-break-before: always; break-before: page; } ';
        $html .= '.day-header { width: 100%; border-radius: 8px; overflow: hidden; background-color: #1e293b; background-position: center center; background-repeat: no-repeat; background-size: cover; margin-bottom: 4mm; page-break-inside: avoid; } ';
        $html .= '.day-header-cell { padding: 8mm 8mm 7mm; background-color: rgba(15, 23, 42, 0.45); } ';
        $html .= '.day-kicker { font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 1.4px; color: #bfdbfe; margin-bottom: 2mm; } ';
        $html .= '.day-title { font-size: 18px; line-height: 1.15; font-weight: bold; color: #ffffff; margin-bottom: 1.5mm; } ';
        $html .= '.day-subtitle { font-size: 9px; font-weight: bold; color: #e0e7ff; margin-bottom: 2mm; } ';
        $html .= '.day-summary { font-size: 9.5px; line-height: 1.5; color: #e2e8f0; } ';
        $html .= '.day-chip { display: inline-block; background-color: rgba(255, 255, 255, 0.16); color: #ffffff; border: 1px solid rgba(255, 255, 255, 0.22); font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; padding: 2.5mm 3mm; } ';
        $html .= '.day-grid { width: 100%; border-collapse: separate; border-spacing: 0; } ';
        $html .= '.day-grid td { vertical-align: top; } ';
        $html .= '.day-grid tr { page-break-inside: avoid; } ';
        $html .= '.stop-card { background-color: #ffffff; border: 1px solid #d5dfeb; border-radius: 8px; overflow: hidden; page-break-inside: avoid; } ';
        $html .= '.stop-card-media-frame { width: 100%; height: 34mm; background-color: #e2e8f0; } ';
        $html .= '.stop-card-media-cell { height: 34mm; text-align: center; vertical-align: middle; } ';
        $html .= '.stop-card-media-img { display: block; width: auto; height: auto; max-width: 100%; max-height: 34mm; margin: 0 auto; } ';
        $html .= '.stop-card-media--empty { height: 9mm; background-color: #1d4ed8; } ';
        $html .= '.stop-card-body { padding: 5mm; } ';
        $html .= '.stop-chip { display: inline-block; background-color: #dbeafe; color: #1d4ed8; font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; padding: 1.2mm 2.4mm; margin-bottom: 2.5mm; } ';
        $html .= '.stop-title { font-size: 13px; line-height: 1.25; font-weight: bold; color: #0f172a; margin-bottom: 1.5mm; } ';
        $html .= '.stop-meta { font-size: 8.5px; line-height: 1.45; color: #475569; margin-bottom: 2.5mm; } ';
        $html .= '.stop-desc { font-size: 9.2px; line-height: 1.55; color: #334155; margin-bottom: 0; } ';
        $html .= '.stop-footer { margin-top: 3mm; padding-top: 3mm; border-top: 1px solid #e2e8f0; font-size: 8.4px; line-height: 1.5; color: #7c2d12; } ';
        $html .= '.stop-footer strong { color: #9a3412; } ';
        $html .= '</style></head><body>';

        $html .= $this->render_visual_pdf_cover( $tour, $itinerary, $total_stops );

        foreach ( $itinerary as $day_index => $day ) {
            $day_block_classes = 0 === $day_index ? 'day-block' : 'day-block day-block--new-page';
            $html .= '<div class="' . esc_attr( $day_block_classes ) . '">';
            $html .= $this->render_visual_pdf_day_header( $day );
            $html .= '<table class="day-grid" width="100%" cellpadding="0" cellspacing="0">';

            $chunks = array_chunk( $day['stops'], 2 );
            foreach ( $chunks as $chunk ) {
                $html .= '<tr>';
                foreach ( $chunk as $index => $stop ) {
                    $padding_style = 0 === $index ? 'padding-right: 4mm; padding-bottom: 4mm;' : 'padding-left: 4mm; padding-bottom: 4mm;';
                    $html .= '<td width="50%" valign="top" style="' . esc_attr( $padding_style ) . '">';
                    $html .= $this->generate_stop_html( $stop, 'visual' );
                    $html .= '</td>';
                }
                if ( 1 === count( $chunk ) ) {
                    $html .= '<td width="50%" valign="top" style="padding-left: 4mm;"></td>';
                }
                $html .= '</tr>';
            }

            $html .= '</table>';
            $html .= '</div>';
        }

        $html .= '</body></html>';

        return $html;
    }

    private function render_visual_pdf_cover( $tour, $itinerary, $total_stops ) {
        $cover_image = $this->get_pdf_cover_image_url( $tour, $itinerary );
        $cover_style = ! empty( $cover_image ) ? ' style="' . esc_attr( "background-image: url('" . $cover_image . "');" ) . '"' : '';

        $meta_parts = array();
        if ( ! empty( $tour['year'] ) ) {
            $meta_parts[] = (string) $tour['year'];
        }
        /* translators: %s: number of days */
        $meta_parts[] = sprintf( _n( '%s day itinerary', '%s day itinerary', count( $itinerary ), 'community-tour' ), count( $itinerary ) );
        if ( $total_stops > 0 ) {
            /* translators: %s: number of stops */
            $meta_parts[] = sprintf( _n( '%s featured stop', '%s featured stops', $total_stops, 'community-tour' ), $total_stops );
        }

        $description = $this->get_pdf_text_excerpt( isset( $tour['description'] ) ? $tour['description'] : '', 70 );

        $stats = array(
            array(
                'label' => __( 'Days', 'community-tour' ),
                'value' => (string) count( $itinerary ),
            ),
            array(
                'label' => __( 'Stops', 'community-tour' ),
                'value' => (string) $total_stops,
            ),
        );

        $route_distance = isset( $tour['route_distance'] ) ? (float) $tour['route_distance'] : 0;
        $stats[] = array(
            'label' => $route_distance > 0 ? __( 'Route', 'community-tour' ) : __( 'Style', 'community-tour' ),
            'value' => $route_distance > 0 ? $this->format_pdf_distance( $route_distance ) : __( 'Brochure', 'community-tour' ),
        );

        $highlight_labels = array();
        foreach ( $itinerary as $day ) {
            foreach ( $day['stops'] as $stop ) {
                $label = ! empty( $stop['location'] ) ? $stop['location'] : $stop['title'];
                $label = trim( wp_strip_all_tags( (string) $label ) );
                if ( '' !== $label && ! in_array( $label, $highlight_labels, true ) ) {
                    $highlight_labels[] = $label;
                    if ( count( $highlight_labels ) >= 4 ) {
                        break 2;
                    }
                }
            }
        }

        $html = '<table class="tour-cover page-break"' . $cover_style . ' cellpadding="0" cellspacing="0"><tr><td class="tour-cover-cell">';
        $html .= '<div class="cover-panel">';
        $html .= '<div class="cover-kicker">' . esc_html__( 'Visual Tour Brochure', 'community-tour' ) . '</div>';
        $html .= '<div class="cover-title">' . esc_html( $tour['name'] ) . '</div>';

        $html .= '<div class="cover-meta">' . implode( ' | ', array_map( 'esc_html', $meta_parts ) ) . '</div>';

        if ( '' !== $description ) {
            $html .= '<div class="cover-description">' . esc_html( $description ) . '</div>';
        }

        $html .= '<table class="cover-stats" width="100%" cellpadding="0" cellspacing="0"><tr>';
        foreach ( $stats as $index => $stat ) {
            $cell_class = $index === count( $stats ) - 1 ? 'cover-stat-cell last' : 'cover-stat-cell';
            $html .= '<td class="' . esc_attr( $cell_class ) . '" valign="top">';
            $html .= '<div class="cover-stat-box">';
            $html .= '<div class="cover-stat-value">' . esc_html( $stat['value'] ) . '</div>';
            $html .= '<div class="cover-stat-label">' . esc_html( $stat['label'] ) . '</div>';
            $html .= '</div></td>';
        }
        $html .= '</tr></table>';

        if ( ! empty( $highlight_labels ) ) {
            /* translators: %s: names of places or stops */
            $html .= '<div class="cover-footer">' . esc_html( sprintf( __( 'Highlights: %s', 'community-tour' ), implode( ' | ', $highlight_labels ) ) ) . '</div>';
        }

        $html .= '</div></td></tr></table>';

        return $html;
    }

    private function render_visual_pdf_day_header( $day ) {
        $day_image = $this->get_pdf_day_image_url( $day );
        $header_style = ! empty( $day_image ) ? ' style="' . esc_attr( "background-image: url('" . $day_image . "');" ) . '"' : '';
        $day_title = ! empty( $day['title'] ) ? $day['title'] : __( 'Itinerary Highlights', 'community-tour' );
        $day_subtitle = ! empty( $day['date_string'] ) ? $day['date_string'] : '';
        $summary = $this->get_pdf_text_excerpt( isset( $day['description'] ) ? $day['description'] : '', 34 );

        if ( '' === $summary ) {
            $day_highlights = array();
            foreach ( $day['stops'] as $stop ) {
                $label = ! empty( $stop['title'] ) ? $stop['title'] : $stop['location'];
                $label = trim( wp_strip_all_tags( (string) $label ) );
                if ( '' !== $label && ! in_array( $label, $day_highlights, true ) ) {
                    $day_highlights[] = $label;
                    if ( count( $day_highlights ) >= 3 ) {
                        break;
                    }
                }
            }

            if ( ! empty( $day_highlights ) ) {
                /* translators: %s: names of places or stops */
                $summary = $this->get_pdf_text_excerpt( sprintf( __( 'Highlights: %s', 'community-tour' ), implode( ' | ', $day_highlights ) ), 18 );
            }
        }

        $html = '<table class="day-header"' . $header_style . ' cellpadding="0" cellspacing="0"><tr><td class="day-header-cell">';
        $html .= '<table width="100%" cellpadding="0" cellspacing="0"><tr>';
        $html .= '<td width="78%" valign="bottom">';
        /* translators: %s: number of the day */
        $html .= '<div class="day-kicker">' . esc_html( sprintf( __( 'Day %s', 'community-tour' ), $day['day_number'] ) ) . '</div>';
        $html .= '<div class="day-title">' . esc_html( $day_title ) . '</div>';

        if ( '' !== $day_subtitle ) {
            $html .= '<div class="day-subtitle">' . esc_html( $day_subtitle ) . '</div>';
        }

        if ( '' !== $summary ) {
            $html .= '<div class="day-summary">' . esc_html( $summary ) . '</div>';
        }

        $html .= '</td>';
        /* translators: %s: number of stops */
        $stop_count = sprintf( _n( '%s stop', '%s stops', count( $day['stops'] ), 'community-tour' ), count( $day['stops'] ) );
        $html .= '<td width="22%" valign="bottom" align="right"><div class="day-chip">' . esc_html( $stop_count ) . '</div></td>';
        $html .= '</tr></table>';
        $html .= '</td></tr></table>';

        return $html;
    }

    private function generate_stop_html( $stop, $mode ) {
        $time = self::format_time( $stop );
        $transport = $this->format_transport( $stop );

        if ( 'visual' === $mode ) {
            $meta = array();
            if ( $time ) {
                $meta[] = $time;
            }
            if ( ! empty( $stop['location'] ) ) {
                $meta[] = $stop['location'];
            }

            $meta_html = ! empty( $meta )
                ? '<div class="stop-meta">' . esc_html( implode( ' | ', $meta ) ) . '</div>'
                : '';

            $media_url = $this->get_pdf_image_url( isset( $stop['image'] ) ? $stop['image'] : '', self::CARD_IMAGE_PIXELS );
            $media_html = ! empty( $media_url )
                ? '<table class="stop-card-media-frame" width="100%" cellpadding="0" cellspacing="0"><tr><td class="stop-card-media-cell"><img class="stop-card-media-img" src="' . esc_attr( $media_url ) . '" alt="' . esc_attr( $stop['title'] ) . '"></td></tr></table>'
                : '<div class="stop-card-media--empty"></div>';

            $desc_excerpt = $this->get_pdf_text_excerpt( isset( $stop['desc'] ) ? $stop['desc'] : '', 42 );
            $desc_html = '' !== $desc_excerpt ? '<div class="stop-desc">' . esc_html( $desc_excerpt ) . '</div>' : '';

            $transit_html = '';
            if ( $transport ) {
                $notes = $this->get_pdf_text_excerpt( $transport['notes'], 18 );
                $transit_html = '<div class="stop-footer"><strong>' . esc_html__( 'Next:', 'community-tour' ) . '</strong> ' . esc_html( $transport['summary'] . ( '' !== $notes ? ' - ' . $notes : '' ) ) . '</div>';
            }

            $html = '<div class="stop-card">';
            $html .= $media_html;
            $html .= '<div class="stop-card-body">';
            /* translators: %s: number of the stop */
            $html .= '<div class="stop-chip">' . esc_html( sprintf( __( 'Stop %s', 'community-tour' ), $stop['marker_label'] ?? '' ) ) . '</div>';
            $html .= '<div class="stop-title">' . esc_html( $stop['title'] ) . '</div>';
            $html .= $meta_html;
            $html .= $desc_html;
            $html .= $transit_html;
            $html .= '</div></div>';

            return $html;
        }

        $meta = array();
        if ( $time ) {
            /* translators: %s: time, or start and end time */
            $meta[] = esc_html( sprintf( __( 'Time: %s', 'community-tour' ), $time ) );
        }
        if ( ! empty( $stop['location'] ) ) {
            /* translators: %s: name of a place */
            $meta[] = esc_html( sprintf( __( 'Location: %s', 'community-tour' ), $stop['location'] ) );
        }

        $meta_html = '';
        if ( ! empty( $meta ) ) {
            $meta_html = '<div class="stop-meta">' . implode( ' | ', $meta ) . '</div>';
        }

        $desc_html = '';
        if ( ! empty( $stop['desc'] ) ) {
            $desc_html = '<div class="desc">' . wp_kses_post( $stop['desc'] ) . '</div>';
        }

        foreach ( (array) ( $stop['content_sections'] ?? array() ) as $section ) {
            $desc_html .= '<div class="desc"><strong>' . esc_html( $section['title'] ?? '' ) . '</strong><br>' . wp_kses_post( $section['content'] ?? '' ) . '</div>';
        }
        foreach ( $this->visible_documents( $stop ) as $document ) {
            $link = '<a href="' . esc_url( $document['url'] ) . '">' . esc_html( $document['title'] ?: $document['url'] ) . '</a>';
            /* translators: %s: link to the document */
            $desc_html .= '<div class="stop-meta">' . sprintf( esc_html__( 'Document: %s', 'community-tour' ), $link ) . '</div>';
        }

        $transit_html = '';
        if ( $transport ) {
            $transit_html = '<div class="transit"><strong>' . esc_html__( 'Travel to Next Stop:', 'community-tour' ) . '</strong> ' . esc_html( $transport['summary'] );
            if ( '' !== $transport['notes'] ) {
                $transit_html .= '<br><em>' . esc_html__( 'Notes:', 'community-tour' ) . '</em> ' . nl2br( esc_html( $transport['notes'] ) );
            }
            $transit_html .= '</div>';
        }

        $html = '<div class="stop-header">[' . esc_html( $stop['marker_label'] ) . '] ' . esc_html( $stop['title'] ) . '</div>';
        $html .= $meta_html;
        $html .= $desc_html;
        $html .= $transit_html;

        return $html;
    }

    private function get_pdf_cover_image_url( $tour, $itinerary ) {
        $cover_image = $this->get_pdf_image_url( isset( $tour['loading_bg_url'] ) ? $tour['loading_bg_url'] : '', self::COVER_IMAGE_PIXELS );
        if ( ! empty( $cover_image ) ) {
            return $cover_image;
        }

        foreach ( $itinerary as $day ) {
            $day_image = $this->get_pdf_day_image_url( $day );
            if ( ! empty( $day_image ) ) {
                return $day_image;
            }
        }

        return '';
    }

    private function get_pdf_day_image_url( $day ) {
        $day_image = $this->get_pdf_image_url( isset( $day['image_url'] ) ? $day['image_url'] : '', self::COVER_IMAGE_PIXELS );
        if ( ! empty( $day_image ) ) {
            return $day_image;
        }

        foreach ( $day['stops'] as $stop ) {
            $stop_image = $this->get_pdf_image_url( isset( $stop['image'] ) ? $stop['image'] : '', self::COVER_IMAGE_PIXELS );
            if ( ! empty( $stop_image ) ) {
                return $stop_image;
            }
        }

        return '';
    }

    /**
     * @return string The first image of the list that can be used, as a data URI. Images that no
     *                longer fit into the document are left out.
     */
    private function get_pdf_image_url( $image_source, $pixels ) {
        $candidates = array_filter( array_map( 'trim', explode( ',', (string) $image_source ) ) );
        foreach ( array_slice( $candidates, 0, self::MAX_IMAGE_URLS_PER_LIST ) as $candidate ) {
            if ( preg_match( '/\.(mp4|webm|ogg|mov|m4v)(\?.*)?$/i', $candidate ) ) {
                continue;
            }
            $cache_key = $pixels . '|' . $candidate;
            if ( ! isset( $this->pdf_image_cache[ $cache_key ] ) ) {
                $this->pdf_image_cache[ $cache_key ] = $this->read_pdf_image( $candidate, $pixels );
            }
            $image = $this->pdf_image_cache[ $cache_key ];
            if ( '' !== $image && $this->pdf_embedded_image_bytes + strlen( $image ) <= self::MAX_PDF_EMBEDDED_IMAGE_BYTES ) {
                $this->pdf_embedded_image_bytes += strlen( $image );
                return $image;
            }
        }

        return '';
    }

    private function read_pdf_image( $url, $pixels ) {
        $path = $this->find_local_image( $url );
        if ( '' !== $path ) {
            return $this->build_pdf_image_data_uri( $path, $pixels );
        }
        if (
            ! preg_match( '#^https?://#i', $url )
            || $this->pdf_remote_fetch_count >= self::MAX_PDF_REMOTE_IMAGES
            || microtime( true ) >= $this->pdf_remote_fetch_deadline
        ) {
            return '';
        }
        $this->pdf_remote_fetch_count++;
        $resource = community_tour_fetch_safe_public_resource(
            $url,
            array(
                'timeout_ms'        => min( 5000, max( 1000, (int) ( ( $this->pdf_remote_fetch_deadline - microtime( true ) ) * 1000 ) ) ),
                'maximum_bytes'     => self::MAX_PDF_REMOTE_IMAGE_BYTES,
                'maximum_redirects' => 2,
                'content_types'     => array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ),
            )
        );
        if ( is_wp_error( $resource ) ) {
            return '';
        }
        $path = $this->temporary_file();
        file_put_contents( $path, $resource['body'] );
        $image = $this->build_pdf_image_data_uri( $path, $pixels );
        wp_delete_file( $path );

        return $image;
    }

    /**
     * Whoever may see the tour may see the images in its itinerary, whichever tour they were
     * uploaded for.
     */
    private function find_local_image( $url ) {
        $row = $this->lookup_service->find_media_row_for_url( $url );
        if ( $row ) {
            $path = Community_Tour_Media_Storage::source_path_for_row( $row );
            return ! is_wp_error( $path ) && is_readable( $path ) ? $path : '';
        }
        $attachment_id = attachment_url_to_postid( $url );
        $path = $attachment_id && current_user_can( 'read_post', $attachment_id ) ? (string) get_attached_file( $attachment_id ) : '';

        return '' !== $path && is_readable( $path ) ? $path : '';
    }

    private function temporary_file() {
        // REST requests do not load the admin file functions.
        if ( ! function_exists( 'wp_tempnam' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        return wp_tempnam( 'community-tour-pdf' );
    }

    private function build_pdf_image_data_uri( $path, $pixels ) {
        $dimensions = @getimagesize( $path );
        if ( ! is_array( $dimensions ) || $dimensions[0] * $dimensions[1] > self::MAX_IMAGE_PIXELS ) {
            return '';
        }
        $editor = wp_get_image_editor( $path );
        if ( is_wp_error( $editor ) ) {
            return '';
        }
        $editor->maybe_exif_rotate();
        $editor->set_quality( 75 );
        $target = $this->temporary_file();
        $image = '';
        // A picture with a lot of detail may need another round.
        for ( $size = $pixels; '' === $image && $size >= $pixels / 4; $size = (int) ( $size / 2 ) ) {
            if ( max( $editor->get_size() ) > $size ) {
                $editor->resize( $size, $size );
            }
            $saved = $editor->save( $target . '.jpg', 'image/jpeg' );
            if ( is_wp_error( $saved ) ) {
                break;
            }
            $encoded = base64_encode( (string) file_get_contents( $saved['path'] ) );
            $image = strlen( $encoded ) <= self::MAX_ENCODED_IMAGE_BYTES ? 'data:image/jpeg;base64,' . $encoded : '';
        }
        wp_delete_file( $target );
        wp_delete_file( $target . '.jpg' );

        return $image;
    }

    private function get_pdf_text_excerpt( $html, $word_limit = 40 ) {
        $text = trim( preg_replace( '/\s+/', ' ', self::plain_text( $html ) ) );

        return wp_trim_words( $text, $word_limit, '...' );
    }

    private function format_pdf_distance( $distance ) {
        if ( $distance <= 0 ) {
            return '';
        }

        /* translators: %s: distance in kilometres */
        return sprintf( __( '%s km', 'community-tour' ), number_format_i18n( $distance, $distance >= 10 ? 0 : 1 ) );
    }
}
