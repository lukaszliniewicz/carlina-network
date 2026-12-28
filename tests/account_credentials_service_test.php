<?php
declare( strict_types = 1 );

/** Self-service email and password changes: proof, confirmation, sessions and administrator changes. */
const DAY_IN_SECONDS = 86400;
final class WP_Error { public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {} public function get_error_code(): string { return $this->code; } public function get_error_message(): string { return $this->message; } public function get_error_data(): array { return $this->data; } }
final class WP_User { public string $user_nicename = ''; public function __construct( public int $ID, public string $user_login, public string $user_email, public string $user_pass, public string $display_name = '', public string $user_activation_key = '' ) {} }
final class WP_Session_Tokens {
	public static function get_instance( $id ): object {
		return new class( (int) $id ) {
			public function __construct( private int $id ) {}
			public function destroy_all(): void { $GLOBALS['sessions'][ $this->id ] = []; $GLOBALS['session_events'][] = [ 'all', $this->id ]; }
			public function destroy_others( string $keep ): void { $GLOBALS['sessions'][ $this->id ] = array_values( array_intersect( $GLOBALS['sessions'][ $this->id ] ?? [], [ $keep ] ) ); $GLOBALS['session_events'][] = [ 'others', $this->id, $keep ]; }
		};
	}
}
function __( $text, $domain = 'default' ): string {
	$prefixes = [ 'pl_PL' => '[pl]', 'en_US' => '' ];
	$effective = class_exists( 'IARF_Mail_Locale', false ) ? ( IARF_Mail_Locale::active_locale() ?? $GLOBALS['credentials_locale'] ) : $GLOBALS['credentials_locale'];
	return ( $prefixes[ $effective ] ?? '' ) . $text;
}
function add_filter( ...$args ): void {}
function get_locale(): string { return $GLOBALS['credentials_locale']; }
function get_available_languages(): array { return [ 'pl_PL', 'de_DE_formal' ]; }
function switch_to_locale( $locale ): bool { $GLOBALS['credentials_locale_stack'][] = $GLOBALS['credentials_locale']; $GLOBALS['credentials_locale'] = (string) $locale; return true; }
function restore_previous_locale(): void { $previous = array_pop( $GLOBALS['credentials_locale_stack'] ); if ( is_string( $previous ) ) { $GLOBALS['credentials_locale'] = $previous; } }
final class WP_Application_Passwords { public static function delete_all_application_passwords( $id ): void { $GLOBALS['app_passwords_revoked'][] = (int) $id; } }
function apply_filters( $hook, $value, ...$args ): mixed { return $value; }
function user_can( $user, $cap, ...$args ): bool { return 'edit_user' === $cap && in_array( (int) $user, $GLOBALS['user_editors'], true ); }
function get_userdata( $id ): WP_User|false { return $GLOBALS['users'][ (int) $id ] ?? false; }
function is_email( $email ): bool { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function sanitize_email( $email ): string { return preg_replace( '/[^A-Za-z0-9@._+-]/', '', (string) $email ); }
function email_exists( $email ): int|false { foreach ( $GLOBALS['users'] as $user ) { if ( 0 === strcasecmp( $user->user_email, (string) $email ) ) { return $user->ID; } } return false; }
function get_user_meta( $id, $key = '', $single = false ): mixed { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ): void { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function delete_user_meta( $id, $key ): void { unset( $GLOBALS['meta'][ $id ][ $key ] ); }
function get_transient( $key ): mixed { $item = $GLOBALS['transients'][ $key ] ?? null; return null !== $item && $item[1] > $GLOBALS['now'] ? $item[0] : false; }
function set_transient( $key, $value, $ttl ): void { $GLOBALS['transients'][ $key ] = [ $value, $GLOBALS['now'] + $ttl ]; }
function delete_transient( $key ): void { unset( $GLOBALS['transients'][ $key ] ); }
function wp_check_password( $password, $hash, $id = null ): bool { return hash_equals( $hash, hash( 'sha256', $password ) ); }
function wp_set_password( $password, $id ): void { $GLOBALS['users'][ $id ]->user_pass = hash( 'sha256', $password ); $GLOBALS['password_sets'][] = $id; }
function wp_update_user( array $changes ): int|WP_Error { if ( $GLOBALS['fail_update'] ?? false ) { return new WP_Error( 'update_failed' ); } $user = $GLOBALS['users'][ $changes['ID'] ]; if ( isset( $changes['user_email'] ) ) { $user->user_email = $changes['user_email']; } if ( isset( $changes['user_pass'] ) ) { $user->user_pass = hash( 'sha256', $changes['user_pass'] ); } if ( isset( $changes['user_activation_key'] ) ) { $user->user_activation_key = $changes['user_activation_key']; } $GLOBALS['updates'][] = $changes; return $user->ID; }
function wp_mail( $to, $subject, $body ): bool { if ( $GLOBALS['fail_mail'] ?? false ) { return false; } $GLOBALS['mail'][] = [ $to, $subject, $body, class_exists( 'IARF_Mail_Locale', false ) ? IARF_Mail_Locale::active_locale() : null ]; return true; }
function wp_get_session_token(): string { return $GLOBALS['current_token']; }
function wp_parse_auth_cookie( $cookie = '', $scheme = '' ): array|false { return '' === $GLOBALS['current_token'] ? false : [ 'expiration' => $GLOBALS['now'] + 14 * DAY_IN_SECONDS, 'token' => $GLOBALS['current_token'] ]; }
function wp_set_auth_cookie( $id, $remember = false, $secure = '', $token = '' ): void { $GLOBALS['cookies'][] = [ $id, $remember, $token ]; }
function is_ssl(): bool { return true; }
function rest_url( $path ): string { return 'https://example.test/wp-json/' . $path; }
function home_url( $path ): string { return 'https://example.test' . $path; }
function get_bloginfo( $key ): string { return 'Synthetic Network'; }
function iarf_security_audit_event( $event, $context = [] ): void { $GLOBALS['audit'][] = [ $event, $context ]; }
$GLOBALS['newsletter_rows'] = [];
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
/** Newsletter's subscriber store: rows keyed by address, updated by ID with only the given columns. */
final class Newsletter {
	public static function instance(): self { return new self(); }
	public function get_user( $email ) { return $GLOBALS['newsletter_rows'][ strtolower( trim( (string) $email ) ) ] ?? null; }
	public function get_user_by_wp_user_id( $user_id ) { foreach ( $GLOBALS['newsletter_rows'] as $row ) { if ( (int) $row->wp_user_id === (int) $user_id ) { return $row; } } return null; }
	public function save_user( $subscriber ) {
		$row = null;
		foreach ( $GLOBALS['newsletter_rows'] as $existing ) { if ( (int) $existing->id === (int) $subscriber['id'] ) { $row = $existing; } }
		if ( null === $row ) { return false; }
		if ( isset( $subscriber['email'] ) ) {
			$email = strtolower( trim( (string) $subscriber['email'] ) );
			if ( isset( $GLOBALS['newsletter_rows'][ $email ] ) && $GLOBALS['newsletter_rows'][ $email ] !== $row ) { return false; }
			unset( $GLOBALS['newsletter_rows'][ $row->email ] );
			$row->email = $email;
			$GLOBALS['newsletter_rows'][ $email ] = $row;
		}
		if ( isset( $subscriber['status'] ) ) { $row->status = (string) $subscriber['status']; }
		return $row;
	}
}
$GLOBALS['credentials_locale'] = 'en_US';
$GLOBALS['credentials_locale_stack'] = [];
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__ ) . '/' ); }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-account-credentials-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-registration-newsletter-service.php';

$passes = 0;
function account_assert( bool $ok, string $message ): void { global $passes; if ( ! $ok ) { throw new RuntimeException( $message ); } ++$passes; }
function account_error( mixed $result, string $code, int $status ): bool { return $result instanceof WP_Error && $result->get_error_code() === $code && $status === $result->get_error_data()['status']; }
function account_reset(): void {
	$GLOBALS['credentials_locale'] = 'en_US'; $GLOBALS['credentials_locale_stack'] = [];
	$GLOBALS['now'] = 1_000_000; $GLOBALS['current_token'] = 'token-current';
	$GLOBALS['users'] = [ 5 => new WP_User( 5, 'ada', 'ada@example.org', hash( 'sha256', 'right-password' ), 'Ada Member' ), 6 => new WP_User( 6, 'ben', 'ben@example.org', hash( 'sha256', 'ben-password' ) ), 1 => new WP_User( 1, 'admin', 'admin@example.org', hash( 'sha256', 'admin-password' ) ) ];
	$GLOBALS['sessions'] = [ 5 => [ 'token-current', 'token-phone', 'token-stolen' ] ];
	foreach ( [ 'meta', 'transients', 'mail', 'updates', 'password_sets', 'session_events', 'cookies', 'audit', 'app_passwords_revoked' ] as $key ) { $GLOBALS[ $key ] = []; }
	$GLOBALS['fail_mail'] = false; $GLOBALS['fail_update'] = false; $GLOBALS['user_editors'] = [ 1 ];
	$GLOBALS['users'][7] = new WP_User( 7, 'mod', 'mod@example.org', hash( 'sha256', 'mod-password' ) );
	$GLOBALS['users'][5]->user_nicename = 'ada-member';
}
function account_token(): string { preg_match( '~https://example\.test/network/members/ada-member/settings\?confirm_email=([A-Za-z0-9_-]+)~', $GLOBALS['mail'][0][2] ?? '', $match ); return $match[1] ?? ''; }
function account_confirm( IARF_Account_Credentials_Service $service, string $token, int $actor = 5 ): array|WP_Error { return $service->update( 5, $actor, [ 'confirm_email_token' => $token ] ); }
$service = new IARF_Account_Credentials_Service( static fn() => $GLOBALS['now'] );

account_reset();
account_assert( account_error( $service->update( 5, 5, [ 'email' => 'new@example.org' ] ), 'account_current_password_incorrect', 403 ) && [] === $GLOBALS['mail'] && [] === $GLOBALS['meta'], 'A new address needs the current password.' );
account_assert( account_error( $service->update( 5, 5, [ 'password' => 'brand-new-pass' ] ), 'account_current_password_incorrect', 403 ) && [] === $GLOBALS['password_sets'], 'A new password needs the current password.' );
account_assert( account_error( $service->update( 5, 5, [ 'email' => 'not-an-address' ] ), 'account_email_invalid', 400 ), 'An invalid address is refused before anything else.' );
account_assert( account_error( $service->update( 5, 5, [ 'password' => 'short', 'current_password' => 'right-password' ] ), 'account_password_too_short', 400 ) && [] === $GLOBALS['password_sets'], 'A short password is refused.' );
account_assert( account_error( $service->update( 5, 5, [ 'email' => 'BEN@example.org', 'current_password' => 'right-password' ] ), 'account_email_taken', 409 ) && [] === $GLOBALS['mail'], 'An address used by another account is refused.' );
account_assert( account_error( $service->update( 5, 5, [ 'email' => 'ben@example.org' ] ), 'account_current_password_incorrect', 403 ), 'Without the password, nobody learns whether an address is taken.' );
$same = $service->update( 5, 5, [ 'email' => 'ADA@example.org' ] );
account_assert( true === $same['success'] && null === $same['pending_email'] && [] === $GLOBALS['mail'] && [] === $GLOBALS['updates'], 'Saving the current address (any case) changes nothing and needs no password.' );

account_reset();
for ( $i = 0; $i < 5; ++$i ) { $service->update( 5, 5, [ 'password' => 'brand-new-pass', 'current_password' => 'guess-' . $i ] ); }
account_assert( account_error( $service->update( 5, 5, [ 'password' => 'brand-new-pass', 'current_password' => 'right-password' ] ), 'account_proof_rate_limited', 429 ) && [] === $GLOBALS['password_sets'], 'Five wrong passwords pause attempts, even with the right one.' );
$GLOBALS['now'] += 901;
account_assert( true === $service->update( 5, 5, [ 'password' => 'brand-new-pass', 'current_password' => 'right-password' ] )['password_changed'], 'Attempts resume after fifteen minutes.' );

account_reset();
$requested = $service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] );
$token = account_token();
account_assert( 'new@example.org' === $requested['pending_email'] && 'ada@example.org' === $GLOBALS['users'][5]->user_email && [] === $GLOBALS['updates'], 'A proven change is only pending; the account keeps its address.' );
account_assert( 2 === count( $GLOBALS['mail'] ) && 'new@example.org' === $GLOBALS['mail'][0][0] && 'Confirm your new email address' === $GLOBALS['mail'][0][1] && 43 === strlen( $token ) && 'ada@example.org' === $GLOBALS['mail'][1][0] && str_contains( $GLOBALS['mail'][1][2], 'new@example.org' ) && ! str_contains( $GLOBALS['mail'][1][2], $token ), 'The link goes only to the new address; the old address is told without the link.' );
account_assert( ! str_contains( json_encode( $GLOBALS['meta'] ), $token ), 'Only a hash of the link token is stored.' );
$state = $service->state( 5 );
account_assert( 'ada@example.org' === $state['email'] && 'new@example.org' === $state['pending_email'] && is_string( $state['pending_expires_at'] ), 'The account state shows the pending address.' );
account_assert( account_error( account_confirm( $service, str_repeat( 'x', 43 ) ), 'account_email_link_invalid', 400 ) && 'new@example.org' === $service->state( 5 )['pending_email'], 'A wrong token neither confirms nor cancels.' );
account_assert( account_error( $service->update( 6, 6, [ 'confirm_email_token' => $token ] ), 'account_email_link_invalid', 400 ), 'A token only works for its own account.' );
account_assert( account_error( account_confirm( $service, $token, 1 ), 'account_request_invalid', 400 ) && 'new@example.org' === $service->state( 5 )['pending_email'], 'Only the member confirms their own address, not an administrator.' );
account_assert( account_error( $service->update( 5, 5, [ 'confirm_email_token' => [ $token ] ] ), 'account_request_invalid', 400 ), 'A malformed token is refused.' );
account_assert( [] === $GLOBALS['updates'] && 'ada@example.org' === $GLOBALS['users'][5]->user_email, 'Refused confirmations change nothing.' );
$GLOBALS['users'][5]->user_activation_key = 'reset-key-sent-to-old-address';
$confirmed = account_confirm( $service, $token );
account_assert( true === $confirmed['success'] && 'new@example.org' === $confirmed['email'] && null === $confirmed['pending_email'] && 'new@example.org' === $GLOBALS['users'][5]->user_email, 'The member confirms the new address.' );
account_assert( '' === $GLOBALS['users'][5]->user_activation_key, 'A reset link sent to the old address stops working.' );
account_assert( account_error( account_confirm( $service, $token ), 'account_email_link_invalid', 400 ) && 1 === count( $GLOBALS['updates'] ), 'The link works once.' );

account_reset();
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] ); $token = account_token();
$GLOBALS['now'] += DAY_IN_SECONDS;
account_assert( null === $service->state( 5 )['pending_email'] && account_error( account_confirm( $service, $token ), 'account_email_link_invalid', 400 ) && 'ada@example.org' === $GLOBALS['users'][5]->user_email, 'The link expires after 24 hours.' );

account_reset();
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] ); $token = account_token();
$GLOBALS['users'][6]->user_email = 'new@example.org';
account_assert( account_error( account_confirm( $service, $token ), 'account_email_taken', 409 ) && 'ada@example.org' === $GLOBALS['users'][5]->user_email && null === $service->state( 5 )['pending_email'], 'An address taken by another account in the meantime is not applied.' );

account_reset();
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] ); $token = account_token();
$GLOBALS['fail_update'] = true;
account_assert( account_error( account_confirm( $service, $token ), 'account_email_unchanged', 500 ) && 'ada@example.org' === $GLOBALS['users'][5]->user_email, 'A failed write says the address did not change.' );

account_reset();
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] );
$cancelled = $service->update( 5, 5, [ 'email' => 'ada@example.org', 'cancel_pending_email' => true ] );
account_assert( true === $cancelled['success'] && null === $cancelled['pending_email'] && null === $service->state( 5 )['pending_email'], 'A pending change can be withdrawn without the password.' );
account_reset();
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] );
account_assert( account_error( $service->update( 5, 5, [ 'email' => 'ada@example.org', 'password' => 'brand-new-pass', 'current_password' => 'wrong', 'cancel_pending_email' => true ] ), 'account_current_password_incorrect', 403 ) && 'new@example.org' === $service->state( 5 )['pending_email'], 'A refused request cancels nothing either.' );

account_reset(); $GLOBALS['fail_mail'] = true;
account_assert( account_error( $service->update( 5, 5, [ 'email' => 'new@example.org', 'password' => 'brand-new-pass', 'current_password' => 'right-password' ] ), 'account_email_unsent', 503 ) && [] === $GLOBALS['meta'][5] && [] === $GLOBALS['password_sets'], 'If the confirmation cannot be sent, nothing changes, the password included.' );

account_reset();
$changed = $service->update( 5, 5, [ 'email' => 'ada@example.org', 'password' => 'brand-new-pass', 'current_password' => 'right-password' ] );
account_assert( true === $changed['password_changed'] && wp_check_password( 'brand-new-pass', $GLOBALS['users'][5]->user_pass ) && [ 'token-current' ] === $GLOBALS['sessions'][5], 'A new password ends every other session and keeps this one.' );
account_assert( [ 5 ] === $GLOBALS['app_passwords_revoked'], 'A new password also revokes application passwords, which outlive sessions.' );
account_assert( [ [ 5, true, 'token-current' ] ] === $GLOBALS['cookies'], 'This browser gets fresh cookies on the same session, so its REST nonce stays valid.' );
account_assert( 1 === count( $GLOBALS['mail'] ) && 'ada@example.org' === $GLOBALS['mail'][0][0] && 'Your password was changed' === $GLOBALS['mail'][0][1] && ! str_contains( $GLOBALS['mail'][0][2], 'brand-new-pass' ), 'The account address is told about the new password, never the password itself.' );

account_reset(); $GLOBALS['current_token'] = '';
$service->update( 5, 5, [ 'password' => 'brand-new-pass', 'current_password' => 'right-password' ] );
account_assert( [] === $GLOBALS['sessions'][5] && [] === $GLOBALS['cookies'], 'Without a browser session (application password), every session ends and no cookie is set.' );

account_reset(); $GLOBALS['users'][5]->user_activation_key = 'reset-key-sent-to-old-address';
$administered = $service->update( 5, 1, [ 'email' => 'moved@example.org', 'password' => 'set-by-admin' ] );
account_assert( '' === $GLOBALS['users'][5]->user_activation_key, 'An administrator\'s change also ends earlier reset links.' );
account_assert( true === $administered['success'] && 'moved@example.org' === $GLOBALS['users'][5]->user_email && wp_check_password( 'set-by-admin', $GLOBALS['users'][5]->user_pass ) && [] === $GLOBALS['sessions'][5] && [ 5 ] === $GLOBALS['app_passwords_revoked'], 'An administrator changes another account directly and ends its sessions and application passwords.' );
account_assert( 1 === count( $GLOBALS['audit'] ) && 'account_credentials_administered' === $GLOBALS['audit'][0][0] && 1 === $GLOBALS['audit'][0][1]['actor_id'] && 'user_email,user_pass' === $GLOBALS['audit'][0][1]['setting'] && ! str_contains( json_encode( $GLOBALS['audit'] ), 'set-by-admin' ), 'Administrator changes are audited without the password.' );
account_assert( account_error( $service->update( 5, 1, [ 'email' => 'ben@example.org' ] ), 'account_email_taken', 409 ), 'Administrators cannot move an account onto another account\'s address.' );
account_reset();
account_assert( account_error( $service->update( 1, 7, [ 'email' => 'mod@example.org', 'password' => 'taken-over' ] ), 'account_forbidden', 403 ) && 'admin@example.org' === $GLOBALS['users'][1]->user_email && [] === $GLOBALS['updates'] && [] === $GLOBALS['audit'], 'Someone who cannot edit that user (a moderator acting on an administrator) changes nothing.' );

// TR-52b1: the email-change and password mails are written inside
// the account owner's switch, in their stored language.
account_reset();
$GLOBALS['meta'][5]['locale'] = 'pl_PL';
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] );
account_assert( 2 === count( $GLOBALS['mail'] ) && '[pl]Confirm your new email address' === $GLOBALS['mail'][0][1] && 'pl_PL' === $GLOBALS['mail'][0][3] && '[pl]Email change requested for your account' === $GLOBALS['mail'][1][1] && 'pl_PL' === $GLOBALS['mail'][1][3], 'The email-change mails are written in the owner language, inside the switch.' );
account_assert( 'en_US' === $GLOBALS['credentials_locale'] && [] === $GLOBALS['credentials_locale_stack'] && null === IARF_Mail_Locale::active_locale(), 'The locale is restored after the email-change mails.' );

account_reset();
$GLOBALS['meta'][5]['locale'] = 'pl_PL';
$service->update( 5, 5, [ 'password' => 'brand-new-pass', 'current_password' => 'right-password' ] );
account_assert( 1 === count( $GLOBALS['mail'] ) && '[pl]Your password was changed' === $GLOBALS['mail'][0][1] && 'pl_PL' === $GLOBALS['mail'][0][3] && str_contains( $GLOBALS['mail'][0][2], '[pl]Hello' ), 'The password-changed mail is written in the owner language, inside the switch.' );
account_assert( 'en_US' === $GLOBALS['credentials_locale'] && [] === $GLOBALS['credentials_locale_stack'], 'The locale is restored after the password mail.' );

// The newsletter subscriber linked to the member follows a confirmed or an administered address change.
account_reset();
$GLOBALS['newsletter_rows'] = [ 'ada@example.org' => (object) [ 'id' => 41, 'email' => 'ada@example.org', 'status' => 'C', 'wp_user_id' => 5 ] ];
$service->update( 5, 5, [ 'email' => 'new@example.org', 'current_password' => 'right-password' ] ); $token = account_token();
account_assert( true === account_confirm( $service, $token )['success'] && ! isset( $GLOBALS['newsletter_rows']['ada@example.org'] ) && 'new@example.org' === ( $GLOBALS['newsletter_rows']['new@example.org']->email ?? '' ) && 'C' === ( $GLOBALS['newsletter_rows']['new@example.org']->status ?? '' ), 'A confirmed address change moves the newsletter subscriber linked to the member.' );
$GLOBALS['newsletter_rows'] = [ 'new@example.org' => (object) [ 'id' => 42, 'email' => 'new@example.org', 'status' => 'U', 'wp_user_id' => 5 ] ];
$administered = $service->update( 5, 1, [ 'email' => 'moved@example.org' ] );
account_assert( true === $administered['success'] && ! isset( $GLOBALS['newsletter_rows']['new@example.org'] ) && 'U' === ( $GLOBALS['newsletter_rows']['moved@example.org']->status ?? '' ), 'An administrator\'s address change moves the subscriber too, and keeps its status.' );

printf( "Account credentials fixtures passed (%d assertions).\n", $passes );
