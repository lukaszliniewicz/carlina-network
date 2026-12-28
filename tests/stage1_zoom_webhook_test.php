<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_ZOOM_WEBHOOK_SECRET', '0123456789abcdef0123456789abcdef' );
define( 'IARF_ZOOM_CLIENT_SECRET', 'abcdef0123456789abcdef0123456789' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
final class Zoom_Request {
    public function __construct( private string $body, private array $headers ) {}
    public function get_body(): string { return $this->body; }
    public function get_header( $name ): string { return $this->headers[strtolower( (string) $name )] ?? ''; }
}
final class Zoom_WPDB {
    public string $prefix = 'wp_';
    public array $mutations = [];
    public array $transactions = [];
    public array $reads = [];
    public function get_results( $prepared ): array { $this->reads[] = $prepared; return []; }
    public function prepare( $query, ...$args ) { return [ $query, $args ]; }
    public function query( $prepared ) {
        if ( is_array( $prepared ) ) $this->mutations[] = $prepared;
        else $this->transactions[] = $prepared;
        return 1;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-service-authentication-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';

final class Zoom_Event_Repository implements IARF_Webhook_Event_Repository {
    public array $rows = [];
    private int $next_id = 1;
    public function insert_processing( array $row ) {
        foreach ( $this->rows as $existing ) {
            if ( $existing['provider'] === $row['provider'] && $existing['event_key'] === $row['event_key'] ) return false;
        }
        $row['id'] = $this->next_id++;
        $this->rows[$row['id']] = $row;
        return $row['id'];
    }
    public function find( string $provider, string $event_key ) {
        foreach ( $this->rows as $row ) if ( $row['provider'] === $provider && $row['event_key'] === $event_key ) return $row;
        return null;
    }
    public function reclaim( int $id, int $now, int $lease_before ) { return false; }
    public function finish( int $id, string $state, string $result_json, int $now ) {
        if ( $this->rows[$id]['state'] !== 'processing' ) return false;
        $this->rows[$id]['state'] = $state;
        $this->rows[$id]['result_json'] = $result_json;
        $this->rows[$id]['processing_at'] = 0;
        $this->rows[$id]['completed_at'] = $now;
        $this->rows[$id]['updated_at'] = $now;
        return true;
    }
    public function release( int $id, int $now ) { $this->rows[$id]['state'] = 'retryable'; return true; }
    public function claim_retryable( int $id, int $now ) { $this->rows[$id]['state'] = 'processing'; return true; }
    public function cleanup( int $before, int $limit ) { return 0; }
}

$GLOBALS['wpdb'] = new Zoom_WPDB();
$GLOBALS['zoom_options'] = [
    'iarf_zoom_account_id' => 'account-id',
    'iarf_zoom_host_user' => 'licensed-host@example.org',
    'iarf_zoom_client_id' => 'client-id',
    'iarf_zoom_client_secret' => 'stored-client-secret',
];
$GLOBALS['zoom_meeting_hook'] = [];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function wp_get_environment_type(): string { return 'development'; }
function get_option( $key, $default = false ) { return $GLOBALS['zoom_options'][$key] ?? $default; }
function update_option( $key, $value, $autoload = null ): bool { $GLOBALS['zoom_options'][$key] = $value; return true; }
function get_current_user_id(): int { return 99; }
function iarf_get_config_secret( $constant_name ) {
    return defined( $constant_name ) ? constant( $constant_name ) : new WP_Error( 'integration_not_configured' );
}
function iarf_rate_limit_identity( ...$args ) { return false; }
function iarf_security_audit_event( ...$args ): void {}
function iarf_meetings_handle_zoom_recording_completed( $meeting_id, $recording_url ): void {
    $GLOBALS['zoom_meeting_hook'][] = [ $meeting_id, $recording_url ];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';

$events = new IARF_Webhook_Event_Store( new Zoom_Event_Repository() );
$GLOBALS['iarf_webhook_framework'] = new IARF_Signed_Webhook_Framework(
    [
        'zoom' => new IARF_Zoom_Webhook_Adapter(
            new IARF_Host_Config_Secret_Provider(),
            static fn(): string => 'account-id'
        ),
    ],
    $events,
    static fn() => false,
    new IARF_WordPress_Webhook_Transaction_Boundary()
);

function zoom_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}
function zoom_request( array $payload, ?int $timestamp = null, ?string $signed_body = null, string $tracking = '' ): Zoom_Request {
    $body = (string) json_encode( $payload, JSON_UNESCAPED_SLASHES );
    $timestamp = $timestamp ?? time();
    $signature_body = $signed_body ?? $body;
    return new Zoom_Request( $body, [
        'content-type' => 'application/json',
        'x-zm-request-timestamp' => (string) $timestamp,
        'x-zm-signature' => 'v0=' . hash_hmac(
            'sha256',
            'v0:' . $timestamp . ':' . $signature_body,
            IARF_ZOOM_WEBHOOK_SECRET
        ),
        'x-zm-trackingid' => $tracking,
    ] );
}
function zoom_dispatch( IARF_LMS_Zoom_Service $service, Zoom_Request $request ) {
    $verified = $service->verify_webhook_request( $request );
    return is_wp_error( $verified ) ? $verified : $service->handle_webhook_request( $request );
}

$service = new IARF_LMS_Zoom_Service();
$settings = $service->get_settings();
zoom_assert( $settings['client_secret'] === '' && $settings['webhook_secret'] === '', 'settings never return secrets' );
zoom_assert( $settings['client_secret_configured'] && $settings['webhook_secret_configured'], 'settings report configured state' );
zoom_assert( $settings['client_secret_managed'] && $settings['webhook_secret_managed'], 'Zoom secrets are host-managed' );
zoom_assert( $settings['host_user'] === 'licensed-host@example.org' && $settings['host_user_managed'] === false, 'settings expose the non-secret configured host and whether deployment manages it' );

$validation_payload = [
    'event' => 'endpoint.url_validation',
    'payload' => [ 'plainToken' => 'zoom-validation-token' ],
];
$validation = zoom_dispatch( $service, zoom_request( $validation_payload, null, null, 'validation-001' ) );
zoom_assert( ! is_wp_error( $validation ), 'valid signed URL validation succeeds' );
zoom_assert(
    $validation['encryptedToken'] === hash_hmac( 'sha256', 'zoom-validation-token', IARF_ZOOM_WEBHOOK_SECRET ),
    'URL validation response uses the authenticating webhook secret'
);
$validation_retry = zoom_dispatch( $service, zoom_request( $validation_payload, null, null, 'validation-001' ) );
zoom_assert( $validation_retry === $validation, 'signed webhook retry returns its stored idempotent result' );

$altered = zoom_dispatch( $service, zoom_request(
    [ 'event' => 'endpoint.url_validation', 'payload' => [ 'plainToken' => 'altered' ] ],
    null,
    (string) json_encode( $validation_payload, JSON_UNESCAPED_SLASHES ),
    'validation-002'
) );
zoom_assert( is_wp_error( $altered ) && $altered->get_error_code() === 'invalid_zoom_signature', 'raw body alteration is rejected' );
$stale = zoom_dispatch( $service, zoom_request( $validation_payload, time() - 600, null, 'validation-003' ) );
zoom_assert( is_wp_error( $stale ) && $stale->get_error_code() === 'invalid_zoom_signature', 'stale webhook timestamp is rejected' );

$base_recording = [
    'event' => 'recording.completed',
    'event_ts' => (int) ( microtime( true ) * 1000 ),
    'payload' => [
        'account_id' => 'account-id',
        'object' => [
            'id' => '12345',
            'uuid' => 'meeting-uuid',
            'share_url' => 'https://us02web.zoom.us/rec/share/fixture',
        ],
    ],
];
$evil = $base_recording;
$evil['payload']['object']['share_url'] = 'https://zoom.us.attacker.test/recording';
$evil_result = zoom_dispatch( $service, zoom_request( $evil, null, null, 'recording-evil' ) );
zoom_assert( is_wp_error( $evil_result ) && $evil_result->get_error_code() === 'invalid_zoom_webhook', 'lookalike recording host is rejected' );
zoom_assert( $GLOBALS['wpdb']->mutations === [], 'invalid recording does not mutate storage' );

$valid_recording = zoom_dispatch( $service, zoom_request( $base_recording, null, null, 'recording-001' ) );
zoom_assert( ! is_wp_error( $valid_recording ) && $valid_recording['status'] === 'received', 'valid signed recording is accepted' );
zoom_assert( $GLOBALS['wpdb']->mutations === [] && count( $GLOBALS['wpdb']->reads ) === 1, 'valid recording looks up its sessions and changes none of them' );
zoom_assert( count( $GLOBALS['zoom_meeting_hook'] ) === 1, 'post-commit recording reaches the meeting integration hook' );
$recording_retry = zoom_dispatch( $service, zoom_request( $base_recording, null, null, 'recording-001' ) );
zoom_assert(
    $recording_retry === $valid_recording
        && count( $GLOBALS['wpdb']->reads ) === 1
        && count( $GLOBALS['zoom_meeting_hook'] ) === 1,
    'recording retry repeats neither the lookup nor the downstream hooks'
);

echo "Stage 1 Zoom webhook tests passed.\n";
