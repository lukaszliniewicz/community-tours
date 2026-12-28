<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';

/**
 * Persists and drains new-story fanout and delayed email-digest jobs.
 */
class Community_Tour_Story_Notification_Queue {
    private const MAX_RECIPIENTS = 500;
    private const FANOUT_BATCH_SIZE = 25;
    private const MAX_DIGEST_STORIES = 100;
    private const MAX_TRIES = 3;
    private const MAX_RUN_SECONDS = 20;

    private $recipient_service;
    private $delivery_service;

    public function __construct( $recipient_service, $delivery_service ) {
        $this->recipient_service = $recipient_service;
        $this->delivery_service = $delivery_service;
    }

    public function queue_fanout( $story_id, $actor_id, $recipients ) {
        if ( ! $this->fanout_table_exists() ) {
            return false;
        }

        $story_id = absint( $story_id );
        $actor_id = absint( $actor_id );
        $recipients = array_slice(
            array_values( array_unique( array_filter( array_map( 'absint', (array) $recipients ) ) ) ),
            0,
            self::MAX_RECIPIENTS
        );
        $recipients = array_values(
            array_filter(
                $recipients,
                static function( $recipient_id ) use ( $actor_id ) {
                    return (int) $recipient_id !== $actor_id;
                }
            )
        );
        if ( ! $story_id || ! $actor_id || empty( $recipients ) ) {
            return true;
        }

        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$this->fanout_table()}
                    (story_id, actor_id, recipient_ids, cursor_position, available_at, created_at, updated_at)
                VALUES (%d, %d, %s, 0, %s, %s, %s)",
                $story_id,
                $actor_id,
                wp_json_encode( $recipients ),
                $now,
                $now,
                $now
            )
        );
        if ( false === $inserted ) {
            return false;
        }
        $this->schedule_fanout( time() + 10 );
        return true;
    }

    public function process_fanout_jobs() {
        if ( ! $this->fanout_table_exists() ) {
            return;
        }

        global $wpdb;
        $table = $this->fanout_table();
        $now = gmdate( 'Y-m-d H:i:s' );
        $jobs = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                WHERE completed_at IS NULL
                  AND available_at <= %s
                  AND (locked_until IS NULL OR locked_until < %s)
                ORDER BY id ASC
                LIMIT %d",
                $now,
                $now,
                5
            ),
            ARRAY_A
        );
        $started = time();
        foreach ( (array) $jobs as $job ) {
            if ( time() - $started >= self::MAX_RUN_SECONDS || ! $this->claim_fanout_job( $job, $now ) ) {
                continue;
            }
            $this->deliver_fanout_batch( $job, $started );
        }

        $cutoff = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE completed_at IS NOT NULL AND completed_at < %s",
                $cutoff
            )
        );
        $next = $wpdb->get_var(
            "SELECT available_at FROM {$table} WHERE completed_at IS NULL ORDER BY available_at ASC LIMIT 1"
        );
        if ( $next ) {
            $next_timestamp = strtotime( $next . ' UTC' );
            $this->schedule_fanout( $next_timestamp ? $next_timestamp : time() + 30 );
        }
    }

    public function process_due_email_batches() {
        if ( ! $this->email_table_exists() ) {
            return;
        }

        global $wpdb;
        $table = $this->email_table();
        $now = gmdate( 'Y-m-d H:i:s' );
        $batches = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                WHERE sent_at IS NULL AND send_after <= %s
                ORDER BY send_after ASC LIMIT %d",
                $now,
                50
            )
        );
        $started = time();
        foreach ( $batches as $batch ) {
            if ( time() - $started >= self::MAX_RUN_SECONDS ) {
                break;
            }
            $this->process_email_batch( $batch, $now );
        }
        $this->cleanup_email_batches();
        $this->schedule_next_email_batch();
    }

    /**
     * A claim only moves send_after forward, so a run that dies leaves the
     * batch to be tried again. Clearing updated_at stops new stories being
     * added to a batch that may be on its way.
     */
    private function process_email_batch( $batch, $now ) {
        global $wpdb;
        $table = $this->email_table();
        $claimed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET send_after = %s, updated_at = NULL WHERE id = %d AND sent_at IS NULL AND send_after = %s",
                gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
                absint( $batch->id ),
                $batch->send_after
            )
        );
        if ( 1 !== (int) $claimed ) {
            return;
        }

        if ( Community_Tour_Notification_Delivery_Service::used_up( 'story_digest_try', 'batch:' . absint( $batch->id ), self::MAX_TRIES, WEEK_IN_SECONDS ) ) {
            error_log( sprintf( 'Community Tour gave up on story digest %d.', $batch->id ) );
        } else {
            try {
                $sent = Community_Tour_Notification_Delivery_Service::in_user_locale(
                    absint( $batch->recipient_id ),
                    function() use ( $batch ) {
                        return $this->send_email_batch( $batch );
                    }
                );
            } catch ( Throwable $error ) {
                error_log( sprintf( 'Community Tour story digest %d failed: %s', $batch->id, $error->getMessage() ) );
                $sent = false;
            }
            if ( false === $sent ) {
                return;
            }
        }

        $done = gmdate( 'Y-m-d H:i:s' );
        $wpdb->update( $table, array( 'sent_at' => $done, 'updated_at' => $done ), array( 'id' => absint( $batch->id ) ), array( '%s', '%s' ), array( '%d' ) );
    }

    private function claim_fanout_job( $job, $now ) {
        global $wpdb;
        $locked_until = gmdate( 'Y-m-d H:i:s', time() + 5 * MINUTE_IN_SECONDS );
        return 1 === (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$this->fanout_table()}
                SET locked_until = %s, updated_at = %s
                WHERE id = %d
                  AND completed_at IS NULL
                  AND (locked_until IS NULL OR locked_until < %s)",
                $locked_until,
                $now,
                absint( $job['id'] ),
                $now
            )
        );
    }

    private function deliver_fanout_batch( $job, $started ) {
        global $wpdb;
        $job_id = absint( $job['id'] ?? 0 );
        $story_id = absint( $job['story_id'] ?? 0 );
        $actor_id = absint( $job['actor_id'] ?? 0 );
        $cursor = max( 0, (int) ( $job['cursor_position'] ?? 0 ) );
        $recipients = json_decode( (string) ( $job['recipient_ids'] ?? '' ), true );
        $recipients = is_array( $recipients )
            ? array_values( array_unique( array_filter( array_map( 'absint', $recipients ) ) ) )
            : array();
        $context = Community_Tour_Notification_Service::get_story_context( $story_id );
        if ( ! $job_id ) {
            return;
        }
        if ( ! $context || empty( $recipients ) || (int) $context['story']->parent_id > 0 ) {
            $this->complete_invalid_fanout_job( $job_id );
            return;
        }

        // Over the hourly budget the story waits; it is still announced later.
        if (
            0 === $cursor
            && Community_Tour_Notification_Delivery_Service::used_up( 'new_story_notification_fanout_tour', 'tour:' . (int) $context['story']->tour_id, 10, HOUR_IN_SECONDS )
        ) {
            $this->save_fanout_progress( $job_id, 0, time() + 15 * MINUTE_IN_SECONDS, null, false );
            return;
        }

        $end = min( count( $recipients ), $cursor + self::FANOUT_BATCH_SIZE );
        while ( $cursor < $end && time() - $started < self::MAX_RUN_SECONDS ) {
            $recipient_id = $recipients[ $cursor ];
            if (
                ! Community_Tour_Notification_Delivery_Service::used_up( 'story_fanout_try', 'job:' . $job_id . ':' . $cursor, self::MAX_TRIES, WEEK_IN_SECONDS )
                && $this->can_deliver_story( $recipient_id, $actor_id, $story_id, (int) $context['story']->tour_id )
            ) {
                Community_Tour_Notification_Delivery_Service::in_user_locale(
                    $recipient_id,
                    function() use ( $recipient_id, $actor_id, $story_id, $context ) {
                        $this->announce_story( $recipient_id, $actor_id, $story_id, $context );
                    }
                );
            }
            // Saved after each person, so a run that dies repeats nobody else.
            ++$cursor;
            $this->save_fanout_progress(
                $job_id,
                $cursor,
                time() + 10,
                gmdate( 'Y-m-d H:i:s', time() + 5 * MINUTE_IN_SECONDS ),
                $cursor >= count( $recipients )
            );
        }
        $this->save_fanout_progress( $job_id, $cursor, time() + 10, null, $cursor >= count( $recipients ) );
    }

    private function save_fanout_progress( $job_id, $cursor, $available_at, $locked_until, $done ) {
        global $wpdb;
        $wpdb->update(
            $this->fanout_table(),
            array(
                'cursor_position' => $cursor,
                'available_at'    => gmdate( 'Y-m-d H:i:s', $available_at ),
                'locked_until'    => $locked_until,
                'completed_at'    => $done ? gmdate( 'Y-m-d H:i:s' ) : null,
                'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
            ),
            array( 'id' => $job_id ),
            array( '%d', '%s', '%s', '%s', '%s' ),
            array( '%d' )
        );
    }

    private function announce_story( $recipient_id, $actor_id, $story_id, $context ) {
        $actor = get_userdata( $actor_id );
        $actor_name = $actor ? Community_Tour_Mention_Service::get_public_name( $actor ) : __( 'Someone', 'community-tour' );
        $stop_name = $context['stop'] ? $context['stop']->title : __( 'the map', 'community-tour' );
        $tour_id = (int) $context['story']->tour_id;
        $story_link = Community_Tour_Notification_Service::get_story_link( $tour_id, $story_id, $context['story']->stop_id );
        /* translators: %s: name of a person */
        $heading = sprintf( __( '%s added a new tour story', 'community-tour' ), $actor_name );
        $delay_seconds = Community_Tour_Notification_Service::get_new_story_email_delay_minutes() * MINUTE_IN_SECONDS;

        // With a delay the e-mail joins the recipient's next digest.
        if ( $delay_seconds <= 0 || ! $this->queue_email( $recipient_id, $story_id, $tour_id, time() + $delay_seconds ) ) {
            $this->delivery_service->send_email_notification(
                $recipient_id,
                /* translators: %s: name of a tour */
                sprintf( __( 'New story on %s', 'community-tour' ), $context['tour']->name ),
                $heading,
                /* translators: 1: name of a person, 2: name of a stop, 3: name of a tour */
                sprintf( __( '%1$s added a new story at %2$s on %3$s.', 'community-tour' ), $actor_name, $stop_name, $context['tour']->name ),
                $story_link,
                __( 'View New Story', 'community-tour' ),
                wp_strip_all_tags( $context['story']->content ),
                add_query_arg( array( 'notification_settings' => 1 ), Community_Tour_Notification_Service::get_tour_link( $tour_id ) ),
                '',
                Community_Tour_Notification_Service::ACTION_NEW_STORY
            );
        }
        $this->delivery_service->send_push_notification(
            $recipient_id,
            $heading,
            /* translators: 1: name of a person, 2: name of a stop */
            sprintf( __( '%1$s added a story at %2$s.', 'community-tour' ), $actor_name, $stop_name ),
            $story_link
        );
        $this->delivery_service->add_buddypress_notification(
            $recipient_id,
            $story_id,
            $actor_id,
            Community_Tour_Notification_Service::ACTION_NEW_STORY
        );
    }

    private function can_deliver_story( $recipient_id, $actor_id, $story_id, $tour_id ) {
        return (
            (int) $recipient_id !== (int) $actor_id
            && $this->recipient_service->wants_notification(
                $recipient_id,
                Community_Tour_Notification_Service::ACTION_NEW_STORY
            )
            && Community_Tour_Story_Access_Service::can_user_view_story( $recipient_id, $story_id )
            && $this->recipient_service->user_can_view_tour( $recipient_id, $tour_id )
        );
    }

    private function queue_email( $recipient_id, $story_id, $tour_id, $send_after_ts ) {
        $recipient_id = absint( $recipient_id );
        $story_id = absint( $story_id );
        $tour_id = absint( $tour_id );
        $send_after_ts = absint( $send_after_ts );
        if ( ! $recipient_id || ! $story_id || ! $tour_id || ! $send_after_ts || ! $this->email_table_exists() ) {
            return false;
        }

        global $wpdb;
        $table = $this->email_table();
        $now = gmdate( 'Y-m-d H:i:s' );
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, story_ids, send_after FROM {$table}
                WHERE recipient_id = %d AND tour_id = %d
                  AND sent_at IS NULL AND send_after > %s AND updated_at IS NOT NULL
                ORDER BY send_after ASC LIMIT 1",
                $recipient_id,
                $tour_id,
                $now
            ),
            ARRAY_A
        );
        if ( $existing ) {
            $story_ids = json_decode( $existing['story_ids'], true );
            $story_ids = is_array( $story_ids )
                ? array_values( array_unique( array_filter( array_map( 'absint', $story_ids ) ) ) )
                : array();
            if ( ! in_array( $story_id, $story_ids, true ) ) {
                $story_ids[] = $story_id;
                $story_ids = array_slice( $story_ids, -self::MAX_DIGEST_STORIES );
                // Matches nothing if the batch was claimed in the meantime.
                $appended = $wpdb->update(
                    $table,
                    array( 'story_ids' => wp_json_encode( $story_ids ), 'updated_at' => $now ),
                    array( 'id' => absint( $existing['id'] ), 'send_after' => $existing['send_after'] ),
                    array( '%s', '%s' ),
                    array( '%d', '%s' )
                );
                if ( 1 !== (int) $appended ) {
                    return false;
                }
            }
            $existing_ts = strtotime( $existing['send_after'] . ' UTC' );
            $this->schedule_email_batch( $existing_ts ? $existing_ts : $send_after_ts );
            return true;
        }

        $inserted = $wpdb->insert(
            $table,
            array(
                'recipient_id' => $recipient_id,
                'tour_id'      => $tour_id,
                'story_ids'    => wp_json_encode( array( $story_id ) ),
                'send_after'   => gmdate( 'Y-m-d H:i:s', $send_after_ts ),
                'created_at'   => $now,
                'updated_at'   => $now,
            ),
            array( '%d', '%d', '%s', '%s', '%s', '%s' )
        );
        if ( false === $inserted ) {
            return false;
        }
        $this->schedule_email_batch( $send_after_ts );
        return true;
    }

    private function send_email_batch( $batch ) {
        $recipient_id = absint( $batch->recipient_id );
        $tour_id = absint( $batch->tour_id );
        if (
            ! $recipient_id
            || ! $tour_id
            || ! $this->recipient_service->wants_notification(
                $recipient_id,
                Community_Tour_Notification_Service::ACTION_NEW_STORY
            )
            || ! $this->recipient_service->user_can_view_tour( $recipient_id, $tour_id )
        ) {
            return null;
        }

        $story_ids = json_decode( $batch->story_ids, true );
        $story_ids = is_array( $story_ids )
            ? array_values( array_unique( array_filter( array_map( 'absint', $story_ids ) ) ) )
            : array();
        $story_ids = array_slice( $story_ids, 0, self::MAX_DIGEST_STORIES );
        $stories = $this->load_visible_digest_stories( $story_ids, $tour_id, $recipient_id );
        if ( empty( $stories ) || ! get_userdata( $recipient_id )->user_email ) {
            return null;
        }

        $count = count( $stories );
        $tour_name = $stories[0]['tour_name'];
        $subject = 1 === $count
            /* translators: %s: name of a tour */
            ? sprintf( __( 'New story on %s', 'community-tour' ), $tour_name )
            /* translators: 1: number of stories, 2: name of a tour */
            : sprintf( __( '%1$d new stories on %2$s', 'community-tour' ), $count, $tour_name );
        $heading = $subject;
        $body = 1 === $count
            /* translators: %s: name of a tour */
            ? sprintf( __( 'A new story was added on %s.', 'community-tour' ), $tour_name )
            /* translators: 1: number of stories, 2: name of a tour */
            : sprintf( __( '%1$d new stories were added on %2$s.', 'community-tour' ), $count, $tour_name );
        $tour_link = Community_Tour_Notification_Service::get_tour_link( $tour_id );

        return $this->delivery_service->send_email_notification(
            $recipient_id,
            $subject,
            $heading,
            $body,
            $tour_link,
            __( 'View Stories', 'community-tour' ),
            '',
            add_query_arg( array( 'notification_settings' => 1 ), $tour_link ),
            $this->build_digest_html( $stories ),
            Community_Tour_Notification_Service::ACTION_NEW_STORY,
            false
        );
    }

    private function load_visible_digest_stories( $story_ids, $tour_id, $recipient_id ) {
        if ( empty( $story_ids ) ) {
            return array();
        }
        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $story_ids ), '%d' ) );
        $query = "SELECT s.*, UNIX_TIMESTAMP(s.created_at) AS created_ts, t.name AS tour_name, st.title AS stop_title
            FROM {$wpdb->prefix}ct_stories s
            INNER JOIN {$wpdb->prefix}ct_tours t ON t.id = s.tour_id
            LEFT JOIN {$wpdb->prefix}ct_tour_stops st ON st.id = s.stop_id
            WHERE s.id IN ({$placeholders}) AND s.tour_id = %d AND s.parent_id = 0";
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed text and placeholders, prepared here
            $wpdb->prepare( $query, array_merge( $story_ids, array( $tour_id ) ) ),
            ARRAY_A
        );
        $by_id = array();
        foreach ( $rows as $row ) {
            $by_id[ (int) $row['id'] ] = $row;
        }

        $stories = array();
        foreach ( $story_ids as $story_id ) {
            if (
                ! empty( $by_id[ $story_id ] )
                && (int) $by_id[ $story_id ]['user_id'] !== $recipient_id
                && Community_Tour_Story_Access_Service::can_user_view_story( $recipient_id, $story_id )
            ) {
                $stories[] = $by_id[ $story_id ];
            }
        }
        return $stories;
    }

    private function build_digest_html( $stories ) {
        $html = '<div style="margin:24px 0;">';
        foreach ( $stories as $story ) {
            $author = get_userdata( (int) $story['user_id'] );
            $author_name = $author ? Community_Tour_Mention_Service::get_public_name( $author ) : __( 'Community member', 'community-tour' );
            $stop_name = ! empty( $story['stop_title'] )
                ? $story['stop_title']
                : ( ( ! empty( $story['lat'] ) && ! empty( $story['lng'] ) ) ? __( 'a custom map location', 'community-tour' ) : __( 'the map', 'community-tour' ) );
            $excerpt = $this->digest_excerpt( $story );
            $story_link = Community_Tour_Notification_Service::get_story_link(
                $story['tour_id'],
                $story['id'],
                $story['stop_id']
            );
            // The database converts its own timestamps, whatever its time zone.
            $time = ! empty( $story['created_ts'] )
                ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $story['created_ts'] )
                : '';
            $html .= '<div style="margin:0 0 14px;padding:16px 18px;border-radius:16px;background:#f8fafc;border:1px solid #e2e8f0;">';
            $html .= '<div style="font-size:14px;font-weight:800;color:#1e293b;">' . esc_html( $author_name ) . '</div>';
            /* translators: %s: name of a stop */
            $html .= '<div style="margin-top:2px;font-size:12px;color:#64748b;">' . esc_html( sprintf( __( 'At %s', 'community-tour' ), $stop_name ) ) . ( $time ? ' &middot; ' . esc_html( $time ) : '' ) . '</div>';
            if ( $excerpt ) {
                $html .= '<div style="margin-top:10px;font-size:14px;line-height:1.55;color:#475569;">' . nl2br( esc_html( $excerpt ) ) . '</div>';
            }
            $html .= '<div style="margin-top:12px;"><a href="' . esc_url( $story_link ) . '" style="font-size:13px;font-weight:800;color:#4f46e5;text-decoration:none;">' . esc_html__( 'View story', 'community-tour' ) . '</a></div>';
            $html .= '</div>';
        }
        return $html . '</div>';
    }

    private function digest_excerpt( $story ) {
        $excerpt = trim( wp_strip_all_tags( $story['content'] ?? '' ) );
        if ( mb_strlen( $excerpt ) > 260 ) {
            $excerpt = mb_substr( $excerpt, 0, 257 ) . '...';
        }
        if ( '' !== $excerpt ) {
            return $excerpt;
        }
        $media = ! empty( $story['media'] ) ? json_decode( $story['media'], true ) : array();
        $count = is_array( $media ) ? count( $media ) : 0;
        return $count > 0
            /* translators: %d: number of photos and videos */
            ? sprintf( _n( 'Shared %d media item.', 'Shared %d media items.', $count, 'community-tour' ), $count )
            : '';
    }

    private function complete_invalid_fanout_job( $job_id ) {
        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        $wpdb->update(
            $this->fanout_table(),
            array( 'completed_at' => $now, 'locked_until' => null, 'updated_at' => $now ),
            array( 'id' => $job_id ),
            array( '%s', '%s', '%s' ),
            array( '%d' )
        );
    }

    private function schedule_fanout( $timestamp ) {
        $this->schedule_no_later_than( Community_Tour_Notification_Service::NEW_STORY_FANOUT_HOOK, max( time() + 10, absint( $timestamp ) ) );
    }

    private function schedule_email_batch( $timestamp ) {
        $this->schedule_no_later_than( Community_Tour_Notification_Service::NEW_STORY_EMAIL_BATCH_HOOK, max( time() + 60, absint( $timestamp ) ) );
    }

    private function schedule_no_later_than( $hook, $timestamp ) {
        $next = wp_next_scheduled( $hook );
        if ( ! $next || $next > $timestamp ) {
            wp_schedule_single_event( $timestamp, $hook );
        }
    }

    /** Schedules pending work again, for instance after a fatal or reactivation. */
    public function reschedule() {
        $this->schedule_next_email_batch();
        if ( ! $this->fanout_table_exists() ) {
            return;
        }
        global $wpdb;
        if ( $wpdb->get_var( "SELECT id FROM {$this->fanout_table()} WHERE completed_at IS NULL LIMIT 1" ) ) {
            $this->schedule_fanout( time() + 10 );
        }
    }

    private function schedule_next_email_batch() {
        if ( ! $this->email_table_exists() ) {
            return;
        }
        global $wpdb;
        $next = $wpdb->get_var(
            "SELECT send_after FROM {$this->email_table()} WHERE sent_at IS NULL ORDER BY send_after ASC LIMIT 1"
        );
        if ( $next ) {
            $timestamp = strtotime( $next . ' UTC' );
            $this->schedule_email_batch( $timestamp ? $timestamp : time() + 60 );
        }
    }

    private function cleanup_email_batches() {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->email_table()} WHERE sent_at IS NOT NULL AND sent_at < %s",
                $cutoff
            )
        );
    }

    private function fanout_table() {
        global $wpdb;
        return $wpdb->prefix . 'ct_story_notification_jobs';
    }

    private function email_table() {
        global $wpdb;
        return $wpdb->prefix . 'ct_new_story_email_batches';
    }

    private function fanout_table_exists() {
        global $wpdb;
        $table = $this->fanout_table();
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    }

    private function email_table_exists() {
        global $wpdb;
        $table = $this->email_table();
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    }
}
