<?php

declare(strict_types=1);

require __DIR__ . '/support/translation-stubs.php';

$test_root = sys_get_temp_dir() . '/community-tour-media-' . bin2hex( random_bytes( 5 ) );
$test_private_root = $test_root . '-private';
define( 'ABSPATH', $test_root . '/public/' );
define( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR', $test_private_root );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );

class WP_Error {
    private $code;
    private $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }
}

class WP_REST_Request {
    private $params = array();

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }

    public function set_param( $key, $value ) {
        $this->params[ $key ] = $value;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function site_url( $path = '' ) {
    return 'https://example.test' . $path;
}

function wp_normalize_path( $path ) {
    return str_replace( '\\', '/', $path );
}

function wp_unslash( $value ) {
    return $value;
}

function apply_filters( $hook, $value ) {
    return $value;
}

function wp_salt( $scheme = 'auth' ) {
    return 'community-tour-regression-secret-' . (string) $scheme;
}

function rest_url( $path = '' ) {
    return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function add_query_arg( $query, $url ) {
    return (string) $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . http_build_query( $query );
}

function esc_url_raw( $value ) {
    return (string) $value;
}

function absint( $value ) {
    return abs( (int) $value );
}

function wp_parse_url( $url, $component = -1 ) {
    return parse_url( $url, $component );
}

function wp_basename( $path ) {
    return basename( $path );
}

function wp_upload_dir() {
    return array(
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://example.test/wp-content/uploads',
    );
}

function wp_mkdir_p( $path ) {
    return is_dir( $path ) || mkdir( $path, 0777, true );
}

function trailingslashit( $path ) {
    return rtrim( $path, '/\\' ) . '/';
}

function sanitize_file_name( $name ) {
    return preg_replace( '/[^a-zA-Z0-9._-]/', '-', $name );
}

function sanitize_key( $key ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) );
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function wp_json_encode( $value ) {
    return json_encode( $value );
}

function wp_unique_filename( $directory, $file_name ) {
    $candidate = $file_name;
    $info = pathinfo( $file_name );
    $index = 1;
    while ( file_exists( rtrim( $directory, '/\\' ) . '/' . $candidate ) ) {
        $candidate = $info['filename'] . '-' . $index;
        if ( ! empty( $info['extension'] ) ) {
            $candidate .= '.' . $info['extension'];
        }
        $index++;
    }
    return $candidate;
}

function wp_check_filetype( $file_name, $mimes = null ) {
    $extension = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
    $types = array(
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'svg'  => 'image/svg+xml',
        'mp4'  => 'video/mp4',
        'm4v'  => 'video/mp4',
        'mov'  => 'video/quicktime',
        'webm' => 'video/webm',
    );

    return isset( $types[ $extension ] )
        ? array( 'ext' => $extension, 'type' => $types[ $extension ] )
        : array( 'ext' => false, 'type' => false );
}

function wp_check_filetype_and_ext( $file, $file_name, $mimes = null ) {
    return array_merge(
        wp_check_filetype( $file_name, $mimes ),
        array( 'proper_filename' => false )
    );
}

function fail_media_test( $message ) {
    fwrite( STDERR, "FAIL: {$message}\n" );
    exit( 1 );
}

mkdir( ABSPATH, 0777, true );
require_once __DIR__ . '/../includes/services/class-media-storage.php';
require_once __DIR__ . '/../includes/services/class-media-derivative-service.php';
require_once __DIR__ . '/../includes/services/class-upload-service.php';
require_once __DIR__ . '/../includes/services/class-media-audit-service.php';
require_once __DIR__ . '/../includes/services/class-docs-service.php';

$driver = new Community_Tour_Protected_Local_Media_Storage();
if ( is_wp_error( $driver->ensure_ready() ) ) {
    fail_media_test( 'Protected storage should initialize outside ABSPATH.' );
}

$source = $test_root . '/source.jpg';
file_put_contents( $source, 'media-storage-regression' );
$stored = $driver->store( $source, 'tour_7/example.jpg', false );
if ( is_wp_error( $stored ) || ! file_exists( $stored['path'] ) ) {
    fail_media_test( 'Protected storage should copy a source file.' );
}
if ( hash_file( 'sha256', $source ) !== $stored['checksum'] ) {
    fail_media_test( 'Protected storage should report the verified checksum.' );
}
if ( ! is_wp_error( $driver->resolve( '../public/file.jpg' ) ) ) {
    fail_media_test( 'Protected storage must reject traversal keys.' );
}
if ( ! Community_Tour_Media_Storage::is_public_visibility( 'public' ) || Community_Tour_Media_Storage::is_public_visibility( 'participants_only' ) ) {
    fail_media_test( 'Visibility classification is incorrect.' );
}
if ( ! Community_Tour_Media_Derivative_Service::row_belongs_to_tour( array( 'tour_id' => 7 ), 7 ) ) {
    fail_media_test( 'A media row must be accepted in its owning tour context.' );
}
if ( Community_Tour_Media_Derivative_Service::row_belongs_to_tour( array( 'tour_id' => 8 ), 7 ) ) {
    fail_media_test( 'A media row must not be accepted in an unrelated tour context.' );
}

$signing_request = new WP_REST_Request();
$signed_media_url = Community_Tour_Media_Storage::original_route_url( 42, $signing_request, 7 );
$signed_query = array();
parse_str( (string) parse_url( $signed_media_url, PHP_URL_QUERY ), $signed_query );
foreach ( $signed_query as $key => $value ) {
    $signing_request->set_param( $key, $value );
}
if (
    empty( $signed_query['ct_media_sig'] )
    || empty( $signed_query['ct_media_exp'] )
    || ! Community_Tour_Signed_Media_URL::verify_request( $signing_request, 'media:42', 7 )
    || Community_Tour_Signed_Media_URL::verify_request( $signing_request, 'media:43', 7 )
    || false !== strpos( $signed_media_url, 'token=' )
) {
    fail_media_test( 'Protected browser media uses a short-lived resource-scoped signature rather than a share token.' );
}

$legacy_variant_url = 'https://example.test/wp-content/uploads/community-tour/tour_7/photo-name-large.webp';
$legacy_variant_row = array(
    'id'       => 41,
    'metadata' => wp_json_encode(
        array(
            'legacy_urls' => array(
                'https://production.example/wp-content/uploads/community-tour/tour_7/photo-name.jpg',
            ),
        )
    ),
);
if ( ! Community_Tour_Media_URL::matches_row( $legacy_variant_url, $legacy_variant_row ) ) {
    fail_media_test( 'Legacy derivative lookup should match the same path family across cloned hosts.' );
}
if ( Community_Tour_Media_URL::matches_row( str_replace( 'tour_7', 'tour_8', $legacy_variant_url ), $legacy_variant_row ) ) {
    fail_media_test( 'Legacy derivative lookup must not cross tour directory boundaries.' );
}

$reference_patterns = Community_Tour_Media_Reference_Service::reference_patterns_for_row(
    array(
        'id'       => 42,
        'file_url' => 'https://example.test/wp-json/community-tour/v1/media/42/original',
        'metadata' => wp_json_encode(
            array(
                'legacy_urls' => array(
                    'https://production.example/wp-content/uploads/community-tour/tour_7/photo%20name.jpg',
                ),
            )
        ),
    )
);
if (
    ! in_array( '/wp-content/uploads/community-tour/tour_7/photo%20name.jpg', $reference_patterns, true )
    || ! in_array( '/wp-content/uploads/community-tour/tour_7/photo name.jpg', $reference_patterns, true )
) {
    fail_media_test( 'Media-reference patterns should include encoded and decoded host-independent legacy paths.' );
}

$docs_signing_request = new WP_REST_Request();
$signed_docs_url = Community_Tour_Docs_Service::protected_media_url( 55, $docs_signing_request, 7, 'thumb' );
$signed_docs_query = array();
parse_str( (string) parse_url( $signed_docs_url, PHP_URL_QUERY ), $signed_docs_query );
foreach ( $signed_docs_query as $key => $value ) {
    $docs_signing_request->set_param( $key, $value );
}
if (
    ( $signed_docs_query['profile'] ?? '' ) !== 'thumb'
    || ! Community_Tour_Signed_Media_URL::verify_request( $docs_signing_request, 'docs-media:55', 7 )
    || Community_Tour_Signed_Media_URL::verify_request( $docs_signing_request, 'docs-media:55', 8 )
    || Community_Tour_Signed_Media_URL::verify_request( $docs_signing_request, 'media:55', 7 )
) {
    fail_media_test( 'Tour documentation media capabilities are signed and isolated from tour media capabilities.' );
}

class Community_Tour_Missing_Media_Test_Wpdb {
    public $prefix = 'wp_';
    public $row = array();

    public function update( $table, $data, $where, $formats = array(), $where_formats = array() ) {
        $this->row = array_merge( $this->row, $data );
        return 1;
    }
}

$legacy_directory = ABSPATH . 'wp-content/uploads/community-tour/tour_7';
wp_mkdir_p( $legacy_directory );
$legacy_profile_path = $legacy_directory . '/missing-photo-large.webp';
$legacy_original_recovery_path = $legacy_directory . '/missing-photo-large.jpg';
file_put_contents( $legacy_profile_path, 'recovered-webp-profile' );
file_put_contents( $legacy_original_recovery_path, 'recovered-jpeg-original' );

$missing_media_row = array(
    'id'         => 99,
    'tour_id'    => 7,
    'file_name'  => 'missing-photo.jpg',
    'file_url'   => 'https://example.test/wp-content/uploads/community-tour/tour_7/missing-photo.jpg',
    'file_size'  => 0,
    'mime_type'  => 'image/jpeg',
    'metadata'   => wp_json_encode(
        array(
            'derivatives' => array(
                'profiles' => array(
                    'large' => array(
                        'url'       => 'https://old.example.test/wp-content/uploads/community-tour/tour_7/missing-photo-large.webp',
                        'width'     => 1200,
                        'height'    => 800,
                        'bytes'     => 999,
                        'converter' => 'cwebp',
                    ),
                ),
                'legacy_variants' => array(
                    'large' => array(
                        'url' => 'https://old.example.test/wp-content/uploads/community-tour/tour_7/missing-photo-large.jpg',
                    ),
                ),
            ),
        )
    ),
);
$wpdb = new Community_Tour_Missing_Media_Test_Wpdb();
$wpdb->row = $missing_media_row;
$protect_missing = new ReflectionMethod( Community_Tour_Media_Storage::class, 'protect_missing_legacy_row' );
$protected_missing = $protect_missing->invoke( null, $missing_media_row );
if ( is_wp_error( $protected_missing ) ) {
    fail_media_test( 'A missing original with surviving derivatives should be recovered into protected storage.' );
}
$recovered_metadata = Community_Tour_Media_Storage::metadata_array( $wpdb->row['metadata'] ?? '' );
$recovered_source = Community_Tour_Media_Storage::source_path_for_row( $wpdb->row );
$recovered_profile_key = $recovered_metadata['derivatives']['profiles']['large']['storage_key'] ?? '';
if (
    is_wp_error( $recovered_source )
    || 'jpg' !== strtolower( pathinfo( $recovered_source, PATHINFO_EXTENSION ) )
    || 'protected_local' !== ( $recovered_metadata['storage']['driver'] ?? '' )
    || empty( $recovered_profile_key )
    || is_wp_error( $driver->resolve( $recovered_profile_key ) )
    || file_exists( $legacy_profile_path )
    || file_exists( $legacy_original_recovery_path )
    || ! empty( $recovered_metadata['privacy_migration']['pending_cleanup'] )
) {
    fail_media_test( 'Recovered media must prefer a compatible original, retain protected profiles, and remove public copies.' );
}

$fully_missing_row = array(
    'id'         => 100,
    'tour_id'    => 7,
    'file_name'  => 'fully-missing.png',
    'file_url'   => 'https://example.test/wp-content/uploads/community-tour/tour_7/fully-missing.png',
    'file_size'  => 0,
    'mime_type'  => 'image/png',
    'metadata'   => wp_json_encode( array() ),
);
$wpdb->row = $fully_missing_row;
$protected_missing = $protect_missing->invoke( null, $fully_missing_row );
$quarantined_metadata = Community_Tour_Media_Storage::metadata_array( $wpdb->row['metadata'] ?? '' );
if (
    is_wp_error( $protected_missing )
    || empty( $quarantined_metadata['storage']['missing'] )
    || 'protected_local' !== ( $quarantined_metadata['storage']['driver'] ?? '' )
    || ! is_wp_error( Community_Tour_Media_Storage::source_path_for_row( $wpdb->row ) )
) {
    fail_media_test( 'A media row with no surviving files should be explicitly quarantined behind the protected route.' );
}

$recovered_keys = array(
    $recovered_metadata['storage']['key'] ?? '',
    $recovered_profile_key,
);
foreach ( array_unique( array_filter( $recovered_keys ) ) as $recovered_key ) {
    $driver->delete( $recovered_key );
}

$legacy_url = 'https://example.test/wp-content/uploads/community-tour/tour_7/example.jpg';
$protected_url = 'https://example.test/wp-json/community-tour/v1/media/42/original';
class Community_Tour_Media_Test_Wpdb {
    public $prefix = 'wp_';
    public $candidate_query = '';

    public function prepare( $query, ...$args ) {
        $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
        return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
    }

    public function get_row( $prepared, $format ) {
        return null;
    }

    public function esc_like( $value ) {
        return addcslashes( $value, '_%\\' );
    }

    public function get_results( $prepared, $format ) {
        $this->candidate_query = $prepared;
        return array(
            array(
                'id'         => 42,
                'file_name'  => 'example.jpg',
                'file_url'   => 'https://example.test/wp-json/community-tour/v1/media/42/original',
                'metadata'   => json_encode( array( 'legacy_urls' => array( 'https://example.test/wp-content/uploads/community-tour/tour_7/example.jpg' ) ) ),
            ),
        );
    }
}

$wpdb = new Community_Tour_Media_Test_Wpdb();
$upload_service = new Community_Tour_Upload_Service();
$canonical = $upload_service->canonicalize_source_url( $legacy_url );
if ( $protected_url !== $canonical ) {
    fail_media_test( 'JSON-escaped legacy URLs should resolve through the filename-assisted lookup.' );
}
if ( false === strpos( $wpdb->candidate_query, "m.file_name = 'example.jpg'" ) ) {
    fail_media_test( 'Legacy URL candidate lookup must include the media filename.' );
}
// WordPress numbers a file whose name is taken. The row keeps the plain name.
foreach ( array( 'temple-1.jpg', 'temple-large.webp', 'temple-12-large.webp' ) as $numbered_name ) {
    ( new Community_Tour_Upload_Service() )->canonicalize_source_url( 'https://example.test/wp-content/uploads/community-tour/tour_7/' . $numbered_name );
    if ( false === strpos( $wpdb->candidate_query, "m.file_name LIKE 'temple.%'" ) ) {
        fail_media_test( 'The lookup of ' . $numbered_name . ' must consider the row of temple.jpg.' );
    }
}

$docs_service_reflection = new ReflectionClass( Community_Tour_Docs_Service::class );
$docs_service = $docs_service_reflection->newInstanceWithoutConstructor();
$validate_docs_media = $docs_service_reflection->getMethod( 'validate_docs_media_file_content' );

$svg_path = $test_root . '/active.svg';
file_put_contents( $svg_path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
$validation = $validate_docs_media->invoke( $docs_service, $svg_path, 'active.svg', 'image/svg+xml' );
if ( ! is_wp_error( $validation ) || 'unsafe_svg' !== $validation->get_error_code() ) {
    fail_media_test( 'Docs media must reject an SVG extension and MIME type.' );
}

$disguised_svg_path = $test_root . '/active.png';
file_put_contents( $disguised_svg_path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
$validation = $validate_docs_media->invoke( $docs_service, $disguised_svg_path, 'active.png', 'image/png' );
if ( ! is_wp_error( $validation ) || 'unsafe_svg' !== $validation->get_error_code() ) {
    fail_media_test( 'Docs media must reject SVG content disguised with an allowed extension.' );
}

$mismatched_path = $test_root . '/plain.jpg';
file_put_contents( $mismatched_path, 'plain text is not a JPEG image' );
$validation = $validate_docs_media->invoke( $docs_service, $mismatched_path, 'plain.jpg', 'image/jpeg' );
if ( ! is_wp_error( $validation ) || 'invalid_file_content' !== $validation->get_error_code() ) {
    fail_media_test( 'Docs media must reject content that does not match its declared extension and MIME type.' );
}

$png_path = $test_root . '/pixel.png';
file_put_contents(
    $png_path,
    base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' )
);
$validation = $validate_docs_media->invoke( $docs_service, $png_path, 'pixel.png', 'image/png' );
if ( 'image/png' !== $validation ) {
    fail_media_test( 'A valid PNG remains accepted by docs media validation.' );
}

// The migration must not replace a newer upload or delete an unowned source.
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
$migration_options = array();
function get_option( $key, $default = false ) { return $GLOBALS['migration_options'][$key] ?? $default; }
function update_option( $key, $value, $autoload = false ) { $GLOBALS['migration_options'][$key] = $value; return true; }
function current_time( $type ) { return date( 'Y-m-d H:i:s' ); }
function wp_next_scheduled( $hook ) { return false; }
function wp_schedule_single_event( $time, $hook ) { return true; }
class Docs_Migration_Test_DB {
    public $prefix = 'wp_';
    public $row;
    public $replace_before_update = false;
    public function prepare( $query, ...$args ) { return $query; }
    public function get_results( $query, $format = null ) { return array( $this->row ); }
    public function update( $table, $data, $where, $formats = array(), $where_formats = array() ) {
        if ( $this->replace_before_update ) {
            $this->replace_before_update = false;
            $this->row['storage_key'] = 'concurrent-winner';
        }
        foreach ( $where as $key => $value ) {
            if ( (string) ( $this->row[$key] ?? '' ) !== (string) $value ) return 0;
        }
        $this->row = array_merge( $this->row, $data );
        return 1;
    }
}
$wpdb = new Docs_Migration_Test_DB();
$uploads = wp_upload_dir();
wp_mkdir_p( $uploads['basedir'] );
$unowned_source = $uploads['basedir'] . '/another-product.png';
file_put_contents( $unowned_source, file_get_contents( $png_path ) );
$wpdb->row = array( 'id'=>555, 'scope'=>'tour', 'tour_id'=>7, 'placeholder_id'=>'legacy', 'storage_key'=>'', 'file_name'=>'legacy.png', 'file_url'=>$uploads['baseurl'].'/another-product.png' );
Community_Tour_Docs_Service::process_privacy_migration_batch();
if ( empty( $wpdb->row['storage_key'] ) || ! is_file( $unowned_source ) ) fail_media_test( 'Migration must preserve originals outside Docs-owned storage.' );
$before_copies = glob( $test_private_root . '/docs/tour_7/*' );
$migration_options = array();
$wpdb->row = array( 'id'=>556, 'scope'=>'tour', 'tour_id'=>7, 'placeholder_id'=>'race', 'storage_key'=>'', 'file_name'=>'race.png', 'file_url'=>$uploads['baseurl'].'/another-product.png' );
$wpdb->replace_before_update = true;
Community_Tour_Docs_Service::process_privacy_migration_batch();
if ( $wpdb->row['storage_key'] !== 'concurrent-winner' || glob( $test_private_root . '/docs/tour_7/*' ) !== $before_copies || ! is_file( $unowned_source ) ) fail_media_test( 'Migration CAS miss must preserve the newer upload and remove only its own uncommitted copy.' );
@unlink( $unowned_source );
foreach ( $before_copies as $copy ) @unlink( $copy );
@rmdir( $test_private_root . '/docs/tour_7' );
@rmdir( $test_private_root . '/docs' );

@unlink( $stored['path'] );
@unlink( $source );
@unlink( $svg_path );
@unlink( $disguised_svg_path );
@unlink( $mismatched_path );
@unlink( $png_path );
@rmdir( $legacy_directory );
@rmdir( dirname( $legacy_directory ) );
@rmdir( dirname( dirname( $legacy_directory ) ) );
@rmdir( $test_private_root . '/recovered/tour_7/media_99' );
@rmdir( $test_private_root . '/recovered/tour_7' );
@rmdir( $test_private_root . '/recovered' );
@rmdir( dirname( $stored['path'] ) );
@rmdir( COMMUNITY_TOUR_PRIVATE_MEDIA_DIR );
@rmdir( ABSPATH );
@rmdir( $test_root );

fwrite( STDOUT, "PASS: media storage regression checks\n" );
