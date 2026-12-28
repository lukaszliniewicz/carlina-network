<?php
/**
 * Every check that reads the Free Library's source must fail when no checkout is named. Without
 * this a missing checkout exits 0 and is counted as a pass. The Library agreement job names the
 * checkout with IARF_FREE_LIBRARY_ROOT (scripts/fetch-free-library.mjs).
 */

declare(strict_types=1);

$root   = dirname( __DIR__ );
$checks = [
	'tests/lms_event_type_contract_test.php',
	'tests/lms_library_accepts_the_gateways_test.php',
	'tests/lms_library_marker_maintenance_test.php',
	'tests/lms_library_marker_maintenance_command_test.php',
	'tests/lms_library_youtube_alias_retirement_test.php',
];

$environment = getenv();
unset( $environment['IARF_FREE_LIBRARY_ROOT'] );
$failures = [];
foreach ( $checks as $check ) {
	$file = $root . '/' . $check;
	if ( ! is_file( $file ) ) {
		$failures[] = "{$check}: the check is missing";
		continue;
	}
	$process = proc_open(
		[ PHP_BINARY, $file ],
		[ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
		$pipes,
		$root,
		$environment
	);
	if ( ! is_resource( $process ) ) {
		$failures[] = "{$check}: the check could not be started";
		continue;
	}
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	if ( 0 === proc_close( $process ) ) {
		$failures[] = "{$check}: passed without a Library checkout (" . trim( $stdout . $stderr ) . ')';
	}
}

if ( $failures ) {
	fwrite( STDERR, "Library agreement checks that pass without a checkout:\n" . implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo 'Library agreement checks refuse to pass without a checkout (' . count( $checks ) . " checks).\n";
