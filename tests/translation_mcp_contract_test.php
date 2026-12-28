<?php
declare(strict_types=1);
require __DIR__ . '/activity_translation_routes_fixture.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';
$manifest = new IARF_MCP_Connect_Manifest();
$uuid = '00000000-0000-0000-0000-000000000001';
$key = 'fixture-request-key-0001';
$guards = [ 'activity_id' => 41, 'source_language' => 'en', 'target_language' => 'pl', 'source_hash' => str_repeat( 'a', 64 ), 'binding_hash' => str_repeat( 'b', 64 ), 'context_hash' => str_repeat( 'c', 64 ), 'expected_working_revision' => 0, 'idempotency_key' => $key ];
$lease = [ 'run_id' => $uuid, 'batch_id' => $uuid, 'lease_token' => str_repeat( 'd', 64 ), 'idempotency_key' => $key ];
$cases = [
    [ 'activity_translations', 'settings', [], 'GET', '/settings', [ 'network.admin', 'network.read' ] ],
    [ 'activity_translations', 'settings', [ 'enabled' => false ], 'POST', '/settings', [ 'network.admin', 'network.read', 'network.write' ] ],
    [ 'activity_translations', 'source', [ 'activity_id' => 41 ], 'GET', '/activity/41', [ 'network.read' ] ],
    [ 'activity_translations', 'list', [ 'activity_id' => 41 ], 'GET', '/activity/41', [ 'network.read' ] ],
    [ 'activity_translations', 'save_draft', $guards + [ 'html' => '<p>Polski</p>' ], 'POST', '/activity/41/draft', [ 'network.read', 'network.write' ] ],
    [ 'activity_translations', 'transition', $guards + [ 'expected_active_revision' => 0, 'status' => 'activate' ], 'POST', '/activity/41/transition', [ 'network.publish', 'network.read', 'network.write' ] ],
    [ 'activity_translations', 'transition', $guards + [ 'expected_active_revision' => 0, 'status' => 'unpublish' ], 'POST', '/activity/41/transition', [ 'network.publish', 'network.read', 'network.write' ] ],
    [ 'activity_translations', 'transition', $guards + [ 'expected_active_revision' => 0, 'status' => 'in_review' ], 'POST', '/activity/41/transition', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'start', [ 'activity_ids' => [ 41 ], 'idempotency_key' => $key ], 'POST', '/runs', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'start', [ 'activity_ids' => [ 41 ], 'intent' => 'activate_private', 'idempotency_key' => $key ], 'POST', '/runs', [ 'network.publish', 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'start', [ 'activity_ids' => [ 41 ], 'max_units' => 4, 'claim' => false, 'idempotency_key' => $key ], 'POST', '/runs', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'claim', [ 'run_id' => $uuid, 'idempotency_key' => $key, 'known_manifest_hash' => str_repeat( 'e', 64 ) ], 'POST', '/runs/' . $uuid . '/claim', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'get_batch', $lease, 'POST', '/runs/' . $uuid . '/get_batch', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'renew', $lease, 'POST', '/runs/' . $uuid . '/renew', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'release', $lease, 'POST', '/runs/' . $uuid . '/release', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'submit', $lease + [ 'result' => [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:41:body', 'html' => '<p>Polski</p>' ] ] ] ], 'POST', '/runs/' . $uuid . '/submit', [ 'network.publish', 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'status', [ 'run_id' => $uuid ], 'GET', '/runs/' . $uuid, [ 'network.read' ] ],
    [ 'translation_runs', 'cancel', [ 'run_id' => $uuid ], 'POST', '/runs/' . $uuid . '/cancel', [ 'network.read', 'network.write' ] ],
    [ 'translation_runs', 'overview', [ 'source_kind' => 'cal_event', 'target_language' => 'pl' ], 'GET', '/runs/overview', [ 'network.read' ] ],
    [ 'translation_runs', 'list', [ 'page' => 1, 'per_page' => 10 ], 'GET', '/runs', [ 'network.read' ] ],
];
$methods = [];
foreach ( $cases as [ $family, $action, $args, $method, $suffix, $scopes ] ) {
    $args = [ 'action' => $action ] + $args;
    $operation = IARF_Translation_Controller::resolve_tool( 'iarf_' . $family, $args );
    translation_assert( ! is_wp_error( $operation ), 'typed native resolver accepts ' . $family . '.' . $action );
    translation_assert( $operation['method'] === $method && $operation['arguments']['path'] === '/iarf/v1/translations' . $suffix, 'closed route and method ' . $family . '.' . $action );
    $name = $manifest->operation_name( 'network_' . $family, $args );
    translation_assert( $manifest->operation_name( 'iarf_' . $family, $args ) === $name && $manifest->required_scopes( $name, $operation ) === $scopes, 'aliases and actual normalized admission ' . $action );
    $methods[$name] = true;
}
translation_assert( count( $methods ) === 15 && count( $manifest->operations() ) === 215, 'fifteen new selectors and two existing compatibility repairs; 215 total with adding people to a course, the two syllabus reorder selectors, the thirteen course-text selectors, the five section selectors, the seventeen translation-review selectors (including the two suggestion selectors) and the five Pandrator media selectors (TR-63a1, TR-63a2 retry and TR-63a3 fetch)' );
translation_assert( $manifest->required_scopes( 'network.translation_runs.overview', [ 'method' => 'GET' ] ) === $manifest->required_scopes( 'network.translation_runs.status', [ 'method' => 'GET' ] ), 'overview shares the status read ceiling' );
$status_detail = IARF_Translation_Controller::resolve_tool( 'iarf_translation_runs', [ 'action' => 'status', 'run_id' => $uuid, 'detail' => true ] );
translation_assert( ! is_wp_error( $status_detail ) && 'GET' === $status_detail['method'] && true === $status_detail['arguments']['query']['detail'], 'status detail stays a GET query parameter' );

/* The review restore path is allowed; other restore paths are still refused -- */
$allowed = static fn(string $path): bool => (new ReflectionMethod(IARF_MCP_Server::class, 'is_allowed_path'))->invoke(null, $path);
translation_assert(true === $allowed('/iarf/v1/translation-review/items/activity.61/history/9/restore'), 'the review restore path is allowed');
translation_assert(false === $allowed('/iarf/v1/activity/61/restore'), 'another restore path is still refused');
translation_assert(false === $allowed('/iarf/v1/translation-review/items/activity.61/history/9/restore/extra'), 'only the exact review restore path is allowed');

/* Submit accepts the manifest's result object; the service validates it ----- */
$event_result = [
    'kind' => 'cal_event_translation',
    'items' => [ [ 'unit_id' => 'cal_event:series:rec-abc', 'title' => 'Tydzień', 'html' => '<p>Treść</p>' ] ],
];
$event_submit = IARF_Translation_Controller::resolve_tool( 'iarf_translation_runs', [ 'action' => 'submit' ] + $lease + [ 'result' => $event_result, 'claim_next' => false ] );
translation_assert( ! is_wp_error( $event_submit ), 'the REST resolver accepts an event result' );
translation_assert( '/iarf/v1/translations/runs/' . $uuid . '/submit' === $event_submit['arguments']['path'] && 'POST' === $event_submit['method'], 'the event result uses the run submit route' );
translation_assert( false === $event_submit['arguments']['body']['claim_next'], 'claim_next reaches the submit body' );
$submit_schema = IARF_Translation_Controller::schema( 'submit' )['properties']['result'];
translation_assert( [ 'type' => 'object' ] === $submit_schema, 'submit delegates result validation to the service' );
translation_assert( true === rest_validate_value_from_schema( $event_result, $submit_schema ), 'the submit schema admits an event result' );
translation_assert( is_wp_error( rest_validate_value_from_schema( 'not an object', $submit_schema ) ), 'the submit schema refuses a non-object result' );

/* Retired parameters are no longer part of any run schema ------------------ */
translation_assert( is_wp_error( IARF_Translation_Controller::validate( 'start', [ 'activity_ids' => [ 41 ], 'idempotency_key' => $key, 'limits' => [] ] ) ), 'the start schema refuses limits' );
translation_assert( is_wp_error( IARF_Translation_Controller::validate( 'claim', [ 'run_id' => $uuid, 'idempotency_key' => $key, 'acknowledged_manifest_hash' => str_repeat( 'e', 64 ) ] ) ), 'the claim schema refuses acknowledged_manifest_hash' );
translation_assert( ! is_wp_error( IARF_Translation_Controller::validate( 'claim', [ 'run_id' => $uuid, 'idempotency_key' => $key, 'known_manifest_hash' => str_repeat( 'e', 64 ) ] ) ), 'the claim schema admits known_manifest_hash' );
translation_assert( ! is_wp_error( IARF_Translation_Controller::validate( 'status', [ 'run_id' => $uuid, 'detail' => true ] ) ), 'the status schema admits detail' );
translation_assert( is_wp_error( IARF_Translation_Controller::validate( 'overview', [ 'source_kind' => 'cal_event' ] ) ), 'overview requires its target language' );

/* One flat run tool, no output schema, inside its discovery budget -------- */
$definitions = IARF_Translation_Controller::tool_definitions();
$activity_description = '';
foreach ( $definitions as $definition ) {
    if ( 'iarf_activity_translations' === $definition['name'] ) $activity_description = $definition['description'];
}
translation_assert( str_contains( $activity_description, 'everybody who reads in that language reads it' ) && ! str_contains( $activity_description, 'Activation remains private' ), 'the activity translation tool does not say who reads an active translation' );
$run_definition = null;
foreach ( $definitions as $definition ) {
    if ( 'iarf_translation_runs' === $definition['name'] ) $run_definition = $definition;
    else translation_assert( isset( $definition['inputSchema']['oneOf'] ), 'the activity tool keeps its closed branches' );
}
translation_assert( is_array( $run_definition ), 'the run tool is listed for an administrator with a run kind enabled' );
translation_assert( ! isset( $run_definition['inputSchema']['oneOf'] ), 'the run tool has one flat schema' );
translation_assert( [ 'action' ] === $run_definition['inputSchema']['required'] && false === $run_definition['inputSchema']['additionalProperties'], 'the flat schema requires only the action and closes unknown fields' );
$expected_properties = [ 'action', 'run_id', 'batch_id', 'lease_token', 'idempotency_key', 'source_kind', 'activity_ids', 'event_ids', 'source_language', 'target_language', 'intent', 'pass', 'ending', 'replace_person_version', 'selector', 'cursor', 'worker', 'max_units', 'lease_seconds', 'claim', 'claim_next', 'known_manifest_hash', 'result', 'detail', 'page', 'per_page', 'all', 'states', 'kinds', 'since', 'made_by_run', 'within' ];
translation_assert( $expected_properties === array_keys( $run_definition['inputSchema']['properties'] ), 'the flat schema exposes exactly the run parameters' );
foreach ( [ 'limits', 'acknowledged_manifest_hash' ] as $retired ) translation_assert( ! isset( $run_definition['inputSchema']['properties'][ $retired ] ), 'the flat schema retired ' . $retired );
foreach ( $run_definition['inputSchema']['properties'] as $name => $property ) {
    if ( 'result' === $name ) continue;
    translation_assert( ! isset( $property['description'] ), 'only the result property carries a description: ' . $name );
}
translation_assert( isset( $run_definition['inputSchema']['properties']['result']['description'] ) && ! isset( $run_definition['inputSchema']['properties']['result']['properties'] ), 'the result is an opaque manifest object' );
translation_assert( str_contains( $run_definition['description'], 'Read network://translation/guidance before a first run.' ), 'the run tool points at its guidance resource' );
$public_run_tool = null;
foreach ( IARF_MCP_Server::tool_definitions() as $definition ) if ( 'network_translation_runs' === $definition['name'] ) $public_run_tool = $definition;
translation_assert( is_array( $public_run_tool ), 'the public catalogue lists the run tool' );
translation_assert( ! isset( $public_run_tool['outputSchema'] ), 'the run tool carries no output schema' );
translation_assert( strlen( (string) json_encode( $public_run_tool ) ) <= 2048, 'the run tool definition stays inside the 2,048-byte discovery budget: ' . strlen( (string) json_encode( $public_run_tool ) ) );

/* One text part, no envelope, and a compact error ------------------------- */
$reflect = static fn( $name, ...$args ) => ( new ReflectionMethod( IARF_MCP_Server::class, $name ) )->invoke( null, ...$args );
$success = $reflect( 'translation_run_result', [ 'ok' => true, 'status' => 200, 'method' => 'POST', 'path' => '/iarf/v1/translations/runs', 'data' => [ 'run_id' => $uuid, 'next_action' => 'claim' ], 'headers' => [] ] );
translation_assert( 1 === count( $success['content'] ) && 'text' === $success['content'][0]['type'] && false === $success['isError'], 'a run result is one text part' );
translation_assert( ! isset( $success['structuredContent'] ) && ! isset( $success['outputSchema'] ), 'a run result carries no structured content' );
translation_assert( [ 'run_id' => $uuid, 'next_action' => 'claim' ] === json_decode( $success['content'][0]['text'], true ), 'the text holds the REST reply data only' );
$failure = $reflect( 'translation_run_result', [ 'ok' => false, 'status' => 409, 'data' => [ 'code' => 'translation_run_source_drift', 'message' => 'Translation run operation failed.', 'data' => [ 'status' => 409, 'reason' => 'source_drift', 'counts' => [ 'pending' => 1 ], 'next_action' => 'claim' ] ] ] );
$error = json_decode( $failure['content'][0]['text'], true );
translation_assert( true === $failure['isError'] && ! isset( $failure['structuredContent'] ), 'a run error is an error text part' );
translation_assert( 'translation_run_source_drift' === $error['error'] && 409 === $error['status'] && 'source_drift' === $error['reason'] && 'claim' === $error['next_action'] && [ 'pending' => 1 ] === $error['counts'], 'the error text carries code, status and recovery fields' );

/* A tool-local failure keeps the code it was raised with ------------------ */
$envelope_error = $reflect( 'operation_error', 'translation_invalid_request', 'Unknown translation action.', 400 );
$envelope_text = $reflect( 'translation_run_result', $envelope_error );
$envelope_body = json_decode( $envelope_text['content'][0]['text'], true );
translation_assert( true === $envelope_text['isError'] && 'translation_invalid_request' === $envelope_body['error'] && 400 === $envelope_body['status'], 'an operation envelope keeps its code and status in the compact text' );
$resolve_failure = IARF_Translation_Controller::resolve_tool( 'iarf_translation_runs', [ 'action' => 'claim', 'run_id' => $uuid ] );
translation_assert( is_wp_error( $resolve_failure ), 'a claim without its idempotency key is refused by the resolver' );
$resolved = $reflect( 'call_tool', 'network_translation_runs', [ 'action' => 'claim', 'run_id' => $uuid ] );
$resolved_body = json_decode( $resolved['content'][0]['text'], true );
translation_assert( true === $resolved['isError'] && $resolve_failure->get_error_code() === $resolved_body['error'] && 400 === $resolved_body['status'], 'a resolver failure keeps its code through call_tool' );
$invalid_arguments = $reflect( 'call_tool', 'network_translation_runs', [ 'action' => 'status', 'run_id' => $uuid, 'bogus' => true ] );
$invalid_body = json_decode( $invalid_arguments['content'][0]['text'], true );
translation_assert( true === $invalid_arguments['isError'] && 'network_mcp_invalid_arguments' === $invalid_body['error'] && 400 === $invalid_body['status'], 'the flat schema failure keeps the schema error code' );
translation_assert( ! isset( $invalid_arguments['structuredContent'] ), 'a schema failure for the run tool carries no structured content' );

/* A packet cut by the response cap is an error, never content ------------- */
$GLOBALS['translation_filters']['iarf_mcp_max_response_bytes'] = 16384;
$big = [ 'ok' => true, 'status' => 200, 'method' => 'POST', 'path' => '/iarf/v1/translations/runs/' . $uuid . '/claim', 'data' => [ 'units' => [] ], 'headers' => [], 'truncated' => false, 'request_id' => 'truncation' ];
for ( $index = 1; $index <= 10; $index++ ) $big['data']['units'][] = [ 'unit_id' => 'activity:' . $index . ':body', 'html' => str_repeat( 'x', 5000 ) ];
$bounded = $reflect( 'bound_result_size', $big );
translation_assert( ! empty( $bounded['truncated'] ), 'the response cap truncates an oversized packet' );
$truncated = $reflect( 'translation_run_result', $bounded );
$truncated_body = json_decode( $truncated['content'][0]['text'], true );
translation_assert( true === $truncated['isError'] && 'translation_run_response_truncated' === $truncated_body['error'] && 413 === $truncated_body['status'], 'a truncated packet reports translation_run_response_truncated at 413' );
translation_assert( str_contains( $truncated_body['message'], 'max_units' ), 'the truncation error tells the caller to lower max_units' );
unset( $GLOBALS['translation_filters']['iarf_mcp_max_response_bytes'] );

/* Listing needs an administrator and one enabled run kind ----------------- */
IARF_Activity_Translation_Schema::$enabled = false;
IARF_Content_Translation_Schema::$enabled = false;
$listed = array_column( IARF_Translation_Controller::tool_definitions(), 'name' );
translation_assert( ! in_array( 'iarf_translation_runs', $listed, true ), 'the run tool is hidden while both kinds are off' );
IARF_Content_Translation_Schema::$enabled = true;
$listed = array_column( IARF_Translation_Controller::tool_definitions(), 'name' );
translation_assert( in_array( 'iarf_translation_runs', $listed, true ), 'an enabled event kind lists the run tool' );
IARF_Content_Translation_Schema::$enabled = false;
IARF_Activity_Translation_Schema::$enabled = true;
$listed = array_column( IARF_Translation_Controller::tool_definitions(), 'name' );
translation_assert( in_array( 'iarf_translation_runs', $listed, true ), 'an enabled activity kind lists the run tool' );
$GLOBALS['translation_actor'] = 0;
translation_assert( ! in_array( 'iarf_translation_runs', array_column( IARF_Translation_Controller::tool_definitions(), 'name' ), true ), 'a non-administrator sees no run tool' );
$GLOBALS['translation_actor'] = 18;
$GLOBALS['translation_admin'] = false;
translation_assert( ! in_array( 'iarf_translation_runs', array_column( IARF_Translation_Controller::tool_definitions(), 'name' ), true ), 'a logged-in non-administrator sees no run tool' );
$GLOBALS['translation_admin'] = true;
$GLOBALS['translation_actor'] = 17;
IARF_Activity_Translation_Schema::$enabled = false;
IARF_Content_Translation_Schema::$enabled = true;
IARF_Content_Translation_Schema::$ready = false;
translation_assert( ! in_array( 'iarf_translation_runs', array_column( IARF_Translation_Controller::tool_definitions(), 'name' ), true ), 'an event kind enabled but not ready lists no run tool' );
IARF_Content_Translation_Schema::$ready = true;

/* A grant without submit never sees the submit action --------------------- */
$pruned = $reflect( 'prune_tool_catalog', IARF_Translation_Controller::tool_definitions(), [ 'network.translation_runs.start', 'network.translation_runs.claim', 'network.translation_runs.overview', 'network.translation_runs.status', 'network.activity_translations.source', 'network.activity_translations.list' ] );
$pruned_run = null;
foreach ( $pruned as $definition ) if ( 'iarf_translation_runs' === $definition['name'] ) $pruned_run = $definition;
translation_assert( is_array( $pruned_run ), 'a partially granted run tool stays listed' );
$actions = $pruned_run['inputSchema']['properties']['action']['enum'];
translation_assert( ! in_array( 'submit', $actions, true ) && in_array( 'start', $actions, true ) && in_array( 'overview', $actions, true ), 'the grant prunes submit and keeps the rest' );

$refused = false;
try { $manifest->operation_name( 'network_translation_runs', [ 'action' => 'publish_public' ] ); } catch ( InvalidArgumentException ) { $refused = true; }
translation_assert( $refused, 'unknown manifest operation fails closed' );
$refused = false;
try { $manifest->required_scopes( 'network.translation_runs.submit', [ 'method' => 'GET' ] ); } catch ( InvalidArgumentException ) { $refused = true; }
translation_assert( $refused, 'method drift cannot bypass submit ceiling' );
translation_assert( $manifest->required_scopes( 'network.lms_courses.publication_cancel', [ 'method' => 'POST' ] ) === [ 'network.publish', 'network.read', 'network.write' ], 'existing publication cancellation retains publication ceiling' );
translation_assert( $manifest->required_scopes( 'network.lms_courses.delivery_preflight', [ 'method' => 'POST' ] ) === [ 'network.read', 'network.write' ], 'existing non-mutating delivery preflight uses native authoring ceiling' );
foreach ( $cases as [ $family, $action, $args, $method, $suffix ] ) translation_assert( $reflect( 'is_allowed_path', '/iarf/v1/translations' . $suffix ) && $reflect( 'is_allowed_method', '/iarf/v1/translations' . $suffix, $method ), 'exact translation path/method admitted' );
foreach ( [ '/iarf/v1/translations/arbitrary', '/iarf/v1/translations/runs/' . $uuid . '/publish', '/iarf/v1/translations/settings/secret', '/iarf/v1/translations/activity/41/source', '/iarf/v1/translations/runs/overview/extra' ] as $path ) translation_assert( ! $reflect( 'is_allowed_path', $path ), 'closed family denies arbitrary route' );
translation_assert( ! $reflect( 'is_allowed_method', '/iarf/v1/translations/activity/41', 'POST' ) && ! $reflect( 'is_allowed_method', '/iarf/v1/translations/runs', 'DELETE' ) && ! $reflect( 'is_allowed_method', '/iarf/v1/translations/runs/overview', 'POST' ), 'closed family denies unsupported verbs' );
translation_assert( $reflect( 'public_catalog', 'iarf_activity_translations iarf_translation_runs' ) === 'network_activity_translations network_translation_runs', 'both families retain public and legacy naming' );
foreach ( IARF_Translation_Controller::tool_definitions() as $definition ) {
    if ( 'iarf_activity_translations' !== $definition['name'] ) continue;
    translation_assert( str_contains( $definition['description'], 'submit currently requires network.publish' ), 'the activity tool keeps its conservative submit consent note' );
    foreach ( $definition['inputSchema']['oneOf'] as $branch ) translation_assert( $branch['additionalProperties'] === false && isset( $branch['properties']['action']['const'] ), 'closed branches support eligible-selector filtering' );
}
foreach ( [ [ 'actor_id' => 99 ], [ 'resource_key' => 'forged' ], [ 'activation_policy' => 'validated_private_run' ], [ 'batch_id' => $uuid ], [ 'run_id' => $uuid ] ] as $forged ) {
    translation_assert( is_wp_error( IARF_Translation_Controller::resolve_tool( 'iarf_activity_translations', [ 'action' => 'save_draft' ] + $guards + [ 'html' => 'text' ] + $forged ) ), 'caller cannot provide internal identity/policy' );
}
echo 'PASS translation MCP contract (', $GLOBALS['translation_assertions'], " assertions; no authenticated live dispatch).\n";
