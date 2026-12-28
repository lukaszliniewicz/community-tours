<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-mention-service.php';
require_once __DIR__ . '/class-notification-job-store.php';
require_once __DIR__ . '/class-notification-unsubscribe.php';

/**
 * Delivers email, push, and BuddyPress notifications after access checks.
 *
 * $about names what a message depends on, as array( 'report_id' => 5 ) or array( 'announcement_id' => 5 ).
 * A failed message is not tried again once that is gone.
 */
class Community_Tour_Notification_Delivery_Service {
    private const MAX_RETRIES = 3;
    private const RETRY_DELAYS = array( 300, 1800, 7200 );

    private $recipient_service;
    private $push_service;

    public function __construct( $recipient_service, $push_service = null ) {
        $this->recipient_service = $recipient_service;
        $this->push_service = $push_service;
    }

    /** Counts one use. An unavailable limiter is not a reason to drop anything. */
    public static function used_up( $bucket, $identity, $limit, $window_seconds ) {
        $result = community_tour_rate_limit_identity( $bucket, $identity, $limit, $window_seconds );
        return is_wp_error( $result ) && 'rate_limit_unavailable' !== $result->get_error_code();
    }

    /** Runs a callback in the recipient's language, for text and dates. */
    public static function in_user_locale( $user_id, $callback ) {
        $switched = function_exists( 'switch_to_user_locale' ) && switch_to_user_locale( $user_id );
        try {
            return $callback();
        } finally {
            if ( $switched ) {
                restore_previous_locale();
            }
        }
    }

    public function notify_story( $action, $recipient_id, $actor_id, $story_id, $tour_id, $stop_id, $heading, $body, $subject, $push_body, $excerpt = '', $cta = '', $in_app_only = false, $about = array() ) {
        if ( ! Community_Tour_Story_Access_Service::can_user_view_story( $recipient_id, $story_id ) ) {
            error_log(
                sprintf(
                    'Community Tour notification skipped: user %d cannot view story %d for %s.',
                    $recipient_id,
                    $story_id,
                    $action
                )
            );
            return;
        }

        $this->notify_with_link(
            $action,
            $recipient_id,
            $actor_id,
            $story_id,
            $tour_id,
            $heading,
            $body,
            $subject,
            $push_body,
            Community_Tour_Notification_Service::get_story_link( $tour_id, $story_id, $stop_id ),
            $excerpt,
            $cta,
            $in_app_only,
            $about
        );
    }

    public function notify_with_link( $action, $recipient_id, $actor_id, $item_id, $tour_id, $heading, $body, $subject, $push_body, $link, $excerpt = '', $cta = '', $in_app_only = false, $about = array() ) {
        if ( ! $this->recipient_service->wants_notification( $recipient_id, $action ) ) {
            error_log(
                sprintf(
                    'Community Tour notification skipped: user %d disabled %s notifications.',
                    $recipient_id,
                    $action
                )
            );
            return;
        }
        if ( ! $this->recipient_service->user_can_view_tour( $recipient_id, $tour_id ) ) {
            error_log(
                sprintf(
                    'Community Tour notification skipped: user %d cannot view tour %d for %s.',
                    $recipient_id,
                    $tour_id,
                    $action
                )
            );
            return;
        }

        if ( ! $in_app_only ) {
            $settings_link = add_query_arg(
                array( 'notification_settings' => 1 ),
                Community_Tour_Notification_Service::get_tour_link( $tour_id )
            );
            $this->send_email_notification(
                $recipient_id,
                $subject,
                $heading,
                $body,
                $link,
                $cta,
                $excerpt,
                $settings_link,
                '',
                $action,
                true,
                $about
            );
            $this->send_push_notification( $recipient_id, $heading, $push_body, $link );
        }
        $this->add_buddypress_notification( $recipient_id, $item_id, $actor_id, $action );
    }

    public function send_email_notification( $user_id, $subject, $heading, $body, $link, $cta, $excerpt = '', $settings_link = '', $extra_html = '', $action = '', $retry_on_failure = true, $about = array() ) {
        $user = get_userdata( $user_id );
        if ( ! $user || empty( $user->user_email ) ) {
            return false;
        }

        $site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $excerpt = trim( wp_strip_all_tags( $excerpt ) );
        if ( mb_strlen( $excerpt ) > 420 ) {
            $excerpt = mb_substr( $excerpt, 0, 417 ) . '...';
        }
        $preference = $action ? Community_Tour_Notification_Recipient_Service::get_preference_column( $action ) : '';
        $unsubscribe_link = $preference ? Community_Tour_Notification_Unsubscribe::get_url( $user_id, $preference ) : '';
        $is_report = Community_Tour_Notification_Service::ACTION_REPORT === $action;

        $message  = '<html><body style="margin:0;padding:0;background:#eef2ff;font-family:Arial,sans-serif;color:#1e293b;">';
        $message .= '<div style="max-width:660px;margin:0 auto;padding:32px 16px;">';
        $message .= '<div style="overflow:hidden;border-radius:24px;background:#ffffff;border:1px solid #dbeafe;box-shadow:0 18px 45px rgba(15,23,42,0.12);">';
        $message .= '<div style="background:linear-gradient(135deg,#4f46e5,#7c3aed);padding:30px;color:#ffffff;">';
        $message .= '<div style="font-size:14px;">' . esc_html( $site_name ) . '</div>';
        $message .= '<h1 style="margin:8px 0 0;font-size:28px;line-height:1.2;color:#ffffff;">' . esc_html( $heading ) . '</h1>';
        $message .= '</div>';
        $message .= '<div style="padding:30px;line-height:1.65;font-size:16px;">';
        /* translators: %s: name of the person the e-mail is to */
        $message .= '<p style="margin:0 0 18px;">' . sprintf( esc_html__( 'Hello %s,', 'community-tour' ), '<strong>' . esc_html( Community_Tour_Mention_Service::get_public_name( $user ) ) . '</strong>' ) . '</p>';
        $message .= '<div style="margin:0 0 22px;padding:16px 18px;border-radius:16px;background:#f8fafc;border:1px solid #e2e8f0;">';
        $message .= '<div style="font-size:16px;color:#1e293b;">' . esc_html( $body ) . '</div>';
        $message .= '</div>';
        if ( ! empty( $excerpt ) ) {
            $message .= '<div style="margin:24px 0;padding:18px 20px;border-left:4px solid #4f46e5;border-radius:0 14px 14px 0;background:#f8fafc;color:#475569;font-style:italic;">' . nl2br( esc_html( $excerpt ) ) . '</div>';
        }
        if ( ! empty( $extra_html ) ) {
            $message .= $extra_html;
        }
        $message .= '<div style="margin:30px 0 8px;text-align:center;"><a href="' . esc_url( $link ) . '" style="display:inline-block;background:#4f46e5;color:#ffffff;text-decoration:none;border-radius:999px;padding:14px 24px;font-weight:800;">' . esc_html( $cta ?: __( 'Open Tour', 'community-tour' ) ) . '</a></div>';
        $message .= '</div>';
        $message .= '<div style="border-top:1px solid #e2e8f0;background:#f8fafc;padding:16px 24px;text-align:center;color:#64748b;font-size:12px;">';
        $message .= $is_report
            ? esc_html__( 'You receive this because you look after the tour or the site.', 'community-tour' )
            : esc_html__( 'You can change Community Tour notification preferences anytime.', 'community-tour' );
        if ( ! empty( $settings_link ) && ! $is_report ) {
            $message .= ' <a href="' . esc_url( $settings_link ) . '" style="color:#4f46e5;font-weight:800;text-decoration:none;">' . esc_html__( 'Notification settings', 'community-tour' ) . '</a>';
        }
        if ( $unsubscribe_link ) {
            $message .= ' <a href="' . esc_url( $unsubscribe_link ) . '" style="color:#64748b;">' . esc_html__( 'Unsubscribe', 'community-tour' ) . '</a>';
        }
        $message .= '</div>';
        $message .= '</div></div></body></html>';

        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        if ( $unsubscribe_link ) {
            $headers[] = 'List-Unsubscribe: <' . esc_url_raw( $unsubscribe_link ) . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        $sent = wp_mail( $user->user_email, $subject, $message, $headers );
        if ( ! $sent ) {
            error_log( sprintf( 'Community Tour email notification failed for user %d.', $user_id ) );
            if ( $retry_on_failure ) {
                ( new Community_Tour_Notification_Job_Store() )->create(
                    array(
                        'type'     => 'email',
                        'user_id'  => (int) $user_id,
                        'subject'  => $subject,
                        'message'  => $message,
                        'headers'  => $headers,
                        'attempts' => 0,
                    ) + $about,
                    self::RETRY_DELAYS[0]
                );
            }
        }
        return $sent;
    }

    /**
     * @param bool $through_network Whether somebody whom the tours cannot reach on a device is told
     *                              through the IARF Network, which has alerts for the whole site.
     */
    public function send_push_notification( $recipient_id, $heading, $body, $link, $about = array(), $through_network = false ) {
        $failed = $this->push_service ? $this->push_service->send_push_notification( $recipient_id, $heading, $body, $link ) : array();
        // Asked afterwards, because sending forgets the devices that no longer exist.
        if ( $through_network && ! Community_Tour_Push_Service::has_device( $recipient_id ) ) {
            $this->send_push_through_network( $recipient_id, $heading, $body, $link );
        }
        if ( $failed ) {
            ( new Community_Tour_Notification_Job_Store() )->create(
                array(
                    'type'     => 'push',
                    'user_id'  => (int) $recipient_id,
                    'title'    => $heading,
                    'body'     => $body,
                    'url'      => $link,
                    'ids'      => $failed,
                    'attempts' => 0,
                ) + $about,
                self::RETRY_DELAYS[0]
            );
        }
    }

    private function send_push_through_network( $recipient_id, $heading, $body, $link ) {
        if ( function_exists( 'iarf_send_web_push' ) && function_exists( 'iarf_notification_channel_is_enabled' ) && iarf_notification_channel_is_enabled( $recipient_id, 'push', 0, 'transactional' ) ) {
            iarf_send_web_push( $recipient_id, array(
                'title' => $heading,
                'body'  => $body,
                'url'   => $link,
                'tag'   => Community_Tour_Push_Service::get_tag( $heading, $body, $link ),
            ) );
        }
    }

    /** Tries a failed e-mail or push again, a limited number of times. */
    public function retry( $job_id ) {
        $store = new Community_Tour_Notification_Job_Store();
        if ( ! $store->claim( $job_id ) ) {
            return;
        }
        $job = $store->get( $job_id );
        if ( $job ) {
            // Counted before sending, so a run that dies still uses up a try.
            $job['attempts'] = (int) $job['attempts'] + 1;
            $store->save( $job_id, $job );

            $user = $this->still_matters( $job ) ? get_userdata( $job['user_id'] ) : false;
            $done = true;
            if ( $user && 'email' === $job['type'] ) {
                $done = (bool) wp_mail( $user->user_email, $job['subject'], $job['message'], $job['headers'] );
            } elseif ( $user && 'push' === $job['type'] && $this->push_service ) {
                $job['ids'] = $this->push_service->send_push_notification( $job['user_id'], $job['title'], $job['body'], $job['url'], $job['ids'] );
                $done = ! $job['ids'];
                $store->save( $job_id, $job );
            }

            if ( $done || $job['attempts'] >= self::MAX_RETRIES ) {
                if ( ! $done ) {
                    error_log( sprintf( 'Community Tour gave up on a %s notification for user %d.', $job['type'], $job['user_id'] ) );
                }
                $store->delete( $job_id );
            } else {
                $store->schedule( $job_id, time() + self::RETRY_DELAYS[ $job['attempts'] ] );
            }
        }
        $store->release( $job_id );
    }

    private function still_matters( $job ) {
        if ( ! empty( $job['announcement_id'] ) ) {
            return $this->recipient_service->should_be_told( $job['user_id'], $job['announcement_id'] );
        }
        // An organiser has dealt with the report, or whoever wrote it is erased.
        return empty( $job['report_id'] ) || null !== Community_Tour_Story_Report_Service::get( $job['report_id'] );
    }

    public function add_buddypress_notification( $recipient_id, $item_id, $actor_id, $action ) {
        if ( ! function_exists( 'bp_notifications_add_notification' ) ) {
            return;
        }
        bp_notifications_add_notification(
            array(
                'user_id'           => absint( $recipient_id ),
                'item_id'           => absint( $item_id ),
                'secondary_item_id' => absint( $actor_id ),
                'component_name'    => Community_Tour_Notification_Service::COMPONENT,
                'component_action'  => $action,
                'date_notified'     => function_exists( 'bp_core_current_time' ) ? bp_core_current_time() : current_time( 'mysql' ),
                'is_new'            => 1,
                'allow_duplicate'   => false,
            )
        );
    }
}
