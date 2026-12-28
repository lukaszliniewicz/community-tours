<?php

declare(strict_types=1);

require __DIR__ . '/support/translation-stubs.php';

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code, string $message, array $data = array() ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

require dirname( __DIR__ ) . '/includes/services/class-safe-http-client.php';

$failures = array();
$assert = static function( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$transport_calls = array();
$resolver = static function( string $host ) {
    if ( 'private.test' === $host ) {
        return array( '127.0.0.1' );
    }
    return array( '93.184.216.34' );
};
$transport = static function( string $url, array $addresses, array $options ) use ( &$transport_calls ) {
    $transport_calls[] = compact( 'url', 'addresses', 'options' );
    return array(
        'status' => 200,
        'headers' => array(
            'content-type' => 'image/jpeg',
            'content-length' => '4',
        ),
        'body' => 'jpeg',
        'duration_ms' => 1,
    );
};

$client = new Community_Tour_Safe_HTTP_Client( $resolver, $transport );
$resource = $client->get_public_resource( 'https://public.test/media.jpg', array(
    'maximum_bytes' => 1024,
    'content_types' => array( 'image/*' ),
) );
$assert( is_array( $resource ) && 'jpeg' === $resource['body'], 'public allowlisted media is returned' );
$assert(
    isset( $transport_calls[0]['addresses'][0] ) && '93.184.216.34' === $transport_calls[0]['addresses'][0],
    'the transport receives the previously validated DNS answer'
);

$private = $client->get_public_resource( 'https://private.test/secret', array(
    'maximum_bytes' => 1024,
    'content_types' => array( 'image/*' ),
) );
$assert( is_wp_error( $private ) && 'unsafe_url' === $private->get_error_code(), 'private DNS answers are rejected before transport' );
$assert( 1 === count( $transport_calls ), 'rejected private targets never reach transport' );

$wrong_type_client = new Community_Tour_Safe_HTTP_Client(
    $resolver,
    static function() {
        return array(
            'status' => 200,
            'headers' => array( 'content-type' => 'text/html' ),
            'body' => '<html>',
        );
    }
);
$wrong_type = $wrong_type_client->get_public_resource( 'https://public.test/file', array(
    'maximum_bytes' => 1024,
    'content_types' => array( 'image/*' ),
) );
$assert(
    is_wp_error( $wrong_type ) && 'safe_http_content_type_rejected' === $wrong_type->get_error_code(),
    'response content types are enforced'
);

$redirect_client = new Community_Tour_Safe_HTTP_Client(
    $resolver,
    static function() {
        return array(
            'status' => 302,
            'headers' => array( 'location' => 'https://private.test/internal' ),
            'body' => '',
        );
    }
);
$redirect = $redirect_client->get_public_resource( 'https://public.test/start', array(
    'maximum_bytes' => 1024,
    'content_types' => array( 'image/*' ),
) );
$assert(
    is_wp_error( $redirect ) && 'unsafe_url' === $redirect->get_error_code(),
    'redirect targets receive a fresh public-DNS validation'
);

if ( ! function_exists( 'iarf_fetch_safe_public_resource' ) ) {
    function iarf_fetch_safe_public_resource( $url, array $options ) {
        return array( 'platform' => true, 'url' => $url, 'options' => $options );
    }
}
$platform_result = community_tour_fetch_safe_public_resource(
    'https://public.test/media.jpg',
    array( 'content_types' => array( 'image/*' ) )
);
$assert( ! empty( $platform_result['platform'] ), 'the IARF platform helper is preferred when installed' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, "Community Tour safe HTTP regression failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Community Tour safe HTTP regression passed (7 checks).\n";
