<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-document-resource-resolver.php';
require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';
require_once __DIR__ . '/class-iarf-lms-library-attachment-reference-admission.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-syllabus-contract.php';
require_once __DIR__ . '/class-recording-plan.php';
require_once __DIR__ . '/class-hour-before-reminder-schema.php';
require_once __DIR__ . '/class-session-header-layout-schema.php';
require_once __DIR__ . '/class-resource-draft-write-service.php';
require_once __DIR__ . '/class-course-structure-schema.php';
require_once __DIR__ . '/class-unit-progression.php';

final class IARF_LMS_Course_Draft_Write_Service {
    private $reading_starts_schema_supported = null;
    private $document_options_schema_supported = null;
    private $recording_plan_columns = [];

    public function update_course( $id, $params, &$applied_content_revision = null, $actor_user_id = null ) {
        global $wpdb;
        $applied_content_revision = null;
        $validation = $this->validate_course_params( $params, false );
        if ( is_wp_error( $validation ) ) return $validation;

        $data = $this->prepare_course_data($params);
        if ( array_key_exists( 'source_language', $params ) ) {
            $data['source_language'] = IARF_LMS_Localization_Service::normalize_language( $params['source_language'] );
            $current_source_language = IARF_LMS_Localization_Service::normalize_language( $wpdb->get_var( $wpdb->prepare(
                "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                $id
            ) ) );
            if ( ! $data['source_language'] || ( $data['source_language'] !== $current_source_language && ! ( new IARF_LMS_Localization_Service() )->language_exists( $data['source_language'] ) ) ) {
                return new WP_Error( 'invalid_source_language', 'A new source_language must be enabled in the shared content registry. An existing disabled source may be retained.', [ 'status' => 400 ] );
            }
        }
        $has_relationship_updates = array_key_exists( 'contributors', $params ) || array_key_exists( 'organisers', $params );
        $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
        $started = $transaction->start( $has_relationship_updates ? 'update_course_relationships' : 'update_course' );
        if ( is_wp_error( $started ) ) return $started;

		$classification_profiles = null;
		$contributor_service     = null;
        $revision = null;
        try {
			if ( $has_relationship_updates ) {
				$contributor_service     = new IARF_LMS_Contributor_Service();
				$classification_profiles = $contributor_service->admit_course_profiles(
					array_key_exists( 'contributors', $params ) ? $params['contributors'] : null,
					array_key_exists( 'organisers', $params ) ? $params['organisers'] : null
				);
				if ( is_wp_error( $classification_profiles ) ) {
                    return $this->course_writer_rollback_error( $transaction, $classification_profiles );
				}
			}
            $revision_check = ( new IARF_LMS_Localization_Service() )->assert_expected_revision( $id, $params['expected_revision'] ?? null, true );
            if ( is_wp_error( $revision_check ) ) return $this->course_writer_rollback_error( $transaction, $revision_check );
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction row lock requires an uncached prepared ownership read.
			$stored_sync_mode = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT library_sync_mode FROM %i WHERE id = %d FOR UPDATE',
					$wpdb->prefix . 'iarf_lms_courses',
					$id
				)
			);
			if ( ! empty( $wpdb->last_error ) ) {
				$stored_sync_mode = null;
			}
			$current_sync_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode(
				array(),
				array( 'library_sync_mode' => $stored_sync_mode )
			);
			if ( is_wp_error( $current_sync_mode ) ) {
				return $this->course_writer_rollback_error( $transaction, $current_sync_mode );
			}
            if ( array_key_exists( 'library_sync_mode', $data ) ) {
                if ( $data['library_sync_mode'] !== $current_sync_mode ) {
                    return $this->course_writer_rollback_error( $transaction, new WP_Error(
                        'library_sync_mode_immutable',
                        'Course Library ownership is assigned when the course is created or imported. Use an explicit import or ownership-transfer workflow instead of changing library_sync_mode on an existing course.',
                        [ 'status' => 409, 'current_mode' => $current_sync_mode, 'requested_mode' => $data['library_sync_mode'] ]
                    ) );
                }
                // An explicit no-op must not advance the content revision or stale
                // translations merely because the client echoed the current mode.
                unset( $data['library_sync_mode'] );
            }
            $cover_identity_changed = false;
            $catalogue_identity_changed = false;
            $cover_identity_fields = [ 'image_attachment_id', 'image_thumbnail_path', 'image_url' ];
            $catalogue_identity_fields = [ 'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'catalogue_image_url' ];
            $cover_identity_write = (bool) array_intersect( array_keys( $data ), $cover_identity_fields );
            $catalogue_identity_write = (bool) array_intersect( array_keys( $data ), $catalogue_identity_fields );
            $instructor_image_write = array_key_exists( 'instructor_image_attachment_id', $data );
            if ( $cover_identity_write || $catalogue_identity_write || $instructor_image_write ) {
                $current_course = $wpdb->get_row( $wpdb->prepare(
                    "SELECT image_attachment_id, image_thumbnail_path, image_url, catalogue_image_attachment_id, catalogue_image_thumbnail_path, catalogue_image_url, instructor_image_attachment_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
                    $id
                ) );
                if ( ! $current_course ) {
                    return $this->course_writer_rollback_error( $transaction, new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] ) );
                }
                $next_course = clone $current_course;
                foreach ( array_merge( $cover_identity_fields, $catalogue_identity_fields, [ 'instructor_image_attachment_id' ] ) as $field ) {
                    if ( array_key_exists( $field, $data ) ) $next_course->{$field} = $data[$field];
                }
                // A null actor is the request user. System contexts run as 0 and may set public images only.
                $image_actor = null === $actor_user_id ? get_current_user_id() : (int) $actor_user_id;
                $image_admission = IARF_LMS_Course_Image_Import_Service::admit_course_image_changes( $current_course, $next_course, $image_actor );
                if ( is_wp_error( $image_admission ) ) return $this->course_writer_rollback_error( $transaction, $image_admission );
                // Each surface keeps an independent crop. Only the surface whose
                // image identity changed resets, and only when no explicit crop
                // for that surface was supplied alongside the change.
                $cover_identity_changed = $this->course_image_identity( $current_course ) !== $this->course_image_identity( $next_course );
                if ( $cover_identity_changed && ! array_key_exists( 'image_position', $params ) ) {
                    $data['image_position_x'] = 50.00;
                    $data['image_position_y'] = 50.00;
                }
                $catalogue_identity_changed = $this->course_catalogue_image_identity( $current_course ) !== $this->course_catalogue_image_identity( $next_course );
                if ( $catalogue_identity_changed && ! array_key_exists( 'catalogue_image_position', $params ) ) {
                    $data['catalogue_image_position_x'] = 50.00;
                    $data['catalogue_image_position_y'] = 50.00;
                }
            }
            if ( ! empty( $data['source_language'] ) ) {
                $configured_target = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_course_languages WHERE course_id = %d AND language_code = %s",
                    $id,
                    $data['source_language']
                ) );
                if ( $configured_target ) {
                    return $this->course_writer_rollback_error( $transaction, new WP_Error( 'source_language_is_target', 'Remove this language from the course targets before making it the source language.', [ 'status' => 409, 'language' => $data['source_language'] ] ) );
                }
            }
            if ( ! empty( $data ) ) {
                $updated = $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', $data, [ 'id' => $id ] );
                if ( false === $updated ) {
                    return $this->course_writer_rollback_error( $transaction, new WP_Error( 'course_update_failed', 'Could not update course.', [ 'status' => 500 ] ) );
                }
                // updated_at moves only when a stored value changed, as the database's own ON UPDATE rule did.
                if ( $updated > 0 && false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_courses SET updated_at = UTC_TIMESTAMP() WHERE id = %d", $id ) ) ) {
                    return $this->course_writer_rollback_error( $transaction, new WP_Error( 'course_update_failed', 'Could not update course.', [ 'status' => 500 ] ) );
                }
            }
            if ( $has_relationship_updates ) {
				$relationship_result = $contributor_service->save_for_course(
                    $id,
                    array_key_exists( 'contributors', $params ) ? $params['contributors'] : null,
                    array_key_exists( 'organisers', $params ) ? $params['organisers'] : null,
					false,
					$classification_profiles
				);
                if ( is_wp_error( $relationship_result ) ) return $this->course_writer_rollback_error( $transaction, $relationship_result );
            }
            if ( ! empty( $data ) || $has_relationship_updates ) {
                $localization = new IARF_LMS_Localization_Service();
                // Image and crop writes on either surface never mark source-text
                // translations stale; only genuine content/relationship changes do.
                $media_only = ! $has_relationship_updates
                    && count( array_diff( array_keys( $data ), [
                        'image_position_x', 'image_position_y',
                        'image_attachment_id', 'image_thumbnail_path', 'image_url', 'cover_mode', 'header_layout', 'header_image_fit',
                        'catalogue_image_position_x', 'catalogue_image_position_y',
                        'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'catalogue_image_url',
                    ] ) ) === 0;
                if ( ! $media_only ) {
                    $staleness = $localization->mark_stale_translations( $id );
                    if ( is_wp_error( $staleness ) ) return $this->course_writer_rollback_error( $transaction, $staleness );
                }
                $revision = $localization->advance_course_revision( $id, 'dirty' );
                if ( is_wp_error( $revision ) ) return $this->course_writer_rollback_error( $transaction, $revision );
            }
        } catch ( Throwable $error ) {
            return $this->course_writer_rollback_error( $transaction, new WP_Error(
                'course_update_failed',
                'Could not update course.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }
        if ( ! $transaction->commit() ) {
            return $this->course_writer_rollback_error( $transaction, new WP_Error(
                'course_commit_failed',
                'Could not commit the course update.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }
        $applied_content_revision = $revision;
        if ( null !== $revision ) do_action( 'iarf_lms_course_revision_advanced', (int) $id, $revision );
        /** Fires after changes to a course's details or source text have been saved. */
        do_action( 'iarf_lms_course_updated', (int) $id );
        return true;
    }

    /**
     * Update one canonical source-text unit from the translation workspace.
     *
     * This deliberately changes only title/description. Structural syllabus,
     * material, provider and contributor writes continue to use their
     * dedicated contracts. The revision check and staleness update make a
     * source edit safe to perform beside an open translation draft.
     */
    public function update_translation_source( $course_id, $entity_type, $entity_id, $params ) {
        global $wpdb;

        $course_id = (int) $course_id;
        $entity_id = (int) $entity_id;
        $entity_type = sanitize_key( (string) $entity_type );
        $params = (array) $params;
        if ( ! in_array( $entity_type, [ 'course', 'syllabus', 'attachment' ], true ) ) {
            return new WP_Error( 'invalid_translation_source_entity', 'Invalid source entity type.', [ 'status' => 400 ] );
        }
        if ( ! array_key_exists( 'title', $params ) && ! array_key_exists( 'description', $params ) ) {
            return new WP_Error( 'translation_source_text_required', 'Supply title and/or description.', [ 'status' => 400 ] );
        }
        if ( 'course' === $entity_type && $entity_id !== $course_id ) {
            return new WP_Error( 'translation_source_entity_mismatch', 'The course source entity must match the course.', [ 'status' => 400 ] );
        }

        $table = '';
        $title_column = 'title';
        if ( 'course' === $entity_type ) $table = $wpdb->prefix . 'iarf_lms_courses';
        elseif ( 'syllabus' === $entity_type ) $table = $wpdb->prefix . 'iarf_lms_syllabus';
        else {
            $table = $wpdb->prefix . 'iarf_lms_attachments';
            $title_column = 'custom_title';
        }
        $source_operations = array(
            'course' => 'update_source_course',
            'syllabus' => 'update_source_syllabus',
            'attachment' => 'update_source_attachment',
        );
        $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
        $started = $transaction->start( $source_operations[ $entity_type ] );
        if ( is_wp_error( $started ) ) return $started;

        $localization = null;
        $revision = 0;
        $changed = false;
        $title = '';
        $description = '';
        try {
            $localization = new IARF_LMS_Localization_Service();
            $revision_check = $localization->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, true );
            if ( is_wp_error( $revision_check ) ) return $this->course_writer_rollback_error( $transaction, $revision_check );

            $row = $wpdb->get_row( $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- The validated entity selects only fixed prefix tables and title/custom_title/id/course_id columns; both IDs are bound.
                "SELECT {$title_column} AS title, description FROM {$table} WHERE id = %d AND " . ( 'course' === $entity_type ? 'id' : 'course_id' ) . ' = %d FOR UPDATE',
                $entity_id,
                $course_id
            ), ARRAY_A );
            if ( ! $row ) return $this->course_writer_rollback_error( $transaction, new WP_Error( 'translation_source_not_found', 'The source entity does not belong to this course.', [ 'status' => 404 ] ) );

            $title = array_key_exists( 'title', $params )
                ? sanitize_text_field( (string) $params['title'] )
                : (string) $row['title'];
            $description = array_key_exists( 'description', $params )
                ? wp_kses_post( (string) $params['description'] )
                : (string) $row['description'];
            if ( '' === $title ) return $this->course_writer_rollback_error( $transaction, new WP_Error( 'missing_title', 'A source title is required.', [ 'status' => 400 ] ) );

            $changed = $title !== (string) $row['title'] || $description !== (string) $row['description'];
            if ( $changed ) {
                $updated = $wpdb->update( $table, [
                    $title_column => $title,
                    'description' => $description,
                ], [
                    'id' => $entity_id,
                    ( 'course' === $entity_type ? 'id' : 'course_id' ) => $course_id,
                ] );
                if ( false === $updated ) return $this->course_writer_rollback_error( $transaction, new WP_Error( 'translation_source_update_failed', 'Could not update the source text.', [ 'status' => 500 ] ) );
                $staleness = $localization->mark_stale_translations( $course_id );
                if ( is_wp_error( $staleness ) ) return $this->course_writer_rollback_error( $transaction, $staleness );
                $revision = $localization->advance_course_revision( $course_id, 'dirty' );
                if ( is_wp_error( $revision ) ) return $this->course_writer_rollback_error( $transaction, $revision );
            } else {
                $revision = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                    $course_id
                ) );
            }
        } catch ( Throwable $error ) {
            return $this->course_writer_rollback_error( $transaction, new WP_Error(
                'translation_source_update_failed',
                'Could not update the source text.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }

        if ( ! $transaction->commit() ) {
            return $this->course_writer_rollback_error( $transaction, new WP_Error(
                'translation_source_commit_failed',
                'Could not commit the source-text update.',
                [ 'status' => 500, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }
        if ( $changed ) {
            do_action( 'iarf_lms_course_revision_advanced', $course_id, $revision );
            do_action( 'iarf_lms_course_updated', $course_id );
        }

        $source_hash = $localization->source_hash( $course_id, $entity_type, $entity_id );
        if ( is_wp_error( $source_hash ) ) return $source_hash;
        return [
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'title' => $title,
            'description' => $description,
            'source_hash' => $source_hash,
            'content_revision' => (int) $revision,
            'changed' => (bool) $changed,
        ];
    }

    /** @internal Public only for existing internal CourseService delegation; not a route. */
    public function validate_course_params( $params, $creating ) {
        if ( ! is_array( $params ) ) {
            return new WP_Error( 'invalid_course', 'Course data must be an object.', [ 'status' => 400 ] );
        }
        if ( array_key_exists( 'cover_mode', $params ) && ( ! is_string( $params['cover_mode'] ) || ! in_array( $params['cover_mode'], [ 'fixed', 'schedule' ], true ) ) ) {
            return new WP_Error( 'invalid_cover_mode', 'cover_mode must be fixed or schedule.', [ 'status' => 400 ] );
        }
        if ( array_key_exists( 'header_layout', $params ) && ( ! is_string( $params['header_layout'] ) || ! in_array( $params['header_layout'], [ 'immersive', 'split' ], true ) ) ) {
            return new WP_Error( 'invalid_header_layout', 'header_layout must be immersive or split.', [ 'status' => 400 ] );
        }
        if ( array_key_exists( 'header_image_fit', $params ) && ( ! is_string( $params['header_image_fit'] ) || ! in_array( $params['header_image_fit'], [ 'contain', 'cover' ], true ) ) ) {
            return new WP_Error( 'invalid_header_image_fit', 'header_image_fit must be contain or cover.', [ 'status' => 400 ] );
        }
        if ( array_key_exists( 'recording_plan', $params ) && ( ! is_string( $params['recording_plan'] ) || ! in_array( $params['recording_plan'], IARF_LMS_Recording_Plan::COURSE_VALUES, true ) ) ) {
            return new WP_Error( 'invalid_recording_plan', 'recording_plan must be unspecified, planned, or not_planned.', [ 'status' => 400, 'field' => 'recording_plan' ] );
        }
        if ( ( $creating || array_key_exists( 'recording_plan', $params ) ) && ! $this->has_recording_plan_column( 'iarf_lms_courses' ) ) {
            return new WP_Error( 'recording_plan_schema_unavailable', 'Recording-plan writes are unavailable until the LMS recording-plan schema is installed.', [ 'status' => 503, 'field' => 'recording_plan' ] );
        }
        // The course wizard sends every form field on each save. Before the
        // hour-before column exists, a false (or absent) value is the column
        // default and stays a no-op, so ordinary saves keep working; only
        // switching the reminder on is refused, naming the schema command.
        if ( array_key_exists( 'hour_before_reminder', $params ) && ! empty( $params['hour_before_reminder'] ) && ! IARF_LMS_Hour_Before_Reminder_Schema::column_ready() ) {
            return new WP_Error( 'hour_before_reminder_schema_unavailable', 'Hour-before reminders are unavailable until the course column exists. Run `wp iarf-lms reminder-schema apply --yes` first.', [ 'status' => 503, 'field' => 'hour_before_reminder' ] );
        }

        if ( array_key_exists( 'units_open', $params ) ) {
            if ( ! is_string( $params['units_open'] ) || ! in_array( $params['units_open'], [ 'all', 'in_order', 'dated' ], true ) ) {
                return new WP_Error( 'invalid_units_open', 'units_open must be all, in_order, or dated.', [ 'status' => 400, 'field' => 'units_open' ] );
            }
            // Before the migration a non-default mode cannot be stored; the
            // default is a no-op because the wizard sends every field on save.
            if ( 'all' !== $params['units_open'] && ! IARF_LMS_Course_Structure_Schema::units_open_ready() ) {
                return IARF_LMS_Unit_Progression::schema_unavailable_error();
            }
        }

        if ( $creating || array_key_exists( 'title', $params ) ) {
            if ( sanitize_text_field( $params['title'] ?? '' ) === '' ) {
                return new WP_Error( 'missing_title', 'Course title is required.', [ 'status' => 400 ] );
            }
        }

        if ( isset( $params['type'] ) && ! in_array( $params['type'], [ 'live', 'self-paced', 'webinar', 'series', 'event' ], true ) ) {
            return new WP_Error( 'invalid_course_type', 'Invalid course type.', [ 'status' => 400 ] );
        }

        if ( isset( $params['status'] ) && ! in_array( $params['status'], [ 'draft', 'published', 'archived' ], true ) ) {
            return new WP_Error( 'invalid_course_status', 'Invalid course status.', [ 'status' => 400 ] );
        }

        if ( isset( $params['access_mode'] ) && ! in_array( $params['access_mode'], IARF_LMS_Access_Policy::access_modes(), true ) ) {
            return new WP_Error( 'invalid_access_mode', 'Invalid LMS access mode.', [ 'status' => 400 ] );
        }

		if (
			array_key_exists( 'library_sync_mode', $params )
			&& ( ! is_string( $params['library_sync_mode'] ) || ! in_array( $params['library_sync_mode'], array( 'owned', 'linked' ), true ) )
		) {
			return new WP_Error( 'invalid_library_sync_mode', 'library_sync_mode must be owned or linked.', array( 'status' => 400 ) );
		}

        if ( isset( $params['max_enrollment'] ) && (int) $params['max_enrollment'] < 0 ) {
            return new WP_Error( 'invalid_max_enrollment', 'Maximum enrolment cannot be negative.', [ 'status' => 400 ] );
        }

        if ( array_key_exists( 'image_position', $params ) ) {
            $position_error = $this->validate_image_position_value( $params['image_position'], 'invalid_image_position', 'image_position' );
            if ( is_wp_error( $position_error ) ) return $position_error;
        }

        if ( array_key_exists( 'catalogue_image_position', $params ) ) {
            $position_error = $this->validate_image_position_value( $params['catalogue_image_position'], 'invalid_catalogue_image_position', 'catalogue_image_position' );
            if ( is_wp_error( $position_error ) ) return $position_error;
        }

        return true;
    }

    /**
     * Strict finite 0..100 validation shared by the cover and catalogue crops.
     */
    private function validate_image_position_value( $position, $error_code, $field_name ) {
        if ( ! is_array( $position ) || array_diff( array_keys( $position ), [ 'x', 'y' ] ) || count( $position ) !== 2 ) {
            return new WP_Error( $error_code, $field_name . ' must contain only numeric x and y values.', [ 'status' => 400 ] );
        }
        foreach ( [ 'x', 'y' ] as $axis ) {
            $value = $position[$axis];
            if ( is_bool( $value ) || null === $value || is_array( $value ) || is_object( $value ) || ! is_numeric( $value ) ) {
                return new WP_Error( $error_code, $field_name . ' x and y must be finite numbers from 0 to 100.', [ 'status' => 400 ] );
            }
            $number = (float) $value;
            if ( ! is_finite( $number ) || $number < 0 || $number > 100 ) {
                return new WP_Error( $error_code, $field_name . ' x and y must be finite numbers from 0 to 100.', [ 'status' => 400 ] );
            }
        }
        return true;
    }

    /** @internal Public only for existing internal CourseService delegation; not a route. */
    public function prepare_course_data( $params ) {
        $data = [];
        $fields = [
            'title' => 'text',
            'description' => 'html',
            'type' => 'text',
            'status' => 'text',
            'cover_mode' => 'text',
            'header_layout' => 'text',
            'header_image_fit' => 'text',
            'image_url' => 'url',
            'image_attachment_id' => 'int',
            'image_thumbnail_path' => 'text',
            'timezone' => 'text',
            'instructor_name_override' => 'text',
            'instructor_bio_override' => 'html',
            'instructor_image_override' => 'url',
            'instructor_image_attachment_id' => 'int',
            'instructor_photo_path' => 'text',
            'requires_enrollment' => 'bool',
            'access_mode' => 'text',
            'library_sync_mode' => 'text',
            'show_in_library' => 'bool',
            'public_preview' => 'bool',
            'content_locking' => 'bool',
            'enable_reminders' => 'bool',
            'hour_before_reminder' => 'bool',
            'is_completed' => 'bool',
            'notify_participants' => 'bool',
            'max_enrollment' => 'int',
            'instructor_id' => 'int',
            'manager_user_id' => 'int'
        ];

        if ( array_key_exists( 'recording_plan', $params ) ) {
            $data['recording_plan'] = $params['recording_plan'];
        }

        // Stored only once the column exists; before the migration the
        // default mode is a no-op and any other mode was refused above.
        if ( array_key_exists( 'units_open', $params ) && is_string( $params['units_open'] ) && IARF_LMS_Course_Structure_Schema::units_open_ready() ) {
            $data['units_open'] = IARF_LMS_Unit_Progression::normalize_units_open( $params['units_open'] );
        }

        foreach ($fields as $key => $type) {
            // Before the column exists only a false write reaches here (the
            // validator refuses true); it is the default, so skip the column
            // instead of letting the write fail against a missing column.
            if ( 'hour_before_reminder' === $key && isset( $params[$key] ) && ! IARF_LMS_Hour_Before_Reminder_Schema::column_ready() ) continue;
            if ( isset($params[$key]) ) {
                $val = $params[$key];
                switch ($type) {
                    case 'text': $data[$key] = sanitize_text_field($val); break;
                    case 'html': $data[$key] = wp_kses_post($val); break;
                    case 'url': $data[$key] = esc_url_raw($val); break;
                    case 'int': $data[$key] = (int)$val; break;
                    case 'bool': $data[$key] = $val ? 1 : 0; break;
                }
            }
        }
        if ( array_key_exists( 'image_position', $params ) ) {
            $data['image_position_x'] = round( (float) $params['image_position']['x'], 2 );
            $data['image_position_y'] = round( (float) $params['image_position']['y'], 2 );
        }
        // Catalogue identity uses array_key_exists (not isset) so an omitted
        // surface is preserved while an explicit null/empty/zero clears the
        // separate image back to the cover fallback.
        if ( array_key_exists( 'catalogue_image_attachment_id', $params ) ) {
            $data['catalogue_image_attachment_id'] = max( 0, (int) $params['catalogue_image_attachment_id'] );
        }
        if ( array_key_exists( 'catalogue_image_url', $params ) ) {
            $data['catalogue_image_url'] = null === $params['catalogue_image_url']
                ? ''
                : esc_url_raw( (string) $params['catalogue_image_url'] );
        }
        if ( array_key_exists( 'catalogue_image_thumbnail_path', $params ) ) {
            $data['catalogue_image_thumbnail_path'] = null === $params['catalogue_image_thumbnail_path']
                ? ''
                : sanitize_text_field( (string) $params['catalogue_image_thumbnail_path'] );
        }
        if ( array_key_exists( 'catalogue_image_position', $params ) ) {
            $data['catalogue_image_position_x'] = round( (float) $params['catalogue_image_position']['x'], 2 );
            $data['catalogue_image_position_y'] = round( (float) $params['catalogue_image_position']['y'], 2 );
        }
        if ( isset($data['library_sync_mode']) && !in_array($data['library_sync_mode'], ['owned', 'linked'], true) ) {
            unset($data['library_sync_mode']);
        }
        if ( isset( $data['access_mode'] ) ) {
            if ( ! in_array( $data['access_mode'], IARF_LMS_Access_Policy::access_modes(), true ) ) {
                unset( $data['access_mode'] );
            } else {
                $data['requires_enrollment'] = $data['access_mode'] === IARF_LMS_Access_Policy::ACCESS_ENROLLMENT ? 1 : 0;
            }
        } elseif ( array_key_exists( 'requires_enrollment', $data ) ) {
            $data['access_mode'] = $data['requires_enrollment']
                ? IARF_LMS_Access_Policy::ACCESS_ENROLLMENT
                : IARF_LMS_Access_Policy::ACCESS_MEMBERS;
        }
        return $data;
    }

    /**
     * Return the durable image identity used for crop reset decisions.
     * @internal Public only for existing internal CourseService delegation; not a route.
     */
    public function course_image_identity( $course ) {
        $attachment_id = absint( $course->image_attachment_id ?? 0 );
        if ( $attachment_id > 0 ) return [ 'attachment', $attachment_id ];
        $thumbnail_path = trim( (string) ( $course->image_thumbnail_path ?? '' ) );
        if ( '' !== $thumbnail_path ) return [ 'thumbnail', $thumbnail_path ];
        return [ 'url', trim( (string) ( $course->image_url ?? '' ) ) ];
    }

    /**
     * Durable catalogue-image identity. An entirely empty triple means unset:
     * catalogue cards reuse the cover image with their own independent crop.
     * @internal Public only for existing internal CourseService delegation; not a route.
     */
    public function course_catalogue_image_identity( $course ) {
        $attachment_id = absint( $course->catalogue_image_attachment_id ?? 0 );
        if ( $attachment_id > 0 ) return [ 'attachment', $attachment_id ];
        $thumbnail_path = trim( (string) ( $course->catalogue_image_thumbnail_path ?? '' ) );
        if ( '' !== $thumbnail_path ) return [ 'thumbnail', $thumbnail_path ];
        $url = trim( (string) ( $course->catalogue_image_url ?? '' ) );
        if ( '' !== $url ) return [ 'url', $url ];
        return [ 'unset', '' ];
    }

    /**
     * Never follow an attachment's own nonce-bearing delivery URL as source metadata.
     * @internal Public only for existing internal CourseService delegation; not a route.
     */
    public function is_derived_attachment_download_url( $url, $course_id, $attachment_id ) {
        return IARF_LMS_Attachment_Download_Source::is_derived_url( $url, $course_id, $attachment_id );
    }

    private function course_writer_rollback_error( IARF_LMS_Course_Lifecycle_Transaction $transaction, WP_Error $error ) {
        try {
            $rollback_ok = $transaction->rollback();
        } catch ( Throwable $rollback_error ) {
            $rollback_ok = false;
        }
        if ( $rollback_ok ) return $error;

        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [ 'original_data' => $data ];
        $data['rollback_failed'] = true;
        $data['retryable'] = false;
        $data['reconciliation_required'] = true;
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }

    /**
     * Compatibility facade for the focused single-resource writer.
     *
     * @param int           $course_id        Course ID.
     * @param string        $operation        create, update, or detach.
     * @param int           $resource_id      Existing relationship ID, or zero for create.
     * @param int           $syllabus_id      Zero for course materials, otherwise a syllabus ID.
     * @param array         $fields           Writable resource fields.
     * @param int|null      $expected_revision Expected course content revision.
     * @param callable|null $before_commit    Optional atomic receipt callback.
     * @return array|WP_Error
     */
    public function mutate_resource( $course_id, $operation, $resource_id, $syllabus_id, array $fields, $expected_revision, ?callable $before_commit = null ) {
        $writer = new IARF_LMS_Resource_Draft_Write_Service(
            function( $course, $scope, $attachment, $old, $sort_order, $field_mask ) {
                return $this->persist_attachment_for_scope( $course, $scope, $attachment, $old, $sort_order, $field_mask );
            },
            function( $course, $scope, $attachment_id ) {
                return $this->delete_resource_attachment_for_scope( $course, $scope, $attachment_id );
            }
        );
        return $writer->mutate_resource( $course_id, $operation, $resource_id, $syllabus_id, $fields, $expected_revision, $before_commit );
    }

    /** Delete one relationship and only its local typed-media tracks. */
    private function delete_resource_attachment_for_scope( $course_id, $syllabus_id, $attachment_id ) {
        global $wpdb;
        if ( false === $this->delete_media_tracks_for_entities( $course_id, 'attachment', [ $attachment_id ] ) ) {
            return new WP_Error( 'course_material_update_failed', 'Could not detach media tracks from the course material.', [ 'status' => 500, 'attachment_id' => (int) $attachment_id ] );
        }
        $table = $wpdb->prefix . 'iarf_lms_attachments';
        $wpdb->last_error = '';
        $deleted = $wpdb->query( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is fixed to the WordPress prefix and attachment suffix; all relationship IDs are bound.
            "DELETE FROM {$table} WHERE id = %d AND course_id = %d AND syllabus_id = %d",
            $attachment_id,
            $course_id,
            $syllabus_id
        ) );
        if ( 1 !== $deleted || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'course_material_update_failed', 'Could not remove the course material.', [ 'status' => 500, 'attachment_id' => (int) $attachment_id ] );
        }
        return true;
    }

    public function update_syllabus( $course_id, $items, $course_materials, $expected_revision = null, &$created_ids = null, &$applied_content_revision = null, $expected_structure_revision = null, $actor_user_id = null ) {
        global $wpdb;
        $created_ids = [];
        $applied_content_revision = null;
        $inserted_ids = [];
        $recording_plan_validation = $this->validate_syllabus_recording_plan_values( $items );
        if ( is_wp_error( $recording_plan_validation ) ) return $recording_plan_validation;
        if ( $recording_plan_validation && ! $this->has_recording_plan_column( 'iarf_lms_syllabus' ) ) {
            return new WP_Error( 'recording_plan_schema_unavailable', 'Recording-plan writes are unavailable until the LMS recording-plan schema is installed.', [ 'status' => 503, 'field' => 'recording_plan' ] );
        }
        // The course wizard sends every parent session's header_layout on
        // each save. Before the column exists, a null (or absent) value is
        // the column default and stays a no-op, so ordinary saves keep
        // working; only a non-null override is refused, naming the schema
        // command. Occurrences never carry the field (the contract rejects
        // it), so only top-level items are scanned here.
        if ( $this->syllabus_header_layout_needs_column( $items ) && ! IARF_LMS_Session_Header_Layout_Schema::column_ready() ) {
            return new WP_Error( 'session_header_layout_schema_unavailable', 'Session header layouts are unavailable until the syllabus column exists. Run `wp iarf-lms session-layout-schema apply --yes` first.', [ 'status' => 503, 'field' => 'header_layout' ] );
        }
        $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
        $started = $transaction->start( 'update_syllabus' );
        if ( is_wp_error( $started ) ) return $started;

        $revision = null;
        try {
            $revision_check = ( new IARF_LMS_Localization_Service() )->assert_expected_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $revision_check ) ) return $this->course_writer_rollback_error( $transaction, $revision_check );
            // Recheck the sections fence under the course lock just taken: a
            // structure save must take the same lock before it writes, so the
            // sections cannot move between this check and the replacement.
            // (Any intervening structure save also advances the content
            // revision refused above; this keeps the named fence authoritative
            // on its own terms, as the structure save's locked recheck does.)
            if ( null !== $expected_structure_revision && '' !== $expected_structure_revision && class_exists( 'IARF_LMS_Section_Service' ) ) {
                $structure_check = ( new IARF_LMS_Section_Service() )->assert_expected_structure_revision( $course_id, $expected_structure_revision );
                if ( is_wp_error( $structure_check ) ) return $this->course_writer_rollback_error( $transaction, $structure_check );
            }
            $image_check = $this->admit_syllabus_images( $course_id, $items, $actor_user_id );
            if ( is_wp_error( $image_check ) ) return $this->course_writer_rollback_error( $transaction, $image_check );
            $zoom_check = $this->assert_syllabus_zoom_meeting_numbers_owned( $course_id, $items );
            if ( is_wp_error( $zoom_check ) ) return $this->course_writer_rollback_error( $transaction, $zoom_check );
            $result = $this->replace_syllabus_rows( $course_id, $items, $course_materials, $inserted_ids );
            if ( is_wp_error( $result ) ) return $this->course_writer_rollback_error( $transaction, $result );
            $localization = new IARF_LMS_Localization_Service();
            $staleness = $localization->mark_stale_translations( $course_id );
            if ( is_wp_error( $staleness ) ) return $this->course_writer_rollback_error( $transaction, $staleness );
            $revision = $localization->advance_course_revision( $course_id, 'dirty' );
            if ( is_wp_error( $revision ) ) return $this->course_writer_rollback_error( $transaction, $revision );
        } catch ( Throwable $error ) {
            return $this->course_writer_rollback_error( $transaction, new WP_Error(
                'syllabus_update_failed',
                'Could not update syllabus.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }
        if ( ! $transaction->commit() ) {
            return $this->course_writer_rollback_error( $transaction, new WP_Error(
                'syllabus_commit_failed',
                'Could not commit the syllabus update.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }
        $created_ids = $inserted_ids;
        $applied_content_revision = $revision;
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        /** Fires after changes to a course's syllabus or resources have been saved. */
        do_action( 'iarf_lms_course_syllabus_updated', (int) $course_id );
        return true;
    }

    /**
     * A session may keep or take a Zoom meeting number only when this course
     * already holds it, on a working session or in its published snapshot. Any
     * other number would let a later publication rename, reschedule or delete a
     * meeting that another course created. Publication checks again, against the
     * published snapshot alone, before it calls Zoom.
     */
    private function assert_syllabus_zoom_meeting_numbers_owned( $course_id, $items ) {
        global $wpdb;
        $submitted = [];
        $collect = static function ( $rows ) use ( &$submitted ) {
            foreach ( (array) $rows as $row ) {
                if ( ! is_array( $row ) || ! array_key_exists( 'zoom_meeting_id', $row ) ) continue;
                $number = sanitize_text_field( (string) $row['zoom_meeting_id'] );
                if ( '' !== $number ) $submitted[ $number ] = true;
            }
        };
        foreach ( (array) $items as $item ) {
            if ( ! is_array( $item ) ) continue;
            $collect( [ $item ] );
            $collect( $item['occurrences'] ?? [] );
        }
        if ( ! $submitted ) return true;

        $owned = [];
        foreach ( (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT zoom_meeting_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d AND zoom_meeting_id <> ''",
            $course_id
        ) ) as $number ) {
            $owned[ (string) $number ] = true;
        }
        if ( array_diff_key( $submitted, $owned ) && class_exists( 'IARF_LMS_Publication_Service' ) ) {
            $published = ( new IARF_LMS_Publication_Service() )->get_last_published_snapshot( (int) $course_id );
            if ( is_wp_error( $published ) ) return $published;
            foreach ( (array) ( ( (array) $published )['syllabus'] ?? [] ) as $row ) {
                $number = (string) ( ( (array) $row )['zoom_meeting_id'] ?? '' );
                if ( '' !== $number ) $owned[ $number ] = true;
            }
        }
        if ( array_diff_key( $submitted, $owned ) ) {
            return new WP_Error( 'zoom_meeting_not_owned', 'This Zoom meeting does not belong to this course.', [ 'status' => 409, 'field' => 'zoom_meeting_id' ] );
        }
        return true;
    }

    /** Run after the course revision lock and before any syllabus DML. */
    private function admit_syllabus_images( $course_id, $items, $actor_user_id = null ) {
        global $wpdb;
        // A null actor is the request user. System contexts run as 0 and may set public images only.
        $actor_user_id = null === $actor_user_id ? get_current_user_id() : (int) $actor_user_id;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id,image_attachment_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d",
            (int) $course_id
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'session_image_admission_unavailable', 'Session images could not be checked.', [ 'status' => 503 ] );
        }
        $old = [];
        foreach ( $rows as $row ) $old[(int) $row['id']] = (int) $row['image_attachment_id'];
        return IARF_LMS_Course_Image_Import_Service::admit_session_image_changes( $old, $items, $actor_user_id );
    }

    private function replace_syllabus_rows( $course_id, $items, $course_materials, &$inserted_ids ) {
        global $wpdb;
        $course = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id));
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );

        // Draft writes are local-only. Provider reconciliation happens against
        // an immutable candidate revision in the publication worker.
        $contributor_service = new IARF_LMS_Contributor_Service();

        $notification_events = [];

        // 1. Identify IDs to Keep vs Delete
        $submitted_ids = [];
        foreach ($items as $item) {
            if (!empty($item['id'])) $submitted_ids[] = (int)$item['id'];
            if (!empty($item['occurrences']) && is_array($item['occurrences'])) {
                foreach($item['occurrences'] as $sub) {
                    if (!empty($sub['id'])) $submitted_ids[] = (int)$sub['id'];
                }
            }
        }

        $existing_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d", $course_id));
        $to_delete = array_diff($existing_ids, $submitted_ids);

        if (!empty($to_delete)) {
            foreach ($to_delete as $del_id) {
                $removed_attachment_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d AND syllabus_id = %d",
                    $course_id,
                    $del_id
                ) ) );
                if ( false === $this->delete_media_tracks_for_entities( $course_id, 'attachment', $removed_attachment_ids )
                    || false === $this->delete_media_tracks_for_entities( $course_id, 'syllabus', [ (int) $del_id ] ) ) {
                    return new WP_Error( 'syllabus_delete_failed', 'Could not detach media tracks for an omitted syllabus item.', [ 'status' => 500, 'syllabus_id' => (int) $del_id ] );
                }
                if ( false === $wpdb->delete($wpdb->prefix . 'iarf_lms_attachments', ['course_id' => $course_id, 'syllabus_id' => $del_id]) ) {
                    return new WP_Error( 'syllabus_delete_failed', 'Could not delete syllabus attachments.', [ 'status' => 500, 'syllabus_id' => (int) $del_id ] );
                }
                if ( false === $wpdb->delete($wpdb->prefix . 'iarf_lms_syllabus_contributors', ['course_id' => $course_id, 'syllabus_id' => $del_id]) ) {
                    return new WP_Error( 'syllabus_delete_failed', 'Could not delete syllabus contributor assignments.', [ 'status' => 500, 'syllabus_id' => (int) $del_id ] );
                }
                if ( false === $wpdb->delete($wpdb->prefix . 'iarf_lms_syllabus', ['id' => $del_id, 'course_id' => $course_id]) ) {
                    return new WP_Error( 'syllabus_delete_failed', 'Could not delete an omitted syllabus item.', [ 'status' => 500, 'syllabus_id' => (int) $del_id ] );
                }
            }
        }

        // Helper
        $process_item = function($item, $parent_id = 0, $sort_order = 0) use ($wpdb, $course_id, $course, $contributor_service, &$notification_events, &$inserted_ids) {
            $item_id = isset($item['id']) ? (int)$item['id'] : 0;
            $old_item = $item_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d AND course_id = %d", $item_id, $course_id)) : null;
            if ( $item_id && ! $old_item ) return new WP_Error( 'foreign_syllabus_id', 'Syllabus item does not belong to this course.', [ 'status' => 400, 'syllabus_id' => $item_id ] );
            $library_sync_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( $item, $old_item, 'library_sync_mode' );
            if ( is_wp_error( $library_sync_mode ) ) return $library_sync_mode;

            $old_value = function( $field, $default = '' ) use ( $old_item ) {
                return $old_item && isset( $old_item->{$field} ) ? $old_item->{$field} : $default;
            };

			// Typed tracks own media. Draft metadata DML omits every flat
			// media column, preserving existing bytes and new schema defaults.
            $data = [
                'course_id' => $course_id,
                'parent_id' => $parent_id,
                'title' => sanitize_text_field($item['title']),
                'description' => array_key_exists( 'description', $item ) ? wp_kses_post($item['description']) : (string) $old_value( 'description', '' ),
                'image_attachment_id' => array_key_exists( 'image_attachment_id', $item ) ? (int) $item['image_attachment_id'] : (int) $old_value( 'image_attachment_id', 0 ),
                'image_fit' => array_key_exists( 'image_fit', $item ) ? $item['image_fit'] : $old_value( 'image_fit', null ),
                'sort_order' => $sort_order,
                'library_sync_mode' => $library_sync_mode,
                'duration_minutes' => array_key_exists( 'duration', $item ) ? (int)$item['duration'] : (int) $old_value( 'duration_minutes', 60 ),
                'publish_to_calendar' => array_key_exists( 'publish_to_calendar', $item ) ? ( $item['publish_to_calendar'] ? 1 : 0 ) : (int) $old_value( 'publish_to_calendar', 0 ),
                'start_date' => array_key_exists( 'start_time', $item ) ? ( !empty($item['start_time']) ? gmdate('Y-m-d H:i:s', strtotime($item['start_time'])) : null ) : $old_value( 'start_date', null ),
                'zoom_mode' => (string) $old_value( 'zoom_mode', ! empty( $old_value( 'zoom_meeting_id', '' ) ) ? 'generated' : ( ! empty( $old_value( 'zoom_join_url', '' ) ) ? 'manual' : 'none' ) ),
                'zoom_meeting_id' => array_key_exists( 'zoom_meeting_id', $item ) ? sanitize_text_field($item['zoom_meeting_id']) : (string) $old_value( 'zoom_meeting_id', '' ),
                'zoom_join_url' => (string) $old_value( 'zoom_join_url', '' ),
                'zoom_passcode' => (string) $old_value( 'zoom_passcode', '' ),
                'recording_url' => (string) $old_value( 'recording_url', '' )
            ];
            if ( array_key_exists( 'recording_plan', $item ) ) {
                $data['recording_plan'] = $item['recording_plan'];
            }
            // Parent sessions only: occurrences never store a layout and
            // always follow their parent. Before the column exists the
            // field is omitted entirely, so no SQL touches it and a null
            // write is a no-op; a non-null write was refused above.
            if ( 0 === (int) $parent_id && IARF_LMS_Session_Header_Layout_Schema::column_ready() ) {
                $data['header_layout'] = array_key_exists( 'header_layout', $item ) ? $item['header_layout'] : $old_value( 'header_layout', null );
            }
            $identity_changed = array_key_exists( 'image_attachment_id', $item )
                && (int) $item['image_attachment_id'] !== (int) $old_value( 'image_attachment_id', 0 );
            foreach ( [ 'x', 'y' ] as $axis ) {
                $data['image_position_' . $axis] = array_key_exists( 'image_position', $item )
                    ? round( (float) $item['image_position'][$axis], 2 )
                    : ( $identity_changed ? 50.00 : (float) $old_value( 'image_position_' . $axis, 50.00 ) );
            }
            if ( ! $item_id ) {
                $data['slug'] = IARF_LMS_Permalink_Service::unique_syllabus_slug( $course_id, $data['title'] );
            }

            $generate_zoom = array_key_exists( 'generate_zoom', $item )
                ? (bool) $item['generate_zoom']
                : ! empty( $data['zoom_meeting_id'] );
            if ( array_key_exists( 'generate_zoom', $item ) ) $data['zoom_mode'] = $generate_zoom ? 'generated' : 'none';

            if ( !empty($item['manual_zoom_url']) ) {
                $data['zoom_mode'] = 'manual';
                $data['zoom_join_url'] = esc_url_raw($item['manual_zoom_url']);
                $data['zoom_passcode'] = !empty($item['manual_zoom_passcode']) ? sanitize_text_field($item['manual_zoom_passcode']) : '';
                $data['zoom_meeting_id'] = '';
            } else {
                // If it was explicitly disconnected via the UI. The snapshot
                // merge always carries an empty zoom_meeting_id, so a pending
                // generate_zoom request must win over this empty-string state.
                if ( isset($item['zoom_meeting_id']) && $item['zoom_meeting_id'] === '' && empty( $item['generate_zoom'] ) ) {
                    $data['zoom_mode'] = 'none';
                    $data['zoom_join_url'] = '';
                    $data['zoom_passcode'] = '';
                    $data['zoom_meeting_id'] = '';
                }
                // Explicitly disabling generated Zoom also disconnects it.
                elseif ( array_key_exists( 'generate_zoom', $item ) && false === $item['generate_zoom'] ) {
                    $data['zoom_mode'] = 'none';
                    $data['zoom_join_url'] = '';
                    $data['zoom_passcode'] = '';
                    $data['zoom_meeting_id'] = '';
                }
            }

            // Save
            $is_new = false;
            $is_reschedule = false;
            $old_date = null;

            if ( $item_id ) {
                $old_date = $old_item->start_date;
                $updated = $wpdb->update($wpdb->prefix . 'iarf_lms_syllabus', $data, ['id' => $item_id, 'course_id' => $course_id]);
                if ( false === $updated ) return new WP_Error( 'syllabus_update_failed', 'Could not update a syllabus item.', [ 'status' => 500, 'syllabus_id' => $item_id ] );

                if ( !empty($item['notify_changes']) && $course->type !== 'self-paced' && !empty($data['start_date']) ) {
                    if ( empty($old_date) || $old_date !== $data['start_date'] ) $is_reschedule = true;
                }
            } else {
                $inserted = $wpdb->insert($wpdb->prefix . 'iarf_lms_syllabus', $data);
                if ( false === $inserted ) return new WP_Error( 'syllabus_create_failed', 'Could not create a syllabus item.', [ 'status' => 500, 'title' => $data['title'] ] );
                $item_id = (int) $wpdb->insert_id;
                if ( $item_id <= 0 ) return new WP_Error( 'syllabus_create_failed', 'Could not confirm a syllabus item ID.', [ 'status' => 500, 'title' => $data['title'] ] );
                $is_new = true;
                $inserted_ids[] = [ 'id' => (int) $item_id, 'parent_id' => (int) $parent_id ];
            }

            if ( $is_new ) {
                if ( $course->type === 'self-paced' ) $notification_events[] = ['type' => 'new_lesson', 'title' => $data['title']];
                elseif ( !empty($data['start_date']) ) $notification_events[] = ['type' => 'new_session', 'title' => $data['title'], 'date' => $data['start_date']];
            } elseif ( $is_reschedule ) {
                $notification_events[] = ['type' => 'scheduled', 'title' => $data['title'], 'date' => $data['start_date']];
            }

            if ( array_key_exists( 'contributors', $item ) ) {
                $contributors_saved = $contributor_service->save_for_syllabus( $course_id, $item_id, $item['contributors'], false );
                if ( is_wp_error( $contributors_saved ) ) return $contributors_saved;
            }

            // Attachments
            if ( isset($item['attachments']) && is_array($item['attachments']) ) {
                $attachment_result = $this->replace_attachments_for_scope( $course_id, $item_id, $item['attachments'] );
                if ( is_wp_error( $attachment_result ) ) return $attachment_result;
            }
            return $item_id;
        };

        // Execution Loop
        foreach ($items as $index => $item) {
            $parent_id = $process_item($item, 0, $index);
            if ( is_wp_error( $parent_id ) ) return $parent_id;
            if (!empty($item['occurrences']) && is_array($item['occurrences'])) {
                foreach ($item['occurrences'] as $sub_index => $sub_item) {
                    $occurrence_id = $process_item($sub_item, $parent_id, $sub_index);
                    if ( is_wp_error( $occurrence_id ) ) return $occurrence_id;
                }
            }
        }

        // Global Materials
        $global_result = $this->replace_attachments_for_scope( $course_id, 0, $course_materials );
        if ( is_wp_error( $global_result ) ) return $global_result;

        // Library, calendar, Zoom and participant notifications are reconciled
        // only after an explicit candidate publication request.

        return true;
    }

    /** Whether any top-level item carries a non-null session header layout. */
    private function syllabus_header_layout_needs_column( $items ) {
        foreach ( (array) $items as $item ) {
            if ( is_array( $item ) && array_key_exists( 'header_layout', $item ) && null !== $item['header_layout'] ) return true;
        }
        return false;
    }

    /** Validate explicit syllabus policies and report whether any were supplied. */
    private function validate_syllabus_recording_plan_values( $items ) {
        $found = false;
        $validate = function( $item ) use ( &$validate, &$found ) {
            if ( ! is_array( $item ) ) return true;
            if ( array_key_exists( 'recording_plan', $item ) ) {
                $found = true;
                if ( ! is_string( $item['recording_plan'] ) || ! in_array( $item['recording_plan'], IARF_LMS_Recording_Plan::ITEM_VALUES, true ) ) {
                    return new WP_Error( 'invalid_recording_plan', 'recording_plan must be inherit, planned, or not_planned.', [ 'status' => 400, 'field' => 'recording_plan' ] );
                }
            }
            foreach ( (array) ( $item['occurrences'] ?? [] ) as $occurrence ) {
                $result = $validate( $occurrence );
                if ( is_wp_error( $result ) ) return $result;
            }
            return true;
        };
        foreach ( (array) $items as $item ) {
            $result = $validate( $item );
            if ( is_wp_error( $result ) ) return $result;
        }
        return $found;
    }

	/**
	 * Check the bounded physical schema once per request for recording-plan writes.
	 *
	 * @param string $table_suffix Fixed recording-plan table suffix.
	 * @return bool Whether a clean metadata query proves the column present.
	 */
	private function has_recording_plan_column( $table_suffix ) {
		if ( array_key_exists( $table_suffix, $this->recording_plan_columns ) ) {
			return $this->recording_plan_columns[ $table_suffix ];
		}
		global $wpdb;
		$supported = false;
		$table     = $wpdb->prefix . $table_suffix;
		try {
			$wpdb->last_error = '';
			$column           = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'recording_plan' ) );
			// Capture diagnostics after the native query has changed public wpdb state.
			$diagnostics = get_object_vars( $wpdb );
			$supported   = 'recording_plan' === $column && '' === (string) ( $diagnostics['last_error'] ?? '' );
		} catch ( Throwable $error ) {
			$supported = false;
		}
		$this->recording_plan_columns[ $table_suffix ] = $supported;
		return $supported;
	}

    /** Complete ordered replacement that preserves stable attachment IDs. */
    private function replace_attachments_for_scope( $course_id, $syllabus_id, $attachments ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_attachments';
        $wpdb->last_error = '';
        $existing_rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This method fixes the table to the WordPress prefix plus iarf_lms_attachments; scope values are bound.
            "SELECT * FROM {$table} WHERE course_id = %d AND syllabus_id = %d ORDER BY sort_order ASC, id ASC",
            $course_id,
            $syllabus_id
        ), OBJECT_K );
        if ( ! is_array( $existing_rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'course_material_read_failed', 'Could not check existing course materials.', [ 'status' => 503, 'syllabus_id' => (int) $syllabus_id ] );
        }

        $kept = [];
        foreach ( array_values( (array) $attachments ) as $index => $attachment ) {
            $attachment = (array) $attachment;
            $attachment_id = (int) ( $attachment['id'] ?? 0 );
            $old = $attachment_id && isset( $existing_rows[ $attachment_id ] ) ? $existing_rows[ $attachment_id ] : null;
            if ( $attachment_id && ! $old ) {
                return new WP_Error( 'foreign_attachment_id', 'A material does not belong to this course location.', [ 'status' => 400, 'attachment_id' => $attachment_id, 'syllabus_id' => (int) $syllabus_id ] );
            }
            $saved_id = $this->persist_attachment_for_scope( $course_id, $syllabus_id, $attachment, $old, $index );
            if ( is_wp_error( $saved_id ) ) return $saved_id;
            $kept[] = (int) $saved_id;
        }

        $removed = array_values( array_diff( array_map( 'intval', array_keys( $existing_rows ) ), $kept ) );
        if ( $removed ) {
            if ( false === $this->delete_media_tracks_for_entities( $course_id, 'attachment', $removed ) ) {
                return new WP_Error( 'course_material_update_failed', 'Could not detach media tracks for omitted course materials.', [ 'status' => 500, 'syllabus_id' => (int) $syllabus_id ] );
            }
            $placeholders = implode( ',', array_fill( 0, count( $removed ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed attachments table and generated %d list; the array binds two scope values and every integer ID.
            $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE course_id = %d AND syllabus_id = %d AND id IN ({$placeholders})", array_merge( [ $course_id, $syllabus_id ], $removed ) ) );
            if ( false === $deleted || ! empty( $wpdb->last_error ) ) return new WP_Error( 'course_material_update_failed', 'Could not remove omitted course materials.', [ 'status' => 500, 'syllabus_id' => (int) $syllabus_id ] );
        }
        return true;
    }

    /**
     * Persist one attachment row after canonical admission.
     *
     * @param int        $course_id Course ID.
     * @param int        $syllabus_id Exact course or syllabus scope.
     * @param array      $attachment Validated writable attachment.
     * @param object|null $old_attachment Existing exact-scope row.
     * @param int        $sort_order Stable or append position.
     * @return int|WP_Error Saved attachment ID.
     */
    private function persist_attachment_for_scope( $course_id, $syllabus_id, array $attachment, $old_attachment = null, $sort_order = 0, $field_mask = null ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_attachments';
        $attachment_id = (int) ( $attachment['id'] ?? 0 );
        $old = $old_attachment;
        if ( $old ) {
            if ( $attachment_id < 1
                || (int) ( $old->id ?? 0 ) !== $attachment_id
                || (int) ( $old->course_id ?? 0 ) !== (int) $course_id
                || (int) ( $old->syllabus_id ?? -1 ) !== (int) $syllabus_id ) {
                return new WP_Error( 'foreign_attachment_id', 'A material does not belong to this course location.', [ 'status' => 400, 'attachment_id' => $attachment_id, 'syllabus_id' => (int) $syllabus_id ] );
            }
        } elseif ( $attachment_id > 0 ) {
            return new WP_Error( 'foreign_attachment_id', 'A material does not belong to this course location.', [ 'status' => 400, 'attachment_id' => $attachment_id, 'syllabus_id' => (int) $syllabus_id ] );
        }

        $focused_fields = $old && is_array( $field_mask ) ? array_fill_keys( $field_mask, true ) : null;
        $data = [];
        $document_options = [];
        $library_sync_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( $attachment, $old, 'library_sync_mode' );
        if ( is_wp_error( $library_sync_mode ) ) return $library_sync_mode;
        $library_item_id = max( 0, (int) ( array_key_exists( 'library_item_id', $attachment ) ? $attachment['library_item_id'] : ( $old->library_item_id ?? 0 ) ) );

        if ( null !== $focused_fields ) {
            unset( $focused_fields['id'] );
            $old_library_item_id = max( 0, (int) ( $old->library_item_id ?? 0 ) );
            $library_item_changed = $library_item_id !== $old_library_item_id;
            if ( isset( $focused_fields['library_item_id'] ) ) {
                $data['library_item_id'] = $library_item_id;
            }
            if ( isset( $focused_fields['library_sync_mode'] ) ) {
                $data['library_sync_mode'] = $library_sync_mode;
            }
            if ( isset( $focused_fields['title'] ) ) {
                $data['custom_title'] = sanitize_text_field( (string) $attachment['title'] );
            }
            if ( isset( $focused_fields['description'] ) ) {
                $data['description'] = wp_kses_post( (string) $attachment['description'] );
            }

            $url = (string) ( $old->url ?? '' );
            $url_changed = false;
            if ( isset( $focused_fields['url'] ) ) {
                $url = esc_url_raw( (string) $attachment['url'] );
                if ( $this->is_derived_attachment_download_url( $url, $course_id, $attachment_id ) ) {
                    // A request-time delivery URL is not editable source metadata and must never be persisted.
                    $url = '';
                }
                $data['url'] = $url;
                $url_changed = $url !== (string) ( $old->url ?? '' );
            }
            if ( $library_item_changed || $url_changed ) {
                // Changing only a Library binding cannot convert an existing
                // document into a link just because a stale URL mirror exists.
                // A deliberate URL edit is the source of external-link intent.
                $data['context'] = $url_changed
                    ? ( '' !== $url && 'owned' === $library_sync_mode ? 'link' : 'resource' )
                    : ( 'linked' === $library_sync_mode ? 'resource' : (string) ( $old->context ?? 'resource' ) );
            }

            if ( isset( $focused_fields['document_options'] ) ) {
                $document_options = IARF_LMS_Document_Resource_Resolver::normalize_options( $attachment['document_options'], $library_item_id );
                if ( is_wp_error( $document_options ) ) return $document_options;
                $document_options_schema = $this->checked_document_options_schema();
                if ( is_wp_error( $document_options_schema ) ) return $document_options_schema;
                if ( $document_options && ! $document_options_schema ) {
                    return new WP_Error( 'document_options_schema_pending', 'Curated document alternatives require the pending LMS schema migration.', [ 'status' => 409 ] );
                }
                if ( $document_options_schema ) {
                    $data['document_options'] = IARF_LMS_Document_Resource_Resolver::encode_stored_options( $document_options );
                }
            }

            if ( isset( $focused_fields['reading_starts'] ) ) {
                $reading_starts = $attachment['reading_starts'];
                if ( ! is_array( $reading_starts ) ) {
                    return new WP_Error( 'invalid_reading_starts', 'Reading starts must be an array.', [ 'status' => 400 ] );
                }
                $has_reading_starts_schema = $this->attachment_supports_reading_starts();
                if ( is_wp_error( $has_reading_starts_schema ) ) return $has_reading_starts_schema;
                if ( $reading_starts ) {
                    if ( ! $has_reading_starts_schema ) {
                        return new WP_Error( 'resource_reading_starts_schema_pending', 'Reading starts require the controlled LMS schema migration.', [ 'status' => 409 ] );
                    }
                    if ( ! class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
                        return new WP_Error( 'reading_starts_service_unavailable', 'The Library navigation service is unavailable.', [ 'status' => 503 ] );
                    }
                    $reading_start_attachment = [
                        'id' => $attachment_id,
                        'course_id' => (int) $course_id,
                        'syllabus_id' => (int) $syllabus_id,
                        'library_item_id' => $library_item_id,
                        'library_sync_mode' => $library_sync_mode,
                        'document_options' => is_array( $attachment['document_options'] ?? null ) ? $attachment['document_options'] : [],
                    ];
                    $resolved_reading_starts = IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( $reading_starts, $reading_start_attachment, (int) $course_id );
                    if ( is_wp_error( $resolved_reading_starts ) ) return $resolved_reading_starts;
                    $encoded_reading_starts = IARF_LMS_Resource_Reading_Start_Service::encode( $resolved_reading_starts );
                    if ( is_wp_error( $encoded_reading_starts ) ) return $encoded_reading_starts;
                    if ( ! is_string( $encoded_reading_starts ) || '' === $encoded_reading_starts ) {
                        return new WP_Error( 'reading_starts_encode_failed', 'The resolved reading starts could not be stored.', [ 'status' => 503 ] );
                    }
                    $data['reading_starts'] = $encoded_reading_starts;
                } elseif ( $has_reading_starts_schema ) {
                    $data['reading_starts'] = null;
                }
            }

            $admission_options = isset( $focused_fields['document_options'] ) ? $document_options : [];
            if ( $library_item_changed || $admission_options ) {
                $reference_admission = IARF_LMS_Library_Attachment_Reference_Admission::admit(
                    [ 'library_item_id' => $library_item_id ],
                    $admission_options
                );
                if ( is_wp_error( $reference_admission ) ) return $reference_admission;
            }
        } else {
            $value = static function( $field, $default = '' ) use ( $attachment, $old ) {
                if ( array_key_exists( $field, $attachment ) ) return $attachment[ $field ];
                return $old && isset( $old->{$field} ) ? $old->{$field} : $default;
            };
            // Typed tracks own material media. Whole-list writes retain their established full-row normalization behavior.
            $url = esc_url_raw( (string) $value( 'url', '' ) );
            if ( $attachment_id && $this->is_derived_attachment_download_url( $url, $course_id, $attachment_id ) ) {
                // A request-time delivery URL is not editable source metadata and must never be persisted.
                $url = '';
            }
            $context = sanitize_key( (string) $value( 'context', 'resource' ) ) ?: 'resource';
            if ( ! array_key_exists( 'context', $attachment ) && '' !== $url && 'owned' === $library_sync_mode
                && ( ! $old || $url !== (string) ( $old->url ?? '' ) ) ) {
                $context = 'link';
            }
            if ( array_key_exists( 'document_options', $attachment ) ) {
                $document_options = IARF_LMS_Document_Resource_Resolver::normalize_options( $attachment['document_options'], $library_item_id );
                if ( is_wp_error( $document_options ) ) return $document_options;
            } elseif ( $old && isset( $old->document_options ) ) {
                $document_options = IARF_LMS_Document_Resource_Resolver::normalize_options(
                    IARF_LMS_Document_Resource_Resolver::decode_stored_options( $old->document_options ),
                    $library_item_id
                );
                if ( is_wp_error( $document_options ) ) return $document_options;
            }
            $document_options_schema = $this->checked_document_options_schema();
            if ( is_wp_error( $document_options_schema ) ) return $document_options_schema;
            if ( $document_options && ! $document_options_schema ) {
                return new WP_Error( 'document_options_schema_pending', 'Curated document alternatives require the pending LMS schema migration.', [ 'status' => 409 ] );
            }

            $data = [
                'course_id' => (int) $course_id,
                'syllabus_id' => (int) $syllabus_id,
                'library_item_id' => $library_item_id,
                'library_sync_mode' => $library_sync_mode,
                'sort_order' => (int) $sort_order,
                'url' => $url,
                'context' => $context,
                'custom_title' => sanitize_text_field( (string) ( array_key_exists( 'title', $attachment ) ? $attachment['title'] : $value( 'custom_title', '' ) ) ),
                'description' => wp_kses_post( (string) $value( 'description', '' ) ),
            ];
            if ( $document_options_schema ) {
                $data['document_options'] = IARF_LMS_Document_Resource_Resolver::encode_stored_options( $document_options );
            }
            if ( array_key_exists( 'reading_starts', $attachment ) ) {
                $reading_starts = $attachment['reading_starts'];
                if ( ! is_array( $reading_starts ) ) {
                    return new WP_Error( 'invalid_reading_starts', 'Reading starts must be an array.', [ 'status' => 400 ] );
                }
                $has_reading_starts_schema = $this->attachment_supports_reading_starts();
                if ( is_wp_error( $has_reading_starts_schema ) ) return $has_reading_starts_schema;
                if ( $reading_starts ) {
                    if ( ! $has_reading_starts_schema ) {
                        return new WP_Error( 'resource_reading_starts_schema_pending', 'Reading starts require the controlled LMS schema migration.', [ 'status' => 409 ] );
                    }
                    if ( ! class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
                        return new WP_Error( 'reading_starts_service_unavailable', 'The Library navigation service is unavailable.', [ 'status' => 503 ] );
                    }
                    $reading_start_attachment = [
                        'id' => $attachment_id,
                        'course_id' => (int) $course_id,
                        'syllabus_id' => (int) $syllabus_id,
                        'library_item_id' => $library_item_id,
                        'library_sync_mode' => $library_sync_mode,
                        'document_options' => $document_options,
                    ];
                    $resolved_reading_starts = IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( $reading_starts, $reading_start_attachment, (int) $course_id );
                    if ( is_wp_error( $resolved_reading_starts ) ) return $resolved_reading_starts;
                    $encoded_reading_starts = IARF_LMS_Resource_Reading_Start_Service::encode( $resolved_reading_starts );
                    if ( is_wp_error( $encoded_reading_starts ) ) return $encoded_reading_starts;
                    if ( ! is_string( $encoded_reading_starts ) || '' === $encoded_reading_starts ) {
                        return new WP_Error( 'reading_starts_encode_failed', 'The resolved reading starts could not be stored.', [ 'status' => 503 ] );
                    }
                    $data['reading_starts'] = $encoded_reading_starts;
                } elseif ( $has_reading_starts_schema ) {
                    $data['reading_starts'] = null;
                }
            }

            $reference_admission = IARF_LMS_Library_Attachment_Reference_Admission::admit( $data, $document_options );
            if ( is_wp_error( $reference_admission ) ) return $reference_admission;
        }

        $wpdb->last_error = '';
        if ( $old && null !== $focused_fields && ! $data ) {
            return $attachment_id;
        }
        $saved = $old
            ? $wpdb->update( $table, $data, [ 'id' => $attachment_id, 'course_id' => $course_id, 'syllabus_id' => $syllabus_id ] )
            : $wpdb->insert( $table, $data );
        if ( false === $saved || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'course_material_update_failed', 'Could not save a course material.', [ 'status' => 500, 'attachment_id' => $attachment_id, 'syllabus_id' => (int) $syllabus_id ] );
        }
        $saved_id = $old ? $attachment_id : (int) $wpdb->insert_id;
        if ( $saved_id < 1 ) {
            return new WP_Error( 'course_material_update_failed', 'Could not confirm a course material ID.', [ 'status' => 500, 'attachment_id' => $attachment_id, 'syllabus_id' => (int) $syllabus_id ] );
        }
        return $saved_id;
    }

    /** Delete only local track references; provider bytes remain Library-owned. */
    private function delete_media_tracks_for_entities( $course_id, $entity_type, $entity_ids ) {
        global $wpdb;
        $entity_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $entity_ids ) ) ) );
        if ( ! $entity_ids ) return true;
        $wpdb->last_error = '';
        $placeholders = implode( ',', array_fill( 0, count( $entity_ids ), '%d' ) );
        $args = array_merge( [ (int) $course_id, sanitize_key( $entity_type ) ], $entity_ids );
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The array binds the two scope values plus every ID in the generated %d list.
        $track_ids = $wpdb->get_col( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only internally generated %d placeholders are interpolated; all values are bound through $args.
            "SELECT id FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE course_id = %d AND entity_type = %s AND entity_id IN ({$placeholders})",
            $args
        ) );
        if ( ! is_array( $track_ids ) || ! empty( $wpdb->last_error ) ) return false;
        if ( $track_ids ) {
            $track_ids = array_map( 'intval', $track_ids );
            $track_placeholders = implode( ',', array_fill( 0, count( $track_ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The generated %d list matches the bound integer track IDs; the table is fixed.
            if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}iarf_lms_media_sources WHERE track_id IN ({$track_placeholders})", $track_ids ) ) ) return false;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The generated %d list matches the bound integer track IDs; the table is fixed.
            if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE id IN ({$track_placeholders})", $track_ids ) ) ) return false;
        }
        return true;
    }

    /**
     * Whether the additive document_options column exists. Reads tolerate its
     * absence (legacy rows); writes carrying alternatives fail closed until
     * the controlled migration adds it.
     * @internal Public only for existing internal CourseService delegation; not a route.
     */
    public function attachment_supports_document_options() {
        $supported = $this->checked_document_options_schema();
        return ! is_wp_error( $supported ) && $supported;
    }

    /** Read document-options schema state without treating a failed read as absence. */
    private function checked_document_options_schema() {
        if ( null !== $this->document_options_schema_supported ) return $this->document_options_schema_supported;
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'get_col' ) ) {
            return new WP_Error( 'document_options_schema_unavailable', 'The course resource schema could not be checked.', [ 'status' => 503 ] );
        }
        $wpdb->last_error = '';
        $table = $wpdb->prefix . 'iarf_lms_attachments';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema inspection uses only the WordPress prefix and a fixed attachments table suffix, with no request input.
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        if ( ! is_array( $columns ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'document_options_schema_unavailable', 'The course resource schema could not be checked.', [ 'status' => 503 ] );
        }
        $this->document_options_schema_supported = in_array( 'document_options', $columns, true );
        return $this->document_options_schema_supported;
    }

    /** Whether the additive reading_starts column has been installed. */
    private function attachment_supports_reading_starts() {
        if ( null !== $this->reading_starts_schema_supported ) return $this->reading_starts_schema_supported;
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'get_col' ) ) {
            return new WP_Error( 'resource_reading_starts_schema_unavailable', 'The course resource schema could not be checked.', [ 'status' => 503 ] );
        }
        $wpdb->last_error = '';
        $table = $wpdb->prefix . 'iarf_lms_attachments';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema inspection uses only the WordPress prefix and a fixed attachments table suffix, with no request input.
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        if ( ! is_array( $columns ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'resource_reading_starts_schema_unavailable', 'The course resource schema could not be checked.', [ 'status' => 503 ] );
        }
        $this->reading_starts_schema_supported = in_array( 'reading_starts', $columns, true );
        return $this->reading_starts_schema_supported;
    }
}
