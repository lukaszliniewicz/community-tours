<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-storage.php';

/**
 * Resolves and streams documentation media with range and cache controls.
 */
class Community_Tour_Docs_Media_Delivery_Service {
    private $repository;
    private $preparation_service;

    public function __construct( $repository, $preparation_service ) {
        $this->repository = $repository;
        $this->preparation_service = $preparation_service;
    }

    public function resolve_media_path( $item, $profile = 'original' ) {
        $profile = $this->normalize_profile( $profile );
        if ( is_wp_error( $profile ) ) {
            return $profile;
        }
        if ( ! is_array( $item ) ) {
            return new WP_Error( 'not_found', __( 'Documentation media was not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $original = $this->resolve_original_path( $item );
        if ( is_wp_error( $original ) || 'original' === $profile ) {
            return $original;
        }

        $registry = $this->registry_array( $item['derivative_registry'] ?? '' );
        $profiles = isset( $registry['profiles'] ) && is_array( $registry['profiles'] ) ? $registry['profiles'] : array();
        $variant = isset( $profiles[ $profile ] ) && is_array( $profiles[ $profile ] ) ? $profiles[ $profile ] : array();
        $is_protected = $this->is_protected_row( $item );
        if ( $is_protected && ! empty( $variant['storage_key'] ) ) {
            $path = ( new Community_Tour_Protected_Local_Media_Storage() )->resolve( $variant['storage_key'] );
            $dir = $this->protected_derivative_dir( $item );
            if ( ! is_wp_error( $path ) && $dir && $this->path_belongs_to_dir( $path, $dir ) && is_readable( $path ) ) {
                return $path;
            }
        } elseif ( ! $is_protected && ! empty( $variant['path'] ) ) {
            $path = wp_normalize_path( (string) $variant['path'] );
            $dir = $this->public_derivative_dir( $item );
            if ( $dir && $this->path_belongs_to_dir( $path, $dir ) && is_readable( $path ) ) {
                return $path;
            }
        }

        // A missing or retired profile is served from the original family
        // member, while preserving the requested URL and authorization.
        return $original;
    }

    public function serve_media_file( $id, $profile = 'original' ) {
        $profile = $this->normalize_profile( $profile );
        if ( is_wp_error( $profile ) ) {
            return $profile;
        }
        $item = $this->repository->find_by_id( $id );
        $path = $this->resolve_media_path( $item, $profile );
        if ( is_wp_error( $path ) ) {
            return $path;
        }
        $size = is_readable( $path ) ? (int) filesize( $path ) : 0;
        if ( $size <= 0 ) {
            return new WP_Error( 'missing_file', __( 'Documentation media could not be read.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $mime_type = $this->mime_type_for_path( $path, $item, $profile );
        if ( ! in_array( $mime_type, $this->preparation_service->allowed_docs_media_mime_types(), true ) ) {
            return new WP_Error( 'invalid_media_type', __( 'Documentation media has an unsupported type.', 'community-tour' ), array( 'status' => 415 ) );
        }

        $start = 0;
        $end = $size - 1;
        $status = 200;
        if ( isset( $_SERVER['HTTP_RANGE'] ) && preg_match( '/bytes=(\d*)-(\d*)/', sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ), $matches ) ) {
            if ( '' !== $matches[1] ) {
                $start = (int) $matches[1];
            }
            if ( '' !== $matches[2] ) {
                $end = min( (int) $matches[2], $end );
            }
            if ( '' === $matches[1] && '' !== $matches[2] ) {
                $start = max( 0, $size - (int) $matches[2] );
            }
            if ( $start > $end || $start >= $size ) {
                status_header( 416 );
                header( 'Content-Range: bytes */' . $size );
                exit;
            }
            $status = 206;
        }

        $handle = fopen( $path, 'rb' );
        if ( ! $handle ) {
            return new WP_Error( 'missing_file', __( 'Documentation media could not be opened.', 'community-tour' ), array( 'status' => 404 ) );
        }
        $length = $end - $start + 1;
        status_header( $status );
        header( 'Content-Type: ' . $mime_type );
        header( 'Content-Length: ' . $length );
        header( 'Accept-Ranges: bytes' );
        header( 'Cache-Control: ' . ( $this->is_protected_row( $item ) ? 'private, no-store, max-age=0' : 'public, max-age=3600' ) );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'X-Robots-Tag: noindex' );
        if ( 206 === $status ) {
            header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
        }
        fseek( $handle, $start );
        $remaining = $length;
        while ( $remaining > 0 && ! feof( $handle ) ) {
            $buffer = fread( $handle, min( 1024 * 1024, $remaining ) );
            if ( false === $buffer || '' === $buffer ) {
                break;
            }
            $remaining -= strlen( $buffer );
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the bytes of a media file
            echo $buffer;
            flush();
        }
        fclose( $handle );
        exit;
    }

    private function normalize_profile( $profile ) {
        $profile = sanitize_key( (string) $profile );
        $allowed = array( 'original', 'thumb', 'card', 'large', 'hero' );
        if ( ! in_array( $profile, $allowed, true ) ) {
            return new WP_Error( 'invalid_docs_media_profile', __( 'The requested documentation media profile is invalid.', 'community-tour' ), array( 'status' => 400 ) );
        }
        return $profile;
    }

    private function resolve_original_path( $item ) {
        if ( ! empty( $item['storage_key'] ) ) {
            return ( new Community_Tour_Protected_Local_Media_Storage() )->resolve( $item['storage_key'] );
        }

        $upload_dir = wp_upload_dir();
        $url = strtok( (string) ( $item['file_url'] ?? '' ), '?#' );
        $base_url = rtrim( (string) ( $upload_dir['baseurl'] ?? '' ), '/' );
        if ( '' === $base_url || 0 !== strpos( $url, $base_url . '/' ) ) {
            return new WP_Error( 'missing_file', __( 'Documentation media is not stored locally.', 'community-tour' ), array( 'status' => 404 ) );
        }
        $candidate = wp_normalize_path( trailingslashit( $upload_dir['basedir'] ) . ltrim( substr( $url, strlen( $base_url ) ), '/' ) );
        $real_base = realpath( $upload_dir['basedir'] );
        $real_path = file_exists( $candidate ) ? realpath( $candidate ) : false;
        if ( ! $real_base || ! $real_path || ! $this->path_is_within( $real_path, $real_base ) || ! is_file( $real_path ) ) {
            return new WP_Error( 'missing_file', __( 'Documentation media could not be read.', 'community-tour' ), array( 'status' => 404 ) );
        }
        return wp_normalize_path( $real_path );
    }

    private function registry_array( $value ) {
        if ( is_array( $value ) ) {
            return $value;
        }
        $decoded = json_decode( (string) $value, true );
        return is_array( $decoded ) ? $decoded : array();
    }

    private function is_protected_row( $item ) {
        return 'tour' === ( $item['scope'] ?? '' ) || ! empty( $item['storage_key'] );
    }

    private function protected_derivative_dir( $item ) {
        if ( empty( $item['id'] ) ) {
            return '';
        }
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $ready = $driver->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return '';
        }
        $root = realpath( $driver->get_root() );
        if ( ! $root || is_link( $driver->get_root() ) ) {
            return '';
        }
        $dir = wp_normalize_path( trailingslashit( $root ) . 'docs-derivatives/tour_' . max( 0, (int) ( $item['tour_id'] ?? 0 ) ) . '/' . (int) $item['id'] );
        if ( ! is_dir( $dir ) || is_link( $dir ) || ! $this->path_is_within( $dir, $root ) || $this->has_symlink_component( $dir, $root ) ) {
            return '';
        }
        return wp_normalize_path( realpath( $dir ) ?: '' );
    }

    private function public_derivative_dir( $item ) {
        if ( empty( $item['id'] ) ) {
            return '';
        }
        $upload_dir = wp_upload_dir();
        $scope = sanitize_key( (string) ( $item['scope'] ?? 'global' ) ) ?: 'global';
        $dir = trailingslashit( (string) $upload_dir['basedir'] ) . 'community-tour/docs-derivatives/' . $scope;
        if ( 'tour' === $scope ) {
            $dir .= '/tour_' . max( 0, (int) ( $item['tour_id'] ?? 0 ) );
        }
        $dir = wp_normalize_path( $dir . '/' . (int) $item['id'] );
        return is_dir( $dir ) && ! is_link( $dir ) ? wp_normalize_path( realpath( $dir ) ?: '' ) : '';
    }

    private function path_belongs_to_dir( $path, $dir ) {
        $real_path = realpath( $path );
        $real_dir = realpath( $dir );
        return $real_path && $real_dir && is_file( $real_path ) && ! $this->has_symlink_component( $path, $dir ) && $this->path_is_within( $real_path, $real_dir );
    }

    private function has_symlink_component( $path, $root ) {
        $path = wp_normalize_path( (string) $path );
        $root = rtrim( wp_normalize_path( (string) $root ), '/' );
        if ( '' === $path || '' === $root || 0 !== strpos( $path, $root ) ) {
            return true;
        }
        $cursor = $root;
        foreach ( array_filter( explode( '/', ltrim( substr( $path, strlen( $root ) ), '/' ) ), static fn( $part ) => '' !== $part ) as $part ) {
            $cursor = trailingslashit( $cursor ) . $part;
            if ( file_exists( $cursor ) && is_link( $cursor ) ) {
                return true;
            }
        }
        return false;
    }

    private function path_is_within( $path, $root ) {
        $path = trailingslashit( wp_normalize_path( (string) $path ) );
        $root = trailingslashit( wp_normalize_path( (string) $root ) );
        return 0 === strpos( $path, $root );
    }

    private function mime_type_for_path( $path, $item, $profile ) {
        $mime = function_exists( 'mime_content_type' ) ? sanitize_mime_type( (string) @mime_content_type( $path ) ) : '';
        if ( ! $mime ) {
            $registry = $this->registry_array( $item['derivative_registry'] ?? '' );
            $profile_data = isset( $registry['profiles'][ $profile ] ) && is_array( $registry['profiles'][ $profile ] ) ? $registry['profiles'][ $profile ] : array();
            $mime = sanitize_mime_type( (string) ( $profile_data['mime_type'] ?? '' ) );
        }
        if ( ! $mime ) {
            $mime = sanitize_mime_type( (string) ( $item['mime_type'] ?? '' ) );
        }
        return $mime;
    }
}
