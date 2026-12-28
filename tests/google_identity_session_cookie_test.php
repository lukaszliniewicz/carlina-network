<?php
declare( strict_types = 1 );

/**
 * Google sign-in and the browser's sign-in cookie (IARF_Session_Cookie_Rule).
 *
 * `GET /identity/google/session` carries no REST nonce, so it takes the member from the
 * `logged_in` cookie, and WordPress answers it with CORS headers that echo the origin and allow
 * credentials. Another site's script, image or frame must get the visitor's answer: nothing about
 * the member, no `csrf_nonce`, no link transaction. The site's own pages and top-level
 * navigations (the return from Google) keep the member, and a pending or suspended account is a
 * visitor. Fetch metadata arrives as the web server passes it, in $_SERVER. The sign-up's own
 * transaction cookie is SameSite=Lax, which every browser that sends fetch metadata keeps off
 * another site's requests.
 */
require __DIR__ . '/google_identity_coordinator_test.php';
$passes = 0;
$issuer = IARF_External_Identity_Repository::GOOGLE_ISSUER;

const COOKIE_FETCH = [
	'no fetch metadata'           => [],
	"the site's own script"       => [ 'site' => 'same-origin', 'mode' => 'cors', 'dest' => 'empty' ],
	'the address bar or mail app' => [ 'site' => 'none', 'mode' => 'navigate', 'dest' => 'document' ],
	"the browser's own request"   => [ 'site' => 'none', 'mode' => 'no-cors', 'dest' => 'empty' ],
	'a link from another site'    => [ 'site' => 'cross-site', 'mode' => 'navigate', 'dest' => 'document' ],
	"another site's script"       => [ 'site' => 'cross-site', 'mode' => 'cors', 'dest' => 'empty' ],
	"another site's image"        => [ 'site' => 'cross-site', 'mode' => 'no-cors', 'dest' => 'image' ],
	"another site's frame"        => [ 'site' => 'cross-site', 'mode' => 'navigate', 'dest' => 'iframe' ],
	"a sibling site's script"     => [ 'site' => 'same-site', 'mode' => 'cors', 'dest' => 'empty' ],
	'two site values'             => [ 'site' => 'cross-site, same-origin', 'mode' => 'cors', 'dest' => 'empty' ],
	'a document but no navigation' => [ 'site' => 'cross-site', 'mode' => 'cors', 'dest' => 'document' ],
];
const COOKIE_COUNTS = [ 'no fetch metadata', "the site's own script", 'the address bar or mail app', "the browser's own request", 'a link from another site' ];

function cookie_fetch( string $name ): void {
	foreach ( [ 'site', 'mode', 'dest' ] as $part ) {
		$key = 'HTTP_SEC_FETCH_' . strtoupper( $part );
		if ( isset( COOKIE_FETCH[ $name ][ $part ] ) ) { $_SERVER[ $key ] = COOKIE_FETCH[ $name ][ $part ]; } else { unset( $_SERVER[ $key ] ); }
	}
}

/** Member 7 (approved, unconnected) with a password session in this browser, on a request without a REST nonce. */
function cookie_reset(): void {
	global $settings, $issuance_budget, $fixture_provider, $identities, $mail_budget, $completion_fixture, $identity_db, $tx_db;
	global $identity_actor, $identity_cookie_actor, $identity_session_token, $cookie_value, $cookie_writes, $identity_auth_cookies, $identity_mail, $identity_users, $identity_meta, $identity_caps, $identity_super_admins;
	$settings['enabled'] = true; $settings['apply_to_existing'] = false; $settings['required_fields'] = [];
	$issuance_budget->deny = false; $issuance_budget->count = 0; $fixture_provider->fail = false; $identities->fail_next_bind = false; $mail_budget->count = 0;
	$completion_fixture->missing = []; $identity_db->bindings = []; $tx_db->rows = []; IdentityOptionsFixture::$held_locks = [];
	$identity_users[7] = (object) [ 'ID' => 7, 'user_login' => 'existing', 'user_email' => 'existing@example.test', 'display_name' => 'Existing Member', 'user_pass' => hash( 'sha256', 'local-password' ) ];
	$identity_meta[7] = [ 'iarf_approval_status' => 'approved' ]; $identity_caps = []; $identity_super_admins = [];
	$identity_actor = 0; $identity_cookie_actor = 7; $identity_session_token = 'cookie-session-seven';
	$cookie_value = ''; $cookie_writes = []; $identity_auth_cookies = []; $identity_mail = [];
	$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'member-seven', 'email' => 'seven@gmail.com', 'email_authoritative' => true, 'display_name' => 'Seven' ];
	cookie_fetch( 'no fetch metadata' );
}

/** The answer and side effects of one `session` read. */
function cookie_session(): array {
	global $coordinator, $tx_db, $cookie_writes, $issuance_budget;
	$result = $coordinator->session();
	return [ 'result' => $result instanceof WP_Error ? [ 'error' => $result->get_error_code(), 'data' => $result->get_error_data() ] : $result, 'rows' => count( $tx_db->rows ), 'cookie_writes' => count( $cookie_writes ), 'budget' => $issuance_budget->count ];
}

// What a visitor gets: the same browser and request with no sign-in cookie at all.
cookie_reset(); $identity_cookie_actor = 0; $identity_session_token = '';
$visitor = cookie_session();
identity_assert( [ 'error' => 'google_identity_transaction_invalid', 'data' => [ 'status' => 401 ] ] === $visitor['result'] && 0 === $visitor['rows'] && 0 === $visitor['cookie_writes'] && 0 === $visitor['budget'], "A visitor's session read is refused and creates nothing." );

foreach ( [ false, true ] as $connected ) {
	foreach ( array_keys( COOKIE_FETCH ) as $name ) {
		cookie_reset();
		if ( $connected ) { $repo->bind( 7, $issuer, 'member-seven', 'local_reauth' ); }
		cookie_fetch( $name );
		$read = cookie_session();
		if ( in_array( $name, COOKIE_COUNTS, true ) ) {
			identity_assert( 'authorization' === ( $read['result']['phase'] ?? null ) && $connected === $read['result']['connected'] && 43 === strlen( $read['result']['csrf_nonce'] ) && 1 === $read['rows'] && 1 === $read['cookie_writes'], "The member's session read works for {$name} and says whether Google is connected." );
		} else {
			identity_assert( $visitor === $read, "{$name} gets exactly the visitor's answer: no connected status, no csrf_nonce, no link transaction, no cookie and no issuance budget." );
		}
	}
}

// A cookie that names no session (WordPress validates one only with its session token) proves no one.
cookie_reset(); $identity_session_token = ''; cookie_fetch( "the site's own script" );
identity_assert( $visitor === cookie_session(), 'A sign-in cookie without a session token gets the visitor\'s answer.' );

// A header value that is not text matches nothing, whether the web server or a request object reports it.
cookie_reset(); $_SERVER['HTTP_SEC_FETCH_SITE'] = [ 'same-origin' ];
identity_assert( $visitor === cookie_session(), 'A fetch metadata value that is not text gets the visitor\'s answer.' );
$array_headers = new class { public function get_header( string $name ): mixed { return [ 'same-origin' ]; } };
identity_assert( false === IARF_Session_Cookie_Rule::cookie_may_count( $array_headers ) && false === IARF_Session_Cookie_Rule::cookie_may_count( new stdClass() ) && false === IARF_Session_Cookie_Rule::cookie_may_count( 'same-origin' ), 'A request object without readable headers, or something that is not one, never lets the cookie count.' );

// Pending and suspended accounts are visitors even on the site's own pages; a site administrator is never pending.
foreach ( [ 'pending' => false, 'suspended' => false, 'rejected' => false, 'approved' => true ] as $status => $member ) {
	cookie_reset(); $identity_meta[7]['iarf_approval_status'] = $status; cookie_fetch( "the site's own script" );
	$read = cookie_session();
	identity_assert( $member ? 'authorization' === ( $read['result']['phase'] ?? null ) : $visitor === $read, "A {$status} account's session cookie " . ( $member ? 'proves the member.' : "gets the visitor's answer." ) );
}
cookie_reset(); $identity_meta[7]['iarf_approval_status'] = 'pending'; $identity_caps[7] = [ 'manage_options' ]; cookie_fetch( "the site's own script" );
identity_assert( 'authorization' === ( cookie_session()['result']['phase'] ?? null ), "A site administrator's cookie proves them whatever their own approval record says." );

// The page in the app sends its REST nonce as well; the cookie must still agree with it.
cookie_reset(); $identity_actor = 7; cookie_fetch( "the site's own script" );
identity_assert( 'authorization' === ( cookie_session()['result']['phase'] ?? null ), 'The settings page, with its REST nonce, reads its own session.' );

// Linking from account settings, then the return from Google: a top-level navigation from another site keeps the member.
$link_round_trip = static function( string $return ) use ( $coordinator, $repo, $issuer ): array|WP_Error {
	cookie_reset(); cookie_fetch( "the site's own script" ); $GLOBALS['identity_actor'] = 7;
	$csrf = $coordinator->session()['csrf_nonce'];
	$link = $coordinator->link( 'local-password', 'fixture-rest-nonce', $csrf, 'https://example.test' );
	parse_str( (string) parse_url( $link['redirect_url'], PHP_URL_QUERY ), $q );
	$GLOBALS['identity_actor'] = 0; cookie_fetch( $return );
	return $coordinator->callback( $q['state'], 'link-code' );
};
$linked = $link_round_trip( 'a link from another site' );
identity_assert( is_array( $linked ) && 'https://example.test/network/members/me/settings?google_connection=connected' === $linked['redirect_url'] && 7 === $repo->find( $issuer, 'member-seven' )['user_id'] && 'local_reauth' === $repo->find( $issuer, 'member-seven' )['email_authority'] && [] === $identity_auth_cookies, "Google's redirect back, a top-level navigation from another site, completes a member's link and leaves the session they have." );
foreach ( [ "another site's frame", "another site's script" ] as $name ) {
	$refused = $link_round_trip( $name );
	identity_assert( is_array( $refused ) && 'https://example.test/network/members/me/settings?google_connection=failed' === $refused['redirect_url'] && null === $repo->for_user( 7 ) && [] === $identity_auth_cookies && '' === $cookie_value, "A link's callback loaded by {$name} does not count the member's cookie and binds nothing." );
}

// Signing in with Google while signed out: the start button on the site, then the return from Google.
cookie_reset(); $repo->bind( 7, $issuer, 'member-seven', 'local_reauth' ); $identity_cookie_actor = 0; $identity_session_token = '';
cookie_fetch( 'a link from another site' ); $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$start = $coordinator->start(); parse_str( (string) parse_url( $start['redirect_url'], PHP_URL_QUERY ), $q );
cookie_fetch( 'a link from another site' );
$signed_in = $coordinator->callback( $q['state'], 'code' );
identity_assert( is_array( $signed_in ) && 'signed_in' === $signed_in['outcome'] && [ 7 ] === $identity_auth_cookies, 'A connected member signs in with Google: the start button, then the return from Google.' );

// A signed-in member who presses the sign-in button keeps their account; the guard sees the cookie on both legs.
cookie_reset(); $repo->bind( 8, $issuer, 'member-seven', 'local_reauth' ); $identity_users[8] = (object) [ 'ID' => 8, 'user_login' => 'other', 'user_email' => 'other@example.test', 'display_name' => 'Other', 'user_pass' => '' ]; $identity_meta[8] = [ 'iarf_approval_status' => 'approved' ];
cookie_fetch( 'a link from another site' ); $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$start = $coordinator->start(); parse_str( (string) parse_url( $start['redirect_url'], PHP_URL_QUERY ), $q );
cookie_fetch( 'a link from another site' );
$other = $coordinator->callback( $q['state'], 'code' );
identity_assert( is_array( $other ) && str_contains( $other['redirect_url'], 'network_identity=link_required' ) && [] === $identity_auth_cookies, "A signed-in member's Google sign-in cannot switch them into another member's account." );

cookie_fetch( 'no fetch metadata' );
printf( "Google identity session cookie fixtures passed (%d assertions).\n", $passes );
