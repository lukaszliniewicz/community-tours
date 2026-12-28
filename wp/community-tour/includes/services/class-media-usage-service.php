<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-reference-service.php';
require_once __DIR__ . '/class-tour-write-service.php';

/**
 * Finds the tours, stories, help pages and drafts that use an uploaded file, before it is deleted.
 * A place that cannot be read throws Community_Tour_Tour_Write_Exception, so no file is mistaken
 * for unused.
 */
class Community_Tour_Media_Usage_Service {
    /** Columns that show a file as a picture, and columns whose text may contain its address. */
    private const PLACES = array(
        'ct_tours'              => array( 'loading_bg_url, loading_icon_url', 'description, ack_message, documents, content_sections, route_geometry' ),
        'ct_tour_days'          => array( 'image_url', 'description' ),
        'ct_tour_stops'         => array( 'image_url, media', 'description, documents, content_sections' ),
        'ct_stories'            => array( 'photo_url, media', 'content' ),
        'ct_docs'               => array( "''", 'markdown' ),
        'ct_docs_media'         => array( "''", 'file_url, poster_url, caption, annotations' ),
        'ct_story_batch_drafts' => array( "''", 'state' ),
    );

    /**
     * Copies of a tour use the photos of the original. A tour that shows one as a picture takes it
     * over. Texts are not checked when they are saved, so an address in a text only keeps the file:
     * without a tour the photo stays closed to visitors. Help pages and drafts keep it as well.
     *
     * @param int $except_tour_id A tour that is being deleted, so what it uses does not count.
     * @return array<int, int> The id of the tour that takes the file over or 0, by media id.
     */
    public static function find_in_use( $media_rows, $except_tour_id = 0 ) {
        global $wpdb;
        if ( empty( $media_rows ) ) {
            return array();
        }
        $pictures = array();
        $texts = '';
        foreach ( self::read_places( $except_tour_id ) as $place ) {
            $pictures[ $place['tour_id'] ] = ( $pictures[ $place['tour_id'] ] ?? '' ) . "\n" . $place['pictures'];
            $texts .= "\n" . $place['texts'];
        }

        $drafts = Community_Tour_Tour_Write_Service::select( $wpdb->prepare( "SELECT media_ids FROM {$wpdb->prefix}ct_story_batch_drafts WHERE tour_id <> %d", $except_tour_id ) );
        $drafted = array_flip( wp_parse_id_list( implode( ',', array_column( $drafts, 'media_ids' ) ) ) );

        $used = array();
        foreach ( $media_rows as $row ) {
            $names_row = self::matcher( $row );
            $owners = array_keys( array_filter( $pictures, $names_row ) );
            if ( $owners || isset( $drafted[ (int) $row['id'] ] ) || $names_row( $texts ) ) {
                $used[ (int) $row['id'] ] = $owners[0] ?? 0;
            }
        }

        return $used;
    }

    /** @return array[] The table and the tour of every place that uses the file. */
    public static function find_places( $row ) {
        global $wpdb;
        $names_row = self::matcher( $row );
        $places = array();
        foreach ( self::read_places() as $place ) {
            if ( $names_row( $place['pictures'] ) || $names_row( $place['texts'] ) ) {
                $places[] = array( 'table' => $place['table'], 'tour_id' => $place['tour_id'] );
            }
        }
        foreach ( Community_Tour_Tour_Write_Service::select( "SELECT tour_id, media_ids FROM {$wpdb->prefix}ct_story_batch_drafts" ) as $draft ) {
            if ( in_array( (int) $row['id'], wp_parse_id_list( (string) $draft['media_ids'] ), true ) ) {
                $places[] = array( 'table' => 'ct_story_batch_drafts', 'tour_id' => (int) $draft['tour_id'] );
            }
        }

        return $places;
    }

    private static function matcher( $row ) {
        $patterns = Community_Tour_Media_Reference_Service::reference_patterns_for_row( $row );
        return static fn( $content ) => (bool) array_filter( $patterns, static fn( $pattern ) => str_contains( $content, $pattern ) );
    }

    /** Every row that can show or name an uploaded file. */
    private static function read_places( $except_tour_id = 0 ) {
        global $wpdb;
        foreach ( self::PLACES as $table => $columns ) {
            $owner = 'ct_tours' === $table ? 'id' : 'tour_id';
            $rows = Community_Tour_Tour_Write_Service::select(
                $wpdb->prepare(
                    "SELECT {$owner} AS tour_id, CONCAT_WS(' ', {$columns[0]}) AS pictures, CONCAT_WS(' ', {$columns[1]}) AS texts
                    FROM {$wpdb->prefix}{$table} WHERE %d = 0 OR {$owner} <> %d",
                    $except_tour_id,
                    $except_tour_id
                )
            );
            foreach ( $rows as $row ) {
                yield array(
                    'table'    => $table,
                    'tour_id'  => (int) $row['tour_id'],
                    'pictures' => str_replace( '\\/', '/', $row['pictures'] ),
                    'texts'    => str_replace( '\\/', '/', $row['texts'] ),
                );
            }
        }
    }
}
