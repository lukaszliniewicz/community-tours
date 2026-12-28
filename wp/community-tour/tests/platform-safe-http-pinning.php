<?php
/** libcurl really uses every checked address, and nothing else, when it connects. */
require __DIR__ . '/support/translation-stubs.php';
define( 'ABSPATH', __DIR__ );
define( 'COMMUNITY_TOUR_VERSION', '1.3.0' );
function home_url( $path = '' ) { return 'https://example.test' . $path; }
class WP_Error {
    public function __construct( public $code = '', public $message = '', public $data = array() ) {}
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function check( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}
require dirname( __DIR__ ) . '/includes/services/class-safe-http-client.php';

// A local server that answers with the browser name it was sent.
$router = tempnam( sys_get_temp_dir(), 'ct-http-' );
file_put_contents( $router, '<?php header( "Content-Type: text/plain" ); echo $_SERVER["HTTP_USER_AGENT"];' );
$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
$port = (int) substr( strrchr( stream_socket_get_name( $socket, false ), ':' ), 1 );
fclose( $socket );
$server = proc_open(
    array( PHP_BINARY, '-S', "127.0.0.1:{$port}", $router ),
    array( array( 'pipe', 'r' ), array( 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w' ), array( 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w' ) ),
    $pipes
);
register_shutdown_function( static function() use ( $server, $router ) {
    proc_terminate( $server );
    proc_close( $server );
    unlink( $router );
} );
for ( $try = 0; $try < 50 && ! @fsockopen( '127.0.0.1', $port ); $try++ ) {
    usleep( 100000 );
}

// Only the first address answers. libcurl used to be given one entry per address and kept only the last.
$client = new Community_Tour_Safe_HTTP_Client();
$response = $client->curl_transport( "http://pictures.invalid:{$port}/", array( '127.0.0.1', '::1' ), array( 'content_types' => array( 'text/plain' ) ) );
check( ! is_wp_error( $response ), 'a host with IPv4 and IPv6 addresses can be reached: ' . ( is_wp_error( $response ) ? $response->code . ' ' . $response->message : '' ) );
check( str_contains( json_encode( $response, JSON_UNESCAPED_SLASHES ), 'Community-Tour/1.3.0; https://example.test/' ), 'requests name this site' );

// Addresses with an encoded slash in the query are ordinary; in the path they stay refused.
$public = static fn( $host ) => array( '93.184.216.34' );
$answer = static fn( $url, $addresses, $options ) => array( 'status' => 200, 'headers' => array( 'content-type' => 'image/jpeg' ), 'body' => 'x', 'url' => $url );
$fetch = static fn( $url, $resolver ) => ( new Community_Tour_Safe_HTTP_Client( $resolver, $answer ) )->get_public_resource( $url, array( 'content_types' => array( 'image/jpeg' ) ) );
check( ! is_wp_error( $fetch( 'https://pictures.example/a.jpg?from=x%2Fy', $public ) ), 'an encoded slash in the query is accepted' );
check( is_wp_error( $fetch( 'https://pictures.example/a%2F..%2Fb.jpg', $public ) ), 'an encoded slash in the path is refused' );
check( is_wp_error( $fetch( 'https://pictures.example/a.jpg?x=%0d%0aHost', $public ) ), 'encoded line breaks are refused anywhere' );
foreach ( array( '3fff::1', '5f00::1', 'fec0::1' ) as $address ) {
    check( is_wp_error( $fetch( 'https://pictures.example/a.jpg', static fn( $host ) => array( $address ) ) ), "{$address} is not a public address" );
}

echo "Address pinning checks passed.\n";
