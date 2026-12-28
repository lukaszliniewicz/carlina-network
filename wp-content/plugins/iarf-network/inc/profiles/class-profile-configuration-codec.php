<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/directory/class-directory-configuration.php';
require_once __DIR__ . '/forms/class-registration-presentation.php';

/**
 * Encodes portable profile configuration bundles without consulting or
 * changing WordPress, BuddyPress, or member state.
 */
final class IARF_Profile_Configuration_Codec {
	private const MAX_FIELDS = 100;
	private const MAX_DOCUMENT_BYTES = 262144;
	private const MAX_DEPTH = 32;

	/**
	 * Export configured field bindings and policies with portable definitions.
	 *
	 * @return array|WP_Error
	 */
	public static function export( array $configuration, array $catalogue, ?array $composition, ?array $member_types = null ): array|WP_Error {
		$store = new IARF_Profile_Configuration_Store();
		$has_directory = array_key_exists( 'directory', $configuration );
		if ( [] !== $store->validate( $configuration ) || ( null !== $composition && ! self::valid_composition( $composition ) ) || ( null === $composition && ! $has_directory ) ) {
			return self::invalid_error();
		}

		$catalogue_fields = $catalogue['fields'] ?? null;
		if ( ! self::is_string_keyed_map( $catalogue_fields ) ) {
			return self::incompatible_error();
		}

		$bindings = $configuration['bindings'];
		if ( count( $bindings ) > self::MAX_FIELDS ) {
			return self::invalid_error();
		}

		$field_keys = array_keys( $bindings );
		sort( $field_keys, SORT_STRING );
		$fields = [];
		foreach ( $field_keys as $field_key ) {
			$binding = $bindings[ $field_key ];
			$field = $catalogue_fields[ $field_key ] ?? null;
			if ( ! is_array( $field ) || ! self::catalogue_field_matches_binding( $field, $field_key, $binding ) ) {
				return self::incompatible_error();
			}

			$definition = self::definition_from_catalogue( $field );
			if ( null === $definition ) {
				return self::incompatible_error();
			}

			$fields[] = [
				'field_key'     => $field_key,
				'semantic_role' => $binding['semantic_role'],
				'definition'    => $definition,
				'policy'        => $configuration['policies'][ $field_key ] ?? [],
			];
		}

		$bundle = [
			'schema_version'   => $has_directory ? 3 : ( self::bundle_requires_v2( $fields, $composition ) ? 2 : 1 ),
			'fields'           => $fields,
			'registration_form' => $composition,
		];
		if ( $has_directory ) {
			$directory = $configuration['directory'];
			if ( null === $member_types && [] !== ( $directory['member_types'] ?? [] ) ) {
				return self::incompatible_error();
			}
			$directory_errors = IARF_Directory_Configuration::validate_catalogue( $directory, $catalogue, $member_types ?? [] );
			if ( [] !== $directory_errors ) {
				return self::incompatible_error();
			}
			$bundle['directory'] = $directory;
		}
		if ( array_key_exists( 'integrations', $configuration['registration'] ) ) {
			if ( $bundle['schema_version'] < 2 ) {
				$bundle['schema_version'] = 2;
			}
			$bundle['registration_integrations'] = $configuration['registration']['integrations'];
		}
		if ( ! self::valid_bundle( $bundle ) ) {
			return self::invalid_error();
		}

		return $bundle;
	}

	/**
	 * Bind a portable bundle to explicit current Native IDs.
	 *
	 * @return array|WP_Error
	 */
	public static function bind( array $bundle, array $field_map, array $catalogue, array $current_configuration, ?array $member_types = null ): array|WP_Error {
		if ( ! self::valid_bundle( $bundle ) ) {
			return self::invalid_error();
		}

		$store = new IARF_Profile_Configuration_Store();
		if ( [] !== $store->validate( $current_configuration ) ) {
			return self::invalid_error();
		}

		$fields = $bundle['fields'];
		$expected_keys = array_map( static fn( array $field ): string => $field['field_key'], $fields );
		if ( ! self::has_exact_string_keys( $field_map, $expected_keys ) ) {
			return self::invalid_error();
		}

		$catalogue_fields = $catalogue['fields'] ?? null;
		if ( ! self::is_string_keyed_map( $catalogue_fields ) ) {
			return self::incompatible_error();
		}

		$selected_ids = [];
		foreach ( $fields as $field ) {
			$field_key = $field['field_key'];
			$field_id = $field_map[ $field_key ];
			if ( ! is_int( $field_id ) || $field_id <= 0 || isset( $selected_ids[ $field_id ] ) ) {
				return self::invalid_error();
			}
			$selected_ids[ $field_id ] = $field_key;

			$native_field = self::catalogue_field_by_id( $catalogue_fields, $field_id );
			if ( null === $native_field || ! self::definition_matches_native( $field['definition'], $native_field ) ) {
				return self::incompatible_error();
			}

			foreach ( $current_configuration['bindings'] as $current_key => $current_binding ) {
				if ( ( $current_key === $field_key && $current_binding['field_id'] !== $field_id ) || ( $current_key !== $field_key && $current_binding['field_id'] === $field_id ) ) {
					return self::incompatible_error();
				}
			}
		}

		$candidate = $current_configuration;
		if ( $bundle['schema_version'] >= 2 ) {
			$candidate['schema_version'] = max( $candidate['schema_version'], $bundle['schema_version'] );
		}
		if ( array_key_exists( 'registration_integrations', $bundle ) ) $candidate['registration']['integrations'] = $bundle['registration_integrations'];
		if ( array_key_exists( 'directory', $bundle ) ) {
			if ( null === $member_types && [] !== ( $bundle['directory']['member_types'] ?? [] ) ) {
				return self::incompatible_error();
			}
			$member_type_errors = self::directory_member_type_errors( $bundle['directory'], $member_types ?? [] );
			if ( [] !== $member_type_errors ) {
				return self::incompatible_error();
			}
			$candidate['schema_version'] = 3;
			$candidate['directory'] = $bundle['directory'];
		}
		foreach ( $fields as $field ) {
			$field_key = $field['field_key'];
			$candidate['bindings'][ $field_key ] = [
				'provider'      => 'buddypress',
				'field_id'      => $field_map[ $field_key ],
				'semantic_role' => $field['semantic_role'],
			];
			$candidate['policies'][ $field_key ] = $field['policy'];
			if ( [] !== array_intersect( [ 'choice_source', 'choice_labels', 'presentation' ], array_keys( $field['policy'] ) ) ) {
				$candidate['schema_version'] = max( $candidate['schema_version'], 2 );
			}
		}

		if ( [] !== $store->validate( $candidate ) ) {
			return self::invalid_error();
		}

		return $candidate;
	}

	private static function catalogue_field_matches_binding( array $field, string $field_key, array $binding ): bool {
		$source = $field['source'] ?? null;
		return is_array( $source )
			&& 'buddypress' === ( $source['provider'] ?? null )
			&& ( $source['field_id'] ?? null ) === $binding['field_id']
			&& array_key_exists( 'field_key', $field )
			&& $field['field_key'] === $field_key
			&& array_key_exists( 'semantic_role', $field )
			&& $field['semantic_role'] === $binding['semantic_role'];
	}

	private static function definition_from_catalogue( array $field ): ?array {
		$group = $field['group'] ?? null;
		$visibility = $field['visibility'] ?? null;
		if ( ! array_key_exists( 'member_types', $field ) || ! is_array( $group ) || ! is_array( $visibility ) || ! is_array( $field['choices'] ?? null ) || ! array_is_list( $field['choices'] ) ) {
			return null;
		}

		$choices = [];
		foreach ( $field['choices'] as $choice ) {
			if ( ! is_array( $choice ) || ! array_key_exists( 'value', $choice ) || ! array_key_exists( 'order', $choice ) || ! array_key_exists( 'is_default', $choice ) ) {
				return null;
			}
			$choices[] = [
				'value'      => $choice['value'],
				'order'      => $choice['order'],
				'is_default' => $choice['is_default'],
			];
		}

		$definition = [
			'name'        => $field['name'] ?? null,
			'description' => $field['description'] ?? null,
			'native_type' => $field['native_type'] ?? null,
			'group'       => [
				'name'  => $group['name'] ?? null,
				'order' => $group['order'] ?? null,
			],
			'order'       => $field['order'] ?? null,
			'required'    => $field['native_required'] ?? null,
			'choices'     => $choices,
			'visibility'  => [
				'default_visibility'       => $visibility['default_visibility'] ?? null,
				'allow_custom_visibility' => $visibility['allow_custom_visibility'] ?? null,
			],
			'member_types' => $field['member_types'] ?? null,
		];

		return self::valid_definition( $definition ) ? $definition : null;
	}

	private static function definition_matches_native( array $definition, array $field ): bool {
		$current = self::definition_from_catalogue( $field );
		if ( null === $current ) {
			return false;
		}

		return $definition['native_type'] === $current['native_type']
			&& $definition['name'] === $current['name']
			&& $definition['description'] === $current['description']
			&& $definition['required'] === $current['required']
			&& self::choice_signatures( $definition['choices'] ) === self::choice_signatures( $current['choices'] )
			&& $definition['visibility'] === $current['visibility']
			&& self::member_types_match( $definition['member_types'], $current['member_types'] );
	}

	private static function choice_signatures( array $choices ): array {
		return array_map( static fn( array $choice ): array => [
			'value'      => $choice['value'],
			'order'      => $choice['order'],
			'is_default' => $choice['is_default'],
		], $choices );
	}

	private static function member_types_match( $left, $right ): bool {
		if ( null === $left || null === $right || is_string( $left ) || is_string( $right ) ) {
			return $left === $right;
		}

		$left_set = array_values( array_unique( $left, SORT_STRING ) );
		$right_set = array_values( array_unique( $right, SORT_STRING ) );
		sort( $left_set, SORT_STRING );
		sort( $right_set, SORT_STRING );
		return $left_set === $right_set;
	}

	private static function catalogue_field_by_id( array $catalogue_fields, int $field_id ): ?array {
		$matches = [];
		foreach ( $catalogue_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$source = $field['source'] ?? null;
			if ( is_array( $source ) && 'buddypress' === ( $source['provider'] ?? null ) && ( $source['field_id'] ?? null ) === $field_id ) {
				$matches[] = $field;
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private static function valid_bundle( array $bundle ): bool {
		$keys = [ 'schema_version', 'fields', 'registration_form' ];
		if ( 3 === ( $bundle['schema_version'] ?? null ) ) {
			$keys[] = 'directory';
		}
		if ( array_key_exists( 'registration_integrations', $bundle ) ) {
			$keys[] = 'registration_integrations';
			if ( ! in_array( $bundle['schema_version'] ?? null, [ 2, 3 ], true ) || ! is_array( $bundle['registration_integrations'] ) || is_wp_error( IARF_Registration_Integration_Configuration::validate( $bundle['registration_integrations'] ) ) ) return false;
		}
		$registration_form = $bundle['registration_form'] ?? null;
		$form_is_valid = is_array( $registration_form )
			? self::valid_composition( $registration_form )
			: ( null === $registration_form && 3 === ( $bundle['schema_version'] ?? null ) );
		if ( ! self::has_exact_keys( $bundle, $keys ) || ! in_array( $bundle['schema_version'], [ 1, 2, 3 ], true ) || ! is_array( $bundle['fields'] ) || ! array_is_list( $bundle['fields'] ) || count( $bundle['fields'] ) > self::MAX_FIELDS || ! $form_is_valid || ! self::safe_json_value( $bundle ) || ! self::encoded_within_limit( $bundle ) ) {
			return false;
		}
		if ( 3 === $bundle['schema_version'] && ( ! is_array( $bundle['directory'] ) || [] !== IARF_Directory_Configuration::validate( $bundle['directory'] ) ) ) {
			return false;
		}
		if ( 3 !== $bundle['schema_version'] && array_key_exists( 'directory', $bundle ) ) {
			return false;
		}

		$seen_keys = [];
		$seen_roles = [];
		foreach ( $bundle['fields'] as $field ) {
			if ( ! is_array( $field ) || ! self::has_exact_keys( $field, [ 'field_key', 'semantic_role', 'definition', 'policy' ] ) || ! is_string( $field['field_key'] ) || ! self::valid_field_key( $field['field_key'] ) || str_starts_with( $field['field_key'], 'buddypress.' ) || isset( $seen_keys[ $field['field_key'] ] ) || ! self::valid_definition( $field['definition'] ) || ! is_array( $field['policy'] ) || ! self::is_string_keyed_map( $field['policy'] ) ) {
				return false;
			}
			$seen_keys[ $field['field_key'] ] = true;

			$role = $field['semantic_role'];
			if ( null !== $role && ( ! is_string( $role ) || ! self::valid_semantic_role( $role ) || isset( $seen_roles[ $role ] ) ) ) {
				return false;
			}
			if ( is_string( $role ) ) {
				$seen_roles[ $role ] = true;
			}
			$policy = $field['policy'];
			$policy_version = [] !== array_intersect( [ 'choice_source', 'choice_labels', 'presentation' ], array_keys( $policy ) ) ? 2 : 1;
			if ( [] !== ( new IARF_Profile_Choice_Policy() )->validate( $policy, $policy_version ) ) {
				return false;
			}
		}
		if ( 1 === $bundle['schema_version'] && self::bundle_requires_v2( $bundle['fields'], $bundle['registration_form'] ) ) {
			return false;
		}
		if ( isset( $bundle['registration_integrations'] ) ) {
			foreach ( $bundle['registration_integrations']['controls'] as $definition ) {
				$references = $definition['profile_outputs'] ?? [];
				if ( isset( $definition['choice_source'] ) ) $references[] = $definition['choice_source']['field_key'];
				foreach ( $references as $key ) if ( ! isset( $seen_keys[ $key ] ) ) return false;
			}
		}
		if ( is_array( $bundle['registration_form'] ) ) {
			foreach ( $bundle['registration_form']['sections'] as $section ) {
				foreach ( $section['items'] as $item ) {
					if ( 'profile' === $item['kind'] && ! isset( $seen_keys[ $item['field_key'] ] ) ) return false;
				}
			}
		}
		if ( isset( $bundle['directory'] ) ) {
			foreach ( IARF_Directory_Configuration::references( $bundle['directory'] ) as $field_key ) {
				if ( ! isset( $seen_keys[ $field_key ] ) ) {
					return false;
				}
			}
		}

		return true;
	}

	private static function directory_member_type_errors( array $directory, array $member_types ): array {
		if ( ! array_is_list( $member_types ) ) {
			return [ 'member_types' => 'Directory member-type registry is invalid.' ];
		}
		$registered = [];
		foreach ( $member_types as $member_type ) {
			if ( ! is_array( $member_type ) || ! self::has_exact_keys( $member_type, [ 'id', 'label' ] )
				|| ! is_string( $member_type['id'] ) || '' === $member_type['id'] || ! is_string( $member_type['label'] ) || '' === $member_type['label']
				|| isset( $registered[ $member_type['id'] ] )
			) {
				return [ 'member_types' => 'Directory member-type registry is invalid.' ];
			}
			$registered[ $member_type['id'] ] = true;
		}
		$errors = [];
		foreach ( $directory['member_types'] as $index => $entry ) {
			if ( ! isset( $registered[ $entry['slug'] ] ) ) {
				$errors[ 'member_types.' . $index . '.slug' ] = 'Directory member type is unavailable.';
			}
		}
		return $errors;
	}

	private static function valid_definition( $definition ): bool {
		if ( ! is_array( $definition ) || ! self::has_exact_keys( $definition, [ 'name', 'description', 'native_type', 'group', 'order', 'required', 'choices', 'visibility', 'member_types' ] ) || ! is_string( $definition['name'] ) || ! is_string( $definition['description'] ) || ! is_string( $definition['native_type'] ) || ! is_int( $definition['order'] ) || ! is_bool( $definition['required'] ) || ! is_array( $definition['group'] ) || ! self::has_exact_keys( $definition['group'], [ 'name', 'order' ] ) || ! is_string( $definition['group']['name'] ) || ! is_int( $definition['group']['order'] ) || ! is_array( $definition['choices'] ) || ! array_is_list( $definition['choices'] ) || ! is_array( $definition['visibility'] ) || ! self::has_exact_keys( $definition['visibility'], [ 'default_visibility', 'allow_custom_visibility' ] ) || ! is_string( $definition['visibility']['default_visibility'] ) || ! is_string( $definition['visibility']['allow_custom_visibility'] ) ) {
			return false;
		}

		$member_types = $definition['member_types'];
		if ( null !== $member_types && ! is_string( $member_types ) && ( ! is_array( $member_types ) || ! array_is_list( $member_types ) ) ) {
			return false;
		}
		if ( is_string( $member_types ) && '' === $member_types ) {
			return false;
		}
		if ( is_array( $member_types ) ) {
			foreach ( $member_types as $member_type ) {
				if ( ! is_string( $member_type ) || '' === $member_type ) {
					return false;
				}
			}
		}

		$seen_choices = [];
		foreach ( $definition['choices'] as $choice ) {
			if ( ! is_array( $choice ) || ! self::has_exact_keys( $choice, [ 'value', 'order', 'is_default' ] ) || ! is_string( $choice['value'] ) || '' === $choice['value'] || ! is_int( $choice['order'] ) || ! is_bool( $choice['is_default'] ) || in_array( $choice['value'], $seen_choices, true ) ) {
				return false;
			}
			$seen_choices[] = $choice['value'];
		}

		return self::safe_json_value( $definition );
	}

	private static function valid_composition( $composition ): bool {
		if ( ! is_array( $composition ) || ! self::has_exact_keys( $composition, [ 'schema_version', 'form_key', 'title', 'description', 'sections' ] ) || ! in_array( $composition['schema_version'], [ 1, 2 ], true ) || 'main' !== $composition['form_key'] || ! is_string( $composition['title'] ) || ! is_string( $composition['description'] ) || ! is_array( $composition['sections'] ) || ! array_is_list( $composition['sections'] ) ) {
			return false;
		}

		foreach ( $composition['sections'] as $section ) {
			if ( ! is_array( $section ) || ! self::has_exact_keys( $section, [ 'id', 'title', 'description', 'items' ] ) || ! is_string( $section['id'] ) || ! is_string( $section['title'] ) || ! is_string( $section['description'] ) || ! is_array( $section['items'] ) || ! array_is_list( $section['items'] ) ) {
				return false;
			}
			foreach ( $section['items'] as $item ) {
				if ( ! self::valid_composition_item( $item, $composition['schema_version'] ) ) {
					return false;
				}
			}
		}

		return self::safe_json_value( $composition );
	}

	private static function valid_composition_item( $item, int $version ): bool {
		if ( ! is_array( $item ) || ! self::is_string_keyed_map( $item ) || ! is_string( $item['id'] ?? null ) || ! is_string( $item['kind'] ?? null ) ) {
			return false;
		}

		$kind = $item['kind'];
		$schemas = [
			'account' => [ [ 'id', 'kind', 'account_key' ], [ 'id', 'kind', 'account_key', 'label', 'help' ] ],
			'profile' => [ [ 'id', 'kind', 'field_key', 'required' ], [ 'id', 'kind', 'field_key', 'required', 'label', 'help', 'widget', 'choice_source', 'when', 'required_when' ] ],
			'control' => [ [ 'id', 'kind', 'control_key', 'required' ], [ 'id', 'kind', 'control_key', 'required', 'label', 'help', 'when', 'required_when' ] ],
			'consent' => [ [ 'id', 'kind', 'consent_key' ], [ 'id', 'kind', 'consent_key', 'label', 'help' ] ],
		];
		if ( 2 === $version && in_array( $kind, [ 'profile', 'control' ], true ) ) {
			$schemas[ $kind ][1] = array_merge( $schemas[ $kind ][1], [ 'selection', 'presentation' ] );
		}
		if ( ! isset( $schemas[ $kind ] ) || ! self::has_only_keys( $item, $schemas[ $kind ][0], $schemas[ $kind ][1] ) ) {
			return false;
		}

		$reference_keys = [
			'account' => [ 'account_key' ],
			'profile' => [ 'field_key', 'choice_source' ],
			'control' => [ 'control_key' ],
			'consent' => [ 'consent_key' ],
		][ $kind ];
		foreach ( $reference_keys as $key ) {
			if ( ! array_key_exists( $key, $item ) ) {
				continue;
			}
			if ( ! is_string( $item[ $key ] ) || '' === $item[ $key ] ) {
				return false;
			}
		}

		if ( 'account' === $kind && ! in_array( $item['account_key'], [ 'username', 'email', 'password', 'confirm_password' ], true ) ) {
			return false;
		}
		if ( in_array( $kind, [ 'profile', 'control' ], true ) && ! is_bool( $item['required'] ) ) {
			return false;
		}
		foreach ( [ 'label', 'help', 'widget' ] as $copy_key ) {
			if ( array_key_exists( $copy_key, $item ) && ! is_string( $item[ $copy_key ] ) ) {
				return false;
			}
		}
		foreach ( [ 'when', 'required_when' ] as $condition_key ) {
			if ( array_key_exists( $condition_key, $item ) && null !== $item[ $condition_key ] && ! self::valid_condition( $item[ $condition_key ], 1, $version ) ) {
				return false;
			}
		}
		if ( array_key_exists( 'presentation', $item ) && ( 2 !== $version || ! IARF_Registration_Presentation::structurally_valid( $item['presentation'] ) ) ) {
			return false;
		}
		if ( array_key_exists( 'selection', $item ) && ( 2 !== $version || ( null !== $item['selection'] && ! self::valid_selection( $item['selection'] ) ) ) ) {
			return false;
		}

		return true;
	}

	private static function valid_condition( $condition, int $depth = 1, int $version = 1 ): bool {
		if ( ! is_array( $condition ) || [] === $condition || ! self::is_string_keyed_map( $condition ) ) {
			return false;
		}
		if ( self::has_exact_keys( $condition, [ 'item_id', 'op' ] ) ) {
			return 2 === $version && is_string( $condition['item_id'] ) && '' !== $condition['item_id'] && in_array( $condition['op'], [ 'answered', 'not_answered' ], true );
		}
		if ( self::has_exact_keys( $condition, [ 'item_id', 'op', 'value' ] ) ) {
			if ( ! is_string( $condition['item_id'] ) || '' === $condition['item_id'] || ! is_string( $condition['op'] ) ) {
				return false;
			}
			if ( in_array( $condition['op'], [ 'contains', 'not_contains' ], true ) ) {
				if ( 1 === $version && 'contains' !== $condition['op'] ) {
					return false;
				}
				return is_string( $condition['value'] );
			}
			$value = $condition['value'];
			$allowed_ops = 1 === $version ? [ 'eq' ] : [ 'eq', 'neq' ];
			return in_array( $condition['op'], $allowed_ops, true ) && ( is_string( $value ) || is_int( $value ) || is_bool( $value ) || ( is_float( $value ) && is_finite( $value ) ) );
		}

		if ( $depth >= 4 || ! self::has_exact_keys( $condition, [ 'all' ] ) && ! self::has_exact_keys( $condition, [ 'any' ] ) ) {
			return false;
		}
		$children = $condition['all'] ?? $condition['any'] ?? null;
		if ( ! is_array( $children ) || ! array_is_list( $children ) || count( $children ) < 1 || count( $children ) > 16 ) {
			return false;
		}
		foreach ( $children as $child ) {
			if ( ! self::valid_condition( $child, $depth + 1, $version ) ) {
				return false;
			}
		}
		return true;
	}

	private static function valid_selection( $selection ): bool {
		if ( ! is_array( $selection ) || ! self::is_string_keyed_map( $selection ) || ! self::has_only_keys( $selection, [], [ 'min', 'max', 'exclusive_groups', 'exclude_when' ] ) ) {
			return false;
		}
		$min = $selection['min'] ?? null;
		$max = $selection['max'] ?? null;
		if ( ( null !== $min && ( ! is_int( $min ) || $min < 0 || $min > 1000 ) )
			|| ( null !== $max && ( ! is_int( $max ) || $max < 0 || $max > 1000 ) )
			|| ( null !== $min && null !== $max && $min > $max )
		) {
			return false;
		}
		$groups = $selection['exclusive_groups'] ?? [];
		$exclusions = $selection['exclude_when'] ?? [];
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || count( $groups ) > 32
			|| ! is_array( $exclusions ) || ! array_is_list( $exclusions ) || count( $exclusions ) > 32
		) {
			return false;
		}
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! array_is_list( $group ) || count( $group ) < 2 || count( $group ) > 16 ) {
				return false;
			}
			$seen = [];
			foreach ( $group as $value ) {
				if ( ! is_string( $value ) || '' === trim( $value ) || isset( $seen[ $value ] ) ) {
					return false;
				}
				$seen[ $value ] = true;
			}
		}
		foreach ( $exclusions as $entry ) {
			if ( ! is_array( $entry ) || ! self::has_exact_keys( $entry, [ 'values', 'when' ] ) || ! is_array( $entry['values'] ) || ! array_is_list( $entry['values'] ) || [] === $entry['values'] || ! is_array( $entry['when'] ) || ! self::valid_condition( $entry['when'], 1, 2 ) ) {
				return false;
			}
			$seen = [];
			foreach ( $entry['values'] as $value ) {
				if ( ! is_string( $value ) || '' === trim( $value ) || isset( $seen[ $value ] ) ) {
					return false;
				}
				$seen[ $value ] = true;
			}
		}
		return true;
	}

	private static function bundle_requires_v2( array $fields, array $composition ): bool {
		if ( 2 === ( $composition['schema_version'] ?? null ) ) {
			return true;
		}
		foreach ( $fields as $field ) {
			$policy = is_array( $field ) && is_array( $field['policy'] ?? null ) ? $field['policy'] : [];
			if ( [] !== array_intersect( [ 'choice_source', 'choice_labels', 'presentation' ], array_keys( $policy ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function has_only_keys( array $value, array $required, array $allowed ): bool {
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private static function has_exact_keys( array $value, array $expected ): bool {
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

	private static function has_exact_string_keys( array $value, array $expected ): bool {
		if ( count( $value ) !== count( $expected ) ) {
			return false;
		}
		$seen = [];
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $expected, true ) ) {
				return false;
			}
			$seen[ $key ] = true;
		}
		foreach ( $expected as $key ) {
			if ( ! isset( $seen[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function is_string_keyed_map( $value ): bool {
		if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
			return false;
		}
		foreach ( array_keys( $value ) as $key ) {
			if ( ! is_string( $key ) ) {
				return false;
			}
		}
		return true;
	}

	private static function safe_json_value( $value, int $depth = 0 ): bool {
		if ( $depth > self::MAX_DEPTH ) {
			return false;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		if ( is_string( $value ) ) {
			return 1 === preg_match( '//u', $value ) && ! str_contains( $value, "\0" );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $child ) {
			if ( is_string( $key ) && ( 1 !== preg_match( '//u', $key ) || str_contains( $key, "\0" ) ) ) {
				return false;
			}
			if ( ! self::safe_json_value( $child, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	private static function encoded_within_limit( array $value ): bool {
		$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $encoded ) && strlen( $encoded ) <= self::MAX_DOCUMENT_BYTES;
	}

	private static function valid_field_key( string $key ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9_.-]{1,127}\z/D', $key );
	}

	private static function valid_semantic_role( string $role ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9_.-]{0,63}\z/D', $role );
	}

	private static function invalid_error(): WP_Error {
		return new WP_Error( 'profile_configuration_bundle_invalid', 'Profile configuration bundle is invalid.', [ 'status' => 400 ] );
	}

	private static function incompatible_error(): WP_Error {
		return new WP_Error( 'profile_configuration_bundle_incompatible', 'Profile configuration bundle is incompatible.', [ 'status' => 400 ] );
	}
}
