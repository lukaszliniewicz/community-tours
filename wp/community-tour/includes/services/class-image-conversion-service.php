<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-cleaning-service.php';

/**
 * Converts source images into bounded derivative profiles.
 */
class Community_Tour_Image_Conversion_Service {
    private const DEFAULT_QUALITY = 82;

    public static function inspect_source( $source_path, $fallback_mime = '' ) {
        $source_path = wp_normalize_path( $source_path );
        if ( '' === $source_path || ! file_exists( $source_path ) || ! is_readable( $source_path ) ) {
            return new WP_Error( 'missing_file', __( 'The Community Tour source image is missing or unreadable.', 'community-tour' ) );
        }

        $image = @getimagesize( $source_path );
        $mime_type = ! empty( $image['mime'] )
            ? $image['mime']
            : self::detect_mime_type( $source_path, $fallback_mime );
        if ( ! self::supports_source_mime( $mime_type ) ) {
            return new WP_Error( 'community_tour_unsupported_media', __( 'Only JPEG, PNG, and WebP sources can generate Community Tour derivatives.', 'community-tour' ) );
        }

        return array(
            'path'   => $source_path,
            'mime'   => $mime_type,
            'width'  => isset( $image[0] ) ? (int) $image[0] : 0,
            'height' => isset( $image[1] ) ? (int) $image[1] : 0,
        );
    }

    public static function preferred_output_format( $source_path ) {
        $extension = strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) );
        $mime_type = self::mime_type_from_extension( $extension );
        $can_use_cwebp = self::should_try_cwebp() && ! is_wp_error( self::get_cwebp_binary() );

        if ( $can_use_cwebp || self::image_editor_supports_webp() ) {
            return array(
                'extension' => 'webp',
                'mime_type' => 'image/webp',
            );
        }
        if ( 'webp' === $extension ) {
            return new WP_Error( 'community_tour_webp_unavailable', __( 'WebP derivatives require cwebp or WordPress WebP support on this host.', 'community-tour' ) );
        }
        if ( '' === $mime_type ) {
            return new WP_Error( 'community_tour_output_unsupported', __( 'Could not determine an output format for Community Tour derivatives.', 'community-tour' ) );
        }
        return array(
            'extension' => $extension,
            'mime_type' => $mime_type,
        );
    }

    /**
     * Write a smaller, upright copy without personal metadata.
     *
     * @param int $orientation The EXIF orientation to apply to the source.
     */
    public static function create_derivative( $source, $target_path, $definition, $output_format, $orientation = 1 ) {
        $result = null;
        // cwebp cannot turn or mirror a picture.
        if ( 1 === $orientation && 'image/webp' === $output_format['mime_type'] && self::should_try_cwebp() ) {
            $result = self::convert_with_cwebp( $source, $target_path, $definition );
            if ( is_wp_error( $result ) && self::is_cwebp_required() ) {
                return $result;
            }
        }
        if ( is_wp_error( $result ) || null === $result ) {
            $result = self::convert_with_wordpress_editor( $source, $target_path, $definition, $output_format, $orientation );
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        // Some image libraries copy the location into the smaller file.
        $clean = Community_Tour_Media_Cleaning_Service::clean_image( (string) file_get_contents( $target_path ), $output_format['mime_type'] );
        if ( is_wp_error( $clean ) ) {
            return $clean;
        }
        if ( strlen( $clean ) !== file_put_contents( $target_path, $clean ) ) {
            return new WP_Error( 'derivative_write_failed', __( 'Could not write the Community Tour derivative.', 'community-tour' ) );
        }
        $result['bytes'] = strlen( $clean );
        return $result;
    }

    private static function convert_with_cwebp( $source, $target_path, $definition ) {
        $binary = self::get_cwebp_binary();
        if ( is_wp_error( $binary ) ) {
            return $binary;
        }

        $fit = self::fit_dimensions(
            (int) $source['width'],
            (int) $source['height'],
            (int) $definition['max_width'],
            (int) $definition['max_height']
        );
        $command = escapeshellarg( $binary ) . ' -quiet -mt -metadata icc -q ' . self::DEFAULT_QUALITY;
        if ( ! empty( $fit['needs_resize'] ) ) {
            $command .= ' -resize ' . (int) $fit['width'] . ' ' . (int) $fit['height'];
        }
        $command .= ' ' . escapeshellarg( $source['path'] ) . ' -o ' . escapeshellarg( $target_path );

        $execution = self::run_shell_command( $command );
        if ( is_wp_error( $execution ) ) {
            return $execution;
        }
        if ( 0 !== (int) $execution['exit_code'] || ! file_exists( $target_path ) ) {
            return new WP_Error(
                'cwebp_failed',
                'Community Tour cwebp conversion failed. ' . self::summarize_command_output( $execution['output'] ?? '' )
            );
        }

        $image = @getimagesize( $target_path );
        return array(
            'width'     => isset( $image[0] ) ? (int) $image[0] : (int) $fit['width'],
            'height'    => isset( $image[1] ) ? (int) $image[1] : (int) $fit['height'],
            'converter' => 'cwebp',
        );
    }

    private static function convert_with_wordpress_editor( $source, $target_path, $definition, $output_format, $orientation ) {
        $editor = wp_get_image_editor( $source['path'] );
        if ( is_wp_error( $editor ) ) {
            return $editor;
        }
        $editor->set_quality( self::DEFAULT_QUALITY );

        // Resize first: turning the full picture needs far more memory.
        $is_sideways = $orientation >= 5;
        $max_width = (int) $definition[ $is_sideways ? 'max_height' : 'max_width' ];
        $max_height = (int) $definition[ $is_sideways ? 'max_width' : 'max_height' ];
        $size = $editor->get_size();
        if ( (int) $size['width'] > $max_width || (int) $size['height'] > $max_height ) {
            $resized = $editor->resize( $max_width, $max_height, false );
            if ( is_wp_error( $resized ) ) {
                return $resized;
            }
        }
        $upright = self::apply_orientation( $editor, $orientation );
        if ( is_wp_error( $upright ) ) {
            return $upright;
        }

        $saved = $editor->save( $target_path, $output_format['mime_type'] );
        if ( is_wp_error( $saved ) ) {
            return $saved;
        }
        if ( wp_normalize_path( $saved['path'] ) !== wp_normalize_path( $target_path ) && ! rename( $saved['path'], $target_path ) ) {
            return new WP_Error( 'rename_failed', __( 'Could not move the generated Community Tour derivative into place.', 'community-tour' ) );
        }

        return array(
            'width'     => (int) $saved['width'],
            'height'    => (int) $saved['height'],
            'converter' => 'wp_image_editor',
        );
    }

    /**
     * WordPress image editors turn counter-clockwise, and name the axis along
     * which they mirror.
     */
    private static function apply_orientation( $editor, $orientation ) {
        $steps = array(
            2 => array( 0, array( false, true ) ),
            3 => array( 180, null ),
            4 => array( 0, array( true, false ) ),
            5 => array( 90, array( true, false ) ),
            6 => array( 270, null ),
            7 => array( 90, array( false, true ) ),
            8 => array( 90, null ),
        );
        list( $angle, $flip ) = $steps[ $orientation ] ?? array( 0, null );
        $result = $angle > 0 ? $editor->rotate( $angle ) : true;
        if ( ! is_wp_error( $result ) && null !== $flip ) {
            $result = $editor->flip( $flip[0], $flip[1] );
        }
        return $result;
    }

    private static function fit_dimensions( $width, $height, $max_width, $max_height ) {
        $width = max( 1, (int) $width );
        $height = max( 1, (int) $height );
        $max_width = max( 1, (int) $max_width );
        $max_height = max( 1, (int) $max_height );
        $scale = min( 1, $max_width / $width, $max_height / $height );
        $next_width = max( 1, (int) round( $width * $scale ) );
        $next_height = max( 1, (int) round( $height * $scale ) );

        return array(
            'width'        => $next_width,
            'height'       => $next_height,
            'needs_resize' => $next_width !== $width || $next_height !== $height,
        );
    }

    private static function should_try_cwebp() {
        return in_array( self::get_converter_mode(), array( 'auto', 'cwebp', 'cwebp-only' ), true );
    }

    private static function is_cwebp_required() {
        return 'cwebp-only' === self::get_converter_mode();
    }

    private static function get_converter_mode() {
        $mode = strtolower(
            trim( self::config_value( 'COMMUNITY_TOUR_MEDIA_CONVERTER', 'IARF_MEDIA_CONVERTER' ) )
        );
        if ( '' === $mode ) {
            $mode = 'auto';
        }
        if ( in_array( $mode, array( 'wordpress', 'wp_editor', 'wp-image-editor' ), true ) ) {
            return 'wp';
        }
        return in_array( $mode, array( 'auto', 'wp', 'cwebp', 'cwebp-only' ), true )
            ? $mode
            : 'auto';
    }

    private static function get_cwebp_binary() {
        static $binary = null;
        if ( null !== $binary ) {
            return $binary;
        }

        $configured = trim(
            self::config_value( 'COMMUNITY_TOUR_MEDIA_CWEBP_BIN', 'IARF_MEDIA_CWEBP_BIN' )
        );
        $candidates = array_filter(
            array(
                $configured,
                '/usr/bin/cwebp',
                '/usr/local/bin/cwebp',
                'cwebp',
            )
        );
        foreach ( array_unique( $candidates ) as $candidate ) {
            $probe = self::run_shell_command( escapeshellarg( $candidate ) . ' -version' );
            if ( ! is_wp_error( $probe ) && 0 === (int) $probe['exit_code'] ) {
                $binary = $candidate;
                return $binary;
            }
        }

        $binary = new WP_Error( 'cwebp_unavailable', 'cwebp is not available on this server.' );
        return $binary;
    }

    private static function run_shell_command( $command ) {
        if ( function_exists( 'exec' ) ) {
            $output = array();
            $exit_code = 1;
            @exec( $command . ' 2>&1', $output, $exit_code );
            return array(
                'exit_code' => (int) $exit_code,
                'output'    => implode( "\n", $output ),
            );
        }
        if ( function_exists( 'proc_open' ) ) {
            $descriptors = array(
                1 => array( 'pipe', 'w' ),
                2 => array( 'pipe', 'w' ),
            );
            $process = @proc_open( $command, $descriptors, $pipes );
            if ( ! is_resource( $process ) ) {
                return new WP_Error( 'command_failed', __( 'Could not start the Community Tour derivative command.', 'community-tour' ) );
            }
            $output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
            fclose( $pipes[1] );
            fclose( $pipes[2] );
            return array(
                'exit_code' => (int) proc_close( $process ),
                'output'    => $output,
            );
        }
        return new WP_Error( 'shell_disabled', __( 'Neither exec nor proc_open is available for cwebp conversion.', 'community-tour' ) );
    }

    private static function summarize_command_output( $output ) {
        $output = trim( preg_replace( '/\s+/', ' ', (string) $output ) );
        return '' === $output ? '' : substr( $output, 0, 240 );
    }

    private static function supports_source_mime( $mime_type ) {
        return in_array( (string) $mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true );
    }

    private static function detect_mime_type( $path, $fallback = '' ) {
        if ( '' !== (string) $fallback ) {
            return (string) $fallback;
        }
        $extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
        if ( 'svg' === $extension ) {
            return 'image/svg+xml';
        }
        return function_exists( 'mime_content_type' ) ? (string) mime_content_type( $path ) : '';
    }

    private static function mime_type_from_extension( $extension ) {
        $map = array(
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        );
        return $map[ $extension ] ?? '';
    }

    private static function image_editor_supports_webp() {
        if ( ! function_exists( 'wp_image_editor_supports' ) ) {
            require_once ABSPATH . 'wp-includes/media.php';
        }
        return (bool) wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
    }

    private static function config_value( $key, $legacy_key = '' ) {
        if ( defined( $key ) ) {
            $value = (string) constant( $key );
        } else {
            $value = getenv( $key );
            $value = false === $value ? '' : (string) $value;
        }
        if ( '' === $value && '' !== $legacy_key ) {
            if ( defined( $legacy_key ) ) {
                $value = (string) constant( $legacy_key );
            } else {
                $legacy_value = getenv( $legacy_key );
                $value = false === $legacy_value ? '' : (string) $legacy_value;
            }
        }
        return (string) apply_filters( 'community_tour_media_config_value', $value, $key, $legacy_key );
    }
}
