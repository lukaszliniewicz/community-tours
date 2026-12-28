<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Projects stored tour and itinerary records into bounded REST response shapes.
 */
class Community_Tour_Tour_Response_Service {
    private const MAX_DOCUMENTS = 50;

    private $upload_service;

    public function __construct( $upload_service ) {
        $this->upload_service = $upload_service;
    }

    public function prepare_tour_media_for_response( $tour, $request ) {
        if ( ! is_array( $tour ) ) {
            return $tour;
        }

        // Legacy per-tour API-key columns are no longer used. Never serialize
        // historical values from upgraded installations.
        unset( $tour['stadia_api_key'], $tour['google_maps_api_key'] );

        if ( ! empty( $tour['loading_bg_url'] ) ) {
            $tour['loading_bg_url'] = $this->upload_service->get_preferred_image_url_list_for_response(
                $tour['loading_bg_url'],
                'hero',
                $request,
                (int) ( $tour['id'] ?? 0 )
            );
        }
        if ( ! empty( $tour['loading_icon_url'] ) && 'none' !== $tour['loading_icon_url'] ) {
            $tour['loading_icon_url'] = $this->upload_service->get_preferred_image_url_list_for_response(
                $tour['loading_icon_url'],
                'card',
                $request,
                (int) ( $tour['id'] ?? 0 )
            );
        }
        if ( isset( $tour['documents'] ) ) {
            $tour['documents'] = $this->filter_documents_for_response(
                $tour['documents'],
                ! empty( $tour['can_edit'] )
            );
        }

        return $this->sign_links( $tour, $request, (int) ( $tour['id'] ?? 0 ) );
    }

    /**
     * Documents and pictures in texts are opened by the browser itself, which
     * cannot say who is asking.
     */
    public function sign_links( $content, $request, $tour_id ) {
        foreach ( array( 'description', 'desc', 'ack_message' ) as $field ) {
            if ( ! empty( $content[ $field ] ) && is_string( $content[ $field ] ) ) {
                $content[ $field ] = $this->upload_service->sign_text( $content[ $field ], $request, $tour_id );
            }
        }
        foreach ( array( 'documents' => 'url', 'content_sections' => 'content' ) as $list => $field ) {
            foreach ( is_array( $content[ $list ] ?? null ) ? $content[ $list ] : array() as $index => $item ) {
                if ( ! empty( $item[ $field ] ) && is_string( $item[ $field ] ) ) {
                    $content[ $list ][ $index ][ $field ] = $this->upload_service->sign_text( $item[ $field ], $request, $tour_id );
                }
            }
        }
        return $content;
    }

    /**
     * Project directory covers through the same derivative/signing pipeline as
     * tour and itinerary media. Native <img> requests cannot attach a REST
     * nonce or share-token header, so protected covers require scoped URLs.
     */
    public function prepare_directory_images_for_response( $images, $request, $tour_id ) {
        if ( ! is_array( $images ) ) {
            return array();
        }

        $images = array_slice(
            array_values(
                array_unique(
                    array_filter(
                        array_map( 'trim', $images )
                    )
                )
            ),
            0,
            4
        );
        if ( empty( $images ) ) {
            return array();
        }

        $this->upload_service->prime_media_rows_for_response( $images );
        $prepared = array();
        foreach ( $images as $image_url ) {
            $preferred = $this->upload_service->get_preferred_image_url_list_for_response(
                $image_url,
                'card',
                $request,
                (int) $tour_id
            );
            foreach ( array_filter( array_map( 'trim', explode( ',', (string) $preferred ) ) ) as $response_url ) {
                if ( ! str_ends_with( $response_url, Community_Tour_Media_Response_Service::VIDEO_MARK ) && ! in_array( $response_url, $prepared, true ) ) {
                    $prepared[] = $response_url;
                }
                if ( count( $prepared ) >= 4 ) {
                    break 2;
                }
            }
        }

        return $prepared;
    }

    public function filter_documents_for_response( $documents, $can_edit = false ) {
        if ( is_string( $documents ) ) {
            $documents = json_decode( $documents, true );
        }
        if ( ! is_array( $documents ) ) {
            return array();
        }
        if ( $can_edit ) {
            return array_values( array_slice( $documents, 0, self::MAX_DOCUMENTS ) );
        }

        $is_logged_in = is_user_logged_in();
        return array_values(
            array_filter(
                array_slice( $documents, 0, self::MAX_DOCUMENTS ),
                static function( $document ) use ( $is_logged_in ) {
                    if ( ! is_array( $document ) ) {
                        return false;
                    }
                    $visibility = (string) ( $document['visibility'] ?? 'public' );
                    return 'public' === $visibility || ( $is_logged_in && 'logged_in' === $visibility );
                }
            )
        );
    }

    public function prepare_itinerary_media_for_response( $itinerary, $request, $can_edit = false ) {
        if ( ! is_array( $itinerary ) ) {
            return array();
        }

        $tour_id = $request instanceof WP_REST_Request ? (int) $request['id'] : 0;
        $prime_media = array();
        foreach ( $itinerary as $day ) {
            $prime_media[] = (string) $day['image_url'];
            foreach ( $day['stops'] as $stop ) {
                $prime_media[] = (string) $stop['image'];
                array_push( $prime_media, ...$stop['media'] );
            }
        }
        $this->upload_service->prime_media_rows_for_response( $prime_media );

        foreach ( $itinerary as &$day ) {
            if ( ! empty( $day['image_url'] ) ) {
                $day['image_url'] = $this->upload_service->get_preferred_image_url_list_for_response( $day['image_url'], 'large', $request, $tour_id );
            }

            $day = $this->sign_links( $day, $request, $tour_id );

            if ( empty( $day['stops'] ) || ! is_array( $day['stops'] ) ) {
                continue;
            }

            foreach ( $day['stops'] as &$stop ) {
                $source_images = ! empty( $stop['image'] ) ? $stop['image'] : ( $stop['image_url'] ?? '' );
                if ( '' !== $source_images ) {
                    $stop['image'] = $this->upload_service->get_preferred_image_url_list_for_response( $source_images, 'hero', $request, $tour_id );
                    $stop['image_url'] = $stop['image'];
                    $stop['cover_media'] = $this->upload_service->normalize_image_url_list_for_response( $source_images, $request, $tour_id );
                }
                if ( isset( $stop['media'] ) && is_array( $stop['media'] ) ) {
                    $stop['media'] = $this->upload_service->enrich_media_items_for_response( $stop['media'], $request, $tour_id );
                }
                if ( isset( $stop['documents'] ) ) {
                    $stop['documents'] = $this->filter_documents_for_response( $stop['documents'], $can_edit );
                }
                $stop = $this->sign_links( $stop, $request, $tour_id );
            }
            unset( $stop );
        }
        unset( $day );

        return $itinerary;
    }
}
