<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_ZOOM_WEBHOOK_SECRET', 'current-zoom-webhook-secret-0123456789abcdef' );
define( 'IARF_ZOOM_WEBHOOK_SECRET_KEY_ID', 'zoom-current' );
define( 'IARF_ZOOM_WEBHOOK_SECRET_NEXT', 'next-zoom-webhook-secret-0123456789abcdef012' );
define( 'IARF_ZOOM_WEBHOOK_SECRET_NEXT_KEY_ID', 'zoom-next' );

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
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function wp_get_environment_type(): string { return 'development'; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-service-authentication-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';

final class Phase2_Webhook_Request {
    public function __construct(
        private string $body,
        private array $headers
    ) {}
    public function get_body(): string { return $this->body; }
    public function get_header( $name ): string { return $this->headers[strtolower( (string) $name )] ?? ''; }
}

final class Phase2_Webhook_Memory_Repository implements IARF_Webhook_Event_Repository {
    public array $rows = [];
    private int $next_id = 1;

    public function insert_processing( array $row ) {
        foreach ( $this->rows as $existing ) {
            if ( $existing['provider'] === $row['provider'] && $existing['event_key'] === $row['event_key'] ) {
                return false;
            }
        }
        $row['id'] = $this->next_id++;
        $this->rows[$row['id']] = $row;
        return $row['id'];
    }
    public function find( string $provider, string $event_key ) {
        foreach ( $this->rows as $row ) {
            if ( $row['provider'] === $provider && $row['event_key'] === $event_key ) return $row;
        }
        return null;
    }
    public function reclaim( int $id, int $now, int $lease_before ) {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' || $row['processing_at'] >= $lease_before ) return false;
        $row['processing_at'] = $now;
        $row['attempts']++;
        $row['updated_at'] = $now;
        return true;
    }
    public function finish( int $id, string $state, string $result_json, int $now ) {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' ) return false;
        $row['state'] = $state;
        $row['result_json'] = $result_json;
        $row['processing_at'] = 0;
        $row['completed_at'] = $now;
        $row['updated_at'] = $now;
        return true;
    }
    public function release( int $id, int $now ) {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' ) return false;
        $row['state'] = 'retryable';
        $row['processing_at'] = 0;
        $row['updated_at'] = $now;
        return true;
    }
    public function claim_retryable( int $id, int $now ) {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'retryable' ) return false;
        $row['state'] = 'processing';
        $row['processing_at'] = $now;
        $row['attempts']++;
        $row['updated_at'] = $now;
        return true;
    }
    public function cleanup( int $before, int $limit ) { return 0; }
}

function phase2_webhook_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_webhook_passes'] = ++$passes;
}

$clock = 1_780_000_000;
$provider = new IARF_Host_Config_Secret_Provider();
$repository = new Phase2_Webhook_Memory_Repository();
$event_store = new IARF_Webhook_Event_Store(
    $repository,
    static function() use ( &$clock ): int { return $clock; }
);
$adapter = new IARF_Zoom_Webhook_Adapter(
    $provider,
    static fn(): string => 'expected-account',
    static function() use ( &$clock ): int { return $clock; }
);
$framework = new IARF_Signed_Webhook_Framework(
    [ 'zoom' => $adapter ],
    $event_store,
    static fn( $provider_name, $key_id ) => false
);

function phase2_zoom_request(
    array $payload,
    string $secret,
    int $timestamp,
    string $tracking_id,
    ?string $signed_body = null
): Phase2_Webhook_Request {
    $body = (string) json_encode( $payload, JSON_UNESCAPED_SLASHES );
    $signature_body = $signed_body ?? $body;
    return new Phase2_Webhook_Request( $body, [
        'content-type' => 'application/json',
        'x-zm-request-timestamp' => (string) $timestamp,
        'x-zm-signature' => 'v0=' . hash_hmac(
            'sha256',
            "v0:{$timestamp}:{$signature_body}",
            $secret
        ),
        'x-zm-trackingid' => $tracking_id,
    ] );
}

$payload = [
    'event' => 'recording.completed',
    'event_ts' => 1_780_000_000_000,
    'payload' => [
        'account_id' => 'expected-account',
        'object' => [
            'id' => '123456789',
            'uuid' => 'fixture-meeting-uuid',
            'share_url' => 'https://us02web.zoom.us/rec/share/fixture',
        ],
    ],
];
$request = phase2_zoom_request(
    $payload,
    IARF_ZOOM_WEBHOOK_SECRET_NEXT,
    $clock,
    'tracking-fixture-001'
);
phase2_webhook_assert( $framework->authenticate( $request, 'zoom' ) === true, 'a valid next-slot Zoom signature authenticates' );
phase2_webhook_assert(
    IARF_Service_Authentication_Context::scope( $request ) === 'zoom_webhook'
        && IARF_Service_Authentication_Context::key_id( $request ) === 'zoom-next',
    'provider authentication creates process-local service proof for final route policy'
);

$mutations = 0;
$handler = static function( IARF_Verified_Webhook $event ) use ( &$mutations ) {
    $mutations++;
    return [
        'status' => 'received',
        'meeting_id' => $event->payload()['meeting_id'],
    ];
};
$first = $framework->dispatch( $request, 'zoom', $handler );
phase2_webhook_assert( ! is_wp_error( $first ) && $first['meeting_id'] === '123456789', 'verified normalized event reaches the domain command' );
phase2_webhook_assert( $mutations === 1, 'the first provider event mutates once' );
phase2_webhook_assert(
    ! str_contains( json_encode( $repository->rows ), 'tracking-fixture-001' )
        && ! str_contains( json_encode( $repository->rows ), 'expected-account' ),
    'the event ledger stores hashes rather than raw provider/account identifiers'
);

$retry = phase2_zoom_request(
    $payload,
    IARF_ZOOM_WEBHOOK_SECRET,
    $clock,
    'tracking-fixture-001'
);
phase2_webhook_assert( $framework->authenticate( $retry, 'zoom' ) === true, 'the current key remains valid during rotation' );
$retried = $framework->dispatch( $retry, 'zoom', $handler );
phase2_webhook_assert( $retried === $first && $mutations === 1, 'provider retry receives its stored result without a second mutation' );

$other_header = phase2_zoom_request( $payload, IARF_ZOOM_WEBHOOK_SECRET, $clock, 'tracking-fixture-006' );
phase2_webhook_assert( $framework->authenticate( $other_header, 'zoom' ) === true, 'a retry with another tracking header authenticates' );
$other_header_result = $framework->dispatch( $other_header, 'zoom', $handler );
phase2_webhook_assert( $other_header_result === $first && $mutations === 1, 'an unsigned tracking header does not make a retry a new event' );

$changed = $payload;
$changed['payload']['object']['share_url'] = 'https://us02web.zoom.us/rec/share/changed';
$conflict_request = phase2_zoom_request(
    $changed,
    IARF_ZOOM_WEBHOOK_SECRET,
    $clock,
    'tracking-fixture-001'
);
phase2_webhook_assert( $framework->authenticate( $conflict_request, 'zoom' ) === true, 'a changed but correctly signed body is authenticated first' );
$conflict = $framework->dispatch( $conflict_request, 'zoom', $handler );
phase2_webhook_assert(
    is_wp_error( $conflict ) && $conflict->get_error_code() === 'webhook_event_conflict',
    'reusing a provider event ID with different exact bytes fails closed'
);

$tampered = phase2_zoom_request(
    $changed,
    IARF_ZOOM_WEBHOOK_SECRET,
    $clock,
    'tracking-fixture-002',
    (string) json_encode( $payload, JSON_UNESCAPED_SLASHES )
);
phase2_webhook_assert(
    is_wp_error( $framework->authenticate( $tampered, 'zoom' ) )
        && $framework->authenticate( $tampered, 'zoom' )->get_error_code() === 'invalid_zoom_signature',
    'signature verification covers the exact body bytes before parsing'
);

$stale = phase2_zoom_request(
    $payload,
    IARF_ZOOM_WEBHOOK_SECRET,
    $clock - 600,
    'tracking-fixture-003'
);
phase2_webhook_assert(
    is_wp_error( $framework->authenticate( $stale, 'zoom' ) ),
    'stale provider timestamps are rejected'
);

$foreign = $payload;
$foreign['payload']['account_id'] = 'foreign-account';
$foreign_request = phase2_zoom_request(
    $foreign,
    IARF_ZOOM_WEBHOOK_SECRET,
    $clock,
    'tracking-fixture-004'
);
$foreign_result = $framework->authenticate( $foreign_request, 'zoom' );
phase2_webhook_assert(
    is_wp_error( $foreign_result ) && $foreign_result->get_error_code() === 'zoom_account_mismatch',
    'a signed event for another Zoom account is rejected'
);

$invalid_host = $payload;
$invalid_host['payload']['object']['share_url'] = 'https://zoom.us.attacker.test/recording';
$invalid_host_result = $framework->authenticate(
    phase2_zoom_request(
        $invalid_host,
        IARF_ZOOM_WEBHOOK_SECRET,
        $clock,
        'tracking-fixture-005'
    ),
    'zoom'
);
phase2_webhook_assert(
    is_wp_error( $invalid_host_result ) && $invalid_host_result->get_error_code() === 'invalid_zoom_webhook',
    'provider schema normalization rejects lookalike recording hosts before dispatch'
);

$validation_payload = [
    'event' => 'endpoint.url_validation',
    'payload' => [ 'plainToken' => 'validation-token' ],
];
$validation_request = phase2_zoom_request(
    $validation_payload,
    IARF_ZOOM_WEBHOOK_SECRET_NEXT,
    $clock,
    'tracking-validation-001'
);
phase2_webhook_assert( $framework->authenticate( $validation_request, 'zoom' ) === true, 'URL validation is authenticated through the same adapter' );
$validation = $framework->dispatch(
    $validation_request,
    'zoom',
    static fn( IARF_Verified_Webhook $event ) => $event->payload()['response']
);
phase2_webhook_assert(
    $validation['plainToken'] === 'validation-token'
        && $validation['encryptedToken'] === hash_hmac(
            'sha256',
            'validation-token',
            IARF_ZOOM_WEBHOOK_SECRET_NEXT
        ),
    'URL validation uses the exact secret slot that authenticated the request'
);

echo 'Phase 2 signed-webhook framework tests passed (' . (int) $GLOBALS['phase2_webhook_passes'] . " assertions).\n";
