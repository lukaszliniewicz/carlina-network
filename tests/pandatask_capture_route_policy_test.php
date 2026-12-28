<?php
/**
 * Exact desktop capture contracts through the real policy inventory builder.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$root = dirname( __DIR__ );
// The rows file that the builder writes exits without this constant.
define( 'ABSPATH', $root . '/' );
$handler = 'Pandatask\\Http\\Rest\\V1\\CaptureRouteHandler';
$permission = 'Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_user_logged_in_permission';
$uuid = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
$base = '/pandatask/v1/captures/(?P<capture_id>' . $uuid . ')';
$make_case = static function ( string $method, string $path, string $callback, string $projection, string $idempotency, string $resolver, string $type = 'note' ) use ( $handler, $permission ): array {
	return array(
		'route' => array(
			'namespace' => 'pandatask/v1',
			'methods' => array( $method ),
			'path' => $path,
			'callback' => $handler . '::' . $callback,
			'permission_callback' => $permission,
			'args' => array(),
		),
		'projection' => $projection,
		'idempotency' => $idempotency,
		'resolver' => $resolver,
		'type' => $type,
	);
};
$cases = array(
	$make_case( 'GET', '/pandatask/v1/capture-capabilities', 'capabilities', 'note_collection.relationship', 'safe', 'collection', 'note_collection' ),
	$make_case( 'POST', '/pandatask/v1/captures', 'submit', 'note.relationship', 'required-caller-key-and-body-digest', 'collection', 'note_collection' ),
	$make_case( 'GET', $base, 'get', 'note.relationship', 'safe', 'route_params:capture_id' ),
	$make_case( 'PUT', $base . '/assets/(?P<asset_id>' . $uuid . ')/chunks/(?P<index>\\d+)', 'chunk', 'note.relationship', 'required-capture-asset-index-and-byte-digest', 'route_params:capture_id,asset_id,index' ),
	$make_case( 'POST', $base . '/commit', 'commit', 'note.relationship', 'required-caller-key', 'route_params:capture_id' ),
);
$checks = 0;
$assert = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
};
$assert_same = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};
$find = static function ( array $inventory, array $route ): ?array {
	foreach ( $inventory['routes'] ?? array() as $entry ) {
		$matches = true;
		foreach ( array( 'namespace', 'methods', 'path', 'callback', 'permission_callback' ) as $field ) {
			if ( ( $entry[ $field ] ?? null ) !== $route[ $field ] ) { $matches = false; break; }
		}
		if ( $matches ) { return $entry; }
	}
	return null;
};
$temp_dir = sys_get_temp_dir() . '/pandatask-capture-route-policy-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) { throw new RuntimeException( 'Could not create synthetic export directory.' ); }
$run_builder = static function ( array $routes ) use ( $root, $temp_dir ): array {
	$fixture = $temp_dir . '/runtime-' . bin2hex( random_bytes( 6 ) ) . '.json';
	$rows_path = $temp_dir . '/rows-' . bin2hex( random_bytes( 6 ) ) . '.php';
	$raw = json_encode( array( 'routes' => $routes ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	if ( file_put_contents( $fixture, $raw ) !== strlen( $raw ) ) { throw new RuntimeException( 'Could not write synthetic route export.' ); }
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $fixture ) . ' ' . escapeshellarg( $rows_path ) . ' 2>&1';
	$output = array(); $status = 1;
	exec( $command, $output, $status );
	unlink( $fixture );
	$stdout = implode( PHP_EOL, $output );
	$inventory = json_decode( $stdout, true );
	if ( 0 !== $status || ! is_array( $inventory ) ) { throw new RuntimeException( 'Synthetic builder failed: ' . $stdout ); }
	// Pandatask's rows are not the Network's own, so the builder writes them to its second file.
	$rows = require $rows_path;
	return array( 'route_count' => $inventory['route_count'] + count( $rows ), 'routes' => array_merge( $inventory['routes'], $rows ) );
};
$failure = null;
try {
	$assert_same( 5, count( $cases ), 'Five fixed capture registrations are covered.' );
	$generated = $run_builder( array_column( $cases, 'route' ) );
	$assert_same( 5, $generated['route_count'] ?? null, 'Builder emits exactly five capture records.' );
	$assert_same( 5, count( $generated['routes'] ?? array() ), 'No capture registration dropped or duplicated.' );
	foreach ( $cases as $case ) {
		$route = $case['route']; $entry = $find( $generated, $route );
		$label = $route['methods'][0] . ' ' . $route['path'];
		$assert( is_array( $entry ), 'Exact identity emitted: ' . $label );
		$assert_same( 'Pandatask', $entry['owner'] ?? null, 'Capture owner remains Pandatask: ' . $label );
		$assert_same( 'relationship', $entry['auth_class'] ?? null, 'Handler relationship authorization: ' . $label );
		$assert_same( 'resource', $entry['permission_model'] ?? null, 'Handler resource permission model: ' . $label );
		$assert_same( $case['type'], $entry['resource']['type'] ?? null, 'Existing collection promotion retained: ' . $label );
		$assert_same( $case['resolver'], $entry['resource']['resolver'] ?? null, 'Existing identity resolver retained: ' . $label );
		$assert_same( 'pandatask_note_audience', $entry['resource']['scope'] ?? null, 'Canonical Note audience scope: ' . $label );
		$assert_same( 'private', $entry['data_class'] ?? null, 'Capture data remains private: ' . $label );
		$assert_same( 'no-store', $entry['cache_policy'] ?? null, 'Capture responses are no-store: ' . $label );
		$assert_same( $case['projection'], $entry['projection'] ?? null, 'Exact projection: ' . $label );
		$assert_same( $case['idempotency'], $entry['idempotency'] ?? null, 'Exact immutable identity semantics: ' . $label );
		$assert_same( 'pandatask-handler-note-audience', $entry['classification_rule'] ?? null, 'Authoritative handler classifier: ' . $label );
		$assert_same( 'registered_args', $entry['schema']['source'] ?? null, 'Registered argument provenance: ' . $label );
		$assert_same( array(), $entry['schema']['request'] ?? null, 'No fabricated manifest or chunk args: ' . $label );
		$assert_same( 'projection:' . $case['projection'], $entry['schema']['response'] ?? null, 'Response schema matches projection: ' . $label );
	}

	$negative = array();
	foreach ( $cases as $case ) {
		foreach ( array( 'callback', 'permission_callback', 'path', 'methods' ) as $field ) {
			$route = $case['route'];
			if ( 'methods' === $field ) { $route[ $field ] = array( 'DELETE' ); }
			elseif ( 'permission_callback' === $field ) { $route[ $field ] = 'Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_board_write_permission'; }
			else { $route[ $field ] .= '_unreviewed'; }
			$negative[] = array( 'route' => $route, 'drift' => $field );
		}
	}
	$drifted = $run_builder( array_column( $negative, 'route' ) );
	$assert_same( 20, $drifted['route_count'] ?? null, 'All twenty identity drift probes emitted.' );
	foreach ( $negative as $probe ) {
		$entry = $find( $drifted, $probe['route'] ); $label = $probe['drift'] . ' drift on ' . $probe['route']['path'];
		$assert( is_array( $entry ), 'Drift probe preserved: ' . $label );
		$assert( 'pandatask-handler-note-audience' !== ( $entry['classification_rule'] ?? null ), 'Drift cannot inherit capture classifier: ' . $label );
		$assert( 'pandatask_note_audience' !== ( $entry['resource']['scope'] ?? null ), 'Drift cannot inherit Note audience scope: ' . $label );
		$assert( ! in_array( $entry['resource']['type'] ?? '', array( 'note', 'note_collection' ), true ), 'Drift cannot inherit Note resource: ' . $label );
		$assert( ! in_array( $entry['projection'] ?? '', array( 'note.relationship', 'note_collection.relationship' ), true ), 'Drift cannot inherit Note projection: ' . $label );
		if ( array( 'GET' ) !== $probe['route']['methods'] ) {
			$assert( ! in_array( $entry['idempotency'] ?? '', array( 'required-caller-key-and-body-digest', 'required-capture-asset-index-and-byte-digest', 'required-caller-key' ), true ), 'Mutation drift cannot inherit capture idempotency: ' . $label );
		}
		$assert_same( array(), $entry['schema']['request'] ?? null, 'Drift does not fabricate registered arguments: ' . $label );
	}
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( glob( $temp_dir . '/*' ) ?: array() as $fixture ) { unlink( $fixture ); }
	rmdir( $temp_dir );
}
if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL Pandatask capture route policy contract: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}
echo "PASS Pandatask capture route policy contract (5 registrations, 20 drift probes, {$checks} assertions).\n";
