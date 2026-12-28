<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Centralizes the authorization and input-boundary rules used by story writes.
 */
class Community_Tour_Story_Write_Policy {
    private const MAX_STORY_CONTENT_BYTES = 50000;
    private const MAX_DRAFT_STATE_BYTES = 2 * 1024 * 1024;
    private const MAX_DRAFT_NESTING = 12;
    private const MAX_DRAFT_NODES = 10000;
    private const MAX_DRAFT_FILES = 200;

    private $participant_membership_cache = array();

    public function is_tour_editor( $tour_id, $user_id ) {
        if ( ! is_user_logged_in() || $user_id <= 0 ) {
            return false;
        }
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        global $wpdb;
        $tour = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT bp_integration, bp_group_id, allowed_editors FROM {$wpdb->prefix}ct_tours WHERE id = %d",
                $tour_id
            )
        );
        if ( ! $tour ) {
            return false;
        }
        if ( $this->csv_list_contains_user( $tour->allowed_editors, $user_id ) ) {
            return true;
        }
        return (
            ! empty( $tour->bp_integration )
            && ! empty( $tour->bp_group_id )
            && function_exists( 'groups_is_user_admin' )
            && groups_is_user_admin( $user_id, $tour->bp_group_id )
        );
    }

    public function resolve_story_author_for_write( $tour_id, $request, $access ) {
        $current_user_id = get_current_user_id();
        $requested_author_id = absint( $request->get_param( 'author_user_id' ) );
        if ( $requested_author_id <= 0 || $requested_author_id === $current_user_id ) {
            return $current_user_id;
        }
        if ( empty( $access['can_edit'] ) ) {
            return new WP_Error( 'forbidden', __( 'Only tour editors can post as a participant.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if ( ! get_user_by( 'id', $requested_author_id ) ) {
            return new WP_Error( 'invalid_author', __( 'Selected participant was not found.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( ! $this->is_tour_participant_user( $tour_id, $requested_author_id ) ) {
            return new WP_Error( 'invalid_author', __( 'Selected author is not a participant on this tour.', 'community-tour' ), array( 'status' => 400 ) );
        }
        return $requested_author_id;
    }

    public function get_access_matrix( $tour_id, $request = null ) {
        return Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $request );
    }

    public function can_user_view_tour( $tour_id, $request ) {
        $access = $this->get_access_matrix( $tour_id, $request );
        return ! empty( $access['can_view'] );
    }

    public function get_story_row( $story_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d",
                absint( $story_id )
            ),
            ARRAY_A
        );
    }

    public function get_stop_tour_id( $stop_id ) {
        $stop_id = absint( $stop_id );
        if ( $stop_id <= 0 ) {
            return 0;
        }

        global $wpdb;
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT tour_id FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d",
                $stop_id
            )
        );
    }

    public function validate_stop_for_tour( $stop_id, $tour_id, $allow_zero = false ) {
        $stop_id = absint( $stop_id );

        return Community_Tour_Stop_Authorization_Service::validate_stop_for_tour(
            $stop_id,
            (int) $tour_id,
            $this->get_stop_tour_id( $stop_id ),
            (bool) $allow_zero
        );
    }

    public function check_write_rate( $bucket = 'story_write', $limit = 20, $window = 600 ) {
        $limited = community_tour_rate_limit_request( $bucket, $limit, $window );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        return community_tour_rate_limit_identity(
            $bucket . '_site',
            'site:' . home_url( '/' ),
            max( 100, $limit * 25 ),
            $window
        );
    }

    public function validate_story_content( $content ) {
        return strlen( (string) $content ) <= self::MAX_STORY_CONTENT_BYTES
            ? true
            : new WP_Error( 'story_content_too_large', __( 'Story content is too large.', 'community-tour' ), array( 'status' => 413 ) );
    }

    /**
     * Whether story HTML shows a reader anything. An empty editor still sends
     * markup such as `<p></p>` or `<p>&nbsp;</p>`.
     */
    public function has_visible_content( $content ) {
        $content = (string) $content;
        if ( preg_match( '/<(?:img|video|audio|iframe|embed|object)\b/i', $content ) ) {
            return true;
        }
        $text = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return '' !== preg_replace( '/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $text );
    }

    public function prepare_draft_state( $state ) {
        if ( ! is_array( $state ) ) {
            return new WP_Error( 'invalid_data', __( 'Draft state is required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( isset( $state['files'] ) && ( ! is_array( $state['files'] ) || count( $state['files'] ) > self::MAX_DRAFT_FILES ) ) {
            return new WP_Error( 'draft_file_limit', __( 'The draft contains too many files.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $stack = array( array( 'value' => $state, 'depth' => 0 ) );
        $ids = array();
        $nodes = 0;
        while ( ! empty( $stack ) ) {
            $node = array_pop( $stack );
            $nodes++;
            if ( $nodes > self::MAX_DRAFT_NODES || (int) $node['depth'] > self::MAX_DRAFT_NESTING ) {
                return new WP_Error( 'draft_structure_too_large', __( 'The draft structure is too large or deeply nested.', 'community-tour' ), array( 'status' => 413 ) );
            }
            foreach ( $node['value'] as $key => $item ) {
                if ( in_array( $key, array( 'id', 'media_id' ), true ) && is_numeric( $item ) ) {
                    $ids[] = absint( $item );
                } elseif ( is_array( $item ) ) {
                    $stack[] = array(
                        'value' => $item,
                        'depth' => (int) $node['depth'] + 1,
                    );
                }
            }
        }

        $json = wp_json_encode( $state );
        if ( ! is_string( $json ) || strlen( $json ) > self::MAX_DRAFT_STATE_BYTES ) {
            return new WP_Error( 'draft_state_too_large', __( 'The draft exceeds the maximum saved size.', 'community-tour' ), array( 'status' => 413 ) );
        }

        return array(
            'json' => $json,
            'ids'  => array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, self::MAX_DRAFT_FILES ),
        );
    }

    public function resolve_visibility_for_write( $request, $access, $parent_id = 0, $tour_id = 0 ) {
        if ( $parent_id > 0 ) {
            $parent = $this->get_story_row( $parent_id );
            if ( ! $parent || ( $tour_id > 0 && (int) $parent['tour_id'] !== (int) $tour_id ) ) {
                return new WP_Error( 'parent_not_found', __( 'Parent story not found.', 'community-tour' ), array( 'status' => 404 ) );
            }
            if ( (int) ( $parent['parent_id'] ?? 0 ) > 0 ) {
                return new WP_Error( 'nested_reply_not_allowed', __( 'Replies may only be attached to a root story.', 'community-tour' ), array( 'status' => 400 ) );
            }
            if ( ! Community_Tour_Story_Access_Service::can_view_story( $parent, $access ) ) {
                return new WP_Error( 'forbidden', __( 'You cannot reply to a story you cannot view.', 'community-tour' ), array( 'status' => 403 ) );
            }
            return Community_Tour_Story_Access_Service::get_effective_story_visibility( $parent );
        }

        $visibility = Community_Tour_Story_Access_Service::normalize_story_visibility( $request->get_param( 'visibility' ) );
        if ( 'participants_only' === $visibility && ! Community_Tour_Story_Access_Service::can_mark_participants_only( $access ) ) {
            return new WP_Error( 'forbidden', __( 'Only tour participants can mark stories as participants only.', 'community-tour' ), array( 'status' => 403 ) );
        }
        return $visibility;
    }

    public function can_current_user_view_story( $story, $request ) {
        if ( ! $story ) {
            return false;
        }
        $access = $this->get_access_matrix( (int) $story['tour_id'], $request );
        return Community_Tour_Story_Access_Service::can_view_story( $story, $access );
    }

    private function csv_list_contains_user( $csv, $user_id ) {
        return $user_id > 0 && in_array( $user_id, $this->csv_to_user_ids( $csv ), true );
    }

    private function csv_to_user_ids( $csv ) {
        return array_values(
            array_filter(
                array_map(
                    'absint',
                    array_filter( array_map( 'trim', explode( ',', (string) $csv ) ) )
                )
            )
        );
    }

    private function is_tour_participant_user( $tour_id, $user_id ) {
        $tour_id = absint( $tour_id );
        $user_id = absint( $user_id );
        $cache_key = $tour_id . ':' . $user_id;
        if ( array_key_exists( $cache_key, $this->participant_membership_cache ) ) {
            return $this->participant_membership_cache[ $cache_key ];
        }
        if ( $tour_id <= 0 || $user_id <= 0 ) {
            $this->participant_membership_cache[ $cache_key ] = false;
            return false;
        }

        global $wpdb;
        $tour = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT allowed_participants, participant_mode, bp_integration, bp_group_id
                FROM {$wpdb->prefix}ct_tours
                WHERE id = %d",
                $tour_id
            )
        );
        if ( ! $tour ) {
            $this->participant_membership_cache[ $cache_key ] = false;
            return false;
        }

        $is_participant = in_array( $user_id, $this->csv_to_user_ids( $tour->allowed_participants ), true );
        if (
            ! $is_participant
            && ! empty( $tour->bp_integration )
            && 'entire_group' === $tour->participant_mode
            && (int) $tour->bp_group_id > 0
            && function_exists( 'groups_is_user_member' )
        ) {
            $is_participant = (bool) groups_is_user_member( $user_id, (int) $tour->bp_group_id );
        }

        $this->participant_membership_cache[ $cache_key ] = $is_participant;
        return $is_participant;
    }
}
