<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Takes everything the plugin has stored off the website, but only if an administrator chose so in
 * the settings. Otherwise the tours stay, and are there again when the plugin comes back.
 */
class Community_Tour_Uninstaller {
    public const DELETE_DATA_OPTION = 'ct_delete_data';

    /** By name, because other plugins have options that begin with "ct_" too. */
    private const OPTIONS = array(
        'ct_db_upgrade_failure',
        'ct_db_version',
        'ct_directory_page_id',
        'ct_directory_visibility',
        'ct_docs_heading',
        'ct_docs_intro',
        'ct_docs_page_id',
        'ct_google_maps_api_key',
        'ct_google_maps_browser_api_key',
        'ct_google_maps_map_id',
        'ct_google_maps_server_api_key',
        'ct_help_route_version',
        'ct_mcp_access',
        'ct_mcp_enable',
        'ct_media_cleanup_cursor',
        'ct_new_story_email_digest_delay_minutes',
        'ct_openverse_client_id',
        'ct_openverse_client_secret',
        'ct_pwa_app_name',
        'ct_pwa_bg_color',
        'ct_pwa_enable',
        'ct_pwa_icon_url',
        'ct_pwa_short_name',
        'ct_pwa_theme_color',
        'ct_stadia_api_key',
        'ct_stadia_browser_api_key',
        'ct_stadia_server_api_key',
        'ct_tour_base_slug',
        'ct_vapid_private_key',
        'ct_vapid_public_key',
    );

    /** Options whose names begin like this belong to nobody else. */
    private const OPTION_PREFIXES = array( 'community_tour_', 'ct_notify_job_', 'ct_notify_lock_' );

    public static function run() {
        if ( ! is_multisite() ) {
            self::remove_data_if_chosen();
            return;
        }
        foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
            switch_to_blog( $site_id );
            self::remove_data_if_chosen();
            restore_current_blog();
        }
    }

    private static function remove_data_if_chosen() {
        if ( ! get_option( self::DELETE_DATA_OPTION ) ) {
            return;
        }
        ignore_user_abort( true );
        if ( function_exists( 'set_time_limit' ) ) {
            set_time_limit( 0 );
        }

        self::remove_files_and_tours();
        ( new Community_Tour_Tour_Participant_Service() )->set_tour_creators( array() );
        self::remove_empty_folders();
        self::remove_tables();
        self::remove_options();
    }

    /** Each file is deleted by its record, because another website may keep its photos in the same folder. */
    private static function remove_files_and_tours() {
        global $wpdb;
        $tours = new Community_Tour_Tour_Service();
        foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}ct_tours" ) as $tour_id ) {
            $tours->delete_tour( $tour_id );
        }
        $help = new Community_Tour_Docs_Service();
        foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}ct_docs_media" ) as $media_id ) {
            $help->delete_media( $media_id );
        }
        // What was uploaded and never used.
        foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}ct_media", ARRAY_A ) as $row ) {
            Community_Tour_Media_Storage::delete_row_files( $row );
        }
    }

    private static function remove_empty_folders() {
        $fallback = Community_Tour_Protected_Local_Media_Storage::fallback();
        if ( ! empty( $fallback['path'] ) ) {
            // They kept the web server out of a folder that only this website has used.
            foreach ( array( '.htaccess', 'web.config', 'index.php' ) as $guard ) {
                if ( is_file( "{$fallback['path']}/{$guard}" ) ) {
                    unlink( "{$fallback['path']}/{$guard}" );
                }
            }
        }

        $roots = Community_Tour_Protected_Local_Media_Storage::known_roots();
        $roots[] = wp_upload_dir()['basedir'] . '/community-tour';
        foreach ( array_filter( $roots, 'is_dir' ) as $root ) {
            $folders = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::CHILD_FIRST,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ( $folders as $folder ) {
                if ( $folder->isDir() && ! $folder->isLink() ) {
                    self::remove_folder_if_empty( $folder->getPathname() );
                }
            }
            self::remove_folder_if_empty( $root );
        }
    }

    private static function remove_folder_if_empty( $folder ) {
        if ( array( '.', '..' ) === @scandir( $folder ) ) {
            @rmdir( $folder );
        }
    }

    private static function remove_tables() {
        global $wpdb;
        // Older installs have foreign keys between the tables.
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
        foreach ( array_keys( Community_Tour_Activator::schema() ) as $table ) {
            $wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}{$table}`" );
        }
        $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
    }

    private static function remove_options() {
        global $wpdb;
        $names = self::OPTIONS;
        foreach ( self::OPTION_PREFIXES as $prefix ) {
            $found = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
            $names = array_merge( $names, $found );
        }
        // Last, so that a removal that was cut short is finished when the plugin is deleted again.
        $names[] = self::DELETE_DATA_OPTION;
        array_map( 'delete_option', $names );
    }
}
