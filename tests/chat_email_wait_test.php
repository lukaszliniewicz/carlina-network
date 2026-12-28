<?php
/**
 * A chat email that has to wait is not lost. A check that finds the member online, or the
 * thread mailed a moment ago, comes back when the wait is over. It ends once the message is
 * read, and six hours after the message was sent.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['wait_emails'] = [];
$GLOBALS['wait_scheduled'] = [];
$GLOBALS['wait_meta'] = [];
$GLOBALS['wait_online'] = false;
$GLOBALS['wait_last_read'] = gmdate( 'Y-m-d H:i:s', time() - 3600 );
$GLOBALS['wait_pending'] = [];
$GLOBALS['wait_locale'] = 'en_US';
$GLOBALS['wait_locale_stack'] = [];

final class WaitChatWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public function prepare( $sql, ...$args ) {
		$out = (string) $sql;
		foreach ( $args as $arg ) {
			$out = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $out, 1 ) ?? $out;
		}
		return $out;
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'last_read_at' ) ) return $GLOBALS['wait_last_read'];
		if ( str_contains( $sql, 'COUNT(*)' ) ) return '2';
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return '';
		return null;
	}
	public function get_row( $sql ) {
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return (object) [ 'subject' => '' ];
		return null;
	}
	public function get_results( $sql ) {
		if ( ! str_contains( $sql, 'iarf_chat_messages m' ) ) return [];
		$after_read = preg_match( "/m\.created_at > '([^']+)'/", $sql, $read ) ? $read[1] : '';
		$after_id = preg_match( '/m\.id > (\d+)/', $sql, $id ) ? (int) $id[1] : 0;
		return array_values( array_filter( $GLOBALS['wait_pending'], static fn( $row ) => $row->created_at > $after_read && $row->id > $after_id ) );
	}
}
$GLOBALS['wpdb'] = new WaitChatWpdb();

final class IARF_Outbound_Email {
	public array $args;
	public function __construct( array $args ) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['wait_emails'][] = $email->args;
		return true;
	}
}

function add_action( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { unset( $context ); return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function get_locale() { return $GLOBALS['wait_locale']; }
function switch_to_locale( $locale ) { $GLOBALS['wait_locale_stack'][] = $GLOBALS['wait_locale']; $GLOBALS['wait_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $p = array_pop( $GLOBALS['wait_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['wait_locale'] = $p; }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['wait_meta'][ (int) $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['wait_meta'][ (int) $id ][ $key ] = $value; return true; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_option( $key, $default = false ) { return [ 'date_format' => 'j M Y', 'time_format' => 'H:i' ][ $key ] ?? $default; }
function date_i18n( $format, $timestamp ) { return date( $format, (int) $timestamp ); }
function wpautop( $value ) { return trim( (string) $value ) === '' ? '' : '<p>' . $value . '</p>'; }
function wp_kses_post( $value ) { return (string) $value; }
function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
function get_avatar_url( $id ) { return '/avatars/' . $id; }
function get_userdata( $id ) { return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test' ]; }
function iarf_is_user_online( $id ) { return $GLOBALS['wait_online']; }
function iarf_user_is_approved( $id ) { return 7 === (int) $id; }
function iarf_notification_resolve_channel_preferences( $id, $group = 0, $context = '' ) { return [ 'email_frequency' => 'immediate' ]; }
function iarf_notification_channel_is_enabled( ...$args ) { return true; }
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$result = $callback();
	return false !== $result;
}
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['wait_scheduled'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) { $GLOBALS['wait_scheduled'][] = [ $hook, $args, $attempt ]; return true; }
function iarf_generate_reply_to( ...$args ) { return 'reply@example.test'; }
function iarf_build_html_email_reply_tip() { return '<p>[tip-stub]</p>'; }
function iarf_build_html_email_cta_row( $link, $text ) { return '<a href="' . $link . '">' . $text . '</a>'; }
function iarf_get_email_template( $args ) { return '<html><body>' . ( $args['content'] ?? '' ) . '</body></html>'; }
function iarf_email_effective_brand() { return [ 'preference_center_url' => 'https://example.test/prefs' ]; }
function iarf_build_conversation_history_html( $items ) { return ''; }
function iarf_prepare_chat_email_content( $html, $sender_id, &$authorized ) { return $html; }

function wait_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Chat email wait test failed: {$message}\n" );
		exit( 1 );
	}
}

function iarf_member_shows_message_text( $user_id ) { return true; } // The text switch is on by default; these tests cover other behaviour.
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php';

$pending_message = static fn( int $id, ?int $created = null ) => (object) [
	'id' => $id,
	'sender_id' => 5,
	'sender_name' => 'Member 5',
	'content' => 'Can you come at 3?',
	'type' => 'text',
	'created_at' => gmdate( 'Y-m-d H:i:s', $created ?? time() - 60 ),
];
$reset = static function (): void {
	$GLOBALS['wait_emails'] = [];
	$GLOBALS['wait_scheduled'] = [];
	$GLOBALS['wait_online'] = false;
	$GLOBALS['wait_last_read'] = gmdate( 'Y-m-d H:i:s', time() - 3600 );
	$GLOBALS['wait_meta'] = [];
};
$check_delay = static function (): int {
	wait_assert( 1 === count( $GLOBALS['wait_scheduled'] ), 'expected exactly one check to be queued, got ' . count( $GLOBALS['wait_scheduled'] ) );
	return (int) $GLOBALS['wait_scheduled'][0][2];
};

// 1. A member who is online when the check runs is not mailed, and the check comes back five minutes later with the same arguments.
$reset();
$GLOBALS['wait_pending'] = [ $pending_message( 901 ) ];
$GLOBALS['wait_online'] = true;
$sent = time() - 120;
iarf_process_delayed_chat_email( 42, 901, 7, $sent, 0 );
wait_assert( [] === $GLOBALS['wait_emails'], 'an online member is not mailed while online' );
wait_assert( 300 === $check_delay(), 'the online check comes back five minutes later, got ' . $check_delay() );
wait_assert(
	[ 'iarf_async_chat_mail_check', [ 42, 7, 0 ] ] === [ $GLOBALS['wait_scheduled'][0][0], $GLOBALS['wait_scheduled'][0][1] ],
	'the online check keeps the member and the conversation, not the message that planned it'
);

// 2. A message sent during the thirty-minute pause is not dropped: its check is due at the end of the pause, and then it is mailed.
$reset();
$GLOBALS['wait_pending'] = [ $pending_message( 902 ) ];
$GLOBALS['wait_meta'][7]['iarf_chat_cooldown_42'] = time() - 600;
$sent = time() - 30;
iarf_process_delayed_chat_email( 42, 902, 7, $sent, 0 );
wait_assert( [] === $GLOBALS['wait_emails'], 'nothing is mailed during the pause' );
$delay = $check_delay();
wait_assert( $delay >= 1198 && $delay <= 1200, 'the check is due at the end of the pause, got ' . $delay );
[ , $queued_args ] = $GLOBALS['wait_scheduled'][0];
$GLOBALS['wait_meta'][7]['iarf_chat_cooldown_42'] = time() - 1801;
iarf_process_chat_mail_check( ...$queued_args );
wait_assert( 1 === count( $GLOBALS['wait_emails'] ), 'the queued check mails the message once the pause is over' );
wait_assert( 'Member 5 sent you a message' === $GLOBALS['wait_emails'][0]['subject'], 'the mail names the sender, got ' . $GLOBALS['wait_emails'][0]['subject'] );
wait_assert( 'member7@example.test' === $GLOBALS['wait_emails'][0]['to'], 'the mail goes to the member who waited' );

// 3. Once the member has read the message, no check comes back.
$reset();
$GLOBALS['wait_pending'] = [ $pending_message( 903 ) ];
$GLOBALS['wait_online'] = true;
$sent = time() - 60;
$GLOBALS['wait_last_read'] = gmdate( 'Y-m-d H:i:s', time() );
iarf_process_delayed_chat_email( 42, 903, 7, $sent, 0 );
wait_assert( [] === $GLOBALS['wait_emails'] && [] === $GLOBALS['wait_scheduled'], 'a message read after it was sent ends the check' );

// 4. A check stops six hours after the message was sent, and not earlier.
$reset();
$GLOBALS['wait_last_read'] = gmdate( 'Y-m-d H:i:s', time() - 7 * HOUR_IN_SECONDS );
$GLOBALS['wait_pending'] = [ $pending_message( 904, time() - 5 * HOUR_IN_SECONDS ) ];
$GLOBALS['wait_online'] = true;
iarf_process_chat_mail_check( 42, 7, 0 );
wait_assert( 1 === count( $GLOBALS['wait_scheduled'] ), 'a check whose newest unread message is five hours old still comes back' );

$reset();
$GLOBALS['wait_last_read'] = gmdate( 'Y-m-d H:i:s', time() - 7 * HOUR_IN_SECONDS );
$GLOBALS['wait_pending'] = [ $pending_message( 905, time() - 6 * HOUR_IN_SECONDS + 60 ) ];
$GLOBALS['wait_online'] = true;
iarf_process_chat_mail_check( 42, 7, 0 );
wait_assert( [] === $GLOBALS['wait_scheduled'], 'a check that would fall after six hours of its newest unread message is not queued' );

echo "Chat email wait test passed.\n";
