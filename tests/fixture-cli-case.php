<?php
/**
 * Shared test-only helper for closed fixture CLI cases.
 *
 * @package IARF
 */

declare(strict_types=1);

/**
 * Selects a closed, literal test-fixture case from its native CLI arguments.
 *
 * @param mixed[]  $arguments     Raw native argument list after the entrypoint name.
 * @param string   $default_case  Case used when no arguments were supplied.
 * @param string[] $allowed_cases Closed list of accepted cases.
 *
 * @return string
 */
function iarf_test_fixture_case( array $arguments, string $default_case, array $allowed_cases ): string {
	if ( 0 === count( $arguments ) ) {
		return $default_case;
	}

	if ( 1 !== count( $arguments ) || ! is_string( $arguments[0] ) || ! str_starts_with( $arguments[0], '--case=' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Closed CLI refusals use native STDERR without loading WordPress.
		fwrite( STDERR, "Invalid fixture case arguments.\n" );
		exit( 2 );
	}

	$case = substr( $arguments[0], 7 );
	if ( ! in_array( $case, $allowed_cases, true ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Closed CLI refusals use native STDERR without loading WordPress.
		fwrite( STDERR, "Invalid fixture case arguments.\n" );
		exit( 2 );
	}

	return $case;
}
