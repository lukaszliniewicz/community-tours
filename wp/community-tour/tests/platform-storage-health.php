<?php
/** Administrators hear about a photo folder that cannot be written; nobody else does. */
require __DIR__ . '/support/platform-wp-stubs.php';

function notice() {
    ob_start();
    do_action( 'admin_notices' );
    return ob_get_clean();
}
function site_health() {
    $tests = apply_filters( 'site_status_tests', array( 'direct' => array(), 'async' => array() ) );
    return $tests['direct']['community_tour_photo_storage']['test']();
}

$site->is_admin = true;
check( '' === notice() && 'good' === site_health()['status'], 'a working folder needs no notice' );

rmdir( COMMUNITY_TOUR_PRIVATE_MEDIA_DIR );
file_put_contents( COMMUNITY_TOUR_PRIVATE_MEDIA_DIR, 'A file where the folder should be.' );

$notice = notice();
check( str_contains( $notice, 'cannot save photos' ), 'the notice says what is wrong' );
check( str_contains( $notice, COMMUNITY_TOUR_PRIVATE_MEDIA_DIR ), 'the notice names the folder' );
check( 'critical' === site_health()['status'], 'Site Health reports the problem' );

$site->screen = 'edit-post';
check( '' === notice(), 'the notice stays off unrelated screens' );
$site->screen = 'dashboard';
$site->is_admin = false;
check( '' === notice(), 'people who cannot fix it do not see server paths' );

echo "Photo storage warnings passed.\n";
