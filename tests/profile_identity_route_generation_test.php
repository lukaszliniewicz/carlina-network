<?php
declare( strict_types = 1 );

$root = dirname( __DIR__ );
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$inventory = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};
$assert_same = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};
$tuple_key = static fn( array $route ): string => implode( '|', [
	(string) ( $route['namespace'] ?? '' ),
	implode( ',', (array) ( $route['methods'] ?? [] ) ),
	(string) ( $route['path'] ?? '' ),
	(string) ( $route['callback'] ?? '' ),
	(string) ( $route['permission_callback'] ?? '' ),
] );
$find_entry = static function ( array $routes, array $identity ) use ( $tuple_key ): ?array {
	$key = $tuple_key( $identity );
	foreach ( $routes as $entry ) {
		if ( $tuple_key( $entry ) === $key ) { return $entry; }
	}
	return null;
};

$settings_permission = 'IARF_Registration_Settings_Controller::authorize';
$completion_permission = 'IARF_Profile_Completion_Controller::authorize';
$google_permission = '__return_true';
$expected_tuples = [
	[ [ 'GET' ], '/iarf/v1/admin/registration-policy', 'Closure', $settings_permission ],
	[ [ 'PUT' ], '/iarf/v1/admin/registration-policy', 'Closure', $settings_permission ],
	[ [ 'GET' ], '/iarf/v1/admin/google-identity', 'Closure', $settings_permission ],
	[ [ 'PUT' ], '/iarf/v1/admin/google-identity', 'Closure', $settings_permission ],
	[ [ 'GET' ], '/iarf/v1/identity/google/status', 'IARF_Google_Identity_Controller::status', $google_permission ],
	[ [ 'GET' ], '/iarf/v1/identity/google/start', 'IARF_Google_Identity_Controller::start', $google_permission ],
	[ [ 'GET' ], '/iarf/v1/identity/google/callback', 'IARF_Google_Identity_Controller::callback', $google_permission ],
	[ [ 'GET' ], '/iarf/v1/identity/google/session', 'IARF_Google_Identity_Controller::session', $google_permission ],
	[ [ 'GET' ], '/iarf/v1/identity/google/verify-email', 'IARF_Google_Identity_Controller::verify_email', $google_permission ],
	[ [ 'POST' ], '/iarf/v1/identity/google/enroll', 'IARF_Google_Identity_Controller::enroll', $google_permission ],
	[ [ 'POST' ], '/iarf/v1/identity/google/complete', 'IARF_Google_Identity_Controller::complete', $google_permission ],
	[ [ 'POST' ], '/iarf/v1/identity/google/send-email', 'IARF_Google_Identity_Controller::send_email', $google_permission ],
	[ [ 'POST' ], '/iarf/v1/identity/google/link', 'IARF_Google_Identity_Controller::link', $google_permission ],
	[ [ 'POST' ], '/iarf/v1/identity/google/unlink', 'IARF_Google_Identity_Controller::unlink', $google_permission ],
	[ [ 'GET' ], '/iarf/v1/profile-completion', 'IARF_Profile_Completion_Controller::read', $completion_permission ],
	[ [ 'POST' ], '/iarf/v1/profile-completion', 'IARF_Profile_Completion_Controller::complete', $completion_permission ],
];
$reviewed_routes = [];
foreach ( $expected_tuples as [ $methods, $path, $callback, $permission ] ) {
	$identity = [
		'namespace' => 'iarf/v1',
		'methods' => $methods,
		'path' => $path,
		'callback' => $callback,
		'permission_callback' => $permission,
	];
	$entry = $find_entry( $inventory['routes'] ?? [], $identity );
	$assert( is_array( $entry ), 'The reviewed inventory is missing exact tuple ' . $tuple_key( $identity ) . '.' );
	$reviewed_routes[] = $entry;
}
$assert_same( 16, count( $reviewed_routes ), 'The frozen contract covers exactly the 16 current registrations.' );

$runtime_routes = array_map(
	static fn( array $entry ): array => [
		'namespace' => $entry['namespace'],
		'methods' => $entry['methods'],
		'path' => $entry['path'],
		'callback' => $entry['callback'],
		'permission_callback' => $entry['permission_callback'],
		'args' => $entry['schema']['request'] ?? [],
	],
	$reviewed_routes
);

// Give one exact registration a synthetic argument so the test proves semantic overrides leave
// the runtime argument schema intact while recomputing only its response projection.
$args_probe = [ 'type' => 'string', 'required' => false, 'description' => 'runtime-argument-preservation-probe' ];
foreach ( $runtime_routes as &$runtime_route ) {
	if ( '/iarf/v1/identity/google/start' === $runtime_route['path'] ) {
		$runtime_route['args']['policy_probe'] = $args_probe;
		break;
	}
}
unset( $runtime_route );

$drift_routes = [];
$start_route = null;
foreach ( $runtime_routes as $runtime_route ) {
	if ( '/iarf/v1/identity/google/start' === $runtime_route['path'] ) { $start_route = $runtime_route; break; }
}
$assert( is_array( $start_route ), 'The exact Google start route must exist in the synthetic runtime export.' );
$callback_drift = $start_route;
$callback_drift['callback'] = 'IARF_Google_Identity_Controller::start_drift';
$drift_routes[] = $callback_drift;
$method_drift = $start_route;
$method_drift['methods'] = [ 'POST' ];
$drift_routes[] = $method_drift;
$path_drift = $start_route;
$path_drift['path'] = '/iarf/v1/identity/google/start-extra';
$drift_routes[] = $path_drift;
$permission_drift = $start_route;
$permission_drift['permission_callback'] = 'IARF_Google_Identity_Controller::authorize';
require_once $root . '/ops/profile-route-policy-contracts.php';
$assert( null === iarf_profile_route_policy_contract( $permission_drift ), 'Permission-only drift must not inherit the reviewed contract.' );
// The builder rejects duplicate namespace/method/path/callback identities. Give the
// combined export probe its own callback after checking permission-only drift above.
$permission_drift['callback'] .= '_permission_probe';
$drift_routes[] = $permission_drift;
$runtime_routes = array_merge( $runtime_routes, $drift_routes );

$temp_path = tempnam( sys_get_temp_dir(), 'profile-identity-route-policy-' );
if ( $temp_path === false ) { throw new RuntimeException( 'Could not create a temporary runtime-route export.' ); }

try {
	$encoded = json_encode( [ 'routes' => $runtime_routes ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	if ( file_put_contents( $temp_path, $encoded ) === false ) { throw new RuntimeException( 'Could not write the temporary runtime-route export.' ); }
	$command = escapeshellarg( PHP_BINARY )
		. ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' )
		. ' ' . escapeshellarg( $temp_path )
		. ' 2>&1';
	$output_lines = [];
	$status = 1;
	exec( $command, $output_lines, $status );
	$output = implode( PHP_EOL, $output_lines );
	$generated = json_decode( $output, true );
	if ( $status !== 0 || ! is_array( $generated ) ) {
		throw new RuntimeException( 'The real route-policy builder failed: ' . $output );
	}
	$assert_same( 20, $generated['route_count'] ?? null, 'The generated export must retain the 16 reviewed routes and four drift probes.' );

	$decision_fields = [
		'permission_callback', 'permission_model', 'auth_class', 'resource', 'action', 'data_class', 'projection',
		'cache_policy', 'rate_policy', 'idempotency', 'classification_rule', 'public_mutation',
		'required_capability', 'service_scope',
	];
	foreach ( $reviewed_routes as $reviewed ) {
		$generated_entry = $find_entry( $generated['routes'] ?? [], $reviewed );
		$label = $tuple_key( $reviewed );
		$assert( is_array( $generated_entry ), 'The generator must retain exact registration ' . $label . '.' );
		foreach ( $decision_fields as $field ) {
			$assert_same( $reviewed[ $field ] ?? null, $generated_entry[ $field ] ?? null, $label . ' must preserve reviewed ' . $field . '.' );
		}
		$assert_same( $reviewed['schema']['response'] ?? null, $generated_entry['schema']['response'] ?? null, $label . ' must derive the response declaration from the final projection.' );
	}

	$generated_start = $find_entry( $generated['routes'] ?? [], $start_route );
	$assert_same( [ 'policy_probe' => $args_probe ], $generated_start['schema']['request'] ?? null, 'The semantic override must preserve registered request arguments.' );
	$assert_same( 'projection:identity_browser.private', $generated_start['schema']['response'] ?? null, 'The response projection must follow the exact reviewed identity contract.' );

	foreach ( [
		[ '/iarf/v1/identity/google/start', 'IARF_Google_Identity_Controller::start' ],
		[ '/iarf/v1/identity/google/callback', 'IARF_Google_Identity_Controller::callback' ],
		[ '/iarf/v1/identity/google/session', 'IARF_Google_Identity_Controller::session' ],
	] as [ $path, $callback ] ) {
		$route = [ 'namespace' => 'iarf/v1', 'methods' => [ 'GET' ], 'path' => $path, 'callback' => $callback, 'permission_callback' => $google_permission ];
		$entry = $find_entry( $generated['routes'] ?? [], $route );
		$label = 'GET ' . $path;
		$assert_same( 'private', $entry['data_class'] ?? null, $label . ' must remain private despite its GET method.' );
		$assert_same( 'identity_browser.private', $entry['projection'] ?? null, $label . ' must use the browser identity projection.' );
		$assert_same( 'no-store', $entry['cache_policy'] ?? null, $label . ' must not be cached.' );
		$assert_same( true, $entry['public_mutation'] ?? null, $label . ' must remain classified as a public mutation.' );
		$assert_same( 'browser-token-cas', $entry['idempotency'] ?? null, $label . ' must retain its browser-token compare-and-swap classification.' );
	}

	foreach ( [
		[ [ 'GET' ], '/iarf/v1/admin/registration-policy', 'view', 'administrator-read' ],
		[ [ 'PUT' ], '/iarf/v1/admin/registration-policy', 'edit', 'administrator-write' ],
		[ [ 'GET' ], '/iarf/v1/admin/google-identity', 'view', 'administrator-read' ],
		[ [ 'PUT' ], '/iarf/v1/admin/google-identity', 'edit', 'administrator-write' ],
	] as [ $methods, $path, $action, $rate_policy ] ) {
		$route = [ 'namespace' => 'iarf/v1', 'methods' => $methods, 'path' => $path, 'callback' => 'Closure', 'permission_callback' => $settings_permission ];
		$entry = $find_entry( $generated['routes'] ?? [], $route );
		$assert_same( 'capability', $entry['permission_model'] ?? null, $path . ' must use capability permission.' );
		$assert_same( 'role_capability', $entry['auth_class'] ?? null, $path . ' must remain administrator-scoped.' );
		$assert_same( 'manage_options', $entry['required_capability'] ?? null, $path . ' must preserve manage_options.' );
		$assert_same( 'generic_collection', $entry['resource']['type'] ?? null, $path . ' must remain a generic collection.' );
		$assert_same( 'collection', $entry['resource']['resolver'] ?? null, $path . ' must retain the collection resolver.' );
		$assert_same( '', $entry['resource']['scope'] ?? null, $path . ' must retain its empty scope.' );
		$assert_same( $action, $entry['action'] ?? null, $path . ' must retain its reviewed action.' );
		$assert_same( $rate_policy, $entry['rate_policy'] ?? null, $path . ' must retain its reviewed rate policy.' );
	}

	foreach ( [
		[ [ 'GET' ], 'IARF_Profile_Completion_Controller::read' ],
		[ [ 'POST' ], 'IARF_Profile_Completion_Controller::complete' ],
	] as [ $methods, $callback ] ) {
		$route = [ 'namespace' => 'iarf/v1', 'methods' => $methods, 'path' => '/iarf/v1/profile-completion', 'callback' => $callback, 'permission_callback' => $completion_permission ];
		$entry = $find_entry( $generated['routes'] ?? [], $route );
		$assert_same( 'self', $entry['permission_model'] ?? null, 'Completion routes must keep self permission.' );
		$assert_same( 'self', $entry['auth_class'] ?? null, 'Completion routes must keep self authentication.' );
		$assert_same( 'current_actor', $entry['resource']['resolver'] ?? null, 'Completion routes must resolve only the current actor.' );
		$assert_same( '', $entry['resource']['scope'] ?? null, 'Completion routes must retain empty scope.' );
		$assert_same( 'private', $entry['data_class'] ?? null, 'Completion routes must remain private.' );
		$assert_same( 'identity_browser.private', $entry['projection'] ?? null, 'Completion routes must use the private identity projection.' );
	}

	foreach ( $drift_routes as $drift ) {
		$entry = $find_entry( $generated['routes'] ?? [], $drift );
		$assert( is_array( $entry ), 'The generator must retain drift probe ' . $tuple_key( $drift ) . '.' );
		$assert( 'identity_browser.private' !== ( $entry['projection'] ?? null ), 'A tuple with a drifted callback, method, path, or permission must not inherit the identity-browser projection.' );
	}
} finally {
	@unlink( $temp_path );
}

echo "Profile/identity route generation policy passed.\n";
