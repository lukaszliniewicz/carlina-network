<?php

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/mcp/class-profile-mcp-policy.php';

function profile_mcp_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Profile MCP policy test failed: {$message}\n" );
		exit( 1 );
	}
}

$field_path = '/iarf/v1/admin/profile-fields';
$form_path = '/iarf/v1/admin/registration-form';
$integrations_path = '/iarf/v1/admin/registration-integrations';
$policy_path = '/iarf/v1/admin/registration-policy';
$identity_path = '/iarf/v1/admin/google-identity';
$field_key = 'profile.country-code';

$expected_actions = [
	'read_fields' => [ 'GET', $field_path ],
	'read_one_field' => [ 'GET', $field_path . '/' . $field_key ],
	'create_field' => [ 'POST', $field_path ],
	'preview_field' => [ 'POST', $field_path . '/' . $field_key . '/preview' ],
	'update_field' => [ 'PUT', $field_path . '/' . $field_key ],
	'read_form' => [ 'GET', $form_path ],
	'read_integrations' => [ 'GET', $integrations_path ],
	'preview_integrations' => [ 'POST', $integrations_path . '/preview' ],
	'save_integrations' => [ 'PUT', $integrations_path ],
	'preview_form' => [ 'POST', $form_path . '/preview' ],
	'save_draft' => [ 'PUT', $form_path . '/draft' ],
	'publish' => [ 'POST', $form_path . '/publish' ],
	'restore' => [ 'POST', $form_path . '/restore' ],
	'set_enabled' => [ 'POST', $form_path . '/enabled' ],
	'test_form' => [ 'POST', $form_path . '/test' ],
	'draft_operations' => [ 'PATCH', $form_path . '/operations' ],
	'preview_draft_operations' => [ 'POST', $form_path . '/operations/preview' ],
	'read_policy' => [ 'GET', $policy_path ],
	'save_policy' => [ 'PUT', $policy_path ],
	'read_identity_settings' => [ 'GET', $identity_path ],
	'save_identity_settings' => [ 'PUT', $identity_path ],
];
foreach ( $expected_actions as $action => [ $method, $path ] ) {
	$key = in_array( $action, [ 'preview_field', 'update_field', 'read_one_field' ], true ) ? $field_key : null;
	$mapped = IARF_MCP_Profile_Policy::map_action( 'read_one_field' === $action ? 'read_fields' : $action, $key );
	profile_mcp_assert( $mapped === [ 'method' => $method, 'path' => $path ], "{$action} did not map to its exact REST method and path." );
	profile_mcp_assert( IARF_MCP_Profile_Policy::allows_method( $path, $method ), "{$action} method was not allowed." );
}

profile_mcp_assert( IARF_MCP_Profile_Policy::allows_method( $field_path, 'GET' ), 'Field catalogue GET is not allowed.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_method( $field_path, 'POST' ), 'Field creation POST is not allowed.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::requires_field_idempotency( $field_path, 'POST' ) && IARF_MCP_Profile_Policy::requires_field_idempotency( $field_path . '/' . $field_key, 'PUT' ), 'Native field create/update are not marked as idempotency-header writes.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::requires_field_idempotency( $integrations_path, 'PUT' ) && ! IARF_MCP_Profile_Policy::requires_field_idempotency( $form_path . '/draft', 'PUT' ) && ! IARF_MCP_Profile_Policy::requires_field_idempotency( $field_path . '/' . $field_key . '/preview', 'POST' ), 'Idempotency-header gate expanded beyond native field create/update.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_path( $field_path . '/field..key' ), 'A valid dotted field key was rejected.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_path( $field_path . '/field%2Fkey' ), 'An encoded field path was allowed.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_path( $field_path . '/1invalid' ), 'A field key with an invalid first character was allowed.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_path( $field_path . '/' . str_repeat( 'a', 129 ) ), 'An overlong field key was allowed.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_path( $field_path . '/field/preview/extra' ), 'An undeclared nested field route was allowed.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::is_profile_family_path( $policy_path ), 'Registration-policy route did not enter the narrow profile family.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::is_profile_family_path( $identity_path ), 'Google identity settings route did not enter the narrow profile family.' );
foreach ( [ $identity_path . '/callback', '/iarf/v1/identity/google/start', '/iarf/v1/identity/google/callback', '/iarf/v1/identity/google/session', '/iarf/v1/identity/google/claims', '/iarf/v1/identity/google/login' ] as $forbidden_identity_path ) {
	profile_mcp_assert( ! IARF_MCP_Profile_Policy::is_profile_family_path( $forbidden_identity_path ) && ! IARF_MCP_Profile_Policy::allows_path( $forbidden_identity_path ), 'Google public or session route entered the settings family.' );
}
foreach ( [ $policy_path . '/export', $identity_path . '/callback', $integrations_path . '/admin', $integrations_path . '/preview/deeper' ] as $forbidden_settings_path ) {
	profile_mcp_assert( ! IARF_MCP_Profile_Policy::is_profile_family_path( $forbidden_settings_path ) && ! IARF_MCP_Profile_Policy::allows_path( $forbidden_settings_path ), 'A nested settings/configuration route entered the closed profile family.' );
}
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_path( $policy_path ) && IARF_MCP_Profile_Policy::allows_path( $identity_path ), 'Registration settings route allowlist check failed.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_path( $policy_path . '/export' ) && ! IARF_MCP_Profile_Policy::allows_path( $identity_path . '/callback' ), 'Nested registration or identity endpoints were allowed.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_method( $policy_path, 'GET' ) && IARF_MCP_Profile_Policy::allows_method( $policy_path, 'PUT' ), 'Registration policy read/save methods are unavailable.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_method( $identity_path, 'GET' ) && IARF_MCP_Profile_Policy::allows_method( $identity_path, 'PUT' ), 'Identity settings read/save methods are unavailable.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::is_preview_path( $policy_path ) && ! IARF_MCP_Profile_Policy::is_preview_path( $identity_path ), 'Registration settings were exposed as preview routes.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::is_profile_family_path( $integrations_path . '/preview' ), 'Managed integration preview did not enter the profile route family.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::is_profile_family_path( $policy_path . '/' ) && IARF_MCP_Profile_Policy::is_profile_family_path( $identity_path . '/' ) && IARF_MCP_Profile_Policy::is_profile_family_path( $integrations_path . '/' ), 'A trailing slash bypassed the closed settings/configuration route family.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_method( $integrations_path . '/', 'POST' ), 'A trailing slash expanded the integration mutation methods.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_path( $integrations_path ) && IARF_MCP_Profile_Policy::allows_path( $integrations_path . '/preview' ), 'Managed integration routes are not allowlisted.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_method( $integrations_path, 'GET' ) && IARF_MCP_Profile_Policy::allows_method( $integrations_path, 'PUT' ) && IARF_MCP_Profile_Policy::allows_method( $integrations_path . '/preview', 'POST' ), 'Managed integration methods differ from GET/PUT plus preview POST.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::is_preview_path( $integrations_path . '/preview' ), 'Managed integration preview is absent from the preview allowlist.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_route_method_template( $field_path . '/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', 'GET' ), 'Field item GET was omitted from route-template discovery.' );
profile_mcp_assert( IARF_MCP_Profile_Policy::allows_route_method_template( $field_path . '/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', 'PUT' ), 'Field item PUT was omitted from route-template discovery.' );
profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_route_method_template( $field_path . '/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', 'POST' ), 'Undeclared field item POST was included in route-template discovery.' );

foreach ( [
	[ $field_path, 'PATCH' ],
	[ $field_path . '/' . $field_key, 'POST' ],
	[ $field_path . '/' . $field_key . '/preview', 'PUT' ],
	[ $form_path, 'PUT' ],
	[ $form_path . '/draft', 'POST' ],
	[ $form_path . '/restore', 'PUT' ],
	[ $form_path . '/operations', 'POST' ],
	[ $form_path . '/operations/preview', 'PATCH' ],
	[ $form_path . '/test', 'PATCH' ],
	[ $policy_path, 'POST' ],
	[ $policy_path, 'PATCH' ],
	[ $identity_path, 'POST' ],
	[ $identity_path, 'DELETE' ],
	[ $integrations_path, 'POST' ],
	[ $integrations_path . '/preview', 'PUT' ],
	[ $integrations_path . '/preview/deeper', 'POST' ],
	[ $identity_path . '/callback', 'GET' ],
	[ '/iarf/v1/identity/google/callback', 'GET' ],
	[ '/iarf/v1/admin/email/settings', 'GET' ],
	[ '/iarf/v1/admin/secrets', 'GET' ],
	[ '/wp/v2/users/7/application-passwords', 'GET' ],
] as [ $path, $method ] ) {
	profile_mcp_assert( ! IARF_MCP_Profile_Policy::allows_method( $path, $method ), "Wrong or out-of-scope method was allowed: {$method} {$path}." );
}

$create = IARF_MCP_Profile_Policy::resolve_command( [
	'action' => 'create_field',
	'body' => [ 'definition' => [], 'policy' => [] ],
	'idempotency_key' => 'stable-field-create-0001',
] );
profile_mcp_assert( is_array( $create ) && $create['method'] === 'POST' && $create['path'] === $field_path, 'create_field did not resolve through the collection route.' );
profile_mcp_assert( $create['headers'] === [ 'Idempotency-Key' => 'stable-field-create-0001' ], 'create_field did not preserve its idempotency key as a header.' );

$update = IARF_MCP_Profile_Policy::resolve_command( [
	'action' => 'update_field',
	'field_key' => $field_key,
	'body' => [ 'definition' => [], 'policy' => [], 'impact_token' => str_repeat( 'a', 64 ) ],
	'idempotency_key' => 'stable-field-update-0001',
] );
profile_mcp_assert( is_array( $update ) && $update['method'] === 'PUT' && $update['headers']['Idempotency-Key'] === 'stable-field-update-0001', 'update_field did not preserve the exact route and idempotency key.' );

$form_write = IARF_MCP_Profile_Policy::resolve_command( [ 'action' => 'publish', 'body' => [ 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ] ] );
profile_mcp_assert( is_array( $form_write ) && [] === $form_write['headers'], 'Form publication incorrectly advertises a field idempotency header.' );

$operations_body = [ 'operations' => [ [ 'op' => 'add_section', 'section' => [], 'index' => 0 ] ], 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ];
foreach ( [ 'draft_operations' => 'PATCH', 'preview_draft_operations' => 'POST' ] as $operation_action => $operation_method ) {
	foreach ( [ null, 'summary', 'full' ] as $view ) {
		$arguments = [ 'action' => $operation_action, 'body' => $operations_body ];
		if ( null !== $view ) $arguments['view'] = $view;
		$resolved = IARF_MCP_Profile_Policy::resolve_command( $arguments );
		$path = 'draft_operations' === $operation_action ? $form_path . '/operations' : $form_path . '/operations/preview';
		profile_mcp_assert( is_array( $resolved ) && $operation_method === $resolved['method'] && $path === $resolved['path'] && $operations_body === $resolved['body'], $operation_action . ' must resolve with or without an explicit view.' );
	}
}

$integration_payload = [ 'controls' => [], 'consents' => [], 'transforms' => [] ];
$integration_preview_body = [ 'integrations' => $integration_payload, 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ];
$integration_save_body = $integration_preview_body + [ 'impact_token' => str_repeat( 'c', 64 ) ];
foreach ( [
	[ 'action' => 'read_integrations', 'method' => 'GET', 'path' => $integrations_path, 'body' => [] ],
	[ 'action' => 'preview_integrations', 'method' => 'POST', 'path' => $integrations_path . '/preview', 'body' => $integration_preview_body ],
	[ 'action' => 'save_integrations', 'method' => 'PUT', 'path' => $integrations_path, 'body' => $integration_save_body ],
] as $integration_action ) {
	$arguments = [ 'action' => $integration_action['action'] ];
	if ( [] !== $integration_action['body'] ) $arguments['body'] = $integration_action['body'];
	$resolved = IARF_MCP_Profile_Policy::resolve_command( $arguments );
	profile_mcp_assert( is_array( $resolved ) && $integration_action['method'] === $resolved['method'] && $integration_action['path'] === $resolved['path'] && $integration_action['body'] === $resolved['body'] && [] === $resolved['headers'], $integration_action['action'] . ' must preserve its exact map/body without field idempotency.' );
}

$policy_body = [ 'settings' => [ 'schema_version' => 1, 'approval_mode' => 'manual', 'notifications' => 'review', 'newsletter_integration' => false ], 'revision' => str_repeat( 'a', 64 ) ];
$identity_body = [ 'settings' => [ 'schema_version' => 1, 'enabled' => false, 'required_fields' => [ 'profile.country' ], 'apply_to_existing' => false ], 'revision' => str_repeat( 'b', 64 ) ];
foreach ( [
	[ 'action' => 'read_policy' ],
	[ 'action' => 'read_identity_settings' ],
] as $read_arguments ) {
	$resolved = IARF_MCP_Profile_Policy::resolve_command( $read_arguments );
	profile_mcp_assert( is_array( $resolved ) && 'GET' === $resolved['method'] && [] === $resolved['body'] && [] === $resolved['headers'], 'Settings read did not resolve as a bodyless, headerless GET.' );
}
foreach ( [
	[ 'action' => 'save_policy', 'body' => $policy_body ],
	[ 'action' => 'save_identity_settings', 'body' => $identity_body ],
] as $save_arguments ) {
	$resolved = IARF_MCP_Profile_Policy::resolve_command( $save_arguments );
	profile_mcp_assert( is_array( $resolved ) && 'PUT' === $resolved['method'] && $resolved['body'] === $save_arguments['body'] && [] === $resolved['headers'], 'Settings save did not preserve exact body/revision without idempotency headers.' );
}

foreach ( [
	[ 'action' => 'unknown_action' ],
	[ 'action' => 'read_form', 'method' => 'DELETE' ],
	[ 'action' => 'read_form', 'view' => 'everything' ],
	[ 'action' => 'read_form', 'view' => true ],
	[ 'action' => 'read_form', 'headers' => [ 'Idempotency-Key' => 'hidden' ] ],
	[ 'action' => 'preview_field', 'field_key' => 'BadKey', 'body' => [] ],
	[ 'action' => 'update_field', 'field_key' => $field_key, 'body' => [], 'idempotency_key' => 'short' ],
	[ 'action' => 'create_field', 'field_key' => $field_key, 'body' => [], 'idempotency_key' => 'stable-field-create-0001' ],
	[ 'action' => 'save_draft', 'body' => [], 'idempotency_key' => 'stable-form-key-0001' ],
	[ 'action' => 'save_draft', 'body' => [], 'unsupported' => true ],
	[ 'action' => 'save_draft', 'body' => [ 'items', 'not', 'an', 'object' ] ],
	[ 'action' => 'read_policy', 'body' => [] ],
	[ 'action' => 'read_policy', 'idempotency_key' => 'stable-policy-read-0001' ],
	[ 'action' => 'read_identity_settings', 'field_key' => $field_key ],
	[ 'action' => 'read_identity_settings', 'idempotency_key' => 'stable-identity-read-0001' ],
	[ 'action' => 'save_policy', 'body' => $policy_body, 'idempotency_key' => 'stable-policy-write-0001' ],
	[ 'action' => 'save_identity_settings' ],
	[ 'action' => 'save_identity_settings', 'body' => [ 'settings' => [], 'revision' => str_repeat( 'c', 64 ) ], 'field_key' => $field_key ],
	[ 'action' => 'save_identity_settings', 'body' => $identity_body, 'idempotency_key' => 'stable-identity-write-0001' ],
	[ 'action' => 'read_integrations', 'body' => [] ],
	[ 'action' => 'preview_integrations', 'body' => [], 'idempotency_key' => 'stable-integrations-preview-0001' ],
	[ 'action' => 'save_integrations', 'body' => $integration_save_body, 'idempotency_key' => 'stable-integrations-write-0001' ],
] as $invalid ) {
	profile_mcp_assert( null === IARF_MCP_Profile_Policy::resolve_command( $invalid ), 'Invalid top-level profile command arguments were accepted.' );
}

fwrite( STDOUT, "Profile MCP policy test passed.\n" );
