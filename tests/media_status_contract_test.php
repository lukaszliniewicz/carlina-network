<?php

declare(strict_types=1);

$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php' );
$checks = [
    'media status has a CLI command' => "/iarf-network-media status/",
    'media status reports storage health' => '/IARF_Media_Storage_Manager::health/',
    'media status groups canonical objects' => '/GROUP BY kind, state/',
    'media status groups canonical variants' => '/GROUP BY profile, state/',
    'media status groups independent references' => '/GROUP BY visibility/',
    'media status reports only Network media jobs' => '/IARF_Media_Job_Dispatcher::GROUP/',
    'media status reports exposed private group avatar sources' => '/private_group_avatar_sources/',
];
$failures = [];
foreach ( $checks as $name => $pattern ) {
    if ( false === $source || ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "Media status contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo 'Media status contract passed (' . count( $checks ) . " checks).\n";
