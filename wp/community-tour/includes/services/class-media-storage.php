<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-signed-media-url-service.php';
require_once __DIR__ . '/class-media-url-service.php';
require_once __DIR__ . '/class-media-queue-store.php';

interface Community_Tour_Media_Storage_Driver {
    public function store( $source_path, $key, $move = true );
    public function resolve( $key );
    public function delete( $key );
}

class Community_Tour_Protected_Local_Media_Storage implements Community_Tour_Media_Storage_Driver {
    const FALLBACK_OPTION = 'community_tour_private_media_fallback';

    private $root;

    public function __construct() {
        $this->root = self::resolve_root();
    }

    public static function resolve_root() {
        $default = self::default_root();
        $root = self::configured_root();
        if ( $root === $default && ! ( @is_dir( $default ) && is_writable( $default ) ) ) {
            $fallback = self::fallback();
            return $fallback['path'] ?? $default;
        }
        return $root;
    }

    /**
     * Two levels above WordPress, because the immediate parent may be the web
     * document root when WordPress itself is installed in a subdirectory.
     */
    private static function default_root() {
        $wordpress_root = rtrim( wp_normalize_path( ABSPATH ), "/\\" );
        return wp_normalize_path( rtrim( dirname( dirname( $wordpress_root ) ), "/\\" ) . '/community-tour-private' );
    }

    private static function configured_root() {
        if ( defined( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR' ) ) {
            $configured = (string) COMMUNITY_TOUR_PRIVATE_MEDIA_DIR;
        } else {
            $configured = (string) getenv( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR' );
        }
        $root = apply_filters( 'community_tour_private_media_root', $configured ?: self::default_root() );
        return wp_normalize_path( rtrim( (string) $root, "/\\" ) );
    }

    /**
     * The folder chosen when the default one could not be used.
     *
     * @return array Empty, or array( 'path', 'reachable' ), where 'reachable'
     *               is true, false, or null when it could not be tested.
     */
    public static function fallback() {
        $fallback = function_exists( 'get_option' ) ? get_option( self::FALLBACK_OPTION, array() ) : array();
        return is_array( $fallback ) && ! empty( $fallback['path'] ) ? $fallback : array();
    }

    public function get_root() {
        return $this->root;
    }

    /**
     * Files stay where they were saved when the folder in use changes, so they
     * are looked up in every folder that has been in use.
     */
    public static function known_roots() {
        $fallback = self::fallback();
        return array_unique( array_filter( array( self::resolve_root(), self::configured_root(), $fallback['path'] ?? '' ) ) );
    }

    /**
     * @return true|WP_Error The error names the folder and says what to do.
     */
    public function ensure_ready() {
        if ( ! preg_match( '#^(?:[A-Za-z]:/|/)#', $this->root ) || preg_match( '#(^|/)\.\.?(/|$)#', $this->root ) ) {
            return self::root_error( 'private_media_root_invalid', $this->root, 'incomplete' );
        }

        $fallback = self::fallback();
        $is_fallback = $this->root === ( $fallback['path'] ?? '' );
        if ( $is_fallback ? ! empty( $fallback['reachable'] ) : self::is_inside_web_root( $this->root ) ) {
            return self::root_error( 'private_media_root_public', $this->root, 'public' );
        }

        if ( ! @is_dir( $this->root ) && ! @wp_mkdir_p( $this->root ) ) {
            if ( $this->root === self::default_root() && true === $this->use_fallback() ) {
                return true;
            }
            return self::root_error( 'private_media_root_unwritable', $this->root, 'missing' );
        }

        $real_root = realpath( $this->root );
        if ( ! $real_root || ! is_writable( $real_root ) ) {
            // For example made by a command that ran as another user of the server.
            if ( $this->root === self::default_root() && true === $this->use_fallback() ) {
                return true;
            }
            return self::root_error( 'private_media_root_unwritable', $this->root, 'unwritable' );
        }
        if ( ! $is_fallback && self::is_inside_web_root( $real_root ) ) {
            return self::root_error( 'private_media_root_public', $this->root, 'public' );
        }

        return true;
    }

    private static function root_error( $code, $root, $problem ) {
        switch ( $problem ) {
            case 'incomplete':
                /* translators: %s: folder path */
                $what = __( 'Community Tours keeps photos in a private folder, but the folder %s is not a complete path.', 'community-tour' );
                break;
            case 'public':
                /* translators: %s: folder path */
                $what = __( 'Community Tours keeps photos in a private folder, but the folder %s can be opened from the web.', 'community-tour' );
                break;
            case 'missing':
                /* translators: %s: folder path */
                $what = __( 'Community Tours keeps photos in a private folder, but the folder %s does not exist and could not be created.', 'community-tour' );
                break;
            default:
                /* translators: %s: folder path */
                $what = __( 'Community Tours keeps photos in a private folder, but the folder %s cannot be written to.', 'community-tour' );
        }
        /* translators: %s: a line of PHP code */
        $advice = __( 'Create a folder outside the public website that WordPress can write to, then add this line to wp-config.php with its path: %s', 'community-tour' );

        return new WP_Error(
            $code,
            sprintf( $what, $root ) . ' ' . sprintf( $advice, "define( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR', '/path/to/folder' );" ),
            array( 'status' => 507, 'path' => $root )
        );
    }

    /**
     * Whether files at a path could have a web address. The folder above
     * WordPress is only outside the website when WordPress is its front page.
     */
    private static function is_inside_web_root( $path ) {
        $path = trailingslashit( wp_normalize_path( $path ) );
        $wordpress_root = rtrim( wp_normalize_path( ABSPATH ), '/' );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a folder that is only compared; cleaning could change its name
        $document_root = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) : '';
        foreach ( array( $wordpress_root, realpath( $wordpress_root ), $document_root, $document_root ? realpath( $document_root ) : '' ) as $root ) {
            if ( $root && 0 === strpos( $path, trailingslashit( wp_normalize_path( $root ) ) ) ) {
                return true;
            }
        }

        foreach ( array( $wordpress_root, realpath( $wordpress_root ) ) as $root ) {
            if ( $root && 0 === strpos( $path, trailingslashit( dirname( wp_normalize_path( $root ) ) ) ) ) {
                return (bool) preg_match( '#/(?:public_html|htdocs|httpdocs|wwwroot)/#i', $path )
                    || '' !== trim( (string) wp_parse_url( site_url(), PHP_URL_PATH ), '/' );
            }
        }
        return false;
    }

    /**
     * Choose another folder when the default one cannot be used, which is
     * usual on shared hosting. Never done once protected files exist: then the
     * default folder fails for another reason, and they must be found.
     */
    private function use_fallback() {
        // Two uploads at once must agree on the same folder.
        return Community_Tour_Media_Queue_Store::with_lock(
            Community_Tour_Media_Queue_Store::worker_lock_name( self::FALLBACK_OPTION ),
            10,
            function() {
                $fallback = Community_Tour_Media_Queue_Store::get( self::FALLBACK_OPTION );
                if ( empty( $fallback['path'] ) ) {
                    $fallback = self::create_fallback();
                    if ( empty( $fallback ) ) {
                        return false;
                    }
                    update_option( self::FALLBACK_OPTION, $fallback, false );
                }
                $this->root = $fallback['path'];
                return true;
            }
        );
    }

    private static function create_fallback() {
        global $wpdb;
        $stored = $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}ct_media WHERE metadata LIKE '%protected\\_local%' LIMIT 1" );
        if ( null !== $stored || '' !== $wpdb->last_error || get_transient( self::FALLBACK_OPTION . '_refused' ) ) {
            return array();
        }

        $name = '/community-tour-private-' . bin2hex( random_bytes( 8 ) );
        $beside = wp_normalize_path( rtrim( dirname( rtrim( ABSPATH, "/\\" ) ), "/\\" ) . $name );
        if ( ! self::is_inside_web_root( $beside ) && @wp_mkdir_p( $beside ) && is_writable( $beside ) ) {
            return array( 'path' => $beside, 'reachable' => false );
        }

        $uploads = wp_upload_dir();
        $inside = wp_normalize_path( $uploads['basedir'] . $name );
        if ( ! empty( $uploads['error'] ) || ! @wp_mkdir_p( $inside ) ) {
            return array();
        }
        file_put_contents( $inside . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
        file_put_contents( $inside . '/web.config', '<?xml version="1.0"?><configuration><system.webServer><security><authorization><remove users="*" roles="" verbs="" /><add accessType="Deny" users="*" /></authorization></security></system.webServer></configuration>' );
        file_put_contents( $inside . '/index.php', '<?php // Silence is golden.' );
        $reachable = self::is_reachable_from_web( $inside, $uploads['baseurl'] . $name );
        if ( true === $reachable ) {
            array_map( 'unlink', array( $inside . '/.htaccess', $inside . '/web.config', $inside . '/index.php' ) );
            rmdir( $inside );
            set_transient( self::FALLBACK_OPTION . '_refused', 1, HOUR_IN_SECONDS );
            return array();
        }
        return array( 'path' => $inside, 'reachable' => $reachable );
    }

    /**
     * Ask the web server for a file in the folder.
     *
     * @return bool|null Null when this site could not reach itself.
     */
    private static function is_reachable_from_web( $directory, $url ) {
        $token = bin2hex( random_bytes( 16 ) );
        $file = '/check-' . $token . '.txt';
        if ( false === file_put_contents( $directory . $file, $token ) ) {
            return null;
        }
        $response = wp_remote_get( $url . $file, array( 'timeout' => 5, 'redirection' => 2 ) );
        unlink( $directory . $file );
        return is_wp_error( $response ) ? null : false !== strpos( wp_remote_retrieve_body( $response ), $token );
    }

    /**
     * Test again whether a fallback folder inside uploads stays closed, for
     * example after a move to another web server.
     */
    public static function recheck_fallback() {
        $fallback = self::fallback();
        $uploads = wp_upload_dir();
        $basedir = wp_normalize_path( $uploads['basedir'] );
        if ( self::resolve_root() === ( $fallback['path'] ?? '' ) && 0 === strpos( $fallback['path'], $basedir . '/' ) ) {
            $fallback['reachable'] = self::is_reachable_from_web(
                $fallback['path'],
                $uploads['baseurl'] . substr( $fallback['path'], strlen( $basedir ) )
            );
            update_option( self::FALLBACK_OPTION, $fallback, false );
        }
        return $fallback;
    }

    /**
     * Create an empty folder that belongs to one upload, so that nothing else
     * can ever have a file of the same name.
     *
     * @return string|WP_Error Its key.
     */
    public function create_directory( $parent ) {
        $ready = $this->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        $key = $this->normalize_key( $parent ) . '/' . bin2hex( random_bytes( 16 ) );
        if ( ! wp_mkdir_p( dirname( $this->root . '/' . $key ) ) || ! mkdir( $this->root . '/' . $key ) ) {
            return new WP_Error( 'private_media_directory_failed', __( 'The photo could not be saved, because no folder could be created for it.', 'community-tour' ), array( 'status' => 507 ) );
        }
        return $key;
    }

    public function store( $source_path, $key, $move = true ) {
        $ready = $this->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }

        $key = $this->normalize_key( $key );
        if ( '' === $key || ! file_exists( $source_path ) || ! is_file( $source_path ) ) {
            return new WP_Error( 'private_media_invalid_source', __( 'The protected media source or destination is invalid.', 'community-tour' ) );
        }

        $target = $this->root . '/' . $key;
        if ( ! file_exists( dirname( $target ) ) && ! wp_mkdir_p( dirname( $target ) ) ) {
            return new WP_Error( 'private_media_directory_failed', __( 'The protected media directory could not be created.', 'community-tour' ) );
        }

        if ( wp_normalize_path( $source_path ) === wp_normalize_path( $target ) ) {
            return array( 'key' => $key, 'path' => $target, 'checksum' => hash_file( 'sha256', $target ) );
        }

        $copied = $move ? @rename( $source_path, $target ) : false;
        if ( ! $copied ) {
            $copied = @copy( $source_path, $target );
            if ( $copied && $move ) {
                @unlink( $source_path );
            }
        }
        if ( ! $copied || ! file_exists( $target ) ) {
            return new WP_Error( 'private_media_store_failed', __( 'The media file could not be stored in protected storage.', 'community-tour' ), array( 'status' => 507 ) );
        }

        return array( 'key' => $key, 'path' => wp_normalize_path( $target ), 'checksum' => hash_file( 'sha256', $target ) );
    }

    public function resolve( $key ) {
        $key = $this->normalize_key( $key );
        if ( '' === $key ) {
            return new WP_Error( 'private_media_invalid_key', __( 'The protected media key is invalid.', 'community-tour' ) );
        }

        foreach ( self::known_roots() as $root ) {
            $real_root = realpath( $root );
            $real_candidate = $real_root ? realpath( $root . '/' . $key ) : false;
            if (
                $real_candidate
                && is_file( $real_candidate )
                && 0 === strpos( wp_normalize_path( $real_candidate ), trailingslashit( wp_normalize_path( $real_root ) ) )
            ) {
                return wp_normalize_path( $real_candidate );
            }
        }
        return new WP_Error( 'private_media_missing', __( 'The protected media file is missing.', 'community-tour' ), array( 'status' => 404 ) );
    }

    public function delete( $key ) {
        $path = $this->resolve( $key );
        return ! is_wp_error( $path ) && @unlink( $path );
    }

    public function key_for_path( $path ) {
        $path = wp_normalize_path( $path );
        $root = trailingslashit( $this->root );
        return 0 === strpos( $path, $root ) ? ltrim( substr( $path, strlen( $root ) ), '/' ) : '';
    }

    private function normalize_key( $key ) {
        $key = ltrim( str_replace( '\\', '/', (string) $key ), '/' );
        if ( '' === $key || preg_match( '#(^|/)\.\.(?:/|$)#', $key ) ) {
            return '';
        }

        return implode( '/', array_map( 'sanitize_file_name', array_filter( explode( '/', $key ), static fn( $part ) => '' !== $part ) ) );
    }
}

class Community_Tour_Media_Storage {
    const PRIVACY_MIGRATION_HOOK = 'community_tour_migrate_media_to_protected_storage';
    const PRIVACY_MIGRATION_STATE_OPTION = 'community_tour_media_privacy_migration';
    const PRIVACY_MIGRATION_VERSION = '2026-07-30-v1';

    public static function register_hooks() {
        add_action( 'init', array( __CLASS__, 'maybe_schedule_privacy_migration' ), 20 );
        add_action( self::PRIVACY_MIGRATION_HOOK, array( __CLASS__, 'process_privacy_migration_batch' ) );
        add_filter( 'site_status_tests', array( __CLASS__, 'add_site_health_test' ) );
    }

    /**
     * Whether photos can be saved. Cheap enough for an admin page.
     *
     * @return true|WP_Error The message names the folder and the remedy; the
     *                       folder alone is in the error data as 'path'.
     */
    public static function check_storage() {
        return ( new Community_Tour_Protected_Local_Media_Storage() )->ensure_ready();
    }

    public static function add_site_health_test( $tests ) {
        $tests['direct']['community_tour_media_storage'] = array(
            'label' => __( 'Community Tours photo folder', 'community-tour' ),
            'test'  => array( __CLASS__, 'site_health_test' ),
        );
        return $tests;
    }

    public static function site_health_test() {
        $ready = self::check_storage();
        $fallback = Community_Tour_Protected_Local_Media_Storage::recheck_fallback();
        if ( true === $ready ) {
            $ready = self::check_storage();
        }
        $root = ( new Community_Tour_Protected_Local_Media_Storage() )->get_root();

        $status = 'good';
        $label = __( 'Community Tours can save photos in a private folder', 'community-tour' );
        /* translators: %s: folder path */
        $description = sprintf( __( 'Photos are kept in %s, which cannot be opened from the web.', 'community-tour' ), $root );
        if ( is_wp_error( $ready ) ) {
            $status = 'critical';
            $label = __( 'Community Tours cannot save photos', 'community-tour' );
            $description = $ready->get_error_message();
        } elseif ( $root === ( $fallback['path'] ?? '' ) && null === $fallback['reachable'] ) {
            $status = 'recommended';
            $label = __( 'Community Tours could not test its photo folder', 'community-tour' );
            /* translators: %s: folder path */
            $description = sprintf( __( 'Photos are kept in %s, inside the uploads folder. This site could not open its own address to test that visitors are kept out. A folder outside the website is safer: create one and set its path with COMMUNITY_TOUR_PRIVATE_MEDIA_DIR in wp-config.php.', 'community-tour' ), $root );
        }

        $missing = self::count_missing_originals();
        if ( 'critical' !== $status && $missing > 0 ) {
            $status = 'critical';
            $label = __( 'Community Tours cannot find some of its photos', 'community-tour' );
            /* translators: 1: number of photos, 2: folder path */
            $description = sprintf( __( 'The files of %1$d photos or videos are not in %2$s, so people see gaps in their tours. If the website or its folders have been moved, copy the old community-tour-private folder to this place. Nothing in it needs to be changed.', 'community-tour' ), $missing, $root );
        }

        return array(
            'label'       => $label,
            'status'      => $status,
            'badge'       => array( 'label' => 'Community Tours', 'color' => 'blue' ),
            'description' => '<p>' . esc_html( $description ) . '</p>',
            'actions'     => '',
            'test'        => 'community_tour_media_storage',
        );
    }

    /** Uploads whose file should be here and is not. Files that were already lost when the folder was introduced do not count. */
    private static function count_missing_originals() {
        global $wpdb;
        $missing = 0;
        $last_id = 0;
        do {
            $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, file_url, metadata FROM {$wpdb->prefix}ct_media WHERE id > %d ORDER BY id LIMIT 1000", $last_id ), ARRAY_A );
            foreach ( $rows as $row ) {
                $last_id = (int) $row['id'];
                $storage = self::metadata_array( $row['metadata'] )['storage'] ?? array();
                if ( 'protected_local' === ( $storage['driver'] ?? '' ) && empty( $storage['missing'] ) && is_wp_error( self::source_path_for_row( $row ) ) ) {
                    ++$missing;
                }
            }
        } while ( count( $rows ) === 1000 );

        return $missing;
    }

    public static function maybe_schedule_privacy_migration() {
        $state = get_option( self::PRIVACY_MIGRATION_STATE_OPTION, array() );
        if ( is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' ) && ! empty( $state['complete'] ) ) {
            return;
        }
        if ( ! wp_next_scheduled( self::PRIVACY_MIGRATION_HOOK ) ) {
            $next_retry_at = is_array( $state ) ? (int) ( $state['next_retry_at'] ?? 0 ) : 0;
            wp_schedule_single_event( max( time() + 10, $next_retry_at ), self::PRIVACY_MIGRATION_HOOK );
        }
    }

    public static function process_privacy_migration_batch() {
        global $wpdb;
        $state = get_option( self::PRIVACY_MIGRATION_STATE_OPTION, array() );
        $cursor = is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' )
            ? (int) ( $state['cursor'] ?? 0 )
            : 0;
        $pass = is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' )
            ? max( 1, (int) ( $state['pass'] ?? 1 ) )
            : 1;
        $failure_count = is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' )
            ? max( 0, (int) ( $state['failure_count'] ?? 0 ) )
            : 0;
        $failures = is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' ) && is_array( $state['failures'] ?? null )
            ? $state['failures']
            : array();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT m.*, t.visibility AS tour_visibility
                FROM {$wpdb->prefix}ct_media m
                LEFT JOIN {$wpdb->prefix}ct_tours t ON t.id = m.tour_id
                WHERE m.id > %d
                ORDER BY m.id ASC
                LIMIT 20",
                $cursor
            ),
            ARRAY_A
        );

        foreach ( (array) $rows as $row ) {
            $cursor = max( $cursor, (int) $row['id'] );
            $metadata = self::metadata_array( $row['metadata'] ?? '' );
            $is_protected = 'protected_local' === ( $metadata['storage']['driver'] ?? '' );
            if ( $is_protected && ! empty( $metadata['privacy_migration']['pending_cleanup'] ) ) {
                $cleaned = self::cleanup_protected_legacy_files( $row, $metadata );
                if ( is_wp_error( $cleaned ) ) {
                    $failure_count++;
                    if ( count( $failures ) < 50 ) {
                        $failures[] = array( 'id' => (int) $row['id'], 'error' => $cleaned->get_error_code() );
                    }
                    continue;
                }
                $metadata = $cleaned;
                $row['metadata'] = wp_json_encode( $metadata );
            }

            $source = self::source_path_for_row( $row );
            if ( is_wp_error( $source ) ) {
                // An already-protected row has reached the privacy goal even
                // when its file is missing. A legacy row whose original is
                // absent may still have usable derivatives; recover those
                // into protected storage or quarantine the missing record.
                if ( $is_protected ) {
                    continue;
                }
                if ( 'missing_local_file' === $source->get_error_code() ) {
                    $protected = self::protect_missing_legacy_row( $row );
                    if ( ! is_wp_error( $protected ) ) {
                        continue;
                    }
                    $source = $protected;
                }
                $failure_count++;
                if ( count( $failures ) < 50 ) {
                    $failures[] = array( 'id' => (int) $row['id'], 'error' => $source->get_error_code() );
                }
                continue;
            }

            $file_size = (int) filesize( $source );
            if ( (int) ( $row['file_size'] ?? 0 ) !== $file_size ) {
                $wpdb->update(
                    $wpdb->prefix . 'ct_media',
                    array( 'file_size' => $file_size ),
                    array( 'id' => (int) $row['id'] ),
                    array( '%d' ),
                    array( '%d' )
                );
                $row['file_size'] = $file_size;
            }

            if ( ! $is_protected ) {
                $migrated = self::reconcile_row( $row, false, true );
                if ( is_wp_error( $migrated ) ) {
                    $failure_count++;
                    if ( count( $failures ) < 50 ) {
                        $failures[] = array( 'id' => (int) $row['id'], 'error' => $migrated->get_error_code() );
                    }
                }
            }
        }

        $end_of_pass = count( (array) $rows ) < 20;
        $complete = $end_of_pass && 0 === $failure_count;
        $next_retry_at = 0;
        $last_failures = is_array( $state ) && is_array( $state['last_failures'] ?? null )
            ? $state['last_failures']
            : array();
        $last_failure_count = is_array( $state ) ? (int) ( $state['last_failure_count'] ?? 0 ) : 0;

        if ( $end_of_pass && $failure_count > 0 ) {
            // Restart from the beginning so every failed legacy row is
            // retried. Exponential backoff avoids a tight cron loop while
            // keeping the migration visibly incomplete until all rows move.
            $last_failures = $failures;
            $last_failure_count = $failure_count;
            $cursor = 0;
            $pass++;
            $failure_count = 0;
            $failures = array();
            $retry_delay = min( 6 * HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS * ( 2 ** min( 6, $pass - 2 ) ) );
            $next_retry_at = time() + $retry_delay;
        } elseif ( $complete ) {
            $last_failures = array();
            $last_failure_count = 0;
        }

        update_option(
            self::PRIVACY_MIGRATION_STATE_OPTION,
            array(
                'version'            => self::PRIVACY_MIGRATION_VERSION,
                'cursor'             => $cursor,
                'pass'               => $pass,
                'complete'           => $complete,
                'failure_count'      => $failure_count,
                'failures'           => $failures,
                'last_failure_count' => $last_failure_count,
                'last_failures'      => $last_failures,
                'next_retry_at'      => $next_retry_at,
            ),
            false
        );
        if ( ! $complete && ! wp_next_scheduled( self::PRIVACY_MIGRATION_HOOK ) ) {
            wp_schedule_single_event( max( time() + 30, $next_retry_at ), self::PRIVACY_MIGRATION_HOOK );
        }
    }

    /**
     * Run the privacy migration synchronously for deployment gates.
     *
     * @return true|WP_Error
     */
    public static function run_privacy_migration_to_completion( $maximum_batches = 5000 ) {
        $maximum_batches = max( 1, min( 5000, (int) $maximum_batches ) );
        for ( $batch = 0; $batch < $maximum_batches; $batch++ ) {
            $before = get_option( self::PRIVACY_MIGRATION_STATE_OPTION, array() );
            if (
                is_array( $before )
                && self::PRIVACY_MIGRATION_VERSION === ( $before['version'] ?? '' )
                && ! empty( $before['complete'] )
            ) {
                return true;
            }

            self::process_privacy_migration_batch();
            $after = get_option( self::PRIVACY_MIGRATION_STATE_OPTION, array() );
            if (
                is_array( $after )
                && self::PRIVACY_MIGRATION_VERSION === ( $after['version'] ?? '' )
                && ! empty( $after['complete'] )
            ) {
                return true;
            }
            if (
                is_array( $before )
                && is_array( $after )
                && (int) ( $after['pass'] ?? 1 ) > (int) ( $before['pass'] ?? 1 )
                && (int) ( $after['last_failure_count'] ?? 0 ) > 0
            ) {
                return new WP_Error(
                    'media_privacy_migration_failed',
                    sprintf(
                        'Media privacy migration could not move %d legacy rows.',
                        (int) $after['last_failure_count']
                    ),
                    array( 'failures' => $after['last_failures'] ?? array() )
                );
            }
            if ( $before === $after ) {
                return new WP_Error( 'media_privacy_migration_stalled', __( 'Media privacy migration made no progress.', 'community-tour' ) );
            }
        }

        return new WP_Error( 'media_privacy_migration_incomplete', __( 'Media privacy migration exceeded its deployment batch budget.', 'community-tour' ) );
    }

    public static function is_public_visibility( $visibility ) {
        return in_array( (string) $visibility, array( 'public', 'public_no_stories' ), true );
    }

    public static function get_tour_visibility( $tour_id ) {
        if ( (int) $tour_id <= 0 ) {
            return 'public';
        }

        global $wpdb;
        $visibility = $wpdb->get_var( $wpdb->prepare( "SELECT visibility FROM {$wpdb->prefix}ct_tours WHERE id = %d", (int) $tour_id ) );
        return $visibility ? (string) $visibility : 'private';
    }

    public static function original_route_url( $media_id, $request = null, $access_tour_id = 0, $version = '' ) {
        $url = rest_url( sprintf( 'community-tour/v1/media/%d/original', (int) $media_id ) );
        if ( null !== $request && '' !== $version ) {
            $url = add_query_arg( array( 'v' => $version ), $url );
        }
        return Community_Tour_Signed_Media_URL::add_signature(
            $url,
            'media:' . (int) $media_id,
            (int) $access_tour_id,
            $request
        );
    }

    /**
     * Whether this site keeps the file, or the row only records the address of
     * an image kept somewhere else.
     */
    public static function is_stored_here( $row ) {
        $uploads = wp_upload_dir();
        $metadata = self::metadata_array( $row['metadata'] ?? '' );
        return 'protected_local' === ( $metadata['storage']['driver'] ?? '' )
            || 0 === strpos( (string) ( $row['file_url'] ?? '' ), rtrim( (string) $uploads['baseurl'], '/' ) . '/' );
    }

    public static function delivery_url( $row, $request = null, $access_tour_id = 0 ) {
        $version = Community_Tour_Media_Derivative_Service::content_version( self::metadata_array( $row['metadata'] ?? '' ) );
        return self::is_stored_here( $row )
            ? self::original_route_url( (int) $row['id'], $request, $access_tour_id, $version )
            : esc_url_raw( (string) ( $row['file_url'] ?? '' ) );
    }

    public static function source_path_for_row( $row ) {
        $metadata = self::metadata_array( $row['metadata'] ?? '' );
        if ( ! empty( $metadata['storage']['driver'] ) && 'protected_local' === $metadata['storage']['driver'] ) {
            $driver = new Community_Tour_Protected_Local_Media_Storage();
            return $driver->resolve( $metadata['storage']['key'] ?? '' );
        }

        $uploads = wp_upload_dir();
        $url = strtok( (string) ( $row['file_url'] ?? '' ), '?#' );
        $baseurl = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' );
        if ( '' === $baseurl || 0 !== strpos( $url, $baseurl . '/' ) ) {
            return new WP_Error( 'external_media', __( 'Only local Community Tour media can be resolved from storage.', 'community-tour' ) );
        }

        $relative = ltrim( substr( $url, strlen( $baseurl ) ), '/' );
        $path = wp_normalize_path( trailingslashit( $uploads['basedir'] ) . $relative );
        $real_base = realpath( $uploads['basedir'] );
        $real_path = file_exists( $path ) ? realpath( $path ) : false;
        if ( ! $real_base || ! $real_path || 0 !== strpos( wp_normalize_path( $real_path ), trailingslashit( wp_normalize_path( $real_base ) ) ) ) {
            return new WP_Error( 'missing_local_file', __( 'The local Community Tour media file is missing or outside uploads.', 'community-tour' ) );
        }

        return wp_normalize_path( $real_path );
    }

    /**
     * Preserve as much as possible when a cloned or historical media row has
     * lost its original file. Existing managed derivatives are moved behind
     * the authenticated media routes; otherwise the row is explicitly marked
     * missing so no legacy public URL remains authoritative.
     *
     * @return true|WP_Error
     */
    private static function protect_missing_legacy_row( $row ) {
        global $wpdb;
        $media_id = (int) ( $row['id'] ?? 0 );
        if ( $media_id <= 0 ) {
            return new WP_Error( 'invalid_media_row', __( 'The missing media row is invalid.', 'community-tour' ) );
        }

        $metadata = self::metadata_array( $row['metadata'] ?? '' );
        $profiles = is_array( $metadata['derivatives']['profiles'] ?? null )
            ? $metadata['derivatives']['profiles']
            : array();
        $legacy_variants = is_array( $metadata['derivatives']['legacy_variants'] ?? null )
            ? $metadata['derivatives']['legacy_variants']
            : array();
        $recoverable = array();

        foreach ( array( 'thumb', 'card', 'large', 'hero' ) as $profile ) {
            if ( ! is_array( $profiles[ $profile ] ?? null ) ) {
                continue;
            }
            $path = self::recoverable_legacy_derivative_path( $profiles[ $profile ]['url'] ?? '', $row, $profile );
            if ( ! is_wp_error( $path ) ) {
                $recoverable[] = array(
                    'kind'    => 'profile',
                    'profile' => $profile,
                    'path'    => $path,
                    'data'    => $profiles[ $profile ],
                );
            }
        }
        foreach ( array( 'thumb', 'large' ) as $profile ) {
            if ( ! is_array( $legacy_variants[ $profile ] ?? null ) ) {
                continue;
            }
            $path = self::recoverable_legacy_derivative_path( $legacy_variants[ $profile ]['url'] ?? '', $row, $profile );
            if ( ! is_wp_error( $path ) ) {
                $recoverable[] = array(
                    'kind'    => 'legacy',
                    'profile' => $profile,
                    'path'    => $path,
                    'data'    => $legacy_variants[ $profile ],
                );
            }
        }

        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $ready = $driver->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }

        $stored_by_path = array();
        $stored_keys = array();
        $protected_profiles = array();
        $recovered_original = null;
        $original_extension = strtolower( pathinfo( (string) ( $row['file_name'] ?? '' ), PATHINFO_EXTENSION ) );
        $cleanup_paths = array();

        foreach ( $recoverable as $candidate ) {
            $source_path = wp_normalize_path( $candidate['path'] );
            $relative_path = self::managed_upload_relative_path( $source_path );
            if ( is_wp_error( $relative_path ) ) {
                continue;
            }
            $cleanup_paths[] = $relative_path;

            if ( ! isset( $stored_by_path[ $source_path ] ) ) {
                $directory_key = sprintf(
                    'recovered/tour_%d/media_%d',
                    (int) ( $row['tour_id'] ?? 0 ),
                    $media_id
                );
                $target_directory = trailingslashit( $driver->get_root() ) . $directory_key;
                $target_name = wp_unique_filename(
                    $target_directory,
                    sanitize_file_name( $candidate['kind'] . '-' . $candidate['profile'] . '-' . basename( $source_path ) )
                );
                $stored = $driver->store( $source_path, $directory_key . '/' . $target_name, false );
                if (
                    is_wp_error( $stored )
                    || ! is_readable( $stored['path'] ?? '' )
                    || hash_file( 'sha256', $source_path ) !== ( $stored['checksum'] ?? '' )
                ) {
                    foreach ( array_unique( $stored_keys ) as $stored_key ) {
                        $driver->delete( $stored_key );
                    }
                    return is_wp_error( $stored )
                        ? $stored
                        : new WP_Error( 'private_media_checksum_failed', __( 'A recovered derivative failed checksum verification.', 'community-tour' ) );
                }
                $stored['bytes'] = (int) filesize( $stored['path'] );
                $stored['extension'] = strtolower( pathinfo( $stored['path'], PATHINFO_EXTENSION ) );
                $stored['source_kind'] = $candidate['kind'] . ':' . $candidate['profile'];
                $stored_by_path[ $source_path ] = $stored;
                $stored_keys[] = $stored['key'];
            }
            $stored = $stored_by_path[ $source_path ];

            $candidate_matches_original = '' !== $original_extension && $stored['extension'] === $original_extension;
            $current_matches_original = is_array( $recovered_original )
                && '' !== $original_extension
                && $recovered_original['extension'] === $original_extension;
            if (
                ! is_array( $recovered_original )
                || ( $candidate_matches_original && ! $current_matches_original )
                || ( $candidate_matches_original === $current_matches_original && $stored['bytes'] > $recovered_original['bytes'] )
            ) {
                $recovered_original = $stored;
            }

            $profile = $candidate['profile'];
            if ( 'profile' === $candidate['kind'] || empty( $protected_profiles[ $profile ] ) ) {
                $protected_profiles[ $profile ] = array(
                    'path'        => wp_normalize_path( $stored['path'] ),
                    'url'         => '',
                    'width'       => max( 0, (int) ( $candidate['data']['width'] ?? 0 ) ),
                    'height'      => max( 0, (int) ( $candidate['data']['height'] ?? 0 ) ),
                    'bytes'       => $stored['bytes'],
                    'converter'   => sanitize_text_field( (string) ( $candidate['data']['converter'] ?? 'recovered_legacy' ) ),
                    'storage_key' => $stored['key'],
                );
            }
        }

        $used_keys = array();
        if ( is_array( $recovered_original ) ) {
            $used_keys[] = $recovered_original['key'];
        }
        foreach ( $protected_profiles as $protected_profile ) {
            if ( ! empty( $protected_profile['storage_key'] ) ) {
                $used_keys[] = $protected_profile['storage_key'];
            }
        }
        $used_keys = array_values( array_unique( $used_keys ) );
        foreach ( array_diff( array_unique( $stored_keys ), $used_keys ) as $unused_key ) {
            if ( ! $driver->delete( $unused_key ) ) {
                foreach ( array_unique( $stored_keys ) as $stored_key ) {
                    $driver->delete( $stored_key );
                }
                return new WP_Error( 'private_media_cleanup_failed', __( 'An unused recovered media copy could not be removed.', 'community-tour' ) );
            }
        }
        $stored_keys = $used_keys;

        $old_url = (string) ( $row['file_url'] ?? '' );
        $legacy_urls = is_array( $metadata['legacy_urls'] ?? null ) ? $metadata['legacy_urls'] : array();
        if ( '' !== $old_url ) {
            $legacy_urls[] = $old_url;
        }
        $metadata['legacy_urls'] = array_values( array_unique( array_filter( $legacy_urls, 'is_string' ) ) );

        if ( is_array( $recovered_original ) ) {
            $metadata['storage'] = self::protected_storage_metadata(
                $recovered_original['key'],
                $recovered_original['checksum']
            );
            $metadata['storage']['recovered_from'] = $recovered_original['source_kind'];
            $metadata['storage']['original_missing'] = true;
            $new_file_size = $recovered_original['bytes'];
            $detected_type = wp_check_filetype( $recovered_original['path'] );
            $new_mime_type = ! empty( $detected_type['type'] )
                ? (string) $detected_type['type']
                : (string) ( $row['mime_type'] ?? '' );
        } else {
            $missing_key = sprintf(
                'missing/tour_%d/media_%d/%s',
                (int) ( $row['tour_id'] ?? 0 ),
                $media_id,
                sanitize_file_name( (string) ( $row['file_name'] ?? 'missing-media' ) )
            );
            $metadata['storage'] = self::protected_storage_metadata( $missing_key );
            $metadata['storage']['missing'] = true;
            $metadata['storage']['original_missing'] = true;
            $new_file_size = 0;
            $new_mime_type = (string) ( $row['mime_type'] ?? '' );
        }

        $metadata['derivatives'] = array(
            'status'          => empty( $protected_profiles ) ? 'missing' : 'ready',
            'processed_at'    => gmdate( 'c' ),
            'source_mtime'    => 0,
            'visibility'      => 'protected',
            'profiles'        => $protected_profiles,
            'legacy_variants' => array(),
            'last_error'      => empty( $protected_profiles ) ? 'original_and_derivatives_missing' : 'original_missing_recovered_from_derivative',
        );
        $metadata['privacy_migration'] = array(
            'original_missing' => true,
            'recovered_files'  => count( $used_keys ),
            'protected_at'     => gmdate( 'c' ),
            'pending_cleanup'  => array_values( array_unique( $cleanup_paths ) ),
        );

        $updated = $wpdb->update(
            $wpdb->prefix . 'ct_media',
            array(
                'file_url' => esc_url_raw( self::original_route_url( $media_id ) ),
                'file_size' => $new_file_size,
                'mime_type' => $new_mime_type,
                'metadata' => wp_json_encode( $metadata ),
            ),
            array( 'id' => $media_id ),
            array( '%s', '%d', '%s', '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            foreach ( array_unique( $stored_keys ) as $stored_key ) {
                $driver->delete( $stored_key );
            }
            return new WP_Error( 'media_record_update_failed', __( 'The missing media record could not be protected after recovery.', 'community-tour' ) );
        }

        $row['metadata'] = wp_json_encode( $metadata );
        $cleaned = self::cleanup_protected_legacy_files( $row, $metadata );
        return is_wp_error( $cleaned ) ? $cleaned : true;
    }

    /**
     * Resolve only a named Community Tour derivative in the current uploads
     * tree. Hostname changes are allowed for cloned environments, but the
     * managed path, media basename, suffix, and realpath boundary must match.
     *
     * @return string|WP_Error
     */
    private static function recoverable_legacy_derivative_path( $url, $row, $profile ) {
        $url = strtok( (string) $url, '?#' );
        $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        $path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
        $uploads = wp_upload_dir();
        $uploads_path = rtrim( rawurldecode( (string) wp_parse_url( $uploads['baseurl'] ?? '', PHP_URL_PATH ) ), '/' );
        if (
            ! in_array( $scheme, array( 'http', 'https' ), true )
            || '' === $path
            || '' === $uploads_path
            || 0 !== strpos( $path, $uploads_path . '/community-tour/' )
        ) {
            return new WP_Error( 'invalid_legacy_derivative', __( 'The legacy derivative URL is outside managed uploads.', 'community-tour' ) );
        }

        $source_name = sanitize_file_name(
            (string) ( $row['file_name'] ?? wp_basename( (string) wp_parse_url( $row['file_url'] ?? '', PHP_URL_PATH ) ) )
        );
        $candidate_name = sanitize_file_name( wp_basename( $path ) );
        $expected_stem = pathinfo( $source_name, PATHINFO_FILENAME ) . '-' . sanitize_key( $profile );
        if ( $expected_stem !== pathinfo( $candidate_name, PATHINFO_FILENAME ) ) {
            return new WP_Error( 'invalid_legacy_derivative', __( 'The legacy derivative filename does not match the media row.', 'community-tour' ) );
        }

        $relative = ltrim( substr( $path, strlen( $uploads_path ) ), '/' );
        $current_url = trailingslashit( (string) $uploads['baseurl'] ) . $relative;
        $resolved = self::source_path_for_row( array( 'file_url' => $current_url, 'metadata' => array() ) );
        if ( is_wp_error( $resolved ) ) {
            return $resolved;
        }

        $managed_root = realpath( trailingslashit( (string) $uploads['basedir'] ) . 'community-tour' );
        if (
            ! $managed_root
            || 0 !== strpos(
                wp_normalize_path( $resolved ),
                trailingslashit( wp_normalize_path( $managed_root ) )
            )
        ) {
            return new WP_Error( 'invalid_legacy_derivative', __( 'The legacy derivative resolved outside managed Community Tour uploads.', 'community-tour' ) );
        }
        return wp_normalize_path( $resolved );
    }

    /**
     * @return string|WP_Error
     */
    private static function managed_upload_relative_path( $path ) {
        $uploads = wp_upload_dir();
        $real_base = realpath( $uploads['basedir'] ?? '' );
        $real_path = file_exists( $path ) ? realpath( $path ) : false;
        if ( ! $real_base || ! $real_path ) {
            return new WP_Error( 'missing_local_file', __( 'The managed upload file is missing.', 'community-tour' ) );
        }
        $real_base = trailingslashit( wp_normalize_path( $real_base ) );
        $real_path = wp_normalize_path( $real_path );
        if ( 0 !== strpos( $real_path, $real_base . 'community-tour/' ) ) {
            return new WP_Error( 'unsafe_media_cleanup_path', __( 'The managed upload file is outside Community Tour storage.', 'community-tour' ) );
        }
        return ltrim( substr( $real_path, strlen( $real_base ) ), '/' );
    }

    /**
     * Delete public copies only after the protected record has been stored.
     * Any failure remains recorded in metadata and is retried by the migration.
     *
     * @return array|WP_Error Updated metadata or an error.
     */
    private static function cleanup_protected_legacy_files( $row, $metadata ) {
        global $wpdb;
        $pending = is_array( $metadata['privacy_migration']['pending_cleanup'] ?? null )
            ? $metadata['privacy_migration']['pending_cleanup']
            : array();
        if ( empty( $pending ) ) {
            return $metadata;
        }

        $uploads = wp_upload_dir();
        $remaining = array();
        foreach ( $pending as $relative ) {
            $relative = ltrim( str_replace( '\\', '/', (string) $relative ), '/' );
            if (
                '' === $relative
                || 0 !== strpos( $relative, 'community-tour/' )
                || preg_match( '#(^|/)\.\.(?:/|$)#', $relative )
            ) {
                $remaining[] = $relative;
                continue;
            }
            $path = wp_normalize_path( trailingslashit( (string) $uploads['basedir'] ) . $relative );
            $deleted = self::delete_managed_file_path( $path );
            if ( is_wp_error( $deleted ) ) {
                $remaining[] = $relative;
            }
        }

        $metadata['privacy_migration']['pending_cleanup'] = array_values( array_unique( $remaining ) );
        if ( empty( $remaining ) ) {
            unset( $metadata['privacy_migration']['pending_cleanup'] );
            $metadata['privacy_migration']['cleanup_completed_at'] = gmdate( 'c' );
        }
        $updated = $wpdb->update(
            $wpdb->prefix . 'ct_media',
            array( 'metadata' => wp_json_encode( $metadata ) ),
            array( 'id' => (int) ( $row['id'] ?? 0 ) ),
            array( '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            return new WP_Error( 'media_cleanup_state_failed', __( 'The legacy media cleanup state could not be saved.', 'community-tour' ) );
        }
        if ( ! empty( $remaining ) ) {
            return new WP_Error( 'media_cleanup_failed', __( 'One or more legacy public derivatives could not be removed.', 'community-tour' ) );
        }
        return $metadata;
    }

    public static function protected_storage_metadata( $key, $checksum = '' ) {
        return array(
            'driver'   => 'protected_local',
            'key'      => ltrim( str_replace( '\\', '/', (string) $key ), '/' ),
            'checksum' => sanitize_text_field( (string) $checksum ),
        );
    }

    /**
     * Delete the files the row records, and nothing that is only guessed from
     * their names.
     *
     * @return true|WP_Error A file that is already gone counts as deleted, but
     *                       not when its whole folder is out of reach.
     */
    public static function delete_row_files( $row ) {
        if ( ! is_array( $row ) ) {
            return true;
        }

        $metadata = self::metadata_array( $row['metadata'] ?? '' );
        $paths = array();
        $source = self::source_path_for_row( $row );
        if ( ! is_wp_error( $source ) ) {
            $paths[] = $source;
        } elseif ( 'protected_local' === ( $metadata['storage']['driver'] ?? '' ) && ! array_filter( Community_Tour_Protected_Local_Media_Storage::known_roots(), 'is_dir' ) ) {
            return new WP_Error( 'private_media_unavailable', __( 'The private folder for photos cannot be reached.', 'community-tour' ) );
        }
        $derivatives = is_array( $metadata['derivatives'] ?? null ) ? $metadata['derivatives'] : array();
        foreach ( array( 'profiles', 'legacy_variants', 'old_files' ) as $group ) {
            foreach ( (array) ( $derivatives[ $group ] ?? array() ) as $file ) {
                $paths[] = self::recorded_derivative_path( $file );
            }
        }
        foreach ( (array) ( $metadata['legacy_urls'] ?? array() ) as $legacy_url ) {
            $path = self::source_path_for_row( array( 'file_url' => $legacy_url, 'metadata' => array() ) );
            $paths[] = is_wp_error( $path ) ? '' : $path;
        }

        foreach ( array_unique( array_filter( $paths ) ) as $path ) {
            $directory = dirname( $path );
            $owns_directory = 1 === preg_match( '#/[a-f0-9]{32}$#D', $directory );
            // Files used to be kept under their own names in a shared folder,
            // where one file may be recorded for two uploads.
            if ( ! $owns_directory && self::is_recorded_for_another_row( $path, (int) ( $row['id'] ?? 0 ) ) ) {
                continue;
            }
            $deleted = self::delete_managed_file_path( $path );
            if ( is_wp_error( $deleted ) ) {
                return $deleted;
            }
            if ( $owns_directory ) {
                @rmdir( $directory );
            }
        }
        return true;
    }

    /**
     * @return string The file, or '' when it no longer exists.
     */
    public static function recorded_derivative_path( $file ) {
        if ( ! is_array( $file ) ) {
            return '';
        }
        if ( ! empty( $file['storage_key'] ) ) {
            $path = ( new Community_Tour_Protected_Local_Media_Storage() )->resolve( $file['storage_key'] );
            if ( ! is_wp_error( $path ) ) {
                return $path;
            }
        }
        return ! empty( $file['path'] ) && is_file( $file['path'] ) ? wp_normalize_path( $file['path'] ) : '';
    }

    private static function is_recorded_for_another_row( $path, $media_id ) {
        global $wpdb;
        $tail = basename( dirname( $path ) ) . '/' . basename( $path );
        return null !== $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}ct_media WHERE id <> %d AND ( metadata LIKE %s OR file_url LIKE %s ) LIMIT 1",
                $media_id,
                '%' . $wpdb->esc_like( trim( (string) wp_json_encode( $tail ), '"' ) . '"' ) . '%',
                '%' . $wpdb->esc_like( $tail )
            )
        );
    }

    private static function delete_managed_file_path( $path ) {
        $path = wp_normalize_path( (string) $path );
        if ( '' === $path || ! file_exists( $path ) ) {
            return true;
        }

        $real_path = realpath( $path );
        $uploads = wp_upload_dir();
        $roots = array_merge(
            Community_Tour_Protected_Local_Media_Storage::known_roots(),
            array( trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'community-tour' )
        );
        $managed = false;
        foreach ( $roots as $root ) {
            $real_root = realpath( $root );
            if (
                $real_path
                && $real_root
                && 0 === strpos(
                    wp_normalize_path( $real_path ),
                    trailingslashit( wp_normalize_path( $real_root ) )
                )
            ) {
                $managed = true;
                break;
            }
        }
        if ( ! $managed || ! is_file( $real_path ) ) {
            return new WP_Error( 'unsafe_media_delete_path', __( 'A media file resolved outside managed storage.', 'community-tour' ) );
        }
        return @unlink( $real_path )
            ? true
            : new WP_Error( 'media_delete_failed', __( 'A managed media file could not be deleted.', 'community-tour' ) );
    }

    public static function reconcile_tour( $tour_id, $dry_run = true, $delete_source = false ) {
        global $wpdb;
        $tour_id = (int) $tour_id;
        $visibility = self::get_tour_visibility( $tour_id );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT m.*, %s AS tour_visibility FROM {$wpdb->prefix}ct_media m WHERE m.tour_id = %d ORDER BY m.id ASC",
                $visibility,
                $tour_id
            ),
            ARRAY_A
        );
        $stats = array( 'scanned' => 0, 'migrated' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => array() );

        foreach ( $rows as $row ) {
            $stats['scanned']++;
            $result = self::reconcile_row( $row, $dry_run, $delete_source );
            if ( is_wp_error( $result ) ) {
                $stats['failed']++;
                if ( count( $stats['errors'] ) < 20 ) {
                    $stats['errors'][] = array( 'id' => (int) $row['id'], 'message' => $result->get_error_message() );
                }
            } elseif ( 'skipped' === $result ) {
                $stats['skipped']++;
            } else {
                $stats['migrated']++;
            }
        }

        return $stats;
    }

    /**
     * Move a file from public uploads into protected storage.
     */
    private static function reconcile_row( $row, $dry_run, $delete_source ) {
        global $wpdb;
        $metadata = self::metadata_array( $row['metadata'] ?? '' );
        if ( 'protected_local' === ( $metadata['storage']['driver'] ?? '' ) ) {
            return 'skipped';
        }

        $source = self::source_path_for_row( $row );
        if ( is_wp_error( $source ) ) {
            return $source;
        }
        if ( $dry_run ) {
            return true;
        }

        $old_url = (string) ( $row['file_url'] ?? '' );
        $old_derivatives = is_array( $metadata['derivatives']['profiles'] ?? null ) ? $metadata['derivatives']['profiles'] : array();
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $directory = $driver->create_directory( 'tour_' . (int) $row['tour_id'] );
        if ( is_wp_error( $directory ) ) {
            return $directory;
        }
        $stored = $driver->store( $source, $directory . '/original.' . strtolower( pathinfo( $source, PATHINFO_EXTENSION ) ), false );
        if ( is_wp_error( $stored ) ) {
            return $stored;
        }
        if ( hash_file( 'sha256', $source ) !== $stored['checksum'] ) {
            $driver->delete( $stored['key'] );
            return new WP_Error( 'private_media_checksum_failed', __( 'The protected media copy failed checksum verification.', 'community-tour' ) );
        }
        $target = $stored['path'];
        $new_url = self::original_route_url( (int) $row['id'] );
        $metadata['storage'] = self::protected_storage_metadata( $stored['key'], $stored['checksum'] );

        $legacy_urls = isset( $metadata['legacy_urls'] ) && is_array( $metadata['legacy_urls'] ) ? $metadata['legacy_urls'] : array();
        if ( '' !== $old_url && $old_url !== $new_url ) {
            $legacy_urls[] = $old_url;
        }
        $metadata['legacy_urls'] = array_values( array_unique( array_filter( $legacy_urls ) ) );
        unset( $metadata['derivatives'] );

        $updated = $wpdb->update(
            $wpdb->prefix . 'ct_media',
            array( 'file_url' => esc_url_raw( $new_url ), 'metadata' => wp_json_encode( $metadata ) ),
            array( 'id' => (int) $row['id'] ),
            array( '%s', '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            @unlink( $target );
            return new WP_Error( 'media_record_update_failed', __( 'The media record could not be updated after copying the file.', 'community-tour' ) );
        }

        if ( $delete_source && wp_normalize_path( $source ) !== wp_normalize_path( $target ) ) {
            @unlink( $source );
            foreach ( array_filter( array_map( array( __CLASS__, 'recorded_derivative_path' ), $old_derivatives ) ) as $derivative ) {
                if ( ! self::is_recorded_for_another_row( $derivative, (int) $row['id'] ) ) {
                    @unlink( $derivative );
                }
            }
        }
        if ( class_exists( 'Community_Tour_Media_Derivative_Service' ) ) {
            Community_Tour_Media_Derivative_Service::queue_media_by_id( (int) $row['id'], 'visibility_changed', true );
        }

        return true;
    }

    public static function metadata_array( $metadata ) {
        if ( is_string( $metadata ) && '' !== trim( $metadata ) ) {
            $decoded = json_decode( $metadata, true );
            if ( ! is_array( $decoded ) ) {
                $decoded = json_decode( wp_unslash( $metadata ), true );
            }
            return is_array( $decoded ) ? $decoded : array();
        }
        return is_array( $metadata ) ? $metadata : array();
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'Community_Tour_Media_Storage_CLI' ) ) {
    class Community_Tour_Media_Storage_CLI {
        /**
         * Moves a tour's managed media into protected storage.
         *
         * ## OPTIONS
         *
         * <tour-id>
         * : Tour whose media should be reconciled.
         *
         * [--write]
         * : Copy files and update records. Without this flag the command is a dry run.
         *
         * [--delete-source]
         * : Delete verified source files after records are updated. Requires --write.
         */
        public function reconcile_media_storage( $args, $assoc_args ) {
            $tour_id = isset( $args[0] ) ? (int) $args[0] : 0;
            if ( $tour_id <= 0 ) {
                WP_CLI::error( 'A valid tour ID is required.' );
            }
            $write = isset( $assoc_args['write'] );
            $delete_source = $write && isset( $assoc_args['delete-source'] );
            $stats = Community_Tour_Media_Storage::reconcile_tour( $tour_id, ! $write, $delete_source );
            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
            if ( ! empty( $stats['failed'] ) ) {
                WP_CLI::warning( 'Storage reconciliation completed with failures.' );
                return;
            }
            WP_CLI::success( $write ? 'Storage reconciliation completed.' : 'Dry run completed.' );
        }
    }

    WP_CLI::add_command( 'community-tour reconcile-media-storage', array( new Community_Tour_Media_Storage_CLI(), 'reconcile_media_storage' ) );
}
