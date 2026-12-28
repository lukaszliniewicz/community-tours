<?php
/** Serves the worker with the app switched off and on, with and without a saved tour. */
if ( ! is_file( dirname( __DIR__ ) . '/assets/sw.js' ) ) {
    echo "Skipped platform-offline-copy.php: build the front end first.\n";
    exit( 0 );
}
require __DIR__ . '/support/platform-wp-stubs.php';

// Serving a worker ends the script, so each answer comes from a run of its own.
if ( isset( $argv[2] ) ) {
    $site->options['ct_pwa_enable'] = (int) $argv[1];
    $_GET = array( 'ct_pwa_file' => 'sw' ) + ( '1' === $argv[2] ? array( 'saved' => '1' ) : array() );
    $plugin->serve_pwa_files();
}

function served_worker( $is_app_on, $is_saved ) {
    exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, __FILE__, $is_app_on, $is_saved ) ) ), $lines );
    return implode( "\n", $lines );
}

$retired = served_worker( 0, 0 );
check( str_contains( $retired, 'unregister' ) && ! str_contains( $retired, 'COMMUNITY_TOUR_PAGE' ), 'with the app switched off, a worker removes itself' );
check( str_contains( $retired, "startsWith('community-tour-saved-')" ), 'it leaves the saved tours alone' );

foreach ( array( array( 0, 1 ), array( 1, 0 ) ) as $case ) {
    $worker = served_worker( ...$case );
    check( 1 === preg_match( '/^self\.COMMUNITY_TOUR_PAGE = (.+);$/m', $worker, $match ), 'a saved tour and the installed app get the real worker' );
    $page = json_decode( $match[1], true );
    foreach ( array( 'script' => 'js', 'style' => 'css' ) as $part => $extension ) {
        $file = dirname( __DIR__ ) . '/assets/' . basename( $page[ $part ] );
        check( str_starts_with( $page[ $part ], 'https://example.test/blog/wp-content/plugins/tours-renamed/assets/' ) && str_ends_with( $file, ".{$extension}" ) && is_file( $file ), "it knows the present {$part} of the app" );
    }
}

foreach ( array(
    array( 7, '', '7', 'a first login removes nothing' ),
    array( 7, '7', '7', 'nor does a login that is renewed' ),
    array( 7, '0', '7', 'and what a visitor has saved stays when they log in' ),
    array( 0, '7', '0-new', 'a log-out removes the saved tours' ),
    array( 0, '', '0-new', 'also from a login older than the cookie' ),
    array( 8, '7', '8-new', 'so does the login of somebody else' ),
    array( 8, '0-new', '8-new', 'and a removal that no page has done yet is not forgotten' ),
) as list( $user_id, $before, $after, $what ) ) {
    check( $after === Community_Tour_Plugin::device_user_value( $user_id, $before ), $what );
}

function wp_print_inline_script_tag( $script ) {
    echo $script;
}
foreach ( array( '' => false, '7' => false, '0' => false, '0-new' => true, '8-new' => true ) as $cookie => $is_printed ) {
    $_COOKIE['ct_device_user'] = (string) $cookie;
    ob_start();
    $plugin->print_saved_tours_removal();
    check( $is_printed === str_contains( ob_get_clean(), 'caches.delete' ), "a page removes saved tours only when it has to ({$cookie})" );
}

echo "Offline copy checks passed.\n";
