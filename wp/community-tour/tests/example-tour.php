<?php
/**
 * Adds the example tour that comes with the plugin, in a real WordPress.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();
$prefix = $wpdb->prefix;

$added = itinerary_rest( 'POST', '/tours/import', array( 'example' => true ), $status );
itinerary_same( array( 200, array() ), array( $status, $added['notes'] ?? null ), 'the example is added: ' . wp_json_encode( $added ) );
$tour_id = $added['tour_id'];
itinerary_assert( str_contains( $added['url'], "/example-tour-{$tour_id}" ), 'the answer says where it is' );
$tour = itinerary_rest( 'GET', "/tours/{$tour_id}" );
itinerary_same( array( 'participants_only', false ), array( $tour['visibility'], str_contains( $tour['name'], 'Imported' ) ), 'only administrators see it, under its own name' );

$days = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
itinerary_same( wp_date( 'Y-m-d', null, new DateTimeZone( 'Europe/Zurich' ) ), $days[1]['actual_date'], 'the second day is today, by the clock of the tour' );
$stops = array_merge( ...array_column( $days, 'stops' ) );
itinerary_same( 13, count( $stops ), 'every stop is there' );
$example = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/includes/example-tour/tour.json' ), true );
foreach ( array_merge( ...array_column( $example['days'], 'stops' ) ) as $index => $expected ) {
    $stop = $stops[ $index ];
    itinerary_same( array( $expected['title'], $expected['type'], $expected['location'], $expected['coords'] ), array( $stop['title'], $stop['type'], $stop['location'], $stop['coords'] ), 'in its order and place' );
    itinerary_same( isset( $expected['picture'] ), str_contains( $stop['image'], '/media/' ), "{$expected['title']} has its picture" );
    foreach ( $expected['more'] ?? array() as $number => $name ) {
        itinerary_same( $example['captions'][ $name ], $stop['media'][ $number ]['caption'], 'and more of them, with captions' );
        itinerary_assert( str_contains( $stop['media'][ $number ]['attribution'], "lccn.loc.gov/{$example['numbers'][ $name ]}" ), 'and where they come from' );
    }
}
itinerary_same( '12', itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_media WHERE tour_id = %d", $tour_id ), 'each picture is stored once' );
itinerary_same( '2', itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_route_legs WHERE tour_id = %d AND mode = 'custom_draw'", $tour_id ), 'the boats keep to the water' );
foreach ( array_column( $days, 'image_url' ) as $url ) {
    itinerary_assert( str_contains( $url, '/media/' ), 'every day has a picture' );
}

itinerary_rest( 'DELETE', "/tours/{$tour_id}", null, $status );
itinerary_same( array( 200, '0', '0' ), array( $status, itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_media" ), itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_stories" ) ), 'it can be deleted, pictures and stories included' );

// Pictures that cannot be stored leave no half of a tour behind.
add_filter( 'community_tour_private_media_root', static fn() => '/dev/null/no-folder' );
itinerary_rest( 'POST', '/tours/import', array( 'example' => true ), $status );
itinerary_same( array( 507, '0' ), array( $status, itinerary_value( "SELECT COUNT(*) FROM {$prefix}ct_tours" ) ), 'without a folder for photos nothing is added' );

fwrite( STDOUT, "Example tour checks passed.\n" );
