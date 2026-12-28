<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-iarf-lms-library-resource-admission.php';
require_once __DIR__ . '/../services/class-lms-migration-gate.php';
require_once __DIR__ . '/../services/class-iarf-lms-library-private-resource-admission.php';

/** Manager-only Library search and version-navigation bridge for course resources. */
final class IARF_LMS_Course_Resource_Library_Controller {
	private $check_edit_permission;
	private $navigation_service;
	private $migration_ready;

	public function __construct( callable $check_edit_permission, $navigation_service = null, ?callable $migration_ready = null ) {
		$this->check_edit_permission = $check_edit_permission;
		$this->navigation_service = $navigation_service;
		$this->migration_ready = $migration_ready;
	}

	public function search_library( $request ) {
		$course_id = $this->authorized_course_id( $request );
		if ( is_wp_error( $course_id ) ) return $course_id;
		$query = $this->query_params( $request );
		$validated = $this->validate_search_query( $query );
		if ( is_wp_error( $validated ) ) return $validated;

		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return $this->error( 'library_search_unavailable', 'The Library search is unavailable.', 503 );
		}
		$wpdb->last_error = '';
		try {
			$escaped = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $validated['search'] ) : addcslashes( $validated['search'], '_%\\' );
			if ( 'private' === $validated['scope'] ) {
				$sql = $wpdb->prepare(
					"SELECT id,title,description,language_code FROM %i WHERE status IN (%s,%s) AND visibility = %s AND author_id = %d AND title LIKE %s ORDER BY id ASC LIMIT 60",
					$wpdb->prefix . 'free_library_items', 'publish', 'draft', 'private', get_current_user_id(), '%' . $escaped . '%'
				);
			} else {
				$sql = $wpdb->prepare(
					"SELECT id,title,description,language_code FROM %i WHERE status = %s AND visibility = %s AND is_unlisted = %d AND title LIKE %s ORDER BY id ASC LIMIT 60",
					$wpdb->prefix . 'free_library_items', 'publish', 'public', 0, '%' . $escaped . '%'
				);
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed query above binds every table identifier and input through $wpdb->prepare(); its result and SQL error are checked separately.
			$rows = is_string( $sql ) ? $wpdb->get_results( $sql ) : null;
		} catch ( Throwable $error ) {
			return $this->error( 'library_search_unavailable', 'The Library search is unavailable.', 503 );
		}
		if ( $this->database_read_failed( $wpdb ) || ! is_array( $rows ) ) {
			return $this->error( 'library_search_unavailable', 'The Library search could not be checked.', 503 );
		}

		$resources = [];
		foreach ( $rows as $row ) {
			$record = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
			$item_id = (int) ( $record['id'] ?? 0 );
			if ( $item_id < 1 || ! is_string( $record['title'] ?? null ) ) {
				return $this->error( 'library_search_unavailable', 'The Library search returned invalid metadata.', 503 );
			}
			$descriptor = 'private' === $validated['scope']
				? IARF_LMS_Library_Private_Resource_Admission::describe( $item_id, [] )
				: IARF_LMS_Library_Resource_Admission::describe( $item_id, [] );
			if ( is_wp_error( $descriptor ) ) {
				$data = $descriptor->get_error_data();
				$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
				if ( 403 === $status ) continue;
				return $this->error( 'library_search_unavailable', 'A Library result could not be verified; no partial results were returned.', 503 );
			}
			if ( $descriptor['item_id'] !== $item_id ) {
				return $this->error( 'library_search_unavailable', 'A Library result could not be verified; no partial results were returned.', 503 );
			}
			$resources[] = $this->project_library_resource( $record, $descriptor, $item_id );
			if ( count( $resources ) >= $validated['per_page'] ) break;
		}

		return $this->response( [
			'course_id' => $course_id,
			'search' => $validated['search'],
			'scope' => $validated['scope'],
			'per_page' => $validated['per_page'],
			'resources' => $resources,
		] );
	}

	public function read_navigation( $request ) {
		return $this->navigation_action( $request, 'read' );
	}

	public function prepare_navigation( $request ) {
		return $this->navigation_action( $request, 'prepare' );
	}

	public function resolve_selection( $request ) {
		$course_id = $this->authorized_course_id( $request );
		if ( is_wp_error( $course_id ) ) return $course_id;
		$version_id = $this->route_id( $request, 'version_id' );
		if ( $version_id < 1 ) return $this->error( 'invalid_library_version_id', 'A positive Library version ID is required.', 400 );
		$body = $this->body_params( $request );
		if ( ! is_array( $body ) ) return $this->error( 'invalid_resource_navigation_body', 'Request body must be a JSON object.', 400 );
		$exact = $this->exact_keys( $body, [ 'toc_entry_id', 'toc_revision', 'source_fingerprint' ] );
		if ( is_wp_error( $exact ) ) return $exact;
		if ( ! is_string( $body['toc_entry_id'] ) || ! preg_match( '/\Atoc_[a-f0-9]{24}\z/', $body['toc_entry_id'] )
			|| ! is_string( $body['toc_revision'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $body['toc_revision'] )
			|| ! is_string( $body['source_fingerprint'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $body['source_fingerprint'] ) ) {
			return $this->error( 'invalid_resource_navigation_selection', 'The reading-start selection identifiers are invalid.', 400 );
		}
		$ready = $this->require_authoring_ready();
		if ( is_wp_error( $ready ) ) return $ready;
		$service = $this->navigation_service();
		if ( is_wp_error( $service ) ) return $service;
		$result = $this->invoke_navigation( $service, 'resolve_selection', [ $version_id, $body['toc_entry_id'], $body['toc_revision'], $body['source_fingerprint'], $course_id ] );
		if ( is_wp_error( $result ) ) return $this->safe_navigation_error( $result );
		if ( ! is_array( $result ) || (int) ( $result['version_id'] ?? 0 ) !== $version_id
			|| ( $result['toc_entry_id'] ?? null ) !== $body['toc_entry_id']
			|| ( $result['toc_revision'] ?? null ) !== $body['toc_revision']
			|| ( $result['source_fingerprint'] ?? null ) !== $body['source_fingerprint'] ) {
			return $this->error( 'library_navigation_invalid_result', 'The Library returned a different reading-start selection.', 502 );
		}
		$selection = $this->sanitize_navigation_data( $result );
		$reader_path = $this->validated_reader_path( $result['reader_path'] ?? null, $version_id, $course_id );
		if ( null !== $reader_path ) $selection['reader_path'] = $reader_path;
		return $this->response( [ 'course_id' => $course_id, 'selection' => $selection ] );
	}

	private function navigation_action( $request, $action ) {
		$course_id = $this->authorized_course_id( $request );
		if ( is_wp_error( $course_id ) ) return $course_id;
		$version_id = $this->route_id( $request, 'version_id' );
		if ( $version_id < 1 ) return $this->error( 'invalid_library_version_id', 'A positive Library version ID is required.', 400 );
		if ( 'read' === $action ) {
			if ( $this->query_params( $request ) ) return $this->error( 'unknown_resource_navigation_query', 'Navigation reads do not accept extra query fields.', 400 );
			if ( $this->body_params( $request ) ) return $this->error( 'unknown_resource_navigation_body', 'Navigation reads do not accept a request body.', 400 );
		} else {
			$body = $this->body_params( $request );
			if ( ! is_array( $body ) || $body ) return $this->error( 'invalid_resource_navigation_body', 'Navigation preparation accepts an empty JSON object.', 400 );
			$ready = $this->require_authoring_ready();
			if ( is_wp_error( $ready ) ) return $ready;
		}
		$service = $this->navigation_service();
		if ( is_wp_error( $service ) ) return $service;
		$result = $this->invoke_navigation( $service, $action, [ $version_id, $course_id ] );
		if ( is_wp_error( $result ) ) return $this->safe_navigation_error( $result );
		if ( ! is_array( $result ) ) return $this->error( 'library_navigation_invalid_result', 'The Library navigation service returned an invalid result.', 502 );
		$navigation = $this->sanitize_navigation_data( $result );
		$reader_path = $this->validated_reader_path( $result['reader_path'] ?? null, $version_id, $course_id );
		if ( null !== $reader_path ) $navigation['reader_path'] = $reader_path;
		return $this->response( [ 'course_id' => $course_id, 'navigation' => $navigation ] );
	}

	private function project_library_resource( array $record, array $descriptor, $item_id ) {
		$resource = [
			'library_item_id' => (int) $item_id,
			'content_access' => $descriptor['content_access'],
			'title' => (string) $record['title'],
			'description' => (string) ( $record['description'] ?? '' ),
			'language_code' => (string) ( $record['language_code'] ?? '' ),
			'versions' => [],
		];
		foreach ( (array) ( $descriptor['versions'] ?? [] ) as $version ) {
			if ( ! is_array( $version ) ) continue;
			$version_id = (int) ( $version['id'] ?? $version['version_id'] ?? 0 );
			if ( $version_id < 1 ) continue;
			$projected = [ 'id' => $version_id ];
			foreach ( [ 'file_type', 'version_role', 'language_code', 'readiness_status' ] as $field ) {
				if ( isset( $version[$field] ) && is_string( $version[$field] ) ) $projected[$field] = $version[$field];
			}
			$resource['versions'][] = $projected;
		}
		return $resource;
	}

	private function sanitize_navigation_data( array $data ) {
		$allowed = [
			'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint', 'label', 'depth',
			'parent_toc_entry_id', 'children', 'entries', 'toc', 'source_kind', 'file_type',
			'readiness', 'readiness_status', 'availability', 'reason', 'id', 'status', 'total', 'page', 'per_page', 'next_cursor',
			'selection', 'target', 'type', 'page', 'page_label', 'review_required',
		];
		$clean = [];
		foreach ( $data as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) continue;
			if ( 'id' === $key ) {
				if ( is_string( $value ) && preg_match( '/\Atoc_[a-f0-9]{24}\z/', $value ) ) $clean[$key] = $value;
			} elseif ( 'availability' === $key ) {
				if ( is_string( $value ) && in_array( $value, [ 'ready', 'needs_preparation', 'empty', 'unavailable' ], true ) ) $clean[$key] = $value;
			} elseif ( 'reason' === $key ) {
				if ( is_string( $value ) && preg_match( '/\A[a-z][a-z0-9_]{0,99}\z/', $value ) ) $clean[$key] = $value;
			} elseif ( 'target' === $key ) {
				$clean[$key] = $this->sanitize_navigation_target( $value );
			} elseif ( is_array( $value ) ) {
				if ( $this->is_list( $value ) ) {
					$clean[$key] = array_values( array_map( function( $item ) {
						return is_array( $item ) ? $this->sanitize_navigation_data( $item ) : $item;
					}, $value ) );
				} else {
				$clean[$key] = $this->sanitize_navigation_data( $value );
				}
			} elseif ( is_scalar( $value ) || null === $value ) {
				$clean[$key] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Validate a Library reader path for the exact version and course request.
	 *
	 * @param mixed $reader_path Candidate relative reader path.
	 * @param int   $version_id Requested Library version ID.
	 * @param int   $course_id Requested LMS course ID.
	 * @return string|null Safe original relative reader path, or null.
	 */
	private function validated_reader_path( $reader_path, $version_id, $course_id ) {
		if ( ! is_string( $reader_path ) || '' === $reader_path || strlen( $reader_path ) > 4096
			|| '/' !== $reader_path[0] || ( isset( $reader_path[1] ) && '/' === $reader_path[1] )
			|| preg_match( '/[\x00-\x20\x7f\\\\]/', $reader_path ) ) {
			return null;
		}

		try {
			$parsed = parse_url( $reader_path );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $parsed ) || ! isset( $parsed['path'] ) ) return null;
		foreach ( [ 'scheme', 'host', 'user', 'pass', 'port', 'fragment' ] as $component ) {
			if ( array_key_exists( $component, $parsed ) ) return null;
		}

		if ( ! function_exists( 'free_library_get_catalogue_url' ) ) return null;
		try {
			$catalogue_url = free_library_get_catalogue_url();
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_string( $catalogue_url ) || '' === $catalogue_url || preg_match( '/[\x00-\x20\x7f\\\\]/', $catalogue_url ) ) return null;
		try {
			$catalogue = parse_url( $catalogue_url );
			$base_path = parse_url( $catalogue_url, PHP_URL_PATH );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $catalogue ) || ! isset( $catalogue['scheme'], $catalogue['host'] )
			|| ! in_array( strtolower( $catalogue['scheme'] ), [ 'http', 'https' ], true )
			|| '' === $catalogue['host'] || isset( $catalogue['user'] ) || isset( $catalogue['pass'] )
			|| isset( $catalogue['query'] ) || isset( $catalogue['fragment'] ) ) {
			return null;
		}
		$base_path = is_string( $base_path ) ? $base_path : '';
		$expected_path = rtrim( $base_path, '/' ) . '/reader/' . (int) $version_id;
		if ( $version_id < 1 || $course_id < 1 || $expected_path !== $parsed['path'] ) return null;

		$query = [];
		parse_str( (string) ( $parsed['query'] ?? '' ), $query );
		$allowed_query = [ 'reader_page', 'reader_href', 'lms_course_id', 'view' ];
		foreach ( $query as $key => $value ) {
			if ( ! in_array( $key, $allowed_query, true ) || ! is_string( $value ) ) return null;
		}
		if ( isset( $query['reader_page'] )
			&& ( ! preg_match( '/\A[0-9]{1,9}\z/', $query['reader_page'] ) || (int) $query['reader_page'] < 1 ) ) {
			return null;
		}
		if ( isset( $query['reader_href'] ) ) {
			$reader_href = $query['reader_href'];
			$decoded_href = rawurldecode( $reader_href );
			if ( '' === $reader_href || strlen( $reader_href ) > 2048 || str_starts_with( $decoded_href, '/' )
				|| preg_match( '/\A[a-z][a-z0-9+.-]*:/i', $decoded_href )
				|| preg_match( '/[\\\\\x00-\x1f\x7f]/', $decoded_href ) ) {
				return null;
			}
		}
		$has_view = array_key_exists( 'view', $query );
		$has_course = array_key_exists( 'lms_course_id', $query );
		if ( $has_view !== $has_course
			|| ( $has_view && ( 'working_draft' !== $query['view'] || (string) $course_id !== $query['lms_course_id'] ) ) ) {
			return null;
		}

		return $reader_path;
	}

	private function sanitize_navigation_target( $target ) {
		if ( ! is_array( $target ) || ! in_array( $target['type'] ?? null, [ 'pdf', 'epub' ], true ) ) return null;
		if ( 'pdf' === $target['type'] ) {
			$result = [ 'type' => 'pdf' ];
			if ( isset( $target['page'] ) && is_int( $target['page'] ) && $target['page'] > 0 ) $result['page'] = $target['page'];
			if ( isset( $target['page_label'] ) && is_string( $target['page_label'] ) ) $result['page_label'] = $target['page_label'];
			return $result;
		}
		return [ 'type' => 'epub' ];
	}

	private function navigation_service() {
		if ( null !== $this->navigation_service ) return $this->navigation_service;
		if ( ! class_exists( 'Free_Library_Version_Navigation_Service' ) ) return $this->error( 'library_navigation_unavailable', 'The Library navigation service is unavailable.', 503 );
		try {
			$this->navigation_service = new Free_Library_Version_Navigation_Service();
		} catch ( Throwable $error ) {
			return $this->error( 'library_navigation_unavailable', 'The Library navigation service is unavailable.', 503 );
		}
		return $this->navigation_service;
	}

	private function invoke_navigation( $service, $method, array $arguments ) {
		if ( ! is_object( $service ) || ! is_callable( [ $service, $method ] ) ) return $this->error( 'library_navigation_unavailable', 'The Library navigation service is unavailable.', 503 );
		try {
			return call_user_func_array( [ $service, $method ], $arguments );
		} catch ( Throwable $error ) {
			return $this->error( 'library_navigation_unavailable', 'The Library navigation service could not complete this request.', 503 );
		}
	}

	private function safe_navigation_error( $error ) {
		$data = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		if ( $status < 400 || $status > 599 ) $status = 503;
		$code = preg_match( '/\A[a-z0-9_\-]{1,100}\z/i', (string) $error->get_error_code() ) ? (string) $error->get_error_code() : 'library_navigation_failed';
		return $this->error( $code, 'The Library navigation request could not be completed.', $status );
	}

	private function authorized_course_id( $request ) {
		$course_id = $this->route_id( $request, 'id' );
		if ( $course_id < 1 ) return $this->error( 'invalid_course_id', 'A positive course ID is required.', 400 );
		try {
			$allowed = call_user_func( $this->check_edit_permission, $course_id );
		} catch ( Throwable $error ) {
			return $this->error( 'course_permission_unavailable', 'Course edit permission could not be checked.', 503 );
		}
		if ( is_wp_error( $allowed ) ) return $allowed;
		return true === $allowed ? $course_id : $this->error( 'forbidden', 'Access denied.', 403 );
	}

	private function require_authoring_ready() {
		if ( is_callable( $this->migration_ready ) ) {
			try { $ready = call_user_func( $this->migration_ready ); } catch ( Throwable $error ) { $ready = false; }
			if ( is_wp_error( $ready ) ) return $ready;
			if ( true !== $ready ) return $this->error( 'lms_migration_pending', IARF_LMS_Migration_Gate::MESSAGE, 503 );
		} elseif ( ! IARF_LMS_Migration_Gate::writes_enabled() ) {
			return $this->error( 'lms_migration_pending', IARF_LMS_Migration_Gate::MESSAGE, 503 );
		}
		return true;
	}

	private function validate_search_query( array $query ) {
		$exact = $this->exact_keys( $query, array_keys( $query ) );
		if ( is_wp_error( $exact ) ) return $exact;
		foreach ( array_keys( $query ) as $field ) if ( ! in_array( $field, [ 'search', 'per_page', 'scope' ], true ) ) return $this->error( 'unknown_library_query_field', 'Request contains an unsupported Library search field.', 400 );
		$scope = $query['scope'] ?? 'catalogue';
		if ( ! in_array( $scope, [ 'catalogue', 'private' ], true ) ) return $this->error( 'invalid_library_scope', 'scope must be catalogue or private.', 400 );
		$search = $query['search'] ?? null;
		if ( ! is_string( $search ) || 1 !== preg_match( '//u', $search ) ) return $this->error( 'invalid_library_search', 'search must be a string.', 400 );
		$search = trim( $search );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $search, 'UTF-8' ) : strlen( $search );
		if ( ( 'catalogue' === $scope && $length < 2 ) || $length > 200 ) return $this->error( 'invalid_library_search', 'search must contain 2 to 200 characters.', 400 );
		$per_page = $query['per_page'] ?? 12;
		if ( ! is_int( $per_page ) || $per_page < 1 || $per_page > 12 ) return $this->error( 'invalid_library_page_size', 'per_page must be an integer from 1 to 12.', 400 );
		return [ 'search' => $search, 'per_page' => $per_page, 'scope' => $scope ];
	}

	private function exact_keys( array $value, array $expected ) {
		$actual = array_keys( $value );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $actual === $expected ? true : $this->error( 'unknown_resource_field', 'Request contains unsupported fields.', 400 );
	}

	private function query_params( $request ) {
		if ( is_object( $request ) && method_exists( $request, 'get_query_params' ) ) {
			$value = $request->get_query_params();
			return is_array( $value ) ? $value : [];
		}
		return [];
	}

	private function body_params( $request ) {
		if ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
			$value = $request->get_json_params();
			return is_array( $value ) ? $value : null;
		}
		return null;
	}

	private function route_id( $request, $key ) {
		$value = is_array( $request ) || $request instanceof ArrayAccess ? ( $request[$key] ?? null ) : null;
		if ( is_int( $value ) ) return $value;
		return is_string( $value ) && preg_match( '/\A[0-9]+\z/', $value ) ? (int) $value : 0;
	}

	private function database_read_failed( $database ) {
		return ! isset( $database->last_error ) || ! is_string( $database->last_error ) || '' !== $database->last_error;
	}

	private function is_list( array $value ) {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	private function response( array $data, $status = 200 ) {
		return new WP_REST_Response( $data, (int) $status );
	}

	private function error( $code, $message, $status ) {
		return new WP_Error( (string) $code, (string) $message, [ 'status' => (int) $status ] );
	}
}
