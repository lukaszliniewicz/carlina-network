<?php
declare( strict_types = 1 );

/** Ordering regressions against the frozen review artifact; synthetic collaborators only. */
require __DIR__ . '/google_identity_coordinator_test.php';
$passes = 0;
$settings['enabled'] = true; $settings['apply_to_existing'] = true; $settings['required_fields'] = [ 'profile.optional' ];
$issuance_budget->deny = false; $fixture_provider->fail = false; $registration->forged_provenance = false; $registration->uncertain = false; $registration->calls = [];
$identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $cookie_value = ''; $identity_auth_cookies = []; $identity_meta[7]['iarf_approval_status'] = 'approved';
$completion_fixture->writes = 0; $completion_fixture->missing = [ 'profile.optional' ];
$identity_db->bindings = []; $tx_db->rows = []; IdentityOptionsFixture::$held_locks = [];
$issuer = IARF_External_Identity_Repository::GOOGLE_ISSUER;
function review_completion( bool $signed_actor = false ): string {
	global $repo, $issuer, $fixture_provider, $coordinator, $identity_actor, $identity_cookie_actor, $identity_session_token;
	if ( $signed_actor ) { $identity_actor = 7; $identity_cookie_actor = 7; $identity_session_token = 'review-cookie-seven'; }
	$repo->bind( 7, $issuer, 'review-completion', 'local_reauth' );
	$fixture_provider->identity = [ 'issuer' => $issuer, 'subject' => 'review-completion', 'email' => 'existing@example.test', 'email_authoritative' => false, 'display_name' => '' ];
	[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' ); return $csrf;
}
$scenarios = isset( $argv[1] ) ? [ $argv[1] ] : [ 'noncookie_actor_switch', 'cookie_current_mismatch', 'actor_switch', 'anonymous_switch', 'rotated_session', 'session_actor_switch', 'session_anonymous_switch', 'session_rotated_snapshot', 'session_enrollment_switch', 'session_email_switch', 'interrupted_completing', 'restore_claim_race', 'claim_cas_race', 'owned_journal_replay', 'flagged_unlink', 'failed_flagged_unlink', 'completion_replay', 'stale_binding', 'lock_contention', 'consumed_before_lock', 'changed_browser_before_lock', 'actor_changes_during_write', 'completion_error', 'completion_exception' ];
foreach ( $scenarios as $scenario ) {
	$settings['enabled'] = true; $settings['apply_to_existing'] = true; $settings['required_fields'] = [ 'profile.optional' ];
	$issuance_budget->deny = false; $fixture_provider->fail = false; $identities->fail_next_bind = false; $registration->forged_provenance = false; $registration->uncertain = false; $registration->calls = [];
	$identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $cookie_value = ''; $identity_auth_cookies = []; $identity_meta[7] = [ 'iarf_approval_status' => 'approved' ];
	unset( $identity_users[41], $identity_meta[41] );
	$completion_fixture->writes = 0; $completion_fixture->missing = [ 'profile.optional' ]; $completion_fixture->during_complete = null; $completion_fixture->completion_error = null; $completion_fixture->throw_complete = false;
	$identity_db->bindings = []; $identity_db->deny_locks = false; $identity_db->after_get_lock = null; $tx_db->rows = []; $tx_db->before_cas = null; IdentityOptionsFixture::$held_locks = [];
	IARF_Profile_Completion_Gate::$cleared = [];
if ( 'noncookie_actor_switch' === $scenario || 'cookie_current_mismatch' === $scenario ) {
	$csrf = review_completion( 'cookie_current_mismatch' === $scenario );
	$identity_actor = 8;
	if ( 'noncookie_actor_switch' === $scenario ) { $identity_cookie_actor = 0; $identity_session_token = ''; }
	$projection = $coordinator->session();
	identity_assert( $projection instanceof WP_Error, 'Non-cookie or mismatched REST actor cannot read another transaction profile: ' . $scenario );
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( $result instanceof WP_Error && 0 === $completion_fixture->writes && [] === $identity_auth_cookies, 'Non-cookie or mismatched REST actor cannot complete or obtain an owner cookie: ' . $scenario );
} elseif ( 'actor_switch' === $scenario || 'anonymous_switch' === $scenario || 'rotated_session' === $scenario ) {
	$csrf = review_completion( 'anonymous_switch' !== $scenario );
	if ( 'rotated_session' === $scenario ) { $identity_session_token = 'different-session-seven'; }
	else { $identity_actor = 8; $identity_cookie_actor = 8; $identity_session_token = 'review-cookie-eight'; }
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( $result instanceof WP_Error && 0 === $completion_fixture->writes && [] === $identity_auth_cookies, 'Actor/session snapshot change rejects before any completion write or auth cookie: ' . $scenario );
} elseif ( in_array( $scenario, [ 'session_actor_switch', 'session_anonymous_switch', 'session_rotated_snapshot' ], true ) ) {
	$csrf = review_completion( 'session_anonymous_switch' !== $scenario ); $before_reads = count( $completion_fixture->calls );
	if ( 'session_rotated_snapshot' === $scenario ) { $identity_session_token = 'rotated-session-seven'; }
	else { $identity_actor = 8; $identity_cookie_actor = 8; $identity_session_token = 'review-cookie-eight'; }
	$result = $coordinator->session();
	identity_assert( $result instanceof WP_Error && $before_reads === count( $completion_fixture->calls ) && ! isset( $result->get_error_data()['schema'], $result->get_error_data()['answers'], $result->get_error_data()['identity'] ), 'Session cannot disclose completion values/identity after actor/session switch: ' . $scenario );
} elseif ( in_array( $scenario, [ 'session_enrollment_switch', 'session_email_switch' ], true ) ) {
	$fixture_provider->identity = [ 'issuer' => $issuer, 'subject' => 'review-session-enrollment', 'email' => 'review-session@gmail.com', 'email_authoritative' => 'session_email_switch' !== $scenario, 'display_name' => 'Private fixture name' ];
	[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' );
	$identity_actor = 8; $identity_cookie_actor = 8; $identity_session_token = 'review-cookie-eight';
	identity_assert( $coordinator->session() instanceof WP_Error, 'Sensitive enrollment/email-challenge state requires original anonymous actor snapshot.' );
} elseif ( 'interrupted_completing' === $scenario ) {
	$csrf = review_completion(); $parts = explode( '.', $cookie_value ); $p = $txs->read( $parts[0], $parts[1] ); $p['phase'] = 'completing'; $txs->replace( $parts[0], $parts[1], $p['revision'], $p, 3600 );
	$session = $coordinator->session(); $result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( is_array( $session ) && 'completing' === $session['phase'] && str_repeat( 'c', 64 ) === $session['context_revision'] && $result instanceof WP_Error && 0 === $completion_fixture->writes, 'Interrupted completing projects restricted context but cannot automatically resume writes.' );
} elseif ( 'restore_claim_race' === $scenario ) {
	$csrf = review_completion(); $completion_fixture->completion_error = new WP_Error( 'profile_values_invalid', 'fixture error', [ 'status' => 400 ] );
	$completion_fixture->during_complete = static function() use ( $txs ) { $parts = explode( '.', $GLOBALS['cookie_value'] ); $p = $txs->read( $parts[0], $parts[1] ); $p['phase'] = 'failed'; $txs->replace( $parts[0], $parts[1], $p['revision'], $p, 3600 ); };
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf ); $parts = explode( '.', $cookie_value ); $p = $txs->read( $parts[0], $parts[1] );
	identity_assert( identity_error( $result, 'google_identity_unavailable' ) && 'failed' === $p['phase'] && [] === IdentityOptionsFixture::$held_locks, 'Failed claim restoration cannot overwrite a newer state and returns safe503.' );
} elseif ( 'claim_cas_race' === $scenario ) {
	$csrf = review_completion();
	$tx_db->before_cas = static function() use ( $txs ) { $parts = explode( '.', $GLOBALS['cookie_value'] ); $p = $txs->read( $parts[0], $parts[1] ); $p['phase'] = 'completing'; $winner = $txs->replace( $parts[0], $parts[1], $p['revision'], $p, 3600 ); identity_assert( is_array( $winner ), 'Synthetic CAS winner commits its completing claim.' ); };
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( $result instanceof WP_Error && 0 === $completion_fixture->writes && 'completing' === $coordinator->session()['phase'] && [] === $identity_auth_cookies, 'Losing completion CAS cannot perform a value write or consume the winner.' );
} elseif ( 'owned_journal_replay' === $scenario ) {
	$fixture_provider->identity = [ 'issuer' => $issuer, 'subject' => 'review-owned-replay', 'email' => 'review-replay@gmail.com', 'email_authoritative' => true, 'display_name' => '' ];
	[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' ); $session = $coordinator->session();
	$identities->fail_next_bind = true; $first = $coordinator->enroll( $answers, $session['context_revision'], $csrf );
	identity_assert( $first instanceof WP_Error && 1 === count( $registration->calls ) && 'submitting' === $coordinator->session()['phase'], 'Binding interruption retains the exact created-account journal transaction.' );
	$repo->bind( 41, $issuer, 'review-owned-replay', 'google_authoritative' );
	$replay = $coordinator->enroll( $answers, $session['context_revision'], $csrf );
	identity_assert( is_array( $replay ) && str_contains( $replay['redirect_url'], 'pending' ) && $registration->calls[0] === $registration->calls[1] && [] === $identity_auth_cookies, 'Existing subject binding is replayable only for exact journal-owned username/attempt/schema/email/incomplete0.' );
} elseif ( 'flagged_unlink' === $scenario || 'failed_flagged_unlink' === $scenario ) {
	$repo->bind( 7, $issuer, 'review-unlink', 'local_reauth' );
	$identity_actor = 7; $identity_cookie_actor = 7; $identity_session_token = 'review-cookie-seven';
	$identity_meta[7][ IARF_Profile_Completion_Service::MARKER ] = '1'; $session = $coordinator->session(); IARF_Profile_Completion_Gate::$cleared = [];
	$identity_db->deny_locks = 'failed_flagged_unlink' === $scenario;
	$result = $coordinator->unlink( 'local-password', 'fixture-rest-nonce', $session['csrf_nonce'] );
	if ( 'flagged_unlink' === $scenario ) { identity_assert( is_array( $result ) && $result['success'] && null === $repo->for_user( 7 ) && '' === get_user_meta( 7, IARF_Profile_Completion_Service::MARKER, true ) && [ 7 ] === IARF_Profile_Completion_Gate::$cleared && 7 === $identity_cookie_actor && 'review-cookie-seven' === $identity_session_token && [] === $identity_auth_cookies, 'Locally proved unlink clears/readbacks cohort marker and loaded gate cache while preserving local cookie recovery.' ); }
	else { identity_assert( $result instanceof WP_Error && null !== $repo->for_user( 7 ) && '1' === get_user_meta( 7, IARF_Profile_Completion_Service::MARKER, true ) && [] === IARF_Profile_Completion_Gate::$cleared && 7 === $identity_cookie_actor, 'Failed binding removal preserves completion marker, cache and local session.' ); }
} elseif ( 'completion_replay' === $scenario ) {
	$csrf = review_completion();
	$completion_fixture->during_complete = static function() use ( $coordinator, $csrf ) { $result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf ); identity_assert( $result instanceof WP_Error, 'Competing completion cannot obtain an already claimed phase.' ); };
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( is_array( $result ) && 1 === $completion_fixture->writes && [ 7 ] === $identity_auth_cookies, 'Completion claims transaction before invoking the first/only value write.' );
} elseif ( 'stale_binding' === $scenario || 'lock_contention' === $scenario || 'consumed_before_lock' === $scenario || 'changed_browser_before_lock' === $scenario ) {
	$fixture_provider->identity = [ 'issuer' => $issuer, 'subject' => 'review-enrollment', 'email' => 'review-new@gmail.com', 'email_authoritative' => true, 'display_name' => '' ];
	[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' ); $session = $coordinator->session();
	if ( 'stale_binding' === $scenario ) { $repo->bind( 7, $issuer, 'review-enrollment', 'local_reauth' ); }
	if ( 'lock_contention' === $scenario ) { $identity_db->deny_locks = true; }
	if ( 'consumed_before_lock' === $scenario ) { $identity_db->after_get_lock = static function() use ( $txs ) { $parts = explode( '.', $GLOBALS['cookie_value'] ); $p = $txs->read( $parts[0], $parts[1] ); $txs->delete( $parts[0], $parts[1], $p['revision'] ); }; }
	if ( 'changed_browser_before_lock' === $scenario ) { $identity_db->after_get_lock = static function() use ( $txs ) { $parts = explode( '.', $GLOBALS['cookie_value'] ); $p = $txs->read( $parts[0], $parts[1] ); $secret = IARF_Google_Identity_Transaction_Store::random(); $p['browser_secret_hash'] = hash( 'sha256', $secret ); $new = $txs->create( $p, 3600 ); $GLOBALS['cookie_value'] = $new['id'] . '.' . $secret; }; }
	$result = $coordinator->enroll( $answers, $session['context_revision'], $csrf );
	identity_assert( $result instanceof WP_Error && [] === $registration->calls && [] === $identity_auth_cookies, 'Subject ownership/lock/fresh transaction rejection occurs before account creation: ' . $scenario );
} elseif ( 'actor_changes_during_write' === $scenario ) {
	$csrf = review_completion( true );
	$completion_fixture->during_complete = static function() { $GLOBALS['identity_actor'] = 8; $GLOBALS['identity_cookie_actor'] = 8; $GLOBALS['identity_session_token'] = 'review-cookie-eight'; };
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( $result instanceof WP_Error && 1 === $completion_fixture->writes && [] === $identity_auth_cookies, 'Actor snapshot is rechecked immediately before session grant.' );
} elseif ( 'completion_error' === $scenario || 'completion_exception' === $scenario ) {
	$csrf = review_completion(); $completion_fixture->completion_error = new WP_Error( 'profile_values_invalid', 'fixture error', [ 'status' => 400 ] ); $completion_fixture->throw_complete = 'completion_exception' === $scenario;
	$result = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
	identity_assert( $result instanceof WP_Error && 'completion' === $coordinator->session()['phase'] && [] === $identity_auth_cookies && [] === IdentityOptionsFixture::$held_locks, 'Synchronous failure restores only owned claim and releases subject lock: ' . $scenario );
}
}
printf( "Google identity frozen-review regressions passed (%d scenarios, %d assertions).\n", count( $scenarios ), $passes );
