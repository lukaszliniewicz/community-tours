<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** @var Community_Tour_Plugin $this Included by load_fullscreen_template(). */
$tour_slug = sanitize_title( get_query_var( 'ct_tour_slug' ) );
global $wpdb;

// Fetch Tour Data
$tour_table = $wpdb->prefix . 'ct_tours';
$tour = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $tour_table WHERE slug = %s", $tour_slug ) );
$tour_id = $tour ? intval( $tour->id ) : 0;

if ( ! $tour ) {
    wp_die( esc_html__( 'Tour not found.', 'community-tour' ), esc_html__( '404 Not Found', 'community-tour' ), array( 'response' => 404 ) );
}

require_once plugin_dir_path( __DIR__ ) . 'includes/services/class-access-policy-service.php';
$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
$token_request = new WP_REST_Request( 'GET' );
$token_request->set_param( 'token', $token );
$access = Community_Tour_Access_Policy_Service::resolve_current_user_access( (array) $tour, $token_request );
$can_view = $access['can_view'];
$can_edit = $access['can_edit'];

// A share link opens the tour for reading. Posting and commenting depend on the visitor's own account.
$own_access = Community_Tour_Access_Policy_Service::resolve_current_user_access( (array) $tour );

$token_links_enabled = ! isset( $tour->token_links_enabled ) || (int) $tour->token_links_enabled === 1;
$is_valid_token = $token_links_enabled && '' !== $token && ! empty( $tour->share_token ) && hash_equals( (string) $tour->share_token, $token );

// Fullscreen output can include user-specific permissions, nonces, and an
// authorized share token. Never let an intermediary or WordPress page cache
// retain one viewer's rendered bootstrap data for another viewer.
nocache_headers();
header( 'Cache-Control: private, no-store, max-age=0, must-revalidate' );
header( 'Pragma: no-cache' );
header( 'Referrer-Policy: no-referrer' );
header( 'Vary: Cookie', false );

// We intentionally do NOT call wp_die() here if !$can_view.
// We allow the React application to mount so it can display the 
// graceful "Access Denied" screen and prompt the user to log in.

// Generate SEO Meta Data
$site_name   = get_bloginfo( 'name' );
$social_title = $can_view ? (string) $tour->name : __( 'Private Community Tour', 'community-tour' );
$social_description = $can_view
    ? wp_trim_words( $tour->description, 30, '...' )
    : __( 'Sign in or use an authorized access link to view this tour.', 'community-tour' );
$base_slug   = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
if ( empty( $base_slug ) ) {
    $base_slug = 'tour';
}
$current_url = home_url( '/' . $base_slug . '/' . $tour->slug . '/' );

// Social preview: the tour's loading picture, or the first stop that has one.
// Both fields hold a comma-separated list and may contain videos.
$first_image = static function( $urls ) {
    foreach ( array_map( 'trim', explode( ',', (string) $urls ) ) as $url ) {
        if ( '' !== $url && ! preg_match( '/\.(mp4|webm|mov|m4v|ogv)(\?|$)/i', $url ) ) {
            return $url;
        }
    }
    return '';
};
$og_image = $can_view ? $first_image( $tour->loading_bg_url ?? '' ) : '';
if ( $can_view && empty( $og_image ) ) {
    $stop_images = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT s.image_url FROM {$wpdb->prefix}ct_tour_stops s
            LEFT JOIN {$wpdb->prefix}ct_tour_days d ON d.id = s.day_id
            WHERE s.tour_id = %d AND s.image_url <> ''
            ORDER BY d.day_number, s.sort_order, s.id",
            $tour_id
        )
    );
    foreach ( $stop_images as $urls ) {
        $og_image = $first_image( $urls );
        if ( '' !== $og_image ) {
            break;
        }
    }
}

if ( $can_edit ) {
    // @phpstan-ignore method.private (this file is included inside the class)
    $this->enqueue_media_picker();
}

$this->register_asset_preloads( 'src/main.jsx' );
$main_script_url = $this->get_asset_url( 'src/main.jsx', 'index.js' );
// @phpstan-ignore method.private (this file is included inside the class)
$config = array_merge( $this->get_app_config(), array(
    'baseSlug'              => $base_slug,
    'canInteract'           => $own_access['can_post_story'],
    'canPostStory'          => $own_access['can_post_story'],
    'canComment'            => $own_access['can_comment'],
    'shareToken'            => $token_links_enabled ? ( $can_edit ? $tour->share_token : ( $is_valid_token ? $token : '' ) ) : '',
    'canGenerateAccessLink' => $access['can_generate_access_link'],
) );

$manifest_url = '';
if ( get_option( 'ct_pwa_enable', 0 ) && $can_view ) {
    $manifest_args = array(
        'ct_pwa_file' => 'manifest',
        'tour_id'     => $tour_id,
    );
    if ( $is_valid_token ) {
        $manifest_args['token'] = $token;
    }
    $manifest_url = add_query_arg( $manifest_args, home_url( '/' ) );
}
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    
    <!-- Basic SEO -->
    <title><?php echo esc_html( $social_title . ' | ' . $site_name ); ?></title>
    <meta name="description" content="<?php echo esc_attr( $social_description ); ?>">
    <link rel="canonical" href="<?php echo esc_url( $current_url ); ?>" />

    <!-- Open Graph / Facebook -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?php echo esc_url( $current_url ); ?>">
    <meta property="og:title" content="<?php echo esc_attr( $social_title ); ?>">
    <meta property="og:description" content="<?php echo esc_attr( $social_description ); ?>">
    <?php if ( $og_image ) : ?>
        <meta property="og:image" content="<?php echo esc_url( $og_image ); ?>">
    <?php endif; ?>

    <!-- Twitter Cards -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo esc_attr( $social_title ); ?>">
    <meta name="twitter:description" content="<?php echo esc_attr( $social_description ); ?>">
    <?php if ( $og_image ) : ?>
        <meta name="twitter:image" content="<?php echo esc_url( $og_image ); ?>">
    <?php endif; ?>
    
    <!-- PWA & Mobile Web App Tags -->
    <?php if ( $manifest_url ) : ?>
        <link rel="manifest" href="<?php echo esc_url( $manifest_url ); ?>">
        <meta name="theme-color" content="<?php echo esc_attr( get_option('ct_pwa_theme_color', '#000000') ); ?>">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( Community_Tour_App_Identity_Service::short_name() ); ?>">
        <link rel="apple-touch-icon" href="<?php echo esc_url( Community_Tour_App_Identity_Service::icon_url() ); ?>">
    <?php endif; ?>

    <!-- Asked for once more if the connection breaks, because nothing can be used without it. -->
    <link rel="stylesheet" href="<?php echo esc_url( $config['cssUrl'] ); ?>" onerror="this.onerror = null; this.href += ( this.href.indexOf( '?' ) < 0 ? '?' : '&amp;' ) + 'again';">

    <style>
        /* Force body settings to prevent scrolling while loading */
        body, html { margin: 0 !important; padding: 0 !important; width: 100% !important; height: 100dvh !important; overflow: hidden !important; background-color: #0f172a !important; }
        .community-tour-loading { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .75rem; padding: 2rem; background: #0f172a; color: #fff; text-align: center; }
        .community-tour-loading strong { font-size: 1.25rem; }
        .community-tour-loading button { min-height: 44px; padding: 0 1.25rem; border: 1px solid #fff; border-radius: .5rem; background: none; color: inherit; font: inherit; cursor: pointer; }
    </style>
    <?php wp_head(); ?>
</head>
<body class="community-tour-active">

    <!-- The React App Root. React replaces the message when it starts. -->
    <div id="community-tour-root"
         class="community-tour-root iarf-app iarf-app--community-tour"
         data-iarf-product="community-tour"
         data-iarf-app="community-tour"
         data-iarf-product-kind="react-light"
         data-tour-id="<?php echo esc_attr( $tour_id ); ?>"
         data-ct-render-mode="light">
        <div class="community-tour-loading" role="status">
            <strong><?php echo esc_html( $social_title ); ?></strong>
            <span><?php esc_html_e( 'Loading the tour…', 'community-tour' ); ?></span>
        </div>
    </div>

    <!-- Pass data to React -->
    <script>
        window.communityTourData = <?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
        window.communityTourNotLoaded = function () {
            var message = document.querySelector( '.community-tour-loading' );
            if ( ! message || message.querySelector( 'button' ) ) return;
            message.querySelector( 'span' ).textContent = <?php echo wp_json_encode( __( 'The tour could not be loaded. Please check your connection.', 'community-tour' ), JSON_HEX_TAG ); ?>;
            var button = message.appendChild( document.createElement( 'button' ) );
            button.textContent = <?php echo wp_json_encode( __( 'Try again', 'community-tour' ), JSON_HEX_TAG ); ?>;
            button.onclick = function () { location.reload(); };
        };
    </script>

    <!-- Load React App -->
    <script type="module" src="<?php echo esc_url( $main_script_url ); ?>" onerror="communityTourNotLoaded()"></script>

    <?php wp_footer(); ?>
</body>
</html>
