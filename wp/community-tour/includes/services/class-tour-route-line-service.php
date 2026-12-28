<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Writes the lines of a tour for viewing. Google's and Stadia's are stored as encoded polylines;
 * drawn, imported and rail lines are stored as GeoJSON, which takes ten times as much. Those are
 * encoded here, with positions rounded to less than a metre. What is stored stays as it is.
 */
class Community_Tour_Tour_Route_Line_Service {
    // Five decimal places of a degree, as in Google's own lines.
    private const PRECISION = 100000;

    /**
     * @param array $legs As Community_Tour_Tour_Service::get_route_legs() returns them.
     * @return array The same, with 'lines' in place of 'geometry' where that is GeoJSON.
     */
    public static function encode_legs( $legs ) {
        foreach ( $legs as $key => $leg ) {
            $lines = is_array( $leg['geometry'] ) ? self::read_lines( $leg['geometry'] ) : array();
            // Anything that is not a line stays as it is, so the map treats it as before.
            if ( $lines && ! in_array( false, array_map( array( self::class, 'is_line' ), $lines ), true ) ) {
                unset( $legs[ $key ]['geometry'] );
                $legs[ $key ]['lines'] = array_map( array( self::class, 'encode' ), $lines );
            }
        }

        return $legs;
    }

    private static function read_lines( $geojson ) {
        switch ( $geojson['type'] ?? '' ) {
            case 'FeatureCollection':
                return array_merge( array(), ...array_map( array( self::class, 'read_lines' ), array_values( array_filter( (array) ( $geojson['features'] ?? array() ), 'is_array' ) ) ) );
            case 'Feature':
                return is_array( $geojson['geometry'] ?? null ) ? self::read_lines( $geojson['geometry'] ) : array();
            case 'MultiLineString':
                return array_values( (array) ( $geojson['coordinates'] ?? array() ) );
            case 'LineString':
                return array( $geojson['coordinates'] ?? null );
            default:
                return array();
        }
    }

    private static function is_line( $line ) {
        if ( ! is_array( $line ) || count( $line ) < 2 ) {
            return false;
        }
        foreach ( $line as $position ) {
            if ( ! is_numeric( $position[0] ?? null ) || ! is_numeric( $position[1] ?? null ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * https://developers.google.com/maps/documentation/utilities/polylinealgorithm
     */
    private static function encode( $line ) {
        $encoded = '';
        $previous = array( 0, 0 );
        foreach ( $line as $position ) {
            $current = array( (int) round( $position[1] * self::PRECISION ), (int) round( $position[0] * self::PRECISION ) );
            foreach ( $current as $axis => $value ) {
                $difference = $value - $previous[ $axis ];
                $bits = $difference < 0 ? ~( $difference << 1 ) : $difference << 1;
                while ( $bits >= 0x20 ) {
                    $encoded .= chr( ( 0x20 | ( $bits & 0x1f ) ) + 63 );
                    $bits >>= 5;
                }
                $encoded .= chr( $bits + 63 );
            }
            $previous = $current;
        }

        return $encoded;
    }
}
