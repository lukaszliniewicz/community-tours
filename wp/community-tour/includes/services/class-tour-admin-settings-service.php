<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once dirname( __DIR__ ) . '/mcp/class-mcp-endpoint.php';
require_once dirname( __DIR__ ) . '/mcp/class-mcp-access.php';
require_once __DIR__ . '/class-app-identity-service.php';
require_once __DIR__ . '/class-tour-participant-service.php';

/**
 * Owns the WordPress settings and page projection used by the tour admin UI.
 */
class Community_Tour_Tour_Admin_Settings_Service {
    public function get_wp_pages() {
        $pages = get_pages( array( 'post_status' => 'publish' ) );
        $results = array();

        foreach ( $pages as $page ) {
            $results[] = array(
                'id'    => $page->ID,
                'title' => $page->post_title,
                'slug'  => $page->post_name,
            );
        }

        return rest_ensure_response( $results );
    }

    public function get_settings() {
        return rest_ensure_response(array(
            'stadia_browser_api_key' => get_option( 'ct_stadia_browser_api_key', get_option( 'ct_stadia_api_key', '' ) ),
            'stadia_server_api_key' => get_option( 'ct_stadia_server_api_key', '' ),
            'google_maps_browser_api_key' => get_option( 'ct_google_maps_browser_api_key', get_option( 'ct_google_maps_api_key', '' ) ),
            'google_maps_server_api_key' => get_option( 'ct_google_maps_server_api_key', '' ),
            'google_maps_map_id' => get_option( 'ct_google_maps_map_id', '' ),
            'openverse_client_id' => get_option('ct_openverse_client_id', ''),
            'openverse_client_secret' => get_option('ct_openverse_client_secret', ''),
            'directory_page_id' => get_option('ct_directory_page_id', 0),
            'tour_base_slug' => get_option('ct_tour_base_slug', 'tour'),
            'pwa_enable' => get_option('ct_pwa_enable', 0),
            'pwa_app_name' => Community_Tour_App_Identity_Service::name(),
            'pwa_short_name' => Community_Tour_App_Identity_Service::short_name(),
            'pwa_theme_color' => get_option('ct_pwa_theme_color', '#000000'),
            'pwa_bg_color' => get_option('ct_pwa_bg_color', '#ffffff'),
            'pwa_icon_url' => get_option('ct_pwa_icon_url', ''),
            'mcp_enable' => (int) get_option( 'ct_mcp_enable', 0 ),
            'mcp_access' => Community_Tour_MCP_Access::is_read_only() ? Community_Tour_MCP_Access::READ_ONLY : Community_Tour_MCP_Access::EVERYTHING,
            'mcp_url' => Community_Tour_MCP_Endpoint::url(),
            'mcp_has_sign_in_page' => Community_Tour_MCP_Connect_Adapter::has_sign_in_page(),
            'vapid_public_key' => get_option('ct_vapid_public_key', ''),
            'vapid_private_key' => get_option('ct_vapid_private_key', ''),
            'directory_visibility' => get_option('ct_directory_visibility', 'public'),
            'tour_creators' => ( new Community_Tour_Tour_Participant_Service() )->get_tour_creators(),
            'new_story_email_digest_delay_minutes' => class_exists( 'Community_Tour_Notification_Service' ) ? Community_Tour_Notification_Service::get_new_story_email_delay_minutes() : 60,
            'delete_data' => (int) get_option( Community_Tour_Uninstaller::DELETE_DATA_OPTION, 0 ),
            'docs_page_url' => ( new Community_Tour_Docs_Service() )->get_docs_page_url(),
            'docs_heading' => get_option( 'ct_docs_heading', Community_Tour_Docs_Service::default_heading() ),
            'docs_intro' => get_option( 'ct_docs_intro', Community_Tour_Docs_Service::default_intro() )
        ) + self::get_first_steps() );
    }

    /** Changes only the settings present in the request. */
    public function update_settings( $request ) {
        // Checked before anything is saved: one wrong key stops every push message.
        $stored_keys = array( (string) get_option( 'ct_vapid_public_key', '' ), (string) get_option( 'ct_vapid_private_key', '' ) );
        $push_keys = array(
            sanitize_text_field( $request->get_param( 'vapid_public_key' ) ?? $stored_keys[0] ),
            sanitize_text_field( $request->get_param( 'vapid_private_key' ) ?? $stored_keys[1] ),
        );
        require_once __DIR__ . '/class-push-service.php';
        $is_app_enabled = (bool) ( $request->get_param( 'pwa_enable' ) ?? get_option( 'ct_pwa_enable', 0 ) );
        if ( $is_app_enabled && array( '', '' ) === $push_keys ) {
            $push_keys = Community_Tour_Push_Service::create_keys();
        } elseif ( $push_keys !== $stored_keys && array( '', '' ) !== $push_keys ) {
            $valid = Community_Tour_Push_Service::validate_vapid( ...$push_keys );
            if ( is_wp_error( $valid ) ) {
                return $valid;
            }
        }

        if ( $request->get_param( 'mcp_enable' ) && ! Community_Tour_MCP_Endpoint::is_installed() ) {
            return new WP_Error( 'mcp_unavailable', __( 'This copy of the plugin came without the MCP library, so assistants cannot be let in. Run composer install in its mcp folder first.', 'community-tour' ), array( 'status' => 400 ) );
        }

        if ( $request->get_param( 'create_directory_page' ) ) {
            $page_id = self::create_directory_page();
            if ( is_wp_error( $page_id ) ) {
                return $page_id;
            }
            $request->set_param( 'directory_page_id', $page_id );
        }

        $directory_page = null;
        if ( $request->has_param( 'directory_page_id' ) && (int) $request->get_param( 'directory_page_id' ) > 0 ) {
            $directory_page = get_post( (int) $request->get_param( 'directory_page_id' ) );
            if ( ! $directory_page || 'page' !== $directory_page->post_type ) {
                return new WP_Error( 'invalid_directory_page', __( 'The tour directory page no longer exists. Reload and choose another.', 'community-tour' ), array( 'status' => 400 ) );
            }
        }

        if ( $request->has_param( 'stadia_browser_api_key' ) ) update_option( 'ct_stadia_browser_api_key', sanitize_text_field( $request->get_param( 'stadia_browser_api_key' ) ) );
        if ( $request->has_param( 'stadia_server_api_key' ) ) update_option( 'ct_stadia_server_api_key', sanitize_text_field( $request->get_param( 'stadia_server_api_key' ) ) );
        if ( $request->has_param( 'google_maps_browser_api_key' ) ) update_option( 'ct_google_maps_browser_api_key', sanitize_text_field( $request->get_param( 'google_maps_browser_api_key' ) ) );
        if ( $request->has_param( 'google_maps_server_api_key' ) ) update_option( 'ct_google_maps_server_api_key', sanitize_text_field( $request->get_param( 'google_maps_server_api_key' ) ) );
        if ( $request->has_param( 'google_maps_map_id' ) ) update_option( 'ct_google_maps_map_id', substr( sanitize_text_field( $request->get_param( 'google_maps_map_id' ) ), 0, 120 ) );
        if ($request->has_param('openverse_client_id')) update_option('ct_openverse_client_id', sanitize_text_field($request->get_param('openverse_client_id')));
        if ($request->has_param('openverse_client_secret')) update_option('ct_openverse_client_secret', sanitize_text_field($request->get_param('openverse_client_secret')));
        if ($request->has_param('pwa_enable')) update_option('ct_pwa_enable', (int) $request->get_param('pwa_enable'));
        if ( $request->has_param( 'mcp_enable' ) ) update_option( 'ct_mcp_enable', (int) (bool) $request->get_param( 'mcp_enable' ) );
        if ( $request->has_param( 'mcp_access' ) ) {
            // Anything unknown means the smaller right.
            update_option( Community_Tour_MCP_Access::OPTION, Community_Tour_MCP_Access::EVERYTHING === $request->get_param( 'mcp_access' ) ? Community_Tour_MCP_Access::EVERYTHING : Community_Tour_MCP_Access::READ_ONLY );
        }
        if ($request->has_param('pwa_app_name')) update_option('ct_pwa_app_name', sanitize_text_field($request->get_param('pwa_app_name')));
        if ($request->has_param('pwa_short_name')) update_option('ct_pwa_short_name', sanitize_text_field($request->get_param('pwa_short_name')));
        if ($request->has_param('pwa_theme_color')) update_option('ct_pwa_theme_color', sanitize_text_field($request->get_param('pwa_theme_color')));
        if ($request->has_param('pwa_bg_color')) update_option('ct_pwa_bg_color', sanitize_text_field($request->get_param('pwa_bg_color')));
        if ($request->has_param('pwa_icon_url')) update_option('ct_pwa_icon_url', esc_url_raw($request->get_param('pwa_icon_url')));
        if ( $push_keys !== $stored_keys ) {
            update_option( 'ct_vapid_public_key', $push_keys[0] );
            update_option( 'ct_vapid_private_key', $push_keys[1] );
        }
        if ( $request->has_param( 'tour_creators' ) ) ( new Community_Tour_Tour_Participant_Service() )->set_tour_creators( $request->get_param( 'tour_creators' ) );
        if ($request->has_param('directory_visibility')) update_option('ct_directory_visibility', sanitize_text_field($request->get_param('directory_visibility')));
        if ($request->has_param('new_story_email_digest_delay_minutes')) {
            $delay_minutes = max( 0, min( 10080, absint( $request->get_param('new_story_email_digest_delay_minutes') ) ) );
            update_option('ct_new_story_email_digest_delay_minutes', $delay_minutes);
        }
        if ( $request->has_param( 'delete_data' ) ) update_option( Community_Tour_Uninstaller::DELETE_DATA_OPTION, (int) rest_sanitize_boolean( $request->get_param( 'delete_data' ) ) );
        if ($request->has_param('docs_heading')) update_option('ct_docs_heading', sanitize_text_field($request->get_param('docs_heading')));
        if ($request->has_param('docs_intro')) update_option('ct_docs_intro', sanitize_textarea_field($request->get_param('docs_intro')));

        if ( $request->has_param( 'directory_page_id' ) || $request->has_param( 'tour_base_slug' ) ) {
            $directory_page_id = $request->has_param( 'directory_page_id' )
                ? max( 0, (int) $request->get_param( 'directory_page_id' ) )
                : (int) get_option( 'ct_directory_page_id', 0 );
            if ( $directory_page_id > 0 ) {
                $directory_page = $directory_page ?: get_post( $directory_page_id );
            }

            if ( $directory_page_id > 0 && $directory_page ) {
                $base_slug = $directory_page->post_name;
            } elseif ( $request->has_param( 'tour_base_slug' ) ) {
                $base_slug = sanitize_title( $request->get_param( 'tour_base_slug' ) );
            } else {
                $base_slug = get_option( 'ct_tour_base_slug', 'tour' );
            }

            update_option( 'ct_directory_page_id', $directory_page_id );
            // A change here rebuilds the rewrite rules (see the docs page service).
            update_option( 'ct_tour_base_slug', $base_slug ?: 'tour' );
        }

        $base_slug = get_option( 'ct_tour_base_slug', 'tour' ) ?: 'tour';

        return rest_ensure_response(array(
            'success' => true,
            'tour_base_slug' => $base_slug,
            'docs_page_url' => home_url( '/' . $base_slug . '/help/' ),
            'directory_page_id' => (int) get_option( 'ct_directory_page_id', 0 ),
            'vapid_public_key' => get_option( 'ct_vapid_public_key', '' ),
            'vapid_private_key' => get_option( 'ct_vapid_private_key', '' ),
        ) + self::get_first_steps() );
    }

    /** What the administrators' page needs to know to help with a new site. */
    public static function get_first_steps() {
        $page = get_post( (int) get_option( 'ct_directory_page_id', 0 ) ?: -1 );
        return array(
            'directory_page_url' => $page && 'publish' === $page->post_status ? get_permalink( $page ) : '',
            'can_be_installed'   => (bool) get_option( 'ct_pwa_enable', 0 ),
            'is_secure'          => wp_is_using_https() || in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ),
        );
    }

    /** @return int|WP_Error */
    private static function create_directory_page() {
        return wp_insert_post(
            array(
                'post_type'    => 'page',
                'post_status'  => 'publish',
                'post_title'   => __( 'Tours', 'community-tour' ),
                // Wide, where the theme knows what that means, because the list is made of cards.
                'post_content' => '<!-- wp:group {"align":"wide"} --><div class="wp-block-group alignwide"><!-- wp:shortcode -->[community_tour_directory]<!-- /wp:shortcode --></div><!-- /wp:group -->',
            ),
            true
        );
    }
}
