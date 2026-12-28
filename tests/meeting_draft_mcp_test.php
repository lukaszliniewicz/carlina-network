<?php
declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error {
    public function __construct( public string $code, public string $message, public array $data = [] ) {}
}
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/class-mcp-meeting-draft-tools.php';
$count = 0;
function meeting_mcp_assert( bool $value, string $message ): void {
    global $count;
    if ( ! $value ) throw new RuntimeException( $message );
    $count++;
}
$definition = IARF_MCP_Meeting_Draft_Tools::tool_definitions()[0];
$schema = $definition['inputSchema']['properties']['payload'];
meeting_mcp_assert( $schema['properties'] === IARF_Meeting_Drafts_Controller::write_properties(), 'MCP and REST share exact payload schemas.' );
meeting_mcp_assert( false === $schema['additionalProperties'], 'Server-owned or unknown payload fields are not advertised.' );
meeting_mcp_assert( in_array( 'null', $schema['properties']['start_at']['type'], true ), 'MCP accepts an undecided null date.' );
$properties = $definition['inputSchema']['properties'];
meeting_mcp_assert( in_array( 'create_document', $properties['action']['enum'], true ), 'Native action schema exposes create_document.' );
meeting_mcp_assert( [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ] === $properties['title'], 'Document title uses the native REST length bounds.' );
meeting_mcp_assert( [ 'type' => 'string', 'enum' => [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ] ] === $properties['kind'], 'Document kind uses the native REST choices.' );
meeting_mcp_assert( '^[A-Za-z0-9_.:-]{16,128}$' === $properties['idempotency_key']['pattern'], 'Native idempotency key exposes the stable-key pattern.' );
meeting_mcp_assert( $schema['properties']['reminders'] === IARF_Meeting_Reminder_Service::schema(), 'Draft reminders retain the shared native reminder schema.' );
$serialized_definition = json_encode( $definition );
meeting_mcp_assert( false !== $serialized_definition && is_array( json_decode( $serialized_definition, true ) ), 'The complete native tool definition remains serializable JSON.' );
foreach ( [
    'list' => [ 'GET', '' ], 'get' => [ 'GET', '/5' ], 'create' => [ 'POST', '' ],
    'update' => [ 'PATCH', '/5' ], 'preview' => [ 'POST', '/5/publication-preview' ],
    'publish' => [ 'POST', '/5/publish' ], 'publication' => [ 'GET', '/5/publication' ],
    'retry' => [ 'POST', '/5/publication/retry' ],
] as $action => [ $method, $suffix ] ) {
    $args = [ 'action' => $action, 'group_id' => 42, 'draft_id' => 5, 'expected_revision' => 3, 'preview_hash' => str_repeat( 'a', 64 ), 'idempotency_key' => 'stable-publication-key', 'payload' => [ 'title' => '', 'notification_audience' => 'selected', 'participant_user_ids' => [ 14, 99 ] ] ];
    $operation = IARF_MCP_Meeting_Draft_Tools::resolve( 'iarf_meeting_drafts', $args );
    meeting_mcp_assert( is_array( $operation ) && $method === $operation['method'], 'Native method for ' . $action );
    meeting_mcp_assert( '/iarf/v1/groups/42/meeting-drafts' . $suffix === $operation['arguments']['path'], 'Exact scoped route for ' . $action );
    meeting_mcp_assert( ( 'preview' === $action ) === $operation['preview'], 'Only publication preview uses preview dispatch.' );
    if ( 'create' === $action || 'update' === $action ) meeting_mcp_assert( [ 14, 99 ] === $operation['arguments']['body']['participant_user_ids'], 'Selected participant IDs reach the shared REST contract.' );
}
$document_args = [
    'action' => 'create_document', 'group_id' => 42, 'draft_id' => 5, 'expected_revision' => 3,
    'title' => 'Draft agenda', 'kind' => 'agenda', 'idempotency_key' => 'stable-document-key-0001',
    'preview_hash' => str_repeat( 'a', 64 ), 'payload' => [ 'title' => 'ignored payload title' ],
];
$document_operation = IARF_MCP_Meeting_Draft_Tools::resolve( 'iarf_meeting_drafts', $document_args );
meeting_mcp_assert( is_array( $document_operation ) && 'POST' === $document_operation['method'], 'Document creation maps to native POST.' );
meeting_mcp_assert( '/iarf/v1/groups/42/meeting-drafts/5/documents' === $document_operation['arguments']['path'], 'Document creation maps to the exact group and draft route.' );
meeting_mcp_assert( [ 'expected_revision' => 3, 'title' => 'Draft agenda', 'kind' => 'agenda', 'idempotency_key' => 'stable-document-key-0001' ] === $document_operation['arguments']['body'], 'Document creation sends exactly the revision, title, kind, and idempotency key.' );
$valid_document_args = [
    'action' => 'create_document', 'group_id' => 42, 'draft_id' => 5, 'expected_revision' => 3,
    'title' => 'Draft agenda', 'kind' => 'agenda', 'idempotency_key' => 'stable-document-key-0001',
];
$invalid_document_args = [
    array_diff_key( $valid_document_args, [ 'draft_id' => true ] ),
    array_diff_key( $valid_document_args, [ 'expected_revision' => true ] ),
    array_replace( $valid_document_args, [ 'expected_revision' => 0 ] ),
    array_diff_key( $valid_document_args, [ 'title' => true ] ),
    array_replace( $valid_document_args, [ 'title' => '' ] ),
    array_replace( $valid_document_args, [ 'title' => '   ' ] ),
    array_diff_key( $valid_document_args, [ 'kind' => true ] ),
    array_replace( $valid_document_args, [ 'kind' => 'unknown' ] ),
    array_diff_key( $valid_document_args, [ 'idempotency_key' => true ] ),
    array_replace( $valid_document_args, [ 'idempotency_key' => 'short-key' ] ),
    array_replace( $valid_document_args, [ 'idempotency_key' => 'invalid key 00000' ] ),
];
foreach ( $invalid_document_args as $invalid_document ) {
    $error = IARF_MCP_Meeting_Draft_Tools::resolve( 'iarf_meeting_drafts', $invalid_document );
    meeting_mcp_assert( $error instanceof WP_Error && 'meeting_draft_invalid' === $error->code, 'Missing or invalid document fields return the established invalid error.' );
}
foreach ( [ [ 'action' => 'delete', 'group_id' => 42 ], [ 'action' => 'get', 'group_id' => 0, 'draft_id' => 5 ], [ 'action' => 'publish', 'group_id' => 42, 'draft_id' => 5 ], [ 'action' => 'update', 'group_id' => 42, 'draft_id' => 5 ] ] as $invalid ) {
    meeting_mcp_assert( IARF_MCP_Meeting_Draft_Tools::resolve( 'iarf_meeting_drafts', $invalid ) instanceof WP_Error, 'Incomplete or destructive command is refused.' );
}
echo "Meeting draft MCP mapping passed ({$count} assertions).\n";
