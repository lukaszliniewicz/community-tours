<?php
/**
 * Just enough WordPress to run the notification code against a real database
 * (SQLite). Mail is recorded instead of sent and push goes to a stub handler.
 */

declare(strict_types=1);

if ( ! extension_loaded( 'pdo_sqlite' ) ) {
    passthru( escapeshellarg( PHP_BINARY ) . ' -d extension=pdo_sqlite ' . escapeshellarg( $_SERVER['SCRIPT_FILENAME'] ), $code );
    exit( $code );
}

error_reporting( E_ALL & ~E_DEPRECATED );
ini_set( 'display_errors', 'stderr' );
ini_set( 'error_log', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null' );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'YEAR_IN_SECONDS', 31536000 );

$GLOBALS['t'] = array(
    'options' => array(), 'users' => array(), 'meta' => array(), 'cron' => array(), 'mail' => array(),
    'mail_works' => true, 'current_user' => 0, 'rates' => array(), 'bp_activity' => array(), 'hooks' => array(),
);

function check( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

class WP_Error {
    public function __construct( public $code = '', public $message = '', public $data = null ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
class WP_User {
    public function __construct( public $ID, public $user_login, public $user_nicename, public $display_name, public $user_email, public $nickname = '' ) {}
}
class WP_REST_Request implements ArrayAccess {
    public function __construct( private array $params = array() ) {}
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
    public function get_header( $name ) { return null; }
    public function get_json_params() { return $this->params; }
    public function offsetExists( $o ): bool { return isset( $this->params[ $o ] ); }
    public function offsetGet( $o ): mixed { return $this->params[ $o ] ?? null; }
    public function offsetSet( $o, $v ): void { $this->params[ $o ] = $v; }
    public function offsetUnset( $o ): void { unset( $this->params[ $o ] ); }
}
class WP_User_Query {
    private array $ids = array();
    public function __construct( array $args ) {
        $needle = strtolower( trim( $args['search'] ?? '', '*' ) );
        foreach ( $GLOBALS['t']['users'] as $user ) {
            if ( isset( $args['include'] ) && ! in_array( $user->ID, $args['include'], true ) ) {
                continue;
            }
            $hit = '' === $needle;
            foreach ( $args['search_columns'] ?? array() as $column ) {
                $hit = $hit || str_contains( strtolower( $user->$column ), $needle );
            }
            if ( $hit && count( $this->ids ) < $args['number'] ) {
                $this->ids[] = $user->ID;
            }
        }
    }
    public function get_results() { return $this->ids; }
}

function add_user( $id, $login, $nicename, $name = null, $email = null ) {
    $GLOBALS['t']['users'][ $id ] = new WP_User( $id, $login, $nicename, $name ?? ucfirst( $nicename ), $email ?? "u{$id}@example.test" );
}
function get_userdata( $id ) { return $GLOBALS['t']['users'][ (int) $id ] ?? false; }
function get_user_by( $field, $value ) {
    $property = array( 'id' => 'ID', 'login' => 'user_login', 'slug' => 'user_nicename' )[ $field ];
    foreach ( $GLOBALS['t']['users'] as $user ) {
        if ( 0 === strcasecmp( (string) $user->$property, (string) $value ) ) {
            return $user;
        }
    }
    return false;
}
function get_users( $args ) {
    if ( isset( $args['meta_key'] ) ) {
        foreach ( $GLOBALS['t']['meta'] as $id => $meta ) {
            if ( ( $meta[ $args['meta_key'] ] ?? null ) === $args['meta_value'] ) {
                return array( $id );
            }
        }
        return array();
    }
    if ( 'administrator' === ( $args['role'] ?? '' ) ) {
        return array( 1 );
    }
    return array_values( array_filter( array_map( 'get_userdata', $args['include'] ) ) );
}
function get_user_meta( $id, $key ) { return $GLOBALS['t']['meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['t']['meta'][ $id ][ $key ] = $value; }
function delete_user_meta( $id, $key ) { unset( $GLOBALS['t']['meta'][ $id ][ $key ] ); }
function get_current_user_id() { return $GLOBALS['t']['current_user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can( $id, $capability ) { return 1 === (int) $id; }
function current_user_can( $capability ) { return 1 === get_current_user_id(); }
function get_avatar_url( $id ) { return "https://example.test/avatar/{$id}"; }
function get_author_posts_url( $id ) { return 'https://example.test/author/' . get_userdata( $id )->user_nicename . '/'; }
function cache_users( $ids ) {}

function __( $text ) { return $text; }
function _n( $one, $many, $n ) { return 1 === $n ? $one : $many; }
function esc_html__( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url ) { return esc_html( $url ); }
function esc_url_raw( $url ) { return (string) $url; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_title( $value ) {
    $value = strtolower( strtr( (string) $value, array( 'é' => 'e', 'ó' => 'o', '.' => '-', ' ' => '-' ) ) );
    return trim( preg_replace( '/[^a-z0-9_\-]/', '', $value ), '-' );
}
function sanitize_user( $value ) { return trim( (string) $value ); }
function wp_check_invalid_utf8( $value ) { return mb_check_encoding( $value, 'UTF-8' ) ? $value : ''; }
function make_clickable( $value ) { return preg_replace( '~https?://[^\s<]+~', '<a href="$0">$0</a>', $value ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_specialchars_decode( $value ) { return $value; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_list_pluck( $rows, $field ) { return array_column( $rows, $field ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return $value; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function rest_ensure_response( $data ) {
    return new class( $data ) {
        public function __construct( public $data ) {}
        public function header( $name, $value ) {}
    };
}
function rest_sanitize_boolean( $value ) { return is_string( $value ) ? ! in_array( strtolower( $value ), array( '', 'false', '0' ), true ) : (bool) $value; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function add_action( $hook, $callback ) { $GLOBALS['t']['hooks'][ $hook ][] = $callback; }
function add_filter( $hook, $callback ) { add_action( $hook, $callback ); }
function apply_filters( $hook, $value ) {
    foreach ( $GLOBALS['t']['hooks'][ $hook ] ?? array() as $callback ) {
        $value = $callback( $value );
    }
    return $value;
}
function get_site_icon_url( $size = 512 ) { return ''; }
function plugins_url( $path, $file ) { return 'https://example.test/wp-content/plugins/community-tour/' . $path; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg( $args, $url ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
function get_bloginfo() { return 'UTF-8'; }
function wp_salt() { return 'test-salt'; }
function wp_generate_uuid4() { return bin2hex( random_bytes( 16 ) ); }
function wp_generate_password() { return bin2hex( random_bytes( 12 ) ); }
function get_option( $name, $default = false ) {
    return $GLOBALS['t']['options'][ $name ] ?? array( 'date_format' => 'j F Y', 'time_format' => 'H:i' )[ $name ] ?? $default;
}
function add_option( $name, $value ) { $GLOBALS['t']['options'][ $name ] = $value; return true; }
function update_option( $name, $value ) { $GLOBALS['t']['options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['t']['options'][ $name ] ); }
function wp_date( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function current_time() { return gmdate( 'Y-m-d H:i:s' ); }
function wp_parse_id_list( $list ) { return array_unique( array_map( 'absint', is_array( $list ) ? $list : preg_split( '/[\s,]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY ) ) ); }
function wp_mail( $to, $subject, $message, $headers = array() ) {
    if ( 'dies' === $GLOBALS['t']['mail_works'] ) {
        throw new RuntimeException( 'The mail server hangs up.' );
    }
    if ( $GLOBALS['t']['mail_works'] ) {
        $GLOBALS['t']['mail'][] = compact( 'to', 'subject', 'message', 'headers' );
    }
    return $GLOBALS['t']['mail_works'];
}
function wp_next_scheduled( $hook, $args = array() ) {
    $times = array();
    foreach ( $GLOBALS['t']['cron'] as $event ) {
        if ( $event['hook'] === $hook && $event['args'] === $args ) {
            $times[] = $event['time'];
        }
    }
    return $times ? min( $times ) : false;
}
function wp_schedule_single_event( $time, $hook, $args = array() ) { $GLOBALS['t']['cron'][] = compact( 'time', 'hook', 'args' ); return true; }
function wp_schedule_event( $time, $recurrence, $hook ) { return wp_schedule_single_event( $time, $hook ); }
/** Runs the events of one hook as cron does: each is removed before it runs. */
function run_cron( $hook, $callback ) {
    $due = array_filter( $GLOBALS['t']['cron'], fn( $event ) => $event['hook'] === $hook );
    $GLOBALS['t']['cron'] = array_values( array_filter( $GLOBALS['t']['cron'], fn( $event ) => $event['hook'] !== $hook ) );
    foreach ( $due as $event ) {
        $callback( ...$event['args'] );
    }
    return count( $due );
}
function iarf_rate_limit_identity( $bucket, $identity, $limit ) {
    $key = $bucket . '|' . $identity;
    $GLOBALS['t']['rates'][ $key ] = ( $GLOBALS['t']['rates'][ $key ] ?? 0 ) + 1;
    return $GLOBALS['t']['rates'][ $key ] > $limit ? new WP_Error( 'rate_limited', 'Slow down', array( 'status' => 429 ) ) : false;
}

class Test_WPDB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public PDO $db;

    public function __construct() {
        $this->db = new PDO( 'sqlite::memory:' );
        $this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->db->sqliteCreateFunction( 'UNIX_TIMESTAMP', fn( $v ) => strtotime( $v . ' UTC' ) );
        $this->db->sqliteCreateFunction( 'ct_left', fn( $v, $n ) => null === $v ? null : mb_substr( $v, 0, $n ) );
        $this->db->sqliteCreateFunction( 'FIND_IN_SET', fn( $v, $set ) => in_array( (string) $v, explode( ',', (string) $set ), true ) ? 1 : 0 );
    }
    private function quote( $value ) { return null === $value ? 'NULL' : ( is_int( $value ) || is_float( $value ) ? (string) $value : $this->db->quote( (string) $value ) ); }
    public function prepare( $sql, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        return preg_replace_callback( '/%([dsf])/', function( $m ) use ( &$args ) {
            $value = array_shift( $args );
            return 'd' === $m[1] ? (string) (int) $value : ( 'f' === $m[1] ? (string) (float) $value : $this->db->quote( (string) $value ) );
        }, $sql );
    }
    public function esc_like( $value ) { return $value; }
    private function run( $sql ) {
        $sql = preg_replace( "/SHOW TABLES LIKE ('[^']*')/", "SELECT name FROM sqlite_master WHERE name = $1", $sql );
        $sql = str_replace( array( 'INSERT IGNORE', 'LEFT(', 'START TRANSACTION', ' FOR UPDATE' ), array( 'INSERT OR IGNORE', 'ct_left(', 'BEGIN', '' ), $sql );
        return $this->db->query( $sql );
    }
    public function query( $sql ) { return $this->run( $sql )->rowCount(); }
    public function get_results( $sql, $output = null ) { return $this->run( $sql )->fetchAll( ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ ); }
    public function get_row( $sql, $output = null ) { return $this->get_results( $sql, $output )[0] ?? null; }
    public function get_col( $sql ) { return $this->run( $sql )->fetchAll( PDO::FETCH_COLUMN ); }
    public function get_var( $sql ) { $row = $this->run( $sql )->fetch( PDO::FETCH_NUM ); return $row ? $row[0] : null; }
    private function conditions( $where ) {
        return implode( ' AND ', array_map( fn( $k, $v ) => null === $v ? "$k IS NULL" : "$k = " . $this->quote( $v ), array_keys( $where ), $where ) );
    }
    public $insert_id = 0;
    public function insert( $table, $data ) {
        $rows = $this->query( "INSERT INTO $table (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'quote' ), $data ) ) . ')' );
        $this->insert_id = (int) $this->db->lastInsertId();
        return $rows;
    }
    public function update( $table, $data, $where ) {
        $set = implode( ', ', array_map( fn( $k, $v ) => "$k = " . $this->quote( $v ), array_keys( $data ), $data ) );
        return $this->query( "UPDATE $table SET $set WHERE " . $this->conditions( $where ) );
    }
    public function delete( $table, $where ) { return $this->query( "DELETE FROM $table WHERE " . $this->conditions( $where ) ); }
}

$GLOBALS['wpdb'] = $wpdb = new Test_WPDB();
foreach ( array(
    'ct_tours' => "id INTEGER PRIMARY KEY, slug TEXT DEFAULT 'tour', name TEXT DEFAULT 'Japan', visibility TEXT DEFAULT 'public', interaction_mode TEXT DEFAULT 'logged_in', participant_mode TEXT DEFAULT 'select_users', allowed_editors TEXT DEFAULT '', allowed_participants TEXT DEFAULT '', bp_integration INT DEFAULT 0, bp_group_id INT DEFAULT 0, bp_activity_enabled INT DEFAULT 1, bp_activity_main_feed_override INT DEFAULT 0, loading_bg_url TEXT",
    'ct_tour_stops' => 'id INTEGER PRIMARY KEY, tour_id INT, title TEXT, location_name TEXT, image_url TEXT, sort_order INT',
    'ct_stories' => "id INTEGER PRIMARY KEY, tour_id INT, stop_id INT DEFAULT 0, parent_id INT DEFAULT 0, user_id INT, content TEXT DEFAULT '', photo_url TEXT, media TEXT, visibility TEXT DEFAULT 'tour', lat REAL, lng REAL, rating INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP",
    'ct_story_likes' => 'id INTEGER PRIMARY KEY, story_id INT, user_id INT',
    'ct_story_reports' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, story_id INT, tour_id INT, user_id INT, reason TEXT, announced INT DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP',
    'ct_tour_bookmarks' => 'id INTEGER PRIMARY KEY, user_id INT, tour_id INT, stop_id INT, lat REAL, lng REAL, title TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP',
    'ct_story_batch_drafts' => 'id INTEGER PRIMARY KEY, user_id INT, tour_id INT, updated_at TEXT',
    'ct_push_subscriptions' => 'id INTEGER PRIMARY KEY, user_id INT, endpoint TEXT, keys_p256dh TEXT, keys_auth TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP',
    'ct_user_notification_settings' => 'user_id INTEGER PRIMARY KEY, notify_new_story INT DEFAULT 1, notify_mentions INT DEFAULT 1, notify_likes INT DEFAULT 1, notify_announcements INT DEFAULT 1',
    'ct_announcements' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, tour_id INT, user_id INT, message TEXT, audience TEXT, pinned_until TEXT, created_at TEXT',
    'ct_new_story_email_batches' => 'id INTEGER PRIMARY KEY, recipient_id INT, tour_id INT, story_ids TEXT, send_after TEXT, sent_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP',
    'ct_story_notification_jobs' => 'id INTEGER PRIMARY KEY, story_id INT UNIQUE, actor_id INT, recipient_ids TEXT, cursor_position INT, available_at TEXT, locked_until TEXT, completed_at TEXT, created_at TEXT, updated_at TEXT',
    'options' => 'option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT',
) as $name => $columns ) {
    $wpdb->db->exec( "CREATE TABLE wp_{$name} ({$columns})" );
}
// Job options live in the array above; the store lists them through SQL.
function sync_job_options() {
    global $wpdb;
    $wpdb->query( "DELETE FROM wp_options WHERE option_name LIKE 'ct_notify_job_%'" );
    foreach ( array_keys( $GLOBALS['t']['options'] ) as $name ) {
        $wpdb->insert( 'wp_options', array( 'option_name' => $name ) );
    }
}

$plugin = dirname( __DIR__, 2 );
require_once $plugin . '/vendor/autoload.php';
require_once $plugin . '/includes/services/class-rate-limit-service.php';
require_once $plugin . '/includes/services/class-push-service.php';
require_once $plugin . '/includes/services/class-notification-service.php';
