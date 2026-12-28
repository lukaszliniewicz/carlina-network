<?php
declare(strict_types=1);

// MCP surface of the course sections (P7): the five syllabus actions, their
// action-to-route map, the dry run, the required language, the Connect manifest
// selectors and the guidance an agent reads.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function do_action( ...$args ): void {}

final class IARF_LMS_Enrollment_Service {}
final class IARF_LMS_Zoom_Service {}
final class IARF_LMS_Library_Sync_Service {}
final class IARF_LMS_Contributor_Service {
	public static function public_roles() { return [ 'instructor', 'speaker', 'host', 'assistant', 'leader', 'facilitator', 'moderator', 'guest', 'author', 'editor' ]; }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once $plugin . '/class-mcp-lms-tools.php';
require_once $plugin . '/mcp/class-connect-manifest.php';

function sections_mcp_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS sections MCP test failed: {$message}\n" );
		exit( 1 );
	}
}

function sections_op( string $action, array $arguments = [] ) {
	return IARF_MCP_LMS_Tools::resolve( 'iarf_lms_syllabus', array_merge( [ 'action' => $action, 'course_id' => 41 ], $arguments ) );
}
function sections_expect( $op, string $method, string $path, string $message ): array {
	sections_mcp_assert( is_array( $op ) && ! is_wp_error( $op ), $message . ' (resolution failed)' );
	sections_mcp_assert( $op['method'] === $method && $op['arguments']['path'] === $path, $message . ' (got ' . ( $op['method'] ?? '?' ) . ' ' . ( $op['arguments']['path'] ?? '?' ) . ')' );
	return $op;
}

$base = '/iarf-lms/v1/courses/41/syllabus';
$structure_actions = [ 'structure', 'preview_structure', 'save_structure', 'structure_translations', 'save_structure_translations' ];

// Registration and tool definition.
$definition = null;
foreach ( IARF_MCP_LMS_Tools::tool_definitions() as $candidate ) {
	if ( 'iarf_lms_syllabus' === ( $candidate['name'] ?? '' ) ) $definition = $candidate;
}
sections_mcp_assert( is_array( $definition ), 'iarf_lms_syllabus is registered' );
$advertised = $definition['inputSchema']['properties']['action']['enum'];
foreach ( $structure_actions as $action ) {
	sections_mcp_assert( in_array( $action, $advertised, true ), "the tool does not advertise {$action}" );
}
sections_mcp_assert( isset( $definition['inputSchema']['properties']['language'] ), 'the syllabus tool lacks the language selector' );
foreach ( [ 'structure', 'preview_structure', 'save_structure', 'save_structure_translations', 'no_meeting', 'split', 'section_split', 'ready' ] as $term ) {
	sections_mcp_assert( strpos( $definition['description'], $term ) !== false, "description omits {$term}" );
}

// Reads.
$structure = sections_expect( sections_op( 'structure' ), 'GET', $base . '/structure', 'structure' );
sections_mcp_assert( [] === $structure['arguments']['query'] && [] === $structure['arguments']['body'], 'the structure read sends no body or query' );
$translations = sections_expect( sections_op( 'structure_translations', [ 'language' => 'de' ] ), 'GET', $base . '/structure/translations', 'structure_translations' );
sections_mcp_assert( [ 'language' => 'de' ] === $translations['arguments']['query'], 'structure_translations sends the language as a query parameter' );
sections_mcp_assert( is_wp_error( sections_op( 'structure_translations' ) ), 'structure_translations without a language is refused' );

// Writes.
$sections_body = [ 'sections' => [ [ 'title' => 'Module 1', 'unit_ids' => [ 11, 12 ] ], [ 'id' => 6, 'title' => 'Module 2', 'unit_ids' => [ 13 ] ] ], 'no_meeting' => [ 13 ], 'expected_revision' => 5 ];
$save = sections_expect( sections_op( 'save_structure', [ 'body' => $sections_body ] ), 'PUT', $base . '/structure', 'save_structure' );
sections_mcp_assert( $save['arguments']['body'] === $sections_body && ! isset( $save['arguments']['body']['dry_run'] ), 'save_structure passes the body as given, no dry_run' );
$preview = sections_expect( sections_op( 'preview_structure', [ 'body' => $sections_body ] ), 'PUT', $base . '/structure', 'preview_structure' );
sections_mcp_assert( true === $preview['arguments']['body']['dry_run'] && 2 === count( $preview['arguments']['body']['sections'] ), 'preview_structure sets dry_run and keeps the sections' );
$preview_empty = sections_op( 'preview_structure' );
sections_mcp_assert( is_array( $preview_empty ) && true === $preview_empty['arguments']['body']['dry_run'], 'preview_structure without a body still sets dry_run' );
$translation_body = [ 'sections' => [ [ 'id' => 6, 'title' => 'Modul 1', 'status' => 'ready' ], [ 'id' => 7, 'title' => null ] ], 'expected_revision' => 6 ];
$translation_save = sections_expect( sections_op( 'save_structure_translations', [ 'language' => 'de', 'body' => $translation_body ] ), 'PUT', $base . '/structure/translations/de', 'save_structure_translations' );
sections_mcp_assert( $translation_save['arguments']['body'] === $translation_body, 'save_structure_translations passes the body untouched' );
sections_mcp_assert( is_wp_error( sections_op( 'save_structure_translations', [ 'body' => $translation_body ] ) ), 'save_structure_translations without a language is refused' );
sections_mcp_assert( is_wp_error( sections_op( 'save_structure_translations', [ 'language' => '??', 'body' => $translation_body ] ) ), 'an unreadable language is refused before the request' );

// Identifiers and unknown actions.
sections_mcp_assert( is_wp_error( sections_op( 'structure', [ 'course_id' => 0 ] ) ), 'structure without course_id is refused' );
sections_mcp_assert( is_wp_error( IARF_MCP_LMS_Tools::resolve( 'iarf_lms_syllabus', [ 'action' => 'sections', 'course_id' => 41 ] ) ), 'an unknown section action is refused' );

// Connect manifest: the selectors and the methods the resolver uses.
$manifest   = new IARF_MCP_Connect_Manifest();
$operations = $manifest->operations();
foreach ( $structure_actions as $action ) {
	$name = $manifest->operation_name( 'network_lms_syllabus', [ 'action' => $action ] );
	sections_mcp_assert( 'network.lms_syllabus.' . $action === $name && isset( $operations[ $name ] ), "manifest does not declare {$action}" );
}
foreach ( [ [ 'structure', 'GET' ], [ 'structure_translations', 'GET' ], [ 'preview_structure', 'PUT' ], [ 'save_structure', 'PUT' ], [ 'save_structure_translations', 'PUT' ] ] as [ $action, $method ] ) {
	sections_mcp_assert( in_array( $method, $operations[ 'network.lms_syllabus.' . $action ]['methods'], true ), "manifest does not allow {$method} for {$action}" );
}
// The legacy alias resolves to the same operation identity.
sections_mcp_assert( $manifest->operation_name( 'iarf_lms_syllabus', [ 'action' => 'save_structure' ] ) === $manifest->operation_name( 'network_lms_syllabus', [ 'action' => 'save_structure' ] ), 'the legacy and public aliases disagree' );

// Guidance: the structure resource and the agent guide say how sections are built.
$server = file_get_contents( $plugin . '/class-mcp-server.php' );
preg_match( '/function lms_course_structure_guide_resource\(\) \{(.*?)\n    \}\n/s', $server, $match );
$guide = $match[1] ?? '';
foreach ( [ 'network_lms_syllabus', 'reorder first with `reorder`, then save the structure', 'save_structure', 'preview_structure', 'section_split', 'no_meeting', 'structure_translations', 'save_structure_translations', 'ready', 'split' ] as $needle ) {
	sections_mcp_assert( strpos( $guide, $needle ) !== false, "guidance omits {$needle}" );
}
sections_mcp_assert( false === strpos( $guide, 'Sections arrive later' ) && false === strpos( $guide, 'not built through MCP yet' ), 'guidance still says sections are not built' );
sections_mcp_assert( strpos( $guide, 'never changes unit order' ) !== false && strpos( $guide, 'never refused' ) !== false, 'guidance does not state the order rule and that a split is not refused' );
sections_mcp_assert( strpos( $guide, 'counts only while the unit has no date, slot or Zoom meeting' ) !== false, 'guidance omits the no-live-meeting rule' );
// One sentence and a pointer in the agent guide.
preg_match( '/function lms_agent_guide_resource\(\) \{(.*?)\n    \}\n/s', $server, $match );
$agent = $match[1] ?? '';
sections_mcp_assert( strpos( $agent, '## Sections' ) !== false && strpos( $agent, 'iarf://lms/course-structure-guidance' ) !== false, 'the agent guide lacks the sections pointer' );
sections_mcp_assert( strpos( $agent, 'preview_structure' ) !== false && strpos( $agent, 'save_structure' ) !== false, 'the agent guide lacks the section actions' );

echo "LMS sections MCP test passed\n";
