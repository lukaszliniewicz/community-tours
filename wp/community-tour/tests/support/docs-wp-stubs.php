<?php
/**
 * A small WordPress stand-in for the documentation tests: options, hooks, posts,
 * REST routing and an in-memory $wpdb that understands the queries the docs
 * code makes.
 */
$test_root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/ct-docs-' . bin2hex( random_bytes( 6 ) );
define( 'ABSPATH', $test_root . '/public/wordpress/' );
define( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR', $test_root . '/private' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
mkdir( ABSPATH . 'wp-content/uploads', 0700, true );
register_shutdown_function( static function() use ( $test_root ) {
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $test_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $files as $file ) {
        $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
    }
    rmdir( $test_root );
} );

function check( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = array() ) {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class WP_Post {
    public $ID;
    public $post_type      = 'page';
    public $post_status    = 'publish';
    public $post_name      = '';
    public $post_title     = '';
    public $post_parent    = 0;
    public $post_content   = '';
    public $post_password  = '';
    public $post_excerpt   = '';
    public function __construct( $fields ) {
        foreach ( $fields as $key => $value ) {
            $this->$key = $value;
        }
    }
}

class WP_REST_Request implements ArrayAccess {
    private $params;
    private $files;
    public function __construct( $params = array(), $files = array() ) {
        $this->params = $params;
        $this->files  = $files;
    }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function has_param( $key ) { return array_key_exists( $key, $this->params ); }
    public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
    public function get_file_params() { return $this->files; }
    public function get_body() { return ''; }
    public function offsetExists( $key ): bool { return isset( $this->params[ $key ] ); }
    public function offsetGet( $key ): mixed { return $this->params[ $key ] ?? null; }
    public function offsetSet( $key, $value ): void { $this->params[ $key ] = $value; }
    public function offsetUnset( $key ): void { unset( $this->params[ $key ] ); }
}

class TestResponse {
    public $data;
    public function __construct( $data ) { $this->data = $data; }
    public function header( $name, $value ) {}
}

$options = array();
$posts   = array();
$hooks   = array();
$routes  = array();
$writes  = array(); // Post writes, so tests can prove there were none.

function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function do_action( $hook, ...$args ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $callback ) { $callback( ...$args ); } }
function apply_filters( $hook, $value, ...$args ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $callback ) { $value = $callback( $value, ...$args ); } return $value; }

function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) {
    $exists = array_key_exists( $key, $GLOBALS['options'] );
    if ( $exists && $GLOBALS['options'][ $key ] === $value ) {
        return false;
    }
    $GLOBALS['options'][ $key ] = $value;
    do_action( ( $exists ? 'update_option_' : 'add_option_' ) . $key );
    return true;
}
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }

function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
function get_page_uri( $page ) { return $page->post_parent ? get_page_uri( get_post( $page->post_parent ) ) . '/' . $page->post_name : $page->post_name; }
function get_page_by_path( $path ) {
    foreach ( $GLOBALS['posts'] as $post ) {
        if ( in_array( $post->post_type, array( 'page', 'attachment' ), true ) && get_page_uri( $post ) === $path ) {
            return $post;
        }
    }
    return null;
}
function wp_insert_post( $fields ) {
    $id = $GLOBALS['posts'] ? max( array_keys( $GLOBALS['posts'] ) ) + 1 : 1;
    $GLOBALS['posts'][ $id ] = new WP_Post( array( 'ID' => $id ) + $fields + array( 'post_name' => strtolower( $fields['post_title'] ) ) );
    $GLOBALS['writes'][] = 'insert';
    return $id;
}
function wp_update_post( $fields ) { $GLOBALS['writes'][] = 'update'; return $fields['ID']; }

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function register_rest_route( $namespace, $route, $endpoints ) { $GLOBALS['routes'][ $route ] = isset( $endpoints['methods'] ) ? array( $endpoints ) : $endpoints; }
function rest_ensure_response( $data ) { return new TestResponse( $data ); }
function current_user_can( $capability, $id = null ) { return true; }
function get_current_user_id() { return 1; }
function is_user_logged_in() { return true; }
function community_tour_rate_limit_request( $bucket, $limit, $window ) { return true; }
function community_tour_rate_limit_identity( $bucket, $identity, $limit, $window ) { return true; }

function plugin_dir_path( $file ) { return str_replace( '\\', '/', dirname( $file ) ) . '/'; }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path, 0700, true ); }
function wp_upload_dir() { return array( 'basedir' => ABSPATH . 'wp-content/uploads', 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => '' ); }
function wp_unique_filename( $dir, $name ) { for ( $i = 1, $try = $name; file_exists( "$dir/$try" ); $i++ ) { $try = "$i-$name"; } return $try; }
function wp_slash( $value ) { return is_string( $value ) ? addslashes( $value ) : $value; }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_generate_uuid4() { return 'uuid-' . bin2hex( random_bytes( 8 ) ); }
function wp_generate_password( $length = 12, $special = true, $extra = false ) { return substr( bin2hex( random_bytes( 16 ) ), 0, $length ); }
function current_time( $type ) { return date( 'Y-m-d H:i:s' ); }
function wp_cache_delete( $key, $group = '' ) { return true; }
function wp_next_scheduled( $hook ) { return false; }
function wp_schedule_single_event( $time, $hook ) { return true; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_title( $value ) { return trim( preg_replace( '/-+/', '-', preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( (string) $value ) ) ), '-' ); }
function sanitize_file_name( $value ) { return preg_replace( '/[^a-zA-Z0-9._-]+/', '-', (string) $value ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_mime_type( $value ) { return (string) $value; }
function sanitize_hex_color( $value ) { return (string) $value; }
function esc_url_raw( $value ) { return (string) $value; }
function __( $text, $domain = '' ) { return $text; }
function get_permalink( $post ) { return home_url( '/' . $post->post_name . '/' ); }
function wp_is_using_https() { return true; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_check_filetype( $name, $mimes = null ) {
    $types     = array( 'png' => 'image/png', 'jpg' => 'image/jpeg', 'mp4' => 'video/mp4' );
    $extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
    return array( 'ext' => isset( $types[ $extension ] ) ? $extension : false, 'type' => $types[ $extension ] ?? false );
}
function wp_check_filetype_and_ext( $file, $name, $mimes = null ) { return wp_check_filetype( $name ) + array( 'proper_filename' => false ); }
function get_attached_file( $id ) { return get_post( $id )->file ?? false; }
function wp_get_attachment_url( $id ) { return 'https://example.test/attachment/' . $id; }
function get_post_type( $id ) { return get_post( $id )->post_type ?? false; }
function get_post_mime_type( $id ) { return 'image/png'; }
function get_post_meta( $id, $key, $single = false ) { return ''; }

/** Rows in arrays; WHERE clauses are the simple AND lists the docs code writes. */
class TestWpdb {
    public $prefix     = 'wp_';
    public $tables     = array();
    public $insert_id  = 0;
    public $last_error = '';
    public $changes    = 0;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        return preg_replace_callback( '/%[ds]/', static function( $match ) use ( &$args ) {
            $value = array_shift( $args );
            return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, $query );
    }
    private function select( $query ) {
        preg_match( '/FROM\s+(\w+)(?:\s+WHERE\s+(.*?))?(?:\s+ORDER BY\s+(\w+).*?)?(?:\s+LIMIT\s+\d+)?\s*$/s', $query, $parts );
        $conditions = isset( $parts[2] ) ? preg_split( '/\s+AND\s+/', trim( $parts[2] ) ) : array();
        $rows = array_values( array_filter( $this->tables[ $parts[1] ] ?? array(), static function( $row ) use ( $conditions ) {
            foreach ( $conditions as $condition ) {
                if ( '1=1' === $condition ) {
                    continue;
                }
                if ( "(file_url != '' OR storage_key != '')" === $condition ) {
                    if ( '' === ( $row['file_url'] ?? '' ) . ( $row['storage_key'] ?? '' ) ) {
                        return false;
                    }
                    continue;
                }
                check( 1 === preg_match( '/^(\w+)\s*(=|!=|>)\s*(.+)$/', $condition, $m ), "test database understands: {$condition}" );
                $expected = stripslashes( trim( $m[3], "'" ) );
                $actual   = (string) ( $row[ $m[1] ] ?? '' );
                if ( ( '=' === $m[2] && $actual !== $expected ) || ( '!=' === $m[2] && $actual === $expected ) || ( '>' === $m[2] && $actual <= $expected ) ) {
                    return false;
                }
            }
            return true;
        } ) );
        if ( ! empty( $parts[3] ) ) {
            usort( $rows, static fn( $a, $b ) => ( $a[ $parts[3] ] ?? '' ) <=> ( $b[ $parts[3] ] ?? '' ) );
        }
        return $rows;
    }
    public function get_row( $query, $output = null ) { return $this->select( $query )[0] ?? null; }
    public function get_results( $query, $output = null ) { return $this->select( $query ); }
    public function get_var( $query ) {
        if ( false !== strpos( $query, '_LOCK(' ) ) {
            return 1;
        }
        $rows = $this->select( $query );
        if ( false !== strpos( $query, 'SUM(file_size)' ) ) {
            return array_sum( array_column( $rows, 'file_size' ) );
        }
        return $rows[0]['id'] ?? null;
    }
    public function insert( $table, $data ) {
        $this->insert_id = ++$this->changes;
        $this->tables[ $table ][] = array( 'id' => $this->insert_id ) + $data + array(
            'file_name' => '', 'file_url' => '', 'storage_key' => '', 'file_size' => 0, 'mime_type' => '', 'alt_text' => '',
            'caption' => '', 'poster_url' => '', 'annotations' => '', 'derivative_status' => '', 'derivative_error' => '', 'derivative_registry' => '',
        );
        return 1;
    }
    public function update( $table, $data, $where, $formats = null, $where_formats = null ) {
        $count = 0;
        foreach ( $this->tables[ $table ] ?? array() as $index => $row ) {
            foreach ( $where as $key => $value ) {
                if ( (string) ( $row[ $key ] ?? '' ) !== (string) $value ) {
                    continue 2;
                }
            }
            $this->tables[ $table ][ $index ] = array_merge( $row, $data );
            ++$count;
            ++$this->changes;
        }
        return $count;
    }
    public function delete( $table, $where, $formats = null ) {
        $before = count( $this->tables[ $table ] ?? array() );
        $this->tables[ $table ] = array_values( array_filter( $this->tables[ $table ] ?? array(), static fn( $row ) => (string) $row['id'] !== (string) $where['id'] ) );
        ++$this->changes;
        return $before - count( $this->tables[ $table ] );
    }
}
$wpdb = new TestWpdb();

/** Run a request through the registered route: permission first, then the callback. */
function call_route( $method, $path, $params = array(), $files = array() ) {
    foreach ( $GLOBALS['routes'] as $pattern => $endpoints ) {
        if ( ! preg_match( '#^' . $pattern . '$#', $path, $match ) ) {
            continue;
        }
        foreach ( $endpoints as $endpoint ) {
            if ( $endpoint['methods'] !== $method ) {
                continue;
            }
            $request = new WP_REST_Request( $params + array_filter( $match, 'is_string', ARRAY_FILTER_USE_KEY ), $files );
            $allowed = $endpoint['permission_callback']( $request );
            check( true === $allowed, "{$method} {$path} is permitted" );
            $result = $endpoint['callback']( $request );
            return $result instanceof TestResponse ? $result->data : $result;
        }
    }
    check( false, "route {$method} {$path} exists" );
}
