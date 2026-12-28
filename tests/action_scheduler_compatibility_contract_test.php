<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';

function action_scheduler_compatibility_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Action Scheduler compatibility contract failed: {$message}\n" );
        exit( 1 );
    }
}

$manifest = json_decode( (string) file_get_contents( $plugin . '/composer.json' ), true );
$lock = json_decode( (string) file_get_contents( $plugin . '/composer.lock' ), true );
$loader = (string) file_get_contents( $plugin . '/inc/class-iarf-plugin-loader.php' );
$bootstrap = (string) file_get_contents( $plugin . '/vendor/woocommerce/action-scheduler/action-scheduler.php' );
$functions = (string) file_get_contents( $plugin . '/vendor/woocommerce/action-scheduler/functions.php' );
$schema = (string) file_get_contents( $plugin . '/vendor/woocommerce/action-scheduler/classes/schema/ActionScheduler_StoreSchema.php' );

action_scheduler_compatibility_assert( is_array( $manifest ), 'composer manifest must be valid JSON' );
action_scheduler_compatibility_assert( is_array( $lock ), 'composer lock must be valid JSON' );
action_scheduler_compatibility_assert( ( $manifest['config']['platform']['php'] ?? null ) === '8.3', 'PHP platform must remain 8.3' );
action_scheduler_compatibility_assert( ( $manifest['require']['woocommerce/action-scheduler'] ?? null ) === '^4.2.0', 'manifest must require Action Scheduler 4.2' );

$locked = null;
foreach ( (array) ( $lock['packages'] ?? [] ) as $package ) {
    if ( ( $package['name'] ?? '' ) === 'woocommerce/action-scheduler' ) {
        $locked = $package;
        break;
    }
}
action_scheduler_compatibility_assert( is_array( $locked ), 'Action Scheduler must be present in the lock file' );
action_scheduler_compatibility_assert( ( $locked['version'] ?? null ) === '4.2.0', 'lock must bundle Action Scheduler 4.2.0' );

// The failed-action clean-up is the library's own policy, and it applies to every plugin on the site, so the loader leaves it alone.
action_scheduler_compatibility_assert( strpos( $loader, 'action_scheduler_enable_failed_action_cleanup' ) === false, 'the loader must not switch off failed-action clean-up for every plugin on the site' );
action_scheduler_compatibility_assert( strpos( $loader, 'action_scheduler_retention_period_for_failed' ) === false, 'no additional failed-action retention filter may be introduced' );

action_scheduler_compatibility_assert( strpos( $bootstrap, '* Version: 4.2.0' ) !== false, 'bundled scheduler header must report 4.2.0' );
action_scheduler_compatibility_assert( strpos( $bootstrap, 'action_scheduler_register_4_dot_2_dot_0' ) !== false, 'bundled scheduler must expose the 4.2 registration API' );
action_scheduler_compatibility_assert( preg_match( '/function as_schedule_single_action\s*\(\s*\$timestamp,\s*\$hook,\s*\$args\s*=\s*array\(\),\s*\$group\s*=\s*\'\',\s*\$unique\s*=\s*false/', $functions ) === 1, 'single-action scheduling API must remain available' );
action_scheduler_compatibility_assert( strpos( $functions, 'function as_get_scheduled_actions' ) !== false, 'scheduled-action inspection API must remain available' );
action_scheduler_compatibility_assert( strpos( $schema, 'protected $schema_version = 9;' ) !== false, '4.2 schema version must be bundled' );
action_scheduler_compatibility_assert( strpos( $schema, 'unique_key varchar(191)' ) !== false && strpos( $schema, 'UNIQUE KEY unique_key' ) !== false, '4.2 unique-action schema must be bundled' );

echo "Action Scheduler compatibility contract test passed.\n";
