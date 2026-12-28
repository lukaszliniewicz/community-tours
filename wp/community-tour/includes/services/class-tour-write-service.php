<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-tour-limits.php';

/**
 * Stops a change to a tour, so that nothing of it is saved.
 */
final class Community_Tour_Tour_Write_Exception extends RuntimeException {
    public readonly WP_Error $error;

    public function __construct( WP_Error $error ) {
        parent::__construct( $error->get_error_message() );
        $this->error = $error;
    }
}

/**
 * Every change to a tour, its days, stops or route lines goes through change_tour(): one at a time
 * for each tour, saved completely or not at all, and counted by the revision of the tour.
 */
final class Community_Tour_Tour_Write_Service {
    /**
     * @param int|null $expected_revision The revision the change was based on; null skips the check.
     * @param callable $change            Receives the new revision. See transaction().
     * @return mixed|WP_Error
     */
    public static function change_tour( $tour_id, $expected_revision, callable $change ) {
        return self::transaction(
            static function() use ( $tour_id, $expected_revision, $change ) {
                global $wpdb;
                $tours = self::select( $wpdb->prepare( "SELECT id, revision FROM {$wpdb->prefix}ct_tours WHERE id = %d FOR UPDATE", $tour_id ) );
                if ( empty( $tours ) ) {
                    self::fail( 'not_found', __( 'This tour no longer exists, so nothing was saved.', 'community-tour' ), 404 );
                }
                $revision = (int) $tours[0]['revision'];
                if ( null !== $expected_revision && (int) $expected_revision !== $revision ) {
                    throw new Community_Tour_Tour_Write_Exception(
                        new WP_Error(
                            'tour_changed',
                            __( 'Somebody else has saved changes to this tour since you opened it, so your version was not saved. What you typed is still here.', 'community-tour' ),
                            array( 'status' => 409, 'current_revision' => $revision )
                        )
                    );
                }

                $result = $change( $revision + 1 );
                self::query( $wpdb->prepare( "UPDATE {$wpdb->prefix}ct_tours SET revision = %d WHERE id = %d", $revision + 1, $tour_id ), __( 'Tour', 'community-tour' ) );

                return $result;
            }
        );
    }

    /**
     * @param callable $change Its result is returned. An exception undoes everything it wrote.
     * @return mixed|WP_Error
     */
    public static function transaction( callable $change ) {
        global $wpdb;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return self::database_error( __( 'Tour', 'community-tour' ) );
        }

        try {
            $result = $change();
            self::query( 'COMMIT', __( 'Tour', 'community-tour' ) );

            return $result;
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            $wpdb->query( 'ROLLBACK' );
            return $exception->error;
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            throw $error;
        }
    }

    /**
     * @return never
     */
    public static function fail( $code, $message, $status ) {
        throw new Community_Tour_Tour_Write_Exception( new WP_Error( $code, $message, array( 'status' => $status ) ) );
    }

    /**
     * @param string $subject Translated name of what is being saved.
     */
    public static function database_error( $subject ) {
        global $wpdb;
        error_log( "Community Tour database error ({$subject}): {$wpdb->last_error}" );

        return new WP_Error(
            'database_error',
            sprintf(
                /* translators: %s: name of what was being saved, for example "Day 2" */
                __( '%s: this could not be saved because the database refused it, so nothing was changed.', 'community-tour' ),
                $subject
            ) . ' ' . __( 'Please try again in a few minutes. If it keeps happening, tell the site administrator.', 'community-tour' ),
            array( 'status' => 503 )
        );
    }

    /**
     * Unlike wpdb, tells a failed query from one that finds nothing.
     *
     * @return array<int, array<string, string|null>>
     */
    public static function select( $sql ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a wrapper; the callers prepare what they pass
        $rows = $wpdb->get_results( $sql, ARRAY_A );
        if ( '' !== $wpdb->last_error ) {
            throw new Community_Tour_Tour_Write_Exception( self::database_error( __( 'Tour', 'community-tour' ) ) );
        }

        return $rows;
    }

    public static function query( $sql, $subject ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a wrapper; the callers prepare what they pass
        $result = $wpdb->query( $sql );
        if ( false === $result ) {
            throw new Community_Tour_Tour_Write_Exception( self::database_error( $subject ) );
        }

        return $result;
    }

    /**
     * @return int The new id.
     */
    public static function insert( $table, $row, $subject ) {
        global $wpdb;
        self::check_limits( $table, $row, $subject );
        if ( false === $wpdb->insert( $wpdb->prefix . $table, $row ) ) {
            throw new Community_Tour_Tour_Write_Exception( self::database_error( $subject ) );
        }

        return (int) $wpdb->insert_id;
    }

    public static function update( $table, $id, $row, $subject ) {
        global $wpdb;
        self::check_limits( $table, $row, $subject );
        if ( false === $wpdb->update( $wpdb->prefix . $table, $row, array( 'id' => $id ) ) ) {
            throw new Community_Tour_Tour_Write_Exception( self::database_error( $subject ) );
        }
    }

    private static function check_limits( $table, $row, $subject ) {
        $checked = Community_Tour_Tour_Limits::check( $table, $row, $subject );
        if ( is_wp_error( $checked ) ) {
            throw new Community_Tour_Tour_Write_Exception( $checked );
        }
    }

    /**
     * Stops a day would lose are removed first: a foreign key may delete them along with it.
     */
    public static function delete_days( $day_ids ) {
        global $wpdb;
        if ( empty( $day_ids ) ) {
            return;
        }
        $ids = self::id_list( $day_ids );
        self::delete_stops( array_column( self::select( "SELECT id FROM {$wpdb->prefix}ct_tour_stops WHERE day_id IN ({$ids})" ), 'id' ) );
        self::query( "DELETE FROM {$wpdb->prefix}ct_tour_days WHERE id IN ({$ids})", __( 'Itinerary', 'community-tour' ) );
    }

    /**
     * Stories and bookmarks of a deleted stop belong to the people who made them, so they stay with
     * the tour, at the place where the stop was.
     */
    public static function delete_stops( $stop_ids ) {
        global $wpdb;
        if ( empty( $stop_ids ) ) {
            return;
        }
        $ids = self::id_list( $stop_ids );
        foreach ( array( 'ct_stories', 'ct_tour_bookmarks' ) as $table ) {
            self::query(
                "UPDATE {$wpdb->prefix}{$table} item
                INNER JOIN {$wpdb->prefix}ct_tour_stops stop ON stop.id = item.stop_id
                SET item.lat = stop.latitude, item.lng = stop.longitude
                WHERE item.stop_id IN ({$ids}) AND item.lat IS NULL
                    AND NOT (stop.latitude = 0 AND stop.longitude = 0)",
                __( 'Itinerary', 'community-tour' )
            );
        }
        self::query( "UPDATE {$wpdb->prefix}ct_stories SET stop_id = 0 WHERE stop_id IN ({$ids})", __( 'Itinerary', 'community-tour' ) );
        self::query( "UPDATE {$wpdb->prefix}ct_tour_bookmarks SET stop_id = NULL WHERE stop_id IN ({$ids})", __( 'Itinerary', 'community-tour' ) );
        self::query( "DELETE FROM {$wpdb->prefix}ct_route_legs WHERE origin_stop_id IN ({$ids}) OR destination_stop_id IN ({$ids})", __( 'Itinerary', 'community-tour' ) );
        self::query( "DELETE FROM {$wpdb->prefix}ct_tour_stops WHERE id IN ({$ids})", __( 'Itinerary', 'community-tour' ) );
    }

    /**
     * Gives days or stops the positions 1, 2, 3 and so on, with one of them moved if asked.
     *
     * @param string   $table    'ct_tour_days' or 'ct_tour_stops'.
     * @param int      $owner_id The tour of the days, or the day of the stops.
     * @param int|null $moved_id
     * @param int|null $position Where the moved one goes, from 1. Null means the end.
     */
    public static function renumber( $table, $owner_id, $moved_id = null, $position = null ) {
        global $wpdb;
        list( $owner, $order ) = 'ct_tour_days' === $table ? array( 'tour_id', 'day_number' ) : array( 'day_id', 'sort_order' );
        $current = array_column(
            self::select( $wpdb->prepare( "SELECT id, {$order} AS position FROM {$wpdb->prefix}{$table} WHERE {$owner} = %d ORDER BY {$order}, id", $owner_id ) ),
            'position',
            'id'
        );
        $ids = array_keys( $current );
        if ( null !== $moved_id ) {
            $ids = array_values( array_diff( $ids, array( $moved_id ) ) );
            array_splice( $ids, null === $position ? count( $ids ) : max( 0, $position - 1 ), 0, array( $moved_id ) );
        }
        foreach ( $ids as $index => $id ) {
            if ( (int) $current[ $id ] !== $index + 1 ) {
                self::update( $table, $id, array( $order => $index + 1 ), __( 'Itinerary', 'community-tour' ) );
            }
        }
    }

    /**
     * Stores the lines given, by 'origin_destination' stop ids, and leaves all others as they are.
     * Lines are kept when their stops are no longer neighbours, so that moving a day there and back
     * does not cost anybody a drawing. Lines to stops of another tour are ignored.
     */
    public static function save_route_legs( $tour_id, $legs ) {
        global $wpdb;
        $stops = array_flip( array_column( self::select( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ct_tour_stops WHERE tour_id = %d", $tour_id ) ), 'id' ) );
        foreach ( $legs as $key => $leg ) {
            list( $origin, $destination ) = array_map( 'intval', explode( '_', $key ) ) + array( 0, 0 );
            // @phpstan-ignore isset.offset, isset.offset (PHP makes integer keys of the ids, which are numeric strings)
            if ( ! isset( $stops[ $origin ], $stops[ $destination ] ) ) {
                continue;
            }
            // @phpstan-ignore deadCode.unreachable (follows from the keys above)
            self::query(
                $wpdb->prepare(
                    "INSERT INTO {$wpdb->prefix}ct_route_legs (tour_id, origin_stop_id, destination_stop_id, mode, distance, geometry)
                    VALUES (%d, %d, %d, %s, %f, %s)
                    ON DUPLICATE KEY UPDATE tour_id = VALUES(tour_id), mode = VALUES(mode), distance = VALUES(distance), geometry = VALUES(geometry)",
                    $tour_id,
                    $origin,
                    $destination,
                    $leg['mode'],
                    $leg['distance'],
                    $leg['geometry']
                ),
                __( 'Route line', 'community-tour' )
            );
        }
    }

    private static function id_list( $ids ) {
        return implode( ',', array_map( 'intval', $ids ) );
    }
}
