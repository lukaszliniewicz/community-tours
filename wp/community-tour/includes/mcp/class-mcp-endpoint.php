<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;

require_once __DIR__ . '/class-mcp-connect-adapter.php';

/**
 * The address for AI assistants: passes their requests to the MCP library as the person who signed
 * in. It exists only while an administrator has MCP switched on, and only this file and the server
 * factory know the library.
 */
class Community_Tour_MCP_Endpoint {
    private const REST_NAMESPACE = 'community-tour-mcp/v1';
    private const MAX_BODY_BYTES = 1024 * 1024;

    public static function url() {
        return rest_url( self::REST_NAMESPACE . '/mcp' );
    }

    /** Whether `composer install` has been run in the plugin's mcp folder. */
    public static function is_installed() {
        return is_readable( self::library() );
    }

    private static function library() {
        return dirname( __DIR__, 2 ) . '/mcp/vendor/autoload.php';
    }

    public static function register_route() {
        register_rest_route( self::REST_NAMESPACE, '/mcp', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( self::class, 'handle' ),
                'permission_callback' => array( self::class, 'check_access' ),
            ),
            // Clients ask for a stream with GET and go on without one after a 405.
            array(
                'methods'             => array( 'GET', 'DELETE' ),
                'callback'            => '__return_null',
                'permission_callback' => array( self::class, 'refuse_method' ),
            ),
        ) );
        // Before WordPress asks check_access() once more, for the Allow header.
        add_filter( 'rest_post_dispatch', array( 'Community_Tour_MCP_Connect_Adapter', 'finish' ), 5, 3 );

        require_once __DIR__ . '/class-mcp-catalog.php';
        Community_Tour_MCP_File_Transfer::register_route();
    }

    public static function check_access( $request ) {
        $origin = strtolower( (string) $request->get_header( 'origin' ) );
        if ( '' !== $origin && ! in_array( $origin, array( self::origin( home_url() ), self::origin( site_url() ) ), true ) ) {
            return new WP_Error( 'mcp_origin_refused', 'Requests from other websites are not accepted here.', array( 'status' => 403 ) );
        }
        return Community_Tour_MCP_Connect_Adapter::run( $request, '__return_true' );
    }

    public static function refuse_method( $request ) {
        $access = self::check_access( $request );
        return is_wp_error( $access ) ? $access : new WP_Error( 'mcp_method_refused', 'Send MCP requests with POST.', array( 'status' => 405 ) );
    }

    private static function origin( $url ) {
        $parts = wp_parse_url( $url );
        return strtolower( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
    }

    public static function handle( $request ) {
        if ( strlen( $request->get_body() ) > self::MAX_BODY_BYTES ) {
            return new WP_Error( 'mcp_request_too_large', 'A request may not be larger than 1 MB.', array( 'status' => 413 ) );
        }
        if ( ! self::is_installed() ) {
            return new WP_Error( 'mcp_unavailable', 'The MCP library is missing from this copy of the plugin.', array( 'status' => 503 ) );
        }

        return Community_Tour_MCP_Connect_Adapter::run( $request, static fn() => self::answer( $request ) );
    }

    private static function answer( $request ) {
        try {
            require_once self::library();
            require_once __DIR__ . '/class-mcp-server-factory.php';

            $factory = new Psr17Factory();
            $message = $factory->createServerRequest( 'POST', self::url() )->withBody( $factory->createStream( $request->get_body() ) );
            foreach ( $request->get_headers() as $name => $values ) {
                // The library has no need of the password or the cookies.
                $name = str_replace( '_', '-', $name );
                if ( in_array( $name, array( 'accept', 'content-type' ), true ) || str_starts_with( $name, 'mcp-' ) ) {
                    $message = $message->withHeader( $name, $values );
                }
            }
            $answer = Community_Tour_MCP_Server_Factory::create()->run(
                new StreamableHttpTransport( $message, $factory, $factory, middleware: array( new PassthroughMiddleware() ), maxBodyBytes: self::MAX_BODY_BYTES )
            );
            if ( str_starts_with( $answer->getHeaderLine( 'Content-Type' ), 'text/event-stream' ) ) {
                return self::refuse_stream( $request );
            }

            $body = (string) $answer->getBody();
            return new WP_REST_Response( '' === $body ? null : json_decode( $body, false, 512, JSON_THROW_ON_ERROR ), $answer->getStatusCode() );
        } catch ( Throwable $error ) {
            error_log( 'Community Tours MCP: ' . $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine() );
            return new WP_Error( 'mcp_failed', 'The request could not be answered. The site has recorded the reason in its error log.', array( 'status' => 500 ) );
        }
    }

    /** A subscription would keep a PHP process busy, and this server has nothing to announce. */
    private static function refuse_stream( $request ) {
        return new WP_REST_Response(
            array(
                'jsonrpc' => '2.0',
                'id'      => $request->get_json_params()['id'] ?? null,
                'error'   => array( 'code' => -32601, 'message' => 'This server sends no notifications.' ),
            ),
            404
        );
    }
}
