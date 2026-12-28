<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';

/**
 * Keeps what people report about stories until an organiser has dealt with it. Deleting the story
 * or keeping it both end a report, and nothing of it is kept afterwards.
 */
class Community_Tour_Story_Report_Service {
    private const MAX_REASON_LENGTH = 1000;
    /** More would tell the organisers nothing new. */
    private const MAX_REPORTS_PER_STORY = 20;
    /**
     * Beyond this the reports of a tour are only listed there, so nobody can flood a mailbox.
     * Visitors have a budget of their own and cannot use up that of the members.
     */
    private const MAX_NOTICES_PER_HOUR = array( 'member' => 10, 'visitor' => 5 );

    /**
     * @param int $user_id 0 for somebody who is not logged in.
     * @return true|WP_Error
     */
    public static function add( $story, $user_id, $reason ) {
        global $wpdb;
        $table = $wpdb->prefix . 'ct_story_reports';
        $reason = is_string( $reason ) ? mb_substr( trim( sanitize_textarea_field( $reason ) ), 0, self::MAX_REASON_LENGTH ) : '';
        if ( '' === $reason ) {
            return new WP_Error( 'missing_reason', __( 'Please say what is wrong, so that the organisers know what to look for.', 'community-tour' ), array( 'status' => 400 ) );
        }

        // Holding the story keeps two reports sent at the same moment apart.
        $wpdb->query( 'START TRANSACTION' );
        $is_there = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_stories WHERE id = %d FOR UPDATE", $story['id'] ) );
        $reports = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, announced FROM {$table} WHERE story_id = %d ORDER BY id", $story['id'] ), ARRAY_A );
        $ids = array_column( $reports, 'id', 'user_id' );
        $report_id = $user_id ? (int) ( $ids[ (int) $user_id ] ?? 0 ) : 0;
        // The organisers find later reports next to the first one, without another message each time.
        $was_announced = (bool) array_filter( array_column( $reports, 'announced' ) );
        $announce = $is_there && ! $was_announced && self::may_announce( $story['tour_id'], $user_id );
        $row = array( 'reason' => $reason, 'announced' => (int) ( $was_announced || $announce ) );

        if ( ! $report_id && count( $reports ) >= self::MAX_REPORTS_PER_STORY ) {
            if ( $user_id && isset( $ids[0] ) ) {
                // The oldest visitor makes room for a member. Many visitors may be one person.
                $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE story_id = %d AND user_id = 0 ORDER BY id LIMIT 1", $story['id'] ) );
            } else {
                $report_id = (int) end( $reports )['id'];
                unset( $row['reason'] );
            }
        }
        $saved = false;
        if ( $is_there && $report_id ) {
            $saved = $wpdb->update( $table, $row, array( 'id' => $report_id ) );
        } elseif ( $is_there ) {
            $saved = $wpdb->insert( $table, $row + array( 'story_id' => (int) $story['id'], 'tour_id' => (int) $story['tour_id'], 'user_id' => (int) $user_id ) );
            $report_id = (int) $wpdb->insert_id;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed statements
        $wpdb->query( false === $saved ? 'ROLLBACK' : 'COMMIT' );
        if ( false === $saved ) {
            return new WP_Error( 'report_not_saved', __( 'Your report could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }

        if ( $announce ) {
            ( new Community_Tour_Notification_Service() )->send_report_notifications( $report_id );
        }
        return true;
    }

    private static function may_announce( $tour_id, $user_id ) {
        $who = $user_id ? 'member' : 'visitor';
        return class_exists( 'Community_Tour_Notification_Service' )
            && ! is_wp_error( community_tour_rate_limit_identity( "story_report_notice_{$who}", 'tour:' . (int) $tour_id, self::MAX_NOTICES_PER_HOUR[ $who ], HOUR_IN_SECONDS ) );
    }

    /** @return object|null The report while it is open. */
    public static function get( $report_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_story_reports WHERE id = %d", $report_id ) );
    }

    /** @return bool Whether the reports about these stories are gone. */
    public static function delete_for_stories( $story_ids ) {
        global $wpdb;
        $ids = implode( ',', wp_parse_id_list( $story_ids ) );
        return '' === $ids || false !== $wpdb->query( "DELETE FROM {$wpdb->prefix}ct_story_reports WHERE story_id IN ({$ids})" );
    }

    /**
     * Adds `user_has_reported` and, for organisers, `reports`. An organiser does not see who
     * reported a story of their own.
     */
    public static function add_to_stories( $stories, $can_edit ) {
        $user_id = get_current_user_id();
        $ids = implode( ',', wp_parse_id_list( array_column( $stories, 'id' ) ) );
        if ( ! $user_id || '' === $ids ) {
            return $stories;
        }

        global $wpdb;
        $reports = array();
        foreach ( (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}ct_story_reports WHERE story_id IN ({$ids}) ORDER BY id", ARRAY_A ) as $report ) {
            $reports[ (int) $report['story_id'] ][] = $report;
        }
        foreach ( $stories as &$story ) {
            $about_story = $reports[ (int) $story['id'] ] ?? array();
            $story['user_has_reported'] = in_array( $user_id, array_map( 'intval', array_column( $about_story, 'user_id' ) ), true );
            if ( $can_edit ) {
                $is_own = (int) $story['user_id'] === $user_id;
                $story['reports'] = array_map( static fn( $report ) => array(
                    'id'          => (int) $report['id'],
                    'author_name' => $is_own ? '' : self::reporter_name( $report['user_id'] ),
                    'reason'      => $report['reason'],
                    'created_at'  => $report['created_at'],
                ), $about_story );
            }
        }
        unset( $story );

        return $stories;
    }

    public static function reporter_name( $user_id ) {
        return (int) $user_id
            ? Community_Tour_Mention_Service::get_public_name( get_userdata( (int) $user_id ) )
            : __( 'A visitor', 'community-tour' );
    }
}
