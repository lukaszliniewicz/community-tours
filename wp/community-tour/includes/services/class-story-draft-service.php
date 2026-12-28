<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns persisted batch-story drafts and their per-user quotas.
 */
class Community_Tour_Story_Draft_Service {
    private const MAX_DRAFTS_PER_USER_TOUR = 20;
    private const MAX_DRAFT_BYTES_PER_USER_TOUR = 20 * 1024 * 1024;

    private $write_policy;
    private $upload_service;

    public function __construct( $write_policy, $upload_service ) {
        $this->write_policy = $write_policy;
        $this->upload_service = $upload_service;
    }

    public function get_draft_row( $draft_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_story_batch_drafts WHERE id = %d",
                absint( $draft_id )
            ),
            ARRAY_A
        );
    }

    public function can_manage_draft( $draft, $user_id ) {
        // Nobody else has seen it yet, so not even an organiser may open it.
        return $draft && $user_id && (int) $draft['user_id'] === (int) $user_id;
    }

    public function list_drafts( $request ) {
        global $wpdb;
        $tour_id = (int) $request['id'];
        $user_id = get_current_user_id();
        $access = $this->write_policy->get_access_matrix( $tour_id, $request );
        if ( empty( $access['can_view'] ) ) {
            return new WP_Error( 'forbidden', __( 'You cannot view drafts for this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $drafts = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_story_batch_drafts
                WHERE tour_id = %d AND user_id = %d
                ORDER BY updated_at DESC LIMIT %d",
                $tour_id,
                $user_id,
                self::MAX_DRAFTS_PER_USER_TOUR
            ),
            ARRAY_A
        );

        return rest_ensure_response(
            array_map(
                function( $draft ) {
                    return $this->prepare_response( $draft );
                },
                $drafts ? $drafts : array()
            )
        );
    }

    public function create_draft( $request ) {
        $limited = $this->write_policy->check_write_rate( 'story_draft_create', 20, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        global $wpdb;
        $tour_id = (int) $request['id'];
        $user_id = get_current_user_id();
        $access = $this->write_policy->get_access_matrix( $tour_id, $request );
        if ( empty( $access['can_post_story'] ) ) {
            return new WP_Error( 'forbidden', __( 'You are not authorized to save story drafts for this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $prepared_state = $this->write_policy->prepare_draft_state( $request->get_param( 'state' ) );
        if ( is_wp_error( $prepared_state ) ) {
            return $prepared_state;
        }

        $usage = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS draft_count, COALESCE(SUM(OCTET_LENGTH(state)), 0) AS state_bytes
                FROM {$wpdb->prefix}ct_story_batch_drafts
                WHERE tour_id = %d AND user_id = %d",
                $tour_id,
                $user_id
            ),
            ARRAY_A
        );
        if (
            (int) ( $usage['draft_count'] ?? 0 ) >= self::MAX_DRAFTS_PER_USER_TOUR
            || (int) ( $usage['state_bytes'] ?? 0 ) + strlen( $prepared_state['json'] ) > self::MAX_DRAFT_BYTES_PER_USER_TOUR
        ) {
            return new WP_Error( 'draft_quota_exceeded', __( 'Your saved-draft quota for this tour has been reached.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $now = current_time( 'mysql' );
        $inserted = $wpdb->insert(
            $wpdb->prefix . 'ct_story_batch_drafts',
            array(
                'tour_id'    => $tour_id,
                'user_id'    => $user_id,
                'title'      => sanitize_text_field( $request->get_param( 'title' ) ?: __( 'Batch story draft', 'community-tour' ) ),
                'state'      => $prepared_state['json'],
                'media_ids'  => implode( ',', $prepared_state['ids'] ),
                'created_at' => $now,
                'updated_at' => $now,
            ),
            array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
        );
        if ( false === $inserted ) {
            return new WP_Error( 'db_error', __( 'Unable to save draft.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return rest_ensure_response(
            $this->prepare_response( $this->get_draft_row( $wpdb->insert_id ), $request )
        );
    }

    public function get_draft( $request ) {
        $draft = $this->get_draft_row( (int) $request['draft_id'] );
        if ( ! $draft ) {
            return new WP_Error( 'not_found', __( 'Draft not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if ( ! $this->can_manage_draft( $draft, get_current_user_id() ) ) {
            return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $access = $this->write_policy->get_access_matrix( (int) $draft['tour_id'], $request );
        if ( empty( $access['can_view'] ) ) {
            return new WP_Error( 'forbidden', __( 'You cannot view this draft.', 'community-tour' ), array( 'status' => 403 ) );
        }
        return rest_ensure_response( $this->prepare_response( $draft, $request ) );
    }

    public function update_draft( $request ) {
        $limited = $this->write_policy->check_write_rate( 'story_draft_update', 60, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        global $wpdb;
        $draft = $this->get_draft_row( (int) $request['draft_id'] );
        if ( ! $draft ) {
            return new WP_Error( 'not_found', __( 'Draft not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if ( ! $this->can_manage_draft( $draft, get_current_user_id() ) ) {
            return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $access = $this->write_policy->get_access_matrix( (int) $draft['tour_id'], $request );
        if ( empty( $access['can_post_story'] ) ) {
            return new WP_Error( 'forbidden', __( 'You are not authorized to update story drafts for this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $prepared_state = $this->write_policy->prepare_draft_state( $request->get_param( 'state' ) );
        if ( is_wp_error( $prepared_state ) ) {
            return $prepared_state;
        }
        $other_state_bytes = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(OCTET_LENGTH(state)), 0)
                FROM {$wpdb->prefix}ct_story_batch_drafts
                WHERE tour_id = %d AND user_id = %d AND id != %d",
                (int) $draft['tour_id'],
                (int) $draft['user_id'],
                (int) $draft['id']
            )
        );
        if ( $other_state_bytes + strlen( $prepared_state['json'] ) > self::MAX_DRAFT_BYTES_PER_USER_TOUR ) {
            return new WP_Error( 'draft_quota_exceeded', __( 'Your saved-draft quota for this tour has been reached.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $updated = $wpdb->update(
            $wpdb->prefix . 'ct_story_batch_drafts',
            array(
                'title'      => sanitize_text_field( $request->get_param( 'title' ) ?: $draft['title'] ),
                'state'      => $prepared_state['json'],
                'media_ids'  => implode( ',', $prepared_state['ids'] ),
                'updated_at' => current_time( 'mysql' ),
            ),
            array( 'id' => (int) $draft['id'] ),
            array( '%s', '%s', '%s', '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            return new WP_Error( 'db_error', __( 'Unable to update draft.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return rest_ensure_response(
            $this->prepare_response( $this->get_draft_row( (int) $draft['id'] ), $request )
        );
    }

    public function delete_draft( $request ) {
        global $wpdb;
        $draft = $this->get_draft_row( (int) $request['draft_id'] );
        if ( ! $draft ) {
            return new WP_Error( 'not_found', __( 'Draft not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if ( ! $this->can_manage_draft( $draft, get_current_user_id() ) ) {
            return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $wpdb->delete(
            $wpdb->prefix . 'ct_story_batch_drafts',
            array( 'id' => (int) $draft['id'] ),
            array( '%d' )
        );
        return rest_ensure_response( array( 'success' => true ) );
    }

    /**
     * @param array                $draft
     * @param WP_REST_Request|null $request Given when the reader opens the draft itself, not a list of drafts.
     */
    private function prepare_response( $draft, $request = null ) {
        $state = ! empty( $draft['state'] ) ? json_decode( $draft['state'], true ) : array();
        if ( ! is_array( $state ) ) {
            $state = array();
        }

        $response = array(
            'id'         => (int) $draft['id'],
            'tour_id'    => (int) $draft['tour_id'],
            'user_id'    => (int) $draft['user_id'],
            'title'      => (string) $draft['title'],
            'created_at' => $draft['created_at'],
            'updated_at' => $draft['updated_at'],
            'summary'    => $this->get_summary( $state ),
        );
        if ( $request ) {
            $response['state'] = $this->sign_photos( $state, $request, (int) $draft['tour_id'] );
        }
        return $response;
    }

    /**
     * Give the draft's photos addresses that load. A draft is whatever the
     * browser sent, so only photos the reader may use are signed; the others
     * keep the address that was saved.
     */
    private function sign_photos( $state, $request, $tour_id ) {
        if ( ! method_exists( $this->upload_service, 'sign_media_items_for_current_user' ) ) {
            return $state;
        }

        $files = isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array();
        $photos = array();
        foreach ( $files as $index => $file ) {
            if ( is_array( $file ) && isset( $file['uploadedMedia'] ) && is_array( $file['uploadedMedia'] ) && ! empty( $file['uploadedMedia']['media_id'] ) ) {
                $photos[ $index ] = $file['uploadedMedia'];
            }
        }
        if ( empty( $photos ) ) {
            return $state;
        }

        $signed = array_column(
            $this->upload_service->sign_media_items_for_current_user( array_values( $photos ), $request, $tour_id ),
            null,
            'media_id'
        );
        foreach ( $photos as $index => $photo ) {
            $addresses = array_intersect_key(
                $signed[ (int) $photo['media_id'] ] ?? array(),
                array_flip( array( 'url', 'thumb_url', 'large_url', 'card_url', 'hero_url' ) )
            );
            $state['files'][ $index ]['uploadedMedia'] = array_merge( $photo, $addresses );
        }
        return $state;
    }

    private function get_summary( $state ) {
        $files = isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array();
        $bucket_meta = isset( $state['bucketMeta'] ) && is_array( $state['bucketMeta'] ) ? $state['bucketMeta'] : array();
        $story_count = 0;
        foreach ( $bucket_meta as $meta ) {
            if ( is_array( $meta ) && ! empty( trim( (string) ( $meta['content'] ?? '' ) ) ) ) {
                $story_count++;
            }
        }

        $assigned_bucket_keys = array();
        foreach ( $files as $file ) {
            if ( ! is_array( $file ) ) {
                continue;
            }
            $manual_stop_id = array_key_exists( 'manualStopId', $file ) ? $file['manualStopId'] : null;
            if ( 'unassigned' === $manual_stop_id ) {
                continue;
            }
            if ( null === $manual_stop_id && empty( $file['lat'] ) && empty( $file['lng'] ) ) {
                continue;
            }
            $assigned_bucket_keys[] = 0 === (int) $manual_stop_id
                ? 'custom'
                : 'stop-' . (string) $manual_stop_id;
        }

        return array(
            'photo_count' => count( $files ),
            'story_count' => $story_count + count( array_unique( $assigned_bucket_keys ) ),
        );
    }
}
