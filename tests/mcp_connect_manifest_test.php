<?php
/** Closed selector coverage and actual native resolver witnesses. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/mcp/class-connect-manifest.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/mcp/class-connect-library-delegation.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-meeting-draft-tools.php';

$assertions = 0;
function connect_manifest_assert( bool $condition, string $message ): void {
    global $assertions;
    if ( ! $condition ) throw new RuntimeException( $message );
    $assertions++;
}
function connect_manifest_refuses( callable $operation, string $message ): void {
    $refused = false;
    try { $operation(); } catch ( InvalidArgumentException ) { $refused = true; }
    connect_manifest_assert( $refused, $message );
}

$manifest = new IARF_MCP_Connect_Manifest();
$source_mapping = IARF_MCP_Library_Delegation_Source::sources( [] );
connect_manifest_assert( $source_mapping === [ 'network' => [ 'library.read' => 'network.read', 'library.content.write' => 'network.write', 'library.import' => 'network.write' ] ], 'Network declares only the bounded read/course-upload aliases' );
connect_manifest_assert( IARF_MCP_Library_Delegation_Source::sources( $source_mapping ) === $source_mapping, 'source registration is idempotent' );
connect_manifest_refuses( static fn() => IARF_MCP_Library_Delegation_Source::sources( [ 'network' => [ 'library.read' => 'network.admin' ] ] ), 'conflicting source registration is denied' );
$operations = $manifest->operations();
$native_actions = ( new ReflectionClass( IARF_MCP_LMS_Tools::class ) )->getReflectionConstant( 'TOOL_ACTIONS' )->getValue();
$count = 0;
foreach ( $native_actions as $tool => $actions ) {
    $registered = [];
    foreach ( $actions as $action ) {
        $name = $manifest->operation_name( $tool, [ 'action' => $action ] );
        $public = 'network_' . substr( $tool, 5 );
        connect_manifest_assert( $manifest->operation_name( $public, [ 'action' => $action ] ) === $name, 'legacy and public aliases share exact operation identity' );
        connect_manifest_assert( isset( $operations[ $name ] ), 'every native LMS selector is explicitly registered' );
        $registered[] = $name;
        $count++;
    }
    $prefix = 'network.' . substr( $tool, 5 ) . '.';
    $declared = array_values( array_filter( array_keys( $operations ), static fn( $name ) => str_starts_with( $name, $prefix ) && $name !== 'network.lms_settings.command' ) );
    sort( $registered, SORT_STRING );
    connect_manifest_assert( $declared === $registered, 'manifest has no undeclared native LMS selectors' );
}
// 159 native selectors (adding people to a course, five section actions in P7, two figure-upload actions in P6, five Pandrator media actions in TR-63a1/TR-63a2/TR-63a3) and 215 reviewed operations (adding people to a course, seventeen translation-review selectors in TR-21/TR-63a2, including the two suggestion selectors, two figure-upload actions in P6, the run list in TR-25, five Pandrator media actions in TR-63a1/TR-63a2/TR-63a3).
connect_manifest_assert( $count === 159 && count( $operations ) === 215, 'reviewed operation inventory remains closed, with the seventeen translation-review selectors, the two figure-upload actions and the five Pandrator media actions' );
connect_manifest_assert( in_array( 'network.publish', $operations['network.translation_review.accept']['base_scopes'], true ), 'accept makes text live and needs network.publish' );
connect_manifest_assert( $manifest->initial_scopes() === [ 'network.read' ], 'initial consent does not demand an administrator or mutation scope' );
foreach ( $operations as $name => $definition ) {
    connect_manifest_assert( array_diff( array_merge( $definition['base_scopes'], $definition['conditional_scopes'] ), $manifest->scopes() ) === [], 'every declared scope stays inside the resource vocabulary' );
    connect_manifest_assert( $definition['admin'] === in_array( 'network.admin', $definition['base_scopes'], true ), 'admin discovery and invocation markers agree' );
}

// These calls use native resolution rather than a duplicate method table.
$witnesses = [
    [ 'lms_courses', 'list', [ 'network.read' ] ],
    [ 'lms_courses', 'create', [ 'network.read', 'network.write' ] ],
    [ 'lms_courses', 'update', [ 'network.read', 'network.write' ] ],
    [ 'lms_courses', 'delete', [ 'network.delete', 'network.read' ] ],
    [ 'lms_courses', 'publication_preview', [ 'network.read' ] ],
    [ 'lms_courses', 'publication_request', [ 'network.publish', 'network.read', 'network.write' ] ],
    [ 'lms_courses', 'preview_access_grant', [ 'network.read', 'network.share', 'network.write' ] ],
    [ 'lms_courses', 'preview_access_revoke', [ 'network.delete', 'network.read', 'network.share' ] ],
    [ 'lms_learning', 'participant_evidence', [ 'network.read', 'network.write' ] ],
    [ 'lms_learning', 'preview_completion_rules', [ 'network.read', 'network.write' ] ],
    [ 'lms_syllabus', 'preview_item_patch', [ 'network.read', 'network.write' ] ],
    [ 'lms_settings', 'projection', [ 'network.read' ] ],
    [ 'lms_settings', 'read', [ 'network.admin', 'network.read' ] ],
    [ 'lms_global_authors', 'grant', [ 'network.admin', 'network.read', 'network.share', 'network.write' ] ],
    [ 'lms_media', 'save_subtitle_draft', [ 'network.read', 'network.write' ] ],
];
foreach ( $witnesses as [ $tool, $action, $expected ] ) {
    $args = [ 'action' => $action, 'course_id' => 7, 'user_id' => 8, 'syllabus_id' => 9, 'language' => 'en', 'entity_type' => 'syllabus', 'entity_id' => 9, 'body' => [ 'expected_revision' => 1 ] ];
    if ( $tool === 'lms_settings' ) $args = [ 'action' => $action ];
    $native = IARF_MCP_LMS_Tools::resolve( 'iarf_' . $tool, $args );
    connect_manifest_assert( ! is_wp_error( $native ), 'native witness resolves: ' . $tool . '.' . $action );
    connect_manifest_assert( $manifest->required_scopes( 'network.' . $tool . '.' . $action, $native ) === $expected, 'actual native method has the selected ceiling: ' . $tool . '.' . $action );
}
$command = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_settings', [ 'action' => 'disable', 'idempotency_key' => 'fixture-command-0001' ] );
connect_manifest_assert( ! is_wp_error( $command ) && $manifest->required_scopes( 'network.lms_settings.disable', $command ) === [ 'network.admin', 'network.read', 'network.write' ], 'fixed command requires native admin and write delegation' );
$meeting = IARF_MCP_Meeting_Draft_Tools::resolve( 'iarf_meeting_drafts', [ 'action' => 'publish', 'group_id' => 7, 'draft_id' => 8, 'expected_revision' => 1, 'preview_hash' => str_repeat( 'a', 64 ), 'idempotency_key' => 'fixture-publish-0001' ] );
connect_manifest_assert( ! is_wp_error( $meeting ) && $manifest->required_scopes( 'network.meeting_drafts.publish', $meeting ) === [ 'network.publish', 'network.read', 'network.write' ], 'meeting publication requires a separate delegation ceiling' );
connect_manifest_assert( $manifest->required_scopes( 'network.batch', [ 'operations' => [ [ 'method' => 'GET' ], [ 'method' => 'PATCH' ] ] ] ) === [ 'network.admin', 'network.publish', 'network.read', 'network.share', 'network.write' ], 'complete batch scope union precedes any suboperation' );
connect_manifest_assert( $manifest->required_scopes( 'network.batch', [ 'operations' => [ [ 'method' => 'GET' ] ] ] ) === [ 'network.admin', 'network.read' ], 'read-only generic batch does not demand mutation ceilings' );
connect_manifest_assert( $manifest->required_scopes( 'network.write', [ 'method' => 'POST' ] ) === [ 'network.admin', 'network.publish', 'network.read', 'network.share', 'network.write' ], 'raw mutation cannot bypass typed publication/sharing ceilings' );
connect_manifest_assert( $manifest->required_scopes( 'network.lms_staff.assign', [ 'method' => 'POST' ] ) === [ 'network.read', 'network.share', 'network.write' ], 'course staff access grants require sharing' );
foreach ( [ [], [ 'operations' => [] ], [ 'operations' => [ [ 'method' => 'DELETE' ] ] ], [ 'operations' => [ [ 'method' => 'get' ] ] ], [ 'operations' => array_fill( 0, 21, [ 'method' => 'GET' ] ) ] ] as $batch ) {
    connect_manifest_refuses( static fn() => $manifest->required_scopes( 'network.batch', $batch ), 'malformed or unsupported batch is denied' );
}
connect_manifest_refuses( static fn() => $manifest->operation_name( 'network_unknown', [] ), 'unknown tool is denied' );
connect_manifest_refuses( static fn() => $manifest->operation_name( 'network_lms_courses', [ 'action' => 'unknown' ] ), 'unknown selector is denied' );
connect_manifest_refuses( static fn() => $manifest->operation_name( 'network_lms_settings', [ 'action' => 'command' ] ), 'internal command authorization is not a public selector' );
connect_manifest_refuses( static fn() => $manifest->required_scopes( 'network.lms_courses.list', [ 'method' => 'POST' ] ), 'resolved method drift is denied' );
connect_manifest_refuses( static fn() => $manifest->required_scopes( 'network.lms_settings.disable', [ 'admin_command' => 'foreign.command' ] ), 'foreign command is denied' );
printf( "PASS Network MCP Connect manifest (%d assertions).\n", $assertions );
