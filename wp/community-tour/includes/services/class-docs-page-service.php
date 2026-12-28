<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Owns the Help page and the addresses that lead to it.
 *
 * The plugin creates at most one page, once, and never edits a page afterwards.
 * The help address works with or without it.
 */
class Community_Tour_Docs_Page_Service {
    private const HELP_SLUG = 'help';
    private const HELP_TITLE = 'Help';
    private const HELP_SHORTCODE = '[community_tour_help]';
    private const LEGACY_DOCS_SLUG = 'docs';
    private const LEGACY_DOCS_RULE = '^docs/?$';
    private const LEGACY_DOCS_QUERY = 'index.php?ct_legacy_docs=1';

    public static function register_hooks() {
        add_action( 'parse_request', array( __CLASS__, 'route_help_request' ), 20 );
        add_filter( 'rewrite_rules_array', array( __CLASS__, 'remove_legacy_docs_rule' ) );
        add_action( 'wp_loaded', array( __CLASS__, 'discard_stored_legacy_docs_rule' ) );
        add_action( 'template_redirect', array( __CLASS__, 'redirect_unclaimed_docs_address' ), 2 );
        add_action( 'add_option_ct_tour_base_slug', array( __CLASS__, 'refresh_rewrite_rules_later' ) );
        add_action( 'update_option_ct_tour_base_slug', array( __CLASS__, 'refresh_rewrite_rules_later' ) );
    }

    public static function get_help_slug() {
        return self::HELP_SLUG;
    }

    private static function get_base_slug() {
        $base_slug = sanitize_title( get_option( 'ct_tour_base_slug', 'tour' ) );
        return ! empty( $base_slug ) ? $base_slug : 'tour';
    }

    private static function get_assigned_page() {
        $page_id = (int) get_option( 'ct_docs_page_id', 0 );
        $page    = $page_id > 0 ? get_post( $page_id ) : null;
        return ( $page instanceof WP_Post && 'page' === $page->post_type ) ? $page : null;
    }

    /**
     * The assigned Help page, creating it on a site that has never had one.
     *
     * A stored ID, even one of 0 or of a page since deleted, means the question
     * has been settled: nothing is created, adopted or changed.
     *
     * @return int Page ID, or 0 when there is none.
     */
    public static function create_or_assign_docs_page() {
        if ( false !== get_option( 'ct_docs_page_id', false ) ) {
            $page = self::get_assigned_page();
            return $page ? (int) $page->ID : 0;
        }

        $parent_id = (int) get_option( 'ct_directory_page_id', 0 );
        $parent    = $parent_id > 0 ? get_post( $parent_id ) : null;
        if ( ! $parent instanceof WP_Post || 'page' !== $parent->post_type ) {
            $parent = null;
        }

        $path = ( $parent ? get_page_uri( $parent ) . '/' : '' ) . self::HELP_SLUG;
        if ( get_page_by_path( $path ) ) {
            // The address already belongs to someone's page or file.
            update_option( 'ct_docs_page_id', 0 );
            return 0;
        }

        $page_id = wp_insert_post( array(
            'post_title'   => self::HELP_TITLE,
            'post_name'    => self::HELP_SLUG,
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'post_parent'  => $parent ? (int) $parent->ID : 0,
            'post_content' => self::HELP_SHORTCODE,
        ) );

        if ( is_wp_error( $page_id ) || ! $page_id ) {
            return 0;
        }

        update_option( 'ct_docs_page_id', (int) $page_id );
        return (int) $page_id;
    }

    /**
     * Hand a draft, private, trashed or password-protected Help page to WordPress,
     * which then applies its usual rules to the request.
     *
     * @param WP $wp Current request.
     */
    public static function route_help_request( $wp ) {
        if ( empty( $wp->query_vars['ct_tour_help'] ) ) {
            return;
        }

        $page = self::get_assigned_page();
        if ( ! $page || ( 'publish' === $page->post_status && '' === (string) $page->post_password ) ) {
            return;
        }

        $wp->query_vars = array( 'page_id' => (int) $page->ID );
    }

    /** Stops the plugin's old /docs rule from hiding whatever else answers there. */
    public static function remove_legacy_docs_rule( $rules ) {
        if ( self::LEGACY_DOCS_QUERY === ( $rules[ self::LEGACY_DOCS_RULE ] ?? '' ) ) {
            unset( $rules[ self::LEGACY_DOCS_RULE ] );
        }
        return $rules;
    }

    public static function discard_stored_legacy_docs_rule() {
        $rules = get_option( 'rewrite_rules' );
        if ( is_array( $rules ) && self::LEGACY_DOCS_QUERY === ( $rules[ self::LEGACY_DOCS_RULE ] ?? '' ) ) {
            delete_option( 'rewrite_rules' );
        }
    }

    /** Old links to /docs still reach the help when nothing else is there. */
    public static function redirect_unclaimed_docs_address() {
        if ( ! is_404() ) {
            return;
        }

        $requested = trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
        $legacy    = trim( trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) . '/' . self::LEGACY_DOCS_SLUG, '/' );
        if ( $requested !== $legacy ) {
            return;
        }

        $target = ( new self() )->get_docs_page_url();
        if ( ! empty( $_GET ) ) {
            $target = add_query_arg( wp_unslash( $_GET ), $target );
        }
        wp_safe_redirect( $target, 302 );
        exit;
    }

    /**
     * Rules registered earlier in this request still carry the old tour address,
     * so drop the stored set at the end and let the next request rebuild it.
     */
    public static function refresh_rewrite_rules_later() {
        add_action( 'shutdown', array( __CLASS__, 'discard_rewrite_rules' ) );
    }

    public static function discard_rewrite_rules() {
        delete_option( 'rewrite_rules' );
    }

    public function get_docs_page_url() {
        return home_url( '/' . self::get_base_slug() . '/' . self::HELP_SLUG . '/' );
    }
}
