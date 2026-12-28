<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Removes location, device and other personal data from files on their way to
 * other people. Works on copies in memory; stored originals keep everything.
 *
 * JPEG, PNG, WebP, MP4 and QuickTime files are cleaned. GIF, WebM, AVI and Ogg
 * files pass through: phones do not write a location into them.
 */
class Community_Tour_Media_Cleaning_Service {
    private const PNG_CHUNKS = array( 'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'hIST', 'pHYs', 'sPLT', 'acTL', 'fcTL', 'fdAT' );
    private const VIDEO_TRACKS = array( 'vide', 'soun', 'sbtl', 'subt', 'text', 'clcp', 'tmcd', 'auxv', 'pict' );
    private const VIDEO_CONTAINERS = array( 'moov', 'trak', 'mdia', 'minf', 'stbl' );
    private const MAX_VIDEO_INDEX_BYTES = 32 * 1024 * 1024;

    /**
     * The EXIF orientation of an image, 1 when it has none.
     */
    public static function orientation( $bytes, $mime_type ) {
        $tiff = '';
        if ( 'image/jpeg' === $mime_type ) {
            foreach ( self::jpeg_segments( $bytes ) as $segment ) {
                if ( 0xE1 === $segment['marker'] && 0 === strpos( $segment['data'], "Exif\0\0" ) ) {
                    $tiff = substr( $segment['data'], 6 );
                    break;
                }
            }
        } elseif ( 'image/png' === $mime_type ) {
            foreach ( self::png_chunks( $bytes ) as $chunk ) {
                $tiff = 'eXIf' === $chunk['type'] ? $chunk['data'] : $tiff;
            }
        } elseif ( 'image/webp' === $mime_type ) {
            foreach ( self::webp_chunks( $bytes ) as $chunk ) {
                $tiff = 'EXIF' === $chunk['type'] ? preg_replace( '/^Exif\0\0/', '', $chunk['data'] ) : $tiff;
            }
        }
        return self::tiff_orientation( $tiff );
    }

    private static function tiff_orientation( $tiff ) {
        if ( strlen( $tiff ) < 14 || ! in_array( substr( $tiff, 0, 2 ), array( 'II', 'MM' ), true ) ) {
            return 1;
        }
        list( $short, $long ) = 'II' === substr( $tiff, 0, 2 ) ? array( 'v', 'V' ) : array( 'n', 'N' );
        $offset = unpack( $long, $tiff, 4 )[1];
        if ( $offset + 2 > strlen( $tiff ) ) {
            return 1;
        }
        $count = unpack( $short, $tiff, $offset )[1];
        for ( $index = 0; $index < $count; $index++ ) {
            $entry = $offset + 2 + 12 * $index;
            if ( $entry + 12 > strlen( $tiff ) ) {
                break;
            }
            if ( 0x0112 === unpack( $short, $tiff, $entry )[1] ) {
                $orientation = unpack( $short, $tiff, $entry + 8 )[1];
                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }
        return 1;
    }

    /**
     * Turn an EXIF orientation further clockwise. Each orientation is an
     * optional mirroring followed by a clockwise rotation.
     */
    public static function rotate_orientation( $orientation, $clockwise_degrees ) {
        $upright = array( 1, 6, 3, 8 );
        $mirrored = array( 2, 7, 4, 5 );
        $family = in_array( $orientation, $mirrored, true ) ? $mirrored : $upright;
        $turns = (int) array_search( $orientation, $family, true ) + intdiv( (int) $clockwise_degrees, 90 );
        return $family[ $turns % 4 ];
    }

    /**
     * A copy of an image without metadata. Only JPEG can carry the orientation
     * along; other formats must be turned upright before they get here.
     *
     * @return string|WP_Error
     */
    public static function clean_image( $bytes, $mime_type, $orientation = 1 ) {
        switch ( $mime_type ) {
            case 'image/jpeg':
                $clean = self::clean_jpeg( $bytes, (int) $orientation );
                break;
            case 'image/png':
                $clean = self::clean_png( $bytes );
                break;
            case 'image/webp':
                $clean = self::clean_webp( $bytes );
                break;
            default:
                return $bytes;
        }
        return '' !== $clean
            ? $clean
            : new WP_Error( 'unreadable_image', __( 'This photo is damaged and cannot be shown.', 'community-tour' ), array( 'status' => 404 ) );
    }

    /**
     * The segments before the first scan. The last entry is the scan itself.
     */
    private static function jpeg_segments( $bytes ) {
        $segments = array();
        $length = strlen( $bytes );
        if ( "\xFF\xD8" !== substr( $bytes, 0, 2 ) ) {
            return $segments;
        }
        $offset = 2;
        while ( $offset + 4 <= $length && "\xFF" === $bytes[ $offset ] ) {
            $marker = ord( $bytes[ $offset + 1 ] );
            if ( 0xFF === $marker ) {
                $offset++;
                continue;
            }
            $size = unpack( 'n', $bytes, $offset + 2 )[1];
            if ( $size < 2 || $offset + 2 + $size > $length ) {
                break;
            }
            if ( 0xDA === $marker ) {
                $segments[] = array( 'marker' => $marker, 'offset' => $offset );
                break;
            }
            $segments[] = array( 'marker' => $marker, 'data' => substr( $bytes, $offset + 4, $size - 2 ) );
            $offset += 2 + $size;
        }
        return $segments;
    }

    private static function clean_jpeg( $bytes, $orientation ) {
        $segments = self::jpeg_segments( $bytes );
        $scan = array_pop( $segments );
        if ( 0xDA !== ( $scan['marker'] ?? 0 ) ) {
            return '';
        }

        $jfif = '';
        $header = '';
        foreach ( $segments as $segment ) {
            $marker = $segment['marker'];
            $data = $segment['data'];
            if ( 0xE0 === $marker ) {
                // Without the small preview that may follow the header.
                $jfif = 0 === strpos( $data, "JFIF\0" ) ? self::jpeg_segment( 0xE0, substr( $data, 0, 12 ) . "\0\0" ) : $jfif;
                continue;
            }
            $is_metadata = 0xFE === $marker || ( $marker >= 0xE1 && $marker <= 0xEF );
            $is_needed = ( 0xE2 === $marker && 0 === strpos( $data, "ICC_PROFILE\0" ) ) || ( 0xEE === $marker && 0 === strpos( $data, 'Adobe' ) );
            if ( ! $is_metadata || $is_needed ) {
                $header .= self::jpeg_segment( $marker, $data );
            }
        }
        $exif = $orientation > 1
            ? self::jpeg_segment( 0xE1, "Exif\0\0MM\0*" . pack( 'NnnnNnnN', 8, 1, 0x0112, 3, 1, $orientation, 0, 0 ) )
            : '';

        return "\xFF\xD8" . $jfif . $exif . $header . self::jpeg_scans( $bytes, $scan['offset'] );
    }

    /**
     * The image data up to its end marker. Phones put further pictures and
     * whole videos, with their own metadata, behind it.
     */
    private static function jpeg_scans( $bytes, $start ) {
        $scans = '';
        $offset = $start;
        while ( preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $matches, PREG_OFFSET_CAPTURE, $offset ) ) {
            $offset = $matches[0][1];
            $marker = ord( $bytes[ $offset + 1 ] );
            if ( 0xD9 === $marker || $offset + 4 > strlen( $bytes ) ) {
                return $scans . substr( $bytes, $start, $offset - $start ) . "\xFF\xD9";
            }
            $next = min( strlen( $bytes ), $offset + 2 + unpack( 'n', $bytes, $offset + 2 )[1] );
            if ( 0xFE === $marker || ( $marker >= 0xE0 && $marker <= 0xEF ) ) {
                $scans .= substr( $bytes, $start, $offset - $start );
                $start = $next;
            }
            $offset = $next;
        }
        // A photo that was cut off still shows its first part.
        return $scans . substr( $bytes, $start ) . "\xFF\xD9";
    }

    private static function jpeg_segment( $marker, $data ) {
        return "\xFF" . chr( $marker ) . pack( 'n', strlen( $data ) + 2 ) . $data;
    }

    private static function png_chunks( $bytes ) {
        $chunks = array();
        $length = strlen( $bytes );
        $offset = "\x89PNG\r\n\x1A\n" === substr( $bytes, 0, 8 ) ? 8 : $length;
        while ( $offset + 12 <= $length ) {
            $size = unpack( 'N', $bytes, $offset )[1];
            $type = substr( $bytes, $offset + 4, 4 );
            if ( $offset + 12 + $size > $length ) {
                break;
            }
            $chunks[] = array( 'type' => $type, 'data' => substr( $bytes, $offset + 8, $size ), 'raw' => substr( $bytes, $offset, 12 + $size ) );
            $offset += 12 + $size;
            if ( 'IEND' === $type ) {
                break;
            }
        }
        return $chunks;
    }

    private static function clean_png( $bytes ) {
        $clean = '';
        $type = '';
        foreach ( self::png_chunks( $bytes ) as $chunk ) {
            $type = $chunk['type'];
            // Chunks that a decoder needs have a capital first letter.
            if ( ctype_upper( $type[0] ) || in_array( $type, self::PNG_CHUNKS, true ) ) {
                $clean .= $chunk['raw'];
            }
        }
        return 'IEND' === $type ? "\x89PNG\r\n\x1A\n" . $clean : '';
    }

    private static function webp_chunks( $bytes ) {
        $chunks = array();
        if ( 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
            return $chunks;
        }
        $length = min( strlen( $bytes ), 8 + unpack( 'V', $bytes, 4 )[1] );
        $offset = 12;
        while ( $offset + 8 <= $length ) {
            $size = unpack( 'V', $bytes, $offset + 4 )[1];
            if ( $offset + 8 + $size > $length ) {
                break;
            }
            $chunks[] = array( 'type' => substr( $bytes, $offset, 4 ), 'data' => substr( $bytes, $offset + 8, $size ) );
            $offset += 8 + $size + ( $size % 2 );
        }
        return $chunks;
    }

    private static function clean_webp( $bytes ) {
        $clean = '';
        foreach ( self::webp_chunks( $bytes ) as $chunk ) {
            $data = $chunk['data'];
            if ( ! in_array( $chunk['type'], array( 'VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP' ), true ) ) {
                continue;
            }
            if ( 'VP8X' === $chunk['type'] ) {
                // Clear the flags that announce EXIF and XMP.
                $data[0] = chr( ord( $data[0] ) & ~0x0C );
            }
            $clean .= $chunk['type'] . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\0" : '' );
        }
        return preg_match( '/VP8[ L]|ANMF/', $clean ) ? 'RIFF' . pack( 'V', strlen( $clean ) + 4 ) . 'WEBP' . $clean : '';
    }

    /**
     * The parts of an MP4 or QuickTime file to overwrite while sending it:
     * user data, metadata and data tracks, which hold the place, the device
     * and, in some cameras, the whole route. The size of the file stays the
     * same, so that seeking keeps working.
     *
     * @return array|WP_Error List of array( offset, length, replacement ),
     *                        where the replacement is '' for zeros.
     */
    public static function video_ranges_to_blank( $path ) {
        $handle = fopen( $path, 'rb' );
        if ( ! $handle ) {
            return new WP_Error( 'missing_file', __( 'This video could not be read.', 'community-tour' ), array( 'status' => 404 ) );
        }
        $ranges = array();
        $size = (int) filesize( $path );
        $offset = 0;
        while ( $offset + 8 <= $size ) {
            fseek( $handle, $offset );
            $box = self::box_header( (string) fread( $handle, 16 ), 0, $size - $offset );
            if ( null === $box ) {
                break;
            }
            if ( 'moov' === $box['type'] ) {
                if ( $box['size'] > self::MAX_VIDEO_INDEX_BYTES ) {
                    fclose( $handle );
                    return new WP_Error( 'unreadable_video', __( 'This video cannot be shown.', 'community-tour' ), array( 'status' => 404 ) );
                }
                fseek( $handle, $offset );
                $index = (string) stream_get_contents( $handle, $box['size'] );
                self::collect_video_ranges( $index, 0, strlen( $index ), $offset, $ranges );
            } elseif ( in_array( $box['type'], array( 'uuid', 'meta', 'udta' ), true ) ) {
                self::blank_box( $box, $offset, $ranges );
            }
            $offset += $box['size'];
        }
        fclose( $handle );
        return $ranges;
    }

    private static function box_header( $data, $offset, $available ) {
        if ( strlen( $data ) < $offset + 8 ) {
            return null;
        }
        $size = unpack( 'N', $data, $offset )[1];
        $header = 8;
        if ( 1 === $size && strlen( $data ) >= $offset + 16 ) {
            $size = unpack( 'J', $data, $offset + 8 )[1];
            $header = 16;
        } elseif ( 0 === $size ) {
            $size = $available;
        }
        return $size < $header || $size > $available
            ? null
            : array( 'type' => substr( $data, $offset + 4, 4 ), 'size' => $size, 'header' => $header );
    }

    private static function blank_box( $box, $file_offset, &$ranges ) {
        $ranges[] = array( $file_offset + 4, 4, 'free' );
        $ranges[] = array( $file_offset + $box['header'], $box['size'] - $box['header'], '' );
    }

    private static function collect_video_ranges( $index, $start, $end, $file_offset, &$ranges ) {
        while ( $start < $end ) {
            $box = self::box_header( $index, $start, $end - $start );
            if ( null === $box ) {
                return;
            }
            $body = $start + $box['header'];
            $next = $start + $box['size'];
            if ( in_array( $box['type'], array( 'udta', 'meta', 'uuid' ), true ) ) {
                self::blank_box( $box, $file_offset + $start, $ranges );
            } elseif ( 'trak' === $box['type'] && self::is_data_track( $index, $body, $next ) ) {
                foreach ( self::track_samples( $index, $body, $next ) as $samples ) {
                    $ranges[] = $samples;
                }
                self::blank_box( $box, $file_offset + $start, $ranges );
            } elseif ( in_array( $box['type'], self::VIDEO_CONTAINERS, true ) ) {
                self::collect_video_ranges( $index, $body, $next, $file_offset, $ranges );
            }
            $start = $next;
        }
    }

    /**
     * The position and length of the content of a nested box.
     */
    private static function find_box( $index, $start, $end, $path ) {
        foreach ( $path as $type ) {
            $found = false;
            while ( $start < $end ) {
                $box = self::box_header( $index, $start, $end - $start );
                if ( null === $box ) {
                    return null;
                }
                if ( $type === $box['type'] ) {
                    $end = $start + $box['size'];
                    $start += $box['header'];
                    $found = true;
                    break;
                }
                $start += $box['size'];
            }
            if ( ! $found ) {
                return null;
            }
        }
        return array( $start, $end );
    }

    private static function is_data_track( $index, $start, $end ) {
        $handler = self::find_box( $index, $start, $end, array( 'mdia', 'hdlr' ) );
        return null !== $handler && ! in_array( substr( $index, $handler[0] + 8, 4 ), self::VIDEO_TRACKS, true );
    }

    /**
     * Where in the file the content of a track is stored, chunk by chunk.
     */
    private static function track_samples( $index, $start, $end ) {
        $tables = array();
        foreach ( array( 'stsc', 'stsz', 'stco', 'co64' ) as $type ) {
            $box = self::find_box( $index, $start, $end, array( 'mdia', 'minf', 'stbl', $type ) );
            $tables[ $type ] = $box ? substr( $index, $box[0] + 4, $box[1] - $box[0] - 4 ) : '';
        }
        $format = '' !== $tables['co64'] ? 'J' : 'N';
        $offsets = array_values( unpack( $format . '*', substr( $tables['co64'] ?: $tables['stco'], 4 ) ) ?: array() );
        $sizes = array_values( unpack( 'N*', $tables['stsz'] ) ?: array() );
        $runs = array_chunk( array_values( unpack( 'N*', substr( $tables['stsc'], 4 ) ) ?: array() ), 3 );
        $same_size = $sizes[0] ?? 0;

        $ranges = array();
        $sample = 0;
        $run = 0;
        foreach ( $offsets as $chunk => $offset ) {
            while ( isset( $runs[ $run + 1 ] ) && $runs[ $run + 1 ][0] <= $chunk + 1 ) {
                $run++;
            }
            $count = $runs[ $run ][1] ?? 0;
            $length = $same_size > 0 ? $same_size * $count : array_sum( array_slice( $sizes, 2 + $sample, $count ) );
            $sample += $count;
            $ranges[] = array( $offset, $length, '' );
        }
        return $ranges;
    }

    /**
     * Apply the ranges to one piece of a file.
     */
    public static function blank_buffer( $buffer, $position, $ranges ) {
        $end = $position + strlen( $buffer );
        foreach ( $ranges as list( $offset, $length, $replacement ) ) {
            $from = max( $position, $offset );
            $to = min( $end, $offset + $length );
            if ( $from < $to ) {
                $content = '' === $replacement
                    ? str_repeat( "\0", $to - $from )
                    : substr( $replacement, $from - $offset, $to - $from );
                $buffer = substr_replace( $buffer, $content, $from - $position, $to - $from );
            }
        }
        return $buffer;
    }
}
