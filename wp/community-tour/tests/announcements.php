<?php
/**
 * Writing, reading and deleting announcements in a real WordPress.
 */

declare( strict_types=1 );

/** Only announcements are limited here. */
function iarf_rate_limit_identity( $bucket, $identity, $limit ) {
    static $counts = array();
    if ( 'announcement' !== $bucket ) {
        return false;
    }
    $counts[ $identity ] = ( $counts[ $identity ] ?? 0 ) + 1;
    return $counts[ $identity ] > $limit ? new WP_Error( 'rate_limited', 'Too many requests.', array( 'status' => 429 ) ) : false;
}

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();
$prefix = $wpdb->prefix;

$people = array();
foreach ( array( 'anna', 'olga', 'guest' ) as $name ) {
    $people[ $name ] = wp_insert_user( array( 'user_login' => $name, 'user_pass' => 'x', 'user_email' => "{$name}@tours.test", 'display_name' => ucfirst( $name ) ) );
}
list( 'anna' => $anna, 'olga' => $olga, 'guest' => $guest ) = $people;
wp_set_current_user( 1 );
$new_tour = static fn( $name ) => itinerary_rest( 'POST', '/tours', array( 'name' => $name, 'visibility' => 'public', 'allowed_editors' => (string) $olga, 'allowed_participants' => (string) $anna ) )['id'];
$tour_id = $new_tour( 'Harbour walk' );
$other_tour = $new_tour( 'Another walk' );
$route = "/tours/{$tour_id}/announcements";

/** @return array{0:int, 1:array} The status and the answer. */
function as_person( int $user_id, string $method, string $route, ?array $body = null ): array {
    wp_set_current_user( $user_id );
    $answer = itinerary_rest( $method, $route, $body, $status );
    return array( $status, $answer );
}
/** What somebody finds in the tour, the newest first. */
function read_by( int $user_id ): array {
    $in_tour = as_person( $user_id, 'GET', "/tours/{$GLOBALS['tour_id']}" )[1]['announcements'];
    itinerary_same( $in_tour, as_person( $user_id, 'GET', $GLOBALS['route'] )[1]['announcements'], 'the list and the tour agree' );
    return array_column( $in_tour, 'message' );
}

// Only organisers write, and only what makes sense.
itinerary_same( array( 401, 403, 403 ), array( as_person( 0, 'POST', $route, array( 'message' => 'x' ) )[0], as_person( $guest, 'POST', $route, array( 'message' => 'x' ) )[0], as_person( $anna, 'POST', $route, array( 'message' => 'x' ) )[0] ), 'nobody but an organiser can announce something' );
foreach ( array(
    'nothing'         => array(),
    'only spaces'     => array( 'message' => " \n\t " ),
    'a list'          => array( 'message' => array( 'x' ) ),
    'too long'        => array( 'message' => str_repeat( 'é', 501 ) ),
    'over already'    => array( 'message' => 'x', 'pinned_until' => '2020-01-01T10:00:00Z' ),
    'no time'         => array( 'message' => 'x', 'pinned_until' => 'tomorrow' ),
    'unknown readers' => array( 'message' => 'x', 'audience' => 'friends' ),
) as $what => $body ) {
    itinerary_same( 400, as_person( $olga, 'POST', $route, $body )[0], "refused: {$what}" );
}
itinerary_same( '0', itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_announcements" ), 'and nothing was saved' );

// The text stays as it was written, and the time means the same moment everywhere.
$text = "Coach at 08:30 <b>sharp</b> & not 09:00 👩‍👩‍👧\nhttps://maps.test/?q=1%2C2";
$tomorrow = time() + DAY_IN_SECONDS;
list( $status, $sent ) = as_person( $olga, 'POST', $route, array( 'message' => str_replace( "\n", "\r\n", "  {$text}\x07 " ), 'pinned_until' => gmdate( 'Y-m-d\TH:i:s', $tomorrow + 9 * HOUR_IN_SECONDS ) . '+09:00' ) );
itinerary_same( array( 200, $text, 'participants', 'Olga', gmdate( 'Y-m-d\TH:i:s\Z', $tomorrow ), 1 ), array( $status, $sent['message'], $sent['audience'], $sent['author_name'], $sent['pinned_until'], $sent['recipients'] ), 'an announcement' );
itinerary_same( true, abs( strtotime( $sent['created_at'] ) - time() ) < 60, 'with the time it was written' );
itinerary_same( $sent['id'], as_person( $olga, 'POST', $route, array( 'message' => $text, 'pinned_until' => $sent['pinned_until'] ) )[1]['id'], 'a second click writes nothing new' );
itinerary_same( 409, as_person( $olga, 'POST', $route, array( 'message' => $text ) )[0], 'and does not pass for a change of the settings' );
as_person( 1, 'POST', $route, array( 'message' => 'Everybody is welcome tonight', 'audience' => 'everyone' ) );

// The notice on the site keeps every word, and makes no tags where it is printed as it is.
$notice = static function( string $message ) use ( $wpdb, $sent ): array {
    $wpdb->update( "{$wpdb->prefix}ct_announcements", array( 'message' => $message ), array( 'id' => $sent['id'] ) );
    $format = static fn( $format ) => ( new ReflectionClass( 'Community_Tour_BuddyPress' ) )->newInstanceWithoutConstructor()->format_notification( '', $sent['id'], 0, 1, $format, 'announcement', Community_Tour_Notification_Service::COMPONENT );
    return array( $format( 'array' )['text'], $format( 'string' ) );
};
list( $plain, $html ) = $notice( 'Lunch is <30 minutes, <b>sharp</b>' );
itinerary_same( 'Announcement for Harbour walk: Lunch is <30 minutes, < b>sharp< /b>', $plain, 'a notice' );
itinerary_same( true, str_contains( $html, 'Lunch is &lt;30 minutes, &lt; b&gt;sharp' ), 'and the same as a link' );
$notice( $text );

// Who reads what.
itinerary_same( array( 'Everybody is welcome tonight', $text ), read_by( $anna ), 'a participant reads both' );
itinerary_same( array( 'Everybody is welcome tonight', $text ), read_by( $olga ), 'so does an organiser' );
itinerary_same( array( 'Everybody is welcome tonight' ), read_by( $guest ), 'somebody else only what is for everybody' );
itinerary_same( array( 'Everybody is welcome tonight' ), read_by( 0 ), 'and so does a visitor' );
itinerary_same( array( 1, false ), array( as_person( $olga, 'GET', $route )[1]['recipients'], isset( as_person( $anna, 'GET', $route )[1]['recipients'] ) ), 'only organisers learn how many people there are' );
$wpdb->update( "{$prefix}ct_tours", array( 'visibility' => 'participants_only' ), array( 'id' => $tour_id ) );
itinerary_same( array( 403, 403, 200 ), array( as_person( 0, 'GET', $route )[0], as_person( $guest, 'GET', $route )[0], as_person( $anna, 'GET', $route )[0] ), 'a closed tour keeps its announcements to itself' );
$wpdb->update( "{$prefix}ct_tours", array( 'visibility' => 'public' ), array( 'id' => $tour_id ) );

// Switched off.
itinerary_same( array( 'notify_announcements' => 1 ), array_intersect_key( as_person( $anna, 'GET', '/users/me/settings' )[1], array( 'notify_announcements' => 1 ) ), 'announcements are on at first' );
as_person( $anna, 'PUT', '/users/me/settings', array( 'notify_announcements' => 0 ) );
$settings = as_person( $anna, 'GET', '/users/me/settings' )[1];
itinerary_same( array( 0, 1, 1, 1 ), array( $settings['notify_announcements'], $settings['notify_mentions'], $settings['notify_likes'], $settings['notify_new_story'] ), 'and can be switched off without the others' );
as_person( $anna, 'PUT', '/users/me/settings', array( 'notify_likes' => 0 ) );
itinerary_same( 0, as_person( $anna, 'GET', '/users/me/settings' )[1]['notify_announcements'], 'an older page that does not know them leaves them alone' );
itinerary_same( 0, as_person( $olga, 'GET', $route )[1]['recipients'], 'then nobody is left to tell' );

// Deleting.
itinerary_same( array( 401, 403 ), array( as_person( 0, 'DELETE', "{$route}/{$sent['id']}" )[0], as_person( $anna, 'DELETE', "{$route}/{$sent['id']}" )[0] ), 'nobody else can delete one' );
as_person( $olga, 'DELETE', "/tours/{$other_tour}/announcements/{$sent['id']}" );
itinerary_same( 2, count( read_by( $anna ) ), 'nor through another tour' );
itinerary_same( array( 200, 200 ), array( as_person( $olga, 'DELETE', "{$route}/{$sent['id']}" )[0], as_person( $olga, 'DELETE', "{$route}/{$sent['id']}" )[0] ), 'an organiser can, and a second click does no harm' );
itinerary_same( array( 'Everybody is welcome tonight' ), read_by( $anna ), 'and it is gone' );

// Ten in an hour are enough, for each tour.
$statuses = array();
for ( $i = 0; $i < 10; $i++ ) {
    $statuses[] = as_person( $olga, 'POST', $route, array( 'message' => "Number {$i}" ) )[0];
}
itinerary_same( array( 200 => 8, 429 => 2 ), array_count_values( $statuses ), 'a tour cannot flood its people' );
itinerary_same( 200, as_person( $olga, 'POST', "/tours/{$other_tour}/announcements", array( 'message' => 'Hello' ) )[0], 'another tour still can write' );

// A copy starts without them, and nothing outlives its tour.
wp_set_current_user( 1 );
itinerary_rest( 'DELETE', "/tours/{$tour_id}", null, $status );
itinerary_same( array( 200, array( 'Hello' ) ), array( $status, itinerary_column( "SELECT message FROM {$prefix}ct_announcements" ) ), 'announcements go with their tour' );

fwrite( STDOUT, "Announcement tests passed.\n" );
