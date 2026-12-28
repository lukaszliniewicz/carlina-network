<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-hour-before-reminder-schema.php';

/**
 * The per-course hour-before reminder column on `iarf_lms_courses`.
 *
 * wp iarf-lms reminder-schema preflight
 * wp iarf-lms reminder-schema apply --yes
 * wp iarf-lms reminder-schema verify
 *
 * A new narrow command rather than a new course-structure version: that
 * command owns only its six tables and its own version option, and this
 * column is an unrelated additive scope, like the recording-plan and
 * authoring-schema scopes before it. It carries its own version option
 * and never calls the broad migration or the fresh-install entry point;
 * fresh installs get the column from the installer schema and this
 * command only stamps the version option there.
 *
 * Only this command adds the column, with explicit ALTER TABLE (never
 * dbDelta on a web request). Reads never do DDL, apply requires --yes,
 * and a conflicting existing column fails closed. DDL is
 * nontransactional; an interrupted apply is safe to retry. No course,
 * revision, snapshot or notification is touched.
 */
final class IARF_LMS_Hour_Before_Reminder_Command {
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
		WP_CLI::success( 'Hour-before reminder preflight complete. No data was changed.' );
	}

	/**
	 * Check the courses table, the column and the version option.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Hour-before reminder verification failed. Check the courses table, the hour_before_reminder column, the version option and blockers in the report.' );
		WP_CLI::success( 'Hour-before reminder schema verified. No data was changed.' );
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
		global $wpdb;
		$prefix = (string) $wpdb->prefix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) WP_CLI::error( 'Invalid LMS table prefix.' );
		$lock             = 'iarf_lms_hour_before_reminder_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked           = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || self::db_failed() ) WP_CLI::error( 'Hour-before reminder migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$before = $this->audit();
			if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
			if ( ! $before['column_present'] ) {
				$table = $prefix . 'iarf_lms_courses';
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
				$this->query( "ALTER TABLE `{$table}` ADD COLUMN `hour_before_reminder` tinyint(1) DEFAULT 0 AFTER `enable_reminders`" );
			}
			IARF_LMS_Hour_Before_Reminder_Schema::reset_cache();
			$after = $this->audit();
			if ( $after['blockers'] || ! $after['column_ready'] ) {
				throw new RuntimeException( 'The hour_before_reminder column did not verify after ALTER TABLE. ' . implode( '; ', $after['blockers'] ) );
			}
			update_option( IARF_LMS_Hour_Before_Reminder_Schema::VERSION_OPTION, IARF_LMS_Hour_Before_Reminder_Schema::VERSION, false );
			IARF_LMS_Hour_Before_Reminder_Schema::reset_cache();
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( null !== $failure ) WP_CLI::error( $failure . ' The added column may remain; correct the cause and retry.' );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Hour-before reminder schema did not verify after apply.' );
		WP_CLI::success( 'Hour-before reminder schema version ' . IARF_LMS_Hour_Before_Reminder_Schema::VERSION . ' applied and verified.' );
	}

	/**
	 * Strictly read-only audit.
	 *
	 * @return array
	 */
	public function audit() {
		global $wpdb;
		$table  = (string) $wpdb->prefix . 'iarf_lms_courses';
		$report = array(
			'schema_version'   => IARF_LMS_Hour_Before_Reminder_Schema::VERSION,
			'version_option'   => get_option( IARF_LMS_Hour_Before_Reminder_Schema::VERSION_OPTION, null ),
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
				if ( 'hour_before_reminder' !== (string) ( $row['Field'] ?? '' ) ) continue;
				$report['column_present'] = true;
				$report['column']         = $row;
				$type                     = self::normalise_type( (string) ( $row['Type'] ?? '' ) );
				$report['column_ready']   = 'tinyint' === $type
					&& 'YES' === (string) ( $row['Null'] ?? '' )
					&& '0' === (string) ( $row['Default'] ?? '' )
					&& '' === (string) ( $row['Extra'] ?? '' );
				if ( ! $report['column_ready'] ) {
					$report['blockers'][] = $table . '.hour_before_reminder is ' . $type
						. ' (' . (string) ( $row['Null'] ?? '' ) . ', default ' . var_export( $row['Default'] ?? null, true ) . '), expected tinyint(1) DEFAULT 0';
				}
				break;
			}
		}
		$report['would_add'] = $report['table_present'] && ! $report['column_present'];
		if ( null !== $report['version_option'] && ! in_array( $report['version_option'], array( 1, '1' ), true ) ) {
			$report['blockers'][] = 'Unsupported hour-before reminder schema version option';
		}
		$report['verified'] = $report['table_present'] && $report['column_ready'] && ! $report['blockers']
			&& IARF_LMS_Hour_Before_Reminder_Schema::VERSION === (int) $report['version_option'];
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
	 * Drop the integer display width ("tinyint(1)" reads as "tinyint").
	 *
	 * @param string $type Column type.
	 * @return string
	 */
	public static function normalise_type( $type ) {
		return strtolower( trim( (string) preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/i', '$1', trim( $type ) ) ) );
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
		if ( false === $result || self::db_failed() ) throw new RuntimeException( 'Hour-before reminder database operation failed: ' . $wpdb->last_error );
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
	WP_CLI::add_command( 'iarf-lms reminder-schema', 'IARF_LMS_Hour_Before_Reminder_Command' );
}
