<?php
/**
 * Saves itineraries and tours through the REST API into a real database.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();

$stops_table = "{$wpdb->prefix}ct_tour_stops";
$days_table = "{$wpdb->prefix}ct_tour_days";
$legs_table = "{$wpdb->prefix}ct_route_legs";

function itinerary_stop( string $title, array $more = array() ): array {
    return $more + array( 'id' => 'draft_stop_' . $title, 'title' => $title, 'coords' => array( 35.0, 135.75 ) );
}

function itinerary_new_tour( array $days = array(), array $fields = array() ): int {
    $tour = itinerary_rest( 'POST', '/tours', $fields + array( 'name' => 'Test tour' ), $status );
    itinerary_same( 200, $status, 'a tour is created: ' . wp_json_encode( $tour ) );
    if ( $days ) {
        itinerary_rest( 'PUT', "/tours/{$tour['id']}/itinerary", array( 'days' => $days ), $status );
        itinerary_same( 200, $status, 'the first itinerary is saved' );
    }

    return $tour['id'];
}

function itinerary_titles( int $tour_id ): array {
    return array_map(
        static fn( $day ) => array( $day['title'], array_column( $day['stops'], 'title' ) ),
        itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" )
    );
}

function itinerary_revision( int $tour_id ): int {
    itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary", null, $status, $headers );

    return (int) $headers['X-Community-Tour-Revision'];
}

$two_days = array(
    array( 'id' => 'draft_day_1', 'title' => 'One', 'stops' => array( itinerary_stop( 'A' ), itinerary_stop( 'B' ) ) ),
    array( 'id' => 'draft_day_2', 'title' => 'Two', 'stops' => array( itinerary_stop( 'C' ) ) ),
);

// A new tour is open to participants only, and unknown access settings are refused.
$tour_id = itinerary_new_tour();
$tour = itinerary_rest( 'GET', "/tours/{$tour_id}" );
itinerary_same( array( 'participants_only', 'participants_only' ), array( $tour['visibility'], $tour['interaction_mode'] ), 'new tours start private' );
itinerary_same( '{}', $tour['route_legs'], 'no route lines are an empty object' );
foreach ( array( 'visibility' => 'everyone', 'interaction_mode' => 'public', 'participant_mode' => 'all' ) as $field => $value ) {
    $error = itinerary_rest( 'POST', '/tours', array( 'name' => 'X', $field => $value ), $status );
    itinerary_same( 400, $status, "creating with an unknown {$field} is refused" );
    itinerary_assert( str_contains( $error['message'], 'Allowed values: ' ), "the message lists what {$field} may be" );
    itinerary_rest( 'PUT', "/tours/{$tour_id}", array( $field => $value ), $status );
    itinerary_same( 400, $status, "saving an unknown {$field} is refused" );
}
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'visibility' => 'public' ), array( 'id' => $tour_id ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'name' => 'Renamed' ) );
$tour = itinerary_rest( 'GET', "/tours/{$tour_id}" );
itinerary_same( array( 'public', 'test-tour', 'Renamed' ), array( $tour['visibility'], $tour['slug'], $tour['name'] ), 'renaming keeps the address and the visibility' );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'slug' => '' ) );
itinerary_same( 'renamed', itinerary_rest( 'GET', "/tours/{$tour_id}" )['slug'], 'an emptied address is made from the name' );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'name' => ' ' ), $status );
itinerary_same( 400, $status, 'a tour cannot lose its name' );

// An empty itinerary does not replace a saved one by accident.
$tour_id = itinerary_new_tour( $two_days );
$saved = array( array( 'One', array( 'A', 'B' ) ), array( 'Two', array( 'C' ) ) );
itinerary_same( $saved, itinerary_titles( $tour_id ), 'days and stops are saved in order' );
foreach (
    array(
        'an empty itinerary'         => array(),
        'only a new day'             => array( array( 'id' => 'draft_day_9', 'title' => 'New', 'stops' => array() ) ),
        'only a new day with a stop' => array( array( 'id' => 'draft_day_9', 'title' => 'New', 'stops' => array( itinerary_stop( 'N' ) ) ) ),
    ) as $case => $days
) {
    $error = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $days ), $status );
    itinerary_same( array( 409, 'itinerary_would_be_emptied' ), array( $status, $error['code'] ), "{$case} is refused" );
    itinerary_same( $saved, itinerary_titles( $tour_id ), "{$case} deletes nothing" );
}
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array(), 'confirm_empty' => true ), $status );
itinerary_same( array( 200, array() ), array( $status, itinerary_titles( $tour_id ) ), 'after confirmation it is emptied' );

// Only one of two people who started from the same version can save.
$tour_id = itinerary_new_tour( $two_days );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
$revision = itinerary_revision( $tour_id );
itinerary_same( $revision, itinerary_rest( 'GET', "/tours/{$tour_id}" )['revision'], 'both endpoints give the same revision' );
$first = $itinerary;
$first[0]['stops'][] = itinerary_stop( 'Added by the first' );
$result = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $first, 'revision' => $revision ), $status );
itinerary_same( array( 200, $revision + 1 ), array( $status, $result['revision'] ), 'the first person saves' );
$error = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary, 'revision' => $revision ), $status );
itinerary_same( array( 409, 'tour_changed', $revision + 1 ), array( $status, $error['code'], $error['data']['current_revision'] ), 'the second person is told' );
itinerary_same( array( 'A', 'B', 'Added by the first' ), itinerary_titles( $tour_id )[0][1], 'the work of the first person is kept' );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'description' => 'Old', 'revision' => $revision ), $status );
itinerary_same( 409, $status, 'tour settings are checked too' );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'description' => 'New' ), $status );
itinerary_same( 200, $status, 'a script from before 1.2.4 sends no revision and still saves' );

// Every way to change a tour raises the revision.
$day_id = $itinerary[0]['id'];
$stop_id = $itinerary[0]['stops'][0]['id'];
foreach (
    array(
        array( 'PUT', "/tours/{$tour_id}", array( 'year' => '2027' ) ),
        array( 'POST', "/tours/{$tour_id}/days", array( 'title' => 'Three' ) ),
        array( 'PUT', "/tours/{$tour_id}/days/{$day_id}", array( 'title' => 'Uno' ) ),
        array( 'POST', "/tours/{$tour_id}/stops", array( 'day_id' => $day_id, 'title' => 'D', 'latitude' => 1, 'longitude' => 2 ) ),
        array( 'PUT', "/stops/{$stop_id}", array( 'title' => 'Aa' ) ),
        array( 'PUT', "/tours/{$tour_id}/days/{$day_id}/stops/bulk", array( 'stops' => array( array( 'id' => $stop_id, 'title' => 'Aaa' ) ) ) ),
        array( 'DELETE', "/stops/{$stop_id}", null ),
        array( 'DELETE', "/tours/{$tour_id}/days/{$day_id}", null ),
    ) as list( $method, $route, $body )
) {
    $before = itinerary_revision( $tour_id );
    $result = itinerary_rest( $method, $route, $body, $status );
    itinerary_same( array( 200, $before + 1, $before + 1 ), array( $status, $result['revision'], itinerary_revision( $tour_id ) ), "{$method} {$route} raises the revision: " . wp_json_encode( $result ) );
}

// Leaving something out keeps it.
$tour_id = itinerary_new_tour( array( array( 'title' => 'One', 'stops' => array( itinerary_stop( 'A', array( 'desc' => 'Text', 'custom_data' => array( 'k' => "two\nlines" ), 'content_sections' => array( array( 'title' => 'S', 'content' => '<p>x</p>' ) ) ) ) ) ) ) );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'id' => $itinerary[0]['id'], 'title' => 'Uno' ) ) ), $status );
itinerary_same( array( array( 'Uno', array( 'A' ) ) ), itinerary_titles( $tour_id ), "a day without 'stops' keeps them" );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'id' => $itinerary[0]['id'], 'stops' => array( array( 'id' => $itinerary[0]['stops'][0]['id'], 'title' => 'B' ) ) ) ) ) );
$stop = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" )[0]['stops'][0];
itinerary_same( array( 'B', 'Text', array( 'k' => "two\nlines" ), array( 35, 135.75 ) ), array( $stop['title'], $stop['desc'], $stop['custom_data'], $stop['coords'] ), 'fields left out are unchanged' );

// A field that does not fit is named, and nothing at all is saved.
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
$changed = $itinerary;
$changed[0]['title'] = 'Changed';
$changed[0]['stops'][] = itinerary_stop( str_repeat( '寺', 501 ) );
$error = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $changed ), $status );
itinerary_same( array( 400, 'text_too_long', 'title' ), array( $status, $error['code'], $error['data']['field'] ), 'the field is named' );
itinerary_same( array( array( 'Uno', array( 'B' ) ) ), itinerary_titles( $tour_id ), 'nothing of it is saved' );
$changed[0]['stops'][1] = itinerary_stop( str_repeat( '寺', 500 ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $changed ), $status );
itinerary_same( array( 200, str_repeat( '寺', 500 ) ), array( $status, itinerary_titles( $tour_id )[0][1][1] ), 'a title of 500 Japanese characters fits' );
$changed[0]['stops'][1] = itinerary_stop( 'Nowhere', array( 'coords' => null ) );
$error = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $changed ), $status );
itinerary_same( array( 400, 'invalid_coordinates' ), array( $status, $error['code'] ), 'a stop without a place is not put at 0,0' );

// A refusal by the database in the middle undoes what was saved before it.
$before = itinerary_titles( $tour_id );
$wpdb->query( "CREATE TRIGGER refuse BEFORE INSERT ON {$stops_table} FOR EACH ROW BEGIN IF NEW.title = 'Refused' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END" );
$wpdb->suppress_errors( true );
$changed = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
$changed[0]['title'] = 'Half';
$changed[0]['stops'][] = itinerary_stop( 'Refused' );
$error = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $changed ), $status );
$wpdb->suppress_errors( false );
$wpdb->query( 'DROP TRIGGER refuse' );
itinerary_same( array( 503, true ), array( $status, str_contains( $error['message'], 'Day 1, stop “Refused”' ) ), 'the failure is reported with the stop: ' . $error['message'] );
itinerary_same( $before, itinerary_titles( $tour_id ), 'nothing of it is saved' );

// More than fifty participants, a long year and many editors.
$people = implode( ',', range( 100001, 100500 ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'allowed_participants' => $people, 'allowed_editors' => $people, 'year' => 'Spring 2027' ), $status );
$stored = $wpdb->get_row( "SELECT allowed_participants, allowed_editors, year FROM {$wpdb->prefix}ct_tours WHERE id = {$tour_id}", ARRAY_A );
itinerary_same( array( 200, $people, $people, 'Spring 2027' ), array( $status, ...array_values( $stored ) ), 'they are saved' );

// Cover images: a new one is kept, a removed one goes, and an inherited one is not stored.
$covers = static fn( string $name ) => "https://photos.test/{$name}.jpg";
$tour_id = itinerary_new_tour( array( array( 'title' => 'One', 'stops' => array( itinerary_stop( 'A', array( 'image' => $covers( 'old' ) ) ) ) ) ) );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
$stored_covers = static fn() => array( itinerary_value( "SELECT image_url FROM {$days_table} WHERE tour_id = %d", $tour_id ), itinerary_value( "SELECT image_url FROM {$stops_table} WHERE tour_id = %d", $tour_id ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ) );
itinerary_same( array( '', $covers( 'old' ) ), $stored_covers(), 'the picture of the first stop does not become that of the day' );
$itinerary[0]['stops'][0]['image'] = $covers( 'new' );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ) );
itinerary_same( $covers( 'new' ), $stored_covers()[1], 'a changed cover is saved' );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
$itinerary[0]['stops'][0]['image'] = '';
$itinerary[0]['image_url'] = '';
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ) );
itinerary_same( array( '', '' ), $stored_covers(), 'a removed cover is removed' );
$upload = $covers( 'upload' );
$wpdb->insert( "{$wpdb->prefix}ct_media", array( 'tour_id' => $tour_id, 'user_id' => 1, 'file_name' => 'upload.jpg', 'file_url' => $upload, 'mime_type' => 'image/jpeg' ) );
$itinerary[0]['stops'][0]['image'] = $itinerary[0]['image_url'] = "http://tours.test/wp-json/community-tour/v1/media/{$wpdb->insert_id}/derivative/card";
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ) );
itinerary_same( array( $upload, $upload ), $stored_covers(), 'the address of a smaller copy is stored as that of the original' );

// Route lines survive publishing, moving days and leaving them out; lines of other tours are safe.
$tour_id = itinerary_new_tour( $two_days );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
list( $a, $b, $c ) = array_merge( array_column( $itinerary[0]['stops'], 'id' ), array_column( $itinerary[1]['stops'], 'id' ) );
$polyline = '_p~iF~ps|U\\_ulLnnqC_mqNvxq`@"京"';
$rail = '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{"n":"a \"b\""},"geometry":{"type":"LineString","coordinates":[[135.75,35],[135.76,35.1]]}}]}';
$legs = array(
    "{$a}_{$b}" => array( 'mode' => 'google_drive', 'geometry' => $polyline, 'distance' => 3.5 ),
    "{$b}_{$c}" => array( 'mode' => 'custom_draw', 'geometry' => $rail, 'distance' => 7 ),
);
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'route_legs' => $legs ), $status );
$stored_legs = static function() use ( $legs_table, $wpdb ) {
    $rows = array();
    foreach ( $wpdb->get_results( "SELECT * FROM {$legs_table} ORDER BY id", ARRAY_A ) as $row ) {
        $rows[ "{$row['origin_stop_id']}_{$row['destination_stop_id']}" ] = array( $row['mode'], $row['geometry'] );
    }
    return $rows;
};
$expected_legs = array( "{$a}_{$b}" => array( 'google_drive', $polyline ), "{$b}_{$c}" => array( 'custom_draw', $rail ) );
itinerary_same( array( 200, $expected_legs ), array( $status, $stored_legs() ), 'lines are stored exactly' );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array_reverse( $itinerary ) ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'name' => 'Turned round' ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'route_legs' => array() ) );
itinerary_same( array( 'Two', 'One' ), array_column( itinerary_titles( $tour_id ), 0 ), 'the days are turned round' );
itinerary_same( $expected_legs, $stored_legs(), 'and all lines are still there' );
$other_tour = itinerary_new_tour( $two_days );
itinerary_rest( 'PUT', "/tours/{$other_tour}", array( 'route_legs' => array( "{$a}_{$b}" => array( 'mode' => 'straight', 'geometry' => '' ) ) ) );
itinerary_same( $expected_legs, $stored_legs(), 'another tour cannot change them' );
$leg_of = static fn( int $count ) => array_fill_keys( array_map( static fn( $n ) => "{$n}_" . ( $n + 1 ), range( 1000001, 1000000 + $count ) ), array( 'mode' => 'straight' ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'route_legs' => $leg_of( 999 ) ), $status );
itinerary_same( 200, $status, 'a tour with 999 lines can be saved' );

// Moving a stop makes a calculated line wrong, but not one that somebody drew.
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
itinerary_same( $b, $itinerary[1]['stops'][1]['id'], 'stop B' );
$itinerary[1]['stops'][1]['coords'] = array( 36, 136 );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ) );
itinerary_same( array( "{$b}_{$c}" => $expected_legs[ "{$b}_{$c}" ] ), $stored_legs(), 'only the calculated line goes' );
itinerary_rest( 'PUT', "/stops/{$b}", array( 'transit_to_next' => array( 'enabled' => true, 'mode' => 'bus' ) ) );
itinerary_same( array( "{$b}_{$c}" => $expected_legs[ "{$b}_{$c}" ] ), $stored_legs(), 'a change of transport keeps a drawn line' );

// Stories of a deleted stop or day go to the tour.
$wpdb->insert( "{$wpdb->prefix}ct_stories", array( 'tour_id' => $tour_id, 'stop_id' => $b, 'user_id' => 1, 'content' => 'At B' ) );
$wpdb->insert( "{$wpdb->prefix}ct_stories", array( 'tour_id' => $tour_id, 'stop_id' => $c, 'user_id' => 1, 'content' => 'At C' ) );
itinerary_rest( 'DELETE', "/stops/{$b}", null, $status );
itinerary_same( array( 200, 'A' ), array( $status, implode( ',', itinerary_titles( $tour_id )[1][1] ) ), 'the stop is deleted' );
itinerary_rest( 'DELETE', "/tours/{$tour_id}/days/{$itinerary[0]['id']}", null, $status );
itinerary_same( 200, $status, 'the day is deleted' );
itinerary_same(
    array( array( 'content' => 'At B', 'stop_id' => '0', 'lat' => '36.000000' ), array( 'content' => 'At C', 'stop_id' => '0', 'lat' => '35.000000' ) ),
    $wpdb->get_results( "SELECT content, stop_id, lat FROM {$wpdb->prefix}ct_stories ORDER BY id", ARRAY_A ),
    'their stories stay with the tour, at the place where the stop was'
);

// Positions after moving and deleting.
$tour_id = itinerary_new_tour( array( array( 'title' => 'One', 'stops' => array_map( 'itinerary_stop', array( 'A', 'B', 'C', 'D' ) ) ), array( 'title' => 'Two', 'stops' => array() ), array( 'title' => 'Three', 'stops' => array() ) ) );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
$ids = array_column( $itinerary[0]['stops'], 'id' );
itinerary_rest( 'PUT', "/stops/{$ids[0]}", array( 'sort_order' => 3 ) );
itinerary_same( array( 'B', 'C', 'A', 'D' ), itinerary_titles( $tour_id )[0][1], 'a stop moved to position 3 is third' );
itinerary_rest( 'DELETE', "/stops/{$ids[1]}" );
itinerary_same( array( '1', '2', '3' ), itinerary_column( "SELECT sort_order FROM {$stops_table} WHERE tour_id = %d ORDER BY sort_order", $tour_id ), 'no two stops share a position' );
itinerary_rest( 'PUT', "/stops/{$ids[2]}", array( 'day_number' => 2 ) );
itinerary_same( array( array( 'One', array( 'A', 'D' ) ), array( 'Two', array( 'C' ) ), array( 'Three', array() ) ), itinerary_titles( $tour_id ), 'a stop moves to another day' );
itinerary_rest( 'PUT', "/tours/{$tour_id}/days/{$itinerary[0]['id']}", array( 'day_number' => 2 ) );
itinerary_same( array( 'Two', 'One', 'Three' ), array_column( itinerary_titles( $tour_id ), 0 ), 'a day moved to position 2 is second' );
itinerary_same( array( 'C', 'A', 'D' ), array_column( itinerary_rest( 'GET', "/tours/{$tour_id}/stops" ), 'title' ), 'the list of stops follows the itinerary' );
itinerary_rest( 'POST', "/tours/{$tour_id}/bulk-delete", array( 'stop_ids' => array( $ids[0], 999999 ) ), $status );
itinerary_same( array( 404, 3 ), array( $status, count( itinerary_rest( 'GET', "/tours/{$tour_id}/stops" ) ) ), 'deleting several is all or nothing' );

fwrite( STDOUT, "Itinerary saving checks passed.\n" );
