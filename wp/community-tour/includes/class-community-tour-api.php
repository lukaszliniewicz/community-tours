<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Community_Tour_API {

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_api_endpoints' ) );
        Community_Tour_Activator::register_hooks();
    }

    public function register_api_endpoints() {
        // Delegate Tour endpoints to the Tour Controller
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-tour-controller.php';
        $tour_controller = new Community_Tour_Tour_Controller();
        $tour_controller->register_routes();

        // Delegate Stop endpoints to the Stop Controller
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-stop-controller.php';
        $stop_controller = new Community_Tour_Stop_Controller();
        $stop_controller->register_routes();
        
        // Delegate Story endpoints to the Story Controller
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-story-controller.php';
        $story_controller = new Community_Tour_Story_Controller();
        $story_controller->register_routes();

        // Delegate Profile & Bookmarks endpoints to Profile Controller
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-profile-controller.php';
        $profile_controller = new Community_Tour_Profile_Controller();
        $profile_controller->register_routes();

        // Delegate Upload endpoints to the Upload Controller
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-upload-controller.php';
        $upload_controller = new Community_Tour_Upload_Controller();
        $upload_controller->register_routes();

        // Delegate Documentation endpoints to the Docs Controller
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-docs-controller.php';
        $docs_controller = new Community_Tour_Docs_Controller();
        $docs_controller->register_routes();

        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-announcement-controller.php';
        $announcement_controller = new Community_Tour_Announcement_Controller();
        $announcement_controller->register_routes();

        // Delegate PWA and Notification endpoints
        require_once plugin_dir_path( __FILE__ ) . 'controllers/class-pwa-controller.php';
        $pwa_controller = new Community_Tour_PWA_Controller();
        $pwa_controller->register_routes();
    }

}
