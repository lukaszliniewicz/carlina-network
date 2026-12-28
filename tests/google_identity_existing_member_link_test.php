<?php
declare( strict_types = 1 );

/** Existing members signing in with Google: proven links, refusals, required details and notices. */
require __DIR__ . '/google_identity_coordinator_test.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
function iarf_account_support_contact(): ?array { return null; }
$passes = 0;
$issuer = IARF_External_Identity_Repository::GOOGLE_ISSUER;

function member_reset( bool $authoritative = true ): void {
	global $settings, $issuance_budget, $fixture_provider, $identities, $mail_budget, $completion_fixture, $identity_db, $tx_db;
	global $identity_actor, $identity_cookie_actor, $identity_session_token, $cookie_value, $identity_auth_cookies, $identity_mail, $identity_users, $identity_meta, $identity_caps;
	global $identity_password_resets, $identity_sessions_ended, $identity_app_passwords_revoked, $identity_fail_session_reset, $identity_super_admins;
	$identity_password_resets = []; $identity_sessions_ended = []; $identity_app_passwords_revoked = []; $identity_fail_session_reset = false; $identity_super_admins = [];
	$settings['enabled'] = true; $settings['apply_to_existing'] = false; $settings['required_fields'] = [];
	$issuance_budget->deny = false; $fixture_provider->fail = false; $identities->fail_next_bind = false; $mail_budget->count = 0;
	$identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $cookie_value = ''; $identity_auth_cookies = []; $identity_mail = []; $identity_caps = [];
	$email = $authoritative ? 'member@gmail.com' : 'member@example.org';
	$identity_users[60] = (object) [ 'ID' => 60, 'user_login' => 'member60', 'user_email' => $email, 'display_name' => 'Ada Member', 'user_pass' => hash( 'sha256', 'member-password' ) ];
	$identity_meta[60] = [ 'iarf_approval_status' => 'approved' ];
	$completion_fixture->missing = [];
	$identity_db->bindings = []; $tx_db->rows = []; IdentityOptionsFixture::$held_locks = [];
	$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'member-subject', 'email' => $authoritative ? 'Member@Gmail.com' : $email, 'email_authoritative' => $authoritative, 'display_name' => 'Ada' ];
}
function member_callback(): array|WP_Error { global $coordinator; [ $state ] = identity_begin( $coordinator ); return $coordinator->callback( $state, 'code' ); }
function member_challenge(): array { global $coordinator, $identity_mail; [ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' ); $coordinator->send_email_challenge( $csrf, 'https://example.test' ); preg_match( '~verify-email\?token=([A-Za-z0-9_-]+)~', $identity_mail[0][2] ?? '', $token ); $identity_mail = []; return [ $csrf, $token[1] ?? '' ]; }
function member_unlinked(): bool { global $repo, $issuer, $identity_auth_cookies; return null === $repo->find( $issuer, 'member-subject' ) && [] === $identity_auth_cookies; }

// Gmail match: Google's authority is the proof.
member_reset();
$out = member_callback(); $bound = $repo->find( $issuer, 'member-subject' );
identity_assert( 'signed_in' === ( $out['outcome'] ?? null ) && [ 60 ] === $identity_auth_cookies && 60 === $bound['user_id'] && 'google_authoritative' === $bound['email_authority'] && '' === $cookie_value, 'A Gmail sign-in matching an unconnected approved member links and signs in.' );
identity_assert( 1 === count( $identity_mail ) && 'member@gmail.com' === $identity_mail[0][0] && 'Google sign-in connected to your account' === $identity_mail[0][1] && str_contains( $identity_mail[0][2], 'Hello Ada Member,' ) && str_contains( $identity_mail[0][2], 'Member@Gmail.com' ) && str_contains( $identity_mail[0][2], 'replaced your previous password' ) && str_contains( $identity_mail[0][2], 'lostpassword' ) && ! str_contains( $identity_mail[0][2], 'member-subject' ), 'The automatic link is reported to the account address without the provider subject.' );
identity_assert( [ 60 ] === $identity_password_resets && [ 60 ] === $identity_sessions_ended && [ 60 ] === $identity_app_passwords_revoked && ! hash_equals( $identity_users[60]->user_pass, hash( 'sha256', 'member-password' ) ), 'Like a password reset, the link ends the old password, sessions and application passwords before the new session.' );
$identity_password_resets = []; $identity_sessions_ended = [];
$identity_actor = 0; $identity_auth_cookies = []; $identity_mail = [];
$again = member_callback();
identity_assert( 'signed_in' === $again['outcome'] && [ 60 ] === $identity_auth_cookies && [] === $identity_mail, 'Later Google sign-ins use the binding without another notice.' );

// Required details still apply to a member who links, even with apply_to_existing off.
member_reset(); $settings['required_fields'] = [ 'profile.optional' ]; $completion_fixture->missing = [ 'profile.optional' ];
[ $state, $csrf ] = identity_begin( $coordinator ); $out = $coordinator->callback( $state, 'code' );
identity_assert( 'completion_required' === $out['outcome'] && 'completion' === $coordinator->session()['phase'] && [] === $identity_auth_cookies && '1' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ) && 60 === $repo->find( $issuer, 'member-subject' )['user_id'], 'A linked member missing required details completes them before any session.' );
$done = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf );
identity_assert( true === $done['success'] && 'signed_in' === $done['outcome'] && [ 60 ] === $identity_auth_cookies, 'Completing the required details signs the linked member in.' );

member_reset(); $identity_meta[60]['iarf_approval_status'] = 'pending'; $settings['required_fields'] = [ 'profile.optional' ]; $completion_fixture->missing = [ 'profile.optional' ];
$out = member_callback();
identity_assert( str_contains( $out['redirect_url'], 'network_identity=pending' ) && [] === $identity_auth_cookies && 60 === $repo->find( $issuer, 'member-subject' )['user_id'] && '1' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'A pending member links, waits for approval without a session, and is marked for missing details.' );
$identity_meta[60]['iarf_approval_status'] = 'approved'; $identity_actor = 0;
[ $state, $csrf ] = identity_begin( $coordinator ); $after = $coordinator->callback( $state, 'code' );
identity_assert( 'completion_required' === $after['outcome'] && [] === $identity_auth_cookies, 'After approval, the first Google sign-in still collects the missing details.' );

$refusals = [
	'rejected'                => [ static function() { $GLOBALS['identity_meta'][60]['iarf_approval_status'] = 'rejected'; }, 'rejected' ],
	'administrator'           => [ static function() { $GLOBALS['identity_caps'][60] = [ 'manage_options' ]; }, 'link_required' ],
	'user manager'            => [ static function() { $GLOBALS['identity_caps'][60] = [ 'edit_users' ]; }, 'link_required' ],
	'role manager'            => [ static function() { $GLOBALS['identity_caps'][60] = [ 'promote_users' ]; }, 'link_required' ],
	'spam-marked'             => [ static function() { $GLOBALS['identity_users'][60]->user_status = 1; }, 'link_required' ],
	'unfinished registration' => [ static function() { $GLOBALS['identity_meta'][60]['iarf_registration_incomplete'] = '1'; }, 'incomplete' ],
	'other Google login'      => [ static function() { $GLOBALS['repo']->bind( 60, $GLOBALS['issuer'], 'older-subject', 'local_reauth' ); }, 'linked_elsewhere' ],
	'suspended'               => [ static function() { $GLOBALS['identity_meta'][60]['iarf_approval_status'] = 'suspended'; }, 'suspended' ],
	'moderator'               => [ static function() { $GLOBALS['identity_caps'][60] = [ 'bp_moderate' ]; }, 'link_required' ],
	'super administrator'     => [ static function() { $GLOBALS['identity_super_admins'] = [ 60 ]; }, 'link_required' ],
	'editor'                  => [ static function() { $GLOBALS['identity_caps'][60] = [ 'edit_others_posts' ]; }, 'link_required' ],
	'unfiltered HTML'         => [ static function() { $GLOBALS['identity_caps'][60] = [ 'unfiltered_html' ]; }, 'link_required' ],
	'user lister'             => [ static function() { $GLOBALS['identity_caps'][60] = [ 'list_users' ]; }, 'link_required' ],
];
foreach ( [ true, false ] as $authoritative ) {
	foreach ( $refusals as $label => [ $arrange, $outcome ] ) {
		member_reset( $authoritative ); $arrange();
		$out = member_callback();
		identity_assert( str_contains( $out['redirect_url'], 'network_identity=' . $outcome ) && member_unlinked() && [] === $identity_mail && '' === $cookie_value && [] === $identity_password_resets && [] === $identity_sessions_ended, sprintf( 'No %s link for a %s account.', $authoritative ? 'automatic' : 'emailed', $label ) );
	}
}

member_reset(); $identity_actor = 7; $identity_cookie_actor = 7; $identity_session_token = 'cookie-session-seven';
$out = member_callback();
identity_assert( str_contains( $out['redirect_url'], 'network_identity=link_required' ) && member_unlinked() && null === $repo->for_user( 60 ), 'A signed-in member cannot take over another member through the sign-in button.' );

member_reset(); $identities->fail_next_bind = true;
$out = member_callback();
identity_assert( $out instanceof WP_Error && member_unlinked() && [] === $identity_mail, 'An interrupted bind sends no notice and opens no session.' );
member_reset(); $identity_fail_session_reset = true;
$out = member_callback();
identity_assert( $out instanceof WP_Error && member_unlinked() && [] === $identity_mail, 'A link whose old sessions could not be ended is undone, with no notice and no session.' );

// Other addresses: a one-time link to the account address is the proof.
member_reset( false );
[ $state, $csrf ] = identity_begin( $coordinator ); $out = $coordinator->callback( $state, 'code' ); $session = $coordinator->session();
identity_assert( str_ends_with( $out['redirect_url'], '/network/google-onboarding/' ) && 'email_challenge' === $session['phase'] && true === $session['existing_account'] && member_unlinked() && [] === $identity_mail, 'A non-Gmail match asks for an email round trip before linking.' );
$sent = $coordinator->send_email_challenge( $csrf, 'https://example.test' );
identity_assert( true === $sent['success'] && 1 === count( $identity_mail ) && 'member@example.org' === $identity_mail[0][0] && 'Confirm your Google sign-in' === $identity_mail[0][1] && ! str_contains( $identity_mail[0][2], 'member-subject' ), 'The one-time link goes to the account address with no provider details.' );
preg_match( '~verify-email\?token=([A-Za-z0-9_-]+)~', $identity_mail[0][2], $token ); $identity_mail = [];
$browser = $cookie_value; $cookie_value = '';
identity_assert( $coordinator->verify_email( $token[1] ) instanceof WP_Error && member_unlinked(), 'The link only works in the browser that started.' );
$cookie_value = $browser;
$linked = $coordinator->verify_email( $token[1] ); $bound = $repo->find( $issuer, 'member-subject' );
identity_assert( 'signed_in' === $linked['outcome'] && [ 60 ] === $identity_auth_cookies && 'email_challenge' === $bound['email_authority'] && 1 === count( $identity_mail ) && 'Google sign-in connected to your account' === $identity_mail[0][1], 'Opening the link links, notifies and signs in.' );
identity_assert( $coordinator->verify_email( $token[1] ) instanceof WP_Error, 'The link cannot be replayed.' );

member_reset( false ); $fixture_provider->identity['subject'] = 'nobody-subject'; $fixture_provider->identity['email'] = 'nobody@example.org';
member_callback();
identity_assert( 'email_challenge' === $coordinator->session()['phase'] && false === $coordinator->session()['existing_account'], 'A new address keeps the account-creation challenge.' );

member_reset( false ); [ , $token ] = member_challenge(); $identity_users[60]->user_email = 'moved@example.org';
$out = $coordinator->verify_email( $token );
identity_assert( str_contains( $out['redirect_url'], 'network_identity=link_required' ) && member_unlinked() && [] === $identity_mail, 'A link is refused when the account address changed after the email was sent.' );

member_reset( false ); [ , $token ] = member_challenge(); $identity_caps[60] = [ 'manage_options' ];
$out = $coordinator->verify_email( $token );
identity_assert( str_contains( $out['redirect_url'], 'network_identity=link_required' ) && member_unlinked(), 'A link is refused when the account became privileged after the email was sent.' );

member_reset( false ); [ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' ); $identity_caps[60] = [ 'edit_users' ];
identity_assert( identity_error( $coordinator->send_email_challenge( $csrf, 'https://example.test' ), 'google_identity_link_required' ) && [] === $identity_mail, 'No confirmation email is sent once the account stops qualifying.' );

member_reset( false ); [ , $token ] = member_challenge(); $identity_actor = 60; $identity_cookie_actor = 60; $identity_session_token = 'password-session-sixty';
$out = $coordinator->verify_email( $token );
identity_assert( is_array( $out ) && str_contains( $out['redirect_url'], 'network_identity=link_required' ) && null === $repo->find( $issuer, 'member-subject' ) && [] === $identity_mail && [] === $identity_password_resets, 'Signing in with a password before opening the link stops the link before anything changes.' );

member_reset( false ); [ , $token ] = member_challenge(); $identities->fail_next_bind = true;
identity_assert( $coordinator->verify_email( $token ) instanceof WP_Error && member_unlinked() && 'email_challenge' === $coordinator->session()['phase'], 'An interrupted bind spends the link but lets the member ask for another.' );
identity_assert( $coordinator->verify_email( $token ) instanceof WP_Error && member_unlinked(), 'The spent link stays spent after an interrupted bind.' );

// The real completion service, on the catalogue and validator of its own fixtures, with the member's answers stored here.
// Nothing below stubs read(): a pending applicant, an approved member missing a required detail, and a complete one.
$GLOBALS['member_profile'] = []; $GLOBALS['member_catalogue_fails'] = false;
$member_catalogue = new class( $catalogue ) {
	public function __construct( public array $snapshot ) {}
	public function snapshot(): array|WP_Error { return $GLOBALS['member_catalogue_fails'] ? new WP_Error( 'google_identity_unavailable', 'Unavailable.' ) : $this->snapshot; }
	public function is_applicable( $field, $id ): bool { return 60 === $id; }
	public function allows_edit( $field, $context, $id ): bool { return 'profile' === $context && 60 === $id; }
};
$member_adapter = new class( $catalogue ) {
	public function __construct( private array $snapshot ) {}
	public function read_value( $field_id, $owner ): mixed {
		foreach ( $this->snapshot['fields'] as $key => $field ) { if ( $field['source']['field_id'] === $field_id ) { return $GLOBALS['member_profile'][ $key ] ?? ''; } }
		return new WP_Error( 'unexpected', '' );
	}
};
$member_values = new class { public function update_values( $owner, $submitted, $catalogue_revision, $signature ): array { return [ 'success' => true ]; } };
$real_completion = new IARF_Profile_Completion_Service( $member_catalogue, $member_adapter, $profile_value_validator, $member_values );
$coordinator = new IARF_Google_Identity_Coordinator( $config, $txs, $identities, $fixture_provider, $module, $real_completion, $cookie_io, static fn() => $GLOBALS['now'], $mail_budget, $issuance_budget );

// A pending applicant with no required details links: the password and sessions change, the notice goes out, nothing is flagged.
member_reset(); $identity_meta[60]['iarf_approval_status'] = 'pending';
$out = member_callback();
identity_assert( is_array( $out ) && str_contains( $out['redirect_url'], 'network_identity=pending' ) && [] === $identity_auth_cookies && [ 60 ] === $identity_password_resets && [ 60 ] === $identity_sessions_ended && 1 === count( $identity_mail ) && '' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'A pending applicant with no required details links Google: the password and sessions change with a notice, and nothing is flagged.' );

// A pending applicant who must give required details links, and is flagged for them without a completion read.
member_reset(); $identity_meta[60]['iarf_approval_status'] = 'pending'; $settings['required_fields'] = [ 'profile.optional' ];
$out = member_callback();
identity_assert( is_array( $out ) && str_contains( $out['redirect_url'], 'network_identity=pending' ) && [] === $identity_auth_cookies && [ 60 ] === $identity_password_resets && 1 === count( $identity_mail ) && '1' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'A pending applicant who must give required details links Google and is flagged for them after approval.' );

// An approved member missing a required detail links, then is asked for it before any session starts.
member_reset(); $settings['required_fields'] = [ 'profile.optional' ];
$out = member_callback();
identity_assert( is_array( $out ) && 'completion_required' === $out['outcome'] && [] === $identity_auth_cookies && [ 60 ] === $identity_password_resets && 1 === count( $identity_mail ) && '1' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'An approved member missing a required detail links Google, then is asked for it before signing in.' );

// A complete approved member links and signs in, with nothing to give.
member_reset(); $settings['required_fields'] = [ 'profile.optional' ]; $GLOBALS['member_profile'] = [ 'profile.optional' => 'Answered' ];
$out = member_callback();
identity_assert( is_array( $out ) && 'signed_in' === $out['outcome'] && [ 60 ] === $identity_auth_cookies && [ 60 ] === $identity_password_resets && 1 === count( $identity_mail ) && '' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'A complete approved member links Google and signs in with a notice.' );
$GLOBALS['member_profile'] = [];

// If the required details cannot be read, the link is undone before the password changes: no notice, no session.
member_reset(); $settings['required_fields'] = [ 'profile.optional' ]; $GLOBALS['member_catalogue_fails'] = true;
$out = member_callback();
identity_assert( $out instanceof WP_Error && member_unlinked() && [] === $identity_password_resets && [] === $identity_sessions_ended && [] === $identity_mail && '' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'When the required details cannot be read, the link is undone and the password and sessions are kept.' );
$GLOBALS['member_catalogue_fails'] = false;

// A pending applicant whose old sessions cannot be ended keeps the password, and the flag this link set is removed again.
member_reset(); $identity_meta[60]['iarf_approval_status'] = 'pending'; $settings['required_fields'] = [ 'profile.optional' ]; $identity_fail_session_reset = true;
$out = member_callback();
identity_assert( $out instanceof WP_Error && member_unlinked() && [] === $identity_password_resets && [] === $identity_mail && '' === get_user_meta( 60, IARF_Profile_Completion_Service::MARKER, true ), 'A pending applicant whose sessions cannot be ended keeps the password, and the required-details flag is removed.' );

// A pending applicant whose link cannot be stored keeps the password and the sessions.
member_reset(); $identity_meta[60]['iarf_approval_status'] = 'pending'; $identities->fail_next_bind = true;
$out = member_callback();
identity_assert( $out instanceof WP_Error && member_unlinked() && [] === $identity_password_resets && [] === $identity_sessions_ended && [] === $identity_mail, 'A pending applicant whose link cannot be stored keeps the password and the sessions.' );

// A sign-in a visitor abandoned belongs to nobody: when the member opens settings, their own link replaces it and they can disconnect.
member_reset(); $identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = '';
identity_begin( $coordinator );
$identity_cookie_actor = 60; $identity_session_token = 'member-60-session'; $identity_actor = 60;
$own = $coordinator->session();
identity_assert( is_array( $own ) && 'authorization' === $own['phase'] && false === $own['connected'], 'Settings open a link for the member in place of a sign-in a visitor left open.' );
$disconnect = $coordinator->unlink( 'member-password', 'fixture-rest-nonce', $own['csrf_nonce'] );
identity_assert( is_array( $disconnect ) && true === ( $disconnect['success'] ?? null ), 'A member can disconnect after an abandoned sign-in.' );

// A connection from settings always returns to settings with its outcome, whichever way it ends.
$settings_return = 'https://example.test/network/members/me/settings?google_connection=';
$connect_from_settings = static function () use ( $coordinator ): string {
	$bootstrap = $coordinator->session();
	$link = $coordinator->link( 'member-password', 'fixture-rest-nonce', $bootstrap['csrf_nonce'], 'https://example.test' );
	parse_str( (string) parse_url( $link['redirect_url'], PHP_URL_QUERY ), $q );
	return $q['state'];
};
member_reset(); $identity_cookie_actor = 60; $identity_session_token = 'member-60-session'; $identity_actor = 60;
identity_assert( $coordinator->callback( $connect_from_settings(), '', 'access_denied' )['redirect_url'] === $settings_return . 'cancelled' && null === $repo->find( $issuer, 'member-subject' ), 'Cancelling a connection at Google returns to settings as cancelled.' );
$connected = $coordinator->callback( $connect_from_settings(), 'member-code' );
identity_assert( is_array( $connected ) && $connected['redirect_url'] === $settings_return . 'connected' && 60 === $repo->find( $issuer, 'member-subject' )['user_id'] && [] === $identity_password_resets, 'A connection from settings binds the Google account and returns to settings as connected.' );
member_reset(); $identity_cookie_actor = 60; $identity_session_token = 'member-60-session'; $identity_actor = 60;
$repo->bind( 61, $issuer, 'member-subject', 'local_reauth' );
identity_assert( $coordinator->callback( $connect_from_settings(), 'member-code' )['redirect_url'] === $settings_return . 'used_elsewhere' && 61 === $repo->find( $issuer, 'member-subject' )['user_id'], 'A Google account held by another member returns to settings as used elsewhere, and stays with that member.' );
member_reset(); $identity_cookie_actor = 60; $identity_session_token = 'member-60-session'; $identity_actor = 60;
$fixture_provider->fail = true;
identity_assert( $coordinator->callback( $connect_from_settings(), 'member-code' )['redirect_url'] === $settings_return . 'failed' && null === $repo->find( $issuer, 'member-subject' ), 'A failed exchange from settings returns to settings as failed.' );

// Signing in returns the member to the page they asked for, on this site, and the session is remembered as "Remember me" does.
$wanted = 'https://example.test/network/members/me/settings?tab=notifications';
member_reset();
$start = $coordinator->start( 'signin', '', $wanted );
parse_str( (string) parse_url( $start['redirect_url'], PHP_URL_QUERY ), $q );
identity_assert( ! str_contains( rawurldecode( $start['redirect_url'] ), 'members/me/settings' ), 'The wanted page never goes to Google.' );
$identity_auth_remember = [];
$signed_in = $coordinator->callback( $q['state'], 'member-code' );
identity_assert( is_array( $signed_in ) && $wanted === $signed_in['redirect_url'] && [ 60 ] === $identity_auth_cookies && [ true ] === $identity_auth_remember, 'A Google sign-in returns to the wanted page on this site and remembers the session.' );

// A wanted page on another site is dropped, and the sign-in goes to the home page.
member_reset();
$start = $coordinator->start( 'signin', '', 'https://evil.example/phish' );
parse_str( (string) parse_url( $start['redirect_url'], PHP_URL_QUERY ), $q );
$identity_auth_remember = [];
$elsewhere = $coordinator->callback( $q['state'], 'member-code' );
identity_assert( is_array( $elsewhere ) && 'https://example.test/network/' === $elsewhere['redirect_url'] && [ 60 ] === $identity_auth_cookies, 'A wanted page on another site is dropped and the sign-in goes home.' );

// Another wanted page starts a new sign-in, so the first page cannot come back with the second sign-in.
member_reset();
$first = $coordinator->start( 'signin', '', 'https://example.test/network/members/me/settings' );
parse_str( (string) parse_url( $first['redirect_url'], PHP_URL_QUERY ), $first_q );
$second = $coordinator->start( 'signin', '', 'https://example.test/network/groups/' );
parse_str( (string) parse_url( $second['redirect_url'], PHP_URL_QUERY ), $second_q );
identity_assert( $first_q['state'] !== $second_q['state'], 'A sign-in for another wanted page starts a new transaction.' );
$identity_auth_remember = [];
$back = $coordinator->callback( $second_q['state'], 'member-code' );
identity_assert( is_array( $back ) && 'https://example.test/network/groups/' === $back['redirect_url'], 'The latest sign-in returns to its own page.' );

printf( "Google existing-member link fixtures passed (%d assertions).\n", $passes );
