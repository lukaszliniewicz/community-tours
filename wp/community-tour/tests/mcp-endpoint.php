<?php
/**
 * The address for AI assistants: the switch, signing in, and both generations of the protocol.
 */

declare( strict_types=1 );

if ( ! is_readable( dirname( __DIR__ ) . '/mcp/vendor/autoload.php' ) ) {
    fwrite( STDOUT, "Skipped mcp-endpoint.php: run composer install in wp/community-tour/mcp first.\n" );
    exit( 0 );
}
require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();
add_filter( 'application_password_is_api_request', '__return_true' );
add_filter( 'wp_is_application_passwords_available', '__return_true' );

const MCP_ROUTE = '/community-tour-mcp/v1/mcp';
const MCP_NOW = '2026-07-28';

function mcp_send( string $method, ?array $message, array $headers = array(), ?int &$status = null ) {
    $request = new WP_REST_Request( $method, MCP_ROUTE );
    $request->set_headers( $headers + array( 'content-type' => 'application/json', 'accept' => 'application/json, text/event-stream' ) );
    $request->set_body( null === $message ? '' : wp_json_encode( $message ) );
    $response = rest_do_request( $request );
    $status = $response->get_status();

    return json_decode( wp_json_encode( $response->get_data() ), true );
}

/** A request of the current protocol, which carries everything the server has to know. */
function mcp_ask( string $method, array $params = array(), ?int &$status = null ) {
    $params['_meta'] = array(
        'io.modelcontextprotocol/protocolVersion'    => MCP_NOW,
        'io.modelcontextprotocol/clientInfo'         => array( 'name' => 'test', 'version' => '1' ),
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
    );
    $name = $params['name'] ?? $params['uri'] ?? null;

    return mcp_send(
        'POST',
        array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ),
        array( 'mcp-protocol-version' => MCP_NOW, 'mcp-method' => $method ) + ( $name ? array( 'mcp-name' => $name ) : array() ),
        $status
    );
}

/** A request of the protocol from before July 2026, after its handshake. */
function mcp_ask_older( string $method, array $params = array(), ?int &$status = null, string $version = '2025-11-25' ) {
    return mcp_send(
        'POST',
        array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params ),
        'initialize' === $method ? array() : array( 'mcp-protocol-version' => $version ),
        $status
    );
}

function mcp_sign_in( ?string $login, string $password = '' ): void {
    $GLOBALS['wp_rest_application_password_uuid'] = null;
    $GLOBALS['wp_rest_application_password_status'] = null;
    $GLOBALS['current_user'] = null;
    $_SERVER['PHP_AUTH_USER'] = $login;
    $_SERVER['PHP_AUTH_PW'] = $password;
}

// Off, as after installing.
mcp_send( 'POST', array(), array(), $status );
itinerary_same( 404, $status, 'there is no address while MCP is off' );
$settings = itinerary_rest( 'GET', '/settings' );
itinerary_same( array( 0, 'http://tours.test/wp-json' . MCP_ROUTE ), array( $settings['mcp_enable'], $settings['mcp_url'] ), 'the settings show the switch, which is off, and the address' );
$is_loaded = static fn(): bool => array() !== array_filter( get_included_files(), static fn( $file ) => str_contains( str_replace( '\\', '/', $file ), 'community-tour/mcp/vendor/' ) );
itinerary_assert( ! $is_loaded(), 'the library is not loaded while MCP is off' );

// On.
itinerary_rest( 'POST', '/settings', array( 'mcp_enable' => 1 ), $status );
itinerary_same( array( 200, 1 ), array( $status, itinerary_rest( 'GET', '/settings' )['mcp_enable'] ), 'an administrator switches it on' );
$wp_rest_server = null;
rest_get_server();

$answer = mcp_ask( 'tools/list', array(), $status );
itinerary_same( array( 401, 'mcp_sign_in_required' ), array( $status, $answer['code'] ), 'an administrator with a cookie is refused' );
mcp_send( 'POST', array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'x-wp-nonce' => wp_create_nonce( 'wp_rest' ) ), $status );
itinerary_same( 401, $status, 'and so is one with a nonce' );
mcp_sign_in( null );
foreach ( array( 'POST', 'GET', 'DELETE' ) as $method ) {
    mcp_send( $method, null, array(), $status );
    itinerary_same( 401, $status, "{$method} without a password is refused" );
}
itinerary_assert( ! $is_loaded(), 'the library is loaded for signed-in people only' );

$member = wp_insert_user( array( 'user_login' => 'ada', 'user_pass' => wp_generate_password(), 'display_name' => 'Ada Nowak', 'role' => 'subscriber' ) );
$password = WP_Application_Passwords::create_new_application_password( $member, array( 'name' => 'test' ) )[0];
mcp_sign_in( 'ada', 'wrong' );
mcp_ask( 'tools/list', array(), $status );
itinerary_same( 401, $status, 'a wrong password is refused' );
mcp_sign_in( 'ada', $password );

foreach ( array( 'http://other.test' => 403, 'http://tours.test:8080' => 403, 'null' => 403, 'http://tours.test' => 200 ) as $origin => $expected ) {
    mcp_send( 'POST', array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping' ), array( 'origin' => $origin, 'mcp-protocol-version' => '2025-11-25' ), $status );
    itinerary_same( $expected, $status, "a request from {$origin}" );
}
foreach ( array( 'GET', 'DELETE' ) as $method ) {
    mcp_send( $method, null, array(), $status );
    itinerary_same( 405, $status, "{$method} has no use here" );
}
$answer = mcp_ask( 'tools/call', array( 'name' => 'tour_list', 'arguments' => array( 'scope' => str_repeat( 'a', 1024 * 1024 ) ) ), $status );
itinerary_same( array( 413, 'mcp_request_too_large' ), array( $status, $answer['code'] ), 'a request may have 1 MB' );

// The current protocol.
$answer = mcp_ask( 'server/discover', array(), $status );
itinerary_same( 200, $status, 'a client can find out what this server is' );
itinerary_assert( in_array( MCP_NOW, $answer['result']['supportedVersions'], true ), 'it speaks the current protocol' );
itinerary_same( array( true, true, false ), array_map( static fn( $kind ) => isset( $answer['result']['capabilities'][ $kind ] ), array( 'tools', 'resources', 'prompts' ) ), 'it has tools and a guide, and no prompts' );
$tools = mcp_ask( 'tools/list' )['result']['tools'];
$answer = mcp_ask( 'tools/call', array( 'name' => 'connection_check', 'arguments' => new stdClass() ), $status );
itinerary_same( 'Ada Nowak', $answer['result']['structuredContent']['data']['signed_in_as'], 'the server knows who is asking' );
itinerary_same( $answer['result']['structuredContent'], json_decode( $answer['result']['content'][0]['text'], true ), 'the text says the same as the structure' );
itinerary_assert( empty( $answer['result']['isError'] ), 'a success is not an error' );
$answer = mcp_ask( 'tools/call', array( 'name' => 'tour_get', 'arguments' => array( 'tour_id' => 999 ) ), $status );
itinerary_same( array( 200, true, 'not_found' ), array( $status, $answer['result']['isError'], $answer['result']['structuredContent']['error']['code'] ), 'a failure is a result, so that the assistant can read it' );
$guide = mcp_ask( 'resources/read', array( 'uri' => 'community-tours://guide' ) )['result']['contents'][0];
itinerary_same( array( 'text/markdown', file_get_contents( dirname( __DIR__ ) . '/includes/mcp/guide.md' ) ), array( $guide['mimeType'], $guide['text'] ), 'the guide can be read' );
foreach ( array( 'tour_delete' => new stdClass(), 'tour_get' => array( 'tour_id' => 'x' ), 'stop_get' => array( 'tour_id' => 1, 'stop_ids' => range( 1, 21 ) ), 'tour_list' => array( 'token' => 'x' ) ) as $name => $arguments ) {
    itinerary_same( -32602, mcp_ask( 'tools/call', array( 'name' => $name, 'arguments' => $arguments ) )['error']['code'] ?? null, "a wrong call of {$name} is refused" );
}
$started = microtime( true );
itinerary_same( -32602, mcp_ask( 'tools/call', array( 'name' => 'site_settings_get', 'arguments' => new stdClass() ) )['error']['code'] ?? null, 'a member has no tools for administrators' );
$answer = mcp_ask( 'subscriptions/listen', array( 'notifications' => array( 'toolsListChanged' => true ) ), $status );
itinerary_assert( isset( $answer['error'] ) && $status >= 400 && microtime( true ) - $started < 2, 'a subscription is refused and keeps no process busy' );

// The older protocols.
foreach ( array( '2025-11-25', '2025-06-18' ) as $version ) {
    $answer = mcp_ask_older( 'initialize', array( 'protocolVersion' => $version, 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'test', 'version' => '1' ) ), $status );
    itinerary_same( array( 200, $version ), array( $status, $answer['result']['protocolVersion'] ), "the handshake of {$version}" );
    $answer = mcp_send( 'POST', array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ), array( 'mcp-protocol-version' => $version ), $status );
    itinerary_same( array( 202, null ), array( $status, $answer ), 'a notification has no answer' );
    itinerary_same( $tools, mcp_ask_older( 'tools/list', array(), $status, $version )['result']['tools'], 'the same tools' );
    $answer = mcp_ask_older( 'tools/call', array( 'name' => 'connection_check', 'arguments' => new stdClass() ), $status, $version );
    itinerary_same( 'Ada Nowak', $answer['result']['structuredContent']['data']['signed_in_as'], 'and the same results' );
}


// Who is offered what. The first person is a member, the others an administrator and a member again.
$offered = array( 'member' => array_column( $tools, 'name' ) );
$passwords = array( 'administrator' => array( 'admin', WP_Application_Passwords::create_new_application_password( 1, array( 'name' => 'test' ) )[0] ) );
mcp_sign_in( ...$passwords['administrator'] );
$tools = mcp_ask( 'tools/list' )['result']['tools'];
$offered['administrator'] = array_column( $tools, 'name' );
update_option( 'ct_mcp_access', 'read' );
$offered['read only'] = array_column( mcp_ask( 'tools/list' )['result']['tools'], 'name' );
itinerary_same( array_keys( Community_Tour_MCP_Catalog::tools() ), $offered['administrator'], 'an administrator has all tools' );
$for = static fn( ...$kinds ) => array_keys( array_filter( Community_Tour_MCP_Catalog::tools(), static fn( $tool ) => in_array( $tool['for'], $kinds, true ) ) );
itinerary_same( $for( 'everyone' ), $offered['member'], 'a member only those for everybody' );
itinerary_same( array_column( array_filter( $tools, static fn( $tool ) => $tool['annotations']['readOnlyHint'] ), 'name' ), $offered['read only'], 'a site can let assistants only read' );
itinerary_same( 'read_only', Community_Tour_MCP_Catalog::call( 'story_like', array( 'tour_id' => 1, 'story_id' => 1, 'like' => true ) )['error']['code'], 'even if they call another tool' );
foreach ( array( 'full' => 'full', 'nonsense' => 'read' ) as $sent => $kept ) {
    wp_set_current_user( 1 );
    itinerary_rest( 'POST', '/settings', array( 'mcp_access' => $sent ) );
    itinerary_same( $kept, itinerary_rest( 'GET', '/settings' )['mcp_access'], "an administrator chooses {$sent}" );
}
update_option( 'ct_mcp_access', 'full' );
itinerary_same( false, itinerary_rest( 'GET', '/settings' )['mcp_has_sign_in_page'], 'without WordPress MCP Connect there is no page to sign in' );

foreach ( $tools as $tool ) {
    itinerary_same( array( true, true ), array( isset( $tool['annotations']['readOnlyHint'], $tool['annotations']['openWorldHint'] ), $tool['annotations']['readOnlyHint'] || isset( $tool['annotations']['destructiveHint'] ) ), "{$tool['name']} says what it does" );
    itinerary_assert( strlen( $tool['description'] ) < 700 && isset( Community_Tour_MCP_Catalog::tools()[ $tool['name'] ]['scopes'][0] ), "{$tool['name']} is short and has a scope" );
    itinerary_assert( '' !== $tool['title'] && '' !== $tool['description'] && false === $tool['inputSchema']['additionalProperties'], "{$tool['name']} is described" );
}

fwrite( STDOUT, "MCP endpoint checks passed.\n" );
