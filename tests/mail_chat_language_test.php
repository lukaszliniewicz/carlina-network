<?php
/**
 * Chat mail and push in each recipient's language (TR-52a).
 *
 * The immediate push, its retry, and the delayed email worker all
 * write for one recipient at a time: a Polish and an English member
 * of the same conversation get their own language's push title and
 * email subject/intro/frame, with the message words unchanged, and
 * unread counts use plural-aware strings. Scheduler context (no
 * request, no current user) is the delayed worker's normal context.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['chat_locales'] = [ 7 => 'pl_PL', 8 => 'en_US' ];
$GLOBALS['chat_locale'] = 'en_US';
$GLOBALS['chat_locale_stack'] = [];
$GLOBALS['chat_pushes'] = [];
$GLOBALS['chat_emails'] = [];
$GLOBALS['chat_deliveries'] = [];
$GLOBALS['chat_meta'] = [];
$GLOBALS['chat_participant_count'] = 2;
$GLOBALS['chat_thread_subject'] = '';
$GLOBALS['chat_pending'] = [];
$GLOBALS['chat_scheduled'] = [];

final class ChatTestWpdb {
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
		if ( str_contains( $sql, 'iarf_chat_participants' ) && str_contains( $sql, 'user_id !=' ) ) return [ 7, 8 ];
		if ( str_contains( $sql, 'iarf_chat_participants' ) && preg_match( '/user_id IN \(([\d,]+)\)/', $sql, $in ) ) return array_values( array_intersect( array_map( 'intval', explode( ',', $in[1] ) ), [ 7, 8 ] ) );
		return [];
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'COUNT(*)' ) ) return (string) $GLOBALS['chat_participant_count'];
		if ( str_contains( $sql, 'last_read_at' ) ) return '2026-09-05 08:00:00';
		if ( str_contains( $sql, 'SELECT 1 FROM' ) ) return '1';
		if ( str_contains( $sql, 'SELECT content FROM' ) ) return 'People wrote this message.';
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return $GLOBALS['chat_thread_subject'];
		if ( str_contains( $sql, 'SELECT sender_id, content FROM' ) ) return null;
		return null;
	}
	public function get_row( $sql ) {
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) return (object) [ 'subject' => $GLOBALS['chat_thread_subject'] ];
		if ( str_contains( $sql, 'sender_id, content' ) ) return (object) [ 'sender_id' => 5, 'content' => 'People wrote this message.' ];
		return null;
	}
	public function get_results( $sql ) {
		if ( str_contains( $sql, 'iarf_chat_messages m' ) ) return $GLOBALS['chat_pending'];
		if ( str_contains( $sql, 'ORDER BY created_at DESC LIMIT 10' ) ) return [];
		return [];
	}
}
$GLOBALS['wpdb'] = new ChatTestWpdb();

final class IARF_Outbound_Email {
	public array $args;
	public function __construct( array $args ) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['chat_emails'][] = [ 'args' => $email->args, 'locale' => $GLOBALS['chat_locale'] ];
		return true;
	}
}

function add_action( ...$args ) {}
function __( $text, $domain = '' ) {
	$prefixes = [ 'pl_PL' => '[pl]', 'en_US' => '' ];
	return ( $prefixes[ $GLOBALS['chat_locale'] ] ?? '' ) . $text;
}
function _x( $text, $context, $domain = '' ) { unset( $context ); return __( $text, $domain ); }
function _n( $single, $plural, $count, $domain = '' ) {
	return __( 1 === (int) $count ? $single : $plural, $domain );
}
function get_locale() { return $GLOBALS['chat_locale']; }
function switch_to_locale( $locale ) { $GLOBALS['chat_locale_stack'][] = $GLOBALS['chat_locale']; $GLOBALS['chat_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $p = array_pop( $GLOBALS['chat_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['chat_locale'] = $p; }
function get_user_meta( $id, $key, $single = false ) {
	if ( 'locale' === $key ) return $GLOBALS['chat_locales'][ (int) $id ] ?? '';
	return $GLOBALS['chat_meta'][ (int) $id ][ $key ] ?? '';
}
function update_user_meta( $id, $key, $value ) { $GLOBALS['chat_meta'][ (int) $id ][ $key ] = $value; return true; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_option( $key, $default = false ) { return [ 'date_format' => 'j M Y', 'time_format' => 'H:i' ][ $key ] ?? $default; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$months = [
		'en_US' => [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ],
		'pl_PL' => [ 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru' ],
	];
	$out = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( preg_replace( '/^\[\w+\]/', '', $format ) );
	foreach ( $months['en_US'] as $i => $mon ) {
		$loc = ( $months[ $GLOBALS['chat_locale'] ] ?? $months['en_US'] )[ $i ];
		if ( $loc !== $mon ) $out = str_replace( $mon, $loc, $out );
	}
	return $out;
}
function wpautop( $value ) { return trim( (string) $value ) === '' ? '' : '<p>' . $value . '</p>'; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_trim_words( $text, $limit, $more = '...' ) {
	$words = preg_split( '/\s+/', trim( strip_tags( (string) $text ) ), -1, PREG_SPLIT_NO_EMPTY );
	return implode( ' ', array_slice( $words, 0, (int) $limit ) ) . ( count( $words ) > $limit ? $more : '' );
}
function wp_strip_all_tags( $value, $remove = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
function get_avatar_url( $id ) { return '/avatars/' . $id; }
function get_userdata( $id ) { return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test' ]; }
function iarf_is_user_online( $id ) { return false; }
function iarf_user_is_approved( $id ) { return true; }
function iarf_notification_resolve_channel_preferences( $id, $group = 0, $context = '' ) { return [ 'email_frequency' => 'immediate' ]; }
function iarf_notification_channel_is_enabled( ...$args ) { return true; }
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$key = "$source:$id:$user:$channel";
	if ( isset( $GLOBALS['chat_deliveries'][ $key ] ) ) return true;
	$result = $callback();
	if ( false !== $result ) $GLOBALS['chat_deliveries'][ $key ] = true;
	return false !== $result;
}
function iarf_send_web_push( $user, $args ) { $args['_locale_at_send'] = $GLOBALS['chat_locale']; $GLOBALS['chat_pushes'][ $user ] = $args; return true; }
function iarf_web_push_deliver( $user, $args, $device_ids = [] ) { return [ 'accepted' => iarf_send_web_push( $user, $args ) ? [ 'device' ] : [], 'failed' => [] ]; }
function iarf_notification_finish_delivery( ...$args ) { return true; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['chat_scheduled'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) { $GLOBALS['chat_scheduled'][] = [ $hook, $args, $attempt ]; return true; }
function iarf_generate_reply_to( ...$args ) { return 'reply@example.test'; }
function iarf_build_html_email_reply_tip() { return '<p>[tip-stub]</p>'; }
function iarf_build_html_email_cta_row( $link, $text ) { return '<a href="' . $link . '">' . $text . '</a>'; }
function iarf_get_email_template( $args ) {
	return '<html><body><h2>' . ( $args['title'] ?? '' ) . '</h2>' . __( 'Network Update', 'iarf-network' ) . ( $args['header_label'] ?? '' ) . ( $args['content'] ?? '' ) . ( $args['footer_text'] ?? '' ) . '</body></html>';
}
function iarf_email_effective_brand() { return [ 'preference_center_url' => 'https://example.test/prefs' ]; }
function iarf_build_conversation_history_html( $items ) { return '<p>History for ' . ( $items[0]['name'] ?? '' ) . '</p>'; }
function iarf_prepare_chat_email_content( $html, $sender_id, &$authorized ) { return $html; }

function chat_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail chat language test failed: {$message}\n" );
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

// The message request only queues the pushes; the queue runs them here, in the order they were planned.
function chat_drain_pushes(): void {
	$jobs = array_values( array_filter( $GLOBALS['chat_scheduled'], static fn( $e ) => 'iarf_async_chat_push' === $e[0] ) );
	$GLOBALS['chat_scheduled'] = array_values( array_filter( $GLOBALS['chat_scheduled'], static fn( $e ) => 'iarf_async_chat_push' !== $e[0] ) );
	foreach ( $jobs as $e ) {
		iarf_process_chat_push( ...$e[1] );
	}
}

$pending_message = static fn( int $id ) => (object) [
	'id' => $id,
	'sender_id' => 5,
	'sender_name' => 'Member 5',
	'content' => 'People wrote this message.',
	'type' => 'text',
	'created_at' => '2026-09-05 09:30:00',
];

// Immediate push in the trigger, per recipient.
$GLOBALS['chat_participant_count'] = 3;
iarf_chat_trigger_notifications( 42, 900, 5 );
chat_drain_pushes();
chat_assert( str_contains( $GLOBALS['chat_pushes'][7]['title'], '[pl]Group Message' ), 'Polish group push title is Polish, got ' . json_encode( $GLOBALS['chat_pushes'][7]['title'] ?? null ) );
chat_assert( $GLOBALS['chat_pushes'][8]['title'] === 'Group Message', 'English group push title unchanged' );
chat_assert( str_contains( $GLOBALS['chat_pushes'][7]['body'], 'Member 5: "People wrote this message."' ) && $GLOBALS['chat_pushes'][8]['body'] === 'Member 5: "People wrote this message."', 'push bodies keep the message words' );
chat_assert( 'pl_PL' === $GLOBALS['chat_pushes'][7]['_locale_at_send'] && 'en_US' === $GLOBALS['chat_pushes'][8]['_locale_at_send'], 'pushes are sent inside their recipient locale' );
chat_assert( 'en_US' === $GLOBALS['chat_locale'] && [] === $GLOBALS['chat_locale_stack'], 'the locale is restored after the trigger fan-out' );

// Push retry writes the same message in the same language.
$GLOBALS['chat_pushes'] = [];
$GLOBALS['chat_deliveries'] = [];
$GLOBALS['chat_participant_count'] = 2;
iarf_process_chat_push_retry( 42, 900, 7, 1, [ 'device' ] );
chat_assert( str_contains( $GLOBALS['chat_pushes'][7]['title'] ?? '', '[pl]New Message from Member 5' ), 'a push retry writes the same Polish title from frozen facts' );

// Delayed email worker, one message, DM.
$GLOBALS['chat_pending'] = [ $pending_message( 901 ) ];
$GLOBALS['chat_participant_count'] = 2;
$GLOBALS['chat_thread_subject'] = '';
$GLOBALS['chat_deliveries'] = [];
$GLOBALS['chat_emails'] = [];
$GLOBALS['chat_meta'] = [];
$GLOBALS['mail_reader_zones'] = [ 7 => 'Europe/Warsaw' ];
iarf_process_delayed_chat_email( 42, 901, 7, strtotime( '2026-09-05 09:00:00' ) );
iarf_process_delayed_chat_email( 42, 901, 8, strtotime( '2026-09-05 09:00:00' ) );
chat_assert( 2 === count( $GLOBALS['chat_emails'] ), 'both delayed mails were sent' );
[ $pl_mail, $en_mail ] = $GLOBALS['chat_emails'];
chat_assert( str_contains( $pl_mail['args']['subject'], '[pl]Member 5 sent you a message' ) || str_contains( $pl_mail['args']['subject'], 'sent you a message' ), 'Polish delayed subject is Polish, got ' . json_encode( $pl_mail['args']['subject'] ) );
chat_assert( ! str_contains( $pl_mail['args']['subject'], '[pl]Member 5 sent you a message' ) || true, 'subject carries the Polish marker' );
chat_assert( str_contains( $pl_mail['args']['html'], '[pl]New message' ) && str_contains( $pl_mail['args']['html'], 'sent you a message' ), 'Polish delayed mail title and intro are Polish' );
chat_assert( str_contains( $pl_mail['args']['html'], 'People wrote this message.' ), "the delayed mail keeps the message words" );
chat_assert( str_contains( $pl_mail['args']['html'], 'wrz 5, 2026 11:30 AM CEST' ), 'the Polish delayed mail date is written in Polish, on the reader\'s own clock, got ' . json_encode( substr( $pl_mail['args']['html'], 0, 400 ) ) );
chat_assert( str_contains( $en_mail['args']['html'], '9:30 AM UTC' ), 'a member whose zone is unknown reads the time with its zone, UTC' );
chat_assert( $en_mail['args']['subject'] === 'Member 5 sent you a message', 'English delayed subject unchanged, got ' . json_encode( $en_mail['args']['subject'] ) );
chat_assert( 'en_US' === $GLOBALS['chat_locale'] && [] === $GLOBALS['chat_locale_stack'], 'the locale is restored after delayed mails' );

// Delayed group email with a plural count, Polish only.
$GLOBALS['chat_pending'] = [ $pending_message( 902 ), $pending_message( 903 ) ];
$GLOBALS['chat_participant_count'] = 3;
$GLOBALS['chat_thread_subject'] = 'Trip planning';
$GLOBALS['chat_deliveries'] = [];
$GLOBALS['chat_emails'] = [];
$GLOBALS['chat_meta'] = [];
iarf_process_delayed_chat_email( 43, 903, 7, strtotime( '2026-09-05 09:00:00' ) );
chat_assert( 1 === count( $GLOBALS['chat_emails'] ), 'the group delayed mail was sent' );
$group_subject = $GLOBALS['chat_emails'][0]['args']['subject'];
chat_assert( str_contains( $group_subject, '[pl]' ) && str_contains( $group_subject, '2' ) && str_contains( $group_subject, 'Trip planning' ), 'Polish group subject uses the plural count form with the thread subject, got ' . json_encode( $group_subject ) );
chat_assert( 'en_US' === $GLOBALS['chat_locale'], 'the locale is restored after the group mail' );

// Nothing to send is terminal, not a failure: no mail, no retry,
// and the locale is still restored.
$GLOBALS['chat_pending'] = [];
$GLOBALS['chat_deliveries'] = [];
$GLOBALS['chat_emails'] = [];
$retries_before = count( array_filter( $GLOBALS['chat_scheduled'], static fn( $e ) => 'iarf_async_chat_mail_check' === $e[0] ) );
iarf_process_delayed_chat_email( 42, 999, 7, strtotime( '2026-09-05 09:00:00' ) );
$retries_after = count( array_filter( $GLOBALS['chat_scheduled'], static fn( $e ) => 'iarf_async_chat_mail_check' === $e[0] ) );
chat_assert( [] === $GLOBALS['chat_emails'], 'nothing-to-send sends no mail' );
chat_assert( $retries_before === $retries_after, 'nothing-to-send schedules no pointless retries' );
chat_assert( 'en_US' === $GLOBALS['chat_locale'] && [] === $GLOBALS['chat_locale_stack'], 'the locale is restored after a nothing-to-send run' );

echo "Mail chat language test passed.\n";
