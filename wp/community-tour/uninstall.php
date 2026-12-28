<?php
/**
 * Runs when an administrator deletes the plugin under Plugins. Turning it off does not come here.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

require_once __DIR__ . '/community-tour.php';

Community_Tour_Uninstaller::run();
