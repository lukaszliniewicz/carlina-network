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
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }

require_once $root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';

function resource_mcp_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function resource_mcp_operation( $action, array $arguments ) {
	return IARF_MCP_LMS_Tools::resolve( 'iarf_lms_resources', array_merge( [ 'action' => $action, 'course_id' => 41 ], $arguments ) );
}

$definition = null;
$syllabus_definition = null;
foreach ( IARF_MCP_LMS_Tools::tool_definitions() as $candidate ) {
	if ( 'iarf_lms_resources' === ( $candidate['name'] ?? '' ) ) $definition = $candidate;
	if ( 'iarf_lms_syllabus' === ( $candidate['name'] ?? '' ) ) $syllabus_definition = $candidate;
}
resource_mcp_assert( is_array( $definition ), 'canonical iarf_lms_resources definition is registered' );
resource_mcp_assert( is_array( $syllabus_definition ), 'canonical iarf_lms_syllabus definition is registered' );
foreach ( [ 'document_options', 'reading_starts', 'expected_revision', 'expected_syllabus_revision', 'dry_run=true', 'course_materials', '/courses/{id}/syllabus/preview' ] as $syllabus_guidance_term ) {
	resource_mcp_assert( strpos( $syllabus_definition['description'] ?? '', $syllabus_guidance_term ) !== false, "syllabus tool guidance omits {$syllabus_guidance_term}" );
}
resource_mcp_assert( is_string( $definition['description'] ) && '' !== $definition['description'], 'resource tool includes workflow guidance' );
$branches = $definition['inputSchema']['oneOf'] ?? [];
$actions = array_map( static function( $branch ) { return $branch['properties']['action']['const'] ?? ''; }, $branches );
sort( $actions );
$expected_actions = [ 'create', 'detach', 'get', 'list', 'update', 'search_library', 'navigation', 'prepare_navigation', 'resolve_start', 'prepare_upload', 'inspect_upload', 'complete_upload', 'cancel_upload' ];
sort( $expected_actions );
resource_mcp_assert( $expected_actions === $actions, 'tool schema advertises only list/get/create/update/detach' );

$const_action_count = 0;
foreach ( IARF_MCP_LMS_Tools::tool_definitions() as $tool_definition ) {
	foreach ( $tool_definition['inputSchema']['oneOf'] ?? [] as $branch ) {
		$discriminator = $branch['properties']['action'] ?? [];
		if ( ! array_key_exists( 'const', $discriminator ) ) continue;
		$const_action_count++;
		$action = $discriminator['const'];
		resource_mcp_assert( 'string' === ( $discriminator['type'] ?? null ) && is_string( $action ) && [ $action ] === ( $discriminator['enum'] ?? null ), 'each const action discriminator keeps its exact value in const and enum' );
	}
}
resource_mcp_assert( $const_action_count >= count( $branches ), 'tool catalogue includes const action discriminators' );

$list = resource_mcp_operation( 'list', [ 'query' => [ 'syllabus_id' => 0, 'page' => 2, 'per_page' => 25 ] ] );
resource_mcp_assert( ! is_wp_error( $list ) && 'GET' === $list['method'] && '/iarf-lms/v1/courses/41/resources' === $list['arguments']['path'], 'list resolves to the bounded resources GET route' );
resource_mcp_assert( [ 'syllabus_id' => 0, 'page' => 2, 'per_page' => 25 ] === $list['arguments']['query'] && [] === $list['arguments']['body'], 'list preserves only its query filters' );

$search = resource_mcp_operation( 'search_library', [ 'query' => [ 'search' => '  public book  ', 'per_page' => 4 ] ] );
resource_mcp_assert( ! is_wp_error( $search ) && 'GET' === $search['method'] && '/iarf-lms/v1/courses/41/resources/library' === $search['arguments']['path'] && [ 'search' => 'public book', 'per_page' => 4 ] === $search['arguments']['query'], 'Library search resolves to its bounded public candidate route' );
$navigation = resource_mcp_operation( 'navigation', [ 'version_id' => 701 ] );
resource_mcp_assert( ! is_wp_error( $navigation ) && 'GET' === $navigation['method'] && '/iarf-lms/v1/courses/41/resources/navigation/701' === $navigation['arguments']['path'], 'navigation read resolves by canonical version ID' );
$prepare_navigation = resource_mcp_operation( 'prepare_navigation', [ 'version_id' => 701 ] );
resource_mcp_assert( ! is_wp_error( $prepare_navigation ) && 'POST' === $prepare_navigation['method'] && '/iarf-lms/v1/courses/41/resources/navigation/701' === $prepare_navigation['arguments']['path'], 'navigation preparation uses the bounded POST route' );
$resolve_body = [ 'toc_entry_id' => 'toc_' . str_repeat( 'a', 24 ), 'toc_revision' => str_repeat( 'b', 64 ), 'source_fingerprint' => str_repeat( 'c', 64 ) ];
$resolve = resource_mcp_operation( 'resolve_start', [ 'version_id' => 701, 'body' => $resolve_body ] );
resource_mcp_assert( ! is_wp_error( $resolve ) && 'POST' === $resolve['method'] && '/iarf-lms/v1/courses/41/resources/navigation/701/resolve' === $resolve['arguments']['path'] && $resolve_body === $resolve['arguments']['body'], 'reading-start resolution forwards the opaque Library selection only' );

$upload_body = [ 'title' => 'Local book', 'syllabus_id' => 0, 'file_name' => 'book.pdf', 'file_type' => 'application/pdf', 'file_size' => 1024, 'expected_revision' => 12, 'idempotency_key' => 'resource-upload-key-0001' ];
$upload = resource_mcp_operation( 'prepare_upload', [ 'body' => $upload_body ] );
resource_mcp_assert( ! is_wp_error( $upload ) && 'POST' === $upload['method'] && '/iarf-lms/v1/courses/41/resources/uploads' === $upload['arguments']['path'] && $upload_body === $upload['arguments']['body'] && 'lms_resource_upload' === $upload['route_capability'], 'prepare_upload maps only metadata to the exact staged upload route' );
$operation_id = str_repeat( 'd', 64 );
$inspect = resource_mcp_operation( 'inspect_upload', [ 'operation_id' => $operation_id ] );
resource_mcp_assert( ! is_wp_error( $inspect ) && 'GET' === $inspect['method'] && '/iarf-lms/v1/courses/41/resources/uploads/' . $operation_id === $inspect['arguments']['path'] && 'lms_resource_upload' === $inspect['route_capability'], 'inspect_upload resolves the exact owner operation path' );
foreach ( [ 'complete_upload' => 'complete', 'cancel_upload' => 'cancel' ] as $action => $suffix ) {
	$action_body = [ 'expected_revision' => 12, 'idempotency_key' => 'resource-action-key-0001' ];
	$resolved_action = resource_mcp_operation( $action, [ 'operation_id' => $operation_id, 'body' => $action_body ] );
	resource_mcp_assert( ! is_wp_error( $resolved_action ) && 'POST' === $resolved_action['method'] && '/iarf-lms/v1/courses/41/resources/uploads/' . $operation_id . '/' . $suffix === $resolved_action['arguments']['path'] && $action_body === $resolved_action['arguments']['body'], $action . ' maps to its exact operation action route' );
}

$get = resource_mcp_operation( 'get', [ 'resource_id' => 77 ] );
resource_mcp_assert( ! is_wp_error( $get ) && 'GET' === $get['method'] && '/iarf-lms/v1/courses/41/resources/77' === $get['arguments']['path'], 'get resolves to one course-scoped relationship route' );

$create_body = [ 'title' => 'Reading', 'expected_revision' => 12, 'idempotency_key' => 'resource-create-key-0001' ];
$create = resource_mcp_operation( 'create', [ 'body' => $create_body ] );
resource_mcp_assert( ! is_wp_error( $create ) && 'POST' === $create['method'] && '/iarf-lms/v1/courses/41/resources' === $create['arguments']['path'] && $create_body === $create['arguments']['body'], 'create resolves to POST with the guarded body unchanged' );

$linked_body = $create_body + [ 'library_item_id' => 11, 'library_version_id' => 701, 'library_sync_mode' => 'linked' ];
$linked = resource_mcp_operation( 'create', [ 'body' => $linked_body ] );
resource_mcp_assert( ! is_wp_error( $linked ) && $linked_body === $linked['arguments']['body'], 'Library reference creation preserves the exact selected canonical version pin' );
foreach ( [ 0, -701, '701' ] as $invalid_pin ) {
	$bad_link = resource_mcp_operation( 'create', [ 'body' => array_replace( $linked_body, [ 'library_version_id' => $invalid_pin ] ) ] );
	resource_mcp_assert( is_wp_error( $bad_link ) && 400 === $bad_link->get_error_data()['status'], 'Library version pins must be positive native integers before dispatch' );
}

$update_body = [ 'description' => 'Short note', 'expected_revision' => 12, 'idempotency_key' => 'resource-update-key-0001' ];
$update = resource_mcp_operation( 'update', [ 'resource_id' => 77, 'body' => $update_body ] );
resource_mcp_assert( ! is_wp_error( $update ) && 'PATCH' === $update['method'] && '/iarf-lms/v1/courses/41/resources/77' === $update['arguments']['path'], 'update resolves to PATCH on the selected relationship' );
$clear_url_body = [ 'url' => '', 'expected_revision' => 12, 'idempotency_key' => 'resource-clear-url-key-01' ];
$clear_url = resource_mcp_operation( 'update', [ 'resource_id' => 77, 'body' => $clear_url_body ] );
resource_mcp_assert( ! is_wp_error( $clear_url ) && $clear_url_body === $clear_url['arguments']['body'], 'PATCH may clear an existing source URL as the canonical attachment contract allows' );

$detach_body = [ 'expected_revision' => 12, 'idempotency_key' => 'resource-detach-key-0001' ];
$detach = resource_mcp_operation( 'detach', [ 'resource_id' => 77, 'body' => $detach_body ] );
resource_mcp_assert( ! is_wp_error( $detach ) && 'DELETE' === $detach['method'] && '/iarf-lms/v1/courses/41/resources/77' === $detach['arguments']['path'] && $detach_body === $detach['arguments']['body'], 'detach resolves to DELETE with revision and idempotency guards' );

foreach ( [ 0, -77, '77' ] as $invalid_id ) {
	$bad = resource_mcp_operation( 'get', [ 'resource_id' => $invalid_id ] );
	resource_mcp_assert( is_wp_error( $bad ) && 400 === $bad->get_error_data()['status'], 'non-positive or non-integer resource IDs fail before dispatch' );
}
$bad_course = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_resources', [ 'action' => 'list', 'course_id' => -41 ] );
resource_mcp_assert( is_wp_error( $bad_course ) && 400 === $bad_course->get_error_data()['status'], 'invalid course IDs fail before dispatch' );
$bad_action = resource_mcp_operation( 'upload', [] );
resource_mcp_assert( is_wp_error( $bad_action ) && 'iarf_mcp_invalid_lms_action' === $bad_action->get_error_code(), 'upload and unimplemented actions are rejected' );
$bad_version = resource_mcp_operation( 'navigation', [ 'version_id' => '701' ] );
resource_mcp_assert( is_wp_error( $bad_version ) && 400 === $bad_version->get_error_data()['status'], 'navigation IDs must be scalar positive integers, not strings' );
$bad_operation_id = resource_mcp_operation( 'inspect_upload', [ 'operation_id' => 'not-an-operation' ] );
resource_mcp_assert( is_wp_error( $bad_operation_id ) && 400 === $bad_operation_id->get_error_data()['status'], 'upload followup actions reject malformed operation IDs' );
$bad_upload_body = $upload_body;
$bad_upload_body['file_name'] = '/tmp/book.pdf';
$bad_upload = resource_mcp_operation( 'prepare_upload', [ 'body' => $bad_upload_body ] );
resource_mcp_assert( is_wp_error( $bad_upload ) && 400 === $bad_upload->get_error_data()['status'], 'prepare_upload rejects local paths before dispatch' );
$bad_query = resource_mcp_operation( 'list', [ 'query' => [ 'provider_id' => 99 ] ] );
resource_mcp_assert( is_wp_error( $bad_query ) && 400 === $bad_query->get_error_data()['status'], 'unknown resource query fields are rejected' );
$bad_body = resource_mcp_operation( 'detach', [ 'resource_id' => 77, 'body' => [ 'title' => 'delete files', 'expected_revision' => 12, 'idempotency_key' => 'resource-detach-key-0001' ] ] );
resource_mcp_assert( is_wp_error( $bad_body ) && 400 === $bad_body->get_error_data()['status'], 'detach accepts no resource metadata' );
$bad_top_level = resource_mcp_operation( 'get', [ 'resource_id' => 77, 'body' => [] ] );
resource_mcp_assert( is_wp_error( $bad_top_level ) && 400 === $bad_top_level->get_error_data()['status'], 'action argument sets are closed' );


$private_body = $create_body + array( 'private_library_item_id' => 701, 'library_version_id' => 950, 'library_item_id' => 0, 'library_sync_mode' => 'owned' );
$private_create = resource_mcp_operation( 'create', array( 'body' => $private_body ) );
resource_mcp_assert( ! is_wp_error( $private_create ) && $private_body === $private_create['arguments']['body'], 'private copy exact source intent survives MCP transport' );
foreach ( array( array( 'private_library_item_id' => '701' ), array( 'library_version_id' => '950' ), array( 'library_item_id' => 701 ), array( 'library_sync_mode' => 'linked' ), array( 'url' => 'https://example.org/book' ), array( 'document_options' => array( array( 'library_item_id' => 701 ) ) ) ) as $invalid ) {
    resource_mcp_assert( is_wp_error( resource_mcp_operation( 'create', array( 'body' => array_replace( $private_body, $invalid ) ) ) ), 'MCP rejects incompatible private copy input' );
}
foreach ( array( 'update', 'detach' ) as $action ) resource_mcp_assert( is_wp_error( resource_mcp_operation( $action, array( 'resource_id' => 77, 'body' => $private_body ) ) ), 'MCP private copy is create-only' );
$private_browse = resource_mcp_operation( 'search_library', array( 'query' => array( 'search' => '', 'scope' => 'private', 'per_page' => 12 ) ) );
resource_mcp_assert( ! is_wp_error( $private_browse ) && array( 'search' => '', 'scope' => 'private', 'per_page' => 12 ) === $private_browse['arguments']['query'], 'MCP forwards empty private browsing with explicit scope' );
resource_mcp_assert( is_wp_error( resource_mcp_operation( 'search_library', array( 'query' => array( 'search' => '' ) ) ) ), 'MCP retains catalogue minimum term' );
foreach ( $branches as $branch ) {
    $action = $branch['properties']['action']['const'];
    $properties = $branch['properties']['body']['properties'] ?? array();
    resource_mcp_assert( ( 'create' === $action ) === array_key_exists( 'private_library_item_id', $properties ), 'schema exposes private source only on create' );
}
fwrite( STDOUT, "PASS: LMS resource MCP contract\n" );
