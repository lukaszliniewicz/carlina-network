<?php
declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( string $code, string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return (int) ( $GLOBALS['resource_actor'] ?? 8 ); }
function get_option( $name, $default = false ) { return $GLOBALS['resource_options'][$name] ?? $default; }
function rest_url( $path = '' ): string { return 'https://network.example/wp-json/' . ltrim( (string) $path, '/' ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

final class WP_REST_Response {
	private array $data;
	public int $status;
	public function __construct( array $data = [], int $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function get_data(): array { return $this->data; }
}

final class ResourceRequest implements ArrayAccess {
	private array $route;
	private array $body;
	private array $query;
	public function __construct( array $route = [], array $body = [], array $query = [] ) {
		$this->route = $route;
		$this->body = $body;
		$this->query = $query;
	}
	public function get_json_params(): array { return $this->body; }
	public function get_query_params(): array { return $this->query; }
	public function offsetExists( $key ): bool { return array_key_exists( $key, $this->route ); }
	public function offsetGet( $key ): mixed { return $this->route[$key] ?? null; }
	public function offsetSet( $key, $value ): void { $this->route[$key] = $value; }
	public function offsetUnset( $key ): void { unset( $this->route[$key] ); }
}

final class ResourceDatabase {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $fail_course_read = false;
	public int $dml_calls = 0;
	public object $course;
	public function __construct() { $this->course = (object) [ 'id' => 5, 'content_revision' => 6, 'access_mode' => 'public', 'requires_enrollment' => 0 ]; }
	public function prepare( $query, ...$args ): string { return (string) $query; }
	public function get_row( $query ) {
		if ( $this->fail_course_read ) { $this->last_error = 'course read unavailable'; return null; }
		return $this->course;
	}
}

final class IARF_LMS_Access_Policy {
	public static function normalize_access_mode( $course ): string { return (string) ( $course->access_mode ?? 'enrollment' ); }
}

final class IARF_LMS_Syllabus_Contract {
	public static function resolve_library_sync_mode( $input, $existing = null ) {
		$record = is_object( $existing ) ? get_object_vars( $existing ) : (array) $existing;
		$mode = $input['library_sync_mode'] ?? $record['library_sync_mode'] ?? null;
		if ( ! in_array( $mode, [ 'owned', 'linked' ], true ) ) return new WP_Error( 'library_sync_mode_unavailable', '', [ 'status' => 503 ] );
		if ( null !== $existing && $mode !== ( $record['library_sync_mode'] ?? null ) ) return new WP_Error( 'library_sync_mode_immutable', 'Library ownership cannot be changed for an existing material.', [ 'status' => 409 ] );
		return $mode;
	}
}

final class IARF_LMS_Document_Resource_Resolver {
	public static function decode_stored_options( $value ): array {
		if ( is_array( $value ) ) return $value;
		$decoded = json_decode( (string) $value, true );
		return is_array( $decoded ) ? $decoded : [];
	}
}

final class IARF_LMS_Attachment_Download_Source {
	public static function is_derived_url( $url, $course_id, $resource_id ): bool {
		$base = rest_url( 'iarf-lms/v1/courses/' . (int) $course_id . '/attachments/' . (int) $resource_id . '/download' );
		return $url === $base || 0 === strpos( (string) $url, $base . '?' );
	}
}

final class IARF_LMS_Cover_Mutation_Service {
	public static function migration_pending_error() {
		if ( '1' === (string) get_option( 'iarf_lms_localization_migration_pending', '1' ) ) return new WP_Error( 'lms_migration_pending', 'LMS writes are paused.', [ 'status' => 503 ] );
		return null;
	}
}

final class Free_Library_Document_Resource_Service {
	public static array $calls = [];
	public static array $legacy_calls = [];
	public static array $errors = [];
	public static array $content_access = [ 42 => 'members_only', 43 => 'members_only', 52 => 'members_only' ];
	public static function describe_linkable_resource( $item_id, array $version_ids = [] ) {
		self::$calls[] = [ $item_id, $version_ids ];
		return self::$errors[$item_id] ?? [
			'item_id' => $item_id,
			'content_access' => self::$content_access[$item_id] ?? 'public',
			'versions' => $version_ids
				? array_map( static function( $id ) { return [ 'id' => $id ]; }, $version_ids )
				: [ [ 'id' => 701, 'file_type' => 'application/pdf', 'readiness_status' => 'ready', 'provider_path' => '/private/path.pdf', 'upload_url' => 'https://provider.example/token', 'locator' => 'private-locator' ] ],
		];
	}
	public static function describe_public_resource( $item_id, array $version_ids ) {
		self::$legacy_calls[] = [ (int) $item_id, array_values( $version_ids ) ];
		return self::$errors[(int) $item_id] ?? [ 'item_id' => (int) $item_id, 'versions' => [] ];
	}
}

final class Free_Library_Course_Resource_Copy_Service {
    public static array $calls = array();
    public static function describe_source( $item_id, array $pins = array() ) {
        self::$calls[] = array( $item_id, $pins );
        if ( 701 !== $item_id ) return new WP_Error( 'private_source_forbidden', '', array( 'status' => 403 ) );
        return array( 'item_id' => $item_id, 'content_access' => 'private', 'versions' => array( array( 'id' => 950 ) ) );
    }
    public static function stage_copy( $course_id, $resource_id, $item_id, $version_id ) { return array( 'version_id' => 951 ); }
}

final class ResourceCourseService {
	public array $snapshot;
	public bool $fail_snapshot = false;
	public function __construct( array $snapshot ) { $this->snapshot = $snapshot; }
	public function get_syllabus_write_snapshot( $course_id ) {
		global $wpdb;
		if ( $this->fail_snapshot ) { $wpdb->last_error = 'resource read unavailable'; return []; }
		return $this->snapshot;
	}
}

final class ResourceWriter {
	public static array $calls = [];
	public static ?WP_Error $error = null;
	public static int $file_deletions = 0;
	public static int $provider_deletions = 0;
	public function is_derived_attachment_download_url( $url, $course_id, $resource_id ): bool {
		return IARF_LMS_Attachment_Download_Source::is_derived_url( $url, $course_id, $resource_id );
	}
	public function mutate_resource( $course_id, $operation, $resource_id, $syllabus_id, array $fields, $expected_revision, ?callable $before_commit = null ) {
		$GLOBALS['resource_events'][] = 'writer';
		self::$calls[] = compact( 'course_id', 'operation', 'resource_id', 'syllabus_id', 'fields', 'expected_revision' );
		if ( self::$error ) return self::$error;
		$resolved_id = 'create' === $operation ? 900 : (int) $resource_id;
		$result = [
			'resource' => 'detach' === $operation ? null : [
				'id' => $resolved_id,
				'syllabus_id' => $syllabus_id,
				'custom_title' => $fields['title'] ?? 'Existing',
				'description' => $fields['description'] ?? 'Resource description',
				'library_item_id' => $fields['library_item_id'] ?? 42,
				'library_sync_mode' => $fields['library_sync_mode'] ?? 'owned',
				'document_options' => $fields['document_options'] ?? [],
				'url' => 'https://private.example/source.pdf',
				'gdrive_file_id' => 'provider-locator-secret',
				'provider_ref' => 'provider-ref-secret',
			],
			'resource_id' => $resolved_id,
			'content_revision' => (int) $expected_revision + 1,
			'syllabus_id' => (int) $syllabus_id,
		];
		if ( null !== $before_commit ) {
			$receipt = call_user_func( $before_commit, $result );
			if ( is_wp_error( $receipt ) ) {
				$data = (array) $receipt->get_error_data();
				$data['resource_effects_absent'] = true;
				return new WP_Error( $receipt->get_error_code(), $receipt->get_error_message(), $data );
			}
			if ( false === $receipt ) return new WP_Error( 'receipt_failed', '', [ 'status' => 503, 'resource_effects_absent' => true ] );
		}
		$GLOBALS['resource_events'][] = 'writer_commit';
		return $result;
	}
}

final class ResourceLifecycleGuard {
	public function require_idle() {
		$GLOBALS['resource_events'][] = 'idle';
		return $GLOBALS['resource_idle_result'] ?? true;
	}
}

final class ResourceStore {
	public array $records = [];
	public array $by_id = [];
	public array $receipts = [];
	public int $claim_calls = 0;
	public int $release_calls = 0;
	public function claim( $actor, $operation, $key, array $payload ) {
		++$this->claim_calls;
		$GLOBALS['resource_events'][] = 'claim';
		$slot = $actor . '|' . $operation . '|' . $key;
		$payload_hash = hash( 'sha256', serialize( $payload ) );
		if ( isset( $this->records[$slot] ) ) {
			$record = $this->records[$slot];
			if ( $record['payload_hash'] !== $payload_hash ) return new WP_Error( 'idempotency_conflict', 'Different payload.', [ 'status' => 409 ] );
			if ( ! $record['completed'] ) return new WP_Error( 'idempotency_in_progress', 'Still processing.', [ 'status' => 409 ] );
			return new IARF_Request_Idempotency_Claim( $record['id'], $actor, $operation, hash( 'sha256', $key ), 'replay-token', false, $record['response'], $record['status'], 'completed' );
		}
		$id = count( $this->by_id ) + 1;
		$claim = new IARF_Request_Idempotency_Claim( $id, $actor, $operation, hash( 'sha256', $key ), 'claim-token-' . $id, true );
		$this->records[$slot] = [ 'id' => $id, 'payload_hash' => $payload_hash, 'completed' => false, 'claim' => $claim ];
		$this->by_id[$id] = $slot;
		return $claim;
	}
	public function complete( IARF_Request_Idempotency_Claim $claim, array $response, $status = 200 ) {
		$GLOBALS['resource_events'][] = 'complete';
		$slot = $this->by_id[$claim->id()] ?? null;
		if ( null === $slot ) return false;
		$this->records[$slot]['completed'] = true;
		$this->records[$slot]['response'] = $response;
		$this->records[$slot]['status'] = (int) $status;
		$this->receipts[] = [ 'response' => $response, 'status' => (int) $status ];
		return true;
	}
	public function replay( IARF_Request_Idempotency_Claim $claim ): array {
		$response = (array) $claim->response();
		$response['idempotency_replay'] = true;
		$response['replayed'] = true;
		return $response;
	}
	public function release_without_effects( IARF_Request_Idempotency_Claim $claim ): bool {
		++$this->release_calls;
		$slot = $this->by_id[$claim->id()] ?? null;
		if ( null !== $slot ) unset( $this->records[$slot], $this->by_id[$claim->id()] );
		$GLOBALS['resource_events'][] = 'release';
		return true;
	}
}

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-media-source-url-policy.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-resource-controller.php';

function resource_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function resource_rows(): array {
	return [
		'revision_attachments' => [
			[ 'id' => 77, 'syllabus_id' => 3, 'custom_title' => 'Existing material', 'description' => 'Short description', 'library_item_id' => 19, 'library_sync_mode' => 'owned', 'url' => 'https://private.example/source.pdf', 'gdrive_file_id' => 'locator-secret', 'provider_ref' => 'provider-secret', 'document_options' => '[]', 'sort_order' => 2 ],
			[ 'id' => 78, 'syllabus_id' => 0, 'custom_title' => 'Course handout', 'description' => 'Course-wide', 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'url' => 'https://example.org/handout', 'document_options' => '[]', 'sort_order' => 1 ],
		],
	];
}

function resource_reset( ?array $snapshot = null ): array {
	$GLOBALS['resource_events'] = [];
	$GLOBALS['resource_actor'] = 8;
	$GLOBALS['resource_permission_calls'] = 0;
	$GLOBALS['resource_options'] = [ 'iarf_lms_localization_migration_pending' => '0', 'iarf_lms_db_version' => '1.14.0' ];
	$GLOBALS['resource_idle_result'] = true;
	$GLOBALS['wpdb'] = new ResourceDatabase();
	ResourceWriter::$calls = [];
	ResourceWriter::$error = null;
	ResourceWriter::$file_deletions = 0;
	ResourceWriter::$provider_deletions = 0;
	Free_Library_Document_Resource_Service::$calls = [];
	Free_Library_Document_Resource_Service::$legacy_calls = [];
	Free_Library_Document_Resource_Service::$errors = [];
	$course = new ResourceCourseService( $snapshot ?? resource_rows() );
	$writer = new ResourceWriter();
	$store = new ResourceStore();
	$controller = new IARF_LMS_Course_Resource_Controller(
		static function( $course_id ) { ++$GLOBALS['resource_permission_calls']; return 5 === (int) $course_id; },
		$course,
		$writer,
		$store,
		static function() { return new ResourceLifecycleGuard(); }
	);
	return [ $controller, $course, $writer, $store ];
}

list( $controller, $course, $writer, $store ) = resource_reset();
$listed = $controller->list_resources( new ResourceRequest( [ 'id' => 5 ], [], [ 'syllabus_id' => '3', 'page' => '1', 'per_page' => '10' ] ) );
resource_assert( $listed instanceof WP_REST_Response && 200 === $listed->status, 'manager resource list succeeds' );
$list_data = $listed->get_data();
resource_assert( 6 === $list_data['content_revision'] && 'public' === $list_data['effective_access_mode'], 'resource list uses checked canonical course revision and access mode' );
resource_assert( 1 === $list_data['total'] && 77 === $list_data['resources'][0]['id'] && 3 === $list_data['resources'][0]['syllabus_id'], 'resource list applies syllabus filter and stable metadata projection' );
resource_assert( ! array_key_exists( 'url', $list_data['resources'][0] ) && ! array_key_exists( 'gdrive_file_id', $list_data['resources'][0] ) && ! array_key_exists( 'provider_ref', $list_data['resources'][0] ), 'resource list omits source and provider locators' );
resource_assert( 0 === $GLOBALS['wpdb']->dml_calls, 'resource GET performs no DDL or DML' );
$single = $controller->get_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ] ) );
resource_assert( $single instanceof WP_REST_Response && 'https://private.example/source.pdf' === $single->get_data()['resource']['url'], 'single-resource GET returns a safe external URL for honest-link editing' );
resource_assert( ! array_key_exists( 'gdrive_file_id', $single->get_data()['resource'] ) && ! array_key_exists( 'provider_ref', $single->get_data()['resource'] ), 'single-resource GET still omits provider locators' );

$missing = $controller->get_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 999 ] ) );
resource_assert( is_wp_error( $missing ) && 404 === $missing->get_error_data()['status'], 'foreign or missing course resource is hidden as 404' );
$GLOBALS['wpdb']->fail_course_read = true;
$failed_read = $controller->list_resources( new ResourceRequest( [ 'id' => 5 ] ) );
resource_assert( is_wp_error( $failed_read ) && 503 === $failed_read->get_error_data()['status'], 'failed canonical course read returns 503, not a false 404' );

list( $controller, $course, $writer, $store ) = resource_reset();
$create_body = [
	'title' => 'New reading',
	'description' => 'Context note',
	'url' => 'https://example.org/reading',
	'library_item_id' => 42,
	'library_sync_mode' => 'owned',
	'document_options' => [ [ 'library_item_id' => 52 ] ],
	'syllabus_id' => 3,
	'expected_revision' => 6,
	'idempotency_key' => 'resource-create-key-0001',
];
$pending_controller = resource_reset()[0];
$GLOBALS['resource_options']['iarf_lms_localization_migration_pending'] = '1';
$pending_write = $pending_controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $create_body ) );
resource_assert( is_wp_error( $pending_write ) && 'lms_migration_pending' === $pending_write->get_error_code(), 'resource writes use the existing LMS migration gate' );
resource_assert( [] === $GLOBALS['resource_events'], 'migration-pending writes stop before idempotency claim or writer activity' );
list( $controller, $course, $writer, $store ) = resource_reset();
$GLOBALS['resource_options']['iarf_lms_db_version'] = '1.11.0';
$old_schema_write = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $create_body ) );
resource_assert( is_wp_error( $old_schema_write ) && 'lms_migration_pending' === $old_schema_write->get_error_code(), 'resource writes require the current LMS schema version' );
resource_assert( [] === $GLOBALS['resource_events'], 'old-schema writes stop before idempotency claim or writer activity' );
list( $controller, $course, $writer, $store ) = resource_reset();
$created = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $create_body ) );
resource_assert( $created instanceof WP_REST_Response && 200 === $created->status, 'resource create returns a bounded REST response' );
$created_data = $created->get_data();
resource_assert( 5 === $created_data['course_id'] && 900 === $created_data['resource_id'] && 7 === $created_data['content_revision'] && 3 === $created_data['syllabus_id'], 'resource create returns the writer revision and relationship IDs' );
resource_assert( 'public' === $created_data['effective_access_mode'] && 'New reading' === $created_data['resource']['title'], 'resource create includes canonical access mode and title alias' );
resource_assert( 'https://private.example/source.pdf' === $created_data['resource']['url'] && ! array_key_exists( 'gdrive_file_id', $created_data['resource'] ) && ! array_key_exists( 'provider_ref', $created_data['resource'] ), 'resource mutation receipt includes a safe external URL but omits provider locators' );
resource_assert( [ 'title', 'description', 'url', 'library_item_id', 'library_sync_mode', 'document_options' ] === array_keys( ResourceWriter::$calls[0]['fields'] ), 'create passes only whitelisted writable metadata to the draft writer' );
resource_assert( [ [ 52, [] ] ] === Free_Library_Document_Resource_Service::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'new document options use only the canonical Library link-admission service before writing' );
resource_assert( 0 === ResourceWriter::$calls[0]['resource_id'] && 3 === ResourceWriter::$calls[0]['syllabus_id'] && 6 === ResourceWriter::$calls[0]['expected_revision'], 'create passes its requested course location and revision guard' );
resource_assert( [ 'idle', 'claim', 'writer', 'complete', 'writer_commit' ] === array_values( array_intersect( $GLOBALS['resource_events'], [ 'idle', 'claim', 'writer', 'complete', 'writer_commit' ] ) ), 'idle proof precedes claim and the receipt is completed inside the writer before commit' );
resource_assert( count( $store->receipts ) === 1 && 'https://private.example/source.pdf' === $store->receipts[0]['response']['resource']['url'] && ! str_contains( json_encode( $store->receipts[0]['response'] ), 'provider-secret' ), 'atomic receipt stores the safe editable link without provider locators' );

$course->snapshot = resource_rows();
$GLOBALS['wpdb']->course->content_revision = 99;
$replayed = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $create_body ) );
resource_assert( $replayed instanceof WP_REST_Response && true === $replayed->get_data()['idempotency_replay'], 'completed create replays before stale revision validation' );
resource_assert( 1 === count( ResourceWriter::$calls ) && 2 === $GLOBALS['resource_permission_calls'], 'replay checks fresh course permission and does not invoke writer' );
$changed_body = $create_body;
$changed_body['title'] = 'Different payload';
$changed = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $changed_body ) );
resource_assert( is_wp_error( $changed ) && 'idempotency_conflict' === $changed->get_error_code() && 1 === count( ResourceWriter::$calls ), 'changed payload conflict is delegated to the idempotency store' );

list( $controller, $course, $writer, $store ) = resource_reset();
$GLOBALS['resource_permission_denied'] = false;
$denied_controller = new IARF_LMS_Course_Resource_Controller(
	static function( $course_id ) { return false; },
	$course,
	$writer,
	$store,
	static function() { return new ResourceLifecycleGuard(); }
);
$denied_replay = $denied_controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $create_body ) );
resource_assert( is_wp_error( $denied_replay ) && 403 === $denied_replay->get_error_data()['status'] && 0 === $store->claim_calls, 'permission denial happens before any replay lookup' );
unset( $GLOBALS['resource_permission_denied'] );

list( $controller, $course, $writer, $store ) = resource_reset();
ResourceWriter::$error = new WP_Error( 'resource_commit_unknown', 'Unknown.', [ 'status' => 503, 'reconciliation_required' => true ] );
$ambiguous_body = $create_body;
$ambiguous_body['idempotency_key'] = 'resource-ambiguous-key-01';
$ambiguous = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $ambiguous_body ) );
resource_assert( is_wp_error( $ambiguous ) && 0 === $store->release_calls, 'ambiguous writer outcome retains the idempotency claim' );

list( $controller, $course, $writer, $store ) = resource_reset();
ResourceWriter::$error = new WP_Error( 'invalid_resource', 'No effects.', [ 'status' => 400, 'resource_effects_absent' => true ] );
$no_effect_body = $create_body;
$no_effect_body['idempotency_key'] = 'resource-no-effects-key-01';
$no_effect = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $no_effect_body ) );
resource_assert( is_wp_error( $no_effect ) && 1 === $store->release_calls, 'only a writer-proved no-effects error releases its claim' );

list( $controller, $course, $writer, $store ) = resource_reset();
$foreign_update = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 999 ], [
	'title' => 'Change', 'expected_revision' => 6, 'idempotency_key' => 'resource-foreign-key-01',
] ) );
resource_assert( is_wp_error( $foreign_update ) && 404 === $foreign_update->get_error_data()['status'] && [] === ResourceWriter::$calls && 1 === $store->release_calls, 'foreign resource update is denied without a writer call and its no-effect claim is released' );
$scope_override = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'syllabus_id' => 0, 'expected_revision' => 6, 'idempotency_key' => 'resource-scope-key-0001',
] ) );
resource_assert( is_wp_error( $scope_override ) && 400 === $scope_override->get_error_data()['status'], 'PATCH cannot move a resource between course locations' );

$derived_update = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'url' => rest_url( 'iarf-lms/v1/courses/5/attachments/77/download?nonce=generated' ),
	'expected_revision' => 6, 'idempotency_key' => 'resource-derived-key-01',
] ) );
resource_assert( is_wp_error( $derived_update ) && 'derived_resource_url_forbidden' === $derived_update->get_error_code(), 'generated LMS delivery URLs are rejected as source metadata' );

list( $controller, $course, $writer, $store ) = resource_reset();
$library_delivery_body = $create_body;
$library_delivery_body['url'] = rest_url( 'free-library/v1/downloads/item/42' );
$library_delivery_body['idempotency_key'] = 'resource-library-url-key-01';
$library_delivery = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $library_delivery_body ) );
resource_assert( is_wp_error( $library_delivery ) && 'derived_resource_url_forbidden' === $library_delivery->get_error_code(), 'generated Library item delivery URLs are rejected before claiming or writing' );
resource_assert( 0 === $store->claim_calls && [] === ResourceWriter::$calls, 'derived Library delivery rejection has no idempotency or writer side effects' );

list( $controller, $course, $writer, $store ) = resource_reset();
$detached = $controller->detach_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'expected_revision' => 6, 'idempotency_key' => 'resource-detach-key-0001',
] ) );
resource_assert( $detached instanceof WP_REST_Response && null === $detached->get_data()['resource'], 'detach returns a relationship-only receipt' );
resource_assert( [] === ResourceWriter::$calls[0]['fields'] && 77 === ResourceWriter::$calls[0]['resource_id'] && 3 === ResourceWriter::$calls[0]['syllabus_id'], 'detach passes no fields and uses the server-resolved location' );
resource_assert( 0 === ResourceWriter::$file_deletions && 0 === ResourceWriter::$provider_deletions, 'detach never deletes Library or provider files' );

$linked_rows = resource_rows();
$linked_rows['revision_attachments'][0]['library_item_id'] = 19;
$linked_rows['revision_attachments'][0]['library_sync_mode'] = 'linked';
list( $controller, $course, $writer, $store ) = resource_reset( $linked_rows );
$title_only = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'title' => 'Renamed legacy resource', 'expected_revision' => 6, 'idempotency_key' => 'resource-title-only-key-01',
] ) );
resource_assert( $title_only instanceof WP_REST_Response && [] === Free_Library_Document_Resource_Service::$calls, 'unrelated metadata edits do not reauthorize unchanged legacy Library relationships' );

list( $controller, $course, $writer, $store ) = resource_reset();
$linked_body = [
	'title' => 'Linked reading', 'library_item_id' => 42, 'library_sync_mode' => 'linked',
	'library_version_id' => 701,
	'expected_revision' => 6, 'idempotency_key' => 'resource-linked-key-0001',
];
$linked = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $linked_body ) );
resource_assert( $linked instanceof WP_REST_Response && [ [ 42, [ 701 ] ] ] === Free_Library_Document_Resource_Service::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'new member-only linked primary resources pass the exact selected version to current Library authority' );
resource_assert( 701 === ( ResourceWriter::$calls[0]['fields']['library_version_id'] ?? null ), 'the exact admitted pin reaches the resource writer as an input-only field' );

$changed_pin_body = $linked_body;
$changed_pin_body['library_version_id'] = 702;
$changed_pin = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $changed_pin_body ) );
resource_assert( is_wp_error( $changed_pin ) && 'idempotency_conflict' === $changed_pin->get_error_code() && 1 === count( ResourceWriter::$calls ), 'the exact version pin participates in the canonical idempotency payload' );

list( $controller, $course, $writer, $store ) = resource_reset();
$missing_pin_body = $linked_body;
unset( $missing_pin_body['library_version_id'] );
$missing_pin = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $missing_pin_body ) );
resource_assert( is_wp_error( $missing_pin ) && 'library_version_binding_required' === $missing_pin->get_error_code() && [] === ResourceWriter::$calls && 1 === $store->release_calls, 'fresh linked creation without a version pin is refused before the writer and releases its no-effect claim' );

list( $controller, $course, $writer, $store ) = resource_reset();
$owned_pin_body = $linked_body;
$owned_pin_body['library_sync_mode'] = 'owned';
$owned_pin = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $owned_pin_body ) );
resource_assert( is_wp_error( $owned_pin ) && 'library_version_binding_invalid' === $owned_pin->get_error_code() && [] === ResourceWriter::$calls, 'a version pin cannot be attached to an owned resource' );

list( $controller, $course, $writer, $store ) = resource_reset();
$malformed_pin_body = $linked_body;
$malformed_pin_body['library_version_id'] = '701';
$malformed_pin = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $malformed_pin_body ) );
resource_assert( is_wp_error( $malformed_pin ) && 'invalid_resource_field' === $malformed_pin->get_error_code() && 0 === $store->claim_calls && [] === ResourceWriter::$calls, 'version pin must be a positive native integer and malformed pins stop before claim or write' );

$member_update_rows = resource_rows();
$member_update_rows['revision_attachments'][0]['library_sync_mode'] = 'linked';
list( $controller, $course, $writer, $store ) = resource_reset( $member_update_rows );
$member_update = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'library_item_id' => 43, 'library_sync_mode' => 'linked', 'library_version_id' => 701, 'expected_revision' => 6, 'idempotency_key' => 'resource-member-update-01',
] ) );
resource_assert( $member_update instanceof WP_REST_Response && [ [ 43, [ 701 ] ] ] === Free_Library_Document_Resource_Service::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'fresh member-only linked primary updates use canonical admission with the exact pin and without fallback' );

list( $controller, $course, $writer, $store ) = resource_reset( $member_update_rows );
$same_item_pin = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'library_version_id' => 701, 'expected_revision' => 6, 'idempotency_key' => 'resource-member-repin-01',
] ) );
resource_assert( $same_item_pin instanceof WP_REST_Response && [ [ 19, [ 701 ] ] ] === Free_Library_Document_Resource_Service::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'an explicit version change on the same linked item is freshly admitted with its exact pin' );

list( $controller, $course, $writer, $store ) = resource_reset( $member_update_rows );
$missing_update_pin = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'library_item_id' => 43, 'expected_revision' => 6, 'idempotency_key' => 'resource-member-no-pin-01',
] ) );
resource_assert( is_wp_error( $missing_update_pin ) && 'library_version_binding_required' === $missing_update_pin->get_error_code() && [] === ResourceWriter::$calls, 'changing the linked primary item without a new version pin is refused' );

list( $controller, $course, $writer, $store ) = resource_reset();
$mode_change = $controller->update_resource( new ResourceRequest( [ 'id' => 5, 'resource_id' => 77 ], [
	'library_item_id' => 42, 'library_sync_mode' => 'linked', 'library_version_id' => 701, 'expected_revision' => 6, 'idempotency_key' => 'resource-mode-change-01',
] ) );
resource_assert( is_wp_error( $mode_change ) && 409 === $mode_change->get_error_data()['status'] && 'library_sync_mode_immutable' === $mode_change->get_error_code(), 'existing owned-to-linked mode conversion remains refused by the contract' );

list( $controller, $course, $writer, $store ) = resource_reset();
Free_Library_Document_Resource_Service::$errors[42] = new WP_Error( 'public_resource_unavailable', 'The Library resource is unavailable.', [ 'status' => 403 ] );
$revoked_member = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $linked_body ) );
resource_assert( is_wp_error( $revoked_member ) && 403 === $revoked_member->get_error_data()['status'] && [] === ResourceWriter::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'fresh Library revocation blocks a member-only link without falling back or writing' );

list( $controller, $course, $writer, $store ) = resource_reset();
Free_Library_Document_Resource_Service::$errors[42] = new WP_Error( 'library_resource_not_ready', 'The Library resource is not ready.', [ 'status' => 409 ] );
$unready_member = $controller->create_resource( new ResourceRequest( [ 'id' => 5 ], $linked_body ) );
resource_assert( is_wp_error( $unready_member ) && 409 === $unready_member->get_error_data()['status'] && [] === ResourceWriter::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'a current but unready member item fails closed without fallback or writing' );


list( $controller, $course, $writer, $store ) = resource_reset();
$private_body = array( 'title' => 'Private copy', 'expected_revision' => 6, 'idempotency_key' => 'private-copy-create-key-001', 'private_library_item_id' => 701, 'library_version_id' => 950, 'library_item_id' => 0, 'library_sync_mode' => 'owned' );
$private_create = $controller->create_resource( new ResourceRequest( array( 'id' => 5 ), $private_body ) );
resource_assert( $private_create instanceof WP_REST_Response && 1 === count( ResourceWriter::$calls ) && array( 701, array( 950 ) ) === end( Free_Library_Course_Resource_Copy_Service::$calls ) && array() === Free_Library_Document_Resource_Service::$calls, 'private copy uses only canonical private source admission and passes exact intent' );
$private_retry = $controller->create_resource( new ResourceRequest( array( 'id' => 5 ), $private_body ) );
resource_assert( $private_retry instanceof WP_REST_Response && true === $private_retry->get_data()['idempotency_replay'] && 1 === count( ResourceWriter::$calls ), 'completed private-copy receipt replays without another writer/copy attempt' );
$changed_source = $controller->create_resource( new ResourceRequest( array( 'id' => 5 ), array_replace( $private_body, array( 'private_library_item_id' => 702 ) ) ) );
resource_assert( is_wp_error( $changed_source ) && 409 === $changed_source->get_error_data()['status'] && 1 === count( ResourceWriter::$calls ), 'private source participates in the original raw body request hash' );
foreach ( array( array( 'private_library_item_id' => '701' ), array( 'library_version_id' => '950' ), array( 'library_sync_mode' => 'linked' ), array( 'library_item_id' => 701 ), array( 'url' => 'https://example.org/source' ), array( 'document_options' => array( array( 'library_item_id' => 701 ) ) ) ) as $invalid ) {
    list( $controller, $course, $writer, $store ) = resource_reset();
    $refused = $controller->create_resource( new ResourceRequest( array( 'id' => 5 ), array_replace( $private_body, $invalid ) ) );
    resource_assert( is_wp_error( $refused ) && 400 === $refused->get_error_data()['status'] && 0 === $store->claim_calls && array() === ResourceWriter::$calls, 'invalid private-copy input fails before idempotency claim or writes' );
}
list( $controller, $course, $writer, $store ) = resource_reset();
$bad_private_id = $controller->create_resource( new ResourceRequest( array( 'id' => 5 ), array_replace( $private_body, array( 'private_library_item_id' => '701' ) ) ) );
resource_assert( is_wp_error( $bad_private_id ) && 'private_library_item_id must be a positive integer.' === $bad_private_id->get_error_message(), 'invalid private identifier diagnostic names the actual field' );
foreach ( array( 'update_resource', 'detach_resource' ) as $method ) {
    list( $controller, $course, $writer, $store ) = resource_reset();
    $refused = $controller->$method( new ResourceRequest( array( 'id' => 5, 'resource_id' => 77 ), $private_body ) );
    resource_assert( is_wp_error( $refused ) && 400 === $refused->get_error_data()['status'] && 0 === $store->claim_calls, 'private-copy input is create-only at REST boundary' );
}
fwrite( STDOUT, "PASS: LMS resource controller contract\n" );
