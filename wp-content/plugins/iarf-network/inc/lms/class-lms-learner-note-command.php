<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The grader's note column on `iarf_lms_assessment_attempts`.
 *
 * wp iarf-lms learner-note-schema preflight
 * wp iarf-lms learner-note-schema apply --yes
 * wp iarf-lms learner-note-schema verify
 *
 * A site whose LMS schema is at 1.14.0 or newer cannot run the broad
 * migration any more, so this additive column has its own narrow command,
 * as the session header layout has. A fresh installation gets the column
 * from the installer schema.
 *
 * Only this command adds the column to an existing site, with an explicit
 * ALTER TABLE. Reads never do DDL, apply requires --yes, and an existing
 * column of another shape is refused. An interrupted apply is safe to
 * repeat. No attempt, response or grade is changed.
 */
final class IARF_LMS_Learner_Note_Command {
	/** Mirrors the installer's scope marker. */
	const VERSION        = '1.14.10';
	const VERSION_OPTION = 'iarf_lms_learner_note_schema_version';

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
		WP_CLI::success( 'Learner note preflight complete. No data was changed.' );
	}

	/**
	 * Check the attempts table, the column and the version option.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Learner note verification failed. Check the attempts table, the learner_note column, the version option and blockers in the report.' );
		WP_CLI::success( 'Learner note schema verified. No data was changed.' );
	}

	/**
	 * Add the missing column and record the schema version.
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
		$added = $this->install();
		if ( is_wp_error( $added ) ) WP_CLI::error( $added->get_error_message() );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Learner note schema did not verify after apply.' );
		WP_CLI::success( 'Learner note schema version ' . self::VERSION . ' applied and verified.' );
	}

	/**
	 * Add the missing column and record the schema version. The command and the Network's own upgrade both end here.
	 *
	 * @return true|WP_Error
	 */
	public function install() {
		global $wpdb;
		$prefix = (string) $wpdb->prefix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) return new WP_Error( 'learner_note_prefix_invalid', 'Invalid LMS table prefix.' );
		$lock             = 'iarf_lms_learner_note_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked           = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || self::db_failed() ) return new WP_Error( 'learner_note_busy', 'Learner note migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$before = $this->audit();
			if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
			if ( ! $before['column_present'] ) {
				$table = $prefix . 'iarf_lms_assessment_attempts';
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
				$this->query( "ALTER TABLE `{$table}` ADD COLUMN `learner_note` text DEFAULT NULL AFTER `passed`" );
			}
			$after = $this->audit();
			if ( $after['blockers'] || ! $after['column_ready'] ) {
				throw new RuntimeException( 'The learner_note column did not verify after ALTER TABLE. ' . implode( '; ', $after['blockers'] ) );
			}
			update_option( self::VERSION_OPTION, self::VERSION, true );
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return null === $failure ? true : new WP_Error( 'learner_note_failed', $failure . ' The added column may remain; correct the cause and retry.' );
	}

	/**
	 * Strictly read-only audit.
	 *
	 * @return array
	 */
	public function audit() {
		global $wpdb;
		$table  = (string) $wpdb->prefix . 'iarf_lms_assessment_attempts';
		$report = array(
			'schema_version'   => self::VERSION,
			'version_option'   => get_option( self::VERSION_OPTION, null ),
			'table'            => $table,
			'table_present'    => false,
			'column'           => null,
			'column_present'   => false,
			'column_ready'     => false,
			'would_add'        => false,
			'blockers'         => array(),
			'verified'         => false,
		);
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $wpdb->prefix ) ) {
			$report['blockers'][] = 'Invalid LMS table prefix';
			return $report;
		}
		$wpdb->last_error = '';
		$exists           = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( self::db_failed() || $exists !== $table ) {
			$report['blockers'][] = 'Missing or unreadable LMS base table ' . $table;
			return $report;
		}
		$report['table_present'] = true;

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
		$rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		if ( self::db_failed() || ! is_array( $rows ) ) {
			$report['blockers'][] = 'Unreadable columns for ' . $table;
		} else {
			foreach ( $rows as $row ) {
				$row = (array) $row;
				if ( 'learner_note' !== (string) ( $row['Field'] ?? '' ) ) continue;
				$report['column_present'] = true;
				$report['column']         = $row;
				$type                     = strtolower( trim( (string) ( $row['Type'] ?? '' ) ) );
				$report['column_ready']   = 'text' === $type
					&& 'YES' === (string) ( $row['Null'] ?? '' )
					&& null === ( $row['Default'] ?? null )
					&& '' === (string) ( $row['Extra'] ?? '' );
				if ( ! $report['column_ready'] ) {
					$report['blockers'][] = $table . '.learner_note is ' . $type
						. ' (' . (string) ( $row['Null'] ?? '' ) . ', default ' . var_export( $row['Default'] ?? null, true ) . '), expected text DEFAULT NULL';
				}
				break;
			}
		}
		$report['would_add'] = $report['table_present'] && ! $report['column_present'];
		if ( null !== $report['version_option'] && self::VERSION !== $report['version_option'] ) {
			$report['blockers'][] = 'Unsupported learner note schema version option';
		}
		$report['verified'] = $report['table_present'] && $report['column_ready'] && ! $report['blockers']
			&& self::VERSION === $report['version_option'];
		return $report;
	}

	/**
	 * Whether the last $wpdb call reported an error (callers clear it first).
	 *
	 * @phpstan-impure Reads $wpdb state that every query changes.
	 *
	 * @return bool
	 */
	private static function db_failed() {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * @param string $sql Fixed DDL.
	 * @return mixed
	 */
	private function query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed DDL with a validated prefix.
		$result = $wpdb->query( $sql );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only plain text database diagnostic.
		if ( false === $result || self::db_failed() ) throw new RuntimeException( 'Learner note database operation failed: ' . $wpdb->last_error );
		return $result;
	}

	/**
	 * @param array $report Audit report.
	 */
	private function print_report( $report ) {
		WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-lms learner-note-schema', 'IARF_LMS_Learner_Note_Command' );
}
