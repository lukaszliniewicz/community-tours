<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns story-media mutation and storage normalization.
 */
class Community_Tour_Story_Media_Service {
    private const MAX_STORY_MEDIA_ITEMS = 20;
    private const MAX_STORY_MEDIA_BYTES = 60 * 1024;
    private const MAX_STORY_ANNOTATION_BYTES = 32 * 1024;
    private const MAX_ANNOTATION_ELEMENTS = 80;
    private const MAX_ANNOTATION_TEXT_LENGTH = 500;
    private const MEDIA_SOURCE_FIELDS = array( 'id', 'media_id', 'url', 'thumb_url', 'large_url', 'card_url', 'hero_url', 'poster_url', 'type' );

    private $upload_service;
    private $write_policy;

    public function __construct( $upload_service, $write_policy ) {
        $this->upload_service = $upload_service;
        $this->write_policy = $write_policy;
    }

    public function rotate_story_media( $request ) {
        $story_id = (int) $request['id'];
        $angle = (int) $request->get_param( 'angle' );
        $user_id = get_current_user_id();

        $story = $this->write_policy->get_story_row( $story_id );
        if ( ! $story ) {
            return new WP_Error( 'not_found', __( 'Story not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if ( ! $this->write_policy->can_current_user_view_story( $story, $request ) ) {
            return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if ( (int) $story['user_id'] !== (int) $user_id && ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'forbidden', __( 'Only the story author or an administrator can rotate this image.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $media = $this->decode_media( $story['media'] );
        $media_index = $this->has_media_reference( $request )
            ? $this->find_media_index( $media, $request->get_param( 'media_id' ), $request->get_param( 'media_url' ), (int) $story['tour_id'] )
            : (int) $request['media_index'];
        if ( null === $media_index || ! isset( $media[ $media_index ] ) || ! is_array( $media[ $media_index ] ) ) {
            return new WP_Error( 'media_not_found', __( 'This photo is no longer in the story. Reload the page and try again.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $item = $media[ $media_index ];
        $type = isset( $item['type'] ) ? sanitize_text_field( $item['type'] ) : 'image';
        if ( 'image' !== $type ) {
            return new WP_Error( 'invalid_media_type', __( 'Only images can be rotated.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $source_url = ! empty( $item['url'] ) ? $item['url'] : ( ! empty( $item['large_url'] ) ? $item['large_url'] : '' );
        if ( empty( $source_url ) ) {
            return new WP_Error( 'missing_media_url', __( 'Media item does not have an image URL.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $media_id = $this->get_media_id( $item );
        if ( $media_id <= 0 ) {
            return new WP_Error( 'media_not_registered', __( 'Only registered media can be rotated.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $limited = $this->write_policy->check_write_rate( 'story_media_rotation', 20, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $media_limited = community_tour_rate_limit_identity(
            'story_media_rotation_item',
            'user:' . $user_id . ':media:' . $media_id,
            6,
            HOUR_IN_SECONDS
        );
        if ( is_wp_error( $media_limited ) ) {
            return $media_limited;
        }

        $rotation = $this->upload_service->rotate_image_by_url(
            $source_url,
            $angle,
            $media_id,
            (int) $story['tour_id']
        );
        if ( is_wp_error( $rotation ) ) {
            return $rotation;
        }

        // Rotation takes long enough for the story to be edited meanwhile, so
        // the result is written to the current media list, not the one read above.
        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        $story = $this->get_story_for_update( $story_id );
        $media = $story ? $this->decode_media( $story['media'] ) : array();
        $updated = false;
        foreach ( $media as $current_index => $current_item ) {
            if ( ! is_array( $current_item ) || $this->get_media_id( $current_item ) !== $media_id ) {
                continue;
            }
            $media_index = $current_index;
            $media[ $current_index ] = array_merge(
                $current_item,
                array(
                    'url'         => $rotation['url'],
                    'thumb_url'   => $rotation['thumb_url'],
                    'large_url'   => $rotation['large_url'],
                    'type'        => 'image',
                    'rotatedAt'   => $rotation['rotatedAt'],
                    'orientation' => 1,
                )
            );
            $updated = $this->save_media( $story_id, $media );
            break;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed statements
        $wpdb->query( $updated ? 'COMMIT' : 'ROLLBACK' );
        if ( ! $updated ) {
            return new WP_Error( 'rotation_update_failed', __( 'Image rotated, but the story could not be updated.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return rest_ensure_response(
            array(
                'success' => true,
                'media'   => $media[ $media_index ],
                'index'   => $media_index,
            )
        );
    }

    public function move_story_media( $request ) {
        $limited = $this->write_policy->check_write_rate( 'story_media_move', 30, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        if ( ! $this->has_media_reference( $request ) ) {
            return new WP_Error( 'media_reference_required', __( 'Reload the page before moving photos.', 'community-tour' ), array( 'status' => 400 ) );
        }

        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        $result = $this->move_media_to_stop( $request );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed statements
        $wpdb->query( is_wp_error( $result ) ? 'ROLLBACK' : 'COMMIT' );

        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /**
     * Move one media item. Runs inside the caller's transaction.
     *
     * @param WP_REST_Request $request
     * @return array|WP_Error
     */
    private function move_media_to_stop( $request ) {
        global $wpdb;
        $story_id = (int) $request['id'];
        $target_stop_id = (int) $request->get_param( 'target_stop_id' );
        $user_id = get_current_user_id();
        $save_error = new WP_Error( 'move_media_failed', __( 'The photo could not be moved. Nothing was changed. Please try again.', 'community-tour' ), array( 'status' => 500 ) );

        $story = $this->get_story_for_update( $story_id );
        if ( ! $story ) {
            return new WP_Error( 'not_found', __( 'Story not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if (
            ! $this->write_policy->can_current_user_view_story( $story, $request )
            || (
                (int) $story['user_id'] !== (int) $user_id
                && ! $this->write_policy->is_tour_editor( $story['tour_id'], $user_id )
            )
        ) {
            return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if ( (int) $story['parent_id'] > 0 ) {
            return new WP_Error( 'reply_media_not_movable', __( 'Photos in a reply stay with the story it answers. Move the story instead.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $target_validation = $this->write_policy->validate_stop_for_tour( $target_stop_id, (int) $story['tour_id'] );
        if ( is_wp_error( $target_validation ) ) {
            return $target_validation;
        }

        $media = $this->decode_media( $story['media'] );
        $media_index = $this->find_media_index( $media, $request->get_param( 'media_id' ), $request->get_param( 'media_url' ), (int) $story['tour_id'] );
        if ( null === $media_index ) {
            return new WP_Error( 'media_not_found', __( 'This photo is no longer in the story. Reload the page and try again.', 'community-tour' ), array( 'status' => 409 ) );
        }
        if ( (int) $story['stop_id'] === $target_stop_id ) {
            return array( 'success' => true, 'unchanged' => true, 'story_id' => $story_id );
        }

        if (
            1 === count( $media )
            && empty( $story['photo_url'] )
            && ! $this->write_policy->has_visible_content( $story['content'] )
        ) {
            $moved = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}ct_stories SET stop_id = %d WHERE id = %d OR parent_id = %d",
                    $target_stop_id,
                    $story_id,
                    $story_id
                )
            );
            return false === $moved
                ? $save_error
                : array( 'success' => true, 'story_id' => $story_id );
        }

        $visibility = Community_Tour_Story_Access_Service::get_effective_story_visibility( $story );
        $target_story = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_stories
                WHERE stop_id = %d AND user_id = %d AND parent_id = 0 AND visibility = %s
                ORDER BY created_at DESC, id DESC
                LIMIT 1 FOR UPDATE",
                $target_stop_id,
                (int) $story['user_id'],
                $visibility
            ),
            ARRAY_A
        );

        $moved_items = array_splice( $media, $media_index, 1 );
        if ( $target_story ) {
            $target_id = (int) $target_story['id'];
            $target_media = array_merge( $this->decode_media( $target_story['media'] ), $moved_items );
            if (
                count( $target_media ) > self::MAX_STORY_MEDIA_ITEMS
                || strlen( (string) wp_json_encode( $target_media ) ) > self::MAX_STORY_MEDIA_BYTES
            ) {
                return new WP_Error( 'destination_story_full', __( 'The story at that stop has no room for another photo, so nothing was moved.', 'community-tour' ), array( 'status' => 413 ) );
            }
            if ( ! $this->save_media( $target_id, $target_media ) ) {
                return $save_error;
            }
        } else {
            $access = $this->write_policy->get_access_matrix( (int) $story['tour_id'], $request );
            if ( empty( $access['can_post_story'] ) ) {
                return new WP_Error( 'forbidden', __( 'You are not authorized to post stories to this tour.', 'community-tour' ), array( 'status' => 403 ) );
            }
            $inserted = $wpdb->insert(
                $wpdb->prefix . 'ct_stories',
                array(
                    'tour_id'    => (int) $story['tour_id'],
                    'stop_id'    => $target_stop_id,
                    'user_id'    => (int) $story['user_id'],
                    'content'    => '',
                    'media'      => wp_json_encode( $moved_items ),
                    'visibility' => $visibility,
                    'created_at' => $story['created_at'],
                )
            );
            if ( ! $inserted ) {
                return $save_error;
            }
            $target_id = (int) $wpdb->insert_id;
        }

        return $this->save_media( $story_id, $media )
            ? array( 'success' => true, 'story_id' => $target_id )
            : $save_error;
    }

    private function get_story_for_update( $story_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d FOR UPDATE", $story_id ),
            ARRAY_A
        );
    }

    private function save_media( $story_id, $media ) {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'ct_stories',
            array( 'media' => wp_json_encode( array_values( $media ) ) ),
            array( 'id' => $story_id )
        );
    }

    private function decode_media( $media ) {
        $decoded = json_decode( (string) $media, true );
        return is_array( $decoded ) ? array_values( $decoded ) : array();
    }

    private function get_media_id( $item ) {
        return ! empty( $item['media_id'] ) ? (int) $item['media_id'] : (int) ( $item['id'] ?? 0 );
    }

    private function has_media_reference( $request ) {
        return absint( $request->get_param( 'media_id' ) ) > 0
            || '' !== (string) $request->get_param( 'media_url' );
    }

    /**
     * Find the item the client named. Positions differ between the stored list
     * and what a reader sees, so an index alone never identifies a photo.
     *
     * @param array  $media
     * @param mixed  $wanted_id
     * @param mixed  $wanted_url
     * @param int    $tour_id
     * @return int|null
     */
    private function find_media_index( $media, $wanted_id, $wanted_url, $tour_id ) {
        $wanted_id = absint( $wanted_id );
        $wanted_url = $this->comparable_url( $wanted_url );

        foreach ( $media as $index => $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $item_id = $this->get_media_id( $item );
            if ( $wanted_id > 0 && $item_id <= 0 ) {
                $item_id = $this->get_media_id( $this->upload_service->canonicalize_media_item_for_storage( $item, $tour_id ) );
            }
            if ( $wanted_id > 0 && $item_id > 0 ) {
                if ( $item_id === $wanted_id ) {
                    return $index;
                }
                continue;
            }
            foreach ( array( 'url', 'large_url', 'thumb_url' ) as $field ) {
                if ( '' !== $wanted_url && $wanted_url === $this->comparable_url( $item[ $field ] ?? '' ) ) {
                    return $index;
                }
            }
        }
        return null;
    }

    private function comparable_url( $url ) {
        $path = (string) preg_replace( '/[?#].*$/', '', (string) $url );
        return strtolower( (string) preg_replace( '/-(thumb|large|card|hero)(\.[a-z0-9]+)$/i', '$2', $path ) );
    }

    /**
     * Normalise submitted media for storage.
     *
     * Items the story already holds keep their stored source, so an editor who
     * may not reference someone's upload can still correct the text around it.
     *
     * @param mixed $media_raw
     * @param int   $tour_id
     * @param mixed $stored_json Media JSON the story holds now.
     * @return string|WP_Error
     */
    public function sanitize_media( $media_raw, $tour_id = 0, $stored_json = '' ) {
        $stored_media = $this->decode_media( $stored_json );
        $media_sanitized = array();
        if ( is_array( $media_raw ) ) {
            foreach ( array_slice( $media_raw, 0, self::MAX_STORY_MEDIA_ITEMS ) as $media_item ) {
                $media_item = is_array( $media_item ) ? $media_item : array();
                $stored_index = $this->find_media_index( $stored_media, $this->get_media_id( $media_item ), $media_item['url'] ?? '', $tour_id );
                $is_stored = null !== $stored_index;
                if ( $is_stored ) {
                    $source_fields = array_flip( self::MEDIA_SOURCE_FIELDS );
                    $media_item = array_merge(
                        array_diff_key( $media_item, $source_fields ),
                        array_intersect_key( $stored_media[ $stored_index ], $source_fields )
                    );
                }
                $normalized_media = $this->upload_service->canonicalize_media_item_for_storage( $media_item, $tour_id, $is_stored );
                if ( empty( $normalized_media['url'] ) ) {
                    if ( ! $is_stored ) {
                        return new WP_Error(
                            'story_media_unavailable',
                            __( 'One of the photos or videos is no longer available, so nothing was saved. Remove it or upload it again.', 'community-tour' ),
                            array(
                                'status'   => 400,
                                'media_id' => $this->get_media_id( $media_item ),
                            )
                        );
                    }
                    $normalized_media = $media_item;
                }

                $item = array(
                    'id'        => isset( $normalized_media['id'] ) ? (int) $normalized_media['id'] : ( isset( $normalized_media['media_id'] ) ? (int) $normalized_media['media_id'] : 0 ),
                    'media_id'  => isset( $normalized_media['media_id'] ) ? (int) $normalized_media['media_id'] : ( isset( $normalized_media['id'] ) ? (int) $normalized_media['id'] : 0 ),
                    'url'       => esc_url_raw( $normalized_media['url'] ?? '' ),
                    'thumb_url' => esc_url_raw( $normalized_media['thumb_url'] ?? '' ),
                    'large_url' => esc_url_raw( $normalized_media['large_url'] ?? '' ),
                    'type'      => substr( sanitize_text_field( $normalized_media['type'] ?? '' ), 0, 50 ),
                    'caption'   => mb_substr( sanitize_text_field( $normalized_media['caption'] ?? '' ), 0, 2000 ),
                );
                $this->copy_coordinates( $item, $normalized_media );
                $this->copy_capture_metadata( $item, $normalized_media );
                if ( isset( $normalized_media['annotations'] ) ) {
                    $annotations = $this->sanitize_annotations( $normalized_media['annotations'] );
                    if ( is_wp_error( $annotations ) ) {
                        return $annotations;
                    }
                    $item['annotations'] = $annotations;
                }
                $media_sanitized[] = $item;
            }
        }

        $encoded = wp_json_encode( $media_sanitized );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_STORY_MEDIA_BYTES ) {
            return new WP_Error(
                'story_media_too_large',
                __( 'The drawings and captions in this story are too large to save. Simplify or remove a drawing, then save again.', 'community-tour' ),
                array( 'status' => 413 )
            );
        }
        return $encoded;
    }

    private function copy_coordinates( &$item, $normalized_media ) {
        if ( isset( $normalized_media['lat'] ) && is_numeric( $normalized_media['lat'] ) ) {
            $lat = (float) $normalized_media['lat'];
            if ( $lat >= -90 && $lat <= 90 ) {
                $item['lat'] = $lat;
            }
        }
        if ( isset( $normalized_media['lng'] ) && is_numeric( $normalized_media['lng'] ) ) {
            $lng = (float) $normalized_media['lng'];
            if ( $lng >= -180 && $lng <= 180 ) {
                $item['lng'] = $lng;
            }
        }
    }

    private function copy_capture_metadata( &$item, $normalized_media ) {
        if (
            ! empty( $normalized_media['capturedDate'] )
            && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $normalized_media['capturedDate'] )
        ) {
            $item['capturedDate'] = sanitize_text_field( $normalized_media['capturedDate'] );
        }
        if ( isset( $normalized_media['capturedMinutes'] ) && is_numeric( $normalized_media['capturedMinutes'] ) ) {
            $minutes = (int) $normalized_media['capturedMinutes'];
            if ( $minutes >= 0 && $minutes < 1440 ) {
                $item['capturedMinutes'] = $minutes;
            }
        }
        if ( isset( $normalized_media['captureCandidates'] ) && is_array( $normalized_media['captureCandidates'] ) ) {
            $candidates = array();
            foreach ( array_slice( $normalized_media['captureCandidates'], 0, 8 ) as $candidate ) {
                if (
                    ! is_array( $candidate )
                    || empty( $candidate['date'] )
                    || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $candidate['date'] )
                ) {
                    continue;
                }
                $candidate_item = array( 'date' => sanitize_text_field( $candidate['date'] ) );
                if ( isset( $candidate['minutes'] ) && is_numeric( $candidate['minutes'] ) ) {
                    $minutes = (int) $candidate['minutes'];
                    if ( $minutes >= 0 && $minutes < 1440 ) {
                        $candidate_item['minutes'] = $minutes;
                    }
                }
                if ( ! empty( $candidate['source'] ) ) {
                    $candidate_item['source'] = substr( sanitize_text_field( $candidate['source'] ), 0, 100 );
                }
                $candidates[] = $candidate_item;
            }
            if ( ! empty( $candidates ) ) {
                $item['captureCandidates'] = $candidates;
            }
        }
        if ( isset( $normalized_media['orientation'] ) && is_numeric( $normalized_media['orientation'] ) ) {
            $orientation = (int) $normalized_media['orientation'];
            if ( $orientation >= 1 && $orientation <= 8 ) {
                $item['orientation'] = $orientation;
            }
        }
        if ( ! empty( $normalized_media['rotatedAt'] ) ) {
            $item['rotatedAt'] = substr( sanitize_text_field( $normalized_media['rotatedAt'] ), 0, 64 );
        }
    }

    /**
     * Store a drawing whole or refuse it; a drawing is never shortened.
     *
     * @param mixed $annotations
     * @return array|null|WP_Error
     */
    private function sanitize_annotations( $annotations ) {
        if ( ! is_array( $annotations ) ) {
            return null;
        }

        $elements_raw = array();
        if ( isset( $annotations['elements'] ) && is_array( $annotations['elements'] ) ) {
            $elements_raw = $annotations['elements'];
        } elseif ( isset( $annotations['paths'] ) && is_array( $annotations['paths'] ) ) {
            foreach ( $annotations['paths'] as $path ) {
                $elements_raw[] = array_merge(
                    array( 'type' => 'path' ),
                    is_array( $path ) ? $path : array()
                );
            }
        }
        if ( count( $elements_raw ) > self::MAX_ANNOTATION_ELEMENTS ) {
            return new WP_Error(
                'annotations_too_many',
                sprintf( 'A photo can hold at most %d drawings and labels. Remove some, then save again.', self::MAX_ANNOTATION_ELEMENTS ),
                array( 'status' => 413 )
            );
        }

        $elements = array();
        foreach ( $elements_raw as $element ) {
            if ( is_array( $element ) && mb_strlen( (string) ( $element['text'] ?? '' ) ) > self::MAX_ANNOTATION_TEXT_LENGTH ) {
                return new WP_Error(
                    'annotation_text_too_long',
                    sprintf( 'A label on a photo can hold at most %d characters. Shorten it, then save again.', self::MAX_ANNOTATION_TEXT_LENGTH ),
                    array( 'status' => 413 )
                );
            }
            $sanitized = $this->sanitize_annotation_element( $element );
            if ( $sanitized ) {
                $elements[] = $sanitized;
            }
        }

        $sanitized = array(
            'viewBox'  => sanitize_text_field( $annotations['viewBox'] ?? '0 0 1000 1000' ),
            'elements' => $elements,
        );
        $sanitized_json = wp_json_encode( $sanitized );
        if ( ! is_string( $sanitized_json ) || strlen( $sanitized_json ) > self::MAX_STORY_ANNOTATION_BYTES ) {
            return new WP_Error(
                'annotations_too_large',
                __( 'The drawing on a photo is too detailed to save. Remove some lines, then save again.', 'community-tour' ),
                array( 'status' => 413 )
            );
        }
        return $sanitized;
    }

    /**
     * A tenth of an image pixel is invisible, and pointer positions arrive with
     * up to fourteen decimals, which is what used to exhaust the limits.
     */
    private function round_path( $path ) {
        return (string) preg_replace_callback(
            '/-?\d+\.\d+/',
            static fn( $match ) => (string) round( (float) $match[0], 1 ),
            sanitize_text_field( $path )
        );
    }

    private function sanitize_annotation_element( $element ) {
        if ( ! is_array( $element ) || empty( $element['type'] ) ) {
            return null;
        }

        $type = strtolower( sanitize_key( $element['type'] ) );
        $color = isset( $element['color'] ) ? sanitize_hex_color( $element['color'] ) : '#ef4444';
        $base = array(
            'id'          => isset( $element['id'] ) ? sanitize_key( $element['id'] ) : '',
            'type'        => $type,
            'color'       => $color ? $color : '#ef4444',
            'strokeWidth' => isset( $element['strokeWidth'] ) ? min( 32, max( 1, (float) $element['strokeWidth'] ) ) : 6,
        );
        if ( array_key_exists( 'shadow', $element ) ) {
            $shadow = $element['shadow'];
            $base['shadow'] = ! (
                false === $shadow
                || 0 === $shadow
                || '0' === $shadow
                || 'false' === strtolower( (string) $shadow )
            );
        }

        if ( 'path' === $type ) {
            return array_merge( $base, array( 'd' => $this->round_path( $element['d'] ?? '' ) ) );
        }
        if ( 'rect' === $type ) {
            return array_merge( $base, $this->numeric_fields( $element, array( 'x', 'y', 'w', 'h' ) ) );
        }
        if ( 'circle' === $type ) {
            return array_merge( $base, $this->numeric_fields( $element, array( 'cx', 'cy', 'r' ) ) );
        }
        if ( 'arrow' === $type ) {
            return array_merge( $base, $this->numeric_fields( $element, array( 'x1', 'y1', 'x2', 'y2' ) ) );
        }
        if ( 'arrowtext' === $type ) {
            return array_merge(
                $base,
                $this->numeric_fields( $element, array( 'x1', 'y1', 'x2', 'y2' ) ),
                array(
                    'type'            => 'arrowText',
                    'boxX'            => (float) ( $element['boxX'] ?? $element['x'] ?? 0 ),
                    'boxY'            => (float) ( $element['boxY'] ?? $element['y'] ?? 0 ),
                    'boxW'            => (float) ( $element['boxW'] ?? $element['w'] ?? 260 ),
                    'boxH'            => (float) ( $element['boxH'] ?? $element['h'] ?? 110 ),
                    'text'            => sanitize_textarea_field( $element['text'] ?? '' ),
                    'fontSize'        => isset( $element['fontSize'] ) ? min( 160, max( 10, (float) $element['fontSize'] ) ) : 42,
                    'backgroundColor' => sanitize_text_field( $element['backgroundColor'] ?? 'rgba(15, 23, 42, 0.72)' ),
                    'padding'         => isset( $element['padding'] ) ? min( 60, max( 0, (float) $element['padding'] ) ) : 12,
                )
            );
        }
        if ( 'text' === $type ) {
            return array_merge(
                $base,
                $this->numeric_fields( $element, array( 'x', 'y' ) ),
                array(
                    'text'     => sanitize_text_field( $element['text'] ?? '' ),
                    'fontSize' => isset( $element['fontSize'] ) ? min( 160, max( 10, (float) $element['fontSize'] ) ) : 42,
                )
            );
        }
        if ( 'textbox' === $type ) {
            return array_merge(
                $base,
                $this->numeric_fields( $element, array( 'x', 'y', 'w', 'h' ) ),
                array(
                    'text'            => sanitize_textarea_field( $element['text'] ?? '' ),
                    'fontSize'        => isset( $element['fontSize'] ) ? min( 160, max( 10, (float) $element['fontSize'] ) ) : 42,
                    'backgroundColor' => sanitize_text_field( $element['backgroundColor'] ?? 'rgba(15, 23, 42, 0.72)' ),
                    'padding'         => isset( $element['padding'] ) ? min( 60, max( 0, (float) $element['padding'] ) ) : 12,
                )
            );
        }
        return null;
    }

    private function numeric_fields( $source, $keys ) {
        $result = array();
        foreach ( $keys as $key ) {
            $result[ $key ] = round( (float) ( $source[ $key ] ?? 0 ), 1 );
        }
        return $result;
    }
}
