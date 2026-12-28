<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/forms/class-registration-presentation.php';

/** Pure, portable integration definitions and bounded control-only transforms. */
final class IARF_Registration_Integration_Configuration {
	public static function empty(): array { return [ 'controls' => [], 'consents' => [], 'transforms' => [] ]; }

	public static function validate( array $data ): true|WP_Error {
		if ( ! self::keys( $data, [ 'controls', 'consents', 'transforms' ] ) || ! self::safe( $data ) || strlen( (string) json_encode( $data ) ) > 131072 ) return self::invalid();
		foreach ( [ 'controls', 'consents', 'transforms' ] as $map_key ) {
			$map = $data[ $map_key ];
			if ( ! is_array( $map ) || count( $map ) > 128 ) return self::invalid( $map_key );
			foreach ( array_keys( $map ) as $key ) if ( ! self::reference( $key ) ) return self::invalid( $map_key . '.' . (string) $key );
		}
		foreach ( $data['controls'] as $key => $definition ) {
			$path = self::control_path( $definition, 'controls.' . $key );
			if ( null !== $path ) return self::invalid( $path );
		}
		foreach ( $data['consents'] as $key => $definition ) {
			$path = self::consent_path( $definition, 'consents.' . $key );
			if ( null !== $path ) return self::invalid( $path );
		}
		foreach ( $data['transforms'] as $producer => $transform ) {
			$path = self::transform_path( $transform, $data['controls'][ $producer ]['profile_outputs'] ?? null, $data['controls'], 'transforms.' . $producer );
			if ( null !== $path ) return self::invalid( $path );
		}
		foreach ( $data['controls'] as $key => $definition ) if ( isset( $definition['profile_outputs'] ) && ! isset( $data['transforms'][ $key ] ) ) return self::invalid( 'controls.' . $key . '.profile_outputs' );
		return true;
	}

	/** Return the faulting dotted path for one control definition, or null when valid. */
	private static function control_path( $definition, string $path ): ?string {
		if ( ! is_array( $definition ) || array_diff( array_keys( $definition ), [ 'kind', 'label', 'help', 'choices', 'choice_source', 'profile_outputs', 'output_revision' ] ) ) return $path;
		if ( ! isset( $definition['kind'], $definition['label'], $definition['help'], $definition['choices'] ) ) return $path;
		if ( ! in_array( $definition['kind'], [ 'text', 'number', 'single_choice', 'multi_choice', 'boolean' ], true ) ) return $path . '.kind';
		if ( ! self::copy( $definition['label'], 200, false ) ) return $path . '.label';
		if ( ! self::copy( $definition['help'], 2000 ) ) return $path . '.help';
		if ( ! IARF_Registration_Presentation::copy_links_are_valid( $definition['help'] ) ) return $path . '.help';
		$has_choices = in_array( $definition['kind'], [ 'single_choice', 'multi_choice' ], true );
		$choices_suffix = self::choices_path( $definition['choices'], $has_choices && ! isset( $definition['choice_source'] ) );
		if ( null !== $choices_suffix ) return $path . '.choices' . $choices_suffix;
		if ( ! $has_choices && [] !== $definition['choices'] ) return $path . '.choices';
		if ( array_key_exists( 'choice_source', $definition ) ) {
			$source = $definition['choice_source'];
			if ( ! is_array( $source ) || ! self::keys( $source, [ 'field_key', 'exclude_values' ] ) ) return $path . '.choice_source';
			if ( ! self::reference( $source['field_key'] ) ) return $path . '.choice_source.field_key';
			$exclude_suffix = self::strings_path( $source['exclude_values'], 1000 );
			if ( null !== $exclude_suffix ) return $path . '.choice_source.exclude_values' . $exclude_suffix;
			if ( [] !== $definition['choices'] ) return $path . '.choices';
			if ( ! $has_choices ) return $path . '.kind';
		}
		if ( array_key_exists( 'profile_outputs', $definition ) || array_key_exists( 'output_revision', $definition ) ) {
			$outputs = $definition['profile_outputs'] ?? null;
			$outputs_suffix = self::strings_path( $outputs, 16, true );
			if ( null !== $outputs_suffix ) return $path . '.profile_outputs' . $outputs_suffix;
			$revision = $definition['output_revision'] ?? null;
			if ( ! is_string( $revision ) || ! preg_match( '/\A[A-Za-z0-9._-]{1,64}\z/D', $revision ) ) return $path . '.output_revision';
			foreach ( $outputs as $output_key ) if ( ! self::reference( $output_key ) ) return $path . '.profile_outputs.' . (string) $output_key;
		}
		return null;
	}

	/** Return the faulting dotted path for one consent definition, or null when valid. */
	private static function consent_path( $definition, string $path ): ?string {
		if ( ! is_array( $definition ) || ! self::keys( $definition, [ 'label', 'help' ] ) ) return $path;
		if ( ! self::copy( $definition['label'], 200, false ) ) return $path . '.label';
		if ( ! self::copy( $definition['help'], 2000 ) ) return $path . '.help';
		if ( ! IARF_Registration_Presentation::copy_links_are_valid( $definition['help'] ) ) return $path . '.help';
		return null;
	}

	/** Return the faulting dotted path for one transform, or null when valid. */
	private static function transform_path( $transform, $declared, array $controls, string $path ): ?string {
		if ( ! is_array( $declared ) || ! is_array( $transform ) || array_diff( array_keys( $transform ), [ 'outputs', 'reject_when' ] ) || ! array_key_exists( 'outputs', $transform ) ) return $path;
		if ( ! is_array( $transform['outputs'] ) || ! self::keys( $transform['outputs'], $declared ) ) return $path . '.outputs';
		if ( array_key_exists( 'reject_when', $transform ) ) {
			if ( ! is_array( $transform['reject_when'] ) || ! array_is_list( $transform['reject_when'] ) || count( $transform['reject_when'] ) > 16 ) return $path . '.reject_when';
			foreach ( $transform['reject_when'] as $group_index => $group ) {
				$group_path = $path . '.reject_when.' . $group_index;
				if ( ! is_array( $group ) || ! self::keys( $group, [ 'all' ] ) || ! is_array( $group['all'] ) || ! array_is_list( $group['all'] ) || [] === $group['all'] || count( $group['all'] ) > 16 ) return $group_path;
				foreach ( $group['all'] as $condition_index => $condition ) if ( ! self::condition( $condition, $controls ) ) return $group_path . '.all.' . $condition_index;
			}
		}
		foreach ( $transform['outputs'] as $field => $rule ) {
			$rule_path = $path . '.outputs.' . $field;
			if ( ! is_array( $rule ) || ! self::keys( $rule, [ 'cases', 'default' ] ) ) return $rule_path;
			if ( ! is_array( $rule['cases'] ) || ! array_is_list( $rule['cases'] ) || count( $rule['cases'] ) > 16 ) return $rule_path . '.cases';
			if ( ! self::value( $rule['default'], $controls ) ) return $rule_path . '.default';
			foreach ( $rule['cases'] as $case_index => $case ) {
				$case_path = $rule_path . '.cases.' . $case_index;
				if ( ! is_array( $case ) || ! self::keys( $case, [ 'when', 'value' ] ) ) return $case_path;
				if ( ! self::condition( $case['when'], $controls ) ) return $case_path . '.when';
				if ( ! self::value( $case['value'], $controls ) ) return $case_path . '.value';
			}
		}
		return null;
	}

	/** Configured keys override external definitions; revisions bind the full declaration. */
	public static function registry( array $base, array $data ): array|WP_Error {
		$valid = self::validate( $data );
		if ( is_wp_error( $valid ) ) return $valid;
		$base = self::runtime_registry( $base, true );
		foreach ( $data['controls'] as $key => $definition ) {
			if ( isset( $definition['profile_outputs'] ) ) {
				$definition['output_revision'] = self::hash( [ 'configuration' => $data, 'producer' => $key ] );
				$definition['input_controls'] = self::condition_inputs( $data['transforms'][ $key ] );
				// Controls read only as values; the compiler requires them when an administrator saves or publishes.
				$value_controls = self::value_controls( $data['transforms'][ $key ], $definition['input_controls'] );
				if ( [] !== $value_controls ) $definition['value_controls'] = $value_controls;
				// The compiler matches the form's exclusive sets against these refusals.
				if ( isset( $data['transforms'][ $key ]['reject_when'] ) ) $definition['reject_when'] = $data['transforms'][ $key ]['reject_when'];
			}
			$base['controls'][ $key ] = $definition;
		}
		$base['consents'] = array_replace( $base['consents'] ?? [], $data['consents'] );
		return $base;
	}

	/** Trusted hook metadata is never accepted in portable data or compiler input. */
	public static function runtime_registry( array $base, bool $managed = false ): array {
		$legacy = $base['_legacy_preset_keys'] ?? [];
		unset( $base['_legacy_preset_keys'] );
		if ( $managed && is_array( $legacy ) ) {
			foreach ( [ 'controls', 'consents' ] as $map ) {
				foreach ( $legacy[ $map ] ?? [] as $key ) unset( $base[ $map ][ $key ] );
			}
		}
		return [] === $base ? [ 'choice_sources' => [], 'controls' => [], 'consents' => [] ] : $base;
	}

	/** Resolve at the supplied snapshot, never from a cached Native option list. */
	public static function resolve( array $registry, array $catalogue, array $member_types = [] ): array|WP_Error {
		$registry = self::runtime_registry( $registry );
		foreach ( $registry['controls'] ?? [] as $key => $definition ) {
			if ( ! is_array( $definition ) || ! array_key_exists( 'choice_source', $definition ) ) continue;
			$path = 'controls.' . $key;
			$source = $definition['choice_source'];
			if ( ! is_array( $source ) || ! self::keys( $source, [ 'field_key', 'exclude_values' ] ) ) return self::invalid( $path . '.choice_source' );
			if ( ! self::reference( $source['field_key'] ) ) return self::invalid( $path . '.choice_source.field_key' );
			$exclude_suffix = self::strings_path( $source['exclude_values'], 1000 );
			if ( null !== $exclude_suffix ) return self::invalid( $path . '.choice_source.exclude_values' . $exclude_suffix );
			if ( [] !== ( $definition['choices'] ?? null ) ) return self::invalid( $path . '.choices' );
			$field_key = $source['field_key'];
			$field = $catalogue['fields'][ $field_key ] ?? null;
			if ( ! self::eligible( $field, $field_key, $member_types ) ) return self::invalid( $path . '.choice_source.field_key' );
			if ( ! in_array( $field['kind'], [ 'text', 'single_choice', 'multi_choice' ], true ) ) return self::invalid( $path . '.choice_source.field_key' );
			if ( null !== self::choices_path( $field['choices'] ?? null, true, true ) ) return self::invalid( $path . '.choice_source.field_key' );
			$exclude = array_merge( $source['exclude_values'], $field['policy']['retired_choices'] ?? [] );
			$choices = [];
			foreach ( $field['choices'] as $choice ) if ( ! in_array( $choice['value'], $exclude, true ) ) $choices[] = [ 'value' => $choice['value'], 'label' => $choice['label'] ];
			if ( [] === $choices ) return self::invalid( $path . '.choices' );
			unset( $definition['choice_source'] );
			$definition['choices'] = $choices;
			$registry['controls'][ $key ] = $definition;
		}
		return $registry;
	}

	public static function validate_catalogue( array $data, array $catalogue, array $types = [] ): true|WP_Error {
		$registry = self::registry( [], $data );
		if ( is_wp_error( $registry ) ) return $registry;
		$resolved = self::resolve( $registry, $catalogue, $types );
		if ( is_wp_error( $resolved ) ) return $resolved;
		foreach ( $data['controls'] as $control_key => $definition ) {
			foreach ( $definition['profile_outputs'] ?? [] as $key ) {
				$field = $catalogue['fields'][ $key ] ?? null;
				if ( ! self::eligible( $field, $key, $types ) || 'multi_choice' === ( $field['kind'] ?? null ) ) return self::invalid( 'controls.' . $control_key . '.profile_outputs.' . $key );
			}
		}
		foreach ( $data['transforms'] as $producer => $transform ) {
			$conditions = [];
			foreach ( $transform['reject_when'] ?? [] as $group_index => $group ) {
				foreach ( $group['all'] as $condition_index => $condition ) {
					$conditions[] = [ 'path' => 'transforms.' . $producer . '.reject_when.' . $group_index . '.all.' . $condition_index, 'condition' => $condition ];
				}
			}
			foreach ( $transform['outputs'] as $key => $rule ) {
				$rule_path = 'transforms.' . $producer . '.outputs.' . $key;
				$values = [ [ 'path' => $rule_path . '.default', 'value' => $rule['default'] ] ];
				foreach ( $rule['cases'] as $case_index => $case ) {
					$conditions[] = [ 'path' => $rule_path . '.cases.' . $case_index . '.when', 'condition' => $case['when'] ];
					$values[] = [ 'path' => $rule_path . '.cases.' . $case_index . '.value', 'value' => $case['value'] ];
				}
				$field = $catalogue['fields'][ $key ];
				$allowed = array_column( $field['choices'] ?? [], 'value' );
				foreach ( $values as $entry ) {
					$value = $entry['value'];
					if ( ! array_key_exists( 'literal', $value ) ) {
						$control_choices = $resolved['controls'][ $value['control_key'] ]['choices'];
						foreach ( $control_choices as $choice ) {
							$stored = is_array( $choice ) ? $choice['value'] : $choice;
							if ( ( [] !== $allowed && ! in_array( $stored, $allowed, true ) ) || in_array( $stored, $field['policy']['retired_choices'] ?? [], true ) ) return self::invalid( 'controls.' . $value['control_key'] . '.choices' );
						}
						continue;
					}
					if ( ( '' === $value['literal'] && true === ( $field['native_required'] ?? false ) ) || ( [] !== $allowed && ! in_array( $value['literal'], $allowed, true ) ) || in_array( $value['literal'], $field['policy']['retired_choices'] ?? [], true ) ) return self::invalid( $entry['path'] );
				}
			}
			foreach ( $conditions as $entry ) {
				$condition = $entry['condition'];
				$definition = $resolved['controls'][ $condition['control_key'] ];
				$choices = array_map( static fn( $choice ) => is_array( $choice ) ? $choice['value'] : $choice, $definition['choices'] );
				if ( in_array( $definition['kind'], [ 'single_choice', 'multi_choice' ], true ) && ! in_array( $condition['value'], $choices, true ) ) return self::invalid( $entry['path'] );
			}
		}

		return true;
	}

	public static function transformers( array $base, array $data ): array|WP_Error {
		$valid = self::validate( $data );
		if ( is_wp_error( $valid ) ) return $valid;
		foreach ( $data['controls'] as $key => $_definition ) unset( $base[ $key ] );
		foreach ( $data['transforms'] as $key => $transform ) {
			$input_controls = self::condition_inputs( $transform );
			$base[ $key ] = static function( array $validated, array $catalogue ) use ( $transform, $key, $input_controls ): array|WP_Error {
				$controls = $validated['controls'] ?? [];
				if ( ! array_key_exists( $key, $controls ) || [] === $controls[ $key ] || '' === $controls[ $key ] ) return self::values_invalid();
				foreach ( $input_controls as $input ) if ( ! array_key_exists( $input, $controls ) ) return self::values_invalid();
				foreach ( $transform['reject_when'] ?? [] as $group ) {
					$reject = true;
					foreach ( $group['all'] as $condition ) if ( ! self::matches( $condition, $controls ) ) { $reject = false; break; }
					if ( $reject ) return self::values_invalid();
				}
				$values = [];
				foreach ( $transform['outputs'] as $field => $rule ) {
					$value = $rule['default'];
					foreach ( $rule['cases'] as $case ) {
						if ( self::matches( $case['when'], $controls ) ) { $value = $case['value']; break; }
					}
					$result = array_key_exists( 'literal', $value ) ? $value['literal'] : ( $controls[ $value['control_key'] ] ?? null );
					if ( ! is_string( $result ) ) return self::invalid();
					$values[ $field ] = $result;
				}
				return $values;
			};
		}
		return $base;
	}

	public static function hash( array $value ): string { return hash( 'sha256', (string) json_encode( self::canonical( $value ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); }
	private static function canonical( array $value ): array {
		if ( ! array_is_list( $value ) ) ksort( $value, SORT_STRING );
		foreach ( $value as &$child ) if ( is_array( $child ) ) $child = self::canonical( $child );
		return $value;
	}
	private static function eligible( $field, string $key, array $types ): bool {
		return is_array( $field ) && ( $field['field_key'] ?? null ) === $key && in_array( $field['kind'] ?? null, [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ], true ) && true === ( $field['policy']['enabled'] ?? null ) && false === ( $field['policy']['archived'] ?? null ) && in_array( 'registration', $field['policy']['edit_contexts'] ?? [], true ) && ( [] === ( $field['member_types'] ?? [] ) || ( [] !== $types && [] === array_diff( $types, $field['member_types'] ) ) );
	}
	/** Controls a transform reads only as a selected value, not in any condition. */
	private static function value_controls( array $transform, array $condition_inputs ): array {
		$inputs = [];
		foreach ( $transform['outputs'] as $rule ) {
			foreach ( $rule['cases'] as $case ) self::value_input( $case['value'], $inputs );
			self::value_input( $rule['default'], $inputs );
		}
		$keys = array_values( array_diff( array_keys( $inputs ), $condition_inputs ) );
		sort( $keys, SORT_STRING );
		return $keys;
	}
	/** Runtime admission: conditions require presence even when an earlier case or conjunction short-circuits. */
	private static function condition_inputs( array $transform ): array {
		$inputs = [];
		foreach ( $transform['outputs'] as $rule ) {
			foreach ( $rule['cases'] as $case ) $inputs[ $case['when']['control_key'] ] = true;
		}
		foreach ( $transform['reject_when'] ?? [] as $group ) {
			foreach ( $group['all'] as $condition ) $inputs[ $condition['control_key'] ] = true;
		}
		$keys = array_keys( $inputs );
		sort( $keys, SORT_STRING );
		return $keys;
	}
	private static function value_input( array $value, array &$inputs ): void {
		if ( array_key_exists( 'control_key', $value ) ) $inputs[ $value['control_key'] ] = true;
	}
	private static function condition( $condition, array $controls ): bool {
		if ( ! is_array( $condition ) || ! self::keys( $condition, [ 'control_key', 'op', 'value' ] ) || ! self::reference( $condition['control_key'] ) || ! isset( $controls[ $condition['control_key'] ] ) || ! in_array( $condition['op'], [ 'equals', 'contains' ], true ) || ! self::copy( $condition['value'], 200, false ) ) return false;
		$kind = $controls[ $condition['control_key'] ]['kind'];
		return 'contains' === $condition['op'] ? 'multi_choice' === $kind : in_array( $kind, [ 'text', 'single_choice' ], true );
	}
	private static function matches( array $condition, array $controls ): bool {
		$actual = $controls[ $condition['control_key'] ] ?? null;
		return 'equals' === $condition['op'] ? $actual === $condition['value'] : ( is_array( $actual ) && in_array( $condition['value'], $actual, true ) );
	}
	private static function values_invalid(): WP_Error { return new WP_Error( 'registration_values_invalid', 'Check the selected registration options.', [ 'status' => 400, 'errors' => [ 'controls' => 'Check the selected registration options.' ] ] ); }
	private static function value( $value, array $controls ): bool {
		return is_array( $value ) && ( ( self::keys( $value, [ 'literal' ] ) && self::copy( $value['literal'], 200 ) ) || ( self::keys( $value, [ 'control_key' ] ) && self::reference( $value['control_key'] ) && isset( $controls[ $value['control_key'] ] ) && in_array( $controls[ $value['control_key'] ]['kind'], [ 'text', 'single_choice' ], true ) ) );
	}
	private static function keys( array $value, array $keys ): bool { return count( $value ) === count( $keys ) && [] === array_diff( array_keys( $value ), $keys ) && [] === array_diff( $keys, array_keys( $value ) ); }
	private static function reference( $value ): bool { return is_string( $value ) && 1 === preg_match( '/\A[a-z][a-z0-9_.-]{1,127}\z/D', $value ); }
	private static function copy( $value, int $max, bool $empty = true ): bool { return is_string( $value ) && ( $empty || '' !== $value ) && strlen( $value ) <= $max * 4 && 1 === preg_match( '//u', $value ) && preg_match_all( '/./us', $value ) <= $max && ! str_contains( $value, "\0" ) && strip_tags( $value ) === $value; }
	/** Returns null when valid, '' for the list itself, or '.<index>' for the failing entry. */
	private static function strings_path( $value, int $max, bool $required = false ): ?string {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $max || ( $required && [] === $value ) ) return '';
		$seen = [];
		foreach ( $value as $index => $entry ) {
			if ( ! self::copy( $entry, 200, false ) || isset( $seen[ $entry ] ) ) return '.' . $index;
			$seen[ $entry ] = true;
		}
		return null;
	}
	/** Returns null when valid, '' for the list itself, or '.<index>' for the failing entry. */
	private static function choices_path( $choices, bool $required, bool $native = false ): ?string {
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) || count( $choices ) > 1000 || ( $required && [] === $choices ) ) return '';
		$seen = [];
		$strings = [] === $choices || is_string( $choices[0] );
		foreach ( $choices as $index => $choice ) {
			if ( $strings !== is_string( $choice ) ) return '.' . $index;
			if ( is_string( $choice ) ) { $value = $choice; $label = $choice; }
			elseif ( is_array( $choice ) && ( $native || self::keys( $choice, [ 'value', 'label' ] ) ) ) { $value = $choice['value'] ?? null; $label = $choice['label'] ?? null; }
			else return '.' . $index;
			if ( ! self::copy( $value, 200, false ) || ! self::copy( $label, 200, false ) || isset( $seen[ $value ] ) ) return '.' . $index;
			$seen[ $value ] = true;
		}
		return null;
	}
	private static function safe( $value, int $depth = 0 ): bool {
		if ( $depth > 16 ) return false;
		if ( is_array( $value ) ) { foreach ( $value as $child ) if ( ! self::safe( $child, $depth + 1 ) ) return false; return true; }
		return is_string( $value ) && self::copy( $value, 2000 );
	}
	private static function invalid( string $path = '' ): WP_Error {
		$message = '' === $path
			? 'Registration integration configuration is invalid.'
			: 'Registration integration configuration is invalid at ' . $path . '.';
		return new WP_Error( 'registration_configuration_invalid', $message, [ 'status' => 400, 'errors' => [ 'integrations' => $message ], 'path' => $path ] );
	}
}
