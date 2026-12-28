<?php
/**
 * Drawn, imported and rail lines are encoded for viewing without leaving their road.
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/services/class-tour-route-line-service.php';

function check_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, "FAIL: {$message}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

/** Reads a line the way the browser does. */
function decode_line( string $encoded ): array {
    $line = array();
    $position = array( 0, 0 );
    $at = 0;
    while ( $at < strlen( $encoded ) ) {
        foreach ( array( 0, 1 ) as $axis ) {
            $bits = $shift = 0;
            do {
                $byte = ord( $encoded[ $at++ ] ) - 63;
                $bits |= ( $byte & 0x1f ) << $shift;
                $shift += 5;
            } while ( $byte >= 0x20 );
            $position[ $axis ] += $bits & 1 ? ~( $bits >> 1 ) : $bits >> 1;
        }
        $line[] = array( $position[1] / 100000, $position[0] / 100000 );
    }

    return $line;
}

function encode_geometry( $geometry ): array {
    return Community_Tour_Tour_Route_Line_Service::encode_legs( array( '1_2' => array( 'mode' => 'osm_rail', 'distance' => '15.94', 'geometry' => $geometry ) ) )['1_2'];
}

// The example in Google's description of the format, in every form the Creator and the rail service store.
$example = array( array( -120.2, 38.5 ), array( -120.95, 40.7 ), array( -126.453, 43.252, 12.5 ) );
$encoded = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';
$line = array( 'type' => 'LineString', 'coordinates' => $example );
$feature = array( 'type' => 'Feature', 'properties' => array( 'track-length' => '15944' ), 'geometry' => $line );
$point = array( 'type' => 'Feature', 'geometry' => array( 'type' => 'Point', 'coordinates' => array( 1, 2 ) ) );
$multi = array( 'type' => 'MultiLineString', 'coordinates' => array( $example, $example ) );
$expected = static fn( $count ) => array( 'mode' => 'osm_rail', 'distance' => '15.94', 'lines' => array_fill( 0, $count, $encoded ) );
check_same( $expected( 1 ), encode_geometry( $line ), 'a line' );
check_same( $expected( 1 ), encode_geometry( $feature ), 'a feature' );
check_same( $expected( 2 ), encode_geometry( $multi ), 'a line in pieces' );
check_same( $expected( 3 ), encode_geometry( array( 'type' => 'FeatureCollection', 'features' => array( $feature, $point, array( 'type' => 'Feature', 'geometry' => $multi ) ) ) ), 'a collection, of which only the lines are drawn' );

// What the map cannot draw as a line, or already receives encoded, is passed on as it is stored.
foreach ( array(
    'an encoded line'           => $encoded,
    'no line'                   => '',
    'nothing'                   => null,
    'an empty collection'       => array( 'type' => 'FeatureCollection', 'features' => array() ),
    'a point'                   => $point,
    'a line without positions'  => array( 'type' => 'LineString' ),
    'a line of one position'    => array( 'type' => 'LineString', 'coordinates' => array( array( 1, 2 ) ) ),
    'a line with a broken part' => array( 'type' => 'LineString', 'coordinates' => array( array( 1, 2 ), array( 'x', 3 ) ) ),
) as $name => $geometry ) {
    check_same( array( 'mode' => 'osm_rail', 'distance' => '15.94', 'geometry' => $geometry ), encode_geometry( $geometry ), $name );
}

// A winding line of 20,000 positions, across the equator and the date line, stays within a metre.
mt_srand( 1 );
$winding = array( array( 179.9, -0.1 ) );
for ( $i = 1; $i < 20000; $i++ ) {
    $winding[] = array( $winding[ $i - 1 ][0] + mt_rand( -900, 1000 ) / 1000000, $winding[ $i - 1 ][1] + mt_rand( -900, 1000 ) / 1000000 );
}
$decoded = decode_line( encode_geometry( array( 'type' => 'LineString', 'coordinates' => $winding ) )['lines'][0] );
check_same( count( $winding ), count( $decoded ), 'no position is lost' );
$furthest = max( array_map( static fn( $a, $b ) => 111320 * hypot( $a[0] - $b[0], $a[1] - $b[1] ), $winding, $decoded ) );
check_same( true, $furthest < 0.8, "the line moves by less than a metre ({$furthest} m)" );

echo "Route lines keep their shape.\n";
