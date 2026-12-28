<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-stop-payload-service.php';

/**
 * Normalizes bounded tour, map, and route payloads for persistence.
 */
class Community_Tour_Tour_Payload_Service {
    private const MAX_MAP_ANNOTATION_BYTES = 1024 * 1024;
    private const MAX_MAP_ANNOTATION_FEATURES = 200;
    private const MAX_MAP_COORDINATE_VALUES = 10000;
    private const MAX_ROUTE_GEOMETRY_COORDINATES = 20000;
    /** Longitude, latitude and height for every coordinate. */
    private const MAX_ROUTE_GEOMETRY_VALUES = 3 * self::MAX_ROUTE_GEOMETRY_COORDINATES;
    private const MAX_ENCODED_ROUTE_BYTES = 1024 * 1024;
    private const MAX_ROUTE_LEGS_BYTES = Community_Tour_Tour_Limits::BODY_BYTES;
    private const MAX_STOP_TYPE_LABELS = 50;
    private const MAX_MAP_PROVIDER_CONFIG_BYTES = 64 * 1024;
    private const MAX_MAP_PROVIDERS = 24;

    private $upload_service;
    private $participant_service;

    public function __construct( $upload_service, $participant_service ) {
        $this->upload_service = $upload_service;
        $this->participant_service = $participant_service;
    }

    /**
     * Validate one provider URL without destroying XYZ template braces.
     *
     * External resources must use HTTPS. Root-relative URLs are allowed for
     * installations that host their own styles, sprites, fonts, tiles, or
     * PMTiles archives.
     */
    private function sanitize_map_provider_url( $raw_url ) {
        if ( ! is_string( $raw_url ) ) {
            return '';
        }
        $url = trim( $raw_url );
        if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
            return '';
        }
        $probe = str_replace(
            array( '{s}', '{z}', '{x}', '{y}', '{r}', '{quadkey}' ),
            array( 'a', '0', '0', '0', '', '0' ),
            $url
        );
        if ( str_starts_with( $probe, '/' ) && ! str_starts_with( $probe, '//' ) ) {
            return substr( sanitize_text_field( $url ), 0, 2048 );
        }
        $parts = wp_parse_url( $probe );
        if (
            ! is_array( $parts )
            || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
            || empty( $parts['host'] )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
        ) {
            return '';
        }
        return substr( sanitize_text_field( $url ), 0, 2048 );
    }

    private function sanitize_map_provider_attribution( $raw_attribution ) {
        $attribution = array();
        if ( ! is_array( $raw_attribution ) ) {
            return $attribution;
        }
        foreach ( array_slice( $raw_attribution, 0, 12 ) as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $label = substr( sanitize_text_field( $entry['label'] ?? '' ), 0, 240 );
            if ( '' === $label ) {
                continue;
            }
            $url = $this->sanitize_map_provider_url( $entry['url'] ?? '' );
            $clean = array( 'label' => $label );
            if ( '' !== $url ) {
                $clean['url'] = $url;
            }
            $attribution[] = $clean;
        }
        return $attribution;
    }

    private function sanitize_map_provider_zoom( $value ) {
        if ( ! is_numeric( $value ) ) {
            return null;
        }
        return max( 0, min( 24, (float) $value ) );
    }

    /**
     * Normalize the versioned provider contract used by both native map
     * engines. No API key or arbitrary credential value is accepted here.
     */
    public function sanitize_map_provider_config( $raw_config ) {
        if ( null === $raw_config || '' === $raw_config ) {
            return '';
        }
        if ( is_string( $raw_config ) ) {
            if ( strlen( $raw_config ) > self::MAX_MAP_PROVIDER_CONFIG_BYTES ) {
                return new WP_Error( 'map_provider_config_too_large', __( 'Map provider configuration may not exceed 64 KiB.', 'community-tour' ), array( 'status' => 413 ) );
            }
            $config = json_decode( $raw_config, true, 16 );
        } else {
            $config = $raw_config;
        }
        if ( ! is_array( $config ) || 1 !== (int) ( $config['version'] ?? 0 ) || ! is_array( $config['providers'] ?? null ) ) {
            return new WP_Error( 'invalid_map_provider_config', __( 'Map provider configuration must be a version 1 JSON object.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( count( $config['providers'] ) < 1 || count( $config['providers'] ) > self::MAX_MAP_PROVIDERS ) {
            return new WP_Error( 'invalid_map_provider_count', __( 'Configure between 1 and 24 map providers.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $providers = array();
        $provider_ids = array();
        foreach ( $config['providers'] as $raw_provider ) {
            if ( ! is_array( $raw_provider ) ) {
                return new WP_Error( 'invalid_map_provider', __( 'Each map provider must be an object.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $id = sanitize_key( $raw_provider['id'] ?? '' );
            $label = substr( sanitize_text_field( $raw_provider['label'] ?? '' ), 0, 120 );
            if (
                ! preg_match( '/^[a-z][a-z0-9_-]{0,63}$/', $id )
                || '' === $label
                || isset( $provider_ids[ $id ] )
            ) {
                return new WP_Error( 'invalid_map_provider_identity', __( 'Map provider IDs must be unique lowercase identifiers and each provider needs a label.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $provider_ids[ $id ] = true;
            $renderer = sanitize_key( $raw_provider['renderer'] ?? '' );
            $clean = array(
                'id'          => $id,
                'label'       => $label,
                'renderer'    => $renderer,
                'attribution' => $this->sanitize_map_provider_attribution( $raw_provider['attribution'] ?? array() ),
            );

            $min_zoom = $this->sanitize_map_provider_zoom( $raw_provider['minZoom'] ?? null );
            $max_zoom = $this->sanitize_map_provider_zoom( $raw_provider['maxZoom'] ?? null );
            if ( null !== $min_zoom ) {
                $clean['minZoom'] = $min_zoom;
            }
            if ( null !== $max_zoom ) {
                $clean['maxZoom'] = $max_zoom;
            }

            if ( 'google' === $renderer ) {
                $map_type = sanitize_key( $raw_provider['mapType'] ?? '' );
                if ( ! in_array( $map_type, array( 'roadmap', 'satellite', 'hybrid', 'terrain' ), true ) ) {
                    return new WP_Error( 'invalid_google_map_type', __( 'Google providers require roadmap, satellite, hybrid, or terrain mapType.', 'community-tour' ), array( 'status' => 400 ) );
                }
                $clean['mapType'] = $map_type;
                $clean['renderingType'] = 'raster' === ( $raw_provider['renderingType'] ?? '' ) ? 'raster' : 'vector';
                $clean['cachePolicy'] = 'provider-managed';
                $map_id = substr( sanitize_text_field( $raw_provider['mapId'] ?? '' ), 0, 120 );
                if ( '' !== $map_id ) {
                    $clean['mapId'] = $map_id;
                }
                $providers[] = $clean;
                continue;
            }

            if ( 'maplibre' !== $renderer || ! is_array( $raw_provider['source'] ?? null ) ) {
                return new WP_Error( 'invalid_map_renderer', __( 'Map providers must use the google or maplibre renderer.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $raw_source = $raw_provider['source'];
            $source_kind = sanitize_key( $raw_source['kind'] ?? '' );
            if ( 'style' === $source_kind ) {
                $style_url = $this->sanitize_map_provider_url( $raw_source['styleUrl'] ?? '' );
                if ( '' === $style_url ) {
                    return new WP_Error( 'invalid_map_style_url', __( 'MapLibre style providers require an HTTPS or same-origin styleUrl.', 'community-tour' ), array( 'status' => 400 ) );
                }
                $clean['source'] = array( 'kind' => 'style', 'styleUrl' => $style_url );
            } elseif ( 'raster-xyz' === $source_kind ) {
                $tiles = array();
                foreach ( array_slice( is_array( $raw_source['tiles'] ?? null ) ? $raw_source['tiles'] : array(), 0, 8 ) as $tile_url ) {
                    $tile_url = $this->sanitize_map_provider_url( $tile_url );
                    if ( '' === $tile_url ) {
                        return new WP_Error( 'invalid_map_tile_url', __( 'Raster tile templates must use HTTPS or a same-origin path.', 'community-tour' ), array( 'status' => 400 ) );
                    }
                    $tiles[] = $tile_url;
                }
                if ( empty( $tiles ) ) {
                    return new WP_Error( 'missing_map_tile_url', __( 'Raster providers require at least one tile template.', 'community-tour' ), array( 'status' => 400 ) );
                }
                $clean['source'] = array(
                    'kind'     => 'raster-xyz',
                    'tiles'    => array_values( array_unique( $tiles ) ),
                    'tileSize' => 512 === (int) ( $raw_source['tileSize'] ?? 256 ) ? 512 : 256,
                );
                if ( 'tms' === ( $raw_source['scheme'] ?? '' ) ) {
                    $clean['source']['scheme'] = 'tms';
                }
            } elseif ( 'pmtiles' === $source_kind ) {
                $archive_url = $this->sanitize_map_provider_url( $raw_source['url'] ?? '' );
                $tile_type = 'vector' === ( $raw_source['tileType'] ?? '' ) ? 'vector' : 'raster';
                $style_url = $this->sanitize_map_provider_url( $raw_source['styleUrl'] ?? '' );
                if ( '' === $archive_url || ( 'vector' === $tile_type && '' === $style_url ) ) {
                    return new WP_Error( 'invalid_pmtiles_source', __( 'PMTiles providers require an archive URL; vector archives also require a style URL.', 'community-tour' ), array( 'status' => 400 ) );
                }
                $clean['source'] = array(
                    'kind'     => 'pmtiles',
                    'url'      => $archive_url,
                    'tileType' => $tile_type,
                    'tileSize' => 512 === (int) ( $raw_source['tileSize'] ?? 256 ) ? 512 : 256,
                );
                if ( '' !== $style_url ) {
                    $clean['source']['styleUrl'] = $style_url;
                }
            } else {
                return new WP_Error( 'invalid_map_source', __( 'MapLibre providers require style, raster-xyz, or pmtiles source data.', 'community-tour' ), array( 'status' => 400 ) );
            }

            $cache_policy = sanitize_key( $raw_provider['cachePolicy'] ?? 'http-only' );
            $clean['cachePolicy'] = in_array( $cache_policy, array( 'http-only', 'runtime-current-view', 'self-hosted-warmable' ), true )
                ? $cache_policy
                : 'http-only';
            if ( 'stadia' === ( $raw_provider['credential'] ?? '' ) ) {
                $clean['credential'] = 'stadia';
            }
            $bounds = $raw_provider['bounds'] ?? null;
            if ( is_array( $bounds ) && 4 === count( $bounds ) ) {
                $bounds = array_map( 'floatval', array_values( $bounds ) );
                if (
                    $bounds[0] >= -180 && $bounds[0] < $bounds[2] && $bounds[2] <= 180
                    && $bounds[1] >= -90 && $bounds[1] < $bounds[3] && $bounds[3] <= 90
                ) {
                    $clean['bounds'] = $bounds;
                }
            }
            $allowed_origins = array();
            foreach ( array_slice( is_array( $raw_provider['allowedOrigins'] ?? null ) ? $raw_provider['allowedOrigins'] : array(), 0, 12 ) as $origin ) {
                $origin = $this->sanitize_map_provider_url( $origin );
                if ( '' === $origin || str_starts_with( $origin, '/' ) ) {
                    continue;
                }
                $parts = wp_parse_url( $origin );
                if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
                    continue;
                }
                $normalized_origin = 'https://' . strtolower( $parts['host'] );
                if ( isset( $parts['port'] ) ) {
                    $normalized_origin .= ':' . (int) $parts['port'];
                }
                $allowed_origins[] = $normalized_origin;
            }
            if ( ! empty( $allowed_origins ) ) {
                $clean['allowedOrigins'] = array_values( array_unique( $allowed_origins ) );
            }
            $providers[] = $clean;
        }

        $default_provider_id = sanitize_key( $config['defaultProviderId'] ?? '' );
        if ( '' !== $default_provider_id && ! isset( $provider_ids[ $default_provider_id ] ) ) {
            return new WP_Error( 'invalid_default_map_provider', __( 'defaultProviderId must reference a configured provider.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $clean_config = array(
            'version'   => 1,
            'providers' => $providers,
        );
        if ( '' !== $default_provider_id ) {
            $clean_config['defaultProviderId'] = $default_provider_id;
        }
        $encoded = wp_json_encode( $clean_config );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_MAP_PROVIDER_CONFIG_BYTES ) {
            return new WP_Error( 'map_provider_config_too_large', __( 'Map provider configuration may not exceed 64 KiB.', 'community-tour' ), array( 'status' => 413 ) );
        }
        return $encoded;
    }

    public function sanitize_token_link_generation_scope( $scope ) {
        $scope = sanitize_text_field( $scope ?: 'admins' );
        return in_array( $scope, array( 'admins', 'participants' ), true ) ? $scope : 'admins';
    }

    public function sanitize_tour_timezone( $timezone ) {
        $timezone = sanitize_text_field( $timezone );
        return '' !== $timezone ? $timezone : 'UTC';
    }

    public function sanitize_map_coordinates( $coordinates, &$coordinate_values, $depth = 0 ) {
        if ( ! is_array( $coordinates ) || $depth > 6 || count( $coordinates ) > self::MAX_MAP_COORDINATE_VALUES ) {
            return null;
        }

        $sanitized = array();
        foreach ( $coordinates as $value ) {
            if ( is_array( $value ) ) {
                $nested = $this->sanitize_map_coordinates( $value, $coordinate_values, $depth + 1 );
                if ( null === $nested ) {
                    return null;
                }
                $sanitized[] = $nested;
                continue;
            }

            if ( ! is_numeric( $value ) ) {
                return null;
            }
            $number = (float) $value;
            if ( ! is_finite( $number ) ) {
                return null;
            }
            $coordinate_values++;
            if ( $coordinate_values > self::MAX_MAP_COORDINATE_VALUES ) {
                return null;
            }
            $sanitized[] = $number;
        }

        return $sanitized;
    }

    /**
     * @return string|WP_Error
     */
    public function sanitize_map_annotations( $annotations ) {
        if ( empty( $annotations ) ) {
            return '';
        }
        if ( is_string( $annotations ) ) {
            if ( strlen( $annotations ) > self::MAX_MAP_ANNOTATION_BYTES ) {
                return $this->map_annotations_too_large();
            }
            $annotations = json_decode( $annotations, true, 16 );
        }
        if ( ! is_array( $annotations ) || 'FeatureCollection' !== ( $annotations['type'] ?? '' ) || ! is_array( $annotations['features'] ?? null ) ) {
            return new WP_Error( 'invalid_map_annotations', __( 'The markings on the map could not be read, so nothing was saved.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( count( $annotations['features'] ) > self::MAX_MAP_ANNOTATION_FEATURES ) {
            return $this->map_annotations_too_large();
        }

        $features = array();
        $coordinate_values = 0;
        $allowed_geometry_types = array( 'Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon' );
        foreach ( $annotations['features'] as $feature ) {
            if ( ! is_array( $feature ) || ! is_array( $feature['geometry'] ?? null ) ) {
                continue;
            }
            $geometry_type = (string) ( $feature['geometry']['type'] ?? '' );
            if ( ! in_array( $geometry_type, $allowed_geometry_types, true ) ) {
                continue;
            }
            $coordinates = $this->sanitize_map_coordinates(
                $feature['geometry']['coordinates'] ?? null,
                $coordinate_values
            );
            if ( null === $coordinates ) {
                return $this->map_annotations_too_large();
            }

            $properties_raw = is_array( $feature['properties'] ?? null ) ? $feature['properties'] : array();
            $properties = array();
            if ( ! empty( $properties_raw['isText'] ) ) {
                $properties['isText'] = true;
                $properties['text'] = sanitize_textarea_field( (string) ( $properties_raw['text'] ?? '' ) );
            }
            if ( isset( $properties_raw['radius'] ) && is_numeric( $properties_raw['radius'] ) ) {
                $properties['radius'] = min( 500000, max( 0, (float) $properties_raw['radius'] ) );
            }

            $features[] = array(
                'type'       => 'Feature',
                'properties' => $properties,
                'geometry'   => array(
                    'type'        => $geometry_type,
                    'coordinates' => $coordinates,
                ),
            );
        }

        return wp_json_encode(
            array(
                'type'     => 'FeatureCollection',
                'features' => $features,
            )
        );
    }

    private function map_annotations_too_large() {
        return new WP_Error(
            'map_annotations_too_large',
            /* translators: 1: number of drawings, 2: number of points */
            sprintf( __( 'There is too much drawn on the map, so nothing was saved. The limit is %1$d drawings with %2$s points in total. Please remove or simplify some.', 'community-tour' ), self::MAX_MAP_ANNOTATION_FEATURES, number_format( self::MAX_MAP_COORDINATE_VALUES / 2 ) ),
            array( 'status' => 413 )
        );
    }

    public function sanitize_tour_custom_fields( $custom_fields_raw ) {
        $custom_fields = array();
        foreach ( Community_Tour_Stop_Payload_Service::read_list( $custom_fields_raw, Community_Tour_Tour_Limits::CUSTOM_FIELDS, __( 'Custom fields', 'community-tour' ) ) as $field ) {
            if ( ! is_array( $field ) ) {
                continue;
            }
            $type = sanitize_key( $field['type'] ?? 'text' );
            $custom_fields[] = array(
                'id'    => sanitize_key( $field['id'] ?? '' ),
                'label' => sanitize_text_field( $field['label'] ?? '' ),
                'icon'  => sanitize_key( $field['icon'] ?? '' ),
                'type'  => in_array( $type, array( 'text', 'number', 'date', 'url', 'link', 'textarea' ), true ) ? $type : 'text',
            );
        }
        return $custom_fields;
    }

    /**
     * @return object An object, so that no labels are stored as {} and not as [].
     */
    public function sanitize_stop_type_labels( $labels_raw ) {
        $labels = array();
        foreach ( Community_Tour_Stop_Payload_Service::read_list( $labels_raw, self::MAX_STOP_TYPE_LABELS, __( 'Stop type labels', 'community-tour' ) ) as $key => $label ) {
            if ( is_scalar( $label ) && '' !== sanitize_key( $key ) ) {
                $labels[ sanitize_key( $key ) ] = sanitize_text_field( (string) $label );
            }
        }
        return (object) $labels;
    }

    public function validate_bounded_route_value( $value, &$scalar_count, $depth = 0 ) {
        if ( $depth > 16 ) {
            return false;
        }
        if ( is_array( $value ) ) {
            if ( count( $value ) > self::MAX_ROUTE_GEOMETRY_COORDINATES ) {
                return false;
            }
            foreach ( $value as $child ) {
                if ( ! $this->validate_bounded_route_value( $child, $scalar_count, $depth + 1 ) ) {
                    return false;
                }
            }
            return true;
        }
        $scalar_count++;
        if ( $scalar_count > self::MAX_ROUTE_GEOMETRY_VALUES ) {
            return false;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            return is_finite( (float) $value );
        }
        return is_bool( $value ) || null === $value || ( is_string( $value ) && strlen( $value ) <= 8192 );
    }

    public function sanitize_route_geometry_for_storage( $geometry ) {
        if ( null === $geometry || '' === $geometry ) {
            return '';
        }
        if ( is_array( $geometry ) ) {
            $decoded = $geometry;
        } else {
            $geometry = trim( (string) $geometry );
            if ( '' === $geometry ) {
                return '';
            }
            if ( strlen( $geometry ) > self::MAX_ENCODED_ROUTE_BYTES || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $geometry ) ) {
                return new WP_Error( 'route_geometry_too_large', __( 'Route geometry is invalid or exceeds 1 MiB.', 'community-tour' ), array( 'status' => 413 ) );
            }
            if ( ! in_array( $geometry[0], array( '{', '[' ), true ) ) {
                return $geometry;
            }
            $decoded = json_decode( $geometry, true, 16 );
            if ( ! is_array( $decoded ) ) {
                // Encoded polylines are opaque strings and can legitimately
                // begin with a JSON punctuation character.
                return $geometry;
            }
        }
        $scalar_count = 0;
        if ( ! $this->validate_bounded_route_value( $decoded, $scalar_count ) ) {
            return new WP_Error( 'invalid_route_geometry', __( 'Route geometry is too complex or contains invalid values.', 'community-tour' ), array( 'status' => 413 ) );
        }
        $encoded = wp_json_encode( $decoded );
        if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_ENCODED_ROUTE_BYTES ) {
            return new WP_Error( 'route_geometry_too_large', __( 'Route geometry exceeds 1 MiB.', 'community-tour' ), array( 'status' => 413 ) );
        }
        return $encoded;
    }

    private function get_generated_route_modes() {
        return array(
            'google_drive',
            'google_transit',
            'google_walk',
            'google_bicycle',
            'stadia_auto',
            'stadia_bicycle',
            'stadia_pedestrian',
            'osm_rail',
        );
    }

    public function sanitize_route_legs_for_storage( $route_legs ) {
        if ( empty( $route_legs ) ) {
            return '{}';
        }
        if ( is_string( $route_legs ) ) {
            if ( strlen( $route_legs ) > self::MAX_ROUTE_LEGS_BYTES ) {
                return $this->route_legs_too_large();
            }
            $route_legs = json_decode( $route_legs, true, 16 );
        }
        if ( ! is_array( $route_legs ) ) {
            return new WP_Error( 'invalid_route_legs', __( 'The route lines could not be read, so nothing was saved.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( count( $route_legs ) > Community_Tour_Tour_Limits::ROUTE_LEGS ) {
            return $this->route_legs_too_large();
        }
        $allowed_modes = array_merge( array( 'straight', 'custom_draw', 'file_import' ), $this->get_generated_route_modes() );
        $clean = array();
        foreach ( $route_legs as $key => $leg ) {
            if ( ! preg_match( '/^\d+_\d+$/', (string) $key ) || ! is_array( $leg ) ) {
                continue;
            }
            $mode = sanitize_key( $leg['mode'] ?? 'straight' );
            if ( ! in_array( $mode, $allowed_modes, true ) ) {
                $mode = 'straight';
            }
            $geometry = $this->sanitize_route_geometry_for_storage( $leg['geometry'] ?? '' );
            if ( is_wp_error( $geometry ) ) {
                return $geometry;
            }
            $distance = isset( $leg['distance'] ) && is_numeric( $leg['distance'] ) ? (float) $leg['distance'] : 0.0;
            if ( ! is_finite( $distance ) || $distance < 0 || $distance > 10000000 ) {
                $distance = 0.0;
            }
            $clean[ (string) $key ] = array(
                'mode'     => $mode,
                'geometry' => $geometry,
                'distance' => $distance,
            );
        }
        $encoded = wp_json_encode( (object) $clean );
        return is_string( $encoded ) && strlen( $encoded ) <= self::MAX_ROUTE_LEGS_BYTES ? $encoded : $this->route_legs_too_large();
    }

    private function route_legs_too_large() {
        return new WP_Error(
            'route_legs_too_large',
            /* translators: %s: number of lines */
            sprintf( __( 'The route lines are too large, so nothing was saved. The limit is %s lines and 8 MB in total. Please replace some detailed lines with simpler ones.', 'community-tour' ), number_format( Community_Tour_Tour_Limits::ROUTE_LEGS ) ),
            array( 'status' => 413 )
        );
    }

    /**
     * @return array|WP_Error Every column of a new tour.
     */
    public function prepare_tour_data( $request ) {
        $data = $this->prepare_tour_data_for_update( $request );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        $defaults = array(
            'name'                           => '',
            'slug'                           => '',
            'year'                           => '',
            'description'                    => '',
            'custom_fields'                  => '[]',
            'bp_integration'                 => 0,
            'bp_activity_enabled'            => 1,
            'bp_activity_main_feed_override' => 0,
            'bp_group_id'                    => 0,
            'visibility'                     => 'participants_only',
            'allowed_editors'                => '',
            'allowed_participants'           => '',
            'participant_mode'               => 'select_users',
            'interaction_mode'               => 'participants_only',
            'token_links_enabled'            => 1,
            'token_link_generation_scope'    => 'admins',
            // Not the site's own: UTC says that nobody has chosen the zone the tour takes place in.
            'timezone'                       => 'UTC',
            'focus_current_stop_default'     => 0,
            'map_tile_url'                   => '',
            'map_provider_config'            => '',
            'map_hide_labels'                => 0,
            'loading_bg_url'                 => '',
            'loading_icon_url'               => '',
            'disable_loading_screen'         => 0,
            'loading_min_time'               => 0,
            'ack_enable'                     => 0,
            'ack_title'                      => __( 'Please Note', 'community-tour' ),
            'ack_message'                    => '',
            'ack_button_text'                => __( 'I Understand', 'community-tour' ),
            'enabled_views'                  => 'timeline,stories,map-only',
            'default_view'                   => 'timeline',
            'mobile_default_view'            => 'map-only',
            'default_items_view'             => 'all',
            'available_map_layers'           => '',
            'show_connecting_lines'          => 1,
            'group_proximate_stops'          => 1,
            'map_blur_effect'                => 0,
            'pin_style'                      => 'circle',
            'stop_type_labels'               => '{}',
            'documents'                      => '[]',
            'content_sections'               => '[]',
            'route_mode'                     => 'straight',
            'route_geometry'                 => '',
            'route_distance'                 => 0,
            'route_legs'                     => '{}',
            'map_annotations'                => '',
        );
        unset( $data['regenerate_token'] );

        return array_merge( $defaults, array_filter( $data, static fn( $value ) => '' !== $value ) );
    }

    /**
     * @return array|WP_Error Only the columns that were sent.
     */
    public function prepare_tour_data_for_update( $request, $tour_id = 0 ) {
        $text = 'sanitize_text_field';
        $whole_number = 'intval';
        $rich_text = static fn( $value ) => wp_kses_post( Community_Tour_Signed_Media_URL::unsign_text( $value ) );
        $users = array( $this->participant_service, 'sanitize_user_id_csv' );
        $sanitizers = array(
            'name'                           => $text,
            'slug'                           => 'sanitize_title',
            'year'                           => $text,
            'description'                    => $rich_text,
            'custom_fields'                  => fn( $value ) => wp_json_encode( $this->sanitize_tour_custom_fields( $value ) ),
            'bp_integration'                 => $whole_number,
            'bp_activity_enabled'            => $whole_number,
            'bp_activity_main_feed_override' => $whole_number,
            'bp_group_id'                    => $whole_number,
            'visibility'                     => $text,
            'allowed_editors'                => $users,
            'allowed_participants'           => $users,
            'participant_mode'               => $text,
            'interaction_mode'               => $text,
            'token_links_enabled'            => $whole_number,
            'token_link_generation_scope'    => array( $this, 'sanitize_token_link_generation_scope' ),
            'regenerate_token'               => 'boolval',
            'timezone'                       => array( $this, 'sanitize_tour_timezone' ),
            'focus_current_stop_default'     => $whole_number,
            'map_tile_url'                   => $text,
            'map_provider_config'            => array( $this, 'sanitize_map_provider_config' ),
            'map_hide_labels'                => $whole_number,
            'disable_loading_screen'         => $whole_number,
            'loading_min_time'               => $whole_number,
            'ack_enable'                     => $whole_number,
            'ack_title'                      => $text,
            'ack_message'                    => $rich_text,
            'ack_button_text'                => $text,
            'enabled_views'                  => $text,
            'default_view'                   => $text,
            'mobile_default_view'            => $text,
            'default_items_view'             => $text,
            'available_map_layers'           => $text,
            'show_connecting_lines'          => $whole_number,
            'group_proximate_stops'          => $whole_number,
            'map_blur_effect'                => $whole_number,
            'pin_style'                      => $text,
            'stop_type_labels'               => fn( $value ) => wp_json_encode( $this->sanitize_stop_type_labels( $value ) ),
            'documents'                      => static fn( $value ) => wp_json_encode( Community_Tour_Stop_Payload_Service::documents( $value ) ),
            'content_sections'               => static fn( $value ) => wp_json_encode( Community_Tour_Stop_Payload_Service::content_sections( $value ) ),
            'route_mode'                     => $text,
            'route_geometry'                 => array( $this, 'sanitize_route_geometry_for_storage' ),
            'route_distance'                 => 'floatval',
            'route_legs'                     => array( $this, 'sanitize_route_legs_for_storage' ),
            'map_annotations'                => array( $this, 'sanitize_map_annotations' ),
        );

        $data = array();
        try {
            foreach ( $sanitizers as $field => $sanitize ) {
                if ( $request->has_param( $field ) ) {
                    $data[ $field ] = $sanitize( $request->get_param( $field ) );
                    if ( is_wp_error( $data[ $field ] ) ) {
                        return $data[ $field ];
                    }
                }
            }
            foreach ( array( 'loading_bg_url', 'loading_icon_url' ) as $column ) {
                if ( ! $request->has_param( $column ) ) {
                    continue;
                }
                $value = $request->get_param( $column );
                if ( 'loading_icon_url' === $column && 'none' === $value ) {
                    $data[ $column ] = 'none';
                    continue;
                }
                $images = new Community_Tour_Stop_Payload_Service( $this->upload_service );
                $data[ $column ] = $images->image_list(
                    $value,
                    $images->used_media( array( array( 'image_url' => $this->stored_loading_image( $tour_id, $column ) ) ), array() ),
                    $tour_id
                );
            }
        } catch ( Community_Tour_Tour_Write_Exception $exception ) {
            return $exception->error;
        }

        return $data;
    }

    private function stored_loading_image( $tour_id, $column ) {
        global $wpdb;
        $value = $tour_id > 0
            ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM {$wpdb->prefix}ct_tours WHERE id = %d", $tour_id ) )
            : '';

        return 'none' === $value ? '' : $value;
    }
}
