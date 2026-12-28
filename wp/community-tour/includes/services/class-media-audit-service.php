<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Maintenance reports for WP-CLI. Nothing is changed without --write.
 */
class Community_Tour_Media_Audit_Service {
    /**
     * Where media addresses are stored, by the name used in the options.
     */
    private const RECORDS = array(
        'tour'  => array( 'table' => 'ct_tours', 'tour_id' => 'id', 'images' => 'loading_bg_url', 'media' => '' ),
        'day'   => array( 'table' => 'ct_tour_days', 'tour_id' => 'tour_id', 'images' => 'image_url', 'media' => '' ),
        'stop'  => array( 'table' => 'ct_tour_stops', 'tour_id' => 'tour_id', 'images' => 'image_url', 'media' => 'media' ),
        'story' => array( 'table' => 'ct_stories', 'tour_id' => 'tour_id', 'images' => 'photo_url', 'media' => 'media' ),
    );
    private const MAX_SAMPLES = 15;

    private static function bounded_limit( $args ) {
        return max( 1, min( 500, (int) ( $args['limit'] ?? 50 ) ) );
    }

    /**
     * Rewrite stored media addresses in the form used today. A record that
     * would lose a photo, or that cannot be read, is reported and left alone.
     */
    public static function normalize_media_records( $args = array() ) {
        global $wpdb;
        $limit = self::bounded_limit( $args );
        $write = ! empty( $args['write'] );
        $upload_service = new Community_Tour_Upload_Service();
        $stats = array(
            'success'         => true,
            'dry_run'         => ! $write,
            'next_cursor'     => array(),
            'done_by_table'   => array(),
            'rows_scanned'    => array(),
            'rows_to_change'  => array(),
            'write_failures'  => 0,
            'rows_left_alone' => array(),
            'samples'         => array(),
        );

        foreach ( self::RECORDS as $name => $record ) {
            $cursor = max( 0, (int) ( $args[ $name . '_cursor' ] ?? ( $args['cursor'] ?? 0 ) ) );
            $media_column = '' !== $record['media'] ? $record['media'] : "''";
            $rows = (array) $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, {$record['tour_id']} AS tour_id, {$record['images']} AS images, {$media_column} AS media
                    FROM {$wpdb->prefix}{$record['table']}
                    WHERE id > %d
                    ORDER BY id ASC
                    LIMIT %d",
                    $cursor,
                    $limit
                ),
                ARRAY_A
            );
            $stats['next_cursor'][ $name ] = $rows ? (int) end( $rows )['id'] : $cursor;
            $stats['done_by_table'][ $name ] = count( $rows ) < $limit;
            $stats['rows_scanned'][ $name ] = count( $rows );
            $stats['rows_to_change'][ $name ] = 0;

            foreach ( $rows as $row ) {
                $updates = self::normalized_fields( $upload_service, $record, $row );
                $where = array( 'table' => $record['table'], 'id' => (int) $row['id'] );
                if ( is_wp_error( $updates ) ) {
                    $stats['rows_left_alone'][] = $where + array( 'reason' => $updates->get_error_message() );
                    continue;
                }
                if ( empty( $updates ) ) {
                    continue;
                }

                $stats['rows_to_change'][ $name ]++;
                if ( count( $stats['samples'] ) < self::MAX_SAMPLES ) {
                    $stats['samples'][] = $where + array( 'fields' => array_keys( $updates ) );
                }
                if ( $write && false === $wpdb->update( $wpdb->prefix . $record['table'], $updates, array( 'id' => (int) $row['id'] ) ) ) {
                    $stats['success'] = false;
                    $stats['write_failures']++;
                }
            }
        }
        $stats['done'] = ! in_array( false, $stats['done_by_table'], true );
        return $stats;
    }

    /**
     * @return array|WP_Error The columns to change.
     */
    private static function normalized_fields( $upload_service, $record, $row ) {
        $updates = array();
        $upload_service->take_rejected_media();

        $images = (string) $row['images'];
        $canonical_images = $upload_service->canonicalize_image_url_list( $images, (int) $row['tour_id'], true );
        if ( self::split_urls( $images ) !== self::split_urls( $canonical_images ) ) {
            $updates[ $record['images'] ] = $canonical_images;
        }

        $media = trim( (string) $row['media'] );
        if ( '' !== $media ) {
            $items = json_decode( $media, true );
            if ( ! is_array( $items ) ) {
                return new WP_Error( 'unreadable_media', __( 'The list of media cannot be read.', 'community-tour' ) );
            }
            $canonical_media = $upload_service->canonicalize_media_payload_for_storage( $items, (int) $row['tour_id'], true );
            $canonical_items = (array) json_decode( $canonical_media, true );
            if ( count( $canonical_items ) !== count( $items ) ) {
                return new WP_Error( 'media_would_be_lost', __( 'An item in the list of media would be lost.', 'community-tour' ) );
            }
            if ( $canonical_items !== $items ) {
                $updates[ $record['media'] ] = $canonical_media;
            }
        }

        return $upload_service->take_rejected_media()
            ? new WP_Error( 'media_would_be_lost', __( 'A photo is no longer registered and would be lost.', 'community-tour' ) )
            : $updates;
    }

    private static function split_urls( $urls ) {
        return array_values( array_filter( array_map( 'trim', explode( ',', $urls ) ), static fn( $part ) => '' !== $part ) );
    }

    /**
     * Count what is stored, and find files that are missing.
     */
    public static function audit_media( $args = array() ) {
        global $wpdb;
        $limit = self::bounded_limit( $args );
        $cursor = max( 0, (int) ( $args['cursor'] ?? 0 ) );
        $write = ! empty( $args['write'] );
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}ct_media WHERE id > %d ORDER BY id ASC LIMIT %d", $cursor, $limit ),
            ARRAY_A
        );
        $stats = array(
            'success'                    => true,
            'dry_run'                    => ! $write,
            'cursor'                     => $cursor,
            'next_cursor'                => $rows ? (int) end( $rows )['id'] : $cursor,
            'done'                       => count( $rows ) < $limit,
            'media_scanned'              => count( $rows ),
            'kept_elsewhere'             => 0,
            'missing_files'              => 0,
            'unsupported_or_video'       => 0,
            'derivatives_ready'          => 0,
            'derivatives_to_make'        => 0,
            'variant_registries_found'   => 0,
            'variant_registries_written' => 0,
            'samples'                    => array(),
        );

        foreach ( $rows as $row ) {
            if ( ! Community_Tour_Media_Storage::is_stored_here( $row ) ) {
                $stats['kept_elsewhere']++;
                continue;
            }
            $path = Community_Tour_Media_Storage::source_path_for_row( $row );
            if ( is_wp_error( $path ) ) {
                $stats['missing_files']++;
                if ( count( $stats['samples'] ) < self::MAX_SAMPLES ) {
                    $stats['samples'][] = array( 'id' => (int) $row['id'], 'error' => $path->get_error_code() );
                }
                continue;
            }
            if ( ! Community_Tour_Media_Derivative_Service::supports_source_mime( $row['mime_type'] ) ) {
                $stats['unsupported_or_video']++;
                continue;
            }

            $stats[ Community_Tour_Media_Derivative_Service::needs_refresh( $row ) ? 'derivatives_to_make' : 'derivatives_ready' ]++;
            $variants = self::unrecorded_variants( $row, $path );
            if ( ! empty( $variants ) ) {
                $stats['variant_registries_found']++;
                if ( $write ) {
                    Community_Tour_Media_Derivative_Service::update_derivative_state( (int) $row['id'], array( 'legacy_variants' => $variants ) );
                    $stats['variant_registries_written']++;
                }
            }
        }

        if ( class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
            $docs_stats = Community_Tour_Docs_Media_Derivative_Service::scan_and_queue_media( min( 50, $limit ), $cursor, true, false );
            foreach ( array( 'docs_media_scanned', 'docs_media_current', 'docs_media_needing_derivative_backfill', 'docs_media_unsupported_or_video', 'docs_media_missing_local_file' ) as $key ) {
                $stats[ $key ] = (int) ( $docs_stats[ $key ] ?? 0 );
            }
        }

        return $stats;
    }

    /**
     * Smaller copies next to a public file from before media became private,
     * so that they are deleted together with it.
     */
    private static function unrecorded_variants( $row, $path ) {
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        if ( ! empty( $metadata['storage'] ) || ! empty( $metadata['derivatives']['legacy_variants'] ) ) {
            return array();
        }
        $variants = array();
        $extension = '.' . pathinfo( $path, PATHINFO_EXTENSION );
        foreach ( array( 'thumb', 'large' ) as $profile ) {
            $variant_path = substr( $path, 0, -strlen( $extension ) ) . '-' . $profile . $extension;
            if ( is_file( $variant_path ) ) {
                $variants[ $profile ] = array(
                    'path' => $variant_path,
                    'url'  => substr( $row['file_url'], 0, -strlen( $extension ) ) . '-' . $profile . $extension,
                );
            }
        }
        return $variants;
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'Community_Tour_Media_CLI' ) ) {
    class Community_Tour_Media_CLI {
        public function audit_media( $args, $assoc_args ) {
            unset( $args );

            $stats = Community_Tour_Media_Audit_Service::audit_media(
                array(
                    'limit'  => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50,
                    'cursor' => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                    'write'  => isset( $assoc_args['write'] ),
                )
            );

            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
            if ( isset( $assoc_args['write'] ) ) {
                WP_CLI::success( 'Community Tour media audit completed with writes enabled.' );
            } else {
                WP_CLI::success( 'Dry-run complete. Re-run with --write to record smaller copies that are not in the database yet.' );
            }
        }

        public function normalize_media_records( $args, $assoc_args ) {
            unset( $args );

            $stats = Community_Tour_Media_Audit_Service::normalize_media_records(
                array(
                    'limit'        => isset( $assoc_args['limit'] ) ? (int) $assoc_args['limit'] : 50,
                    'cursor'       => isset( $assoc_args['cursor'] ) ? (int) $assoc_args['cursor'] : 0,
                    'tour_cursor'  => isset( $assoc_args['tour-cursor'] ) ? (int) $assoc_args['tour-cursor'] : null,
                    'day_cursor'   => isset( $assoc_args['day-cursor'] ) ? (int) $assoc_args['day-cursor'] : null,
                    'stop_cursor'  => isset( $assoc_args['stop-cursor'] ) ? (int) $assoc_args['stop-cursor'] : null,
                    'story_cursor' => isset( $assoc_args['story-cursor'] ) ? (int) $assoc_args['story-cursor'] : null,
                    'write'        => isset( $assoc_args['write'] ),
                )
            );

            WP_CLI::line( wp_json_encode( $stats, JSON_PRETTY_PRINT ) );
            if ( empty( $stats['success'] ) ) {
                WP_CLI::error( 'Community Tour media record normalization completed with database write failures.' );
            }
            if ( ! empty( $stats['rows_left_alone'] ) ) {
                WP_CLI::warning( 'Some records would lose a photo or could not be read. They were left as they are and are listed under rows_left_alone.' );
            }
            if ( isset( $assoc_args['write'] ) ) {
                WP_CLI::success( 'Community Tour media record normalization completed with writes enabled.' );
            } else {
                WP_CLI::success( 'Dry-run complete. Re-run with --write to persist canonical source URLs into tour, day, stop, and story records.' );
            }
        }
    }

    $community_tour_media_cli = new Community_Tour_Media_CLI();
    WP_CLI::add_command( 'community-tour audit-media', array( $community_tour_media_cli, 'audit_media' ) );
    WP_CLI::add_command( 'community-tour normalize-media-records', array( $community_tour_media_cli, 'normalize_media_records' ) );
}
