<?php

declare( strict_types=1 );

$test_root = sys_get_temp_dir() . '/community-tour-schema-' . bin2hex( random_bytes( 5 ) );
define( 'ABSPATH', $test_root . '/wp/' );
define( 'ARRAY_A', 'ARRAY_A' );

if ( ! mkdir( ABSPATH . 'wp-admin/includes', 0777, true ) ) {
    throw new RuntimeException( 'Could not create the temporary WordPress stub directory.' );
}
file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', "<?php\n" );
register_shutdown_function(
    static function () use ( $test_root ): void {
        @unlink( $test_root . '/wp/wp-admin/includes/upgrade.php' );
        @rmdir( $test_root . '/wp/wp-admin/includes' );
        @rmdir( $test_root . '/wp/wp-admin' );
        @rmdir( $test_root . '/wp' );
        @rmdir( $test_root );
    }
);

$GLOBALS['schema_test_options'] = array();
$GLOBALS['schema_test_dbdelta'] = array();
$GLOBALS['schema_test_queries'] = array();
$GLOBALS['schema_test_routes'] = array();

function schema_lifecycle_assert( bool $condition, string $message ): void {
    static $assertions = 0;
    $assertions++;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL {$assertions}: {$message}\n" );
        exit( 1 );
    }
}

function plugin_dir_path( $file ): string {
    return rtrim( dirname( $file ), '/\\' ) . '/';
}

function get_option( $key, $default = false ) {
    return array_key_exists( $key, $GLOBALS['schema_test_options'] )
        ? $GLOBALS['schema_test_options'][ $key ]
        : $default;
}

function update_option( $key, $value, $autoload = null ): bool {
    $GLOBALS['schema_test_options'][ $key ] = $value;
    return true;
}

function dbDelta( $sql ): array {
    $GLOBALS['schema_test_dbdelta'][] = (string) $sql;
    return array();
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
    return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
    return true;
}

function add_shortcode( $tag, $callback ): bool {
    return true;
}

function register_activation_hook( $file, $callback ): void {}
function register_deactivation_hook( $file, $callback ): void {}

function register_rest_route( $namespace, $route, $args ): bool {
    $GLOBALS['schema_test_routes'][] = array( (string) $namespace, (string) $route, $args );
    return true;
}

function sanitize_key( $key ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) );
}

final class Schema_Lifecycle_Test_DB {
    public $prefix = 'wp_';
    public $last_error = '';

    public function get_charset_collate(): string {
        return '';
    }

    public function prepare( $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) || is_float( $arg )
                ? (string) $arg
                : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[sdf]/', $replacement, (string) $query, 1 );
        }

        return (string) $query;
    }

    public function get_results( $query, $format = null ): array {
        $GLOBALS['schema_test_queries'][] = (string) $query;
        return array();
    }

    public function get_var( $query ) {
        $GLOBALS['schema_test_queries'][] = (string) $query;
        return null;
    }

    public function query( $query ): bool {
        $GLOBALS['schema_test_queries'][] = (string) $query;
        return true;
    }

    public function suppress_errors( $suppress = true ): bool {
        return (bool) $suppress;
    }
}

global $wpdb;
$wpdb = new Schema_Lifecycle_Test_DB();

require_once dirname( __DIR__ ) . '/includes/services/class-docs-service.php';

// This is intentionally the first Docs construction: no guard is pre-set, so
// the old constructor would append both CREATE TABLE statements here.
$cold_before = count( $GLOBALS['schema_test_dbdelta'] );
$docs_service = new Community_Tour_Docs_Service();
schema_lifecycle_assert(
    count( $GLOBALS['schema_test_dbdelta'] ) === $cold_before,
    'cold Docs construction performs no schema SQL'
);
schema_lifecycle_assert( empty( $GLOBALS['schema_test_queries'] ), 'cold Docs construction performs no database queries' );

require_once dirname( __DIR__ ) . '/includes/controllers/class-docs-controller.php';
$controller_before = count( $GLOBALS['schema_test_dbdelta'] );
$docs_controller = new Community_Tour_Docs_Controller();
$docs_controller->register_routes();
schema_lifecycle_assert(
    count( $GLOBALS['schema_test_dbdelta'] ) === $controller_before,
    'DocsController construction and route registration perform no schema SQL'
);
schema_lifecycle_assert( empty( $GLOBALS['schema_test_queries'] ), 'Docs route registration performs no database queries' );
$registered_doc_routes = array_filter(
    $GLOBALS['schema_test_routes'],
    static function ( $route ) {
        return 'community-tour/v1' === $route[0] && str_starts_with( $route[1], '/docs' );
    }
);
schema_lifecycle_assert( count( $registered_doc_routes ) >= 5, 'DocsController registers its REST routes' );

// Activation and updates create every table from the same definitions.
require_once dirname( __DIR__ ) . '/includes/class-community-tour-activator.php';
$schema = Community_Tour_Activator::schema();
schema_lifecycle_assert(
    str_starts_with( $schema['ct_docs'], 'CREATE TABLE wp_ct_docs (' )
        && str_starts_with( $schema['ct_docs_media'], 'CREATE TABLE wp_ct_docs_media (' ),
    'the schema includes both documentation tables'
);
$docs_schema = $schema['ct_docs'] . $schema['ct_docs_media'];
foreach (
    array(
        'scope varchar(20) NOT NULL DEFAULT \'global\'',
        'tour_id mediumint(9) NOT NULL DEFAULT 0',
        'markdown longtext',
        'placeholder_id varchar(191) NOT NULL',
        'storage_key varchar(1024) DEFAULT \'\'',
        'derivative_registry longtext',
        'UNIQUE KEY scope_tour (scope, tour_id)',
        'UNIQUE KEY scope_tour_placeholder (scope, tour_id, placeholder_id)',
    ) as $definition
) {
    schema_lifecycle_assert( str_contains( $docs_schema, $definition ), "the schema keeps {$definition}" );
}

fwrite( STDOUT, "Community Tour schema lifecycle regression passed.\n" );
