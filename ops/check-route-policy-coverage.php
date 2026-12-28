<?php
/**
 * Check a runtime REST export against the reviewed route-policy inventory.
 *
 * Usage:
 *   php ops/check-route-policy-coverage.php runtime-routes.json [inventory.json [companion-rows.php]]
 *
 * companion-rows.php is the file of rows the site supplies. The namespaces checked are the inventory's own and those the
 * site adds with the iarf_route_policy_namespaces filter, as the export recorded them.
 */

declare(strict_types=1);

const IARF_ROUTE_COVERAGE_MAX_JSON_BYTES = 16777216;

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This tool is CLI-only.\n" );
	exit( 2 );
}

/** @return never */
function iarf_route_coverage_fail( string $message, int $status = 2 ) {
	fwrite( STDERR, "Route policy coverage: {$message}\n" );
	exit( $status );
}

function iarf_route_coverage_is_list( array $value ): bool {
	return $value === [] || array_keys( $value ) === range( 0, count( $value ) - 1 );
}

function iarf_route_coverage_is_object_shape( array $value ): bool {
	return $value === [] || ! iarf_route_coverage_is_list( $value );
}

function iarf_route_coverage_normalize_schema( array $value ): array {
	foreach ( $value as $key => $nested ) {
		if ( is_array( $nested ) ) {
			$value[ $key ] = iarf_route_coverage_normalize_schema( $nested );
		}
	}

	if ( ! iarf_route_coverage_is_list( $value ) ) {
		ksort( $value );
	}

	return $value;
}

function iarf_route_coverage_schema_hash( array $schema ): string {
	return substr( hash( 'sha256', serialize( $schema ) ), 0, 16 );
}

function iarf_route_coverage_validate_schema_definition( array $definition, string $label ): void {
	if ( ! iarf_route_coverage_is_object_shape( $definition ) ) {
		iarf_route_coverage_fail( "{$label} must be a JSON object" );
	}
	if ( ! array_key_exists( 'properties', $definition ) ) {
		return;
	}

	$properties = $definition['properties'];
	if ( ! is_array( $properties ) || ! iarf_route_coverage_is_object_shape( $properties ) ) {
		iarf_route_coverage_fail( "{$label} properties must be a JSON object" );
	}

	foreach ( $properties as $name => $property ) {
		if ( ! is_string( $name ) || trim( $name ) === '' || ! is_array( $property ) ) {
			iarf_route_coverage_fail( "{$label} contains an invalid property schema" );
		}
		iarf_route_coverage_validate_schema_definition( $property, "{$label} properties.{$name}" );
	}
}

function iarf_route_coverage_request_schema( $value, string $label ): array {
	if ( ! is_array( $value ) || ! iarf_route_coverage_is_object_shape( $value ) ) {
		iarf_route_coverage_fail( "{$label} must be a JSON object" );
	}

	foreach ( $value as $name => $definition ) {
		if ( ! is_string( $name ) || trim( $name ) === '' || ! is_array( $definition ) ) {
			iarf_route_coverage_fail( "{$label} contains an invalid argument schema" );
		}
		iarf_route_coverage_validate_schema_definition( $definition, "{$label}.{$name}" );
	}

	return iarf_route_coverage_normalize_schema( $value );
}

function iarf_route_coverage_inventory_request_schema( array $route, string $label ): array {
	$schema = $route['schema'] ?? null;
	if ( ! is_array( $schema ) || ! iarf_route_coverage_is_object_shape( $schema ) || ! array_key_exists( 'request', $schema ) ) {
		iarf_route_coverage_fail( "{$label} schema.request must be a JSON object" );
	}

	return iarf_route_coverage_request_schema( $schema['request'], "{$label} schema.request" );
}

function iarf_route_coverage_runtime_request_schema( array $route, string $label ): array {
	if ( array_key_exists( 'args', $route ) ) {
		return iarf_route_coverage_request_schema( $route['args'], "{$label} args" );
	}

	$schema = $route['schema'] ?? null;
	if ( is_array( $schema ) && array_key_exists( 'request', $schema ) ) {
		return iarf_route_coverage_request_schema( $schema['request'], "{$label} schema.request" );
	}

	return [];
}

function iarf_route_coverage_read_json( string $path, string $label ): array {
	if ( $path === '' || ! is_file( $path ) || ! is_readable( $path ) ) {
		iarf_route_coverage_fail( "{$label} is not a readable file: {$path}" );
	}

	$size = @filesize( $path );
	if ( $size === false ) {
		iarf_route_coverage_fail( "could not determine the size of {$label}: {$path}" );
	}
	if ( $size > IARF_ROUTE_COVERAGE_MAX_JSON_BYTES ) {
		iarf_route_coverage_fail( "{$label} exceeds the 16 MiB input limit" );
	}

	$contents = @file_get_contents( $path );
	if ( $contents === false ) {
		iarf_route_coverage_fail( "could not read {$label}: {$path}" );
	}
	if ( strlen( $contents ) > IARF_ROUTE_COVERAGE_MAX_JSON_BYTES ) {
		iarf_route_coverage_fail( "{$label} exceeds the 16 MiB input limit" );
	}

	try {
		$decoded = json_decode( $contents, true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $exception ) {
		iarf_route_coverage_fail( "{$label} contains invalid JSON: " . $exception->getMessage() );
	}
	if ( ! is_array( $decoded ) ) {
		iarf_route_coverage_fail( "{$label} must contain a JSON object" );
	}

	return $decoded;
}

/** @return list<string> */
function iarf_route_coverage_methods( $value, string $label ): array {
	if ( ! is_array( $value ) || ! iarf_route_coverage_is_list( $value ) || $value === [] ) {
		iarf_route_coverage_fail( "{$label} must be a non-empty JSON array of HTTP methods" );
	}

	$methods = [];
	foreach ( $value as $method ) {
		if ( ! is_string( $method ) || trim( $method ) === '' ) {
			iarf_route_coverage_fail( "{$label} contains an invalid HTTP method" );
		}
		$method = strtoupper( trim( $method ) );
		if ( ! preg_match( '/^[A-Z]+$/', $method ) ) {
			iarf_route_coverage_fail( "{$label} contains an invalid HTTP method: {$method}" );
		}
		$methods[] = $method;
	}

	return array_values( array_unique( $methods ) );
}

function iarf_route_coverage_path_matches_namespace( string $path, string $namespace ): bool {
	$prefix = '/' . $namespace;
	return $path === $prefix || str_starts_with( $path, $prefix . '/' );
}

function iarf_route_coverage_pair_key( string $method, string $path ): string {
	return serialize( [ $method, $path ] );
}

function iarf_route_coverage_handler_key( string $namespace, string $path, string $callback, string $permission_callback ): string {
	return serialize( [ $namespace, $path, $callback, $permission_callback ] );
}

function iarf_route_coverage_identity_key( string $callback, string $permission_callback ): string {
	return serialize( [ $callback, $permission_callback ] );
}

function iarf_route_coverage_route_string( array $route, string $field, string $label ): string {
	$value = $route[ $field ] ?? null;
	if ( ! is_string( $value ) || trim( $value ) === '' ) {
		iarf_route_coverage_fail( "{$label} requires a non-empty string {$field}" );
	}
	return $value;
}

/**
 * @param string[] $site_namespaces The namespaces the site manages besides the inventory's own.
 */
function iarf_route_coverage_inventory( array $inventory, array $site_namespaces ): array {
	$policy_version = $inventory['policy_version'] ?? null;
	if ( ! is_string( $policy_version ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}\.\d+$/', $policy_version ) ) {
		iarf_route_coverage_fail( 'inventory has an invalid policy_version' );
	}

	$namespaces = $inventory['managed_namespaces'] ?? null;
	if ( ! is_array( $namespaces ) || ! iarf_route_coverage_is_list( $namespaces ) || $namespaces === [] ) {
		iarf_route_coverage_fail( 'inventory managed_namespaces must be a non-empty JSON array' );
	}
	$network_namespaces = [];
	foreach ( $namespaces as $namespace ) {
		if ( ! is_string( $namespace ) || trim( $namespace ) === '' ) {
			iarf_route_coverage_fail( 'inventory managed_namespaces contains an invalid namespace' );
		}
		if ( isset( $network_namespaces[ $namespace ] ) ) {
			iarf_route_coverage_fail( "inventory managed_namespaces duplicates {$namespace}" );
		}
		$network_namespaces[ $namespace ] = true;
	}
	$managed_namespaces = array_merge( $namespaces, $site_namespaces );

	$routes = $inventory['routes'] ?? null;
	if ( ! is_array( $routes ) || ! iarf_route_coverage_is_list( $routes ) ) {
		iarf_route_coverage_fail( 'inventory routes must be a JSON array' );
	}

	$by_pair = [];
	foreach ( $routes as $index => $route ) {
		$label = "inventory route[{$index}]";
		if ( ! is_array( $route ) ) {
			iarf_route_coverage_fail( "{$label} must be a JSON object" );
		}
		$namespace = iarf_route_coverage_route_string( $route, 'namespace', $label );
		if ( ! IARF_Route_Policy_Inventory::covers_namespace( $managed_namespaces, $namespace ) ) {
			iarf_route_coverage_fail( "{$label} uses an unmanaged namespace: {$namespace}" );
		}
		$path = iarf_route_coverage_route_string( $route, 'path', $label );
		if ( ! iarf_route_coverage_path_matches_namespace( $path, $namespace ) ) {
			iarf_route_coverage_fail( "{$label} path does not match namespace {$namespace}" );
		}
		$callback = iarf_route_coverage_route_string( $route, 'callback', $label );
		$permission_callback = iarf_route_coverage_route_string( $route, 'permission_callback', $label );
		$methods = iarf_route_coverage_methods( $route['methods'] ?? null, "{$label} methods" );
		$request_schema = iarf_route_coverage_inventory_request_schema( $route, $label );

		foreach ( $methods as $method ) {
			$key = iarf_route_coverage_pair_key( $method, $path );
			$by_pair[ $key ][] = [
				'method'              => $method,
				'path'                => $path,
				'callback'            => $callback,
				'permission_callback' => $permission_callback,
				'request_schema'      => $request_schema,
			];
		}
	}

	return [
		'policy_version'     => $policy_version,
		'network_namespaces' => $network_namespaces,
		'managed_namespaces' => $managed_namespaces,
		'by_pair'            => $by_pair,
	];
}

function iarf_route_coverage_runtime( array $runtime, array $managed_namespaces ): array {
	$routes = $runtime['routes'] ?? null;
	if ( ! is_array( $routes ) || ! iarf_route_coverage_is_list( $routes ) ) {
		iarf_route_coverage_fail( 'runtime export routes must be a JSON array' );
	}

	$raw_handlers = [];
	foreach ( $routes as $index => $route ) {
		$label = "runtime route[{$index}]";
		if ( ! is_array( $route ) ) {
			iarf_route_coverage_fail( "{$label} must be a JSON object" );
		}
		$namespace = iarf_route_coverage_route_string( $route, 'namespace', $label );
		if ( ! IARF_Route_Policy_Inventory::covers_namespace( $managed_namespaces, $namespace ) ) {
			continue;
		}

		$path = iarf_route_coverage_route_string( $route, 'path', $label );
		if ( ! iarf_route_coverage_path_matches_namespace( $path, $namespace ) ) {
			iarf_route_coverage_fail( "{$label} path does not match namespace {$namespace}" );
		}
		$callback = iarf_route_coverage_route_string( $route, 'callback', $label );
		$permission_callback = iarf_route_coverage_route_string( $route, 'permission_callback', $label );
		$methods = iarf_route_coverage_methods( $route['methods'] ?? null, "{$label} methods" );
		$request_schema = iarf_route_coverage_runtime_request_schema( $route, $label );
		$handler_key = iarf_route_coverage_handler_key( $namespace, $path, $callback, $permission_callback );
		if ( ! isset( $raw_handlers[ $handler_key ] ) ) {
			$raw_handlers[ $handler_key ] = [
				'namespace'           => $namespace,
				'path'                => $path,
				'callback'            => $callback,
				'permission_callback' => $permission_callback,
				'request_schemas'     => [],
				'methods'             => [],
			];
		}
		foreach ( $methods as $method ) {
			if (
				isset( $raw_handlers[ $handler_key ]['request_schemas'][ $method ] )
				&& $raw_handlers[ $handler_key ]['request_schemas'][ $method ] !== $request_schema
			) {
				iarf_route_coverage_fail( "runtime has conflicting request schemas for duplicate handler {$namespace} {$method} {$path} ({$callback})" );
			}
			$raw_handlers[ $handler_key ]['request_schemas'][ $method ] = $request_schema;
			$raw_handlers[ $handler_key ]['methods'][ $method ] = true;
		}
	}

	return $raw_handlers;
}

/**
 * The rows a site returns from the route policy filter: a PHP file that returns a list of rows. The file is the
 * site's own, read the way the site reads it.
 *
 * @return array<int,array>
 */
function iarf_route_coverage_companion_rows( string $path ): array {
	if ( ! is_file( $path ) || ! is_readable( $path ) ) {
		iarf_route_coverage_fail( "companion rows file is unavailable: {$path}" );
	}
	$rows = require $path;
	if ( ! is_array( $rows ) || ! iarf_route_coverage_is_list( $rows ) ) {
		iarf_route_coverage_fail( 'companion rows must be a PHP file that returns a list of rows' );
	}
	foreach ( $rows as $index => $row ) {
		if ( ! is_array( $row ) ) {
			iarf_route_coverage_fail( "companion row[{$index}] must be an object" );
		}
	}
	return $rows;
}

/**
 * The site's rows are checked as the running policy checks them: the same entry_errors() checks, after the
 * Network's rows, so that a repeated id or route identity is reported at the site's row. A request that two site
 * rows with patterns both match, or that a Network row and a site row both match, fails the check. A literal site row
 * and a pattern site row that match one request are returned, as the companion layer answers the literal row first.
 *
 * @return string[] The requests a literal row and a pattern row both match, each with the row that answers it.
 */
function iarf_route_coverage_check_site_rows( array $core_rows, array $site_rows, array $managed_namespaces ): array {
	$ids = [];
	$identities = [];
	$core_errors = [];
	foreach ( $core_rows as $index => $row ) {
		$core_errors = array_merge( $core_errors, IARF_Route_Policy_Inventory::entry_errors( $row, $managed_namespaces, "core route[{$index}]", $ids, $identities ) );
	}
	if ( $core_errors !== [] ) {
		iarf_route_coverage_fail( 'the Network rows do not pass the policy checks: ' . implode( '; ', array_slice( $core_errors, 0, 5 ) ) );
	}

	$site_errors = [];
	foreach ( $site_rows as $index => $row ) {
		$site_errors = array_merge( $site_errors, IARF_Route_Policy_Inventory::entry_errors( $row, $managed_namespaces, "site route[{$index}]", $ids, $identities ) );
	}
	if ( $site_errors !== [] ) {
		iarf_route_coverage_fail( 'site rows the running policy would refuse: ' . implode( '; ', array_slice( array_values( array_unique( $site_errors ) ), 0, 10 ) ) );
	}

	$all = array_merge( $core_rows, $site_rows );
	$core_count = count( $core_rows );
	$double_matches = [];
	$literal_first = [];
	foreach ( $site_rows as $index => $row ) {
		$row_is_pattern = str_contains( (string) $row['path'], '(?P<' );
		foreach ( iarf_route_coverage_samples( (string) $row['path'] ) as $sample ) {
			foreach ( $all as $other_index => $other ) {
				if ( $other === $row || ( $other['namespace'] ?? '' ) !== $row['namespace'] ) continue;
				$methods = array_intersect( (array) $row['methods'], (array) $other['methods'] );
				if ( $methods === [] ) continue;
				if ( ! preg_match( IARF_Route_Policy_Inventory::route_pattern( (string) $other['path'] ), $sample ) ) continue;
				$label = $other_index < $core_count ? "core route[{$other_index}]" : 'site route[' . ( $other_index - $core_count ) . ']';
				$names = [ "site route[{$index}]", $label ];
				sort( $names );
				$pair = implode( ' and ', $names ) . ' both match ' . implode( ',', $methods ) . " {$sample}";
				// The companion layer answers a literal path from its exact index before it tries any pattern, so a literal site
				// row and a pattern site row are reported, not refused. A Network row always answers first, so a site row that
				// a Network row matches is never used, and two pattern rows cannot be told apart: both are refused.
				if ( $other_index >= $core_count && $row_is_pattern !== str_contains( (string) $other['path'], '(?P<' ) ) {
					$literal_first[ $pair ] = true;
					continue;
				}
				$double_matches[ $pair ] = true;
			}
		}
	}
	if ( $double_matches !== [] ) {
		iarf_route_coverage_fail( count( $double_matches ) . ' request(s) match two rows the policy cannot choose between: ' . implode( '; ', array_slice( array_keys( $double_matches ), 0, 10 ) ) );
	}
	return array_keys( $literal_first );
}

/**
 * Concrete paths that a row's pattern matches, built from sample values for its named groups. The values are a sample,
 * not every request: a pair of rows that overlap only on values outside the sample is not found.
 *
 * @return string[]
 */
function iarf_route_coverage_samples( string $path ): array {
	$parts = [];
	$literal = '';
	$length = strlen( $path );
	for ( $i = 0; $i < $length; $i++ ) {
		if ( substr( $path, $i, 4 ) !== '(?P<' ) {
			$literal .= $path[ $i ];
			continue;
		}
		$name_end = strpos( $path, '>', $i );
		$depth = 0;
		$j = $i;
		for ( ; $j < $length; $j++ ) {
			if ( $path[ $j ] === '\\' ) { $j++; continue; }
			if ( $path[ $j ] === '(' ) $depth++;
			if ( $path[ $j ] === ')' && --$depth === 0 ) break;
		}
		if ( $name_end === false || $j >= $length ) return [];
		$parts[] = [ 'literal' => $literal ];
		$parts[] = [ 'group' => substr( $path, $name_end + 1, $j - $name_end - 1 ) ];
		$literal = '';
		$i = $j;
	}
	$parts[] = [ 'literal' => $literal ];

	$candidates = [ '0', '1', '42', 'a', 'abc', 'a-1', 'a1', 'x_y', 'Ab_1', 'token123', '0a-9', 'a.b', 'ab-cdef-0123' ];
	$options = [];
	foreach ( $parts as $part ) {
		if ( isset( $part['literal'] ) ) continue;
		$fits = array_values( array_filter( $candidates, static fn( $value ) => preg_match( '~^(?:' . $part['group'] . ')$~D', $value ) === 1 ) );
		if ( $fits === [] ) return [];
		$options[] = $fits;
	}

	$samples = [ '' ];
	$group = 0;
	foreach ( $parts as $part ) {
		if ( isset( $part['literal'] ) ) {
			$samples = array_map( static fn( $sample ) => $sample . $part['literal'], $samples );
			continue;
		}
		$next = [];
		foreach ( $samples as $sample ) {
			foreach ( $options[ $group ] as $value ) $next[] = $sample . $value;
		}
		$samples = array_slice( $next, 0, 256 );
		$group++;
	}
	$valid = [];
	foreach ( $samples as $sample ) {
		if ( preg_match( IARF_Route_Policy_Inventory::route_pattern( $path ), $sample ) === 1 ) $valid[] = $sample;
	}
	return $valid;
}

function iarf_route_coverage_generate( string $root, string $runtime_path, array $inventory_namespaces, string $site_rows_path ): array {
	$builder = $root . '/ops/build-route-policy-inventory.php';
	if ( ! is_file( $builder ) || ! is_readable( $builder ) ) {
		iarf_route_coverage_fail( "route inventory generator is unavailable: {$builder}" );
	}

	// The generator also writes the rows of the routes the runtime serves outside the Network, beside the Network's rows. The
	// site's rows tell it which routes belong to the site's own plugins.
	$companion_out = tempnam( sys_get_temp_dir(), 'iarf-route-companions-' );
	if ( $companion_out === false ) {
		iarf_route_coverage_fail( 'a temporary file for the generated companion rows could not be created' );
	}
	$command = escapeshellarg( PHP_BINARY ) . ' '
		. escapeshellarg( $builder ) . ' '
		. escapeshellarg( $runtime_path ) . ' '
		. escapeshellarg( $companion_out ) . ' '
		. ( $site_rows_path === '' ? '' : escapeshellarg( $site_rows_path ) . ' ' ) . '2>&1';
	$output = [];
	$status = 0;
	exec( $command, $output, $status );
	$generated_json = implode( "\n", $output );
	if ( $status !== 0 ) {
		$detail = substr( trim( $generated_json ), 0, 1600 );
		unlink( $companion_out );
		iarf_route_coverage_fail( 'route inventory generator failed' . ( $detail !== '' ? ': ' . $detail : '' ) );
	}
	$generated_companions = iarf_route_coverage_companion_rows( $companion_out );
	unlink( $companion_out );

	try {
		$generated = json_decode( $generated_json, true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $exception ) {
		iarf_route_coverage_fail( 'route inventory generator returned invalid JSON: ' . $exception->getMessage() );
	}
	if ( ! is_array( $generated ) || ! is_array( $generated['routes'] ?? null ) || ! iarf_route_coverage_is_list( $generated['routes'] ) ) {
		iarf_route_coverage_fail( 'route inventory generator returned an invalid routes array' );
	}
	$generated['companion_routes'] = $generated_companions;
	$generated_namespaces = $generated['managed_namespaces'] ?? null;
	if ( ! is_array( $generated_namespaces ) || ! iarf_route_coverage_is_list( $generated_namespaces ) ) {
		iarf_route_coverage_fail( 'route inventory generator returned an invalid managed_namespaces array' );
	}
	$generated_namespace_set = [];
	foreach ( $generated_namespaces as $namespace ) {
		if ( ! is_string( $namespace ) || trim( $namespace ) === '' || isset( $generated_namespace_set[ $namespace ] ) ) {
			iarf_route_coverage_fail( 'route inventory generator returned invalid managed namespaces' );
		}
		$generated_namespace_set[ $namespace ] = true;
	}
	$inventory_namespace_names = array_keys( $inventory_namespaces );
	$generated_namespace_names = array_keys( $generated_namespace_set );
	sort( $inventory_namespace_names, SORT_STRING );
	sort( $generated_namespace_names, SORT_STRING );
	if ( $inventory_namespace_names !== $generated_namespace_names ) {
		iarf_route_coverage_fail( 'inventory managed_namespaces do not match the generator namespace set' );
	}

	return $generated;
}

$root = dirname( __DIR__ );
$runtime_path = $argv[1] ?? '';
if ( $runtime_path === '' ) {
	iarf_route_coverage_fail( 'usage: php ops/check-route-policy-coverage.php runtime-routes.json [inventory.json [companion-rows.php]]' );
}
// The plugin's classes and a site's rows file exit unless WordPress has defined ABSPATH; this command is not WordPress.
define( 'ABSPATH', $root . '/' );
require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-action.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-route-policy-inventory.php';
$inventory_path = $argv[2] ?? ( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' );
// The rows the site supplies through the route policy filter. The file holds the Network's rows only, so a
// site's export is checked against both: the same rows are added to the inventory and to the generated rows.
$companion_rows = isset( $argv[3] ) ? iarf_route_coverage_companion_rows( $argv[3] ) : [];

$runtime = iarf_route_coverage_read_json( $runtime_path, 'runtime export' );
$inventory_document = iarf_route_coverage_read_json( $inventory_path, 'route policy inventory' );
$core_rows = (array) ( $inventory_document['routes'] ?? [] );
$inventory_document['routes'] = array_merge( $core_rows, $companion_rows );
// The export records what the site answers to the namespace filter, so a site that supplies rows for a namespace and does
// not add it fails here: its routes would run without a policy. An export without that record goes by the rows.
$site_namespaces = IARF_Route_Policy_Inventory::clean_namespaces( $runtime['site_namespaces'] ?? array_column( $companion_rows, 'namespace' ) );
$inventory = iarf_route_coverage_inventory( $inventory_document, $site_namespaces );
$answered_by_literal_row = [];
if ( $companion_rows !== [] ) {
	$answered_by_literal_row = iarf_route_coverage_check_site_rows( $core_rows, $companion_rows, $inventory['managed_namespaces'] );
}
$raw_handlers = iarf_route_coverage_runtime( $runtime, $inventory['managed_namespaces'] );
$generated = iarf_route_coverage_generate( $root, $runtime_path, $inventory['network_namespaces'], $argv[3] ?? '' );
$generated['routes'] = array_merge( $generated['routes'], $generated['companion_routes'] );

$generated_by_pair = [];
$generated_methods_by_handler = [];
$checked_method_routes = 0;
foreach ( $generated['routes'] as $index => $route ) {
	$label = "generated route[{$index}]";
	if ( ! is_array( $route ) ) {
		iarf_route_coverage_fail( "{$label} must be a JSON object" );
	}
	$namespace = iarf_route_coverage_route_string( $route, 'namespace', $label );
	if ( ! IARF_Route_Policy_Inventory::covers_namespace( $inventory['managed_namespaces'], $namespace ) ) {
		continue;
	}
	$path = iarf_route_coverage_route_string( $route, 'path', $label );
	$callback = iarf_route_coverage_route_string( $route, 'callback', $label );
	$permission_callback = iarf_route_coverage_route_string( $route, 'permission_callback', $label );
	$methods = iarf_route_coverage_methods( $route['methods'] ?? null, "{$label} methods" );
	$request_schema = iarf_route_coverage_inventory_request_schema( $route, $label );
	$handler_key = iarf_route_coverage_handler_key( $namespace, $path, $callback, $permission_callback );
	foreach ( $methods as $method ) {
		$checked_method_routes++;
		$key = iarf_route_coverage_pair_key( $method, $path );
		$generated_by_pair[ $key ][] = [
			'method'              => $method,
			'path'                => $path,
			'callback'            => $callback,
			'permission_callback' => $permission_callback,
			'request_schema'      => $request_schema,
		];
		$generated_methods_by_handler[ $handler_key ][ $method ] = true;
	}
}

$missing_routes = [];
$changed_identity = [];
$request_schema_drift = [];
foreach ( $generated_by_pair as $key => $expected_routes ) {
	$candidates = $inventory['by_pair'][ $key ] ?? [];
	$used = [];
	$unmatched = [];

	foreach ( $expected_routes as $expected ) {
		$expected_identity = iarf_route_coverage_identity_key( $expected['callback'], $expected['permission_callback'] );
		$match = null;
		foreach ( $candidates as $index => $candidate ) {
			if ( isset( $used[ $index ] ) ) {
				continue;
			}
			if ( iarf_route_coverage_identity_key( $candidate['callback'], $candidate['permission_callback'] ) === $expected_identity ) {
				$match = $index;
				break;
			}
		}
		if ( $match !== null ) {
			$used[ $match ] = true;
			$candidate = $candidates[ $match ];
			if ( $candidate['request_schema'] !== $expected['request_schema'] ) {
				$request_schema_drift[] = [
					'method'                           => $expected['method'],
					'path'                             => $expected['path'],
					'expected_argument_names'          => array_keys( $expected['request_schema'] ),
					'inventory_argument_names'         => array_keys( $candidate['request_schema'] ),
					'expected_request_schema_hash'     => iarf_route_coverage_schema_hash( $expected['request_schema'] ),
					'inventory_request_schema_hash'    => iarf_route_coverage_schema_hash( $candidate['request_schema'] ),
				];
			}
		} else {
			$unmatched[] = $expected;
		}
	}

	foreach ( $unmatched as $expected ) {
		$match = null;
		$best_score = -1;
		foreach ( $candidates as $index => $candidate ) {
			if ( isset( $used[ $index ] ) ) {
				continue;
			}
			$score = ( $candidate['callback'] === $expected['callback'] ? 2 : 0 )
				+ ( $candidate['permission_callback'] === $expected['permission_callback'] ? 1 : 0 );
			if ( $score > $best_score ) {
				$best_score = $score;
				$match = $index;
			}
		}

		if ( $match === null ) {
			$missing_routes[] = [
				'method'              => $expected['method'],
				'path'                => $expected['path'],
				'callback'            => $expected['callback'],
				'permission_callback' => $expected['permission_callback'],
			];
			continue;
		}

		$used[ $match ] = true;
		$candidate = $candidates[ $match ];
		$changed_fields = [];
		if ( $candidate['callback'] !== $expected['callback'] ) {
			$changed_fields[] = 'callback';
		}
		if ( $candidate['permission_callback'] !== $expected['permission_callback'] ) {
			$changed_fields[] = 'permission_callback';
		}
		$changed_identity[] = [
			'method'                         => $expected['method'],
			'path'                           => $expected['path'],
			'changed_fields'                 => $changed_fields,
			'expected_callback'              => $expected['callback'],
			'inventory_callback'             => $candidate['callback'],
			'expected_permission_callback'   => $expected['permission_callback'],
			'inventory_permission_callback'  => $candidate['permission_callback'],
		];
	}
}

$overlaps = [];
foreach ( $generated_by_pair as $routes ) {
	if ( count( $routes ) > 1 ) {
		$overlaps[] = [
			'method'   => $routes[0]['method'],
			'path'     => $routes[0]['path'],
			'handlers' => array_map(
				static fn( array $route ): array => [
					'callback'            => $route['callback'],
					'permission_callback' => $route['permission_callback'],
				],
				$routes
			),
		];
	}
}

$excluded_methods = [];
foreach ( $raw_handlers as $handler_key => $handler ) {
	$generated_methods = $generated_methods_by_handler[ $handler_key ] ?? [];
	foreach ( array_keys( $handler['methods'] ) as $method ) {
		if ( isset( $generated_methods[ $method ] ) ) {
			continue;
		}
		$excluded_methods[] = [
			'method'              => $method,
			'namespace'           => $handler['namespace'],
			'path'                => $handler['path'],
			'callback'            => $handler['callback'],
			'permission_callback' => $handler['permission_callback'],
		];
	}
}

$sort_routes = static function ( array $left, array $right ): int {
	return [ $left['method'], $left['path'], $left['callback'], $left['permission_callback'] ]
		<=> [ $right['method'], $right['path'], $right['callback'], $right['permission_callback'] ];
};
usort( $missing_routes, $sort_routes );
usort(
	$changed_identity,
	static fn( array $left, array $right ): int =>
		[ $left['method'], $left['path'], $left['expected_callback'], $left['expected_permission_callback'] ]
		<=>
		[ $right['method'], $right['path'], $right['expected_callback'], $right['expected_permission_callback'] ]
);
usort( $excluded_methods, $sort_routes );
usort(
	$request_schema_drift,
	static fn( array $left, array $right ): int => [ $left['method'], $left['path'] ] <=> [ $right['method'], $right['path'] ]
);
usort(
	$overlaps,
	static fn( array $left, array $right ): int => [ $left['method'], $left['path'] ] <=> [ $right['method'], $right['path'] ]
);

$summary = [
	'policy_version'         => $inventory['policy_version'],
	'checked_method_routes'  => $checked_method_routes,
	'missing_routes'         => $missing_routes,
	'changed_identity'       => $changed_identity,
	'request_schema_drift'   => $request_schema_drift,
	'overlaps'               => $overlaps,
	'answered_by_literal_row' => $answered_by_literal_row,
	'excluded_methods'       => $excluded_methods,
];

try {
	$output = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
} catch ( JsonException $exception ) {
	iarf_route_coverage_fail( 'could not encode the coverage summary: ' . $exception->getMessage() );
}
fwrite( STDOUT, $output . "\n" );

exit( $missing_routes !== [] || $changed_identity !== [] || $request_schema_drift !== [] ? 1 : 0 );
