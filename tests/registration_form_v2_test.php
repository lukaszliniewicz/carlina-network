<?php
/** Focused V2 registration rule, selection, storage, and validator coverage. */

require __DIR__ . '/registration_answer_validator_test.php';

function registration_v2_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Registration V2 fixture failed: ' . $message );
	}
}

function registration_v2_item( array $items, string $item_id ): int {
	foreach ( $items as $index => $item ) {
		if ( $item['id'] === $item_id ) {
			return $index;
		}
	}
	throw new RuntimeException( 'Registration V2 fixture is missing item ' . $item_id . '.' );
}

function registration_v2_rehash( IARF_Registration_Form_Compiler $compiler, array &$compiled ): void {
	$body = $compiled;
	unset( $body['revision'] );
	$method = new ReflectionMethod( $compiler, 'content_hash' );
	$method->setAccessible( true );
	$compiled['revision'] = $method->invoke( $compiler, $body );
}

$v2_catalogue = $catalogue;
$choice_policy = new IARF_Profile_Choice_Policy();
$sources = new IARF_Profile_Choice_Sources();
$country_field = $v2_catalogue['fields']['profile.country'];
$country_policy = $country_field['policy'];
$country_policy['choice_labels'] = [ [ 'value' => 'nl', 'label' => 'Netherlands' ] ];
$country_policy['presentation'] = [ 'widget' => 'select', 'width' => 'half' ];
$country_field = $choice_policy->apply( $country_field, $country_policy, $sources );
registration_v2_assert( ! is_wp_error( $country_field ), 'The synthetic country field accepts a distinct label and policy width.' );
$v2_catalogue['fields']['profile.country'] = $country_field;
$optional_field = $v2_catalogue['fields']['profile.optional'];
$optional_policy = $optional_field['policy'];
$optional_policy['presentation'] = [ 'width' => 'half' ];
$optional_field = $choice_policy->apply( $optional_field, $optional_policy, $sources );
registration_v2_assert( ! is_wp_error( $optional_field ), 'The synthetic optional field accepts a width-only policy.' );
$v2_catalogue['fields']['profile.optional'] = $optional_field;

$v2_registry = $registry;
$v2_registry['controls']['pair_choice'] = registration_answer_control( 'multi_choice', [ 'organisation', 'chapter', 'individual', 'invited' ] );
$v2_control_keys = [ 'false_text', 'false_neq_text', 'zero_text', 'answered_text', 'missing_text', 'gated_text', 'hidden_text', 'empty_negative_text', 'v2_date_text', 'country_text' ];
foreach ( $v2_control_keys as $control_key ) {
	$v2_registry['controls'][ $control_key ] = registration_answer_control( 'text' );
}
$v2_form = registration_answer_form( [
	registration_answer_control_item( 'false-match-item', 'false_text', [ 'when' => [ 'item_id' => 'signup-flag', 'op' => 'eq', 'value' => false ] ] ),
	registration_answer_control_item( 'false-negative-match-item', 'false_neq_text', [ 'when' => [ 'item_id' => 'signup-flag', 'op' => 'neq', 'value' => true ] ] ),
	registration_answer_control_item( 'zero-match-item', 'zero_text', [ 'when' => [ 'item_id' => 'number-control-item', 'op' => 'eq', 'value' => 0 ] ] ),
	registration_answer_control_item( 'answered-zero-item', 'answered_text', [ 'when' => [ 'item_id' => 'number-control-item', 'op' => 'answered' ] ] ),
	registration_answer_control_item( 'missing-number-item', 'missing_text', [ 'when' => [ 'item_id' => 'number-control-item', 'op' => 'not_answered' ] ] ),
	registration_answer_control_item( 'gated-source-item', 'gated_text', [ 'when' => [ 'item_id' => 'signup-flag', 'op' => 'eq', 'value' => true ] ] ),
	registration_answer_control_item( 'hidden-negative-item', 'hidden_text', [ 'when' => [ 'item_id' => 'gated-source-item', 'op' => 'not_answered' ] ] ),
	registration_answer_control_item( 'empty-negative-contains-item', 'empty_negative_text', [ 'when' => [ 'item_id' => 'multi-control-item', 'op' => 'not_contains', 'value' => 'red' ] ] ),
	registration_answer_control_item( 'date-match-item', 'v2_date_text', [ 'when' => [ 'item_id' => 'birth-date-item', 'op' => 'eq', 'value' => '2024-02-29' ] ] ),
	registration_answer_control_item( 'country-value-match-item', 'country_text', [ 'when' => [ 'item_id' => 'country-item', 'op' => 'eq', 'value' => 'nl' ] ] ),
	registration_answer_control_item( 'pair-choice-item', 'pair_choice' ),
] );
$v2_form['schema_version'] = 2;
$v2_items = $v2_form['sections'][0]['items'];
$v2_items[ registration_v2_item( $v2_items, 'country-item' ) ]['presentation'] = [ 'width' => 'full' ];
$v2_items[ registration_v2_item( $v2_items, 'interests-item' ) ]['selection'] = [ 'min' => 1, 'max' => 1 ];
$v2_items[ registration_v2_item( $v2_items, 'multi-control-item' ) ]['selection'] = [
	'min' => 1,
	'max' => 1,
	'exclusive_groups' => [ [ 'red', 'blue' ] ],
	'exclude_when' => [ [ 'values' => [ 'red' ], 'when' => [ 'item_id' => 'signup-flag', 'op' => 'eq', 'value' => true ] ] ],
];
$v2_items[ registration_v2_item( $v2_items, 'pair-choice-item' ) ]['selection'] = [
	'min' => 1,
	'max' => 2,
	'exclusive_groups' => [ [ 'individual', 'invited' ] ],
];
$v2_items[ registration_v2_item( $v2_items, 'pair-choice-item' ) ]['presentation'] = [
	'width' => 'full',
	'choice_groups' => [
		[ 'title' => 'Member types', 'description' => 'Read [membership](/membership/).', 'values' => [ 'organisation', 'chapter' ] ],
		[ 'title' => 'Guests', 'description' => '', 'values' => [ 'individual', 'invited', 'retired-type' ] ],
	],
	'choice_descriptions' => [
		[ 'value' => 'organisation', 'description' => 'A member organisation.' ],
		[ 'value' => 'retired-type', 'description' => 'No longer offered.' ],
	],
];
$v2_form['sections'][0]['items'] = $v2_items;
$original_form = $v2_form;
$v2_schema = $compiler->compile( $v2_form, $v2_catalogue, $v2_registry );
registration_v2_assert( ! is_wp_error( $v2_schema ), 'The V2 composition compiles with forward references and selection rules: ' . ( is_wp_error( $v2_schema ) ? var_export( $v2_schema->get_error_data(), true ) : '' ) );
registration_v2_assert( $original_form === $v2_form, 'Compilation leaves the source composition unchanged.' );
registration_v2_assert( 2 === $v2_schema['schema_version'], 'The compiled root carries schema version 2.' );
$compiled_items = [];
foreach ( $v2_schema['sections'][0]['items'] as $item ) {
	$compiled_items[ $item['id'] ] = $item;
	registration_v2_assert( [ 'min', 'max', 'exclusive_groups', 'exclude_when' ] === array_keys( $item['selection'] ), 'Every V2 item carries canonical selection keys.' );
	registration_v2_assert( 'width' === ( array_keys( $item['presentation'] )[0] ?? null ) && in_array( $item['presentation']['width'], [ 'full', 'half' ], true ), 'Every V2 item carries a canonical width first.' );
}
registration_v2_assert( [ 'min' => null, 'max' => null, 'exclusive_groups' => [], 'exclude_when' => [] ] === $compiled_items['signup-email']['selection'], 'Account fields have no configurable selection effects.' );
registration_v2_assert( [ 'min' => null, 'max' => null, 'exclusive_groups' => [], 'exclude_when' => [] ] === $compiled_items['privacy-consent-item']['selection'] && [ 'width' => 'full' ] === $compiled_items['privacy-consent-item']['presentation'], 'Consent fields receive only empty selection rules and full width.' );
registration_v2_assert( [ 'width' => 'half' ] === $compiled_items['optional-profile-item']['presentation'], 'Field policy width is the default for V2 profile items.' );
registration_v2_assert( [ 'width' => 'full' ] === $compiled_items['country-item']['presentation'], 'An item width overrides the effective field policy width.' );
registration_v2_assert(
	[
		'width' => 'full',
		'choice_groups' => [
			[ 'title' => 'Member types', 'description' => 'Read [membership](/membership/).', 'values' => [ 'organisation', 'chapter' ] ],
			[ 'title' => 'Guests', 'description' => '', 'values' => [ 'individual', 'invited' ] ],
		],
		'choice_descriptions' => [ [ 'value' => 'organisation', 'description' => 'A member organisation.' ] ],
	] === $compiled_items['pair-choice-item']['presentation'],
	'Choice groups and descriptions compile in question choice order with stale values dropped.'
);
$unfinished_group = $v2_form;
$unfinished_group['sections'][0]['items'][ registration_v2_item( $v2_items, 'pair-choice-item' ) ]['presentation']['choice_groups'][] = [ 'title' => 'Later', 'description' => '', 'values' => [] ];
$unfinished_errors = $compiler->compile( $unfinished_group, $v2_catalogue, $v2_registry );
registration_v2_assert( is_wp_error( $unfinished_errors ) && [ 'pair-choice-item' => 'Each answer group needs at least one answer.' ] === $unfinished_errors->get_error_data()['errors'], 'A group without answers is reported at its item alone, in words the builder can show.' );
$condition_source_copy = $v2_form;
$condition_source_copy['sections'][0]['items'][ registration_v2_item( $v2_items, 'signup-flag' ) ]['help'] = 'Write <your name> here';
$condition_source_errors = $compiler->compile( $condition_source_copy, $v2_catalogue, $v2_registry );
registration_v2_assert( is_wp_error( $condition_source_errors ) && [ 'signup-flag' ] === array_keys( $condition_source_errors->get_error_data()['errors'] ), 'Bad copy on a condition source does not cascade into the items that depend on it.' );
$linked_title = $v2_form;
$linked_title['sections'][0]['items'][ registration_v2_item( $v2_items, 'pair-choice-item' ) ]['presentation']['choice_groups'][0]['title'] = 'See [the guide](/guide/)';
$linked_title_errors = $compiler->compile( $linked_title, $v2_catalogue, $v2_registry );
registration_v2_assert( is_wp_error( $linked_title_errors ) && str_starts_with( $linked_title_errors->get_error_data()['errors']['pair-choice-item'] ?? '', 'Group titles are plain text' ), 'A linked group title is named as such.' );
registration_v2_assert( [ 'value' => 'nl', 'label' => 'Netherlands' ] === $compiled_items['country-item']['choices'][0], 'Condition values and answers use stored choice values while labels remain presentation-only.' );
registration_v2_assert( '2024-02-29 00:00:00' === $compiled_items['date-match-item']['when']['value'], 'V2 date conditions normalize to the compiled midnight representation.' );

$zero_answers = [ 'signup-flag' => false, 'number-control-item' => '0', 'birth-date-item' => '2024-02-29 00:00:00', 'country-item' => 'nl', 'multi-control-item' => [] ];
$zero_evaluation = $compiler->evaluate( $v2_schema, $zero_answers );
registration_v2_assert( ! is_wp_error( $zero_evaluation ), 'Normalized false, zero, and date values evaluate: ' . ( is_wp_error( $zero_evaluation ) ? var_export( $zero_evaluation->get_error_data(), true ) : '' ) );
foreach ( [ 'false-match-item', 'false-negative-match-item', 'zero-match-item', 'answered-zero-item', 'date-match-item', 'country-value-match-item' ] as $visible_id ) {
	registration_v2_assert( in_array( $visible_id, $zero_evaluation['visible_item_ids'], true ), $visible_id . ' matches its typed V2 condition.' );
}
registration_v2_assert( ! in_array( 'missing-number-item', $zero_evaluation['visible_item_ids'], true ), 'Zero counts as an answer for not_answered.' );
registration_v2_assert( ! in_array( 'hidden-negative-item', $zero_evaluation['visible_item_ids'], true ), 'not_answered remains false when its source is hidden.' );
registration_v2_assert( ! in_array( 'empty-negative-contains-item', $zero_evaluation['visible_item_ids'], true ), 'not_contains is false for an empty multi-choice answer.' );
$missing_evaluation = $compiler->evaluate( $v2_schema, [ 'signup-flag' => false ] );
registration_v2_assert( ! is_wp_error( $missing_evaluation ) && in_array( 'missing-number-item', $missing_evaluation['visible_item_ids'], true ), 'A visible unanswered source matches not_answered.' );

$selection_evaluation = $compiler->evaluate( $v2_schema, [ 'signup-flag' => true, 'multi-control-item' => [ 'red' ], 'pair-choice-item' => [ 'organisation', 'chapter' ] ] );
registration_v2_assert( ! is_wp_error( $selection_evaluation ), 'Selection conflicts are represented as field errors rather than erasing answers.' );
registration_v2_assert( [ 'red' ] === $selection_evaluation['excluded_choices']['multi-control-item'], 'Conditional exclusion is projected using the choice storage value.' );
registration_v2_assert( 'This value does not meet the field constraints.' === $selection_evaluation['selection_errors']['multi-control-item'], 'A selected excluded value is rejected.' );
registration_v2_assert( ! isset( $selection_evaluation['selection_errors']['pair-choice-item'] ), 'Organisation and chapter may coexist under an exclusive pair group.' );
$exclusive_evaluation = $compiler->evaluate( $v2_schema, [ 'signup-flag' => false, 'pair-choice-item' => [ 'individual', 'invited' ] ] );
registration_v2_assert( ! is_wp_error( $exclusive_evaluation ) && isset( $exclusive_evaluation['selection_errors']['pair-choice-item'] ), 'Individual and invited are mutually exclusive.' );
$maximum_evaluation = $compiler->evaluate( $v2_schema, [ 'signup-flag' => false, 'multi-control-item' => [ 'red', 'blue' ] ] );
registration_v2_assert( ! is_wp_error( $maximum_evaluation ) && isset( $maximum_evaluation['selection_errors']['multi-control-item'] ), 'The maximum selection bound rejects too many selected values.' );
$minimum_evaluation = $compiler->evaluate( $v2_schema, [] );
registration_v2_assert( ! is_wp_error( $minimum_evaluation ) && isset( $minimum_evaluation['selection_errors']['interests-item'] ), 'An absent answer fails a positive minimum.' );
$forged_choice = $compiler->evaluate( $v2_schema, [ 'multi-control-item' => [ 'unknown-choice' ] ] );
registration_v2_assert( is_wp_error( $forged_choice ), 'Unknown submitted choices are rejected by compiled answer validation.' );

$answer_input = registration_answer_valid_input();
$answer_input['multi-control-item'] = [ 'blue' ];
$answer_input['pair-choice-item'] = [ 'organisation', 'chapter' ];
$valid_v2_answer = $validator->validate( $v2_schema, $v2_catalogue, $answer_input );
registration_v2_assert( is_array( $valid_v2_answer ), 'The answer validator accepts a normalized selection that satisfies the V2 rules.' );
$answer_input['multi-control-item'] = [ 'red', 'blue' ];
$forged_conflict = $validator->validate( $v2_schema, $v2_catalogue, $answer_input );
registration_v2_assert( is_wp_error( $forged_conflict ) && 'registration_values_invalid' === $forged_conflict->get_error_code(), 'The answer validator rejects a forged selection conflict.' );
$conflict_errors = $forged_conflict->get_error_data()['errors'] ?? [];
registration_v2_assert( 'This value does not meet the field constraints.' === ( $conflict_errors['multi-control-item'] ?? null ), 'Selection rejection is attached to the affected field ID with a safe message.' );

$v1_form = registration_answer_form();
$v1_new_operator = $v1_form;
$v1_new_operator['sections'][0]['items'][0]['when'] = [ 'item_id' => 'signup-flag', 'op' => 'neq', 'value' => true ];
registration_v2_assert( is_wp_error( $compiler->compile( $v1_new_operator, $catalogue, $registry ) ), 'V1 compositions reject V2 negative operators.' );
$account_effect = $v2_form;
$account_effect['sections'][0]['items'][ registration_v2_item( $account_effect['sections'][0]['items'], 'signup-email' ) ]['selection'] = [ 'min' => 1 ];
registration_v2_assert( is_wp_error( $compiler->compile( $account_effect, $v2_catalogue, $v2_registry ) ), 'V2 composition items cannot configure account selection effects.' );
$consent_effect = $v2_form;
$consent_effect['sections'][0]['items'][ registration_v2_item( $consent_effect['sections'][0]['items'], 'privacy-consent-item' ) ]['presentation'] = [ 'width' => 'half' ];
registration_v2_assert( is_wp_error( $compiler->compile( $consent_effect, $v2_catalogue, $v2_registry ) ), 'V2 composition items cannot configure consent presentation effects.' );
$v1_schema = $compiler->compile( $v1_form, $catalogue, $registry );
registration_v2_assert( ! is_wp_error( $v1_schema ), 'The legacy V1 composition remains valid.' );
$v1_empty_literal = $v1_form;
$v1_empty_literal['sections'][0]['items'][ registration_v2_item( $v1_empty_literal['sections'][0]['items'], 'optional-profile-item' ) ]['when'] = [
	'item_id' => 'display-label-item',
	'op' => 'eq',
	'value' => '',
];
$v1_empty_schema = $compiler->compile( $v1_empty_literal, $catalogue, $registry );
registration_v2_assert( ! is_wp_error( $v1_empty_schema ), 'V1 compilation preserves legacy empty free-string equality literals.' );
$v1_empty_evaluation = $compiler->evaluate( $v1_empty_schema, [ 'display-label-item' => '' ] );
registration_v2_assert( ! is_wp_error( $v1_empty_evaluation ), 'A compiled V1 empty-literal predicate remains valid during evaluation.' );
registration_v2_assert( ! in_array( 'optional-profile-item', $v1_empty_evaluation['visible_item_ids'], true ), 'An empty actual answer remains absent and never matches the legacy empty-equality predicate.' );
$v2_empty_literal = $v2_form;
$v2_empty_literal['sections'][0]['items'][ registration_v2_item( $v2_empty_literal['sections'][0]['items'], 'optional-profile-item' ) ]['when'] = [
	'item_id' => 'display-label-item',
	'op' => 'eq',
	'value' => '',
];
registration_v2_assert( is_wp_error( $compiler->compile( $v2_empty_literal, $v2_catalogue, $v2_registry ) ), 'V2 compilation continues to reject empty free-string equality literals.' );
$forged_v2_empty_literal = $v2_schema;
$forged_v2_empty_literal['sections'][0]['items'][ registration_v2_item( $forged_v2_empty_literal['sections'][0]['items'], 'optional-profile-item' ) ]['when'] = [
	'item_id' => 'display-label-item',
	'op' => 'eq',
	'value' => '',
];
registration_v2_rehash( $compiler, $forged_v2_empty_literal );
registration_v2_assert( is_wp_error( $compiler->evaluate( $forged_v2_empty_literal, [] ) ), 'Compiled V2 validation also rejects an empty free-string equality literal.' );
$forged_v1 = $v1_schema;
$forged_v1['sections'][0]['items'][0]['when'] = [ 'item_id' => 'signup-flag', 'op' => 'answered' ];
registration_v2_rehash( $compiler, $forged_v1 );
registration_v2_assert( is_wp_error( $compiler->evaluate( $forged_v1, [] ) ), 'A correctly rehashed forged V1 compiled schema still rejects V2 operators.' );
$tampered_v2 = $v2_schema;
unset( $tampered_v2['sections'][0]['items'][0]['selection'] );
registration_v2_rehash( $compiler, $tampered_v2 );
registration_v2_assert( is_wp_error( $compiler->evaluate( $tampered_v2, [] ) ), 'A correctly rehashed V2 schema with a missing canonical selection envelope is rejected.' );
$tampered_presentation = $v2_schema;
$pair_index = registration_v2_item( $tampered_presentation['sections'][0]['items'], 'pair-choice-item' );
$tampered_presentation['sections'][0]['items'][ $pair_index ]['presentation']['choice_groups'][0]['values'][0] = 'retired-type';
registration_v2_rehash( $compiler, $tampered_presentation );
registration_v2_assert( is_wp_error( $compiler->evaluate( $tampered_presentation, [] ) ), 'A compiled group value outside the final choices is rejected.' );
$bad_help_form = $v2_form;
$bad_help_form['sections'][0]['items'][ registration_v2_item( $bad_help_form['sections'][0]['items'], 'pair-choice-item' ) ]['help'] = 'Read [the rules](http://example.org/rules).';
registration_v2_assert( is_wp_error( $compiler->compile( $bad_help_form, $v2_catalogue, $v2_registry ) ), 'An item help override must use a valid link target.' );
$native_description_catalogue = $v2_catalogue;
$native_description_catalogue['fields']['profile.optional']['description'] = 'Existing field copy with ]( and a [plain bracket].';
$native_description_schema = $compiler->compile( $v2_form, $native_description_catalogue, $v2_registry );
registration_v2_assert( ! is_wp_error( $native_description_schema ), 'A native field description is default help and is not link-checked.' );

$cyclic_form = $v2_form;
$cyclic_form['sections'][0]['items'][ registration_v2_item( $cyclic_form['sections'][0]['items'], 'pair-choice-item' ) ]['selection']['exclude_when'] = [ [ 'values' => [ 'chapter' ], 'when' => [ 'item_id' => 'multi-control-item', 'op' => 'answered' ] ] ];
$cyclic_form['sections'][0]['items'][ registration_v2_item( $cyclic_form['sections'][0]['items'], 'multi-control-item' ) ]['selection']['exclude_when'][] = [ 'values' => [ 'red' ], 'when' => [ 'item_id' => 'pair-choice-item', 'op' => 'answered' ] ];
registration_v2_assert( is_wp_error( $compiler->compile( $cyclic_form, $v2_catalogue, $v2_registry ) ), 'Selection exclusion references participate in the shared cycle check.' );

$store_configuration = $configuration;
$v2_items[ registration_v2_item( $v2_items, 'interests-item' ) ]['selection'] = [ 'min' => 1, 'max' => null ];
$v2_items[ registration_v2_item( $v2_items, 'optional-profile-item' ) ]['selection'] = [];
$v2_form['sections'][0]['items'] = $v2_items;
$store_configuration['registration']['draft'] = $v2_form;
$store_snapshot = $store->read();
$store_write = $store->write( $store_snapshot, $store_configuration );
registration_v2_assert( ! empty( $store_write['ok'] ), 'The Store accepts a V2 composition through its JSON shape gate.' );
$store_roundtrip = $store->read();
registration_v2_assert( ! empty( $store_roundtrip['ok'] ) && $v2_form === $store_roundtrip['configuration']['registration']['draft'], 'Store encoding and decoding preserve V2 object/list shapes and explicit nulls.' );
$invalid_v1_selection = $store_configuration;
$invalid_v1_selection['registration']['draft'] = $v1_form;
$invalid_v1_selection['registration']['draft']['sections'][0]['items'][0]['selection'] = [];
registration_v2_assert( [] !== $store->validate( $invalid_v1_selection ), 'The Store rejects V2 selection fields under a V1 composition.' );
$unknown_v2_item_key = $store_configuration;
$unknown_v2_item_key['registration']['draft']['sections'][0]['items'][0]['unrecognized'] = true;
registration_v2_assert( [] !== $store->validate( $unknown_v2_item_key ), 'The Store rejects unknown V2 item keys.' );

echo "Registration V2 fixture passed.\n";
