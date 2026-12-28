<?php
declare( strict_types = 1 );

/** Capture the actual controller registrations without booting WordPress or services. */
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
$registrations = [];
function register_rest_route( string $namespace, string $route, array $handlers ): bool {
	global $registrations;
	if ( isset( $handlers['methods'] ) ) $handlers = [ $handlers ];
	$name = static fn( $callback ): string => is_array( $callback )
		? ( is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0] ) . '::' . $callback[1]
		: (string) $callback;
	foreach ( $handlers as $handler ) {
		$registrations[] = [
			'namespace' => $namespace,
			'methods' => [ $handler['methods'] ],
			'path' => '/' . $namespace . $route,
			'callback' => $name( $handler['callback'] ),
			'permission_callback' => $name( $handler['permission_callback'] ),
			'args' => $handler['args'] ?? [],
		];
	}
	return true;
}
$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/api/class-profile-manager-controller.php';
require $root . '/ops/profile-route-policy-contracts.php';
( new IARF_Profile_Manager_Controller( static fn() => throw new RuntimeException( 'Route registration must not construct services.' ) ) )->register_routes();
function rest_get_server(): object {
	return new class {
		public function get_routes(): array {
			global $registrations;
			$routes = [];
			foreach ( $registrations as $route ) $routes[ $route['path'] ][] = [
				'methods' => array_fill_keys( $route['methods'], true ),
				'callback' => $route['callback'],
				'permission_callback' => $route['permission_callback'],
				'args' => $route['args'],
			];
			return $routes;
		}
	};
}
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
function apply_filters( string $tag, mixed $value ): mixed { return $value; }
// Use the production exporter to exclude callbacks and apply its bounded schema projection.
ob_start();
require $root . '/ops/export-route-inventory.php';
$exported = json_decode( (string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );
$registrations = $exported['routes'];
foreach ( $registrations as $registration ) {
	if ( '/iarf/v1/admin/registration-integrations/preview' !== $registration['path'] ) continue;
	$controls = $registration['args']['integrations']['properties']['controls'] ?? [];
	if ( empty( $controls['patternProperties'] ) || empty( $controls['propertyNames'] ) || 128 !== ( $controls['maxProperties'] ?? null ) || false !== ( $controls['additionalProperties'] ?? null ) ) {
		throw new RuntimeException( 'The production exporter must retain bounded integration-map schemas.' );
	}
}
if ( in_array( '--export', $argv, true ) ) {
	echo json_encode( [ 'source_environment' => 'isolated-controller-registration', 'routes' => $registrations ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
	exit;
}
$inventory = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
$tuple = static fn( array $route ): string => implode( '|', [ $route['namespace'], implode( ',', $route['methods'] ), $route['path'], $route['callback'], $route['permission_callback'] ] );
$indexed = [];
foreach ( $inventory['routes'] as $entry ) $indexed[ $tuple( $entry ) ] = $entry;
$count = 0;
foreach ( $registrations as $route ) {
	$entry = $indexed[ $tuple( $route ) ] ?? null;
	if ( ! is_array( $entry ) || $entry['schema']['request'] !== $route['args'] ) {
		throw new RuntimeException( 'Profile route or request-schema drift: ' . $tuple( $route ) );
	}
	if ( str_contains( $route['path'], '/registration-integrations' ) ) {
		++$count;
		$contract = iarf_profile_route_policy_contract( $route );
		if ( ! is_array( $contract ) || 'manage_options' !== $entry['required_capability'] || 'no-store' !== $entry['cache_policy'] ) {
			throw new RuntimeException( 'Integration routes require their exact administrator policy.' );
		}
		foreach ( $contract as $key => $value ) if ( $entry[ $key ] !== $value ) throw new RuntimeException( 'Integration policy drift: ' . $key );
		$drift = $route;
		$drift['callback'] .= '_drift';
		if ( null !== iarf_profile_route_policy_contract( $drift ) ) throw new RuntimeException( 'Callback drift must not inherit the reviewed integration policy.' );
	}
}
if ( 3 !== $count ) throw new RuntimeException( 'Exactly three integration registrations are expected.' );
echo 'Profile route inventory matches ' . count( $registrations ) . " controller registrations and all three integration policies.\n";
