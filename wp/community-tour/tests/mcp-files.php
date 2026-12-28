<?php
/**
 * Files that an assistant sends or fetches with a key: for whom, for what and for how long.
 */

declare( strict_types=1 );

require __DIR__ . '/support/mcp-support.php';

add_filter( 'application_password_is_api_request', '__return_true' );
add_filter( 'wp_is_application_passwords_available', '__return_true' );
$id = array( 'tour_id' => mcp_data( 'tour_create', array( 'name' => 'Files' ) )['tour_id'] );
list( 'ben' => $ben, 'cleo' => $cleo ) = mcp_people( array( 'ben', 'cleo' ) );
mcp_data( 'sharing_update', $id + array( 'revision' => mcp_data( 'tour_get', $id )['revision'], 'add_participants' => array( $ben ), 'confirm' => true ) );
$wp_rest_server = null;
update_option( 'ct_mcp_enable', 1 );
rest_get_server();

/** Signs in with an Application Password, as the address for assistants does. */
$sign_in = static function( int $user_id ): string {
    $uuid = WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'test ' . wp_generate_password() ) )[1]['uuid'];
    $GLOBALS['wp_rest_application_password_uuid'] = $uuid;
    wp_set_current_user( $user_id );
    return $uuid;
};
$key_of = static function( array $started ): string {
    itinerary_assert( 1 === preg_match( "/-H 'X-Community-Tour-File-Key: (\w{40})'/", $started['command'], $found ), 'the command has a key' );
    return $found[1];
};
/** What curl does with the command. */
$run = static function( string $key, ?array $files, ?int &$status = null ) {
    wp_set_current_user( 0 );
    $request = new WP_REST_Request( null === $files ? 'GET' : 'POST', '/community-tour-mcp/v1/files' );
    $request->set_header( 'X-Community-Tour-File-Key', $key );
    if ( $files ) {
        $sent = array();
        foreach ( $files as $name => $bytes ) {
            $path = wp_tempnam( 'ct-test' );
            file_put_contents( $path, $bytes );
            foreach ( array( 'name' => $name, 'type' => '', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $bytes ) ) as $field => $value ) {
                $sent[ $field ][] = $value;
            }
        }
        $request->set_file_params( array( 'files' => $sent ) );
    }
    $response = rest_do_request( $request );
    $status = $response->get_status();
    return json_decode( wp_json_encode( $response->get_data() ), true );
};

// Photos.
$uuid = $sign_in( $ben );
$key = $key_of( mcp_data( 'file_send', $id + array( 'what' => 'photos' ) ) );
$answer = $run( $key, array( 'one.jpg' => mcp_picture(), 'large.jpg' => mcp_picture() . str_repeat( "\0", 9 * 1024 * 1024 ), 'notes.txt' => 'hello', 'phone.heic' => 'x' ), $status );
itinerary_same( array( 200, 'photo', 'photo' ), array( $status, $answer['files'][0]['kind'] ?? $answer, $answer['files'][1]['kind'] ?? $answer ), 'photos arrive, also those larger than one part' );
itinerary_assert( str_contains( $answer['files'][2]['error'], 'JPEG' ) && str_contains( $answer['files'][3]['error'], 'HEIC' ), 'other files are explained' );
itinerary_same( array( (string) $ben, (string) $id['tour_id'] ), array( itinerary_value( "SELECT user_id FROM {$wpdb->prefix}ct_media WHERE id = %d", $answer['files'][0]['photo_id'] ), itinerary_value( "SELECT tour_id FROM {$wpdb->prefix}ct_media WHERE id = %d", $answer['files'][0]['photo_id'] ) ), 'they belong to the person and the tour' );
itinerary_same( array(), glob( get_temp_dir() . 'ct-part*' ), 'no parts are left behind' );

$run( $key, null, $status );
itinerary_same( 401, $status, 'a key for sending fetches nothing' );
$run( str_repeat( 'a', 40 ), array( 'one.jpg' => mcp_picture() ), $status );
itinerary_same( 401, $status, 'a made-up key does not work' );
$run( '', array( 'one.jpg' => mcp_picture() ), $status );
itinerary_same( 401, $status, 'neither does none' );
$run( $key, array_fill_keys( array_map( static fn( $number ) => "{$number}.txt", range( 1, 47 ) ), 'x' ), $status );
itinerary_same( 413, $status, '4 of the 50 files are used up' );
$run( $key, array(), $status );
itinerary_same( 400, $status, 'an empty form is explained' );
update_option( 'ct_mcp_access', 'read' );
$run( $key, array( 'one.jpg' => mcp_picture() ), $status );
itinerary_same( 403, $status, 'a site that lets assistants only read takes nothing' );
update_option( 'ct_mcp_access', 'full' );
WP_Application_Passwords::delete_application_password( $ben, $uuid );
$run( $key, array( 'one.jpg' => mcp_picture() ), $status );
itinerary_same( 401, $status, 'the key ends with the password' );

$sign_in( $ben );
$key = $key_of( mcp_data( 'file_send', $id + array( 'what' => 'photos' ) ) );
$name = 'ct_mcp_file_' . substr( hash( 'sha256', $key ), 0, 40 );
set_transient( $name, array( 'until' => time() - 1 ) + get_transient( $name ), 60 );
$run( $key, array( 'one.jpg' => mcp_picture() ), $status );
itinerary_same( 401, $status, 'and after 15 minutes' );
itinerary_same( 0, get_current_user_id(), 'nobody was signed in' );

// Who may.
$sign_in( $cleo );
itinerary_same( array( 'rest_forbidden', 'forbidden' ), array( mcp_error( 'file_send', $id + array( 'what' => 'photos' ) ), mcp_error( 'file_fetch', $id + array( 'what' => 'programme_text' ) ) ), 'somebody who does not see the tour gets no key' );
$sign_in( $ben );
itinerary_same( array( 'forbidden', 'forbidden', 'rest_forbidden' ), array( mcp_error( 'file_send', array( 'what' => 'tour' ) ), mcp_error( 'file_fetch', $id + array( 'what' => 'tour' ) ), mcp_error( 'file_send', $id + array( 'what' => 'help_picture', 'help_picture' => 'x' ) ) ), 'a traveller gets none for what belongs to organisers' );
$programme = mcp_data( 'file_fetch', $id + array( 'what' => 'programme_pdf' ) );
itinerary_assert( str_ends_with( $programme['command'], "-o 'tour-files.pdf'" ), 'but one for the programme' );

// A tour as a file, out and in again.
$sign_in( 1 );
$exported = $run( $key_of( mcp_data( 'file_fetch', $id + array( 'what' => 'tour' ) ) ), null, $status );
itinerary_same( array( 200, 'Files' ), array( $status, $exported['tour']['name'] ), 'an administrator fetches a whole tour' );
$sign_in( 1 );
$key = $key_of( mcp_data( 'file_send', array( 'what' => 'tour' ) ) );
$made = $run( $key, array( 'tour.json' => wp_json_encode( $exported ) ), $status )['files'][0];
itinerary_assert( isset( $made['tour_id'] ) && $made['tour_id'] !== $id['tour_id'], 'and makes a new one from it: ' . wp_json_encode( $made ) );
itinerary_assert( str_contains( $run( $key, array( 'tour.json' => 'not json' ) )['files'][0]['error'], 'not a tour' ), 'another file is refused' );

fwrite( STDOUT, "MCP file checks passed.\n" );
