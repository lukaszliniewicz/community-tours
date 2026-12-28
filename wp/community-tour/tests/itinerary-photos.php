<?php
/**
 * Which photos a tour may show, and which files are kept, with a real database.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();

$media_table = "{$wpdb->prefix}ct_media";
$tours_table = "{$wpdb->prefix}ct_tours";
$editor = wp_create_user( 'editor', 'test', 'editor@tours.test' );

function itinerary_photo( int $tour_id, int $user_id, string $name ): array {
    global $wpdb;
    $url = wp_upload_dir()['baseurl'] . "/community-tour/{$name}.jpg";
    wp_mkdir_p( wp_upload_dir()['basedir'] . '/community-tour' );
    file_put_contents( wp_upload_dir()['basedir'] . "/community-tour/{$name}.jpg", 'photo' );
    $wpdb->insert(
        "{$wpdb->prefix}ct_media",
        array( 'tour_id' => $tour_id, 'user_id' => $user_id, 'file_name' => "{$name}.jpg", 'file_url' => $url, 'mime_type' => 'image/jpeg', 'metadata' => '{}', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ) )
    );
    $id = (int) $wpdb->insert_id;

    return array( 'id' => $id, 'url' => $url, 'route' => Community_Tour_Media_Storage::original_route_url( $id ), 'file' => wp_upload_dir()['basedir'] . "/community-tour/{$name}.jpg" );
}

function itinerary_photo_tour( array $fields = array() ): int {
    $tour = itinerary_rest( 'POST', '/tours', $fields + array( 'name' => 'Photos' ), $status );
    itinerary_same( 200, $status, 'a tour is created: ' . wp_json_encode( $tour ) );

    return $tour['id'];
}

$other_tour = itinerary_photo_tour();
$own_tour = itinerary_photo_tour();
$wpdb->update( $tours_table, array( 'allowed_editors' => (string) $editor ), array( 'id' => $own_tour ) );
$secret = itinerary_photo( $other_tour, 1, 'secret-of-another-tour' );
$own = itinerary_photo( $own_tour, $editor, 'photo-of-this-tour' );
$used = itinerary_photo( $own_tour, 1, 'used-in-this-tour' );
$wpdb->update( $tours_table, array( 'loading_icon_url' => $used['url'] ), array( 'id' => $own_tour ) );

// The loading icon is a photo like any other, so an editor cannot open somebody else's with it.
wp_set_current_user( $editor );
$disguised = str_replace( '/media/', '/me%0adia/', $secret['route'] );
foreach ( array( $secret['route'], $secret['url'], $disguised ) as $url ) {
    foreach ( array( 'loading_icon_url', 'loading_bg_url' ) as $column ) {
        $answer = itinerary_rest( 'PUT', "/tours/{$own_tour}", array( $column => $url ), $status );
        itinerary_same( array( 400, 'media_not_available' ), array( $status, $answer['code'] ?? '' ), "{$column} refuses {$url}" );
    }
    $stop = array( 'id' => 'draft_stop', 'title' => 'A', 'coords' => array( 54.35, 18.65 ) );
    foreach ( array( array( 'image' => $url ), array( 'media' => array( array( 'url' => $url, 'type' => 'image' ) ) ), array( 'media' => array( array( 'media_id' => $secret['id'], 'url' => $used['route'], 'type' => 'image' ) ) ) ) as $photo ) {
        itinerary_rest( 'PUT', "/tours/{$own_tour}/itinerary", array( 'days' => array( array( 'id' => 'draft_day', 'title' => 'One', 'stops' => array( $photo + $stop ) ) ) ), $status );
        itinerary_same( 400, $status, 'a stop refuses ' . wp_json_encode( $photo ) );
    }
}
foreach ( array( $used['url'] => $used['route'], $own['route'] => $own['route'], 'none' => 'none', '' => '' ) as $sent => $stored ) {
    itinerary_rest( 'PUT', "/tours/{$own_tour}", array( 'loading_icon_url' => $sent ), $status );
    itinerary_same( array( 200, $stored ), array( $status, itinerary_value( "SELECT loading_icon_url FROM {$tours_table} WHERE id = %d", $own_tour ) ), "the icon '{$sent}' is saved" );
}
wp_set_current_user( 1 );

// Pictures in texts are stored without the signature that a client sends back.
$text = '<p><img src="' . $used['route'] . '?tour_id=5&amp;ct_media_exp=1&amp;ct_media_sig=ab"></p>';
itinerary_rest( 'PUT', "/tours/{$own_tour}", array( 'description' => $text, 'ack_message' => $text ), $status );
itinerary_same( 200, $status, 'texts are saved' );
foreach ( array( 'description', 'ack_message' ) as $column ) {
    itinerary_assert( ! str_contains( (string) itinerary_value( "SELECT {$column} FROM {$tours_table} WHERE id = %d", $own_tour ), 'ct_media_sig' ), "{$column} is stored without a signature" );
    itinerary_assert( str_contains( itinerary_rest( 'GET', "/tours/{$own_tour}" )[ $column ], 'ct_media_sig' ), "{$column} is shown with one" );
}

// The daily cleanup deletes files that nothing uses, and only those.
$stops_table = "{$wpdb->prefix}ct_tour_stops";
$day = array( 'id' => 'draft_day', 'title' => 'One', 'stops' => array( array( 'id' => 'draft_stop', 'title' => 'A', 'coords' => array( 54.35, 18.65 ) ) ) );
itinerary_rest( 'PUT', "/tours/{$own_tour}/itinerary", array( 'days' => array( $day ) ), $status );
itinerary_same( 200, $status, 'an itinerary is saved' );
$kept = array();
foreach ( array( 'url', 'route' ) as $form ) {
    $kept[ $form ] = itinerary_photo( 0, 1, "kept-by-{$form}" );
}
$kept['text'] = itinerary_photo( 0, 1, 'kept-by-text' );
$kept['json'] = itinerary_photo( 0, 1, 'kept-by-json' );
$unused = itinerary_photo( 0, 1, 'used-by-nothing' );
$wpdb->query( $wpdb->prepare( "UPDATE {$stops_table} SET image_url = %s, content_sections = %s WHERE tour_id = %d", $kept['url']['url'] . ',' . $kept['route']['route'], wp_json_encode( array( array( 'title' => 'Map', 'content' => $kept['json']['route'] ) ) ), $own_tour ) );
$wpdb->update( $tours_table, array( 'ack_message' => $kept['text']['route'] ), array( 'id' => $own_tour ) );
do_action( 'community_tour_cleanup_cron' );
foreach ( $kept as $form => $photo ) {
    itinerary_assert( is_file( $photo['file'] ) && null !== itinerary_value( "SELECT id FROM {$media_table} WHERE id = %d", $photo['id'] ), "a photo used by its {$form} is kept" );
}
itinerary_assert( ! is_file( $unused['file'] ) && null === itinerary_value( "SELECT id FROM {$media_table} WHERE id = %d", $unused['id'] ), 'an unused photo is deleted' );

// When a tour is deleted, tours that show its photos take them over. An address in a text is not
// checked when it is saved, so it only keeps the file.
$copied = itinerary_photo( $other_tour, 1, 'shown-by-a-copy' );
$named = itinerary_photo( $other_tour, 1, 'named-in-a-text' );
$wpdb->query( $wpdb->prepare( "UPDATE {$stops_table} SET image_url = %s WHERE tour_id = %d", $copied['route'], $own_tour ) );
$wpdb->update( $tours_table, array( 'description' => "<p>{$named['route']} {$copied['route']}</p>" ), array( 'id' => $own_tour ) );
// The opening screen can have a video. Its address says so, and the list of tours does without it.
$video = itinerary_photo( $own_tour, 1, 'opening' );
$wpdb->update( $media_table, array( 'mime_type' => 'video/mp4' ), array( 'id' => $video['id'] ) );
itinerary_rest( 'PUT', "/tours/{$own_tour}", array( 'loading_bg_url' => $video['route'] ), $status );
$sent = itinerary_rest( 'GET', "/tours/{$own_tour}" )['loading_bg_url'];
itinerary_assert( str_contains( $sent, "/media/{$video['id']}/original" ) && str_ends_with( $sent, '.mp4' ), "the address shows that it is a video: {$sent}" );
itinerary_rest( 'PUT', "/tours/{$own_tour}", array( 'loading_bg_url' => $sent ), $status );
itinerary_same( array( 200, $video['route'] ), array( $status, itinerary_value( "SELECT loading_bg_url FROM {$tours_table} WHERE id = %d", $own_tour ) ), 'and is stored without that' );
// The sign in front of it is found by the address it had when tour files were still public.
foreach ( array( $own['url'] => true, 'none' => false ) as $sign => $is_photo ) {
    $wpdb->update( $tours_table, array( 'loading_icon_url' => $sign ), array( 'id' => $own_tour ) );
    $shown = itinerary_rest( 'GET', "/tours/{$own_tour}" )['loading_icon_url'];
    itinerary_assert( $is_photo ? str_contains( $shown, '/community-tour/v1/media/' ) : 'none' === $shown, "the sign {$sign} is shown as {$shown}" );
}
$listed = array_column( itinerary_rest( 'GET', '/tours/directory' ), null, 'id' )[ $own_tour ];
itinerary_assert( ! str_contains( wp_json_encode( $listed['images'], JSON_UNESCAPED_SLASHES ), "/media/{$video['id']}/" ), 'the list of tours shows no video as a picture' );

// Old addresses of the smaller pictures, help pages and drafts count as well.
$smaller = array();
$day_id = itinerary_value( "SELECT id FROM {$wpdb->prefix}ct_tour_days WHERE tour_id = %d", $own_tour );
foreach ( array( 'thumb.jpg', 'card.webp', 'large.webp', 'hero.jpg' ) as $ending ) {
    $smaller[ $ending ] = itinerary_photo( $other_tour, 1, 'smaller-' . strtok( $ending, '.' ) );
    $wpdb->insert( "{$wpdb->prefix}ct_tour_stops", array( 'tour_id' => $own_tour, 'day_id' => $day_id, 'title' => $ending, 'image_url' => str_replace( '.jpg', "-{$ending}", $smaller[ $ending ]['url'] ) ) );
}
$elsewhere = array();
foreach ( array( 'general-help', 'help-poster', 'draft', 'draft-list' ) as $place ) {
    $elsewhere[ $place ] = itinerary_photo( $other_tour, 1, "in-{$place}" );
}
$wpdb->insert( "{$wpdb->prefix}ct_docs", array( 'scope' => 'global', 'tour_id' => 0, 'markdown' => "![Map]({$elsewhere['general-help']['route']})" ) );
$wpdb->insert( "{$wpdb->prefix}ct_docs_media", array( 'scope' => 'global', 'tour_id' => 0, 'placeholder_id' => 'clip', 'poster_url' => $elsewhere['help-poster']['url'] ) );
$wpdb->insert( "{$wpdb->prefix}ct_story_batch_drafts", array( 'user_id' => $editor, 'tour_id' => $own_tour, 'title' => 'Draft', 'state' => wp_json_encode( array( 'files' => array( array( 'uploadedMedia' => array( 'media_id' => $elsewhere['draft']['id'], 'type' => 'image' ) ) ) ) ), 'media_ids' => "999999,{$elsewhere['draft-list']['id']}" ) );
itinerary_rest( 'DELETE', "/tours/{$other_tour}", null, $status );
itinerary_same( 200, $status, 'the other tour is deleted' );
itinerary_same( (string) $own_tour, itinerary_value( "SELECT tour_id FROM {$media_table} WHERE id = %d", $copied['id'] ), 'the copy takes its picture over' );
itinerary_same( '0', itinerary_value( "SELECT tour_id FROM {$media_table} WHERE id = %d", $named['id'] ), 'a text does not' );
itinerary_assert( is_file( $copied['file'] ) && is_file( $named['file'] ), 'both files are kept' );
foreach ( $smaller as $ending => $photo ) {
    itinerary_assert( is_file( $photo['file'] ), "a photo shown by its old address -{$ending} is kept" );
    itinerary_same( (string) $own_tour, itinerary_value( "SELECT tour_id FROM {$media_table} WHERE id = %d", $photo['id'] ), "and taken over by the tour that shows -{$ending}" );
}
foreach ( $elsewhere as $place => $photo ) {
    itinerary_assert( is_file( $photo['file'] ) && null !== itinerary_value( "SELECT id FROM {$media_table} WHERE id = %d", $photo['id'] ), "a photo used in {$place} is kept" );
}
itinerary_assert( ! is_file( $secret['file'] ) && null === itinerary_value( "SELECT id FROM {$media_table} WHERE id = %d", $secret['id'] ), 'what nobody uses goes with its tour' );

// Older versions had no limit for photos on a stop. Such a stop can be saved, but not grow.
$gallery = array_map( static fn( $number ) => array( 'url' => "https://elsewhere.test/{$number}.jpg", 'type' => 'image' ), range( 1, Community_Tour_Tour_Limits::STOP_MEDIA + 3 ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$stops_table} SET media = %s WHERE tour_id = %d", wp_json_encode( $gallery ), $own_tour ) );
$days = itinerary_rest( 'GET', "/tours/{$own_tour}/itinerary" );
itinerary_rest( 'PUT', "/tours/{$own_tour}/itinerary", array( 'days' => $days ), $status );
itinerary_same( 200, $status, 'a long gallery is saved again' );
$days[0]['stops'][0]['media'][] = array( 'url' => 'https://elsewhere.test/more.jpg', 'type' => 'image' );
itinerary_rest( 'PUT', "/tours/{$own_tour}/itinerary", array( 'days' => $days ), $status );
itinerary_same( 413, $status, 'but does not grow' );

fwrite( STDOUT, "PASS: photos of tours\n" );
