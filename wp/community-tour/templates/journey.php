<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One traveller's stories. $journey comes from Community_Tour_Journey_Service.
 *
 * @var Community_Tour_Plugin $this    Included by serve_journey().
 * @var array                 $journey
 */
$this->register_asset_preloads( 'src/main.jsx' );
/* translators: 1: name of a traveller, 2: name of a tour */
$page_title = sprintf( __( '%1$s: stories from %2$s', 'community-tour' ), $journey['name'], $journey['tourName'] );
$config = array( 'homeUrl' => home_url( '/' ), 'cssUrl' => $this->get_asset_url( 'src/style.css', 'style.css' ), 'journey' => $journey ) + Community_Tour_Translation_Service::get_app_data();
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?php echo esc_html( $page_title . ' | ' . get_bloginfo( 'name' ) ); ?></title>
    <meta property="og:title" content="<?php echo esc_attr( $page_title ); ?>">
    <link rel="stylesheet" href="<?php echo esc_url( $config['cssUrl'] ); ?>">
    <?php $this->print_asset_preloads(); ?>
</head>
<body style="margin: 0">
    <div id="community-tour-journey-root"><p style="padding: 2rem; font-family: sans-serif"><?php esc_html_e( 'Loading the stories…', 'community-tour' ); ?></p></div>
    <script>
        window.communityTourData = <?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
    </script>
    <script type="module" src="<?php echo esc_url( $this->get_asset_url( 'src/main.jsx', 'index.js' ) ); ?>"></script>
</body>
</html>
