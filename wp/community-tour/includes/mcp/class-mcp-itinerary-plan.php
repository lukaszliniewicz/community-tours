<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Content as Content;
use Community_Tour_MCP_Projection as Projection;

/**
 * Applies the changes an assistant names to the days there are. The API takes a whole itinerary, in
 * which days and stops that come with nothing but their id stay as they are.
 */
final class Community_Tour_MCP_Itinerary_Plan {
    private const DAY_TEXTS = array( 'title' => 'title', 'date' => 'actual_date', 'date_label' => 'date_string' );
    private const STOP_TEXTS = array(
        'title'         => 'title',
        'type'          => 'type',
        'start_time'    => 'start_time',
        'end_time'      => 'end_time',
        'time_note'     => 'time_string',
        'location'      => 'location',
        'map_url'       => 'gmaps',
        'wikipedia_url' => 'wiki',
        'website_url'   => 'website',
    );
    private const DETAILS = array(
        'location_detail' => 'location_detail',
        'check_in'        => 'accommodation_check_in',
        'check_out'       => 'accommodation_check_out',
        'phone'           => 'accommodation_phone',
        'email'           => 'accommodation_email',
    );
    /** Neighbours further apart than this, in kilometres, are worth a second look. */
    private const FAR = 300;

    /** @var array[] The days to save, each with 'stops'. Both have a 'key' of ours: the old day number or stop_id, or 'new 1'. */
    private $days = array();
    private $old_days = array();
    private $old_stops = array();
    private $old_day_of_stop = array();
    private $keys = 0;
    /** @var bool[] What the assistant named, by key. */
    private $touched = array();
    private $changes_lines = false;
    private $deleted_days = array();
    private $deleted_stops = array();
    private $before = array();
    private $opens_documents = false;
    /** @var array[] All links to documents in the tour, to notice when a closed one moves. */
    private $documents;
    /** @var int[][] Where stops go in the end: day key => stop key => position. */
    private $positions = array();

    public function __construct( $days, $tour_documents = array() ) {
        foreach ( $days as $day ) {
            $number = (int) $day['day_number'];
            if ( isset( $this->old_days[ $number ] ) ) {
                Access::refuse( 'unclear_days', "Two days of this tour have the number {$number}. Ask an organiser to open the tour in the editor and to publish it once.", 409 );
            }
            $this->old_days[ $number ] = $day;
            $this->old_stops += array_column( $day['stops'], null, 'id' );
            $this->old_day_of_stop += array_fill_keys( array_column( $day['stops'], 'id' ), $number );
            $this->days[] = array( 'key' => $number, 'id' => $day['id'], 'stops' => array_map( static fn( $stop ) => array( 'key' => $stop['id'], 'id' => $stop['id'] ), $day['stops'] ) );
        }
        $this->documents = array_merge( (array) $tour_documents, Content::documents_of_stops( $days ) );
    }

    public function change( $days, $delete_days, $delete_stops ) {
        $delete_days = array_unique( $delete_days );
        $delete_stops = array_unique( $delete_stops );
        $named_days = array_filter( array_column( $days, 'day' ) );
        $this->refuse_unknown( array_diff( array_merge( $delete_days, $named_days ), array_keys( $this->old_days ) ), 'days' );
        if ( count( $named_days ) !== count( array_unique( $named_days ) ) ) {
            Access::refuse( 'day_named_twice', 'Name each day once, with all its changes.' );
        }
        $named_stops = array_filter( array_column( array_merge( array(), ...array_column( $days, 'stops' ) ), 'stop_id' ) );
        $this->refuse_unknown( array_diff( array_merge( $delete_stops, $named_stops ), array_keys( $this->old_stops ) ), 'stops' );
        if ( ! $days && ! $delete_days && ! $delete_stops ) {
            Access::refuse( 'nothing_to_change', 'Name something to change in days, delete_days or delete_stops.' );
        }
        if ( array_intersect( $named_stops, $delete_stops ) || count( $named_stops ) !== count( array_unique( $named_stops ) ) ) {
            Access::refuse( 'stop_named_twice', 'Name each stop once: either under one day or in delete_stops.' );
        }

        foreach ( $delete_stops as $stop_id ) {
            $this->take_stop( $stop_id );
            $this->deleted_stops[] = $stop_id;
        }
        $positions = array();
        foreach ( $days as $change ) {
            $key = $this->change_day( $change );
            if ( isset( $change['position'] ) ) {
                $positions[ $key ] = $change['position'];
            }
        }
        foreach ( $delete_days as $number ) {
            $index = $this->find_day( $number );
            $this->deleted_days[ $number ] = count( $this->days[ $index ]['stops'] );
            array_splice( $this->days, $index, 1 );
            unset( $positions[ $number ] );
        }
        $this->days = self::put_in_place( $this->days, $positions );
        // Only now, because a later day may have taken a stop from an earlier one.
        foreach ( $this->days as &$day ) {
            $day['stops'] = self::put_in_place( $day['stops'], $this->positions[ $day['key'] ] ?? array() );
        }
        unset( $day );
        $this->changes_lines = $this->changes_lines || $positions || $delete_days || $delete_stops;
    }

    /** Moves days or stops to where they were wanted, counting all that there are in the end. */
    private static function put_in_place( $items, $positions ) {
        asort( $positions );
        $by_key = array_column( $items, null, 'key' );
        $items = array_values( array_diff_key( $by_key, $positions ) );
        $last = 0;
        foreach ( $positions as $key => $position ) {
            // Two that want the same place follow each other.
            $last = max( $last + 1, $position );
            array_splice( $items, $last - 1, 0, array( $by_key[ $key ] ) );
        }

        return $items;
    }

    private function refuse_unknown( $numbers, $kind ) {
        if ( $numbers ) {
            Access::refuse( "unknown_{$kind}", "This tour has no {$kind} with these numbers: " . implode( ', ', array_unique( $numbers ) ) . '. Nothing was changed.', 404 );
        }
    }

    private function find_day( $key ) {
        return array_search( $key, array_column( $this->days, 'key' ), true );
    }

    /** @return int|string The key of the day. */
    private function change_day( $change ) {
        $old = isset( $change['day'] ) ? $this->old_days[ $change['day'] ] : null;
        $key = $old ? (int) $change['day'] : 'new ' . ( ++$this->keys );
        if ( ! $old ) {
            $this->days[] = array( 'key' => $key, 'stops' => array() );
        }
        $this->touched[ "day {$key}" ] = true;
        $index = $this->find_day( $key );
        $day = $this->days[ $index ];
        foreach ( array_intersect_key( self::DAY_TEXTS, $change ) as $name => $field ) {
            $day[ $field ] = $change[ $name ];
        }
        Access::check_date( $change['date'] ?? '' );
        if ( $old && isset( $change['date'] ) && ! isset( $change['date_label'] ) && '' !== Community_Tour_MCP_Tour_Copy::written_date( $old['date_string'] ) ) {
            // The old date in words would hide the new one.
            $day['date_string'] = $change['date_label'] = '';
        }
        if ( isset( $change['description'] ) ) {
            $day['description'] = Content::html( $change['description'] );
        }
        if ( isset( $change['cover_photos'] ) ) {
            $day['image_url'] = Content::addresses( $change['cover_photos'], $old['image_url'] ?? '' );
        }
        if ( $old ) {
            $this->remember( array( 'day' => (int) $change['day'] ), Projection::day( $old, true, true ), $change );
        }
        $this->days[ $index ] = $day;
        foreach ( $change['stops'] ?? array() as $stop ) {
            $stop_key = $this->change_stop( $index, $stop );
            if ( isset( $stop['position'] ) ) {
                $this->positions[ $key ][ $stop_key ] = $stop['position'];
            }
        }

        return $key;
    }

    /** @return int|string The key of the stop. */
    private function change_stop( $day_index, $change ) {
        $old = isset( $change['stop_id'] ) ? $this->old_stops[ $change['stop_id'] ] : null;
        if ( ! $old && '' === trim( $change['title'] ?? '' ) ) {
            Access::refuse( 'missing_title', 'A new stop needs a title.' );
        }
        if ( isset( $change['lat'] ) !== isset( $change['lng'] ) ) {
            Access::refuse( 'incomplete_place', 'Send lat and lng together.' );
        }

        $key = $old ? $old['id'] : 'new ' . ( ++$this->keys );
        $stop = array( 'key' => $key ) + ( $old ? array( 'id' => $old['id'] ) : array( 'coords' => array( 0, 0 ) ) );
        $this->touched[ "stop {$key}" ] = true;
        foreach ( array_intersect_key( self::STOP_TEXTS, $change ) as $name => $field ) {
            $stop[ $field ] = $change[ $name ];
        }
        if ( isset( $change['lat'] ) ) {
            $stop['coords'] = array( $change['lat'], $change['lng'] );
        }
        if ( isset( $change['description'] ) ) {
            $stop['desc'] = Content::html( $change['description'] );
        }
        if ( isset( $change['sections'] ) ) {
            $stop['content_sections'] = Content::sections( $change['sections'] );
        }
        if ( isset( $change['documents'] ) ) {
            $old_documents = $old['documents'] ?? array();
            $stop['documents'] = Content::documents( $change['documents'], $old_documents, $this->documents );
            $this->opens_documents = $this->opens_documents || Content::opens_documents( $stop['documents'], $old_documents, $this->documents );
        }
        if ( isset( $change['cover_photos'] ) ) {
            $stop['image'] = Content::addresses( $change['cover_photos'], $old['image'] ?? '' );
        }
        $photos = $old['media'] ?? array();
        if ( isset( $change['photos'] ) ) {
            $photos = $stop['media'] = Content::photos( $change['photos'], $photos );
        }
        if ( isset( $change['add_photos'] ) ) {
            $stop['media'] = array_merge( $photos, Content::photos( $change['add_photos'] ) );
        }
        $extra = $change['extra_fields'] ?? array();
        $details = array_combine( array_map( 'sanitize_key', array_keys( $extra ) ), $extra );
        foreach ( array_intersect_key( self::DETAILS, $change ) as $name => $field ) {
            $details[ $field ] = $change[ $name ];
        }
        if ( $details ) {
            $stop['custom_data'] = (object) ( $details + (array) ( $old['custom_data'] ?? array() ) );
        }
        if ( isset( $change['transport_to_next'] ) ) {
            $stop['transit_to_next'] = 'none' === ( $change['transport_to_next']['mode'] ?? '' )
                ? array()
                // What was there before it was switched off stays forgotten.
                : array( 'enabled' => true ) + $change['transport_to_next'] + ( empty( $old['transit_to_next']['enabled'] ) ? array() : $old['transit_to_next'] );
        }
        if ( $old && ! isset( $change['time_note'] ) && ( isset( $change['start_time'] ) || isset( $change['end_time'] ) ) && self::repeats_time( $old ) ) {
            // The words of many older stops repeat the two times, and would stay behind.
            $stop['time_string'] = $change['time_note'] = '';
        }
        if ( $old ) {
            $this->remember( array( 'stop_id' => $old['id'] ), Projection::stop( $old, true ), $change );
        }

        $place = $old ? $this->take_stop( $old['id'] ) : null;
        $stops = &$this->days[ $day_index ]['stops'];
        $stays = $place && $place[0] === $day_index;
        array_splice( $stops, $stays ? $place[1] : count( $stops ), 0, array( $stop ) );
        $this->changes_lines = $this->changes_lines || ! $stays || array_intersect_key( $change, array_flip( array( 'lat', 'position', 'transport_to_next' ) ) );

        return $key;
    }

    /** @return int[] Where the stop was: the index of its day, and its own. */
    private function take_stop( $stop_id ) {
        foreach ( $this->days as $day_index => $day ) {
            foreach ( $day['stops'] as $index => $stop ) {
                if ( ( $stop['id'] ?? null ) === (int) $stop_id ) {
                    array_splice( $this->days[ $day_index ]['stops'], $index, 1 );
                    return array( $day_index, $index );
                }
            }
        }
        return array( -1, 0 );
    }

    /** Whether the words about the time say no more than the two times, as in "9:00 AM - 10:30 AM". */
    private static function repeats_time( $stop ) {
        $words = (string) $stop['time_string'];
        $time = '/\d{1,2}[:.]\d{2}(?:\s*[ap]\.?m\.?)?/i';
        preg_match_all( $time, $words, $found );
        $minutes = static fn( $times ) => array_map( static fn( $text ) => Community_Tour_Calendar_Service::parse_time( preg_replace( '/^(\d+)\./', '$1:', $text ) ), $times );

        return ! preg_match( '/[\p{L}\d]/u', preg_replace( $time, '', $words ) )
            && $minutes( array_values( array_filter( array( $stop['start_time'], $stop['end_time'] ) ) ) ) === $minutes( $found[0] );
    }

    /** What was there before, and what was empty, so that a change can be put back. */
    private function remember( $number, $old, $change ) {
        unset( $change['stops'], $change['position'], $change['day'], $change['stop_id'], $change['add_photos'], $change['lng'] );
        $change += isset( $change['lat'] ) ? array( 'lng' => true ) : array();
        $empty = array_keys( array_diff_key( $change, $old ) );
        if ( $change ) {
            $this->before[] = $number + array_intersect_key( $old, $change ) + ( $empty ? array( 'was_empty' => $empty ) : array() );
        }
    }

    /** As the API takes them. */
    public function days() {
        $without_key = static fn( $item ) => array_diff_key( $item, array( 'key' => true ) );

        return array_map( static fn( $day ) => array( 'stops' => array_map( $without_key, $day['stops'] ) ) + $without_key( $day ), $this->days );
    }

    /** What would be deleted, in words of our own, and with the titles. */
    public function describe_deleted() {
        $words = array();
        $list = array();
        foreach ( $this->deleted_days as $number => $stops ) {
            $words[] = "day {$number}" . ( $stops ? ' with its ' . ( 1 === $stops ? 'stop' : "{$stops} stops" ) : '' );
            $list[] = array( 'day' => $number, 'title' => Projection::text( $this->old_days[ $number ]['title'] ) );
        }
        if ( $this->deleted_stops ) {
            $words[] = 1 === count( $this->deleted_stops ) ? '1 stop' : count( $this->deleted_stops ) . ' stops';
        }
        foreach ( $this->deleted_stops as $stop_id ) {
            $list[] = array( 'stop_id' => $stop_id, 'title' => Projection::text( $this->old_stops[ $stop_id ]['title'] ) );
        }

        return array( $words ? 'Delete ' . wp_sprintf( '%l', $words ) . '. Stories about deleted stops stay with the tour.' : '', $list );
    }

    public function opens_documents() {
        return $this->opens_documents;
    }

    /**
     * @param array $saved Numbers of days and stops, in the order in which they were sent.
     * @param array $days  The itinerary as it is now.
     */
    public function describe_saved( $saved, $days ) {
        $new_stops = array();
        $moved_stops = array();
        $days_now = array();
        $is_renumbered = false;
        foreach ( $this->days as $index => $day ) {
            $is_new = ! isset( $day['id'] );
            $is_renumbered = $is_renumbered || ( ! $is_new && $day['key'] !== $index + 1 );
            $days_now[] = array( 'day' => $index + 1, 'title' => Projection::text( $days[ $index ]['title'] ?? '' ) ) + ( $is_new ? array( 'is_new' => true ) : array( 'was' => $day['key'] ) );
            foreach ( $day['stops'] as $position => $stop ) {
                $told = array( 'stop_id' => $saved[ $index ]['stops'][ $position ], 'title' => Projection::text( $days[ $index ]['stops'][ $position ]['title'] ?? '' ) );
                if ( ! isset( $stop['id'] ) ) {
                    $new_stops[] = $told + array( 'day' => $index + 1 );
                } elseif ( $this->old_day_of_stop[ $stop['id'] ] !== $day['key'] ) {
                    $moved_stops[] = $told + array( 'from_day' => $this->old_day_of_stop[ $stop['id'] ], 'to_day' => $index + 1 );
                }
            }
        }
        $before = strlen( wp_json_encode( $this->before ) ) > 100000 ? array() : $this->before;

        return array_filter( array(
            'new_days'    => array_values( array_map( static fn( $day ) => array_diff_key( $day, array( 'is_new' => true ) ), array_filter( $days_now, static fn( $day ) => isset( $day['is_new'] ) ) ) ),
            'new_stops'   => $new_stops,
            'moved_stops' => $moved_stops,
            // With other numbers than before, the assistant has to know which day is which.
            'days_now'    => $is_renumbered ? $days_now : array(),
            'warnings'    => $this->warnings( $days ),
            'before'      => $before,
            'note'        => $before === $this->before ? '' : 'The earlier texts are too long to repeat here.',
            'next'        => $this->changes_lines ? 'The lines on the map may no longer fit. Call route_update when the days and stops are as they should be.' : '',
        ) );
    }

    /** What may be a mistake, about days and stops that were changed. */
    private function warnings( $days ) {
        $warnings = array();
        $previous = null;
        foreach ( $days as $index => $day ) {
            $last_time = '';
            $label = Projection::text( $day['date_string'] ?? '' );
            if ( isset( $this->touched[ "day {$this->days[ $index ]['key']}" ], $this->days[ $index ]['actual_date'] ) && '' !== $label && ! isset( $this->days[ $index ]['date_string'] ) ) {
                $warnings[] = sprintf( 'Day %1$d shows the words "%2$s" instead of its new date. Change date_label if they no longer fit.', $index + 1, $label );
            }
            foreach ( $day['stops'] as $position => $stop ) {
                $name = sprintf( '"%s" on day %d', Projection::text( $stop['title'] ), $index + 1 );
                $is_changed = isset( $this->touched[ 'stop ' . $this->days[ $index ]['stops'][ $position ]['key'] ] );
                $starts = Community_Tour_Calendar_Service::parse_time( $stop['start_time'] );
                $ends = Community_Tour_Calendar_Service::parse_time( $stop['end_time'] );
                if ( $is_changed && ! self::has_place( $stop ) ) {
                    $warnings[] = "{$name} has no place on the map yet.";
                }
                if ( $is_changed && null !== $starts && '' !== $last_time && $starts < Community_Tour_Calendar_Service::parse_time( $last_time ) ) {
                    $warnings[] = "{$name} starts at {$stop['start_time']}, before the stop that comes first ({$last_time}).";
                }
                if ( $is_changed && null !== $starts && null !== $ends && $ends < $starts ) {
                    $warnings[] = "{$name} ends before it starts. That is right only if it goes past midnight.";
                }
                $last_time = null === $starts ? $last_time : $stop['start_time'];
                if ( $previous && self::has_place( $stop ) ) {
                    $distance = Community_Tour_Tour_Routing_Service::calculate_haversine_distance( ...$previous['coords'], ...$stop['coords'] );
                    if ( $distance > self::FAR && ( $is_changed || $previous['is_changed'] ) ) {
                        $warnings[] = sprintf( '%1$s is %2$d km from "%3$s", the stop before it. Check that both are in the right place.', $name, $distance, Projection::text( $previous['title'] ) );
                    }
                }
                $previous = self::has_place( $stop ) ? $stop + array( 'is_changed' => $is_changed ) : $previous;
            }
        }

        return array_slice( $warnings, 0, 50 );
    }

    public static function has_place( $stop ) {
        return 0.0 !== (float) $stop['coords'][0] || 0.0 !== (float) $stop['coords'][1];
    }
}
