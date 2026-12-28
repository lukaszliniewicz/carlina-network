<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-lifecycle-transaction.php';

/**
 * Owns the checked local-row deletion lifecycle for LMS courses.
 *
 * @since 1.0.0
 */
final class IARF_LMS_Course_Deletion_Service {
	/**
	 * Delete a never-published course and its local dependants.
	 *
	 * @param mixed $id Course ID.
	 * @return true|WP_Error
	 */
	public function delete( $id ) {
		global $wpdb;

		$id = (int) $id;

		$job_ids = array();
		$lifecycle_transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );

		// Hard deletion remains limited to clean, never-published drafts. Linked
		// Library resources are detached by removing only their LMS relationship.
		$transaction_started = $lifecycle_transaction->start( 'delete' );
		if ( is_wp_error( $transaction_started ) ) {
			$error_data = $transaction_started->get_error_data();
			if ( ! is_array( $error_data ) ) $error_data = array( 'original_data' => $error_data );
			if ( $id > 0 ) $error_data['course_id'] = $id;
			return new WP_Error( $transaction_started->get_error_code(), $transaction_started->get_error_message(), $error_data );
		}

		try {
			$course = $this->read_row(
				"SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
				array( $id )
			);
			if ( null === $course ) {
				throw new DomainException( 'not_found|Course not found.' );
			}
			$this->require_course_guard_fields( $course );

			$revisions = $this->read_results(
				"SELECT id,revision_state,failure_code FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE course_id = %d FOR UPDATE",
				array( $id )
			);
			$jobs = $this->read_results(
				"SELECT id,job_status FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE course_id = %d FOR UPDATE",
				array( $id )
			);
			$job_ids = array();
			foreach ( $jobs as $job ) {
				$this->require_row_fields( $job, array( 'id', 'job_status' ) );
				$job_ids[] = $this->required_positive_integer( $job->id );
			}
			foreach ( $revisions as $revision ) {
				$this->require_row_fields( $revision, array( 'id', 'revision_state', 'failure_code' ) );
				$this->required_positive_integer( $revision->id );
				if ( ! is_string( $revision->revision_state ) || ( null !== $revision->failure_code && ! is_string( $revision->failure_code ) ) ) {
					throw new RuntimeException( 'Malformed course revision row.' );
				}
			}

			if ( ! empty( $course->published_revision_id ) || 'published' === (string) $course->status || 'published' === (string) $course->publication_state ) {
				throw new DomainException( 'course_unpublication_required|Published courses must be unpublished through the gated publication lifecycle before deletion.' );
			}
			foreach ( $revisions as $revision ) {
				if ( 'candidate' === $revision->revision_state ) {
					throw new DomainException( 'course_publication_active|This course has an active publication candidate. Wait for it to finish or cancel it before deletion.' );
				}
				if ( 'compensation_failed' === $revision->failure_code ) {
					throw new DomainException( 'course_compensation_required|This course has unresolved external compensation. Retry or repair it before deletion.' );
				}
			}
			foreach ( $jobs as $job ) {
				if ( ! is_string( $job->job_status ) ) throw new RuntimeException( 'Malformed course job row.' );
				if ( in_array( $job->job_status, array( 'queued', 'running', 'failed' ), true ) ) {
					throw new DomainException( 'course_publication_active|This course still has runnable publication work. Wait for it to finish or cancel it before deletion.' );
				}
			}

			// Only exact byte-level linked mode exempts a positive Library reference; absent or unknown modes are retained.
			$retained_library_refs   = $this->required_nonnegative_integer( $this->read_var(
				"SELECT
					(CASE WHEN library_item_id > 0 AND NOT (CAST(library_sync_mode AS BINARY) <=> CAST('linked' AS BINARY)) THEN 1 ELSE 0 END)
					+ (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d AND library_item_id > 0 AND NOT (CAST(library_sync_mode AS BINARY) <=> CAST('linked' AS BINARY)))
					+ (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d AND library_item_id > 0 AND NOT (CAST(library_sync_mode AS BINARY) <=> CAST('linked' AS BINARY)))
				 FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
				array( $id, $id, $id )
			) );
			$generated_provider_refs = $this->required_nonnegative_integer( $this->read_var(
				"SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus
				 WHERE course_id = %d AND (calendar_event_id > 0 OR (zoom_mode = 'generated' AND COALESCE(zoom_meeting_id, '') <> ''))",
				array( $id )
			) );
			if ( $retained_library_refs || $generated_provider_refs ) {
				throw new DomainException( 'course_external_cleanup_required|This draft has Library, Calendar, or Zoom references. Reconcile or detach them before deletion.' );
			}

			$tracks = $this->read_col(
				"SELECT id FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE course_id = %d",
				array( $id )
			);
			foreach ( $tracks as $track_id ) {
				$this->delete_row( $wpdb->prefix . 'iarf_lms_media_sources', array( 'track_id' => $track_id ) );
			}

			$delete_by_ids = function( $table, $column, array $ids ) {
				$ids = array_values( array_unique( $ids ) );
				if ( ! $ids ) return;
				$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$this->delete_query(
					"DELETE FROM {$table} WHERE {$column} IN ({$placeholders})",
					$ids
				);
			};

			$staff_table = $wpdb->prefix . 'iarf_lms_course_staff';
			$staff_result = $this->read_var( 'SHOW TABLES LIKE %s', array( $staff_table ) );
			if ( null !== $staff_result && $staff_table !== $staff_result ) {
				throw new RuntimeException( 'Malformed course schema lookup.' );
			}
			$learning_schema_ready = $staff_table === $staff_result;
			if ( $learning_schema_ready !== $lifecycle_transaction->learning_schema_ready() ) {
				throw new RuntimeException( 'Course learning schema admission changed during deletion.' );
			}
			$learning_dependencies = array();
			if ( $learning_schema_ready ) {
				$attempt_ids = $this->read_col(
					"SELECT id FROM {$wpdb->prefix}iarf_lms_assessment_attempts WHERE course_id = %d",
					array( $id )
				);
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_assessment_artifacts', 'attempt_id', $attempt_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_assessment_rubric_scores', 'attempt_id', $attempt_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_assessment_responses', 'attempt_id', $attempt_ids );

				$assessment_ids = $this->read_col(
					"SELECT id FROM {$wpdb->prefix}iarf_lms_assessments WHERE course_id = %d",
					array( $id )
				);
				if ( $assessment_ids ) {
					$placeholders = implode( ',', array_fill( 0, count( $assessment_ids ), '%d' ) );
					$item_ids = $this->read_col(
						"SELECT id FROM {$wpdb->prefix}iarf_lms_assessment_items WHERE assessment_id IN ({$placeholders})",
						$assessment_ids
					);
					$delete_by_ids( $wpdb->prefix . 'iarf_lms_assessment_item_options', 'item_id', $item_ids );
					$delete_by_ids( $wpdb->prefix . 'iarf_lms_assessment_items', 'assessment_id', $assessment_ids );
					$delete_by_ids( $wpdb->prefix . 'iarf_lms_assessment_revisions', 'assessment_id', $assessment_ids );
				}
				$learning_dependencies = array(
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
			}

			// Attendance registers are their own optional pair and carry the course ID.
			foreach ( array( $wpdb->prefix . 'iarf_lms_register_marks', $wpdb->prefix . 'iarf_lms_registers' ) as $register_table ) {
				$register_result = $this->read_var( 'SHOW TABLES LIKE %s', array( $register_table ) );
				if ( null !== $register_result && $register_table !== $register_result ) {
					throw new RuntimeException( 'Malformed session register schema lookup.' );
				}
				if ( $register_table === $register_result ) {
					$this->delete_row( $register_table, array( 'course_id' => $id ) );
				}
			}

			// The text tables are an independent optional set: removed with the course
			// only when the delete transaction admitted both of them.
			$structure_dependencies = array();
			if ( $lifecycle_transaction->structure_schema_ready() ) {
				$structure_dependencies = array( 'iarf_lms_page_versions', 'iarf_lms_pages' );
				// The loader loads the schema class before this service; a site
				// without version 2 keeps the page tables and translation routes
				// answer 503. Never delete rows from a table that is not there.
				if ( class_exists( 'IARF_LMS_Course_Structure_Schema' ) && IARF_LMS_Course_Structure_Schema::translations_ready() ) {
					$structure_dependencies[] = 'iarf_lms_page_translations';
				}
			}

			// The section tables are their own optional set. Heading translations
			// have no course column, so they go through the course's sections.
			$section_dependencies = array();
			if ( $lifecycle_transaction->sections_schema_ready() ) {
				$section_ids = $this->read_col(
					"SELECT id FROM {$wpdb->prefix}iarf_lms_sections WHERE course_id = %d",
					array( $id )
				);
				// Heading translations have no course column: they go through the sections.
				foreach ( $section_ids as $section_id ) {
					$this->delete_row( $wpdb->prefix . 'iarf_lms_section_translations', array( 'section_id' => $section_id ) );
				}
				$section_dependencies = array( 'iarf_lms_unit_settings', 'iarf_lms_sections' );
			}

			// Pandrator bindings belong to the course. A running import writes into the course, so it
			// blocks the deletion. Waiting imports, queued subtitle entries and the bindings go in this
			// transaction, so an import that was waiting cannot be claimed once the delete commits.
			$pandrator_bindings_table = $wpdb->prefix . 'iarf_lms_pandrator_bindings';
			$pandrator_result         = $this->read_var( 'SHOW TABLES LIKE %s', array( $pandrator_bindings_table ) );
			if ( null !== $pandrator_result && $pandrator_bindings_table !== $pandrator_result ) {
				throw new RuntimeException( 'Malformed Pandrator schema lookup.' );
			}
			if ( $pandrator_bindings_table === $pandrator_result ) {
				$binding_ids = $this->read_col(
					"SELECT id FROM {$pandrator_bindings_table} WHERE course_id = %d FOR UPDATE",
					array( $id )
				);
				$item_ids = $this->read_col(
					"SELECT id FROM {$wpdb->prefix}iarf_lms_pandrator_items WHERE course_id = %d",
					array( $id )
				);
				$imports = array();
				if ( $binding_ids ) {
					$placeholders = implode( ',', array_fill( 0, count( $binding_ids ), '%d' ) );
					$imports      = $this->read_results(
						"SELECT id,state FROM {$wpdb->prefix}iarf_lms_pandrator_imports WHERE binding_id IN ({$placeholders}) FOR UPDATE",
						$binding_ids
					);
				}
				foreach ( $imports as $import ) {
					$this->require_row_fields( $import, array( 'id', 'state' ) );
					if ( ! is_string( $import->state ) ) throw new RuntimeException( 'Malformed Pandrator import row.' );
					if ( 'running' === $import->state ) {
						throw new DomainException( 'course_import_active|A subtitle import for this course is still running. Wait for it to finish before deletion.' );
					}
				}
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_pandrator_imports', 'binding_id', $binding_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_pandrator_outbox', 'binding_id', $binding_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_pandrator_versions', 'binding_id', $binding_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_pandrator_passage_cache', 'item_id', $item_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_pandrator_items', 'id', $item_ids );
				$delete_by_ids( $wpdb->prefix . 'iarf_lms_pandrator_binding_languages', 'binding_id', $binding_ids );
				$this->delete_row( $pandrator_bindings_table, array( 'course_id' => $id ) );
			}

			foreach ( array_merge( $learning_dependencies, $structure_dependencies, $section_dependencies, array(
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
			) ) as $suffix ) {
				$this->delete_row( $wpdb->prefix . $suffix, array( 'course_id' => $id ) );
			}
			if ( class_exists( 'IARF_LMS_Share_Link_Schema' ) && IARF_LMS_Share_Link_Schema::ready() ) {
				$this->delete_row( IARF_LMS_Share_Link_Schema::table(), array( 'course_id' => $id ) );
			}
			if ( class_exists( 'IARF_Audience_Schema' ) && IARF_Audience_Schema::ready() ) {
				$this->delete_row( IARF_Audience_Schema::daily_table(), array( 'course_id' => $id ) );
				$this->delete_row( IARF_Audience_Schema::monthly_table(), array( 'course_id' => $id ) );
			}
			$this->delete_row( $wpdb->prefix . 'iarf_lms_courses', array( 'id' => $id ) );

			if ( ! $lifecycle_transaction->commit() ) {
				throw new RuntimeException( 'Course deletion commit failed.' );
			}
		} catch ( DomainException $error ) {
			$rollback_ok = $lifecycle_transaction->rollback();
			list( $code, $message ) = array_pad( explode( '|', $error->getMessage(), 2 ), 2, 'Course deletion is blocked.' );
			$error_data = array( 'status' => 'not_found' === $code ? 404 : 409 );
			if ( ! $rollback_ok ) $error_data['rollback_failed'] = true;
			return new WP_Error( sanitize_key( $code ), $message, $error_data );
		} catch ( Throwable $error ) {
			$rollback_ok = $lifecycle_transaction->rollback();
			$error_data = array(
				'status'                  => 503,
				'retryable'               => false,
				'reconciliation_required' => true,
			);
			if ( $id > 0 ) $error_data['course_id'] = $id;
			if ( ! $rollback_ok ) $error_data['rollback_failed'] = true;
			return new WP_Error( 'course_delete_failed', 'Could not safely confirm the course deletion.', $error_data );
		}

		// Post-commit work is safe only after the checked commit returned clean.
		foreach ( $job_ids as $job_id ) {
			$args = array( 'job_id' => $job_id );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( IARF_LMS_Publication_Service::ACTION_HOOK, $args, IARF_LMS_Publication_Service::ACTION_GROUP );
			}
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				// WordPress matches the serialized arguments used by PublicationService, including the job_id key.
				// @phpstan-ignore argument.type (Core accepts associative arguments; preserve the existing scheduled-event identity.)
				wp_clear_scheduled_hook( IARF_LMS_Publication_Service::ACTION_HOOK, $args );
			}
		}
		if ( function_exists( 'iarf_delete_resource_activities' ) ) {
			iarf_delete_resource_activities( 'new_course', $id );
		}
		/** Fires after a course has been deleted. */
		do_action( 'iarf_lms_course_deleted', $id );
		if ( class_exists( 'IARF_LMS_Library_Gateway' ) ) IARF_LMS_Library_Gateway::forget_public_author_courses();

		return true;
	}

	private function read_row( $sql, array $bindings ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Private callers supply fixed course-lock SQL; every value is bound here.
			$prepared = $wpdb->prepare( $sql, $bindings );
			if ( ! is_string( $prepared ) ) throw new RuntimeException( 'Malformed prepared read.' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only the prepared statement immediately above reaches this sink.
			$result = $wpdb->get_row( $prepared );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		if ( $this->has_database_error() || ( null !== $result && ! is_object( $result ) ) ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		return $result;
	}

	private function read_results( $sql, array $bindings ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Private callers supply fixed revision/job SQL; course IDs are bound here.
			$prepared = $wpdb->prepare( $sql, $bindings );
			if ( ! is_string( $prepared ) ) throw new RuntimeException( 'Malformed prepared read.' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only the prepared statement immediately above reaches this sink.
			$result = $wpdb->get_results( $prepared );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		if ( $this->has_database_error() || ! is_array( $result ) ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		foreach ( $result as $row ) {
			if ( ! is_object( $row ) ) throw new RuntimeException( 'Course deletion read failed.' );
		}
		return $result;
	}

	private function read_col( $sql, array $bindings ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed private queries use only prefix table names and internally generated %d lists; values are bound here.
			$prepared = $wpdb->prepare( $sql, $bindings );
			if ( ! is_string( $prepared ) ) throw new RuntimeException( 'Malformed prepared read.' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only the prepared statement immediately above reaches this sink.
			$result = $wpdb->get_col( $prepared );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		if ( $this->has_database_error() || ! is_array( $result ) ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		$values = array();
		foreach ( $result as $value ) $values[] = $this->required_positive_integer( $value );
		return $values;
	}

	private function read_var( $sql, array $bindings ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed private count/schema statements bind all scope and table-name values here.
			$prepared = $wpdb->prepare( $sql, $bindings );
			if ( ! is_string( $prepared ) ) throw new RuntimeException( 'Malformed prepared read.' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only the prepared statement immediately above reaches this sink.
			$result = $wpdb->get_var( $prepared );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		if ( $this->has_database_error() || ( null !== $result && ! is_int( $result ) && ! is_string( $result ) ) ) {
			throw new RuntimeException( 'Course deletion read failed.' );
		}
		return $result;
	}

	private function delete_row( $table, array $where ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			$result = $wpdb->delete( $table, $where );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Course deletion write failed.' );
		}
		if ( $this->has_database_error() ) throw new RuntimeException( 'Course deletion write failed.' );
		$this->required_delete_result( $result );
	}

	private function delete_query( $sql, array $bindings ) {
		global $wpdb;

		$wpdb->last_error = '';
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Private child deletes use fixed prefix tables/columns and generated %d lists; IDs are bound here.
			$prepared = $wpdb->prepare( $sql, $bindings );
			if ( ! is_string( $prepared ) ) throw new RuntimeException( 'Malformed prepared delete.' );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only the prepared statement immediately above reaches this sink.
			$result = $wpdb->query( $prepared );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'Course deletion write failed.' );
		}
		if ( $this->has_database_error() ) throw new RuntimeException( 'Course deletion write failed.' );
		$this->required_delete_result( $result );
	}

	private function require_course_guard_fields( $course ) {
		$this->require_row_fields( $course, array( 'published_revision_id', 'status', 'publication_state' ) );
		if ( ! is_scalar( $course->published_revision_id ) && null !== $course->published_revision_id ) {
			throw new RuntimeException( 'Malformed course row.' );
		}
		if ( ! is_scalar( $course->status ) && null !== $course->status ) throw new RuntimeException( 'Malformed course row.' );
		if ( ! is_scalar( $course->publication_state ) && null !== $course->publication_state ) throw new RuntimeException( 'Malformed course row.' );
	}

	private function require_row_fields( $row, array $fields ) {
		if ( ! is_object( $row ) ) throw new RuntimeException( 'Malformed course deletion row.' );
		foreach ( $fields as $field ) {
			if ( ! property_exists( $row, $field ) ) throw new RuntimeException( 'Malformed course deletion row.' );
		}
	}

	private function required_positive_integer( $value ) {
		$integer = $this->positive_integer( $value );
		if ( null === $integer ) throw new RuntimeException( 'Malformed course deletion identifier.' );
		return $integer;
	}

	private function positive_integer( $value ) {
		if ( is_int( $value ) ) return $value > 0 ? $value : null;
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;
		$normalized = ltrim( $value, '0' );
		if ( '' === $normalized ) return null;
		$integer = (int) $value;
		return $integer > 0 && (string) $integer === $normalized ? $integer : null;
	}

	private function required_nonnegative_integer( $value ) {
		if ( is_int( $value ) ) {
			if ( $value < 0 ) throw new RuntimeException( 'Malformed course deletion count.' );
			return $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) {
			throw new RuntimeException( 'Malformed course deletion count.' );
		}
		$normalized = ltrim( $value, '0' );
		if ( '' === $normalized ) return 0;
		$integer = (int) $value;
		if ( $integer < 0 || (string) $integer !== $normalized ) throw new RuntimeException( 'Malformed course deletion count.' );
		return $integer;
	}

	private function required_delete_result( $value ) {
		if ( ! is_int( $value ) || $value < 0 ) throw new RuntimeException( 'Malformed course deletion result.' );
		return $value;
	}

	private function has_database_error() {
		global $wpdb;
		return ! isset( $wpdb->last_error ) || '' !== $wpdb->last_error;
	}
}
