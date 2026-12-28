<?php

// The PHP version that WordPress, Composer and its lock file ask for is one and the same.
$root = dirname( __DIR__ );
$composer = json_decode( (string) file_get_contents( $root . '/composer.json' ), true );
$lock = json_decode( (string) file_get_contents( $root . '/composer.lock' ), true );
preg_match( '/^ \* Requires PHP: (\S+)$/m', (string) file_get_contents( $root . '/community-tour.php' ), $header );
$versions = array(
    $header[1] ?? null,
    ltrim( $composer['require']['php'] ?? '', '>=' ),
    $composer['config']['platform']['php'] ?? null,
    $lock['platform-overrides']['php'] ?? null,
);
if ( array( $versions[0] ) !== array_unique( $versions ) || empty( $versions[0] ) ) {
    fwrite( STDERR, 'FAIL: different PHP versions: ' . implode( ', ', array_map( 'strval', $versions ) ) . "\n" );
    exit( 1 );
}

echo "package versions: ok\n";
