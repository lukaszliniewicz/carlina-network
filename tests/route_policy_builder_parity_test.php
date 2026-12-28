<?php
/**
 * Hold the route policy inventory builder level with the reviewed inventory.
 *
 * Reviewed classifications are committed to config/route-policy-inventory.json, and the builder
 * (ops/build-route-policy-inventory.php) must reproduce them from a runtime registration, or the
 * next rebuild from dev silently moves reviewed routes back to the default. This test feeds the
 * builder the registration half of every committed record (namespace, methods, path, callback,
 * permission callback, registered arguments), exactly as ops/export-route-inventory.php would,
 * and requires the whole inventory back, in the same order.
 *
 * It does not replace the dev export check (refresh-dev-route-policy-inventory.ps1 -CheckOnly),
 * which compares against what dev really registers.
 */

declare(strict_types=1);

$root           = dirname( __DIR__ );
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$assert         = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$committed = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
$assert( is_array( $committed['routes'] ?? null ) && array() !== $committed['routes'], 'The reviewed inventory lists routes.' );

$export = array( 'routes' => array() );
foreach ( $committed['routes'] as $entry ) {
	$export['routes'][] = array(
		'namespace'           => $entry['namespace'],
		'path'                => $entry['path'],
		'methods'             => $entry['methods'],
		'callback'            => $entry['callback'],
		'permission_callback' => $entry['permission_callback'],
		'args'                => $entry['schema']['request'],
	);
}

$temporary = tempnam( sys_get_temp_dir(), 'route-builder-parity-' );
$assert( is_string( $temporary ), 'A temporary export file is required.' );
try {
	$json = json_encode( $export, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	$assert( strlen( $json ) === file_put_contents( $temporary, $json ), 'The synthetic export could not be written.' );

	$output = array();
	$status = 1;
	exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, $root . '/ops/build-route-policy-inventory.php', $temporary ) ) ) . ' 2>&1', $output, $status );
	$assert( 0 === $status, 'The builder accepted the reviewed registrations: ' . implode( ' ', $output ) );
	$built = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
} finally {
	unlink( $temporary );
}

foreach ( array( 'schema_version', 'policy_version', 'source_environment', 'managed_namespaces', 'route_count' ) as $field ) {
	$assert( ( $built[ $field ] ?? null ) === ( $committed[ $field ] ?? null ), 'The builder keeps the reviewed ' . $field . '.' );
}

$assert( count( $built['routes'] ) === count( $committed['routes'] ), 'The builder emits every reviewed route and no other.' );
$differences = array();
foreach ( $committed['routes'] as $index => $entry ) {
	$rebuilt = $built['routes'][ $index ] ?? null;
	if ( $rebuilt === $entry ) {
		continue;
	}
	$fields = array();
	foreach ( array_keys( $entry + (array) $rebuilt ) as $field ) {
		if ( ( $rebuilt[ $field ] ?? null ) !== ( $entry[ $field ] ?? null ) ) {
			$fields[] = $field;
		}
	}
	$differences[] = implode( ',', $entry['methods'] ) . ' ' . $entry['path'] . ' (' . implode( ', ', $fields ) . ')';
}
$assert(
	array() === $differences,
	count( $differences ) . " reviewed routes differ from the builder's output, in order; the first: " . implode( '; ', array_slice( $differences, 0, 5 ) )
);

echo 'Route policy builder parity test passed (' . count( $committed['routes'] ) . " routes).\n";
