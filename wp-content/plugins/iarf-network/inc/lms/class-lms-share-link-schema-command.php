<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-share-link-schema.php';

/**
 * Share links schema step:
 *
 *   wp iarf-lms share-links-schema preflight
 *   wp iarf-lms share-links-schema apply --yes
 *   wp iarf-lms share-links-schema verify
 *
 * Apply creates the table only when it is missing, verifies its physical
 * shape and stamps the marker only after verification. Existing tables
 * are never dropped or altered.
 */
final class IARF_LMS_Share_Link_Schema_Command {
	/**
	 * Report what apply would do. Changes nothing.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function preflight( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( $report['blockers'] ) WP_CLI::error( implode( '; ', $report['blockers'] ) );
		WP_CLI::success( 'Share links schema preflight complete. No data was changed.' );
	}

	/**
	 * Check the share link table, its shape and the version option.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Share links schema verification failed. Check the table, keys, version option and blockers in the report.' );
		WP_CLI::success( 'Share links schema verified. No data was changed.' );
	}

	/**
	 * Create the missing table, verify it and record the schema version.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Required explicit mutation authorization.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function apply( $args, $assoc_args ) {
		unset( $args );
		if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Explicit --yes is required.' );
		global $wpdb;
		$prefix = (string) $wpdb->prefix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) WP_CLI::error( 'Invalid LMS table prefix.' );
		$lock             = 'iarf_lms_share_links_schema_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked           = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || '' !== (string) ( $wpdb->last_error ?? '' ) ) WP_CLI::error( 'Share links schema migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$result = IARF_LMS_Share_Link_Schema::install();
			if ( is_wp_error( $result ) ) throw new RuntimeException( $result->get_error_message() );
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( null !== $failure ) WP_CLI::error( $failure );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Share links schema did not verify after apply.' );
		WP_CLI::success( 'Share links schema version ' . IARF_LMS_Share_Link_Schema::VERSION . ' applied and verified.' );
	}

	/**
	 * Strictly read-only audit.
	 *
	 * @return array<string,mixed>
	 */
	public function audit() {
		$option    = get_option( IARF_LMS_Share_Link_Schema::OPTION, null );
		$present   = IARF_LMS_Share_Link_Schema::table_exists();
		$blockers  = array();
		$table_ok  = false;
		if ( $present ) {
			$verified = IARF_LMS_Share_Link_Schema::verify();
			if ( is_wp_error( $verified ) ) {
				$blockers[] = $verified->get_error_message();
			} else {
				$table_ok = true;
			}
		}
		if ( null !== $option && IARF_LMS_Share_Link_Schema::VERSION !== (string) $option ) {
			$blockers[] = 'Unsupported share links schema version option';
		}
		return array(
			'schema_version' => IARF_LMS_Share_Link_Schema::VERSION,
			'version_option' => $option,
			'table'          => IARF_LMS_Share_Link_Schema::table(),
			'table_present'  => $present,
			'table_verified' => $table_ok,
			'would_create'   => ! $present,
			'blockers'       => $blockers,
			'verified'       => $present && $table_ok && array() === $blockers
				&& IARF_LMS_Share_Link_Schema::VERSION === (string) $option,
		);
	}

	/**
	 * @param array<string,mixed> $report Audit report.
	 */
	private function print_report( $report ) {
		WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-lms share-links-schema', 'IARF_LMS_Share_Link_Schema_Command' );
}
