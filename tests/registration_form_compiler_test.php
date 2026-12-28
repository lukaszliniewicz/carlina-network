<?php
/**
 * Focused synthetic acceptance fixture for the inactive registration compiler.
 * Run with: php tests/registration_form_compiler_test.php
 */

define( 'ABSPATH', __DIR__ );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private $data;

		public function __construct( string $code = '', string $message = '', $data = null ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-registration-form-compiler.php';

function compiler_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function compiler_expect_error( $result, string $message, string $code = 'registration_form_invalid' ): void {
	compiler_assert( is_wp_error( $result ), 'Expected WP_Error: ' . $message );
	compiler_assert( $code === $result->get_error_code(), 'Unexpected error code for: ' . $message );
	$data = $result->get_error_data();
	compiler_assert( is_array( $data ) && 400 === ( $data['status'] ?? null ) && is_array( $data['errors'] ?? null ), 'Error data must use the generic 400 response shape.' );
	compiler_assert( in_array( $message, $data['errors'], true ), 'Expected generic error message: ' . $message );
}

function compiler_field( string $key, string $kind = 'text', array $overrides = [] ): array {
	$field = [
		'field_key' => $key,
		'source' => [ 'provider' => 'buddypress', 'field_id' => 1000 + strlen( $key ), 'native_storage_key' => 'private-' . $key ],
		'semantic_role' => 'private-role-' . $key,
		'name' => 'Native ' . $key,
		'description' => 'Native help for ' . $key,
		'kind' => $kind,
		'native_required' => false,
		'choices' => [],
		'member_types' => [],
		'policy' => [
			'enabled' => true,
			'archived' => false,
			'edit_contexts' => [ 'registration' ],
			'validation' => [ 'format' => 'native' ],
		],
	];
	return array_replace( $field, $overrides );
}

function compiler_catalogue( array $fields = [] ): array {
	return [
		'configuration_revision' => 'configuration-revision-1',
		'native_signature' => 'native-signature-1',
		'catalogue_revision' => 'catalogue-revision-1',
		'fields' => $fields,
	];
}

function compiler_account_items(): array {
	return [
		[ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
		[ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
		[ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
		[ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
	];
}

function compiler_profile_item( string $id, string $field_key, array $attributes = [] ): array {
	return array_replace( [ 'id' => $id, 'kind' => 'profile', 'field_key' => $field_key, 'required' => false ], $attributes );
}

function compiler_form( array $extra_items = [], ?array $sections = null ): array {
	if ( null === $sections ) {
		$sections = [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => array_merge( $extra_items, compiler_account_items() ) ] ];
	}
	return [ 'schema_version' => 1, 'form_key' => 'main', 'title' => 'Register', 'description' => '', 'sections' => $sections ];
}

function compiler_control_definition( string $kind, array $choices = [] ): array {
	return [ 'kind' => $kind, 'label' => 'Control ' . $kind, 'help' => 'Control help', 'choices' => $choices ];
}

function compiler_derived_control_definition( string $kind, array $choices, array $profile_outputs, string $output_revision ): array {
	return array_merge( compiler_control_definition( $kind, $choices ), [ 'profile_outputs' => $profile_outputs, 'output_revision' => $output_revision ] );
}

function compiler_canonicalize_for_test( array $value ): array {
	if ( array_is_list( $value ) ) {
		return array_map( static fn( $child ) => is_array( $child ) ? compiler_canonicalize_for_test( $child ) : $child, $value );
	}
	ksort( $value, SORT_STRING );
	$output = [];
	foreach ( $value as $key => $child ) {
		$output[ $key ] = is_array( $child ) ? compiler_canonicalize_for_test( $child ) : $child;
	}
	return $output;
}

function compiler_rehash_schema( array $schema ): array {
	unset( $schema['revision'] );
	$json = json_encode( compiler_canonicalize_for_test( $schema ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	if ( ! is_string( $json ) ) {
		throw new RuntimeException( 'Unable to encode compiler schema fixture.' );
	}
	$schema['revision'] = hash( 'sha256', $json );
	return $schema;
}

function compiler_registry(): array {
	return [
		'choice_sources' => [
			'countries' => [ 'Japan', 'Poland' ],
			'colour-subset' => [ 'blue', 'red' ],
			'unused-source' => [ 'unused-private-source-value' ],
		],
		'controls' => [
			'toggle' => compiler_control_definition( 'boolean' ),
			'number' => compiler_control_definition( 'number' ),
			'single' => compiler_control_definition( 'single_choice', [ 'yes', 'no' ] ),
			'multi' => compiler_control_definition( 'multi_choice', [ 'org', 'individual' ] ),
			'unused-control' => [ 'kind' => 'text', 'label' => 'Unused private registry definition', 'help' => '', 'choices' => [] ],
		],
		'consents' => [ 'privacy' => [ 'label' => 'Privacy consent', 'help' => 'Privacy help' ] ],
	];
}

function compiler_find_item( array $compiled, string $id ): array {
	foreach ( $compiled['sections'] as $section ) {
		foreach ( $section['items'] as $item ) {
			if ( $item['id'] === $id ) {
				return $item;
			}
		}
	}
	throw new RuntimeException( 'Missing compiled item ' . $id );
}

function compiler_error_values( WP_Error $error ): array {
	$data = $error->get_error_data();
	return array_values( $data['errors'] ?? [] );
}

$compiler = new IARF_Registration_Form_Compiler();
$registry = compiler_registry();
$catalogue = compiler_catalogue( [
	'profile-text' => compiler_field( 'profile-text' ),
	'private-text' => compiler_field( 'private-text', 'text', [ 'name' => 'Private source label' ] ),
	'native-choice' => compiler_field( 'native-choice', 'single_choice', [ 'choices' => [ [ 'value' => 'red', 'label' => 'Red label' ], [ 'value' => 'blue', 'label' => 'Blue label' ], [ 'value' => 'green', 'label' => 'Green label' ] ] ] ),
	'multi-field' => compiler_field( 'multi-field', 'multi_choice', [ 'choices' => [ [ 'value' => 'org', 'label' => 'Organization' ], [ 'value' => 'individual', 'label' => 'Individual' ] ] ] ),
	'number-field' => compiler_field( 'number-field', 'number' ),
	'date-field' => compiler_field( 'date-field', 'date' ),
	'disabled-field' => compiler_field( 'disabled-field', 'text', [ 'policy' => [ 'enabled' => false, 'archived' => false, 'edit_contexts' => [ 'registration' ], 'validation' => [ 'format' => 'native' ] ] ] ),
	'archived-field' => compiler_field( 'archived-field', 'text', [ 'policy' => [ 'enabled' => true, 'archived' => true, 'edit_contexts' => [ 'registration' ], 'validation' => [ 'format' => 'native' ] ] ] ),
	'admin-field' => compiler_field( 'admin-field', 'text', [ 'policy' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'admin' ], 'validation' => [ 'format' => 'native' ] ] ] ),
	'unsupported-field' => compiler_field( 'unsupported-field', 'file' ),
	'restricted-field' => compiler_field( 'restricted-field', 'text', [ 'member_types' => [ 'staff' ] ] ),
	'untyped-field' => compiler_field( 'untyped-field', 'text', [ 'member_types' => [ 'null' ] ] ),
	'no-members-field' => compiler_field( 'no-members-field', 'text', [ 'member_types' => [ '_none' ] ] ),
] );

// Deterministic whitelisted projection, source immutability, choice semantics, and account ordering.
$projection_form = compiler_form( [
	compiler_profile_item( 'private-profile-item', 'private-text', [ 'choice_source' => 'countries', 'widget' => 'country_picker' ] ),
	compiler_profile_item( 'native-choice-item', 'native-choice', [ 'choice_source' => 'colour-subset' ] ),
	compiler_profile_item( 'multi-choice-item', 'multi-field' ),
	[ 'id' => 'privacy-item', 'kind' => 'consent', 'consent_key' => 'privacy' ],
	[ 'id' => 'toggle-item', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ],
] );
$registry_reordered = $registry;
$registry_reordered['choice_sources'] = array_reverse( $registry_reordered['choice_sources'], true );
$registry_reordered['controls'] = array_reverse( $registry_reordered['controls'], true );
$registry_reordered['consents'] = array_reverse( $registry_reordered['consents'], true );
$before = serialize( [ $projection_form, $catalogue, $registry ] );
$projection = $compiler->compile( $projection_form, $catalogue, $registry );
compiler_assert( ! is_wp_error( $projection ), 'The supported composition should compile.' );
compiler_assert( $projection === $compiler->compile( $projection_form, $catalogue, $registry_reordered ), 'Registry map insertion order must not affect compiled identity or output.' );
$unused_registry_changed = $registry;
$unused_registry_changed['choice_sources']['unused-source'] = [ 'changed-unused-value' ];
$unused_registry_changed['controls']['unused-control']['label'] = 'Changed unused label';
compiler_assert( $projection === $compiler->compile( $projection_form, $catalogue, $unused_registry_changed ), 'Unreferenced registry definitions must not enter compiled identity.' );
$used_registry_changed = $registry;
$used_registry_changed['controls']['toggle']['help'] = 'Changed used control help';
$changed_used_projection = $compiler->compile( $projection_form, $catalogue, $used_registry_changed );
compiler_assert( ! is_wp_error( $changed_used_projection ) && $projection['revision'] !== $changed_used_projection['revision'], 'A referenced registry definition must enter compiled identity.' );
compiler_assert( $before === serialize( [ $projection_form, $catalogue, $registry ] ), 'Compilation must preserve composition, catalogue, and registry arrays.' );
compiler_assert( [ 'schema_version', 'form_key', 'title', 'description', 'revision', 'catalogue_revision', 'sections' ] === array_keys( $projection ), 'Compiled root keys must be exact.' );
compiler_assert( 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $projection['revision'] ), 'Revision must be a SHA-256 hex digest.' );
$unused_derived_registry = $registry;
$unused_derived_registry['controls']['unused-control'] = compiler_derived_control_definition( 'text', [], [ 'missing.optional.output' ], 'unused-v1' );
compiler_assert( $projection === $compiler->compile( $projection_form, $catalogue, $unused_derived_registry ), 'Unused output declarations do not change the public schema or its revision.' );
compiler_assert( [] === $compiler->profile_outputs( $projection, $catalogue, $unused_derived_registry ), 'The helper returns only output declarations used by this schema.' );
$private_json = json_encode( $projection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
compiler_assert( ! str_contains( $private_json, 'native_storage_key' ) && ! str_contains( $private_json, 'private-role-' ) && ! str_contains( $private_json, 'unused-private-source-value' ) && ! str_contains( $private_json, 'Unused private registry definition' ), 'Private catalogue properties and unused registry entries must not enter the public projection.' );
$profile_projection = compiler_find_item( $projection, 'private-profile-item' );
compiler_assert( 'text' === $profile_projection['value_kind'] && 'country_picker' === $profile_projection['widget'], 'Text country choices must not convert the native storage kind.' );
compiler_assert( [ [ 'value' => 'Japan', 'label' => 'Japan' ], [ 'value' => 'Poland', 'label' => 'Poland' ] ] === $profile_projection['choices'], 'Registered text choices must become registration-only value/label pairs.' );
$account_email_projection = compiler_find_item( $projection, 'account-email' );
$account_password_projection = compiler_find_item( $projection, 'account-password' );
$account_username_projection = compiler_find_item( $projection, 'account-username' );
$account_confirm_projection = compiler_find_item( $projection, 'account-confirm' );
compiler_assert( [ 'email', true, [ 'format' => 'email' ] ] === [ $account_email_projection['value_kind'], $account_email_projection['required'], $account_email_projection['constraints'] ], 'Email must be protected, required, and advertise only email format.' );
compiler_assert( [ 'password', true, [ 'min_length' => 8 ] ] === [ $account_password_projection['value_kind'], $account_password_projection['required'], $account_password_projection['constraints'] ], 'Password must advertise the fixed minimum length of eight.' );
compiler_assert( [ 'text', true, [] ] === [ $account_username_projection['value_kind'], $account_username_projection['required'], $account_username_projection['constraints'] ] && [ 'password', true, [] ] === [ $account_confirm_projection['value_kind'], $account_confirm_projection['required'], $account_confirm_projection['constraints'] ], 'Username and confirmation inputs must remain required and have no defaults or extra constraints.' );
$native_projection = compiler_find_item( $projection, 'native-choice-item' );
compiler_assert( [ [ 'value' => 'red', 'label' => 'red' ], [ 'value' => 'blue', 'label' => 'blue' ] ] === $native_projection['choices'], 'Restricted native choices must retain native order and use source labels.' );
$default_native = $compiler->compile( compiler_form( [ compiler_profile_item( 'native-default-item', 'native-choice' ) ] ), $catalogue, $registry );
compiler_assert( ! is_wp_error( $default_native ) && [ [ 'value' => 'red', 'label' => 'Red label' ], [ 'value' => 'blue', 'label' => 'Blue label' ], [ 'value' => 'green', 'label' => 'Green label' ] ] === compiler_find_item( $default_native, 'native-default-item' )['choices'], 'Native choices and their labels must remain in native order without a registry source.' );
$extended_field = compiler_field( 'extended-text', 'text' );
$extended_policy = array_merge( $extended_field['policy'], [
	'choice_source' => [ 'kind' => 'fixed', 'options' => [ [ 'value' => 'DE', 'label' => 'German source label' ] ] ],
	'choice_labels' => [ [ 'value' => 'DE', 'label' => 'Germany' ] ],
	'presentation' => [ 'widget' => 'select', 'width' => 'half' ],
] );
$extended_field = ( new IARF_Profile_Choice_Policy() )->apply( $extended_field, $extended_policy, new IARF_Profile_Choice_Sources() );
compiler_assert( ! is_wp_error( $extended_field ), 'A source-backed text field may be projected before registration compilation.' );
$extended_compiled = $compiler->compile( compiler_form( [ compiler_profile_item( 'extended-item', 'extended-text' ) ] ), compiler_catalogue( [ 'extended-text' => $extended_field ] ), $registry );
$extended_item = ! is_wp_error( $extended_compiled ) ? compiler_find_item( $extended_compiled, 'extended-item' ) : [];
compiler_assert( ! is_wp_error( $extended_compiled ) && 'text' === $extended_item['value_kind'] && 'select' === $extended_item['widget'] && [ [ 'value' => 'DE', 'label' => 'Germany' ] ] === $extended_item['choices'], 'Compilation must apply effective choice labels and widget values while preserving the text storage kind.' );
compiler_assert( [ 'schema_version', 'form_key', 'title', 'description', 'revision', 'catalogue_revision', 'sections' ] === array_keys( $extended_compiled ) && [ 'id', 'kind', 'key', 'value_kind', 'label', 'help', 'required', 'native_required', 'when', 'required_when', 'widget', 'choices', 'constraints' ] === array_keys( $extended_item ), 'Choice-policy compilation must preserve the existing v1 root/item key contract without adding presentation width.' );
foreach ( $projection['sections'][0]['items'] as $item ) {
	compiler_assert( [ 'id', 'kind', 'key', 'value_kind', 'label', 'help', 'required', 'native_required', 'when', 'required_when', 'widget', 'choices', 'constraints' ] === array_keys( $item ), 'Compiled item keys must be exact.' );
}

// A searchable list from the shared country catalogue compiles as the country
// picker, so the browser can show the names in the reader's language. A field
// presentation must not turn the item's country picker off; stored values stay.
$country_choices = [ [ 'value' => 'Japan', 'label' => 'Japan' ], [ 'value' => 'Poland', 'label' => 'Poland' ] ];
$country_field = static function ( array $presentation, array $source = [ 'kind' => 'catalogue', 'key' => 'core.countries' ] ) use ( $country_choices ): array {
	$field = compiler_field( 'iarf.country', 'text', [ 'choices' => $country_choices, 'presentation' => $presentation ] );
	$field['policy'] = array_merge( $field['policy'], [ 'choice_source' => $source, 'presentation' => $presentation ] );
	return $field;
};
$country_widget = static function ( array $field, array $attributes = [] ) use ( $compiler, $registry ) {
	$compiled = $compiler->compile( compiler_form( [ compiler_profile_item( 'country-item', 'iarf.country', $attributes ) ] ), compiler_catalogue( [ 'iarf.country' => $field ] ), $registry );
	return is_wp_error( $compiled ) ? $compiled->get_error_code() : compiler_find_item( $compiled, 'country-item' );
};
$searchable_country = $country_widget( $country_field( [ 'widget' => 'searchable_select', 'width' => 'half' ] ) );
compiler_assert( is_array( $searchable_country ) && 'country_picker' === $searchable_country['widget'] && $country_choices === $searchable_country['choices'], 'A searchable field drawing on the country catalogue must compile as the country picker with its stored values.' );
foreach ( [ [ 'widget' => 'searchable_select', 'width' => 'half' ], [ 'width' => 'half' ] ] as $presentation ) {
	$asked = $country_widget( $country_field( $presentation ), [ 'widget' => 'country_picker', 'choice_source' => 'countries' ] );
	compiler_assert( is_array( $asked ) && 'country_picker' === $asked['widget'] && $country_choices === $asked['choices'], 'A field presentation must not replace the item\'s country picker: ' . json_encode( $presentation ) );
}
$plain_country = $country_widget( $country_field( [ 'widget' => 'select', 'width' => 'half' ] ) );
compiler_assert( is_array( $plain_country ) && 'select' === $plain_country['widget'], 'A plain dropdown chosen for countries must stay a plain dropdown.' );
$other_list = $country_widget( $country_field( [ 'widget' => 'searchable_select' ], [ 'kind' => 'fixed', 'options' => $country_choices ] ) );
compiler_assert( is_array( $other_list ) && 'searchable_select' === $other_list['widget'], 'A searchable list from another source must stay a searchable list.' );
$evaluation = $compiler->evaluate( $projection, [] );
compiler_assert( ! is_wp_error( $evaluation ), 'Compiled account controls may appear in any composition order.' );
compiler_assert( [ 'visible_item_ids', 'allowed_profile_keys', 'required_profile_keys', 'required_control_keys', 'required_consent_keys', 'consent_keys' ] === array_keys( $evaluation ), 'Evaluation keys must be exact.' );
compiler_assert( [ 'private-text', 'native-choice', 'multi-field' ] === $evaluation['allowed_profile_keys'] && [ 'privacy' ] === $evaluation['consent_keys'], 'Evaluation output must preserve composition order and public key scope.' );

// A required, unconditional registered control may provide eligible profile
// outputs without changing Native required flags or exposing those fields.
$derived_catalogue = compiler_catalogue( [
	'iarf.organisation' => compiler_field( 'iarf.organisation', 'single_choice', [ 'native_required' => true, 'choices' => [ [ 'value' => 'IARF', 'label' => 'IARF' ], [ 'value' => 'Other', 'label' => 'Other' ] ] ] ),
	'iarf.chapter' => compiler_field( 'iarf.chapter', 'single_choice', [ 'native_required' => true, 'choices' => [ [ 'value' => 'Europe', 'label' => 'Europe' ], [ 'value' => 'Asia', 'label' => 'Asia' ] ] ] ),
] );
$derived_registry = $registry;
$derived_registry['controls']['iarf.membership'] = compiler_derived_control_definition( 'single_choice', [ 'individual', 'invited' ], [ 'iarf.organisation', 'iarf.chapter' ], 'membership-v1' );
$derived_form = compiler_form( [ [ 'id' => 'membership-control', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => true ] ] );
$derived_inputs_before = serialize( [ $derived_form, $derived_catalogue, $derived_registry ] );
$derived_schema = $compiler->compile( $derived_form, $derived_catalogue, $derived_registry );
compiler_assert( ! is_wp_error( $derived_schema ), 'A required two-output control covers eligible Native-required fields.' );
if ( is_wp_error( $derived_schema ) ) {
	throw new RuntimeException( 'Valid two-output fixture unexpectedly failed to compile.' );
}
compiler_assert( [ 'schema_version', 'form_key', 'title', 'description', 'revision', 'catalogue_revision', 'integration_revision', 'sections' ] === array_keys( $derived_schema ), 'Used output declarations add exactly one optional public revision field.' );
compiler_assert( 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $derived_schema['integration_revision'] ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $derived_schema['revision'] ), 'Integration and schema revisions are SHA-256 values.' );
$derived_outputs = $compiler->profile_outputs( $derived_schema, $derived_catalogue, $derived_registry );
compiler_assert( ! is_wp_error( $derived_outputs ) && [ 'iarf.membership' => [ 'iarf.organisation', 'iarf.chapter' ] ] === $derived_outputs, 'The helper returns ordered outputs for the control used by this schema.' );
if ( is_wp_error( $derived_outputs ) ) {
	throw new RuntimeException( 'Valid output fixture unexpectedly failed projection.' );
}
compiler_assert( [ 'iarf.organisation', 'iarf.chapter' ] === array_values( $derived_outputs['iarf.membership'] ) && true === $derived_catalogue['fields']['iarf.organisation']['native_required'] && true === $derived_catalogue['fields']['iarf.chapter']['native_required'], 'Derived coverage preserves output order and Native-required flags.' );
$derived_json = json_encode( $derived_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
compiler_assert( ! str_contains( $derived_json, 'iarf.organisation' ) && ! str_contains( $derived_json, 'iarf.chapter' ) && ! str_contains( $derived_json, 'profile_outputs' ) && ! str_contains( $derived_json, 'output_revision' ), 'The compiled schema exposes no output field mapping or registry declaration.' );
compiler_assert( $derived_inputs_before === serialize( [ $derived_form, $derived_catalogue, $derived_registry ] ), 'Compilation and output projection do not mutate their inputs.' );
$labelled_registry = $derived_registry;
$labelled_registry['controls']['iarf.membership']['choices'] = [
	[ 'value' => 'individual', 'label' => 'Individual member' ],
	[ 'value' => 'invited', 'label' => 'Guest / Invited' ],
];
$labelled_schema = $compiler->compile( $derived_form, $derived_catalogue, $labelled_registry );
compiler_assert( ! is_wp_error( $labelled_schema ) && compiler_find_item( $labelled_schema, 'membership-control' )['choices'] === $labelled_registry['controls']['iarf.membership']['choices'], 'Controls retain explicit stable values and readable labels.' );
compiler_assert( $compiler->profile_outputs( $labelled_schema, $derived_catalogue, $labelled_registry ) === $derived_outputs, 'Labelled controls retain the same private output map.' );
foreach ( [
	[ [ 'value' => 'individual', 'label' => 'Individual', 'secret' => 'CANARY' ] ],
	[ [ 'value' => 'individual', 'label' => 'Individual' ], 'invited' ],
	[ [ 'value' => 'individual', 'label' => 'One' ], [ 'value' => 'individual', 'label' => 'Two' ] ],
] as $bad_choices ) {
	$bad_labelled_registry = $labelled_registry;
	$bad_labelled_registry['controls']['iarf.membership']['choices'] = $bad_choices;
	compiler_expect_error( $compiler->compile( $derived_form, $derived_catalogue, $bad_labelled_registry ), 'This integration is unavailable.' );
}
$derived_evaluation = $compiler->evaluate( $derived_schema, [] );
compiler_assert( ! is_wp_error( $derived_evaluation ) && [ 'iarf.membership' ] === $derived_evaluation['required_control_keys'] && [] === $derived_evaluation['allowed_profile_keys'], 'The required control remains an input while derived profile keys stay out of the public form.' );
$refusal_message = "Answers the integration refuses together must be in one set of answers that can't be chosen together.";
$refusal_registry = $derived_registry;
$refusal_registry['controls']['iarf.membership']['reject_when'] = [
	[ 'all' => [
		[ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => 'individual' ],
		[ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => 'invited' ],
	] ],
];
$refusal_form = compiler_form( [
	[ 'id' => 'membership-control', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => true, 'selection' => [ 'exclusive_groups' => [ [ 'individual', 'invited' ] ] ] ],
] );
$refusal_form['schema_version'] = 2;
compiler_assert( ! is_wp_error( $compiler->compile( $refusal_form, $derived_catalogue, $refusal_registry, [], true ) ), 'A same-control refusal covered by one exclusive set compiles strictly.' );
$uncovered_form = $refusal_form;
$uncovered_form['sections'][0]['items'][0]['selection'] = [ 'exclusive_groups' => [] ];
$uncovered_error = $compiler->compile( $uncovered_form, $derived_catalogue, $refusal_registry, [], true );
compiler_expect_error( $uncovered_error, $refusal_message );
compiler_assert( isset( $uncovered_error->get_error_data()['errors']['membership-control'] ), 'An uncovered refusal is reported on the producer item.' );
$uncovered_schema = $compiler->compile( $uncovered_form, $derived_catalogue, $refusal_registry );
compiler_assert( ! is_wp_error( $uncovered_schema ), 'The live form compiles leniently, so a newer rule never takes a published form down.' );
compiler_assert( ! is_wp_error( $compiler->profile_outputs( $uncovered_schema, $derived_catalogue, $refusal_registry ) ), 'Lenient profile outputs do not apply the coverage rule.' );
compiler_assert( is_wp_error( $compiler->profile_outputs( $uncovered_schema, $derived_catalogue, $refusal_registry, [], true ) ), 'Strict profile outputs apply the coverage rule.' );
$v1_refusal_form = $uncovered_form;
$v1_refusal_form['schema_version'] = 1;
unset( $v1_refusal_form['sections'][0]['items'][0]['selection'] );
compiler_assert( ! is_wp_error( $compiler->compile( $v1_refusal_form, $derived_catalogue, $refusal_registry, [], true ) ), 'V1 compositions are not checked against integration refusals.' );
$mixed_refusal_registry = $derived_registry;
$mixed_refusal_registry['controls']['iarf.membership']['reject_when'] = [
	[ 'all' => [
		[ 'control_key' => 'iarf.membership', 'op' => 'contains', 'value' => 'individual' ],
		[ 'control_key' => 'single', 'op' => 'equals', 'value' => 'yes' ],
	] ],
];
$mixed_refusal_form = compiler_form( [
	[ 'id' => 'membership-control', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => true ],
	[ 'id' => 'single-control', 'kind' => 'control', 'control_key' => 'single', 'required' => false ],
] );
$mixed_refusal_form['schema_version'] = 2;
compiler_assert( ! is_wp_error( $compiler->compile( $mixed_refusal_form, $derived_catalogue, $mixed_refusal_registry, [], true ) ), 'Refusals that mention another control are not required to appear in the producer exclusive sets.' );
$version_drift_registry = $derived_registry;
$version_drift_registry['controls']['iarf.membership']['output_revision'] = 'membership-v2';
$version_drift_schema = $compiler->compile( $derived_form, $derived_catalogue, $version_drift_registry );
compiler_assert( ! is_wp_error( $version_drift_schema ), 'A changed output version still compiles.' );
if ( is_wp_error( $version_drift_schema ) ) {
	throw new RuntimeException( 'Version drift fixture unexpectedly failed to compile.' );
}
compiler_assert( $derived_schema['integration_revision'] !== $version_drift_schema['integration_revision'] && $derived_schema['revision'] !== $version_drift_schema['revision'], 'Changing a used producer version changes both integration and schema revisions.' );
compiler_expect_error( $compiler->profile_outputs( $derived_schema, $derived_catalogue, $version_drift_registry ), 'Registration form is invalid.', 'registration_schema_invalid' );
$stale_catalogue = $derived_catalogue;
$stale_catalogue['catalogue_revision'] = 'catalogue-revision-stale';
compiler_expect_error( $compiler->profile_outputs( $derived_schema, $stale_catalogue, $derived_registry ), 'Registration form is invalid.', 'registration_schema_invalid' );
$reordered_derived_registry = $derived_registry;
$reordered_derived_registry['controls'] = array_reverse( $reordered_derived_registry['controls'], true );
compiler_assert( $derived_schema === $compiler->compile( $derived_form, $derived_catalogue, $reordered_derived_registry ), 'Registry insertion order does not change derived schema identity.' );
$output_order_registry = $derived_registry;
$output_order_registry['controls']['iarf.membership']['profile_outputs'] = [ 'iarf.chapter', 'iarf.organisation' ];
$output_order_schema = $compiler->compile( $derived_form, $derived_catalogue, $output_order_registry );
compiler_assert( ! is_wp_error( $output_order_schema ), 'A changed declared output order still compiles.' );
if ( is_wp_error( $output_order_schema ) ) {
	throw new RuntimeException( 'Output order fixture unexpectedly failed to compile.' );
}
$output_order_map = $compiler->profile_outputs( $output_order_schema, $derived_catalogue, $output_order_registry );
compiler_assert( ! is_wp_error( $output_order_map ), 'Changed output order is available through the helper.' );
if ( is_wp_error( $output_order_map ) ) {
	throw new RuntimeException( 'Output order fixture unexpectedly failed projection.' );
}
compiler_assert( $derived_schema['integration_revision'] !== $output_order_schema['integration_revision'] && [ 'iarf.chapter', 'iarf.organisation' ] === $output_order_map['iarf.membership'], 'Declared output order is preserved and contributes to identity.' );

compiler_expect_error( $compiler->compile( compiler_form(), $derived_catalogue, $derived_registry ), 'This field is unavailable.' );
$optional_native_catalogue = $derived_catalogue;
$optional_native_catalogue['fields']['iarf.organisation']['native_required'] = false;
$optional_native_catalogue['fields']['iarf.chapter']['native_required'] = false;
compiler_assert( ! is_wp_error( $compiler->compile( $derived_form, $optional_native_catalogue, $derived_registry ) ), 'A required producer is valid even when all output fields are optional Native fields.' );
$optional_producer_form = compiler_form( [ [ 'id' => 'optional-membership', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => false ] ] );
$optional_producer_error = $compiler->compile( $optional_producer_form, $optional_native_catalogue, $derived_registry );
compiler_expect_error( $optional_producer_error, 'This integration is unavailable.' );
if ( is_wp_error( $optional_producer_error ) ) {
	compiler_assert( isset( $optional_producer_error->get_error_data()['errors']['optional-membership'] ), 'Optional producers fail with an item-addressed generic error.' );
}
$conditional_producer_form = compiler_form( [
	[ 'id' => 'membership-gate', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ],
	[ 'id' => 'conditional-membership', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => true, 'when' => [ 'item_id' => 'membership-gate', 'op' => 'eq', 'value' => true ] ],
] );
compiler_expect_error( $compiler->compile( $conditional_producer_form, $optional_native_catalogue, $derived_registry ), 'This integration is unavailable.' );
$duplicate_producer_registry = $derived_registry;
$duplicate_producer_registry['controls']['iarf.other'] = compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'iarf.organisation' ], 'other-v1' );
$duplicate_producer_form = compiler_form( [
	[ 'id' => 'membership-control', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => true ],
	[ 'id' => 'other-control', 'kind' => 'control', 'control_key' => 'iarf.other', 'required' => true ],
] );
compiler_expect_error( $compiler->compile( $duplicate_producer_form, $derived_catalogue, $duplicate_producer_registry ), 'This integration is unavailable.' );
$direct_output_collision_form = compiler_form( [
	compiler_profile_item( 'organisation-direct', 'iarf.organisation' ),
	[ 'id' => 'membership-control', 'kind' => 'control', 'control_key' => 'iarf.membership', 'required' => true ],
] );
compiler_expect_error( $compiler->compile( $direct_output_collision_form, $derived_catalogue, $derived_registry ), 'This integration is unavailable.' );

$restricted_output_catalogue = compiler_catalogue( [
	'iarf.organisation' => compiler_field( 'iarf.organisation', 'text', [ 'member_types' => [ 'staff' ] ] ),
	'iarf.chapter' => $derived_catalogue['fields']['iarf.chapter'],
] );
compiler_expect_error( $compiler->compile( $derived_form, $restricted_output_catalogue, $derived_registry ), 'This field is unavailable.' );
$unsupported_output_catalogue = compiler_catalogue( [
	'iarf.organisation' => compiler_field( 'iarf.organisation', 'file' ),
	'iarf.chapter' => $derived_catalogue['fields']['iarf.chapter'],
] );
compiler_expect_error( $compiler->compile( $derived_form, $unsupported_output_catalogue, $derived_registry ), 'This field is unavailable.' );
$invalid_output_choices_catalogue = compiler_catalogue( [
	'iarf.organisation' => compiler_field( 'iarf.organisation', 'single_choice', [ 'choices' => [ [ 'value' => 'same', 'label' => 'One' ], [ 'value' => 'same', 'label' => 'Duplicate' ] ] ] ),
	'iarf.chapter' => $derived_catalogue['fields']['iarf.chapter'],
] );
compiler_expect_error( $compiler->compile( $derived_form, $invalid_output_choices_catalogue, $derived_registry ), 'This field is unavailable.' );
$all_retired_output_catalogue = $derived_catalogue;
$all_retired_output_catalogue['fields']['iarf.organisation']['policy']['retired_choices'] = [ 'IARF', 'Other' ];
compiler_expect_error( $compiler->compile( $derived_form, $all_retired_output_catalogue, $derived_registry ), 'This field is unavailable.' );

$too_many_outputs = [];
for ( $index = 0; $index < 17; ++$index ) {
	$too_many_outputs[] = 'derived.field' . $index;
}
$invalid_output_declarations = [
	'missing-version' => [ 'kind' => 'single_choice', 'label' => 'Control', 'help' => '', 'choices' => [ 'a', 'b' ], 'profile_outputs' => [ 'iarf.organisation' ] ],
	'missing-outputs' => [ 'kind' => 'single_choice', 'label' => 'Control', 'help' => '', 'choices' => [ 'a', 'b' ], 'output_revision' => 'version-1' ],
	'empty-outputs' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [], 'version-1' ),
	'duplicate-outputs' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'iarf.organisation', 'iarf.organisation' ], 'version-1' ),
	'invalid-reference' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'invalid key' ], 'version-1' ),
	'over-limit' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], $too_many_outputs, 'version-1' ),
	'empty-version' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'iarf.organisation' ], '' ),
	'unsafe-version' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'iarf.organisation' ], 'version/1' ),
	'long-version' => compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'iarf.organisation' ], str_repeat( 'v', 65 ) ),
	'extra-property' => array_merge( compiler_derived_control_definition( 'single_choice', [ 'a', 'b' ], [ 'iarf.organisation' ], 'version-1' ), [ 'native_id' => 101 ] ),
];
foreach ( $invalid_output_declarations as $declaration_case => $definition ) {
	$invalid_declaration_registry = $derived_registry;
	$invalid_declaration_registry['controls']['iarf.membership'] = $definition;
	$invalid_declaration_error = $compiler->compile( $derived_form, $derived_catalogue, $invalid_declaration_registry );
	compiler_expect_error( $invalid_declaration_error, 'This integration is unavailable.' );
	if ( is_wp_error( $invalid_declaration_error ) ) {
		compiler_assert( isset( $invalid_declaration_error->get_error_data()['errors']['membership-control'] ), 'Invalid output declaration is rejected at its control item: ' . $declaration_case . '.' );
	}
}
$secret_output_registry = $derived_registry;
$secret_output_registry['controls']['iarf.membership']['profile_outputs'] = [ 'CANARY-member-secret' ];
$secret_output_error = $compiler->compile( $derived_form, $derived_catalogue, $secret_output_registry );
compiler_expect_error( $secret_output_error, 'This integration is unavailable.' );
if ( is_wp_error( $secret_output_error ) ) {
	compiler_assert( ! str_contains( json_encode( $secret_output_error->get_error_data() ), 'CANARY' ), 'Invalid output declarations do not echo supplied field keys.' );
}

$invalid_integration_revision = $derived_schema;
$invalid_integration_revision['integration_revision'] = 'not-a-sha';
compiler_expect_error( $compiler->evaluate( $invalid_integration_revision, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$tampered_integration_revision = $derived_schema;
$tampered_integration_revision['integration_revision'] = str_repeat( '0', 64 );
compiler_expect_error( $compiler->evaluate( $tampered_integration_revision, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$self_consistent_tampered_schema = compiler_rehash_schema( $tampered_integration_revision );
compiler_assert( ! is_wp_error( $compiler->evaluate( $self_consistent_tampered_schema, [] ) ), 'The schema validator accepts a well-formed canonical revision without access to its registry.' );
compiler_expect_error( $compiler->profile_outputs( $self_consistent_tampered_schema, $derived_catalogue, $derived_registry ), 'Registration form is invalid.', 'registration_schema_invalid' );
$missing_output_schema = $derived_schema;
unset( $missing_output_schema['integration_revision'] );
$missing_output_schema['sections'][0]['items'] = array_values( array_filter( $missing_output_schema['sections'][0]['items'], static fn( array $item ): bool => 'membership-control' !== $item['id'] ) );
$missing_output_schema = compiler_rehash_schema( $missing_output_schema );
compiler_expect_error( $compiler->profile_outputs( $missing_output_schema, $derived_catalogue, $derived_registry ), 'This field is unavailable.' );

// Required/unsupported fields and member-type restriction adapter semantics.
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'missing-item', 'not-in-catalogue' ) ] ), $catalogue, $registry ), 'This field is unavailable.' );
foreach ( [ 'disabled-field', 'archived-field', 'admin-field', 'unsupported-field', 'restricted-field', 'no-members-field' ] as $unavailable_key ) {
	compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'unavailable-item', $unavailable_key ) ] ), $catalogue, $registry ), 'This field is unavailable.' );
}
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'staff-item', 'restricted-field' ) ] ), $catalogue, $registry, [ 'staff' ] ) ), 'A literal matching member-type restriction must permit a prospective typed member.' );
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'untyped-item', 'untyped-field' ) ] ), $catalogue, $registry, [] ) ), 'The literal string null restriction must include an untyped prospective member.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'untyped-item', 'untyped-field' ) ] ), $catalogue, $registry, [ 'staff' ] ), 'This field is unavailable.' );
$duplicate_profile = compiler_form( [ compiler_profile_item( 'profile-first', 'profile-text' ), compiler_profile_item( 'profile-second', 'profile-text' ) ] );
compiler_expect_error( $compiler->compile( $duplicate_profile, $catalogue, $registry ), 'This field is unavailable.' );
$malformed_null_catalogue = $catalogue;
$malformed_null_catalogue['fields']['profile-text']['member_types'] = null;
compiler_expect_error( $compiler->compile( compiler_form(), $malformed_null_catalogue, $registry ), 'Registration form is invalid.' );
$malformed_null_entry_catalogue = $catalogue;
$malformed_null_entry_catalogue['fields']['profile-text']['member_types'] = [ null ];
compiler_expect_error( $compiler->compile( compiler_form(), $malformed_null_entry_catalogue, $registry ), 'Registration form is invalid.' );

$required_field = compiler_field( 'required-field', 'text', [ 'native_required' => true ] );
$required_catalogue = compiler_catalogue( [ 'required-field' => $required_field ] );
compiler_expect_error( $compiler->compile( compiler_form(), $required_catalogue, $registry ), 'This field is unavailable.' );
$required_included = $compiler->compile( compiler_form( [ compiler_profile_item( 'required-item', 'required-field' ) ] ), $required_catalogue, $registry );
compiler_assert( ! is_wp_error( $required_included ) && true === compiler_find_item( $required_included, 'required-item' )['required'] && true === compiler_find_item( $required_included, 'required-item' )['native_required'], 'An included native-required field must retain its native and effective requirement.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'required-item', 'required-field', [ 'when' => [ 'item_id' => 'account-email', 'op' => 'eq', 'value' => 'x' ] ] ) ] ), $required_catalogue, $registry ), 'This condition is invalid.' );
$required_elsewhere = compiler_field( 'required-staff', 'text', [ 'native_required' => true, 'member_types' => [ 'staff' ] ] );
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form(), compiler_catalogue( [ 'required-staff' => $required_elsewhere ] ), $registry, [] ) ), 'An applicable-required field restricted to another member type must not block an untyped registration.' );
compiler_expect_error( $compiler->compile( compiler_form(), compiler_catalogue( [ 'required-staff' => $required_elsewhere ] ), $registry, [ 'staff' ] ), 'This field is unavailable.' );
$required_disabled = compiler_field( 'required-disabled', 'text', [ 'native_required' => true, 'policy' => [ 'enabled' => false, 'archived' => false, 'edit_contexts' => [ 'registration' ], 'validation' => [ 'format' => 'native' ] ] ] );
// A required field that registration cannot use names itself by key, with a code and its label for the screen.
$required_disabled_message = 'This required field is not available for registration. Allow registration in its field settings: a required field cannot be left off the form.';
compiler_expect_error( $compiler->compile( compiler_form(), compiler_catalogue( [ 'required-disabled' => $required_disabled ] ), $registry ), $required_disabled_message );
$required_disabled_data = $compiler->compile( compiler_form(), compiler_catalogue( [ 'required-disabled' => $required_disabled ] ), $registry )->get_error_data();
compiler_assert( $required_disabled_message === ( $required_disabled_data['errors']['required-disabled'] ?? null ), 'The refusal must be keyed by the required field.' );
compiler_assert( 'registration_required_field_unavailable' === ( $required_disabled_data['codes']['required-disabled'] ?? null ), 'The refusal must carry its code.' );
compiler_assert( 'Native required-disabled' === ( $required_disabled_data['params']['required-disabled']['label'] ?? null ), 'The refusal must carry the field label.' );
foreach ( [
	'required-archived' => compiler_field( 'required-archived', 'text', [ 'native_required' => true, 'policy' => [ 'enabled' => true, 'archived' => true, 'edit_contexts' => [ 'registration' ], 'validation' => [ 'format' => 'native' ] ] ] ),
	'required-admin' => compiler_field( 'required-admin', 'text', [ 'native_required' => true, 'policy' => [ 'enabled' => true, 'archived' => false, 'edit_contexts' => [ 'admin' ], 'validation' => [ 'format' => 'native' ] ] ] ),
	'required-unsupported' => compiler_field( 'required-unsupported', 'file', [ 'native_required' => true ] ),
] as $key => $field ) {
	compiler_expect_error( $compiler->compile( compiler_form(), compiler_catalogue( [ $key => $field ] ), $registry ), $required_disabled_message );
}

// Injected registry availability and exact choice-source constraints.
compiler_expect_error( $compiler->compile( compiler_form( [ [ 'id' => 'missing-control', 'kind' => 'control', 'control_key' => 'missing', 'required' => false ] ] ), $catalogue, $registry ), 'This integration is unavailable.' );
compiler_expect_error( $compiler->compile( compiler_form( [ [ 'id' => 'missing-consent', 'kind' => 'consent', 'consent_key' => 'missing' ] ] ), $catalogue, $registry ), 'This integration is unavailable.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'missing-source-item', 'profile-text', [ 'choice_source' => 'missing-source' ] ) ] ), $catalogue, $registry ), 'This integration is unavailable.' );
$empty_source_registry = $registry;
$empty_source_registry['choice_sources']['countries'] = [];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'empty-source-item', 'profile-text', [ 'choice_source' => 'countries' ] ) ] ), $catalogue, $empty_source_registry ), 'This integration is unavailable.' );
$duplicate_source_registry = $registry;
$duplicate_source_registry['choice_sources']['countries'] = [ 'Japan', 'Japan' ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'duplicate-source-item', 'profile-text', [ 'choice_source' => 'countries' ] ) ] ), $catalogue, $duplicate_source_registry ), 'This integration is unavailable.' );
$bad_native_source = $registry;
$bad_native_source['choice_sources']['colour-subset'] = [ 'not-a-native-value' ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'bad-native-source-item', 'native-choice', [ 'choice_source' => 'colour-subset' ] ) ] ), $catalogue, $bad_native_source ), 'Choose a configured option.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'country-no-choices-item', 'profile-text', [ 'widget' => 'country_picker' ] ) ] ), $catalogue, $registry ), 'Choose a configured option.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'wrong-widget-item', 'number-field', [ 'widget' => 'country_picker' ] ) ] ), $catalogue, $registry ), 'This field is unavailable.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'explicit-kind-widget-item', 'profile-text', [ 'widget' => 'text' ] ) ] ), $catalogue, $registry ), 'This field is unavailable.' );
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'explicit-default-widget-item', 'profile-text', [ 'widget' => 'default' ] ) ] ), $catalogue, $registry ) ), 'The only general explicit profile widget must be default.' );
$one_thousand = [];
for ( $index = 0; $index < 1000; ++$index ) {
	$one_thousand[] = 'value-' . $index;
}
$max_source_registry = $registry;
$max_source_registry['choice_sources']['countries'] = $one_thousand;
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'max-source-item', 'profile-text', [ 'choice_source' => 'countries' ] ) ] ), $catalogue, $max_source_registry ) ), 'A choice source with 1000 distinct strings must be accepted.' );
$over_source_registry = $max_source_registry;
$over_source_registry['choice_sources']['countries'][] = 'value-1000';
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'over-source-item', 'profile-text', [ 'choice_source' => 'countries' ] ) ] ), $catalogue, $over_source_registry ), 'This integration is unavailable.' );
$long_source_registry = $registry;
$long_source_registry['choice_sources']['countries'] = [ str_repeat( 'x', 201 ) ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'long-source-item', 'profile-text', [ 'choice_source' => 'countries' ] ) ] ), $catalogue, $long_source_registry ), 'This integration is unavailable.' );
$max_length_source_registry = $registry;
$max_length_source_registry['choice_sources']['countries'] = [ str_repeat( 'x', 200 ) ];
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'max-length-source-item', 'profile-text', [ 'choice_source' => 'countries' ] ) ] ), $catalogue, $max_length_source_registry ) ), 'A source value with exactly 200 characters must be accepted.' );

// Retired native selections are removed from the effective registration schema.
$retired_field = $catalogue['fields']['native-choice'];
$retired_field['policy']['retired_choices'] = [ 'blue' ];
$retired_catalogue = $catalogue;
$retired_catalogue['fields']['native-choice'] = $retired_field;
$retired_native_compiled = $compiler->compile( compiler_form( [ compiler_profile_item( 'retired-native-item', 'native-choice' ) ] ), $retired_catalogue, $registry );
compiler_assert( ! is_wp_error( $retired_native_compiled ) && [ [ 'value' => 'red', 'label' => 'Red label' ], [ 'value' => 'green', 'label' => 'Green label' ] ] === compiler_find_item( $retired_native_compiled, 'retired-native-item' )['choices'], 'Compiled native choices must exclude retired values while retaining the remaining native order and labels.' );
$retired_source_registry = $registry;
$retired_source_registry['choice_sources']['colour-subset'] = [ 'blue', 'red' ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'retired-source-item', 'native-choice', [ 'choice_source' => 'colour-subset' ] ) ] ), $retired_catalogue, $retired_source_registry ), 'Choose a configured option.' );
$retired_condition_form = compiler_form( [
	compiler_profile_item( 'retired-condition-target', 'profile-text', [ 'when' => [ 'item_id' => 'retired-condition-source', 'op' => 'eq', 'value' => 'blue' ] ] ),
	compiler_profile_item( 'retired-condition-source', 'native-choice' ),
] );
compiler_expect_error( $compiler->compile( $retired_condition_form, $retired_catalogue, $registry ), 'This condition is invalid.' );
$all_retired_catalogue = $retired_catalogue;
$all_retired_catalogue['fields']['native-choice']['policy']['retired_choices'] = [ 'red', 'blue', 'green' ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'all-retired-item', 'native-choice' ) ] ), $all_retired_catalogue, $registry ), 'This field is unavailable.' );
foreach ( [ [ 'blue', 'blue' ], [ 'unknown' ], [ '' ], [ str_repeat( 'r', 201 ) ], [ 'blue' => 'blue' ] ] as $invalid_retired_choices ) {
	$invalid_retired_catalogue = $retired_catalogue;
	$invalid_retired_catalogue['fields']['native-choice']['policy']['retired_choices'] = $invalid_retired_choices;
	compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'invalid-retired-item', 'native-choice' ) ] ), $invalid_retired_catalogue, $registry ), 'This field is unavailable.' );
}
$nonchoice_retired_catalogue = $catalogue;
$nonchoice_retired_catalogue['fields']['profile-text']['policy']['retired_choices'] = [ 'not-a-native-choice' ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'nonchoice-retired-item', 'profile-text' ) ] ), $nonchoice_retired_catalogue, $registry ), 'This field is unavailable.' );
$two_retired = $all_retired_catalogue;
$two_retired['fields']['native-choice']['policy']['retired_choices'] = [ 'blue', 'red' ];
$two_retired_reordered = $two_retired;
$two_retired_reordered['fields']['native-choice']['policy']['retired_choices'] = [ 'red', 'blue' ];
$effective_schema_one = $compiler->compile( compiler_form( [ compiler_profile_item( 'same-effective-item', 'native-choice' ) ] ), $two_retired, $registry );
$effective_schema_two = $compiler->compile( compiler_form( [ compiler_profile_item( 'same-effective-item', 'native-choice' ) ] ), $two_retired_reordered, $registry );
compiler_assert( ! is_wp_error( $effective_schema_one ) && ! is_wp_error( $effective_schema_two ) && $effective_schema_one === $effective_schema_two, 'Retirement list order must not change a public schema or its revision when the effective choice set is unchanged.' );
$retirement_removed = $compiler->compile( compiler_form( [ compiler_profile_item( 'same-effective-item', 'native-choice' ) ] ), $retired_catalogue, $registry );
compiler_assert( ! is_wp_error( $retirement_removed ) && $effective_schema_one['revision'] !== $retirement_removed['revision'], 'A changed effective available-choice set must change the public revision.' );

// Account protection, requiredness, condition sources, date normalization, and errors.
$missing_account = compiler_account_items();
array_pop( $missing_account );
compiler_expect_error( $compiler->compile( compiler_form( [], [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => $missing_account ] ] ), $catalogue, $registry ), 'Registration form is invalid.' );
$duplicate_account = compiler_account_items();
$duplicate_account[] = [ 'id' => 'duplicate-account-email', 'kind' => 'account', 'account_key' => 'email' ];
compiler_expect_error( $compiler->compile( compiler_form( [], [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => $duplicate_account ] ] ), $catalogue, $registry ), 'Registration form is invalid.' );
$account_default = compiler_form( [ [ 'id' => 'account-default-item', 'kind' => 'account', 'account_key' => 'username', 'default' => 'unexpected' ] ] );
compiler_expect_error( $compiler->compile( $account_default, $catalogue, $registry ), 'Registration form is invalid.' );
$duplicate_control = compiler_form( [
	[ 'id' => 'control-first', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ],
	[ 'id' => 'control-second', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ],
] );
compiler_expect_error( $compiler->compile( $duplicate_control, $catalogue, $registry ), 'This integration is unavailable.' );
$duplicate_consent = compiler_form( [ [ 'id' => 'consent-first', 'kind' => 'consent', 'consent_key' => 'privacy' ], [ 'id' => 'consent-second', 'kind' => 'consent', 'consent_key' => 'privacy' ] ] );
compiler_expect_error( $compiler->compile( $duplicate_consent, $catalogue, $registry ), 'This integration is unavailable.' );
$invalid_source_kind = compiler_form( [ compiler_profile_item( 'wrong-source-kind', 'number-field', [ 'choice_source' => 'countries' ] ) ] );
compiler_expect_error( $compiler->compile( $invalid_source_kind, $catalogue, $registry ), 'Choose a configured option.' );
$conditions_catalogue = compiler_catalogue( [
	'gate-field' => compiler_field( 'gate-field' ),
	'middle-field' => compiler_field( 'middle-field' ),
	'follow-field' => compiler_field( 'follow-field' ),
	'date-source' => compiler_field( 'date-source', 'date' ),
	'date-target' => compiler_field( 'date-target' ),
] );
$nested_condition = [ 'all' => [
	[ 'item_id' => 'toggle-source', 'op' => 'eq', 'value' => true ],
	[ 'any' => [
		[ 'item_id' => 'number-source', 'op' => 'eq', 'value' => 0 ],
		[ 'item_id' => 'false-source', 'op' => 'eq', 'value' => false ],
	] ],
] ];
$condition_form = compiler_form( [
	compiler_profile_item( 'conditional-target', 'profile-text', [ 'when' => $nested_condition, 'required_when' => [ 'item_id' => 'false-source', 'op' => 'eq', 'value' => false ] ] ),
	[ 'id' => 'toggle-source', 'kind' => 'control', 'control_key' => 'toggle', 'required' => true ],
	[ 'id' => 'number-source', 'kind' => 'control', 'control_key' => 'number', 'required' => false ],
	[ 'id' => 'false-source', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ],
] );
// A control key appears once, so use a distinct registry key for the second boolean.
$condition_registry = $registry;
$condition_registry['controls']['false-toggle'] = compiler_control_definition( 'boolean' );
$condition_form['sections'][0]['items'][3]['control_key'] = 'false-toggle';
$condition_compiled = $compiler->compile( $condition_form, $catalogue, $condition_registry );
compiler_assert( ! is_wp_error( $condition_compiled ), 'Nested all/any conditions with zero and false scalars must compile.' );
$condition_result = $compiler->evaluate( $condition_compiled, [ 'toggle-source' => true, 'number-source' => '0', 'false-source' => false ] );
compiler_assert( ! is_wp_error( $condition_result ) && in_array( 'conditional-target', $condition_result['visible_item_ids'], true ) && [ 'profile-text' ] === $condition_result['required_profile_keys'] && [ 'toggle' ] === $condition_result['required_control_keys'], 'Zero and false must remain present values and conditional requiredness must be evaluated.' );
$account_source_condition = compiler_form( [ compiler_profile_item( 'account-source-target', 'profile-text', [ 'when' => [ 'item_id' => 'account-email', 'op' => 'eq', 'value' => 'x' ] ] ) ] );
compiler_expect_error( $compiler->compile( $account_source_condition, $catalogue, $registry ), 'This condition is invalid.' );
$self_condition = compiler_form( [ compiler_profile_item( 'self-target', 'profile-text', [ 'when' => [ 'item_id' => 'self-target', 'op' => 'eq', 'value' => 'x' ] ] ) ] );
compiler_expect_error( $compiler->compile( $self_condition, $catalogue, $registry ), 'This condition is invalid.' );
$cycle_form = compiler_form( [
	compiler_profile_item( 'cycle-first', 'gate-field', [ 'when' => [ 'item_id' => 'cycle-second', 'op' => 'eq', 'value' => 'x' ] ] ),
	compiler_profile_item( 'cycle-second', 'middle-field', [ 'required_when' => [ 'item_id' => 'cycle-first', 'op' => 'eq', 'value' => 'x' ] ] ),
] );
compiler_expect_error( $compiler->compile( $cycle_form, $conditions_catalogue, $registry ), 'This condition is invalid.' );
$typed_condition = compiler_form( [ compiler_profile_item( 'typed-target', 'profile-text', [ 'when' => [ 'item_id' => 'bool-source', 'op' => 'eq', 'value' => 'true' ] ] ), [ 'id' => 'bool-source', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ] ] );
compiler_expect_error( $compiler->compile( $typed_condition, $catalogue, $registry ), 'This condition is invalid.' );
$unsupported_operator = compiler_form( [ compiler_profile_item( 'unsupported-operator-target', 'follow-field', [ 'when' => [ 'item_id' => 'operator-source', 'op' => 'ne', 'value' => 'yes' ] ] ), compiler_profile_item( 'operator-source', 'gate-field' ) ] );
compiler_expect_error( $compiler->compile( $unsupported_operator, $conditions_catalogue, $registry ), 'This condition is invalid.' );
$unknown_condition_source = compiler_form( [ compiler_profile_item( 'unknown-source-target', 'profile-text', [ 'when' => [ 'item_id' => 'unknown-source', 'op' => 'eq', 'value' => 'x' ] ] ) ] );
compiler_expect_error( $compiler->compile( $unknown_condition_source, $catalogue, $registry ), 'This condition is invalid.' );
$date_form = compiler_form( [
	compiler_profile_item( 'date-target', 'date-target', [ 'when' => [ 'item_id' => 'date-source-item', 'op' => 'eq', 'value' => '2024-02-29' ] ] ),
	compiler_profile_item( 'date-source-item', 'date-source' ),
] );
$date_compiled = $compiler->compile( $date_form, $conditions_catalogue, $registry );
compiler_assert( ! is_wp_error( $date_compiled ) && '2024-02-29 00:00:00' === compiler_find_item( $date_compiled, 'date-target' )['when']['value'], 'Valid date condition literals must normalize to native midnight representation.' );
$date_result = $compiler->evaluate( $date_compiled, [ 'date-source-item' => '2024-02-29 00:00:00' ] );
compiler_assert( ! is_wp_error( $date_result ) && in_array( 'date-target', $date_result['visible_item_ids'], true ), 'Normalized date answers must match normalized date conditions.' );
$invalid_date_form = compiler_form( [ compiler_profile_item( 'invalid-date-target', 'date-target', [ 'when' => [ 'item_id' => 'date-source-item', 'op' => 'eq', 'value' => '2024-02-30' ] ] ), compiler_profile_item( 'date-source-item', 'date-source' ) ] );
compiler_expect_error( $compiler->compile( $invalid_date_form, $conditions_catalogue, $registry ), 'This condition is invalid.' );
$forward_form = compiler_form( [
	compiler_profile_item( 'forward-target', 'follow-field', [ 'when' => [ 'item_id' => 'forward-source', 'op' => 'eq', 'value' => 'yes' ] ] ),
	compiler_profile_item( 'forward-source', 'gate-field' ),
] );
$forward_compiled = $compiler->compile( $forward_form, $conditions_catalogue, $registry );
compiler_assert( ! is_wp_error( $forward_compiled ), 'Acyclic forward references must compile.' );
$forward_result = $compiler->evaluate( $forward_compiled, [ 'forward-source' => 'yes' ] );
compiler_assert( ! is_wp_error( $forward_result ) && in_array( 'forward-target', $forward_result['visible_item_ids'], true ), 'Acyclic forward references must evaluate in dependency order.' );
$empty_value_result = $compiler->evaluate( $forward_compiled, [ 'forward-source' => '' ] );
compiler_assert( ! is_wp_error( $empty_value_result ) && ! in_array( 'forward-target', $empty_value_result['visible_item_ids'], true ), 'Missing or empty source values must never match.' );
$hidden_controller_form = compiler_form( [
	compiler_profile_item( 'follower-item', 'follow-field', [ 'when' => [ 'item_id' => 'hidden-controller', 'op' => 'eq', 'value' => 'show' ] ] ),
	compiler_profile_item( 'hidden-controller', 'middle-field', [ 'when' => [ 'item_id' => 'visibility-gate', 'op' => 'eq', 'value' => 'yes' ] ] ),
	compiler_profile_item( 'visibility-gate', 'gate-field' ),
] );
$hidden_controller_compiled = $compiler->compile( $hidden_controller_form, $conditions_catalogue, $registry );
$hidden_controller_result = $compiler->evaluate( $hidden_controller_compiled, [ 'visibility-gate' => 'no', 'hidden-controller' => 'show' ] );
compiler_assert( ! is_wp_error( $hidden_controller_result ) && ! in_array( 'follower-item', $hidden_controller_result['visible_item_ids'], true ) && [ 'gate-field' ] === $hidden_controller_result['allowed_profile_keys'], 'A submitted answer from a hidden controller must not make a dependent item visible.' );
$multi_contains_form = compiler_form( [
	compiler_profile_item( 'multi-target', 'profile-text', [ 'when' => [ 'item_id' => 'multi-source', 'op' => 'contains', 'value' => 'org' ] ] ),
	compiler_profile_item( 'multi-source', 'multi-field' ),
] );
$multi_contains_compiled = $compiler->compile( $multi_contains_form, $catalogue, $registry );
compiler_assert( ! is_wp_error( $multi_contains_compiled ), 'Configured multi-choice contains conditions must compile.' );
compiler_assert( is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'bad-contains-target', 'profile-text', [ 'when' => [ 'item_id' => 'multi-source', 'op' => 'contains', 'value' => 'not-configured' ] ] ), compiler_profile_item( 'multi-source', 'multi-field' ) ] ), $catalogue, $registry ) ), 'Contains values outside current choices must be rejected.' );

// Required catalogue revisions contribute to identity; malformed answers/schema never evaluate.
$new_revision_catalogue = $catalogue;
$new_revision_catalogue['catalogue_revision'] = 'catalogue-revision-2';
$first_revision = $compiler->compile( compiler_form(), $catalogue, $registry );
$second_revision = $compiler->compile( compiler_form(), $new_revision_catalogue, $registry );
compiler_assert( ! is_wp_error( $first_revision ) && ! is_wp_error( $second_revision ) && $first_revision['revision'] !== $second_revision['revision'], 'A changed catalogue revision must change compiled identity.' );
compiler_expect_error( $compiler->evaluate( $projection, [ 'unknown-answer-id' => 'secret-value' ] ), 'Registration form is invalid.' );
compiler_expect_error( $compiler->evaluate( $projection, [ 'toggle-item' => 'not-a-boolean' ] ), 'Registration form is invalid.' );
compiler_expect_error( $compiler->evaluate( $projection, [ 'private-profile-item' => 'not-an-allowed-country' ] ), 'Choose a configured option.' );
$bad_multi_answers = $compiler->evaluate( $projection, [ 'multi-choice-item' => 'org' ] );
compiler_expect_error( $bad_multi_answers, 'Registration form is invalid.' );
$bad_country_answer = $compiler->evaluate( $projection, [ 'private-profile-item' => 'raw-country-secret' ] );
compiler_expect_error( $bad_country_answer, 'Choose a configured option.' );
compiler_assert( ! str_contains( json_encode( $bad_country_answer->get_error_data() ), 'raw-country-secret' ), 'Error details must not echo raw answer values.' );
$invalid_date_answer = $compiler->evaluate( $date_compiled, [ 'date-source-item' => '2024-02-30 00:00:00' ] );
compiler_expect_error( $invalid_date_answer, 'Registration form is invalid.' );
$invalid_compiled = $projection;
$invalid_compiled['extra'] = 'not-in-schema';
compiler_expect_error( $compiler->evaluate( $invalid_compiled, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );

// Declared input budgets and structural limits.
$valid_128_fields = [];
$valid_128_items = [];
for ( $index = 0; $index < 124; ++$index ) {
	$key = sprintf( 'field-%03d', $index );
	$id = sprintf( 'item-%03d', $index );
	$valid_128_fields[ $key ] = compiler_field( $key );
	$valid_128_items[] = compiler_profile_item( $id, $key );
}
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( $valid_128_items ), compiler_catalogue( $valid_128_fields ), $registry ) ), 'A form with exactly 128 items must compile.' );
$over_128_fields = $valid_128_fields;
$over_128_fields['field-124'] = compiler_field( 'field-124' );
$over_128_items = $valid_128_items;
$over_128_items[] = compiler_profile_item( 'item-124', 'field-124' );
compiler_expect_error( $compiler->compile( compiler_form( $over_128_items ), compiler_catalogue( $over_128_fields ), $registry ), 'Registration form is invalid.' );
$twenty_sections = [ [ 'id' => 'main', 'title' => 'Main', 'description' => '', 'items' => compiler_account_items() ] ];
for ( $index = 1; $index < 20; ++$index ) {
	$twenty_sections[] = [ 'id' => 'section-' . $index, 'title' => 'Section', 'description' => '', 'items' => [] ];
}
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [], $twenty_sections ), $catalogue, $registry ) ), 'Twenty sections, including empty draft sections, must be accepted.' );
$twenty_one_sections = $twenty_sections;
$twenty_one_sections[] = [ 'id' => 'section-20', 'title' => 'Section', 'description' => '', 'items' => [] ];
compiler_expect_error( $compiler->compile( compiler_form( [], $twenty_one_sections ), $catalogue, $registry ), 'Registration form is invalid.' );
$oversized_fields = [];
$oversized_items = [];
for ( $index = 0; $index < 66; ++$index ) {
	$key = sprintf( 'large-field-%02d', $index );
	$id = sprintf( 'large-item-%02d', $index );
	$oversized_fields[ $key ] = compiler_field( $key );
	$oversized_items[] = compiler_profile_item( $id, $key, [ 'help' => str_repeat( 'h', 2000 ) ] );
}
compiler_expect_error( $compiler->compile( compiler_form( $oversized_items ), compiler_catalogue( $oversized_fields ), $registry ), 'Registration form is invalid.' );

$condition_sources = [ [ 'id' => 'budget-source', 'kind' => 'control', 'control_key' => 'toggle', 'required' => false ] ];
$leaf_condition = [ 'item_id' => 'budget-source', 'op' => 'eq', 'value' => true ];
$sixteen_children = compiler_form( [ compiler_profile_item( 'sixteen-children', 'profile-text', [ 'when' => [ 'all' => array_fill( 0, 16, $leaf_condition ) ] ] ), ...$condition_sources ] );
compiler_assert( ! is_wp_error( $compiler->compile( $sixteen_children, $catalogue, $registry ) ), 'An all/any list with exactly 16 children must be accepted.' );
$seventeen_children = compiler_form( [ compiler_profile_item( 'too-many-children', 'profile-text', [ 'when' => [ 'all' => array_fill( 0, 17, $leaf_condition ) ] ] ), ...$condition_sources ] );
compiler_expect_error( $compiler->compile( $seventeen_children, $catalogue, $registry ), 'This condition is invalid.' );
$maximum_depth = [ 'all' => array_fill( 0, 8, [ 'all' => [ [ 'all' => array_fill( 0, 16, $leaf_condition ) ] ] ] ) ];
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'maximum-depth-condition', 'profile-text', [ 'when' => $maximum_depth ] ), ...$condition_sources ] ), $catalogue, $registry ) ), 'A condition at depth four with exactly 128 leaves must be accepted.' );
$too_deep = [ 'all' => [ [ 'all' => [ [ 'all' => [ [ 'all' => [ $leaf_condition ] ] ] ] ] ] ] ];
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'too-deep-condition', 'profile-text', [ 'when' => $too_deep ] ), ...$condition_sources ] ), $catalogue, $registry ), 'This condition is invalid.' );
$too_many_leaves = [];
for ( $index = 0; $index < 9; ++$index ) {
	$too_many_leaves[] = [ 'all' => array_fill( 0, 16, $leaf_condition ) ];
}
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'too-many-leaves', 'profile-text', [ 'when' => [ 'all' => $too_many_leaves ] ] ), ...$condition_sources ] ), $catalogue, $registry ), 'This condition is invalid.' );
$deep_registry = $registry;
$nested = 'deep';
for ( $index = 0; $index < 66; ++$index ) {
	$nested = [ $nested ];
}
$deep_registry['choice_sources']['unused-deep'] = $nested;
compiler_expect_error( $compiler->compile( compiler_form(), $catalogue, $deep_registry ), 'Registration form is invalid.' );
$unsafe_registry = $registry;
$unsafe_registry['choice_sources']['unused-nonfinite'] = [ INF ];
compiler_expect_error( $compiler->compile( compiler_form(), $catalogue, $unsafe_registry ), 'Registration form is invalid.' );
$object_registry = $registry;
$object_registry['choice_sources']['unused-object'] = [ (object) [ 'not' => 'plain data' ] ];
compiler_expect_error( $compiler->compile( compiler_form(), $catalogue, $object_registry ), 'Registration form is invalid.' );

$extra_root_key = compiler_form();
$extra_root_key['unexpected'] = true;
compiler_expect_error( $compiler->compile( $extra_root_key, $catalogue, $registry ), 'Registration form is invalid.' );
$extra_item_key = compiler_form( [ compiler_profile_item( 'extra-item-key', 'profile-text', [ 'default' => 'forbidden' ] ) ] );
compiler_expect_error( $compiler->compile( $extra_item_key, $catalogue, $registry ), 'Registration form is invalid.' );
$null_optional_copy = compiler_form( [ compiler_profile_item( 'null-label-item', 'profile-text', [ 'label' => null ] ) ] );
compiler_expect_error( $compiler->compile( $null_optional_copy, $catalogue, $registry ), 'The label or help text has HTML, a broken link or is too long.' );

// Item IDs use the section-ID syntax; field references retain their wider bound.
$long_field_key = 'f' . str_repeat( 'x', 127 );
$maximum_item_id = 'i' . str_repeat( 'x', 63 );
$bounded_id_fields = $catalogue['fields'];
$bounded_id_fields += [
	$long_field_key => compiler_field( $long_field_key ),
	'gate-field' => compiler_field( 'gate-field' ),
];
$bounded_id_catalogue = compiler_catalogue( $bounded_id_fields );
$bounded_ids_form = compiler_form( [
	compiler_profile_item( 'a', $long_field_key ),
	compiler_profile_item( 'target', 'gate-field', [ 'when' => [ 'item_id' => $maximum_item_id, 'op' => 'eq', 'value' => 'yes' ] ] ),
	compiler_profile_item( $maximum_item_id, 'profile-text' ),
] );
$bounded_ids_compiled = $compiler->compile( $bounded_ids_form, $bounded_id_catalogue, $registry );
compiler_assert( ! is_wp_error( $bounded_ids_compiled ) && ! is_wp_error( $compiler->evaluate( $bounded_ids_compiled, [] ) ), 'Single-character and 64-character item IDs, a 64-character condition reference, and a 128-character field reference must be accepted.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( str_repeat( 'a', 65 ), 'profile-text' ) ] ), $catalogue, $registry ), 'Registration form is invalid.' );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'dotted.id', 'profile-text' ) ] ), $catalogue, $registry ), 'Registration form is invalid.' );
$dotted_condition = compiler_form( [
	compiler_profile_item( 'dotted-target', 'profile-text', [ 'when' => [ 'item_id' => 'dotted.source', 'op' => 'eq', 'value' => 'yes' ] ] ),
	compiler_profile_item( 'valid-source', 'private-text' ),
] );
compiler_expect_error( $compiler->compile( $dotted_condition, $catalogue, $registry ), 'This condition is invalid.' );

// Native and registered choice sets have identical storage-value limits.
$valid_native_choices = [
	[ 'id' => 501, 'value' => 'alpha', 'label' => 'Alpha', 'native_metadata' => 'not-public' ],
	[ 'id' => 502, 'value' => 'beta', 'label' => 'Beta' ],
];
$native_choice_catalogue = compiler_catalogue( [
	'native-limits' => compiler_field( 'native-limits', 'single_choice', [ 'choices' => $valid_native_choices ] ),
] );
$native_limits_compiled = $compiler->compile( compiler_form( [ compiler_profile_item( 'native-limits-item', 'native-limits' ) ] ), $native_choice_catalogue, $registry );
compiler_assert( ! is_wp_error( $native_limits_compiled ) && [ [ 'value' => 'alpha', 'label' => 'Alpha' ], [ 'value' => 'beta', 'label' => 'Beta' ] ] === compiler_find_item( $native_limits_compiled, 'native-limits-item' )['choices'], 'Native option IDs and metadata must stay outside the public DTO while storage-value order is retained.' );
foreach ( [
	[],
	[ [ 'value' => '', 'label' => 'Empty value' ] ],
	[ [ 'value' => 'same', 'label' => 'One' ], [ 'value' => 'same', 'label' => 'Two' ] ],
	[ [ 'value' => str_repeat( 'v', 201 ), 'label' => 'Long value' ] ],
	[ [ 'value' => 'empty-label', 'label' => '' ] ],
	[ [ 'value' => 'long-label', 'label' => str_repeat( 'l', 201 ) ] ],
] as $invalid_native_choices ) {
	$invalid_native_catalogue = compiler_catalogue( [
		'native-limits' => compiler_field( 'native-limits', 'single_choice', [ 'choices' => $invalid_native_choices ] ),
	] );
	compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'invalid-native-item', 'native-limits' ) ] ), $invalid_native_catalogue, $registry ), 'This field is unavailable.' );
}
$maximum_native_choices = [];
for ( $index = 0; $index < 1000; ++$index ) {
	$maximum_native_choices[] = [ 'value' => 'native-' . $index, 'label' => 'Native ' . $index ];
}
$maximum_native_catalogue = compiler_catalogue( [
	'native-limits' => compiler_field( 'native-limits', 'single_choice', [ 'choices' => $maximum_native_choices ] ),
] );
$maximum_native_compiled = $compiler->compile( compiler_form( [ compiler_profile_item( 'maximum-native-item', 'native-limits' ) ] ), $maximum_native_catalogue, $registry );
compiler_assert( ! is_wp_error( $maximum_native_compiled ) && ! is_wp_error( $compiler->evaluate( $maximum_native_compiled, [] ) ), 'A native choice set with exactly 1000 distinct values must compile and evaluate.' );
$too_many_native_choices = $maximum_native_choices;
$too_many_native_choices[] = [ 'value' => 'native-1000', 'label' => 'Native 1000' ];
$too_many_native_catalogue = compiler_catalogue( [
	'native-limits' => compiler_field( 'native-limits', 'single_choice', [ 'choices' => $too_many_native_choices ] ),
] );
compiler_expect_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'too-many-native-item', 'native-limits' ) ] ), $too_many_native_catalogue, $registry ), 'This field is unavailable.' );
$unicode_native_catalogue = compiler_catalogue( [
	'native-limits' => compiler_field( 'native-limits', 'single_choice', [ 'choices' => [ [ 'value' => str_repeat( 'å', 200 ), 'label' => 'Allowed' ] ] ] ),
] );
compiler_assert( ! is_wp_error( $compiler->compile( compiler_form( [ compiler_profile_item( 'unicode-native-item', 'native-limits' ) ] ), $unicode_native_catalogue, $registry ) ), 'A native storage value with exactly 200 Unicode characters must compile.' );

foreach ( [ [], [ 'same', 'same' ], [ '' ], [ str_repeat( 'v', 201 ) ] ] as $invalid_control_choices ) {
	$invalid_control_registry = $registry;
	$invalid_control_registry['controls']['single'] = compiler_control_definition( 'single_choice', $invalid_control_choices );
	compiler_expect_error( $compiler->compile( compiler_form( [ [ 'id' => 'invalid-control-choices', 'kind' => 'control', 'control_key' => 'single', 'required' => false ] ] ), $catalogue, $invalid_control_registry ), 'This integration is unavailable.' );
}
$invalid_compiled_choices = $native_limits_compiled;
$invalid_compiled_choices['sections'][0]['items'][0]['choices'][0]['value'] = '';
compiler_expect_error( $compiler->evaluate( $invalid_compiled_choices, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$duplicate_compiled_choices = $native_limits_compiled;
$duplicate_compiled_choices['sections'][0]['items'][0]['choices'][1]['value'] = 'alpha';
compiler_expect_error( $compiler->evaluate( $duplicate_compiled_choices, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$long_compiled_choices = $native_limits_compiled;
$long_compiled_choices['sections'][0]['items'][0]['choices'][0]['label'] = str_repeat( 'l', 201 );
compiler_expect_error( $compiler->evaluate( $long_compiled_choices, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$long_compiled_value = $native_limits_compiled;
$long_compiled_value['sections'][0]['items'][0]['choices'][0]['value'] = str_repeat( 'v', 201 );
compiler_expect_error( $compiler->evaluate( $long_compiled_value, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$empty_compiled_label = $native_limits_compiled;
$empty_compiled_label['sections'][0]['items'][0]['choices'][0]['label'] = '';
compiler_expect_error( $compiler->evaluate( $empty_compiled_label, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );
$too_many_compiled_choices = $maximum_native_compiled;
$too_many_compiled_choices['sections'][0]['items'][0]['choices'][] = [ 'value' => 'over-limit', 'label' => 'Over limit' ];
compiler_expect_error( $compiler->evaluate( $too_many_compiled_choices, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );

// Expanded compiled documents get a separate 1 MiB ceiling from the composition input.
$large_choice_values = [];
for ( $index = 0; $index < 1000; ++$index ) {
	$large_choice_values[] = sprintf( '%04d', $index ) . str_repeat( 'x', 196 );
}
$expanded_registry = $registry;
$expanded_registry['choice_sources']['large'] = $large_choice_values;
$expanded_catalogue = compiler_catalogue( [ 'expanded-field' => compiler_field( 'expanded-field' ) ] );
$expanded_form = compiler_form( [ compiler_profile_item( 'expanded-item', 'expanded-field', [ 'choice_source' => 'large' ] ) ] );
$expanded_composition_json = json_encode( $expanded_form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
$expanded_compiled = $compiler->compile( $expanded_form, $expanded_catalogue, $expanded_registry );
compiler_assert( is_string( $expanded_composition_json ) && strlen( $expanded_composition_json ) < 131072, 'The large choice-source composition must remain below the 128 KiB composition budget.' );
compiler_assert( ! is_wp_error( $expanded_compiled ), 'A valid expansion below 1 MiB must compile.' );
$expanded_compiled_json = json_encode( $expanded_compiled, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
compiler_assert( is_string( $expanded_compiled_json ) && strlen( $expanded_compiled_json ) > 131072 && strlen( $expanded_compiled_json ) <= 1048576, 'A valid compiled document may exceed the composition budget while remaining under 1 MiB.' );
compiler_assert( ! is_wp_error( $compiler->evaluate( $expanded_compiled, [] ) ), 'An accepted expanded compiled document must evaluate.' );
$over_expansion_catalogue = compiler_catalogue( [
	'expanded-one' => compiler_field( 'expanded-one' ),
	'expanded-two' => compiler_field( 'expanded-two' ),
	'expanded-three' => compiler_field( 'expanded-three' ),
] );
$over_expansion_form = compiler_form( [
	compiler_profile_item( 'expanded-one-item', 'expanded-one', [ 'choice_source' => 'large' ] ),
	compiler_profile_item( 'expanded-two-item', 'expanded-two', [ 'choice_source' => 'large' ] ),
	compiler_profile_item( 'expanded-three-item', 'expanded-three', [ 'choice_source' => 'large' ] ),
] );
$over_expansion_composition_json = json_encode( $over_expansion_form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
compiler_assert( is_string( $over_expansion_composition_json ) && strlen( $over_expansion_composition_json ) < 131072, 'The over-expanded composition itself must remain below 128 KiB.' );
compiler_expect_error( $compiler->compile( $over_expansion_form, $over_expansion_catalogue, $expanded_registry ), 'Registration form is invalid.' );
$oversized_evaluator_input = $expanded_compiled;
$expanded_item = compiler_find_item( $expanded_compiled, 'expanded-item' );
$oversized_evaluator_input['sections'][0]['items'][] = array_replace( $expanded_item, [ 'id' => 'expanded-copy-one' ] );
$oversized_evaluator_input['sections'][0]['items'][] = array_replace( $expanded_item, [ 'id' => 'expanded-copy-two' ] );
$oversized_evaluator_input['sections'][0]['items'][] = array_replace( $expanded_item, [ 'id' => 'expanded-copy-three' ] );
$oversized_evaluator_json = json_encode( $oversized_evaluator_input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
compiler_assert( is_string( $oversized_evaluator_json ) && strlen( $oversized_evaluator_json ) > 1048576, 'The evaluator budget fixture must exceed 1 MiB.' );
compiler_expect_error( $compiler->evaluate( $oversized_evaluator_input, [] ), 'Registration form is invalid.', 'registration_schema_invalid' );

// A profile item whose bound field the catalogue lists as unusable is left out, and a section
// that held only such an item goes as well. An unknown field still fails the form (above).
$gone_catalogue = $catalogue + [ 'issues' => [ [ 'field_key' => 'iarf.gone', 'field_id' => 987654, 'reason' => 'missing', 'message' => 'Gone.' ] ] ];
$gone_schema = $compiler->compile( compiler_form( [ compiler_profile_item( 'gone-item', 'iarf.gone' ) ] ), $gone_catalogue, compiler_registry() );
compiler_assert( ! is_wp_error( $gone_schema ) && ! str_contains( (string) json_encode( $gone_schema ), 'gone-item' ), 'A listed unusable field must be left out of the form.' );
$gone_section_schema = $compiler->compile( compiler_form( [], [
	[ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => compiler_account_items() ],
	[ 'id' => 'gone', 'title' => 'Gone section', 'description' => '', 'items' => [ compiler_profile_item( 'gone-only', 'iarf.gone' ) ] ],
] ), $gone_catalogue, compiler_registry() );
compiler_assert( ! is_wp_error( $gone_section_schema ) && ! str_contains( (string) json_encode( $gone_section_schema ), 'Gone section' ), 'A section that held only a missing field must be left out.' );

echo "registration form compiler fixtures passed\n";
