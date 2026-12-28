<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * What the tours are called and look like on a phone's home screen. Until somebody decides, they
 * take the name and icon of the website.
 */
final class Community_Tour_App_Identity_Service {
    public static function name() {
        $site_name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
        /* translators: %s: name of the website */
        $default = '' === $site_name ? self::default_short_name() : sprintf( __( '%s tours', 'community-tour' ), $site_name );

        return (string) get_option( 'ct_pwa_app_name' ) ?: $default;
    }

    public static function short_name() {
        return (string) get_option( 'ct_pwa_short_name' ) ?: self::default_short_name();
    }

    private static function default_short_name() {
        return __( 'Tours', 'community-tour' );
    }

    public static function icon_url() {
        return (string) get_option( 'ct_pwa_icon_url' ) ?: get_site_icon_url( 512 ) ?: plugins_url( 'assets/app-icon.png', dirname( __DIR__, 2 ) . '/community-tour.php' );
    }
}
