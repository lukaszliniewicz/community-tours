<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Docs_Controller {
    private const MAX_MEDIA_METADATA_BODY_BYTES = 256 * 1024;
    private const MAX_ANNOTATION_BYTES = 256 * 1024;
    private const MEDIA_PROFILES = array( 'original', 'thumb', 'card', 'large', 'hero' );

    private $service;

    public function __construct() {
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-docs-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-service.php';
        $this->service = new Community_Tour_Docs_Service();
    }

    public function register_routes() {
        register_rest_route( 'community-tour/v1', '/docs/public', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_public_docs' ),
                'permission_callback' => array( $this, 'can_view_public_docs' ),
            ),
        ) );

        register_rest_route( 'community-tour/v1', '/docs', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_admin_docs' ),
                'permission_callback' => array( $this, 'can_manage_docs_scope' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'save_admin_docs' ),
                'permission_callback' => array( $this, 'can_manage_docs_scope' ),
            ),
        ) );

        register_rest_route( 'community-tour/v1', '/docs/import', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'save_admin_docs' ),
                'permission_callback' => array( $this, 'can_manage_docs_scope' ),
            ),
        ) );

        register_rest_route( 'community-tour/v1', '/docs/export', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'export_docs' ),
                'permission_callback' => array( $this, 'can_manage_docs_scope' ),
            ),
        ) );

        register_rest_route( 'community-tour/v1', '/docs/media', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'list_media' ),
                'permission_callback' => array( $this, 'can_manage_docs_scope' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'upload_media' ),
                'permission_callback' => array( $this, 'can_manage_docs_scope' ),
            ),
        ) );

        register_rest_route( 'community-tour/v1', '/docs/media/(?P<id>\d+)', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'serve_media' ),
                'permission_callback' => array( $this, 'can_view_media_item' ),
                'args'                => array(
                    'profile' => array( 'required' => false, 'default' => 'original', 'type' => 'string', 'enum' => self::MEDIA_PROFILES ),
                ),
            ),
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_media' ),
                'permission_callback' => array( $this, 'can_manage_media_item' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_media' ),
                'permission_callback' => array( $this, 'can_manage_media_item' ),
            ),
        ) );

        // Stable explicit file route used by protected tour-document media URLs.
        register_rest_route( 'community-tour/v1', '/docs/media/(?P<id>\d+)/file', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'serve_media' ),
                'permission_callback' => array( $this, 'can_view_media_item' ),
                'args'                => array(
                    'profile' => array( 'required' => false, 'default' => 'original', 'type' => 'string', 'enum' => self::MEDIA_PROFILES ),
                ),
            ),
        ) );
    }

    public function can_view_public_docs( $request ) {
        $tour_id = (int) $request->get_param( 'tour_id' );
        if ( $tour_id <= 0 ) {
            return true;
        }

        $tour_service = new Community_Tour_Tour_Service();
        $tour = $tour_service->get_tour( $tour_id );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        if ( ! class_exists( 'Community_Tour_Tour_Controller' ) ) {
            require_once plugin_dir_path( __FILE__ ) . 'class-tour-controller.php';
        }

        $tour_controller = new Community_Tour_Tour_Controller();
        $access = $tour_controller->get_tour_access_state( $tour, $request );
        if ( empty( $access['can_view'] ) ) {
            return new WP_Error( 'forbidden', __( 'You cannot view documentation for this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        return true;
    }

    public function can_manage_docs_scope( $request ) {
        $scope   = sanitize_key( $request->get_param( 'scope' ) ?: 'global' );
        $tour_id = (int) $request->get_param( 'tour_id' );

        if ( 'tour' !== $scope ) {
            return current_user_can( 'manage_options' );
        }

        if ( $tour_id <= 0 ) {
            return false;
        }

        return $this->user_can_edit_tour( $tour_id );
    }

    public function can_manage_media_item( $request ) {
        $item = $this->service->get_raw_media_item( (int) $request['id'] );
        if ( ! $item ) {
            return current_user_can( 'manage_options' );
        }

        if ( 'tour' !== $item['scope'] ) {
            return current_user_can( 'manage_options' );
        }

        return $this->user_can_edit_tour( (int) $item['tour_id'] );
    }

    public function can_view_media_item( $request ) {
        $item = $this->service->get_raw_media_item( (int) $request['id'] );
        if ( ! $item ) {
            return new WP_Error( 'not_found', __( 'Documentation media was not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        if ( 'tour' !== ( $item['scope'] ?? '' ) ) {
            return true;
        }
        $tour_id = (int) $item['tour_id'];
        if (
            Community_Tour_Signed_Media_URL::verify_request(
                $request,
                'docs-media:' . (int) $item['id'],
                $tour_id
            )
        ) {
            return true;
        }
        $request->set_param( 'tour_id', $tour_id );
        return $this->can_view_public_docs( $request );
    }

    private function user_can_edit_tour( $tour_id ) {
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        if ( ! is_user_logged_in() ) {
            return false;
        }

        $tour_service = new Community_Tour_Tour_Service();
        $tour         = $tour_service->get_tour( (int) $tour_id );
        if ( ! $tour ) {
            return false;
        }

        $user_id = get_current_user_id();
        if ( ! empty( $tour['allowed_editors'] ) ) {
            $editors = array_map( 'intval', array_filter( explode( ',', $tour['allowed_editors'] ) ) );
            if ( in_array( $user_id, $editors, true ) ) {
                return true;
            }
        }

        if ( ! empty( $tour['bp_integration'] ) && ! empty( $tour['bp_group_id'] ) && function_exists( 'groups_is_user_admin' ) ) {
            return groups_is_user_admin( $user_id, (int) $tour['bp_group_id'] );
        }

        return false;
    }

    public function get_public_docs( $request ) {
        $limited = community_tour_rate_limit_request( 'docs_public_read', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'docs_public_read_site', 'site:' . home_url( '/' ), 600, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $tour_id = (int) $request->get_param( 'tour_id' );
        $response = rest_ensure_response( $this->service->get_public_document( $tour_id, $request ) );
        $response->header( 'Cache-Control', $tour_id > 0 ? 'private, no-store, max-age=0' : 'public, max-age=300' );
        return $response;
    }

    public function get_admin_docs( $request ) {
        $scope   = sanitize_key( $request->get_param( 'scope' ) ?: 'global' );
        $tour_id = (int) $request->get_param( 'tour_id' );

        return rest_ensure_response( $this->service->get_admin_document( $scope, $tour_id, $request ) );
    }

    public function save_admin_docs( $request ) {
        $limited = community_tour_rate_limit_request( 'docs_save', 600, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'docs_save_site', 'site:' . home_url( '/' ), 3000, HOUR_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $scope    = sanitize_key( $request->get_param( 'scope' ) ?: 'global' );
        $tour_id  = (int) $request->get_param( 'tour_id' );
        $markdown = $request->get_param( 'markdown' );
        if ( ! is_string( $markdown ) ) {
            return new WP_Error( 'missing_markdown', __( 'No help text was sent, so nothing was changed.', 'community-tour' ), array( 'status' => 400 ) );
        }
        // Editors loaded before revisions existed send none and are not checked.
        $revision = $request->get_param( 'base_revision' );

        $result = $this->service->save_source( $scope, $tour_id, $markdown, is_string( $revision ) ? $revision : null, $request );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( $result );
    }

    public function export_docs( $request ) {
        $scope   = sanitize_key( $request->get_param( 'scope' ) ?: 'global' );
        $tour_id = (int) $request->get_param( 'tour_id' );

        return rest_ensure_response( $this->service->export_markdown( $scope, $tour_id ) );
    }

    public function list_media( $request ) {
        $scope   = sanitize_key( $request->get_param( 'scope' ) ?: 'global' );
        $tour_id = (int) $request->get_param( 'tour_id' );

        return rest_ensure_response( $this->service->get_media( $scope, $tour_id, true, $request ) );
    }

    public function upload_media( $request ) {
        $limited = community_tour_rate_limit_request( 'docs_media_upload', 300, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'docs_media_upload_site', 'site:' . home_url( '/' ), 1500, HOUR_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $scope          = sanitize_key( $request->get_param( 'scope' ) ?: 'global' );
        $tour_id        = (int) $request->get_param( 'tour_id' );
        $placeholder_id = sanitize_title( $request->get_param( 'placeholder_id' ) );
        $attachment_id  = absint( $request->get_param( 'attachment_id' ) );
        $files          = $request->get_file_params();
        $file           = isset( $files['file'] ) ? $files['file'] : null;

        $metadata = array(
            'alt_text'   => (string) $request->get_param( 'alt_text' ),
            'caption'    => (string) $request->get_param( 'caption' ),
            'poster_url' => (string) $request->get_param( 'poster_url' ),
        );

        if ( $attachment_id > 0 ) {
            $result = $this->service->copy_attachment_media( $scope, $tour_id, $placeholder_id, $attachment_id, $metadata, $request );
        } else {
            $result = $this->service->upload_media( $scope, $tour_id, $placeholder_id, $file, $metadata, $request );
        }

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( $result );
    }

    public function serve_media( $request ) {
        $limited = community_tour_rate_limit_request( 'docs_media_read', 600, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'docs_media_read_site', 'site:' . home_url( '/' ), 6000, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $profile = method_exists( $request, 'get_param' ) ? $request->get_param( 'profile' ) : ( $request['profile'] ?? 'original' );
        return $this->service->serve_media_file( (int) $request['id'], $profile ?: 'original' );
    }

    public function update_media( $request ) {
        $content_length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        $body = method_exists( $request, 'get_body' ) ? $request->get_body() : '';
        if (
            $content_length > self::MAX_MEDIA_METADATA_BODY_BYTES
            || ( is_string( $body ) && strlen( $body ) > self::MAX_MEDIA_METADATA_BODY_BYTES )
        ) {
            return new WP_Error( 'docs_media_metadata_too_large', __( 'Media metadata may not exceed 256 KiB.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $limited = community_tour_rate_limit_request( 'docs_media_update', 600, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'docs_media_update_site', 'site:' . home_url( '/' ), 3000, HOUR_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $metadata = array(
            'alt_text'   => (string) $request->get_param( 'alt_text' ),
            'caption'    => (string) $request->get_param( 'caption' ),
            'poster_url' => (string) $request->get_param( 'poster_url' ),
        );
        if ( $request->has_param( 'annotations' ) ) {
            $annotations = $request->get_param( 'annotations' );
            $annotations_json = is_string( $annotations ) ? $annotations : wp_json_encode( $annotations );
            if ( ! is_string( $annotations_json ) || strlen( $annotations_json ) > self::MAX_ANNOTATION_BYTES ) {
                return new WP_Error( 'docs_annotations_too_large', __( 'Media annotations may not exceed 256 KiB.', 'community-tour' ), array( 'status' => 413 ) );
            }
            $metadata['annotations'] = $annotations;
        }

        $result = $this->service->update_media( (int) $request['id'], $metadata, $request );
        if ( ! $result ) {
            return new WP_Error( 'not_found', __( 'Media slot not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        return rest_ensure_response( $result );
    }

    public function delete_media( $request ) {
        $result = $this->service->delete_media( (int) $request['id'], $request );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( $result );
    }
}
