<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rejects Native xProfile writes that violate a managed choice policy.
 *
 * BuddyPress 14.5 passes the incoming value and one argument array to
 * `bp_xprofile_set_field_data_pre_save`. The array carries the exact field,
 * owner, and proposed value supplied to the Native setter.
 */
final class IARF_Profile_Native_Choice_Guard {

	private static bool $registered = false;

	public static function register_hooks(): void {
		if ( self::$registered ) {
			return;
		}
		if ( ! function_exists( 'add_filter' ) ) {
			throw new RuntimeException( 'Native profile choice validation could not be registered.' );
		}

		add_filter( 'bp_xprofile_set_field_data_pre_save', [ self::class, 'pre_save' ], PHP_INT_MAX, 2 );
		self::$registered = true;
	}

	/**
	 * Preserve prior Native short-circuit results, then validate managed choices.
	 *
	 * @param mixed $result Existing BuddyPress short-circuit result.
	 * @param mixed $arguments BuddyPress 14.5 field argument array.
	 * @return mixed
	 */
	public static function pre_save( mixed $result, mixed $arguments = null ): mixed {
		if ( false !== $result ) {
			return $result;
		}

		if ( ! is_array( $arguments ) || ! is_object( $arguments['field'] ?? null )
			|| ! array_key_exists( 'user_id', $arguments ) || ! array_key_exists( 'value', $arguments )
		) {
			return self::configuration_error();
		}

		$field_id = self::positive_integer( $arguments['field']->id ?? null );
		$owner_id = self::positive_integer( $arguments['user_id'] );
		if ( null === $field_id || null === $owner_id ) {
			return self::configuration_error();
		}

		$store = new IARF_Profile_Configuration_Store();
		try {
			$stored = $store->read();
		} catch ( Throwable $error ) {
			return self::configuration_error();
		}
		if ( true !== $stored['ok'] || ! is_array( $stored['configuration'] ?? null ) ) {
			return self::configuration_error();
		}

		$configuration = $stored['configuration'];
		$binding = self::binding_for_native_id( $configuration, $field_id );
		if ( null === $binding ) {
			return false;
		}
		[ $field_key, $policy ] = $binding;
		if ( ! self::policy_needs_guard( $policy ) ) {
			return false;
		}

		try {
			$snapshot = ( new IARF_Profile_Manager_Module() )->catalogue()->snapshot();
		} catch ( Throwable $error ) {
			return self::configuration_error();
		}
		if ( self::is_error( $snapshot ) || ! is_array( $snapshot ) || ! is_array( $snapshot['fields'] ?? null ) ) {
			return self::configuration_error();
		}

		$field = $snapshot['fields'][ $field_key ] ?? null;
		if ( ! is_array( $field ) || ( $field['field_key'] ?? null ) !== $field_key
			|| ! is_array( $field['source'] ?? null )
			|| 'buddypress' !== ( $field['source']['provider'] ?? null )
			|| $field_id !== ( $field['source']['field_id'] ?? null )
			|| ( array_key_exists( 'wp_user_key', $field ) && null !== $field['wp_user_key'] )
		) {
			return self::configuration_error();
		}

		$effective_policy = $field['policy'] ?? null;
		if ( ! is_array( $effective_policy ) ) {
			return self::configuration_error();
		}
		if ( ! self::policy_needs_guard( $effective_policy ) ) {
			return false;
		}

		$adapter = self::adapter();
		try {
			$current = $adapter->read_value( $field_id, $owner_id );
		} catch ( Throwable $error ) {
			return self::values_unavailable_error();
		}
		if ( self::is_error( $current ) ) {
			return self::values_unavailable_error();
		}

		$incoming = self::canonicalize_native_choice_value( $field, $arguments['field'], $arguments['value'] );
		if ( self::is_error( $incoming ) ) {
			return self::values_unavailable_error();
		}
		$choice_policy = new IARF_Profile_Choice_Policy();
		$error = $choice_policy->value_error( $field, $incoming, 'profile', [ $field_key => $current ] );
		if ( null === $error ) {
			return false;
		}

		return new WP_Error(
			'profile_values_invalid',
			__( 'Profile values are invalid.', 'iarf-network' ),
			IARF_Profile_Value_Errors::data( [ $field_key => $error ] )
		);
	}

	/** @return array{0:string,1:array}|null */
	private static function binding_for_native_id( array $configuration, int $field_id ): ?array {
		$bindings = $configuration['bindings'] ?? null;
		$policies = $configuration['policies'] ?? null;
		if ( ! is_array( $bindings ) || ! is_array( $policies ) ) {
			return null;
		}

		$matches = [];
		foreach ( $bindings as $field_key => $binding ) {
			if ( ! is_string( $field_key ) || ! is_array( $binding ) || 'buddypress' !== ( $binding['provider'] ?? null )
				|| $field_id !== ( $binding['field_id'] ?? null )
			) {
				continue;
			}
			$policy = $policies[ $field_key ] ?? [];
			if ( ! is_array( $policy ) ) {
				return [ $field_key, [] ];
			}
			$matches[] = [ $field_key, $policy ];
		}

		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private static function policy_needs_guard( array $policy ): bool {
		return ( array_key_exists( 'choice_source', $policy ) && null !== $policy['choice_source'] )
			|| ( is_array( $policy['retired_choices'] ?? null ) && [] !== $policy['retired_choices'] );
	}

	private static function canonicalize_native_choice_value( array $field, object $native_field, mixed $value ): mixed {
		$kind = $field['kind'] ?? null;
		if ( ! in_array( $kind, [ 'single_choice', 'multi_choice' ], true ) ) {
			return $value;
		}
		if ( 'single_choice' === $kind && ! is_string( $value ) ) {
			return $value;
		}
		if ( 'multi_choice' === $kind && ( ! is_array( $value ) || ! array_is_list( $value ) ) ) {
			return $value;
		}
		if ( ! method_exists( $native_field, 'get_children' ) ) {
			return self::values_unavailable_error();
		}

		try {
			$children = IARF_BuddyPress_Field_Adapter::with_native_wordpress_setters(
				static fn() => $native_field->get_children()
			);
		} catch ( Throwable $error ) {
			return self::values_unavailable_error();
		}
		if ( ! is_array( $children ) ) {
			return self::values_unavailable_error();
		}

		$canonical_by_native = [];
		$native_by_canonical = [];
		foreach ( $children as $child ) {
			if ( ! is_object( $child ) || ! is_string( $child->name ?? null ) ) {
				return self::values_unavailable_error();
			}
			$canonical = stripslashes( $child->name );
			if ( array_key_exists( $child->name, $canonical_by_native )
				|| ( array_key_exists( $canonical, $native_by_canonical ) && $native_by_canonical[ $canonical ] !== $child->name )
			) {
				return self::values_unavailable_error();
			}
			$canonical_by_native[ $child->name ] = $canonical;
			$native_by_canonical[ $canonical ] = $child->name;
		}

		$canonicalize = static fn( string $selected ): string => $canonical_by_native[ $selected ] ?? $selected;
		if ( is_string( $value ) ) {
			return $canonicalize( $value );
		}

		$canonical_values = [];
		foreach ( $value as $selected ) {
			$canonical_values[] = is_string( $selected ) ? $canonicalize( $selected ) : $selected;
		}
		return $canonical_values;
	}

	private static function adapter(): IARF_BuddyPress_Field_Adapter {
		return new IARF_BuddyPress_Field_Adapter();
	}

	private static function positive_integer( mixed $value ): ?int {
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/\A[1-9][0-9]*\z/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		return null;
	}

	private static function is_error( mixed $value ): bool {
		return function_exists( 'is_wp_error' ) && is_wp_error( $value );
	}

	private static function configuration_error(): WP_Error {
		return new WP_Error( 'profile_configuration_unavailable', __( 'Profile configuration is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
	}

	private static function values_unavailable_error(): WP_Error {
		return new WP_Error( 'profile_values_unavailable', __( 'Profile values are unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
	}
}
