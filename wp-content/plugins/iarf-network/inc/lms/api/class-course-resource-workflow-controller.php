<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-resource-upload-service.php';
require_once __DIR__ . '/../services/class-lms-migration-gate.php';
require_once __DIR__ . '/../services/class-lms-connections.php';

/** Coordinates one course-resource upload through the existing LMS media lifecycle. */
final class IARF_LMS_Course_Resource_Workflow_Controller {
	private $check_edit_permission;
	private $resource_controller;
	private $media_upload_controller;
	private $upload_service;
	private $feature_enabled;
	private $migration_ready;
	private $lifecycle_factory;

	public function __construct( callable $check_edit_permission, $resource_controller, $media_upload_controller, $upload_service = null, ?callable $feature_enabled = null, ?callable $migration_ready = null, ?callable $lifecycle_factory = null ) {
		$this->check_edit_permission = $check_edit_permission;
		$this->resource_controller = $resource_controller;
		$this->media_upload_controller = $media_upload_controller;
		$this->feature_enabled = $feature_enabled;
		$this->migration_ready = $migration_ready;
		$this->lifecycle_factory = $lifecycle_factory;
		$this->upload_service = $upload_service ?: new IARF_LMS_Resource_Upload_Service( $this->upload_callbacks() );
	}

	public function prepare_upload( $request ) {
		$course_id = $this->authorized_course_id( $request );
		if ( is_wp_error( $course_id ) ) return $course_id;
		$ready = $this->authorize_upload( $course_id, get_current_user_id() );
		if ( is_wp_error( $ready ) ) return $ready;
		$body = $this->body_params( $request );
		if ( ! is_array( $body ) ) return $this->error( 'invalid_resource_upload_body', 'Request body must be a JSON object.', 400 );
		$valid = $this->validate_prepare_body( $body );
		if ( is_wp_error( $valid ) ) return $valid;
		$idle = $this->require_idle_connection();
		if ( is_wp_error( $idle ) ) return $idle;
		$result = $this->invoke_upload_service( 'prepare', [ $course_id, (int) get_current_user_id(), $body ] );
		return $this->rest_result( $result );
	}

	public function inspect_upload( $request ) {
		$course_id = $this->authorized_course_id( $request );
		if ( is_wp_error( $course_id ) ) return $course_id;
		$ready = $this->authorize_upload( $course_id, get_current_user_id() );
		if ( is_wp_error( $ready ) ) return $ready;
		if ( $this->query_params( $request ) || $this->body_params( $request ) ) return $this->error( 'invalid_resource_upload_inspection', 'Upload inspection does not accept extra query or body fields.', 400 );
		$operation_id = $this->route_scalar( $request, 'operation_id' );
		if ( ! is_string( $operation_id ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $operation_id ) ) return $this->error( 'resource_upload_operation_id_invalid', 'operation_id must be a 64-character hexadecimal identifier.', 400 );
		$idle = $this->require_idle_connection();
		if ( is_wp_error( $idle ) ) return $idle;
		$result = $this->invoke_upload_service( 'inspect', [ $course_id, (int) get_current_user_id(), strtolower( $operation_id ) ] );
		return $this->rest_result( $result );
	}

	public function complete_upload( $request ) {
		return $this->action_upload( $request, 'complete' );
	}

	public function cancel_upload( $request ) {
		return $this->action_upload( $request, 'cancel' );
	}

	private function action_upload( $request, $action ) {
		$course_id = $this->authorized_course_id( $request );
		if ( is_wp_error( $course_id ) ) return $course_id;
		$ready = $this->authorize_upload( $course_id, get_current_user_id() );
		if ( is_wp_error( $ready ) ) return $ready;
		$operation_id = $this->route_scalar( $request, 'operation_id' );
		if ( ! is_string( $operation_id ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $operation_id ) ) return $this->error( 'resource_upload_operation_id_invalid', 'operation_id must be a 64-character hexadecimal identifier.', 400 );
		$body = $this->body_params( $request );
		if ( ! is_array( $body ) ) return $this->error( 'invalid_resource_upload_body', 'Request body must be a JSON object.', 400 );
		$valid = $this->validate_action_body( $body );
		if ( is_wp_error( $valid ) ) return $valid;
		$idle = $this->require_idle_connection();
		if ( is_wp_error( $idle ) ) return $idle;
		$result = $this->invoke_upload_service( $action, [ $course_id, (int) get_current_user_id(), strtolower( $operation_id ), $body ] );
		return $this->rest_result( $result );
	}

	private function upload_callbacks() {
		return [
			'authorize' => function( $course_id, $actor_id ) {
				return $this->authorize_upload( (int) $course_id, (int) $actor_id );
			},
			'create' => function( $course_id, array $body ) {
				$auth = $this->authorize_upload( (int) $course_id, (int) get_current_user_id() );
				if ( is_wp_error( $auth ) ) return $auth;
				$request = $this->internal_request( 'POST', '/iarf-lms/v1/courses/' . (int) $course_id . '/resources', [ 'id' => (int) $course_id ], $body );
				if ( is_wp_error( $request ) ) return $request;
				if ( ! is_object( $this->resource_controller ) || ! method_exists( $this->resource_controller, 'create_resource' ) ) return $this->error( 'resource_create_unavailable', 'Course resource creation is unavailable.', 503 );
				return $this->unwrap_result( $this->resource_controller->create_resource( $request ) );
			},
			'start' => function( $course_id, $resource_id, array $body ) {
				$auth = $this->authorize_upload( (int) $course_id, (int) get_current_user_id() );
				if ( is_wp_error( $auth ) ) return $auth;
				$request = $this->internal_request( 'POST', '/iarf-lms/v1/courses/' . (int) $course_id . '/media-uploads/google-drive', [ 'id' => (int) $course_id ], $body );
				if ( is_wp_error( $request ) ) return $request;
				if ( ! is_object( $this->media_upload_controller ) || ! method_exists( $this->media_upload_controller, 'start_course_media_drive_upload' ) ) return $this->error( 'resource_upload_start_unavailable', 'The existing course media upload route is unavailable.', 503 );
				return $this->unwrap_result( $this->media_upload_controller->start_course_media_drive_upload( $request ) );
			},
			'complete' => function( $course_id, $resource_id, array $body ) {
				$auth = $this->authorize_upload( (int) $course_id, (int) get_current_user_id() );
				if ( is_wp_error( $auth ) ) return $auth;
				$request = $this->internal_request( 'POST', '/iarf-lms/v1/courses/' . (int) $course_id . '/media-uploads/google-drive/complete', [ 'id' => (int) $course_id ], $body );
				if ( is_wp_error( $request ) ) return $request;
				if ( ! is_object( $this->media_upload_controller ) || ! method_exists( $this->media_upload_controller, 'complete_course_media_drive_upload' ) ) return $this->error( 'resource_upload_complete_unavailable', 'The existing course media completion route is unavailable.', 503 );
				return $this->unwrap_result( $this->media_upload_controller->complete_course_media_drive_upload( $request ) );
			},
			'detach' => function( $course_id, $resource_id, array $body ) {
				$auth = $this->authorize_upload( (int) $course_id, (int) get_current_user_id() );
				if ( is_wp_error( $auth ) ) return $auth;
				unset( $body['resource_upload_id'] );
				$request = $this->internal_request( 'DELETE', '/iarf-lms/v1/courses/' . (int) $course_id . '/resources/' . (int) $resource_id, [ 'id' => (int) $course_id, 'resource_id' => (int) $resource_id ], $body );
				if ( is_wp_error( $request ) ) return $request;
				if ( ! is_object( $this->resource_controller ) || ! method_exists( $this->resource_controller, 'detach_resource' ) ) return $this->error( 'resource_detach_unavailable', 'Course resource detachment is unavailable.', 503 );
				return $this->unwrap_result( $this->resource_controller->detach_resource( $request ) );
			},
			'inspect' => function( $course_id, $resource_id, $version_id ) {
				$auth = $this->authorize_upload( (int) $course_id, (int) get_current_user_id() );
				if ( is_wp_error( $auth ) ) return $auth;
				return $this->inspect_canonical_source( (int) $course_id, (int) $resource_id, (int) $version_id );
			},
		];
	}

	private function inspect_canonical_source( $course_id, $resource_id, $version_id ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The canonical course source could not be inspected.', 503 );
		}
		$wpdb->last_error = '';
		try {
			$course_sql = $wpdb->prepare( 'SELECT id,content_revision,status FROM %i WHERE id = %d', $wpdb->prefix . 'iarf_lms_courses', $course_id );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed query above binds every table identifier and input through $wpdb->prepare(); its result and SQL error are checked separately.
			$course_row = is_string( $course_sql ) ? $wpdb->get_row( $course_sql ) : null;
		} catch ( Throwable $error ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The canonical course revision could not be checked.', 503 );
		}
		if ( $this->database_read_failed( $wpdb ) ) return $this->error( 'resource_upload_inspection_unavailable', 'The canonical course revision could not be checked.', 503 );
		$course = $this->row_array( $course_row );
		if ( ! is_array( $course ) || (int) ( $course['id'] ?? 0 ) !== $course_id || (int) ( $course['content_revision'] ?? 0 ) < 1 ) {
			return $this->error( 'course_not_found', 'The course is not available.', 404 );
		}

		$wpdb->last_error = '';
		try {
			$attachment_sql = $wpdb->prepare(
				'SELECT id FROM %i WHERE course_id = %d AND id = %d',
				$wpdb->prefix . 'iarf_lms_attachments',
				$course_id,
				$resource_id
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed query above binds every table identifier and input through $wpdb->prepare(); its result and SQL error are checked separately.
			$attachment_row = is_string( $attachment_sql ) ? $wpdb->get_row( $attachment_sql ) : null;
		} catch ( Throwable $error ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The course resource could not be checked.', 503 );
		}
		if ( $this->database_read_failed( $wpdb ) ) return $this->error( 'resource_upload_inspection_unavailable', 'The course resource could not be checked.', 503 );
		$attachment = $this->row_array( $attachment_row );
		if ( ! is_array( $attachment ) || (int) ( $attachment['id'] ?? 0 ) !== $resource_id ) {
			return [ 'exists' => false, 'library_version_id' => 0, 'readiness' => 'pending', 'track_ready' => false, 'content_revision' => (int) $course['content_revision'], 'published' => false ];
		}

		$wpdb->last_error = '';
		try {
			$version_sql = $wpdb->prepare( 'SELECT id,readiness_status FROM %i WHERE id = %d', $wpdb->prefix . 'free_library_item_versions', $version_id );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed query above binds every table identifier and input through $wpdb->prepare(); its result and SQL error are checked separately.
			$version_row = is_string( $version_sql ) ? $wpdb->get_row( $version_sql ) : null;
		} catch ( Throwable $error ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The canonical Library version could not be checked.', 503 );
		}
		if ( $this->database_read_failed( $wpdb ) ) return $this->error( 'resource_upload_inspection_unavailable', 'The canonical Library version could not be checked.', 503 );
		$version = $this->row_array( $version_row );
		if ( ! is_array( $version ) || (int) ( $version['id'] ?? 0 ) !== $version_id ) {
			return $this->error( 'resource_upload_source_mismatch', 'The staged Library version is not available for this course resource.', 409 );
		}
		$readiness = (string) ( $version['readiness_status'] ?? '' );
		if ( ! in_array( $readiness, [ 'pending', 'ready', 'processing', 'failed' ], true ) ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The canonical Library version has an invalid readiness state.', 503 );
		}

		$wpdb->last_error = '';
		try {
			$track_sql = $wpdb->prepare(
				"SELECT t.id AS track_id,t.readiness_status AS track_readiness,s.library_version_id,s.readiness_status AS source_readiness FROM %i AS t INNER JOIN %i AS s ON s.track_id = t.id WHERE t.course_id = %d AND t.entity_type = %s AND t.entity_id = %d AND t.role = %s AND s.library_version_id = %d ORDER BY t.id ASC,s.id ASC",
				$wpdb->prefix . 'iarf_lms_media_tracks',
				$wpdb->prefix . 'iarf_lms_media_sources',
				$course_id,
				'attachment',
				$resource_id,
				'main',
				$version_id
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed query above binds every table identifier and input through $wpdb->prepare(); its result and SQL error are checked separately.
			$track_rows = is_string( $track_sql ) ? $wpdb->get_results( $track_sql ) : null;
		} catch ( Throwable $error ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The exact course media source could not be checked.', 503 );
		}
		if ( $this->database_read_failed( $wpdb ) || ! is_array( $track_rows ) ) return $this->error( 'resource_upload_inspection_unavailable', 'The exact course media source could not be checked.', 503 );
		if ( 1 !== count( $track_rows ) ) return $this->error( 'resource_upload_source_mismatch', 'The staged Library version is not attached to exactly one main course-resource track.', 409 );
		$track = $this->row_array( $track_rows[0] );
		if ( ! is_array( $track ) || (int) ( $track['library_version_id'] ?? 0 ) !== $version_id ) return $this->error( 'resource_upload_source_mismatch', 'The course media source does not match the staged Library version.', 409 );

		$published = false;
		if ( ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) return $this->error( 'resource_upload_inspection_unavailable', 'The published course snapshot could not be checked.', 503 );
		$wpdb->last_error = '';
		try {
			$snapshots = ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( [ $course_id ] );
		} catch ( Throwable $error ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The published course snapshot could not be checked.', 503 );
		}
		if ( $this->database_read_failed( $wpdb ) ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The published course snapshot could not be checked.', 503 );
		}
		$snapshot = $snapshots[$course_id] ?? null;
		if ( 'published' === (string) ( $course['status'] ?? '' ) && ! is_array( $snapshot ) ) {
			return $this->error( 'resource_upload_inspection_unavailable', 'The published course snapshot could not be verified.', 503 );
		}
		if ( is_array( $snapshot ) ) {
			if ( ! isset( $snapshot['attachments'] ) || ! is_array( $snapshot['attachments'] ) ) return $this->error( 'resource_upload_inspection_unavailable', 'The published course resource list could not be verified.', 503 );
			foreach ( $snapshot['attachments'] as $published_attachment ) {
				$published_attachment = $this->row_array( $published_attachment );
				if ( is_array( $published_attachment ) && (int) ( $published_attachment['id'] ?? 0 ) === $resource_id ) {
					$published = true;
					break;
				}
			}
		}

		return [
			'exists' => true,
			'library_version_id' => $version_id,
			'readiness' => $readiness,
			'track_ready' => 'ready' === (string) ( $track['track_readiness'] ?? '' ) && 'ready' === (string) ( $track['source_readiness'] ?? '' ),
			'content_revision' => (int) $course['content_revision'],
			'published' => $published,
		];
	}

	private function authorize_upload( $course_id, $actor_id ) {
		if ( $course_id < 1 || $actor_id < 1 || ! function_exists( 'get_current_user_id' ) || (int) get_current_user_id() !== (int) $actor_id ) return $this->error( 'forbidden', 'Access denied.', 403 );
		try {
			$allowed = call_user_func( $this->check_edit_permission, (int) $course_id );
		} catch ( Throwable $error ) {
			return $this->error( 'course_permission_unavailable', 'Course edit permission could not be checked.', 503 );
		}
		if ( is_wp_error( $allowed ) ) return $allowed;
		if ( true !== $allowed ) return $this->error( 'forbidden', 'Access denied.', 403 );
		$ready = $this->migration_ready();
		if ( is_wp_error( $ready ) ) return $ready;
		$enabled = $this->feature_is_enabled( 'localization_editor', (int) $course_id );
		if ( is_wp_error( $enabled ) ) return $enabled;
		if ( true !== $enabled ) return $this->error( 'lms_feature_disabled', 'Localized resource uploads are disabled for this course.', 503 );
		// The Library's upload service stores these files; without the Library there is nowhere to store them.
		if ( ! IARF_LMS_Connections::library() ) return $this->error( 'library_required', 'Uploading a file needs the Library, which is not connected on this site.', 409 );
		return true;
	}

	private function migration_ready() {
		if ( is_callable( $this->migration_ready ) ) {
			try { $ready = call_user_func( $this->migration_ready ); } catch ( Throwable $error ) { $ready = false; }
			if ( is_wp_error( $ready ) ) return $ready;
			return true === $ready ? true : $this->error( 'lms_migration_pending', IARF_LMS_Migration_Gate::MESSAGE, 503 );
		}
		return IARF_LMS_Migration_Gate::writes_enabled() ? true : $this->error( 'lms_migration_pending', IARF_LMS_Migration_Gate::MESSAGE, 503 );
	}

	private function feature_is_enabled( $feature, $course_id ) {
		if ( is_callable( $this->feature_enabled ) ) {
			try { $result = call_user_func( $this->feature_enabled, $feature, $course_id ); } catch ( Throwable $error ) { $result = false; }
			if ( is_wp_error( $result ) ) return $result;
			return true === $result;
		}
		if ( ! function_exists( 'get_option' ) ) return true;
		if ( get_option( 'iarf_lms_localization_editor_enabled', '0' ) === '1' ) return true;
		$canaries = get_option( 'iarf_lms_localization_canary_course_ids', [] );
		if ( ! is_array( $canaries ) ) $canaries = explode( ',', (string) $canaries );
		return in_array( (int) $course_id, array_map( 'intval', $canaries ), true );
	}

	private function require_idle_connection() {
		global $wpdb;
		try {
			$transaction = is_callable( $this->lifecycle_factory )
				? call_user_func( $this->lifecycle_factory, $wpdb )
				: ( class_exists( 'IARF_LMS_Course_Lifecycle_Transaction' ) ? new IARF_LMS_Course_Lifecycle_Transaction( $wpdb ) : null );
			if ( ! is_object( $transaction ) || ! method_exists( $transaction, 'require_idle' ) ) return $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
			$result = $transaction->require_idle();
		} catch ( Throwable $error ) {
			return $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
		}
		return true === $result || is_wp_error( $result ) ? $result : $this->error( 'course_transaction_state_unknown', 'Could not verify the database transaction state.', 503 );
	}

	private function validate_prepare_body( array $body ) {
		$allowed = [ 'title', 'description', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_sha256', 'language', 'expected_revision', 'idempotency_key' ];
		foreach ( array_keys( $body ) as $field ) if ( ! in_array( $field, $allowed, true ) ) return $this->error( 'unknown_resource_upload_field', 'Request contains an unsupported resource-upload field.', 400 );
		foreach ( [ 'title', 'syllabus_id', 'file_name', 'file_type', 'file_size', 'expected_revision', 'idempotency_key' ] as $field ) if ( ! array_key_exists( $field, $body ) ) return $this->error( 'resource_upload_field_required', 'A required resource-upload field is missing.', 400 );
		foreach ( [ 'title', 'file_name', 'file_type', 'idempotency_key' ] as $field ) if ( ! is_string( $body[$field] ) ) return $this->error( 'invalid_resource_upload_field', $field . ' must be a string.', 400 );
		if ( isset( $body['description'] ) && ! is_string( $body['description'] ) ) return $this->error( 'invalid_resource_upload_field', 'description must be a string.', 400 );
		if ( ! is_int( $body['syllabus_id'] ) || $body['syllabus_id'] < 0 || ! is_int( $body['file_size'] ) || $body['file_size'] < 1 || $body['file_size'] > 104857600 || ! is_int( $body['expected_revision'] ) || $body['expected_revision'] < 1 ) return $this->error( 'invalid_resource_upload_field', 'syllabus_id, file_size, and expected_revision must be valid positive integer values.', 400 );
		if ( isset( $body['expected_sha256'] ) && ( ! is_string( $body['expected_sha256'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $body['expected_sha256'] ) ) ) return $this->error( 'invalid_resource_upload_field', 'expected_sha256 must contain 64 hexadecimal characters.', 400 );
		if ( isset( $body['language'] ) && ! is_string( $body['language'] ) ) return $this->error( 'invalid_resource_upload_field', 'language must be a string.', 400 );
		if ( ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $body['idempotency_key'] ) ) return $this->error( 'invalid_resource_upload_field', 'idempotency_key must contain 16 to 128 supported characters.', 400 );
		return true;
	}

	private function validate_action_body( array $body ) {
		$exact = array_keys( $body );
		sort( $exact, SORT_STRING );
		$expected = [ 'expected_revision', 'idempotency_key' ];
		sort( $expected, SORT_STRING );
		if ( $exact !== $expected ) return $this->error( 'invalid_resource_upload_body', 'Upload completion and cancellation accept only expected_revision and idempotency_key.', 400 );
		if ( ! is_int( $body['expected_revision'] ) || $body['expected_revision'] < 1 || ! is_string( $body['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/', $body['idempotency_key'] ) ) return $this->error( 'invalid_resource_upload_body', 'expected_revision and idempotency_key are required and must be valid.', 400 );
		return true;
	}

	private function authorized_course_id( $request ) {
		$course_id = $this->route_int( $request, 'id' );
		if ( $course_id < 1 ) return $this->error( 'invalid_course_id', 'A positive course ID is required.', 400 );
		try { $allowed = call_user_func( $this->check_edit_permission, $course_id ); } catch ( Throwable $error ) { $allowed = $this->error( 'course_permission_unavailable', 'Course edit permission could not be checked.', 503 ); }
		if ( is_wp_error( $allowed ) ) return $allowed;
		return true === $allowed ? $course_id : $this->error( 'forbidden', 'Access denied.', 403 );
	}

	private function invoke_upload_service( $method, array $arguments ) {
		if ( ! is_object( $this->upload_service ) || ! method_exists( $this->upload_service, $method ) ) return $this->error( 'resource_upload_service_unavailable', 'The course-resource upload workflow is unavailable.', 503 );
		try { return call_user_func_array( [ $this->upload_service, $method ], $arguments ); } catch ( Throwable $error ) { return $this->error( 'resource_upload_outcome_unknown', 'The upload operation could not be confirmed. Inspect this operation before retrying.', 503 ); }
	}

	private function internal_request( $method, $path, array $url_params, array $body ) {
		if ( ! class_exists( 'WP_REST_Request' ) ) return $this->error( 'resource_upload_route_unavailable', 'The existing LMS resource routes are unavailable.', 503 );
		try {
			$request = new WP_REST_Request( $method, $path );
			$request->set_url_params( $url_params );
			foreach ( $url_params as $key => $value ) $request->set_param( $key, $value );
			$encoded_body = wp_json_encode( $body );
			if ( ! is_string( $encoded_body ) ) return $this->error( 'resource_upload_route_unavailable', 'The existing LMS route request could not be prepared.', 503 );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $encoded_body );
			$request->set_body_params( $body );
			return $request;
		} catch ( Throwable $error ) {
			return $this->error( 'resource_upload_route_unavailable', 'The existing LMS route request could not be prepared.', 503 );
		}
	}

	private function unwrap_result( $result ) {
		if ( is_wp_error( $result ) ) return $result;
		if ( is_object( $result ) && method_exists( $result, 'get_data' ) ) {
			$status = method_exists( $result, 'get_status' ) ? (int) $result->get_status() : 200;
			$data = $result->get_data();
			if ( $status >= 400 ) return $this->error( 'resource_upload_callback_failed', 'An existing LMS upload step failed.', $status );
			return is_array( $data ) ? $data : $this->error( 'resource_upload_callback_invalid', 'An existing LMS upload step returned an invalid result.', 502 );
		}
		return is_array( $result ) ? $result : $this->error( 'resource_upload_callback_invalid', 'An existing LMS upload step returned an invalid result.', 502 );
	}

	private function rest_result( $result ) {
		if ( is_wp_error( $result ) ) return $result;
		if ( ! is_array( $result ) ) return $this->error( 'resource_upload_result_invalid', 'The upload workflow returned an invalid result.', 502 );
		return new WP_REST_Response( $result, 200 );
	}

	private function row_array( $row ) {
		if ( is_object( $row ) ) return get_object_vars( $row );
		return is_array( $row ) ? $row : null;
	}

	/** @phpstan-impure Reads mutable database connection state. */
	private function database_read_failed( $database ) {
		return ! isset( $database->last_error ) || ! is_string( $database->last_error ) || '' !== $database->last_error;
	}

	private function route_int( $request, $key ) {
		$value = $this->route_scalar( $request, $key );
		if ( is_int( $value ) ) return $value;
		return is_string( $value ) && preg_match( '/\A[0-9]+\z/', $value ) ? (int) $value : 0;
	}

	private function route_scalar( $request, $key ) {
		if ( is_array( $request ) || $request instanceof ArrayAccess ) return $request[$key] ?? null;
		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) return $request->get_param( $key );
		return null;
	}

	private function body_params( $request ) {
		if ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
			$value = $request->get_json_params();
			return is_array( $value ) ? $value : null;
		}
		return null;
	}

	private function query_params( $request ) {
		if ( is_object( $request ) && method_exists( $request, 'get_query_params' ) ) {
			$value = $request->get_query_params();
			return is_array( $value ) ? $value : [];
		}
		return [];
	}

	private function error( $code, $message, $status ) {
		return new WP_Error( (string) $code, (string) $message, [ 'status' => (int) $status ] );
	}
}
