<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../../class-database-transaction-control.php';

/**
 * Owns the checked transaction boundary for one course or source-text write.
 */
final class IARF_LMS_Course_Lifecycle_Transaction {
	/** @var object */
	private $database;
	/** @var IARF_Database_Transaction_Control */
	private $transaction_control;
	private $attempted = false;
	private $owns_attempt = false;
	private $learning_schema_ready = false;
	private $structure_schema_ready = false;
	private $sections_schema_ready = false;
	private $pending_structure_schema_ready = false;
	private $pending_sections_schema_ready = false;

	/**
	 * @param object $database WordPress database connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
		$this->transaction_control = new IARF_Database_Transaction_Control( $database );
	}

	/**
	 * Admit and start one owned course or source-text transaction.
	 *
	 * @param string $operation A fixed course lifecycle or writer operation.
	 * @return true|WP_Error
	 */
	public function start( $operation ) {
		$operations = array(
			'create',
			'reconcile_library_owned_markers',
			'retire_library_owned_youtube_aliases',
			'retire_library_owned_source_container_aliases',
			'request_publication',
			'cancel_publication_request',
			'promotion_preflight',
			'promote_revision',
			'promote_revision_with_library',
			'save_media_track',
			'delete_media_track',
			'delete',
			'update_course',
			'update_course_relationships',
			'sync_course_library_authors',
			'withdraw_publication',
			'update_source_course',
			'update_source_syllabus',
			'update_source_attachment',
			'update_syllabus',
			'mutate_resource',
			'prepare_source_subtitle',
			'finalize_source_subtitle',
			'recover_source_subtitle',
			'mutate_page',
			'mutate_page_translation',
			'mutate_structure',
			'mutate_section_translation',
		);
		if ( ! in_array( $operation, $operations, true ) ) {
			throw new InvalidArgumentException( 'Unsupported course lifecycle operation.' );
		}

		if ( $this->attempted || $this->owns_attempt ) {
			$error = $this->operation_start_error( $operation );
			return new WP_Error( $error['code'], $error['message'], array( 'status' => 503, 'retryable' => false ) );
		}
		$this->attempted = true;

		$idle = $this->require_idle();
		if ( is_wp_error( $idle ) ) {
			return $idle;
		}

		$admitted = $this->admit_tables( $operation );
		if ( null === $admitted ) {
			return new WP_Error(
				'course_transaction_schema_unavailable',
				'Could not verify transactional course storage.',
				array( 'status' => 503, 'retryable' => false )
			);
		}
		$this->learning_schema_ready  = (bool) $admitted;
		$this->structure_schema_ready = $this->pending_structure_schema_ready;
		$this->sections_schema_ready  = $this->pending_sections_schema_ready;

		// From this point onward a failed START may still have opened a transaction.
		$this->owns_attempt = true;
		try {
			$start_result = $this->run_query( 'START TRANSACTION' );
		} catch ( Throwable $error ) {
			$start_result = null;
		}
		$start_ok = is_int( $start_result ) && $start_result >= 0 && $this->has_clean_error( $this->database->last_error ?? null );
		$started_state = $this->transaction_state();
		if ( $start_ok && true === $started_state ) {
			return true;
		}

		// No business write can have happened yet. Prove cleanup independently of
		// the rollback return so an idle connection is safe to retry.
		try {
			$this->run_query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		} catch ( Throwable $error ) {
			// The following state probe decides whether cleanup succeeded.
		}
		$cleanup_state = $this->transaction_state();
		$cleanup_verified = false === $cleanup_state;
		if ( $cleanup_verified ) {
			$this->owns_attempt = false;
		}
		return $this->start_failure_error( $operation, $cleanup_verified );
	}

	/**
	 * Require an idle connection without taking ownership or admitting tables.
	 *
	 * @return true|WP_Error Idle proof or unchanged finite refusal.
	 */
	public function require_idle() {
		$state = $this->transaction_state();
		if ( true === $state ) {
			return new WP_Error(
				'course_transaction_active',
				'Course operations require an idle database connection.',
				array(
					'status'    => 409,
					'retryable' => false,
				)
			);
		}
		if ( false !== $state ) {
			return new WP_Error(
				'course_transaction_state_unknown',
				'Could not verify the database transaction state.',
				array(
					'status'    => 503,
					'retryable' => false,
				)
			);
		}

		return true;
	}

	/**
	 * Commit the owned transaction and prove that the connection is idle.
	 *
	 * @return bool Whether commit and the idle proof both succeeded.
	 */
	public function commit() {
		if ( ! $this->owns_attempt ) return false;

		list( $control_ok, $state ) = $this->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
		if ( $control_ok && false === $state ) {
			$this->owns_attempt = false;
			return true;
		}
		return false;
	}

	/**
	 * Roll back the owned transaction and prove that the connection is idle.
	 *
	 * @return bool Whether rollback and the idle proof both succeeded.
	 */
	public function rollback() {
		if ( ! $this->owns_attempt ) return false;

		list( $control_ok, $state ) = $this->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
		if ( $control_ok && false === $state ) {
			$this->owns_attempt = false;
			return true;
		}
		return false;
	}

	/**
	 * Whether delete admission found the complete optional learning schema.
	 *
	 * @return bool
	 */
	public function learning_schema_ready() {
		return $this->learning_schema_ready;
	}

	/**
	 * Whether admission found both course-structure text tables (InnoDB).
	 *
	 * Meaningful for delete, publication request and baseline backfill, where the
	 * text tables are an optional set and callers skip them when this is false.
	 *
	 * @return bool
	 */
	public function structure_schema_ready() {
		return $this->structure_schema_ready;
	}

	/**
	 * Whether admission found all three section tables (InnoDB).
	 *
	 * Meaningful for delete, publication request and baseline backfill, where the
	 * section tables are an optional set and callers skip them when this is false.
	 *
	 * @return bool
	 */
	public function sections_schema_ready() {
		return $this->sections_schema_ready;
	}

	/**
	 * Return true for active, false for idle, or null when the state is unknown.
	 *
	 * @return bool|null
	 */
	private function transaction_state() {
		return $this->transaction_control->transaction_state();
	}

	/**
	 * Check the complete set of tables that this operation can write.
	 *
	 * @param string $operation Course operation.
	 * @return bool|null Null on failed admission; true/false is the admitted staff-table flag.
	 */
	private function admit_tables( $operation ) {
		$this->pending_structure_schema_ready = false;
		$this->pending_sections_schema_ready  = false;
		// Course-structure text tables: required by mutate_page, an independent
		// optional set for delete, publication request and baseline backfill.
		// They never take part in the staff/learning optional-set check.
		$structure = array( 'iarf_lms_pages', 'iarf_lms_page_versions' );
		$structure_optional = array();
		if ( in_array( $operation, array( 'delete', 'request_publication' ), true ) ) {
			$structure_optional = array_merge( array( 'iarf_lms_page_translations' ), $structure );
		} elseif ( 'mutate_page' === $operation ) {
			// Deleting a text deletes its translations too; absent is a version-1 site.
			$structure_optional = array( 'iarf_lms_page_translations' );
		}
		// Attendance registers are an independent optional pair for deletion.
		$register_optional = array();
		if ( 'delete' === $operation ) {
			$register_optional = array( 'iarf_lms_register_marks', 'iarf_lms_registers' );
		}
		// Section tables: required by their own writers and an independent optional
		// set for delete and publication request. They are never
		// folded into `structure_schema_ready`, which means "the text tables".
		$sections = array( 'iarf_lms_sections', 'iarf_lms_unit_settings', 'iarf_lms_section_translations' );
		$sections_optional = array();
		if ( in_array( $operation, array( 'delete', 'request_publication' ), true ) ) {
			$sections_optional = $sections;
		}
		$base = array(
			'iarf_lms_media_sources',
			'iarf_lms_attachments',
			'iarf_lms_syllabus_contributors',
			'iarf_lms_course_contributors',
			'iarf_lms_enrollment',
			'iarf_lms_localizations',
			'iarf_lms_course_languages',
			'iarf_lms_translation_grants',
			'iarf_lms_translation_invites',
			'iarf_lms_source_subtitle_revisions',
			'iarf_lms_media_tracks',
			'iarf_lms_sync_jobs',
			'iarf_lms_course_revisions',
			'iarf_lms_metrics',
			'iarf_lms_syllabus',
			'iarf_lms_courses',
		);
		$optional = array(
			'iarf_lms_assessment_artifacts',
			'iarf_lms_assessment_rubric_scores',
			'iarf_lms_assessment_responses',
			'iarf_lms_assessment_item_options',
			'iarf_lms_assessment_items',
			'iarf_lms_assessment_revisions',
			'iarf_lms_learning_audit_events',
			'iarf_lms_certificate_awards',
			'iarf_lms_completion_rule_sets',
			'iarf_lms_assessment_attempts',
			'iarf_lms_assessment_placements',
			'iarf_lms_assessments',
			'iarf_lms_course_daily_rollups',
			'iarf_lms_participant_rollups',
			'iarf_lms_learner_media_progress',
			'iarf_lms_learner_item_progress',
			'iarf_lms_learning_events',
			'iarf_lms_learning_profiles',
			'iarf_lms_course_staff',
		);

		if ( 'create' === $operation ) {
			$required = array( 'iarf_lms_courses', 'iarf_lms_course_contributors', 'iarf_lms_enrollment' );
			$names = $required;
		} elseif ( 'delete' === $operation ) {
			$required = $base;
			$names = array_merge( $base, $optional );
		} elseif ( in_array( $operation, array( 'retire_library_owned_youtube_aliases', 'retire_library_owned_source_container_aliases' ), true ) ) {
			$required = array( 'free_library_items', 'free_library_item_versions', 'iarf_lms_courses', 'iarf_lms_syllabus', 'iarf_lms_attachments' );
			if ( 'retire_library_owned_source_container_aliases' === $operation ) {
				$required[] = 'iarf_lms_media_sources';
				$required[] = 'iarf_lms_media_tracks';
			}
			$optional = array();
			$names    = $required;
		} elseif ( 'reconcile_library_owned_markers' === $operation ) {
			$required = array( 'free_library_items', 'iarf_lms_courses', 'iarf_lms_syllabus', 'iarf_lms_attachments' );
			$optional = array();
			$names    = $required;
		} else {
			$writer_footprints = array(
				'promotion_preflight'           => array(
					'iarf_lms_courses',
					'iarf_lms_course_revisions',
				),
				'promote_revision'              => array(
					'iarf_lms_courses',
					'iarf_lms_course_revisions',
					'iarf_lms_sync_jobs',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
					'iarf_lms_localizations',
					'iarf_lms_course_languages',
				),
				'promote_revision_with_library' => array(
					'iarf_lms_courses',
					'iarf_lms_course_revisions',
					'iarf_lms_sync_jobs',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
					'iarf_lms_localizations',
					'iarf_lms_course_languages',
					'free_library_lms_projection_revisions',
					'free_library_items',
					'free_library_item_relations',
					'free_library_item_author_relationships',
					'free_library_item_localizations',
					'free_library_item_versions',
					'free_library_authors',
					'free_library_youtube_caption_bindings',
					'free_library_youtube_caption_sagas',
				),
				'request_publication'           => array( 'iarf_lms_courses', 'iarf_lms_course_revisions', 'iarf_lms_sync_jobs' ),
				'cancel_publication_request'    => array( 'iarf_lms_courses', 'iarf_lms_course_revisions', 'iarf_lms_sync_jobs' ),
				'save_media_track'              => array(
					'iarf_lms_courses',
					'iarf_lms_media_tracks',
					'iarf_lms_media_sources',
					'iarf_lms_localizations',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
				),
				'delete_media_track'            => array(
					'iarf_lms_courses',
					'iarf_lms_media_tracks',
					'iarf_lms_media_sources',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
				),
				'withdraw_publication'          => array(
					'iarf_lms_courses',
					'iarf_lms_course_revisions',
					'iarf_lms_localizations',
					'iarf_lms_course_languages',
				),
				'sync_course_library_authors'   => array(
					'iarf_lms_course_contributors',
					'free_library_items',
					'free_library_authors',
					'free_library_item_author_relationships',
				),
				'finalize_source_subtitle'      => array(
					'iarf_lms_media_sources',
					'iarf_lms_media_tracks',
					'iarf_lms_localizations',
					'iarf_lms_syllabus',
					'iarf_lms_courses',
					'iarf_lms_source_subtitle_revisions',
				),
				'recover_source_subtitle'       => array(
					'iarf_lms_media_sources',
					'iarf_lms_source_subtitle_revisions',
					'free_library_lms_subtitle_revisions',
				),
				'prepare_source_subtitle'       => array(
					'iarf_lms_courses',
					'iarf_lms_media_tracks',
					'iarf_lms_media_sources',
					'iarf_lms_source_subtitle_revisions',
					'free_library_item_versions',
				),
				'update_course'                 => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
				),
				'update_course_relationships'   => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
					'iarf_lms_course_contributors',
					'iarf_lms_enrollment',
				),
				'update_source_course'          => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
				),
				'update_source_syllabus'        => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
					'iarf_lms_syllabus',
				),
				'update_source_attachment'      => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
					'iarf_lms_attachments',
				),
				'update_syllabus'               => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
					'iarf_lms_syllabus_contributors',
					'iarf_lms_media_sources',
				),
				'mutate_page'                   => array(
					'iarf_lms_courses',
					'iarf_lms_syllabus',
					'iarf_lms_pages',
				),
				'mutate_page_translation'       => array(
					'iarf_lms_courses',
					'iarf_lms_pages',
					'iarf_lms_page_translations',
				),
				'mutate_structure'              => array(
					'iarf_lms_courses',
					'iarf_lms_syllabus',
					'iarf_lms_sections',
					'iarf_lms_unit_settings',
					'iarf_lms_section_translations',
				),
				'mutate_section_translation'    => array(
					'iarf_lms_courses',
					'iarf_lms_sections',
					'iarf_lms_section_translations',
				),
				'mutate_resource'               => array(
					'iarf_lms_courses',
					'iarf_lms_localizations',
					'iarf_lms_media_tracks',
					'iarf_lms_course_languages',
					'iarf_lms_syllabus',
					'iarf_lms_attachments',
					'iarf_lms_syllabus_contributors',
					'iarf_lms_media_sources',
					'iarf_request_idempotency',
				),
			);
			$required          = $writer_footprints[ $operation ];
			$optional          = 'save_media_track' === $operation ? array( 'free_library_items', 'free_library_item_versions' ) : array();
			$names             = array_merge( $required, $optional );
		}
		if ( ! isset( $this->database->prefix ) || ! is_string( $this->database->prefix ) ) return null;
		$names = array_merge( $names, $register_optional, $structure_optional, $sections_optional );
		$tables = array_map( function( $suffix ) { return $this->database->prefix . $suffix; }, $names );
		$known_tables = array_fill_keys( $tables, true );
		$required_tables = array_map( function( $suffix ) { return $this->database->prefix . $suffix; }, $required );
		$optional_tables = array_map( function( $suffix ) { return $this->database->prefix . $suffix; }, $optional );

		$sql = 'SELECT TABLE_NAME AS table_name, ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ', ', array_fill( 0, count( $tables ), '%s' ) ) . ')';
		$this->database->last_error = '';
		try {
			$prepared = $this->database->prepare( $sql, $tables );
			if ( ! is_string( $prepared ) || ! $this->has_clean_error( $this->database->last_error ?? null ) ) return null;
			$this->database->last_error = '';
			$rows = $this->database->get_results( $prepared );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $rows ) || ! $this->has_clean_error( $this->database->last_error ?? null ) ) return null;

		$engines = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || ! property_exists( $row, 'table_name' ) || ! property_exists( $row, 'table_engine' ) ) return null;
			$table_name = $row->table_name;
			$table_engine = $row->table_engine;
			if ( ! is_string( $table_name ) || ! is_string( $table_engine ) || ! isset( $known_tables[ $table_name ] ) || array_key_exists( $table_name, $engines ) ) return null;
			$engines[ $table_name ] = strtolower( $table_engine );
		}

		foreach ( $required_tables as $table ) {
			if ( ! array_key_exists( $table, $engines ) || 'innodb' !== $engines[ $table ] ) return null;
		}

		if ( 'save_media_track' === $operation ) {
			foreach ( $optional_tables as $table ) {
				if ( array_key_exists( $table, $engines ) && 'innodb' !== $engines[ $table ] ) {
					return null;
				}
			}
		}

		foreach ( $structure_optional as $suffix ) {
			$table = $this->database->prefix . $suffix;
			if ( array_key_exists( $table, $engines ) && 'innodb' !== $engines[ $table ] ) return null;
		}
		$structure_ready = true;
		foreach ( $structure as $suffix ) {
			$table = $this->database->prefix . $suffix;
			if ( ! array_key_exists( $table, $engines ) || 'innodb' !== $engines[ $table ] ) $structure_ready = false;
		}

		foreach ( $sections_optional as $suffix ) {
			$table = $this->database->prefix . $suffix;
			if ( array_key_exists( $table, $engines ) && 'innodb' !== $engines[ $table ] ) return null;
		}
		foreach ( $register_optional as $suffix ) {
			$table = $this->database->prefix . $suffix;
			if ( array_key_exists( $table, $engines ) && 'innodb' !== $engines[ $table ] ) return null;
		}
		$sections_ready = true;
		foreach ( $sections as $suffix ) {
			$table = $this->database->prefix . $suffix;
			if ( ! array_key_exists( $table, $engines ) || 'innodb' !== $engines[ $table ] ) $sections_ready = false;
		}

		$staff_table = $this->database->prefix . 'iarf_lms_course_staff';
		$staff_present = array_key_exists( $staff_table, $engines );
		if ( $staff_present ) {
			foreach ( $optional_tables as $table ) {
				if ( ! array_key_exists( $table, $engines ) || 'innodb' !== $engines[ $table ] ) return null;
			}
		}

		$this->pending_structure_schema_ready = $structure_ready;
		$this->pending_sections_schema_ready  = $sections_ready;
		return $staff_present;
	}

	/**
	 * Run one owned control and independently observe transaction state.
	 *
	 * @param string $sql Literal transaction control.
	 * @return array{0:bool,1:bool|null}
	 */
	private function run_control_and_observe( $sql ) {
		return $this->transaction_control->run_control_and_observe( $sql );
	}

	/**
	 * Clear the previous diagnostic and issue one transaction control query.
	 *
	 * @phpstan-impure
	 * @param string $sql Transaction statement.
	 * @return mixed Database query result.
	 */
	private function run_query( $sql ) {
		return $this->transaction_control->run_query( $sql );
	}

	/**
	 * @param string $operation Course operation.
	 * @param bool   $cleanup_verified Whether failed START cleanup proved idle.
	 * @return WP_Error
	 */
	private function start_failure_error( $operation, $cleanup_verified ) {
		$error = $this->operation_start_error( $operation );
		$data = array( 'status' => 503, 'retryable' => (bool) $cleanup_verified );
		if ( ! $cleanup_verified ) {
			$data['rollback_failed'] = true;
			$data['reconciliation_required'] = true;
		}
		return new WP_Error( $error['code'], $error['message'], $data );
	}

	/**
	 * Fixed start-error details for the supported operations.
	 *
	 * @param string $operation Supported transaction operation.
	 * @return array{code:string,message:string}
	 */
	private function operation_start_error( $operation ) {
		if ( in_array( $operation, array( 'retire_library_owned_youtube_aliases', 'retire_library_owned_source_container_aliases' ), true ) ) {
			return array(
				'code'    => 'library_youtube_alias_transaction_failed',
				'message' => 'Library YouTube aliases could not be retired.',
			);
		}
		if ( 'reconcile_library_owned_markers' === $operation ) {
			return array(
				'code'    => 'library_marker_transaction_failed',
				'message' => 'Library identity markers could not be reconciled.',
			);
		}
		$errors = array(
			'promotion_preflight'           => array(
				'code'    => 'publication_candidate_preflight_failed',
				'message' => 'Publication candidate could not be checked.',
			),
			'promote_revision'              => array(
				'code'    => 'publication_promotion_failed',
				'message' => 'Publication promotion could not be completed.',
			),
			'promote_revision_with_library' => array(
				'code'    => 'publication_promotion_failed',
				'message' => 'Publication promotion could not be completed.',
			),
			'cancel_publication_request'    => array(
				'code'    => 'publication_cancellation_failed',
				'message' => 'Publication cancellation could not be started.',
			),
			'request_publication'           => array(
				'code'    => 'publication_request_failed',
				'message' => 'Publication request could not be started. Please retry.',
			),
			'save_media_track'              => array(
				'code'    => 'media_track_transaction_failed',
				'message' => 'Could not start the media track transaction.',
			),
			'delete_media_track'            => array(
				'code'    => 'media_track_transaction_failed',
				'message' => 'Could not start the media track transaction.',
			),
			'finalize_source_subtitle'      => array(
				'code'    => 'source_subtitle_finalize_transaction_failed',
				'message' => 'The subtitle was revised but Network reconciliation is pending. Retry with the same file and Idempotency-Key.',
			),
			'recover_source_subtitle'       => array(
				'code'    => 'source_subtitle_recovery_transaction_failed',
				'message' => 'The source subtitle replacement could not be safely recovered. Retry with a fresh Idempotency-Key.',
			),
			'prepare_source_subtitle'       => array(
				'code'    => 'source_subtitle_prepare_transaction_failed',
				'message' => 'The source subtitle replacement could not be prepared.',
			),
			'withdraw_publication'          => array(
				'code'    => 'course_withdrawal_failed',
				'message' => 'Could not start the course withdrawal transaction.',
			),
			'create'                        => array(
				'code'    => 'course_transaction_failed',
				'message' => 'Could not start the course creation transaction.',
			),
			'delete'                        => array(
				'code'    => 'course_transaction_failed',
				'message' => 'Could not start the course deletion transaction.',
			),
			'update_course'                 => array(
				'code'    => 'course_transaction_failed',
				'message' => 'Could not start the course update transaction.',
			),
			'update_course_relationships'   => array(
				'code'    => 'course_transaction_failed',
				'message' => 'Could not start the course update transaction.',
			),
			'sync_course_library_authors'   => array(
				'code'    => 'lms_library_relationship_sync_unavailable',
				'message' => 'Could not start Library relationship synchronization.',
			),
			'update_source_course'          => array(
				'code'    => 'translation_source_transaction_failed',
				'message' => 'Could not start the source-text update transaction.',
			),
			'update_source_syllabus'        => array(
				'code'    => 'translation_source_transaction_failed',
				'message' => 'Could not start the source-text update transaction.',
			),
			'update_source_attachment'      => array(
				'code'    => 'translation_source_transaction_failed',
				'message' => 'Could not start the source-text update transaction.',
			),
			'update_syllabus'               => array(
				'code'    => 'syllabus_transaction_failed',
				'message' => 'Could not start the syllabus update transaction.',
			),
			'mutate_page'                   => array(
				'code'    => 'page_transaction_failed',
				'message' => 'Could not start the course text transaction.',
			),
			'mutate_page_translation'       => array(
				'code'    => 'page_translation_transaction_failed',
				'message' => 'Could not start the course text translation transaction.',
			),
			'mutate_structure'              => array(
				'code'    => 'structure_transaction_failed',
				'message' => 'Could not start the course section transaction.',
			),
			'mutate_section_translation'    => array(
				'code'    => 'structure_translation_transaction_failed',
				'message' => 'Could not start the course section translation transaction.',
			),
			'mutate_resource'              => array(
				'code'    => 'resource_transaction_failed',
				'message' => 'Could not start the course resource transaction.',
			),
		);
		return $errors[ $operation ];
	}

	/**
	 * Whether the most recent operation left an exactly empty wpdb diagnostic.
	 *
	 * @param mixed $last_error The freshly-read diagnostic property.
	 * @return bool
	 */
	private function has_clean_error( $last_error ) {
		return is_string( $last_error ) && '' === $last_error;
	}
}
