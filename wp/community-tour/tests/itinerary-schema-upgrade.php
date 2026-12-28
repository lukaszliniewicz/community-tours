<?php
/**
 * Upgrades a new 1.2.3 installation and a site shaped like one that has been in use for years.
 */

declare( strict_types=1 );

require __DIR__ . '/support/itinerary-support.php';
require dirname( __DIR__ ) . '/community-tour.php';

const ITINERARY_TABLES = array( 'ct_tours', 'ct_tour_days', 'ct_tour_stops', 'ct_stories', 'ct_route_legs', 'ct_media' );

function itinerary_drop_tables(): void {
    global $wpdb;
    $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
    foreach ( $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}ct\\_%'" ) as $table ) {
        $wpdb->query( "DROP TABLE {$table}" );
    }
    $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );
    delete_option( 'ct_db_version' );
    delete_option( 'ct_db_upgrade_failure' );
}

function itinerary_create_123_tables(): void {
    global $wpdb;
    foreach ( require __DIR__ . '/support/itinerary-schema-1.2.3.php' as $sql ) {
        itinerary_assert( false !== $wpdb->query( str_replace( '{prefix}', $wpdb->prefix, $sql ) ), 'create 1.2.3 tables: ' . $wpdb->last_error );
    }
}

/** 3 tours, 70 days, 156 stops, 153 route legs, 16 stories and 206 uploads, 57 of them unattached. */
function itinerary_fill_tables( bool $with_unattached_media ): void {
    global $wpdb;
    $prefix = $wpdb->prefix;
    foreach ( array( 1 => 'Kyōto 京都 "autumn"', 2 => "O'Connor's walk", 3 => 'Third' ) as $id => $name ) {
        $wpdb->insert( "{$prefix}ct_tours", array( 'id' => $id, 'name' => $name, 'slug' => "tour-{$id}", 'description' => str_repeat( '説明', 9000 ), 'timezone' => 'Asia/Tokyo' ) );
    }
    for ( $day = 1; $day <= 70; $day++ ) {
        $wpdb->insert( "{$prefix}ct_tour_days", array( 'id' => $day, 'tour_id' => $day <= 50 ? 1 : ( $day <= 60 ? 2 : 3 ), 'day_number' => $day, 'title' => "Day {$day}" ) );
    }
    for ( $stop = 1; $stop <= 156; $stop++ ) {
        $tour = $stop <= 122 ? 1 : ( $stop <= 140 ? 2 : 3 );
        $wpdb->insert( "{$prefix}ct_tour_stops", array( 'id' => $stop, 'tour_id' => $tour, 'day_id' => array( 1 => 1, 2 => 51, 3 => 61 )[ $tour ], 'step_number' => $stop, 'title' => "Stop {$stop} 寺", 'latitude' => 35.0, 'longitude' => 135.7, 'media' => '[{"url":"https:\/\/tours.test\/a.jpg"}]' ) );
        if ( ! in_array( $stop, array( 1, 123, 141 ), true ) ) {
            $wpdb->insert( "{$prefix}ct_route_legs", array( 'tour_id' => $tour, 'origin_stop_id' => $stop - 1, 'destination_stop_id' => $stop, 'mode' => 'osm_rail', 'geometry' => 'abc\\\\def' ) );
        }
    }
    for ( $story = 1; $story <= 16; $story++ ) {
        $wpdb->insert( "{$prefix}ct_stories", array( 'tour_id' => 1, 'stop_id' => $story, 'user_id' => 1, 'content' => "Story {$story}" ) );
    }
    for ( $media = 1; $media <= 206; $media++ ) {
        $tour = $with_unattached_media && $media <= 57 ? ( $media <= 20 ? null : 0 ) : 1;
        $wpdb->insert( "{$prefix}ct_media", array( 'tour_id' => $tour, 'file_name' => "{$media}.jpg", 'file_url' => "https://tours.test/{$media}.jpg", 'mime_type' => 'image/jpeg' ) );
    }
}

function itinerary_rows(): array {
    global $wpdb;
    $rows = array();
    foreach ( ITINERARY_TABLES as $table ) {
        $columns = 'ct_tours' === $table
            ? array_diff( $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}{$table}" ), array( 'revision' ) )
            : array( '*' );
        $rows[ $table ] = $wpdb->get_results( 'SELECT ' . implode( ', ', $columns ) . " FROM {$wpdb->prefix}{$table} ORDER BY id", ARRAY_A );
    }
    return $rows;
}

function itinerary_media_foreign_keys(): int {
    global $wpdb;
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$wpdb->prefix}ct_media' AND REFERENCED_TABLE_NAME IS NOT NULL" );
}

function itinerary_assert_current( string $shape ): void {
    global $wpdb;
    itinerary_same( 3, (int) get_option( 'ct_db_version' ), "{$shape}: the version is stored" );
    itinerary_same( false, get_option( 'ct_db_upgrade_failure' ), "{$shape}: no failure is recorded" );
    itinerary_same( 0, itinerary_media_foreign_keys(), "{$shape}: uploads have no foreign key" );
    itinerary_same( 1, $wpdb->insert( "{$wpdb->prefix}ct_media", array( 'tour_id' => 0, 'file_name' => 'x.jpg', 'file_url' => 'x', 'mime_type' => 'image/jpeg' ) ), "{$shape}: an unattached upload can be recorded" );
    foreach ( Community_Tour_Activator::schema() as $table => $definition ) {
        itinerary_same( array(), dbDelta( $definition, false ), "{$shape}: {$table} matches its definition" );
    }
}

itinerary_same( 7, has_action( 'init', array( 'Community_Tour_Activator', 'maybe_upgrade' ) ), 'a plugin update is followed by the upgrade without reactivation' );

// A new installation of 1.2.3, with every foreign key.
itinerary_drop_tables();
itinerary_create_123_tables();
itinerary_fill_tables( false );
itinerary_same( 1, itinerary_media_foreign_keys(), 'the 1.2.3 fixture has the foreign key on uploads' );
$before = itinerary_rows();
Community_Tour_Activator::maybe_upgrade();
itinerary_same( $before, itinerary_rows(), 'fresh 1.2.3: no row changes' );
itinerary_assert_current( 'fresh 1.2.3' );

// A long-lived site: uploads and days without foreign keys, unattached uploads stored as 0 and NULL.
$long_lived = static function (): array {
    global $wpdb;
    itinerary_drop_tables();
    itinerary_create_123_tables();
    $wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_media DROP FOREIGN KEY fk_ct_media_tour_id" );
    $wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_media MODIFY tour_id mediumint(9) NULL DEFAULT 0" );
    $wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_tour_days DROP FOREIGN KEY fk_ct_tour_days_tour_id" );
    $wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_tour_stops MODIFY location_name varchar(3000) DEFAULT NULL" );
    itinerary_fill_tables( true );
    $wpdb->query( "UPDATE {$wpdb->prefix}ct_tour_stops SET location_name = REPEAT( '駅', 2500 ) WHERE id = 7" );
    itinerary_same( '', $wpdb->last_error, 'fill the long-lived site' );
    return itinerary_rows();
};
$before = $long_lived();
itinerary_same( 57, count( array_filter( $before['ct_media'], static fn( $row ) => ! $row['tour_id'] ) ), 'the long-lived fixture has unattached uploads' );
Community_Tour_Activator::maybe_upgrade();
itinerary_same( $before, itinerary_rows(), 'long-lived site: no row changes and nothing is cut short' );
itinerary_same( array( '1', '1', '1' ), $wpdb->get_col( "SELECT revision FROM {$wpdb->prefix}ct_tours" ), 'every tour starts at revision 1' );
itinerary_same( 'varchar(3000)', $wpdb->get_row( "SHOW COLUMNS FROM {$wpdb->prefix}ct_tour_stops LIKE 'location_name'" )->Type, 'a column somebody widened stays wide' );
$wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_tour_stops MODIFY location_name varchar(500) DEFAULT NULL" );
itinerary_assert_current( 'long-lived site' );

// An upgrade that fails half way: the stops table cannot be altered.
$before = $long_lived();
$refuse = static fn( $query ) => preg_match( '/ALTER TABLE \S*ct_tour_stops/', $query ) ? 'ALTER TABLE no_such_table ADD x int' : $query;
add_filter( 'query', $refuse );
$wpdb->suppress_errors( true );
ini_set( 'error_log', WP_CONTENT_DIR . '/error.log' );
Community_Tour_Activator::maybe_upgrade();
itinerary_same( $before, itinerary_rows(), 'half-way failure: no row changes' );
itinerary_same( false, get_option( 'ct_db_version' ), 'half-way failure: the version is not stored' );
$failure = get_option( 'ct_db_upgrade_failure' );
itinerary_assert( str_contains( $failure['message'], 'ct_tour_stops' ), 'half-way failure: the message names the table' );
ob_start();
Community_Tour_Activator::show_upgrade_failure();
itinerary_assert( str_contains( (string) ob_get_clean(), 'Nothing has been deleted' ), 'half-way failure: administrators are told' );
remove_filter( 'query', $refuse );
Community_Tour_Activator::maybe_upgrade();
itinerary_same( false, get_option( 'ct_db_version' ), 'half-way failure: it is not retried on every request' );
update_option( 'ct_db_upgrade_failure', array( 'message' => 'x', 'retry_at' => time() - 1 ) );
Community_Tour_Activator::maybe_upgrade();
$wpdb->suppress_errors( false );
itinerary_same( $before, itinerary_rows(), 'the retry finishes without changing a row' );
$wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_tour_stops MODIFY location_name varchar(500) DEFAULT NULL" );
itinerary_assert_current( 'after the retry' );

// Version 1, as in 1.4 to 1.6, had no table for reports.
$wpdb->query( "DROP TABLE {$wpdb->prefix}ct_story_reports" );
update_option( 'ct_db_version', 1 );
$before = itinerary_rows();
Community_Tour_Activator::maybe_upgrade();
itinerary_same( $before, itinerary_rows(), 'version 1: no row changes' );
itinerary_assert_current( 'version 1' );

// Version 2, as in 1.7, had no announcements. Whoever had switched something off keeps that choice.
$wpdb->query( "DROP TABLE {$wpdb->prefix}ct_announcements" );
$wpdb->query( "ALTER TABLE {$wpdb->prefix}ct_user_notification_settings DROP COLUMN notify_announcements" );
$wpdb->query( "REPLACE INTO {$wpdb->prefix}ct_user_notification_settings (user_id, notify_likes) VALUES (77, 0)" );
update_option( 'ct_db_version', 2 );
Community_Tour_Activator::maybe_upgrade();
itinerary_assert_current( 'version 2' );
itinerary_same( array( 'user_id' => '77', 'notify_new_story' => '1', 'notify_mentions' => '1', 'notify_likes' => '0', 'notify_announcements' => '1' ), $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}ct_user_notification_settings WHERE user_id = 77", ARRAY_A ), 'version 2: announcements are on, likes stay off' );

// A new site starts empty, with foreign keys everywhere except on uploads.
itinerary_drop_tables();
Community_Tour_Activator::activate();
itinerary_same( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ct_tours" ), 'a new site has no demonstration tour' );
itinerary_same( '6', $wpdb->get_var( "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND TABLE_NAME LIKE '{$wpdb->prefix}ct%'" ), 'a new site gets its foreign keys' );
itinerary_assert_current( 'new site' );

fwrite( STDOUT, "Itinerary schema upgrade tests passed.\n" );
