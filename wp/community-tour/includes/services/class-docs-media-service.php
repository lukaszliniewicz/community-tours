<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-signed-media-url-service.php';
require_once __DIR__ . '/class-docs-media-repository.php';
require_once __DIR__ . '/class-docs-media-preparation-service.php';
require_once __DIR__ . '/class-docs-media-delivery-service.php';

/**
 * Owns documentation media validation, persistence, delivery, and cleanup.
 */
class Community_Tour_Docs_Media_Service {
    private const MAX_MEDIA_FILE_BYTES = 32 * 1024 * 1024;
    private const MAX_USER_MEDIA_BYTES = 2 * 1024 * 1024 * 1024;
    private const MAX_TOUR_MEDIA_BYTES = 5 * 1024 * 1024 * 1024;
    private const MAX_SITE_MEDIA_BYTES = 50 * 1024 * 1024 * 1024;
    // Character limits that fit the columns; a longer value makes wpdb reject the whole write.
    public const MAX_ALT_TEXT_CHARS = 255;
    public const MAX_CAPTION_CHARS = 10000;
    public const MAX_POSTER_URL_CHARS = 1024;

    private $markdown_service;
    private $repository;
    private $preparation_service;
    private $delivery_service;

    public function __construct( $markdown_service, $repository = null ) {
        $this->markdown_service = $markdown_service;
        $this->repository = $repository ?: new Community_Tour_Docs_Media_Repository();
        $this->preparation_service = new Community_Tour_Docs_Media_Preparation_Service();
        $this->delivery_service = new Community_Tour_Docs_Media_Delivery_Service(
            $this->repository,
            $this->preparation_service
        );
    }

    private function allowed_docs_media_mime_types() {
        return $this->preparation_service->allowed_docs_media_mime_types();
    }

    private function reserve_docs_media_path( $scope, $tour_id, $placeholder_id, $file_name ) {
        return $this->preparation_service->reserve_docs_media_path( $scope, $tour_id, $placeholder_id, $file_name );
    }

    public function validate_docs_media_file_content( $file_path, $file_name, $fallback_mime_type = '' ) {
        return $this->preparation_service->validate_docs_media_file_content( $file_path, $file_name, $fallback_mime_type );
    }

    private function normalize_annotations_for_storage( $annotations ) {
        return $this->preparation_service->normalize_annotations_for_storage( $annotations );
    }

    private function decode_annotations( $value ) {
        return $this->preparation_service->decode_annotations( $value );
    }

    private function normalize_docs_media_mime_type( $mime_type ) {
        return $this->preparation_service->normalize_docs_media_mime_type( $mime_type );
    }

    public function prepare_media_item( $item, $request = null ) {
        if ( ! $item || ! is_array( $item ) ) {
            return $item;
        }

        $item['annotations'] = $this->decode_annotations( isset( $item['annotations'] ) ? $item['annotations'] : '' );
        if ( class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
            $item = Community_Tour_Docs_Media_Derivative_Service::enrich_media_item( $item, $request );
        }
        unset( $item['derivative_registry'], $item['storage_key'] );
        return $item;
    }

    public static function protected_media_url( $media_id, $request = null, $tour_id = 0, $profile = 'original' ) {
        $media_id = absint( $media_id );
        $profile = sanitize_key( (string) $profile );
        if ( ! in_array( $profile, array( 'original', 'thumb', 'card', 'large', 'hero' ), true ) ) {
            $profile = 'original';
        }
        $url = add_query_arg( array( 'profile' => $profile ), rest_url( 'community-tour/v1/docs/media/' . $media_id . '/file' ) );
        return Community_Tour_Signed_Media_URL::add_signature(
            $url,
            'docs-media:' . $media_id,
            (int) $tour_id,
            $request
        );
    }

    private function validate_docs_storage_quota( $file_size, $scope, $tour_id, $placeholder_id ) {
        global $wpdb;
        $file_size = max( 0, (int) $file_size );
        $user_id = get_current_user_id();
        $existing_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}ct_docs_media WHERE scope = %s AND tour_id = %d AND placeholder_id = %s",
                $scope,
                $tour_id,
                $placeholder_id
            )
        );
        $exclude_sql = $existing_id > 0 ? $wpdb->prepare( ' AND id != %d', $existing_id ) : '';
        $site_bytes = (int) $wpdb->get_var( "SELECT COALESCE(SUM(file_size), 0) FROM {$wpdb->prefix}ct_docs_media WHERE 1=1{$exclude_sql}" );
        if ( $site_bytes + $file_size > self::MAX_SITE_MEDIA_BYTES ) {
            return new WP_Error( 'docs_site_quota_exceeded', __( 'The site documentation media quota has been reached.', 'community-tour' ), array( 'status' => 413 ) );
        }
        if ( $user_id > 0 ) {
            $user_bytes = (int) $wpdb->get_var(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the arguments are passed as an array of matching length
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- only a fixed clause is added to the text before preparing
                    "SELECT COALESCE(SUM(file_size), 0) FROM {$wpdb->prefix}ct_docs_media WHERE user_id = %d" . ( $existing_id > 0 ? ' AND id != %d' : '' ),
                    $existing_id > 0 ? array( $user_id, $existing_id ) : array( $user_id )
                )
            );
            if ( $user_bytes + $file_size > self::MAX_USER_MEDIA_BYTES ) {
                return new WP_Error( 'docs_user_quota_exceeded', __( 'Your documentation media quota has been reached.', 'community-tour' ), array( 'status' => 413 ) );
            }
        }
        if ( 'tour' === $scope ) {
            $tour_bytes = (int) $wpdb->get_var(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the arguments are passed as an array of matching length
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- only a fixed clause is added to the text before preparing
                    "SELECT COALESCE(SUM(file_size), 0) FROM {$wpdb->prefix}ct_docs_media WHERE scope = 'tour' AND tour_id = %d" . ( $existing_id > 0 ? ' AND id != %d' : '' ),
                    $existing_id > 0 ? array( $tour_id, $existing_id ) : array( $tour_id )
                )
            );
            if ( $tour_bytes + $file_size > self::MAX_TOUR_MEDIA_BYTES ) {
                return new WP_Error( 'docs_tour_quota_exceeded', __( 'This tour documentation media quota has been reached.', 'community-tour' ), array( 'status' => 413 ) );
            }
        }
        return true;
    }

    private function delete_docs_media_source( $item ) {
        if ( ! is_array( $item ) ) {
            return true;
        }
        if ( ! empty( $item['storage_key'] ) ) {
            $driver = new Community_Tour_Protected_Local_Media_Storage();
            $path = $driver->resolve( $item['storage_key'] );
            if ( is_wp_error( $path ) ) {
                return 'private_media_missing' === $path->get_error_code() ? true : $path;
            }
            if ( ! @unlink( $path ) && file_exists( $path ) ) {
                return new WP_Error( 'docs_media_source_delete_failed', __( 'The protected documentation media source could not be deleted.', 'community-tour' ) );
            }
            return true;
        }
        if ( empty( $item['file_url'] ) ) {
            return true;
        }

        $upload_dir = wp_upload_dir();
        $url = strtok( (string) $item['file_url'], '?#' );
        $base_url = rtrim( (string) ( $upload_dir['baseurl'] ?? '' ), '/' );
        if ( '' === $base_url || 0 !== strpos( $url, $base_url . '/' ) ) {
            // External URLs are references and are not owned by this service.
            return true;
        }

        $candidate = wp_normalize_path(
            trailingslashit( (string) ( $upload_dir['basedir'] ?? '' ) )
            . ltrim( substr( $url, strlen( $base_url ) ), '/' )
        );
        if ( ! file_exists( $candidate ) ) {
            return true;
        }
        $managed_root = realpath( trailingslashit( (string) ( $upload_dir['basedir'] ?? '' ) ) . 'community-tour/docs' );
        $real_path = realpath( $candidate );
        if (
            ! $managed_root
            || ! $real_path
            || 0 !== strpos(
                wp_normalize_path( $real_path ),
                trailingslashit( wp_normalize_path( $managed_root ) )
            )
            || ! is_file( $real_path )
        ) {
            return new WP_Error( 'unsafe_docs_media_delete_path', __( 'A documentation media source resolved outside managed storage.', 'community-tour' ) );
        }
        if ( ! @unlink( $real_path ) && file_exists( $real_path ) ) {
            return new WP_Error( 'docs_media_source_delete_failed', __( 'The documentation media source could not be deleted.', 'community-tour' ) );
        }

        return true;
    }

    private function save_docs_media_record( $scope, $tour_id, $placeholder_id, $file_name, $file_url, $mime_type, $metadata, $source_path, $request = null ) {
        global $wpdb;

        $existing = $this->repository->find_by_slot( $scope, $tour_id, $placeholder_id );

        $file_size = is_file( $source_path ) ? (int) filesize( $source_path ) : 0;
        $quota = $this->validate_docs_storage_quota( $file_size, $scope, $tour_id, $placeholder_id );
        if ( is_wp_error( $quota ) ) {
            @unlink( $source_path );
            return $quota;
        }

        $storage_key = '';
        $stored_path = $source_path;
        if ( 'tour' === $scope ) {
            $driver = new Community_Tour_Protected_Local_Media_Storage();
            $key_dir = 'docs/tour_' . (int) $tour_id;
            $target_name = wp_unique_filename( trailingslashit( $driver->get_root() ) . $key_dir, sanitize_file_name( $file_name ) );
            $stored = $driver->store( $source_path, $key_dir . '/' . $target_name, true );
            if ( is_wp_error( $stored ) ) {
                @unlink( $source_path );
                return $stored;
            }
            $storage_key = $stored['key'];
            $stored_path = $stored['path'];
            $file_url = '';
            $file_name = basename( $stored_path );
        }

        $data = array(
            'scope'          => $scope,
            'tour_id'        => $tour_id,
            'placeholder_id' => $placeholder_id,
            'file_name'      => sanitize_file_name( $file_name ),
            'file_url'       => esc_url_raw( $file_url ),
            'storage_key'    => $storage_key,
            'file_size'      => $file_size,
            'mime_type'      => sanitize_text_field( $mime_type ),
            'alt_text'       => mb_substr( sanitize_text_field( $metadata['alt_text'] ?? '' ), 0, self::MAX_ALT_TEXT_CHARS ),
            'caption'        => mb_substr( sanitize_textarea_field( $metadata['caption'] ?? '' ), 0, self::MAX_CAPTION_CHARS ),
            'poster_url'     => mb_substr( esc_url_raw( $metadata['poster_url'] ?? '' ), 0, self::MAX_POSTER_URL_CHARS ),
            'annotations'    => $this->normalize_annotations_for_storage( $metadata['annotations'] ?? '' ),
            'user_id'        => get_current_user_id(),
            'updated_at'     => current_time( 'mysql' ),
        );

        if ( $existing ) {
            $data['derivative_status'] = '';
            $data['derivative_error'] = '';
            $data['derivative_registry'] = '';
            if ( 'tour' === $scope ) {
                $data['file_url'] = self::protected_media_url( (int) $existing['id'], null, $tour_id );
            }
            $updated = $this->repository->update( (int) $existing['id'], $data );
            if ( ! $updated ) {
                if ( $storage_key ) {
                    ( new Community_Tour_Protected_Local_Media_Storage() )->delete( $storage_key );
                } else {
                    @unlink( $stored_path );
                }
                return new WP_Error( 'docs_media_save_failed', __( 'The documentation media record could not be updated.', 'community-tour' ), array( 'status' => 500 ) );
            }
            $id = (int) $existing['id'];
            if ( class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
                $cleaned = Community_Tour_Docs_Media_Derivative_Service::cleanup_media_item( $id, $existing );
                if ( is_wp_error( $cleaned ) ) {
                    return $cleaned;
                }
            }
            $deleted = $this->delete_docs_media_source( $existing );
            if ( is_wp_error( $deleted ) ) {
                return $deleted;
            }
        } else {
            $data['created_at'] = current_time( 'mysql' );
            $data['derivative_status'] = '';
            $data['derivative_error'] = '';
            $data['derivative_registry'] = '';
            $id = $this->repository->insert( $data );
            if ( $id <= 0 ) {
                if ( $storage_key ) {
                    ( new Community_Tour_Protected_Local_Media_Storage() )->delete( $storage_key );
                } else {
                    @unlink( $stored_path );
                }
                return new WP_Error( 'docs_media_save_failed', __( 'The documentation media record could not be created.', 'community-tour' ), array( 'status' => 500 ) );
            }
            if ( 'tour' === $scope ) {
                $this->repository->update( $id, array( 'file_url' => self::protected_media_url( $id, null, $tour_id ) ) );
            }
        }

        $item = $this->get_media_item( $id, $request );
        if ( class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
            Community_Tour_Docs_Media_Derivative_Service::maybe_queue_media_item( $item, 'docs_media_saved', ! empty( $existing ) );
            $item = $this->get_media_item( $id, $request );
        }

        return $item;
    }

    private function validate_docs_media_file_type( $file_name ) {
        return $this->preparation_service->validate_docs_media_file_type( $file_name );
    }

    public function upload_media( $scope, $tour_id, $placeholder_id, $file, $metadata = array(), $placeholder_validator = null, $request = null ) {
        list( $scope, $tour_id ) = $this->markdown_service->normalize_scope( $scope, $tour_id );

        $placeholder_id = sanitize_title( $placeholder_id );
        if ( empty( $placeholder_id ) ) {
            return new WP_Error( 'missing_placeholder', __( 'A media placeholder id is required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $declared = is_callable( $placeholder_validator )
            ? call_user_func( $placeholder_validator, $scope, $tour_id, $placeholder_id )
            : new WP_Error( 'undeclared_docs_placeholder', __( 'Documentation media requires a declared placeholder.', 'community-tour' ), array( 'status' => 400 ) );
        if ( is_wp_error( $declared ) ) {
            return $declared;
        }

        if ( empty( $file ) || empty( $file['tmp_name'] ) || empty( $file['name'] ) ) {
            return new WP_Error( 'missing_file', __( 'A file is required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( isset( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) {
            return new WP_Error( 'upload_failed', __( 'The documentation media upload did not complete.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
            return new WP_Error( 'invalid_upload', __( 'The documentation media upload is invalid.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $reported_size = isset( $file['size'] ) ? (int) $file['size'] : (int) filesize( $file['tmp_name'] );
        if ( $reported_size <= 0 || $reported_size > self::MAX_MEDIA_FILE_BYTES ) {
            return new WP_Error( 'docs_media_too_large', __( 'Documentation media files may not exceed 32 MB.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $file_name   = sanitize_file_name( $file['name'] );
        $filetype    = $this->validate_docs_media_file_type( $file_name );
        if ( is_wp_error( $filetype ) ) {
            return $filetype;
        }

        $reserved = $this->reserve_docs_media_path( $scope, $tour_id, $placeholder_id, $file_name );
        if ( is_wp_error( $reserved ) ) {
            return $reserved;
        }
        list( $final_path, $file_url, $extension ) = $reserved;

        if ( ! move_uploaded_file( $file['tmp_name'], $final_path ) ) {
            return new WP_Error( 'upload_failed', __( 'The media file could not be saved.', 'community-tour' ), array( 'status' => 500 ) );
        }

        $mime_type = $this->validate_docs_media_file_content( $final_path, $file_name, $filetype['type'] );
        if ( is_wp_error( $mime_type ) ) {
            @unlink( $final_path );
            return $mime_type;
        }

        return $this->save_docs_media_record( $scope, $tour_id, $placeholder_id, basename( $final_path ), $file_url, $mime_type, $metadata, $final_path, $request );
    }

    public function copy_attachment_media( $scope, $tour_id, $placeholder_id, $attachment_id, $metadata = array(), $placeholder_validator = null, $request = null ) {
        list( $scope, $tour_id ) = $this->markdown_service->normalize_scope( $scope, $tour_id );

        $placeholder_id = sanitize_title( $placeholder_id );
        if ( empty( $placeholder_id ) ) {
            return new WP_Error( 'missing_placeholder', __( 'A media placeholder id is required.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $attachment_id = absint( $attachment_id );
        if ( $attachment_id <= 0 ) {
            return new WP_Error( 'invalid_attachment', __( 'A valid WordPress media attachment is required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( ! current_user_can( 'read_post', $attachment_id ) ) {
            return new WP_Error( 'forbidden_attachment', __( 'You do not have permission to read the selected WordPress media attachment.', 'community-tour' ), array( 'status' => 403 ) );
        }
        if ( 'attachment' !== get_post_type( $attachment_id ) ) {
            return new WP_Error( 'invalid_attachment', __( 'A valid WordPress media attachment is required.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $declared = is_callable( $placeholder_validator )
            ? call_user_func( $placeholder_validator, $scope, $tour_id, $placeholder_id )
            : new WP_Error( 'undeclared_docs_placeholder', __( 'Documentation media requires a declared placeholder.', 'community-tour' ), array( 'status' => 400 ) );
        if ( is_wp_error( $declared ) ) {
            return $declared;
        }

        $source_path = get_attached_file( $attachment_id );
        $source_url  = wp_get_attachment_url( $attachment_id );
        if ( ! $source_path && empty( $source_url ) ) {
            return new WP_Error( 'missing_attachment_file', __( 'The selected WordPress media file could not be found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $file_name   = $source_path ? basename( $source_path ) : basename( (string) wp_parse_url( $source_url, PHP_URL_PATH ) );
        $file_name   = sanitize_file_name( $file_name );
        $filetype    = $this->validate_docs_media_file_type( $file_name );
        if ( is_wp_error( $filetype ) ) {
            return $filetype;
        }
        $attachment_mime_type = $this->normalize_docs_media_mime_type( get_post_mime_type( $attachment_id ) );
        if ( 'image/svg+xml' === $attachment_mime_type ) {
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from docs media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }

        $reserved = $this->reserve_docs_media_path( $scope, $tour_id, $placeholder_id, $file_name );
        if ( is_wp_error( $reserved ) ) {
            return $reserved;
        }
        list( $final_path, $file_url, $extension ) = $reserved;

        if ( $source_path && file_exists( $source_path ) ) {
            if ( filesize( $source_path ) <= 0 || filesize( $source_path ) > self::MAX_MEDIA_FILE_BYTES ) {
                return new WP_Error( 'docs_media_too_large', __( 'Documentation media files may not exceed 32 MB.', 'community-tour' ), array( 'status' => 413 ) );
            }
            if ( ! copy( $source_path, $final_path ) ) {
                return new WP_Error( 'copy_failed', __( 'The WordPress media file could not be copied into the docs library.', 'community-tour' ), array( 'status' => 500 ) );
            }
        } else {
            if ( empty( $source_url ) ) {
                return new WP_Error( 'missing_attachment_file', __( 'The selected WordPress media file could not be found.', 'community-tour' ), array( 'status' => 404 ) );
            }
            if ( ! function_exists( 'community_tour_fetch_safe_public_resource' ) ) {
                return new WP_Error( 'download_unavailable', __( 'Safe attachment download is unavailable.', 'community-tour' ), array( 'status' => 503 ) );
            }
            $resource = community_tour_fetch_safe_public_resource( $source_url, array(
                'timeout_ms'    => 30000,
                'maximum_bytes' => self::MAX_MEDIA_FILE_BYTES,
                'content_types' => $this->allowed_docs_media_mime_types(),
            ) );
            if ( is_wp_error( $resource ) ) {
                return new WP_Error( 'download_failed', __( 'The selected attachment could not be downloaded safely.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $body = (string) ( $resource['body'] ?? '' );
            if ( $body === '' || file_put_contents( $final_path, $body, LOCK_EX ) !== strlen( $body ) ) {
                @unlink( $final_path );
                return new WP_Error( 'copy_failed', __( 'The WordPress media file could not be copied into the docs library.', 'community-tour' ), array( 'status' => 500 ) );
            }
        }

        $mime_type = $this->validate_docs_media_file_content(
            $final_path,
            $file_name,
            $attachment_mime_type ?: $filetype['type']
        );
        if ( is_wp_error( $mime_type ) ) {
            @unlink( $final_path );
            return $mime_type;
        }

        if ( empty( $metadata['alt_text'] ) ) {
            $metadata['alt_text'] = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
        }
        if ( empty( $metadata['caption'] ) ) {
            $attachment = get_post( $attachment_id );
            $metadata['caption'] = $attachment ? $attachment->post_excerpt : '';
        }

        return $this->save_docs_media_record( $scope, $tour_id, $placeholder_id, basename( $final_path ), $file_url, $mime_type, $metadata, $final_path, $request );
    }

    public function get_media_item( $id, $request = null ) {
        return $this->prepare_media_item( $this->repository->find_by_id( $id ), $request );
    }

    public function get_raw_media_item( $id ) {
        return $this->repository->find_by_id( $id );
    }

    public function resolve_media_path( $item, $profile = 'original' ) {
        return $this->delivery_service->resolve_media_path( $item, $profile );
    }

    public function serve_media_file( $id, $profile = 'original' ) {
        return $this->delivery_service->serve_media_file( $id, $profile );
    }

    public function update_media( $id, $metadata, $request = null ) {
        global $wpdb;
        $id = (int) $id;

        $data = array(
            'alt_text'   => mb_substr( sanitize_text_field( $metadata['alt_text'] ?? '' ), 0, self::MAX_ALT_TEXT_CHARS ),
            'caption'    => mb_substr( sanitize_textarea_field( $metadata['caption'] ?? '' ), 0, self::MAX_CAPTION_CHARS ),
            'poster_url' => mb_substr( esc_url_raw( $metadata['poster_url'] ?? '' ), 0, self::MAX_POSTER_URL_CHARS ),
            'updated_at' => current_time( 'mysql' ),
        );

        if ( array_key_exists( 'annotations', $metadata ) ) {
            $data['annotations'] = $this->normalize_annotations_for_storage( $metadata['annotations'] );
        }

        $updated = $this->repository->update( $id, $data );
        if ( ! $updated ) {
            return new WP_Error( 'docs_media_update_failed', __( 'Media metadata could not be updated.', 'community-tour' ), array( 'status' => 500 ) );
        }
        return $this->get_media_item( $id, $request );
    }

    public function delete_media( $id, $request = null ) {
        $row = $this->get_raw_media_item( $id );
        if ( ! $row ) {
            return new WP_Error( 'not_found', __( 'Media slot not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $cleaned = $this->cleanup_media_row( $row );
        if ( is_wp_error( $cleaned ) ) {
            return $cleaned;
        }

        $removed = $this->remove_queued_media( (int) $id );
        if ( is_wp_error( $removed ) ) {
            return $removed;
        }

        $updated = $this->repository->update(
            (int) $id,
            array(
                'file_name'  => '',
                'file_url'   => '',
                'storage_key' => '',
                'file_size' => 0,
                'mime_type'  => '',
                'poster_url' => '',
                'annotations' => '',
                'derivative_status' => '',
                'derivative_error' => '',
                'derivative_registry' => '',
                'updated_at' => current_time( 'mysql' ),
            )
        );
        if ( ! $updated ) {
            return new WP_Error( 'docs_media_clear_failed', __( 'The documentation media slot could not be cleared.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return $this->get_media_item( $id, $request );
    }

    /**
     * Remove a documentation media row after all owned assets are cleaned up.
     *
     * @return true|WP_Error
     */
    public function remove_slot( $id ) {
        $id = (int) $id;
        if ( $id <= 0 ) {
            return new WP_Error( 'docs_media_invalid_id', __( 'A valid documentation media id is required.', 'community-tour' ) );
        }

        $row = $this->get_raw_media_item( $id );
        if ( ! $row ) {
            return true;
        }

        $cleaned = $this->cleanup_media_row( $row );
        if ( is_wp_error( $cleaned ) ) {
            return $cleaned;
        }

        $removed = $this->remove_queued_media( $id );
        if ( is_wp_error( $removed ) ) {
            return $removed;
        }

        if ( ! $this->repository->delete( $id ) ) {
            return new WP_Error( 'docs_media_remove_failed', __( 'The documentation media slot could not be removed.', 'community-tour' ), array( 'status' => 500 ) );
        }

        return true;
    }

    private function cleanup_media_row( $row ) {
        if ( ! is_array( $row ) ) {
            return true;
        }
        if ( class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
            $cleaned = Community_Tour_Docs_Media_Derivative_Service::cleanup_media_item( (int) ( $row['id'] ?? 0 ), $row );
            if ( is_wp_error( $cleaned ) ) {
                return $cleaned;
            }
        }

        return $this->delete_docs_media_source( $row );
    }

    private function remove_queued_media( $id ) {
        if ( ! class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
            return true;
        }

        return Community_Tour_Docs_Media_Derivative_Service::remove_queued_media( (int) $id );
    }

    public function delete_tour_media_files( $tour_id ) {
        $tour_id = absint( $tour_id );
        if ( ! $tour_id ) {
            return true;
        }

        $rows = $this->repository->list_for_tour( $tour_id );
        foreach ( (array) $rows as $row ) {
            $cleaned = $this->cleanup_media_row( $row );
            if ( is_wp_error( $cleaned ) ) {
                return $cleaned;
            }
        }

        return true;
    }
}
