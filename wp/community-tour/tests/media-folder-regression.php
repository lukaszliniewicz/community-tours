<?php

declare(strict_types=1);

require __DIR__ . '/support/media-harness.php';

global $wpdb;
$wpdb->insert( 'wp_ct_tours', array( 'id' => 10 ) );
$GLOBALS['ct_user'] = 1;
$root = $GLOBALS['ct_root'];
$default = $root . '/home/community-tour-private';
$option = Community_Tour_Protected_Local_Media_Storage::FALLBACK_OPTION;

// A folder cannot be created where a file has its name, which stands in for a
// host that does not let PHP write there.
$block = static function( string $path ): void {
    ct_remove_tree( $path );
    file_put_contents( $path, '' );
};
$reset = static function() use ( $wpdb, $default, $option, $root ): void {
    $wpdb->query( 'DELETE FROM wp_ct_media' );
    $GLOBALS['ct_options'] = array();
    ct_remove_tree( $default );
    foreach ( array_merge( glob( $root . '/home/site/community-tour-private-*' ), glob( ABSPATH . 'wp-content/uploads/community-tour-private-*' ) ) as $folder ) {
        ct_remove_tree( $folder );
    }
};

// The live site: the default folder works, so nothing is chosen or moved.
$photo = ct_add_photo( 1, 10 );
$path = Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $photo['media_id'] ) );
ct_assert( ct_private_root() === $default && 0 === strpos( $path, $default . '/tour_10/' ), 'the default folder is used when it can be created' );
ct_assert( true === Community_Tour_Media_Storage::check_storage() && false === get_option( $option ), 'no other folder is chosen' );
ct_assert( 'good' === Community_Tour_Media_Storage::site_health_test()['status'], 'Site Health is content' );

// Its folder is away for a moment, for example an unmounted disk. The photos
// must be found again afterwards, so nothing else may take its place.
rename( $default, $default . '-away' );
$block( $default );
$missing = Community_Tour_Media_Storage::check_storage();
ct_assert_error( $missing, 'private_media_root_unwritable', 507, 'a missing folder is reported' );
ct_assert( $default === $missing->get_error_data()['path'] && false !== strpos( $missing->get_error_message(), $default ), 'with its path (ui-6)' );
ct_assert( false !== strpos( $missing->get_error_message(), 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR' ), 'and what to do' );
ct_assert( $default === ct_private_root() && false === get_option( $option ), 'a site with photos never changes its folder' );
$health = Community_Tour_Media_Storage::site_health_test();
ct_assert( 'critical' === $health['status'] && false !== strpos( $health['description'], $default ), 'Site Health says the same' );
unlink( $default );
rename( $default . '-away', $default );
ct_assert( $path === Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $photo['media_id'] ) ), 'then everything is where it was' );

// The website moves and only part of the folder comes along. The folder works, so nobody would notice.
rename( $path, $path . '-old' );
$health = Community_Tour_Media_Storage::site_health_test();
ct_assert( 'critical' === $health['status'] && false !== strpos( $health['description'], 'files of 1 photos' ) && false !== strpos( $health['description'], $default ), 'Site Health counts the photos without a file and names the folder' );
rename( $path . '-old', $path );
ct_assert( 'good' === Community_Tour_Media_Storage::site_health_test()['status'], 'and is content when they are back' );

// Ordinary hosting: only the folder beside the website can be written to.
$reset();
$block( $default );
ct_assert( true === Community_Tour_Media_Storage::check_storage(), 'another folder is found' );
$beside = ct_private_root();
ct_assert( 1 === preg_match( '#^' . preg_quote( $root, '#' ) . '/home/site/community-tour-private-[a-f0-9]{16}$#', $beside ), 'outside the website, under a name nobody can guess' );
$photo = ct_add_photo( 1, 10 );
$path = Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $photo['media_id'] ) );
ct_assert( 0 === strpos( $path, $beside . '/' ), 'photos go there' );
ct_assert( $beside === ct_private_root(), 'and later requests agree' );

// The default folder is there, but somebody else's: a command that ran as root made it.
$reset();
mkdir( $default, 0555, true );
if ( ! is_writable( $default ) ) {
    ct_assert( true === Community_Tour_Media_Storage::check_storage() && $default !== ct_private_root(), 'another folder is used instead' );
    $photo = ct_add_photo( 1, 10 );
    ct_assert( 0 === strpos( Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $photo['media_id'] ) ), ct_private_root() . '/' ), 'photos go there as well' );
}
chmod( $default, 0755 );
$reset();
$block( $default );
Community_Tour_Media_Storage::check_storage();
$beside = ct_private_root();
$photo = ct_add_photo( 1, 10 );
$path = Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $photo['media_id'] ) );

// An administrator sets a folder afterwards.
$chosen = $root . '/chosen';
$use_chosen = false;
add_filter( 'community_tour_private_media_root', static function( $folder ) use ( &$use_chosen, $chosen ) {
    return $use_chosen ? $chosen : $folder;
} );
$use_chosen = true;
$newer = ct_add_photo( 1, 10 );
ct_assert( 0 === strpos( Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $newer['media_id'] ) ), $chosen . '/' ), 'the setting wins' );
ct_assert( $path === Community_Tour_Media_Storage::source_path_for_row( ct_media_row( $photo['media_id'] ) ), 'earlier photos are still found' );
$use_chosen = false;

// WordPress in a folder of a larger website: beside it is not private, so only
// the uploads folder is left, and only if the web server keeps it closed.
$_SERVER['DOCUMENT_ROOT'] = $root . '/home/site';
$answers = static function( string $url ) {
    $file = str_replace( 'https://example.test/', ABSPATH, $url );
    return array( 'body' => is_file( $file ) ? file_get_contents( $file ) : '' );
};
$reset();
$block( $default );
$GLOBALS['ct_remote_get'] = $answers;
$open = Community_Tour_Media_Storage::check_storage();
ct_assert_error( $open, 'private_media_root_unwritable', 507, 'a folder that the web can open is refused' );
ct_assert( array() === glob( ABSPATH . 'wp-content/uploads/community-tour-private-*' ), 'and removed again' );

$reset();
$block( $default );
$GLOBALS['ct_remote_get'] = static fn() => array( 'body' => 'Forbidden' );
ct_assert( true === Community_Tour_Media_Storage::check_storage(), 'a folder that the web server keeps closed is accepted' );
ct_assert( is_file( ct_private_root() . '/.htaccess' ) && 0 === strpos( ct_private_root(), ABSPATH . 'wp-content/uploads/' ), 'inside uploads' );

// The site moves to a web server that ignores .htaccess.
$GLOBALS['ct_remote_get'] = $answers;
ct_assert( 'critical' === Community_Tour_Media_Storage::site_health_test()['status'], 'Site Health tests it again' );
ct_assert_error( Community_Tour_Media_Storage::check_storage(), 'private_media_root_public', 507, 'and no more photos are put there' );

// What the people on the tour read.
$GLOBALS['ct_user'] = 7;
$answer = ( new Community_Tour_Upload_Service() )->finalize_media_file( ct_temporary_file( ct_photo() ), 'a.jpg', 10 );
ct_assert( is_wp_error( $answer ) && 507 === $answer->get_error_data()['status'], 'saving a photo fails with a status that says why' );
ct_assert( false === strpos( $answer->get_error_message(), $root ) && false !== strpos( $answer->get_error_message(), 'tell the organiser' ), 'in words for a traveller, without paths' );

fwrite( STDOUT, "PASS: media folder checks\n" );
