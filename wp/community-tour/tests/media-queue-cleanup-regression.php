<?php

declare( strict_types=1 );

require __DIR__ . '/support/translation-stubs.php';

define( 'ABSPATH', sys_get_temp_dir() . '/community-tour-queue-public/' );
define( 'COMMUNITY_TOUR_PRIVATE_MEDIA_DIR', sys_get_temp_dir() . '/community-tour-queue-private' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    private $code;
    private $message;

    public function __construct( $code = '', $message = '', $data = array() ) {
        $this->code    = $code;
        $this->message = $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function wp_normalize_path( $path ) {
    return str_replace( '\\', '/', (string) $path );
}

function trailingslashit( $path ) {
    return rtrim( (string) $path, '/\\' ) . '/';
}

function wp_unslash( $value ) {
    return $value;
}

function sanitize_key( $value ) {
    return strtolower( (string) preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) );
}

function sanitize_title( $value ) {
    return sanitize_key( $value );
}

function sanitize_text_field( $value ) {
    return trim( (string) $value );
}

function esc_url_raw( $value ) {
    return (string) $value;
}

function current_time( $type ) {
    return '2026-09-13 12:00:00';
}

function rest_url( $path = '' ) {
    return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function add_query_arg( $query, $url ) {
    return (string) $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . http_build_query( $query );
}

function wp_salt( $scheme = 'auth' ) {
    return 'queue-regression-secret';
}

function wp_generate_uuid4() {
    return 'revision-' . bin2hex( random_bytes( 8 ) );
}

function wp_upload_dir() {
    return array(
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://example.test/wp-content/uploads',
        'error'   => '',
    );
}

function wp_cache_delete( $key, $group = '' ) {
    global $cache_deletes;
    $cache_deletes[] = array( $key, $group );
    return true;
}

function wp_cache_get( $key, $group = '' ) {
    return $GLOBALS['cache_values'][ $group ][ $key ] ?? false;
}

function wp_cache_set( $key, $value, $group = '' ) {
    $GLOBALS['cache_values'][ $group ][ $key ] = $value;
    return true;
}

function apply_filters( $hook, $value ) {
    return $value;
}

function wp_parse_url( $url, $component = -1 ) {
    return parse_url( $url, $component );
}

function site_url( $path = '' ) {
    return 'https://example.test' . $path;
}

function wp_mkdir_p( $path ) {
    return is_dir( $path ) || mkdir( $path, 0777, true );
}

function wp_next_scheduled( $hook ) {
    return false;
}

function wp_schedule_single_event( $timestamp, $hook ) {
    global $scheduled_events;
    $scheduled_events[] = array( (int) $timestamp, (string) $hook );
    return true;
}

function wp_clear_scheduled_hook( $hook ) {
    return true;
}

$option_store    = array();
$cache_deletes   = array();
$scheduled_events = array();

function get_option( $key, $default = false ) {
    global $option_store;
    return array_key_exists( $key, $option_store ) ? $option_store[ $key ] : $default;
}

function update_option( $key, $value, $autoload = true ) {
    global $option_store, $wpdb;
    if ( ! empty( $wpdb->fail_option_writes ) ) {
        return false;
    }
    if ( ! empty( $wpdb->inject_enqueue_during_write ) && ! $wpdb->injection_used && 'community_tour_media_derivative_queue' === $key ) {
        $wpdb->injection_used = true;
        $old_owner = $wpdb->owner;
        $wpdb->owner = 'B';
        $wpdb->injected_result = Community_Tour_Media_Derivative_Queue::queue_media_by_id( 2, 'concurrent', true );
        $wpdb->owner = $old_owner;
    }
    $option_store[ $key ] = $value;
    return true;
}

final class Queue_Regression_DB {
    public $prefix = 'wp_';
    public $owner = 'A';
    public $locks = array();
    public $events = array();
    public $deny_locks = false;
    public $fail_option_writes = false;
    public $inject_enqueue_during_write = false;
    public $injection_used = false;
    public $injected_result;
    public $docs_rows = array();
    public $delete_calls = 0;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[dsf]/', $replacement, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        if ( false !== strpos( $query, 'GET_LOCK' ) ) {
            preg_match( "/GET_LOCK\\('([^']+)'/", $query, $matches );
            $name = $matches[1] ?? '';
            $this->events[] = array( 'get', $name, $this->owner );
            if ( $this->deny_locks || isset( $this->locks[ $name ] ) ) {
                return 0;
            }
            $this->locks[ $name ] = $this->owner;
            return 1;
        }
        if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
            preg_match( "/RELEASE_LOCK\\('([^']+)'/", $query, $matches );
            $name = $matches[1] ?? '';
            $this->events[] = array( 'release', $name, $this->owner );
            if ( isset( $this->locks[ $name ] ) && $this->owner === $this->locks[ $name ] ) {
                unset( $this->locks[ $name ] );
                return 1;
            }
            return 0;
        }
        return 0;
    }

    public function get_row( $query, $output = null ) {
        if ( false !== strpos( $query, 'ct_docs_media' ) ) {
            return $this->docs_rows[0] ?? null;
        }
        return null;
    }

    public function get_results( $query, $output = null ) {
        if ( false !== strpos( $query, 'ct_docs_media' ) ) {
            return $this->docs_rows;
        }
        return array();
    }

    public function update( $table, $data, $where, $formats = array(), $where_formats = array() ) {
        return 1;
    }

    public function delete( $table, $where, $formats = array() ) {
        $this->delete_calls++;
        return 1;
    }
}

final class Community_Tour_Media_Derivative_Service {
    public static $rows = array();
    public static $process_callback;

    public static function get_media_row( $id ) {
        return self::$rows[ (int) $id ] ?? null;
    }

    public static function content_type( $path, $recorded_type = '' ) {
        return 'image/jpeg';
    }

    public static function supports_source_mime( $mime ) {
        return true;
    }

    public static function update_derivative_state( $id, $changes ) {
    }

    public static function create_derivatives( $id ) {
        if ( is_callable( self::$process_callback ) ) {
            return call_user_func( self::$process_callback, (int) $id );
        }
        return true;
    }
}

function wp_json_encode( $value ) {
    return json_encode( $value );
}

@mkdir( ABSPATH . 'wp-content/uploads', 0777, true );
file_put_contents( ABSPATH . 'wp-content/uploads/source-1.jpg', 'source-1' );
file_put_contents( ABSPATH . 'wp-content/uploads/source-2.jpg', 'source-2' );

global $wpdb;
$wpdb = new Queue_Regression_DB();
Community_Tour_Media_Derivative_Service::$rows = array(
    1 => array( 'id' => 1, 'file_url' => 'https://example.test/wp-content/uploads/source-1.jpg', 'mime_type' => 'image/jpeg', 'metadata' => '' ),
    2 => array( 'id' => 2, 'file_url' => 'https://example.test/wp-content/uploads/source-2.jpg', 'mime_type' => 'image/jpeg', 'metadata' => '' ),
);

require_once dirname( __DIR__ ) . '/includes/services/class-media-storage.php';
require_once dirname( __DIR__ ) . '/includes/services/class-media-derivative-queue.php';

function regression_fail( $message ) {
    fwrite( STDERR, "FAIL: {$message}\n" );
    exit( 1 );
}

function regression_assert( $condition, $message ) {
    if ( ! $condition ) {
        regression_fail( $message );
    }
}

function reset_queue_regression_state() {
    global $option_store, $cache_deletes, $scheduled_events, $wpdb;
    $option_store     = array();
    $cache_deletes    = array();
    $scheduled_events = array();
    $wpdb->owner = 'A';
    $wpdb->locks = array();
    $wpdb->events = array();
    $wpdb->deny_locks = false;
    $wpdb->fail_option_writes = false;
    $wpdb->inject_enqueue_during_write = false;
    $wpdb->injection_used = false;
    $wpdb->injected_result = null;
    Community_Tour_Media_Derivative_Service::$process_callback = null;
}

reset_queue_regression_state();
wp_cache_set( 'notoptions', array( 'community_tour_media_derivative_queue' => true, 'another_plugin' => true ), 'options' );
Community_Tour_Media_Queue_Store::get( 'community_tour_media_derivative_queue', array() );
global $cache_deletes;
regression_assert(
    in_array( array( 'community_tour_media_derivative_queue', 'options' ), $cache_deletes, true )
        && array( 'another_plugin' => true ) === wp_cache_get( 'notoptions', 'options' ),
    'Queue reads must evict their own option from the cache.'
);
regression_assert(
    ! in_array( array( 'alloptions', 'options' ), $cache_deletes, true ),
    'Queue reads must leave the cache that every request on the site needs.'
);

reset_queue_regression_state();
$wpdb->inject_enqueue_during_write = true;
$first = Community_Tour_Media_Derivative_Queue::queue_media_by_id( 1, 'first', true );
$queue = get_option( 'community_tour_media_derivative_queue', array() );
regression_assert( true === $first, 'The first enqueue should succeed.' );
regression_assert( is_wp_error( $wpdb->injected_result ) && 'community_tour_queue_lock_timeout' === $wpdb->injected_result->get_error_code(), 'A concurrent enqueue must wait for the mutation lock.' );
$wpdb->owner = 'B';
$second = Community_Tour_Media_Derivative_Queue::queue_media_by_id( 2, 'second', true );
$wpdb->owner = 'A';
$queue = get_option( 'community_tour_media_derivative_queue', array() );
regression_assert( true === $second && isset( $queue[1], $queue[2] ), 'Serialized enqueues must preserve both jobs in order.' );

reset_queue_regression_state();
regression_assert( true === Community_Tour_Media_Derivative_Queue::queue_media_by_id( 1, 'first', true ), 'The worker fixture enqueue should succeed.' );
$old_revision = get_option( 'community_tour_media_derivative_queue' )[1]['revision_token'];
Community_Tour_Media_Derivative_Service::$process_callback = function( $id ) {
    return Community_Tour_Media_Derivative_Queue::queue_media_by_id( $id, 'requeued', true );
};
$worker_stats = Community_Tour_Media_Derivative_Queue::process_queue( 1, 20 );
$queue = get_option( 'community_tour_media_derivative_queue', array() );
regression_assert( 1 === $worker_stats['success'] && isset( $queue[1] ), 'Worker completion must preserve a job requeued during conversion.' );
regression_assert( $old_revision !== $queue[1]['revision_token'] && 'requeued' === $queue[1]['reason'], 'A requeued job must receive a new revision token.' );

reset_queue_regression_state();
$wpdb->fail_option_writes = true;
$write_failure = Community_Tour_Media_Derivative_Queue::queue_media_by_id( 1, 'write-failure', true );
regression_assert( is_wp_error( $write_failure ) && 'community_tour_queue_write_failed' === $write_failure->get_error_code(), 'Option persistence failures must be returned to enqueue callers.' );
reset_queue_regression_state();
$wpdb->deny_locks = true;
$lock_failure = Community_Tour_Media_Derivative_Queue::queue_media_by_id( 1, 'lock-failure', true );
regression_assert( is_wp_error( $lock_failure ) && 'community_tour_queue_lock_timeout' === $lock_failure->get_error_code(), 'Mutation lock timeouts must be returned to enqueue callers.' );

reset_queue_regression_state();
regression_assert( true === Community_Tour_Media_Derivative_Queue::queue_media_by_id( 1, 'exception', true ), 'The exception fixture enqueue should succeed.' );
$scheduled_events = array();
Community_Tour_Media_Derivative_Service::$process_callback = function( $id ) {
    throw new RuntimeException( 'conversion exploded' );
};
$exception_stats = Community_Tour_Media_Derivative_Queue::process_queue( 1, 20 );
$queue = get_option( 'community_tour_media_derivative_queue', array() );
$worker_lock = Community_Tour_Media_Queue_Store::worker_lock_name( 'community_tour_media_derivative_queue' );
$released = false;
foreach ( $wpdb->events as $event ) {
    if ( 'release' === $event[0] && $worker_lock === $event[1] ) {
        $released = true;
        break;
    }
}
regression_assert( 1 === $exception_stats['failed'] && isset( $queue[1] ), 'Worker exceptions must retain a retryable queue job.' );
regression_assert( $released && ! empty( $scheduled_events ), 'Worker exceptions must release the worker lock and schedule the surviving queue.' );
regression_assert( 1 === (int) $queue[1]['attempts'] && (int) $queue[1]['not_before'] > time(), 'Worker exceptions must use the first retry backoff.' );

require_once dirname( __DIR__ ) . '/includes/services/class-docs-service.php';
$docs_reflection = new ReflectionClass( 'Community_Tour_Docs_Service' );
$docs_service = $docs_reflection->newInstanceWithoutConstructor();
$media_stub = new class {
    public $removed = array();
    public function get_raw_media_item( $id ) {
        return array( 'id' => $id, 'scope' => 'tour', 'tour_id' => 7, 'placeholder_id' => 'removed' );
    }
    public function remove_slot( $id ) {
        $this->removed[] = (int) $id;
        return new WP_Error( 'cleanup_failed', 'source cleanup failed' );
    }
};
$docs_reflection->getProperty( 'markdown_service' )->setValue( $docs_service, new Community_Tour_Docs_Markdown_Service() );
$docs_reflection->getProperty( 'media_service' )->setValue( $docs_service, $media_stub );
$wpdb->delete_calls = 0;
$deleted = $docs_service->delete_media( 77 );
regression_assert( is_wp_error( $deleted ) && array( 77 ) === $media_stub->removed, 'Deleting an unused Docs slot must call remove_slot and propagate cleanup failures.' );
regression_assert( 0 === $wpdb->delete_calls, 'A failed source cleanup must retain the Docs media row.' );

@rmdir( COMMUNITY_TOUR_PRIVATE_MEDIA_DIR );

echo "PASS: media queue and Docs cleanup regressions\n";
