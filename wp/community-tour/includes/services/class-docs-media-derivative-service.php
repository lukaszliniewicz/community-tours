<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-media-queue-store.php';
require_once __DIR__ . '/class-docs-media-repository.php';
require_once __DIR__ . '/class-docs-media-preparation-service.php';
require_once __DIR__ . '/class-docs-media-delivery-service.php';

class Community_Tour_Docs_Media_Derivative_Service {
    const CRON_HOOK = 'community_tour_process_docs_media_derivatives';
    const QUEUE_OPTION = 'community_tour_docs_media_derivative_queue';
    const DEFAULT_BATCH_SIZE = 15;
    const DEFAULT_TIME_BUDGET = 20;
    const MAX_ATTEMPTS = 3;
    const DEFAULT_QUALITY = 82;
    const DERIVATIVE_RECIPE_VERSION = '2026-09-13-v2';

    public static function allowed_profiles() {
        return array_merge( array( 'original' ), array_keys( self::profile_definitions() ) );
    }

    private static function profile_definitions() {
        return array(
            'thumb' => array(
                'suffix'     => '-thumb',
                'max_width'  => 400,
                'max_height' => 400,
            ),
            'card' => array(
                'suffix'     => '-card',
                'max_width'  => 1200,
                'max_height' => 675,
            ),
            'large' => array(
                'suffix'     => '-large',
                'max_width'  => 1920,
                'max_height' => 1920,
            ),
            'hero' => array(
                'suffix'     => '-hero',
                'max_width'  => 2048,
                'max_height' => 1152,
            ),
        );
    }

    public static function register_hooks() {
        add_action( self::CRON_HOOK, array( __CLASS__, 'handle_scheduled_queue' ) );
    }

    public static function handle_scheduled_queue() {
        self::process_queue();
    }

    public static function clear_scheduled_jobs() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    private static function schedule_queue_processing( $delay = 30 ) {
        if ( empty( self::get_queue() ) || ! function_exists( 'wp_schedule_single_event' ) ) {
            return;
        }

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_single_event( time() + max( 0, (int) $delay ), self::CRON_HOOK );
        }
    }

    public static function maybe_queue_media_item( $item, $reason = 'updated', $force = false ) {
        if ( ! is_array( $item ) || empty( $item['id'] ) ) {
            return false;
        }

        $row = self::get_docs_media_row( (int) $item['id'] );
        if ( ! $row ) {
            $row = $item;
        }

        $mime_type = isset( $row['mime_type'] ) ? (string) $row['mime_type'] : '';
        $path = self::resolve_source_path( $row );
        if ( is_wp_error( $path ) ) {
            self::update_derivative_state( (int) $item['id'], self::path_error_to_status( $path ), $path->get_error_message() );
            return false;
        }

        $mime_type = self::detect_mime_type( $path, $mime_type );
        if ( ! self::supports_source_mime( $mime_type ) ) {
            self::update_derivative_state( (int) $item['id'], 'unsupported', '' );
            return false;
        }

        $queued = self::queue_media_by_id( (int) $item['id'], $reason, $force );
        return ! is_wp_error( $queued ) && ( false !== $queued );
    }

    public static function queue_media_by_id( $media_id, $reason = 'manual', $force = false ) {
        $media_id = (int) $media_id;
        if ( $media_id <= 0 ) {
            return new WP_Error( 'community_tour_invalid_docs_media_id', __( 'A valid Community Tour docs media ID is required.', 'community-tour' ) );
        }

        $row = self::get_docs_media_row( $media_id );
        if ( ! $row ) {
            return new WP_Error( 'community_tour_missing_docs_media', __( 'The Community Tour docs media record no longer exists.', 'community-tour' ) );
        }
        $source_path = self::resolve_source_path( $row );
        if ( is_wp_error( $source_path ) ) {
            self::update_derivative_state( $media_id, self::path_error_to_status( $source_path ), $source_path->get_error_message() );
            return $source_path;
        }

        $mime_type = self::detect_mime_type( $source_path, isset( $row['mime_type'] ) ? $row['mime_type'] : '' );
        if ( ! self::supports_source_mime( $mime_type ) ) {
            self::update_derivative_state( $media_id, 'unsupported', '' );
            return new WP_Error( 'community_tour_unsupported_docs_media', __( 'Only local JPEG, PNG, and WebP docs images can be queued for derivative processing.', 'community-tour' ) );
        }

        if ( ! $force && ! self::needs_refresh( $row, $source_path, false ) ) {
            self::update_derivative_state( $media_id, 'ready', '' );
            return false;
        }

        $reason = sanitize_key( (string) $reason );
        $queued_at = time();
        $revision = self::new_revision_token();
        $queued = Community_Tour_Media_Queue_Store::mutate(
            self::QUEUE_OPTION,
            array(),
            function( $queue ) use ( $media_id, $reason, $queued_at, $force, $revision ) {
                $queue_key = (string) $media_id;
                $existing = isset( $queue[ $queue_key ] ) && is_array( $queue[ $queue_key ] ) ? $queue[ $queue_key ] : array();
                $queue[ $queue_key ] = array(
                    'media_id'       => $media_id,
                    'reason'         => $reason,
                    'queued_at'      => $queued_at,
                    'attempts'       => ! empty( $force ) ? 0 : (int) ( $existing['attempts'] ?? 0 ),
                    'force'          => ! empty( $force ),
                    'not_before'     => 0,
                    'revision_token' => $revision,
                );

                return array( 'value' => $queue, 'result' => true );
            }
        );
        if ( is_wp_error( $queued ) ) {
            return $queued;
        }
        self::update_derivative_state( $media_id, 'queued', '' );
        self::schedule_queue_processing();

        return true;
    }

    public static function process_queue( $limit = self::DEFAULT_BATCH_SIZE, $time_budget = self::DEFAULT_TIME_BUDGET, $dry_run = false, $force = false ) {
        $limit = max( 1, (int) $limit );
        $time_budget = max( 1, (int) $time_budget );
        $queue = self::get_queue();
        $queued_before = count( $queue );
        $stats = array(
            'success'       => true,
            'dry_run'       => (bool) $dry_run,
            'force'         => (bool) $force,
            'queued_before' => $queued_before,
            'processed'     => 0,
            'ready'         => 0,
            'failed'        => 0,
            'skipped'       => 0,
            'remaining'     => $queued_before,
            'cwebp'         => '',
            'sample'        => array(),
            'locked'        => false,
            'errors'        => array(),
        );
        if ( empty( $queue ) ) {
            $stats['cwebp'] = self::detect_cwebp_binary();
            return $stats;
        }

        if ( $dry_run ) {
            $result = self::process_queue_locked( $limit, $time_budget, true, $force, $stats );
            return is_wp_error( $result ) ? $stats + array( 'errors' => array( $result->get_error_message() ) ) : $result;
        }

        $result = Community_Tour_Media_Queue_Store::with_lock(
            Community_Tour_Media_Queue_Store::worker_lock_name( self::QUEUE_OPTION ),
            0,
            function() use ( $limit, $time_budget, $force, $stats ) {
                try {
                    return self::process_queue_locked( $limit, $time_budget, false, $force, $stats );
                } finally {
                    self::schedule_queue_processing();
                }
            }
        );
        if ( is_wp_error( $result ) ) {
            $stats['locked'] = 'community_tour_queue_lock_timeout' === $result->get_error_code();
            $stats['remaining'] = count( self::get_queue() );
            $stats['errors'][] = $result->get_error_message();
            return $stats;
        }

        return $result;
    }

    private static function process_queue_locked( $limit, $time_budget, $dry_run, $force, $stats ) {
        $queue = self::get_queue();
        $jobs = array_values( $queue );
        usort(
            $jobs,
            function( $left, $right ) {
                return (int) ( $left['queued_at'] ?? 0 ) <=> (int) ( $right['queued_at'] ?? 0 );
            }
        );
        $start = microtime( true );

        foreach ( $jobs as $job ) {
            if ( $stats['processed'] >= $limit || ( microtime( true ) - $start ) >= $time_budget ) {
                break;
            }
            if ( ! is_array( $job ) ) {
                $stats['skipped']++;
                continue;
            }

            $media_id = isset( $job['media_id'] ) ? (int) $job['media_id'] : 0;
            if ( $media_id <= 0 || (int) ( $job['not_before'] ?? 0 ) > time() ) {
                $stats['skipped']++;
                continue;
            }

            try {
                $result = self::process_media_item( $media_id, $dry_run, $force || ! empty( $job['force'] ) );
            } catch ( Throwable $exception ) {
                $result = array(
                    'status' => 'retry',
                    'sample' => array(
                        'id'     => $media_id,
                        'status' => 'worker_exception',
                        'error'  => $exception->getMessage(),
                    ),
                );
            }
            $stats['processed']++;

            if ( ! empty( $result['sample'] ) && count( $stats['sample'] ) < 10 ) {
                $stats['sample'][] = $result['sample'];
            }

            $status = (string) ( $result['status'] ?? 'retry' );
            if ( $dry_run ) {
                if ( 'ready' === $status ) {
                    $stats['ready']++;
                } elseif ( 'skipped' === $status ) {
                    $stats['skipped']++;
                } else {
                    $stats['failed']++;
                }
                continue;
            }

            if ( in_array( $status, array( 'ready', 'skipped' ), true ) ) {
                $mutation = self::mutate_matching_job(
                    $media_id,
                    $job,
                    function( &$current_queue, $queue_key ) {
                        unset( $current_queue[ $queue_key ] );
                    }
                );
                if ( is_wp_error( $mutation ) ) {
                    $stats['errors'][] = $mutation->get_error_message();
                }
                if ( 'ready' === $status ) {
                    $stats['ready']++;
                } else {
                    $stats['skipped']++;
                }
                continue;
            }

            $mutation = self::record_failure( $media_id, $job, $result );
            $stats['failed']++;
            if ( is_wp_error( $mutation ) ) {
                $stats['errors'][] = $mutation->get_error_message();
            }
        }

        $stats['cwebp'] = self::detect_cwebp_binary();
        $stats['remaining'] = $dry_run ? $stats['queued_before'] : count( self::get_queue() );
        if ( ! $dry_run && $stats['remaining'] > 0 ) {
            self::schedule_queue_processing();
        }

        return $stats;
    }

    private static function record_failure( $media_id, $job, $result ) {
        $attempts = (int) ( $job['attempts'] ?? 0 ) + 1;
        $sample = isset( $result['sample'] ) && is_array( $result['sample'] ) ? $result['sample'] : array();
        $message = ! empty( $sample['error'] ) ? $sample['error'] : 'Derivative processing failed.';
        $state_error = null;
        try {
            self::update_derivative_state(
                $media_id,
                $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'queued',
                $message
            );
        } catch ( Throwable $exception ) {
            $state_error = $exception;
        }

        $mutation = self::mutate_matching_job(
            $media_id,
            $job,
            function( &$current_queue, $queue_key ) {
                $attempts = (int) ( $current_queue[ $queue_key ]['attempts'] ?? 0 ) + 1;
                if ( $attempts >= self::MAX_ATTEMPTS ) {
                    unset( $current_queue[ $queue_key ] );
                    return;
                }
                $current_queue[ $queue_key ]['attempts'] = $attempts;
                $current_queue[ $queue_key ]['not_before'] = time() + ( 1 === $attempts ? 60 : 300 );
            }
        );
        if ( is_wp_error( $mutation ) ) {
            return $mutation;
        }
        if ( $state_error ) {
            return new WP_Error( 'community_tour_docs_media_state_failure', $state_error->getMessage() );
        }

        return $mutation;
    }

    public static function scan_and_queue_media( $limit = 50, $cursor = 0, $dry_run = false, $force = false ) {
        $limit = max( 1, min( 500, (int) $limit ) );
        $cursor = max( 0, (int) $cursor );
        $rows = self::get_docs_media_rows( $limit, $cursor );

        $stats = array(
            'success'                              => true,
            'dry_run'                              => (bool) $dry_run,
            'force'                                => (bool) $force,
            'cursor'                               => $cursor,
            'next_cursor'                          => $cursor,
            'done'                                 => false,
            'docs_media_scanned'                   => 0,
            'docs_media_local_images'              => 0,
            'docs_media_current'                   => 0,
            'docs_media_needing_derivative_backfill' => 0,
            'docs_media_queued_for_derivatives'    => 0,
            'docs_media_unsupported_or_video'      => 0,
            'docs_media_missing_local_file'        => 0,
            'sample'                               => array(),
        );

        foreach ( $rows as $row ) {
            $stats['docs_media_scanned']++;
            $stats['next_cursor'] = (int) $row['id'];

            $path = self::resolve_source_path( $row );
            if ( is_wp_error( $path ) ) {
                $stats['docs_media_missing_local_file']++;
                if ( count( $stats['sample'] ) < 10 ) {
                    $stats['sample'][] = array(
                        'id'      => (int) $row['id'],
                        'status'  => self::path_error_to_status( $path ),
                        'error'   => $path->get_error_message(),
                    );
                }
                if ( ! $dry_run ) {
                    self::update_derivative_state( (int) $row['id'], self::path_error_to_status( $path ), $path->get_error_message() );
                }
                continue;
            }

            $mime_type = self::detect_mime_type( $path, isset( $row['mime_type'] ) ? $row['mime_type'] : '' );
            if ( ! self::supports_source_mime( $mime_type ) ) {
                $stats['docs_media_unsupported_or_video']++;
                if ( count( $stats['sample'] ) < 10 ) {
                    $stats['sample'][] = array(
                        'id'        => (int) $row['id'],
                        'status'    => 'unsupported',
                        'mime_type' => $mime_type,
                    );
                }
                if ( ! $dry_run ) {
                    self::update_derivative_state( (int) $row['id'], 'unsupported', '' );
                }
                continue;
            }

            $stats['docs_media_local_images']++;
            $needs_refresh = self::needs_refresh( $row, $path, $force );
            if ( ! $needs_refresh ) {
                $stats['docs_media_current']++;
                if ( count( $stats['sample'] ) < 10 ) {
                    $stats['sample'][] = array(
                        'id'        => (int) $row['id'],
                        'status'    => 'current',
                        'mime_type' => $mime_type,
                    );
                }
                if ( ! $dry_run ) {
                    self::update_derivative_state( (int) $row['id'], 'ready', '' );
                }
                continue;
            }

            $stats['docs_media_needing_derivative_backfill']++;
            if ( count( $stats['sample'] ) < 10 ) {
                $stats['sample'][] = array(
                    'id'        => (int) $row['id'],
                    'status'    => 'needs_derivative_backfill',
                    'mime_type' => $mime_type,
                );
            }

            if ( ! $dry_run ) {
                $queued = self::queue_media_by_id( (int) $row['id'], $force ? 'audit_backfill_force' : 'audit_backfill', $force );
                if ( ! is_wp_error( $queued ) && $queued ) {
                    $stats['docs_media_queued_for_derivatives']++;
                }
            }
        }

        $stats['done'] = count( $rows ) < $limit;
        return $stats;
    }

    public static function enrich_media_item( $item, $request = null ) {
        if ( ! is_array( $item ) ) {
            return $item;
        }

        $item['derivative_status'] = sanitize_key( (string) ( $item['derivative_status'] ?? '' ) );
        $item['derivative_profiles'] = array();

        $is_protected = self::is_protected_row( $item );
        $original_url = $is_protected
            ? Community_Tour_Docs_Service::protected_media_url(
                (int) $item['id'],
                $request,
                (int) ( $item['tour_id'] ?? 0 ),
                'original'
            )
            : esc_url_raw( (string) ( $item['file_url'] ?? '' ) );
        $source_path = self::resolve_source_path( $item );
        if ( $is_protected ) {
            $item['file_url'] = $original_url;
        }

        $fallback = array(
            'thumb_url' => $original_url,
            'card_url'  => $original_url,
            'large_url' => $original_url,
            'hero_url'  => $original_url,
        );

        if ( is_wp_error( $source_path ) ) {
            $item['derivative_status'] = $item['derivative_status'] ?: self::path_error_to_status( $source_path );
        } else {
            $mime_type = self::detect_mime_type( $source_path, isset( $item['mime_type'] ) ? $item['mime_type'] : '' );
            if ( ! self::supports_source_mime( $mime_type ) ) {
                $item['derivative_status'] = $item['derivative_status'] ?: 'unsupported';
            }
        }

        $registry = self::registry_array( isset( $item['derivative_registry'] ) ? $item['derivative_registry'] : '' );
        $profiles = isset( $registry['profiles'] ) && is_array( $registry['profiles'] ) ? $registry['profiles'] : array();
        $ready = 'ready' === $item['derivative_status'];
        foreach ( array_keys( self::profile_definitions() ) as $profile ) {
            $profile_data = isset( $profiles[ $profile ] ) && is_array( $profiles[ $profile ] ) ? $profiles[ $profile ] : array();
            if ( ! $ready || ! self::stored_profile_exists( $profile_data, $item ) ) {
                continue;
            }

            if ( $is_protected ) {
                $fallback[ $profile . '_url' ] = Community_Tour_Docs_Service::protected_media_url(
                    (int) $item['id'],
                    $request,
                    (int) ( $item['tour_id'] ?? 0 ),
                    $profile
                );
            } elseif ( ! empty( $profile_data['url'] ) ) {
                // Public file names repeat when an image is replaced, so version them.
                $version = substr( (string) ( $registry['source_sha256'] ?? '' ), 0, 12 );
                $fallback[ $profile . '_url' ] = esc_url_raw( $version ? add_query_arg( array( 'v' => $version ), $profile_data['url'] ) : $profile_data['url'] );
            } else {
                continue;
            }
            $item['derivative_profiles'][] = $profile;
        }

        if ( empty( $item['derivative_status'] ) ) {
            $item['derivative_status'] = ! empty( $item['derivative_profiles'] ) ? 'ready' : 'pending';
        }

        return array_merge( $item, $fallback );
    }

    public static function cleanup_media_item( $media_id, $row = null ) {
        $media_id = (int) $media_id;
        if ( $media_id <= 0 ) {
            return true;
        }

        if ( ! is_array( $row ) ) {
            $row = self::get_docs_media_row( $media_id );
        }
        if ( ! $row ) {
            return true;
        }

        $registry = self::registry_array( isset( $row['derivative_registry'] ) ? $row['derivative_registry'] : '' );
        $profiles = isset( $registry['profiles'] ) && is_array( $registry['profiles'] ) ? $registry['profiles'] : array();
        $dir = self::derivative_dir_for_row( $row );
        if ( is_wp_error( $dir ) ) {
            return $dir;
        }
        if ( ! empty( $profiles ) && '' === $dir ) {
            return new WP_Error( 'docs_media_derivative_cleanup_scope_unknown', __( 'The documentation derivative storage location could not be determined.', 'community-tour' ) );
        }

        foreach ( $profiles as $profile ) {
            if ( ! is_array( $profile ) ) {
                continue;
            }
            if ( ! empty( $profile['storage_key'] ) ) {
                $driver = new Community_Tour_Protected_Local_Media_Storage();
                $path = $driver->resolve( $profile['storage_key'] );
                if ( is_wp_error( $path ) ) {
                    if ( 'private_media_missing' !== $path->get_error_code() ) {
                        return $path;
                    }
                } elseif ( ! self::path_belongs_to_derivative_dir( $path, $dir ) ) {
                    return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A protected documentation derivative resolved outside its managed family.', 'community-tour' ) );
                } elseif ( ! @unlink( $path ) && file_exists( $path ) ) {
                    return new WP_Error( 'docs_media_derivative_delete_failed', __( 'A protected documentation derivative could not be deleted.', 'community-tour' ) );
                }
            }
            if ( ! empty( $profile['path'] ) && file_exists( $profile['path'] ) ) {
                $path = wp_normalize_path( (string) $profile['path'] );
                if ( ! self::path_belongs_to_derivative_dir( $path, $dir ) ) {
                    return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A documentation derivative resolved outside its managed family.', 'community-tour' ) );
                }
            }
        }

        if ( $dir ) {
            $removed = self::remove_derivative_directory( $dir, self::is_protected_row( $row ) );
            if ( is_wp_error( $removed ) ) {
                return $removed;
            }
        }

        global $wpdb;
        $updated = $wpdb->update(
            $wpdb->prefix . 'ct_docs_media',
            array(
                'derivative_status'   => '',
                'derivative_error'    => '',
                'derivative_registry' => '',
                'updated_at'          => current_time( 'mysql' ),
            ),
            array( 'id' => $media_id ),
            array( '%s', '%s', '%s', '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            return new WP_Error( 'docs_media_derivative_state_failed', __( 'The documentation derivative cleanup state could not be persisted.', 'community-tour' ) );
        }

        return true;
    }

    public static function remove_queued_media( $media_id ) {
        $media_id = (int) $media_id;
        if ( $media_id <= 0 ) {
            return true;
        }

        return Community_Tour_Media_Queue_Store::mutate(
            self::QUEUE_OPTION,
            array(),
            function( $queue ) use ( $media_id ) {
                foreach ( $queue as $queue_key => $job ) {
                    if ( is_array( $job ) && (int) ( $job['media_id'] ?? $queue_key ) === $media_id ) {
                        unset( $queue[ $queue_key ] );
                    }
                }
                return array( 'value' => $queue, 'result' => true );
            }
        );
    }

    private static function process_media_item( $media_id, $dry_run = false, $force = false ) {
        $row = self::get_docs_media_row( $media_id );
        if ( ! $row ) {
            if ( ! $dry_run ) self::update_derivative_state( $media_id, 'missing_source', 'The docs media item is missing its source record.' );
            return array(
                'status' => 'failed',
                'sample' => array(
                    'id'     => (int) $media_id,
                    'status' => 'missing_source',
                ),
            );
        }

        $source_path = self::resolve_source_path( $row );
        if ( is_wp_error( $source_path ) ) {
            if ( ! $dry_run ) self::update_derivative_state( $media_id, self::path_error_to_status( $source_path ), $source_path->get_error_message() );
            return array(
                'status' => 'failed',
                'sample' => array(
                    'id'     => (int) $media_id,
                    'status' => self::path_error_to_status( $source_path ),
                    'error'  => $source_path->get_error_message(),
                ),
            );
        }

        $source = self::inspect_source( $source_path, isset( $row['mime_type'] ) ? $row['mime_type'] : '' );
        if ( is_wp_error( $source ) ) {
            if ( ! $dry_run ) self::update_derivative_state( $media_id, self::path_error_to_status( $source ), $source->get_error_message() );
            return array(
                'status' => 'failed',
                'sample' => array(
                    'id'     => (int) $media_id,
                    'status' => self::path_error_to_status( $source ),
                    'error'  => $source->get_error_message(),
                ),
            );
        }

        if ( ! $force && ! self::needs_refresh( $row, $source['path'], false ) ) {
            if ( ! $dry_run ) self::update_derivative_state( $media_id, 'ready', '' );
            return array(
                'status' => 'ready',
                'sample' => array(
                    'id'     => (int) $media_id,
                    'status' => 'ready',
                    'cached' => true,
                ),
            );
        }

        $output_format = self::preferred_output_format( $source['path'] );
        if ( is_wp_error( $output_format ) ) {
            if ( ! $dry_run ) self::update_derivative_state( $media_id, 'failed', $output_format->get_error_message() );
            return array(
                'status' => 'failed',
                'sample' => array(
                    'id'     => (int) $media_id,
                    'status' => 'failed',
                    'error'  => $output_format->get_error_message(),
                ),
            );
        }

        $sample = array(
            'id'        => (int) $media_id,
            'scope'     => (string) $row['scope'],
            'tour_id'   => (int) $row['tour_id'],
            'mime_type' => (string) $source['mime'],
            'profiles'  => array_keys( self::profile_definitions() ),
        );

        if ( $dry_run ) {
            return array(
                'status' => 'ready',
                'sample' => $sample,
            );
        }

        $source_hash = @hash_file( 'sha256', $source['path'] );
        if ( false === $source_hash ) {
            $message = 'The Community Tour docs source image could not be fingerprinted.';
            self::update_derivative_state( $media_id, 'failed', $message );
            return array(
                'status' => 'failed',
                'sample' => $sample + array( 'error' => $message ),
            );
        }

        $dir = self::derivative_generation_dir_for_row( $row, $source_hash, true );
        if ( is_wp_error( $dir ) ) {
            $message = $dir->get_error_message();
            self::update_derivative_state( $media_id, 'failed', $message );
            return array(
                'status' => 'failed',
                'sample' => $sample + array( 'error' => $message ),
            );
        }
        if ( ! $dir || ! wp_mkdir_p( $dir ) ) {
            $message = 'Could not create the Community Tour docs derivative directory.';
            self::update_derivative_state( $media_id, 'failed', $message );
            return array(
                'status' => 'failed',
                'sample' => $sample + array( 'error' => $message ),
            );
        }

        $is_protected = self::is_protected_row( $row );
        $index_path = trailingslashit( $dir ) . 'index.php';
        @file_put_contents( $index_path, "<?php\n// Silence is golden.\n" );
        if ( $is_protected && file_exists( $index_path ) ) {
            @chmod( $index_path, 0600 );
        }

        $registry = array(
            'source_mtime' => file_exists( $source['path'] ) ? (int) filemtime( $source['path'] ) : 0,
            'source_sha256' => $source_hash,
            'recipe_version' => self::DERIVATIVE_RECIPE_VERSION,
            'updated_at'   => current_time( 'mysql' ),
            'source'       => array(
                'path' => $source['path'],
                'mime' => $source['mime'],
            ),
            'profiles'     => array(),
        );

        foreach ( self::profile_definitions() as $profile => $definition ) {
            $target_path = self::build_target_path( $dir, (string) $row['placeholder_id'], $definition['suffix'], $output_format['extension'] );
            $result = self::create_derivative( $source, $target_path, $definition, $output_format );
            if ( is_wp_error( $result ) ) {
                self::update_derivative_state( $media_id, 'failed', $result->get_error_message() );
                return array(
                    'status' => 'failed',
                    'sample' => $sample + array( 'error' => $result->get_error_message() ),
                );
            }

            if ( $is_protected ) {
                if ( ! self::path_belongs_to_derivative_dir( $target_path, $dir ) || ! @chmod( $target_path, 0600 ) ) {
                    $error = new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A protected documentation derivative was written outside its managed family.', 'community-tour' ) );
                    self::update_derivative_state( $media_id, 'failed', $error->get_error_message() );
                    return array(
                        'status' => 'failed',
                        'sample' => $sample + array( 'error' => $error->get_error_message() ),
                    );
                }
            }

            $profile_data = array(
                'path'      => wp_normalize_path( $target_path ),
                'url'       => self::path_to_url( $target_path ),
                'mime_type' => self::content_type_for_path( $target_path, $output_format['mime_type'] ),
                'width'     => (int) ( $result['width'] ?? 0 ),
                'height'    => (int) ( $result['height'] ?? 0 ),
                'bytes'     => (int) ( $result['bytes'] ?? 0 ),
                'converter' => (string) ( $result['converter'] ?? '' ),
            );
            if ( $is_protected ) {
                $driver = new Community_Tour_Protected_Local_Media_Storage();
                $key = $driver->key_for_path( realpath( $target_path ) ?: $target_path );
                if ( '' === $key ) {
                    $error = new WP_Error( 'protected_docs_media_key_failed', __( 'A protected documentation derivative key could not be created.', 'community-tour' ) );
                    self::update_derivative_state( $media_id, 'failed', $error->get_error_message() );
                    return array(
                        'status' => 'failed',
                        'sample' => $sample + array( 'error' => $error->get_error_message() ),
                    );
                }
                unset( $profile_data['path'], $profile_data['url'] );
                $profile_data['storage_key'] = $key;
            }
            $registry['profiles'][ $profile ] = $profile_data;
        }

        $latest_row = self::get_docs_media_row( $media_id );
        $latest_path = self::resolve_source_path( $latest_row ?: array() );
        $latest_hash = ! is_wp_error( $latest_path ) ? @hash_file( 'sha256', $latest_path ) : false;
        if ( ! is_string( $latest_hash ) || ! hash_equals( $source_hash, $latest_hash ) ) {
            self::remove_derivative_directory( $dir, self::is_protected_row( $row ) );
            self::update_derivative_state( $media_id, 'queued', 'The docs source changed while derivatives were being generated.' );
            self::queue_media_by_id( $media_id, 'source_changed', true );
            return array(
                'status' => 'retry',
                'sample' => $sample + array( 'status' => 'source_changed' ),
            );
        }

        $state_saved = self::update_derivative_state( $media_id, 'ready', '', $registry, $latest_row );
        if ( is_wp_error( $state_saved ) ) {
            return array(
                'status' => 'retry',
                'sample' => $sample + array( 'error' => $state_saved->get_error_message() ),
            );
        }
        self::cleanup_retired_derivatives( $row, $dir );
        return array(
            'status' => 'ready',
            'sample' => $sample,
        );
    }

    private static function get_docs_media_rows( $limit, $cursor ) {
        global $wpdb;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT *
                FROM {$wpdb->prefix}ct_docs_media
                WHERE id > %d
                ORDER BY id ASC
                LIMIT %d",
                max( 0, (int) $cursor ),
                max( 1, min( 500, (int) $limit ) )
            ),
            ARRAY_A
        );
    }

    private static function get_docs_media_row( $media_id ) {
        global $wpdb;
        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT *
                FROM {$wpdb->prefix}ct_docs_media
                WHERE id = %d
                LIMIT 1",
                (int) $media_id
            ),
            ARRAY_A
        );
    }

    private static function update_derivative_state( $media_id, $status, $error = '', $registry = null, $expected_row = null ) {
        global $wpdb;

        $data = array(
            'derivative_status' => sanitize_key( (string) $status ),
            'derivative_error'  => sanitize_text_field( (string) $error ),
            'updated_at'        => current_time( 'mysql' ),
        );

        $formats = array( '%s', '%s', '%s' );
        if ( null !== $registry ) {
            $data['derivative_registry'] = wp_json_encode( $registry );
            $formats[] = '%s';
        }

        $where = array( 'id' => (int) $media_id );
        $where_formats = array( '%d' );
        if ( is_array( $expected_row ) ) {
            // Do not overwrite a source replacement committed after the final read.
            foreach ( array( 'storage_key', 'file_url', 'scope', 'tour_id', 'placeholder_id', 'derivative_registry' ) as $field ) {
                $where[ $field ] = $expected_row[ $field ] ?? '';
                $where_formats[] = 'tour_id' === $field ? '%d' : '%s';
            }
        }
        $updated = $wpdb->update( $wpdb->prefix . 'ct_docs_media', $data, $where, $formats, $where_formats );
        if ( 0 === $updated && is_array( $expected_row ) ) {
            $current = self::get_docs_media_row( $media_id );
            if ( ! $current || ( $current['derivative_registry'] ?? '' ) !== ( $data['derivative_registry'] ?? '' ) || ( $current['derivative_status'] ?? '' ) !== $status ) {
                return new WP_Error( 'docs_media_source_changed', __( 'The documentation source changed before derivative publication.', 'community-tour' ) );
            }
        }
        if ( false === $updated ) {
            return new WP_Error( 'docs_media_state_failed', __( 'The documentation derivative state could not be persisted.', 'community-tour' ) );
        }
        return true;
    }

    private static function needs_refresh( $row, $source_path, $force = false ) {
        if ( ! empty( $force ) ) {
            return true;
        }

        $status = sanitize_key( (string) ( $row['derivative_status'] ?? '' ) );
        $registry = self::registry_array( isset( $row['derivative_registry'] ) ? $row['derivative_registry'] : '' );
        $profiles = isset( $registry['profiles'] ) && is_array( $registry['profiles'] ) ? $registry['profiles'] : array();

        if ( empty( $profiles ) || 'ready' !== $status ) {
            return true;
        }

        $source_mtime = file_exists( $source_path ) ? (int) filemtime( $source_path ) : 0;
        if ( (int) ( $registry['source_mtime'] ?? 0 ) !== $source_mtime ) {
            return true;
        }

        if ( self::DERIVATIVE_RECIPE_VERSION !== (string) ( $registry['recipe_version'] ?? '' ) ) {
            return true;
        }
        $source_hash = @hash_file( 'sha256', $source_path );
        if ( false === $source_hash || ! hash_equals( $source_hash, (string) ( $registry['source_sha256'] ?? '' ) ) ) {
            return true;
        }

        foreach ( array_keys( self::profile_definitions() ) as $profile ) {
            if ( ! self::stored_profile_exists( $profiles[ $profile ] ?? array(), $row ) ) {
                return true;
            }
        }

        return false;
    }

    private static function stored_profile_exists( $profile, $row = array() ) {
        if ( ! is_array( $profile ) ) {
            return false;
        }

        if ( ! empty( $profile['storage_key'] ) ) {
            $path = ( new Community_Tour_Protected_Local_Media_Storage() )->resolve( $profile['storage_key'] );
            return ! is_wp_error( $path ) && self::path_belongs_to_derivative_dir( $path, self::derivative_dir_for_row( $row, false ) );
        }

        if ( ! empty( $profile['path'] ) ) {
            $path = wp_normalize_path( (string) $profile['path'] );
            if ( '' !== $path && file_exists( $path ) && ( ! self::is_protected_row( $row ) || self::path_belongs_to_derivative_dir( $path, self::derivative_dir_for_row( $row, false ) ) ) ) {
                return true;
            }
        }

        if ( ! empty( $profile['url'] ) ) {
            $resolved = self::url_to_local_path( (string) $profile['url'] );
            if ( ! is_wp_error( $resolved ) && file_exists( $resolved ) ) {
                return true;
            }
        }

        return false;
    }

    private static function registry_array( $value ) {
        if ( is_string( $value ) && '' !== trim( $value ) ) {
            $decoded = json_decode( $value, true );
            if ( is_array( $decoded ) ) {
                return $decoded;
            }

            $decoded = json_decode( wp_unslash( $value ), true );
            return is_array( $decoded ) ? $decoded : array();
        }

        return is_array( $value ) ? $value : array();
    }

    private static function derivative_dir_for_row( $row, $create = false ) {
        $uploads = self::upload_dirs();
        if ( empty( $row['id'] ) ) {
            return '';
        }

        if ( self::is_protected_row( $row ) ) {
            return self::protected_derivative_dir_for_row( $row, $create );
        }
        if ( ! empty( $uploads['error'] ) ) {
            return '';
        }

        $scope = sanitize_key( (string) ( $row['scope'] ?? 'global' ) );
        if ( '' === $scope ) {
            $scope = 'global';
        }

        $tour_id = max( 0, (int) ( $row['tour_id'] ?? 0 ) );
        $base_dir = trailingslashit( $uploads['basedir'] ) . 'community-tour/docs-derivatives/' . $scope;
        if ( 'tour' === $scope ) {
            $base_dir .= '/tour_' . $tour_id;
        }

        return wp_normalize_path( $base_dir . '/' . (int) $row['id'] );
    }

    private static function derivative_generation_dir_for_row( $row, $source_hash, $create = false ) {
        $base_dir = self::derivative_dir_for_row( $row, $create );
        if ( is_wp_error( $base_dir ) || '' === $base_dir || ! self::is_protected_row( $row ) ) {
            return $base_dir;
        }
        $generation = 'v' . sanitize_title( self::DERIVATIVE_RECIPE_VERSION ) . '-' . substr( strtolower( (string) $source_hash ), 0, 24 );
        $generation_dir = wp_normalize_path( trailingslashit( $base_dir ) . $generation );
        if ( ! $create ) {
            return $generation_dir;
        }
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $ready = $driver->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        $root = realpath( $driver->get_root() );
        return self::ensure_protected_directory( $generation_dir, $root ?: '' );
    }

    private static function protected_derivative_dir_for_row( $row, $create = false ) {
        $driver = new Community_Tour_Protected_Local_Media_Storage();
        $ready = $driver->ensure_ready();
        if ( is_wp_error( $ready ) ) {
            return $ready;
        }
        $root = realpath( $driver->get_root() );
        if ( ! $root || ! is_dir( $root ) || is_link( $driver->get_root() ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The protected documentation derivative root is invalid.', 'community-tour' ) );
        }
        $base_dir = wp_normalize_path( trailingslashit( $root ) . 'docs-derivatives/tour_' . max( 0, (int) ( $row['tour_id'] ?? 0 ) ) . '/' . (int) $row['id'] );
        if ( ! self::path_is_within( $base_dir, $root ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The protected documentation derivative path escaped its root.', 'community-tour' ) );
        }
        if ( ! $create ) {
            return $base_dir;
        }
        return self::ensure_protected_directory( $base_dir, $root );
    }

    private static function ensure_protected_directory( $directory, $root = '' ) {
        $directory = wp_normalize_path( rtrim( (string) $directory, '/\\' ) );
        $root = '' !== $root ? wp_normalize_path( rtrim( (string) $root, '/\\' ) ) : wp_normalize_path( dirname( dirname( $directory ) ) );
        if ( '' === $directory || '' === $root || ! self::path_is_within( $directory, $root ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The protected documentation derivative path is invalid.', 'community-tour' ) );
        }
        $relative = ltrim( substr( $directory, strlen( trailingslashit( $root ) ) ), '/' );
        $cursor = $root;
        foreach ( array_filter( explode( '/', $relative ), static fn( $part ) => '' !== $part ) as $part ) {
            $cursor = trailingslashit( $cursor ) . $part;
            if ( is_link( $cursor ) ) {
                return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A protected documentation derivative directory is unsafe.', 'community-tour' ) );
            }
            if ( file_exists( $cursor ) ) {
                if ( ! is_dir( $cursor ) ) {
                    return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A protected documentation derivative directory is unsafe.', 'community-tour' ) );
                }
            } elseif ( ! wp_mkdir_p( $cursor ) ) {
                return new WP_Error( 'docs_media_derivative_mkdir_failed', __( 'The protected documentation derivative directory could not be created.', 'community-tour' ) );
            }
            if ( ! @chmod( $cursor, 0700 ) ) {
                return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A protected derivative directory could not be secured.', 'community-tour' ) );
            }
            clearstatcache( true, $cursor );
            if ( DIRECTORY_SEPARATOR !== '\\' && ( fileperms( $cursor ) & 0777 ) !== 0700 ) {
                return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'A protected derivative directory has unsafe permissions.', 'community-tour' ) );
            }
        }
        $real = realpath( $directory );
        if ( ! $real || ! is_dir( $real ) || is_link( $directory ) || ! self::path_is_within( $real, $root ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The protected documentation derivative directory is unsafe.', 'community-tour' ) );
        }
        return wp_normalize_path( $real );
    }

    private static function path_belongs_to_derivative_dir( $path, $dir ) {
        if ( is_wp_error( $dir ) || '' === $dir ) {
            return false;
        }

        $real_path = realpath( $path );
        $real_dir = realpath( $dir );
        if ( ! $real_path || ! $real_dir || ! is_file( $real_path ) || self::has_symlink_component( $path, $dir ) ) {
            return false;
        }

        return self::path_is_within( $real_path, $real_dir );
    }

    private static function path_is_within( $path, $root ) {
        $path = trailingslashit( wp_normalize_path( (string) $path ) );
        $root = trailingslashit( wp_normalize_path( (string) $root ) );
        return 0 === strpos( $path, $root );
    }

    private static function has_symlink_component( $path, $root ) {
        $path = wp_normalize_path( (string) $path );
        $root = rtrim( wp_normalize_path( (string) $root ), '/' );
        if ( '' === $path || '' === $root || 0 !== strpos( $path, $root ) ) {
            return true;
        }
        $relative = ltrim( substr( $path, strlen( $root ) ), '/' );
        $cursor = $root;
        foreach ( array_filter( explode( '/', $relative ), static fn( $part ) => '' !== $part ) as $part ) {
            $cursor = trailingslashit( $cursor ) . $part;
            if ( file_exists( $cursor ) && is_link( $cursor ) ) {
                return true;
            }
        }
        return false;
    }

    private static function remove_derivative_directory( $directory, $protected = false ) {
        if ( is_wp_error( $directory ) || '' === (string) $directory ) {
            return true;
        }
        if ( is_link( $directory ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The documentation derivative path is a symlink.', 'community-tour' ) );
        }
        if ( ! file_exists( $directory ) ) {
            return true;
        }
        if ( ! is_dir( $directory ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The documentation derivative path is not a safe directory.', 'community-tour' ) );
        }

        $real_dir = realpath( $directory );
        if ( ! $real_dir ) {
            return true;
        }
        if ( $protected ) {
            $driver = new Community_Tour_Protected_Local_Media_Storage();
            $ready = $driver->ensure_ready();
            $root = ! is_wp_error( $ready ) ? realpath( $driver->get_root() ) : false;
        } else {
            $uploads = self::upload_dirs();
            $root = ! empty( $uploads['error'] ) ? false : realpath( trailingslashit( $uploads['basedir'] ) . 'community-tour/docs-derivatives' );
        }
        if ( ! $root || ! self::path_is_within( $real_dir, $root ) || self::has_symlink_component( $directory, $root ) ) {
            return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The documentation derivative directory is outside managed storage.', 'community-tour' ) );
        }

        $items = scandir( $real_dir );
        if ( false === $items ) {
            return new WP_Error( 'docs_media_derivative_cleanup_failed', __( 'The documentation derivative family could not be inspected.', 'community-tour' ) );
        }
        foreach ( $items as $item_name ) {
            if ( '.' === $item_name || '..' === $item_name ) {
                continue;
            }
            $item_path = wp_normalize_path( trailingslashit( $real_dir ) . $item_name );
            if ( is_link( $item_path ) ) {
                return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The documentation derivative family contains a symlink.', 'community-tour' ) );
            }
            if ( is_dir( $item_path ) ) {
                $removed = self::remove_derivative_directory( $item_path, $protected );
                if ( is_wp_error( $removed ) ) {
                    return $removed;
                }
                continue;
            }
            if ( ! is_file( $item_path ) ) {
                continue;
            }
            if ( ! @unlink( $item_path ) && file_exists( $item_path ) ) {
                return new WP_Error( 'docs_media_derivative_delete_failed', __( 'A documentation derivative could not be deleted.', 'community-tour' ) );
            }
        }
        if ( ! @rmdir( $real_dir ) && is_dir( $real_dir ) ) {
            return new WP_Error( 'docs_media_derivative_cleanup_failed', __( 'The documentation derivative directory could not be removed.', 'community-tour' ) );
        }
        return true;
    }

    private static function cleanup_retired_derivatives( $row, $current_dir ) {
        if ( ! self::is_protected_row( $row ) ) {
            return true;
        }
        $row_dir = self::derivative_dir_for_row( $row, false );
        if ( is_wp_error( $row_dir ) || ! $row_dir || ! is_dir( $row_dir ) ) {
            return is_wp_error( $row_dir ) ? $row_dir : true;
        }
        $items = scandir( $row_dir );
        if ( false === $items ) {
            return new WP_Error( 'docs_media_derivative_cleanup_failed', __( 'The retired protected derivative families could not be inspected.', 'community-tour' ) );
        }
        $current_real = realpath( $current_dir );
        foreach ( $items as $item_name ) {
            if ( '.' === $item_name || '..' === $item_name ) {
                continue;
            }
            $item_path = wp_normalize_path( trailingslashit( $row_dir ) . $item_name );
            if ( $current_real && realpath( $item_path ) === $current_real ) {
                continue;
            }
            if ( is_link( $item_path ) ) {
                return new WP_Error( 'unsafe_docs_media_derivative_path', __( 'The retired protected derivative family contains a symlink.', 'community-tour' ) );
            }
            if ( is_dir( $item_path ) || is_file( $item_path ) ) {
                $removed = is_dir( $item_path ) ? self::remove_derivative_directory( $item_path, true ) : ( @unlink( $item_path ) ? true : new WP_Error( 'docs_media_derivative_delete_failed', __( 'A retired protected derivative could not be deleted.', 'community-tour' ) ) );
                if ( is_wp_error( $removed ) ) {
                    return $removed;
                }
            }
        }
        return true;
    }

    private static function inspect_source( $source_path, $fallback_mime = '' ) {
        $source_path = wp_normalize_path( $source_path );
        if ( '' === $source_path || ! file_exists( $source_path ) || ! is_readable( $source_path ) ) {
            return new WP_Error( 'missing_local_file', __( 'The Community Tour docs source image is missing or unreadable.', 'community-tour' ) );
        }

        $image = @getimagesize( $source_path );
        $mime_type = ! empty( $image['mime'] ) ? $image['mime'] : self::detect_mime_type( $source_path, $fallback_mime );
        if ( ! self::supports_source_mime( $mime_type ) ) {
            return new WP_Error( 'community_tour_unsupported_docs_media', __( 'Only JPEG, PNG, and WebP docs images can generate derivatives.', 'community-tour' ) );
        }

        return array(
            'path'   => $source_path,
            'mime'   => $mime_type,
            'width'  => isset( $image[0] ) ? (int) $image[0] : 0,
            'height' => isset( $image[1] ) ? (int) $image[1] : 0,
        );
    }

    private static function preferred_output_format( $source_path ) {
        $extension = strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) );
        $mime_type = self::mime_type_from_extension( $extension );
        $can_use_cwebp = self::should_try_cwebp() && ! is_wp_error( self::get_cwebp_binary() );

        if ( $can_use_cwebp || self::image_editor_supports_webp() ) {
            return array(
                'extension' => 'webp',
                'mime_type' => 'image/webp',
            );
        }

        if ( 'webp' === $extension ) {
            return new WP_Error( 'community_tour_docs_webp_unavailable', __( 'WebP derivatives require cwebp or WordPress WebP support on this host.', 'community-tour' ) );
        }

        if ( '' === $mime_type ) {
            return new WP_Error( 'community_tour_docs_output_unsupported', __( 'Could not determine an output format for Community Tour docs derivatives.', 'community-tour' ) );
        }

        return array(
            'extension' => $extension,
            'mime_type' => $mime_type,
        );
    }

    private static function create_derivative( $source, $target_path, $definition, $output_format ) {
        if ( ! wp_mkdir_p( dirname( $target_path ) ) ) {
            return new WP_Error( 'mkdir_failed', __( 'Could not create the Community Tour docs derivative directory.', 'community-tour' ) );
        }

        $result = null;
        if ( 'image/webp' === $output_format['mime_type'] && self::should_try_cwebp() ) {
            $result = self::convert_with_cwebp( $source, $target_path, $definition );
            if ( is_wp_error( $result ) && self::is_cwebp_required() ) {
                return $result;
            }
        }

        if ( is_wp_error( $result ) || null === $result ) {
            $result = self::convert_with_wordpress_editor( $source, $target_path, $definition, $output_format );
        }

        return $result;
    }

    private static function build_target_path( $dir, $base_name, $suffix, $extension ) {
        $base_name = sanitize_title( (string) $base_name );
        if ( '' === $base_name ) {
            $base_name = 'docs-media';
        }

        return trailingslashit( $dir ) . $base_name . $suffix . '.' . strtolower( (string) $extension );
    }

    private static function convert_with_cwebp( $source, $target_path, $definition ) {
        $binary = self::get_cwebp_binary();
        if ( is_wp_error( $binary ) ) {
            return $binary;
        }

        $fit = self::fit_dimensions(
            (int) $source['width'],
            (int) $source['height'],
            (int) $definition['max_width'],
            (int) $definition['max_height']
        );

        $tmp_path = $target_path . '.tmp-' . wp_generate_password( 8, false, false ) . '.webp';
        $command = escapeshellarg( $binary ) . ' -quiet -mt -metadata none -q ' . self::DEFAULT_QUALITY;
        if ( ! empty( $fit['needs_resize'] ) ) {
            $command .= ' -resize ' . (int) $fit['width'] . ' ' . (int) $fit['height'];
        }
        $command .= ' ' . escapeshellarg( $source['path'] ) . ' -o ' . escapeshellarg( $tmp_path );

        $execution = self::run_shell_command( $command );
        if ( is_wp_error( $execution ) ) {
            @unlink( $tmp_path );
            return $execution;
        }

        if ( 0 !== (int) $execution['exit_code'] || ! file_exists( $tmp_path ) ) {
            @unlink( $tmp_path );
            return new WP_Error( 'cwebp_failed', 'Community Tour docs cwebp conversion failed. ' . self::summarize_command_output( $execution['output'] ?? '' ) );
        }

        if ( ! @rename( $tmp_path, $target_path ) ) {
            @unlink( $tmp_path );
            return new WP_Error( 'rename_failed', __( 'Could not move the Community Tour docs derivative into place.', 'community-tour' ) );
        }

        $image = @getimagesize( $target_path );
        return array(
            'width'     => isset( $image[0] ) ? (int) $image[0] : (int) $fit['width'],
            'height'    => isset( $image[1] ) ? (int) $image[1] : (int) $fit['height'],
            'bytes'     => file_exists( $target_path ) ? (int) filesize( $target_path ) : 0,
            'converter' => 'cwebp',
        );
    }

    private static function convert_with_wordpress_editor( $source, $target_path, $definition, $output_format ) {
        if ( ! function_exists( 'wp_get_image_editor' ) ) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $editor = wp_get_image_editor( $source['path'] );
        if ( is_wp_error( $editor ) ) {
            return $editor;
        }

        $editor->set_quality( self::DEFAULT_QUALITY );

        $size = $editor->get_size();
        if ( ! empty( $size['width'] ) && ! empty( $size['height'] ) ) {
            $needs_resize = (int) $size['width'] > (int) $definition['max_width'] || (int) $size['height'] > (int) $definition['max_height'];
            if ( $needs_resize ) {
                $resized = $editor->resize( (int) $definition['max_width'], (int) $definition['max_height'], false );
                if ( is_wp_error( $resized ) ) {
                    return $resized;
                }
            }
        }

        $tmp_path = $target_path . '.tmp-' . wp_generate_password( 8, false, false ) . '.' . $output_format['extension'];
        $saved = $editor->save( $tmp_path, $output_format['mime_type'] );
        if ( is_wp_error( $saved ) ) {
            @unlink( $tmp_path );
            return $saved;
        }

        if ( ! @rename( $saved['path'], $target_path ) ) {
            @unlink( $saved['path'] );
            return new WP_Error( 'rename_failed', __( 'Could not move the generated Community Tour docs derivative into place.', 'community-tour' ) );
        }

        return array(
            'width'     => (int) $saved['width'],
            'height'    => (int) $saved['height'],
            'bytes'     => file_exists( $target_path ) ? (int) filesize( $target_path ) : 0,
            'converter' => 'wp_image_editor',
        );
    }

    private static function fit_dimensions( $width, $height, $max_width, $max_height ) {
        $width = max( 1, (int) $width );
        $height = max( 1, (int) $height );
        $max_width = max( 1, (int) $max_width );
        $max_height = max( 1, (int) $max_height );

        $scale = min( 1, $max_width / $width, $max_height / $height );
        $next_width = max( 1, (int) round( $width * $scale ) );
        $next_height = max( 1, (int) round( $height * $scale ) );

        return array(
            'width'        => $next_width,
            'height'       => $next_height,
            'needs_resize' => $next_width !== $width || $next_height !== $height,
        );
    }

    private static function should_try_cwebp() {
        return in_array( self::get_converter_mode(), array( 'auto', 'cwebp', 'cwebp-only' ), true );
    }

    private static function is_cwebp_required() {
        return 'cwebp-only' === self::get_converter_mode();
    }

    private static function get_converter_mode() {
        $mode = strtolower( trim( self::config_value( 'COMMUNITY_TOUR_MEDIA_CONVERTER', 'IARF_MEDIA_CONVERTER' ) ) );
        if ( '' === $mode ) {
            $mode = 'auto';
        }
        if ( in_array( $mode, array( 'wordpress', 'wp_editor', 'wp-image-editor' ), true ) ) {
            return 'wp';
        }
        if ( in_array( $mode, array( 'auto', 'wp', 'cwebp', 'cwebp-only' ), true ) ) {
            return $mode;
        }

        return 'auto';
    }

    private static function get_cwebp_binary() {
        static $binary = null;

        if ( null !== $binary ) {
            return $binary;
        }

        $configured = trim( self::config_value( 'COMMUNITY_TOUR_MEDIA_CWEBP_BIN', 'IARF_MEDIA_CWEBP_BIN' ) );
        $candidates = array();
        if ( '' !== $configured ) {
            $candidates[] = $configured;
        }
        $candidates[] = '/usr/bin/cwebp';
        $candidates[] = '/usr/local/bin/cwebp';
        $candidates[] = 'cwebp';

        foreach ( array_unique( $candidates ) as $candidate ) {
            $probe = self::run_shell_command( escapeshellarg( $candidate ) . ' -version' );
            if ( ! is_wp_error( $probe ) && 0 === (int) $probe['exit_code'] ) {
                $binary = $candidate;
                return $binary;
            }
        }

        $binary = new WP_Error( 'cwebp_unavailable', 'cwebp is not available on this server.' );
        return $binary;
    }

    public static function detect_cwebp_binary() {
        $binary = self::get_cwebp_binary();
        return is_wp_error( $binary ) ? '' : $binary;
    }

    private static function run_shell_command( $command ) {
        if ( function_exists( 'exec' ) ) {
            $output = array();
            $exit_code = 1;
            @exec( $command . ' 2>&1', $output, $exit_code );

            return array(
                'exit_code' => (int) $exit_code,
                'output'    => implode( "\n", $output ),
            );
        }

        if ( function_exists( 'proc_open' ) ) {
            $descriptors = array(
                1 => array( 'pipe', 'w' ),
                2 => array( 'pipe', 'w' ),
            );
            $process = @proc_open( $command, $descriptors, $pipes );
            if ( ! is_resource( $process ) ) {
                return new WP_Error( 'command_failed', __( 'Could not start the Community Tour docs derivative command.', 'community-tour' ) );
            }

            $output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
            fclose( $pipes[1] );
            fclose( $pipes[2] );

            return array(
                'exit_code' => (int) proc_close( $process ),
                'output'    => $output,
            );
        }

        return new WP_Error( 'shell_disabled', __( 'Neither exec nor proc_open is available for cwebp conversion.', 'community-tour' ) );
    }

    private static function summarize_command_output( $output ) {
        $output = trim( preg_replace( '/\s+/', ' ', (string) $output ) );
        return '' === $output ? '' : substr( $output, 0, 240 );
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

        return hash( 'sha256', uniqid( 'community-tour-docs-media-', true ) . mt_rand() );
    }

    private static function upload_dirs() {
        $uploads = wp_upload_dir();
        return array(
            'basedir' => wp_normalize_path( rtrim( $uploads['basedir'], '/\\' ) ),
            'baseurl' => rtrim( $uploads['baseurl'], '/' ),
            'error'   => ! empty( $uploads['error'] ) ? $uploads['error'] : '',
        );
    }

    private static function is_protected_row( $row ) {
        return is_array( $row ) && ( 'tour' === ( $row['scope'] ?? '' ) || ! empty( $row['storage_key'] ) );
    }

    private static function resolve_source_path( $row ) {
        if ( ! is_array( $row ) ) {
            return new WP_Error( 'missing_local_file', __( 'The Community Tour docs media source record is missing.', 'community-tour' ) );
        }
        if ( class_exists( 'Community_Tour_Docs_Media_Delivery_Service' ) ) {
            $delivery = new Community_Tour_Docs_Media_Delivery_Service(
                new Community_Tour_Docs_Media_Repository(),
                new Community_Tour_Docs_Media_Preparation_Service()
            );
            return $delivery->resolve_media_path( $row, 'original' );
        }
        return self::url_to_local_path( $row['file_url'] ?? '' );
    }

    private static function url_to_local_path( $url ) {
        $dirs = self::upload_dirs();
        if ( ! empty( $dirs['error'] ) ) {
            return new WP_Error( 'uploads_error', $dirs['error'] );
        }

        $clean_url = strtok( (string) $url, '?#' );
        if ( 0 !== strpos( $clean_url, $dirs['baseurl'] . '/' ) ) {
            return new WP_Error( 'external_media', __( 'Only local uploads can be processed as Community Tour docs derivatives.', 'community-tour' ) );
        }

        $relative = ltrim( substr( $clean_url, strlen( $dirs['baseurl'] ) ), '/' );
        $path = wp_normalize_path( $dirs['basedir'] . '/' . $relative );
        $real = file_exists( $path ) ? wp_normalize_path( realpath( $path ) ) : '';
        if ( ! $real || 0 !== strpos( $real, $dirs['basedir'] ) ) {
            return new WP_Error( 'missing_local_file', __( 'The local Community Tour docs media file is missing or outside uploads.', 'community-tour' ) );
        }

        return $real;
    }

    private static function path_to_url( $path ) {
        $dirs = self::upload_dirs();
        $path = wp_normalize_path( $path );
        if ( 0 !== strpos( $path, $dirs['basedir'] ) ) {
            return '';
        }

        return $dirs['baseurl'] . '/' . ltrim( substr( $path, strlen( $dirs['basedir'] ) ), '/' );
    }

    private static function supports_source_mime( $mime_type ) {
        return in_array( (string) $mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true );
    }

    private static function detect_mime_type( $path, $fallback = '' ) {
        if ( '' !== (string) $fallback ) {
            return (string) $fallback;
        }

        $ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
        if ( 'svg' === $ext ) {
            return 'image/svg+xml';
        }

        return function_exists( 'mime_content_type' ) ? (string) mime_content_type( $path ) : '';
    }

    private static function mime_type_from_extension( $extension ) {
        $map = array(
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        );

        return $map[ $extension ] ?? '';
    }

    private static function image_editor_supports_webp() {
        if ( ! function_exists( 'wp_image_editor_supports' ) ) {
            require_once ABSPATH . 'wp-includes/media.php';
        }

        return (bool) wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
    }

    private static function content_type_for_path( $path, $fallback_mime = '' ) {
        $ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
        $mime = self::mime_type_from_extension( $ext );
        return '' !== $mime ? $mime : self::detect_mime_type( $path, $fallback_mime );
    }

    private static function path_error_to_status( $error ) {
        if ( ! is_wp_error( $error ) ) {
            return 'failed';
        }

        if ( in_array( $error->get_error_code(), array( 'missing_local_file', 'uploads_error', 'missing_file', 'private_media_missing' ), true ) ) {
            return 'missing_source';
        }

        if ( 'external_media' === $error->get_error_code() ) {
            return 'not_applicable';
        }

        if ( 'community_tour_unsupported_docs_media' === $error->get_error_code() ) {
            return 'unsupported';
        }

        return 'failed';
    }

    private static function config_value( $key, $legacy_key = '' ) {
        if ( defined( $key ) ) {
            $value = (string) constant( $key );
        } else {
            $value = getenv( $key );
            $value = false === $value ? '' : (string) $value;
        }

        if ( '' === $value && '' !== $legacy_key ) {
            if ( defined( $legacy_key ) ) {
                $value = (string) constant( $legacy_key );
            } else {
                $legacy_value = getenv( $legacy_key );
                $value = false === $legacy_value ? '' : (string) $legacy_value;
            }
        }

        return (string) apply_filters( 'community_tour_media_config_value', $value, $key, $legacy_key );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'Community_Tour_Docs_Media_Derivative_CLI' ) ) {
    class Community_Tour_Docs_Media_Derivative_CLI {
        /**
         * Queue and process Community Tour docs image derivatives.
         *
         * ## OPTIONS
         *
         * [--limit=<number>]
         * : Number of ct_docs_media rows to scan or queue jobs to process in one run.
         *
         * [--cursor=<number>]
         * : Continue scanning ct_docs_media rows after this ID.
         *
         * [--time-budget=<seconds>]
         * : Maximum processing time budget for queued jobs.
         *
         * [--dry-run]
         * : Report eligible docs media without queuing or processing anything.
         *
         * [--force]
         * : Re-queue docs media even if derivative metadata already looks current.
         *
         * [--process-only]
         * : Skip the scan/queue phase and only drain the existing queue.
         *
         * ## EXAMPLES
         *
         *     wp community-tour process-docs-media --dry-run
         *     wp community-tour process-docs-media --limit=50 --time-budget=45
         *     wp community-tour process-docs-media --process-only --limit=20
         */
        public function process_docs_media( $args, $assoc_args ) {
            unset( $args );

            $limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 50;
            $cursor = isset( $assoc_args['cursor'] ) ? max( 0, (int) $assoc_args['cursor'] ) : 0;
            $time_budget = isset( $assoc_args['time-budget'] ) ? max( 5, (int) $assoc_args['time-budget'] ) : 30;
            $dry_run = isset( $assoc_args['dry-run'] );
            $force = isset( $assoc_args['force'] );
            $process_only = isset( $assoc_args['process-only'] );

            if ( ! $process_only ) {
                $scan = Community_Tour_Docs_Media_Derivative_Service::scan_and_queue_media( $limit, $cursor, $dry_run, $force );
                WP_CLI::line( wp_json_encode( $scan, JSON_PRETTY_PRINT ) );

                if ( $dry_run ) {
                    WP_CLI::success( 'Dry-run complete. Re-run without --dry-run to queue and process Community Tour docs media derivatives.' );
                    return;
                }
            }

            $processed = Community_Tour_Docs_Media_Derivative_Service::process_queue( $limit, $time_budget, $dry_run, $force );
            WP_CLI::line( wp_json_encode( $processed, JSON_PRETTY_PRINT ) );
            WP_CLI::success( 'Community Tour docs media derivative processing finished.' );
        }
    }

    $community_tour_docs_media_derivative_cli = new Community_Tour_Docs_Media_Derivative_CLI();
    WP_CLI::add_command( 'community-tour process-docs-media', array( $community_tour_docs_media_derivative_cli, 'process_docs_media' ) );
}
