<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-connect-adapter.php';

/**
 * Asks the plugin's own REST API as the signed-in person, so that the API alone decides who sees
 * and changes what. Where the IARF Network plugin is active, it checks these requests like any other.
 */
class Community_Tour_MCP_REST_Client {
    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function get( $route, $query = array() ) {
        $request = new WP_REST_Request( 'GET', '/community-tour/v1' . $route );
        $request->set_query_params( $query );

        return self::send( $request );
    }

    /**
     * @return array|WP_Error What the route answers.
     */
    public static function change( $method, $route, $values = array() ) {
        $request = new WP_REST_Request( $method, '/community-tour/v1' . $route );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( (object) $values ) );
        $response = self::send( $request );

        return is_wp_error( $response ) ? $response : (array) $response->get_data();
    }

    /**
     * Sends a form with a file, as a browser does.
     *
     * @param array $file As in $_FILES.
     * @return array|WP_Error What the route answers.
     */
    public static function upload( $route, $file, $values ) {
        $request = new WP_REST_Request( 'POST', '/community-tour/v1' . $route );
        $request->set_body_params( $values );
        $request->set_file_params( array( 'file' => $file ) );
        $response = self::send( $request );

        return is_wp_error( $response ) ? $response : (array) $response->get_data();
    }

    /** Whether a list goes on after the page in this answer. */
    public static function has_more( $response ) {
        return '1' === ( $response->get_headers()['X-Community-Tour-Has-More'] ?? '' );
    }

    private static function send( $request ) {
        // Some routes check this against their own limit, which is not meant for the request around them.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only kept to be put back as it was
        $outer_length = $_SERVER['CONTENT_LENGTH'] ?? null;
        $_SERVER['CONTENT_LENGTH'] = (string) strlen( (string) $request->get_body() );
        try {
            $response = rest_ensure_response( Community_Tour_MCP_Connect_Adapter::dispatch( $request ) );
        } finally {
            $_SERVER['CONTENT_LENGTH'] = $outer_length;
        }
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        return $response->is_error() ? $response->as_error() : $response;
    }
}
