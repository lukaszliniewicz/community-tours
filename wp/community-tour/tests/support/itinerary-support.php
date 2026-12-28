<?php
/**
 * Loads the plugin inside a real WordPress with a real database, for the itinerary tests.
 *
 * Point COMMUNITY_TOUR_TEST_WP at an unpacked copy of WordPress and COMMUNITY_TOUR_TEST_DB at an
 * empty database made for this purpose (host:port/user/password/database). Its tables are dropped.
 * Without them these tests are skipped.
 */

declare( strict_types=1 );

$itinerary_wordpress = rtrim( (string) getenv( 'COMMUNITY_TOUR_TEST_WP' ), '/\\' );
$itinerary_database  = explode( '/', (string) getenv( 'COMMUNITY_TOUR_TEST_DB' ) );
if ( '' === $itinerary_wordpress || 4 !== count( $itinerary_database ) || ! extension_loaded( 'mysqli' ) ) {
    fwrite( STDOUT, 'Skipped ' . basename( $_SERVER['argv'][0] ) . ": set COMMUNITY_TOUR_TEST_WP and COMMUNITY_TOUR_TEST_DB, and enable mysqli.\n" );
    exit( 0 );
}
if ( ! str_contains( $itinerary_database[3], 'test' ) ) {
    fwrite( STDERR, "The name of the test database must contain 'test'.\n" );
    exit( 1 );
}

error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ABSPATH', $itinerary_wordpress . '/' );
define( 'DB_HOST', $itinerary_database[0] );
define( 'DB_USER', $itinerary_database[1] );
define( 'DB_PASSWORD', $itinerary_database[2] );
define( 'DB_NAME', $itinerary_database[3] );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/community-tour-test-content-' . getmypid() );
define( 'WP_CONTENT_URL', 'http://tours.test/wp-content' );
define( 'WP_DEBUG', false );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_INSTALLING', true );
foreach ( array( 'AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE' ) as $itinerary_key ) {
    define( $itinerary_key . '_KEY', 'test' );
    define( $itinerary_key . '_SALT', 'test' );
}
$_SERVER['HTTP_HOST'] = 'tours.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$table_prefix = 'cttest_';

function wp_mail(): bool {
    return true;
}

function itinerary_assert( bool $condition, string $message ): void {
    static $assertions = 0;
    $assertions++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL {$assertions}: {$message}\n" );
        exit( 1 );
    }
}

function itinerary_same( $expected, $actual, string $message ): void {
    itinerary_assert(
        $expected === $actual,
        $message . "\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true )
    );
}

$itinerary_connection = mysqli_init();
$itinerary_address = explode( ':', DB_HOST );
$itinerary_connection->real_connect( $itinerary_address[0], DB_USER, DB_PASSWORD, DB_NAME, (int) ( $itinerary_address[1] ?? 3306 ) );
$itinerary_connection->query( 'SET FOREIGN_KEY_CHECKS = 0' );
foreach ( $itinerary_connection->query( 'SHOW TABLES' )->fetch_all() as $itinerary_table ) {
    $itinerary_connection->query( "DROP TABLE `{$itinerary_table[0]}`" );
}
$itinerary_connection->close();

mkdir( WP_CONTENT_DIR . '/uploads', 0777, true );
register_shutdown_function(
    static function (): void {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $files as $file ) {
            $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
        }
        rmdir( WP_CONTENT_DIR );
    }
);

require_once ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install( 'Test', 'admin', 'admin@tours.test', true, '', 'test' );
wp_installing( false );
wp_set_current_user( 1 );
$wp_rewrite->set_permalink_structure( '/%postname%/' );

/** Requests are made faster than people make them. A test about the limits brings its own. */
if ( ! function_exists( 'iarf_rate_limit_identity' ) ) {
    function iarf_rate_limit_identity(): bool {
        return false;
    }
}

/**
 * Loads the plugin, creates its tables and sends requests the way a browser does: as JSON text.
 */
function itinerary_start_plugin(): void {
    require_once dirname( __DIR__, 2 ) . '/community-tour.php';
    Community_Tour_Activator::activate();
}

function itinerary_rest( string $method, string $route, ?array $body = null, ?int &$status = null, ?array &$headers = null ) {
    $request = new WP_REST_Request( $method, '/community-tour/v1' . strtok( $route, '?' ) );
    parse_str( (string) wp_parse_url( $route, PHP_URL_QUERY ), $query );
    $request->set_query_params( $query );
    if ( null !== $body ) {
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( $body ) );
    }
    $response = rest_do_request( $request );
    $status = $response->get_status();
    $headers = $response->get_headers();

    return json_decode( wp_json_encode( $response->get_data() ), true );
}

/** wpdb gives null for empty text. */
function itinerary_column( string $sql, ...$values ): array {
    global $wpdb;

    return array_map( 'strval', $wpdb->get_col( $values ? $wpdb->prepare( $sql, ...$values ) : $sql ) );
}

function itinerary_value( string $sql, ...$values ): ?string {
    return itinerary_column( $sql, ...$values )[0] ?? null;
}
