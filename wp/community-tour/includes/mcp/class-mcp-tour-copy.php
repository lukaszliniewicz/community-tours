<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns the export of a tour into a new tour for another group, as the web app does in
 * frontend/src/utils/copyTour.js: the same days and stops from the first day on, without the
 * stories. Days that never had a date get one only if no day had any.
 */
class Community_Tour_MCP_Tour_Copy {
    private const DATE = '/^[1-9]\d{3}-\d{2}-\d{2}$/';
    private const MONTHS = array( 'jan(?:uary)?', 'feb(?:ruary)?', 'mar(?:ch)?', 'apr(?:il)?', 'may', 'june?', 'july?', 'aug(?:ust)?', 'sept?(?:ember)?', 'oct(?:ober)?', 'nov(?:ember)?', 'dec(?:ember)?' );

    public static function prepare( $exported, $name, $first_day = '' ) {
        $exported['tour']['name'] = $name;
        $exported = array( 'media' => array(), 'stories' => array(), 'story_likes' => array() ) + $exported;
        if ( '' === $first_day ) {
            return $exported;
        }

        $exported['tour']['year'] = substr( $first_day, 0, 4 );
        $dates = array_map( array( self::class, 'date_of' ), $exported['days'] );
        $known = array_filter( $dates );
        $shift = $known ? (int) date_diff( date_create( min( $known ) ), date_create( $first_day ) )->format( '%r%a' ) : 0;
        foreach ( $exported['days'] as $index => $day ) {
            if ( $known && '' === $dates[ $index ] ) {
                continue;
            }
            $exported['days'][ $index ]['actual_date'] = $known ? self::shift( $dates[ $index ], $shift ) : self::shift( $first_day, $index );
            // The old date in words would hide the new one.
            $exported['days'][ $index ]['date_string'] = '' !== self::written_date( $day['date_string'] ?? '' ) ? '' : $day['date_string'];
        }
        foreach ( $known ? $exported['stops'] : array() as $index => $stop ) {
            $custom = is_string( $stop['custom_data'] ?? null ) ? json_decode( $stop['custom_data'], true ) : ( $stop['custom_data'] ?? null );
            foreach ( array( 'accommodation_check_in', 'accommodation_check_out' ) as $field ) {
                if ( ! empty( $custom[ $field ] ) ) {
                    $custom[ $field ] = self::shift( $custom[ $field ], $shift );
                    $exported['stops'][ $index ]['custom_data'] = $custom;
                }
            }
        }

        return $exported;
    }

    private static function date_of( $day ) {
        return preg_match( self::DATE, (string) ( $day['actual_date'] ?? '' ) ) ? $day['actual_date'] : self::written_date( $day['date_string'] ?? '' );
    }

    /**
     * A date somebody typed as words, such as "Tuesday, September 9, 2025": one year, one month and one
     * day. Anything else is only a name.
     *
     * @return string As YYYY-MM-DD, or ''.
     */
    public static function written_date( $text ) {
        // As the web app does, which takes a non-breaking space for a space.
        $text = trim( str_replace( "\u{00A0}", ' ', (string) $text ) );
        if ( preg_match( self::DATE, $text ) ) {
            return $text;
        }
        if ( preg_match( '/^(\d{1,2})\.\s?(\d{1,2})\.\s?([1-9]\d{3})$/', $text, $numbers ) ) {
            list( , $day, $month, $year ) = $numbers;
        } else {
            $counts = array(
                preg_match_all( '/\b[1-9]\d{3}\b/', $text, $years ),
                preg_match_all( '/\b(?:' . implode( '|', self::MONTHS ) . ')\b/i', $text, $months ),
                preg_match_all( '/\b\d{1,2}(?=(?:st|nd|rd|th)?\b)/i', $text, $days ),
            );
            if ( array( 1, 1, 1 ) !== $counts ) {
                return '';
            }
            list( $year, $day ) = array( $years[0][0], $days[0][0] );
            $month = 1 + array_search( substr( strtolower( $months[0][0] ), 0, 3 ), array_map( static fn( $name ) => substr( $name, 0, 3 ), self::MONTHS ), true );
        }

        return checkdate( (int) $month, (int) $day, (int) $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : '';
    }

    private static function shift( $date, $days ) {
        return preg_match( self::DATE, (string) $date ) ? gmdate( 'Y-m-d', strtotime( "{$date} UTC" ) + $days * DAY_IN_SECONDS ) : $date;
    }
}
