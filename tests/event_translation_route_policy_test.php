<?php
/**
 * A full route-inventory refresh must keep the event-translation draft row.
 *
 * The POST .../translations/{lang}/draft registration was added to the
 * reviewed inventory by hand because the builder's closed event-translation
 * contract list did not carry it: the builder then stopped the whole refresh
 * with "Unreviewed activity translation route registration". The contract
 * list now carries the exact tuple, so all six registrations regenerate
 * byte-identical inventory rows, and a changed tuple still stops the builder.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem or JSON wrappers.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$root           = dirname( __DIR__ );
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};

$temp_dir = sys_get_temp_dir() . '/event-translation-route-policy-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: Could not create isolated synthetic route export directory.\n" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI diagnostic.
	exit( 1 );
}

$run_builder = static function ( array $routes ) use ( $root, $temp_dir ): array {
	$runtime_path = $temp_dir . '/runtime-' . bin2hex( random_bytes( 6 ) ) . '.json';
	if ( file_put_contents( $runtime_path, json_encode( array( 'routes' => $routes ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ) === false ) {
		throw new RuntimeException( 'Could not write the synthetic route export.' );
	}
	$output = array();
	$status = 1;
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute the fixed local builder against this owned synthetic export.
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $runtime_path ) . ' 2>&1', $output, $status );
	if ( ! unlink( $runtime_path ) ) {
		throw new RuntimeException( 'Owned route export cleanup failed.' );
	}
	$stdout  = implode( PHP_EOL, $output );
	$decoded = json_decode( $stdout, true );
	return array( 'status' => $status, 'output' => $stdout, 'decoded' => is_array( $decoded ) ? $decoded : array() );
};

$failure = null;
try {
	$inventory_document = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
	$committed          = array_values(
		array_filter(
			(array) ( $inventory_document['routes'] ?? array() ),
			static fn( $route ) => ( $route['callback'] ?? null ) === 'IARF_Event_Translation_Controller::handle'
		)
	);
	$assert_same( 6, count( $committed ), 'The committed inventory must carry six event-translation registrations.' );

	// The runtime export shape the builder consumes, rebuilt from the
	// committed rows (identity fields plus the registered request args).
	$runtime_routes = array_map(
		static fn( $route ) => array(
			'namespace'           => $route['namespace'],
			'methods'             => $route['methods'],
			'path'                => $route['path'],
			'callback'            => $route['callback'],
			'permission_callback' => $route['permission_callback'],
			'args'                => $route['schema']['request'] ?? array(),
		),
		$committed
	);

	$built = $run_builder( $runtime_routes );
	$assert_same( 0, $built['status'], 'The builder must accept the six event-translation registrations: ' . $built['output'] );
	$built_routes = $built['decoded']['routes'] ?? array();
	$assert_same( 6, count( $built_routes ), 'The builder must emit all six event-translation rows.' );

	$by_identity = static function ( array $routes ) : array {
		$map = array();
		foreach ( $routes as $route ) {
			$map[ implode( '|', array( $route['namespace'], implode( ',', $route['methods'] ), $route['path'], $route['callback'], $route['permission_callback'] ) ) ] = $route;
		}
		return $map;
	};
	$built_map     = $by_identity( $built_routes );
	$committed_map = $by_identity( $committed );
	foreach ( $committed as $row ) {
		$identity = implode( '|', array( $row['namespace'], implode( ',', $row['methods'] ), $row['path'], $row['callback'], $row['permission_callback'] ) );
		$assert_same( $row, $built_map[ $identity ] ?? null, 'The regenerated row must equal the committed row for ' . $row['path'] . '.' );
	}

	$draft = null;
	foreach ( $committed as $row ) {
		if ( str_ends_with( (string) $row['path'], '/draft' ) ) $draft = $row;
	}
	$assert( is_array( $draft ), 'The committed inventory must carry the draft row.' );
	$assert_same( array( 'POST' ), $draft['methods'] ?? null, 'The draft row must be the POST registration.' );
	$assert_same( 'caller-stable-key', $draft['idempotency'] ?? null, 'The draft row must keep its caller-stable-key idempotency.' );

	// A changed draft tuple is not the reviewed registration and must stop
	// the builder rather than inherit the classification.
	$near_miss = $runtime_routes;
	foreach ( $near_miss as &$route ) {
		if ( str_ends_with( (string) $route['path'], '/draft' ) ) $route['methods'] = array( 'PUT' );
	}
	unset( $route );
	$rejected = $run_builder( $near_miss );
	$assert_same( 1, $rejected['status'], 'A PUT draft near-miss must stop the builder.' );
	$assert(
		str_contains( $rejected['output'], 'Unreviewed activity translation route registration' ),
		'A PUT draft near-miss must fail as unreviewed.'
	);
} catch ( Throwable $error ) {
	$failure = $error;
}

if ( ! rmdir( $temp_dir ) ) {
	fwrite( STDERR, "FAIL: Synthetic route export directory cleanup failed.\n" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI diagnostic.
	exit( 1 );
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL event translation route policy: ' . $failure->getMessage() . "\n" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone CLI assertion, never an HTTP response.
	exit( 1 );
}

echo "PASS event translation route policy ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
