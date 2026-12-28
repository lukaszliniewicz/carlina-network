<?php
declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code, string $message = '', $data = null ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}

	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class WP_REST_Response {
	private $data;
	private int $status;
	private array $headers = [];

	public function __construct( $data, int $status = 200 ) {
		$this->data = $data;
		$this->status = $status;
	}

	public function header( string $name, string $value ): void { $this->headers[$name] = $value; }
	public function get_header( string $name ) { return $this->headers[$name] ?? null; }
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
}

function rest_ensure_response( $value ) {
	if ( is_wp_error( $value ) || $value instanceof WP_REST_Response ) return $value;
	return new WP_REST_Response( $value );
}

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-language-registry.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-session-delivery-preflight.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-session-delivery-controller.php';

final class Session_Delivery_Controller_State {
	public array $calls = [];
	public int $authorization_calls = 0;
	public array $authorization_results = [];
	public array $errors = [];
	public array $revision_errors = [];
	public int $mutation_calls = 0;
	public array $revision_checks = [];
	public array $context;

	public function __construct() {
		$this->calls = [
			'course_record' => 0,
			'syllabus_snapshot' => 0,
			'revision_guard' => 0,
			'media_tracks' => 0,
			'languages' => 0,
			'source_entities' => 0,
			'localizations' => 0,
		];
		$this->context = session_delivery_controller_context();
	}

	public function read( string $name ) {
		++$this->calls[$name];
		return $this->errors[$name] ?? null;
	}

	public function mutate(): void { ++$this->mutation_calls; }
}

final class Session_Delivery_Controller_Request implements ArrayAccess {
	private array $route;
	private $json;
	private $body;

	public function __construct( $json, $body = null, int $course_id = 41 ) {
		$this->json = $json;
		$this->body = $body;
		$this->route = [ 'id' => $course_id ];
	}

	public function get_json_params() { return $this->json; }
	public function get_body_params() { return $this->body; }
	public function offsetExists( $offset ): bool { return array_key_exists( $offset, $this->route ); }
	public function offsetGet( $offset ): mixed { return $this->route[$offset] ?? null; }
	public function offsetSet( $offset, $value ): void { $this->route[$offset] = $value; }
	public function offsetUnset( $offset ): void { unset( $this->route[$offset] ); }
}

final class Session_Delivery_Course_Service {
	private Session_Delivery_Controller_State $state;

	public function __construct( Session_Delivery_Controller_State $state ) { $this->state = $state; }

	public function get_course_record( $course_id ) {
		$error = $this->state->read( 'course_record' );
		if ( $error ) return $error;
		if ( 41 !== (int) $course_id ) return null;
		return (object) $this->state->context['course'];
	}

	public function get_syllabus_write_snapshot( $course_id ) {
		$error = $this->state->read( 'syllabus_snapshot' );
		if ( $error ) return $error;
		return [ 'items' => $this->state->context['syllabus'] ];
	}

	public function create_course() { $this->state->mutate(); }
	public function update_course() { $this->state->mutate(); }
	public function save_syllabus() { $this->state->mutate(); }
	public function delete_syllabus() { $this->state->mutate(); }
}

final class Session_Delivery_Localization_Service {
	private Session_Delivery_Controller_State $state;

	public function __construct( Session_Delivery_Controller_State $state ) { $this->state = $state; }

	public function assert_expected_revision( $course_id, $expected_revision, $write ) {
		++$this->state->calls['revision_guard'];
		$this->state->revision_checks[] = [ (int) $course_id, $expected_revision, $write ];
		$index = $this->state->calls['revision_guard'];
		return $this->state->revision_errors[$index] ?? true;
	}

	public function get_media_tracks( $course_id, $include_pending ) {
		$error = $this->state->read( 'media_tracks' );
		return $error ?: $this->state->context['media_tracks'];
	}

	public function get_course_languages( $course_id, $include_pending, $tracks ) {
		$error = $this->state->read( 'languages' );
		return $error ?: $this->state->context['languages'];
	}

	public function get_source_entities( $course_id ) {
		$error = $this->state->read( 'source_entities' );
		return $error ?: $this->state->context['source_entities'];
	}

	public function get_localizations( $course_id, array $filters, $include_pending ) {
		$error = $this->state->read( 'localizations' );
		return $error ?: $this->state->context['localizations'];
	}

	public function save_course_language() { $this->state->mutate(); }
	public function save_localization() { $this->state->mutate(); }
	public function save_media_track() { $this->state->mutate(); }
	public function publish_course() { $this->state->mutate(); }
}

function session_delivery_controller_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS session delivery controller test failed: {$message}\n" );
		exit( 1 );
	}
}

function session_delivery_controller_context(): array {
	$parent_hash = str_repeat( 'a', 64 );
	$occurrence_hash = str_repeat( 'b', 64 );
	$track = static function ( string $role, string $language, array $sources, string $dub_mode = '' ): array {
		$result = [
			'entity_type' => 'syllabus',
			'entity_id' => 10,
			'role' => $role,
			'language_code' => $language,
			'timeline_group' => 'original',
			'readiness_status' => 'ready',
			'sources' => $sources,
		];
		if ( '' !== $dub_mode ) $result['dub_mode'] = $dub_mode;
		return $result;
	};
	return [
		'course' => [ 'id' => 41, 'content_revision' => 12, 'source_language' => 'en', 'access_mode' => 'members', 'published_revision_id' => 0 ],
		'syllabus' => [
			[ 'id' => 10, 'parent_id' => 0, 'title' => 'Parent session', 'description' => 'Parent description' ],
			[ 'id' => 11, 'parent_id' => 10, 'title' => 'Occurrence', 'description' => 'Occurrence description' ],
		],
		'languages' => [
			[ 'language' => 'en', 'source' => true, 'delivery_level' => 'text', 'completion_percent' => 100 ],
			[ 'language' => 'de', 'source' => false, 'delivery_level' => 'dubbed', 'completion_percent' => 100 ],
		],
		'source_entities' => [
			[ 'entity_type' => 'syllabus', 'entity_id' => 10, 'source_hash' => $parent_hash ],
			[ 'entity_type' => 'syllabus', 'entity_id' => 11, 'source_hash' => $occurrence_hash ],
		],
		'localizations' => [
			[ 'entity_type' => 'syllabus', 'entity_id' => 10, 'language' => 'de', 'source_hash' => $parent_hash, 'status' => 'approved', 'is_stale' => false, 'title' => 'Sitzung', 'description' => 'Beschreibung' ],
			[ 'entity_type' => 'syllabus', 'entity_id' => 11, 'language' => 'de', 'source_hash' => $occurrence_hash, 'status' => 'approved', 'is_stale' => false, 'title' => 'Termin', 'description' => 'Beschreibung' ],
		],
		'media_tracks' => [
			$track( 'main', 'en', [ [ 'id' => 1, 'provider' => 'drive', 'provider_ref' => 'main-1', 'readiness_status' => 'ready' ] ] ),
			$track( 'dub', 'de', [ [ 'id' => 2, 'provider' => 'drive', 'provider_ref' => 'dub-1', 'readiness_status' => 'ready' ] ], 'separate_video' ),
		],
	];
}

function session_delivery_controller_manifest(): array {
	return [
		'expected_revision' => 12,
		'syllabus_id' => 11,
		'files' => [
			[ 'key' => 'doc-1', 'file_name' => 'book.pdf', 'file_type' => 'application/pdf', 'file_size' => 1048576, 'role' => 'document', 'language' => 'de', 'sha256' => str_repeat( 'c', 64 ) ],
			[ 'key' => 'main-1', 'file_name' => 'session.mp4', 'file_type' => 'video/mp4', 'file_size' => 5000000, 'role' => 'main', 'language' => 'en', 'duration_ms' => 10000, 'timeline_group' => 'original' ],
			[ 'key' => 'caption-1', 'file_name' => 'session.vtt', 'file_type' => 'text/vtt', 'file_size' => 1000, 'role' => 'subtitle', 'language' => 'de', 'cue_end_ms' => 9000 ],
			[ 'key' => 'dub-1', 'file_name' => 'session-dub.m4a', 'file_type' => 'audio/mp4', 'file_size' => 3000000, 'role' => 'dub', 'language' => 'de', 'timeline_group' => 'original', 'dub_mode' => 'separate_video' ],
		],
	];
}

function session_delivery_controller_fixture( array $authorization_results = [] ): array {
	$state = new Session_Delivery_Controller_State();
	$state->authorization_results = $authorization_results;
	$course_service = new Session_Delivery_Course_Service( $state );
	$localization_service = new Session_Delivery_Localization_Service( $state );
	$authorize = static function ( $request ) use ( $state ) {
		++$state->authorization_calls;
		return $state->authorization_results[$state->authorization_calls - 1] ?? true;
	};
	$controller = new IARF_LMS_Session_Delivery_Controller( $authorize, $course_service, $localization_service );
	return [ $controller, $state ];
}

function session_delivery_controller_request( $body, bool $is_json = true, int $course_id = 41 ): Session_Delivery_Controller_Request {
	return $is_json
		? new Session_Delivery_Controller_Request( $body, null, $course_id )
		: new Session_Delivery_Controller_Request( null, $body, $course_id );
}

function session_delivery_controller_error( $result, string $code, int $status, string $message ): void {
	session_delivery_controller_assert( is_wp_error( $result ), $message . ' (expected WP_Error)' );
	session_delivery_controller_assert( $code === $result->get_error_code(), $message . ' (wrong error code)' );
	session_delivery_controller_assert( $status === ( $result->get_error_data()['status'] ?? null ), $message . ' (wrong status)' );
}

function session_delivery_controller_assert_no_mutations( Session_Delivery_Controller_State $state, string $case ): void {
	session_delivery_controller_assert( 0 === $state->mutation_calls, $case . ' invoked a mutation method.' );
}

function session_delivery_controller_assert_counts( Session_Delivery_Controller_State $state, array $expected, string $case ): void {
	foreach ( $state->calls as $name => $count ) {
		session_delivery_controller_assert( ( $expected[$name] ?? 0 ) === $count, $case . ' had unexpected ' . $name . ' count (' . $count . ').' );
	}
}

$manifest = session_delivery_controller_manifest();

// Initial denial happens before any course or localization service read.
[ $controller, $state ] = session_delivery_controller_fixture( [ false ] );
$result = $controller->preflight( session_delivery_controller_request( $manifest ) );
session_delivery_controller_error( $result, 'forbidden', 403, 'initial authorization denial' );
session_delivery_controller_assert( 1 === $state->authorization_calls, 'initial denial retried authorization.' );
session_delivery_controller_assert_counts( $state, [], 'initial authorization denial' );
session_delivery_controller_assert_no_mutations( $state, 'initial authorization denial' );

// A true dry-run transport marker is removed and the exact preflight response is private/no-store.
[ $controller, $state ] = session_delivery_controller_fixture( [ true, true ] );
$body = $manifest;
$body['dry_run'] = true;
$result = $controller->preflight( session_delivery_controller_request( $body ) );
session_delivery_controller_assert( $result instanceof WP_REST_Response, 'valid preflight did not return a REST response.' );
session_delivery_controller_assert( 200 === $result->get_status(), 'valid preflight returned an unexpected status.' );
session_delivery_controller_assert( 'no-store, private' === $result->get_header( 'Cache-Control' ), 'response was not private and no-store.' );
$response = $result->get_data();
session_delivery_controller_assert( 'session_delivery' === ( $response['scope'] ?? null ), 'valid preflight scope is missing.' );
session_delivery_controller_assert( 11 === ( $response['requested_syllabus_id'] ?? null ) && 10 === ( $response['media_owner_id'] ?? null ), 'occurrence did not retain its parent media owner.' );
session_delivery_controller_assert( 11 === ( $response['files'][0]['placement_syllabus_id'] ?? null ), 'document placement did not retain the requested occurrence.' );
session_delivery_controller_assert( 10 === ( $response['files'][1]['media_owner_id'] ?? null ), 'media did not retain the parent media owner.' );
session_delivery_controller_assert( 2 === $state->authorization_calls, 'valid preflight did not perform both authorization checks.' );
session_delivery_controller_assert_counts( $state, [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 2, 'media_tracks' => 1, 'languages' => 1, 'source_entities' => 1, 'localizations' => 1 ], 'valid preflight' );
session_delivery_controller_assert( [ [ 41, 12, false ], [ 41, 12, false ] ] === $state->revision_checks, 'preflight did not guard the same revision before and after reads.' );
session_delivery_controller_assert_no_mutations( $state, 'valid preflight' );

// Only dry_run=true is stripped; unknown fields and dry_run=false remain invalid.
foreach ( [
	'unknown key' => array_replace( $manifest, [ 'unexpected' => true, 'dry_run' => true ] ),
	'dry_run=false' => array_replace( $manifest, [ 'dry_run' => false ] ),
] as $case => $body ) {
	[ $controller, $state ] = session_delivery_controller_fixture();
	$result = $controller->preflight( session_delivery_controller_request( $body ) );
	session_delivery_controller_error( $result, 'session_delivery_unknown_field', 400, $case );
	session_delivery_controller_assert( 1 === $state->authorization_calls, $case . ' reached the final authorization check.' );
	session_delivery_controller_assert_counts( $state, [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 1, 'media_tracks' => 1, 'languages' => 1, 'source_entities' => 1, 'localizations' => 1 ], $case );
	session_delivery_controller_assert_no_mutations( $state, $case );
}

// Non-array JSON/body payloads are rejected before service reads.
foreach ( [
	'json object' => [ new stdClass(), true ],
	'body scalar' => [ 'not-an-array', false ],
] as $case => [ $body, $is_json ] ) {
	[ $controller, $state ] = session_delivery_controller_fixture();
	$result = $controller->preflight( session_delivery_controller_request( $body, $is_json ) );
	session_delivery_controller_error( $result, 'session_delivery_manifest_invalid', 400, $case );
	session_delivery_controller_assert( 1 === $state->authorization_calls, $case . ' did not stop after initial authorization.' );
	session_delivery_controller_assert_counts( $state, [], $case );
	session_delivery_controller_assert_no_mutations( $state, $case );
}

// An initial revision conflict stops before syllabus/localization collection.
[ $controller, $state ] = session_delivery_controller_fixture();
$state->revision_errors[1] = new WP_Error( 'course_revision_conflict', 'Stale before reads.', [ 'status' => 409 ] );
$result = $controller->preflight( session_delivery_controller_request( $manifest ) );
session_delivery_controller_error( $result, 'course_revision_conflict', 409, 'initial revision conflict' );
session_delivery_controller_assert_counts( $state, [ 'course_record' => 1, 'revision_guard' => 1 ], 'initial revision conflict' );
session_delivery_controller_assert( 1 === $state->authorization_calls, 'initial conflict reached final authorization.' );
session_delivery_controller_assert_no_mutations( $state, 'initial revision conflict' );

// A final revision conflict cannot return a response built from the earlier snapshot.
[ $controller, $state ] = session_delivery_controller_fixture();
$state->revision_errors[2] = new WP_Error( 'course_revision_conflict', 'Changed during reads.', [ 'status' => 409 ] );
$result = $controller->preflight( session_delivery_controller_request( $manifest ) );
session_delivery_controller_error( $result, 'course_revision_conflict', 409, 'final revision conflict' );
session_delivery_controller_assert_counts( $state, [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 2, 'media_tracks' => 1, 'languages' => 1, 'source_entities' => 1, 'localizations' => 1 ], 'final revision conflict' );
session_delivery_controller_assert( 1 === $state->authorization_calls, 'final revision conflict reached final authorization.' );
session_delivery_controller_assert_no_mutations( $state, 'final revision conflict' );

// Final authorization revocation cannot return a now-unauthorized response.
[ $controller, $state ] = session_delivery_controller_fixture( [ true, false ] );
$result = $controller->preflight( session_delivery_controller_request( $manifest ) );
session_delivery_controller_error( $result, 'forbidden', 403, 'final authorization revocation' );
session_delivery_controller_assert( 2 === $state->authorization_calls, 'final authorization was not rechecked.' );
session_delivery_controller_assert_counts( $state, [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 2, 'media_tracks' => 1, 'languages' => 1, 'source_entities' => 1, 'localizations' => 1 ], 'final authorization revocation' );
session_delivery_controller_assert_no_mutations( $state, 'final authorization revocation' );

// Each authoritative read error is returned unchanged and stops later reads.
$read_error_cases = [
	'course_record' => [ 'course_record' => 1 ],
	'syllabus_snapshot' => [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 1 ],
	'media_tracks' => [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 1, 'media_tracks' => 1 ],
	'languages' => [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 1, 'media_tracks' => 1, 'languages' => 1 ],
	'source_entities' => [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 1, 'media_tracks' => 1, 'languages' => 1, 'source_entities' => 1 ],
	'localizations' => [ 'course_record' => 1, 'syllabus_snapshot' => 1, 'revision_guard' => 1, 'media_tracks' => 1, 'languages' => 1, 'source_entities' => 1, 'localizations' => 1 ],
];
foreach ( $read_error_cases as $failed_read => $expected_counts ) {
	[ $controller, $state ] = session_delivery_controller_fixture();
	$sentinel = new WP_Error( 'fixture_' . $failed_read . '_failed', 'Read failed.', [ 'status' => 503 ] );
	$state->errors[$failed_read] = $sentinel;
	$result = $controller->preflight( session_delivery_controller_request( $manifest ) );
	session_delivery_controller_assert( $sentinel === $result, $failed_read . ' read error was not propagated unchanged.' );
	session_delivery_controller_assert_counts( $state, $expected_counts, $failed_read . ' read failure' );
	session_delivery_controller_assert( 1 === $state->authorization_calls, $failed_read . ' read failure reached final authorization.' );
	session_delivery_controller_assert_no_mutations( $state, $failed_read . ' read failure' );
}

fwrite( STDOUT, "LMS session delivery controller behavior tests passed.\n" );
