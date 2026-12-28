<?php

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET', 'provider-event-current-secret-0123456789abcdef' );
define( 'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET_KEY_ID', 'provider-events-current' );
define( 'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET_NEXT', 'provider-event-next-secret-0123456789abcdef0000' );
define( 'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET_NEXT_KEY_ID', 'provider-events-next' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_email( $value ): string { return filter_var( trim( (string) $value ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $value ) : ''; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value ): string { return (string) json_encode( $value ); }
function add_action( ...$args ): void {}
function iarf_rate_limit_identity( $bucket, $identity, $limit, $window ) { return false; }

$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/security/class-service-authentication-context.php';
require $root . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require $root . '/wp-content/plugins/iarf-network/inc/integrations/class-replay-store.php';
require $root . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-request-verifier.php';
require $root . '/wp-content/plugins/iarf-network/inc/integrations/class-integration-gateway.php';
require $root . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-suppression-repository.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-provider-event-service.php';
require $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-provider-event-controller.php';

final class Provider_Event_Test_Request {
    public function __construct(
        private string $body,
        private array $headers,
        private string $method = 'POST',
        private string $route = '/iarf/v1/email/provider-events'
    ) {}
    public function get_body(): string { return $this->body; }
    public function get_header( $name ): string { return $this->headers[ strtolower( (string) $name ) ] ?? ''; }
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
}

final class Provider_Event_Test_Replay_Store implements IARF_Replay_Store {
    public array $claims = [];
    public function claim( $namespace, $nonce, $ttl, $now = null ) {
        $key = (string) $namespace . '|' . (string) $nonce;
        if ( isset( $this->claims[ $key ] ) ) return false;
        $this->claims[ $key ] = (int) $now + (int) $ttl;
        return true;
    }
    public function release( $namespace, $nonce ) { unset( $this->claims[ (string) $namespace . '|' . (string) $nonce ] ); return true; }
}

final class Provider_Event_Test_Event_Repository implements IARF_Webhook_Event_Repository {
    public array $rows = [];
    private int $next_id = 1;
    public function insert_processing( array $row ) {
        foreach ( $this->rows as $existing ) if ( $existing['provider'] === $row['provider'] && $existing['event_key'] === $row['event_key'] ) return false;
        $row['id'] = $this->next_id++;
        $this->rows[ $row['id'] ] = $row;
        return $row['id'];
    }
    public function find( string $provider, string $event_key ) { foreach ( $this->rows as $row ) if ( $row['provider'] === $provider && $row['event_key'] === $event_key ) return $row; return null; }
    public function reclaim( int $id, int $now, int $lease_before ) { return false; }
    public function finish( int $id, string $state, string $result_json, int $now ) { if ( ! isset( $this->rows[ $id ] ) ) return false; $this->rows[ $id ]['state'] = $state; $this->rows[ $id ]['result_json'] = $result_json; $this->rows[ $id ]['completed_at'] = $now; return true; }
    public function release( int $id, int $now ) { if ( ! isset( $this->rows[ $id ] ) ) return false; $this->rows[ $id ]['state'] = 'retryable'; return true; }
    public function claim_retryable( int $id, int $now ) { if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['state'] !== 'retryable' ) return false; $this->rows[ $id ]['state'] = 'processing'; return true; }
    public function cleanup( int $before, int $limit ) { return 0; }
}

final class Provider_Event_Test_Recorder {
    public array $events = [];
    public function record( array $event ) { $this->events[] = $event; return $event; }
}

function provider_event_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['provider_event_ingress_passes'] = ++$passes;
}

function provider_event_request( string $secret, string $key_id, string $body, int $timestamp, string $nonce, string $content_type = 'application/json' ): Provider_Event_Test_Request {
    return new Provider_Event_Test_Request( $body, [
        'content-type' => $content_type,
        'x-iarf-timestamp' => (string) $timestamp,
        'x-iarf-nonce' => $nonce,
        'x-iarf-key-id' => $key_id,
        'x-iarf-signature' => IARF_Signed_Request_Verifier::signature(
            $secret,
            IARF_Email_Provider_Event_Controller::SCOPE,
            'POST',
            '/iarf/v1/email/provider-events',
            $timestamp,
            $nonce,
            $body
        ),
        'x-iarf-correlation-id' => 'provider-ingress-fixture',
    ] );
}

function provider_event_payload( string $event_id = 'evt-1', string $event_type = 'delivered', string $recipient = 'member@example.test', int $occurred_at = 1760000000 ): string {
    return json_encode( [
        'provider' => 'mail_test',
        'event_id' => $event_id,
        'event_type' => $event_type,
        'recipient_email' => $recipient,
        'provider_message_id' => 'message-1',
        'occurred_at' => $occurred_at,
    ], JSON_UNESCAPED_SLASHES );
}

$now = 1760000000;
$provider = new IARF_Host_Config_Secret_Provider();
$current = $provider->get( IARF_Email_Provider_Event_Controller::PURPOSE, 'current' );
$next = $provider->get( IARF_Email_Provider_Event_Controller::PURPOSE, 'next' );
provider_event_assert( $current instanceof IARF_Secret_Material && $next instanceof IARF_Secret_Material, 'purpose-scoped current and next ingress secrets resolve' );
provider_event_assert( $current->key_id() !== $next->key_id() && $current->reveal() !== $next->reveal(), 'current and next ingress credentials remain independently rotatable' );

$replay = new Provider_Event_Test_Replay_Store();
$gateway = new IARF_Integration_Gateway( $provider, new IARF_Signed_Request_Verifier( $provider, $replay, static fn() => $GLOBALS['provider_event_clock'] ) );
$GLOBALS['provider_event_clock'] = $now;
$suppression_rows = [];
$suppression = new IARF_Email_Suppression_Repository( null, $suppression_rows, static fn() => $GLOBALS['provider_event_clock'] );
$event_store = new IARF_Webhook_Event_Store( new Provider_Event_Test_Event_Repository(), static fn() => $GLOBALS['provider_event_clock'] );
$recorder = new Provider_Event_Test_Recorder();
$service = new IARF_Email_Provider_Event_Service( $event_store, $suppression, $recorder, true, static fn() => $GLOBALS['provider_event_clock'] );
$controller = new IARF_Email_Provider_Event_Controller( $gateway, $service );

$body = provider_event_payload();
$request = provider_event_request( $current->reveal(), $current->key_id(), $body, $now, 'currentprovideringressnonce001' );
provider_event_assert( ! is_wp_error( $controller->verify_request( $request ) ), 'a valid current-key request authenticates before payload parsing' );
$response = $controller->receive( $request );
provider_event_assert( is_array( $response ) && $response['status'] === 'applied' && $response['event_type'] === 'delivered' && $response['operational_outcome'] === 'delivered', 'a valid normalized event is applied with a distinct provider-delivery outcome' );
provider_event_assert( ! str_contains( json_encode( $response ), 'member@example.test' ) && ! str_contains( json_encode( $response ), 'evt-1' ) && ! str_contains( json_encode( $response ), 'message-1' ), 'successful responses contain no recipient or provider identifiers' );

$next_request = provider_event_request( $next->reveal(), $next->key_id(), provider_event_payload( 'evt-next' ), $now, 'nextprovideringressnonce000001' );
provider_event_assert( ! is_wp_error( $controller->verify_request( $next_request ) ) && is_array( $controller->receive( $next_request ) ), 'a valid next-key request authenticates during rotation' );

$tampered_signature_request = provider_event_request( $current->reveal(), $current->key_id(), $body . ' ', $now, 'tamperedprovideringress00001' );
$tampered = new Provider_Event_Test_Request( $body, [
    'content-type' => 'application/json', 'x-iarf-timestamp' => (string) $now,
    'x-iarf-nonce' => 'tamperedprovideringress00001', 'x-iarf-key-id' => $current->key_id(),
    'x-iarf-signature' => $tampered_signature_request->get_header( 'x-iarf-signature' ),
] );
provider_event_assert( is_wp_error( $controller->verify_request( $tampered ) ), 'one-byte exact-body mutation fails before JSON parsing' );

$stale = provider_event_request( $current->reveal(), $current->key_id(), $body, $now - 301, 'staleprovideringressnonce000001' );
provider_event_assert( is_wp_error( $controller->verify_request( $stale ) ), 'stale signed requests are rejected at the authentication boundary' );
$bad_nonce = provider_event_request( $current->reveal(), $current->key_id(), $body, $now, 'short' );
provider_event_assert( is_wp_error( $controller->verify_request( $bad_nonce ) ), 'malformed nonces are rejected at the authentication boundary' );
$bad_key = provider_event_request( $current->reveal(), 'invalid$key', $body, $now, 'invalidkeyprovideringress001' );
provider_event_assert( is_wp_error( $controller->verify_request( $bad_key ) ), 'malformed key identifiers are rejected without normalization' );
$bad_type = provider_event_request( $current->reveal(), $current->key_id(), $body, $now, 'wrongtypeprovideringress00001', 'text/plain' );
provider_event_assert( is_wp_error( $controller->verify_request( $bad_type ) ), 'ambiguous content types are rejected before JSON parsing' );
$oversize_body = str_repeat( 'x', IARF_Email_Provider_Event_Controller::MAXIMUM_BODY_BYTES + 1 );
$oversize = provider_event_request( $current->reveal(), $current->key_id(), $oversize_body, $now, 'oversizeprovideringress000001' );
provider_event_assert( is_wp_error( $controller->verify_request( $oversize ) ), 'body-size limit is enforced before identity parsing' );

$replay_request = provider_event_request( $current->reveal(), $current->key_id(), provider_event_payload( 'evt-request-replay' ), $now, 'replayedprovideringress000001' );
provider_event_assert( ! is_wp_error( $controller->verify_request( $replay_request ) ), 'fresh signed request nonce is claimed' );
provider_event_assert( is_wp_error( $controller->verify_request( $replay_request ) ), 'the same signed request nonce is rejected at the request boundary' );

$idempotent_body = provider_event_payload( 'evt-idempotent', 'complaint', 'complaint@example.test' );
$first = provider_event_request( $current->reveal(), $current->key_id(), $idempotent_body, $now, 'idempotentprovideringress00001' );
$second = provider_event_request( $current->reveal(), $current->key_id(), $idempotent_body, $now, 'idempotentprovideringress00002' );
provider_event_assert( ! is_wp_error( $controller->verify_request( $first ) ), 'first durable provider event request authenticates' );
$first_result = $controller->receive( $first );
provider_event_assert( ! is_wp_error( $controller->verify_request( $second ) ), 'new nonce permits an idempotent provider-event retry' );
$second_result = $controller->receive( $second );
provider_event_assert( $first_result === $second_result && $suppression->check( 'complaint@example.test', 'digest' )['suppressed'] === true && ! $suppression->check( 'complaint@example.test', 'account' )['suppressed'], 'complaint replay is durable and maps only to optional suppression' );

$bounce = provider_event_request( $current->reveal(), $current->key_id(), provider_event_payload( 'evt-bounce', 'hard_bounce', 'bounce@example.test' ), $now, 'bounceprovideringressnonce00001' );
provider_event_assert( ! is_wp_error( $controller->verify_request( $bounce ) ) && ( $controller->receive( $bounce )['suppression_applied'] ?? false ), 'hard bounce is accepted through the normalized ingress' );
provider_event_assert( $suppression->check( 'bounce@example.test', 'account' )['suppressed'] === true, 'hard bounce applies global suppression' );

foreach ( [
    '{"provider":"mail_test","event_id":"evt-bad","event_type":"delivered","recipient_email":"member@example.test","provider_message_id":"message-1","occurred_at":1760000000,"unknown":true}',
    '[{"provider":"mail_test"}]',
    '{not-json',
    provider_event_payload( 'member@example.test' ),
    provider_event_payload( 'evt-unknown-provider' ) === '' ? '{}' : str_replace( '"mail_test"', '"unknown_provider"', provider_event_payload( 'evt-unknown-provider' ) ),
    provider_event_payload( 'evt-stale-event', 'failed', 'stale@example.test', $now - IARF_Email_Provider_Event_Service::MAX_EVENT_AGE_SECONDS - 1 ),
    provider_event_payload( 'evt-future-event', 'failed', 'future@example.test', $now + DAY_IN_SECONDS + 1 ),
    str_replace( '"occurred_at":1760000000', '"occurred_at":"tomorrow"', provider_event_payload( 'evt-relative-time' ) ),
] as $index => $invalid_body ) {
    $invalid = provider_event_request( $current->reveal(), $current->key_id(), $invalid_body, $now, 'strictprovideringressnonce' . str_pad( (string) $index, 4, '0', STR_PAD_LEFT ) );
    provider_event_assert( ! is_wp_error( $controller->verify_request( $invalid ) ), 'strict payload fixture authenticates before semantic validation' );
    $invalid_result = $controller->receive( $invalid );
    provider_event_assert( is_wp_error( $invalid_result ) && $invalid_result->get_error_code() === 'invalid_email_provider_event', 'strict normalized-event contract rejects malformed, batch, unsafe, unsupported, and stale payloads' );
}

$disabled = new IARF_Email_Provider_Event_Controller( $gateway, new IARF_Email_Provider_Event_Service( $event_store, $suppression, $recorder, false, static fn() => $GLOBALS['provider_event_clock'] ) );
$disabled_request = provider_event_request( $current->reveal(), $current->key_id(), provider_event_payload( 'evt-disabled' ), $now, 'disabledprovideringressnonce001' );
provider_event_assert( ! is_wp_error( $disabled->verify_request( $disabled_request ) ), 'disabled processing still authenticates the service request' );
$disabled_result = $disabled->receive( $disabled_request );
provider_event_assert( is_wp_error( $disabled_result ) && $disabled_result->get_error_code() === 'email_provider_events_unavailable' && ( $disabled_result->get_error_data()['status'] ?? 0 ) === 503, 'default-disabled provider processing returns a bounded unavailable response' );

$limited_calls = 0;
$limited_gateway = new IARF_Integration_Gateway( $provider, new IARF_Signed_Request_Verifier( $provider, new Provider_Event_Test_Replay_Store(), static fn() => $GLOBALS['provider_event_clock'] ) );
$limited = new IARF_Email_Provider_Event_Controller( $limited_gateway, $service, static function() use ( &$limited_calls ) { $limited_calls++; return $limited_calls > 1 ? new WP_Error( 'rate_limited', 'Too many requests.', [ 'status' => 429 ] ) : false; } );
$limited_one = provider_event_request( $current->reveal(), $current->key_id(), provider_event_payload( 'evt-limited-one' ), $now, 'limitoneprovideringressnonce01' );
$limited_two = provider_event_request( $current->reveal(), $current->key_id(), provider_event_payload( 'evt-limited-two' ), $now, 'limittwoprovideringressnonce01' );
provider_event_assert( ! is_wp_error( $limited->verify_request( $limited_one ) ) && is_wp_error( $limited->verify_request( $limited_two ) ), 'rate limiting runs after signature verification and before replay claim side effects' );

$unavailable_service = new IARF_Email_Provider_Event_Service( null, $suppression, $recorder, true, static fn() => $GLOBALS['provider_event_clock'] );
$unavailable = new IARF_Email_Provider_Event_Controller( $gateway, $unavailable_service );
$unavailable_request = provider_event_request( $current->reveal(), $current->key_id(), provider_event_payload( 'evt-unavailable' ), $now, 'unavailableprovideringress0001' );
provider_event_assert( ! is_wp_error( $unavailable->verify_request( $unavailable_request ) ), 'dependency-unavailable fixture authenticates first' );
$unavailable_result = $unavailable->receive( $unavailable_request );
provider_event_assert( is_wp_error( $unavailable_result ) && $unavailable_result->get_error_code() === 'email_provider_events_unavailable', 'missing event-store dependency fails closed without mutation' );

$metadata = IARF_Email_Provider_Event_Controller::route_metadata();
provider_event_assert( $metadata['authentication']['cookie_or_admin_authentication'] === false && $metadata['request']['single_event_only'] === true && $metadata['response']['contains_recipient'] === false && $metadata['configuration']['processing_enabled_by_default'] === false, 'route metadata records the service-only, strict, redacted, disabled-by-default contract' );
provider_event_assert( ! str_contains( json_encode( $metadata ), $current->reveal() ) && ! str_contains( file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-provider-event-controller.php' ), 'error_log' ), 'metadata and controller source contain no secret material or raw-event logging' );

echo 'Email provider-event ingress tests passed (' . (int) $GLOBALS['provider_event_ingress_passes'] . " assertions).\n";
