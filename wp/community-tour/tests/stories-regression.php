<?php
/**
 * Runs the real story controller and services against an in-memory database.
 *
 * php -d extension=pdo_sqlite tests/stories-regression.php
 */
declare(strict_types=1);

require __DIR__ . '/support/translation-stubs.php';

if ( ! in_array( 'sqlite', PDO::getAvailableDrivers(), true ) ) {
    fwrite( STDERR, "FAIL: this test needs the pdo_sqlite extension\n" );
    exit( 1 );
}

define( 'ABSPATH', sys_get_temp_dir() . '/ct-stories-test/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

class WP_Error {
    public function __construct( private $code = '', private $message = '', private $data = null ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class Stories_Test_Response {
    public $headers = array();
    public function __construct( public $data ) {}
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}

class Stories_Test_Request implements ArrayAccess {
    public function __construct( private array $params, private array $headers = array() ) {}
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function has_param( $key ) { return array_key_exists( $key, $this->params ); }
    public function get_header( $key ) { return $this->headers[ strtolower( $key ) ] ?? null; }
    public function get_body() { return ''; }
    public function offsetExists( $key ): bool { return isset( $this->params[ $key ] ); }
    public function offsetGet( $key ): mixed { return $this->params[ $key ] ?? null; }
    public function offsetSet( $key, $value ): void { $this->params[ $key ] = $value; }
    public function offsetUnset( $key ): void { unset( $this->params[ $key ] ); }
}

/** The part of wpdb the story code uses, on SQLite. */
class Stories_Test_Database {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $fail_next_write_on = '';
    private $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
    }
    public function prepare( $sql, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        return preg_replace_callback(
            '/%[dsf]/',
            function ( $match ) use ( &$args ) {
                $value = array_shift( $args );
                return match ( $match[0] ) {
                    '%d' => (string) (int) $value,
                    '%f' => (string) (float) $value,
                    default => $this->pdo->quote( (string) $value ),
                };
            },
            $sql
        );
    }
    public function esc_like( $text ) { return addcslashes( $text, '_%\\' ); }
    public function query( $sql ) {
        if ( 'START TRANSACTION' === $sql ) {
            return $this->pdo->beginTransaction();
        }
        if ( 'COMMIT' === $sql ) {
            return $this->pdo->commit();
        }
        if ( 'ROLLBACK' === $sql ) {
            return $this->pdo->rollBack();
        }
        if ( '' !== $this->fail_next_write_on && str_starts_with( $sql, $this->fail_next_write_on ) ) {
            $this->fail_next_write_on = '';
            return false;
        }
        return $this->pdo->exec( $sql );
    }
    public function get_results( $sql, $output = 'OBJECT' ) {
        $statement = $this->pdo->query( str_replace( ' FOR UPDATE', '', $sql ) );
        return $statement->fetchAll( ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ );
    }
    public function get_row( $sql, $output = 'OBJECT' ) { return $this->get_results( $sql, $output )[0] ?? null; }
    public function get_col( $sql ) { return array_map( static fn( $row ) => reset( $row ), $this->get_results( $sql, ARRAY_A ) ); }
    public function get_var( $sql ) { return $this->get_col( $sql )[0] ?? null; }
    public function insert( $table, $data ) {
        $written = $this->query(
            "INSERT INTO {$table} (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'literal' ), $data ) ) . ')'
        );
        $this->insert_id = $written ? (int) $this->pdo->lastInsertId() : 0;
        return $written;
    }
    public function update( $table, $data, $where ) {
        return $this->query( "UPDATE {$table} SET " . $this->pairs( $data, ', ' ) . ' WHERE ' . $this->pairs( $where, ' AND ' ) );
    }
    public function delete( $table, $where ) { return $this->query( "DELETE FROM {$table} WHERE " . $this->pairs( $where, ' AND ' ) ); }
    private function pairs( $data, $glue ) {
        return implode( $glue, array_map( fn( $key ) => $key . ' = ' . $this->literal( $data[ $key ] ), array_keys( $data ) ) );
    }
    private function literal( $value ) { return null === $value ? 'NULL' : ( is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value ) ); }
}

class Community_Tour_BuddyPress {
    public static $calls = array();
    public static function post_story_activity( $story_id, $actor_id = 0, $options = array() ) { self::$calls[] = array( 'post', (int) $story_id ); }
    public static function delete_story_activity( $story_id ) { self::$calls[] = array( 'delete', (int) $story_id ); }
    public static function sync_story_activity( $story_id, $add_missing = false ) { self::$calls[] = array( 'sync', (int) $story_id, $add_missing ); }
}

class Community_Tour_Notification_Service {
    public static $mentions = array();
    public static $new_stories = array();
    public function send_mention_notifications( $usernames, $tour_id, $stop_id, $story_id, $full_text = '', $actor_id = null ) {
        self::$mentions[] = array( 'story' => (int) $story_id, 'users' => $usernames );
    }
    public function send_new_story_notifications( $story_id, $actor_id ) { self::$new_stories[] = (int) $story_id; }
    public function send_reply_notification( $story_id, $actor_id ) {}
    public function delete_story_notifications( $story_id ) {}
}

$stories_test_users = array(
    1 => 'editor',
    2 => 'author',
    3 => 'visitor',
    4 => 'outsider',
);
$stories_test_user_id = 0;

function wp_basename( $path, $suffix = '' ) { return basename( $path, $suffix ); }
function stories_test_user( $id ) {
    global $stories_test_users;
    return isset( $stories_test_users[ $id ] )
        ? (object) array(
            'ID'            => $id,
            'user_login'    => $stories_test_users[ $id ],
            'user_nicename' => $stories_test_users[ $id ],
            'display_name'  => ucfirst( $stories_test_users[ $id ] ),
        )
        : false;
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function wp_parse_id_list( $ids ) { return array_unique( array_map( 'absint', $ids ) ); }
function get_current_user_id() { global $stories_test_user_id; return $stories_test_user_id; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function current_user_can( $capability, ...$args ) { return false; }
function user_can( $user_id, $capability ) { return false; }
function get_userdata( $id ) { return stories_test_user( (int) $id ); }
function get_user_by( $field, $value ) {
    global $stories_test_users;
    return stories_test_user( 'id' === $field ? (int) $value : (int) array_search( $value, $stories_test_users, true ) );
}
function get_bloginfo( $show = '' ) { return 'UTF-8'; }
function get_avatar_url( $id, $args = array() ) { return ''; }
function get_author_posts_url( $id ) { return 'https://example.test/author/' . $id; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function rest_ensure_response( $data ) { return new Stories_Test_Response( $data ); }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function wp_upload_dir() { return array( 'basedir' => ABSPATH . 'uploads', 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => '' ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_kses_post( $value ) { return (string) $value; }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_title( $value ) { return sanitize_key( $value ); }
function sanitize_user( $value, $strict = false ) { return $value; }
function sanitize_hex_color( $value ) { return preg_match( '/^#[0-9a-f]{3,6}$/i', (string) $value ) ? $value : null; }
function esc_url_raw( $value ) { return (string) $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value ); }
function apply_filters( $hook, $value ) { return $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function untrailingslashit( $path ) { return rtrim( $path, '/\\' ); }
function get_option( $key, $default = false ) { return $default; }
function wp_salt( $scheme = 'auth' ) { return 'salt'; }
function wp_cache_get( $key, $group = '' ) { return false; }
function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) { return true; }
function community_tour_rate_limit_request( $bucket, $limit, $window ) { return community_tour_rate_limit_identity( $bucket, 'client', $limit, $window ); }
function community_tour_rate_limit_identity( $bucket, $identity, $limit, $window ) {
    $exhausted = $GLOBALS['exhausted_limit'] ?? '';
    return $bucket === $exhausted ? new WP_Error( 'rate_limited', 'Too many requests.', array( 'status' => 429 ) ) : false;
}

require_once __DIR__ . '/../includes/services/class-media-storage.php';
require_once __DIR__ . '/../includes/services/class-media-derivative-service.php';
require_once __DIR__ . '/../includes/controllers/class-story-controller.php';

$wpdb = new Stories_Test_Database();
$wpdb->query( "CREATE TABLE wp_ct_tours (id INTEGER PRIMARY KEY, name TEXT, visibility TEXT, interaction_mode TEXT, participant_mode TEXT, allowed_editors TEXT, allowed_participants TEXT, share_token TEXT, token_links_enabled INTEGER, bp_integration INTEGER DEFAULT 0, bp_group_id INTEGER DEFAULT 0, loading_bg_url TEXT, loading_icon_url TEXT, description TEXT, documents TEXT, content_sections TEXT)" );
$wpdb->query( 'CREATE TABLE wp_ct_tour_days (id INTEGER PRIMARY KEY, tour_id INTEGER, image_url TEXT, description TEXT)' );
$wpdb->query( 'CREATE TABLE wp_ct_tour_stops (id INTEGER PRIMARY KEY, tour_id INTEGER, image_url TEXT, media TEXT, description TEXT, documents TEXT, content_sections TEXT)' );
$wpdb->query( "CREATE TABLE wp_ct_stories (id INTEGER PRIMARY KEY AUTOINCREMENT, tour_id INTEGER, stop_id INTEGER, parent_id INTEGER DEFAULT 0, user_id INTEGER, content TEXT, photo_url TEXT, media TEXT, visibility TEXT DEFAULT 'tour', lat REAL, lng REAL, rating INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)" );
$wpdb->query( 'CREATE TABLE wp_ct_story_likes (id INTEGER PRIMARY KEY AUTOINCREMENT, story_id INTEGER, user_id INTEGER)' );
$wpdb->query( 'CREATE TABLE wp_ct_story_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, story_id INTEGER, tour_id INTEGER, user_id INTEGER, reason TEXT, announced INTEGER DEFAULT 0, created_at TEXT)' );
$wpdb->query( 'CREATE TABLE wp_ct_media (id INTEGER PRIMARY KEY, tour_id INTEGER, file_name TEXT, file_url TEXT, mime_type TEXT, user_id INTEGER, metadata TEXT, attribution TEXT, is_protected INTEGER DEFAULT 0)' );
$wpdb->query( "INSERT INTO wp_ct_tours (id, name, visibility, interaction_mode, participant_mode, allowed_editors, allowed_participants, share_token, token_links_enabled) VALUES (1, 'Tour', 'public', 'participants_only', 'select_users', '1', '2', '', 1), (2, 'Private', 'participants_only', 'logged_in', 'select_users', '1', '2', 'secret', 1)" );
$wpdb->query( 'INSERT INTO wp_ct_tour_stops (id, tour_id) VALUES (10, 1), (11, 1), (12, 1), (20, 2)' );
foreach ( range( 1, 9 ) as $media_id ) {
    // Uploaded by the author, outside any tour: an editor may not reference these.
    $wpdb->insert( 'wp_ct_media', array( 'id' => $media_id, 'tour_id' => 0, 'file_name' => "p{$media_id}.jpg", 'file_url' => "https://example.test/files/p{$media_id}.jpg", 'mime_type' => 'image/jpeg', 'user_id' => 2 ) );
}

$controller = new Community_Tour_Story_Controller();

function check( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}
function same( $expected, $actual, string $message ): void {
    check( $expected === $actual, $message . ' | expected=' . var_export( $expected, true ) . ' actual=' . var_export( is_wp_error( $actual ) ? $actual->get_error_message() : $actual, true ) );
}
function as_user( int $id ): void {
    $GLOBALS['stories_test_user_id'] = $id;
}
function photo( int $id, array $extra = array() ): array {
    return array_merge( array( 'id' => $id, 'media_id' => $id, 'url' => "https://example.test/files/p{$id}.jpg", 'type' => 'image' ), $extra );
}
function add_story( array $fields ): int {
    global $wpdb;
    $fields['media'] = json_encode( $fields['media'] ?? array() );
    $wpdb->insert( 'wp_ct_stories', array_merge( array( 'tour_id' => 1, 'stop_id' => 10, 'user_id' => 2, 'content' => '', 'photo_url' => '' ), $fields ) );
    return $wpdb->insert_id;
}
function story_row( int $id ) {
    global $wpdb;
    return $wpdb->get_row( "SELECT * FROM wp_ct_stories WHERE id = {$id}", ARRAY_A );
}
function media_ids( $row ): array {
    return array_column( json_decode( $row['media'], true ), 'media_id' );
}
function status_of( $result ): int {
    return is_wp_error( $result ) ? (int) $result->get_error_data()['status'] : 200;
}
function count_stories(): int {
    global $wpdb;
    return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_ct_stories' );
}
function move( int $story_id, array $params ) {
    global $controller;
    return $controller->move_story_media( new Stories_Test_Request( array_merge( array( 'id' => $story_id ), $params ) ) );
}

// Moving a photo: the chosen one, whatever position the client saw it in.
as_user( 1 );
$story = add_story( array( 'content' => '<p>Three photos</p>', 'media' => array( photo( 1 ), photo( 2 ), photo( 3 ) ), 'created_at' => '2026-05-01 10:00:00', 'visibility' => 'participants_only' ) );
$result = move( $story, array( 'media_index' => 0, 'media_id' => 3, 'target_stop_id' => 11 ) );
same( 200, status_of( $result ), 'an editor can move a photo' );
same( array( 1, 2 ), media_ids( story_row( $story ) ), 'only the chosen photo leaves the story' );
$moved = story_row( (int) $result->data['story_id'] );
same( array( 3 ), media_ids( $moved ), 'the chosen photo arrives' );
same( '2', $moved['user_id'], 'a photo moved by an editor still belongs to its author' );
same( 'participants_only', $moved['visibility'], 'a moved photo keeps its visibility' );
same( '2026-05-01 10:00:00', $moved['created_at'], 'a moved photo keeps its date' );
same( '11', $moved['stop_id'], 'the photo is at the chosen stop' );
$before = story_row( $story );
same( 409, status_of( move( $story, array( 'media_index' => 0, 'media_id' => 9, 'target_stop_id' => 12 ) ) ), 'a photo that is no longer in the story is refused' );
same( 400, status_of( move( $story, array( 'media_index' => 0, 'target_stop_id' => 12 ) ) ), 'a position alone does not identify a photo' );
same( $before, story_row( $story ), 'a refused move changes nothing' );

$unregistered = add_story( array( 'content' => 'text', 'media' => array( array( 'url' => 'https://example.test/old/a.jpg', 'type' => 'image' ), array( 'url' => 'https://example.test/old/b.jpg', 'type' => 'image' ) ) ) );
move( $unregistered, array( 'media_index' => 0, 'media_url' => 'https://example.test/old/b-large.jpg?v=2', 'target_stop_id' => 12 ) );
same( 'https://example.test/old/a.jpg', json_decode( story_row( $unregistered )['media'], true )[0]['url'], 'photos without an id are found by address' );

// Moving the only photo takes the story, its replies and its likes along.
$only = add_story( array( 'content' => '<p></p>', 'media' => array( photo( 4 ) ) ) );
$reply = add_story( array( 'parent_id' => $only, 'user_id' => 3, 'content' => 'Lovely' ) );
$wpdb->insert( 'wp_ct_story_likes', array( 'story_id' => $only, 'user_id' => 3 ) );
same( 200, status_of( move( $only, array( 'media_id' => 4, 'target_stop_id' => 12 ) ) ), 'the only photo can be moved' );
same( '12', story_row( $only )['stop_id'] ?? 'deleted', 'the story itself moves with its only photo' );
same( '12', story_row( $reply )['stop_id'] ?? 'deleted', 'replies move with it' );
same( '1', $wpdb->get_var( "SELECT COUNT(*) FROM wp_ct_story_likes WHERE story_id = {$only}" ), 'likes survive' );
same( '2', story_row( $only )['user_id'], 'the story keeps its author' );

// A commenter may not use a move to publish a story.
as_user( 3 );
$reply_with_photos = add_story( array( 'parent_id' => $only, 'user_id' => 3, 'content' => 'x', 'media' => array( photo( 5 ), photo( 6 ) ) ) );
$count = count_stories();
same( 400, status_of( move( $reply_with_photos, array( 'media_id' => 5, 'target_stop_id' => 11 ) ) ), 'photos cannot leave a reply' );
$own = add_story( array( 'user_id' => 3, 'content' => 'x', 'media' => array( photo( 5 ), photo( 6 ) ) ) );
same( 403, status_of( move( $own, array( 'media_id' => 5, 'target_stop_id' => 11 ) ) ), 'someone who may not post cannot create a story by moving' );
same( $count + 1, count_stories(), 'no story was created' );

// A write that fails half-way leaves both stories as they were.
as_user( 2 );
$half = add_story( array( 'content' => 'text', 'media' => array( photo( 7 ), photo( 8 ) ) ) );
$wpdb->query( 'DELETE FROM wp_ct_stories WHERE stop_id = 12 AND user_id = 2' );
$count = count_stories();
$wpdb->fail_next_write_on = 'UPDATE';
same( 500, status_of( move( $half, array( 'media_id' => 7, 'target_stop_id' => 12 ) ) ), 'a failed write is reported' );
same( $count, count_stories(), 'a failed move leaves no copy behind' );
same( array( 7, 8 ), media_ids( story_row( $half ) ), 'a failed move keeps the photo where it was' );

// Annotations are stored whole or refused.
$stroke = 'M 12.3456789 98.7654321';
for ( $i = 0; $i < 800; $i++ ) {
    $stroke .= sprintf( ' L %.10f %.10f', 100 + $i * 1.123456789, 200 + $i * 0.987654321 );
}
$annotated = photo( 1, array( 'annotations' => array( 'viewBox' => '0 0 4000 3000', 'elements' => array( array( 'type' => 'path', 'd' => $stroke ) ) ) ) );
$update = static fn( int $id, array $params ) => $controller->update_story( new Stories_Test_Request( array_merge( array( 'id' => $id ), $params ) ) );
same( 200, status_of( $update( $story, array( 'media' => array( $annotated, photo( 2 ) ) ) ) ), 'a long stroke is accepted' );
$stored = json_decode( story_row( $story )['media'], true )[0]['annotations']['elements'][0]['d'];
same( 800, substr_count( $stored, ' L ' ), 'every point of the stroke is stored' );
check( str_starts_with( $stored, 'M 12.3 98.8 L 100 200 ' ), 'points are rounded to a tenth' );
$before = story_row( $story );
foreach ( array(
    'an oversized drawing' => array( 'elements' => array( array( 'type' => 'path', 'd' => str_repeat( $stroke, 5 ) ) ) ),
    'too many drawings'    => array( 'elements' => array_fill( 0, 81, array( 'type' => 'rect', 'x' => 1, 'y' => 1, 'w' => 5, 'h' => 5 ) ) ),
    'an overlong label'    => array( 'elements' => array( array( 'type' => 'text', 'text' => str_repeat( 'é', 501 ) ) ) ),
) as $case => $annotations ) {
    same( 413, status_of( $update( $story, array( 'media' => array( photo( 1, array( 'annotations' => $annotations ) ), photo( 2 ) ) ) ) ), "{$case} is refused" );
    same( $before, story_row( $story ), "{$case} leaves the stored story alone" );
}

// Editing: nothing disappears, nothing is reported as saved when it was not.
as_user( 1 );
same( 200, status_of( $update( $story, array( 'content' => '<p>Typo fixed</p>', 'media' => array( photo( 1, array( 'caption' => 'New caption' ) ), photo( 2 ) ) ) ) ), "an editor can correct a participant's story" );
same( array( 1, 2 ), media_ids( story_row( $story ) ), "an editor's text fix keeps the author's photos" );
same( 'New caption', json_decode( story_row( $story )['media'], true )[0]['caption'], 'captions are updated' );
same( 400, status_of( $update( $story, array( 'media' => array( photo( 1 ), photo( 77 ) ) ) ) ), 'an unknown photo is refused, not dropped' );
same( 400, status_of( $update( $story, array( 'media' => array( photo( 1 ), photo( 9 ) ) ) ) ), "someone else's upload cannot be added to a story" );
same( array( 1, 2 ), media_ids( story_row( $story ) ), 'a refused edit changes nothing' );
same( 400, status_of( $update( $story, array( 'content' => "<p>&nbsp;</p><p>\u{00A0}</p>", 'media' => array() ) ) ), 'a story cannot be emptied' );
$update( $story, array( 'rating' => 999 ) );
same( '5', story_row( $story )['rating'], 'the rating limit applies to edits' );
$wpdb->fail_next_write_on = 'UPDATE';
same( 500, status_of( $update( $story, array( 'content' => 'Lost?' ) ) ), 'a failed update is reported' );

$root = add_story( array( 'content' => 'Root' ) );
$child = add_story( array( 'content' => 'Reply', 'parent_id' => $root, 'user_id' => 3 ) );
$update( $root, array( 'stop_id' => 11 ) );
same( '11', story_row( $child )['stop_id'], 'replies follow when a story changes stop' );
$update( $child, array( 'stop_id' => 10, 'content' => 'Reply, edited' ) );
same( array( '11', 'Reply, edited' ), array( story_row( $child )['stop_id'], story_row( $child )['content'] ), 'a reply stays with its story' );

Community_Tour_BuddyPress::$calls = array();
$update( $root, array( 'content' => 'Edited', 'visibility' => 'tour' ) );
$update( $root, array( 'visibility' => 'participants_only' ) );
$update( $root, array( 'visibility' => 'tour' ) );
same( array( array( 'sync', $root, false ), array( 'sync', $root, true ), array( 'sync', $root, true ) ), Community_Tour_BuddyPress::$calls, 'the activity is updated, and only added when the visibility really changes' );

// A rotation writes to the story as it is when the image is ready.
as_user( 2 );
$rotated = add_story( array( 'content' => 'text', 'media' => array( photo( 1 ), photo( 2 ) ) ) );
$slow_upload_service = new class( $rotated ) {
    public function __construct( private int $story_id ) {}
    public function rotate_image_by_url( $url, $angle, $media_id, $tour_id ) {
        global $wpdb;
        $wpdb->update( 'wp_ct_stories', array( 'media' => json_encode( array( photo( 2 ), photo( 3 ) ) ) ), array( 'id' => $this->story_id ) );
        return array( 'url' => 'turned.jpg', 'thumb_url' => '', 'large_url' => '', 'rotatedAt' => '1' );
    }
};
$media_service = new Community_Tour_Story_Media_Service( $slow_upload_service, new Community_Tour_Story_Write_Policy() );
$result = $media_service->rotate_story_media( new Stories_Test_Request( array( 'id' => $rotated, 'media_index' => 0, 'media_id' => 2, 'angle' => 90 ) ) );
same( 200, status_of( $result ), 'a photo can be rotated' );
$turned = json_decode( story_row( $rotated )['media'], true );
same( array( 2, 3 ), array_column( $turned, 'media_id' ), 'an edit made during a rotation survives it' );
same( array( 'turned.jpg', 'https://example.test/files/p3.jpg' ), array_column( $turned, 'url' ), 'only the chosen photo is turned' );

// Posting.
$post = static fn( array $params ) => $controller->create_stop_story( new Stories_Test_Request( array_merge( array( 'id' => 10 ), $params ) ) );
foreach ( array( '', '<p></p>', '<p>&nbsp;</p>', "<p><br></p>\n<p> </p>" ) as $blank ) {
    same( 400, status_of( $post( array( 'content' => $blank, 'media' => array() ) ) ), 'a blank story is refused: ' . $blank );
}
$wpdb->fail_next_write_on = 'INSERT';
same( 500, status_of( $post( array( 'content' => 'Hello', 'media' => array() ) ) ), 'a story that was not stored is not reported as posted' );
$result = $post( array( 'content' => 'Late reply', 'media' => array(), 'parent_id' => $root ) );
same( '11', story_row( $result->data['id'] )['stop_id'], 'a new reply takes the stop of its story' );

// A batch is posted whole, or not at all; each mentioned person hears once.
$batch = static fn( array $batches ) => $controller->create_batch_stories( new Stories_Test_Request( array( 'id' => 1, 'batches' => $batches ) ) );
Community_Tour_Notification_Service::$mentions = array();
Community_Tour_Notification_Service::$new_stories = array();
$result = $batch( array(
    array( 'content' => 'Private for @outsider and @editor', 'visibility' => 'participants_only' ),
    array( 'content' => 'Hello @outsider and @editor and @author', 'stop_id' => 10 ),
    array( 'content' => '<p></p>', 'media' => array() ),
    array( 'content' => 'Again @outsider', 'stop_id' => 11 ),
) );
same( 200, status_of( $result ), 'a batch is posted' );
same( 3, count( $result->data['ids'] ), 'blank entries of a batch are skipped' );
$ids = $result->data['ids'];
same( array( array( 'story' => $ids[0], 'users' => array( 'editor' ) ), array( 'story' => $ids[1], 'users' => array( 'outsider' ) ) ), Community_Tour_Notification_Service::$mentions, 'mentions in a batch reach each person once, only through a story they may read' );
same( array( $ids[1] ), Community_Tour_Notification_Service::$new_stories, 'followers hear about a story everyone may read' );
$count = count_stories();
$wpdb->query( "CREATE TRIGGER refuse BEFORE INSERT ON wp_ct_stories WHEN NEW.content = 'second' BEGIN SELECT RAISE(IGNORE); END" );
same( 500, status_of( $batch( array( array( 'content' => 'first' ), array( 'content' => 'second' ) ) ) ), 'a batch that fails half-way is reported' );
same( $count, count_stories(), 'nothing of a failed batch stays behind' );

// Reading: whole conversations, page by page, and one by id.
$wpdb->query( 'DELETE FROM wp_ct_stories' );
$oldest = add_story( array( 'content' => 'Oldest', 'created_at' => '2026-01-01 00:00:00', 'stop_id' => 12 ) );
$late_reply = add_story( array( 'content' => 'Reply left at another stop', 'parent_id' => $oldest, 'stop_id' => 10, 'created_at' => '2026-02-01 00:00:00' ) );
$hidden = add_story( array( 'content' => 'Hidden', 'visibility' => 'participants_only', 'created_at' => '2026-02-02 00:00:00', 'stop_id' => 12 ) );
$hidden_reply = add_story( array( 'content' => 'Hidden reply', 'parent_id' => $hidden, 'created_at' => '2026-02-03 00:00:00', 'stop_id' => 12 ) );
for ( $i = 0; $i < 60; $i++ ) {
    add_story( array( 'content' => "Story {$i}", 'created_at' => sprintf( '2026-03-01 00:%02d:00', $i ) ) );
}
as_user( 0 );
$tour_page = static fn( array $params ) => $controller->get_tour_stories( new Stories_Test_Request( array_merge( array( 'id' => 1 ), $params ) ) );
$first = $tour_page( array() );
same( array( 50, '1' ), array( count( $first->data ), $first->headers['X-Community-Tour-Has-More'] ), 'the first page is full and says there is more' );
$second = $tour_page( array( 'page' => 2 ) );
same( '0', $second->headers['X-Community-Tour-Has-More'], 'the last page says so' );
$contents = array_column( $second->data, 'content' );
check( in_array( 'Oldest', $contents, true ) && in_array( 'Reply left at another stop', $contents, true ), 'a story arrives together with its replies' );
check( ! in_array( 'Hidden', $contents, true ) && ! in_array( 'Hidden reply', $contents, true ), 'participants-only stories and their replies stay hidden' );
$stop = $controller->get_stop_stories( new Stories_Test_Request( array( 'id' => 12 ) ) );
same( array( $oldest, $late_reply ), array_column( $stop->data, 'id' ), 'a stop lists its stories with replies left behind by an old move' );
$thread = $tour_page( array( 'story' => $late_reply ) );
same( array( $oldest, $late_reply ), array_column( $thread->data, 'id' ), 'a link to an old reply opens its conversation' );
same( 404, status_of( $tour_page( array( 'story' => $hidden_reply ) ) ), 'a hidden conversation cannot be fetched by id' );
as_user( 2 );
same( array( $hidden, $hidden_reply ), array_column( $tour_page( array( 'story' => $hidden_reply ) )->data, 'id' ), 'a participant can open it' );
same( 404, status_of( $controller->get_tour_stories( new Stories_Test_Request( array( 'id' => 2, 'story' => $oldest ) ) ) ), 'a story is only served through its own tour' );

// Share links carry the visitor's own rights, no more.
as_user( 3 );
$private = array( 'id' => 2, 'content' => 'From a share link' );
same( 403, status_of( $controller->create_tour_story( new Stories_Test_Request( $private ) ) ), 'a private tour is closed without its link' );
same( 200, status_of( $controller->create_tour_story( new Stories_Test_Request( $private, array( 'x-community-tour-token' => 'secret' ) ) ) ), 'a signed-in visitor with the link may post where the tour allows it' );
as_user( 0 );
same( 403, status_of( $controller->create_tour_story( new Stories_Test_Request( $private, array( 'x-community-tour-token' => 'secret' ) ) ) ), 'the link alone never lets anyone write' );

// A saved batch opens with photos that load, but never unlocks someone else's.
as_user( 2 );
$wpdb->query( 'CREATE TABLE wp_ct_story_batch_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, tour_id INTEGER, user_id INTEGER, title TEXT, state TEXT, media_ids TEXT, created_at TEXT, updated_at TEXT)' );
$signer = new class() {
    public function sign_media_items_for_current_user( $items, $request, $tour_id ) {
        $own = array_filter( $items, static fn( $item ) => 1 === (int) $item['media_id'] );
        return array_values( array_map( static fn( $item ) => array_merge( $item, array( 'url' => $item['url'] . '?signed', 'thumb_url' => 'thumb?signed', 'caption' => 'not from here' ) ), $own ) );
    }
};
$drafts = new Community_Tour_Story_Draft_Service( new Community_Tour_Story_Write_Policy(), $signer );
$draft_file = static fn( int $media_id, $stop_id ) => array( 'id' => "file-{$media_id}", 'manualStopId' => $stop_id, 'uploadedMedia' => array( 'media_id' => $media_id, 'url' => "p{$media_id}.jpg", 'caption' => '' ) );
$wpdb->insert( 'wp_ct_story_batch_drafts', array(
    'tour_id' => 1,
    'user_id' => 2,
    'title'   => 'Draft',
    'state'   => json_encode( array( 'files' => array( $draft_file( 1, 10 ), $draft_file( 9, 'unassigned' ), array( 'id' => 'not-uploaded', 'manualStopId' => null ) ), 'bucketMeta' => array() ) ),
) );
$draft = $drafts->get_draft( new Stories_Test_Request( array( 'draft_id' => $wpdb->insert_id ) ) )->data;
$files = $draft['state']['files'];
same( array( 'p1.jpg?signed', '', 'p9.jpg' ), array( $files[0]['uploadedMedia']['url'], $files[0]['uploadedMedia']['caption'], $files[1]['uploadedMedia']['url'] ), 'only photos the reader may use are signed, and the rest of the draft is untouched' );
same( 3, count( $files ), 'no file is dropped from the draft' );
same( 1, $draft['summary']['story_count'], 'a photo without a place yet does not count as a story' );

// Reading stays limited, for one visitor and for the whole site.
foreach ( array( 'story_read' => 'get_tour_stories', 'story_read_site' => 'get_tour_stories', 'stop_story_read' => 'get_stop_stories', 'stop_story_read_site' => 'get_stop_stories' ) as $bucket => $method ) {
    $GLOBALS['exhausted_limit'] = $bucket;
    same( 429, status_of( $controller->$method( new Stories_Test_Request( array( 'id' => 'get_tour_stories' === $method ? 1 : 12 ) ) ) ), "{$bucket} is limited" );
}
$GLOBALS['exhausted_limit'] = '';

// Older rows may be longer than what is accepted today.
$wpdb->insert( 'wp_ct_stories', array( 'tour_id' => 1, 'stop_id' => 12, 'user_id' => 2, 'content' => 'x' . str_repeat( '旅', 20000 ) ) );
$long = $controller->get_tour_stories( new Stories_Test_Request( array( 'id' => 1, 'story' => $wpdb->insert_id ) ) )->data[0];
check( mb_check_encoding( $long['content'], 'UTF-8' ) && strlen( $long['content'] ) > 49990, 'a shortened story does not end in half a character' );

echo "PASS: story regression checks\n";
