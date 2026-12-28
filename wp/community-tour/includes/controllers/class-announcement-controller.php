<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/services/class-story-access-service.php';
require_once dirname( __DIR__ ) . '/services/class-rate-limit-service.php';
require_once dirname( __DIR__ ) . '/services/class-announcement-service.php';

/**
 * What the organisers announce to everybody on a tour. The tour itself carries the announcements
 * as well, so the list is only asked for by a page that has been open for a while.
 */
class Community_Tour_Announcement_Controller {
    public function register_routes() {
        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/announcements', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_announcements' ),
                'permission_callback' => array( $this, 'can_view' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'add_announcement' ),
                'permission_callback' => array( $this, 'can_edit' ),
                'args'                => array(
                    'message'      => array( 'type' => 'string', 'required' => true ),
                    'audience'     => array( 'type' => 'string', 'enum' => array( 'participants', 'everyone' ), 'default' => 'participants' ),
                    'pinned_until' => array( 'type' => 'string', 'format' => 'date-time' ),
                ),
            ),
        ) );
        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/announcements/(?P<announcement_id>\d+)', array(
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_announcement' ),
                'permission_callback' => array( $this, 'can_edit' ),
            ),
        ) );
    }

    public function can_view( $request ) {
        return $this->get_access( $request )['can_view']
            ? true
            : new WP_Error( 'forbidden', __( 'You do not have permission to view this tour.', 'community-tour' ), array( 'status' => 403 ) );
    }

    public function can_edit( $request ) {
        return is_user_logged_in() && $this->get_access( $request )['can_edit'];
    }

    /** An organiser also learns how many people the next announcement would go to. */
    public function get_announcements( $request ) {
        $limited = community_tour_rate_limit_request( 'announcement_read', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $access = $this->get_access( $request );
        $answer = array( 'announcements' => Community_Tour_Announcement_Service::get_for_tour( (int) $request['id'], $access ) );
        if ( $access['can_edit'] ) {
            $answer['recipients'] = count( ( new Community_Tour_Notification_Recipient_Service() )->get_announcement_recipients( (int) $request['id'], get_current_user_id() ) );
        }
        $response = rest_ensure_response( $answer );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function add_announcement( $request ) {
        $pinned_until = $request['pinned_until'] ? rest_parse_date( $request['pinned_until'] ) : 0;
        return rest_ensure_response( Community_Tour_Announcement_Service::add(
            (int) $request['id'],
            get_current_user_id(),
            $request['message'],
            (int) $pinned_until,
            $request['audience']
        ) );
    }

    public function delete_announcement( $request ) {
        return Community_Tour_Announcement_Service::delete( (int) $request['id'], (int) $request['announcement_id'] )
            ? rest_ensure_response( array( 'success' => true ) )
            : new WP_Error( 'announcement_not_deleted', __( 'The announcement could not be deleted. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
    }

    private function get_access( $request ) {
        return Community_Tour_Story_Access_Service::get_current_tour_access( (int) $request['id'], $request );
    }
}
