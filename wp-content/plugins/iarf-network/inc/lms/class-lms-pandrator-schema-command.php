<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pandrator schema step (migration scopes 1.14.7, 1.14.8 and 1.14.9 in
 * the LMS DB installer, which owns all seven tables):
 *
 *   wp iarf-lms pandrator-schema preflight
 *   wp iarf-lms pandrator-schema apply --yes
 *   wp iarf-lms pandrator-schema verify
 *
 * Apply runs only the three Pandrator ensure steps (create any missing
 * tables from the installer's shared DDL, then verify), stamps each
 * scope marker only after its step verifies, and never runs the whole
 * controlled upgrade. It never touches
 * `iarf_lms_localization_migration_pending` (TR-63a1 fix 8): these tables
 * are additive and the connection is off by default.
 */
class IARF_LMS_Pandrator_Schema_Command {
	/** Mirrors the installer's bindings scope marker. */
	const BINDINGS_VERSION = '1.14.7';
	const BINDINGS_OPTION = 'iarf_lms_pandrator_bindings_schema_version';

	/** Mirrors the installer's subtitle review scope marker. */
	const REVIEW_VERSION = '1.14.8';
	const REVIEW_OPTION = 'iarf_lms_pandrator_review_schema_version';

	/** Mirrors the installer's subtitle import scope marker. */
	const IMPORTS_VERSION = '1.14.9';
	const IMPORTS_OPTION = 'iarf_lms_pandrator_import_schema_version';

	/** Suffix => expected columns and keys, mirroring the installer's ensure steps. */
	const TABLES = array(
		'iarf_lms_pandrator_bindings' => array(
			'scope' => 'bindings',
			'columns' => array( 'id', 'course_id', 'entity_type', 'entity_id', 'timeline_group', 'source_track_id', 'source_hash', 'main_track_id', 'main_source_id', 'main_library_version_id', 'main_source_hash', 'pandrator_project_id', 'translation_project_id', 'translation_project_revision', 'source_content_hash', 'bound_by', 'created_at', 'updated_at' ),
			'keys' => array( 'binding_identity' ),
		),
		'iarf_lms_pandrator_binding_languages' => array(
			'scope' => 'bindings',
			'columns' => array( 'id', 'binding_id', 'language_code', 'pandrator_target_language', 'branch_id', 'branch_session_id', 'last_import_json', 'created_at', 'updated_at' ),
			'keys' => array( 'binding_language', 'branch' ),
		),
		'iarf_lms_pandrator_items' => array(
			'scope' => 'review',
			'columns' => array( 'id', 'binding_id', 'language_code', 'network_language', 'branch_id', 'source_track_id', 'course_id', 'entity_type', 'entity_id', 'timeline_group', 'session_id', 'source_title', 'course_title', 'session_title', 'live_mode', 'live_version_id', 'live_artifact_id', 'live_revision_id', 'live_pandrator_revision', 'live_content_hash', 'withdrawn_artifact_id', 'branch_trashed', 'source_repinned', 'source_hash', 'source_changed_flag', 'working_json', 'revision', 'created_at', 'updated_at' ),
			'keys' => array( 'item_identity', 'branch' ),
		),
		'iarf_lms_pandrator_passage_cache' => array(
			'scope' => 'review',
			'columns' => array( 'id', 'item_id', 'branch_id', 'head_artifact_id', 'head_revision_id', 'head_revision', 'head_content_hash', 'head_composition_hash', 'head_created_at', 'head_attribution_json', 'source_artifact_id', 'source_content_hash', 'passages_json', 'read_at', 'created_at', 'updated_at' ),
			'keys' => array( 'item_cache' ),
		),
		'iarf_lms_pandrator_versions' => array(
			'scope' => 'review',
			'columns' => array( 'id', 'item_id', 'binding_id', 'language_code', 'branch_id', 'source_track_id', 'mode', 'written_by', 'accepted_by', 'accepted_at', 'accepted_via', 'published_by', 'worker', 'machine_check_json', 'source_hash', 'head_artifact_id', 'head_revision_id', 'pandrator_revision', 'passages_json', 'english_hashes_json', 'attribution_json', 'published_at', 'replaced_at', 'created_at', 'updated_at' ),
			'keys' => array( 'item_history' ),
		),
		'iarf_lms_pandrator_outbox' => array(
			'scope' => 'review',
			'columns' => array( 'id', 'item_id', 'binding_id', 'language_code', 'branch_id', 'item_ref', 'entry_kind', 'intent', 'idempotency_key', 'state', 'attempts', 'next_attempt_at', 'last_error_code', 'base_head_artifact_id', 'base_head_revision', 'body_json', 'meta_json', 'request_hash', 'actor_user_id', 'written_by', 'accepted_by', 'accepted_via', 'written_as', 'via', 'worker', 'note', 'source_hash', 'revision_before', 'mode', 'check_json', 'result_json', 'error_json', 'sent_at', 'finished_at', 'created_at', 'updated_at' ),
			'keys' => array( 'idempotency_key', 'branch_order' ),
		),
		'iarf_lms_pandrator_imports' => array(
			'scope' => 'imports',
			'columns' => array( 'id', 'binding_id', 'item_id', 'language_code', 'branch_id', 'translation_project_id', 'expected_head_artifact_id', 'expected_head_revision', 'origin', 'outbox_entry_id', 'actor_user_id', 'state', 'attempts', 'next_attempt_at', 'error_code', 'last_error_code', 'error_json', 'preview_key', 'execute_key', 'operation_id', 'preview_digest', 'artifact_id', 'artifact_sha256', 'source_translation_revision', 'library_version_id', 'library_hash', 'track_id', 'content_revision', 'result_json', 'imported_at', 'created_at', 'updated_at' ),
			'keys' => array( 'binding_branch_head' ),
		),
	);

	public function preflight( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( $report['blockers'] ) WP_CLI::error( implode( '; ', $report['blockers'] ) );
		WP_CLI::success( 'Pandrator schema preflight complete. No data was changed.' );
	}

	public function verify( $args, $assoc_args ) {
		unset( $args, $assoc_args );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Pandrator schema verification failed. Check the tables, keys, markers and blockers in the report.' );
		WP_CLI::success( 'Pandrator schema verified. No data was changed.' );
	}

	/**
	 * Create any missing Pandrator tables through the installer's ensure
	 * steps and stamp each scope marker after its step verifies.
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
		$lock = 'iarf_lms_pandrator_schema_' . substr( hash( 'sha256', $prefix ), 0, 32 );
		$wpdb->last_error = '';
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '1' !== (string) $locked || '' !== (string) ( $wpdb->last_error ?? '' ) ) WP_CLI::error( 'Pandrator schema migration lock is unavailable; retry later.' );
		$failure = null;
		try {
			$before = $this->audit();
			if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
			$bindings = IARF_LMS_DB_Installer::ensure_pandrator_bindings_schema();
			if ( is_wp_error( $bindings ) ) throw new RuntimeException( $bindings->get_error_message() );
			update_option( self::BINDINGS_OPTION, self::BINDINGS_VERSION, false );
			$review = IARF_LMS_DB_Installer::ensure_pandrator_review_schema();
			if ( is_wp_error( $review ) ) throw new RuntimeException( $review->get_error_message() );
			update_option( self::REVIEW_OPTION, self::REVIEW_VERSION, false );
			$imports = IARF_LMS_DB_Installer::ensure_pandrator_import_schema();
			if ( is_wp_error( $imports ) ) throw new RuntimeException( $imports->get_error_message() );
			update_option( self::IMPORTS_OPTION, self::IMPORTS_VERSION, false );
		} catch ( Throwable $error ) {
			$failure = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( null !== $failure ) WP_CLI::error( $failure . ' Created tables may remain; correct the cause and retry.' );
		$report = $this->audit();
		$this->print_report( $report );
		if ( ! $report['verified'] ) WP_CLI::error( 'Pandrator schema did not verify after apply.' );
		WP_CLI::success( 'Pandrator schema bindings ' . self::BINDINGS_VERSION . ', review ' . self::REVIEW_VERSION . ' and imports ' . self::IMPORTS_VERSION . ' applied and verified.' );
	}

	/**
	 * Read-only report: each of the seven tables with its columns and keys,
	 * all three scope markers, and any blockers. Missing tables are
	 * would_alter, not blockers.
	 *
	 * @return array<string,mixed>
	 */
	public function audit() {
		global $wpdb;
		$prefix = (string) ( $wpdb->prefix ?? '' );
		$tables = array();
		$blockers = array();
		$would_alter = array();
		foreach ( self::TABLES as $suffix => $shape ) {
			$table = $prefix . $suffix;
			if ( ! $this->table_present( $table ) ) {
				$tables[ $suffix ] = array(
					'present' => false,
					'columns_ready' => false,
					'keys_ready' => false,
					'missing_columns' => $shape['columns'],
					'missing_keys' => $shape['keys'],
				);
				$would_alter[] = $suffix;
				continue;
			}
			$missing_columns = array_values( array_diff( $shape['columns'], $this->column_names( $table ) ) );
			$missing_keys = array_values( array_diff( $shape['keys'], $this->key_names( $table ) ) );
			$ready = [] === $missing_columns && [] === $missing_keys;
			$tables[ $suffix ] = array(
				'present' => true,
				'columns_ready' => [] === $missing_columns,
				'keys_ready' => [] === $missing_keys,
				'missing_columns' => $missing_columns,
				'missing_keys' => $missing_keys,
			);
			if ( ! $ready ) {
				$blockers[] = $suffix . ' is incomplete: missing columns ' . implode( ',', $missing_columns ) . ', missing keys ' . implode( ',', $missing_keys );
			}
		}
		$markers = array(
			'bindings' => get_option( self::BINDINGS_OPTION, null ),
			'review' => get_option( self::REVIEW_OPTION, null ),
			'imports' => get_option( self::IMPORTS_OPTION, null ),
		);
		if ( null !== $markers['bindings'] && version_compare( (string) $markers['bindings'], self::BINDINGS_VERSION, '>' ) ) {
			$blockers[] = 'Unsupported Pandrator bindings schema version option';
		}
		if ( null !== $markers['review'] && version_compare( (string) $markers['review'], self::REVIEW_VERSION, '>' ) ) {
			$blockers[] = 'Unsupported Pandrator review schema version option';
		}
		if ( null !== $markers['imports'] && version_compare( (string) $markers['imports'], self::IMPORTS_VERSION, '>' ) ) {
			$blockers[] = 'Unsupported Pandrator imports schema version option';
		}
		$verified = [] === $blockers
			&& self::BINDINGS_VERSION === $markers['bindings']
			&& self::REVIEW_VERSION === $markers['review']
			&& self::IMPORTS_VERSION === $markers['imports'];
		foreach ( $tables as $info ) {
			if ( ! $info['present'] || ! $info['columns_ready'] || ! $info['keys_ready'] ) $verified = false;
		}
		return array(
			'tables' => $tables,
			'markers' => $markers,
			'would_alter' => $would_alter,
			'blockers' => $blockers,
			'verified' => $verified,
		);
	}

	private function table_present( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		return $found === $table && '' === (string) ( $wpdb->last_error ?? '' );
	}

	private function column_names( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$rows = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		$names = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( isset( $row['Field'] ) ) $names[] = (string) $row['Field'];
		}
		return $names;
	}

	private function key_names( $table ) {
		global $wpdb;
		$wpdb->last_error = '';
		$rows = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		$names = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( isset( $row['Key_name'] ) ) $names[] = (string) $row['Key_name'];
		}
		return array_values( array_unique( $names ) );
	}

	private function print_report( $report ) {
		WP_CLI::line( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'iarf-lms pandrator-schema', 'IARF_LMS_Pandrator_Schema_Command' );
}
