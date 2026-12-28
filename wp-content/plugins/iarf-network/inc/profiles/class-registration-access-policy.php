<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Aligns Native public signup and approval with the published managed form. */
final class IARF_Registration_Access_Policy {
	public const CUTOFF_OPTION = 'iarf_registration_approval_cutoff_v1';
	/** Written with the cutoff and only then: a new installation lets its required profile fields be used at registration. */
	public const NATIVE_REQUIRED_AT_SIGNUP_OPTION = 'iarf_profile_native_required_at_signup_v1';
	/** Written with the cutoff for a new installation only: sign-ups confirm their e-mail address. An existing site stays off until an administrator turns it on. */
	public const CONFIRM_EMAIL_OPTION = 'iarf_registration_confirm_email_v1';

	/** Explicit activation/deployment step; ordinary reads never initialize it. */
	public static function install(): true|WP_Error {
		$current = get_option( self::CUTOFF_OPTION, '' );
		if ( is_string( $current ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $current ) ) {
			return true;
		}
		if ( '' !== $current ) {
			return new WP_Error( 'registration_policy_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
		}
		$cutoff = gmdate( 'Y-m-d H:i:s' );
		// A site that never stored a profile configuration is new. An older site may lack the cutoff too, but it keeps its field defaults.
		$new_installation = null === get_option( IARF_Profile_Configuration_Store::OPTION, null );
		add_option( self::CUTOFF_OPTION, $cutoff, '', false );
		if ( get_option( self::CUTOFF_OPTION, '' ) !== $cutoff ) {
			return new WP_Error( 'registration_policy_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
		}
		if ( $new_installation ) {
			add_option( self::NATIVE_REQUIRED_AT_SIGNUP_OPTION, '1', '', false );
			add_option( self::CONFIRM_EMAIL_OPTION, '1', '', false );
		}
		return true;
	}

	public static function managed_authoritative(): bool {
		$raw = get_option( IARF_Profile_Configuration_Store::OPTION, null );
		if ( null === $raw ) {
			return false;
		}
		if ( ! is_string( $raw ) || strlen( $raw ) > IARF_Profile_Configuration_Store::MAX_DOCUMENT_BYTES ) {
			return true;
		}
		$configuration = json_decode( $raw, true, 32 );
		return ! is_array( $configuration ) || [] !== ( new IARF_Profile_Configuration_Store() )->validate( $configuration )
			|| null !== $configuration['registration']['active_revision'];
	}

	/** The published managed form is taking public signups at /register/. */
	public static function accepts_signups(): bool {
		$raw = get_option( IARF_Profile_Configuration_Store::OPTION, null );
		if ( ! is_string( $raw ) || strlen( $raw ) > IARF_Profile_Configuration_Store::MAX_DOCUMENT_BYTES ) {
			return false;
		}
		$configuration = json_decode( $raw, true, 32 );
		return is_array( $configuration ) && [] === ( new IARF_Profile_Configuration_Store() )->validate( $configuration )
			&& null !== $configuration['registration']['active_revision'] && true === $configuration['registration']['enabled'];
	}

	/** Whether sign-ups must confirm their e-mail address before the account is approved. */
	public static function confirms_email(): bool {
		return '1' === (string) get_option( self::CONFIRM_EMAIL_OPTION, '' );
	}

	/** Whether this installation was set up with the required profile fields usable at registration. */
	public static function native_required_at_signup(): bool {
		return '1' === (string) get_option( self::NATIVE_REQUIRED_AT_SIGNUP_OPTION, '' );
	}

	/**
	 * Visitors can sign up: a published managed form, or WordPress's own registration switch while no managed form
	 * takes signups. A new site has neither, so it shows no sign-up link.
	 */
	public static function sign_up_offered(): bool {
		return self::accepts_signups() || (bool) get_option( 'users_can_register', false );
	}

	public static function register_hooks(): void {
		add_filter( 'pre_option_users_can_register', static fn( $value ) => self::managed_authoritative() ? 0 : $value );
		// Core's switch stays off while the managed form takes signups, so the theme asks here where to send visitors.
		// A translated page sends visitors to the signup page in its own language.
		add_filter( 'iarf_theme_registration_url', static fn( $url ) => self::accepts_signups()
			? ( function_exists( 'iarf_network_register_url' ) ? trailingslashit( iarf_network_register_url() ) : home_url( '/register/' ) )
			: ( self::sign_up_offered() ? $url : '' ) );
		add_filter( 'registration_errors', static function( $errors ) {
			if ( self::managed_authoritative() ) {
				$errors->add( 'registration_managed', 'Please use the site registration form.' );
			}
			return $errors;
		} );
		add_filter( 'bp_core_validate_user_signup', static function( $result ) {
			if ( self::managed_authoritative() && is_array( $result ) && isset( $result['errors'] ) && is_wp_error( $result['errors'] ) ) {
				$result['errors']->add( 'registration_managed', 'Please use the site registration form.' );
			}
			return $result;
		} );
		foreach ( [ 'bp_rest_signup_create_item_permissions_check', 'bp_rest_signup_activate_item_permissions_check' ] as $hook ) {
			add_filter( $hook, static fn( $result ) => self::managed_authoritative()
				? new WP_Error( 'registration_managed', 'Please use the site registration form.', [ 'status' => 403 ] ) : $result );
		}
		add_filter( 'insert_user_meta', static function( $meta, $user, $update, $userdata ) {
			if ( ! $update && '' !== get_option( self::CUTOFF_OPTION, '' ) && ! array_key_exists( 'iarf_approval_status', $meta ) ) {
				$creator_approves = get_current_user_id() > 0 && current_user_can( 'create_users' );
				$administrator = is_array( $userdata ) && 'administrator' === ( $userdata['role'] ?? '' );
				$meta['iarf_approval_status'] = $creator_approves || $administrator ? 'approved' : 'pending';
			}
			return $meta;
		}, PHP_INT_MAX - 1, 4 );
		add_action( 'bp_actions', static function() {
			if ( self::managed_authoritative() && function_exists( 'bp_is_current_component' ) && bp_is_current_component( 'activate' ) ) {
				wp_safe_redirect( home_url( '/register/' ) );
				exit;
			}
		}, 0 );
	}
}
