<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-access-policy-service.php';
require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-tour-participant-service.php';

/**
 * Resolves bounded notification recipients and checks recipient preferences.
 */
class Community_Tour_Notification_Recipient_Service {
    private const MAX_NEW_STORY_RECIPIENTS = 500;
    private const MAX_MENTION_RECIPIENTS = 500;
    private const MAX_REPORT_RECIPIENTS = 20;

    /** @return string Empty for what cannot be switched off. */
    public static function get_preference_column( $action ) {
        if ( Community_Tour_Notification_Service::ACTION_REPORT === $action ) {
            return '';
        }
        if ( Community_Tour_Notification_Service::ACTION_LIKE === $action ) {
            return 'notify_likes';
        }
        if ( Community_Tour_Notification_Service::ACTION_ANNOUNCEMENT === $action ) {
            return 'notify_announcements';
        }
        return in_array( $action, array( Community_Tour_Notification_Service::ACTION_NEW_STORY, Community_Tour_Notification_Service::ACTION_REPLY ), true )
            ? 'notify_new_story'
            : 'notify_mentions';
    }

    public function wants_notification( $user_id, $action ) {
        $column = self::get_preference_column( $action );
        if ( '' === $column ) {
            return true;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'ct_user_notification_settings';
        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT {$column} FROM {$table} WHERE user_id = %d",
                $user_id
            )
        );
        return null === $value || 1 === (int) $value;
    }

    public function resolve_mentioned_users_for_tour( $usernames, $tour_id ) {
        $normal_usernames = array();
        $mentions_all_participants = false;
        foreach ( array_slice( (array) $usernames, 0, 50 ) as $username ) {
            $token = strtolower( trim( (string) $username, " \t\n\r\0\x0B@.,;:!?)]}'\"" ) );
            if ( '' === $token ) {
                continue;
            }
            if ( 'all' === $token ) {
                $mentions_all_participants = true;
                continue;
            }
            $normal_usernames[] = $username;
        }

        $users = $this->resolve_mentioned_users( $normal_usernames );
        if ( $mentions_all_participants && $this->can_current_user_mention_all_participants( $tour_id ) ) {
            foreach ( $this->get_participant_recipient_ids( $tour_id ) as $participant_id ) {
                $user = get_user_by( 'id', $participant_id );
                if ( $user ) {
                    $users[] = $user;
                }
            }
        }

        $unique = array();
        $seen = array();
        foreach ( $users as $user ) {
            if ( ! $user || empty( $user->ID ) || isset( $seen[ (int) $user->ID ] ) ) {
                continue;
            }
            $seen[ (int) $user->ID ] = true;
            $unique[] = $user;
        }
        return array_slice( $unique, 0, self::MAX_MENTION_RECIPIENTS );
    }

    /** The tour's editors and actual participants. */
    public function get_new_story_recipients( $tour_id ) {
        $tour = $this->get_tour_row( $tour_id );
        if ( ! $tour ) {
            return array();
        }

        $participants = new Community_Tour_Tour_Participant_Service();
        return array_slice(
            array_values(
                array_unique(
                    array_merge(
                        $this->csv_to_user_ids( $tour['allowed_editors'] ),
                        $participants->get_participant_candidate_ids_for_tour( $tour )
                    )
                )
            ),
            0,
            self::MAX_NEW_STORY_RECIPIENTS
        );
    }

    /**
     * Everybody on the tour but the author who can open it and has not switched announcements off,
     * so that the author learns how many people really get it.
     *
     * @return int[]
     */
    public function get_announcement_recipients( $tour_id, $author_id ) {
        global $wpdb;
        $tour = $this->get_tour_row( $tour_id );
        if ( ! $tour ) {
            return array();
        }
        $participants = ( new Community_Tour_Tour_Participant_Service() )->get_participant_candidate_ids_for_tour( $tour );
        $ids = array_diff( array_unique( array_merge( $this->get_organiser_ids( $tour ), $participants ) ), array( (int) $author_id ) );
        if ( ! $ids ) {
            return array();
        }
        $list = implode( ',', array_map( 'intval', $ids ) );
        $switched_off = $wpdb->get_col( "SELECT user_id FROM {$wpdb->prefix}ct_user_notification_settings WHERE notify_announcements = 0 AND user_id IN ({$list})" );

        cache_users( $ids );
        return array_values( array_filter(
            array_diff( $ids, array_map( 'intval', (array) $switched_off ) ),
            static fn( $id ) => get_userdata( $id ) && ! empty( Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $id )['can_view'] )
        ) );
    }

    /** Whether the announcement stands, and this person is still on the tour and wants to hear of it. */
    public function should_be_told( $user_id, $announcement_id ) {
        $announcement = Community_Tour_Announcement_Service::get( $announcement_id );
        $tour = Community_Tour_Announcement_Service::is_current( $announcement ) && get_userdata( $user_id ) ? $this->get_tour_row( $announcement['tour_id'] ) : null;
        if ( ! $tour || ! $this->wants_notification( $user_id, Community_Tour_Notification_Service::ACTION_ANNOUNCEMENT ) ) {
            return false;
        }
        $access = Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $user_id );
        return ! empty( $access['can_view'] ) && ( ! empty( $access['can_edit'] ) || ! empty( $access['is_participant'] ) );
    }

    /** @return int[] The editors, and whoever looks after the group of the tour. */
    private function get_organiser_ids( $tour ) {
        $ids = $this->csv_to_user_ids( $tour['allowed_editors'] );
        if ( ! empty( $tour['bp_integration'] ) && ! empty( $tour['bp_group_id'] ) && function_exists( 'groups_get_group_admins' ) ) {
            $ids = array_merge( $ids, wp_list_pluck( groups_get_group_admins( (int) $tour['bp_group_id'] ), 'user_id' ) );
        }
        return array_map( 'intval', $ids );
    }

    /**
     * The people who look after the tour, also the author of the story when that is one of them. The
     * administrators of the site if there is nobody but the reporter.
     */
    public function get_report_recipients( $tour_id, $reporter_id ) {
        $tour = $this->get_tour_row( $tour_id );
        if ( ! $tour ) {
            return array();
        }
        $choose = static fn( $user_ids ) => array_slice(
            array_values( array_filter( array_unique( array_map( 'intval', $user_ids ) ), static fn( $id ) => $id !== (int) $reporter_id && get_userdata( $id ) ) ),
            0,
            self::MAX_REPORT_RECIPIENTS
        );

        return $choose( $this->get_organiser_ids( $tour ) ) ?: $choose( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'orderby' => 'ID' ) ) );
    }

    public function user_can_view_tour( $user_id, $tour_id ) {
        $tour = $user_id && get_userdata( $user_id ) ? $this->get_tour_row( $tour_id ) : null;
        return $tour && ! empty( Community_Tour_Access_Policy_Service::resolve_user_access( $tour, $user_id )['can_view'] );
    }

    private function get_tour_row( $tour_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_tours WHERE id = %d", absint( $tour_id ) ),
            ARRAY_A
        );
    }

    private function can_current_user_mention_all_participants( $tour_id ) {
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            return false;
        }
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        global $wpdb;
        $tour = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT allowed_editors, bp_integration, bp_group_id
                FROM {$wpdb->prefix}ct_tours
                WHERE id = %d",
                absint( $tour_id )
            )
        );
        if ( ! $tour ) {
            return false;
        }
        if ( in_array( $user_id, $this->csv_to_user_ids( $tour->allowed_editors ), true ) ) {
            return true;
        }
        return (
            ! empty( $tour->bp_integration )
            && ! empty( $tour->bp_group_id )
            && function_exists( 'groups_is_user_admin' )
            && groups_is_user_admin( $user_id, (int) $tour->bp_group_id )
        );
    }

    private function get_participant_recipient_ids( $tour_id ) {
        $tour = $this->get_tour_row( $tour_id );
        $participants = new Community_Tour_Tour_Participant_Service();
        return $tour
            ? array_slice( $participants->get_participant_candidate_ids_for_tour( $tour ), 0, self::MAX_MENTION_RECIPIENTS )
            : array();
    }

    private function resolve_mentioned_users( $usernames ) {
        $mentions = new Community_Tour_Mention_Service();
        $users = array();
        foreach ( array_slice( (array) $usernames, 0, 50 ) as $username ) {
            $user = $mentions->resolve_mention_user( $username );
            if ( $user ) {
                $users[ (int) $user->ID ] = $user;
            }
        }
        return array_values( $users );
    }

    private function csv_to_user_ids( $csv ) {
        return array_values( array_filter( array_map( 'absint', explode( ',', (string) $csv ) ) ) );
    }
}
