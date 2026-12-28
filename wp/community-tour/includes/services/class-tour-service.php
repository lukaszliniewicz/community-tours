<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'class-mention-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-notification-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-tour-mention-queue.php';
require_once plugin_dir_path( __FILE__ ) . 'class-tour-write-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-upload-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-access-policy-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-media-usage-service.php';
require_once plugin_dir_path( __FILE__ ) . 'class-media-storage.php';
require_once plugin_dir_path( __FILE__ ) . 'class-docs-service.php';

class Community_Tour_Tour_Service {
    /** The settings that decide who may see a tour and take part in it. */
    private const ACCESS_VALUES = array(
        'visibility'       => array( 'public', 'public_no_stories', 'logged_in', 'bp_group', 'participants_only' ),
        'participant_mode' => array( 'select_users', 'entire_group' ),
        'interaction_mode' => array( 'participants_only', 'logged_in' ),
    );

    private $mention_service = null;

    private function get_mention_service() {
        if ( ! $this->mention_service ) {
            $this->mention_service = new Community_Tour_Mention_Service();
        }
        return $this->mention_service;
    }

    private function get_stop_mentions( $description, $media = array(), $content_sections = array() ) {
        return $this->get_mention_service()->get_stop_mentions( $description, $media, $content_sections );
    }

    private function get_docs_page_url() {
        if ( class_exists( 'Community_Tour_Docs_Service' ) ) {
            $docs_service = new Community_Tour_Docs_Service();
            return $docs_service->get_docs_page_url();
        }

        return home_url( '/' . self::get_base_slug() . '/help/' );
    }

    private static function get_base_slug() {
        return sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) ) ?: 'tour';
    }

    public static function get_tour_url( $tour ) {
        return home_url( '/' . self::get_base_slug() . '/' . ( ! empty( $tour['slug'] ) ? $tour['slug'] : $tour['id'] ) . '/' );
    }

    private function get_unique_tour_slug( $slug, $tour_id = 0 ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'ct_tours';
        $slug = sanitize_title( $slug );
        if ( empty( $slug ) ) {
            $slug = 'tour';
        }

        $reserved_slugs = array( class_exists( 'Community_Tour_Docs_Service' ) ? Community_Tour_Docs_Service::get_help_slug() : 'help' );
        $original_slug  = $slug;
        $count          = 1;
        while (
            in_array( $slug, $reserved_slugs, true ) ||
            $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table_name WHERE slug = %s AND id != %d", $slug, (int) $tour_id ) )
        ) {
            $slug = $original_slug . '-' . $count;
            $count++;
        }

        return $slug;
    }

    public function get_all_tours() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'ct_tours';
        $results = $wpdb->get_results( "SELECT * FROM $table_name ORDER BY created_at DESC", ARRAY_A );
        $docs_page_url = $this->get_docs_page_url();

        foreach ($results as &$row) {
            $row['custom_fields'] = json_decode($row['custom_fields'], true) ?: array();
            $row['stop_type_labels'] = json_decode($row['stop_type_labels'], true) ?: array();
            $row['documents'] = json_decode($row['documents'], true) ?: array();
            $row['content_sections'] = json_decode($row['content_sections'], true) ?: array();
            $row['map_provider_config'] = ! empty( $row['map_provider_config'] )
                ? ( json_decode( $row['map_provider_config'], true ) ?: null )
                : null;
            $row['bp_integration'] = isset($row['bp_integration']) ? (int) $row['bp_integration'] : 0;
            $row['bp_activity_enabled'] = isset($row['bp_activity_enabled']) ? (int) $row['bp_activity_enabled'] : 1;
            $row['bp_activity_main_feed_override'] = isset($row['bp_activity_main_feed_override']) ? (int) $row['bp_activity_main_feed_override'] : 0;
            $row['bp_group_id'] = isset($row['bp_group_id']) ? (int) $row['bp_group_id'] : 0;

            $row['url'] = self::get_tour_url( $row );
            $row['docs_url'] = add_query_arg( 'tour', (int) $row['id'], $docs_page_url );
        }
        return $results;
    }

    /**
     * Return one bounded page of tours in which a user participates or may edit.
     *
     * The legacy controller loaded and decoded every tour before checking access.
     * Keep the access predicates in SQL and select only the directory fields this
     * endpoint returns. BuddyPress membership is joined only when its canonical
     * table names are available and pass a strict identifier check.
     */
    public function get_user_tours_page( $user_id, $page = 1, $per_page = 100, $include_all = false ) {
        global $wpdb;

        $user_id  = absint( $user_id );
        $page      = max( 1, min( 100, (int) $page ) );
        $per_page  = max( 1, min( 100, (int) $per_page ) );
        $offset    = ( $page - 1 ) * $per_page;
        $table     = $wpdb->prefix . 'ct_tours';
        $select_bp = 'NULL AS bp_group_slug';
        $joins     = '';
        $where     = array();
        $args      = array();
        $members_table = '';

        if ( function_exists( 'buddypress' ) ) {
            $bp = buddypress();
            $members_candidate = isset( $bp->groups->table_name_members )
                ? (string) $bp->groups->table_name_members
                : '';
            $groups_table = isset( $bp->groups->table_name )
                ? (string) $bp->groups->table_name
                : '';

            if ( preg_match( '/^[A-Za-z0-9_]+$/', $members_candidate ) ) {
                $members_table = $members_candidate;
            }
            if ( preg_match( '/^[A-Za-z0-9_]+$/', $groups_table ) ) {
                $joins     = "LEFT JOIN {$groups_table} bg ON bg.id = t.bp_group_id";
                $select_bp = 'bg.slug AS bp_group_slug';
            }
        }

        if ( $include_all ) {
            $where[] = '1 = 1';
        } elseif ( $user_id > 0 ) {
            $where[] = "FIND_IN_SET(%d, REPLACE(COALESCE(t.allowed_editors, ''), ' ', '')) > 0";
            $args[]  = $user_id;
            $where[] = "FIND_IN_SET(%d, REPLACE(COALESCE(t.allowed_participants, ''), ' ', '')) > 0";
            $args[]  = $user_id;

            if ( '' !== $members_table ) {
                $where[] = "(t.bp_integration = 1 AND t.bp_group_id > 0 AND EXISTS (
                    SELECT 1
                    FROM {$members_table} gm
                    WHERE gm.group_id = t.bp_group_id
                      AND gm.user_id = %d
                      AND gm.is_confirmed = 1
                      AND gm.is_banned = 0
                      AND (gm.is_admin = 1 OR t.participant_mode = 'entire_group')
                ))";
                $args[] = $user_id;
            }
        } else {
            $where[] = '1 = 0';
        }

        $args[] = $per_page + 1;
        $args[] = $offset;
        $query  = "SELECT
                t.id, t.name, t.slug, t.year, t.description,
                t.bp_integration, t.bp_group_id, {$select_bp}
            FROM {$table} t
            {$joins}
            WHERE (" . implode( ' OR ', $where ) . ")
            ORDER BY t.created_at DESC, t.id DESC
            LIMIT %d OFFSET %d";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed clauses and checked table names, prepared here
        $rows = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
        $has_more = count( $rows ) > $per_page;
        $rows = array_slice( $rows, 0, $per_page );

        foreach ( $rows as &$row ) {
            $row['id']             = (int) $row['id'];
            $row['bp_integration'] = isset( $row['bp_integration'] ) ? (int) $row['bp_integration'] : 0;
            $row['bp_group_id']    = isset( $row['bp_group_id'] ) ? (int) $row['bp_group_id'] : 0;
            $row['url']            = self::get_tour_url( $row );
        }
        unset( $row );

        return array(
            'tours'    => $rows,
            'has_more' => $has_more,
        );
    }

    public function get_tour_itinerary( $tour_id ) {
        global $wpdb;
        $days_table = $wpdb->prefix . 'ct_tour_days';
        $stops_table = $wpdb->prefix . 'ct_tour_stops';
        
        try {
            $days_results = Community_Tour_Tour_Write_Service::select( $wpdb->prepare(
                "SELECT * FROM $days_table WHERE tour_id = %d ORDER BY day_number ASC, id ASC LIMIT %d",
                $tour_id,
                Community_Tour_Tour_Limits::DAYS + 1
            ) );
            $stops_results = Community_Tour_Tour_Write_Service::select( $wpdb->prepare(
                "SELECT * FROM $stops_table WHERE tour_id = %d ORDER BY sort_order ASC, id ASC LIMIT %d",
                $tour_id,
                Community_Tour_Tour_Limits::STOPS + 1
            ) );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return new WP_Error( 'itinerary_unavailable', __( 'The itinerary could not be loaded. Please try again in a few minutes.', 'community-tour' ), array( 'status' => 503 ) );
        }
        if ( count( $days_results ) > Community_Tour_Tour_Limits::DAYS || count( $stops_results ) > Community_Tour_Tour_Limits::STOPS ) {
            return new WP_Error(
                'legacy_itinerary_too_large',
                __( 'This itinerary exceeds the supported read limit and must be reduced by an administrator.', 'community-tour' ),
                array( 'status' => 413 )
            );
        }

        $days = array();
        foreach ( $days_results as $day_row ) {
            $day_id = (int) $day_row['id'];
            $day = array(
                'id'          => $day_id,
                'day_number'  => (int) $day_row['day_number'],
                'date_string' => $day_row['date_string'],
                'actual_date' => isset($day_row['actual_date']) ? $day_row['actual_date'] : '',
                'title'       => $day_row['title'],
                'description' => $day_row['description'],
                'image_url'   => $day_row['image_url'],
                'color'       => isset($day_row['bg_color']) ? $day_row['bg_color'] : 'bg-blue-500',
                'text'        => isset($day_row['text_color']) ? $day_row['text_color'] : 'text-blue-500',
                'stops'       => array()
            );
            $days[$day_id] = $day;
        }

        foreach ( $stops_results as $row ) {
            $day_id = (int) $row['day_id'];
            $media = !empty($row['media']) ? json_decode($row['media'], true) : array();
            if ( ! is_array( $media ) ) {
                $media = array();
            }
            $content_sections = !empty($row['content_sections']) ? json_decode($row['content_sections'], true) : array();
            if ( ! is_array( $content_sections ) ) {
                $content_sections = array();
            }

            $stop = array(
                'id'          => (int) $row['id'],
                'day_id'      => $day_id,
                'sort_order'  => (int) $row['sort_order'],
                'start_time'  => isset($row['start_time']) ? $row['start_time'] : '',
                'end_time'    => isset($row['end_time']) ? $row['end_time'] : '',
                'time_string' => $row['time_string'],
                'title'       => $row['title'],
                'location'    => $row['location_name'],
                'coords'      => array( (float) $row['latitude'], (float) $row['longitude'] ),
                'color'       => isset($days[$day_id]['color']) ? $days[$day_id]['color'] : $row['bg_color'],
                'text'        => isset($days[$day_id]['text']) ? $days[$day_id]['text'] : $row['text_color'],
                'type'        => isset($row['stop_type']) && !empty($row['stop_type']) ? $row['stop_type'] : 'landmark',
                'transit_to_next' => !empty($row['transit_to_next']) ? json_decode($row['transit_to_next'], true) : array(),
                'custom_data' => json_decode($row['custom_data'], true) ?: array(),
                'desc'        => $row['description'],
                'mentions'    => $this->get_stop_mentions( $row['description'], $media, $content_sections ),
                'image'       => $row['image_url'],
                'media'       => $media,
                'documents'   => !empty($row['documents']) ? json_decode($row['documents'], true) : array(),
                'content_sections' => $content_sections,
                'gmaps'       => $row['gmaps_link'],
                'wiki'        => $row['wiki_link'],
                'website'     => $row['website_link'],
            );

            if ( isset( $days[$day_id] ) ) {
                $days[$day_id]['stops'][] = $stop;
                
                // Fallback logic: If a Day lacks an image_url, grab the image_url of its first Stop
                if ( empty( $days[$day_id]['image_url'] ) && !empty( $stop['image'] ) ) {
                    $days[$day_id]['image_url'] = $stop['image'];
                }
            }
        }

        $day_index = 1;
        foreach ($days as $day_id => &$day) {
            $stop_count = count($day['stops']);
            foreach ($day['stops'] as $s_idx => &$stop) {
                if ($stop_count > 1) {
                    $stop['marker_label'] = $day_index . '.' . ($s_idx + 1); // 1.1, 1.2, etc.
                } else {
                    $stop['marker_label'] = (string) $day_index;
                }
            }
            $day_index++;
        }
        unset($day, $stop);

        return array_values( $days );
    }

    /**
     * @return array|null Only what Community_Tour_Access_Policy_Service needs.
     */
    public function get_access_record( $tour_id ) {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, slug, visibility, bp_integration, bp_group_id, allowed_editors, allowed_participants, participant_mode,
                    interaction_mode, token_links_enabled, token_link_generation_scope, share_token
                FROM {$wpdb->prefix}ct_tours WHERE id = %d",
                $tour_id
            ),
            ARRAY_A
        );
    }

    public function get_tour( $tour_id ) {
        $tour = $this->get_tour_without_route( $tour_id );
        if ( $tour ) {
            $tour['route_legs'] = wp_json_encode( (object) $this->get_route_legs( $tour_id ) );
        }

        return $tour;
    }

    /**
     * @return array The lines between stops, by 'origin_destination' stop ids. They can take megabytes.
     */
    public function get_route_legs( $tour_id ) {
        global $wpdb;
        $legs = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_route_legs WHERE tour_id = %d", $tour_id ), ARRAY_A );
        $route_legs = array();
        foreach ( $legs as $leg ) {
            $geom = $leg['geometry'];
            if ( !empty($geom) && in_array($leg['mode'], array('custom_draw', 'file_import', 'osm_rail')) ) {
                $decoded = json_decode($geom, true);
                if (json_last_error() === JSON_ERROR_NONE) $geom = $decoded;
            }
            $route_legs[ $leg['origin_stop_id'] . '_' . $leg['destination_stop_id'] ] = array(
                'mode'     => $leg['mode'],
                'distance' => $leg['distance'],
                'geometry' => $geom
            );
        }

        return $route_legs;
    }

    /**
     * The tour with everything but its route lines.
     */
    public function get_tour_without_route( $tour_id ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'ct_tours';
        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table_name WHERE id = %d", $tour_id ), ARRAY_A );
        
        if ( $tour ) {
            $tour['revision'] = (int) ( $tour['revision'] ?? 0 );
            $tour['custom_fields'] = json_decode($tour['custom_fields'], true) ?: array();
            $tour['stop_type_labels'] = json_decode($tour['stop_type_labels'], true) ?: array();
            $tour['documents'] = json_decode($tour['documents'], true) ?: array();
            $tour['content_sections'] = json_decode($tour['content_sections'], true) ?: array();
            $tour['map_provider_config'] = ! empty( $tour['map_provider_config'] )
                ? ( json_decode( $tour['map_provider_config'], true ) ?: null )
                : null;
            $tour['bp_integration'] = isset($tour['bp_integration']) ? (int) $tour['bp_integration'] : 0;
            $tour['bp_activity_enabled'] = isset($tour['bp_activity_enabled']) ? (int) $tour['bp_activity_enabled'] : 1;
            $tour['bp_activity_main_feed_override'] = isset($tour['bp_activity_main_feed_override']) ? (int) $tour['bp_activity_main_feed_override'] : 0;
            $tour['bp_group_id'] = isset($tour['bp_group_id']) ? (int) $tour['bp_group_id'] : 0;
            $tour['token_links_enabled'] = isset($tour['token_links_enabled']) ? (int) $tour['token_links_enabled'] : 1;
            $tour['token_link_generation_scope'] = !empty($tour['token_link_generation_scope']) ? $tour['token_link_generation_scope'] : 'admins';
            $tour['timezone'] = !empty($tour['timezone']) ? $tour['timezone'] : 'UTC';
            $tour['focus_current_stop_default'] = isset($tour['focus_current_stop_default']) ? (int) $tour['focus_current_stop_default'] : 0;
            $tour['default_items_view'] = isset($tour['default_items_view']) ? $tour['default_items_view'] : 'all';

            unset( $tour['route_legs'] );

            $tour['allowed_editors'] = isset($tour['allowed_editors']) ? $tour['allowed_editors'] : '';
            $tour['allowed_participants'] = isset($tour['allowed_participants']) ? $tour['allowed_participants'] : '';

            $tour['url'] = self::get_tour_url( $tour );
            $tour['docs_url'] = add_query_arg( 'tour', (int) $tour['id'], $this->get_docs_page_url() );
        }
        return $tour;
    }

    /**
     * @param array $data Columns from Community_Tour_Tour_Payload_Service::prepare_tour_data().
     * @return int|WP_Error The id of the new tour.
     */
    public function create_tour( $data ) {
        unset( $data['route_legs'] );
        $data['slug'] = $this->get_unique_tour_slug( $data['slug'] ?: $data['name'] );
        $data['share_token'] = wp_generate_password( 24, false );
        try {
            $this->check_access_values( $data, array() );
            $tour_id = Community_Tour_Tour_Write_Service::insert( 'ct_tours', $data, __( 'Tour', 'community-tour' ) );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return $exception->error;
        }

        $mentions = new Community_Tour_Tour_Mention_Queue();
        $mentions->add_tour_text( $tour_id, array(), $data, __( 'tour details', 'community-tour' ) );
        $mentions->send();

        return $tour_id;
    }

    /**
     * @param array    $data     The columns to change.
     * @param int|null $revision The revision the change is based on, if the client knows it.
     * @return array|WP_Error The new revision.
     */
    public function update_tour( $tour_id, $data, $revision = null ) {
        $mentions = new Community_Tour_Tour_Mention_Queue();
        $activity_changed = false;
        $result = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            $revision,
            function( $new_revision ) use ( $tour_id, $data, $mentions, &$activity_changed ) {
                global $wpdb;
                $old_tour = Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = %d", $tour_id ) )[0];
                $this->check_access_values( $data, $old_tour );
                if ( '' === ( $data['name'] ?? $old_tour['name'] ) ) {
                    Community_Tour_Tour_Write_Service::fail( 'missing_name', __( 'The tour needs a name, so nothing was saved.', 'community-tour' ), 400 );
                }
                if ( isset( $data['slug'] ) ) {
                    $data['slug'] = $this->get_unique_tour_slug( $data['slug'] ?: ( $data['name'] ?? $old_tour['name'] ), $tour_id );
                }
                if ( ! empty( $data['regenerate_token'] ) ) {
                    $data['share_token'] = wp_generate_password( 24, false );
                }
                Community_Tour_Tour_Write_Service::save_route_legs( $tour_id, json_decode( $data['route_legs'] ?? '{}', true ) );
                unset( $data['regenerate_token'], $data['route_legs'] );
                if ( $data ) {
                    Community_Tour_Tour_Write_Service::update( 'ct_tours', $tour_id, $data, __( 'Tour', 'community-tour' ) );
                }

                $mentions->add_tour_text( $tour_id, $old_tour, array_merge( $old_tour, $data ), __( 'tour details', 'community-tour' ) );
                foreach ( array( 'visibility', 'bp_activity_enabled', 'bp_activity_main_feed_override', 'bp_group_id' ) as $field ) {
                    $activity_changed = $activity_changed || ( isset( $data[ $field ] ) && (string) $data[ $field ] !== (string) $old_tour[ $field ] );
                }

                return array( 'revision' => $new_revision );
            }
        );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $mentions->send();
        if ( $activity_changed && class_exists( 'Community_Tour_BuddyPress' ) ) {
            Community_Tour_BuddyPress::sync_tour_story_activities( $tour_id );
        }

        return $result;
    }

    /**
     * An unknown value would quietly keep people out, or let them in. One that is stored already is
     * left alone, so that such a tour can still be edited.
     */
    private function check_access_values( $data, $old_tour ) {
        foreach ( self::ACCESS_VALUES as $field => $allowed ) {
            if ( isset( $data[ $field ] ) && ! in_array( $data[ $field ], $allowed, true ) && $data[ $field ] !== ( $old_tour[ $field ] ?? null ) ) {
                Community_Tour_Tour_Write_Service::fail(
                    'invalid_' . $field,
                    /* translators: 1: the value sent, 2: name of the setting, 3: list of values */
                    sprintf( __( '"%1$s" is not a valid value for %2$s, so nothing was saved. Allowed values: %3$s.', 'community-tour' ), $data[ $field ], $field, implode( ', ', $allowed ) ),
                    400
                );
            }
        }
    }

    /**
     * Deletes the tour from the database completely or not at all, and only then its files.
     */
    public function delete_tour( $tour_id ) {
        $tour_id = absint( $tour_id );
        $media_rows = array();
        $story_ids = array();
        $announcement_ids = array();
        $deleted = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            null,
            function() use ( $tour_id, &$media_rows, &$story_ids, &$announcement_ids ) {
                global $wpdb;
                $prefix = $wpdb->prefix;
                $story_ids = array_map( 'intval', array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT id FROM {$prefix}ct_stories WHERE tour_id = %d", $tour_id ) ), 'id' ) );
                $announcement_ids = array_map( 'intval', array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT id FROM {$prefix}ct_announcements WHERE tour_id = %d", $tour_id ) ), 'id' ) );
                $media_rows = Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT * FROM {$prefix}ct_media WHERE tour_id = %d", $tour_id ) );
                foreach ( Community_Tour_Media_Usage_Service::find_in_use( $media_rows, $tour_id ) as $media_id => $other_tour_id ) {
                    Community_Tour_Tour_Write_Service::query( $wpdb->prepare( "UPDATE {$prefix}ct_media SET tour_id = %d WHERE id = %d", $other_tour_id, $media_id ), __( 'Tour', 'community-tour' ) );
                    $media_rows = array_filter( $media_rows, static fn( $row ) => (int) $row['id'] !== $media_id );
                }

                foreach ( array( 'ct_story_likes', 'ct_story_notification_jobs' ) as $table ) {
                    Community_Tour_Tour_Write_Service::query( $wpdb->prepare( "DELETE item FROM {$prefix}{$table} item INNER JOIN {$prefix}ct_stories story ON story.id = item.story_id WHERE story.tour_id = %d", $tour_id ), __( 'Tour', 'community-tour' ) );
                }
                Community_Tour_Tour_Write_Service::query( $wpdb->prepare( "DELETE FROM {$prefix}ct_docs WHERE scope = 'tour' AND tour_id = %d", $tour_id ), __( 'Tour', 'community-tour' ) );
                foreach ( array( 'ct_announcements', 'ct_story_reports', 'ct_new_story_email_batches', 'ct_tour_bookmarks', 'ct_upload_reservations', 'ct_route_legs', 'ct_story_batch_drafts', 'ct_media', 'ct_stories', 'ct_tour_stops', 'ct_tour_days' ) as $table ) {
                    Community_Tour_Tour_Write_Service::query( $wpdb->prepare( "DELETE FROM {$prefix}{$table} WHERE tour_id = %d", $tour_id ), __( 'Tour', 'community-tour' ) );
                }
                Community_Tour_Tour_Write_Service::query( $wpdb->prepare( "DELETE FROM {$prefix}ct_tours WHERE id = %d", $tour_id ), __( 'Tour', 'community-tour' ) );
            }
        );
        if ( is_wp_error( $deleted ) ) {
            return $deleted;
        }

        $this->delete_tour_leftovers( $tour_id, $media_rows, $story_ids, $announcement_ids );

        return true;
    }

    /**
     * A file that cannot be deleted is only logged: the tour is gone, and trying again would find
     * nothing to delete.
     */
    private function delete_tour_leftovers( $tour_id, $media_rows, $story_ids, $announcement_ids ) {
        global $wpdb;
        foreach ( array( 'share_token', 'share_places', 'calendar_token' ) as $kind ) {
            delete_metadata( 'user', 0, "ct_{$kind}_{$tour_id}", '', true );
        }
        $notifications = new Community_Tour_Notification_Service();
        foreach ( $announcement_ids as $announcement_id ) {
            $notifications->delete_announcement_notifications( $announcement_id );
        }
        foreach ( $story_ids as $story_id ) {
            $notifications->delete_story_notifications( $story_id );
            if ( class_exists( 'Community_Tour_BuddyPress' ) ) {
                Community_Tour_BuddyPress::delete_story_activity( $story_id );
            }
        }
        foreach ( $media_rows as $row ) {
            $removed = Community_Tour_Media_Storage::delete_row_files( $row );
            if ( is_wp_error( $removed ) ) {
                error_log( sprintf( 'Community Tour: tour %1$d was deleted, but not the file %2$s. %3$s', $tour_id, $row['file_url'], $removed->get_error_message() ) );
            }
        }
        $removed = ( new Community_Tour_Docs_Service() )->delete_tour_media_files( $tour_id );
        if ( is_wp_error( $removed ) ) {
            error_log( sprintf( 'Community Tour: tour %1$d was deleted, but not all files of its help pages. %2$s', $tour_id, $removed->get_error_message() ) );
            return;
        }
        $wpdb->delete( "{$wpdb->prefix}ct_docs_media", array( 'scope' => 'tour', 'tour_id' => $tour_id ) );
    }

    public function get_directory_tours( $page = 1, $per_page = 24, $group_id = 0 ) {
        global $wpdb;
        $tours_table = $wpdb->prefix . 'ct_tours';
        $days_table  = $wpdb->prefix . 'ct_tour_days';
        $stops_table = $wpdb->prefix . 'ct_tour_stops';

        $page = max( 1, (int) $page );
        $per_page = max( 1, min( 50, (int) $per_page ) );
        $tours = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    id, name, slug, year, description, loading_bg_url, route_distance,
                    visibility, bp_integration, bp_group_id, allowed_editors,
                    allowed_participants, participant_mode, interaction_mode,
                    token_links_enabled, token_link_generation_scope, share_token,
                    (SELECT COUNT(id) FROM {$days_table} d WHERE d.tour_id = {$tours_table}.id) AS days_count
                FROM {$tours_table}
                WHERE %d = 0 OR (bp_integration = 1 AND bp_group_id = %d)
                ORDER BY year DESC, created_at DESC, id DESC",
                $group_id,
                $group_id
            ),
            ARRAY_A
        );
        // Who may see a tour is decided before paging, so that every page is full.
        $tours = array_values(
            array_filter(
                $tours,
                static fn( $tour ) => Community_Tour_Access_Policy_Service::resolve_current_user_access( $tour )['can_view']
            )
        );
        $has_more = count( $tours ) > $page * $per_page;
        $tours = array_slice( $tours, ( $page - 1 ) * $per_page, $per_page );

        $docs_page_url = $this->get_docs_page_url();

        $cover_rows_by_tour = array();
        $tour_ids = array_values( array_filter( array_map( 'absint', wp_list_pluck( $tours, 'id' ) ) ) );
        if ( ! empty( $tour_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $tour_ids ), '%d' ) );
            $cover_query = "SELECT tour_id, image_url
                FROM {$stops_table}
                WHERE tour_id IN ({$placeholders}) AND image_url != ''
                ORDER BY sort_order ASC, id ASC
                LIMIT 1000";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed text and placeholders, prepared here
            $cover_rows = $wpdb->get_results( $wpdb->prepare( $cover_query, $tour_ids ), ARRAY_A );
            foreach ( (array) $cover_rows as $cover_row ) {
                $cover_tour_id = (int) $cover_row['tour_id'];
                if ( count( $cover_rows_by_tour[ $cover_tour_id ] ?? array() ) < 8 ) {
                    $cover_rows_by_tour[ $cover_tour_id ][] = (string) $cover_row['image_url'];
                }
            }
        }

        $directory_tours = array();
        foreach ( $tours as $tour ) {
            // Determine Cover Images (up to 4, excluding videos)
            $images = array();
            
            // 1. Try the tour's custom loading background(s) first
            if ( !empty($tour['loading_bg_url']) ) {
                $img_parts = explode(',', $tour['loading_bg_url']);
                foreach ($img_parts as $img) {
                    $img = trim($img);
                    if ( !empty($img) && !preg_match('/\.(mp4|webm|ogg)$/i', $img) && !in_array($img, $images) ) {
                        $images[] = $img;
                        if (count($images) >= 4) break;
                    }
                }
            }

            // 2. Fallback to extracting images from the stops
            if ( count($images) < 4 ) {
                foreach ( (array) ( $cover_rows_by_tour[ (int) $tour['id'] ] ?? array() ) as $stop_image_url ) {
                    $stop_imgs = explode(',', $stop_image_url);
                    foreach ($stop_imgs as $img) {
                        $img = trim($img);
                        if ( !empty($img) && !preg_match('/\.(mp4|webm|ogg)$/i', $img) && !in_array($img, $images) ) {
                            $images[] = $img;
                            if (count($images) >= 4) break 2; // Break out of both loops
                        }
                    }
                }
            }

            // Determine URL slug
            $slug = !empty($tour['slug']) ? $tour['slug'] : $tour['id'];

            $tour['directory_item'] = array(
                'id'          => $tour['id'],
                'name'        => $tour['name'],
                'slug'        => $slug,
                'year'        => $tour['year'],
                'description' => mb_substr( wp_strip_all_tags( (string) $tour['description'] ), 0, 1200 ),
                'images'      => $images,
                'days_count'  => (int) $tour['days_count'],
                'distance'    => (float) $tour['route_distance'],
                'url'         => self::get_tour_url( $tour ),
                'docs_url'    => add_query_arg( 'tour', (int) $tour['id'], $docs_page_url )
            );
            $directory_tours[] = $tour;
        }

        return array(
            'tours'    => $directory_tours,
            'has_more' => $has_more,
        );
    }
}
