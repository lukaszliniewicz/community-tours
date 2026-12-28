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

    public function get_error_message(): string {
        return $this->message;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}

function sanitize_text_field( $value ): string {
    return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
}

function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function wp_parse_url( $url ) {
    return parse_url( (string) $url );
}

function wp_json_encode( $value ) {
    return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

require dirname( __DIR__ ) . '/includes/services/class-tour-payload-service.php';

$service = new Community_Tour_Tour_Payload_Service( null, null );
$failures = array();
$assert = static function( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$valid = $service->sanitize_map_provider_config( array(
    'version' => 1,
    'defaultProviderId' => 'local_vector',
    'providers' => array(
        array(
            'id' => 'local_vector',
            'label' => 'Local vector',
            'renderer' => 'maplibre',
            'source' => array(
                'kind' => 'style',
                'styleUrl' => '/maps/style.json',
            ),
            'cachePolicy' => 'self-hosted-warmable',
            'credential' => 'unexpected-secret-type',
            'credentialSecret' => 'must-never-persist',
            'attribution' => array(
                array(
                    'label' => 'Map data',
                    'url' => 'https://example.org/attribution',
                ),
            ),
        ),
        array(
            'id' => 'google_satellite',
            'label' => 'Google Satellite',
            'renderer' => 'google',
            'mapType' => 'satellite',
            'renderingType' => 'vector',
            'mapId' => 'public-map-id',
        ),
    ),
) );
$decoded = is_string( $valid ) ? json_decode( $valid, true ) : null;
$assert( is_array( $decoded ), 'a valid versioned provider document is encoded' );
$assert( '/maps/style.json' === ( $decoded['providers'][0]['source']['styleUrl'] ?? null ), 'same-origin style URLs are preserved' );
$assert( 'self-hosted-warmable' === ( $decoded['providers'][0]['cachePolicy'] ?? null ), 'explicit self-hosted cache policy is preserved' );
$assert( ! isset( $decoded['providers'][0]['credential'] ), 'unknown credential types are discarded' );
$assert( ! str_contains( (string) $valid, 'must-never-persist' ), 'arbitrary credential values are never persisted' );
$assert( 'provider-managed' === ( $decoded['providers'][1]['cachePolicy'] ?? null ), 'Google caching always remains provider-managed' );

$unsafe = $service->sanitize_map_provider_config( array(
    'version' => 1,
    'providers' => array(
        array(
            'id' => 'unsafe',
            'label' => 'Unsafe tiles',
            'renderer' => 'maplibre',
            'source' => array(
                'kind' => 'raster-xyz',
                'tiles' => array( 'http://tiles.example.test/{z}/{x}/{y}.png' ),
            ),
        ),
    ),
) );
$assert(
    is_wp_error( $unsafe ) && 'invalid_map_tile_url' === $unsafe->get_error_code(),
    'insecure external tile URLs are rejected'
);

$invalid_default = $service->sanitize_map_provider_config( array(
    'version' => 1,
    'defaultProviderId' => 'missing',
    'providers' => array(
        array(
            'id' => 'osm',
            'label' => 'OSM',
            'renderer' => 'maplibre',
            'source' => array(
                'kind' => 'raster-xyz',
                'tiles' => array( 'https://tile.openstreetmap.org/{z}/{x}/{y}.png' ),
            ),
        ),
    ),
) );
$assert(
    is_wp_error( $invalid_default ) && 'invalid_default_map_provider' === $invalid_default->get_error_code(),
    'the default provider must exist in the same document'
);

$oversized = $service->sanitize_map_provider_config( str_repeat( 'x', 65537 ) );
$assert(
    is_wp_error( $oversized ) && 'map_provider_config_too_large' === $oversized->get_error_code(),
    'provider documents are bounded before JSON decoding'
);

if ( ! empty( $failures ) ) {
    foreach ( $failures as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}

fwrite( STDOUT, "Map provider configuration regression checks passed.\n" );
