<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-itinerary-plan.php';
require_once dirname( __DIR__ ) . '/services/class-tour-routing-service.php';

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Content as Content;
use Community_Tour_MCP_Itinerary_Plan as Plan;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;
use Community_Tour_MCP_Tools_Read as Read;

/**
 * The tools for days and stops, the lines between them, and finding places.
 */
class Community_Tour_MCP_Tools_Itinerary {
    private const TRANSPORT = array( 'walk', 'taxi', 'bus', 'train', 'subway', 'tram', 'ferry', 'flight', 'car', 'other' );
    private const LINES = array( 'straight', 'google_drive', 'google_walk', 'google_bicycle', 'google_transit', 'stadia_auto', 'stadia_pedestrian', 'stadia_bicycle', 'osm_rail' );
    /** Nothing but a person chooses these: drawn lines, and kinds that no transport gets by itself. */
    private const CHOSEN_LINES = array( 'custom_draw', 'file_import', 'google_transit', 'google_bicycle', 'stadia_bicycle' );
    /** Lines that somebody may have chosen for a kind of transport. With others that are not here, any line can be meant. */
    private const SUITABLE_LINES = array(
        'walk'   => array( 'google_walk', 'stadia_pedestrian' ),
        'taxi'   => array( 'google_drive', 'stadia_auto' ),
        'car'    => array( 'google_drive', 'stadia_auto' ),
        'bus'    => array( 'google_drive', 'stadia_auto' ),
        'train'  => array( 'osm_rail' ),
        'subway' => array( 'osm_rail' ),
        'tram'   => array( 'osm_rail' ),
        'ferry'  => array(),
        'flight' => array(),
    );
    private const SECONDS_FOR_LINES = 25;
    private const LINES_AT_ONCE = 200;

    public static function tools() {
        $time = array( 'type' => 'string', 'pattern' => '^(([01]\\d|2[0-3]):[0-5]\\d)?$' );
        $stop = Schema::input( array(
            'stop_id'           => Schema::id( 'An existing stop. Leave out for a new one. A stop named under another day moves there.' ),
            'position'          => Schema::whole_number( 1, 200, 'Its place on the day in the end, from 1. Without it, an existing stop keeps its place, and others go to the end.' ),
            'title'             => Schema::text( '', 500 ),
            'type'              => Schema::text( 'landmark, accommodation, meal, transit, activity or another type of this tour.', 50 ),
            'start_time'        => $time + array( 'description' => 'As HH:MM in the time zone of the tour, or empty.' ),
            'end_time'          => $time,
            'time_note'         => Schema::text( 'Words about the time, such as "after breakfast".', 255 ),
            'location'          => Schema::text( 'The name or address of the place.', 500 ),
            'location_detail'   => Schema::text( 'For example the entrance or the floor.', 1000 ),
            'lat'               => Schema::number( -90, 90, 'From place_search, together with lng. Do not guess.' ),
            'lng'               => Schema::number( -180, 180 ),
            'description'       => Schema::text( Content::TEXT_HINT ),
            'sections'          => Content::section_list(),
            'documents'         => Content::document_list(),
            'photos'            => Content::photo_list( 'The gallery, in order. Replaces it: photos that are not named leave the stop, but stay in the library.' ),
            'add_photos'        => Content::photo_list( 'Adds these to the gallery.' ),
            'cover_photos'      => Content::picture_list( 'The large pictures at the top of the stop. Replaces them.' ),
            'map_url'           => Schema::text( '', 2048 ),
            'wikipedia_url'     => Schema::text( '', 2048 ),
            'website_url'       => Schema::text( '', 2048 ),
            'check_in'          => Schema::text( '', 100 ),
            'check_out'         => Schema::text( '', 100 ),
            'phone'             => Schema::text( '', 200 ),
            'email'             => Schema::text( '', 200 ),
            'extra_fields'      => array( 'type' => 'object', 'additionalProperties' => Schema::text( '', 5000 ), 'description' => 'Values for the extra_fields of the tour, by id.' ),
            'transport_to_next' => Schema::input( array(
                'mode'       => Schema::choice( array( 'none', ...self::TRANSPORT ) ),
                'duration'   => Schema::text( '', 100 ),
                'provider'   => Schema::text( '', 200 ),
                'identifier' => Schema::text( 'For example the number of the train.', 200 ),
                'notes'      => Schema::text( '', 5000 ),
            ) ) + array( 'description' => 'How people get to the next stop. The mode "none" removes it.' ),
        ) );

        return array(
            'itinerary_edit' => array(
                'title'       => 'Change days and stops',
                'description' => 'Adds, changes, moves and deletes days and stops, all in one step: either everything is saved or nothing. Send only what changes. Nothing is deleted unless it is named in delete_days or delete_stops. The answer has the new revision, warnings to pass on, and the texts that were there before.',
                'input'       => Schema::input( array(
                    'tour_id'          => Schema::tour_id(),
                    'revision'         => Schema::revision(),
                    'days'             => Schema::list_of( Schema::input( array(
                        'day'             => Schema::whole_number( 1, 100, 'The number of an existing day, as tour_get shows it now. Leave out for a new day.' ),
                        'position'        => Schema::whole_number( 1, 100, 'Its number in the end, after days were deleted. A new day goes to the end without it.' ),
                        'title'           => Schema::text( '', 500 ),
                        'date'            => Schema::date( '', true ),
                        'date_label'      => Schema::text( 'Words shown instead of the date, such as "Easter Monday".', 255 ),
                        'description'     => Schema::text( Content::TEXT_HINT ),
                        'cover_photos'    => Content::picture_list( 'Replaces the pictures of the day.' ),
                        'stops'           => Schema::list_of( $stop, 'Only the stops to add, change or move.', 200 ),
                    ) ), '', 100 ),
                    'delete_days'      => Schema::ids( 'Days by their number now, with the stops that are still on them.' ),
                    'delete_stops'     => Schema::ids( 'Stops by stop_id. Stories about them stay with the tour.', 1000 ),
                    'notify_mentioned' => Schema::notify_mentioned(),
                    'confirm'          => Schema::flag( 'Only needed with delete_days, delete_stops or notify_mentioned, or to open a document. Leave out at first: the answer then says what would happen, and nothing is changed. Set to true once the person has agreed.' ),
                ), array( 'tour_id', 'revision' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'itinerary_edit' ),
            ),
            'route_update' => array(
                'title'       => 'Set the lines on the map',
                'description' => 'Sets the lines between stops on the map. Without lines, it calculates those that suit the transport to the next stop, where they are missing or were calculated for another kind of transport. Everywhere else the map has straight lines by itself. Lines that somebody drew or chose, such as for public transport or bicycles, are kept unless they are named. If the answer has next_from_stop_id, call again with the same arguments and from_stop_id.',
                'input'       => Schema::input( array(
                    'tour_id'      => Schema::tour_id(),
                    'revision'     => Schema::revision(),
                    'from_stop_id' => Schema::id( 'Goes on from this stop.' ),
                    'lines'        => Schema::list_of( Schema::input( array(
                        'from_stop_id' => Schema::id( 'The next stop of the tour is the other end.' ),
                        'kind'         => Schema::choice( self::LINES, 'Google and Stadia need a key on this website.' ),
                    ), array( 'from_stop_id', 'kind' ) ), 'Sets these lines, and no others.', 100 ),
                ), array( 'tour_id', 'revision' ) ),
                'annotations' => array( 'openWorldHint' => true ) + Schema::WRITES,
                'for'         => 'organisers',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'route_update' ),
            ),
            'place_search' => array(
                'title'       => 'Find places',
                'description' => 'Finds the position of up to 10 places by name or address, with up to 5 candidates each. Add the town and country. Compare the candidates before you use one: the first may be another place with the same name. Try another spelling once, not more: a stop can be saved without a place, and the person sets the pin on the website.',
                'input'       => Schema::input( array(
                    'tour_id' => Schema::tour_id(),
                    'queries' => Schema::list_of( Schema::text( '', 200 ), '', 10, 1 ),
                ), array( 'tour_id', 'queries' ) ),
                'annotations' => Schema::LOOKS_UP,
                'for'         => 'organisers',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'place_search' ),
            ),
        );
    }

    public static function itinerary_edit( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $tour = Read::tour_to_edit( $tour_id, $arguments['revision'] );
        $plan = new Plan( Read::days( $tour_id ), $tour['documents'] );
        $plan->change( $arguments['days'] ?? array(), $arguments['delete_days'] ?? array(), $arguments['delete_stops'] ?? array() );
        list( $deletes, $deleted ) = $plan->describe_deleted();
        $question = Access::ask_about_texts( $arguments, $plan->opens_documents(), $deletes, array_filter( array( 'deleted' => $deleted ) ) );
        if ( $question ) {
            return $question;
        }

        $saved = Access::save_quietly( $arguments, static fn() => REST_Client::change( 'PUT', "/tours/{$tour_id}/itinerary", array(
            'days'          => $plan->days(),
            'revision'      => $arguments['revision'],
            'confirm_empty' => (bool) $deleted,
        ) ) );

        return array( 'tour_id' => $tour_id, 'revision' => $saved['revision'] )
            + $plan->describe_saved( $saved['days'], Read::days( $tour_id ) );
    }

    public static function route_update( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $tour = Read::tour_to_edit( $tour_id, $arguments['revision'] );
        $stops = array_merge( array(), ...array_column( Read::days( $tour_id ), 'stops' ) );
        $lines = (array) json_decode( $tour['route_legs'], true );
        $wanted = array_column( $arguments['lines'] ?? array(), 'kind', 'from_stop_id' );
        $unknown = array_diff( array_keys( $wanted ), array_column( array_slice( $stops, 0, -1 ), 'id' ) );
        if ( $unknown ) {
            Access::refuse( 'unknown_stop', 'These stops are not in this tour, or have no stop after them: ' . implode( ', ', $unknown ) . '.' );
        }

        $deadline = microtime( true ) + self::SECONDS_FOR_LINES;
        $changed = array();
        $failed = array();
        $next = null;
        $has_started = empty( $arguments['from_stop_id'] );
        $distance = 0.0;
        foreach ( array_slice( $stops, 0, -1 ) as $index => $stop ) {
            $target = $stops[ $index + 1 ];
            $key = $stop['id'] . '_' . $target['id'];
            $line = $lines[ $key ] ?? array( 'mode' => 'straight', 'geometry' => '', 'distance' => 0 );
            $has_started = $has_started || $stop['id'] === (int) $arguments['from_stop_id'];
            $kind = $has_started ? ( $wanted ? ( $wanted[ $stop['id'] ] ?? null ) : self::better_kind( $line, $stop ) ) : null;
            if ( $kind && null === $next && ( microtime( true ) > $deadline || count( $changed ) >= self::LINES_AT_ONCE ) ) {
                $next = $stop['id'];
            }
            if ( $kind && null === $next ) {
                $calculated = self::calculate( $tour_id, $stop, $target, $kind );
                if ( is_wp_error( $calculated ) ) {
                    $failed[] = array( 'from_stop_id' => $stop['id'], 'message' => $calculated->get_error_message() );
                } else {
                    $line = $calculated;
                    $changed[ $key ] = $line;
                }
            }
            $distance += (float) $line['distance'] ?: self::distance( $stop, $target );
        }
        if ( ! $has_started ) {
            Access::refuse( 'unknown_stop', 'from_stop_id is not a stop of this tour.' );
        }

        $saved = array( 'revision' => $tour['revision'] );
        if ( $changed ) {
            $saved = Access::must( REST_Client::change( 'PUT', "/tours/{$tour_id}", array(
                'route_legs'     => $changed,
                'route_distance' => $distance,
                'revision'       => $arguments['revision'],
            ) ) );
        }

        return array_filter( array(
            'tour_id'           => $tour_id,
            'revision'          => $saved['revision'],
            'lines_set'         => count( $changed ),
            'kilometres'        => round( $distance, 1 ),
            'failed'            => $failed,
            'next_from_stop_id' => $next,
        ), static fn( $value ) => null !== $value && array() !== $value );
    }

    /** The kind that suits the transport, where the line does not. */
    private static function better_kind( $line, $stop ) {
        $transport = empty( $stop['transit_to_next']['enabled'] ) ? '' : ( $stop['transit_to_next']['mode'] ?? '' );
        $has_shape = ! empty( $line['geometry'] );
        $is_chosen = in_array( $line['mode'], self::CHOSEN_LINES, true );
        if ( '' === $transport || ( $has_shape && ( $is_chosen || in_array( $line['mode'], self::SUITABLE_LINES[ $transport ] ?? self::LINES, true ) ) ) ) {
            return null;
        }
        if ( $is_chosen ) {
            // Its shape went when a stop moved. Only a person can draw one again.
            return in_array( $line['mode'], self::LINES, true ) ? $line['mode'] : null;
        }
        $kind = Community_Tour_Tour_Routing_Service::get_best_route_mode( $transport );

        return 'straight' === $kind && ! $has_shape ? null : $kind;
    }

    private static function calculate( $tour_id, $stop, $target, $kind ) {
        if ( 'straight' === $kind ) {
            return array( 'mode' => $kind, 'geometry' => '', 'distance' => self::distance( $stop, $target ) );
        }
        if ( ! Plan::has_place( $stop ) || ! Plan::has_place( $target ) ) {
            return new WP_Error( 'missing_place', 'One of the two stops has no place on the map.' );
        }
        $line = REST_Client::change( 'POST', '/generate-leg', array( 'tour_id' => $tour_id, 'origin' => $stop['coords'], 'destination' => $target['coords'], 'mode' => $kind ) );

        return is_wp_error( $line ) ? $line : array( 'mode' => $kind, 'geometry' => $line['geometry'], 'distance' => $line['distance'] );
    }

    private static function distance( $stop, $target ) {
        return Plan::has_place( $stop ) && Plan::has_place( $target ) ? Community_Tour_Tour_Routing_Service::calculate_haversine_distance( ...$stop['coords'], ...$target['coords'] ) : 0.0;
    }

    public static function place_search( $arguments ) {
        $places = array();
        $error = '';
        foreach ( array_unique( $arguments['queries'] ) as $query ) {
            if ( $error ) {
                // One name after the other would only fail as well.
                $places[] = array( 'query' => $query, 'error' => 'Not searched.' );
                continue;
            }
            $found = REST_Client::get( '/locations/search', array( 'query' => $query, 'tour_id' => (int) $arguments['tour_id'] ) );
            $error = is_wp_error( $found ) ? $found->get_error_message() : '';
            $places[] = array( 'query' => $query ) + ( $error
                ? array( 'error' => $error )
                : array( 'candidates' => array_map(
                    static fn( $place ) => array( 'name' => Projection::text( $place['name'] ), 'lat' => $place['lat'], 'lng' => $place['lng'] ),
                    array_slice( $found->get_data(), 0, 5 )
                ) ) );
        }

        return array( 'places' => $places );
    }
}
