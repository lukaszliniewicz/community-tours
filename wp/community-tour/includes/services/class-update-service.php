<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * New versions come from the releases on GitHub. WordPress asks here because of the "Update URI" in
 * the header of the plugin, as often as it looks for other updates, and does the rest itself.
 */
class Community_Tour_Update_Service {
    private const REPOSITORY = 'https://github.com/lukaszliniewicz/community-tours';
    private const SLUG = 'community-tour';

    public static function register_hooks() {
        add_filter( 'update_plugins_github.com', array( self::class, 'find_update' ), 10, 3 );
        add_filter( 'plugins_api', array( self::class, 'describe' ), 10, 3 );
    }

    public static function find_update( $update, $plugin, $file ) {
        if ( self::SLUG . '.php' !== basename( $file ) || self::REPOSITORY !== untrailingslashit( $plugin['UpdateURI'] ?? '' ) ) {
            return $update;
        }
        return self::get_latest() ?: $update;
    }

    /** The window that "View details" opens in the list of plugins. */
    public static function describe( $answer, $action, $arguments ) {
        if ( 'plugin_information' !== $action || self::SLUG !== ( $arguments->slug ?? '' ) ) {
            return $answer;
        }
        $latest = self::get_latest();
        if ( ! $latest ) {
            return $answer;
        }
        $news = sprintf(
            /* translators: %s: web address */
            __( 'What is new in each version is written in <a href="%s" target="_blank">the list of releases</a>.', 'community-tour' ),
            esc_url( self::REPOSITORY . '/releases' )
        );
        return (object) ( array(
            'name'          => 'Community Tours',
            'homepage'      => self::REPOSITORY,
            'download_link' => $latest['package'],
            'sections'      => array( 'changelog' => "<p>{$news}</p>" ),
        ) + $latest );
    }

    /** @return array|null What the newest release says about itself. */
    private static function get_latest() {
        $response = wp_safe_remote_get(
            self::REPOSITORY . '/releases/latest/download/update.json',
            // The usual name would tell GitHub the address of this website.
            array( 'timeout' => 10, 'user-agent' => 'Community Tours' )
        );
        $latest = 200 === wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
        $version = is_array( $latest ) ? (string) ( $latest['version'] ?? '' ) : '';
        if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
            return null;
        }
        return array(
            'slug'         => self::SLUG,
            'version'      => $version,
            'url'          => self::REPOSITORY,
            'package'      => self::REPOSITORY . "/releases/download/v{$version}/community-tour-{$version}.zip",
            'requires'     => sanitize_text_field( $latest['requires'] ?? '' ),
            'requires_php' => sanitize_text_field( $latest['requires_php'] ?? '' ),
            'tested'       => sanitize_text_field( $latest['tested'] ?? '' ),
        );
    }
}
