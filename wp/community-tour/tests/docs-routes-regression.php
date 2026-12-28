<?php
// Every documentation route, run through the real controller and services, so
// that a call to a method that does not exist fails here.
require __DIR__ . '/support/docs-wp-stubs.php';
require_once __DIR__ . '/../includes/services/class-media-storage.php';
require_once __DIR__ . '/../includes/services/class-docs-media-derivative-service.php';
require_once __DIR__ . '/../includes/controllers/class-docs-controller.php';

( new Community_Tour_Docs_Controller() )->register_routes();

function media_rows() { return $GLOBALS['wpdb']->tables['wp_ct_docs_media'] ?? array(); }
function slot( $document, $id ) {
    foreach ( $document['media'] as $item ) {
        if ( $item['placeholder_id'] === $id ) {
            return $item;
        }
    }
    return null;
}

// Reading writes nothing.
$document = call_route( 'GET', '/docs' );
check( str_contains( $document['markdown'], '{{media:viewer-tour-catalogue}}' ), 'the default guide is offered' );
check( 0 === $wpdb->changes, 'GET /docs does not write to the database' );
check( isset( call_route( 'GET', '/docs/public' )['parts'][0]['markdown'] ), 'GET /docs/public works' );

$missing = call_route( 'POST', '/docs' );
check( is_wp_error( $missing ) && 'missing_markdown' === $missing->get_error_code(), 'a save without text is refused' );
check( 0 === $wpdb->changes, 'and changes nothing' );

// Backslashes, underscores and pipes survive.
$text  = "# Guide\n\nC:\\temp\\new and \\*literal\\*\n\n{{media:step_1 | caption=\"Tap | swipe\"}}\n\n{{media:clip}}\n";
$saved = call_route( 'POST', '/docs', array( 'markdown' => $text, 'base_revision' => $document['revision'] ) );
check( ! is_wp_error( $saved ) && $saved['markdown'] === $text, 'markdown is stored exactly as sent' );
check( 'Tap | swipe' === slot( $saved, 'step_1' )['caption'], 'a pipe inside a quoted caption is kept' );

// Upload: the copy from the WordPress library, and the direct upload path as far as PHP allows outside a web server.
$source = ABSPATH . 'wp-content/uploads/shot.png';
file_put_contents( $source, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' ) );
$posts[50] = new WP_Post( array( 'ID' => 50, 'post_type' => 'attachment', 'file' => $source ) );
$item = call_route( 'POST', '/docs/media', array( 'placeholder_id' => 'step_1', 'attachment_id' => 50, 'caption' => 'First step' ) );
check( ! is_wp_error( $item ) && '' !== $item['file_url'], 'media is copied into a slot' );
$stored = str_replace( 'https://example.test/wp-content/uploads', ABSPATH . 'wp-content/uploads', $item['file_url'] );
check( is_file( $stored ), 'the file is on disk' );
$direct = call_route( 'POST', '/docs/media', array( 'placeholder_id' => 'clip' ), array( 'file' => array( 'tmp_name' => $source, 'name' => 'a.png', 'size' => 10 ) ) );
check( is_wp_error( $direct ) && 'invalid_upload' === $direct->get_error_code(), 'direct upload validates the upload' );

// Details typed in the slot are not reverted by the token on the next read or save.
$updated = call_route( 'PUT', '/docs/media/' . $item['id'], array(
    'caption'     => 'My own caption',
    'alt_text'    => str_repeat( 'é', 400 ),
    'annotations' => array( 'viewBox' => '0 0 10 10', 'elements' => array( array( 'id' => 'a', 'type' => 'path', 'd' => 'M 0 0' . str_repeat( ' L 1.234567 2.345678', 1000 ) ) ) ),
) );
check( ! is_wp_error( $updated ) && 'My own caption' === $updated['caption'], 'PUT saves the caption' );
check( 255 === mb_strlen( $updated['alt_text'] ) && mb_check_encoding( $updated['alt_text'], 'UTF-8' ), 'long alt text is cut to the column, by character' );
check( str_ends_with( $updated['annotations']['elements'][0]['d'], 'L 1.234567 2.345678' ), 'a long freehand stroke is kept whole' );
$saved = call_route( 'POST', '/docs', array( 'markdown' => $text . "\nMore.\n", 'base_revision' => $saved['revision'] ) );
check( 'My own caption' === slot( $saved, 'step_1' )['caption'], 'an unchanged token does not overwrite the slot' );
check( 'My own caption' === slot( call_route( 'GET', '/docs' ), 'step_1' )['caption'], 'nor does reading' );
$retitled = str_replace( 'Tap | swipe', 'Changed in the text', $saved['markdown'] );
$saved    = call_route( 'POST', '/docs', array( 'markdown' => $retitled, 'base_revision' => $saved['revision'] ) );
check( 'Changed in the text' === slot( $saved, 'step_1' )['caption'], 'a token edited in the text updates the slot' );

$public = call_route( 'GET', '/docs/public' )['parts'][0]['media'];
check( 1 === count( $public ) && ! array_diff( array_keys( $public[0] ), array( 'placeholder_id', 'file_url', 'thumb_url', 'card_url', 'large_url', 'hero_url', 'mime_type', 'alt_text', 'caption', 'poster_url', 'annotations' ) ), 'readers get only public fields' );
check( 2 === count( call_route( 'GET', '/docs/media' ) ), 'GET /docs/media lists the slots' );
check( str_contains( call_route( 'GET', '/docs/export' )['export'], 'My own' ) || str_contains( call_route( 'GET', '/docs/export' )['export'], 'Changed in the text' ), 'export works' );

// A stale save is refused; a browser that sends no revision still saves.
$stale = call_route( 'POST', '/docs', array( 'markdown' => 'Mine', 'base_revision' => $document['revision'] ) );
check( is_wp_error( $stale ) && 409 === $stale->get_error_data()['status'], 'a stale save gets 409' );
check( call_route( 'GET', '/docs' )['markdown'] === $retitled, 'and the other text stays' );

// Removing the tokens keeps the slot and its file until someone deletes it.
$saved = call_route( 'POST', '/docs', array( 'markdown' => "# Guide\n" ) );
check( ! is_wp_error( $saved ), 'an old editor without a revision can save' );
check( is_file( $stored ) && slot( $saved, 'step_1' ) && ! isset( $saved['pruned_media'] ), 'saving deletes no files or slots' );
$gone = call_route( 'DELETE', '/docs/media/' . $item['id'] );
check( ! is_wp_error( $gone ) && ! is_file( $stored ) && 1 === count( media_rows() ), 'deleting an unused slot removes file and slot' );

// Deleting from a slot the page still uses empties it.
call_route( 'POST', '/docs', array( 'markdown' => '{{media:kept}}' ) );
$kept  = call_route( 'POST', '/docs/media', array( 'placeholder_id' => 'kept', 'attachment_id' => 50 ) );
$empty = call_route( 'DELETE', '/docs/media/' . $kept['id'] );
check( '' === $empty['file_url'] && 'kept' === $empty['placeholder_id'] && 2 === count( media_rows() ), 'a used slot is emptied, not removed' );

// Tour help: URLs handed to the editor are signed after every change, so images load without a nonce.
$tour  = array( 'scope' => 'tour', 'tour_id' => 7 );
call_route( 'POST', '/docs', $tour + array( 'markdown' => '{{media:map}}' ) );
$item = call_route( 'POST', '/docs/media', $tour + array( 'placeholder_id' => 'map', 'attachment_id' => 50 ) );
check( ! is_wp_error( $item ) && str_contains( $item['file_url'], 'ct_media_sig' ), 'upload returns a signed URL' );
$item = call_route( 'PUT', '/docs/media/' . $item['id'], array( 'caption' => 'x' ) );
check( str_contains( $item['file_url'], 'ct_media_sig' ), 'update returns a signed URL' );
$saved = call_route( 'POST', '/docs', $tour + array( 'markdown' => "{{media:map}}\n" ) );
check( str_contains( $saved['media'][0]['file_url'], 'ct_media_sig' ), 'save returns signed URLs' );
call_route( 'DELETE', '/docs/media/' . $item['id'] );

echo "Documentation route checks passed.\n";
