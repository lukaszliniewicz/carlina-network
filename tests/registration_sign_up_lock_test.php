<?php

declare(strict_types=1);

// A sign-up takes its attempt lock, then the user name and address it creates, answers a name or address another
// sign-up holds with the busy answer, and sends the registration mail once every lock is released.

if ( ! function_exists( 'iarf_send_pending_email' ) ) {
	function iarf_send_pending_email( $user_id ): bool {
		$GLOBALS['sign_up_lock_mails'][] = [ 'pending', (int) $user_id, $GLOBALS['sign_up_lock_store']->released ];
		return true;
	}
}

if ( ! function_exists( 'iarf_send_registration_admin_email' ) ) {
	function iarf_send_registration_admin_email( $user_id ): bool {
		$GLOBALS['sign_up_lock_mails'][] = [ 'admin', (int) $user_id, $GLOBALS['sign_up_lock_store']->released ];
		return true;
	}
}

require_once __DIR__ . '/registration_service_choice_values_test.php';

function sign_up_lock_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Runs one sign-up through the real service over the shared stand-ins, and remembers which journal it used. */
function sign_up_lock_submit(
	array $context,
	array $account,
	string $key,
	IARF_Registration_Attempt_Store $attempts,
	IARF_Registration_Native_Adapter $native,
	IARF_Registration_Answer_Validator $answers
): array|WP_Error {
	$GLOBALS['sign_up_lock_store'] = $attempts;
	$service = new IARF_Registration_Service(
		new IARF_Registration_Form_Service( $context ),
		$answers,
		new IARF_Profile_Value_Validator(),
		new IARF_BuddyPress_Field_Adapter(),
		$native,
		$attempts
	);
	$input = [
		'account' => $account,
		'consents' => [ 'newsletter' => false ],
		'controls' => [],
		'profiles' => [
			'profile.country' => "O'Brien",
			'profile.name' => 'Canonical Member',
			'profile.path' => 'C:\\Users\\Member',
		],
	];
	return $service->submit( $input, $context['schema']['revision'], $key );
}

$GLOBALS['registration_service_transients'] = [];
$GLOBALS['sign_up_lock_mails'] = [];
$_SERVER['REMOTE_ADDR'] = '198.51.100.70';
unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

$context = registration_service_choice_context( [ (object) [ 'name' => "O\\'Brien" ] ] );
$account = [ 'username' => 'choice_member', 'email' => 'choice-member@example.test', 'password' => 'Synthetic-password-12!' ];
$salt = str_repeat( 'registration-service-test-salt-', 2 );

// A name or address that another sign-up holds is answered as busy, and nothing is created or journaled.
$busy_attempts = new IARF_Registration_Attempt_Store();
$busy_attempts->identity_result = new WP_Error( 'registration_busy', 'Another registration is being processed. Please try again.', [ 'status' => 409 ] );
$busy_native = new IARF_Registration_Native_Adapter();
$busy = sign_up_lock_submit( $context, $account, 'busy-key-123456789', $busy_attempts, $busy_native, new IARF_Registration_Answer_Validator() );
sign_up_lock_assert(
	is_wp_error( $busy ) && 'registration_busy' === $busy->get_error_code() && 409 === ( $busy->get_error_data()['status'] ?? null ),
	'A name or address another sign-up holds is answered with the busy answer.'
);
sign_up_lock_assert( [] === $busy_native->signup_calls && [] === $busy_attempts->checkpoints && 0 === $busy_attempts->claim_calls, 'A busy sign-up creates no signup and writes no journal row.' );
sign_up_lock_assert( 1 === $busy_attempts->identity_calls && true === $busy_attempts->released && [] === $GLOBALS['sign_up_lock_mails'], 'A busy sign-up releases its locks and sends no mail.' );

// A refused answer is refused before any name or address lock is taken.
$refused_answers = new IARF_Registration_Answer_Validator();
$refused_answers->error = new WP_Error( 'registration_values_invalid', 'Check the highlighted registration fields.', [ 'status' => 400 ] );
$refused_attempts = new IARF_Registration_Attempt_Store();
$refused = sign_up_lock_submit( $context, $account, 'refused-key-123456789', $refused_attempts, new IARF_Registration_Native_Adapter(), $refused_answers );
sign_up_lock_assert( $refused === $refused_answers->error, 'A refused answer is returned as the validator gave it.' );
sign_up_lock_assert( 0 === $refused_attempts->identity_calls && 0 === $refused_attempts->claim_calls && true === $refused_attempts->released, 'A refused answer takes no name or address lock and writes no journal row.' );

// The attempt lock is taken for this sign-up's own journal key.
$keyed_attempts = new IARF_Registration_Attempt_Store();
sign_up_lock_submit( $context, $account, 'keyed-key-1234567890', $keyed_attempts, new IARF_Registration_Native_Adapter(), new IARF_Registration_Answer_Validator() );
sign_up_lock_assert(
	[ hash_hmac( 'sha256', 'registration|keyed-key-1234567890', $salt ) ] === $keyed_attempts->acquired_keys,
	'The attempt lock is taken for this sign-up\'s journal key.'
);

// A new account is created, and its registration mails are sent after the locks are released.
$GLOBALS['sign_up_lock_mails'] = [];
$mail_attempts = new IARF_Registration_Attempt_Store();
$mailed = sign_up_lock_submit( $context, $account, 'mail-key-1234567890', $mail_attempts, new IARF_Registration_Native_Adapter(), new IARF_Registration_Answer_Validator() );
sign_up_lock_assert( is_array( $mailed ) && true === $mailed['success'] && true === $mailed['email_sent'], 'A new account is answered as a sign-up is today.' );
sign_up_lock_assert(
	[ [ 'pending', 81, true ], [ 'admin', 81, true ] ] === $GLOBALS['sign_up_lock_mails'],
	'The registration mails go out after the locks are released.'
);

// A completed replay of the same key is answered from the journal and takes no name or address lock.
$identity_calls = $mail_attempts->identity_calls;
$replayed = sign_up_lock_submit( $context, $account, 'mail-key-1234567890', $mail_attempts, new IARF_Registration_Native_Adapter(), new IARF_Registration_Answer_Validator() );
sign_up_lock_assert( is_array( $replayed ) && true === $replayed['success'], 'A completed replay is answered as the first sign-up was.' );
sign_up_lock_assert( $identity_calls === $mail_attempts->identity_calls, 'A completed replay takes no name or address lock.' );

// Once the first sign-up has created the account, a second sign-up for the same name is refused and creates nothing.
$GLOBALS['registration_service_account_taken'] = true;
$second_native = new IARF_Registration_Native_Adapter();
$second = sign_up_lock_submit( $context, $account, 'second-key-1234567890', new IARF_Registration_Attempt_Store(), $second_native, new IARF_Registration_Answer_Validator() );
$GLOBALS['registration_service_account_taken'] = false;
sign_up_lock_assert(
	is_wp_error( $second ) && 'registration_account_unavailable' === $second->get_error_code() && [] === $second_native->signup_calls,
	'A second sign-up for a taken name or address creates no second account.'
);

echo "registration_sign_up_lock_test: PASS\n";
