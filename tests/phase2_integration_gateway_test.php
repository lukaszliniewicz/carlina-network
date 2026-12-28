<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'IARF_INBOUND_EMAIL_SERVICE_SECRET', 'current-inbound-email-secret-0123456789abcdef' );
define( 'IARF_INBOUND_EMAIL_SERVICE_SECRET_KEY_ID', 'mail-current' );
define( 'IARF_INBOUND_EMAIL_SERVICE_SECRET_NEXT', 'next-inbound-email-secret-0123456789abcdef000' );
define( 'IARF_INBOUND_EMAIL_SERVICE_SECRET_NEXT_KEY_ID', 'mail-next' );
define( 'IARF_SOCKET_SERVICE_SECRET', 'socket-only-secret-0123456789abcdef0000' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

final class Phase2_Gateway_Request {
    public function __construct(
        private string $body,
        private array $headers,
        private string $method = 'POST',
        private string $route = '/iarf/v1/inbound-reply'
    ) {}
    public function get_body(): string { return $this->body; }
    public function get_header( $name ): string { return $this->headers[strtolower( (string) $name )] ?? ''; }
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
}

function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_get_environment_type(): string { return 'development'; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-service-authentication-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-replay-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-request-verifier.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-integration-gateway.php';

function phase2_gateway_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['phase2_gateway_passes'] = $passes;
}

final class Phase2_Memory_Replay_Store implements IARF_Replay_Store {
    public array $claims = [];
    public function claim( $namespace, $nonce, $ttl, $now = null ) {
        $key = (string) $namespace . '|' . (string) $nonce;
        if ( isset( $this->claims[ $key ] ) ) return false;
        $this->claims[ $key ] = (int) ( $now ?? time() ) + (int) $ttl;
        return true;
    }
    public function release( $namespace, $nonce ) {
        unset( $this->claims[(string) $namespace . '|' . (string) $nonce] );
        return true;
    }
}

$provider = new IARF_Host_Config_Secret_Provider();
$current = $provider->get( 'inbound_email_service', 'current' );
$next = $provider->get( 'inbound_email_service', 'next' );
phase2_gateway_assert( ! is_wp_error( $current ) && $current->key_id() === 'mail-current', 'current key metadata resolves' );
phase2_gateway_assert( ! is_wp_error( $next ) && $next->key_id() === 'mail-next', 'next rotation key resolves' );
phase2_gateway_assert(
    $current->reveal() !== $next->reveal(),
    'current and next slots contain purpose-scoped independent material'
);
$metadata = $provider->metadata( 'inbound_email_service' );
phase2_gateway_assert(
    $metadata['current']['configured'] && $metadata['next']['configured']
        && ! str_contains( json_encode( $metadata ), 'current-inbound-email-secret' ),
    'secret metadata is masked and contains no material'
);
phase2_gateway_assert(
    is_wp_error( $provider->get( 'zoom_webhook', 'current' ) ),
    'missing purpose configuration fails closed'
);

$clock = 1760000000;
$replay = new Phase2_Memory_Replay_Store();
$verifier = new IARF_Signed_Request_Verifier(
    $provider,
    $replay,
    static fn() => $GLOBALS['phase2_gateway_clock']
);
$gateway = new IARF_Integration_Gateway( $provider, $verifier );
$GLOBALS['phase2_gateway_clock'] = $clock;

function phase2_gateway_request(
    string $secret,
    string $key_id,
    string $body,
    int $timestamp,
    string $nonce,
    string $content_type = 'application/json'
): Phase2_Gateway_Request {
    $signature = IARF_Signed_Request_Verifier::signature(
        $secret,
        'inbound_email',
        'POST',
        '/iarf/v1/inbound-reply',
        $timestamp,
        $nonce,
        $body
    );
    return new Phase2_Gateway_Request( $body, [
        'content-type' => $content_type,
        'x-iarf-timestamp' => (string) $timestamp,
        'x-iarf-nonce' => $nonce,
        'x-iarf-key-id' => $key_id,
        'x-iarf-signature' => $signature,
        'x-iarf-correlation-id' => 'mail-fixture-001',
    ] );
}

$body = '{"address":"member39@example.org","text":"Hello","source_id":"email:fixture"}';
$request = phase2_gateway_request(
    $next->reveal(),
    $next->key_id(),
    $body,
    $clock,
    'abcdefghijklmnopqrstuvwx'
);
$authenticated = $gateway->verify_service_request(
    $request,
    'inbound_email_service',
    'inbound_email',
    [ 'maximum_body_bytes' => 65536 ]
);
phase2_gateway_assert( ! is_wp_error( $authenticated ), 'a valid next-key exact-body request authenticates during rotation' );
phase2_gateway_assert( $authenticated->key_id() === 'mail-next', 'authenticated request records only its key ID' );
phase2_gateway_assert( $authenticated->correlation_id() === 'mail-fixture-001', 'safe correlation ID is retained' );
phase2_gateway_assert(
    IARF_Service_Authentication_Context::scope( $request ) === 'inbound_email',
    'successful verification creates an unspoofable request-local service context'
);

$replayed = $gateway->verify_service_request(
    $request,
    'inbound_email_service',
    'inbound_email',
    [ 'maximum_body_bytes' => 65536 ]
);
phase2_gateway_assert(
    is_wp_error( $replayed ) && $replayed->get_error_code() === 'service_request_replayed',
    'nonce replay is rejected atomically'
);

$tampered = phase2_gateway_request(
    $next->reveal(),
    $next->key_id(),
    $body . ' ',
    $clock,
    'zyxwvutsrqponmlkjihgfedc'
);
$tampered = new Phase2_Gateway_Request(
    $body,
    [
        'content-type' => 'application/json',
        'x-iarf-timestamp' => (string) $clock,
        'x-iarf-nonce' => 'zyxwvutsrqponmlkjihgfedc',
        'x-iarf-key-id' => $next->key_id(),
        'x-iarf-signature' => $tampered->get_header( 'x-iarf-signature' ),
    ]
);
$result = $gateway->verify_service_request( $tampered, 'inbound_email_service', 'inbound_email' );
phase2_gateway_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'invalid_service_request',
    'a one-byte body change invalidates authentication'
);

$stale = phase2_gateway_request(
    $current->reveal(),
    $current->key_id(),
    $body,
    $clock - 301,
    'staletimestampnonce000000'
);
$result = $gateway->verify_service_request( $stale, 'inbound_email_service', 'inbound_email' );
phase2_gateway_assert( is_wp_error( $result ), 'stale signed requests are rejected' );

$wrong_scope_request = phase2_gateway_request(
    $current->reveal(),
    $current->key_id(),
    $body,
    $clock,
    'wrongscopefixture00000000'
);
$result = $gateway->verify_service_request( $wrong_scope_request, 'inbound_email_service', 'socket_authorize' );
phase2_gateway_assert( is_wp_error( $result ), 'a signature cannot cross service scopes' );

$ambiguous_key = phase2_gateway_request(
    $current->reveal(),
    'mail$-current',
    $body,
    $clock,
    'ambiguouskeyfixture000000'
);
$result = $gateway->verify_service_request( $ambiguous_key, 'inbound_email_service', 'inbound_email' );
phase2_gateway_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'invalid_service_request',
    'an invalid key identifier is rejected rather than normalized into a trusted key'
);

$wrong_type = phase2_gateway_request(
    $current->reveal(),
    $current->key_id(),
    $body,
    $clock,
    'wrongcontenttype000000000',
    'text/plain'
);
$result = $gateway->verify_service_request( $wrong_type, 'inbound_email_service', 'inbound_email' );
phase2_gateway_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'invalid_service_content_type',
    'service JSON endpoints reject ambiguous content types before parsing'
);

$oversized_body = str_repeat( 'x', 1025 );
$oversized = phase2_gateway_request(
    $current->reveal(),
    $current->key_id(),
    $oversized_body,
    $clock,
    'oversizedfixture000000000'
);
$result = $gateway->verify_service_request(
    $oversized,
    'inbound_email_service',
    'inbound_email',
    [ 'maximum_body_bytes' => 1024 ]
);
phase2_gateway_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'service_request_too_large',
    'body limits apply before signature or JSON processing'
);

phase2_gateway_assert(
    $provider->get( 'socket_authorize' )->reveal() !== $current->reveal(),
    'socket and inbound-email service capabilities cannot share material'
);

echo 'Phase 2 integration-gateway tests passed (' . (int) $GLOBALS['phase2_gateway_passes'] . " assertions).\n";
