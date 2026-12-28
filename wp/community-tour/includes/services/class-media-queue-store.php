<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Serializes read-modify-write operations for option-backed media queues.
 *
 * The lock is deliberately implemented here instead of through the IARF
 * plugin so the Community Tour queues remain standalone.
 */
class Community_Tour_Media_Queue_Store {
    /**
     * Read an option after evicting the request and persistent object-cache
     * entries that could otherwise hide a concurrent write. These options are
     * not autoloaded, so the site-wide list of autoloaded ones can stay.
     */
    public static function get( $option_name, $default = array() ) {
        self::evict_cache( $option_name );
        $value = get_option( $option_name, $default );

        return is_array( $value ) ? $value : $default;
    }

    /**
     * Atomically transform and persist an option value.
     *
     * The mutator receives a freshly read value and may return the next value
     * or array( 'value' => ..., 'result' => ... ) when the caller needs a
     * separate return value.
     *
     * @return mixed|WP_Error
     */
    public static function mutate( $option_name, $default, $mutator ) {
        if ( ! is_callable( $mutator ) ) {
            return new WP_Error( 'community_tour_queue_mutator_invalid', __( 'The media queue mutator is invalid.', 'community-tour' ) );
        }

        return self::with_lock(
            self::mutation_lock_name( $option_name ),
            5,
            function() use ( $option_name, $default, $mutator ) {
                $current = self::get( $option_name, $default );
                try {
                    $mutation = call_user_func( $mutator, $current );
                } catch ( Throwable $exception ) {
                    return new WP_Error( 'community_tour_queue_mutation_failed', $exception->getMessage() );
                }

                if ( is_wp_error( $mutation ) ) {
                    return $mutation;
                }

                $result = true;
                $next = $mutation;
                if ( is_array( $mutation ) && array_key_exists( 'value', $mutation ) ) {
                    $next = $mutation['value'];
                    $result = array_key_exists( 'result', $mutation ) ? $mutation['result'] : true;
                }
                if ( ! is_array( $next ) ) {
                    return new WP_Error( 'community_tour_queue_value_invalid', __( 'The media queue value must be an array.', 'community-tour' ) );
                }

                $persisted = self::persist( $option_name, $next );
                if ( is_wp_error( $persisted ) ) {
                    return $persisted;
                }

                return $result;
            }
        );
    }

    /**
     * Run a callback while holding a connection-scoped MySQL advisory lock.
     *
     * @return mixed|WP_Error
     */
    public static function with_lock( $lock_name, $timeout, $callback ) {
        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return new WP_Error( 'community_tour_queue_database_unavailable', __( 'The media queue database connection is unavailable.', 'community-tour' ) );
        }
        if ( ! is_callable( $callback ) ) {
            return new WP_Error( 'community_tour_queue_callback_invalid', __( 'The media queue lock callback is invalid.', 'community-tour' ) );
        }

        $lock_name = self::normalize_lock_name( $lock_name );
        try {
            $acquired = $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT GET_LOCK(%s, %d)',
                    $lock_name,
                    max( 0, (int) $timeout )
                )
            );
        } catch ( Throwable $exception ) {
            return new WP_Error( 'community_tour_queue_lock_failed', $exception->getMessage() );
        }

        if ( '1' !== (string) $acquired && 1 !== $acquired ) {
            return new WP_Error( 'community_tour_queue_lock_timeout', __( 'The media queue is busy.', 'community-tour' ) );
        }

        try {
            return call_user_func( $callback );
        } catch ( Throwable $exception ) {
            return new WP_Error( 'community_tour_queue_callback_failed', $exception->getMessage() );
        } finally {
            try {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
            } catch ( Throwable $ignored ) {
                // The connection owns the lock; release was attempted even
                // when the database reports an error while doing so.
            }
        }
    }

    public static function worker_lock_name( $option_name ) {
        return self::lock_name( $option_name, 'worker' );
    }

    private static function mutation_lock_name( $option_name ) {
        return self::lock_name( $option_name, 'mutation' );
    }

    private static function lock_name( $option_name, $purpose ) {
        global $wpdb;
        // Locks are shared by all sites on a database server.
        $site = ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix;
        $digest = substr( hash( 'sha256', $site . '|' . $option_name ), 0, 32 );

        return self::normalize_lock_name( 'community_tour_' . $purpose . '_' . $digest );
    }

    private static function normalize_lock_name( $lock_name ) {
        return substr( preg_replace( '/[^A-Za-z0-9_.:-]/', '_', (string) $lock_name ), 0, 64 );
    }

    private static function evict_cache( $option_name ) {
        if ( function_exists( 'wp_cache_get' ) ) {
            wp_cache_delete( $option_name, 'options' );
            $missing = wp_cache_get( 'notoptions', 'options' );
            if ( is_array( $missing ) && isset( $missing[ $option_name ] ) ) {
                unset( $missing[ $option_name ] );
                wp_cache_set( 'notoptions', $missing, 'options' );
            }
        }
    }

    private static function persist( $option_name, $value ) {
        self::evict_cache( $option_name );
        try {
            $updated = update_option( $option_name, $value, false );
        } catch ( Throwable $exception ) {
            return new WP_Error( 'community_tour_queue_write_failed', $exception->getMessage() );
        }

        if ( false !== $updated ) {
            return true;
        }

        // WordPress returns false when a value is unchanged. Verify the
        // option before treating that case as a failed write.
        $stored = self::get( $option_name, array() );
        if ( serialize( $stored ) === serialize( $value ) ) {
            return true;
        }

        return new WP_Error( 'community_tour_queue_write_failed', __( 'The media queue could not be persisted.', 'community-tour' ) );
    }
}
