<?php
declare(strict_types=1);

/**
 * Run against a local WordPress core without bootstrapping WordPress or a DB.
 * The core is found at WP_CORE_PATH, then the 7.1.3 cache, then /var/www/html,
 * then /usr/src/wordpress (the same list as tests/lms_page_wp_core.php); the
 * test fails when no core containing wp-includes/rest-api.php is present.
 */
$project_root = dirname( __DIR__ );
$rest_api     = '';
foreach ( array( (string) getenv( 'WP_CORE_PATH' ), (string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress' ) as $candidate ) {
	$candidate = rtrim( $candidate, '/' );
	if ( str_ends_with( $candidate, '/wp-includes' ) ) {
		$candidate = substr( $candidate, 0, -strlen( '/wp-includes' ) );
	}
	if ( '' !== $candidate && is_file( $candidate . '/wp-includes/rest-api.php' ) ) {
		$rest_api = $candidate . '/wp-includes/rest-api.php';
		break;
	}
}

if ( '' === $rest_api ) {
	fwrite( STDERR, "FAIL LMS resource MCP native validator: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $project_root . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code, string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $message ) { return $message; }
function wp_sprintf( $message, ...$args ) { return $message; }
function _doing_it_wrong( $function_name, $message, $version ) {}

require_once $rest_api;
require_once $project_root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';

function resource_mcp_native_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$definition = null;
foreach ( IARF_MCP_LMS_Tools::tool_definitions() as $candidate ) {
	if ( 'iarf_lms_resources' === ( $candidate['name'] ?? '' ) ) {
		$definition = $candidate;
		break;
	}
}
resource_mcp_native_assert( is_array( $definition ), 'resource tool definition exists' );

$schema   = $definition['inputSchema'];
$branches = $schema['oneOf'] ?? [];
$branch_by_action = [];
foreach ( $branches as $branch ) {
	$action = $branch['properties']['action']['const'] ?? null;
	if ( is_string( $action ) ) $branch_by_action[ $action ] = $branch;
}

$operation_id = str_repeat( 'a', 64 );
$body         = [ 'expected_revision' => 12, 'idempotency_key' => 'resource-action-key-0001' ];
$complete     = [ 'action' => 'complete_upload', 'course_id' => 41, 'operation_id' => $operation_id, 'body' => $body ];
$cancel       = [ 'action' => 'cancel_upload', 'course_id' => 41, 'operation_id' => $operation_id, 'body' => $body ];

foreach ( [ 'complete_upload' => $complete, 'cancel_upload' => $cancel ] as $action => $arguments ) {
	$full_result = rest_validate_value_from_schema( $arguments, $schema, 'arguments' );
	resource_mcp_native_assert( true === $full_result, "WordPress REST validator accepts exactly one {$action} branch" );
	$right_branch = $branch_by_action[ $action ] ?? null;
	$other_action = 'complete_upload' === $action ? 'cancel_upload' : 'complete_upload';
	$wrong_branch = $branch_by_action[ $other_action ] ?? null;
	resource_mcp_native_assert( is_array( $right_branch ) && true === rest_validate_value_from_schema( $arguments, $right_branch, 'arguments' ), "WordPress REST validator accepts the {$action} discriminator in its own branch" );
	resource_mcp_native_assert( is_array( $wrong_branch ) && is_wp_error( rest_validate_value_from_schema( $arguments, $wrong_branch, 'arguments' ) ), "WordPress REST validator rejects {$action} in the {$other_action} branch" );

	$unknown_top_level = $arguments + [ 'unexpected' => true ];
	resource_mcp_native_assert( is_wp_error( rest_validate_value_from_schema( $unknown_top_level, $schema, 'arguments' ) ), "WordPress REST oneOf still rejects unknown top-level fields for {$action}" );
	$unknown_body = $arguments;
	$unknown_body['body']['unexpected'] = true;
	resource_mcp_native_assert( is_wp_error( rest_validate_value_from_schema( $unknown_body, $schema, 'arguments' ) ), "WordPress REST oneOf still rejects unknown body fields for {$action}" );
}

fwrite( STDOUT, "PASS: WordPress REST schema distinguishes complete_upload and cancel_upload; oneOf and unknown-field checks hold\n" );
