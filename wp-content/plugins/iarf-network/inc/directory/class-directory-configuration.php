<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure validation and reference helpers for a member directory composition.
 *
 * The composition stores stable profile field keys and registered member-type
 * slugs only. It does not resolve fields, query members, or change Native data.
 */
final class IARF_Directory_Configuration {
	public const ICONS = [ 'location-dot', 'users', 'building', 'id-badge', 'tag', 'globe', 'user', 'handshake', 'heart' ];
	private const FILTER_KINDS = [ 'single_choice', 'multi_choice', 'text' ];
	private const DETAIL_KINDS = [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ];
	private const MAX_LABEL_LENGTH = 200;

	/** Return the generic, opt-in-safe composition. */
	public static function empty(): array {
		return [
			'schema_version' => 1,
			'filters' => [],
			'details' => [],
			'summary_field' => null,
			'member_types' => [],
			'defaults' => [ 'sort' => 'active', 'view' => 'grid' ],
			'value_rules' => [],
		];
	}

	/** @return array<string,string> */
	public static function validate( array $composition ): array {
		$errors = [];
		if ( ! self::exact_keys( $composition, [ 'schema_version', 'filters', 'details', 'summary_field', 'member_types', 'defaults', 'value_rules' ] ) ) {
			return [ 'directory' => 'Directory configuration is invalid.' ];
		}
		if ( 1 !== ( $composition['schema_version'] ?? null ) ) {
			$errors['schema_version'] = 'Directory configuration is invalid.';
		}

		$filters = $composition['filters'] ?? null;
		if ( ! is_array( $filters ) || ! array_is_list( $filters ) || count( $filters ) > 12 ) {
			$errors['filters'] = 'Directory configuration is invalid.';
			$filters = [];
		}
		self::validate_field_rows( $filters, 'filters', [ 'field_key', 'label' ], $errors );

		$details = $composition['details'] ?? null;
		if ( ! is_array( $details ) || ! array_is_list( $details ) || count( $details ) > 12 ) {
			$errors['details'] = 'Directory configuration is invalid.';
			$details = [];
		}
		self::validate_field_rows( $details, 'details', [ 'field_key', 'label', 'icon' ], $errors );
		foreach ( $details as $index => $detail ) {
			if ( is_array( $detail ) && ! in_array( $detail['icon'] ?? null, self::ICONS, true ) ) {
				$errors[ 'details.' . $index . '.icon' ] = 'Directory configuration is invalid.';
			}
		}

		$summary = $composition['summary_field'] ?? null;
		if ( null !== $summary && ! self::valid_field_key( $summary ) ) {
			$errors['summary_field'] = 'Directory configuration is invalid.';
		}

		$member_types = $composition['member_types'] ?? null;
		if ( ! is_array( $member_types ) || ! array_is_list( $member_types ) || count( $member_types ) > 30 ) {
			$errors['member_types'] = 'Directory configuration is invalid.';
			$member_types = [];
		}
		$seen_slugs = [];
		foreach ( $member_types as $index => $member_type ) {
			$path = 'member_types.' . $index;
			if ( ! is_array( $member_type ) || ! self::exact_keys( $member_type, [ 'slug', 'label' ] ) ) {
				$errors[ $path ] = 'Directory configuration is invalid.';
				continue;
			}
			$slug = $member_type['slug'] ?? null;
			if ( ! self::valid_slug( $slug, 200 ) || isset( $seen_slugs[ $slug ] ) ) {
				$errors[ $path . '.slug' ] = 'Directory configuration is invalid.';
			} else {
				$seen_slugs[ $slug ] = true;
			}
			if ( ! self::valid_text( $member_type['label'] ?? null, true ) ) {
				$errors[ $path . '.label' ] = 'Directory configuration is invalid.';
			}
		}

		$defaults = $composition['defaults'] ?? null;
		if ( ! is_array( $defaults ) || ! self::exact_keys( $defaults, [ 'sort', 'view' ] )
			|| ! in_array( $defaults['sort'] ?? null, [ 'active', 'newest', 'alphabetical' ], true )
			|| ! in_array( $defaults['view'] ?? null, [ 'grid', 'list' ], true )
		) {
			$errors['defaults'] = 'Directory configuration is invalid.';
		}

		$rules = $composition['value_rules'] ?? null;
		if ( ! is_array( $rules ) || ! array_is_list( $rules ) || count( $rules ) > 100 ) {
			$errors['value_rules'] = 'Directory configuration is invalid.';
			$rules = [];
		}
		$seen_rule_fields = [];
		$badge_definitions = [];
		foreach ( $rules as $index => $rule ) {
			$path = 'value_rules.' . $index;
			if ( ! is_array( $rule ) || ! self::exact_keys( $rule, [ 'field_key', 'excluded_values', 'labels', 'badges' ] ) ) {
				$errors[ $path ] = 'Directory configuration is invalid.';
				continue;
			}
			$field_key = $rule['field_key'] ?? null;
			if ( ! self::valid_field_key( $field_key ) || isset( $seen_rule_fields[ $field_key ] ) ) {
				$errors[ $path . '.field_key' ] = 'Directory configuration is invalid.';
			} else {
				$seen_rule_fields[ $field_key ] = true;
			}
			self::validate_string_list( $rule['excluded_values'] ?? null, $path . '.excluded_values', $errors );

			$labels = $rule['labels'] ?? null;
			if ( ! is_array( $labels ) || ! array_is_list( $labels ) || count( $labels ) > 100 ) {
				$errors[ $path . '.labels' ] = 'Directory configuration is invalid.';
				$labels = [];
			}
			$seen_label_values = [];
			foreach ( $labels as $label_index => $label ) {
				$label_path = $path . '.labels.' . $label_index;
				if ( ! is_array( $label ) || ! self::exact_keys( $label, [ 'value', 'label' ] ) ) {
					$errors[ $label_path ] = 'Directory configuration is invalid.';
					continue;
				}
				$value = $label['value'] ?? null;
				if ( ! self::valid_text( $value ) || isset( $seen_label_values[ $value ] ) ) {
					$errors[ $label_path . '.value' ] = 'Directory configuration is invalid.';
				} else {
					$seen_label_values[ $value ] = true;
				}
				if ( ! self::valid_text( $label['label'] ?? null ) ) {
					$errors[ $label_path . '.label' ] = 'Directory configuration is invalid.';
				}
			}

			$badges = $rule['badges'] ?? null;
			if ( ! is_array( $badges ) || ! array_is_list( $badges ) || count( $badges ) > 100 ) {
				$errors[ $path . '.badges' ] = 'Directory configuration is invalid.';
				$badges = [];
			}
			$seen_badge_values = [];
			foreach ( $badges as $badge_index => $badge ) {
				$badge_path = $path . '.badges.' . $badge_index;
				if ( ! is_array( $badge ) || ! self::exact_keys( $badge, [ 'value', 'id', 'label', 'icon' ] ) ) {
					$errors[ $badge_path ] = 'Directory configuration is invalid.';
					continue;
				}
				$value = $badge['value'] ?? null;
				if ( ! self::valid_text( $value ) || isset( $seen_badge_values[ $value ] ) ) {
					$errors[ $badge_path . '.value' ] = 'Directory configuration is invalid.';
				} else {
					$seen_badge_values[ $value ] = true;
				}
				$id = $badge['id'] ?? null;
				$label = $badge['label'] ?? null;
				$icon = $badge['icon'] ?? null;
				if ( ! self::valid_slug( $id, 64 ) ) {
					$errors[ $badge_path . '.id' ] = 'Directory configuration is invalid.';
				}
				if ( ! self::valid_text( $label ) ) {
					$errors[ $badge_path . '.label' ] = 'Directory configuration is invalid.';
				}
				if ( ! in_array( $icon, self::ICONS, true ) ) {
					$errors[ $badge_path . '.icon' ] = 'Directory configuration is invalid.';
				}
				if ( self::valid_slug( $id, 64 ) && self::valid_text( $label ) && in_array( $icon, self::ICONS, true ) ) {
					if ( isset( $badge_definitions[ $id ] ) && [ $label, $icon ] !== $badge_definitions[ $id ] ) {
						$errors[ $badge_path . '.id' ] = 'Directory configuration is invalid.';
					} else {
						$badge_definitions[ $id ] = [ $label, $icon ];
					}
				}
			}
		}

		return $errors;
	}

	/** @return string[] Unique stable field keys in composition order. */
	public static function references( array $composition ): array {
		$references = [];
		$seen = [];
		foreach ( [ 'filters', 'details' ] as $list_key ) {
			$items = $composition[ $list_key ] ?? [];
			if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				$key = is_array( $item ) ? ( $item['field_key'] ?? null ) : null;
				if ( is_string( $key ) && ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$references[] = $key;
				}
			}
		}
		$summary = $composition['summary_field'] ?? null;
		if ( is_string( $summary ) && ! isset( $seen[ $summary ] ) ) {
			$seen[ $summary ] = true;
			$references[] = $summary;
		}
		$rules = $composition['value_rules'] ?? [];
		if ( ! is_array( $rules ) || ! array_is_list( $rules ) ) {
			$rules = [];
		}
		foreach ( $rules as $rule ) {
			$key = is_array( $rule ) ? ( $rule['field_key'] ?? null ) : null;
			if ( is_string( $key ) && ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$references[] = $key;
			}
		}
		return $references;
	}

	/**
	 * Validate selected references and capabilities against the current catalogue.
	 * Native consistency and per-member privacy remain the directory runtime's job.
	 *
	 * @return array<string,string>
	 */
	public static function validate_catalogue( array $composition, array $catalogue, array $member_types ): array {
		$errors = self::validate( $composition );
		if ( [] !== $errors ) {
			return $errors;
		}
		$fields = $catalogue['fields'] ?? null;
		if ( ! is_array( $fields ) || ( [] !== $fields && array_is_list( $fields ) ) ) {
			$errors['catalogue'] = 'Directory field catalogue is unavailable.';
			return $errors;
		}

		foreach ( self::references( $composition ) as $field_key ) {
			$field = $fields[ $field_key ] ?? null;
			if ( ! self::valid_bound_field( $field, $field_key ) ) {
				$errors[ 'references.' . $field_key ] = 'Directory field reference is unavailable.';
				continue;
			}
			$policy = $field['policy'] ?? null;
			if ( ! is_array( $policy ) || true !== ( $policy['enabled'] ?? null ) || false !== ( $policy['archived'] ?? null ) ) {
				$errors[ 'references.' . $field_key ] = 'Directory field is disabled or archived.';
			}
		}

		foreach ( $composition['filters'] ?? [] as $index => $filter ) {
			$field_key = is_array( $filter ) ? ( $filter['field_key'] ?? null ) : null;
			$field = is_string( $field_key ) ? ( $fields[ $field_key ] ?? null ) : null;
			if ( is_array( $field ) && ! self::filter_eligible( $field ) ) {
				$errors[ 'filters.' . $index . '.field_key' ] = 'Directory field cannot be used as a filter.';
			}
		}

		foreach ( $composition['details'] ?? [] as $index => $detail ) {
			$field_key = is_array( $detail ) ? ( $detail['field_key'] ?? null ) : null;
			if ( is_string( $field_key ) ) {
				$field = $fields[ $field_key ] ?? null;
				if ( is_array( $field ) && ! self::detail_eligible( $field ) ) {
					$errors[ 'details.' . $index . '.field_key' ] = 'Directory field cannot be projected safely.';
				}
			}
		}

		$summary = $composition['summary_field'] ?? null;
		if ( is_string( $summary ) ) {
			$field = $fields[ $summary ] ?? null;
			if ( is_array( $field ) && ! self::detail_eligible( $field ) ) {
				$errors['summary_field'] = 'Directory field cannot be projected safely.';
			}
		}

		foreach ( $composition['value_rules'] ?? [] as $index => $rule ) {
			$field_key = is_array( $rule ) ? ( $rule['field_key'] ?? null ) : null;
			$field = is_string( $field_key ) ? ( $fields[ $field_key ] ?? null ) : null;
			if ( is_array( $field ) && ! self::detail_eligible( $field ) && ! self::filter_eligible( $field ) ) {
				$errors[ 'value_rules.' . $index . '.field_key' ] = 'Directory field cannot be used for value rules.';
			}
		}

		$registry = self::member_type_registry( $member_types );
		if ( null === $registry ) {
			$errors['member_types'] = 'Directory member-type registry is unavailable.';
			return $errors;
		}
		foreach ( $composition['member_types'] ?? [] as $index => $member_type ) {
			$slug = is_array( $member_type ) ? ( $member_type['slug'] ?? null ) : null;
			if ( is_string( $slug ) && ! isset( $registry[ $slug ] ) ) {
				$errors[ 'member_types.' . $index . '.slug' ] = 'Directory member type is unavailable.';
			}
		}

		return $errors;
	}

	/** Return whether a bound field has finite scalar filter options and safe defaults. */
	public static function filter_eligible( array $field ): bool {
		if ( ! self::detail_eligible( $field ) || ! in_array( $field['kind'] ?? null, self::FILTER_KINDS, true ) ) {
			return false;
		}
		return [] !== self::effective_choice_values( $field );
	}

	private static function validate_field_rows( array $rows, string $path, array $expected_keys, array &$errors ): void {
		$seen = [];
		foreach ( $rows as $index => $row ) {
			$row_path = $path . '.' . $index;
			if ( ! is_array( $row ) || ! self::exact_keys( $row, $expected_keys ) ) {
				$errors[ $row_path ] = 'Directory configuration is invalid.';
				continue;
			}
			$field_key = $row['field_key'] ?? null;
			if ( ! self::valid_field_key( $field_key ) || isset( $seen[ $field_key ] ) ) {
				$errors[ $row_path . '.field_key' ] = 'Directory configuration is invalid.';
			} else {
				$seen[ $field_key ] = true;
			}
			if ( ! self::valid_text( $row['label'] ?? null, true ) ) {
				$errors[ $row_path . '.label' ] = 'Directory configuration is invalid.';
			}
		}
	}

	private static function validate_string_list( $values, string $path, array &$errors ): void {
		if ( ! is_array( $values ) || ! array_is_list( $values ) || count( $values ) > 100 ) {
			$errors[ $path ] = 'Directory configuration is invalid.';
			return;
		}
		$seen = [];
		foreach ( $values as $index => $value ) {
			if ( ! self::valid_text( $value ) || isset( $seen[ $value ] ) ) {
				$errors[ $path . '.' . $index ] = 'Directory configuration is invalid.';
			} else {
				$seen[ $value ] = true;
			}
		}
	}

	private static function valid_bound_field( $field, $field_key ): bool {
		return is_array( $field ) && self::valid_field_key( $field_key )
			&& ! str_starts_with( $field_key, 'buddypress.' )
			&& ( $field['field_key'] ?? null ) === $field_key
			&& 'buddypress' === ( $field['source']['provider'] ?? null )
			&& is_int( $field['source']['field_id'] ?? null )
			&& $field['source']['field_id'] > 0;
	}

	/** Return whether a bound field is eligible for a safe directory detail projection. */
	public static function detail_eligible( array $field ): bool {
		$policy = $field['policy'] ?? null;
		$visibility = $field['visibility'] ?? null;
		if ( ! self::valid_bound_field( $field, $field['field_key'] ?? null )
			|| ! in_array( $field['kind'] ?? null, self::DETAIL_KINDS, true )
			|| ! is_array( $policy ) || true !== ( $policy['enabled'] ?? null ) || false !== ( $policy['archived'] ?? null )
			|| ! is_array( $visibility ) || ! in_array( $visibility['default_visibility'] ?? null, [ 'public', 'loggedin' ], true )
			|| [] !== ( $field['member_types'] ?? null )
		) {
			return false;
		}
		return true;
	}

	/** @return string[] */
	private static function effective_choice_values( array $field, bool $allow_empty = false ): array {
		$choices = $field['choices'] ?? null;
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) || count( $choices ) > 1000 ) {
			return [];
		}
		$retired = $field['policy']['retired_choices'] ?? [];
		if ( ! is_array( $retired ) || ! array_is_list( $retired ) ) {
			return [];
		}
		$values = [];
		$seen = [];
		foreach ( $choices as $choice ) {
			$value = is_array( $choice ) ? ( $choice['value'] ?? null ) : null;
			$label = is_array( $choice ) ? ( $choice['label'] ?? null ) : null;
			if ( ! self::valid_text( $value ) || ! self::valid_text( $label, true ) || isset( $seen[ $value ] ) ) {
				return [];
			}
			$seen[ $value ] = true;
			if ( ! in_array( $value, $retired, true ) ) {
				$values[] = $value;
			}
		}
		return $allow_empty || [] !== $values ? $values : [];
	}

	private static function member_type_registry( array $member_types ): ?array {
		if ( ! array_is_list( $member_types ) ) {
			return null;
		}
		$registry = [];
		foreach ( $member_types as $member_type ) {
			if ( ! is_array( $member_type ) || ! self::exact_keys( $member_type, [ 'id', 'label' ] )
				|| ! self::valid_slug( $member_type['id'] ?? null, 200 )
				|| ! self::valid_text( $member_type['label'] ?? null )
				|| isset( $registry[ $member_type['id'] ] )
			) {
				return null;
			}
			$registry[ $member_type['id'] ] = $member_type['label'];
		}
		return $registry;
	}

	private static function valid_field_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/\A[a-z][a-z0-9_.-]{1,127}\z/D', $key )
			&& ! str_starts_with( $key, 'buddypress.' );
	}

	private static function valid_slug( $slug, int $maximum_length ): bool {
		return is_string( $slug ) && strlen( $slug ) <= $maximum_length
			&& 1 === preg_match( '/\A[a-z0-9][a-z0-9_-]*\z/D', $slug );
	}

	private static function valid_text( $value, bool $allow_empty = false ): bool {
		if ( ! is_string( $value ) || ( ! $allow_empty && '' === $value ) || 1 !== preg_match( '//u', $value ) || str_contains( $value, "\0" ) ) {
			return false;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : preg_match_all( '/./us', $value, $matches );
		return false !== $length && $length <= self::MAX_LABEL_LENGTH;
	}

	private static function exact_keys( array $value, array $expected ): bool {
		if ( count( $value ) !== count( $expected ) ) {
			return false;
		}
		foreach ( $expected as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $expected, true ) ) {
				return false;
			}
		}
		return true;
	}
}
