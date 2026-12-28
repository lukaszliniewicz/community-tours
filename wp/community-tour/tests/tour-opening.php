<?php
/**
 * A tour opens with one request. What that answers is compared with what the separate routes answer
 * the same person, for every kind of visitor and every visibility.
 */

declare( strict_types=1 );

// Declared before the support file, which would switch the limits off.
$GLOBALS['opening_requests'] = array();
$GLOBALS['opening_refused'] = '';
function iarf_rate_limit_identity( $bucket, $identity, $limit ) {
    $GLOBALS['opening_requests'][] = "{$bucket} {$limit}";

    return $bucket === $GLOBALS['opening_refused'] ? new WP_Error( 'rate_limited', 'Too many requests. Please try again shortly.', array( 'status' => 429 ) ) : false;
}

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();

const OPENING = '?opening=1';
const OPENING_PARTS = array( 'itinerary', 'stories', 'attributions', 'profile' );

/** What a browser would receive, link included. */
function opening_ask( int $tour_id, string $path, string $token = '' ): array {
    $request = new WP_REST_Request( 'GET', "/community-tour/v1/tours/{$tour_id}" . str_replace( OPENING, '', $path ) );
    if ( $token ) {
        $request->set_header( 'X-Community-Tour-Token', $token );
    }
    if ( OPENING === $path ) {
        $request->set_query_params( array( 'opening' => '1' ) );
    }
    $response = apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );

    return json_decode( wp_json_encode( array( 'body' => $response->get_data(), 'status' => $response->get_status(), 'headers' => $response->get_headers() ) ), true );
}

$prefix = $wpdb->prefix;
$people = array( 'visitor' => 0, 'administrator' => 1 );
foreach ( array( 'member', 'participant', 'editor' ) as $name ) {
    $people[ $name ] = wp_create_user( $name, 'test', "{$name}@tours.test" );
}

$tour = itinerary_rest( 'POST', '/tours', array(
    'name'                 => 'Opening',
    'allowed_editors'      => (string) $people['editor'],
    'allowed_participants' => (string) $people['participant'],
    'documents'            => array(
        array( 'title' => 'For everyone', 'url' => 'https://example.org/a.pdf', 'visibility' => 'public' ),
        array( 'title' => 'For members', 'url' => 'https://example.org/b.pdf', 'visibility' => 'logged_in' ),
    ),
), $status );
itinerary_same( 200, $status, 'a tour is created' );
$tour_id = $tour['id'];
$photo = 'https://example.org/temple.jpg';
$saved = itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'days' => array( array( 'id' => 'draft_1', 'title' => 'One', 'stops' => array(
    array( 'id' => 'draft_a', 'title' => 'Temple', 'coords' => array( 35.0, 135.75 ), 'image' => $photo ),
    array( 'id' => 'draft_b', 'title' => 'Garden', 'coords' => array( 35.1, 135.8 ) ),
) ) ) ), $status );
itinerary_same( 200, $status, 'with an itinerary' );
list( $first, $second ) = $saved['days'][0]['stops'];

$rail = '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{},"geometry":{"type":"LineString","coordinates":[[135.75,35,40.5],[135.77,35.06,41],[135.8,35.1,40]]}}]}';
$legs = array(
    "{$first}_{$second}" => array( 'mode' => 'osm_rail', 'geometry' => $rail, 'distance' => 12.5 ),
    "{$second}_{$first}" => array( 'mode' => 'google_drive', 'geometry' => '_p~iF~ps|U_ulLnnqC', 'distance' => 2 ),
);
itinerary_rest( 'PUT', "/tours/{$tour_id}", array( 'route_legs' => $legs, 'route_geometry' => $rail ), $status );
itinerary_same( 200, $status, 'and route lines' );
$stored = $wpdb->get_results( "SELECT mode, distance, geometry FROM {$prefix}ct_route_legs ORDER BY id", ARRAY_A );

foreach ( array( 'editor' => 'tour', 'participant' => 'tour', 'administrator' => 'participants_only' ) as $name => $visibility ) {
    $wpdb->insert( "{$prefix}ct_stories", array( 'tour_id' => $tour_id, 'stop_id' => $first, 'user_id' => $people[ $name ], 'content' => "<p>By the {$name}</p>", 'visibility' => $visibility, 'created_at' => '2026-09-0' . ( 1 + $people[ $name ] % 9 ) . ' 10:00:00' ) );
    $wpdb->insert( "{$prefix}ct_tour_bookmarks", array( 'tour_id' => $tour_id, 'user_id' => $people[ $name ], 'stop_id' => $first, 'title' => "Kept by the {$name}" ) );
}
$wpdb->insert( "{$prefix}ct_media", array( 'tour_id' => $tour_id, 'user_id' => 1, 'file_url' => $photo, 'mime_type' => 'image/jpeg', 'attribution' => 'Photo: Mika' ) );
$token = 'opening-token';
$compared = 0;

foreach ( array( 'public', 'public_no_stories', 'logged_in', 'participants_only' ) as $visibility ) {
    $wpdb->update( "{$prefix}ct_tours", array( 'visibility' => $visibility, 'share_token' => $token ), array( 'id' => $tour_id ) );
    foreach ( $people as $name => $user_id ) {
        foreach ( array( '', $token, 'wrong' ) as $sent_token ) {
            wp_set_current_user( $user_id );
            $who = "{$name}, {$visibility}, " . ( $sent_token ?: 'no' ) . ' link';
            $plain = opening_ask( $tour_id, '', $sent_token );
            $opening = opening_ask( $tour_id, OPENING, $sent_token );
            itinerary_same( $plain['status'], $opening['status'], "{$who}: the same status" );
            if ( 200 !== $plain['status'] ) {
                itinerary_same( $plain, $opening, "{$who}: the same refusal, and nothing else" );
                continue;
            }

            $parts = $opening['body']['opening'];
            $asked = $user_id ? OPENING_PARTS : array_diff( OPENING_PARTS, array( 'profile' ) );
            itinerary_same( array_values( $asked ), array_keys( $parts ), "{$who}: the parts" );
            foreach ( $asked as $part ) {
                itinerary_same( opening_ask( $tour_id, "/{$part}", $sent_token ), $parts[ $part ], "{$who}: {$part} as its own route answers" );
                $compared++;
            }

            $lines = $opening['body']['route_lines'];
            unset( $opening['body']['opening'], $opening['body']['route_lines'], $plain['body']['route_legs'], $plain['body']['route_geometry'] );
            itinerary_same( $plain, $opening, "{$who}: the tour itself" );
            itinerary_same( array( 'mode', 'distance', 'lines' ), array_keys( $lines[ "{$first}_{$second}" ] ), "{$who}: rail lines are encoded" );
            itinerary_same( '_p~iF~ps|U_ulLnnqC', $lines[ "{$second}_{$first}" ]['geometry'], "{$who}: Google's stay as they are" );
        }
    }
}
itinerary_assert( $compared > 100, "enough answers were compared ({$compared})" );

// The comparison says little if nothing private is there to leak.
$wpdb->update( "{$prefix}ct_tours", array( 'visibility' => 'public' ), array( 'id' => $tour_id ) );
$seen = array();
foreach ( $people as $name => $user_id ) {
    wp_set_current_user( $user_id );
    $body = opening_ask( $tour_id, OPENING )['body'];
    $seen[ $name ] = array( count( $body['documents'] ), count( $body['opening']['stories']['body'] ), count( $body['participant_details'] ), $body['share_token'], $body['opening']['profile']['body']['bookmarks'][0]['title'] ?? '' );
    itinerary_same( array( $photo => 'Photo: Mika' ), $body['opening']['attributions']['body'], "{$name} sees the credit" );
}
itinerary_same(
    array(
        'visitor'       => array( 1, 2, 0, '', '' ),
        'administrator' => array( 2, 3, 1, $token, 'Kept by the administrator' ),
        'member'        => array( 2, 2, 0, '', '' ),
        'participant'   => array( 2, 3, 0, '', 'Kept by the participant' ),
        'editor'        => array( 2, 3, 1, $token, 'Kept by the editor' ),
    ),
    $seen,
    'each sees their own share'
);

// Every part counts against its own limit, and a refused one does not take the others with it.
wp_set_current_user( $people['participant'] );
$counted = static function( array $paths ) use ( $tour_id ): array {
    $GLOBALS['opening_requests'] = array();
    foreach ( $paths as $path ) {
        opening_ask( $tour_id, $path );
    }

    return $GLOBALS['opening_requests'];
};
$separate = $counted( array( '', '/itinerary', '/stories', '/attributions', '/profile' ) );
itinerary_assert( count( $separate ) >= 9, 'the limits are counted' );
itinerary_same( $separate, $counted( array( OPENING ) ), 'the same limits are counted' );
$GLOBALS['opening_refused'] = 'itinerary_read';
$parts = opening_ask( $tour_id, OPENING )['body']['opening'];
itinerary_same( array( 429, 'rate_limited', 200 ), array( $parts['itinerary']['status'], $parts['itinerary']['body']['code'], $parts['stories']['status'] ), 'a refused part says so' );
$GLOBALS['opening_refused'] = '';

// A site can refuse a route altogether, as the Network plugin does for those it does not know.
$refuse = static fn( $result, $request ) => str_ends_with( $request->get_route(), '/attributions' ) ? new WP_Error( 'rest_forbidden', 'No.', array( 'status' => 403 ) ) : $result;
add_filter( 'rest_dispatch_request', $refuse, 10, 2 );
$parts = opening_ask( $tour_id, OPENING )['body']['opening'];
remove_filter( 'rest_dispatch_request', $refuse );
itinerary_same( array( 403, 200 ), array( $parts['attributions']['status'], $parts['itinerary']['status'] ), "the site's own rules apply to each part" );

// The Creator still gets, and the database still holds, the lines as they were drawn.
wp_set_current_user( 1 );
$for_editing = json_decode( itinerary_rest( 'GET', "/tours/{$tour_id}" )['route_legs'], true );
itinerary_same( json_decode( $rail, true ), $for_editing[ "{$first}_{$second}" ]['geometry'], 'lines are edited as drawn' );
itinerary_same( $stored, $wpdb->get_results( "SELECT mode, distance, geometry FROM {$prefix}ct_route_legs ORDER BY id", ARRAY_A ), 'opening a tour changes no line' );
$empty = itinerary_rest( 'POST', '/tours', array( 'name' => 'Empty' ), $status );
$request = new WP_REST_Request( 'GET', "/community-tour/v1/tours/{$empty['id']}" );
$request->set_query_params( array( 'opening' => '1' ) );
itinerary_same( '{}', wp_json_encode( rest_do_request( $request )->get_data()['route_lines'] ), 'no route lines are an empty object' );

echo "One request opens a tour with the same {$compared} answers as the separate ones.\n";
