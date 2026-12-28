<?php
/**
 * Runs every tests/*.php file in its own process, so a new test needs no registration.
 * Shared helpers live in tests/support. Pass part of a file name to run only matching tests.
 */
$filter = $argv[1] ?? '';

// Many PHP installations ship these without enabling them, and a -d given to
// this script does not reach the tests. Ask a plain PHP which ones it can load.
$php = escapeshellarg( PHP_BINARY );
$missing = array();
foreach ( array( 'mbstring', 'openssl', 'fileinfo', 'gd', 'exif', 'sqlite3', 'pdo_sqlite', 'mysqli' ) as $extension ) {
    $loads = static function( $command ) use ( $extension ) {
        exec( "{$command} -r \"exit( extension_loaded( '{$extension}' ) ? 0 : 1 );\" 2>&1", $ignored, $status );
        return 0 === $status;
    };
    if ( $loads( $php ) ) {
        continue;
    }
    if ( $loads( "{$php} -d extension={$extension}" ) ) {
        $php .= " -d extension={$extension}";
    } else {
        $missing[] = $extension;
    }
}

$failed = array();
$skipped = array();
foreach ( glob( dirname( __DIR__ ) . '/*.php' ) as $file ) {
    $name = basename( $file );
    if ( '' !== $filter && ! str_contains( $name, $filter ) ) {
        continue;
    }

    echo "\n{$name}\n";
    $output = array();
    exec( "{$php} " . escapeshellarg( $file ) . ' 2>&1', $output, $status );
    echo implode( "\n", $output ) . "\n";
    if ( 0 !== $status ) {
        $failed[] = $name;
    } elseif ( str_starts_with( $output[0] ?? '', 'Skipped' ) ) {
        $skipped[] = $name;
    }
}

echo "\n";
if ( $missing ) {
    echo 'This PHP cannot load: ' . implode( ', ', $missing ) . ".\n";
}
if ( $skipped ) {
    echo 'SKIPPED: ' . implode( ', ', $skipped ) . "\n";
}
echo $failed ? 'FAILED: ' . implode( ', ', $failed ) . "\n" : "All other PHP tests passed.\n";
exit( $failed ? 1 : 0 );
