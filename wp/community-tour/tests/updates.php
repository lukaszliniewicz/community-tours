<?php
/**
 * Looks for a new version, in a real WordPress with a GitHub that answers from here.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
itinerary_start_plugin();

$answer = array( 'response' => array( 'code' => 200 ), 'body' => '{"version":"9.1.0","requires":"6.8","requires_php":"8.2","tested":"7.2"}' );
$asked = array();
add_filter( 'pre_http_request', static function ( $_, $arguments, $url ) use ( &$answer, &$asked ) {
    $asked[] = array( $url, $arguments['user-agent'] );
    return $answer;
}, 10, 3 );
$plugin = get_plugin_data( dirname( __DIR__ ) . '/community-tour.php', false, false );
$look = static fn( $file = 'community-tour/community-tour.php', $data = null ) => apply_filters( 'update_plugins_github.com', false, $data ?? $plugin, $file, array() );

$update = $look();
itinerary_same( array( array( 'https://github.com/lukaszliniewicz/community-tours/releases/latest/download/update.json', 'Community Tours' ) ), $asked, 'GitHub is asked, and not told who asks' );
itinerary_same( array( 'community-tour', '9.1.0', '8.2' ), array( $update['slug'], $update['version'], $update['requires_php'] ), 'WordPress hears of the new version' );
itinerary_same( 'https://github.com/lukaszliniewicz/community-tours/releases/download/v9.1.0/community-tour-9.1.0.zip', $update['package'], 'and where it is' );

itinerary_same( false, $look( 'other/other.php' ), 'other plugins are left alone' );
itinerary_same( false, $look( 'community-tour/community-tour.php', array( 'UpdateURI' => 'https://github.com/somebody/else' ) ), 'and copies that are updated from somewhere else' );

$details = apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'community-tour' ) );
itinerary_assert( '9.1.0' === $details->version && str_contains( $details->sections['changelog'], '/community-tours/releases"' ), 'the details lead to the list of releases' );
itinerary_same( false, apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'other' ) ), 'only for this plugin' );

foreach ( array( array( 'response' => array( 'code' => 404 ), 'body' => 'Not Found' ), array( 'response' => array( 'code' => 200 ), 'body' => '{"version":"../evil"}' ), new WP_Error( 'offline', 'Offline' ) ) as $answer ) {
    itinerary_same( false, $look(), 'an answer that makes no sense means no update' );
}

echo "Update checks passed.\n";
