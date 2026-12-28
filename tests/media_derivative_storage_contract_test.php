<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php' );
$dispatcher = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-job-dispatcher.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );
$composer = file_get_contents( $root . '/wp-content/plugins/iarf-network/composer.json' );
if ( false === $service || false === $dispatcher || false === $loader || false === $composer ) {
    fwrite( STDERR, "Cannot read derivative storage sources.\n" );
    exit( 1 );
}

$checks = [
    'Action Scheduler is a bundled dependency' => [ $composer, '/woocommerce\/action-scheduler/' ],
    'Action Scheduler bootstraps before plugins_loaded' => [ $loader, '/vendor\/woocommerce\/action-scheduler\/action-scheduler\.php/' ],
    'media dispatcher is registered' => [ $loader, '/IARF_Media_Job_Dispatcher::register_hooks/' ],
    'derivative queue delegates to durable jobs' => [ $service, '/IARF_Media_Job_Dispatcher::schedule_media_derivative/' ],
    'workers expose bounded retry processing' => [ $dispatcher, '/MAX_ATTEMPTS = 5/' ],
    'retry delays use backoff' => [ $dispatcher, '/\[ 60, 300, 1800, 7200 \]/' ],
    'canonical variants use the object storage driver' => [ $service, '/IARF_Media_Storage_Manager::driver\( \$object\[\'storage_driver\'\]/' ],
    'variant writes are checksum verified' => [ $service, '/media_variant_verification_failed/' ],
    'variant storage keys include their checksum' => [ $service, '/substr\( \$checksum, 0, 12 \)/' ],
    'variant records bind the source generation' => [ $service, '~\'source_generation\'\s*=>\s*\(int\) \$object\[\'source_generation\'\]~' ],
    'migrated derivative URLs use portable asset delivery' => [ $service, '/IARF_Media_Delivery_Service::url_for\( \$object/' ],
    'registry freshness requires every current derivative profile' => [ $service, '/array_diff\( array_keys\( self::profiles\(\) \)/' ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "Media derivative storage contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Media derivative storage contract passed (' . count( $checks ) . " checks).\n";
