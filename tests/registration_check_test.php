<?php

declare(strict_types=1);

// The filter iarf_registration_check, through which a CAPTCHA or another anti-spam tool refuses a sign-up: when it
// is asked, what it is told, and that a refusal leaves nothing behind.

function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

require_once __DIR__ . '/registration_service_choice_values_test.php';

$GLOBALS['registration_check_failures'] = 0;
function registration_check_expect( bool $condition, string $message ): void {
	if ( ! $condition ) {
		$GLOBALS['registration_check_failures']++;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

$_SERVER['REMOTE_ADDR'] = '198.51.100.61';
$context  = registration_service_choice_context( [ (object) [ 'name' => "O\\'Brien" ] ] );
$account  = [ 'username' => 'choice_member', 'email' => 'choice-member@example.test', 'password' => 'Synthetic-password-12!' ];
$profiles = [ 'profile.country' => "O'Brien", 'profile.name' => 'Canonical Member', 'profile.path' => 'C:\\Users\\Member' ];

/** Submits one sign-up while $check is the site's filter. Returns the answer and how often the filter was asked. */
$submit = static function ( IARF_Registration_Attempt_Store $attempts, string $key, ?callable $check, array $challenge = [], ?WP_Error $mistake = null ) use ( $context, $account, $profiles ): array {
	// Every sign-up here comes from one address, and the limit per address is not the subject.
	$GLOBALS['registration_service_transients'] = array_filter( $GLOBALS['registration_service_transients'] ?? [], static fn( string $name ): bool => ! str_starts_with( $name, 'iarf_rate_' ), ARRAY_FILTER_USE_KEY );
	$asked = [];
	$GLOBALS['registration_test_filters'] = null === $check ? [] : [
		'iarf_registration_check' => static function ( ...$args ) use ( $check, &$asked ) {
			$asked[] = $args;
			return $check( ...$args );
		},
	];
	$validator        = new IARF_Registration_Answer_Validator();
	$validator->error = $mistake;
	$service = new IARF_Registration_Service( new IARF_Registration_Form_Service( $context ), $validator, new IARF_Profile_Value_Validator(), new IARF_BuddyPress_Field_Adapter(), new IARF_Registration_Native_Adapter(), $attempts );
	$input   = [ 'account' => $account, 'consents' => [ 'newsletter' => false ], 'controls' => [], 'profiles' => $profiles ];
	return [ $service->submit( $input, $context['schema']['revision'], $key, null, $challenge ), $asked ];
};
$refusal = static fn( $answer ): array => is_wp_error( $answer ) ? [ $answer->get_error_code(), $answer->get_error_message(), $answer->get_error_data()['status'] ?? null ] : [ 'accepted' ];

// A tool that says no: its sentence, no journal row, no account.
$attempts = new IARF_Registration_Attempt_Store();
[ $answer, $asked ] = $submit( $attempts, 'check-refused-key-123456', static fn() => new WP_Error( 'captcha', '<b>Tick the box</b> and try again.' ), [ 'cf-turnstile-response' => 'token-1' ] );
registration_check_expect( [ 'registration_refused', 'Tick the box and try again.', 400 ] === $refusal( $answer ), 'a refusal carries the sentence of the tool, without its markup' );
registration_check_expect( 0 === $attempts->claim_calls && null === $attempts->record, 'a refused sign-up leaves no journal row' );
registration_check_expect( [ [ true, [ 'cf-turnstile-response' => 'token-1' ], [ 'username' => 'choice_member', 'email' => 'choice-member@example.test' ], '198.51.100.61' ] ] === $asked, 'the tool is told its own fields, the user name, the address and the visitor, and no password' );

// Anything but true refuses, so a broken tool lets nobody in by accident.
foreach ( [ false, null, 1, 'yes', [] ] as $verdict ) {
	[ $answer ] = $submit( new IARF_Registration_Attempt_Store(), 'check-other-key-1234567', static fn() => $verdict );
	registration_check_expect( 'registration_refused' === $refusal( $answer )[0] && '' !== $refusal( $answer )[1], 'a verdict other than true refuses: ' . var_export( $verdict, true ) );
}

// Refused before the taken names are told.
$GLOBALS['registration_service_account_taken'] = true;
[ $answer ] = $submit( new IARF_Registration_Attempt_Store(), 'check-taken-key-1234567', static fn() => false );
registration_check_expect( 'registration_refused' === $refusal( $answer )[0], 'a refused visitor does not learn whether a user name is taken' );
$GLOBALS['registration_service_account_taken'] = false;

// Incomplete answers never reach the tool, so a one-time token is not used up by a typing mistake.
$attempts = new IARF_Registration_Attempt_Store();
[ $answer, $asked ] = $submit( $attempts, 'check-typing-key-123456', static fn() => true, [], new WP_Error( 'registration_values_invalid', 'Check the highlighted fields.', [ 'status' => 400 ] ) );
registration_check_expect( 'registration_values_invalid' === $refusal( $answer )[0] && [] === $asked, 'the tool is asked only about complete answers' );

// The same request again after it has passed: its one-time token is used up, and where nothing was stored (as for a
// taken address, which is not told) a second question would give the address away.
$attempts = new IARF_Registration_Attempt_Store();
$GLOBALS['registration_service_account_taken'] = true;
[ $first, $asked_first ]   = $submit( $attempts, 'check-repeat-key-123456', static fn() => true );
[ $second, $asked_second ] = $submit( $attempts, 'check-repeat-key-123456', static fn() => false );
[ $other, $asked_other ]   = $submit( $attempts, 'check-repeat-key-other1', static fn() => false );
$GLOBALS['registration_service_account_taken'] = false;
registration_check_expect( $refusal( $first ) === $refusal( $second ) && 1 === count( $asked_first ) && [] === $asked_second, 'the same request gets the same answer, and the tool is asked once' );
registration_check_expect( 'registration_refused' === $refusal( $other )[0] && 1 === count( $asked_other ), 'another request is asked about for itself' );

// A tool that says yes, and the exact retry of a finished sign-up, which is answered without asking again.
$attempts = new IARF_Registration_Attempt_Store();
[ $answer, $asked ] = $submit( $attempts, 'check-passes-key-123456', static fn( $verdict ) => $verdict );
registration_check_expect( [ 'accepted' ] === $refusal( $answer ) && 1 === count( $asked ) && 'completed' === ( $attempts->record['state'] ?? null ), 'an accepted sign-up creates the account' );
[ $answer, $asked ] = $submit( $attempts, 'check-passes-key-123456', static fn() => false );
registration_check_expect( [ 'accepted' ] === $refusal( $answer ) && [] === $asked, 'the retry of a finished sign-up is answered without asking the tool' );

if ( $GLOBALS['registration_check_failures'] > 0 ) {
	exit( 1 );
}
echo "registration_check_test: PASS\n";
