<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Story_Controller {
    private const MAX_STORY_MEDIA_ITEMS = 20;
    private const MAX_BATCH_STORIES = 50;
    private const MAX_BATCH_MEDIA_ITEMS = 200;
    private const MAX_STORY_BODY_BYTES = 2 * 1024 * 1024;
    private const MAX_BATCH_BODY_BYTES = 4 * 1024 * 1024;

    private $service;
    private $upload_service;
    private $write_policy;
    private $media_service;
    private $draft_service;

    private function is_tour_editor( $tour_id, $user_id ) {
        return $this->write_policy->is_tour_editor( $tour_id, $user_id );
    }

    private function resolve_story_author_for_write( $tour_id, $request, $access ) {
        return $this->write_policy->resolve_story_author_for_write( $tour_id, $request, $access );
    }

    private function get_access_matrix( $tour_id, $request = null ) {
        return $this->write_policy->get_access_matrix( $tour_id, $request );
    }

    private function can_user_view_tour( $tour_id, $request ) {
        return $this->write_policy->can_user_view_tour( $tour_id, $request );
    }

    private function get_story_row( $story_id ) {
        return $this->write_policy->get_story_row( $story_id );
    }

    private function get_stop_tour_id( $stop_id ) {
        return $this->write_policy->get_stop_tour_id( $stop_id );
    }

    private function validate_stop_for_tour( $stop_id, $tour_id, $allow_zero = false ) {
        return $this->write_policy->validate_stop_for_tour( $stop_id, $tour_id, $allow_zero );
    }

    private function check_story_write_rate( $bucket = 'story_write', $limit = 20, $window = 600 ) {
        return $this->write_policy->check_write_rate( $bucket, $limit, $window );
    }

    private function validate_story_content( $content ) {
        return $this->write_policy->validate_story_content( $content );
    }

    private function resolve_story_visibility_for_write( $request, $access, $parent_id = 0, $tour_id = 0 ) {
        return $this->write_policy->resolve_visibility_for_write( $request, $access, $parent_id, $tour_id );
    }

    private function can_current_user_view_story( $story, $request ) {
        return $this->write_policy->can_current_user_view_story( $story, $request );
    }

    public function __construct() {
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-access-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-stop-authorization-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-write-policy.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-media-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-story-draft-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-upload-service.php';
        $this->service = new Community_Tour_Story_Service();
        $this->upload_service = new Community_Tour_Upload_Service();
        $this->write_policy = new Community_Tour_Story_Write_Policy();
        $this->media_service = new Community_Tour_Story_Media_Service( $this->upload_service, $this->write_policy );
        $this->draft_service = new Community_Tour_Story_Draft_Service( $this->write_policy, $this->upload_service );
    }

    public function register_routes() {
        // Endpoints for Tour-level Stories (Map clicks & Timeline)
        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/stories', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tour_stories' ),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'page'     => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1 ),
                    'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50 ),
                    'reported' => array( 'type' => 'boolean', 'default' => false ),
                ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_tour_story' ),
                'permission_callback' => array( $this, 'check_create_story_permission' ),
            )
        ));

        // Endpoints for Stories
        register_rest_route( 'community-tour/v1', '/stops/(?P<id>\d+)/stories', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_stop_stories' ),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'page'     => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1 ),
                    'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50 ),
                ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_stop_story' ),
                'permission_callback' => array( $this, 'check_create_story_permission' ),
            )
        ));

        // NEW: Batch Stories Endpoint
        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/batch-stories', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_batch_stories' ),
                'permission_callback' => array( $this, 'check_batch_story_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/story-drafts', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'list_batch_drafts' ),
                'permission_callback' => array( $this, 'check_list_drafts_permission' ),
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_batch_draft' ),
                'permission_callback' => array( $this, 'check_create_draft_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/story-drafts/(?P<draft_id>\d+)', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_batch_draft' ),
                'permission_callback' => array( $this, 'check_draft_permission' ),
            ),
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_batch_draft' ),
                'permission_callback' => array( $this, 'check_draft_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_batch_draft' ),
                'permission_callback' => array( $this, 'check_draft_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/stories/(?P<id>\d+)', array(
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_story' ),
                'permission_callback' => array( $this, 'check_story_write_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_story' ),
                'permission_callback' => array( $this, 'check_story_write_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/stories/(?P<id>\d+)/report', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'report_story' ),
                'permission_callback' => array( $this, 'check_story_view_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'dismiss_story_reports' ),
                'permission_callback' => array( $this, 'check_story_editor_permission' ),
            )
        ));

        // NEW ENDPOINT: Move specific media to another location
        register_rest_route( 'community-tour/v1', '/stories/(?P<id>\d+)/move-media', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'move_story_media' ),
                'permission_callback' => array( $this, 'check_story_write_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/stories/(?P<id>\d+)/media/(?P<media_index>\d+)/rotate', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'rotate_story_media' ),
                'permission_callback' => array( $this, 'check_story_media_rotation_permission' ),
            )
        ));
    }

    public function check_create_story_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $route = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
        $resource_id = (int) $request['id'];
        $tour_id = str_contains( $route, '/stops/' )
            ? $this->get_stop_tour_id( $resource_id )
            : $resource_id;
        if ( $tour_id <= 0 ) {
            return false;
        }

        $access = $this->get_access_matrix( $tour_id, $request );
        $author = $this->resolve_story_author_for_write( $tour_id, $request, $access );
        if ( is_wp_error( $author ) ) {
            return $author;
        }

        $parent_id = (int) $request->get_param( 'parent_id' );
        if ( $parent_id > 0 ) {
            $parent = $this->get_story_row( $parent_id );
            return $parent
                && (int) $parent['tour_id'] === $tour_id
                && (int) ( $parent['parent_id'] ?? 0 ) === 0
                && ! empty( $access['can_comment'] )
                && Community_Tour_Story_Access_Service::can_view_story( $parent, $access );
        }

        return ! empty( $access['can_post_story'] );
    }

    public function check_batch_story_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $tour_id = (int) $request['id'];
        $access = $this->get_access_matrix( $tour_id, $request );
        $author = $this->resolve_story_author_for_write( $tour_id, $request, $access );
        if ( is_wp_error( $author ) ) {
            return $author;
        }

        return ! empty( $access['can_post_story'] );
    }

    public function check_list_drafts_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $access = $this->get_access_matrix( (int) $request['id'], $request );
        return ! empty( $access['can_view'] );
    }

    public function check_create_draft_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $access = $this->get_access_matrix( (int) $request['id'], $request );
        return ! empty( $access['can_post_story'] );
    }

    public function check_draft_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $draft = $this->get_batch_draft_row( (int) $request['draft_id'] );
        $user_id = get_current_user_id();
        if ( ! $draft || ! $this->can_manage_batch_draft( $draft, $user_id ) ) {
            return false;
        }

        $method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : '';
        if ( 'DELETE' === $method ) {
            return true;
        }

        $access = $this->get_access_matrix( (int) $draft['tour_id'], $request );
        return 'GET' === $method
            ? ! empty( $access['can_view'] )
            : ! empty( $access['can_post_story'] );
    }

    public function check_story_write_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $story = $this->get_story_row( (int) $request['id'] );
        if ( ! $story || ! $this->can_current_user_view_story( $story, $request ) ) {
            return false;
        }

        $user_id = get_current_user_id();
        return (int) $story['user_id'] === (int) $user_id
            || $this->is_tour_editor( (int) $story['tour_id'], (int) $user_id );
    }

    /** Also people without an account may report a story they can read. */
    public function check_story_view_permission( $request ) {
        $story = $this->get_story_row( (int) $request['id'] );
        return $story && $this->can_current_user_view_story( $story, $request );
    }

    public function check_story_editor_permission( $request ) {
        $story = $this->get_story_row( (int) $request['id'] );
        return $story && $this->is_tour_editor( (int) $story['tour_id'], get_current_user_id() );
    }

    public function check_story_media_rotation_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return false;
        }

        $story = $this->get_story_row( (int) $request['id'] );
        if ( ! $story || ! $this->can_current_user_view_story( $story, $request ) ) {
            return false;
        }

        return (int) $story['user_id'] === (int) get_current_user_id()
            || current_user_can( 'manage_options' );
    }

    public function rotate_story_media( $request ) {
        return $this->media_service->rotate_story_media( $request );
    }

    public function move_story_media( $request ) {
        return $this->media_service->move_story_media( $request );
    }

    /**
     * A large tour takes several requests to load, and visitors on one network share an address.
     */
    private function limit_story_reads( $bucket ) {
        $limited = community_tour_rate_limit_request( $bucket, 120, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        return community_tour_rate_limit_identity( $bucket . '_site', 'site:' . home_url( '/' ), 3000, MINUTE_IN_SECONDS );
    }

    public function get_tour_stories( $request ) {
        $tour_id = (int) $request->get_param( 'id' );

        $limited = $this->limit_story_reads( 'story_read' );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $access = $this->get_access_matrix( $tour_id, $request );
        if ( empty( $access['can_view'] ) ) {
            $err_msg = is_user_logged_in() ? __( 'This tour is private and you do not have the required permissions to view its stories.', 'community-tour' ) : __( 'This tour is private. Please log in to view stories.', 'community-tour' );
            return new WP_Error( 'forbidden', $err_msg, array( 'status' => 403 ) );
        }

        $thread_story_id = absint( $request->get_param( 'story' ) );
        if ( $thread_story_id > 0 ) {
            $story = $this->get_story_row( $thread_story_id );
            if (
                ! $story
                || (int) $story['tour_id'] !== $tour_id
                || ! Community_Tour_Story_Access_Service::can_view_story( $story, $access )
            ) {
                return new WP_Error( 'not_found', __( 'This story is no longer available, or you do not have access to it.', 'community-tour' ), array( 'status' => 404 ) );
            }
            $result = $this->service->get_story_thread( $story, $request, $access );
        } else {
            $only_reported = ! empty( $access['can_edit'] ) && $request->get_param( 'reported' );
            $result = $this->service->get_tour_stories( $tour_id, $request, $access, $only_reported );
        }
        $response = rest_ensure_response( $result['stories'] );
        $response->header( 'X-Community-Tour-Has-More', ! empty( $result['has_more'] ) ? '1' : '0' );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    private function sanitize_media( $media_raw, $tour_id = 0 ) {
        return $this->media_service->sanitize_media( $media_raw, $tour_id );
    }

    private function check_story_request_size( $request, $max_bytes = self::MAX_STORY_BODY_BYTES ) {
        $content_length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        $body = method_exists( $request, 'get_body' ) ? $request->get_body() : '';
        if ( $content_length > $max_bytes || ( is_string( $body ) && strlen( $body ) > $max_bytes ) ) {
            return new WP_Error( 'story_request_too_large', __( 'The story request body is too large.', 'community-tour' ), array( 'status' => 413 ) );
        }
        return true;
    }

    private function clamp_rating( $rating ) {
        return min( 5, max( 0, (int) $rating ) );
    }

    private function sanitize_optional_coordinate( $value, $max_abs ) {
        if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
            return null;
        }
        $coord = (float) $value;
        return abs( $coord ) <= $max_abs ? $coord : null;
    }

    public function create_tour_story( $request ) {
        $bounded = $this->check_story_request_size( $request );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = $this->check_story_write_rate();
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $tour_id = (int) $request->get_param( 'id' );
        $content = wp_kses_post( $request->get_param( 'content' ) );
        $content_validation = $this->validate_story_content( $content );
        if ( is_wp_error( $content_validation ) ) {
            return $content_validation;
        }
        $media_raw = $request->get_param( 'media' );
        if ( is_array( $media_raw ) && count( $media_raw ) > self::MAX_STORY_MEDIA_ITEMS ) {
            return new WP_Error( 'too_many_story_media_items', __( 'A story may contain at most 20 media items.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $photo_url = esc_url_raw( $request->get_param( 'photo_url' ) );
        if ( $this->upload_service ) {
            $sent_photo_url = $photo_url;
            $photo_url = $this->upload_service->canonicalize_image_url_list( $photo_url, $tour_id );
            if ( '' === $photo_url && '' !== $sent_photo_url ) {
                return new WP_Error( 'media_not_available', __( 'This photo cannot be used, because it was deleted or belongs to somebody else. Please upload it again.', 'community-tour' ), array( 'status' => 400 ) );
            }
        }
        $sanitized_media = $this->sanitize_media( $media_raw, $tour_id );
        if ( is_wp_error( $sanitized_media ) ) {
            return $sanitized_media;
        }
        $sanitized_media_array = json_decode( $sanitized_media, true );
        $has_media = ! empty( $photo_url ) || ( is_array( $sanitized_media_array ) && ! empty( $sanitized_media_array ) );
        
        if ( ! $has_media && ! $this->write_policy->has_visible_content( $content ) ) {
            return new WP_Error( 'missing_content', __( 'Write something or add a photo first.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $data = array(
            'content'   => $content,
            'photo_url' => $photo_url,
            'media'     => $sanitized_media,
            'lat'       => $this->sanitize_optional_coordinate( $request->get_param( 'lat' ), 90 ),
            'lng'       => $this->sanitize_optional_coordinate( $request->get_param( 'lng' ), 180 ),
            'parent_id' => (int) $request->get_param( 'parent_id' ),
            'rating'    => $this->clamp_rating( $request->get_param( 'rating' ) )
        );
        
        $access = $this->get_access_matrix( $tour_id, $request );
        $author_user_id = $this->resolve_story_author_for_write( $tour_id, $request, $access );
        if ( is_wp_error( $author_user_id ) ) {
            return $author_user_id;
        }
        $parent_id = (int) $request->get_param( 'parent_id' );
        $visibility = $this->resolve_story_visibility_for_write( $request, $access, $parent_id, $tour_id );
        if ( is_wp_error( $visibility ) ) {
            return $visibility;
        }

        if ( $parent_id > 0 && empty( $access['can_comment'] ) ) {
            return new WP_Error( 'forbidden', __( 'You do not have permission to comment.', 'community-tour' ), array( 'status' => 403 ) );
        } elseif ( 0 === $parent_id && empty( $access['can_post_story'] ) ) {
            return new WP_Error( 'forbidden', __( 'You are not authorized to post stories to this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $data['visibility'] = $visibility;

        $story_id = $this->service->create_tour_story( $tour_id, $data, $author_user_id );
        if ( is_wp_error( $story_id ) ) {
            return $story_id;
        }

        return rest_ensure_response( array( 'success' => true, 'id' => $story_id ) );
    }

    public function get_stop_stories( $request ) {
        $stop_id = (int) $request->get_param( 'id' );

        $limited = $this->limit_story_reads( 'stop_story_read' );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        global $wpdb;
        $tour_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tour_id FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $stop_id ) );

        $access = $this->get_access_matrix( $tour_id, $request );
        if ( ! $tour_id || empty( $access['can_view'] ) ) {
            $err_msg = is_user_logged_in() ? __( 'This tour is private and you do not have the required permissions to view its stories.', 'community-tour' ) : __( 'This tour is private. Please log in to view stories.', 'community-tour' );
            return new WP_Error( 'forbidden', $err_msg, array( 'status' => 403 ) );
        }

        $result = $this->service->get_stop_stories( $stop_id, $request, $access );
        $response = rest_ensure_response( $result['stories'] );
        $response->header( 'X-Community-Tour-Has-More', ! empty( $result['has_more'] ) ? '1' : '0' );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function create_batch_stories( $request ) {
        $bounded = $this->check_story_request_size( $request, self::MAX_BATCH_BODY_BYTES );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = $this->check_story_write_rate( 'story_batch', 20, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $tour_id = (int) $request->get_param( 'id' );
        $batches = $request->get_param( 'batches' );
        
        if ( ! is_array( $batches ) || empty( $batches ) ) {
            return new WP_Error( 'invalid_data', __( 'No valid story batches provided.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( count( $batches ) > self::MAX_BATCH_STORIES ) {
            return new WP_Error( 'batch_story_limit', __( 'A batch may contain at most 50 stories.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $access = $this->get_access_matrix( $tour_id, $request );
        $author_user_id = $this->resolve_story_author_for_write( $tour_id, $request, $access );
        if ( is_wp_error( $author_user_id ) ) {
            return $author_user_id;
        }
        if ( empty( $access['can_post_story'] ) ) {
            return new WP_Error( 'forbidden', __( 'You are not authorized to post stories to this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $total_media_items = 0;
        $sanitized_batch_media = array();
        foreach ( $batches as $batch_index => $batch ) {
            if ( ! is_array( $batch ) ) {
                return new WP_Error( 'invalid_batch_item', __( 'Each story batch item must be an object.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $batch_content = wp_kses_post( $batch['content'] ?? '' );
            $content_validation = $this->validate_story_content( $batch_content );
            if ( is_wp_error( $content_validation ) ) {
                return $content_validation;
            }
            $batch_media = $batch['media'] ?? array();
            if ( ! is_array( $batch_media ) || count( $batch_media ) > self::MAX_STORY_MEDIA_ITEMS ) {
                return new WP_Error( 'too_many_story_media_items', __( 'Each story may contain at most 20 media items.', 'community-tour' ), array( 'status' => 413 ) );
            }
            $total_media_items += count( $batch_media );
            if ( $total_media_items > self::MAX_BATCH_MEDIA_ITEMS ) {
                return new WP_Error( 'batch_media_limit', __( 'A batch may reference at most 200 media items.', 'community-tour' ), array( 'status' => 413 ) );
            }
            $sanitized_batch_media[ $batch_index ] = $this->sanitize_media( $batch_media, $tour_id );
            if ( is_wp_error( $sanitized_batch_media[ $batch_index ] ) ) {
                return $sanitized_batch_media[ $batch_index ];
            }
            $requested_visibility = Community_Tour_Story_Access_Service::normalize_story_visibility( $batch['visibility'] ?? 'tour' );
            if ( 'participants_only' === $requested_visibility && ! Community_Tour_Story_Access_Service::can_mark_participants_only( $access ) ) {
                return new WP_Error( 'forbidden', __( 'Only tour participants can mark stories as participants only.', 'community-tour' ), array( 'status' => 403 ) );
            }
            $stop_id = isset( $batch['stop_id'] ) ? (int) $batch['stop_id'] : 0;
            $stop_validation = $this->validate_stop_for_tour( $stop_id, $tour_id, true );
            if ( is_wp_error( $stop_validation ) ) {
                return $stop_validation;
            }
        }

        $not_saved = new WP_Error( 'batch_not_saved', __( 'The stories could not be saved. Nothing was posted, so you can safely try again.', 'community-tour' ), array( 'status' => 500 ) );
        $processed_ids = array();
        $first_public_id = 0;
        $has_participants_only_story = false;

        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        foreach ( $batches as $batch_index => $batch ) {
            $content = wp_kses_post( $batch['content'] ?? '' );
            if ( '[]' === $sanitized_batch_media[ $batch_index ] && ! $this->write_policy->has_visible_content( $content ) ) {
                continue;
            }

            $visibility = Community_Tour_Story_Access_Service::normalize_story_visibility( $batch['visibility'] ?? 'tour' );
            $data = array(
                'content'    => $content,
                'photo_url'  => '', // We use the media array for batch
                'media'      => $sanitized_batch_media[ $batch_index ],
                'visibility' => $visibility,
                'lat'        => $this->sanitize_optional_coordinate( $batch['lat'] ?? null, 90 ),
                'lng'        => $this->sanitize_optional_coordinate( $batch['lng'] ?? null, 180 ),
                'parent_id'  => 0,
                'rating'     => $this->clamp_rating( $batch['rating'] ?? 0 ),
            );

            $stop_id = (int) ( $batch['stop_id'] ?? 0 );
            $story_id = $stop_id > 0
                ? $this->service->create_stop_story( $stop_id, $data, $author_user_id, true, true )
                : $this->service->create_tour_story( $tour_id, $data, $author_user_id, true, true );
            if ( is_wp_error( $story_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $not_saved;
            }

            $processed_ids[] = $story_id;
            if ( 'participants_only' === $visibility ) {
                $has_participants_only_story = true;
            } elseif ( 0 === $first_public_id ) {
                $first_public_id = $story_id;
            }
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            return $not_saved;
        }

        if ( empty( $processed_ids ) ) {
            return new WP_Error( 'missing_content', __( 'Write something or add a photo first.', 'community-tour' ), array( 'status' => 400 ) );
        }

        if ( ! $has_participants_only_story && class_exists( 'Community_Tour_BuddyPress' ) ) {
            Community_Tour_BuddyPress::post_story_activity( $processed_ids[0], $author_user_id, array(
                'batch_count' => count( $processed_ids ),
                'photo_count' => $total_media_items,
            ) );
        }
        if ( class_exists( 'Community_Tour_Notification_Service' ) ) {
            $notification_service = new Community_Tour_Notification_Service();
            $notification_service->send_new_story_notifications( $first_public_id ?: $processed_ids[0], $author_user_id );
        }
        $this->service->notify_batch_mentions( $processed_ids, $tour_id, $author_user_id );

        return rest_ensure_response( array( 'success' => true, 'ids' => $processed_ids ) );
    }

    private function get_batch_draft_row( $draft_id ) {
        return $this->draft_service->get_draft_row( $draft_id );
    }

    private function can_manage_batch_draft( $draft, $user_id ) {
        return $this->draft_service->can_manage_draft( $draft, $user_id );
    }

    public function list_batch_drafts( $request ) {
        return $this->draft_service->list_drafts( $request );
    }

    public function create_batch_draft( $request ) {
        return $this->draft_service->create_draft( $request );
    }

    public function get_batch_draft( $request ) {
        return $this->draft_service->get_draft( $request );
    }

    public function update_batch_draft( $request ) {
        return $this->draft_service->update_draft( $request );
    }

    public function delete_batch_draft( $request ) {
        return $this->draft_service->delete_draft( $request );
    }

    public function update_story( $request ) {
        $bounded = $this->check_story_request_size( $request );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = $this->check_story_write_rate( 'story_update', 30, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $story_id = (int) $request->get_param( 'id' );
        $user_id = get_current_user_id();
        
        global $wpdb;
        $story = $wpdb->get_row( $wpdb->prepare("SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", $story_id), ARRAY_A );
        if ( !$story ) return new WP_Error( 'not_found', __( 'Story not found.', 'community-tour' ), array( 'status' => 404 ) );
        if ( ! $this->can_current_user_view_story( $story, $request ) ) return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        if ( $story['user_id'] != $user_id && !$this->is_tour_editor($story['tour_id'], $user_id) ) return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );

        $data = array();

        if ( $request->has_param( 'content' ) ) {
            $data['content'] = wp_kses_post( $request->get_param( 'content' ) );
            $content_validation = $this->validate_story_content( $data['content'] );
            if ( is_wp_error( $content_validation ) ) {
                return $content_validation;
            }
        }

        if ( $request->has_param( 'rating' ) ) {
            $data['rating'] = $this->clamp_rating( $request->get_param( 'rating' ) );
        }
        
        // A reply always sits at the stop of the story it answers.
        if ( $request->has_param( 'stop_id' ) && empty( $story['parent_id'] ) ) {
            $requested_stop_id = (int) $request->get_param( 'stop_id' );
            $stop_validation = $this->validate_stop_for_tour( $requested_stop_id, (int) $story['tour_id'], true );
            if ( is_wp_error( $stop_validation ) ) {
                return $stop_validation;
            }
            $data['stop_id'] = $requested_stop_id;
        }
        
        // ALLOW UPDATING MEDIA
        if ( $request->has_param( 'media' ) ) {
            $media_raw = $request->get_param( 'media' );
            if ( is_array( $media_raw ) && count( $media_raw ) > self::MAX_STORY_MEDIA_ITEMS ) {
                return new WP_Error( 'too_many_story_media_items', __( 'A story may contain at most 20 media items.', 'community-tour' ), array( 'status' => 413 ) );
            }
            $data['media'] = $this->media_service->sanitize_media( $media_raw, (int) $story['tour_id'], $story['media'] );
            if ( is_wp_error( $data['media'] ) ) {
                return $data['media'];
            }
        }

        if ( $request->has_param( 'visibility' ) && empty( $story['parent_id'] ) ) {
            $access = $this->get_access_matrix( (int) $story['tour_id'], $request );
            $visibility = Community_Tour_Story_Access_Service::normalize_story_visibility( $request->get_param( 'visibility' ) );
            if ( 'participants_only' === $visibility && ! Community_Tour_Story_Access_Service::can_mark_participants_only( $access ) ) {
                return new WP_Error( 'forbidden', __( 'Only tour participants can mark stories as participants only.', 'community-tour' ), array( 'status' => 403 ) );
            }
            $data['visibility'] = $visibility;
        }

        if ( empty( $data ) ) {
            return rest_ensure_response( array( 'success' => true, 'message' => __( 'No fields to update', 'community-tour' ) ) );
        }

        $media_after = json_decode( (string) ( $data['media'] ?? $story['media'] ), true );
        if (
            ( isset( $data['content'] ) || isset( $data['media'] ) )
            && empty( $media_after )
            && empty( $story['photo_url'] )
            && ! $this->write_policy->has_visible_content( $data['content'] ?? $story['content'] )
        ) {
            return new WP_Error( 'missing_content', __( 'A story needs some text or a photo. To remove it altogether, delete the story.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $photos_kept = $this->service->update_story( $story_id, $data, $story['media'], wp_parse_id_list( $request->get_param( 'removed_media_ids' ) ?: array() ) );
        if ( is_wp_error( $photos_kept ) ) {
            return $photos_kept;
        }
        return rest_ensure_response( array( 'success' => true, 'photos_kept' => $photos_kept ) );
    }

    public function delete_story( $request ) {
        $story_id = (int) $request->get_param( 'id' );
        $user_id = get_current_user_id();
        
        global $wpdb;
        $story = $wpdb->get_row( $wpdb->prepare("SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", $story_id), ARRAY_A );
        if ( !$story ) return new WP_Error( 'not_found', __( 'Story not found.', 'community-tour' ), array( 'status' => 404 ) );
        if ( ! $this->can_current_user_view_story( $story, $request ) ) return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );
        if ( $story['user_id'] != $user_id && !$this->is_tour_editor($story['tour_id'], $user_id) ) return new WP_Error( 'forbidden', __( 'Not authorized.', 'community-tour' ), array( 'status' => 403 ) );

        $replies = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE parent_id = %d", $story_id ), ARRAY_A );
        $reply_ids = array_column( $replies, 'id' );
        if ( ! $wpdb->delete( $wpdb->prefix . 'ct_stories', array( 'id' => $story_id ), array( '%d' ) ) ) {
            return new WP_Error( 'story_not_deleted', __( 'The story could not be deleted. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }
        foreach ( $reply_ids as $reply_id ) {
            $wpdb->delete( $wpdb->prefix . 'ct_story_likes', array( 'story_id' => (int) $reply_id ), array( '%d' ) );
        }
        $wpdb->delete( $wpdb->prefix . 'ct_stories', array( 'parent_id' => $story_id ), array( '%d' ) );
        $wpdb->delete( $wpdb->prefix . 'ct_story_likes', array( 'story_id' => $story_id ), array( '%d' ) );

        if ( class_exists( 'Community_Tour_Notification_Service' ) ) {
            $notification_service = new Community_Tour_Notification_Service();
            $notification_service->delete_story_notifications( $story_id );
            foreach ( $reply_ids as $reply_id ) {
                $notification_service->delete_story_notifications( (int) $reply_id );
            }
        }

        if ( class_exists( 'Community_Tour_BuddyPress' ) ) {
            Community_Tour_BuddyPress::delete_story_activity( $story_id );
        }
        Community_Tour_Story_Report_Service::delete_for_stories( array_merge( array( $story_id ), $reply_ids ) );
        $photos_kept = Community_Tour_Photo_Removal_Service::delete_with_stories( array_merge( array( $story ), $replies ) );

        return rest_ensure_response( array( 'success' => true, 'photos_kept' => $photos_kept ) );
    }

    public function report_story( $request ) {
        $limited = $this->check_story_write_rate( 'story_report', 10, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $reported = Community_Tour_Story_Report_Service::add( $this->get_story_row( (int) $request['id'] ), get_current_user_id(), $request->get_param( 'reason' ) );
        return is_wp_error( $reported ) ? $reported : rest_ensure_response( array( 'success' => true ) );
    }

    /** The organisers looked at the story and it stays. */
    public function dismiss_story_reports( $request ) {
        $story_id = (int) $request['id'];
        if ( ! Community_Tour_Story_Report_Service::delete_for_stories( array( $story_id ) ) ) {
            return new WP_Error( 'reports_not_deleted', __( 'This could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }
        if ( class_exists( 'Community_Tour_Notification_Service' ) ) {
            ( new Community_Tour_Notification_Service() )->delete_report_notifications( $story_id );
        }
        return rest_ensure_response( array( 'success' => true ) );
    }

    public function create_stop_story( $request ) {
        $bounded = $this->check_story_request_size( $request );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = $this->check_story_write_rate();
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $stop_id = (int) $request->get_param( 'id' );
        $content = wp_kses_post( $request->get_param( 'content' ) );
        $content_validation = $this->validate_story_content( $content );
        if ( is_wp_error( $content_validation ) ) {
            return $content_validation;
        }
        $media_raw = $request->get_param( 'media' );
        if ( is_array( $media_raw ) && count( $media_raw ) > self::MAX_STORY_MEDIA_ITEMS ) {
            return new WP_Error( 'too_many_story_media_items', __( 'A story may contain at most 20 media items.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $photo_url = esc_url_raw( $request->get_param( 'photo_url' ) );

        global $wpdb;
        $tour_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tour_id FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $stop_id ) );
        if ( ! $tour_id ) {
            return new WP_Error( 'forbidden', __( 'You are not authorized to post stories to this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if ( $this->upload_service ) {
            $sent_photo_url = $photo_url;
            $photo_url = $this->upload_service->canonicalize_image_url_list( $photo_url, $tour_id );
            if ( '' === $photo_url && '' !== $sent_photo_url ) {
                return new WP_Error( 'media_not_available', __( 'This photo cannot be used, because it was deleted or belongs to somebody else. Please upload it again.', 'community-tour' ), array( 'status' => 400 ) );
            }
        }
        $sanitized_media = $this->sanitize_media( $media_raw, $tour_id );
        if ( is_wp_error( $sanitized_media ) ) {
            return $sanitized_media;
        }
        $sanitized_media_array = json_decode( $sanitized_media, true );
        $has_media = ! empty( $photo_url ) || ( is_array( $sanitized_media_array ) && ! empty( $sanitized_media_array ) );
        if ( ! $has_media && ! $this->write_policy->has_visible_content( $content ) ) {
            return new WP_Error( 'missing_content', __( 'Write something or add a photo first.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $data = array(
            'content'   => $content,
            'photo_url' => $photo_url,
            'media'     => $sanitized_media,
            'parent_id' => (int) $request->get_param( 'parent_id' ),
            'rating'    => $this->clamp_rating( $request->get_param( 'rating' ) )
        );

        $access = $this->get_access_matrix( $tour_id, $request );

        $author_user_id = $this->resolve_story_author_for_write( $tour_id, $request, $access );
        if ( is_wp_error( $author_user_id ) ) {
            return $author_user_id;
        }
        $parent_id = (int) $request->get_param( 'parent_id' );
        $visibility = $this->resolve_story_visibility_for_write( $request, $access, $parent_id, $tour_id );
        if ( is_wp_error( $visibility ) ) {
            return $visibility;
        }

        if ( $parent_id > 0 && empty( $access['can_comment'] ) ) {
            return new WP_Error( 'forbidden', __( 'You do not have permission to comment.', 'community-tour' ), array( 'status' => 403 ) );
        } elseif ( 0 === $parent_id && empty( $access['can_post_story'] ) ) {
            return new WP_Error( 'forbidden', __( 'You are not authorized to post stories to this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $data['visibility'] = $visibility;

        $story_id = $this->service->create_stop_story( $stop_id, $data, $author_user_id );
        if ( is_wp_error( $story_id ) ) {
            return $story_id;
        }

        return rest_ensure_response( array( 'success' => true, 'id' => $story_id ) );
    }
}
