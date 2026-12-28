<?php
/**
 * Photos and stories of the global $tour_id, for tests with a real WordPress.
 */

declare( strict_types=1 );

/** @return array{id:int, path:string, item:array} */
function story_test_photo( string $name, int $user_id, array $more = array(), string $folder_name = 'community-tour' ): array {
    global $wpdb, $tour_id;
    $folder = wp_upload_dir()['basedir'] . '/' . $folder_name;
    wp_mkdir_p( $folder );
    file_put_contents( "{$folder}/{$name}.jpg", $name );
    $url = wp_upload_dir()['baseurl'] . "/{$folder_name}/{$name}.jpg";
    $wpdb->insert( "{$wpdb->prefix}ct_media", $more + array( 'tour_id' => $tour_id, 'user_id' => $user_id, 'file_name' => "{$name}.jpg", 'file_url' => $url, 'mime_type' => 'image/jpeg' ) );

    return array( 'id' => $wpdb->insert_id, 'path' => "{$folder}/{$name}.jpg", 'item' => array( 'media_id' => $wpdb->insert_id, 'url' => $url, 'type' => 'image' ) );
}

function story_test_story( int $user_id, string $content, array $photos = array(), int $parent_id = 0 ): int {
    global $wpdb, $tour_id;
    $wpdb->insert( "{$wpdb->prefix}ct_stories", array( 'tour_id' => $tour_id, 'user_id' => $user_id, 'parent_id' => $parent_id, 'content' => $content, 'media' => wp_json_encode( array_column( $photos, 'item' ) ), 'lat' => 60.39, 'lng' => 5.32, 'rating' => 4 ) );

    return $wpdb->insert_id;
}
