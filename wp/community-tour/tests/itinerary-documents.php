<?php
/**
 * Builds the PDF and text versions of a tour with large photos.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();

$folder = wp_upload_dir()['basedir'] . '/community-tour';
wp_mkdir_p( $folder );
// Noise, so that the file is as large as a photo from a phone.
$image = imagecreatetruecolor( 2400, 1800 );
for ( $x = 0; $x < 2400; $x += 2 ) {
    for ( $y = 0; $y < 1800; $y += 2 ) {
        imagefilledrectangle( $image, $x, $y, $x + 1, $y + 1, random_int( 0, 0xFFFFFF ) );
    }
}
$stops = array();
foreach ( range( 1, 6 ) as $number ) {
    imagefilledrectangle( $image, 0, 0, $number * 300, 600, 0x2060A0 * $number );
    imagejpeg( $image, "{$folder}/photo-{$number}.jpg", 95 );
    $url = wp_upload_dir()['baseurl'] . "/community-tour/photo-{$number}.jpg";
    $wpdb->insert( "{$wpdb->prefix}ct_media", array( 'tour_id' => 0, 'user_id' => 1, 'file_name' => "photo-{$number}.jpg", 'file_url' => $url, 'mime_type' => 'image/jpeg' ) );
    $stops[] = array( 'title' => "Stop {$number}", 'coords' => array( 1, 2 ), 'image' => $url );
}
itinerary_assert( filesize( "{$folder}/photo-1.jpg" ) > 2 * MB_IN_BYTES, 'the photos are large' );
$stops[0] = array(
    'title'            => 'Łódź',
    'desc'             => '<p>Tea &amp; cake&nbsp;here</p><p>Second</p>' . str_repeat( '<p>A long description that does not fit on one page.</p>', 150 ) . '<p>The end</p>',
    'content_sections' => array( array( 'title' => 'What to bring', 'content' => '<p>Socks</p>' ) ),
    'documents'        => array( array( 'title' => 'Map', 'url' => 'https://a.test/m.pdf', 'visibility' => 'logged_in' ) ),
    'transit_to_next'  => array( 'enabled' => true, 'mode' => 'bus', 'duration' => '10 min' ),
) + $stops[0];
$tour_id = itinerary_rest( 'POST', '/tours', array( 'name' => 'Wycieczka do Łodzi', 'description' => '<p>Tea &amp; cake</p>' ) )['id'];
itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'title' => 'One', 'stops' => $stops ) ) ), $status );
itinerary_same( 200, $status, 'the tour is saved' );

$tours = new Community_Tour_Tour_Service();
$build = static function( string $method, string ...$arguments ) use ( $tours, $tour_id ) {
    return ( new ReflectionMethod( 'Community_Tour_Tour_Document_Export_Service', $method ) )->invoke(
        new Community_Tour_Tour_Document_Export_Service( $tours ),
        $tours->get_tour( $tour_id ),
        $tours->get_tour_itinerary( $tour_id ),
        ...$arguments
    );
};

$text = $build( 'build_text_export' );
foreach ( array( 'WYCIECZKA DO ŁODZI', "Tea & cake here\nSecond", "What to bring\nSocks", 'Document: Map https://a.test/m.pdf', 'Mode: Bus (10 min)' ) as $expected ) {
    itinerary_assert( str_contains( $text, $expected ), "the text has '{$expected}'" );
}
wp_set_current_user( 0 );
itinerary_assert( ! str_contains( $build( 'build_text_export' ), 'm.pdf' ), 'documents for members are not shown to others' );
wp_set_current_user( 1 );

$visual = $build( 'build_pdf_export', 'visual' );
itinerary_assert( is_string( $visual ) && str_starts_with( $visual, '%PDF' ), 'large photos do not stop the PDF: ' . ( is_wp_error( $visual ) ? $visual->get_error_message() : '' ) );
itinerary_assert( substr_count( $visual, '/Subtype /Image' ) >= 7, 'every photo is in it, and that of the first stop behind the cover too' );
itinerary_assert( strlen( $visual ) < 6 * MB_IN_BYTES, 'and made smaller' );
itinerary_assert( str_contains( $visual, 'DejaVuSans' ), 'with a font that has more than Latin letters' );
$compact = $build( 'build_pdf_export', 'compact' );
itinerary_assert( substr_count( $compact, '/Type /Page' . "\n" ) > 2, 'a long stop continues on the next page' );
if ( getenv( 'COMMUNITY_TOUR_TEST_KEEP' ) ) {
    file_put_contents( getenv( 'COMMUNITY_TOUR_TEST_KEEP' ) . '/visual.pdf', $visual );
    file_put_contents( getenv( 'COMMUNITY_TOUR_TEST_KEEP' ) . '/compact.pdf', $compact );
}

fwrite( STDOUT, "Itinerary document checks passed.\n" );
