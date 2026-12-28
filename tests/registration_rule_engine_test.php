<?php
/** Focused pure acceptance fixture for registration conditions and selection rules. */

define( 'ABSPATH', __DIR__ );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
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

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';

function rule_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function rule_expect_error( mixed $result, string $field_id, string $message ): void {
	rule_assert( is_wp_error( $result ), 'Expected rule error: ' . $message );
	rule_assert( 'registration_rule_invalid' === $result->get_error_code(), 'Unexpected error code: ' . $message );
	$data = $result->get_error_data();
	rule_assert( is_array( $data ) && 400 === ( $data['status'] ?? null ), 'Rule error must use HTTP 400 data.' );
	rule_assert( is_array( $data['errors'] ?? null ), 'Rule error must expose an errors map.' );
	if ( '' !== $field_id ) {
		rule_assert( array_key_exists( $field_id, $data['errors'] ), 'Rule details must identify the target field.' );
		foreach ( array_keys( $data['errors'] ) as $detail_key ) {
			rule_assert( is_string( $detail_key ) && '' !== $detail_key, 'Rule detail keys must be field identifiers.' );
		}
	}
	rule_assert( ! str_contains( serialize( $data ), 'private-condition-value' ), 'Rule errors must not expose condition literals.' );
}

function rule_item( string $id, string $kind, string $value_kind, array $values = [], array $selection = [] ): array {
	$choices = [];
	foreach ( $values as $value => $label ) {
		$choices[] = [ 'value' => $value, 'label' => $label ];
	}
	$item = [ 'id' => $id, 'kind' => $kind, 'value_kind' => $value_kind, 'choices' => $choices ];
	if ( [] !== $selection ) {
		$item['selection'] = $selection;
	}
	return $item;
}

$engine = new IARF_Registration_Rule_Engine();
$items = [
	'bool-source' => rule_item( 'bool-source', 'control', 'boolean' ),
	'number-source' => rule_item( 'number-source', 'profile', 'number' ),
	'multi-source' => rule_item( 'multi-source', 'profile', 'multi_choice', [ 'red' => 'Red label', 'blue' => 'Blue label' ] ),
	'date-source' => rule_item( 'date-source', 'profile', 'date' ),
	'choice-source' => rule_item( 'choice-source', 'profile', 'single_choice', [ 'stored-value' => 'Human label' ] ),
	'consent-source' => rule_item( 'consent-source', 'consent', 'boolean' ),
	'account-source' => rule_item( 'account-source', 'account', 'text' ),
	'text-source' => rule_item( 'text-source', 'profile', 'text' ),
	'target' => rule_item( 'target', 'profile', 'text' ),
];

// Boolean false and numeric zero are answered values and compare without coercion.
$dependencies = [];
$leaves = 0;
$raw_bool_condition = [ 'item_id' => 'bool-source', 'op' => 'eq', 'value' => false ];
$raw_bool_snapshot = serialize( $raw_bool_condition );
$condition = $engine->normalize_condition( $raw_bool_condition, 'target', $items, $dependencies, $leaves );
rule_assert( $raw_bool_snapshot === serialize( $raw_bool_condition ), 'Condition normalization must not mutate the input condition.' );
rule_assert( [ 'item_id' => 'bool-source', 'op' => 'eq', 'value' => false ] === $condition, 'Boolean false must remain a typed condition literal.' );
rule_assert( [ 'target' => [ 'bool-source' ] ] === $dependencies && 1 === $leaves, 'A normalized leaf must record its dependency and count.' );
rule_assert( $engine->matches( $condition, $items, [ 'bool-source' => false ], [ 'bool-source' => true ] ), 'False must be an answered boolean and match false.' );
rule_assert( ! $engine->matches( $condition, $items, [ 'bool-source' => 0 ], [ 'bool-source' => true ] ), 'Boolean matching must not coerce numeric zero.' );

$empty_literal = [ 'item_id' => 'text-source', 'op' => 'eq', 'value' => '' ];
rule_expect_error( $engine->normalize_condition( $empty_literal, 'target', $items, $dependencies, $leaves ), 'target', 'empty string literals remain disabled by default' );
$legacy_empty_literal = $engine->normalize_condition( $empty_literal, 'target', $items, $dependencies, $leaves, 1, false, true );
rule_assert( [ 'item_id' => 'text-source', 'op' => 'eq', 'value' => '' ] === $legacy_empty_literal, 'The explicit legacy compatibility flag preserves empty equality literals for free text.' );
rule_assert( ! $engine->matches( $legacy_empty_literal, $items, [ 'text-source' => '' ], [ 'text-source' => true ] ), 'A preserved empty equality literal remains inert when the actual answer is empty.' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'choice-source', 'op' => 'eq', 'value' => '' ], 'target', $items, $dependencies, $leaves, 1, false, true ), 'target', 'the compatibility flag does not enable empty choice literals' );

$number = $engine->normalize_condition( [ 'item_id' => 'number-source', 'op' => 'eq', 'value' => 0 ], 'target', $items, $dependencies, $leaves );
rule_assert( $engine->matches( $number, $items, [ 'number-source' => '0.0' ], [ 'number-source' => true ] ), 'Finite numeric strings must compare with numeric literals.' );
rule_assert( ! $engine->matches( $number, $items, [ 'number-source' => 'not-a-number' ], [ 'number-source' => true ] ), 'Invalid numeric answers must not match.' );
$not_number = $engine->normalize_condition( [ 'item_id' => 'number-source', 'op' => 'neq', 'value' => 0 ], 'target', $items, $dependencies, $leaves );
rule_assert( ! $engine->matches( $not_number, $items, [], [ 'number-source' => true ] ), 'neq must be false for an absent answer.' );
rule_assert( ! $engine->matches( $not_number, $items, [ 'number-source' => '' ], [ 'number-source' => true ] ), 'neq must be false for an empty answer.' );
rule_assert( $engine->matches( $not_number, $items, [ 'number-source' => 2 ], [ 'number-source' => true ] ), 'neq must match a different non-empty numeric answer.' );

// Presence operators treat missing, null, whitespace, and empty lists consistently.
$answered = $engine->normalize_condition( [ 'item_id' => 'multi-source', 'op' => 'answered' ], 'target', $items, $dependencies, $leaves );
$not_answered = $engine->normalize_condition( [ 'item_id' => 'multi-source', 'op' => 'not_answered' ], 'target', $items, $dependencies, $leaves );
rule_assert( ! $engine->matches( $answered, $items, [], [ 'multi-source' => true ] ), 'answered must be false when the answer is absent.' );
rule_assert( $engine->matches( $not_answered, $items, [], [ 'multi-source' => true ] ), 'not_answered must be true for a visible absent source.' );
rule_assert( $engine->matches( $not_answered, $items, [ 'multi-source' => [] ], [ 'multi-source' => true ] ), 'not_answered must be true for an empty multi-choice answer.' );
rule_assert( ! $engine->matches( $not_answered, $items, [], [ 'multi-source' => false ] ), 'A hidden source makes even not_answered false.' );
rule_assert( ! $engine->matches( $not_answered, $items, [], [] ), 'A missing visibility entry is hidden.' );
rule_assert( $engine->matches( $answered, $items, [ 'multi-source' => [ 'red' ] ], [ 'multi-source' => true ] ), 'A non-empty list must be answered.' );

$contains = $engine->normalize_condition( [ 'item_id' => 'multi-source', 'op' => 'contains', 'value' => 'red' ], 'target', $items, $dependencies, $leaves );
$not_contains = $engine->normalize_condition( [ 'item_id' => 'multi-source', 'op' => 'not_contains', 'value' => 'red' ], 'target', $items, $dependencies, $leaves );
rule_assert( $engine->matches( $contains, $items, [ 'multi-source' => [ 'red', 'blue' ] ], [ 'multi-source' => true ] ), 'contains must use exact stored choice values.' );
rule_assert( ! $engine->matches( $contains, $items, [ 'multi-source' => [ 'blue' ] ], [ 'multi-source' => true ] ), 'contains must not match a different choice.' );
rule_assert( $engine->matches( $not_contains, $items, [ 'multi-source' => [ 'blue' ] ], [ 'multi-source' => true ] ), 'not_contains must match a non-empty list without the value.' );
rule_assert( ! $engine->matches( $not_contains, $items, [ 'multi-source' => [] ], [ 'multi-source' => true ] ), 'not_contains must be false for an empty answer.' );

// Dates normalize to midnight; compiled rules accept only that normalized form.
$raw_date = [ 'item_id' => 'date-source', 'op' => 'eq', 'value' => '2026-10-13' ];
$date = $engine->normalize_condition( $raw_date, 'target', $items, $dependencies, $leaves );
rule_assert( '2026-10-13 00:00:00' === ( $date['value'] ?? null ), 'A date literal must normalize to midnight.' );
rule_assert( $engine->matches( $date, $items, [ 'date-source' => '2026-10-13 00:00:00' ], [ 'date-source' => true ] ), 'A normalized date answer must match.' );
rule_expect_error( $engine->normalize_condition( $raw_date, 'target', $items, $dependencies, $leaves, 1, true ), 'target', 'compiled rules reject raw dates' );
$compiled_date = $engine->normalize_condition( [ 'item_id' => 'date-source', 'op' => 'eq', 'value' => '2026-10-13 00:00:00' ], 'target', $items, $dependencies, $leaves, 1, true );
rule_assert( '2026-10-13 00:00:00' === ( $compiled_date['value'] ?? null ), 'Compiled dates must retain their canonical form.' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'date-source', 'op' => 'eq', 'value' => '2026-02-30' ], 'target', $items, $dependencies, $leaves ), 'target', 'invalid calendar dates' );

// Labels are presentation only; rules refer to the listed storage value.
$stored_choice = $engine->normalize_condition( [ 'item_id' => 'choice-source', 'op' => 'eq', 'value' => 'stored-value' ], 'target', $items, $dependencies, $leaves );
rule_assert( $engine->matches( $stored_choice, $items, [ 'choice-source' => 'stored-value' ], [ 'choice-source' => true ] ), 'The stored choice value must match.' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'choice-source', 'op' => 'eq', 'value' => 'Human label' ], 'target', $items, $dependencies, $leaves ), 'target', 'labels are not rule values' );

// Consent is a boolean source; account fields, self references, and missing IDs are forbidden.
$consent_condition = $engine->normalize_condition( [ 'item_id' => 'consent-source', 'op' => 'eq', 'value' => false ], 'target', $items, $dependencies, $leaves );
rule_assert( ! is_wp_error( $consent_condition ), 'Consent booleans may be condition sources.' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'account-source', 'op' => 'answered' ], 'target', $items, $dependencies, $leaves ), 'target', 'account sources are forbidden' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'target', 'op' => 'answered' ], 'target', $items, $dependencies, $leaves ), 'target', 'self references are forbidden' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'absent', 'op' => 'answered' ], 'target', $items, $dependencies, $leaves ), 'target', 'missing sources are forbidden' );
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'bool-source', 'op' => 'answered' ], 'absent-target', $items, $dependencies, $leaves ), 'absent-target', 'the rule target must exist' );

// Exact key sets, group sizes, depth, and the shared 128-leaf ceiling are enforced.
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'bool-source', 'op' => 'eq', 'value' => false, 'extra' => 'private-condition-value' ], 'target', $items, $dependencies, $leaves ), 'target', 'unknown condition keys' );
rule_expect_error( $engine->normalize_condition( [ 'all' => [] ], 'target', $items, $dependencies, $leaves ), 'target', 'empty groups' );
$too_many_children = [ 'any' => array_fill( 0, 17, [ 'item_id' => 'bool-source', 'op' => 'answered' ] ) ];
rule_expect_error( $engine->normalize_condition( $too_many_children, 'target', $items, $dependencies, $leaves ), 'target', 'groups over sixteen children' );
$deep = [ 'item_id' => 'bool-source', 'op' => 'answered' ];
for ( $index = 0; $index < 4; ++$index ) {
	$deep = [ 'all' => [ $deep ] ];
}
rule_expect_error( $engine->normalize_condition( $deep, 'target', $items, $dependencies, $leaves ), 'target', 'condition leaves deeper than four levels' );
$exact_depth = [ 'all' => [ [ 'all' => [ [ 'all' => [ [ 'item_id' => 'bool-source', 'op' => 'answered' ] ] ] ] ] ] ];
rule_assert( ! is_wp_error( $engine->normalize_condition( $exact_depth, 'target', $items, $dependencies, $leaves ) ), 'A leaf at depth four must be accepted.' );
$large_condition = [ 'all' => [] ];
for ( $group_index = 0; $group_index < 8; ++$group_index ) {
	$large_condition['all'][] = [ 'all' => array_fill( 0, 16, [ 'item_id' => 'bool-source', 'op' => 'answered' ] ) ];
}
$shared_leaves = 0;
$budget_dependencies = [];
rule_assert( ! is_wp_error( $engine->normalize_condition( $large_condition, 'target', $items, $budget_dependencies, $shared_leaves ) ) && 128 === $shared_leaves, 'Exactly 128 leaves must be accepted.' );
$before_failure_dependencies = $budget_dependencies;
rule_expect_error( $engine->normalize_condition( [ 'item_id' => 'bool-source', 'op' => 'answered' ], 'target', $items, $budget_dependencies, $shared_leaves ), 'target', 'leaves over the shared maximum' );
rule_assert( 128 === $shared_leaves && $before_failure_dependencies === $budget_dependencies, 'A failed normalization must not partially change dependency state.' );

// Stable topological ordering and cycle detection.
$ordered = $engine->order( [ 'first', 'second', 'third' ], [ 'first' => [ 'third' ] ] );
rule_assert( [ 'second', 'third', 'first' ] === $ordered, 'Ready items must retain their input order while dependencies come first.' );
rule_expect_error( $engine->order( [ 'first', 'second' ], [ 'first' => [ 'second' ], 'second' => [ 'first' ] ] ), 'first', 'dependency cycles' );

$selection_items = [
	'status' => rule_item( 'status', 'profile', 'single_choice', [ 'pending' => 'Pending label', 'approved' => 'Approved label' ] ),
	'member-kind' => rule_item( 'member-kind', 'profile', 'multi_choice', [
		'individual' => 'Individual label',
		'org' => 'Organization label',
		'chapter' => 'Chapter label',
		'invited' => 'Invited label',
	] ),
];
$selection_rules = [
	'min' => 1,
	'max' => 3,
	'exclusive_groups' => [ [ 'individual', 'invited' ] ],
	'exclude_when' => [
		[ 'values' => [ 'org' ], 'when' => [ 'item_id' => 'status', 'op' => 'eq', 'value' => 'pending' ] ],
		[ 'values' => [ 'chapter' ], 'when' => [ 'item_id' => 'status', 'op' => 'eq', 'value' => 'pending' ] ],
	],
];
$original_rules = serialize( $selection_rules );
$selection_dependencies = [];
$selection_leaves = 0;
$normalized_selection = $engine->normalize_selection( $selection_rules, 'member-kind', $selection_items, $selection_dependencies, $selection_leaves );
rule_assert( ! is_wp_error( $normalized_selection ), 'A valid selection policy must normalize.' );
rule_assert( [ 'min', 'max', 'exclusive_groups', 'exclude_when' ] === array_keys( $normalized_selection ), 'Selection output must use the exact canonical root keys.' );
rule_assert( [ [ 'individual', 'invited' ] ] === $normalized_selection['exclusive_groups'], 'Exclusive groups must be canonicalized.' );
rule_assert( [ 'member-kind' => [ 'status' ] ] === $selection_dependencies && 2 === $selection_leaves, 'Conditional exclusions must use the common dependency graph and leaf count.' );
rule_assert( $original_rules === serialize( $selection_rules ), 'Selection normalization must not mutate the input rules.' );
$cleared_selection = $engine->normalize_selection( [ 'min' => null, 'max' => null ], 'member-kind', $selection_items, $selection_dependencies, $selection_leaves );
rule_assert( [ 'min' => null, 'max' => null, 'exclusive_groups' => [], 'exclude_when' => [] ] === $cleared_selection, 'Explicit null bounds must clear to the canonical empty selection state.' );
$selection_items['member-kind']['selection'] = $normalized_selection;
$selection_before_state = serialize( [ $selection_items, [ 'status' => 'pending', 'member-kind' => [ 'org', 'chapter' ] ], [ 'status' => true, 'member-kind' => true ] ] );
$state = $engine->selection_state( $selection_items, [ 'status' => 'pending', 'member-kind' => [ 'org', 'chapter' ] ], [ 'status' => true, 'member-kind' => true ] );
rule_assert( [ 'org', 'chapter' ] === ( $state['excluded_choices']['member-kind'] ?? null ), 'Matching exclusion rules must union values in field-choice order.' );
rule_assert( isset( $state['selection_errors']['member-kind'] ), 'A present answer containing excluded values must fail selection validation.' );
rule_assert( $selection_before_state === serialize( [ $selection_items, [ 'status' => 'pending', 'member-kind' => [ 'org', 'chapter' ] ], [ 'status' => true, 'member-kind' => true ] ] ), 'Selection evaluation must not mutate items or answers.' );

$allowed_pair = $engine->selection_state( $selection_items, [ 'status' => 'approved', 'member-kind' => [ 'org', 'chapter' ] ], [ 'status' => true, 'member-kind' => true ] );
rule_assert( ! isset( $allowed_pair['selection_errors']['member-kind'] ), 'Organization and chapter choices may coexist.' );
$exclusive_pair = $engine->selection_state( $selection_items, [ 'status' => 'approved', 'member-kind' => [ 'individual', 'invited' ] ], [ 'status' => true, 'member-kind' => true ] );
rule_assert( isset( $exclusive_pair['selection_errors']['member-kind'] ), 'Individual and invited choices must conflict as a pair.' );
$missing_min = $engine->selection_state( $selection_items, [ 'status' => 'approved' ], [ 'status' => true, 'member-kind' => true ] );
rule_assert( isset( $missing_min['selection_errors']['member-kind'] ), 'An absent answer must fail when min is positive.' );
$too_many = $engine->selection_state( $selection_items, [ 'status' => 'approved', 'member-kind' => [ 'individual', 'org', 'chapter', 'invited' ] ], [ 'status' => true, 'member-kind' => true ] );
rule_assert( isset( $too_many['selection_errors']['member-kind'] ), 'Present answers over max must fail.' );
$hidden_target = $engine->selection_state( $selection_items, [ 'status' => 'pending', 'member-kind' => [ 'org' ] ], [ 'status' => true, 'member-kind' => false ] );
rule_assert( [] === $hidden_target['excluded_choices'] && [] === $hidden_target['selection_errors'], 'Hidden targets must not produce selection output.' );

// The compiler owns unknown-choice rejection; this helper evaluates selection semantics only.
$forged_choice = $engine->selection_state( $selection_items, [ 'status' => 'approved', 'member-kind' => [ 'forged-value' ] ], [ 'status' => true, 'member-kind' => true ] );
rule_assert( ! isset( $forged_choice['selection_errors']['member-kind'] ), 'Unknown choice membership remains the existing compiler validator responsibility.' );

// Bounds, listed values, duplicate groups, target kinds, and compiled shapes are rejected.
$bad_selection_cases = [
	[ [ 'min' => 5 ], 'bounds must fit available choices' ],
	[ [ 'min' => 3, 'max' => 2 ], 'min cannot exceed max' ],
	[ [ 'max' => 5 ], 'max cannot exceed available choices' ],
	[ [ 'exclusive_groups' => [ [ 'individual', 'typo' ] ] ], 'groups must use listed values' ],
	[ [ 'exclusive_groups' => [ [ 'individual', 'invited' ], [ 'invited', 'individual' ] ] ], 'duplicate groups are order independent' ],
	[ [ 'exclude_when' => [ [ 'values' => [ 'typo' ], 'when' => [ 'item_id' => 'status', 'op' => 'answered' ] ] ] ], 'exclusions must use listed values' ],
];
foreach ( $bad_selection_cases as [ $bad_rules, $case_message ] ) {
	rule_expect_error( $engine->normalize_selection( $bad_rules, 'member-kind', $selection_items, $selection_dependencies, $selection_leaves ), 'member-kind', $case_message );
}
rule_expect_error( $engine->normalize_selection( [ 'min' => 1 ], 'status', $selection_items, $selection_dependencies, $selection_leaves ), 'status', 'bounds apply only to multi-choice targets' );
$account_target = [ 'account-target' => rule_item( 'account-target', 'account', 'text' ) ];
rule_expect_error( $engine->normalize_selection( [ 'exclusive_groups' => [ [ 'a', 'b' ] ] ], 'account-target', $account_target, $selection_dependencies, $selection_leaves ), 'account-target', 'account targets cannot carry selection rules' );
$consent_target = [ 'consent-target' => rule_item( 'consent-target', 'consent', 'boolean' ) ];
rule_expect_error( $engine->normalize_selection( [ 'min' => 1 ], 'consent-target', $consent_target, $selection_dependencies, $selection_leaves ), 'consent-target', 'consent targets cannot carry selection rules' );

$compiled_rules = $normalized_selection;
rule_assert( ! is_wp_error( $engine->normalize_selection( $compiled_rules, 'member-kind', $selection_items, $selection_dependencies, $selection_leaves, true ) ), 'Canonical compiled selection must validate.' );
rule_expect_error( $engine->normalize_selection( [ 'min' => 1 ], 'member-kind', $selection_items, $selection_dependencies, $selection_leaves, true ), 'member-kind', 'compiled selection must have the full canonical shape' );
$malformed_compiled_items = $selection_items;
$malformed_compiled_items['member-kind']['selection'] = [ 'min' => 1 ];
$malformed_compiled = $engine->selection_state( $malformed_compiled_items, [], [ 'member-kind' => true ] );
rule_assert( isset( $malformed_compiled['selection_errors']['member-kind'] ), 'Malformed compiled selection must surface a safe error instead of being trusted.' );

// Conditional selection dependencies participate in cycle detection.
$cycle_items = [
	'alpha' => rule_item( 'alpha', 'profile', 'multi_choice', [ 'a' => 'A', 'b' => 'B' ] ),
	'beta' => rule_item( 'beta', 'profile', 'multi_choice', [ 'a' => 'A', 'b' => 'B' ] ),
];
$cycle_dependencies = [];
$cycle_leaves = 0;
$alpha_rules = $engine->normalize_selection( [ 'exclude_when' => [ [ 'values' => [ 'a' ], 'when' => [ 'item_id' => 'beta', 'op' => 'answered' ] ] ] ], 'alpha', $cycle_items, $cycle_dependencies, $cycle_leaves );
$beta_rules = $engine->normalize_selection( [ 'exclude_when' => [ [ 'values' => [ 'b' ], 'when' => [ 'item_id' => 'alpha', 'op' => 'answered' ] ] ] ], 'beta', $cycle_items, $cycle_dependencies, $cycle_leaves );
rule_assert( ! is_wp_error( $alpha_rules ) && ! is_wp_error( $beta_rules ), 'Each exclusion rule may normalize before combined graph validation.' );
rule_expect_error( $engine->order( [ 'alpha', 'beta' ], $cycle_dependencies ), 'alpha', 'selection dependency cycles' );

echo "Registration rule engine checks passed.\n";
