<?php
/**
 * Deletes the plugin, in a real WordPress: once with the tours kept, once with everything removed.
 */

declare( strict_types=1 );

putenv( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR=' . sys_get_temp_dir() . '/community-tour-uninstall-' . getmypid() );
$photos = getenv( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR' );
require __DIR__ . '/support/itinerary-support.php';
$foreign_options = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" );
itinerary_start_plugin();

// Every option the code uses is one that the uninstaller knows.
$known = ( new ReflectionClassConstant( Community_Tour_Uninstaller::class, 'OPTIONS' ) )->getValue();
$known[] = Community_Tour_Uninstaller::DELETE_DATA_OPTION;
$sources = array( dirname( __DIR__ ) . '/community-tour.php' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/includes', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
    $sources[] = $file->getPathname();
}
$used = array();
foreach ( $sources as $source ) {
    if ( str_ends_with( $source, '.php' ) ) {
        $code = file_get_contents( $source );
        preg_match_all( "/(?:get|add|update|delete)_option\(\s*'(ct_[a-z_]+)'/", $code, $direct );
        preg_match_all( "/const [A-Z_]*OPTION = '(ct_[a-z_]+)'/", $code, $constants );
        $used = array_merge( $used, $direct[1], $constants[1] );
    }
}
itinerary_assert( count( $used ) > 50, 'the options were found in the code' );
itinerary_same( array(), array_values( array_diff( array_unique( $used ), $known ) ), 'no option is forgotten' );

$added = itinerary_rest( 'POST', '/tours/import', array( 'example' => true ) );
$member = wp_insert_user( array( 'user_login' => 'member', 'user_pass' => 'member' ) );
itinerary_rest( 'POST', '/settings', array( 'pwa_enable' => 1, 'create_directory_page' => true, 'tour_creators' => array( $member ), 'docs_heading' => 'Help' ), $status );
itinerary_same( 200, $status, 'the settings are saved' );
update_user_meta( $member, "ct_share_token_{$added['tour_id']}", 'secret' );
update_option( 'ct_notify_job_1', array( 'waiting' ) );
// Another website on this server keeps its photos in the same folder, and has an option that looks like one of ours.
mkdir( "{$photos}/tour_1/0123456789abcdef0123456789abcdef", 0777, true );
file_put_contents( "{$photos}/tour_1/0123456789abcdef0123456789abcdef/original.jpg", 'theirs' );
update_option( 'ct_another_plugin', 'theirs' );
// An upload that no tour uses, in the folder that was used before.
$wpdb->insert( "{$wpdb->prefix}ct_media", array( 'tour_id' => 0, 'file_url' => content_url( 'uploads/community-tour/unused.jpg' ), 'mime_type' => 'image/jpeg' ) );
mkdir( WP_CONTENT_DIR . '/uploads/community-tour' );
file_put_contents( WP_CONTENT_DIR . '/uploads/community-tour/unused.jpg', 'old' );

$files = static function () use ( $photos ): int {
    $all = array_filter( iterator_to_array( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $photos, FilesystemIterator::SKIP_DOTS ) ) ), 'is_file' );
    return count( $all );
};
$tables = static fn(): int => count( $wpdb->get_col( "SHOW TABLES LIKE '%\\_ct\\_%'" ) );
$before = array( $files(), $tables() );
itinerary_assert( $before[0] > 12 && count( Community_Tour_Activator::schema() ) === $before[1], 'there are photos and tables: ' . wp_json_encode( $before ) );

define( 'WP_UNINSTALL_PLUGIN', 'community-tour/community-tour.php' );
require dirname( __DIR__ ) . '/uninstall.php';
itinerary_same( $before, array( $files(), $tables() ), 'the tours stay unless somebody chose otherwise' );
itinerary_same( 'Help', get_option( 'ct_docs_heading' ), 'and so do the settings' );

itinerary_rest( 'POST', '/settings', array( 'delete_data' => 'false' ) );
itinerary_same( 0, itinerary_rest( 'GET', '/settings' )['delete_data'], 'the word "false" is no yes' );
itinerary_rest( 'POST', '/settings', array( 'delete_data' => true ) );
itinerary_same( 1, itinerary_rest( 'GET', '/settings' )['delete_data'], 'an administrator chooses to delete everything' );

// While the photos cannot be reached, nothing that leads to them is lost.
rename( $photos, "{$photos}-away" );
Community_Tour_Uninstaller::run();
rename( "{$photos}-away", $photos );
itinerary_same( array( $before, '1' ), array( array( $files(), $tables() ), (string) get_option( 'ct_delete_data' ) ), 'a folder that is not there stops the removal' );

Community_Tour_Uninstaller::run();
itinerary_same( 0, $tables(), 'the tables are gone' );
itinerary_same( array( "{$photos}/tour_1/0123456789abcdef0123456789abcdef/original.jpg" ), glob( "{$photos}/*/*/*" ), 'the photos too, but not those of the other website' );
itinerary_same( array(), array_diff( glob( "{$photos}/*" ), array( "{$photos}/tour_1" ) ), 'and no empty folders stay' );
itinerary_assert( ! file_exists( WP_CONTENT_DIR . '/uploads/community-tour' ), 'nor the folder that was used before' );
$left = array_filter(
    array_diff( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" ), $foreign_options ),
    static fn( $name ) => 1 === preg_match( '/^(ct_|community_tour)/', $name )
);
itinerary_same( array( 'ct_another_plugin' ), array_values( $left ), 'of the options only that of another plugin is left' );
wp_cache_flush();
itinerary_same( '', get_user_meta( $member, "ct_share_token_{$added['tour_id']}", true ), 'nobody keeps a link to share' );
itinerary_assert( ! user_can( $member, 'create_community_tours' ), 'or the right to create tours' );

unlink( "{$photos}/tour_1/0123456789abcdef0123456789abcdef/original.jpg" );
rmdir( "{$photos}/tour_1/0123456789abcdef0123456789abcdef" );
rmdir( "{$photos}/tour_1" );
rmdir( $photos );
echo "Uninstall checks passed.\n";
