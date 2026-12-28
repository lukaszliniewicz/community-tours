<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-signed-media-url-service.php';
require_once __DIR__ . '/class-docs-page-service.php';
require_once __DIR__ . '/class-docs-markdown-service.php';
require_once __DIR__ . '/class-docs-media-service.php';

class Community_Tour_Docs_Service {

    private $markdown_service;
    private $media_service;
    const MAX_MARKDOWN_BYTES = 512 * 1024;
    const MAX_PLACEHOLDERS = 200;
    const MAX_MEDIA_FILE_BYTES = 32 * 1024 * 1024;
    const MAX_IMAGE_AXIS = 20000;
    const MAX_IMAGE_PIXELS = 40000000;
    const MAX_USER_MEDIA_BYTES = 2 * 1024 * 1024 * 1024;
    const MAX_TOUR_MEDIA_BYTES = 5 * 1024 * 1024 * 1024;
    const MAX_SITE_MEDIA_BYTES = 50 * 1024 * 1024 * 1024;
    const MAX_ANNOTATION_ELEMENTS = 80;
    const PRIVACY_MIGRATION_HOOK = 'community_tour_migrate_docs_media_to_protected_storage';
    const PRIVACY_MIGRATION_OPTION = 'community_tour_docs_media_privacy_migration';
    const PRIVACY_MIGRATION_VERSION = '2026-07-30-v1';
    const HELP_SLUG       = 'help';
    const HELP_TITLE      = 'Help';
    const HELP_SHORTCODE  = '[community_tour_help]';
    const LEGACY_DOCS_SLUG = 'docs';

    /** What stands above the help until somebody writes their own. */
    public static function default_heading() {
        return __( 'How to use the tours', 'community-tour' );
    }

    public static function default_intro() {
        return __( 'For the people who travel, and for those who plan it.', 'community-tour' );
    }

    public function __construct() {
        $this->markdown_service = new Community_Tour_Docs_Markdown_Service();
        $this->media_service = new Community_Tour_Docs_Media_Service( $this->markdown_service );
    }

    private function get_markdown_service() {
        if ( ! $this->markdown_service ) {
            $this->markdown_service = new Community_Tour_Docs_Markdown_Service();
        }

        return $this->markdown_service;
    }

    private function get_media_service() {
        if ( ! $this->media_service ) {
            $this->media_service = new Community_Tour_Docs_Media_Service( $this->get_markdown_service() );
        }

        return $this->media_service;
    }

    public static function register_hooks() {
        Community_Tour_Docs_Page_Service::register_hooks();
        add_action( 'init', array( __CLASS__, 'maybe_schedule_privacy_migration' ), 21 );
        add_action( self::PRIVACY_MIGRATION_HOOK, array( __CLASS__, 'process_privacy_migration_batch' ) );
    }

    public static function maybe_schedule_privacy_migration() {
        $state = get_option( self::PRIVACY_MIGRATION_OPTION, array() );
        if ( is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' ) && ! empty( $state['complete'] ) ) {
            return;
        }
        if ( ! wp_next_scheduled( self::PRIVACY_MIGRATION_HOOK ) ) {
            $next_retry_at = is_array( $state ) ? (int) ( $state['next_retry_at'] ?? 0 ) : 0;
            wp_schedule_single_event( max( time() + 15, $next_retry_at ), self::PRIVACY_MIGRATION_HOOK );
        }
    }

    public static function process_privacy_migration_batch() {
        global $wpdb;
        $service = new self();
        $state = get_option( self::PRIVACY_MIGRATION_OPTION, array() );
        $same_version = is_array( $state ) && self::PRIVACY_MIGRATION_VERSION === ( $state['version'] ?? '' );
        $cursor = $same_version ? max( 0, (int) ( $state['cursor'] ?? 0 ) ) : 0;
        $pass = $same_version ? max( 1, (int) ( $state['pass'] ?? 1 ) ) : 1;
        $failure_count = $same_version ? max( 0, (int) ( $state['failure_count'] ?? 0 ) ) : 0;
        $failures = $same_version && is_array( $state['failures'] ?? null ) ? $state['failures'] : array();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_docs_media
                WHERE scope = 'tour' AND id > %d
                ORDER BY id ASC
                LIMIT 20",
                $cursor
            ),
            ARRAY_A
        );

        foreach ( (array) $rows as $row ) {
            $cursor = max( $cursor, (int) $row['id'] );
            if ( empty( $row['storage_key'] ) && empty( $row['file_url'] ) ) {
                continue; // An empty slot has nothing to move.
            }
            if ( ! empty( $row['storage_key'] ) ) {
                $path = $service->resolve_media_path( $row );
                if ( ! is_wp_error( $path ) && (int) ( $row['file_size'] ?? 0 ) !== (int) filesize( $path ) ) {
                    $wpdb->update(
                        $wpdb->prefix . 'ct_docs_media',
                        array( 'file_size' => (int) filesize( $path ) ),
                        array( 'id' => (int) $row['id'], 'storage_key' => $row['storage_key'] ),
                        array( '%d' ),
                        array( '%d', '%s' )
                    );
                }
                continue;
            }

            $source = $service->resolve_media_path( $row );
            if ( is_wp_error( $source ) ) {
                $failure_count++;
                if ( count( $failures ) < 50 ) {
                    $failures[] = array( 'id' => (int) $row['id'], 'error' => $source->get_error_code() );
                }
                continue;
            }

            $driver = new Community_Tour_Protected_Local_Media_Storage();
            $key_dir = 'docs/tour_' . (int) $row['tour_id'];
            $target_name = wp_unique_filename( trailingslashit( $driver->get_root() ) . $key_dir, bin2hex( random_bytes( 12 ) ) . '-' . sanitize_file_name( $row['file_name'] ?: basename( $source ) ) );
            $stored = $driver->store( $source, $key_dir . '/' . $target_name, false );
            if ( is_wp_error( $stored ) ) {
                $failure_count++;
                if ( count( $failures ) < 50 ) {
                    $failures[] = array( 'id' => (int) $row['id'], 'error' => $stored->get_error_code() );
                }
                continue;
            }

            $updated = $wpdb->update(
                $wpdb->prefix . 'ct_docs_media',
                array(
                    'file_name'           => basename( $stored['path'] ),
                    'file_url'            => self::protected_media_url( (int) $row['id'], null, (int) $row['tour_id'] ),
                    'storage_key'         => $stored['key'],
                    'file_size'           => (int) filesize( $stored['path'] ),
                    'derivative_status'   => 'protected',
                    'derivative_error'    => '',
                    'derivative_registry' => '',
                    'updated_at'          => current_time( 'mysql' ),
                ),
                array( 'id' => (int) $row['id'], 'storage_key' => $row['storage_key'] ?? '', 'file_url' => $row['file_url'] ?? '', 'scope' => $row['scope'], 'tour_id' => (int) $row['tour_id'], 'placeholder_id' => $row['placeholder_id'] ?? '' ),
                array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ),
                array( '%d', '%s', '%s', '%s', '%d', '%s' )
            );
            if ( 1 !== $updated ) {
                $driver->delete( $stored['key'] );
                $failure_count++;
                if ( count( $failures ) < 50 ) {
                    $failures[] = array( 'id' => (int) $row['id'], 'error' => 'media_record_update_failed' );
                }
                continue;
            }

            if ( class_exists( 'Community_Tour_Docs_Media_Derivative_Service' ) ) {
                Community_Tour_Docs_Media_Derivative_Service::cleanup_media_item( (int) $row['id'], $row );
            }
            // A legacy reference may point at another product's attachment.
            // Copying it grants no ownership of that original.
            $uploads = wp_upload_dir();
            $owned_root = realpath( trailingslashit( $uploads['basedir'] ) . 'community-tour/docs' );
            $resolved_source = realpath( $source );
            if ( $owned_root && $resolved_source && ! is_link( $source ) && 0 === strpos( wp_normalize_path( $resolved_source ), trailingslashit( wp_normalize_path( $owned_root ) ) ) ) {
                @unlink( $source );
            }
        }

        $end_of_pass = count( (array) $rows ) < 20;
        $complete = $end_of_pass && 0 === $failure_count;
        $next_retry_at = 0;
        $last_failure_count = $same_version ? (int) ( $state['last_failure_count'] ?? 0 ) : 0;
        $last_failures = $same_version && is_array( $state['last_failures'] ?? null ) ? $state['last_failures'] : array();
        if ( $end_of_pass && $failure_count > 0 ) {
            $last_failure_count = $failure_count;
            $last_failures = $failures;
            $cursor = 0;
            $pass++;
            $failure_count = 0;
            $failures = array();
            $next_retry_at = time() + min( 6 * HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS * ( 2 ** min( 6, $pass - 2 ) ) );
        }
        update_option(
            self::PRIVACY_MIGRATION_OPTION,
            array(
                'version'            => self::PRIVACY_MIGRATION_VERSION,
                'cursor'             => $cursor,
                'pass'               => $pass,
                'complete'           => $complete,
                'failure_count'      => $failure_count,
                'failures'           => $failures,
                'last_failure_count' => $last_failure_count,
                'last_failures'      => $last_failures,
                'next_retry_at'      => $next_retry_at,
            ),
            false
        );
        if ( ! $complete && ! wp_next_scheduled( self::PRIVACY_MIGRATION_HOOK ) ) {
            wp_schedule_single_event( max( time() + 30, $next_retry_at ), self::PRIVACY_MIGRATION_HOOK );
        }
    }

    /**
     * Run the protected-docs migration synchronously for deployment gates.
     *
     * @return true|WP_Error
     */
    public static function run_privacy_migration_to_completion( $maximum_batches = 5000 ) {
        $maximum_batches = max( 1, min( 5000, (int) $maximum_batches ) );
        for ( $batch = 0; $batch < $maximum_batches; $batch++ ) {
            $before = get_option( self::PRIVACY_MIGRATION_OPTION, array() );
            if (
                is_array( $before )
                && self::PRIVACY_MIGRATION_VERSION === ( $before['version'] ?? '' )
                && ! empty( $before['complete'] )
            ) {
                return true;
            }

            self::process_privacy_migration_batch();
            $after = get_option( self::PRIVACY_MIGRATION_OPTION, array() );
            if (
                is_array( $after )
                && self::PRIVACY_MIGRATION_VERSION === ( $after['version'] ?? '' )
                && ! empty( $after['complete'] )
            ) {
                return true;
            }
            if (
                is_array( $before )
                && is_array( $after )
                && (int) ( $after['pass'] ?? 1 ) > (int) ( $before['pass'] ?? 1 )
                && (int) ( $after['last_failure_count'] ?? 0 ) > 0
            ) {
                return new WP_Error(
                    'docs_privacy_migration_failed',
                    sprintf(
                        'Documentation privacy migration could not move %d legacy rows.',
                        (int) $after['last_failure_count']
                    ),
                    array( 'failures' => $after['last_failures'] ?? array() )
                );
            }
            if ( $before === $after ) {
                return new WP_Error( 'docs_privacy_migration_stalled', __( 'Documentation privacy migration made no progress.', 'community-tour' ) );
            }
        }

        return new WP_Error( 'docs_privacy_migration_incomplete', __( 'Documentation privacy migration exceeded its deployment batch budget.', 'community-tour' ) );
    }

    public static function get_help_slug() {
        return Community_Tour_Docs_Page_Service::get_help_slug();
    }

    public function get_docs_page_url() {
        return ( new Community_Tour_Docs_Page_Service() )->get_docs_page_url();
    }

    public function normalize_scope( $scope, $tour_id = 0 ) {
        return $this->get_markdown_service()->normalize_scope( $scope, $tour_id );
    }

    public function default_markdown() {
        return $this->get_markdown_service()->default_markdown();
    }

    public function parse_placeholder_tokens( $markdown ) {
        return $this->get_markdown_service()->parse_placeholder_tokens( $markdown );
    }

    public function extract_placeholders( $markdown ) {
        return $this->get_markdown_service()->extract_placeholders( $markdown );
    }

    public function parse_sections( $markdown ) {
        return $this->get_markdown_service()->parse_sections( $markdown );
    }

    private function get_raw_source( $scope, $tour_id ) {
        global $wpdb;
        list( $scope, $tour_id ) = $this->normalize_scope( $scope, $tour_id );

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}ct_docs WHERE scope = %s AND tour_id = %d",
                $scope,
                $tour_id
            ),
            ARRAY_A
        );
    }

    public function get_source( $scope, $tour_id = 0 ) {
        list( $scope, $tour_id ) = $this->normalize_scope( $scope, $tour_id );
        $row = $this->get_raw_source( $scope, $tour_id );

        if ( ! $row && 'global' === $scope ) {
            $markdown = $this->default_markdown();
        } elseif ( ! $row ) {
            $markdown = '';
        } else {
            $markdown = (string) $row['markdown'];
        }

        return array(
            'scope'        => $scope,
            'tour_id'      => $tour_id,
            'markdown'     => $markdown,
            'placeholders' => $this->extract_placeholders( $markdown ),
            'sections'     => $this->parse_sections( $markdown ),
            'updated_at'   => $row ? $row['updated_at'] : '',
            'revision'     => md5( $markdown ),
        );
    }

    /**
     * Store the help text. Media slots and their files are never removed here.
     *
     * @param string|null $base_revision Revision the writer loaded; null skips the conflict check.
     */
    public function save_source( $scope, $tour_id, $markdown, $base_revision = null, $request = null ) {
        global $wpdb;
        list( $scope, $tour_id ) = $this->normalize_scope( $scope, $tour_id );

        if ( 'tour' === $scope && $tour_id <= 0 ) {
            return new WP_Error( 'invalid_tour', __( 'A tour id is required for tour help.', 'community-tour' ), array( 'status' => 400 ) );
        }

        $markdown = (string) $markdown;
        if ( strlen( $markdown ) > self::MAX_MARKDOWN_BYTES ) {
            return new WP_Error( 'docs_too_large', __( 'Documentation markdown is too large.', 'community-tour' ), array( 'status' => 413 ) );
        }
        if ( count( $this->parse_placeholder_tokens( $markdown ) ) > self::MAX_PLACEHOLDERS ) {
            return new WP_Error( 'too_many_docs_placeholders', __( 'Documentation may contain at most 200 media placeholders.', 'community-tour' ), array( 'status' => 413 ) );
        }

        $existing = $this->get_raw_source( $scope, $tour_id );
        $previous = $this->get_source( $scope, $tour_id )['markdown'];
        $checked  = null !== $base_revision && $markdown !== $previous;
        $conflict = new WP_Error( 'docs_conflict', __( 'Someone else saved this help page after you opened it. Your text has not been saved.', 'community-tour' ), array( 'status' => 409 ) );
        if ( $checked && md5( $previous ) !== $base_revision ) {
            return $conflict;
        }

        $data = array(
            'scope'      => $scope,
            'tour_id'    => $tour_id,
            'markdown'   => $markdown,
            'updated_by' => get_current_user_id(),
            'updated_at' => current_time( 'mysql' ),
        );

        if ( $existing ) {
            $where = array( 'id' => (int) $existing['id'] );
            if ( $checked ) {
                // Also refuse a save that landed between the read above and this write.
                $where['markdown'] = $previous;
            }
            $written = $wpdb->update( $wpdb->prefix . 'ct_docs', $data, $where );
            if ( $checked && 0 === $written ) {
                return $conflict;
            }
        } else {
            $data['created_at'] = current_time( 'mysql' );
            $written = $wpdb->insert( $wpdb->prefix . 'ct_docs', $data );
        }

        if ( false === $written ) {
            return new WP_Error( 'docs_save_failed', __( 'The help page could not be saved. Please try again.', 'community-tour' ), array( 'status' => 500 ) );
        }

        $this->sync_placeholder_slots( $scope, $tour_id, $markdown, $previous );

        return $this->get_admin_document( $scope, $tour_id, $request );
    }

    /**
     * Create a slot for each new token. An existing slot takes a token's caption,
     * alt text or poster only when this save changed it, so that details edited
     * in the slot itself are kept.
     */
    private function sync_placeholder_slots( $scope, $tour_id, $markdown, $previous_markdown ) {
        global $wpdb;
        $previous = array_column( $this->parse_placeholder_tokens( $previous_markdown ), null, 'placeholder_id' );
        $fields   = array(
            'caption'    => array( 'sanitize_textarea_field', Community_Tour_Docs_Media_Service::MAX_CAPTION_CHARS ),
            'alt_text'   => array( 'sanitize_text_field', Community_Tour_Docs_Media_Service::MAX_ALT_TEXT_CHARS ),
            'poster_url' => array( 'esc_url_raw', Community_Tour_Docs_Media_Service::MAX_POSTER_URL_CHARS ),
        );

        foreach ( $this->parse_placeholder_tokens( $markdown ) as $placeholder ) {
            $placeholder_id = $placeholder['placeholder_id'];
            $existing = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}ct_docs_media WHERE scope = %s AND tour_id = %d AND placeholder_id = %s",
                    $scope,
                    $tour_id,
                    $placeholder_id
                ),
                ARRAY_A
            );
            $metadata = array();
            foreach ( $fields as $field => list( $sanitize, $limit ) ) {
                $value = $placeholder[ $field ] ?? '';
                if ( '' === $value || ( $existing && ( $previous[ $placeholder_id ][ $field ] ?? '' ) === $value ) ) {
                    continue;
                }
                $metadata[ $field ] = mb_substr( $sanitize( $value ), 0, $limit );
            }

            if ( ! $existing ) {
                $wpdb->insert(
                    $wpdb->prefix . 'ct_docs_media',
                    array(
                        'scope'          => $scope,
                        'tour_id'        => $tour_id,
                        'placeholder_id' => $placeholder_id,
                        'user_id'        => get_current_user_id(),
                        'created_at'     => current_time( 'mysql' ),
                        'updated_at'     => current_time( 'mysql' ),
                    ) + $metadata
                );
            } elseif ( ! empty( $metadata ) ) {
                $metadata['updated_at'] = current_time( 'mysql' );
                $wpdb->update( $wpdb->prefix . 'ct_docs_media', $metadata, array( 'id' => (int) $existing['id'] ) );
            }
        }
    }

    public function get_media( $scope, $tour_id = 0, $include_empty = true, $request = null ) {
        global $wpdb;
        list( $scope, $tour_id ) = $this->normalize_scope( $scope, $tour_id );

        $sql = $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ct_docs_media WHERE scope = %s AND tour_id = %d",
            $scope,
            $tour_id
        );

        if ( ! $include_empty ) {
            $sql .= " AND (file_url != '' OR storage_key != '')";
        }

        $sql .= ' ORDER BY placeholder_id ASC';
        $items = array();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above; only fixed text is appended
        foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $item ) {
            $items[] = $this->prepare_media_item( $item, $request );
        }
        return $items;
    }

    /** Filled slots used by the page, with only the fields readers need. */
    private function get_public_media( $scope, $tour_id, $markdown, $request ) {
        $used   = array_fill_keys( $this->extract_placeholders( $markdown ), true );
        $public = array_fill_keys( array( 'placeholder_id', 'file_url', 'thumb_url', 'card_url', 'large_url', 'hero_url', 'mime_type', 'alt_text', 'caption', 'poster_url', 'annotations' ), true );
        $media  = array();
        foreach ( $this->get_media( $scope, $tour_id, false, $request ) as $item ) {
            if ( isset( $used[ $item['placeholder_id'] ] ) ) {
                $media[] = array_intersect_key( $item, $public );
            }
        }
        return $media;
    }

    private function validate_declared_placeholder( $scope, $tour_id, $placeholder_id ) {
        $source = $this->get_source( $scope, $tour_id );
        $placeholders = array_fill_keys( $source['placeholders'], true );
        return isset( $placeholders[ $placeholder_id ] )
            ? true
            : new WP_Error(
                'undeclared_docs_placeholder',
                __( 'Add this media placeholder to the documentation and save it before uploading media.', 'community-tour' ),
                array( 'status' => 400 )
            );
    }

    public function get_admin_document( $scope, $tour_id = 0, $request = null ) {
        list( $scope, $tour_id ) = $this->normalize_scope( $scope, $tour_id );
        $source = $this->get_source( $scope, $tour_id );

        $source['media']         = $this->get_media( $scope, $tour_id, true, $request );
        $source['docs_page_url'] = $this->get_docs_page_url();
        $source['export_url']    = rest_url( 'community-tour/v1/docs/export?scope=' . rawurlencode( $scope ) . '&tour_id=' . (int) $tour_id );

        return $source;
    }

    public function get_public_document( $tour_id = 0, $request = null ) {
        $global = $this->get_source( 'global', 0 );
        $global['media'] = $this->get_public_media( 'global', 0, $global['markdown'], $request );

        $parts = array(
            array(
                'scope'        => 'global',
                'tour_id'      => 0,
                'label'        => __( 'App Guide', 'community-tour' ),
                'markdown'     => $global['markdown'],
                'sections'     => $global['sections'],
                'placeholders' => $global['placeholders'],
                'media'        => $global['media'],
            ),
        );

        if ( (int) $tour_id > 0 ) {
            $tour = $this->get_source( 'tour', (int) $tour_id );
            if ( ! empty( trim( $tour['markdown'] ) ) ) {
                $tour['media'] = $this->get_public_media( 'tour', (int) $tour_id, $tour['markdown'], $request );
                $parts[] = array(
                    'scope'        => 'tour',
                    'tour_id'      => (int) $tour_id,
                    'label'        => __( 'This Tour', 'community-tour' ),
                    'markdown'     => $tour['markdown'],
                    'sections'     => $tour['sections'],
                    'placeholders' => $tour['placeholders'],
                    'media'        => $tour['media'],
                );
            }
        }

        return array(
            'tour_id'       => (int) $tour_id,
            'parts'         => $parts,
            'settings'      => array(
                'heading' => get_option( 'ct_docs_heading', self::default_heading() ),
                'intro'   => get_option( 'ct_docs_intro', self::default_intro() ),
            ),
            'docs_page_url' => $this->get_docs_page_url(),
        );
    }

    private function escape_placeholder_meta( $value ) {
        return $this->get_markdown_service()->escape_placeholder_meta( $value );
    }

    private function format_media_placeholder( $placeholder_id, $metadata = array() ) {
        return $this->get_markdown_service()->format_media_placeholder( $placeholder_id, $metadata );
    }

    private function annotate_markdown_placeholders( $markdown, $media ) {
        return $this->get_markdown_service()->annotate_markdown_placeholders( $markdown, $media );
    }

    public function export_markdown( $scope, $tour_id = 0 ) {
        list( $scope, $tour_id ) = $this->normalize_scope( $scope, $tour_id );
        $source = $this->get_source( $scope, $tour_id );
        $media  = $this->get_media( $scope, $tour_id, true );
        $markdown = $this->annotate_markdown_placeholders( $source['markdown'], $media );

        $manifest = array(
            'scope' => $scope,
            'tour_id' => $tour_id,
            'generated_at' => gmdate( 'c' ),
            'media' => array_map(
                function( $item ) {
                    return array(
                        'placeholder_id' => $item['placeholder_id'],
                        'url'            => $item['file_url'],
                        'mime_type'      => $item['mime_type'],
                        'alt_text'       => $item['alt_text'],
                        'caption'        => $item['caption'],
                        'poster_url'     => $item['poster_url'],
                        'annotations'    => $item['annotations'],
                    );
                },
                $media
            ),
        );

        $export = rtrim( $markdown ) . "\n\n<!-- community-tour-docs-media\n" . wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n-->\n";

        return array(
            'markdown' => $markdown,
            'export'   => $export,
            'manifest' => $manifest,
            'filename' => 'community-tour-help-' . $scope . ( $tour_id ? '-' . $tour_id : '' ) . '.md',
        );
    }

    private function prepare_media_item( $item, $request = null ) {
        return $this->get_media_service()->prepare_media_item( $item, $request );
    }

    private function validate_docs_media_file_content( $file_path, $file_name, $fallback_mime_type = '' ) {
        return $this->get_media_service()->validate_docs_media_file_content( $file_path, $file_name, $fallback_mime_type );
    }

    public static function protected_media_url( $media_id, $request = null, $tour_id = 0, $profile = 'original' ) {
        return Community_Tour_Docs_Media_Service::protected_media_url( $media_id, $request, $tour_id, $profile );
    }

    public function upload_media( $scope, $tour_id, $placeholder_id, $file, $metadata = array(), $request = null ) {
        $validator = function( $resolved_scope, $resolved_tour_id, $resolved_placeholder_id ) {
            return $this->validate_declared_placeholder( $resolved_scope, $resolved_tour_id, $resolved_placeholder_id );
        };
        return $this->get_media_service()->upload_media(
            $scope,
            $tour_id,
            $placeholder_id,
            $file,
            $metadata,
            $validator,
            $request
        );
    }

    public function copy_attachment_media( $scope, $tour_id, $placeholder_id, $attachment_id, $metadata = array(), $request = null ) {
        $validator = function( $resolved_scope, $resolved_tour_id, $resolved_placeholder_id ) {
            return $this->validate_declared_placeholder( $resolved_scope, $resolved_tour_id, $resolved_placeholder_id );
        };
        return $this->get_media_service()->copy_attachment_media(
            $scope,
            $tour_id,
            $placeholder_id,
            $attachment_id,
            $metadata,
            $validator,
            $request
        );
    }

    public function get_media_item( $id ) {
        return $this->get_media_service()->get_media_item( $id );
    }

    public function get_raw_media_item( $id ) {
        return $this->get_media_service()->get_raw_media_item( $id );
    }

    public function resolve_media_path( $item, $profile = 'original' ) {
        return $this->get_media_service()->resolve_media_path( $item, $profile );
    }

    public function serve_media_file( $id, $profile = 'original' ) {
        return $this->get_media_service()->serve_media_file( $id, $profile );
    }

    public function update_media( $id, $metadata, $request = null ) {
        return $this->get_media_service()->update_media( $id, $metadata, $request );
    }

    /**
     * Delete a slot's file. A slot the saved text no longer mentions goes altogether.
     */
    public function delete_media( $id, $request = null ) {
        $row = $this->get_raw_media_item( $id );
        if ( ! $row || in_array( $row['placeholder_id'], $this->get_source( $row['scope'], (int) $row['tour_id'] )['placeholders'], true ) ) {
            return $this->get_media_service()->delete_media( $id, $request );
        }

        $removed = $this->get_media_service()->remove_slot( $id );
        if ( is_wp_error( $removed ) ) {
            return $removed;
        }

        return array( 'id' => null, 'placeholder_id' => $row['placeholder_id'], 'file_url' => '', 'removed' => true );
    }

    public function delete_tour_media_files( $tour_id ) {
        return $this->get_media_service()->delete_tour_media_files( $tour_id );
    }
}
