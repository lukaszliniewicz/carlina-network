<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Translation-access schema step (migration scope 1.14.6 in the LMS DB
 * installer, which owns both tables):
 *
 *   wp iarf-lms translation-access preflight
 *   wp iarf-lms translation-access apply --yes
 *   wp iarf-lms translation-access verify
 *
 * Adds `recipient_user_id` and `access_until` to the translation invitations
 * table and `reviewed_via` to the localizations table. Existing rows keep
 * NULLs: an invitation without a recipient is an open link with no end date,
 * and a localization without reviewed_via is read by the legacy rule (a
 * person's approval only when a reviewer is set and provenance is manual).
 * Nothing here rewrites existing rows.
 */
class IARF_LMS_Translation_Access_Command {
	/** Schema version written by apply. Mirrors the installer's scope marker. */
	const VERSION = '1.14.6';
	const VERSION_OPTION = 'iarf_lms_translation_access_schema_version';

	/** suffix => column => [type, nullable] */
	const COLUMNS = array(
		'iarf_lms_translation_invites' => array(
			'recipient_user_id' => array( 'bigint(20)', 'YES' ),
			'access_until'      => array( 'datetime', 'YES' ),
		),
		'iarf_lms_localizations' => array(
			'reviewed_via' => array( 'varchar(20)', 'YES' ),
		),
	);

	/** suffix => column => ALTER fragment (without ADD COLUMN). */
	const ALTERS = array(
		'iarf_lms_translation_invites' => array(
			'recipient_user_id' => '`recipient_user_id` bigint(20) DEFAULT NULL',
			'access_until'      => '`access_until` datetime DEFAULT NULL',
		),
		'iarf_lms_localizations' => array(
			'reviewed_via' => '`reviewed_via` varchar(20) DEFAULT NULL',
		),
	);

	public function preflight( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( $report['blockers'] ) WP_CLI::error( implode( '; ', $report['blockers'] ) );
		WP_CLI::success( 'Translation-access preflight complete. No data was changed.' );
	}

	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Translation-access verification failed. Check the columns, the version option and blockers in the report.' );
		WP_CLI::success( 'Translation-access schema verified. No data was changed.' );
	}

	/**
	 * Add the missing columns and record the schema version.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Required explicit mutation authorization.
	 */
	public function apply( $args, $assoc_args ) {
		unset( $args );
		if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Explicit --yes is required.' );
		global $wpdb;
		$prefix = (string) $wpdb->prefix;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) WP_CLI::error( 'Invalid LMS table prefix.' );
		$lock             = 'iarf_lms_translation_access_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked           = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || '' !== (string) ( $wpdb->last_error ?? '' ) ) WP_CLI::error( 'Translation-access migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$before = $this->audit();
			if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
			foreach ( self::ALTERS as $suffix => $columns ) {
				$table = $prefix . $suffix;
				foreach ( $columns as $column => $fragment ) {
					if ( empty( $before['columns'][ $suffix . '.' . $column ]['present'] ) ) {
						$this->query( "ALTER TABLE `{$table}` ADD COLUMN {$fragment}" );
					}
				}
			}
			if ( class_exists( 'IARF_LMS_DB_Installer' ) ) IARF_LMS_DB_Installer::reset_translation_access_cache();
			$after = $this->audit();
			if ( $after['blockers'] || ! $after['columns_ready'] ) {
				throw new RuntimeException( 'Translation-access columns did not verify after ALTER TABLE. ' . implode( '; ', $after['blockers'] ) );
			}
			update_option( self::VERSION_OPTION, self::VERSION, false );
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( null !== $failure ) WP_CLI::error( $failure . ' Added columns may remain; correct the cause and retry.' );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Translation-access schema did not verify after apply.' );
		WP_CLI::success( 'Translation-access schema version ' . self::VERSION . ' applied and verified.' );
	}

	/**
	 * Read-only report: column presence and shape, the version option, and
	 * the count of old open-link invitations (no recipient) a manager may
	 * wish to revoke. Missing columns are would_alter, not blockers.
	 *
	 * @return array<string,mixed>
	 */
	public function audit() {
		global $wpdb;
		$prefix   = (string) ( $wpdb->prefix ?? '' );
		$columns  = array();
		$blockers = array();
		$would_alter = array();
		$columns_ready = true;
		foreach ( self::COLUMNS as $suffix => $required ) {
			$table = $prefix . $suffix;
			$present_table = $this->table_present( $table );
			if ( ! $present_table ) {
				$blockers[] = $table . ' is missing';
				$columns_ready = false;
				foreach ( $required as $column => $shape ) $columns[ $suffix . '.' . $column ] = array( 'present' => false, 'table_present' => false );
				continue;
			}
			$rows = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				$blockers[] = $table . ' columns could not be read';
				$wpdb->last_error = '';
				$columns_ready = false;
				continue;
			}
			$by_field = array();
			foreach ( $rows as $row ) {
				$row = (array) $row;
				if ( isset( $row['Field'] ) ) $by_field[(string) $row['Field']] = $row;
			}
			foreach ( $required as $column => [ $type, $nullable ] ) {
				$key = $suffix . '.' . $column;
				$row = $by_field[ $column ] ?? null;
				$present = null !== $row;
				$columns[ $key ] = array( 'present' => $present, 'table_present' => true );
				if ( ! $present ) {
					$would_alter[] = $key;
					$columns_ready = false;
					continue;
				}
				$actual_type = strtolower( (string) ( $row['Type'] ?? '' ) );
				$type_ok = 'bigint(20)' === $type ? (bool) preg_match( '/^bigint(?:\(20\))?$/', $actual_type ) : $actual_type === $type;
				if ( ! $type_ok
					|| 'YES' !== strtoupper( (string) ( $row['Null'] ?? '' ) )
					|| null !== ( $row['Default'] ?? null ) ) {
					$blockers[] = $key . ' is ' . (string) ( $row['Type'] ?? '' ) . ' (Null ' . (string) ( $row['Null'] ?? '' ) . '), expected ' . $type . ' ' . $nullable;
					$columns_ready = false;
				}
			}
		}
		$option = get_option( self::VERSION_OPTION, null );
		if ( null !== $option && self::VERSION !== $option && version_compare( (string) $option, self::VERSION, '>' ) ) {
			$blockers[] = 'Unsupported translation-access schema version option';
		}
		$open_link_invites = null;
		$invites = $prefix . 'iarf_lms_translation_invites';
		if ( $this->table_present( $invites ) && ! empty( $columns['iarf_lms_translation_invites.recipient_user_id']['present'] ) ) {
			$open_link_invites = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$invites}` WHERE recipient_user_id IS NULL AND revoked_at IS NULL AND ( ( status = 'pending' AND expires_at > UTC_TIMESTAMP() ) OR status = 'claimed' )" );
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				$open_link_invites = null;
				$wpdb->last_error = '';
			}
		}
		$verified = $columns_ready && ! $blockers && self::VERSION === $option;
		return array(
			'version'              => self::VERSION,
			'version_option'       => $option,
			'columns'              => $columns,
			'columns_ready'        => $columns_ready,
			'would_alter'          => $would_alter,
			'open_link_invites'    => $open_link_invites,
			'blockers'             => $blockers,
			'verified'             => $verified,
		);
	}

	private function table_present( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		return $found === $table && '' === (string) ( $wpdb->last_error ?? '' );
	}

	private function query( $sql ) {
		global $wpdb;
		$wpdb->last_error = '';
		$result = $wpdb->query( $sql );
		if ( false === $result || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'DDL failed: ' . (string) ( $wpdb->last_error ?: $sql ) );
		}
	}

	private function print_report( $report ) {
		WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-lms translation-access', 'IARF_LMS_Translation_Access_Command' );
}
