<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Database adapter for documentation media records.
 */
class Community_Tour_Docs_Media_Repository {
    public function find_by_id( $id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_docs_media WHERE id = %d", (int) $id ),
            ARRAY_A
        );
    }

    public function find_by_slot( $scope, $tour_id, $placeholder_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_docs_media WHERE scope = %s AND tour_id = %d AND placeholder_id = %s",
                $scope,
                (int) $tour_id,
                $placeholder_id
            ),
            ARRAY_A
        );
    }

    public function list_for_tour( $tour_id ) {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_docs_media
                WHERE scope = 'tour' AND tour_id = %d
                ORDER BY id ASC",
                (int) $tour_id
            ),
            ARRAY_A
        );
    }

    public function insert( $data ) {
        global $wpdb;
        $inserted = $wpdb->insert( $wpdb->prefix . 'ct_docs_media', $data );
        return false === $inserted ? 0 : (int) $wpdb->insert_id;
    }

    public function update( $id, $data ) {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'ct_docs_media',
            $data,
            array( 'id' => (int) $id )
        );
    }

    public function delete( $id ) {
        global $wpdb;
        $deleted = $wpdb->delete(
            $wpdb->prefix . 'ct_docs_media',
            array( 'id' => (int) $id ),
            array( '%d' )
        );

        return false !== $deleted && $deleted > 0;
    }

    public function delete_tour_rows( $tour_id ) {
        global $wpdb;
        return false !== $wpdb->delete(
            $wpdb->prefix . 'ct_docs_media',
            array( 'scope' => 'tour', 'tour_id' => (int) $tour_id ),
            array( '%s', '%d' )
        );
    }
}
