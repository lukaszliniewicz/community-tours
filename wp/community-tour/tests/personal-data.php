<?php
/**
 * Exports and erases what tours know about a person, in a real WordPress.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
require __DIR__ . '/support/story-support.php';
itinerary_start_plugin();
$prefix = $wpdb->prefix;

// As much of BuddyPress as the activity stream and the notices need.
$wpdb->query( "CREATE TABLE {$prefix}bp_activity ( id bigint AUTO_INCREMENT PRIMARY KEY, user_id bigint, component varchar(75), type varchar(75), action text, content text, primary_link text, item_id bigint, secondary_item_id bigint, date_recorded datetime, hide_sitewide int )" );
function buddypress(): object {
    return (object) array( 'activity' => (object) array( 'table_name' => $GLOBALS['wpdb']->prefix . 'bp_activity' ) );
}
function bp_activity_delete( array $where ): void {
    global $wpdb;
    foreach ( itinerary_column( "SELECT id FROM {$wpdb->prefix}bp_activity WHERE " . implode( ' AND ', array_map( static fn( $column, $value ) => $wpdb->prepare( "{$column} = %s", $value ), array_keys( $where ), $where ) ) ) as $id ) {
        $wpdb->query( "DELETE FROM {$wpdb->prefix}bp_activity WHERE id = {$id} OR (type = 'activity_comment' AND item_id = {$id})" );
    }
}
function bp_activity_add( array $activity ): int {
    global $wpdb;
    $wpdb->replace( "{$wpdb->prefix}bp_activity", $activity );
    return $wpdb->insert_id;
}
class BP_Notifications_Notification {
    public static array $deleted = array();
    public static function delete( array $where ): void {
        self::$deleted[] = $where;
    }
}

$anna = wp_insert_user( array( 'user_login' => 'anna', 'user_pass' => 'x', 'user_email' => 'anna@tours.test', 'display_name' => 'Anna' ) );
$ben = wp_insert_user( array( 'user_login' => 'ben', 'user_pass' => 'x', 'user_email' => 'ben@tours.test', 'display_name' => 'Ben' ) );
$tour_id = itinerary_rest( 'POST', '/tours', array( 'name' => 'Harbour walk', 'visibility' => 'public', 'allowed_editors' => "1,{$ben}", 'allowed_participants' => "{$anna}" ) )['id'];

/** Runs all pages of a tool the way WordPress does. */
function personal_run( callable $tool, string $email ): array {
    $pages = array();
    do {
        $pages[] = $page = $tool( $email, count( $pages ) + 1 );
    } while ( ! $page['done'] && count( $pages ) < 50 );
    itinerary_same( true, $page['done'], 'the tool comes to an end' );

    return $pages;
}

$photos = array(
    'own'        => story_test_photo( 'own', $anna ),
    'sent_by'    => story_test_photo( 'sent-by-ben', $ben ),
    'programme'  => story_test_photo( 'programme', $anna ),
    'shared'     => story_test_photo( 'shared', $anna ),
    'unused'     => story_test_photo( 'unused', $anna ),
    'bens'       => story_test_photo( 'bens', $ben ),
);
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'title' => 'Day', 'stops' => array( array( 'title' => 'Harbour', 'coords' => array( 60.39, 5.32 ), 'media' => array( $photos['programme']['item'] ) ) ) ) ) ), $status );
itinerary_same( 200, $status, 'the tour has a photo in its programme' );

$answered = story_test_story( $anna, 'Anna was here', array( $photos['own'] ) );
$reply = story_test_story( $ben, 'So was Ben', array( $photos['bens'] ), $answered );
$own_reply = story_test_story( $anna, 'And back again', array(), $answered );
$for_anna = story_test_story( $anna, 'Written by Ben for Anna', array( $photos['sent_by'] ) );
$talks_to_herself = story_test_story( $anna, 'First', array() );
story_test_story( $anna, 'Second', array(), $talks_to_herself );
$bens = story_test_story( $ben, 'With a photo Anna took', array( $photos['shared'] ) );
for ( $i = 0; $i < 45; $i++ ) {
    story_test_story( $anna, "Many {$i}" );
}
$wpdb->insert( "{$prefix}ct_story_likes", array( 'story_id' => $bens, 'user_id' => $anna ) );
$wpdb->insert( "{$prefix}ct_story_likes", array( 'story_id' => $answered, 'user_id' => $ben ) );
$wpdb->insert( "{$prefix}ct_story_likes", array( 'story_id' => $bens, 'user_id' => $ben ) );
foreach ( array( array( $bens, $anna, 'Anna minds <this>' ), array( $answered, $ben, 'Ben minds this' ), array( $bens, $ben, 'So does Ben' ) ) as list( $about, $reporter, $reason ) ) {
    $wpdb->insert( "{$prefix}ct_story_reports", array( 'story_id' => $about, 'tour_id' => $tour_id, 'user_id' => $reporter, 'reason' => $reason ) );
}
foreach ( array( $anna => 'Call Anna on 123', $ben => 'Ben waits at the pier' ) as $person => $message ) {
    $wpdb->insert( "{$prefix}ct_announcements", array( 'tour_id' => $tour_id, 'user_id' => $person, 'message' => $message, 'created_at' => '2026-12-01 08:00:00' ) );
}
foreach ( array( $anna, $ben ) as $person ) {
    $wpdb->insert( "{$prefix}ct_tour_bookmarks", array( 'user_id' => $person, 'tour_id' => $tour_id, 'title' => 'Nice bench', 'lat' => 60.4, 'lng' => 5.3 ) );
    $wpdb->insert( "{$prefix}ct_story_batch_drafts", array( 'user_id' => $person, 'tour_id' => $tour_id, 'title' => 'Not yet', 'state' => '{"text":"<b>draft</b>"}' ) );
    $wpdb->insert( "{$prefix}ct_push_subscriptions", array( 'user_id' => $person, 'endpoint' => "https://push.test/{$person}", 'keys_p256dh' => 'secret-key', 'keys_auth' => 'secret-auth' ) );
    $wpdb->insert( "{$prefix}ct_user_notification_settings", array( 'user_id' => $person, 'notify_likes' => 0 ) );
    $wpdb->insert( "{$prefix}ct_new_story_email_batches", array( 'recipient_id' => $person, 'tour_id' => $tour_id, 'story_ids' => '[1]', 'send_after' => '2030-01-01 00:00:00' ) );
    update_user_meta( $person, "ct_share_token_{$tour_id}", 'share-secret' );
    update_user_meta( $person, "ct_share_places_{$tour_id}", '1' );
}

// Export: everything of Anna's, nothing of Ben's and no keys.
$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$export = array();
foreach ( $exporters as $name => $exporter ) {
    if ( str_starts_with( $name, 'community-tour' ) ) {
        foreach ( personal_run( $exporter['callback'], 'anna@tours.test' ) as $page ) {
            array_push( $export, ...$page['data'] );
        }
    }
}
$counts = array_count_values( array_column( $export, 'group_id' ) );
ksort( $counts );
itinerary_same( array( 'community-tour-announcements' => 1, 'community-tour-bookmarks' => 1, 'community-tour-devices' => 1, 'community-tour-drafts' => 1, 'community-tour-likes' => 1, 'community-tour-photos' => 4, 'community-tour-reports' => 1, 'community-tour-settings' => 1, 'community-tour-stories' => 50, 'community-tour-tours' => 1 ), $counts, 'the export is complete' );
$text = wp_json_encode( $export );
foreach ( array( 'Anna was here', 'Harbour walk', '60.39, 5.32', 'own.jpg', 'Nice bench', 'draft', 'Anna minds &lt;this', 'Call Anna on 123' ) as $expected ) {
    itinerary_assert( str_contains( $text, $expected ), "the export has {$expected}" );
}
foreach ( array( 'So was Ben', 'Ben minds this', 'Ben waits at the pier', 'bens.jpg', 'secret-key', 'secret-auth', 'share-secret', "push.test/{$ben}" ) as $unwanted ) {
    itinerary_assert( ! str_contains( $text, $unwanted ), "the export leaves out {$unwanted}" );
}
itinerary_same( array( array( 'data' => array(), 'done' => true ) ), personal_run( $exporters['community-tour-stories']['callback'], 'nobody@tours.test' ), 'a stranger has no data' );

// Erase.
$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['community-tour']['callback'];
itinerary_same( false, personal_run( $eraser, 'nobody@tours.test' )[0]['items_removed'], 'nothing is removed for a stranger' );
$pages = personal_run( $eraser, 'anna@tours.test' );
itinerary_same( array( true, true ), array( in_array( true, array_column( $pages, 'items_removed' ), true ), in_array( true, array_column( $pages, 'items_retained' ), true ) ), 'WordPress is told that some went and some stayed' );
itinerary_same(
    array(
        '1 story was emptied and lost its name, but keeps its place because others answered it.',
        '1 photo in these stories was sent by somebody else and stays in the photo library of the tour.',
        '2 photos and files stay without the name, because a tour, a help page or somebody else\'s story shows them.',
        'The choice not to get some tour notifications stays, because they would start again without it.',
        '1 tour still lists this account as an organiser or participant. Change that in the settings of the tour if the person no longer takes part.',
    ),
    array_merge( ...array_column( $pages, 'messages' ) ),
    'and why'
);

$left = $wpdb->get_results( "SELECT id, user_id, content, media, lat, rating FROM {$prefix}ct_stories ORDER BY id", ARRAY_A );
itinerary_same( array( (string) $answered, (string) $reply, (string) $bens ), array_column( $left, 'id' ), 'only the answered story and Ben\'s are left' );
itinerary_same( array( '0', 'This story was deleted.', '[]', null, '0' ), array( $left[0]['user_id'], $left[0]['content'], $left[0]['media'], $left[0]['lat'], $left[0]['rating'] ), 'the answered story is empty and has no name' );
itinerary_same( 'So was Ben', $left[1]['content'], 'Ben\'s answer is untouched' );
$files = array_map( static fn( $photo ) => is_file( $photo['path'] ), $photos );
itinerary_same( array( 'own' => false, 'sent_by' => true, 'programme' => true, 'shared' => true, 'unused' => false, 'bens' => true ), $files, 'photos go, unless a tour or somebody else shows them' );
itinerary_same( array( "{$photos['sent_by']['id']}:{$ben}", "{$photos['programme']['id']}:0", "{$photos['shared']['id']}:0", "{$photos['bens']['id']}:{$ben}" ), itinerary_column( "SELECT CONCAT( id, ':', user_id ) FROM {$prefix}ct_media ORDER BY id" ), 'what stays has lost the name' );
foreach ( array( 'ct_tour_bookmarks', 'ct_story_batch_drafts', 'ct_push_subscriptions', 'ct_story_likes' ) as $table ) {
    itinerary_same( array( (string) $ben ), itinerary_column( "SELECT user_id FROM {$prefix}{$table}" ), "{$table} keeps only Ben's" );
}
itinerary_same( array( 'Ben waits at the pier' ), itinerary_column( "SELECT message FROM {$prefix}ct_announcements" ), 'her announcement is gone, with her phone number' );
itinerary_same( array( 'So does Ben' ), itinerary_column( "SELECT reason FROM {$prefix}ct_story_reports" ), 'what Anna reported is gone, and what was reported about her story' );
itinerary_same( array( (string) $ben ), itinerary_column( "SELECT recipient_id FROM {$prefix}ct_new_story_email_batches" ), 'no more mails for Anna' );
itinerary_same( false, ( new Community_Tour_Notification_Recipient_Service() )->wants_notification( $anna, Community_Tour_Notification_Service::ACTION_LIKE ), 'and none of those she did not want' );
itinerary_same( array( '', 'share-secret' ), array( get_user_meta( $anna, "ct_share_token_{$tour_id}", true ), get_user_meta( $ben, "ct_share_token_{$tour_id}", true ) ), 'her share link is gone, his is not' );

// The empty story is shown, and nobody owns it.
wp_set_current_user( 0 );
$shown = itinerary_rest( 'GET', "/tours/{$tour_id}/stories", null, $status );
$emptied = array_values( array_filter( $shown, static fn( $story ) => (int) $story['id'] === $answered ) )[0] ?? null;
itinerary_same( array( 200, 'Community member' ), array( $status, $emptied['author_name'] ?? null ), 'visitors see an empty story by a community member' );
itinerary_rest( 'DELETE', "/stories/{$answered}", null, $status );
itinerary_same( 401, $status, 'which a visitor cannot delete' );
wp_set_current_user( 1 );

/** Somebody who takes part in the tour, and all that the eraser says about them. */
function personal_guest( string $name ): int {
    return wp_insert_user( array( 'user_login' => $name, 'user_pass' => 'x', 'user_email' => "{$name}@tours.test", 'display_name' => ucfirst( $name ) ) );
}
function personal_erase( string $name ): array {
    $pages = personal_run( array( Community_Tour_Personal_Data_Service::class, 'erase' ), "{$name}@tours.test" );
    return array(
        'removed'  => in_array( true, array_column( $pages, 'items_removed' ), true ),
        'retained' => in_array( true, array_column( $pages, 'items_retained' ), true ),
        'messages' => implode( ' ', array_merge( ...array_column( $pages, 'messages' ) ) ),
    );
}
/** Whether the eraser says so when the database refuses a query. */
function personal_fails( string $name, string $query_start ): bool {
    global $wpdb;
    $break = static fn( $query ) => str_starts_with( ltrim( $query ), $query_start ) ? 'NOT SQL' : $query;
    add_filter( 'query', $break );
    $wpdb->suppress_errors( true );
    ini_set( 'error_log', '/dev/null' );
    $answer = Community_Tour_Personal_Data_Service::erase( "{$name}@tours.test" );
    ini_restore( 'error_log' );
    $wpdb->suppress_errors( false );
    remove_filter( 'query', $break );

    return is_wp_error( $answer );
}
function personal_owner( array $photo ): ?string {
    global $wpdb;
    return itinerary_value( "SELECT user_id FROM {$wpdb->prefix}ct_media WHERE id = %d", $photo['id'] );
}
$nothing_left = array( 'removed' => false, 'retained' => false, 'messages' => '' );

// What a tour, a help page or somebody's draft shows stays, by whatever address, and is reported.
$cara = personal_guest( 'cara' );
$used = array();
foreach ( array( 'cover', 'large', 'help', 'poster', 'draft' ) as $place ) {
    $used[ $place ] = story_test_photo( "cara-{$place}", $cara );
}
story_test_story( $cara, 'All of them', array_values( $used ) );
$wpdb->update( "{$prefix}ct_tours", array( 'loading_bg_url' => $used['cover']['item']['url'], 'loading_icon_url' => str_replace( '.jpg', '-large.webp', $used['large']['item']['url'] ) ), array( 'id' => $tour_id ) );
$wpdb->insert( "{$prefix}ct_docs", array( 'scope' => 'global', 'tour_id' => 0, 'markdown' => $used['help']['item']['url'], 'updated_by' => $cara ) );
$wpdb->insert( "{$prefix}ct_docs_media", array( 'scope' => 'global', 'tour_id' => 0, 'placeholder_id' => 'clip', 'file_name' => 'help-by-cara.mp4', 'poster_url' => $used['poster']['item']['url'], 'user_id' => $cara ) );
$wpdb->insert( "{$prefix}ct_story_batch_drafts", array( 'user_id' => $ben, 'tour_id' => $tour_id, 'title' => 'Ben draft', 'state' => '{}', 'media_ids' => (string) $used['draft']['id'] ) );
itinerary_assert( str_contains( wp_json_encode( Community_Tour_Personal_Data_Service::export_activity( 'cara@tours.test' ) ), 'help-by-cara.mp4' ), 'the export has files on help pages' );
$report = personal_erase( 'cara' );
itinerary_same( array( true, true ), array( $report['retained'], str_starts_with( $report['messages'], '5 photos and files stay without the name' ) ), 'photos of her own stories are reported as well: ' . $report['messages'] );
foreach ( $used as $place => $photo ) {
    itinerary_same( array( true, '0' ), array( is_file( $photo['path'] ), personal_owner( $photo ) ), "the photo in the {$place} stays without a name" );
}
itinerary_same( array( '0', '0' ), array( itinerary_value( "SELECT updated_by FROM {$prefix}ct_docs WHERE scope = %s", 'global' ), itinerary_value( "SELECT user_id FROM {$prefix}ct_docs_media WHERE placeholder_id = %s", 'clip' ) ), 'help pages lose the name' );
itinerary_same( $nothing_left, personal_erase( 'cara' ), 'a second run finds nothing' );

// Photos of others stay theirs, whether they were sent for this person or picked from the tour.
$dora = personal_guest( 'dora' );
$bens_photos = array( story_test_photo( 'ben-sent', $ben ), story_test_photo( 'ben-picked', $ben ), story_test_photo( 'ben-mentioned', $ben ) );
$with_address = array( 'item' => array( 'url' => 'https://elsewhere.test/x.jpg', 'type' => 'image', 'caption' => 'see ' . Community_Tour_Media_Storage::original_route_url( $bens_photos[2]['id'] ) ) );
story_test_story( $dora, 'With photos by Ben', array( $bens_photos[0], $bens_photos[1], $with_address ) );
$report = personal_erase( 'dora' );
itinerary_same( array( array( true, true, true ), array_fill( 0, 3, (string) $ben ) ), array( array_map( 'is_file', array_column( $bens_photos, 'path' ) ), array_map( 'personal_owner', $bens_photos ) ), 'photos that somebody else sent stay with them' );
itinerary_assert( $report['retained'] && str_contains( $report['messages'], '2 photos in these stories were sent by somebody else and stay' ), 'and are reported: ' . $report['messages'] );

// The activity stream keeps what others wrote there.
$wpdb->update( "{$prefix}ct_tours", array( 'bp_integration' => 1, 'bp_activity_enabled' => 1 ), array( 'id' => $tour_id ) );
$fred = personal_guest( 'fred' );
$stories = array();
$posts = array();
foreach ( array( 'answered' => $ben, 'own' => $fred, 'only_there' => $ben ) as $kind => $commenter ) {
    $stories[ $kind ] = story_test_story( $fred, "Post {$kind}" );
    $posts[ $kind ] = Community_Tour_BuddyPress::post_story_activity( $stories[ $kind ], $fred, array( 'photo_count' => 3 ) );
    $wpdb->insert( "{$prefix}bp_activity", array( 'user_id' => $commenter, 'component' => 'activity', 'type' => 'activity_comment', 'action' => 'commented', 'item_id' => $posts[ $kind ], 'secondary_item_id' => $posts[ $kind ] ) );
}
story_test_story( $ben, 'An answer on the tour as well', array(), $stories['answered'] );
$stream = static fn() => itinerary_column( "SELECT CONCAT( user_id, ' ', REGEXP_REPLACE( action, '<[^>]+>', '' ) ) FROM {$prefix}bp_activity ORDER BY id" );
itinerary_same( array( "{$fred} Fred uploaded 3 photos to Harbour walk", "{$ben} commented", "{$fred} Fred uploaded 3 photos to Harbour walk", "{$fred} commented", "{$fred} Fred uploaded 3 photos to Harbour walk", "{$ben} commented" ), $stream(), 'his posts are in the stream' );
BP_Notifications_Notification::$deleted = array();
$without_fred = array( '0 Community member uploaded 3 photos to Harbour walk', "{$ben} commented", '0 Community member uploaded 3 photos to Harbour walk', "{$ben} commented" );
itinerary_assert( personal_fails( 'fred', "UPDATE {$prefix}ct_stories" ), 'a run that is cut short' );
itinerary_same( $without_fred, $stream(), 'has taken the name and the account out of the post that Ben commented on' );
$report = personal_erase( 'fred' );
itinerary_same( $without_fred, $stream(), 'and the next run leaves the post as it is' );
itinerary_assert( $report['retained'] && str_contains( $report['messages'], '2 posts about stories stay in the activity stream' ), 'which is reported: ' . $report['messages'] );
itinerary_same( array( '0', null ), array_map( static fn( $kind ) => itinerary_value( "SELECT user_id FROM {$prefix}ct_stories WHERE id = %d", $stories[ $kind ] ), array( 'only_there', 'own' ) ), 'a story that was answered only in the stream stays as well, so that its post can go with the tour' );
Community_Tour_BuddyPress::sync_tour_story_activities( $tour_id );
itinerary_same( $without_fred, $stream(), 'a change of the tour\'s settings keeps the comment, too' );
$wpdb->update( "{$prefix}ct_tours", array( 'visibility' => 'private' ), array( 'id' => $tour_id ) );
Community_Tour_BuddyPress::sync_tour_story_activities( $tour_id );
itinerary_same( array(), $stream(), 'unless nobody outside may see the tour any more' );
$wpdb->update( "{$prefix}ct_tours", array( 'visibility' => 'public', 'bp_integration' => 0 ), array( 'id' => $tour_id ) );
foreach ( array( 'user_id', 'secondary_item_id' ) as $column ) {
    itinerary_assert( in_array( array( $column => $fred, 'component_name' => 'community_tour' ), BP_Notifications_Notification::$deleted, true ), "notices go by {$column}" );
}

// A file that the server cannot delete is not lost sight of.
$gita = personal_guest( 'gita' );
$stuck = story_test_photo( 'gita-stuck', $gita, array(), '2024/05' );
ini_set( 'error_log', '/dev/null' );
$report = personal_erase( 'gita' );
ini_restore( 'error_log' );
itinerary_same( array( false, true, true, '0' ), array( $report['removed'], $report['retained'], is_file( $stuck['path'] ), personal_owner( $stuck ) ), 'its row stays' );
itinerary_assert( str_contains( $report['messages'], '1 file could not be deleted from the server' ), 'and somebody is told' );

// Neither is one in a private folder that is out of reach.
$away = story_test_photo( 'gita-away', $gita, array( 'metadata' => '{"storage":{"driver":"protected_local","key":"2026/away.jpg"}}' ) );
$private = ( new Community_Tour_Protected_Local_Media_Storage() )->get_root();
wp_mkdir_p( $private );
rename( $private, "{$private}-away" );
ini_set( 'error_log', '/dev/null' );
$report = personal_erase( 'gita' );
ini_restore( 'error_log' );
rename( "{$private}-away", $private );
itinerary_same( array( true, '0' ), array( str_contains( $report['messages'], '1 file could not be deleted from the server' ), personal_owner( $away ) ), 'its row stays as well' );
$wpdb->delete( "{$prefix}ct_media", array( 'id' => $away['id'] ) );

// A run that is cut short can be started again.
$hugo = personal_guest( 'hugo' );
$hugos = array( story_test_photo( 'hugo-one', $hugo ), story_test_photo( 'hugo-two', $hugo ) );
story_test_story( $hugo, 'Two photos', $hugos );
foreach ( array( 'AS pictures', 'DELETE FROM ' . $prefix . 'ct_media' ) as $moment ) {
    $stop = static function( $query ) use ( $moment ) {
        if ( str_contains( $query, $moment ) ) {
            throw new RuntimeException( 'cut short' );
        }
        return $query;
    };
    add_filter( 'query', $stop );
    try {
        personal_erase( 'hugo' );
        itinerary_assert( false, "the run stops at {$moment}" );
    } catch ( RuntimeException $error ) {
        remove_filter( 'query', $stop );
    }
}
itinerary_same( true, personal_erase( 'hugo' )['removed'], 'the next run goes on' );
itinerary_same( array( null, null, false, false ), array( ...array_map( 'personal_owner', $hugos ), ...array_map( 'is_file', array_column( $hugos, 'path' ) ) ), 'and leaves nothing behind' );

// Waiting mails, unfinished uploads, and more stories than one step takes.
$ines = personal_guest( 'ines' );
for ( $i = 0; $i < 25; $i++ ) {
    story_test_story( $ines, "Between {$i}" );
}
$jobs = new Community_Tour_Notification_Job_Store();
$waiting = array( $jobs->create( array( 'type' => 'mention', 'actor_id' => $ines, 'full_text' => 'By Ines' ) ), $jobs->create( array( 'type' => 'mention', 'actor_id' => $ben, 'full_text' => 'By Ben' ) ) );
$folder = ( new Community_Tour_Protected_Local_Media_Storage() )->get_root() . '/uploads-in-progress';
wp_mkdir_p( $folder );
foreach ( array( 'a' => $ines, 'b' => $ben ) as $letter => $person ) {
    file_put_contents( "{$folder}/" . str_repeat( $letter, 64 ) . '.part', 'half a photo' );
    $wpdb->insert( "{$prefix}ct_upload_reservations", array( 'reservation_key' => str_repeat( $letter, 64 ), 'upload_id' => $letter, 'user_id' => $person, 'tour_id' => $tour_id, 'file_name' => 'x.jpg', 'expected_bytes' => 100, 'expires_at' => time() + 999 ) );
}
personal_erase( 'ines' );
itinerary_same( '0', itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_stories WHERE user_id = %d", $ines ), 'all her stories go' );
itinerary_same( array( null, 'By Ben' ), array( $jobs->get( $waiting[0] ), $jobs->get( $waiting[1] )['full_text'] ), 'nobody gets a mail with her text any more' );
itinerary_same( array( false, true, array( (string) $ben ) ), array( is_file( "{$folder}/" . str_repeat( 'a', 64 ) . '.part' ), is_file( "{$folder}/" . str_repeat( 'b', 64 ) . '.part' ), itinerary_column( "SELECT user_id FROM {$prefix}ct_upload_reservations" ) ), 'her unfinished upload goes, his does not' );

// The export has what people wrote on their photos, and where and when they took them.
$jan = personal_guest( 'jan' );
$taken = story_test_photo( 'jan-photo', $jan, array( 'metadata' => '{"lat":59.9,"lng":10.7,"capturedDate":"2026-09-14","capturedMinutes":545}' ) );
$taken['item'] += array( 'caption' => 'Our <guide>', 'annotations' => array( array( 'text' => 'Here' ) ) );
story_test_story( $jan, 'One photo', array( $taken ) );
$text = html_entity_decode( implode( ' ', array_column( array_merge( ...array_column( array_merge( Community_Tour_Personal_Data_Service::export_stories( 'jan@tours.test' )['data'], Community_Tour_Personal_Data_Service::export_media( 'jan@tours.test' )['data'] ), 'data' ) ), 'value' ) ) );
foreach ( array( 'Our <guide>', '"text":"Here"', '59.9, 10.7', '2026-09-14 09:05' ) as $expected ) {
    itinerary_assert( str_contains( $text, $expected ), "the export has {$expected}: {$text}" );
}

// WordPress refuses to go on when the database does, so that it does not ask for ever.
foreach ( array( 'SELECT reservation_key', "DELETE FROM {$prefix}ct_push_subscriptions", "SELECT * FROM {$prefix}ct_stories", 'SELECT activity.id', "SELECT id FROM {$prefix}ct_stories", "DELETE FROM {$prefix}ct_stories" ) as $query ) {
    itinerary_assert( personal_fails( 'jan', $query ), "a refused query is an error: {$query}" );
}
itinerary_same( array( '1', true ), array( itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_stories WHERE user_id = %d", $jan ), is_file( $taken['path'] ) ), 'and the story and its photo are still there' );
$wpdb->delete( "{$prefix}ct_stories", array( 'user_id' => $jan ) );
itinerary_assert( personal_fails( 'jan', "SELECT * FROM {$prefix}ct_media" ), 'so is one for photos' );
$wpdb->delete( "{$prefix}ct_media", array( 'user_id' => $jan ) );
foreach ( array( "UPDATE {$prefix}ct_docs SET", "UPDATE {$prefix}ct_docs_media", 'SELECT option_name', "SELECT user_id FROM {$prefix}ct_user", "SELECT id FROM {$prefix}ct_tours" ) as $query ) {
    itinerary_assert( personal_fails( 'jan', $query ), "or one in the last step: {$query}" );
}
itinerary_same( $nothing_left, personal_erase( 'jan' ), 'afterwards it works again' );

// Deleting an account erases the person as well, and the form says so before.
require_once ABSPATH . 'wp-admin/includes/user.php';
$warning = static function( int ...$ids ): string {
    ob_start();
    do_action( 'delete_user_form', wp_get_current_user(), $ids );
    return ob_get_clean();
};
itinerary_same( array( true, '' ), array( str_contains( $warning( $dora, $ben ), 'are deleted with the account' ), $warning( $dora ) ), 'the form warns when there are stories or photos' );

// Another plugin that refuses the deletion does so before anything is erased.
$bens_stories = "SELECT COUNT(*) FROM {$prefix}ct_stories WHERE user_id = {$ben}";
$had = itinerary_value( $bens_stories );
$veto = static function() {
    throw new RuntimeException( 'not now' );
};
add_action( 'delete_user', $veto, 2 );
try {
    wp_delete_user( $ben );
} catch ( RuntimeException $error ) {
    itinerary_same( array( 'not now', true, $had ), array( $error->getMessage(), $had > 0, itinerary_value( $bens_stories ) ), 'a refused deletion erases nothing' );
}
remove_action( 'delete_user', $veto, 2 );

// While the database refuses, the account stays, and so does what BuddyPress would delete next.
$refuse = static fn( $query ) => str_starts_with( $query, "DELETE FROM {$prefix}ct_stories" ) ? 'refused' : $query;
$later = 0;
add_action( 'delete_user', static function() use ( &$later ) {
    $later++;
} );
add_filter( 'query', $refuse );
ini_set( 'error_log', '/dev/null' );
$wpdb->suppress_errors( true );
try {
    wp_delete_user( $ben );
    itinerary_assert( false, 'a deletion that cannot finish stops' );
} catch ( RuntimeException $error ) {
    itinerary_assert( str_contains( $error->getMessage(), 'the account was not deleted' ), 'and says why: ' . $error->getMessage() );
}
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
$GLOBALS['current_screen'] = WP_Screen::get( 'users' );
$page = static fn() => static function( $message, $title, $settings ) {
    throw new LogicException( "{$settings['response']} {$message}" );
};
add_filter( 'wp_die_handler', $page );
try {
    wp_delete_user( $ben );
} catch ( LogicException $error ) {
    itinerary_assert( str_starts_with( $error->getMessage(), '500 The stories and photos of this member' ), 'wp-admin shows the reason: ' . $error->getMessage() );
    $page = null;
}
itinerary_same( null, $page, 'on a page of its own' );
remove_all_filters( 'wp_die_handler' );
unset( $GLOBALS['current_screen'] );
$wpdb->suppress_errors( false );
ini_restore( 'error_log' );
remove_filter( 'query', $refuse );
itinerary_same( array( true, 0, $had ), array( (bool) get_userdata( $ben ), $later, itinerary_value( $bens_stories ) ), 'the account and its stories are still there' );

// More stories than one step takes, one of them answered, and a photo on the tour itself.
for ( $i = 0; $i < 25; $i++ ) {
    story_test_story( $ben, "Quay {$i}" );
}
$bens_photos = array( story_test_photo( 'bens-last', $ben ), story_test_photo( 'bens-cover', $ben ) );
$bens_answered = story_test_story( $ben, 'Who is coming?', $bens_photos );
$answer = story_test_story( $anna, 'I am', array(), $bens_answered );
$wpdb->update( "{$prefix}ct_tours", array( 'loading_bg_url' => $bens_photos[1]['item']['url'] ), array( 'id' => $tour_id ) );
wp_delete_user( $ben, $anna );
itinerary_same( array( false, 1 ), array( get_userdata( $ben ), $later ), 'the next attempt deletes the account' );
itinerary_same( array( '0', '0' ), array( itinerary_value( $bens_stories ), itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_media WHERE user_id = {$ben}" ) ), 'with all his stories and photos' );
itinerary_same( array( '0', 'This story was deleted.', 'I am' ), array( itinerary_value( "SELECT user_id FROM {$prefix}ct_stories WHERE id = %d", $bens_answered ), itinerary_value( "SELECT content FROM {$prefix}ct_stories WHERE id = %d", $bens_answered ), itinerary_value( "SELECT content FROM {$prefix}ct_stories WHERE id = %d", $answer ) ), 'an answered one stays empty, with its answer' );
itinerary_same( array( null, false, '0', true ), array( personal_owner( $bens_photos[0] ), is_file( $bens_photos[0]['path'] ), personal_owner( $bens_photos[1] ), is_file( $bens_photos[1]['path'] ) ), 'only the photo of the tour stays, without a name' );
itinerary_same( array( (string) $anna ), itinerary_column( "SELECT user_id FROM {$prefix}ct_user_notification_settings" ), 'his choices go with the account' );
foreach ( array( 'ct_tour_bookmarks', 'ct_story_batch_drafts', 'ct_push_subscriptions', 'ct_story_likes', 'ct_upload_reservations' ) as $table ) {
    itinerary_same( array(), itinerary_column( "SELECT user_id FROM {$prefix}{$table}" ), "{$table} is empty" );
}

echo "Personal data checks passed.\n";
