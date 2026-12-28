<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-tour-write-service.php';

/**
 * Turns days and stops as clients send them into database columns. Only what was sent is returned,
 * so that anything left out keeps its stored value. Text is never cut short: what does not fit is
 * refused when it is saved.
 */
final class Community_Tour_Stop_Payload_Service {
    private const TRANSPORT_MODES = array( 'walk', 'taxi', 'bus', 'train', 'subway', 'tram', 'ferry', 'flight', 'car', 'other' );

    /** Every name a column goes by. */
    private const STOP_FIELDS = array(
        'title'            => array( 'title' ),
        'location_name'    => array( 'location', 'location_name' ),
        'start_time'       => array( 'start_time' ),
        'end_time'         => array( 'end_time' ),
        'time_string'      => array( 'time_string' ),
        'tour_date'        => array( 'tour_date', 'date' ),
        'step_number'      => array( 'step_number', 'step' ),
        'stop_type'        => array( 'type', 'stop_type' ),
        'bg_color'         => array( 'color', 'bg_color' ),
        'description'      => array( 'desc', 'description' ),
        'gmaps_link'       => array( 'gmaps', 'gmaps_link' ),
        'wiki_link'        => array( 'wiki', 'wiki_link' ),
        'website_link'     => array( 'website', 'website_link' ),
        'documents'        => array( 'documents' ),
        'content_sections' => array( 'content_sections' ),
        'custom_data'      => array( 'custom_data' ),
        'transit_to_next'  => array( 'transit_to_next' ),
    );

    private $upload_service;

    public function __construct( $upload_service ) {
        $this->upload_service = $upload_service;
    }

    public function day_columns( $day ) {
        $columns = array();
        foreach ( array( 'date_string', 'title' ) as $field ) {
            if ( array_key_exists( $field, $day ) ) {
                $columns[ $field ] = sanitize_text_field( (string) $day[ $field ] );
            }
        }
        if ( array_key_exists( 'actual_date', $day ) ) {
            $columns['actual_date'] = self::date( $day['actual_date'] );
        }
        if ( array_key_exists( 'description', $day ) ) {
            $columns['description'] = wp_kses_post( Community_Tour_Signed_Media_URL::unsign_text( $day['description'] ) );
        }
        if ( array_key_exists( 'color', $day ) ) {
            $columns['bg_color'] = self::colour( $day['color'] );
        }

        return $columns;
    }

    public function stop_columns( $stop ) {
        $columns = array();
        foreach ( self::STOP_FIELDS as $column => $names ) {
            foreach ( $names as $name ) {
                if ( array_key_exists( $name, $stop ) ) {
                    $columns[ $column ] = $this->stop_value( $column, $stop[ $name ] );
                    break;
                }
            }
        }

        return $columns + $this->coordinates( $stop );
    }

    private function stop_value( $column, $value ) {
        switch ( $column ) {
            case 'step_number':
                return (int) $value;
            case 'stop_type':
                return sanitize_text_field( (string) $value ) ?: 'landmark';
            case 'bg_color':
                return self::colour( $value );
            case 'description':
                return wp_kses_post( Community_Tour_Signed_Media_URL::unsign_text( $value ) );
            case 'gmaps_link':
            case 'wiki_link':
            case 'website_link':
                return esc_url_raw( (string) $value );
            case 'documents':
                return wp_json_encode( self::documents( $value ) );
            case 'content_sections':
                return wp_json_encode( self::content_sections( $value ) );
            case 'custom_data':
                return wp_json_encode( self::custom_data( $value ) );
            case 'transit_to_next':
                return wp_json_encode( self::transport( $value ) );
            default:
                return sanitize_text_field( (string) $value );
        }
    }

    private function coordinates( $stop ) {
        $sent = array();
        if ( array_key_exists( 'coords', $stop ) ) {
            $coords = is_array( $stop['coords'] ) ? array_values( $stop['coords'] ) : array();
            $sent = array( 'latitude' => $coords[0] ?? null, 'longitude' => $coords[1] ?? null );
        } else {
            $sent = array_intersect_key( $stop, array( 'latitude' => 0, 'longitude' => 0 ) );
        }
        foreach ( $sent as $column => $value ) {
            if ( ! is_numeric( $value ) || abs( (float) $value ) > ( 'latitude' === $column ? 90 : 180 ) ) {
                Community_Tour_Tour_Write_Service::fail(
                    'invalid_coordinates',
                    /* translators: %s: name of the stop */
                    sprintf( __( '%s: there is no position on the map, so nothing was saved. Please place it on the map and save again.', 'community-tour' ), self::stop_name( $stop ) ),
                    400
                );
            }
            $sent[ $column ] = sprintf( '%.6F', $value );
        }

        return $sent;
    }

    private static function stop_name( $stop ) {
        $title = sanitize_text_field( (string) ( $stop['title'] ?? '' ) );

        /* translators: %s: title of the stop */
        return '' !== $title ? sprintf( __( 'Stop “%s”', 'community-tour' ), $title ) : __( 'Stop', 'community-tour' );
    }

    /**
     * Photos and videos that the tour uses already. Whoever edits the tour may keep them, and use
     * them elsewhere in it, no matter who uploaded them.
     *
     * @return array<int|string, array> Items by media id and by address.
     */
    public function used_media( $days, $stops ) {
        $covers = self::addresses( implode( ',', array_merge( array_column( $days, 'image_url' ), array_column( $stops, 'image_url' ) ) ) );
        $items = array_filter( array_merge( array(), ...array_map( static fn( $media ) => (array) json_decode( (string) $media, true ), array_column( $stops, 'media' ) ) ), 'is_array' );
        $this->upload_service->prime_media_rows_for_response( array_merge( $covers, $items ) );

        $used = array();
        foreach ( array_merge( array_map( static fn( $url ) => array( 'url' => $url ), $covers ), $items ) as $item ) {
            $id = self::media_id( $item );
            if ( $id > 0 ) {
                $used[ $id ] = $item;
            }
            if ( ! empty( $item['url'] ) ) {
                $used[ $this->stored_address( $item['url'] ) ] = $item;
            }
        }

        return $used;
    }

    /**
     * Resolves cover images. A client may send the new cover under either name and the old one
     * under the other, so the one that differs from what is stored counts.
     *
     * @return string|null Null when no cover was sent.
     */
    public function cover( $sent, $stored, $used, $tour_id ) {
        $sent = array_intersect_key( $sent, array( 'image' => 0, 'image_url' => 0 ) );
        if ( empty( $sent ) ) {
            return null;
        }
        foreach ( $sent as $value ) {
            if ( $this->stored_address( $value ) !== $this->stored_address( $stored ) ) {
                return $this->image_list( $value, $used, $tour_id );
            }
        }

        return (string) $stored;
    }

    public function image_list( $value, $used, $tour_id ) {
        $urls = self::addresses( $value );
        self::limit( $urls, Community_Tour_Tour_Limits::IMAGE_URLS, __( 'Cover pictures', 'community-tour' ) );
        $images = array();
        foreach ( $urls as $url ) {
            $image = $this->stored_address( $url );
            if ( ! isset( $used[ $image ] ) && $image !== $this->upload_service->canonicalize_image_url_list( $url, $tour_id ) ) {
                self::refuse_media();
            }
            $images[] = $image;
        }

        return implode( ',', array_unique( array_filter( $images ) ) );
    }

    /**
     * Clients send images back under the temporary addresses from which they were shown.
     */
    public function stored_address( $urls ) {
        return $this->upload_service->canonicalize_image_url_list( (string) $urls, 0, true );
    }

    private static function media_id( $item ) {
        return (int) ( ! empty( $item['media_id'] ) ? $item['media_id'] : ( $item['id'] ?? 0 ) );
    }

    private static function addresses( $list ) {
        return array_filter( array_map( 'trim', explode( ',', (string) $list ) ) );
    }

    /**
     * @param int $stored_count How many the stop has. Older versions had no limit, and a stop with
     *                          more must not keep the whole itinerary from being saved.
     */
    public function media( $value, $used, $tour_id, $stored_count = 0 ) {
        $media = array();
        foreach ( self::read_list( $value, max( Community_Tour_Tour_Limits::STOP_MEDIA, $stored_count ), __( 'Photos and videos of one stop', 'community-tour' ) ) as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            // The id decides which photo is taken, so with an id the address proves nothing.
            $id = self::media_id( $item );
            $stored = $used[ $id > 0 ? $id : $this->stored_address( $item['url'] ?? '' ) ] ?? null;
            $clean = $this->upload_service->canonicalize_media_item_for_storage( $item, $tour_id, null !== $stored );
            if ( ! empty( $clean ) ) {
                $media[] = self::media_text( $clean );
            } elseif ( null !== $stored ) {
                $media[] = $stored;
            } else {
                self::refuse_media();
            }
        }

        return wp_json_encode( $media );
    }

    public static function media_text( $item ) {
        if ( isset( $item['caption'] ) ) {
            $item['caption'] = sanitize_textarea_field( (string) $item['caption'] );
        }
        if ( isset( $item['attribution'] ) ) {
            $item['attribution'] = wp_kses_post( (string) $item['attribution'] );
        }
        if ( isset( $item['annotations'] ) ) {
            $item['annotations'] = map_deep( $item['annotations'], static fn( $value ) => is_string( $value ) ? sanitize_textarea_field( $value ) : $value );
        }

        return $item;
    }

    private static function refuse_media() {
        Community_Tour_Tour_Write_Service::fail(
            'media_not_available',
            __( 'A photo or video could not be used, because it was deleted or belongs to somebody else, so nothing was saved. Please remove it or upload it again.', 'community-tour' ),
            400
        );
    }

    public static function documents( $value ) {
        $documents = array();
        foreach ( self::read_list( $value, Community_Tour_Tour_Limits::DOCUMENTS, __( 'Documents', 'community-tour' ) ) as $document ) {
            if ( is_array( $document ) ) {
                $documents[] = array(
                    'title'      => sanitize_text_field( $document['title'] ?? '' ),
                    'url'        => esc_url_raw( Community_Tour_Signed_Media_URL::unsign_text( $document['url'] ?? '' ) ),
                    'visibility' => 'logged_in' === ( $document['visibility'] ?? '' ) ? 'logged_in' : 'public',
                );
            }
        }

        return $documents;
    }

    public static function content_sections( $value ) {
        $sections = array();
        foreach ( self::read_list( $value, Community_Tour_Tour_Limits::CONTENT_SECTIONS, __( 'Additional information', 'community-tour' ) ) as $section ) {
            if ( is_array( $section ) ) {
                $sections[] = array(
                    'title'   => sanitize_text_field( $section['title'] ?? '' ),
                    'content' => wp_kses_post( Community_Tour_Signed_Media_URL::unsign_text( $section['content'] ?? '' ) ),
                );
            }
        }

        return $sections;
    }

    private static function custom_data( $value ) {
        $data = array();
        foreach ( self::read_list( $value, Community_Tour_Tour_Limits::CUSTOM_FIELDS, __( 'Additional fields', 'community-tour' ) ) as $key => $field ) {
            if ( is_scalar( $field ) ) {
                $data[ sanitize_key( $key ) ] = sanitize_textarea_field( (string) $field );
            }
        }

        return (object) $data;
    }

    private static function transport( $value ) {
        $value = self::read_list( $value, 50, __( 'Transport details', 'community-tour' ) );
        if ( empty( $value ) ) {
            return array();
        }

        return array(
            'enabled'    => ! empty( $value['enabled'] ),
            'mode'       => in_array( $value['mode'] ?? '', self::TRANSPORT_MODES, true ) ? $value['mode'] : 'other',
            'duration'   => sanitize_text_field( $value['duration'] ?? '' ),
            'provider'   => sanitize_text_field( $value['provider'] ?? '' ),
            'identifier' => sanitize_text_field( $value['identifier'] ?? '' ),
            'notes'      => sanitize_textarea_field( $value['notes'] ?? '' ),
        );
    }

    /**
     * Accepts a list or its JSON text.
     */
    public static function read_list( $value, $maximum, $label ) {
        if ( is_string( $value ) && '' !== trim( $value ) ) {
            $value = json_decode( $value, true );
            if ( ! is_array( $value ) ) {
                Community_Tour_Tour_Write_Service::fail( 'invalid_data', sprintf(
                    /* translators: %s: name of the list */
                    __( '“%s” could not be read, so nothing was saved.', 'community-tour' ),
                    $label
                ), 400 );
            }
        }
        $value = is_array( $value ) ? $value : array();
        self::limit( $value, $maximum, $label );

        return $value;
    }

    /** @param string $label Translated name of the list. */
    public static function limit( $list, $maximum, $label ) {
        if ( count( $list ) > $maximum ) {
            Community_Tour_Tour_Write_Service::fail(
                'too_many_items',
                sprintf(
                    /* translators: 1: name of the list, 2: how many there are, 3: the largest number allowed */
                    __( '“%1$s” has %2$s entries and the limit is %3$s, so nothing was saved. Please remove some and save again.', 'community-tour' ),
                    $label,
                    number_format_i18n( count( $list ) ),
                    number_format_i18n( $maximum )
                ),
                413
            );
        }
    }

    private static function date( $value ) {
        $value = trim( (string) $value );

        return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : null;
    }

    public static function colour( $value ) {
        $value = (string) $value;

        return preg_match( '/^bg-(?:slate|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-(?:50|[1-9]00)$/', $value )
            ? $value
            : 'bg-indigo-600';
    }
}
