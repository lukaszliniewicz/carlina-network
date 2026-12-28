<?php
declare( strict_types = 1 );

/**
 * Members change their own sign-in email and password only in the account settings, where the
 * current password and a link sent to the new address are required. Core's user REST routes and
 * the wp-admin profile page would otherwise change them with a signed-in session alone, and
 * BuddyPress's general settings without an attempt limit or signing out other devices. People who
 * can edit users keep core's and BuddyPress's behaviour.
 */
final class IARF_Account_Credentials_Guard {
	public static function register_hooks(): void {
		add_filter( 'rest_request_before_callbacks', [ self::class, 'guard_rest' ], 10, 3 );
		add_action( 'personal_options_update', [ self::class, 'skip_core_email_confirmation' ], 5 );
		add_action( 'user_profile_update_errors', [ self::class, 'guard_profile' ], 10, 3 );
		add_action( 'bp_actions', [ self::class, 'skip_buddypress_general_settings' ], 1 );
	}

	/** BuddyPress's own email and password form, and its emailed confirmation, run at bp_actions priority 10. */
	public static function skip_buddypress_general_settings(): void {
		if ( ! self::applies() ) { return; }
		remove_action( 'bp_actions', 'bp_settings_action_general' );
		remove_action( 'bp_actions', 'bp_settings_verify_email_change' );
	}

	/** Covers /wp/v2/users and every controller built on it, such as BuddyPress members. */
	public static function guard_rest( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request || ! in_array( $request->get_method(), [ 'POST', 'PUT', 'PATCH' ], true ) ) { return $response; }
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! ( $callback[0] ?? null ) instanceof WP_REST_Users_Controller ) { return $response; }
		$method = (string) ( $callback[1] ?? '' );
		$own = 'update_current_item' === $method || ( 'update_item' === $method && (int) $request['id'] === get_current_user_id() );
		if ( ! $own || ! self::applies() ) { return $response; }
		$email = $request['email'];
		$email_changed = is_string( $email ) && 0 !== strcasecmp( trim( $email ), (string) wp_get_current_user()->user_email );
		return isset( $request['password'] ) || $email_changed ? self::refusal() : $response;
	}

	/** Core would mail a link that changes the address with no current password. */
	public static function skip_core_email_confirmation(): void {
		if ( self::applies() ) { remove_action( 'personal_options_update', 'send_confirmation_on_profile_email' ); }
	}

	public static function guard_profile( $errors, $update, $user ): void {
		if ( ! $errors instanceof WP_Error || ! $update || ! is_object( $user ) || (int) ( $user->ID ?? 0 ) !== get_current_user_id() || ! self::applies() ) { return; }
		$saved = wp_get_current_user();
		$email_changed = isset( $user->user_email ) && 0 !== strcasecmp( trim( (string) $user->user_email ), (string) $saved->user_email );
		if ( empty( $user->user_pass ) && ! $email_changed ) { return; }
		$settings = home_url( '/network/members/' . rawurlencode( (string) $saved->user_nicename ) . '/settings' );
		/* translators: %s: link to the member's account settings. */
		$errors->add( 'account_credentials_elsewhere', sprintf( __( 'Change your email address or password in your <a href="%s">account settings</a>.', 'iarf-network' ), esc_url( $settings ) ) );
	}

	private static function applies(): bool { return is_user_logged_in() && ! current_user_can( 'edit_users' ); }

	private static function refusal(): WP_Error {
		return new WP_Error( 'account_credentials_elsewhere', __( 'Change your email address or password in your account settings.', 'iarf-network' ), [ 'status' => 403 ] );
	}
}
