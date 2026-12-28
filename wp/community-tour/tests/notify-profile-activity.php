<?php

require __DIR__ . '/support/notify-bootstrap.php';
// Stands in for the date of the style sheet when the front end has not been built.
define( 'COMMUNITY_TOUR_VERSION', 'test' );

$activity = array();
$wpdb->db->exec( "CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INT, component TEXT, type TEXT, content TEXT, secondary_item_id INT, date_recorded TEXT)" );
function buddypress() { return (object) array( 'activity' => (object) array( 'table_name' => 'wp_bp_activity' ) ); }
function bp_activity_add( $args ) {
    global $wpdb;
    $row = array(
        'user_id' => $args['user_id'], 'component' => $args['component'], 'type' => $args['type'], 'content' => $args['content'],
        'secondary_item_id' => $args['secondary_item_id'], 'date_recorded' => $args['recorded_time'] ?? 'now',
    );
    if ( ! empty( $args['id'] ) ) {
        $wpdb->update( 'wp_bp_activity', $row, array( 'id' => $args['id'] ) );
        return $args['id'];
    }
    $wpdb->insert( 'wp_bp_activity', $row );
    return $wpdb->insert_id;
}
function bp_activity_delete( $args ) {
    global $wpdb;
    if ( isset( $args['secondary_item_id'] ) ) {
        $wpdb->delete( 'wp_bp_activity', array( 'secondary_item_id' => $args['secondary_item_id'], 'type' => $args['type'] ) );
    }
}
function wp_register_style() {}
function wp_enqueue_style() {}
function plugins_url( $path ) { return 'https://example.test/' . $path; }
function wp_trim_words( $text ) { return $text; }
function wp_upload_dir() { return array( 'baseurl' => 'https://example.test/wp-content/uploads', 'basedir' => __DIR__, 'error' => false ); }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . $path; }
function trailingslashit( $v ) { return rtrim( $v, '/' ) . '/'; }
function untrailingslashit( $v ) { return rtrim( $v, '/' ); }
function wp_normalize_path( $v ) { return str_replace( '\\', '/', $v ); }
function sanitize_file_name( $v ) { return $v; }
function shortcode_parse_atts( $text ) {
    preg_match_all( '/(\w+)="([^"]*)"/', $text, $m );
    return array_combine( $m[1], $m[2] );
}
$wpdb->db->exec( 'CREATE TABLE wp_ct_media (id INTEGER PRIMARY KEY, tour_id INT, file_url TEXT, file_url_hash TEXT, original_url TEXT, mime_type TEXT, width INT, height INT, thumb_url TEXT, card_url TEXT, hero_url TEXT, large_url TEXT, variants TEXT, metadata TEXT, file_path TEXT, status TEXT, source TEXT, attribution TEXT, created_at TEXT, updated_at TEXT, file_name TEXT, user_id INT, is_protected INT)' );
$wpdb->db->exec( "INSERT INTO wp_ct_media (id, tour_id, file_url, mime_type, is_protected) VALUES (3, 1, 'https://example.test/wp-content/uploads/community-tours/a.jpg', 'image/jpeg', 1)" );
require_once $plugin . '/includes/services/class-media-storage.php';
require_once $plugin . '/includes/services/class-media-derivative-service.php';
require_once $plugin . '/includes/services/class-signed-media-url-service.php';
require_once $plugin . '/includes/class-community-tour-buddypress.php';
require_once $plugin . '/includes/controllers/class-profile-controller.php';

add_user( 2, 'anna@example.org', 'annaexample-org', 'anna@example.org' );
add_user( 3, 'bob', 'bob', 'Bob' );
$wpdb->insert( 'wp_ct_tours', array( 'id' => 1, 'bp_integration' => 1, 'allowed_participants' => '2' ) );
$wpdb->insert( 'wp_ct_stories', array( 'id' => 1, 'tour_id' => 1, 'user_id' => 3, 'content' => 'Root' ) );
$wpdb->insert( 'wp_ct_stories', array( 'id' => 2, 'tour_id' => 1, 'user_id' => 2, 'parent_id' => 1, 'content' => 'Reply' ) );
$wpdb->insert( 'wp_ct_stories', array( 'id' => 3, 'tour_id' => 1, 'user_id' => 3, 'content' => 'Private', 'visibility' => 'participants_only' ) );
$wpdb->insert( 'wp_ct_stories', array( 'id' => 4, 'tour_id' => 1, 'user_id' => 2, 'parent_id' => 3, 'content' => 'Private reply' ) );
$wpdb->insert( 'wp_ct_tour_bookmarks', array( 'id' => 1, 'tour_id' => 1, 'user_id' => 2, 'stop_id' => 5 ) );
$wpdb->insert( 'wp_ct_tour_bookmarks', array( 'id' => 2, 'tour_id' => 1, 'user_id' => 2, 'lat' => 35.1, 'lng' => 139.1, 'title' => 'My hotel' ) );

$profile = new Community_Tour_Profile_Controller();
$request = fn( $params = array() ) => new WP_REST_Request( $params + array( 'id' => 1 ) );

$GLOBALS['t']['current_user'] = 2;
$own = $profile->get_profile( $request() )->data;
check( array( 4, 2 ) === array_map( 'intval', array_column( $own['stories'], 'id' ) ), 'a participant sees their replies to other people' );
check( 'Community member' === $own['user']['name'], 'an address is not shown as a name' );

$token = $profile->generate_token( $request() )->data['share_token'];
$shared = function() use ( $profile, $request, &$token ) {
    $GLOBALS['t']['current_user'] = 0;
    $result = $profile->get_shared_profile( $request( array( 'profile_token' => $token ) ) );
    $GLOBALS['t']['current_user'] = 2;
    return is_wp_error( $result ) ? $result->data['status'] : $result->data;
};
$view = $shared();
check( array( 2 ) === array_map( 'intval', array_column( $view['stories'], 'id' ) ), 'outsiders see no private replies' );
check( array() === $view['bookmarks'], 'what somebody saved stays private without consent' );
$profile->generate_token( $request( array( 'include_places' => true ) ) );
check( 2 === count( $shared()['bookmarks'] ), 'and are shared when the dialog asked' );

$new = $profile->generate_token( $request( array( 'reset' => true ) ) )->data['share_token'];
check( $new !== $token && 404 === $shared(), 'a JSON true replaces the link' );
$token = $new;
$profile->generate_token( $request( array( 'action' => 'revoke' ) ) );
check( 404 === $shared(), 'sharing can be stopped' );

// An edit keeps the activity row, so its comments and likes stay attached.
$rows = fn() => $wpdb->get_results( 'SELECT * FROM wp_bp_activity', ARRAY_A );
Community_Tour_BuddyPress::post_story_activity( 1, 3, array( 'photo_count' => 4 ) );
$wpdb->query( "UPDATE wp_bp_activity SET date_recorded = '2026-01-01 10:00:00'" );
$before = $rows();
Community_Tour_BuddyPress::sync_story_activity( 1 );
check( $before === $rows(), 'same row, date and photo count after an edit' );
check( ! str_contains( $before[0]['content'], 'anna' ), 'no address in activity' );
$wpdb->query( "UPDATE wp_ct_stories SET visibility = 'participants_only' WHERE id = 1" );
Community_Tour_BuddyPress::sync_story_activity( 1 );
check( array() === $rows(), 'a story made private leaves the stream' );
$wpdb->query( "UPDATE wp_ct_stories SET visibility = 'tour' WHERE id = 1" );
Community_Tour_BuddyPress::sync_story_activity( 1 );
check( array() === $rows(), 'an edit does not announce a story that was not in the stream' );
Community_Tour_BuddyPress::sync_story_activity( 1, true );
$before = $rows();
Community_Tour_BuddyPress::sync_tour_story_activities( 1 );
check( 1 === count( $before ) && $before === $rows(), 'a changed tour setting keeps the activity where it may stay' );
$wpdb->query( "UPDATE wp_ct_tours SET bp_activity_enabled = 0" );
Community_Tour_BuddyPress::sync_tour_story_activities( 1 );
check( array() === $rows(), 'and removes it where it may not' );
$wpdb->query( "UPDATE wp_ct_tours SET bp_activity_enabled = 1" );

// The card's background image cannot sign in, so its address must carry access.
$wpdb->query( "UPDATE wp_ct_tours SET visibility = 'participants_only'" );
$wpdb->insert( 'wp_ct_stories', array( 'id' => 9, 'tour_id' => 1, 'user_id' => 2, 'media' => json_encode( array( array( 'url' => 'https://example.test/wp-content/uploads/community-tours/a.jpg', 'type' => 'image', 'media_id' => 3 ) ) ) ) );
$card = ( new Community_Tour_BuddyPress() )->render_activity_card( '[community-tour-story id="9"]' );
check( str_contains( $card, 'ct_media_sig' ), 'the card image of a private tour is signed' );
check( str_contains( $card, '<svg class="ct-card-icon"' ), 'card icons are drawn' );

echo "notify profile and activity: ok\n";
