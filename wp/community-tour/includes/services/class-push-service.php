<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\WebPush;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;

require_once __DIR__ . '/class-app-identity-service.php';

class Community_Tour_Push_Service {
    private const MAX_SUBSCRIPTIONS_PER_USER = 10;
    private const TIMEOUT_SECONDS = 10;

    /**
     * Browser push subscriptions are issued by a small set of browser-vendor
     * services. Restricting endpoints to those HTTPS origins prevents stored
     * subscription data from becoming a general-purpose SSRF primitive.
     *
     * Additional providers may be added by a site administrator through the
     * community_tour_allowed_push_endpoint_hosts filter.
     *
     * @return string|WP_Error
     */
    public static function validate_endpoint( $endpoint ) {
        $endpoint = trim( (string) $endpoint );
        if ( '' === $endpoint || strlen( $endpoint ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $endpoint ) ) {
            return new WP_Error( 'invalid_push_endpoint', __( 'The push endpoint is invalid.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $parts = wp_parse_url( $endpoint );
        if (
            ! is_array( $parts )
            || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
            || empty( $parts['host'] )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
            || isset( $parts['fragment'] )
            || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] )
        ) {
            return new WP_Error( 'invalid_push_endpoint', __( 'The push endpoint must use an approved HTTPS push service.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $host = strtolower( rtrim( (string) $parts['host'], '.' ) );
        $allowed_hosts = array(
            'fcm.googleapis.com',
            'push.services.mozilla.com',
            'push.apple.com',
            'notify.windows.com',
        );
        if ( function_exists( 'apply_filters' ) ) {
            $allowed_hosts = (array) apply_filters( 'community_tour_allowed_push_endpoint_hosts', $allowed_hosts );
        }

        $approved = false;
        foreach ( $allowed_hosts as $allowed_host ) {
            $allowed_host = strtolower( trim( (string) $allowed_host, ". \t\n\r\0\x0B" ) );
            if (
                '' !== $allowed_host
                && (
                    $host === $allowed_host
                    || str_ends_with( $host, '.' . $allowed_host )
                )
            ) {
                $approved = true;
                break;
            }
        }
        if ( ! $approved ) {
            return new WP_Error( 'invalid_push_endpoint', __( 'The push endpoint provider is not approved for this site.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $canonical = esc_url_raw( $endpoint, array( 'https' ) );
        return '' !== $canonical
            ? $canonical
            : new WP_Error( 'invalid_push_endpoint', __( 'The push endpoint is invalid.', 'community-tour' ), array( 'status' => 400 ) );
    }

    /**
     * Whether a browser's keys can be encrypted to: an uncompressed point on
     * the P-256 curve and a 16-byte secret. Anything else makes the library
     * throw when the message is built.
     */
    public static function validate_keys( $p256dh, $auth ) {
        $point = self::base64url_decode( $p256dh );
        if ( 65 !== strlen( $point ) || "\x04" !== $point[0] || 16 !== strlen( self::base64url_decode( $auth ) ) ) {
            return false;
        }
        // OpenSSL refuses a point that is not on the curve.
        $der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $point;
        return false !== openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"
        );
    }

    /**
     * A pair of keys by which the push services know this website.
     *
     * @return string[] Public and private, or two empty ones where this server cannot make any.
     */
    public static function create_keys() {
        try {
            $keys = VAPID::createVapidKeys();
            return array( $keys['publicKey'], $keys['privateKey'] );
        } catch ( Throwable $error ) {
            error_log( 'Community Tour: no keys for push messages could be made: ' . $error->getMessage() );
            return array( '', '' );
        }
    }

    /** @return true|WP_Error For the settings screen, before keys are saved. */
    public static function validate_vapid( $public_key, $private_key ) {
        try {
            VAPID::validate(
                array( 'subject' => home_url(), 'publicKey' => (string) $public_key, 'privateKey' => (string) $private_key )
            );
        } catch ( Throwable $error ) {
            return new WP_Error(
                'invalid_vapid_keys',
                __( 'The push keys are not a valid VAPID pair. Copy both again in full.', 'community-tour' ),
                array( 'status' => 400 )
            );
        }
        return true;
    }

    /** Removes this device's subscription, only from the account that holds it. */
    public static function delete_subscription( $endpoint, $user_id ) {
        global $wpdb;
        $endpoint = self::validate_endpoint( $endpoint );
        if ( is_wp_error( $endpoint ) || ! $user_id ) {
            return false;
        }
        return (bool) $wpdb->delete(
            $wpdb->prefix . 'ct_push_subscriptions',
            array( 'endpoint' => $endpoint, 'user_id' => absint( $user_id ) ),
            array( '%s', '%d' )
        );
    }

    public static function delete_user_subscriptions( $user_id ) {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'ct_push_subscriptions', array( 'user_id' => absint( $user_id ) ), array( '%d' ) );
    }

    /** Whether the tours themselves can send this person an alert. */
    public static function has_device( $user_id ) {
        global $wpdb;
        return get_option( 'ct_vapid_public_key' ) && get_option( 'ct_vapid_private_key' ) && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_push_subscriptions WHERE user_id = %d LIMIT 1", $user_id ) );
    }

    /** A message with the same name takes the place of the one before, and does so without a sound. */
    public static function get_tag( $title, $body, $url ) {
        return 'community-tour-' . md5( $title . $body . $url );
    }

    /**
     * Sends to each of the account's devices on its own, so that one broken
     * subscription cannot affect the others or the request that caused the
     * message. Never throws.
     *
     * @param int[]|null $only_ids Restricts a retry to the devices that failed.
     * @return int[] Subscriptions that failed for a passing reason.
     */
    public function send_push_notification( $user_id, $title, $body, $url = '', $only_ids = null ) {
        global $wpdb;

        $table = $wpdb->prefix . 'ct_push_subscriptions';
        $subscriptions = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, endpoint, keys_p256dh, keys_auth FROM $table WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT %d",
                $user_id,
                self::MAX_SUBSCRIPTIONS_PER_USER
            )
        );
        $public_key = get_option( 'ct_vapid_public_key' );
        $private_key = get_option( 'ct_vapid_private_key' );

        if (
            empty( $subscriptions )
            || empty( $public_key )
            || empty( $private_key )
            || ! class_exists( 'Minishlink\WebPush\WebPush' )
        ) {
            return array();
        }

        try {
            $client_options = array( 'allow_redirects' => false, 'timeout' => self::TIMEOUT_SECONDS );
            if ( function_exists( 'apply_filters' ) ) {
                $client_options = (array) apply_filters( 'community_tour_push_client_options', $client_options );
            }
            // Named here, so that the library does not take a client that another plugin brings along.
            $factory = new HttpFactory();
            $webPush = new WebPush(
                array(
                    'VAPID' => array(
                        'subject'    => home_url(),
                        'publicKey'  => $public_key,
                        'privateKey' => $private_key,
                    ),
                ),
                array(),
                new Client( $client_options ),
                $factory,
                $factory
            );
            $webPush->setReuseVAPIDHeaders( true );
        } catch ( Throwable $error ) {
            error_log( 'Community Tour push is off until the VAPID keys are corrected: ' . $error->getMessage() );
            return array();
        }

        $payload = wp_json_encode( array(
            'title' => $title,
            'body'  => $body,
            'url'   => $url,
            'icon'  => Community_Tour_App_Identity_Service::icon_url(),
            'badge' => Community_Tour_App_Identity_Service::icon_url(),
            'tag'   => self::get_tag( $title, $body, $url ),
        ) );

        $failed = array();
        foreach ( $subscriptions as $sub ) {
            if ( null !== $only_ids && ! in_array( (int) $sub->id, $only_ids, true ) ) {
                continue;
            }
            $endpoint = self::validate_endpoint( $sub->endpoint );
            if ( is_wp_error( $endpoint ) || ! self::validate_keys( $sub->keys_p256dh, $sub->keys_auth ) ) {
                $this->forget( $sub->id );
                continue;
            }

            try {
                $report = $webPush->sendOneNotification(
                    Subscription::create( array(
                        'endpoint'        => $endpoint,
                        'publicKey'       => $sub->keys_p256dh,
                        'authToken'       => $sub->keys_auth,
                        // The one that every browser has to know (RFC 8291). The library still starts from an older draft.
                        'contentEncoding' => 'aes128gcm',
                    ) ),
                    $payload
                );
            } catch ( Throwable $error ) {
                error_log( sprintf( 'Community Tour push to subscription %d failed: %s', $sub->id, $error->getMessage() ) );
                continue;
            }

            if ( $report->isSuccess() ) {
                continue;
            }
            $status = $report->getResponse() ? $report->getResponse()->getStatusCode() : 0;
            if ( 404 === $status || 410 === $status ) {
                $this->forget( $sub->id );
            } elseif ( 0 === $status || 429 === $status || $status >= 500 ) {
                $failed[] = (int) $sub->id;
            }
        }

        return $failed;
    }

    private function forget( $subscription_id ) {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'ct_push_subscriptions', array( 'id' => (int) $subscription_id ), array( '%d' ) );
    }

    private static function base64url_decode( $value ) {
        return (string) base64_decode( strtr( rtrim( (string) $value, '=' ), '-_', '+/' ) );
    }
}

if ( function_exists( 'add_action' ) ) {
    add_action( 'deleted_user', array( 'Community_Tour_Push_Service', 'delete_user_subscriptions' ) );
}
