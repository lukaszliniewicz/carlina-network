<?php
declare(strict_types=1);

/**
 * The profile command's catalogue entry leaves the body open, so its calls must still be checked against the exact
 * contract, with WordPress's own validator. Needs a WordPress core: WP_CORE_PATH, else the same folders as
 * lms_resource_mcp_native_validator_test.php.
 */
$project_root = dirname( __DIR__ );
$rest_api     = '';
foreach ( array( (string) getenv( 'WP_CORE_PATH' ), (string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress' ) as $candidate ) {
	$candidate = rtrim( $candidate, '/' );
	if ( str_ends_with( $candidate, '/wp-includes' ) ) $candidate = substr( $candidate, 0, -strlen( '/wp-includes' ) );
	if ( '' !== $candidate && is_file( $candidate . '/wp-includes/rest-api.php' ) ) {
		$rest_api = $candidate . '/wp-includes/rest-api.php';
		break;
	}
}
if ( '' === $rest_api ) {
	fwrite( STDERR, "FAIL MCP profile command validation: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}
define( 'ABSPATH', $project_root . '/' );

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

final class WP_REST_Request {
	private array $headers = [];
	public function __construct( private string $method = 'GET', private string $route = '' ) {}
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function set_query_params( $params ): void {}
	public function set_body_params( $params ): void {}
	public function set_body( $body ): void {}
	public function set_header( $name, $value ): void { $this->headers[ $name ] = $value; }
}

final class WP_REST_Response {
	public function __construct( private $data = null, private int $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function get_headers(): array { return []; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $message ) { return $message; }
function _n( $single, $plural, $number ) { return 1 === $number ? $single : $plural; }
function number_format_i18n( $number ) { return (string) $number; }
function wp_sprintf( $message, ...$args ) { return $message; }
function _doing_it_wrong( $function_name, $message, $version ) {}
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( $hook, ...$args ): void {}
function get_current_user_id(): int { return 7; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000001'; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }

require_once $rest_api;
require_once $project_root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';

$GLOBALS['dispatched'] = [];
$GLOBALS['wp_rest_server'] = new class {
	public function get_routes(): array {
		return [ '/iarf/v1/admin/registration-form/publish' => [ [ 'methods' => [ 'POST' => true ] ] ] ];
	}
	public function dispatch( $request ): WP_REST_Response {
		$GLOBALS['dispatched'][] = $request->get_route();
		return new WP_REST_Response( [ 'success' => true ], 200 );
	}
};

function profile_command_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL MCP profile command validation: {$message}\n" );
		exit( 1 );
	}
}

$call_tool = new ReflectionMethod( IARF_MCP_Server::class, 'call_tool' );
$call_tool->setAccessible( true );
$call = static fn( array $body ) => $call_tool->invoke( null, 'network_profile_command', [ 'action' => 'publish', 'body' => $body ] )['structuredContent'];
$published = array_values( array_filter( IARF_MCP_Server::tool_definitions(), static fn( $tool ) => 'network_profile_command' === $tool['name'] ) )[0]['inputSchema'];

$exact = [ 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ];
foreach ( [
	'an unknown field'  => $exact + [ 'force' => true ],
	'a missing field'   => [ 'configuration_revision' => $exact['configuration_revision'] ],
	'a malformed value' => [ 'configuration_revision' => 'current' ] + $exact,
] as $case => $body ) {
	profile_command_assert( true === rest_validate_value_from_schema( [ 'action' => 'publish', 'body' => $body ], $published, 'arguments' ), "the catalogue entry is not an open body contract for {$case}" );
	$refused = $call( $body );
	profile_command_assert( 400 === $refused['status'] && 'network_mcp_invalid_arguments' === $refused['error']['code'], "a body with {$case} was not refused" );
	profile_command_assert( 'network://profiles/schema/publish' === ( $refused['error']['details']['schema'] ?? '' ), "the refusal of {$case} does not say where the exact fields are" );
	profile_command_assert( [] === $GLOBALS['dispatched'], "a body with {$case} reached the REST route" );
}

$accepted = $call( $exact );
profile_command_assert( true === $accepted['ok'] && [ '/iarf/v1/admin/registration-form/publish' ] === $GLOBALS['dispatched'], 'an exact body was not sent to its route' );

fwrite( STDOUT, "MCP profile command validation test passed.\n" );
