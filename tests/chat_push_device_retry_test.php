<?php
/**
 * A chat push that some of the member's devices did not accept is sent again to those devices
 * only. A device that accepted it is not sent it twice, and a device that keeps failing within
 * a day is counted once for that day.
 */

declare(strict_types=1);

namespace GuzzleHttp {
	final class Client {
		public function __construct( public array $config = [] ) {}
	}
}

namespace GuzzleHttp\Psr7 {
	final class HttpFactory {}
}

namespace Minishlink\WebPush {
	final class Subscription {
		public function __construct( public array $data ) {}

		public static function create( array $data ): self {
			return new self( $data );
		}
	}

	// The library's report class, with the calls the sender checks for; the reports this test sends are Chat_Push_Fake_Report.
	final class MessageSentReport {
		public function isSuccess(): bool { return true; }
		public function isSubscriptionExpired(): bool { return false; }
		public function getRequest() { return null; }
	}

	final class WebPush {
		/** @var string[] */
		private array $queued = [];

		public function __construct( $auth, $client = null, $requestFactory = null, $streamFactory = null ) {}

		public function queueNotification( Subscription $subscription, string $payload, array $options = [] ): void {
			$this->queued[] = (string) $subscription->data['endpoint'];
			$GLOBALS['chat_push_queued'][] = (string) $subscription->data['endpoint'];
		}

		public function flush(): \Generator {
			foreach ( $this->queued as $endpoint ) {
				yield new \Chat_Push_Fake_Report( $endpoint, $GLOBALS['chat_push_outcome'][ $endpoint ] ?? 'ok' );
			}
			$this->queued = [];
		}
	}
}

namespace {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	date_default_timezone_set( 'UTC' );
	ini_set( 'error_log', '/dev/null' );

	final class Chat_Push_Fake_Uri {
		public function __construct( private string $value ) {}
		public function __toString(): string { return $this->value; }
	}

	final class Chat_Push_Fake_Request {
		public function __construct( private string $endpoint ) {}
		public function getUri(): Chat_Push_Fake_Uri { return new Chat_Push_Fake_Uri( $this->endpoint ); }
	}

	final class Chat_Push_Fake_Report {
		public function __construct( private string $endpoint, private string $outcome ) {}
		public function getRequest(): Chat_Push_Fake_Request { return new Chat_Push_Fake_Request( $this->endpoint ); }
		public function isSuccess(): bool { return 'ok' === $this->outcome; }
		public function isSubscriptionExpired(): bool { return 'expired' === $this->outcome; }
	}

	final class Chat_Push_Fake_Wpdb {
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
			return $GLOBALS['chat_push_recipients'];
		}
		public function get_var( $sql ) {
			if ( str_contains( $sql, 'SELECT 1 FROM' ) ) return '1';
			if ( str_contains( $sql, 'COUNT(*)' ) ) return '2';
			if ( str_contains( $sql, 'SELECT content FROM' ) ) return 'Can you come at 3?';
			if ( str_contains( $sql, 'SELECT subject FROM' ) ) return '';
			return null;
		}
		public function get_row( $sql ) {
			if ( str_contains( $sql, 'sender_id, content' ) ) return (object) [ 'sender_id' => 5, 'content' => 'Can you come at 3?' ];
			return null;
		}
		public function get_results( $sql ) {
			return [];
		}
	}
	$GLOBALS['wpdb'] = new Chat_Push_Fake_Wpdb();

	$GLOBALS['chat_push_queued'] = [];
	$GLOBALS['chat_push_outcome'] = [];
	$GLOBALS['chat_push_recipients'] = [];
	$GLOBALS['chat_push_meta'] = [];
	$GLOBALS['chat_push_ledger'] = [];
	$GLOBALS['chat_push_scheduled'] = [];
	$GLOBALS['chat_push_locale'] = 'en_US';
	$GLOBALS['chat_push_locale_stack'] = [];

	function add_action( ...$args ): void {}
	function is_wp_error( $value ): bool { return false; }
	function __( $text, $domain = '' ) { return $text; }
	function _x( $text, $context, $domain = '' ) { return $text; }
	function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
	function get_locale() { return $GLOBALS['chat_push_locale']; }
	function switch_to_locale( $locale ) { $GLOBALS['chat_push_locale_stack'][] = $GLOBALS['chat_push_locale']; $GLOBALS['chat_push_locale'] = (string) $locale; return true; }
	function restore_previous_locale() { $p = array_pop( $GLOBALS['chat_push_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['chat_push_locale'] = $p; }
	function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['chat_push_meta'][ (int) $user_id ][ $key ] ?? ''; }
	function update_user_meta( $user_id, $key, $value ): bool { $GLOBALS['chat_push_meta'][ (int) $user_id ][ $key ] = $value; return true; }
	function delete_user_meta( $user_id, $key ): bool { unset( $GLOBALS['chat_push_meta'][ (int) $user_id ][ $key ] ); return true; }
	function current_time( $type, $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function esc_url_raw( $url, $protocols = null ): string { return trim( (string) $url ); }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
	function wp_http_validate_url( $url ): bool { return false !== filter_var( $url, FILTER_VALIDATE_URL ); }
	function wp_strip_all_tags( $value, $remove_breaks = false ): string { return trim( strip_tags( (string) $value ) ); }
	function wp_trim_words( $text, $limit, $more = '...' ): string {
		$words = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		return implode( ' ', array_slice( $words, 0, (int) $limit ) ) . ( count( $words ) > $limit ? $more : '' );
	}
	function get_option( $key, $default = false ) { return 'admin@example.test'; }
	function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
	function wp_next_scheduled( $hook ) { return false; }
	function wp_schedule_event( ...$args ): bool { return true; }
	function home_url( $path = '' ) { return 'https://example.test' . $path; }
	function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
	function get_avatar_url( $id ) { return '/avatars/' . (int) $id; }
	function iarf_network_name(): string { return 'Configured Network'; }
	function iarf_vapid_public_key(): string { return 'test-public-key'; }
	function iarf_vapid_private_key(): string { return 'test-private-key'; }
	function iarf_user_is_approved( $id ) { return true; }
	function iarf_notification_channel_is_enabled( ...$args ) { return true; }
	function iarf_notification_resolve_channel_preferences( $id, $group = 0, $context = '' ) { return [ 'email_frequency' => 'immediate' ]; }

	// The delivery ledger as the real one behaves for these calls: a sent row is never delivered again,
	// and any other row is claimed again by the next call.
	function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) {
		$key = "{$source_type}:{$source_id}:{$recipient_id}:{$channel}";
		if ( 'sent' === ( $GLOBALS['chat_push_ledger'][ $key ] ?? '' ) ) return true;
		$sent = (bool) $callback();
		$GLOBALS['chat_push_ledger'][ $key ] = $sent ? 'sent' : 'failed';
		return $sent;
	}

	function iarf_notification_finish_delivery( $source_type, $source_id, $recipient_id, $channel, $success, $error = '', $status_override = '' ) {
		$GLOBALS['chat_push_ledger'][ "{$source_type}:{$source_id}:{$recipient_id}:{$channel}" ] = '' !== $status_override ? $status_override : ( $success ? 'sent' : 'failed' );
	}

	function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ) {
		$GLOBALS['chat_push_scheduled'][] = [ 'hook' => $hook, 'args' => $args, 'delay' => (int) $delay ];
		return true;
	}

	function iarf_notification_schedule_retry( $hook, $args, $attempt ) {
		$attempt = (int) $attempt;
		if ( $attempt >= 5 ) return false;
		return iarf_notification_schedule_action( $hook, $args, min( HOUR_IN_SECONDS, 30 * ( 2 ** $attempt ) ) );
	}

	function chat_push_assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			fwrite( STDERR, "Chat push device retry test failed: {$message}\n" );
			exit( 1 );
		}
	}

	function chat_push_device( string $endpoint, array $overrides = [] ): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		return array_merge( [
			'schema_version' => 2,
			'id' => substr( hash( 'sha256', $endpoint ), 0, 24 ),
			'endpoint' => $endpoint,
			'keys' => [ 'p256dh' => str_repeat( 'P', 44 ), 'auth' => str_repeat( 'A', 16 ) ],
			'contentEncoding' => 'aes128gcm',
			'label' => 'Test device',
			'status' => 'active',
			'created_at' => $now,
			'updated_at' => $now,
			'last_used_at' => $now,
			'last_success_at' => '',
			'last_failure_at' => '',
			'failure_count' => 0,
			'expires_at' => '',
		], $overrides );
	}

	function chat_push_store( int $user_id, array $devices ): void {
		$GLOBALS['chat_push_meta'][ $user_id ][ IARF_Push_Device_Service::META_KEY ] = $devices;
	}

	function chat_push_stored( int $user_id ): array {
		return $GLOBALS['chat_push_meta'][ $user_id ][ IARF_Push_Device_Service::META_KEY ] ?? [];
	}

	function chat_push_retries(): array {
		return array_values( array_filter( $GLOBALS['chat_push_scheduled'], static fn( array $job ) => 'iarf_async_chat_push_retry' === $job['hook'] ) );
	}

	function chat_push_reset( array $recipients ): void {
		$GLOBALS['chat_push_queued'] = [];
		$GLOBALS['chat_push_scheduled'] = [];
		$GLOBALS['chat_push_ledger'] = [];
		$GLOBALS['chat_push_outcome'] = [];
		$GLOBALS['chat_push_recipients'] = $recipients;
	}

function iarf_network_short_name(): string { return 'IARF'; }
	if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); } }
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/plain-text.php';
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-push-device-service.php';
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-library-fit.php';
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/push.php';
function iarf_member_shows_message_text( $user_id ) { return true; } // The text switch is on by default; these tests cover other behaviour.
// The batch watchdog is queued by delivery.php, which this test does not load.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return true; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php';

	// The message request only queues the first push of each member; the queue runs it here.
	function chat_push_drain(): void {
		$jobs = array_values( array_filter( $GLOBALS['chat_push_scheduled'], static fn( array $job ) => 'iarf_async_chat_push' === $job['hook'] ) );
		$GLOBALS['chat_push_scheduled'] = array_values( array_filter( $GLOBALS['chat_push_scheduled'], static fn( array $job ) => 'iarf_async_chat_push' !== $job['hook'] ) );
		foreach ( $jobs as $job ) {
			iarf_process_chat_push( ...$job['args'] );
		}
	}

	$accepts = 'https://push.example.test/chat-laptop-accepts';
	$fails = 'https://push.example.test/chat-phone-fails';
	$fails_id = IARF_Push_Device_Service::device_id( $fails );

	// 1. One device accepts and another does not: the accepting device is sent the message once, and the retry is for the other device only.
	chat_push_reset( [ 7 ] );
	chat_push_store( 7, [ chat_push_device( $accepts ), chat_push_device( $fails ) ] );
	$GLOBALS['chat_push_outcome'][ $fails ] = 'error';
	iarf_chat_trigger_notifications( 42, 900, 5 );
	chat_push_drain();
	chat_push_assert( [ $accepts, $fails ] === $GLOBALS['chat_push_queued'], 'the first attempt goes to both devices, got ' . json_encode( $GLOBALS['chat_push_queued'] ) );
	chat_push_assert( 'sent' === ( $GLOBALS['chat_push_ledger']['chat_message:900:7:push'] ?? '' ), 'one accepting device marks the message as delivered' );
	$retries = chat_push_retries();
	chat_push_assert( 1 === count( $retries ) && [ 42, 900, 7, 1, [ $fails_id ] ] === $retries[0]['args'], 'the retry names only the device that failed, got ' . json_encode( $retries ) );

	$GLOBALS['chat_push_queued'] = [];
	$GLOBALS['chat_push_outcome'][ $fails ] = 'ok';
	iarf_process_chat_push_retry( ...$retries[0]['args'] );
	chat_push_assert( [ $fails ] === $GLOBALS['chat_push_queued'], 'the retry is sent to the failed device alone, got ' . json_encode( $GLOBALS['chat_push_queued'] ) );
	chat_push_assert( 1 === count( chat_push_retries() ), 'a retry that the device accepted queues no further retry' );

	// 2. No device accepts the message: the retry goes on to the failing device, and stops after the bounded attempts.
	chat_push_reset( [ 8 ] );
	$only = 'https://push.example.test/chat-tablet-fails';
	$only_id = IARF_Push_Device_Service::device_id( $only );
	chat_push_store( 8, [ chat_push_device( $only ) ] );
	$GLOBALS['chat_push_outcome'][ $only ] = 'error';
	iarf_chat_trigger_notifications( 42, 901, 5 );
	chat_push_drain();
	chat_push_assert( 'skipped' === ( $GLOBALS['chat_push_ledger']['chat_message:901:8:push'] ?? '' ), 'a message no device accepted is settled, so a later run cannot resend it, and its device retries carry it' );
	$job = chat_push_retries()[0];
	$seen = 1;
	$attempts = 0;
	while ( $attempts < 10 ) {
		$attempts++;
		$GLOBALS['chat_push_queued'] = [];
		iarf_process_chat_push_retry( ...$job['args'] );
		chat_push_assert( [ $only ] === $GLOBALS['chat_push_queued'], 'each retry is aimed at the failing device only' );
		$retries = chat_push_retries();
		if ( count( $retries ) === $seen ) break;
		$seen = count( $retries );
		$job = $retries[ $seen - 1 ];
	}
	chat_push_assert( 5 === $attempts, 'the retries stop after five attempts, got ' . $attempts );
	chat_push_assert( 1 === ( chat_push_stored( 8 )[0]['failure_count'] ?? null ), 'failures within one day count once against the device' );
	chat_push_assert( [ $only_id ] === ( array_column( chat_push_stored( 8 ), 'id' ) ), 'the device is kept until the daily clean-up decides otherwise' );

	// 3. A device that is gone is removed at once and nothing is retried for it.
	chat_push_reset( [ 9 ] );
	$gone = 'https://push.example.test/chat-gone';
	chat_push_store( 9, [ chat_push_device( $gone ) ] );
	$GLOBALS['chat_push_outcome'][ $gone ] = 'expired';
	iarf_chat_trigger_notifications( 42, 902, 5 );
	chat_push_drain();
	chat_push_assert( [] === chat_push_stored( 9 ), 'a device that is gone is removed' );
	chat_push_assert( [] === chat_push_retries(), 'a removed device is not retried' );

	echo "Chat push device retry test passed.\n";
}
