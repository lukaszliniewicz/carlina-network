<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/class-session-header-layout-schema.php';

/**
 * The per-session header layout column on `iarf_lms_syllabus`.
 *
 * wp iarf-lms session-layout-schema preflight
 * wp iarf-lms session-layout-schema apply --yes
 * wp iarf-lms session-layout-schema verify
 *
 * A new narrow command rather than a new authoring-schema version:
 * that command owns only its pinned session-cover scope and its own
 * markers, and this column is an unrelated additive scope, like the
 * hour-before reminder column before it. It carries its own version
 * option and never calls the broad migration or the fresh-install
 * entry point; fresh installs get the column from the installer
 * schema and this command only stamps the version option there. The
 * authoring-schema audit checks only its own columns, so it passes
 * with or without this column present.
 *
 * Only this command adds the column, with explicit ALTER TABLE (never
 * dbDelta on a web request). Reads never do DDL, apply requires --yes,
 * and a conflicting existing column fails closed. DDL is
 * nontransactional; an interrupted apply is safe to retry. No course,
 * syllabus row, revision, snapshot or notification is touched.
 */
final class IARF_LMS_Session_Layout_Command {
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
		WP_CLI::success( 'Session header layout preflight complete. No data was changed.' );
	}

	/**
	 * Check the syllabus table, the column and the version option.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Session header layout verification failed. Check the syllabus table, the header_layout column, the version option and blockers in the report.' );
		WP_CLI::success( 'Session header layout schema verified. No data was changed.' );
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
		$lock             = 'iarf_lms_session_header_layout_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked           = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || self::db_failed() ) WP_CLI::error( 'Session header layout migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$before = $this->audit();
			if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
			if ( ! $before['column_present'] ) {
				$table = $prefix . 'iarf_lms_syllabus';
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
				$this->query( "ALTER TABLE `{$table}` ADD COLUMN `header_layout` varchar(20) DEFAULT NULL AFTER `image_fit`" );
			}
			IARF_LMS_Session_Header_Layout_Schema::reset_cache();
			$after = $this->audit();
			if ( $after['blockers'] || ! $after['column_ready'] ) {
				throw new RuntimeException( 'The header_layout column did not verify after ALTER TABLE. ' . implode( '; ', $after['blockers'] ) );
			}
			update_option( IARF_LMS_Session_Header_Layout_Schema::VERSION_OPTION, IARF_LMS_Session_Header_Layout_Schema::VERSION, false );
			IARF_LMS_Session_Header_Layout_Schema::reset_cache();
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( null !== $failure ) WP_CLI::error( $failure . ' The added column may remain; correct the cause and retry.' );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Session header layout schema did not verify after apply.' );
		WP_CLI::success( 'Session header layout schema version ' . IARF_LMS_Session_Header_Layout_Schema::VERSION . ' applied and verified.' );
	}

	/**
	 * Strictly read-only audit.
	 *
	 * @return array
	 */
	public function audit() {
		global $wpdb;
		$table  = (string) $wpdb->prefix . 'iarf_lms_syllabus';
		$report = array(
			'schema_version'   => IARF_LMS_Session_Header_Layout_Schema::VERSION,
			'version_option'   => get_option( IARF_LMS_Session_Header_Layout_Schema::VERSION_OPTION, null ),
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
				if ( 'header_layout' !== (string) ( $row['Field'] ?? '' ) ) continue;
				$report['column_present'] = true;
				$report['column']         = $row;
				$type                     = self::normalise_type( (string) ( $row['Type'] ?? '' ) );
				$report['column_ready']   = 'varchar(20)' === $type
					&& 'YES' === (string) ( $row['Null'] ?? '' )
					&& null === ( $row['Default'] ?? null )
					&& '' === (string) ( $row['Extra'] ?? '' );
				if ( ! $report['column_ready'] ) {
					$report['blockers'][] = $table . '.header_layout is ' . $type
						. ' (' . (string) ( $row['Null'] ?? '' ) . ', default ' . var_export( $row['Default'] ?? null, true ) . '), expected varchar(20) DEFAULT NULL';
				}
				break;
			}
		}
		$report['would_add'] = $report['table_present'] && ! $report['column_present'];
		if ( null !== $report['version_option'] && ! in_array( $report['version_option'], array( 1, '1' ), true ) ) {
			$report['blockers'][] = 'Unsupported session header layout schema version option';
		}
		$report['verified'] = $report['table_present'] && $report['column_ready'] && ! $report['blockers']
			&& IARF_LMS_Session_Header_Layout_Schema::VERSION === (int) $report['version_option'];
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
		if ( false === $result || self::db_failed() ) throw new RuntimeException( 'Session header layout database operation failed: ' . $wpdb->last_error );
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
	WP_CLI::add_command( 'iarf-lms session-layout-schema', 'IARF_LMS_Session_Layout_Command' );
}
