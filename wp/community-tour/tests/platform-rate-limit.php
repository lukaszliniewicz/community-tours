<?php
/** The request limiter: missing table, a group behind one address, and a site behind a proxy. */
require __DIR__ . '/support/translation-stubs.php';
define( 'ABSPATH', str_replace( '\\', '/', sys_get_temp_dir() ) . '/ct-rate-' . bin2hex( random_bytes( 6 ) ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', '<?php function dbDelta( $sql ) { ++$GLOBALS["wpdb"]->created; $GLOBALS["wpdb"]->table_exists = true; }' );
register_shutdown_function( static function() {
    unlink( ABSPATH . 'wp-admin/includes/upgrade.php' );
    rmdir( ABSPATH . 'wp-admin/includes' );
    rmdir( ABSPATH . 'wp-admin' );
    rmdir( ABSPATH );
} );

function check( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}
class WP_Error {
    public function __construct( public $code = '', public $message = '', public $data = array() ) {}
}
$user_id = 0;
$peer_filter = null;
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_current_user_id() { return $GLOBALS['user_id']; }
function sanitize_key( $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function wp_unslash( $value ) { return $value; }
function apply_filters( $hook, $value ) { return $GLOBALS['peer_filter'] ? $GLOBALS['peer_filter']( $value ) : $value; }

$wpdb = new class() {
    public $prefix = 'wp_';
    public $table_exists = false;
    public $created = 0;
    public $queries = array();
    private $counts = array();
    public function get_charset_collate() { return ''; }
    public function suppress_errors( $on ) { return false; }
    public function prepare( $query, ...$args ) { return array( $query, $args ); }
    public function query( $prepared ) {
        $this->queries[] = $prepared[0];
        if ( ! $this->table_exists ) {
            return false;
        }
        if ( str_starts_with( ltrim( $prepared[0] ), 'INSERT' ) ) {
            $key = $prepared[1][0];
            $this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
        }
        return 1;
    }
    public function get_var( $prepared ) {
        $this->queries[] = is_array( $prepared ) ? $prepared[0] : $prepared;
        return $this->counts[ $prepared[1][0] ] ?? null;
    }
};
require dirname( __DIR__ ) . '/includes/services/class-rate-limit-service.php';

function allowed( $bucket, $limit, $tries ) {
    for ( $count = 0; $count < $tries; $count++ ) {
        if ( is_wp_error( community_tour_rate_limit_request( $bucket, $limit, 60 ) ) ) {
            break;
        }
    }
    return $count;
}

$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
check( 1 === allowed( 'first_read', 30, 1 ) && 1 === $wpdb->created, 'a missing table is created and the request goes through' );
allowed( 'first_read', 30, 5 );
check( 1 === $wpdb->created, 'the table is created once' );
check( array() === preg_grep( '/SHOW TABLES/i', $wpdb->queries ), 'ordinary requests do not look for the table' );

check( 150 === allowed( 'itinerary_read', 30, 400 ), 'a group behind one address has room to read' );
check( 10 === allowed( 'pdf_export', 10, 400 ), 'expensive requests keep their limit' );
$user_id = 5;
check( 30 === allowed( 'itinerary_read', 30, 400 ), 'signed-in people are counted on their own' );
$user_id = 0;

$peer_filter = static fn( $peer ) => '198.51.100.7';
check( 150 === allowed( 'itinerary_read', 30, 400 ), 'a site behind a proxy can supply the real address' );

echo "Request limit checks passed.\n";
