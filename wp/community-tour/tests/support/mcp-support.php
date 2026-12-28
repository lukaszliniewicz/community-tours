<?php
/**
 * Calls the tools of AI assistants as the current person, in a real WordPress.
 */

declare( strict_types=1 );

require_once __DIR__ . '/itinerary-support.php';
itinerary_start_plugin();
require_once dirname( __DIR__, 2 ) . '/includes/mcp/class-mcp-catalog.php';
require_once dirname( __DIR__, 2 ) . '/mcp/vendor/autoload.php';

/** The arguments are checked and handed over as the MCP library does it, which leaves objects inside them as objects. */
function mcp_call( string $tool, array $arguments = array() ): array {
    static $validator = null;
    $validator ??= new Mcp\Server\Capability\Discovery\SchemaValidator();
    $arguments = (array) json_decode( wp_json_encode( $arguments ) );
    $problems = $validator->validateAgainstJsonSchema( (object) $arguments, Community_Tour_MCP_Catalog::tools()[ $tool ]['input'] );
    if ( $problems ) {
        return array( 'ok' => false, 'error' => array( 'code' => 'invalid_arguments', 'problems' => $problems ) );
    }

    return json_decode( wp_json_encode( Community_Tour_MCP_Catalog::call( $tool, $arguments ) ), true );
}

/** What a tool answers when it works. */
function mcp_data( string $tool, array $arguments = array() ): array {
    $result = mcp_call( $tool, $arguments );
    itinerary_assert( $result['ok'], "{$tool} works: " . wp_json_encode( $result['error'] ?? null ) );

    return $result['data'];
}

function mcp_error( string $tool, array $arguments = array() ): ?string {
    return mcp_call( $tool, $arguments )['error']['code'] ?? null;
}

/** Calls a tool that asks first, and then again as if the person had agreed. */
function mcp_confirmed( string $tool, array $arguments, string $question ): array {
    $asked = mcp_data( $tool, $arguments );
    itinerary_assert( ! empty( $asked['needs_confirmation'] ) && str_contains( $asked['would'], $question ), "{$tool} asks first: " . wp_json_encode( $asked ) );

    return mcp_data( $tool, $arguments + array( 'confirm' => true ) );
}

/** @return array<string, int> */
function mcp_people( array $names ): array {
    $people = array();
    foreach ( $names as $name ) {
        $people[ $name ] = wp_insert_user( array( 'user_login' => $name, 'user_email' => "{$name}@people.test", 'user_pass' => wp_generate_password(), 'display_name' => ucfirst( $name ) . ' Berg', 'role' => 'subscriber' ) );
    }

    return $people;
}

function mcp_picture( int $width = 60, int $height = 40 ): string {
    $image = imagecreatetruecolor( $width, $height );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 30, 90, random_int( 0, 255 ) ) );
    ob_start();
    imagejpeg( $image );

    return (string) ob_get_clean();
}

/** The only answers from outside. */
function iarf_fetch_safe_public_resource( $url ) {
    return str_contains( $url, 'missing' )
        ? new WP_Error( 'not_found', 'No' )
        : array( 'body' => mcp_picture(), 'url' => $url );
}

add_filter( 'pre_http_request', static function( $answer, $arguments, $url ) {
    $data = match ( true ) {
        str_contains( $url, 'nominatim' )   => array( array( 'display_name' => 'Bryggen, Bergen, Norway', 'lat' => '60.3975', 'lon' => '5.3245' ) ),
        str_contains( $url, 'stadiamaps' )  => array( 'trip' => array( 'legs' => array( array( 'shape' => 'abc' ) ), 'summary' => array( 'length' => 12.5 ) ) ),
        str_contains( $url, 'openverse' )   => array( 'results' => array( array( 'id' => 'ov-1', 'url' => 'https://photos.test/bryggen.jpg', 'thumbnail' => 'https://photos.test/t.jpg', 'foreign_landing_url' => 'https://photos.test/page', 'title' => 'Bryggen', 'creator' => 'Kari', 'license' => 'by', 'attribution' => '"Bryggen" by Kari, CC BY', 'html_attribution' => '"Bryggen" by Kari, CC BY' ) ) ),
        default                             => null,
    };

    return $data ? array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() ) : new WP_Error( 'blocked', $url );
}, 10, 3 );
