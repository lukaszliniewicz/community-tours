<?php
/** Administrators hear about what stops the tours from working; nobody else does. */
require __DIR__ . '/support/platform-wp-stubs.php';

function notice() {
    ob_start();
    do_action( 'admin_notices' );
    return ob_get_clean();
}

$site->is_admin = true;
$site->options['permalink_structure'] = '/%postname%/';
check( '' === notice(), 'a working folder needs no notice' );

rmdir( COMMUNITY_TOUR_PRIVATE_MEDIA_DIR );
file_put_contents( COMMUNITY_TOUR_PRIVATE_MEDIA_DIR, 'A file where the folder should be.' );

$notice = notice();
check( str_contains( $notice, 'cannot save photos' ), 'the notice says what is wrong' );
check( str_contains( $notice, COMMUNITY_TOUR_PRIVATE_MEDIA_DIR ), 'the notice names the folder' );

$site->options['permalink_structure'] = '';
check( str_contains( notice(), 'Permalinks' ), 'so does a site without addresses for the tours' );

$site->screen = 'edit-post';
check( '' === notice(), 'the notice stays off unrelated screens' );
$site->screen = 'dashboard';
$site->is_admin = false;
check( '' === notice(), 'people who cannot fix it do not see server paths' );

echo "Notices for administrators passed.\n";
