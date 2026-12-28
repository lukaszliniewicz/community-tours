<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Tells administrators what stops the tours from working, before a traveller finds out.
 */
class Community_Tour_Admin_Notice_Service {
    private const SCREENS = array( 'dashboard', 'plugins', 'toplevel_page_community-tours' );

    public static function register_hooks() {
        add_action( 'admin_notices', array( self::class, 'show_notices' ) );
    }

    public static function show_notices() {
        $screen = get_current_screen();
        if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $storage = Community_Tour_Media_Storage::check_storage();
        if ( is_wp_error( $storage ) ) {
            self::show( __( 'Community Tours cannot save photos.', 'community-tour' ), $storage->get_error_message() );
        }
        if ( '' === (string) get_option( 'permalink_structure' ) ) {
            self::show(
                __( 'The tours have no addresses yet.', 'community-tour' ),
                __( 'WordPress is set to plain permalinks, such as /?p=123. Under Settings > Permalinks, choose any other kind.', 'community-tour' )
            );
        }
    }

    private static function show( $title, $text ) {
        printf( '<div class="notice notice-error"><p><strong>%s</strong></p><p>%s</p></div>', esc_html( $title ), esc_html( $text ) );
    }
}
