<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-reference-service.php';
require_once __DIR__ . '/class-media-derivative-queue.php';
require_once __DIR__ . '/class-image-conversion-service.php';
require_once __DIR__ . '/class-media-cleaning-service.php';
require_once __DIR__ . '/class-signed-media-url-service.php';

/**
 * Makes the smaller copies of photos and delivers media to browsers.
 */
class Community_Tour_Media_Derivative_Service {
    /**
     * Raise this when derivatives have to be made again for existing photos.
     * Version 2: upright, without metadata, in a folder of their own.
     */
    const RECIPE = 2;

    private const PROFILES = array(
        'thumb' => array( 'max_width' => 400, 'max_height' => 400 ),
        'card'  => array( 'max_width' => 1200, 'max_height' => 675 ),
        'large' => array( 'max_width' => 1920, 'max_height' => 1920 ),
        'hero'  => array( 'max_width' => 2048, 'max_height' => 1152 ),
    );

    public static function register_hooks() {
        Community_Tour_Media_Derivative_Queue::register_hooks();
    }

    public static function clear_scheduled_jobs() {
        Community_Tour_Media_Derivative_Queue::clear_scheduled_jobs();
    }

    public static function queue_media_by_id( $media_id, $reason = 'manual', $force = false ) {
        return Community_Tour_Media_Derivative_Queue::queue_media_by_id( $media_id, $reason, $force );
    }

    public static function scan_and_queue_media( $limit = 50, $cursor = 0, $dry_run = false, $force = false ) {
        return Community_Tour_Media_Derivative_Queue::scan_and_queue_media( $limit, $cursor, $dry_run, $force );
    }

    public static function process_queue( $limit = null, $time_budget = null ) {
        return Community_Tour_Media_Derivative_Queue::process_queue( $limit, $time_budget );
    }

    public static function row_belongs_to_tour( $row, $tour_id ) {
        return Community_Tour_Media_Reference_Service::row_belongs_to_tour( $row, $tour_id );
    }

    public static function is_media_referenced_by_tour( $row, $tour_id ) {
        return Community_Tour_Media_Reference_Service::is_media_referenced_by_tour( $row, $tour_id );
    }

    public static function reference_patterns_for_row( $row ) {
        return Community_Tour_Media_Reference_Service::reference_patterns_for_row( $row );
    }

    public static function can_request_access_media( $row, $request = null ) {
        return Community_Tour_Media_Reference_Service::can_request_access_media( $row, $request );
    }

    public static function supports_source_mime( $mime_type ) {
        return in_array( (string) $mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true );
    }

    public static function get_media_response_fields( $row, $request = null, $access_tour_id = 0 ) {
        $media_id = (int) ( $row['id'] ?? 0 );
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        $response = array(
            'id'                => $media_id,
            'media_id'          => $media_id,
            'derivative_status' => (string) ( $metadata['derivatives']['status'] ?? '' ),
        );
        foreach ( array_keys( self::PROFILES ) as $profile ) {
            $url = rest_url( sprintf( 'community-tour/v1/media/%d/derivative/%s', $media_id, $profile ) );
            if ( null !== $request ) {
                $url = add_query_arg( array( 'v' => self::content_version( $metadata ) ), $url );
            }
            $response[ $profile . '_url' ] = Community_Tour_Signed_Media_URL::add_signature( $url, 'media:' . $media_id, (int) $access_tour_id, $request );
        }
        return $response;
    }

    /**
     * Changes whenever the files behind a media item's URLs change, so that
     * browsers may keep what they have for as long as it stays the same.
     */
    public static function content_version( $metadata ) {
        return substr(
            md5(
                implode(
                    '|',
                    array(
                        $metadata['storage']['checksum'] ?? '',
                        self::rotation( $metadata ),
                        self::is_current( $metadata ) ? $metadata['derivatives']['processed_at'] : '',
                    )
                )
            ),
            0,
            8
        );
    }

    /**
     * How far people have turned the photo, on top of its EXIF orientation.
     */
    private static function rotation( $metadata ) {
        return (int) ( $metadata['rotation'] ?? 0 );
    }

    private static function is_current( $metadata ) {
        $registry = is_array( $metadata['derivatives'] ?? null ) ? $metadata['derivatives'] : array();
        return ! empty( $registry['profiles'] )
            && self::RECIPE === (int) ( $registry['recipe'] ?? 1 )
            && self::rotation( $metadata ) === (int) ( $registry['rotation'] ?? 0 );
    }

    /**
     * @return string|WP_Error The file of an up-to-date derivative.
     */
    public static function current_derivative_path( $row, $profile ) {
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        $path = self::is_current( $metadata )
            ? Community_Tour_Media_Storage::recorded_derivative_path( $metadata['derivatives']['profiles'][ $profile ] ?? null )
            : '';
        return '' !== $path
            ? $path
            : new WP_Error( 'derivative_not_ready', __( 'This photo is still being prepared.', 'community-tour' ), array( 'status' => 404 ) );
    }

    public static function serve_derivative( $media_id, $profile, $request ) {
        $row = self::get_viewable_row( $media_id, $request );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        if ( ! isset( self::PROFILES[ $profile ] ) ) {
            return new WP_Error( 'unknown_profile', __( 'This image size does not exist.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $path = self::current_derivative_path( $row, $profile );
        if ( ! is_wp_error( $path ) ) {
            return self::send_file( $path, self::content_type( $path ), array(), $request );
        }
        self::send_earlier_derivative( $row, $profile, $request );
        return self::send_original( $row, $request );
    }

    public static function serve_original( $media_id, $request ) {
        $row = self::get_viewable_row( $media_id, $request );
        return is_wp_error( $row ) ? $row : self::send_original( $row, $request );
    }

    private static function get_viewable_row( $media_id, $request ) {
        $row = self::get_media_row( $media_id );
        if ( ! $row ) {
            return new WP_Error( 'not_found', __( 'Media item not found.', 'community-tour' ), array( 'status' => 404 ) );
        }
        return self::can_request_access_media( $row, $request )
            ? $row
            : new WP_Error( 'forbidden', __( 'Not authorized to access this media item.', 'community-tour' ), array( 'status' => 403 ) );
    }

    /**
     * What an existing photo shows until its derivatives have been made again.
     * Files used to be kept under names that two uploads could share, so one
     * only counts while it still has the size that was recorded for this row.
     */
    private static function send_earlier_derivative( $row, $profile, $request ) {
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        $recorded = $metadata['derivatives']['profiles'][ $profile ] ?? null;
        $path = Community_Tour_Media_Storage::recorded_derivative_path( $recorded );
        if (
            '' !== $path
            && self::rotation( $metadata ) === (int) ( $metadata['derivatives']['rotation'] ?? 0 )
            && (int) ( $recorded['bytes'] ?? 0 ) === (int) filesize( $path )
        ) {
            $type = self::content_type( $path );
            $clean = Community_Tour_Media_Cleaning_Service::clean_image( (string) file_get_contents( $path ), $type );
            if ( ! is_wp_error( $clean ) ) {
                self::send_bytes( $clean, $type, $path, $request );
            }
        }
    }

    /**
     * Send the original without the data that is only meant for its owner.
     */
    private static function send_original( $row, $request ) {
        $path = Community_Tour_Media_Storage::source_path_for_row( $row );
        if ( is_wp_error( $path ) ) {
            return new WP_Error( 'missing_file', __( 'This file is no longer on the server.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $type = self::content_type( $path, $row['mime_type'] ?? '' );
        if ( in_array( $type, array( 'video/mp4', 'video/quicktime', 'video/x-m4v' ), true ) ) {
            $ranges = Community_Tour_Media_Cleaning_Service::video_ranges_to_blank( $path );
            return is_wp_error( $ranges ) ? $ranges : self::send_file( $path, $type, $ranges, $request );
        }
        if ( ! self::supports_source_mime( $type ) ) {
            return self::send_file( $path, $type, array(), $request );
        }

        if ( function_exists( 'wp_raise_memory_limit' ) ) {
            wp_raise_memory_limit( 'image' );
        }
        $bytes = (string) file_get_contents( $path );
        $orientation = self::effective_orientation( $bytes, $type, $row );
        $clean = 'image/jpeg' === $type || 1 === $orientation
            ? Community_Tour_Media_Cleaning_Service::clean_image( $bytes, $type, $orientation )
            : new WP_Error( 'needs_turning', '' );
        if ( ! is_wp_error( $clean ) ) {
            self::send_bytes( $clean, $type, $path . '|' . $orientation, $request );
        }

        // PNG and WebP cannot carry an orientation in a way all browsers
        // follow, and a damaged file cannot be cleaned.
        $large = self::current_derivative_path( $row, 'large' );
        return is_wp_error( $large ) ? $large : self::send_file( $large, self::content_type( $large ), array(), $request );
    }

    private static function effective_orientation( $bytes, $type, $row ) {
        return Community_Tour_Media_Cleaning_Service::rotate_orientation(
            Community_Tour_Media_Cleaning_Service::orientation( $bytes, $type ),
            self::rotation( Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' ) )
        );
    }

    /**
     * Only the viewer's own browser may keep a copy, because the permission to
     * see it can end. A signed URL changes with the file (see
     * content_version()), so its copy is good for as long as the URL is.
     *
     * @return bool Whether the browser already has this content.
     */
    private static function send_headers( $type, $identity, $request ) {
        $max_age = '' !== (string) $request->get_param( 'ct_media_sig' ) ? Community_Tour_Signed_Media_URL::remaining_lifetime( $request ) : 0;
        $tag = md5( self::RECIPE . '|' . $identity );
        header_remove( 'Expires' );
        header( 'Content-Type: ' . $type );
        header( 'Cache-Control: private, ' . ( $max_age > 0 ? 'max-age=' . $max_age : 'no-cache' ) );
        header( 'ETag: "' . $tag . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'X-Robots-Tag: noindex' );
        $known = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
        $has_it = false !== strpos( $known, $tag );
        status_header( $has_it ? 304 : 200 );
        return $has_it;
    }

    private static function send_bytes( $bytes, $type, $identity, $request ) {
        if ( ! self::send_headers( $type, $identity, $request ) ) {
            header( 'Content-Length: ' . strlen( $bytes ) );
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the bytes of a media file
            echo $bytes;
        }
        exit;
    }

    /**
     * @param array $blank_ranges See video_ranges_to_blank().
     */
    private static function send_file( $path, $type, $blank_ranges, $request ) {
        $handle = @fopen( $path, 'rb' );
        $size = $handle ? (int) filesize( $path ) : 0;
        if ( $size <= 0 ) {
            return new WP_Error( 'missing_file', __( 'Media file could not be read.', 'community-tour' ), array( 'status' => 404 ) );
        }

        if ( self::send_headers( $type, $path . '|' . $size . '|' . filemtime( $path ), $request ) ) {
            exit;
        }

        $range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
        $part = self::parse_range( $range, $size );
        header( 'Accept-Ranges: bytes' );
        if ( null === $part ) {
            status_header( 416 );
            header( 'Content-Range: bytes */' . $size );
            exit;
        }
        list( $position, $end ) = $part;
        if ( '' !== $range ) {
            status_header( 206 );
            header( 'Content-Range: bytes ' . $position . '-' . $end . '/' . $size );
        }
        header( 'Content-Length: ' . ( $end - $position + 1 ) );

        fseek( $handle, $position );
        while ( $position <= $end ) {
            $buffer = fread( $handle, min( 1024 * 1024, $end - $position + 1 ) );
            if ( false === $buffer || '' === $buffer ) {
                break;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the bytes of a media file
            echo Community_Tour_Media_Cleaning_Service::blank_buffer( $buffer, $position, $blank_ranges );
            $position += strlen( $buffer );
            flush();
        }
        fclose( $handle );
        exit;
    }

    /**
     * @return array|null First and last byte, or null when the range lies
     *                    outside the file.
     */
    private static function parse_range( $range, $size ) {
        if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $matches ) || '-' === substr( $range, 6 ) ) {
            return array( 0, $size - 1 );
        }
        if ( '' === $matches[1] ) {
            return (int) $matches[2] > 0 ? array( max( 0, $size - (int) $matches[2] ), $size - 1 ) : null;
        }
        $start = (int) $matches[1];
        $end = '' === $matches[2] ? $size - 1 : min( (int) $matches[2], $size - 1 );
        return $start <= $end ? array( $start, $end ) : null;
    }

    /**
     * Make all derivatives of a photo and record them.
     *
     * @return true|WP_Error
     */
    public static function create_derivatives( $media_id ) {
        $row = self::get_media_row( $media_id );
        if ( ! $row ) {
            return new WP_Error( 'community_tour_missing_media', __( 'The queued Community Tour media record no longer exists.', 'community-tour' ) );
        }
        $source_path = Community_Tour_Media_Storage::source_path_for_row( $row );
        $source = is_wp_error( $source_path )
            ? $source_path
            : Community_Tour_Image_Conversion_Service::inspect_source( $source_path, $row['mime_type'] ?? '' );
        if ( is_wp_error( $source ) ) {
            return $source;
        }
        $format = Community_Tour_Image_Conversion_Service::preferred_output_format( $source['path'] );
        if ( is_wp_error( $format ) ) {
            return $format;
        }

        // A folder of its own for every set, so that no file is ever replaced
        // while someone is loading it, or by another photo's.
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $directory = $driver->create_directory( 'tour_' . (int) $row['tour_id'] );
        if ( is_wp_error( $directory ) ) {
            return $directory;
        }
        $rotation = self::rotation( Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' ) );
        $orientation = self::effective_orientation( (string) file_get_contents( $source['path'] ), $source['mime'], $row );

        $profiles = array();
        foreach ( self::PROFILES as $profile => $definition ) {
            $key = $directory . '/' . $profile . '.' . $format['extension'];
            $path = $driver->get_root() . '/' . $key;
            $result = Community_Tour_Image_Conversion_Service::create_derivative( $source, $path, $definition, $format, $orientation );
            if ( is_wp_error( $result ) ) {
                self::delete_directory( $driver, $directory );
                return $result;
            }
            $profiles[ $profile ] = array_merge(
                $result,
                array(
                    'path'        => wp_normalize_path( $path ),
                    'url'         => '',
                    'storage_key' => $key,
                )
            );
        }

        return self::record_derivatives( $media_id, $profiles, $rotation, $driver, $directory );
    }

    private static function record_derivatives( $media_id, $profiles, $rotation, $driver, $directory ) {
        // Read again: making the files took a while.
        $row = self::get_media_row( $media_id );
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        if ( ! $row || self::rotation( $metadata ) !== $rotation ) {
            self::delete_directory( $driver, $directory );
            return new WP_Error( 'community_tour_media_changed', __( 'The photo was changed while its smaller copies were being made.', 'community-tour' ) );
        }

        $old = is_array( $metadata['derivatives'] ?? null ) ? $metadata['derivatives'] : array();
        $old_files = array_values( (array) ( $old['old_files'] ?? array() ) );
        $replaced = array_values( array_filter( (array) ( $old['profiles'] ?? array() ), 'is_array' ) );
        $has_shared_names = 1 === (int) ( $old['recipe'] ?? 1 );
        $metadata['derivatives'] = array(
            'status'          => 'ready',
            'processed_at'    => gmdate( 'c' ),
            'recipe'          => self::RECIPE,
            'rotation'        => $rotation,
            'profiles'        => $profiles,
            'legacy_variants' => (array) ( $old['legacy_variants'] ?? array() ),
            // Kept until the photo is deleted, because files with the old
            // names may belong to another photo as well.
            'old_files'       => $has_shared_names ? array_merge( $old_files, $replaced ) : $old_files,
            'last_error'      => '',
        );
        if ( ! self::update_metadata( $media_id, $metadata ) ) {
            self::delete_directory( $driver, $directory );
            return new WP_Error( 'community_tour_media_not_recorded', __( 'The smaller copies of the photo could not be recorded.', 'community-tour' ) );
        }
        if ( ! $has_shared_names && ! empty( $replaced[0]['storage_key'] ) ) {
            self::delete_directory( $driver, dirname( $replaced[0]['storage_key'] ) );
        }
        return true;
    }

    /**
     * Remove a folder made by create_directory().
     */
    private static function delete_directory( $driver, $directory ) {
        foreach ( array_keys( self::PROFILES ) as $profile ) {
            foreach ( array( 'webp', 'jpg', 'jpeg', 'png' ) as $extension ) {
                $driver->delete( $directory . '/' . $profile . '.' . $extension );
            }
        }
        @rmdir( $driver->get_root() . '/' . $directory );
    }

    public static function needs_refresh( $row ) {
        foreach ( array_keys( self::PROFILES ) as $profile ) {
            if ( is_wp_error( self::current_derivative_path( $row, $profile ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Turn a photo by a quarter, a half or three quarters. The original file
     * stays as it is; the turn is recorded and applied to what people see.
     *
     * @return true|WP_Error
     */
    public static function rotate( $media_id, $clockwise_degrees ) {
        $row = self::get_media_row( $media_id );
        $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
        $metadata['rotation'] = ( self::rotation( $metadata ) + (int) $clockwise_degrees ) % 360;
        if ( ! $row || ! self::update_metadata( $media_id, $metadata ) ) {
            return new WP_Error( 'rotation_save_failed', __( 'The rotation could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }
        // Until the copies exist, browsers turn the original themselves.
        if ( is_wp_error( self::create_derivatives( $media_id ) ) ) {
            self::queue_media_by_id( $media_id, 'rotation', true );
        }
        return true;
    }

    /**
     * Change only what the queue knows about, on a fresh copy of the row.
     */
    public static function update_derivative_state( $media_id, $changes ) {
        $row = self::get_media_row( $media_id );
        if ( $row ) {
            $metadata = Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' );
            $metadata['derivatives'] = array_merge(
                is_array( $metadata['derivatives'] ?? null ) ? $metadata['derivatives'] : array(),
                $changes
            );
            self::update_metadata( $media_id, $metadata );
        }
    }

    public static function get_media_row( $media_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT m.*, t.visibility AS tour_visibility
                FROM {$wpdb->prefix}ct_media m
                LEFT JOIN {$wpdb->prefix}ct_tours t ON t.id = m.tour_id
                WHERE m.id = %d
                LIMIT 1",
                (int) $media_id
            ),
            ARRAY_A
        );
    }

    private static function update_metadata( $media_id, $metadata ) {
        global $wpdb;
        return false !== $wpdb->update(
            $wpdb->prefix . 'ct_media',
            array( 'metadata' => wp_json_encode( $metadata ) ),
            array( 'id' => (int) $media_id ),
            array( '%s' ),
            array( '%d' )
        );
    }

    public static function content_type( $path, $recorded_type = '' ) {
        $types = array(
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        );
        $type = $types[ strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ] ?? (string) $recorded_type;
        return '' !== $type ? $type : 'application/octet-stream';
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'Community_Tour_Media_Derivative_CLI' ) ) {
    class Community_Tour_Media_Derivative_CLI {
        /**
         * Queue and process Community Tour image derivatives.
         *
         * ## OPTIONS
         *
         * [--limit=<number>]
         * : Number of ct_media rows to scan or queue jobs to process in one run.
         *
         * [--cursor=<number>]
         * : Continue scanning ct_media rows after this ID.
         *
         * [--time-budget=<seconds>]
         * : Maximum processing time budget for queued jobs.
         *
         * [--dry-run]
         * : Report eligible media, or with --process-only the waiting jobs, without queuing or processing anything.
         *
         * [--force]
         * : Re-queue media even if derivative metadata already looks current.
         *
         * [--process-only]
         * : Skip the scan/queue phase and only drain the existing queue.
         *
         * ## EXAMPLES
         *
         *     wp community-tour process-media --dry-run
         *     wp community-tour process-media --limit=50 --time-budget=45
         *     wp community-tour process-media --process-only --limit=20
         */
        public function process_media( $args, $assoc_args ) {
            unset( $args );

            $limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 50;
            $cursor = isset( $assoc_args['cursor'] ) ? max( 0, (int) $assoc_args['cursor'] ) : 0;
            $time_budget = isset( $assoc_args['time-budget'] ) ? max( 5, (int) $assoc_args['time-budget'] ) : 30;
            $dry_run = isset( $assoc_args['dry-run'] );
            $force = isset( $assoc_args['force'] );
            $process_only = isset( $assoc_args['process-only'] );

            if ( $dry_run && $process_only ) {
                WP_CLI::line( sprintf( '%d jobs are waiting.', Community_Tour_Media_Derivative_Queue::count_jobs() ) );
                return;
            }
            if ( ! $process_only ) {
                $scan = Community_Tour_Media_Derivative_Service::scan_and_queue_media( $limit, $cursor, $dry_run, $force );
                WP_CLI::line( wp_json_encode( $scan, JSON_PRETTY_PRINT ) );

                if ( $dry_run ) {
                    WP_CLI::success( 'Dry-run complete. Re-run without --dry-run to queue and process Community Tour media derivatives.' );
                    return;
                }
            }

            $processed = Community_Tour_Media_Derivative_Service::process_queue( $limit, $time_budget );
            WP_CLI::line( wp_json_encode( $processed, JSON_PRETTY_PRINT ) );
            WP_CLI::success( 'Community Tour media derivative processing finished.' );
        }
    }

    $community_tour_media_derivative_cli = new Community_Tour_Media_Derivative_CLI();
    WP_CLI::add_command( 'community-tour process-media', array( $community_tour_media_derivative_cli, 'process_media' ) );
}
