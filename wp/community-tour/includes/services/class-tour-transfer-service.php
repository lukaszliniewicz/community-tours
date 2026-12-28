<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-stop-payload-service.php';
require_once __DIR__ . '/class-tour-write-service.php';

/**
 * Exports a tour as JSON and imports it as a new tour.
 */
class Community_Tour_Tour_Transfer_Service {
    private const FORMAT_VERSION = 2;
    private const MAX_IMPORT_BODY_BYTES = 16 * 1024 * 1024;
    private const MAX_IMPORT_NODES = 200000;
    private const MAX_IMPORT_MEDIA = 1000;
    private const MAX_IMPORT_STORIES = 5000;
    private const MAX_IMPORT_STORY_LIKES = 10000;

    private $upload_service;
    private $payload_service;
    private $stop_payload_service;

    public function __construct( $upload_service, $payload_service ) {
        $this->upload_service = $upload_service;
        $this->payload_service = $payload_service;
        $this->stop_payload_service = new Community_Tour_Stop_Payload_Service( $upload_service );
    }

    public function export_tour( $request ) {
        $limited = community_tour_rate_limit_request( 'tour_backup_export', 5, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        try {
            $payload = $this->read_tour( (int) $request['id'] );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return $exception->error;
        }
        $encoded = wp_json_encode( $payload );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_IMPORT_BODY_BYTES ) {
            return new WP_Error( 'tour_export_too_large', __( 'This tour is larger than 16 MB, which is the limit for an export.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $response = rest_ensure_response( $payload );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    private function read_tour( $tour_id ) {
        global $wpdb;
        $prefix = $wpdb->prefix;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the callers pass fixed text, prepared here
        $select = static fn( $sql ) => Community_Tour_Tour_Write_Service::select( $wpdb->prepare( $sql, $tour_id ) );

        $tour = $select( "SELECT * FROM {$prefix}ct_tours WHERE id = %d" )[0] ?? null;
        if ( ! $tour ) {
            Community_Tour_Tour_Write_Service::fail( 'not_found', __( 'Tour not found.', 'community-tour' ), 404 );
        }
        unset( $tour['share_token'], $tour['stadia_api_key'], $tour['google_maps_api_key'], $tour['revision'] );
        $legs = array();
        foreach ( $select( "SELECT * FROM {$prefix}ct_route_legs WHERE tour_id = %d ORDER BY id" ) as $leg ) {
            $legs[ $leg['origin_stop_id'] . '_' . $leg['destination_stop_id'] ] = array(
                'mode'     => $leg['mode'],
                'distance' => $leg['distance'],
                'geometry' => $leg['geometry'],
            );
        }
        $tour['route_legs'] = (object) $legs;

        $payload = array(
            'format_version' => self::FORMAT_VERSION,
            'exported_at'    => gmdate( 'c' ),
            'tour'           => $tour,
            'days'           => $select( "SELECT * FROM {$prefix}ct_tour_days WHERE tour_id = %d ORDER BY day_number, id" ),
            'stops'          => $select( "SELECT * FROM {$prefix}ct_tour_stops WHERE tour_id = %d ORDER BY day_id, sort_order, id" ),
            'media'          => $select( "SELECT * FROM {$prefix}ct_media WHERE tour_id = %d ORDER BY id" ),
            'stories'        => $select( "SELECT * FROM {$prefix}ct_stories WHERE tour_id = %d ORDER BY id" ),
            'story_likes'    => $select( "SELECT likes.* FROM {$prefix}ct_story_likes likes INNER JOIN {$prefix}ct_stories stories ON stories.id = likes.story_id WHERE stories.tour_id = %d ORDER BY likes.id" ),
        );
        foreach ( $payload['media'] as &$media_row ) {
            $media_row['metadata'] = wp_json_encode( $this->upload_service->metadata_for_response( $media_row['metadata'] ?? '' ) );
        }
        unset( $media_row );
        foreach ( self::collection_limits() as $name => $maximum ) {
            Community_Tour_Stop_Payload_Service::limit( $payload[ $name ], $maximum, self::tour_collection_name( $name ) );
        }

        return $payload;
    }

    private static function collection_limits() {
        return array(
            'days'        => Community_Tour_Tour_Limits::DAYS,
            'stops'       => Community_Tour_Tour_Limits::STOPS,
            'media'       => self::MAX_IMPORT_MEDIA,
            'stories'     => self::MAX_IMPORT_STORIES,
            'story_likes' => self::MAX_IMPORT_STORY_LIKES,
        );
    }

    private function validate_import_tree( $value, &$node_count, $depth = 0 ) {
        if ( $depth > 16 ) {
            return false;
        }
        $node_count++;
        if ( $node_count > self::MAX_IMPORT_NODES ) {
            return false;
        }
        if ( ! is_array( $value ) ) {
            return is_null( $value ) || is_scalar( $value );
        }
        foreach ( $value as $key => $child ) {
            if (
                is_string( $key )
                && ( strlen( $key ) > 128 || preg_match( '/[\x00-\x1F\x7F]/', $key ) )
            ) {
                return false;
            }
            if ( ! $this->validate_import_tree( $child, $node_count, $depth + 1 ) ) {
                return false;
            }
        }
        return true;
    }

    private function read_collection( $payload, $name, $maximum ) {
        $items = $payload[ $name ] ?? array();
        if ( ! is_array( $items ) || ! array_is_list( $items ) || array_filter( $items, static fn( $item ) => ! is_array( $item ) ) ) {
            Community_Tour_Tour_Write_Service::fail( 'invalid_import', sprintf(
                /* translators: %s: name of the list */
                __( '“%s” could not be read, so nothing was imported.', 'community-tour' ),
                self::file_collection_name( $name )
            ), 400 );
        }
        Community_Tour_Stop_Payload_Service::limit( $items, $maximum, self::file_collection_name( $name ) );

        return $items;
    }

    private static function tour_collection_name( $name ) {
        $names = array(
            'days'        => __( 'Days in this tour', 'community-tour' ),
            'stops'       => __( 'Stops in this tour', 'community-tour' ),
            'media'       => __( 'Media files in this tour', 'community-tour' ),
            'stories'     => __( 'Stories in this tour', 'community-tour' ),
            'story_likes' => __( 'Story likes in this tour', 'community-tour' ),
        );

        return $names[ $name ];
    }

    private static function file_collection_name( $name ) {
        $names = array(
            'days'        => __( 'Days in this file', 'community-tour' ),
            'stops'       => __( 'Stops in this file', 'community-tour' ),
            'media'       => __( 'Media files in this file', 'community-tour' ),
            'stories'     => __( 'Stories in this file', 'community-tour' ),
            'story_likes' => __( 'Story likes in this file', 'community-tour' ),
        );

        return $names[ $name ];
    }

    /**
     * Numeric ids of photos mean nothing on another site, so photos are found by their address.
     */
    private function import_media( $value ) {
        $media = array();
        foreach ( Community_Tour_Stop_Payload_Service::read_list( $value, PHP_INT_MAX, __( 'Photos and videos', 'community-tour' ) ) as $item ) {
            if ( ! is_array( $item ) || empty( $item['url'] ) ) {
                continue;
            }
            unset( $item['id'], $item['media_id'] );
            foreach ( array( 'url', 'thumb_url', 'large_url', 'card_url', 'hero_url', 'poster_url' ) as $field ) {
                if ( isset( $item[ $field ] ) ) {
                    $item[ $field ] = esc_url_raw( (string) $item[ $field ] );
                }
            }
            $item = Community_Tour_Stop_Payload_Service::media_text( $item );
            $media[] = $this->is_own_address( $item['url'] )
                ? $this->upload_service->canonicalize_media_item_for_storage( $item, 0, true )
                : $item;
        }

        return wp_json_encode( $media );
    }

    private function import_images( $value ) {
        $images = array();
        foreach ( array_filter( array_map( 'trim', explode( ',', (string) $value ) ) ) as $url ) {
            $url = esc_url_raw( $url );
            $images[] = $this->is_own_address( $url )
                ? $this->upload_service->canonicalize_image_url_list( $url, 0, true )
                : $url;
        }

        return implode( ',', array_unique( array_filter( $images ) ) );
    }

    private function is_own_address( $url ) {
        return wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
    }

    /**
     * Users, groups and access settings belong to the site a tour comes from. Until somebody sets
     * them here, only administrators can open the imported tour.
     */
    private function prepare_import_tour( $tour ) {
        $tour_request = new WP_REST_Request( 'POST' );
        $allowed_fields = array(
            'name', 'year', 'description', 'custom_fields',
            'timezone', 'focus_current_stop_default', 'map_tile_url', 'map_provider_config', 'map_hide_labels',
            'disable_loading_screen', 'loading_min_time',
            'ack_enable', 'ack_title', 'ack_message', 'ack_button_text', 'enabled_views',
            'default_view', 'mobile_default_view', 'default_items_view', 'available_map_layers',
            'show_connecting_lines', 'group_proximate_stops', 'map_blur_effect', 'pin_style',
            'stop_type_labels', 'documents', 'content_sections', 'route_mode', 'route_geometry',
            'route_distance', 'map_annotations',
        );
        foreach ( array_intersect( $allowed_fields, array_keys( $tour ) ) as $field ) {
            $tour_request->set_param( $field, $tour[ $field ] );
        }

        $data = $this->payload_service->prepare_tour_data( $tour_request );
        if ( is_wp_error( $data ) ) {
            throw new Community_Tour_Tour_Write_Exception( $data );
        }
        $name = trim( (string) $data['name'] );
        if ( '' === $name ) {
            Community_Tour_Tour_Write_Service::fail( 'missing_name', __( 'The tour in this file has no name, so nothing was imported.', 'community-tour' ), 400 );
        }
        unset( $data['route_legs'] );

        return array_merge(
            $data,
            array(
                /* translators: 1: name of the tour, 2: date and time of the import */
                'name'                => sprintf( __( '%1$s (Imported %2$s)', 'community-tour' ), mb_substr( $name, 0, 470 ), wp_date( 'M d, H:i', null, new DateTimeZone( 'UTC' ) ) ),
                'slug'                => substr( sanitize_title( $name, 'tour' ), 0, 180 ) . '-imported-' . strtolower( wp_generate_password( 8, false, false ) ),
                'share_token'         => wp_generate_password( 24, false ),
                'loading_bg_url'      => $this->import_images( $tour['loading_bg_url'] ?? '' ),
                'loading_icon_url'    => 'none' === ( $tour['loading_icon_url'] ?? '' ) ? 'none' : $this->import_images( $tour['loading_icon_url'] ?? '' ),
                'bp_activity_enabled' => 0,
                'token_links_enabled' => 0,
            )
        );
    }

    private function import_day( $day, $tour_id ) {
        return array(
            'tour_id'    => $tour_id,
            'day_number' => max( 1, (int) ( $day['day_number'] ?? 1 ) ),
            'image_url'  => $this->import_images( $day['image_url'] ?? '' ),
            'text_color' => $this->text_colour( $day ),
        ) + $this->stop_payload_service->day_columns( $day + array( 'color' => $day['bg_color'] ?? '' ) );
    }

    private function import_stop( $stop, $tour_id, $day_id ) {
        return array(
            'tour_id'    => $tour_id,
            'day_id'     => $day_id,
            'sort_order' => max( 0, (int) ( $stop['sort_order'] ?? 0 ) ),
            'image_url'  => $this->import_images( $stop['image_url'] ?? '' ),
            'media'      => $this->import_media( $stop['media'] ?? '' ),
            'text_color' => $this->text_colour( $stop ),
        ) + $this->stop_payload_service->stop_columns( $stop );
    }

    private function text_colour( $row ) {
        $colour = (string) ( $row['text_color'] ?? '' );

        return preg_match( '/^text-(?:white|black|[a-z]+-(?:50|[1-9]00))$/', $colour ) ? $colour : 'text-white';
    }

    private function import_story( $story, $tour_id, $stop_id, $parent_id ) {
        $place = array( 'lat' => null, 'lng' => null );
        if ( is_numeric( $story['lat'] ?? null ) && is_numeric( $story['lng'] ?? null ) && abs( (float) $story['lat'] ) <= 90 && abs( (float) $story['lng'] ) <= 180 ) {
            $place = array( 'lat' => $story['lat'], 'lng' => $story['lng'] );
        }
        $created_at = (string) ( $story['created_at'] ?? '' );

        return $place + array(
            'tour_id'    => $tour_id,
            'stop_id'    => $stop_id,
            'parent_id'  => $parent_id,
            // The ids of people on another site would name strangers here.
            'user_id'    => get_current_user_id(),
            'content'    => wp_kses_post( (string) ( $story['content'] ?? '' ) ),
            'photo_url'  => $this->import_images( $story['photo_url'] ?? '' ),
            'media'      => $this->import_media( $story['media'] ?? '' ),
            'visibility' => 'participants_only' === ( $story['visibility'] ?? '' ) ? 'participants_only' : 'tour',
            'rating'     => min( 5, max( 0, (int) ( $story['rating'] ?? 0 ) ) ),
        ) + ( preg_match( '/^[1-9]\d{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $created_at ) && strtotime( $created_at ) ? array( 'created_at' => $created_at ) : array() );
    }

    public function import_tour( $request ) {
        if ( strlen( (string) $request->get_body() ) > self::MAX_IMPORT_BODY_BYTES ) {
            return new WP_Error( 'request_too_large', __( 'This file is larger than 16 MB, which is the limit for an import.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $limited = community_tour_rate_limit_request( 'tour_backup_import', 3, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity(
            'tour_backup_import_site',
            'site:' . home_url( '/' ),
            20,
            HOUR_IN_SECONDS
        );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $payload = $request->get_json_params();
        if ( ! is_array( $payload ) || ! is_array( $payload['tour'] ?? null ) || array_is_list( $payload['tour'] ) ) {
            return new WP_Error( 'invalid_import', __( 'This file is not a tour export, so nothing was imported.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( ! in_array( (int) ( $payload['format_version'] ?? 1 ), array( 1, self::FORMAT_VERSION ), true ) ) {
            return new WP_Error( 'unknown_format', __( 'This file was made by a newer version of Community Tours, so nothing was imported. Please update the plugin on this site first.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $imported = Community_Tour_Tour_Write_Service::transaction( fn() => $this->import( $payload ) );

        return is_wp_error( $imported ) ? $imported : rest_ensure_response( $imported );
    }

    private function import( $payload ) {
        $legs = $payload['tour']['route_legs'] ?? array();
        $legs = is_string( $legs ) ? json_decode( $legs, true ) : $legs;
        $legs = is_array( $legs ) ? $legs : array();
        unset( $payload['tour']['route_legs'] );
        $node_count = 0;
        // Route lines have limits of their own.
        if ( ! $this->validate_import_tree( $payload, $node_count ) ) {
            Community_Tour_Tour_Write_Service::fail( 'invalid_import_structure', __( 'This file is too complex or damaged, so nothing was imported.', 'community-tour' ), 413 );
        }
        $collections = array();
        foreach ( self::collection_limits() as $name => $maximum ) {
            $collections[ $name ] = $this->read_collection( $payload, $name, $maximum );
        }

        $tour_id = Community_Tour_Tour_Write_Service::insert( 'ct_tours', $this->prepare_import_tour( $payload['tour'] ), __( 'Tour', 'community-tour' ) );
        $days = array();
        foreach ( $collections['days'] as $day ) {
            $days[ (int) ( $day['id'] ?? 0 ) ] = Community_Tour_Tour_Write_Service::insert(
                'ct_tour_days',
                $this->import_day( $day, $tour_id ),
                /* translators: %s: number of the day */
                sprintf( __( 'Day %s', 'community-tour' ), $day['day_number'] ?? 0 )
            );
        }
        $stops = array();
        foreach ( $collections['stops'] as $stop ) {
            $stops[ (int) ( $stop['id'] ?? 0 ) ] = Community_Tour_Tour_Write_Service::insert(
                'ct_tour_stops',
                $this->import_stop( $stop, $tour_id, $days[ (int) ( $stop['day_id'] ?? 0 ) ] ?? 0 ),
                /* translators: %s: title of the stop */
                sprintf( __( 'Stop “%s”', 'community-tour' ), mb_substr( (string) ( $stop['title'] ?? '' ), 0, 80 ) )
            );
        }
        $imported_legs = $this->import_legs( $legs, $tour_id, $stops );
        $stories = $this->import_stories( $collections['stories'], $tour_id, $stops );

        return array(
            'success'                => true,
            'tour_id'                => $tour_id,
            'imported_days'          => count( $days ),
            'imported_stops'         => count( $stops ),
            'imported_stories'       => $stories['imported'],
            'requires_access_review' => true,
            'skipped_media_rows'     => count( $collections['media'] ),
            'skipped_story_likes'    => count( $collections['story_likes'] ),
            'notes'                  => $this->describe_gaps( $collections, count( $legs ) - $imported_legs, $stories ),
        );
    }

    private function import_legs( $legs, $tour_id, $stops ) {
        $imported = 0;
        foreach ( $legs as $key => $leg ) {
            $clean = $this->payload_service->sanitize_route_legs_for_storage( array( $key => $leg ) );
            if ( is_wp_error( $clean ) ) {
                throw new Community_Tour_Tour_Write_Exception( $clean );
            }
            list( $origin, $destination ) = array_map( 'intval', explode( '_', (string) $key ) ) + array( 0, 0 );
            $clean = json_decode( $clean, true )[ $key ] ?? null;
            if ( $clean && isset( $stops[ $origin ], $stops[ $destination ] ) ) {
                Community_Tour_Tour_Write_Service::insert(
                    'ct_route_legs',
                    array(
                        'tour_id'             => $tour_id,
                        'origin_stop_id'      => $stops[ $origin ],
                        'destination_stop_id' => $stops[ $destination ],
                    ) + $clean,
                    __( 'Route line', 'community-tour' )
                );
                $imported++;
            }
        }

        return $imported;
    }

    /**
     * Stories of a stop that no longer exists go to the tour, as they do when a stop is deleted.
     */
    private function import_stories( $stories, $tour_id, $stops ) {
        $imported = array();
        $without_stop = 0;
        // A reply is stored after the story it answers.
        usort( $stories, static fn( $a, $b ) => (int) ! empty( $a['parent_id'] ) <=> (int) ! empty( $b['parent_id'] ) );
        foreach ( $stories as $story ) {
            $parent_id = (int) ( $story['parent_id'] ?? 0 );
            if ( $parent_id > 0 && ! isset( $imported[ $parent_id ] ) ) {
                continue;
            }
            $stop_id = (int) ( $story['stop_id'] ?? 0 );
            $without_stop += $stop_id > 0 && ! isset( $stops[ $stop_id ] ) ? 1 : 0;
            $imported[ (int) ( $story['id'] ?? 0 ) ] = Community_Tour_Tour_Write_Service::insert(
                'ct_stories',
                $this->import_story( $story, $tour_id, $stops[ $stop_id ] ?? 0, $imported[ $parent_id ] ?? 0 ),
                __( 'Story', 'community-tour' )
            );
        }

        return array( 'imported' => count( $imported ), 'without_stop' => $without_stop );
    }

    /**
     * @return string[] What differs from the original, in words for the person importing.
     */
    private function describe_gaps( $collections, $missing_legs, $stories ) {
        $missing_replies = count( $collections['stories'] ) - $stories['imported'];
        $notes = array(
            __( 'Access settings, editors and participants were not copied. Only administrators can open this tour until you change that in its settings.', 'community-tour' ),
            __( 'The help pages of the original tour were not copied.', 'community-tour' ),
        );
        $counted = array(
            /* translators: %s: how many */
            array( count( $collections['media'] ), __( 'Photos and videos were not copied as files (%s in the original). The new tour shows them from where they are now, so they disappear if they are deleted there.', 'community-tour' ) ),
            /* translators: %s: how many */
            array( $stories['imported'], __( 'Stories were copied under your name, because the people who wrote them may not have an account here (%s in total).', 'community-tour' ) ),
            /* translators: %s: how many */
            array( count( $collections['story_likes'] ), __( 'Likes were not copied (%s in the original).', 'community-tour' ) ),
            /* translators: %s: how many */
            array( $stories['without_stop'], __( 'Some stories belonged to a stop that no longer exists, and now belong to the whole tour (%s in total).', 'community-tour' ) ),
            /* translators: %s: how many */
            array( $missing_replies, __( 'Some replies were not copied, because the story they answer is not in the file (%s in total).', 'community-tour' ) ),
            /* translators: %s: how many */
            array( $missing_legs, __( 'Some route lines were not copied, because one of their stops is not in the file (%s in total).', 'community-tour' ) ),
        );
        foreach ( $counted as list( $count, $text ) ) {
            if ( $count > 0 ) {
                $notes[] = sprintf( $text, number_format_i18n( $count ) );
            }
        }

        return $notes;
    }
}
