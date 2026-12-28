<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-iarf-lms-resource-library-binding.php';
require_once __DIR__ . '/class-resource-reading-start-service.php';
require_once __DIR__ . '/class-syllabus-write-snapshot.php';

/**
 * Owns one focused mutation of a draft course-resource relationship.
 */
final class IARF_LMS_Resource_Draft_Write_Service {
    private $persist_attachment;
    private $detach_attachment;

    /**
     * @param callable $persist_attachment Internal single-row persistence callback.
     * @param callable $detach_attachment Internal single-row detach callback.
     */
    public function __construct( callable $persist_attachment, callable $detach_attachment ) {
        $this->persist_attachment = $persist_attachment;
        $this->detach_attachment = $detach_attachment;
    }

    /**
     * Mutate exactly one resource, or append one new resource, in a course scope.
     *
     * @param int           $course_id         Course ID.
     * @param string        $operation         create, update, or detach.
     * @param int           $resource_id       Existing relationship ID, or zero for create.
     * @param int           $syllabus_id       Zero for course materials, otherwise a syllabus ID.
     * @param array         $fields             Writable resource fields.
     * @param int|null      $expected_revision Expected course content revision.
     * @param callable|null $before_commit      Optional atomic receipt callback.
     * @return array|WP_Error
     */
    public function mutate_resource( $course_id, $operation, $resource_id, $syllabus_id, array $fields, $expected_revision, ?callable $before_commit = null ) {
        global $wpdb;

        $course_id   = (int) $course_id;
        $resource_id = (int) $resource_id;
        $syllabus_id = (int) $syllabus_id;
        if ( $course_id < 1 || $syllabus_id < 0 ) {
            return $this->resource_error_without_effects( new WP_Error( 'invalid_resource_scope', 'A valid course and course location are required.', [ 'status' => 400 ] ) );
        }
        if ( ! in_array( $operation, [ 'create', 'update', 'detach' ], true ) ) {
            return $this->resource_error_without_effects( new WP_Error( 'invalid_resource_operation', 'The resource operation must be create, update, or detach.', [ 'status' => 400 ] ) );
        }
        if ( 'detach' === $operation && array_key_exists( 'library_version_id', $fields ) ) {
            return $this->resource_error_without_effects( new WP_Error( 'detach_fields_forbidden', 'Detach does not accept resource fields.', [ 'status' => 400 ] ) );
        }
        $private_valid = IARF_LMS_Library_Private_Resource_Admission::validate_request( $operation, $fields );
        if ( is_wp_error( $private_valid ) ) return $this->resource_error_without_effects( $private_valid );
        $private_item_id = $fields['private_library_item_id'] ?? null;
        $private_reading_starts = null;
        if ( null !== $private_item_id ) {
            $private_reading_starts = IARF_LMS_Resource_Reading_Start_Service::normalize_input( $fields['reading_starts'] ?? array() );
            if ( is_wp_error( $private_reading_starts ) ) return $this->resource_error_without_effects( $private_reading_starts );
            if ( count( $private_reading_starts ) > 1 || ( $private_reading_starts && $private_reading_starts[0]['version_id'] !== $fields['library_version_id'] ) ) return $this->resource_error_without_effects( new WP_Error( 'private_copy_reading_start_mismatch', 'A private copy reading start must select only its exact source version.', [ 'status' => 400 ] ) );
            unset( $fields['private_library_item_id'], $fields['reading_starts'] );
        }
        $binding_version_id = null;
        if ( array_key_exists( 'library_version_id', $fields ) ) {
            if ( ! is_int( $fields['library_version_id'] ) || $fields['library_version_id'] < 1 ) {
                return $this->resource_error_without_effects( new WP_Error( 'invalid_library_version_id', 'library_version_id must be a positive integer.', [ 'status' => 400 ] ) );
            }
            $binding_version_id = $fields['library_version_id'];
            unset( $fields['library_version_id'] );
        }
        if ( 'create' === $operation ) {
            if ( 0 !== $resource_id || array_key_exists( 'id', $fields ) ) {
                return $this->resource_error_without_effects( new WP_Error( 'resource_id_forbidden', 'A new resource cannot supply an existing relationship ID.', [ 'status' => 400 ] ) );
            }
            if ( ! isset( $fields['title'] ) || ! is_string( $fields['title'] ) || '' === trim( sanitize_text_field( $fields['title'] ) ) ) {
                return $this->resource_error_without_effects( new WP_Error( 'resource_title_required', 'A new resource requires a non-empty title.', [ 'status' => 400, 'path' => 'title' ] ) );
            }
        } elseif ( $resource_id < 1 ) {
            return $this->resource_error_without_effects( new WP_Error( 'resource_id_required', 'An existing resource ID is required for update or detach.', [ 'status' => 400 ] ) );
        }
        if ( 'detach' === $operation && $fields ) {
            return $this->resource_error_without_effects( new WP_Error( 'detach_fields_forbidden', 'Detach does not accept resource fields.', [ 'status' => 400 ] ) );
        }
        if ( 'update' === $operation && array_key_exists( 'id', $fields ) && ( ! is_int( $fields['id'] ) || $resource_id !== $fields['id'] ) ) {
            return $this->resource_error_without_effects( new WP_Error( 'resource_id_mismatch', 'The resource field ID must match resource_id.', [ 'status' => 400, 'path' => 'id' ] ) );
        }

        $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
        $started = $transaction->start( 'mutate_resource' );
        if ( is_wp_error( $started ) ) {
            $data = $started->get_error_data();
            if ( ! is_array( $data ) || empty( $data['rollback_failed'] ) ) return $this->resource_error_without_effects( $started );
            return $started;
        }

        $localization = new IARF_LMS_Localization_Service();
        try {
            $held_binding = array();
            if ( null !== $binding_version_id ) {
                $held_binding = IARF_LMS_Resource_Library_Binding::lock( $binding_version_id );
                if ( is_wp_error( $held_binding ) ) return $this->resource_writer_rollback_error( $transaction, $held_binding );
            }

            $revision_check = $localization->assert_expected_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $revision_check ) ) return $this->resource_writer_rollback_error( $transaction, $revision_check );

            // The course row is locked now, so this token is the syllabus as it
            // stands immediately before this write; the matching after-token is
            // taken below, before the receipt is committed.
            $syllabus_revision_before = $this->syllabus_revision_token( $course_id );
            if ( is_wp_error( $syllabus_revision_before ) ) return $this->resource_writer_rollback_error( $transaction, $syllabus_revision_before );

            if ( $syllabus_id > 0 ) {
                $wpdb->last_error = '';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the exact location under the locked course revision.
                $syllabus = $wpdb->get_row( $wpdb->prepare(
                    'SELECT id, course_id FROM %i WHERE id = %d AND course_id = %d FOR UPDATE',
                    $wpdb->prefix . 'iarf_lms_syllabus',
                    $syllabus_id,
                    $course_id
                ) );
                if ( ! empty( $wpdb->last_error ) ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_scope_read_failed', 'The resource course location could not be checked.', [ 'status' => 503 ] ) );
                }
                if ( ! is_object( $syllabus ) || (int) ( $syllabus->id ?? 0 ) !== $syllabus_id || (int) ( $syllabus->course_id ?? 0 ) !== $course_id ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_scope_not_found', 'The resource course location does not belong to this course.', [ 'status' => 404, 'syllabus_id' => $syllabus_id ] ) );
                }
            }

            $table = $wpdb->prefix . 'iarf_lms_attachments';
            $target_row = null;
            $sort_order = 0;
            if ( 'create' === $operation ) {
                $wpdb->last_error = '';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The course revision lock serializes appends; this reads only the next exact-scope position.
                $next_sort_order = $wpdb->get_var( $wpdb->prepare(
                    'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM %i WHERE course_id = %d AND syllabus_id = %d',
                    $table,
                    $course_id,
                    $syllabus_id
                ) );
                if ( ! empty( $wpdb->last_error ) || ! is_numeric( $next_sort_order ) || (int) $next_sort_order < 0 ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_sort_order_read_failed', 'The next resource position could not be checked.', [ 'status' => 503 ] ) );
                }
                $sort_order = (int) $next_sort_order;
            } else {
                $wpdb->last_error = '';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read and lock only the requested relationship.
                $target_row = $wpdb->get_row( $wpdb->prepare(
                    'SELECT * FROM %i WHERE id = %d AND course_id = %d AND syllabus_id = %d FOR UPDATE',
                    $table,
                    $resource_id,
                    $course_id,
                    $syllabus_id
                ) );
                if ( ! empty( $wpdb->last_error ) ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_read_failed', 'The requested resource could not be checked.', [ 'status' => 503 ] ) );
                }
                if ( ! is_object( $target_row )
                    || (int) ( $target_row->id ?? 0 ) !== $resource_id
                    || (int) ( $target_row->course_id ?? 0 ) !== $course_id
                    || (int) ( $target_row->syllabus_id ?? -1 ) !== $syllabus_id ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'foreign_attachment_id', 'A material does not belong to this course location.', [ 'status' => 400, 'attachment_id' => $resource_id, 'syllabus_id' => $syllabus_id ] ) );
                }
                $sort_order = (int) ( $target_row->sort_order ?? 0 );
            }

            $existing_attachments = [];
            $candidate = $fields;
            $existing_primary = null;
            if ( null !== $target_row ) {
                $projection = IARF_LMS_Syllabus_Contract::resource_write_projection( $target_row );
                if ( is_wp_error( $projection ) ) return $this->resource_writer_rollback_error( $transaction, $projection );
                $existing_primary = array(
                    'library_item_id' => (int) $projection['library_item_id'],
                    'library_sync_mode' => (string) $projection['library_sync_mode'],
                );
                $existing_attachments[ $resource_id ] = [
                    'id' => $resource_id,
                    'syllabus_id' => $syllabus_id,
                    'library_sync_mode' => $projection['library_sync_mode'],
                ];
                if ( 'update' === $operation ) {
                    unset( $projection['_sort_order'] );
                    $candidate = array_replace( $projection, $fields );
                    $candidate['id'] = $resource_id;
                    if ( ! array_key_exists( 'reading_starts', $fields ) ) unset( $candidate['reading_starts'] );
                }
            }

            $candidate_item_id = (int) ( $candidate['library_item_id'] ?? ( $existing_primary['library_item_id'] ?? 0 ) );
            $candidate_sync_mode = (string) ( $candidate['library_sync_mode'] ?? ( $existing_primary['library_sync_mode'] ?? 'owned' ) );
			$primary_changed = 'create' === $operation;
			$mode_conversion = false;
			if ( 'update' === $operation ) {
				$primary_changed = $candidate_item_id !== $existing_primary['library_item_id'] || $candidate_sync_mode !== $existing_primary['library_sync_mode'];
				$mode_conversion = $candidate_sync_mode !== $existing_primary['library_sync_mode'];
			}
            if ( 'linked' === $candidate_sync_mode && $candidate_item_id > 0 && ( $primary_changed || null !== $binding_version_id ) && null === $binding_version_id && ! $mode_conversion ) {
                return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'library_version_binding_required', 'A newly linked resource selection requires an exact Library version.', [ 'status' => 400 ] ) );
            }

            $valid = IARF_LMS_Syllabus_Contract::validate_resource_attachment( $candidate, $existing_attachments, $syllabus_id );
            if ( is_wp_error( $valid ) ) return $this->resource_writer_rollback_error( $transaction, $valid );
            if ( null === $private_item_id && null !== $binding_version_id && ( 'linked' !== $candidate_sync_mode || $candidate_item_id < 1 ) ) {
                return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'library_version_binding_invalid', 'library_version_id is valid only for a linked resource with a positive Library item.', [ 'status' => 400 ] ) );
            }
            if ( 'create' === $operation && '' === trim( sanitize_text_field( (string) ( $valid['title'] ?? '' ) ) ) ) {
                return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_title_required', 'A new resource requires a non-empty title.', [ 'status' => 400, 'path' => 'title' ] ) );
            }

            if ( 'detach' === $operation ) {
                $detached = call_user_func( $this->detach_attachment, $course_id, $syllabus_id, $resource_id );
                if ( is_wp_error( $detached ) ) return $this->resource_writer_rollback_error( $transaction, $detached );
                if ( true !== $detached ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_detach_failed', 'Could not remove the requested resource.', [ 'status' => 500, 'attachment_id' => $resource_id ] ) );
                }
                $response_resource_id = $resource_id;
                $resource = null;
            } else {
                if ( null !== $binding_version_id ) {
                    $authorized = null !== $private_item_id
                        ? IARF_LMS_Resource_Library_Binding::authorize_private_source( $course_id, $private_item_id, $binding_version_id, $held_binding )
                        : IARF_LMS_Resource_Library_Binding::authorize( $course_id, $candidate_item_id, $binding_version_id, $held_binding );
                    if ( is_wp_error( $authorized ) ) return $this->resource_writer_rollback_error( $transaction, $authorized );
                }
                $field_mask = 'update' === $operation ? array_keys( $fields ) : null;
                $saved_id = call_user_func( $this->persist_attachment, $course_id, $syllabus_id, $valid, $target_row, $sort_order, $field_mask );
                if ( is_wp_error( $saved_id ) ) return $this->resource_writer_rollback_error( $transaction, $saved_id );
                $response_resource_id = (int) $saved_id;
                if ( $response_resource_id < 1 || ( 'update' === $operation && $resource_id !== $response_resource_id ) ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_save_failed', 'Could not confirm the saved resource ID.', [ 'status' => 500 ] ) );
                }
                $wpdb->last_error = '';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm only the exact saved relationship before constructing the receipt response.
                $resource = $wpdb->get_row( $wpdb->prepare(
                    'SELECT * FROM %i WHERE id = %d AND course_id = %d AND syllabus_id = %d',
                    $table,
                    $response_resource_id,
                    $course_id,
                    $syllabus_id
                ), ARRAY_A );
                if ( ! empty( $wpdb->last_error ) || ! is_array( $resource )
                    || ! isset( $resource['id'], $resource['course_id'], $resource['syllabus_id'] )
                    || (int) $resource['id'] !== $response_resource_id
                    || (int) $resource['course_id'] !== $course_id
                    || (int) $resource['syllabus_id'] !== $syllabus_id ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_readback_failed', 'The saved resource could not be confirmed.', [ 'status' => 503 ] ) );
                }
                if ( null !== $private_item_id ) {
                    $copied = $this->stage_private_copy( $course_id, $response_resource_id, $private_item_id, $binding_version_id, $held_binding, $private_reading_starts, $valid, $resource, $sort_order, $syllabus_id );
                    if ( is_wp_error( $copied ) ) return $this->resource_writer_rollback_error( $transaction, $copied );
                    $resource = $copied;
                } elseif ( null !== $binding_version_id ) {
                    $bound = IARF_LMS_Resource_Library_Binding::bind( $course_id, $response_resource_id, $candidate_item_id, $binding_version_id, $held_binding );
                    if ( is_wp_error( $bound ) ) return $this->resource_writer_rollback_error( $transaction, $bound );
                }
            }

            $syllabus_revision_after = $this->syllabus_revision_token( $course_id );
            if ( is_wp_error( $syllabus_revision_after ) ) return $this->resource_writer_rollback_error( $transaction, $syllabus_revision_after );

            $staleness = $localization->mark_stale_translations( $course_id );
            if ( is_wp_error( $staleness ) ) return $this->resource_writer_rollback_error( $transaction, $staleness );
            $revision = $localization->advance_course_revision( $course_id, 'dirty' );
            if ( is_wp_error( $revision ) ) return $this->resource_writer_rollback_error( $transaction, $revision );

            $response = [
                'resource' => $resource,
                'resource_id' => $response_resource_id,
                'content_revision' => (int) $revision,
                'syllabus_id' => $syllabus_id,
                'syllabus_revision_before' => $syllabus_revision_before,
                'syllabus_revision_after' => $syllabus_revision_after,
            ];
            if ( null !== $before_commit ) {
                $receipt = call_user_func( $before_commit, $response );
                if ( is_wp_error( $receipt ) ) return $this->resource_writer_rollback_error( $transaction, $receipt );
                if ( false === $receipt ) {
                    return $this->resource_writer_rollback_error( $transaction, new WP_Error( 'resource_receipt_failed', 'The resource receipt could not be saved.', [ 'status' => 503, 'retryable' => false ] ) );
                }
            }
        } catch ( Throwable $error ) {
            return $this->resource_writer_rollback_error( $transaction, new WP_Error(
                'resource_mutation_failed',
                'Could not update the course resource.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ) );
        }

        if ( ! $transaction->commit() ) {
            return $this->resource_writer_rollback_error( $transaction, new WP_Error(
                'resource_commit_failed',
                'Could not commit the course resource update.',
                [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ]
            ), true );
        }
        do_action( 'iarf_lms_course_revision_advanced', $course_id, (int) $revision );
        do_action( 'iarf_lms_course_syllabus_updated', $course_id );
        return $response;
    }

    /**
     * The syllabus conflict token of one course from inside the caller's
     * transaction, hashing the same shared write snapshot the syllabus
     * reads take, so this token and a read's token cannot drift apart.
     *
     * @param int $course_id Course ID.
     * @return string|WP_Error
     */
    private function syllabus_revision_token( $course_id ) {
        $snapshot = IARF_LMS_Syllabus_Write_Snapshot::read( $course_id );
        if ( is_wp_error( $snapshot ) ) {
            return new WP_Error( 'resource_revision_token_failed', 'The syllabus token could not be read.', [ 'status' => 503 ] );
        }
        return IARF_LMS_Syllabus_Contract::revision( $snapshot['items'], $snapshot['revision_attachments'] );
    }

    /** Stage, bind and persist rebound selections inside the existing caller transaction. */
    private function stage_private_copy( int $course_id, int $resource_id, int $item_id, int $source_id, array $source_held, array $entries, array $valid, array $resource, int $sort_order, int $syllabus_id ) {
        global $wpdb;
        $version_id = IARF_LMS_Library_Private_Resource_Admission::stage_copy( $course_id, $resource_id, $item_id, $source_id );
        if ( is_wp_error( $version_id ) ) return $version_id;
        $held = IARF_LMS_Resource_Library_Binding::lock( $version_id );
        if ( is_wp_error( $held ) ) return new WP_Error( 'resource_library_copy_receipt_invalid', 'The staged Library copy could not be locked.', array( 'status' => 503 ) );
        $receipt = IARF_LMS_Resource_Library_Binding::validate_copy( $course_id, $resource_id, $item_id, $source_id, $version_id, $source_held, $held );
        if ( is_wp_error( $receipt ) ) return $receipt;
        $source_language = $source_held[ $source_id ]['item']['language_code'] ?? null;
        $bound = IARF_LMS_Resource_Library_Binding::bind_owned( $course_id, $resource_id, $version_id, $held, is_string( $source_language ) ? $source_language : null );
        if ( is_wp_error( $bound ) ) return $bound;
        if ( ! $entries ) return $resource;
        $rebound = IARF_LMS_Resource_Reading_Start_Service::rebind_for_copy( $entries, $source_id, $version_id, $course_id );
        if ( is_wp_error( $rebound ) ) return $rebound;
        $valid['id'] = $resource_id;
        $valid['reading_starts'] = $rebound;
        $saved = call_user_func( $this->persist_attachment, $course_id, $syllabus_id, $valid, (object) $resource, $sort_order, array( 'reading_starts' ) );
        if ( is_wp_error( $saved ) ) return $saved;
        if ( $resource_id !== $saved ) return new WP_Error( 'resource_reading_start_save_failed', 'The copied resource selection could not be saved.', array( 'status' => 503 ) );
        $wpdb->last_error = '';
        $readback = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND course_id = %d AND syllabus_id = %d', $wpdb->prefix . 'iarf_lms_attachments', $resource_id, $course_id, $syllabus_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the exact copied resource selection before its receipt.
        if ( $this->copy_database_failed( $wpdb ) || ! is_array( $readback ) || (int) ( $readback['id'] ?? 0 ) !== $resource_id || (int) ( $readback['course_id'] ?? 0 ) !== $course_id || (int) ( $readback['syllabus_id'] ?? -1 ) !== $syllabus_id ) return new WP_Error( 'resource_readback_failed', 'The copied resource selection could not be confirmed.', array( 'status' => 503 ) );
        $saved_entries = IARF_LMS_Resource_Reading_Start_Service::writable_input( $readback['reading_starts'] ?? null );
        if ( is_wp_error( $saved_entries ) || $rebound !== $saved_entries ) return new WP_Error( 'resource_readback_failed', 'The copied resource selection could not be confirmed.', array( 'status' => 503 ) );
        return $readback;
    }

    /**
     * Read runtime driver diagnostics after the copied-selection query.
     * @phpstan-impure
     */
    private function copy_database_failed( $database ): bool {
        $error = $database->last_error ?? null;
        return ! is_string( $error ) || '' !== $error;
    }

    /** Mark a finite refusal as having no resource effects. */
    private function resource_error_without_effects( WP_Error $error ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [ 'original_data' => $data ];
        $data['resource_effects_absent'] = true;
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }

    /** Roll back a resource mutation and preserve uncertainty flags. */
    private function resource_writer_rollback_error( IARF_LMS_Course_Lifecycle_Transaction $transaction, WP_Error $error, $commit_uncertain = false ) {
        try {
            $rollback_ok = $transaction->rollback();
        } catch ( Throwable $rollback_error ) {
            $rollback_ok = false;
        }
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [ 'original_data' => $data ];
        if ( $rollback_ok ) {
            unset( $data['resource_effects_absent'] );
            if ( ! $commit_uncertain ) $data['resource_effects_absent'] = true;
        } else {
            unset( $data['resource_effects_absent'] );
            $data['rollback_failed'] = true;
            $data['retryable'] = false;
            $data['reconciliation_required'] = true;
        }
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }
}
