<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/services/class-docs-service.php';
require_once __DIR__ . '/services/class-tour-limits.php';

/**
 * Creates the database tables and brings those of an earlier version up to date.
 */
class Community_Tour_Activator {
    /** Raise this whenever schema() changes. */
    private const SCHEMA_VERSION = 3;
    private const VERSION_OPTION = 'ct_db_version';
    private const FAILURE_OPTION = 'ct_db_upgrade_failure';

    /**
     * WordPress does not run the activation hook when a plugin is updated, or on the other sites of
     * a network, so an outdated site is upgraded by the first request that reaches it.
     */
    public static function register_hooks() {
        add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 7 );
        add_action( 'admin_notices', array( __CLASS__, 'show_upgrade_failure' ) );
    }

    public static function activate() {
        self::upgrade( 10 );
        self::migrate_legacy_content();

        Community_Tour_Docs_Service::create_or_assign_docs_page();

        // Flush rewrite rules on activation to make the dynamic tour routes work
        $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
        if ( empty( $base_slug ) ) {
            $base_slug = 'tour';
        }
        add_rewrite_rule( '^' . $base_slug . '/' . Community_Tour_Docs_Service::get_help_slug() . '/?$', 'index.php?ct_tour_help=1', 'top' );
        add_rewrite_rule( '^' . $base_slug . '/([^/]+)/?$', 'index.php?ct_tour_slug=$matches[1]', 'top' );
        flush_rewrite_rules();
    }

    public static function maybe_upgrade() {
        if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::SCHEMA_VERSION ) {
            return;
        }
        $failure = get_option( self::FAILURE_OPTION );
        if ( is_array( $failure ) && $failure['retry_at'] > time() ) {
            return;
        }

        self::upgrade( 0 );
    }

    public static function show_upgrade_failure() {
        $failure = get_option( self::FAILURE_OPTION );
        if ( ! is_array( $failure ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p>%s</p><p><code>%s</code></p></div>',
            esc_html__( 'Community Tour could not finish updating its database. Nothing has been deleted and tours can still be viewed, but some changes may be refused until this is resolved. It is tried again every few minutes. Please pass this to whoever looks after the site:', 'community-tour' ),
            esc_html( $failure['message'] )
        );
    }

    /**
     * Every step only adds or widens and can be repeated, so an upgrade that is interrupted simply
     * continues on a later request. The version is stored once the tables have been checked.
     *
     * @param int $wait_seconds How long to wait if another request is already upgrading.
     */
    private static function upgrade( $wait_seconds ) {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $lock = 'community_tour_' . md5( DB_NAME . $wpdb->prefix );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, $wait_seconds ) ) ) {
            return;
        }

        $is_new_site = ! self::table_exists( $wpdb->prefix . 'ct_tours' );
        self::drop_media_foreign_keys();
        foreach ( self::schema() as $table => $definition ) {
            dbDelta( self::keep_wider_columns( $table, $definition ) );
        }
        if ( $is_new_site ) {
            self::add_foreign_keys();
        }

        $problems = self::find_problems();
        if ( empty( $problems ) ) {
            self::fill_default_settings();
            update_option( self::VERSION_OPTION, self::SCHEMA_VERSION );
            delete_option( self::FAILURE_OPTION );
        } else {
            $message = implode( '; ', $problems );
            error_log( 'Community Tour database upgrade incomplete: ' . $message );
            update_option(
                self::FAILURE_OPTION,
                array(
                    'message'  => $message,
                    'retry_at' => time() + 5 * MINUTE_IN_SECONDS,
                )
            );
        }

        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
    }

    /**
     * @return array<string, string> CREATE TABLE statements in the layout dbDelta() expects.
     */
    public static function schema() {
        global $wpdb;
        $size = array( 'Community_Tour_Tour_Limits', 'column_type' );
        $tables = array(
            'ct_tours' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                name {$size( 'ct_tours', 'name' )} NOT NULL,
                slug {$size( 'ct_tours', 'slug' )} NOT NULL,
                year {$size( 'ct_tours', 'year' )} DEFAULT NULL,
                description {$size( 'ct_tours', 'description' )},
                custom_fields {$size( 'ct_tours', 'custom_fields' )},
                bp_integration tinyint(1) DEFAULT 0,
                bp_activity_enabled tinyint(1) DEFAULT 1,
                bp_activity_main_feed_override tinyint(1) DEFAULT 0,
                bp_group_id mediumint(9),
                visibility varchar(50) DEFAULT 'public',
                allowed_editors {$size( 'ct_tours', 'allowed_editors' )},
                allowed_participants {$size( 'ct_tours', 'allowed_participants' )},
                participant_mode varchar(50) DEFAULT 'select_users',
                interaction_mode varchar(50) DEFAULT 'participants_only',
                share_token varchar(64) DEFAULT '',
                token_links_enabled tinyint(1) DEFAULT 1,
                token_link_generation_scope varchar(50) DEFAULT 'admins',
                timezone {$size( 'ct_tours', 'timezone' )} DEFAULT 'UTC',
                focus_current_stop_default tinyint(1) DEFAULT 0,
                map_tile_url {$size( 'ct_tours', 'map_tile_url' )},
                map_provider_config longtext,
                stadia_api_key varchar(255),
                google_maps_api_key varchar(255),
                map_hide_labels tinyint(1) DEFAULT 0,
                loading_bg_url {$size( 'ct_tours', 'loading_bg_url' )},
                loading_icon_url {$size( 'ct_tours', 'loading_icon_url' )} DEFAULT '',
                disable_loading_screen tinyint(1) DEFAULT 0,
                loading_min_time int(11) DEFAULT 1500,
                enabled_views {$size( 'ct_tours', 'enabled_views' )} DEFAULT 'timeline,stories,map-only',
                default_view varchar(50) DEFAULT 'timeline',
                mobile_default_view varchar(50) DEFAULT 'map-only',
                default_items_view varchar(50) DEFAULT 'all',
                available_map_layers {$size( 'ct_tours', 'available_map_layers' )} DEFAULT '',
                ack_enable tinyint(1) DEFAULT 0,
                ack_title {$size( 'ct_tours', 'ack_title' )} DEFAULT 'Please Note',
                ack_message {$size( 'ct_tours', 'ack_message' )},
                ack_button_text {$size( 'ct_tours', 'ack_button_text' )} DEFAULT 'I Understand',
                show_connecting_lines tinyint(1) DEFAULT 1,
                group_proximate_stops tinyint(1) DEFAULT 1,
                map_blur_effect tinyint(1) DEFAULT 0,
                pin_style varchar(50) DEFAULT 'circle',
                stop_type_labels {$size( 'ct_tours', 'stop_type_labels' )},
                documents {$size( 'ct_tours', 'documents' )},
                content_sections {$size( 'ct_tours', 'content_sections' )},
                route_mode varchar(50) DEFAULT 'straight',
                route_geometry longtext,
                route_distance decimal(10,2) DEFAULT 0,
                route_legs longtext,
                map_annotations longtext,
                revision bigint(20) unsigned NOT NULL DEFAULT 1,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY slug (slug(191))",
            'ct_tour_days' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL,
                day_number int(11) NOT NULL,
                date_string {$size( 'ct_tour_days', 'date_string' )},
                actual_date date DEFAULT NULL,
                title {$size( 'ct_tour_days', 'title' )},
                description {$size( 'ct_tour_days', 'description' )},
                image_url {$size( 'ct_tour_days', 'image_url' )},
                bg_color varchar(50) DEFAULT 'bg-blue-500',
                text_color varchar(50) DEFAULT 'text-blue-500',
                PRIMARY KEY  (id),
                KEY tour_day (tour_id, day_number)",
            'ct_tour_stops' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL,
                day_id mediumint(9) NOT NULL DEFAULT 0,
                sort_order int(11) NOT NULL DEFAULT 0,
                start_time {$size( 'ct_tour_stops', 'start_time' )} DEFAULT '',
                end_time {$size( 'ct_tour_stops', 'end_time' )} DEFAULT '',
                time_string {$size( 'ct_tour_stops', 'time_string' )},
                step_number int(11) NOT NULL DEFAULT 0,
                tour_date {$size( 'ct_tour_stops', 'tour_date' )},
                title {$size( 'ct_tour_stops', 'title' )} NOT NULL,
                location_name {$size( 'ct_tour_stops', 'location_name' )},
                latitude decimal(10,6),
                longitude decimal(10,6),
                bg_color varchar(50) DEFAULT 'bg-blue-500',
                text_color varchar(50) DEFAULT 'text-blue-500',
                stop_type {$size( 'ct_tour_stops', 'stop_type' )} DEFAULT 'landmark',
                transit_to_next {$size( 'ct_tour_stops', 'transit_to_next' )},
                custom_data {$size( 'ct_tour_stops', 'custom_data' )},
                description {$size( 'ct_tour_stops', 'description' )},
                image_url {$size( 'ct_tour_stops', 'image_url' )},
                media {$size( 'ct_tour_stops', 'media' )},
                gmaps_link {$size( 'ct_tour_stops', 'gmaps_link' )},
                wiki_link {$size( 'ct_tour_stops', 'wiki_link' )},
                website_link {$size( 'ct_tour_stops', 'website_link' )},
                documents {$size( 'ct_tour_stops', 'documents' )},
                content_sections {$size( 'ct_tour_stops', 'content_sections' )},
                PRIMARY KEY  (id),
                KEY tour_id (tour_id),
                KEY day_order (day_id, sort_order)",
            'ct_stories' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL DEFAULT 0,
                stop_id mediumint(9) NOT NULL DEFAULT 0,
                parent_id mediumint(9) NOT NULL DEFAULT 0,
                user_id bigint(20) unsigned NOT NULL,
                content text NOT NULL,
                photo_url varchar(1024),
                media text,
                visibility varchar(50) DEFAULT 'tour',
                lat decimal(10,6) DEFAULT NULL,
                lng decimal(10,6) DEFAULT NULL,
                rating tinyint(1) DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY tour_created (tour_id, created_at, id),
                KEY stop_created (stop_id, created_at, id),
                KEY parent_created (parent_id, created_at, id)",
            'ct_story_batch_drafts' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL,
                user_id bigint(20) unsigned NOT NULL,
                title varchar(255) DEFAULT '',
                state longtext,
                media_ids text,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY tour_user (tour_id, user_id),
                KEY updated_at (updated_at)",
            'ct_route_legs' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL,
                origin_stop_id mediumint(9) NOT NULL,
                destination_stop_id mediumint(9) NOT NULL,
                mode varchar(50) DEFAULT 'straight',
                distance decimal(10,2) DEFAULT 0,
                geometry longtext,
                PRIMARY KEY  (id),
                UNIQUE KEY origin_dest (origin_stop_id, destination_stop_id),
                KEY tour_id (tour_id)",
            'ct_media' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL DEFAULT 0,
                file_name varchar(255) NOT NULL,
                file_url varchar(1024) NOT NULL,
                mime_type varchar(50) NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                source varchar(50) DEFAULT 'local',
                attribution text,
                metadata longtext,
                file_size bigint(20) unsigned NOT NULL DEFAULT 0,
                is_protected tinyint(1) DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY media_user (user_id),
                KEY media_tour (tour_id)",
            'ct_upload_reservations' => "
                reservation_key char(64) NOT NULL,
                upload_id varchar(64) NOT NULL,
                user_id bigint(20) unsigned NOT NULL,
                tour_id mediumint(9) unsigned NOT NULL DEFAULT 0,
                file_name varchar(255) NOT NULL,
                expected_bytes bigint(20) unsigned NOT NULL,
                received_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
                expires_at bigint(20) unsigned NOT NULL,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (reservation_key),
                KEY reservation_user (user_id, expires_at),
                KEY reservation_tour (tour_id, expires_at),
                KEY reservation_expiry (expires_at)",
            'ct_push_subscriptions' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                endpoint text NOT NULL,
                keys_p256dh varchar(255) NOT NULL,
                keys_auth varchar(255) NOT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id)",
            'ct_story_likes' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                story_id mediumint(9) NOT NULL,
                user_id bigint(20) unsigned NOT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY story_user (story_id, user_id)",
            'ct_story_reports' => "
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                story_id mediumint(9) NOT NULL,
                tour_id mediumint(9) NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                reason text NOT NULL,
                announced tinyint(1) NOT NULL DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY reported_story (story_id),
                KEY reported_tour (tour_id)",
            'ct_announcements' => "
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                tour_id mediumint(9) NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                message text NOT NULL,
                audience varchar(20) NOT NULL DEFAULT 'participants',
                pinned_until datetime DEFAULT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY announced_tour (tour_id)",
            'ct_docs' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                scope varchar(20) NOT NULL DEFAULT 'global',
                tour_id mediumint(9) NOT NULL DEFAULT 0,
                markdown longtext,
                updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY scope_tour (scope, tour_id)",
            'ct_docs_media' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                scope varchar(20) NOT NULL DEFAULT 'global',
                tour_id mediumint(9) NOT NULL DEFAULT 0,
                placeholder_id varchar(191) NOT NULL,
                file_name varchar(255) DEFAULT '',
                file_url varchar(1024) DEFAULT '',
                storage_key varchar(1024) DEFAULT '',
                file_size bigint(20) unsigned NOT NULL DEFAULT 0,
                mime_type varchar(100) DEFAULT '',
                alt_text varchar(255) DEFAULT '',
                caption text,
                poster_url varchar(1024) DEFAULT '',
                annotations longtext,
                derivative_status varchar(20) DEFAULT '',
                derivative_error text,
                derivative_registry longtext,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY scope_tour_placeholder (scope, tour_id, placeholder_id)",
            'ct_user_notification_settings' => "
                user_id bigint(20) unsigned NOT NULL,
                notify_new_story tinyint(1) DEFAULT 1,
                notify_mentions tinyint(1) DEFAULT 1,
                notify_likes tinyint(1) DEFAULT 1,
                notify_announcements tinyint(1) DEFAULT 1,
                PRIMARY KEY  (user_id)",
            'ct_new_story_email_batches' => "
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                recipient_id bigint(20) unsigned NOT NULL,
                tour_id mediumint(9) NOT NULL,
                story_ids longtext NOT NULL,
                send_after datetime NOT NULL,
                sent_at datetime DEFAULT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY recipient_tour_pending (recipient_id, tour_id, sent_at),
                KEY send_after (send_after)",
            'ct_story_notification_jobs' => "
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                story_id mediumint(9) NOT NULL,
                actor_id bigint(20) unsigned NOT NULL,
                recipient_ids longtext NOT NULL,
                cursor_position int(10) unsigned NOT NULL DEFAULT 0,
                available_at datetime NOT NULL,
                locked_until datetime DEFAULT NULL,
                completed_at datetime DEFAULT NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY story_job (story_id),
                KEY pending_jobs (completed_at, available_at)",
            'ct_rate_limits' => "
                rate_key char(64) NOT NULL,
                request_count bigint(20) unsigned NOT NULL DEFAULT 0,
                window_end bigint(20) unsigned NOT NULL,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (rate_key),
                KEY window_end (window_end)",
            'ct_tour_bookmarks' => "
                id mediumint(9) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                tour_id mediumint(9) NOT NULL,
                stop_id mediumint(9) DEFAULT NULL,
                lat decimal(10,6) DEFAULT NULL,
                lng decimal(10,6) DEFAULT NULL,
                title varchar(255) DEFAULT '',
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY user_tour (user_id, tour_id)",
        );

        $statements = array();
        foreach ( $tables as $table => $columns ) {
            $statements[ $table ] = "CREATE TABLE {$wpdb->prefix}{$table} ({$columns}\n) {$wpdb->get_charset_collate()};";
        }

        return $statements;
    }

    private static function table_exists( $table ) {
        global $wpdb;

        return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    }

    /**
     * Uploads that are not attached to a tour have tour_id 0. Fresh installs of 1.2.3 and earlier
     * had a foreign key that refused them; deleting a tour removes its media rows explicitly.
     */
    private static function drop_media_foreign_keys() {
        global $wpdb;
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
                $wpdb->prefix . 'ct_media'
            )
        );
        foreach ( $names as $name ) {
            $wpdb->query( $wpdb->prepare( "ALTER TABLE {$wpdb->prefix}ct_media DROP FOREIGN KEY %i", $name ) );
        }
    }

    /**
     * dbDelta() makes a VARCHAR column match its definition even when that narrows it and cuts the
     * text inside, so a column that is already wider keeps its type.
     */
    private static function keep_wider_columns( $table, $definition ) {
        foreach ( self::existing_columns( $table ) as $column => $type ) {
            $definition = preg_replace_callback(
                '/^(\s*' . preg_quote( $column, '/' ) . ' )(varchar\(\d+\))(.*)$/m',
                static function ( $line ) use ( $type ) {
                    if ( self::text_capacity( $type ) <= self::text_capacity( $line[2] ) ) {
                        return $line[0];
                    }
                    $rest = str_contains( $type, 'text' ) ? preg_replace( "/ DEFAULT '[^']*'/", '', $line[3] ) : $line[3];
                    return $line[1] . $type . $rest;
                },
                $definition
            );
        }

        return $definition;
    }

    /**
     * @return array<string, string> Column types by name; empty when the table does not exist.
     */
    private static function existing_columns( $table ) {
        global $wpdb;
        if ( ! self::table_exists( $wpdb->prefix . $table ) ) {
            return array();
        }

        return array_column( $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}{$table}", ARRAY_A ), 'Type', 'Field' );
    }

    /**
     * How many characters a text column holds, at four bytes each; 0 for other types.
     */
    private static function text_capacity( $type ) {
        if ( preg_match( '/^varchar\((\d+)\)/i', $type, $matches ) ) {
            return (int) $matches[1];
        }
        $bytes = array( 'tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295 );

        return intdiv( $bytes[ strtolower( $type ) ] ?? 0, 4 );
    }

    /**
     * @return string[] What still differs from schema() in a way that would make saving fail.
     */
    private static function find_problems() {
        global $wpdb;
        $problems = array();
        foreach ( self::schema() as $table => $definition ) {
            $existing = self::existing_columns( $table );
            if ( empty( $existing ) ) {
                $problems[] = "table {$wpdb->prefix}{$table} is missing";
                continue;
            }
            preg_match_all( '/^\s+([a-z][a-z0-9_]*) ((?:varchar\(\d+\)|[a-z]+))/m', $definition, $columns, PREG_SET_ORDER );
            foreach ( $columns as list( , $column, $type ) ) {
                if ( ! isset( $existing[ $column ] ) ) {
                    $problems[] = "column {$column} is missing from {$wpdb->prefix}{$table}";
                } elseif ( self::text_capacity( $existing[ $column ] ) < self::text_capacity( $type ) ) {
                    $problems[] = "column {$column} of {$wpdb->prefix}{$table} is still {$existing[ $column ]} instead of {$type}";
                }
            }
        }

        return $problems;
    }

    /**
     * A safety net for new sites only. Deleting code never relies on it, and adding constraints to a
     * site that has been in use fails on any row that already breaks them.
     */
    private static function add_foreign_keys() {
        global $wpdb;
        $keys = array(
            array( 'ct_tour_days', 'fk_ct_tour_days_tour_id', 'tour_id', 'ct_tours' ),
            array( 'ct_tour_stops', 'fk_ct_tour_stops_tour_id', 'tour_id', 'ct_tours' ),
            array( 'ct_tour_stops', 'fk_ct_tour_stops_day_id', 'day_id', 'ct_tour_days' ),
            array( 'ct_stories', 'fk_ct_stories_tour_id', 'tour_id', 'ct_tours' ),
            array( 'ct_route_legs', 'fk_ct_route_legs_orig', 'origin_stop_id', 'ct_tour_stops' ),
            array( 'ct_route_legs', 'fk_ct_route_legs_dest', 'destination_stop_id', 'ct_tour_stops' ),
        );
        $suppressed = $wpdb->suppress_errors( true );
        foreach ( $keys as list( $table, $name, $column, $parent ) ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}{$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$column}) REFERENCES {$wpdb->prefix}{$parent}(id) ON DELETE CASCADE" );
        }
        $wpdb->suppress_errors( $suppressed );
    }

    private static function fill_default_settings() {
        global $wpdb;
        $timezone = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : get_option( 'timezone_string' );
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}ct_tours SET timezone = %s WHERE timezone IS NULL OR timezone = ''", $timezone ?: 'UTC' ) );
        $wpdb->query( "UPDATE {$wpdb->prefix}ct_tours SET mobile_default_view = 'map-only' WHERE mobile_default_view IS NULL OR mobile_default_view = ''" );

        if ( false === get_option( 'ct_new_story_email_digest_delay_minutes', false ) ) {
            update_option( 'ct_new_story_email_digest_delay_minutes', 60 );
        }
        if ( ! wp_next_scheduled( 'community_tour_cleanup_cron' ) ) {
            wp_schedule_event( time(), 'daily', 'community_tour_cleanup_cron' );
        }
    }

    /**
     * Moves content saved by early versions into the tables that replaced it.
     */
    private static function migrate_legacy_content() {
        global $wpdb;
        self::migrate_to_days_hierarchy();
        self::migrate_route_legs();
        $wpdb->query( "UPDATE {$wpdb->prefix}ct_tour_stops SET stop_type = 'landmark' WHERE stop_type = 'attraction'" );
    }

    private static function migrate_route_legs() {
        global $wpdb;
        $tours = $wpdb->get_results( "SELECT id, route_legs FROM {$wpdb->prefix}ct_tours WHERE route_legs IS NOT NULL AND route_legs != '' AND route_legs != '{}'" );
        foreach ( $tours as $tour ) {
            $legs = json_decode( $tour->route_legs, true );
            $migrated = is_array( $legs );
            foreach ( (array) $legs as $key => $leg ) {
                if ( ! preg_match( '/^(\d+)_(\d+)$/', (string) $key, $stops ) ) {
                    continue;
                }
                $geometry = $leg['geometry'] ?? '';
                $inserted = $wpdb->query(
                    $wpdb->prepare(
                        "INSERT IGNORE INTO {$wpdb->prefix}ct_route_legs (tour_id, origin_stop_id, destination_stop_id, mode, distance, geometry) VALUES (%d, %d, %d, %s, %f, %s)",
                        $tour->id,
                        $stops[1],
                        $stops[2],
                        $leg['mode'] ?? 'straight',
                        $leg['distance'] ?? 0,
                        is_array( $geometry ) ? wp_json_encode( $geometry ) : $geometry
                    )
                );
                $migrated = $migrated && false !== $inserted;
            }
            if ( $migrated ) {
                $wpdb->update( "{$wpdb->prefix}ct_tours", array( 'route_legs' => '{}' ), array( 'id' => $tour->id ) );
            }
        }
    }

    private static function migrate_to_days_hierarchy() {
        global $wpdb;
        $days_table = $wpdb->prefix . 'ct_tour_days';
        $stops_table = $wpdb->prefix . 'ct_tour_stops';

        // Check if migration is needed (are there stops with day_id = 0?)
        $unmigrated_stops = $wpdb->get_results( "SELECT * FROM $stops_table WHERE day_id = 0 ORDER BY tour_id ASC, step_number ASC" );
        
        if ( empty( $unmigrated_stops ) ) {
            return;
        }

        $current_tour_id = 0;
        $day_map = array(); // Maps tour_date to day_id for the current tour
        $day_counter = 1;
        $stop_counter = 1;

        foreach ( $unmigrated_stops as $stop ) {
            if ( $stop->tour_id != $current_tour_id ) {
                $current_tour_id = $stop->tour_id;
                $day_map = array();
                $day_counter = 1;
            }

            $date_string = !empty($stop->tour_date) ? $stop->tour_date : 'Day ' . $day_counter;

            if ( ! isset( $day_map[ $date_string ] ) ) {
                // Create a new Day
                $wpdb->insert( $days_table, array(
                    'tour_id'     => $current_tour_id,
                    'day_number'  => $day_counter,
                    'date_string' => $date_string,
                    'title'       => $date_string, // Default title
                    'image_url'   => $stop->image_url // Inherit first stop's image
                ) );
                $day_map[ $date_string ] = $wpdb->insert_id;
                $day_counter++;
                $stop_counter = 1; // Reset stop counter for the new day
            }

            $day_id = $day_map[ $date_string ];

            // Update the stop with the new day_id and sort_order
            $wpdb->update( 
                $stops_table, 
                array( 
                    'day_id'     => $day_id,
                    'sort_order' => $stop_counter
                ), 
                array( 'id' => $stop->id ) 
            );

            $stop_counter++;
        }
    }
}
