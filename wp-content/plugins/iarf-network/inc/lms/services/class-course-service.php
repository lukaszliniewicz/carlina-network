<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-projection-service.php';
require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';
require_once __DIR__ . '/class-iarf-lms-syllabus-download-source.php';
require_once __DIR__ . '/class-catalogue-presentation.php';
require_once __DIR__ . '/class-lms-connections.php';
require_once __DIR__ . '/class-document-resource-resolver.php';
require_once __DIR__ . '/class-course-library-import-service.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-course-publication-integration-service.php';
require_once __DIR__ . '/class-course-deletion-service.php';
require_once __DIR__ . '/class-course-draft-write-service.php';
require_once __DIR__ . '/class-syllabus-write-snapshot.php';
require_once __DIR__ . '/class-unit-progression.php';

class IARF_Course_Service {
    private $publication_warning = null;
    private $projection_service = null;
    private $publication_integration_service = null;
    private $draft_write_service = null;
    private $library_import_service = null;

    /** @return IARF_LMS_Course_Draft_Write_Service */
    private function draft_write_service() {
        if ( null === $this->draft_write_service ) {
            $this->draft_write_service = new IARF_LMS_Course_Draft_Write_Service();
        }
        return $this->draft_write_service;
    }

    /** @return IARF_LMS_Course_Library_Import_Service */
    private function library_import_service() {
        if ( null === $this->library_import_service ) {
            $this->library_import_service = new IARF_LMS_Course_Library_Import_Service(
                function () {
                    return $this->attachment_supports_document_options();
                }
            );
        }
        return $this->library_import_service;
    }

    private function projection_service() {
        if ( null === $this->projection_service ) {
            $this->projection_service = new IARF_LMS_Course_Projection_Service();
        }
        return $this->projection_service;
    }
    /** @return IARF_LMS_Course_Publication_Integration_Service */
    private function publication_integration_service() {
        if ( null === $this->publication_integration_service ) {
            $this->publication_integration_service = new IARF_LMS_Course_Publication_Integration_Service( [ $this, 'get_course_record' ] );
        }
        return $this->publication_integration_service;
    }

    public static function calendar_rows_for_courses( array $course_ids, $from_mysql, $to_mysql ) {
        return IARF_LMS_Course_Projection_Service::calendar_rows_for_courses( $course_ids, $from_mysql, $to_mysql );
    }

    public static function reminder_enabled_course_ids( array $course_ids ) {
        return IARF_LMS_Course_Projection_Service::reminder_enabled_course_ids( $course_ids );
    }

    public function get_courses( $scope, $user_id, array $options = [], ?array &$course_records = null ) {
        if ( null !== $course_records ) $course_records = [];
        $courses = $this->projection_service()->get_courses( $scope, $user_id, $options, $course_records );
        if ( ! is_array( $courses ) ) return $courses;
        $overrides = IARF_LMS_Catalogue_Presentation::overrides();
        foreach ( $courses as $key => $course ) $courses[ $key ] = IARF_LMS_Catalogue_Presentation::annotate( $course, $overrides );
        return $courses;
    }

    public function get_course( $course_identifier, $user_id, $view = '', $language = '', $with_share_links = false ) {
        return IARF_LMS_Catalogue_Presentation::annotate( $this->projection_service()->get_course( $course_identifier, $user_id, $view, $language, $with_share_links ) );
    }

    public function create_course( $params, $actor_user_id = null ) {
        global $wpdb;
        $validation = $this->validate_course_params( $params, true );
        if ( is_wp_error( $validation ) ) return $validation;

        $data = $this->prepare_course_data($params);
        if ( ! array_key_exists( 'recording_plan', $data ) ) {
            $data['recording_plan'] = IARF_LMS_Recording_Plan::site_default();
        }
        if ( ! array_key_exists( 'image_position_x', $data ) ) {
            $data['image_position_x'] = 50.00;
            $data['image_position_y'] = 50.00;
        }
        if ( ! array_key_exists( 'catalogue_image_position_x', $data ) ) {
            // A new course starts with the catalogue crop matching its cover
            // crop; the two stored positions diverge independently afterwards.
            $data['catalogue_image_position_x'] = $data['image_position_x'];
            $data['catalogue_image_position_y'] = $data['image_position_y'];
        }
        $data['source_language'] = IARF_LMS_Localization_Service::normalize_language( $params['source_language'] ?? 'en' ) ?: 'en';
        if ( ! ( new IARF_LMS_Localization_Service() )->language_exists( $data['source_language'] ) ) {
            return new WP_Error( 'invalid_source_language', 'source_language must be an enabled language from the shared content registry.', [ 'status' => 400 ] );
        }
        if ( array_intersect( [ 'image_attachment_id', 'image_url', 'catalogue_image_attachment_id', 'catalogue_image_url', 'instructor_image_attachment_id' ], array_keys( $data ) ) ) {
            $image_admission = IARF_LMS_Course_Image_Import_Service::admit_course_image_changes(
                (object) [],
                (object) $data,
                null === $actor_user_id ? get_current_user_id() : (int) $actor_user_id
            );
            if ( is_wp_error( $image_admission ) ) return $image_admission;
        }
        // First publication always goes through the candidate gate.
        if ( ( $data['status'] ?? 'draft' ) === 'published' ) $data['status'] = 'draft';
        $lifecycle_transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
        $transaction_started = $lifecycle_transaction->start( 'create' );
        if ( is_wp_error( $transaction_started ) ) return $transaction_started;

        $course_id = null;
        try {
			$contributors            = array_key_exists( 'contributors', $params ) ? $params['contributors'] : array();
			$organisers              = array_key_exists( 'organisers', $params ) ? $params['organisers'] : $this->default_organisers();
			$contributor_service     = new IARF_LMS_Contributor_Service();
			$classification_profiles = $contributor_service->admit_course_profiles( $contributors, $organisers );
			if ( is_wp_error( $classification_profiles ) ) {
				$rollback_ok = $lifecycle_transaction->rollback();
				return $rollback_ok ? $classification_profiles : $this->course_error_with_rollback_failure( $classification_profiles );
			}
            $data['slug'] = IARF_LMS_Permalink_Service::unique_course_slug( $params['title'] );

            $wpdb->last_error = '';
            $wpdb->insert_id  = 0;
            try {
                $data += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
                $inserted = $wpdb->insert( $wpdb->prefix . 'iarf_lms_courses', $data );
            } catch ( Throwable $error ) {
                $inserted = null;
            }
            $has_diagnostic = '' !== $wpdb->last_error;
            $course_id      = $this->positive_course_insert_id( $wpdb->insert_id );

            if ( 1 !== $inserted || $has_diagnostic || null === $course_id ) {
                $rollback_ok             = $lifecycle_transaction->rollback();
                $definite_insert_failure = false === $inserted && ! $has_diagnostic;
                $error_data              = [ 'status' => $definite_insert_failure && $rollback_ok ? 500 : 503 ];
                if ( ! $definite_insert_failure || ! $rollback_ok ) {
                    $error_data['retryable']               = false;
                    $error_data['reconciliation_required'] = true;
                }
                if ( null !== $course_id ) $error_data['course_id'] = $course_id;
                if ( ! $rollback_ok ) $error_data['rollback_failed'] = true;

                return new WP_Error( 'course_create_failed', 'Could not create course.', $error_data );
            }

            $relationship_result = $contributor_service->save_for_course( $course_id, $contributors, $organisers, false, $classification_profiles );
            if ( is_wp_error( $relationship_result ) ) {
                $rollback_ok = $lifecycle_transaction->rollback();
                return $rollback_ok ? $relationship_result : $this->course_error_with_rollback_failure( $relationship_result );
            }

            if ( ! $lifecycle_transaction->commit() ) {
                $rollback_ok = $lifecycle_transaction->rollback();
                $error_data = [
                    'status'                  => 503,
                    'retryable'               => false,
                    'reconciliation_required' => true,
                    'course_id'               => $course_id,
                ];
                if ( ! $rollback_ok ) $error_data['rollback_failed'] = true;
                return new WP_Error( 'course_create_failed', 'Could not confirm the course creation.', $error_data );
            }
        } catch ( Throwable $error ) {
            $rollback_ok = $lifecycle_transaction->rollback();
            $error_data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ];
            if ( null !== $course_id ) $error_data['course_id'] = $course_id;
            if ( ! $rollback_ok ) $error_data['rollback_failed'] = true;
            return new WP_Error( 'course_create_failed', 'Could not create course.', $error_data );
        }
        /** Fires after a new course has been saved. */
        do_action( 'iarf_lms_course_created', (int) $course_id );

        return $course_id;
    }

    /** @param-out int|null $applied_content_revision */
    public function update_course( $id, $params, &$applied_content_revision = null, $actor_user_id = null ) {
        return $this->draft_write_service()->update_course( $id, $params, $applied_content_revision, $actor_user_id );
    }

    public function update_translation_source( $course_id, $entity_type, $entity_id, $params ) {
        return $this->draft_write_service()->update_translation_source( $course_id, $entity_type, $entity_id, $params );
    }

    public function get_publication_activity_id( $course_id ) {
        return function_exists( 'iarf_find_resource_activity_id' )
            ? iarf_find_resource_activity_id( 'new_course', (int) $course_id )
            : 0;
    }

    public function get_publication_warning() {
        if ( ! is_wp_error( $this->publication_warning ) ) return null;
        return [
            'code' => $this->publication_warning->get_error_code(),
            'message' => $this->publication_warning->get_error_message(),
        ];
    }

    private function ensure_course_publication_activity( $course_id, $params, $allow_creation = true, $published_snapshot = null ) {
        global $wpdb;

        $this->publication_warning = null;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, title, description, status, instructor_id, manager_user_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            (int) $course_id
        ) );
        if ( ! $course ) return 0;
        // The card shows published text only. Without a snapshot a published course reads its last published
        // revision here, and a course without one keeps the card it has: the working text is never used.
        if ( null === $published_snapshot && 'published' === (string) $course->status ) {
            $published_snapshot = class_exists( 'IARF_LMS_Publication_Service' )
                ? ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course_id )
                : null;
            if ( ! is_array( $published_snapshot ) ) return 0;
        }
        if ( null !== $published_snapshot ) {
            $published_course = is_array( $published_snapshot ) ? ( $published_snapshot['course'] ?? [] ) : [];
            if ( ! is_array( $published_course ) || (int) ( $published_course['id'] ?? 0 ) !== (int) $course_id ) {
                return new WP_Error( 'publication_activity_snapshot_mismatch', 'The published activity snapshot belongs to another course.' );
            }
            // A later draft can be saved after promotion but before this callback.
            $course->description = (string) ( $published_course['description'] ?? '' );
        }
        if ( $course->status !== 'published' ) {
            if ( function_exists( 'iarf_delete_resource_activities' ) ) {
                iarf_delete_resource_activities( 'new_course', (int) $course->id );
            }
            return 0;
        }
        if ( array_key_exists( 'publish_activity', $params ) && empty( $params['publish_activity'] ) ) return 0;
        $existing_activity_id = function_exists( 'iarf_find_resource_activity_id' )
            ? iarf_find_resource_activity_id( 'new_course', (int) $course->id )
            : 0;
        if ( ! $allow_creation && ! $existing_activity_id ) return 0;
        if ( ! function_exists( 'iarf_ensure_resource_activity' ) ) return 0;

        $actor_user_id = ( new IARF_LMS_Contributor_Service() )->public_actor_user_id( (int) $course->id );
        $activity_action = $actor_user_id && function_exists( 'bp_core_get_userlink' )
            ? sprintf(
                /* translators: %s: member display name link. */
                __( '%s published a new course.', 'iarf-network' ),
                bp_core_get_userlink( $actor_user_id )
            )
            : sprintf(
                /* translators: %s: short name of the organisation. */
                _x( '%s published a new course.', 'by the organisation', 'iarf-network' ),
                esc_html( iarf_network_short_name() )
            );
        $activity_id = $existing_activity_id;
        if ( $allow_creation ) {
            $activity_id = iarf_ensure_resource_activity( [
                'type' => 'new_course',
                'secondary_item_id' => (int) $course->id,
                'user_id' => $actor_user_id,
                'action' => $activity_action,
                'content' => $course->description,
                'component' => 'iarf_rich_media',
            ] );
        }
        if ( is_wp_error( $activity_id ) ) {
            $this->publication_warning = $activity_id;
            return $activity_id;
        }
        if ( function_exists( 'iarf_sync_resource_activity' ) ) {
            $sync_result = iarf_sync_resource_activity( 'new_course', (int) $course->id, [
                'content' => $course->description,
                'component' => 'iarf_rich_media',
                'user_id' => $actor_user_id,
                'action' => $activity_action,
            ] );
            if ( is_wp_error( $sync_result ) ) {
                $this->publication_warning = $sync_result;
                return $sync_result;
            }
        }
        return $activity_id;
    }

    public function resync_publication_activity( $course_id, $published_snapshot = null ) {
        return $this->ensure_course_publication_activity( (int) $course_id, [], true, $published_snapshot );
    }

    /** Update an existing course publication card without creating a new card. */
    public function sync_publication_activity( $course_id, $published_snapshot = null ) {
        return $this->ensure_course_publication_activity( (int) $course_id, [], false, $published_snapshot );
    }

    /** @internal Private compatibility bridge for existing CourseService callers. */
    private function validate_course_params( $params, $creating ) {
        return $this->draft_write_service()->validate_course_params( $params, $creating );
    }

    /** @internal Private compatibility bridge for existing CourseService callers. */
    private function prepare_course_data( $params ) {
        return $this->draft_write_service()->prepare_course_data( $params );
    }

    /** @internal Private compatibility bridge for existing CourseService callers. */
    private function course_image_identity( $course ) {
        return $this->draft_write_service()->course_image_identity( $course );
    }

    /** @internal Private compatibility bridge for existing CourseService callers. */
    private function course_catalogue_image_identity( $course ) {
        return $this->draft_write_service()->course_catalogue_image_identity( $course );
    }

    public function get_course_record( $course_id ) {
        global $wpdb;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            (int) $course_id
        ) );
        if ( $course ) {
            $course->access_mode = IARF_LMS_Access_Policy::normalize_access_mode( $course );
            $course->requires_enrollment = $course->access_mode === IARF_LMS_Access_Policy::ACCESS_ENROLLMENT ? 1 : 0;
            $course->hour_before_reminder = ! empty( $course->hour_before_reminder ) ? 1 : 0;
        }
        return $course;
    }

    /**
     * The languages in which this user reads one session or attachment as a
     * working reader, by the translation-access rules the course page uses
     * (assigned translator, declared reviewer, invitation, shared grant).
     *
     * @param object $course      Working course row.
     * @param int    $course_id   Course identifier.
     * @param int    $user_id     Reader.
     * @param string $entity_type 'syllabus' or 'attachment'.
     * @param int    $entity_id   Session row or attachment identifier.
     * @return string[] Language codes the reader may read that entity in.
     */
    private function working_read_languages( $course, $course_id, $user_id, $entity_type, $entity_id ) {
        if ( ! class_exists( 'IARF_LMS_Translation_Access' ) || (int) $user_id < 1 ) {
            return array();
        }
        $languages = array();
        foreach ( IARF_LMS_Translation_Access::read_languages( $course_id, $user_id, $course ) as $language ) {
            if ( IARF_LMS_Translation_Access::can_read_entity( $user_id, $course_id, $language, $entity_type, $entity_id, $course ) ) {
                $languages[] = $language;
            }
        }
        return $languages;
    }

    /**
     * Keep the tracks in a language the working reader reads, plus the
     * course's source language, which every translator works from.
     *
     * @param array    $tracks    Media track rows.
     * @param string[] $languages Languages the reader reads the session in.
     * @param object   $course    Working course row.
     * @return array
     */
    private function tracks_in_working_languages( array $tracks, array $languages, $course ) {
        $allowed = $languages;
        $source  = IARF_LMS_Localization_Service::normalize_language( $course->source_language ?? '' );
        if ( '' !== $source ) {
            $allowed[] = $source;
        }
        return array_values(
            array_filter(
                $tracks,
                static function ( $track ) use ( $allowed ) {
                    return is_array( $track ) && in_array( IARF_LMS_Localization_Service::normalize_language( $track['language_code'] ?? '' ), $allowed, true );
                }
            )
        );
    }

    /**
     * Shared preview-intent resolution for child gates. Returns
     * ['is_preview'=>bool,'use_draft'=>bool] or WP_Error (unknown view or
     * unauthorized explicit preview, never a silent published fallback).
     */
    private function resolve_preview_for_child_read( $course, $user_id, $view ) {
        if ( ! class_exists( 'IARF_LMS_Course_Preview_Service' ) ) {
            $view = is_string( $view ) ? trim( $view ) : '';
            if ( '' !== $view ) return new WP_Error( 'invalid_view', 'Unknown course view.', [ 'status' => 400 ] );
            return [ 'is_preview' => false, 'use_draft' => false ];
        }
        $service = new IARF_LMS_Course_Preview_Service();
        $normalized = $service->normalize_view( $view );
        if ( is_wp_error( $normalized ) ) return $normalized;
        if ( ! $service->is_preview_request( $normalized ) ) return [ 'is_preview' => false, 'use_draft' => false ];
        $resolved = $service->resolve_for_read( $course, $user_id, $normalized );
        if ( is_wp_error( $resolved['error'] ) ) return $resolved['error'];
        return [ 'is_preview' => true, 'use_draft' => $resolved['use_draft'] ];
    }

	/**
	 * Return whether this child download must use the immutable published snapshot.
	 *
	 * @param object $course        Current course row.
	 * @param bool   $can_manage    Whether the caller manages the course.
	 * @param bool   $can_translate Whether the caller reads this entity's working materials.
	 * @param bool   $use_draft     Whether an authorized working preview was requested.
	 * @return bool Whether a published snapshot is required.
	 */
	private function download_requires_published_snapshot( $course, $can_manage, $can_translate, $use_draft ) {
		return ! $can_manage
			&& ! $can_translate
			&& ! $use_draft
			&& IARF_LMS_Access_Policy::is_published_lifecycle( $course )
			&& ! empty( $course->published_revision_id );
	}

	/**
	 * Read and validate the immutable snapshot envelope needed by one child download.
	 *
	 * @param int    $course_id Course identifier.
	 * @param string $section   Requested snapshot child section.
	 * @return array|null Valid snapshot, or null when it is unavailable or malformed.
	 */
	private function published_download_snapshot( $course_id, $section ) {
		global $wpdb;

		try {
			$snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course_id );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! empty( $wpdb->last_error ) ) {
			return null;
		}
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['course'] ) || ! is_array( $snapshot['course'] ) ) {
			return null;
		}

		$snapshot_course_id = $snapshot['course']['id'] ?? null;
		if ( ! $this->download_snapshot_id_matches( $snapshot_course_id, (int) $course_id ) ) {
			return null;
		}
		if ( ! array_key_exists( $section, $snapshot ) || ! is_array( $snapshot[ $section ] ) || ! array_is_list( $snapshot[ $section ] ) ) {
			return null;
		}
		foreach ( $snapshot[ $section ] as $row ) {
			if ( ! is_array( $row )
				|| 0 === $this->download_snapshot_positive_id( $row['id'] ?? null )
				|| ! $this->download_snapshot_id_matches( $row['course_id'] ?? null, (int) $course_id ) ) {
				return null;
			}
		}
		if ( array_key_exists( 'media_tracks', $snapshot ) && ( ! is_array( $snapshot['media_tracks'] ) || ! array_is_list( $snapshot['media_tracks'] ) ) ) {
			return null;
		}

		// Missing snapshot tracks provide no canonical attachment source.
		if ( ! array_key_exists( 'media_tracks', $snapshot ) ) {
			$snapshot['media_tracks'] = array();
		}
		return $snapshot;
	}

	/**
	 * Compare a serialized snapshot ID without accepting numeric-prefix values.
	 *
	 * @param mixed $value       Candidate snapshot identifier.
	 * @param int   $expected_id Expected course identifier.
	 * @return bool Whether the candidate matches the expected positive ID.
	 */
	private function download_snapshot_id_matches( $value, $expected_id ) {
		return $expected_id > 0 && $this->download_snapshot_positive_id( $value ) === $expected_id;
	}

	/**
	 * Parse a positive integer or decimal-string snapshot ID.
	 *
	 * @param mixed $value Candidate snapshot identifier.
	 * @return int Positive ID, or zero when the value is invalid.
	 */
	private function download_snapshot_positive_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) || '' === $value || ! ctype_digit( $value ) ) {
			return 0;
		}
		$normalized = ltrim( $value, '0' );
		if ( '' === $normalized ) {
			return 0;
		}
		$value_id = (int) $value;
		return $value_id > 0 && (string) $value_id === $normalized ? $value_id : 0;
	}

	/**
	 * Return a finite unavailable error for a required read boundary.
	 *
	 * @param string $message Finite unavailable message.
	 * @return WP_Error Download-unavailable response with HTTP 503.
	 */
	private function download_read_unavailable( $message ) {
		return new WP_Error( 'download_unavailable', $message, array( 'status' => 503 ) );
	}

	/**
	 * Read working tracks once, or return the already-validated snapshot tracks.
	 *
	 * @param int        $course_id          Course identifier.
	 * @param array|null $published_snapshot Valid published snapshot when applicable.
	 * @param string     $message            Finite unavailable message.
	 * @return array|WP_Error Ordered track list, or an unavailable error.
	 */
	private function download_media_tracks( $course_id, $published_snapshot = null, $message = 'This syllabus item is temporarily unavailable.' ) {
		global $wpdb;

		if ( is_array( $published_snapshot ) ) {
			return $published_snapshot['media_tracks'];
		}

		try {
			$tracks = ( new IARF_LMS_Localization_Service() )->get_media_tracks( (int) $course_id, true );
		} catch ( Throwable $error ) {
			return $this->download_read_unavailable( $message );
		}
		if ( ! empty( $wpdb->last_error ) || ! is_array( $tracks ) || ! array_is_list( $tracks ) ) {
			return $this->download_read_unavailable( $message );
		}
		return $tracks;
	}

	/**
	 * The locked-unit refusal for one download, or null when the unit is open.
	 *
	 * The published snapshot decides for published readers, the working rows
	 * otherwise, through the one progression service. Course-wide materials
	 * (no syllabus row) never lock.
	 *
	 * @param object     $course           Course row or snapshot course.
	 * @param int        $syllabus_id      Syllabus row the download sits on.
	 * @param int        $user_id          Current user identifier.
	 * @param bool       $bypass           Whether the caller bypasses locks.
	 * @param array|null $published_snapshot Valid published snapshot, when applicable.
	 * @param IARF_LMS_Share_Grant|null $share What the visitor's share links open, when they decide.
	 * @return WP_Error|null
	 */
	private function unit_lock_error_for_download( $course, $syllabus_id, $user_id, $bypass, $published_snapshot, $share = null ) {
		if ( $bypass || (int) $syllabus_id < 1 ) return null;
		global $wpdb;
		$course_id = (int) ( is_object( $course ) ? ( $course->id ?? 0 ) : ( $course['id'] ?? 0 ) );
		if ( is_array( $published_snapshot ) ) {
			$rows = (array) ( $published_snapshot['syllabus'] ?? array() );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id,parent_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id ASC,sort_order ASC,id ASC",
				$course_id
			), ARRAY_A );
			if ( ! is_array( $rows ) ) return $this->download_read_unavailable( 'This syllabus item is temporarily unavailable.' );
		}
		// No bypass given: the shared rule decides, so course staff who may not
		// edit download as they read.
		$assess = IARF_LMS_Unit_Progression::assess_for_course( $course, $user_id, $published_snapshot );
		$lock   = IARF_LMS_Unit_Progression::lock_for_row( $assess, $rows, (int) $syllabus_id );
		if ( null === $lock || ( $share && $share->lifts_lock( $syllabus_id, $lock ) ) ) return null;
		return IARF_LMS_Unit_Progression::locked_error( $lock, 403 );
	}

	/**
	 * Resolve the authorized download target for a course attachment.
	 *
	 * @param int   $course_id     Course identifier.
	 * @param int   $attachment_id Attachment identifier.
	 * @param int   $user_id       Current user identifier.
	 * @param array $args          Download arguments.
	 * @return array|WP_Error Download target or finite error.
	 */
	public function get_attachment_download_target( $course_id, $attachment_id, $user_id, $args = array() ) {
		global $wpdb;
		$course = $this->get_course_record( $course_id );
		if ( ! $course ) {
			return new WP_Error( 'not_found', 'Course not found.', array( 'status' => 404 ) );
		}
		$args    = (array) $args;
		$preview = $this->resolve_preview_for_child_read( $course, $user_id, $args['view'] ?? '' );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$can_manage                  = IARF_LMS_Access_Policy::can_manage( $course, $user_id );
		$can_translate               = ! $can_manage && array() !== $this->working_read_languages( $course, $course_id, $user_id, 'attachment', $attachment_id );
		$published_snapshot          = null;
		$published_snapshot_required = $this->download_requires_published_snapshot( $course, $can_manage, $can_translate, $preview['use_draft'] );
		if ( $published_snapshot_required ) {
			$published_snapshot = $this->published_download_snapshot( $course_id, 'attachments' );
			if ( is_array( $published_snapshot ) ) {
				// The snapshot does not know the revision that now points at it; the working row does.
				$published_revision_id = (int) $course->published_revision_id;
				$course = (object) $published_snapshot['course'];
				$course->published_revision_id = $published_revision_id;
			}
		}
		$share = null;
		if ( ! $can_translate && ! $preview['use_draft'] && ! IARF_LMS_Access_Policy::can_view_content( $course, $user_id ) ) {
			$share = IARF_LMS_Share_Access::grant_for( $course_id, $published_snapshot );
			if ( ! $share || ! $share->opens_attachment( $attachment_id ) ) {
				return new WP_Error( 'forbidden', 'You do not have access to this course material.', array( 'status' => $user_id ? 403 : 401 ) );
			}
		}
		if ( $preview['use_draft'] && ! $can_manage && ! $can_translate ) {
			// Preview grantees read the working draft through the same
			// learner-level resolver boundary as published readers.
			if ( ! IARF_LMS_Access_Policy::can_preview_draft( $course, $user_id ) ) {
				return new WP_Error( 'forbidden', 'You do not have access to this course material.', array( 'status' => $user_id ? 403 : 401 ) );
			}
		}
		if ( $published_snapshot_required && ! is_array( $published_snapshot ) ) {
			return $this->download_read_unavailable( 'This course material is temporarily unavailable.' );
		}

		$attachment = null;
		if ( $published_snapshot ) {
			foreach ( (array) ( $published_snapshot['attachments'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( (int) ( $row['id'] ?? 0 ) === (int) $attachment_id && (int) ( $row['course_id'] ?? 0 ) === (int) $course_id ) {
					$attachment = (object) $row;
					break;
				}
			}
		} else {
			$attachment = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}iarf_lms_attachments WHERE id = %d AND course_id = %d LIMIT 1",
					(int) $attachment_id,
					(int) $course_id
				)
			);
		}
		if ( ! $attachment ) {
			return new WP_Error( 'not_found', 'Course material not found.', array( 'status' => 404 ) );
		}

		$locked = $this->unit_lock_error_for_download(
			$course,
			(int) ( $attachment->syllabus_id ?? 0 ),
			(int) $user_id,
			$can_manage || $can_translate || ! empty( $preview['use_draft'] ),
			$published_snapshot,
			$share
		);
		if ( $locked ) return $locked;
		if ( $share ) {
			return $this->shared_download_target( $this->attachment_download_target( $course_id, $attachment_id, $published_snapshot ), $course_id );
		}

		// An explicit approved item (or requested document language) selects
		// through the one authoritative resolver that also feeds the reader.
		// resource_item_id only ever selects the approved primary or a listed
		// alternative; it can never override to an arbitrary version.
		$args                  = (array) $args;
		$resource_item_id      = (int) ( $args['resource_item_id'] ?? 0 );
		$raw_resource_language = trim( (string) ( $args['language'] ?? '' ) );
		$resource_language     = '' === $raw_resource_language ? '' : IARF_LMS_Localization_Service::normalize_language( $raw_resource_language );
		$media_tracks          = null;
		if ( $resource_item_id > 0 || '' !== $resource_language ) {
			if ( ! IARF_LMS_Document_Resource_Resolver::library_available() ) {
				if ( 0 < $resource_item_id && (int) ( $attachment->library_item_id ?? 0 ) !== $resource_item_id ) {
					return new WP_Error( 'document_unavailable', 'That document choice is currently unavailable.', array( 'status' => 404 ) );
				}
			} else {
				$media_tracks = $this->download_media_tracks( $course_id, $published_snapshot, 'This course material is temporarily unavailable.' );
				if ( ! is_array( $media_tracks ) ) {
					return $media_tracks;
				}
				$source_language = IARF_LMS_Localization_Service::normalize_language( $course->source_language ?? 'en' );
				if ( ! $source_language ) {
					$source_language = 'en';
				}
				$resolved = IARF_LMS_Document_Resource_Resolver::resolve_download(
					(array) $attachment,
					array(
						'course_source_language'    => $source_language,
						'requested_language'        => $resource_language,
						'course_requested_language' => (string) ( $args['course_requested_language'] ?? '' ),
						'explicit_item_id'          => $resource_item_id,
						'user_id'                   => (int) $user_id,
						'context'                   => 'view',
						'for_editors'               => $can_manage,
						'media_tracks'              => $media_tracks,
					)
				);
				if ( is_wp_error( $resolved ) ) {
					// An explicit choice fails closed. A language-only request
						// falls through to the canonical primary so an unavailable
					// descriptor never breaks the existing primary download.
					if ( $resource_item_id > 0 ) {
						return $resolved;
					}
				} elseif ( ! empty( $resolved['route'] ) || ! empty( $resolved['url'] ) ) {
					return $resolved;
				}
			}
		}

		// Typed media is the canonical physical-source model. Published reads
		// must resolve from the immutable snapshot; manager/translator reads
		// may resolve the current working track.
		if ( null === $media_tracks ) {
			$media_tracks = $this->download_media_tracks( $course_id, $published_snapshot, 'This course material is temporarily unavailable.' );
			if ( ! is_array( $media_tracks ) ) {
				return $media_tracks;
			}
		}
		return $this->attachment_download_target( $course_id, $attachment_id, $published_snapshot, $media_tracks );
	}

	/**
	 * Resolve an attachment's own file.
	 *
	 * @param int        $course_id          Course identifier.
	 * @param int        $attachment_id      Attachment identifier.
	 * @param array|null $published_snapshot Valid published snapshot, when available.
	 * @param array|null $media_tracks       Ordered media tracks, when already loaded.
	 * @return array|WP_Error Download target or finite error.
	 */
	private function attachment_download_target( $course_id, $attachment_id, $published_snapshot, $media_tracks = null ) {
		$typed_version_id = $this->attachment_media_library_version_id( $course_id, $attachment_id, $published_snapshot, $media_tracks );
		if ( ! is_int( $typed_version_id ) ) {
			return $typed_version_id;
		}
		$target = IARF_LMS_Attachment_Download_Source::target( $typed_version_id );
		if ( is_array( $target ) ) {
			return $target;
		}

		return new WP_Error( 'download_unavailable', 'This course material has no downloadable source.', array( 'status' => 404 ) );
	}

	/**
	 * A file opened through a share link passes the Library's own check too,
	 * so a members-only book in its catalogue stays members-only.
	 *
	 * @param array|WP_Error $target    Resolved target.
	 * @param int            $course_id Course identifier.
	 * @return array|WP_Error
	 */
	private function shared_download_target( $target, $course_id ) {
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$target['query']                  = (array) ( $target['query'] ?? array() );
		$target['query']['lms_course_id'] = (int) $course_id;
		$target['check_permission']       = true;
		return $target;
	}

	/**
	 * Resolve a ready canonical Library version for one attachment media track.
	 *
	 * @param int        $course_id          Course identifier.
	 * @param int        $attachment_id      Attachment identifier.
	 * @param array|null $published_snapshot Valid published snapshot, when available.
	 * @param array|null $tracks             Ordered media tracks, when already loaded.
	 * @return int|WP_Error Version ID or an unavailable error.
	 */
	private function attachment_media_library_version_id( $course_id, $attachment_id, $published_snapshot = null, $tracks = null ) {
		if ( null === $tracks ) {
			$tracks = $this->download_media_tracks( $course_id, $published_snapshot, 'This course material is temporarily unavailable.' );
			if ( ! is_array( $tracks ) ) {
				return $tracks;
			}
		}
		return IARF_LMS_Attachment_Download_Source::version_id( (int) $attachment_id, $tracks );
	}

	/**
	 * Resolve the authorized default download target for a syllabus item.
	 *
	 * @param int    $course_id  Course identifier.
	 * @param int    $syllabus_id Syllabus item identifier.
	 * @param string $kind       Download kind.
	 * @param int    $user_id    Current user identifier.
	 * @param string $view       Requested course view.
	 * @return array|WP_Error Download target or finite error.
	 */
	public function get_syllabus_download_target( $course_id, $syllabus_id, $kind, $user_id, $view = '' ) {
		global $wpdb;
		$course = $this->get_course_record( $course_id );
		if ( ! $course ) {
			return new WP_Error( 'not_found', 'Course not found.', array( 'status' => 404 ) );
		}
		$preview = $this->resolve_preview_for_child_read( $course, $user_id, $view );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$can_manage                  = IARF_LMS_Access_Policy::can_manage( $course, $user_id );
		$working_languages           = $can_manage ? array() : $this->working_read_languages( $course, $course_id, $user_id, 'syllabus', $syllabus_id );
		$can_translate               = array() !== $working_languages;
		$published_snapshot          = null;
		$published_snapshot_required = $this->download_requires_published_snapshot( $course, $can_manage, $can_translate, $preview['use_draft'] );
		if ( $published_snapshot_required ) {
			$published_snapshot = $this->published_download_snapshot( $course_id, 'syllabus' );
			if ( is_array( $published_snapshot ) ) {
				// The snapshot does not know the revision that now points at it; the working row does.
				$published_revision_id = (int) $course->published_revision_id;
				$course = (object) $published_snapshot['course'];
				$course->published_revision_id = $published_revision_id;
			}
		}
		$share = null;
		if ( ! $can_translate && ! $preview['use_draft'] && ! IARF_LMS_Access_Policy::can_view_content( $course, $user_id ) ) {
			$share = IARF_LMS_Share_Access::grant_for( $course_id, $published_snapshot );
			if ( ! $share || ! $share->opens_row( $syllabus_id ) ) {
				return new WP_Error( 'forbidden', 'You do not have access to this course content.', array( 'status' => $user_id ? 403 : 401 ) );
			}
		}
		if ( $preview['use_draft'] && ! $can_manage && ! $can_translate && ! IARF_LMS_Access_Policy::can_preview_draft( $course, $user_id ) ) {
			return new WP_Error( 'forbidden', 'You do not have access to this course content.', array( 'status' => $user_id ? 403 : 401 ) );
		}
		if ( $published_snapshot_required && ! is_array( $published_snapshot ) ) {
			return $this->download_read_unavailable( 'This syllabus item is temporarily unavailable.' );
		}

		$item = null;
		if ( $published_snapshot ) {
			foreach ( (array) ( $published_snapshot['syllabus'] ?? array() ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( (int) ( $row['id'] ?? 0 ) === (int) $syllabus_id && (int) ( $row['course_id'] ?? 0 ) === (int) $course_id ) {
					$item = (object) $row;
					break;
				}
			}
		} else {
			$item = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d AND course_id = %d LIMIT 1",
					(int) $syllabus_id,
					(int) $course_id
				)
			);
		}
		if ( ! $item ) {
			return new WP_Error( 'not_found', 'Syllabus item not found.', array( 'status' => 404 ) );
		}

		$locked = $this->unit_lock_error_for_download(
			$course,
			(int) $syllabus_id,
			(int) $user_id,
			$can_manage || $can_translate || ! empty( $preview['use_draft'] ),
			$published_snapshot,
			$share
		);
		if ( $locked ) return $locked;

		$media_tracks = $this->download_media_tracks( $course_id, $published_snapshot );
		if ( ! is_array( $media_tracks ) ) {
			return $media_tracks;
		}
		if ( $can_translate ) {
			$media_tracks = $this->tracks_in_working_languages( $media_tracks, $working_languages, $course );
		}
		$version_id = IARF_LMS_Syllabus_Download_Source::version_id( (int) $course_id, (int) $syllabus_id, (string) $kind, $media_tracks );
		if ( $version_id < 1 ) {
			return new WP_Error( 'download_unavailable', 'This syllabus item has no downloadable source.', array( 'status' => 404 ) );
		}

		$target = array(
			'route' => '/free-library/v1/downloads/version/' . $version_id,
			'query' => array( 'inline' => 1 ),
		);
		return $share ? $this->shared_download_target( $target, $course_id ) : $target;
	}
    public function delete_course( $id ) {
        return ( new IARF_LMS_Course_Deletion_Service() )->delete( $id );
    }

    private function positive_course_insert_id( $value ) {
        if ( is_int( $value ) ) return $value > 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;
        $normalized = ltrim( $value, '0' );
        if ( '' === $normalized ) return null;
        $integer = (int) $value;
        return $integer > 0 && (string) $integer === $normalized ? $integer : null;
    }

    private function course_error_with_rollback_failure( WP_Error $error ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [ 'original_data' => $data ];
        $data['rollback_failed'] = true;
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }



    public function get_syllabus_write_snapshot( $course_id ) {
        // The one shared snapshot read, also used for the resource writer's
        // syllabus token, so the two can never drift apart.
        return IARF_LMS_Syllabus_Write_Snapshot::read( $course_id );
    }

    public function get_syllabus_warnings() {
        // Kept for response-shape compatibility. Draft writes are local-only;
        // provider warnings belong to the publication candidate/job response.
        return [];
    }

    /**
     * @param-out array|null $created_ids
     * @param-out int|null $applied_content_revision
     */
    public function update_syllabus( $course_id, $items, $course_materials, $expected_revision = null, &$created_ids = null, &$applied_content_revision = null, $expected_structure_revision = null, $actor_user_id = null ) {
        return $this->draft_write_service()->update_syllabus( $course_id, $items, $course_materials, $expected_revision, $created_ids, $applied_content_revision, $expected_structure_revision, $actor_user_id );
    }

	public function import_from_library( $lib_id, $user_id ) {
		return $this->library_import_service()->import_from_library( $lib_id, $user_id );
	}
    private function default_organisers() {
        $organiser = self::default_organiser_summary();
        return null === $organiser ? [] : [ [ 'library_author_id' => $organiser['library_author_id'], 'role' => 'organiser', 'sort_order' => 0 ] ];
    }

    /**
     * The organiser a new course starts with, offered only where a site names one, the Library is connected and holds that author.
     *
     * @return array{library_author_id: int, name: string}|null
     */
    public static function default_organiser_summary() {
        // Filters the Library author who organises a new course until its editor says otherwise. 0, the default, is nobody.
        $author_id = (int) apply_filters( 'iarf_lms_default_organiser_author_id', 0 );
        if ( $author_id <= 0 || ! IARF_LMS_Connections::library() ) {
            return null;
        }
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, name FROM {$wpdb->prefix}free_library_authors WHERE id = %d LIMIT 1", $author_id ), ARRAY_A );
        if ( ! is_array( $row ) || $author_id !== (int) ( $row['id'] ?? 0 ) ) {
            return null;
        }
        return array(
            'library_author_id' => $author_id,
            'name'              => (string) ( $row['name'] ?? '' ),
        );
    }

    public function validate_publication_integrations( $course_id, $candidate_snapshot = null, $zoom_policy = 'required' ) {
        return $this->publication_integration_service()->validate_publication_integrations( $course_id, $candidate_snapshot, $zoom_policy );
    }





    public function reconcile_publication_integrations( $course_id, $previous_snapshot = null, $candidate_snapshot = null, $publication_job_id = 0, $lease_token = '', $lease_guard = null ) {
        return $this->publication_integration_service()->reconcile_publication_integrations( $course_id, $previous_snapshot, $candidate_snapshot, $publication_job_id, $lease_token, $lease_guard );
    }

    public function apply_publication_integration_state( $course_id, array $integration_state ) {
        return $this->publication_integration_service()->apply_publication_integration_state( $course_id, $integration_state );
    }





    public function reset_publication_integration_journal( $job_id, $lease_token = '' ) {
        return $this->publication_integration_service()->reset_publication_integration_journal( $job_id, $lease_token );
    }

    public function mark_publication_integration_journal_compensating( $job_id, $lease_token = '' ) {
        return $this->publication_integration_service()->mark_publication_integration_journal_compensating( $job_id, $lease_token );
    }

    public function publication_integration_state_from_journal( $course_id, array $candidate_snapshot, $job_id, $lease_token = '' ) {
        return $this->publication_integration_service()->publication_integration_state_from_journal( $course_id, $candidate_snapshot, $job_id, $lease_token );
    }



    public function compensate_publication_integrations( $course_id, $snapshot, $integration_state = null, $lease_guard = null, $baseline_revision_id = 0 ) {
        return $this->publication_integration_service()->compensate_publication_integrations( $course_id, $snapshot, $integration_state, $lease_guard, $baseline_revision_id );
    }



    public function resync_calendar_snapshots( $course_id, $published_snapshot = null ) {
        return $this->publication_integration_service()->resync_calendar_snapshots( $course_id, $published_snapshot );
    }

    /** @internal Private compatibility bridge for existing CourseService callers. */
    private function attachment_supports_document_options() {
        return $this->draft_write_service()->attachment_supports_document_options();
    }

}
