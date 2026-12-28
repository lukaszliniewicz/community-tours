<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-projection.php';
require_once __DIR__ . '/class-mcp-rest-client.php';

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;

/**
 * The tools that read tours, days and stops.
 */
class Community_Tour_MCP_Tools_Read {
    private const TOURS_PER_PAGE = 25;
    /** A result is sent as text and as a structure, so an answer is about twice this size. */
    private const MAX_RESULT_BYTES = 256 * 1024;

    public static function tools() {
        return array(
            'connection_check' => array(
                'title'       => 'Check the connection',
                'description' => 'Tells you which website this is, who is signed in and what they can do here. Use it when something does not work.',
                'input'       => Schema::input( array() ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'connection_check' ),
            ),
            'tour_list' => array(
                'title'       => 'List tours',
                'description' => 'Lists tours with their tour_id. "mine" has the tours the person travels on or organises, "directory" every tour they can see. 25 on a page: while has_more is true, ask for the next one.',
                'input'       => Schema::input( array(
                    'scope' => Schema::choice( array( 'mine', 'directory' ) ) + array( 'default' => 'mine' ),
                    'page'  => Schema::page(),
                ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'tour_list' ),
            ),
            'tour_get' => array(
                'title'       => 'Read a tour',
                'description' => 'Reads the introduction, the announcements and an outline of all days and stops: titles, times and places. For the details of a stop, use stop_get. Organisers get the revision that every change needs, and with for_editing the settings and texts as they are stored.',
                'input'       => Schema::input( array(
                    'tour_id'              => Schema::tour_id(),
                    'days'                 => Schema::ids( 'Only these days, by their number. Leave out for all.' ),
                    'include_descriptions' => Schema::flag( 'Adds the text of each day and stop. A long tour may not fit then: ask for some days.' ),
                    'for_editing'          => Schema::flag( 'For organisers: texts in HTML, and every setting that tour_update can change.' ),
                ), array( 'tour_id' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'tour_get' ),
            ),
            'stop_get' => array(
                'title'       => 'Read stops',
                'description' => 'Reads up to 20 stops in full: description, address, contact, links, documents, photos and how to get to the next stop.',
                'input'       => Schema::input( array(
                    'tour_id'     => Schema::tour_id(),
                    'stop_ids'    => Schema::ids( 'The stop_id of each stop, from tour_get.', 20 ) + array( 'minItems' => 1 ),
                    'for_editing' => Schema::flag( 'For organisers: texts in HTML, as itinerary_edit takes them.' ),
                ), array( 'tour_id', 'stop_ids' ) ),
                'annotations' => Schema::READS,
                'for'         => 'everyone',
                'scopes'      => array( 'read' ),
                'handler'     => array( self::class, 'stop_get' ),
            ),
        );
    }

    public static function connection_check() {
        $is_administrator = current_user_can( 'manage_options' );
        $role = $is_administrator ? 'administrator of this website' : ( Community_Tour_Tour_Participant_Service::user_edits_a_tour( get_current_user_id() ) ? 'organiser of at least one tour' : 'member' );

        return array(
            'site'                 => get_bloginfo( 'name' ),
            'url'                  => home_url( '/' ),
            'plugin_version'       => COMMUNITY_TOUR_VERSION,
            'signed_in_as'         => Community_Tour_Mention_Service::get_public_name( wp_get_current_user() ),
            'role'                 => $role,
            'may_create_tours'     => Community_Tour_Tour_Participant_Service::can_create_tours( get_current_user_id() ),
            'assistants_may_write' => ! Access::is_read_only(),
        );
    }

    public static function tour_list( $arguments ) {
        $scope = $arguments['scope'] ?? 'mine';
        $page = (int) ( $arguments['page'] ?? 1 );
        $response = Access::must( REST_Client::get(
            'directory' === $scope ? '/tours/directory' : '/users/me/tours',
            array( 'page' => $page, 'per_page' => self::TOURS_PER_PAGE )
        ) );

        return array(
            'scope'    => $scope,
            'page'     => $page,
            'has_more' => REST_Client::has_more( $response ),
            'tours'    => array_map( array( Projection::class, 'listed_tour' ), $response->get_data() ),
        );
    }

    public static function tour_get( $arguments ) {
        $for_editing = ! empty( $arguments['for_editing'] );
        $tour = $for_editing ? self::tour_to_edit( $arguments['tour_id'] ) : self::tour( $arguments['tour_id'] );
        $data = Projection::tour( $tour );
        if ( $for_editing ) {
            // The settings have the same texts, as they are stored.
            unset( $data['description'], $data['opening_notice'], $data['sections'], $data['documents'], $data['stop_type_names'] );
            $data['settings'] = Community_Tour_MCP_Tools_Tours::read_settings( $tour );
        }

        $wanted = array_map( 'intval', $arguments['days'] ?? array() );
        $with_descriptions = $arguments['include_descriptions'] ?? false;
        $days = array();
        foreach ( self::days( $arguments['tour_id'], $with_descriptions || $for_editing, $wanted ) as $day ) {
            if ( ! $wanted || in_array( $day['day_number'], $wanted, true ) ) {
                $days[ $day['day_number'] ] = Projection::day( $day, $with_descriptions, $for_editing );
            }
        }

        return self::add_what_fits( $data, 'days', $days, array_values( array_diff( $wanted, array_keys( $days ) ) ) );
    }

    public static function stop_get( $arguments ) {
        $tour_id = (int) $arguments['tour_id'];
        $for_editing = ! empty( $arguments['for_editing'] );
        $data = array( 'tour_id' => $tour_id ) + ( $for_editing ? array( 'revision' => self::tour_to_edit( $tour_id )['revision'] ) : array() );
        $wanted = array_map( 'intval', $arguments['stop_ids'] );
        $stops = array();
        foreach ( self::days( $tour_id ) as $day ) {
            foreach ( $day['stops'] as $stop ) {
                if ( in_array( $stop['id'], $wanted, true ) ) {
                    $stops[ $stop['id'] ] = array( 'day' => $day['day_number'] ) + Projection::stop( $stop, $for_editing );
                }
            }
        }

        return self::add_what_fits( $data, 'stops', $stops, array_values( array_diff( $wanted, array_keys( $stops ) ) ) );
    }

    /** The tour as the API gives it to this person. */
    public static function tour( $tour_id ) {
        return Access::must( REST_Client::get( '/tours/' . (int) $tour_id ) )->get_data();
    }

    /** @param int|null $revision What the assistant has read. Outdated knowledge ends here, before any question. */
    public static function tour_to_edit( $tour_id, $revision = null ) {
        $tour = self::tour( $tour_id );
        if ( ! $tour['can_edit'] ) {
            Access::refuse( 'forbidden', 'Only the organisers of this tour can do this.', 403 );
        }
        if ( null !== $revision && $revision !== (int) $tour['revision'] ) {
            Access::must( new WP_Error( 'tour_changed', '', array( 'status' => 409, 'current_revision' => (int) $tour['revision'] ) ) );
        }

        return $tour;
    }

    public static function days( $tour_id, $with_descriptions = true, $wanted = array() ) {
        return Access::must( REST_Client::get(
            '/tours/' . (int) $tour_id . '/itinerary',
            array( 'verbosity' => $with_descriptions ? 'full' : 'summary' ) + ( $wanted ? array( 'start_day' => min( $wanted ), 'end_day' => max( $wanted ) ) : array() )
        ) )->get_data();
    }

    /**
     * Adds as many whole items as one result can hold and names the others, so that nothing goes
     * missing unnoticed.
     *
     * @param array $items     By the number with which the assistant can ask for them again.
     * @param array $not_found Numbers that were asked for and do not exist.
     */
    public static function add_what_fits( $data, $list, $items, $not_found = array() ) {
        $data[ $list ] = array();
        $room = self::MAX_RESULT_BYTES - strlen( wp_json_encode( $data, JSON_UNESCAPED_UNICODE ) );
        $left_out = array();
        foreach ( $items as $number => $item ) {
            $size = strlen( wp_json_encode( $item, JSON_UNESCAPED_UNICODE ) );
            if ( $size > $room ) {
                $left_out[] = $number;
            } else {
                $data[ $list ][] = $item;
                $room -= $size;
            }
        }
        if ( $room < 0 || ( $left_out && ! $data[ $list ] ) ) {
            return new WP_Error( 'result_too_large', 'This is too much text for one answer. Ask for less at a time, or read it on the website.', array( 'status' => 413 ) );
        }

        return $data
            + ( $left_out ? array( "{$list}_left_out" => $left_out ) : array() )
            + ( $not_found ? array( "{$list}_not_found" => $not_found ) : array() );
    }
}
