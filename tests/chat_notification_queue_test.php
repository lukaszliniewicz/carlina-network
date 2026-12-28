<?php
/**
 * A chat message is answered before any push goes out. The push and the mail check are queued:
 * one push job per message and member, and one mail check per member and conversation, planned
 * only for members who want immediate mail. The check mails the newest unread messages when it
 * runs, not only the message that planned it. The real delivery ledger and scheduler helper run
 * here over a small database stand-in.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

const CHAT_QUEUE_THREAD = 42;
const CHAT_QUEUE_SENDER = 5;

$GLOBALS['q_members'] = [
	7 => [ 'approved' => true, 'frequency' => 'immediate', 'push' => true ],
	8 => [ 'approved' => false, 'frequency' => 'immediate', 'push' => true ],
	9 => [ 'approved' => true, 'frequency' => 'daily', 'push' => true ],
];
$GLOBALS['q_hooks'] = [];
$GLOBALS['q_jobs'] = [];
$GLOBALS['q_messages'] = [];
$GLOBALS['q_last_read'] = [];
$GLOBALS['q_meta'] = [];
$GLOBALS['q_pushes'] = [];
$GLOBALS['q_mails'] = [];

final class ChatQueueDatabase {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public array $ledger = [];
	private array $prepared = [ '', [] ];

	public function prepare( $query, ...$args ) {
		$this->prepared = [ (string) $query, $args ];
		$sql = (string) $query;
		foreach ( $args as $arg ) {
			$value = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
			$sql = preg_replace( '/%[dsi]/', $value, $sql, 1 ) ?? $sql;
		}
		return $sql;
	}

	public function query( $sql ) {
		[ $template, $args ] = $this->prepared;
		if ( str_contains( $template, 'INSERT IGNORE' ) ) {
			$key = implode( '|', array_slice( $args, 0, 4 ) );
			if ( isset( $this->ledger[ $key ] ) ) {
				return 0;
			}
			$this->ledger[ $key ] = [ 'status' => 'processing' ];
			return 1;
		}
		if ( str_contains( $template, 'attempts = attempts + 1' ) ) {
			$key = implode( '|', array_slice( $args, 2, 4 ) );
			if ( ! isset( $this->ledger[ $key ] ) || 'failed' !== $this->ledger[ $key ]['status'] ) {
				return 0;
			}
			$this->ledger[ $key ]['status'] = 'processing';
			return 1;
		}
		return 0;
	}

	public function update( $table, array $data, array $where ) {
		$key = implode( '|', [ $where['source_type'], $where['source_id'], $where['recipient_id'], $where['channel'] ] );
		$this->ledger[ $key ] = array_merge( $this->ledger[ $key ] ?? [], $data );
		return 1;
	}

	public function get_col( $sql ) {
		if ( str_contains( $sql, 'iarf_chat_participants' ) && str_contains( $sql, 'user_id !=' ) ) {
			$sender = $this->number( $sql, '/user_id != (\d+)/' );
			return array_values( array_filter( array_keys( $GLOBALS['q_members'] ), static fn( int $id ): bool => $id !== $sender ) );
		}
		if ( str_contains( $sql, 'iarf_chat_participants' ) && preg_match( '/user_id IN \(([\d,]+)\)/', $sql, $in ) ) {
			$listed = array_map( 'intval', explode( ',', $in[1] ) );
			return array_values( array_filter( $listed, static fn( int $id ): bool => isset( $GLOBALS['q_members'][ $id ] ) && ! in_array( $id, $GLOBALS['q_left'] ?? [], true ) ) );
		}
		return [];
	}

	public function get_var( $sql ) {
		if ( str_contains( $sql, 'SELECT 1 FROM' ) ) {
			$id = $this->number( $sql, '/user_id = (\d+)/' );
			return isset( $GLOBALS['q_members'][ $id ] ) && ! in_array( $id, $GLOBALS['q_left'] ?? [], true ) ? '1' : null;
		}
		if ( str_contains( $sql, 'last_read_at' ) ) {
			return $GLOBALS['q_last_read'][ $this->number( $sql, '/user_id = (\d+)/' ) ] ?? null;
		}
		if ( str_contains( $sql, 'COUNT(*)' ) ) {
			return (string) count( $GLOBALS['q_members'] );
		}
		return null;
	}

	public function get_row( $sql ) {
		if ( str_contains( $sql, 'sender_id, content' ) ) {
			$message = $GLOBALS['q_messages'][ $this->number( $sql, '/id = (\d+)/' ) ] ?? null;
			return $message ? (object) [ 'sender_id' => $message['sender_id'], 'content' => $message['content'] ] : null;
		}
		if ( str_contains( $sql, 'SELECT subject FROM' ) ) {
			return (object) [ 'subject' => '' ];
		}
		return null;
	}

	public function get_results( $sql ) {
		if ( ! str_contains( $sql, 'iarf_chat_messages m' ) ) {
			return [];
		}
		$sender = $this->number( $sql, '/m\.sender_id != (\d+)/' );
		$after_read = null;
		if ( preg_match( "/m\.created_at > '([^']+)'/", $sql, $match ) ) {
			$after_read = $match[1];
		}
		$after_id = $this->number( $sql, '/m\.id > (\d+)/' );
		$rows = [];
		foreach ( $GLOBALS['q_messages'] as $message ) {
			if ( $message['sender_id'] === $sender || $message['id'] <= $after_id ) {
				continue;
			}
			if ( null !== $after_read && $message['created_at'] <= $after_read ) {
				continue;
			}
			$rows[] = (object) [
				'id' => $message['id'],
				'sender_id' => $message['sender_id'],
				'sender_name' => 'Member ' . $message['sender_id'],
				'content' => $message['content'],
				'created_at' => $message['created_at'],
			];
		}
		usort( $rows, static fn( object $a, object $b ): int => $a->id <=> $b->id );
		return $rows;
	}

	private function number( string $sql, string $pattern ): int {
		return preg_match( $pattern, $sql, $match ) ? (int) $match[1] : 0;
	}
}
$GLOBALS['wpdb'] = new ChatQueueDatabase();

final class IARF_Push_Device_Service {
	public function transport_devices( $user_id, $only_device_id = '' ): array {
		return isset( $GLOBALS['q_members'][ (int) $user_id ] ) ? [ [ 'id' => 'device-' . (int) $user_id ] ] : [];
	}
}
final class IARF_Outbound_Email {
	public array $args;
	public function __construct( array $args ) {
		$this->args = $args;
	}
}
final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['q_mails'][] = $email->args;
		return true;
	}
}
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string {
		return $this->message;
	}
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['q_hooks'][ $hook ][] = [ $callback, (int) $accepted_args ];
}
function add_filter( ...$args ) {}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function sanitize_key( $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ?? '' );
}
function current_time( string $type, bool $gmt = false ): string {
	return gmdate( 'Y-m-d H:i:s' );
}
function as_get_scheduled_actions( array $query, $format = 'OBJECT' ): array {
	$ids = [];
	foreach ( $GLOBALS['q_jobs'] as $index => $job ) {
		if ( $job['hook'] === $query['hook'] && $job['args'] === $query['args'] ) {
			$ids[] = $index;
		}
	}
	return $ids;
}
function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '', $unique = false ): int {
	$GLOBALS['q_jobs'][] = [ 'hook' => $hook, 'args' => $args, 'at' => (int) $timestamp ];
	return count( $GLOBALS['q_jobs'] );
}
function as_unschedule_action( $hook, $args = [], $group = '' ): int {
	foreach ( $GLOBALS['q_jobs'] as $index => $job ) {
		if ( $job['hook'] === $hook && $job['args'] === $args ) {
			unset( $GLOBALS['q_jobs'][ $index ] );
			return 1;
		}
	}
	return 0;
}

function __( $text, $domain = '' ) {
	return $text;
}
function _x( $text, $context, $domain = '' ) {
	return $text;
}
function _n( $single, $plural, $count, $domain = '' ) {
	return 1 === (int) $count ? $single : $plural;
}
function get_locale() {
	return 'en_US';
}
function switch_to_locale( $locale ) {
	return true;
}
function restore_previous_locale() {}
function get_user_meta( $id, $key, $single = false ) {
	return $GLOBALS['q_meta'][ (int) $id ][ $key ] ?? '';
}
function update_user_meta( $id, $key, $value ) {
	$GLOBALS['q_meta'][ (int) $id ][ $key ] = $value;
	return true;
}
function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $value ) {
	return trim( (string) $value );
}
function home_url( $path = '' ) {
	return 'https://example.test' . $path;
}
function get_option( $key, $default = false ) {
	return $default;
}
function wpautop( $value ) {
	return '<p>' . (string) $value . '</p>';
}
function wp_kses_post( $value ) {
	return (string) $value;
}
function wp_strip_all_tags( $value, $remove_breaks = false ) {
	return strip_tags( (string) $value );
}
function strip_shortcodes( $value ) {
	return (string) $value;
}
function wp_trim_words( $text, $limit, $more = '...' ) {
	return (string) $text;
}
function bp_core_get_user_displayname( $id ) {
	return 'Member ' . (int) $id;
}
function get_avatar_url( $id ) {
	return '/avatars/' . (int) $id;
}
function get_userdata( $id ) {
	return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test' ];
}
function iarf_is_user_online( $id ) {
	return false;
}
function iarf_user_is_approved( $id ) {
	// Stands in for a run that dies: the error leaves the job outside the ledger, so nothing catches it.
	if ( ( $GLOBALS['q_die_on'] ?? 0 ) === (int) $id ) {
		$GLOBALS['q_die_on'] = 0;
		throw new RuntimeException( 'the worker died' );
	}
	return (bool) ( $GLOBALS['q_members'][ (int) $id ]['approved'] ?? false );
}
function iarf_notification_resolve_channel_preferences( $id, $group = 0, $context = '' ) {
	return [ 'email_frequency' => $GLOBALS['q_members'][ (int) $id ]['frequency'] ?? 'immediate' ];
}
function iarf_notification_channel_is_enabled( $id, $channel, ...$rest ) {
	$member = $GLOBALS['q_members'][ (int) $id ] ?? null;
	return null !== $member && ( 'push' !== $channel || (bool) $member['push'] );
}
function iarf_web_push_deliver( $user_id, $payload, $device_ids = [], $timeout = 30 ) {
	$GLOBALS['q_pushes'][ (int) $user_id ][] = (int) $timeout;
	return [ 'accepted' => [ 'device-' . (int) $user_id ], 'failed' => [] ];
}
function iarf_generate_reply_to( ...$args ) {
	return 'reply@example.test';
}
function iarf_build_html_email_reply_tip() {
	return '';
}
function iarf_build_html_email_cta_row( $link, $text ) {
	return '<a href="' . $link . '">' . $text . '</a>';
}
function iarf_get_email_template( $args ) {
	return '<html><body>' . ( $args['content'] ?? '' ) . '</body></html>';
}
function iarf_email_effective_brand() {
	return [ 'preference_center_url' => 'https://example.test/prefs' ];
}
function iarf_build_conversation_history_html( $items ) {
	return '';
}
function iarf_prepare_chat_email_content( $html, $sender_id, &$authorized ) {
	return $html;
}
function iarf_member_shows_message_text( $user_id ) {
	return true;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php';

function chat_queue_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Chat notification queue test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Runs the queued jobs of one hook now, the way the scheduler would, and returns how many ran. */
function chat_queue_run( string $hook ): int {
	$ran = 0;
	for ( $round = 0; $round < 20; $round++ ) {
		$index = null;
		foreach ( $GLOBALS['q_jobs'] as $position => $job ) {
			if ( $job['hook'] === $hook ) {
				$index = $position;
				break;
			}
		}
		if ( null === $index ) {
			return $ran;
		}
		$job = $GLOBALS['q_jobs'][ $index ];
		unset( $GLOBALS['q_jobs'][ $index ] );
		foreach ( $GLOBALS['q_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
			call_user_func_array( $callback, array_slice( $job['args'], 0, $accepted ) );
		}
		$ran++;
	}
	return $ran;
}

/** Runs the mail checks of both the current and the legacy hook name. */
function chat_queue_run_mail_checks(): void {
	chat_queue_run( 'iarf_async_chat_mail_check' );
	chat_queue_run( 'iarf_async_chat_email_check' );
}

function chat_queue_scheduled( string $hook ): array {
	$args = [];
	foreach ( $GLOBALS['q_jobs'] as $job ) {
		if ( $job['hook'] === $hook ) {
			$args[] = $job['args'];
		}
	}
	return $args;
}

function chat_queue_reset(): void {
	$GLOBALS['q_jobs'] = [];
	$GLOBALS['q_left'] = [];
	$GLOBALS['q_pushes'] = [];
	$GLOBALS['q_mails'] = [];
	$GLOBALS['q_meta'] = [];
	$GLOBALS['q_messages'] = [];
	$GLOBALS['q_last_read'] = [ 7 => '2000-01-01 00:00:00', 8 => '2000-01-01 00:00:00', 9 => '2000-01-01 00:00:00' ];
	$GLOBALS['wpdb']->ledger = [];
}

function chat_queue_message( int $id, string $content, int $created_at ): void {
	$GLOBALS['q_messages'][ $id ] = [
		'id' => $id,
		'sender_id' => CHAT_QUEUE_SENDER,
		'content' => $content,
		'created_at' => gmdate( 'Y-m-d H:i:s', $created_at ),
	];
}

// 1. The message request sends nothing itself and plans the work for each member who should get it.
chat_queue_reset();
chat_queue_message( 900, 'Shall we meet on Tuesday?', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
chat_queue_assert( [] === $GLOBALS['q_pushes'], 'the message request sends no push, got ' . json_encode( $GLOBALS['q_pushes'] ) );
chat_queue_assert(
	[ [ CHAT_QUEUE_THREAD, 900, [ 7, 9 ] ] ] === chat_queue_scheduled( 'iarf_async_chat_push' ),
	'the approved members with push on are planned in one batch for the message, got ' . json_encode( chat_queue_scheduled( 'iarf_async_chat_push' ) )
);
chat_queue_assert(
	[ [ CHAT_QUEUE_THREAD, 7, 0 ] ] === chat_queue_scheduled( 'iarf_async_chat_mail_check' ),
	'only the member who wants immediate mail is planned a mail check, got ' . json_encode( chat_queue_scheduled( 'iarf_async_chat_mail_check' ) )
);

// 2. Three messages in one conversation leave one pending mail check per member.
chat_queue_reset();
chat_queue_message( 900, 'One.', time() );
chat_queue_message( 901, 'Two.', time() );
chat_queue_message( 902, 'Three.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 901, CHAT_QUEUE_SENDER );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 902, CHAT_QUEUE_SENDER );
chat_queue_assert( 1 === count( chat_queue_scheduled( 'iarf_async_chat_mail_check' ) ), 'a conversation keeps one pending mail check per member, got ' . count( chat_queue_scheduled( 'iarf_async_chat_mail_check' ) ) );

// 3. The push job sends once, with a short patience, and running it again sends nothing.
chat_queue_reset();
chat_queue_message( 900, 'Shall we meet on Tuesday?', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
chat_queue_run( 'iarf_async_chat_push' );
chat_queue_assert( 1 === count( $GLOBALS['q_pushes'][7] ?? [] ) && 1 === count( $GLOBALS['q_pushes'][9] ?? [] ), 'each planned member gets one push, got ' . json_encode( $GLOBALS['q_pushes'] ) );
chat_queue_assert( ! isset( $GLOBALS['q_pushes'][8] ), 'a member who is not approved gets no push' );
chat_queue_assert( $GLOBALS['q_pushes'][7][0] <= 5, 'the push waits at most a few seconds for a device, got ' . ( $GLOBALS['q_pushes'][7][0] ?? 'none' ) );
chat_queue_assert( function_exists( 'iarf_process_chat_push' ), 'the push job is a named function' );
iarf_process_chat_push( CHAT_QUEUE_THREAD, 900, [ 7 ] );
iarf_process_chat_push( CHAT_QUEUE_THREAD, 900, [ 7 ] );
chat_queue_assert( 1 === count( $GLOBALS['q_pushes'][7] ), 'a second run of the same push job sends nothing, got ' . count( $GLOBALS['q_pushes'][7] ) );

// 4. The check mails the newest unread message, although the member read the first one after it was planned.
chat_queue_reset();
$now = time();
chat_queue_message( 900, 'First message.', $now );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
$GLOBALS['q_last_read'][7] = gmdate( 'Y-m-d H:i:s', $now + 3 );
chat_queue_message( 901, 'Second message, after the read.', $now + 4 );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 901, CHAT_QUEUE_SENDER );
chat_queue_run_mail_checks();
chat_queue_assert( 1 === count( $GLOBALS['q_mails'] ), 'the newest unread message is mailed once, got ' . count( $GLOBALS['q_mails'] ) );
chat_queue_assert( str_contains( (string) $GLOBALS['q_mails'][0]['html'], 'Second message, after the read.' ), 'the mail carries the message that arrived after the member read the thread' );
chat_queue_assert( 'member7@example.test' === $GLOBALS['q_mails'][0]['to'], 'the mail goes to the member who planned it' );

// 5. Running the same check again mails nothing more.
chat_queue_run_mail_checks();
iarf_process_delayed_chat_email( CHAT_QUEUE_THREAD, 901, 7, $now, 0 );
chat_queue_assert( 1 === count( $GLOBALS['q_mails'] ), 'a second run of the check sends no second mail, got ' . count( $GLOBALS['q_mails'] ) );

// 6. A member who has read everything is not mailed.
chat_queue_reset();
chat_queue_message( 900, 'Read already.', $now );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
$GLOBALS['q_last_read'][7] = gmdate( 'Y-m-d H:i:s', $now + 5 );
chat_queue_run_mail_checks();
chat_queue_assert( [] === $GLOBALS['q_mails'], 'a member who read the message after it was sent gets no mail' );

// 7. A check queued before this release still runs, and mails from the conversation as it now stands.
chat_queue_reset();
chat_queue_message( 950, 'Queued before the release.', $now );
$GLOBALS['q_jobs'][] = [ 'hook' => 'iarf_async_chat_email_check', 'args' => [ CHAT_QUEUE_THREAD, 950, 7, $now, 0 ], 'at' => $now ];
chat_queue_run( 'iarf_async_chat_email_check' );
chat_queue_assert( 1 === count( $GLOBALS['q_mails'] ) && str_contains( (string) $GLOBALS['q_mails'][0]['html'], 'Queued before the release.' ), 'a legacy queued mail check still delivers its unread message' );

// 8. A large conversation is planned in batches of fifty before anything is sent, and a batch that dies part-way is taken up again.
chat_queue_reset();
$GLOBALS['q_members'] = [];
for ( $id = 7; $id < 127; $id++ ) {
	$GLOBALS['q_members'][ $id ] = [ 'approved' => true, 'frequency' => 'daily', 'push' => true ];
}
chat_queue_message( 900, 'Planned for a large conversation.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
chat_queue_assert( [] === $GLOBALS['q_pushes'], 'a large conversation sends nothing in the message request' );
$batch_sizes = array_map( static fn( array $args ): int => count( $args[2] ), chat_queue_scheduled( 'iarf_async_chat_push' ) );
chat_queue_assert( [ 50, 50, 20 ] === $batch_sizes, 'the members are planned in batches of fifty, got ' . json_encode( $batch_sizes ) );
$first_batch = [ CHAT_QUEUE_THREAD, 900, range( 7, 56 ) ];

$GLOBALS['q_die_on'] = 30;
$died = false;
try {
	chat_queue_run( 'iarf_async_chat_push' );
} catch ( RuntimeException $error ) {
	$died = true;
}
chat_queue_assert( $died, 'the first batch dies at member 30' );
chat_queue_assert( range( 7, 29 ) === array_keys( $GLOBALS['q_pushes'] ), 'the members before the death are pushed, got ' . json_encode( array_keys( $GLOBALS['q_pushes'] ) ) );
chat_queue_assert( in_array( $first_batch, chat_queue_scheduled( 'iarf_async_chat_push' ), true ), 'the dying batch has a watchdog queued, got ' . json_encode( chat_queue_scheduled( 'iarf_async_chat_push' ) ) );

// A second run of the batch while its watchdog is queued mails nobody new, and leaves the watchdog for the run that needs it.
iarf_process_chat_push( CHAT_QUEUE_THREAD, 900, range( 7, 56 ) );
chat_queue_assert(
	1 === count( array_filter( chat_queue_scheduled( 'iarf_async_chat_push' ), static fn( array $args ): bool => $args === $first_batch ) ),
	'a second run of a batch leaves its watchdog queued, got ' . json_encode( chat_queue_scheduled( 'iarf_async_chat_push' ) )
);

chat_queue_run( 'iarf_async_chat_push' );
$reached = array_keys( $GLOBALS['q_pushes'] );
sort( $reached );
chat_queue_assert( range( 7, 126 ) === $reached, 'every member is reached after the watchdog runs, got ' . count( $reached ) );
chat_queue_assert( [ 1 ] === array_values( array_unique( array_map( 'count', $GLOBALS['q_pushes'] ) ) ), 'no member is pushed twice after a batch dies and is taken up again' );
chat_queue_assert( [] === chat_queue_scheduled( 'iarf_async_chat_push' ), 'a finished batch leaves no watchdog behind' );

// 9. The same batch run again sends nothing.
iarf_process_chat_push( CHAT_QUEUE_THREAD, 900, range( 57, 106 ) );
chat_queue_assert( [ 1 ] === array_values( array_unique( array_map( 'count', $GLOBALS['q_pushes'] ) ) ), 'a batch that runs twice does not push again' );

// 10. A member who leaves the conversation after its batch was planned is not sent the message.
chat_queue_reset();
$GLOBALS['q_members'] = [
	7 => [ 'approved' => true, 'frequency' => 'daily', 'push' => true ],
	9 => [ 'approved' => true, 'frequency' => 'daily', 'push' => true ],
];
chat_queue_message( 900, 'Planned before member 9 left.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 900, CHAT_QUEUE_SENDER );
$GLOBALS['q_left'] = [ 9 ];
chat_queue_run( 'iarf_async_chat_push' );
chat_queue_assert(
	[ 7 ] === array_keys( $GLOBALS['q_pushes'] ),
	'a member who left the conversation after the batch was planned is not pushed, got ' . json_encode( array_keys( $GLOBALS['q_pushes'] ) )
);

echo "Chat notification queue test passed.\n";
