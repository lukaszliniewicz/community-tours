<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-queue-store.php';

/**
 * Owns derivative queue persistence, locking, scheduling, and retries.
 *
 * An attempt is counted before the work starts. A picture that crashes PHP
 * therefore waits its turn again behind the others, and is given up after
 * three attempts.
 */
class Community_Tour_Media_Derivative_Queue {
    private const CRON_HOOK = 'community_tour_process_media_derivatives';
    private const QUEUE_OPTION = 'community_tour_media_derivative_queue';
    private const DEFAULT_BATCH_SIZE = 15;
    private const DEFAULT_TIME_BUDGET = 20;
    private const MAX_ATTEMPTS = 3;
    private const REFRESH_OPTION = 'community_tour_media_derivative_refresh';
    private const REFRESH_BATCH_SIZE = 50;

    public static function register_hooks() {
        add_action( self::CRON_HOOK, array( __CLASS__, 'handle_scheduled_queue' ) );
        add_action( 'init', array( __CLASS__, 'maybe_schedule_refresh' ), 20 );
    }

    public static function handle_scheduled_queue() {
        // Schedule the next run first, in case this one does not finish.
        if ( ! empty( self::get_queue() ) || ! self::is_refresh_done() ) {
            self::schedule_event( 60 );
        }
        self::process_queue();
        self::refresh_next_batch();
    }

    /**
     * After an update that makes derivatives differently, the existing photos
     * are worked through in the background, oldest first.
     */
    public static function maybe_schedule_refresh() {
        if ( ! self::is_refresh_done() ) {
            self::schedule_event( 10 );
        }
    }

    private static function is_refresh_done() {
        $state = get_option( self::REFRESH_OPTION, array() );
        return Community_Tour_Media_Derivative_Service::RECIPE === ( $state['recipe'] ?? 0 ) && ! empty( $state['done'] );
    }

    private static function refresh_next_batch() {
        if ( self::is_refresh_done() || count( self::get_queue() ) >= self::REFRESH_BATCH_SIZE ) {
            return;
        }
        $state = get_option( self::REFRESH_OPTION, array() );
        $cursor = Community_Tour_Media_Derivative_Service::RECIPE === ( $state['recipe'] ?? 0 ) ? (int) $state['cursor'] : 0;
        $scan = self::scan_and_queue_media( self::REFRESH_BATCH_SIZE, $cursor );
        update_option(
            self::REFRESH_OPTION,
            array(
                'recipe' => Community_Tour_Media_Derivative_Service::RECIPE,
                'cursor' => $scan['next_cursor'],
                'done'   => $scan['done'],
            ),
            true
        );
    }

    private static function schedule_event( $delay ) {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
        }
    }

    public static function count_jobs() {
        return count( self::get_queue() );
    }

    public static function clear_scheduled_jobs() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    public static function schedule_processing( $delay = 30 ) {
        if ( ! empty( self::get_queue() ) ) {
            self::schedule_event( max( 0, (int) $delay ) );
        }
    }

    public static function queue_media_by_id( $media_id, $reason = 'manual', $force = false ) {
        $media_id = (int) $media_id;
        if ( $media_id <= 0 ) {
            return new WP_Error( 'community_tour_invalid_media_id', __( 'A valid Community Tour media ID is required.', 'community-tour' ) );
        }

        $row = Community_Tour_Media_Derivative_Service::get_media_row( $media_id );
        if ( ! $row ) {
            return new WP_Error( 'community_tour_missing_media', __( 'The Community Tour media record no longer exists.', 'community-tour' ) );
        }
        $source_path = Community_Tour_Media_Storage::source_path_for_row( $row );
        if ( is_wp_error( $source_path ) ) {
            return $source_path;
        }
        $mime_type = Community_Tour_Media_Derivative_Service::content_type( $source_path, $row['mime_type'] ?? '' );
        if ( ! Community_Tour_Media_Derivative_Service::supports_source_mime( $mime_type ) ) {
            return new WP_Error( 'community_tour_unsupported_media', __( 'Only local JPEG, PNG, and WebP images can be queued for derivative processing.', 'community-tour' ) );
        }

        $reason = sanitize_key( $reason ?: 'manual' );
        $queued_at = current_time( 'mysql' );
        $queued_at_ts = time();
        $revision = self::new_revision_token();
        $queued = Community_Tour_Media_Queue_Store::mutate(
            self::QUEUE_OPTION,
            array(),
            function( $queue ) use ( $media_id, $reason, $force, $queued_at, $queued_at_ts, $revision ) {
                $existing = isset( $queue[ $media_id ] ) && is_array( $queue[ $media_id ] ) ? $queue[ $media_id ] : array();
                $queue[ $media_id ] = array(
                    'media_id'        => $media_id,
                    'reason'          => $reason,
                    'attempts'        => ! empty( $force ) ? 0 : (int) ( $existing['attempts'] ?? 0 ),
                    'queued_at'       => $queued_at,
                    'queued_at_ts'    => $queued_at_ts,
                    'not_before'      => 0,
                    'revision_token'  => $revision,
                );

                return array( 'value' => $queue, 'result' => true );
            }
        );
        if ( is_wp_error( $queued ) ) {
            return $queued;
        }

        Community_Tour_Media_Derivative_Service::update_derivative_state(
            $media_id,
            array(
                'status'     => 'queued',
                'reason'     => $reason,
                'queued_at'  => $queued_at,
                'last_error' => '',
            )
        );
        self::schedule_processing();
        return true;
    }

    public static function scan_and_queue_media( $limit = 50, $cursor = 0, $dry_run = false, $force = false ) {
        global $wpdb;
        $bounded_limit = max( 1, min( 500, (int) $limit ) );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT m.*, t.visibility AS tour_visibility
                FROM {$wpdb->prefix}ct_media m
                LEFT JOIN {$wpdb->prefix}ct_tours t ON t.id = m.tour_id
                WHERE m.id > %d
                ORDER BY m.id ASC
                LIMIT %d",
                max( 0, (int) $cursor ),
                $bounded_limit
            ),
            ARRAY_A
        );

        $stats = array(
            'dry_run'             => ! empty( $dry_run ),
            'cursor'              => max( 0, (int) $cursor ),
            'next_cursor'         => max( 0, (int) $cursor ),
            'done'                => false,
            'scanned'             => 0,
            'planned'             => 0,
            'queued'              => 0,
            'skipped_ready'       => 0,
            'skipped_unsupported' => 0,
            'missing_local_file'  => 0,
            'samples'             => array(),
        );

        foreach ( $rows as $row ) {
            $stats['scanned']++;
            $stats['next_cursor'] = (int) $row['id'];
            $source_path = Community_Tour_Media_Storage::source_path_for_row( $row );
            if ( is_wp_error( $source_path ) ) {
                $stats['missing_local_file']++;
                self::add_sample( $stats, array( 'id' => (int) $row['id'], 'status' => 'missing_local_file' ) );
                continue;
            }

            $mime_type = Community_Tour_Media_Derivative_Service::content_type( $source_path, $row['mime_type'] ?? '' );
            if ( ! Community_Tour_Media_Derivative_Service::supports_source_mime( $mime_type ) ) {
                $stats['skipped_unsupported']++;
                continue;
            }
            if ( ! $force && ! Community_Tour_Media_Derivative_Service::needs_refresh( $row ) ) {
                $stats['skipped_ready']++;
                continue;
            }

            $stats['planned']++;
            if ( ! $dry_run ) {
                $queued = self::queue_media_by_id( (int) $row['id'], 'backfill', $force );
                if ( ! is_wp_error( $queued ) ) {
                    $stats['queued']++;
                }
            }
            self::add_sample(
                $stats,
                array(
                    'id'        => (int) $row['id'],
                    'mime_type' => $mime_type,
                    'status'    => ! empty( $dry_run ) ? 'planned' : 'queued',
                )
            );
        }

        $stats['done'] = count( $rows ) < $bounded_limit;
        return $stats;
    }

    public static function process_queue( $limit = null, $time_budget = null ) {
        $queue = self::get_queue();
        $stats = array(
            'processed'       => 0,
            'success'         => 0,
            'failed'          => 0,
            'remaining'       => count( $queue ),
            'locked'          => false,
            'time_budget_hit' => false,
            'skipped'         => 0,
            'errors'          => array(),
        );
        if ( empty( $queue ) ) {
            return $stats;
        }
        $ready = Community_Tour_Media_Storage::check_storage();
        if ( is_wp_error( $ready ) ) {
            // Not the photos' fault, so it must not use up their attempts.
            $stats['errors'][] = $ready->get_error_message();
            self::schedule_processing( HOUR_IN_SECONDS );
            return $stats;
        }

        $limit = max( 1, (int) ( $limit ?: self::DEFAULT_BATCH_SIZE ) );
        $time_budget = max( 5, (int) ( $time_budget ?: self::DEFAULT_TIME_BUDGET ) );
        $result = Community_Tour_Media_Queue_Store::with_lock(
            Community_Tour_Media_Queue_Store::worker_lock_name( self::QUEUE_OPTION ),
            0,
            function() use ( $limit, $time_budget, $stats ) {
                try {
                    return self::process_queue_locked( $limit, $time_budget, $stats );
                } finally {
                    self::schedule_processing();
                }
            }
        );
        if ( is_wp_error( $result ) ) {
            $stats['locked'] = 'community_tour_queue_lock_timeout' === $result->get_error_code();
            $stats['remaining'] = count( self::get_queue() );
            $stats['errors'][] = $result->get_error_message();
            self::schedule_processing();
            return $stats;
        }

        return $result;
    }

    private static function process_queue_locked( $limit, $time_budget, $stats ) {
        $queue = self::get_queue();
        $jobs = array_values( $queue );
        usort(
            $jobs,
            function( $left, $right ) {
                return (int) ( $left['queued_at_ts'] ?? 0 ) <=> (int) ( $right['queued_at_ts'] ?? 0 );
            }
        );
        $started_at = microtime( true );

        foreach ( $jobs as $job ) {
            if ( $stats['processed'] >= $limit ) {
                break;
            }
            if ( microtime( true ) - $started_at >= $time_budget ) {
                $stats['time_budget_hit'] = true;
                break;
            }
            if ( ! is_array( $job ) ) {
                $stats['skipped']++;
                continue;
            }

            $media_id = (int) ( $job['media_id'] ?? 0 );
            if ( $media_id <= 0 ) {
                $stats['skipped']++;
                continue;
            }
            if ( (int) ( $job['not_before'] ?? 0 ) > time() ) {
                $stats['skipped']++;
                continue;
            }

            $claimed = self::claim_job( $media_id, $job );
            if ( ! is_array( $claimed ) ) {
                $stats['skipped']++;
                if ( is_wp_error( $claimed ) ) {
                    $stats['errors'][] = $claimed->get_error_message();
                }
                continue;
            }
            $job = $claimed;

            try {
                $result = Community_Tour_Media_Derivative_Service::create_derivatives( $media_id );
            } catch ( Throwable $exception ) {
                $result = new WP_Error( 'community_tour_media_worker_exception', $exception->getMessage() );
            }
            $stats['processed']++;
            if ( is_wp_error( $result ) ) {
                $failure = self::record_failure( $media_id, $job, $result );
                $stats['failed']++;
                if ( is_wp_error( $failure ) ) {
                    $stats['errors'][] = $failure->get_error_message();
                }
                continue;
            }

            $removed = self::mutate_matching_job(
                $media_id,
                $job,
                function( &$current_queue, $queue_key ) {
                    unset( $current_queue[ $queue_key ] );
                }
            );
            if ( is_wp_error( $removed ) ) {
                $stats['errors'][] = $removed->get_error_message();
            }
            $stats['success']++;
        }

        $stats['remaining'] = count( self::get_queue() );
        if ( $stats['remaining'] > 0 ) {
            self::schedule_processing();
        }
        return $stats;
    }

    /**
     * Count the attempt and put the job off, before anything can go wrong.
     *
     * @return array|false|WP_Error The job as it now stands, or false when it
     *                              is no longer waiting.
     */
    private static function claim_job( $media_id, $job ) {
        $attempts = (int) ( $job['attempts'] ?? 0 ) + 1;
        if ( $attempts > self::MAX_ATTEMPTS ) {
            self::give_up( $media_id, $job, 'The server stopped while it was working on this photo.' );
            return false;
        }

        $claimed = array_merge( $job, array( 'attempts' => $attempts, 'not_before' => time() + ( 1 === $attempts ? 60 : 300 ) ) );
        $result = self::mutate_matching_job(
            $media_id,
            $job,
            static function( &$queue, $queue_key ) use ( $claimed ) {
                $queue[ $queue_key ] = $claimed;
            }
        );
        return true === $result ? $claimed : $result;
    }

    private static function give_up( $media_id, $job, $message ) {
        Community_Tour_Media_Derivative_Service::update_derivative_state(
            $media_id,
            array(
                'status'     => 'failed',
                'last_error' => $message,
            )
        );
        return self::mutate_matching_job(
            $media_id,
            $job,
            static function( &$queue, $queue_key ) {
                unset( $queue[ $queue_key ] );
            }
        );
    }

    private static function record_failure( $media_id, $job, $result ) {
        if ( (int) $job['attempts'] >= self::MAX_ATTEMPTS ) {
            return self::give_up( $media_id, $job, $result->get_error_message() );
        }
        Community_Tour_Media_Derivative_Service::update_derivative_state(
            $media_id,
            array(
                'status'     => 'queued',
                'last_error' => $result->get_error_message(),
            )
        );
        return true;
    }

    private static function add_sample( &$stats, $sample ) {
        if ( count( $stats['samples'] ) < 10 ) {
            $stats['samples'][] = $sample;
        }
    }

    private static function get_queue() {
        return Community_Tour_Media_Queue_Store::get( self::QUEUE_OPTION, array() );
    }

    private static function mutate_matching_job( $media_id, $snapshot, $mutator ) {
        return Community_Tour_Media_Queue_Store::mutate(
            self::QUEUE_OPTION,
            array(),
            function( $queue ) use ( $media_id, $snapshot, $mutator ) {
                $queue_key = self::matching_queue_key( $queue, $media_id, $snapshot );
                if ( null === $queue_key ) {
                    return array( 'value' => $queue, 'result' => false );
                }
                call_user_func_array( $mutator, array( &$queue, $queue_key ) );
                return array( 'value' => $queue, 'result' => true );
            }
        );
    }

    private static function matching_queue_key( $queue, $media_id, $snapshot ) {
        foreach ( $queue as $queue_key => $current ) {
            if ( ! is_array( $current ) || (int) ( $current['media_id'] ?? $queue_key ) !== (int) $media_id ) {
                continue;
            }
            if ( self::same_revision( $current, $snapshot ) ) {
                return $queue_key;
            }
        }

        return null;
    }

    private static function same_revision( $current, $snapshot ) {
        $current_revision = (string) ( $current['revision_token'] ?? '' );
        $snapshot_revision = (string) ( $snapshot['revision_token'] ?? '' );
        if ( '' !== $snapshot_revision ) {
            return '' !== $current_revision && hash_equals( $snapshot_revision, $current_revision );
        }

        // Legacy queue entries have no revision marker. Comparing the full
        // serialized value keeps a concurrent enqueue/requeue from being
        // mistaken for the old snapshot.
        return serialize( $current ) === serialize( $snapshot );
    }

    private static function new_revision_token() {
        if ( function_exists( 'wp_generate_uuid4' ) ) {
            return wp_generate_uuid4();
        }

        return hash( 'sha256', uniqid( 'community-tour-media-', true ) . mt_rand() );
    }
}
