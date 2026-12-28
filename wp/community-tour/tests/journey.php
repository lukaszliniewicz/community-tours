<?php
/**
 * The page with one traveller's own stories, in a real WordPress: what is on it, who can open it and for how long.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
require __DIR__ . '/support/story-support.php';
itinerary_start_plugin();

foreach ( array( 'anna', 'ben' ) as $name ) {
    $people[ $name ] = wp_insert_user( array( 'user_login' => "{$name}-login", 'user_nicename' => $name, 'user_pass' => 'x', 'user_email' => "{$name}@tours.test", 'display_name' => ucfirst( $name ) . ' Tester' ) );
}
list( 'anna' => $anna, 'ben' => $ben ) = $people;
wp_set_current_user( 1 );
$tour_id = itinerary_rest( 'POST', '/tours', array( 'name' => 'Harbour walk', 'timezone' => 'Europe/Oslo', 'visibility' => 'participants_only', 'allowed_participants' => "{$anna},{$ben}" ) )['id'];
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array(
    array( 'id' => 'draft_a', 'title' => 'One', 'actual_date' => '2027-09-14', 'stops' => array( array( 'title' => 'Fish market', 'coords' => array( 60.39, 5.32 ) ) ) ),
    array( 'id' => 'draft_b', 'title' => 'Two', 'actual_date' => '2027-09-15', 'stops' => array( array( 'title' => 'Boat', 'coords' => array( 60.4, 5.32 ) ) ) ),
) ) );
list( $market, $boat ) = array_column( $wpdb->get_results( "SELECT id FROM {$wpdb->prefix}ct_tour_stops ORDER BY id", ARRAY_A ), 'id' );
$place = static fn( $story, $stop, $more = array() ) => $wpdb->update( "{$wpdb->prefix}ct_stories", $more + array( 'stop_id' => $stop ), array( 'id' => $story ) );

$photo = story_test_photo( 'herring', $anna );
$photo['item'] += array( 'caption' => 'Herring', 'annotations' => array( 'viewBox' => '0 0 10 10', 'elements' => array( array( 'type' => 'rect' ) ) ) );
$place( story_test_story( $anna, '<p>On the boat with @ben</p>' ), $boat );
$place( story_test_story( $anna, '<p>So much herring</p>', array( $photo ) ), $market );
$place( story_test_story( $anna, '<p>For us only</p>' ), $market, array( 'visibility' => 'participants_only' ) );
$bens = story_test_story( $ben, '<p>By Ben</p>' );
story_test_story( $anna, '<p>A reply to Ben</p>', array(), $bens );
$place( story_test_story( $anna, '<p>Home again</p>' ), 0, array( 'created_at' => '2027-09-17 10:00:00' ) );

$find = static function( $address, $viewer = 0 ) {
    wp_set_current_user( $viewer );
    $journey = Community_Tour_Journey_Service::find( $address );
    return is_wp_error( $journey ) ? $journey->get_error_data()['status'] : $journey;
};
$key = static function( $person, $body = array() ) use ( $tour_id ) {
    wp_set_current_user( $person );
    return itinerary_rest( 'POST', "/tours/{$tour_id}/profile/token", $body )['share_token'];
};

$address = "{$tour_id}-" . $key( $anna );
$journey = $find( $address );
itinerary_same( array( 'Anna Tester', 'Harbour walk', '' ), array( $journey['name'], $journey['tourName'], $journey['tourUrl'] ), 'a visitor sees whose stories these are, and no way into the tour' );
itinerary_same( array( '<p>So much herring</p>', '<p>On the boat with @ben</p>', '<p>Home again</p>' ), array_column( $journey['stories'], 'content' ), 'her own stories in the order of the tour, without replies and without those for participants' );
itinerary_same( array( array( '2027-09-14', 'Fish market' ), array( '2027-09-15', 'Boat' ) ), array_map( static fn( $story ) => array( $story['date'], $story['place'] ), array_slice( $journey['stories'], 0, 2 ) ), 'with the day and the stop' );
itinerary_same( array( array( 'username' => 'Ben Tester', 'name' => 'Ben Tester' ) ), array_values( $journey['stories'][1]['mentions'] ), 'people who are mentioned appear by name, without a profile or a number' );
itinerary_same( array( 'Herring', 1 ), array( $journey['stories'][0]['media'][0]['caption'], count( $journey['stories'][0]['media'][0]['annotations']['elements'] ) ), 'photos keep their caption and what was drawn on them' );
itinerary_same( array(), $journey['places'], 'saved places are not on it' );

$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_media WHERE id = %d", $photo['id'] ), ARRAY_A );
$open = static function( $url ) use ( $row ) {
    $request = new WP_REST_Request();
    parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
    $request->set_query_params( $query );
    return Community_Tour_Media_Reference_Service::can_request_access_media( $row, $request );
};
$url = $journey['stories'][0]['media'][0]['large_url'];
itinerary_same( array( true, false ), array( $open( $url ), $open( strtok( $url, '?' ) ) ), 'a visitor can open her photo through this page, and only through it' );

$wpdb->insert( "{$wpdb->prefix}ct_tour_bookmarks", array( 'tour_id' => $tour_id, 'user_id' => $anna, 'stop_id' => 0, 'lat' => 60.1, 'lng' => 5.1, 'title' => 'My bench' ) );
$wpdb->insert( "{$wpdb->prefix}ct_tour_bookmarks", array( 'tour_id' => $tour_id, 'user_id' => $anna, 'stop_id' => $boat, 'title' => 'Boat' ) );
$key( $anna, array( 'include_places' => true ) );
itinerary_same( array( 'My bench' ), array_column( $find( $address )['places'], 'title' ), 'until she chooses to show them, and stops of the tour stay out' );
itinerary_same( true, str_contains( $find( $address, $ben )['tourUrl'], '/harbour-walk' ), 'somebody who can see the tour gets the way there' );

itinerary_same( array( 404, 404, 404, 404 ), array( $find( "{$tour_id}-abcdefghijklmnopqrstuvwx" ), $find( (string) $tour_id ), $find( '' ), $find( ( $tour_id + 1 ) . strstr( $address, '-' ) ) ), 'any other address finds nothing' );
wp_set_current_user( 1 );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'token_links_enabled' => 0 ) );
itinerary_same( array( 403, 'Anna Tester' ), array( $find( $address ), $find( $address, $ben )['name'] ), 'where links without a login are off, it is for people who can see the tour' );
wp_set_current_user( 1 );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'token_links_enabled' => 1, 'allowed_participants' => (string) $ben ) );
itinerary_same( 404, $find( $address ), 'it ends when she is taken off the tour' );
wp_set_current_user( 1 );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'allowed_participants' => "{$anna},{$ben}" ) );
$guest = wp_insert_user( array( 'user_login' => 'guest', 'user_pass' => 'x', 'user_email' => 'guest@tours.test' ) );
$token = $wpdb->get_var( $wpdb->prepare( "SELECT share_token FROM {$wpdb->prefix}ct_tours WHERE id = %d", $tour_id ) );
wp_set_current_user( $guest );
$refused = itinerary_rest( 'POST', "/tours/{$tour_id}/profile/token", array( 'token' => $token ), $status );
itinerary_same( array( 403, 'not_on_tour' ), array( $status, $refused['code'] ), 'somebody who sees the tour only through a link gets no address that would never open' );
wp_set_current_user( $anna );
itinerary_rest( 'POST', "/tours/{$tour_id}/profile/token", array( 'action' => 'revoke' ) );
itinerary_same( 404, $find( $address ), 'and when she stops sharing' );

echo "Journey checks passed.\n";
