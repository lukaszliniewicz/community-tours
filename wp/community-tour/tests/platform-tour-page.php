<?php
/** Renders the real tour page and shortcode for different people. */
require __DIR__ . '/support/platform-wp-stubs.php';

function groups_is_user_member( $user_id, $group_id ) { return 4 === $user_id; }

$tour = array(
    'id' => 7, 'slug' => 'spring', 'name' => 'Spring <Tour>', 'description' => 'Secret plans', 'visibility' => 'public',
    'interaction_mode' => 'participants_only', 'participant_mode' => 'select_users', 'allowed_participants' => '5', 'allowed_editors' => '9',
    'share_token' => 'share-me', 'token_links_enabled' => 1, 'token_link_generation_scope' => 'admins',
    'bp_integration' => 0, 'bp_group_id' => 0, 'loading_bg_url' => '',
);

function render_tour( $changes = array(), $user_id = 0, $token = '' ) {
    global $site, $plugin, $tour;
    $site->tour = (object) array_merge( $tour, $changes );
    $site->user_id = $user_id;
    $site->media = false;
    $site->query_vars = array( 'ct_tour_slug' => 'spring' );
    $_GET = '' === $token ? array() : array( 'token' => $token );

    ob_start();
    ( function() { include dirname( __DIR__ ) . '/templates/tour-fullscreen.php'; } )->call( $plugin );
    $html = ob_get_clean();
    check( 1 === preg_match( '/window\.communityTourData = (.+);/', $html, $match ), 'the page passes its settings to the app' );
    return array( $html, json_decode( $match[1], true ) );
}

list( $html, $config ) = render_tour( array(), 5 );
check( true === $config['canPostStory'] && true === $config['canComment'], 'a participant can post and comment' );
check( 'nonce-for-5' === $config['nonce'], 'a signed-in person gets a nonce' );
check( 'https://example.test/wp-login.php?action=logout&_wpnonce=abc' === $config['logoutUrl'], 'a signed-in person can log out from the menu' );

list( , $config ) = render_tour( array( 'visibility' => 'public_no_stories' ), 5 );
check( false === $config['canPostStory'] && false === $config['canInteract'], 'nobody is invited to post in a read-only tour' );
check( true === $config['canComment'], 'commenting stays open in a read-only tour' );

list( $html, $config ) = render_tour();
check( '' === $config['nonce'] && false === $config['canPostStory'], 'a visitor gets no nonce and cannot post' );
check( 'https://example.test/login/' === $config['loginUrl'] && '' === $config['logoutUrl'], 'a visitor is sent to the login page of the site' );
check( '' === $config['shareToken'], 'a visitor never receives the share token' );
check( false === $config['canCreateTours'], 'and is not offered to create tours' );
check( str_contains( $html, 'Spring &lt;Tour&gt;</strong>' ) && str_contains( $html, 'Loading the tour' ), 'the page names the tour while the app loads' );
check( ! str_contains( $html, 'fonts.googleapis' ) && ! str_contains( $html, 'user-scalable' ) && ! str_contains( $html, 'maximum-scale' ), 'no remote fonts, and pinch zoom works' );
check( str_contains( $html, '<meta name="referrer" content="no-referrer">' ), 'the page address stays private' );
check( 'https://example.test/blog/tour/' === $config['pwaScope'], 'the offline app is limited to tour pages' );

list( $html, $config ) = render_tour( array( 'visibility' => 'participants_only', 'loading_bg_url' => 'https://example.test/cover.jpg' ) );
check( ! str_contains( $html, 'Spring' ) && ! str_contains( $html, 'Secret plans' ) && ! str_contains( $html, 'cover.jpg' ), 'a private tour reveals nothing to a visitor' );

list( $html, $config ) = render_tour( array( 'visibility' => 'participants_only' ), 0, 'share-me' );
check( str_contains( $html, 'Spring' ) && 'share-me' === $config['shareToken'], 'a share link opens the tour' );
check( false === $config['canPostStory'] && false === $config['canComment'], 'a share link does not let a visitor post or comment' );

list( $html ) = render_tour( array( 'visibility' => 'participants_only' ), 0, 'wrong' );
check( ! str_contains( $html, 'Spring' ), 'a wrong token opens nothing' );

list( , $config ) = render_tour( array(), 9 );
check( 'share-me' === $config['shareToken'] && $site->media, 'an editor gets the share token and the media picker' );

$group = array( 'visibility' => 'bp_group', 'bp_group_id' => 2 );
list( $html ) = render_tour( $group + array( 'bp_integration' => 1 ), 4 );
check( str_contains( $html, 'Spring' ), 'a member of the linked group sees the tour' );
list( $html ) = render_tour( $group + array( 'bp_integration' => 0 ), 4 );
check( ! str_contains( $html, 'Spring' ), 'group membership counts only while the group is linked' );

$site->images = array( 'https://example.test/clip.mp4', 'https://example.test/clip.webm, https://example.test/stop.jpg' );
list( $html ) = render_tour();
check( str_contains( $html, 'og:image" content="https://example.test/stop.jpg"' ), 'the preview picture skips videos' );

// The shortcode.
$site->tour = (object) $tour;
$site->user_id = 0;
check( str_contains( $plugin->render_shortcode( array( 'slug' => 'spring' ) ), 'data-tour-id="7"' ), 'the shortcode accepts a slug' );
check( str_contains( $plugin->render_shortcode( array( 'id' => '12' ) ), 'data-tour-id="12"' ), 'the shortcode still accepts an id' );
check( '' === $plugin->render_shortcode( array( 'slug' => 'autumn' ) ), 'an unknown slug shows visitors no other tour' );
$site->is_admin = true;
check( str_contains( $plugin->render_shortcode( array( 'slug' => 'autumn' ) ), 'No tour has the slug' ), 'an unknown slug is explained to editors' );

// The page that lists tours gives them their address only while it is published.
$page = new WP_Post();
$page->ID = 3;
$site->options = array( 'ct_directory_page_id' => 3, 'ct_tour_base_slug' => 'tours' );
$page->post_name = 'tours__trashed';
$page->post_status = 'trash';
$plugin->sync_page_slug_on_save( 3, $page, true );
check( 'tours' === get_option( 'ct_tour_base_slug' ), 'a page in the bin does not change the address of every tour' );
$page->post_name = 'travels';
$page->post_status = 'publish';
$plugin->sync_page_slug_on_save( 3, $page, true );
check( 'travels' === get_option( 'ct_tour_base_slug' ), 'renaming the published page moves the tours' );

// An update that changes the routes rebuilds the stored rules once.
$site->options = array( 'ct_help_route_version' => '2026_05_07_help_section_route' );
$site->flushes = 0;
$plugin->ensure_help_rewrite_rules();
$plugin->ensure_help_rewrite_rules();
check( 1 === $site->flushes, 'the rules of the previous release are replaced once' );

echo "Tour page and shortcode checks passed.\n";
