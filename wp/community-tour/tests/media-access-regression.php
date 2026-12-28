<?php

declare(strict_types=1);

require __DIR__ . '/support/media-harness.php';

global $wpdb;
// 1 is an administrator, 5 edits tour 10, 6 takes part in it, 7 is a stranger
// who can write stories in the public tour 20.
$wpdb->insert( 'wp_ct_tours', array( 'id' => 10, 'visibility' => 'participants_only', 'allowed_editors' => '5', 'allowed_participants' => '6' ) );
$wpdb->insert( 'wp_ct_tours', array( 'id' => 20, 'visibility' => 'public', 'allowed_participants' => '7' ) );

$secret = ct_add_photo( 5, 10 );
$secret_id = $secret['media_id'];
$route = "https://example.test/wp-json/community-tour/v1/media/{$secret_id}/original";

$store = static function( $photo_url, $media, int $tour_id = 20 ) {
    $service = new Community_Tour_Upload_Service();
    return array(
        'photo_url' => $service->canonicalize_image_url_list( $photo_url, $tour_id ),
        'media'     => $service->canonicalize_media_payload_for_storage( $media, $tour_id ),
        'rejected'  => $service->take_rejected_media(),
    );
};

// Someone else's photo cannot be taken over through a story, whatever form its
// address has.
$GLOBALS['ct_user'] = 7;
$forged = array(
    $route,
    $route . '?tour_id=20',
    strtoupper( 'https' ) . substr( $route, 5 ),
    "https://attacker.test/wp-json/community-tour/v1/media/{$secret_id}/original",
    "https://example.test/wp-json/community-tour/v1/media/{$secret_id}/derivative/large",
    "https://example.test/?rest_route=/community-tour/v1/media/{$secret_id}/original",
    "https://example.test/wp-json/community-tour/v1/media/{$secret_id}/original/../original",
    "https://example.test/wp-json/community-tour/v1/media/{$secret_id}%2Foriginal",
    "/wp-json/community-tour/v1/media/{$secret_id}/original",
    // Characters that disappear when an address is cleaned.
    "https://example.test/wp-json/community-tour/v1/me%0adia/{$secret_id}/original",
    "https://example.test/wp-json/community-tour/v1/me%0%0dadia/{$secret_id}/original",
    "https://example.test/wp-json/community-tour/v1/me\"dia/{$secret_id}/original",
    "https://example.test/wp-json/community-tour/v1/media/<{$secret_id}>/original",
    "https://exam\\ple.test/wp-json/community-tour/v1/media/{$secret_id}/original",
);
foreach ( $forged as $url ) {
    $stored = $store( $url, array( array( 'url' => $url, 'type' => 'image' ) ) );
    ct_assert( '' === $stored['photo_url'] && '[]' === $stored['media'], "a stranger cannot store {$url}" );
    ct_assert( 2 === count( $stored['rejected'] ), 'and the refusal is reported' );
}
foreach ( array( 'thumb_url', 'large_url', 'poster_url' ) as $field ) {
    $stored = $store( '', array( array( 'url' => 'https://elsewhere.test/a.mp4', 'type' => 'video', $field => str_replace( '/media/', '/me%0adia/', $route ) ) ) );
    ct_assert( '[]' === $stored['media'], "nor hide it in {$field}" );
}
$by_id = $store( '', array( array( 'media_id' => $secret_id, 'url' => 'https://elsewhere.test/a.jpg' ) ) );
ct_assert( '[]' === $by_id['media'] && 'not_allowed' === $by_id['rejected'][0]['reason'], 'nor by naming its number' );
$missing = $store( '', array( array( 'media_id' => 999, 'url' => 'https://elsewhere.test/a.jpg' ) ) );
ct_assert( 'missing' === $missing['rejected'][0]['reason'], 'a photo that does not exist is told apart' );

// Words are not references, even when they have been stored before this version.
$wpdb->insert( 'wp_ct_stories', array( 'id' => 1, 'tour_id' => 10, 'user_id' => 7, 'visibility' => 'tour', 'photo_url' => 'https://attacker.test/?x=' . $route, 'media' => json_encode( array( array( 'media_id' => 0, 'url' => 'https://attacker.test/a.jpg', 'caption' => $route ) ) ) ) );
ct_assert( ! Community_Tour_Media_Reference_Service::is_media_referenced_by_tour( ct_media_row( $secret_id ), 10 ), 'an address inside a caption or another address counts for nothing' );
$wpdb->insert( 'wp_ct_stories', array( 'id' => 2, 'tour_id' => 10, 'user_id' => 7, 'visibility' => 'tour', 'photo_url' => "https://attacker.test/wp-json/community-tour/v1/media/{$secret_id}/original" ) );
ct_assert( ! Community_Tour_Media_Reference_Service::is_media_referenced_by_tour( ct_media_row( $secret_id ), 10 ), 'nor does the right path on another host' );
$ten = $secret_id * 10 + 1;
$wpdb->insert( 'wp_ct_stories', array( 'id' => 3, 'tour_id' => 10, 'user_id' => 7, 'visibility' => 'tour', 'photo_url' => "https://example.test/wp-json/community-tour/v1/media/{$ten}/original" ) );
ct_assert( ! Community_Tour_Media_Reference_Service::is_media_referenced_by_tour( ct_media_row( $secret_id ), 10 ), 'nor does a number that only begins the same way' );
$wpdb->query( 'DELETE FROM wp_ct_stories' );

// An address written down before its number was given out opens nothing.
$next_id = (int) $wpdb->get_var( 'SELECT MAX(id) FROM wp_ct_media' ) + 1;
$wpdb->insert( 'wp_ct_stories', array( 'id' => 4, 'tour_id' => 20, 'user_id' => 7, 'visibility' => 'tour', 'photo_url' => "https://example.test/wp-json/community-tour/v1/media/{$next_id}/original" ) );
$later = ct_add_photo( 5, 10 );
ct_assert( $later['media_id'] > $next_id && null === ct_media_row( $next_id ), 'a number that a story already names is skipped' );
$wpdb->query( 'DELETE FROM wp_ct_stories' );

// The author's own photo, and what comes back, still work.
$GLOBALS['ct_user'] = 7;
$own = ct_add_photo( 7, 20 );
$stored = $store( $own['url'], array( array( 'media_id' => $own['media_id'], 'url' => $own['url'], 'caption' => 'Bridge' ) ) );
ct_assert( false === strpos( $stored['photo_url'] . $stored['media'], 'ct_media_sig' ) && '' !== $stored['photo_url'], 'addresses are stored without a signature' );
$item = json_decode( $stored['media'], true )[0];
ct_assert( $own['media_id'] === $item['media_id'] && 'Bridge' === $item['caption'] && array() === $stored['rejected'], 'the media item is stored' );

// Tours whose photos were added by somebody else: saving the tour again must
// keep them. Editor 5 saves; the photo belongs to participant 6.
$wpdb->insert( 'wp_ct_tour_stops', array( 'id' => 1, 'tour_id' => 10, 'image_url' => '', 'media' => '' ) );
$GLOBALS['ct_user'] = 5;
$participants = ct_add_photo( 6, 10 );
$stored = $store( $participants['url'], array( array( 'media_id' => $participants['media_id'], 'url' => $participants['url'] ) ), 10 );
ct_assert( '' !== $stored['photo_url'] && array() === $stored['rejected'], 'a tour editor may use every photo of the tour' );

// Existing content, as the live site has it: photos without a tour (0 or
// NULL), used in a tour, added by another person.
foreach ( array( 0, null ) as $index => $no_tour ) {
    $old = ct_add_photo( 1, 10 );
    $old_id = $old['media_id'];
    $wpdb->query( 'UPDATE wp_ct_media SET tour_id = ' . ( null === $no_tour ? 'NULL' : 0 ) . " WHERE id = {$old_id}" );
    $url = Community_Tour_Media_Storage::original_route_url( $old_id );
    $stop_id = 10 + $index;
    $wpdb->insert( 'wp_ct_tour_stops', array( 'id' => $stop_id, 'tour_id' => 10, 'image_url' => $url, 'media' => json_encode( array( array( 'id' => $old_id, 'media_id' => $old_id, 'url' => $url ) ) ) ) );

    $GLOBALS['ct_user'] = 5;
    $stored = $store( $url, array( array( 'media_id' => $old_id, 'url' => $url ) ), 10 );
    ct_assert( '' !== $stored['photo_url'] && '[]' !== $stored['media'], 'saving the tour again keeps a photo without a tour' );

    $response = ( new Community_Tour_Upload_Service() )->enrich_media_items_for_response( json_decode( $stored['media'], true ), new WP_REST_Request(), 10 );
    $GLOBALS['ct_user'] = 0;
    ct_assert( ct_can_open( $response[0]['thumb_url'], $old_id ) && ct_can_open( $response[0]['url'], $old_id ), 'whoever may open the tour sees it' );
    ct_assert( ! ct_can_open( $url, $old_id ) && ! ct_can_open( $url . '?tour_id=10', $old_id ), 'and nobody else does, as before' );
    $GLOBALS['ct_user'] = 7;
    $stolen = $store( $url, array( array( 'media_id' => $old_id ) ) );
    ct_assert( '' === $stolen['photo_url'] && '[]' === $stolen['media'], 'nor can a stranger use it in another tour' );
}

// Files from before media became private: the old public address, and the
// names of its smaller copies, still find their row.
$GLOBALS['ct_user'] = 1;
$old = ct_add_photo( 5, 10 );
$metadata = ct_media_metadata( $old['media_id'] );
$metadata['legacy_urls'] = array( 'https://example.test/wp-content/uploads/community-tour/tour_10/temple.jpg' );
$wpdb->update( 'wp_ct_media', array( 'metadata' => json_encode( $metadata ), 'file_name' => 'temple.jpg' ), array( 'id' => $old['media_id'] ) );
$service = new Community_Tour_Upload_Service();
foreach ( array( 'temple.jpg', 'temple-large.jpg' ) as $name ) {
    $canonical = $service->canonicalize_image_url_list( "https://example.test/wp-content/uploads/community-tour/tour_10/{$name}", 10, true );
    ct_assert( Community_Tour_Media_Storage::original_route_url( $old['media_id'] ) === $canonical, "{$name} leads to its row" );
}

// ../ in an address reaches no file, and gives no hint about which exist.
file_put_contents( ABSPATH . 'wp-config.php', '<?php // secret' );
foreach ( array( '../../../wp-config.php', '..%2F..%2F..%2Fwp-config.php', '../../../missing.php' ) as $probe ) {
    $url = "https://example.test/wp-content/uploads/community-tour/{$probe}";
    ct_assert( is_wp_error( Community_Tour_Media_Storage::source_path_for_row( array( 'file_url' => $url, 'metadata' => '' ) ) ), "{$probe} is not a media file" );
    $response = ( new Community_Tour_Upload_Service() )->enrich_media_items_for_response( array( array( 'url' => $url, 'type' => 'image' ) ), new WP_REST_Request(), 10 );
    ct_assert( $url === $response[0]['thumb_url'] && $url === $response[0]['large_url'], "{$probe} comes back as it was, whether or not the file exists" );
}
ct_assert( is_wp_error( ( new Community_Tour_Protected_Local_Media_Storage() )->resolve( '../../public/wp-config.php' ) ), 'keys cannot leave the private folder' );

// Drafts are whatever the browser sent, so only the person's own photos open.
$GLOBALS['ct_user'] = 7;
$draft = ( new Community_Tour_Upload_Service() )->sign_media_items_for_current_user(
    array( array( 'media_id' => $secret_id ), array( 'media_id' => $own['media_id'] ) ),
    new WP_REST_Request(),
    20
);
ct_assert( 1 === count( $draft ) && $own['media_id'] === $draft[0]['media_id'], 'a draft does not open other people\'s photos' );

// Texts and links are not checked when saved, so only the tour's own photos open.
$media = new Community_Tour_Upload_Service();
$own_route = "https://example.test/wp-json/community-tour/v1/media/{$own['media_id']}/original";
$text = '<p><a href="' . $route . '?tour_id=10&amp;ct_media_exp=1&amp;ct_media_sig=ab">Map</a> <img src="' . $own_route . '"> <a href="https://elsewhere.test/a?tour_id=3">Other</a></p>';
$signed = $media->sign_text( $text, new WP_REST_Request(), 10 );
preg_match( '#href="([^"]+/media/[^"]+)"#', $signed, $link );
ct_assert( ct_can_open( $link[1], $secret_id ), 'a link to a photo of the tour opens' );
ct_assert( str_contains( $signed, 'src="' . $own_route . '"' ), 'a photo from outside the tour stays closed' );
$stored = '<p><a href="' . $route . '">Map</a> <img src="' . $own_route . '"> <a href="https://elsewhere.test/a?tour_id=3">Other</a></p>';
ct_assert( $stored === Community_Tour_Signed_Media_URL::unsign_text( $signed ) && $stored === Community_Tour_Signed_Media_URL::unsign_text( $text ), 'what expires is not stored' );
$plain = 'https://example.test/?rest_route=/community-tour/v1/media/4/original';
ct_assert( $plain === Community_Tour_Signed_Media_URL::unsign_text( $plain . '&v=2&tour_id=10&ct_media_exp=1&ct_media_sig=ab' ), 'plain permalinks keep their route' );

// The media library shows signed addresses, and folders narrow it down.
$controller = new Community_Tour_Upload_Controller();
$GLOBALS['ct_user'] = 5;
$library = static function( string $folder ) use ( $controller ) {
    return $controller->get_media( new WP_REST_Request( array( 'tour_id' => 10, 'page' => 1, 'per_page' => 50, 'folder' => $folder ) ) )->get_data();
};
$all = $library( '' );
ct_assert( count( $all ) >= 3 && ! in_array( $own['media_id'], array_column( $all, 'media_id' ), true ), 'an editor sees the photos of the tour only' );
$wpdb->update( 'wp_ct_media', array( 'is_protected' => 1 ), array( 'id' => $secret_id ) );
$starred = $library( 'starred' );
ct_assert( array( $secret_id ) === array_column( $starred, 'media_id' ), 'the starred folder is filtered on the server' );
ct_assert( ! isset( $all[0]['metadata'] ) && false === strpos( json_encode( $all ), 'protected_local' ), 'where files are kept is nobody\'s business' );
$GLOBALS['ct_user'] = 0;
ct_assert( ct_can_open( $starred[0]['thumb_url'], $secret_id ), 'its pictures load' );
foreach ( array( 1 => true, 5 => true, 6 => true, 7 => false, 0 => false ) as $user_id => $is_allowed ) {
    $GLOBALS['ct_user'] = $user_id;
    $request = new WP_REST_Request( array( 'tour_id' => 10 ) );
    ct_assert( $is_allowed === $controller->check_media_library_permission( $request ) && $is_allowed === $controller->check_media_upload_permission( $request ), "user {$user_id}: only people of the tour may add photos to it" );
    ct_assert( ( 1 === $user_id ) === $controller->check_media_library_permission( new WP_REST_Request() ), "user {$user_id}: only administrators work without a tour" );
}

// The maintenance command must not lose what it cannot make sense of.
require_once __DIR__ . '/../includes/services/class-media-audit-service.php';
$GLOBALS['ct_user'] = 0;
$gone = 'https://example.test/wp-json/community-tour/v1/media/99999/original';
$fragile = array(
    50 => array( 'photo_url' => $gone, 'media' => '' ),
    51 => array( 'photo_url' => '', 'media' => '[{"media_id":99999,"url":"' . $gone . '"},{"media_id":' . $secret_id . '}]' ),
    52 => array( 'photo_url' => '', 'media' => '[{"broken' ),
);
foreach ( $fragile as $id => $story ) {
    $wpdb->insert( 'wp_ct_stories', array( 'id' => $id, 'tour_id' => 10, 'user_id' => 6 ) + $story );
}
$wpdb->insert( 'wp_ct_stories', array( 'id' => 53, 'tour_id' => 10, 'user_id' => 6, 'photo_url' => $secret['url'] ) );
$stats = Community_Tour_Media_Audit_Service::normalize_media_records( array( 'write' => true ) );
foreach ( $fragile as $id => $story ) {
    $now = $wpdb->get_row( "SELECT photo_url, media FROM wp_ct_stories WHERE id = {$id}", ARRAY_A );
    ct_assert( $story === $now, "story {$id} is left as it is" );
    ct_assert( in_array( $id, array_column( $stats['rows_left_alone'], 'id' ), true ), 'and reported' );
}
ct_assert( $route === $wpdb->get_var( 'SELECT photo_url FROM wp_ct_stories WHERE id = 53' ), 'the others are tidied up' );
$audit = Community_Tour_Media_Audit_Service::audit_media( array( 'write' => true ) );
ct_assert( 0 === $audit['missing_files'] && $audit['media_scanned'] > 3, 'photos in the private folder are not reported as missing' );

fwrite( STDOUT, "PASS: media access checks\n" );
