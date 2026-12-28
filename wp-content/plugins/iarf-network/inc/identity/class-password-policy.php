<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one password rule for sign-up, for changing a password and for resetting it: at least eight
 * characters (a site may ask for more with the iarf_password_minimum_length filter), and not one of the
 * passwords that every guessing list starts with.
 */
final class IARF_Password_Policy {
	public const DEFAULT_MINIMUM = 8;

	/** Matched without regard to case. */
	private const COMMON = [
		'password', 'password1', 'password12', 'password123', 'passw0rd', '12345678', '123456789',
		'1234567890', '11111111', 'qwertyui', 'qwerty123', 'qwertyuiop', 'abc12345', 'iloveyou',
		'letmein1', 'welcome1', 'admin123', 'monkey12', 'dragon12', 'sunshine1', 'princess1', 'football1',
	];

	public static function minimum(): int {
		/**
		 * Sets the minimum length of a password at sign-up, password change and reset.
		 * Return a larger number to ask for more, as values below eight are ignored.
		 */
		return max( self::DEFAULT_MINIMUM, (int) apply_filters( 'iarf_password_minimum_length', self::DEFAULT_MINIMUM ) );
	}

	/** @return 'short'|'common'|null What is wrong with the password, or null when it may be used. */
	public static function problem( string $password ): ?string {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $password, 'UTF-8' ) : strlen( $password );
		if ( $length < self::minimum() ) {
			return 'short';
		}
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $password, 'UTF-8' ) : strtolower( $password );
		return in_array( $lower, self::COMMON, true ) ? 'common' : null;
	}
}
