<?php
/**
 * With a translation loaded, the server and the app speak it; an English site sends the app no texts.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();
wp_set_current_user( 1 );

itinerary_same( array( 'language' => 'en-US' ), Community_Tour_Translation_Service::get_app_data(), 'an English site gets only the language' );

require_once ABSPATH . WPINC . '/pomo/mo.php';
$mo = new MO();
foreach ( array(
    'Tour'                       => 'Die Tour',
    'name'                       => 'Name',
    '%1$s: the field “%2$s” has %3$s characters and the limit is %4$s, so nothing was saved. Please shorten it and save again.' => '%1$s: Das Feld „%2$s“ hat %3$s Zeichen, erlaubt sind %4$s.',
    'Day %s'                     => 'Tag %s',
    'In the tour: %s'            => 'In der Tour: %s',
    'Local time: %s'             => 'Ortszeit: %s',
) as $english => $translated ) {
    $mo->add_entry( new Translation_Entry( array( 'singular' => $english, 'translations' => array( $translated ) ) ) );
}
$file = wp_tempnam( 'community-tour' ) . '.mo';
$mo->export_to_file( $file );
load_textdomain( 'community-tour', $file );

$error = itinerary_rest( 'POST', '/tours', array( 'name' => str_repeat( 'a', 501 ) ), $status );
itinerary_same(
    array( 400, 'Die Tour: Das Feld „Name“ hat 501 Zeichen, erlaubt sind 500.' ),
    array( $status, $error['message'] ),
    'a REST error comes out translated'
);

$app = Community_Tour_Translation_Service::get_app_data();
itinerary_same( array( 'In der Tour: %s' ), $app['translations']['In the tour: %s'] ?? null, 'the app gets the translations' );

$cases = json_decode( file_get_contents( __DIR__ . '/support/calendar-cases.json' ), true );
$calendar = str_replace( "\r\n ", '', Community_Tour_Calendar_Service::build( $cases['tour'], $cases['itinerary'], '' ) );
foreach ( array( 'Tag 1', 'In der Tour: ', 'Ortszeit: ' ) as $text ) {
    itinerary_assert( str_contains( $calendar, $text ), "the calendar says {$text}" );
}

unlink( $file );
echo "Translation checks passed.\n";
