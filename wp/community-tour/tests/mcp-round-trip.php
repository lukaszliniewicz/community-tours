<?php
/**
 * An assistant that reads something and writes it back, or asks twice, must not lose or double anything.
 */

declare( strict_types=1 );

require __DIR__ . '/support/mcp-support.php';

list( 'ada' => $ada, 'bo' => $bo ) = mcp_people( array( 'ada', 'bo' ) );
$made = mcp_data( 'tour_create', array( 'name' => 'Fjords' ) );
$id = array( 'tour_id' => $made['tour_id'] );
$revision = mcp_data( 'sharing_update', $id + array( 'revision' => $made['revision'], 'who_can_see' => 'everyone', 'add_organisers' => array( $ada ), 'add_participants' => array( $bo ), 'confirm' => true ) )['revision'];
wp_set_current_user( $ada );
$edit = static function( array $changes ) use ( $id, &$revision ): array {
    $saved = mcp_data( 'itinerary_edit', $id + array( 'revision' => $revision ) + $changes );
    $revision = $saved['revision'] ?? $revision;
    return $saved;
};
$titles = static fn() => array_column( mcp_data( 'tour_get', $id )['days'], 'title' );
$table = static fn( string $name, string $where = '1=1' ) => $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}{$name} WHERE {$where} ORDER BY id", ARRAY_A );

// What was read for editing can be written back, whatever is in it.
$photo = mcp_data( 'photo_add', $id + array( 'address' => 'https://photos.test/1.jpg' ) )['photo_id'];
$made = $edit( array( 'days' => array( array( 'title' => 'One', 'date' => '2027-09-10', 'stops' => array( array( 'title' => 'Quay', 'type' => 'Boat', 'lat' => 60, 'lng' => 5, 'transport_to_next' => array( 'mode' => 'bus' ), 'photos' => array( array( 'photo_id' => $photo ) ) ), array( 'title' => 'Inn', 'lat' => 60.1, 'lng' => 5.1 ) ) ) ) ) );
list( $quay, $inn ) = array_column( $made['new_stops'], 'stop_id' );
$media = json_decode( itinerary_value( "SELECT media FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $quay ), true );
$sections = wp_json_encode( array( array( 'title' => 'With @ada', 'content' => '<p>Ask <em>@bo</em> <a href="https://maps.test/?token=abc&amp;x=1">here</a></p>' ) ) );
$wpdb->update( "{$wpdb->prefix}ct_tour_stops", array(
    'title'            => 'Quay & @ada',
    'time_string'      => 'about nine, @bo knows',
    'location_name'    => 'Pier & Co, @ada',
    'description'      => '<p style="text-align: right">Hello @ada &amp; all</p>',
    'gmaps_link'       => 'https://maps.test/place?token=abc123&sig=7',
    'image_url'        => 'https://pictures.test/cover.jpg?token=xyz,' . Community_Tour_Media_Storage::original_route_url( $photo ),
    'media'            => wp_json_encode( array( array( 'caption' => 'With @bo', 'annotations' => array( 'elements' => array( array( 'type' => 'arrow' ) ) ) ) + $media[0], array( 'type' => 'image', 'url' => 'https://pictures.test/old.jpg?token=1', 'caption' => 'Old' ) ) ),
    'content_sections' => $sections,
    'transit_to_next'  => wp_json_encode( array( 'enabled' => true, 'mode' => 'bus', 'notes' => 'Driver: @bo', 'duration' => '1 h' ) ),
), array( 'id' => $quay ) );
$wpdb->update( "{$wpdb->prefix}ct_tour_days", array( 'title' => 'One, by @ada', 'image_url' => 'https://pictures.test/day.jpg' ), array( 'tour_id' => $id['tour_id'] ) );
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'loading_icon_url' => 'https://pictures.test/sign.png', 'loading_bg_url' => 'https://pictures.test/a.jpg,https://pictures.test/b.jpg', 'content_sections' => $sections ), array( 'id' => $id['tour_id'] ) );

$without = static fn( array $read, array $names ) => array_diff_key( $read, array_flip( $names ) );
$before = array( $table( 'ct_tour_stops' ), $table( 'ct_tour_days' ), $table( 'ct_tours' ) );
$read = mcp_data( 'tour_get', $id + array( 'for_editing' => true ) );
$stops = mcp_data( 'stop_get', $id + array( 'stop_ids' => array( $quay, $inn ), 'for_editing' => true ) )['stops'];
itinerary_same( true, $stops[0]['photos'][0]['has_drawings'] ?? null, 'a drawing on a photo is mentioned' );
$edit( array( 'days' => array_map( static fn( $day ) => $without( $day, array( 'day_id' ) ) + array( 'stops' => array() ), array( $without( $read['days'][0], array( 'stops', 'day_id' ) ) + array( 'stops' => array_map( static fn( $stop ) => $without( $stop, array( 'marker', 'day', 'position', 'stories' ) ), $stops ) ) ) ) ) );
// Empty objects are lists after reading them this way.
$settings = array_map( static fn( $value ) => (object) $value, array_intersect_key( $read['settings'], array( 'stop_type_names' => 1, 'map_source' => 1 ) ) ) + $read['settings'];
$revision = mcp_data( 'tour_update', $id + array( 'revision' => $revision ) + $settings )['revision'];
$after = array( $table( 'ct_tour_stops' ), $table( 'ct_tour_days' ), $table( 'ct_tours' ) );
$plain = static function( $value ) use ( &$plain ) {
    $value = is_string( $value ) ? json_decode( $value, true ) ?? $value : $value;
    // Saving a photo writes the addresses of its copies anew.
    $copies = array_flip( array( 'id', 'derivative_status', 'thumb_url', 'card_url', 'large_url', 'hero_url' ) );
    return is_array( $value ) ? array_filter( array_map( $plain, array_diff_key( $value, $copies ) ), static fn( $item ) => ! in_array( $item, array( '', 0, null, array() ), true ) ) : $value;
};
foreach ( $before as $index => $rows ) {
    foreach ( $rows as $number => $row ) {
        foreach ( $row as $column => $value ) {
            if ( ! in_array( $column, array( 'revision', 'updated_at' ), true ) ) {
                $now = $after[ $index ][ $number ][ $column ];
                $is_id = 'id' === $column;
                itinerary_assert( $is_id ? $value === $now : $plain( $value ) == $plain( $now ), "writing back changes nothing in {$column}: {$value} / {$now}" );
            }
        }
    }
}

// Days: naming one twice, numbers after a change, and what moved.
$edit( array( 'days' => array( array( 'title' => 'Two' ), array( 'title' => 'Three' ) ) ) );
$edit( array( 'delete_days' => array( 3, 3 ), 'confirm' => true ) );
itinerary_same( array( 'One, by Ada Berg', 'Two' ), $titles(), 'a day that is named twice is deleted once, and no other' );
itinerary_same( 'day_named_twice', mcp_error( 'itinerary_edit', $id + array( 'revision' => $revision, 'days' => array( array( 'day' => 1, 'title' => 'a' ), array( 'day' => 1, 'title' => 'b' ) ) ) ), 'changes to one day come together' );
$saved = $edit( array( 'days' => array( array( 'title' => 'Zero', 'position' => 1 ), array( 'day' => 2, 'stops' => array( array( 'stop_id' => $inn ) ) ) ) ) );
itinerary_same( array( array( 1, null ), array( 2, 1 ), array( 3, 2 ) ), array_map( static fn( $day ) => array( $day['day'], $day['was'] ?? null ), $saved['days_now'] ), 'the answer says which day is which now' );
itinerary_same( array( array( $inn, 1, 3 ) ), array_map( static fn( $stop ) => array( $stop['stop_id'], $stop['from_day'], $stop['to_day'] ), $saved['moved_stops'] ), 'and what moved' );
$edit( array( 'delete_days' => array( 1 ), 'days' => array( array( 'title' => 'Last', 'position' => 3 ) ), 'confirm' => true ) );
itinerary_same( array( 'One, by Ada Berg', 'Two', 'Last' ), $titles(), 'a position counts the days there are in the end' );

// Dates.
$wpdb->update( "{$wpdb->prefix}ct_tour_days", array( 'date_string' => 'Friday, September 10, 2027' ), array( 'actual_date' => '2027-09-10' ) );
$saved = $edit( array( 'days' => array( array( 'day' => 1, 'date' => '2027-09-12' ) ) ) );
itinerary_same( array( '', 'Friday, September 10, 2027' ), array( $table( 'ct_tour_days' )[0]['date_string'], $saved['before'][0]['date_label'] ), 'the old date in words does not hide the new one' );
$wpdb->update( "{$wpdb->prefix}ct_tour_days", array( 'date_string' => 'Arrival, Friday' ), array( 'actual_date' => '2027-09-12' ) );
itinerary_assert( str_contains( $edit( array( 'days' => array( array( 'day' => 1, 'date' => '2027-09-13' ) ) ) )['warnings'][0] ?? '', '"Arrival, Friday"' ), 'other words stay, with a warning' );
itinerary_same( 'unknown_date', mcp_error( 'tour_create', array( 'name' => 'x', 'copy_tour_id' => $id['tour_id'], 'first_day' => '2028-02-30' ) ), 'a copy cannot start on a day that does not exist' );
foreach ( array(
    'Monday, September 9, 2025' => '2025-09-09', '2025, 9 September' => '2025-09-09', '9 September 2025 (arrival)' => '2025-09-09', '1st Sept 2025' => '2025-09-01', '09. 09. 2025' => '2025-09-09', '2025-09-09' => '2025-09-09',
    '9-10 September 2025' => '', 'Day 2' => '', 'September 2025' => '', '31 February 2025' => '', 'Mayday 5, 2025' => '',
    "9.\u{00A0}9.\u{00A0}2025" => '2025-09-09', "9\u{00A0}September 2025\u{00A0}" => '2025-09-09',
) as $words => $date ) {
    itinerary_same( $date, Community_Tour_MCP_Tour_Copy::written_date( $words ), "a date in words: {$words}" );
}

// Places in a list are the ones in the end, whatever else moves.
$letters = static fn( array $names ) => array_map( static fn( $name ) => array( 'title' => $name ), $names );
wp_set_current_user( 1 );
$list = mcp_data( 'tour_create', array( 'name' => 'Lists' ) );
$list_id = array( 'tour_id' => $list['tour_id'] );
$at = $list['revision'];
$order = static function( array $changes ) use ( $list_id, &$at ): array {
    $at = mcp_data( 'itinerary_edit', $list_id + array( 'revision' => $at ) + $changes )['revision'];
    $days = mcp_data( 'tour_get', $list_id )['days'];
    return array_map( static fn( $day ) => $day['title'] . ':' . implode( '', array_column( $day['stops'] ?? array(), 'title' ) ), $days );
};
$order( array( 'days' => array( array( 'title' => '1', 'stops' => $letters( array( 'a', 'b', 'c', 'd' ) ) ), array( 'title' => '2' ), array( 'title' => '3' ), array( 'title' => '4' ) ) ) );
$number = static fn( string $title ) => (int) itinerary_value( "SELECT id FROM {$wpdb->prefix}ct_tour_stops WHERE title = %s AND tour_id = %d", $title, $list_id['tour_id'] );
$to = static fn( string $title, int $position ) => array( 'stop_id' => $number( $title ), 'position' => $position );
itinerary_same( '1:cadb', $order( array( 'days' => array( array( 'day' => 1, 'stops' => array( $to( 'a', 2 ), $to( 'b', 4 ) ) ) ) ) )[0], 'two stops that move' );
itinerary_same( '1:cNdbA', $order( array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'title' => 'N', 'position' => 2 ), array( 'title' => 'A', 'position' => 5 ) + $to( 'a', 5 ) ) ) ) ) )[0], 'a new stop and one that goes to the end' );
itinerary_same( array( '1:NbA', '2:cd' ), array_slice( $order( array( 'days' => array( array( 'day' => 1, 'stops' => array( $to( 'b', 2 ) ) ), array( 'day' => 2, 'stops' => array( $to( 'c', 1 ), $to( 'd', 2 ) ) ) ) ) ), 0, 2 ), 'a day whose stops a later one takes' );
itinerary_same( array( '3:', '1:NbA', '4:', '2:cd' ), $order( array( 'days' => array( array( 'day' => 1, 'position' => 2 ), array( 'day' => 2, 'position' => 4 ) ) ) ), 'two days that move' );

// A document that only people with a login get stays closed when it moves.
$closed = array( 'title' => 'Rooms', 'url' => 'https://example.org/rooms.pdf' );
$order( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $number( 'N' ), 'documents' => array( $closed + array( 'only_with_login' => true ) ) ) ) ) ) ) );
$documents = static fn( string $title ) => array_column( (array) json_decode( (string) itinerary_value( "SELECT documents FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $number( $title ) ), true ), 'visibility' );
$move = array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $number( 'N' ), 'documents' => array() ), array( 'stop_id' => $number( 'b' ), 'documents' => array( $closed ) ) ) ) );
$order( array( 'days' => $move ) );
itinerary_same( array( array(), array( 'logged_in' ) ), array( $documents( 'N' ), $documents( 'b' ) ), 'from one stop to another' );
$at = mcp_data( 'tour_update', $list_id + array( 'revision' => $at, 'documents' => array( $closed ) ) )['revision'];
itinerary_same( array( 'logged_in' ), array_column( itinerary_rest( 'GET', "/tours/{$list_id['tour_id']}" )['documents'], 'visibility' ), 'and to the tour' );
$open = array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $number( 'N' ), 'documents' => array( $closed + array( 'only_with_login' => false ) ) ) ) ) );
itinerary_assert( str_contains( mcp_data( 'itinerary_edit', $list_id + array( 'revision' => $at, 'days' => $open ) )['would'] ?? '', 'Open a document' ), 'opening it at another stop is asked about' );

// What was empty can be emptied again, and a long list of photos stays whole.
$order( array( 'days' => array( array( 'day' => 1, 'date' => '2027-09-10' ) ) ) );
$order( array( 'days' => array( array( 'day' => 1, 'date' => '' ) ) ) );
itinerary_same( null, mcp_data( 'tour_get', $list_id )['days'][0]['date'] ?? null, 'a day without its date' );
$many = array_map( static fn( $index ) => array( 'type' => 'image', 'url' => "https://pictures.test/{$index}.jpg", 'caption' => "Photo {$index}" ), range( 1, 22 ) );
$wpdb->update( "{$wpdb->prefix}ct_tour_stops", array( 'media' => wp_json_encode( $many ) ), array( 'id' => $number( 'b' ) ) );
$photos = mcp_data( 'stop_get', $list_id + array( 'stop_ids' => array( $number( 'b' ) ), 'for_editing' => true ) )['stops'][0]['photos'];
$order( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'stop_id' => $number( 'b' ), 'photos' => $photos ) ) ) ) ) );
itinerary_same( 22, count( json_decode( itinerary_value( "SELECT media FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $number( 'b' ) ), true ) ), 'all 22 photos of an older stop' );

// Texts and times.
wp_set_current_user( $ada );
itinerary_same( '<p>Write to &lt;anna@example.org&gt; or see &lt;https://example.org/a?b=1&gt;</p>', Community_Tour_MCP_Content::html( 'Write to <anna@example.org> or see <https://example.org/a?b=1>' ), 'an address in angle brackets is kept' );
itinerary_same( '<p>5 &lt; 6 and a &lt;note&gt;</p>', Community_Tour_MCP_Content::html( '5 < 6 and a <note>' ), 'so is what only looks like HTML' );
itinerary_same( '<p>Hi <a href="https://example.org">there</a></p>', Community_Tour_MCP_Content::html( '<p>Hi <a href="https://example.org">there</a></p>' ), 'HTML stays' );
itinerary_same( '<del>nine</del> <mark>ten</mark>', Community_Tour_MCP_Content::html( '<del>nine</del> <mark>ten</mark>' ), 'also the less common kind' );
$early = $edit( array( 'days' => array( array( 'day' => 2, 'position' => 2, 'stops' => array( array( 'title' => 'Early', 'lat' => 60, 'lng' => 5, 'position' => 1 ) ) ) ) ) )['new_stops'][0]['stop_id'];
$wpdb->update( "{$wpdb->prefix}ct_tour_stops", array( 'start_time' => '9:00 AM' ), array( 'id' => $early ) );
$saved = $edit( array( 'days' => array( array( 'day' => 2, 'stops' => array( array( 'title' => 'Later', 'lat' => 60, 'lng' => 5, 'start_time' => '10:00', 'end_time' => '13:00' ) ) ) ) ) );
itinerary_same( false, isset( $saved['warnings'] ), 'times are compared as times' );
$edit( array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $quay, 'transport_to_next' => array( 'mode' => 'none' ) ) ) ) ) ) );
$edit( array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $quay, 'transport_to_next' => array( 'mode' => 'walk' ), 'extra_fields' => array( 'Room No' => '12' ) ) ) ) ) ) );
$stop = $table( 'ct_tour_stops', "id = {$quay}" )[0];
itinerary_same( array( 'walk', '' ), array( json_decode( $stop['transit_to_next'], true )['mode'], json_decode( $stop['transit_to_next'], true )['notes'] ?? '' ), 'transport that is switched on again starts empty' );
itinerary_same( '12', json_decode( $stop['custom_data'], true )['roomno'] ?? null, 'an extra field has the name under which it is stored' );

// Lines that no longer suit the transport.
update_option( 'ct_stadia_server_api_key', 'x' );
$edit( array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $inn ) ) ) ) ) );
itinerary_same( 'tour_changed', mcp_error( 'route_update', $id + array( 'revision' => $revision - 1 ) ), 'an outdated revision is refused also when there is nothing to do' );
$revision = mcp_data( 'route_update', $id + array( 'revision' => $revision ) )['revision'];
$line = static fn() => json_decode( itinerary_rest( 'GET', "/tours/{$id['tour_id']}" )['route_legs'], true )["{$quay}_{$inn}"]['mode'];
itinerary_same( 'stadia_pedestrian', $line(), 'a line to walk' );
$saved = $edit( array( 'days' => array( array( 'day' => 1, 'stops' => array( array( 'stop_id' => $quay, 'transport_to_next' => array( 'mode' => 'taxi' ) ) ) ) ) ) );
itinerary_assert( str_contains( $saved['next'] ?? '', 'route_update' ), 'new transport may need a new line' );
$revision = mcp_data( 'route_update', $id + array( 'revision' => $revision ) )['revision'];
itinerary_same( 'stadia_auto', $line(), 'and gets it' );
$revision = mcp_data( 'route_update', $id + array( 'revision' => $revision, 'from_stop_id' => $inn, 'lines' => array( array( 'from_stop_id' => $quay, 'kind' => 'straight' ) ) ) )['revision'];
itinerary_same( 'stadia_auto', $line(), 'a call that goes on from a later stop does not begin again' );

$revision = mcp_data( 'route_update', $id + array( 'revision' => $revision, 'lines' => array( array( 'from_stop_id' => $quay, 'kind' => 'stadia_bicycle' ) ) ) )['revision'];
itinerary_same( 0, mcp_data( 'route_update', $id + array( 'revision' => $revision ) )['lines_set'], 'a line that only a person chooses is kept' );

// Asking twice does things once, as long as they are there.
wp_set_current_user( 1 );
$new = array( 'name' => 'Winter' );
$first = mcp_data( 'tour_create', $new );
itinerary_same( array( $first['tour_id'], true ), array( mcp_data( 'tour_create', $new )['tour_id'], mcp_data( 'tour_create', $new )['already_done'] ), 'one tour, although it was asked for three times' );
mcp_confirmed( 'tour_delete', array( 'tour_id' => $first['tour_id'] ), 'Delete' );
$second = mcp_data( 'tour_create', $new );
itinerary_same( array( true, false ), array( $second['tour_id'] > $first['tour_id'], isset( $second['already_done'] ) ), 'after it was deleted, there is a new one' );
$count = static fn() => (int) itinerary_value( "SELECT COUNT(*) FROM {$wpdb->prefix}ct_tours" );
$tours = $count();
$refuse = static fn( $answer, $server, $request ) => 'PUT' === $request->get_method() && preg_match( '#/tours/\d+$#', $request->get_route() ) ? new WP_Error( 'busy', 'Busy', array( 'status' => 503 ) ) : $answer;
add_filter( 'rest_pre_dispatch', $refuse, 10, 3 );
itinerary_same( 'busy', mcp_error( 'tour_create', array( 'name' => 'Half', 'copy_tour_id' => $id['tour_id'] ) ), 'a copy that could not be finished' );
remove_filter( 'rest_pre_dispatch', $refuse );
itinerary_same( $tours, $count(), 'leaves nothing behind' );

// Stories.
wp_set_current_user( $bo );
itinerary_same( 'missing_content', mcp_error( 'story_post', $id + array( 'stories' => array( array( 'text' => 'Good' ), array( 'stop_id' => $quay, 'rating' => 5 ) ) ) ), 'a story needs more than stars' );
$own = mcp_data( 'photo_add', $id + array( 'address' => 'https://photos.test/2.jpg' ) )['photo_id'];
$story = $id + array( 'story_id' => mcp_data( 'story_post', $id + array( 'stories' => array( array( 'text' => 'Rain', 'photos' => array( array( 'photo_id' => $own ) ) ) ), 'confirm' => true ) )['story_ids'][0] );
$read = mcp_data( 'story_list', $story + array( 'for_editing' => true ) )['stories'][0];
mcp_data( 'story_update', $story + array( 'text' => $read['text'], 'photos' => $read['photos'] ) );
itinerary_same( $read['photos'], mcp_data( 'story_list', $story + array( 'for_editing' => true ) )['stories'][0]['photos'], 'photos can be sent back as they were read' );
itinerary_assert( str_contains( mcp_data( 'story_delete', $story )['would'], 'together with its photos' ), 'deleting a story says that its photos go' );
$wpdb->update( "{$wpdb->prefix}ct_stories", array( 'media' => '[]', 'photo_url' => Community_Tour_Media_Storage::original_route_url( $own ) ), array( 'id' => $story['story_id'] ) );
$read = mcp_data( 'story_list', $story + array( 'for_editing' => true ) )['stories'][0];
itinerary_same( array( $own ), array_column( $read['photos'], 'photo_id' ), 'an older story shows its photo' );
mcp_data( 'story_update', $story + array( 'photos' => $read['photos'] ) );
itinerary_same( 1, count( mcp_data( 'story_list', $story )['stories'][0]['photos'] ), 'which is not doubled' );
itinerary_same( 'older_photo', mcp_error( 'story_update', $story + array( 'photos' => array() ) ), 'and cannot be taken out' );

// Two calls at once: the other one turns the like over first.
wp_set_current_user( $ada );
$meanwhile = static function( $answer, $server, $request ) use ( &$meanwhile, $wpdb, $story, $ada ) {
    if ( str_ends_with( $request->get_route(), '/like' ) ) {
        remove_filter( 'rest_pre_dispatch', $meanwhile );
        $wpdb->insert( "{$wpdb->prefix}ct_story_likes", array( 'story_id' => $story['story_id'], 'user_id' => $ada ) );
    }
    return $answer;
};
add_filter( 'rest_pre_dispatch', $meanwhile, 10, 3 );
$liked = mcp_data( 'story_like', $story + array( 'like' => true ) );
itinerary_same( array( true, 1 ), array( $liked['you_like_it'], $liked['likes'] ), 'the like stands in the end' );

// Drafts.
wp_set_current_user( $bo );
$draft = array( 'title' => 'Sorted', 'stories' => array( array( 'stop_id' => $quay, 'text' => 'Wet', 'photos' => array( array( 'photo_id' => $own ) ) ) ) );
$draft_id = mcp_data( 'draft_save', $id + $draft )['draft_id'];
itinerary_same( $draft_id, mcp_data( 'draft_save', $id + $draft )['draft_id'], 'one draft, although it was asked for twice' );
itinerary_same( 'unknown_stop', mcp_error( 'draft_save', $id + array( 'title' => 'x', 'stories' => array( array( 'stop_id' => 9999, 'text' => 'x' ) ) ) ), 'a draft is about stops of this tour' );
$state = json_decode( itinerary_value( "SELECT state FROM {$wpdb->prefix}ct_story_batch_drafts WHERE id = %d", $draft_id ), true );
$state['radiusMeters'] = 900;
$state['files'][0] = array( 'annotations' => array( 'elements' => array( array( 'type' => 'arrow' ) ) ), 'lat' => 60.5, 'lng' => 5.5, 'capturedDate' => '2027-09-10', 'name' => 'IMG_1.jpg' ) + $state['files'][0];
$wpdb->update( "{$wpdb->prefix}ct_story_batch_drafts", array( 'state' => wp_json_encode( $state ) ), array( 'id' => $draft_id ) );
$read = mcp_data( 'draft_get', array( 'draft_id' => $draft_id ) );
itinerary_same( true, $read['stories'][0]['photos'][0]['has_drawings'], 'a drawing in a draft is mentioned' );
mcp_confirmed( 'draft_save', $id + array( 'draft_id' => $draft_id, 'title' => $read['title'], 'stories' => $read['stories'] ), 'Replace the draft' );
$kept = json_decode( itinerary_value( "SELECT state FROM {$wpdb->prefix}ct_story_batch_drafts WHERE id = %d", $draft_id ), true );
itinerary_same( array( 900, 'IMG_1.jpg', '2027-09-10', 'arrow', 60.5 ), array( $kept['radiusMeters'], $kept['files'][0]['name'], $kept['files'][0]['capturedDate'], $kept['files'][0]['annotations']['elements'][0]['type'], $kept['files'][0]['lat'] ), 'all that the website keeps about a photo stays' );
mcp_confirmed( 'draft_save', $id + array( 'draft_id' => $draft_id, 'title' => 'x', 'stories' => array( array( 'stop_id' => $quay, 'text' => 'Dry' ) ) ), 'no longer be in it: 1' );
$written = "Wet & cold\nbut 5 < 6";
$state = array(
    'version'    => 1,
    'bucketMeta' => array(
        "stop-{$quay}" => array( 'content' => $written, 'rating' => 0, 'visibility' => 'tour', 'expanded' => true ),
        'custom'       => array( 'content' => 'By the lake', 'rating' => 4, 'visibility' => 'participants_only', 'expanded' => false ),
        "stop-{$inn}"  => array( 'content' => 'Later', 'rating' => 0, 'visibility' => 'participants_only', 'expanded' => false ),
    ),
    'files'      => array(),
);
$library = array_map( static fn( $index ) => mcp_data( 'photo_add', $id + array( 'address' => "https://photos.test/draft-{$index}.jpg" ) )['photo_id'], range( 1, 4 ) );
foreach ( array( $quay, 0, 'unassigned', null ) as $index => $place ) {
    $state['files'][] = array( 'id' => "f{$index}", 'name' => "IMG_{$index}.jpg", 'lat' => 60.0, 'lng' => 5.0, 'caption' => '', 'manualStopId' => $place, 'uploadedMedia' => array( 'id' => $library[ $index ], 'media_id' => $library[ $index ], 'type' => 'image' ) );
}
$state['files'][] = array( 'id' => 'f4', 'name' => 'IMG_4.jpg', 'caption' => 'On the phone', 'manualStopId' => $inn, 'uploadedMedia' => null );
$wpdb->update( "{$wpdb->prefix}ct_story_batch_drafts", array( 'state' => wp_json_encode( $state ) ), array( 'id' => $draft_id ) );
$read = mcp_data( 'draft_get', array( 'draft_id' => $draft_id ) );
itinerary_same( array( $written, 'By the lake', true ), array( $read['stories'][0]['text'], $read['away_from_stops']['text'], str_starts_with( $read['note'], '1 more' ) ), 'a draft of the website is read whole' );
$sort = static function( array $state ): array {
    $files = array_map( static fn( $file ) => array( $file['manualStopId'], $file['name'], $file['uploadedMedia']['media_id'] ?? 0 ), $state['files'] );
    usort( $files, static fn( $one, $other ) => strcmp( $one[1], $other[1] ) );
    ksort( $state['bucketMeta'] );
    return array( array_map( static function( $words ) { ksort( $words ); return $words; }, $state['bucketMeta'] ), $files );
};
$back = array_intersect_key( $read, array_flip( array( 'draft_id', 'title', 'stories', 'other_photos', 'away_from_stops' ) ) );
$stored = static fn() => json_decode( itinerary_value( "SELECT state FROM {$wpdb->prefix}ct_story_batch_drafts WHERE id = %d", $draft_id ), true );
mcp_confirmed( 'draft_save', $id + $back, 'Replace the draft' );
itinerary_same( $sort( $state ), $sort( $stored() ), 'and written back whole' );
mcp_confirmed( 'draft_save', $id + array( 'stories' => array(), 'other_photos' => array( array( 'photo_id' => $library[0] ) ) ) + $back, 'no longer be in it: 3' );
itinerary_same( array( 'unassigned', $inn ), array_column( $stored()['files'], 'manualStopId' ), 'a photo that leaves its stop waits for the person, and one that is not uploaded stays' );
itinerary_same( array( 'custom', "stop-{$inn}" ), array_keys( $stored()['bucketMeta'] ), 'with the words for it' );

// A new link shows what the old one did.
mcp_data( 'share_link', $id + array( 'kind' => 'my_stories', 'with_places' => true, 'confirm' => true ) );
mcp_data( 'share_link', $id + array( 'kind' => 'my_stories', 'action' => 'replace', 'confirm' => true ) );
itinerary_same( true, mcp_data( 'my_tour_get', $id )['link_shows_saved_places'], 'saved places stay in the page' );

fwrite( STDOUT, "MCP round trip checks passed.\n" );
