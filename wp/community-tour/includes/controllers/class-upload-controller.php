<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Upload_Controller {

    private const MAX_BULK_SIDELOAD_ITEMS = 5;
    private const MAX_UPLOAD_CHUNKS = 128;
    private const MAX_UPLOAD_CHUNK_BYTES = 8 * 1024 * 1024;
    private const MAX_UPLOAD_BYTES = 64 * 1024 * 1024;
    private const MAX_SIDELOAD_BYTES = 32 * 1024 * 1024;

    private $service;

    public function __construct() {
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-upload-service.php';
        $this->service = new Community_Tour_Upload_Service();
    }

    public function register_routes() {
        add_filter( 'rest_post_dispatch', array( $this, 'add_retry_after_header' ), 10, 3 );

        register_rest_route( 'community-tour/v1', '/upload', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'handle_chunked_upload' ),
            'permission_callback' => array( $this, 'check_media_upload_permission' ),
        ));

        register_rest_route( 'community-tour/v1', '/media', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_media' ),
            'permission_callback' => array( $this, 'check_media_library_permission' ),
            'args'                => array(
                'page' => array(
                    'default'           => 1,
                    'sanitize_callback' => 'absint',
                    'validate_callback' => static function( $value ) {
                        return (int) $value >= 1 && (int) $value <= 200;
                    },
                ),
                'per_page' => array(
                    'default'           => 50,
                    'sanitize_callback' => 'absint',
                    'validate_callback' => static function( $value ) {
                        return (int) $value >= 1 && (int) $value <= 50;
                    },
                ),
            ),
        ));

        register_rest_route( 'community-tour/v1', '/media/(?P<id>\d+)/derivative/(?P<profile>[a-z0-9_-]+)', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_media_derivative' ),
            'permission_callback' => '__return_true',
        ));

        register_rest_route( 'community-tour/v1', '/media/(?P<id>\d+)/original', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'get_media_original' ),
            'permission_callback' => '__return_true',
        ));

        register_rest_route( 'community-tour/v1', '/media/sideload', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'sideload_media' ),
            'permission_callback' => array( $this, 'check_media_upload_permission' ),
        ));

        register_rest_route( 'community-tour/v1', '/media/bulk-sideload', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'bulk_sideload_media' ),
            'permission_callback' => array( $this, 'check_media_upload_permission' ),
        ));

        register_rest_route( 'community-tour/v1', '/media/(?P<id>\d+)', array(
            'methods'             => 'DELETE',
            'callback'            => array( $this, 'delete_media' ),
            'permission_callback' => array( $this, 'check_media_delete_permission' ),
        ));

        register_rest_route( 'community-tour/v1', '/media/(?P<id>\d+)/toggle-protect', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'toggle_protect_media' ),
            'permission_callback' => array( $this, 'check_media_owner_permission' ),
        ));

        register_rest_route( 'community-tour/v1', '/media/openverse', array(
            'methods'             => 'GET',
            'callback'            => array( $this, 'search_openverse' ),
            'permission_callback' => array( $this, 'check_media_library_permission' ),
        ));

        register_rest_route( 'community-tour/v1', '/media/openverse/register', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'register_openverse' ),
            'permission_callback' => function() { return current_user_can( 'manage_options' ); },
        ));
    }

    /**
     * Errors that pass with time say in how many seconds to try again.
     */
    public function add_retry_after_header( $response, $server, $request ) {
        // WordPress asks this for every plugin, and their errors can have any form.
        if ( 0 !== strpos( $request->get_route(), '/community-tour/v1/' ) || ! $response instanceof WP_REST_Response || ! $response->is_error() ) {
            return $response;
        }
        $data = $response->get_data();
        if ( is_array( $data ) && ! empty( $data['data']['retry_after'] ) ) {
            $response->header( 'Retry-After', (string) (int) $data['data']['retry_after'] );
        }
        return $response;
    }

    public function check_media_upload_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $tour_id = (int) $request->get_param( 'tour_id' );
        if ( $tour_id <= 0 ) {
            return current_user_can( 'manage_options' );
        }

        $access = $this->get_tour_access( $tour_id, $request );
        return ! empty( $access['can_post_story'] ) || ! empty( $access['can_edit'] );
    }

    public function check_media_library_permission( $request ) {
        return $this->check_media_upload_permission( $request );
    }

    /** Whoever sent the file, and the organisers of the tour it belongs to. */
    public function check_media_delete_permission( $request ) {
        if ( $this->check_media_owner_permission( $request ) ) {
            return true;
        }
        global $wpdb;
        $tour_id = $wpdb->get_var( $wpdb->prepare( "SELECT tour_id FROM {$wpdb->prefix}ct_media WHERE id = %d", (int) $request['id'] ) );
        if ( null === $tour_id ) {
            return is_user_logged_in(); // To be told that it is gone already.
        }
        return $tour_id > 0 && is_user_logged_in() && ! empty( $this->get_tour_access( $tour_id, $request )['can_edit'] );
    }

    public function check_media_owner_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        global $wpdb;
        $owner_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT user_id FROM {$wpdb->prefix}ct_media WHERE id = %d",
                (int) $request['id']
            )
        );
        return $owner_id > 0 && $owner_id === (int) get_current_user_id();
    }

    public function register_openverse( $request ) {
        $email = sanitize_email( $request->get_param('email') );
        if ( empty( $email ) ) {
            return new WP_Error( 'missing_email', __( 'Email is required.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $name = 'Community Tour Plugin - ' . get_bloginfo('name');
        $description = 'Fetching openly licensed images for interactive tours on ' . home_url();

        $response = wp_remote_post( 'https://api.openverse.org/v1/auth_tokens/register/', array(
            'timeout'             => 15,
            'redirection'         => 2,
            'limit_response_size' => 128 * 1024,
            'headers' => array(
                'Content-Type'    => 'application/json',
                'User-Agent'      => self::user_agent(),
                'Accept'          => 'application/json',
            ),
            'body' => wp_json_encode( array(
                'name'        => substr($name, 0, 150),
                'description' => substr($description, 0, 10000),
                'email'       => $email
            ) )
        ));

        if ( is_wp_error( $response ) ) {
            return new WP_Error(
                'openverse_register_error',
                /* translators: %s: what went wrong */
                sprintf( __( 'Network error connecting to Openverse: %s', 'community-tour' ), $response->get_error_message() ),
                array( 'status' => 502 )
            );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );

        if ( $code !== 201 ) {
            return self::openverse_error( $code );
        }

        $data = json_decode( $body, true, 16 );
        if ( empty( $data['client_id'] ) || empty( $data['client_secret'] ) ) {
            return new WP_Error( 'openverse_invalid_response', __( 'Did not receive credentials from Openverse.', 'community-tour' ), array( 'status' => 502 ) );
        }
        $client_id = substr( sanitize_text_field( (string) $data['client_id'] ), 0, 500 );
        $client_secret = substr( sanitize_text_field( (string) $data['client_secret'] ), 0, 1000 );
        if ( '' === $client_id || '' === $client_secret ) {
            return new WP_Error( 'openverse_invalid_response', __( 'Openverse returned invalid credentials.', 'community-tour' ), array( 'status' => 502 ) );
        }

        update_option( 'ct_openverse_client_id', $client_id );
        update_option( 'ct_openverse_client_secret', $client_secret );

        return rest_ensure_response( array(
            'success'       => true,
            'client_id'     => $client_id,
            'client_secret' => $client_secret,
        ) );
    }

    private static function openverse_error( $code ) {
        return 429 === (int) $code
            ? new WP_Error( 'openverse_busy', __( 'Openverse has had too many requests from this site. Please try again in a minute.', 'community-tour' ), array( 'status' => 503, 'retry_after' => 60 ) )
            /* translators: %d: HTTP status code */
            : new WP_Error( 'openverse_api_error', sprintf( __( 'Openverse did not answer this request (status %d). Please try again later, or upload a photo instead.', 'community-tour' ), $code ), array( 'status' => 502 ) );
    }

    private static function user_agent() {
        return 'CommunityTours/' . COMMUNITY_TOUR_VERSION . ' (+' . home_url( '/' ) . ')';
    }

    private function get_openverse_token() {
        $client_id = get_option('ct_openverse_client_id', '');
        $client_secret = get_option('ct_openverse_client_secret', '');

        if ( empty($client_id) || empty($client_secret) ) {
            return false;
        }

        $token = get_transient('ct_openverse_access_token');
        if ( $token ) {
            return $token;
        }

        $url = 'https://api.openverse.org/v1/auth_tokens/token/';
        $response = wp_remote_post( $url, array(
            'timeout'             => 15,
            'redirection'         => 2,
            'limit_response_size' => 64 * 1024,
            'headers' => array(
                'Content-Type'    => 'application/x-www-form-urlencoded',
                'User-Agent'      => self::user_agent(),
                'Accept'          => 'application/json',
            ),
            'body' => http_build_query( array(
                'grant_type'    => 'client_credentials',
                'client_id'     => $client_id,
                'client_secret' => $client_secret,
            ) )
        ));

        if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
            $body = json_decode( wp_remote_retrieve_body( $response ), true, 16 );
            if ( ! empty( $body['access_token'] ) ) {
                $access_token = substr( sanitize_text_field( (string) $body['access_token'] ), 0, 4096 );
                if ( '' === $access_token ) {
                    return false;
                }
                $expires_in = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 36000;
                $expires_in = max( 120, min( DAY_IN_SECONDS, $expires_in ) );
                set_transient( 'ct_openverse_access_token', $access_token, $expires_in - 60 );
                return $access_token;
            }
        }

        return false;
    }

    public function toggle_protect_media( $request ) {
        global $wpdb;
        $id = (int) $request['id'];
        $user_id = get_current_user_id();
        $is_admin = current_user_can( 'manage_options' );

        $media = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, is_protected FROM {$wpdb->prefix}ct_media WHERE id = %d", $id ) );

        if ( ! $media ) {
            return new WP_Error( 'not_found', __( 'Media not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        // Only the uploader or an admin can protect/unprotect the file
        if ( $media->user_id != $user_id && ! $is_admin ) {
            return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $new_status = $media->is_protected ? 0 : 1;
        $updated = $wpdb->update(
            "{$wpdb->prefix}ct_media",
            array( 'is_protected' => $new_status ),
            array( 'id' => $id )
        );
        if ( false === $updated ) {
            return new WP_Error( 'media_not_saved', __( 'The change could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return rest_ensure_response( array( 'success' => true, 'is_protected' => $new_status ) );
    }

    public function delete_media( $request ) {
        $limited = community_tour_rate_limit_request( 'media_delete', 60, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        global $wpdb;
        $media = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_media WHERE id = %d", (int) $request['id'] ), ARRAY_A );
        if ( ! $media ) {
            return new WP_Error( 'not_found', __( 'This file has already been deleted.', 'community-tour' ), array( 'status' => 404 ) );
        }

        require_once __DIR__ . '/../services/class-photo-removal-service.php';
        $deleted = Community_Tour_Photo_Removal_Service::delete_from_library( $media );
        return is_wp_error( $deleted ) ? $deleted : rest_ensure_response( array( 'success' => true ) );
    }

    private function get_tour_access( $tour_id, $request ) {
        if ( ! class_exists( 'Community_Tour_Story_Access_Service' ) ) {
            require_once __DIR__ . '/../services/class-story-access-service.php';
        }
        return Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $request );
    }

    public function handle_chunked_upload( $request ) {
        $file_params = $request->get_file_params();
        $file = isset($file_params['file']) ? $file_params['file'] : null;
        $chunk_index = (int) $request->get_param('chunk_index');
        $total_chunks = (int) $request->get_param('total_chunks');
        $file_name = sanitize_file_name( (string) $request->get_param( 'file_name' ) );
        $upload_id = preg_replace( '/[^a-zA-Z0-9]/', '', (string) $request->get_param( 'upload_id' ) );
        $expected_bytes = (int) $request->get_param( 'file_size' );
        $metadata = $request->get_param('metadata');

        if ( ! is_array( $file ) || empty( $file_name ) || empty( $upload_id ) || strlen( $upload_id ) > 64 ) {
            return new WP_Error( 'invalid_upload', __( 'Invalid upload parameters.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $upload_error = (int) ( $file['error'] ?? UPLOAD_ERR_OK );
        if ( in_array( $upload_error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
            return new WP_Error( 'invalid_chunk_size', __( 'This server does not accept uploads of this size. Please tell the organiser of the tour.', 'community-tour' ), array( 'status' => 413 ) );
        }
        if ( UPLOAD_ERR_OK !== $upload_error ) {
            return new WP_Error( 'upload_interrupted', __( 'The upload was interrupted. Please try again.', 'community-tour' ), array( 'status' => 503 ) );
        }
        if ( $total_chunks < 1 || $total_chunks > self::MAX_UPLOAD_CHUNKS ) {
            return new WP_Error(
                'invalid_chunk_count',
                /* translators: %d: the largest number allowed */
                sprintf( __( 'Uploads must contain between 1 and %d chunks.', 'community-tour' ), self::MAX_UPLOAD_CHUNKS ),
                array( 'status' => 400 )
            );
        }
        if ( $chunk_index < 0 || $chunk_index >= $total_chunks ) {
            return new WP_Error( 'invalid_chunk_index', __( 'The upload chunk index is outside the declared range.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( $expected_bytes < 1 || $expected_bytes > self::MAX_UPLOAD_BYTES ) {
            return new WP_Error(
                'invalid_upload_size',
                __( 'The declared upload size must be between 1 byte and 64 MiB.', 'community-tour' ),
                array( 'status' => 413 )
            );
        }

        $chunk_size = isset( $file['size'] ) ? (int) $file['size'] : 0;
        if ( $chunk_size <= 0 && ! empty( $file['tmp_name'] ) && is_file( $file['tmp_name'] ) ) {
            $chunk_size = (int) filesize( $file['tmp_name'] );
        }
        if ( $chunk_size <= 0 || $chunk_size > self::MAX_UPLOAD_CHUNK_BYTES ) {
            return new WP_Error(
                'invalid_chunk_size',
                /* translators: %d: the largest size allowed */
                sprintf( __( 'Each upload chunk must be between 1 byte and %d bytes.', 'community-tour' ), self::MAX_UPLOAD_CHUNK_BYTES ),
                array( 'status' => 413 )
            );
        }

        $allowed = Community_Tour_Upload_Rate_Limits::check( 'upload_chunk' );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }

        // Security: Validate file type to prevent arbitrary code execution
        $extension = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
        if ( in_array( $extension, array( 'heic', 'heif' ), true ) ) {
            return new WP_Error( 'unsupported_heic', __( 'HEIC/HEIF photos must be converted to JPEG before upload. Please retry from the app or export the photo as JPEG.', 'community-tour' ), array( 'status' => 415 ) );
        }

        $wp_filetype = wp_check_filetype( $file_name, null );
        $allowed_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov', 'avi', 'webm' );
        if ( empty( $wp_filetype['ext'] ) || ! in_array( strtolower( $wp_filetype['ext'] ), $allowed_exts, true ) ) {
            return new WP_Error( 'invalid_file_type', __( 'This kind of file cannot be added. Please use a JPEG, PNG, GIF or WebP photo, or an MP4, MOV, AVI or WebM video.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $tour_id = (int) $request->get_param('tour_id');
        $result = $this->service->handle_chunked_upload( $file, $chunk_index, $total_chunks, $file_name, $upload_id, $tour_id, $metadata, $expected_bytes );
        
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( $result );
    }

    public function get_media( $request ) {
        $allowed = Community_Tour_Upload_Rate_Limits::check( 'library' );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }

        global $wpdb;
        $tour_id = (int) $request->get_param('tour_id');
        $page = max( 1, min( 200, (int) $request->get_param( 'page' ) ) );
        $per_page = max( 1, min( 50, (int) $request->get_param( 'per_page' ) ) );
        $offset = ( $page - 1 ) * $per_page;
        $current_user_id = get_current_user_id();
        $is_admin = current_user_can( 'manage_options' );
        $can_edit = $is_admin;

        if ( ! $is_admin && $tour_id > 0 ) {
            $can_edit = ! empty( $this->get_tour_access( $tour_id, $request )['can_edit'] );
        }
        
        $query = "SELECT
                    m.id, m.tour_id, m.file_name, m.file_url, m.mime_type,
                    m.user_id, m.source, m.attribution, m.metadata, m.file_size,
                    m.is_protected, m.created_at, t.name AS tour_name
                  FROM {$wpdb->prefix}ct_media m
                  LEFT JOIN {$wpdb->prefix}ct_tours t ON m.tour_id = t.id";

        $where = array();
        if ( ! $is_admin ) {
            if ( $tour_id > 0 && $can_edit ) {
                $where[] = $wpdb->prepare(
                    "(m.tour_id = %d OR (COALESCE(m.tour_id, 0) = 0 AND m.user_id = %d))",
                    $tour_id,
                    $current_user_id
                );
            } elseif ( $tour_id > 0 ) {
                // Story contributors can reuse only their own uploads. Tour
                // editors may browse all media scoped to the current tour.
                $where[] = $wpdb->prepare(
                    "m.user_id = %d AND COALESCE(m.tour_id, 0) IN (0, %d)",
                    $current_user_id,
                    $tour_id
                );
            } else {
                $where[] = $wpdb->prepare( "m.user_id = %d", $current_user_id );
            }
        } elseif ( $tour_id > 0 ) {
            $where[] = $wpdb->prepare( 'COALESCE(m.tour_id, 0) IN (0, %d)', $tour_id );
        }

        // A folder only ever narrows down what the person may see anyway.
        $folder = (string) $request->get_param( 'folder' );
        if ( 'current' === $folder ) {
            $where[] = $wpdb->prepare( 'm.tour_id = %d', $tour_id );
        } elseif ( 'unassigned' === $folder ) {
            $where[] = 'COALESCE(m.tour_id, 0) = 0';
        } elseif ( 'starred' === $folder ) {
            $where[] = 'm.is_protected = 1';
        }

        if ( ! empty( $where ) ) {
            $query .= ' WHERE ' . implode( ' AND ', $where );
        }
        $query .= $wpdb->prepare(
            ' ORDER BY m.created_at DESC, m.id DESC LIMIT %d OFFSET %d',
            $per_page + 1,
            $offset
        );
        
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed text and clauses that are each prepared
        $results = $wpdb->get_results( $query, ARRAY_A );
        $has_more = count( (array) $results ) > $per_page;
        $results = array_slice( (array) $results, 0, $per_page );
        
        $valid_results = array();
        foreach ( $results as $row ) {
            if ( ! Community_Tour_Media_Storage::is_stored_here( $row ) ) {
                $urls = array(
                    'media_id'  => (int) $row['id'],
                    'thumb_url' => $row['file_url'],
                    'large_url' => $row['file_url'],
                );
            } elseif ( ! is_wp_error( Community_Tour_Media_Storage::source_path_for_row( $row ) ) ) {
                $urls = $this->service->signed_media_fields( $row, $tour_id > 0 ? $tour_id : (int) $row['tour_id'] );
                $urls['file_url'] = $urls['url'];
                unset( $urls['url'] );
            } else {
                continue;
            }
            $response_metadata = $this->service->metadata_for_response( $row['metadata'] ?? array() );
            unset( $row['metadata'] );
            $row['can_delete'] = $is_admin || (int) $row['user_id'] === $current_user_id || ( $can_edit && (int) $row['tour_id'] === $tour_id );
            $valid_results[] = array_merge( $row, $urls, $response_metadata );
        }

        $response = rest_ensure_response( $valid_results );
        $response->header( 'X-Community-Tour-Has-More', $has_more ? '1' : '0' );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function get_media_derivative( $request ) {
        $allowed = $this->check_media_delivery_rate( $request );
        return is_wp_error( $allowed )
            ? $allowed
            : Community_Tour_Media_Derivative_Service::serve_derivative( (int) $request['id'], sanitize_key( $request['profile'] ), $request );
    }

    public function get_media_original( $request ) {
        $allowed = $this->check_media_delivery_rate( $request );
        return is_wp_error( $allowed )
            ? $allowed
            : Community_Tour_Media_Derivative_Service::serve_original( (int) $request['id'], $request );
    }

    /**
     * Signed addresses are only given to people who may see the photo, and a
     * page can hold hundreds of them, so they are not counted.
     */
    private function check_media_delivery_rate( $request ) {
        if ( strlen( (string) $request->get_param( 'token' ) ) > 128 ) {
            return new WP_Error( 'invalid_media_token', __( 'The media access token is invalid.', 'community-tour' ), array( 'status' => 400 ) );
        }
        return Community_Tour_Signed_Media_URL::verify_request( $request, 'media:' . (int) $request['id'], (int) $request->get_param( 'tour_id' ) )
            ? true
            : Community_Tour_Upload_Rate_Limits::check( 'delivery' );
    }

    public function search_openverse( $request ) {
        $allowed = Community_Tour_Upload_Rate_Limits::check( 'openverse' );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }

        $q = sanitize_text_field( $request->get_param('q') );
        if ( empty( $q ) || strlen( $q ) > 200 ) {
            return new WP_Error( 'invalid_query', __( 'Search queries must contain between 1 and 200 bytes.', 'community-tour' ), array( 'status' => 400 ) );
        }
        
        $url = 'https://api.openverse.org/v1/images/?q=' . urlencode( $q ) . '&format=json&page_size=20';
        
        $headers = array(
            'User-Agent' => self::user_agent(),
            'Accept'     => 'application/json',
        );

        $token = $this->get_openverse_token();
        if ( $token ) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $response = wp_remote_get( $url, array(
            'timeout'             => 15,
            'redirection'         => 2,
            'limit_response_size' => 1024 * 1024,
            'headers'             => $headers,
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error(
                'openverse_network_error',
                /* translators: %s: what went wrong */
                sprintf( __( 'Network error connecting to Openverse: %s', 'community-tour' ), $response->get_error_message() ),
                array( 'status' => 502 )
            );
        }
        
        $code = wp_remote_retrieve_response_code( $response );

        // If 401 Unauthorized, token may be expired. Refresh and retry once.
        if ( $code === 401 && $token ) {
            delete_transient( 'ct_openverse_access_token' );
            $token = $this->get_openverse_token();
            if ( $token ) {
                $headers['Authorization'] = 'Bearer ' . $token;
                $response = wp_remote_get( $url, array(
                    'timeout'             => 15,
                    'redirection'         => 2,
                    'limit_response_size' => 1024 * 1024,
                    'headers'             => $headers,
                ) );
                if ( is_wp_error( $response ) ) {
                    return new WP_Error( 'openverse_network_error', __( 'Network error connecting to Openverse.', 'community-tour' ), array( 'status' => 502 ) );
                }
                $code = wp_remote_retrieve_response_code( $response );
            }
        }

        $body = wp_remote_retrieve_body( $response );
        
        if ( $code !== 200 ) {
            return self::openverse_error( $code );
        }
        
        if ( empty($body) ) {
            return new WP_Error( 'openverse_empty_response', __( 'Openverse API returned an empty response.', 'community-tour' ), array( 'status' => 502 ) );
        }
        
        $data = json_decode( $body, true, 16 );
        if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $data ) ) {
            return new WP_Error( 'openverse_json_error', __( 'Invalid JSON from Openverse.', 'community-tour' ), array( 'status' => 502 ) );
        }

        $results = array();
        foreach ( array_slice( (array) ( $data['results'] ?? array() ), 0, 20 ) as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $image_url = substr( esc_url_raw( (string) ( $item['url'] ?? '' ) ), 0, 2048 );
            if ( '' === $image_url ) {
                continue;
            }
            $results[] = array(
                'id'                  => substr( sanitize_text_field( (string) ( $item['id'] ?? '' ) ), 0, 100 ),
                'url'                 => $image_url,
                'thumbnail'           => substr( esc_url_raw( (string) ( $item['thumbnail'] ?? '' ) ), 0, 2048 ),
                'foreign_landing_url' => substr( esc_url_raw( (string) ( $item['foreign_landing_url'] ?? '' ) ), 0, 2048 ),
                'title'               => substr( sanitize_text_field( (string) ( $item['title'] ?? '' ) ), 0, 500 ),
                'creator'             => substr( sanitize_text_field( (string) ( $item['creator'] ?? '' ) ), 0, 500 ),
                'license'             => substr( sanitize_text_field( (string) ( $item['license'] ?? '' ) ), 0, 100 ),
                'attribution'         => substr( sanitize_text_field( (string) ( $item['attribution'] ?? '' ) ), 0, 2000 ),
                'html_attribution'    => substr( wp_kses_post( (string) ( $item['html_attribution'] ?? '' ) ), 0, 8 * 1024 ),
            );
        }

        return rest_ensure_response(
            array(
                'results'      => $results,
                'result_count' => count( $results ),
            )
        );
    }

    public function sideload_media( $request ) {
        $content_length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        $request_body = method_exists( $request, 'get_body' ) ? $request->get_body() : '';
        if ( $content_length > 64 * 1024 || ( is_string( $request_body ) && strlen( $request_body ) > 64 * 1024 ) ) {
            return new WP_Error( 'sideload_request_too_large', __( 'Media import metadata may not exceed 64 KiB.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $allowed = Community_Tour_Upload_Rate_Limits::check( 'sideload' );
        if ( is_wp_error( $allowed ) ) {
            return $allowed;
        }

        require_once( ABSPATH . 'wp-admin/includes/file.php' );
        $url_param = $request->get_param( 'url' );
        $url = is_string( $url_param ) ? esc_url_raw( $url_param ) : '';
        $attribution = substr( wp_kses_post( $request->get_param( 'attribution' ) ), 0, 8 * 1024 );
        $source = substr( sanitize_key( $request->get_param( 'source' ) ?: 'external' ), 0, 50 );
        $tour_id = (int) $request->get_param( 'tour_id' );
        $attachment_id = absint( $request->get_param( 'attachment_id' ) );
        $attachment_path = '';

        if ( 'wp_gallery' === $source ) {
            if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
                return new WP_Error( 'invalid_attachment', __( 'A valid WordPress media attachment is required.', 'community-tour' ), array( 'status' => 400 ) );
            }
            if ( ! current_user_can( 'read_post', $attachment_id ) ) {
                return new WP_Error( 'forbidden', __( 'You are not allowed to read this WordPress media attachment.', 'community-tour' ), array( 'status' => 403 ) );
            }

            $attachment_url = wp_get_attachment_url( $attachment_id );
            $url = is_string( $attachment_url ) ? esc_url_raw( $attachment_url ) : '';

            $attached_file = get_attached_file( $attachment_id );
            if ( is_string( $attached_file ) && '' !== $attached_file ) {
                $resolved_path = realpath( $attached_file );
                if ( is_string( $resolved_path ) && is_file( $resolved_path ) ) {
                    $attachment_path = $resolved_path;
                }
            }
        }

        if ( empty( $url ) && empty( $attachment_path ) ) {
            return new WP_Error( 'missing_url', __( 'No URL provided.', 'community-tour' ), array( 'status' => 400 ) );
        }

        if ( 'openverse' === $source && '' === trim( wp_strip_all_tags( $attribution ) ) ) {
            return new WP_Error( 'missing_attribution', __( 'This picture can only be used with a credit, and none was given.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $credit = array(
            'creator'    => $request->get_param( 'creator' ),
            'license'    => $request->get_param( 'license' ),
            'source_url' => $request->get_param( 'source_url' ),
        );

        $tmp = '';
        
        // Handle a capability-checked WP attachment directly to avoid HTTP loopbacks.
        if ( 'wp_gallery' === $source && '' !== $attachment_path ) {
            $attachment_bytes = (int) filesize( $attachment_path );
            if ( $attachment_bytes <= 0 || $attachment_bytes > self::MAX_SIDELOAD_BYTES ) {
                return new WP_Error( 'attachment_too_large', __( 'The selected WordPress media file must be between 1 byte and 32 MiB.', 'community-tour' ), array( 'status' => 413 ) );
            }
            $tmp = wp_tempnam( basename( $attachment_path ) );
            if ( $tmp ) {
                if ( ! copy( $attachment_path, $tmp ) ) {
                    @unlink( $tmp );
                    $tmp = '';
                } else {
                    clearstatcache( true, $tmp );
                    $copied_bytes = (int) filesize( $tmp );
                    if ( $copied_bytes !== $attachment_bytes ) {
                        @unlink( $tmp );
                        return new WP_Error( 'attachment_copy_failed', __( 'The WordPress media file could not be copied safely.', 'community-tour' ), array( 'status' => 500 ) );
                    }
                }
            }
        }

        // Fallback or external URL download
        if ( empty($tmp) || ! file_exists( $tmp ) ) {
            if ( 'wp_gallery' === $source && empty( $url ) ) {
                return new WP_Error( 'missing_attachment_file', __( 'The selected WordPress media file could not be found.', 'community-tour' ), array( 'status' => 404 ) );
            }
            if ( ! function_exists( 'community_tour_fetch_safe_public_resource' ) ) {
                return new WP_Error( 'download_unavailable', __( 'Safe media download is unavailable.', 'community-tour' ), array( 'status' => 503 ) );
            }
            $resource = community_tour_fetch_safe_public_resource( $url, array(
                'timeout_ms'     => 15000,
                'maximum_bytes'  => self::MAX_SIDELOAD_BYTES,
                'content_types'  => array( 'image/*', 'video/*' ),
            ) );
            if ( is_wp_error( $resource ) ) {
                return new WP_Error( 'download_failed', __( 'The media could not be downloaded safely.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $body = (string) ( $resource['body'] ?? '' );
            $url = (string) ( $resource['url'] ?? $url );
            
            $filename = basename( parse_url( $url, PHP_URL_PATH ) );
            if ( empty($filename) ) $filename = 'media.jpg';
            
            $tmp = wp_tempnam( $filename );
            if ( ! $tmp ) {
                return new WP_Error( 'fs_error', __( 'Could not create temporary file.', 'community-tour' ), array( 'status' => 500 ) );
            }
            if ( strlen( $body ) === 0 || file_put_contents( $tmp, $body, LOCK_EX ) !== strlen( $body ) ) {
                @unlink( $tmp );
                return new WP_Error( 'fs_error', __( 'Could not write the temporary media file.', 'community-tour' ), array( 'status' => 500 ) );
            }
        }

        clearstatcache( true, $tmp );
        $temporary_bytes = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
        if ( $temporary_bytes <= 0 || $temporary_bytes > self::MAX_SIDELOAD_BYTES ) {
            @unlink( $tmp );
            return new WP_Error( 'sideload_too_large', __( 'Imported media must be between 1 byte and 32 MiB.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $path = '' !== $url ? (string) parse_url( $url, PHP_URL_PATH ) : $attachment_path;
        $detected_mime = function_exists( 'mime_content_type' ) ? mime_content_type($tmp) : '';
        $mime = is_string( $detected_mime ) ? strtolower( trim( $detected_mime ) ) : '';
        $ext_map = array(
            'image/jpeg'      => 'jpg',
            'image/jpg'       => 'jpg',
            'image/pjpeg'     => 'jpg',
            'image/png'       => 'png',
            'image/gif'       => 'gif',
            'image/webp'      => 'webp',
            'video/mp4'       => 'mp4',
            'video/x-m4v'     => 'm4v',
            'video/webm'      => 'webm',
            'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',
            'video/ogg'       => 'ogv',
        );
        if ( 'image/svg+xml' === $mime ) {
            @unlink( $tmp );
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( ! isset( $ext_map[ $mime ] ) ) {
            @unlink( $tmp );
            return new WP_Error( 'invalid_file_type', __( 'The downloaded file is not a supported image or video.', 'community-tour' ), array( 'status' => 415 ) );
        }
        $ext = $ext_map[ $mime ];

        $original_name = sanitize_file_name( pathinfo($path, PATHINFO_FILENAME) );
        if ( empty($original_name) ) {
            $original_name = 'media';
        }

        if ( $source === 'wp_gallery' ) {
            $source_identity = '' !== $url ? $url : 'attachment:' . $attachment_id . ':' . $attachment_path;
            $file_name = 'wp_' . $original_name . '_' . substr( md5( time() . $source_identity ), 0, 8 ) . '.' . $ext;
        } else {
            $prefix = $source === 'openverse' ? 'openverse_' : 'ext_';
            $file_name = $prefix . substr(md5($url), 0, 12) . '.' . $ext;
        }

        $result = $this->service->finalize_media_file(
            $tmp,
            $file_name,
            $tour_id,
            $source,
            $attribution,
            array_filter( $credit, 'is_string' ) ? array( 'credit' => array_filter( $credit, 'is_string' ) ) : array()
        );
        if ( is_wp_error( $result ) ) {
            @unlink( $tmp );
            return $result;
        }

        return rest_ensure_response( $result );
    }

    public function bulk_sideload_media( $request ) {
        $urls = $request->get_param('urls');
        $tour_id = (int) $request->get_param('tour_id');
        
        if ( ! is_array( $urls ) || empty( $urls ) ) {
            return new WP_Error( 'invalid_urls', __( 'URLs must be a non-empty array.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( count( $urls ) > self::MAX_BULK_SIDELOAD_ITEMS ) {
            return new WP_Error(
                'too_many_urls',
                /* translators: %d: the largest number allowed */
                sprintf( __( 'A maximum of %d URLs can be imported at once.', 'community-tour' ), self::MAX_BULK_SIDELOAD_ITEMS ),
                array( 'status' => 400 )
            );
        }

        $validated_urls = array();
        foreach ( $urls as $url ) {
            if ( ! is_string( $url ) ) {
                return new WP_Error( 'invalid_url_item', __( 'Each URL must be a string.', 'community-tour' ), array( 'status' => 400 ) );
            }

            $url = trim( $url );
            $parts = strlen( $url ) <= 2048 ? wp_parse_url( $url ) : false;
            $scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
            if (
                '' === $url
                || ! is_array( $parts )
                || empty( $parts['host'] )
                || ! in_array( $scheme, array( 'http', 'https' ), true )
            ) {
                return new WP_Error( 'invalid_url_item', __( 'Each item must be a valid HTTP or HTTPS URL.', 'community-tour' ), array( 'status' => 400 ) );
            }

            $validated_urls[] = $url;
        }

        $results = array();
        foreach ( $validated_urls as $url ) {
            $req = new WP_REST_Request('POST');
            $req->set_param('url', $url);
            $req->set_param('tour_id', $tour_id);
            $req->set_param('source', 'bulk_agent');
            
            $res = $this->sideload_media($req);
            if ( is_wp_error( $res ) ) {
                $results[] = array(
                    'original' => $url,
                    'success'  => false,
                    'code'     => $res->get_error_code(),
                    'message'  => $res->get_error_message(),
                );
                continue;
            }
            $data = $res->get_data();
            $results[] = array(
                'original'  => $url,
                'success'   => true,
                'media_id'  => (int) ( $data['media_id'] ?? 0 ),
                'url'       => $data['url'],
                'thumb_url' => isset($data['thumb_url']) ? $data['thumb_url'] : $data['url'],
                'large_url' => isset($data['large_url']) ? $data['large_url'] : $data['url'],
                'type'      => 0 === strpos( (string) ( $data['mime_type'] ?? '' ), 'video/' ) ? 'video' : 'image',
                'caption'   => ''
            );
        }
        return rest_ensure_response($results);
    }
}
