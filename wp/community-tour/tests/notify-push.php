<?php

require __DIR__ . '/support/notify-bootstrap.php';

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

// A P-256 key pair and a browser key, made once; nothing leaves this process.
function encode( $bytes ) { return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); }
function decode( $text ) { return base64_decode( strtr( $text, '-_', '+/' ) ); }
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
    return array( encode( "\x04" . $pad( $ec['x'] ) . $pad( $ec['y'] ) ), encode( $pad( $ec['d'] ) ), $key );
}
/** A public key as it is sent, for OpenSSL. */
function public_key( $point ) {
    $header = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' );
    return openssl_pkey_get_public( "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $header . $point ), 64, "\n" ) . '-----END PUBLIC KEY-----' );
}
/** What a browser does with the body of a push message (RFC 8188 and 8291). */
function read_as_browser( $body, $key, $browser_key, $secret ) {
    $salt = substr( $body, 0, 16 );
    $sender = substr( $body, 21, ord( $body[20] ) );
    $sealed = substr( $body, 21 + strlen( $sender ) );
    $shared = hash_hkdf( 'sha256', openssl_pkey_derive( public_key( $sender ), $key ), 32, "WebPush: info\0" . decode( $browser_key ) . $sender, decode( $secret ) );
    $text = openssl_decrypt(
        substr( $sealed, 0, -16 ),
        'aes-128-gcm',
        hash_hkdf( 'sha256', $shared, 16, "Content-Encoding: aes128gcm\0", $salt ),
        OPENSSL_RAW_DATA,
        hash_hkdf( 'sha256', $shared, 12, "Content-Encoding: nonce\0", $salt ),
        substr( $sealed, -16 )
    );
    return json_decode( rtrim( (string) $text, "\0\x02" ), true );
}
list( $vapid_public, $vapid_private ) = key_pair();
list( $browser_key, , $browser_private ) = key_pair();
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

$request = end( $sent )['request'];
$message = read_as_browser( (string) $request->getBody(), $browser_private, $browser_key, $secret );
check( 'aes128gcm' === $request->getHeaderLine( 'Content-Encoding' ), 'the encryption that every browser knows' );
check( array( 'Title', 'Body' ) === array( $message['title'] ?? null, $message['body'] ?? null ), 'a phone can read the message' );
check( 1 === preg_match( '/^vapid t=([^.]+\.([^.]+))\.([^,]+), ?k=(.+)$/', $request->getHeaderLine( 'Authorization' ), $proof ) && $vapid_public === $proof[4], 'it says who sends it' );
$part = fn( $bytes ) => ( fn( $v ) => "\x02" . chr( strlen( $v ) ) . $v )( ( ord( ltrim( $bytes, "\0" )[0] ) > 127 ? "\0" : '' ) . ltrim( $bytes, "\0" ) );
$signature = implode( '', array_map( $part, str_split( decode( $proof[3] ), 32 ) ) );
check( 1 === openssl_verify( $proof[1], "\x30" . chr( strlen( $signature ) ) . $signature, public_key( decode( $vapid_public ) ), OPENSSL_ALGO_SHA256 ), 'and the signature is right' );
$claims = json_decode( decode( $proof[2] ), true );
check( 'https://fcm.googleapis.com' === $claims['aud'] && $claims['exp'] > time() && $claims['exp'] <= time() + DAY_IN_SECONDS, 'for this push service and for a day at most' );

check( false === Community_Tour_Push_Service::delete_subscription( 'https://fcm.googleapis.com/fcm/send/4', 8 ), 'another account cannot remove it' );
check( true === Community_Tour_Push_Service::delete_subscription( 'https://fcm.googleapis.com/fcm/send/4', 7 ) && array( 5 ) === $ids(), 'its owner can' );

echo "notify push: ok\n";
