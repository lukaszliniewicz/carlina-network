<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase,Squiz.Commenting.FileComment.WrongStyle -- This registered test uses the suite filename; its full file docblock follows.
/**
 * Proves fixture CLI refusals and checks the read-only PHP test index.
 *
 * @package IARF
 */

declare(strict_types=1);

/**
 * Runs one fixed local PHP entrypoint with native argv and captures its result.
 *
 * @param string $entrypoint Fixed local PHP entrypoint.
 * @param array  $arguments Native arguments after the entrypoint name.
 *
 * @return array{status: int, stdout: string, stderr: string}
 * @throws RuntimeException When a local process cannot be started or read.
 */
function directory_cli_run( string $entrypoint, array $arguments ): array {
	$command     = array_merge(
		array(
			PHP_BINARY,
			'-d',
			'error_reporting=-1',
			'-d',
			'display_errors=1',
			$entrypoint,
		),
		$arguments
	);
	$descriptors = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Only fixed local PHP entrypoints run with native argv, without a shell or provider.
	$process = proc_open( $command, $descriptors, $pipes, dirname( __DIR__ ) );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start a local fixture CLI process.' );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only this fixture-owned native child pipe.
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only this fixture-owned native child pipe.
	fclose( $pipes[1] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only this fixture-owned native child pipe.
	fclose( $pipes[2] );
	$status = proc_close( $process );
	if ( ! is_string( $stdout ) || ! is_string( $stderr ) ) {
		throw new RuntimeException( 'Could not read a local fixture CLI result.' );
	}

	return array(
		'status' => $status,
		'stdout' => $stdout,
		'stderr' => $stderr,
	);
}

/**
 * Fails this protocol fixture with a bounded message.
 *
 * @param bool   $condition Condition to assert.
 * @param string $message   Static failure description.
 *
 * @return void
 */
function directory_cli_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The CLI emits only closed fixture assertions to native STDERR.
		fwrite( STDERR, "Directory CLI protocol test failed: {$message}\n" );
		exit( 1 );
	}
}

$invalid_cases = array(
	array(
		'name'       => 'directory',
		'entrypoint' => __DIR__ . '/directory_runtime_test.php',
		'cases'      => array(
			array(
				'name'      => 'legacy positional',
				'arguments' => array( 'no_hidden' ),
			),
			array(
				'name'      => 'unknown case',
				'arguments' => array( '--case=unknown' ),
			),
			array(
				'name'      => 'split case',
				'arguments' => array( '--case', 'no_hidden' ),
			),
			array(
				'name'      => 'duplicate cases',
				'arguments' => array( '--case=normal', '--case=no_hidden' ),
			),
			array(
				'name'      => 'extra known positional',
				'arguments' => array( '--case=normal', 'no_hidden' ),
			),
		),
	),
	array(
		'name'       => 'visibility',
		'entrypoint' => __DIR__ . '/member_directory_visibility_test.php',
		'cases'      => array(
			array(
				'name'      => 'legacy positional',
				'arguments' => array( 'no_visibility_api' ),
			),
			array(
				'name'      => 'unknown case',
				'arguments' => array( '--case=unknown' ),
			),
			array(
				'name'      => 'split case',
				'arguments' => array( '--case', 'no_visibility_api' ),
			),
			array(
				'name'      => 'duplicate cases',
				'arguments' => array( '--case=public_fallback', '--case=no_visibility_api' ),
			),
			array(
				'name'      => 'extra known positional',
				'arguments' => array( '--case=public_fallback', 'no_visibility_api' ),
			),
		),
	),
	array(
		'name'       => 'privacy',
		'entrypoint' => __DIR__ . '/member_directory_privacy_query_test.php',
		'cases'      => array(
			array(
				'name'      => 'legacy positional',
				'arguments' => array( 'no_visibility_api' ),
			),
			array(
				'name'      => 'unknown case',
				'arguments' => array( '--case=unknown' ),
			),
			array(
				'name'      => 'split case',
				'arguments' => array( '--case', 'no_visibility_api' ),
			),
			array(
				'name'      => 'duplicate cases',
				'arguments' => array( '--case=canonical', '--case=no_visibility_api' ),
			),
			array(
				'name'      => 'extra known positional',
				'arguments' => array( '--case=canonical', 'no_visibility_api' ),
			),
		),
	),
);

foreach ( $invalid_cases as $family ) {
	foreach ( $family['cases'] as $case ) {
		$result  = directory_cli_run( $family['entrypoint'], $case['arguments'] );
		$failure = $family['name'] . ' ' . $case['name'] . ' arguments';
		directory_cli_assert( 2 === $result['status'], $failure . ' did not return status 2.' );
		directory_cli_assert( '' === $result['stdout'], $failure . ' wrote success output.' );
		directory_cli_assert( "Invalid fixture case arguments.\n" === $result['stderr'], $failure . ' did not produce the bounded refusal.' );
	}
}

$index_result = directory_cli_run( __DIR__ . '/../tools/php-quality/list-tests.php', array( '--json' ) );
directory_cli_assert( 0 === $index_result['status'], 'the PHP test index command failed.' );
directory_cli_assert( '' === $index_result['stderr'], 'the PHP test index wrote stderr output.' );
$index = json_decode( $index_result['stdout'], true, 512, JSON_THROW_ON_ERROR );
directory_cli_assert( is_array( $index ), 'the PHP test index JSON was not an object.' );

$expected_top_level_keys = array( 'commands', 'distinct_files', 'invocations', 'schema', 'scope' );
$actual_top_level_keys   = array_keys( $index );
sort( $expected_top_level_keys );
sort( $actual_top_level_keys );
directory_cli_assert( $expected_top_level_keys === $actual_top_level_keys, 'the PHP test index schema keys changed.' );
directory_cli_assert( 1 === ( $index['schema'] ?? null ), 'the PHP test index schema version changed.' );
directory_cli_assert( is_string( $index['scope'] ?? null ), 'the PHP test index scope is missing.' );
directory_cli_assert( is_int( $index['invocations'] ?? null ), 'the PHP test index invocation measurement is missing.' );
directory_cli_assert( is_int( $index['distinct_files'] ?? null ), 'the PHP test index file measurement is missing.' );
directory_cli_assert( is_array( $index['commands'] ?? null ), 'the PHP test index commands are missing.' );
$commands = $index['commands'];
directory_cli_assert( array_is_list( $commands ), 'the PHP test index commands are not a list.' );

$expected_invocations = array(
	array(
		'file'      => 'tests/directory_runtime_test.php',
		'arguments' => array(),
	),
	array(
		'file'      => 'tests/directory_runtime_test.php',
		'arguments' => array( '--case=no_hidden' ),
	),
	array(
		'file'      => 'tests/directory_runtime_test.php',
		'arguments' => array( '--case=no_visibility' ),
	),
	array(
		'file'      => 'tests/directory_runtime_test.php',
		'arguments' => array( '--case=missing_status_sql' ),
	),
	array(
		'file'      => 'tests/directory_runtime_test.php',
		'arguments' => array( '--case=missing_wp_user_query' ),
	),
	array(
		'file'      => 'tests/member_directory_visibility_test.php',
		'arguments' => array(),
	),
	array(
		'file'      => 'tests/member_directory_visibility_test.php',
		'arguments' => array( '--case=no_visibility_api' ),
	),
	array(
		'file'      => 'tests/member_directory_privacy_query_test.php',
		'arguments' => array(),
	),
	array(
		'file'      => 'tests/member_directory_privacy_query_test.php',
		'arguments' => array( '--case=no_visibility_api' ),
	),
	array(
		'file'      => 'tests/directory_cli_protocol_test.php',
		'arguments' => array(),
	),
);

foreach ( $expected_invocations as $expected ) {
	$matches = array();
	foreach ( $commands as $command ) {
		if (
			is_array( $command )
			&& ( $command['file'] ?? null ) === $expected['file']
			&& ( $command['arguments'] ?? null ) === $expected['arguments']
		) {
			$matches[] = $command;
		}
	}

	directory_cli_assert( 1 === count( $matches ), 'an expected fixture CLI declaration was missing or duplicated.' );
	$command      = $matches[0];
	$command_keys = array_keys( $command );
	sort( $command_keys );
	directory_cli_assert( array( 'arguments', 'command', 'declared_by', 'file' ) === $command_keys, 'a fixture CLI command schema changed.' );

	$expected_command = 'php ' . $expected['file'];
	if ( $expected['arguments'] ) {
		$expected_command .= ' ' . implode( ' ', $expected['arguments'] );
	}
	$actual_command = $command['command'] ?? '';
	directory_cli_assert( $expected_command === $actual_command, 'a fixture CLI command was not normalized literally.' );
	directory_cli_assert( is_array( $command['declared_by'] ?? null ), 'a fixture CLI command has no owners.' );
	directory_cli_assert( array_is_list( $command['declared_by'] ), 'a fixture CLI owner list is not a list.' );
	directory_cli_assert( in_array( 'frontend:test:member-directory', $command['declared_by'], true ), 'a fixture CLI command lost its member-directory owner.' );

	if ( 'tests/directory_runtime_test.php' === $expected['file'] ) {
		directory_cli_assert( in_array( 'CI:quality.yml', $command['declared_by'], true ), 'a directory scenario lost its quality CI owner.' );
	}

	if ( 'tests/directory_cli_protocol_test.php' === $expected['file'] ) {
		$protocol_owners = $command['declared_by'];
		sort( $protocol_owners );
		directory_cli_assert(
			array( 'CI:quality.yml', 'frontend:test:member-directory' ) === $protocol_owners,
			'the protocol fixture invocation was not deduplicated with both owners.'
		);
	}
}

echo "Directory CLI protocol test passed.\n";
