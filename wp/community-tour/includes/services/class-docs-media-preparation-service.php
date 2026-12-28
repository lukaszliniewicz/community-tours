<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns docs-media path reservation, byte/MIME validation, and annotation bounds.
 */
class Community_Tour_Docs_Media_Preparation_Service {
    private const MAX_MEDIA_FILE_BYTES = 32 * 1024 * 1024;
    private const MAX_IMAGE_AXIS = 20000;
    private const MAX_IMAGE_PIXELS = 40000000;
    private const MAX_ANNOTATION_ELEMENTS = 300;
    // A freehand stroke takes about 40 characters a point; the request body is capped at 256 KiB.
    private const MAX_PATH_BYTES = 200000;

    private function docs_media_types_by_extension() {
        return array(
            'jpg'  => array( 'image/jpeg', 'image/pjpeg' ),
            'jpeg' => array( 'image/jpeg', 'image/pjpeg' ),
            'png'  => array( 'image/png' ),
            'gif'  => array( 'image/gif' ),
            'webp' => array( 'image/webp' ),
            'mp4'  => array( 'video/mp4', 'application/mp4' ),
            'mov'  => array( 'video/quicktime' ),
            'webm' => array( 'video/webm' ),
            'm4v'  => array( 'video/mp4', 'video/x-m4v', 'application/mp4' ),
        );
    }

    private function allowed_docs_media_extensions() {
        return array_keys( $this->docs_media_types_by_extension() );
    }

    public function allowed_docs_media_mime_types() {
        $mime_types = array();
        foreach ( $this->docs_media_types_by_extension() as $extension_mime_types ) {
            $mime_types = array_merge( $mime_types, $extension_mime_types );
        }

        return array_values( array_unique( $mime_types ) );
    }

    private function is_heic_media_type( $mime_type ) {
        return in_array( strtolower( (string) $mime_type ), array( 'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence' ), true );
    }

    private function get_docs_media_folder( $scope, $tour_id ) {
        if ( 'tour' === $scope ) {
            $driver = new Community_Tour_Protected_Local_Media_Storage();
            $ready = $driver->ensure_ready();
            if ( is_wp_error( $ready ) ) {
                return $ready;
            }
            $target_dir = trailingslashit( $driver->get_root() ) . '.staging/docs/tour_' . (int) $tour_id;
            if ( ! file_exists( $target_dir ) && ! wp_mkdir_p( $target_dir ) ) {
                return new WP_Error( 'private_docs_staging_failed', __( 'Protected documentation staging could not be created.', 'community-tour' ), array( 'status' => 500 ) );
            }
            return array( $target_dir, '' );
        }

        $upload_dir = wp_upload_dir();
        $folder     = 'global';
        $target_dir = trailingslashit( $upload_dir['basedir'] ) . 'community-tour/docs/' . $folder;
        $url_dir    = trailingslashit( $upload_dir['baseurl'] ) . 'community-tour/docs/' . $folder;

        if ( ! file_exists( $target_dir ) ) {
            wp_mkdir_p( $target_dir );
            file_put_contents( trailingslashit( $target_dir ) . 'index.php', '<?php // Silence is golden.' );
        }

        return array( $target_dir, $url_dir );
    }

    public function reserve_docs_media_path( $scope, $tour_id, $placeholder_id, $file_name ) {
        $folder = $this->get_docs_media_folder( $scope, $tour_id );
        if ( is_wp_error( $folder ) ) {
            return $folder;
        }
        list( $target_dir, $url_dir ) = $folder;
        $path_info = pathinfo( sanitize_file_name( $file_name ) );
        $extension = isset( $path_info['extension'] ) ? '.' . strtolower( $path_info['extension'] ) : '';
        $base_name = sanitize_title( $placeholder_id . '-' . $path_info['filename'] );
        if ( empty( $base_name ) ) {
            $base_name = sanitize_title( $placeholder_id . '-media' );
        }

        $final_path = trailingslashit( $target_dir ) . $base_name . $extension;
        $i          = 1;
        while ( file_exists( $final_path ) ) {
            $final_path = trailingslashit( $target_dir ) . $base_name . '-' . $i . $extension;
            $i++;
        }

        $file_url = '' !== $url_dir ? trailingslashit( $url_dir ) . basename( $final_path ) : '';
        return array( $final_path, $file_url, strtolower( ltrim( $extension, '.' ) ) );
    }

    public function normalize_docs_media_mime_type( $mime_type ) {
        $mime_type = strtolower( trim( (string) $mime_type ) );
        $separator = strpos( $mime_type, ';' );
        return false === $separator ? $mime_type : trim( substr( $mime_type, 0, $separator ) );
    }

    private function file_looks_like_svg( $file_path ) {
        $handle = @fopen( $file_path, 'rb' );
        if ( ! $handle ) {
            return false;
        }

        $prefix = fread( $handle, 8192 );
        fclose( $handle );
        if ( ! is_string( $prefix ) || '' === $prefix ) {
            return false;
        }

        $prefix = preg_replace( '/^\xEF\xBB\xBF/', '', $prefix );
        return 1 === preg_match( '/<svg(?:\s|>)/i', $prefix );
    }

    private function sniff_docs_media_signature_type( $file_path ) {
        $header = @file_get_contents( $file_path, false, null, 0, 32 );
        if ( ! is_string( $header ) || '' === $header ) {
            return '';
        }

        if ( strlen( $header ) >= 3 && "\xFF\xD8\xFF" === substr( $header, 0, 3 ) ) {
            return 'image/jpeg';
        }
        if ( strlen( $header ) >= 8 && "\x89PNG\x0D\x0A\x1A\x0A" === substr( $header, 0, 8 ) ) {
            return 'image/png';
        }
        if ( 0 === strpos( $header, 'GIF87a' ) || 0 === strpos( $header, 'GIF89a' ) ) {
            return 'image/gif';
        }
        if ( strlen( $header ) >= 12 && 'RIFF' === substr( $header, 0, 4 ) && 'WEBP' === substr( $header, 8, 4 ) ) {
            return 'image/webp';
        }
        if ( strlen( $header ) >= 4 && "\x1A\x45\xDF\xA3" === substr( $header, 0, 4 ) ) {
            return 'video/webm';
        }
        if ( strlen( $header ) >= 12 && 'ftyp' === substr( $header, 4, 4 ) ) {
            $brand = substr( $header, 8, 4 );
            if ( 'qt  ' === $brand ) {
                return 'video/quicktime';
            }
            if ( in_array( $brand, array( 'isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'avc1', 'mp41', 'mp42', 'M4V ', 'MSNV', 'dash' ), true ) ) {
                return 'video/mp4';
            }
        }

        return '';
    }

    private function detect_docs_media_mime_type( $final_path ) {
        $signature_mime_type = $this->sniff_docs_media_signature_type( $final_path );
        if ( '' !== $signature_mime_type ) {
            return $signature_mime_type;
        }

        $mime_type = '';
        if ( function_exists( 'mime_content_type' ) ) {
            $mime_type = $this->normalize_docs_media_mime_type( @mime_content_type( $final_path ) );
        }

        return $mime_type;
    }

    private function docs_media_extensions_match( $expected, $actual ) {
        $expected = strtolower( (string) $expected );
        $actual   = strtolower( (string) $actual );
        if ( in_array( $expected, array( 'jpg', 'jpeg' ), true ) && in_array( $actual, array( 'jpg', 'jpeg' ), true ) ) {
            return true;
        }

        return $expected === $actual;
    }

    public function validate_docs_media_file_content( $file_path, $file_name, $fallback_mime_type = '' ) {
        $filetype = $this->validate_docs_media_file_type( $file_name );
        if ( is_wp_error( $filetype ) ) {
            return $filetype;
        }
        if ( ! is_file( $file_path ) || ! is_readable( $file_path ) || filesize( $file_path ) <= 0 ) {
            return new WP_Error( 'invalid_file_content', __( 'The selected media file is missing or empty.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( filesize( $file_path ) > self::MAX_MEDIA_FILE_BYTES ) {
            return new WP_Error( 'docs_media_too_large', __( 'Documentation media files may not exceed 32 MB.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $extension = strtolower( (string) $filetype['ext'] );
        if ( $this->file_looks_like_svg( $file_path ) ) {
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from docs media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }

        $allowed_mime_types = $this->docs_media_types_by_extension()[ $extension ];
        $fallback_mime_type = $this->normalize_docs_media_mime_type( $fallback_mime_type );
        if ( $this->is_heic_media_type( $fallback_mime_type ) ) {
            return new WP_Error( 'unsupported_heic', __( 'HEIC/HEIF photos must be converted to JPEG before upload. Please retry from the app or export the photo as JPEG.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( 'image/svg+xml' === $fallback_mime_type ) {
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from docs media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( '' !== $fallback_mime_type && ! in_array( $fallback_mime_type, $allowed_mime_types, true ) ) {
            return new WP_Error( 'invalid_file_content', __( 'The selected media content does not match its file extension and type.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $checked_filetype = function_exists( 'wp_check_filetype_and_ext' )
            ? wp_check_filetype_and_ext( $file_path, $file_name, null )
            : array();
        if (
            empty( $checked_filetype['ext'] )
            || empty( $checked_filetype['type'] )
            || ! empty( $checked_filetype['proper_filename'] )
            || ! $this->docs_media_extensions_match( $extension, $checked_filetype['ext'] )
            || ! in_array( $this->normalize_docs_media_mime_type( $checked_filetype['type'] ), $allowed_mime_types, true )
        ) {
            return new WP_Error( 'invalid_file_content', __( 'The selected media content does not match its file extension and type.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $mime_type = $this->detect_docs_media_mime_type( $file_path );
        if ( $this->is_heic_media_type( $mime_type ) ) {
            return new WP_Error( 'unsupported_heic', __( 'HEIC/HEIF photos must be converted to JPEG before upload. Please retry from the app or export the photo as JPEG.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( 'image/svg+xml' === $mime_type ) {
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from docs media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( ! in_array( $mime_type, $allowed_mime_types, true ) ) {
            return new WP_Error( 'invalid_file_content', __( 'The selected media content does not match its file extension and type.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( 0 === strpos( $mime_type, 'image/' ) ) {
            $dimensions = @getimagesize( $file_path );
            $width = is_array( $dimensions ) ? (int) $dimensions[0] : 0;
            $height = is_array( $dimensions ) ? (int) $dimensions[1] : 0;
            if (
                $width <= 0
                || $height <= 0
                || $width > self::MAX_IMAGE_AXIS
                || $height > self::MAX_IMAGE_AXIS
                || $width * $height > self::MAX_IMAGE_PIXELS
            ) {
                return new WP_Error( 'docs_image_dimensions_invalid', __( 'The documentation image dimensions are invalid or too large.', 'community-tour' ), array( 'status' => 413 ) );
            }
        }

        return $mime_type;
    }

    public function decode_annotations( $value ) {
        if ( empty( $value ) ) {
            return null;
        }

        if ( is_array( $value ) ) {
            return $value;
        }

        $decoded = json_decode( (string) $value, true );
        return is_array( $decoded ) ? $decoded : null;
    }

    public function normalize_annotations_for_storage( $annotations ) {
        if ( empty( $annotations ) ) {
            return '';
        }

        $decoded = is_string( $annotations ) ? json_decode( $annotations, true ) : $annotations;
        if ( ! is_array( $decoded ) ) {
            return '';
        }

        $view_box = isset( $decoded['viewBox'] ) ? preg_replace( '/[^0-9.\-\s]/', '', (string) $decoded['viewBox'] ) : '';
        $elements = isset( $decoded['elements'] ) && is_array( $decoded['elements'] ) ? $decoded['elements'] : array();

        $clean_elements = array();
        $allowed_types = array( 'path', 'rect', 'circle', 'arrow', 'textbox', 'text', 'arrowText' );
        foreach ( array_slice( $elements, 0, self::MAX_ANNOTATION_ELEMENTS ) as $element ) {
            if ( ! is_array( $element ) ) {
                continue;
            }

            $type = isset( $element['type'] ) ? sanitize_text_field( (string) $element['type'] ) : '';
            if ( 'arrowtext' === strtolower( $type ) ) {
                $type = 'arrowText';
            }
            if ( ! in_array( $type, $allowed_types, true ) ) {
                continue;
            }

            $clean = array(
                'id'     => isset( $element['id'] ) ? sanitize_key( $element['id'] ) : '',
                'type'   => $type,
                'color'  => isset( $element['color'] ) ? sanitize_hex_color( $element['color'] ) : '',
                'shadow' => ! isset( $element['shadow'] ) || false !== (bool) $element['shadow'],
            );

            foreach ( array( 'x', 'y', 'w', 'h', 'cx', 'cy', 'r', 'x1', 'y1', 'x2', 'y2', 'boxX', 'boxY', 'boxW', 'boxH', 'strokeWidth', 'fontSize', 'padding' ) as $numeric_key ) {
                if ( isset( $element[ $numeric_key ] ) && is_numeric( $element[ $numeric_key ] ) ) {
                    $clean[ $numeric_key ] = (float) $element[ $numeric_key ];
                }
            }

            if ( isset( $element['d'] ) ) {
                $clean['d'] = substr( preg_replace( '/[^MLCQAZmlcqaz0-9.,\-\s]/', '', (string) $element['d'] ), 0, self::MAX_PATH_BYTES );
            }
            if ( isset( $element['text'] ) ) {
                $clean['text'] = substr( sanitize_textarea_field( $element['text'] ), 0, 1000 );
            }
            if ( isset( $element['backgroundColor'] ) ) {
                $clean['backgroundColor'] = sanitize_text_field( $element['backgroundColor'] );
            }

            $clean_elements[] = array_filter(
                $clean,
                function( $value ) {
                    return '' !== $value && null !== $value;
                }
            );
        }

        if ( empty( $clean_elements ) ) {
            return '';
        }

        return wp_json_encode(
            array(
                'viewBox'  => trim( $view_box ),
                'elements' => $clean_elements,
            ),
            JSON_UNESCAPED_SLASHES
        );
    }

    public function validate_docs_media_file_type( $file_name ) {
        $extension = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
        if ( in_array( $extension, array( 'heic', 'heif' ), true ) ) {
            return new WP_Error( 'unsupported_heic', __( 'HEIC/HEIF photos must be converted to JPEG before upload. Please retry from the app or export the photo as JPEG.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( 'svg' === $extension ) {
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from docs media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }

        $filetype = wp_check_filetype( $file_name, null );
        $filetype_extension = strtolower( (string) $filetype['ext'] );
        $filetype_mime_type = $this->normalize_docs_media_mime_type( $filetype['type'] );
        $types_by_extension = $this->docs_media_types_by_extension();
        if (
            empty( $filetype_extension )
            || ! in_array( $filetype_extension, $this->allowed_docs_media_extensions(), true )
            || empty( $filetype_mime_type )
            || ! in_array( $filetype_mime_type, $types_by_extension[ $filetype_extension ], true )
        ) {
            return new WP_Error( 'invalid_file_type', __( 'Only images and browser-friendly video clips are allowed.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $filetype['ext']  = $filetype_extension;
        $filetype['type'] = $filetype_mime_type;
        return $filetype;
    }
}
