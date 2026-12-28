<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-notification-job-store.php';
require_once __DIR__ . '/class-story-report-service.php';

/**
 * Announces likes and replies to the author of the story, and reports to the organisers. The person
 * who presses the button does not wait for the mail server, and a like that is taken back at once
 * is never announced.
 */
class Community_Tour_Reaction_Notification_Queue {
    private const MAX_TRIES = 3;

    private $delivery_service;

    public function __construct( $delivery_service ) {
        $this->delivery_service = $delivery_service;
    }

    /** @param int $story_id The story that was liked, or the reply itself. */
    public function queue( $action, $story_id, $actor_id ) {
        $job = array( 'type' => 'reaction', 'action' => $action, 'story_id' => absint( $story_id ), 'actor_id' => absint( $actor_id ) );
        $context = Community_Tour_Notification_Service::get_story_context( $job['story_id'] );
        if ( $context && $this->find_recipient( $job, $context ) ) {
            $this->create( $job );
        }
    }

    /** One job for each organiser, so that a mail that fails holds up nobody else. */
    public function queue_report( $report, $recipient_ids ) {
        foreach ( $recipient_ids as $recipient_id ) {
            $this->create( array( 'type' => 'reaction', 'action' => Community_Tour_Notification_Service::ACTION_REPORT, 'story_id' => (int) $report->story_id, 'report_id' => (int) $report->id, 'recipient_id' => absint( $recipient_id ) ) );
        }
    }

    private function create( $job ) {
        if ( ! ( new Community_Tour_Notification_Job_Store() )->create( $job ) ) {
            $this->deliver( $job + array( 'seen_before' => $this->was_announced( $job ) ) );
        }
    }

    public function process( $job_id ) {
        $store = new Community_Tour_Notification_Job_Store();
        if ( ! $store->claim( $job_id ) ) {
            return;
        }
        $job = $store->get( $job_id );
        if ( $job ) {
            // Counted before sending, so a run that dies still uses up a try.
            $job['tries'] = (int) ( $job['tries'] ?? 0 ) + 1;
            if ( $this->still_stands( $job ) && $job['tries'] <= self::MAX_TRIES ) {
                $job['seen_before'] = $job['seen_before'] ?? $this->was_announced( $job );
                $store->save( $job_id, $job );
                $this->deliver( $job );
            }
            $store->delete( $job_id );
        }
        $store->release( $job_id );
    }

    /** Unliking and liking again restores the notice on the site only. */
    private function was_announced( $job ) {
        return Community_Tour_Notification_Service::ACTION_LIKE === $job['action']
            && Community_Tour_Notification_Delivery_Service::used_up( 'like_notified', "story:{$job['story_id']}:actor:{$job['actor_id']}", 1, YEAR_IN_SECONDS );
    }

    private function still_stands( $job ) {
        global $wpdb;
        if ( Community_Tour_Notification_Service::ACTION_REPORT === $job['action'] ) {
            return null !== Community_Tour_Story_Report_Service::get( $job['report_id'] );
        }
        return Community_Tour_Notification_Service::ACTION_LIKE !== $job['action']
            || $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_story_likes WHERE story_id = %d AND user_id = %d", $job['story_id'], $job['actor_id'] ) );
    }

    /** The author of the story that was liked or answered, or 0 if there is nobody to tell. */
    private function find_recipient( $job, $context ) {
        if ( Community_Tour_Notification_Service::ACTION_REPORT === $job['action'] ) {
            return (int) $job['recipient_id'];
        }
        $story = $context['story'];
        if ( Community_Tour_Notification_Service::ACTION_REPLY === $job['action'] ) {
            global $wpdb;
            $story = $wpdb->get_row( $wpdb->prepare(
                "SELECT user_id FROM {$wpdb->prefix}ct_stories WHERE id = %d AND tour_id = %d",
                (int) $story->parent_id,
                (int) $story->tour_id
            ) );
        }
        $recipient_id = $story ? (int) $story->user_id : 0;
        return $recipient_id === (int) $job['actor_id'] ? 0 : $recipient_id;
    }

    private function deliver( $job ) {
        $context = Community_Tour_Notification_Service::get_story_context( $job['story_id'] );
        $recipient_id = $context ? $this->find_recipient( $job, $context ) : 0;
        if ( ! $recipient_id ) {
            return;
        }

        $report = null;
        if ( Community_Tour_Notification_Service::ACTION_REPORT === $job['action'] ) {
            $report = Community_Tour_Story_Report_Service::get( $job['report_id'] );
            if ( ! $report ) {
                return;
            }
            // Organisers do not learn who reported a story of their own.
            $job['actor_id'] = (int) $context['story']->user_id === $recipient_id ? 0 : (int) $report->user_id;
        }

        Community_Tour_Notification_Delivery_Service::in_user_locale(
            $recipient_id,
            function() use ( $job, $context, $recipient_id, $report ) {
                $actor = get_userdata( $job['actor_id'] );
                $name = $actor ? Community_Tour_Mention_Service::get_public_name( $actor ) : __( 'Someone', 'community-tour' );
                $texts = match ( $job['action'] ) {
                    Community_Tour_Notification_Service::ACTION_LIKE   => $this->like_texts( $name, $context ),
                    Community_Tour_Notification_Service::ACTION_REPORT => $this->report_texts( $name, $context ),
                    default                                            => $this->reply_texts( $name, $context ),
                };
                $this->delivery_service->notify_story(
                    $job['action'],
                    $recipient_id,
                    $job['actor_id'],
                    $job['story_id'],
                    $context['story']->tour_id,
                    $context['story']->stop_id,
                    $texts['heading'],
                    $texts['body'],
                    $texts['subject'],
                    $texts['push'],
                    $report ? $report->reason : wp_strip_all_tags( $context['story']->content ),
                    $texts['button'],
                    $job['seen_before'],
                    array_intersect_key( $job, array( 'report_id' => true ) )
                );
            }
        );
    }

    private function like_texts( $name, $context ) {
        return array(
            /* translators: %s: name of a person */
            'heading' => sprintf( __( '%s liked your story', 'community-tour' ), $name ),
            /* translators: 1: name of a person, 2: name of a tour */
            'body'    => sprintf( __( '%1$s liked your story on %2$s.', 'community-tour' ), $name, $context['tour']->name ),
            /* translators: %s: name of a person */
            'subject' => sprintf( __( '%s liked your tour story', 'community-tour' ), $name ),
            /* translators: %s: name of a person */
            'push'    => sprintf( __( '%s liked your story.', 'community-tour' ), $name ),
            'button'  => __( 'Open Story', 'community-tour' ),
        );
    }

    private function report_texts( $name, $context ) {
        $author = Community_Tour_Mention_Service::get_public_name( get_userdata( (int) $context['story']->user_id ) );
        return array(
            'heading' => __( 'A story was reported', 'community-tour' ),
            /* translators: 1: who reported it, 2: who wrote the story, 3: name of the tour */
            'body'    => sprintf( __( '%1$s reported a story by %2$s on %3$s. Please read it and decide whether it stays.', 'community-tour' ), $name, $author, $context['tour']->name ),
            /* translators: %s: name of the tour */
            'subject' => sprintf( __( 'A story on %s was reported', 'community-tour' ), $context['tour']->name ),
            /* translators: %s: name of the tour */
            'push'    => sprintf( __( 'A story on %s was reported.', 'community-tour' ), $context['tour']->name ),
            'button'  => __( 'Read the story', 'community-tour' ),
        );
    }

    private function reply_texts( $name, $context ) {
        return array(
            /* translators: %s: name of a person */
            'heading' => sprintf( __( '%s replied to your story', 'community-tour' ), $name ),
            'body'    => $context['stop']
                /* translators: 1: name of a person, 2: name of a stop, 3: name of a tour */
                ? sprintf( __( '%1$s replied to your story at %2$s on %3$s.', 'community-tour' ), $name, $context['stop']->title, $context['tour']->name )
                /* translators: 1: name of a person, 2: name of a tour */
                : sprintf( __( '%1$s replied to your story on %2$s.', 'community-tour' ), $name, $context['tour']->name ),
            /* translators: %s: name of a person */
            'subject' => sprintf( __( '%s replied to your tour story', 'community-tour' ), $name ),
            /* translators: %s: name of a person */
            'push'    => sprintf( __( '%s replied to your story.', 'community-tour' ), $name ),
            'button'  => __( 'Open Reply', 'community-tour' ),
        );
    }
}
