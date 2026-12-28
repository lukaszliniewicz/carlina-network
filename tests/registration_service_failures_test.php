<?php

declare(strict_types=1);

require_once __DIR__ . '/registration_service_choice_values_test.php';

function registration_service_failure_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function registration_service_failure_context(): array {
	return registration_service_choice_context( [ (object) [ 'name' => "O\\'Brien" ] ] );
}

function registration_service_failure_profiles(): array {
	return [
		'profile.country' => "O'Brien",
		'profile.name' => 'Canonical Member',
		'profile.path' => 'C:\\Users\\Member',
	];
}

$preflight_context = registration_service_failure_context();
$preflight_profiles = registration_service_failure_profiles();
$preflight_native = new IARF_Registration_Native_Adapter();
$preflight_native->preflight_result = new WP_Error(
	'registration_native_unavailable',
	'private-message: choice-member@example.test Synthetic-password-12! private-marker',
	[ 'status' => 503, 'private' => 'private-data-marker' ]
);
$preflight_attempts = new IARF_Registration_Attempt_Store();
$log_path = tempnam( sys_get_temp_dir(), 'iarf-registration-log-' );
registration_service_failure_assert( is_string( $log_path ), 'A temporary diagnostic log path is available.' );
$previous_log_path = ini_get( 'error_log' );
ini_set( 'error_log', $log_path );
[ $preflight_result, $preflight_validator ] = registration_service_choice_submit( $preflight_context, $preflight_profiles, $preflight_native, $preflight_attempts );
ini_set( 'error_log', is_string( $previous_log_path ) ? $previous_log_path : '' );
$diagnostic = file_get_contents( $log_path );
unlink( $log_path );
registration_service_failure_assert( $preflight_result === $preflight_native->preflight_result, 'Preflight returns its original WP_Error unchanged.' );
registration_service_failure_assert( 1 === $preflight_native->preflight_calls && [] === $preflight_native->signup_calls, 'Preflight rejection stops before Native signup.' );
registration_service_failure_assert( 0 === $preflight_attempts->claim_calls && [] === $preflight_attempts->checkpoints && null === $preflight_attempts->record, 'Preflight rejection stops before claim or checkpoint.' );
registration_service_failure_assert( 0 === $preflight_validator->validate_calls, 'Preflight rejection stops before profile transformation.' );
registration_service_failure_assert( 1 === $preflight_attempts->acquire_calls && 1 === $preflight_attempts->release_calls, 'The service retains its attempt-store mutex lifecycle around preflight.' );
registration_service_failure_assert(
	0 === $GLOBALS['registration_service_choice_events']['identity_checks']
	&& 0 === $GLOBALS['registration_service_choice_events']['transient_reads']
	&& 0 === $GLOBALS['registration_service_choice_events']['transient_writes']
	&& [] === $GLOBALS['registration_service_choice_events']['setter_calls'],
	'Preflight rejection performs no identity checks, rate-limit access, or profile writes.'
);
registration_service_failure_assert( is_string( $diagnostic ) && str_contains( $diagnostic, '[IARF registration]' ), 'Preflight rejection writes a structured registration diagnostic.' );
if ( is_string( $diagnostic ) && 1 === preg_match( '/\[IARF registration\] (\{[^\r\n]*\})/', $diagnostic, $match ) ) {
	$entry = json_decode( $match[1], true );
	registration_service_failure_assert( is_array( $entry ) && [ 'code', 'state', 'signup_id', 'user_id', 'key_hash' ] === array_keys( $entry ), 'The diagnostic contains only approved structured fields.' );
	registration_service_failure_assert( 'registration_native_unavailable' === ( $entry['code'] ?? null ) && 'unclaimed' === ( $entry['state'] ?? null ), 'The diagnostic records the original code and lifecycle state.' );
	registration_service_failure_assert( 0 === ( $entry['signup_id'] ?? null ) && 0 === ( $entry['user_id'] ?? null ), 'The diagnostic records numeric zero IDs before claim.' );
	registration_service_failure_assert( is_string( $entry['key_hash'] ?? null ) && 12 === strlen( $entry['key_hash'] ), 'The diagnostic records only a 12-character key-hash prefix.' );
} else {
	registration_service_failure_assert( false, 'The structured diagnostic JSON can be read.' );
}
foreach ( [ 'choice-member@example.test', 'Synthetic-password-12!', 'choice_member', 'Canonical Member', 'private-marker', 'private-data-marker', str_repeat( 'a', 64 ) ] as $secret ) {
	registration_service_failure_assert( ! str_contains( (string) $diagnostic, $secret ), 'The diagnostic excludes sensitive input and schema data.' );
}

// A known preinsert error returns unchanged and restores the journal to claimed;
// the next same-key submission can then create exactly one Native signup.
$retry_context = registration_service_failure_context();
$retry_profiles = registration_service_failure_profiles();
$retry_native = new IARF_Registration_Native_Adapter();
$known_preinsert = new WP_Error( 'registration_policy_unavailable', 'private policy detail', [ 'status' => 503 ] );
$retry_native->signup_results = [ $known_preinsert, 71 ];
$retry_attempts = new IARF_Registration_Attempt_Store();
[ $first_retry_result ] = registration_service_choice_submit( $retry_context, $retry_profiles, $retry_native, $retry_attempts, 'retry-known-key-123456' );
registration_service_failure_assert( $known_preinsert === $first_retry_result, 'A known guaranteed-preinsert failure preserves its original WP_Error code and data.' );
registration_service_failure_assert( 'claimed' === ( $retry_attempts->record['state'] ?? null ) && 0 === ( $retry_attempts->record['signup_id'] ?? null ) && 0 === ( $retry_attempts->record['user_id'] ?? null ), 'A known preinsert failure leaves a retryable claimed record with zero IDs.' );
registration_service_failure_assert( [ 'signup_intent', 'claimed' ] === $retry_attempts->checkpoints && 0 === $retry_native->successful_signup_creations, 'A known preinsert failure rolls back the signup intent without a signup.' );
$retry_context = registration_service_failure_context();
[ $retry_result ] = registration_service_choice_submit( $retry_context, $retry_profiles, $retry_native, $retry_attempts, 'retry-known-key-123456' );
registration_service_failure_assert( is_array( $retry_result ) && true === $retry_result['success'], 'The same key succeeds after the known preinsert failure is repaired.' );
registration_service_failure_assert( 1 === $retry_native->successful_signup_creations && 2 === count( $retry_native->signup_calls ), 'Retry creates exactly one signup after one guaranteed preinsert failure.' );
registration_service_failure_assert( 1 === $retry_attempts->claim_calls && 'completed' === ( $retry_attempts->record['state'] ?? null ), 'Retry reuses its original journal row and completes it.' );
registration_service_failure_assert( 2 === $retry_attempts->acquire_calls && 2 === $retry_attempts->release_calls, 'Both same-key submissions acquire and release the attempt mutex.' );

$GLOBALS['registration_service_choice_user_meta'][81]['iarf_approval_status'] = 'approved';
$approved_replay_meta = $GLOBALS['registration_service_choice_user_meta'][81];
[ $approved_replay_result ] = registration_service_choice_submit( $retry_context, $retry_profiles, $retry_native, $retry_attempts, 'retry-known-key-123456' );
registration_service_failure_assert( is_array( $approved_replay_result ) && true === $approved_replay_result['success'] && ! array_key_exists( 'email_sent', $approved_replay_result ), 'A completed registration replay after approval does not report a failed pending email.' );
registration_service_failure_assert( $approved_replay_meta === $GLOBALS['registration_service_choice_user_meta'][81], 'An approved registration replay does not request pending notices or overwrite notice status.' );

// Unexpected and explicitly postinsert errors remain ambiguous and cannot replay creation.
foreach ( [
	[ 'provider_uncertain', false ],
	[ 'registration_incomplete', true ],
] as [ $failure_code, $inserted ] ) {
	$ambiguous_context = registration_service_failure_context();
	$ambiguous_profiles = registration_service_failure_profiles();
	$ambiguous_native = new IARF_Registration_Native_Adapter();
	$ambiguous_native->signup_results = [ new WP_Error( $failure_code, 'private adapter detail', [ 'status' => 502 ] ) ];
	$ambiguous_native->insert_before_error = $inserted;
	$ambiguous_attempts = new IARF_Registration_Attempt_Store();
	[ $ambiguous_result ] = registration_service_choice_submit( $ambiguous_context, $ambiguous_profiles, $ambiguous_native, $ambiguous_attempts, 'retry-ambiguous-key-123456' );
	registration_service_failure_assert( is_wp_error( $ambiguous_result ) && 'registration_incomplete' === $ambiguous_result->get_error_code(), 'An unknown or postinsert failure retains the ambiguous-result guard.' );
	registration_service_failure_assert( 'ambiguous' === ( $ambiguous_attempts->record['state'] ?? null ), 'An unknown or postinsert failure checkpoints ambiguous.' );
	$ambiguous_context = registration_service_failure_context();
	[ $ambiguous_replay ] = registration_service_choice_submit( $ambiguous_context, $ambiguous_profiles, $ambiguous_native, $ambiguous_attempts, 'retry-ambiguous-key-123456' );
	registration_service_failure_assert( is_wp_error( $ambiguous_replay ) && 'registration_incomplete' === $ambiguous_replay->get_error_code(), 'An ambiguous record does not become retryable.' );
	registration_service_failure_assert( 1 === count( $ambiguous_native->signup_calls ) && ( $inserted ? 1 : 0 ) === $ambiguous_native->successful_signup_creations, 'An ambiguous replay does not call Native signup again.' );
}

// A failed rollback checkpoint preserves the store's CAS/lock error for callers.
foreach ( [
	new WP_Error( 'registration_attempt_conflict', 'safe conflict', [ 'status' => 409 ] ),
	new WP_Error( 'registration_attempt_unavailable', 'safe lock failure', [ 'status' => 503 ] ),
] as $checkpoint_failure ) {
	$checkpoint_context = registration_service_failure_context();
	$checkpoint_native = new IARF_Registration_Native_Adapter();
	$checkpoint_native->signup_results = [ new WP_Error( 'registration_native_unavailable', 'safe preinsert failure', [ 'status' => 503 ] ) ];
	$checkpoint_attempts = new IARF_Registration_Attempt_Store();
	$checkpoint_attempts->checkpoint_errors['claimed'] = $checkpoint_failure;
	[ $checkpoint_result ] = registration_service_choice_submit( $checkpoint_context, registration_service_failure_profiles(), $checkpoint_native, $checkpoint_attempts, 'retry-cas-key-123456' );
	registration_service_failure_assert( $checkpoint_failure === $checkpoint_result, 'A failed retry CAS or lock preserves the original attempt-store WP_Error.' );
	registration_service_failure_assert( 'signup_intent' === ( $checkpoint_attempts->record['state'] ?? null ) && 0 === $checkpoint_native->successful_signup_creations, 'A failed rollback does not claim the journal is retryable.' );
}

// A configuration rather than answer fault keeps its user message and is retained for operators.
$fault_context = registration_service_failure_context();
$fault_context['profile_outputs'] = [ 'control.fault' => [ 'profile.name' ] ];
$fault_service = new IARF_Registration_Service(
	new IARF_Registration_Form_Service( $fault_context ),
	new IARF_Registration_Answer_Validator(),
	new IARF_Profile_Value_Validator(),
	new IARF_BuddyPress_Field_Adapter(),
	new IARF_Registration_Native_Adapter(),
	new IARF_Registration_Attempt_Store(),
	[ 'control.fault' => static fn() => new WP_Error( 'registration_configuration_invalid', 'Synthetic configuration fault', [ 'status' => 400, 'path' => 'controls.control.fault' ] ) ]
);
$fault_log_path = tempnam( sys_get_temp_dir(), 'iarf-registration-fault-log-' );
registration_service_failure_assert( is_string( $fault_log_path ), 'A temporary configuration-fault log path is available.' );
$previous_fault_log_path = ini_get( 'error_log' );
ini_set( 'error_log', $fault_log_path );
$fault_result = ( new ReflectionMethod( $fault_service, 'transform_profiles' ) )->invoke(
	$fault_service,
	[ 'controls' => [ 'control.fault' => 'member-secret-answer' ], 'profiles' => [], 'account' => [], 'consents' => [] ],
	$fault_context
);
ini_set( 'error_log', is_string( $previous_fault_log_path ) ? $previous_fault_log_path : '' );
$fault_diagnostic = file_get_contents( $fault_log_path );
unlink( $fault_log_path );
registration_service_failure_assert( is_wp_error( $fault_result ) && 'registration_values_invalid' === $fault_result->get_error_code() && 'Check the highlighted registration fields.' === $fault_result->get_error_message(), 'A transformer fault keeps the ordinary user-facing answer error.' );
registration_service_failure_assert( is_string( $fault_diagnostic ) && str_contains( $fault_diagnostic, '[IARF registration]' ) && str_contains( $fault_diagnostic, '"code":"registration_configuration_invalid"' ) && str_contains( $fault_diagnostic, '"path":"controls.control.fault"' ) && str_contains( $fault_diagnostic, '"state":"transform"' ), 'The diagnostic retains the original integration fault code and path.' );
registration_service_failure_assert( ! str_contains( (string) $fault_diagnostic, 'member-secret-answer' ), 'The configuration diagnostic never records a submitted answer.' );

// A used username or email, and a sign-up that is too frequent, each carry a code and a sentence that says what to do next.
$GLOBALS['registration_service_account_taken'] = true;
[ $taken_result ] = registration_service_choice_submit( $preflight_context, $preflight_profiles, new IARF_Registration_Native_Adapter(), new IARF_Registration_Attempt_Store(), 'taken-account-key-1234' );
$GLOBALS['registration_service_account_taken'] = false;
registration_service_failure_assert( is_wp_error( $taken_result ) && 'registration_account_unavailable' === $taken_result->get_error_code() && 400 === ( $taken_result->get_error_data()['status'] ?? null ) && 'This username or email is already in use. Sign in instead, or use another username or email address.' === $taken_result->get_error_message(), 'A used username or email is refused with its code and a sentence that says what to do next.' );
// Ten new sign-ups from one address are allowed in ten minutes. An eleventh is refused whatever address header the visitor
// sends, and another address at the same workshop is not refused. A run that crosses a window boundary is repeated.
$sign_up_burst = static function () use ( $preflight_context, $preflight_profiles ): array {
	$GLOBALS['registration_service_transients'] = [];
	$_SERVER['REMOTE_ADDR'] = '198.51.100.40';
	$accepted = [];
	for ( $sign_up = 1; $sign_up <= IARF_Registration_Service::ADDRESS_BURST; ++$sign_up ) {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.' . $sign_up;
		[ $result ] = registration_service_choice_submit( $preflight_context, $preflight_profiles, new IARF_Registration_Native_Adapter(), new IARF_Registration_Attempt_Store(), 'burst-account-key-' . $sign_up . '-1234' );
		$accepted[] = ! is_wp_error( $result );
	}
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
	[ $limited ] = registration_service_choice_submit( $preflight_context, $preflight_profiles, new IARF_Registration_Native_Adapter(), new IARF_Registration_Attempt_Store(), 'limited-account-key-1234' );
	$_SERVER['REMOTE_ADDR'] = '198.51.100.41';
	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	[ $neighbour ] = registration_service_choice_submit( $preflight_context, $preflight_profiles, new IARF_Registration_Native_Adapter(), new IARF_Registration_Attempt_Store(), 'neighbour-account-key-1234' );
	return [ $accepted, $limited, ! is_wp_error( $neighbour ) ];
};
do {
	$window = intdiv( time(), IARF_Registration_Service::ADDRESS_WINDOW_SECONDS );
	[ $accepted, $limited_result, $neighbour_accepted ] = $sign_up_burst();
} while ( intdiv( time(), IARF_Registration_Service::ADDRESS_WINDOW_SECONDS ) !== $window );
unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
registration_service_failure_assert( [ true, true, true, true, true, true, true, true, true, true ] === $accepted, 'Ten sign-ups from one address are allowed within ten minutes.' );
registration_service_failure_assert( is_wp_error( $limited_result ) && 'rate_limited' === $limited_result->get_error_code() && 429 === ( $limited_result->get_error_data()['status'] ?? null ) && 'Too many registration attempts. Wait ten minutes, then try again.' === $limited_result->get_error_message(), 'An eleventh sign-up from one address is refused with its code and how long to wait, whatever header the visitor sends.' );
registration_service_failure_assert( $neighbour_accepted, 'Another address is not refused while one address is limited.' );

// A probe for a taken address counts against the address limit before it is answered: the eleventh is refused as a sign-up is.
$taken_probe = static function () use ( $preflight_context, $preflight_profiles ): array {
	$GLOBALS['registration_service_transients'] = [];
	$_SERVER['REMOTE_ADDR'] = '198.51.100.50';
	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	$GLOBALS['registration_service_account_taken'] = true;
	$answers = [];
	for ( $probe = 1; $probe <= IARF_Registration_Service::ADDRESS_BURST + 1; ++$probe ) {
		[ $result ] = registration_service_choice_submit( $preflight_context, $preflight_profiles, new IARF_Registration_Native_Adapter(), new IARF_Registration_Attempt_Store(), 'taken-probe-key-' . $probe . '-1234' );
		$answers[] = is_wp_error( $result ) ? $result->get_error_code() : 'accepted';
	}
	$GLOBALS['registration_service_account_taken'] = false;
	unset( $_SERVER['REMOTE_ADDR'] );
	return $answers;
};
do {
	$window = intdiv( time(), IARF_Registration_Service::ADDRESS_WINDOW_SECONDS );
	$probe_answers = $taken_probe();
} while ( intdiv( time(), IARF_Registration_Service::ADDRESS_WINDOW_SECONDS ) !== $window );
registration_service_failure_assert(
	array_fill( 0, IARF_Registration_Service::ADDRESS_BURST, 'registration_account_unavailable' ) === array_slice( $probe_answers, 0, IARF_Registration_Service::ADDRESS_BURST ),
	'Probes for a taken address are answered as taken within the address allowance.'
);
registration_service_failure_assert( 'rate_limited' === end( $probe_answers ), 'The probe after the allowance is refused by the address limit, not answered as taken.' );

echo "registration_service_failures_test: PASS\n";
