<?php

declare(strict_types=1);

require __DIR__ . '/support/translation-stubs.php';

$test_root = sys_get_temp_dir() . '/community-tour-upload-security-' . bin2hex( random_bytes( 5 ) );
$public_root = $test_root . '/public';
$uploads_root = $public_root . '/wp-content/uploads';
mkdir( $public_root . '/wp-admin/includes', 0777, true );
mkdir( $uploads_root, 0777, true );
file_put_contents( $public_root . '/wp-admin/includes/file.php', "<?php\n" );

define( 'ABSPATH', $public_root . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_data() {
        return $this->data;
    }
}

class Community_Tour_Test_Response {
    private $data;
    private $headers = array();

    public function __construct( $data ) {
        $this->data = $data;
    }

    public function get_data() {
        return $this->data;
    }

    public function header( $name, $value ) {
        $this->headers[ (string) $name ] = (string) $value;
    }
}

class Community_Tour_Story_Access_Service {
    public static function get_current_tour_access( $tour_id, $request = null ) {
        return array( 'can_edit' => true );
    }
}

class WP_REST_Request {
    private $params = array();
    private $file_params = array();

    public function __construct( $method = '' ) {
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }

    public function set_param( $key, $value ) {
        $this->params[ $key ] = $value;
    }

    public function get_file_params() {
        return $this->file_params;
    }

    public function set_file_params( array $file_params ) {
        $this->file_params = $file_params;
    }
}

$GLOBALS['ct_upload_test_is_admin'] = false;
$GLOBALS['ct_upload_test_readable_attachments'] = array();
$GLOBALS['ct_upload_test_attachment_types'] = array();
$GLOBALS['ct_upload_test_attachment_urls'] = array();
$GLOBALS['ct_upload_test_attachment_files'] = array();
$GLOBALS['ct_upload_test_capability_checks'] = array();
$GLOBALS['ct_upload_test_root'] = $test_root;
$GLOBALS['ct_upload_test_uploads_root'] = $uploads_root;

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function community_tour_rate_limit_request( $bucket, $limit, $window ) {
    return true;
}

function community_tour_rate_limit_identity( $bucket, $identity, $limit, $window ) {
    return true;
}

function apply_filters( $hook, $value ) {
    return $value;
}

function home_url( $path = '/' ) {
    return 'https://example.test' . (string) $path;
}

function current_user_can( $capability, ...$args ) {
    $GLOBALS['ct_upload_test_capability_checks'][] = array( $capability, $args );
    if ( 'manage_options' === $capability ) {
        return ! empty( $GLOBALS['ct_upload_test_is_admin'] );
    }
    if ( 'read_post' === $capability ) {
        $attachment_id = isset( $args[0] ) ? (int) $args[0] : 0;
        return in_array( $attachment_id, $GLOBALS['ct_upload_test_readable_attachments'], true );
    }
    return false;
}

function get_current_user_id() {
    return 7;
}

function get_post_type( $post_id ) {
    return $GLOBALS['ct_upload_test_attachment_types'][ (int) $post_id ] ?? false;
}

function wp_get_attachment_url( $attachment_id ) {
    return $GLOBALS['ct_upload_test_attachment_urls'][ (int) $attachment_id ] ?? false;
}

function get_attached_file( $attachment_id ) {
    return $GLOBALS['ct_upload_test_attachment_files'][ (int) $attachment_id ] ?? false;
}

function absint( $value ) {
    return abs( (int) $value );
}

function esc_url_raw( $value ) {
    return trim( (string) $value );
}

function wp_kses_post( $value ) {
    return (string) $value;
}

function sanitize_text_field( $value ) {
    return trim( (string) $value );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}

function sanitize_file_name( $value ) {
    return preg_replace( '/[^a-zA-Z0-9._-]/', '-', (string) $value );
}

function wp_check_filetype( $file_name, $mimes = null ) {
    $extension = strtolower( pathinfo( (string) $file_name, PATHINFO_EXTENSION ) );
    $types = array(
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'mp4'  => 'video/mp4',
    );
    return isset( $types[ $extension ] )
        ? array( 'ext' => $extension, 'type' => $types[ $extension ] )
        : array( 'ext' => false, 'type' => false );
}

function wp_parse_url( $url, $component = -1 ) {
    return parse_url( (string) $url, $component );
}

function wp_upload_dir() {
    return array(
        'basedir' => $GLOBALS['ct_upload_test_uploads_root'],
        'baseurl' => 'https://example.test/wp-content/uploads',
    );
}

function wp_mkdir_p( $path ) {
    return is_dir( $path ) || mkdir( $path, 0777, true );
}

function wp_tempnam( $filename = '' ) {
    return tempnam( $GLOBALS['ct_upload_test_root'], 'ct-upload-' );
}

if ( ! function_exists( 'mime_content_type' ) ) {
    function mime_content_type( $path ) {
        $prefix = (string) file_get_contents( $path, false, null, 0, 3 );
        return "\xFF\xD8\xFF" === $prefix ? 'image/jpeg' : 'application/octet-stream';
    }
}

function rest_ensure_response( $data ) {
    return new Community_Tour_Test_Response( $data );
}

function community_tour_upload_test_fail( string $message ): void {
    fwrite( STDERR, "FAIL: {$message}\n" );
    exit( 1 );
}

function community_tour_upload_test_assert( $condition, string $message ): void {
    if ( ! $condition ) {
        community_tour_upload_test_fail( $message );
    }
}

function community_tour_upload_test_error( $value, string $code, int $status, string $message ): void {
    community_tour_upload_test_assert( is_wp_error( $value ), $message . ' (expected WP_Error)' );
    community_tour_upload_test_assert( $value->get_error_code() === $code, $message . ' (wrong code)' );
    $data = $value->get_error_data();
    community_tour_upload_test_assert(
        is_array( $data ) && (int) ( $data['status'] ?? 0 ) === $status,
        $message . ' (wrong status)'
    );
}

class Community_Tour_Upload_Test_Wpdb {
    public $prefix = 'wp_';
    public $last_query = '';

    public function prepare( $query, ...$args ) {
        return vsprintf( $query, $args );
    }

    public function get_results( $query, $format ) {
        $this->last_query = (string) $query;
        return array();
    }
}

class Community_Tour_Upload_Test_Service {
    public $captured_body = '';
    public $captured_source = '';
    public $chunk_calls = 0;

    public function finalize_media_file( $tmp, $file_name, $tour_id, $source, $attribution ) {
        $this->captured_body = (string) file_get_contents( $tmp );
        $this->captured_source = (string) $source;
        @unlink( $tmp );
        return array(
            'url' => 'https://example.test/wp-content/uploads/community-tour/' . $file_name,
            'attribution' => $attribution,
        );
    }

    public function handle_chunked_upload( $file, $chunk_index, $total_chunks, $file_name, $upload_id, $tour_id, $metadata, $expected_bytes ) {
        $this->chunk_calls++;
        return array(
            'url'       => 'https://example.test/wp-content/uploads/community-tour/' . $file_name,
            'mime_type' => 'image/jpeg',
        );
    }
}

require_once __DIR__ . '/../includes/services/class-upload-rate-limits.php';
require_once __DIR__ . '/../includes/controllers/class-upload-controller.php';

$controller_reflection = new ReflectionClass( Community_Tour_Upload_Controller::class );
$controller = $controller_reflection->newInstanceWithoutConstructor();
$service = new Community_Tour_Upload_Test_Service();
$service_property = $controller_reflection->getProperty( 'service' );
$service_property->setValue( $controller, $service );

// Chunk metadata and per-request size bounds are enforced before assembly work.
$chunk_path = $test_root . '/chunk.bin';
file_put_contents( $chunk_path, 'abc' );
$chunk_request = new WP_REST_Request( 'POST' );
$chunk_request->set_param( 'file_name', 'photo.jpg' );
$chunk_request->set_param( 'upload_id', 'upload123' );
$chunk_request->set_param( 'chunk_index', 0 );
$chunk_request->set_param( 'total_chunks', 129 );
$chunk_request->set_param( 'file_size', 6 );
$chunk_request->set_file_params(
    array(
        'file' => array(
            'tmp_name' => $chunk_path,
            'size'     => 3,
            'error'    => UPLOAD_ERR_OK,
        ),
    )
);
$chunk_response = $controller->handle_chunked_upload( $chunk_request );
community_tour_upload_test_error( $chunk_response, 'invalid_chunk_count', 400, 'chunk upload should reject an excessive declared count' );
community_tour_upload_test_assert( 0 === $service->chunk_calls, 'invalid chunk count should not reach assembly' );

$chunk_request->set_param( 'total_chunks', 2 );
$chunk_request->set_param( 'chunk_index', 2 );
$chunk_response = $controller->handle_chunked_upload( $chunk_request );
community_tour_upload_test_error( $chunk_response, 'invalid_chunk_index', 400, 'chunk index must remain within the declared count' );
community_tour_upload_test_assert( 0 === $service->chunk_calls, 'invalid chunk index should not reach assembly' );

$chunk_request->set_param( 'chunk_index', 0 );
$chunk_request->set_file_params(
    array(
        'file' => array(
            'tmp_name' => $chunk_path,
            'size'     => ( 8 * 1024 * 1024 ) + 1,
            'error'    => UPLOAD_ERR_OK,
        ),
    )
);
$chunk_response = $controller->handle_chunked_upload( $chunk_request );
community_tour_upload_test_error( $chunk_response, 'invalid_chunk_size', 413, 'chunk upload should reject an oversized request chunk' );
community_tour_upload_test_assert( 0 === $service->chunk_calls, 'oversized chunk should not reach assembly' );

$chunk_request->set_file_params(
    array(
        'file' => array(
            'tmp_name' => $chunk_path,
            'size'     => 3,
            'error'    => UPLOAD_ERR_OK,
        ),
    )
);
$chunk_response = $controller->handle_chunked_upload( $chunk_request );
community_tour_upload_test_assert( ! is_wp_error( $chunk_response ), 'valid bounded chunk should remain supported' );
community_tour_upload_test_assert( 1 === $service->chunk_calls, 'valid chunk should reach assembly exactly once' );

// Non-admin media-library queries never admit another user's protected rows.
$wpdb = new Community_Tour_Upload_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$tour_request = new WP_REST_Request( 'GET' );
$tour_request->set_param( 'tour_id', 12 );
$controller->get_media( $tour_request );
community_tour_upload_test_assert(
    false === strpos( $wpdb->last_query, 'WHERE m.is_protected' )
        && false === strpos( $wpdb->last_query, 'AND m.is_protected' ),
    'tour-scoped media query must not use is_protected as an authorization predicate'
);
community_tour_upload_test_assert(
    false !== strpos( $wpdb->last_query, '(m.tour_id = 12 OR (COALESCE(m.tour_id, 0) = 0 AND m.user_id = 7))' ),
    'tour-scoped media query should include the requested tour and caller-owned global media'
);

$wpdb->last_query = '';
$own_request = new WP_REST_Request( 'GET' );
$controller->get_media( $own_request );
community_tour_upload_test_assert(
    false !== strpos( $wpdb->last_query, 'WHERE m.user_id = 7' )
        && false === strpos( $wpdb->last_query, 'WHERE m.is_protected' )
        && false === strpos( $wpdb->last_query, 'AND m.is_protected' ),
    'unscoped media query should include caller-owned media only'
);

$GLOBALS['ct_upload_test_is_admin'] = true;
$wpdb->last_query = '';
$controller->get_media( $own_request );
community_tour_upload_test_assert(
    false === strpos( $wpdb->last_query, ' WHERE ' ),
    'administrators should retain the existing all-media view'
);
$GLOBALS['ct_upload_test_is_admin'] = false;

// WP Gallery imports require a readable attachment and ignore an attacker URL.
$canonical_path = $uploads_root . '/canonical.jpg';
$attacker_path = $uploads_root . '/attacker.jpg';
$canonical_body = (string) base64_decode(
    '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EB//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EB//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/EB//2Q==',
    true
);
file_put_contents( $canonical_path, $canonical_body );
file_put_contents( $attacker_path, 'attacker-selected-bytes' );
$GLOBALS['ct_upload_test_attachment_types'][101] = 'attachment';
$GLOBALS['ct_upload_test_attachment_urls'][101] = 'https://example.test/wp-content/uploads/canonical.jpg';
$GLOBALS['ct_upload_test_attachment_files'][101] = $canonical_path;
$GLOBALS['ct_upload_test_readable_attachments'] = array( 101 );

$gallery_request = new WP_REST_Request( 'POST' );
$gallery_request->set_param( 'source', 'wp_gallery' );
$gallery_request->set_param( 'attachment_id', 101 );
$gallery_request->set_param( 'url', 'https://example.test/wp-content/uploads/attacker.jpg' );
$gallery_response = $controller->sideload_media( $gallery_request );
community_tour_upload_test_assert( ! is_wp_error( $gallery_response ), 'readable gallery attachment should import' );
community_tour_upload_test_assert(
    $canonical_body === $service->captured_body,
    'gallery import must copy the canonical attachment file rather than the request URL'
);
community_tour_upload_test_assert(
    'wp_gallery' === $service->captured_source,
    'gallery import should preserve its source classification'
);

$GLOBALS['ct_upload_test_readable_attachments'] = array();
$forbidden_response = $controller->sideload_media( $gallery_request );
community_tour_upload_test_error(
    $forbidden_response,
    'forbidden',
    403,
    'unreadable gallery attachment should be rejected'
);

$invalid_attachment_request = new WP_REST_Request( 'POST' );
$invalid_attachment_request->set_param( 'source', 'wp_gallery' );
$invalid_attachment_request->set_param( 'url', 'https://example.test/wp-content/uploads/attacker.jpg' );
$invalid_attachment_response = $controller->sideload_media( $invalid_attachment_request );
community_tour_upload_test_error(
    $invalid_attachment_response,
    'invalid_attachment',
    400,
    'gallery import without attachment_id should be rejected'
);

class Community_Tour_Bulk_Upload_Test_Controller extends Community_Tour_Upload_Controller {
    public $seen_urls = array();

    public function __construct() {
    }

    public function sideload_media( $request ) {
        $url = $request->get_param( 'url' );
        $this->seen_urls[] = $url;
        return rest_ensure_response( array( 'url' => $url ) );
    }
}

$bulk_controller = new Community_Tour_Bulk_Upload_Test_Controller();
$too_many_request = new WP_REST_Request( 'POST' );
$too_many_request->set_param(
    'urls',
    array_map(
        static function( $index ) {
            return 'https://example.test/media-' . $index . '.jpg';
        },
        range( 1, 11 )
    )
);
$too_many_response = $bulk_controller->bulk_sideload_media( $too_many_request );
community_tour_upload_test_error( $too_many_response, 'too_many_urls', 400, 'bulk import should enforce its item cap' );
community_tour_upload_test_assert( array() === $bulk_controller->seen_urls, 'oversized bulk import should do no partial work' );

$invalid_item_request = new WP_REST_Request( 'POST' );
$invalid_item_request->set_param( 'urls', array( 'https://example.test/ok.jpg', array( 'not-a-string' ) ) );
$invalid_item_response = $bulk_controller->bulk_sideload_media( $invalid_item_request );
community_tour_upload_test_error( $invalid_item_response, 'invalid_url_item', 400, 'bulk import should reject non-string URL items' );
community_tour_upload_test_assert( array() === $bulk_controller->seen_urls, 'invalid bulk import should be prevalidated before work' );

$valid_bulk_request = new WP_REST_Request( 'POST' );
$valid_bulk_request->set_param( 'urls', array( ' https://example.test/one.jpg ', 'https://example.test/two.jpg' ) );
$valid_bulk_response = $bulk_controller->bulk_sideload_media( $valid_bulk_request );
community_tour_upload_test_assert( ! is_wp_error( $valid_bulk_response ), 'valid bounded bulk import should remain supported' );
community_tour_upload_test_assert(
    array( 'https://example.test/one.jpg', 'https://example.test/two.jpg' ) === $bulk_controller->seen_urls,
    'valid bulk URLs should be normalized and processed'
);

@unlink( $canonical_path );
@unlink( $attacker_path );
@unlink( $chunk_path );
@unlink( $uploads_root . '/community-tour/index.php' );
@rmdir( $uploads_root . '/community-tour' );
@rmdir( $uploads_root );
@rmdir( dirname( $uploads_root ) );
@rmdir( dirname( dirname( $uploads_root ) ) );
@unlink( $public_root . '/wp-admin/includes/file.php' );
@rmdir( $public_root . '/wp-admin/includes' );
@rmdir( $public_root . '/wp-admin' );
@rmdir( $public_root );
@rmdir( $test_root );

fwrite( STDOUT, "PASS: upload controller security regression checks\n" );
