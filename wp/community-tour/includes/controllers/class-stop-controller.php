<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Stop_Controller {
    private const MAX_READ_PER_PAGE = 50;
    private const MAX_READ_RESPONSE_BYTES = 12 * 1024 * 1024;

    private $service;
    private $itinerary_service;

    public function __construct() {
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-stop-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-itinerary-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        $this->service = new Community_Tour_Stop_Service();
        $this->itinerary_service = new Community_Tour_Tour_Itinerary_Service();
    }

    public function register_routes() {
        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/stops', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tour_stops' ),
                'permission_callback' => array( $this, 'check_tour_view_permission' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_tour_stop' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/stops/(?P<id>\d+)', array(
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_tour_stop' ),
                'permission_callback' => array( $this, 'check_stop_edit_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_tour_stop' ),
                'permission_callback' => array( $this, 'check_stop_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/days/(?P<day_id>\d+)/stops/bulk', array(
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'bulk_edit_day_stops' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));
    }

    public function bulk_edit_day_stops( $request ) {
        $stops = $request->get_param( 'stops' );
        if ( ! is_array( $stops ) ) {
            return new WP_Error( 'invalid_data', __( 'Stops must be an array.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $allowed = $this->check_mutation( $request, 'bulk_edit', 20 );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }

        return self::respond(
            $this->itinerary_service->replace_day_stops( (int) $request['id'], (int) $request['day_id'], $stops, self::revision( $request ) )
        );
    }

    public function check_tour_edit_permission( $request ) {
        return $this->can_edit_tour( (int) $request['id'], $request );
    }

    public function check_tour_view_permission( $request ) {
        $access = Community_Tour_Story_Access_Service::get_current_tour_access(
            (int) $request['id'],
            $request
        );

        if ( empty( $access['can_view'] ) ) {
            return new WP_Error(
                'forbidden',
                __( 'You do not have permission to view this tour.', 'community-tour' ),
                array( 'status' => 403 )
            );
        }

        return true;
    }

    public function check_stop_edit_permission( $request ) {
        return $this->can_edit_tour( $this->service->get_tour_id( (int) $request['id'] ), $request );
    }

    private function can_edit_tour( $tour_id, $request ) {
        return is_user_logged_in() && (
            current_user_can( 'manage_options' )
            || ! empty( Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $request )['can_edit'] )
        );
    }

    public function get_tour_stops( $request ) {
        $limited = community_tour_rate_limit_request( 'stop_read', 120, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'stop_read_site', 'site:' . home_url( '/' ), 3000, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $tour_id = (int) $request['id'];
        $result = $this->service->get_tour_stops( $tour_id, $request, self::MAX_READ_PER_PAGE );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $encoded = wp_json_encode( $result['stops'] );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_READ_RESPONSE_BYTES ) {
            return new WP_Error(
                'stop_response_too_large',
                __( 'This stop page exceeds the supported response size. Reduce rich media or request a smaller page.', 'community-tour' ),
                array( 'status' => 413 )
            );
        }
        $response = rest_ensure_response( $result['stops'] );
        $response->header( 'X-Community-Tour-Has-More', ! empty( $result['has_more'] ) ? '1' : '0' );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function create_tour_stop( $request ) {
        $allowed = $this->check_mutation( $request, 'create', 60 );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }
        $tour_id = (int) $request['id'];
        $day_id = $this->requested_day( $request, $tour_id );
        if ( ! $day_id ) {
            return new WP_Error( 'invalid_day', __( 'You must provide a valid day_id or day_number.', 'community-tour' ), array( 'status' => 400 ) );
        }

        return self::respond( $this->itinerary_service->create_stop( $tour_id, $day_id, $request->get_params(), self::revision( $request ) ) );
    }

    public function update_tour_stop( $request ) {
        $allowed = $this->check_mutation( $request, 'update', 60 );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }
        $stop_id = (int) $request['id'];
        $tour_id = $this->service->get_tour_id( $stop_id );
        $stop = $request->get_params();
        if ( $request->has_param( 'day_id' ) || $request->has_param( 'day_number' ) ) {
            $stop['day_id'] = $this->requested_day( $request, $tour_id );
        }

        $saved = $this->itinerary_service->update_stop( $tour_id, $stop_id, $stop, self::revision( $request ) );

        return self::respond( is_wp_error( $saved ) ? $saved : $saved + array( 'mentions' => $this->service->get_mentions( $stop_id ) ) );
    }

    public function delete_tour_stop( $request ) {
        $allowed = $this->check_mutation( $request, 'delete', 60 );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }
        $stop_id = (int) $request['id'];
        $tour_id = $this->service->get_tour_id( $stop_id );
        $scope = Community_Tour_Stop_Authorization_Service::validate_stop_for_tour(
            $stop_id,
            absint( $request->get_param( 'tour_id' ) ),
            $tour_id
        );
        if ( is_wp_error( $scope ) ) {
            return $scope;
        }

        return self::respond( $this->itinerary_service->delete( $tour_id, array(), array( $stop_id ), self::revision( $request ) ) );
    }

    /**
     * Clients may name the day by its id or by its number.
     */
    private function requested_day( $request, $tour_id ) {
        return absint( $request->get_param( 'day_id' ) ) ?: $this->service->get_day_id( $tour_id, absint( $request->get_param( 'day_number' ) ) );
    }

    private function check_mutation( $request, $action, $limit ) {
        if ( strlen( (string) $request->get_body() ) > Community_Tour_Tour_Limits::BODY_BYTES ) {
            return new WP_Error( 'request_too_large', __( 'This is larger than 8 MB, so it was not saved. Please shorten some texts.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $limited = community_tour_rate_limit_request( 'stop_' . $action, $limit, 10 * MINUTE_IN_SECONDS );

        return is_wp_error( $limited )
            ? $limited
            : community_tour_rate_limit_identity( 'stop_' . $action . '_site', 'site:' . home_url( '/' ), 1000, 10 * MINUTE_IN_SECONDS );
    }

    /**
     * The revision of the tour that a change is based on. Clients from before 1.2.4 send none.
     */
    private static function revision( $request ) {
        $revision = $request->get_param( 'revision' );

        return is_numeric( $revision ) ? (int) $revision : null;
    }

    private static function respond( $saved ) {
        return is_wp_error( $saved ) ? $saved : rest_ensure_response( array( 'success' => true ) + $saved );
    }
}
