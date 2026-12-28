<?php
/**
 * Changing days and stops with the tools of AI assistants: only what is named changes.
 */

declare( strict_types=1 );

require __DIR__ . '/support/mcp-support.php';

$id = array( 'tour_id' => mcp_data( 'tour_create', array( 'name' => 'Round trip' ) )['tour_id'] );
$at = static fn( $title, $more = array() ) => array( 'title' => $title, 'lat' => 60.0, 'lng' => 5.0 ) + $more;
$revision = mcp_data( 'tour_get', $id )['revision'];
$edit = static function( array $changes ) use ( $id, &$revision ): array {
    $saved = mcp_data( 'itinerary_edit', $id + array( 'revision' => $revision ) + $changes );
    $revision = $saved['revision'] ?? $revision;
    return $saved;
};
$plan = static fn() => array_map( static fn( $day ) => array( $day['title'] ?? '' => array_column( $day['stops'], 'title' ) ), mcp_data( 'tour_get', $id )['days'] );
$stored = static fn( $stop_id ) => array_column( array_merge( ...array_column( itinerary_rest( 'GET', "/tours/{$id['tour_id']}/itinerary" ), 'stops' ) ), null, 'id' )[ $stop_id ];

$made = $edit( array( 'days' => array(
    array( 'title' => 'One', 'stops' => array( $at( 'a' ), $at( 'b' ), $at( 'c' ) ) ),
    array( 'title' => 'Two', 'stops' => array( $at( 'd' ) ) ),
    array( 'title' => 'Three' ),
) ) );
list( $a, $b, $c, $d ) = array_column( $made['new_stops'], 'stop_id' );

// Moving.
$edit( array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $c, 'position' => 1 ) ) ) ) ) );
itinerary_same( array( array( 'One' => array( 'c', 'a', 'b' ) ), array( 'Two' => array( 'd' ) ), array( 'Three' => array() ) ), $plan(), 'a stop moves to the front' );
$edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $a, 'position' => 1 ), $at( 'e' ) ) ) ) ) );
itinerary_same( array( array( 'One' => array( 'c', 'b' ) ), array( 'Two' => array( 'a', 'd', 'e' ) ), array( 'Three' => array() ) ), $plan(), 'a stop moves to another day, and one is added there' );
$edit( array( 'days' => array( array( 'day' => 3, 'position' => 1 ), array( 'day' => 1, 'title' => 'Uno' ) ) ) );
itinerary_same( array( array( 'Three' => array() ), array( 'Uno' => array( 'c', 'b' ) ), array( 'Two' => array( 'a', 'd', 'e' ) ) ), $plan(), 'days move, and are named by the number they had before' );
$edit( array( 'days' => array( array( 'title' => 'Zero', 'position' => 2, 'stops' => array( array( 'stop_id' => $b ) ) ) ) ) );
itinerary_same( array( array( 'Three' => array() ), array( 'Zero' => array( 'b' ) ), array( 'Uno' => array( 'c' ) ), array( 'Two' => array( 'a', 'd', 'e' ) ) ), $plan(), 'a new day between the others takes over a stop' );

// Deleting asks first, and takes only what is named.
$asked = mcp_data( 'itinerary_edit', $id + array( 'revision' => $revision, 'delete_days' => array( 4 ), 'delete_stops' => array( $c ), 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $a ) ) ) ) ) );
itinerary_same( 'Delete day 4 with its 2 stops and 1 stop. Stories about deleted stops stay with the tour.', $asked['would'], 'what would be deleted is said in words' );
itinerary_same( array( array( 'day' => 4, 'title' => 'Two' ), array( 'stop_id' => $c, 'title' => 'c' ) ), $asked['deleted'], 'and by name' );
itinerary_same( 4, count( $plan() ), 'nothing has happened yet' );
$edit( array( 'delete_days' => array( 4 ), 'delete_stops' => array( $c ), 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $a ) ) ) ), 'confirm' => true ) );
itinerary_same( array( array( 'Three' => array() ), array( 'Zero' => array( 'b', 'a' ) ), array( 'Uno' => array() ) ), $plan(), 'a stop that moved away first is kept' );

// Changing one thing leaves the others.
$photo = mcp_data( 'photo_add', $id + array( 'address' => 'https://photos.test/1.jpg' ) )['photo_id'];
$edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $b, 'description' => '<p>Ask <strong>twice</strong></p>', 'check_in' => '2027-09-10', 'extra_fields' => array( 'dress' => 'warm' ), 'start_time' => '09:00', 'end_time' => '10:00', 'photos' => array( array( 'photo_id' => $photo, 'caption' => 'One' ) ), 'documents' => array( array( 'title' => 'Ticket', 'url' => 'https://files.test/t.pdf', 'only_with_login' => true ) ), 'transport_to_next' => array( 'mode' => 'ferry', 'duration' => '1 h' ) ) ) ) ) ) );
$drawn = array( 'type' => 'arrow', 'x' => 1 );
$media = json_decode( itinerary_value( "SELECT media FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $b ), true );
$wpdb->update( "{$wpdb->prefix}ct_tour_stops", array( 'media' => wp_json_encode( array( array( 'annotations' => array( $drawn ) ) + $media[0] ) ), 'time_string' => '9:00 AM - 10:00 am' ), array( 'id' => $b ) );
$changed = $edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $b, 'phone' => '55', 'start_time' => '09:30', 'photos' => array( array( 'photo_id' => $photo, 'caption' => 'Two' ) ), 'transport_to_next' => array( 'notes' => 'Deck 3' ) ) ) ) ) ) );
$stop = $stored( $b );
itinerary_same( array( '55', '2027-09-10', 'warm' ), array_map( static fn( $key ) => $stop['custom_data'][ $key ], array( 'accommodation_phone', 'accommodation_check_in', 'dress' ) ), 'details that were not named stay' );
itinerary_same( array( 'ferry', '1 h', 'Deck 3' ), array_map( static fn( $key ) => $stop['transit_to_next'][ $key ], array( 'mode', 'duration', 'notes' ) ), 'so does the transport' );
itinerary_same( array( 'Two', array( $drawn ) ), array( $stop['media'][0]['caption'], $stop['media'][0]['annotations'] ?? null ), 'and what was drawn on a photo' );
itinerary_same( array( '09:30', '' ), array( $stop['start_time'], (string) $stop['time_string'] ), 'words that repeat the old time go' );
itinerary_same( array( 'stop_id' => $b, 'start_time' => '09:00', 'photos' => array( array( 'photo_id' => $photo, 'kind' => 'photo', 'caption' => 'One' ) ) ), array_intersect_key( $changed['before'][0], array_flip( array( 'stop_id', 'start_time', 'photos' ) ) ), 'the answer has what was there before' );
$edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $b, 'transport_to_next' => array( 'mode' => 'none' ), 'time_note' => 'early' ) ) ) ) ) );
itinerary_same( array( true, 'early', '<p>Ask <strong>twice</strong></p>' ), array( empty( $stored( $b )['transit_to_next']['enabled'] ), $stored( $b )['time_string'], $stored( $b )['desc'] ), 'transport can be removed' );
$again = mcp_data( 'stop_get', $id + array( 'stop_ids' => array( $b ), 'for_editing' => true ) )['stops'][0];
itinerary_same( array( '<p>Ask <strong>twice</strong></p>', array( array( 'title' => 'Ticket', 'url' => 'https://files.test/t.pdf', 'only_with_login' => true ) ) ), array( $again['description'], $again['documents'] ), 'an organiser reads what is stored' );

// Warnings.
$warned = $edit( array( 'days' => array( array( 'day' => 3, 'stops' => array(
    array( 'title' => 'Nowhere' ),
    $at( 'Late', array( 'start_time' => '18:00' ) ),
    array( 'title' => 'Far', 'lat' => 10, 'lng' => 5, 'start_time' => '12:00', 'end_time' => '11:00' ),
) ) ) ) )['warnings'];
itinerary_same( 4, count( $warned ), 'four things to look at: ' . wp_json_encode( $warned ) );
foreach ( array( 'no place on the map', 'before the stop that comes first (18:00)', 'ends before it starts', 'km from "Late"' ) as $index => $words ) {
    itinerary_assert( str_contains( $warned[ $index ], $words ), "a warning: {$words}" );
}
itinerary_same( false, isset( $edit( array( 'days' => array( array( 'day' => 3, 'title' => 'Dos' ) ) ) )['warnings'] ), 'what did not change is not mentioned again' );

// Mistakes change nothing.
$before = $plan();
$wrong = array(
    'nothing_to_change' => array(),
    'unknown_days'      => array( 'days' => array( array( 'day' => 9, 'title' => 'x' ) ) ),
    'unknown_stops'     => array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => 999 ) ) ) ) ),
    'stop_named_twice'  => array( 'delete_stops' => array( $a ), 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $a ) ) ) ) ),
    'missing_title'     => array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'lat' => 1, 'lng' => 1 ) ) ) ) ),
    'incomplete_place'  => array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'title' => 'x', 'lat' => 1 ) ) ) ) ),
    'unknown_date'      => array( 'days' => array( array( 'day' => 1, 'date' => '2027-02-30' ) ) ),
    'unknown_photo'     => array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'title' => 'x', 'photos' => array( array( 'address' => 'https://elsewhere.test/x.jpg' ) ) ) ) ) ) ),
);
foreach ( $wrong as $code => $changes ) {
    itinerary_same( $code, mcp_error( 'itinerary_edit', $id + array( 'revision' => $revision ) + $changes ), "a mistake: {$code}" );
}
itinerary_same( 'tour_changed', mcp_error( 'itinerary_edit', $id + array( 'revision' => $revision - 1, 'days' => array( array( 'title' => 'x' ) ) ) ), 'an old revision' );
itinerary_same( $before, $plan(), 'nothing has changed' );

// Mentions are quiet unless the person wants a message to go out.
list( 'ada' => $ada ) = mcp_people( array( 'ada' ) );
$shared = mcp_data( 'sharing_update', $id + array( 'revision' => $revision, 'add_participants' => array( $ada ), 'confirm' => true ) );
$revision = $shared['revision'];
$told = 0;
add_action( 'schedule_event', static function( $event ) use ( &$told ) {
    $told += Community_Tour_Notification_Service::MENTION_FANOUT_HOOK === $event->hook ? 1 : 0;
    return $event;
} );
$edit( array( 'days' => array( array( 'day' => 1, 'description' => 'Hello @ada' ) ) ) );
itinerary_same( 0, $told, 'nobody hears of a mention' );
$edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $a, 'description' => 'Hello @ada' ) ) ) ), 'notify_mentioned' => true, 'confirm' => true ) );
itinerary_same( true, mcp_data( 'tour_update', $id + array( 'revision' => $revision, 'description' => 'Hello @all', 'notify_mentioned' => true ) )['needs_confirmation'], 'and agreed to' );
itinerary_same( 1, $told, 'unless it is wanted' );

// Lines on the map.
update_option( 'ct_stadia_server_api_key', 'x' );
$edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $b, 'transport_to_next' => array( 'mode' => 'bus' ) ), array( 'stop_id' => $a, 'lat' => 61.0, 'lng' => 6.0 ) ) ) ) ) );
$route = mcp_data( 'route_update', $id + array( 'revision' => $revision ) );
$revision = $route['revision'];
itinerary_same( 1, $route['lines_set'], 'the missing line is calculated' );
itinerary_same( 0, mcp_data( 'route_update', $id + array( 'revision' => $revision ) )['lines_set'], 'and not again' );
$line = static fn() => json_decode( itinerary_rest( 'GET', "/tours/{$id['tour_id']}" )['route_legs'], true )["{$b}_{$a}"];
itinerary_same( array( 'stadia_auto', 'abc' ), array( $line()['mode'], $line()['geometry'] ), 'it suits the bus' );
$wpdb->update( "{$wpdb->prefix}ct_route_legs", array( 'mode' => 'custom_draw', 'geometry' => 'drawn' ), array( 'origin_stop_id' => $b ) );
mcp_data( 'route_update', $id + array( 'revision' => $revision ) );
itinerary_same( 'drawn', $line()['geometry'], 'a drawn line stays' );
$route = mcp_data( 'route_update', $id + array( 'revision' => $revision, 'lines' => array( array( 'from_stop_id' => $b, 'kind' => 'straight' ) ) ) );
itinerary_same( 'straight', $line()['mode'], 'unless it is named' );
$failed = mcp_data( 'route_update', $id + array( 'revision' => $route['revision'], 'lines' => array( array( 'from_stop_id' => $b, 'kind' => 'google_walk' ) ) ) );
itinerary_assert( str_contains( $failed['failed'][0]['message'], 'Google' ), 'a line that cannot be made is explained' );
itinerary_same( 'unknown_stop', mcp_error( 'route_update', $id + array( 'revision' => $route['revision'], 'from_stop_id' => 999 ) ), 'a stop of another tour' );

fwrite( STDOUT, "MCP itinerary checks passed.\n" );
