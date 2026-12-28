<?php

declare(strict_types=1);

// These are characterizations of the live Library delegation, so the Library is declared present.
if ( ! class_exists( 'Free_Library', false ) ) {
	require_once __DIR__ . '/stubs/free_library_stub.php';
}

/**
 * Public-callback characterization for the LMS media upload facade.
 *
 * The current checkout controller is the default source; callers can pass a
 * frozen source for characterization. Reports are optional. Without a report
 * or scratch path, VTT files use a unique owned temporary directory. This
 * fixture supplies finite WordPress, course, localization, subtitle, and
 * Library doubles; it never boots WordPress or contacts a database, provider,
 * or network service.
 */

$options = [
	'controller_source' => dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
	'report' => null,
	'scratch' => null,
];
foreach ( array_slice( $argv, 1 ) as $argument ) {
	if ( str_starts_with( $argument, '--controller-source=' ) ) {
		$options['controller_source'] = substr( $argument, strlen( '--controller-source=' ) );
	} elseif ( str_starts_with( $argument, '--report=' ) ) {
		$options['report'] = substr( $argument, strlen( '--report=' ) );
	} elseif ( str_starts_with( $argument, '--scratch=' ) ) {
		$options['scratch'] = substr( $argument, strlen( '--scratch=' ) );
	} else {
		fwrite( STDERR, 'Unknown option: ' . $argument . "\n" );
		exit( 2 );
	}
}

if ( ! is_string( $options['controller_source'] ) || '' === $options['controller_source'] || '/' !== $options['controller_source'][0] ) {
	fwrite( STDERR, "--controller-source must name an absolute PHP file path.\n" );
	exit( 2 );
}
$controller_source = realpath( $options['controller_source'] );
if ( false === $controller_source || ! is_file( $controller_source ) ) {
	fwrite( STDERR, "Controller source does not resolve to a file.\n" );
	exit( 2 );
}
if ( null !== $options['report'] && ( '' === $options['report'] || '/' !== $options['report'][0] ) ) {
	fwrite( STDERR, "--report must name an absolute JSON file path.\n" );
	exit( 2 );
}
if ( null !== $options['scratch'] && ( '' === $options['scratch'] || '/' !== $options['scratch'][0] ) ) {
	fwrite( STDERR, "--scratch must name an absolute directory path.\n" );
	exit( 2 );
}
$report_path = $options['report'];
$report_parent = null;
if ( null !== $report_path ) {
	$report_parent = dirname( $report_path );
	if ( ! is_dir( $report_parent ) && ! mkdir( $report_parent, 0700, true ) && ! is_dir( $report_parent ) ) {
		fwrite( STDERR, "Unable to create report directory.\n" );
		exit( 2 );
	}
}
$created_owned_scratch_path = null;
if ( null !== $options['scratch'] ) {
	$scratch_path = $options['scratch'];
} elseif ( null !== $report_parent ) {
	$scratch_path = $report_parent . DIRECTORY_SEPARATOR . 'scratch';
} else {
	try {
		$scratch_suffix = bin2hex( random_bytes( 16 ) );
	} catch ( Throwable $error ) {
		fwrite( STDERR, "Unable to generate a unique owned scratch directory name.\n" );
		exit( 2 );
	}
	$scratch_path = rtrim( sys_get_temp_dir(), DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . 'iarf-lms-upload-' . $scratch_suffix;
	if ( ! mkdir( $scratch_path, 0700 ) ) {
		fwrite( STDERR, "Unable to create the unique owned scratch directory.\n" );
		exit( 2 );
	}
	$created_owned_scratch_path = $scratch_path;
	if ( ! chmod( $scratch_path, 0700 ) ) {
		rmdir( $scratch_path );
		fwrite( STDERR, "Unable to restrict the owned scratch directory permissions.\n" );
		exit( 2 );
	}
	$mode = fileperms( $scratch_path );
	if ( false === $mode || 0700 !== ( $mode & 0777 ) ) {
		rmdir( $scratch_path );
		fwrite( STDERR, "Owned scratch directory permissions are not 0700.\n" );
		exit( 2 );
	}
}
if ( ! is_dir( $scratch_path ) && ! mkdir( $scratch_path, 0700, true ) && ! is_dir( $scratch_path ) ) {
	fwrite( STDERR, "Unable to create the owned scratch directory.\n" );
	exit( 2 );
}
$scratch_path = realpath( $scratch_path );
if ( false === $scratch_path || ! is_writable( $scratch_path ) ) {
	fwrite( STDERR, "Scratch directory does not resolve to a writable directory.\n" );
	exit( 2 );
}
if ( null !== $created_owned_scratch_path ) $created_owned_scratch_path = $scratch_path;

$lms_dir = dirname( dirname( $controller_source ) );
$plugin_root = dirname( dirname( $lms_dir ) );
$subtitle_service_source = $lms_dir . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'class-subtitle-workspace-service.php';
$library_upload_delegation_source = $lms_dir . DIRECTORY_SEPARATOR . 'services' . DIRECTORY_SEPARATOR . 'class-library-upload-delegation.php';
if ( ! is_file( $subtitle_service_source ) ) {
	fwrite( STDERR, "Subtitle workspace service is absent beside the supplied controller source.\n" );
	exit( 2 );
}
if ( ! is_file( $library_upload_delegation_source ) ) {
	fwrite( STDERR, "Library upload delegation service is absent beside the supplied controller source.\n" );
	exit( 2 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( $controller_source ) . DIRECTORY_SEPARATOR );
}
$GLOBALS['lms_upload_harness'] = [
	'bootstrap_warnings' => [],
];
set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
	$warning = [ 'severity' => $severity, 'message' => $message, 'file' => $file, 'line' => $line ];
	if ( isset( $GLOBALS['lms_upload_harness'] ) && is_array( $GLOBALS['lms_upload_harness'] ) ) {
		$GLOBALS['lms_upload_harness']['warnings'][] = $warning;
	}
	throw new ErrorException( $message, 0, $severity, $file, $line );
} );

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

final class WP_REST_Request implements ArrayAccess {
	private string $method;
	private string $route;
	private array $params;
	private array $body_params = [];
	private array $json_params = [];
	private array $url_params = [];
	private array $file_params = [];

	public function __construct( $method = 'GET', $route = '', array $params = [] ) {
		$this->method = strtoupper( (string) $method );
		$this->route = (string) $route;
		$this->params = $params;
	}

	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_param( $key ) {
		$key = (string) $key;
		if ( array_key_exists( $key, $this->body_params ) ) return $this->body_params[ $key ];
		if ( array_key_exists( $key, $this->params ) ) return $this->params[ $key ];
		return $this->url_params[ $key ] ?? null;
	}
	public function set_param( $key, $value ): void { $this->params[ (string) $key ] = $value; }
	public function set_url_params( $params ): void { $this->url_params = (array) $params; }
	public function get_url_params(): array { return $this->url_params; }
	public function set_body_params( $params ): void {
		$this->body_params = (array) $params;
		$this->json_params = $this->body_params;
	}
	public function get_body_params(): array { return $this->body_params; }
	public function set_json_params( $params ): void { $this->json_params = (array) $params; }
	public function get_json_params(): array { return $this->json_params; }
	public function set_file_params( $params ): void { $this->file_params = (array) $params; }
	public function get_file_params(): array { return $this->file_params; }
	public function offsetExists( mixed $offset ): bool {
		$key = (string) $offset;
		return array_key_exists( $key, $this->body_params ) || array_key_exists( $key, $this->params ) || array_key_exists( $key, $this->url_params );
	}
	public function offsetGet( mixed $offset ): mixed { return $this->get_param( $offset ); }
	public function offsetSet( mixed $offset, mixed $value ): void {
		if ( null === $offset ) throw new InvalidArgumentException( 'A request parameter name is required.' );
		$this->params[ (string) $offset ] = $value;
	}
	public function offsetUnset( mixed $offset ): void { unset( $this->params[ (string) $offset ] ); }
}

interface Lms_Upload_Library_Response {
	public function get_data();
	public function get_status(): int;
	public function is_error(): bool;
}

class WP_REST_Response implements Lms_Upload_Library_Response {
	private $data;
	private int $status;
	private ?WP_Error $error;

	public function __construct( $data = null, $status = 200, ?WP_Error $error = null ) {
		$this->data = $data;
		$this->status = (int) $status;
		$this->error = $error;
	}
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function is_error(): bool { return $this->status >= 400; }
	public function as_error(): WP_Error {
		return $this->error ?? new WP_Error(
			(string) ( is_array( $this->data ) ? ( $this->data['code'] ?? 'rest_error' ) : 'rest_error' ),
			(string) ( is_array( $this->data ) ? ( $this->data['message'] ?? 'REST request failed.' ) : 'REST request failed.' ),
			is_array( $this->data ) ? ( $this->data['data'] ?? [ 'status' => $this->status ] ) : [ 'status' => $this->status ]
		);
	}
}

final class Lms_Upload_Forbidden_Database {
	public function __call( string $method, array $arguments ): never {
		lms_upload_forbid_external_activity( 'database.' . $method, $arguments );
	}
}

final class IARF_LMS_Access_Policy {
	public static function can_manage( $course, $user_id ): bool {
		lms_upload_record( 'access.can_manage', [ 'course_id' => (int) ( $course->id ?? 0 ), 'user_id' => (int) $user_id ] );
		return (bool) $GLOBALS['lms_upload_harness']['can_manage'];
	}
}

final class Lms_Upload_Course_Service_Double {
	public function get_course_record( $course_id ) {
		lms_upload_record( 'course.get_course_record', [ 'course_id' => (int) $course_id ] );
		if ( ! $GLOBALS['lms_upload_harness']['course_exists'] ) return null;
		return (object) [ 'id' => (int) $course_id ];
	}
}

final class Lms_Upload_Localization_Service_Double {
	public function assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline, $expected_revision, $dub_mode ) {
		lms_upload_record( 'localization.assert_media_upload_context', [
			'course_id' => (int) $course_id,
			'entity_type' => $entity_type,
			'entity_id' => $entity_id,
			'role' => $role,
			'language' => $language,
			'timeline_group' => $timeline,
			'expected_revision' => $expected_revision,
			'dub_mode' => $dub_mode,
		] );
		$state =& $GLOBALS['lms_upload_harness']['localization'];
		$state['context_calls'][] = [
			'course_id' => (int) $course_id,
			'entity_type' => $entity_type,
			'entity_id' => $entity_id,
			'role' => $role,
			'language' => $language,
			'timeline_group' => $timeline,
			'expected_revision' => $expected_revision,
			'dub_mode' => $dub_mode,
		];
		if ( $state['context_error'] instanceof WP_Error ) return $state['context_error'];
		return $state['context'];
	}

	public function get_media_tracks( $course_id, $include_working = false ): array {
		lms_upload_record( 'localization.get_media_tracks', [ 'course_id' => (int) $course_id, 'include_working' => (bool) $include_working ] );
		return $GLOBALS['lms_upload_harness']['localization']['tracks'];
	}

	public function save_media_track( $course_id, $track_id, $params ) {
		$params = (array) $params;
		lms_upload_record( 'localization.save_media_track', [
			'course_id' => (int) $course_id,
			'track_id' => (int) $track_id,
			'params' => $params,
		] );
		$state =& $GLOBALS['lms_upload_harness']['localization'];
		$state['saves'][] = [ 'course_id' => (int) $course_id, 'track_id' => (int) $track_id, 'params' => $params ];
		if ( $state['save_error'] instanceof WP_Error ) return $state['save_error'];
		$saved_track = [
			'id' => (int) $track_id > 0 ? (int) $track_id : 301,
			'entity_type' => $params['entity_type'] ?? '',
			'entity_id' => (int) ( $params['entity_id'] ?? 0 ),
			'role' => $params['role'] ?? '',
			'language_code' => $params['language'] ?? '',
			'timeline_group' => $params['timeline_group'] ?? '',
			'label' => $params['label'] ?? '',
			'readiness_status' => $params['readiness_status'] ?? '',
			'is_default' => $params['is_default'] ?? false,
			'sources' => $params['sources'] ?? [],
		];
		return [ 'media_track' => $saved_track, 'content_revision' => 20 ];
	}
}

final class Lms_Upload_Subtitle_Service_Double {
	private IARF_LMS_Subtitle_Workspace_Service $parser;

	public function __construct() { $this->parser = new IARF_LMS_Subtitle_Workspace_Service(); }

	public function parse_subtitle_contents( $contents ) {
		lms_upload_record( 'subtitle.parse_subtitle_contents', [
			'input_sha256' => hash( 'sha256', (string) $contents ),
			'input_size' => strlen( (string) $contents ),
		] );
		$result = $this->parser->parse_subtitle_contents( $contents );
		$summary = is_wp_error( $result )
			? [ 'type' => 'WP_Error', 'code' => $result->get_error_code(), 'status' => ( $result->get_error_data()['status'] ?? null ) ]
			: [ 'type' => 'cues', 'count' => count( (array) $result ) ];
		lms_upload_record( 'subtitle.parse_result', $summary );
		return $result;
	}

	public function render_vtt( array $cues ) {
		lms_upload_record( 'subtitle.render_vtt', [ 'cue_count' => count( $cues ) ] );
		$result = $this->parser->render_vtt( $cues );
		lms_upload_record( 'subtitle.render_result', is_wp_error( $result )
			? [ 'type' => 'WP_Error', 'code' => $result->get_error_code(), 'status' => ( $result->get_error_data()['status'] ?? null ) ]
			: [ 'type' => 'vtt', 'size' => strlen( (string) $result ), 'sha256' => hash( 'sha256', (string) $result ) ]
		);
		return $result;
	}

	public function snapshot_version( array $version, $expected_hash = '' ) {
		$GLOBALS['lms_upload_harness']['snapshot_calls']++;
		lms_upload_record( 'subtitle.snapshot_version', [
			'library_version_id' => (int) ( $version['id'] ?? 0 ),
			'expected_hash' => (string) $expected_hash,
		] );
		$GLOBALS['lms_upload_harness']['unexpected_calls'][] = 'subtitle.snapshot_version is outside the 30 prescribed cases';
		throw new LogicException( 'Unexpected canonical subtitle snapshot call.' );
	}
}

function lms_upload_normalize( $value ) {
	if ( $value instanceof WP_Error ) {
		return [
			'type' => 'WP_Error',
			'code' => $value->get_error_code(),
			'message' => $value->get_error_message(),
			'data' => lms_upload_normalize( $value->get_error_data() ),
		];
	}
	if ( $value instanceof Lms_Upload_Library_Response ) {
		return [
			'type' => get_class( $value ),
			'data' => lms_upload_normalize( $value->get_data() ),
			'status' => $value->get_status(),
		];
	}
	if ( $value instanceof WP_REST_Request ) {
		return [
			'type' => 'WP_REST_Request',
			'method' => $value->get_method(),
			'route' => $value->get_route(),
			'body' => lms_upload_normalize( $value->get_body_params() ),
			'files' => lms_upload_normalize( $value->get_file_params() ),
		];
	}
	if ( $value instanceof Throwable ) {
		return [ 'type' => 'Throwable', 'class' => get_class( $value ), 'message' => $value->getMessage() ];
	}
	if ( is_array( $value ) ) {
		$normalized = [];
		foreach ( $value as $key => $item ) $normalized[ $key ] = lms_upload_normalize( $item );
		return $normalized;
	}
	if ( is_string( $value ) ) {
		$temp_path = $GLOBALS['lms_upload_harness']['temp_path'] ?? null;
		if ( is_string( $temp_path ) && '' !== $temp_path && $value === $temp_path ) return '<subtitle-temp>';
	}
	if ( is_object( $value ) ) return [ 'type' => get_class( $value ), 'properties' => lms_upload_normalize( get_object_vars( $value ) ) ];
	return $value;
}

function lms_upload_record( string $event, array $details = [] ): void {
	if ( ! isset( $GLOBALS['lms_upload_harness']['trace'] ) ) return;
	$GLOBALS['lms_upload_harness']['trace'][] = [ 'event' => $event ] + lms_upload_normalize( $details );
}

function lms_upload_forbid_external_activity( string $operation, array $arguments ): never {
	$activity = [ 'operation' => $operation, 'arguments' => lms_upload_normalize( $arguments ) ];
	$GLOBALS['lms_upload_harness']['external_activity'][] = $activity;
	lms_upload_record( 'forbidden.external_activity', $activity );
	throw new LogicException( 'Upload fixture forbids external activity: ' . $operation );
}

function get_current_user_id(): int {
	$user_id = (int) $GLOBALS['lms_upload_harness']['actor_id'];
	lms_upload_record( 'permission.get_current_user_id', [ 'user_id' => $user_id ] );
	return $user_id;
}

function current_user_can( $capability ): bool {
	$allowed = 'manage_options' === (string) $capability && (bool) $GLOBALS['lms_upload_harness']['manage_options'];
	lms_upload_record( 'permission.current_user_can', [ 'capability' => (string) $capability, 'allowed' => $allowed ] );
	return $allowed;
}

function get_option( $name, $default = false ) {
	$name = (string) $name;
	$value = array_key_exists( $name, $GLOBALS['lms_upload_harness']['options'] )
		? $GLOBALS['lms_upload_harness']['options'][ $name ]
		: $default;
	lms_upload_record( 'wordpress.get_option', [ 'name' => $name, 'value' => $value ] );
	return $value;
}

function absint( $value ): int { return abs( (int) $value ); }

function sanitize_key( $value ): string {
	$value = strtolower( (string) $value );
	$result = preg_replace( '/[^a-z0-9_\\-]/', '', $value );
	return false === $result ? '' : $result;
}

function sanitize_text_field( $value ): string {
	$value = strip_tags( (string) $value );
	$value = preg_replace( '/[\\r\\n\\t ]+/', ' ', $value );
	return trim( false === $value ? '' : $value );
}

function sanitize_file_name( $value ): string {
	$value = preg_replace( '/\\s+/', '-', trim( (string) $value ) );
	$result = preg_replace( '/[^A-Za-z0-9._\\-]/', '', false === $value ? '' : $value );
	return false === $result ? '' : $result;
}

function wp_kses_post( $value ): string { return (string) $value; }

function rest_sanitize_boolean( $value ): bool {
	if ( is_bool( $value ) ) return $value;
	if ( is_int( $value ) || is_float( $value ) ) return 0 !== (int) $value;
	return in_array( strtolower( trim( (string) $value ) ), [ '1', 'true', 'yes', 'on' ], true );
}

function rest_ensure_response( $response ) {
	if ( $response instanceof WP_REST_Response || is_wp_error( $response ) ) return $response;
	return new WP_REST_Response( $response, 200 );
}

function wp_tempnam( $filename = '' ) {
	$h =& $GLOBALS['lms_upload_harness'];
	lms_upload_record( 'subtitle.wp_tempnam', [ 'requested_name' => (string) $filename ] );
	if ( $h['temp_failure'] ) {
		lms_upload_record( 'subtitle.wp_tempnam_result', [ 'allocated' => false ] );
		return false;
	}
	$path = tempnam( $h['scratch_dir'], 'lms-subtitle-' );
	if ( false === $path ) {
		lms_upload_record( 'subtitle.wp_tempnam_result', [ 'allocated' => false ] );
		return false;
	}
	$resolved_parent = realpath( dirname( $path ) );
	if ( false === $resolved_parent || $resolved_parent !== $h['scratch_dir'] ) {
		$h['external_activity'][] = [ 'operation' => 'temporary file escaped owned scratch directory', 'arguments' => [ 'path' => $path ] ];
		lms_upload_record( 'forbidden.external_activity', [ 'operation' => 'temporary file escaped owned scratch directory' ] );
		unlink( $path );
		throw new LogicException( 'Subtitle temporary file escaped its owned scratch directory.' );
	}
	$h['temp_path'] = $path;
	lms_upload_record( 'subtitle.wp_tempnam_result', [ 'allocated' => true, 'path' => $path ] );
	return $path;
}

function rest_do_request( $request ) {
	$h =& $GLOBALS['lms_upload_harness'];
	if ( ! $request instanceof WP_REST_Request ) {
		$h['unexpected_calls'][] = 'rest_do_request received an unknown request object';
		throw new LogicException( 'Library dispatch received an unknown request object.' );
	}
	$path = $request->get_route();
	$allowed_paths = [
		'/free-library/v1/uploads/file',
		'/free-library/v1/uploads/gdrive-url',
		'/free-library/v1/uploads/gdrive-adopt',
		'/free-library/v1/uploads/process-gdrive-file',
		'/free-library/v1/uploads/youtube-url',
		'/free-library/v1/uploads/youtube-link',
		'/free-library/v1/uploads/provider-claim',
	];
	if ( 'POST' !== $request->get_method() || ! in_array( $path, $allowed_paths, true ) ) {
		$h['unexpected_calls'][] = 'unknown Library REST operation';
		throw new LogicException( 'Unknown Library REST operation: ' . $request->get_method() . ' ' . $path );
	}
	$body = $request->get_body_params();
	$files = $request->get_file_params();
	$dispatch = [ 'path' => $path, 'method' => $request->get_method(), 'body' => $body, 'files' => $files ];
	$h['dispatches'][] = $dispatch;
	$details = $dispatch;
	if ( isset( $files['file']['tmp_name'] ) && is_string( $h['temp_path'] ) && $files['file']['tmp_name'] === $h['temp_path'] ) {
		$tmp = $h['temp_path'];
		$bytes = is_file( $tmp ) ? file_get_contents( $tmp ) : false;
		$details['subtitle_temp'] = [
			'path' => $tmp,
			'exists_during_dispatch' => is_file( $tmp ),
			'size' => false === $bytes ? null : strlen( $bytes ),
			'sha256' => false === $bytes ? null : hash( 'sha256', $bytes ),
			'bytes_match_canonical_vtt' => false !== $bytes && $bytes === $h['expected_vtt'],
		];
	}
	lms_upload_record( 'library.dispatch', $details );
	if ( ! $h['library_response'] instanceof Lms_Upload_Library_Response ) {
		$h['unexpected_calls'][] = 'Library REST dispatch had no configured finite response';
		throw new LogicException( 'Library REST dispatch had no configured finite response.' );
	}
	return $h['library_response'];
}

function wp_remote_request( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.request', func_get_args() ); }
function wp_remote_get( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.get', func_get_args() ); }
function wp_remote_post( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.post', func_get_args() ); }
function wp_remote_head( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.head', func_get_args() ); }
function wp_safe_remote_request( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.safe_request', func_get_args() ); }
function wp_safe_remote_get( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.safe_get', func_get_args() ); }
function wp_safe_remote_post( $url, $args = [] ): never { lms_upload_forbid_external_activity( 'http.safe_post', func_get_args() ); }

$GLOBALS['wpdb'] = new Lms_Upload_Forbidden_Database();
require_once $subtitle_service_source;
require_once $library_upload_delegation_source;
require_once $controller_source;

function lms_upload_base_context( array $overrides = [] ): array {
	return array_replace( [
		'course_id' => 73,
		'entity_type' => 'syllabus',
		'entity_id' => 408,
		'role' => 'main',
		'dub_mode' => '',
		'language_code' => 'en',
		'timeline_group' => 'original',
		'expected_revision' => 19,
	], $overrides );
}

function lms_upload_request_params( array $overrides = [] ): array {
	return array_replace( [
		'id' => 73,
		'entity_type' => 'syllabus',
		'entity_id' => 408,
		'role' => 'main',
		'language' => 'en',
		'timeline_group' => 'original',
		'expected_revision' => 19,
	], $overrides );
}

function lms_upload_make_request( array $params, array $files = [], string $route = '/iarf-lms/v1/courses/73/media-uploads/file', ?array $json = null ): WP_REST_Request {
	$request = new WP_REST_Request( 'POST', $route, $params );
	$request->set_json_params( $json ?? [] );
	if ( $files ) $request->set_file_params( $files );
	return $request;
}

function lms_upload_file(): array {
	return [
		'file' => [
			'name' => 'lecture.mp4',
			'tmp_name' => '/fixture/upload-408.mp4',
			'type' => 'video/mp4',
			'size' => 1234,
			'error' => 0,
		],
	];
}

function lms_upload_version( int $id, string $role = 'main', string $language = 'en', string $timeline = 'original', string $readiness = 'ready', string $provider = 'local_file' ): array {
	return [
		'version_role' => $role,
		'language_code' => $language,
		'timeline_group' => $timeline,
		'readiness_status' => $readiness,
		'source_type' => $provider,
		'original_filename' => 'version-' . $id . '.mp4',
		'source_hash' => hash( 'sha256', 'library-version-' . $id ),
	];
}

function lms_upload_library_success( int $id, array $version_overrides = [], array $transport = [] ): WP_REST_Response {
	$version = array_replace( lms_upload_version( $id ), $version_overrides );
	return new WP_REST_Response( array_merge( [
		'library_version_id' => $id,
		'library_version' => $version,
		'source_hash' => $version['source_hash'] ?? '',
	], $transport ), 200 );
}

function lms_upload_case_context(): array {
	return lms_upload_base_context( [
		'course_id' => 73,
		'entity_type' => 'syllabus',
		'entity_id' => 408,
		'role' => 'main',
		'dub_mode' => '',
		'language_code' => 'en',
		'timeline_group' => 'original',
		'expected_revision' => 19,
	] );
}

function lms_upload_event_names( array $only = [] ): array {
	$names = array_column( $GLOBALS['lms_upload_harness']['trace'], 'event' );
	return $only ? array_values( array_filter( $names, static fn( $name ) => in_array( $name, $only, true ) ) ) : $names;
}

final class Lms_Upload_Case_Context {
	public array $checks = [];

	public function check( string $name, bool $passed, $actual = null ): void {
		$check = [ 'name' => $name, 'passed' => $passed ];
		if ( ! $passed ) $check['actual'] = lms_upload_normalize( $actual );
		$this->checks[] = $check;
	}
}

function lms_upload_expect_error( Lms_Upload_Case_Context $case, $result, string $code, int $status ): void {
	$case->check( 'callback returns expected WP_Error code', $result instanceof WP_Error && $result->get_error_code() === $code, $result );
	$case->check( 'callback returns expected WP_Error status', $result instanceof WP_Error && (int) ( $result->get_error_data()['status'] ?? 0 ) === $status, $result );
}

function lms_upload_expect_dispatch( Lms_Upload_Case_Context $case, array $expected ): void {
	$actual = $GLOBALS['lms_upload_harness']['dispatches'];
	$case->check( 'Library dispatch count and exact path, method, body, and files', 1 === count( $actual ) && [ $expected ] === lms_upload_normalize( $actual ), $actual );
}

function lms_upload_run_case( string $name, array $config, callable $action ): array {
	$base_options = [
		'iarf_lms_localization_migration_pending' => '0',
		'iarf_lms_db_version' => '1.11.1',
		'iarf_lms_localization_editor_enabled' => '1',
		'iarf_lms_localization_canary_course_ids' => [],
	];
	$localization = [
		'context' => lms_upload_base_context( $config['context'] ?? [] ),
		'context_error' => $config['context_error'] ?? null,
		'context_calls' => [],
		'tracks' => $config['tracks'] ?? [],
		'saves' => [],
		'save_error' => $config['save_error'] ?? null,
	];
	$GLOBALS['lms_upload_harness'] = [
		'trace' => [],
		'warnings' => [],
		'unexpected_calls' => [],
		'external_activity' => [],
		'dispatches' => [],
		'library_response' => $config['library_response'] ?? null,
		'localization' => $localization,
		'options' => array_replace( $base_options, $config['options'] ?? [] ),
		'actor_id' => $config['actor_id'] ?? 7,
		'manage_options' => $config['manage_options'] ?? false,
		'course_exists' => $config['course_exists'] ?? true,
		'can_manage' => $config['can_manage'] ?? true,
		'temp_failure' => $config['temp_failure'] ?? false,
		'scratch_dir' => $GLOBALS['lms_upload_scratch_dir'],
		'temp_path' => null,
		'expected_vtt' => $config['expected_vtt'] ?? null,
		'snapshot_calls' => 0,
	];
	$case = new Lms_Upload_Case_Context();
	$controller = ( new ReflectionClass( 'IARF_LMS_API_Controller' ) )->newInstanceWithoutConstructor();
	$course_service = new Lms_Upload_Course_Service_Double();
	$localization_service = ( $config['localization_available'] ?? true ) ? new Lms_Upload_Localization_Service_Double() : null;
	$subtitle_service = ( $config['subtitle_service_available'] ?? true ) ? new Lms_Upload_Subtitle_Service_Double() : null;
	foreach ( [
		'course_service' => $course_service,
		'localization_service' => $localization_service,
		'subtitle_workspace_service' => $subtitle_service,
	] as $property_name => $value ) {
		$property = new ReflectionProperty( 'IARF_LMS_API_Controller', $property_name );
		$property->setValue( $controller, $value );
	}

	$result = null;
	$thrown = null;
	try {
		$result = $action( $controller, $case );
	} catch ( Throwable $error ) {
		$thrown = $error;
	}
	$case->check( 'public callback completed without an uncaught exception', null === $thrown, $thrown );

	$temp_path = $GLOBALS['lms_upload_harness']['temp_path'];
	if ( is_string( $temp_path ) && '' !== $temp_path ) {
		$exists_after = is_file( $temp_path );
		lms_upload_record( 'subtitle.temp_cleanup', [
			'path' => $temp_path,
			'exists_after_return' => $exists_after,
			'cleanup_passed' => ! $exists_after,
		] );
		$case->check( 'subtitle temporary VTT was removed after callback return', ! $exists_after, [ 'path' => $temp_path, 'exists' => $exists_after ] );
	}
	$case->check( 'PHP warnings and notices absent', [] === $GLOBALS['lms_upload_harness']['warnings'], $GLOBALS['lms_upload_harness']['warnings'] );
	$case->check( 'unexpected fixture operations absent', [] === $GLOBALS['lms_upload_harness']['unexpected_calls'], $GLOBALS['lms_upload_harness']['unexpected_calls'] );
	$case->check( 'database, HTTP, and provider activity absent', [] === $GLOBALS['lms_upload_harness']['external_activity'], $GLOBALS['lms_upload_harness']['external_activity'] );
	$case->check( 'no canonical snapshot helper called by these prescribed cases', 0 === $GLOBALS['lms_upload_harness']['snapshot_calls'], $GLOBALS['lms_upload_harness']['trace'] );
	$events = lms_upload_event_names();
	$dispatch_position = array_search( 'library.dispatch', $events, true );
	$last_context_position = array_search( 'localization.assert_media_upload_context', array_reverse( $events, true ), true );
	if ( false !== $dispatch_position ) {
		$context_positions = array_keys( $events, 'localization.assert_media_upload_context', true );
		$last_context_position = $context_positions ? end( $context_positions ) : false;
		$case->check( 'Library dispatch follows context validation', false !== $last_context_position && $last_context_position < $dispatch_position, $events );
	}
	$save_position = array_search( 'localization.save_media_track', $events, true );
	if ( false !== $save_position ) {
		$case->check( 'track save follows Library dispatch', false !== $dispatch_position && $dispatch_position < $save_position, $events );
		$track_positions = array_keys( $events, 'localization.get_media_tracks', true );
		$last_track_position = $track_positions ? end( $track_positions ) : false;
		$case->check( 'track save follows a track read', false !== $last_track_position && $last_track_position < $save_position, $events );
	}
	$case->check( 'a missing Library dispatch cannot have a persisted save', false !== $dispatch_position || [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $events );

	$failed = count( array_filter( $case->checks, static fn( $check ) => ! $check['passed'] ) ) > 0;
	return [
		'name' => $name,
		'result' => [
			'status' => $failed ? 'failed' : 'passed',
			'actual' => lms_upload_normalize( null === $thrown ? $result : $thrown ),
			'checks' => $case->checks,
		],
		'trace' => lms_upload_normalize( $GLOBALS['lms_upload_harness']['trace'] ),
	];
}

function lms_upload_expected_save( array $overrides = [] ): array {
	return array_replace( [
		'entity_type' => 'syllabus',
		'entity_id' => 408,
		'role' => 'main',
		'dub_mode' => '',
		'language' => 'en',
		'timeline_group' => 'original',
		'label' => 'version-501.mp4',
		'readiness_status' => 'ready',
		'is_default' => true,
		'sort_order' => 0,
		'announce_on_publish' => true,
		'sources' => [
			[ 'library_version_id' => 501, 'readiness_status' => 'ready', 'is_default' => 1 ],
		],
		'expected_revision' => 19,
		'expected_selected_subtitle_hash' => '',
	], $overrides );
}

function lms_upload_expected_body( array $extra = [], array $context = [] ): array {
	$context = array_replace( lms_upload_case_context(), $context );
	return array_merge( $extra, [
		'lms_course_id' => (int) $context['course_id'],
		'lms_entity_type' => $context['entity_type'],
		'lms_entity_id' => (int) $context['entity_id'],
		'version_role' => $context['role'],
		'language_code' => $context['language_code'],
		'timeline_group' => $context['timeline_group'],
		'expected_revision' => (int) $context['expected_revision'],
	] );
}

function lms_upload_trace_order( Lms_Upload_Case_Context $case, array $expected, array $events = [] ): void {
	$actual = lms_upload_event_names( $events );
	$case->check( 'material collaborator and dispatch ordering', $expected === $actual, $actual );
}

$GLOBALS['lms_upload_scratch_dir'] = $scratch_path;
$cases = [];

// 01: binary upload persists a ready canonical source with the exact request.
$binary_version = array_replace( lms_upload_version( 501 ), [ 'original_filename' => 'lecture.mp4' ] );
$binary_response = new WP_REST_Response( [
	'library_version_id' => 501,
	'library_version' => $binary_version,
	'source_hash' => $binary_version['source_hash'],
], 200 );
$cases[] = lms_upload_run_case( '01 binary ready success exact canonical payload files and response', [
	'library_response' => $binary_response,
], static function ( $controller, $case ) use ( $binary_version ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request(
		lms_upload_request_params( [ 'storage_provider' => 's3' ] ),
		lms_upload_file()
	) );
	$expected_body = lms_upload_expected_body( [ 'visibility' => 'private', 'storage_provider' => 's3' ] );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/file',
		'method' => 'POST',
		'body' => $expected_body,
		'files' => lms_upload_file(),
	] );
	$expected_save = lms_upload_expected_save( [
		'label' => 'lecture.mp4',
		'sources' => [ [ 'library_version_id' => 501, 'readiness_status' => 'ready', 'is_default' => 1 ] ],
	] );
	$case->check( 'ready canonical source is saved with requested track identity and revision', [ $expected_save ] === array_column( $GLOBALS['lms_upload_harness']['localization']['saves'], 'params' ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	$case->check( 'callback returns canonical ready version and persisted track', is_array( $result ) && true === ( $result['success'] ?? false ) && 501 === ( $result['library_version_id'] ?? 0 ) && $binary_version === ( $result['library_version'] ?? null ) && $binary_version['source_hash'] === ( $result['source_hash'] ?? '' ) && 20 === ( $result['content_revision'] ?? 0 ) && ! empty( $result['media_track']['sources'][0]['is_default'] ?? false ), $result );
	lms_upload_trace_order( $case, [ 'localization.assert_media_upload_context', 'library.dispatch', 'localization.get_media_tracks', 'localization.save_media_track' ], [ 'localization.assert_media_upload_context', 'library.dispatch', 'localization.get_media_tracks', 'localization.save_media_track' ] );
	return $result;
} );

// 02: a missing multipart file stops before the Library request.
$cases[] = lms_upload_run_case( '02 binary missing file no dispatch', [], static function ( $controller, $case ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params() ) );
	lms_upload_expect_error( $case, $result, 'no_file', 400 );
	$case->check( 'course context is checked before missing-file rejection', 1 === count( $GLOBALS['lms_upload_harness']['localization']['context_calls'] ), lms_upload_event_names() );
	$case->check( 'no Library request, track read, or save', [] === $GLOBALS['lms_upload_harness']['dispatches'] && [] === $GLOBALS['lms_upload_harness']['localization']['saves'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	lms_upload_trace_order( $case, [ 'localization.assert_media_upload_context' ], [ 'localization.assert_media_upload_context' ] );
	return $result;
} );

// 03: subtitle binary uploads force private local storage despite request input.
$subtitle_context = lms_upload_base_context( [ 'role' => 'subtitle', 'language_code' => 'de' ] );
$subtitle_params = lms_upload_request_params( [ 'role' => 'subtitle', 'language' => 'de', 'storage_provider' => 'youtube' ] );
$subtitle_version = array_replace( lms_upload_version( 503, 'subtitle', 'de' ), [ 'original_filename' => 'subtitles.vtt' ] );
$cases[] = lms_upload_run_case( '03 subtitle binary forces local private provider', [
	'context' => $subtitle_context,
	'library_response' => new WP_REST_Response( [
		'library_version_id' => 503,
		'library_version' => $subtitle_version,
		'source_hash' => $subtitle_version['source_hash'],
	], 200 ),
], static function ( $controller, $case ) use ( $subtitle_params, $subtitle_context, $subtitle_version ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( $subtitle_params, lms_upload_file() ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/file',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [ 'visibility' => 'private', 'storage_provider' => 'local' ], $subtitle_context ),
		'files' => lms_upload_file(),
	] );
	$expected = lms_upload_expected_save( [
		'role' => 'subtitle',
		'language' => 'de',
		'label' => 'subtitles.vtt',
		'sources' => [ [ 'library_version_id' => 503, 'readiness_status' => 'ready', 'is_default' => 1 ] ],
	] );
	$case->check( 'subtitle is saved as a ready local typed source', [ $expected ] === array_column( $GLOBALS['lms_upload_harness']['localization']['saves'], 'params' ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	$case->check( 'callback returns success for the canonical subtitle version', is_array( $result ) && true === ( $result['success'] ?? false ) && 503 === ( $result['library_version_id'] ?? 0 ) && $subtitle_version === ( $result['library_version'] ?? null ), $result );
	return $result;
} );

// 04: absent localization facade yields 503 before permission or provider work.
$cases[] = lms_upload_run_case( '04 absent localization returns 503', [
	'localization_available' => false,
], static function ( $controller, $case ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	lms_upload_expect_error( $case, $result, 'lms_localization_unavailable', 503 );
	$case->check( 'no permission lookup, context assertion, dispatch, or save', [] === lms_upload_event_names( [ 'permission.get_current_user_id', 'localization.assert_media_upload_context', 'library.dispatch', 'localization.save_media_track' ] ), lms_upload_event_names() );
	return $result;
} );

// 05: course denial precedes localization context and Library dispatch.
$cases[] = lms_upload_run_case( '05 unauthorized course returns 403 before context and provider', [
	'can_manage' => false,
], static function ( $controller, $case ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	lms_upload_expect_error( $case, $result, 'forbidden', 403 );
	$case->check( 'private edit permission checks execute and deny the course', in_array( 'access.can_manage', lms_upload_event_names(), true ), lms_upload_event_names() );
	$case->check( 'denial occurs before localization assertion or Library dispatch', [] === lms_upload_event_names( [ 'localization.assert_media_upload_context', 'library.dispatch', 'localization.get_media_tracks', 'localization.save_media_track' ] ), lms_upload_event_names() );
	return $result;
} );

// 06: context WP_Error is returned as the identical object.
$context_error = new WP_Error( 'media_context_conflict', 'The course media identity changed.', [ 'status' => 409, 'revision' => 18 ] );
$cases[] = lms_upload_run_case( '06 localization context WP_Error passthrough', [
	'context_error' => $context_error,
], static function ( $controller, $case ) use ( $context_error ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	$case->check( 'same localization WP_Error object is returned', $result === $context_error, $result );
	$case->check( 'context error code, message, and data remain exact', $result instanceof WP_Error && 'media_context_conflict' === $result->get_error_code() && 'The course media identity changed.' === $result->get_error_message() && [ 'status' => 409, 'revision' => 18 ] === $result->get_error_data(), $result );
	$case->check( 'context error prevents Library dispatch and persistence', [] === $GLOBALS['lms_upload_harness']['dispatches'] && [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 07: Drive start sends exact staged metadata/hash and persists processing.
$drive_hash = strtoupper( hash( 'sha256', 'drive-start-407' ) );
$drive_start_version = array_replace( lms_upload_version( 707, 'main', 'en', 'original', 'processing', 'google_drive' ), [ 'original_filename' => 'lecture-final.mp4' ] );
$cases[] = lms_upload_run_case( '07 Drive start processing exact metadata hash and upload URL', [
	'library_response' => lms_upload_library_success( 707, $drive_start_version, [
		'upload_url' => 'https://library.invalid/uploads/drive-707',
		'gdrive_id' => 'drive-object-707',
		'expected_sha256' => strtolower( $drive_hash ),
	] ),
], static function ( $controller, $case ) use ( $drive_hash, $drive_start_version ) {
	$params = lms_upload_request_params( [
		'file_name' => 'lecture final.mp4',
		'file_type' => 'video/mp4',
		'file_size' => 4096,
		'expected_sha256' => '  ' . $drive_hash . '  ',
	] );
	$result = $controller->start_course_media_drive_upload( lms_upload_make_request( $params ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/gdrive-url',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [
			'file_name' => 'lecture-final.mp4',
			'file_type' => 'video/mp4',
			'file_size' => 4096,
			'expected_sha256' => strtolower( $drive_hash ),
		] ),
		'files' => [],
	] );
	$expected = lms_upload_expected_save( [
		'label' => 'lecture-final.mp4',
		'readiness_status' => 'processing',
		'sources' => [ [ 'library_version_id' => 707, 'readiness_status' => 'processing', 'is_default' => 1 ] ],
	] );
	$case->check( 'processing Drive source is saved before bytes are uploaded', [ $expected ] === array_column( $GLOBALS['lms_upload_harness']['localization']['saves'], 'params' ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	$case->check( 'Drive upload URL and staged identity are returned', is_array( $result ) && 'https://library.invalid/uploads/drive-707' === ( $result['upload_url'] ?? '' ) && 'drive-object-707' === ( $result['gdrive_id'] ?? '' ) && 707 === ( $result['library_version_id'] ?? 0 ) && $drive_start_version === ( $result['library_version'] ?? null ), $result );
	return $result;
} );

// 08: adopting an existing Drive file creates a canonical ready source.
$adopt_version = array_replace( lms_upload_version( 808, 'main', 'en', 'original', 'ready', 'google_drive' ), [ 'original_filename' => 'adopted.mp4' ] );
$cases[] = lms_upload_run_case( '08 existing Drive adoption success', [
	'library_response' => lms_upload_library_success( 808, $adopt_version, [ 'gdrive_id' => 'drive-existing-808' ] ),
], static function ( $controller, $case ) use ( $adopt_version ) {
	$result = $controller->adopt_course_media_drive_file( lms_upload_make_request( lms_upload_request_params( [ 'gdrive_id' => 'drive-existing-808' ] ) ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/gdrive-adopt',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [ 'gdrive_id' => 'drive-existing-808', 'visibility' => 'private' ] ),
		'files' => [],
	] );
	$case->check( 'adopted canonical ready version creates a default source', 1 === count( $GLOBALS['lms_upload_harness']['localization']['saves'] ) && 808 === ( $GLOBALS['lms_upload_harness']['localization']['saves'][0]['params']['sources'][0]['library_version_id'] ?? 0 ) && 1 === ( $GLOBALS['lms_upload_harness']['localization']['saves'][0]['params']['sources'][0]['is_default'] ?? 0 ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	$case->check( 'adoption returns canonical ready version', is_array( $result ) && true === ( $result['success'] ?? false ) && 808 === ( $result['library_version_id'] ?? 0 ) && $adopt_version === ( $result['library_version'] ?? null ), $result );
	return $result;
} );

// 09: subtitles cannot adopt an existing Drive file.
$cases[] = lms_upload_run_case( '09 subtitle Drive adoption is rejected', [
	'context' => lms_upload_base_context( [ 'role' => 'subtitle', 'language_code' => 'de' ] ),
], static function ( $controller, $case ) {
	$params = lms_upload_request_params( [ 'role' => 'subtitle', 'language' => 'de', 'gdrive_id' => 'drive-subtitle-9' ] );
	$result = $controller->adopt_course_media_drive_file( lms_upload_make_request( $params ) );
	lms_upload_expect_error( $case, $result, 'subtitle_drive_adopt_unsupported', 409 );
	$case->check( 'subtitle adoption rejection occurs before track reads and Library dispatch', [] === $GLOBALS['lms_upload_harness']['dispatches'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 10: absent Drive identity is rejected before the Library request.
$cases[] = lms_upload_run_case( '10 missing Drive id is rejected', [], static function ( $controller, $case ) {
	$result = $controller->adopt_course_media_drive_file( lms_upload_make_request( lms_upload_request_params() ) );
	lms_upload_expect_error( $case, $result, 'gdrive_id_required', 400 );
	$case->check( 'missing Drive id prevents Library dispatch and persistence', [] === $GLOBALS['lms_upload_harness']['dispatches'] && [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 11: Drive completion commits only its requested staged version.
$complete_version = array_replace( lms_upload_version( 1101, 'main', 'en', 'original', 'ready', 'google_drive' ), [ 'original_filename' => 'completed.mp4' ] );
$cases[] = lms_upload_run_case( '11 Drive complete exact staged version success', [
	'library_response' => lms_upload_library_success( 1101, $complete_version, [ 'gdrive_id' => 'drive-1101', 'staged_file_id' => 1101 ] ),
], static function ( $controller, $case ) use ( $complete_version ) {
	$params = lms_upload_request_params( [ 'gdrive_id' => 'drive-1101', 'library_version_id' => 1101 ] );
	$result = $controller->complete_course_media_drive_upload( lms_upload_make_request( $params ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/process-gdrive-file',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [
			'gdrive_id' => 'drive-1101',
			'staged_file_id' => 1101,
			'auto_select_cover' => false,
			'visibility' => 'private',
		] ),
		'files' => [],
	] );
	$case->check( 'exact staged Drive version is committed', count( $GLOBALS['lms_upload_harness']['localization']['saves'] ) === 1 && 1101 === ( $GLOBALS['lms_upload_harness']['localization']['saves'][0]['params']['sources'][0]['library_version_id'] ?? 0 ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	$case->check( 'Drive completion returns the exact canonical version', is_array( $result ) && true === ( $result['success'] ?? false ) && 1101 === ( $result['library_version_id'] ?? 0 ) && $complete_version === ( $result['library_version'] ?? null ), $result );
	return $result;
} );

// 12: a different returned Drive version is rejected before track save.
$cases[] = lms_upload_run_case( '12 Drive completion version mismatch has no save', [
	'library_response' => lms_upload_library_success( 1202, lms_upload_version( 1202 ) ),
], static function ( $controller, $case ) {
	$result = $controller->complete_course_media_drive_upload( lms_upload_make_request( lms_upload_request_params( [ 'gdrive_id' => 'drive-1201', 'library_version_id' => 1201 ] ) ) );
	lms_upload_expect_error( $case, $result, 'library_version_identity_changed', 409 );
	$case->check( 'staged request reaches Library but mismatch prevents track reads and saves', 1 === count( $GLOBALS['lms_upload_harness']['dispatches'] ) && [] === $GLOBALS['lms_upload_harness']['localization']['saves'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 13: YouTube start stages a processing version and returns its upload URL.
$youtube_start_version = array_replace( lms_upload_version( 1301, 'main', 'en', 'original', 'processing', 'youtube' ), [ 'original_filename' => 'Introduction' ] );
$cases[] = lms_upload_run_case( '13 YouTube start processing', [
	'library_response' => lms_upload_library_success( 1301, $youtube_start_version, [ 'upload_url' => 'https://library.invalid/youtube/1301', 'staged_file_id' => 1301 ] ),
], static function ( $controller, $case ) use ( $youtube_start_version ) {
	$result = $controller->start_course_media_youtube_upload( lms_upload_make_request( lms_upload_request_params( [
		'title' => 'Introduction',
		'description' => 'Course introduction',
		'privacy_status' => 'PUBLIC',
	] ) ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/youtube-url',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [
			'title' => 'Introduction',
			'description' => 'Course introduction',
			'privacy_status' => 'public',
			'language' => 'en',
		] ),
		'files' => [],
	] );
	$case->check( 'YouTube upload URL and processing version are returned', is_array( $result ) && 'https://library.invalid/youtube/1301' === ( $result['upload_url'] ?? '' ) && 1301 === ( $result['library_version_id'] ?? 0 ) && $youtube_start_version === ( $result['library_version'] ?? null ), $result );
	$case->check( 'pending YouTube source remains processing', 'processing' === ( $GLOBALS['lms_upload_harness']['localization']['saves'][0]['params']['readiness_status'] ?? '' ) && 'processing' === ( $GLOBALS['lms_upload_harness']['localization']['saves'][0]['params']['sources'][0]['readiness_status'] ?? '' ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	return $result;
} );

// 14: alternate-audio YouTube upload is rejected after context validation.
$cases[] = lms_upload_run_case( '14 alternate audio YouTube allocation is rejected', [
	'context' => lms_upload_base_context( [ 'role' => 'dub', 'dub_mode' => 'alternate_audio', 'language_code' => 'de' ] ),
], static function ( $controller, $case ) {
	$params = lms_upload_request_params( [ 'role' => 'dub', 'dub_mode' => 'alternate_audio', 'language' => 'de' ] );
	$result = $controller->start_course_media_youtube_upload( lms_upload_make_request( $params ) );
	lms_upload_expect_error( $case, $result, 'youtube_alternate_audio_upload_unsupported', 409 );
	$context_events = array_values( array_filter( $GLOBALS['lms_upload_harness']['trace'], static fn( $event ) => 'localization.assert_media_upload_context' === ( $event['event'] ?? '' ) ) );
	$case->check( 'alternate-audio mode reaches context policy with the exact role and mode', 1 === count( $context_events ) && 'dub' === ( $context_events[0]['role'] ?? '' ) && 'alternate_audio' === ( $context_events[0]['dub_mode'] ?? '' ), $context_events );
	$case->check( 'unsupported allocation does not dispatch or save', [] === $GLOBALS['lms_upload_harness']['dispatches'] && [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 15: linked ready YouTube becomes preferred without deleting older sources.
$old_sources = [
	[ 'library_version_id' => 1500, 'readiness_status' => 'ready', 'is_default' => 1 ],
	[ 'library_version_id' => 1499, 'readiness_status' => 'ready', 'is_default' => 0 ],
];
$existing_youtube_track = [
	'id' => 75,
	'entity_type' => 'syllabus',
	'entity_id' => 408,
	'role' => 'main',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'label' => 'Existing main recording',
	'readiness_status' => 'ready',
	'is_default' => 1,
	'sort_order' => 4,
	'announce_on_publish' => false,
	'sources' => $old_sources,
];
$youtube_link_version = array_replace( lms_upload_version( 1501, 'main', 'en', 'original', 'ready', 'youtube' ), [ 'original_filename' => 'linked-youtube.mp4' ] );
$cases[] = lms_upload_run_case( '15 ready YouTube link is preferred and preserves older sources unselected', [
	'tracks' => [ $existing_youtube_track ],
	'library_response' => lms_upload_library_success( 1501, $youtube_link_version ),
], static function ( $controller, $case ) use ( $youtube_link_version, $old_sources ) {
	$result = $controller->link_course_media_youtube( lms_upload_make_request( lms_upload_request_params( [
		'provider_ref' => 'youtube-ref-1501',
		'title' => 'Linked recording',
		'track_id' => 75,
	] ) ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/youtube-link',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [ 'provider_ref' => 'youtube-ref-1501', 'title' => 'Linked recording' ] ),
		'files' => [],
	] );
	$expected_sources = [
		[ 'library_version_id' => 1500, 'readiness_status' => 'ready', 'is_default' => 0 ],
		[ 'library_version_id' => 1499, 'readiness_status' => 'ready', 'is_default' => 0 ],
		[ 'library_version_id' => 1501, 'readiness_status' => 'ready', 'is_default' => 1 ],
	];
	$saves = $GLOBALS['lms_upload_harness']['localization']['saves'];
	$case->check( 'existing source identities remain present and unselected beside the preferred YouTube source', 1 === count( $saves ) && 75 === $saves[0]['track_id'] && $expected_sources === ( $saves[0]['params']['sources'] ?? null ), $saves );
	$case->check( 'existing track metadata remains stable while ready state is saved', 1 === count( $saves ) && 'Existing main recording' === ( $saves[0]['params']['label'] ?? '' ) && false === ( $saves[0]['params']['announce_on_publish'] ?? null ) && 4 === ( $saves[0]['params']['sort_order'] ?? 0 ) && true === ( $saves[0]['params']['is_default'] ?? false ), $saves );
	$case->check( 'link returns the canonical YouTube version', is_array( $result ) && true === ( $result['success'] ?? false ) && 1501 === ( $result['library_version_id'] ?? 0 ) && $youtube_link_version === ( $result['library_version'] ?? null ), $result );
	$case->check( 'older default identity was present before linking', 2 === count( $old_sources ), $old_sources );
	return $result;
} );

// 16: YouTube claim commits its exact requested canonical version.
$claim_version = array_replace( lms_upload_version( 1601, 'main', 'en', 'original', 'ready', 'youtube' ), [ 'original_filename' => 'claim.mp4' ] );
$cases[] = lms_upload_run_case( '16 YouTube claim exact version success', [
	'library_response' => lms_upload_library_success( 1601, $claim_version ),
], static function ( $controller, $case ) use ( $claim_version ) {
	$result = $controller->claim_course_media_youtube_upload( lms_upload_make_request( lms_upload_request_params( [
		'library_version_id' => 1601,
		'provider_ref' => 'youtube-ref-1601',
	] ) ) );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/provider-claim',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [
			'provider' => 'youtube',
			'library_version_id' => 1601,
			'provider_ref' => 'youtube-ref-1601',
		] ),
		'files' => [],
	] );
	$case->check( 'claimed version is the one saved to the LMS source', 1 === count( $GLOBALS['lms_upload_harness']['localization']['saves'] ) && 1601 === ( $GLOBALS['lms_upload_harness']['localization']['saves'][0]['params']['sources'][0]['library_version_id'] ?? 0 ), $GLOBALS['lms_upload_harness']['localization']['saves'] );
	$case->check( 'claim returns canonical ready version', is_array( $result ) && true === ( $result['success'] ?? false ) && 1601 === ( $result['library_version_id'] ?? 0 ) && $claim_version === ( $result['library_version'] ?? null ), $result );
	return $result;
} );

// 17: a mismatched claimed version is rejected before any track read or save.
$cases[] = lms_upload_run_case( '17 YouTube claim version mismatch has no save', [
	'library_response' => lms_upload_library_success( 1702, lms_upload_version( 1702 ) ),
], static function ( $controller, $case ) {
	$result = $controller->claim_course_media_youtube_upload( lms_upload_make_request( lms_upload_request_params( [
		'library_version_id' => 1701,
		'provider_ref' => 'youtube-ref-1701',
	] ) ) );
	lms_upload_expect_error( $case, $result, 'library_version_identity_changed', 409 );
	$case->check( 'claim mismatch dispatches its claim but prevents track read and save', 1 === count( $GLOBALS['lms_upload_harness']['dispatches'] ) && [] === $GLOBALS['lms_upload_harness']['localization']['saves'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 20: response as_error() is passed through as its exact WP_Error.
$library_error = new WP_Error( 'library_upload_conflict', 'The Library rejected the typed upload.', [ 'status' => 409, 'library_request' => 'lib-20' ] );
$cases[] = lms_upload_run_case( '20 Library error through as_error passthrough', [
	'library_response' => new WP_REST_Response( [ 'error' => 'sentinel' ], 409, $library_error ),
], static function ( $controller, $case ) use ( $library_error ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	$case->check( 'response as_error returns the same WP_Error object', $result === $library_error, $result );
	$case->check( 'Library error code, message, and data remain unchanged', $result instanceof WP_Error && 'library_upload_conflict' === $result->get_error_code() && 'The Library rejected the typed upload.' === $result->get_error_message() && [ 'status' => 409, 'library_request' => 'lib-20' ] === $result->get_error_data(), $result );
	$case->check( 'Library error stops before track read or save', [] === $GLOBALS['lms_upload_harness']['localization']['saves'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 22: the facade rejects success responses missing canonical version data.
$cases[] = lms_upload_run_case( '22 missing canonical Library version returns 502', [
	'library_response' => new WP_REST_Response( [ 'library_version_id' => 2201, 'upload_url' => 'https://library.invalid/missing-version' ], 200 ),
], static function ( $controller, $case ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	lms_upload_expect_error( $case, $result, 'canonical_library_version_required', 502 );
	$case->check( 'invalid Library success is dispatched but never read or saved as a track', 1 === count( $GLOBALS['lms_upload_harness']['dispatches'] ) && [] === $GLOBALS['lms_upload_harness']['localization']['saves'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 23: a canonical version with the wrong typed identity is rejected before save.
$wrong_identity_version = lms_upload_version( 2301, 'dub', 'en', 'original', 'ready', 'local_file' );
$cases[] = lms_upload_run_case( '23 returned canonical role mismatch returns 409 without save', [
	'library_response' => lms_upload_library_success( 2301, $wrong_identity_version ),
], static function ( $controller, $case ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	lms_upload_expect_error( $case, $result, 'canonical_library_version_mismatch', 409 );
	$case->check( 'canonical identity mismatch prevents track read and save', [] === $GLOBALS['lms_upload_harness']['localization']['saves'] && ! in_array( 'localization.get_media_tracks', lms_upload_event_names(), true ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 24: an explicit track ID that belongs to another identity returns 409.
$wrong_track = [
	'id' => 2401,
	'entity_type' => 'syllabus',
	'entity_id' => 999,
	'role' => 'main',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'sources' => [],
];
$cases[] = lms_upload_run_case( '24 explicit track id with wrong identity returns 409 without save', [
	'tracks' => [ $wrong_track ],
	'library_response' => lms_upload_library_success( 2402 ),
], static function ( $controller, $case ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params( [ 'track_id' => 2401 ] ), lms_upload_file() ) );
	lms_upload_expect_error( $case, $result, 'media_track_identity_mismatch', 409 );
	$case->check( 'Library dispatch precedes identity lookup and no track save follows mismatch', 1 === count( $GLOBALS['lms_upload_harness']['dispatches'] ) && 1 === count( lms_upload_event_names( [ 'localization.get_media_tracks' ] ) ) && [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 25: save_media_track WP_Error is returned unchanged after Library success.
$save_error = new WP_Error( 'media_track_revision_conflict', 'The course changed before the track could be saved.', [ 'status' => 409, 'expected_revision' => 19 ] );
$cases[] = lms_upload_run_case( '25 save_media_track WP_Error passthrough', [
	'library_response' => lms_upload_library_success( 2501 ),
	'save_error' => $save_error,
], static function ( $controller, $case ) use ( $save_error ) {
	$result = $controller->upload_course_media_file( lms_upload_make_request( lms_upload_request_params(), lms_upload_file() ) );
	$case->check( 'same save_media_track WP_Error object is returned', $result === $save_error, $result );
	$case->check( 'save conflict code message and revision data remain exact', $result instanceof WP_Error && 'media_track_revision_conflict' === $result->get_error_code() && 'The course changed before the track could be saved.' === $result->get_error_message() && [ 'status' => 409, 'expected_revision' => 19 ] === $result->get_error_data(), $result );
	$case->check( 'Library dispatch and one save attempt occur with no later save', 1 === count( $GLOBALS['lms_upload_harness']['dispatches'] ) && 1 === count( $GLOBALS['lms_upload_harness']['localization']['saves'] ), $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

$canonical_vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nHallo.\n";
$subtitle_import_params = [
	'id' => 73,
	'entity_type' => 'syllabus',
	'entity_id' => 408,
	'language' => 'de',
];
$subtitle_import_json = [
	'subtitle_text' => "WEBVTT\n\n00:00:01.000 --> 00:00:02.500\nHallo.\n",
	'timeline_group' => 'original',
	'expected_revision' => 19,
	'announce_on_publish' => 'false',
];
$subtitle_import_context = lms_upload_base_context( [ 'role' => 'subtitle', 'language_code' => 'de' ] );
$subtitle_import_version = array_replace( lms_upload_version( 2601, 'subtitle', 'de', 'original', 'ready', 'local_file' ), [ 'original_filename' => 'subtitles-de.vtt' ] );

// 26: actual subtitle parser/render, context, staging, Library, commit, cleanup.
$cases[] = lms_upload_run_case( '26 subtitle text import success parses renders stages dispatches commits and cleans up', [
	'context' => $subtitle_import_context,
	'library_response' => lms_upload_library_success( 2601, $subtitle_import_version ),
	'expected_vtt' => $canonical_vtt,
], static function ( $controller, $case ) use ( $subtitle_import_params, $subtitle_import_json, $subtitle_import_context, $subtitle_import_version, $canonical_vtt ) {
	$request = lms_upload_make_request( $subtitle_import_params, [], '/iarf-lms/v1/courses/73/media-uploads/subtitle-text', $subtitle_import_json );
	$result = $controller->import_subtitle_text( $request );
	lms_upload_expect_dispatch( $case, [
		'path' => '/free-library/v1/uploads/file',
		'method' => 'POST',
		'body' => lms_upload_expected_body( [ 'visibility' => 'private', 'storage_provider' => 'local' ], $subtitle_import_context ),
		'files' => [ 'file' => [
			'name' => 'subtitles-de.vtt',
			'tmp_name' => '<subtitle-temp>',
			'type' => 'text/vtt',
			'size' => strlen( $canonical_vtt ),
			'error' => UPLOAD_ERR_OK,
		] ],
	] );
	$dispatch_events = array_values( array_filter( $GLOBALS['lms_upload_harness']['trace'], static fn( $event ) => 'library.dispatch' === ( $event['event'] ?? '' ) ) );
	$temp = $dispatch_events[0]['subtitle_temp'] ?? [];
	$case->check( 'temporary VTT bytes match actual parser and renderer output', true === ( $temp['bytes_match_canonical_vtt'] ?? false ) && strlen( $canonical_vtt ) === ( $temp['size'] ?? 0 ) && hash( 'sha256', $canonical_vtt ) === ( $temp['sha256'] ?? '' ) && true === ( $temp['exists_during_dispatch'] ?? false ), $temp );
	$case->check( 'actual parser and renderer each ran once before localization context and dispatch', 1 === count( lms_upload_event_names( [ 'subtitle.parse_subtitle_contents' ] ) ) && 1 === count( lms_upload_event_names( [ 'subtitle.render_vtt' ] ) ) && array_search( 'subtitle.render_result', lms_upload_event_names(), true ) < array_search( 'localization.assert_media_upload_context', lms_upload_event_names(), true ), lms_upload_event_names() );
	$case->check( 'import checks for an existing track before allocating its temporary file', array_search( 'localization.get_media_tracks', lms_upload_event_names(), true ) < array_search( 'subtitle.wp_tempnam', lms_upload_event_names(), true ), lms_upload_event_names() );
	$saves = $GLOBALS['lms_upload_harness']['localization']['saves'];
	$case->check( 'canonical subtitle source is committed with import revision and announce flag', 1 === count( $saves ) && 'subtitle' === ( $saves[0]['params']['role'] ?? '' ) && 'de' === ( $saves[0]['params']['language'] ?? '' ) && 19 === ( $saves[0]['params']['expected_revision'] ?? 0 ) && false === ( $saves[0]['params']['announce_on_publish'] ?? null ) && 2601 === ( $saves[0]['params']['sources'][0]['library_version_id'] ?? 0 ), $saves );
	$case->check( 'import returns the canonical successful result', $result instanceof WP_REST_Response && is_array( $result->get_data() ) && true === ( $result->get_data()['success'] ?? false ) && 2601 === ( $result->get_data()['library_version_id'] ?? 0 ) && $subtitle_import_version === ( $result->get_data()['library_version'] ?? null ), $result );
	return $result;
} );

// 27: an existing subtitle identity is rejected before temporary staging.
$existing_subtitle_track = [
	'id' => 2701,
	'entity_type' => 'syllabus',
	'entity_id' => 408,
	'role' => 'subtitle',
	'language_code' => 'de',
	'timeline_group' => 'original',
	'sources' => [ [ 'library_version_id' => 2702, 'readiness_status' => 'ready', 'is_default' => 1 ] ],
];
$cases[] = lms_upload_run_case( '27 existing subtitle import rejects before temporary staging and provider', [
	'context' => $subtitle_import_context,
	'tracks' => [ $existing_subtitle_track ],
], static function ( $controller, $case ) use ( $subtitle_import_params, $subtitle_import_json ) {
	$result = $controller->import_subtitle_text( lms_upload_make_request( $subtitle_import_params, [], '/iarf-lms/v1/courses/73/media-uploads/subtitle-text', $subtitle_import_json ) );
	lms_upload_expect_error( $case, $result, 'subtitle_bootstrap_track_exists', 409 );
	$case->check( 'valid text is parsed and rendered before existing identity check', in_array( 'subtitle.parse_subtitle_contents', lms_upload_event_names(), true ) && in_array( 'subtitle.render_vtt', lms_upload_event_names(), true ) && 1 === count( lms_upload_event_names( [ 'localization.get_media_tracks' ] ) ), lms_upload_event_names() );
	$case->check( 'existing track rejects before wp_tempnam, Library dispatch, or save', ! in_array( 'subtitle.wp_tempnam', lms_upload_event_names(), true ) && [] === $GLOBALS['lms_upload_harness']['dispatches'] && [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// 28: feature gate wins before parser, permission, or provider work.
$cases[] = lms_upload_run_case( '28 subtitle import feature disabled before parsing and provider', [
	'options' => [ 'iarf_lms_localization_editor_enabled' => '0' ],
], static function ( $controller, $case ) use ( $subtitle_import_params ) {
	$invalid_json = [ 'subtitle_text' => "WEBVTT\n\nnot timing\nplain text\n" ];
	$result = $controller->import_subtitle_text( lms_upload_make_request( $subtitle_import_params, [], '/iarf-lms/v1/courses/73/media-uploads/subtitle-text', $invalid_json ) );
	lms_upload_expect_error( $case, $result, 'lms_feature_disabled', 503 );
	$case->check( 'feature gate stops before parse, permission, context, temp, or provider', [] === lms_upload_event_names( [ 'subtitle.parse_subtitle_contents', 'subtitle.render_vtt', 'permission.get_current_user_id', 'localization.assert_media_upload_context', 'subtitle.wp_tempnam', 'library.dispatch' ] ), lms_upload_event_names() );
	return $result;
} );

// 29: the actual subtitle parser error precedes context and file staging.
$cases[] = lms_upload_run_case( '29 subtitle parse error precedes temporary staging and provider', [], static function ( $controller, $case ) use ( $subtitle_import_params ) {
	$invalid_json = [ 'subtitle_text' => "WEBVTT\n\nnot timing\nplain text\n" ];
	$result = $controller->import_subtitle_text( lms_upload_make_request( $subtitle_import_params, [], '/iarf-lms/v1/courses/73/media-uploads/subtitle-text', $invalid_json ) );
	lms_upload_expect_error( $case, $result, 'subtitle_timing_invalid', 422 );
	$case->check( 'parser failure returns before renderer, localization context, temporary file, and Library', in_array( 'subtitle.parse_subtitle_contents', lms_upload_event_names(), true ) && ! in_array( 'subtitle.render_vtt', lms_upload_event_names(), true ) && ! in_array( 'localization.assert_media_upload_context', lms_upload_event_names(), true ) && ! in_array( 'subtitle.wp_tempnam', lms_upload_event_names(), true ) && [] === $GLOBALS['lms_upload_harness']['dispatches'], lms_upload_event_names() );
	return $result;
} );

// 30: allocation failure returns its explicit error before Library dispatch.
$cases[] = lms_upload_run_case( '30 subtitle temporary allocation failure precedes provider', [
	'temp_failure' => true,
	'expected_vtt' => $canonical_vtt,
], static function ( $controller, $case ) use ( $subtitle_import_params, $subtitle_import_json ) {
	$result = $controller->import_subtitle_text( lms_upload_make_request( $subtitle_import_params, [], '/iarf-lms/v1/courses/73/media-uploads/subtitle-text', $subtitle_import_json ) );
	lms_upload_expect_error( $case, $result, 'subtitle_import_file_write_failed', 500 );
	$case->check( 'valid subtitle is parsed and rendered before allocation failure', in_array( 'subtitle.parse_subtitle_contents', lms_upload_event_names(), true ) && in_array( 'subtitle.render_vtt', lms_upload_event_names(), true ), lms_upload_event_names() );
	$case->check( 'allocation failure is observed and stops before Library dispatch or save', in_array( 'subtitle.wp_tempnam', lms_upload_event_names(), true ) && [] === $GLOBALS['lms_upload_harness']['dispatches'] && [] === $GLOBALS['lms_upload_harness']['localization']['saves'], $GLOBALS['lms_upload_harness']['trace'] );
	return $result;
} );

// Course document declarations remain intact across both proxy boundaries.
foreach ( array( 'start_course_media_drive_upload', 'complete_course_media_drive_upload' ) as $method ) {
	$document_version = array_replace( lms_upload_version( 3001, 'main', 'en', 'original', 'ready', 'google_drive' ), array( 'original_filename' => 'reading.pdf' ) );
	$cases[] = lms_upload_run_case( 'document declaration forwarded by ' . $method, array(
		'context' => lms_upload_base_context( array( 'entity_type' => 'attachment' ) ),
		'library_response' => lms_upload_library_success( 3001, $document_version ),
	), static function ( $controller, $case ) use ( $method ) {
		$declaration = array( 'resource_upload_id' => str_repeat( 'a', 64 ), 'expected_sha256' => str_repeat( 'b', 64 ), 'file_size' => 39 );
		$params = lms_upload_request_params( array_merge( $declaration, array( 'entity_type' => 'attachment', 'file_name' => 'reading.pdf', 'file_type' => 'application/pdf', 'library_version_id' => 3001, 'gdrive_id' => 'synthetic-document' ) ) );
		$result = $controller->$method( lms_upload_make_request( $params ) );
		$dispatch = $GLOBALS['lms_upload_harness']['dispatches'][0] ?? array();
		$actual_declaration = array_intersect_key( $dispatch['body'] ?? array(), $declaration );
		$expected_declaration = $declaration;
		ksort( $actual_declaration );
		ksort( $expected_declaration );
		$case->check( 'exact declaration survives proxy without extra client authority', $expected_declaration === $actual_declaration, $dispatch );
		$case->check( 'valid declaration reaches canonical Library', 1 === count( $GLOBALS['lms_upload_harness']['dispatches'] ), $result );
		return $result;
	} );
}
foreach ( array(
	array( 'resource_upload_id', 'malformed', 'resource_upload_identity_invalid' ),
	array( 'expected_sha256', str_repeat( 'B', 64 ), 'resource_upload_digest_invalid' ),
	array( 'file_size', 104857601, 'resource_upload_size_invalid' ),
) as $invalid ) {
	$cases[] = lms_upload_run_case( 'document declaration rejects ' . $invalid[0], array(
		'context' => lms_upload_base_context( array( 'entity_type' => 'attachment' ) ),
	), static function ( $controller, $case ) use ( $invalid ) {
		$params = lms_upload_request_params( array( 'entity_type' => 'attachment', $invalid[0] => $invalid[1], 'file_name' => 'reading.pdf', 'file_type' => 'application/pdf' ) );
		$result = $controller->start_course_media_drive_upload( lms_upload_make_request( $params ) );
		lms_upload_expect_error( $case, $result, $invalid[2], 400 );
		$case->check( 'invalid declaration has no provider dispatch or track write', array() === $GLOBALS['lms_upload_harness']['dispatches'] && array() === $GLOBALS['lms_upload_harness']['localization']['saves'], $result );
		return $result;
	} );
}

$expected_case_count = 32;
$passed_cases = count( array_filter( $cases, static fn( $case ) => 'passed' === ( $case['result']['status'] ?? '' ) ) );
$failed_cases = count( $cases ) - $passed_cases;
$included_backend_sources = [];
foreach ( get_included_files() as $included_file ) {
	$resolved = realpath( $included_file );
	if ( false === $resolved || ! str_starts_with( $resolved, $plugin_root . DIRECTORY_SEPARATOR ) ) continue;
	$included_backend_sources[] = [ 'path' => $resolved, 'sha256' => hash_file( 'sha256', $resolved ) ];
}
usort( $included_backend_sources, static fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) );
$scratch_entries = array_values( array_filter( scandir( $scratch_path ), static fn( $entry ) => '.' !== $entry && '..' !== $entry ) );
$scratch_empty_after_cases = [] === $scratch_entries;
$owned_scratch_directory_removed = null;
if ( null !== $created_owned_scratch_path && $scratch_empty_after_cases ) {
	$owned_scratch_directory_removed = rmdir( $created_owned_scratch_path );
}
$fixture_path = realpath( __FILE__ );
$report = [
	'expected_case_count' => $expected_case_count,
	'actual_case_count' => count( $cases ),
	'summary' => [
		'passed' => $passed_cases,
		'failed' => $failed_cases,
		'scratch_empty_after_cases' => $scratch_empty_after_cases,
		'owned_scratch_directory_removed' => $owned_scratch_directory_removed,
	],
	'scratch' => [
		'empty_after_cases' => $scratch_empty_after_cases,
		'remaining_entries' => $scratch_empty_after_cases ? [] : $scratch_entries,
		'owned_temporary_directory_removed' => $owned_scratch_directory_removed,
	],
	'sources' => [
		'controller' => [ 'path' => $controller_source, 'sha256' => hash_file( 'sha256', $controller_source ) ],
		'included_backend_sources' => $included_backend_sources,
		'fixture' => [ 'path' => $fixture_path, 'sha256' => hash_file( 'sha256', $fixture_path ) ],
	],
	'cases' => $cases,
];
$json_report = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
if ( false === $json_report ) {
	fwrite( STDERR, "Unable to encode upload characterization report.\n" );
	exit( 2 );
}
if ( null !== $report_path && false === file_put_contents( $report_path, $json_report . "\n" ) ) {
	fwrite( STDERR, "Unable to write upload characterization report.\n" );
	exit( 2 );
}

if ( count( $cases ) !== $expected_case_count || 0 !== $failed_cases || ! $scratch_empty_after_cases || ( null !== $owned_scratch_directory_removed && ! $owned_scratch_directory_removed ) ) {
	fwrite( STDERR, 'LMS upload behavior characterization failed: ' . $passed_cases . '/' . $expected_case_count . " cases passed.\n" );
	if ( ! $scratch_empty_after_cases || ( null !== $owned_scratch_directory_removed && ! $owned_scratch_directory_removed ) ) {
		fwrite( STDERR, 'Owned scratch directory requires inspection: ' . ( $created_owned_scratch_path ?? $scratch_path ) . "\n" );
	}
	foreach ( $cases as $case ) {
		if ( 'passed' === ( $case['result']['status'] ?? '' ) ) continue;
		fwrite( STDERR, $case['name'] . "\n" );
		foreach ( $case['result']['checks'] as $check ) {
			if ( ! $check['passed'] ) fwrite( STDERR, '  - ' . $check['name'] . "\n" );
		}
	}
	fwrite( STDOUT, $json_report . "\n" );
	exit( 1 );
}

fwrite( STDOUT, 'LMS upload controller behavior characterization passed: ' . $passed_cases . '/' . $expected_case_count . " cases.\n" );
exit( 0 );
