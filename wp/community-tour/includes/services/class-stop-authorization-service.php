<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Stop_Authorization_Service {

    /**
     * Validate whether a stop ID can be used within the expected tour scope.
     *
     * @param int  $stop_id
     * @param int  $expected_tour_id
     * @param int  $resolved_stop_tour_id
     * @param bool $allow_zero
     * @return true|WP_Error
     */
    public static function validate_stop_for_tour( $stop_id, $expected_tour_id, $resolved_stop_tour_id, $allow_zero = false ) {
        $stop_id = (int) $stop_id;
        $expected_tour_id = (int) $expected_tour_id;
        $resolved_stop_tour_id = (int) $resolved_stop_tour_id;

        if ( $allow_zero && 0 === $stop_id ) {
            return true;
        }

        if ( $stop_id <= 0 ) {
            return new WP_Error( 'invalid_stop', __( 'A valid stop is required.', 'community-tour' ), array( 'status' => 400 ) );
        }

        if ( $resolved_stop_tour_id <= 0 ) {
            return new WP_Error( 'invalid_stop', __( 'Stop not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        if ( $expected_tour_id > 0 && $resolved_stop_tour_id !== $expected_tour_id ) {
            return new WP_Error( 'forbidden', __( 'Selected stop does not belong to this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        return true;
    }
}
