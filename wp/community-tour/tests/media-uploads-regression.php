<?php

declare(strict_types=1);

require __DIR__ . '/support/media-harness.php';

global $wpdb;
$wpdb->insert( 'wp_ct_tours', array( 'id' => 10, 'name' => 'Walk' ) );
$wpdb->insert( 'wp_ct_tours', array( 'id' => 11, 'name' => 'Ride' ) );
$GLOBALS['ct_user'] = 7;

$controller = new Community_Tour_Upload_Controller();

/**
 * Send one part of a file through the real controller.
 */
$send = static function( string $bytes, int $index, int $total, string $upload_id, int $tour_id = 10, string $name = 'IMG_0001.jpg' ) use ( $controller ) {
    $size = (int) ceil( strlen( $bytes ) / $total );
    $path = ct_temporary_file( substr( $bytes, $index * $size, $size ) );
    $request = new WP_REST_Request(
        array(
            'file_name'    => $name,
            'chunk_index'  => (string) $index,
            'total_chunks' => (string) $total,
            'upload_id'    => $upload_id,
            'tour_id'      => (string) $tour_id,
            'file_size'    => (string) strlen( $bytes ),
        )
    );
    $request->set_file_params( array( 'file' => array( 'tmp_name' => $path, 'size' => filesize( $path ), 'error' => UPLOAD_ERR_OK ) ) );
    $response = $controller->handle_chunked_upload( $request );
    unlink( $path );
    return is_wp_error( $response ) ? $response : $response->get_data();
};
$media_count = static fn() => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_ct_media' );

// A file in parts, with an answer that got lost on the way.
$photo = ct_photo( 400, 300 );
$first = $send( $photo, 0, 3, 'aaa' );
ct_assert( false === $first['complete'] && 1 === $first['next_index'] && ! isset( $first['url'] ), 'the first part is acknowledged' );
$again = $send( $photo, 0, 3, 'aaa' );
ct_assert( 1 === $again['next_index'], 'a part that is sent twice is not added twice' );
$early = $send( $photo, 2, 3, 'aaa' );
ct_assert_error( $early, 'unexpected_upload_chunk', 409, 'a part that is too early is refused' );
ct_assert( 1 === $early->get_error_data()['next_index'], 'the answer says which part is missing' );
$send( $photo, 1, 3, 'aaa' );
$done = $send( $photo, 2, 3, 'aaa' );
ct_assert( true === $done['complete'] && $done['media_id'] > 0, 'the last part completes the upload' );
$stored = Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $done['media_id'] ) );
ct_assert( $photo === file_get_contents( $stored ), 'the stored original is the file that was sent' );
$repeat = $send( $photo, 2, 3, 'aaa' );
ct_assert( $done['media_id'] === $repeat['media_id'] && 1 === $media_count(), 'sending the last part again makes no second copy' );

// ui-23: every address in the answer opens in an img element, which is
// anonymous, and none opens another photo.
$GLOBALS['ct_user'] = 0;
foreach ( array( 'url', 'thumb_url', 'card_url', 'large_url', 'hero_url' ) as $field ) {
    ct_assert( ct_can_open( $done[ $field ], $done['media_id'] ), "{$field} in the upload answer opens without signing in" );
}
ct_assert( ! ct_can_open( strtok( $done['url'], '?' ), $done['media_id'] ), 'the same address without its signature stays closed' );
$other = ct_add_photo( 7, 10 );
ct_assert( ! ct_can_open( $done['url'], $other['media_id'] ), 'a signature is worth nothing for another photo' );

$signed = WP_REST_Request::from_url( $done['url'] );
$signed->set_param( 'tour_id', 11 );
ct_assert( ! Community_Tour_Media_Reference_Service::can_request_access_media( ct_media_row( $done['media_id'] ), $signed ), 'nor in another tour' );
$signed = WP_REST_Request::from_url( $done['url'] );
$lifetime = Community_Tour_Signed_Media_URL::remaining_lifetime( $signed );
ct_assert( $lifetime > 6 * HOUR_IN_SECONDS - 60 && $lifetime <= 12 * HOUR_IN_SECONDS, 'a signature lasts long enough for a day of looking at photos' );
$signed->set_param( 'ct_media_exp', time() + 11 * HOUR_IN_SECONDS + 1 );
ct_assert( ! Community_Tour_Media_Reference_Service::can_request_access_media( ct_media_row( $done['media_id'] ), $signed ), 'its end cannot be changed' );
$GLOBALS['ct_user'] = 7;

// The browser makes the upload_id from the file, so the same photo comes with
// the same one. In another tour it is another media item.
$in_other_tour = $send( $photo, 0, 1, 'aaa', 11 );
ct_assert( $in_other_tour['complete'] && $done['media_id'] !== $in_other_tour['media_id'], 'the same photo in two tours is two media items' );
ct_assert( '11' === ct_media_row( $in_other_tour['media_id'] )['tour_id'] && '10' === ct_media_row( $done['media_id'] )['tour_id'], 'each belongs to its tour' );

$both = ct_photo( 400, 300 );
$send( $both, 0, 2, 'both', 10 );
$send( $both, 0, 2, 'both', 11 );
$ten = $send( $both, 1, 2, 'both', 10 );
$eleven = $send( $both, 1, 2, 'both', 11 );
ct_assert( ! is_wp_error( $ten ) && ! is_wp_error( $eleven ) && $ten['media_id'] !== $eleven['media_id'], 'also when both are on their way at the same time' );

// Older rows hold metadata with an extra layer of slashes.
$slashed = addslashes( (string) json_encode( array( 'lat' => 52.1, 'derivatives' => array( 'profiles' => array( 'thumb' => array( 'path' => '/private/Kraków-thumb.webp' ) ) ) ) ) );
ct_assert( '/private/Kraków-thumb.webp' === ( Community_Tour_Media_Storage::metadata_array( $slashed )['derivatives']['profiles']['thumb']['path'] ?? '' ), 'names with accents are read from older rows' );
ct_assert( 52.1 === ( ( new Community_Tour_Upload_Metadata_Service() )->normalize_media_metadata( $slashed )['lat'] ?? null ), 'and so is the place' );

// Two people whose browsers send the same upload_id do not meet.
$GLOBALS['ct_user'] = 6;
$someone_else = $send( $photo, 0, 3, 'aaa' );
ct_assert( is_array( $someone_else ) && false === $someone_else['complete'], 'an upload belongs to the person who started it' );
$GLOBALS['ct_user'] = 7;

// Uploaded, deleted, and added again on the same day.
$before = ct_media_row( $done['media_id'] );
Community_Tour_Media_Storage::delete_row_files( $before );
$wpdb->delete( 'wp_ct_media', array( 'id' => $done['media_id'] ) );
$new = $send( $photo, 0, 3, 'aaa' );
ct_assert( is_array( $new ) && false === $new['complete'], 'after deleting a photo, adding it again starts a new upload' );
$send( $photo, 1, 3, 'aaa' );
$new = $send( $photo, 2, 3, 'aaa' );
ct_assert( $new['complete'] && $new['media_id'] !== $done['media_id'] && null !== ct_media_row( $new['media_id'] ), 'the photo is there again' );
Community_Tour_Media_Storage::delete_row_files( ct_media_row( $new['media_id'] ) );
$new = $send( $photo, 0, 3, 'aaa' );
ct_assert( is_array( $new ) && false === $new['complete'], 'a photo whose file is gone is uploaded again as well' );

// Interrupted uploads can go on, and do not lock anyone out.
$GLOBALS['ct_user'] = 8;
$interrupted = array();
for ( $index = 0; $index < 6; $index++ ) {
    $interrupted[ $index ] = ct_photo( 400, 300 );
    $answer = $send( $interrupted[ $index ], 0, 2, 'interrupted' . $index );
    ct_assert( ! is_wp_error( $answer ), 'several files can be on their way' );
}
$seventh = $send( ct_photo(), 0, 2, 'seventh' );
ct_assert_error( $seventh, 'too_many_active_uploads', 429, 'too many files at the same moment have to wait' );
ct_assert( $seventh->get_error_data()['retry_after'] <= 60, 'but not for long' );
$wpdb->query( 'UPDATE wp_ct_upload_reservations SET expires_at = expires_at - 180' );
ct_assert( ! is_wp_error( $send( ct_photo( 80, 60 ), 0, 1, 'seventh' ) ), 'interrupted uploads take up no places once they are silent' );
$resumed = $send( $interrupted[0], 1, 2, 'interrupted0' );
ct_assert( ! is_wp_error( $resumed ) && $resumed['complete'], 'an interrupted upload goes on where it stopped' );

// Only new files count, not another try.
$GLOBALS['ct_user'] = 9;
$GLOBALS['ct_counted'] = array();
$photo = ct_photo( 400, 300 );
for ( $try = 0; $try < 5; $try++ ) {
    $send( $photo, 0, 2, 'retried' );
}
ct_assert( 1 === $GLOBALS['ct_counted']['media_upload_start:9'], 'trying the same file again is not counted as a new file' );
$changed = $send( $photo . 'x', 0, 2, 'retried' );
ct_assert_error( $changed, 'upload_reservation_mismatch', 409, 'another file needs another upload_id' );

// The rest of an upload that nobody continued.
$parts = glob( ct_private_root() . '/uploads-in-progress/*.part' );
ct_assert( ! empty( $parts ), 'parts are kept in the private folder' );
foreach ( glob( ct_private_root() . '/uploads-in-progress/*' ) as $file ) {
    touch( $file, time() - 2 * DAY_IN_SECONDS );
}
$send( ct_photo( 80, 60 ), 0, 1, 'afterwards' );
ct_assert( array() === glob( ct_private_root() . '/uploads-in-progress/*.part' ), 'abandoned parts are removed after a day' );
$restart = $send( $photo, 1, 2, 'retried' );
ct_assert_error( $restart, 'upload_restart_required', 409, 'an upload whose parts are gone starts again' );
ct_assert( 0 === $restart->get_error_data()['next_index'], 'from the first part' );

// A photo that could not be registered is an error, leaves no file behind and
// needs only its last part again.
$files = static fn() => count( glob( ct_private_root() . '/tour_10/*/original.*' ) );
$files_before = $files();
$rows_before = $media_count();
$photo = ct_photo( 400, 300 );
$send( $photo, 0, 2, 'unlucky' );
$wpdb->fail_insert_into = 'ct_media';
$previous_log = ini_set( 'error_log', $GLOBALS['ct_root'] . '/errors.log' );
ct_assert_error( $send( $photo, 1, 2, 'unlucky' ), 'media_not_saved', 500, 'a failed insert is an error' );
ini_set( 'error_log', (string) $previous_log );
ct_assert( $files_before === $files() && $rows_before === $media_count(), 'it leaves neither a file nor a row behind' );
$wpdb->fail_insert_into = '';
$saved = $send( $photo, 1, 2, 'unlucky' );
ct_assert( ! is_wp_error( $saved ) && $saved['complete'], 'sending the last part again is enough' );

// What a refused file is told.
$limit = 1000;
add_filter( 'community_tour_max_image_pixels', static function( $pixels ) use ( &$limit ) {
    return $limit;
} );
$too_large = $send( ct_photo( 100, 90 ), 0, 1, 'large' );
ct_assert_error( $too_large, 'image_dimensions_too_large', 413, 'a photo with too many pixels is refused' );
ct_assert( false !== strpos( $too_large->get_error_message(), 'save a smaller copy' ), 'the message says what to do' );
$limit = 40000000;
$text = $send( 'not a photo at all, whatever its name says', 0, 1, 'text' );
ct_assert_error( $text, 'invalid_file_type', 415, 'the content decides what a file is' );

// 429 answers carry the header as well.
$limited = new WP_REST_Response( array( 'code' => 'rate_limited', 'message' => '', 'data' => array( 'status' => 429, 'retry_after' => 15 ) ), 429 );
$limited = $controller->add_retry_after_header( $limited, null, new WP_REST_Request() );
ct_assert( '15' === $limited->headers['Retry-After'], 'the Retry-After header is set' );
// WordPress shows this filter the answers of other plugins too, and those can be objects.
$other = new WP_REST_Response( (object) array( 'error' => (object) array( 'code' => -32600 ) ), 404 );
ct_assert( array() === $controller->add_retry_after_header( $other, null, new WP_REST_Request() )->headers, 'an error that is an object is left alone' );

fwrite( STDOUT, "PASS: media upload checks\n" );
