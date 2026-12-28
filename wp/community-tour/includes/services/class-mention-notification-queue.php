<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-notification-job-store.php';

/**
 * Queues and drains bounded mention-notification fanout jobs.
 */
class Community_Tour_Mention_Notification_Queue {
    private const MAX_RECIPIENTS = 500;
    private const MAX_TEXT_BYTES = 20 * 1024;

    private $recipient_service;
    private $delivery_service;

    public function __construct( $recipient_service, $delivery_service ) {
        $this->recipient_service = $recipient_service;
        $this->delivery_service = $delivery_service;
    }

    public function queue( $action, $usernames, $tour_id, $stop_id, $story_id, $full_text, $source_label, $actor_id ) {
        $tour_id = absint( $tour_id );
        $stop_id = absint( $stop_id );
        $story_id = absint( $story_id );
        $actor_id = absint( $actor_id );
        if ( ! $tour_id || ! $actor_id || ! $this->is_supported_action( $action ) ) {
            return false;
        }

        $recipient_ids = array();
        foreach ( $this->recipient_service->resolve_mentioned_users_for_tour( $usernames, $tour_id ) as $user ) {
            if ( $user && ! empty( $user->ID ) && (int) $user->ID !== $actor_id ) {
                $recipient_ids[] = absint( $user->ID );
            }
        }
        $recipient_ids = array_slice(
            array_values( array_unique( array_filter( $recipient_ids ) ) ),
            0,
            self::MAX_RECIPIENTS
        );
        if ( empty( $recipient_ids ) ) {
            return true;
        }

        $payload = array(
            'action'        => $action,
            'actor_id'      => $actor_id,
            'tour_id'       => $tour_id,
            'stop_id'       => $stop_id,
            'story_id'      => $story_id,
            'recipient_ids' => $recipient_ids,
            'cursor'        => 0,
            'full_text'     => mb_strcut( wp_strip_all_tags( (string) $full_text ), 0, self::MAX_TEXT_BYTES, 'UTF-8' ),
            'source_label'  => mb_substr( sanitize_text_field( (string) $source_label ), 0, 500 ),
        );
        if ( ! ( new Community_Tour_Notification_Job_Store() )->create( array( 'type' => 'mention' ) + $payload ) ) {
            error_log( sprintf( 'Community Tour mention fanout could not be queued for tour %d.', $tour_id ) );
            return false;
        }
        return true;
    }

    /** @param string|array $job A job id, or the payload of an event queued by 1.2.3. */
    public function deliver_batch( $job ) {
        $store = new Community_Tour_Notification_Job_Store();
        if ( is_array( $job ) ) {
            $job = $store->create( array( 'type' => 'mention' ) + $job );
        }
        if ( ! $job || ! $store->claim( $job ) ) {
            return;
        }
        $payload = $store->get( $job );
        if ( $payload ) {
            $this->deliver_job( $store, $job, $payload );
        }
        $store->release( $job );
    }

    private function deliver_job( $store, $job_id, $payload ) {
        $action = (string) ( $payload['action'] ?? '' );
        $actor_id = absint( $payload['actor_id'] ?? 0 );
        $tour_id = absint( $payload['tour_id'] ?? 0 );
        $recipients = array_slice( array_map( 'absint', (array) ( $payload['recipient_ids'] ?? array() ) ), 0, self::MAX_RECIPIENTS );
        $context = $actor_id && $tour_id && $this->is_supported_action( $action )
            ? $this->get_context( $action, $tour_id, absint( $payload['stop_id'] ?? 0 ), absint( $payload['story_id'] ?? 0 ) )
            : null;
        if ( ! $context || empty( $recipients ) ) {
            $store->delete( $job_id );
            return;
        }

        // Over the hourly budget the job waits; nothing is dropped.
        if ( empty( $payload['admitted'] ) ) {
            if (
                is_wp_error( community_tour_rate_limit_identity( 'mention_notification_fanout_tour', 'tour:' . $tour_id, 20, HOUR_IN_SECONDS ) )
                || is_wp_error( community_tour_rate_limit_identity( 'mention_notification_fanout_site', 'site:' . home_url( '/' ), 200, HOUR_IN_SECONDS ) )
            ) {
                $store->schedule( $job_id, time() + 15 * MINUTE_IN_SECONDS );
                return;
            }
            $payload['admitted'] = true;
        }

        $author = get_userdata( $actor_id );
        $author_name = $author ? Community_Tour_Mention_Service::get_public_name( $author ) : __( 'Someone', 'community-tour' );
        $payload['recipient_ids'] = $recipients;
        $store->deliver_to_next(
            $job_id,
            $payload,
            function( $recipient_id ) use ( $action, $actor_id, $author_name, $context, $payload ) {
                if ( $recipient_id !== $actor_id ) {
                    $this->deliver_to_recipient(
                        $action,
                        $recipient_id,
                        $actor_id,
                        $author_name,
                        $context,
                        (string) ( $payload['full_text'] ?? '' ),
                        (string) ( $payload['source_label'] ?? '' )
                    );
                }
            }
        );
    }

    private function deliver_to_recipient( $action, $recipient_id, $actor_id, $author_name, $context, $full_text, $source_label ) {
        if ( Community_Tour_Notification_Service::ACTION_MENTION === $action ) {
            $body = sprintf(
                /* translators: 1: name of a person, 2: name of a tour */
                __( '%1$s mentioned you in a story or photo caption on %2$s.', 'community-tour' ),
                $author_name,
                $context['tour']->name
            );
            $this->delivery_service->notify_story(
                $action,
                $recipient_id,
                $actor_id,
                $context['story']->id,
                $context['story']->tour_id,
                $context['story']->stop_id,
                /* translators: %s: name of a person */
                sprintf( __( '%s mentioned you', 'community-tour' ), $author_name ),
                $body,
                /* translators: %s: name of a person */
                sprintf( __( '%s mentioned you in a tour story', 'community-tour' ), $author_name ),
                /* translators: 1: name of a person, 2: name of a tour */
                sprintf( __( '%1$s tagged you in %2$s.', 'community-tour' ), $author_name, $context['tour']->name ),
                $full_text,
                __( 'View the Story', 'community-tour' )
            );
            return;
        }

        if ( Community_Tour_Notification_Service::ACTION_STOP_MENTION === $action ) {
            $stop_name = ! empty( $context['stop']->title ) ? $context['stop']->title : __( 'a tour stop', 'community-tour' );
            $body = sprintf(
                /* translators: 1: name of a person, 2: name of a stop, 3: name of a tour */
                __( '%1$s mentioned you in the description for %2$s on %3$s.', 'community-tour' ),
                $author_name,
                $stop_name,
                $context['tour']->name
            );
            /* translators: %s: name of a person */
            $heading = sprintf( __( '%s mentioned you', 'community-tour' ), $author_name );
            $this->delivery_service->notify_with_link(
                $action,
                $recipient_id,
                $actor_id,
                $context['stop']->id,
                $context['tour']->id,
                $heading,
                $body,
                /* translators: %s: name of a person */
                sprintf( __( '%s mentioned you in a tour stop', 'community-tour' ), $author_name ),
                /* translators: 1: name of a person, 2: name of a tour */
                sprintf( __( '%1$s tagged you in %2$s.', 'community-tour' ), $author_name, $context['tour']->name ),
                $context['link'],
                $full_text,
                __( 'View the Stop', 'community-tour' )
            );
            return;
        }

        $source_label = '' !== $source_label ? $source_label : __( 'tour details', 'community-tour' );
        $body = sprintf(
            /* translators: 1: name of a person, 2: part of the tour, 3: name of a tour */
            __( '%1$s mentioned you in %2$s on %3$s.', 'community-tour' ),
            $author_name,
            $source_label,
            $context['tour']->name
        );
        $this->delivery_service->notify_with_link(
            $action,
            $recipient_id,
            $actor_id,
            $context['tour']->id,
            $context['tour']->id,
            /* translators: %s: name of a person */
            sprintf( __( '%s mentioned you', 'community-tour' ), $author_name ),
            $body,
            /* translators: %s: name of a person */
            sprintf( __( '%s mentioned you in a tour', 'community-tour' ), $author_name ),
            /* translators: 1: name of a person, 2: name of a tour */
            sprintf( __( '%1$s tagged you in %2$s.', 'community-tour' ), $author_name, $context['tour']->name ),
            $context['link'],
            $full_text,
            __( 'Open the Tour', 'community-tour' )
        );
    }

    private function get_context( $action, $tour_id, $stop_id, $story_id ) {
        if ( Community_Tour_Notification_Service::ACTION_MENTION === $action ) {
            $context = Community_Tour_Notification_Service::get_story_context( $story_id );
            return (
                $context
                && (int) $context['story']->tour_id === (int) $tour_id
            ) ? $context : null;
        }
        if ( Community_Tour_Notification_Service::ACTION_STOP_MENTION === $action ) {
            $context = Community_Tour_Notification_Service::get_stop_context( $stop_id );
            return (
                $context
                && (int) $context['stop']->tour_id === (int) $tour_id
            ) ? $context : null;
        }
        $context = Community_Tour_Notification_Service::get_tour_context( $tour_id );
        return (
            $context
            && (int) $context['tour']->id === (int) $tour_id
        ) ? $context : null;
    }

    private function is_supported_action( $action ) {
        return in_array(
            $action,
            array(
                Community_Tour_Notification_Service::ACTION_MENTION,
                Community_Tour_Notification_Service::ACTION_STOP_MENTION,
                Community_Tour_Notification_Service::ACTION_TOUR_MENTION,
            ),
            true
        );
    }
}
