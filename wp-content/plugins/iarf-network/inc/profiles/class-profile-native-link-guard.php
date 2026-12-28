<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-values.php';

/**
 * Validates and cleans link-role values before BuddyPress stores them.
 *
 * The Native route bypasses the profile form. This guard cleans values supplied
 * by that route and refuses invalid addresses before any database write.
 */
final class IARF_Profile_Native_Link_Guard {
	/** @var array<int,array{field_id:int,owner_id:int,target:string,used:bool}> */
	private static array $write_scopes = [];
	private static bool $registered = false;

	public static function register_hooks(): void {
		if ( self::$registered ) {
			return;
		}
		if ( ! function_exists( 'add_filter' ) ) {
			throw new RuntimeException( 'Native profile link validation could not be registered.' );
		}
		add_filter( 'bp_xprofile_set_field_data_pre_save', [ self::class, 'pre_save' ], PHP_INT_MAX, 2 );
		self::$registered = true;
	}

	/**
	 * @param mixed $result Existing BuddyPress short-circuit result.
	 * @param mixed $arguments BuddyPress field argument array.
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

		$scope_index = self::active_scope_index( $field_id, $owner_id );
		if ( null !== $scope_index ) {
			$scope =& self::$write_scopes[ $scope_index ];
			if ( true === $scope['used'] || $arguments['value'] !== $scope['target'] ) {
				unset( $scope );
				return self::recovery_error();
			}
			$scope['used'] = true;
			unset( $scope );
			return false;
		}

		try {
			$stored = ( new IARF_Profile_Configuration_Store() )->read();
		} catch ( Throwable $error ) {
			return self::configuration_error();
		}
		if ( true !== ( $stored['ok'] ?? null ) || ! is_array( $stored['configuration'] ?? null ) ) {
			return self::configuration_error();
		}
		$binding = self::binding_for_native_id( $stored['configuration'], $field_id );
		if ( null === $binding ) {
			return false;
		}
		[ $field_key, $binding_data ] = $binding;
		$role = $binding_data['semantic_role'] ?? null;
		if ( ! is_string( $role ) || ! str_starts_with( $role, 'link.' ) ) {
			return false;
		}

		$value = $arguments['value'];
		if ( null === $value || '' === $value ) {
			return false;
		}
		if ( ! is_string( $value ) ) {
			return self::invalid_error( $field_key, IARF_Profile_Link_Cleaner::ERROR_INVALID_INPUT );
		}
		$cleaned = IARF_Profile_Link_Values::clean( $role, $value );
		if ( true !== ( $cleaned['ok'] ?? null ) ) {
			return self::invalid_error( $field_key, (string) ( $cleaned['code'] ?? IARF_Profile_Link_Cleaner::ERROR_INVALID_INPUT ) );
		}
		$clean = $cleaned['value'];
		if ( $clean === $value ) {
			return false;
		}
		if ( ! function_exists( 'xprofile_set_field_data' ) ) {
			return self::storage_error();
		}

		self::$write_scopes[] = [
			'field_id' => $field_id,
			'owner_id' => $owner_id,
			'target'   => $clean,
			'used'     => false,
		];
		try {
			$saved = xprofile_set_field_data( $field_id, $owner_id, $clean, ! empty( $arguments['is_required'] ) );
		} catch ( Throwable $error ) {
			$saved = false;
		} finally {
			array_pop( self::$write_scopes );
		}
		if ( is_wp_error( $saved ) || false === $saved ) {
			return self::storage_error();
		}
		return true;
	}

	/** @return array{0:string,1:array}|null */
	private static function binding_for_native_id( array $configuration, int $field_id ): ?array {
		$bindings = $configuration['bindings'] ?? null;
		if ( ! is_array( $bindings ) ) {
			return null;
		}
		$matches = [];
		foreach ( $bindings as $field_key => $binding ) {
			if ( is_string( $field_key ) && is_array( $binding )
				&& 'buddypress' === ( $binding['provider'] ?? null )
				&& $field_id === ( $binding['field_id'] ?? null )
			) {
				$matches[] = [ $field_key, $binding ];
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private static function active_scope_index( int $field_id, int $owner_id ): ?int {
		for ( $index = count( self::$write_scopes ) - 1; $index >= 0; --$index ) {
			$scope = self::$write_scopes[ $index ];
			if ( $scope['field_id'] === $field_id && $scope['owner_id'] === $owner_id ) {
				return $index;
			}
		}
		return null;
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

	private static function invalid_error( string $field_key, string $code ): WP_Error {
		return new WP_Error(
			'profile_values_invalid',
			__( 'Profile values are invalid.', 'iarf-network' ),
			IARF_Profile_Value_Errors::data( [ $field_key => $code ] )
		);
	}

	private static function configuration_error(): WP_Error {
		return new WP_Error( 'profile_configuration_unavailable', __( 'Profile configuration is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
	}

	private static function storage_error(): WP_Error {
		return new WP_Error( 'profile_values_unavailable', __( 'Profile values are unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
	}

	private static function recovery_error(): WP_Error {
		return new WP_Error( 'profile_native_recovery_conflict', __( 'A reviewed profile value could not be restored.', 'iarf-network' ), [ 'status' => 409 ] );
	}
}
