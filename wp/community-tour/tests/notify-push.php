<?php

require __DIR__ . '/support/notify-bootstrap.php';

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

// A P-256 key pair and a browser key, made once; nothing leaves this process.
function encode( $bytes ) { return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); }
function key_pair() {
    $options = array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC );
    $config = dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf';
    if ( is_file( $config ) ) {
        putenv( 'OPENSSL_CONF=' . $config );
        $options['config'] = $config;
    }
    $key = openssl_pkey_new( $options );
    check( false !== $key, 'OpenSSL can make a test key' );
    $ec = openssl_pkey_get_details( $key )['ec'];
    $pad = fn( $v ) => str_pad( $v, 32, "\0", STR_PAD_LEFT );
    return array( encode( "\x04" . $pad( $ec['x'] ) . $pad( $ec['y'] ) ), encode( $pad( $ec['d'] ) ) );
}
list( $vapid_public, $vapid_private ) = key_pair();
list( $browser_key ) = key_pair();
$secret = encode( random_bytes( 16 ) );
check( true === Community_Tour_Push_Service::validate_vapid( ...Community_Tour_Push_Service::create_keys() ), 'the server can make a pair of keys itself' );

$sent = array();
$answers = new MockHandler();
add_filter( 'community_tour_push_client_options', function( $options ) use ( $answers, &$sent ) {
    $stack = HandlerStack::create( $answers );
    $stack->push( \GuzzleHttp\Middleware::history( $sent ) );
    return $options + array( 'handler' => $stack );
} );

$add = function( $id, $p256dh, $auth, $user = 7 ) use ( $wpdb ) {
    $wpdb->insert( 'wp_ct_push_subscriptions', array( 'id' => $id, 'user_id' => $user, 'endpoint' => "https://fcm.googleapis.com/fcm/send/{$id}", 'keys_p256dh' => $p256dh, 'keys_auth' => $auth ) );
};
$ids = fn() => array_map( 'intval', $wpdb->get_col( 'SELECT id FROM wp_ct_push_subscriptions ORDER BY id' ) );
$add( 1, str_repeat( 'A', 87 ), $secret );                    // Wrong format: threw inside flush().
$add( 2, str_repeat( 'B', 40 ), $secret );                    // Too short: a TypeError.
$add( 3, encode( "\x04" . str_repeat( "\x01", 64 ) ), $secret ); // Not on the curve.
$add( 4, $browser_key, $secret );
$add( 5, $browser_key, $secret );
$add( 6, $browser_key, $secret );

$push = new Community_Tour_Push_Service();
update_option( 'ct_vapid_public_key', $vapid_public );
update_option( 'ct_vapid_private_key', 'truncated' );
check( array() === $push->send_push_notification( 7, 'Title', 'Body' ), 'a bad VAPID key does not throw' );
check( is_wp_error( Community_Tour_Push_Service::validate_vapid( $vapid_public, 'truncated' ) ), 'a bad pair is refused' );
check( true === Community_Tour_Push_Service::validate_vapid( $vapid_public, $vapid_private ), 'a good pair is accepted' );

update_option( 'ct_vapid_private_key', $vapid_private );
// Newest first: 6 is gone, 5 has a passing error, 4 works.
$answers->append( new Response( 410 ), new Response( 503 ), new Response( 201 ) );
$failed = $push->send_push_notification( 7, 'Title', 'Body' );
check( 3 === count( $sent ), 'every good subscription is tried despite the broken ones' );
check( array( 4, 5 ) === $ids(), 'broken and expired subscriptions are removed' );
check( array( 5 ) === $failed, 'a passing failure is reported for retry' );

check( false === Community_Tour_Push_Service::delete_subscription( 'https://fcm.googleapis.com/fcm/send/4', 8 ), 'another account cannot remove it' );
check( true === Community_Tour_Push_Service::delete_subscription( 'https://fcm.googleapis.com/fcm/send/4', 7 ) && array( 5 ) === $ids(), 'its owner can' );

echo "notify push: ok\n";
