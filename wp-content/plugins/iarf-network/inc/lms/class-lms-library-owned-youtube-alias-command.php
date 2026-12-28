<?php
/**
 * Fixed private CLI family for accounted owned YouTube alias retirement.
 *
 * @package IARF_Network
 *
 * phpcs:disable WordPress.Files.FileName -- Existing LMS command path convention.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reuses private transport through a sealed family factory. */
final class IARF_LMS_Library_Owned_YouTube_Alias_Command {
	/**
	 * Plan, apply, verify or restore accounted reciprocal owned aliases.
	 *
	 * ## OPTIONS
	 *
	 * <phase>
	 * : Exactly one of plan, apply, verify, restore.
	 *
	 * --plan=<path>
	 * : Canonical private manifest path; new for plan, existing otherwise.
	 *
	 * [--bindings=<json>]
	 * : Bounded native identity tuple list; required only for plan.
	 *
	 * [--expected-home=<home>]
	 * : Exact current installation identity; required only for plan.
	 *
	 * [--plan-sha256=<sha256>]
	 * : Exact private manifest byte digest; required except for plan.
	 *
	 * [--yes]
	 * : Explicit mutation authorization; required only for apply or restore.
	 *
	 * [--restored]
	 * : Verify the restored preimage; permitted only for verify.
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		require_once __DIR__ . '/class-lms-library-owned-marker-command.php';
		$command = IARF_LMS_Library_Owned_Marker_Command::youtube_aliases();
		$command( $args, $assoc_args );
	}
}
