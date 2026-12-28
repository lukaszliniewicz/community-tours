<?php

declare(strict_types=1);

$source = (string) file_get_contents(
    dirname( __DIR__ ) . '/includes/controllers/class-upload-controller.php'
);
$docs_source = (string) file_get_contents(
    dirname( __DIR__ ) . '/includes/services/class-docs-media-service.php'
);
$plugin_source = (string) file_get_contents(
    dirname( __DIR__ ) . '/community-tour.php'
);
$safe_http_source = (string) file_get_contents(
    dirname( __DIR__ ) . '/includes/services/class-safe-http-client.php'
);
$activator_source = (string) file_get_contents(
    dirname( __DIR__ ) . '/includes/class-community-tour-activator.php'
);

$failures = [];
if ( ! preg_match(
    '/function\s+sideload_media\b.*community_tour_fetch_safe_public_resource\s*\(/s',
    $source
) ) {
    $failures[] = 'member media sideload uses the standalone-compatible safe public-resource boundary';
}
if ( preg_match(
    '/function\s+sideload_media\b.*wp_(?:safe_)?remote_get\s*\(/s',
    $source
) ) {
    $failures[] = 'member media sideload no longer uses a buffering WordPress HTTP call';
}
if ( ! preg_match(
    '/maximum_bytes.*content_types.*image\\/\\*.*video\\/\\*/s',
    $source
) ) {
    $failures[] = 'member media sideload declares byte and media-type bounds';
}
if ( ! preg_match(
    "/function\\s+sideload_media\\b.*get_param\\(\\s*'attachment_id'\\s*\\).*get_post_type\\(\\s*\\\$attachment_id\\s*\\).*current_user_can\\(\\s*'read_post',\\s*\\\$attachment_id\\s*\\).*wp_get_attachment_url\\(\\s*\\\$attachment_id\\s*\\).*get_attached_file\\(\\s*\\\$attachment_id\\s*\\)/s",
    $source
) ) {
    $failures[] = 'WP Gallery imports bind to a readable canonical WordPress attachment';
}
if (
    ! preg_match( '/MAX_BULK_SIDELOAD_ITEMS\s*=\s*[1-9]\d?/', $source )
    || ! preg_match( '/function\s+bulk_sideload_media\b.*count\s*\(\s*\$urls\s*\).*MAX_BULK_SIDELOAD_ITEMS.*is_string\s*\(\s*\$url\s*\).*wp_parse_url\s*\(\s*\$url\s*\)/s', $source )
) {
    $failures[] = 'bulk media sideloads enforce an item cap and validate each URL shape before work begins';
}
if ( ! preg_match(
    '/function\s+copy_attachment_media\b.*community_tour_fetch_safe_public_resource\s*\(/s',
    $docs_source
) ) {
    $failures[] = 'offloaded WordPress attachments use the standalone-compatible safe public-resource boundary';
}
if ( preg_match(
    '/function\s+copy_attachment_media\b.*\bdownload_url\s*\(/s',
    $docs_source
) ) {
    $failures[] = 'offloaded WordPress attachments no longer use redirect-following downloads';
}
if ( ! preg_match(
    '/function\s+copy_attachment_media\b.*maximum_bytes.*content_types.*allowed_docs_media_mime_types\s*\(/s',
    $docs_source
) ) {
    $failures[] = 'offloaded WordPress attachment downloads declare byte and exact non-SVG media-type bounds';
}
if (
    ! str_contains( $plugin_source, "includes/services/class-safe-http-client.php" )
    || ! str_contains( $safe_http_source, "function community_tour_fetch_safe_public_resource" )
    || ! str_contains( $safe_http_source, "function_exists( 'iarf_fetch_safe_public_resource' )" )
) {
    $failures[] = 'the plugin loads a local safe client while preferring the IARF platform helper';
}
if (
    ! str_contains( $safe_http_source, 'CURLOPT_RESOLVE' )
    || ! str_contains( $safe_http_source, 'CURLOPT_FOLLOWLOCATION  => false' )
    || ! str_contains( $safe_http_source, 'is_public_address' )
) {
    $failures[] = 'the standalone client pins validated DNS and revalidates redirects';
}
if (
    str_contains( $activator_source, 'migrate_wp_media_to_custom' )
    || str_contains( $activator_source, 'copy_file_to_custom_dir' )
) {
    $failures[] = 'activation no longer copies URL-derived legacy paths into public plugin storage';
}
if ( preg_match( '/basedir[\'"]?\]\s*\.\s*\$relative_path/', $activator_source ) ) {
    $failures[] = 'activation contains no uploads-path concatenation derived from stored URLs';
}

if ( $failures !== [] ) {
    fwrite( STDERR, "Community Tour safe-HTTP integration contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Community Tour safe-HTTP integration contract passed (13 checks).\n";
