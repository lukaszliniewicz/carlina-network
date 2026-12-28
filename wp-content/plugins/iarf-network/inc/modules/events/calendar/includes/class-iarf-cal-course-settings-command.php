<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-CLI: wp iarf-cal course-settings seed [--apply]
 *
 * Reports what the course publication seed the site supplies could store, and stores it with --apply. A setting that was
 * ever stored is left as it is.
 */
final class IARF_Cal_Course_Settings_Command {

	/**
	 * Fill the course publication settings from the seed the site supplies.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Store what the seed can fill. Without this flag nothing is stored.
	 *
	 * @param array<int,string>   $args       Positional arguments (unused).
	 * @param array<string,mixed> $assoc_args Flags.
	 * @return void
	 */
	public function seed( $args, $assoc_args ) {
		unset( $args );
		if ( '0.0.0' === (string) get_option( 'iarf_cal_version', '0.0.0' ) ) {
			WP_CLI::error( 'A new calendar takes no course publication seed.' );
		}
		$plan = IARF_Cal_Database::course_publication_seed_plan();
		if ( ! $plan['supplied'] ) {
			WP_CLI::warning( 'This site supplies no course publication seed, so there is nothing to store.' );
			return;
		}
		WP_CLI::log( 'Categories: ' . ( null === $plan['categories'] ? 'nothing to store' : wp_json_encode( $plan['categories'] ) ) );
		WP_CLI::log( 'Organiser types: ' . ( null === $plan['organisers'] ? 'nothing to store' : wp_json_encode( $plan['organisers'] ) ) );
		if ( empty( $assoc_args['apply'] ) ) {
			WP_CLI::log( 'Nothing stored. Run with --apply to store.' );
			return;
		}
		IARF_Cal_Database::store_course_publication_seed( $plan );
		if ( ! IARF_Cal_Database::course_publication_settings_missing() ) {
			update_option( IARF_Cal_Database::COURSE_SEED_PENDING_OPTION, 0, true );
		}
		WP_CLI::success( 'The course publication settings are stored where the seed could fill them.' );
	}
}
