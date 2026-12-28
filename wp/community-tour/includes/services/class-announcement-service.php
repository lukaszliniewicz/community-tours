<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-notification-recipient-service.php';
require_once __DIR__ . '/class-tour-write-service.php';

/**
 * Keeps what the organisers of a tour tell everybody on it. Nobody can change an announcement,
 * because the messages about it have already gone out: a wrong one is deleted and written again.
 */
class Community_Tour_Announcement_Service {
    const FOR_PARTICIPANTS = 'participants';
    const FOR_EVERYONE = 'everyone';
    private const MAX_LENGTH = 500;
    private const MAX_PER_HOUR = 10;
    private const MAX_LISTED = 50;
    /** The same text again within this time is a second click, or a phone that got no answer. */
    private const REPEAT_SECONDS = 10 * MINUTE_IN_SECONDS;

    /**
     * @param int    $pinned_until Unix time until which it stays at the top, 0 for until it is deleted.
     * @param string $audience     Who can read it in the tour. The messages go to participants and organisers only.
     * @return array|WP_Error The announcement, with the number of people it goes to as 'recipients'.
     */
    public static function add( $tour_id, $user_id, $message, $pinned_until, $audience ) {
        $message = self::clean( $message );
        if ( '' === $message ) {
            return new WP_Error( 'missing_message', __( 'Please write what you want to announce.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( mb_strlen( $message ) > self::MAX_LENGTH ) {
            /* translators: %d: the largest number allowed */
            return new WP_Error( 'message_too_long', sprintf( __( 'An announcement can have %d characters. Please shorten it.', 'community-tour' ), self::MAX_LENGTH ), array( 'status' => 400 ) );
        }
        if ( $pinned_until && $pinned_until <= time() ) {
            return new WP_Error( 'pinned_until_passed', __( 'The time until which the announcement stays at the top has already passed.', 'community-tour' ), array( 'status' => 400 ) );
        }

        // Found before anything is saved, so that the messages are queued the moment the announcement exists.
        $recipients = ( new Community_Tour_Notification_Recipient_Service() )->get_announcement_recipients( $tour_id, $user_id );
        $values = array(
            'tour_id'      => (int) $tour_id,
            'user_id'      => (int) $user_id,
            'message'      => $message,
            'audience'     => self::FOR_EVERYONE === $audience ? self::FOR_EVERYONE : self::FOR_PARTICIPANTS,
            'pinned_until' => $pinned_until ? gmdate( 'Y-m-d H:i:s', $pinned_until ) : null,
        );
        $is_repeated = false;
        $id = Community_Tour_Tour_Write_Service::transaction(
            static function() use ( $tour_id, $user_id, $values, &$is_repeated ) {
                global $wpdb;
                $table = $wpdb->prefix . 'ct_announcements';
                // Holding the tour keeps two requests sent at the same moment apart.
                Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_tours WHERE id = %d FOR UPDATE", $tour_id ) );
                $recent = Community_Tour_Tour_Write_Service::select( $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE tour_id = %d AND user_id = %d AND created_at > %s ORDER BY id DESC",
                    $tour_id,
                    $user_id,
                    gmdate( 'Y-m-d H:i:s', time() - self::REPEAT_SECONDS )
                ) );
                foreach ( $recent as $row ) {
                    if ( $row['message'] !== $values['message'] ) {
                        continue;
                    }
                    if ( $row['audience'] !== $values['audience'] || $row['pinned_until'] !== $values['pinned_until'] ) {
                        throw new Community_Tour_Tour_Write_Exception( new WP_Error( 'announced_already', __( 'You announced this a moment ago, with other settings. To change them, delete that announcement first.', 'community-tour' ), array( 'status' => 409 ) ) );
                    }
                    $is_repeated = true;
                    return (int) $row['id'];
                }
                $limited = community_tour_rate_limit_identity( 'announcement', 'tour:' . (int) $tour_id, self::MAX_PER_HOUR, HOUR_IN_SECONDS );
                if ( is_wp_error( $limited ) ) {
                    throw new Community_Tour_Tour_Write_Exception( $limited );
                }
                return Community_Tour_Tour_Write_Service::insert(
                    'ct_announcements',
                    $values + array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) ),
                    __( 'Announcement', 'community-tour' )
                );
            }
        );
        if ( is_wp_error( $id ) ) {
            return $id;
        }

        if ( ! $is_repeated && ! ( new Community_Tour_Notification_Service() )->send_announcement_notifications( $id, $recipients ) ) {
            self::delete( $tour_id, $id );
            return new WP_Error( 'announcement_not_sent', __( 'The announcement could not be sent. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return self::describe( self::get( $id ) ) + array( 'recipients' => count( $recipients ) );
    }

    /** @return array<string, string|null>|null */
    public static function get( $id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_announcements WHERE id = %d", $id ), ARRAY_A );
    }

    /** Whether it still tells people something: not deleted, and its time is not over. */
    public static function is_current( $announcement ) {
        return $announcement && ( ! $announcement['pinned_until'] || strtotime( $announcement['pinned_until'] . ' UTC' ) > time() );
    }

    /** @return array[] What this person may read, the newest first. */
    public static function get_for_tour( $tour_id, $access ) {
        global $wpdb;
        if ( empty( $access['can_view'] ) ) {
            return array();
        }
        $audiences = ! empty( $access['can_edit'] ) || ! empty( $access['is_participant'] )
            ? array( self::FOR_EVERYONE, self::FOR_PARTICIPANTS )
            : array( self::FOR_EVERYONE, self::FOR_EVERYONE );
        $rows = $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_announcements WHERE tour_id = %d AND audience IN (%s, %s) ORDER BY id DESC LIMIT %d", $tour_id, $audiences[0], $audiences[1], self::MAX_LISTED ),
            ARRAY_A
        );

        return array_map( array( self::class, 'describe' ), (array) $rows );
    }

    /** @return bool Whether it is gone. Messages that have not been sent yet stay unsent. */
    public static function delete( $tour_id, $id ) {
        global $wpdb;
        $deleted = $wpdb->delete( $wpdb->prefix . 'ct_announcements', array( 'id' => (int) $id, 'tour_id' => (int) $tour_id ) );
        if ( $deleted ) {
            ( new Community_Tour_Notification_Service() )->delete_announcement_notifications( $id );
        }
        return false !== $deleted;
    }

    /** Plain text, which every place that shows it has to escape. */
    private static function clean( $message ) {
        $message = is_string( $message ) ? wp_check_invalid_utf8( $message ) : '';
        return trim( (string) preg_replace( '/[^\P{Cc}\n]/u', '', str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $message ) ) );
    }

    private static function describe( $row ) {
        $moment = static fn( $value ) => $value ? str_replace( ' ', 'T', $value ) . 'Z' : null;
        $author = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : false;
        return array(
            'id'           => (int) $row['id'],
            'message'      => $row['message'],
            'audience'     => $row['audience'],
            'author_name'  => $author ? Community_Tour_Mention_Service::get_public_name( $author ) : '',
            'created_at'   => $moment( $row['created_at'] ),
            'pinned_until' => $moment( $row['pinned_until'] ),
        );
    }
}
