<?php
declare(strict_types=1);

// MCP surface of the LMS texts (P2, packet C): action-to-route map, dry-run
// handling, guidance, and the read-then-replace flow with `structure` beside `items`.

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
require_once $plugin . '/lms/services/class-syllabus-contract.php';

function pages_mcp_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS pages MCP test failed: {$message}\n" );
		exit( 1 );
	}
}

function pages_op( string $action, array $arguments = [] ) {
	return IARF_MCP_LMS_Tools::resolve( 'iarf_lms_pages', array_merge( [ 'action' => $action, 'course_id' => 41 ], $arguments ) );
}

function pages_expect( $op, string $method, string $path, string $message ): array {
	pages_mcp_assert( is_array( $op ) && ! is_wp_error( $op ), $message . ' (resolution failed)' );
	pages_mcp_assert( $op['method'] === $method && $op['arguments']['path'] === $path, $message . ' (got ' . ( $op['method'] ?? '?' ) . ' ' . ( $op['arguments']['path'] ?? '?' ) . ')' );
	return $op;
}

$base = '/iarf-lms/v1/courses/41';

// Registration.
$definition = null;
foreach ( IARF_MCP_LMS_Tools::tool_definitions() as $candidate ) {
	if ( 'iarf_lms_pages' === ( $candidate['name'] ?? '' ) ) $definition = $candidate;
}
pages_mcp_assert( is_array( $definition ), 'iarf_lms_pages is registered' );
pages_mcp_assert( IARF_MCP_LMS_Tools::supports( 'iarf_lms_pages' ), 'supports() knows the tool' );
$actions = [ 'list', 'get', 'schema', 'preview_save', 'create', 'save', 'delete', 'reorder', 'translations', 'save_translation', 'set_translation_ready', 'start_figure_upload', 'complete_figure_upload' ];
pages_mcp_assert( $definition['inputSchema']['properties']['action']['enum'] === $actions, 'tool advertises exactly the thirteen actions' );
foreach ( [ 'top-level', 'preview_save', 'expected_revision', 'expected_body_hash', 'null', 'publication_candidate_active', 'supersede_candidate', 'schema', 'published', 'translations', 'save_translation', 'set_translation_ready', 'source_body_hash', 'stale', 'start_figure_upload', 'complete_figure_upload', 'page_figure_unknown', 'in_review', 'page_translation_approval_required' ] as $term ) {
	pages_mcp_assert( strpos( $definition['description'], $term ) !== false, "description omits {$term}" );
}

// Reads.
pages_expect( pages_op( 'list' ), 'GET', $base . '/pages', 'list' );
$list = pages_op( 'list', [ 'query' => [ 'syllabus_id' => 7 ] ] );
pages_mcp_assert( $list['arguments']['query'] === [ 'syllabus_id' => 7 ], 'list passes syllabus_id through' );
pages_expect( pages_op( 'schema' ), 'GET', $base . '/pages/schema', 'schema' );
$get = pages_expect( pages_op( 'get', [ 'page_id' => 9, 'query' => [ 'language' => 'en', 'view' => 'working_draft' ] ] ), 'GET', $base . '/pages/9', 'get' );
pages_mcp_assert( $get['arguments']['query'] === [ 'language' => 'en', 'view' => 'working_draft' ], 'get passes language and view' );

// Writes.
$body = [ 'title' => 'Reading', 'body' => '<p>Hi</p>', 'expected_revision' => 5 ];
$create = pages_expect( pages_op( 'create', [ 'syllabus_id' => 7, 'body' => $body ] ), 'POST', $base . '/syllabus/7/pages', 'create' );
pages_mcp_assert( $create['arguments']['body'] === $body && ! isset( $create['arguments']['body']['dry_run'] ), 'create sends the body as given, no dry_run' );

$save_body = [ 'body' => '<p>Hi</p>', 'expected_revision' => 5, 'expected_body_hash' => null, 'supersede_candidate' => true ];
$save = pages_expect( pages_op( 'save', [ 'page_id' => 9, 'body' => $save_body ] ), 'PUT', $base . '/pages/9', 'save' );
pages_mcp_assert( $save['arguments']['body'] === $save_body && array_key_exists( 'expected_body_hash', $save['arguments']['body'] ) && null === $save['arguments']['body']['expected_body_hash'], 'save keeps a null expected_body_hash and supersede_candidate untouched' );

$preview_new = pages_expect( pages_op( 'preview_save', [ 'syllabus_id' => 7, 'body' => $body ] ), 'POST', $base . '/syllabus/7/pages', 'preview_save without page_id' );
pages_mcp_assert( true === $preview_new['arguments']['body']['dry_run'] && 'Reading' === $preview_new['arguments']['body']['title'], 'preview_save of a new text sets dry_run' );
$preview_old = pages_expect( pages_op( 'preview_save', [ 'page_id' => 9, 'body' => $save_body ] ), 'PUT', $base . '/pages/9', 'preview_save with page_id' );
pages_mcp_assert( true === $preview_old['arguments']['body']['dry_run'] && null === $preview_old['arguments']['body']['expected_body_hash'], 'preview_save of an existing text sets dry_run' );
$preview_empty = pages_op( 'preview_save', [ 'syllabus_id' => 7 ] );
pages_mcp_assert( true === $preview_empty['arguments']['body']['dry_run'], 'preview_save without a body still sets dry_run' );
pages_mcp_assert( ! isset( $save['arguments']['body']['dry_run'] ), 'save never sets dry_run' );

$delete = pages_expect( pages_op( 'delete', [ 'page_id' => 9, 'body' => [ 'expected_revision' => 5 ] ] ), 'DELETE', $base . '/pages/9', 'delete' );
pages_mcp_assert( $delete['arguments']['body'] === [ 'expected_revision' => 5 ], 'delete body passes through' );
$order = pages_expect( pages_op( 'reorder', [ 'syllabus_id' => 7, 'body' => [ 'page_ids' => [ 3, 2 ], 'expected_revision' => 5 ] ] ), 'POST', $base . '/syllabus/7/pages/order', 'reorder' );
pages_mcp_assert( $order['arguments']['body']['page_ids'] === [ 3, 2 ] && ! isset( $order['arguments']['body']['dry_run'] ), 'reorder passes page_ids' );

// Translations of one text.
$translations_list = pages_expect( pages_op( 'translations', [ 'page_id' => 9 ] ), 'GET', $base . '/pages/9/translations', 'translations list' );
pages_mcp_assert( ! isset( $translations_list['arguments']['query']['language'] ), 'a full translation list sends no language' );
$translations_one = pages_expect( pages_op( 'translations', [ 'page_id' => 9, 'language' => 'pt-BR' ] ), 'GET', $base . '/pages/9/translations/pt-BR', 'translations one language' );
pages_mcp_assert( ! is_wp_error( $translations_one ), 'one translation language resolves' );
$translation_body = [ 'title' => 'Leitor', 'body' => '<p>Olá</p>', 'source_body_hash' => str_repeat( 'a', 64 ), 'expected_body_hash' => null, 'expected_revision' => 5 ];
$translation_save = pages_expect( pages_op( 'save_translation', [ 'page_id' => 9, 'language' => 'pt-BR', 'body' => $translation_body ] ), 'PUT', $base . '/pages/9/translations/pt-BR', 'save_translation' );
pages_mcp_assert( $translation_save['arguments']['body'] === $translation_body, 'save_translation passes the translation body untouched' );
$translation_ready = pages_expect( pages_op( 'set_translation_ready', [ 'page_id' => 9, 'language' => 'pt-BR', 'ready' => true, 'body' => [ 'expected_revision' => 6 ] ] ), 'POST', $base . '/pages/9/translations/pt-BR/status', 'set_translation_ready' );
pages_mcp_assert( 'ready' === $translation_ready['arguments']['body']['status'] && 6 === $translation_ready['arguments']['body']['expected_revision'], 'set_translation_ready sends status ready with its guard' );
$translation_draft = pages_expect( pages_op( 'set_translation_ready', [ 'page_id' => 9, 'language' => 'pt-BR', 'ready' => false, 'body' => [ 'expected_revision' => 7 ] ] ), 'POST', $base . '/pages/9/translations/pt-BR/status', 'set_translation_ready false' );
pages_mcp_assert( 'draft' === $translation_draft['arguments']['body']['status'], 'ready false does not send status draft' );
pages_mcp_assert( is_wp_error( pages_op( 'translations', [ 'page_id' => 9, 'language' => '??' ] ) ), 'an unreadable translation language is refused before the request' );
pages_mcp_assert( is_wp_error( pages_op( 'save_translation', [ 'page_id' => 9 ] ) ), 'save_translation without a language is refused' );
pages_mcp_assert( is_wp_error( pages_op( 'set_translation_ready', [ 'page_id' => 9, 'language' => 'de' ] ) ), 'set_translation_ready without ready is refused' );
pages_mcp_assert( is_wp_error( pages_op( 'set_translation_ready', [ 'page_id' => 9, 'language' => 'de', 'ready' => 'yes' ] ) ), 'set_translation_ready with a non-boolean ready is refused' );

// Figures: start and complete are POST routes behind the figure-upload capability.
$figure_body = [ 'file_name' => 'river.png', 'file_type' => 'image/png', 'file_size' => 120, 'idempotency_key' => 'river-1' ];
$figure_start = pages_expect( pages_op( 'start_figure_upload', [ 'page_id' => 9, 'body' => $figure_body ] ), 'POST', $base . '/pages/9/figures/uploads', 'start_figure_upload' );
pages_mcp_assert( 'lms_figure_upload' === ( $figure_start['route_capability'] ?? '' ) && $figure_start['arguments']['body'] === $figure_body, 'start_figure_upload carries the capability and the body untouched' );
$figure_complete = pages_expect( pages_op( 'complete_figure_upload', [ 'page_id' => 9, 'body' => [ 'upload_id' => str_repeat( 'a', 64 ) ] ] ), 'POST', $base . '/pages/9/figures/uploads/complete', 'complete_figure_upload' );
pages_mcp_assert( 'lms_figure_upload' === ( $figure_complete['route_capability'] ?? '' ), 'complete_figure_upload carries the capability' );
pages_mcp_assert( is_wp_error( pages_op( 'start_figure_upload', [] ) ), 'start_figure_upload without page_id is refused' );

// Missing identifiers are refused before any request is built.
foreach ( [
	[ 'get', [] ], [ 'save', [] ], [ 'delete', [] ], [ 'create', [] ], [ 'reorder', [] ], [ 'preview_save', [] ],
] as [ $action, $args ] ) {
	pages_mcp_assert( is_wp_error( pages_op( $action, $args ) ), "{$action} without its id is refused" );
}
pages_mcp_assert( is_wp_error( IARF_MCP_LMS_Tools::resolve( 'iarf_lms_pages', [ 'action' => 'nope', 'course_id' => 41 ] ) ), 'unknown action is refused' );
pages_mcp_assert( is_wp_error( IARF_MCP_LMS_Tools::resolve( 'iarf_lms_pages', [ 'action' => 'list' ] ) ), 'course_id is required' );

// Connect manifest: every action registered under the methods the resolver uses.
require_once $plugin . '/mcp/class-connect-manifest.php';
$manifest = new IARF_MCP_Connect_Manifest();
$operations = $manifest->operations();
foreach ( $actions as $action ) {
	$name = $manifest->operation_name( 'network_lms_pages', [ 'action' => $action ] );
	pages_mcp_assert( $name === 'network.lms_pages.' . $action && isset( $operations[ $name ] ), "manifest declares {$action}" );
}
foreach ( [ [ 'preview_save', 'POST' ], [ 'preview_save', 'PUT' ], [ 'save', 'PUT' ], [ 'create', 'POST' ], [ 'reorder', 'POST' ], [ 'delete', 'DELETE' ], [ 'get', 'GET' ], [ 'list', 'GET' ], [ 'schema', 'GET' ], [ 'translations', 'GET' ], [ 'save_translation', 'PUT' ], [ 'set_translation_ready', 'POST' ], [ 'start_figure_upload', 'POST' ], [ 'complete_figure_upload', 'POST' ] ] as [ $action, $method ] ) {
	pages_mcp_assert( in_array( $method, $operations[ 'network.lms_pages.' . $action ]['methods'], true ), "manifest allows {$method} for {$action}" );
}

// The 409 for a running publication passes through the MCP error path unchanged
// (the server returns the REST error data as is; the controller test owns the shape).
$server = file_get_contents( $plugin . '/class-mcp-server.php' );
pages_mcp_assert( strpos( $server, "'iarf://lms/course-structure-guidance'" ) !== false, 'server publishes the course structure resource' );
preg_match( '/function lms_course_structure_guide_resource\(\) \{(.*?)\n    \}\n/s', $server, $m );
$guide = $m[1] ?? '';
foreach ( [ 'network_lms_syllabus', 'network_lms_pages', 'network_lms_media', 'network_lms_resources', 'iarf-lms-seek', 'data-iarf-seek="582"', 'iarf-lms-material', 'data-iarf-resource-id=\"137\"', 'language-mermaid', 'iarf-mermaid-stage', 'page_markup_refused', 'preview_save', 'published', 'publication_candidate_active', 'supersede_candidate', 'save_translation', 'set_translation_ready', 'source_body_hash', 'stale', 'Drafts are invisible', 'Ready translations are published', 'start_figure_upload', 'complete_figure_upload', 'upload_url', 'page_figure_unknown', 'in_review', 'page_translation_approval_required' ] as $needle ) {
	pages_mcp_assert( strpos( $guide, str_replace( '"', '\\"', $needle ) ) !== false || strpos( $guide, $needle ) !== false, "guidance omits {$needle}" );
}
pages_mcp_assert( strpos( $server, 'iarf://lms/course-structure-guidance` first' ) !== false, 'agent guidance points at the new resource' );
// The escaping sentence, as plain characters, in the guide and in both body argument descriptions.
$escaping = 'In text and in addresses, write `&amp;` for & and `&lt;` for <.';
pages_mcp_assert( str_contains( $guide, $escaping ), 'guidance omits the escaping sentence' );
$controller = file_get_contents( $plugin . '/lms/api/class-page-controller.php' );
pages_mcp_assert( 2 === substr_count( $controller, $escaping ), 'the create and save body descriptions omit the escaping sentence' );
// The Mermaid example is the editor's fixture, not an invention.
$fixture = file_get_contents( dirname( __DIR__ ) . '/tests/fixtures/lms-page/fixture.html' );
pages_mcp_assert( strpos( $fixture, '<figure class="iarf-mermaid"><div class="iarf-mermaid-header"><span class="iarf-mermaid-badge">Diagram</span><strong class="iarf-mermaid-title">Three models</strong></div><div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">' ) !== false, 'fixture still opens the diagram as the guide shows it' );
pages_mcp_assert( strpos( $guide, '<figure class=\"iarf-mermaid\"><div class=\"iarf-mermaid-header\"><span class=\"iarf-mermaid-badge\">Diagram</span><strong class=\"iarf-mermaid-title\">Three models</strong></div><div class=\"iarf-mermaid-stage\"><pre class=\"iarf-mermaid-source\"><code class=\"language-mermaid\">' ) !== false, 'guide shows the fixture diagram markup' );

// Get-then-replace: a read now carries `structure` beside the items. The replace
// contract refuses unknown top-level keys, so an agent sends items,
// course_materials and expected_revision back (never the whole read), and that works.
$read = [
	'course_id' => 41, 'content_revision' => 5,
	'items' => [ [ 'title' => 'Lesson One', 'description' => '', 'start_time' => '2026-09-09T16:00:00Z', 'duration' => 60, 'generate_zoom' => false, 'publish_to_calendar' => false ] ],
	'course_materials' => [],
	'structure' => [ 'pages' => [ [ 'id' => 9, 'syllabus_id' => 7, 'title' => 'Reading', 'sort_order' => 1, 'reading_minutes' => 2, 'word_count' => 300 ] ] ],
];
$replace_body = [ 'items' => $read['items'], 'course_materials' => $read['course_materials'], 'expected_revision' => $read['content_revision'] ];
$validated = IARF_LMS_Syllabus_Contract::validate_replacement( $replace_body, [] );
pages_mcp_assert( ! is_wp_error( $validated ) && 5 === $validated['expected_revision'], 'items + course_materials + expected_revision from a read with structure are accepted' );
pages_mcp_assert( ! isset( $read['items'][0]['structure'] ), 'structure is not inside any item' );
$replace_op = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_syllabus', [ 'action' => 'replace', 'course_id' => 41, 'body' => $replace_body ] );
pages_mcp_assert( 'POST' === $replace_op['method'] && $replace_op['arguments']['body'] === $replace_body, 'syllabus replace passes the body untouched' );
$echoed = IARF_LMS_Syllabus_Contract::validate_replacement( $replace_body + [ 'structure' => $read['structure'] ], [] );
pages_mcp_assert( is_wp_error( $echoed ) && 'unknown_syllabus_field' === $echoed->get_error_code(), 'echoing structure back is refused by name (so guidance says never send it)' );

echo "LMS pages MCP test passed\n";
