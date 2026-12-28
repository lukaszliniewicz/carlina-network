<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Normalizes and evaluates pure registration conditions and selection rules. */
final class IARF_Registration_Rule_Engine {
	private const INVALID_MESSAGE = 'Registration rules are invalid.';
	private const UNAVAILABLE_MESSAGE = 'This field is unavailable.';
	private const CONSTRAINT_MESSAGE = 'This value does not meet the field constraints.';
	private const MAX_DEPTH = 4;
	private const MAX_GROUP_CHILDREN = 16;
	private const MAX_LEAVES = 128;
	private const MAX_SELECTION_RULES = 32;
	private const MAX_SELECTION_VALUES = 16;
	private const MAX_SELECTION_BOUND = 1000;
	private const STRING_KINDS = [ 'text', 'textarea', 'phone', 'url', 'single_choice' ];
	private const SOURCE_KINDS = [ 'profile', 'control', 'consent' ];

	/**
	 * Normalize one condition and add its source references to the dependency graph.
	 *
	 * @return array|WP_Error|null
	 */
	public function normalize_condition( mixed $condition, string $self_id, array $items, array &$dependencies, int &$leaves, int $depth = 1, bool $compiled = false, bool $allow_empty_literal = false ): array|WP_Error|null {
		if ( null === $condition ) {
			return null;
		}

		$working_dependencies = $dependencies;
		$working_leaves = $leaves;
		$normalized = $this->normalize_condition_node( $condition, $self_id, $items, $working_dependencies, $working_leaves, $depth, $compiled, $allow_empty_literal );
		if ( is_wp_error( $normalized ) ) {
			return $this->rule_error( [ $self_id ] );
		}

		$dependencies = $working_dependencies;
		$leaves = $working_leaves;
		return $normalized;
	}

	/** Evaluate a normalized condition against already normalized answers and visibility. */
	public function matches( array $condition, array $items, array $answers, array $visible ): bool {
		return $this->matches_node( $condition, $items, $answers, $visible, 1 );
	}

	private function matches_node( array $condition, array $items, array $answers, array $visible, int $depth ): bool {
		if ( $depth > self::MAX_DEPTH ) {
			return false;
		}
		if ( $this->has_exact_keys( $condition, [ 'all' ] ) || $this->has_exact_keys( $condition, [ 'any' ] ) ) {
			$operator = array_key_exists( 'all', $condition ) ? 'all' : 'any';
			$children = $condition[ $operator ];
			if ( ! is_array( $children ) || ! array_is_list( $children ) || [] === $children || count( $children ) > self::MAX_GROUP_CHILDREN ) {
				return false;
			}
			if ( 'all' === $operator ) {
				foreach ( $children as $child ) {
					if ( ! is_array( $child ) || ! $this->matches_node( $child, $items, $answers, $visible, $depth + 1 ) ) {
						return false;
					}
				}
				return true;
			}
			foreach ( $children as $child ) {
				if ( is_array( $child ) && $this->matches_node( $child, $items, $answers, $visible, $depth + 1 ) ) {
					return true;
				}
			}
			return false;
		}

		if ( ! is_string( $condition['item_id'] ?? null ) ) {
			return false;
		}
		$item_id = $condition['item_id'];
		$source = $items[ $item_id ] ?? null;
		if ( ! is_array( $source ) || ( $source['id'] ?? null ) !== $item_id || ! $this->source_is_eligible( $source )
			|| null === $this->choice_values( $source ) || ! $this->visible( $visible, $item_id )
		) {
			return false;
		}
		$has_answer = array_key_exists( $item_id, $answers );
		$answer = $has_answer ? $answers[ $item_id ] : null;
		$op = $condition['op'] ?? null;

		if ( 'answered' === $op || 'not_answered' === $op ) {
			if ( ! $this->has_exact_keys( $condition, [ 'item_id', 'op' ] ) ) {
				return false;
			}
			$is_answered = $has_answer && ! $this->answer_is_empty( $answer );
			return 'answered' === $op ? $is_answered : ! $is_answered;
		}
		if ( ! $has_answer || ! $this->has_exact_keys( $condition, [ 'item_id', 'op', 'value' ] ) || $this->answer_is_empty( $answer ) ) {
			return false;
		}

		$literal = $this->normalize_literal( $op, $source, $condition['value'], true );
		if ( null === $literal ) {
			return false;
		}
		$value_kind = $source['value_kind'];
		if ( 'contains' === $op || 'not_contains' === $op ) {
			if ( ! is_array( $answer ) || ! array_is_list( $answer ) ) {
				return false;
			}
			$contains = in_array( $literal, $answer, true );
			return 'contains' === $op ? $contains : ! $contains;
		}
		if ( 'number' === $value_kind ) {
			$numeric_answer = $this->finite_number( $answer, true );
			if ( null === $numeric_answer ) {
				return false;
			}
			return 'eq' === $op ? $numeric_answer === (float) $literal : $numeric_answer !== (float) $literal;
		}
		if ( 'eq' === $op ) {
			return $answer === $literal;
		}
		if ( 'neq' === $op ) {
			return $answer !== $literal;
		}
		return false;
	}

	/** Return a stable dependency-first ordering, preserving input order among ready items. */
	public function order( array $item_ids, array $dependencies ): array|WP_Error {
		if ( ! array_is_list( $item_ids ) ) {
			return $this->rule_error( $this->valid_ids( $item_ids ) );
		}
		$position = [];
		foreach ( $item_ids as $index => $item_id ) {
			if ( ! is_string( $item_id ) || '' === $item_id || isset( $position[ $item_id ] ) ) {
				return $this->rule_error( $this->valid_ids( $item_ids ) );
			}
			$position[ $item_id ] = $index;
		}

		$known = array_fill_keys( $item_ids, true );
		$indegree = array_fill_keys( $item_ids, 0 );
		$dependents = array_fill_keys( $item_ids, [] );
		foreach ( $dependencies as $item_id => $refs ) {
			if ( ! is_string( $item_id ) || ! isset( $known[ $item_id ] ) || ! is_array( $refs ) || ! array_is_list( $refs ) ) {
				return $this->rule_error( is_string( $item_id ) ? [ $item_id ] : $this->valid_ids( $item_ids ) );
			}
			$seen = [];
			foreach ( $refs as $dependency ) {
				if ( ! is_string( $dependency ) || ! isset( $known[ $dependency ] ) ) {
					return $this->rule_error( [ $item_id ] );
				}
				if ( isset( $seen[ $dependency ] ) ) {
					continue;
				}
				$seen[ $dependency ] = true;
				++$indegree[ $item_id ];
				$dependents[ $dependency ][] = $item_id;
			}
		}

		$order = [];
		$emitted = [];
		while ( count( $order ) < count( $item_ids ) ) {
			$ready = null;
			foreach ( $item_ids as $item_id ) {
				if ( ! isset( $emitted[ $item_id ] ) && 0 === $indegree[ $item_id ] ) {
					$ready = $item_id;
					break;
				}
			}
			if ( null === $ready ) {
				$remaining = [];
				foreach ( $item_ids as $item_id ) {
					if ( ! isset( $emitted[ $item_id ] ) ) {
						$remaining[] = $item_id;
					}
				}
				return $this->rule_error( $remaining );
			}
			$emitted[ $ready ] = true;
			$order[] = $ready;
			foreach ( $dependents[ $ready ] as $dependent ) {
				--$indegree[ $dependent ];
			}
		}

		return $order;
	}

	/**
	 * Normalize selection bounds, mutually exclusive groups, and conditional exclusions.
	 *
	 * @return array|WP_Error
	 */
	public function normalize_selection( mixed $rules, string $self_id, array $items, array &$dependencies, int &$leaves, bool $compiled = false ): array|WP_Error {
		$empty = [ 'min' => null, 'max' => null, 'exclusive_groups' => [], 'exclude_when' => [] ];
		if ( null === $rules ) {
			return $empty;
		}
		if ( ! is_array( $rules ) || ( $compiled
			? ! $this->has_exact_keys( $rules, [ 'min', 'max', 'exclusive_groups', 'exclude_when' ] )
			: ! $this->keys_are_allowed( $rules, [ 'min', 'max', 'exclusive_groups', 'exclude_when' ] )
		) ) {
			return $this->rule_error( [ $self_id ] );
		}

		$working_dependencies = $dependencies;
		$working_leaves = $leaves;
		$item = $items[ $self_id ] ?? null;
		if ( ! is_array( $item ) || ( $item['id'] ?? null ) !== $self_id || ! is_string( $item['kind'] ?? null ) || ! is_string( $item['value_kind'] ?? null ) ) {
			return $this->rule_error( [ $self_id ] );
		}

		$min = $rules['min'] ?? null;
		$max = $rules['max'] ?? null;
		if ( ( null !== $min && ( ! is_int( $min ) || $min < 0 || $min > self::MAX_SELECTION_BOUND ) )
			|| ( null !== $max && ( ! is_int( $max ) || $max < 0 || $max > self::MAX_SELECTION_BOUND ) )
			|| ( null !== $min && null !== $max && $min > $max )
		) {
			return $this->rule_error( [ $self_id ] );
		}

		$groups = $rules['exclusive_groups'] ?? [];
		$exclusions = $rules['exclude_when'] ?? [];
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || count( $groups ) > self::MAX_SELECTION_RULES
			|| ! is_array( $exclusions ) || ! array_is_list( $exclusions ) || count( $exclusions ) > self::MAX_SELECTION_RULES
		) {
			return $this->rule_error( [ $self_id ] );
		}
		$nonempty = null !== $min || null !== $max || [] !== $groups || [] !== $exclusions;
		if ( $nonempty && ! in_array( $item['kind'], [ 'profile', 'control' ], true ) ) {
			return $this->rule_error( [ $self_id ] );
		}

		$choice_values = $this->choice_values( $item );
		if ( null === $choice_values ) {
			return $this->rule_error( [ $self_id ] );
		}
		if ( ( null !== $min || null !== $max ) && 'multi_choice' !== $item['value_kind'] ) {
			return $this->rule_error( [ $self_id ] );
		}
		if ( ( null !== $min && $min > count( $choice_values ) ) || ( null !== $max && $max > count( $choice_values ) ) ) {
			return $this->rule_error( [ $self_id ] );
		}

		$normalized_groups = [];
		$group_signatures = [];
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! array_is_list( $group ) || count( $group ) < 2 || count( $group ) > self::MAX_SELECTION_VALUES ) {
				return $this->rule_error( [ $self_id ] );
			}
			$values = $this->normalize_listed_values( $group, $choice_values );
			if ( null === $values ) {
				return $this->rule_error( [ $self_id ] );
			}
			sort( $values, SORT_STRING );
			$signature = serialize( $values );
			if ( isset( $group_signatures[ $signature ] ) ) {
				return $this->rule_error( [ $self_id ] );
			}
			$group_signatures[ $signature ] = true;
			$normalized_groups[] = $values;
		}
		usort( $normalized_groups, static fn( array $left, array $right ): int => strcmp( serialize( $left ), serialize( $right ) ) );

		$normalized_exclusions = [];
		$can_exclude = in_array( $item['value_kind'], [ 'single_choice', 'multi_choice' ], true )
			|| ( 'text' === $item['value_kind'] && [] !== $choice_values );
		if ( [] !== $exclusions && ! $can_exclude ) {
			return $this->rule_error( [ $self_id ] );
		}
		foreach ( $exclusions as $entry ) {
			if ( ! is_array( $entry ) || ! $this->has_exact_keys( $entry, [ 'values', 'when' ] )
				|| ! is_array( $entry['values'] ) || ! array_is_list( $entry['values'] ) || [] === $entry['values']
				|| ! is_array( $entry['when'] )
			) {
				return $this->rule_error( [ $self_id ] );
			}
			$values = $this->normalize_listed_values( $entry['values'], $choice_values );
			if ( null === $values ) {
				return $this->rule_error( [ $self_id ] );
			}
			sort( $values, SORT_STRING );
			$when = $this->normalize_condition_node( $entry['when'], $self_id, $items, $working_dependencies, $working_leaves, 1, $compiled );
			if ( is_wp_error( $when ) ) {
				return $this->rule_error( [ $self_id ] );
			}
			$normalized_exclusions[] = [ 'values' => $values, 'when' => $when ];
		}

		$normalized = [
			'min' => $min,
			'max' => $max,
			'exclusive_groups' => $normalized_groups,
			'exclude_when' => $normalized_exclusions,
		];
		$dependencies = $working_dependencies;
		$leaves = $working_leaves;
		return $normalized;
	}

	/** Evaluate visible targets' exclusions and selection constraints without changing answers. */
	public function selection_state( array $items, array $answers, array $visible ): array {
		$dependencies = [];
		$leaves = 0;
		$normalized = [];
		$invalid = [];
		foreach ( $items as $item_id => $item ) {
			if ( ! is_string( $item_id ) || ! is_array( $item ) ) {
				continue;
			}
			$selection = $item['selection'] ?? null;
			$result = $this->normalize_selection( $selection, $item_id, $items, $dependencies, $leaves, true );
			if ( is_wp_error( $result ) ) {
				$invalid[ $item_id ] = true;
				continue;
			}
			$normalized[ $item_id ] = $result;
		}

		$ordered = $this->order( array_values( array_filter( array_keys( $items ), 'is_string' ) ), $dependencies );
		if ( is_wp_error( $ordered ) ) {
			foreach ( $normalized as $item_id => $selection ) {
				if ( $this->selection_is_nonempty( $selection ) ) {
					$invalid[ $item_id ] = true;
				}
			}
		}

		$excluded_choices = [];
		$selection_errors = [];
		foreach ( $items as $item_id => $item ) {
			if ( ! is_string( $item_id ) || ! is_array( $item ) || ! $this->visible( $visible, $item_id ) ) {
				continue;
			}
			if ( isset( $invalid[ $item_id ] ) || ! isset( $normalized[ $item_id ] ) ) {
				$selection_errors[ $item_id ] = self::UNAVAILABLE_MESSAGE;
				continue;
			}
			$selection = $normalized[ $item_id ];
			if ( ! $this->selection_is_nonempty( $selection ) ) {
				continue;
			}

			$choice_values = $this->choice_values( $item );
			if ( null === $choice_values ) {
				$selection_errors[ $item_id ] = self::UNAVAILABLE_MESSAGE;
				continue;
			}
			$excluded_set = [];
			foreach ( $selection['exclude_when'] as $entry ) {
				if ( $this->matches( $entry['when'], $items, $answers, $visible ) ) {
					foreach ( $entry['values'] as $value ) {
						$excluded_set[ $value ] = true;
					}
				}
			}
			$excluded = [];
			foreach ( $choice_values as $value ) {
				if ( isset( $excluded_set[ $value ] ) ) {
					$excluded[] = $value;
				}
			}
			$excluded_choices[ $item_id ] = $excluded;

			$has_answer = array_key_exists( $item_id, $answers );
			if ( ! $has_answer ) {
				if ( null !== $selection['min'] && $selection['min'] > 0 ) {
					$selection_errors[ $item_id ] = self::CONSTRAINT_MESSAGE;
				}
				continue;
			}

			$selected = $this->selected_values( $item, $answers[ $item_id ] );
			if ( null === $selected ) {
				$selection_errors[ $item_id ] = self::CONSTRAINT_MESSAGE;
				continue;
			}
			$selected_set = array_fill_keys( $selected, true );
			$selected_count = count( $selected_set );
			$invalid_selection = null !== $selection['min'] && $selected_count < $selection['min'];
			$invalid_selection = $invalid_selection || ( null !== $selection['max'] && $selected_count > $selection['max'] );
			foreach ( $selected_set as $value => $_selected ) {
				if ( isset( $excluded_set[ $value ] ) ) {
					$invalid_selection = true;
				}
			}
			foreach ( $selection['exclusive_groups'] as $group ) {
				$members = 0;
				foreach ( $group as $value ) {
					if ( isset( $selected_set[ $value ] ) ) {
						++$members;
					}
				}
				if ( $members > 1 ) {
					$invalid_selection = true;
				}
			}
			if ( $invalid_selection ) {
				$selection_errors[ $item_id ] = self::CONSTRAINT_MESSAGE;
			}
		}

		return [ 'excluded_choices' => $excluded_choices, 'selection_errors' => $selection_errors ];
	}

	private function normalize_condition_node( mixed $condition, string $self_id, array $items, array &$dependencies, int &$leaves, int $depth, bool $compiled, bool $allow_empty_literal = false ): array|WP_Error {
		if ( ! is_array( $condition ) || $depth < 1 || $depth > self::MAX_DEPTH || $leaves < 0 || $leaves > self::MAX_LEAVES ) {
			return $this->rule_error( [ $self_id ] );
		}
		$target = $items[ $self_id ] ?? null;
		if ( ! is_array( $target ) || ( $target['id'] ?? null ) !== $self_id ) {
			return $this->rule_error( [ $self_id ] );
		}

		if ( $this->has_exact_keys( $condition, [ 'item_id', 'op' ] ) || $this->has_exact_keys( $condition, [ 'item_id', 'op', 'value' ] ) ) {
			$item_id = $condition['item_id'];
			$op = $condition['op'];
			if ( ! is_string( $item_id ) || '' === $item_id || $item_id === $self_id || ! isset( $items[ $item_id ] ) || ! is_array( $items[ $item_id ] ) ) {
				return $this->rule_error( [ $self_id ] );
			}
			$source = $items[ $item_id ];
			if ( ( $source['id'] ?? null ) !== $item_id || ! $this->source_is_eligible( $source ) || ! is_string( $op ) ) {
				return $this->rule_error( [ $self_id ] );
			}

			$has_value = array_key_exists( 'value', $condition );
			if ( in_array( $op, [ 'answered', 'not_answered' ], true ) ) {
				if ( $has_value ) {
					return $this->rule_error( [ $self_id ] );
				}
				$normalized = [ 'item_id' => $item_id, 'op' => $op ];
			} else {
				if ( ! $has_value ) {
					return $this->rule_error( [ $self_id ] );
				}
				$literal = $this->normalize_literal( $op, $source, $condition['value'], $compiled, $allow_empty_literal );
				if ( null === $literal ) {
					return $this->rule_error( [ $self_id ] );
				}
				$normalized = [ 'item_id' => $item_id, 'op' => $op, 'value' => $literal ];
			}

			++$leaves;
			if ( $leaves > self::MAX_LEAVES ) {
				return $this->rule_error( [ $self_id ] );
			}
			if ( ! isset( $dependencies[ $self_id ] ) ) {
				$dependencies[ $self_id ] = [];
			}
			if ( ! is_array( $dependencies[ $self_id ] ) || ! array_is_list( $dependencies[ $self_id ] ) ) {
				return $this->rule_error( [ $self_id ] );
			}
			if ( ! in_array( $item_id, $dependencies[ $self_id ], true ) ) {
				$dependencies[ $self_id ][] = $item_id;
			}
			return $normalized;
		}

		if ( $this->has_exact_keys( $condition, [ 'all' ] ) || $this->has_exact_keys( $condition, [ 'any' ] ) ) {
			$operator = array_key_exists( 'all', $condition ) ? 'all' : 'any';
			$children = $condition[ $operator ];
			if ( ! is_array( $children ) || ! array_is_list( $children ) || [] === $children || count( $children ) > self::MAX_GROUP_CHILDREN ) {
				return $this->rule_error( [ $self_id ] );
			}
			$normalized_children = [];
			foreach ( $children as $child ) {
				$normalized_child = $this->normalize_condition_node( $child, $self_id, $items, $dependencies, $leaves, $depth + 1, $compiled, $allow_empty_literal );
				if ( is_wp_error( $normalized_child ) ) {
					return $this->rule_error( [ $self_id ] );
				}
				$normalized_children[] = $normalized_child;
			}
			return [ $operator => $normalized_children ];
		}

		return $this->rule_error( [ $self_id ] );
	}

	private function normalize_literal( mixed $op, array $source, mixed $value, bool $compiled, bool $allow_empty_literal = false ): mixed {
		$value_kind = $source['value_kind'] ?? null;
		if ( ! is_string( $value_kind ) ) {
			return null;
		}
		$choice_values = $this->choice_values( $source );
		if ( null === $choice_values ) {
			return null;
		}
		if ( in_array( $op, [ 'contains', 'not_contains' ], true ) ) {
			return 'multi_choice' === $value_kind && is_string( $value ) && '' !== trim( $value ) && in_array( $value, $choice_values, true ) ? $value : null;
		}
		if ( ! in_array( $op, [ 'eq', 'neq' ], true ) ) {
			return null;
		}
		if ( 'number' === $value_kind ) {
			return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) ? $value : null;
		}
		if ( 'boolean' === $value_kind ) {
			return is_bool( $value ) ? $value : null;
		}
		if ( 'date' === $value_kind ) {
			return $this->normalize_date( $value, $compiled );
		}
		$empty_free_string = $allow_empty_literal
			&& in_array( $value_kind, [ 'text', 'textarea', 'phone', 'url' ], true )
			&& [] === $choice_values
			&& '' === $value;
		if ( ! in_array( $value_kind, self::STRING_KINDS, true ) || ! is_string( $value ) || ( '' === trim( $value ) && ! $empty_free_string ) ) {
			return null;
		}
		if ( ( 'single_choice' === $value_kind || [] !== $choice_values ) && ! in_array( $value, $choice_values, true ) ) {
			return null;
		}
		return $value;
	}

	private function normalize_date( mixed $value, bool $compiled ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$pattern = $compiled
			? '/\A([0-9]{4})-([0-9]{2})-([0-9]{2}) 00:00:00\z/D'
			: '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D';
		if ( 1 !== preg_match( $pattern, $value, $matches ) ) {
			return null;
		}
		$year = (int) $matches[1];
		$month = (int) $matches[2];
		$day = (int) $matches[3];
		if ( $year < 1 || ! checkdate( $month, $day, $year ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d 00:00:00', $year, $month, $day );
	}

	private function source_is_eligible( array $source ): bool {
		$kind = $source['kind'] ?? null;
		$value_kind = $source['value_kind'] ?? null;
		if ( ! in_array( $kind, self::SOURCE_KINDS, true ) || ! is_string( $value_kind ) ) {
			return false;
		}
		if ( 'consent' === $kind ) {
			return 'boolean' === $value_kind;
		}
		return in_array( $value_kind, [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice', 'boolean' ], true );
	}

	private function choice_values( array $item ): ?array {
		$choices = $item['choices'] ?? null;
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) ) {
			return null;
		}
		$values = [];
		$seen = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! $this->has_exact_keys( $choice, [ 'value', 'label' ] )
				|| ! is_string( $choice['value'] ) || '' === trim( $choice['value'] )
				|| ! is_string( $choice['label'] ) || '' === trim( $choice['label'] )
				|| isset( $seen[ $choice['value'] ] )
			) {
				return null;
			}
			$seen[ $choice['value'] ] = true;
			$values[] = $choice['value'];
		}
		return $values;
	}

	private function normalize_listed_values( array $values, array $choice_values ): ?array {
		$normalized = [];
		$seen = [];
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || '' === trim( $value ) || isset( $seen[ $value ] ) || ! in_array( $value, $choice_values, true ) ) {
				return null;
			}
			$seen[ $value ] = true;
			$normalized[] = $value;
		}
		return $normalized;
	}

	private function answer_is_empty( mixed $answer ): bool {
		if ( null === $answer ) {
			return true;
		}
		if ( is_string( $answer ) ) {
			return '' === trim( $answer );
		}
		return is_array( $answer ) && [] === $answer;
	}

	private function finite_number( mixed $value, bool $allow_string ): ?float {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( (float) $value ) ? (float) $value : null;
		}
		if ( ! $allow_string || ! is_string( $value ) || '' === $value || trim( $value ) !== $value || ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			return null;
		}
		return (float) $value;
	}

	private function selected_values( array $item, mixed $answer ): ?array {
		if ( null === $answer || ( is_string( $answer ) && '' === trim( $answer ) ) || ( is_array( $answer ) && [] === $answer ) ) {
			return [];
		}
		if ( 'multi_choice' === ( $item['value_kind'] ?? null ) ) {
			if ( ! is_array( $answer ) || ! array_is_list( $answer ) ) {
				return null;
			}
			$values = [];
			foreach ( $answer as $value ) {
				if ( ! is_string( $value ) ) {
					return null;
				}
				$values[] = $value;
			}
			return $values;
		}
		return is_string( $answer ) ? [ $answer ] : null;
	}

	private function selection_is_nonempty( array $selection ): bool {
		return null !== ( $selection['min'] ?? null ) || null !== ( $selection['max'] ?? null )
			|| [] !== ( $selection['exclusive_groups'] ?? [] ) || [] !== ( $selection['exclude_when'] ?? [] );
	}

	private function has_exact_keys( array $value, array $keys ): bool {
		if ( count( $value ) !== count( $keys ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private function keys_are_allowed( array $value, array $allowed ): bool {
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	private function visible( array $visible, string $item_id ): bool {
		return ! empty( $visible[ $item_id ] );
	}

	private function valid_ids( array $values ): array {
		$ids = [];
		foreach ( $values as $value ) {
			if ( is_string( $value ) && '' !== $value && ! in_array( $value, $ids, true ) ) {
				$ids[] = $value;
			}
		}
		return $ids;
	}

	private function rule_error( array $field_ids ): WP_Error {
		$errors = [];
		foreach ( $field_ids as $field_id ) {
			if ( is_string( $field_id ) && '' !== $field_id ) {
				$errors[ $field_id ] = self::INVALID_MESSAGE;
			}
		}
		return new WP_Error( 'registration_rule_invalid', self::INVALID_MESSAGE, [ 'status' => 400, 'errors' => $errors ] );
	}
}
