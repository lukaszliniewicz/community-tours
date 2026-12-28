<?php

declare(strict_types=1);

require __DIR__ . '/support/translation-stubs.php';

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) {
        return trim( (string) $value );
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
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

        public function get_error_message() {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) {
        return $thing instanceof WP_Error;
    }
}

require_once __DIR__ . '/../includes/services/class-access-policy-service.php';
require_once __DIR__ . '/../includes/services/class-stop-authorization-service.php';

function fail_and_exit( string $message ): void {
    fwrite( STDERR, "FAIL: {$message}\n" );
    exit( 1 );
}

function assert_true( $condition, string $message ): void {
    if ( ! $condition ) {
        fail_and_exit( $message );
    }
}

function assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        fail_and_exit( $message . ' | expected=' . var_export( $expected, true ) . ' actual=' . var_export( $actual, true ) );
    }
}

function assert_wp_error( $value, string $expected_code, int $expected_status, string $message ): void {
    if ( ! is_wp_error( $value ) ) {
        fail_and_exit( $message . ' | expected WP_Error' );
    }

    $data = $value->get_error_data();
    $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
    assert_same( $expected_code, $value->get_error_code(), $message . ' (code)' );
    assert_same( $expected_status, $status, $message . ' (status)' );
}

// Access policy matrix checks.
$interaction = Community_Tour_Access_Policy_Service::derive_interaction_access( true, false, false, false, 'participants_only' );
assert_same( false, $interaction['can_comment'], 'Anonymous viewers cannot comment' );
assert_same( false, $interaction['can_post_story'], 'Anonymous viewers cannot post stories' );

$interaction = Community_Tour_Access_Policy_Service::derive_interaction_access( true, false, true, false, 'participants_only' );
assert_same( true, $interaction['can_comment'], 'Logged-in viewers can comment' );
assert_same( false, $interaction['can_post_story'], 'Non-participants cannot post when participants-only mode is active' );

$interaction = Community_Tour_Access_Policy_Service::derive_interaction_access( true, false, true, true, 'participants_only' );
assert_same( true, $interaction['can_post_story'], 'Participants can post in participants-only mode' );

$interaction = Community_Tour_Access_Policy_Service::derive_interaction_access( true, false, true, false, 'logged_in' );
assert_same( true, $interaction['can_post_story'], 'Any logged-in viewer can post in logged-in mode' );

$interaction = Community_Tour_Access_Policy_Service::derive_interaction_access( true, false, true, true, 'logged_in', true );
assert_same( false, $interaction['can_post_story'], 'Public read-only tours disable story publishing for non-editors' );

$interaction = Community_Tour_Access_Policy_Service::derive_interaction_access( false, true, false, false, 'participants_only' );
assert_same( true, $interaction['can_post_story'], 'Editors can always post stories' );

// Stop tampering checks.
$valid = Community_Tour_Stop_Authorization_Service::validate_stop_for_tour( 9, 5, 5, false );
assert_true( true === $valid, 'Matching stop and tour should pass' );

$valid = Community_Tour_Stop_Authorization_Service::validate_stop_for_tour( 0, 5, 0, true );
assert_true( true === $valid, 'Zero stop is allowed when allow_zero is true' );

$error = Community_Tour_Stop_Authorization_Service::validate_stop_for_tour( 0, 5, 0, false );
assert_wp_error( $error, 'invalid_stop', 400, 'Zero stop should fail when allow_zero is false' );

$error = Community_Tour_Stop_Authorization_Service::validate_stop_for_tour( 11, 5, 0, false );
assert_wp_error( $error, 'invalid_stop', 404, 'Unknown stop should fail with not found' );

$error = Community_Tour_Stop_Authorization_Service::validate_stop_for_tour( 11, 5, 8, false );
assert_wp_error( $error, 'forbidden', 403, 'Cross-tour stop tampering should be forbidden' );

// Docs visibility and WordPress attachment capability checks.
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ) {
        return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) );
    }
}
if ( ! function_exists( 'sanitize_title' ) ) {
    function sanitize_title( $value ) {
        return trim( strtolower( preg_replace( '/[^a-z0-9]+/i', '-', (string) $value ) ), '-' );
    }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) {
        return abs( (int) $value );
    }
}

$GLOBALS['docs_test_can_read_attachment'] = false;
$GLOBALS['docs_test_capability_calls'] = array();
$GLOBALS['docs_test_post_type'] = 'attachment';
$GLOBALS['access_test_current_user_id'] = 0;
$GLOBALS['access_test_logged_in'] = false;
$GLOBALS['access_test_admin_ids'] = array();
$GLOBALS['access_test_group_admin_ids'] = array();
$GLOBALS['access_test_group_member_ids'] = array();

if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability, ...$args ) {
        $GLOBALS['docs_test_capability_calls'][] = array( $capability, $args );
        if ( 'read_post' === $capability ) {
            return ! empty( $GLOBALS['docs_test_can_read_attachment'] );
        }
        if ( 'manage_options' === $capability ) {
            return in_array( (int) $GLOBALS['access_test_current_user_id'], $GLOBALS['access_test_admin_ids'], true );
        }
        return false;
    }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        return (int) $GLOBALS['access_test_current_user_id'];
    }
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
    function is_user_logged_in() {
        return ! empty( $GLOBALS['access_test_logged_in'] );
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $capability ) {
        return 'manage_options' === $capability
            && in_array( (int) $user_id, $GLOBALS['access_test_admin_ids'], true );
    }
}
if ( ! function_exists( 'groups_is_user_admin' ) ) {
    function groups_is_user_admin( $user_id, $group_id ) {
        return in_array( (int) $user_id, $GLOBALS['access_test_group_admin_ids'][ (int) $group_id ] ?? array(), true );
    }
}
if ( ! function_exists( 'groups_is_user_member' ) ) {
    function groups_is_user_member( $user_id, $group_id ) {
        return in_array( (int) $user_id, $GLOBALS['access_test_group_member_ids'][ (int) $group_id ] ?? array(), true );
    }
}
if ( ! function_exists( 'get_post_type' ) ) {
    function get_post_type( $post_id ) {
        return $GLOBALS['docs_test_post_type'];
    }
}

class Community_Tour_Tour_Service {
    public static $tour = null;

    public function get_tour( $tour_id ) {
        if ( ! is_array( self::$tour ) || (int) ( self::$tour['id'] ?? 0 ) !== (int) $tour_id ) {
            return null;
        }
        return self::$tour;
    }
}

class Community_Tour_Tour_Controller {
    public static $last_request = null;

    public function get_tour_access_state( $tour, $request = null ) {
        self::$last_request = $request;
        $token = $request ? (string) $request->get_param( 'token' ) : '';
        $valid_token = ! empty( $tour['share_token'] )
            && ! empty( $token )
            && hash_equals( (string) $tour['share_token'], $token );

        return array(
            'can_view' => 'public' === ( $tour['visibility'] ?? '' ) || $valid_token,
        );
    }
}

class Community_Tour_Docs_Test_Request {
    private $params;
    private $headers;

    public function __construct( array $params = array(), array $headers = array() ) {
        $this->params = $params;
        $this->headers = $headers;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }

    public function get_header( $key ) {
        return $this->headers[ strtolower( (string) $key ) ] ?? null;
    }
}

$private_tour = array(
    'visibility'                  => 'participants_only',
    'interaction_mode'            => 'participants_only',
    'participant_mode'            => 'select_users',
    'allowed_editors'             => '',
    'allowed_participants'        => '',
    'share_token'                 => 'access-token',
    'token_links_enabled'         => 1,
    'token_link_generation_scope' => 'admins',
);
$access = Community_Tour_Access_Policy_Service::resolve_current_user_access(
    $private_tour,
    new Community_Tour_Docs_Test_Request( array(), array( 'x-community-tour-token' => 'access-token' ) )
);
assert_same( true, $access['can_view'], 'A valid header token grants private-tour read access' );
assert_same( false, $access['can_post_story'], 'A share token never grants story-write access' );
assert_same( false, $access['can_generate_access_link'], 'A share token never grants token-generation access' );

$private_tour['token_links_enabled'] = 0;
$access = Community_Tour_Access_Policy_Service::resolve_current_user_access(
    $private_tour,
    new Community_Tour_Docs_Test_Request( array( 'token' => 'access-token' ) )
);
assert_same( false, $access['can_view'], 'Disabling token links invalidates otherwise matching tokens' );

$GLOBALS['access_test_current_user_id'] = 7;
$GLOBALS['access_test_logged_in'] = true;
$private_tour['token_links_enabled'] = 1;
$private_tour['allowed_editors'] = '7';
$access = Community_Tour_Access_Policy_Service::resolve_current_user_access( $private_tour );
assert_same( true, $access['can_edit'], 'Explicit tour editors retain edit access through the centralized policy' );
assert_same( true, $access['can_post_story'], 'Tour editors retain story-write access' );
assert_same( true, $access['can_generate_access_link'], 'Tour editors retain access-link generation rights' );

$GLOBALS['access_test_current_user_id'] = 9;
$GLOBALS['access_test_group_member_ids'][3] = array( 9 );
$group_tour = array_merge(
    $private_tour,
    array(
        'allowed_editors'      => '',
        'allowed_participants' => '',
        'bp_integration'       => 1,
        'bp_group_id'          => 3,
        'participant_mode'     => 'entire_group',
    )
);
$access = Community_Tour_Access_Policy_Service::resolve_current_user_access( $group_tour );
assert_same( true, $access['is_participant'], 'Integrated BuddyPress group members are tour participants' );
assert_same( true, $access['can_view'], 'Integrated BuddyPress group participants can view participant tours' );

$group_tour['bp_integration'] = 0;
$access = Community_Tour_Access_Policy_Service::resolve_user_access( $group_tour, 9 );
assert_same( false, $access['is_participant'], 'BuddyPress membership is ignored when tour integration is disabled' );
assert_same( false, $access['can_view'], 'Disabled BuddyPress integration cannot grant private-tour visibility' );

$read_only_tour = array_merge(
    $private_tour,
    array(
        'visibility'           => 'public_no_stories',
        'interaction_mode'     => 'logged_in',
        'allowed_editors'      => '',
        'allowed_participants' => '',
    )
);
$access = Community_Tour_Access_Policy_Service::resolve_user_access( $read_only_tour, 9 );
assert_same( true, $access['can_comment'], 'Authenticated users can still comment on public read-only tours' );
assert_same( false, $access['can_post_story'], 'Public read-only tours suppress non-editor story publishing' );

class Community_Tour_Response_Test_Upload_Service {
    public $primed = array();
    public $calls = array();

    public function prime_media_rows_for_response( $media_items ) {
        $this->primed = $media_items;
    }

    public function get_preferred_image_url_list_for_response( $image_urls, $profile, $request, $access_tour_id ) {
        $this->calls[] = array( $image_urls, $profile, $request, $access_tour_id );
        return 'signed:' . $image_urls;
    }
}

require_once __DIR__ . '/../includes/services/class-media-response-service.php';
require_once __DIR__ . '/../includes/services/class-tour-response-service.php';
$response_upload_service = new Community_Tour_Response_Test_Upload_Service();
$tour_response_service = new Community_Tour_Tour_Response_Service( $response_upload_service );
$directory_request = new Community_Tour_Docs_Test_Request();
$directory_images = $tour_response_service->prepare_directory_images_for_response(
    array( 'cover-1.jpg', ' cover-1.jpg ', 'cover-2.jpg', 'cover-3.jpg', 'cover-4.jpg', 'cover-5.jpg' ),
    $directory_request,
    42
);
assert_same(
    array( 'cover-1.jpg', 'cover-2.jpg', 'cover-3.jpg', 'cover-4.jpg' ),
    $response_upload_service->primed,
    'Directory cover lookup is deduplicated and bounded before media-row priming'
);
assert_same(
    array( 'signed:cover-1.jpg', 'signed:cover-2.jpg', 'signed:cover-3.jpg', 'signed:cover-4.jpg' ),
    $directory_images,
    'Directory covers are projected through the browser-native signing pipeline'
);
assert_same( 'card', $response_upload_service->calls[0][1] ?? null, 'Directory covers request the card derivative profile' );
assert_same( $directory_request, $response_upload_service->calls[0][2] ?? null, 'Directory cover signing receives the original REST request' );
assert_same( 42, $response_upload_service->calls[0][3] ?? null, 'Directory cover signatures are scoped to the containing tour' );

require_once __DIR__ . '/../includes/services/class-docs-service.php';
require_once __DIR__ . '/../includes/controllers/class-docs-controller.php';

$docs_controller_reflection = new ReflectionClass( Community_Tour_Docs_Controller::class );
$docs_controller = $docs_controller_reflection->newInstanceWithoutConstructor();

assert_same(
    true,
    $docs_controller->can_view_public_docs( new Community_Tour_Docs_Test_Request() ),
    'Global public documentation remains anonymously readable'
);

Community_Tour_Tour_Service::$tour = array(
    'id'          => 41,
    'visibility'  => 'public',
    'share_token' => '',
);
assert_same(
    true,
    $docs_controller->can_view_public_docs( new Community_Tour_Docs_Test_Request( array( 'tour_id' => 41 ) ) ),
    'Public tour documentation remains readable'
);

Community_Tour_Tour_Service::$tour = array(
    'id'          => 42,
    'visibility'  => 'participants_only',
    'share_token' => 'valid-share-token',
);
$error = $docs_controller->can_view_public_docs( new Community_Tour_Docs_Test_Request( array( 'tour_id' => 42 ) ) );
assert_wp_error( $error, 'forbidden', 403, 'Private tour documentation denies an anonymous request without access' );

$token_request = new Community_Tour_Docs_Test_Request(
    array(
        'tour_id' => 42,
        'token'   => 'valid-share-token',
    )
);
assert_same(
    true,
    $docs_controller->can_view_public_docs( $token_request ),
    'A valid tour share token grants access to tour documentation'
);
assert_same(
    $token_request,
    Community_Tour_Tour_Controller::$last_request,
    'Docs visibility passes the original request to the shared tour access policy'
);

Community_Tour_Tour_Service::$tour = null;
$error = $docs_controller->can_view_public_docs( new Community_Tour_Docs_Test_Request( array( 'tour_id' => 999 ) ) );
assert_wp_error( $error, 'not_found', 404, 'Unknown tour documentation does not fall back to global-only success' );

$docs_service_reflection = new ReflectionClass( Community_Tour_Docs_Service::class );
$docs_service = $docs_service_reflection->newInstanceWithoutConstructor();

$GLOBALS['docs_test_can_read_attachment'] = false;
$GLOBALS['docs_test_post_type'] = 'attachment';
$GLOBALS['docs_test_capability_calls'] = array();
$error = $docs_service->copy_attachment_media( 'global', 0, 'private-attachment', 77 );
assert_wp_error( $error, 'forbidden_attachment', 403, 'Unreadable WordPress attachments cannot be copied into public docs media' );
assert_same(
    array( 'read_post', array( 77 ) ),
    $GLOBALS['docs_test_capability_calls'][0] ?? null,
    'Attachment copy checks read_post against the selected attachment id'
);

$GLOBALS['docs_test_can_read_attachment'] = true;
$GLOBALS['docs_test_post_type'] = 'post';
$error = $docs_service->copy_attachment_media( 'global', 0, 'not-an-attachment', 77 );
assert_wp_error( $error, 'invalid_attachment', 400, 'Authorized users still must select an attachment post' );

fwrite( STDOUT, "PASS: permission regression checks\n" );
