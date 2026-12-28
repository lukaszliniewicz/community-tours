<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/services/class-mention-service.php';

class Community_Tour_Profile_Controller {
    private const MAX_PROFILE_STORIES_PER_PAGE = 50;
    private const MAX_PROFILE_BOOKMARKS_PER_PAGE = 50;
    private const MAX_PROFILE_PAGE = 200;

    public function __construct() {}

    private function prepare_draft_summary( $draft ) {
        $state = ! empty( $draft['state'] ) ? json_decode( $draft['state'], true ) : array();
        if ( ! is_array( $state ) ) {
            $state = array();
        }
        $files = isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array();

        return array(
            'id'         => (int) $draft['id'],
            'tour_id'    => (int) $draft['tour_id'],
            'title'      => (string) $draft['title'],
            'created_at' => $draft['created_at'],
            'updated_at' => $draft['updated_at'],
            'summary'    => array(
                'photo_count' => count( $files ),
            ),
        );
    }

    public function register_routes() {
        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/profile', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_profile' ),
                'permission_callback' => array( $this, 'check_tour_view_permission' ),
                'args'                => $this->profile_route_args(),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/bookmarks', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'add_bookmark' ),
                'permission_callback' => array( $this, 'check_tour_view_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/bookmarks/(?P<bookmark_id>\d+)', array(
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_bookmark' ),
                'permission_callback' => function() { return is_user_logged_in(); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/profile/token', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'generate_token' ),
                'permission_callback' => array( $this, 'check_tour_view_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/shared-profile', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_shared_profile' ),
                'permission_callback' => '__return_true', // Publicly accessible with valid token
                'args'                => $this->profile_route_args(),
            )
        ));
    }

    private function profile_route_args() {
        return array(
            'page' => array( 'required' => false, 'type' => 'integer', 'default' => 1 ),
            'per_page' => array( 'required' => false, 'type' => 'integer', 'default' => self::MAX_PROFILE_STORIES_PER_PAGE ),
            'bookmark_page' => array( 'required' => false, 'type' => 'integer', 'default' => 1 ),
            'bookmark_per_page' => array( 'required' => false, 'type' => 'integer', 'default' => self::MAX_PROFILE_BOOKMARKS_PER_PAGE ),
        );
    }

    private function get_profile_page_args( $request ) {
        $page = max( 1, min( self::MAX_PROFILE_PAGE, absint( $request->get_param( 'page' ) ?: 1 ) ) );
        $per_page = max( 1, min( self::MAX_PROFILE_STORIES_PER_PAGE, absint( $request->get_param( 'per_page' ) ?: self::MAX_PROFILE_STORIES_PER_PAGE ) ) );
        $bookmark_page = max( 1, min( self::MAX_PROFILE_PAGE, absint( $request->get_param( 'bookmark_page' ) ?: 1 ) ) );
        $bookmark_per_page = max( 1, min( self::MAX_PROFILE_BOOKMARKS_PER_PAGE, absint( $request->get_param( 'bookmark_per_page' ) ?: self::MAX_PROFILE_BOOKMARKS_PER_PAGE ) ) );
        return array(
            'page'                => $page,
            'per_page'            => $per_page,
            'offset'              => ( $page - 1 ) * $per_page,
            'bookmark_page'       => $bookmark_page,
            'bookmark_per_page'   => $bookmark_per_page,
            'bookmark_offset'     => ( $bookmark_page - 1 ) * $bookmark_per_page,
        );
    }

    private function get_profile_bookmarks( $tour_id, $user_id, $pagination ) {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, user_id, tour_id, stop_id, lat, lng, title, created_at
                FROM {$wpdb->prefix}ct_tour_bookmarks
                WHERE tour_id = %d AND user_id = %d
                ORDER BY created_at DESC, id DESC
                LIMIT %d OFFSET %d",
                $tour_id,
                $user_id,
                $pagination['bookmark_per_page'] + 1,
                $pagination['bookmark_offset']
            ),
            ARRAY_A
        );
        $has_more = count( $rows ) > $pagination['bookmark_per_page'];
        return array(
            'items'    => array_slice( $rows, 0, $pagination['bookmark_per_page'] ),
            'has_more' => $has_more,
        );
    }

    private function get_profile_stories( $tour_id, $user_id, $pagination, $request, $access, $user_info, $avatar ) {
        global $wpdb;
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-upload-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        if ( empty( $access['can_view'] ) ) {
            return array( 'items' => array(), 'has_more' => false );
        }
        $story_service = new Community_Tour_Story_Service();
        $upload_service = new Community_Tour_Upload_Service();
        // Visibility is part of the query, so that pages stay full. A reply is
        // visible when its parent is, whoever wrote the parent.
        $visibility_sql = Community_Tour_Story_Access_Service::can_mark_participants_only( $access )
            ? '1=1'
            : "( (s.parent_id = 0 AND COALESCE(s.visibility, 'tour') != 'participants_only')
                OR (s.parent_id > 0 AND p.parent_id = 0 AND COALESCE(p.visibility, 'tour') != 'participants_only') )";
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    s.id, s.tour_id, s.stop_id, s.parent_id, s.user_id,
                    LEFT(s.content, 50000) AS content,
                    s.photo_url, LEFT(s.media, 61440) AS media,
                    s.visibility, s.lat, s.lng, s.rating, s.created_at,
                    st.title AS stop_title,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}ct_story_likes l WHERE l.story_id = s.id) AS likes_count,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}ct_story_likes l WHERE l.story_id = s.id AND l.user_id = %d) AS user_has_liked
                FROM {$wpdb->prefix}ct_stories s
                LEFT JOIN {$wpdb->prefix}ct_tour_stops st
                    ON st.id = s.stop_id AND st.tour_id = s.tour_id
                LEFT JOIN {$wpdb->prefix}ct_stories p
                    ON p.id = s.parent_id AND p.tour_id = s.tour_id
                WHERE s.tour_id = %d AND s.user_id = %d AND {$visibility_sql}
                ORDER BY s.created_at DESC, s.id DESC
                LIMIT %d OFFSET %d",
                get_current_user_id(),
                $tour_id,
                $user_id,
                $pagination['per_page'] + 1,
                $pagination['offset']
            ),
            ARRAY_A
        );
        $has_more = count( $rows ) > $pagination['per_page'];
        $rows = array_slice( $rows, 0, $pagination['per_page'] );

        foreach ( $rows as &$story ) {
            $story['media'] = ! empty( $story['media'] ) ? json_decode( $story['media'], true ) : array();
            if ( ! is_array( $story['media'] ) ) {
                $story['media'] = array();
            }
            $story['media'] = $upload_service->enrich_media_items_for_response( $story['media'], $request, $tour_id );
            if ( ! empty( $story['photo_url'] ) ) {
                $story['photo_url'] = $upload_service->get_preferred_image_url_list_for_response( $story['photo_url'], 'large', $request, $tour_id );
            }
            $story['visibility'] = Community_Tour_Story_Access_Service::get_effective_story_visibility( $story );
            $story['likes_count'] = (int) $story['likes_count'];
            $story['user_has_liked'] = (int) $story['user_has_liked'] > 0;
            $story['mentions'] = $story_service->get_story_mentions( $story['content'], $story['media'] );
            $story['author_name'] = Community_Tour_Mention_Service::get_public_name( $user_info );
            $story['author_avatar'] = $avatar;
        }
        unset( $story );

        return array(
            'items'    => $rows,
            'has_more' => $has_more,
        );
    }

    public function check_tour_view_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        $access = Community_Tour_Story_Access_Service::get_current_tour_access(
            (int) $request['id'],
            $request
        );

        return ! empty( $access['can_view'] );
    }

    public function get_profile( $request ) {
        global $wpdb;
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        $limited = community_tour_rate_limit_request( 'profile_read', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $tour_id = (int) $request['id'];
        $user_id = get_current_user_id();
        $access = Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $request );
        $pagination = $this->get_profile_page_args( $request );

        // Fetch user info using same logic as stories
        $user_info = get_userdata( $user_id );
        $avatar = get_avatar_url( $user_id );
        if ( function_exists( 'bp_core_fetch_avatar' ) ) {
            $bp_avatar = bp_core_fetch_avatar( array( 'item_id' => $user_id, 'type' => 'thumb', 'html' => false ) );
            if ( $bp_avatar ) {
                $avatar = $bp_avatar;
            }
        }

        $bookmarks_result = $this->get_profile_bookmarks( $tour_id, $user_id, $pagination );
        $stories_result = $this->get_profile_stories( $tour_id, $user_id, $pagination, $request, $access, $user_info, $avatar );

        $draft_rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$wpdb->prefix}ct_story_batch_drafts WHERE tour_id = %d AND user_id = %d ORDER BY updated_at DESC LIMIT 20", $tour_id, $user_id),
            ARRAY_A
        );
        
        $token = get_user_meta( $user_id, 'ct_share_token_' . $tour_id, true );

        $response = rest_ensure_response( array(
            'user' => array(
                'id' => $user_id,
                'name' => Community_Tour_Mention_Service::get_public_name( $user_info ),
                'avatar' => $avatar
            ),
            'bookmarks' => $bookmarks_result['items'],
            'stories' => $stories_result['items'],
            'story_drafts' => $draft_rows ? array_map( array( $this, 'prepare_draft_summary' ), $draft_rows ) : array(),
            'share_token' => $token ? $token : '',
            'share_places' => '1' === get_user_meta( $user_id, 'ct_share_places_' . $tour_id, true ),
            'pagination' => array(
                'story_page'       => $pagination['page'],
                'stories_has_more' => $stories_result['has_more'],
                'bookmark_page'    => $pagination['bookmark_page'],
                'bookmarks_has_more' => $bookmarks_result['has_more'],
            ),
        ));
        $response->header( 'Cache-Control', 'private, no-store' );
        return $response;
    }

    public function add_bookmark( $request ) {
        global $wpdb;
        $tour_id = (int) $request['id'];
        $user_id = get_current_user_id();
        $limited = community_tour_rate_limit_request( 'tour_bookmark_write', 30, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $params  = $request->get_json_params();

        $stop_id = isset( $params['stop_id'] ) ? (int) $params['stop_id'] : null;
        $lat     = isset( $params['lat'] ) ? (float) $params['lat'] : null;
        $lng     = isset( $params['lng'] ) ? (float) $params['lng'] : null;
        $title   = isset( $params['title'] ) ? mb_substr( sanitize_text_field( $params['title'] ), 0, 200 ) : '';

        if (
            ! $stop_id
            && (
                null === $lat
                || null === $lng
                || ! is_finite( $lat )
                || ! is_finite( $lng )
                || abs( $lat ) > 90
                || abs( $lng ) > 180
            )
        ) {
            return new WP_Error( 'invalid_coordinates', __( 'A valid stop or latitude/longitude pair is required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $bookmark_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}ct_tour_bookmarks WHERE tour_id = %d AND user_id = %d",
                $tour_id,
                $user_id
            )
        );
        if ( $bookmark_count >= 200 ) {
            return new WP_Error( 'bookmark_limit', __( 'A maximum of 200 bookmarks may be saved per tour.', 'community-tour' ), array( 'status' => 413 ) );
        }

        // Prevent duplicate official stops
        if ($stop_id) {
            $stop_tour_id = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT tour_id FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d",
                    $stop_id
                )
            );
            if ( $stop_tour_id !== $tour_id ) {
                return new WP_Error( 'invalid_stop', __( 'The selected stop does not belong to this tour.', 'community-tour' ), array( 'status' => 400 ) );
            }

            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}ct_tour_bookmarks WHERE tour_id = %d AND user_id = %d AND stop_id = %d", $tour_id, $user_id, $stop_id));
            if ($existing) {
                return new WP_Error( 'bookmark_exists', __( 'Already bookmarked', 'community-tour' ), array( 'status' => 400 ) );
            }
        } 
        // NEW: Prevent duplicate custom locations (round to 4 decimal places approx 11 meters)
        else {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}ct_tour_bookmarks WHERE tour_id = %d AND user_id = %d AND stop_id IS NULL AND ROUND(lat, 4) = ROUND(%f, 4) AND ROUND(lng, 4) = ROUND(%f, 4)", 
                $tour_id, $user_id, $lat, $lng
            ));
            if ($existing) {
                return new WP_Error( 'bookmark_exists', __( 'Location already bookmarked', 'community-tour' ), array( 'status' => 400 ) );
            }
        }

        $data = array(
            'user_id' => $user_id,
            'tour_id' => $tour_id,
            'stop_id' => $stop_id,
            'lat'     => $lat,
            'lng'     => $lng,
            'title'   => $title
        );

        $result = $wpdb->insert( "{$wpdb->prefix}ct_tour_bookmarks", $data, array('%d', '%d', '%d', '%f', '%f', '%s') );

        if ( $result === false ) {
            return new WP_Error( 'db_error', __( 'Could not save bookmark', 'community-tour' ), array( 'status' => 500 ) );
        }

        $data['id'] = $wpdb->insert_id;
        $data['created_at'] = current_time('mysql');
        return rest_ensure_response( $data );
    }

    public function delete_bookmark( $request ) {
        global $wpdb;
        $tour_id = (int) $request['id'];
        $bookmark_id = (int) $request['bookmark_id'];
        $user_id = get_current_user_id();

        $deleted = $wpdb->delete(
            "{$wpdb->prefix}ct_tour_bookmarks",
            array( 'id' => $bookmark_id, 'user_id' => $user_id, 'tour_id' => $tour_id ),
            array( '%d', '%d', '%d' )
        );

        if ( $deleted ) {
            return rest_ensure_response( array( 'success' => true ) );
        }

        return new WP_Error( 'not_found', __( 'Bookmark not found or not owned by user.', 'community-tour' ), array( 'status' => 404 ) );
    }

    public function generate_token( $request ) {
        $tour_id = (int) $request['id'];
        $user_id = get_current_user_id();
        $token_key = 'ct_share_token_' . $tour_id;
        $places_key = 'ct_share_places_' . $tour_id;

        if ( 'calendar' === $request->get_param( 'kind' ) ) {
            return $this->change_calendar_token( $tour_id, $user_id, 'revoke' === $request->get_param( 'action' ) );
        }

        // 'revoke' stops sharing; 'reset' replaces the link.
        if ( 'revoke' === $request->get_param( 'action' ) ) {
            delete_user_meta( $user_id, $token_key );
            delete_user_meta( $user_id, $places_key );
            return rest_ensure_response( array( 'share_token' => '' ) );
        }

        // Asked without the request, and so without the link that may have let this person in.
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        if ( empty( Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id )['can_view'] ) ) {
            return new WP_Error( 'not_on_tour', __( 'You see this tour through a link that somebody sent you, so you cannot share your stories from it. Please ask the organisers to add you to the tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        // Saved map points are shared only by a dialog that says so.
        $include_places = $request->get_param( 'include_places' );
        if ( null !== $include_places ) {
            update_user_meta( $user_id, $places_key, rest_sanitize_boolean( $include_places ) ? '1' : '0' );
        }

        $token = get_user_meta( $user_id, $token_key, true );
        if ( empty( $token ) || rest_sanitize_boolean( $request->get_param( 'reset' ) ?? false ) ) {
            $token = wp_generate_password( 24, false );
            update_user_meta( $user_id, $token_key, $token );
        }

        return rest_ensure_response( array( 'share_token' => $token ) );
    }

    private function change_calendar_token( $tour_id, $user_id, $is_over ) {
        if ( $is_over ) {
            Community_Tour_Calendar_Service::forget_key( $tour_id, $user_id );
            return rest_ensure_response( array( 'calendar_token' => '' ) );
        }

        $tour = ( new Community_Tour_Tour_Service() )->get_access_record( $tour_id );
        return rest_ensure_response( array( 'calendar_token' => Community_Tour_Calendar_Service::get_key( $tour, $user_id ) ) );
    }

    public function get_shared_profile( $request ) {
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        $limited = community_tour_rate_limit_request( 'shared_profile_read', 30, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'shared_profile_read_site', 'site:' . home_url( '/' ), 300, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $tour_id = (int) $request['id'];
        $token   = substr( sanitize_text_field( $request->get_param( 'profile_token' ) ), 0, 128 );
        
        if ( empty( $token ) ) {
            $token = substr( sanitize_text_field( $request->get_param( 'token' ) ), 0, 128 );
        }

        if ( empty( $token ) ) {
            return new WP_Error( 'missing_token', __( 'Share token is required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $token_limited = community_tour_rate_limit_identity(
            'shared_profile_token_read',
            hash( 'sha256', $tour_id . '|' . $token ),
            120,
            HOUR_IN_SECONDS
        );
        if ( is_wp_error( $token_limited ) ) {
            return $token_limited;
        }

        // Find user by meta key and value
        $users = get_users( array(
            'meta_key'   => 'ct_share_token_' . $tour_id,
            'meta_value' => $token,
            'number'     => 1,
            'fields'     => 'ID'
        ) );

        if ( empty( $users ) ) {
            return new WP_Error( 'invalid_token', __( 'Invalid or revoked share token.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $request );
        if ( empty( $access['can_view'] ) ) {
            return new WP_Error( 'forbidden', __( 'This tour is private. Please use a valid tour access link.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $target_user_id = $users[0];
        $user_info = get_user_by( 'id', $target_user_id );
        $pagination = $this->get_profile_page_args( $request );
        
        $avatar = get_avatar_url( $target_user_id, array( 'size' => 96 ) );
        if ( function_exists( 'bp_core_fetch_avatar' ) ) {
            $bp_avatar = bp_core_fetch_avatar( array( 'item_id' => $target_user_id, 'type' => 'full', 'html' => false ) );
            if ( $bp_avatar ) $avatar = $bp_avatar;
        }

        $bookmarks_result = '1' === get_user_meta( $user_info->ID, 'ct_share_places_' . $tour_id, true )
            ? $this->get_profile_bookmarks( $tour_id, $target_user_id, $pagination )
            : array( 'items' => array(), 'has_more' => false );
        $stories_result = $this->get_profile_stories( $tour_id, $target_user_id, $pagination, $request, $access, $user_info, $avatar );

        $response = rest_ensure_response( array(
            'user' => array(
                'id' => $target_user_id,
                'name' => Community_Tour_Mention_Service::get_public_name( $user_info ),
                'avatar' => $avatar
            ),
            'bookmarks' => $bookmarks_result['items'],
            'stories' => $stories_result['items'],
            'pagination' => array(
                'story_page'       => $pagination['page'],
                'stories_has_more' => $stories_result['has_more'],
                'bookmark_page'    => $pagination['bookmark_page'],
                'bookmarks_has_more' => $bookmarks_result['has_more'],
            ),
        ));
        $response->header( 'Cache-Control', 'private, no-store' );
        $response->header( 'Referrer-Policy', 'no-referrer' );
        return $response;
    }
}
