<?php
/**
 * Loads the real plugin on a small WordPress stand-in. $site holds what a test
 * changes: options, the signed-in user, the tour row and what the page asked for.
 */
$test_root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ct-platform-' . bin2hex( random_bytes( 6 ) );
define( 'ABSPATH', $test_root . '/public/wordpress/' );
define( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR', $test_root . '/private' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
mkdir( ABSPATH, 0700, true );
unset( $_SERVER['DOCUMENT_ROOT'] );
register_shutdown_function( static function() use ( $test_root ) {
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $test_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $files as $file ) {
        $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
    }
    rmdir( $test_root );
} );

$site = (object) array(
    'options'    => array(),
    'user_id'    => 0,
    'is_admin'   => false,
    'tour'       => null,
    'images'     => array(),
    'hooks'      => array(),
    'routes'     => array(),
    'screen'     => 'dashboard',
    'media'      => false,
    'query_vars' => array(),
);

function check( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

class WP_Error {
    public function __construct( private $code = '', private $message = '', private $data = array() ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
class WP_Post {
    public $ID = 0;
    public $post_type = 'page';
    public $post_status = 'publish';
    public $post_name = '';
    public $post_content = '';
}
class WP_REST_Request {
    private $params = array();
    public function __construct( $method = 'GET', $route = '' ) {}
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
    public function get_header( $name ) { return ''; }
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['site']->hooks[ $hook ][] = $callback; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { add_action( $hook, $callback ); }
function do_action( $hook, ...$args ) { foreach ( $GLOBALS['site']->hooks[ $hook ] ?? array() as $callback ) { $callback( ...$args ); } }
function apply_filters( $hook, $value, ...$args ) { foreach ( $GLOBALS['site']->hooks[ $hook ] ?? array() as $callback ) { $value = $callback( $value, ...$args ); } return $value; }
function add_shortcode( $tag, $callback ) {}
function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function register_rest_route( $namespace, $route, $endpoints ) {
    foreach ( isset( $endpoints['methods'] ) ? array( $endpoints ) : $endpoints as $endpoint ) {
        foreach ( preg_split( '/[\s,]+/', $endpoint['methods'] ) as $method ) {
            $GLOBALS['site']->routes[] = "{$method} /{$namespace}{$route}";
        }
    }
}

function get_option( $key, $default = false ) { return $GLOBALS['site']->options[ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['site']->options[ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['site']->options[ $key ] ); return true; }
function flush_rewrite_rules( $hard = true ) { $GLOBALS['site']->flushes = ( $GLOBALS['site']->flushes ?? 0 ) + 1; }

function get_current_user_id() { return $GLOBALS['site']->user_id; }
function is_user_logged_in() { return $GLOBALS['site']->user_id > 0; }
function current_user_can( $capability ) { return $GLOBALS['site']->is_admin; }
function user_can( $user, $capability ) { return $user && $GLOBALS['site']->is_admin; }
function wp_get_current_user() { return (object) array( 'display_name' => 'Test Person' ); }
function get_avatar_url( $id, $args = array() ) { return 'https://example.test/avatar.png'; }
function wp_create_nonce( $action ) { return 'nonce-for-' . $GLOBALS['site']->user_id; }

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function __( $text, $domain = '' ) { return $text; }
function determine_locale() { return 'en_US'; }
function get_translations_for_domain( $domain ) { return (object) array( 'entries' => array(), 'headers' => array() ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url ) { return esc_html( $url ); }
function esc_html__( $text, $domain = '' ) { return esc_html( $text ); }
function esc_html_e( $text, $domain = '' ) { echo esc_html( $text ); }
function wp_kses_post( $html ) { return $html; }
function sanitize_title( $value ) { return trim( preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( (string) $value ) ), '-' ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_trim_words( $text, $count, $more ) { return $text; }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function wp_mkdir_p( $path ) { return is_dir( $path ) || @mkdir( $path, 0700, true ); }
function shortcode_atts( $defaults, $atts, $tag = '' ) { return array_merge( $defaults, array_intersect_key( (array) $atts, $defaults ) ); }

function plugin_dir_path( $file ) { return wp_normalize_path( dirname( $file ) ) . '/'; }
// A plugin folder that has been renamed, on a site in a subdirectory.
function plugin_dir_url( $file ) { return 'https://example.test/blog/wp-content/plugins/tours-renamed/'; }
function home_url( $path = '' ) { return 'https://example.test/blog' . $path; }
function wp_login_url() { return 'https://example.test/login/'; }
function wp_logout_url() { return 'https://example.test/wp-login.php?action=logout&amp;_wpnonce=abc'; }
function rest_url( $path = '' ) { return 'https://example.test/blog/wp-json/' . $path; }
function includes_url( $path = '' ) { return 'https://example.test/blog/wp-includes/' . $path; }
function add_query_arg( ...$args ) {
    $url = array_pop( $args );
    return $url . '?' . http_build_query( is_array( $args[0] ) ? $args[0] : array( $args[0] => $args[1] ) );
}
function get_permalink( $post ) { return 'https://example.test/blog/help/'; }
function get_post( $id ) { return null; }

function get_query_var( $name ) { return $GLOBALS['site']->query_vars[ $name ] ?? ''; }
function get_bloginfo( $what ) { return 'language' === $what ? 'en-GB' : 'Test Site'; }
function get_current_screen() { return (object) array( 'id' => $GLOBALS['site']->screen ); }
function nocache_headers() {}
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_head() { do_action( 'wp_head' ); }
function wp_footer() {}
function wp_enqueue_media() { $GLOBALS['site']->media = true; }
function wp_add_inline_style( $handle, $css ) {}
function wp_script_is( ...$args ) { return false; }
function wp_enqueue_script( ...$args ) {}
function wp_localize_script( ...$args ) {}
function wp_add_inline_script( ...$args ) {}

$wpdb = new class() {
    public $prefix = 'wp_';
    public function prepare( $query, ...$args ) { return vsprintf( str_replace( '%s', "'%s'", $query ), $args ); }
    public function get_row( $query, $output = null ) { return $GLOBALS['site']->tour; }
    public function get_col( $query ) { return $GLOBALS['site']->images; }
    public function get_var( $query ) {
        $tour = $GLOBALS['site']->tour;
        return $tour && str_contains( $query, "slug = '{$tour->slug}'" ) ? $tour->id : null;
    }
};

require dirname( __DIR__, 2 ) . '/community-tour.php';
$plugin = ( new ReflectionClass( Community_Tour_Plugin::class ) )->newInstanceWithoutConstructor();
