<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Tells administrators when photos cannot be saved, before a traveller finds out.
 */
class Community_Tour_Storage_Health_Service {
    private const NOTICE_SCREENS = array( 'dashboard', 'plugins', 'toplevel_page_community-tours' );

    public static function register_hooks() {
        add_action( 'admin_notices', array( self::class, 'show_notice' ) );
        add_filter( 'site_status_tests', array( self::class, 'add_site_health_test' ) );
    }

    public static function show_notice() {
        $screen = get_current_screen();
        if ( ! $screen || ! in_array( $screen->id, self::NOTICE_SCREENS, true ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $problem = self::get_problem();
        if ( '' !== $problem ) {
            printf(
                '<div class="notice notice-error"><p><strong>%s</strong></p>%s</div>',
                esc_html__( 'Community Tours cannot save photos.', 'community-tour' ),
                wp_kses_post( $problem )
            );
        }
    }

    public static function add_site_health_test( $tests ) {
        $tests['direct']['community_tour_photo_storage'] = array(
            'label' => __( 'Community Tours photo storage', 'community-tour' ),
            'test'  => array( self::class, 'run_site_health_test' ),
        );
        return $tests;
    }

    public static function run_site_health_test() {
        $problem = self::get_problem();
        return array(
            'label'       => '' === $problem
                ? __( 'Community Tours can save photos', 'community-tour' )
                : __( 'Community Tours cannot save photos', 'community-tour' ),
            'status'      => '' === $problem ? 'good' : 'critical',
            'badge'       => array(
                'label' => __( 'Community Tours', 'community-tour' ),
                'color' => 'blue',
            ),
            'description' => '' === $problem
                ? '<p>' . esc_html__( 'The private photo folder exists and WordPress can write to it.', 'community-tour' ) . '</p>'
                : $problem,
            'actions'     => '',
            'test'        => 'community_tour_photo_storage',
        );
    }

    /**
     * Describes what is wrong with the photo folder as HTML, or returns an empty string.
     */
    private static function get_problem() {
        $storage = new Community_Tour_Protected_Local_Media_Storage();
        $ready = $storage->ensure_ready();
        if ( ! is_wp_error( $ready ) ) {
            return '';
        }

        return sprintf(
            '<p>%s</p><p>%s <code>%s</code></p><p>%s</p>',
            esc_html( $ready->get_error_message() ),
            esc_html__( 'Folder:', 'community-tour' ),
            esc_html( $storage->get_root() ),
            sprintf(
                /* translators: 1: constant name, 2: file name */
                esc_html__( 'Create this folder and let the web server write to it, or set %1$s in %2$s to a writable folder outside the public website.', 'community-tour' ),
                '<code>COMMUNITY_TOUR_PRIVATE_MEDIA_DIR</code>',
                '<code>wp-config.php</code>'
            )
        );
    }
}
