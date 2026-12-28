<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One-click unsubscribe for notification e-mails. The link is signed, so it
 * works without signing in; opening it asks first, because mail scanners open
 * links.
 */
class Community_Tour_Notification_Unsubscribe {
    private const ACTION = 'ct_unsubscribe';
    private const COLUMNS = array( 'notify_new_story', 'notify_mentions', 'notify_likes', 'notify_announcements' );

    public static function get_url( $user_id, $column ) {
        return add_query_arg(
            array(
                'action' => self::ACTION,
                'u'      => absint( $user_id ),
                'k'      => $column,
                's'      => self::sign( $user_id, $column ),
            ),
            admin_url( 'admin-post.php' )
        );
    }

    public static function unsubscribe( $user_id, $column, $signature ) {
        $user_id = absint( $user_id );
        if ( ! in_array( $column, self::COLUMNS, true ) || ! hash_equals( self::sign( $user_id, $column ), (string) $signature ) ) {
            return false;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'ct_user_notification_settings';
        $exists = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE user_id = %d", $user_id ) );
        $result = $exists
            ? $wpdb->update( $table, array( $column => 0 ), array( 'user_id' => $user_id ) )
            : $wpdb->insert( $table, array( 'user_id' => $user_id, $column => 0 ) );
        return false !== $result;
    }

    public static function handle() {
        $request = wp_unslash( $_REQUEST );
        $user_id = absint( $request['u'] ?? 0 );
        $column = sanitize_key( $request['k'] ?? '' );
        $signature = sanitize_text_field( $request['s'] ?? '' );
        $title = __( 'E-mail notifications', 'community-tour' );

        if ( ! in_array( $column, self::COLUMNS, true ) || ! hash_equals( self::sign( $user_id, $column ), $signature ) ) {
            wp_die( esc_html__( 'This unsubscribe link is not valid. Change your notification settings in the tour instead.', 'community-tour' ), esc_html( $title ), array( 'response' => 403 ) );
        }

        $labels = array(
            'notify_new_story'     => __( 'new stories and replies', 'community-tour' ),
            'notify_mentions'      => __( 'mentions', 'community-tour' ),
            'notify_likes'         => __( 'likes', 'community-tour' ),
            'notify_announcements' => __( 'announcements by the organisers', 'community-tour' ),
        );
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die(
                '<form method="post" action="' . esc_url( self::get_url( $user_id, $column ) ) . '"><p>'
                    /* translators: %s: kind of notification */
                    . esc_html( sprintf( __( 'Stop notifications about %s?', 'community-tour' ), $labels[ $column ] ) )
                    . '</p><p><button type="submit">' . esc_html__( 'Stop these notifications', 'community-tour' ) . '</button></p></form>',
                esc_html( $title ),
                array( 'response' => 200 )
            );
        }

        $message = self::unsubscribe( $user_id, $column, $signature )
            /* translators: %s: kind of notification */
            ? sprintf( __( 'Done. You will no longer be notified about %s. You can turn this on again in the tour.', 'community-tour' ), $labels[ $column ] )
            : __( 'Your choice could not be saved. Please try again later.', 'community-tour' );
        wp_die( esc_html( $message ), esc_html( $title ), array( 'response' => 200 ) );
    }

    private static function sign( $user_id, $column ) {
        return hash_hmac( 'sha256', 'unsubscribe|' . absint( $user_id ) . '|' . $column, wp_salt( 'auth' ) );
    }
}

if ( function_exists( 'add_action' ) ) {
    add_action( 'admin_post_ct_unsubscribe', array( 'Community_Tour_Notification_Unsubscribe', 'handle' ) );
    add_action( 'admin_post_nopriv_ct_unsubscribe', array( 'Community_Tour_Notification_Unsubscribe', 'handle' ) );
}
