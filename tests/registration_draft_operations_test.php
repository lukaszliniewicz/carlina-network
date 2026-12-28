<?php

declare(strict_types=1);

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private string $code;
		private string $message;
		private mixed $data;

		public function __construct( string $code = '', string $message = '', mixed $data = null ) {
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

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/forms/class-registration-draft-operations.php';

function draft_ops_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function draft_ops_data( $result, string $message ): array {
	draft_ops_assert( is_wp_error( $result ), 'Expected an error: ' . $message );
	$data = $result->get_error_data();
	draft_ops_assert( is_array( $data ), 'Error data must be an array: ' . $message );
	draft_ops_assert( in_array( $data['stage'] ?? null, [ 'document', 'composition', 'operation' ], true ), 'Error stage is unknown: ' . $message );
	draft_ops_assert( is_string( $data['rule'] ?? null ) && '' !== $data['rule'], 'Error rule is missing: ' . $message );
	draft_ops_assert( is_string( $data['pointer'] ?? null ), 'Error pointer is missing: ' . $message );
	foreach ( array_keys( $data ) as $key ) {
		draft_ops_assert( in_array( $key, [ 'status', 'stage', 'rule', 'pointer', 'operation_index', 'item_id', 'section_id' ], true ), 'Error data exposed an unsupported value: ' . $message );
	}
	return $data;
}

function draft_ops_invalid( $result, string $message, ?int $operation_index = null, ?string $identifier_key = null, ?string $identifier = null, ?string $rule = null ): void {
	$data = draft_ops_data( $result, $message );
	draft_ops_assert( 'registration_draft_operation_invalid' === $result->get_error_code(), 'Unexpected error code for ' . $message );
	draft_ops_assert( 400 === ( $data['status'] ?? null ), 'Operation errors must use HTTP 400: ' . $message );
	draft_ops_assert( 'operation' === $data['stage'], 'Operation errors must use the operation stage: ' . $message );
	if ( null !== $operation_index ) {
		draft_ops_assert( $operation_index === ( $data['operation_index'] ?? null ), 'Error omitted its safe operation index: ' . $message );
		draft_ops_assert( str_starts_with( $data['pointer'], '/operations/' . $operation_index ), 'Error pointer does not address the operation: ' . $message );
	}
	if ( null !== $identifier_key ) {
		draft_ops_assert( $identifier === ( $data[ $identifier_key ] ?? null ), 'Error omitted its safe identifier: ' . $message );
	}
	if ( null !== $rule ) {
		draft_ops_assert( $rule === $data['rule'], 'Unexpected rule ' . $data['rule'] . ' for ' . $message );
	}
	draft_ops_assert( false === strpos( serialize( $data ), 'never ' ), 'An invalid operation leaked a credential value: ' . $message );
}

function draft_ops_request_invalid( $result, string $message, string $rule ): void {
	$data = draft_ops_data( $result, $message );
	draft_ops_assert( 'registration_draft_operation_invalid' === $result->get_error_code(), 'Unexpected request error code for ' . $message );
	draft_ops_assert( 400 === ( $data['status'] ?? null ) && 'document' === $data['stage'], 'Request errors must be 400 document errors: ' . $message );
	draft_ops_assert( $rule === $data['rule'], 'Unexpected request rule ' . $data['rule'] . ' for ' . $message );
	draft_ops_assert( '/operations' === $data['pointer'], 'Request errors must point at the operation list: ' . $message );
	draft_ops_assert( ! isset( $data['operation_index'] ), 'Request errors must not report an operation index: ' . $message );
}

function draft_ops_stored_invalid( $result, string $message, string $rule, string $pointer ): void {
	$data = draft_ops_data( $result, $message );
	draft_ops_assert( 'registration_draft_stored_invalid' === $result->get_error_code(), 'Unexpected stored error code for ' . $message );
	draft_ops_assert( 'The saved draft cannot be edited with operations. Read the form and save a corrected draft.' === $result->get_error_message(), 'Stored errors must use the documented message: ' . $message );
	draft_ops_assert( 409 === ( $data['status'] ?? null ) && 'composition' === $data['stage'], 'Stored errors must be 409 composition errors: ' . $message );
	draft_ops_assert( ! isset( $data['operation_index'], $data['item_id'], $data['section_id'] ), 'Stored errors carry no request identifiers: ' . $message );
	draft_ops_assert( $rule === $data['rule'] && $pointer === $data['pointer'], 'Stored errors must report the first problem for ' . $message );
}

function draft_ops_account( string $id, string $key ): array {
	return [ 'id' => $id, 'kind' => 'account', 'account_key' => $key ];
}

function draft_ops_profile( string $id, string $field_key, array $extra = [] ): array {
	return array_merge( [ 'id' => $id, 'kind' => 'profile', 'field_key' => $field_key, 'required' => false ], $extra );
}

function draft_ops_control( string $id, string $control_key ): array {
	return [ 'id' => $id, 'kind' => 'control', 'control_key' => $control_key, 'required' => false ];
}

function draft_ops_base(): array {
	return [
		'schema_version' => 1,
		'form_key' => 'main',
		'title' => 'Join the network',
		'description' => 'Tell us a little about yourself.',
		'sections' => [
			[
				'id' => 'identity',
				'title' => 'Account',
				'description' => '',
				'items' => [
					draft_ops_account( 'username', 'username' ),
					draft_ops_account( 'email', 'email' ),
					draft_ops_account( 'password', 'password' ),
					draft_ops_account( 'confirm', 'confirm_password' ),
					draft_ops_profile( 'country', 'profile.country', [ 'label' => 'Country', 'help' => 'Choose a country.' ] ),
					draft_ops_control( 'member-type', 'member_type' ),
					[ 'id' => 'privacy', 'kind' => 'consent', 'consent_key' => 'privacy_notice', 'label' => 'Privacy notice' ],
				],
			],
		],
	];
}

$base = draft_ops_base();

// Ordered moves preserve every identifier and use the destination count after removal.
$moved = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'add_section', 'section' => [ 'id' => 'extra', 'title' => 'Extra', 'description' => '', 'items' => [] ], 'index' => 1 ],
	[ 'op' => 'move_section', 'section_id' => 'identity', 'index' => 1 ],
	[ 'op' => 'move_item', 'item_id' => 'country', 'section_id' => 'extra', 'index' => 0 ],
	[ 'op' => 'move_item', 'item_id' => 'country', 'section_id' => 'identity', 'index' => 4 ],
	[ 'op' => 'move_item', 'item_id' => 'country', 'section_id' => 'extra', 'index' => 0 ],
] );
draft_ops_assert( ! is_wp_error( $moved ), 'Repeated section/item moves should succeed.' );
draft_ops_assert( [ 'extra', 'identity' ] === array_column( $moved['sections'], 'id' ), 'Section moves changed IDs or stable order.' );
draft_ops_assert( [ 'country' ] === array_column( $moved['sections'][0]['items'], 'id' ), 'Repeated item moves changed or duplicated the item ID.' );
draft_ops_assert( 'profile.country' === $moved['sections'][0]['items'][0]['field_key'], 'A move discarded the item’s immutable field reference.' );
draft_ops_assert( 1 === $moved['schema_version'], 'Ordinary moves should keep schema version 1.' );
draft_ops_assert( 'Join the network' === $moved['title'], 'Operations should preserve composition metadata.' );

// A later failure rejects the entire candidate and never changes the caller's input.
$unchanged = draft_ops_base();
$snapshot = serialize( $unchanged );
$failed_late = IARF_Registration_Draft_Operations::apply( $unchanged, [
	[ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Changed only in the candidate' ] ],
	[ 'op' => 'remove_item', 'item_id' => 'missing-item' ],
] );
draft_ops_invalid( $failed_late, 'failure after a successful candidate edit', 1, 'item_id', 'missing-item', 'unknown_item' );
draft_ops_assert( $snapshot === serialize( $unchanged ), 'A failed sequence mutated the input composition.' );

// Named section/item commands preserve untouched fields and apply exact copy patches.
$edited = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Your account' ] ],
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'label' => 'Where do you live?', 'required' => true ] ],
	[ 'op' => 'add_item', 'section_id' => 'identity', 'item' => draft_ops_profile( 'region', 'profile.region' ), 'index' => 5 ],
	[ 'op' => 'remove_item', 'item_id' => 'region' ],
	[ 'op' => 'add_section', 'section' => [ 'id' => 'empty', 'title' => 'Empty', 'description' => '', 'items' => [] ], 'index' => 1 ],
	[ 'op' => 'remove_section', 'section_id' => 'empty' ],
] );
draft_ops_assert( ! is_wp_error( $edited ), 'Valid copy, add, and remove operations should succeed.' );
draft_ops_assert( 'Your account' === $edited['sections'][0]['title'], 'Section copy patch was not applied.' );
draft_ops_assert( [ 'id', 'kind', 'field_key', 'required', 'label', 'help' ] === array_keys( $edited['sections'][0]['items'][4] ), 'Item updates should preserve immutable references and omit untouched optional properties.' );
draft_ops_assert( 'Where do you live?' === $edited['sections'][0]['items'][4]['label'] && true === $edited['sections'][0]['items'][4]['required'], 'Item copy/required patch was not applied.' );
draft_ops_assert( 1 === $edited['schema_version'], 'Ordinary copy changes should keep schema version 1.' );

$account_consent_copy = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'email', 'patch' => [ 'label' => 'Account email', 'help' => 'Used for account access.' ] ],
	[ 'op' => 'update_item', 'item_id' => 'privacy', 'patch' => [ 'help' => 'Please review this notice.' ] ],
] );
draft_ops_assert( ! is_wp_error( $account_consent_copy ), 'Account and consent items should allow label/help updates.' );
draft_ops_assert( 'email' === $account_consent_copy['sections'][0]['items'][1]['account_key'] && 'Account email' === $account_consent_copy['sections'][0]['items'][1]['label'], 'Account copy update changed its immutable account key.' );
// A consent can be required on registration. Its flag is optional, so a consent without it stays optional, and a present flag must be a boolean.
$required_consent = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'privacy', 'patch' => [ 'required' => true ] ],
] );
draft_ops_assert( ! is_wp_error( $required_consent ) && true === $required_consent['sections'][0]['items'][6]['required'], 'A consent could not be marked as required on registration.' );
$optional_consent = IARF_Registration_Draft_Operations::apply( $required_consent, [
	[ 'op' => 'update_item', 'item_id' => 'privacy', 'patch' => [ 'required' => false ] ],
] );
draft_ops_assert( ! is_wp_error( $optional_consent ) && false === $optional_consent['sections'][0]['items'][6]['required'], 'A required consent could not be made optional again.' );
draft_ops_assert( is_wp_error( IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'privacy', 'patch' => [ 'required' => 'yes' ] ],
] ) ), 'A text value was accepted as the required flag of a consent.' );
$added_required = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'add_item', 'section_id' => 'identity', 'item' => [ 'id' => 'required-notice', 'kind' => 'consent', 'consent_key' => 'required_notice', 'required' => true ], 'index' => 0 ],
] );
draft_ops_assert( ! is_wp_error( $added_required ) && true === $added_required['sections'][0]['items'][0]['required'], 'A new consent could not be added as required on registration.' );
draft_ops_assert( is_wp_error( IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'add_item', 'section_id' => 'identity', 'item' => [ 'id' => 'bad-notice', 'kind' => 'consent', 'consent_key' => 'bad_notice', 'required' => 1 ], 'index' => 0 ],
] ) ), 'A consent was added with a non-boolean required flag.' );
draft_ops_assert( 'privacy_notice' === $account_consent_copy['sections'][0]['items'][6]['consent_key'] && 'Please review this notice.' === $account_consent_copy['sections'][0]['items'][6]['help'], 'Consent copy update changed its immutable consent key.' );

$profile_extensions = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'choice_source' => 'list.countries', 'widget' => 'country_picker' ] ],
] );
draft_ops_assert( ! is_wp_error( $profile_extensions ) && 'list.countries' === $profile_extensions['sections'][0]['items'][4]['choice_source'] && 'country_picker' === $profile_extensions['sections'][0]['items'][4]['widget'], 'Profile-only choice source/widget updates were rejected.' );

// V2-only surfaces and new predicate operators deliberately upgrade the composition.
$extended = draft_ops_base();
$extended['sections'][0]['items'][4]['when'] = [ 'item_id' => 'member-type', 'op' => 'eq', 'value' => 'member' ];
$extended = IARF_Registration_Draft_Operations::apply( $extended, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'selection' => [ 'min' => 1 ] ] ],
] );
draft_ops_assert( ! is_wp_error( $extended ) && 2 === $extended['schema_version'], 'Adding V2 selection rules should promote schema version to 2.' );

$width_presentation = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'presentation' => [ 'width' => 'half' ] ] ],
] );
draft_ops_assert( ! is_wp_error( $width_presentation ) && 2 === $width_presentation['schema_version'] && [ 'width' => 'half' ] === $width_presentation['sections'][0]['items'][4]['presentation'], 'Adding a V2 width presentation should promote schema version to 2.' );

$widget_presentation = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'presentation' => [ 'widget' => 'select', 'width' => 'half' ] ] ],
] );
draft_ops_invalid( $widget_presentation, 'legacy presentation widget', 0, 'item_id', 'country', 'presentation' );

$grouped_presentation_patch = [
	'width' => 'full',
	'choice_groups' => [ [ 'title' => 'Europe', 'description' => 'Read [the guide](/europe/).', 'values' => [ 'poland', 'netherlands' ] ] ],
	'choice_descriptions' => [ [ 'value' => 'poland', 'description' => 'Poland' ] ],
];
$grouped_presentation = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'member-type', 'patch' => [ 'presentation' => $grouped_presentation_patch ] ],
] );
draft_ops_assert(
	! is_wp_error( $grouped_presentation ) && 2 === $grouped_presentation['schema_version'] && $grouped_presentation_patch === $grouped_presentation['sections'][0]['items'][5]['presentation'],
	'Control items should accept presentation patches with choice groups and descriptions.'
);

$added_v2_item = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'add_item', 'section_id' => 'identity', 'item' => draft_ops_profile( 'new-choice', 'profile.new_choice', [ 'selection' => [] ] ), 'index' => 7 ],
] );
draft_ops_assert( ! is_wp_error( $added_v2_item ) && 2 === $added_v2_item['schema_version'] && 'new-choice' === $added_v2_item['sections'][0]['items'][7]['id'], 'Adding a V2 item should preserve the end index and promote the composition.' );

$predicate = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'when' => [ 'item_id' => 'member-type', 'op' => 'answered' ] ] ],
] );
draft_ops_assert( ! is_wp_error( $predicate ) && 2 === $predicate['schema_version'], 'Adding a new predicate should promote schema version to 2.' );

$legacy_predicate = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'when' => [ 'item_id' => 'member-type', 'op' => 'eq', 'value' => 'member' ] ] ],
] );
draft_ops_assert( ! is_wp_error( $legacy_predicate ) && 1 === $legacy_predicate['schema_version'], 'Existing V1 predicates should not upgrade the composition.' );

$clearable = draft_ops_base();
$clearable['schema_version'] = 2;
$clearable['sections'][0]['items'][4]['when'] = [ 'item_id' => 'member-type', 'op' => 'answered' ];
$clearable['sections'][0]['items'][4]['required_when'] = [ 'item_id' => 'member-type', 'op' => 'not_answered' ];
$clearable['sections'][0]['items'][4]['selection'] = [ 'min' => 1 ];
$clearable['sections'][0]['items'][4]['presentation'] = [ 'width' => 'half' ];
$cleared = IARF_Registration_Draft_Operations::apply( $clearable, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'when' => null, 'required_when' => null, 'selection' => null, 'presentation' => null ] ],
] );
draft_ops_assert( ! is_wp_error( $cleared ), 'Explicit nulls should clear nested optional properties.' );
foreach ( [ 'when', 'required_when', 'selection', 'presentation' ] as $cleared_key ) {
	draft_ops_assert( ! array_key_exists( $cleared_key, $cleared['sections'][0]['items'][4] ), "Explicit null should remove {$cleared_key}." );
}
draft_ops_assert( 2 === $cleared['schema_version'], 'Clearing extensions should not silently downgrade schema version.' );

// Account and consent references are immutable; unknown credential/value keys are never accepted.
foreach ( [
	[ [ 'op' => 'update_item', 'item_id' => 'email', 'patch' => [ 'required' => false ] ], 'account update beyond label/help', 'kind_mismatch' ],
	[ [ 'op' => 'update_item', 'item_id' => 'privacy', 'patch' => [ 'password' => 'never echo this credential' ] ], 'credential-shaped patch key', 'patch_shape' ],
	[ [ 'op' => 'update_item', 'item_id' => 'member-type', 'patch' => [ 'choice_source' => 'list.people' ] ], 'control choice source', 'kind_mismatch' ],
	[ [ 'op' => 'update_item', 'item_id' => 'member-type', 'patch' => [ 'widget' => 'select' ] ], 'control widget', 'kind_mismatch' ],
	[ [ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'field_key' => 'profile.other' ] ], 'immutable field reference patch', 'patch_shape' ],
	[ [ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'required' => null ] ], 'null base required value', 'patch_shape' ],
	[ [ 'op' => 'add_item', 'section_id' => 'identity', 'item' => array_merge( draft_ops_profile( 'credential', 'profile.credential' ), [ 'password' => 'never persist this value' ] ), 'index' => 0 ], 'unknown credential-shaped item key', 'item_shape' ],
] as [ $operation, $description, $rule ] ) {
	$error = IARF_Registration_Draft_Operations::apply( $base, [ $operation ] );
	draft_ops_invalid( $error, $description, 0, null, null, $rule );
	draft_ops_assert( false === strpos( serialize( $error->get_error_data() ), 'never ' ), 'An invalid operation leaked a credential value.' );
}

$account_removal = IARF_Registration_Draft_Operations::apply( $base, [ [ 'op' => 'remove_item', 'item_id' => 'password' ] ] );
draft_ops_invalid( $account_removal, 'mandatory account item removal', 0, 'item_id', 'password', 'account_item' );
$nonempty_section_removal = IARF_Registration_Draft_Operations::apply( $base, [ [ 'op' => 'remove_section', 'section_id' => 'identity' ] ] );
draft_ops_invalid( $nonempty_section_removal, 'nonempty section removal', 0, 'section_id', 'identity', 'section_not_empty' );

// Duplicate IDs, malformed IDs, missing targets, and invalid post-removal indices fail closed.
foreach ( [
	[ [ 'op' => 'add_section', 'section' => [ 'id' => 'identity', 'title' => 'Duplicate', 'description' => '', 'items' => [] ], 'index' => 1 ], 'duplicate section ID', 'duplicate_section_id' ],
	[ [ 'op' => 'add_section', 'section' => [ 'id' => 'Uppercase', 'title' => 'Bad', 'description' => '', 'items' => [] ], 'index' => 1 ], 'invalid section ID', 'section_id' ],
	[ [ 'op' => 'add_item', 'section_id' => 'identity', 'item' => draft_ops_profile( 'country', 'profile.other' ), 'index' => 0 ], 'duplicate global item ID', 'duplicate_item_id' ],
	[ [ 'op' => 'update_section', 'section_id' => 'missing', 'patch' => [ 'title' => 'No target' ] ], 'missing section', 'unknown_section' ],
	[ [ 'op' => 'update_item', 'item_id' => 'missing', 'patch' => [ 'label' => 'No target' ] ], 'missing item', 'unknown_item' ],
	[ [ 'op' => 'add_item', 'section_id' => 'identity', 'item' => draft_ops_profile( 'fresh', 'profile.fresh' ), 'index' => 99 ], 'add index outside target count', 'index' ],
	[ [ 'op' => 'move_section', 'section_id' => 'identity', 'index' => 1 ], 'move section index beyond count after removal', 'index' ],
	[ [ 'op' => 'move_item', 'item_id' => 'country', 'section_id' => 'identity', 'index' => 7 ], 'move item index beyond count after removal', 'index' ],
	[ [ 'op' => 'move_item', 'item_id' => 'country', 'section_id' => 'missing', 'index' => 0 ], 'missing move destination', 'unknown_section' ],
	[ [ 'op' => 'future_op', 'value' => 'secret-looking-value' ], 'unknown operation', 'unknown_op' ],
	[ [ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Known', 'email' => 'private@example.invalid' ] ], 'unknown section patch key', 'patch_shape' ],
] as [ $operation, $description, $rule ] ) {
	$error = IARF_Registration_Draft_Operations::apply( $base, [ $operation ] );
	draft_ops_invalid( $error, $description, 0, null, null, $rule );
}

$boolean_index = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'add_section', 'section' => [ 'id' => 'another', 'title' => 'Another', 'description' => '', 'items' => [] ], 'index' => '1' ],
] );
draft_ops_invalid( $boolean_index, 'string index instead of integer', 0, null, null, 'index' );

$wrong_operation_fields = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'move_section', 'section_id' => 'identity', 'index' => 0, 'body' => [ 'extra' => true ] ],
] );
draft_ops_invalid( $wrong_operation_fields, 'extra operation field', 0, 'section_id', 'identity', 'operation_shape' );

$negative_index = IARF_Registration_Draft_Operations::apply( $base, [
	[ 'op' => 'add_section', 'section' => [ 'id' => 'negative', 'title' => 'Negative', 'description' => '', 'items' => [] ], 'index' => -1 ],
] );
draft_ops_invalid( $negative_index, 'negative insertion index', 0, 'section_id', 'negative', 'index' );

$empty_patch = IARF_Registration_Draft_Operations::apply( $base, [ [ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [] ] ] );
draft_ops_invalid( $empty_patch, 'empty item patch', 0, 'item_id', 'country', 'patch_shape' );
$empty_operations = IARF_Registration_Draft_Operations::apply( $base, [] );
draft_ops_request_invalid( $empty_operations, 'empty operation list', 'operations_shape' );

// Enforce operation, section, item, depth, and encoded-document bounds.
$too_many_operations = array_fill( 0, 33, [ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'description' => '' ] ] );
draft_ops_request_invalid( IARF_Registration_Draft_Operations::apply( $base, $too_many_operations ), 'more than 32 operations', 'too_many_operations' );

$twenty_sections = draft_ops_base();
for ( $i = 1; $i < 20; ++$i ) {
	$twenty_sections['sections'][] = [ 'id' => 'section-' . $i, 'title' => 'Section ' . $i, 'description' => '', 'items' => [] ];
}
draft_ops_invalid( IARF_Registration_Draft_Operations::apply( $twenty_sections, [
	[ 'op' => 'add_section', 'section' => [ 'id' => 'overflow', 'title' => 'Overflow', 'description' => '', 'items' => [] ], 'index' => 20 ],
] ), 'more than 20 sections', 0, 'section_id', 'overflow', 'limit' );

$one_hundred_twenty_eight_items = draft_ops_base();
for ( $i = 7; $i < 128; ++$i ) {
	$one_hundred_twenty_eight_items['sections'][0]['items'][] = [ 'id' => sprintf( 'consent-%03d', $i ), 'kind' => 'consent', 'consent_key' => sprintf( 'notice_%03d', $i ) ];
}
draft_ops_assert( 128 === count( $one_hundred_twenty_eight_items['sections'][0]['items'] ), 'The 128-item test fixture is malformed.' );
draft_ops_invalid( IARF_Registration_Draft_Operations::apply( $one_hundred_twenty_eight_items, [
	[ 'op' => 'add_item', 'section_id' => 'identity', 'item' => [ 'id' => 'extra-item', 'kind' => 'consent', 'consent_key' => 'extra_notice' ], 'index' => 128 ],
] ), 'more than 128 items', 0, 'item_id', 'extra-item', 'limit' );

$too_deep = draft_ops_base();
$deep_value = 'leaf';
for ( $i = 0; $i < 66; ++$i ) $deep_value = [ $deep_value ];
$too_deep['sections'][0]['items'][4]['label'] = $deep_value;
draft_ops_stored_invalid( IARF_Registration_Draft_Operations::apply( $too_deep, [ [ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Changed' ] ] ] ), 'JSON depth beyond bound', 'document_shape', '' );

$too_large = draft_ops_base();
$too_large['description'] = str_repeat( 'x', 262145 );
draft_ops_stored_invalid( IARF_Registration_Draft_Operations::apply( $too_large, [ [ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Changed' ] ] ] ), 'composition larger than 256 KiB', 'document_limit', '' );

$malformed_source = draft_ops_base();
$malformed_source['extra'] = 'not part of a canonical composition';
draft_ops_stored_invalid( IARF_Registration_Draft_Operations::apply( $malformed_source, [ [ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Changed' ] ] ] ), 'unknown source composition metadata', 'document_shape', '/extra' );

$invalid_stored_item_id = draft_ops_base();
$invalid_stored_item_id['sections'][0]['items'][2]['id'] = 'Bad ID';
draft_ops_stored_invalid( IARF_Registration_Draft_Operations::apply( $invalid_stored_item_id, [ [ 'op' => 'update_section', 'section_id' => 'identity', 'patch' => [ 'title' => 'Changed' ] ] ] ), 'invalid stored item id', 'item_id', '/sections/0/items/2/id' );

// The live form bug: a control item may carry presentation without blocking unrelated edits.
$control_presentation = draft_ops_base();
$control_presentation['schema_version'] = 2;
$control_presentation['sections'][0]['items'][5]['presentation'] = [ 'width' => 'half' ];
$control_presentation_edit = IARF_Registration_Draft_Operations::apply( $control_presentation, [
	[ 'op' => 'update_item', 'item_id' => 'country', 'patch' => [ 'help' => 'Choose the country you live in.' ] ],
	[ 'op' => 'add_section', 'section' => [ 'id' => 'extra', 'title' => 'Extra', 'description' => '', 'items' => [] ], 'index' => 1 ],
] );
draft_ops_assert( ! is_wp_error( $control_presentation_edit ), 'A stored control presentation must not block unrelated edits.' );
draft_ops_assert( [ 'width' => 'half' ] === $control_presentation_edit['sections'][0]['items'][5]['presentation'], 'Unrelated edits must preserve the control presentation.' );

$control_presentation_sequence = IARF_Registration_Draft_Operations::apply( $control_presentation, [
	[ 'op' => 'add_section', 'section' => [ 'id' => 'extra', 'title' => 'Extra', 'description' => '', 'items' => [] ], 'index' => 1 ],
	[ 'op' => 'update_section', 'section_id' => 'extra', 'patch' => [ 'title' => 'Extras' ] ],
	[ 'op' => 'move_section', 'section_id' => 'extra', 'index' => 0 ],
	[ 'op' => 'add_item', 'section_id' => 'identity', 'item' => draft_ops_profile( 'region', 'profile.region' ), 'index' => 0 ],
	[ 'op' => 'move_item', 'item_id' => 'region', 'section_id' => 'extra', 'index' => 0 ],
	[ 'op' => 'move_item', 'item_id' => 'region', 'section_id' => 'identity', 'index' => 0 ],
	[ 'op' => 'remove_section', 'section_id' => 'extra' ],
] );
draft_ops_assert( ! is_wp_error( $control_presentation_sequence ), 'Every section and item operation should accept a stored control presentation.' );
draft_ops_assert( 1 === count( $control_presentation_sequence['sections'] ) && 'region' === $control_presentation_sequence['sections'][0]['items'][0]['id'], 'The full operation sequence must edit the draft as requested.' );

$empty_section = draft_ops_base();
$empty_section['sections'][0]['items'] = [];
$removed_last_section = IARF_Registration_Draft_Operations::apply( $empty_section, [ [ 'op' => 'remove_section', 'section_id' => 'identity' ] ] );
draft_ops_assert( ! is_wp_error( $removed_last_section ) && [] === $removed_last_section['sections'], 'An empty final section should be removable.' );
$rebuilt = IARF_Registration_Draft_Operations::apply( $removed_last_section, [
	[ 'op' => 'add_section', 'section' => [ 'id' => 'replacement', 'title' => 'Replacement', 'description' => '', 'items' => [] ], 'index' => 0 ],
] );
draft_ops_assert( ! is_wp_error( $rebuilt ) && 'replacement' === $rebuilt['sections'][0]['id'], 'A zero-section editing draft should accept a subsequent section addition.' );

echo "Registration draft operations test passed.\n";
