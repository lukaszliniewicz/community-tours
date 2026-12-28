<?php
// The Help page is left alone, the help address respects its status, and the
// global settings change only what was sent.
require __DIR__ . '/support/docs-wp-stubs.php';
require_once __DIR__ . '/../includes/services/class-docs-service.php';
require_once __DIR__ . '/../includes/services/class-tour-admin-settings-service.php';

Community_Tour_Docs_Service::register_hooks();
$page_service = Community_Tour_Docs_Page_Service::class;

function reset_site( $posts, $options = array() ) {
    $GLOBALS['posts']   = array();
    foreach ( $posts as $post ) {
        $GLOBALS['posts'][ $post['ID'] ] = new WP_Post( $post );
    }
    $GLOBALS['options'] = $options;
    $GLOBALS['writes']  = array();
}

// Someone else's /help and /docs pages are not adopted or edited.
reset_site( array(
    array( 'ID' => 1, 'post_name' => 'help', 'post_content' => 'Ours', 'post_status' => 'draft' ),
    array( 'ID' => 2, 'post_name' => 'docs', 'post_title' => 'Docs', 'post_content' => 'Also ours' ),
) );
check( 0 === $page_service::create_or_assign_docs_page() && array() === $writes, 'existing pages are left alone' );
check( 0 === $page_service::create_or_assign_docs_page() && array() === $writes, 'also on later requests' );

// A new site gets one page, once; deleting it does not bring it back.
reset_site( array( array( 'ID' => 2, 'post_name' => 'docs' ) ) );
$id = $page_service::create_or_assign_docs_page();
check( $id > 0 && array( 'insert' ) === $writes, 'a new site gets a Help page' );
unset( $posts[ $id ] );
check( 0 === $page_service::create_or_assign_docs_page() && array( 'insert' ) === $writes, 'a deleted Help page stays deleted' );

// A page assigned on an existing site stays assigned, whatever its slug or parent.
reset_site( array( array( 'ID' => 9, 'post_name' => 'handbook', 'post_title' => 'Docs', 'post_parent' => 3, 'post_content' => 'Text' ) ), array( 'ct_docs_page_id' => 9, 'ct_directory_page_id' => 0 ) );
check( 9 === $page_service::create_or_assign_docs_page() && array() === $writes, 'the assigned page is used and not rewritten' );

// The help address follows the page status.
function route( $status, $password = '' ) {
    reset_site( array( array( 'ID' => 9, 'post_name' => 'help', 'post_status' => $status, 'post_password' => $password ) ), array( 'ct_docs_page_id' => 9 ) );
    $wp = (object) array( 'query_vars' => array( 'ct_tour_help' => '1' ) );
    do_action( 'parse_request', $wp );
    return $wp->query_vars;
}
check( array( 'ct_tour_help' => '1' ) === route( 'publish' ), 'a published page is shown by the plugin' );
foreach ( array( 'draft', 'private', 'trash', 'pending', 'future' ) as $status ) {
    check( array( 'page_id' => 9 ) === route( $status ), "a {$status} page is left to WordPress" );
}
check( array( 'page_id' => 9 ) === route( 'publish', 'secret' ), 'a password-protected page is left to WordPress' );

// The old /docs rule no longer hides other content.
$rules = array( '^docs/?$' => 'index.php?ct_legacy_docs=1', 'docs/?$' => 'index.php?post_type=docs' );
check( array( 'docs/?$' => 'index.php?post_type=docs' ) === apply_filters( 'rewrite_rules_array', $rules ), 'only the plugin rule is removed' );

// Settings: a partial update changes only what it names.
$settings = new Community_Tour_Tour_Admin_Settings_Service();
$before   = array(
    'ct_openverse_client_id' => 'id', 'ct_openverse_client_secret' => 'secret', 'ct_vapid_private_key' => 'key',
    'ct_directory_page_id' => 4, 'ct_tour_base_slug' => 'journeys', 'rewrite_rules' => array( 'old' ),
);
reset_site( array( array( 'ID' => 4, 'post_name' => 'journeys' ), array( 'ID' => 5, 'post_name' => 'trips' ) ), $before );
$hooks['shutdown'] = array();
$settings->update_settings( new WP_REST_Request( array( 'pwa_app_name' => 'Tours' ) ) );
check( $options === $before + array( 'ct_pwa_app_name' => 'Tours' ), 'keys, slug and directory page are untouched' );

// WordPress's flush_rewrite_rules() stores the rules registered at the start of
// the request, which still carry the old address. They must not survive it.
function end_request_after_stale_flush() {
    $GLOBALS['options']['rewrite_rules'] = array( '^journeys/([^/]+)/?$' => 'index.php?ct_tour_slug=$matches[1]' );
    do_action( 'shutdown' );
    $GLOBALS['hooks']['shutdown'] = array();
    return ! isset( $GLOBALS['options']['rewrite_rules'] );
}

$response = $settings->update_settings( new WP_REST_Request( array( 'directory_page_id' => 5 ) ) );
check( 'trips' === $response->data['tour_base_slug'] && 'secret' === $options['ct_openverse_client_secret'], 'the slug follows the directory page' );
check( end_request_after_stale_flush(), 'choosing a directory page rebuilds the rules on the next request' );

// Renaming the directory page: the plugin's save_post handler stores the slug, then flushes.
update_option( 'ct_tour_base_slug', 'voyages' );
check( end_request_after_stale_flush(), 'renaming the directory page rebuilds them too' );
unset( $options['ct_tour_base_slug'] );
update_option( 'ct_tour_base_slug', 'first-time' );
check( end_request_after_stale_flush(), 'so does storing the slug for the first time' );

$response = $settings->update_settings( new WP_REST_Request( array( 'directory_page_id' => 0, 'tour_base_slug' => 'Road Trips' ) ) );
check( 'road-trips' === $response->data['tour_base_slug'], 'a custom slug is cleaned and stored' );
$error = $settings->update_settings( new WP_REST_Request( array( 'directory_page_id' => 99 ) ) );
check( is_wp_error( $error ) && 'road-trips' === $options['ct_tour_base_slug'], 'a missing directory page is refused' );

echo "Help page and settings checks passed.\n";
