<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-tour-write-service.php';

/**
 * Adds the tour in includes/example-tour, with its pictures, for somebody who wants to see what a
 * finished tour looks like. It starts yesterday, so that there is a "today" to look at.
 */
final class Community_Tour_Example_Tour_Service {
    private const FOLDER = __DIR__ . '/../example-tour';

    public function __construct( private readonly Community_Tour_Upload_Service $upload_service ) {}

    private static function read() {
        return json_decode( (string) file_get_contents( self::FOLDER . '/tour.json' ), true );
    }

    /** The tour as an export file, still without its pictures. */
    public static function as_export() {
        $example = self::read();
        $first_day = new DateTimeImmutable( 'yesterday', new DateTimeZone( $example['timezone'] ) );
        $export = array( 'tour' => array_intersect_key( $example, array_flip( array( 'timezone', 'description', 'content_sections' ) ) ) );
        $export['tour'] += array( 'name' => $example['name'], 'year' => $first_day->format( 'Y' ), 'route_legs' => array() );
        $date = static fn( $days ) => $first_day->modify( "+{$days} days" )->format( 'Y-m-d' );

        $stop_ids = array();
        $stop_id = 0;
        foreach ( $example['days'] as $index => $day ) {
            $export['days'][] = array( 'id' => $index + 1, 'day_number' => $index + 1, 'actual_date' => $date( $index ) ) + $day;
            foreach ( $day['stops'] as $order => $stop ) {
                $stop_ids[ $stop['title'] ] = ++$stop_id;
                $nights = $stop['nights'] ?? array();
                $export['stops'][] = array(
                    'id'              => $stop_id,
                    'day_id'          => $index + 1,
                    'sort_order'      => $order,
                    'step_number'     => $order + 1,
                    'custom_data'     => $nights ? array(
                        'accommodation_check_in'  => $date( $nights[0] ),
                        'accommodation_check_out' => $date( $nights[1] ),
                    ) : array(),
                    'transit_to_next' => isset( $stop['transit'] ) ? array( 'enabled' => true ) + $stop['transit'] : array(),
                ) + $stop;
                if ( isset( $stop['line'] ) ) {
                    $export['tour']['route_legs'][ $stop_id . '_' . ( $stop_id + 1 ) ] = array(
                        'mode'     => 'custom_draw',
                        'geometry' => array( 'type' => 'LineString', 'coordinates' => $stop['line'] ),
                    );
                }
            }
        }
        foreach ( $example['stories'] as $index => $story ) {
            $export['stories'][] = array( 'id' => $index + 1, 'stop_id' => $stop_ids[ $story['stop'] ], 'content' => $story['content'] );
        }

        return $export;
    }

    /**
     * A picture can only be stored for a tour that exists, so they come last.
     *
     * @return null|WP_Error
     */
    public function add_pictures( $tour_id ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $example = self::read();
        $credit = static fn( $name ) => str_replace( '{number}', $example['numbers'][ $name ], $example['credit'] );
        $pictures = array();
        foreach ( array_keys( $example['numbers'] ) as $name ) {
            $file = wp_tempnam( $name );
            copy( self::FOLDER . "/{$name}.webp", $file );
            $picture = $this->upload_service->finalize_media_file( $file, "{$name}.webp", $tour_id, 'example', $credit( $name ) );
            if ( ! is_array( $picture ) ) {
                wp_delete_file( $file );
                return $picture ?? new WP_Error( 'example_picture_failed', __( 'The pictures of the example tour could not be saved.', 'community-tour' ), array( 'status' => 500 ) );
            }
            $pictures[ $name ] = array(
                'media_id'    => (int) $picture['media_id'],
                'url'         => $picture['url'],
                'caption'     => $example['captions'][ $name ],
                'attribution' => $credit( $name ),
            );
        }

        $cover = fn( $row ) => $this->upload_service->canonicalize_image_url_list( $pictures[ $row['picture'] ]['url'] ?? '', $tour_id, true );
        $gallery = fn( $names ) => wp_json_encode( array_map( fn( $name ) => $this->upload_service->canonicalize_media_item_for_storage( $pictures[ $name ], $tour_id, true ), $names ) );
        return Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            null,
            static function() use ( $tour_id, $example, $cover, $gallery ) {
                Community_Tour_Tour_Write_Service::update( 'ct_tours', $tour_id, array( 'name' => $example['name'], 'slug' => 'example-tour-' . $tour_id ), __( 'Tour', 'community-tour' ) );
                $days = self::ids( 'ct_tour_days', $tour_id );
                $stops = self::ids( 'ct_tour_stops', $tour_id );
                $stories = self::ids( 'ct_stories', $tour_id );
                foreach ( $example['days'] as $day ) {
                    Community_Tour_Tour_Write_Service::update( 'ct_tour_days', array_shift( $days ), array( 'image_url' => $cover( $day ) ), __( 'Day', 'community-tour' ) );
                    foreach ( $day['stops'] as $stop ) {
                        $images = array( 'image_url' => $cover( $stop + array( 'picture' => '' ) ), 'media' => $gallery( $stop['more'] ?? array() ) );
                        Community_Tour_Tour_Write_Service::update( 'ct_tour_stops', array_shift( $stops ), $images, __( 'Stop', 'community-tour' ) );
                    }
                }
                foreach ( $example['stories'] as $story ) {
                    Community_Tour_Tour_Write_Service::update( 'ct_stories', array_shift( $stories ), array( 'media' => $gallery( (array) ( $story['picture'] ?? array() ) ) ), __( 'Story', 'community-tour' ) );
                }
            }
        );
    }

    /** In the order in which the import wrote them, which is that of the file. */
    private static function ids( $table, $tour_id ) {
        global $wpdb;
        return array_map( 'intval', array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}{$table} WHERE tour_id = %d ORDER BY id", $tour_id ) ), 'id' ) );
    }
}
