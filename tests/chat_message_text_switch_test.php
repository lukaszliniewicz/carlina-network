<?php
/**
 * The text switch. With "Show the text of messages in e-mails and alerts" off, the push, the mail and the
 * digest name the sender and leave the words out, and the mail's earlier messages are only the unread ones.
 * The real preferences, handler, mail builder and digest renderer run over small stand-ins.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['ts_meta'] = [];
$GLOBALS['ts_emails'] = [];
$GLOBALS['ts_pushes'] = [];
$GLOBALS['ts_recipients'] = [ 7 ];
$GLOBALS['ts_participants'] = 2;
$GLOBALS['ts_subject'] = '';
$GLOBALS['ts_last_read'] = '2026-12-25 10:00:00';
$GLOBALS['ts_messages'] = [];
$GLOBALS['ts_pending'] = [];
$GLOBALS['ts_digest_rows'] = [];
$GLOBALS['ts_locale'] = 'en_US';
$GLOBALS['ts_locale_stack'] = [];

final class TS_Query {
	public function __construct( public string $sql, public array $args ) {}
}

final class IARF_Outbound_Email {
	public array $args;
	public function __construct( array $args ) { $this->args = $args; }
}

final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['ts_emails'][] = $email->args;
		return true;
	}
}

final class TS_WPDB {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';

	public function prepare( $sql, ...$args ) {
		return new TS_Query( (string) $sql, $args );
	}

	public function get_col( $query ) {
		if ( str_contains( $query->sql, 'SELECT user_id FROM' ) ) return $GLOBALS['ts_recipients'];
		return [];
	}

	public function get_var( $query ) {
		$sql = $query->sql;
		if ( str_contains( $sql, 'SELECT content FROM' ) ) return $GLOBALS['ts_messages'][ (int) $query->args[0] ]->content ?? null;
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return $GLOBALS['ts_subject'];
		if ( str_contains( $sql, 'SELECT last_read_at' ) ) return $GLOBALS['ts_last_read'];
		if ( str_contains( $sql, 'COUNT(*)' ) ) return (string) $GLOBALS['ts_participants'];
		if ( str_contains( $sql, 'SELECT 1 FROM' ) ) return 1;
		return null;
	}

	public function get_row( $query ) {
		$sql = $query->sql;
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return (object) [ 'subject' => $GLOBALS['ts_subject'] ];
		if ( str_contains( $sql, 'SELECT sender_id, content, type FROM' ) ) {
			$message = $GLOBALS['ts_messages'][ (int) $query->args[0] ] ?? null;
			return $message ? (object) [ 'sender_id' => $message->sender_id, 'content' => $message->content, 'type' => 'text' ] : null;
		}
		return null;
	}

	public function get_results( $query ) {
		$sql = $query->sql;
		if ( str_contains( $sql, 'INNER JOIN' ) ) return $GLOBALS['ts_digest_rows'];
		if ( str_contains( $sql, 'iarf_chat_messages m' ) && str_contains( $sql, 'LEFT JOIN' ) ) return $GLOBALS['ts_pending'];
		if ( str_contains( $sql, 'id < %d AND created_at > %s' ) || str_contains( $sql, 'id < %d' ) ) {
			[ $thread_id, $first_id, $read_after ] = $query->args;
			$rows = array_values( array_filter( $GLOBALS['ts_messages'], static fn( $m ) => (int) $m->thread_id === (int) $thread_id && (int) $m->id < (int) $first_id && $m->created_at > $read_after ) );
			usort( $rows, static fn( $a, $b ) => strcmp( $b->created_at, $a->created_at ) );
			return array_slice( $rows, 0, 10 );
		}
		return [];
	}
}

$GLOBALS['wpdb'] = new TS_WPDB();

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function get_locale() { return $GLOBALS['ts_locale']; }
function switch_to_locale( $locale ) { $GLOBALS['ts_locale_stack'][] = $GLOBALS['ts_locale']; $GLOBALS['ts_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $previous = array_pop( $GLOBALS['ts_locale_stack'] ); if ( is_string( $previous ) ) $GLOBALS['ts_locale'] = $previous; return true; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['ts_meta'][ (int) $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value ) { $GLOBALS['ts_meta'][ (int) $id ][ $key ] = $value; return true; }
function delete_user_meta( $id, $key ) { unset( $GLOBALS['ts_meta'][ (int) $id ][ $key ] ); return true; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
function get_option( $key, $default = false ) { return [ 'date_format' => 'j M Y', 'time_format' => 'H:i', 'timezone_string' => 'UTC' ][ $key ] ?? $default; }
function date_i18n( $format, $timestamp ) { return date( $format, (int) $timestamp ); }
function wpautop( $value ) { return trim( (string) $value ) === '' ? '' : '<p>' . $value . '</p>'; }
function wp_kses_post( $value ) { return (string) $value; }
function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
function get_avatar_url( $id ) { return '/avatars/' . (int) $id; }
function get_userdata( $id ) { return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test', 'display_name' => 'Member ' . (int) $id ]; }
function iarf_is_user_online( $id ) { return false; }
function iarf_user_is_approved( $id ) { return true; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) {
	if ( 'iarf_async_chat_push' === $hook ) $GLOBALS['ts_push_jobs'][] = $args;
	return true;
}
function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) { return true; }
function iarf_notification_finish_delivery( ...$args ) { return true; }
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$result = $callback();
	return false !== $result;
}
function iarf_web_push_deliver( $user_id, $payload, $device_ids = [] ) {
	$GLOBALS['ts_pushes'][] = [ 'user' => (int) $user_id, 'payload' => $payload ];
	return [ 'accepted' => [ 'device-a' ], 'failed' => [] ];
}
function iarf_generate_reply_to( ...$args ) { return 'reply@example.test'; }
function iarf_build_html_email_reply_tip() { return ''; }
function iarf_build_html_email_cta_row( $link, $text ) { return '<a href="' . $link . '">' . $text . '</a>'; }
function iarf_get_email_template( $args ) { return '<html><body>' . ( $args['content'] ?? '' ) . '</body></html>'; }
function iarf_email_effective_brand() { return [ 'preference_center_url' => 'https://example.test/prefs' ]; }
function iarf_build_conversation_history_html( $items ) { return implode( ' | ', array_map( static fn( $item ) => $item['content'], $items ) ); }
function iarf_prepare_chat_email_content( $html, $sender_id, &$authorized ) { return $html; }

function wp_trim_words( $text, $num_words = 55, $more = '...' ) {
	$words = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
	return count( $words ) > $num_words ? implode( ' ', array_slice( $words, 0, $num_words ) ) . $more : implode( ' ', $words );
}
function wp_strip_all_tags( $text ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $text ) ) ); }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_date( $format, $timestamp = null, $timezone = null ) { return date( $format, $timestamp ?? time() ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function get_bloginfo( $key = '' ) { return 'Test Network'; }
function is_ssl() { return true; }

function ts_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Chat message text switch test failed: {$message}\n" );
		exit( 1 );
	}
}

function ts_reset_member( bool $show_text ): void {
	$GLOBALS['ts_meta'][7] = [
		IARF_NOTIFICATION_PREFERENCES_META_KEY => [
			'schema_version' => IARF_NOTIFICATION_PREFERENCES_VERSION,
			'email_frequency' => 'immediate',
			'push_enabled' => true,
			'in_app_enabled' => true,
			'privacy' => [ 'show_message_text' => $show_text, 'show_online' => true, 'read_receipts' => true ],
		],
	];
	$GLOBALS['ts_pushes'] = [];
	$GLOBALS['ts_emails'] = [];
}

// Messages in thread 40. Member 5 wrote them to member 7. The read time falls between message 98 and 100.
$GLOBALS['ts_messages'] = [
	98  => (object) [ 'id' => 98, 'thread_id' => 40, 'sender_id' => 7, 'content' => 'earlier-read-delta', 'type' => 'text', 'created_at' => '2026-12-25 09:50:00' ],
	100 => (object) [ 'id' => 100, 'thread_id' => 40, 'sender_id' => 5, 'content' => 'earlier-unread-gamma', 'type' => 'text', 'created_at' => '2026-12-25 10:05:00' ],
	101 => (object) [ 'id' => 101, 'thread_id' => 40, 'sender_id' => 5, 'content' => 'pending-alpha', 'type' => 'text', 'created_at' => '2026-12-25 10:20:00', 'sender_name' => 'Member 5' ],
	102 => (object) [ 'id' => 102, 'thread_id' => 40, 'sender_id' => 5, 'content' => 'pending-beta', 'type' => 'text', 'created_at' => '2026-12-25 10:25:00', 'sender_name' => 'Member 5' ],
];
$GLOBALS['ts_pending'] = [ $GLOBALS['ts_messages'][101], $GLOBALS['ts_messages'][102] ];

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/plain-text.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
// The batch watchdog is queued by delivery.php, which this test does not load.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return true; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php';

// The message request only queues the pushes; the queue runs them here, as the scheduler would.
function ts_drain_pushes(): void {
	$jobs = $GLOBALS['ts_push_jobs'] ?? [];
	$GLOBALS['ts_push_jobs'] = [];
	foreach ( $jobs as $args ) {
		iarf_process_chat_push( ...$args );
	}
}

// Push: a one-to-one message with the text on is written as before.
ts_reset_member( true );
iarf_chat_trigger_notifications( 40, 102, 5 );
ts_drain_pushes();
ts_assert( count( $GLOBALS['ts_pushes'] ) === 1, 'a one-to-one message sends one push' );
ts_assert( $GLOBALS['ts_pushes'][0]['payload']['title'] === 'New Message from Member 5' && $GLOBALS['ts_pushes'][0]['payload']['body'] === 'pending-beta', 'with the text on the push carries the excerpt as before' );

// Push: with the text off the body is empty and no words of the message reach the device.
ts_reset_member( false );
iarf_chat_trigger_notifications( 40, 102, 5 );
ts_drain_pushes();
ts_assert( count( $GLOBALS['ts_pushes'] ) === 1 && $GLOBALS['ts_pushes'][0]['payload']['body'] === '', 'with the text off a one-to-one push has no body' );
ts_assert( ! str_contains( json_encode( $GLOBALS['ts_pushes'][0]['payload'] ), 'pending-beta' ), 'with the text off the message words are absent from the push' );

// Push: a group push with the text off names the sender under the thread subject.
ts_reset_member( false );
$GLOBALS['ts_recipients'] = [ 7, 8 ];
$GLOBALS['ts_participants'] = 3;
$GLOBALS['ts_subject'] = 'Team';
iarf_chat_trigger_notifications( 40, 102, 5 );
ts_drain_pushes();
$group_push = $GLOBALS['ts_pushes'][0]['payload'] ?? [];
ts_assert( ( $group_push['title'] ?? '' ) === 'Team' && ( $group_push['body'] ?? '' ) === 'New Message from Member 5', 'a group push with the text off names the sender and the subject' );
$GLOBALS['ts_recipients'] = [ 7 ];
$GLOBALS['ts_participants'] = 2;
$GLOBALS['ts_subject'] = '';

// Push retry: the same rule holds on the path that sends to devices that did not accept the first try.
ts_reset_member( false );
iarf_process_chat_push_retry( 40, 102, 7, 1, [ 'device-a' ] );
ts_assert( count( $GLOBALS['ts_pushes'] ) === 1 && ! str_contains( json_encode( $GLOBALS['ts_pushes'][0]['payload'] ), 'pending-beta' ), 'the push retry leaves the words out with the text off' );
ts_reset_member( true );
iarf_process_chat_push_retry( 40, 102, 7, 1, [ 'device-a' ] );
ts_assert( $GLOBALS['ts_pushes'][0]['payload']['body'] === 'pending-beta', 'the push retry keeps the text with the text on' );

// Mail with the text on: the new messages and the earlier unread one are written out; the earlier read one is not.
ts_reset_member( true );
iarf_process_delayed_chat_email( 40, 102, 7, strtotime( '2026-12-25 10:25:00 UTC' ), 0 );
ts_assert( count( $GLOBALS['ts_emails'] ) === 1, 'the mail with the text on is sent once' );
$mail = $GLOBALS['ts_emails'][0];
ts_assert( str_contains( $mail['html'], 'pending-alpha' ) && str_contains( $mail['html'], 'pending-beta' ), 'the new messages are written out with the text on' );
ts_assert( str_contains( $mail['html'], 'earlier-unread-gamma' ), 'an earlier message the member has not read is written out' );
ts_assert( ! str_contains( $mail['html'], 'earlier-read-delta' ), 'an earlier message the member has read is left out of the mail' );

// Mail with the text off: no words of any message, the subject stands in for the intro, and the link stays.
ts_reset_member( false );
iarf_process_delayed_chat_email( 40, 102, 7, strtotime( '2026-12-25 10:25:00 UTC' ), 0 );
ts_assert( count( $GLOBALS['ts_emails'] ) === 1, 'the mail with the text off is sent once' );
$mail = $GLOBALS['ts_emails'][0];
foreach ( [ 'pending-alpha', 'pending-beta', 'earlier-unread-gamma', 'earlier-read-delta' ] as $words ) {
	ts_assert( ! str_contains( $mail['html'], $words ), "the mail with the text off leaves out {$words}" );
}
ts_assert( str_contains( $mail['html'], '2 unread messages from Member 5' ), 'the mail with the text off still names the sender and the count' );
ts_assert( str_contains( $mail['html'], 'https://example.test/network/messages/?thread_id=40' ), 'the mail with the text off keeps the link to the conversation' );
ts_assert( $mail['media']['authorized_attachment_ids'] === [], 'the mail with the text off attaches nothing from the messages' );

// Digest: the text is replaced with the sentence the digest already uses for a message it cannot show.
$digest_rows = [
	(object) [ 'id' => 102, 'thread_id' => 40, 'sender_id' => 5, 'content' => 'digest-words', 'type' => 'text', 'created_at' => '2026-12-25 10:25:00', 'sender_name' => 'Member 5', 'subject' => '' ],
];
$GLOBALS['ts_digest_rows'] = $digest_rows;
$window = [ 'start_sql' => '2026-12-24 00:00:00', 'end_sql' => '2026-12-26 00:00:00' ];
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';
ts_reset_member( true );
$digest_on = iarf_render_digest_unread_messages( 7, $window );
ts_assert( is_string( $digest_on ) && str_contains( $digest_on, 'digest-words' ), 'the digest carries the text with the text on' );
ts_reset_member( false );
$digest_off = iarf_render_digest_unread_messages( 7, $window );
ts_assert( is_string( $digest_off ) && ! str_contains( $digest_off, 'digest-words' ), 'the digest leaves the text out with the text off' );
ts_assert( str_contains( $digest_off, 'Open the conversation to read this message.' ), 'the digest names the message without its text' );

echo "Chat message text switch test passed.\n";
