<?php
/**
 * Plugin Name: Community Tours
 * Plugin URI: https://github.com/lukaszliniewicz/community-tours
 * Description: Tours for groups that travel together: a map, a programme day by day, and an album of stories and photos.
 * Version: 1.14.1
 * Requires at least: 6.8
 * Tested up to: 7.2
 * Requires PHP: 8.2
 * Author: Lukasz Liniewicz
 * Author URI: https://github.com/lukaszliniewicz
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: community-tour
 * Domain Path: /languages
 * Update URI: https://github.com/lukaszliniewicz/community-tours
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

if ( ! defined( 'COMMUNITY_TOUR_VERSION' ) ) {
    define( 'COMMUNITY_TOUR_VERSION', '1.14.1' );
}

require_once plugin_dir_path( __FILE__ ) . 'includes/class-community-tour-activator.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-community-tour-uninstaller.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-community-tour-buddypress.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-community-tour-api.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-signed-media-url-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-docs-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-docs-media-derivative-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-media-audit-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-media-storage.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-media-derivative-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-app-identity-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-admin-notice-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-update-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-translation-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-safe-http-client.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-rate-limit-service.php';

if ( file_exists( plugin_dir_path( __FILE__ ) . 'vendor/autoload.php' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';
}
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-calendar-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-journey-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-push-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-notification-service.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-personal-data-service.php';

class Community_Tour_Plugin {
    private const CLEANUP_CONTINUATION_HOOK = 'community_tour_cleanup_continue';
    private const CLEANUP_MEDIA_BATCH = 25;
    private const CLEANUP_MAX_SECONDS = 15;
    private $asset_manifest = null;
    private $asset_module_preloads = array();
    private $asset_style_preloads = array();

    public function __construct() {
        register_activation_hook( __FILE__, array( 'Community_Tour_Activator', 'activate' ) );
        register_deactivation_hook( __FILE__, array( 'Community_Tour_Plugin', 'deactivate' ) );
        
        add_shortcode( 'community_tour', array( $this, 'render_shortcode' ) );
        add_shortcode( 'community_tour_directory', array( $this, 'render_directory_shortcode' ) );
        add_shortcode( 'community_tour_docs', array( $this, 'render_docs_shortcode' ) );
        add_shortcode( 'community_tour_help', array( $this, 'render_docs_shortcode' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
        
        // Add routing hooks
        add_action( 'init', array( $this, 'add_rewrite_rules' ) );
        add_action( 'init', array( $this, 'ensure_help_rewrite_rules' ), 20 );
        add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
        add_action( 'parse_request', array( $this, 'intercept_virtual_tour_request' ) );
        add_action( 'template_redirect', array( $this, 'load_help_template' ), 5 );
        add_action( 'template_redirect', array( $this, 'load_fullscreen_template' ) );
        add_action( 'template_redirect', array( $this, 'serve_pwa_files' ), 1 );
        add_action( 'template_redirect', array( 'Community_Tour_Calendar_Service', 'serve' ), 1 );
        add_action( 'template_redirect', array( $this, 'serve_journey' ), 1 );
        add_action( 'wp_logout', array( $this, 'forget_device_user' ) );
        add_action( 'set_logged_in_cookie', array( $this, 'remember_device_user' ), 10, 4 );
        add_action( 'wp_footer', array( $this, 'print_saved_tours_removal' ) );
        add_action( 'login_footer', array( $this, 'print_saved_tours_removal' ) );
        Community_Tour_Personal_Data_Service::register();
        
        // Initialize API
        new Community_Tour_API();
        add_action( 'rest_api_init', array( $this, 'register_mcp_route' ) );
        add_action( 'wp_mcp_connect_resources', array( $this, 'register_mcp_sign_in' ) );
        Community_Tour_Docs_Media_Derivative_Service::register_hooks();
        Community_Tour_Docs_Service::register_hooks();
        Community_Tour_Media_Storage::register_hooks();
        Community_Tour_Media_Derivative_Service::register_hooks();
        Community_Tour_Admin_Notice_Service::register_hooks();
        Community_Tour_Update_Service::register_hooks();
        Community_Tour_Translation_Service::register_hooks();
        
        // Initialize BuddyPress Integration
        new Community_Tour_BuddyPress();
        
        // Add type="module" to Vite scripts
        add_filter( 'script_loader_tag', array( $this, 'add_module_type_to_scripts' ), 10, 3 );
        add_action( 'wp_head', array( $this, 'print_sensitive_referrer_policy' ), 0 );
        add_action( 'wp_head', array( $this, 'print_asset_preloads' ), 2 );
        add_action( 'admin_head', array( $this, 'print_asset_preloads' ), 2 );

        // Cron job for garbage collection
        add_action( 'community_tour_cleanup_cron', array( $this, 'cleanup_orphaned_media' ) );
        add_action( self::CLEANUP_CONTINUATION_HOOK, array( $this, 'cleanup_orphaned_media' ) );
        add_action( Community_Tour_Notification_Service::NEW_STORY_EMAIL_BATCH_HOOK, array( 'Community_Tour_Notification_Service', 'process_due_new_story_email_batches' ), 10, 1 );
        add_action( Community_Tour_Notification_Service::NEW_STORY_FANOUT_HOOK, array( 'Community_Tour_Notification_Service', 'process_new_story_fanout_jobs' ) );
        add_action( Community_Tour_Notification_Service::MENTION_FANOUT_HOOK, array( 'Community_Tour_Notification_Service', 'process_mention_fanout_job' ), 10, 1 );

        // Keep the virtual base slug synced to the selected directory page slug
        add_action( 'save_post', array( $this, 'sync_page_slug_on_save' ), 10, 3 );
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( 'community_tour_cleanup_cron' );
        wp_clear_scheduled_hook( self::CLEANUP_CONTINUATION_HOOK );
        Community_Tour_Docs_Media_Derivative_Service::clear_scheduled_jobs();
        Community_Tour_Media_Derivative_Service::clear_scheduled_jobs();
        wp_clear_scheduled_hook( Community_Tour_Media_Storage::PRIVACY_MIGRATION_HOOK );
        wp_clear_scheduled_hook( Community_Tour_Docs_Service::PRIVACY_MIGRATION_HOOK );
        if ( function_exists( 'wp_unschedule_hook' ) ) {
            wp_unschedule_hook( Community_Tour_Notification_Service::NEW_STORY_EMAIL_BATCH_HOOK );
            wp_unschedule_hook( Community_Tour_Notification_Service::NEW_STORY_FANOUT_HOOK );
            wp_unschedule_hook( Community_Tour_Notification_Service::MENTION_FANOUT_HOOK );
            wp_unschedule_hook( Community_Tour_Notification_Service::SWEEP_HOOK );
        } else {
            wp_clear_scheduled_hook( Community_Tour_Notification_Service::NEW_STORY_EMAIL_BATCH_HOOK );
            wp_clear_scheduled_hook( Community_Tour_Notification_Service::NEW_STORY_FANOUT_HOOK );
            wp_clear_scheduled_hook( Community_Tour_Notification_Service::MENTION_FANOUT_HOOK );
            wp_clear_scheduled_hook( Community_Tour_Notification_Service::SWEEP_HOOK );
        }

        // This request still has the tour routes registered, so let the next one rebuild the rules.
        delete_option( 'rewrite_rules' );
        delete_option( 'ct_help_route_version' );
    }

    /** The address for AI assistants, which an administrator has to switch on. */
    public function register_mcp_route() {
        if ( get_option( 'ct_mcp_enable', 0 ) ) {
            require_once plugin_dir_path( __FILE__ ) . 'includes/mcp/class-mcp-endpoint.php';
            Community_Tour_MCP_Endpoint::register_route();
        }
    }

    /** Tells the plugin WordPress MCP Connect, if the site has it, what people can sign in to. */
    public function register_mcp_sign_in( $catalog ) {
        if ( get_option( 'ct_mcp_enable', 0 ) ) {
            require_once plugin_dir_path( __FILE__ ) . 'includes/mcp/class-mcp-connect-adapter.php';
            Community_Tour_MCP_Connect_Adapter::register_resource( $catalog );
        }
    }

    public function ensure_help_rewrite_rules() {
        $route_version = '2026_12_25_without_docs_redirect';
        if ( get_option( 'ct_help_route_version' ) === $route_version ) {
            return;
        }

        flush_rewrite_rules( false );
        update_option( 'ct_help_route_version', $route_version );
    }

    public function add_rewrite_rules() {
        $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
        if ( empty( $base_slug ) ) {
            $base_slug = 'tour';
        }

        // PWA routes
        add_rewrite_rule( '^ct-sw\.js$', 'index.php?ct_pwa_file=sw', 'top' );
        add_rewrite_rule( '^ct-manifest\.webmanifest$', 'index.php?ct_pwa_file=manifest', 'top' );

        add_rewrite_rule( '^' . $base_slug . '/' . Community_Tour_Docs_Service::get_help_slug() . '/?$', 'index.php?ct_tour_help=1', 'top' );
        add_rewrite_rule( '^' . $base_slug . '/([^/]+)/?$', 'index.php?ct_tour_slug=$matches[1]', 'top' );
    }

    public function add_query_vars( $vars ) {
        $vars[] = 'ct_tour_slug';
        $vars[] = 'ct_tour_help';
        $vars[] = 'ct_pwa_file';
        return $vars;
    }

    private function get_asset_manifest() {
        if ( $this->asset_manifest !== null ) {
            return $this->asset_manifest;
        }

        $manifest_path = plugin_dir_path( __FILE__ ) . 'assets/.vite/manifest.json';
        if ( ! file_exists( $manifest_path ) ) {
            $this->asset_manifest = array();
            return $this->asset_manifest;
        }

        $contents = file_get_contents( $manifest_path );
        $manifest = $contents ? json_decode( $contents, true ) : array();
        $this->asset_manifest = is_array( $manifest ) ? $manifest : array();
        return $this->asset_manifest;
    }

    private function get_asset_manifest_entry( $entry ) {
        $manifest = $this->get_asset_manifest();
        $normalized_entry = ltrim( (string) $entry, '/' );
        $candidates = array(
            $entry,
            $normalized_entry,
            './' . $normalized_entry,
        );

        foreach ( $candidates as $candidate ) {
            if ( isset( $manifest[ $candidate ] ) && is_array( $manifest[ $candidate ] ) ) {
                return $manifest[ $candidate ];
            }
        }

        foreach ( $manifest as $manifest_entry ) {
            if ( is_array( $manifest_entry ) && ! empty( $manifest_entry['src'] ) && in_array( $manifest_entry['src'], $candidates, true ) ) {
                return $manifest_entry;
            }
        }

        return array();
    }

    private function get_versioned_asset_url( $relative_file ) {
        $relative_file = ltrim( (string) $relative_file, '/' );
        $asset_path = plugin_dir_path( __FILE__ ) . 'assets/' . $relative_file;
        $asset_url = plugin_dir_url( __FILE__ ) . 'assets/' . $relative_file;
        $version = file_exists( $asset_path ) ? filemtime( $asset_path ) : COMMUNITY_TOUR_VERSION;
        return add_query_arg( 'ver', $version, $asset_url );
    }

    private function get_asset_manifest_import_files( $manifest_entry, $visited = array() ) {
        if ( ! is_array( $manifest_entry ) || empty( $manifest_entry['imports'] ) || ! is_array( $manifest_entry['imports'] ) ) {
            return array();
        }

        $manifest = $this->get_asset_manifest();
        $files = array();
        foreach ( $manifest_entry['imports'] as $import_key ) {
            if ( isset( $visited[ $import_key ] ) || empty( $manifest[ $import_key ] ) || ! is_array( $manifest[ $import_key ] ) ) {
                continue;
            }

            $visited[ $import_key ] = true;
            if ( ! empty( $manifest[ $import_key ]['file'] ) && is_string( $manifest[ $import_key ]['file'] ) ) {
                $files[] = $manifest[ $import_key ]['file'];
            }

            $files = array_merge( $files, $this->get_asset_manifest_import_files( $manifest[ $import_key ], $visited ) );
        }

        return array_values( array_unique( $files ) );
    }

    private function get_built_asset_url( $relative_file ) {
        return plugin_dir_url( __FILE__ ) . 'assets/' . ltrim( (string) $relative_file, '/' );
    }

    public function register_asset_preloads( $entry, $style_url = '' ) {
        $manifest_entry = $this->get_asset_manifest_entry( $entry );
        foreach ( $this->get_asset_manifest_import_files( $manifest_entry ) as $relative_file ) {
            $this->asset_module_preloads[ $this->get_built_asset_url( $relative_file ) ] = true;
        }

        if ( is_string( $style_url ) && $style_url !== '' ) {
            $this->asset_style_preloads[ $style_url ] = true;
        }
    }

    public function print_asset_preloads() {
        foreach ( array_keys( $this->asset_module_preloads ) as $url ) {
            echo '<link rel="modulepreload" href="' . esc_url( $url ) . '">' . "\n";
        }

        foreach ( array_keys( $this->asset_style_preloads ) as $url ) {
            echo '<link rel="preload" href="' . esc_url( $url ) . '" as="style">' . "\n";
        }
    }

    /** The page with one traveller's stories, /?ct_journey=<tour>-<key>. */
    public function serve_journey() {
        if ( ! isset( $_GET['ct_journey'] ) ) {
            return;
        }
        $name = is_string( $_GET['ct_journey'] ) ? sanitize_text_field( wp_unslash( $_GET['ct_journey'] ) ) : '';

        nocache_headers();
        header( 'Cache-Control: private, no-store, max-age=0' );
        header( 'Referrer-Policy: no-referrer' );
        header( 'X-Robots-Tag: noindex' );
        $journey = Community_Tour_Journey_Service::find( $name );
        if ( is_wp_error( $journey ) ) {
            $status = $journey->get_error_data()['status'] ?? 429;
            wp_die(
                esc_html( $journey->get_error_message() ),
                esc_html__( 'Stories', 'community-tour' ),
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the status is a number for the header, not output
                array( 'response' => $status ) + ( 403 === $status && ! is_user_logged_in() ? array(
                    'link_url'  => esc_url( wp_login_url( home_url( '/?ct_journey=' . rawurlencode( $name ) ) ) ),
                    'link_text' => esc_html__( 'Log in', 'community-tour' ),
                ) : array() )
            );
        }

        status_header( 200 );
        include plugin_dir_path( __FILE__ ) . 'templates/journey.php';
        exit;
    }

    public function print_sensitive_referrer_policy() {
        if ( ! isset( $_GET['token'] ) && ! isset( $_GET['profile_token'] ) ) {
            return;
        }

        global $post;
        $has_tour_shortcode = is_a( $post, 'WP_Post' )
            && (
                has_shortcode( $post->post_content, 'community_tour' )
                || has_shortcode( $post->post_content, 'community_tour_docs' )
                || has_shortcode( $post->post_content, 'community_tour_help' )
            );
        $is_virtual_tour = (bool) get_query_var( 'ct_tour_slug' ) || (bool) get_query_var( 'ct_tour_help' );
        if ( ! $has_tour_shortcode && ! $is_virtual_tour ) {
            return;
        }

        echo '<meta name="referrer" content="no-referrer">' . "\n";
    }

    public function get_asset_url( $entry, $fallback_file ) {
        $manifest_entry = $this->get_asset_manifest_entry( $entry );
        if ( ! empty( $manifest_entry['file'] ) && is_string( $manifest_entry['file'] ) ) {
            return $this->get_built_asset_url( $manifest_entry['file'] );
        }

        return $this->get_versioned_asset_url( $fallback_file );
    }

    private function get_retirement_service_worker() {
        return <<<'JS'
const isCommunityTourRequest = (request) => {
  try {
    const url = new URL(request.url);
    return (
      url.pathname.includes('/wp-content/plugins/community-tour/') ||
      url.pathname.includes('/community-tour/v1/') ||
      url.pathname.endsWith('/ct-sw.js') ||
      url.pathname.endsWith('/ct-manifest.webmanifest') ||
      url.searchParams.get('ct_pwa_file') === 'sw' ||
      url.searchParams.get('ct_pwa_file') === 'manifest'
    );
  } catch (error) {
    return false;
  }
};

const retireCommunityTourWorker = async () => {
  const cacheNames = await caches.keys();
  await Promise.all(
    cacheNames.map(async (cacheName) => {
      // Tours that people have saved on this device are theirs to remove.
      if (cacheName.startsWith('community-tour-saved-')) return;
      if (cacheName.startsWith('community-tour-')) {
        await caches.delete(cacheName);
        return;
      }

      const cache = await caches.open(cacheName);
      const requests = await cache.keys();
      await Promise.all(
        requests
          .filter(isCommunityTourRequest)
          .map((request) => cache.delete(request))
      );
    })
  );

  await self.registration.unregister();
};

self.addEventListener('install', (event) => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(retireCommunityTourWorker());
});
JS;
    }

    /**
     * Tours that a member has saved on this device go when they log out or when
     * somebody else logs in, anywhere on the site. A login that merely ran out
     * leaves them alone, because that can happen in the middle of a tour. The
     * app reads this cookie without a connection, so it carries no HttpOnly.
     */
    public function remember_device_user( $cookie, $expire, $expiration, $user_id ) {
        if ( headers_sent() ) {
            return;
        }
        setcookie( 'ct_device_user', self::device_user_value( $user_id, sanitize_text_field( wp_unslash( $_COOKIE['ct_device_user'] ?? '' ) ) ), array(
            'expires'  => time() + YEAR_IN_SECONDS,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ) );
    }

    /** The mark stays until a page has removed the tours that the person before has saved here. */
    public static function device_user_value( $user_id, $before ) {
        $is_new = 0 === (int) $user_id || str_ends_with( $before, '-new' ) || ( (int) $before > 0 && (int) $before !== (int) $user_id );
        return absint( $user_id ) . ( $is_new ? '-new' : '' );
    }

    public function forget_device_user() {
        $this->remember_device_user( '', 0, 0, 0 );
    }

    /** Only a page can remove saved tours, so the first one after a log-out does, wherever on the site it is. */
    public function print_saved_tours_removal() {
        if ( ! str_ends_with( sanitize_text_field( wp_unslash( $_COOKIE['ct_device_user'] ?? '' ) ), '-new' ) ) {
            return;
        }
        wp_print_inline_script_tag(
            <<<'JS'
(function () {
  var user = /(?:^|; )ct_device_user=(\d+)-new/.exec(document.cookie);
  if (!user || !window.caches) return;
  caches.keys().then(function (names) {
    return Promise.all(names.filter(function (name) { return name.indexOf('community-tour-saved-') === 0; }).map(function (name) { return caches.delete(name); }));
  }).then(function () {
    document.cookie = 'ct_device_user=' + user[1] + '; path=/; max-age=31536000; samesite=lax' + (location.protocol === 'https:' ? '; secure' : '');
  });
})();
JS
        );
    }

    public function serve_pwa_files() {
        $pwa_file = get_query_var( 'ct_pwa_file' );
        if ( empty( $pwa_file ) && isset( $_GET['ct_pwa_file'] ) ) {
            $pwa_file = sanitize_text_field( wp_unslash( $_GET['ct_pwa_file'] ) );
        }

        if ( $pwa_file === 'sw' ) {
            header('Content-Type: application/javascript; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            $service_worker_scope_path = (string) wp_parse_url( $this->get_pwa_scope_url(), PHP_URL_PATH );
            header( 'Service-Worker-Allowed: ' . ( $service_worker_scope_path ?: '/' ) );
            header('Cache-Control: no-cache, must-revalidate, max-age=0');

            // A device that keeps a copy of a tour needs the worker even where the app itself is switched off.
            if ( ! get_option('ct_pwa_enable', 0) && empty( $_GET['saved'] ) ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JavaScript of the plugin, not HTML
                echo $this->get_retirement_service_worker();
                exit;
            }
            
            $sw_path = plugin_dir_path( __FILE__ ) . 'assets/sw.js';
            if ( file_exists( $sw_path ) ) {
                // The worker is served from the site root, so tell it where its files are.
                echo 'self.COMMUNITY_TOUR_ASSETS = ' . wp_json_encode( $this->get_built_asset_url( '' ) ) . ";\n";
                // What the page of a saved tour is built from. A copy outlives the files of the version that made it.
                echo 'self.COMMUNITY_TOUR_PAGE = ' . wp_json_encode( array(
                    'script' => $this->get_asset_url( 'src/main.jsx', 'index.js' ),
                    'style'  => $this->get_asset_url( 'src/style.css', 'style.css' ),
                ) ) . ";\n";
                // Its messages, in the language of the website.
                echo 'self.communityTourData = ' . wp_json_encode( Community_Tour_Translation_Service::get_app_data() ) . ";\n";
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the built service worker, sent as JavaScript
                echo file_get_contents( $sw_path );
            } else {
                echo "// Dummy Service Worker\n";
                echo "self.addEventListener('install', function(e) { self.skipWaiting(); });\n";
                echo "self.addEventListener('activate', function(e) { e.waitUntil(self.clients.claim()); });\n";
            }
            exit;
        } elseif ( $pwa_file === 'manifest' ) {
            header('Content-Type: application/manifest+json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store, private, max-age=0');
            header('Vary: Cookie');
            
            $enable = get_option('ct_pwa_enable', 0);
            if ( ! $enable ) {
                echo wp_json_encode(array());
                exit;
            }

            $app_name = Community_Tour_App_Identity_Service::name();
            $short_name = Community_Tour_App_Identity_Service::short_name();
            $theme_color = get_option('ct_pwa_theme_color', '#000000');
            $bg_color = get_option('ct_pwa_bg_color', '#ffffff');
            $icon_url = Community_Tour_App_Identity_Service::icon_url();
            $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
            if ( empty( $base_slug ) ) {
                $base_slug = 'tour';
            }
            $start_url = home_url( '/' . $base_slug . '/' );

            $tour_id = isset( $_GET['tour_id'] ) ? absint( wp_unslash( $_GET['tour_id'] ) ) : 0;
            if ( $tour_id > 0 ) {
                global $wpdb;
                $tour = $wpdb->get_row( $wpdb->prepare( "SELECT name, slug FROM {$wpdb->prefix}ct_tours WHERE id = %d", $tour_id ) );
                if ( $tour ) {
                    require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-story-access-service.php';
                    $access_request = new WP_REST_Request( 'GET' );
                    $token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
                    if ( '' !== $token ) {
                        $access_request->set_param( 'token', $token );
                    }
                    $access = Community_Tour_Story_Access_Service::get_current_tour_access( $tour_id, $access_request );
                    if ( ! empty( $access['can_view'] ) ) {
                        $app_name = $tour->name;
                        $short_name = wp_trim_words( $tour->name, 2, '' );
                        $tour_slug = ! empty( $tour->slug ) ? sanitize_title( $tour->slug ) : (string) $tour_id;
                        $start_url = home_url( '/' . $base_slug . '/' . $tour_slug . '/' );
                        if ( '' !== $token ) {
                            $start_url = add_query_arg( 'token', $token, $start_url );
                        }
                    }
                }
            }

            $manifest = array(
                'name' => $app_name,
                'short_name' => $short_name,
                'start_url' => $start_url,
                'scope' => home_url( '/' . $base_slug . '/' ),
                'display' => 'standalone',
                'background_color' => $bg_color,
                'theme_color' => $theme_color,
                'icons' => array(
                    array( 'src' => $icon_url, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ),
                    array( 'src' => $icon_url, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
                    array( 'src' => $icon_url, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' ),
                ),
            );

            echo wp_json_encode($manifest);
            exit;
        }
    }

    public function intercept_virtual_tour_request( $wp ) {
        if ( empty( $wp->query_vars['ct_tour_slug'] ) ) {
            return;
        }

        $tour_slug = sanitize_title( $wp->query_vars['ct_tour_slug'] );

        if ( Community_Tour_Docs_Service::get_help_slug() === $tour_slug ) {
            unset( $wp->query_vars['ct_tour_slug'] );
            $wp->query_vars['ct_tour_help'] = 1;
            return;
        }

        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_tours WHERE slug = %s", $tour_slug ) );

        if ( $exists ) {
            return;
        }

        $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
        if ( empty( $base_slug ) ) {
            $base_slug = 'tour';
        }

        unset( $wp->query_vars['ct_tour_slug'] );
        $wp->query_vars['pagename'] = $base_slug . '/' . $tour_slug;
    }

    /** A page of the plugin between the header and footer of the theme, whichever kind of theme that is. */
    private function print_in_theme( $html ) {
        if ( ! wp_is_block_theme() ) {
            get_header();
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML that the callers build and escape
            echo $html;
            get_footer();
            return;
        }

        // Its blocks have to be ready before the head, which prints their styles.
        $parts = array();
        foreach ( array( 'header', 'footer' ) as $name ) {
            ob_start();
            block_template_part( $name );
            $parts[ $name ] = ob_get_clean();
        }
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
        <?php if ( ! current_theme_supports( 'title-tag' ) ) : ?>
    <title><?php echo esc_html( wp_get_document_title() ); ?></title>
        <?php endif; ?>
        <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
        <?php wp_body_open(); ?>
    <div class="wp-site-blocks">
        <?php // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks of the theme, and HTML that the callers escape ?>
        <header class="wp-block-template-part"><?php echo $parts['header']; ?></header>
        <?php echo $html; ?>
        <footer class="wp-block-template-part"><?php echo $parts['footer']; ?></footer>
        <?php // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped ?>
    </div>
        <?php wp_footer(); ?>
</body>
</html>
        <?php
    }

    public function load_help_template() {
        if ( ! get_query_var( 'ct_tour_help' ) ) {
            return;
        }

        global $post, $wp_query;

        $page = Community_Tour_Docs_Page_Service::get_assigned_page();

        if ( $wp_query ) {
            $wp_query->is_404  = false;
            $wp_query->is_home = false;
            if ( $page instanceof WP_Post ) {
                $wp_query->is_page           = true;
                $wp_query->is_singular       = true;
                $wp_query->post              = $page;
                $wp_query->posts             = array( $page );
                $wp_query->post_count        = 1;
                $wp_query->queried_object    = $page;
                $wp_query->queried_object_id = (int) $page->ID;
            }
        }

        status_header( 200 );

        $did_setup_post = false;
        if ( $page instanceof WP_Post ) {
            $post = $page;
            setup_postdata( $post );
            $did_setup_post = true;
        }

        if ( $page instanceof WP_Post ) {
            $content = apply_filters( 'the_content', $page->post_content );
        } else {
            $content = do_shortcode( '[community_tour_help]' );
            add_filter( 'document_title_parts', static fn( $parts ) => array( 'title' => __( 'Help', 'community-tour' ), 'site' => get_bloginfo( 'name' ) ) );
        }
        $this->print_in_theme( '<main class="community-tour-help-section">' . $content . '</main>' );
        if ( $did_setup_post ) {
            wp_reset_postdata();
        }
        exit;
    }

    public function load_fullscreen_template() {
        if ( get_query_var( 'ct_tour_help' ) ) {
            return;
        }

        $tour_slug = sanitize_title( get_query_var( 'ct_tour_slug' ) );
        
        if ( ! empty( $tour_slug ) ) {
            global $wpdb;
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_tours WHERE slug = %s", $tour_slug ) );

            if ( ! $exists ) {
                return;
            }

            $template_path = plugin_dir_path( __FILE__ ) . 'templates/tour-fullscreen.php';
            if ( file_exists( $template_path ) ) {
                include $template_path;
                exit;
            }
        }
    }

    public function sync_page_slug_on_save( $post_id, $post, $update ) {
        if ( $post->post_type !== 'page' || $post->post_status !== 'publish' ) {
            return;
        }

        $directory_page_id = (int) get_option( 'ct_directory_page_id', 0 );

        if ( $directory_page_id > 0 && $directory_page_id === $post_id ) {
            $new_slug = $post->post_name;
            $old_slug = get_option( 'ct_tour_base_slug', 'tour' );

            if ( $new_slug !== $old_slug ) {
                update_option( 'ct_tour_base_slug', $new_slug );
            }
        }
    }

    public function cleanup_orphaned_media() {
        if ( get_transient( 'ct_media_cleanup_lock' ) ) {
            return;
        }
        set_transient( 'ct_media_cleanup_lock', 1, 2 * MINUTE_IN_SECONDS );

        $deadline = microtime( true ) + self::CLEANUP_MAX_SECONDS;
        $upload_dir = wp_upload_dir();
        $needs_continuation = false;

        try {
            // Chunk files are cleaned within their exact upload directory by
            // Community_Tour_Upload_Service when an upload starts. A global
            // recursive filesystem walk cannot be both bounded and guaranteed
            // to make progress on large installations, so cron deliberately
            // limits itself to the database-led media batch below.

            global $wpdb;
            $reservations_table = $wpdb->prefix . 'ct_upload_reservations';
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $reservations_table ) ) === $reservations_table ) {
                $deleted_reservations = $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$reservations_table} WHERE expires_at < %d LIMIT %d",
                        time(),
                        1000
                    )
                );
                $needs_continuation = 1000 === (int) $deleted_reservations;
            }

            if ( microtime( true ) < $deadline ) {
                $cursor = absint( get_option( 'ct_media_cleanup_cursor', 0 ) );
                $media_rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT *
                        FROM {$wpdb->prefix}ct_media
                        WHERE id > %d
                            AND tour_id = 0
                            AND is_protected = 0
                            AND created_at < %s
                        ORDER BY id ASC
                        LIMIT %d",
                        $cursor,
                        gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
                        self::CLEANUP_MEDIA_BATCH + 1
                    ),
                    ARRAY_A
                );

                foreach ( array_slice( (array) $media_rows, 0, self::CLEANUP_MEDIA_BATCH ) as $row ) {
                    if ( microtime( true ) >= $deadline ) {
                        $needs_continuation = true;
                        break;
                    }
                    $cursor = (int) $row['id'];
                    update_option( 'ct_media_cleanup_cursor', $cursor, false );

                    $metadata = $this->decode_media_metadata( $row['metadata'] ?? '' );
                    if ( 'protected_local' === ( $metadata['storage']['driver'] ?? '' ) ) {
                        continue;
                    }
                    $family = $this->collect_media_family_members( $row, $upload_dir );
                    if ( $this->is_media_family_referenced( $row, $family['urls'], $deadline ) ) {
                        continue;
                    }

                    $files_deleted = Community_Tour_Media_Storage::delete_row_files( $row );
                    if ( is_wp_error( $files_deleted ) ) {
                        continue;
                    }
                    $wpdb->delete(
                        $wpdb->prefix . 'ct_media',
                        array( 'id' => (int) $row['id'], 'tour_id' => 0 ),
                        array( '%d', '%d' )
                    );
                }

                if ( empty( $media_rows ) ) {
                    update_option( 'ct_media_cleanup_cursor', 0, false );
                } else {
                    // The run that finds nothing left resets the cursor for the next daily sweep.
                    $needs_continuation = true;
                }
            } else {
                $needs_continuation = true;
            }
        } finally {
            delete_transient( 'ct_media_cleanup_lock' );
        }

        if ( $needs_continuation ) {
            $this->schedule_media_cleanup_continuation();
        }
    }

    private function schedule_media_cleanup_continuation() {
        if (
            function_exists( 'wp_schedule_single_event' )
            && ! wp_next_scheduled( self::CLEANUP_CONTINUATION_HOOK )
        ) {
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CLEANUP_CONTINUATION_HOOK );
        }
    }

    private function is_media_family_referenced( $row, $family_urls, $deadline ) {
        global $wpdb;
        $tables = array(
            $wpdb->prefix . 'ct_stories'    => array( 'photo_url', 'media', 'content' ),
            $wpdb->prefix . 'ct_tour_stops' => array( 'image_url', 'media', 'documents', 'description', 'content_sections' ),
            $wpdb->prefix . 'ct_tour_days'  => array( 'image_url', 'description' ),
            $wpdb->prefix . 'ct_tours'      => array( 'loading_bg_url', 'loading_icon_url', 'documents', 'description', 'ack_message', 'content_sections', 'route_geometry' ),
            $wpdb->prefix . 'ct_docs'       => array( 'markdown' ),
            $wpdb->prefix . 'ct_docs_media' => array( 'file_url', 'poster_url', 'caption', 'annotations' ),
            $wpdb->prefix . 'ct_story_batch_drafts' => array( 'state', 'media_ids' ),
        );

        static $available_tables = array();
        $needles = array();
        foreach ( (array) $family_urls as $family_url ) {
            $path = wp_parse_url( (string) $family_url, PHP_URL_PATH );
            $basename = is_string( $path ) ? rawurldecode( wp_basename( $path ) ) : '';
            if ( strlen( $basename ) >= 8 ) {
                $needles[ $basename ] = true;
            } elseif ( '' !== (string) $family_url ) {
                $needles[ (string) $family_url ] = true;
            }
        }
        $media_id = absint( $row['id'] ?? 0 );
        if ( $media_id > 0 ) {
            $needles[ '"media_id":' . $media_id ] = true;
            $needles[ '"id":' . $media_id ] = true;
            $needles[ "/media/{$media_id}/" ] = true;
            $needles[ "\\/media\\/{$media_id}\\/" ] = true;
        }

        foreach ( $tables as $table => $columns ) {
            if ( microtime( true ) >= $deadline ) {
                return true;
            }
            if ( ! array_key_exists( $table, $available_tables ) ) {
                $available_tables[ $table ] = (
                    $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table
                );
            }
            if ( ! $available_tables[ $table ] ) {
                continue;
            }
            foreach ( $columns as $column ) {
                foreach ( array_keys( $needles ) as $needle ) {
                    if ( microtime( true ) >= $deadline ) {
                        return true;
                    }
                    $found = $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT 1 FROM {$table} WHERE {$column} LIKE %s LIMIT 1",
                            '%' . $wpdb->esc_like( $needle ) . '%'
                        )
                    );
                    if ( $found ) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function collect_media_family_members( $row, $upload_dir ) {
        $family_urls = array();
        $family_paths = array();

        $orig_url = isset( $row['file_url'] ) ? esc_url_raw( $row['file_url'] ) : '';
        if ( '' !== $orig_url ) {
            $family_urls[] = $orig_url;
        }

        $metadata = $this->decode_media_metadata( isset( $row['metadata'] ) ? $row['metadata'] : '' );
        $metadata_members = $this->collect_media_metadata_variant_members( $metadata );
        $family_urls = array_merge( $family_urls, $metadata_members['urls'] );
        $family_paths = array_merge( $family_paths, $metadata_members['paths'] );

        $orig_path = $this->upload_url_to_path( $orig_url, $upload_dir );
        if ( $orig_path ) {
            $family_paths[] = $orig_path;
            $family_paths = array_merge( $family_paths, $this->collect_source_variant_paths( $orig_path ) );
        }

        foreach ( $family_paths as $family_path ) {
            $family_url = $this->upload_path_to_url( $family_path, $upload_dir );
            if ( '' !== $family_url ) {
                $family_urls[] = $family_url;
            }
        }

        return array(
            'urls'  => $this->unique_non_empty_values( $family_urls ),
            'paths' => $this->unique_non_empty_values( $family_paths ),
        );
    }

    private function collect_media_metadata_variant_members( $metadata ) {
        $members = array(
            'urls'  => array(),
            'paths' => array(),
        );

        $sections = array();
        if ( isset( $metadata['derivatives']['profiles'] ) && is_array( $metadata['derivatives']['profiles'] ) ) {
            $sections[] = $metadata['derivatives']['profiles'];
        }
        if ( isset( $metadata['derivatives']['legacy_variants'] ) && is_array( $metadata['derivatives']['legacy_variants'] ) ) {
            $sections[] = $metadata['derivatives']['legacy_variants'];
        }

        foreach ( $sections as $section ) {
            foreach ( $section as $profile_data ) {
                if ( ! is_array( $profile_data ) ) {
                    continue;
                }
                if ( ! empty( $profile_data['url'] ) ) {
                    $members['urls'][] = esc_url_raw( $profile_data['url'] );
                }
                if ( ! empty( $profile_data['path'] ) ) {
                    $members['paths'][] = wp_normalize_path( $profile_data['path'] );
                }
            }
        }

        return array(
            'urls'  => $this->unique_non_empty_values( $members['urls'] ),
            'paths' => $this->unique_non_empty_values( $members['paths'] ),
        );
    }

    private function collect_source_variant_paths( $source_path ) {
        $source_path = wp_normalize_path( (string) $source_path );
        if ( '' === $source_path ) {
            return array();
        }

        $info = pathinfo( $source_path );
        if ( empty( $info['dirname'] ) || empty( $info['filename'] ) ) {
            return array();
        }

        $paths = array();
        foreach ( array( 'thumb', 'card', 'large', 'hero' ) as $profile ) {
            foreach ( glob( $info['dirname'] . '/' . $info['filename'] . '-' . $profile . '.*' ) ?: array() as $variant_path ) {
                $paths[] = wp_normalize_path( $variant_path );
            }
        }

        return $this->unique_non_empty_values( $paths );
    }

    private function decode_media_metadata( $metadata_raw ) {
        if ( is_array( $metadata_raw ) ) {
            return $metadata_raw;
        }

        if ( ! is_string( $metadata_raw ) || '' === $metadata_raw ) {
            return array();
        }

        $decoded = json_decode( $metadata_raw, true );
        return is_array( $decoded ) ? $decoded : array();
    }

    private function upload_url_to_path( $file_url, $upload_dir ) {
        $file_url = esc_url_raw( (string) $file_url );
        $base_url = isset( $upload_dir['baseurl'] ) ? (string) $upload_dir['baseurl'] : '';
        $base_dir = isset( $upload_dir['basedir'] ) ? wp_normalize_path( (string) $upload_dir['basedir'] ) : '';

        if ( '' === $file_url || '' === $base_url || '' === $base_dir || strpos( $file_url, $base_url ) !== 0 ) {
            return '';
        }

        $relative_path = substr( $file_url, strlen( $base_url ) );
        return wp_normalize_path( $base_dir . $relative_path );
    }

    private function upload_path_to_url( $file_path, $upload_dir ) {
        $file_path = wp_normalize_path( (string) $file_path );
        $base_dir = isset( $upload_dir['basedir'] ) ? wp_normalize_path( (string) $upload_dir['basedir'] ) : '';
        $base_url = isset( $upload_dir['baseurl'] ) ? (string) $upload_dir['baseurl'] : '';

        if ( '' === $file_path || '' === $base_dir || '' === $base_url || strpos( $file_path, $base_dir ) !== 0 ) {
            return '';
        }

        $relative_path = substr( $file_path, strlen( $base_dir ) );
        return $base_url . str_replace( '\\', '/', $relative_path );
    }

    private function unique_non_empty_values( $values ) {
        $unique = array();
        foreach ( (array) $values as $value ) {
            if ( ! is_string( $value ) ) {
                continue;
            }

            $normalized = trim( $value );
            if ( '' === $normalized ) {
                continue;
            }

            $unique[ $normalized ] = $normalized;
        }

        return array_values( $unique );
    }

    public function add_module_type_to_scripts( $tag, $handle, $src ) {
        if ( in_array( $handle, array( 'community-tour-script', 'community-tour-admin-script', 'community-tour-docs-admin-script' ), true ) ) {
            return '<script type="module" src="' . esc_url( $src ) . '" id="' . esc_attr( $handle ) . '-js"></script>' . "\n";
        }
        return $tag;
    }

    public function add_admin_menu() {
        add_menu_page(
            'Community Tours',
            'Community Tours',
            'manage_options',
            'community-tours',
            array( $this, 'render_admin_page' ),
            'dashicons-location-alt',
            30
        );

        add_submenu_page(
            'community-tours',
            __( 'Tour Help', 'community-tour' ),
            __( 'Help', 'community-tour' ),
            'manage_options',
            'community-tour-docs',
            array( $this, 'render_docs_admin_page' )
        );
    }

    public function render_admin_page() {
        echo '<div class="wrap"><div id="community-tour-admin-root"></div></div>';
    }

    public function render_docs_admin_page() {
        echo '<div class="wrap"><div id="community-tour-docs-admin-root"></div></div>';
    }

    public function render_shortcode( $atts ) {
        global $wpdb;
        $atts = shortcode_atts( array(
            'id'   => '1', // Default to tour ID 1
            'slug' => '',
        ), $atts, 'community_tour' );

        $tour_id = (int) $atts['id'];
        if ( '' !== $atts['slug'] ) {
            $tour_id = (int) $wpdb->get_var(
                $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_tours WHERE slug = %s", sanitize_title( $atts['slug'] ) )
            );
            if ( ! $tour_id ) {
                return current_user_can( 'edit_posts' )
                    /* translators: %s: the slug written in the shortcode */
                    ? '<p>' . esc_html( sprintf( __( 'No tour has the slug "%s". Check the community_tour shortcode on this page. Visitors do not see this message.', 'community-tour' ), $atts['slug'] ) ) . '</p>'
                    : '';
            }
        }

        $this->enqueue_app();
        return sprintf(
            '<div id="community-tour-root" class="iarf-app iarf-app--community-tour" data-iarf-product="community-tour" data-iarf-app="community-tour" data-iarf-product-kind="react-shadow" data-tour-id="%d"></div>',
            $tour_id
        );
    }

    public function render_directory_shortcode( $atts ) {
        $this->enqueue_app();
        return '<div id="community-tour-directory-root" class="iarf-app iarf-app--community-tour" data-iarf-product="community-tour" data-iarf-app="community-tour" data-iarf-product-kind="react-shadow"></div>';
    }

    public function render_docs_shortcode( $atts ) {
        $atts = shortcode_atts( array(
            'tour' => isset( $_GET['tour'] ) ? absint( wp_unslash( $_GET['tour'] ) ) : 0,
        ), $atts, 'community_tour_docs' );

        $this->enqueue_app();
        return sprintf( '<div id="community-tour-docs-root" class="iarf-app iarf-app--community-tour" data-iarf-product="community-tour" data-iarf-app="community-tour" data-iarf-product-kind="react-shadow" data-tour-id="%d"></div>', (int) $atts['tour'] );
    }

    private function get_docs_page_url() {
        $docs_service = new Community_Tour_Docs_Service();
        return $docs_service->get_docs_page_url();
    }

    private function get_pwa_scope_url() {
        $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
        if ( empty( $base_slug ) ) {
            $base_slug = 'tour';
        }
        return home_url( '/' . $base_slug . '/' );
    }

    /** What the front end needs to know about this site and the signed-in user. */
    private function get_app_config() {
        $user_id = get_current_user_id();
        $avatar  = $user_id ? get_avatar_url( $user_id, array( 'size' => 96 ) ) : '';
        if ( $user_id && function_exists( 'bp_core_fetch_avatar' ) ) {
            $avatar = bp_core_fetch_avatar( array( 'item_id' => $user_id, 'type' => 'full', 'html' => false ) ) ?: $avatar;
        }

        return array(
            'apiUrl'                => rest_url( 'community-tour/v1/' ),
            // Visitors need no nonce, and one stored in a page cache would expire and block them.
            'nonce'                 => $user_id ? wp_create_nonce( 'wp_rest' ) : '',
            'isLoggedIn'            => is_user_logged_in(),
            'isAdmin'               => current_user_can( 'manage_options' ),
            'canCreateTours'        => Community_Tour_Tour_Participant_Service::can_create_tours( $user_id ),
            'userId'                => $user_id,
            'userAvatar'            => $avatar,
            'userName'              => $user_id ? wp_get_current_user()->display_name : '',
            'cssUrl'                => $this->get_asset_url( 'src/style.css', 'style.css' ),
            'dashiconsUrl'          => includes_url( 'css/dashicons.min.css' ),
            'stadiaApiKey'          => get_option( 'ct_stadia_browser_api_key', get_option( 'ct_stadia_api_key', '' ) ),
            'googleMapsApiKey'      => get_option( 'ct_google_maps_browser_api_key', get_option( 'ct_google_maps_api_key', '' ) ),
            'googleMapId'           => get_option( 'ct_google_maps_map_id', '' ),
            'stadiaRoutesAvailable' => ! empty( get_option( 'ct_stadia_server_api_key', '' ) ),
            'googleRoutesAvailable' => ! empty( get_option( 'ct_google_maps_server_api_key', '' ) ),
            'baseSlug'              => get_option( 'ct_tour_base_slug', 'tour' ),
            'vapidPublicKey'        => get_option( 'ct_vapid_public_key', '' ),
            'pwaEnabled'            => (int) get_option( 'ct_pwa_enable', 0 ),
            'homeUrl'               => home_url( '/' ),
            // The site's own pages, which plugins and themes can move. The app adds where to return to.
            'loginUrl'              => wp_login_url(),
            'logoutUrl'             => $user_id ? html_entity_decode( wp_logout_url() ) : '',
            'pwaScope'              => $this->get_pwa_scope_url(),
            'docsPageUrl'           => $this->get_docs_page_url(),
        ) + Community_Tour_Translation_Service::get_app_data();
    }

    /** Loads WordPress's media picker, above the app's own dialogs. */
    private function enqueue_media_picker() {
        wp_enqueue_media();
        wp_add_inline_style( 'media-views', '.media-modal { z-index: 9999999 !important; } .media-modal-backdrop { z-index: 9999998 !important; }' );
    }

    public function enqueue_assets() {
        global $post;

        $has_shortcode = false;
        if ( $post instanceof WP_Post ) {
            foreach ( array( 'community_tour', 'community_tour_directory', 'community_tour_docs', 'community_tour_help' ) as $shortcode ) {
                $has_shortcode = $has_shortcode || has_shortcode( $post->post_content, $shortcode );
            }
        }

        if ( $has_shortcode || get_query_var( 'ct_tour_help' ) ) {
            $this->enqueue_app();
        }
    }

    /** Also called by the shortcodes, which may sit in a widget or a template. */
    private function enqueue_app() {
        if ( wp_script_is( 'community-tour-script', 'enqueued' ) ) {
            return;
        }

        $config = $this->get_app_config();
        $config['shareToken'] = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';

        // The stylesheet goes into the shadow root, never into the host page.
        $this->register_asset_preloads( 'src/main.jsx', $config['cssUrl'] );
        wp_enqueue_script( 'community-tour-script', $this->get_asset_url( 'src/main.jsx', 'index.js' ), array(), null, true );
        wp_localize_script( 'community-tour-script', 'communityTourData', $config );

        if ( is_user_logged_in() ) {
            $this->enqueue_media_picker();
        }
    }

    public function enqueue_admin_assets( $hook ) {
        $entries = array(
            'toplevel_page_community-tours'           => array( 'community-tour-admin-script', 'src/admin.jsx', 'admin.js' ),
            'community-tours_page_community-tour-docs' => array( 'community-tour-docs-admin-script', 'src/docs-admin.jsx', 'docs-admin.js' ),
        );
        if ( ! isset( $entries[ $hook ] ) ) {
            return;
        }

        list( $handle, $entry, $fallback ) = $entries[ $hook ];
        $config = $this->get_app_config();

        $this->register_asset_preloads( $entry, $config['cssUrl'] );
        require_once plugin_dir_path( __FILE__ ) . 'includes/services/class-tour-admin-settings-service.php';
        wp_enqueue_script( $handle, $this->get_asset_url( $entry, $fallback ), array(), null, true );
        wp_localize_script( $handle, 'communityTourAdminData', $config + array( 'firstSteps' => Community_Tour_Tour_Admin_Settings_Service::get_first_steps() ) );
        $this->enqueue_media_picker();
    }
}

new Community_Tour_Plugin();
