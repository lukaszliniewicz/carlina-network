<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The current-password proof for changing an account's e-mail address or password. Every route counts
 * its wrong passwords here, so five wrong passwords in fifteen minutes pause all of them together.
 */
final class IARF_Account_Password_Proof {
	private const FAILURES = 'iarf_account_proof_failures_';
	private const MAX_FAILURES = 5;
	private const FAILURE_WINDOW = 900;

	/** @return true|WP_Error */
	public static function check( object $user, string $password ): true|WP_Error {
		$key = self::FAILURES . $user->ID;
		$failures = (int) get_transient( $key );
		if ( $failures >= self::MAX_FAILURES ) {
			return new WP_Error( 'account_proof_rate_limited', __( 'Too many attempts. Please wait 15 minutes and try again.', 'iarf-network' ), [ 'status' => 429 ] );
		}
		if ( '' !== $password && wp_check_password( $password, (string) $user->user_pass, $user->ID ) ) {
			delete_transient( $key );
			return true;
		}
		set_transient( $key, $failures + 1, self::FAILURE_WINDOW );
		return new WP_Error( 'account_current_password_incorrect', __( 'Your current password is not correct.', 'iarf-network' ), [ 'status' => 403 ] );
	}
}
