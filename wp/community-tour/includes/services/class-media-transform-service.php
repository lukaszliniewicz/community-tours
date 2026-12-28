<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers finished uploads and turns photos.
 */
class Community_Tour_Media_Transform_Service {
    private const MAX_MEDIA_METADATA_BYTES = 16 * 1024;
    private const MAX_ATTRIBUTION_BYTES = 8 * 1024;
    private const MAX_ID_ATTEMPTS = 20;

    private $lookup_service;
    private $metadata_service;
    private $reservation_service;

    public function __construct( $lookup_service, $metadata_service, $reservation_service ) {
        $this->lookup_service = $lookup_service;
        $this->metadata_service = $metadata_service;
        $this->reservation_service = $reservation_service;
    }

    /**
     * The person who adds a photo cannot repair the server, so only an
     * administrator is told about folders.
     */
    private function storage_error( $error ) {
        return current_user_can( 'manage_options' )
            ? $error
            : new WP_Error( $error->get_error_code(), __( 'Photos cannot be saved at the moment. Please tell the organiser of the tour.', 'community-tour' ), array( 'status' => 507 ) );
    }

    /**
     * @return string|WP_Error The path of a folder for unfinished uploads.
     */
    public function prepare_upload_directory( $name ) {
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $ready = $driver->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return $this->storage_error( $ready );
        }
        $directory = $driver->get_root() . '/' . $name;
        return wp_mkdir_p( $directory )
            ? $directory
            : $this->storage_error( new WP_Error(
                'private_media_directory_failed',
                /* translators: %s: folder path */
                sprintf( __( 'The folder %s could not be created.', 'community-tour' ), $directory ),
                array( 'status' => 507 )
            ) );
    }

    public function rotate_image_by_url( $file_url, $clockwise_degrees, $media_id = 0, $expected_tour_id = 0 ) {
        $row = (int) $media_id > 0
            ? $this->lookup_service->find_media_row_by_id( (int) $media_id )
            : $this->lookup_service->find_media_row_for_url( $file_url );
        if ( ! is_array( $row ) ) {
            return new WP_Error( 'media_not_registered', __( 'Only registered Community Tour media can be rotated.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $current_user_id = (int) get_current_user_id();
        if ( ! current_user_can( 'manage_options' ) && (int) ( $row['user_id'] ?? 0 ) !== $current_user_id ) {
            return new WP_Error( 'forbidden_media_mutation', __( 'Only the media uploader or an administrator can rotate this image.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if (
            ! current_user_can( 'manage_options' )
            && (int) $expected_tour_id > 0
            && (int) ( $row['tour_id'] ?? 0 ) !== (int) $expected_tour_id
        ) {
            return new WP_Error( 'forbidden_media_scope', __( 'The media item does not belong to this tour.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if ( ! in_array( (int) $clockwise_degrees, array( 90, 180, 270 ), true ) ) {
            return new WP_Error( 'invalid_rotation', __( 'Rotation must be 90, 180, or 270 degrees.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( ! Community_Tour_Media_Derivative_Service::supports_source_mime( $row['mime_type'] ?? '' ) ) {
            return new WP_Error( 'unsupported_rotation_type', __( 'Only JPEG, PNG, and WebP images can be rotated.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $rotated = Community_Tour_Media_Derivative_Service::rotate( (int) $row['id'], (int) $clockwise_degrees );
        if ( is_wp_error( $rotated ) ) {
            return $rotated;
        }
        return array_merge(
            $this->signed_media_fields(
                Community_Tour_Media_Derivative_Service::get_media_row( (int) $row['id'] ),
                (int) $expected_tour_id
            ),
            array(
                'mime_type' => $row['mime_type'],
                'rotatedAt' => gmdate( 'c' ),
            )
        );
    }

    /**
     * Addresses an img or video element can load. Only for people who have
     * already been found to be allowed to see the media.
     */
    public function signed_media_fields( $row, $tour_id ) {
        $media_id = (int) $row['id'];
        $fields = Community_Tour_Media_Derivative_Service::get_media_response_fields( $row );
        $version = Community_Tour_Media_Derivative_Service::content_version( Community_Tour_Media_Storage::metadata_array( $row['metadata'] ?? '' ) );
        $fields['url'] = Community_Tour_Media_Storage::original_route_url( $media_id );
        if ( ! Community_Tour_Media_Derivative_Service::supports_source_mime( $row['mime_type'] ?? '' ) ) {
            $fields = array_merge( $fields, array_fill_keys( array( 'thumb_url', 'card_url', 'large_url', 'hero_url' ), $fields['url'] ) );
        }
        foreach ( array( 'url', 'thumb_url', 'card_url', 'large_url', 'hero_url' ) as $field ) {
            $fields[ $field ] = Community_Tour_Signed_Media_URL::sign(
                add_query_arg( array( 'v' => $version ), $fields[ $field ] ),
                'media:' . $media_id,
                (int) $tour_id
            );
        }
        return $fields;
    }

    /**
     * What the browser gets once a file is saved, now or when it asks again.
     *
     * @return array|null Null when the current user no longer has this media
     *                    in this tour, or its file is gone.
     */
    public function describe_upload( $media_id, $tour_id ) {
        $row = Community_Tour_Media_Derivative_Service::get_media_row( $media_id );
        if (
            ! $row
            || (int) $row['user_id'] !== (int) get_current_user_id()
            || (int) $row['tour_id'] !== (int) $tour_id
            || is_wp_error( Community_Tour_Media_Storage::source_path_for_row( $row ) )
        ) {
            return null;
        }
        return array_merge(
            array( 'success' => true ),
            $this->signed_media_fields( $row, (int) $row['tour_id'] ),
            array(
                'mime_type'   => $row['mime_type'],
                'file_size'   => (int) $row['file_size'],
                'source'      => $row['source'],
                'attribution' => $row['attribution'],
            ),
            $this->metadata_service->metadata_for_response( $row['metadata'] )
        );
    }

    /**
     * Move a complete file into storage and register it. When this fails, the
     * file is left where it was, so that the caller can try again.
     */
    public function finalize_media_file( $source_path, $file_name, $tour_id = 0, $source = 'local', $attribution = '', $metadata = array() ) {
        $inspection = $this->metadata_service->validate_media_file( $source_path );
        if ( is_wp_error( $inspection ) ) {
            return $inspection;
        }
        $file_size = (int) filesize( $source_path );
        $quota = $this->reservation_service->check_storage_quota( $file_size, $tour_id );
        if ( is_wp_error( $quota ) ) {
            return $quota;
        }

        $mime_type = $inspection['mime_type'];
        $media_metadata = $this->metadata_service->normalize_media_metadata(
            array_merge(
                $this->metadata_service->extract_image_metadata( $source_path, $mime_type ),
                $this->metadata_service->normalize_media_metadata( $metadata )
            )
        );
        $media_metadata['bytes'] = $file_size;

        // The extension always comes from the inspected bytes, never from the
        // name someone gave the file. That name is only kept to be shown.
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $directory = $driver->create_directory( 'tour_' . (int) $tour_id );
        if ( is_wp_error( $directory ) ) {
            return $this->storage_error( $directory );
        }
        $stored = $driver->store( $source_path, $directory . '/original.' . $inspection['extension'], false );
        if ( is_wp_error( $stored ) ) {
            @rmdir( $driver->get_root() . '/' . $directory );
            return $this->storage_error( $stored );
        }
        $media_metadata['storage'] = Community_Tour_Media_Storage::protected_storage_metadata( $stored['key'], $stored['checksum'] );

        $metadata_json = (string) wp_json_encode( $media_metadata );
        $display_name = sanitize_file_name( pathinfo( sanitize_file_name( $file_name ), PATHINFO_FILENAME ) );
        $media_id = strlen( $metadata_json ) > self::MAX_MEDIA_METADATA_BYTES
            ? new WP_Error( 'media_metadata_too_large', __( 'Media metadata exceeds the storage limit.', 'community-tour' ), array( 'status' => 413 ) )
            : $this->insert_media_row(
                array(
                    'tour_id'     => (int) $tour_id,
                    'file_name'   => substr( '' !== $display_name ? $display_name : 'media', 0, 200 ) . '.' . $inspection['extension'],
                    'file_url'    => '',
                    'mime_type'   => $mime_type,
                    'file_size'   => $file_size,
                    'user_id'     => get_current_user_id(),
                    'source'      => substr( sanitize_key( (string) $source ), 0, 50 ),
                    'attribution' => substr( wp_kses_post( (string) $attribution ), 0, self::MAX_ATTRIBUTION_BYTES ),
                    'metadata'    => $metadata_json,
                )
            );
        if ( is_wp_error( $media_id ) ) {
            $driver->delete( $stored['key'] );
            @rmdir( $driver->get_root() . '/' . $directory );
            return $media_id;
        }
        @unlink( $source_path );

        if ( Community_Tour_Media_Derivative_Service::supports_source_mime( $mime_type ) ) {
            Community_Tour_Media_Derivative_Service::queue_media_by_id( $media_id, 'upload', true );
        }
        return $this->describe_upload( $media_id, $tour_id );
    }

    /**
     * @return int|WP_Error
     */
    private function insert_media_row( $data ) {
        global $wpdb;
        $table = $wpdb->prefix . 'ct_media';
        $this->metadata_service->ensure_metadata_column();

        for ( $attempt = 0; $attempt < self::MAX_ID_ATTEMPTS; $attempt++ ) {
            if ( ! $wpdb->insert( $table, $data ) ) {
                error_log( 'Community Tour: a media item could not be registered: ' . $wpdb->last_error );
                return (int) $data['tour_id'] > 0
                    ? new WP_Error( 'media_not_saved', __( 'The file could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) )
                    : new WP_Error( 'media_not_saved', __( 'The file could not be saved, because it does not belong to a tour yet. Save the tour first, then add the file again.', 'community-tour' ), array( 'status' => 409 ) );
            }
            $media_id = (int) $wpdb->insert_id;
            // Someone may have written down the address of this ID before it
            // was given out, to see whatever would be uploaded. Skip it.
            if ( Community_Tour_Media_Reference_Service::is_named_before_upload( $media_id ) ) {
                $wpdb->delete( $table, array( 'id' => $media_id ), array( '%d' ) );
                continue;
            }
            $wpdb->update(
                $table,
                array( 'file_url' => esc_url_raw( Community_Tour_Media_Storage::original_route_url( $media_id ) ) ),
                array( 'id' => $media_id ),
                array( '%s' ),
                array( '%d' )
            );
            return $media_id;
        }
        return new WP_Error( 'media_not_saved', __( 'The file could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
    }
}
