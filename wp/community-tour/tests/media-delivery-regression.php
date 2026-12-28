<?php
/**
 * Asks PHP's built-in web server for media, because delivery ends the request
 * and its headers matter. The same file is the test and the server's script.
 */

declare(strict_types=1);

$is_server = 'cli-server' === PHP_SAPI;
$state_file = $is_server ? getenv( 'CT_STATE_FILE' ) : '';

require __DIR__ . '/support/media-harness.php';

$wpdb = $GLOBALS['wpdb'];
$wpdb->insert( 'wp_ct_tours', array( 'id' => 10 ) );

if ( $is_server ) {
    // Answer one request with the rows and files the test has prepared.
    $state = json_decode( file_get_contents( $state_file ), true );
    add_filter( 'community_tour_private_media_root', static fn() => $state['root'] );
    foreach ( $state['rows'] as $row ) {
        $wpdb->insert( 'wp_ct_media', array_filter( $row, static fn( $value ) => null !== $value ) );
    }
    parse_str( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY ), $params );
    preg_match( '#/media/(\d+)/(original|derivative/(\w+))#', $_SERVER['REQUEST_URI'], $route );
    $request = new WP_REST_Request( $params + array( 'id' => $route[1], 'profile' => $route[3] ?? '' ) );
    $controller = new Community_Tour_Upload_Controller();
    $result = isset( $route[3] ) ? $controller->get_media_derivative( $request ) : $controller->get_media_original( $request );
    http_response_code( $result->get_error_data()['status'] );
    echo $result->get_error_code();
    return;
}

$GLOBALS['ct_user'] = 5;
$make_ready = static function() {
    Community_Tour_Media_Derivative_Service::process_queue( 100, 600 );
};
$ready = ct_add_photo( 5, 10, 'a.jpg', ct_photo( 900, 600, ct_phone_exif( 6 ) ) );
$make_ready();
$waiting = ct_add_photo( 5, 10, 'b.jpg', ct_photo( 900, 600, ct_phone_exif( 6 ) ) );

// A phone's video: place and device in the movie data, then the pictures.
$box = static fn( string $type, string $content ) => pack( 'N', strlen( $content ) + 8 ) . $type . $content;
$place = $box( "\xA9xyz", pack( 'nn', 18, 0x15c7 ) . '+52.0000+021.0000/' );
$pictures = random_bytes( 5000 );
$video = $box( 'ftyp', 'isom' . pack( 'N', 512 ) . 'isommp42' )
    . $box( 'moov', $box( 'mvhd', str_repeat( "\0", 100 ) ) . $box( 'udta', $place . $box( "\xA9mak", pack( 'nn', 11, 0x15c7 ) . 'SecretPhone' ) ) )
    . $box( 'mdat', $pictures );
$movie = ct_add_photo( 5, 10, 'c.mp4', $video );

// A photo from before this version whose smaller copy has been overwritten by
// another person's: its recorded size gives it away.
$swapped = ct_add_photo( 5, 10, 'd.jpg', ct_photo( 900, 600 ) );
$others = ct_temporary_file( ct_photo( 100, 100 ) . 'another person' );
$metadata = ct_media_metadata( $swapped['media_id'] );
$metadata['derivatives']['profiles']['large'] = array( 'path' => ct_private_root() . '/tour_10/d-large.jpg', 'storage_key' => 'tour_10/d-large.jpg', 'bytes' => 12345 );
copy( $others, ct_private_root() . '/tour_10/d-large.jpg' );
$wpdb->update( 'wp_ct_media', array( 'metadata' => json_encode( $metadata ) ), array( 'id' => $swapped['media_id'] ) );

$state_file = $GLOBALS['ct_root'] . '/state.json';
file_put_contents( $state_file, json_encode( array( 'root' => ct_private_root(), 'rows' => $wpdb->get_results( 'SELECT * FROM wp_ct_media' ) ) ) );

$listener = stream_socket_server( 'tcp://127.0.0.1:0' );
$address = stream_socket_get_name( $listener, false );
fclose( $listener );
$command = array( PHP_BINARY );
exec( escapeshellarg( PHP_BINARY ) . ' -m', $modules );
foreach ( array( 'sqlite3', 'gd', 'fileinfo' ) as $extension ) {
    if ( ! in_array( $extension, $modules, true ) ) {
        array_push( $command, '-d', "extension={$extension}" );
    }
}
array_push( $command, '-S', $address, __FILE__ );
$log = array( 'file', $GLOBALS['ct_root'] . '/server.log', 'a' );
$server = proc_open( $command, array( 1 => $log, 2 => $log ), $pipes, null, array_merge( getenv(), array( 'CT_STATE_FILE' => $state_file ) ), array( 'bypass_shell' => true ) );
$GLOBALS['ct_before_cleanup'][] = static function() use ( $server ) {
    proc_terminate( $server );
    proc_close( $server );
};

$get = static function( string $url, array $headers = array() ) use ( $address ): array {
    $url = str_replace( 'https://example.test', "http://{$address}", $url );
    $context = stream_context_create( array( 'http' => array( 'header' => $headers, 'ignore_errors' => true, 'timeout' => 20 ) ) );
    for ( $try = 0; $try < 50; $try++ ) {
        $body = @file_get_contents( $url, false, $context );
        if ( false !== $body ) {
            break;
        }
        usleep( 100000 );
    }
    ct_assert( false !== $body, 'the test server answers' );
    $answer = array( 'body' => $body, 'status' => (int) explode( ' ', $http_response_header[0] )[1] );
    foreach ( array_slice( $http_response_header, 1 ) as $line ) {
        list( $name, $value ) = array_pad( explode( ':', $line, 2 ), 2, '' );
        $answer[ strtolower( $name ) ] = trim( $value );
    }
    return $answer;
};

// A copy: kept by the viewer's own browser, and asked about cheaply.
$large = $get( $ready['large_url'] );
ct_assert( 200 === $large['status'] && 'image/webp' === $large['content-type'] && strlen( $large['body'] ) === (int) $large['content-length'], 'a signed copy is delivered' );
ct_assert( 1 === preg_match( '/^private, max-age=(\d+)$/', $large['cache-control'], $age ) && $age[1] >= 21600 - 5 && $age[1] <= 43200, 'the browser may keep it while the address is valid' );
$known = $get( $ready['large_url'], array( 'If-None-Match: ' . $large['etag'] ) );
ct_assert( 304 === $known['status'] && '' === $known['body'], 'a browser that has it already gets no second copy' );
ct_assert( $ready['large_url'] === Community_Tour_Signed_Media_URL::sign( strtok( $ready['large_url'], '?' ) . '?v=' . WP_REST_Request::from_url( $ready['large_url'] )->get_param( 'v' ), 'media:' . $ready['media_id'], 10 ), 'the address is the same each time within a period' );
$refused = $get( strtok( $ready['large_url'], '?' ), array( 'If-None-Match: ' . $large['etag'] ) );
ct_assert( 403 === $refused['status'], 'without a signature there is no answer, not even "you have it"' );
ct_assert( 200 === $get( $ready['large_url'] . '&utm_source=mail' )['status'], 'extra parameters do no harm' );
ct_assert( 404 === $get( str_replace( '/large?', '/huge?', $ready['large_url'] ) )['status'], 'an unknown size does not exist' );

// While the copies are being made, and for downloads: no place, no device.
foreach ( array( $waiting['thumb_url'], $waiting['url'], $ready['url'] ) as $url ) {
    $photo = $get( $url );
    ct_assert( 200 === $photo['status'] && 'image/jpeg' === $photo['content-type'], 'the photo is delivered' );
    ct_assert( false === strpos( $photo['body'], 'SecretPhone' ), 'without the name of the phone' );
    ct_assert( 6 === Community_Tour_Media_Cleaning_Service::orientation( $photo['body'], 'image/jpeg' ), 'and upright' );
}
$film = $get( $movie['url'] );
ct_assert( 'video/mp4' === $film['content-type'] && strlen( $video ) === strlen( $film['body'] ), 'a video keeps its length' );
ct_assert( false === strpos( $film['body'], '+52.0000' ) && false === strpos( $film['body'], 'SecretPhone' ), 'but not its place and device' );
ct_assert( $pictures === substr( $film['body'], -5000 ), 'its pictures are untouched' );

// Parts of a video, as phones ask for them.
$size = strlen( $video );
foreach ( array(
    'bytes=0-99'    => array( 0, 99 ),
    'bytes=100-'    => array( 100, $size - 1 ),
    'bytes=-500'    => array( $size - 500, $size - 1 ),
    'bytes=60-1000' => array( 60, 1000 ),
    'bytes=0-'      => array( 0, $size - 1 ),
) as $range => $expected ) {
    $part = $get( $movie['url'], array( 'Range: ' . $range ) );
    ct_assert( 206 === $part['status'] && "bytes {$expected[0]}-{$expected[1]}/{$size}" === $part['content-range'], "{$range} is understood" );
    ct_assert( substr( $film['body'], $expected[0], $expected[1] - $expected[0] + 1 ) === $part['body'], "{$range} gives the same bytes as the whole" );
}
ct_assert( 416 === $get( $movie['url'], array( 'Range: bytes=999999-' ) )['status'], 'a range outside the file is refused' );

$picture = $get( $swapped['large_url'] );
ct_assert( 200 === $picture['status'] && array( 900, 600 ) === array_slice( getimagesizefromstring( $picture['body'] ), 0, 2 ), 'a copy that is another person\'s photo is not shown' );

fwrite( STDOUT, "PASS: media delivery checks\n" );
