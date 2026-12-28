<?php
/**
 * A chat push that falls due after the response goes out once to each device, whichever run sends it: the run after
 * the response, the push job that follows, two runs at the same time, a run that stops half-way, a device retry, or a
 * claim the database refuses. The real delivery ledger and scheduler helper run over the stand-ins of
 * chat_notification_queue_test.php.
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
			if ( in_array( (int) $args[2], $GLOBALS['q_claim_errors'] ?? [], true ) ) {
				return false;
			}
			$key = implode( '|', array_slice( $args, 0, 4 ) );
			if ( isset( $this->ledger[ $key ] ) ) {
				return 0;
			}
			$this->ledger[ $key ] = [ 'status' => 'processing' ];
			return 1;
		}
		if ( str_contains( $template, 'attempts = attempts + 1' ) ) {
			if ( in_array( (int) $args[4], $GLOBALS['q_claim_errors'] ?? [], true ) ) {
				return false;
			}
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
if ( ! function_exists( 'fastcgi_finish_request' ) ) {
	function fastcgi_finish_request(): bool {
		return true;
	}
}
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
	$user = (int) $user_id;
	$GLOBALS['q_pushes'][ $user ][] = (int) $timeout;
	$all = $GLOBALS['q_devices'][ $user ] ?? [];
	$targets = is_array( $device_ids ) && [] !== $device_ids ? array_values( array_intersect( $all, $device_ids ) ) : $all;
	$accepted = [];
	$failed = [];
	foreach ( $targets as $device ) {
		if ( $GLOBALS['q_on_send'] ) ( $GLOBALS['q_on_send'] )( $user, $device );
		if ( in_array( $device, $GLOBALS['q_failing'][ $user ] ?? [], true ) ) {
			$failed[] = $device;
			continue;
		}
		$GLOBALS['q_device_sends'][ $user ][ $device ] = ( $GLOBALS['q_device_sends'][ $user ][ $device ] ?? 0 ) + 1;
		$accepted[] = $device;
	}
	return [ 'accepted' => $accepted, 'failed' => $failed ];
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

if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/after-response.php';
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


// ---- Pushes that fall due after the response ----
// Each member has two devices. $GLOBALS['q_failing'] makes a device send fail, $GLOBALS['q_on_send'] runs before each
// device send (to model an overlapping run, or to end the shared budget), and $GLOBALS['q_claim_errors'] makes the
// database refuse a member's claim.

$GLOBALS['q_members'] = [
	7 => [ 'approved' => true, 'frequency' => 'daily', 'push' => true ],
	9 => [ 'approved' => true, 'frequency' => 'daily', 'push' => true ],
	11 => [ 'approved' => true, 'frequency' => 'daily', 'push' => true ],
];
$GLOBALS['q_devices'] = [ 7 => [ 'd1', 'd2' ], 9 => [ 'd1', 'd2' ], 11 => [ 'd1', 'd2' ] ];

function ca_reset(): void {
	chat_queue_reset();
	$GLOBALS['q_failing'] = [];
	$GLOBALS['q_device_sends'] = [];
	$GLOBALS['q_on_send'] = null;
	$GLOBALS['q_claim_errors'] = [];
	IARF_After_Response::$available = null;
}

/** Every device of the three members got the message exactly once, or not at all when the member is not in $members. */
function ca_each_device_once( array $members, string $label ): void {
	foreach ( [ 7, 9, 11 ] as $member ) {
		foreach ( [ 'd1', 'd2' ] as $device ) {
			$count = $GLOBALS['q_device_sends'][ $member ][ $device ] ?? 0;
			$want = in_array( $member, $members, true ) ? 1 : 0;
			chat_queue_assert( $want === $count, "{$label}: member {$member} device {$device} should get the message {$want} time(s), got {$count}" );
		}
	}
}

/** The push jobs (and watchdogs, which share their arguments) of one message that are still pending. */
function ca_push_jobs( int $msg_id ): array {
	return array_values( array_filter(
		$GLOBALS['q_jobs'],
		static fn( array $job ): bool => 'iarf_async_chat_push' === $job['hook'] && $job['args'][1] === $msg_id
	) );
}

/** Runs the first pending job of a hook for one message, the way the scheduler would, and reports whether there was one. */
function ca_run_first( string $hook, int $msg_id ): bool {
	foreach ( $GLOBALS['q_jobs'] as $index => $job ) {
		if ( $job['hook'] === $hook && $job['args'][1] === $msg_id ) {
			unset( $GLOBALS['q_jobs'][ $index ] );
			foreach ( $GLOBALS['q_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
				call_user_func_array( $callback, array_slice( $job['args'], 0, $accepted ) );
			}
			return true;
		}
	}
	return false;
}

// 1. The request sends nothing. It plans one push job for the three members, due in 90 seconds, because the response finishes first.
ca_reset();
chat_queue_message( 901, 'Shall we meet on Tuesday?', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 901, CHAT_QUEUE_SENDER );
chat_queue_assert( [] === $GLOBALS['q_device_sends'], 'the request sends no push before its response is finished, got ' . json_encode( $GLOBALS['q_device_sends'] ) );
$jobs = ca_push_jobs( 901 );
chat_queue_assert( 1 === count( $jobs ), 'one push job plans the members, got ' . count( $jobs ) );
$members = $jobs[0]['args'][2];
sort( $members );
chat_queue_assert( [ CHAT_QUEUE_THREAD, 901 ] === array_slice( $jobs[0]['args'], 0, 2 ) && [ 7, 9, 11 ] === $members, 'the job names the three members, got ' . json_encode( $jobs[0]['args'] ) );
$due_in = $jobs[0]['at'] - time();
chat_queue_assert( $due_in >= 85 && $due_in <= 95, "the push job is due in about 90 seconds when the response will finish first, got {$due_in} s" );

// 2. The after-response run sends each device once, and the job goes when the run has been through the whole batch.
iarf_after_response_flush();
ca_each_device_once( [ 7, 9, 11 ], 'after the response' );
chat_queue_assert( [] === ca_push_jobs( 901 ), 'the job is removed once the run has been through the whole batch' );

// 3. Without a finished response (no fastcgi_finish_request, another server) nothing is collected: the job is due at once,
// and the request still sends nothing.
ca_reset();
IARF_After_Response::$available = false;
chat_queue_message( 902, 'Without a response to finish.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 902, CHAT_QUEUE_SENDER );
chat_queue_assert( [] === $GLOBALS['q_device_sends'], 'without a finished response the request sends nothing either' );
$jobs = ca_push_jobs( 902 );
chat_queue_assert( 1 === count( $jobs ) && $jobs[0]['at'] <= time() + 1, 'without a finished response the push job is due at once, got ' . json_encode( array_column( $jobs, 'at' ) ) );
iarf_after_response_flush();
chat_queue_assert( [] === $GLOBALS['q_device_sends'], 'nothing runs after the response when there was no response to finish' );
ca_run_first( 'iarf_async_chat_push', 902 );
ca_each_device_once( [ 7, 9, 11 ], 'the job, when there was no response' );

// 4. The after-response run stops half-way: the budget ends during member 9's second device. The run keeps member 7 and 9,
// leaves the job for member 11, and the job then sends the rest, each device still getting the message once.
ca_reset();
chat_queue_message( 903, 'Stopped half-way.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 903, CHAT_QUEUE_SENDER );
$GLOBALS['q_on_send'] = static function ( int $user, string $device ): void {
	if ( 9 === $user && 'd2' === $device ) {
		iarf_after_response_set_deadline( 0.0 );
	}
};
iarf_after_response_flush();
$GLOBALS['q_on_send'] = null;
ca_each_device_once( [ 7, 9 ], 'the after-response run, stopped' );
$left = ca_push_jobs( 903 );
chat_queue_assert( 1 === count( $left ) && [ CHAT_QUEUE_THREAD, 903, [ 7, 9, 11 ] ] === $left[0]['args'], 'a batch the after-response run did not finish keeps its job' );
ca_run_first( 'iarf_async_chat_push', 903 );
ca_each_device_once( [ 7, 9, 11 ], 'stopped half-way, then the job' );
chat_queue_assert( [] === ca_push_jobs( 903 ), 'the job is gone once it has been through the batch' );

// 5. The after-response run and the job overlap: the job starts while the run is sending member 9's first device.
// Member 9 is held by the run, so the job skips it; the run then finishes member 9 and skips member 11, which the job sent.
ca_reset();
chat_queue_message( 904, 'Overlapping runs.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 904, CHAT_QUEUE_SENDER );
$overlapped = false;
$GLOBALS['q_on_send'] = static function ( int $user, string $device ) use ( &$overlapped ): void {
	if ( ! $overlapped && 9 === $user && 'd1' === $device ) {
		$overlapped = true;
		ca_run_first( 'iarf_async_chat_push', 904 );
	}
};
iarf_after_response_flush();
$GLOBALS['q_on_send'] = null;
chat_queue_assert( $overlapped, 'the job ran during the after-response run' );
ca_each_device_once( [ 7, 9, 11 ], 'overlapping runs' );
chat_queue_assert( [] === ca_push_jobs( 904 ), 'no job or watchdog is left after overlapping runs' );

// 6. Every device of member 9 fails in the after-response run, and the budget then ends. The member counts as sent, so
// the job does not send it again; the device retry sends it to the two devices that failed, once each.
ca_reset();
chat_queue_message( 905, 'Devices fail first.', time() );
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 905, CHAT_QUEUE_SENDER );
$GLOBALS['q_failing'][9] = [ 'd1', 'd2' ];
$GLOBALS['q_on_send'] = static function ( int $user, string $device ): void {
	if ( 9 === $user && 'd2' === $device ) {
		iarf_after_response_set_deadline( 0.0 );
	}
};
iarf_after_response_flush();
$GLOBALS['q_on_send'] = null;
$GLOBALS['q_failing'][9] = [];
ca_run_first( 'iarf_async_chat_push', 905 );
chat_queue_assert( ca_run_first( 'iarf_async_chat_push_retry', 905 ), 'the failed devices of member 9 are queued for a device retry' );
ca_each_device_once( [ 7, 9, 11 ], 'a member whose devices failed, then the device retry' );

// 7. A device retry with no device list sends nothing. The list names the devices that failed, and an empty one would
// reach every device of the member past the ledger.
ca_reset();
chat_queue_message( 906, 'No device list.', time() );
iarf_process_chat_push_retry( CHAT_QUEUE_THREAD, 906, 9, 1, [] );
chat_queue_assert( [] === $GLOBALS['q_device_sends'], 'a device retry with no device list sends nothing, got ' . json_encode( $GLOBALS['q_device_sends'] ) );

// 8. The database refuses member 11's claim. That member is not sent anything by the run, and the batch keeps its
// watchdog, so a later run sends member 11 once through the ledger.
ca_reset();
chat_queue_message( 907, 'Database hiccup.', time() );
IARF_After_Response::$available = false;
iarf_chat_trigger_notifications( CHAT_QUEUE_THREAD, 907, CHAT_QUEUE_SENDER );
IARF_After_Response::$available = null;
$GLOBALS['q_claim_errors'] = [ 11 ];
ca_run_first( 'iarf_async_chat_push', 907 );
ca_each_device_once( [ 7, 9 ], 'the run with a refused claim' );
$pending = ca_push_jobs( 907 );
chat_queue_assert( 1 === count( $pending ) && [ CHAT_QUEUE_THREAD, 907, [ 7, 9, 11 ] ] === $pending[0]['args'], 'a batch with a refused claim keeps its watchdog, got ' . json_encode( array_column( $pending, 'args' ) ) );
$GLOBALS['q_claim_errors'] = [];
ca_run_first( 'iarf_async_chat_push', 907 );
ca_each_device_once( [ 7, 9, 11 ], 'the later run' );
chat_queue_assert( [] === ca_push_jobs( 907 ), 'the watchdog goes once a run has been through the whole batch' );

echo "Chat push after the response test passed.\n";
