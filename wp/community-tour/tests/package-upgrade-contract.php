<?php

function package_upgrade_contract_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "Package upgrade contract failed: {$message}\n" );
        exit( 1 );
    }
}

$plugin_root = dirname( __DIR__ );
$composer_json = json_decode(
    (string) file_get_contents( $plugin_root . '/composer.json' ),
    true
);
$composer_lock = json_decode(
    (string) file_get_contents( $plugin_root . '/composer.lock' ),
    true
);
$plugin_header = (string) file_get_contents( $plugin_root . '/community-tour.php' );
$push_service = (string) file_get_contents(
    $plugin_root . '/includes/services/class-push-service.php'
);

package_upgrade_contract_assert(
    is_array( $composer_json ) && is_array( $composer_lock ),
    'composer manifests are valid JSON'
);
package_upgrade_contract_assert(
    '>=8.2' === ( $composer_json['require']['php'] ?? null )
        && '8.2' === ( $composer_json['config']['platform']['php'] ?? null ),
    'the runtime and reproducible Composer platform both require PHP 8.2'
);
package_upgrade_contract_assert(
    '^10.1' === ( $composer_json['require']['minishlink/web-push'] ?? null ),
    'Web Push remains on the reviewed v10 release line'
);
package_upgrade_contract_assert(
    str_contains( $plugin_header, 'Requires PHP: 8.2' ),
    'WordPress advertises the same PHP requirement as Composer'
);
package_upgrade_contract_assert(
    str_contains( $push_service, '$webPush->setReuseVAPIDHeaders( true );' ),
    'Web Push reuses VAPID headers for a bounded multi-subscription flush'
);

$web_push_version = null;
foreach ( $composer_lock['packages'] ?? array() as $package ) {
    if ( 'minishlink/web-push' === ( $package['name'] ?? '' ) ) {
        $web_push_version = ltrim( (string) ( $package['version'] ?? '' ), 'v' );
        break;
    }
}
package_upgrade_contract_assert(
    null !== $web_push_version
        && version_compare( $web_push_version, '10.1.0', '>=' )
        && version_compare( $web_push_version, '11.0.0', '<' ),
    'the lock file resolves the reviewed Web Push v10.1+ implementation'
);

fwrite( STDOUT, "Community Tour package upgrade contract passed.\n" );
