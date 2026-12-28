<?php
declare(strict_types=1);
require __DIR__ . '/activity_translation_routes_fixture.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/routes.php';
// The site names Polish as the target of a request that names none.
$GLOBALS['translation_filters']['iarf_network_default_target_language'] = 'pl';
iarf_register_activity_translation_routes();
translation_assert( count( $GLOBALS['translation_routes'] ) === 8, 'eight closed route templates' );
translation_assert( array_sum( array_map( 'count', $GLOBALS['translation_routes'] ) ) === 10, 'ten exact method variants' );
$domain = new TranslationFixtureService(); $runs = new TranslationFixtureRuns();
$controller = new IARF_Translation_Controller( $domain, $runs );
$source = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/activity/41', [ 'id' => '41', 'action' => 'source' ] ) );
translation_assert( $source->get_status() === 200 && $domain->calls[0][1]['activity_id'] === 41 && $domain->calls[0][2] === 17, 'path and current principal reach domain' );
translation_assert( str_contains( $source->get_headers()['Cache-Control'], 'no-store' ), 'management source is never cached' );
foreach ( [ 'actor', 'actor_id', 'resource_key', 'activation_policy', 'run_id', 'batch_id', 'arbitrary' ] as $field ) {
    $response = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/activity/41', [ $field => 'forged' ] ) );
    translation_assert( $response->get_status() === 400, 'reject untrusted ' . $field );
}
$conflict = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/activity/41', [ 'id' => 42 ] ) );
translation_assert( $conflict->get_status() === 400, 'path cannot be shadowed' );
$GLOBALS['translation_admin'] = false;
translation_assert( $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/activity/41' ) )->get_status() === 403 && count( $domain->calls ) === 1, 'native administrator gate precedes domain reads' );
$GLOBALS['translation_admin'] = true;
$start = [ 'activity_ids' => [ 41 ], 'idempotency_key' => 'fixture-start-key-0001' ];
$r = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', $start ) );
translation_assert( $r->get_data()['resource'] === 'network-rest', 'REST run resource is fixed' );
$r = IARF_Translation_Controller::with_mcp_resource( 'https://fixture.invalid/wp-json/iarf-mcp/v1/mcp', static fn() => $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', $start ) ) );
translation_assert( $r->get_data()['resource'] === 'https://fixture.invalid/wp-json/iarf-mcp/v1/mcp', 'trusted admitted MCP identity reaches run' );
$r = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', $start ) );
translation_assert( $r->get_data()['resource'] === 'network-rest', 'MCP context restored after call' );
IARF_Activity_Translation_Schema::$ready = false;
$r = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/settings', [ 'enabled' => true ] ) );
translation_assert( $r->get_status() === 409 && IARF_Activity_Translation_Schema::$installs === 0, 'enable cannot implicitly install' );
$r = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/settings' ) );
translation_assert( $r->get_status() === 200 && IARF_Activity_Translation_Schema::$installs === 0, 'status never installs' );
$r = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/settings', [ 'install' => true, 'enabled' => true ] ) );
translation_assert( $r->get_status() === 200 && IARF_Activity_Translation_Schema::$installs === 1, 'explicit installation and enable' );

/* Run schemas retired the byte budgets and the second acknowledgement ----- */
$retired_start = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', $start + [ 'limits' => [ 'max_units' => 2 ] ] ) );
translation_assert( 400 === $retired_start->get_status() && 'translation_unknown_parameter' === ( $retired_start->get_data()['code'] ?? '' ), 'start refuses limits' );
$uuid = '00000000-0000-4000-8000-000000000001';
$retired_claim = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs/' . $uuid . '/claim', [ 'idempotency_key' => 'fixture-claim-key-0001', 'acknowledged_manifest_hash' => str_repeat( 'a', 64 ) ] ) );
translation_assert( 400 === $retired_claim->get_status() && 'translation_unknown_parameter' === ( $retired_claim->get_data()['code'] ?? '' ), 'claim refuses acknowledged_manifest_hash' );
$known_claim = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs/' . $uuid . '/claim', [ 'idempotency_key' => 'fixture-claim-key-0002', 'known_manifest_hash' => str_repeat( 'a', 64 ) ] ) );
translation_assert( 200 === $known_claim->get_status() && 'claim' === $runs->calls[ count( $runs->calls ) - 1 ][0], 'claim admits known_manifest_hash' );

/* Overview is a read-only GET before the run-id pattern ------------------ */
$overview = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/runs/overview', [ 'source_kind' => 'cal_event', 'target_language' => 'pl' ] ) );
translation_assert( 200 === $overview->get_status(), 'the overview route answers' );
$overview_call = $runs->calls[ count( $runs->calls ) - 1 ];
translation_assert( 'overview' === $overview_call[0] && 'cal_event' === $overview_call[1]['source_kind'] && 'pl' === $overview_call[1]['target_language'], 'overview reaches the run service with its query' );
$unknown_overview = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/runs/overview', [ 'target_language' => 'pl', 'run_id' => $uuid ] ) );
translation_assert( 400 === $unknown_overview->get_status(), 'overview accepts no extra parameters' );
$post_overview = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs/overview', [ 'target_language' => 'pl' ] ) );
translation_assert( 404 === $post_overview->get_status(), 'overview is read-only' );
$detail = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/runs/' . $uuid, [ 'detail' => true ] ) );
translation_assert( 200 === $detail->get_status(), 'status admits detail' );

/* Route defaults cannot leak between actions on the shared run route ------ */
$action_template = '/iarf/v1/translations/runs/(?P<run_id>[a-f0-9-]{36})/(?P<action>claim|get_batch|renew|release|submit|cancel)';
$action_endpoint = $GLOBALS['translation_routes'][ $action_template ][0];
$action_defaults = [];
foreach ( $action_endpoint['args'] as $name => $options ) {
    translation_assert( ! array_key_exists( 'default', $options ), 'the shared run route declares no default for ' . $name );
    if ( array_key_exists( 'default', $options ) ) $action_defaults[ $name ] = $options['default'];
}
$minimal_bodies = [
    'claim' => [ 'idempotency_key' => 'fixture-claim-defaults' ],
    'get_batch' => [ 'idempotency_key' => 'fixture-get-defaults', 'batch_id' => $uuid, 'lease_token' => str_repeat( 'd', 64 ) ],
    'renew' => [ 'idempotency_key' => 'fixture-renew-defaults', 'batch_id' => $uuid, 'lease_token' => str_repeat( 'd', 64 ) ],
    'release' => [ 'idempotency_key' => 'fixture-release-defaults', 'batch_id' => $uuid, 'lease_token' => str_repeat( 'd', 64 ) ],
    'cancel' => [],
    'submit' => [ 'idempotency_key' => 'fixture-submit-defaults', 'batch_id' => $uuid, 'lease_token' => str_repeat( 'd', 64 ), 'result' => [ 'kind' => 'activity_body_translation', 'items' => [] ] ],
];
foreach ( $minimal_bodies as $run_action => $params ) {
    $request = new WP_REST_Request( 'POST', '/iarf/v1/translations/runs/' . $uuid . '/' . $run_action, $params );
    // WordPress merges route defaults into get_params(), lowest precedence.
    $request->set_default_params( $action_defaults );
    $response = $controller->handle( $request );
    translation_assert( 200 === $response->get_status(), 'a minimal ' . $run_action . ' body survives the route defaults: ' . json_encode( $response->get_data() ) );
}

/* Direct activity actions keep their language pairs (F4) ------------------ */
$language_guards = [
    'source_language' => 'de', 'target_language' => 'pl', 'source_hash' => str_repeat( 'a', 64 ),
    'binding_hash' => str_repeat( 'b', 64 ), 'context_hash' => str_repeat( 'c', 64 ),
    'expected_working_revision' => 0, 'idempotency_key' => 'fixture-language-0001', 'html' => '<p>Polski</p>',
];
$calls_before = count( $domain->calls );
$bad_source = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/activity/41/draft', $language_guards ) );
translation_assert( $bad_source->get_status() === 400 && 'translation_run_invalid_request' === ( $bad_source->get_data()['code'] ?? '' ), 'a non-English activity source is refused' );
$bad_target = array_merge( $language_guards, [ 'source_language' => 'en', 'target_language' => 'xx-Foo' ] );
$bad_target_response = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/activity/41/draft', $bad_target ) );
translation_assert( $bad_target_response->get_status() === 400, 'an unknown target language is refused' );
$regional = IARF_Translation_Language_Policy::activity_pair( 'en', 'pl-PL' );
translation_assert( is_wp_error( $regional ) && 'translation_language_unsupported' === $regional->get_error_code() && str_contains( $regional->get_error_message(), '"pl"' ), 'a regional target names the bare tag to use' );
$regional_target = array_merge( $language_guards, [ 'source_language' => 'en', 'target_language' => 'pl-PL' ] );
$regional_response = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/activity/41/draft', $regional_target ) );
translation_assert( 400 === $regional_response->get_status() && 'translation_language_unsupported' === ( $regional_response->get_data()['code'] ?? '' ), 'a regional activity target is refused' );
$same_target = array_merge( $language_guards, [ 'source_language' => 'en', 'target_language' => 'en' ] );
translation_assert( 400 === $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/activity/41/draft', $same_target ) )->get_status(), 'a source equal to its target is refused' );
$bad_read = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/activity/41', [ 'source_language' => 'de' ] ) );
translation_assert( 400 === $bad_read->get_status(), 'a non-English read source is refused' );
translation_assert( count( $domain->calls ) === $calls_before, 'a refused pair never reaches the domain' );
$good_pair = array_merge( $language_guards, [ 'source_language' => 'en', 'target_language' => 'pl' ] );
translation_assert( 200 === $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/activity/41/draft', $good_pair ) )->get_status(), 'Polish still works for an English source' );
translation_assert( count( $domain->calls ) === $calls_before + 1, 'the admitted pair reaches the domain once' );

/* The run journal gate and the activity feature gate are separate (F8) --- */
IARF_Activity_Translation_Schema::$enabled = false;
$runs_before = count( $runs->calls );
translation_assert( 503 === $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/activity/41' ) )->get_status(), 'a direct activity action still needs the activity flag' );
$flagless_run = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', $start ) );
translation_assert( 200 === $flagless_run->get_status() && count( $runs->calls ) === $runs_before + 1, 'a run action reaches the run service while the activity flag is off' );
IARF_Activity_Translation_Schema::$enabled = true;
IARF_Activity_Translation_Schema::$ready = false;
$ready_before = count( $runs->calls );
translation_assert( 503 === $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', $start ) )->get_status() && count( $runs->calls ) === $ready_before, 'every run action needs the journal tables' );
IARF_Activity_Translation_Schema::$ready = true;

$inventory = json_decode( file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );
$entries = array_filter( $inventory['routes'], static fn( $r ) => str_starts_with( $r['path'], '/iarf/v1/translations/' ) );
translation_assert( count( $entries ) === 10 && count( $inventory['routes'] ) === $inventory['route_count'], 'exact policy inventory and total' );
foreach ( $entries as $entry ) translation_assert( $entry['cache_policy'] === 'no-store' && $entry['required_capability'] === 'manage_options', 'native admin and no-store inventory' );
echo 'PASS activity translation routes (', $GLOBALS['translation_assertions'], " assertions; native schema engine remains parent acceptance).\n";
