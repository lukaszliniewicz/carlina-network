<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../../services/class-request-idempotency-store.php';
require_once __DIR__ . '/../services/class-lms-migration-gate.php';
require_once __DIR__ . '/../services/class-media-source-url-policy.php';
require_once __DIR__ . '/../services/class-resource-reading-start-service.php';
require_once __DIR__ . '/../services/class-iarf-lms-library-resource-admission.php';
require_once __DIR__ . '/../services/class-iarf-lms-library-private-resource-admission.php';

/** Manager-only reads and focused mutations for draft course-material links. */
class IARF_LMS_Course_Resource_Controller {
    private $check_edit_permission;
    private $course_service;
    private $draft_write_service;
    private $idempotency_store;
    private $lifecycle_factory;

    /**
     * @param callable(int):bool $check_edit_permission Course-scoped manager check.
     * @param object|null        $course_service          Course read service.
     * @param object|null        $draft_write_service     Draft writer.
     * @param object|null        $idempotency_store       Request idempotency ledger.
     * @param callable|null      $lifecycle_factory       Creates an idle-check transaction guard.
     */
    public function __construct( callable $check_edit_permission, $course_service = null, $draft_write_service = null, $idempotency_store = null, ?callable $lifecycle_factory = null ) {
        $this->check_edit_permission = $check_edit_permission;
        $this->course_service = $course_service ?: new IARF_Course_Service();
        $this->draft_write_service = $draft_write_service ?: new IARF_LMS_Course_Draft_Write_Service();
        $this->idempotency_store = $idempotency_store ?: new IARF_Request_Idempotency_Store();
        $this->lifecycle_factory = $lifecycle_factory;
    }

    public function list_resources( $request ) {
        $course_id = $this->authorized_course_id( $request );
        if ( is_wp_error( $course_id ) ) return $course_id;

        $query = $this->query_params( $request );
        $validated = $this->validate_list_query( $query );
        if ( is_wp_error( $validated ) ) return $validated;

        $read = $this->read_resources( $course_id );
        if ( is_wp_error( $read ) ) return $read;

        $resources = $read['resources'];
        if ( null !== $validated['syllabus_id'] ) {
            $resources = array_values( array_filter( $resources, static function( $resource ) use ( $validated ) {
                return (int) $resource['syllabus_id'] === (int) $validated['syllabus_id'];
            } ) );
        }
        $total = count( $resources );
        $offset = ( $validated['page'] - 1 ) * $validated['per_page'];
        $paged = array_slice( $resources, $offset, $validated['per_page'] );

        return $this->response( [
            'course_id' => $course_id,
            'content_revision' => $read['course']['content_revision'],
            'effective_access_mode' => $read['course']['effective_access_mode'],
            'resources' => $paged,
            'total' => $total,
            'page' => $validated['page'],
            'per_page' => $validated['per_page'],
        ] );
    }

    public function get_resource( $request ) {
        $course_id = $this->authorized_course_id( $request );
        if ( is_wp_error( $course_id ) ) return $course_id;

        $resource_id = $this->route_id( $request, 'resource_id' );
        if ( $resource_id < 1 ) return $this->error( 'invalid_resource_id', 'A positive resource ID is required.', 400 );

        $read = $this->read_resources( $course_id, true );
        if ( is_wp_error( $read ) ) return $read;
        $resource = $this->find_resource( $read['resources'], $resource_id );
        if ( null === $resource ) return $this->error( 'resource_not_found', 'Resource not found for this course.', 404 );

        return $this->response( [
            'course_id' => $course_id,
            'content_revision' => $read['course']['content_revision'],
            'effective_access_mode' => $read['course']['effective_access_mode'],
            'resource' => $resource,
        ] );
    }

    public function create_resource( $request ) {
        return $this->mutate_resource( $request, 'create' );
    }

    public function update_resource( $request ) {
        return $this->mutate_resource( $request, 'update' );
    }

    public function detach_resource( $request ) {
        return $this->mutate_resource( $request, 'detach' );
    }

    private function mutate_resource( $request, $operation ) {
        $course_id = $this->authorized_course_id( $request );
        if ( is_wp_error( $course_id ) ) return $course_id;

        $enabled = $this->authoring_enabled();
        if ( is_wp_error( $enabled ) ) return $enabled;

        $resource_id = 'create' === $operation ? 0 : $this->route_id( $request, 'resource_id' );
        if ( 'create' !== $operation && $resource_id < 1 ) {
            return $this->error( 'invalid_resource_id', 'A positive resource ID is required.', 400 );
        }

        $params = $this->body_params( $request );
        if ( ! is_array( $params ) ) return $this->error( 'invalid_resource_body', 'Request body must be a JSON object.', 400 );
        $validated = $this->validate_mutation_body( $params, $operation );
        if ( is_wp_error( $validated ) ) return $validated;

        if ( 'create' === $operation && $this->is_derived_resource_url( $validated['fields']['url'] ?? '', $course_id, 0 ) ) {
            return $this->error( 'derived_resource_url_forbidden', 'A generated LMS or Library delivery URL cannot be stored as source metadata.', 400 );
        }

        $idle = $this->require_idle_connection();
        if ( is_wp_error( $idle ) ) return $idle;

        $payload = $params;
        unset( $payload['idempotency_key'] );
        $payload = [
            'course_id' => $course_id,
            'resource_id' => $resource_id,
            'body' => $payload,
        ];
        $claim = $this->idempotency_store->claim(
            get_current_user_id(),
            'lms_resource.' . $course_id . '.' . $operation . '.' . $resource_id,
            $validated['idempotency_key'],
            $payload
        );
        if ( is_wp_error( $claim ) ) return $claim;

        if ( ! $claim->is_fresh() ) {
            if ( null === $claim->response() ) {
                return $this->error( 'resource_operation_in_progress', 'The resource mutation is still being reconciled; retain this idempotency key and retry after it completes.', 409 );
            }
            return $this->response( $this->idempotency_store->replay( $claim ), $claim->status() );
        }
        if ( method_exists( $claim, 'is_recovery' ) && $claim->is_recovery() ) {
            return $this->error( 'resource_operation_outcome_unknown', 'The earlier resource mutation has an unresolved outcome. Keep the idempotency key and reconcile before trying again.', 503 );
        }

        $syllabus_id = $validated['syllabus_id'];
        if ( 'create' !== $operation ) {
            $read = $this->read_resources( $course_id );
            if ( is_wp_error( $read ) ) {
                $this->release_without_effects( $claim );
                return $read;
            }
            $existing = $this->find_resource( $read['resources'], $resource_id );
            if ( null === $existing ) {
                $this->release_without_effects( $claim );
                return $this->error( 'resource_not_found', 'Resource not found for this course.', 404 );
            }
            $syllabus_id = (int) $existing['syllabus_id'];
            if ( 'update' === $operation && $this->is_derived_resource_url( $validated['fields']['url'] ?? '', $course_id, $resource_id ) ) {
                $this->release_without_effects( $claim );
                return $this->error( 'derived_resource_url_forbidden', 'A generated LMS or Library delivery URL cannot be stored as source metadata.', 400 );
            }
            $effective_access_mode = $read['course']['effective_access_mode'];
        } else {
            $course = $this->read_course( $course_id );
            if ( is_wp_error( $course ) ) {
                $this->release_without_effects( $claim );
                return $course;
            }
            $effective_access_mode = $course['effective_access_mode'];
        }

        $admitted = $this->admit_library_references(
            $operation,
            'create' === $operation ? null : $existing,
            $validated['fields']
        );
        if ( is_wp_error( $admitted ) ) {
            $this->release_without_effects( $claim );
            return $admitted;
        }

        $receipt_completed = false;
        $before_commit = function( $result ) use ( $claim, $effective_access_mode, $course_id, &$receipt_completed ) {
            $response = $this->mutation_projection( $result, $effective_access_mode, $course_id );
            if ( is_wp_error( $response ) ) return $response;
            $completed = $this->idempotency_store->complete( $claim, $response, 200 );
            if ( is_wp_error( $completed ) || false === $completed ) {
                return $this->error( 'resource_receipt_failed', 'The resource mutation receipt could not be saved.', 503 );
            }
            $receipt_completed = true;
            return true;
        };

        try {
            $result = $this->draft_write_service->mutate_resource(
                $course_id,
                $operation,
                $resource_id,
                $syllabus_id,
                $validated['fields'],
                $validated['expected_revision'],
                $before_commit
            );
        } catch ( Throwable $error ) {
            return $this->error( 'resource_operation_outcome_unknown', 'The resource mutation outcome could not be confirmed. Keep the idempotency key and reconcile before trying again.', 503 );
        }

        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            if ( is_array( $data ) && true === ( $data['resource_effects_absent'] ?? false ) ) {
                $this->release_without_effects( $claim );
            }
            return $result;
        }
        if ( ! $receipt_completed ) {
            return $this->error( 'resource_receipt_missing', 'The resource mutation completed without its atomic idempotency receipt.', 503 );
        }

        $response = $this->mutation_projection( $result, $effective_access_mode, $course_id );
        return is_wp_error( $response ) ? $response : $this->response( $response );
    }

    private function authorized_course_id( $request ) {
        $course_id = $this->route_id( $request, 'id' );
        if ( $course_id < 1 ) return $this->error( 'invalid_course_id', 'A positive course ID is required.', 400 );
        $allowed = call_user_func( $this->check_edit_permission, $course_id );
        if ( is_wp_error( $allowed ) ) return $allowed;
        if ( ! $allowed ) return $this->error( 'forbidden', 'Access denied.', 403 );
        return $course_id;
    }

    private function read_resources( $course_id, $include_external_urls = false ) {
        $course = $this->read_course( $course_id );
        if ( is_wp_error( $course ) ) return $course;

        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
        }
        $wpdb->last_error = '';
        try {
            $snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
        } catch ( Throwable $error ) {
            return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
        }
        if ( $this->database_read_failed( $wpdb ) ) return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
        if ( is_wp_error( $snapshot ) ) {
            $data = (array) $snapshot->get_error_data();
            if ( 404 === (int) ( $data['status'] ?? 0 ) || 'not_found' === $snapshot->get_error_code() ) {
                return $this->error( 'course_not_found', 'Course not found.', 404 );
            }
            return $snapshot;
        }
        if ( ! is_array( $snapshot ) || ! isset( $snapshot['revision_attachments'] ) || ! is_array( $snapshot['revision_attachments'] ) ) {
            return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
        }

        $indexed = [];
        foreach ( $snapshot['revision_attachments'] as $record ) {
            if ( ! is_array( $record ) && ! is_object( $record ) ) return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
            $raw = is_object( $record ) ? get_object_vars( $record ) : $record;
            $resource = $this->project_resource( $raw, $raw['syllabus_id'] ?? null, $course_id, $include_external_urls );
            if ( is_wp_error( $resource ) ) return $resource;
            $indexed[] = [
                'resource' => $resource,
                'sort_order' => (int) ( $raw['sort_order'] ?? 0 ),
            ];
        }
        usort( $indexed, static function( $left, $right ) {
            $scope = (int) $left['resource']['syllabus_id'] <=> (int) $right['resource']['syllabus_id'];
            if ( 0 !== $scope ) return $scope;
            $order = (int) $left['sort_order'] <=> (int) $right['sort_order'];
            if ( 0 !== $order ) return $order;
            return (int) $left['resource']['id'] <=> (int) $right['resource']['id'];
        } );

        return [
            'course' => $course,
            'resources' => array_map( static function( $entry ) { return $entry['resource']; }, $indexed ),
        ];
    }

    private function read_course( $course_id ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) ) {
            return $this->error( 'course_read_failed', 'The canonical course settings could not be checked.', 503 );
        }
        $wpdb->last_error = '';
        try {
            $query = $wpdb->prepare(
                'SELECT id, content_revision, access_mode, requires_enrollment FROM %i WHERE id = %d',
                $wpdb->prefix . 'iarf_lms_courses',
                (int) $course_id
            );
            if ( ! is_string( $query ) || $this->database_read_failed( $wpdb ) ) {
                return $this->error( 'course_read_failed', 'The canonical course settings could not be checked.', 503 );
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed query above binds every table identifier and input through $wpdb->prepare(); its result and SQL error are checked separately.
            $row = $wpdb->get_row( $query );
        } catch ( Throwable $error ) {
            return $this->error( 'course_read_failed', 'The canonical course settings could not be checked.', 503 );
        }
        if ( $this->database_read_failed( $wpdb ) ) return $this->error( 'course_read_failed', 'The canonical course settings could not be checked.', 503 );
        if ( ! $row ) return $this->error( 'course_not_found', 'Course not found.', 404 );
        $record = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
        if ( ! isset( $record['id'], $record['content_revision'] ) ) return $this->error( 'course_read_failed', 'The canonical course settings could not be checked.', 503 );
        if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) return $this->error( 'course_read_failed', 'The canonical course access mode could not be checked.', 503 );

        return [
            'id' => (int) $record['id'],
            'content_revision' => (int) $record['content_revision'],
            'effective_access_mode' => IARF_LMS_Access_Policy::normalize_access_mode( (object) $record ),
        ];
    }

    private function project_resource( array $record, $syllabus_id, $course_id = 0, $include_external_url = false ) {
        $id = (int) ( $record['id'] ?? 0 );
        $scope = is_numeric( $syllabus_id ) ? (int) $syllabus_id : -1;
        if ( $id < 1 || $scope < 0 ) return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
        if ( ! class_exists( 'IARF_LMS_Syllabus_Contract' ) || ! class_exists( 'IARF_LMS_Document_Resource_Resolver' ) ) {
            return $this->error( 'resource_read_failed', 'Course resources could not be read.', 503 );
        }
        $sync_mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( [], $record );
        if ( is_wp_error( $sync_mode ) ) return $this->error( 'resource_read_failed', 'Course resource ownership metadata could not be checked.', 503 );
        $options = IARF_LMS_Document_Resource_Resolver::decode_stored_options( $record['document_options'] ?? [] );
        if ( ! is_array( $options ) ) return $this->error( 'resource_read_failed', 'Course resource alternatives could not be read.', 503 );

        $reading_starts = IARF_LMS_Resource_Reading_Start_Service::writable_input( $record['reading_starts'] ?? null );
        if ( is_wp_error( $reading_starts ) ) return $this->error( 'resource_read_failed', 'Course resource reading starts could not be read.', 503 );


        $resource = [
            'id' => $id,
            'title' => (string) ( $record['custom_title'] ?? $record['title'] ?? '' ),
            'description' => (string) ( $record['description'] ?? '' ),
            'syllabus_id' => $scope,
            'library_item_id' => max( 0, (int) ( $record['library_item_id'] ?? 0 ) ),
            'library_sync_mode' => $sync_mode,
            'document_options' => $options,
            'reading_starts' => $reading_starts,
        ];
        if ( $include_external_url ) {
            $url = $this->safe_external_resource_url( $record['url'] ?? null, (int) $course_id, $id );
            if ( null !== $url ) $resource['url'] = $url;
        }
        return $resource;
    }

    private function mutation_projection( $result, $effective_access_mode, $course_id ) {
        if ( ! is_array( $result ) ) return $this->error( 'resource_write_failed', 'The resource mutation returned an invalid result.', 503 );
        $syllabus_id = (int) ( $result['syllabus_id'] ?? -1 );
        if ( $syllabus_id < 0 ) return $this->error( 'resource_write_failed', 'The resource mutation returned an invalid course location.', 503 );
        $resource = null;
        if ( isset( $result['resource'] ) ) {
            $raw = is_object( $result['resource'] ) ? get_object_vars( $result['resource'] ) : $result['resource'];
            if ( ! is_array( $raw ) ) return $this->error( 'resource_write_failed', 'The resource mutation returned invalid resource metadata.', 503 );
            $raw['syllabus_id'] = $syllabus_id;
            $resource = $this->project_resource( $raw, $syllabus_id, (int) $course_id, true );
            if ( is_wp_error( $resource ) ) return $resource;
        }

        $resource_id = (int) ( $result['resource_id'] ?? 0 );
        $revision = (int) ( $result['content_revision'] ?? 0 );
        if ( $resource_id < 1 || $revision < 1 ) return $this->error( 'resource_write_failed', 'The resource mutation returned an incomplete revision receipt.', 503 );

        $response = [
            'course_id' => (int) $course_id,
            'resource' => $resource,
            'resource_id' => $resource_id,
            'content_revision' => $revision,
            'effective_access_mode' => (string) $effective_access_mode,
            'syllabus_id' => $syllabus_id,
        ];
        // The syllabus tokens from just before and just after this write, taken
        // inside its transaction. A plan holding the before token may advance
        // to the after token; any other holder keeps its own and is refused at
        // its next save instead of silently adopting this write's neighbours.
        $before = $result['syllabus_revision_before'] ?? null;
        $after = $result['syllabus_revision_after'] ?? null;
        if ( is_string( $before ) && is_string( $after )
            && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $before )
            && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $after ) ) {
            $response['syllabus_revision_before'] = $before;
            $response['syllabus_revision_after'] = $after;
        }
        return $response;
    }

    private function validate_mutation_body( array $params, $operation ) {
        $common = [ 'expected_revision', 'idempotency_key' ];
        $metadata = [ 'title', 'description', 'url', 'library_item_id', 'library_sync_mode', 'library_version_id', 'document_options', 'reading_starts', 'private_library_item_id' ];
        $allowed = 'detach' === $operation ? $common : array_merge( $common, $metadata, 'create' === $operation ? [ 'syllabus_id' ] : [] );
        if ( 'create' !== $operation ) $allowed = array_values( array_diff( $allowed, [ 'private_library_item_id' ] ) );
        foreach ( array_keys( $params ) as $field ) {
            if ( ! in_array( $field, $allowed, true ) ) return $this->error( 'unknown_resource_field', 'Request contains an unsupported resource field.', 400, [ 'field' => $field ] );
        }
        if ( ! isset( $params['expected_revision'] ) || ! is_int( $params['expected_revision'] ) || $params['expected_revision'] < 1 ) {
            return $this->error( 'expected_revision_required', 'expected_revision must be a positive integer content_revision.', 428 );
        }
        if ( ! isset( $params['idempotency_key'] ) || ! is_string( $params['idempotency_key'] ) ) {
            return $this->error( 'idempotency_key_required', 'A stable idempotency_key is required for every resource mutation.', 400 );
        }
        $key = IARF_Request_Idempotency_Store::key_from_request( null, $params );
        if ( is_wp_error( $key ) ) return $key;
        if ( '' === $key ) return $this->error( 'idempotency_key_required', 'A stable idempotency_key is required for every resource mutation.', 400 );

        $fields = [];
        foreach ( $metadata as $field ) {
            if ( ! array_key_exists( $field, $params ) ) continue;
            $value = $params[$field];
            if ( 'title' === $field || 'description' === $field || 'url' === $field ) {
                if ( ! is_string( $value ) ) return $this->error( 'invalid_resource_field', "{$field} must be a string.", 400, [ 'field' => $field ] );
            } elseif ( 'library_item_id' === $field ) {
                if ( ! is_int( $value ) || $value < 0 ) return $this->error( 'invalid_resource_field', 'library_item_id must be a non-negative integer.', 400, [ 'field' => $field ] );
            } elseif ( 'library_version_id' === $field || 'private_library_item_id' === $field ) {
                if ( ! is_int( $value ) || $value < 1 ) return $this->error( 'invalid_resource_field', "{$field} must be a positive integer.", 400, [ 'field' => $field ] );
            } elseif ( 'library_sync_mode' === $field ) {
                if ( ! is_string( $value ) || ! in_array( $value, [ 'owned', 'linked' ], true ) ) return $this->error( 'invalid_resource_field', 'library_sync_mode must be owned or linked.', 400, [ 'field' => $field ] );
            } elseif ( 'document_options' === $field && ( ! is_array( $value ) || ! $this->is_list( $value ) ) ) {
                return $this->error( 'invalid_resource_field', 'document_options must be an array.', 400, [ 'field' => $field ] );
            } elseif ( 'reading_starts' === $field && ( ! is_array( $value ) || ! $this->is_list( $value ) ) ) {
                return $this->error( 'invalid_resource_field', 'reading_starts must be an array.', 400, [ 'field' => $field ] );
            }
            $fields[$field] = $value;
        }
        if ( 'create' === $operation && ( ! isset( $fields['title'] ) || '' === trim( $fields['title'] ) ) ) {
            return $this->error( 'resource_title_required', 'A new resource requires a non-empty title.', 400, [ 'field' => 'title' ] );
        }
        $syllabus_id = 0;
        if ( 'create' === $operation && array_key_exists( 'syllabus_id', $params ) ) {
            if ( ! is_int( $params['syllabus_id'] ) || $params['syllabus_id'] < 0 ) return $this->error( 'invalid_resource_scope', 'syllabus_id must be a non-negative integer.', 400 );
            $syllabus_id = $params['syllabus_id'];
        }

        $private_valid = IARF_LMS_Library_Private_Resource_Admission::validate_request( $operation, $fields );
        if ( is_wp_error( $private_valid ) ) return $private_valid;

        return [
            'fields' => $fields,
            'expected_revision' => $params['expected_revision'],
            'idempotency_key' => $key,
            'syllabus_id' => $syllabus_id,
        ];
    }

    private function validate_list_query( array $query ) {
        $allowed = [ 'syllabus_id', 'page', 'per_page' ];
        foreach ( array_keys( $query ) as $field ) {
            if ( ! in_array( $field, $allowed, true ) ) return $this->error( 'unknown_resource_query', 'Request contains an unsupported resource filter.', 400, [ 'field' => $field ] );
        }
        $syllabus_id = null;
        if ( array_key_exists( 'syllabus_id', $query ) ) {
            $syllabus_id = $this->query_integer( $query['syllabus_id'] );
            if ( null === $syllabus_id || $syllabus_id < 0 ) return $this->error( 'invalid_resource_scope', 'syllabus_id must be a non-negative integer.', 400 );
        }
        $page = array_key_exists( 'page', $query ) ? $this->query_integer( $query['page'] ) : 1;
        $per_page = array_key_exists( 'per_page', $query ) ? $this->query_integer( $query['per_page'] ) : 50;
        if ( null === $page || $page < 1 ) return $this->error( 'invalid_resource_page', 'page must be a positive integer.', 400 );
        if ( null === $per_page || $per_page < 1 || $per_page > 100 ) return $this->error( 'invalid_resource_page_size', 'per_page must be between 1 and 100.', 400 );
        return [ 'syllabus_id' => $syllabus_id, 'page' => $page, 'per_page' => $per_page ];
    }

    private function query_integer( $value ) {
        if ( is_int( $value ) ) return $value;
        if ( ! is_string( $value ) || ! preg_match( '/\A(?:0|[1-9][0-9]*)\z/', $value ) ) return null;
        $integer = filter_var( $value, FILTER_VALIDATE_INT );
        return false === $integer ? null : (int) $integer;
    }

    private function require_idle_connection() {
        global $wpdb;
        try {
            if ( is_callable( $this->lifecycle_factory ) ) {
                $transaction = call_user_func( $this->lifecycle_factory, $wpdb );
            } elseif ( class_exists( 'IARF_LMS_Course_Lifecycle_Transaction' ) ) {
                $transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
            } else {
                return $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
            }
            if ( ! is_object( $transaction ) || ! method_exists( $transaction, 'require_idle' ) ) {
                return $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
            }
            $idle = $transaction->require_idle();
        } catch ( Throwable $error ) {
            return $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
        }
        return true === $idle || is_wp_error( $idle ) ? $idle : $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
    }

    private function authoring_enabled() {
        if ( IARF_LMS_Migration_Gate::writes_enabled() ) return true;
        return $this->error( 'lms_migration_pending', IARF_LMS_Migration_Gate::MESSAGE, 503 );
    }

    private function safe_external_resource_url( $url, $course_id, $resource_id ) {
        if ( ! is_string( $url ) || '' === $url || $url !== trim( $url ) || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) ) return null;
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            || '' === (string) ( $parts['host'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] )
            || $this->is_derived_resource_url( $url, (int) $course_id, (int) $resource_id ) ) return null;
        return $url;
    }

    private function is_derived_resource_url( $url, $course_id, $resource_id ) {
        if ( ! is_string( $url ) || '' === $url ) return false;
        if ( IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $url ) ) return true;
        if ( (int) $resource_id > 0 && is_object( $this->draft_write_service ) && method_exists( $this->draft_write_service, 'is_derived_attachment_download_url' ) ) {
            if ( $this->draft_write_service->is_derived_attachment_download_url( $url, (int) $course_id, (int) $resource_id ) ) return true;
        }
        if ( ! class_exists( 'IARF_LMS_Attachment_Download_Source' ) || ! function_exists( 'rest_url' ) ) return false;
        $sample = rest_url( 'iarf-lms/v1/courses/' . (int) $course_id . '/attachments/1/download' );
        $marker = '/attachments/1/download';
        $marker_at = strrpos( $sample, $marker );
        if ( false === $marker_at ) return false;
        $prefix = substr( $sample, 0, $marker_at ) . '/attachments/';
        if ( 0 !== strpos( $url, $prefix ) ) return false;
        $tail = substr( $url, strlen( $prefix ) );
        if ( ! preg_match( '/\A([1-9][0-9]*)\/download(?:[?#].*)?\z/', $tail, $matches ) ) return false;
        return IARF_LMS_Attachment_Download_Source::is_derived_url( $url, (int) $course_id, (int) $matches[1] );
    }

    /** @phpstan-impure Reads mutable database connection state. */
    private function database_read_failed( $database ) {
        return ! isset( $database->last_error ) || ! is_string( $database->last_error ) || '' !== $database->last_error;
    }

    private function release_without_effects( $claim ) {
        try {
            $this->idempotency_store->release_without_effects( $claim );
        } catch ( Throwable $error ) {
            // A failed release leaves the durable claim in place for safe reconciliation.
        }
    }

    /**
     * Check only newly selected Library references. Unrelated edits do not
     * reauthorize legacy links that may have changed access since save.
     */
    private function admit_library_references( $operation, $existing, array $fields ) {
        if ( array_key_exists( 'private_library_item_id', $fields ) ) {
            $admitted = IARF_LMS_Library_Private_Resource_Admission::describe( $fields['private_library_item_id'], [ $fields['library_version_id'] ] );
            return is_wp_error( $admitted ) ? $admitted : true;
        }

		$has_existing_resource = is_array( $existing );
        $existing = is_array( $existing ) ? $existing : [];
        $candidate_item_id = array_key_exists( 'library_item_id', $fields )
            ? (int) $fields['library_item_id']
            : (int) ( $existing['library_item_id'] ?? 0 );
        $candidate_sync_mode = array_key_exists( 'library_sync_mode', $fields )
            ? (string) $fields['library_sync_mode']
            : (string) ( $existing['library_sync_mode'] ?? 'owned' );
        $mode_conversion = $has_existing_resource && $candidate_sync_mode !== (string) ( $existing['library_sync_mode'] ?? 'owned' );
        if ( $mode_conversion && class_exists( 'IARF_LMS_Syllabus_Contract' ) ) {
            $mode_validation = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( $fields, $existing );
            if ( is_wp_error( $mode_validation ) ) return $mode_validation;
        }
        $has_version_pin = array_key_exists( 'library_version_id', $fields );
        if ( $has_version_pin && ( 'linked' !== $candidate_sync_mode || $candidate_item_id < 1 ) ) {
            return $this->error( 'library_version_binding_invalid', 'library_version_id is valid only for a linked resource with a positive Library item.', 400 );
        }
        $primary_changed = 'create' === $operation
            || ( array_key_exists( 'library_item_id', $fields ) && $candidate_item_id !== (int) ( $existing['library_item_id'] ?? 0 ) )
            || ( array_key_exists( 'library_sync_mode', $fields ) && $candidate_sync_mode !== (string) ( $existing['library_sync_mode'] ?? 'owned' ) )
            || $has_version_pin;

        if ( $primary_changed && 'linked' === $candidate_sync_mode && $candidate_item_id > 0 ) {
            if ( ! $has_version_pin ) {
                return $this->error( 'library_version_binding_required', 'A newly linked resource selection requires an exact Library version.', 400 );
            }
            $admitted = IARF_LMS_Library_Resource_Admission::describe( $candidate_item_id, [ $fields['library_version_id'] ] );
            if ( is_wp_error( $admitted ) ) return $admitted;
        }

        if ( ! array_key_exists( 'document_options', $fields ) ) return true;
        $old_options = is_array( $existing['document_options'] ?? null ) ? $existing['document_options'] : [];
        foreach ( $fields['document_options'] as $option ) {
            if ( ! is_array( $option ) || ! isset( $option['library_item_id'] ) || ! is_int( $option['library_item_id'] ) || $option['library_item_id'] < 1 ) {
                // The syllabus contract reports the precise input error inside
                // the writer. Do not issue a Library request for malformed IDs.
                continue;
            }
            $pins = isset( $option['version_ids'] ) && is_array( $option['version_ids'] ) ? array_values( $option['version_ids'] ) : [];
            $unchanged = false;
            foreach ( $old_options as $old_option ) {
                if ( ! is_array( $old_option ) || (int) ( $old_option['library_item_id'] ?? 0 ) !== $option['library_item_id'] ) continue;
                $old_pins = isset( $old_option['version_ids'] ) && is_array( $old_option['version_ids'] ) ? array_values( $old_option['version_ids'] ) : [];
                if ( $old_pins === $pins ) {
                    $unchanged = true;
                    break;
                }
            }
            if ( $unchanged ) continue;
            $admitted = IARF_LMS_Library_Resource_Admission::describe( $option['library_item_id'], $pins );
            if ( is_wp_error( $admitted ) ) return $admitted;
        }
        return true;
    }

    private function find_resource( array $resources, $resource_id ) {
        foreach ( $resources as $resource ) {
            if ( (int) ( $resource['id'] ?? 0 ) === (int) $resource_id ) return $resource;
        }
        return null;
    }

    private function query_params( $request ) {
        if ( is_object( $request ) && method_exists( $request, 'get_query_params' ) ) {
            $query = $request->get_query_params();
            return is_array( $query ) ? $query : [];
        }
        return [];
    }

    private function body_params( $request ) {
        if ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
            $params = $request->get_json_params();
            return is_array( $params ) ? $params : null;
        }
        return null;
    }

    private function route_id( $request, $key ) {
        if ( ! is_object( $request ) && ! is_array( $request ) ) return 0;
        $value = $request[$key] ?? 0;
        if ( is_int( $value ) ) return $value;
        if ( is_string( $value ) && preg_match( '/\A[0-9]+\z/', $value ) ) return (int) $value;
        return 0;
    }

    private function is_list( array $value ) {
        return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
    }

    private function response( array $data, $status = 200 ) {
        return new WP_REST_Response( $data, (int) $status );
    }

    private function error( $code, $message, $status, array $extra = [] ) {
        return new WP_Error( $code, $message, array_merge( [ 'status' => (int) $status ], $extra ) );
    }
}
