<?php
/**
 * Signing in through the plugin WordPress MCP Connect, with its own classes and a provider that
 * knows a few tokens. Point COMMUNITY_TOUR_TEST_CONNECT at a copy of that plugin with its vendor
 * folder. Without it this test is skipped.
 */

declare( strict_types=1 );

$connect = rtrim( (string) getenv( 'COMMUNITY_TOUR_TEST_CONNECT' ), '/' );
if ( ! is_readable( $connect . '/vendor/autoload.php' ) || ! is_readable( dirname( __DIR__ ) . '/mcp/vendor/autoload.php' ) ) {
    fwrite( STDOUT, "Skipped mcp-sign-in.php: set COMMUNITY_TOUR_TEST_CONNECT, and run composer install in wp/community-tour/mcp.\n" );
    exit( 0 );
}
// Connect has another version of the MCP library. Its classes are found first unless ours are loaded later, as on a real site.
require $connect . '/vendor/autoload.php';
require __DIR__ . '/support/mcp-support.php';

use WpMcpConnect\Contracts\AuthorizationFailure;
use WpMcpConnect\Contracts\AuthorizationProviderV1;
use WpMcpConnect\Contracts\DelegationReferenceV1;
use WpMcpConnect\Contracts\DelegationVerifierV1;
use WpMcpConnect\Contracts\ResourceDefinitionV1;
use WpMcpConnect\Contracts\VerifiedRequestContextV1;
use WpMcpConnect\Infrastructure\MySql\Binding;
use WpMcpConnect\Infrastructure\MySql\Tables;
use WpMcpConnect\Resource\Registry;
use WpMcpConnect\WordPress\Configuration;
use WpMcpConnect\WordPress\IdentityBridge;
use WpMcpConnect\WordPress\OperatorSettings;
use WpMcpConnect\WordPress\Plugin;
use WpMcpConnect\WordPress\ResourceCatalog;
use WpMcpConnect\WordPress\Runtime;

const ISSUER = 'https://tours.test/mcp-connect';
const MCP_ROUTE = '/community-tour-mcp/v1/mcp';

final class Known_Tokens implements AuthorizationProviderV1, DelegationVerifierV1 {
    /** @var array<string, array{int, string[]}> */
    public array $tokens = array();

    public function id(): string {
        return 'local';
    }

    public function issuer(): string {
        return ISSUER;
    }

    public function verifyAccessToken( string $token, ResourceDefinitionV1 $resource ): VerifiedRequestContextV1 {
        list( $user_id, $scopes ) = $this->tokens[ $token ] ?? throw new AuthorizationFailure( 'invalid_token', 401 );
        return new VerifiedRequestContextV1( 'local', ISSUER, "user-{$user_id}", $user_id, str_repeat( 'a', 48 ), 1, 'client', $resource->uri, 'grant', 1, array_map( static fn( $scope ) => "community-tours.{$scope}", $scopes ), $token, 2000000000 );
    }

    public function verifyDelegation( DelegationReferenceV1 $reference, ResourceDefinitionV1 $resource ): VerifiedRequestContextV1 {
        return $this->verifyAccessToken( $reference->credentialId, $resource );
    }

    public function revokeGrant( string $grant_id, int $actor_id ): void {}
}

$_SERVER['HTTPS'] = 'on';
foreach ( array( 'home', 'siteurl' ) as $option ) {
    update_option( $option, 'https://tours.test' );
}
update_option( 'ct_mcp_enable', 1 );
$settings = new OperatorSettings(
    new Configuration( new Binding( str_repeat( 'a', 48 ), 1, ISSUER ), 'https://tours.test', '/var/lib/keys', array_values( array_unique( array( realpath( ABSPATH ), realpath( WP_CONTENT_DIR ) ) ) ) ),
    new Tables( 'wp_' ),
    static fn() => throw new RuntimeException( 'no database here' )
);
$plugin = ( new ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
$set = static fn( $object, $name, $value ) => ( new ReflectionProperty( $object, $name ) )->setValue( $object, $value );
$set( $plugin, 'settings', $settings );
( new ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, $plugin );

// What there is to agree to.
$catalog = new ResourceCatalog( $settings->configuration );
do_action( 'wp_mcp_connect_resources', $catalog );
$resources = $catalog->close();
itinerary_same( array( 'community-tours', 'https://tours.test/wp-json' . MCP_ROUTE ), array( $resources[0]->id, $resources[0]->uri ), 'the tours are something to sign in to' );
itinerary_same( array_keys( Community_Tour_MCP_Catalog::tools() ), array_keys( $resources[0]->operations ), 'with every tool' );
$names = static fn( $scopes ) => array_map( static fn( $scope ) => substr( $scope, strlen( 'community-tours.' ) ), $scopes );
itinerary_same( array( 'read', 'stories.read', 'stories.write', 'write' ), $names( $resources[0]->initialScopes ), 'sharing and administration are not asked for at first' );
if ( property_exists( ResourceDefinitionV1::class, 'scopeLabels' ) ) {
    itinerary_same( array(), array_diff( $resources[0]->scopes, array_keys( $resources[0]->scopeLabels ) ), 'each permission has a name in plain words' );
}
list( 'ben' => $ben ) = mcp_people( array( 'ben' ) );
itinerary_same( array( 'read', 'sharing.write', 'stories.read', 'stories.write', 'write' ), $names( $resources[0]->eligibleScopes( $ben ) ), 'administration is offered to administrators only' );
itinerary_same( array( true, false ), array( in_array( 'community-tours.admin', $resources[0]->eligibleScopes( 1 ), true ), $resources[0]->admits( 999 ) ), 'and nothing to somebody who does not exist' );

// Something like it cannot close the other plugins out.
$log = tempnam( sys_get_temp_dir(), 'ct-log' );
$before = ini_set( 'error_log', $log );
do_action( 'wp_mcp_connect_resources', $catalog );
ini_set( 'error_log', (string) $before );
itinerary_assert( str_contains( (string) file_get_contents( $log ), 'closed or duplicated' ), 'an error is recorded and goes no further' );
unlink( $log );

$provider = new Known_Tokens();
$registry = new Registry( str_repeat( 'a', 48 ), 1 );
$registry->registerProvider( $provider );
$registry->registerResource( $resources[0] );
$runtime = ( new ReflectionClass( Runtime::class ) )->newInstanceWithoutConstructor();
foreach ( array( 'settings' => $settings, 'registry' => $registry, 'bridge' => new IdentityBridge( $settings->configuration, $registry, $settings->accountEnabled( ... ) ) ) as $name => $value ) {
    $set( $runtime, $name, $value );
}
$set( $plugin, 'runtime', $runtime );
$set( $plugin, 'initialized', true );
$wp_rest_server = null;
$server = rest_get_server();
wp_set_current_user( 0 );

/** As WordPress answers over HTTP, with the headers. */
$ask = static function( ?string $credentials, string $tool, array $arguments = array(), ?WP_REST_Response &$response = null ) use ( $server ) {
    $request = new WP_REST_Request( 'POST', MCP_ROUTE );
    $request->set_headers( array_filter( array( 'content-type' => 'application/json', 'accept' => 'application/json, text/event-stream', 'mcp-protocol-version' => '2025-11-25', 'authorization' => $credentials ) ) );
    $_SERVER['HTTP_AUTHORIZATION'] = $credentials;
    $request->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => $tool, 'arguments' => (object) $arguments ) ) ) );
    $response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
    $answer = json_decode( wp_json_encode( $response->get_data() ), true );

    return $answer['result']['structuredContent'] ?? $answer;
};

wp_set_current_user( 1 );
$tour_id = mcp_data( 'tour_create', array( 'name' => 'Closed tour' ) )['tour_id'];
$revision = mcp_data( 'tour_get', array( 'tour_id' => $tour_id ) )['revision'];
wp_set_current_user( 0 );
$provider->tokens = array(
    'admin-reads'  => array( 1, array( 'read' ) ),
    'admin-all'    => array( 1, array( 'read', 'stories.read', 'write', 'stories.write', 'sharing.write', 'admin' ) ),
    'admin-writes' => array( 1, array( 'read', 'write' ) ),
    'ben-all'      => array( $ben, array( 'read', 'stories.read', 'write', 'stories.write', 'sharing.write' ) ),
);
$ask( null, 'connection_check', array(), $response );
itinerary_same( array( 401, 'Bearer resource_metadata="https://tours.test/.well-known/oauth-protected-resource/wp-json/community-tour-mcp/v1/mcp", scope="community-tours.read community-tours.stories.read community-tours.stories.write community-tours.write"' ), array( $response->get_status(), $response->get_headers()['WWW-Authenticate'] ?? null ), 'a client learns where and for what to sign in' );
itinerary_same( array( 'private, no-store', 'Authorization, Origin' ), array( $response->get_headers()['Cache-Control'], $response->get_headers()['Vary'] ), 'nobody keeps an answer' );
$ask( 'Bearer nonsense', 'connection_check', array(), $response );
itinerary_assert( 401 === $response->get_status() && str_contains( $response->get_headers()['WWW-Authenticate'], 'invalid_token' ), 'a wrong token is refused' );

$check = $ask( 'Bearer admin-reads', 'connection_check', array(), $response );
itinerary_same( array( 200, 'administrator of this website', 0 ), array( $response->get_status(), $check['data']['role'], get_current_user_id() ), 'a token signs somebody in for one request' );
wp_set_current_user( 1 );
itinerary_same( 'Ben Berg', $ask( 'Bearer ben-all', 'connection_check' )['data']['signed_in_as'], 'the token counts, and not the cookie' );
wp_set_current_user( 0 );
itinerary_same( 'forbidden', $ask( 'Bearer ben-all', 'tour_get', array( 'tour_id' => $tour_id ) )['error']['code'], 'all scopes together give Ben no more than he has' );
itinerary_same( 'Closed tour', $ask( 'Bearer admin-reads', 'tour_get', array( 'tour_id' => $tour_id ) )['data']['name'], 'an administrator reads' );

// Whatever the person did not agree to.
$denied = array(
    'tour_update'          => array( array( 'tour_id' => $tour_id, 'revision' => $revision, 'name' => 'x' ), 'write' ),
    'story_list'           => array( array( 'tour_id' => $tour_id ), 'stories.read' ),
    'announcement_post'    => array( array( 'tour_id' => $tour_id, 'text' => 'x', 'confirm' => true ), 'stories.write' ),
    'sharing_update'       => array( array( 'tour_id' => $tour_id, 'revision' => $revision, 'who_can_see' => 'everyone', 'confirm' => true ), 'sharing.write' ),
    'share_link'           => array( array( 'tour_id' => $tour_id, 'kind' => 'tour' ), 'sharing.write' ),
    'tour_delete'          => array( array( 'tour_id' => $tour_id, 'confirm' => true ), 'admin' ),
    'site_settings_get'    => array( array(), 'admin' ),
);
foreach ( $denied as $tool => list( $arguments, $scope ) ) {
    $answer = $ask( 'Bearer admin-reads', $tool, $arguments, $response );
    itinerary_same( array( 403, 'insufficient_scope', "community-tours.{$scope}" ), array( $response->get_status(), $answer['error']['code'], $answer['error']['required_scope'] ), "{$tool} needs {$scope}" );
    itinerary_assert( str_contains( $response->get_headers()['WWW-Authenticate'], "scope=\"community-tours.{$scope}\"" ), 'and the client learns what to ask for' );
}

$provider->tokens['ben-writes'] = array( $ben, array( 'read', 'stories.write' ) );
foreach ( array( 'story_delete', 'story_report', 'story_update' ) as $tool ) {
    itinerary_same( 'community-tours.stories.read community-tours.stories.write', $ask( 'Bearer ben-writes', $tool, array( 'tour_id' => $tour_id, 'story_id' => 5 ) )['error']['required_scope'] ?? null, "{$tool} shows a story, so it needs the scope to read them" );
}
$provider->tokens['admin-no-stories'] = array( 1, array( 'read', 'write', 'admin' ) );
itinerary_same( 'insufficient_scope', $ask( 'Bearer admin-no-stories', 'file_fetch', array( 'what' => 'tour', 'tour_id' => $tour_id ) )['error']['code'], 'and so does the file of a tour' );
foreach ( array( array( 'help_save', array( 'text' => 'x', 'revision' => 'x' ) ), array( 'file_send', array( 'what' => 'tour' ) ), array( 'file_fetch', array( 'what' => 'tour', 'tour_id' => $tour_id ) ) ) as list( $tool, $arguments ) ) {
    itinerary_assert( str_contains( $ask( 'Bearer admin-writes', $tool, $arguments )['error']['required_scope'] ?? '', 'community-tours.admin' ), "{$tool} for the whole site needs admin" );
}
itinerary_assert( str_contains( $ask( 'Bearer admin-writes', 'tour_create', array( 'name' => 'x', 'copy_tour_id' => $tour_id ) )['error']['required_scope'] ?? '', 'community-tours.admin' ), 'copying a tour needs admin' );
itinerary_same( 'Empty tour', $ask( 'Bearer admin-writes', 'tour_create', array( 'name' => 'Empty tour' ) )['data']['name'] ?? null, 'creating one does not' );
itinerary_same( 'docs_conflict', $ask( 'Bearer admin-writes', 'help_save', array( 'tour_id' => $tour_id, 'text' => 'x', 'revision' => 'x' ) )['error']['code'], 'for one tour it does not' );
itinerary_same( 'Closed tour', $ask( 'Bearer admin-reads', 'tour_get', array( 'tour_id' => $tour_id ), $response )['data']['name'], 'nothing has changed' );
itinerary_same( array( 200, false ), array( $response->get_status(), isset( $response->get_headers()['WWW-Authenticate'] ) ), 'a refusal does not stay' );
$changed = $ask( 'Bearer admin-all', 'tour_update', array( 'tour_id' => $tour_id, 'revision' => $revision, 'name' => 'Open tour' ) );
itinerary_same( true, $changed['ok'], 'with the scope it works' );

// Files end with the sign-in.
$started = $ask( 'Bearer admin-writes', 'file_send', array( 'tour_id' => $tour_id, 'what' => 'photos' ) )['data'];
preg_match( '/File-Key: (\w{40})/', $started['command'], $key );
$send = static function() use ( $key, $server ): int {
    $request = new WP_REST_Request( 'POST', '/community-tour-mcp/v1/files' );
    $request->set_header( 'X-Community-Tour-File-Key', $key[1] );
    $status = $server->dispatch( $request )->get_status();
    wp_set_current_user( 0 );
    return $status;
};
itinerary_same( 400, $send(), 'the key works, and misses a file' );
unset( $provider->tokens['admin-writes'] );
itinerary_same( 401, $send(), 'until the person disconnects the assistant' );

// Application Passwords go on working next to it, and without it.
add_filter( 'application_password_is_api_request', '__return_true' );
add_filter( 'wp_is_application_passwords_available', '__return_true' );
$password = WP_Application_Passwords::create_new_application_password( $ben, array( 'name' => 'test' ) )[0];
$basic = 'Basic ' . base64_encode( "ben:{$password}" );
$with_password = static function( string $password ) use ( $ask, $basic, &$response ) {
    $GLOBALS['wp_rest_application_password_uuid'] = $GLOBALS['wp_rest_application_password_status'] = $GLOBALS['current_user'] = null;
    list( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) = array( 'ben', $password );
    get_current_user_id();
    $answer = $ask( $basic, 'connection_check', array(), $response );
    $_SERVER['PHP_AUTH_USER'] = $_SERVER['PHP_AUTH_PW'] = null;
    wp_set_current_user( 0 );
    return $answer;
};
itinerary_same( 'Ben Berg', $with_password( $password )['data']['signed_in_as'] ?? null, 'a password works next to it' );
$with_password( 'wrong' );
itinerary_same( 401, $response->get_status(), 'a wrong one does not' );
itinerary_same( true, Community_Tour_MCP_Connect_Adapter::has_sign_in_page(), 'the settings can tell people about the page' );
$set( $plugin, 'unavailable', true );
itinerary_same( false, Community_Tour_MCP_Connect_Adapter::has_sign_in_page(), 'and do not while it is out of order' );
$answer = $ask( 'Bearer admin-reads', 'connection_check', array(), $response );
itinerary_same( array( 503, 'mcp_sign_in_unavailable' ), array( $response->get_status(), $answer['code'] ), 'while it is out of order, tokens cannot be checked' );
itinerary_same( 'Ben Berg', $with_password( $password )['data']['signed_in_as'] ?? null, 'and passwords still work' );

fwrite( STDOUT, "MCP sign-in checks passed.\n" );
