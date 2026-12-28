<?php

declare(strict_types=1);

require __DIR__ . '/support/media-harness.php';

global $wpdb;
$wpdb->insert( 'wp_ct_tours', array( 'id' => 10 ) );
$GLOBALS['ct_user'] = 5;

$profile_path = static function( int $media_id, string $profile ): string {
    $path = Community_Tour_Media_Derivative_Service::current_derivative_path( ct_media_row( $media_id ), $profile );
    ct_assert( ! is_wp_error( $path ), "photo {$media_id} has a current {$profile} copy" );
    return $path;
};
$work_queue = static function(): array {
    return Community_Tour_Media_Derivative_Service::process_queue( 100, 600 );
};
$has_personal_data = static function( string $bytes ): bool {
    return false !== strpos( $bytes, 'SecretPhone' ) || false !== stripos( $bytes, 'GPSLatitude' );
};

// Every EXIF orientation comes out upright. The four corners of the sensor's
// picture have different colours; the standard says where each belongs.
$corners = array( 'red' => array( 230, 20, 20 ), 'green' => array( 20, 200, 20 ), 'blue' => array( 20, 20, 230 ), 'white' => array( 240, 240, 240 ) );
$quadrants = static function( string $app1 ) use ( $corners ): string {
    $image = imagecreatetruecolor( 600, 400 );
    foreach ( array( 'red' => array( 0, 0 ), 'green' => array( 300, 0 ), 'blue' => array( 0, 200 ), 'white' => array( 300, 200 ) ) as $name => $at ) {
        imagefilledrectangle( $image, $at[0], $at[1], $at[0] + 299, $at[1] + 199, imagecolorallocate( $image, ...$corners[ $name ] ) );
    }
    ob_start();
    imagejpeg( $image, null, 95 );
    $jpeg = ob_get_clean();
    return substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1 . substr( $jpeg, 2 );
};
$colour_at = static function( string $path, bool $right, bool $bottom ) use ( $corners ): string {
    $image = imagecreatefromstring( file_get_contents( $path ) );
    $x = (int) ( imagesx( $image ) * ( $right ? 0.75 : 0.25 ) );
    $y = (int) ( imagesy( $image ) * ( $bottom ? 0.75 : 0.25 ) );
    $colour = imagecolorsforindex( $image, imagecolorat( $image, $x, $y ) );
    $distances = array_map(
        static fn( $wanted ) => abs( $wanted[0] - $colour['red'] ) + abs( $wanted[1] - $colour['green'] ) + abs( $wanted[2] - $colour['blue'] ),
        $corners
    );
    return array_search( min( $distances ), $distances, true );
};
// Side on which the first row and the first column are seen (EXIF 2.32, 4.6.4).
$sides = array(
    1 => array( 'top', 'left' ),
    2 => array( 'top', 'right' ),
    3 => array( 'bottom', 'right' ),
    4 => array( 'bottom', 'left' ),
    5 => array( 'left', 'top' ),
    6 => array( 'right', 'top' ),
    7 => array( 'right', 'bottom' ),
    8 => array( 'left', 'bottom' ),
);
$assert_upright = static function( string $path, int $orientation, string $message ) use ( $sides, $colour_at ): void {
    list( $row, $column ) = $sides[ $orientation ];
    $opposite = array( 'top' => 'bottom', 'bottom' => 'top', 'left' => 'right', 'right' => 'left' );
    foreach ( array( 'red' => array( $row, $column ), 'green' => array( $row, $opposite[ $column ] ), 'blue' => array( $opposite[ $row ], $column ) ) as $colour => $where ) {
        ct_assert( $colour === $colour_at( $path, in_array( 'right', $where, true ), in_array( 'bottom', $where, true ) ), "{$message}: {$colour} is where it belongs" );
    }
};
$phone_photos = array();
foreach ( array_keys( $sides ) as $orientation ) {
    $bytes = $quadrants( ct_phone_exif( $orientation ) );
    $photo = ct_add_photo( 5, 10, 'IMG_0001.jpg', $bytes );
    $phone_photos[ $orientation ] = $photo['media_id'];
    ct_assert( 52.0 === (float) $photo['lat'] && 21.0 === (float) $photo['lng'], 'the place still reaches the plugin' );
}
$stats = $work_queue();
ct_assert( 8 === $stats['success'] && 0 === $stats['remaining'], 'all copies are made' );
foreach ( $phone_photos as $orientation => $media_id ) {
    foreach ( array( 'thumb', 'card', 'large', 'hero' ) as $profile ) {
        $path = $profile_path( $media_id, $profile );
        $assert_upright( $path, $orientation, "orientation {$orientation}, {$profile}" );
        ct_assert( ! $has_personal_data( file_get_contents( $path ) ), 'copies carry no personal data' );
        $size = getimagesize( $path );
        ct_assert( ( $orientation >= 5 ) === ( $size[1] > $size[0] ), "orientation {$orientation}, {$profile}: portrait or landscape" );
        ct_assert( Community_Tour_Media_Storage::metadata_array( ct_media_row( $media_id )['metadata'] )['derivatives']['profiles'][ $profile ]['width'] === $size[0], 'the recorded size is the size after turning' );
    }
    // What a download of the original contains: the same picture, upright by
    // its tag, without device or place. The stored file is not touched.
    $stored = file_get_contents( Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $media_id ) ) );
    ct_assert( $has_personal_data( $stored ), 'the stored original stays as it was sent' );
    $clean = Community_Tour_Media_Cleaning_Service::clean_image( $stored, 'image/jpeg', Community_Tour_Media_Cleaning_Service::orientation( $stored, 'image/jpeg' ) );
    ct_assert( ! is_wp_error( $clean ) && ! $has_personal_data( $clean ), 'the cleaned original has no device name' );
    ct_assert( $orientation === Community_Tour_Media_Cleaning_Service::orientation( $clean, 'image/jpeg' ), 'the orientation survives the cleaning' );
    if ( function_exists( 'exif_read_data' ) ) {
        $exif = (array) exif_read_data( ct_temporary_file( $clean ) );
        ct_assert( $orientation === ( $exif['Orientation'] ?? 1 ) && ! array_intersect( array( 'Make', 'GPSLatitude', 'GPSLongitude', 'DateTimeOriginal' ), array_keys( $exif ) ), 'nothing else is left in the EXIF data' );
    }
    ob_start();
    imagepng( imagecreatefromstring( $clean ) );
    $clean_pixels = ob_get_clean();
    ob_start();
    imagepng( imagecreatefromstring( $stored ) );
    ct_assert( ob_get_clean() === $clean_pixels, 'the picture itself is the same to the last pixel' );
}

// Two people upload different photos with the same name.
$one = ct_add_photo( 5, 10, 'IMG_0001.jpg', ct_photo( 900, 600 ) );
$two = ct_add_photo( 6, 10, 'IMG_0001.png', ct_photo( 900, 600 ) );
$work_queue();
$files = array();
foreach ( array( $one['media_id'], $two['media_id'] ) as $media_id ) {
    $files[] = Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $media_id ) );
    foreach ( array( 'thumb', 'card', 'large', 'hero' ) as $profile ) {
        $files[] = $profile_path( $media_id, $profile );
    }
}
ct_assert( 10 === count( array_unique( $files ) ), 'no two uploads share a file' );
ct_assert( 1 === preg_match( '#/tour_10/[a-f0-9]{32}/original\.jpg$#', $files[0] ), 'names cannot be guessed' );
ct_assert( 'IMG_0001.jpg' === ct_media_row( $one['media_id'] )['file_name'], 'the name people know is kept for display' );
Community_Tour_Media_Storage::delete_row_files( ct_media_row( $one['media_id'] ) );
ct_assert( ! is_file( $files[0] ) && ! is_file( $files[1] ), 'deleting a photo removes its files' );
foreach ( array_slice( $files, 5 ) as $file ) {
    ct_assert( is_file( $file ), 'and nobody else\'s' );
}

// Photos from before this version keep their files, even where two of them
// shared the name of a smaller copy.
$driver = new Community_Tour_Protected_Local_Media_Storage();
$old_ids = array();
$shared = array();
$unrelated = $driver->get_root() . '/tour_10/hero.jpg';
foreach ( array( 'jpg', 'png' ) as $extension ) {
    $photo = ct_add_photo( 5, 10, 'temple.jpg', ct_photo( 900, 600 ) );
    $media_id = $photo['media_id'];
    $key = "tour_10/temple.{$extension}";
    copy( Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $media_id ) ), $driver->get_root() . '/' . $key );
    $metadata = ct_media_metadata( $media_id );
    $metadata['storage']['key'] = $key;
    $metadata['derivatives'] = array( 'status' => 'ready', 'processed_at' => '2026-08-01T00:00:00+00:00', 'profiles' => array() );
    foreach ( array( 'thumb', 'card', 'large', 'hero' ) as $profile ) {
        $shared[ $profile ] = $driver->get_root() . "/tour_10/temple-{$profile}.webp";
        // The second photo has overwritten the copy of the first.
        file_put_contents( $shared[ $profile ], str_repeat( $extension, 'jpg' === $extension ? 40 : 50 ) );
        $metadata['derivatives']['profiles'][ $profile ] = array( 'path' => $shared[ $profile ], 'url' => '', 'storage_key' => "tour_10/temple-{$profile}.webp", 'bytes' => 'jpg' === $extension ? 120 : 150 );
    }
    $wpdb->update( 'wp_ct_media', array( 'metadata' => json_encode( $metadata ) ), array( 'id' => $media_id ) );
    $old_ids[] = $media_id;
}
file_put_contents( $unrelated, 'another photo' );
delete_option( 'community_tour_media_derivative_queue' );
$sources = array_map( static fn( $id ) => Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $id ) ), $old_ids );
$checksums = array_map( 'md5_file', $sources );
Community_Tour_Media_Derivative_Queue::handle_scheduled_queue();
Community_Tour_Media_Derivative_Queue::handle_scheduled_queue();
ct_assert( $checksums === array_map( 'md5_file', $sources ), 'originals on the server stay where and as they are' );
foreach ( $old_ids as $media_id ) {
    $path = $profile_path( $media_id, 'large' );
    ct_assert( ! in_array( $path, $shared, true ) && 'image/webp' === getimagesize( $path )['mime'], 'the update makes new copies in the background' );
}
ct_assert( is_file( $shared['thumb'] ), 'the old copies are left alone' );
ct_assert( is_file( $unrelated ), 'and so is a photo next to them that is called hero' );
Community_Tour_Media_Storage::delete_row_files( ct_media_row( $old_ids[1] ) );
ct_assert( is_file( $sources[0] ) && ! is_file( $sources[1] ), 'deleting one photo leaves the original of the other' );
ct_assert( is_file( $shared['thumb'] ), 'and a copy that is recorded for both' );
ct_assert( ! empty( get_option( 'community_tour_media_derivative_refresh' )['done'] ), 'the background work comes to an end' );

// Turning a photo changes what people see, and nothing on the original.
$media_id = $phone_photos[6];
$source = Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $media_id ) );
$checksum = md5_file( $source );
$old_large = $profile_path( $media_id, 'large' );
$service = new Community_Tour_Upload_Service();
$before = Community_Tour_Media_Storage::delivery_url( ct_media_row( $media_id ), new WP_REST_Request(), 10 );
$turned = $service->rotate_image_by_url( '', 90, $media_id, 10 );
ct_assert( ! is_wp_error( $turned ), 'a photo can be turned' );
$assert_upright( $profile_path( $media_id, 'large' ), 3, 'orientation 6 and another quarter' );
ct_assert( $checksum === md5_file( $source ) && ! is_file( $old_large ), 'the original is untouched and the replaced copy is gone' );
ct_assert( $before !== $turned['url'] && ! empty( $turned['rotatedAt'] ), 'the address changes, so that browsers show the new picture' );
$GLOBALS['ct_user'] = 0;
foreach ( array( 'url', 'thumb_url', 'large_url' ) as $field ) {
    ct_assert( ct_can_open( $turned[ $field ], $media_id ), "{$field} in the answer to a turn opens in an img element" );
}
$GLOBALS['ct_user'] = 5;
for ( $quarter = 0; $quarter < 3; $quarter++ ) {
    $service->rotate_image_by_url( '', 90, $media_id, 10 );
}
$assert_upright( $profile_path( $media_id, 'large' ), 6, 'four quarters' );
$GLOBALS['ct_user'] = 6;
ct_assert_error( $service->rotate_image_by_url( '', 90, $media_id, 10 ), 'forbidden_media_mutation', 403, 'other people cannot turn it' );
$GLOBALS['ct_user'] = 5;

// One picture that stops PHP must not hold up the others.
$queue_option = 'community_tour_media_derivative_queue';
$poison = ct_add_photo( 5, 10 )['media_id'];
$healthy = ct_add_photo( 5, 10 )['media_id'];
$at_work = array();
add_filter( 'community_tour_media_config_value', static function( $value ) use ( &$at_work, $queue_option, $healthy ) {
    $at_work = $at_work ?: get_option( $queue_option )[ $healthy ];
    return $value;
} );
// claim_job() is all that is left of an attempt during which PHP died.
$claim = new ReflectionMethod( 'Community_Tour_Media_Derivative_Queue', 'claim_job' );
$claim->setAccessible( true );
$claim->invoke( null, $poison, get_option( $queue_option )[ $poison ] );
$work_queue();
$profile_path( $healthy, 'thumb' );
ct_assert( 1 === $at_work['attempts'] && $at_work['not_before'] > time(), 'an attempt is on record before the work on it starts' );
for ( $attempt = 2; $attempt <= 4; $attempt++ ) {
    $claim->invoke( null, $poison, get_option( $queue_option )[ $poison ] );
}
ct_assert( ! isset( get_option( $queue_option )[ $poison ] ), 'after three attempts the picture is given up' );
ct_assert( 'failed' === ct_media_metadata( $poison )['derivatives']['status'], 'and marked as failed' );

// A run that finds the worker busy tries again later.
$GLOBALS['ct_scheduled'] = array();
ct_add_photo( 5, 10 );
$GLOBALS['ct_scheduled'] = array();
$GLOBALS['ct_locked'][ Community_Tour_Media_Queue_Store::worker_lock_name( $queue_option ) ] = true;
ct_assert( true === $work_queue()['locked'], 'only one worker runs at a time' );
ct_assert( isset( $GLOBALS['ct_scheduled']['community_tour_process_media_derivatives'] ), 'and the next run is planned' );

fwrite( STDOUT, "PASS: media image checks\n" );
