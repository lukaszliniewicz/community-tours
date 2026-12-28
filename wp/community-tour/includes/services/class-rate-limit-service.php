<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function community_tour_create_rate_limit_table() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta(
        "CREATE TABLE {$wpdb->prefix}ct_rate_limits (
            rate_key char(64) NOT NULL,
            request_count bigint unsigned NOT NULL DEFAULT 0,
            window_end bigint unsigned NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (rate_key),
            KEY window_end (window_end)
        ) {$wpdb->get_charset_collate()};"
    );
}

function community_tour_atomic_database_rate_increment( $bucket, $identity, $window_seconds ) {
    global $wpdb;
    $table = $wpdb->prefix . 'ct_rate_limits';
    $now = time();
    $window_end = $now + max( 1, (int) $window_seconds );
    $rate_key = hash( 'sha256', $bucket . '|' . $identity . '|' . (int) $window_seconds );
    $increment = $wpdb->prepare(
        "INSERT INTO {$table} (rate_key, request_count, window_end, updated_at)
        VALUES (%s, 1, %d, %s)
        ON DUPLICATE KEY UPDATE
            request_count = IF(window_end <= %d, 1, request_count + 1),
            window_end = IF(window_end <= %d, VALUES(window_end), window_end),
            updated_at = VALUES(updated_at)",
        $rate_key,
        $window_end,
        gmdate( 'Y-m-d H:i:s' ),
        $now,
        $now
    );

    // The schema upgrade creates the table, so look for it only when the write fails.
    $suppressed = $wpdb->suppress_errors( true );
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
    $updated = $wpdb->query( $increment );
    $wpdb->suppress_errors( $suppressed );
    if ( false === $updated ) {
        community_tour_create_rate_limit_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
        $updated = $wpdb->query( $increment );
    }
    if ( false === $updated ) {
        return new WP_Error( 'rate_limit_unavailable', __( 'Request limiting is temporarily unavailable.', 'community-tour' ), array( 'status' => 503 ) );
    }

    $count = (int) $wpdb->get_var(
        $wpdb->prepare( "SELECT request_count FROM {$table} WHERE rate_key = %s", $rate_key )
    );
    if ( 1 === random_int( 1, 100 ) ) {
        $wpdb->query(
            $wpdb->prepare( "DELETE FROM {$table} WHERE window_end < %d LIMIT 1000", $now - DAY_IN_SECONDS )
        );
    }
    return max( 1, $count );
}

/**
 * Small standalone-compatible rate-limit boundary.
 *
 * IARF Network owns the canonical implementation when it is present. The
 * fallback deliberately mirrors that contract so this plugin remains safe
 * when installed on an ordinary WordPress site.
 *
 * @param string $bucket
 * @param string $identity
 * @param int    $limit
 * @param int    $window_seconds
 * @return false|WP_Error
 */
function community_tour_rate_limit_identity( $bucket, $identity, $limit, $window_seconds ) {
    if ( function_exists( 'iarf_rate_limit_identity' ) ) {
        return iarf_rate_limit_identity( $bucket, $identity, $limit, $window_seconds );
    }

    $bucket = sanitize_key( (string) $bucket );
    $identity = (string) $identity;
    if ( '' === $bucket || '' === $identity ) {
        return false;
    }

    $limit = max( 1, (int) $limit );
    $window_seconds = max( 1, (int) $window_seconds );
    $window = (int) floor( time() / $window_seconds );
    $key = 'community_tour_rate_' . $bucket . '_' . substr( hash( 'sha256', $identity ), 0, 20 ) . '_' . $window;
    $ttl = $window_seconds + 5;

    if (
        function_exists( 'wp_using_ext_object_cache' )
        && wp_using_ext_object_cache()
        && function_exists( 'wp_cache_add' )
        && function_exists( 'wp_cache_incr' )
    ) {
        if ( wp_cache_add( $key, 1, 'community_tour_rate_limits', $ttl ) ) {
            $count = 1;
        } else {
            $count = (int) wp_cache_incr( $key, 1, 'community_tour_rate_limits' );
            if ( $count <= 0 ) {
                wp_cache_set( $key, 1, 'community_tour_rate_limits', $ttl );
                $count = 1;
            }
        }
    } else {
        $count = community_tour_atomic_database_rate_increment( $bucket, $identity, $window_seconds );
        if ( is_wp_error( $count ) ) {
            return $count;
        }
    }

    if ( $count > $limit ) {
        return new WP_Error(
            'rate_limited',
            __( 'Too many requests. Please try again shortly.', 'community-tour' ),
            array(
                'status'      => 429,
                'retry_after' => $window_seconds,
            )
        );
    }

    return false;
}

/**
 * Rate-limit the current user, or the peer address for anonymous requests.
 *
 * Forwarding headers are not trusted. A site behind a proxy can supply the real
 * address through the community_tour_rate_limit_peer filter.
 *
 * @param string $bucket
 * @param int    $limit
 * @param int    $window_seconds
 * @return false|WP_Error
 */
function community_tour_rate_limit_request( $bucket, $limit, $window_seconds ) {
    $user_id = get_current_user_id();
    if ( $user_id > 0 ) {
        return community_tour_rate_limit_identity( $bucket, 'user:' . $user_id, $limit, $window_seconds );
    }

    $peer = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
    $peer = (string) apply_filters( 'community_tour_rate_limit_peer', $peer );

    // A whole group on one hotel network shares an address, so give reading more room.
    if ( str_ends_with( $bucket, '_read' ) ) {
        $limit *= 5;
    }

    return community_tour_rate_limit_identity( $bucket, 'peer:' . $peer, $limit, $window_seconds );
}
