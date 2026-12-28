<?php

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/mcp/class-profile-request-schemas.php';

function profile_schema_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Profile request schema test failed: {$message}\n" );
		exit( 1 );
	}
}

function profile_schema_action_branch( array $schema, string $action ): array {
	foreach ( $schema['oneOf'] ?? [] as $branch ) {
		if ( in_array( $action, $branch['properties']['action']['enum'] ?? [], true ) ) {
			return $branch;
		}
	}
	return [];
}

$input = IARF_Profile_Request_Schemas::profile_command_input_schema();
$expected_actions = [
	'read_fields', 'read_form', 'read_integrations', 'preview_field', 'update_field', 'create_field',
	'preview_form', 'save_draft', 'publish', 'restore', 'set_enabled', 'test_form', 'draft_operations',
	'preview_draft_operations', 'read_policy', 'save_policy', 'read_identity_settings', 'save_identity_settings',
	'preview_integrations', 'save_integrations',
];
profile_schema_assert( $input['type'] === 'object' && $input['additionalProperties'] === false && $expected_actions === $input['properties']['action']['enum'], 'profile command selector is closed and has the expected action set' );
profile_schema_assert( [ 'summary', 'full' ] === ( $input['properties']['view']['enum'] ?? [] ) && 'summary' === ( $input['properties']['view']['default'] ?? null ), 'the optional view selector defaults to summary and accepts full' );
profile_schema_assert( 14 === count( $input['oneOf'] ), 'selectors with identical exact envelopes share a bounded top-level oneOf branch' );

$create = profile_schema_action_branch( $input, 'create_field' );
$update = profile_schema_action_branch( $input, 'update_field' );
$create_definition = $create['properties']['body']['properties']['definition'] ?? [];
$update_definition = $update['properties']['body']['properties']['definition']['anyOf'][0] ?? [];
profile_schema_assert( [ 'group_id', 'native_type', 'name', 'description', 'order', 'choices' ] === array_keys( $create_definition['properties'] ?? [] ), 'create definition advertises exactly its six native creation keys' );
profile_schema_assert( [ 'name', 'description', 'native_required', 'order', 'choices', 'visibility', 'member_types' ] === array_keys( $update_definition['properties'] ?? [] ), 'update definition advertises exactly its seven supported keys' );
profile_schema_assert( [ 'value' ] === $create_definition['properties']['choices']['items']['required'] && $create_definition['additionalProperties'] === false, 'create choices are closed and value-only' );
profile_schema_assert( [ 'id', 'value', 'order' ] === $update_definition['properties']['choices']['items']['required'] && $update_definition['properties']['choices']['items']['additionalProperties'] === false, 'update choices preserve exact ID/value/order records' );
profile_schema_assert( in_array( [ 'type' => 'null' ], $update['properties']['body']['properties']['definition']['anyOf'], true ), 'policy-only update can use a null definition' );
foreach ( [ 'create_field' => $create, 'update_field' => $update, 'preview_field' => profile_schema_action_branch( $input, 'preview_field' ) ] as $role_action => $role_branch ) {
	$role_schema = $role_branch['properties']['body']['properties']['semantic_role'] ?? [];
	$role_string = $role_schema['anyOf'][0] ?? [];
	profile_schema_assert( ! in_array( 'semantic_role', $role_branch['properties']['body']['required'], true ) && [ 'anyOf' => [ $role_string, [ 'type' => 'null' ] ] ] === $role_schema, "{$role_action} offers an optional nullable semantic_role." );
	profile_schema_assert( 'string' === ( $role_string['type'] ?? null ) && '^[a-z][a-z0-9_.-]{0,63}$' === ( $role_string['pattern'] ?? null ) && 1 === ( $role_string['minLength'] ?? null ) && 64 === ( $role_string['maxLength'] ?? null ), "{$role_action} semantic_role uses the store role pattern." );
}
profile_schema_assert( in_array( 'idempotency_key', $update['required'], true ) && in_array( 'idempotency_key', $create['required'], true ) && ! isset( profile_schema_action_branch( $input, 'save_integrations' )['properties']['idempotency_key'] ), 'only native field writes require the field idempotency argument' );

$preview_form = profile_schema_action_branch( $input, 'preview_form' );
$draft = profile_schema_action_branch( $input, 'save_draft' );
$form_properties = $preview_form['properties']['body']['properties'] ?? [];
profile_schema_assert( [ 'composition', 'configuration_revision', 'native_signature' ] === array_keys( $form_properties ), 'form preview has the exact revision-guarded body' );
profile_schema_assert( [ 1, 2 ] === $form_properties['composition']['properties']['schema_version']['enum'] && false === $form_properties['composition']['additionalProperties'], 'composition is one closed shape with both supported schema versions' );
$composition_item = $form_properties['composition']['properties']['sections']['items']['properties']['items']['items'] ?? [];
profile_schema_assert( $draft['properties']['body']['additionalProperties'] === false && 4 === count( $composition_item['oneOf'] ?? [] ), 'draft schema closes nested form items and supports the four domain item variants' );
$profile_item = $composition_item['oneOf'][2] ?? [];
profile_schema_assert( 'string' === ( $profile_item['properties']['widget']['type'] ?? '' ) && 16 === ( $profile_item['properties']['when']['anyOf'][0]['oneOf'][2]['properties']['all']['maxItems'] ?? null ), 'form schema accepts current compiler-supported widgets and bounds conditional groups' );
$presentation_schema = $profile_item['properties']['presentation'] ?? [];
profile_schema_assert( 'object' === ( $presentation_schema['type'] ?? '' ) && false === ( $presentation_schema['additionalProperties'] ?? true ) && [ 'width' ] === ( $presentation_schema['required'] ?? [] ) && [ 'full', 'half' ] === ( $presentation_schema['properties']['width']['enum'] ?? [] ), 'item presentation is a closed width-first object' );
profile_schema_assert( $presentation_schema === ( $composition_item['oneOf'][3]['properties']['presentation'] ?? [] ), 'profile and control items share one presentation contract' );
$presentation_groups = $presentation_schema['properties']['choice_groups'] ?? [];
profile_schema_assert( 1 === ( $presentation_groups['minItems'] ?? null ) && 8 === ( $presentation_groups['maxItems'] ?? null ) && [ 'title', 'description', 'values' ] === ( $presentation_groups['items']['required'] ?? [] ) && false === ( $presentation_groups['items']['additionalProperties'] ?? true ) && 1 === ( $presentation_groups['items']['properties']['title']['minLength'] ?? null ) && 120 === ( $presentation_groups['items']['properties']['title']['maxLength'] ?? null ) && 1 === ( $presentation_groups['items']['properties']['values']['minItems'] ?? null ) && 100 === ( $presentation_groups['items']['properties']['values']['maxItems'] ?? null ) && 200 === ( $presentation_groups['items']['properties']['values']['items']['maxLength'] ?? null ), 'choice groups are bounded and closed' );
profile_schema_assert( str_contains( $presentation_groups['items']['properties']['description']['description'] ?? '', 'open in a new tab' ) && str_contains( $presentation_groups['items']['properties']['values']['description'] ?? '', "question's choice values" ), 'group copy documents links and stale values' );
$presentation_descriptions = $presentation_schema['properties']['choice_descriptions'] ?? [];
profile_schema_assert( 1 === ( $presentation_descriptions['minItems'] ?? null ) && 100 === ( $presentation_descriptions['maxItems'] ?? null ) && [ 'value', 'description' ] === ( $presentation_descriptions['items']['required'] ?? [] ) && false === ( $presentation_descriptions['items']['additionalProperties'] ?? true ) && 500 === ( $presentation_descriptions['items']['properties']['description']['maxLength'] ?? null ) && str_contains( $presentation_descriptions['items']['properties']['description']['description'] ?? '', 'open in a new tab' ), 'choice descriptions are bounded, closed and document links' );
profile_schema_assert( 1 === ( $profile_item['properties']['label']['minLength'] ?? null ), 'item labels advertise the compiler minimum.' );
$condition_group_child = $profile_item['properties']['when']['anyOf'][0]['oneOf'][2]['properties']['all']['items'] ?? [];
profile_schema_assert( 'object' === ( $condition_group_child['type'] ?? '' ) && strpos( $condition_group_child['description'] ?? '', 'registration compiler' ) !== false, 'condition depth is delegated to the compiler without recursive schema expansion' );
profile_schema_assert( [ 'preview_form', 'save_draft' ] === ( $draft['properties']['action']['enum'] ?? [] ) && $draft['properties']['body']['properties']['composition'] === $form_properties['composition'], 'identical preview/draft body contracts share one action selector without losing the selected action' );

$operation_body = profile_schema_action_branch( $input, 'draft_operations' )['properties']['body'] ?? [];
profile_schema_assert( [ 'operations', 'configuration_revision', 'native_signature' ] === array_keys( $operation_body['properties'] ?? [] ), 'draft operations have the exact body envelope' );
profile_schema_assert( [ 'draft_operations', 'preview_draft_operations' ] === ( profile_schema_action_branch( $input, 'preview_draft_operations' )['properties']['action']['enum'] ?? [] ) && $operation_body === ( profile_schema_action_branch( $input, 'preview_draft_operations' )['properties']['body'] ?? null ), 'operation preview shares the exact draft-operation body in the same branch' );
profile_schema_assert( isset( profile_schema_action_branch( $input, 'read_form' )['properties']['view'] ), 'every action branch accepts the optional view selector' );
profile_schema_assert( [ 'action', 'view', 'body' ] === array_keys( profile_schema_action_branch( $input, 'draft_operations' )['properties'] ?? [] ), 'the view selector stays additive beside the closed action contract' );
profile_schema_assert( 32 === $operation_body['properties']['operations']['maxItems'] && 8 === count( $operation_body['properties']['operations']['items']['oneOf'] ), 'operation schema bounds and discriminates the eight supported operation types' );
$operation_variants = $operation_body['properties']['operations']['items']['oneOf'];
profile_schema_assert( 'object' === ( $operation_variants[0]['properties']['section']['type'] ?? '' ) && strpos( $operation_variants[0]['properties']['section']['description'] ?? '', 'composition_schema.sections' ) !== false && 'object' === ( $operation_variants[4]['properties']['item']['type'] ?? '' ) && strpos( $operation_variants[4]['properties']['item']['description'] ?? '', 'composition_schema.sections[].items[]' ) !== false, 'add-section and add-item payloads point to the validated composition shapes without duplicating recursive grammar' );
$patch_properties = $operation_variants[5]['properties']['patch']['properties'] ?? [];
profile_schema_assert( ! isset( $patch_properties['account_key'], $patch_properties['field_key'], $patch_properties['control_key'], $patch_properties['consent_key'] ), 'item patch no longer advertises immutable reference keys' );
profile_schema_assert( $presentation_schema === ( $patch_properties['presentation']['anyOf'][0] ?? [] ), 'item patch reuses the closed presentation contract' );

$preview_integrations = profile_schema_action_branch( $input, 'preview_integrations' )['properties']['body'] ?? [];
$save_integrations = profile_schema_action_branch( $input, 'save_integrations' )['properties']['body'] ?? [];
profile_schema_assert( [ 'integrations', 'configuration_revision', 'native_signature' ] === array_keys( $preview_integrations['properties'] ?? [] ), 'integration preview body contains only the declared integration and revision fields' );
profile_schema_assert( [ 'integrations', 'configuration_revision', 'native_signature', 'impact_token' ] === array_keys( $save_integrations['properties'] ?? [] ), 'integration save adds only the CAS impact token' );
$integrations = $preview_integrations['properties']['integrations'] ?? [];
profile_schema_assert( [ 'controls', 'consents', 'transforms' ] === array_keys( $integrations['properties'] ?? [] ) && $integrations['additionalProperties'] === false, 'integration root is closed to its three maps' );
$transform_map = $integrations['properties']['transforms'] ?? [];
$transform_schema_key = array_key_first( $transform_map['patternProperties'] ?? [] );
$transform = is_string( $transform_schema_key ) ? ( $transform_map['patternProperties'][ $transform_schema_key ] ?? [] ) : [];
profile_schema_assert( false === ( $transform_map['additionalProperties'] ?? true ) && 1 === count( $transform_map['patternProperties'] ?? [] ), 'producer maps validate values only under the bounded generic-key pattern' );
profile_schema_assert( [ 'outputs', 'reject_when' ] === array_keys( $transform['properties'] ?? [] ) && 16 === $transform['properties']['reject_when']['maxItems'], 'transform schema includes bounded compatibility rejection groups' );
profile_schema_assert( 1 === $transform['properties']['reject_when']['items']['properties']['all']['minItems'] && 16 === $transform['properties']['reject_when']['items']['properties']['all']['maxItems'], 'each rejection group is a flat conjunction of one to sixteen conditions' );
profile_schema_assert( false === strpos( json_encode( $integrations ), 'callable' ) && false === strpos( json_encode( $integrations ), 'client_secret' ), 'portable integration schema exposes no executable or credential expressions' );

$args = IARF_Profile_Request_Schemas::rest_args( 'create_field' );
profile_schema_assert( true === ( $args['definition']['mcp_required'] ?? false ) && ! array_key_exists( 'required', $args['definition'] ) && in_array( [ 'type' => 'object', 'required' => [ 'group_id', 'native_type', 'name', 'description', 'order', 'choices' ] ], $args['definition']['allOf'] ?? [], true ) && is_callable( $args['definition']['validate_callback'] ?? null ), 'REST discovery exposes the nested field contract without declaring a REST route argument required' );
profile_schema_assert( array_key_exists( 'sanitize_callback', $args['definition'] ) && null === $args['definition']['sanitize_callback'], 'REST arguments explicitly preserve raw nested request values for controller guards' );
profile_schema_assert( true === ( IARF_Profile_Request_Schemas::rest_args( 'preview_integrations' )['integrations']['mcp_required'] ?? false ), 'integration route schema marks its configuration argument required for discovery' );
$rest_actions = [ 'create_field', 'preview_field', 'update_field', 'preview_form', 'save_draft', 'publish', 'restore', 'set_enabled', 'test_form', 'draft_operations', 'preview_integrations', 'save_integrations' ];
foreach ( $rest_actions as $rest_action ) {
	foreach ( IARF_Profile_Request_Schemas::rest_args( $rest_action ) as $argument_schema ) {
		profile_schema_assert( ! array_key_exists( 'required', $argument_schema ), "{$rest_action} does not expose nested JSON object requirements as WordPress route-argument requirements" );
	}
}

$serialized_input = json_encode( $input );
profile_schema_assert( is_string( $serialized_input ) && strlen( $serialized_input ) <= 80 * 1024, 'profile command input schema stays below the 80 KiB discovery bound' );
profile_schema_assert( 'object' === $input['properties']['body']['type'] && ! isset( $input['properties']['body']['anyOf'] ), 'root body metadata does not duplicate all action schemas' );

fwrite( STDOUT, "Profile request schema test passed.\n" );
