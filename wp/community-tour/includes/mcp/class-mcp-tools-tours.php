<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mcp-content.php';
require_once __DIR__ . '/class-mcp-tour-copy.php';

use Community_Tour_MCP_Access as Access;
use Community_Tour_MCP_Content as Content;
use Community_Tour_MCP_Projection as Projection;
use Community_Tour_MCP_REST_Client as REST_Client;
use Community_Tour_MCP_Schema as Schema;
use Community_Tour_MCP_Tools_Read as Read;

/**
 * The tools that create, change and delete tours. Who may see a tour is changed with those for sharing.
 */
class Community_Tour_MCP_Tools_Tours {
    private const VIEWS = array( 'timeline', 'stories', 'map-only', 'slideshow' );
    private const OTHER_MAPS = array( 'osm', 'esri_satellite', 'google_roadmap', 'google_satellite', 'google_hybrid', 'google_terrain' );

    /** What the settings are called here and in the API, and how they are converted. */
    private const SETTINGS = array(
        'name'                  => array( 'name', 'text' ),
        'web_address'           => array( 'slug', 'text' ),
        'year'                  => array( 'year', 'text' ),
        'timezone'              => array( 'timezone', 'text' ),
        'description'           => array( 'description', 'html' ),
        'sections'              => array( 'content_sections', 'sections' ),
        'documents'             => array( 'documents', 'documents' ),
        'stop_type_names'       => array( 'stop_type_labels', 'names' ),
        'extra_fields'          => array( 'custom_fields', 'items' ),
        'show_notice'           => array( 'ack_enable', 'flag' ),
        'notice_title'          => array( 'ack_title', 'text' ),
        'notice_text'           => array( 'ack_message', 'html' ),
        'notice_button'         => array( 'ack_button_text', 'text' ),
        'views'                 => array( 'enabled_views', 'list' ),
        'computer_opens_with'   => array( 'default_view', 'text' ),
        'phone_opens_with'      => array( 'mobile_default_view', 'text' ),
        'stops_shown_at_first'  => array( 'default_items_view', 'text' ),
        'start_at_current_stop' => array( 'focus_current_stop_default', 'flag' ),
        'hide_opening_screen'   => array( 'disable_loading_screen', 'flag' ),
        'opening_milliseconds'  => array( 'loading_min_time', 'number' ),
        'opening_photos'        => array( 'loading_bg_url', 'photos' ),
        'opening_sign'          => array( 'loading_icon_url', 'sign' ),
        'map_style'             => array( 'map_tile_url', 'text' ),
        'other_map_styles'      => array( 'available_map_layers', 'list' ),
        'map_source'            => array( 'map_provider_config', 'object' ),
        'pin_shape'             => array( 'pin_style', 'text' ),
        'join_stops_with_lines' => array( 'show_connecting_lines', 'flag' ),
        'group_close_stops'     => array( 'group_proximate_stops', 'flag' ),
        'hide_place_names'      => array( 'map_hide_labels', 'flag' ),
    );

    public static function tools() {
        $settings = self::settings_schema();

        return array(
            'tour_create' => array(
                'title'       => 'Create a tour',
                'description' => 'Creates a tour, empty or, for administrators, as a copy of another one for the next group. At first only whoever creates it and administrators can open it: add organisers and travellers with sharing_update. Then fill the days with itinerary_edit.',
                'input'       => Schema::input( array(
                    'name'         => $settings['name'],
                    'copy_tour_id' => Schema::id( 'Copies the days, stops, photos, documents, route lines and settings of this tour. Stories, travellers and access are not copied.' ),
                    'first_day'    => Schema::date( 'Only with copy_tour_id: the date of the first day. The others and the hotel nights move along.' ),
                ) + array_intersect_key( $settings, array_flip( array( 'year', 'timezone', 'description', 'sections', 'documents' ) ) ), array( 'name' ) ),
                'annotations' => Schema::WRITES,
                'for'         => 'creators',
                'scopes'      => array( 'write' ),
                'more_scopes' => array( 'admin' ),
                'scopes_for'  => array( self::class, 'scopes_to_create' ),
                'handler'     => array( self::class, 'tour_create' ),
            ),
            'tour_update' => array(
                'title'       => 'Change a tour',
                'description' => 'Changes the texts and settings of a tour. Send only what changes. The answer has what was there before, so that it can be put back. Days and stops: itinerary_edit. Who may see the tour: sharing_update.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'revision' => Schema::revision() ) + $settings + array(
                    'notify_mentioned' => Schema::notify_mentioned(),
                    'confirm'          => Schema::flag( 'Only needed with notify_mentioned, or to open a document to people without a login. The answer then says what would happen.' ),
                ), array( 'tour_id', 'revision' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'organisers',
                'scopes'      => array( 'write' ),
                'handler'     => array( self::class, 'tour_update' ),
            ),
            'tour_delete' => array(
                'title'       => 'Delete a tour',
                'description' => 'Deletes a tour for good, with its days, stops, stories, photos and announcements.',
                'input'       => Schema::input( array( 'tour_id' => Schema::tour_id(), 'confirm' => Schema::confirm() ), array( 'tour_id' ) ),
                'annotations' => Schema::CONSEQUENCES,
                'for'         => 'administrators',
                'scopes'      => array( 'admin' ),
                'handler'     => array( self::class, 'tour_delete' ),
            ),
        );
    }

    /** A copy goes through the export, which belongs to the administrators. */
    public static function scopes_to_create( $arguments ) {
        return empty( $arguments['copy_tour_id'] ) ? array() : array( 'admin' );
    }

    private static function settings_schema() {
        return array(
            'name'                  => Schema::text( '', 500 ),
            'web_address'           => Schema::text( 'The last part of the address of the tour. Links to the old one stop working.', 200 ),
            'year'                  => Schema::text( 'A year, or words such as "Autumn 2027".', 50 ),
            'timezone'              => Schema::text( 'Where the tour takes place, for example Asia/Tokyo.', 100 ),
            'description'           => Schema::text( 'The introduction. ' . Content::TEXT_HINT ),
            'sections'              => Content::section_list(),
            'documents'             => Content::document_list(),
            'stop_type_names'       => array( 'type' => 'object', 'additionalProperties' => Schema::text( '', 100 ), 'description' => 'What this tour calls its types of stops, by type: landmark, accommodation, meal, transit, activity or a new one. Types that are not named stay as they are.' ),
            'extra_fields'          => Schema::list_of(
                Schema::input( array(
                    'id'    => Schema::text( 'Lower-case letters, digits and _.', 60 ),
                    'label' => Schema::text( '', 200 ),
                    'type'  => Schema::choice( array( 'text', 'number', 'date', 'url', 'textarea' ) ),
                    'icon'  => Schema::text( '', 60 ),
                ), array( 'id', 'label' ) ),
                'Fields that every stop of this tour has in addition. Replaces the list there is.',
                50
            ),
            'show_notice'           => Schema::flag( 'Shows a notice that people have to accept before the tour opens.' ),
            'notice_title'          => Schema::text( '', 500 ),
            'notice_text'           => Schema::text( Content::TEXT_HINT ),
            'notice_button'         => Schema::text( '', 100 ),
            'views'                 => Schema::list_of( Schema::choice( self::VIEWS ), 'Ways to look at the tour.', 4, 1 ),
            'computer_opens_with'   => Schema::choice( self::VIEWS ),
            'phone_opens_with'      => Schema::choice( self::VIEWS ),
            'stops_shown_at_first'  => Schema::choice( array( 'all', 'highlights' ), 'Highlights are the landmarks and activities.' ),
            'start_at_current_stop' => Schema::flag( 'During the tour, opens it at the stop of the moment.' ),
            'hide_opening_screen'   => Schema::flag(),
            'opening_milliseconds'  => Schema::whole_number( 0, 60000, 'How long the opening screen stays at least.' ),
            'opening_photos'        => Content::picture_list( 'Photos behind the opening screen. An empty list shows pictures of the stops.' ),
            'opening_sign'          => Schema::text( 'The sign above the name on the opening screen: "pin", "none" or a photo_id. An address is only for one that is there already.', 2048 ),
            'map_style'             => Schema::text( 'The address of a map style or of map tiles.', 1024 ),
            'other_map_styles'      => Schema::list_of( Schema::choice( self::OTHER_MAPS ), 'Maps that people can switch to.', 6 ),
            'map_source'            => array( 'type' => 'object', 'description' => 'For technical people: a version 1 provider document that replaces the map style. An empty object removes it.' ),
            'pin_shape'             => Schema::choice( array( 'circle', 'teardrop', 'square' ) ),
            'join_stops_with_lines' => Schema::flag(),
            'group_close_stops'     => Schema::flag(),
            'hide_place_names'      => Schema::flag( 'Google maps only.' ),
        );
    }

    /** The settings of a tour, by the names that tour_update takes. */
    public static function read_settings( $tour ) {
        $settings = array();
        foreach ( self::SETTINGS as $name => list( $field, $kind ) ) {
            $value = $tour[ $field ] ?? null;
            $settings[ $name ] = match ( $kind ) {
                'html'      => Projection::html( $value ),
                'flag'      => (bool) (int) $value,
                'number'    => (int) $value,
                'list'      => array_values( array_filter( explode( ',', (string) $value ) ) ),
                'sections'  => Projection::sections( $value, true ),
                'documents' => Projection::documents( $value, true ),
                'photos'    => Projection::pictures( $value ),
                'sign'      => 'none' === $value ? 'none' : (string) ( current( Projection::pictures( $value )[0] ?? array( 'pin' ) ) ),
                'names', 'object' => (object) $value,
                'items'     => (array) $value,
                default     => (string) $value,
            };
        }

        return $settings;
    }

    private static function write_settings( $arguments, $tour, $documents_of_stops = array() ) {
        $values = array();
        foreach ( array_intersect_key( self::SETTINGS, $arguments ) as $name => list( $field, $kind ) ) {
            $value = $arguments[ $name ];
            $values[ $field ] = match ( $kind ) {
                'html'      => Content::html( $value ),
                'flag'      => (int) $value,
                'list'      => implode( ',', $value ),
                'sections'  => Content::sections( $value ),
                'documents' => Content::documents( $value, $tour['documents'] ?? array(), $documents_of_stops ),
                'photos'    => Content::addresses( $value, $tour[ $field ] ?? '' ),
                'sign'      => self::sign( $value, $tour[ $field ] ?? '' ),
                'names'     => (object) ( (array) $value + (array) ( $tour[ $field ] ?? array() ) ),
                default     => $value,
            };
        }
        if ( isset( $arguments['map_source'] ) && ! (array) $arguments['map_source'] ) {
            $values['map_provider_config'] = '';
        }
        if ( isset( $arguments['timezone'] ) && ! in_array( $arguments['timezone'], timezone_identifiers_list(), true ) ) {
            Access::refuse( 'unknown_timezone', 'There is no such time zone. Use a name such as Europe/Warsaw.' );
        }

        return $values;
    }

    private static function sign( $value, $stored ) {
        return match ( $value ) {
            'none'  => 'none',
            'pin'   => '',
            default => Content::addresses( array( ctype_digit( $value ) ? array( 'photo_id' => (int) $value ) : array( 'address' => $value ) ), $stored ),
        };
    }

    public static function tour_create( $arguments ) {
        Access::check_date( $arguments['first_day'] ?? '' );

        return Access::once(
            'tour_create',
            $arguments,
            static fn() => Access::save_quietly( array(), static fn() => empty( $arguments['copy_tour_id'] ) ? self::create_empty( $arguments ) : self::copy( $arguments ) ),
            static fn( $earlier ) => ! is_wp_error( REST_Client::get( "/tours/{$earlier['tour_id']}" ) )
        );
    }

    private static function create_empty( $arguments ) {
        return self::describe_new( Access::must( REST_Client::change( 'POST', '/tours', self::write_settings( $arguments, array() ) ) )['id'] );
    }

    private static function copy( $arguments ) {
        $values = self::write_settings( $arguments, array() );
        $exported = Access::must( REST_Client::get( "/tours/{$arguments['copy_tour_id']}/export" ) )->get_data();
        $made = Access::must( REST_Client::change( 'POST', '/tours/import', Community_Tour_MCP_Tour_Copy::prepare( $exported, $arguments['name'], $arguments['first_day'] ?? '' ) ) );
        // An import marks the name and address with its date, which a copy does not need.
        $named = REST_Client::change( 'PUT', "/tours/{$made['tour_id']}", $values + array( 'slug' => $arguments['name'] ) );
        if ( is_wp_error( $named ) ) {
            REST_Client::change( 'DELETE', "/tours/{$made['tour_id']}" );
            return $named;
        }

        return self::describe_new( $made['tour_id'], array_filter( array( 'days' => $made['imported_days'], 'stops' => $made['imported_stops'], 'notes' => $made['notes'] ?? array() ) ) );
    }

    private static function describe_new( $tour_id, $more = array() ) {
        $tour = Read::tour( $tour_id );

        return array( 'tour_id' => (int) $tour_id, 'name' => $tour['name'], 'url' => $tour['url'], 'revision' => $tour['revision'], 'visibility' => $tour['visibility'] ) + $more;
    }

    public static function tour_update( $arguments ) {
        $tour = Read::tour_to_edit( $arguments['tour_id'], $arguments['revision'] );
        $documents_of_stops = isset( $arguments['documents'] ) ? Content::documents_of_stops( Read::days( $arguments['tour_id'] ) ) : array();
        $values = self::write_settings( $arguments, $tour, $documents_of_stops );
        if ( ! $values ) {
            Access::refuse( 'nothing_to_change', 'Name at least one setting to change.' );
        }
        $question = Access::ask_about_texts( $arguments, Content::opens_documents( $values['documents'] ?? array(), $tour['documents'], $documents_of_stops ) );
        if ( $question ) {
            return $question;
        }
        $saved = Access::save_quietly( $arguments, static fn() => REST_Client::change( 'PUT', '/tours/' . $arguments['tour_id'], $values + array( 'revision' => $arguments['revision'] ) ) );

        return array(
            'tour_id'  => (int) $arguments['tour_id'],
            'revision' => $saved['revision'],
            'url'      => $saved['url'],
            'before'   => array_intersect_key( self::read_settings( $tour ), $arguments ),
        );
    }

    public static function tour_delete( $arguments ) {
        $tour = Read::tour( $arguments['tour_id'] );
        $days = Read::days( $arguments['tour_id'], false );
        $question = Access::ask_first( $arguments, sprintf(
            'Delete this tour for good, with %1$d days, %2$d stops and all its stories, photos and announcements. This cannot be undone.',
            count( $days ),
            count( array_merge( array(), ...array_column( $days, 'stops' ) ) )
        ), array( 'tour' => Projection::text( $tour['name'] ) ) );
        if ( $question ) {
            return $question;
        }
        Access::must( REST_Client::change( 'DELETE', '/tours/' . $arguments['tour_id'] ) );

        return array( 'deleted' => true );
    }
}
