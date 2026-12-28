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
     * Longest value of each text column, in characters.
     */
    private const TEXT = array(
        'ct_tours'      => array(
            'name'                 => 500,
            'slug'                 => 255,
            'year'                 => 50,
            'description'          => self::RICH_TEXT,
            'custom_fields'        => self::JSON,
            'allowed_editors'      => self::URL_LIST,
            'allowed_participants' => self::URL_LIST,
            'timezone'             => 100,
            'map_tile_url'         => 1024,
            'loading_bg_url'       => self::URL_LIST,
            'loading_icon_url'     => 1024,
            'enabled_views'        => 255,
            'available_map_layers' => 1024,
            'ack_title'            => 500,
            'ack_message'          => self::RICH_TEXT,
            'ack_button_text'      => 255,
            'stop_type_labels'     => self::JSON,
            'documents'            => self::JSON,
            'content_sections'     => self::JSON,
        ),
        'ct_tour_days'  => array(
            'date_string' => 255,
            'title'       => 500,
            'description' => self::RICH_TEXT,
            'image_url'   => self::URL_LIST,
        ),
        'ct_tour_stops' => array(
            'start_time'       => 50,
            'end_time'         => 50,
            'time_string'      => 255,
            'tour_date'        => 255,
            'title'            => 500,
            'location_name'    => 500,
            'stop_type'        => 50,
            'transit_to_next'  => self::JSON,
            'custom_data'      => self::JSON,
            'description'      => self::RICH_TEXT,
            'image_url'        => self::URL_LIST,
            'media'            => self::JSON,
            'gmaps_link'       => 2048,
            'wiki_link'        => 2048,
            'website_link'     => 2048,
            'documents'        => self::JSON,
            'content_sections' => self::JSON,
        ),
    );

    /**
     * The column type that holds the longest permitted value, at up to four bytes per character.
     */
    public static function column_type( $table, $column ) {
        $length = self::TEXT[ $table ][ $column ];
        if ( $length <= 1024 ) {
            return "varchar({$length})";
        }

        return $length <= self::URL_LIST ? 'text' : 'mediumtext';
    }

    /** What the fields are called in messages. */
    private static function field_names() {
        return array(
            'name'                 => __( 'name', 'community-tour' ),
            'slug'                 => __( 'web address (slug)', 'community-tour' ),
            'year'                 => __( 'year', 'community-tour' ),
            'description'          => __( 'description', 'community-tour' ),
            'custom_fields'        => __( 'list of custom fields', 'community-tour' ),
            'allowed_editors'      => __( 'list of editors', 'community-tour' ),
            'allowed_participants' => __( 'list of participants', 'community-tour' ),
            'timezone'             => __( 'time zone', 'community-tour' ),
            'map_tile_url'         => __( 'map tile address', 'community-tour' ),
            'loading_bg_url'       => __( 'list of loading screen images', 'community-tour' ),
            'loading_icon_url'     => __( 'loading icon address', 'community-tour' ),
            'enabled_views'        => __( 'list of enabled views', 'community-tour' ),
            'available_map_layers' => __( 'list of map layers', 'community-tour' ),
            'ack_title'            => __( 'notice title', 'community-tour' ),
            'ack_message'          => __( 'notice text', 'community-tour' ),
            'ack_button_text'      => __( 'notice button text', 'community-tour' ),
            'stop_type_labels'     => __( 'list of stop type labels', 'community-tour' ),
            'documents'            => __( 'list of documents', 'community-tour' ),
            'content_sections'     => __( 'additional information', 'community-tour' ),
            'date_string'          => __( 'date label', 'community-tour' ),
            'title'                => __( 'title', 'community-tour' ),
            'image_url'            => __( 'list of cover images', 'community-tour' ),
            'start_time'           => __( 'start time', 'community-tour' ),
            'end_time'             => __( 'end time', 'community-tour' ),
            'time_string'          => __( 'time label', 'community-tour' ),
            'tour_date'            => __( 'date', 'community-tour' ),
            'location_name'        => __( 'location', 'community-tour' ),
            'stop_type'            => __( 'type', 'community-tour' ),
            'transit_to_next'      => __( 'transport to the next stop', 'community-tour' ),
            'custom_data'          => __( 'additional fields', 'community-tour' ),
            'media'                => __( 'photo gallery', 'community-tour' ),
            'gmaps_link'           => __( 'Google Maps link', 'community-tour' ),
            'wiki_link'            => __( 'Wikipedia link', 'community-tour' ),
            'website_link'         => __( 'website link', 'community-tour' ),
        );
    }

    /**
     * @param string $subject Translated name of what is being saved.
     * @return true|WP_Error
     */
    public static function check( $table, $row, $subject ) {
        foreach ( self::TEXT[ $table ] ?? array() as $column => $maximum ) {
            $length = mb_strlen( (string) ( $row[ $column ] ?? '' ), 'UTF-8' );
            if ( $length > $maximum ) {
                return new WP_Error(
                    'text_too_long',
                    sprintf(
                        /* translators: 1: name of what was being saved, 2: name of the field, 3: number of characters, 4: the largest number allowed */
                        __( '%1$s: the field “%2$s” has %3$s characters and the limit is %4$s, so nothing was saved. Please shorten it and save again.', 'community-tour' ),
                        $subject,
                        self::field_names()[ $column ],
                        number_format_i18n( $length ),
                        number_format_i18n( $maximum )
                    ),
                    array( 'status' => 400, 'field' => $column )
                );
            }
        }

        return true;
    }
}
