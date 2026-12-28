<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_Tour_Controller {
    private const MAX_BULK_DELETE_ITEMS = 200;
    private const MAX_ITINERARY_RESPONSE_BYTES = 12 * 1024 * 1024;
    private const MAX_DAY_MUTATION_BODY_BYTES = 1024 * 1024;

    private $service;
    private $itinerary_service;
    private $upload_service;
    private $response_service;
    private $participant_service;
    private $admin_settings_service;
    private $payload_service;
    private $routing_service;
    private $transfer_service;
    private $document_export_service;

    public function __construct() {
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-access-policy-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-rate-limit-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-itinerary-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-response-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-participant-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-admin-settings-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-payload-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-routing-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-route-line-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-transfer-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-example-tour-service.php';
        require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-tour-document-export-service.php';
        $this->service = new Community_Tour_Tour_Service();
        $this->itinerary_service = new Community_Tour_Tour_Itinerary_Service();
        $this->upload_service = null;
        $this->response_service = null;
        $this->participant_service = null;
        $this->admin_settings_service = null;
        $this->payload_service = null;
        $this->routing_service = null;
        $this->transfer_service = null;
        $this->document_export_service = null;
    }

    private function get_upload_service() {
        if ( ! $this->upload_service ) {
            require_once plugin_dir_path( dirname( __FILE__ ) ) . 'services/class-upload-service.php';
            $this->upload_service = new Community_Tour_Upload_Service();
        }

        return $this->upload_service;
    }

    private function get_response_service() {
        if ( ! $this->response_service ) {
            $this->response_service = new Community_Tour_Tour_Response_Service( $this->get_upload_service() );
        }

        return $this->response_service;
    }

    private function get_participant_service() {
        if ( ! $this->participant_service ) {
            $this->participant_service = new Community_Tour_Tour_Participant_Service( $this->service );
        }

        return $this->participant_service;
    }

    private function get_admin_settings_service() {
        if ( ! $this->admin_settings_service ) {
            $this->admin_settings_service = new Community_Tour_Tour_Admin_Settings_Service();
        }

        return $this->admin_settings_service;
    }

    private function get_payload_service() {
        if ( ! $this->payload_service ) {
            $this->payload_service = new Community_Tour_Tour_Payload_Service(
                $this->get_upload_service(),
                $this->get_participant_service()
            );
        }

        return $this->payload_service;
    }

    private function get_routing_service() {
        if ( ! $this->routing_service ) {
            $this->routing_service = new Community_Tour_Tour_Routing_Service( $this->service );
        }

        return $this->routing_service;
    }

    private function get_transfer_service() {
        if ( ! $this->transfer_service ) {
            $this->transfer_service = new Community_Tour_Tour_Transfer_Service(
                $this->get_upload_service(),
                $this->get_payload_service()
            );
        }

        return $this->transfer_service;
    }

    private function get_document_export_service() {
        if ( ! $this->document_export_service ) {
            $this->document_export_service = new Community_Tour_Tour_Document_Export_Service( $this->service );
        }

        return $this->document_export_service;
    }

    private function prepare_tour_media_for_response( $tour, $request ) {
        return $this->get_response_service()->prepare_tour_media_for_response( $tour, $request );
    }

    private function filter_documents_for_response( $documents, $can_edit = false ) {
        return $this->get_response_service()->filter_documents_for_response( $documents, $can_edit );
    }

    private function prepare_itinerary_media_for_response( $itinerary, $request, $can_edit ) {
        return $this->get_response_service()->prepare_itinerary_media_for_response( $itinerary, $request, $can_edit );
    }

    public function register_routes() {
        register_rest_route( 'community-tour/v1', '/settings', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_settings' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'update_settings' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/wp-pages', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_wp_pages' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tours' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            ),
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_tour' ),
                'permission_callback' => function() { return Community_Tour_Tour_Participant_Service::can_create_tours( get_current_user_id() ); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/bp-groups', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'search_bp_groups' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tour' ),
                'permission_callback' => '__return_true', // Publicly accessible for viewing
            ),
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_tour' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_tour' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/bulk-delete', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'bulk_delete_items' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/itinerary', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tour_itinerary' ),
                'permission_callback' => '__return_true', // Publicly accessible for viewing
            ),
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_tour_itinerary' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/locations/search', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'search_location' ),
                'permission_callback' => array( $this, 'check_location_search_permission' ),
                'args'                => array(
                    'query'    => array('required' => true, 'type' => 'string'),
                    'provider' => array('required' => false, 'type' => 'string', 'enum' => array('google', 'osm')),
                    'tour_id'  => array('required' => true, 'type' => 'integer')
                )
            )
        ));

        register_rest_route( 'community-tour/v1', '/locations/bulk-search', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'bulk_search_locations' ),
                'permission_callback' => array( $this, 'check_location_search_permission' )
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/days', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'create_day' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/days/(?P<day_id>\d+)', array(
            array(
                'methods'             => 'PUT',
                'callback'            => array( $this, 'update_day' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            ),
            array(
                'methods'             => 'DELETE',
                'callback'            => array( $this, 'delete_day' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/generate-route', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'generate_route_backend' ),
                'permission_callback' => array( $this, 'check_tour_edit_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/generate-leg', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'generate_single_leg' ),
                'permission_callback' => array( $this, 'check_generate_leg_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/context', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tour_context' ),
                'permission_callback' => '__return_true',
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/access-token', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'generate_access_token' ),
                'permission_callback' => array( $this, 'check_access_token_permission' ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/attributions', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_tour_attributions' ),
                'permission_callback' => array( $this, 'check_tour_view_permission' ),
                'args'                => array(
                    'page' => array(
                        'default'           => 1,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static function( $value ) {
                            return (int) $value >= 1 && (int) $value <= 20;
                        },
                    ),
                    'per_page' => array(
                        'default'           => 100,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static function( $value ) {
                            return (int) $value >= 1 && (int) $value <= 100;
                        },
                    ),
                ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/users/me/tours', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_my_tours' ),
                'permission_callback' => function() { return is_user_logged_in(); },
                'args'                => array(
                    'page' => array(
                        'default'           => 1,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static function( $value ) {
                            return (int) $value >= 1 && (int) $value <= 100;
                        },
                    ),
                    'per_page' => array(
                        'default'           => 100,
                        'sanitize_callback' => 'absint',
                        'validate_callback' => static function( $value ) {
                            return (int) $value >= 1 && (int) $value <= 100;
                        },
                    ),
                ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/directory', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'get_directory_tours' ),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'bp_group_id' => array( 'required' => false, 'type' => 'integer' ),
                    'page'        => array( 'required' => false, 'type' => 'integer', 'default' => 1 ),
                    'per_page'    => array( 'required' => false, 'type' => 'integer', 'default' => 24 ),
                ),
            )
        ));

        register_rest_route( 'community-tour/v1', '/users/search', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'search_users' ),
                'permission_callback' => function() { return is_user_logged_in(); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/export', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'export_tour' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/(?P<id>\d+)/export-doc', array(
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'export_tour_document' ),
                'permission_callback' => '__return_true', // Validation performed strictly within callback
            )
        ));

        register_rest_route( 'community-tour/v1', '/tours/import', array(
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'import_tour' ),
                'permission_callback' => function() { return current_user_can( 'manage_options' ); },
            )
        ));
    }

    public function bulk_delete_items( $request ) {
        $tour_id = (int) $request['id'];
        $day_ids = $this->normalize_bulk_resource_ids( $request->get_param( 'day_ids' ), 'day' );
        if ( is_wp_error( $day_ids ) ) {
            return $day_ids;
        }
        $stop_ids = $this->normalize_bulk_resource_ids( $request->get_param( 'stop_ids' ), 'stop' );
        if ( is_wp_error( $stop_ids ) ) {
            return $stop_ids;
        }
        if ( count( $day_ids ) + count( $stop_ids ) > self::MAX_BULK_DELETE_ITEMS ) {
            return new WP_Error(
                'too_many_items',
                /* translators: %d: the largest number allowed */
                sprintf( __( 'A bulk deletion may contain at most %d items.', 'community-tour' ), self::MAX_BULK_DELETE_ITEMS ),
                array( 'status' => 400 )
            );
        }

        $deleted = $this->itinerary_service->delete( $tour_id, $day_ids, $stop_ids, self::revision( $request ) );
        if ( is_wp_error( $deleted ) ) {
            return $deleted;
        }

        return rest_ensure_response( array(
            'success'       => true,
            'revision'      => $deleted['revision'],
            'deleted_days'  => count( $day_ids ),
            'deleted_stops' => count( $stop_ids ),
        ) );
    }

    /**
     * The revision of the tour that a change is based on. Clients from before 1.2.4 send none.
     */
    private static function revision( $request ) {
        $revision = $request->get_param( 'revision' );

        return is_numeric( $revision ) ? (int) $revision : null;
    }

    /**
     * @return array|WP_Error
     */
    private function normalize_bulk_resource_ids( $ids, $resource_name ) {
        if ( null === $ids || '' === $ids ) {
            return array();
        }
        if ( ! is_array( $ids ) ) {
            return new WP_Error(
                'invalid_bulk_ids',
                'day' === $resource_name ? __( 'Bulk day IDs must be an array.', 'community-tour' ) : __( 'Bulk stop IDs must be an array.', 'community-tour' ),
                array( 'status' => 400 )
            );
        }

        $normalized = array();
        foreach ( $ids as $id ) {
            if ( ! is_scalar( $id ) || ! preg_match( '/^\d+$/', (string) $id ) ) {
                return new WP_Error(
                    'invalid_bulk_id',
                    'day' === $resource_name ? __( 'Every bulk day ID must be a positive integer.', 'community-tour' ) : __( 'Every bulk stop ID must be a positive integer.', 'community-tour' ),
                    array( 'status' => 400 )
                );
            }
            $id = absint( $id );
            if ( $id <= 0 ) {
                return new WP_Error(
                    'invalid_bulk_id',
                    'day' === $resource_name ? __( 'Every bulk day ID must be a positive integer.', 'community-tour' ) : __( 'Every bulk stop ID must be a positive integer.', 'community-tour' ),
                    array( 'status' => 400 )
                );
            }
            $normalized[ $id ] = $id;
        }

        return array_values( $normalized );
    }

    private function prepare_tour_user_details( $csv ) {
        return $this->get_participant_service()->prepare_tour_user_details( $csv );
    }

    public function get_tour_access_state( $tour, $request = null ) {
        return Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour, $request );
    }

    public function check_location_search_permission( $request ) {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'rest_not_logged_in', __( 'Authentication is required.', 'community-tour' ), array( 'status' => 401 ) );
        }

        $tour_id = absint( $request->get_param( 'tour_id' ) );
        $tour = $this->service->get_access_record( $tour_id );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        if ( empty( $access['can_edit'] ) ) {
            return new WP_Error(
                'forbidden',
                __( 'Only tour editors may search external location providers.', 'community-tour' ),
                array( 'status' => 403 )
            );
        }

        return true;
    }

    public function check_generate_leg_permission( $request ) {
        $tour_id = absint( $request->get_param( 'tour_id' ) );
        $tour = $this->service->get_access_record( $tour_id );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        return ! empty( $access['can_edit'] )
            ? true
            : new WP_Error( 'forbidden', __( 'You do not have permission to generate routes for this tour.', 'community-tour' ), array( 'status' => 403 ) );
    }

    public function search_users( $request ) {
        return $this->get_participant_service()->search_users(
            $request,
            array( $this, 'get_tour_access_state' )
        );
    }

    public function get_my_tours( $request ) {
        $limited = community_tour_rate_limit_request( 'my_tours_read', 30, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'my_tours_read_site', 'site:' . home_url( '/' ), 600, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $page = max( 1, min( 100, (int) $request->get_param( 'page' ) ) );
        $per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
        $result = $this->service->get_user_tours_page(
            get_current_user_id(),
            $page,
            $per_page,
            current_user_can( 'manage_options' )
        );
        $my_tours = array();

        foreach ( $result['tours'] as $tour ) {
            $my_tours[] = array(
                'id'          => $tour['id'],
                'name'        => $tour['name'],
                'slug'        => ! empty( $tour['slug'] ) ? $tour['slug'] : $tour['id'],
                'year'        => $tour['year'],
                'description' => $tour['description'],
                'url'         => $tour['url'],
                'group_url'   => $this->get_group_url( $tour ),
            );
        }

        $response = rest_ensure_response( $my_tours );
        $response->header( 'X-Community-Tour-Has-More', ! empty( $result['has_more'] ) ? '1' : '0' );
        $response->header( 'X-Community-Tour-Page', (string) $page );
        $response->header( 'X-Community-Tour-Per-Page', (string) $per_page );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );

        return $response;
    }

    private function get_group_url( $tour ) {
        if ( empty( $tour['bp_integration'] ) || empty( $tour['bp_group_slug'] ) ) {
            return null;
        }
        if ( function_exists( 'bp_get_group_url' ) ) {
            return bp_get_group_url( $tour['bp_group_id'] );
        }

        return function_exists( 'bp_get_group_permalink' ) ? bp_get_group_permalink( groups_get_group( $tour['bp_group_id'] ) ) : null;
    }

    public function get_wp_pages() {
        return $this->get_admin_settings_service()->get_wp_pages();
    }

    public function get_settings() {
        return $this->get_admin_settings_service()->get_settings();
    }

    public function update_settings($request) {
        return $this->get_admin_settings_service()->update_settings( $request );
    }

    public function check_tour_edit_permission( $request ) {
        $tour = $this->service->get_access_record( (int) $request['id'] );

        return $tour
            ? is_user_logged_in() && $this->get_tour_access_state( $tour, $request )['can_edit']
            : current_user_can( 'manage_options' );
    }

    public function check_access_token_permission( $request ) {
        $tour = $this->service->get_access_record( (int) $request['id'] );

        return $tour && is_user_logged_in() && $this->get_tour_access_state( $tour, $request )['can_generate_access_link'];
    }

    public function check_tour_view_permission( $request ) {
        $tour = $this->service->get_access_record( (int) $request['id'] );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        if ( empty( $access['can_view'] ) ) {
            return new WP_Error(
                'forbidden',
                __( 'You do not have permission to view this tour.', 'community-tour' ),
                array( 'status' => 403 )
            );
        }

        return true;
    }

    public function get_tour_itinerary( $request ) {
        $tour_id = (int) $request['id'];
        $limited = community_tour_rate_limit_request( 'itinerary_read', 120, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'itinerary_read_site', 'site:' . home_url( '/' ), 3000, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $tour = $this->service->get_tour_without_route( $tour_id );

        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        if ( ! $access['can_view'] ) {
            $err_msg = is_user_logged_in() ? __( 'This tour is private and you do not have the required permissions to view it.', 'community-tour' ) : __( 'This tour is private. Please log in to gain access.', 'community-tour' );
            return new WP_Error( 'forbidden', $err_msg, array( 'status' => 403 ) );
        }

        $itinerary = $this->service->get_tour_itinerary( $tour_id );
        if ( is_wp_error( $itinerary ) ) {
            return $itinerary;
        }
        $start_day = max( 0, min( Community_Tour_Tour_Limits::DAYS, (int) $request->get_param( 'start_day' ) ) );
        $end_day = max( 0, min( Community_Tour_Tour_Limits::DAYS, (int) $request->get_param( 'end_day' ) ) );
        $verbosity = 'summary' === $request->get_param( 'verbosity' ) ? 'summary' : 'full';

        $filtered = array();
        foreach ( $itinerary as $day ) {
            if ( $start_day && (int) $day['day_number'] < (int) $start_day ) continue;
            if ( $end_day && (int) $day['day_number'] > (int) $end_day ) continue;

            if ( $verbosity === 'summary' ) {
                unset($day['description']);
                unset($day['image_url']);
                foreach ( $day['stops'] as &$stop ) {
                    unset($stop['desc'], $stop['mentions'], $stop['media'], $stop['documents'], $stop['content_sections'], $stop['custom_data']);
                }
            }
            $filtered[] = $day;
        }

        if ( 'full' === $verbosity ) {
            $filtered = $this->prepare_itinerary_media_for_response( $filtered, $request, $access['can_edit'] );
            if ( is_wp_error( $filtered ) ) {
                return $filtered;
            }
        }
        $encoded = wp_json_encode( $filtered );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_ITINERARY_RESPONSE_BYTES ) {
            return new WP_Error( 'itinerary_response_too_large', __( 'This itinerary is too large to return safely.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $response = rest_ensure_response( $filtered );
        // Read before the days were, so a change made in between is noticed when saving.
        $response->header( 'X-Community-Tour-Revision', (string) $tour['revision'] );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function bulk_search_locations( $request ) {
        return $this->get_routing_service()->bulk_search_locations( $request );
    }

    public function update_tour_itinerary( $request ) {
        $tour_id = (int) $request['id'];
        $bounded = $this->check_request_body_size( $request, Community_Tour_Tour_Limits::BODY_BYTES, __( 'The itinerary is larger than 8 MB, so it was not saved. Please shorten some texts.', 'community-tour' ) );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = community_tour_rate_limit_request( 'itinerary_update', 30, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $tour_limited = community_tour_rate_limit_identity( 'itinerary_update_tour', 'tour:' . $tour_id, 60, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $tour_limited ) ) {
            return $tour_limited;
        }

        $saved = $this->itinerary_service->replace(
            $tour_id,
            $request->get_param( 'days' ),
            self::revision( $request ),
            true === $request->get_param( 'confirm_empty' )
        );
        if ( is_wp_error( $saved ) ) {
            return $saved;
        }

        return rest_ensure_response( array(
            'success'     => true,
            'revision'    => $saved['revision'],
            'days'        => $saved['days'],
            'share_token' => (string) ( $this->service->get_access_record( $tour_id )['share_token'] ?? '' ),
        ) );
    }

    public function search_bp_groups( $request ) {
        $search = sanitize_text_field( $request->get_param( 'search' ) );
        if ( empty( $search ) ) {
            return rest_ensure_response( array() );
        }

        if ( ! function_exists( 'groups_get_groups' ) ) {
            return rest_ensure_response( array() );
        }

        $groups = groups_get_groups( array(
            'search_terms' => $search,
            'per_page'     => 10,
        ) );

        $results = array();
        if ( ! empty( $groups['groups'] ) ) {
            foreach ( $groups['groups'] as $group ) {
                $results[] = array(
                    'id'   => $group->id,
                    'name' => $group->name,
                );
            }
        }

        return rest_ensure_response( $results );
    }

    public function get_tours( $request ) {
        $tours = $this->service->get_all_tours();
        foreach ( $tours as &$tour ) {
            $tour = $this->prepare_tour_media_for_response( $tour, $request );
        }
        unset( $tour );
        return rest_ensure_response( $tours );
    }

    /**
     * With opening=1 the answer also carries all else that a page needs to show the tour, so that
     * opening one takes a single request. The route comes as 'route_lines', which are for viewing
     * only, and the answers of the other routes are in 'opening'.
     */
    public function get_tour( $request ) {
        $limited = community_tour_rate_limit_request( 'tour_read', 120, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'tour_read_site', 'site:' . home_url( '/' ), 3000, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $tour_id = (int) $request['id'];
        // Not declared as an argument, because the Network plugin keeps a copy of every declaration.
        $is_opening = rest_sanitize_boolean( $request->get_param( 'opening' ) );
        $tour = $is_opening ? $this->service->get_tour_without_route( $tour_id ) : $this->service->get_tour( $tour_id );

        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        if ( ! $access['can_view'] ) {
            $err_msg = is_user_logged_in() ? __( 'This tour is private and you do not have the required permissions to view it.', 'community-tour' ) : __( 'This tour is private. Please log in to gain access.', 'community-tour' );
            return new WP_Error( 'forbidden', $err_msg, array( 'status' => 403 ) );
        }

        $tour['can_edit'] = $access['can_edit'];
        $tour['can_post_story'] = $access['can_post_story'];
        $tour['can_comment'] = $access['can_comment'];
        $tour['is_participant'] = $access['is_participant'];
        $tour['can_interact'] = $access['can_post_story'];
        $tour['can_generate_access_link'] = $access['can_generate_access_link'];

        $tour['allowed_editors'] = isset($tour['allowed_editors']) ? $tour['allowed_editors'] : '';
        $tour['allowed_participants'] = isset($tour['allowed_participants']) ? $tour['allowed_participants'] : '';
        if ( $access['can_edit'] ) {
            $tour['editor_details'] = $this->prepare_tour_user_details( $tour['allowed_editors'] );
            $tour['participant_details'] = $this->prepare_tour_user_details( $tour['allowed_participants'] );
            if ( ! empty( $tour['bp_integration'] ) && ! empty( $tour['bp_group_id'] ) && function_exists( 'groups_get_group' ) ) {
                $group = groups_get_group( array( 'group_id' => (int) $tour['bp_group_id'] ) );
                $tour['bp_group_name'] = $group && ! empty( $group->name ) ? (string) $group->name : '';
            } else {
                $tour['bp_group_name'] = '';
            }
        } else {
            $tour['allowed_editors'] = '';
            $tour['editor_details'] = array();
            $tour['allowed_participants'] = '';
            $tour['participant_details'] = array();
            $tour['bp_group_name'] = '';
            $tour['share_token'] = '';
        }

        $tour['announcements'] = Community_Tour_Announcement_Service::get_for_tour( $tour_id, $access );
        $tour = $this->prepare_tour_media_for_response( $tour, $request );
        if ( $is_opening ) {
            // A line for the whole tour, from early versions. Nothing draws it.
            unset( $tour['route_geometry'] );
            $tour['route_lines'] = (object) Community_Tour_Tour_Route_Line_Service::encode_legs( $this->service->get_route_legs( $tour_id ) );
            $tour['opening'] = $this->get_opening_parts( $tour_id, $request );
        }
        $response = rest_ensure_response( $tour );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    /**
     * Asks the other routes inside this request, as WordPress does for a batch. Each one applies its
     * own permission check and rate limit, and those of the site, to the person who is asking.
     *
     * @return array Each route's answer, refusals included, as 'body', 'status' and 'headers'.
     */
    private function get_opening_parts( $tour_id, $request ) {
        $server = rest_get_server();
        $token = $request->get_param( 'token' ) ?: $request->get_header( 'X-Community-Tour-Token' );
        $names = array( 'itinerary', 'stories', 'attributions' );
        if ( is_user_logged_in() ) {
            $names[] = 'profile';
        }

        $parts = array();
        foreach ( $names as $name ) {
            $part_request = new WP_REST_Request( 'GET', "/community-tour/v1/tours/{$tour_id}/{$name}" );
            if ( $token ) {
                $part_request->set_header( 'X-Community-Tour-Token', $token );
            }
            /** This filter is documented in wp-includes/rest-api/class-wp-rest-server.php */
            $response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $part_request ) ), $server, $part_request );
            $parts[ $name ] = $server->envelope_response( $response, false )->get_data();
        }

        return $parts;
    }

    public function generate_access_token( $request ) {
        global $wpdb;
        $tour_id = (int) $request['id'];
        $tour = $this->service->get_tour( $tour_id );

        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        if ( empty( $access['can_generate_access_link'] ) ) {
            return new WP_Error( 'forbidden', __( 'You are not allowed to create access links for this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }

        $token = isset( $tour['share_token'] ) ? (string) $tour['share_token'] : '';
        if ( '' === $token ) {
            $token = wp_generate_password( 24, false );
            if ( false === $wpdb->update( $wpdb->prefix . 'ct_tours', array( 'share_token' => $token ), array( 'id' => $tour_id ) ) ) {
                return Community_Tour_Tour_Write_Service::database_error( __( 'Access link', 'community-tour' ) );
            }
        }

        return rest_ensure_response( array( 'share_token' => $token ) );
    }

    private function check_request_body_size( $request, $maximum_bytes, $message ) {
        return strlen( (string) $request->get_body() ) > $maximum_bytes
            ? new WP_Error( 'request_too_large', $message, array( 'status' => 413 ) )
            : true;
    }

    private function check_tour_mutation_request( $request, $action ) {
        $bounded = $this->check_request_body_size(
            $request,
            Community_Tour_Tour_Limits::BODY_BYTES,
            __( 'The tour settings and route lines are larger than 8 MB, so they were not saved.', 'community-tour' )
        );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = community_tour_rate_limit_request( 'tour_' . sanitize_key( $action ), 30, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        return community_tour_rate_limit_identity(
            'tour_' . sanitize_key( $action ) . '_site',
            'site:' . home_url( '/' ),
            200,
            10 * MINUTE_IN_SECONDS
        );
    }

    private function prepare_tour_data( $request ) {
        return $this->get_payload_service()->prepare_tour_data( $request );
    }

    private function prepare_tour_data_for_update( $request, $tour_id = 0 ) {
        return $this->get_payload_service()->prepare_tour_data_for_update( $request, $tour_id );
    }

    public function create_tour( $request ) {
        $bounded = $this->check_tour_mutation_request( $request, 'create' );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $data = $this->prepare_tour_data( $request );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        
        if ( empty( $data['name'] ) ) {
            return new WP_Error( 'missing_name', __( 'Tour name is required.', 'community-tour' ), array( 'status' => 400 ) );
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            $data = self::without_group( $data );
            // Whoever creates a tour is its first organiser. Administrators can open every tour anyway.
            $data['allowed_editors'] = ltrim( ( $data['allowed_editors'] ?? '' ) . ',' . get_current_user_id(), ',' );
        }

        $tour_id = $this->service->create_tour( $data );

        if ( is_wp_error( $tour_id ) ) {
            return $tour_id;
        }

        return rest_ensure_response( array(
            'success' => true,
            'id'      => $tour_id,
            'url'     => Community_Tour_Tour_Service::get_tour_url( $this->service->get_access_record( $tour_id ) ),
        ) );
    }

    /** Only administrators connect a tour to a BuddyPress group. */
    private static function without_group( $data ) {
        return array_diff_key( $data, array_flip( array( 'bp_integration', 'bp_activity_enabled', 'bp_activity_main_feed_override', 'bp_group_id' ) ) );
    }

    public function update_tour( $request ) {
        $bounded = $this->check_tour_mutation_request( $request, 'update' );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $tour_id = (int) $request['id'];
        $data = $this->prepare_tour_data_for_update( $request, $tour_id );
        if ( is_wp_error( $data ) ) {
            return $data;
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            $data = self::without_group( $data );
        }

        $result = $this->service->update_tour( $tour_id, $data, self::revision( $request ) );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $saved = $this->service->get_access_record( $tour_id );
        return rest_ensure_response( array(
            'success'     => true,
            'revision'    => $result['revision'],
            'slug'        => (string) $saved['slug'],
            'url'         => Community_Tour_Tour_Service::get_tour_url( $saved ),
            'share_token' => (string) $saved['share_token'],
        ) );
    }

    public function delete_tour( $request ) {
        $tour_id = (int) $request['id'];
        $deleted = $this->service->delete_tour( $tour_id );
        if ( is_wp_error( $deleted ) ) {
            return $deleted;
        }
        return rest_ensure_response( array( 'success' => true ) );
    }

    public function search_location( $request ) {
        return $this->get_routing_service()->search_location( $request );
    }

    private function check_day_mutation_request( $request, $action ) {
        $bounded = $this->check_request_body_size(
            $request,
            self::MAX_DAY_MUTATION_BODY_BYTES,
            __( 'This day is larger than 1 MB, so it was not saved. Please shorten its description.', 'community-tour' )
        );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $limited = community_tour_rate_limit_request( 'tour_day_' . sanitize_key( $action ), 60, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        return community_tour_rate_limit_identity(
            'tour_day_' . sanitize_key( $action ) . '_site',
            'site:' . home_url( '/' ),
            1000,
            10 * MINUTE_IN_SECONDS
        );
    }

    public function create_day( $request ) {
        $bounded = $this->check_day_mutation_request( $request, 'create' );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $saved = $this->itinerary_service->create_day( (int) $request['id'], $request->get_params(), self::revision( $request ) );

        return is_wp_error( $saved ) ? $saved : rest_ensure_response( array( 'success' => true ) + $saved );
    }

    public function update_day( $request ) {
        $bounded = $this->check_day_mutation_request( $request, 'update' );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $saved = $this->itinerary_service->update_day( (int) $request['id'], (int) $request['day_id'], $request->get_params(), self::revision( $request ) );

        return is_wp_error( $saved ) ? $saved : rest_ensure_response( array( 'success' => true ) + $saved );
    }

    public function delete_day( $request ) {
        $bounded = $this->check_day_mutation_request( $request, 'delete' );
        if ( is_wp_error( $bounded ) ) {
            return $bounded;
        }
        $deleted = $this->itinerary_service->delete( (int) $request['id'], array( (int) $request['day_id'] ), array(), self::revision( $request ) );

        return is_wp_error( $deleted ) ? $deleted : rest_ensure_response( array( 'success' => true ) + $deleted );
    }

    public function generate_route_backend( $request ) {
        return $this->get_routing_service()->generate_route_backend( $request );
    }

    public function generate_single_leg( $request ) {
        return $this->get_routing_service()->generate_single_leg( $request );
    }

    public function get_directory_tours( $request ) {
        if ( get_option( 'ct_directory_visibility', 'public' ) === 'logged_in' && ! is_user_logged_in() ) {
            return new WP_Error( 'unauthorized', __( 'Please log in to view the directory.', 'community-tour' ), array( 'status' => 401 ) );
        }

        $limited = community_tour_rate_limit_request( 'tour_directory_read', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'tour_directory_read_site', 'site:' . home_url( '/' ), 600, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        $group_id = absint( $request->get_param( 'bp_group_id' ) );
        $page = max( 1, min( 200, absint( $request->get_param( 'page' ) ?: 1 ) ) );
        $per_page = max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 24 ) ) );
        $result = $this->service->get_directory_tours( $page, $per_page, $group_id );
        $tours = is_array( $result['tours'] ?? null ) ? $result['tours'] : array();
        $filtered_directory = array();

        foreach ( $tours as $tour_ref ) {
            if ( $group_id && (int) $tour_ref['bp_group_id'] !== $group_id ) {
                continue;
            }

            $access = $this->get_tour_access_state( $tour_ref, $request );
            if ( ! empty( $access['can_view'] ) ) {
                $directory_item = $tour_ref['directory_item'];
                $directory_item['images'] = $this->get_response_service()->prepare_directory_images_for_response(
                    $directory_item['images'] ?? array(),
                    $request,
                    (int) $tour_ref['id']
                );
                $filtered_directory[] = $directory_item;
            }
        }

        $response = rest_ensure_response( $filtered_directory );
        $response->header( 'X-Community-Tour-Has-More', ! empty( $result['has_more'] ) ? '1' : '0' );
        $response->header( 'Cache-Control', is_user_logged_in() ? 'private, no-store' : 'public, max-age=60, stale-while-revalidate=120' );
        return $response;
    }

    public function get_tour_attributions( $request ) {
        $limited = community_tour_rate_limit_request( 'tour_attributions', 30, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity(
            'tour_attributions_site',
            'site:' . home_url( '/' ),
            300,
            MINUTE_IN_SECONDS
        );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        global $wpdb;
        $tour_id = (int) $request['id'];
        $page = max( 1, min( 20, (int) $request->get_param( 'page' ) ) );
        $per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
        $offset = ( $page - 1 ) * $per_page;

        // Build the non-story tour reference corpus once. Story media already
        // carries its own attribution in story responses; excluding it here
        // also prevents participant-only stories from leaking through a map.
        $reference_payloads = array();
        $tour_payload = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT loading_bg_url, content_sections, documents
                FROM {$wpdb->prefix}ct_tours WHERE id = %d",
                $tour_id
            ),
            ARRAY_A
        );
        if ( is_array( $tour_payload ) ) {
            $reference_payloads[] = (string) ( $tour_payload['loading_bg_url'] ?? '' );
            $reference_payloads[] = (string) ( $tour_payload['content_sections'] ?? '' );
            $reference_payloads[] = wp_json_encode(
                $this->filter_documents_for_response( $tour_payload['documents'] ?? array(), false )
            );
        }
        $reference_payloads = array_merge(
            $reference_payloads,
            (array) $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT CONCAT_WS(' ', image_url, description)
                    FROM {$wpdb->prefix}ct_tour_days WHERE tour_id = %d
                    ORDER BY id ASC LIMIT 100",
                    $tour_id
                )
            )
        );
        $stop_payloads = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT image_url, media, documents, content_sections
                FROM {$wpdb->prefix}ct_tour_stops WHERE tour_id = %d
                ORDER BY id ASC LIMIT 1000",
                $tour_id
            ),
            ARRAY_A
        );
        foreach ( (array) $stop_payloads as $stop_payload ) {
            $reference_payloads[] = (string) ( $stop_payload['image_url'] ?? '' );
            $reference_payloads[] = (string) ( $stop_payload['media'] ?? '' );
            $reference_payloads[] = (string) ( $stop_payload['content_sections'] ?? '' );
            $reference_payloads[] = wp_json_encode(
                $this->filter_documents_for_response( $stop_payload['documents'] ?? array(), false )
            );
        }
        $reference_haystack = str_replace( '\\/', '/', implode( "\n", $reference_payloads ) );
        if ( strlen( $reference_haystack ) > Community_Tour_Tour_Limits::BODY_BYTES ) {
            return new WP_Error( 'attribution_source_too_large', __( 'This tour contains too much media metadata.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, tour_id, file_url, mime_type, attribution, metadata
                FROM {$wpdb->prefix}ct_media
                WHERE (tour_id = %d OR tour_id = 0)
                AND attribution IS NOT NULL
                AND attribution != ''
                ORDER BY id ASC
                LIMIT %d OFFSET %d",
                $tour_id,
                $per_page + 1,
                $offset
            ),
            ARRAY_A
        );
        $has_more = count( (array) $results ) > $per_page;
        $results = array_slice( (array) $results, 0, $per_page );
        
        $map = array();
        foreach ( $results as $row ) {
            $referenced = false;
            foreach ( Community_Tour_Media_Derivative_Service::reference_patterns_for_row( $row ) as $pattern ) {
                if ( '' !== $pattern && false !== strpos( $reference_haystack, $pattern ) ) {
                    $referenced = true;
                    break;
                }
            }
            if ( ! $referenced ) {
                continue;
            }

            $map[$row['file_url']] = $row['attribution'];
            $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
            if ( 'protected_local' === ( $metadata['storage']['driver'] ?? '' ) ) {
                $variants = Community_Tour_Media_Derivative_Service::get_media_response_fields(
                    $row,
                    $request,
                    $tour_id
                );
                foreach ( array( 'thumb_url', 'large_url', 'card_url', 'hero_url' ) as $field ) {
                    if ( ! empty( $variants[ $field ] ) ) {
                        $map[ $variants[ $field ] ] = $row['attribution'];
                    }
                }
            }
        }
        $response = rest_ensure_response( $map );
        $response->header( 'X-Community-Tour-Has-More', $has_more ? '1' : '0' );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function get_tour_context( $request ) {
        $limited = community_tour_rate_limit_request( 'tour_context_read', 30, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'tour_context_read_site', 'site:' . home_url( '/' ), 300, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        $tour_id = (int) $request['id'];
        $tour = $this->service->get_tour( $tour_id );
        
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found', 'community-tour' ), array( 'status' => 404 ) );
        }

        $access = $this->get_tour_access_state( $tour, $request );
        if ( ! $access['can_view'] ) {
            $err_msg = is_user_logged_in() ? __( 'This tour is private and you do not have the required permissions to view it.', 'community-tour' ) : __( 'This tour is private. Please log in to gain access.', 'community-tour' );
            return new WP_Error( 'forbidden', $err_msg, array( 'status' => 403 ) );
        }

        // Build a lightweight, flattened summary string/object
        $summary = array(
            'tour_id' => $tour['id'],
            'name' => $tour['name'],
            'year' => $tour['year'],
            'total_distance_km' => $tour['route_distance'],
            'route_mode_configured' => $tour['route_mode'],
            'has_valid_geometry' => ! empty( $tour['route_geometry'] ) || strpos( (string) ( $tour['route_legs'] ?? '' ), '"geometry":' ) !== false,
            'available_routing_modes' => array(
                'straight', 'google_drive', 'google_transit', 'google_walk', 'google_bicycle', 
                'stadia_auto', 'stadia_bicycle', 'stadia_pedestrian'
            ),
            'available_transit_icons' => array(
                'walk', 'taxi', 'bus', 'train', 'subway', 'tram', 'ferry', 'flight', 'car', 'other'
            ),
            'itinerary_summary' => array(),
            'orphaned_stops' => array()
        );

        global $wpdb;
        if ( ! empty( $access['can_edit'] ) ) {
            $orphans = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, title, location_name
                    FROM {$wpdb->prefix}ct_tour_stops
                    WHERE tour_id = %d AND day_id = 0
                    ORDER BY id ASC LIMIT %d",
                    $tour_id,
                    Community_Tour_Tour_Limits::STOPS + 1
                )
            );
            if ( count( (array) $orphans ) > Community_Tour_Tour_Limits::STOPS ) {
                return new WP_Error( 'tour_context_too_large', __( 'This tour has too many orphaned stops.', 'community-tour' ), array( 'status' => 413 ) );
            }
            foreach ( $orphans as $orphan ) {
                $summary['orphaned_stops'][] = array(
                    'stop_id' => (int) $orphan->id,
                    'title'   => $orphan->title,
                    'location'=> $orphan->location_name
                );
            }
        }

        $days = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, day_number, date_string, actual_date
                FROM {$wpdb->prefix}ct_tour_days
                WHERE tour_id = %d
                ORDER BY day_number ASC, id ASC LIMIT %d",
                $tour_id,
                Community_Tour_Tour_Limits::DAYS + 1
            ),
            ARRAY_A
        );
        if ( count( (array) $days ) > Community_Tour_Tour_Limits::DAYS ) {
            return new WP_Error( 'tour_context_too_large', __( 'This tour has too many itinerary days.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $stops = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, day_id, sort_order, title, location_name, latitude, longitude, image_url
                FROM {$wpdb->prefix}ct_tour_stops
                WHERE tour_id = %d AND day_id > 0
                ORDER BY day_id ASC, sort_order ASC, id ASC LIMIT %d",
                $tour_id,
                Community_Tour_Tour_Limits::STOPS + 1
            ),
            ARRAY_A
        );
        if ( count( (array) $stops ) > Community_Tour_Tour_Limits::STOPS ) {
            return new WP_Error( 'tour_context_too_large', __( 'This tour has too many itinerary stops.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $stops_by_day = array();
        foreach ( (array) $stops as $stop ) {
            $stops_by_day[ (int) $stop['day_id'] ][] = $stop;
        }

        foreach ($days as $day) {
            $day_summary = array(
                'day_id' => $day['id'],
                'day_number' => $day['day_number'],
                'date_string' => $day['date_string'],
                'actual_date' => isset( $day['actual_date'] ) ? $day['actual_date'] : '',
                'stops' => array()
            );
            foreach ( $stops_by_day[ (int) $day['id'] ] ?? array() as $stop ) {
                $day_summary['stops'][] = array(
                    'stop_id' => $stop['id'],
                    'sort_order' => $stop['sort_order'],
                    'title' => $stop['title'],
                    'location' => $stop['location_name'],
                    'lat' => (float) $stop['latitude'],
                    'lng' => (float) $stop['longitude'],
                    'has_image' => !empty($stop['image_url'])
                );
            }
            $summary['itinerary_summary'][] = $day_summary;
        }

        $encoded = wp_json_encode( $summary );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > 2 * 1024 * 1024 ) {
            return new WP_Error( 'tour_context_too_large', __( 'This tour context is too large to return safely.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $response = rest_ensure_response( $summary );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        return $response;
    }

    public function export_tour( $request ) {
        return $this->get_transfer_service()->export_tour( $request );
    }

    /** With "example" instead of a file, the tour that comes with the plugin. */
    public function import_tour( $request ) {
        $is_example = true === $request->get_param( 'example' );
        if ( $is_example ) {
            $request->set_body( (string) wp_json_encode( Community_Tour_Example_Tour_Service::as_export() ) );
        }
        $imported = $this->get_transfer_service()->import_tour( $request );
        if ( ! $is_example || is_wp_error( $imported ) ) {
            return $imported;
        }

        $tour_id = (int) $imported->get_data()['tour_id'];
        $added = ( new Community_Tour_Example_Tour_Service( $this->get_upload_service() ) )->add_pictures( $tour_id );
        if ( is_wp_error( $added ) ) {
            $this->service->delete_tour( $tour_id );
            return $added;
        }
        return rest_ensure_response(
            array(
                'notes' => array(),
                'url'   => Community_Tour_Tour_Service::get_tour_url( $this->service->get_access_record( $tour_id ) ),
            ) + $imported->get_data()
        );
    }

    public function export_tour_document( $request ) {
        return $this->get_document_export_service()->export_tour_document(
            $request,
            array( $this, 'get_tour_access_state' )
        );
    }
}
