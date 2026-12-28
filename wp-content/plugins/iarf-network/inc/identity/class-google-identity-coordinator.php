<?php
declare( strict_types = 1 );

require_once dirname( __DIR__ ) . '/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/profiles/class-registration-field-visibility.php';
require_once __DIR__ . '/class-account-password-proof.php';
require_once __DIR__ . '/class-email-challenge.php';

/** Coordinates only authenticated provider state, journaled enrollment and owned completion. */
final class IARF_Google_Identity_Coordinator {
	public const COOKIE = 'network_google_identity';
	private const HOME = '/network/';
	private const ONBOARDING = '/network/google-onboarding/';
	private const SETTINGS = '/network/members/me/settings';
	public function __construct( private object $configuration, private object $transactions, private object $identities, private object $provider, private ?object $module = null, private ?object $completion = null, private $cookie_transport = null, private $clock = null, private ?object $mail_limiter = null, private ?object $issuance_limiter = null ) {}

	public function status(): array|WP_Error {
		$status = $this->configuration->read();
		if ( $status instanceof WP_Error ) { return $status; }
		unset( $status['schema_version'], $status['apply_to_existing'] );
		return $status;
	}

	/** @param string $language The language of the page that started it (`lang`); only a launched one is kept. */
	public function start( string $intent = 'signin', string $language = '', string $destination = '' ): array|WP_Error {
		if ( 'signin' !== $intent ) { return $this->invalid(); }
		$language = $this->launched_language( $language );
		$destination = $this->same_site( $destination );
		if ( get_current_user_id() > 0 && $this->cookie_actor() <= 0 ) { return $this->error( 'google_identity_local_proof_required', 403 ); }
		if ( $this->enabled() instanceof WP_Error ) { return $this->unavailable(); }
		try {
			$existing = $this->resolve();
			if ( is_array( $existing ) && 'authorization' === $existing['payload']['phase'] && 'signin' === $existing['payload']['intent'] && $language === ( $existing['payload']['language'] ?? '' ) && $destination === ( $existing['payload']['destination'] ?? '' ) && $existing['payload']['actor_id'] === $this->cookie_actor() && ( 0 === $existing['payload']['actor_id'] || hash_equals( $existing['payload']['session_hash'], $this->session_hash() ) ) ) {
				$url = $this->provider->authorization_url( $existing['id'], $existing['payload']['nonce'], $existing['payload']['verifier'] );
				return $url instanceof WP_Error ? $this->consume( $existing, $this->login() ) : [ 'redirect_url' => $url ];
			}
			$created = $this->create_browser_state( 'signin', $this->cookie_actor(), $language, $destination );
			if ( $created instanceof WP_Error ) { return $created; }
			$url = $this->provider->authorization_url( $created['id'], $created['payload']['nonce'], $created['payload']['verifier'] );
			return $url instanceof WP_Error ? $this->consume( $created, $this->login() ) : [ 'redirect_url' => $url ];
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function session(): array|WP_Error {
		if ( $this->enabled() instanceof WP_Error ) { return $this->unavailable(); }
		try {
			$resolved = $this->resolve();
			$actor = $this->cookie_actor();
			// A sign-in left open by someone else belongs to nobody here: the signed-in member's own link replaces it.
			$foreign = is_array( $resolved ) && 'authorization' === $resolved['payload']['phase'] && $resolved['payload']['actor_id'] !== $actor;
			if ( $resolved instanceof WP_Error || ( $foreign && $actor > 0 ) ) {
				if ( $actor <= 0 ) { return $resolved; }
				$resolved = $this->create_browser_state( 'link', $actor );
				if ( $resolved instanceof WP_Error ) { return $resolved; }
				$resolved = $this->resolve();
			}
			if ( $resolved instanceof WP_Error ) { return $resolved; }
			$p = $resolved['payload'];
			if ( in_array( $p['phase'], [ 'enrollment', 'submitting', 'email_challenge', 'completion', 'completing' ], true ) && ! $this->same_transaction_actor( $p, $p['owner_id'] ?? null ) ) { return $this->conflict(); }
			$settings = $this->enabled();
			if ( $settings instanceof WP_Error ) { return $settings; }
			$context = null; $schema = null; $answers = [];
			if ( in_array( $p['phase'], [ 'enrollment', 'submitting' ], true ) ) {
				$context = $this->enrollment_context( $settings['required_fields'] );
				if ( $context instanceof WP_Error ) { return $context; }
				$schema = $this->localised_schema( ( new IARF_Registration_Context_Compiler() )->public_schema( $context ), $context['catalogue'] ?? [], (string) ( $p['language'] ?? '' ) );
				$schema = IARF_Registration_Field_Visibility::attach( $schema, $context['catalogue']['fields'], $context['registry']['controls'] ?? [] );
				$answers = $p['submission']['answers'] ?? [];
			} elseif ( in_array( $p['phase'], [ 'completion', 'completing' ], true ) ) {
				$context = $this->completion_service()->read( $p['owner_id'], $settings['required_fields'] );
				if ( $context instanceof WP_Error ) { return $context; }
				$schema = $this->localised_schema( $context['schema'], [ 'fields' => $context['fields'] ?? [] ], (string) ( $p['language'] ?? '' ) ); $answers = $context['answers'];
			}
			$connected = false; $actor = $this->cookie_actor();
			if ( $actor > 0 ) {
				$ready = $this->identities->ensure_schema(); if ( $ready instanceof WP_Error ) { return $ready; }
				$binding = $this->identities->for_user( $actor ); if ( $binding instanceof WP_Error ) { return $binding; }
				$connected = is_array( $binding );
			}
			$identity = isset( $p['identity'] ) ? [ 'email' => $p['identity']['email'], 'display_name' => $p['identity']['display_name'] ] : null;
			return [ 'phase' => $p['phase'], 'connected' => $connected, 'existing_account' => is_int( $p['link_owner'] ?? null ), 'csrf_nonce' => $p['csrf_nonce'], 'identity' => $identity, 'schema' => $schema, 'answers' => (object) $answers, 'context_revision' => 'submitting' === $p['phase'] ? ( $p['submission']['context_revision'] ?? null ) : ( $context['context_revision'] ?? null ), 'catalogue_revision' => $context['catalogue_revision'] ?? $context['catalogue']['catalogue_revision'] ?? null, 'native_signature' => $context['native_signature'] ?? $context['catalogue']['native_signature'] ?? null, 'approval_mode' => $p['approval_mode'] ?? null ];
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function callback( string $state, string $code = '', string $provider_error = '' ): array|WP_Error {
		if ( $this->enabled() instanceof WP_Error ) { return $this->unavailable(); }
		try {
			$r = $this->resolve();
			// A browser that has lost its transaction but is still signed in was connecting from settings: the outcome goes back there.
			if ( $r instanceof WP_Error ) { $this->clear_cookie(); return [ 'redirect_url' => $this->failed( 'no_browser_transaction', $this->cookie_actor() > 0 ? 'link' : 'signin' ) ]; }
			$p = $r['payload'];
			if ( 'authorization' !== $p['phase'] ) { return $this->conflict(); }
			if ( ! hash_equals( $r['id'], $state ) ) { return $this->consume( $r, $this->failed( 'state_mismatch', $p['intent'] ) ); }
			// Cancelling at Google needs no explanation.
			if ( 'access_denied' === $provider_error ) { return $this->consume( $r, 'link' === $p['intent'] ? $this->settings_return( 'cancelled' ) : $this->login() ); }
			if ( '' !== $provider_error || '' === $code ) {
				$reason = '' === $provider_error ? 'no_code' : ( 1 === preg_match( '/\A[a-z_]{1,64}\z/D', $provider_error ) ? $provider_error : 'unknown' );
				return $this->consume( $r, $this->failed( 'provider_' . $reason, $p['intent'] ) );
			}
			if ( 'link' === $p['intent'] && ! $this->same_proved_actor( $p ) ) { return $this->consume( $r, $this->failed( 'actor_changed', 'link' ) ); }
			if ( 'signin' === $p['intent'] && ! $this->same_transaction_actor( $p ) ) { return $this->consume( $r, $this->failed( 'actor_changed', 'signin' ) ); }
			$p['phase'] = 'exchanging';
			$claim = $this->replace( $r, $p, 600 );
			if ( $claim instanceof WP_Error ) { return $claim; }
			$r = $claim;
			$identity = $this->provider->exchange( $code, $p['nonce'], $p['verifier'] );
			if ( $identity instanceof WP_Error ) { return $this->consume( $r, $this->failed( 'exchange', $p['intent'] ) ); }
			unset( $p['nonce'], $p['verifier'] ); $p['identity'] = $identity;
			$ready = $this->identities->ensure_schema(); if ( $ready instanceof WP_Error ) { return $ready; }
			if ( 'link' === $p['intent'] ) {
				if ( ! $this->same_proved_actor( $p ) ) { return $this->consume( $r, $this->failed( 'actor_changed', 'link' ) ); }
				$before = $this->identities->for_user( $p['actor_id'] ); if ( $before instanceof WP_Error ) { return $before; }
				$bound = $this->identities->bind( $p['actor_id'], $identity['issuer'], $identity['subject'], 'local_reauth' );
				if ( $bound instanceof WP_Error ) { return $this->consume( $r, $this->settings_return( $this->link_conflict_outcome( $identity, $p['actor_id'] ) ) ); }
				if ( null === $before ) { $this->notify_linked( $p['actor_id'], $identity['email'] ); }
				return $this->linked_outcome( $r, $p, $p['actor_id'], false );
			}
			$binding = $this->identities->find( $identity['issuer'], $identity['subject'] );
			if ( $binding instanceof WP_Error ) { return $binding; }
			if ( is_array( $binding ) ) {
				if ( $p['actor_id'] > 0 && $p['actor_id'] !== $binding['user_id'] ) { return $this->consume( $r, $this->login( 'link_required' ) ); }
				return $this->linked_outcome( $r, $p, $binding['user_id'], false );
			}
			if ( $this->cookie_actor() > 0 ) { return $this->consume( $r, $this->login( 'link_required' ) ); }
			$existing = email_exists( $identity['email'] );
			if ( is_int( $existing ) && $existing > 0 ) { return $this->existing_account( $r, $p, $existing ); }
			$p['phase'] = $identity['email_authoritative'] ? 'enrollment' : 'email_challenge';
			$p['email_proven'] = (bool) $identity['email_authoritative'];
			if ( $p['email_proven'] ) { $p['server_account'] = $this->new_account( $identity['email'] ); }
			$saved = $this->replace( $r, $p, 3600 );
			return $saved instanceof WP_Error ? $saved : [ 'redirect_url' => $this->onboarding_url( $p ) ];
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function link( string $password, string $rest_nonce, string $csrf_nonce, string $origin = '' ): array|WP_Error {
		$r = $this->mutation( $csrf_nonce, $origin ); if ( $r instanceof WP_Error ) { return $r; }
		$actor = $this->local_proof( $password, $rest_nonce ); if ( $actor instanceof WP_Error ) { return $actor; }
		$p = $r['payload'];
		if ( 'authorization' !== $p['phase'] || ( $p['actor_id'] > 0 && $p['actor_id'] !== $actor ) ) { return $this->conflict(); }
		$p['intent'] = 'link'; $p['actor_id'] = $actor; $p['session_hash'] = $this->session_hash(); $p['reauthenticated_at'] = $this->now();
		$url = $this->provider->authorization_url( $r['id'], $p['nonce'], $p['verifier'] ); if ( $url instanceof WP_Error ) { return $url; }
		$saved = $this->replace( $r, $p, 600 ); return $saved instanceof WP_Error ? $saved : [ 'redirect_url' => $url ];
	}

	public function unlink( string $password, string $rest_nonce, string $csrf_nonce, string $origin = '' ): array|WP_Error {
		$r = $this->mutation( $csrf_nonce, $origin ); if ( $r instanceof WP_Error ) { return $r; }
		$actor = $this->local_proof( $password, $rest_nonce ); if ( $actor instanceof WP_Error ) { return $actor; }
		if ( $r['payload']['actor_id'] !== $actor ) { return $this->conflict(); }
		$ready = $this->identities->ensure_schema(); if ( $ready instanceof WP_Error ) { return $ready; }
		$binding = $this->identities->for_user( $actor ); if ( $binding instanceof WP_Error ) { return $binding; }
		$result = null === $binding ? true : $this->identities->unlink( $actor, $binding['subject'] );
		if ( $result instanceof WP_Error ) { return $result; }
		delete_user_meta( $actor, IARF_Profile_Completion_Service::MARKER );
		if ( '' !== $this->read_meta( $actor, IARF_Profile_Completion_Service::MARKER ) ) { return $this->unavailable(); }
		if ( class_exists( 'IARF_Profile_Completion_Gate', false ) ) { IARF_Profile_Completion_Gate::clear_decision( $actor ); }
		$consumed = $this->consume( $r, $this->path( self::HOME ) ); return $consumed instanceof WP_Error ? $consumed : [ 'success' => true ];
	}

	public function send_email_challenge( string $csrf_nonce, string $origin = '' ): array|WP_Error {
		$r = $this->mutation( $csrf_nonce, $origin ); if ( $r instanceof WP_Error ) { return $r; }
		$p = $r['payload'];
		if ( 'email_challenge' !== $p['phase'] || $p['email_proven'] ) { return $this->conflict(); }
		$owner = $p['link_owner'] ?? null;
		if ( is_int( $owner ) ) {
			$still = $this->still_linkable( $p, $owner ); if ( $still instanceof WP_Error ) { return $still; }
			if ( true !== $still ) { return $this->error( 'google_identity_link_required', 409 ); }
		} elseif ( email_exists( $p['identity']['email'] ) ) { return $this->error( 'google_identity_link_required', 409 ); }
		try {
			$limiter = $this->mail_limiter ?? new IARF_Google_Email_Challenge_Limiter( null, $this->clock );
			$budget = $limiter->acquire( $p['identity']['email'], $this->server_address() );
			if ( $budget instanceof WP_Error ) { return $budget; }
			$token = IARF_Email_Challenge::token();
			$p['challenge'] = IARF_Email_Challenge::record( $token, $this->now() + 600 );
			$saved = $this->replace( $r, $p, 3600 ); if ( $saved instanceof WP_Error ) { return $saved; }
			$url = rest_url( 'iarf/v1/identity/google/verify-email' ) . '?token=' . rawurlencode( $token );
			$site = strip_tags( (string) get_bloginfo( 'name' ) );
			if ( is_int( $owner ) ) {
				$owner_email = get_userdata( $owner )->user_email;
				$sent = IARF_Mail_Locale::in_locale( $owner, static function() use ( $owner_email, $site, $url ) {
					/* translators: 1: site name, 2: one-time confirmation link. */
					$body = sprintf( __( "Someone asked to connect a Google account to your account on %1\$s. If it was you, open this link in the same browser where you started:\n%2\$s\n\nThe link expires in 10 minutes. If you did not ask for this, ignore this email and nothing will change.\n", 'iarf-network' ), $site, $url );
					return wp_mail( $owner_email, __( 'Confirm your Google sign-in', 'iarf-network' ), $body );
				} );
				return $sent ? [ 'success' => true ] : $this->unavailable();
			}
			// No account yet: the page language the sign-up started in
			// was stored with the transaction (TR-52b1), and this first
			// confirmation is written in it.
			$page_locale = IARF_Mail_Locale::account_locale_for_language( is_string( $p['language'] ?? null ) ? $p['language'] : '' ) ?? 'en_US';
			$sent = IARF_Mail_Locale::in_locale_for_locale( $page_locale, static function() use ( $p, $site, $url ) {
				/* translators: 1: site name, 2: one-time confirmation link. */
				$body = sprintf( __( "Please verify that you can receive email at this address to finish creating your account on %1\$s.\n\nOpen this link in the same browser where you started:\n%2\$s\n\nThe link expires in 10 minutes. If you did not request an account, you can ignore this email.\n", 'iarf-network' ), $site, $url );
				return wp_mail( $p['identity']['email'], __( 'Verify your email address', 'iarf-network' ), $body );
			} );
			return $sent ? [ 'success' => true ] : $this->unavailable();
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function verify_email( string $token ): array|WP_Error {
		if ( $this->enabled() instanceof WP_Error ) { return $this->unavailable(); }
		$r = $this->resolve(); if ( $r instanceof WP_Error ) { return $r; }
		$p = $r['payload'];
		// Mail apps and browsers sometimes open a link twice: this browser has already proven the address, so carry on.
		if ( $this->proven_enrollment( $p ) ) { return [ 'redirect_url' => $this->onboarding_url( $p ) ]; }
		if ( 'email_challenge' !== $p['phase'] || ! IARF_Email_Challenge::accepts( $token, $p['challenge'] ?? null, $this->now() ) ) { return $this->invalid(); }
		if ( is_int( $p['link_owner'] ?? null ) ) {
			// Spend the token before binding, so a replayed link cannot bind or notify twice.
			unset( $p['challenge'] ); $spent = $this->replace( $r, $p, 600 ); if ( $spent instanceof WP_Error ) { return $spent; }
			$still = $this->still_linkable( $p, $p['link_owner'] ); if ( $still instanceof WP_Error ) { return $still; }
			if ( true !== $still ) { return $this->consume( $spent, $this->login( $still ) ); }
			return $this->bind_existing( $spent, $spent['payload'], $p['link_owner'], 'email_challenge' );
		}
		if ( email_exists( $p['identity']['email'] ) ) { return $this->consume( $r, $this->login( 'link_required' ) ); }
		unset( $p['challenge'] ); $p['email_proven'] = true; $p['phase'] = 'enrollment'; $p['server_account'] = $this->new_account( $p['identity']['email'] );
		$saved = $this->replace( $r, $p, 3600 );
		if ( $saved instanceof WP_Error ) {
			// The other opening of the same link may have won the write.
			$now = $this->resolve();
			return is_array( $now ) && $this->proven_enrollment( $now['payload'] ) ? [ 'redirect_url' => $this->onboarding_url( $p ) ] : $saved;
		}
		return [ 'redirect_url' => $this->onboarding_url( $p ) ];
	}

	private function proven_enrollment( array $p ): bool {
		return in_array( $p['phase'], [ 'enrollment', 'submitting' ], true ) && true === ( $p['email_proven'] ?? false ) && ! is_int( $p['link_owner'] ?? null );
	}

	public function enroll( array $answers, string $context_revision, string $csrf_nonce, string $origin = '' ): array|WP_Error {
		$r = $this->mutation( $csrf_nonce, $origin ); if ( $r instanceof WP_Error ) { return $r; }
		$p = $r['payload'];
		if ( ! $this->same_transaction_actor( $p ) || $this->cookie_actor() > 0 || ! in_array( $p['phase'], [ 'enrollment', 'submitting' ], true ) || ! ( $p['email_proven'] ?? false ) || ! is_array( $p['server_account'] ?? null ) ) { return $this->conflict(); }
		$ready = $this->identities->ensure_schema(); if ( $ready instanceof WP_Error ) { return $ready; }
		try {
			return $this->identities->with_subject_lock( $p['identity']['issuer'], $p['identity']['subject'], function() use ( $r, $answers, $context_revision, $csrf_nonce, $origin ) {
				$fresh = $this->mutation( $csrf_nonce, $origin );
				if ( $fresh instanceof WP_Error ) { return $fresh; }
				if ( ! $this->same_transaction( $r, $fresh ) || ! $this->same_transaction_actor( $fresh['payload'] ) ) { return $this->conflict(); }
				return $this->enroll_locked( $fresh, $answers, $context_revision );
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	private function enroll_locked( array $r, array $answers, string $context_revision ): array|WP_Error {
		$p = $r['payload']; $settings = $this->enabled(); if ( $settings instanceof WP_Error ) { return $settings; }
		$binding = $this->identities->find( $p['identity']['issuer'], $p['identity']['subject'] );
		if ( $binding instanceof WP_Error ) { return $binding; }
		$owned = $this->owned_enrollment_user( $r, $p, $context_revision );
		if ( is_array( $binding ) && ( ! $owned || $binding['user_id'] !== $owned->ID ) ) { return $this->error( 'google_identity_link_required', 409 ); }
		try {
			$compiler = new IARF_Registration_Context_Compiler();
			$context = $this->enrollment_context( $settings['required_fields'] ); if ( $context instanceof WP_Error ) { return $context; }
			if ( ! hash_equals( $context['context_revision'], $context_revision ) ) { return $this->conflict(); }
			$admitted = $compiler->account_answers( $context, $answers, $p['server_account'] ); if ( $admitted instanceof WP_Error ) { return $admitted; }
			$hash = hash_hmac( 'sha256', json_encode( $this->canonical( [ 'answers' => $answers, 'context_revision' => $context_revision ] ), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ), wp_salt( 'auth' ) );
			if ( 'submitting' === $p['phase'] && ! hash_equals( $p['submission']['hash'], $hash ) ) { return $this->conflict(); }
			if ( 'enrollment' === $p['phase'] ) {
				if ( email_exists( $p['identity']['email'] ) && ! $owned ) { return $this->error( 'google_identity_link_required', 409 ); }
				$p['submission'] = [ 'hash' => $hash, 'answers' => $answers, 'context_revision' => $context_revision, 'required_keys' => $settings['required_fields'] ]; $p['phase'] = 'submitting';
				$saved = $this->replace( $r, $p, 3600 ); if ( $saved instanceof WP_Error ) { return $saved; } $r = $saved;
			}
			$key = $this->registration_key( $r['id'] );
			// The sign-up page language, stored with the transaction at
			// start, becomes the new account's locale before its first
			// confirmation mail is written (TR-52b1).
			$account_locale = IARF_Mail_Locale::account_locale_for_language( is_string( $p['language'] ?? null ) ? $p['language'] : '' );
			$submit = $this->profile_module()->registration()->submit_federated( $p['submission']['answers'], $p['submission']['context_revision'], $key, $p['server_account'], $p['submission']['required_keys'], $account_locale );
			if ( $submit instanceof WP_Error ) {
				if ( in_array( $submit->get_error_code(), [ 'registration_values_invalid', 'registration_request_invalid' ], true ) ) { $p['phase'] = 'enrollment'; unset( $p['submission'] ); $restored = $this->replace( $r, $p, 3600 ); if ( $restored instanceof WP_Error ) { return $restored; } }
				return $submit;
			}
			$user = $this->owned_enrollment_user( $r, $p, $context_revision );
			if ( ! $user ) { return $this->error( 'google_identity_registration_incomplete', 409 ); }
			$bound = $this->identities->bind( $user->ID, $p['identity']['issuer'], $p['identity']['subject'], $p['identity']['email_authoritative'] ? 'google_authoritative' : 'email_challenge' );
			if ( $bound instanceof WP_Error ) { return $bound; }
			return $this->linked_outcome( $r, $p, $user->ID, true );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function complete( array $answers, string $context_revision, string $csrf_nonce, string $origin = '' ): array|WP_Error {
		$r = $this->mutation( $csrf_nonce, $origin ); if ( $r instanceof WP_Error ) { return $r; }
		$p = $r['payload'];
		if ( 'completion' !== $p['phase'] || ! isset( $p['owner_id'] ) || ! $this->same_transaction_actor( $p, $p['owner_id'] ) ) { return $this->conflict(); }
		try {
			$ready = $this->identities->ensure_schema(); if ( $ready instanceof WP_Error ) { return $ready; }
			return $this->identities->with_subject_lock( $p['identity']['issuer'], $p['identity']['subject'], function() use ( $r, $answers, $context_revision, $csrf_nonce, $origin ) {
				$fresh = $this->mutation( $csrf_nonce, $origin ); if ( $fresh instanceof WP_Error ) { return $fresh; }
				$p = $fresh['payload'];
				if ( ! $this->same_transaction( $r, $fresh ) || 'completion' !== $p['phase'] || ! $this->same_transaction_actor( $p, $p['owner_id'] ) ) { return $this->conflict(); }
				$binding = $this->identities->find( $p['identity']['issuer'], $p['identity']['subject'] );
				if ( ! is_array( $binding ) || $binding['user_id'] !== $p['owner_id'] ) { return $this->conflict(); }
				$settings = $this->enabled(); if ( $settings instanceof WP_Error ) { return $settings; }
				$p['phase'] = 'completing'; $claim = $this->replace( $fresh, $p, 3600 );
				if ( $claim instanceof WP_Error ) { return $claim; }
				try {
					if ( ! $this->same_transaction_actor( $p, $p['owner_id'] ) ) { return $this->restore_completion( $claim, $this->conflict() ); }
					$result = $this->completion_service()->complete( $p['owner_id'], $settings['required_fields'], $answers, $context_revision );
					if ( $result instanceof WP_Error ) { return $this->restore_completion( $claim, $result ); }
					$outcome = $this->linked_outcome( $claim, $claim['payload'], $p['owner_id'], true );
					return $outcome instanceof WP_Error ? $this->restore_completion( $claim, $outcome ) : $outcome;
				} catch ( Throwable $error ) { return $this->restore_completion( $claim, $this->unavailable() ); }
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	private function restore_completion( array $claim, WP_Error $error ): WP_Error {
		$p = $claim['payload']; $p['phase'] = 'completion';
		try { $restored = $this->replace( $claim, $p, 3600 ); return $restored instanceof WP_Error ? $this->unavailable() : $error; }
		catch ( Throwable $restore_error ) { return $this->unavailable(); }
	}

	private function linked_outcome( array $r, array $p, int $owner, bool $new_binding ): array|WP_Error {
		if ( ! $this->same_transaction_actor( $p, $owner ) ) { return $this->conflict(); }
		$user = get_userdata( $owner );
		if ( ! $user || ! function_exists( 'iarf_user_approval_status' ) ) { return $this->unavailable(); }
		$status = iarf_user_approval_status( $owner );
		// A connection from settings reports back there; a member who is not approved any more cannot connect.
		$connecting = 'link' === $p['intent'];
		if ( ! in_array( $this->read_meta( $owner, 'iarf_registration_incomplete' ), [ '', '0' ], true ) ) { return $this->consume( $r, $connecting ? $this->settings_return( 'failed' ) : $this->login( 'incomplete' ) ); }
		if ( 'approved' !== $status ) { return $this->consume( $r, $connecting ? $this->settings_return( 'failed' ) : $this->login( in_array( $status, [ 'rejected', 'suspended' ], true ) ? $status : 'pending' ) ); }
		$settings = $this->enabled(); if ( $settings instanceof WP_Error ) { return $settings; }
		$flagged = '' !== $this->read_meta( $owner, IARF_Profile_Completion_Service::MARKER );
		if ( $new_binding || $settings['apply_to_existing'] || $flagged ) {
			$context = $this->completion_service()->read( $owner, $settings['required_fields'] ); if ( $context instanceof WP_Error ) { return $context; }
			if ( [] !== $context['missing'] ) {
				update_user_meta( $owner, IARF_Profile_Completion_Service::MARKER, '1' );
				if ( '1' !== $this->read_meta( $owner, IARF_Profile_Completion_Service::MARKER ) ) { return $this->unavailable(); }
				$p['phase'] = 'completion'; $p['owner_id'] = $owner; unset( $p['server_account'], $p['submission'] );
				$saved = $this->replace( $r, $p, 3600 ); return $saved instanceof WP_Error ? $saved : [ 'redirect_url' => $this->onboarding_url( $p ), 'outcome' => 'completion_required' ];
			}
			if ( $flagged ) { delete_user_meta( $owner, IARF_Profile_Completion_Service::MARKER ); if ( '' !== $this->read_meta( $owner, IARF_Profile_Completion_Service::MARKER ) ) { return $this->unavailable(); } }
		}
		if ( ! $this->same_transaction_actor( $p, $owner ) ) { return $this->conflict(); }
		// Consume first: no replay can grant a second session or repeat a provider exchange.
		$result = $this->consume( $r, $connecting ? $this->settings_return( 'connected' ) : $this->wanted_or_home( $p ) ); if ( $result instanceof WP_Error ) { return $result; }
		// A sign-in is remembered, as the password form remembers it when asked; a connection keeps the session the member already has.
		wp_set_current_user( $owner );
		if ( ! $connecting ) { wp_set_auth_cookie( $owner, true, $this->secure_cookie() ); }
		return $result + [ 'success' => true, 'outcome' => $connecting ? 'connected' : 'signed_in' ];
	}

	/** An unconnected member's verified Google email links once the email is proven: by Google's authority, else by a one-time link to the account's address. */
	private function existing_account( array $r, array $p, int $owner ): array|WP_Error {
		$refusal = $this->link_refusal( $owner ); if ( $refusal instanceof WP_Error ) { return $refusal; }
		if ( null !== $refusal ) { return $this->consume( $r, $this->login( $refusal ) ); }
		if ( true === $p['identity']['email_authoritative'] ) { return $this->bind_existing( $r, $p, $owner, 'google_authoritative' ); }
		$p['phase'] = 'email_challenge'; $p['email_proven'] = false; $p['link_owner'] = $owner;
		$saved = $this->replace( $r, $p, 3600 );
		return $saved instanceof WP_Error ? $saved : [ 'redirect_url' => $this->onboarding_url( $p ) ];
	}

	/** Why an account must not take an automatic Google link, or null when it may. Staff and administrators always link from settings after a password check. */
	private function link_refusal( int $owner ): string|null|WP_Error {
		$user = get_userdata( $owner );
		if ( ! $user || 0 !== (int) ( $user->user_status ?? 0 ) || ! function_exists( 'iarf_user_is_site_administrator' ) || ! function_exists( 'iarf_user_approval_status' ) ) { return 'link_required'; }
		if ( iarf_user_is_site_administrator( $owner ) ) { return 'link_required'; }
		foreach ( [ 'edit_users', 'promote_users', 'list_users', 'edit_others_posts', 'unfiltered_html' ] as $capability ) {
			if ( user_can( $owner, $capability ) ) { return 'link_required'; }
		}
		$binding = $this->identities->for_user( $owner ); if ( $binding instanceof WP_Error ) { return $binding; }
		if ( is_array( $binding ) ) { return 'linked_elsewhere'; }
		if ( ! in_array( $this->read_meta( $owner, 'iarf_registration_incomplete' ), [ '', '0' ], true ) ) { return 'incomplete'; }
		$status = iarf_user_approval_status( $owner );
		if ( 'suspended' === $status ) { return 'suspended'; }
		return in_array( $status, [ 'approved', 'pending' ], true ) ? null : 'rejected';
	}

	/** Re-checked after the email round trip: the address may have moved or the account changed meanwhile. */
	private function still_linkable( array $p, int $owner ): true|string|WP_Error {
		$current = email_exists( $p['identity']['email'] );
		if ( ! is_int( $current ) || $current !== $owner ) { return 'link_required'; }
		$refusal = $this->link_refusal( $owner );
		return null === $refusal ? true : $refusal;
	}

	/**
	 * The proven address takes the account the way a password reset would: the password and every
	 * other session end, so whoever set an address they do not own keeps no second way in.
	 */
	private function bind_existing( array $r, array $p, int $owner, string $authority ): array|WP_Error {
		if ( ! $this->same_transaction_actor( $p ) ) { return $this->consume( $r, $this->login( 'link_required' ) ); }
		$bound = $this->identities->bind( $owner, $p['identity']['issuer'], $p['identity']['subject'], $authority );
		if ( $bound instanceof WP_Error ) { return $bound; }
		// Every step that can fail runs before the password changes, so a link that fails keeps the password and the sessions.
		$had_marker = '' !== $this->read_meta( $owner, IARF_Profile_Completion_Service::MARKER );
		$flagged = $this->flag_missing_details( $owner );
		if ( $flagged instanceof WP_Error ) { $this->undo_binding( $owner, $p['identity']['subject'], $had_marker ); return $flagged; }
		try {
			WP_Session_Tokens::get_instance( $owner )->destroy_all();
			if ( class_exists( 'WP_Application_Passwords' ) ) { WP_Application_Passwords::delete_all_application_passwords( $owner ); }
			wp_set_password( wp_generate_password( 64, true, true ), $owner );
		} catch ( Throwable $error ) {
			$this->undo_binding( $owner, $p['identity']['subject'], $had_marker );
			return $this->unavailable();
		}
		// The password has been replaced: the notice goes out before anything else that could still fail.
		$this->notify_linked( $owner, $p['identity']['email'], true );
		return $this->linked_outcome( $r, $p, $owner, true );
	}

	/** Undoes a link that could not be finished; a required-details flag that this link set is removed with it. */
	private function undo_binding( int $owner, string $subject, bool $had_marker ): void {
		$this->identities->unlink( $owner, $subject );
		if ( ! $had_marker ) { delete_user_meta( $owner, IARF_Profile_Completion_Service::MARKER ); }
	}

	/**
	 * A pending member cannot be read for completion until approval, so details that are required are flagged without a read;
	 * the first session after approval then collects them. An approved member is checked as before.
	 */
	private function flag_missing_details( int $owner ): true|WP_Error {
		$settings = $this->enabled(); if ( $settings instanceof WP_Error ) { return $settings; }
		if ( [] === $settings['required_fields'] ) { return true; }
		if ( 'approved' === iarf_user_approval_status( $owner ) ) {
			$context = $this->completion_service()->read( $owner, $settings['required_fields'] ); if ( $context instanceof WP_Error ) { return $context; }
			if ( [] === $context['missing'] ) { return true; }
		}
		update_user_meta( $owner, IARF_Profile_Completion_Service::MARKER, '1' );
		return '1' === $this->read_meta( $owner, IARF_Profile_Completion_Service::MARKER ) ? true : $this->unavailable();
	}

	/** Every new Google connection is reported to the account's own address; delivery never blocks sign-in. */
	private function notify_linked( int $owner, string $google_email, bool $secured = false ): void {
		try {
			$user = get_userdata( $owner );
			if ( ! $user || ! is_email( $user->user_email ) ) { return; }
			$site = strip_tags( (string) get_bloginfo( 'name' ) );
			$name = trim( strip_tags( (string) ( $user->display_name ?? '' ) ) ); if ( '' === $name ) { $name = (string) $user->user_login; }
			$reset = function_exists( 'wp_lostpassword_url' ) ? wp_lostpassword_url() : home_url( '/wp-login.php?action=lostpassword' );
			$email = (string) $user->user_email;
			// Written inside the send, under the account owner's locale.
			IARF_Mail_Locale::in_locale( $owner, static function() use ( $email, $secured, $name, $site, $google_email, $reset ) {
				if ( $secured ) {
					/* translators: 1: member display name, 2: site name, 3: Google account email address, 4: password reset link. */
					$body = sprintf( __( "Hello %1\$s,\n\nYou signed in to %2\$s with Google, so your account is now connected to the Google account %3\$s.\n\nTo keep the account yours alone, we signed out every other device and replaced your previous password. You can keep signing in with Google, or set a new password at any time:\n%4\$s\n\nIf this wasn't you, secure your Google account first, then set a new password with the link above.\n", 'iarf-network' ), $name, $site, $google_email, $reset );
				} else {
					/* translators: 1: member display name, 2: site name, 3: Google account email address, 4: password reset link. */
					$body = sprintf( __( "Hello %1\$s,\n\nGoogle sign-in is now connected to your account on %2\$s. You can sign in with the Google account %3\$s as well as with your password.\n\nIf you did not do this, reset your password straight away:\n%4\$s\n\nThen disconnect Google in your account settings.\n", 'iarf-network' ), $name, $site, $google_email, $reset );
				}
				wp_mail( $email, __( 'Google sign-in connected to your account', 'iarf-network' ), $body );
			} );
		} catch ( Throwable $error ) { return; }
	}

	private function create_browser_state( string $intent, int $actor, string $language = '', string $destination = '' ): array|WP_Error {
		$limiter = $this->issuance_limiter ?? new IARF_Google_Identity_Issuance_Limiter( null, $this->clock );
		$budget = $limiter->acquire( $this->server_address() );
		if ( $budget instanceof WP_Error ) { return $budget; }
		$old = $this->resolve(); if ( is_array( $old ) ) { $deleted = $this->transactions->delete( $old['id'], $old['secret'], $old['payload']['revision'] ); if ( $deleted instanceof WP_Error ) { return $deleted; } }
		$secret = IARF_Google_Identity_Transaction_Store::random();
		$p = [ 'phase' => 'authorization', 'browser_secret_hash' => hash( 'sha256', $secret ), 'csrf_nonce' => IARF_Google_Identity_Transaction_Store::random(), 'nonce' => IARF_Google_Identity_Transaction_Store::random(), 'verifier' => IARF_Google_Identity_Transaction_Store::random(), 'intent' => $intent, 'actor_id' => $actor, 'session_hash' => $actor > 0 ? $this->session_hash() : '', 'reauthenticated_at' => 0 ];
		// The page's language rides with the transaction, so the form after Google reads in it whatever page carries the read.
		if ( '' !== $language ) { $p['language'] = $language; }
		// The page the member wanted rides with the transaction; it never goes to Google, and only the sign-in reads it back.
		if ( '' !== $destination ) { $p['destination'] = $destination; }
		$created = $this->transactions->create( $p, 600 ); if ( $created instanceof WP_Error ) { return $created; }
		if ( ! $this->cookie_write( $created['id'] . '.' . $secret, $this->now() + 3600 ) ) { $this->transactions->delete( $created['id'], $secret, $created['revision'] ); return $this->unavailable(); }
		$p['revision'] = $created['revision']; return [ 'id' => $created['id'], 'secret' => $secret, 'payload' => $p ];
	}
	private function resolve(): array|WP_Error {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The exact base64url token grammar is checked below; do not transform a malformed credential into a valid one.
		$cookie = null === $this->cookie_transport ? ( is_string( $_COOKIE[ self::COOKIE ] ?? null ) ? wp_unslash( $_COOKIE[ self::COOKIE ] ) : '' ) : ( $this->cookie_transport )( 'read', null, 0 );
		if ( ! is_string( $cookie ) || 1 !== preg_match( '/\A([A-Za-z0-9_-]{43})\.([A-Za-z0-9_-]{43})\z/D', $cookie, $parts ) ) { return $this->invalid(); }
		$payload = $this->transactions->read( $parts[1], $parts[2] );
		return $payload instanceof WP_Error ? $payload : [ 'id' => $parts[1], 'secret' => $parts[2], 'payload' => $payload ];
	}
	/** The client address the budgets count (iarf_client_address()), or '' when it is not an IP address. */
	private function server_address(): string {
		$address = filter_var( iarf_client_address(), FILTER_VALIDATE_IP );
		return is_string( $address ) ? $address : '';
	}
	private function replace( array $r, array $p, int $ttl ): array|WP_Error {
		$result = $this->transactions->replace( $r['id'], $r['secret'], $r['payload']['revision'], $p, $ttl );
		if ( $result instanceof WP_Error ) { return $result; }
		$p['revision'] = $result['revision']; $r['payload'] = $p; return $r;
	}
	private function consume( array $r, string $path ): array|WP_Error {
		$deleted = $this->transactions->delete( $r['id'], $r['secret'], $r['payload']['revision'] );
		if ( $deleted instanceof WP_Error ) { return $deleted; }
		$this->clear_cookie(); return [ 'redirect_url' => $path ];
	}
	private function mutation( string $nonce, string $origin ): array|WP_Error {
		$config = $this->enabled(); if ( $config instanceof WP_Error ) { return $config; }
		$parts = parse_url( $config['callback_url'] );
		$expected = $parts['scheme'] . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) && $parts['port'] !== ( 'https' === $parts['scheme'] ? 443 : 80 ) ? ':' . $parts['port'] : '' );
		if ( '' !== $origin && $origin !== $expected ) { return $this->error( 'google_identity_origin_invalid', 403 ); }
		$r = $this->resolve(); if ( $r instanceof WP_Error ) { return $r; }
		return '' !== $nonce && hash_equals( $r['payload']['csrf_nonce'], $nonce ) ? $r : $this->error( 'google_identity_nonce_invalid', 403 );
	}
	/**
	 * The member the browser's sign-in cookie proves, or 0. The cookie counts as IARF_Session_Cookie_Rule says, as it does for media:
	 * another site's script or frame, and a pending or suspended account, are visitors here, so they read `session` as a visitor does
	 * and it creates no link transaction for them. The return from Google is a top-level navigation and keeps the member.
	 */
	private function cookie_actor(): int {
		$actor = IARF_Session_Cookie_Rule::member_id();
		$current = get_current_user_id();
		return $actor > 0 && '' !== wp_get_session_token() && ( 0 === $current || $current === $actor ) ? $actor : 0;
	}
	private function local_proof( string $password, string $rest_nonce ): int|WP_Error {
		$actor = $this->cookie_actor();
		if ( $actor <= 0 || '' === $password || strlen( $password ) > 4096 || ! wp_verify_nonce( $rest_nonce, 'wp_rest' ) ) { return $this->error( 'google_identity_local_proof_required', 403 ); }
		$user = get_userdata( $actor );
		if ( ! $user || ! is_email( $user->user_email ) || '' === $user->user_pass ) { return $this->error( 'google_identity_local_proof_required', 403 ); }
		// The same counter as the account's own password changes, so the routes cannot be tried one after another.
		$proof = IARF_Account_Password_Proof::check( $user, $password );
		if ( is_wp_error( $proof ) ) {
			return 'account_proof_rate_limited' === $proof->get_error_code() ? $this->error( 'account_proof_rate_limited', 429 ) : $this->error( 'google_identity_local_proof_required', 403 );
		}
		return $actor;
	}
	private function same_transaction( array $before, array $fresh ): bool {
		return hash_equals( $before['id'], $fresh['id'] ) && hash_equals( $before['secret'], $fresh['secret'] ) && hash_equals( $before['payload']['revision'], $fresh['payload']['revision'] ) && $before['payload']['phase'] === $fresh['payload']['phase'];
	}
	private function same_transaction_actor( array $p, ?int $owner = null ): bool {
		$actor = $this->cookie_actor();
		if ( get_current_user_id() > 0 && 0 === $actor ) { return false; }
		if ( ! is_int( $p['actor_id'] ?? null ) || $actor !== $p['actor_id'] ) { return false; }
		return 0 === $actor || ( ( null === $owner || $actor === $owner ) && is_string( $p['session_hash'] ?? null ) && hash_equals( $p['session_hash'], $this->session_hash() ) );
	}
	private function owned_enrollment_user( array $r, array $p, string $revision ): object|false {
		$user = get_user_by( 'login', $p['server_account']['username'] );
		$attempt = hash_hmac( 'sha256', 'registration|' . $this->registration_key( $r['id'] ), wp_salt( 'auth' ) );
		return $user && $user->user_login === $p['server_account']['username'] && $user->user_email === $p['identity']['email'] && $p['server_account']['email'] === $p['identity']['email'] && $this->read_meta( $user->ID, 'iarf_registration_attempt' ) === $attempt && $this->read_meta( $user->ID, 'iarf_registration_schema_revision' ) === $revision && '0' === $this->read_meta( $user->ID, 'iarf_registration_incomplete' ) ? $user : false;
	}
	private function same_proved_actor( array $p ): bool { return $p['actor_id'] > 0 && $this->cookie_actor() === $p['actor_id'] && $p['reauthenticated_at'] > 0 && $p['reauthenticated_at'] <= $this->now() && $p['reauthenticated_at'] + 600 > $this->now() && hash_equals( $p['session_hash'], $this->session_hash() ); }
	private function session_hash(): string { return hash_hmac( 'sha256', 'google/session|' . wp_get_session_token(), wp_salt( 'auth' ) ); }
	private function registration_key( string $id ): string { return 'google:' . hash_hmac( 'sha256', 'google/registration|' . $id, wp_salt( 'auth' ) ); }
	private function new_account( string $email ): array { return [ 'username' => 'google_' . bin2hex( random_bytes( 12 ) ), 'email' => $email, 'password' => bin2hex( random_bytes( 32 ) ) ]; }
	private function enrollment_context( array $required ): array|WP_Error { $local = $this->profile_module()->forms()->read_submission_context(); return $local instanceof WP_Error ? $local : ( new IARF_Registration_Context_Compiler() )->compile( $local, $required ); }
	/**
	 * The form's text in the reader's language, after the revision hash; ids, values and revisions stay as compiled.
	 *
	 * The language the sign-up started in (kept in the transaction) wins over the request's, which for a guest is English.
	 */
	private function localised_schema( mixed $schema, mixed $catalogue, string $language = '' ): mixed {
		if ( ! is_array( $schema ) || ! is_array( $catalogue ) || ! class_exists( 'IARF_Profile_Label_Localiser' ) ) { return $schema; }
		$localiser = '' !== $language ? IARF_Profile_Label_Localiser::for_language( $language ) : IARF_Profile_Label_Localiser::for_request();
		return $localiser->registration_schema( $schema, $catalogue );
	}
	/** The primary code of a launched content language, or '' (English, unlaunched, malformed or no localiser). */
	private function launched_language( string $language ): string {
		return '' !== $language && class_exists( 'IARF_Profile_Label_Localiser' ) ? IARF_Profile_Label_Localiser::for_language( substr( $language, 0, 35 ) )->language() : '';
	}
	/** The onboarding page, under the language prefix when the sign-up started in a launched language. */
	private function onboarding_url( array $p ): string {
		$language = $this->launched_language( is_string( $p['language'] ?? null ) ? $p['language'] : '' );
		return '' === $language ? $this->path( self::ONBOARDING ) : $this->path( '/' . $language . self::ONBOARDING );
	}
	private function profile_module(): object { return $this->module ??= new IARF_Profile_Manager_Module(); }
	private function completion_service(): object { if ( null === $this->completion ) { $adapter = new IARF_BuddyPress_Field_Adapter(); $this->completion = new IARF_Profile_Completion_Service( $this->profile_module()->catalogue(), $adapter, new IARF_Profile_Value_Validator( $adapter ), $this->profile_module()->values() ); } return $this->completion; }
	/** @phpstan-impure Configuration is freshly read on each domain operation. */
	private function enabled(): array|WP_Error { $config = $this->configuration->read(); return $config instanceof WP_Error || ! $config['enabled'] ? $this->unavailable() : $config; }
	/** @phpstan-impure Native metadata changes during guarded writes. */
	private function read_meta( int $owner, string $key ): mixed { return get_user_meta( $owner, $key, true ); }
	private function path( string $path ): string { return home_url( $path ); }
	private function login( string $outcome = '' ): string { return IARF_Identity_Presentation::login_url( $outcome ); }
	/** The sign-in page says the attempt failed (the settings page, for a connection); the PHP log keeps a fixed reason code, never request data. */
	private function failed( string $reason, string $intent = 'signin' ): string {
		error_log( 'iarf-network: Google sign-in failed: ' . $reason ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed reason codes only.
		return 'link' === $intent ? $this->settings_return( 'failed' ) : $this->login( 'failed' );
	}
	/** The member's account settings, carrying the outcome of a connection for the page to show once. */
	private function settings_return( string $outcome ): string { return $this->path( self::SETTINGS ) . '?google_connection=' . $outcome; }
	/** A destination on this site, or '' when WordPress would not send a visitor there. */
	private function same_site( string $location ): string { return wp_validate_redirect( $location, '' ); }
	/** Where a sign-in goes: the page the member asked for on this site, otherwise the home page. */
	private function wanted_or_home( array $p ): string { $wanted = $this->same_site( is_string( $p['destination'] ?? null ) ? $p['destination'] : '' ); return '' !== $wanted ? $wanted : $this->path( self::HOME ); }
	/** A Google account held by another member is reported as such; any other refusal to connect is a plain failure. */
	private function link_conflict_outcome( array $identity, int $actor ): string {
		$holder = $this->identities->find( $identity['issuer'], $identity['subject'] );
		return is_array( $holder ) && $holder['user_id'] !== $actor ? 'used_elsewhere' : 'failed';
	}
	private function now(): int { return null === $this->clock ? time() : ( $this->clock )(); }
	private function clear_cookie(): void { $this->cookie_write( '', $this->now() - 3600 ); }
	private function secure_cookie(): bool { return is_ssl() || 'https' === parse_url( home_url( '/' ), PHP_URL_SCHEME ); }
	private function cookie_write( string $value, int $expires ): bool { if ( null !== $this->cookie_transport ) { return (bool) ( $this->cookie_transport )( 'write', $value, $expires ); } if ( headers_sent() ) { return false; } $written = setcookie( self::COOKIE, $value, [ 'expires' => $expires, 'path' => '/', 'secure' => $this->secure_cookie(), 'httponly' => true, 'samesite' => 'Lax' ] ); if ( $written ) { $_COOKIE[ self::COOKIE ] = $value; } return $written; }
	private function canonical( array $value ): array { if ( ! array_is_list( $value ) ) { ksort( $value, SORT_STRING ); } foreach ( $value as $key => $child ) { if ( is_array( $child ) ) { $value[ $key ] = $this->canonical( $child ); } } return $value; }
	private function invalid(): WP_Error { return $this->error( 'google_identity_transaction_invalid', 401 ); }
	private function conflict(): WP_Error { return $this->error( 'google_identity_conflict', 409 ); }
	private function unavailable(): WP_Error { return $this->error( 'google_identity_unavailable', 503 ); }
	private function error( string $code, int $status ): WP_Error { return new WP_Error( $code, 'Identity request could not be completed.', [ 'status' => $status ] ); }
}
