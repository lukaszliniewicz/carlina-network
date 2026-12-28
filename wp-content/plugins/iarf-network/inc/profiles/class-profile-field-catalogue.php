<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Combines persistent field bindings and policies with the current native field
 * definitions without reading member values or creating configuration.
 */
final class IARF_Profile_Field_Catalogue {
	private IARF_Profile_Configuration_Store $repository;
	private IARF_BuddyPress_Field_Adapter $adapter;
	private IARF_Profile_Choice_Sources $choice_sources;
	private IARF_Profile_Choice_Policy $choice_policy;
	private bool $native_required_at_signup;

	/** @param bool $native_required_at_signup Whether this installation's required profile fields default to registration use. */
	public function __construct( IARF_Profile_Configuration_Store $repository, IARF_BuddyPress_Field_Adapter $adapter, ?IARF_Profile_Choice_Sources $choice_sources = null, bool $native_required_at_signup = false ) {
		$this->repository = $repository;
		$this->adapter = $adapter;
		$this->choice_sources = $choice_sources ?? new IARF_Profile_Choice_Sources();
		$this->choice_policy = new IARF_Profile_Choice_Policy();
		$this->native_required_at_signup = $native_required_at_signup;
	}

	/**
	 * Return the current configuration/native-definition snapshot.
	 *
	 * @return array|WP_Error
	 */
	public function snapshot(): array|WP_Error {
		$stored = $this->repository->read();
		if ( empty( $stored['ok'] ) || ! is_array( $stored['configuration'] ?? null ) || ! is_string( $stored['revision'] ?? null ) ) {
			return $this->error( 'profile_configuration_unavailable', 'Profile configuration is unavailable.', $stored['status'] );
		}
		$native = $this->adapter->read_definitions();
		if ( is_wp_error( $native ) ) {
			return $this->error( 'profile_native_unavailable', 'Profile field definitions are unavailable.', 503 );
		}
		if ( ! is_array( $native['fields'] ?? null ) || ! array_is_list( $native['fields'] ) || ! is_string( $native['native_signature'] ?? null ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}

		return $this->project_configuration( $stored['configuration'], $native, $stored['revision'] );
	}

	/**
	 * Project one validated configuration over a supplied Native definition list.
	 *
	 * A bound field whose BuddyPress field is gone, or whose policy no longer fits
	 * its BuddyPress type, is left out of the fields and listed in issues.
	 *
	 * This method has no storage or Native side effects so a proposed import can
	 * be validated and compiled without changing the current configuration.
	 *
	 * @param array $configuration Candidate Store document.
	 * @param array $native Native definitions from the field adapter.
	 * @param string $configuration_revision Revision identifying the document.
	 * @return array|WP_Error
	 */
	public function project_configuration( array $configuration, array $native, string $configuration_revision ): array|WP_Error {
		if ( [] !== $this->repository->validate( $configuration ) ) {
			return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
		}

		$bindings = $configuration['bindings'] ?? null;
		$policies = $configuration['policies'] ?? null;
		if ( ! is_array( $bindings ) || ! is_array( $policies ) ) {
			return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
		}
		if ( ! is_array( $native['fields'] ?? null ) || ! array_is_list( $native['fields'] ) || ! is_string( $native['native_signature'] ?? null ) ) {
			return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
		}
		$definitions_by_id = [];
		foreach ( $native['fields'] as $definition ) {
			if ( ! is_array( $definition ) || 'buddypress' !== ( $definition['source']['provider'] ?? null ) || ! is_int( $definition['source']['field_id'] ?? null ) || $definition['source']['field_id'] <= 0 ) {
				return $this->error( 'profile_native_invalid_definition', 'Profile field definitions are unavailable.', 503 );
			}
			$field_id = $definition['source']['field_id'];
			if ( array_key_exists( $field_id, $definitions_by_id ) ) {
				return $this->error( 'profile_configuration_binding_ambiguous', 'Profile field configuration is ambiguous.', 400 );
			}
			$definitions_by_id[ $field_id ] = $definition;
		}

		$issues = [];
		$binding_key_by_id = [];
		foreach ( $bindings as $field_key => $binding ) {
			if ( ! is_string( $field_key ) || ! is_array( $binding ) || ! is_int( $binding['field_id'] ?? null ) ) {
				return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
			}
			$field_id = $binding['field_id'];
			if ( ! array_key_exists( $field_id, $definitions_by_id ) ) {
				$issues[] = $this->issue( $field_key, $field_id, 'missing' );
				continue;
			}
			if ( array_key_exists( $field_id, $binding_key_by_id ) ) {
				return $this->error( 'profile_configuration_binding_ambiguous', 'Profile field configuration is ambiguous.', 400 );
			}
			$binding_key_by_id[ $field_id ] = $field_key;
		}

		$catalogue = [];
		$used_choice_sources = [];
		foreach ( $native['fields'] as $native_definition ) {
			$field_id = $native_definition['source']['field_id'];
			$field_key = $binding_key_by_id[ $field_id ] ?? 'buddypress.' . $field_id;
			$binding = $bindings[ $field_key ] ?? null;
			$semantic_role = is_array( $binding ) ? ( $binding['semantic_role'] ?? null ) : null;
			$configured_policy = $policies[ $field_key ] ?? [];
			if ( ! is_array( $configured_policy ) ) {
				return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
			}

			$validation = $configured_policy['validation'] ?? [];
			if ( ! is_array( $validation ) ) {
				return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
			}
			$retired_choices = array_key_exists( 'retired_choices', $configured_policy ) ? $configured_policy['retired_choices'] : [];
			$policy = [
				'enabled'       => $configured_policy['enabled'] ?? true,
				'archived'      => $configured_policy['archived'] ?? false,
				'edit_contexts' => $configured_policy['edit_contexts'] ?? $this->default_edit_contexts( $native_definition ),
				'validation'    => array_merge( [ 'format' => 'native' ], $validation ),
				'retired_choices' => $retired_choices,
			];
			foreach ( [ 'choice_source', 'choice_labels', 'presentation' ] as $extension_key ) {
				if ( array_key_exists( $extension_key, $configured_policy ) ) {
					$policy[ $extension_key ] = $configured_policy[ $extension_key ];
				}
			}
			$projected = $this->project_field( $native_definition, $policy );
			if ( is_wp_error( $projected ) || ! $this->valid_policy_for_field( $projected['policy'] ?? [], $native_definition ) ) {
				$issues[] = $this->issue( $field_key, $field_id, 'incompatible' );
				continue;
			}
			$source = $projected['policy']['choice_source'] ?? null;
			if ( is_array( $source ) && 'catalogue' === ( $source['kind'] ?? null ) ) {
				$used_choice_sources[ $source['key'] ] = true;
			}

			$projected['field_key'] = $field_key;
			$projected['semantic_role'] = $semantic_role;
			$catalogue[ $field_key ] = $projected;
		}
		$source_material = [];
		foreach ( array_keys( $used_choice_sources ) as $source_key ) {
			$options = $this->choice_sources->resolve( $source_key );
			if ( is_wp_error( $options ) ) {
				return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
			}
			$source_material[ $source_key ] = $options;
		}
		$catalogue_revision = $this->catalogue_revision( $bindings, $policies, $native['native_signature'], $source_material );
		if ( null === $catalogue_revision ) {
			return $this->error( 'profile_configuration_invalid', 'Profile configuration is invalid.', 400 );
		}

		$catalogue_result = [
			'configuration_revision' => $configuration_revision,
			'native_signature'       => $native['native_signature'],
			'catalogue_revision'     => $catalogue_revision,
			'fields'                 => $catalogue,
		];
		if ( [] !== $issues ) {
			$catalogue_result['issues'] = $issues;
		}
		return $catalogue_result;
	}

	/**
	 * One bound field that members cannot use, with the reason for administrators.
	 *
	 * @return array{field_key:string,field_id:int,reason:string,message:string}
	 */
	private function issue( string $field_key, int $field_id, string $reason ): array {
		return [
			'field_key' => $field_key,
			'field_id'  => $field_id,
			'reason'    => $reason,
			'message'   => 'missing' === $reason
				? 'Its BuddyPress field no longer exists, so members cannot see or edit it.'
				: 'Its BuddyPress field type no longer fits the stored policy, so members cannot see or edit it.',
		];
	}

	/**
	 * Determine whether a caller-selected catalogue field is editable for a
	 * context and explicit target owner.
	 */
	public function allows_edit( array $field, string $context, int $user_id ): bool {
		$kind = $field['kind'] ?? null;
		$policy = $field['policy'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ], true ) || ! is_array( $policy ) ) {
			return false;
		}
		if ( true !== ( $policy['enabled'] ?? null ) || true === ( $policy['archived'] ?? null ) || ! is_array( $policy['edit_contexts'] ?? null ) || ! array_is_list( $policy['edit_contexts'] ) || ! in_array( $context, [ 'registration', 'profile', 'admin' ], true ) || ! in_array( $context, $policy['edit_contexts'], true ) ) {
			return false;
		}
		if ( ! $this->valid_policy_for_field( $policy, $field ) ) {
			return false;
		}
		return $this->adapter->is_applicable( $field, $user_id );
	}

	/** Read native target applicability without retrieving profile values. */
	public function is_applicable( array $field, int $user_id ): bool {
		return $this->adapter->is_applicable( $field, $user_id );
	}

	/**
	 * Check whether a complete policy is compatible with one candidate field.
	 *
	 * @param array $policy Candidate Network policy.
	 * @param array $field Candidate catalogue field.
	 */
	public function policy_is_compatible( array $policy, array $field ): bool {
		return $this->valid_policy_for_field( $policy, $field );
	}

	/**
	 * Project a complete or partial policy over one native field definition.
	 *
	 * @return array|WP_Error
	 */
	public function project_field( array $field, array $policy ): array|WP_Error {
		$validation = $policy['validation'] ?? [];
		if ( ! is_array( $validation ) ) {
			return $this->error( 'profile_configuration_incompatible', 'Profile field configuration is incompatible.', 400 );
		}
		$normalized_policy = [
			'enabled' => $policy['enabled'] ?? true,
			'archived' => $policy['archived'] ?? false,
			'edit_contexts' => $policy['edit_contexts'] ?? [ 'profile', 'admin' ],
			'validation' => array_merge( [ 'format' => 'native' ], $validation ),
			'retired_choices' => $policy['retired_choices'] ?? [],
		];
		foreach ( [ 'choice_source', 'choice_labels', 'presentation' ] as $extension_key ) {
			if ( array_key_exists( $extension_key, $policy ) ) {
				$normalized_policy[ $extension_key ] = $policy[ $extension_key ];
			}
		}
		$field['policy'] = $normalized_policy;
		$projected = $this->choice_policy->apply( $field, $normalized_policy, $this->choice_sources );
		if ( is_wp_error( $projected ) ) {
			return $projected;
		}
		return $projected;
	}

	private function valid_policy_for_kind( array $policy, $kind ): bool {
		if ( ! is_string( $kind ) && null !== $kind ) {
			return false;
		}
		if ( ! is_bool( $policy['enabled'] ?? null ) || ! is_bool( $policy['archived'] ?? null ) || ! is_array( $policy['edit_contexts'] ?? null ) || ! array_is_list( $policy['edit_contexts'] ) || ! is_array( $policy['validation'] ?? null ) ) {
			return false;
		}
		$retired_choices = array_key_exists( 'retired_choices', $policy ) ? $policy['retired_choices'] : [];
		if ( ! $this->retired_choices_are_valid( $retired_choices ) || ( [] !== $retired_choices && ! in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) ) ) {
			return false;
		}
		foreach ( $policy['edit_contexts'] as $context ) {
			if ( ! is_string( $context ) || ! in_array( $context, [ 'registration', 'profile', 'admin' ], true ) ) {
				return false;
			}
		}

		$validation = $policy['validation'];
		$format = $validation['format'] ?? 'native';
		if ( ! is_string( $format ) || ! in_array( $format, [ 'native', 'email', 'url' ], true ) ) {
			return false;
		}
		$length_kinds = [ 'text', 'textarea', 'phone', 'url' ];
		$number_kind = 'number' === $kind;
		foreach ( [ 'min_length', 'max_length' ] as $key ) {
			if ( array_key_exists( $key, $validation ) && ( ! is_int( $validation[ $key ] ) || $validation[ $key ] < 0 || ! in_array( $kind, $length_kinds, true ) ) ) {
				return false;
			}
		}
		foreach ( [ 'min_number', 'max_number' ] as $key ) {
			if ( array_key_exists( $key, $validation ) && ( ! ( is_int( $validation[ $key ] ) || is_float( $validation[ $key ] ) ) || ! is_finite( (float) $validation[ $key ] ) || ! $number_kind ) ) {
				return false;
			}
		}
		if ( isset( $validation['min_length'], $validation['max_length'] ) && $validation['min_length'] > $validation['max_length'] ) {
			return false;
		}
		if ( isset( $validation['min_number'], $validation['max_number'] ) && $validation['min_number'] > $validation['max_number'] ) {
			return false;
		}
		if ( 'email' === $format && 'text' !== $kind ) {
			return false;
		}
		if ( 'url' === $format && ! in_array( $kind, [ 'text', 'url' ], true ) ) {
			return false;
		}
		return true;
	}

	private function valid_policy_for_field( array $policy, array $field ): bool {
		$projected = $this->project_field( $field, $policy );
		if ( is_wp_error( $projected ) || ! $this->valid_policy_for_kind( $projected['policy'] ?? [], $projected['kind'] ?? null ) ) {
			return false;
		}
		$retired_choices = $projected['policy']['retired_choices'] ?? [];
		if ( [] === $retired_choices ) {
			return true;
		}
		$choices = $projected['choices'] ?? null;
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) ) {
			return false;
		}
		$native_values = [];
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! is_string( $choice['value'] ?? null ) ) {
				return false;
			}
			$native_values[] = $choice['value'];
		}
		foreach ( $retired_choices as $retired_choice ) {
			if ( ! in_array( $retired_choice, $native_values, true ) ) {
				return false;
			}
		}
		return true;
	}

	private function retired_choices_are_valid( $choices ): bool {
		if ( ! is_array( $choices ) || ! array_is_list( $choices ) || count( $choices ) > 1000 ) {
			return false;
		}
		$seen = [];
		foreach ( $choices as $choice ) {
			if ( ! is_string( $choice ) || '' === $choice || 1 !== preg_match( '//u', $choice ) || str_contains( $choice, "\0" ) ) {
				return false;
			}
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $choice, 'UTF-8' ) : preg_match_all( '/./us', $choice, $matches );
			if ( false === $length || $length > 200 || isset( $seen[ $choice ] ) ) {
				return false;
			}
			$seen[ $choice ] = true;
		}
		return true;
	}

	private function catalogue_revision( array $bindings, array $policies, string $native_signature, array $choice_sources = [] ): ?string {
		$canonical_bindings = $this->canonical_configuration_map( $bindings, false );
		$canonical_policies = $this->canonical_configuration_map( $policies, true );
		if ( null === $canonical_bindings || null === $canonical_policies ) {
			return null;
		}
		$material = new stdClass();
		$material->bindings = $canonical_bindings;
		$material->native_signature = $native_signature;
		$material->policies = $canonical_policies;
		if ( [] !== $choice_sources ) {
			ksort( $choice_sources, SORT_STRING );
			$canonical_sources = new stdClass();
			foreach ( $choice_sources as $source_key => $options ) {
				$canonical = $this->canonicalize_array( $options, false );
				if ( ! is_string( $source_key ) || ! is_array( $options ) || ! is_array( $canonical ) ) {
					return null;
				}
				$canonical_sources->{ $source_key } = $canonical;
			}
			$material->choice_sources = $canonical_sources;
		}
		$json = json_encode( $material, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		return is_string( $json ) ? hash( 'sha256', $json ) : null;
	}

	private function canonical_configuration_map( array $map, bool $is_policy_map ): ?stdClass {
		$keys = array_keys( $map );
		if ( [] !== $keys && array_is_list( $map ) ) {
			return null;
		}
		sort( $keys, SORT_STRING );
		$output = new stdClass();
		foreach ( $keys as $key ) {
			$value = $map[ $key ];
			if ( ! is_string( $key ) || ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
				return null;
			}
			if ( $is_policy_map ) {
				if ( array_key_exists( 'retired_choices', $value ) ) {
					if ( ! is_array( $value['retired_choices'] ) || ! array_is_list( $value['retired_choices'] ) ) {
						return null;
					}
					if ( [] === $value['retired_choices'] ) {
						unset( $value['retired_choices'] );
					} else {
						sort( $value['retired_choices'], SORT_STRING );
					}
				}
				$policy = new stdClass();
				$policy_keys = array_keys( $value );
				sort( $policy_keys, SORT_STRING );
				foreach ( $policy_keys as $policy_key ) {
					$policy_value = $value[ $policy_key ];
					if ( 'validation' === $policy_key ) {
						if ( ! is_array( $policy_value ) ) {
							return null;
						}
						$policy_value = $this->canonicalize_array( $policy_value, true );
					} else {
						$policy_value = $this->canonicalize_array( $policy_value, false );
					}
					if ( null === $policy_value ) {
						return null;
					}
					$policy->{(string) $policy_key} = $policy_value;
				}
				$output->{(string) $key} = $policy;
			} else {
				$output->{(string) $key} = $this->canonicalize_array( $value, true );
				if ( ! $output->{(string) $key} instanceof stdClass ) {
					return null;
				}
			}
		}
		return $output;
	}

	private function canonicalize_array( $value, bool $force_object ) {
		if ( ! is_array( $value ) ) {
			if ( null === $value || is_string( $value ) || is_bool( $value ) || is_int( $value ) || is_float( $value ) && is_finite( $value ) ) {
				return $value;
			}
			return null;
		}
		if ( [] === $value && $force_object ) {
			return new stdClass();
		}
		if ( array_is_list( $value ) ) {
			$output = [];
			foreach ( $value as $child ) {
				$canonical = $this->canonicalize_array( $child, false );
				if ( null === $canonical && null !== $child ) {
					return null;
				}
				$output[] = $canonical;
			}
			return $output;
		}
		$keys = array_keys( $value );
		sort( $keys, SORT_STRING );
		$output = new stdClass();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				return null;
			}
			$canonical = $this->canonicalize_array( $value[ $key ], false );
			if ( null === $canonical && null !== $value[ $key ] ) {
				return null;
			}
			$output->{$key} = $canonical;
		}
		return $output;
	}

	/** Where no policy is stored, a field may be used by its profile and administrators, and at registration if it is required on a new installation. */
	private function default_edit_contexts( array $native_definition ): array {
		$contexts = [ 'profile', 'admin' ];
		if ( true === ( $native_definition['native_required'] ?? null ) && $this->native_required_at_signup ) {
			$contexts[] = 'registration';
		}
		return $contexts;
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
