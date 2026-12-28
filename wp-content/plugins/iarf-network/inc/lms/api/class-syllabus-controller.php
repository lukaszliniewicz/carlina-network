<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Handles LMS syllabus read, preview, replacement, and focused patch routes.
 */
final class IARF_LMS_Syllabus_Controller {
    /** @var IARF_Course_Service */
    private $course_service;

    /** @var IARF_LMS_Localization_Service|null */
    private $localization_service;

    /** @var callable():bool */
    private $migration_ready_callback;

    /** @var callable():WP_Error */
    private $migration_pending_error_callback;

    /** @var callable(int):bool */
    private $edit_permission_callback;

    /**
     * @param IARF_Course_Service                     $course_service                  Course persistence service.
     * @param IARF_LMS_Localization_Service|null       $localization_service             Optional course revision service.
     * @param callable():bool                         $migration_ready                  Migration readiness callback.
     * @param callable():WP_Error                     $migration_pending_error          Migration pending error callback.
     * @param callable(int):bool                      $edit_permission                  Course edit permission callback.
     */
    public function __construct( $course_service, $localization_service, callable $migration_ready, callable $migration_pending_error, callable $edit_permission ) {
        $this->course_service = $course_service;
        $this->localization_service = $localization_service;
        $this->migration_ready_callback = $migration_ready;
        $this->migration_pending_error_callback = $migration_pending_error;
        $this->edit_permission_callback = $edit_permission;
    }

    public function update_syllabus( $request ) {
        return $this->handle_syllabus_replacement( $request, false );
    }

    public function preview_syllabus( $request ) {
        return $this->handle_syllabus_replacement( $request, true );
    }

    public function get_syllabus_edit( $request ) {
        $id = (int) $request['id'];
        $snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $writable = IARF_LMS_Syllabus_Contract::writable_snapshot( $snapshot['items'], $snapshot['revision_attachments'] );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}
        $course = $this->course_service->get_course_record( $id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $response = [
            'course_id' => $id,
            'context' => 'edit',
            'content_revision' => (int) ( $course->content_revision ?? 0 ),
            'syllabus_revision' => $this->revision_of_snapshot( $snapshot ),
            'items' => $writable['items'],
            'course_materials' => $writable['course_materials'],
            'schema_url' => rest_url( "iarf-lms/v1/courses/{$id}/syllabus/schema" ),
            'patch_routes' => [
                'single' => rest_url( "iarf-lms/v1/courses/{$id}/syllabus/items/{syllabus_id}" ),
                'bulk' => rest_url( "iarf-lms/v1/courses/{$id}/syllabus/items" ),
                'reorder' => rest_url( "iarf-lms/v1/courses/{$id}/syllabus/order" ),
            ],
        ];
        // Course texts sit beside the items, never inside one: items are sent
        // back whole on a replace. Managers only, so detached texts are listed.
        if ( class_exists( 'IARF_LMS_Page_Service' ) ) {
            $structure = ( new IARF_LMS_Page_Service() )->working_structure( $course, true );
            $response['structure'] = is_wp_error( $structure ) ? [ 'pages' => [] ] : $structure;
        }
        $draft_status = $this->draft_status_for( $id );
        if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
        $structure_revision = $this->structure_revision_for_course( $id );
        if ( null !== $structure_revision ) $response['structure_revision'] = $structure_revision;
        if ( ! empty( $request['include_schema'] ) ) $response['write_schema'] = IARF_LMS_Syllabus_Contract::schema_document();
        return rest_ensure_response( $response );
    }

    /**
     * Current syllabus revision token for a course, from the same raw write
     * snapshot get_syllabus_edit() hashes.
     *
     * @param int $course_id Course identifier.
     * @return string|WP_Error 64-char hex token, or the snapshot error.
     */
    public function syllabus_revision_for_course( $course_id ) {
        $snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        return $this->revision_of_snapshot( $snapshot );
    }

    /**
     * Current structure token for a course, from the section service.
     * Null when sections are off, not migrated, or unavailable here.
     *
     * @param int $course_id Course identifier.
     * @return string|null
     */
    public function structure_revision_for_course( $course_id ) {
        if ( ! class_exists( 'IARF_LMS_Section_Service' ) ) return null;
        $token = ( new IARF_LMS_Section_Service() )->structure_revision_for_course( (int) $course_id );
        return is_string( $token ) && '' !== $token ? $token : null;
    }

    private function revision_of_snapshot( $snapshot ) {
        return IARF_LMS_Syllabus_Contract::revision( $snapshot['items'], $snapshot['revision_attachments'] );
    }

    public function get_syllabus_schema( $request ) {
        $operation = $request->get_param( 'operation' ) ?: 'all';
        switch ( $operation ) {
            case 'all': $schema = IARF_LMS_Syllabus_Contract::schema_document(); break;
            case 'create_item': $schema = IARF_LMS_Syllabus_Contract::create_schema_document(); break;
            case 'patch_item': $schema = IARF_LMS_Syllabus_Contract::patch_args( true ); break;
            case 'patch_items': $schema = IARF_LMS_Syllabus_Contract::patch_args( false ); break;
            case 'replace': $schema = IARF_LMS_Syllabus_Contract::replacement_args(); break;
            case 'reorder': $schema = IARF_LMS_Syllabus_Contract::reorder_schema_document(); break;
            default: return new WP_Error( 'invalid_syllabus_operation', 'Unknown syllabus schema operation.', [ 'status' => 400 ] );
        }
        return rest_ensure_response( $schema );
    }

    public function patch_syllabus_item( $request ) {
        return $this->handle_syllabus_patch( $request, (int) $request['syllabus_id'] );
    }

    public function patch_syllabus_items( $request ) {
        return $this->handle_syllabus_patch( $request, 0 );
    }

    /**
     * Move existing sessions or occurrences without resending their content.
     * Only a pure position change may be written through this route.
     */
    public function reorder_syllabus( $request ) {
        $started_at = microtime( true );
        if ( ! $this->migration_ready() ) return $this->migration_pending_error();
        $id = (int) $request['id'];
        if ( ! $this->check_edit_perm( $id ) ) return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );

        $snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $validated = IARF_LMS_Syllabus_Contract::build_reorder_replacement(
            (array) $request->get_json_params(),
            $snapshot['items'],
            $snapshot['revision_attachments']
        );
        if ( is_wp_error( $validated ) ) return $validated;

        $preview = IARF_LMS_Syllabus_Contract::build_preview(
            $validated,
            $snapshot['items'],
            $snapshot['course_materials'],
            $snapshot['revision_attachments']
        );
        if ( is_wp_error( $preview ) ) return $preview;
        $preview['mode'] = 'reorder';
        $course = $this->course_service->get_course_record( $id );
        $preview['content_revision'] = (int) ( $course->content_revision ?? 0 );

        $revision_check = $this->localization_service
            ? $this->localization_service->assert_expected_revision( $id, $validated['expected_revision'] ?: null )
            : true;
        if ( is_wp_error( $revision_check ) ) return $revision_check;
        if ( ! empty( $validated['expected_syllabus_revision'] ) && ! hash_equals( $preview['current_revision'], $validated['expected_syllabus_revision'] ) ) {
            return new WP_Error( 'syllabus_revision_conflict', 'The syllabus changed after it was read.', [
                'status' => 409,
                'path' => '/expected_syllabus_revision',
                'expected_syllabus_revision' => $validated['expected_syllabus_revision'],
                'current_syllabus_revision' => $preview['current_revision'],
            ] );
        }
        if ( ! empty( $validated['dry_run'] ) ) return rest_ensure_response( $preview );

        $only_moves = empty( $preview['summary']['create'] )
            && empty( $preview['summary']['delete'] )
            && (int) $preview['summary']['course_materials_from'] === (int) $preview['summary']['course_materials_to'];
        foreach ( $preview['changes']['update'] as $update ) {
            if ( [ 'position' ] !== $update['changed_fields'] ) {
                $only_moves = false;
                break;
            }
        }
        if ( ! $only_moves ) {
            return new WP_Error( 'syllabus_reorder_unexpected_change', 'A reorder may only move existing sessions or occurrences; it cannot create, delete, or edit content.', [ 'status' => 500 ] );
        }

        if ( 0 === (int) $preview['summary']['reordered'] ) {
            $response = [
                'success' => true,
                'mode' => 'reorder',
                'no_op' => true,
                'summary' => $preview['summary'],
                'applied_revision' => $preview['current_revision'],
                'content_revision' => (int) ( $course->content_revision ?? 0 ),
                'save_state' => 'unchanged',
                'queued_work' => [],
            ];
            $draft_status = $this->draft_status_for( $id );
            if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
            return rest_ensure_response( $response );
        }

        $result = $this->course_service->update_syllabus(
            $id,
            $validated['items'],
            $validated['course_materials'],
            $validated['expected_revision']
        );
        if ( is_wp_error( $result ) ) return $result;
        $applied_snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        $applied_course = $this->course_service->get_course_record( $id );
        $response = [
            'success' => true,
            'mode' => 'reorder',
            'no_op' => false,
            'summary' => $preview['summary'],
            'reordered' => $preview['changes']['reordered'],
            'applied_revision' => is_wp_error( $applied_snapshot )
                ? null
                : IARF_LMS_Syllabus_Contract::revision( $applied_snapshot['items'], $applied_snapshot['revision_attachments'] ),
            'content_revision' => $applied_course ? (int) ( $applied_course->content_revision ?? 0 ) : 0,
            'save_state' => 'saved',
            'queued_work' => [],
        ];
        $draft_status = $this->draft_status_for( $id );
        if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
        $warnings = $this->course_service->get_syllabus_warnings();
        if ( $warnings ) $response['warnings'] = $warnings;
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'syllabus_draft_reorder', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), $id );
        return rest_ensure_response( $response );
    }

    public function create_syllabus_item( $request ) {
        $started_at = microtime( true );
        if ( ! $this->migration_ready() ) return $this->migration_pending_error();
        $id = (int) $request['id'];
        if ( ! $this->check_edit_perm( $id ) ) return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );

        $snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $validated = IARF_LMS_Syllabus_Contract::build_create_replacement(
            $request->get_json_params(),
            $snapshot['items'],
            $snapshot['revision_attachments']
        );
        if ( is_wp_error( $validated ) ) return $validated;
        $preview = IARF_LMS_Syllabus_Contract::build_preview(
            $validated,
            $snapshot['items'],
            $snapshot['course_materials'],
            $snapshot['revision_attachments']
        );
        if ( is_wp_error( $preview ) ) return $preview;
        $preview['mode'] = 'create';
        $created_position = 0;
        foreach ( $validated['items'] as $index => $item ) {
            if ( empty( $item['id'] ) ) {
                $created_position = $index + 1;
                break;
            }
        }
        $preview['created_position'] = $created_position;
        $course = $this->course_service->get_course_record( $id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $preview['content_revision'] = (int) ( $course->content_revision ?? 0 );

        $revision_check = $this->localization_service
            ? $this->localization_service->assert_expected_revision( $id, $validated['expected_revision'] )
            : true;
        if ( is_wp_error( $revision_check ) ) return $revision_check;
        if ( ! empty( $validated['expected_syllabus_revision'] ) && ! hash_equals( $preview['current_revision'], $validated['expected_syllabus_revision'] ) ) {
            return new WP_Error( 'syllabus_revision_conflict', 'The syllabus changed after it was read.', [
                'status' => 409,
                'path' => '/expected_syllabus_revision',
                'expected_syllabus_revision' => $validated['expected_syllabus_revision'],
                'current_syllabus_revision' => $preview['current_revision'],
            ] );
        }
        if ( ! empty( $validated['dry_run'] ) ) return rest_ensure_response( $preview );

        $created_ids = [];
        $applied_content_revision = null;
        $result = $this->course_service->update_syllabus(
            $id,
            $validated['items'],
            $validated['course_materials'],
            $validated['expected_revision'],
            $created_ids,
            $applied_content_revision
        );
        if ( is_wp_error( $result ) ) return $result;
        $created_session_id = 0;
        $created_occurrence_ids = [];
        foreach ( $created_ids as $created ) {
            if ( 0 === (int) $created['parent_id'] ) $created_session_id = (int) $created['id'];
            else $created_occurrence_ids[] = (int) $created['id'];
        }
        $applied_snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        $applied_course = $this->course_service->get_course_record( $id );
        $observed_content_revision = $applied_course ? (int) ( $applied_course->content_revision ?? 0 ) : null;
        $snapshot_is_applied = null !== $applied_content_revision && $observed_content_revision === (int) $applied_content_revision;
        $response = [
            'success' => true,
            'mode' => 'create',
            'created_session_id' => $created_session_id,
            'created_occurrence_ids' => $created_occurrence_ids,
            'created_position' => $created_position,
            'applied_revision' => ! $snapshot_is_applied || is_wp_error( $applied_snapshot )
                ? null
                : IARF_LMS_Syllabus_Contract::revision( $applied_snapshot['items'], $applied_snapshot['revision_attachments'] ),
            'content_revision' => $applied_content_revision,
            'save_state' => 'saved',
            'queued_work' => [],
        ];
        $draft_status = $this->draft_status_for( $id );
        if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
        if ( null !== $observed_content_revision && ! $snapshot_is_applied ) $response['observed_content_revision'] = $observed_content_revision;
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'syllabus_draft_save', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), $id );
        return rest_ensure_response( $response );
    }

    private function handle_syllabus_replacement( $request, $force_preview ) {
        $started_at = microtime( true );
        if ( ! $this->migration_ready() && ! $force_preview ) return $this->migration_pending_error();
        $id = (int) $request['id'];
        if ( ! $this->check_edit_perm( $id ) ) return new WP_Error( 'forbidden', 'Access denied', ['status' => 403] );

        $snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;

        $validated = IARF_LMS_Syllabus_Contract::validate_replacement( $request->get_json_params(), $snapshot['items'], $snapshot['revision_attachments'] );
        if ( is_wp_error( $validated ) ) return $validated;

        $preview = IARF_LMS_Syllabus_Contract::build_preview( $validated, $snapshot['items'], $snapshot['course_materials'], $snapshot['revision_attachments'] );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
        $course_record = $this->course_service->get_course_record( $id );
        $preview['content_revision'] = (int) ( $course_record->content_revision ?? 0 );
        $preview_structure_revision = $this->structure_revision_for_course( $id );
        if ( null !== $preview_structure_revision ) $preview['structure_revision'] = $preview_structure_revision;
        if ( $force_preview || ! empty( $validated['dry_run'] ) ) return rest_ensure_response( $preview );

        if ( $this->localization_service ) {
            $course_revision = $this->localization_service->assert_expected_revision( $id, $validated['expected_revision'] ?: null );
            if ( is_wp_error( $course_revision ) ) return $course_revision;
        }
        if ( ! empty( $validated['expected_syllabus_revision'] ) && ! hash_equals( $preview['current_revision'], $validated['expected_syllabus_revision'] ) ) {
            return new WP_Error(
                'syllabus_revision_conflict',
                'The syllabus changed after preview. Fetch a new preview and review the replacement again.',
                [
                    'status' => 409,
                    'expected_syllabus_revision' => $validated['expected_syllabus_revision'],
                    'current_syllabus_revision' => $preview['current_revision'],
                ]
            );
        }
        if ( ! empty( $validated['expected_structure_revision'] ) && null !== $preview_structure_revision
            && ! hash_equals( $preview_structure_revision, $validated['expected_structure_revision'] ) ) {
            return new WP_Error(
                'structure_revision_conflict',
                'The sections changed after they were read.',
                [
                    'status' => 409,
                    'path' => '/expected_structure_revision',
                    'expected_structure_revision' => $validated['expected_structure_revision'],
                    'current_structure_revision' => $preview_structure_revision,
                ]
            );
        }

        $created_ids = null;
        $applied_content_revision = null;
        $result = $this->course_service->update_syllabus( $id, $validated['items'], $validated['course_materials'], $validated['expected_revision'] ?? null, $created_ids, $applied_content_revision, $validated['expected_structure_revision'] ?: null );
        if ( is_wp_error( $result ) ) return $result;

        $applied_snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        $applied_course = $this->course_service->get_course_record( $id );
        $response = [
            'success' => true,
            'mode' => 'replace',
            'applied_revision' => is_wp_error( $applied_snapshot )
                ? null
                : IARF_LMS_Syllabus_Contract::revision( $applied_snapshot['items'], $applied_snapshot['revision_attachments'] ),
            'summary' => $preview['summary'],
            'content_revision' => $applied_course ? (int) ( $applied_course->content_revision ?? 0 ) : 0,
            'save_state' => 'saved',
            'queued_work' => [],
        ];
        $draft_status = $this->draft_status_for( $id );
        if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
        // The structure token as the replacement left it (new, deleted or
        // reordered units move it): the structure save that follows a plan
        // save fences itself with this token, not the pre-save one.
        $applied_structure_revision = $this->structure_revision_for_course( $id );
        if ( null !== $applied_structure_revision ) $response['structure_revision'] = $applied_structure_revision;
        $warnings = $this->course_service->get_syllabus_warnings();
        if ( $warnings ) $response['warnings'] = $warnings;
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'syllabus_draft_save', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), $id );
        return rest_ensure_response( $response );
    }

    private function handle_syllabus_patch( $request, $route_item_id ) {
        $started_at = microtime( true );
        if ( ! $this->migration_ready() ) return $this->migration_pending_error();
        $id = (int) $request['id'];
        if ( ! $this->check_edit_perm( $id ) ) return new WP_Error( 'forbidden', 'Access denied', [ 'status' => 403 ] );

        $snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $validated = IARF_LMS_Syllabus_Contract::build_patch_replacement(
            (array) $request->get_json_params(),
            $snapshot['items'],
            $snapshot['revision_attachments'],
            (int) $route_item_id
        );
        if ( is_wp_error( $validated ) ) return $validated;

        $preview = IARF_LMS_Syllabus_Contract::build_preview(
            $validated,
            $snapshot['items'],
            $snapshot['course_materials'],
            $snapshot['revision_attachments']
        );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
        $preview['mode'] = 'patch';
        $preview['patched_ids'] = $validated['patched_ids'];
        $course = $this->course_service->get_course_record( $id );
        $preview['content_revision'] = (int) ( $course->content_revision ?? 0 );

        $revision_check = $this->localization_service
            ? $this->localization_service->assert_expected_revision( $id, $validated['expected_revision'] ?: null )
            : true;
        if ( is_wp_error( $revision_check ) ) return $revision_check;
        if ( ! empty( $validated['expected_syllabus_revision'] ) && ! hash_equals( $preview['current_revision'], $validated['expected_syllabus_revision'] ) ) {
            return new WP_Error( 'syllabus_revision_conflict', 'The syllabus changed after it was read.', [
                'status' => 409,
                'path' => '/expected_syllabus_revision',
                'expected_syllabus_revision' => $validated['expected_syllabus_revision'],
                'current_syllabus_revision' => $preview['current_revision'],
            ] );
        }
        if ( ! empty( $validated['dry_run'] ) ) return rest_ensure_response( $preview );

        $no_op = empty( $preview['summary']['create'] )
            && empty( $preview['summary']['update'] )
            && empty( $preview['summary']['delete'] )
            && (int) $preview['summary']['course_materials_from'] === (int) $preview['summary']['course_materials_to'];
        if ( $no_op ) {
            $response = [
                'success' => true,
                'mode' => 'patch',
                'no_op' => true,
                'patched_ids' => $validated['patched_ids'],
                'summary' => $preview['summary'],
                'applied_revision' => $preview['current_revision'],
                'content_revision' => (int) ( $course->content_revision ?? 0 ),
                'save_state' => 'unchanged',
                'queued_work' => [],
            ];
            $draft_status = $this->draft_status_for( $id );
            if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
            return rest_ensure_response( $response );
        }

        $result = $this->course_service->update_syllabus(
            $id,
            $validated['items'],
            $validated['course_materials'],
            $validated['expected_revision']
        );
        if ( is_wp_error( $result ) ) return $result;
        $applied_snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        $applied_course = $this->course_service->get_course_record( $id );
        $response = [
            'success' => true,
            'mode' => 'patch',
            'no_op' => false,
            'patched_ids' => $validated['patched_ids'],
            'summary' => $preview['summary'],
            'applied_revision' => is_wp_error( $applied_snapshot )
                ? null
                : IARF_LMS_Syllabus_Contract::revision( $applied_snapshot['items'], $applied_snapshot['revision_attachments'] ),
            'content_revision' => $applied_course ? (int) ( $applied_course->content_revision ?? 0 ) : 0,
            'save_state' => 'saved',
            'queued_work' => [],
        ];
        $draft_status = $this->draft_status_for( $id );
        if ( null !== $draft_status ) $response['draft_status'] = $draft_status;
        $warnings = $this->course_service->get_syllabus_warnings();
        if ( $warnings ) $response['warnings'] = $warnings;
        if ( class_exists( 'IARF_LMS_Metrics_Service' ) ) IARF_LMS_Metrics_Service::record( 'syllabus_draft_patch', IARF_LMS_Metrics_Service::elapsed_ms( $started_at ), $id );
        return rest_ensure_response( $response );
    }

    private function migration_ready() {
        return call_user_func( $this->migration_ready_callback );
    }

    private function migration_pending_error() {
        return call_user_func( $this->migration_pending_error_callback );
    }

    private function check_edit_perm( $course_id ) {
        return call_user_func( $this->edit_permission_callback, $course_id );
    }

    /**
     * Draft-versus-live status for applied and no-op write responses.
     *
     * @return array|null
     */
    private function draft_status_for( $course_id ) {
        if ( ! class_exists( 'IARF_LMS_Draft_Status' ) ) return null;
        return IARF_LMS_Draft_Status::for_course( (int) $course_id );
    }
}
