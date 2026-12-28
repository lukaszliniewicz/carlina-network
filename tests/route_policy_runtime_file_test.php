<?php

declare(strict_types=1);

// The generated route policy file is what WordPress reads: it matches its JSON source, it is silent when run
// directly, and it is enough without the JSON, which a release need not ship.
define( 'ABSPATH', __DIR__ );

$root = dirname( __DIR__ );
$config = $root . '/wp-content/plugins/iarf-network/config';

require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-route-policy-inventory.php';
require_once $root . '/ops/route-policy-runtime-render.php';

function route_policy_runtime_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$source = IARF_Route_Policy_Inventory::from_file( $config . '/route-policy-inventory.json' );
$generated = (string) file_get_contents( $config . '/route-policy-inventory.php' );
route_policy_runtime_assert(
	route_policy_runtime_render( $source ) === $generated,
	'The generated route policy file is out of date with its JSON source. Rebuild it with ops/build-route-policy-runtime.php.'
);

$direct_output = [];
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $config . '/route-policy-inventory.php' ) . ' 2>&1', $direct_output, $direct_status );
route_policy_runtime_assert( [] === $direct_output && 0 === $direct_status, 'Running the generated file directly prints nothing.' );

$work = sys_get_temp_dir() . '/iarf-route-policy-' . bin2hex( random_bytes( 6 ) );
mkdir( $work );
try {
	copy( $config . '/route-policy-inventory.php', $work . '/route-policy-inventory.php' );
	file_put_contents( $work . '/route-policy-inventory.json', '{ not json' );
	$runtime = IARF_Route_Policy_Inventory::from_config_dir( $work );
	route_policy_runtime_assert(
		$runtime->is_generated() && $runtime->policy_version() === $source->policy_version() && $runtime->count() === $source->count(),
		'With the generated file present, the JSON is not read at all.'
	);

	unlink( $work . '/route-policy-inventory.php' );
	copy( $config . '/route-policy-inventory.json', $work . '/route-policy-inventory.json' );
	$fallback = IARF_Route_Policy_Inventory::from_config_dir( $work );
	route_policy_runtime_assert(
		! $fallback->is_generated() && $fallback->count() === $source->count(),
		'Without the generated file, the JSON source is the inventory.'
	);
} finally {
	foreach ( glob( $work . '/*' ) ?: [] as $file ) {
		unlink( $file );
	}
	rmdir( $work );
}

echo "Route policy runtime file is current, silent when run directly, and enough without its JSON: ok\n";
