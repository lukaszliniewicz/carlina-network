<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read-only registration policy with safe legacy defaults. */
final class IARF_Registration_Policy {
	public const OPTION = 'iarf_registration_policy_v1';
	private const SIGNUP_META = 'iarf_registration_policy';

	/** Read the exact stored JSON policy, or derive the compatibility default. */
	public static function read(): array|WP_Error {
		if ( ! function_exists( 'get_option' ) ) {
			return self::unavailable();
		}

		$missing = new stdClass();
		try {
			$stored = get_option( self::OPTION, $missing );
			if ( $stored === $missing ) {
				// The option alone decides. While the preset's supplier is missing, accounts still wait for approval.
				return self::defaults( IARF_Profile_Presets::switched_on() );
			}
			if ( ! is_string( $stored ) || '' === $stored ) {
				return self::unavailable();
			}
			$decoded = json_decode( $stored, false, 8, JSON_THROW_ON_ERROR );
			if ( ! $decoded instanceof stdClass ) {
				return self::unavailable();
			}
			return self::validate( get_object_vars( $decoded ) );
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
	}

	/** Validate the complete object shape used in the option and signup snapshot. */
	public static function validate( mixed $policy ): array|WP_Error {
		if ( ! is_array( $policy ) ) {
			return self::unavailable();
		}
		$keys = array_keys( $policy );
		$expected = [ 'schema_version', 'approval_mode', 'notifications', 'newsletter_integration' ];
		sort( $keys, SORT_STRING );
		sort( $expected, SORT_STRING );
		if ( $keys !== $expected
			|| 1 !== $policy['schema_version']
			|| ! in_array( $policy['approval_mode'], [ 'manual', 'automatic' ], true )
			|| ! in_array( $policy['notifications'], [ 'review', 'native', 'none' ], true )
			|| ! is_bool( $policy['newsletter_integration'] )
		) {
			return self::unavailable();
		}
		return [
			'schema_version' => 1,
			'approval_mode' => $policy['approval_mode'],
			'notifications' => $policy['notifications'],
			'newsletter_integration' => $policy['newsletter_integration'],
		];
	}

	/** Legacy Native signups retain the original manual-review behaviour. */
	public static function from_signup_meta( array $meta ): array|WP_Error {
		if ( ! array_key_exists( self::SIGNUP_META, $meta ) ) {
			return self::defaults( true );
		}
		return self::validate( $meta[ self::SIGNUP_META ] );
	}

	private static function defaults( bool $preset_enabled ): array {
		return [
			'schema_version' => 1,
			'approval_mode' => $preset_enabled ? 'manual' : 'automatic',
			'notifications' => $preset_enabled ? 'review' : 'native',
			'newsletter_integration' => $preset_enabled,
		];
	}

	private static function unavailable(): WP_Error {
		return new WP_Error( 'registration_policy_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}
}
