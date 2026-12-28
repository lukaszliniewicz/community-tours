<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'class-mention-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-upload-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-stop-authorization-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-tour-write-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-tour-response-service.php';

/**
 * Reads stops. Community_Tour_Tour_Itinerary_Service saves them.
 */
class Community_Tour_Stop_Service {
    private $mention_service = null;
    private $upload_service = null;

    private function get_mention_service() {
        if ( ! $this->mention_service ) {
            $this->mention_service = new Community_Tour_Mention_Service();
        }
        return $this->mention_service;
    }

    private function get_upload_service() {
        if ( ! $this->upload_service ) {
            $this->upload_service = new Community_Tour_Upload_Service();
        }
        return $this->upload_service;
    }

    private function get_stop_mentions( $description, $media = array(), $content_sections = array() ) {
        return $this->get_mention_service()->get_stop_mentions( $description, $media, $content_sections );
    }

    /**
     * @return int 0 when there is no such stop.
     */
    public function get_tour_id( $stop_id ) {
        global $wpdb;

        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT tour_id FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $stop_id ) );
    }

    /**
     * @return int 0 when the tour has no such day.
     */
    public function get_day_id( $tour_id, $day_number ) {
        global $wpdb;

        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_tour_days WHERE tour_id = %d AND day_number = %d ORDER BY id LIMIT 1", $tour_id, $day_number ) );
    }

    public function get_mentions( $stop_id ) {
        global $wpdb;
        $stop = $wpdb->get_row( $wpdb->prepare( "SELECT description, media, content_sections FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $stop_id ) );

        return $stop ? $this->get_stop_mentions( $stop->description, $stop->media, $stop->content_sections ) : array();
    }

    public function get_tour_stops( $tour_id, $request = null, $max_per_page = 50 ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'ct_tour_stops';

        $page = $request && method_exists( $request, 'get_param' ) ? max( 1, (int) $request->get_param( 'page' ) ) : 1;
        $requested_per_page = $request && method_exists( $request, 'get_param' ) ? (int) $request->get_param( 'per_page' ) : $max_per_page;
        $per_page = min( max( 1, $requested_per_page ?: $max_per_page ), max( 1, (int) $max_per_page ) );
        $offset = ( $page - 1 ) * $per_page;
        if ( $offset >= Community_Tour_Tour_Limits::STOPS ) {
            return array( 'stops' => array(), 'has_more' => false );
        }

        try {
            $results = Community_Tour_Tour_Write_Service::select(
                $wpdb->prepare(
                    "SELECT stop.*, day.day_number FROM {$table_name} stop
                    LEFT JOIN {$wpdb->prefix}ct_tour_days day ON day.id = stop.day_id
                    WHERE stop.tour_id = %d ORDER BY day.day_number, stop.day_id, stop.sort_order, stop.id LIMIT %d OFFSET %d",
                    $tour_id,
                    $per_page + 1,
                    $offset
                )
            );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return $exception->error;
        }
        $has_more = count( $results ) > $per_page && $offset + $per_page < Community_Tour_Tour_Limits::STOPS;
        $results = array_slice( $results, 0, $per_page );

        $raw_media_by_stop = array();
        $prime_items = array();
        foreach ( $results as $row ) {
            $media = ! empty( $row['media'] ) ? json_decode( $row['media'], true ) : array();
            $media = is_array( $media ) ? $media : array();
            $raw_media_by_stop[ (int) $row['id'] ] = $media;
            $prime_items = array_merge( $prime_items, $media );
            if ( ! empty( $row['image_url'] ) ) {
                $prime_items[] = (string) $row['image_url'];
            }
        }
        $this->get_upload_service()->prime_media_rows_for_response( $prime_items );

        $data = array();
        $responses = new Community_Tour_Tour_Response_Service( $this->get_upload_service() );
        foreach ( $results as $row ) {
            $media = $raw_media_by_stop[ (int) $row['id'] ] ?? array();
            $media = $this->get_upload_service()->enrich_media_items_for_response( $media, $request, $tour_id );
            $content_sections = !empty($row['content_sections']) ? json_decode($row['content_sections'], true) : array();
            if ( ! is_array( $content_sections ) ) {
                $content_sections = array();
            }
            $content_sections = array_slice( $content_sections, 0, 50 );
            $documents = ! empty( $row['documents'] ) ? json_decode( $row['documents'], true ) : array();
            $documents = is_array( $documents ) ? array_slice( $documents, 0, 50 ) : array();
            $documents = $responses->filter_documents_for_response( $documents );
            $cover_media = $this->get_upload_service()->normalize_image_url_list_for_response( $row['image_url'], $request, $tour_id );
            $cover_media = array_slice( $cover_media, 0, 20 );
            $cover_url = $this->get_upload_service()->get_preferred_image_url_list_for_response( $row['image_url'], 'hero', $request, $tour_id );

            $data[] = $responses->sign_links( array(
                'id'          => (int) $row['id'],
                'day_id'      => (int) $row['day_id'],
                'step'        => (int) $row['step_number'],
                'date'        => $row['tour_date'],
                'start_time'  => isset($row['start_time']) ? $row['start_time'] : '',
                'end_time'    => isset($row['end_time']) ? $row['end_time'] : '',
                'title'       => $row['title'],
                'location'    => $row['location_name'],
                'coords'      => array( (float) $row['latitude'], (float) $row['longitude'] ),
                'color'       => $row['bg_color'],
                'text'        => $row['text_color'],
                'type'        => isset($row['stop_type']) && !empty($row['stop_type']) ? $row['stop_type'] : 'landmark',
                'transit_to_next' => !empty($row['transit_to_next']) ? json_decode($row['transit_to_next'], true) : array(),
                'custom_data' => json_decode($row['custom_data'], true) ?: array(),
                'desc'        => $row['description'],
                'mentions'    => $this->get_stop_mentions( $row['description'], $media, $content_sections ),
                'image'       => $cover_url,
                'image_url'   => $cover_url,
                'cover_media' => $cover_media,
                'media'       => $media,
                'documents'   => $documents,
                'content_sections' => $content_sections,
                'gmaps'       => $row['gmaps_link'],
                'wiki'        => $row['wiki_link'],
                'website'     => $row['website_link'],
            ), $request, $tour_id );
        }

        return array(
            'stops'    => $data,
            'has_more' => $has_more,
        );
    }
}
