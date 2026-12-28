<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Keeps pending mentions, likes, replies, announcements and failed sends until they are done. Each
 * job is its own unloaded option, and its cron event carries only the id, so a
 * run that dies loses nothing: the sweep schedules the job again.
 */
class Community_Tour_Notification_Job_Store {
    private const PREFIX = 'ct_notify_job_';
    private const LOCK_PREFIX = 'ct_notify_lock_';
    private const LOCK_SECONDS = 300;
    private const BATCH_SIZE = 25;
    private const MAX_TRIES_PER_RECIPIENT = 3;
    private const MAX_RUN_SECONDS = 20;

    public function create( $job, $delay = 10 ) {
        $id = str_replace( '-', '', wp_generate_uuid4() );
        if ( ! add_option( self::PREFIX . $id, $job, '', false ) ) {
            return false;
        }
        $this->schedule( $id, time() + $delay );
        return $id;
    }

    public function get( $id ) {
        $job = get_option( self::PREFIX . $id, null );
        return is_array( $job ) ? $job : null;
    }

    public function save( $id, $job ) {
        update_option( self::PREFIX . $id, $job, false );
    }

    public function delete( $id ) {
        delete_option( self::PREFIX . $id );
    }

    /** The jobs that tell others what this person did. They carry the text of the story. */
    public function delete_for_actor( $user_id ) {
        global $wpdb;
        $names = array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ), 'option_name' );
        foreach ( $names as $name ) {
            $id = substr( $name, strlen( self::PREFIX ) );
            if ( absint( $this->get( $id )['actor_id'] ?? 0 ) === absint( $user_id ) ) {
                $this->delete( $id );
            }
        }
    }

    /**
     * Calls $deliver for the next of the job's recipient_ids, each in their own language, and schedules
     * the rest. The job is saved before and after each person, so that a run that dies leaves out
     * nobody, and one person whose message fails every time does not hold up the others.
     */
    public function deliver_to_next( $id, $job, $deliver ) {
        $recipients = $job['recipient_ids'];
        $started = time();
        $cursor = max( 0, (int) ( $job['cursor'] ?? 0 ) );
        $end = min( count( $recipients ), $cursor + self::BATCH_SIZE );

        while ( $cursor < $end && time() - $started < self::MAX_RUN_SECONDS ) {
            $job['tries'] = (int) ( $job['tries'] ?? 0 ) + 1;
            $this->save( $id, $job );
            if ( $job['tries'] <= self::MAX_TRIES_PER_RECIPIENT ) {
                $recipient_id = $recipients[ $cursor ];
                Community_Tour_Notification_Delivery_Service::in_user_locale( $recipient_id, static fn() => $deliver( $recipient_id ) );
            }
            $job['cursor'] = ++$cursor;
            $job['tries'] = 0;
            $this->save( $id, $job );
        }

        if ( $cursor >= count( $recipients ) ) {
            $this->delete( $id );
        } else {
            $this->schedule( $id, time() + 10 );
        }
    }

    public function schedule( $id, $timestamp ) {
        $args = array( (string) $id );
        if ( ! wp_next_scheduled( Community_Tour_Notification_Service::MENTION_FANOUT_HOOK, $args ) ) {
            wp_schedule_single_event( $timestamp, Community_Tour_Notification_Service::MENTION_FANOUT_HOOK, $args );
        }
    }

    /** Schedules every job that has no event left, for instance after a fatal. */
    public function reschedule_all() {
        global $wpdb;
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500",
                $wpdb->esc_like( self::PREFIX ) . '%'
            )
        );
        foreach ( (array) $names as $name ) {
            $this->schedule( substr( $name, strlen( self::PREFIX ) ), time() + 60 );
        }
    }

    /** One worker per job. The insert is atomic, as in core's upgrade lock. */
    public function claim( $id ) {
        global $wpdb;
        $name = self::LOCK_PREFIX . $id;
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
                $name,
                (string) time()
            )
        );
        return 1 === (int) $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name,
                (string) ( time() + self::LOCK_SECONDS )
            )
        );
    }

    public function release( $id ) {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_PREFIX . $id ) );
    }
}
