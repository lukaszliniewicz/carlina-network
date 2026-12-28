<?php

declare(strict_types=1);

// Reuse the fully synthetic WordPress/MCP fixture and retained transport tests.
require_once __DIR__ . '/mcp_server_test.php';

// Give these independent scope checks a fresh synthetic request-rate window.
foreach ( array_keys( $GLOBALS['mcp_test_transients'] ) as $transient_key ) {
    if ( strpos( $transient_key, 'iarf_mcp_rl_' ) === 0 ) unset( $GLOBALS['mcp_test_transients'][ $transient_key ] );
}

function assert_mcp_network_scope( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "MCP Network scope test failed: {$message}\n" );
        exit( 1 );
    }
}

$site_routes = [
    [ 'namespace' => 'wp/v2', 'filter' => '/wp/v2/posts', 'path' => '/wp/v2/posts' ],
    [ 'namespace' => 'wp/v2', 'filter' => 'application-passwords', 'path' => '/wp/v2/users/7/application-passwords' ],
    [ 'namespace' => 'example-crm/v1', 'filter' => '/contacts', 'path' => '/example-crm/v1/contacts' ],
    [ 'namespace' => 'example-crm/v1', 'filter' => '/correspondence/preview', 'path' => '/example-crm/v1/correspondence/preview' ],
    [ 'namespace' => 'example-crm/v1', 'filter' => '/invoices/export', 'path' => '/example-crm/v1/invoices/export' ],
    [ 'namespace' => 'postlib25/v1', 'filter' => '/items', 'path' => '/postlib25/v1/items' ],
    [ 'namespace' => 'free-library/v1', 'filter' => '/downloads/', 'path' => '/free-library/v1/downloads/item/7' ],
    [ 'namespace' => 'iarf-docs/v1', 'filter' => '/docs/', 'path' => '/iarf-docs/v1/docs/example/markdown' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/volunteer/listings/', 'path' => '/iarf/v1/volunteer/listings/7' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/membership-applications', 'path' => '/iarf/v1/membership-applications' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/editorial/posts', 'path' => '/iarf/v1/editorial/posts' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/news-digest', 'path' => '/iarf/v1/news-digest' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/congress', 'path' => '/iarf/v1/congress' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/register', 'path' => '/iarf/v1/register' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/submit-article', 'path' => '/iarf/v1/submit-article' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/admin/email/', 'path' => '/iarf/v1/admin/email/settings' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/admin/users', 'path' => '/iarf/v1/admin/users' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/members/', 'path' => '/iarf/v1/members/7/account' ],
    [ 'namespace' => 'iarf/v1', 'filter' => '/future-theme/', 'path' => '/iarf/v1/future-theme/settings' ],
];

foreach ( $site_routes as $index => $site_route ) {
    $discovery = mcp_rpc( 'tools/call', [
        'name' => 'network_discover',
        'arguments' => [
            'namespace' => $site_route['namespace'],
            'path' => $site_route['filter'],
            'limit' => 100,
        ],
    ], 200 + $index )->get_data()['result']['structuredContent'];
    assert_mcp_network_scope( $discovery['total'] === 0, 'site-owned route was discoverable: ' . $site_route['path'] );

    $before_direct = count( $GLOBALS['mcp_test_internal_requests'] );
    $direct = mcp_rpc( 'tools/call', [
        'name' => 'network_read',
        'arguments' => [ 'path' => $site_route['path'] ],
    ], 300 + $index )->get_data()['result'];
    assert_mcp_network_scope( $direct['isError'] === true && $direct['structuredContent']['status'] === 403, 'direct site-route read was not forbidden: ' . $site_route['path'] );
    assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_direct, 'direct site-route read reached rest_do_request: ' . $site_route['path'] );

    $before_batch = count( $GLOBALS['mcp_test_internal_requests'] );
    $batch = mcp_rpc( 'tools/call', [
        'name' => 'network_batch',
        'arguments' => [ 'operations' => [ [ 'method' => 'GET', 'path' => $site_route['path'] ] ] ],
    ], 400 + $index )->get_data()['result']['structuredContent'];
    $batch_result = $batch['data']['results'][0] ?? [];
    assert_mcp_network_scope( $batch['ok'] === false && ( $batch_result['status'] ?? null ) === 403, 'batch site-route read was not forbidden: ' . $site_route['path'] );
    assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_batch, 'batch site-route read reached rest_do_request: ' . $site_route['path'] );
}

$before_site_write = count( $GLOBALS['mcp_test_internal_requests'] );
$site_write = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'body' => [ 'title' => 'Must not dispatch' ] ],
], 500 )->get_data()['result'];
assert_mcp_network_scope( $site_write['isError'] === true && $site_write['structuredContent']['status'] === 403, 'direct site write was not forbidden' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_site_write, 'direct site write reached rest_do_request' );

$before_legacy_site_write = count( $GLOBALS['mcp_test_internal_requests'] );
$legacy_site_write = mcp_rpc( 'tools/call', [
    'name' => 'iarf_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'body' => [ 'title' => 'Must not dispatch' ] ],
], 501 )->get_data()['result'];
assert_mcp_network_scope( $legacy_site_write['isError'] === true && $legacy_site_write['structuredContent']['status'] === 403, 'legacy alias escaped the site-route boundary' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_legacy_site_write, 'legacy site write reached rest_do_request' );

$before_legacy_batch = count( $GLOBALS['mcp_test_internal_requests'] );
$legacy_batch = mcp_rpc( 'tools/call', [
    'name' => 'iarf_batch',
    'arguments' => [ 'operations' => [ [ 'method' => 'GET', 'path' => '/example-crm/v1/contacts' ] ] ],
], 502 )->get_data()['result']['structuredContent'];
assert_mcp_network_scope( $legacy_batch['ok'] === false && ( $legacy_batch['data']['results'][0]['status'] ?? null ) === 403, 'legacy batch alias escaped the site-route boundary' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_legacy_batch, 'legacy batch alias reached rest_do_request' );

$legacy_discovery = mcp_rpc( 'tools/call', [
    'name' => 'iarf_discover',
    'arguments' => [ 'namespace' => 'example-crm/v1', 'limit' => 100 ],
], 503 )->get_data()['result']['structuredContent'];
assert_mcp_network_scope( $legacy_discovery['total'] === 0, 'legacy discovery alias exposed another plugin\'s routes' );

$before_legacy_read = count( $GLOBALS['mcp_test_internal_requests'] );
$legacy_read = mcp_rpc( 'tools/call', [
    'name' => 'iarf_read',
    'arguments' => [ 'path' => '/iarf/v1/groups', 'fields' => [ 'id' ], 'max_items' => 1 ],
], 504 )->get_data()['result'];
assert_mcp_network_scope( $legacy_read['isError'] === false && $legacy_read['structuredContent']['data'][0]['id'] === 1, 'legacy tool alias no longer accepts a retained Network operation' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_legacy_read + 1, 'retained legacy read alias did not reach the Network route' );

$public_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://api/guide' ], 505 )->get_data()['result'];
$legacy_guide = mcp_rpc( 'resources/read', [ 'uri' => 'iarf://api/guide' ], 506 )->get_data()['result'];
assert_mcp_network_scope( $legacy_guide['contents'][0]['uri'] === 'network://api/guide', 'legacy resource alias did not return the public Network URI' );
assert_mcp_network_scope( $legacy_guide['contents'][0]['text'] === $public_guide['contents'][0]['text'], 'legacy resource alias returned different retained guidance' );
$profiles_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://profiles/guide' ], 532 )->get_data()['result'];
$legacy_profiles_guide = mcp_rpc( 'resources/read', [ 'uri' => 'iarf://profiles/guide' ], 533 )->get_data()['result'];
assert_mcp_network_scope( $legacy_profiles_guide['contents'][0]['uri'] === 'network://profiles/guide' && $legacy_profiles_guide['contents'][0]['text'] === $profiles_guide['contents'][0]['text'], 'legacy profile guide alias did not return its canonical Network resource' );

$resources = mcp_rpc( 'resources/list', [], 507 )->get_data()['result']['resources'];
$resource_uris = array_column( $resources, 'uri' );
foreach ( $resources as $resource ) {
    assert_mcp_network_scope( strpos( $resource['uri'], 'network://' ) === 0, 'advertised resource does not use a Network URI: ' . $resource['uri'] );
    assert_mcp_network_scope( strpos( $resource['name'], 'network-' ) === 0, 'advertised resource does not use a Network name: ' . $resource['name'] );
}
foreach ( [
    'network://crm/guidance',
    'network://email/guidance',
    'network://news-digest/guidance',
    'network://volunteer/guidance',
    'network://membership/guidance',
    'network://wordpress/editorial-guidance',
] as $removed_uri ) {
    assert_mcp_network_scope( ! in_array( $removed_uri, $resource_uris, true ), 'site-owned resource leaked into the public catalog: ' . $removed_uri );
    $legacy_uri = str_replace( 'network://', 'iarf://', $removed_uri );
    $response = mcp_rpc( 'resources/read', [ 'uri' => $legacy_uri ], 508 )->get_data();
    assert_mcp_network_scope( ( $response['error']['code'] ?? null ) === -32602, 'removed site resource remained readable by legacy URI: ' . $legacy_uri );
}

$tool_catalog = mcp_rpc( 'tools/list', [], 509 )->get_data()['result']['tools'];
$tool_names = array_column( $tool_catalog, 'name' );
assert_mcp_network_scope( count( $tool_catalog ) === 26, 'public tool catalog does not contain the contracted 26 Network tools' );
assert_mcp_network_scope( in_array( 'network_meeting_drafts', $tool_names, true ), 'meeting draft tool is missing from the public Network catalog' );
assert_mcp_network_scope( in_array( 'network_lms_resources', $tool_names, true ), 'course-resource tool is missing from the public Network catalog' );
foreach ( $tool_catalog as $tool ) {
    assert_mcp_network_scope( strpos( $tool['name'], 'network_' ) === 0, 'advertised tool does not use a Network name: ' . $tool['name'] );
    $presentation_text = ( $tool['title'] ?? '' ) . ' ' . ( $tool['description'] ?? '' );
    $presentation_text = preg_replace( '#/iarf/v1/activity\b#i', '', $presentation_text );
    assert_mcp_network_scope( preg_match( '/\bIARF\b/i', $presentation_text ) !== 1, 'advertised tool has brand-specific public presentation: ' . $tool['name'] );
}

$resource_text = wp_json_encode( $resources );
assert_mcp_network_scope( strpos( $resource_text, 'iarf://' ) === false, 'public resource catalog leaked legacy URIs' );
assert_mcp_network_scope( preg_match( '/\bIARF\b/i', $resource_text ) !== 1, 'public resource catalog has brand-specific presentation' );

$profile_discovery = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/profile-fields', 'detail' => 'schema', 'limit' => 20 ],
], 537 )->get_data()['result']['structuredContent'];
assert_mcp_network_scope( $profile_discovery['total'] === 3, 'profile field discovery does not expose the three registered field routes: ' . wp_json_encode( $profile_discovery ) );
foreach ( $profile_discovery['routes'] as $profile_route ) {
    $expected_methods = str_ends_with( $profile_route['path'], '/preview' ) ? [ 'POST' ] : ( str_ends_with( $profile_route['path'], '/profile-fields' ) ? [ 'GET', 'POST' ] : [ 'GET', 'PUT' ] );
    assert_mcp_network_scope( $profile_route['methods'] === $expected_methods, 'profile discovery exposed an undeclared field method: ' . $profile_route['path'] );
}

$prompt_catalog = mcp_rpc( 'prompts/list', [], 510 )->get_data()['result']['prompts'];
assert_mcp_network_scope( ! in_array( 'network_author_wordpress_publication', array_column( $prompt_catalog, 'name' ), true ), 'site-owned editorial prompt leaked into the Network catalog' );
assert_mcp_network_scope( preg_match( '/\bIARF\b/i', wp_json_encode( $prompt_catalog ) ) !== 1, 'public prompt catalog has brand-specific presentation' );
foreach ( $prompt_catalog as $prompt ) {
    assert_mcp_network_scope( strpos( $prompt['name'], 'network_' ) === 0, 'advertised prompt does not use a Network name: ' . $prompt['name'] );
}
$public_course_prompt = mcp_rpc( 'prompts/get', [
    'name' => 'network_create_course',
    'arguments' => [ 'objective' => 'Plan a course', 'item_type' => 'course' ],
], 511 )->get_data()['result'];
$legacy_course_prompt = mcp_rpc( 'prompts/get', [
    'name' => 'iarf_create_course',
    'arguments' => [ 'objective' => 'Plan a course', 'item_type' => 'course' ],
], 512 )->get_data()['result'];
assert_mcp_network_scope( $legacy_course_prompt['messages'][0]['content']['text'] === $public_course_prompt['messages'][0]['content']['text'], 'retained legacy prompt alias returned different guidance' );

$member_read_discovery = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/members', 'method' => 'GET', 'detail' => 'schema', 'limit' => 20 ],
], 513 )->get_data()['result']['structuredContent'];
assert_mcp_network_scope( $member_read_discovery['total'] === 2, 'BuddyPress member reads are missing from route discovery' );
foreach ( $member_read_discovery['routes'] as $member_route ) {
    assert_mcp_network_scope( $member_route['methods'] === [ 'GET' ], 'BuddyPress member discovery advertises a forbidden write method: ' . $member_route['path'] );
    assert_mcp_network_scope( $member_route['endpoints'][0]['methods'] === [ 'GET' ], 'BuddyPress member endpoint details advertise a forbidden method: ' . $member_route['path'] );
}
foreach ( [ 'POST', 'DELETE' ] as $blocked_member_method ) {
    $method_discovery = mcp_rpc( 'tools/call', [
        'name' => 'network_discover',
        'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/members', 'method' => $blocked_member_method, 'limit' => 20 ],
    ], 514 )->get_data()['result']['structuredContent'];
    assert_mcp_network_scope( $method_discovery['total'] === 0, 'BuddyPress member discovery exposed ' . $blocked_member_method );
}

$xprofile_discovery = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/xprofile', 'method' => 'GET', 'detail' => 'schema', 'limit' => 20 ],
], 534 )->get_data()['result']['structuredContent'];
assert_mcp_network_scope( $xprofile_discovery['total'] === 2, 'BuddyPress xprofile reads are missing from route discovery' );
foreach ( $xprofile_discovery['routes'] as $xprofile_route ) {
    assert_mcp_network_scope( $xprofile_route['methods'] === [ 'GET' ], 'BuddyPress xprofile discovery advertises a forbidden write method: ' . $xprofile_route['path'] );
    assert_mcp_network_scope( $xprofile_route['endpoints'][0]['methods'] === [ 'GET' ], 'BuddyPress xprofile endpoint details advertise a forbidden write method: ' . $xprofile_route['path'] );
}
foreach ( [ 'POST', 'PUT', 'PATCH', 'DELETE' ] as $blocked_xprofile_method ) {
    $method_discovery = mcp_rpc( 'tools/call', [
        'name' => 'network_discover',
        'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/xprofile', 'method' => $blocked_xprofile_method, 'limit' => 20 ],
    ], 535 )->get_data()['result']['structuredContent'];
    assert_mcp_network_scope( $method_discovery['total'] === 0, 'BuddyPress xprofile discovery exposed ' . $blocked_xprofile_method );
}

foreach ( [
    [ 'name' => 'network_write', 'arguments' => [ 'method' => 'POST', 'path' => '/buddypress/v1/xprofile/fields', 'body' => [ 'name' => 'Must not dispatch' ] ] ],
    [ 'name' => 'iarf_write', 'arguments' => [ 'method' => 'PUT', 'path' => '/buddypress/v1/xprofile/fields/10', 'body' => [ 'name' => 'Must not dispatch' ] ] ],
    [ 'name' => 'network_delete', 'arguments' => [ 'path' => '/buddypress/v1/xprofile/fields/10' ] ],
    [ 'name' => 'network_batch', 'arguments' => [ 'operations' => [ [ 'method' => 'PATCH', 'path' => '/buddypress/v1/xprofile/fields/10', 'body' => [ 'name' => 'Must not dispatch' ] ] ] ] ],
    [ 'name' => 'iarf_batch', 'arguments' => [ 'operations' => [ [ 'method' => 'POST', 'path' => '/buddypress/v1/xprofile/fields', 'body' => [ 'name' => 'Must not dispatch' ] ] ] ] ],
] as $blocked_xprofile_operation ) {
    $before = count( $GLOBALS['mcp_test_internal_requests'] );
    $result = mcp_rpc( 'tools/call', $blocked_xprofile_operation, 536 )->get_data()['result'];
    $structured = $result['structuredContent'] ?? [];
    $status = $structured['data']['results'][0]['status'] ?? $structured['status'] ?? null;
    assert_mcp_network_scope( true === ( $structured['ok'] ?? false ) ? false : 403 === $status, 'BuddyPress xprofile write was not forbidden: ' . $blocked_xprofile_operation['name'] );
    assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before, 'BuddyPress xprofile write reached rest_do_request: ' . $blocked_xprofile_operation['name'] );
}

foreach ( [
    [ 'name' => 'network_write', 'arguments' => [ 'method' => 'POST', 'path' => '/buddypress/v1/members', 'body' => [ 'name' => 'Must not dispatch' ] ] ],
    [ 'name' => 'network_delete', 'arguments' => [ 'path' => '/buddypress/v1/members/7' ] ],
    [ 'name' => 'network_batch', 'arguments' => [ 'operations' => [ [ 'method' => 'POST', 'path' => '/buddypress/v1/members', 'body' => [ 'name' => 'Must not dispatch' ] ] ] ] ],
] as $blocked_member_operation ) {
    $before = count( $GLOBALS['mcp_test_internal_requests'] );
    $result = mcp_rpc( 'tools/call', $blocked_member_operation, 515 )->get_data()['result'];
    $status = $result['structuredContent']['data']['results'][0]['status'] ?? $result['structuredContent']['status'] ?? null;
    assert_mcp_network_scope( $status === 403, 'BuddyPress member write operation was not forbidden: ' . $blocked_member_operation['name'] );
    assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before, 'BuddyPress member write reached rest_do_request: ' . $blocked_member_operation['name'] );
}

$before_capture_mismatch = count( $GLOBALS['mcp_test_internal_requests'] );
$body_capture_mismatch = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/iarf/v1/groups/10', 'body' => [ 'id' => 11 ] ],
], 516 )->get_data()['result'];
assert_mcp_network_scope( $body_capture_mismatch['isError'] === true && $body_capture_mismatch['structuredContent']['status'] === 400, 'body ID overrode the named REST path capture' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_capture_mismatch, 'body capture mismatch reached rest_do_request' );

$before_query_capture_mismatch = count( $GLOBALS['mcp_test_internal_requests'] );
$query_capture_mismatch = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [ 'path' => '/iarf/v1/groups/10', 'query' => [ 'id' => 11 ] ],
], 517 )->get_data()['result'];
assert_mcp_network_scope( $query_capture_mismatch['isError'] === true && $query_capture_mismatch['structuredContent']['status'] === 400, 'query ID overrode the named REST path capture' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_query_capture_mismatch, 'query capture mismatch reached rest_do_request' );

$before_equal_capture = count( $GLOBALS['mcp_test_internal_requests'] );
$equal_body_capture = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/iarf/v1/groups/10', 'body' => [ 'id' => 10 ] ],
], 518 )->get_data()['result'];
assert_mcp_network_scope( $equal_body_capture['isError'] === false, 'matching scalar body capture was rejected' );
$equal_query_capture = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [ 'path' => '/iarf/v1/groups/10', 'query' => [ 'id' => '10' ] ],
], 519 )->get_data()['result'];
assert_mcp_network_scope( $equal_query_capture['isError'] === false, 'matching scalar query capture was rejected' );
assert_mcp_network_scope( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_equal_capture + 2, 'matching path captures did not dispatch the intended Network route' );

echo "MCP Network scope test passed.\n";
