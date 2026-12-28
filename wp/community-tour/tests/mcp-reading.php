<?php
/**
 * What AI assistants can read: exactly what the web app shows the same person, and nothing else.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();
require dirname( __DIR__ ) . '/includes/mcp/class-mcp-catalog.php';

/** BuddyPress is not installed; this is all the plugin needs to know about its groups. */
function groups_is_user_member( $user_id, $group_id ): bool {
    return 7 === (int) $group_id && $user_id === $GLOBALS['mcp_people']['group member'];
}

function mcp_read( string $tool, array $arguments = array() ): array {
    return json_decode( wp_json_encode( Community_Tour_MCP_Catalog::call( $tool, $arguments ) ), true );
}

// People get high ids, which cannot be mistaken for other numbers in a result.
$wpdb->query( "ALTER TABLE {$wpdb->users} AUTO_INCREMENT = 770001" );
$mcp_people = array();
foreach ( array( 'editor', 'participant', 'group member', 'outsider' ) as $index => $kind ) {
    $mcp_people[ $kind ] = wp_insert_user( array(
        'user_login'    => "login{$index}x",
        'user_nicename' => "handle{$index}x",
        'user_email'    => "mail{$index}x@people.test",
        'user_pass'     => wp_generate_password(),
        'display_name'  => "Name {$index}x",
        'role'          => 'subscriber',
    ) );
}
$private_parts = '/77000\d|login\dx|handle\dx|mail\dx|ct_media_|token|gravatar|\/author\//';

// The same for everyone as in the web app, for every kind of visibility.
$tours = array();
foreach ( array( 'public', 'public_no_stories', 'logged_in', 'participants_only', 'bp_group' ) as $visibility ) {
    $id = itinerary_rest( 'POST', '/tours', array(
        'name'                 => "Tour {$visibility}",
        'description'          => '<p>Welcome</p>',
        'visibility'           => $visibility,
        'allowed_editors'      => (string) $mcp_people['editor'],
        'allowed_participants' => (string) $mcp_people['participant'],
    ) )['id'];
    $wpdb->update( "{$wpdb->prefix}ct_tours", array( 'bp_integration' => 1, 'bp_group_id' => 7 ), array( 'id' => $id ) );
    itinerary_rest( 'PUT', "/tours/{$id}/itinerary", array( 'days' => array(
        array( 'title' => 'One', 'stops' => array( array( 'title' => 'A', 'coords' => array( 1.5, 2.5 ) ), array( 'title' => 'B', 'coords' => array( 0, 0 ) ) ) ),
        array( 'title' => 'Two', 'stops' => array( array( 'title' => 'C', 'coords' => array( 0, 3 ) ) ) ),
    ) ), $status );
    itinerary_same( 200, $status, 'the tour is saved' );
    $tours[ $visibility ] = $id;
}
$seen = array();
foreach ( $mcp_people + array( 'administrator' => 1 ) as $person => $user_id ) {
    wp_set_current_user( $user_id );
    foreach ( $tours as $visibility => $tour_id ) {
        $web = itinerary_rest( 'GET', "/tours/{$tour_id}", null, $status );
        $web_days = itinerary_rest( 'GET', "/tours/{$tour_id}/itinerary" );
        $tour = mcp_read( 'tour_get', array( 'tour_id' => $tour_id ) );
        $stops = mcp_read( 'stop_get', array( 'tour_id' => $tour_id, 'stop_ids' => array( 999 ) ) );
        $seen[ $person ][ $visibility ] = $tour['ok'];
        if ( 200 !== $status ) {
            itinerary_same( array( $web['code'], $web['message'], $status ), array_values( $tour['error'] ), "{$person}, {$visibility}: the same refusal" );
            itinerary_same( $tour['error'], $stops['error'], "{$person}, {$visibility}: and for its stops" );
            continue;
        }
        itinerary_same(
            array( $web['name'], array_map( static fn( $day ) => array_column( $day['stops'], 'id' ), $web_days ) ),
            array( $tour['data']['name'], array_map( static fn( $day ) => array_column( $day['stops'], 'stop_id' ), $tour['data']['days'] ) ),
            "{$person}, {$visibility}: the same stops"
        );
        itinerary_same(
            array( array( 1.5, 2.5 ), array( null, null ), array( 0, 3 ) ),
            array_map( static fn( $stop ) => array( $stop['lat'] ?? null, $stop['lng'] ?? null ), array_merge( ...array_column( $tour['data']['days'], 'stops' ) ) ),
            'and where they are, if that is known'
        );
        itinerary_same( $web['can_edit'], isset( $tour['data']['visibility'] ), "{$person}, {$visibility}: only editors see who can see the tour" );
        itinerary_assert( ! preg_match( $private_parts, wp_json_encode( array( $tour, $stops ) ) ), "{$person}, {$visibility}: nothing about people" );
    }
    foreach ( array( 'mine' => '/users/me/tours', 'directory' => '/tours/directory' ) as $scope => $route ) {
        $web = array_column( itinerary_rest( 'GET', $route ), 'name' );
        $list = mcp_read( 'tour_list', array( 'scope' => $scope ) );
        itinerary_same( $web, array_column( $list['data']['tours'], 'name' ), "{$person}: the same list, {$scope}" );
        itinerary_same( false, $list['data']['has_more'], 'on one page' );
    }
}
$all = array_fill_keys( array_keys( $tours ), true );
itinerary_same(
    array(
        'editor'        => $all,
        'participant'   => array( 'bp_group' => false ) + $all,
        'group member'  => array( 'participants_only' => false ) + $all,
        'outsider'      => array( 'participants_only' => false, 'bp_group' => false ) + $all,
        'administrator' => $all,
    ),
    array_map( static fn( $tours ) => array_filter( $tours, static fn( $sees ) => ! $sees ) + $tours, $seen ),
    'who sees which tour'
);
wp_set_current_user( $mcp_people['participant'] );
itinerary_same( 'participant', mcp_read( 'tour_get', array( 'tour_id' => $tours['public'] ) )['data']['your_role'], 'a participant is told so' );

// A marker in every text column of every table, and in every kind of list inside a column.
$marks = array();
$mark = static function( string $name ) use ( &$marks ): string {
    $marks[] = $name;
    return 'q' . ( count( $marks ) - 1 ) . 'z';
};
$lists = static function( string $column ) use ( $mark ): array {
    $documents = array_map(
        static fn( $visibility ) => array( 'title' => $mark( "{$column}.documents.{$visibility}.title" ), 'url' => 'https://files.test/' . $mark( "{$column}.documents.{$visibility}.url" ), 'visibility' => $visibility, 'extra' => $mark( "{$column}.documents.extra" ) ),
        array( 'public', 'logged_in' )
    );
    return array(
        'documents'        => $documents,
        'content_sections' => array( array( 'title' => $mark( "{$column}.sections.title" ), 'content' => '<p>' . $mark( "{$column}.sections.text" ) . '</p>', 'extra' => $mark( "{$column}.sections.extra" ) ) ),
    );
};
$group = array( 'mode', 'duration', 'provider', 'identifier', 'notes', 'extra' );
$custom = array( 'location_detail', 'accommodation_check_in', 'accommodation_check_out', 'accommodation_phone', 'accommodation_email', 'extra' );
$named = static fn( string $prefix, array $keys ): array => array_combine( $keys, array_map( static fn( $key ) => $mark( "{$prefix}.{$key}" ), $keys ) );
$fixed = array(
    'ct_tours'      => array_map( 'wp_json_encode', $lists( 'tour' ) + array(
        'custom_fields'       => array( array( 'id' => $mark( 'tour.custom_fields' ), 'label' => $mark( 'tour.custom_fields' ) ) ),
        'stop_type_labels'    => array( 'landmark' => $mark( 'tour.stop_type_labels' ) ),
        'map_provider_config' => array( 'key' => $mark( 'tour.map_provider_config' ) ),
    ) ) + array(
        'visibility'           => 'participants_only',
        'allowed_editors'      => (string) $mcp_people['editor'],
        'allowed_participants' => (string) $mcp_people['participant'],
        'participant_mode'     => 'select_users',
        'interaction_mode'     => 'participants_only',
        'ack_enable'           => 1,
    ),
    'ct_tour_days'  => array( 'day_number' => 1, 'actual_date' => '2027-04-02' ),
    'ct_tour_stops' => array_map( 'wp_json_encode', $lists( 'stop' ) + array(
        'transit_to_next' => array( 'enabled' => true ) + $named( 'stop.transport', $group ),
        'custom_data'     => $named( 'stop.custom_data', $custom ),
        'media'           => array( array( 'type' => 'image', 'url' => 'https://files.test/' . $mark( 'stop.media.url' ) . '.jpg' ) + $named( 'stop.media', array( 'caption', 'attribution', 'mime_type', 'thumb_url', 'extra' ) ) ),
    ) ),
);
$belongs_to = array(
    'tour_id'             => 'ct_tours',
    'day_id'              => 'ct_tour_days',
    'stop_id'             => 'ct_tour_stops',
    'origin_stop_id'      => 'ct_tour_stops',
    'destination_stop_id' => 'ct_tour_stops',
    'story_id'            => 'ct_stories',
);
$ids = array();
foreach ( array_keys( Community_Tour_Activator::schema() ) as $table ) {
    $row = $fixed[ $table ] ?? array();
    foreach ( $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->prefix}{$table}" ) as $column ) {
        $name = $column->Field;
        if ( isset( $row[ $name ] ) || 'auto_increment' === $column->Extra ) {
            continue;
        }
        if ( isset( $belongs_to[ $name ] ) ) {
            $row[ $name ] = $ids[ $belongs_to[ $name ] ];
        } elseif ( 'user_id' === $name ) {
            $row[ $name ] = $mcp_people['participant'];
        } elseif ( preg_match( '/char|text/', $column->Type ) ) {
            $row[ $name ] = $mark( "{$table}.{$name}" );
        }
    }
    itinerary_same( 1, $wpdb->insert( $wpdb->prefix . $table, $row ), "a row for {$table}: {$wpdb->last_error}" );
    $ids[ $table ] = $wpdb->insert_id;
}
itinerary_assert( count( $marks ) > 100, 'there are markers everywhere' );
$allowed = array(
    'ct_tours.name', 'ct_tours.slug', 'ct_tours.year', 'ct_tours.description', 'ct_tours.timezone', 'ct_tours.ack_title', 'ct_tours.ack_message',
    'tour.stop_type_labels', 'tour.documents.public.title', 'tour.documents.public.url', 'tour.documents.logged_in.title', 'tour.sections.title', 'tour.sections.text',
    'ct_tour_days.date_string', 'ct_tour_days.title', 'ct_tour_days.description',
    'ct_tour_stops.start_time', 'ct_tour_stops.end_time', 'ct_tour_stops.time_string', 'ct_tour_stops.title', 'ct_tour_stops.location_name',
    'ct_tour_stops.stop_type', 'ct_tour_stops.description', 'ct_tour_stops.gmaps_link', 'ct_tour_stops.wiki_link', 'ct_tour_stops.website_link',
    'stop.documents.public.title', 'stop.documents.public.url', 'stop.documents.logged_in.title', 'stop.sections.title', 'stop.sections.text',
    'stop.transport.mode', 'stop.transport.duration', 'stop.transport.provider', 'stop.transport.identifier', 'stop.transport.notes',
    'stop.custom_data.location_detail', 'stop.custom_data.accommodation_check_in', 'stop.custom_data.accommodation_check_out',
    'stop.custom_data.accommodation_phone', 'stop.custom_data.accommodation_email', 'stop.media.caption', 'stop.media.attribution',
);
sort( $allowed );
$marked = array( 'tour_id' => $ids['ct_tours'] );
foreach ( array( 'participant' => $mcp_people['participant'], 'editor' => $mcp_people['editor'], 'administrator' => 1 ) as $person => $user_id ) {
    wp_set_current_user( $user_id );
    $results = wp_json_encode( array(
        mcp_read( 'connection_check' ),
        mcp_read( 'tour_list' ),
        mcp_read( 'tour_list', array( 'scope' => 'directory' ) ),
        mcp_read( 'tour_get', $marked ),
        mcp_read( 'tour_get', $marked + array( 'include_descriptions' => true ) ),
        mcp_read( 'stop_get', $marked + array( 'stop_ids' => array( $ids['ct_tour_stops'] ) ) ),
    ) );
    preg_match_all( '/q(\d+)z/', $results, $found );
    $found = array_values( array_unique( array_map( static fn( $number ) => $marks[ (int) $number ], $found[1] ) ) );
    sort( $found );
    itinerary_same( $allowed, $found, "{$person}: exactly the allowed fields leave the site" );
    itinerary_assert( ! preg_match( $private_parts, $results ), "{$person}: and nothing about people" );
}
wp_set_current_user( $mcp_people['outsider'] );
itinerary_same( 'forbidden', mcp_read( 'tour_get', $marked )['error']['code'], 'an outsider gets none of it' );

// Texts.
wp_set_current_user( 1 );
$files = wp_upload_dir()['baseurl'] . '/community-tour';
$wpdb->insert( "{$wpdb->prefix}ct_media", array( 'tour_id' => $tours['public'], 'user_id' => 1, 'file_name' => 'a.pdf', 'file_url' => "{$files}/a.pdf", 'mime_type' => 'application/pdf' ) );
$file = "{$files}/a.pdf";
$key = str_repeat( 'aB3', 8 );
$texts = array(
    '<p>Tea &amp; cake&nbsp;here</p><p>Second<br>third</p><ul><li>1 &lt; 2</li></ul>' => "Tea & cake here\nSecond\nthird\n1 < 2",
    'See <a href="https://museum.test/?a=1&amp;token=b">the museum</a>.'                  => 'See the museum (https://museum.test/?a=1&token=b).',
    '<a href="https://museum.test/">https://museum.test/</a>'                             => 'https://museum.test/',
    'Our <a href="http://www.tours.test/tour/x/?token=' . $key . '&amp;stop=2">page</a>'  => 'Our page (http://www.tours.test/tour/x/?stop=2)',
    "http://tours.test/tour/x/?profile_token={$key} or tours.test/tour/x/?token={$key} or ?view=(map)&amp;token={$key}" => 'http://tours.test/tour/x/? or tours.test/tour/x/? or ?view=(map)&',
    "https://safelinks.test/?url=https%3A%2F%2Ftours.test%2Ftour%2Fx%3Ftoken%3D{$key}%26stop%3D2&amp;data=1" => 'https://safelinks.test/?url=https%3A%2F%2Ftours.test%2Ftour%2Fx%3Fstop%3D2&data=1',
    "http://old.test/wp-json/community-tour/v1/media/12/original?ct_media_sig={$key} tours.test/media?ct_media_sig={$key}" => '(an address on this website) tours.test/media?',
    "<a href=\"{$file}\">Map</a>, {$file} <img src=\"{$file}\">"                          => 'Map, (an address on this website)',
    '<a href="http://tours.test/members/ada/">Ada</a>, http://tours.test/?author=5 and <a href="http://tours.test/members/">all</a>' => 'Ada, (an address on this website) and all (http://tours.test/members/)',
    'Ask @handle1x, @login2x or @member.' . $mcp_people['editor'] . '. Not @museum or desk@handle1x.test' => 'Ask Name 1x, Name 2x or Name 0x. Not @museum or desk@handle1x.test',
    'Guide.@handle1x -@handle1x.Then @member.99.Then @museum.Then'                         => 'Guide.Name 1x -Name 1x.Then Community member.Then @museum.Then',
    'Łódź 京都@handle1xへ'                                                                  => 'Łódź 京都Name 1xへ',
);
$stops = array_map( static fn( $text ) => array( 'title' => 'T', 'coords' => array( 1, 2 ), 'desc' => $text ), array_keys( $texts ) );
$documents = array( array( 'title' => 'Map', 'url' => $file, 'visibility' => 'public' ) );
itinerary_rest( 'PUT', "/tours/{$tours['public']}/itinerary", array( 'days' => array( array( 'title' => 'One', 'stops' => $stops ) ), 'confirm_empty' => true ), $status );
itinerary_same( 200, $status, 'the texts are saved' );
itinerary_rest( 'PUT', "/tours/{$tours['public']}", array( 'documents' => $documents ), $status );
itinerary_same( 200, $status, 'and the document' );
$tour = mcp_read( 'tour_get', array( 'tour_id' => $tours['public'], 'include_descriptions' => true ) )['data'];
itinerary_same( array_values( $texts ), array_column( $tour['days'][0]['stops'], 'description' ), 'texts are as on the page' );
itinerary_same( array( array( 'title' => 'Map' ) ), $tour['documents'], 'the address of a file on this website is left out' );

// More names than anyone writes, which would each be looked up.
$handles = '@' . implode( ' @', array_map( static fn( $number ) => "nobody{$number}", range( 1, 5000 ) ) ) . ' @handle2x';
itinerary_rest( 'PUT', "/tours/{$tours['public']}", array( 'description' => $handles ), $status );
itinerary_same( 200, $status, 'the names are saved' );
$queries = $wpdb->num_queries;
$description = mcp_read( 'tour_get', array( 'tour_id' => $tours['public'] ) )['data']['description'];
itinerary_assert( $wpdb->num_queries - $queries < 1000, 'the number of lookups has a limit' );
itinerary_assert( str_starts_with( $description, '@nobody1 ' ) && str_ends_with( $description, ' Community member' ), 'and beyond it no handle leaves' );

// Long tours.
$long = str_repeat( 'A long text. ', 7000 );
$days = array_map( static fn( $number ) => array( 'title' => "Day {$number}", 'description' => $long, 'stops' => array( array( 'title' => 'S', 'coords' => array( 1, 2 ), 'desc' => 'Short' ) ) ), range( 1, 5 ) );
$days[4]['stops'] = array_fill( 0, 4, array( 'title' => 'S', 'coords' => array( 1, 2 ), 'desc' => $long ) );
itinerary_rest( 'PUT', "/tours/{$tours['logged_in']}/itinerary", array( 'days' => $days, 'confirm_empty' => true ), $status );
itinerary_same( 200, $status, 'a long tour is saved' );
$long_tour = array( 'tour_id' => $tours['logged_in'] );
$result = mcp_read( 'tour_get', $long_tour + array( 'include_descriptions' => true ) );
itinerary_same( array( array( 1, 2 ), array( 3, 4, 5 ) ), array( array_column( $result['data']['days'], 'day' ), $result['data']['days_left_out'] ), 'days that do not fit are named' );
itinerary_assert( strlen( wp_json_encode( $result ) ) < 256 * 1024 + 1000, 'the result has a limited size' );
$result = mcp_read( 'tour_get', $long_tour + array( 'include_descriptions' => true, 'days' => array( 3, 4, 9 ) ) )['data'];
itinerary_same( array( array( 3, 4 ), array( 9 ), false ), array( array_column( $result['days'], 'day' ), $result['days_not_found'], isset( $result['days_left_out'] ) ), 'and can be asked for' );
$error = mcp_read( 'tour_get', $long_tour + array( 'include_descriptions' => true, 'days' => array( 5 ) ) )['error'];
itinerary_same( array( 'result_too_large', 413 ), array( $error['code'], $error['http_status'] ), 'one day that is too long gives a clear answer' );
$day = mcp_read( 'tour_get', $long_tour + array( 'days' => array( 5 ) ) )['data']['days'][0];
$ids = array_column( $day['stops'], 'stop_id' );
$result = mcp_read( 'stop_get', $long_tour + array( 'stop_ids' => array( ...$ids, 999 ) ) )['data'];
itinerary_same( array( array_slice( $ids, 0, 2 ), array_slice( $ids, 2 ), array( 999 ) ), array( array_column( $result['stops'], 'stop_id' ), $result['stops_left_out'], $result['stops_not_found'] ), 'the same for stops' );

// What the REST API, or a plugin that guards it, says is passed on. What went wrong inside is not.
$answers = array(
    static fn() => new WP_Error( 'rate_limited', 'Too many requests.', array( 'status' => 429, 'retry_after' => 60 ) ),
    static fn() => throw new RuntimeException( 'secret detail' ),
);
$calls = array();
add_action( 'community_tour_mcp_tool_call', static function( $call ) use ( &$calls ) { $calls[] = $call; } );
$errors = array();
ini_set( 'error_log', WP_CONTENT_DIR . '/errors.log' );
foreach ( $answers as $answer ) {
    add_filter( 'rest_pre_dispatch', $answer );
    $errors[] = mcp_read( 'tour_get', $long_tour )['error'];
    remove_filter( 'rest_pre_dispatch', $answer );
}
itinerary_same( array( 'code' => 'rate_limited', 'message' => 'Too many requests.', 'http_status' => 429, 'retry_after' => 60 ), $errors[0], 'a refusal says when to try again' );
itinerary_assert( 'internal_error' === $errors[1]['code'] && ! str_contains( $errors[1]['message'], 'secret' ), 'a fault is not described to the assistant' );
itinerary_assert( str_contains( file_get_contents( WP_CONTENT_DIR . '/errors.log' ), 'secret detail' ), 'but recorded' );
mcp_read( 'connection_check' );
itinerary_same(
    array(
        array( 'tool' => 'tour_get', 'tour_id' => $tours['logged_in'], 'user_id' => 1, 'ok' => false, 'changed' => false, 'error' => 'rate_limited' ),
        array( 'tool' => 'tour_get', 'tour_id' => $tours['logged_in'], 'user_id' => 1, 'ok' => false, 'changed' => false, 'error' => 'internal_error' ),
        array( 'tool' => 'connection_check', 'tour_id' => 0, 'user_id' => 1, 'ok' => true, 'changed' => false, 'error' => '' ),
    ),
    $calls,
    'a log can be kept of every call'
);
itinerary_assert( ! class_exists( 'Mcp\Server\Server', false ), 'the tools do not need the library' );

fwrite( STDOUT, "MCP reading checks passed.\n" );
