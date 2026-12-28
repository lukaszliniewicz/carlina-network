<?php

declare(strict_types=1);

// What an existing installation gets from a sign-up: the answer, the mails and the journal states.
// The setting for e-mail proof is never stored on such a site, so these expectations hold for it
// while the sign-up lock and the proof of address change underneath.

if ( ! function_exists( 'iarf_send_pending_email' ) ) {
	function iarf_send_pending_email( $user_id ): bool {
		$GLOBALS['existing_site_signup_mails'][] = [ 'pending', (int) $user_id ];
		return true;
	}
}

if ( ! function_exists( 'iarf_send_registration_admin_email' ) ) {
	function iarf_send_registration_admin_email( $user_id ): bool {
		$GLOBALS['existing_site_signup_mails'][] = [ 'admin', (int) $user_id ];
		return true;
	}
}

require_once __DIR__ . '/registration_service_choice_values_test.php';

function existing_site_signup_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$GLOBALS['registration_service_transients'] = [];
$GLOBALS['existing_site_signup_mails']      = [];
$_SERVER['REMOTE_ADDR'] = '198.51.100.60';
unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

$salt   = str_repeat( 'registration-service-test-salt-', 2 );
$key    = 'existing-site-key-123456';
$profiles = [
	'profile.country' => "O'Brien",
	'profile.name'    => 'Canonical Member',
	'profile.path'    => 'C:\\Users\\Member',
];
$context  = registration_service_choice_context( [ (object) [ 'name' => "O\\'Brien" ] ] );
$revision = $context['schema']['revision'];

/** @return array{0:array|WP_Error,1:IARF_Registration_Attempt_Store} */
$submit = static function ( IARF_Registration_Attempt_Store $attempts, IARF_Registration_Native_Adapter $native, string $submitted_key, array $account, ?string $locale ) use ( $context, $profiles, $revision ): array {
	$service = new IARF_Registration_Service(
		new IARF_Registration_Form_Service( $context ),
		new IARF_Registration_Answer_Validator(),
		new IARF_Profile_Value_Validator(),
		new IARF_BuddyPress_Field_Adapter(),
		$native,
		$attempts
	);
	$input = [ 'account' => $account, 'consents' => [ 'newsletter' => false ], 'controls' => [], 'profiles' => $profiles ];
	return [ $service->submit( $input, $revision, $submitted_key, $locale ), $attempts ];
};

$account = [ 'username' => 'choice_member', 'email' => 'choice-member@example.test', 'password' => 'Synthetic-password-12!' ];
$native  = new IARF_Registration_Native_Adapter();
$attempts = new IARF_Registration_Attempt_Store();

// A first sign-up on an existing site: the answer, the two staff-facing mails and the journal's states.
[ $first ] = $submit( $attempts, $native, $key, $account, 'pl_PL' );
existing_site_signup_assert(
	[ 'success' => true, 'message' => 'Account created successfully!', 'approval_mode' => 'manual', 'email_sent' => true ] === $first,
	'An existing site answers a sign-up with the same success array, including the sent flag.'
);
existing_site_signup_assert(
	[ [ 'pending', 81 ], [ 'admin', 81 ] ] === $GLOBALS['existing_site_signup_mails'],
	'An existing site sends the registration-received mail, then the administrator notice, once each.'
);
existing_site_signup_assert(
	[ 'signup_intent', 'signup_created', 'activation_intent', 'activated', 'profiles_saved', 'completed' ] === $attempts->checkpoints
		&& 'completed' === ( $attempts->record['state'] ?? null ) && 1 === $attempts->claim_calls,
	'An existing site moves one journal row through the same states, in the same order.'
);
existing_site_signup_assert( 1 === count( $native->signup_calls ) && [ 'Canonical Member' ] === $native->activations, 'An existing site creates one signup and activates it with the same display name.' );
existing_site_signup_assert(
	hash_hmac( 'sha256', 'registration|' . $key, $salt ) === ( $attempts->record['key_hash'] ?? null ),
	'The journal key is the same keyed hash of the submitted key.'
);
$meta = $GLOBALS['registration_service_choice_user_meta'][81] ?? [];
existing_site_signup_assert(
	'pl_PL' === ( $meta['locale'] ?? null ) && '0' === ( $meta['iarf_registration_incomplete'] ?? null )
		&& 'sent' === ( $meta['iarf_registration_pending_notice'] ?? null ) && 'sent' === ( $meta['iarf_registration_admin_notice'] ?? null ),
	'An existing site stores the sign-up language and the two notice outcomes, and clears the incomplete flag.'
);

// A replay of the completed sign-up while the account is still pending: the same answer and the mails again.
$GLOBALS['registration_service_choice_user_meta'][81]['iarf_approval_status'] = 'pending';
[ $replay ] = $submit( $attempts, $native, $key, $account, 'pl_PL' );
existing_site_signup_assert( $first === $replay, 'A completed replay returns the same answer as the first sign-up.' );
existing_site_signup_assert(
	[ [ 'pending', 81 ], [ 'admin', 81 ], [ 'pending', 81 ], [ 'admin', 81 ] ] === $GLOBALS['existing_site_signup_mails'],
	'A completed replay on a pending account sends the two mails again, as it does today.'
);
existing_site_signup_assert( 1 === $attempts->claim_calls && 1 === count( $native->signup_calls ), 'A replay creates no second journal row or signup.' );

// The same key with a different user name is a changed request, and sends nothing.
[ $changed ] = $submit( $attempts, $native, $key, [ 'username' => 'other_member' ] + $account, 'pl_PL' );
existing_site_signup_assert(
	is_wp_error( $changed ) && 'registration_attempt_conflict' === $changed->get_error_code() && 409 === ( $changed->get_error_data()['status'] ?? null )
		&& 'This registration request has changed. Reload the form before trying again.' === $changed->get_error_message(),
	'A different request under a used key is refused with the conflict answer.'
);
existing_site_signup_assert( 4 === count( $GLOBALS['existing_site_signup_mails'] ), 'A refused request sends no mail.' );

// A taken user name or address: the same refusal as today, before any journal row exists.
$GLOBALS['registration_service_account_taken'] = true;
$taken_attempts = new IARF_Registration_Attempt_Store();
[ $taken ] = $submit( $taken_attempts, new IARF_Registration_Native_Adapter(), 'existing-site-taken-key-123456', $account, null );
$GLOBALS['registration_service_account_taken'] = false;
existing_site_signup_assert(
	is_wp_error( $taken ) && 'registration_account_unavailable' === $taken->get_error_code() && 400 === ( $taken->get_error_data()['status'] ?? null )
		&& 'This username or email is already in use. Sign in instead, or use another username or email address.' === $taken->get_error_message(),
	'A taken user name or address is refused with the same code and sentence.'
);
existing_site_signup_assert( 0 === $taken_attempts->claim_calls && [] === $taken_attempts->checkpoints, 'A taken user name or address leaves no journal row.' );
existing_site_signup_assert( 4 === count( $GLOBALS['existing_site_signup_mails'] ), 'A taken user name or address sends no mail.' );

echo "registration_existing_site_signup_test: PASS\n";
