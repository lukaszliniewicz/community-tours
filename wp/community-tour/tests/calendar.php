<?php
/**
 * The calendar that updates itself, in a real WordPress: what it says, who can read it and for how long.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();

/** @return array<int, array<string, string>> */
function read_entries( string $calendar ): array {
    foreach ( explode( "\r\n", $calendar ) as $line ) {
        itinerary_assert( strlen( $line ) <= 75 && mb_check_encoding( $line, 'UTF-8' ), "a line is short and whole: {$line}" );
    }
    $entries = array();
    foreach ( explode( "\r\n", str_replace( "\r\n ", '', $calendar ) ) as $line ) {
        if ( 'BEGIN:VEVENT' === $line ) {
            $entries[] = array();
        } elseif ( $entries && $line && ! str_starts_with( $line, 'END:' ) ) {
            list( $name, $value ) = explode( ':', $line, 2 );
            $entries[ array_key_last( $entries ) ][ $name ] = $value;
        }
    }
    return $entries;
}
$answer = static fn( $address, $known = '' ) => Community_Tour_Calendar_Service::answer( $address, $known );

// The same entries as in the file that people download: frontend/tests/itinerary-files.test.mjs reads the same cases.
$cases = json_decode( file_get_contents( __DIR__ . '/support/calendar-cases.json' ), true );
$calendar = Community_Tour_Calendar_Service::build( $cases['tour'], $cases['itinerary'], '20271001T100000Z' );
$entries = read_entries( $calendar );
foreach ( $entries as $entry ) {
    itinerary_same( array( '20271001T100000Z', '12' ), array( $entry['DTSTAMP'], $entry['SEQUENCE'] ), 'when it was written, and which version' );
}
itinerary_same( $cases['entries'], array_map( static fn( $entry ) => array_diff_key( $entry, array( 'DTSTAMP' => 1, 'SEQUENCE' => 1 ) ), $entries ), 'the entries' );
itinerary_same( true, str_starts_with( $calendar, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" ) && str_ends_with( $calendar, "END:VEVENT\r\nEND:VCALENDAR\r\n" ), 'and what is around them' );
foreach ( array( 'UTC', '+00:00', '', 'Mars/Base' ) as $no_zone ) {
    $uids = array_column( read_entries( Community_Tour_Calendar_Service::build( array( 'timezone' => $no_zone ) + $cases['tour'], $cases['itinerary'], '' ) ), 'UID' );
    itinerary_same( array( 'day-1-tour-7@example.test', 'day-2-tour-7@example.test', 'day-3-tour-7@example.test' ), $uids, "without a time zone only the days ({$no_zone})" );
}

// A tour that only its participants can see.
$people = array();
foreach ( array( 'anna', 'ben', 'guest' ) as $name ) {
    $people[ $name ] = wp_insert_user( array( 'user_login' => $name, 'user_pass' => 'x', 'user_email' => "{$name}@tours.test" ) );
}
list( 'anna' => $anna, 'ben' => $ben, 'guest' => $guest ) = $people;
wp_set_current_user( 1 );
update_option( 'timezone_string', 'Europe/Paris' );
$untouched = itinerary_rest( 'POST', '/tours', array( 'name' => 'Another walk' ) )['id'];
itinerary_same( 'UTC', itinerary_rest( 'GET', "/tours/{$untouched}" )['timezone'], 'a new tour does not take the time zone of the site for its own' );
$tour_id = itinerary_rest( 'POST', '/tours', array( 'name' => 'Harbour walk', 'timezone' => 'Europe/Oslo', 'visibility' => 'participants_only', 'allowed_participants' => "{$anna},{$ben}" ) )['id'];
$save = static function( string $time ) use ( $tour_id ) {
    wp_set_current_user( 1 );
    itinerary_rest( 'PUT', "/tours/{$tour_id}/itinerary", array( 'confirm_empty' => true, 'days' => array( array( 'title' => 'Bergen', 'actual_date' => '2027-09-14', 'stops' => array( array( 'title' => 'Fish market', 'coords' => array( 60.39, 5.32 ), 'start_time' => $time ) ) ) ) ), $status );
    itinerary_same( 200, $status, 'the programme is saved' );
};
$save( '10:00' );
/** @return array{0: int, 1: string} The status, and the address with the key. */
$ask = static function( int $user_id, array $body = array(), string $link = '' ) use ( $tour_id ): array {
    wp_set_current_user( $user_id );
    $reply = itinerary_rest( 'POST', "/tours/{$tour_id}/profile/token" . ( $link ? "?token={$link}" : '' ), $body + array( 'kind' => 'calendar' ), $status );
    wp_set_current_user( 0 );
    return array( $status, "{$tour_id}-" . ( $reply['calendar_token'] ?? '' ) . '.ics' );
};

itinerary_same( array( 401, 403 ), array( $ask( 0 )[0], $ask( $guest )[0] ), 'nobody else gets an address' );
list( $status, $annas ) = $ask( $anna );
itinerary_same( array( 200, $annas ), $ask( $anna ), 'a participant gets one, and the same again' );
itinerary_same( 1, preg_match( '/^\d+-[A-Za-z0-9]{24}\.ics$/', $annas ), 'with a key that nobody can guess' );
$bens = $ask( $ben )[1];
itinerary_same( true, $bens !== $annas, 'everybody has their own' );

list( $status, $calendar, $version ) = $answer( $annas );
$entries = read_entries( $calendar );
itinerary_same( array( 200, 'Harbour walk\, Day 1: Bergen', '20270914T080000Z' ), array( $status, $entries[0]['SUMMARY'], $entries[1]['DTSTART'] ), 'it shows the programme without a login' );
itinerary_same( array( 304, '', $version ), $answer( $annas, "W/\"{$version}\"" ), 'and says when nothing has changed' );
$save( '10:30' );
list( $status, $calendar, $new_version ) = $answer( $annas, "\"{$version}\"" );
itinerary_same( array( 200, true, '20270914T083000Z' ), array( $status, $new_version !== $version, read_entries( $calendar )[1]['DTSTART'] ), 'another time arrives' );

// Whoever may not see the tour gets nothing, whatever the address looks like.
$key = substr( $annas, strlen( "{$tour_id}-" ), 24 );
$other_tour = (int) $tour_id + 1000;
foreach ( array( '', "{$tour_id}.ics", "{$tour_id}-.ics", "{$tour_id}-wrong.ics", "{$tour_id}-{$key}", "{$other_tour}-{$key}.ics", "{$tour_id}-{$key}.ics\n.ics", "-1-{$key}.ics", "{$tour_id}-{$key}'.ics" ) as $address ) {
    itinerary_same( array( 404, '' ), array( $answer( $address )[0], $answer( $address )[2] ), 'not an address: ' . wp_json_encode( $address ) );
}
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'allowed_participants' => (string) $ben ), array( 'id' => $tour_id ) );
itinerary_same( array( 404, 200 ), array( $answer( $annas )[0], $answer( $bens )[0] ), 'the address ends with the place on the tour' );
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'allowed_participants' => "{$anna},{$ben}" ), array( 'id' => $tour_id ) );

// Switched off means off, also while everybody may see the tour.
itinerary_same( array( 200, "{$tour_id}-.ics" ), $ask( $anna, array( 'action' => 'revoke' ) ), 'a participant switches it off' );
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'visibility' => 'public' ), array( 'id' => $tour_id ) );
itinerary_same( array( 404, 200, 200 ), array( $answer( $annas )[0], $answer( $bens )[0], $answer( "{$tour_id}.ics" )[0] ), 'the others go on, and a public tour needs no key' );
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'visibility' => 'participants_only' ), array( 'id' => $tour_id ) );
itinerary_same( true, $ask( $anna )[1] !== $annas, 'and a new address has a new key' );

// Somebody with a share link reads the calendar through it, with an account or without.
$link = itinerary_value( "SELECT share_token FROM {$wpdb->prefix}ct_tours WHERE id = {$tour_id}" );
itinerary_same( array( 200, "{$tour_id}-{$link}.ics" ), $ask( $guest, array(), $link ), 'a guest gets the key of the link they came with' );
list( $status, $calendar ) = $answer( "{$tour_id}-{$link}.ics" );
itinerary_same( array( 200, "http://tours.test/tour/harbour-walk/?token={$link}" ), array( $status, read_entries( $calendar )[0]['URL'] ), 'which works, and so do the links in it' );
itinerary_same( false, str_contains( $answer( $bens )[1], $link ), 'while a participant never gets to see the share link' );
$wpdb->update( "{$wpdb->prefix}ct_tours", array( 'token_links_enabled' => 0 ), array( 'id' => $tour_id ) );
itinerary_same( array( 404, 200 ), array( $answer( "{$tour_id}-{$link}.ics" )[0], $answer( $bens )[0] ), 'until share links are switched off' );

// "Share my stories" and the calendar do not touch each other.
wp_set_current_user( $ben );
$shared = itinerary_rest( 'POST', "/tours/{$tour_id}/profile/token", array() )['share_token'];
itinerary_rest( 'POST', "/tours/{$tour_id}/profile/token", array( 'action' => 'revoke' ) );
itinerary_same( array( 404, 200 ), array( $answer( "{$tour_id}-{$shared}.ics" )[0], $answer( $bens )[0] ), 'two keys for two things' );

// Nothing is left behind.
Community_Tour_Personal_Data_Service::erase( 'ben@tours.test' );
itinerary_same( 404, $answer( $bens )[0], 'erasing a person ends their calendar' );
wp_set_current_user( 1 );
itinerary_rest( 'DELETE', "/tours/{$tour_id}" );
itinerary_same( '0', itinerary_value( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'ct\\_%'" ), 'and deleting the tour deletes the keys' );

echo "Calendar checks passed.\n";
