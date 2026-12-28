<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns MIME validation and bounded EXIF/application metadata normalization.
 */
class Community_Tour_Upload_Metadata_Service {
    private const MAX_IMAGE_DIMENSION = 16384;

    public function detect_mime_type( $file_path ) {
        $ext = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
        if ( $ext === 'svg' ) {
            return 'image/svg+xml';
        }
        return mime_content_type( $file_path );
    }

    public function ensure_metadata_column() {
        global $wpdb;
        $column_exists = $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}ct_media LIKE 'metadata'" );
        if ( empty( $column_exists ) ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_media ADD metadata LONGTEXT" );
        }
        $size_column_exists = $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}ct_media LIKE 'file_size'" );
        if ( empty( $size_column_exists ) ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_media ADD file_size BIGINT UNSIGNED NOT NULL DEFAULT 0" );
        }
    }

    public function normalize_media_metadata( $metadata ) {
        if ( is_string( $metadata ) ) {
            $decoded = json_decode( $metadata, true );
            if ( ! is_array( $decoded ) ) {
                $decoded = json_decode( wp_unslash( $metadata ), true );
            }
            $metadata = is_array( $decoded ) ? $decoded : array();
        }
        if ( ! is_array( $metadata ) ) {
            return array();
        }

        $normalized = array();
        if ( isset( $metadata['lat'] ) && is_numeric( $metadata['lat'] ) ) {
            $lat = (float) $metadata['lat'];
            if ( $lat >= -90 && $lat <= 90 ) {
                $normalized['lat'] = $lat;
            }
        }
        if ( isset( $metadata['lng'] ) && is_numeric( $metadata['lng'] ) ) {
            $lng = (float) $metadata['lng'];
            if ( $lng >= -180 && $lng <= 180 ) {
                $normalized['lng'] = $lng;
            }
        }
        if ( ! empty( $metadata['capturedDate'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $metadata['capturedDate'] ) ) {
            $normalized['capturedDate'] = sanitize_text_field( $metadata['capturedDate'] );
        }
        if ( isset( $metadata['capturedMinutes'] ) && is_numeric( $metadata['capturedMinutes'] ) ) {
            $minutes = (int) $metadata['capturedMinutes'];
            if ( $minutes >= 0 && $minutes < 1440 ) {
                $normalized['capturedMinutes'] = $minutes;
            }
        }
        if ( isset( $metadata['captureCandidates'] ) && is_array( $metadata['captureCandidates'] ) ) {
            $candidates = array();
            foreach ( array_slice( $metadata['captureCandidates'], 0, 8 ) as $candidate ) {
                if ( ! is_array( $candidate ) || empty( $candidate['date'] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $candidate['date'] ) ) {
                    continue;
                }
                $item = array( 'date' => sanitize_text_field( $candidate['date'] ) );
                if ( isset( $candidate['minutes'] ) && is_numeric( $candidate['minutes'] ) ) {
                    $candidate_minutes = (int) $candidate['minutes'];
                    if ( $candidate_minutes >= 0 && $candidate_minutes < 1440 ) {
                        $item['minutes'] = $candidate_minutes;
                    }
                }
                if ( ! empty( $candidate['source'] ) ) {
                    $item['source'] = substr( sanitize_text_field( $candidate['source'] ), 0, 100 );
                }
                $candidates[] = $item;
            }
            if ( ! empty( $candidates ) ) {
                $normalized['captureCandidates'] = $candidates;
                if ( empty( $normalized['capturedDate'] ) ) {
                    $normalized['capturedDate'] = $candidates[0]['date'];
                }
                if ( ! isset( $normalized['capturedMinutes'] ) && isset( $candidates[0]['minutes'] ) ) {
                    $normalized['capturedMinutes'] = $candidates[0]['minutes'];
                }
            }
        }
        if ( isset( $metadata['orientation'] ) && is_numeric( $metadata['orientation'] ) ) {
            $orientation = (int) $metadata['orientation'];
            if ( $orientation >= 1 && $orientation <= 8 ) {
                $normalized['orientation'] = $orientation;
            }
        }
        if ( isset( $metadata['credit'] ) && is_array( $metadata['credit'] ) ) {
            $normalized['credit'] = array_filter(
                array(
                    'creator'    => substr( sanitize_text_field( (string) ( $metadata['credit']['creator'] ?? '' ) ), 0, 500 ),
                    'license'    => substr( sanitize_text_field( (string) ( $metadata['credit']['license'] ?? '' ) ), 0, 100 ),
                    'source_url' => substr( esc_url_raw( (string) ( $metadata['credit']['source_url'] ?? '' ) ), 0, 2048 ),
                )
            );
        }

        return $normalized;
    }

    private function parse_exif_rational( $value ) {
        if ( is_array( $value ) ) {
            $value = reset( $value );
        }
        if ( is_numeric( $value ) ) {
            return (float) $value;
        }
        if ( is_string( $value ) && strpos( $value, '/' ) !== false ) {
            list( $num, $den ) = array_pad( explode( '/', $value, 2 ), 2, 1 );
            $den = (float) $den;
            return 0.0 === $den ? 0.0 : (float) $num / $den;
        }
        return 0.0;
    }

    private function gps_to_decimal( $coord, $ref ) {
        if ( ! is_array( $coord ) || count( $coord ) < 3 ) {
            return null;
        }
        $degrees = $this->parse_exif_rational( $coord[0] );
        $minutes = $this->parse_exif_rational( $coord[1] );
        $seconds = $this->parse_exif_rational( $coord[2] );
        $decimal = $degrees + ( $minutes / 60 ) + ( $seconds / 3600 );
        return in_array( strtoupper( (string) $ref ), array( 'S', 'W' ), true ) ? -$decimal : $decimal;
    }

    private function parse_exif_datetime_candidate( $value, $source = 'local' ) {
        if ( empty( $value ) || ! is_string( $value ) ) {
            return null;
        }
        if ( ! preg_match( '/^(\d{4})[:-](\d{2})[:-](\d{2})[ T](\d{1,2}):(\d{2})/', $value, $match ) ) {
            return null;
        }
        $minutes = ( (int) $match[4] * 60 ) + (int) $match[5];
        if ( $minutes < 0 || $minutes >= 1440 ) {
            return null;
        }
        return array(
            'date'    => $match[1] . '-' . $match[2] . '-' . $match[3],
            'minutes' => $minutes,
            'source'  => $source,
        );
    }

    public function extract_image_metadata( $file_path, $mime_type ) {
        if ( strpos( $mime_type, 'image/' ) !== 0 || 'image/svg+xml' === $mime_type || ! function_exists( 'exif_read_data' ) ) {
            return array();
        }

        $exif = @exif_read_data( $file_path, null, true );
        if ( ! is_array( $exif ) ) {
            return array();
        }

        $flat = array();
        foreach ( $exif as $section ) {
            if ( is_array( $section ) ) {
                $flat = array_merge( $flat, $section );
            }
        }

        $metadata = array();
        if ( isset( $flat['GPSLatitude'], $flat['GPSLatitudeRef'], $flat['GPSLongitude'], $flat['GPSLongitudeRef'] ) ) {
            $lat = $this->gps_to_decimal( $flat['GPSLatitude'], $flat['GPSLatitudeRef'] );
            $lng = $this->gps_to_decimal( $flat['GPSLongitude'], $flat['GPSLongitudeRef'] );
            if ( null !== $lat && null !== $lng ) {
                $metadata['lat'] = $lat;
                $metadata['lng'] = $lng;
            }
        }

        $candidates = array();
        foreach ( array( 'DateTimeOriginal', 'DateTimeDigitized', 'DateTime' ) as $date_key ) {
            $candidate = $this->parse_exif_datetime_candidate( isset( $flat[ $date_key ] ) ? $flat[ $date_key ] : '', 'local' );
            if ( $candidate ) {
                $candidates[] = $candidate;
            }
        }
        if ( ! empty( $flat['GPSDateStamp'] ) && ! empty( $flat['GPSTimeStamp'] ) && is_array( $flat['GPSTimeStamp'] ) ) {
            $date = str_replace( ':', '-', (string) $flat['GPSDateStamp'] );
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
                $hours = (int) $this->parse_exif_rational( $flat['GPSTimeStamp'][0] );
                $minutes = (int) $this->parse_exif_rational( $flat['GPSTimeStamp'][1] );
                if ( $hours >= 0 && $hours < 24 && $minutes >= 0 && $minutes < 60 ) {
                    $candidates[] = array( 'date' => $date, 'minutes' => ( $hours * 60 ) + $minutes, 'source' => 'gps' );
                }
            }
        }
        if ( ! empty( $candidates ) ) {
            $metadata['captureCandidates'] = $candidates;
            $metadata['capturedDate'] = $candidates[0]['date'];
            $metadata['capturedMinutes'] = isset( $candidates[0]['minutes'] ) ? $candidates[0]['minutes'] : null;
        }

        if ( isset( $flat['Orientation'] ) && is_numeric( $flat['Orientation'] ) ) {
            $metadata['orientation'] = (int) $flat['Orientation'];
        }

        return $this->normalize_media_metadata( $metadata );
    }

    public function metadata_for_response( $metadata ) {
        return $this->normalize_media_metadata( $metadata );
    }

    /**
     * GD needs four bytes or more for every pixel at once; Imagick can work
     * from disk.
     */
    private static function max_image_pixels() {
        return (int) apply_filters( 'community_tour_max_image_pixels', extension_loaded( 'imagick' ) ? 100000000 : 40000000 );
    }

    public function validate_media_file( $file_path ) {
        if ( ! file_exists( $file_path ) || filesize( $file_path ) === 0 ) {
            return new WP_Error( 'invalid_file', __( 'Media file is missing or empty.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $mime_type = strtolower( (string) $this->detect_mime_type( $file_path ) );
        if ( $mime_type === '' ) {
            return new WP_Error( 'invalid_file_type', __( 'Could not detect media file type.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( in_array( $mime_type, array( 'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence' ), true ) ) {
            return new WP_Error( 'unsupported_heic', __( 'HEIC/HEIF photos must be converted to JPEG before upload. Please retry from the app or export the photo as JPEG.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( 'image/svg+xml' === $mime_type ) {
            return new WP_Error( 'unsafe_svg', __( 'SVG uploads are not accepted because active content cannot be served safely from media storage.', 'community-tour' ), array( 'status' => 415 ) );
        }

        $allowed = array(
            'image/jpeg'      => 'jpg',
            'image/jpg'       => 'jpg',
            'image/pjpeg'     => 'jpg',
            'image/png'       => 'png',
            'image/gif'       => 'gif',
            'image/webp'      => 'webp',
            'video/mp4'       => 'mp4',
            'video/x-m4v'     => 'm4v',
            'video/webm'      => 'webm',
            'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',
            'video/ogg'       => 'ogv',
        );
        if ( ! isset( $allowed[ $mime_type ] ) ) {
            return new WP_Error( 'invalid_file_type', __( 'Only supported image and video formats may be uploaded.', 'community-tour' ), array( 'status' => 415 ) );
        }
        if ( 0 === strpos( $mime_type, 'image/' ) ) {
            $dimensions = @getimagesize( $file_path );
            $width = is_array( $dimensions ) ? (int) $dimensions[0] : 0;
            $height = is_array( $dimensions ) ? (int) $dimensions[1] : 0;
            if ( $width <= 0 || $height <= 0 ) {
                return new WP_Error( 'unreadable_image', __( 'This photo is damaged and could not be read. Please choose another copy of it.', 'community-tour' ), array( 'status' => 415 ) );
            }
            $max_pixels = self::max_image_pixels();
            if ( max( $width, $height ) > self::MAX_IMAGE_DIMENSION || $width * $height > $max_pixels ) {
                return new WP_Error(
                    'image_dimensions_too_large',
                    sprintf(
                        'This photo is %1$s by %2$s pixels, which is too large for this site. The limit is %3$d megapixels and %4$s pixels a side. Please save a smaller copy of it and add that one.',
                        number_format( $width ),
                        number_format( $height ),
                        intdiv( $max_pixels, 1000000 ),
                        number_format( self::MAX_IMAGE_DIMENSION )
                    ),
                    array( 'status' => 413 )
                );
            }
        }

        return array(
            'mime_type' => $mime_type,
            'extension' => $allowed[ $mime_type ],
        );
    }
}
