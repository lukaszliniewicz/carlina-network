<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-codec.php';

$codec_assertions = 0;

function profile_configuration_codec_assert( bool $condition, string $message ): void {
	global $codec_assertions;
	$codec_assertions++;
	if ( ! $condition ) {
		fwrite( STDERR, "Profile configuration codec test failed: {$message}\n" );
		exit( 1 );
	}
}

function profile_configuration_codec_assert_error( $result, string $code ): void {
	profile_configuration_codec_assert( is_wp_error( $result ), 'Invalid operation returns WP_Error.' );
	$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 );
	$caller = $trace[0]['line'] ?? $trace[1]['line'] ?? 0;
	profile_configuration_codec_assert( $code === $result->get_error_code(), 'Expected error ' . $code . ', received ' . $result->get_error_code() . ' near fixture line ' . $caller . '.' );
	profile_configuration_codec_assert( 400 === ( $result->get_error_data()['status'] ?? null ), 'Codec errors use status 400.' );
	profile_configuration_codec_assert( ! str_contains( $result->get_error_message(), 'CANARY' ), 'Codec errors contain no candidate data.' );
}

function profile_configuration_codec_composition( string $title = 'Registration' ): array {
	return [
		'schema_version' => 1,
		'form_key' => 'main',
		'title' => $title,
		'description' => 'Portable registration composition.',
		'sections' => [
			[
				'id' => 'section-contact',
				'title' => 'Contact',
				'description' => '',
				'items' => [
					[
						'id' => 'item-display-name',
						'kind' => 'profile',
						'field_key' => 'profile.display_name',
						'required' => false,
						'when' => null,
					],
				],
			],
		],
	];
}

function profile_configuration_codec_conditional_composition(): array {
	$composition = profile_configuration_codec_composition();
	$composition['sections'][0]['items'][] = [
		'id' => 'item-country',
		'kind' => 'control',
		'control_key' => 'integration.country',
		'required' => false,
	];
	$composition['sections'][0]['items'][0]['when'] = [
		'all' => [
			[ 'item_id' => 'item-country', 'op' => 'eq', 'value' => 'PL' ],
			[ 'any' => [ [ 'item_id' => 'item-country', 'op' => 'eq', 'value' => 'NL' ] ] ],
		],
	];
	$composition['sections'][0]['items'][0]['required_when'] = [
		'item_id' => 'item-country',
		'op' => 'eq',
		'value' => 'BE',
	];
	return $composition;
}

function profile_configuration_codec_field( int $field_id, array $overrides = [] ): array {
	$field = [
		'source' => [ 'provider' => 'buddypress', 'field_id' => $field_id, 'source_token' => 'CANARY_SOURCE_TOKEN' ],
		'field_key' => 'profile.display_name',
		'semantic_role' => 'profile.display_name',
		'name' => 'Display name',
		'description' => 'Name shown to other members.',
		'group' => [ 'id' => 4, 'name' => 'Profile', 'order' => 0, 'internal_id' => 'CANARY_GROUP_ID' ],
		'order' => 0,
		'native_type' => 'selectbox',
		'kind' => 'single_choice',
		'native_required' => false,
		'supports_required' => true,
		'supports_options' => true,
		'choices' => [
			[ 'id' => 701, 'value' => 'public', 'label' => 'Public', 'order' => 0, 'is_default' => true, 'native_id' => 'CANARY_CHOICE_ID_1' ],
			[ 'id' => 702, 'value' => 'members', 'label' => 'Members', 'order' => 1, 'is_default' => false, 'native_id' => 'CANARY_CHOICE_ID_2' ],
		],
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		'member_types' => [ 'adult', '_none' ],
		'wp_user_key' => 'CANARY_WP_USER_KEY',
		'raw_value' => 'CANARY_MEMBER_VALUE',
		'value' => 'CANARY_MEMBER_VALUE_2',
		'field_revision' => 'CANARY_FIELD_REVISION',
	];
	foreach ( $overrides as $key => $value ) {
		$field[ $key ] = $value;
	}
	return $field;
}

function profile_configuration_codec_configuration( ?int $field_id = 11, bool $with_unrelated = false ): array {
	$bindings = [];
	$policies = [];
	if ( null !== $field_id ) {
		$bindings['profile.display_name'] = [
			'provider' => 'buddypress',
			'field_id' => $field_id,
			'semantic_role' => 'profile.display_name',
		];
		$policies['profile.display_name'] = [
			'enabled' => false,
			'archived' => true,
			'edit_contexts' => [ 'admin' ],
			'validation' => [ 'format' => 'native' ],
			'retired_choices' => [],
		];
	}
	if ( $with_unrelated ) {
		$bindings['profile.country'] = [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => 'country' ];
		$policies['profile.country'] = [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'profile' ], 'validation' => [ 'format' => 'email' ] ];
	}
	$revision = str_repeat( 'a', 64 );
	return [
		'schema_version' => 1,
		'bindings' => $bindings,
		'policies' => $policies,
		'registration' => [
			'draft' => profile_configuration_codec_composition( 'Saved draft' ),
			'active_revision' => $revision,
			'enabled' => true,
			'history' => [ $revision ],
		],
	];
}

function profile_configuration_codec_catalogue_field( array $field, ?string $field_key = null, $role = null ): array {
	$field['field_key'] = $field_key ?? ( 'buddypress.' . $field['source']['field_id'] );
	$field['semantic_role'] = $role;
	$field['policy'] = [ 'canary' => 'CANARY_CATALOGUE_POLICY' ];
	return $field;
}

function profile_configuration_codec_catalogue( array $fields ): array {
	return [
		'configuration_revision' => 'CANARY_CONFIGURATION_REVISION',
		'native_signature' => 'CANARY_NATIVE_SIGNATURE',
		'catalogue_revision' => 'CANARY_CATALOGUE_REVISION',
		'fields' => $fields,
	];
}

function profile_configuration_codec_bind( array $bundle, array $field_map, array $catalogue, array $configuration ): array|WP_Error {
	return IARF_Profile_Configuration_Codec::bind( $bundle, $field_map, $catalogue, $configuration );
}

$source_configuration = profile_configuration_codec_configuration();
$source_field = profile_configuration_codec_catalogue_field( profile_configuration_codec_field( 11 ), 'profile.display_name', 'profile.display_name' );
$source_catalogue = profile_configuration_codec_catalogue( [
	'profile.display_name' => $source_field,
	'buddypress.99' => profile_configuration_codec_catalogue_field( profile_configuration_codec_field( 99 ) ),
] );
$composition = profile_configuration_codec_composition();
$exported = IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $composition );
profile_configuration_codec_assert( is_array( $exported ), 'The actual codec exports the synthetic configured field.' );
profile_configuration_codec_assert( 1 === $exported['schema_version'], 'Plain legacy bundles retain envelope version 1.' );
profile_configuration_codec_assert( $exported === IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $composition ), 'Export output is deterministic for the same input.' );
profile_configuration_codec_assert( [ 'schema_version', 'fields', 'registration_form' ] === array_keys( $exported ), 'Bundle top-level keys are exact.' );
profile_configuration_codec_assert( $composition === $exported['registration_form'], 'Portable registration composition is retained exactly.' );
profile_configuration_codec_assert( 1 === count( $exported['fields'] ), 'Only configuration-owned bindings are exported.' );
$exported_field = $exported['fields'][0];
profile_configuration_codec_assert( [ 'field_key', 'semantic_role', 'definition', 'policy' ] === array_keys( $exported_field ), 'Bundle field keys are exact.' );
profile_configuration_codec_assert( [ 'name', 'description', 'native_type', 'group', 'order', 'required', 'choices', 'visibility', 'member_types' ] === array_keys( $exported_field['definition'] ), 'Portable definition keys are exact.' );
profile_configuration_codec_assert( [ 'name', 'order' ] === array_keys( $exported_field['definition']['group'] ), 'Native group IDs are omitted.' );
profile_configuration_codec_assert( [ 'value', 'order', 'is_default' ] === array_keys( $exported_field['definition']['choices'][0] ), 'Native choice IDs and labels are omitted.' );
profile_configuration_codec_assert( false === $exported_field['definition']['required'] && 0 === $exported_field['definition']['order'] && 0 === $exported_field['definition']['group']['order'] && 0 === $exported_field['definition']['choices'][0]['order'], 'False required and zero orders are preserved.' );
profile_configuration_codec_assert( [ 'adult', '_none' ] === $exported_field['definition']['member_types'], 'Raw member-type tokens are preserved.' );
$extended_source_configuration = profile_configuration_codec_configuration();
$extended_source_configuration['schema_version'] = 2;
$extended_source_configuration['policies']['profile.display_name']['choice_labels'] = [ [ 'value' => 'public', 'label' => 'Visible to all' ] ];
$extended_source_configuration['policies']['profile.display_name']['presentation'] = [ 'widget' => 'select', 'width' => 'half' ];
$extended_export = IARF_Profile_Configuration_Codec::export( $extended_source_configuration, $source_catalogue, $composition );
profile_configuration_codec_assert( is_array( $extended_export ) && 2 === $extended_export['schema_version'] && $extended_source_configuration['policies']['profile.display_name'] === $extended_export['fields'][0]['policy'], 'Portable bundles use v2 whenever field policy extensions are present.' );
$v2_composition = profile_configuration_codec_composition();
$v2_composition['schema_version'] = 2;
$v2_composition['sections'][0]['items'][0]['selection'] = [ 'min' => 0, 'max' => 1 ];
$v2_composition['sections'][0]['items'][0]['presentation'] = [ 'width' => 'half' ];
$v2_composition['sections'][0]['items'][0]['when'] = [ 'item_id' => 'item-country', 'op' => 'not_answered' ];
$v2_composition['sections'][0]['items'][] = [
	'id' => 'item-country',
	'kind' => 'control',
	'control_key' => 'integration.country',
	'required' => false,
	'presentation' => [
		'width' => 'full',
		'choice_groups' => [
			[ 'title' => 'Europe', 'description' => 'Read [the guide](/europe/).', 'values' => [ 'PL', 'NL' ] ],
			[ 'title' => 'Elsewhere', 'description' => '', 'values' => [ 'US' ] ],
		],
		'choice_descriptions' => [
			[ 'value' => 'PL', 'description' => 'Poland' ],
			[ 'value' => 'NL', 'description' => 'See [the Netherlands](https://example.org/nl)' ],
		],
	],
];
$v2_export = IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $v2_composition );
profile_configuration_codec_assert( is_array( $v2_export ) && 2 === $v2_export['schema_version'] && $v2_composition === $v2_export['registration_form'], 'V2 registration rules and selection/presentation extensions round-trip in bundle v2.' );
$v2_null_selection = $v2_composition;
$v2_null_selection['sections'][0]['items'][0]['selection'] = null;
$v2_null_export = IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $v2_null_selection );
profile_configuration_codec_assert( is_array( $v2_null_export ) && null === $v2_null_export['registration_form']['sections'][0]['items'][0]['selection'], 'Explicit null selection clears round-trip as an empty V2 rule set.' );
$v2_bad_presentation = $v2_composition;
$v2_bad_presentation['sections'][0]['items'][0]['presentation'] = [ 'width' => 'half', 'widget' => 'select' ];
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $v2_bad_presentation ), 'profile_configuration_bundle_invalid' );
$v1_negative_composition = profile_configuration_codec_composition();
$v1_negative_composition['sections'][0]['items'][0]['when'] = [ 'item_id' => 'item-country', 'op' => 'not_answered' ];
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $v1_negative_composition ), 'profile_configuration_bundle_invalid' );
$conditional_composition = profile_configuration_codec_conditional_composition();
$conditional_export = IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $conditional_composition );
profile_configuration_codec_assert( is_array( $conditional_export ) && $conditional_composition === $conditional_export['registration_form'], 'Valid nested all/any and leaf conditions round-trip without being rewritten.' );
$export_json = json_encode( $exported, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
foreach ( [ 'CANARY_SOURCE_TOKEN', 'CANARY_GROUP_ID', 'CANARY_CHOICE_ID', 'CANARY_WP_USER_KEY', 'CANARY_MEMBER_VALUE', 'CANARY_FIELD_REVISION', 'CANARY_CONFIGURATION_REVISION', 'CANARY_NATIVE_SIGNATURE', 'CANARY_CATALOGUE_REVISION', 'CANARY_CATALOGUE_POLICY', 'source_token', 'wp_user_key', 'raw_value', 'field_revision' ] as $private_marker ) {
profile_configuration_codec_assert( ! str_contains( $export_json, $private_marker ), 'Export omits private/native property marker ' . $private_marker . '.' );
}
$mismatched_source_field = profile_configuration_codec_catalogue_field( profile_configuration_codec_field( 12 ), 'profile.display_name', 'profile.display_name' );
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, profile_configuration_codec_catalogue( [ 'profile.display_name' => $mismatched_source_field ] ), $composition ), 'profile_configuration_bundle_incompatible' );
$mismatched_role_field = profile_configuration_codec_catalogue_field( profile_configuration_codec_field( 11 ), 'profile.display_name', 'country' );
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, profile_configuration_codec_catalogue( [ 'profile.display_name' => $mismatched_role_field ] ), $composition ), 'profile_configuration_bundle_incompatible' );

// A bundle binds to a different Native field and different group/choice IDs by
// stable explicit mapping, while definition compatibility ignores layout IDs.
$target_field = profile_configuration_codec_field( 22, [
	'field_key' => 'buddypress.22',
	'group' => [ 'id' => 98, 'name' => 'Renamed group', 'order' => 17 ],
	'order' => 42,
	'choices' => [
		[ 'id' => 901, 'value' => 'public', 'label' => 'Different label', 'order' => 0, 'is_default' => true ],
		[ 'id' => 902, 'value' => 'members', 'label' => 'Different label', 'order' => 1, 'is_default' => false ],
	],
	'member_types' => [ '_none', 'adult' ],
]);
$target_catalogue = profile_configuration_codec_catalogue( [ 'buddypress.22' => $target_field ] );
$mislabelled_v2 = $v2_export;
$mislabelled_v2['schema_version'] = 1;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $mislabelled_v2, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ) ), 'profile_configuration_bundle_invalid' );
$mislabelled_policy_extension = $extended_export;
$mislabelled_policy_extension['schema_version'] = 1;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $mislabelled_policy_extension, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ) ), 'profile_configuration_bundle_invalid' );
$extended_bind = profile_configuration_codec_bind( $extended_export, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ) );
profile_configuration_codec_assert( is_array( $extended_bind ) && 2 === $extended_bind['schema_version'] && $extended_source_configuration['policies']['profile.display_name'] === $extended_bind['policies']['profile.display_name'], 'Binding a portable policy with choice extensions upgrades persisted configuration to v2 and retains its policy.' );
$current_configuration = profile_configuration_codec_configuration( null, true );
$bound = profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $target_catalogue, $current_configuration );
profile_configuration_codec_assert( is_array( $bound ), 'Bundle binds to a different Native root with matching portable definition.' );
$conditional_bind = profile_configuration_codec_bind( $conditional_export, [ 'profile.display_name' => 22 ], $target_catalogue, $current_configuration );
profile_configuration_codec_assert( is_array( $conditional_bind ) && $current_configuration['registration'] === $conditional_bind['registration'], 'Bind accepts conditional composition and preserves current registration state.' );
$grouped_bind = profile_configuration_codec_bind( $v2_export, [ 'profile.display_name' => 22 ], $target_catalogue, $current_configuration );
profile_configuration_codec_assert( is_array( $grouped_bind ), 'Bind accepts a composition whose presentation carries choice groups and descriptions.' );
$grouped_roundtrip = json_decode( (string) json_encode( $v2_export['registration_form'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), true );
profile_configuration_codec_assert( $v2_composition === $grouped_roundtrip, 'Choice groups and descriptions round-trip through the exported bundle as exact PHP shapes.' );
profile_configuration_codec_assert( [ 'provider' => 'buddypress', 'field_id' => 22, 'semantic_role' => 'profile.display_name' ] === $bound['bindings']['profile.display_name'], 'Explicit Native ID and bundle role are applied.' );
profile_configuration_codec_assert( $exported_field['policy'] === $bound['policies']['profile.display_name'], 'Bundle policy replaces policy for the selected stable key.' );
profile_configuration_codec_assert( $current_configuration['bindings']['profile.country'] === $bound['bindings']['profile.country'] && $current_configuration['policies']['profile.country'] === $bound['policies']['profile.country'], 'Unrelated bindings and policies are preserved.' );
profile_configuration_codec_assert( $current_configuration['registration'] === $bound['registration'], 'Draft, active state, enablement and history remain unchanged.' );

// Bad and incomplete field maps, ambiguous or missing roots, and existing
// binding collisions are rejected without exposing the rejected values.
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [], $target_catalogue, $current_configuration ), 'profile_configuration_bundle_invalid' );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => '22' ], $target_catalogue, $current_configuration ), 'profile_configuration_bundle_invalid' );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22, 'unexpected.key' => 23 ], $target_catalogue, $current_configuration ), 'profile_configuration_bundle_invalid' );
$missing_catalogue = profile_configuration_codec_catalogue( [] );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 404 ], $missing_catalogue, $current_configuration ), 'profile_configuration_bundle_incompatible' );
$ambiguous_catalogue = profile_configuration_codec_catalogue( [
	'first.alias' => profile_configuration_codec_field( 22 ),
	'second.alias' => profile_configuration_codec_field( 22 ),
] );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $ambiguous_catalogue, $current_configuration ), 'profile_configuration_bundle_incompatible' );
$wrong_existing_key = profile_configuration_codec_configuration( 33 );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $target_catalogue, $wrong_existing_key ), 'profile_configuration_bundle_incompatible' );
$other_key_bound_to_target = profile_configuration_codec_configuration( null );
$other_key_bound_to_target['bindings']['profile.alias'] = [ 'provider' => 'buddypress', 'field_id' => 22, 'semantic_role' => 'alias' ];
$other_key_bound_to_target['policies']['profile.alias'] = [];
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $target_catalogue, $other_key_bound_to_target ), 'profile_configuration_bundle_incompatible' );
$target_key_bound_to_other = profile_configuration_codec_configuration( 33 );
$target_key_bound_to_other['bindings']['profile.alias'] = [ 'provider' => 'buddypress', 'field_id' => 22, 'semantic_role' => 'alias' ];
$target_key_bound_to_other['policies']['profile.alias'] = [];
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $target_catalogue, $target_key_bound_to_other ), 'profile_configuration_bundle_incompatible' );

// Distinct bundle fields cannot be mapped onto the same native root.
$two_field_bundle = $exported;
$two_field = $exported_field;
$two_field['field_key'] = 'profile.alias';
$two_field['semantic_role'] = 'alias';
$two_field_bundle['fields'][] = $two_field;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $two_field_bundle, [ 'profile.display_name' => 22, 'profile.alias' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ) ), 'profile_configuration_bundle_invalid' );
$duplicate_role_bundle = $two_field_bundle;
$duplicate_role_bundle['fields'][1]['semantic_role'] = 'profile.display_name';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $duplicate_role_bundle, [ 'profile.display_name' => 22, 'profile.alias' => 23 ], $target_catalogue, profile_configuration_codec_configuration( null ) ), 'profile_configuration_bundle_invalid' );

// Every definition property that affects Native meaning/options must match.
$drift_cases = [
	'native_type' => 'textbox',
	'name' => 'Changed name',
	'description' => 'Changed description',
	'native_required' => true,
	'choices' => [ [ 'id' => 991, 'value' => 'open', 'label' => 'Open', 'order' => 0, 'is_default' => true ] ],
	'visibility' => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'allowed' ],
	'member_types' => [ 'adult' ],
];
foreach ( $drift_cases as $property => $value ) {
	$drift_field = profile_configuration_codec_field( 22, [ $property => $value ] );
	$drift_catalogue = profile_configuration_codec_catalogue( [ 'buddypress.22' => $drift_field ] );
	profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $drift_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_incompatible' );
}
$choice_order_drift = profile_configuration_codec_field( 22, [ 'choices' => [
	[ 'id' => 991, 'value' => 'public', 'label' => 'Public', 'order' => 1, 'is_default' => false ],
	[ 'id' => 992, 'value' => 'members', 'label' => 'Members', 'order' => 0, 'is_default' => true ],
] ] );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], profile_configuration_codec_catalogue( [ 'buddypress.22' => $choice_order_drift ] ), profile_configuration_codec_configuration() ), 'profile_configuration_bundle_incompatible' );
$default_drift = profile_configuration_codec_field( 22, [ 'choices' => [
	[ 'id' => 991, 'value' => 'public', 'label' => 'Public', 'order' => 0, 'is_default' => false ],
	[ 'id' => 992, 'value' => 'members', 'label' => 'Members', 'order' => 1, 'is_default' => true ],
] ] );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], profile_configuration_codec_catalogue( [ 'buddypress.22' => $default_drift ] ), profile_configuration_codec_configuration() ), 'profile_configuration_bundle_incompatible' );
$visibility_custom_drift = profile_configuration_codec_field( 22, [ 'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ] ] );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], profile_configuration_codec_catalogue( [ 'buddypress.22' => $visibility_custom_drift ] ), profile_configuration_codec_configuration() ), 'profile_configuration_bundle_incompatible' );
$null_member_types_bundle = $exported;
$null_member_types_bundle['fields'][0]['definition']['member_types'] = null;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $null_member_types_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_incompatible' );

// The actual Store validator rejects imported policy errors and the codec
// rejects invalid structure, semantic roles, unsafe JSON and size overflow.
$invalid_policy_bundle = $exported;
$invalid_policy_bundle['fields'][0]['policy']['unexpected'] = 'CANARY_POLICY';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $invalid_policy_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( 22 ) ), 'profile_configuration_bundle_invalid' );
$invalid_role_bundle = $exported;
$invalid_role_bundle['fields'][0]['semantic_role'] = 'Bad role';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $invalid_role_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$unknown_top_level_bundle = $exported;
$unknown_top_level_bundle['unexpected'] = 'CANARY_UNKNOWN';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $unknown_top_level_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$invalid_utf8_bundle = $exported;
$invalid_utf8_bundle['registration_form']['title'] = "CANARY\xFF";
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $invalid_utf8_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$nul_bundle = $exported;
$nul_bundle['registration_form']['title'] = "CANARY\0value";
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $nul_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$non_finite_bundle = $exported;
$non_finite_bundle['fields'][0]['policy']['validation']['min_number'] = INF;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $non_finite_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$object_bundle = $exported;
$object_bundle['registration_form']['sections'][0]['items'][0]['unexpected'] = (object) [ 'secret' => 'CANARY' ];
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $object_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$deep_bundle = $exported;
$deep_value = 'safe';
for ( $index = 0; $index < 34; $index++ ) {
	$deep_value = [ 'nested' => $deep_value ];
}
$deep_bundle['registration_form']['sections'][0]['items'][0]['deep'] = $deep_value;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $deep_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$large_bundle = $exported;
$large_bundle['registration_form']['title'] = str_repeat( 'x', 262145 );
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $large_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );

// Draft and imported composition items/conditions reject extra properties
// instead of silently retaining member, credential or Native values.
$item_canary_composition = $composition;
$item_canary_composition['sections'][0]['items'][0]['value'] = 'CANARY_MEMBER_VALUE';
$item_canary_composition['sections'][0]['items'][0]['raw_value'] = 'CANARY_RAW_MEMBER_VALUE';
$item_canary_composition['sections'][0]['items'][0]['password'] = 'CANARY_CREDENTIAL';
$item_canary_composition['sections'][0]['items'][0]['native_id'] = 987654;
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $item_canary_composition ), 'profile_configuration_bundle_invalid' );
$item_canary_bundle = $exported;
$item_canary_bundle['registration_form'] = $item_canary_composition;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $item_canary_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, $current_configuration ), 'profile_configuration_bundle_invalid' );

$condition_canary_composition = profile_configuration_codec_conditional_composition();
$condition_canary_composition['sections'][0]['items'][0]['when']['all'][0]['member_value'] = 'CANARY_MEMBER_VALUE';
$condition_canary_composition['sections'][0]['items'][0]['when']['all'][0]['native_id'] = 987654;
$condition_canary_composition['sections'][0]['items'][0]['when']['all'][0]['credential'] = 'CANARY_CREDENTIAL';
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $condition_canary_composition ), 'profile_configuration_bundle_invalid' );
$condition_canary_bundle = $conditional_export;
$condition_canary_bundle['registration_form'] = $condition_canary_composition;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $condition_canary_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, $current_configuration ), 'profile_configuration_bundle_invalid' );

$duplicate_choice_bundle = $exported;
$duplicate_choice_bundle['fields'][0]['definition']['choices'][1]['value'] = 'public';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $duplicate_choice_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$empty_choice_bundle = $exported;
$empty_choice_bundle['fields'][0]['definition']['choices'][0]['value'] = '';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $empty_choice_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );
$oversized_field_bundle = $exported;
$oversized_field_bundle['fields'] = [];
for ( $index = 0; $index < 101; $index++ ) {
	$field = $exported_field;
	$field['field_key'] = 'profile.field' . $index;
	$field['semantic_role'] = null;
	$oversized_field_bundle['fields'][] = $field;
}
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $oversized_field_bundle, [], $target_catalogue, profile_configuration_codec_configuration() ), 'profile_configuration_bundle_invalid' );

$invalid_current_configuration = profile_configuration_codec_configuration();
$invalid_current_configuration['registration']['enabled'] = 'true';
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $target_catalogue, $invalid_current_configuration ), 'profile_configuration_bundle_invalid' );

$unbound_composition = $composition;
$unbound_composition['sections'][0]['items'][0]['field_key'] = 'buddypress.123';
profile_configuration_codec_assert_error( IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, $unbound_composition ), 'profile_configuration_bundle_invalid' );
$unbound_bundle = $exported;
$unbound_bundle['registration_form'] = $unbound_composition;
profile_configuration_codec_assert_error( profile_configuration_codec_bind( $unbound_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, $current_configuration ), 'profile_configuration_bundle_invalid' );

// Root and portable bundle v3 carry a directory composition independently of
// the registration-form composition's own v1/v2 schema.
$directory_source_configuration = profile_configuration_codec_configuration();
$directory_source_configuration['schema_version'] = 3;
$directory_source_configuration['policies']['profile.display_name'] = [
	'enabled' => true,
	'archived' => false,
	'edit_contexts' => [ 'profile' ],
	'validation' => [ 'format' => 'native' ],
	'retired_choices' => [],
];
$directory_source_field = profile_configuration_codec_catalogue_field(
	profile_configuration_codec_field( 11, [
		'member_types' => [],
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
	] ),
	'profile.display_name',
	'profile.display_name'
);
$directory_source_field['policy'] = [ 'enabled' => true, 'archived' => false, 'retired_choices' => [] ];
$directory_source_catalogue = profile_configuration_codec_catalogue( [ 'profile.display_name' => $directory_source_field ] );
$directory_composition = IARF_Directory_Configuration::empty();
$directory_composition['filters'][] = [ 'field_key' => 'profile.display_name', 'label' => 'Visibility' ];
$directory_composition['details'][] = [ 'field_key' => 'profile.display_name', 'label' => '', 'icon' => 'tag' ];
$directory_composition['summary_field'] = 'profile.display_name';
$directory_composition['member_types'][] = [ 'slug' => 'adult', 'label' => '' ];
$directory_source_configuration['directory'] = $directory_composition;
$directory_registry = [ [ 'id' => 'adult', 'label' => 'Adult' ] ];
$directory_bundle = IARF_Profile_Configuration_Codec::export( $directory_source_configuration, $directory_source_catalogue, $composition, $directory_registry );
profile_configuration_codec_assert( is_array( $directory_bundle ) && 3 === $directory_bundle['schema_version'], 'Portable directory compositions use bundle schema v3.' );
profile_configuration_codec_assert( $directory_composition === $directory_bundle['directory'], 'Bundle v3 preserves the exact directory composition.' );
profile_configuration_codec_assert( in_array( 'profile.display_name', IARF_Directory_Configuration::references( $directory_bundle['directory'] ), true ), 'Directory references use portable stable field keys.' );
$directory_only_bundle = IARF_Profile_Configuration_Codec::export( $directory_source_configuration, $directory_source_catalogue, null, $directory_registry );
profile_configuration_codec_assert( is_array( $directory_only_bundle ) && 3 === $directory_only_bundle['schema_version'] && null === $directory_only_bundle['registration_form'], 'A directory-only v3 bundle explicitly carries a null registration form.' );
profile_configuration_codec_assert_error(
	IARF_Profile_Configuration_Codec::export( $source_configuration, $source_catalogue, null ),
	'profile_configuration_bundle_invalid'
);
$v1_null_form_bundle = $exported;
$v1_null_form_bundle['registration_form'] = null;
profile_configuration_codec_assert_error(
	profile_configuration_codec_bind( $v1_null_form_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ) ),
	'profile_configuration_bundle_invalid'
);
$v2_null_form_bundle = $v2_export;
$v2_null_form_bundle['registration_form'] = null;
profile_configuration_codec_assert_error(
	profile_configuration_codec_bind( $v2_null_form_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ) ),
	'profile_configuration_bundle_invalid'
);
$malformed_v3_form_bundle = $directory_only_bundle;
$malformed_v3_form_bundle['registration_form'] = [ 'schema_version' => 1 ];
profile_configuration_codec_assert_error(
	profile_configuration_codec_bind( $malformed_v3_form_bundle, [ 'profile.display_name' => 22 ], $target_catalogue, profile_configuration_codec_configuration( null ), $directory_registry ),
	'profile_configuration_bundle_invalid'
);
$directory_target_field = profile_configuration_codec_catalogue_field(
	profile_configuration_codec_field( 22, [
		'member_types' => [],
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
	] )
);
$directory_target_catalogue = profile_configuration_codec_catalogue( [ 'buddypress.22' => $directory_target_field ] );
$preserved_form_configuration = profile_configuration_codec_configuration( null );
$preserved_form_configuration['schema_version'] = 3;
$preserved_form_configuration['directory'] = IARF_Directory_Configuration::empty();
$preserved_form = $preserved_form_configuration['registration']['draft'];
$directory_only_bound = IARF_Profile_Configuration_Codec::bind(
	$directory_only_bundle,
	[ 'profile.display_name' => 22 ],
	$directory_target_catalogue,
	$preserved_form_configuration,
	$directory_registry
);
profile_configuration_codec_assert( is_array( $directory_only_bound ) && $preserved_form === $directory_only_bound['registration']['draft'], 'Codec binding preserves current registration sections when the bundle form is null.' );
$directory_bound = IARF_Profile_Configuration_Codec::bind(
	$directory_bundle,
	[ 'profile.display_name' => 22 ],
	$directory_target_catalogue,
	profile_configuration_codec_configuration( null ),
	$directory_registry
);
profile_configuration_codec_assert( is_array( $directory_bound ) && 3 === $directory_bound['schema_version'], 'Import promotes the root config to v3.' );
profile_configuration_codec_assert( 22 === $directory_bound['bindings']['profile.display_name']['field_id'] && $directory_composition === $directory_bound['directory'], 'Import locally remaps Native IDs while retaining directory stable keys.' );
profile_configuration_codec_assert( 1 === $directory_bound['registration']['draft']['schema_version'], 'Root v3 does not change registration composition schema v1.' );
profile_configuration_codec_assert_error(
	IARF_Profile_Configuration_Codec::bind( $directory_bundle, [ 'profile.display_name' => 22 ], $directory_target_catalogue, profile_configuration_codec_configuration( null ) ),
	'profile_configuration_bundle_incompatible'
);
$missing_directory_type = $directory_registry;
$missing_directory_type[0]['id'] = 'staff';
profile_configuration_codec_assert_error(
	IARF_Profile_Configuration_Codec::bind( $directory_bundle, [ 'profile.display_name' => 22 ], $directory_target_catalogue, profile_configuration_codec_configuration( null ), $missing_directory_type ),
	'profile_configuration_bundle_incompatible'
);
$unbound_directory_bundle = $directory_bundle;
$unbound_directory_bundle['directory']['filters'][0]['field_key'] = 'profile.unbound';
profile_configuration_codec_assert_error(
	IARF_Profile_Configuration_Codec::bind( $unbound_directory_bundle, [ 'profile.display_name' => 22 ], $directory_target_catalogue, profile_configuration_codec_configuration( null ), $directory_registry ),
	'profile_configuration_bundle_invalid'
);
$root_three_current = profile_configuration_codec_configuration( null );
$root_three_current['schema_version'] = 3;
$root_three_current['directory'] = IARF_Directory_Configuration::empty();
$legacy_import_into_three = profile_configuration_codec_bind( $exported, [ 'profile.display_name' => 22 ], $target_catalogue, $root_three_current );
profile_configuration_codec_assert( is_array( $legacy_import_into_three ) && 3 === $legacy_import_into_three['schema_version'], 'Legacy bundle import never downgrades a root schema v3 configuration.' );
profile_configuration_codec_assert( $root_three_current['directory'] === $legacy_import_into_three['directory'], 'Legacy bundle import preserves an existing v3 directory.' );

echo 'Profile configuration codec tests passed (' . $codec_assertions . " assertions).\n";
