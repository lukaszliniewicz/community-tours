<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-tour-write-service.php';

/**
 * Owns bounded location-provider and route-generation workflows.
 */
class Community_Tour_Tour_Routing_Service {
    private const MAX_BULK_LOCATION_QUERIES = 20;
    private const MAX_LOCATION_QUERY_BYTES = 200;
    private const MAX_ROUTE_STOPS = 13;
    private const MAX_BULK_ROUTE_SECONDS = 45;
    private const MAX_ROUTE_RESPONSE_BYTES = 2 * 1024 * 1024;
    private const MAX_ROUTE_GEOMETRY_COORDINATES = 20000;
    private const MAX_ENCODED_ROUTE_BYTES = 1024 * 1024;

    private $tour_service;

    public function __construct( $tour_service ) {
        $this->tour_service = $tour_service;
    }

    public function bulk_search_locations( $request ) {
        $limited = community_tour_rate_limit_request( 'bulk_location_search', 5, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $queries = $request->get_param( 'queries' );
        if ( ! is_array($queries) ) {
            return new WP_Error( 'invalid_format', __( 'Queries must be an array', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( empty( $queries ) || count( $queries ) > self::MAX_BULK_LOCATION_QUERIES ) {
            return new WP_Error(
                'invalid_query_count',
                /* translators: %d: the largest number allowed */
                sprintf( __( 'Provide between 1 and %d location queries.', 'community-tour' ), self::MAX_BULK_LOCATION_QUERIES ),
                array( 'status' => 400 )
            );
        }

        $validated_queries = array();
        foreach ( $queries as $query ) {
            if ( ! is_string( $query ) ) {
                return new WP_Error( 'invalid_query', __( 'Each location query must be a string.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $query = trim( sanitize_text_field( $query ) );
            if ( '' === $query || strlen( $query ) > self::MAX_LOCATION_QUERY_BYTES ) {
                return new WP_Error(
                    'invalid_query',
                    /* translators: %d: the largest size allowed */
                    sprintf( __( 'Each location query must contain between 1 and %d bytes.', 'community-tour' ), self::MAX_LOCATION_QUERY_BYTES ),
                    array( 'status' => 400 )
                );
            }
            $validated_queries[ $query ] = $query;
        }
        
        $results = array();
        foreach ( array_values( $validated_queries ) as $q ) {
            $req = new WP_REST_Request( 'GET' );
            $req->set_param( 'query', $q );
            $req->set_param( 'tour_id', absint( $request->get_param( 'tour_id' ) ) );
            $res = $this->search_location( $req );
            if ( ! is_wp_error( $res ) ) {
                $data = $res->get_data();
                $results[$q] = !empty($data) ? $data[0] : null;
            } else {
                $results[$q] = null;
            }
        }
        return rest_ensure_response( $results );
    }

    public function search_location( $request ) {
        $query = trim( sanitize_text_field( $request->get_param( 'query' ) ) );
        if ( '' === $query || strlen( $query ) > self::MAX_LOCATION_QUERY_BYTES ) {
            return new WP_Error(
                'invalid_query',
                /* translators: %d: the largest size allowed */
                sprintf( __( 'The location query must contain between 1 and %d bytes.', 'community-tour' ), self::MAX_LOCATION_QUERY_BYTES ),
                array( 'status' => 400 )
            );
        }
        $provider = sanitize_key( (string) $request->get_param( 'provider' ) );
        if ( ! in_array( $provider, array( '', 'google', 'osm' ), true ) ) {
            return new WP_Error( 'invalid_provider', __( 'The location provider is invalid.', 'community-tour' ), array( 'status' => 400 ) );
        }
        $google_key = get_option( 'ct_google_maps_server_api_key', '' );
        $cache_key = 'ct_location_' . md5( strtolower( $provider . '|' . $query . '|' . get_locale() . '|' . ( empty( $google_key ) ? 'no-google' : 'google' ) ) );
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            return rest_ensure_response( $cached );
        }

        $limited = community_tour_rate_limit_request( 'location_search', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $site_limited = community_tour_rate_limit_identity( 'location_search_site', 'site', 60, MINUTE_IN_SECONDS );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }
        if ( ! empty( $google_key ) ) {
            $google_daily_budget = community_tour_rate_limit_identity(
                'google_location_search_site_daily',
                'site:' . home_url( '/' ),
                500,
                DAY_IN_SECONDS
            );
            if ( is_wp_error( $google_daily_budget ) ) {
                // Preserve editor functionality with the non-billable fallback
                // after the site's daily Google request budget is exhausted.
                $google_key = '';
            }
        }
        
        $results = 'osm' !== $provider && ! empty( $google_key ) ? $this->search_google( $query, $google_key ) : null;
        if ( empty( $results ) ) {
            $results = $this->search_openstreetmap( $query ) ?? $results;
        }
        if ( null === $results ) {
            return new WP_Error( 'location_search_failed', __( 'The place search did not answer. Please try again in a minute, or place the pin on the map yourself.', 'community-tour' ), array( 'status' => 502 ) );
        }

        set_transient( $cache_key, $results, empty( $results ) ? 10 * MINUTE_IN_SECONDS : DAY_IN_SECONDS );
        return rest_ensure_response( $results );
    }

    /**
     * @return array|null Null when the search failed, as opposed to finding nothing.
     */
    private function search_google( $query, $google_key ) {
        // Finds places by name as well as addresses, but may not be enabled for this key.
        $body = $this->fetch_json( 'https://maps.googleapis.com/maps/api/place/textsearch/json?query=' . rawurlencode( $query ) . '&key=' . $google_key );
        if ( 'REQUEST_DENIED' === ( $body['status'] ?? '' ) ) {
            $body = $this->fetch_json( 'https://maps.googleapis.com/maps/api/geocode/json?address=' . rawurlencode( $query ) . '&key=' . $google_key );
        }
        if ( ! in_array( $body['status'] ?? '', array( 'OK', 'ZERO_RESULTS' ), true ) ) {
            return null;
        }

        $results = array();
        foreach ( array_slice( $body['results'] ?? array(), 0, 5 ) as $place ) {
            $address = $place['formatted_address'] ?? '';
            $name = $place['name'] ?? '';
            $results[] = array(
                'name' => sanitize_text_field( implode( ' - ', array_filter( array( str_contains( $address, $name ) ? '' : $name, $address ) ) ) ?: __( 'Unknown Location', 'community-tour' ) ),
                'lat'  => (float) $place['geometry']['location']['lat'],
                'lng'  => (float) $place['geometry']['location']['lng'],
            );
        }

        return $results;
    }

    /**
     * @return array|null Null when the search failed, as opposed to finding nothing.
     */
    private function search_openstreetmap( $query ) {
        $body = $this->fetch_json(
            'https://nominatim.openstreetmap.org/search?format=json&limit=5&q=' . rawurlencode( $query ) . '&accept-language=' . rawurlencode( str_replace( '_', '-', get_locale() ) . ',en' )
        );

        return null === $body || ! array_is_list( $body ) ? null : array_map(
            static fn( $place ) => array(
                'name' => sanitize_text_field( $place['display_name'] ),
                'lat'  => (float) $place['lat'],
                'lng'  => (float) $place['lon'],
            ),
            array_slice( $body, 0, 5 )
        );
    }

    private function fetch_json( $url ) {
        $response = wp_remote_get(
            $url,
            array(
                // OpenStreetMap asks applications to say who they are.
                'headers'             => array( 'User-Agent' => 'CommunityTourPlugin/' . COMMUNITY_TOUR_VERSION . ' (+' . home_url( '/' ) . ')' ),
                'timeout'             => 8,
                'redirection'         => 2,
                'limit_response_size' => 512 * 1024,
            )
        );
        $body = 200 === (int) wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;

        return is_array( $body ) ? $body : null;
    }

    public static function calculate_haversine_distance($lat1, $lon1, $lat2, $lon2) {
        $earth_radius = 6371; // km
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat/2) * sin($dLat/2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon/2) * sin($dLon/2);
        $c = 2 * asin(sqrt($a));
        return $earth_radius * $c;
    }

    public static function get_best_route_mode( $transit_mode ) {
        $has_google = ! empty( get_option( 'ct_google_maps_server_api_key', '' ) );
        $has_stadia = ! empty( get_option( 'ct_stadia_server_api_key', '' ) );
        
        if ( in_array( $transit_mode, ['bus', 'taxi', 'car'] ) ) {
            return $has_google ? 'google_drive' : ($has_stadia ? 'stadia_auto' : 'straight');
        }
        if ( in_array( $transit_mode, ['walk'] ) ) {
            return $has_google ? 'google_walk' : ($has_stadia ? 'stadia_pedestrian' : 'straight');
        }
        if ( in_array( $transit_mode, ['train', 'subway', 'tram'] ) ) {
            return 'osm_rail';
        }
        return 'straight'; 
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

    private function normalize_route_coordinate_pair( $value, $label ) {
        if ( ! is_array( $value ) || 2 !== count( $value ) || ! is_numeric( $value[0] ) || ! is_numeric( $value[1] ) ) {
            return new WP_Error( 'invalid_coordinates', 'Origin' === $label ? __( 'Origin must contain exactly one latitude and longitude.', 'community-tour' ) : __( 'Destination must contain exactly one latitude and longitude.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $lat = (float) $value[0];
        $lng = (float) $value[1];
        if ( ! is_finite( $lat ) || ! is_finite( $lng ) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
            return new WP_Error( 'invalid_coordinates', 'Origin' === $label ? __( 'Origin is outside the valid latitude/longitude range.', 'community-tour' ) : __( 'Destination is outside the valid latitude/longitude range.', 'community-tour' ), array( 'status' => 400 ) );
        }

        return array( $lat, $lng );
    }

    private function normalize_brouter_coordinates( $coordinates ) {
        if (
            ! is_array( $coordinates )
            || count( $coordinates ) < 2
            || count( $coordinates ) > self::MAX_ROUTE_GEOMETRY_COORDINATES
        ) {
            return new WP_Error( 'invalid_route_geometry', __( 'The routing provider returned an invalid or oversized path.', 'community-tour' ), array( 'status' => 502 ) );
        }

        $normalized = array();
        foreach ( $coordinates as $coordinate ) {
            if (
                ! is_array( $coordinate )
                || count( $coordinate ) < 2
                || ! is_numeric( $coordinate[0] )
                || ! is_numeric( $coordinate[1] )
            ) {
                return new WP_Error( 'invalid_route_geometry', __( 'The routing provider returned malformed coordinates.', 'community-tour' ), array( 'status' => 502 ) );
            }
            $lng = (float) $coordinate[0];
            $lat = (float) $coordinate[1];
            if ( ! is_finite( $lat ) || ! is_finite( $lng ) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
                return new WP_Error( 'invalid_route_geometry', __( 'The routing provider returned out-of-range coordinates.', 'community-tour' ), array( 'status' => 502 ) );
            }
            $normalized[] = array( $lng, $lat );
        }

        return $normalized;
    }

    private function check_route_generation_limits( $tour_id ) {
        $limited = community_tour_rate_limit_request( 'route_leg_generation', 120, HOUR_IN_SECONDS );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        $site_limited = community_tour_rate_limit_identity(
            'route_leg_generation_site',
            'site:' . home_url( '/' ),
            1000,
            HOUR_IN_SECONDS
        );
        if ( is_wp_error( $site_limited ) ) {
            return $site_limited;
        }

        return community_tour_rate_limit_identity(
            'route_leg_generation_tour',
            'tour:' . (int) $tour_id,
            300,
            HOUR_IN_SECONDS
        );
    }

    /**
     * With 'origin', 'destination' and 'mode', returns one line without saving it. Without them,
     * generates and saves the lines between all stops.
     */
    public function generate_route_backend( $request ) {
        $tour_id = (int) $request['id'];
        if ( $request->has_param( 'origin' ) || $request->has_param( 'destination' ) ) {
            $request->set_param( 'tour_id', $tour_id );
            return $this->generate_single_leg( $request );
        }
        $tour = $this->tour_service->get_tour( $tour_id );
        if ( ! $tour ) {
            return new WP_Error( 'not_found', __( 'Tour not found.', 'community-tour' ), array( 'status' => 404 ) );
        }

        $bulk_limited = community_tour_rate_limit_request( 'route_bulk_generation', 5, 10 * MINUTE_IN_SECONDS );
        if ( is_wp_error( $bulk_limited ) ) {
            return $bulk_limited;
        }
        $bulk_site_limited = community_tour_rate_limit_identity(
            'route_bulk_generation_site',
            'site:' . home_url( '/' ),
            50,
            10 * MINUTE_IN_SECONDS
        );
        if ( is_wp_error( $bulk_site_limited ) ) {
            return $bulk_site_limited;
        }
        
        // Fetch flat stops array with their transit rules
        $itinerary = $this->tour_service->get_tour_itinerary( $tour_id );
        if ( is_wp_error( $itinerary ) ) {
            return $itinerary;
        }
        $stops = array();
        foreach ($itinerary as $day) {
            foreach ($day['stops'] as $stop) {
                $stops[] = $stop;
            }
        }

        if ( count($stops) < 2 ) {
            return new WP_Error( 'not_enough_stops', __( 'Need at least 2 valid stops.', 'community-tour' ), array('status'=>400) );
        }
        if ( count( $stops ) > self::MAX_ROUTE_STOPS ) {
            return new WP_Error(
                'too_many_route_stops',
                /* translators: %d: the largest number allowed */
                sprintf( __( 'A route may contain at most %d stops for one generation request.', 'community-tour' ), self::MAX_ROUTE_STOPS ),
                array( 'status' => 413 )
            );
        }

        $force_mode = $request->get_param('mode') ? sanitize_text_field($request->get_param('mode')) : null;
        if ( $force_mode && 'straight' !== $force_mode && ! in_array( $force_mode, $this->get_generated_route_modes(), true ) ) {
            return new WP_Error( 'invalid_route_mode', __( 'Unsupported route generation mode.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $legs = json_decode( $tour['route_legs'], true ) ?: array();
        $new_legs = array();
        $failed = array();
        $total_dist = 0;
        $deadline = microtime( true ) + self::MAX_BULK_ROUTE_SECONDS;

        for ( $i = 0; $i < count( $stops ) - 1; $i++ ) {
            $s1 = $stops[ $i ];
            $s2 = $stops[ $i + 1 ];
            $key = $s1['id'] . '_' . $s2['id'];
            $straight = array( 'mode' => 'straight', 'geometry' => '', 'distance' => self::calculate_haversine_distance( $s1['coords'][0], $s1['coords'][1], $s2['coords'][0], $s2['coords'][1] ) );
            $leg = $legs[ $key ] ?? $straight;
            $mode = $force_mode ?: $this->get_leg_mode( $leg, $s1['transit_to_next'] );

            if ( in_array( $leg['mode'], array( 'custom_draw', 'file_import' ), true ) ) {
                $total_dist += (float) $leg['distance'];
                continue;
            }
            if ( 'straight' === $mode ) {
                $leg = $straight;
                $new_legs[ $key ] = $leg;
            } else {
                $generated = microtime( true ) < $deadline
                    ? $this->request_leg( $tour_id, $s1['coords'], $s2['coords'], $mode )
                    : new WP_Error( 'route_generation_timeout', __( 'There was no time left for this line. Please generate it again.', 'community-tour' ) );
                if ( is_wp_error( $generated ) ) {
                    $failed[] = array( 'leg' => $key, 'message' => $generated->get_error_message() );
                } else {
                    $leg = array( 'mode' => $mode, 'geometry' => $generated['geometry'], 'distance' => $generated['distance'] );
                    $new_legs[ $key ] = $leg;
                }
            }
            $total_dist += (float) $leg['distance'];
        }

        $saved = Community_Tour_Tour_Write_Service::change_tour(
            $tour_id,
            null,
            static function( $revision ) use ( $tour_id, $new_legs, $total_dist ) {
                Community_Tour_Tour_Write_Service::save_route_legs( $tour_id, $new_legs );
                Community_Tour_Tour_Write_Service::update( 'ct_tours', $tour_id, array( 'route_distance' => $total_dist ), __( 'Tour', 'community-tour' ) );

                return $revision;
            }
        );
        if ( is_wp_error( $saved ) ) {
            return $saved;
        }

        return rest_ensure_response( array( 'success' => true, 'revision' => $saved, 'route_distance' => $total_dist, 'failed_legs' => $failed ) );
    }

    /**
     * A mode somebody chose for the line wins over the one that suits the means of transport.
     */
    private function get_leg_mode( $leg, $transport ) {
        if ( in_array( $leg['mode'], $this->get_generated_route_modes(), true ) ) {
            return $leg['mode'];
        }

        return empty( $transport['enabled'] ) ? 'straight' : self::get_best_route_mode( $transport['mode'] ?? '' );
    }

    private function request_leg( $tour_id, $origin, $destination, $mode ) {
        $request = new WP_REST_Request( 'POST' );
        $request->set_param( 'origin', $origin );
        $request->set_param( 'destination', $destination );
        $request->set_param( 'mode', $mode );
        $request->set_param( 'tour_id', $tour_id );
        $response = $this->generate_single_leg( $request );

        return is_wp_error( $response ) ? $response : $response->get_data();
    }

    public function generate_single_leg( $request ) {
        $tour_id = absint( $request->get_param( 'tour_id' ) );
        $origin = $request->get_param( 'origin' );
        $destination = $request->get_param( 'destination' );
        $mode = sanitize_text_field( $request->get_param( 'mode' ) );

        if ( $tour_id <= 0 || empty( $mode ) ) {
            return new WP_Error( 'missing_params', __( 'Tour, origin, destination, and mode are required.', 'community-tour' ), array( 'status' => 400 ) );
        }
        if ( ! in_array( $mode, $this->get_generated_route_modes(), true ) ) {
            return new WP_Error( 'invalid_route_mode', __( 'Unsupported route generation mode.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $origin_pair = $this->normalize_route_coordinate_pair( $origin, 'Origin' );
        if ( is_wp_error( $origin_pair ) ) {
            return $origin_pair;
        }
        $destination_pair = $this->normalize_route_coordinate_pair( $destination, 'Destination' );
        if ( is_wp_error( $destination_pair ) ) {
            return $destination_pair;
        }
        list( $origin_lat, $origin_lng ) = $origin_pair;
        list( $destination_lat, $destination_lng ) = $destination_pair;

        $limited = $this->check_route_generation_limits( $tour_id );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }

        if ( 0 === strpos( $mode, 'google_' ) ) {
            $api_key = get_option( 'ct_google_maps_server_api_key', '' );
            if ( empty( $api_key ) ) {
                return new WP_Error( 'missing_key', __( 'Google routes are not set up on this site. Please choose another kind of line, or ask the site administrator to add a Google server key.', 'community-tour' ), array( 'status' => 400 ) );
            }

            $travel_mode = 'DRIVE';
            if ($mode === 'google_transit') $travel_mode = 'TRANSIT';
            elseif ($mode === 'google_walk') $travel_mode = 'WALK';
            elseif ($mode === 'google_bicycle') $travel_mode = 'BICYCLE';

            $body = wp_json_encode( array(
                'origin' => array(
                    'location' => array(
                        'latLng' => array( 'latitude' => $origin_lat, 'longitude' => $origin_lng ),
                    ),
                ),
                'destination' => array(
                    'location' => array(
                        'latLng' => array( 'latitude' => $destination_lat, 'longitude' => $destination_lng ),
                    ),
                ),
                'travelMode' => $travel_mode,
            ) );

            $response = wp_safe_remote_post( 'https://routes.googleapis.com/directions/v2:computeRoutes', array(
                'headers' => array(
                    'Content-Type'     => 'application/json',
                    'X-Goog-Api-Key'   => $api_key,
                    'X-Goog-FieldMask' => 'routes.polyline.encodedPolyline,routes.distanceMeters',
                ),
                'body'                => $body,
                'timeout'             => 10,
                'redirection'         => 0,
                'limit_response_size' => self::MAX_ROUTE_RESPONSE_BYTES,
            ) );

            if ( ! is_wp_error( $response ) ) {
                $response_code = (int) wp_remote_retrieve_response_code( $response );
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                
                if ( 200 !== $response_code ) {
                    $provider_message = sanitize_text_field( (string) ( $data['error']['message'] ?? '' ) );
                    $provider_message = substr( $provider_message, 0, 300 );
                    return new WP_Error(
                        'google_routes_error',
                        $provider_message ? 'Google Routes: ' . $provider_message : __( 'Google Routes rejected the request.', 'community-tour' ),
                        array( 'status' => 502 )
                    );
                }

                if ( isset( $data['routes'][0]['polyline']['encodedPolyline'] ) ) {
                    $distance = isset( $data['routes'][0]['distanceMeters'] ) ? ( (float) $data['routes'][0]['distanceMeters'] / 1000 ) : 0;
                    $geometry = (string) $data['routes'][0]['polyline']['encodedPolyline'];
                    if (
                        ! is_finite( $distance )
                        || $distance < 0
                        || strlen( $geometry ) > self::MAX_ENCODED_ROUTE_BYTES
                    ) {
                        return new WP_Error( 'invalid_route_geometry', __( 'Google Routes returned an invalid or oversized route.', 'community-tour' ), array( 'status' => 502 ) );
                    }
                    return rest_ensure_response( array(
                        'success'  => true,
                        'distance' => $distance,
                        'geometry' => $geometry,
                    ) );
                }
            }
        } elseif ( 0 === strpos( $mode, 'stadia_' ) ) {
            $api_key = get_option( 'ct_stadia_server_api_key', '' );
            if ( empty( $api_key ) ) {
                return new WP_Error( 'missing_key', __( 'Stadia Maps routes are not set up on this site. Please choose another kind of line, or ask the site administrator to add a Stadia server key.', 'community-tour' ), array( 'status' => 400 ) );
            }
            $costing = str_replace( 'stadia_', '', $mode );

            $url = 'https://api.stadiamaps.com/route/v1?api_key=' . rawurlencode( $api_key );

            $body = wp_json_encode( array(
                'locations' => array(
                    array( 'lat' => $origin_lat, 'lon' => $origin_lng ),
                    array( 'lat' => $destination_lat, 'lon' => $destination_lng ),
                ),
                'costing' => $costing,
            ) );

            $response = wp_safe_remote_post( $url, array(
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'                => $body,
                'timeout'             => 10,
                'redirection'         => 0,
                'limit_response_size' => self::MAX_ROUTE_RESPONSE_BYTES,
            ) );

            if ( ! is_wp_error( $response ) ) {
                if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
                    return new WP_Error( 'stadia_routes_error', __( 'Stadia Maps rejected the route request.', 'community-tour' ), array( 'status' => 502 ) );
                }
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( isset( $data['trip']['legs'][0]['shape'] ) ) {
                    $distance = isset( $data['trip']['summary']['length'] ) ? (float) $data['trip']['summary']['length'] : 0;
                    $geometry = (string) $data['trip']['legs'][0]['shape'];
                    if (
                        ! is_finite( $distance )
                        || $distance < 0
                        || strlen( $geometry ) > self::MAX_ENCODED_ROUTE_BYTES
                    ) {
                        return new WP_Error( 'invalid_route_geometry', __( 'Stadia Maps returned an invalid or oversized route.', 'community-tour' ), array( 'status' => 502 ) );
                    }
                    return rest_ensure_response( array(
                        'success'  => true,
                        'distance' => $distance,
                        'geometry' => $geometry,
                    ) );
                }
            }
        } elseif ( $mode === 'osm_rail' ) {
            // Identify our application to avoid 403 Forbidden blocks
            $user_agent = 'CommunityTourPlugin/1.0 (' . wp_parse_url(home_url(), PHP_URL_HOST) . ')';
            
            // BRouter expects Longitude,Latitude and the profile is specifically "rail"
            $brouter_url = sprintf(
                'https://brouter.de/brouter?lonlats=%F,%F|%F,%F&profile=rail&format=geojson',
                $origin_lng, $origin_lat, $destination_lng, $destination_lat
            );

            // Keep routing requests bounded so a provider cannot monopolize a PHP worker.
            $response = wp_safe_remote_get( $brouter_url, array(
                'timeout'             => 12,
                'redirection'         => 0,
                'limit_response_size' => self::MAX_ROUTE_RESPONSE_BYTES,
                'headers'             => array( 'User-Agent' => $user_agent ),
            ) );

            if ( is_wp_error( $response ) ) {
                return new WP_Error( 'routing_failed', __( 'The rail route service could not be reached. Please try again in a few minutes.', 'community-tour' ), array( 'status' => 502 ) );
            }

            $code = wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );

            if ( $code === 200 ) {
                $data = json_decode( $body, true );
                
                // Ensure a valid path was found
                if ( isset( $data['features'][0]['geometry']['coordinates'] ) ) {
                    $coordinates = $this->normalize_brouter_coordinates( $data['features'][0]['geometry']['coordinates'] );
                    if ( is_wp_error( $coordinates ) ) {
                        return $coordinates;
                    }
                    // BRouter returns track length in meters
                    $distance = isset( $data['features'][0]['properties']['track-length'] ) ? ( (float) $data['features'][0]['properties']['track-length'] / 1000 ) : 0;
                    if ( ! is_finite( $distance ) || $distance < 0 ) {
                        return new WP_Error( 'invalid_route_geometry', __( 'BRouter returned an invalid route distance.', 'community-tour' ), array( 'status' => 502 ) );
                    }
                    $safe_geometry = wp_json_encode(
                        array(
                            'type'     => 'FeatureCollection',
                            'features' => array(
                                array(
                                    'type'       => 'Feature',
                                    'properties' => array( 'track-length' => $distance * 1000 ),
                                    'geometry'   => array(
                                        'type'        => 'LineString',
                                        'coordinates' => $coordinates,
                                    ),
                                ),
                            ),
                        )
                    );
                    if ( false === $safe_geometry || strlen( $safe_geometry ) > self::MAX_ROUTE_RESPONSE_BYTES ) {
                        return new WP_Error( 'invalid_route_geometry', __( 'BRouter returned an oversized route.', 'community-tour' ), array( 'status' => 502 ) );
                    }
                    return rest_ensure_response( array(
                        'success'  => true,
                        'distance' => $distance,
                        'geometry' => $safe_geometry,
                    ) );
                }
                return new WP_Error( 'routing_failed', __( 'BRouter returned an invalid GeoJSON response.', 'community-tour' ), array( 'status' => 502 ) );
            }
            
            /* translators: %d: HTTP status code */
            $message = sprintf( __( 'The rail route service found no route between these stops (HTTP %d).', 'community-tour' ), $code );

            return new WP_Error( 'routing_failed', $message, array( 'status' => 502 ) );
        }

        return new WP_Error( 'routing_failed', __( 'The route service found no route between these stops, or did not answer. Please try again in a few minutes.', 'community-tour' ), array( 'status' => 502 ) );
    }
}
