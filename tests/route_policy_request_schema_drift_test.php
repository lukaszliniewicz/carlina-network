<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$checker = $root . '/ops/check-route-policy-coverage.php';
$builder = $root . '/ops/build-route-policy-inventory.php';
$scratch_root = '/tmp/pandatask-policy-schema-01a14092';
$created_scratch_root = ! file_exists( $scratch_root ) && ! is_link( $scratch_root );
$assertion_count = 0;

if ( is_link( $scratch_root ) || ( file_exists( $scratch_root ) && ! is_dir( $scratch_root ) ) ) {
	fwrite( STDERR, "FAIL: schema drift scratch path is not a safe directory\n" );
	exit( 1 );
}
if ( $created_scratch_root && ! mkdir( $scratch_root, 0700 ) ) {
	fwrite( STDERR, "FAIL: could not create the schema drift scratch directory\n" );
	exit( 1 );
}

$temp_dir = $scratch_root . '/' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: could not create a schema drift test directory\n" );
	exit( 1 );
}

function route_policy_request_schema_drift_test_assert( bool $condition, string $message ): void {
	global $assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	$assertion_count++;
}

function route_policy_request_schema_drift_test_write( string $name, string $contents ): string {
	global $temp_dir;
	$path = $temp_dir . '/' . $name;
	if ( file_put_contents( $path, $contents ) === false ) {
		throw new RuntimeException( "could not write fixture {$name}" );
	}
	return $path;
}

function route_policy_request_schema_drift_test_write_json( string $name, array $document ): string {
	return route_policy_request_schema_drift_test_write(
		$name,
		json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n"
	);
}

function route_policy_request_schema_drift_test_route( array $args, array $methods = [ 'GET' ] ): array {
	return [
		'namespace'           => 'iarf/v1',
		'path'                => '/iarf/v1/notes',
		'methods'             => $methods,
		'callback'            => 'IARF_Note_Route_Handler::list_notes',
		'permission_callback' => 'IARF_Note_Route_Handler::check_user_logged_in_permission',
		'args'                => $args,
	];
}

function route_policy_request_schema_drift_test_runtime( array $routes, string $name ): string {
	return route_policy_request_schema_drift_test_write_json( $name, [ 'routes' => $routes ] );
}

function route_policy_request_schema_drift_test_build_inventory( string $runtime_path, string $name, int $expected_route_count = 1 ): array {
	global $builder;
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $builder ) . ' ' . escapeshellarg( $runtime_path ) . ' 2>&1';
	$output = [];
	$status = 0;
	exec( $command, $output, $status );
	$contents = implode( "\n", $output );
	if ( $status !== 0 ) {
		throw new RuntimeException( 'route inventory builder failed: ' . $contents );
	}

	try {
		$inventory = json_decode( $contents, true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $exception ) {
		throw new RuntimeException( 'route inventory builder returned invalid JSON', 0, $exception );
	}
	if ( ! is_array( $inventory ) || ! is_array( $inventory['routes'] ?? null ) || count( $inventory['routes'] ) !== $expected_route_count ) {
		throw new RuntimeException( 'route inventory builder returned an unexpected fixture' );
	}

	$path = route_policy_request_schema_drift_test_write( $name, $contents . "\n" );
	return [ $inventory, $path ];
}

function route_policy_request_schema_drift_test_run( string $runtime_path, string $inventory_path ): array {
	global $checker;
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $checker ) . ' ' . escapeshellarg( $runtime_path ) . ' ' . escapeshellarg( $inventory_path ) . ' 2>&1';
	$output = [];
	$status = 0;
	exec( $command, $output, $status );
	return [ 'status' => $status, 'output' => implode( "\n", $output ) ];
}

function route_policy_request_schema_drift_test_summary( array $result ): array {
	try {
		$summary = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $exception ) {
		throw new RuntimeException( 'checker did not emit a JSON summary: ' . $result['output'], 0, $exception );
	}
	if ( ! is_array( $summary ) ) {
		throw new RuntimeException( 'checker summary was not a JSON object' );
	}
	return $summary;
}

function route_policy_request_schema_drift_test_is_list( array $value ): bool {
	return $value === [] || array_keys( $value ) === range( 0, count( $value ) - 1 );
}

function route_policy_request_schema_drift_test_reorder_keys( array $value ): array {
	foreach ( $value as $key => $nested ) {
		if ( is_array( $nested ) ) {
			$value[ $key ] = route_policy_request_schema_drift_test_reorder_keys( $nested );
		}
	}
	if ( ! route_policy_request_schema_drift_test_is_list( $value ) ) {
		$value = array_reverse( $value, true );
	}
	return $value;
}

function route_policy_request_schema_drift_test_run_inventory_variant( string $runtime_path, array $inventory, string $name ): array {
	$inventory_path = route_policy_request_schema_drift_test_write_json( $name, $inventory );
	return route_policy_request_schema_drift_test_run( $runtime_path, $inventory_path );
}

function route_policy_request_schema_drift_test_assert_drift( array $result, string $description ): array {
	route_policy_request_schema_drift_test_assert( $result['status'] === 1, "{$description} must exit with the route coverage failure status" );
	$summary = route_policy_request_schema_drift_test_summary( $result );
	route_policy_request_schema_drift_test_assert( count( $summary['request_schema_drift'] ?? [] ) === 1, "{$description} must report one request schema drift" );
	$route = $summary['request_schema_drift'][0];
	route_policy_request_schema_drift_test_assert( $route['method'] === 'GET' && $route['path'] === '/iarf/v1/notes', "{$description} must identify its method and path" );
	route_policy_request_schema_drift_test_assert(
		preg_match( '/^[a-f0-9]{16}$/', $route['expected_request_schema_hash'] ?? '' ) === 1
			&& preg_match( '/^[a-f0-9]{16}$/', $route['inventory_request_schema_hash'] ?? '' ) === 1,
		"{$description} must report concise request schema hashes"
	);
	route_policy_request_schema_drift_test_assert(
		! array_key_exists( 'expected_request_schema', $route )
			&& ! array_key_exists( 'inventory_request_schema', $route ),
		"{$description} must not emit request schema values in diagnostics"
	);
	return $route;
}

try {
	$request_schema = [
		'search' => [
			'required'          => false,
			'type'              => 'string',
			'maxLength'         => 200,
			'default'           => '',
			'validate_callback' => 'rest_validate_request_arg',
		],
		'page' => [
			'required' => false,
			'type'     => 'integer',
			'minimum'  => 1,
		],
		'filters' => [
			'required' => false,
			'type'     => 'object',
			'default'  => [ 'state' => 'active' ],
			'properties' => [
				'state' => [
					'type'              => 'string',
					'enum'              => [ 'active', 'trash', 'all' ],
					'default'           => 'active',
					'validate_callback' => 'rest_validate_request_arg',
				],
				'channels' => [
					'type' => 'array',
					'uniqueItems' => true,
					'items' => [ 'type' => 'string' ],
				],
			],
		],
	];
	$runtime_path = route_policy_request_schema_drift_test_runtime(
		[ route_policy_request_schema_drift_test_route( $request_schema ) ],
		'notes-runtime.json'
	);
	[ $generated_inventory, $generated_inventory_path ] = route_policy_request_schema_drift_test_build_inventory( $runtime_path, 'generated-inventory.json' );
	route_policy_request_schema_drift_test_assert( $generated_inventory['routes'][0]['schema']['request']['filters']['properties']['channels']['uniqueItems'] === true, 'nested uniqueness constraints survive the policy export' );
	$missing_unique_constraint = $generated_inventory;
	unset( $missing_unique_constraint['routes'][0]['schema']['request']['filters']['properties']['channels']['uniqueItems'] );
	$missing_unique_result = route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $missing_unique_constraint, 'missing-unique-items.json' );
	route_policy_request_schema_drift_test_assert_drift( $missing_unique_result, 'missing uniqueItems constraint' );

	$unchanged = route_policy_request_schema_drift_test_run( $runtime_path, $generated_inventory_path );
	$unchanged_summary = route_policy_request_schema_drift_test_summary( $unchanged );
	route_policy_request_schema_drift_test_assert( $unchanged['status'] === 0, 'unchanged generated request schemas pass' );
	route_policy_request_schema_drift_test_assert( $unchanged_summary['request_schema_drift'] === [], 'unchanged request schemas produce no drift entry' );

	$key_order_inventory = $generated_inventory;
	$key_order_inventory['routes'][0]['schema']['request'] = route_policy_request_schema_drift_test_reorder_keys( $key_order_inventory['routes'][0]['schema']['request'] );
	$key_order_result = route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $key_order_inventory, 'key-order-inventory.json' );
	$key_order_summary = route_policy_request_schema_drift_test_summary( $key_order_result );
	route_policy_request_schema_drift_test_assert( $key_order_result['status'] === 0, 'associative key order changes pass' );
	route_policy_request_schema_drift_test_assert( $key_order_summary['request_schema_drift'] === [], 'associative key order changes produce no drift entry' );

	$get_request_schema = [ 'search' => [ 'type' => 'string', 'maxLength' => 120 ] ];
	$post_request_schema = [ 'notes' => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 600 ] ] ];
	$per_method_runtime_path = route_policy_request_schema_drift_test_runtime(
		[
			route_policy_request_schema_drift_test_route( $get_request_schema, [ 'GET' ] ),
			route_policy_request_schema_drift_test_route( $post_request_schema, [ 'POST' ] ),
		],
		'disjoint-method-runtime.json'
	);
	[ $per_method_inventory, $per_method_inventory_path ] = route_policy_request_schema_drift_test_build_inventory(
		$per_method_runtime_path,
		'disjoint-method-inventory.json',
		2
	);
	$schemas_by_method = [];
	foreach ( $per_method_inventory['routes'] as $route ) {
		foreach ( $route['methods'] as $method ) {
			$schemas_by_method[ $method ] = $route['schema']['request'];
		}
	}
	ksort( $schemas_by_method, SORT_STRING );
	route_policy_request_schema_drift_test_assert(
		$schemas_by_method === [ 'GET' => $get_request_schema, 'POST' => $post_request_schema ],
		'disjoint methods retain their own reviewed request schemas'
	);
	$per_method_result = route_policy_request_schema_drift_test_run( $per_method_runtime_path, $per_method_inventory_path );
	$per_method_summary = route_policy_request_schema_drift_test_summary( $per_method_result );
	route_policy_request_schema_drift_test_assert( $per_method_result['status'] === 0, 'different request schemas on disjoint methods pass coverage' );
	route_policy_request_schema_drift_test_assert( $per_method_summary['request_schema_drift'] === [], 'disjoint method schemas produce no drift entry' );

	$removed_argument_inventory = $generated_inventory;
	unset( $removed_argument_inventory['routes'][0]['schema']['request']['search'] );
	route_policy_request_schema_drift_test_assert_drift(
		route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $removed_argument_inventory, 'removed-argument-inventory.json' ),
		'removing an argument'
	);

	$minimum_inventory = $generated_inventory;
	$minimum_inventory['routes'][0]['schema']['request']['page']['minimum'] = 2;
	route_policy_request_schema_drift_test_assert_drift(
		route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $minimum_inventory, 'minimum-inventory.json' ),
		'changing an argument minimum'
	);

	$nested_inventory = $generated_inventory;
	$nested_inventory['routes'][0]['schema']['request']['filters']['properties']['state']['type'] = 'integer';
	route_policy_request_schema_drift_test_assert_drift(
		route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $nested_inventory, 'nested-property-inventory.json' ),
		'changing a nested property'
	);

	$list_order_inventory = $generated_inventory;
	$list_order_inventory['routes'][0]['schema']['request']['filters']['properties']['state']['enum'] = [ 'trash', 'active', 'all' ];
	route_policy_request_schema_drift_test_assert_drift(
		route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $list_order_inventory, 'list-order-inventory.json' ),
		'changing a JSON list order'
	);

	$validator_inventory = $generated_inventory;
	$validator_inventory['routes'][0]['schema']['request']['search']['validate_callback'] = 'different_validator';
	$validator_drift = route_policy_request_schema_drift_test_assert_drift(
		route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $validator_inventory, 'validator-inventory.json' ),
		'changing validate_callback metadata'
	);
	route_policy_request_schema_drift_test_assert(
		$validator_drift['expected_argument_names'] === [ 'filters', 'page', 'search' ]
			&& $validator_drift['inventory_argument_names'] === [ 'filters', 'page', 'search' ],
		'request schema diagnostics report argument names without metadata values'
	);
	route_policy_request_schema_drift_test_assert(
		$validator_drift['expected_request_schema_hash'] !== $validator_drift['inventory_request_schema_hash'],
		'validate_callback metadata differences remain detectable through schema hashes'
	);

	$default_inventory = $generated_inventory;
	$default_inventory['routes'][0]['schema']['request']['search']['default'] = 'different';
	$default_drift = route_policy_request_schema_drift_test_assert_drift(
		route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $default_inventory, 'default-inventory.json' ),
		'changing default metadata'
	);
	route_policy_request_schema_drift_test_assert(
		$default_drift['expected_request_schema_hash'] !== $default_drift['inventory_request_schema_hash'],
		'default metadata differences remain detectable through schema hashes'
	);

	$identity_inventory = $generated_inventory;
	$identity_inventory['routes'][0]['callback'] .= '::changed';
	$identity_result = route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $identity_inventory, 'identity-inventory.json' );
	$identity_summary = route_policy_request_schema_drift_test_summary( $identity_result );
	route_policy_request_schema_drift_test_assert( $identity_result['status'] === 1, 'callback identity changes retain the existing failure status' );
	route_policy_request_schema_drift_test_assert( count( $identity_summary['changed_identity'] ) === 1, 'callback identity changes remain separately reported' );
	route_policy_request_schema_drift_test_assert( $identity_summary['request_schema_drift'] === [], 'schema drift is not added when route identity does not match' );

	$duplicate_runtime_path = route_policy_request_schema_drift_test_runtime(
		[
			route_policy_request_schema_drift_test_route( $request_schema, [ 'POST' ] ),
			route_policy_request_schema_drift_test_route(
				array_replace( $request_schema, [ 'page' => [ 'type' => 'integer', 'minimum' => 2 ] ] ),
				[ 'POST' ]
			),
		],
		'conflicting-duplicate-runtime.json'
	);
	$duplicate_result = route_policy_request_schema_drift_test_run( $duplicate_runtime_path, $generated_inventory_path );
	route_policy_request_schema_drift_test_assert( $duplicate_result['status'] === 2, 'overlapping duplicate handlers with different request schemas are rejected as invalid runtime input' );
	route_policy_request_schema_drift_test_assert(
		str_contains( $duplicate_result['output'], 'conflicting request schemas' ) && str_contains( $duplicate_result['output'], 'POST' ),
		'conflicting duplicate handlers identify their method in an explicit diagnostic'
	);

	$empty_runtime_path = route_policy_request_schema_drift_test_runtime(
		[ route_policy_request_schema_drift_test_route( [] ) ],
		'empty-schema-runtime.json'
	);
	[ , $empty_inventory_path ] = route_policy_request_schema_drift_test_build_inventory( $empty_runtime_path, 'empty-schema-inventory.json' );
	$empty_result = route_policy_request_schema_drift_test_run( $empty_runtime_path, $empty_inventory_path );
	route_policy_request_schema_drift_test_assert( $empty_result['status'] === 0, 'an empty request schema is accepted' );

	$invalid_runtime_path = route_policy_request_schema_drift_test_runtime(
		[ route_policy_request_schema_drift_test_route( [ [ 'type' => 'string' ] ] ) ],
		'invalid-runtime-schema.json'
	);
	$invalid_runtime_result = route_policy_request_schema_drift_test_run( $invalid_runtime_path, $generated_inventory_path );
	route_policy_request_schema_drift_test_assert( $invalid_runtime_result['status'] === 2, 'a non-empty list is rejected as runtime request schema' );
	route_policy_request_schema_drift_test_assert( str_contains( $invalid_runtime_result['output'], 'args must be a JSON object' ), 'invalid runtime request schema has a field-specific diagnostic' );

	$invalid_inventory = $generated_inventory;
	$invalid_inventory['routes'][0]['schema']['request'] = [ [ 'type' => 'string' ] ];
	$invalid_inventory_result = route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $invalid_inventory, 'invalid-inventory-schema.json' );
	route_policy_request_schema_drift_test_assert( $invalid_inventory_result['status'] === 2, 'a non-empty list is rejected as inventory request schema' );
	route_policy_request_schema_drift_test_assert( str_contains( $invalid_inventory_result['output'], 'schema.request must be a JSON object' ), 'invalid inventory request schema has a field-specific diagnostic' );

	$invalid_nested_inventory = $generated_inventory;
	$invalid_nested_inventory['routes'][0]['schema']['request']['filters']['properties'] = [ [ 'type' => 'string' ] ];
	$invalid_nested_result = route_policy_request_schema_drift_test_run_inventory_variant( $runtime_path, $invalid_nested_inventory, 'invalid-nested-schema.json' );
	route_policy_request_schema_drift_test_assert( $invalid_nested_result['status'] === 2, 'non-object nested properties are rejected' );
	route_policy_request_schema_drift_test_assert( str_contains( $invalid_nested_result['output'], 'properties must be a JSON object' ), 'invalid nested properties have a field-specific diagnostic' );

	fwrite( STDOUT, "PASS: route policy request schema drift harness ({$assertion_count} assertions)\n" );
} catch ( Throwable $exception ) {
	fwrite( STDERR, 'FAIL: ' . $exception->getMessage() . "\n" );
	$exit_status = 1;
} finally {
	foreach ( glob( $temp_dir . '/*' ) ?: [] as $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
	}
	rmdir( $temp_dir );
	if ( $created_scratch_root ) {
		rmdir( $scratch_root );
	}
}

exit( $exit_status ?? 0 );
