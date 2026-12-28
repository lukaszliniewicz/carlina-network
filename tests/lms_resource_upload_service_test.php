<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = (string) $code;
		$this->message = (string) $message;
		$this->data = $data;
	}

	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string { return (string) $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

$resource_upload_test_options = [];
$resource_upload_test_autoload = [];

function get_option( $name, $default = false ) {
	global $resource_upload_test_options;
	return $resource_upload_test_options[ $name ] ?? $default;
}

function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ): bool {
	global $resource_upload_test_options, $resource_upload_test_autoload;
	if ( array_key_exists( $name, $resource_upload_test_options ) ) return false;
	$resource_upload_test_options[ $name ] = $value;
	$resource_upload_test_autoload[ $name ] = $autoload;
	return true;
}

function update_option( $name, $value, $autoload = null ): bool {
	global $resource_upload_test_options, $resource_upload_test_autoload;
	$resource_upload_test_options[ $name ] = $value;
	$resource_upload_test_autoload[ $name ] = $autoload;
	return true;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-resource-upload-service.php';

final class Resource_Upload_Memory_Store {
	public array $rows = [];
	public array $fail_set_on = [];
	public int $set_calls = 0;
	public int $get_calls = 0;
	public array $locks = [];

	public function get( string $key ) {
		$this->get_calls++;
		return $this->rows[ $key ] ?? null;
	}

	public function set( string $key, array $value ): bool {
		$this->set_calls++;
		if ( in_array( $this->set_calls, $this->fail_set_on, true ) ) return false;
		$this->rows[ $key ] = $value;
		return true;
	}

	public function acquire( string $key ): bool {
		if ( isset( $this->locks[ $key ] ) ) return false;
		$this->locks[ $key ] = true;
		return true;
	}

	public function release( string $key ): bool {
		unset( $this->locks[ $key ] );
		return true;
	}
}

final class Resource_Upload_Fixture {
	public array $data = [];
}

final class Resource_Upload_Test_DB {
	public string $last_error = '';
	public array $locks = [];
	public string $last_lock_name = '';

	public function prepare( string $query, string $lock_name ): array {
		$this->last_lock_name = $lock_name;
		return [ $query, $lock_name ];
	}

	public function get_var( array $prepared ) {
		[ $query, $lock_name ] = $prepared;
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			if ( isset( $this->locks[ $lock_name ] ) ) return 0;
			$this->locks[ $lock_name ] = true;
			return 1;
		}
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			if ( ! isset( $this->locks[ $lock_name ] ) ) return 0;
			unset( $this->locks[ $lock_name ] );
			return 1;
		}
		return null;
	}
}

function resource_upload_assert( $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( esc_html( $message ) );
}

function resource_upload_error( $value, string $code, string $message ): void {
	resource_upload_assert( is_wp_error( $value ), $message . ' (expected WP_Error)' );
	resource_upload_assert( $code === $value->get_error_code(), $message . ' (got ' . $value->get_error_code() . ')' );
}

function resource_upload_input( array $overrides = [] ): array {
	return array_merge( [
		'title' => 'A new resource',
		'description' => 'A safe description',
		'syllabus_id' => 0,
		'file_name' => 'book.pdf',
		'file_type' => 'application/pdf',
		'file_size' => 1234,
		'expected_revision' => 10,
		'idempotency_key' => 'resource-key-000001',
	], $overrides );
}

function resource_upload_fixture(): array {
	$store = new Resource_Upload_Memory_Store();
	$fixture = new Resource_Upload_Fixture();
	$fixture->data = [
		'authorize' => true,
		'calls' => [ 'authorize' => 0, 'create' => 0, 'logical_create' => 0, 'start' => 0, 'inspect' => 0, 'complete' => 0, 'detach' => 0 ],
		'create_by_key' => [],
		'next_resource_id' => 501,
		'content_revision' => 10,
		'library_version_id' => 9001,
		'reported_version_id' => null,
		'readiness' => 'pending',
		'track_ready' => false,
		'published' => false,
		'exists' => true,
		'create_lost_reply_once' => false,
		'start_lost_reply_once' => false,
		'complete_mode' => 'ready',
		'detach_lost_reply_once' => false,
		'detach_by_key' => [],
		'create_bodies' => [],
		'start_bodies' => [],
		'complete_bodies' => [],
		'detached' => false,
		'logical_detach' => 0,
		'detach_bodies' => [],
		'provider_bytes_deleted' => false,
		'create_refusals' => [],
		'start_refusals' => [],
		'deny_after_create' => false,
		'detach_refusals' => [],
		'ready_on_inspect' => 0,
	];
	$callbacks = [
		'authorize' => static function ( $course_id, $actor_id ) use ( $fixture ) {
			$fixture->data['calls']['authorize']++;
			if ( ! $fixture->data['authorize'] ) return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
			return true;
		},
		'create' => static function ( $course_id, array $body ) use ( $fixture ) {
			$fixture->data['calls']['create']++;
			$fixture->data['create_bodies'][] = $body;
			if ( $fixture->data['create_refusals'] ) {
				[ $code, $status ] = array_shift( $fixture->data['create_refusals'] );
				return new WP_Error( $code, 'The resource was refused.', [ 'status' => $status ] );
			}
			$key = (string) $body['idempotency_key'];
			if ( ! isset( $fixture->data['create_by_key'][ $key ] ) ) {
				$fixture->data['create_by_key'][ $key ] = [
					'id' => $fixture->data['next_resource_id']++,
					'revision' => (int) $body['expected_revision'] + 1,
				];
				$fixture->data['calls']['logical_create']++;
			}
			if ( $fixture->data['create_lost_reply_once'] ) {
				$fixture->data['create_lost_reply_once'] = false;
				return new WP_Error( 'create_reply_lost', 'The create reply was lost.', [ 'status' => 503 ] );
			}
			$created = $fixture->data['create_by_key'][ $key ];
			if ( $fixture->data['deny_after_create'] ) $fixture->data['authorize'] = false;
			return [ 'resource' => [ 'id' => $created['id'], 'title' => $body['title'] ], 'content_revision' => $created['revision'] ];
		},
		'start' => static function ( $course_id, $resource_id, array $body ) use ( $fixture ) {
			$fixture->data['calls']['start']++;
			$fixture->data['start_bodies'][] = $body;
			if ( $fixture->data['start_refusals'] ) {
				[ $code, $status ] = array_shift( $fixture->data['start_refusals'] );
				return new WP_Error( $code, 'The upload could not start.', [ 'status' => $status ] );
			}
			if ( $fixture->data['start_lost_reply_once'] ) {
				$fixture->data['start_lost_reply_once'] = false;
				return new WP_Error( 'start_reply_lost', 'The start reply was lost.', [ 'status' => 503 ] );
			}
			$fixture->data['content_revision'] = (int) $body['expected_revision'] + 1;
			$version_id = (int) $fixture->data['library_version_id'];
			return [
				'library_version_id' => $version_id,
				'content_revision' => $fixture->data['content_revision'],
				'upload_url' => 'https://uploads.example.test/ticket/secret-token',
				'upload_headers' => [ 'X-Upload-Token' => 'delegated-header-secret' ],
				'upload_method' => 'PUT',
				'maximum_chunk_bytes' => 4194304,
				'expires_at' => 2000000000,
				'gdrive_id' => 'drive-secret-id',
				'staged_file_id' => $version_id,
				'library_version' => [ 'id' => $version_id, 'readiness_status' => 'processing' ],
				'media_track' => [
					'id' => 61,
					'course_id' => (int) $course_id,
					'entity_type' => 'attachment',
					'entity_id' => (int) $resource_id,
					'role' => 'main',
					'language_code' => (string) $body['language'],
					'timeline_group' => 'original',
					'readiness_status' => 'processing',
					'sources' => [ [ 'id' => 71, 'library_version_id' => $version_id, 'readiness_status' => 'processing' ] ],
				],
			];
		},
		'inspect' => static function ( $course_id, $resource_id, $version_id ) use ( $fixture ) {
			$fixture->data['calls']['inspect']++;
			if ( $fixture->data['ready_on_inspect'] && $fixture->data['calls']['inspect'] >= $fixture->data['ready_on_inspect'] ) {
				$fixture->data['readiness'] = 'ready';
				$fixture->data['track_ready'] = true;
			}
			if ( ! $fixture->data['exists'] ) return [ 'exists' => false, 'content_revision' => (int) $fixture->data['content_revision'] ];
			return [
				'exists' => (bool) $fixture->data['exists'],
				'library_version_id' => $fixture->data['reported_version_id'] ?? $version_id,
				'readiness' => (string) $fixture->data['readiness'],
				'track_ready' => (bool) $fixture->data['track_ready'],
				'content_revision' => (int) $fixture->data['content_revision'],
				'published' => (bool) $fixture->data['published'],
			];
		},
		'complete' => static function ( $course_id, $resource_id, array $body ) use ( $fixture ) {
			$fixture->data['calls']['complete']++;
			$fixture->data['complete_bodies'][] = $body;
			if ( 'lost_pending' === $fixture->data['complete_mode'] ) {
				return new WP_Error( 'complete_reply_lost', 'The completion reply was lost before the Library claimed the version.', [ 'status' => 503 ] );
			}
			if ( 'lost_ready' === $fixture->data['complete_mode'] ) {
				$fixture->data['readiness'] = 'ready';
				$fixture->data['track_ready'] = true;
				return new WP_Error( 'complete_reply_lost', 'The completion reply was lost.', [ 'status' => 503 ] );
			}
			if ( 'processing' === $fixture->data['complete_mode'] ) {
				$fixture->data['readiness'] = 'processing';
				$fixture->data['track_ready'] = false;
			} elseif ( 'ready_track_pending' === $fixture->data['complete_mode'] ) {
				$fixture->data['readiness'] = 'ready';
				$fixture->data['track_ready'] = false;
			} else {
				$fixture->data['readiness'] = 'ready';
				$fixture->data['track_ready'] = true;
			}
			return [ 'library_version_id' => (int) $body['library_version_id'], 'content_revision' => (int) $body['expected_revision'] + 1 ];
		},
		'detach' => static function ( $course_id, $resource_id, array $body ) use ( $fixture ) {
			$fixture->data['calls']['detach']++;
			$fixture->data['detach_bodies'][] = $body;
			if ( $fixture->data['detach_refusals'] ) {
				[ $code, $status ] = array_shift( $fixture->data['detach_refusals'] );
				$fixture->data['content_revision']++;
				return new WP_Error( $code, 'The draft could not be detached.', [ 'status' => $status, 'content_revision' => (int) $fixture->data['content_revision'] ] );
			}
			$key = (string) $body['idempotency_key'];
			if ( ! isset( $fixture->data['detach_by_key'][ $key ] ) ) {
				$fixture->data['logical_detach']++;
				$fixture->data['detached'] = true;
				$fixture->data['exists'] = false;
				$fixture->data['content_revision'] = (int) $body['expected_revision'] + 1;
				$fixture->data['detach_by_key'][ $key ] = [
					'resource' => null,
					'resource_id' => (int) $resource_id,
					'content_revision' => (int) $fixture->data['content_revision'],
				];
			}
			if ( $fixture->data['detach_lost_reply_once'] ) {
				$fixture->data['detach_lost_reply_once'] = false;
				return new WP_Error( 'detach_reply_lost', 'The detach reply was lost after commit.', [ 'status' => 503 ] );
			}
			return $fixture->data['detach_by_key'][ $key ];
		},
	];
	return [ new IARF_LMS_Resource_Upload_Service( $callbacks, $store ), $store, $fixture ];
}

function resource_upload_prepare( IARF_LMS_Resource_Upload_Service $service, array $input = [] ) {
	return $service->prepare( 44, 7, resource_upload_input( $input ) );
}

function resource_upload_test_prepare_replay_and_payload(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$hash = str_repeat( 'a', 64 );
	$input = resource_upload_input( [ 'expected_sha256' => $hash ] );
	$first = $service->prepare( 44, 7, $input );
	resource_upload_assert( is_array( $first ) && 'uploading' === $first['phase'], 'prepare did not save the upload phase' );
	resource_upload_assert( hash( 'sha256', '7|44|resource-key-000001' ) === $first['operation_id'], 'operation ID does not match the owner/course/key contract' );
	resource_upload_assert( $hash === $first['expected_sha256'], 'declared checksum was not retained' );
	resource_upload_assert( $hash === $fixture->data['start_bodies'][0]['expected_sha256'], 'declared checksum was not sent to start' );
	resource_upload_assert( ! array_key_exists( 'upload_url', $fixture->data['create_bodies'][0] ) && ! array_key_exists( 'gdrive_id', $fixture->data['create_bodies'][0] ), 'provider data leaked into ordinary resource creation' );
	resource_upload_assert( ! array_key_exists( 'url', $first['resource'] ) && 0 === $first['resource']['library_item_id'], 'resource response contains a URL or linked Library item' );
	resource_upload_assert( 'https://uploads.example.test/ticket/secret-token' === $first['upload_url'], 'owner response omitted the signed upload URL' );
	resource_upload_assert( [ 'X-Upload-Token' => 'delegated-header-secret' ] === $first['upload_headers'], 'owner response omitted delegated upload headers' );
	resource_upload_assert( 'PUT' === $first['upload_method'] && 4194304 === $first['maximum_chunk_bytes'] && 2000000000 === $first['expires_at'], 'owner response lost delegated upload method, chunk limit or expiry' );
	resource_upload_assert( ! array_key_exists( 'gdrive_id', $first ) && ! array_key_exists( 'ticket', $first ), 'owner response exposed provider ticket IDs' );
	$replay = $service->prepare( 44, 7, $input );
	resource_upload_assert( is_array( $replay ) && true === $replay['idempotency_replay'], 'same prepare key did not replay: ' . ( is_wp_error( $replay ) ? $replay->get_error_code() : gettype( $replay ) ) );
	resource_upload_assert( $first['resource_id'] === $replay['resource_id'] && $first['upload_url'] === $replay['upload_url'], 'prepare replay changed resource or ticket' );
	resource_upload_assert( $first['upload_method'] === $replay['upload_method'] && $first['maximum_chunk_bytes'] === $replay['maximum_chunk_bytes'] && $first['expires_at'] === $replay['expires_at'], 'prepare replay changed delegated transport metadata' );
	resource_upload_assert( $first['upload_headers'] === $replay['upload_headers'], 'prepare replay changed delegated upload headers' );
	resource_upload_assert( 1 === $fixture->data['calls']['logical_create'] && 1 === $fixture->data['calls']['start'], 'prepare replay repeated create or allocation' );
	resource_upload_error( $service->prepare( 44, 7, resource_upload_input( [ 'title' => 'Changed title' ] ) ), 'resource_upload_idempotency_conflict', 'same prepare key with changed payload was accepted' );
	resource_upload_assert( isset( $store->rows[ $first['operation_id'] ]['ticket']['gdrive_id'] ), 'private journal did not retain the callback ticket' );
	resource_upload_assert( [ 'X-Upload-Token' => 'delegated-header-secret' ] === $store->rows[ $first['operation_id'] ]['ticket']['upload_headers'], 'private journal did not retain delegated upload headers' );
}

function resource_upload_test_optional_digest_owner_scope_and_stale_revision(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	resource_upload_assert( ! array_key_exists( 'expected_sha256', $prepared ) && ! array_key_exists( 'expected_sha256', $fixture->data['start_bodies'][0] ), 'omitted checksum was materialized in response or start body' );
	resource_upload_error( $service->inspect( 44, 8, $prepared['operation_id'] ), 'resource_upload_not_found', 'another actor saw an operation by its known ID' );
	resource_upload_error( $service->inspect( 45, 7, $prepared['operation_id'] ), 'resource_upload_not_found', 'another course saw an operation by its known ID' );
	$gets = $store->get_calls;
	$fixture->data['content_revision']++;
	$stale = $service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
	resource_upload_error( $stale, 'course_revision_conflict', 'stale completion revision was accepted' );
	resource_upload_assert( $fixture->data['content_revision'] === $stale->get_error_data()['current_revision'] && 0 === $fixture->data['calls']['complete'], 'revision conflict omitted current revision or called completion' );
	$fixture->data['authorize'] = false;
	resource_upload_error( $service->inspect( 44, 7, $prepared['operation_id'] ), 'forbidden', 'fresh authorization denial was ignored' );
	resource_upload_assert( $store->get_calls === $gets + 1, 'unauthorized inspect read the cached journal' );
}

function resource_upload_test_create_replay_after_lost_reply(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['create_lost_reply_once'] = true;
	$input = resource_upload_input();
	resource_upload_error( $service->prepare( 44, 7, $input ), 'resource_upload_create_failed', 'lost create reply was not surfaced safely' );
	$operation_id = hash( 'sha256', '7|44|' . $input['idempotency_key'] );
	resource_upload_assert( 'creating' === $store->rows[ $operation_id ]['phase'], 'create claim was not persisted before the callback' );
	$prepared = $service->prepare( 44, 7, $input );
	resource_upload_assert( is_array( $prepared ) && 'uploading' === $prepared['phase'], 'stable create child key did not recover the created resource' );
	resource_upload_assert( 2 === $fixture->data['calls']['create'] && 1 === $fixture->data['calls']['logical_create'] && 1 === $fixture->data['calls']['start'], 'create replay allocated more than one resource or upload' );
	resource_upload_assert( 'resource-upload:' . $operation_id . ':create' === $fixture->data['create_bodies'][0]['idempotency_key'] && $fixture->data['create_bodies'][0]['idempotency_key'] === $fixture->data['create_bodies'][1]['idempotency_key'], 'create retries did not use one stable child key' );
}

function resource_upload_test_start_interruption_is_not_reallocated(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['start_lost_reply_once'] = true;
	$input = resource_upload_input();
	$first = $service->prepare( 44, 7, $input );
	resource_upload_error( $first, 'resource_upload_reconciliation_required', 'uncertain allocation did not require reconciliation' );
	$operation_id = hash( 'sha256', '7|44|' . $input['idempotency_key'] );
	$phase = $store->rows[ $operation_id ]['phase'];
	resource_upload_assert( in_array( $phase, [ 'reconciliation_required', 'allocating' ], true ), 'allocation interruption lost its durable claim' );
	$second = $service->prepare( 44, 7, $input );
	resource_upload_assert( is_array( $second ) && 'reconciliation_required' === $second['phase'], 'prepare replay did not expose allocation reconciliation' );
	resource_upload_assert( 1 === $fixture->data['calls']['start'], 'prepare replay blindly repeated provider allocation' );
	resource_upload_assert( ! isset( $second['upload_url'] ), 'unknown allocation returned an upload URL' );
	$inspected = $service->inspect( 44, 7, $operation_id );
	resource_upload_assert( is_array( $inspected ) && 'start_outcome_unknown' === $inspected['reconciliation_reason'], 'allocation ambiguity omitted its explicit reconciliation reason' );
}

function resource_upload_test_lost_completion_recovers_known_ready(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$fixture->data['complete_mode'] = 'lost_ready';
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'resource_upload_reconciliation_required', 'lost completion reply was not reported for inspection' );
	$completed = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'known ready version did not recover the completion receipt' );
	resource_upload_assert( 1 === $fixture->data['calls']['complete'], 'lost completion reply triggered a second processing call' );
	resource_upload_assert( 1 === $completed['receipt']['library_version_id'] - 9000, 'completion receipt lost the exact version identity' );
	$gets = $store->get_calls;
	$fixture->data['authorize'] = false;
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'forbidden', 'cached completion receipt bypassed fresh authorization' );
	resource_upload_assert( $store->get_calls === $gets, 'cached completion replay read before fresh authorization' );
}

function resource_upload_test_first_completion_records_already_ready_version(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['readiness'] = 'ready';
	$fixture->data['track_ready'] = true;
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$completed = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'already-ready first completion did not save its receipt' );
	resource_upload_assert( 0 === $fixture->data['calls']['complete'], 'already-ready first completion invoked delegated complete' );
	resource_upload_assert( $fixture->data['library_version_id'] === $completed['receipt']['library_version_id'] && 'ready' === $completed['receipt']['readiness'] && true === $completed['receipt']['track_ready'], 'completion receipt did not identify the exact ready version and bound track' );
	resource_upload_assert( ! array_key_exists( 'upload_headers', $completed ), 'completed operation returned upload headers outside the uploading phase' );
	$replay = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $replay ) && true === $replay['idempotency_replay'] && $completed['receipt'] === $replay['receipt'], 'exact completion replay changed its receipt' );
	resource_upload_assert( 0 === $fixture->data['calls']['complete'], 'exact completion replay invoked delegated complete' );
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-changed-01' ] ), 'resource_upload_completion_conflict', 'completed operation accepted a changed completion key' );
	resource_upload_assert( 0 === $fixture->data['calls']['complete'], 'changed completion key invoked delegated complete' );
}

function resource_upload_test_pending_completion_is_not_repeated(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$fixture->data['complete_mode'] = 'processing';
	$first = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_error( $first, 'resource_upload_reconciliation_required', 'processing completion did not request inspection' );
	$retry = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_error( $retry, 'resource_upload_reconciliation_required', 'pending finalization did not require inspection' );
	resource_upload_assert( 1 === $fixture->data['calls']['complete'], 'pending version was processed a second time' );
	resource_upload_assert( 'reconciliation_required' === $store->rows[ $prepared['operation_id'] ]['phase'], 'pending completion did not persist a reconciliation phase' );
}

function resource_upload_test_exact_version_and_ready_track_replay(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$fixture->data['reported_version_id'] = $fixture->data['library_version_id'] + 1;
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'resource_upload_version_identity_changed', 'a different exact version was accepted' );
	resource_upload_assert( 0 === $fixture->data['calls']['complete'], 'version mismatch reached the completion callback' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$fixture->data['complete_mode'] = 'ready_track_pending';
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'resource_upload_reconciliation_required', 'ready library with pending course track was not exposed' );
	$fixture->data['complete_mode'] = 'ready';
	$completed = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'] && 2 === $fixture->data['calls']['complete'], 'ready-version replay did not repair only the exact course track' );
	resource_upload_assert( (int) $fixture->data['complete_bodies'][0]['library_version_id'] === (int) $fixture->data['complete_bodies'][1]['library_version_id'], 'ready-track replay changed the exact Library version' );
}

function resource_upload_test_cancel_preserves_bytes_and_refuses_ready(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$observed = $service->inspect( 44, 7, $prepared['operation_id'] );
	resource_upload_assert( is_array( $observed ) && $prepared['content_revision'] === $observed['content_revision'], 'pre-cancel inspect did not record the current revision' );
	$cancel = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ];
	$result = $service->cancel( 44, 7, $prepared['operation_id'], $cancel );
	resource_upload_assert( is_array( $result ) && 'canceled' === $result['phase'], 'pending upload was not canceled' );
	resource_upload_assert( 1 === $fixture->data['calls']['detach'] && 1 === $fixture->data['logical_detach'] && true === $fixture->data['detached'], 'cancel did not detach the draft relationship once' );
	resource_upload_assert( false === $fixture->data['provider_bytes_deleted'] && true === $result['receipt']['provider_bytes_preserved'], 'cancel deleted provider bytes or omitted preservation receipt' );
	resource_upload_assert( ! array_key_exists( 'upload_headers', $result ), 'canceled operation returned delegated upload headers outside the uploading phase' );
	resource_upload_assert( 'resource-upload:' . $prepared['operation_id'] . ':detach' === $store->rows[ $prepared['operation_id'] ]['detach_child_key'], 'detach callback key was not stable and operation-derived' );
	resource_upload_assert( $prepared['content_revision'] + 1 === $result['content_revision'] && $result['content_revision'] === $result['receipt']['content_revision'] && $result['content_revision'] === $store->rows[ $prepared['operation_id'] ]['observed_revision'], 'cancel response or receipt was shadowed by the older observed revision' );
	$replay = $service->cancel( 44, 7, $prepared['operation_id'], $cancel );
	resource_upload_assert( is_array( $replay ) && true === $replay['idempotency_replay'] && 1 === $fixture->data['calls']['detach'], 'same cancellation request did not replay its receipt safely' );
	resource_upload_assert( $result['content_revision'] === $replay['content_revision'] && $result['receipt'] === $replay['receipt'], 'cancel replay changed the canonical detach receipt' );
	resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $cancel['expected_revision'], 'idempotency_key' => 'cancel-key-00000002' ] ), 'resource_upload_cancellation_conflict', 'canceled receipt replay accepted a changed cancellation key' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['readiness'] = 'ready';
	resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_ready', 'ready upload was canceled' );
	resource_upload_assert( 0 === $fixture->data['calls']['detach'], 'ready upload reached detach callback' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['published'] = true;
	resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_published', 'published upload was canceled' );
	resource_upload_assert( 0 === $fixture->data['calls']['detach'], 'published upload reached detach callback' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['exists'] = false;
	$missing = $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_error( $missing, 'resource_upload_version_missing', 'initial cancellation accepted an absent exact binding' );
	resource_upload_assert( 409 === $missing->get_error_data()['status'] && 0 === $fixture->data['calls']['detach'], 'missing binding did not fail with a finite conflict before detach' );
}

function resource_upload_test_cancel_lost_reply_replays_canonical_detach(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ];
	$fixture->data['detach_lost_reply_once'] = true;
	$first = $service->cancel( 44, 7, $prepared['operation_id'], $input );
	resource_upload_error( $first, 'resource_upload_reconciliation_required', 'lost detach reply did not request reconciliation' );
	resource_upload_assert( 'canceling' === $store->rows[ $prepared['operation_id'] ]['phase'] && false === $fixture->data['exists'] && 1 === $fixture->data['logical_detach'], 'lost reply fixture did not commit exactly one logical detach before losing its response' );
	$first_body = $fixture->data['detach_bodies'][0];
	$recovered = $service->cancel( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $recovered ) && 'canceled' === $recovered['phase'], 'same cancellation request did not recover the lost detach receipt' );
	resource_upload_assert( 2 === $fixture->data['calls']['detach'] && 1 === $fixture->data['logical_detach'], 'recovery repeated the detach effect instead of replaying its child idempotency receipt' );
	resource_upload_assert( $first_body === $fixture->data['detach_bodies'][1] && 'resource-upload:' . $prepared['operation_id'] . ':detach' === $fixture->data['detach_bodies'][1]['idempotency_key'], 'recovery changed the original canonical detach request or child key' );
	resource_upload_assert( $prepared['content_revision'] === $fixture->data['detach_bodies'][1]['expected_revision'], 'recovery did not replay the original expected revision' );
	resource_upload_assert( $fixture->data['content_revision'] === $recovered['content_revision'] && $recovered['content_revision'] === $recovered['receipt']['content_revision'], 'recovered cancellation did not return the canonical committed revision' );
	resource_upload_assert( false === $fixture->data['provider_bytes_deleted'] && true === $recovered['receipt']['provider_bytes_preserved'], 'recovered cancellation deleted provider bytes' );
}

function resource_upload_test_cancel_create_ambiguity_and_intent_saved(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$store->fail_set_on = [ 2 ];
	resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_journal_unavailable', 'failed create claim did not stop preparation' );
	$operation_id = hash( 'sha256', '7|44|resource-key-000001' );
	resource_upload_assert( 'intent_saved' === $store->rows[ $operation_id ]['phase'] && 0 === $fixture->data['calls']['create'], 'failed create claim allowed a create effect' );
	$result = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => 10, 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_assert( is_array( $result ) && 'canceled' === $result['phase'] && 10 === $result['content_revision'] && 10 === $result['receipt']['content_revision'] && 0 === $fixture->data['calls']['detach'], 'uninvoked create intent was not safely canceled at its request revision' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['create_lost_reply_once'] = true;
	$input = resource_upload_input();
	resource_upload_error( $service->prepare( 44, 7, $input ), 'resource_upload_create_failed', 'create ambiguity fixture did not enter its intended phase' );
	$operation_id = hash( 'sha256', '7|44|' . $input['idempotency_key'] );
	resource_upload_error( $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => 10, 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_create_ambiguous', 'ambiguous create was marked safely canceled' );
	resource_upload_assert( 0 === $fixture->data['calls']['detach'], 'unknown create resource was passed to detach' );
}

function resource_upload_test_journal_claim_failures_stop_effects(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$store->fail_set_on = [ 1 ];
	resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_journal_unavailable', 'initial journal failure was ignored' );
	resource_upload_assert( 0 === $fixture->data['calls']['create'] && 0 === $fixture->data['calls']['start'], 'initial journal failure allowed a provider or resource effect' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$store->fail_set_on = [ 4 ];
	resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_journal_unavailable', 'allocation claim failure was ignored' );
	resource_upload_assert( 1 === $fixture->data['calls']['create'] && 0 === $fixture->data['calls']['start'], 'allocation journal failure allowed a provider start effect' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$store->fail_set_on = [ $store->set_calls + 1 ];
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] ), 'resource_upload_journal_unavailable', 'finalization claim failure was ignored' );
	resource_upload_assert( 0 === $fixture->data['calls']['complete'], 'finalization journal failure allowed a completion effect' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$store->fail_set_on = [ $store->set_calls + 1 ];
	resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_journal_unavailable', 'cancel claim failure was ignored' );
	resource_upload_assert( 0 === $fixture->data['calls']['detach'], 'cancel journal failure allowed a detach effect' );
}

function resource_upload_test_post_effect_journal_failures_remain_reconcilable(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$store->fail_set_on = [ 5 ];
	resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_journal_unavailable', 'failed ticket journal write was not reported' );
	$operation_id = hash( 'sha256', '7|44|resource-key-000001' );
	resource_upload_assert( 'allocating' === $store->rows[ $operation_id ]['phase'] && 1 === $fixture->data['calls']['start'], 'successful allocation was not durably represented by its pre-effect claim' );
	$replayed = resource_upload_prepare( $service );
	resource_upload_assert( is_array( $replayed ) && 'reconciliation_required' === $replayed['phase'] && 1 === $fixture->data['calls']['start'], 'lost ticket journal write triggered a second provider allocation' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$store->fail_set_on = [ $store->set_calls + 2 ];
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'resource_upload_journal_unavailable', 'failed receipt journal write was not reported' );
	resource_upload_assert( 'finalizing' === $store->rows[ $prepared['operation_id'] ]['phase'] && 1 === $fixture->data['calls']['complete'], 'completion side effect lost its durable finalizing claim' );
	$recovered = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $recovered ) && 'completed' === $recovered['phase'] && 1 === $fixture->data['calls']['complete'], 'known-ready completion was repeated after a receipt journal failure' );
}

function resource_upload_test_strict_inputs_and_safe_resume_projection(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	resource_upload_error( resource_upload_prepare( $service, [ 'file_name' => '../book.pdf' ] ), 'resource_upload_invalid_file_name', 'path-like filename was accepted' );
	resource_upload_error( resource_upload_prepare( $service, [ 'file_type' => 'application/epub+zip' ] ), 'resource_upload_invalid_file_type', 'mismatched MIME type was accepted' );
	resource_upload_error( resource_upload_prepare( $service, [ 'unexpected' => true ] ), 'resource_upload_unknown_field', 'unknown input field was accepted' );
	resource_upload_error( resource_upload_prepare( $service, [ 'description' => str_repeat( 'é', 32769 ) ] ), 'resource_upload_invalid_description', 'description over 65536 UTF-8 bytes was accepted' );

	$input = resource_upload_input( [ 'file_name' => 'book.epub', 'file_type' => 'application/epub+zip', 'language' => 'en-US', 'syllabus_id' => 3 ] );
	$prepared = $service->prepare( 44, 7, $input );
	resource_upload_assert( is_array( $prepared ), 'valid EPUB declarations were rejected' );
	resource_upload_assert( 'book.epub' === $prepared['file_name'] && 'application/epub+zip' === $prepared['file_type'] && 1234 === $prepared['file_size'], 'file declarations were not returned for resume' );
	resource_upload_assert( 'en-US' === $prepared['language'] && 3 === $prepared['resource']['syllabus_id'], 'normalized language or resource scope was lost' );
	resource_upload_assert( 'A new resource' === $prepared['resource']['title'] && 'owned' === $prepared['resource']['library_sync_mode'] && [] === $prepared['resource']['document_options'], 'saved resource projection is incomplete' );
	$inspected = $service->inspect( 44, 7, $prepared['operation_id'] );
	resource_upload_assert( is_array( $inspected ) && isset( $inspected['upload_url'] ) && [ 'X-Upload-Token' => 'delegated-header-secret' ] === ( $inspected['upload_headers'] ?? null ) && ! isset( $inspected['ticket'] ) && ! isset( $inspected['gdrive_id'] ), 'inspect did not return the safe owner resume projection' );
}

function resource_upload_test_production_store_uses_private_options_and_bounded_lock(): void {
	global $wpdb, $resource_upload_test_options, $resource_upload_test_autoload;
	$wpdb = new Resource_Upload_Test_DB();
	$store = new IARF_LMS_Resource_Upload_Operation_Store();
	$operation_id = str_repeat( 'b', 64 );
	$journal = [ 'phase' => 'intent_saved', 'actor_id' => 7, 'course_id' => 44 ];
	resource_upload_assert( true === $store->set( $operation_id, $journal ), 'production store could not create an option journal' );
	$name = IARF_LMS_Resource_Upload_Operation_Store::OPTION_PREFIX . $operation_id;
	resource_upload_assert( false === $resource_upload_test_autoload[ $name ], 'operation journal was created as autoloaded' );
	resource_upload_assert( $journal === $store->get( $operation_id ), 'production store did not read its journal' );
	$journal['phase'] = 'creating';
	resource_upload_assert( true === $store->set( $operation_id, $journal ) && $journal === $store->get( $operation_id ), 'production store did not update its journal' );
	resource_upload_assert( false === $resource_upload_test_autoload[ $name ], 'updated operation journal became autoloaded' );
	resource_upload_assert( true === $store->acquire( $operation_id ), 'production store did not acquire its operation lock' );
	resource_upload_assert( strlen( $wpdb->last_lock_name ) <= 64, 'operation lock name exceeds the database advisory-lock bound' );
	resource_upload_assert( false === $store->acquire( $operation_id ), 'production store ignored an already-held operation lock' );
	resource_upload_assert( true === $store->release( $operation_id ) && [] === $wpdb->locks, 'production store did not release its operation lock' );
	resource_upload_assert( null === $store->get( str_repeat( 'c', 64 ) ), 'production store did not represent a missing option as null' );
}

function resource_upload_test_failed_completion_asks_library_again(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$fixture->data['complete_mode'] = 'lost_pending';
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'resource_upload_reconciliation_required', 'a lost completion before the Library claimed the version was not reported' );
	$fixture->data['complete_mode'] = 'ready';
	$completed = $service->complete( 44, 7, $prepared['operation_id'], $input );
	resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'a retry with the same completion key did not complete the version the Library still held as pending' );
	resource_upload_assert( 2 === $fixture->data['calls']['complete'], 'the retry did not ask the Library to complete again' );
}

function resource_upload_test_unfinished_completion_can_be_canceled(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['complete_mode'] = 'lost_pending';
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	resource_upload_error( $service->complete( 44, 7, $prepared['operation_id'], $input ), 'resource_upload_reconciliation_required', 'a lost completion did not require inspection' );
	$canceled = $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'an unfinished completion of a pending version could not be canceled' );
	resource_upload_assert( 1 === $fixture->data['calls']['detach'] && 1 === $fixture->data['calls']['complete'], 'canceling an unfinished completion did not detach the draft once without completing it' );
}

function resource_upload_test_refused_start_returns_to_resource_saved(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['start_refusals'] = [ [ 'drive_upload_refused', 422 ] ];
	$refused = resource_upload_prepare( $service );
	resource_upload_error( $refused, 'resource_upload_start_failed', 'a refused upload start was not returned as a refusal' );
	resource_upload_assert( 422 === $refused->get_error_data()['status'], 'a refused upload start lost its status' );
	$operation_id = hash( 'sha256', '7|44|resource-key-000001' );
	$left = $refused->get_error_data();
	resource_upload_assert( $operation_id === ( $left['operation_id'] ?? null ) && 'resource_saved' === $left['phase'] && true === $left['can_cancel'], 'a refused upload start did not name the draft it leaves behind' );
	resource_upload_assert( 'resource_saved' === $store->rows[ $operation_id ]['phase'], 'a refused upload start did not return the operation to its draft resource' );
	$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => 11, 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 1 === $fixture->data['calls']['detach'], 'a refused upload start could not be canceled to remove its draft' );
}

function resource_upload_test_unconfigured_drive_retries_with_the_same_key(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['start_refusals'] = [ [ 'gdrive_not_configured', 503 ] ];
	resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_start_failed', 'an unconfigured Drive was not refused before allocation' );
	$prepared = resource_upload_prepare( $service );
	resource_upload_assert( is_array( $prepared ) && 'uploading' === $prepared['phase'], 'the same key did not retry the start once Drive was configured' );
	resource_upload_assert( 2 === $fixture->data['calls']['start'] && 1 === $fixture->data['calls']['logical_create'], 'the retry repeated the resource creation or did not start again' );
}

function resource_upload_test_unknown_allocation_can_be_canceled(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['start_lost_reply_once'] = true;
	$input = resource_upload_input();
	resource_upload_error( $service->prepare( 44, 7, $input ), 'resource_upload_reconciliation_required', 'an allocation of unknown outcome did not require inspection' );
	$operation_id = hash( 'sha256', '7|44|' . $input['idempotency_key'] );
	$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => 11, 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'an allocation of unknown outcome could not be canceled' );
	resource_upload_assert( 1 === $fixture->data['calls']['start'] && 1 === $fixture->data['calls']['detach'], 'canceling an unknown allocation allocated again or did not detach the draft once' );
}

function resource_upload_test_actor_refused_before_allocation_keeps_the_draft(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['deny_after_create'] = true;
	$input = resource_upload_input();
	resource_upload_error( $service->prepare( 44, 7, $input ), 'forbidden', 'an actor refused after the draft was created was not refused' );
	$operation_id = hash( 'sha256', '7|44|' . $input['idempotency_key'] );
	resource_upload_assert( 'resource_saved' === $store->rows[ $operation_id ]['phase'] && 0 === $fixture->data['calls']['start'], 'a refusal before the start left the operation claimed for allocation' );
}

function resource_upload_test_refused_create_leaves_nothing_to_cancel(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$fixture->data['create_refusals'] = [ [ 'resource_create_rejected', 422 ] ];
	$input = resource_upload_input();
	resource_upload_error( $service->prepare( 44, 7, $input ), 'resource_upload_create_failed', 'a refused resource creation was not returned as a refusal' );
	$operation_id = hash( 'sha256', '7|44|' . $input['idempotency_key'] );
	resource_upload_assert( 'intent_saved' === $store->rows[ $operation_id ]['phase'], 'a refused resource creation did not return the operation to its intent' );
	$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => 10, 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 0 === $fixture->data['calls']['detach'], 'a refused resource creation could not be canceled' );
}

function resource_upload_test_cancel_retry_accepts_a_new_key(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$revision = $prepared['content_revision'];
	$fixture->data['detach_lost_reply_once'] = true;
	resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_reconciliation_required', 'a lost detach reply did not require inspection' );
	$canceled = $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000002' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'a cancellation repeated with a new key was refused' );
	resource_upload_assert( 1 === $fixture->data['logical_detach'] && 2 === $fixture->data['calls']['detach'], 'the repeated cancellation did not replay the single detach' );
}

function resource_upload_test_refused_detach_restores_the_phase_for_a_new_revision(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['detach_refusals'] = [ [ 'course_revision_conflict', 409 ] ];
	$first = $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_error( $first, 'course_revision_conflict', 'a refused detach was not reported as the course moving on' );
	resource_upload_assert( $fixture->data['content_revision'] === $first->get_error_data()['current_revision'], 'the revision conflict omitted the course revision' );
	resource_upload_assert( 'uploading' === $store->rows[ $prepared['operation_id'] ]['phase'], 'a refused detach left the operation canceling' );
	$canceled = $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $fixture->data['content_revision'], 'idempotency_key' => 'cancel-key-00000002' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'a new revision and key could not cancel after a refused detach' );
}

function resource_upload_test_cancel_after_the_draft_was_removed_by_hand(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['detach_refusals'] = [ [ 'resource_not_found', 404 ] ];
	$canceled = $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'an upload whose draft was already removed could not be canceled' );
}

function resource_upload_test_version_ready_during_cancel_is_not_stranded(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['ready_on_inspect'] = $fixture->data['calls']['inspect'] + 2;
	resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_ready', 'a version that became ready during cancellation was not refused' );
	resource_upload_assert( 0 === $fixture->data['calls']['detach'], 'a version that became ready during cancellation was detached' );
	$completed = $service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
	resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'an upload refused cancellation after becoming ready could not be completed' );
}

/**
 * Decision 1 as a table. Each row reaches one state of an upload, then checks
 * the phase and the two offers its answer carries, and runs the exit that must
 * lead out of it. A state with neither offer is a dead end.
 */
function resource_upload_test_every_state_has_an_exit(): void {
	$rows = [
		'intent saved, Library not yet asked to create' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$store->fail_set_on = [ 2 ];
				resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_journal_unavailable', 'the intent fixture reached the create effect' );
				return [ $service, $fixture, hash( 'sha256', '7|44|resource-key-000001' ), 10 ];
			},
			'phase' => 'intent_saved', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 0 === $fixture->data['calls']['detach'], 'an intent that created nothing could not be canceled' );
			},
		],
		'create reply lost' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$fixture->data['create_lost_reply_once'] = true;
				resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_create_failed', 'the lost create reply was not reported' );
				return [ $service, $fixture, hash( 'sha256', '7|44|resource-key-000001' ), 10 ];
			},
			'phase' => 'creating', 'retry' => true, 'cancel' => false,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$retried = resource_upload_prepare( $service );
				resource_upload_assert( is_array( $retried ) && 'uploading' === $retried['phase'], 'a lost create could not be retried to its upload ticket' );
			},
		],
		'ticket issued' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'uploading', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$completed = $service->complete( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'complete-key-000001' ] );
				resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'an uploaded version could not be completed' );
			},
		],
		'Library reports the version failed processing' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$fixture->data['readiness'] = 'failed';
				$refused = $service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
				resource_upload_error( $refused, 'resource_upload_processing_failed', 'a failed version was sent to completion' );
				resource_upload_assert( false === $refused->get_error_data()['can_retry'] && true === $refused->get_error_data()['can_cancel'], 'the refusal of a failed version offered a retry that cannot succeed' );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'uploading', 'retry' => false, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 1 === $fixture->data['calls']['detach'], 'a failed version could not be canceled' );
			},
		],
		'completion lost before the Library claimed the version' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$fixture->data['complete_mode'] = 'lost_pending';
				$service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'finalizing', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$fixture->data['complete_mode'] = 'ready';
				$completed = $service->complete( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'complete-key-000001' ] );
				resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'a finalizing upload could not be completed by its retry' );
			},
		],
		'Library is processing after completion' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$fixture->data['complete_mode'] = 'processing';
				$service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'finalizing', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'a completion still processing could not be canceled' );
			},
		],
		'completion needs inspection' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
				$fixture->data['complete_mode'] = 'processing';
				$service->complete( 44, 7, $prepared['operation_id'], $input );
				$service->complete( 44, 7, $prepared['operation_id'], $input );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'reconciliation_required', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'an upload awaiting inspection could not be canceled' );
			},
		],
		'Library version not visible' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$fixture->data['exists'] = false;
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'uploading', 'retry' => true, 'cancel' => false,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$fixture->data['exists'] = true;
				$completed = $service->complete( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'complete-key-000001' ] );
				resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'an upload whose version became visible could not be completed' );
			},
		],
		'completed' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'completed', 'retry' => false, 'cancel' => false,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$replay = $service->complete( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'complete-key-000001' ] );
				resource_upload_assert( is_array( $replay ) && true === $replay['idempotency_replay'], 'a completed upload did not replay its receipt' );
			},
		],
		'canceled' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'canceled', 'retry' => false, 'cancel' => false,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$replay = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $replay ) && true === $replay['idempotency_replay'], 'a canceled upload did not replay its receipt' );
			},
		],
		'upload start refused before any allocation' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$fixture->data['start_refusals'] = [ [ 'drive_upload_refused', 422 ] ];
				resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_start_failed', 'the refused start was not reported' );
				return [ $service, $fixture, hash( 'sha256', '7|44|resource-key-000001' ), 11 ];
			},
			'phase' => 'resource_saved', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 1 === $fixture->data['calls']['detach'], 'a refused start could not be canceled to its draft removal' );
			},
		],
		'upload start outcome unknown' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$fixture->data['start_lost_reply_once'] = true;
				resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_reconciliation_required', 'the unknown start was not reported' );
				return [ $service, $fixture, hash( 'sha256', '7|44|resource-key-000001' ), 11 ];
			},
			'phase' => 'reconciliation_required', 'retry' => false, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 1 === $fixture->data['calls']['start'], 'an unknown start could not be canceled without allocating again' );
			},
		],
		'resource creation refused' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$fixture->data['create_refusals'] = [ [ 'resource_create_rejected', 422 ] ];
				resource_upload_error( resource_upload_prepare( $service ), 'resource_upload_create_failed', 'the refused creation was not reported' );
				return [ $service, $fixture, hash( 'sha256', '7|44|resource-key-000001' ), 10 ];
			},
			'phase' => 'intent_saved', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000001' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 0 === $fixture->data['calls']['detach'], 'a refused creation could not be canceled' );
			},
		],
		'draft detach outcome unknown' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$fixture->data['detach_lost_reply_once'] = true;
				resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] ), 'resource_upload_reconciliation_required', 'the lost detach was not reported' );
				return [ $service, $fixture, $prepared['operation_id'], $prepared['content_revision'] ];
			},
			'phase' => 'canceling', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000002' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'] && 1 === $fixture->data['logical_detach'], 'an unknown detach could not be canceled with a new key' );
			},
		],
		'draft detach refused' => [
			'reach' => static function () {
				[ $service, $store, $fixture ] = resource_upload_fixture();
				$prepared = resource_upload_prepare( $service );
				$fixture->data['detach_refusals'] = [ [ 'course_revision_conflict', 409 ] ];
				resource_upload_error( $service->cancel( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ] ), 'course_revision_conflict', 'the refused detach was not reported' );
				return [ $service, $fixture, $prepared['operation_id'], $fixture->data['content_revision'] ];
			},
			'phase' => 'uploading', 'retry' => true, 'cancel' => true,
			'exit' => static function ( $service, $fixture, $operation_id, $revision ) {
				$canceled = $service->cancel( 44, 7, $operation_id, [ 'expected_revision' => $revision, 'idempotency_key' => 'cancel-key-00000002' ] );
				resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'a refused detach could not be canceled at the course revision' );
			},
		],
	];
	foreach ( $rows as $state => $row ) {
		[ $service, $fixture, $operation_id, $revision ] = $row['reach']();
		$answer = $service->inspect( 44, 7, $operation_id );
		resource_upload_assert( is_array( $answer ), $state . ': the answer was a refusal' );
		resource_upload_assert( $row['phase'] === $answer['phase'], $state . ': the phase was ' . $answer['phase'] . ', not ' . $row['phase'] );
		resource_upload_assert( $row['retry'] === $answer['can_retry'] && $row['cancel'] === $answer['can_cancel'], $state . ': can_retry and can_cancel did not match the table' );
		$row['exit']( $service, $fixture, $operation_id, $revision );
	}
}

function resource_upload_test_missing_version_cancel_opens_after_fifteen_minutes(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$operation_id = $prepared['operation_id'];
	$cancel = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'cancel-key-00000001' ];
	$fixture->data['exists'] = false;
	$service->inspect( 44, 7, $operation_id );
	resource_upload_error( $service->cancel( 44, 7, $operation_id, $cancel ), 'resource_upload_version_missing', 'a second look straight after the first missing look cancelled the upload' );
	resource_upload_assert( 0 === $fixture->data['calls']['detach'] && 'uploading' === $store->rows[ $operation_id ]['phase'], 'an early missing look reached detach or moved the phase' );
	resource_upload_assert( false === $service->inspect( 44, 7, $operation_id )['can_cancel'], 'cancel was offered before fifteen minutes had passed' );
	$store->rows[ $operation_id ]['missing_first_at'] = time() - 900;
	resource_upload_assert( true === $service->inspect( 44, 7, $operation_id )['can_cancel'], 'cancel was not offered once the version had been missing for fifteen minutes' );
	$starts = $fixture->data['calls']['start'];
	$completes = $fixture->data['calls']['complete'];
	$canceled = $service->cancel( 44, 7, $operation_id, $cancel );
	resource_upload_assert( is_array( $canceled ) && 'canceled' === $canceled['phase'], 'a version still missing after fifteen minutes could not be canceled' );
	resource_upload_assert( 1 === $fixture->data['calls']['detach'] && $starts === $fixture->data['calls']['start'] && $completes === $fixture->data['calls']['complete'] && false === $fixture->data['provider_bytes_deleted'], 'the missing-version cancel reached the provider or detached twice' );
	resource_upload_assert( true === $canceled['receipt']['provider_bytes_preserved'], 'the missing-version cancel dropped the preservation receipt' );
}


function resource_upload_test_published_version_completes_the_operation(): void {
	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$operation_id = $prepared['operation_id'];
	$input = [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ];
	$fixture->data['complete_mode'] = 'lost_pending';
	resource_upload_error( $service->complete( 44, 7, $operation_id, $input ), 'resource_upload_reconciliation_required', 'a lost completion did not ask for inspection' );
	resource_upload_assert( 'finalizing' === $store->rows[ $operation_id ]['phase'], 'the lost completion did not leave the operation finalizing' );
	$fixture->data['published'] = true;
	$completed = $service->complete( 44, 7, $operation_id, $input );
	resource_upload_assert( is_array( $completed ) && 'completed' === $completed['phase'], 'a finalizing operation whose version was published did not complete' );
	resource_upload_assert( 'completed' === $store->rows[ $operation_id ]['phase'] && 1 === $fixture->data['calls']['complete'], 'the published version was processed again or the operation stayed finalizing' );
	$replay = $service->complete( 44, 7, $operation_id, $input );
	resource_upload_assert( is_array( $replay ) && true === $replay['idempotency_replay'] && $completed['receipt'] === $replay['receipt'], 'the published completion did not replay its receipt' );

	[ $service, $store, $fixture ] = resource_upload_fixture();
	$prepared = resource_upload_prepare( $service );
	$fixture->data['published'] = true;
	$done = $service->complete( 44, 7, $prepared['operation_id'], [ 'expected_revision' => $prepared['content_revision'], 'idempotency_key' => 'complete-key-000001' ] );
	resource_upload_assert( is_array( $done ) && 'completed' === $done['phase'] && 0 === $fixture->data['calls']['complete'], 'an uploading operation whose version was already published did not complete without reprocessing' );
}


$tests = [
	'replay and payload identity' => 'resource_upload_test_prepare_replay_and_payload',
	'owner scope and stale revision' => 'resource_upload_test_optional_digest_owner_scope_and_stale_revision',
	'create replay after lost reply' => 'resource_upload_test_create_replay_after_lost_reply',
	'allocation ambiguity' => 'resource_upload_test_start_interruption_is_not_reallocated',
	'lost completion recovery' => 'resource_upload_test_lost_completion_recovers_known_ready',
	'already-ready first completion' => 'resource_upload_test_first_completion_records_already_ready_version',
	'pending completion ambiguity' => 'resource_upload_test_pending_completion_is_not_repeated',
	'exact version and track replay' => 'resource_upload_test_exact_version_and_ready_track_replay',
	'cancel preservation and guards' => 'resource_upload_test_cancel_preserves_bytes_and_refuses_ready',
	'cancel lost reply recovery' => 'resource_upload_test_cancel_lost_reply_replays_canonical_detach',
	'cancel creation ambiguity' => 'resource_upload_test_cancel_create_ambiguity_and_intent_saved',
	'journal failure barriers' => 'resource_upload_test_journal_claim_failures_stop_effects',
	'post-effect journal failures' => 'resource_upload_test_post_effect_journal_failures_remain_reconcilable',
	'strict input and resume projection' => 'resource_upload_test_strict_inputs_and_safe_resume_projection',
	'production operation store' => 'resource_upload_test_production_store_uses_private_options_and_bounded_lock',
	'failed completion asks the Library again' => 'resource_upload_test_failed_completion_asks_library_again',
	'unfinished completion can be canceled' => 'resource_upload_test_unfinished_completion_can_be_canceled',
	'every upload state has an exit' => 'resource_upload_test_every_state_has_an_exit',
	'refused start returns to its draft' => 'resource_upload_test_refused_start_returns_to_resource_saved',
	'unconfigured Drive retries with the same key' => 'resource_upload_test_unconfigured_drive_retries_with_the_same_key',
	'unknown allocation can be canceled' => 'resource_upload_test_unknown_allocation_can_be_canceled',
	'actor refused before allocation keeps the draft' => 'resource_upload_test_actor_refused_before_allocation_keeps_the_draft',
	'refused creation leaves nothing to cancel' => 'resource_upload_test_refused_create_leaves_nothing_to_cancel',
	'cancel retry accepts a new key' => 'resource_upload_test_cancel_retry_accepts_a_new_key',
	'refused detach restores the phase' => 'resource_upload_test_refused_detach_restores_the_phase_for_a_new_revision',
	'cancel after the draft was removed by hand' => 'resource_upload_test_cancel_after_the_draft_was_removed_by_hand',
	'version ready during cancel is not stranded' => 'resource_upload_test_version_ready_during_cancel_is_not_stranded',
		'missing version cancel waits for fifteen minutes' => 'resource_upload_test_missing_version_cancel_opens_after_fifteen_minutes',
	'published version completes the operation' => 'resource_upload_test_published_version_completes_the_operation',
];
foreach ( $tests as $name => $test ) {
	$test();
	fwrite( STDOUT, "PASS {$name}\n" );
}
fwrite( STDOUT, 'Passed ' . count( $tests ) . " resource upload service checks.\n" );
