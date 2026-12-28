<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-stop-payload-service.php';
require_once __DIR__ . '/class-tour-mention-queue.php';
require_once __DIR__ . '/class-tour-write-service.php';
require_once __DIR__ . '/class-upload-service.php';

/**
 * Saves the days and stops of a tour.
 */
class Community_Tour_Tour_Itinerary_Service {
    private const NEW_STOP = array(
        'step_number'      => 0,
        'start_time'       => '',
        'end_time'         => '',
        'time_string'      => '',
        'title'            => '',
        'location_name'    => '',
        'description'      => '',
        'image_url'        => '',
        'media'            => '[]',
        'documents'        => '[]',
        'gmaps_link'       => '',
        'wiki_link'        => '',
        'website_link'     => '',
        'bg_color'         => 'bg-blue-600',
        'text_color'       => 'text-white',
        'stop_type'        => 'landmark',
        'transit_to_next'  => '[]',
        'custom_data'      => '{}',
        'content_sections' => '[]',
    );
    private const NEW_DAY = array(
        'date_string' => '',
        'actual_date' => null,
        'title'       => '',
        'description' => '',
        'image_url'   => '',
        'bg_color'    => 'bg-blue-600',
        'text_color'  => 'text-white',
    );

    private $payload;

    public function __construct() {
        $this->payload = new Community_Tour_Stop_Payload_Service( new Community_Tour_Upload_Service() );
    }

    /**
     * Replaces the itinerary with the days given. Days and stops are matched by id; those without a
     * known id are added and those left out are deleted. A day without a 'stops' key keeps its stops.
     *
     * @param int|null $revision      The revision the days are based on, if the client knows it.
     * @param bool     $confirm_empty Allows a change that keeps none of the existing days or stops.
     * @return array|WP_Error The new revision, and the ids in the order in which the days were sent.
     */
    public function replace( $tour_id, $days, $revision = null, $confirm_empty = false ) {
        if ( ! is_array( $days ) || array_filter( $days, static fn( $day ) => ! is_array( $day ) || ! is_array( $day['stops'] ?? array() ) ) ) {
            return new WP_Error( 'invalid_data', __( 'The itinerary could not be read, so nothing was saved.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $mentions = new Community_Tour_Tour_Mention_Queue();
        $result = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $days, $confirm_empty, $mentions ) {
                $old_days = $this->days( $tour_id );
                $old_stops = $this->stops( $tour_id );
                if ( ! $confirm_empty ) {
                    $this->refuse_to_empty( $days, $old_days, $old_stops );
                }
                Community_Tour_Stop_Payload_Service::limit( $days, Community_Tour_Tour_Limits::DAYS, __( 'Days of the itinerary', 'community-tour' ) );
                $used_media = $this->payload->used_media( $old_days, $old_stops );

                $saved = array();
                $deleted_stops = array();
                foreach ( array_values( $days ) as $index => $day ) {
                    $old_day = $old_days[ self::known_id( $day ) ] ?? null;
                    $day_id = $this->save_day( $tour_id, $day, $index + 1, $old_day, $old_stops, $used_media, $mentions );
                    $stops_of_day = array_keys( array_filter( $old_stops, static fn( $stop ) => $old_day && $stop['day_id'] === $old_day['id'] ) );
                    if ( isset( $day['stops'] ) ) {
                        $stop_ids = $this->save_stops( $tour_id, $day_id, $day['stops'], $index + 1, $old_stops, $used_media, $mentions );
                        $deleted_stops = array_merge( $deleted_stops, $stops_of_day );
                    } else {
                        $stop_ids = $stops_of_day;
                    }
                    $saved[] = array( 'id' => $day_id, 'stops' => $stop_ids );
                }

                $kept_stops = array_merge( array(), ...array_column( $saved, 'stops' ) );
                Community_Tour_Tour_Write_Service::delete_stops( array_diff( $deleted_stops, $kept_stops ) );
                Community_Tour_Tour_Write_Service::delete_days( array_diff( array_keys( $old_days ), array_column( $saved, 'id' ) ) );
                $this->check_number_of_stops( $tour_id );

                return array( 'revision' => $new_revision, 'days' => $saved );
            }
        );
        if ( ! is_wp_error( $result ) ) {
            $mentions->send();
        }

        return $result;
    }

    /**
     * Replaces the stops of one day.
     */
    public function replace_day_stops( $tour_id, $day_id, $stops, $revision = null ) {
        $mentions = new Community_Tour_Tour_Mention_Queue();
        $result = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $day_id, $stops, $mentions ) {
                $day = $this->day( $tour_id, $day_id );
                $old_stops = $this->stops( $tour_id );
                $used_media = $this->payload->used_media( $this->days( $tour_id ), $old_stops );
                $stops_of_day = array_keys( array_filter( $old_stops, static fn( $stop ) => (int) $stop['day_id'] === $day_id ) );

                $stop_ids = $this->save_stops( $tour_id, $day_id, $stops, (int) $day['day_number'], $old_stops, $used_media, $mentions );
                Community_Tour_Tour_Write_Service::delete_stops( array_diff( $stops_of_day, $stop_ids ) );
                $this->check_number_of_stops( $tour_id );

                return array( 'revision' => $new_revision, 'stops' => $stop_ids );
            }
        );
        if ( ! is_wp_error( $result ) ) {
            $mentions->send();
        }

        return $result;
    }

    public function create_day( $tour_id, $day, $revision = null ) {
        return Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $day ) {
                $old_days = $this->days( $tour_id );
                if ( count( $old_days ) >= Community_Tour_Tour_Limits::DAYS ) {
                    Community_Tour_Tour_Write_Service::fail( 'too_many_days', __( 'This tour already has 100 days, which is the limit.', 'community-tour' ), 413 );
                }
                $position = (int) ( $day['day_number'] ?? 0 );
                $day_id = $this->save_day( $tour_id, $day, count( $old_days ) + 1, null, array(), $this->payload->used_media( $old_days, $this->stops( $tour_id ) ), new Community_Tour_Tour_Mention_Queue() );
                Community_Tour_Tour_Write_Service::renumber( 'ct_tour_days', $tour_id, $day_id, $position > 0 ? $position : null );

                return array( 'revision' => $new_revision, 'day_id' => $day_id );
            }
        );
    }

    public function update_day( $tour_id, $day_id, $day, $revision = null ) {
        return Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $day_id, $day ) {
                $old_day = $this->day( $tour_id, $day_id );
                $old_stops = $this->stops( $tour_id );
                $used_media = $this->payload->used_media( $this->days( $tour_id ), $old_stops );
                $this->save_day( $tour_id, $day, (int) $old_day['day_number'], $old_day, $old_stops, $used_media, new Community_Tour_Tour_Mention_Queue() );
                if ( isset( $day['day_number'] ) ) {
                    Community_Tour_Tour_Write_Service::renumber( 'ct_tour_days', $tour_id, $day_id, (int) $day['day_number'] );
                }

                return array( 'revision' => $new_revision );
            }
        );
    }

    public function create_stop( $tour_id, $day_id, $stop, $revision = null ) {
        $mentions = new Community_Tour_Tour_Mention_Queue();
        $result = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $day_id, $stop, $mentions ) {
                $day = $this->day( $tour_id, $day_id );
                $old_stops = $this->stops( $tour_id );
                $count = count( array_filter( $old_stops, static fn( $old ) => (int) $old['day_id'] === $day_id ) );
                unset( $stop['id'] );
                $stop_id = $this->save_stop( $tour_id, $day_id, $stop, (int) $day['day_number'], $count + 1, null, $this->payload->used_media( $this->days( $tour_id ), $old_stops ), $mentions );
                $position = (int) ( $stop['sort_order'] ?? 0 );
                Community_Tour_Tour_Write_Service::renumber( 'ct_tour_stops', $day_id, $stop_id, $position > 0 ? $position : null );
                $this->check_number_of_stops( $tour_id );

                return array( 'revision' => $new_revision, 'id' => $stop_id );
            }
        );
        if ( ! is_wp_error( $result ) ) {
            $mentions->send();
        }

        return $result;
    }

    /**
     * @param array $stop What to change. day_id moves the stop to another day, sort_order to another
     *                    position, and append_media, append_documents and append_content_sections add
     *                    to what is stored.
     */
    public function update_stop( $tour_id, $stop_id, $stop, $revision = null ) {
        $mentions = new Community_Tour_Tour_Mention_Queue();
        $result = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $stop_id, $stop, $mentions ) {
                $old_stops = $this->stops( $tour_id );
                $old_stop = $old_stops[ $stop_id ] ?? null;
                if ( ! $old_stop ) {
                    Community_Tour_Tour_Write_Service::fail( 'invalid_stop', __( 'This stop no longer exists, so nothing was saved.', 'community-tour' ), 404 );
                }
                $lists = array(
                    'media'            => __( 'Photos and videos', 'community-tour' ),
                    'documents'        => __( 'Documents', 'community-tour' ),
                    'content_sections' => __( 'Additional information', 'community-tour' ),
                );
                foreach ( $lists as $list => $label ) {
                    if ( isset( $stop[ "append_{$list}" ] ) ) {
                        $stop[ $list ] = array_merge(
                            Community_Tour_Stop_Payload_Service::read_list( $stop[ $list ] ?? $old_stop[ $list ], PHP_INT_MAX, $label ),
                            Community_Tour_Stop_Payload_Service::read_list( $stop[ "append_{$list}" ], PHP_INT_MAX, $label )
                        );
                    }
                }

                $old_day_id = (int) $old_stop['day_id'];
                $day_id = (int) ( $stop['day_id'] ?? $old_day_id );
                $day = $this->day( $tour_id, $day_id );
                $moved = $day_id !== $old_day_id;
                $this->save_stop( $tour_id, $day_id, $stop, (int) $day['day_number'], (int) $old_stop['sort_order'], $old_stop, $this->payload->used_media( $this->days( $tour_id ), $old_stops ), $mentions );
                if ( isset( $stop['transit_to_next'] ) && self::transport_mode( $stop['transit_to_next'] ) !== self::transport_mode( $old_stop['transit_to_next'] ) ) {
                    $this->forget_calculated_routes( $stop_id, false );
                }
                if ( $moved || isset( $stop['sort_order'] ) ) {
                    Community_Tour_Tour_Write_Service::renumber( 'ct_tour_stops', $day_id, $stop_id, isset( $stop['sort_order'] ) ? (int) $stop['sort_order'] : null );
                }
                if ( $moved ) {
                    Community_Tour_Tour_Write_Service::renumber( 'ct_tour_stops', $old_day_id );
                    $this->check_number_of_stops( $tour_id );
                }

                return array( 'revision' => $new_revision );
            }
        );
        if ( ! is_wp_error( $result ) ) {
            $mentions->send();
        }

        return $result;
    }

    /**
     * Deletes all of the given days, with their stops, and stops, or none of them.
     */
    public function delete( $tour_id, $day_ids, $stop_ids, $revision = null ) {
        return Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $day_ids, $stop_ids ) {
                $days = $this->days( $tour_id );
                $stops = $this->stops( $tour_id );
                if ( array_diff( $day_ids, array_keys( $days ) ) || array_diff( $stop_ids, array_keys( $stops ) ) ) {
                    Community_Tour_Tour_Write_Service::fail( 'not_found', __( 'Some of these days or stops are not part of this tour any more, so nothing was deleted. Please reload the page.', 'community-tour' ), 404 );
                }
                Community_Tour_Tour_Write_Service::delete_stops( $stop_ids );
                Community_Tour_Tour_Write_Service::delete_days( $day_ids );
                Community_Tour_Tour_Write_Service::renumber( 'ct_tour_days', $tour_id );
                $changed_days = array_unique( array_map( static fn( $stop_id ) => (int) $stops[ $stop_id ]['day_id'], $stop_ids ) );
                foreach ( array_diff( $changed_days, $day_ids ) as $day_id ) {
                    Community_Tour_Tour_Write_Service::renumber( 'ct_tour_stops', $day_id );
                }

                return array( 'revision' => $new_revision );
            }
        );
    }

    /**
     * An editor that could not load the itinerary sees an empty one. Saving that, or saving it with
     * a day added, would delete everything.
     */
    private function refuse_to_empty( $days, $old_days, $old_stops ) {
        $keeps = static fn( $items, $old ) => (bool) array_filter( $items, static fn( $item ) => is_array( $item ) && isset( $old[ self::known_id( $item ) ] ) );
        $sent_stops = array_merge( array(), ...array_map( static fn( $day ) => array_values( $day['stops'] ?? array() ), array_values( $days ) ) );
        $all_stops_sent = ! array_filter( $days, static fn( $day ) => ! isset( $day['stops'] ) );
        $placed_stops = array_filter( $old_stops, static fn( $stop ) => isset( $old_days[ $stop['day_id'] ] ) );
        if ( ( $old_days && ! $keeps( $days, $old_days ) ) || ( $placed_stops && $all_stops_sent && ! $keeps( $sent_stops, $placed_stops ) ) ) {
            Community_Tour_Tour_Write_Service::fail(
                'itinerary_would_be_emptied',
                /* translators: 1: number of days, 2: number of stops */
                sprintf( __( 'This would delete everything saved in this itinerary (%1$d days and %2$d stops), so nothing was saved. If your screen shows an empty itinerary, please reload the page.', 'community-tour' ), count( $old_days ), count( $placed_stops ) ),
                409
            );
        }
    }

    private function save_day( $tour_id, $day, $number, $old_day, $old_stops, $used_media, $mentions ) {
        $columns = $this->payload->day_columns( $day );
        $cover = $this->is_inherited_cover( $day, $old_day, $old_stops ) ? null : $this->payload->cover( $day, $old_day['image_url'] ?? '', $used_media, $tour_id );
        if ( null !== $cover ) {
            $columns['image_url'] = $cover;
        }
        $columns['day_number'] = $number;
        $title = $columns['title'] ?? $old_day['title'] ?? '';
        $subject = '' !== $title
            /* translators: 1: number of the day, 2: its title */
            ? sprintf( __( 'Day %1$s, “%2$s”', 'community-tour' ), $number, mb_substr( $title, 0, 80 ) )
            /* translators: %s: number of the day */
            : sprintf( __( 'Day %s', 'community-tour' ), $number );

        if ( $old_day ) {
            $day_id = (int) $old_day['id'];
            $this->update_changed( 'ct_tour_days', $old_day, $columns, $subject );
        } else {
            $day_id = Community_Tour_Tour_Write_Service::insert( 'ct_tour_days', array_merge( self::NEW_DAY, $columns, array( 'tour_id' => $tour_id ) ), $subject );
        }
        /* translators: %d: number of the day */
        $mentions->add_tour_text( $tour_id, $old_day ?? array(), array( 'description' => $columns['description'] ?? $old_day['description'] ?? '' ), sprintf( __( 'day %d description', 'community-tour' ), $number ) );

        return $day_id;
    }

    /**
     * A day without a cover is shown with that of its first stop. Clients send that image back, and
     * it must not become a cover of the day.
     */
    private function is_inherited_cover( $day, $old_day, $old_stops ) {
        if ( ! $old_day || '' !== (string) $old_day['image_url'] || empty( $day['image_url'] ) ) {
            return false;
        }
        foreach ( $old_stops as $stop ) {
            if ( $stop['day_id'] === $old_day['id'] && '' !== (string) $stop['image_url'] ) {
                return $this->payload->stored_address( $stop['image_url'] ) === $this->payload->stored_address( $day['image_url'] );
            }
        }

        return false;
    }

    /**
     * @return int[] The ids of the stops, in the order in which they were sent.
     */
    private function save_stops( $tour_id, $day_id, $stops, $day_number, $old_stops, $used_media, $mentions ) {
        Community_Tour_Stop_Payload_Service::limit(
            $stops,
            Community_Tour_Tour_Limits::STOPS_PER_DAY,
            /* translators: %s: number of the day */
            sprintf( __( 'Stops of day %s', 'community-tour' ), $day_number )
        );
        $ids = array();
        foreach ( array_values( $stops ) as $index => $stop ) {
            if ( ! is_array( $stop ) ) {
                Community_Tour_Tour_Write_Service::fail( 'invalid_stop', sprintf(
                    /* translators: 1: position of the stop in its day, 2: number of the day */
                    __( 'Stop %1$d of day %2$d could not be read, so nothing was saved.', 'community-tour' ),
                    $index + 1,
                    $day_number
                ), 400 );
            }
            $id = self::known_id( $stop );
            $ids[] = $this->save_stop( $tour_id, $day_id, $stop, $day_number, $index + 1, in_array( $id, $ids, true ) ? null : ( $old_stops[ $id ] ?? null ), $used_media, $mentions );
        }

        return $ids;
    }

    private function save_stop( $tour_id, $day_id, $stop, $day_number, $position, $old_stop, $used_media, $mentions ) {
        $columns = $this->payload->stop_columns( $stop );
        $cover = $this->payload->cover( $stop, $old_stop['image_url'] ?? '', $used_media, $tour_id );
        if ( null !== $cover ) {
            $columns['image_url'] = $cover;
        }
        if ( array_key_exists( 'media', $stop ) ) {
            $columns['media'] = $this->payload->media( $stop['media'], $used_media, $tour_id, count( (array) json_decode( $old_stop['media'] ?? '', true ) ) );
        }
        $columns['day_id'] = $day_id;
        $columns['sort_order'] = $position;
        $title = $columns['title'] ?? $old_stop['title'] ?? '';
        $subject = '' !== $title
            /* translators: 1: number of the day, 2: title of the stop */
            ? sprintf( __( 'Day %1$s, stop “%2$s”', 'community-tour' ), $day_number, mb_substr( $title, 0, 80 ) )
            /* translators: 1: number of the day, 2: position of the stop in it */
            : sprintf( __( 'Day %1$s, stop %2$s', 'community-tour' ), $day_number, $position );

        if ( $old_stop ) {
            $stop_id = (int) $old_stop['id'];
            $changed = $this->update_changed( 'ct_tour_stops', $old_stop, $columns, $subject );
            if ( isset( $changed['latitude'] ) || isset( $changed['longitude'] ) ) {
                $this->forget_calculated_routes( $stop_id, true );
            }
        } else {
            if ( ! isset( $columns['latitude'], $columns['longitude'] ) ) {
                Community_Tour_Tour_Write_Service::fail(
                    'missing_coordinates',
                    /* translators: %s: name of the stop, for example "Day 2, stop 3" */
                    sprintf( __( '%s: there is no position on the map, so nothing was saved. Please place it on the map and save again.', 'community-tour' ), $subject ),
                    400
                );
            }
            $stop_id = Community_Tour_Tour_Write_Service::insert( 'ct_tour_stops', array_merge( self::NEW_STOP, $columns, array( 'tour_id' => $tour_id ) ), $subject );
        }
        $mentions->add_stop( $tour_id, $stop_id, $old_stop ?? array(), $columns + ( $old_stop ?? self::NEW_STOP ) );

        return $stop_id;
    }

    /**
     * A calculated line no longer fits once one of its ends has moved. Lines that somebody drew or
     * uploaded are kept.
     */
    private function forget_calculated_routes( $stop_id, $include_arriving ) {
        global $wpdb;
        $legs = $include_arriving ? 'origin_stop_id = %1$d OR destination_stop_id = %1$d' : 'origin_stop_id = %1$d';
        Community_Tour_Tour_Write_Service::query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the placeholders are in the interpolated clause
            $wpdb->prepare( "DELETE FROM {$wpdb->prefix}ct_route_legs WHERE ({$legs}) AND mode NOT IN ('custom_draw', 'file_import')", $stop_id ),
            __( 'Itinerary', 'community-tour' )
        );
    }

    private static function transport_mode( $transport ) {
        return Community_Tour_Stop_Payload_Service::read_list( $transport, PHP_INT_MAX, __( 'Transport details', 'community-tour' ) )['mode'] ?? '';
    }

    private function update_changed( $table, $old_row, $columns, $subject ) {
        $changed = array_filter(
            $columns,
            static fn( $value, $column ) => (string) $value !== (string) $old_row[ $column ],
            ARRAY_FILTER_USE_BOTH
        );
        if ( $changed ) {
            Community_Tour_Tour_Write_Service::update( $table, (int) $old_row['id'], $changed, $subject );
        }

        return $changed;
    }

    private function check_number_of_stops( $tour_id ) {
        global $wpdb;
        $counts = Community_Tour_Tour_Write_Service::select(
            $wpdb->prepare( "SELECT COUNT(*) AS stops FROM {$wpdb->prefix}ct_tour_stops WHERE tour_id = %d GROUP BY day_id", $tour_id )
        );
        $counts = array_map( 'intval', array_column( $counts, 'stops' ) );
        if ( array_sum( $counts ) > Community_Tour_Tour_Limits::STOPS || max( array( 0, ...$counts ) ) > Community_Tour_Tour_Limits::STOPS_PER_DAY ) {
            Community_Tour_Tour_Write_Service::fail( 'too_many_stops', __( 'A tour can have 1,000 stops, and up to 200 on one day. This would be more, so nothing was saved.', 'community-tour' ), 413 );
        }
    }

    /**
     * @return array<int, array> Rows by id, in the order in which they are shown.
     */
    private function days( $tour_id ) {
        global $wpdb;

        return array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tour_days WHERE tour_id = %d ORDER BY day_number, id", $tour_id ) ), null, 'id' );
    }

    /**
     * @return array<int, array> Rows by id, in the order in which they are shown within a day.
     */
    private function stops( $tour_id ) {
        global $wpdb;

        return array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tour_stops WHERE tour_id = %d ORDER BY sort_order, id", $tour_id ) ), null, 'id' );
    }

    private function day( $tour_id, $day_id ) {
        $day = $this->days( $tour_id )[ $day_id ] ?? null;
        if ( ! $day ) {
            Community_Tour_Tour_Write_Service::fail( 'invalid_day', __( 'This day is not part of the tour any more, so nothing was saved.', 'community-tour' ), 404 );
        }

        return $day;
    }

    /**
     * New days and stops may carry a temporary id such as 'draft_stop_1712', which is not a number.
     */
    private static function known_id( $item ) {
        return is_numeric( $item['id'] ?? null ) ? (int) $item['id'] : 0;
    }
}
