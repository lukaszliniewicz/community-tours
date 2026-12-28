<?php
/**
 * Exports, imports and deletes tours, and generates route lines, in a real WordPress.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();
$prefix = $wpdb->prefix;

/** Registers a photo with a file of its own. */
function itinerary_photo( string $name, int $tour_id, int $user_id = 1, int $width = 40 ): array {
    global $wpdb;
    $folder = wp_upload_dir()['basedir'] . '/community-tour';
    wp_mkdir_p( $folder );
    $image = imagecreatetruecolor( $width, (int) ( $width * 0.75 ) );
    for ( $x = 0; $x < $width; $x += 4 ) {
        imagefilledrectangle( $image, $x, 0, $x + 3, $width, imagecolorallocate( $image, $x % 256, ( $x * 7 ) % 256, 90 ) );
    }
    imagejpeg( $image, "{$folder}/{$name}.jpg" );
    $url = wp_upload_dir()['baseurl'] . "/community-tour/{$name}.jpg";
    $wpdb->insert( "{$wpdb->prefix}ct_media", array( 'tour_id' => $tour_id, 'user_id' => $user_id, 'file_name' => "{$name}.jpg", 'file_url' => $url, 'mime_type' => 'image/jpeg' ) );

    return array( 'id' => $wpdb->insert_id, 'media_id' => $wpdb->insert_id, 'url' => $url, 'type' => 'image', 'path' => "{$folder}/{$name}.jpg" );
}

// A tour with everything that used to be lost: quotes, line breaks, Japanese, links and polylines.
$tour_id = itinerary_rest( 'POST', '/tours', array(
    'name'             => '京都 "Autumn" tour',
    'description'      => "<p>It's a \"test\" with C:\\temp &amp; a <a href=\"https://a.test/?x=1&amp;y=2\">link</a></p>",
    'visibility'       => 'public',
    'custom_fields'    => array( array( 'id' => 'f1', 'label' => '集合 "point"', 'type' => 'link' ) ),
    'content_sections' => array( array( 'title' => 'Say "hi"', 'content' => '<p>京都駅 <a href="https://a.test/">x</a></p>' ) ),
    'documents'        => array( array( 'title' => "O'Neil \"map\"", 'url' => 'https://a.test/m.pdf', 'visibility' => 'logged_in' ) ),
) )['id'];
$photo = itinerary_photo( 'temple', $tour_id );
$spare = itinerary_photo( 'unused', $tour_id );
$path = $photo['path'];
unset( $photo['path'] );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array(
    array( 'title' => '一日目', 'date_string' => "1 May\"", 'actual_date' => '2027-05-01', 'stops' => array(
        array(
            'title'           => '清水寺 "Kiyomizu"',
            'coords'          => array( 34.994857, 135.785046 ),
            'desc'            => "<p>Back\\slash and \"quotes\"</p>",
            'media'           => array( $photo + array( 'caption' => "He said \"京都\", then \\ left" ) ),
            'custom_data'     => array( 'meet' => "京都駅\nplatform \"3\"" ),
            'transit_to_next' => array( 'enabled' => true, 'mode' => 'train', 'notes' => "Line 1\nLine \"2\"" ),
        ),
        array( 'title' => 'B', 'coords' => array( 35, 135 ) ),
    ) ),
) ), $status );
itinerary_same( 200, $status, 'the tour is saved' );
list( $first, $second ) = itinerary_column( "SELECT id FROM {$prefix}ct_tour_stops WHERE tour_id = %d ORDER BY sort_order", $tour_id );
$polyline = '_p~iF~ps|U\\_ulLnnqC_mqNvxq`@';
$rail = wp_json_encode( array( 'type' => 'LineString', 'coordinates' => array_map( static fn( $n ) => array( 135 + $n / 1e5, 35.123456 ), range( 1, 19000 ) ) ) );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'route_legs' => array(
    "{$first}_{$second}" => array( 'mode' => 'stadia_auto', 'geometry' => $polyline, 'distance' => 2 ),
    "{$second}_{$first}" => array( 'mode' => 'osm_rail', 'geometry' => $rail, 'distance' => 2 ),
) ), $status );
itinerary_same( 200, $status, 'the lines are saved' );
$wpdb->insert( "{$prefix}ct_stories", array( 'tour_id' => $tour_id, 'stop_id' => $first, 'user_id' => 7, 'content' => 'Story "one" 寺', 'created_at' => '2025-10-01 10:00:00' ) );
$story_id = $wpdb->insert_id;
$wpdb->insert( "{$prefix}ct_stories", array( 'tour_id' => $tour_id, 'stop_id' => $first, 'parent_id' => $story_id, 'user_id' => 8, 'content' => 'Reply', 'created_at' => '2025-10-02 10:00:00' ) );
$wpdb->insert( "{$prefix}ct_stories", array( 'tour_id' => $tour_id, 'stop_id' => 999999, 'user_id' => 8, 'content' => 'Stop is gone', 'created_at' => '2025-10-03 10:00:00' ) );
$wpdb->insert( "{$prefix}ct_story_likes", array( 'story_id' => $story_id, 'user_id' => 7 ) );

$export = itinerary_rest( 'GET', "/tours/{$tour_id}/export", null, $status );
itinerary_same( 200, $status, 'the tour is exported' );
itinerary_same( false, array_key_exists( 'share_token', $export['tour'] ), 'without its access link' );
$import = itinerary_rest( 'POST', '/tours/import', $export, $status );
itinerary_same( 200, $status, 'and imported: ' . wp_json_encode( $import ) );
$copy_id = $import['tour_id'];

$columns = array(
    'ct_tours'      => 'description, custom_fields, content_sections, documents',
    'ct_tour_days'  => 'title, date_string, actual_date, description, day_number',
    'ct_tour_stops' => 'title, location_name, latitude, longitude, description, custom_data, transit_to_next, content_sections, sort_order',
    'ct_stories'    => 'content, created_at',
    'ct_route_legs' => 'mode, geometry, distance',
);
foreach ( $columns as $table => $names ) {
    $owner = 'ct_tours' === $table ? 'id' : 'tour_id';
    // Replies are stored after all other stories.
    $order = 'ct_stories' === $table ? 'created_at' : 'id';
    $rows = static fn( $id ) => $wpdb->get_results( "SELECT {$names} FROM {$prefix}{$table} WHERE {$owner} = {$id} ORDER BY {$order}", ARRAY_A );
    itinerary_same( $rows( $tour_id ), $rows( $copy_id ), "{$table} is copied exactly" );
}
$media_of = static fn( $id ) => wp_array_slice_assoc( json_decode( itinerary_value( "SELECT media FROM {$prefix}ct_tour_stops WHERE tour_id = %d ORDER BY id", $id ), true )[0], array( 'media_id', 'url', 'type', 'caption' ) );
itinerary_same( $media_of( $tour_id ), $media_of( $copy_id ), 'photos are copied with their captions' );
itinerary_same( 'He said "京都", then \\ left', $media_of( $copy_id )['caption'], 'the caption is what was typed' );
itinerary_assert( str_contains( (string) itinerary_value( "SELECT custom_fields FROM {$prefix}ct_tours WHERE id = %d", $copy_id ), '"link"' ), 'a link field stays one' );
itinerary_same( array( 'participants_only', '' ), array_values( $wpdb->get_row( "SELECT visibility, allowed_editors FROM {$prefix}ct_tours WHERE id = {$copy_id}", ARRAY_A ) ), 'the copy is private' );
itinerary_same(
    array( '1', '1', '0' ),
    itinerary_column( "SELECT IF(stop_id = 0, 0, 1) FROM {$prefix}ct_stories WHERE tour_id = %d ORDER BY created_at", $copy_id ),
    'a story whose stop is gone goes to the tour'
);
$notes = implode( ' ', $import['notes'] );
foreach ( array( 'Photos and videos were not copied as files (2', 'Likes were not copied (1', 'under your name', 'Access settings', 'help pages', 'no longer exists' ) as $expected ) {
    itinerary_assert( str_contains( $notes, $expected ), "the result says: {$expected}" );
}
itinerary_rest( 'POST', '/tours/import', array( 'format_version' => 99 ) + $export, $status );
itinerary_same( 400, $status, 'a newer format is refused' );
$tours = itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_tours" );
$broken = $export;
$broken['stops'][1]['title'] = str_repeat( 'x', 501 );
$error = itinerary_rest( 'POST', '/tours/import', $broken, $status );
itinerary_same( array( 400, 'title', $tours ), array( $status, $error['data']['field'], itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_tours" ) ), 'a refused import names the field and leaves nothing behind' );

// Deleting the original keeps the photo that the copy uses.
$spare_path = $spare['path'];
$wpdb->query( "CREATE TRIGGER refuse BEFORE DELETE ON {$prefix}ct_tour_days FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'" );
$wpdb->suppress_errors( true );
itinerary_rest( 'DELETE', "/tours/{$tour_id}", null, $status );
$wpdb->suppress_errors( false );
$wpdb->query( 'DROP TRIGGER refuse' );
itinerary_same( array( 503, true, true, '2' ), array( $status, file_exists( $path ), file_exists( $spare_path ), itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_media WHERE tour_id = %d", $tour_id ) ), 'when the database refuses, files and rows are kept' );
itinerary_rest( 'DELETE', "/tours/{$tour_id}", null, $status );
itinerary_same( array( 200, true, false ), array( $status, file_exists( $path ), file_exists( $spare_path ) ), 'only files that no other tour uses are deleted' );
itinerary_same( (string) $copy_id, itinerary_value( "SELECT tour_id FROM {$prefix}ct_media WHERE id = %d", $photo['id'] ), 'the photo now belongs to the copy' );
foreach ( array_keys( $columns ) as $table ) {
    $owner = 'ct_tours' === $table ? 'id' : 'tour_id';
    itinerary_same( '0', itinerary_value( "SELECT COUNT(*) FROM {$prefix}{$table} WHERE {$owner} = %d", $tour_id ), "{$table} has nothing left of the tour" );
}

// An editor who is not an administrator keeps photos that other people uploaded.
$editor = wp_insert_user( array( 'user_login' => 'editor', 'user_pass' => 'x', 'role' => 'subscriber' ) );
$tour_id = itinerary_rest( 'POST', '/tours', array( 'name' => 'Shared', 'allowed_editors' => (string) $editor ) )['id'];
$others = itinerary_photo( 'others', 0 );
unset( $others['path'] );
$cover = itinerary_photo( 'cover', 0 );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'title' => 'One', 'stops' => array( array( 'title' => 'A', 'coords' => array( 1, 2 ), 'image' => $cover['url'], 'media' => array( $others ) ) ) ) ) ) );
wp_set_current_user( $editor );
$itinerary = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
itinerary_same( 1, count( $itinerary[0]['stops'][0]['media'] ), 'the editor sees the photo' );
$itinerary[0]['stops'][0]['title'] = 'Aa';
$itinerary[0]['stops'][0]['media'][0]['caption'] = 'New caption';
$result = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ), $status );
itinerary_same( 200, $status, 'the editor can save: ' . wp_json_encode( $result ) );
$stored = $wpdb->get_row( "SELECT title, image_url, media FROM {$prefix}ct_tour_stops WHERE tour_id = {$tour_id}", ARRAY_A );
$stored_media = json_decode( $stored['media'], true );
itinerary_same( array( 'Aa', rest_url( "community-tour/v1/media/{$cover['id']}/original" ), $others['id'], 'New caption' ), array( $stored['title'], $stored['image_url'], $stored_media[0]['media_id'] ?? null, $stored_media[0]['caption'] ?? null ), 'and the photos stay' );
$itinerary[0]['stops'][0]['media'][] = array( 'id' => $photo['id'], 'media_id' => $photo['id'], 'url' => $photo['url'] );
$error = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => $itinerary ), $status );
itinerary_same( array( 400, 'media_not_available' ), array( $status, $error['code'] ), 'a photo of another tour is refused and not silently dropped' );

// Route lines: a provider that fails does not cost anybody a line.
wp_set_current_user( $editor );
$provider = static fn() => new WP_Error( 'down', 'down' );
add_filter( 'pre_http_request', static function( $result, $arguments, $url ) use ( &$provider ) {
    return $provider( $url );
}, 10, 3 );
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'id' => $itinerary[0]['id'], 'stops' => array(
    array( 'id' => $itinerary[0]['stops'][0]['id'], 'transit_to_next' => array( 'enabled' => true, 'mode' => 'train' ) ),
    array( 'title' => 'B', 'coords' => array( 1.1, 2.1 ) ),
) ) ) ), $status );
itinerary_same( 200, $status, 'a second stop is added' );
list( $first, $second ) = itinerary_column( "SELECT id FROM {$prefix}ct_tour_stops WHERE tour_id = %d ORDER BY sort_order", $tour_id );
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'route_legs' => array( "{$first}_{$second}" => array( 'mode' => 'osm_rail', 'geometry' => $polyline, 'distance' => 4 ) ) ) );
$result = itinerary_rest( 'POST', "/tours/{$tour_id}/generate-route", array(), $status );
itinerary_same( array( 200, "{$first}_{$second}" ), array( $status, $result['failed_legs'][0]['leg'] ?? null ), 'the failure is reported: ' . wp_json_encode( $result ) );
itinerary_same( $polyline, itinerary_value( "SELECT geometry FROM {$prefix}ct_route_legs WHERE origin_stop_id = %d", $first ), 'the line is kept' );
$provider = static fn() => array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '{"features":[{"properties":{"track-length":"5000"},"geometry":{"coordinates":[[2,1],[2.1,1.1]]}}]}' );
$leg = itinerary_rest( 'POST', "/tours/{$tour_id}/generate-route", array( 'origin' => array( 1, 2 ), 'destination' => array( 1.1, 2.1 ), 'mode' => 'osm_rail' ), $status );
itinerary_same( array( 200, 5 ), array( $status, $leg['distance'] ), 'one line can be asked for without saving it: ' . wp_json_encode( $leg ) );
itinerary_same( $polyline, itinerary_value( "SELECT geometry FROM {$prefix}ct_route_legs WHERE origin_stop_id = %d", $first ), 'the saved line is unchanged' );

// A place search that fails says so and is tried again.
$provider = static fn() => new WP_Error( 'down', 'down' );
itinerary_rest( 'GET', "/locations/search?query=Kyoto&tour_id={$tour_id}", null, $status );
itinerary_same( 502, $status, 'a failed search is an error' );
$provider = static fn() => array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '[{"display_name":"Kyoto","lat":"35","lon":"135"}]' );
itinerary_same( 'Kyoto', itinerary_rest( 'GET', "/locations/search?query=Kyoto&tour_id={$tour_id}", null, $status )[0]['name'] ?? null, 'the next one works' );

fwrite( STDOUT, "Itinerary transfer checks passed.\n" );
