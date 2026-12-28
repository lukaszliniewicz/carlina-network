<?php
declare( strict_types = 1 );

require_once dirname( __DIR__ ) . '/notifications/class-mail-locale.php';
require_once __DIR__ . '/class-account-password-proof.php';
require_once __DIR__ . '/class-password-policy.php';

/**
 * A member's own sign-in email and password. The current password proves every change, a new
 * address takes effect only once it is confirmed from that address, and a new password signs out
 * every other device. Someone allowed to edit another member's account changes it directly, and
 * that is audited.
 */
final class IARF_Account_Credentials_Service {
	public const PENDING_META = 'iarf_pending_account_email';
	private const CONFIRMATION_TTL = 86400;
	private const MAX_PASSWORD = 4096;

	public function __construct( private $clock = null ) {}

	public function state( int $owner ): array|WP_Error {
		$user = get_userdata( $owner );
		if ( ! $user ) { return $this->error( 'account_not_found', 'Account not found.', 404 ); }
		$pending = $this->pending( $owner );
		return [
			'email'              => (string) $user->user_email,
			'pending_email'      => $pending['email'] ?? null,
			'pending_expires_at' => null === $pending ? null : gmdate( 'c', $pending['expires_at'] ),
		];
	}

	public function update( int $owner, int $actor, array $input ): array|WP_Error {
		$user = get_userdata( $owner );
		if ( ! $user || $actor <= 0 ) { return $this->error( 'account_not_found', 'Account not found.', 404 ); }
		if ( array_key_exists( 'confirm_email_token', $input ) ) {
			if ( $actor !== $owner || ! is_string( $input['confirm_email_token'] ) ) { return $this->error( 'account_request_invalid', 'Account request is invalid.', 400 ); }
			return $this->confirm_email( $user, $input['confirm_email_token'] );
		}
		$email = is_string( $input['email'] ?? null ) ? trim( $input['email'] ) : '';
		$password = is_string( $input['password'] ?? null ) ? $input['password'] : '';
		$current = is_string( $input['current_password'] ?? null ) ? $input['current_password'] : '';
		$cancel = true === ( $input['cancel_pending_email'] ?? false );
		if ( '' !== $email && ( ! is_email( $email ) || sanitize_email( $email ) !== $email ) ) { return $this->error( 'account_email_invalid', __( 'Enter a valid email address.', 'iarf-network' ), 400 ); }
		$problem = '' === $password ? null : IARF_Password_Policy::problem( $password );
		if ( 'short' === $problem ) {
			/* translators: %d: minimum number of characters. */
			return $this->error( 'account_password_too_short', sprintf( __( 'Use at least %d characters for your new password.', 'iarf-network' ), IARF_Password_Policy::minimum() ), 400 );
		}
		if ( 'common' === $problem ) {
			return $this->error( 'account_password_common', __( 'This password is too common. Choose one that is harder to guess.', 'iarf-network' ), 400 );
		}
		if ( strlen( $password ) > self::MAX_PASSWORD || strlen( $current ) > self::MAX_PASSWORD ) { return $this->error( 'account_request_invalid', 'Account request is invalid.', 400 ); }
		$new_email = '' !== $email && 0 !== strcasecmp( $email, (string) $user->user_email ) ? $email : '';
		if ( $actor !== $owner ) {
			if ( ! user_can( $actor, 'edit_user', $owner ) ) { return $this->error( 'account_forbidden', 'You cannot change this account.', 403 ); }
			if ( $this->taken( $new_email, $owner ) ) { return $this->taken_error(); }
			return $this->administer( $user, $actor, $new_email, $password );
		}

		if ( '' === $new_email && '' === $password ) {
			if ( $cancel ) { delete_user_meta( $owner, self::PENDING_META ); }
			return $this->result( $owner, false );
		}
		// Proof first, so a borrowed session learns nothing, not even which addresses are taken.
		$proof = IARF_Account_Password_Proof::check( $user, $current );
		if ( $proof instanceof WP_Error ) { return $proof; }
		if ( $cancel ) { delete_user_meta( $owner, self::PENDING_META ); }
		if ( $this->taken( $new_email, $owner ) ) { return $this->taken_error(); }
		// The address goes first: if its confirmation cannot be sent, nothing has changed yet.
		if ( '' !== $new_email ) {
			$requested = $this->request_email_change( $user, $new_email );
			if ( $requested instanceof WP_Error ) { return $requested; }
		}
		if ( '' !== $password ) { $this->change_own_password( $user, $password ); }
		return $this->result( $owner, '' !== $password );
	}

	/**
	 * The link sent to the new address opens the member's own settings, and the member confirms there:
	 * an authenticated request with the REST nonce, so neither a mail scanner nor a page run by
	 * whoever holds the link can confirm it. One use, within a day, and only while no other account
	 * has taken the address.
	 */
	private function confirm_email( WP_User $user, string $token ): array|WP_Error {
		$pending = $this->pending( $user->ID );
		if ( null === $pending || 1 !== preg_match( '/\A[A-Za-z0-9_-]{43}\z/D', $token ) || ! hash_equals( $pending['hash'], hash( 'sha256', $token ) ) ) {
			return $this->error( 'account_email_link_invalid', __( 'That confirmation link has expired or was already used. You can ask for the change again below.', 'iarf-network' ), 400 );
		}
		delete_user_meta( $user->ID, self::PENDING_META );
		if ( $this->taken( $pending['email'], $user->ID ) ) { return $this->error( 'account_email_taken', __( 'That address is now used by another account, so your email address was not changed.', 'iarf-network' ), 409 ); }
		// Reset links sent to the old address stop working with it.
		$updated = wp_update_user( [ 'ID' => $user->ID, 'user_email' => $pending['email'], 'user_activation_key' => '' ] );
		if ( $updated instanceof WP_Error ) { return $this->error( 'account_email_unchanged', __( 'Your email address could not be changed. Please ask for the change again.', 'iarf-network' ), 500 ); }
		$this->move_newsletter_subscriber( $user->ID, $pending['email'] );
		return $this->result( $user->ID, false );
	}

	/** A failed move leaves the subscriber on the old address, where the member can still switch it off. */
	private function move_newsletter_subscriber( int $user_id, string $email ): void {
		if ( class_exists( 'IARF_Registration_Newsletter_Service' ) ) { IARF_Registration_Newsletter_Service::move_member_subscriber( $user_id, $email ); }
	}

	private function administer( WP_User $user, int $actor, string $new_email, string $password ): array|WP_Error {
		if ( '' === $new_email && '' === $password ) { return $this->result( $user->ID, false ); }
		$changes = [ 'ID' => $user->ID ];
		if ( '' !== $new_email ) { $changes['user_email'] = $new_email; }
		if ( '' !== $password ) { $changes['user_pass'] = $password; }
		$changes['user_activation_key'] = '';
		$updated = wp_update_user( $changes );
		if ( $updated instanceof WP_Error ) { return $updated; }
		if ( '' !== $new_email ) {
			$this->move_newsletter_subscriber( $user->ID, $new_email );
			delete_user_meta( $user->ID, self::PENDING_META );
		}
		if ( '' !== $password ) { $this->end_other_access( $user->ID, '' ); }
		if ( function_exists( 'iarf_security_audit_event' ) ) {
			iarf_security_audit_event( 'account_credentials_administered', [ 'actor_id' => $actor, 'target_type' => 'user', 'event_id' => 'user-' . $user->ID, 'setting' => implode( ',', array_keys( array_diff_key( $changes, [ 'ID' => true, 'user_activation_key' => true ] ) ) ), 'result' => 'changed' ] );
		}
		return $this->result( $user->ID, '' !== $password );
	}

	private function request_email_change( WP_User $user, string $email ): true|WP_Error {
		$token = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		update_user_meta( $user->ID, self::PENDING_META, [ 'email' => $email, 'hash' => hash( 'sha256', $token ), 'expires_at' => $this->now() + self::CONFIRMATION_TTL ] );
		$site = strip_tags( (string) get_bloginfo( 'name' ) );
		$name = $this->name( $user );
		$link = home_url( '/network/members/' . rawurlencode( (string) $user->user_nicename ) . '/settings' ) . '?confirm_email=' . rawurlencode( $token );
		$reset_url = $this->reset_url();
		// Both mails are written inside the owner's switch (TR-52b1);
		// the old-address notice follows only once the confirmation
		// has actually been sent.
		$sent = IARF_Mail_Locale::in_locale( (int) $user->ID, static function() use ( $user, $email, $name, $site, $link, $reset_url ) {
			/* translators: 1: member display name, 2: site name, 3: one-time confirmation link. */
			$body = sprintf( __( "Hello %1\$s,\n\nTo use this address for your account on %2\$s, open this link, sign in if asked, and choose Confirm address:\n%3\$s\n\nThe link expires in 24 hours. Until then, your account keeps its current address. If you did not ask for this, ignore this email.\n", 'iarf-network' ), $name, $site, $link );
			if ( ! wp_mail( $email, __( 'Confirm your new email address', 'iarf-network' ), $body ) ) { return false; }
			/* translators: 1: member display name, 2: site name, 3: requested new email address, 4: password reset link. */
			$notice = sprintf( __( "Hello %1\$s,\n\nSomeone asked to change the email address of your account on %2\$s to %3\$s. Nothing changes until that address is confirmed.\n\nIf this wasn't you, reset your password straight away:\n%4\$s\n", 'iarf-network' ), $name, $site, $email, $reset_url );
			wp_mail( (string) $user->user_email, __( 'Email change requested for your account', 'iarf-network' ), $notice );
			return true;
		} );
		if ( ! $sent ) {
			delete_user_meta( $user->ID, self::PENDING_META );
			return $this->error( 'account_email_unsent', __( 'The confirmation email could not be sent. Please try again later.', 'iarf-network' ), 503 );
		}
		return true;
	}

	/** Keeps this browser signed in on the same session, so its REST nonce stays valid, and ends every other session. */
	private function change_own_password( WP_User $user, string $password ): void {
		$token = wp_get_session_token();
		$cookie = wp_parse_auth_cookie( '', 'logged_in' );
		// A remembered session outlasts the lifetime of a session that was not remembered.
		$remember = is_array( $cookie ) && (int) $cookie['expiration'] - $this->now() > (int) apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $user->ID, false );
		wp_set_password( $password, $user->ID );
		$this->end_other_access( $user->ID, $token );
		if ( '' !== $token ) { wp_set_auth_cookie( $user->ID, $remember, is_ssl(), $token ); }
		$name = $this->name( $user );
		$site = strip_tags( (string) get_bloginfo( 'name' ) );
		$reset_url = $this->reset_url();
		IARF_Mail_Locale::in_locale( (int) $user->ID, static function() use ( $user, $name, $site, $reset_url ) {
			/* translators: 1: member display name, 2: site name, 3: password reset link. */
			$notice = sprintf( __( "Hello %1\$s,\n\nThe password for your account on %2\$s was just changed, and every other device was signed out.\n\nIf this wasn't you, reset your password straight away:\n%3\$s\n", 'iarf-network' ), $name, $site, $reset_url );
			wp_mail( (string) $user->user_email, __( 'Your password was changed', 'iarf-network' ), $notice );
		} );
	}

	private function taken( string $email, int $owner ): bool {
		if ( '' === $email ) { return false; }
		$other = email_exists( $email );
		return is_int( $other ) && $other > 0 && $other !== $owner;
	}

	private function taken_error(): WP_Error { return $this->error( 'account_email_taken', __( 'That email address is already used by another account.', 'iarf-network' ), 409 ); }

	/** A new password ends every other session and every application password, which outlive sessions. */
	private function end_other_access( int $owner, string $keep ): void {
		$sessions = WP_Session_Tokens::get_instance( $owner );
		if ( '' !== $keep ) { $sessions->destroy_others( $keep ); } else { $sessions->destroy_all(); }
		if ( class_exists( 'WP_Application_Passwords' ) ) { WP_Application_Passwords::delete_all_application_passwords( $owner ); }
	}

	private function result( int $owner, bool $password_changed ): array {
		$pending = $this->pending( $owner );
		$user = get_userdata( $owner );
		return [ 'success' => true, 'email' => $user ? (string) $user->user_email : '', 'pending_email' => $pending['email'] ?? null, 'password_changed' => $password_changed ];
	}

	/** @return array{email: string, hash: string, expires_at: int}|null */
	private function pending( int $owner ): ?array {
		$pending = get_user_meta( $owner, self::PENDING_META, true );
		if ( ! is_array( $pending ) || ! is_string( $pending['email'] ?? null ) || ! is_string( $pending['hash'] ?? null ) || ! is_int( $pending['expires_at'] ?? null ) ) { return null; }
		return $pending['expires_at'] > $this->now() ? $pending : null;
	}

	private function name( WP_User $user ): string {
		$name = trim( strip_tags( (string) $user->display_name ) );
		return '' === $name ? (string) $user->user_login : $name;
	}

	private function reset_url(): string { return function_exists( 'wp_lostpassword_url' ) ? wp_lostpassword_url() : home_url( '/wp-login.php?action=lostpassword' ); }
	private function now(): int { return null === $this->clock ? time() : ( $this->clock )(); }
	private function error( string $code, string $message, int $status ): WP_Error { return new WP_Error( $code, $message, [ 'status' => $status ] ); }
}
