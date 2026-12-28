<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The sizes a tour may have. The database columns are created from the same figures that saving is
 * checked against, so a value that passes the check always fits.
 */
final class Community_Tour_Tour_Limits {
    public const DAYS = 100;
    public const STOPS_PER_DAY = 200;
    public const STOPS = 1000;
    public const ROUTE_LEGS = self::STOPS;
    public const STOP_MEDIA = 20;
    public const IMAGE_URLS = 20;
    public const DOCUMENTS = 50;
    public const CONTENT_SECTIONS = 50;
    public const CUSTOM_FIELDS = 50;
    public const BODY_BYTES = 8 * 1024 * 1024;

    private const RICH_TEXT = 100000;
    private const JSON = 1000000;
    private const URL_LIST = 16000;

    /**
     * Longest value of each text column, in characters, and what the field is called in messages.
     */
    private const TEXT = array(
        'ct_tours'      => array(
            'name'                 => array( 500, 'name' ),
            'slug'                 => array( 255, 'web address (slug)' ),
            'year'                 => array( 50, 'year' ),
            'description'          => array( self::RICH_TEXT, 'description' ),
            'custom_fields'        => array( self::JSON, 'list of custom fields' ),
            'allowed_editors'      => array( self::URL_LIST, 'list of editors' ),
            'allowed_participants' => array( self::URL_LIST, 'list of participants' ),
            'timezone'             => array( 100, 'time zone' ),
            'map_tile_url'         => array( 1024, 'map tile address' ),
            'loading_bg_url'       => array( self::URL_LIST, 'list of loading screen images' ),
            'loading_icon_url'     => array( 1024, 'loading icon address' ),
            'enabled_views'        => array( 255, 'list of enabled views' ),
            'available_map_layers' => array( 1024, 'list of map layers' ),
            'ack_title'            => array( 500, 'notice title' ),
            'ack_message'          => array( self::RICH_TEXT, 'notice text' ),
            'ack_button_text'      => array( 255, 'notice button text' ),
            'stop_type_labels'     => array( self::JSON, 'list of stop type labels' ),
            'documents'            => array( self::JSON, 'list of documents' ),
            'content_sections'     => array( self::JSON, 'additional information' ),
        ),
        'ct_tour_days'  => array(
            'date_string' => array( 255, 'date label' ),
            'title'       => array( 500, 'title' ),
            'description' => array( self::RICH_TEXT, 'description' ),
            'image_url'   => array( self::URL_LIST, 'list of cover images' ),
        ),
        'ct_tour_stops' => array(
            'start_time'       => array( 50, 'start time' ),
            'end_time'         => array( 50, 'end time' ),
            'time_string'      => array( 255, 'time label' ),
            'tour_date'        => array( 255, 'date' ),
            'title'            => array( 500, 'title' ),
            'location_name'    => array( 500, 'location' ),
            'stop_type'        => array( 50, 'type' ),
            'transit_to_next'  => array( self::JSON, 'transport to the next stop' ),
            'custom_data'      => array( self::JSON, 'additional fields' ),
            'description'      => array( self::RICH_TEXT, 'description' ),
            'image_url'        => array( self::URL_LIST, 'list of cover images' ),
            'media'            => array( self::JSON, 'photo gallery' ),
            'gmaps_link'       => array( 2048, 'Google Maps link' ),
            'wiki_link'        => array( 2048, 'Wikipedia link' ),
            'website_link'     => array( 2048, 'website link' ),
            'documents'        => array( self::JSON, 'list of documents' ),
            'content_sections' => array( self::JSON, 'additional information' ),
        ),
    );

    /**
     * The column type that holds the longest permitted value, at up to four bytes per character.
     */
    public static function column_type( $table, $column ) {
        $length = self::TEXT[ $table ][ $column ][0];
        if ( $length <= 1024 ) {
            return "varchar({$length})";
        }

        return $length <= self::URL_LIST ? 'text' : 'mediumtext';
    }

    /**
     * @param string $subject Names the thing being saved, for example 'Day 2'.
     * @return true|WP_Error
     */
    public static function check( $table, $row, $subject ) {
        foreach ( self::TEXT[ $table ] ?? array() as $column => list( $maximum, $label ) ) {
            $length = mb_strlen( (string) ( $row[ $column ] ?? '' ), 'UTF-8' );
            if ( $length > $maximum ) {
                return new WP_Error(
                    'text_too_long',
                    sprintf(
                        '%1$s was not saved: the %2$s is %3$s characters long and the limit is %4$s. Please shorten it and save again.',
                        $subject,
                        $label,
                        number_format( $length ),
                        number_format( $maximum )
                    ),
                    array( 'status' => 400, 'field' => $column )
                );
            }
        }

        return true;
    }
}
