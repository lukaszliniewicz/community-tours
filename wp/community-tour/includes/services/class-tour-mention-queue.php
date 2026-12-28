<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-notification-service.php';

/**
 * Collects people mentioned for the first time while a tour is being saved, so that they are only
 * notified once the change has really been stored.
 */
final class Community_Tour_Tour_Mention_Queue {
    private static $is_quiet = false;
    private $mention_service;
    private $tour_mentions = array();
    private $stop_mentions = array();

    public function __construct() {
        $this->mention_service = new Community_Tour_Mention_Service();
    }

    /**
     * @param array $old Columns before the change; empty for something new.
     * @param array $new Columns after the change: description and content_sections.
     */
    public function add_tour_text( $tour_id, $old, $new, $source_label ) {
        $sections = $this->mention_service->get_content_section_texts( $new['content_sections'] ?? array() );
        $usernames = $this->newly_mentioned(
            $this->mention_service->extract_mentions( $old['description'] ?? '', array(), $this->mention_service->get_content_section_texts( $old['content_sections'] ?? array() ) ),
            $this->mention_service->extract_mentions( $new['description'] ?? '', array(), $sections )
        );
        if ( $usernames ) {
            $this->tour_mentions[] = array( $usernames, (int) $tour_id, $this->mention_service->get_full_text( $new['description'] ?? '', array(), $sections ), $source_label );
        }
    }

    /**
     * @param array $old Columns before the change; empty for a new stop.
     * @param array $new Columns after the change: description, media and content_sections.
     */
    public function add_stop( $tour_id, $stop_id, $old, $new ) {
        $usernames = $this->newly_mentioned(
            $this->mention_service->extract_stop_mentions( $old['description'] ?? '', $old['media'] ?? '', $old['content_sections'] ?? '' ),
            $this->mention_service->extract_stop_mentions( $new['description'], $new['media'], $new['content_sections'] )
        );
        if ( $usernames ) {
            $this->stop_mentions[] = array( $usernames, (int) $tour_id, (int) $stop_id, $this->mention_service->get_stop_full_text( $new['description'], $new['media'], $new['content_sections'] ) );
        }
    }

    /** Runs a change of which nobody is told, because an assistant made it. */
    public static function without_messages( callable $change ) {
        self::$is_quiet = true;
        try {
            return $change();
        } finally {
            self::$is_quiet = false;
        }
    }

    public function send() {
        if ( self::$is_quiet || ( ! $this->tour_mentions && ! $this->stop_mentions ) ) {
            return;
        }
        $notifications = new Community_Tour_Notification_Service();
        foreach ( $this->tour_mentions as $mention ) {
            $notifications->send_tour_mention_notifications( ...$mention );
        }
        foreach ( $this->stop_mentions as $mention ) {
            $notifications->send_stop_mention_notifications( ...$mention );
        }
    }

    private function newly_mentioned( $old, $new ) {
        $known = array_map( array( $this->mention_service, 'normalize_mention_token' ), $old );

        return array_values(
            array_filter(
                $new,
                fn( $mention ) => ! in_array( $this->mention_service->normalize_mention_token( $mention ), $known, true )
            )
        );
    }
}
