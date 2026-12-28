<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once plugin_dir_path( __FILE__ ) . 'class-story-access-service.php';
require_once __DIR__ . '/class-notification-recipient-service.php';
require_once __DIR__ . '/class-notification-delivery-service.php';
require_once __DIR__ . '/class-story-notification-queue.php';
require_once __DIR__ . '/class-mention-notification-queue.php';
require_once __DIR__ . '/class-reaction-notification-queue.php';
require_once __DIR__ . '/class-announcement-notification-queue.php';

class Community_Tour_Notification_Service {
    const COMPONENT = 'community_tour';
    const ACTION_MENTION = 'new_mention';
    const ACTION_STOP_MENTION = 'new_stop_mention';
    const ACTION_TOUR_MENTION = 'new_tour_mention';
    const ACTION_LIKE = 'story_like';
    const ACTION_NEW_STORY = 'new_story';
    const ACTION_REPLY = 'story_reply';
    const ACTION_REPORT = 'story_report';
    const ACTION_ANNOUNCEMENT = 'announcement';
    const NEW_STORY_EMAIL_BATCH_HOOK = 'community_tour_send_new_story_email_batches';
    const NEW_STORY_FANOUT_HOOK = 'community_tour_process_new_story_fanout';
    const MENTION_FANOUT_HOOK = 'community_tour_process_mention_fanout';
    const SWEEP_HOOK = 'community_tour_notification_sweep';
    const NEW_STORY_EMAIL_DELAY_OPTION = 'ct_new_story_email_digest_delay_minutes';
    const DEFAULT_NEW_STORY_EMAIL_DELAY_MINUTES = 60;
    const MAX_NEW_STORY_RECIPIENTS = 500;
    const NEW_STORY_FANOUT_BATCH_SIZE = 25;
    const MAX_MENTION_RECIPIENTS = 500;
    const MENTION_FANOUT_BATCH_SIZE = 25;
    const MAX_MENTION_TEXT_BYTES = 20 * 1024;

    private $push_service = null;
    private $recipient_service;
    private $delivery_service;
    private $story_queue;
    private $mention_queue;
    private $reaction_queue;
    private $announcement_queue;

    public function __construct() {
        if ( class_exists( 'Community_Tour_Push_Service' ) ) {
            $this->push_service = new Community_Tour_Push_Service();
        }
        $this->recipient_service = new Community_Tour_Notification_Recipient_Service();
        $this->delivery_service = new Community_Tour_Notification_Delivery_Service(
            $this->recipient_service,
            $this->push_service
        );
        $this->story_queue = new Community_Tour_Story_Notification_Queue(
            $this->recipient_service,
            $this->delivery_service
        );
        $this->mention_queue = new Community_Tour_Mention_Notification_Queue(
            $this->recipient_service,
            $this->delivery_service
        );
        $this->reaction_queue = new Community_Tour_Reaction_Notification_Queue( $this->delivery_service );
        $this->announcement_queue = new Community_Tour_Announcement_Notification_Queue(
            $this->recipient_service,
            $this->delivery_service
        );
    }

    public static function get_new_story_email_delay_minutes() {
        $minutes = (int) get_option( self::NEW_STORY_EMAIL_DELAY_OPTION, self::DEFAULT_NEW_STORY_EMAIL_DELAY_MINUTES );
        $minutes = (int) apply_filters( 'community_tour_new_story_email_digest_delay_minutes', $minutes );
        return max( 0, min( 10080, $minutes ) );
    }

    public static function process_due_new_story_email_batches( $scheduled_for = 0 ) {
        $service = new self();
        $service->story_queue->process_due_email_batches();
    }

    public static function process_new_story_fanout_jobs() {
        $service = new self();
        $service->story_queue->process_fanout_jobs();
    }

    /** Runs a queued mention, like, reply or announcement, or a retry. */
    public static function process_mention_fanout_job( $job = array() ) {
        $service = new self();
        $stored = is_string( $job ) ? ( new Community_Tour_Notification_Job_Store() )->get( $job ) : null;
        $type = $stored ? ( $stored['type'] ?? '' ) : 'mention';
        if ( 'mention' === $type ) {
            $service->mention_queue->deliver_batch( $job );
        } elseif ( 'reaction' === $type ) {
            $service->reaction_queue->process( $job );
        } elseif ( 'announcement' === $type ) {
            $service->announcement_queue->process( $job );
        } else {
            $service->delivery_service->retry( $job );
        }
    }

    public static function ensure_sweep() {
        if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
        }
    }

    public static function sweep() {
        ( new self() )->story_queue->reschedule();
        ( new Community_Tour_Notification_Job_Store() )->reschedule_all();
    }

    public static function get_story_context( $story_id ) {
        global $wpdb;
        $story = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_stories WHERE id = %d", $story_id ) );
        if ( ! $story ) {
            return null;
        }

        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT id, slug, name FROM {$wpdb->prefix}ct_tours WHERE id = %d", $story->tour_id ) );
        if ( ! $tour ) {
            return null;
        }

        $stop = null;
        if ( ! empty( $story->stop_id ) ) {
            $stop = $wpdb->get_row( $wpdb->prepare( "SELECT id, title FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $story->stop_id ) );
        }

        return array(
            'story' => $story,
            'tour'  => $tour,
            'stop'  => $stop,
            'link'  => self::get_story_link( $story->tour_id, $story_id, $story->stop_id ),
        );
    }

    public static function get_stop_context( $stop_id ) {
        global $wpdb;
        $stop = $wpdb->get_row( $wpdb->prepare( "SELECT id, tour_id, title FROM {$wpdb->prefix}ct_tour_stops WHERE id = %d", $stop_id ) );
        if ( ! $stop ) {
            return null;
        }

        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT id, slug, name FROM {$wpdb->prefix}ct_tours WHERE id = %d", $stop->tour_id ) );
        if ( ! $tour ) {
            return null;
        }

        return array(
            'tour' => $tour,
            'stop' => $stop,
            'link' => self::get_stop_link( $stop->tour_id, $stop_id ),
        );
    }

    public static function get_tour_context( $tour_id ) {
        global $wpdb;
        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT id, slug, name FROM {$wpdb->prefix}ct_tours WHERE id = %d", $tour_id ) );
        if ( ! $tour ) {
            return null;
        }

        return array(
            'tour' => $tour,
            'link' => self::get_tour_link( $tour_id ),
        );
    }

    public static function get_tour_link( $tour_id ) {
        global $wpdb;
        $tour = $wpdb->get_row( $wpdb->prepare( "SELECT slug FROM {$wpdb->prefix}ct_tours WHERE id = %d", $tour_id ) );
        $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
        if ( empty( $base_slug ) ) {
            $base_slug = 'tour';
        }

        $tour_slug = ( $tour && ! empty( $tour->slug ) ) ? $tour->slug : $tour_id;
        return home_url( '/' . trim( $base_slug, '/' ) . '/' . rawurlencode( $tour_slug ) . '/' );
    }

    public static function get_story_link( $tour_id, $story_id, $stop_id = 0, $media_index = null ) {
        $link = self::get_tour_link( $tour_id );
        $args = array( 'story' => absint( $story_id ) );
        if ( $stop_id > 0 ) {
            $args['stop'] = absint( $stop_id );
        }
        if ( null !== $media_index ) {
            $args['media'] = absint( $media_index );
        }
        return add_query_arg( $args, $link );
    }

    public static function get_stop_link( $tour_id, $stop_id ) {
        return add_query_arg( array( 'stop' => absint( $stop_id ) ), self::get_tour_link( $tour_id ) );
    }

    /** The page that lists the announcements. */
    public static function get_announcements_link( $tour_id ) {
        return add_query_arg( array( 'view' => 'tour', 'tab' => 'overview' ), self::get_tour_link( $tour_id ) );
    }

    public function send_mention_notifications( $usernames, $tour_id, $stop_id, $story_id, $full_text = '', $actor_id = null ) {
        if ( empty( $usernames ) ) {
            return;
        }
        $this->queue_mention_fanout(
            self::ACTION_MENTION,
            $usernames,
            $tour_id,
            $stop_id,
            $story_id,
            $full_text,
            '',
            $actor_id ? absint( $actor_id ) : get_current_user_id()
        );
    }

    public function send_stop_mention_notifications( $usernames, $tour_id, $stop_id, $full_text = '' ) {
        if ( empty( $usernames ) ) {
            return;
        }

        $this->queue_mention_fanout(
            self::ACTION_STOP_MENTION,
            $usernames,
            $tour_id,
            $stop_id,
            0,
            $full_text,
            '',
            get_current_user_id()
        );
    }

    public function send_tour_mention_notifications( $usernames, $tour_id, $full_text = '', $source_label = '' ) {
        if ( empty( $usernames ) ) {
            return;
        }

        $this->queue_mention_fanout(
            self::ACTION_TOUR_MENTION,
            $usernames,
            $tour_id,
            0,
            0,
            $full_text,
            $source_label,
            get_current_user_id()
        );
    }

    public function send_like_notification( $story_id, $actor_id ) {
        $this->reaction_queue->queue( self::ACTION_LIKE, $story_id, $actor_id );
    }

    public function send_new_story_notifications( $story_id, $actor_id ) {
        $context = self::get_story_context( $story_id );
        if ( ! $context || (int) $context['story']->parent_id > 0 ) {
            return;
        }

        $recipients = $this->recipient_service->get_new_story_recipients( $context['story']->tour_id );
        if ( empty( $recipients ) ) {
            return;
        }
        if ( ! $this->story_queue->queue_fanout( $story_id, $actor_id, $recipients ) ) {
            error_log( sprintf( 'Community Tour notification fanout could not be queued for story %d.', (int) $story_id ) );
        }
    }

    public function send_reply_notification( $reply_id, $actor_id ) {
        $this->reaction_queue->queue( self::ACTION_REPLY, $reply_id, $actor_id );
    }

    public function send_report_notifications( $report_id ) {
        $report = Community_Tour_Story_Report_Service::get( $report_id );
        if ( $report ) {
            $this->reaction_queue->queue_report( $report, $this->recipient_service->get_report_recipients( $report->tour_id, $report->user_id ) );
        }
    }

    /** @return bool Whether the messages are on their way. */
    public function send_announcement_notifications( $announcement_id, $recipient_ids ) {
        return (bool) $this->announcement_queue->queue( $announcement_id, $recipient_ids );
    }

    public function delete_announcement_notifications( $announcement_id ) {
        $this->delete_notices( $announcement_id, array( self::ACTION_ANNOUNCEMENT ) );
    }

    public function delete_report_notifications( $story_id ) {
        $this->delete_notices( $story_id, array( self::ACTION_REPORT ) );
    }

    public function delete_story_notifications( $story_id ) {
        $this->delete_notices( $story_id, array( self::ACTION_MENTION, self::ACTION_LIKE, self::ACTION_NEW_STORY, self::ACTION_REPLY, self::ACTION_REPORT ) );
    }

    private function delete_notices( $item_id, $actions ) {
        if ( class_exists( 'BP_Notifications_Notification' ) ) {
            // Stories, stops, tours and announcements use the same item ids, so name the action.
            foreach ( $actions as $action ) {
                BP_Notifications_Notification::delete( array(
                    'item_id'          => absint( $item_id ),
                    'component_name'   => self::COMPONENT,
                    'component_action' => $action,
                ) );
            }
        }
    }

    public function delete_like_notification( $story_id, $recipient_id, $actor_id ) {
        if ( class_exists( 'BP_Notifications_Notification' ) ) {
            BP_Notifications_Notification::delete( array(
                'user_id'          => absint( $recipient_id ),
                'item_id'          => absint( $story_id ),
                'secondary_item_id'=> absint( $actor_id ),
                'component_name'   => self::COMPONENT,
                'component_action' => self::ACTION_LIKE,
            ) );
        }
    }

    /** What this person was told, and what others were told about them. */
    public function delete_notifications_of_person( $user_id ) {
        if ( class_exists( 'BP_Notifications_Notification' ) ) {
            foreach ( array( 'user_id', 'secondary_item_id' ) as $column ) {
                BP_Notifications_Notification::delete( array( $column => absint( $user_id ), 'component_name' => self::COMPONENT ) );
            }
        }
        ( new Community_Tour_Notification_Job_Store() )->delete_for_actor( $user_id );
    }

    private function queue_mention_fanout( $action, $usernames, $tour_id, $stop_id, $story_id, $full_text, $source_label, $actor_id ) {
        return $this->mention_queue->queue(
            $action,
            $usernames,
            $tour_id,
            $stop_id,
            $story_id,
            $full_text,
            $source_label,
            $actor_id
        );
    }

}

add_action( Community_Tour_Notification_Service::SWEEP_HOOK, array( 'Community_Tour_Notification_Service', 'sweep' ) );
add_action( 'init', array( 'Community_Tour_Notification_Service', 'ensure_sweep' ) );
