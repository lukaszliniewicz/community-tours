<?php
/**
 * Deleting stories and photos, and reporting stories, in a real WordPress.
 */

declare( strict_types=1 );

/** Only reports are limited here. */
function iarf_rate_limit_identity( $bucket, $identity, $limit ) {
    static $counts = array();
    if ( 'story_report' !== $bucket ) {
        return false;
    }
    $counts[ $identity ] = ( $counts[ $identity ] ?? 0 ) + 1;
    return $counts[ $identity ] > $limit ? new WP_Error( 'rate_limited', 'Too many requests.', array( 'status' => 429 ) ) : false;
}

require __DIR__ . '/support/itinerary-support.php';
require __DIR__ . '/support/story-support.php';
itinerary_start_plugin();
$prefix = $wpdb->prefix;

$people = array();
foreach ( array( 'anna', 'ben', 'olga', 'guest' ) as $name ) {
    $people[ $name ] = wp_insert_user( array( 'user_login' => $name, 'user_pass' => 'x', 'user_email' => "{$name}@tours.test", 'display_name' => ucfirst( $name ) ) );
}
list( 'anna' => $anna, 'ben' => $ben, 'olga' => $olga, 'guest' => $guest ) = $people;
$tour_id = itinerary_rest( 'POST', '/tours', array( 'name' => 'Harbour walk', 'visibility' => 'public', 'allowed_editors' => (string) $olga, 'allowed_participants' => "{$anna},{$ben}" ) )['id'];

/** @return array{0:int, 1:array} The status and the answer. */
function as_person( int $user_id, string $method, string $route, ?array $body = null ): array {
    wp_set_current_user( $user_id );
    $answer = itinerary_rest( $method, $route, $body, $status );
    return array( $status, $answer );
}
function photo_exists( array $photo ): bool {
    $has_file = is_file( $photo['path'] );
    itinerary_same( $has_file, null !== itinerary_value( "SELECT id FROM {$GLOBALS['wpdb']->prefix}ct_media WHERE id = %d", $photo['id'] ), 'a photo and its row go together' );
    return $has_file;
}
function story_of( int $user_id, int $story_id ): array {
    list( , $stories ) = as_person( $user_id, 'GET', "/tours/{$GLOBALS['tour_id']}/stories" );
    return array_values( array_filter( $stories, static fn( $story ) => (int) $story['id'] === $story_id ) )[0];
}

// A photo goes with its story, unless something else needs it or somebody else sent it.
$photos = array(
    'own'      => story_test_photo( 'own', $anna ),
    'twice'    => story_test_photo( 'twice', $anna ),
    'starred'  => story_test_photo( 'starred', $anna, array( 'is_protected' => 1 ) ),
    'by_olga'  => story_test_photo( 'by-olga', $olga ),
    'by_ben'   => story_test_photo( 'by-ben', $ben ),
    'help'     => story_test_photo( 'help', $anna ),
    'draft'    => story_test_photo( 'draft', $anna ),
    'nobodys'  => story_test_photo( 'nobodys', 0 ),
);
$wpdb->insert( "{$prefix}ct_docs", array( 'scope' => 'global', 'tour_id' => 0, 'markdown' => $photos['help']['item']['url'] ) );
$wpdb->insert( "{$prefix}ct_story_batch_drafts", array( 'user_id' => $anna, 'tour_id' => $tour_id, 'title' => 'Draft', 'state' => '{}', 'media_ids' => (string) $photos['draft']['id'] ) );
$other_story = story_test_story( $anna, 'Shows one of them too', array( $photos['twice'] ) );
$story = story_test_story( $anna, 'All of them', array_values( array_diff_key( $photos, array( 'by_ben' => 1 ) ) ) );
$reply = story_test_story( $ben, 'Mine', array( $photos['by_ben'] ), $story );
$wpdb->insert( "{$prefix}ct_story_likes", array( 'story_id' => $reply, 'user_id' => $anna ) );
$wpdb->insert( "{$prefix}ct_story_reports", array( 'story_id' => $reply, 'tour_id' => $tour_id, 'user_id' => $guest, 'reason' => 'Rude' ) );
itinerary_same( 403, as_person( $ben, 'DELETE', "/stories/{$story}" )[0], 'nobody else can delete a story' );
itinerary_same( array( 200, array( 'success' => true, 'photos_kept' => 5 ) ), as_person( $anna, 'DELETE', "/stories/{$story}" ), 'the author can, and hears how many photos stay' );
itinerary_same(
    array( 'own' => false, 'twice' => true, 'starred' => true, 'by_olga' => true, 'by_ben' => false, 'help' => true, 'draft' => true, 'nobodys' => false ),
    array_map( 'photo_exists', $photos ),
    'only photos that nothing needs are deleted'
);
itinerary_same( array( '0', '0', '0' ), array( itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_stories WHERE id IN (%d, %d)", $story, $reply ), itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_story_likes" ), itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_story_reports" ) ), 'replies, likes and reports go with the story' );

// One photo can be taken out for good.
$first = story_test_photo( 'first', $anna );
$second = story_test_photo( 'second', $anna );
$unseen = story_test_photo( 'unseen', $anna );
$story = story_test_story( $anna, 'Three', array( $first, $second, $unseen ) );
itinerary_same( array( 200, array( 'success' => true, 'photos_kept' => 0 ) ), as_person( $anna, 'PUT', "/stories/{$story}", array( 'media' => array( $second['item'] ), 'removed_media_ids' => array( $first['id'], $second['id'] ) ) ), 'a photo is deleted from a story' );
itinerary_same( array( false, true, true ), array_map( 'photo_exists', array( $first, $second, $unseen ) ), 'one that is still there, or that an old page did not know, is not' );
itinerary_same( 400, as_person( $anna, 'PUT', "/stories/{$story}", array( 'content' => '', 'media' => array(), 'removed_media_ids' => array( $second['id'] ) ) )[0], 'a story cannot be emptied' );
itinerary_same( true, photo_exists( $second ), 'and a refused edit deletes nothing' );
as_person( $anna, 'PUT', "/stories/{$story}", array( 'content' => 'Only text', 'removed_media_ids' => array( $second['id'] ) ) );
itinerary_same( true, photo_exists( $second ), 'neither does one that leaves the photos alone' );
as_person( $anna, 'PUT', "/stories/{$story}", array( 'media' => array() ) );
itinerary_same( true, photo_exists( $second ), 'an older version of the app deletes no files' );

// Two people save at the same moment: a photo that one of them deletes does not come back.
$story = story_test_story( $anna, 'Both of us', array( $second ) );
$meanwhile = static function( $query ) use ( $wpdb, $prefix, $story, &$meanwhile ) {
    if ( 'START TRANSACTION' === $query ) {
        remove_filter( 'query', $meanwhile );
        $wpdb->update( "{$prefix}ct_stories", array( 'media' => '[]' ), array( 'id' => $story ) );
    }
    return $query;
};
add_filter( 'query', $meanwhile );
itinerary_same( 409, as_person( $olga, 'PUT', "/stories/{$story}", array( 'media' => array( array( 'caption' => 'New' ) + $second['item'] ) ) )[0], 'the second save is refused' );
itinerary_same( '[]', itinerary_value( "SELECT media FROM {$prefix}ct_stories WHERE id = %d", $story ), 'and the photo stays out of the story' );

// The library.
$stop_photo = story_test_photo( 'stop', $anna );
itinerary_rest( 'GET', '/tours' );
wp_set_current_user( 1 );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'title' => 'Day', 'stops' => array( array( 'title' => 'Harbour', 'coords' => array( 60.39, 5.32 ), 'media' => array( $stop_photo['item'] ) ) ) ) ) ), $status );
itinerary_same( 200, $status, 'the tour shows a photo' );
story_test_story( $anna, 'And so does a story', array( $stop_photo ) );
itinerary_same( array( 401, 403 ), array( as_person( 0, 'DELETE', "/media/{$second['id']}" )[0], as_person( $ben, 'DELETE', "/media/{$second['id']}" )[0] ), 'strangers cannot delete a photo' );
list( $status, $refusal ) = as_person( $olga, 'DELETE', "/media/{$stop_photo['id']}" );
itinerary_same( array( 409, 'This is still used by a stop and a story, so it was not deleted. Take it out there first.' ), array( $status, $refusal['message'] ), 'a photo in use is refused, with the place' );
itinerary_same( array( 409, 'This is still used by a draft of a story, so it was not deleted. Take it out there first.' ), array( as_person( $anna, 'DELETE', "/media/{$photos['draft']['id']}" )[0], as_person( $anna, 'DELETE', "/media/{$photos['draft']['id']}" )[1]['message'] ), 'a draft counts as well' );
list( , $library ) = as_person( $olga, 'GET', "/media?tour_id={$tour_id}" );
itinerary_same( array( true ), array_values( array_unique( array_column( $library['items'] ?? $library, 'can_delete' ) ) ), 'an organiser can delete whatever belongs to the tour' );
itinerary_same( array( 200, 200, 404 ), array( as_person( $olga, 'DELETE', "/media/{$second['id']}" )[0], as_person( $anna, 'DELETE', "/media/{$photos['starred']['id']}" )[0], as_person( $olga, 'DELETE', "/media/{$second['id']}" )[0] ), 'an unused photo can be deleted, once, with a star or without' );
itinerary_same( array( false, false ), array_map( 'photo_exists', array( $second, $photos['starred'] ) ), 'and is gone' );
$loose = story_test_photo( 'loose', $anna, array( 'tour_id' => 0 ) );
itinerary_same( 403, as_person( $olga, 'DELETE', "/media/{$loose['id']}" )[0], 'a photo outside the tour belongs to whoever sent it' );

// Old places name a photo by its address only, and JSON spells é in its own way.
$cafe = story_test_photo( 'café', $anna );
$address = itinerary_value( "SELECT file_url FROM {$prefix}ct_media WHERE id = %d", $cafe['id'] );
$old_stop = (int) itinerary_value( "SELECT MIN(id) FROM {$prefix}ct_tour_stops WHERE tour_id = %d", $tour_id );
$old_media = itinerary_value( "SELECT media FROM {$prefix}ct_tour_stops WHERE id = %d", $old_stop );
$wpdb->update( "{$prefix}ct_tour_stops", array( 'media' => wp_json_encode( array( array( 'url' => $address, 'type' => 'image' ) ) ) ), array( 'id' => $old_stop ) );
itinerary_same( array( true, 409 ), array( str_contains( itinerary_value( "SELECT media FROM {$prefix}ct_tour_stops WHERE id = %d", $old_stop ), 'caf\\u00e9' ), as_person( $olga, 'DELETE', "/media/{$cafe['id']}" )[0] ), 'a photo with an accent in its name is found there too' );
$wpdb->update( "{$prefix}ct_tour_stops", array( 'media' => $old_media ), array( 'id' => $old_stop ) );

// A database that does not answer deletes nothing.
$break = static fn( $query ) => str_contains( $query, 'ct_docs_media' ) ? 'NOT SQL' : $query;
$careful = story_test_story( $anna, 'Careful', array( $unseen ) );
add_filter( 'query', $break );
$wpdb->suppress_errors( true );
$answers = array( as_person( $anna, 'DELETE', "/media/{$unseen['id']}" )[0], as_person( $anna, 'DELETE', "/stories/{$careful}" ) );
$wpdb->suppress_errors( false );
remove_filter( 'query', $break );
itinerary_same( array( 503, array( 200, array( 'success' => true, 'photos_kept' => 1 ) ) ), $answers, 'if the places cannot be read, the photo stays' );
itinerary_same( true, photo_exists( $unseen ), 'really' );

// Reporting, also without an account.
$story = story_test_story( $anna, 'Something rude' );
$hidden = story_test_story( $anna, 'For participants' );
$wpdb->update( "{$prefix}ct_stories", array( 'visibility' => 'participants_only' ), array( 'id' => $hidden ) );
$report = static fn( int $user_id, $reason, int $about = 0 ) => as_person( $user_id, 'POST', '/stories/' . ( $about ?: $story ) . '/report', array( 'reason' => $reason ) )[0];
itinerary_same( array( 400, 400, 400 ), array( $report( $ben, '  ' ), $report( $ben, null ), $report( $ben, array( 'x' ) ) ), 'a report needs a reason' );
itinerary_same( array( 401, 403, 403 ), array( $report( 0, 'x', $hidden ), $report( $guest, 'x', $hidden ), $report( $guest, 'x', 99999 ) ), 'only stories one can read can be reported' );
itinerary_same( array( 200, 200, 200, 200 ), array( $report( $ben, "Rude\nand <b>untrue</b>" ), $report( $ben, "Rude,\nafter all" ), $report( 0, 'Call me: 123' ), $report( 0, str_repeat( 'é', 3000 ) ) ), 'members and visitors can report' );
itinerary_same( array( "{$ben}:Rude,\nafter all", '0:Call me: 123', '0:' . str_repeat( 'é', 1000 ) ), itinerary_column( "SELECT CONCAT( user_id, ':', reason ) FROM {$prefix}ct_story_reports ORDER BY id" ), 'a second report of a member replaces the first' );

itinerary_same( array( false, false ), array( array_key_exists( 'reports', story_of( 0, $story ) ), array_key_exists( 'user_has_reported', story_of( 0, $story ) ) ), 'visitors see nothing of it' );
itinerary_same( array( false, false ), array( array_key_exists( 'reports', story_of( $anna, $story ) ), story_of( $anna, $story )['user_has_reported'] ), 'nor does the author' );
itinerary_same( array( false, true ), array( array_key_exists( 'reports', story_of( $ben, $story ) ), story_of( $ben, $story )['user_has_reported'] ), 'a member sees that they reported it' );
itinerary_same( array( 'Ben', 'A visitor', 'A visitor' ), array_column( story_of( $olga, $story )['reports'], 'author_name' ), 'organisers see who and why' );
$own = story_test_story( $olga, 'By the organiser' );
$report( $ben, 'Too long', $own );
itinerary_same( array( array( '', 'Too long' ), array( 'Ben', 'Too long' ) ), array_map( static fn( $person ) => array( story_of( $person, $own )['reports'][0]['author_name'], story_of( $person, $own )['reports'][0]['reason'] ), array( $olga, 1 ) ), 'but not who reported a story of their own' );

$quiet = story_test_story( $ben, 'Nothing wrong here' );
$bad_reply = story_test_story( $ben, 'Rude reply', array(), $quiet );
$fine = story_test_story( $ben, 'Nor here' );
$report( $guest, 'The reply', $bad_reply );
$listed = static fn( int $user_id ) => array_map( 'intval', array_column( as_person( $user_id, 'GET', "/tours/{$tour_id}/stories?reported=1" )[1], 'id' ) );
itinerary_same( array( $story, $own, $quiet, $bad_reply ), ( static function( $ids ) { sort( $ids ); return $ids; } )( $listed( $olga ) ), 'organisers can list whole conversations with a report' );
itinerary_assert( in_array( $fine, $listed( $anna ), true ) && in_array( $fine, $listed( 0 ), true ), 'others get the ordinary list, which tells them nothing' );

itinerary_same( array( 401, 403, 403 ), array( as_person( 0, 'DELETE', "/stories/{$story}/report" )[0], as_person( $anna, 'DELETE', "/stories/{$story}/report" )[0], as_person( $ben, 'DELETE', "/stories/{$story}/report" )[0] ), 'only organisers can set reports aside' );
itinerary_same( array( 200, array(), false ), array( as_person( $olga, 'DELETE', "/stories/{$story}/report" )[0], story_of( $olga, $story )['reports'], story_of( $ben, $story )['user_has_reported'] ), 'then nothing of them is left' );

// Nobody can flood the organisers.
for ( $i = 0; $i < 25; $i++ ) {
    $_SERVER['REMOTE_ADDR'] = "10.0.0.{$i}";
    $report( 0, "Visitor {$i}" );
}
itinerary_same( '20', itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_story_reports WHERE story_id = %d", $story ), 'a story collects twenty reports at most' );
$report( $guest, 'A member' );
itinerary_same( array( '20', '1', 'Visitor 1' ), array( itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_story_reports WHERE story_id = %d", $story ), itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_story_reports WHERE story_id = %d AND user_id = %d", $story, $guest ), itinerary_value( "SELECT reason FROM {$prefix}ct_story_reports WHERE story_id = %d ORDER BY id LIMIT 1", $story ) ), 'but a member is always heard, in the place of the oldest visitor' );
$_SERVER['REMOTE_ADDR'] = '10.0.1.1';
$answers = array_map( static fn( $i ) => $report( 0, "Again {$i}", $quiet ), range( 1, 11 ) );
itinerary_same( array( 200, 429 ), array( $answers[9], $answers[10] ), 'and one address can send ten in an hour' );

// Reports go with the tour.
wp_set_current_user( 1 );
itinerary_rest( 'DELETE', "/tours/{$tour_id}", null, $status );
itinerary_same( array( 200, '0' ), array( $status, itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_story_reports" ) ), 'no report outlives its tour' );

echo "Deleting and reporting passed.\n";
