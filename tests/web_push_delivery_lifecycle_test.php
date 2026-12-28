<?php

declare(strict_types=1);

namespace GuzzleHttp {
    final class Client {
        public function __construct( public array $config = [] ) {
            \Push_Lifecycle_Fake_Runtime::$timeouts[] = $config['timeout'] ?? null;
        }
    }
}

namespace GuzzleHttp\Psr7 {
    final class HttpFactory {}
}

namespace Minishlink\WebPush {
    final class Subscription {
        public function __construct( public array $data ) {}

        public static function create( array $data ): self {
            if ( \Push_Lifecycle_Fake_Runtime::$throw_on_subscription ) {
                throw new \RuntimeException( 'subscription construction failed' );
            }
            return new self( $data );
        }
    }

    // The library's report class, with the calls the sender checks for; the reports this test sends are its own fakes.
    final class MessageSentReport {
        public function isSuccess(): bool { return true; }
        public function isSubscriptionExpired(): bool { return false; }
        public function getRequest() { return null; }
    }

    final class WebPush {
        public function __construct( $auth, $client = null, $requestFactory = null, $streamFactory = null ) {
            \Push_Lifecycle_Fake_Runtime::$constructor_args[] = [ $auth, $client, $requestFactory, $streamFactory ];
            if ( \Push_Lifecycle_Fake_Runtime::$throw_on_construct ) {
                throw new \RuntimeException( 'WebPush construction failed' );
            }
        }

        public function queueNotification( Subscription $subscription, string $payload, array $options = [] ): void {
            if ( \Push_Lifecycle_Fake_Runtime::$throw_on_queue ) {
                throw new \RuntimeException( 'queue failed' );
            }
            \Push_Lifecycle_Fake_Runtime::$queued[] = [
                'subscription' => $subscription,
                'payload' => $payload,
                'options' => $options,
            ];
        }

        public function flush(): \Generator {
            if ( \Push_Lifecycle_Fake_Runtime::$throw_on_flush ) {
                throw new \RuntimeException( 'flush failed' );
            }
            yield from \Push_Lifecycle_Fake_Runtime::$reports;
        }
    }
}

namespace {
    define( 'ABSPATH', __DIR__ . '/' );
    function iarf_network_name(): string { return 'Configured Network'; }
    function iarf_network_app_identity(): array {
        return [
            'theme_color' => '#1F2937',
            'badge'       => 'https://push.example.test/badge.png',
            'any'         => [ 192 => 'https://push.example.test/icon-192.png', 512 => 'https://push.example.test/icon-512.png' ],
            'maskable'    => [ 192 => 'https://push.example.test/mask-192.png', 512 => 'https://push.example.test/mask-512.png' ],
        ];
    }
    define( 'DAY_IN_SECONDS', 86400 );

    final class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    }

    final class Push_Lifecycle_Fake_Runtime {
        public static array $reports = [];
        public static array $queued = [];
        public static array $timeouts = [];
        public static array $constructor_args = [];
        public static bool $throw_on_construct = false;
        public static bool $throw_on_subscription = false;
        public static bool $throw_on_queue = false;
        public static bool $throw_on_flush = false;
    }

    final class Push_Lifecycle_Fake_Uri {
        public function __construct( private string $value ) {}
        public function __toString(): string { return $this->value; }
    }

    final class Push_Lifecycle_Fake_Request {
        public function __construct( private string $endpoint ) {}
        public function getUri(): Push_Lifecycle_Fake_Uri { return new Push_Lifecycle_Fake_Uri( $this->endpoint ); }
    }

    final class Push_Lifecycle_Fake_Report {
        public function __construct( private string $endpoint, private bool $success, private bool $expired = false ) {}
        public function getRequest(): Push_Lifecycle_Fake_Request { return new Push_Lifecycle_Fake_Request( $this->endpoint ); }
        public function isSuccess(): bool { return $this->success; }
        public function isSubscriptionExpired(): bool { return $this->expired; }
    }

    $GLOBALS['push_lifecycle_meta'] = [];
    $GLOBALS['push_lifecycle_vapid_public'] = 'test-public-key';
    $GLOBALS['push_lifecycle_vapid_private'] = 'test-private-key';
    $GLOBALS['push_lifecycle_encode_failure'] = false;
    $GLOBALS['push_lifecycle_failures'] = 0;
    date_default_timezone_set( 'UTC' );
    ini_set( 'error_log', '/dev/null' );

    function add_action( ...$args ): void {}
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
    function esc_url_raw( $url, $protocols = null ): string {
        $url = trim( (string) $url );
        if ( is_array( $protocols ) && ! in_array( strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ), $protocols, true ) ) return '';
        return $url;
    }
    function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
    function wp_http_validate_url( $url ): bool { return false !== filter_var( $url, FILTER_VALIDATE_URL ); }
    function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
    function current_time( $type, $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
    function get_user_meta( $user_id, $key, $single = false ) {
        return $GLOBALS['push_lifecycle_meta'][ (int) $user_id ][ $key ] ?? '';
    }
    function update_user_meta( $user_id, $key, $value ): bool {
        $GLOBALS['push_lifecycle_meta'][ (int) $user_id ][ $key ] = $value;
        return true;
    }
    function delete_user_meta( $user_id, $key ): bool {
        unset( $GLOBALS['push_lifecycle_meta'][ (int) $user_id ][ $key ] );
        return true;
    }
    function get_option( $key, $default = false ) { return 'admin@example.test'; }
    function iarf_vapid_public_key(): string { return (string) $GLOBALS['push_lifecycle_vapid_public']; }
    function iarf_vapid_private_key(): string { return (string) $GLOBALS['push_lifecycle_vapid_private']; }
    function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
        if ( $GLOBALS['push_lifecycle_encode_failure'] ) return false;
        return json_encode( $value, $flags, $depth );
    }
    function wp_next_scheduled( $hook ) { return false; }
    function wp_schedule_event( ...$args ): bool { return true; }

    function push_lifecycle_assert( bool $condition, string $message ): void {
        if ( $condition ) {
            echo "PASS: {$message}\n";
            return;
        }
        $GLOBALS['push_lifecycle_failures']++;
        fwrite( STDERR, "FAIL: {$message}\n" );
    }

    function push_lifecycle_device( string $endpoint, $expires_at = '', array $overrides = [] ): array {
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
            'expires_at' => $expires_at,
        ], $overrides );
    }

    function push_lifecycle_store( int $user_id, array $devices ): void {
        $GLOBALS['push_lifecycle_meta'][ $user_id ][ IARF_Push_Device_Service::META_KEY ] = $devices;
    }

    function push_lifecycle_stored( int $user_id ): array {
        $stored = $GLOBALS['push_lifecycle_meta'][ $user_id ][ IARF_Push_Device_Service::META_KEY ] ?? [];
        return is_array( $stored ) ? $stored : [];
    }

    function push_lifecycle_reset_transport(): void {
        Push_Lifecycle_Fake_Runtime::$reports = [];
        Push_Lifecycle_Fake_Runtime::$queued = [];
        Push_Lifecycle_Fake_Runtime::$timeouts = [];
        Push_Lifecycle_Fake_Runtime::$constructor_args = [];
        Push_Lifecycle_Fake_Runtime::$throw_on_construct = false;
        Push_Lifecycle_Fake_Runtime::$throw_on_subscription = false;
        Push_Lifecycle_Fake_Runtime::$throw_on_queue = false;
        Push_Lifecycle_Fake_Runtime::$throw_on_flush = false;
        $GLOBALS['push_lifecycle_encode_failure'] = false;
        $GLOBALS['push_lifecycle_vapid_public'] = 'test-public-key';
        $GLOBALS['push_lifecycle_vapid_private'] = 'test-private-key';
    }

    function push_lifecycle_report( string $endpoint, bool $success, bool $expired = false ): Push_Lifecycle_Fake_Report {
        return new Push_Lifecycle_Fake_Report( $endpoint, $success, $expired );
    }

function iarf_network_short_name(): string { return 'IARF'; }
    if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); } }
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-push-device-service.php';
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-library-fit.php';
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/push.php';
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';

    $service = new IARF_Push_Device_Service();
    $now = time();
    $past_endpoint = 'https://push.example.test/expiry-past';
    $boundary_endpoint = 'https://push.example.test/expiry-boundary';
    $future_endpoint = 'https://push.example.test/expiry-future';
    $none_endpoint = 'https://push.example.test/expiry-none';
    $empty_endpoint = 'https://push.example.test/expiry-empty';
    $invalid_endpoint = 'https://push.example.test/expiry-invalid';
    push_lifecycle_store( 101, [
        push_lifecycle_device( $past_endpoint, ( $now - 10 ) * 1000 ),
        push_lifecycle_device( $boundary_endpoint, $now * 1000 ),
        push_lifecycle_device( $future_endpoint, ( $now + 600 ) * 1000 ),
        push_lifecycle_device( $none_endpoint, null ),
        push_lifecycle_device( $empty_endpoint, '' ),
        push_lifecycle_device( $invalid_endpoint, 'not a timestamp' ),
    ] );

    $selected = $service->transport_devices( 101 );
    $selected_endpoints = array_column( $selected, 'endpoint' );
    push_lifecycle_assert( ! in_array( $past_endpoint, $selected_endpoints, true ), 'transport selection excludes an expired device immediately' );
    push_lifecycle_assert( ! in_array( $boundary_endpoint, $selected_endpoints, true ), 'transport selection excludes an expiration at the current second' );
    push_lifecycle_assert( in_array( $future_endpoint, $selected_endpoints, true ), 'transport selection retains a future expiration' );
    push_lifecycle_assert( in_array( $none_endpoint, $selected_endpoints, true ) && in_array( $empty_endpoint, $selected_endpoints, true ), 'missing and empty expiration values remain non-expiring' );
    push_lifecycle_assert( in_array( $invalid_endpoint, $selected_endpoints, true ), 'an unparseable expiration retains the existing non-expiring behavior' );
    push_lifecycle_assert( count( push_lifecycle_stored( 101 ) ) === 6, 'selection does not delete expired records while reading' );
    $future_id = substr( hash( 'sha256', $future_endpoint ), 0, 24 );
    push_lifecycle_assert( array_column( $service->transport_devices( 101, $future_id ), 'endpoint' ) === [ $future_endpoint ], 'only-device filtering keeps an eligible matching device' );
    push_lifecycle_assert( [] === $service->transport_devices( 101, substr( hash( 'sha256', $past_endpoint ), 0, 24 ) ), 'only-device filtering cannot select an expired device' );
    $other_endpoint = 'https://push.example.test/other-user';
    push_lifecycle_store( 102, [ push_lifecycle_device( $other_endpoint ) ] );
    push_lifecycle_assert( array_column( $service->transport_devices( 102 ), 'endpoint' ) === [ $other_endpoint ], 'transport selection remains scoped to the requested user' );

    $expiration_helper = new \ReflectionMethod( IARF_Push_Device_Service::class, 'expiration_is_expired' );
    $same_second = '2026-06-01 12:00:00';
    $same_second_epoch = strtotime( $same_second . ' UTC' );
    push_lifecycle_assert( true === $expiration_helper->invoke( null, $same_second, $same_second_epoch ), 'the expiration boundary treats the current second as expired' );
    push_lifecycle_assert( false === $expiration_helper->invoke( null, $same_second, $same_second_epoch - 1 ), 'the expiration boundary retains a timestamp later than now' );
    push_lifecycle_assert( false === $expiration_helper->invoke( null, '', $same_second_epoch ), 'empty expiration is non-expiring' );
    push_lifecycle_assert( false === $expiration_helper->invoke( null, 'not a timestamp', $same_second_epoch ), 'unparseable expiration is non-expiring' );

    $prune_expired_endpoint = 'https://push.example.test/prune-expired';
    $prune_boundary_endpoint = 'https://push.example.test/prune-boundary';
    $prune_future_endpoint = 'https://push.example.test/prune-future';
    $prune_stale_endpoint = 'https://push.example.test/prune-stale';
    $prune_failure_endpoint = 'https://push.example.test/prune-failure';
    $prune_unparseable_endpoint = 'https://push.example.test/prune-unparseable';
    $stale_date = gmdate( 'Y-m-d H:i:s', time() - ( IARF_Push_Device_Service::STALE_DAYS + 1 ) * DAY_IN_SECONDS );
    push_lifecycle_store( 201, [
        push_lifecycle_device( $prune_expired_endpoint, ( time() - 10 ) * 1000 ),
        push_lifecycle_device( $prune_boundary_endpoint, time() * 1000 ),
        push_lifecycle_device( $prune_future_endpoint, ( time() + 600 ) * 1000 ),
        push_lifecycle_device( $prune_stale_endpoint, '', [ 'last_used_at' => $stale_date, 'updated_at' => $stale_date, 'created_at' => $stale_date ] ),
        push_lifecycle_device( $prune_failure_endpoint, '', [ 'failure_count' => 10 ] ),
        push_lifecycle_device( $prune_unparseable_endpoint, 'not a timestamp' ),
    ] );
    push_lifecycle_assert( 4 === $service->prune_user( 201 ), 'pruning removes expired, stale, and failure-threshold devices' );
    $after_prune = array_column( push_lifecycle_stored( 201 ), 'endpoint' );
    push_lifecycle_assert( ! in_array( $prune_expired_endpoint, $after_prune, true ) && ! in_array( $prune_boundary_endpoint, $after_prune, true ), 'pruning removes expirations before and at the current second' );
    push_lifecycle_assert( in_array( $prune_future_endpoint, $after_prune, true ) && in_array( $prune_unparseable_endpoint, $after_prune, true ), 'pruning retains future and unparseable expirations' );
    push_lifecycle_assert( ! in_array( $prune_stale_endpoint, $after_prune, true ) && ! in_array( $prune_failure_endpoint, $after_prune, true ), 'pruning preserves stale-device and failure-threshold cleanup' );

    $counter_endpoint = 'https://push.example.test/counters';
    push_lifecycle_store( 202, [ push_lifecycle_device( $counter_endpoint, '', [ 'failure_count' => 4 ] ) ] );
    $service->record_delivery( 202, $counter_endpoint, true );
    $counter_device = push_lifecycle_stored( 202 )[0] ?? [];
    push_lifecycle_assert( 0 === ( $counter_device['failure_count'] ?? null ) && 'active' === ( $counter_device['status'] ?? '' ), 'successful delivery resets failures and restores active status' );
    $service->record_delivery( 202, $counter_endpoint, false );
    $service->record_delivery( 202, $counter_endpoint, false );
    $counter_device = push_lifecycle_stored( 202 )[0] ?? [];
    push_lifecycle_assert( 1 === ( $counter_device['failure_count'] ?? null ), 'failures on one day count once' );
    push_lifecycle_store( 202, [ push_lifecycle_device( $counter_endpoint, '', [ 'failure_count' => 4, 'last_failure_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ] ) ] );
    $service->record_delivery( 202, $counter_endpoint, false );
    $counter_device = push_lifecycle_stored( 202 )[0] ?? [];
    push_lifecycle_assert( 5 === ( $counter_device['failure_count'] ?? null ) && 'failing' === ( $counter_device['status'] ?? '' ), 'the five-failure status threshold is reached one day at a time' );
    $service->record_delivery( 202, $counter_endpoint, false, true );
    push_lifecycle_assert( [] === push_lifecycle_stored( 202 ), 'an expired provider report removes its device record' );

    push_lifecycle_store( 203, [ push_lifecycle_device( $past_endpoint, ( time() - 10 ) * 1000 ) ] );
    push_lifecycle_assert( 'no_push_device' === iarf_notification_push_delivery_skip_reason( 203 ), 'the real ledger preflight skips an expired-only recipient as no_push_device' );
    push_lifecycle_store( 205, [ push_lifecycle_device( 'https://push.example.test/suspended', '' ) ] );
    push_lifecycle_assert( '' === iarf_notification_push_delivery_skip_reason( 205 ), 'a recipient with a device is not skipped' );
    update_user_meta( 205, 'iarf_approval_status', 'suspended' );
    push_lifecycle_assert( 'account_suspended' === iarf_notification_push_delivery_skip_reason( 205 ), 'a suspended recipient is skipped for good, not tried again as a failure' );
    Push_Lifecycle_Fake_Runtime::$reports = [];
    push_lifecycle_assert( false === iarf_send_web_push( 203, [ 'test' => true ] ), 'expired-only direct delivery with no reports returns false' );

    $empty_user = 300;
    push_lifecycle_store( $empty_user, [] );
    push_lifecycle_reset_transport();
    push_lifecycle_assert( false === iarf_send_web_push( $empty_user, [ 'message' => 'empty' ] ), 'a recipient with no eligible subscriptions returns false' );

    $sender_user = 301;
    $sender_endpoint = 'https://push.example.test/sender-vapid';
    push_lifecycle_store( $sender_user, [ push_lifecycle_device( $sender_endpoint ) ] );
    push_lifecycle_reset_transport();
    $GLOBALS['push_lifecycle_vapid_public'] = '';
    push_lifecycle_assert( false === iarf_send_web_push( $sender_user, [ 'message' => 'missing VAPID' ] ), 'missing VAPID keys return false' );

    push_lifecycle_reset_transport();
    $GLOBALS['push_lifecycle_vapid_private'] = '';
    push_lifecycle_assert( false === iarf_send_web_push( $sender_user, [ 'message' => 'missing private VAPID key' ] ), 'a missing private VAPID key returns false' );

    push_lifecycle_reset_transport();
    $GLOBALS['push_lifecycle_encode_failure'] = true;
    push_lifecycle_assert( false === iarf_send_web_push( $sender_user, [ 'message' => "\xB1\x31" ] ), 'payload encoding failure returns false' );

    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$throw_on_queue = true;
    push_lifecycle_assert( false === iarf_send_web_push( $sender_user, [ 'message' => 'throw' ] ), 'a transport throwable returns false' );

    $success_user = 302;
    $success_endpoint = 'https://push.example.test/success-201';
    push_lifecycle_store( $success_user, [ push_lifecycle_device( $success_endpoint, '', [ 'failure_count' => 2 ] ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [ push_lifecycle_report( $success_endpoint, true ) ];
    push_lifecycle_assert( true === iarf_send_web_push( $success_user, [ 'message' => 'success' ] ), 'a successful provider report returns true' );
    $untitled = json_decode( (string) end( Push_Lifecycle_Fake_Runtime::$queued )['payload'], true );
    push_lifecycle_assert( 'Configured Network' === ( $untitled['title'] ?? '' ), 'a message without a title carries the name of the network' );
    $success_device = push_lifecycle_stored( $success_user )[0] ?? [];
    push_lifecycle_assert( 0 === ( $success_device['failure_count'] ?? null ) && '' !== ( $success_device['last_success_at'] ?? '' ), 'a successful report updates delivery counters' );
    push_lifecycle_assert( [ 30 ] === Push_Lifecycle_Fake_Runtime::$timeouts, 'the application sender retains the 30 second Guzzle timeout' );
    iarf_send_web_push( $success_user, [ 'title' => 'New message' ] );
    $titled = json_decode( (string) end( Push_Lifecycle_Fake_Runtime::$queued )['payload'], true );
    push_lifecycle_assert( 'New message' === ( $titled['title'] ?? '' ), 'a message keeps the title it has' );
    push_lifecycle_assert( 'https://push.example.test/icon-192.png' === ( $titled['app_icon'] ?? '' ) && 'https://push.example.test/badge.png' === ( $titled['app_badge'] ?? '' ), 'a message names the app icon and badge' );
    push_lifecycle_assert( ! array_key_exists( 'icon', $titled ) && ! array_key_exists( 'badge', $titled ), 'a message without a sender picture gets no icon or badge of its own' );
    iarf_send_web_push( $success_user, [ 'title' => 'Reminder', 'icon' => 'https://example.test/caller-icon.png' ] );
    $named = json_decode( (string) end( Push_Lifecycle_Fake_Runtime::$queued )['payload'], true );
    push_lifecycle_assert( 'https://example.test/caller-icon.png' === ( $named['icon'] ?? '' ) && 'https://push.example.test/icon-192.png' === ( $named['app_icon'] ?? '' ), 'a message keeps the icon its sender gives it and also names the app icon' );

    $expired_user = 303;
    $expired_endpoint = 'https://push.example.test/expired-410';
    push_lifecycle_store( $expired_user, [ push_lifecycle_device( $expired_endpoint ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [ push_lifecycle_report( $expired_endpoint, false, true ) ];
    push_lifecycle_assert( false === iarf_send_web_push( $expired_user, [ 'message' => 'expired' ] ), 'an expired-only provider report returns false' );
    push_lifecycle_assert( [] === push_lifecycle_stored( $expired_user ), 'the application sender removes an expired provider subscription' );

    $failure_user = 304;
    $failure_endpoint = 'https://push.example.test/failure-500';
    push_lifecycle_store( $failure_user, [ push_lifecycle_device( $failure_endpoint ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [ push_lifecycle_report( $failure_endpoint, false ) ];
    push_lifecycle_assert( false === iarf_send_web_push( $failure_user, [ 'message' => 'failure' ] ), 'a non-expired provider failure returns false' );
    push_lifecycle_assert( 1 === ( push_lifecycle_stored( $failure_user )[0]['failure_count'] ?? null ), 'a non-expired provider failure increments its counter' );

    $mixed_expired_user = 305;
    $mixed_success_endpoint = 'https://push.example.test/mixed-success';
    $mixed_expired_endpoint = 'https://push.example.test/mixed-expired';
    push_lifecycle_store( $mixed_expired_user, [ push_lifecycle_device( $mixed_success_endpoint ), push_lifecycle_device( $mixed_expired_endpoint ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [
        push_lifecycle_report( $mixed_success_endpoint, true ),
        push_lifecycle_report( $mixed_expired_endpoint, false, true ),
    ];
    push_lifecycle_assert( true === iarf_send_web_push( $mixed_expired_user, [ 'message' => 'mixed expired' ] ), 'success plus expired removal returns true without duplicating success' );
    $mixed_expired_after = push_lifecycle_stored( $mixed_expired_user );
    push_lifecycle_assert( 1 === count( $mixed_expired_after ) && $mixed_success_endpoint === ( $mixed_expired_after[0]['endpoint'] ?? '' ), 'mixed success and expired reports update and remove the matching records' );

    $mixed_failure_user = 306;
    $mixed_failure_success = 'https://push.example.test/mixed-failure-success';
    $mixed_failure_endpoint = 'https://push.example.test/mixed-failure';
    push_lifecycle_store( $mixed_failure_user, [ push_lifecycle_device( $mixed_failure_success ), push_lifecycle_device( $mixed_failure_endpoint ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [
        push_lifecycle_report( $mixed_failure_success, true ),
        push_lifecycle_report( $mixed_failure_endpoint, false ),
    ];
    push_lifecycle_assert( true === iarf_send_web_push( $mixed_failure_user, [ 'message' => 'mixed failure' ] ), 'success plus a non-expired failure is delivered, because one device accepted it' );
    $mixed_failure_devices = push_lifecycle_stored( $mixed_failure_user );
    $mixed_failure_counts = array_column( $mixed_failure_devices, 'failure_count', 'endpoint' );
    push_lifecycle_assert( 0 === ( $mixed_failure_counts[ $mixed_failure_success ] ?? null ) && 1 === ( $mixed_failure_counts[ $mixed_failure_endpoint ] ?? null ), 'mixed reports update each device independently' );

    $no_reports_user = 307;
    push_lifecycle_store( $no_reports_user, [ push_lifecycle_device( 'https://push.example.test/no-reports' ) ] );
    push_lifecycle_reset_transport();
    push_lifecycle_assert( false === iarf_send_web_push( $no_reports_user, [ 'message' => 'no reports' ] ), 'an empty flush iterator returns false' );

    // Each device is reported on its own: the ids of the devices that accepted and of those that failed.
    $split_ok = 'https://push.example.test/split-accepted';
    $split_failed = 'https://push.example.test/split-failed';
    push_lifecycle_store( 310, [ push_lifecycle_device( $split_ok ), push_lifecycle_device( $split_failed ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [ push_lifecycle_report( $split_ok, true ), push_lifecycle_report( $split_failed, false ) ];
    $split = iarf_web_push_deliver( 310, [ 'message' => 'split' ] );
    push_lifecycle_assert( [ IARF_Push_Device_Service::device_id( $split_ok ) ] === $split['accepted'] && [ IARF_Push_Device_Service::device_id( $split_failed ) ] === $split['failed'], 'each device is reported on its own, as accepted or failed' );

    // A retry aimed at one device is queued for that device alone.
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [ push_lifecycle_report( $split_failed, true ) ];
    $retry = iarf_web_push_deliver( 310, [ 'message' => 'retry' ], [ IARF_Push_Device_Service::device_id( $split_failed ) ] );
    $retry_endpoints = array_map( static fn( array $entry ) => $entry['subscription']->data['endpoint'], Push_Lifecycle_Fake_Runtime::$queued );
    push_lifecycle_assert( [ $split_failed ] === $retry_endpoints && [ IARF_Push_Device_Service::device_id( $split_failed ) ] === $retry['accepted'], 'a retry aimed at one device is queued for that device alone' );

    // One failure does not silence a device: its next alert, and the retry of this one through the ledger, still go out.
    $waiting = 'https://push.example.test/waiting-day';
    $waiting_id = IARF_Push_Device_Service::device_id( $waiting );
    $an_hour_ago = gmdate( 'Y-m-d H:i:s', time() - 3600 );
    push_lifecycle_store( 311, [ push_lifecycle_device( $waiting, '', [ 'failure_count' => 1, 'last_failure_at' => $an_hour_ago ] ) ] );
    push_lifecycle_assert( [ $waiting ] === array_column( $service->transport_devices( 311 ), 'endpoint' ), 'a device that failed once within the day stays in use' );

    // A device marked as failing gets no ordinary notification within the day, but a retry aimed at it still goes out.
    $failing = [ 'failure_count' => 5, 'status' => 'failing', 'last_failure_at' => $an_hour_ago ];
    push_lifecycle_store( 311, [ push_lifecycle_device( $waiting, '', $failing ) ] );
    push_lifecycle_assert( [] === $service->transport_devices( 311 ), 'a failing device gets no ordinary notification within the day' );
    push_lifecycle_assert( [ $waiting ] === array_column( $service->transport_devices( 311, [ $waiting_id ] ), 'endpoint' ), 'a retry aimed at that device still reaches it' );
    push_lifecycle_store( 311, [ push_lifecycle_device( $waiting, '', [ 'last_failure_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ] + $failing ) ] );
    push_lifecycle_assert( [ $waiting ] === array_column( $service->transport_devices( 311 ), 'endpoint' ), 'a failing device is tried again a day after its failure' );

    // A device that keeps failing, one counted day after another, is removed once the threshold is reached.
    $tenth_day = 'https://push.example.test/tenth-day';
    push_lifecycle_store( 312, [ push_lifecycle_device( $tenth_day, '', [ 'failure_count' => 9, 'last_failure_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ] ) ] );
    push_lifecycle_reset_transport();
    Push_Lifecycle_Fake_Runtime::$reports = [ push_lifecycle_report( $tenth_day, false ) ];
    iarf_send_web_push( 312, [ 'message' => 'tenth day' ] );
    push_lifecycle_assert( 10 === ( push_lifecycle_stored( 312 )[0]['failure_count'] ?? null ), 'a tenth failing day is counted' );
    push_lifecycle_assert( 1 === $service->prune_user( 312 ), 'a device that failed on ten days is removed by the daily clean-up' );

    if ( 0 !== $GLOBALS['push_lifecycle_failures'] ) {
        fwrite( STDERR, sprintf( "Web Push delivery lifecycle test failed with %d assertion(s).\n", $GLOBALS['push_lifecycle_failures'] ) );
        exit( 1 );
    }

    echo "Web Push delivery lifecycle test passed.\n";
}
