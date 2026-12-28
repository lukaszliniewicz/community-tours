<?php
/**
 * The IARF Network plugin refuses any route or method it does not know, so a new
 * one breaks the live site until Network allows it. Add it there first, then to
 * platform-rest-routes.txt.
 */
require __DIR__ . '/support/platform-wp-stubs.php';

do_action( 'rest_api_init' );
$registered = array_unique( $site->routes );
$known = file( __DIR__ . '/platform-rest-routes.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

$new = array_diff( $registered, $known );
$gone = array_diff( $known, $registered );
check( array() === $new, 'routes the Network plugin does not know: ' . implode( ', ', $new ) );
check( array() === $gone, 'listed routes that no longer exist: ' . implode( ', ', $gone ) );

echo 'REST routes match the list (' . count( $registered ) . ").\n";
