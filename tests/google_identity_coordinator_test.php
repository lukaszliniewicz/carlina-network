<?php
declare( strict_types = 1 );

/** Synthetic WordPress/browser/provider coordinator, with real encrypted CAS state/compiler. */
function get_current_user_id(): int { return $GLOBALS['identity_actor'] ?? 0; }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function wp_validate_auth_cookie( $cookie = '', $scheme = '' ): int { return $GLOBALS['identity_cookie_actor'] ?? 0; }
function wp_get_session_token(): string { return $GLOBALS['identity_session_token'] ?? ''; }
function wp_salt( $scheme ): string { return str_repeat( 'synthetic-salt-', 8 ); }
function wp_verify_nonce( $nonce, $action ): bool { return 'fixture-rest-nonce' === $nonce && 'wp_rest' === $action; }
function wp_check_password( $password, $hash, $id = null ): bool { return hash_equals( $hash, hash( 'sha256', $password ) ); }
function get_userdata( $id ): object|false { return $GLOBALS['identity_users'][ $id ] ?? false; }
function get_transient( $key ) { $item = $GLOBALS['transients'][ $key ] ?? null; return null !== $item && $item[1] > $GLOBALS['now'] ? $item[0] : false; }
function set_transient( $key, $value, $ttl ): bool { $GLOBALS['transients'][ $key ] = [ $value, $GLOBALS['now'] + $ttl ]; return true; }
function delete_transient( $key ): bool { unset( $GLOBALS['transients'][ $key ] ); return true; }
function get_user_by( $kind, $value ): object|false { foreach ( $GLOBALS['identity_users'] ?? [] as $u ) { if ( ( 'login' === $kind ? $u->user_login : $u->user_email ) === $value ) { return $u; } } return false; }
function email_exists( $email ): int|false { foreach ( $GLOBALS['identity_users'] ?? [] as $u ) { if ( 0 === strcasecmp( $u->user_email, $email ) ) { return $u->ID; } } return false; }
function get_user_meta( $id, $key = '', $single = false ): mixed { return $GLOBALS['identity_meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ): void { $GLOBALS['identity_meta'][ $id ][ $key ] = $value; }
function delete_user_meta( $id, $key ): void { unset( $GLOBALS['identity_meta'][ $id ][ $key ] ); }
function iarf_user_approval_status( $id ): string { return $GLOBALS['identity_meta'][ $id ]['iarf_approval_status'] ?? 'approved'; }
function user_can( $id, $cap ): bool { return in_array( $cap, $GLOBALS['identity_caps'][ $id ] ?? [], true ); }
function iarf_user_is_site_administrator( $id ): bool { return user_can( $id, 'manage_options' ) || user_can( $id, 'bp_moderate' ) || in_array( $id, $GLOBALS['identity_super_admins'] ?? [], true ); }
// As security-core.php: the session cookie of a pending or suspended account proves no member (IARF_Session_Cookie_Rule).
function iarf_user_is_approved( $id ): bool { return (int) $id > 0 && ( iarf_user_is_site_administrator( (int) $id ) || 'approved' === iarf_user_approval_status( (int) $id ) ); }
function wp_generate_password( $length = 12, $special = true, $extra = false ): string { return bin2hex( random_bytes( intdiv( $length, 2 ) ) ); }
function wp_set_password( $password, $id ): void { $GLOBALS['identity_users'][ $id ]->user_pass = hash( 'sha256', $password ); $GLOBALS['identity_password_resets'][] = $id; }
final class WP_Session_Tokens { public static function get_instance( $id ): object { return new class( (int) $id ) { public function __construct( private int $id ) {} public function destroy_all(): void { if ( $GLOBALS['identity_fail_session_reset'] ?? false ) { throw new RuntimeException( 'fixture session store down' ); } $GLOBALS['identity_sessions_ended'][] = $this->id; } }; } }
final class WP_Application_Passwords { public static function delete_all_application_passwords( $id ): int { $GLOBALS['identity_app_passwords_revoked'][] = $id; return 0; } }
if ( ! function_exists( '__' ) ) { function __( $text, $domain = 'default' ): string { $prefixes = [ 'pl_PL' => '[pl]', 'en_US' => '' ]; $effective = class_exists( 'IARF_Mail_Locale', false ) ? ( IARF_Mail_Locale::active_locale() ?? ( $GLOBALS['identity_locale'] ?? 'en_US' ) ) : ( $GLOBALS['identity_locale'] ?? 'en_US' ); return ( $prefixes[ $effective ] ?? '' ) . $text; } }
function get_locale(): string { return $GLOBALS['identity_locale'] ?? 'en_US'; }
function get_available_languages(): array { return [ 'pl_PL', 'de_DE_formal' ]; }
function switch_to_locale( $locale ): bool { $GLOBALS['identity_locale_stack'][] = $GLOBALS['identity_locale'] ?? 'en_US'; $GLOBALS['identity_locale'] = (string) $locale; return true; }
function restore_previous_locale(): void { if ( ! isset( $GLOBALS['identity_locale_stack'] ) || ! is_array( $GLOBALS['identity_locale_stack'] ) ) { $GLOBALS['identity_locale_stack'] = []; } $previous = array_pop( $GLOBALS['identity_locale_stack'] ); if ( is_string( $previous ) ) { $GLOBALS['identity_locale'] = $previous; } }
function wp_set_current_user( $id ): void { $GLOBALS['identity_actor'] = $id; $GLOBALS['identity_actor_events'][] = $id; }
function wp_set_auth_cookie( $id, $remember = false, $secure = true ): void { $GLOBALS['identity_auth_cookies'][] = $id; $GLOBALS['identity_auth_remember'][] = (bool) $remember; }
// WordPress's rule for same-site destinations: a path on this site or an address on example.test, anything else falls back.
function wp_validate_redirect( string $location, string $fallback = '' ): string { $host = parse_url( $location, PHP_URL_HOST ); return ( str_starts_with( $location, '/' ) && ! str_starts_with( $location, '//' ) ) || 'example.test' === $host ? $location : $fallback; }
function is_ssl(): bool { return true; }
function home_url( $path ): string { return 'https://example.test' . $path; }
function rest_url( $path ): string { return 'https://example.test/wp-json/' . $path; }
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( 'add_query_arg' ) ) { function add_query_arg( ...$a ): string { [ $params, $url ] = is_array( $a[0] ) ? [ $a[0], $a[1] ] : [ [ $a[0] => $a[1] ], $a[2] ]; $pairs = []; foreach ( $params as $k => $v ) { $pairs[] = $k . '=' . $v; } return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . implode( '&', $pairs ); } }
// The theme moves the login page; notices must follow wp_login_url(), not a hard-coded wp-login.php.
if ( ! function_exists( 'wp_login_url' ) ) { function wp_login_url( $redirect = '' ): string { $url = 'https://example.test/login/'; return '' === $redirect ? $url : add_query_arg( 'redirect_to', rawurlencode( $redirect ), $url ); } }
function get_bloginfo( $key ): string { return 'Synthetic Network'; }
function wp_mail( $email, $subject, $body ): bool { $GLOBALS['identity_mail'][] = [ $email, $subject, $body, class_exists( 'IARF_Mail_Locale', false ) ? IARF_Mail_Locale::active_locale() : null ]; return true; }
final class IARF_Profile_Completion_Gate { public static array $cleared = []; public static function clear_decision( int $owner ): void { self::$cleared[] = $owner; } }
if ( ! function_exists( 'iarf_network_name' ) ) { eval( "function iarf_network_name(): string { return 'IARF Network'; }" ); }
require __DIR__ . '/google_identity_storage_test.php';
require __DIR__ . '/registration_answer_validator_test.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-session-cookie-rule.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/client-address.php';
// Declared after the answer validator above has loaded, which must not see them.
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); } }
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $hook, $value, ...$args ) { return $value; } }
$identity_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/';
foreach ( [ 'registration-context-compiler', 'profile-completion-service', 'google-identity-coordinator', 'identity-presentation' ] as $name ) { require $identity_root . 'class-' . $name . '.php'; }
$passes = 0; $settings = IARF_Google_Identity_Configuration::defaults(); $settings['enabled'] = true;
$settings['apply_to_existing'] = false;
$urls = [ 'site' => 'https://example.test/', 'start' => 'https://example.test/start', 'callback' => 'https://example.test/callback' ];
$local = [ 'composition' => registration_answer_form(), 'catalogue' => $catalogue, 'registry' => $registry, 'prospective_member_types' => [], 'configuration_revision' => str_repeat( 'c', 64 ) ];
$cookie_value = ''; $cookie_writes = []; $now = 2000;
$cookie_io = static function( $op, $value, $expiry ) { if ( 'read' === $op ) { return $GLOBALS['cookie_value']; } $GLOBALS['cookie_value'] = $value; $GLOBALS['cookie_writes'][] = [ $value, $expiry ]; return true; };
$tx_db = new IdentityOptionsFixture(); $identity_db = new IdentityOptionsFixture();
$txs = new IARF_Google_Identity_Transaction_Store( $tx_db, static fn() => wp_salt( 'auth' ), static fn() => $GLOBALS['now'] );
$repo = new IARF_External_Identity_Repository( $identity_db );
$identities = new class( $repo ) { public bool $fail_next_bind = false; public function __construct( private $repo ) {} public function ensure_schema(): bool { return true; } public function with_subject_lock( ...$args ): mixed { return $this->repo->with_subject_lock( ...$args ); } public function find( $issuer, $subject ): mixed { return $this->repo->find( $issuer, $subject ); } public function for_user( $id ): mixed { return $this->repo->for_user( $id ); } public function bind( ...$args ): mixed { if ( $this->fail_next_bind ) { $this->fail_next_bind = false; return new WP_Error( 'google_identity_unavailable', 'fixture bind interrupted', [ 'status' => 503 ] ); } return $this->repo->bind( ...$args ); } public function unlink( ...$args ): mixed { return $this->repo->unlink( ...$args ); } };
$fixture_provider = new class { public int $exchanges = 0; public array $identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'new-subject', 'email' => 'new@gmail.com', 'email_authoritative' => true, 'display_name' => 'Synthetic' ]; public $during_exchange = null; public bool $fail = false; public function authorization_url( $state, $nonce, $verifier ): string { return 'https://accounts.google.com/o/oauth2/v2/auth?state=' . $state; } public function exchange( $code, $nonce, $verifier ): array|WP_Error { ++$this->exchanges; if ( null !== $this->during_exchange ) { $call = $this->during_exchange; $this->during_exchange = null; $call(); } return $this->fail ? new WP_Error( 'private-provider', 'PRIVATE TOKEN DETAIL' ) : $this->identity; } };
$forms = new class { public function read_submission_context(): array { return $GLOBALS['local']; } };
$registration = new class { public array $calls = []; public bool $uncertain = true; public string $approval = 'pending'; public bool $forged_provenance = false; public function submit_federated( $answers, $revision, $key, $account, $required ): array|WP_Error { $this->calls[] = func_get_args(); if ( $this->uncertain ) { return new WP_Error( 'registration_unavailable', 'retry', [ 'status' => 503 ] ); } $u = (object) [ 'ID' => 41, 'user_login' => $account['username'], 'user_email' => $account['email'], 'user_pass' => hash( 'sha256', $account['password'] ) ]; $GLOBALS['identity_users'][41] = $u; $GLOBALS['identity_meta'][41] = [ 'iarf_registration_attempt' => $this->forged_provenance ? 'unrelated' : hash_hmac( 'sha256', 'registration|' . $key, wp_salt( 'auth' ) ), 'iarf_registration_schema_revision' => $revision, 'iarf_registration_incomplete' => '0', 'iarf_approval_status' => $this->approval ]; return [ 'success' => true, 'approval_mode' => 'pending' === $this->approval ? 'manual' : 'automatic' ]; } };
$module = new class( $forms, $registration ) { public function __construct( private $forms, private $registration ) {} public function forms(): object { return $this->forms; } public function registration(): object { return $this->registration; } };
$completion_fixture = new class { public array $missing = []; public array $calls = []; public int $writes = 0; public $during_complete = null; public ?WP_Error $completion_error = null; public bool $throw_complete = false; public ?array $schema = null; public function read( $owner, $keys ): array { $this->calls[] = [ $owner, $keys ]; return [ 'schema' => $this->schema, 'fields' => [], 'answers' => [], 'missing' => $this->missing, 'context_revision' => str_repeat( 'c', 64 ), 'catalogue_revision' => str_repeat( 'd', 64 ), 'native_signature' => str_repeat( 'e', 64 ) ]; } public function complete( $owner, $keys, $answers, $revision ): array|WP_Error { ++$this->writes; if ( null !== $this->during_complete ) { $callback = $this->during_complete; $this->during_complete = null; $callback(); } if ( $this->throw_complete || str_repeat( 'c', 64 ) !== $revision ) { throw new RuntimeException(); } if ( null !== $this->completion_error ) { return $this->completion_error; } $this->missing = []; delete_user_meta( $owner, IARF_Profile_Completion_Service::MARKER ); return [ 'success' => true ]; } };
$mail_budget = new class { public int $count = 0; public function acquire( $email, $ip ): true|WP_Error { return ++$this->count <= 5 ? true : new WP_Error( 'google_identity_rate_limited', '', [ 'status' => 429 ] ); } };
$issuance_budget = new class { public int $count = 0; public bool $deny = false; public array $addresses = []; public function acquire( $ip ): true|WP_Error { ++$this->count; $this->addresses[] = $ip; return $this->deny ? new WP_Error( 'google_identity_rate_limited', '', [ 'status' => 429 ] ) : true; } };
$coordinator = new IARF_Google_Identity_Coordinator( $config, $txs, $identities, $fixture_provider, $module, $completion_fixture, $cookie_io, static fn() => $GLOBALS['now'], $mail_budget, $issuance_budget );
$identity_users = []; $identity_meta = []; $identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $identity_auth_cookies = []; $identity_mail = [];
identity_assert( $coordinator->session() instanceof WP_Error && [] === $tx_db->rows, 'Anonymous session cannot create bootstrap rows.' );
function identity_begin( $coordinator ): array { $start = $coordinator->start(); if ( ! is_array( $start ) ) { throw new RuntimeException( 'start failed' ); } parse_str( parse_url( $start['redirect_url'], PHP_URL_QUERY ), $q ); return [ $q['state'], $coordinator->session()['csrf_nonce'] ]; }
$_SERVER['REMOTE_ADDR'] = '192.0.2.45'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
$address_method = new ReflectionMethod($coordinator, 'server_address');
foreach (['2001:db8::1' => '2001:db8::1', 'not-an-ip' => ''] as $address => $expected) {
    $_SERVER['REMOTE_ADDR'] = $address;
    identity_assert($address_method->invoke($coordinator) === $expected, 'Server address admission preserves valid IPv6 and rejects malformed input.');
}
$_SERVER['REMOTE_ADDR'] = ['forged'];
identity_assert($address_method->invoke($coordinator) === '', 'Array-valued server address is rejected without using forwarded headers.');
// Behind a trusted proxy the budgets count the client the proxy appended; a forged entry to its left never counts.
define( 'IARF_TRUSTED_PROXIES', [ '10.0.0.1' ] );
$_SERVER['REMOTE_ADDR'] = '10.0.0.1'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99, 198.51.100.23';
identity_assert($address_method->invoke($coordinator) === '198.51.100.23', 'Behind a trusted proxy the Google budgets count the client the proxy appended, not a forged entry.');
$_SERVER['REMOTE_ADDR'] = '192.0.2.45'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
identity_assert($address_method->invoke($coordinator) === '192.0.2.45', 'A direct visitor with a forged header is counted at REMOTE_ADDR, even while a proxy is trusted.');
$_SERVER['REMOTE_ADDR'] = '192.0.2.45';
[ $state, $csrf ] = identity_begin( $coordinator );
$parts = explode( '.', $cookie_value ); $before_reuse = $txs->read( $parts[0], $parts[1] ); $before_budget = $issuance_budget->count;
for ( $i = 0; $i < 35; ++$i ) { $reuse = $coordinator->start(); }
identity_assert( is_array( $reuse ) && 1 === count( $tx_db->rows ) && $before_budget === $issuance_budget->count && $before_reuse === $txs->read( $parts[0], $parts[1] ), 'Valid signin authorization reuses state without new budget, row, cookie or TTL extension.' );
identity_assert( [ '192.0.2.45' ] === $issuance_budget->addresses, 'Issuance uses only server REMOTE_ADDR and ignores forwarded/client IP.' );
identity_assert( 1 === count( $tx_db->rows ) && count( explode( '.', $cookie_value ) ) === 2, 'Start creates one browser-bound encrypted state.' );
identity_assert( $coordinator->send_email_challenge( 'wrong' ) instanceof WP_Error && [] === $identity_mail, 'Mutation nonce failure cannot send email.' );
identity_assert( $coordinator->send_email_challenge( $csrf, 'https://evil.test' ) instanceof WP_Error && [] === $identity_mail, 'Cross-origin mutation cannot send email.' );
$fixture_provider->during_exchange = static function() use ( $coordinator, $state ) { $result = $coordinator->callback( $state, 'replay' ); identity_assert( identity_error( $result, 'google_identity_conflict' ), 'Concurrent callback cannot consume/exchange in-flight state.' ); };
$cb = $coordinator->callback( $state, 'code' );
identity_assert( 1 === $fixture_provider->exchanges && $cb['redirect_url'] === 'https://example.test/network/google-onboarding/', 'Callback claims exchange before provider and enters enrollment.' );
$session = $coordinator->session();
identity_assert( 'enrollment' === $session['phase'] && [ 'email', 'display_name' ] === array_keys( $session['identity'] ) && ! str_contains( json_encode( $session ), 'password' ) && ! str_contains( json_encode( $session ), 'subject' ), 'Public session excludes credentials/tokens/subject.' );
// The form after Google says who will see each answer, as the ordinary sign-up form does.
if ( ! function_exists( 'bp_xprofile_fullname_field_id' ) ) { function bp_xprofile_fullname_field_id(): int { return 1; } }
if ( ! function_exists( 'bp_is_active' ) ) { function bp_is_active( $component ): bool { return true; } }
$level_settings = new ReflectionProperty( IARF_Profile_Visibility::class, 'fields' );
$level_settings->setValue( null, array_fill_keys( array_map( static fn( array $field ): int => $field['source']['field_id'], array_values( $catalogue['fields'] ) ), [ 'default' => 'loggedin', 'allow_custom' => 'disabled' ] ) );
$levels = (array) ( $coordinator->session()['schema']['field_visibility'] ?? [] ); $profile_items = [];
foreach ( $session['schema']['sections'] as $section ) { foreach ( $section['items'] as $item ) { if ( 'profile' === $item['kind'] && 1 !== $catalogue['fields'][ $item['key'] ]['source']['field_id'] ) { $profile_items[ $item['id'] ] = [ 'level' => 'loggedin', 'can_change' => false ]; } } }
identity_assert( [] !== $profile_items && $profile_items === $levels, 'The enrolment form carries the level of every profile answer.' );
$level_settings->setValue( null, null );
identity_assert( $coordinator->callback( $state, 'code' ) instanceof WP_Error && 1 === $fixture_provider->exchanges, 'Finished authorization callback is not exchanged again.' );
$answers = registration_answer_valid_input(); foreach ( registration_answer_account_items() as $item ) { unset( $answers[ $item['id'] ] ); }
identity_assert( $coordinator->enroll( $answers + [ 'signup-password' => 'FORGED' ], $session['context_revision'], $csrf ) instanceof WP_Error && [] === $registration->calls, 'Forged enrollment credentials reject before journal submission.' );
$uncertain = $coordinator->enroll( $answers, $session['context_revision'], $csrf ); identity_assert( $uncertain instanceof WP_Error && 'submitting' === $coordinator->session()['phase'], 'Uncertain registration retains immutable submitting state.' );
$saved_parts = explode( '.', $cookie_value ); $saved_state = $txs->read( $saved_parts[0], $saved_parts[1] ); $previous_required = $settings['required_fields']; $settings['required_fields'] = [ 'profile.optional' ];
$locked_session = $coordinator->session();
identity_assert( $saved_state['submission']['context_revision'] === $locked_session['context_revision'] && $saved_state['submission']['answers'] === get_object_vars( $locked_session['answers'] ), 'Submitting session retains server-recorded exact answers/revision even when fresh rendering context changes.' );
$settings['required_fields'] = $previous_required;
$different = $answers; $different['display-label-item'] = 'Other'; identity_assert( identity_error( $coordinator->enroll( $different, $session['context_revision'], $csrf ), 'google_identity_conflict' ) && 1 === count( $registration->calls ), 'Different uncertain retry rejects before resubmission.' );
$registration->uncertain = false; $pending = $coordinator->enroll( $answers, $session['context_revision'], $csrf );
identity_assert( 'https://example.test/login/?network_identity=pending' === $pending['redirect_url'] && [] === $identity_auth_cookies && '' === $cookie_value, 'Pending new account binds but receives no community session.' );
identity_assert( $registration->calls[0] === $registration->calls[1] && strlen( $registration->calls[0][3]['password'] ) === 64, 'Exact uncertain retries retain credentials/body/key.' );
$binding = $repo->find( 'https://accounts.google.com', 'new-subject' ); identity_assert( 41 === $binding['user_id'], 'New binding verified registration provenance and identity email.' );
$fixture_provider->identity['subject'] = 'matching-email-unbound'; $fixture_provider->identity['email'] = $identity_users[41]->user_email;
[ $state, $csrf ] = identity_begin( $coordinator ); $matched = $coordinator->callback( $state, 'code' ); identity_assert( str_contains( $matched['redirect_url'], 'linked_elsewhere' ) && [] === $identity_auth_cookies && [] === $identity_mail && null === $repo->find( 'https://accounts.google.com', 'matching-email-unbound' ), 'Matching verified Gmail on an account linked to another Google login never merges, mails or opens a session.' );
$identity_users[7] = (object) [ 'ID' => 7, 'user_login' => 'existing', 'user_email' => 'existing@example.test', 'user_pass' => hash( 'sha256', 'local-password' ) ]; $identity_actor = 7; $identity_cookie_actor = 0; $identity_session_token = '';
identity_assert( $coordinator->session() instanceof WP_Error && $coordinator->start() instanceof WP_Error && '' === $cookie_value, 'Application Password actor cannot create a link bootstrap or ordinary-cookie refresh.' );
$identity_cookie_actor = 7; $identity_session_token = 'cookie-session-seven'; $bootstrap = $coordinator->session(); $csrf = $bootstrap['csrf_nonce'];
identity_assert( 'authorization' === $bootstrap['phase'] && null === $bootstrap['identity'], 'COOKIE actor gets proof-only bootstrap session.' );
identity_assert( identity_error( $coordinator->link( 'wrong', 'fixture-rest-nonce', $csrf ), 'google_identity_local_proof_required' ), 'Wrong local password rejects linking.' );
// Linking counts wrong passwords with the account's other proofs: five in fifteen minutes pause them all.
foreach ( range( 1, 4 ) as $wrong_attempt ) {
	identity_assert( identity_error( $coordinator->link( 'wrong', 'fixture-rest-nonce', $csrf ), 'google_identity_local_proof_required' ), "Wrong local password {$wrong_attempt} rejects linking." );
}
identity_assert( identity_error( $coordinator->link( 'local-password', 'fixture-rest-nonce', $csrf ), 'account_proof_rate_limited' ), 'After five wrong passwords the right one waits for the window to pass.' );
delete_transient( 'iarf_account_proof_failures_7' );
$link = $coordinator->link( 'local-password', 'fixture-rest-nonce', $csrf, 'https://example.test' ); parse_str( parse_url( $link['redirect_url'], PHP_URL_QUERY ), $q );
$fixture_provider->identity['subject'] = 'existing-linked-subject'; $fixture_provider->identity['email'] = 'third-party@example.test'; $fixture_provider->identity['email_authoritative'] = false;
$identity_actor = 0; // REST callbacks have no wp_rest nonce; explicit cookie validation must still work.
$identity_meta[7]['locale'] = 'pl_PL';
$linked = $coordinator->callback( $q['state'], 'link-code' );
identity_assert( is_array( $linked ) && 7 === $repo->find( 'https://accounts.google.com', 'existing-linked-subject' )['user_id'] && 'local_reauth' === $repo->find( 'https://accounts.google.com', 'existing-linked-subject' )['email_authority'], 'Explicit same-cookie proof binds even when REST actor is cleared.' );
identity_assert( 1 === count( $identity_mail ) && 'existing@example.test' === $identity_mail[0][0] && '[pl]Google sign-in connected to your account' === $identity_mail[0][1] && 'pl_PL' === $identity_mail[0][3] && str_contains( $identity_mail[0][2], '[pl]Hello' ) && str_contains( $identity_mail[0][2], 'third-party@example.test' ) && ! str_contains( $identity_mail[0][2], 'existing-linked-subject' ), 'A settings link tells the account address once, naming the Google email but never the subject, in the account language.' );
$identity_mail = [];
$identity_actor = 7; $bootstrap = $coordinator->session(); $csrf = $bootstrap['csrf_nonce'];
identity_assert( $bootstrap['connected'] && null === $bootstrap['identity'] && ! str_contains( json_encode( $bootstrap ), 'existing-linked-subject' ), 'Connected status projects only own-cookie binding presence without subject/email.' );
identity_assert( $coordinator->unlink( 'wrong', 'fixture-rest-nonce', $csrf ) instanceof WP_Error && null !== $repo->for_user( 7 ), 'Unlink needs a working local password.' );
identity_assert( $coordinator->unlink( 'local-password', 'fixture-rest-nonce', $csrf )['success'] && null === $repo->for_user( 7 ), 'Recent password proof unlinks only owned binding.' );
$bootstrap = $coordinator->session(); $link = $coordinator->link( 'local-password', 'fixture-rest-nonce', $bootstrap['csrf_nonce'] ); parse_str( parse_url( $link['redirect_url'], PHP_URL_QUERY ), $q ); $now += 601;
identity_assert( 'https://example.test/network/members/me/settings?google_connection=failed' === $coordinator->callback( $q['state'], 'stale-code' )['redirect_url'] && null === $repo->for_user( 7 ), 'Stale link proof/authorization expires without binding and the settings page says so.' );
$cookie_value = ''; $identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $identity_auth_cookies = [];
$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'third-party-new', 'email' => 'new-third-party@example.test', 'email_authoritative' => false, 'display_name' => '' ];
[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' );
identity_assert( 'email_challenge' === $coordinator->session()['phase'] && [] === $identity_mail && [] === $identity_auth_cookies, 'Non-authoritative email requires explicit same-browser challenge without mail/account/session.' );
identity_assert( $coordinator->enroll( $answers, str_repeat( 'a', 64 ), $csrf ) instanceof WP_Error, 'Email challenge cannot skip to enrollment.' );
$sent = $coordinator->send_email_challenge( $csrf, 'https://example.test' ); preg_match( '~https://example\.test/wp-json/iarf/v1/identity/google/verify-email\?token=([A-Za-z0-9_-]+)~', $identity_mail[0][2], $token );
identity_assert( $sent['success'] && 1 === count( $identity_mail ) && ! str_contains( $identity_mail[0][2], 'subject' ) && ! str_contains( $identity_mail[0][2], 'password' ), 'Explicit send has fixed same-site challenge and no provider credentials.' );
$now += 600; identity_assert( $coordinator->verify_email( $token[1] ) instanceof WP_Error, 'Email challenge expires at exact ten-minute boundary.' );
$coordinator->send_email_challenge( $csrf ); preg_match( '~https://example\.test/wp-json/iarf/v1/identity/google/verify-email\?token=([A-Za-z0-9_-]+)~', $identity_mail[1][2], $token );
$wrong_browser = $cookie_value; $cookie_value = ''; identity_assert( $coordinator->verify_email( $token[1] ) instanceof WP_Error, 'Email verification requires same browser.' ); $cookie_value = $wrong_browser;
$verified = $coordinator->verify_email( $token[1] ); identity_assert( is_array( $verified ) && 'enrollment' === $coordinator->session()['phase'] && [] === $identity_auth_cookies, 'One-time email verification enters enrollment without account/session.' );
$replayed = $coordinator->verify_email( $token[1] ); identity_assert( is_array( $replayed ) && str_ends_with( $replayed['redirect_url'], '/network/google-onboarding/' ) && 'enrollment' === $coordinator->session()['phase'] && [] === $identity_auth_cookies, 'A second opening in the same browser returns to the form and changes nothing.' );
$same_browser = $cookie_value; $cookie_value = ''; identity_assert( $coordinator->verify_email( $token[1] ) instanceof WP_Error, 'Another browser still cannot use a spent link.' ); $cookie_value = $same_browser;
$fixture_provider->identity['subject'] = 'another-third-party'; $fixture_provider->identity['email'] = 'rate@example.test';
[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' );
for ( $i = 0; $i < 4; ++$i ) { $coordinator->send_email_challenge( $csrf ); }
identity_assert( identity_error( $coordinator->send_email_challenge( $csrf ), 'google_identity_rate_limited' ) && 5 === count( $identity_mail ), 'Explicit challenges stop at fixed rate budget.' );
$repo->bind( 7, 'https://accounts.google.com', 'approved-existing', 'local_reauth' ); $fixture_provider->identity['subject'] = 'approved-existing'; $fixture_provider->identity['email'] = 'changed-google-email@example.test';
$settings['apply_to_existing'] = true; $settings['required_fields'] = [ 'profile.optional' ]; $completion_fixture->missing = [ 'profile.optional' ];
[ $state, $csrf ] = identity_begin( $coordinator ); $restricted = $coordinator->callback( $state, 'code' );
identity_assert( 'completion_required' === $restricted['outcome'] && 'completion' === $coordinator->session()['phase'] && [] === $identity_auth_cookies && '1' === get_user_meta( 7, IARF_Profile_Completion_Service::MARKER, true ), 'Existing opted-in missing requirements get restricted completion and marker.' );
// The completion form reads in the member's language: labels translated after the revision hash, values and revisions kept.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-label-localiser.php';
if ( ! function_exists( 'determine_locale' ) ) { function determine_locale(): string { return $GLOBALS['identity_locale'] ?? 'en_US'; } }
$GLOBALS['profile_foundation_filters']['iarf_site_text'] = static fn( $value, $group = '', $format = '', $language = '' ) => 'pl' === $language ? ( [ 'Country' => 'Kraj', 'Your profile' => 'Twój profil', 'Japan' => 'Japonia' ][ $value ] ?? $value ) : $value;
$completion_fixture->schema = [ 'schema_version' => 2, 'form_key' => 'main', 'title' => 'Your profile', 'description' => '', 'revision' => str_repeat( 'a', 64 ), 'catalogue_revision' => str_repeat( 'd', 64 ), 'sections' => [ [ 'id' => 'completion-required', 'title' => 'Your profile', 'description' => '', 'items' => [ [ 'id' => 'completion-country', 'kind' => 'profile', 'key' => 'iarf.country', 'value_kind' => 'text', 'label' => 'Country', 'help' => '', 'required' => true, 'native_required' => false, 'when' => null, 'required_when' => null, 'widget' => 'country_picker', 'choices' => [ [ 'value' => 'Japan', 'label' => 'Japan' ] ], 'constraints' => [] ] ] ] ] ];
$english_session = $coordinator->session();
$GLOBALS['identity_locale'] = 'pl_PL'; $polish_session = $coordinator->session(); $GLOBALS['identity_locale'] = 'en_US';
$polish_item = $polish_session['schema']['sections'][0]['items'][0] ?? [];
identity_assert( $completion_fixture->schema === $english_session['schema'] && 'Twój profil' === $polish_session['schema']['title'] && 'Kraj' === ( $polish_item['label'] ?? '' ) && [ [ 'value' => 'Japan', 'label' => 'Japan' ] ] === $polish_item['choices'] && 'country_picker' === $polish_item['widget'], 'The completion form must read in the member language, with country values left for the browser.' );
identity_assert( $english_session['context_revision'] === $polish_session['context_revision'] && str_repeat( 'c', 64 ) === $polish_session['context_revision'], 'Localising the completion form must not change its revision.' );
// A sign-up started on a language-prefixed page keeps that language in its transaction: the form after Google reads in it while the request itself
// is English (a guest's REST read carries no prefix), and the callback sends the visitor to the onboarding page under the same prefix.
// The site offers these languages for the interface, with the locale each account of theirs is stored in.
$GLOBALS['profile_foundation_filters']['iarf_network_interface_languages'] = static fn(): array => [ 'en', 'de', 'pl' ];
$GLOBALS['profile_foundation_filters']['iarf_network_account_locales'] = static fn(): array => [ 'en' => 'en_US', 'de' => 'de_DE_formal', 'pl' => 'pl_PL' ];
if ( ! function_exists( 'iarf_network_public_content_languages' ) ) { function iarf_network_public_content_languages(): array { return [ 'de', 'pl' ]; } }
$state_of = static function ( $started ): string { parse_str( (string) parse_url( $started['redirect_url'], PHP_URL_QUERY ), $q ); return (string) $q['state']; };
$first = $coordinator->start( 'signin', 'pl' ); $again = $coordinator->start( 'signin', 'PL' ); $other = $coordinator->start( 'signin', 'de' ); $bare = $coordinator->start( 'signin' ); $unlaunched = $coordinator->start( 'signin', 'hu' );
identity_assert( $state_of( $first ) === $state_of( $again ) && $state_of( $first ) !== $state_of( $other ) && $state_of( $other ) !== $state_of( $bare ) && $state_of( $bare ) === $state_of( $unlaunched ), 'A transaction is reused only for the same launched language; an unlaunched one reads as none.' );
$GLOBALS['identity_locale'] = 'en_US';
$started = $coordinator->start( 'signin', 'pl' ); $language_callback = $coordinator->callback( $state_of( $started ), 'code' );
identity_assert( 'https://example.test/pl/network/google-onboarding/' === $language_callback['redirect_url'] && 'completion_required' === $language_callback['outcome'], 'The callback must send a prefixed sign-up to the onboarding page under its prefix.' );
$language_session = $coordinator->session(); $csrf = $language_session['csrf_nonce']; $language_item = $language_session['schema']['sections'][0]['items'][0] ?? [];
identity_assert( 'Twój profil' === $language_session['schema']['title'] && 'Kraj' === ( $language_item['label'] ?? '' ) && 'en_US' === determine_locale(), 'The form after Google must read in the language the sign-up started in, whatever the request locale.' );
identity_assert( $english_session['context_revision'] === $language_session['context_revision'], 'The language the sign-up started in must not change the revision.' );
$GLOBALS['identity_locale'] = 'pl_PL'; $member_language = $coordinator->session();
identity_assert( 'Twój profil' === $member_language['schema']['title'], 'A transaction without a language still reads in the request locale.' );
$GLOBALS['identity_locale'] = 'en_US';
$unprefixed = $coordinator->start( 'signin' ); $plain_callback = $coordinator->callback( $state_of( $unprefixed ), 'code' );
identity_assert( 'https://example.test/network/google-onboarding/' === $plain_callback['redirect_url'], 'A sign-up with no language goes to the bare onboarding page.' );
$english_start = $coordinator->start( 'signin', 'en' ); $english_callback = $coordinator->callback( $state_of( $english_start ), 'code' );
identity_assert( 'https://example.test/network/google-onboarding/' === $english_callback['redirect_url'] && 'Your profile' === $coordinator->session()['schema']['title'], 'English as the page language keeps the bare onboarding page and English text.' );
$csrf = $coordinator->session()['csrf_nonce'];
$completion_fixture->schema = null; unset( $GLOBALS['profile_foundation_filters']['iarf_site_text'] );
$complete = $coordinator->complete( [], str_repeat( 'c', 64 ), $csrf ); identity_assert( $complete['success'] && [ 7 ] === $identity_auth_cookies && '' === $cookie_value, 'Owned successful completion grants session only after fresh approval and required readback.' );
// The same-browser e-mail challenge, and a second opening of its link, return to the onboarding page under the sign-up's language too.
$identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $identity_auth_cookies = []; $spent_mail_budget = $mail_budget->count; $mail_budget->count = 0; // This visitor has not spent the fake mail budget above.
$authoritative_identity = $fixture_provider->identity;
$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'pl-email-challenge', 'email' => 'pl-challenge@example.test', 'email_authoritative' => false, 'display_name' => '' ];
$challenge_start = $coordinator->start( 'signin', 'pl' ); $coordinator->callback( $state_of( $challenge_start ), 'code' );
$coordinator->send_email_challenge( $coordinator->session()['csrf_nonce'], 'https://example.test' );
identity_assert( 'pl_PL' === end( $identity_mail )[3] && '[pl]Verify your email address' === end( $identity_mail )[1] && str_contains( end( $identity_mail )[2], '[pl]Please verify that you can receive email at this address' ), 'A first Google confirmation for a new account is written in the sign-up page language (TR-52b1).' );
preg_match( '~verify-email\?token=([A-Za-z0-9_-]+)~', (string) end( $identity_mail )[2], $challenge_token );
$challenge_opened = $coordinator->verify_email( $challenge_token[1] ); $challenge_reopened = $coordinator->verify_email( $challenge_token[1] );
identity_assert( is_array( $challenge_opened ) && 'https://example.test/pl/network/google-onboarding/' === $challenge_opened['redirect_url'] && is_array( $challenge_reopened ) && 'https://example.test/pl/network/google-onboarding/' === $challenge_reopened['redirect_url'], 'A verified e-mail link, and its replay, return to the onboarding page under the sign-up language.' );
$fixture_provider->identity = $authoritative_identity; $mail_budget->count = $spent_mail_budget;
// TR-52b1: a challenge to an existing account is written in that account's language.
$mail_budget->count = 0; $identity_mail = [];
$identity_users[43] = (object) [ 'ID' => 43, 'user_login' => 'owner43', 'user_email' => 'owner43@example.test', 'user_pass' => hash( 'sha256', 'owner-password' ) ];
$identity_meta[43] = [ 'locale' => 'pl_PL', 'iarf_approval_status' => 'approved' ];
$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'owner-challenge-subject', 'email' => 'owner43@example.test', 'email_authoritative' => false, 'display_name' => '' ];
$owner_start = $coordinator->start( 'signin' ); $coordinator->callback( $state_of( $owner_start ), 'code' );
identity_assert( 'email_challenge' === $coordinator->session()['phase'] && true === $coordinator->session()['existing_account'], 'A matching non-authoritative Google email takes the owner challenge path.' );
$coordinator->send_email_challenge( $coordinator->session()['csrf_nonce'], 'https://example.test' );
identity_assert( 1 === count( $identity_mail ) && 'owner43@example.test' === $identity_mail[0][0] && '[pl]Confirm your Google sign-in' === $identity_mail[0][1] && 'pl_PL' === $identity_mail[0][3] && str_contains( $identity_mail[0][2], '[pl]Someone asked to connect a Google account' ), 'The owner challenge is written in the account language, inside the switch.' );
identity_assert( 'en_US' === ( $GLOBALS['identity_locale'] ?? 'en_US' ) && null === IARF_Mail_Locale::active_locale(), 'The locale is restored after the Google mails.' );
// TR-52b1: enrolment stores the sign-up page language as the new account locale, before its first mail.
$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'pl-enroll-subject', 'email' => 'pl-enroll@example.test', 'email_authoritative' => true, 'display_name' => 'Polish Enrol' ];
$registration->uncertain = false; $registration->forged_provenance = false;
$enroll_start = $coordinator->start( 'signin', 'pl' ); $coordinator->callback( $state_of( $enroll_start ), 'code' );
$enroll_session = $coordinator->session();
$coordinator->enroll( $answers, $enroll_session['context_revision'], $enroll_session['csrf_nonce'] );
$last_call = end( $registration->calls );
identity_assert( 'enrollment' === $enroll_session['phase'] && 'pl_PL' === ( $last_call[5] ?? null ), 'Enrolment passes the sign-up page language map (pl to pl_PL) to registration storage.' );
$fixture_provider->identity = $authoritative_identity; $mail_budget->count = $spent_mail_budget;
$identity_actor = 0; $identity_auth_cookies = []; $identity_meta[7]['iarf_approval_status'] = 'rejected';
[ $state, $csrf ] = identity_begin( $coordinator ); $rejected = $coordinator->callback( $state, 'code' ); identity_assert( str_contains( $rejected['redirect_url'], 'rejected' ) && [] === $identity_auth_cookies, 'Rejected account remains rejected without session.' );
$identity_actor = 0; $identity_cookie_actor = 0; $identity_session_token = ''; $identity_auth_cookies = [];
$fixture_provider->identity = [ 'issuer' => 'https://accounts.google.com', 'subject' => 'forged-registration-provenance', 'email' => 'new-provenance@gmail.com', 'email_authoritative' => true, 'display_name' => '' ];
$settings['required_fields'] = []; $registration->forged_provenance = true;
[ $state, $csrf ] = identity_begin( $coordinator ); $coordinator->callback( $state, 'code' ); $session = $coordinator->session();
$not_owned = $coordinator->enroll( $answers, $session['context_revision'], $csrf );
identity_assert( identity_error( $not_owned, 'google_identity_registration_incomplete' ) && null === $repo->find( 'https://accounts.google.com', 'forged-registration-provenance' ) && [] === $identity_auth_cookies && 'submitting' === $coordinator->session()['phase'], 'Unrelated created-account provenance cannot bind or grant login and retains retry state.' );
$fixture_provider->fail = true; [ $state, $csrf ] = identity_begin( $coordinator ); $failed = $coordinator->callback( $state, 'code' );
identity_assert( 'https://example.test/login/?network_identity=failed' === $failed['redirect_url'] && '' === $cookie_value && [] === $identity_auth_cookies, 'Provider failure consumes authorization and leaves ordinary local login available with a notice.' );
[ $state, $csrf ] = identity_begin( $coordinator ); $cancelled = $coordinator->callback( $state, '', 'access_denied' );
identity_assert( 'https://example.test/login/' === $cancelled['redirect_url'] && '' === $cookie_value && [] === $identity_auth_cookies, 'Cancelling at Google returns quietly to the login page.' );
$issuance_budget->deny = true; $before_rows = $tx_db->rows; $before_cookie = $cookie_value;
$limited = $coordinator->start(); identity_assert( identity_error( $limited, 'google_identity_rate_limited' ) && $before_rows === $tx_db->rows && $before_cookie === $cookie_value, 'Denied anonymous issuance creates no transaction or browser cookie.' );
// Member 7 was rejected above; only an approved member's cookie reaches the bootstrap and its budget.
$identity_meta[7]['iarf_approval_status'] = 'approved'; $identity_actor = 7; $identity_cookie_actor = 7; $identity_session_token = 'cookie-session-seven';
$limited_bootstrap = $coordinator->session(); identity_assert( identity_error( $limited_bootstrap, 'google_identity_rate_limited' ) && $before_rows === $tx_db->rows && $before_cookie === $cookie_value, 'Denied authenticated bootstrap creates no transaction or browser cookie.' );
$settings['enabled'] = false; $exchanges = $fixture_provider->exchanges; identity_assert( $coordinator->start() instanceof WP_Error && $coordinator->session() instanceof WP_Error && $exchanges === $fixture_provider->exchanges, 'Disabled identity never starts provider flow.' );
printf( "Google identity coordinator fixtures passed (%d assertions).\n", $passes );
