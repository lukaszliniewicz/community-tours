<?php
/**
 * A small WordPress for the media tests: real files in a temporary folder, a
 * real database in memory, and the plugin's own media services.
 *
 * Needs the PHP extensions sqlite3, gd and fileinfo.
 */

declare(strict_types=1);

foreach ( array( 'sqlite3', 'gd', 'fileinfo' ) as $ct_extension ) {
    if ( ! extension_loaded( $ct_extension ) ) {
        fwrite( STDERR, "FAIL: this test needs the PHP extension {$ct_extension}. Run it with -d extension={$ct_extension}.\n" );
        exit( 1 );
    }
}

// A warning in the plugin is a failure, unless it is silenced on purpose.
set_error_handler(
    static function( $level, $message, $file, $line ) {
        if ( error_reporting() & $level ) {
            throw new ErrorException( $message, 0, $level, $file, $line );
        }
        return false;
    }
);

$GLOBALS['ct_root'] = str_replace( '\\', '/', sys_get_temp_dir() ) . '/community-tour-media-' . bin2hex( random_bytes( 5 ) );
$GLOBALS['ct_user'] = 0;
$GLOBALS['ct_admins'] = array( 1 );
$GLOBALS['ct_options'] = array();
$GLOBALS['ct_filters'] = array();
$GLOBALS['ct_scheduled'] = array();
$GLOBALS['ct_locked'] = array();
$GLOBALS['ct_counted'] = array();
$GLOBALS['ct_before_cleanup'] = array();
$GLOBALS['ct_remote_get'] = static function() {
    return new WP_Error( 'http_request_failed', 'No network in tests.' );
};

define( 'ABSPATH', $GLOBALS['ct_root'] . '/home/site/public/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DB_NAME', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'GB_IN_BYTES', 1073741824 );
define( 'COMMUNITY_TOUR_VERSION', 'test' );
mkdir( ABSPATH . 'wp-content/uploads', 0777, true );
putenv( 'COMMUNITY_TOUR_MEDIA_CONVERTER=wp' );

register_shutdown_function(
    static function() {
        foreach ( $GLOBALS['ct_before_cleanup'] as $task ) {
            $task();
        }
        $GLOBALS['wpdb']->close();
        ct_remove_tree( $GLOBALS['ct_root'] );
    }
);

function ct_remove_tree( string $path ): void {
    if ( is_dir( $path ) ) {
        foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
            ct_remove_tree( $path . '/' . $name );
        }
        rmdir( $path );
    } elseif ( is_file( $path ) ) {
        unlink( $path );
    }
}

function ct_assert( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function ct_assert_error( $value, string $code, int $status, string $message ): void {
    ct_assert( is_wp_error( $value ), $message . ' (expected an error, got ' . json_encode( $value ) . ')' );
    ct_assert( $code === $value->get_error_code(), $message . ' (code ' . $value->get_error_code() . ')' );
    ct_assert( $status === (int) ( $value->get_error_data()['status'] ?? 0 ), $message . ' (wrong status)' );
}

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        list( $this->code, $this->message, $this->data ) = array( $code, $message, $data );
    }
    public function get_error_code() {
        return $this->code;
    }
    public function get_error_message() {
        return $this->message;
    }
    public function get_error_data() {
        return $this->data;
    }
}

class WP_REST_Request implements ArrayAccess {
    private $params;
    private $files = array();
    public function __construct( $params = array() ) {
        $this->params = is_array( $params ) ? $params : array();
    }
    public static function from_url( string $url ): self {
        parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $params );
        return new self( $params );
    }
    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }
    public function set_param( $key, $value ) {
        $this->params[ $key ] = $value;
    }
    public function get_header( $name ) {
        return null;
    }
    public function get_file_params() {
        return $this->files;
    }
    public function set_file_params( $files ) {
        $this->files = $files;
    }
    public function get_route() {
        return '/community-tour/v1/upload';
    }
    public function offsetExists( $key ): bool {
        return isset( $this->params[ $key ] );
    }
    #[ReturnTypeWillChange]
    public function offsetGet( $key ) {
        return $this->get_param( $key );
    }
    public function offsetSet( $key, $value ): void {
        $this->params[ $key ] = $value;
    }
    public function offsetUnset( $key ): void {
        unset( $this->params[ $key ] );
    }
}

class WP_REST_Response {
    public $headers = array();
    private $data;
    private $status;
    public function __construct( $data = null, $status = 200 ) {
        $this->data = $data;
        $this->status = $status;
    }
    public function get_data() {
        return $this->data;
    }
    public function is_error() {
        return $this->status >= 400;
    }
    public function header( $name, $value ) {
        $this->headers[ $name ] = $value;
    }
}

/**
 * The parts of wpdb the plugin uses, on SQLite.
 */
class Community_Tour_Test_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 0;
    public $queries = array();
    public $fail_insert_into = '';
    private $db;

    public function __construct() {
        $this->db = new SQLite3( ':memory:' );
        $this->db->createFunction( 'IF', static fn( $condition, $yes, $no ) => $condition ? $yes : $no, 3 );
        $this->db->createFunction(
            'GET_LOCK',
            static function( $name ) {
                return isset( $GLOBALS['ct_locked'][ $name ] ) ? 0 : 1;
            },
            2
        );
        $this->db->createFunction( 'RELEASE_LOCK', static fn( $name ) => 1, 1 );
        $this->db->exec(
            "CREATE TABLE wp_ct_media (id INTEGER PRIMARY KEY AUTOINCREMENT, tour_id INTEGER, file_name TEXT, file_url TEXT, mime_type TEXT, user_id INTEGER DEFAULT 0, source TEXT, attribution TEXT, metadata TEXT, file_size INTEGER DEFAULT 0, is_protected INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE wp_ct_upload_reservations (reservation_key TEXT PRIMARY KEY, upload_id TEXT, user_id INTEGER, tour_id INTEGER, file_name TEXT, expected_bytes INTEGER, received_bytes INTEGER, expires_at INTEGER, updated_at TEXT);
            CREATE TABLE wp_ct_tours (id INTEGER PRIMARY KEY, name TEXT, visibility TEXT DEFAULT 'private', allowed_editors TEXT, allowed_participants TEXT, loading_bg_url TEXT, loading_icon_url TEXT, description TEXT, documents TEXT, content_sections TEXT);
            CREATE TABLE wp_ct_tour_days (id INTEGER PRIMARY KEY, tour_id INTEGER, image_url TEXT, description TEXT);
            CREATE TABLE wp_ct_tour_stops (id INTEGER PRIMARY KEY, tour_id INTEGER, image_url TEXT, media TEXT, description TEXT, documents TEXT, content_sections TEXT);
            CREATE TABLE wp_ct_stories (id INTEGER PRIMARY KEY, tour_id INTEGER, stop_id INTEGER, parent_id INTEGER DEFAULT 0, user_id INTEGER, visibility TEXT DEFAULT 'tour', media TEXT, photo_url TEXT);"
        );
    }

    public function close() {
        $this->db->close();
    }

    public function prepare( $query, ...$args ) {
        $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
        return preg_replace_callback(
            '/%[dsf]/',
            function( $match ) use ( &$args ) {
                $value = array_shift( $args );
                // SQLite has no escape character for LIKE unless it is told.
                return '%d' === $match[0] ? (string) (int) $value : "'" . SQLite3::escapeString( (string) $value ) . "'";
            },
            $query
        );
    }

    public function esc_like( $text ) {
        return addcslashes( (string) $text, '_%\\' );
    }

    private function run( $query ) {
        $this->queries[] = $query;
        $query = preg_replace( "/( LIKE '(?:[^']|'')*')/", "$1 ESCAPE '\\'", $query );
        $result = @$this->db->query( $query );
        $this->last_error = false === $result ? $this->db->lastErrorMsg() : '';
        ct_assert( false !== $result, 'invalid SQL: ' . $this->last_error . ' in ' . $query );
        return $result;
    }

    public function get_results( $query, $format = ARRAY_A ) {
        if ( 0 === strpos( $query, 'SHOW COLUMNS' ) ) {
            return array( array( 'Field' => 'present' ) );
        }
        $result = $this->run( $query );
        $rows = array();
        while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) {
            // MySQL hands every value over as text.
            $rows[] = array_map( static fn( $value ) => null === $value ? null : (string) $value, $row );
        }
        return $rows;
    }

    public function get_row( $query, $format = null ) {
        $row = $this->get_results( $query )[0] ?? null;
        return ARRAY_A === $format || null === $row ? $row : (object) $row;
    }

    public function get_var( $query ) {
        if ( 0 === strpos( $query, 'SHOW TABLES' ) ) {
            return $this->prefix . 'ct_upload_reservations';
        }
        $row = $this->get_row( $query, ARRAY_A );
        return $row ? reset( $row ) : null;
    }

    public function query( $query ) {
        $this->run( $query );
        return $this->db->changes();
    }

    public function insert( $table, $data, $format = null ) {
        if ( $table === $this->prefix . $this->fail_insert_into ) {
            $this->last_error = 'a foreign key constraint fails';
            return false;
        }
        $values = $this->prepare( implode( ', ', array_fill( 0, count( $data ), '%s' ) ), array_values( $data ) );
        $this->run( "INSERT INTO {$table} (" . implode( ', ', array_keys( $data ) ) . ") VALUES ({$values})" );
        $this->insert_id = $this->db->lastInsertRowID();
        return 1;
    }

    private function pairs( $data, $glue ) {
        $pairs = array();
        foreach ( $data as $column => $value ) {
            $pairs[] = $this->prepare( "{$column} = %s", $value );
        }
        return implode( $glue, $pairs );
    }

    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        return $this->query( "UPDATE {$table} SET " . $this->pairs( $data, ', ' ) . ' WHERE ' . $this->pairs( $where, ' AND ' ) );
    }

    public function delete( $table, $where, $where_format = null ) {
        return $this->query( "DELETE FROM {$table} WHERE " . $this->pairs( $where, ' AND ' ) );
    }
}

/**
 * WordPress's GD editor, as far as derivatives need it.
 */
class Community_Tour_Test_Image_Editor {
    private $image;
    public function __construct( $path ) {
        // Like WordPress, this ignores the EXIF orientation.
        $this->image = imagecreatefromstring( file_get_contents( $path ) );
        imagepalettetotruecolor( $this->image );
    }
    public function get_size() {
        return array( 'width' => imagesx( $this->image ), 'height' => imagesy( $this->image ) );
    }
    public function set_quality( $quality = null ) {
        return true;
    }
    public function resize( $max_width, $max_height, $crop = false ) {
        $scale = min( $max_width / imagesx( $this->image ), $max_height / imagesy( $this->image ) );
        $this->image = imagescale( $this->image, max( 1, (int) round( imagesx( $this->image ) * $scale ) ), max( 1, (int) round( imagesy( $this->image ) * $scale ) ) );
        return true;
    }
    public function rotate( $angle ) {
        $this->image = imagerotate( $this->image, $angle, 0 );
        return true;
    }
    public function flip( $horizontal, $vertical ) {
        // The names of the arguments are WordPress's own.
        $mode = $horizontal && $vertical ? IMG_FLIP_BOTH : ( $horizontal ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL );
        return imageflip( $this->image, $mode );
    }
    public function save( $path = null, $mime_type = null ) {
        'image/webp' === $mime_type ? imagewebp( $this->image, $path, 90 ) : imagejpeg( $this->image, $path, 90 );
        return array( 'path' => $path ) + $this->get_size();
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}
function add_filter( $hook, $callback, $priority = 10, $arguments = 1 ) {
    $GLOBALS['ct_filters'][ $hook ][] = $callback;
}
function add_action( $hook, $callback, $priority = 10, $arguments = 1 ) {
    add_filter( $hook, $callback );
}
function apply_filters( $hook, $value, ...$args ) {
    foreach ( $GLOBALS['ct_filters'][ $hook ] ?? array() as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}
function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['ct_options'] ) ? unserialize( $GLOBALS['ct_options'][ $name ] ) : $default;
}
function update_option( $name, $value, $autoload = null ) {
    $is_changed = ! array_key_exists( $name, $GLOBALS['ct_options'] ) || serialize( $value ) !== $GLOBALS['ct_options'][ $name ];
    $GLOBALS['ct_options'][ $name ] = serialize( $value );
    return $is_changed;
}
function delete_option( $name ) {
    unset( $GLOBALS['ct_options'][ $name ] );
    return true;
}
function get_transient( $name ) {
    return get_option( '_transient_' . $name );
}
function set_transient( $name, $value, $seconds = 0 ) {
    return update_option( '_transient_' . $name, $value );
}
function wp_cache_delete( $key, $group = '' ) {
    return true;
}
function wp_cache_get( $key, $group = '' ) {
    return false;
}
function wp_cache_set( $key, $value, $group = '' ) {
    return true;
}
function wp_next_scheduled( $hook ) {
    return $GLOBALS['ct_scheduled'][ $hook ] ?? false;
}
function wp_schedule_single_event( $time, $hook ) {
    $GLOBALS['ct_scheduled'][ $hook ] = $time;
    return true;
}
function get_current_user_id() {
    return $GLOBALS['ct_user'];
}
function is_user_logged_in() {
    return $GLOBALS['ct_user'] > 0;
}
function current_user_can( $capability, ...$args ) {
    return in_array( $GLOBALS['ct_user'], $GLOBALS['ct_admins'], true );
}
function user_can( $user, $capability ) {
    return in_array( (int) $user, $GLOBALS['ct_admins'], true );
}
function get_current_blog_id() {
    return 1;
}
function community_tour_rate_limit_request( $bucket, $limit, $seconds ) {
    return ct_count_request( $bucket . ':' . $GLOBALS['ct_user'], $limit, $seconds );
}
function community_tour_rate_limit_identity( $bucket, $identity, $limit, $seconds ) {
    return ct_count_request( $bucket . ':' . $identity, $limit, $seconds );
}
function ct_count_request( $key, $limit, $seconds ) {
    $GLOBALS['ct_counted'][ $key ] = ( $GLOBALS['ct_counted'][ $key ] ?? 0 ) + 1;
    return $GLOBALS['ct_counted'][ $key ] > $limit
        ? new WP_Error( 'rate_limited', 'Too many requests.', array( 'status' => 429, 'retry_after' => $seconds ) )
        : false;
}
function home_url( $path = '' ) {
    return 'https://example.test' . $path;
}
function site_url( $path = '' ) {
    return 'https://example.test' . $path;
}
function rest_url( $path = '' ) {
    return 'https://example.test/wp-json/' . ltrim( $path, '/' );
}
function rest_ensure_response( $data ) {
    return new WP_REST_Response( $data );
}
function wp_upload_dir() {
    return array(
        'basedir' => rtrim( ABSPATH, '/' ) . '/wp-content/uploads',
        'baseurl' => 'https://example.test/wp-content/uploads',
        'error'   => false,
    );
}
function wp_remote_get( $url, $args = array() ) {
    return $GLOBALS['ct_remote_get']( $url );
}
function wp_remote_retrieve_body( $response ) {
    return $response['body'] ?? '';
}
function status_header( $status ) {
    http_response_code( $status );
}
function wp_salt( $scheme = '' ) {
    return 'a secret for tests';
}
function add_query_arg( $args, $url ) {
    list( $base, $query ) = array_pad( explode( '?', $url, 2 ), 2, '' );
    parse_str( $query, $current );
    return $base . '?' . http_build_query( array_merge( $current, $args ) );
}
function wp_get_image_editor( $path ) {
    return new Community_Tour_Test_Image_Editor( $path );
}
function wp_image_editor_supports( $args ) {
    return true;
}
function wp_mkdir_p( $path ) {
    return is_dir( $path ) || @mkdir( $path, 0777, true );
}
function wp_normalize_path( $path ) {
    return preg_replace( '#(?<!^)/+#', '/', str_replace( '\\', '/', (string) $path ) );
}
function wp_basename( $path ) {
    return basename( str_replace( '\\', '/', (string) $path ) );
}
function trailingslashit( $path ) {
    return rtrim( (string) $path, '/\\' ) . '/';
}
function plugin_dir_path( $file ) {
    return trailingslashit( dirname( $file ) );
}
function wp_parse_url( $url, $component = -1 ) {
    return parse_url( (string) $url, $component );
}
function wp_json_encode( $value, $flags = 0 ) {
    return json_encode( $value, $flags );
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function absint( $value ) {
    return abs( (int) $value );
}
function current_time( $type ) {
    return gmdate( 'Y-m-d H:i:s' );
}
function sanitize_file_name( $name ) {
    return trim( preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $name ), '-' );
}
function sanitize_key( $key ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) );
}
function sanitize_text_field( $text ) {
    return trim( strip_tags( (string) $text ) );
}
function wp_kses_post( $text ) {
    return (string) $text;
}
function wp_strip_all_tags( $text ) {
    return strip_tags( (string) $text );
}
/** Drops the same characters as WordPress does, which is what attacks on address checks rely on. */
function esc_url_raw( $url ) {
    $url = str_replace( ' ', '%20', ltrim( (string) $url ) );
    $url = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url );
    do {
        $url = str_ireplace( array( '%0d', '%0a' ), '', $url, $count );
    } while ( $count );
    $url = str_replace( ';//', '://', $url );
    if ( '' === $url ) {
        return '';
    }
    if ( ! str_contains( $url, ':' ) && ! in_array( $url[0], array( '/', '#', '?' ), true ) ) {
        $url = 'http://' . $url;
    }
    return preg_match( '#^(?:[/\#?]|https?://)#i', $url ) ? $url : '';
}
function esc_html( $text ) {
    return htmlspecialchars( (string) $text );
}
function __( $text, $domain = '' ) {
    return $text;
}
function wp_check_filetype( $name, $types = null ) {
    $extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
    return array( 'ext' => $extension, 'type' => '' );
}

$GLOBALS['wpdb'] = new Community_Tour_Test_Wpdb();

require_once __DIR__ . '/../../includes/services/class-media-storage.php';
require_once __DIR__ . '/../../includes/services/class-media-derivative-service.php';
require_once __DIR__ . '/../../includes/services/class-upload-service.php';
require_once __DIR__ . '/../../includes/controllers/class-upload-controller.php';

/**
 * A photo whose left half is red and whose right half is blue, as the sensor
 * recorded it.
 */
function ct_photo( int $width = 60, int $height = 40, string $app1 = '' ): string {
    $image = imagecreatetruecolor( $width, $height );
    imagefilledrectangle( $image, 0, 0, intdiv( $width, 2 ) - 1, $height, imagecolorallocate( $image, 220, 20, 20 ) );
    imagefilledrectangle( $image, intdiv( $width, 2 ), 0, $width, $height, imagecolorallocate( $image, 20, 20, 220 ) );
    // Makes every photo a different file.
    imagesetpixel( $image, 0, 0, imagecolorallocate( $image, random_int( 0, 255 ), random_int( 0, 255 ), random_int( 0, 255 ) ) );
    ob_start();
    imagejpeg( $image, null, 95 );
    $jpeg = ob_get_clean();
    return '' === $app1 ? $jpeg : substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 );
}

/**
 * EXIF as a phone writes it: device, orientation and a position (52 N, 21 E).
 */
function ct_phone_exif( int $orientation ): string {
    $make = "SecretPhone\0";
    $entry = static fn( $tag, $type, $count, $value ) => pack( 'vvV', $tag, $type, $count ) . $value;
    $ifd0_size = 2 + 3 * 12 + 4;
    $make_at = 8 + $ifd0_size;
    $gps_at = $make_at + strlen( $make );
    $gps_data_at = $gps_at + 2 + 4 * 12 + 4;
    $ifd0 = pack( 'v', 3 )
        . $entry( 0x010F, 2, strlen( $make ), pack( 'V', $make_at ) )
        . $entry( 0x0112, 3, 1, pack( 'vv', $orientation, 0 ) )
        . $entry( 0x8825, 4, 1, pack( 'V', $gps_at ) )
        . pack( 'V', 0 );
    $gps = pack( 'v', 4 )
        . $entry( 1, 2, 2, "N\0\0\0" )
        . $entry( 2, 5, 3, pack( 'V', $gps_data_at ) )
        . $entry( 3, 2, 2, "E\0\0\0" )
        . $entry( 4, 5, 3, pack( 'V', $gps_data_at + 24 ) )
        . pack( 'V', 0 )
        . pack( 'V6', 52, 1, 0, 1, 0, 1 )
        . pack( 'V6', 21, 1, 0, 1, 0, 1 );
    return "Exif\0\0II*\0" . pack( 'V', 8 ) . $ifd0 . $make . $gps;
}

function ct_temporary_file( string $bytes ): string {
    $path = $GLOBALS['ct_root'] . '/tmp-' . bin2hex( random_bytes( 6 ) );
    file_put_contents( $path, $bytes );
    return $path;
}

/**
 * Save a photo as a user, without the upload protocol.
 */
function ct_add_photo( int $user_id, int $tour_id, string $name = 'IMG_0001.jpg', ?string $bytes = null ): array {
    $previous = $GLOBALS['ct_user'];
    $GLOBALS['ct_user'] = $user_id;
    $result = ( new Community_Tour_Upload_Service() )->finalize_media_file( ct_temporary_file( $bytes ?? ct_photo() ), $name, $tour_id );
    $GLOBALS['ct_user'] = $previous;
    ct_assert( ! is_wp_error( $result ), 'a photo can be saved: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
    return $result;
}

function ct_media_row( int $media_id ): ?array {
    return Community_Tour_Media_Derivative_Service::get_media_row( $media_id );
}

function ct_media_metadata( int $media_id ): array {
    return json_decode( ct_media_row( $media_id )['metadata'], true );
}

/**
 * Whether a request for a URL would be let in for the current user.
 */
function ct_can_open( string $url, int $media_id ): bool {
    return Community_Tour_Media_Reference_Service::can_request_access_media( ct_media_row( $media_id ), WP_REST_Request::from_url( $url ) );
}

function ct_private_root(): string {
    return ( new Community_Tour_Protected_Local_Media_Storage() )->get_root();
}
