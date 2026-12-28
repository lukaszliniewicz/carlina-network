<?php
/**
 * Chat email and push reach only members who may use the Network now.
 *
 * A member whose approval is withdrawn or still pending keeps their rows in
 * an existing conversation. The immediate push, its retry and the delayed
 * email worker must write to no such member, while an approved participant
 * of the same conversation still gets the notification.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['chat_approved'] = [ 7 => true, 8 => false, 9 => false ];
$GLOBALS['chat_locales'] = [];
$GLOBALS['chat_locale'] = 'en_US';
$GLOBALS['chat_locale_stack'] = [];
$GLOBALS['chat_pushes'] = [];
$GLOBALS['chat_push_attempts'] = [];
$GLOBALS['chat_push_result'] = true;
$GLOBALS['chat_emails'] = [];
$GLOBALS['chat_deliveries'] = [];
$GLOBALS['chat_meta'] = [];
$GLOBALS['chat_pending'] = [];
$GLOBALS['chat_scheduled'] = [];

final class ApprovalChatWpdb {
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
	public function get_col( $sql ) {
		if ( str_contains( $sql, 'iarf_chat_participants' ) && str_contains( $sql, 'user_id !=' ) ) return [ 7, 8, 9 ];
		if ( str_contains( $sql, 'iarf_chat_participants' ) && preg_match( '/user_id IN \(([\d,]+)\)/', $sql, $in ) ) return array_values( array_intersect( array_map( 'intval', explode( ',', $in[1] ) ), [ 7, 8, 9 ] ) );
		return [];
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'COUNT(*)' ) ) return '3';
		if ( str_contains( $sql, 'last_read_at' ) ) return '2026-09-05 08:00:00';
		if ( str_contains( $sql, 'SELECT 1 FROM' ) ) return '1';
		if ( str_contains( $sql, 'SELECT content FROM' ) ) return 'A message from a member.';
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return '';
		return null;
	}
	public function get_row( $sql ) {
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return (object) [ 'subject' => '' ];
		if ( str_contains( $sql, 'sender_id, content' ) ) return (object) [ 'sender_id' => 5, 'content' => 'A message from a member.' ];
		return null;
	}
	public function get_results( $sql ) {
		if ( str_contains( $sql, 'iarf_chat_messages m' ) ) return $GLOBALS['chat_pending'];
		return [];
	}
}
$GLOBALS['wpdb'] = new ApprovalChatWpdb();

final class IARF_Outbound_Email {
	public array $args;
	public function __construct( array $args ) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['chat_emails'][] = $email->args;
		return true;
	}
}

function add_action( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { unset( $context ); return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function get_locale() { return $GLOBALS['chat_locale']; }
function switch_to_locale( $locale ) { $GLOBALS['chat_locale_stack'][] = $GLOBALS['chat_locale']; $GLOBALS['chat_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $p = array_pop( $GLOBALS['chat_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['chat_locale'] = $p; }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['chat_meta'][ (int) $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['chat_meta'][ (int) $id ][ $key ] = $value; return true; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_option( $key, $default = false ) { return [ 'date_format' => 'j M Y', 'time_format' => 'H:i' ][ $key ] ?? $default; }
function date_i18n( $format, $timestamp ) { return date( $format, (int) $timestamp ); }
function wpautop( $value ) { return trim( (string) $value ) === '' ? '' : '<p>' . $value . '</p>'; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_strip_all_tags( $value, $remove = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function wp_trim_words( $text, $limit, $more = '...' ) {
	$words = preg_split( '/\s+/', trim( strip_tags( (string) $text ) ), -1, PREG_SPLIT_NO_EMPTY );
	return implode( ' ', array_slice( $words, 0, (int) $limit ) ) . ( count( $words ) > $limit ? $more : '' );
}
function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
function get_avatar_url( $id ) { return '/avatars/' . $id; }
function get_userdata( $id ) { return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test' ]; }
function iarf_is_user_online( $id ) { return false; }
function iarf_user_is_approved( $id ) { return $GLOBALS['chat_approved'][ (int) $id ] ?? false; }
function iarf_notification_resolve_channel_preferences( $id, $group = 0, $context = '' ) { return [ 'email_frequency' => 'immediate' ]; }
function iarf_notification_channel_is_enabled( ...$args ) { return true; }
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$key = "$source:$id:$user:$channel";
	if ( isset( $GLOBALS['chat_deliveries'][ $key ] ) ) return true;
	$result = $callback();
	if ( false !== $result ) $GLOBALS['chat_deliveries'][ $key ] = true;
	return false !== $result;
}
function iarf_send_web_push( $user, $args ) {
	$GLOBALS['chat_push_attempts'][] = (int) $user;
	if ( true !== $GLOBALS['chat_push_result'] ) return false;
	$GLOBALS['chat_pushes'][ (int) $user ] = $args;
	return true;
}
function iarf_web_push_deliver( $user, $args, $device_ids = [] ) {
	$sent = iarf_send_web_push( $user, $args );
	return [ 'accepted' => $sent ? [ 'device' ] : [], 'failed' => $sent ? [] : [ 'device' ] ];
}
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['chat_scheduled'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) { $GLOBALS['chat_scheduled'][] = [ $hook, $args, $attempt ]; return true; }
function iarf_generate_reply_to( ...$args ) { return 'reply@example.test'; }
function iarf_build_html_email_reply_tip() { return '<p>[tip-stub]</p>'; }
function iarf_build_html_email_cta_row( $link, $text ) { return '<a href="' . $link . '">' . $text . '</a>'; }
function iarf_get_email_template( $args ) { return '<html><body>' . ( $args['content'] ?? '' ) . '</body></html>'; }
function iarf_email_effective_brand() { return [ 'preference_center_url' => 'https://example.test/prefs' ]; }
function iarf_build_conversation_history_html( $items ) { return ''; }
function iarf_prepare_chat_email_content( $html, $sender_id, &$authorized ) { return $html; }

function chat_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Chat approval test failed: {$message}\n" );
		exit( 1 );
	}
}

function iarf_member_shows_message_text( $user_id ) { return true; } // The text switch is on by default; these tests cover other behaviour.
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
// The batch watchdog is queued by delivery.php, which this test does not load.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return true; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php';

$pending_message = static fn( int $id ) => (object) [
	'id' => $id,
	'sender_id' => 5,
	'sender_name' => 'Member 5',
	'content' => 'A message from a member.',
	'type' => 'text',
	'created_at' => '2026-09-05 09:30:00',
];
$scheduled_for = static fn( string $hook ) => array_values( array_map(
	static fn( array $entry ) => (int) $entry[1][2],
	array_filter( $GLOBALS['chat_scheduled'], static fn( array $entry ) => $hook === $entry[0] )
) );
$mail_checks_for = static fn() => array_values( array_map(
	static fn( array $entry ) => (int) $entry[1][1],
	array_filter( $GLOBALS['chat_scheduled'], static fn( array $entry ) => 'iarf_async_chat_mail_check' === $entry[0] )
) );
// The push jobs the message request queued run now, as the scheduler would run them.
$drain_pushes = static function (): void {
	$jobs = array_filter( $GLOBALS['chat_scheduled'], static fn( array $entry ) => 'iarf_async_chat_push' === $entry[0] );
	$GLOBALS['chat_scheduled'] = array_values( array_filter( $GLOBALS['chat_scheduled'], static fn( array $entry ) => 'iarf_async_chat_push' !== $entry[0] ) );
	foreach ( $jobs as $job ) {
		iarf_process_chat_push( ...$job[1] );
	}
};

// 1. The immediate push and the delayed email check reach approved participants only.
iarf_chat_trigger_notifications( 42, 900, 5 );
$drain_pushes();
chat_assert( isset( $GLOBALS['chat_pushes'][7] ), 'an approved participant gets the immediate push' );
chat_assert( ! isset( $GLOBALS['chat_pushes'][8] ) && ! isset( $GLOBALS['chat_pushes'][9] ), 'a suspended or pending participant gets no push' );
chat_assert( [ 7 ] === $mail_checks_for(), 'only an approved participant gets a delayed email check, got ' . json_encode( $mail_checks_for() ) );
chat_assert( [ 7 ] === array_values( array_unique( $GLOBALS['chat_push_attempts'] ) ), 'no push is even attempted for a withdrawn account' );

// 2. A push retry that is due for a withdrawn account is dropped, not attempted or rescheduled.
$GLOBALS['chat_push_attempts'] = [];
$GLOBALS['chat_push_result'] = false;
$GLOBALS['chat_scheduled'] = [];
$GLOBALS['chat_deliveries'] = [];
iarf_process_chat_push_retry( 42, 900, 8, 1, [ 'device' ] );
chat_assert( [] === $GLOBALS['chat_push_attempts'], 'a push retry is not attempted for a suspended participant' );
chat_assert( [] === $GLOBALS['chat_scheduled'], 'a push retry is not rescheduled for a suspended participant' );
iarf_process_chat_push_retry( 42, 900, 7, 1, [ 'device' ] );
chat_assert( [ 7 ] === $GLOBALS['chat_push_attempts'], 'the same retry for an approved participant is attempted' );
chat_assert( [ 7 ] === $scheduled_for( 'iarf_async_chat_push_retry' ), 'a failed retry for an approved participant is still rescheduled' );
$GLOBALS['chat_push_result'] = true;

// 3. The delayed email worker writes nothing to a withdrawn account, first attempt or retry.
$GLOBALS['chat_pending'] = [ $pending_message( 901 ) ];
$GLOBALS['chat_emails'] = [];
$GLOBALS['chat_scheduled'] = [];
$GLOBALS['chat_deliveries'] = [];
iarf_process_delayed_chat_email( 42, 901, 8, strtotime( '2026-09-05 09:00:00' ), 0 );
iarf_process_delayed_chat_email( 42, 901, 9, strtotime( '2026-09-05 09:00:00' ), 2 );
chat_assert( [] === $GLOBALS['chat_emails'], 'no delayed email is written to a suspended or pending participant' );
chat_assert( [] === $GLOBALS['chat_scheduled'], 'the delayed worker reschedules nothing for a withdrawn account' );
iarf_process_delayed_chat_email( 42, 901, 7, strtotime( '2026-09-05 09:00:00' ), 0 );
chat_assert( 1 === count( $GLOBALS['chat_emails'] ), 'the delayed email is still sent to an approved participant' );
chat_assert( 'member7@example.test' === $GLOBALS['chat_emails'][0]['to'], 'the delayed email goes to the approved participant' );

echo "Chat approval test passed.\n";
