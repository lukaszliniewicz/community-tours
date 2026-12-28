<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-storage.php';
require_once __DIR__ . '/class-media-lookup-service.php';
require_once __DIR__ . '/class-media-usage-service.php';

/**
 * Deletes photos and videos that people no longer want on a tour.
 *
 * Members have no photo library, so a photo goes with the last story that shows it. It stays when
 * something else uses it, when it has a star, or when somebody else sent it: organisers can still
 * delete it in the library.
 */
class Community_Tour_Photo_Removal_Service {
    /** @return array<int, array> The uploads a story names, by their id. */
    public static function photos_of_story( $story ) {
        $lookup = new Community_Tour_Media_Lookup_Service();
        $rows = array_map( array( $lookup, 'find_media_row_for_url' ), explode( ',', (string) ( $story['photo_url'] ?? '' ) ) );
        foreach ( Community_Tour_Media_Storage::metadata_array( $story['media'] ?? '' ) as $file ) {
            $id = absint( is_array( $file ) ? ( $file['media_id'] ?? $file['id'] ?? 0 ) : 0 );
            $rows[] = $id ? $lookup->find_media_row_by_id( $id ) : $lookup->find_media_row_for_url( $file['url'] ?? '' );
        }

        return array_column( array_filter( $rows ), null, 'id' );
    }

    /**
     * @param array[] $stories Stories and replies that have just been deleted.
     * @return int How many of their photos stay.
     */
    public static function delete_with_stories( $stories ) {
        $photos = array();
        $own = array();
        foreach ( $stories as $story ) {
            $of_story = self::photos_of_story( $story );
            $photos += $of_story;
            $own += self::sent_for( $of_story, $story['user_id'] );
        }

        return count( $photos ) - self::delete_unused( $own );
    }

    /**
     * Only what the person took out: a photo that is missing because the page was older than the
     * story is not deleted.
     *
     * @param array $before The story as it was.
     * @param array $after  The same story as it is saved now.
     * @param int[] $removed_media_ids
     * @return int How many of the photos that were taken out stay.
     */
    public static function delete_after_edit( $before, $after, $removed_media_ids ) {
        $removed = array_intersect_key(
            array_diff_key( self::photos_of_story( $before ), self::photos_of_story( $after ) ),
            array_flip( $removed_media_ids )
        );

        return count( $removed ) - self::delete_unused( self::sent_for( $removed, $before['user_id'] ) );
    }

    /** @return array<string, string> What the places that can use a photo are called, by table. */
    private static function place_names() {
        return array(
            'ct_tours'              => _x( 'the tour itself', 'in the list of places that use a photo', 'community-tour' ),
            'ct_tour_days'          => _x( 'a day', 'in the list of places that use a photo', 'community-tour' ),
            'ct_tour_stops'         => _x( 'a stop', 'in the list of places that use a photo', 'community-tour' ),
            'ct_stories'            => _x( 'a story', 'in the list of places that use a photo', 'community-tour' ),
            'ct_docs'               => _x( 'a help page', 'in the list of places that use a photo', 'community-tour' ),
            'ct_docs_media'         => _x( 'a help page', 'in the list of places that use a photo', 'community-tour' ),
            'ct_story_batch_drafts' => _x( 'a draft of a story', 'in the list of places that use a photo', 'community-tour' ),
        );
    }

    /** @return true|WP_Error Refuses to delete what is still used, and says where that is. */
    public static function delete_from_library( $row ) {
        global $wpdb;
        try {
            $places = Community_Tour_Media_Usage_Service::find_places( $row );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return new WP_Error( 'media_not_checked', __( 'It could not be checked whether something still uses this, so it was not deleted. Please try again in a few minutes.', 'community-tour' ), array( 'status' => 503 ) );
        }
        if ( $places ) {
            $names = array();
            foreach ( $places as $place ) {
                $is_elsewhere = $place['tour_id'] > 0 && (int) $row['tour_id'] > 0 && $place['tour_id'] !== (int) $row['tour_id'];
                $name = self::place_names()[ $place['table'] ];
                /* translators: %s: a place that uses a photo, for example "a day" */
                $names[] = $is_elsewhere ? sprintf( __( '%s (in another tour)', 'community-tour' ), $name ) : $name;
            }
            return new WP_Error(
                'media_in_use',
                /* translators: %s: where it is used, for example "a day and a story" */
                sprintf( __( 'This is still used, so it was not deleted. Take it out there first: %s', 'community-tour' ), wp_sprintf( '%l', array_values( array_unique( $names ) ) ) ),
                array( 'status' => 409 )
            );
        }

        $removed = Community_Tour_Media_Storage::delete_row_files( $row );
        if ( is_wp_error( $removed ) || ! $wpdb->delete( "{$wpdb->prefix}ct_media", array( 'id' => (int) $row['id'] ) ) ) {
            self::log( $row, $removed );
            return new WP_Error( 'media_not_deleted', __( 'The file could not be deleted. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }
        return true;
    }

    /**
     * Whoever sent a photo in somebody else's name, or lent it from the library, keeps it. Photos
     * without an owner are left over from a person who was erased.
     */
    private static function sent_for( $photos, $author_id ) {
        return array_filter(
            $photos,
            static fn( $row ) => empty( $row['is_protected'] ) && in_array( (int) $row['user_id'], array( 0, (int) $author_id, get_current_user_id() ), true )
        );
    }

    /**
     * The story is saved or deleted already, so a photo that cannot be deleted only stays in the library.
     *
     * @return int How many were deleted.
     */
    private static function delete_unused( $rows ) {
        if ( ! $rows ) {
            return 0;
        }
        global $wpdb;
        try {
            $in_use = Community_Tour_Media_Usage_Service::find_in_use( $rows );
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return 0;
        }

        $deleted = 0;
        foreach ( array_diff_key( $rows, $in_use ) as $id => $row ) {
            $removed = Community_Tour_Media_Storage::delete_row_files( $row );
            if ( is_wp_error( $removed ) || ! $wpdb->delete( "{$wpdb->prefix}ct_media", array( 'id' => (int) $id ) ) ) {
                self::log( $row, $removed );
                continue;
            }
            $deleted++;
        }
        return $deleted;
    }

    private static function log( $row, $result ) {
        error_log( sprintf( 'Community Tour: photo %1$d could not be deleted. %2$s', $row['id'], is_wp_error( $result ) ? $result->get_error_message() : $GLOBALS['wpdb']->last_error ) );
    }
}
