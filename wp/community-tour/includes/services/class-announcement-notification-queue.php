<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-announcement-service.php';
require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-notification-job-store.php';

/**
 * Sends an announcement to everybody on the tour. The job holds only its number, so nothing more
 * goes out once an organiser has deleted it.
 */
class Community_Tour_Announcement_Notification_Queue {
    private const SUBJECT_LENGTH = 90;

    private $recipient_service;
    private $delivery_service;

    public function __construct( $recipient_service, $delivery_service ) {
        $this->recipient_service = $recipient_service;
        $this->delivery_service = $delivery_service;
    }

    public function queue( $announcement_id, $recipient_ids ) {
        return ! $recipient_ids || ( new Community_Tour_Notification_Job_Store() )->create(
            array( 'type' => 'announcement', 'announcement_id' => (int) $announcement_id, 'recipient_ids' => $recipient_ids ),
            0
        );
    }

    public function process( $job_id ) {
        $store = new Community_Tour_Notification_Job_Store();
        if ( ! $store->claim( $job_id ) ) {
            return;
        }
        $job = $store->get( $job_id );
        if ( $job ) {
            $store->deliver_to_next( $job_id, $job, function( $recipient_id ) use ( $job ) {
                // Asked for each person, because it may be deleted in the meantime.
                $announcement = $this->recipient_service->should_be_told( $recipient_id, $job['announcement_id'] ) ? Community_Tour_Announcement_Service::get( $job['announcement_id'] ) : null;
                $context = $announcement ? Community_Tour_Notification_Service::get_tour_context( $announcement['tour_id'] ) : null;
                if ( $context ) {
                    $this->deliver( $recipient_id, $announcement, $context['tour'] );
                }
            } );
        }
        $store->release( $job_id );
    }

    private function deliver( $recipient_id, $announcement, $tour ) {
        $action = Community_Tour_Notification_Service::ACTION_ANNOUNCEMENT;
        $id = (int) $announcement['id'];
        $message = $announcement['message'];
        $link = Community_Tour_Notification_Service::get_announcements_link( $tour->id );
        $author = get_userdata( (int) $announcement['user_id'] );
        $name = $author ? Community_Tour_Mention_Service::get_public_name( $author ) : __( 'An organiser', 'community-tour' );

        // First what reaches a phone at once. A mail server can take its time.
        $this->delivery_service->send_push_notification( $recipient_id, $tour->name, $message, $link, array( 'announcement_id' => $id ), true );
        if ( ! $this->recipient_service->should_be_told( $recipient_id, $id ) ) {
            return; // Deleted while the phone was being told.
        }
        $this->delivery_service->add_buddypress_notification( $recipient_id, $id, (int) $announcement['user_id'], $action );
        $this->delivery_service->send_email_notification(
            $recipient_id,
            $tour->name . ': ' . self::shorten( $message, self::SUBJECT_LENGTH ),
            /* translators: %s: name of the tour */
            sprintf( __( 'An announcement for %s', 'community-tour' ), $tour->name ),
            /* translators: %s: name of an organiser */
            sprintf( __( '%s wrote to everybody on the tour:', 'community-tour' ), $name ),
            $link,
            __( 'Open the tour', 'community-tour' ),
            '',
            add_query_arg( array( 'notification_settings' => 1 ), Community_Tour_Notification_Service::get_tour_link( $tour->id ) ),
            '<div style="margin:0 0 24px;padding:18px 20px;border:1px solid #fcd34d;border-radius:14px;background:#fef3c7;color:#0f172a;font-size:18px;line-height:1.55;">' . nl2br( make_clickable( esc_html( $message ) ) ) . '</div>',
            $action,
            true,
            array( 'announcement_id' => $id )
        );
    }

    /** One line of it, for a subject or a list. Ends with a whole word, so that no address is cut in half. */
    public static function shorten( $message, $length ) {
        $line = trim( (string) preg_replace( '/\s+/u', ' ', $message ) );
        if ( mb_strlen( $line ) <= $length ) {
            return $line;
        }
        $start = mb_substr( $line, 0, $length - 3 );
        return ( preg_replace( '/\s+\S*$/u', '', $start ) ?: $start ) . '...';
    }
}
