<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns storage quotas and atomic chunked-upload reservations.
 */
class Community_Tour_Upload_Reservation_Service {
    /**
     * How long the parts of an unfinished upload are kept after the last one.
     */
    public const PART_UPLOAD_TTL = DAY_IN_SECONDS;

    /**
     * An upload that has been silent for longer than this no longer takes up
     * one of the places for simultaneous uploads.
     */
    private const ACTIVE_SECONDS = 120;

    /**
     * Limits per person, tour and site. Sites with other needs can change them
     * with the filter community_tour_media_storage_limits.
     */
    private static function limits( $scope ) {
        $limits = array(
            'user' => array( 'bytes' => 5 * GB_IN_BYTES, 'items' => 5000, 'active' => 6 ),
            'tour' => array( 'bytes' => 10 * GB_IN_BYTES, 'items' => 10000, 'active' => 60 ),
            'site' => array( 'bytes' => 100 * GB_IN_BYTES, 'items' => 100000, 'active' => 200 ),
        );
        return array_merge( $limits[ $scope ], (array) apply_filters( 'community_tour_media_storage_limits', $limits[ $scope ], $scope ) );
    }

    private static function scopes( $user_id, $tour_id ) {
        global $wpdb;
        return array(
            'user' => array(
                'where' => $wpdb->prepare( 'user_id = %d', $user_id ),
                'full'  => 'You have used all the space for your photos and videos. Please ask the organiser of the tour for more.',
            ),
            'tour' => array(
                'where' => $wpdb->prepare( 'tour_id = %d', $tour_id ),
                'full'  => 'This tour has used all its space for photos and videos. Please ask the organiser of the tour for more.',
            ),
            'site' => array(
                'where' => '1=1',
                'full'  => 'This site has used all its space for photos and videos. Please tell the organiser of the tour.',
            ),
        );
    }

    public function check_storage_quota( $incoming_bytes, $tour_id ) {
        global $wpdb;
        foreach ( self::scopes( (int) get_current_user_id(), (int) $tour_id ) as $scope => $details ) {
            $limits = self::limits( $scope );
            $usage = $wpdb->get_row(
                "SELECT COUNT(*) AS item_count, COALESCE(SUM(file_size), 0) AS byte_count
                FROM {$wpdb->prefix}ct_media
                WHERE {$details['where']}",
                ARRAY_A
            );
            if (
                (int) ( $usage['item_count'] ?? 0 ) >= $limits['items']
                || (int) ( $usage['byte_count'] ?? 0 ) + max( 0, (int) $incoming_bytes ) > $limits['bytes']
            ) {
                return new WP_Error( $scope . '_media_quota_exceeded', $details['full'], array( 'status' => 413 ) );
            }
        }

        return true;
    }

    public function upload_reservation_key( $user_id, $tour_id, $upload_id, $file_name ) {
        return hash(
            'sha256',
            implode(
                '|',
                array(
                    (string) get_current_blog_id(),
                    (string) max( 0, (int) $user_id ),
                    (string) max( 0, (int) $tour_id ),
                    (string) $upload_id,
                    (string) $file_name,
                )
            )
        );
    }

    private function ensure_upload_reservation_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'ct_upload_reservations';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists === $table ) {
            return true;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            reservation_key char(64) NOT NULL,
            upload_id varchar(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            tour_id mediumint(9) unsigned NOT NULL DEFAULT 0,
            file_name varchar(255) NOT NULL,
            expected_bytes bigint unsigned NOT NULL,
            received_bytes bigint unsigned NOT NULL DEFAULT 0,
            expires_at bigint unsigned NOT NULL,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (reservation_key),
            KEY reservation_user (user_id, expires_at),
            KEY reservation_tour (tour_id, expires_at),
            KEY reservation_expiry (expires_at)
        ) {$charset_collate};";
        dbDelta( $sql );

        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists !== $table ) {
            return new WP_Error(
                'upload_reservation_unavailable',
                __( 'Upload reservations are temporarily unavailable.', 'community-tour' ),
                array( 'status' => 503 )
            );
        }

        return true;
    }

    private function acquire_upload_reservation_lock() {
        global $wpdb;
        $lock_name = 'ct_upload_reservation_' . substr( hash( 'sha256', home_url( '/' ) ), 0, 32 );
        $acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
        if ( 1 !== $acquired ) {
            return new WP_Error(
                'upload_reservation_busy',
                __( 'The site is busy. Please try again in a moment.', 'community-tour' ),
                array( 'status' => 503, 'retry_after' => 5 )
            );
        }
        return $lock_name;
    }

    private function release_upload_reservation_lock( $lock_name ) {
        global $wpdb;
        if ( is_string( $lock_name ) && '' !== $lock_name ) {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    public function reserve_chunked_upload( $reservation_key, $upload_id, $file_name, $user_id, $tour_id, $expected_bytes ) {
        global $wpdb;
        $ready = $this->ensure_upload_reservation_table();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }

        $lock_name = $this->acquire_upload_reservation_lock();
        if ( is_wp_error( $lock_name ) ) {
            return $lock_name;
        }

        $table = $wpdb->prefix . 'ct_upload_reservations';
        try {
            $now = time();
            // Only called for a new upload, so an entry with the same key is
            // left over from one whose parts are gone.
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %d OR reservation_key = %s", $now, $reservation_key ) );

            // The time of the last part follows from the time of expiry.
            $active_since = $now + self::PART_UPLOAD_TTL - self::ACTIVE_SECONDS;
            foreach ( self::scopes( (int) $user_id, (int) $tour_id ) as $scope => $details ) {
                $limits = self::limits( $scope );
                $reserved = $wpdb->get_row(
                    "SELECT COALESCE(SUM(expires_at >= {$active_since}), 0) AS active_count,
                        COALESCE(SUM(IF(expires_at >= {$active_since}, expected_bytes, received_bytes)), 0) AS byte_count
                    FROM {$table}
                    WHERE {$details['where']}",
                    ARRAY_A
                );
                if ( (int) ( $reserved['active_count'] ?? 0 ) >= $limits['active'] ) {
                    return new WP_Error(
                        'too_many_active_uploads',
                        __( 'Too many files are being uploaded at the same moment. Please wait a little.', 'community-tour' ),
                        array( 'status' => 429, 'retry_after' => 15 )
                    );
                }
                $stored_bytes = (int) $wpdb->get_var(
                    "SELECT COALESCE(SUM(file_size), 0)
                    FROM {$wpdb->prefix}ct_media
                    WHERE {$details['where']}"
                );
                if ( $stored_bytes + (int) ( $reserved['byte_count'] ?? 0 ) + (int) $expected_bytes > $limits['bytes'] ) {
                    return new WP_Error( $scope . '_media_quota_exceeded', $details['full'], array( 'status' => 413 ) );
                }
            }

            $inserted = $wpdb->insert(
                $table,
                array(
                    'reservation_key' => $reservation_key,
                    'upload_id'       => $upload_id,
                    'user_id'        => $user_id,
                    'tour_id'        => $tour_id,
                    'file_name'      => $file_name,
                    'expected_bytes' => $expected_bytes,
                    'received_bytes' => 0,
                    'expires_at'     => $now + self::PART_UPLOAD_TTL,
                    'updated_at'     => current_time( 'mysql' ),
                ),
                array( '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%d', '%s' )
            );
            if ( false === $inserted ) {
                return new WP_Error(
                    'upload_reservation_failed',
                    __( 'Could not reserve upload capacity.', 'community-tour' ),
                    array( 'status' => 503 )
                );
            }
            return true;
        } finally {
            $this->release_upload_reservation_lock( $lock_name );
        }
    }

    public function update_chunked_upload_reservation( $reservation_key, $received_bytes ) {
        global $wpdb;
        $updated = $wpdb->update(
            $wpdb->prefix . 'ct_upload_reservations',
            array(
                'received_bytes' => max( 0, (int) $received_bytes ),
                'expires_at'     => time() + self::PART_UPLOAD_TTL,
                'updated_at'     => current_time( 'mysql' ),
            ),
            array( 'reservation_key' => $reservation_key ),
            array( '%d', '%d', '%s' ),
            array( '%s' )
        );
        return false !== $updated;
    }

    public function release_chunked_upload_reservation( $reservation_key ) {
        global $wpdb;
        if ( is_string( $reservation_key ) && preg_match( '/^[a-f0-9]{64}$/', $reservation_key ) ) {
            $wpdb->delete(
                $wpdb->prefix . 'ct_upload_reservations',
                array( 'reservation_key' => $reservation_key ),
                array( '%s' )
            );
        }
    }

    /** Ends the unfinished uploads of a person, with the parts that have arrived. */
    public function delete_uploads_of_person( $user_id, $directory ) {
        global $wpdb;
        $keys = array_column( Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT reservation_key FROM {$wpdb->prefix}ct_upload_reservations WHERE user_id = %d", $user_id ) ), 'reservation_key' );
        foreach ( preg_grep( '/^[a-f0-9]{64}$/', $keys ) as $key ) {
            foreach ( array( '.part', '.json' ) as $ending ) {
                if ( is_file( "{$directory}/{$key}{$ending}" ) ) {
                    @unlink( "{$directory}/{$key}{$ending}" );
                }
            }
            $this->release_chunked_upload_reservation( $key );
        }
        return count( $keys );
    }

    /**
     * Remove what is left of uploads that nobody continued.
     */
    public function cleanup_stale_upload_parts( $directory ) {
        $directory = trailingslashit( wp_normalize_path( (string) $directory ) );
        foreach ( array_merge( glob( $directory . '*.part' ) ?: array(), glob( $directory . '*.json' ) ?: array() ) as $file ) {
            if ( is_file( $file ) && (int) @filemtime( $file ) < time() - self::PART_UPLOAD_TTL ) {
                @unlink( $file );
            }
        }
    }
}
