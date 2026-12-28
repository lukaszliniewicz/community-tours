<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_PWA_Controller {
    private const MAX_SUBSCRIPTIONS_PER_USER = 10;
    private const NOTIFICATION_SETTINGS = array( 'notify_new_story', 'notify_mentions', 'notify_likes', 'notify_announcements' );

    public function register_routes() {
        register_rest_route( 'community-tour/v1', '/push/subscribe', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'subscribe' ),
                'permission_callback' => function() { return is_user_logged_in(); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/stories/(?P<id>\d+)/like', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'toggle_like' ),
                'permission_callback' => array( $this, 'check_story_like_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/users/me/settings', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_user_settings' ),
                'permission_callback' => function() { return is_user_logged_in(); },
            ),
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_user_settings' ),
                'permission_callback' => function() { return is_user_logged_in(); },
            )
        ));
    }

    public function check_story_like_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        global $wpdb;
        $story = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d",
                (int) $request['id']
            ),
            ARRAY_A
        );
        if ( ! $story ) {
            return false;
        }

        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        return Community_Tour_Story_Access_Service::can_current_user_view_story( $story, $request );
    }

    /**
     * Stores this browser's push subscription for the signed-in user, or forgets
     * it when the request says action=unsubscribe.
     */
    public function subscribe( $request ) {
        global $wpdb;
        $user_id = get_current_user_id();
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-push-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-rate-limit-service.php';

        $limited = community_tour_rate_limit_request( 'push_subscribe', 10, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $endpoint = Community_Tour_Push_Service::validate_endpoint( $request->get_param( 'endpoint' ) );
        if ( is_wp_error( $endpoint ) ) {
            return $endpoint;
        }

        if ( 'unsubscribe' === $request->get_param( 'action' ) ) {
            Community_Tour_Push_Service::delete_subscription( $endpoint, $user_id );
            return rest_ensure_response( array( 'success' => true ) );
        }

        $keys = $request->get_param( 'keys' );

        if ( ! is_array( $keys ) || empty( $keys['p256dh'] ) || empty( $keys['auth'] ) ) {
            return new WP_Error( 'missing_data', __( 'Endpoint and keys are required.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $p256dh = trim( sanitize_text_field( (string) $keys['p256dh'] ) );
        $auth = trim( sanitize_text_field( (string) $keys['auth'] ) );
        if ( ! Community_Tour_Push_Service::validate_keys( $p256dh, $auth ) ) {
            return new WP_Error( 'invalid_push_keys', __( 'The push subscription keys are invalid.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $table = $wpdb->prefix . 'ct_push_subscriptions';

        // Check if subscription already exists for this endpoint
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id FROM $table WHERE endpoint = %s", $endpoint ) );

        if ( $existing ) {
            $wpdb->update( $table, array(
                'user_id'     => $user_id,
                'keys_p256dh' => $p256dh,
                'keys_auth'   => $auth
            ), array( 'id' => (int) $existing->id ) );
        } else {
            $subscription_count = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM $table WHERE user_id = %d",
                    $user_id
                )
            );
            if ( $subscription_count >= self::MAX_SUBSCRIPTIONS_PER_USER ) {
                return new WP_Error(
                    'subscription_limit',
                    __( 'This account has reached its push-subscription limit.', 'community-tour' ),
                    array( 'status' => 429 )
                );
            }
            $wpdb->insert( $table, array(
                'user_id'     => $user_id,
                'endpoint'    => $endpoint,
                'keys_p256dh' => $p256dh,
                'keys_auth'   => $auth
            ) );
        }

        return rest_ensure_response( array( 'success' => true ) );
    }

    public function toggle_like( $request ) {
        global $wpdb;
        $story_id = (int) $request['id'];
        $user_id = get_current_user_id();
        $limited = community_tour_rate_limit_request( 'story_like', 60, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $story_limited = community_tour_rate_limit_identity( 'story_like_target', 'user:' . $user_id . ':story:' . $story_id, 6, HOUR_IN_SECONDS );
        if ( is_wp_error( $story_limited ) ) {
            return $story_limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'story_like_site', 'site:' . home_url( '/' ), 1000, HOUR_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $table = $wpdb->prefix . 'ct_story_likes';

        $story = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", $story_id ), ARRAY_A );
        if ( ! $story ) {
            return new WP_Error( 'not_found', __( 'Story not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        require_once plugin_dir_path( __FILE__ ) . 'class-tour-controller.php';
        $tour_controller = new Community_Tour_Tour_Controller();
        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = %d", (int) $story['tour_id'] ), ARRAY_A );
        $access = $tour ? $tour_controller->get_tour_access_state( $tour, $request ) : array( 'can_view' => false );
        if ( empty( $access['can_view'] ) || ! Community_Tour_Story_Access_Service::can_view_story( $story, $access ) ) {
            return new WP_Error( 'forbidden', __( 'You do not have permission to like this story.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE story_id = %d AND user_id = %d", $story_id, $user_id ) );
        $notification_service = class_exists( 'Community_Tour_Notification_Service' ) ? new Community_Tour_Notification_Service() : null;

        if ( $existing ) {
            $wpdb->delete( $table, array( 'id' => $existing ) );
            $liked = false;
            if ( $notification_service && (int) $story['user_id'] !== (int) $user_id ) {
                $notification_service->delete_like_notification( $story_id, (int) $story['user_id'], $user_id );
            }
        } else {
            $inserted = $wpdb->insert( $table, array(
                'story_id' => $story_id,
                'user_id'  => $user_id
            ) );
            if ( false === $inserted ) {
                return new WP_Error( 'like_failed', __( 'Unable to save like.', 'community-tour' ), array( 'status' => 500 ) );
            }
            $liked = true;

            if ( $notification_service ) {
                $notification_service->send_like_notification( $story_id, $user_id );
            }
        }

        $likes_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM $table WHERE story_id = %d", $story_id ) );
        return rest_ensure_response( array( 'success' => true, 'liked' => $liked, 'likes_count' => $likes_count ) );
    }

    public function get_user_settings( $request ) {
        global $wpdb;
        $user_id = get_current_user_id();
        $table = $wpdb->prefix . 'ct_user_notification_settings';

        $settings = (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id = %d", $user_id ), ARRAY_A );
        foreach ( self::NOTIFICATION_SETTINGS as $key ) {
            $settings[ $key ] = (int) ( $settings[ $key ] ?? 1 );
        }

        return rest_ensure_response( $settings );
    }

    public function update_user_settings( $request ) {
        global $wpdb;
        $user_id = get_current_user_id();
        $table = $wpdb->prefix . 'ct_user_notification_settings';

        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id = %d", $user_id ), ARRAY_A );

        $data = array();
        foreach ( self::NOTIFICATION_SETTINGS as $key ) {
            $data[ $key ] = $request->has_param( $key )
                ? (int) ( (int) $request->get_param( $key ) === 1 )
                : (int) ( $existing[ $key ] ?? 1 );
        }

        if ( $existing ) {
            $wpdb->update( $table, $data, array( 'user_id' => $user_id ) );
        } else {
            $data['user_id'] = $user_id;
            $wpdb->insert( $table, $data );
        }

        return rest_ensure_response( array( 'success' => true, 'settings' => $data ) );
    }
}
