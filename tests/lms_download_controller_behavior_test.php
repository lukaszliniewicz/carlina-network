<?php

declare(strict_types=1);

/**
 * Deterministic public-callback characterization for LMS download delegation.
 * No WordPress bootstrap, database, network, provider, or browser is used.
 */

$options = [
	'controller_source' => dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
	'report' => null,
];
foreach ( array_slice( $argv, 1 ) as $argument ) {
	if ( str_starts_with( $argument, '--controller-source=' ) ) {
		$options['controller_source'] = substr( $argument, strlen( '--controller-source=' ) );
	} elseif ( str_starts_with( $argument, '--report=' ) ) {
		$options['report'] = substr( $argument, strlen( '--report=' ) );
	} else {
		fwrite( STDERR, "Unknown option: {$argument}\n" );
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

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( $controller_source ) . DIRECTORY_SEPARATOR );

$GLOBALS['lms_download_harness'] = [
	'trace' => [],
	'warnings' => [],
	'unexpected_calls' => [],
	'external_activity' => [],
	'constructor_counts' => [],
	'server_calls' => 0,
	'permission_calls' => 0,
	'resolver_calls' => [],
	'resolver_targets' => [],
	'routes' => [],
	'current_user_id' => 7,
];

set_error_handler( static function( int $severity, string $message, string $file, int $line ): bool {
	if ( ! ( error_reporting() & $severity ) ) return false;
	$warning = [ 'severity' => $severity, 'message' => $message, 'file' => $file, 'line' => $line ];
	$GLOBALS['lms_download_harness']['warnings'][] = $warning;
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

final class WP_REST_Response {
	private $data;
	private int $status;
	private array $headers = [];

	public function __construct( $data = null, $status = 200 ) {
		$this->data = $data;
		$this->status = (int) $status;
	}

	public function header( $key, $value ): void { $this->headers[(string) $key] = $value; }
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function get_headers(): array { return $this->headers; }
}

final class WP_REST_Server {
	public const READABLE = 'GET';
}

function lms_download_normalize( $value ) {
	if ( $value instanceof WP_Error ) {
		return [
			'type' => 'WP_Error',
			'code' => $value->get_error_code(),
			'message' => $value->get_error_message(),
			'data' => lms_download_normalize( $value->get_error_data() ),
		];
	}
	if ( $value instanceof WP_REST_Response ) {
		return [
			'type' => 'WP_REST_Response',
			'data' => lms_download_normalize( $value->get_data() ),
			'status' => $value->get_status(),
			'headers' => lms_download_normalize( $value->get_headers() ),
		];
	}
	if ( $value instanceof WP_REST_Request ) {
		return [
			'type' => 'WP_REST_Request',
			'method' => $value->get_method(),
			'route' => $value->get_route(),
			'url_params' => lms_download_normalize( $value->get_url_params() ),
			'query_params' => lms_download_normalize( $value->get_query_params() ),
		];
	}
	if ( $value instanceof Throwable ) {
		return [ 'type' => 'Throwable', 'class' => get_class( $value ), 'message' => $value->getMessage() ];
	}
	if ( is_array( $value ) ) {
		$normalized = [];
		foreach ( $value as $key => $item ) $normalized[$key] = lms_download_normalize( $item );
		return $normalized;
	}
	if ( is_object( $value ) ) return [ 'type' => get_class( $value ), 'properties' => lms_download_normalize( get_object_vars( $value ) ) ];
	return $value;
}

function lms_download_record( string $event, array $details = [] ): void {
	$GLOBALS['lms_download_harness']['trace'][] = [ 'event' => $event ] + lms_download_normalize( $details );
}

function lms_download_forbid_external_activity( string $operation, array $arguments ): never {
	$activity = [ 'operation' => $operation, 'arguments' => lms_download_normalize( $arguments ) ];
	$GLOBALS['lms_download_harness']['external_activity'][] = $activity;
	lms_download_record( 'forbidden.external_activity', $activity );
	throw new LogicException( 'Download controller attempted forbidden activity: ' . $operation );
}

final class Lms_Download_Forbidden_Database {
	public function __call( string $method, array $arguments ): never {
		lms_download_forbid_external_activity( 'database.' . $method, $arguments );
	}
}

$GLOBALS['wpdb'] = new Lms_Download_Forbidden_Database();

function wp_remote_request( $url, $args = [] ): never {
	lms_download_forbid_external_activity( 'http.request', func_get_args() );
}

function wp_remote_get( $url, $args = [] ): never {
	lms_download_forbid_external_activity( 'http.get', func_get_args() );
}

function wp_remote_post( $url, $args = [] ): never {
	lms_download_forbid_external_activity( 'http.post', func_get_args() );
}

function get_current_user_id(): int {
	$user_id = (int) $GLOBALS['lms_download_harness']['current_user_id'];
	lms_download_record( 'wordpress.current_user', [ 'user_id' => $user_id ] );
	return $user_id;
}

function sanitize_key( $value ): string {
	$value = strtolower( (string) $value );
	$sanitized = preg_replace( '/[^a-z0-9_\-]/', '', $value );
	$result = false === $sanitized ? '' : $sanitized;
	lms_download_record( 'wordpress.sanitize_key', [ 'input' => (string) $value, 'result' => $result ] );
	return $result;
}

function esc_url_raw( $value ): string {
	$result = 'escaped:' . trim( (string) $value );
	lms_download_record( 'wordpress.esc_url_raw', [ 'input' => (string) $value, 'result' => $result ] );
	return $result;
}

final class WP_REST_Request implements ArrayAccess {
	private string $method;
	private string $route;
	private array $params;
	private array $url_params = [];
	private array $query_params = [];

	public function __construct( $method = 'GET', $route = '', array $params = [] ) {
		$this->method = strtoupper( (string) $method );
		$this->route = (string) $route;
		$this->params = $params;
		lms_download_record( 'request.construct', [ 'method' => $this->method, 'route' => $this->route ] );
	}

	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_param( $key ) {
		$key = (string) $key;
		if ( array_key_exists( $key, $this->params ) ) return $this->params[$key];
		if ( array_key_exists( $key, $this->url_params ) ) return $this->url_params[$key];
		return $this->query_params[$key] ?? null;
	}
	public function set_url_params( $params ): void {
		$this->url_params = (array) $params;
		lms_download_record( 'request.set_url_params', [ 'params' => $this->url_params ] );
	}
	public function get_url_params(): array { return $this->url_params; }
	public function set_query_params( $params ): void {
		$this->query_params = (array) $params;
		lms_download_record( 'request.set_query_params', [ 'params' => $this->query_params ] );
	}
	public function get_query_params(): array { return $this->query_params; }
	public function offsetExists( mixed $offset ): bool {
		$key = (string) $offset;
		return array_key_exists( $key, $this->params ) || array_key_exists( $key, $this->url_params ) || array_key_exists( $key, $this->query_params );
	}
	public function offsetGet( mixed $offset ): mixed { return $this->get_param( $offset ); }
	public function offsetSet( mixed $offset, mixed $value ): void {
		if ( null === $offset ) throw new InvalidArgumentException( 'A request parameter name is required.' );
		$this->params[(string) $offset] = $value;
	}
	public function offsetUnset( mixed $offset ): void { unset( $this->params[(string) $offset] ); }
}

/** Source request double that deliberately has ArrayAccess/get_param but no get_method. */
final class Lms_Download_Request_Without_Method implements ArrayAccess {
	private array $params;
	public function __construct( array $params ) { $this->params = $params; }
	public function get_param( $key ) { return $this->params[(string) $key] ?? null; }
	public function offsetExists( mixed $offset ): bool { return array_key_exists( (string) $offset, $this->params ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[(string) $offset] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void {
		if ( null === $offset ) throw new InvalidArgumentException( 'A request parameter name is required.' );
		$this->params[(string) $offset] = $value;
	}
	public function offsetUnset( mixed $offset ): void { unset( $this->params[(string) $offset] ); }
}

final class Lms_Download_Fake_Rest_Server {
	public function get_routes(): array {
		$routes = $GLOBALS['lms_download_harness']['routes'];
		lms_download_record( 'server.get_routes', [ 'ordered_route_patterns' => array_keys( $routes ) ] );
		return $routes;
	}
}

function rest_get_server(): Lms_Download_Fake_Rest_Server {
	$GLOBALS['lms_download_harness']['server_calls']++;
	lms_download_record( 'wordpress.rest_get_server' );
	return new Lms_Download_Fake_Rest_Server();
}

abstract class Lms_Download_Inert_Service {
	public function __construct() {
		$class = get_class( $this );
		$GLOBALS['lms_download_harness']['constructor_counts'][$class] = ( $GLOBALS['lms_download_harness']['constructor_counts'][$class] ?? 0 ) + 1;
		lms_download_record( 'service.construct', [ 'class' => $class ] );
	}
	public function __call( string $method, array $arguments ) {
		$call = [ 'class' => get_class( $this ), 'method' => $method, 'arguments' => lms_download_normalize( $arguments ) ];
		$GLOBALS['lms_download_harness']['unexpected_calls'][] = $call;
		lms_download_record( 'unexpected.collaborator_call', $call );
		throw new BadMethodCallException( 'Unexpected inert service call: ' . get_class( $this ) . '::' . $method );
	}
}

final class IARF_Course_Service extends Lms_Download_Inert_Service {
	public function get_attachment_download_target( $course_id, $attachment_id, $actor_id, $selectors ) {
		return $this->resolve_target( 'attachment', func_get_args() );
	}
	public function get_syllabus_download_target( $course_id, $syllabus_id, $kind, $actor_id, $view ) {
		return $this->resolve_target( 'syllabus', func_get_args() );
	}
	private function resolve_target( string $kind, array $arguments ) {
		$harness =& $GLOBALS['lms_download_harness'];
		$harness['resolver_calls'][] = [ 'kind' => $kind, 'arguments' => lms_download_normalize( $arguments ) ];
		if ( ! array_key_exists( 0, $harness['resolver_targets'] ) ) {
			$harness['unexpected_calls'][] = [ 'class' => self::class, 'method' => 'unexpected resolver queue exhaustion' ];
			throw new UnderflowException( 'No target result remains in the resolver fixture.' );
		}
		$result = array_shift( $harness['resolver_targets'] );
		lms_download_record( 'target.resolver', [ 'kind' => $kind, 'arguments' => $arguments, 'result' => $result ] );
		return $result;
	}
}

final class IARF_LMS_Enrollment_Service extends Lms_Download_Inert_Service {}
final class IARF_LMS_Zoom_Service extends Lms_Download_Inert_Service {}
final class IARF_LMS_Library_Sync_Service extends Lms_Download_Inert_Service {}
final class IARF_LMS_Contributor_Service extends Lms_Download_Inert_Service {}

require_once $controller_source;

$GLOBALS['lms_download_bootstrap_warnings'] = $GLOBALS['lms_download_harness']['warnings'];
$controller_directory = dirname( $controller_source );
$source_files = [
	'controller' => $controller_source,
	'resource_reader_service' => $controller_directory . '/../services/class-resource-reader-service.php',
	'document_resource_resolver' => $controller_directory . '/../services/class-document-resource-resolver.php',
	'syllabus_controller' => $controller_directory . '/class-syllabus-controller.php',
];
foreach ( $source_files as $source_name => $source_path ) {
	if ( ! is_file( $source_path ) ) {
		fwrite( STDERR, "Required controller source dependency is missing: {$source_name}\n" );
		exit( 2 );
	}
}

final class Lms_Download_Case_Context {
	public array $checks = [];
	public $result = null;
	public function check( string $name, bool $passed ): void { $this->checks[] = [ 'name' => $name, 'passed' => $passed ]; }
	public function result( $value ): void { $this->result = lms_download_normalize( $value ); }
}

function lms_download_find_trace( string $event ): array {
	return array_values( array_filter( $GLOBALS['lms_download_harness']['trace'], static function( $entry ) use ( $event ) {
		return ( $entry['event'] ?? null ) === $event;
	} ) );
}

function lms_download_make_handler( string $label, $methods, $behavior, bool $with_permission_callback = true ): array {
	$handler = [ 'methods' => $methods ];
	if ( 'missing' !== $behavior ) {
		$handler['callback'] = static function( $request ) use ( $label, $behavior ) {
			lms_download_record( 'transport.enter', [ 'handler' => $label, 'request' => $request ] );
			try {
				$result = is_callable( $behavior ) ? $behavior( $request ) : $behavior;
			} catch ( Throwable $exception ) {
				lms_download_record( 'transport.throw', [ 'handler' => $label, 'exception' => $exception ] );
				throw $exception;
			}
			lms_download_record( 'transport.return', [ 'handler' => $label, 'result' => $result ] );
			return $result;
		};
	}
	if ( $with_permission_callback ) {
		// A false sentinel proves this transport path never re-runs child policy.
		$handler['permission_callback'] = static function() use ( $label ) {
			$GLOBALS['lms_download_harness']['permission_calls']++;
			lms_download_record( 'permission_callback.invoke', [ 'handler' => $label ] );
			return false;
		};
	}
	return $handler;
}

function lms_download_run_case( string $name, array $targets, array $routes, callable $action, int $expected_resolver_calls = 1 ): array {
	$GLOBALS['lms_download_harness'] = [
		'trace' => [], 'warnings' => $GLOBALS['lms_download_bootstrap_warnings'], 'unexpected_calls' => [], 'external_activity' => [],
		'constructor_counts' => [], 'server_calls' => 0, 'permission_calls' => 0,
		'resolver_calls' => [], 'resolver_targets' => $targets, 'routes' => $routes, 'current_user_id' => 7,
	];
	$context = new Lms_Download_Case_Context();
	$warning_start = count( $GLOBALS['lms_download_harness']['warnings'] );
	try {
		$controller = new IARF_LMS_API_Controller();
		$action( $controller, $context );
	} catch ( Throwable $exception ) {
		$context->check( 'case action completed without an uncaught exception', false );
		$context->result( $exception );
	}
	$harness =& $GLOBALS['lms_download_harness'];
	$context->check( 'unexpected collaborator calls absent', [] === $harness['unexpected_calls'] );
	$context->check( 'PHP warnings and notices absent', 0 === $warning_start && count( $harness['warnings'] ) === $warning_start );
	$context->check( 'SQL, HTTP, and provider activity absent', [] === $harness['external_activity'] );
	$context->check( 'handler permission callbacks were never executed', 0 === $harness['permission_calls'] );
	$expected_constructors = [
		'IARF_Course_Service' => 1,
		'IARF_LMS_Enrollment_Service' => 1,
		'IARF_LMS_Zoom_Service' => 1,
		'IARF_LMS_Library_Sync_Service' => 1,
		'IARF_LMS_Contributor_Service' => 1,
	];
	$context->check( 'actual controller constructor creates only the required inert services once', $expected_constructors === $harness['constructor_counts'] );
	$context->check( 'resolver call count matches case contract', $expected_resolver_calls === count( $harness['resolver_calls'] ) );
	$failed = count( array_filter( $context->checks, static fn( $check ) => ! $check['passed'] ) ) > 0;
	return [
		'name' => $name,
		'status' => $failed ? 'failed' : 'passed',
		'checks' => $context->checks,
		'result' => $context->result,
		'trace' => $harness['trace'],
		'warnings' => $harness['warnings'],
	];
}

function lms_download_source_request( string $method = 'GET', array $params = [] ): WP_REST_Request {
	return new WP_REST_Request( $method, '/source/request', $params );
}

function lms_download_response_error( $result, string $code, string $message, int $status ): bool {
	return $result instanceof WP_Error
		&& $result->get_error_code() === $code
		&& $result->get_error_message() === $message
		&& is_array( $result->get_error_data() )
		&& ( $result->get_error_data()['status'] ?? null ) === $status;
}

$cases = [];

$denied_attachment = new WP_Error( 'attachment_denied', 'Attachment access denied.', [ 'status' => 403, 'reason' => 'parent-course-policy' ] );
$cases[] = lms_download_run_case( '01 attachment target error is returned unchanged', [ $denied_attachment ], [], static function( $controller, $context ) use ( $denied_attachment ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => '31', 'attachment_id' => '88' ] ) );
	$context->result( $result );
	$context->check( 'same WP_Error object is returned', $result === $denied_attachment );
	$context->check( 'error code message and data survive', $result instanceof WP_Error && $result->get_error_code() === 'attachment_denied' && $result->get_error_message() === 'Attachment access denied.' && $result->get_error_data() === [ 'status' => 403, 'reason' => 'parent-course-policy' ] );
	$context->check( 'denial stops before route lookup and callback', 0 === $GLOBALS['lms_download_harness']['server_calls'] && [] === lms_download_find_trace( 'transport.enter' ) );
} );

$denied_syllabus = new WP_Error( 'syllabus_denied', 'Syllabus file access denied.', [ 'status' => 404, 'reason' => 'parent-course-policy' ] );
$cases[] = lms_download_run_case( '02 syllabus target error is returned unchanged', [ $denied_syllabus ], [], static function( $controller, $context ) use ( $denied_syllabus ) {
	$result = $controller->download_syllabus_file( lms_download_source_request( 'GET', [ 'id' => '31', 'syllabus_id' => '12', 'kind' => 'media' ] ) );
	$context->result( $result );
	$context->check( 'same WP_Error object is returned', $result === $denied_syllabus );
	$context->check( 'error code message and data survive', $result instanceof WP_Error && $result->get_error_code() === 'syllabus_denied' && $result->get_error_message() === 'Syllabus file access denied.' && $result->get_error_data() === [ 'status' => 404, 'reason' => 'parent-course-policy' ] );
	$context->check( 'denial stops before route lookup and callback', 0 === $GLOBALS['lms_download_harness']['server_calls'] && [] === lms_download_find_trace( 'transport.enter' ) );
} );

$url_target = [ 'url' => 'https://files.example.test/attachment.pdf?key=value' ];
$cases[] = lms_download_run_case( '03 attachment URL target returns a 302 location through esc_url_raw', [ $url_target ], [], static function( $controller, $context ) use ( $url_target ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'redirect response data status and headers match', $result instanceof WP_REST_Response && null === $result->get_data() && 302 === $result->get_status() && [ 'Location' => 'escaped:' . $url_target['url'] ] === $result->get_headers() );
	$context->check( 'URL passed through esc_url_raw exactly once', [ [ 'event' => 'wordpress.esc_url_raw', 'input' => $url_target['url'], 'result' => 'escaped:' . $url_target['url'] ] ] === lms_download_find_trace( 'wordpress.esc_url_raw' ) );
	$context->check( 'URL delivery avoids route lookup and callback', 0 === $GLOBALS['lms_download_harness']['server_calls'] && [] === lms_download_find_trace( 'transport.enter' ) );
} );

$url_and_route_target = [ 'url' => 'https://files.example.test/priority.pdf', 'route' => '/free-library/v1/items/31/download' ];
$cases[] = lms_download_run_case( '04 attachment URL takes precedence when a route is also present', [ $url_and_route_target ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'must-not-run', [ 'GET' => true ], 'wrong' ) ] ], static function( $controller, $context ) use ( $url_and_route_target ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'redirect wins over route target', $result instanceof WP_REST_Response && 302 === $result->get_status() && [ 'Location' => 'escaped:' . $url_and_route_target['url'] ] === $result->get_headers() );
	$context->check( 'route server and registered callbacks are untouched', 0 === $GLOBALS['lms_download_harness']['server_calls'] && [] === lms_download_find_trace( 'transport.enter' ) );
} );

$cases[] = lms_download_run_case( '05 empty target returns download service unavailable', [ [] ], [], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'service unavailable error is preserved', lms_download_response_error( $result, 'download_unavailable', 'The download service is unavailable.', 503 ) );
	$context->check( 'empty target stops before route lookup', 0 === $GLOBALS['lms_download_harness']['server_calls'] );
} );

$cases[] = lms_download_run_case( '06 target without a URL or route returns the same service unavailable error', [ [ 'not_a_url' => 'fixture-value' ] ], [], static function( $controller, $context ) {
	$result = $controller->download_syllabus_file( lms_download_source_request( 'GET', [ 'id' => 31, 'syllabus_id' => 12, 'kind' => 'media' ] ) );
	$context->result( $result );
	$context->check( 'same service unavailable code message and status', lms_download_response_error( $result, 'download_unavailable', 'The download service is unavailable.', 503 ) );
	$context->check( 'route server is not queried without a route', 0 === $GLOBALS['lms_download_harness']['server_calls'] );
} );

$route_result = new WP_REST_Response( [ 'transport' => 'attachment' ], 206 );
$cases[] = lms_download_run_case( '07 attachment selectors are forwarded with their distinct conversions', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'approved-attachment', [ 'GET' => true ], $route_result ) ] ], static function( $controller, $context ) use ( $route_result ) {
	$request = lms_download_source_request( 'GET', [ 'id' => '0031tail', 'attachment_id' => '0088', 'resource_item_id' => '0651x', 'language' => 'fr-CA', 'lang' => 'de-DE', 'view' => 'manager-preview' ] );
	$result = $controller->download_attachment( $request );
	$context->result( $result );
	$expected = [ 31, 88, 7, [ 'resource_item_id' => 651, 'language' => 'fr-CA', 'course_requested_language' => 'de-DE', 'view' => 'manager-preview' ] ];
	$context->check( 'one attachment resolver receives cast IDs actor and every selector', 1 === count( $GLOBALS['lms_download_harness']['resolver_calls'] ) && 'attachment' === $GLOBALS['lms_download_harness']['resolver_calls'][0]['kind'] && $expected === $GLOBALS['lms_download_harness']['resolver_calls'][0]['arguments'] );
	$context->check( 'approved target delegates and returns transport result unchanged', $result === $route_result );
} );

$cases[] = lms_download_run_case( '08 absent attachment selectors default to zero and empty strings', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'default-attachment', [ 'GET' => true ], 'ok' ) ] ], static function( $controller, $context ) {
	$request = lms_download_source_request( 'GET', [ 'id' => '31', 'attachment_id' => '88' ] );
	$result = $controller->download_attachment( $request );
	$context->result( $result );
	$expected = [ 31, 88, 7, [ 'resource_item_id' => 0, 'language' => '', 'course_requested_language' => '', 'view' => '' ] ];
	$context->check( 'optional attachment selector defaults are forwarded', 1 === count( $GLOBALS['lms_download_harness']['resolver_calls'] ) && $expected === $GLOBALS['lms_download_harness']['resolver_calls'][0]['arguments'] );
} );

$cases[] = lms_download_run_case( '09 syllabus IDs kind actor and view are forwarded after normalization', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'approved-syllabus', [ 'GET' => true ], 'ok' ) ] ], static function( $controller, $context ) {
	$request = lms_download_source_request( 'GET', [ 'id' => '0031x', 'syllabus_id' => '0012x', 'kind' => 'MeD!iA', 'view' => 'draft-review' ] );
	$result = $controller->download_syllabus_file( $request );
	$context->result( $result );
	$expected = [ 31, 12, 'media', 7, 'draft-review' ];
	$context->check( 'syllabus resolver gets cast IDs sanitized kind actor and view', 1 === count( $GLOBALS['lms_download_harness']['resolver_calls'] ) && 'syllabus' === $GLOBALS['lms_download_harness']['resolver_calls'][0]['kind'] && $expected === $GLOBALS['lms_download_harness']['resolver_calls'][0]['arguments'] );
} );

$cases[] = lms_download_run_case( '10 absent syllabus view defaults to an empty string', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'default-syllabus', [ 'GET' => true ], 'ok' ) ] ], static function( $controller, $context ) {
	$request = lms_download_source_request( 'GET', [ 'id' => '31', 'syllabus_id' => '12', 'kind' => 'appendix' ] );
	$result = $controller->download_syllabus_file( $request );
	$context->result( $result );
	$expected = [ 31, 12, 'appendix', 7, '' ];
	$context->check( 'syllabus resolver receives empty view default', 1 === count( $GLOBALS['lms_download_harness']['resolver_calls'] ) && $expected === $GLOBALS['lms_download_harness']['resolver_calls'][0]['arguments'] );
} );

$named_capture_path = '/free-library/v1/items/31/revision-a/download';
$cases[] = lms_download_run_case( '11 GET transport receives named URL captures and drops numeric captures', [ [ 'route' => $named_capture_path ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/([^/]+)/download' => [ lms_download_make_handler( 'named-captures', [ 'GET' => true ], static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) use ( $named_capture_path ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'child request preserves GET method and requested path', $result instanceof WP_REST_Request && 'GET' === $result->get_method() && $named_capture_path === $result->get_route() );
	$context->check( 'only named regular-expression captures become URL parameters', $result instanceof WP_REST_Request && [ 'item_id' => '31' ] === $result->get_url_params() );
} );

$cases[] = lms_download_run_case( '12 HEAD is preserved by the child transport request', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'head-transport', [ 'HEAD' => true ], static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'HEAD', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'child transport method remains HEAD', $result instanceof WP_REST_Request && 'HEAD' === $result->get_method() );
} );

$cases[] = lms_download_run_case( '13 unsupported POST source method falls back to GET', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'get-fallback', [ 'GET' => true ], static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'POST', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'child transport method falls back to GET', $result instanceof WP_REST_Request && 'GET' === $result->get_method() );
} );

$cases[] = lms_download_run_case( '14 source request without get_method falls back to GET', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'missing-method-fallback', [ 'GET' => true ], static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) {
	$request = new Lms_Download_Request_Without_Method( [ 'id' => '31', 'attachment_id' => '88', 'view' => 'public' ] );
	$result = $controller->download_attachment( $request );
	$context->result( $result );
	$context->check( 'source still supports ArrayAccess and get_param without get_method', $request['id'] === '31' && $request->get_param( 'view' ) === 'public' && ! method_exists( $request, 'get_method' ) );
	$context->check( 'child transport method defaults to GET', $result instanceof WP_REST_Request && 'GET' === $result->get_method() );
} );

$cases[] = lms_download_run_case( '15 unmatched route returns library service unavailable', [ [ 'route' => '/free-library/v1/items/31/absent' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'must-not-run', [ 'GET' => true ], 'unused' ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'unmatched route returns library unavailable error', lms_download_response_error( $result, 'download_unavailable', 'The library download service is unavailable.', 503 ) );
	$context->check( 'unmatched route has no transport callback', [] === lms_download_find_trace( 'transport.enter' ) );
} );

$cases[] = lms_download_run_case( '16 matching handler that disallows GET returns library unavailable', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'post-only', [ 'POST' => true ], 'unused' ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'disallowed method returns library unavailable error', lms_download_response_error( $result, 'download_unavailable', 'The library download service is unavailable.', 503 ) );
	$context->check( 'method mismatch suppresses callback', [] === lms_download_find_trace( 'transport.enter' ) );
} );

$noncallable_handler = [ 'methods' => [ 'GET' => true ], 'callback' => 'missing_lms_download_callback' ];
$cases[] = lms_download_run_case( '17 matching handler with non-callable callback returns library unavailable', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ $noncallable_handler ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'non-callable callback returns library unavailable error', lms_download_response_error( $result, 'download_unavailable', 'The library download service is unavailable.', 503 ) );
	$context->check( 'non-callable handler invokes no transport or permission callback', [] === lms_download_find_trace( 'transport.enter' ) && [] === lms_download_find_trace( 'permission_callback.invoke' ) );
} );

$cases[] = lms_download_run_case( '18 first matching handler without callback is skipped for the next valid handler', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ [ 'methods' => [ 'GET' => true ] ], lms_download_make_handler( 'second-handler', [ 'GET' => true ], 'second-wins' ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$entries = lms_download_find_trace( 'transport.enter' );
	$context->check( 'next valid handler result is used', 'second-wins' === $result );
	$context->check( 'only the second callback runs', 1 === count( $entries ) && 'second-handler' === ( $entries[0]['handler'] ?? null ) );
} );

$cases[] = lms_download_run_case( '19 later matching route is used when first route has no eligible handler', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [
	'/free-library/v1/items/(?P<item_id>[0-9]+)/(?P<name>download)' => [ lms_download_make_handler( 'first-route-post-only', [ 'POST' => true ], 'unused' ) ],
	'/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'second-route', [ 'GET' => true ], 'second-route-wins' ) ],
], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$entries = lms_download_find_trace( 'transport.enter' );
	$context->check( 'first route is evaluated before the second route', [ '/free-library/v1/items/(?P<item_id>[0-9]+)/(?P<name>download)', '/free-library/v1/items/(?P<item_id>[0-9]+)/download' ] === ( lms_download_find_trace( 'server.get_routes' )[0]['ordered_route_patterns'] ?? null ) );
	$context->check( 'second matching route supplies the transport', 'second-route-wins' === $result && 1 === count( $entries ) && 'second-route' === ( $entries[0]['handler'] ?? null ) );
} );

$cases[] = lms_download_run_case( '20 WordPress READABLE string permits GET transport', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'readable-get', WP_REST_Server::READABLE, 'readable-get-result' ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'GET is accepted with the exact WordPress READABLE string', 'GET' === WP_REST_Server::READABLE && 'readable-get-result' === $result );
} );

$cases[] = lms_download_run_case( '21 WordPress READABLE string permits HEAD transport', [ [ 'route' => '/free-library/v1/items/31/download' ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'readable-head', WP_REST_Server::READABLE, static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) {
	$result = $controller->download_attachment( lms_download_source_request( 'HEAD', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'HEAD is accepted with READABLE and remains HEAD in transport', $result instanceof WP_REST_Request && 'HEAD' === $result->get_method() );
} );

$query = [ 'lang' => 'sv-SE', 'filters' => [ 'type' => 'document', 'ids' => [ 4, 9 ] ], 'cursor' => 'opaque-token' ];
$cases[] = lms_download_run_case( '22 nonempty query array is transferred exactly with named URL captures', [ [ 'route' => '/free-library/v1/items/31/revision-b/download', 'query' => $query ] ], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/([^/]+)/download' => [ lms_download_make_handler( 'query-transfer', [ 'GET' => true ], static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) use ( $query ) {
	$result = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$context->result( $result );
	$context->check( 'nonempty query params are copied without changes', $result instanceof WP_REST_Request && $query === $result->get_query_params() );
	$context->check( 'query target retains only named path capture', $result instanceof WP_REST_Request && [ 'item_id' => '31' ] === $result->get_url_params() );
	$set_calls = lms_download_find_trace( 'request.set_query_params' );
	$context->check( 'query setter receives exact array once', 1 === count( $set_calls ) && $query === ( $set_calls[0]['params'] ?? null ) );
} );

$query_cases = [
	[ 'route' => '/free-library/v1/items/31/download', 'query' => 'not-an-array' ],
	[ 'route' => '/free-library/v1/items/31/download', 'query' => [] ],
];
$cases[] = lms_download_run_case( '23 nonarray and empty target queries are ignored across two public calls', $query_cases, [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'query-ignored', [ 'GET' => true ], static function( $request ) { return $request; } ) ] ], static function( $controller, $context ) {
	$first = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$second = $controller->download_syllabus_file( lms_download_source_request( 'GET', [ 'id' => 31, 'syllabus_id' => 12, 'kind' => 'media' ] ) );
	$context->result( [ 'nonarray_target_query' => $first, 'empty_target_query' => $second ] );
	$entries = lms_download_find_trace( 'transport.enter' );
	$context->check( 'both public calls return child requests with empty query params', 2 === count( $entries ) && $first instanceof WP_REST_Request && [] === $first->get_query_params() && $second instanceof WP_REST_Request && [] === $second->get_query_params() );
	$context->check( 'neither target query invokes the child query setter', [] === lms_download_find_trace( 'request.set_query_params' ) );
	$resolver_trace = lms_download_find_trace( 'target.resolver' );
	$expected_targets = [
		[ 'route' => '/free-library/v1/items/31/download', 'query' => 'not-an-array' ],
		[ 'route' => '/free-library/v1/items/31/download', 'query' => [] ],
	];
	$context->check( 'ordered trace keeps both distinct resolver targets and transport requests', 2 === count( $GLOBALS['lms_download_harness']['resolver_calls'] ) && $expected_targets === array_column( $resolver_trace, 'result' ) && [ 'query-ignored', 'query-ignored' ] === array_column( $entries, 'handler' ) && 2 === count( $entries ) );
}, 2 );

$transport_error = new WP_Error( 'transport_error', 'Transport result remains unchanged.', [ 'status' => 424, 'source' => 'library' ] );
$transport_exception = new RuntimeException( 'Transport threw this exact exception.' );
$transport_sequence = [ [ 'payload' => 'transport-value' ], $transport_error, $transport_exception ];
$sequence_index = 0;
$cases[] = lms_download_run_case( '24 transport values errors and the exact thrown exception propagate across three calls', [
	[ 'route' => '/free-library/v1/items/31/download' ],
	[ 'route' => '/free-library/v1/items/31/download' ],
	[ 'route' => '/free-library/v1/items/31/download' ],
], [ '/free-library/v1/items/(?P<item_id>[0-9]+)/download' => [ lms_download_make_handler( 'sequence-transport', [ 'GET' => true ], static function() use ( &$transport_sequence, &$sequence_index ) {
		$value = $transport_sequence[$sequence_index++];
		if ( $value instanceof Throwable ) throw $value;
		return $value;
	} ) ] ], static function( $controller, $context ) use ( $transport_error, $transport_exception, &$sequence_index ) {
	$one = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 88 ] ) );
	$two = $controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 89 ] ) );
	$caught = null;
	try {
		$controller->download_attachment( lms_download_source_request( 'GET', [ 'id' => 31, 'attachment_id' => 90 ] ) );
	} catch ( Throwable $exception ) {
		$caught = $exception;
	}
	$context->result( [ 'value' => $one, 'error' => $two, 'exception' => $caught ] );
	$context->check( 'plain transport value is returned intact', [ 'payload' => 'transport-value' ] === $one );
	$context->check( 'transport WP_Error is returned as the same object with data intact', $two === $transport_error && 'transport_error' === $two->get_error_code() && 'Transport result remains unchanged.' === $two->get_error_message() && [ 'status' => 424, 'source' => 'library' ] === $two->get_error_data() );
	$context->check( 'thrown transport exception propagates as the same object', $caught === $transport_exception && 'Transport threw this exact exception.' === ( $caught ? $caught->getMessage() : '' ) );
	$context->check( 'three transport callbacks and resolver calls occurred in order', 3 === $sequence_index && 3 === count( lms_download_find_trace( 'transport.enter' ) ) && 3 === count( $GLOBALS['lms_download_harness']['resolver_calls'] ) );
}, 3 );

$expected_case_count = 24;
$actual_case_count = count( $cases );
$passed_cases = count( array_filter( $cases, static fn( $case ) => 'passed' === $case['status'] ) );
$failed_cases = $actual_case_count - $passed_cases;
$test_path = realpath( __FILE__ );
$report = [
	'expected_case_count' => $expected_case_count,
	'actual_case_count' => $actual_case_count,
	'summary' => [ 'passed' => $passed_cases, 'failed' => $failed_cases ],
	'sources' => [
		'inc_lms_files' => array_map( static function( $path ) {
			$resolved = realpath( $path );
			return [ 'path' => $resolved, 'sha256' => false === $resolved ? null : hash_file( 'sha256', $resolved ) ];
		}, $source_files ),
		'test' => [ 'path' => $test_path, 'sha256' => hash_file( 'sha256', $test_path ) ],
	],
	'cases' => $cases,
];

$json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
if ( false === $json ) {
	fwrite( STDERR, "Unable to encode the LMS download characterization report.\n" );
	exit( 2 );
}
if ( null !== $options['report'] ) {
	$report_parent = dirname( $options['report'] );
	if ( ! is_dir( $report_parent ) && ! mkdir( $report_parent, 0777, true ) && ! is_dir( $report_parent ) ) {
		fwrite( STDERR, "Unable to create report directory.\n" );
		exit( 2 );
	}
	if ( false === file_put_contents( $options['report'], $json . "\n" ) ) {
		fwrite( STDERR, "Unable to write LMS download characterization report.\n" );
		exit( 2 );
	}
}

if ( $actual_case_count !== $expected_case_count || 0 !== $failed_cases ) {
	fwrite( STDERR, "LMS download controller behavior characterization failed: {$passed_cases}/{$expected_case_count} cases passed.\n" );
	foreach ( $cases as $case ) {
		if ( 'passed' === $case['status'] ) continue;
		fwrite( STDERR, $case['name'] . "\n" );
		foreach ( $case['checks'] as $check ) {
			if ( ! $check['passed'] ) fwrite( STDERR, '  - ' . $check['name'] . "\n" );
		}
	}
	fwrite( STDOUT, $json . "\n" );
	exit( 1 );
}

fwrite( STDOUT, "LMS download controller behavior characterization passed: {$passed_cases}/{$expected_case_count} cases.\n" );
	exit( 0 );
