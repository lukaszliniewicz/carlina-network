<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private mixed $data, private int $status = 200 ) {}
    public function get_data(): mixed { return $this->data; }
    public function get_status(): int { return $this->status; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( mixed $value ): mixed { return $value; }
function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
function get_current_user_id(): int { return 7; }
function current_user_can( string $capability ): bool { return (bool) ( $GLOBALS['admin_zoom_is_admin'] ?? false ) && 'manage_options' === $capability; }
function add_action( mixed ...$args ): void {}
function register_rest_route( string $namespace, string $route, array $definition ): void { $GLOBALS['admin_zoom_routes'][] = [ $namespace, $route, $definition ]; }

$GLOBALS['admin_zoom_is_admin'] = true;
$GLOBALS['admin_zoom_routes'] = [];
$GLOBALS['admin_zoom_options'] = [
    'iarf_zoom_account_id' => 'account-id',
    'iarf_zoom_client_id'  => 'client-id',
    'iarf_zoom_host_user'  => 'host@example.test',
];
$GLOBALS['admin_zoom_transient'] = false;
$GLOBALS['admin_zoom_http_calls'] = [];
$GLOBALS['admin_zoom_reconcile_responses'] = [];
$GLOBALS['admin_zoom_create_response'] = [
    'status' => 201,
    'body'   => json_encode( [
        'id'       => '985001',
        'join_url' => 'https://us02web.zoom.us/j/985001',
        'start_url'=> 'https://us02web.zoom.us/s/secret-host-url',
        'password' => 'provider-secret',
        'status'   => 'waiting',
    ] ),
];

function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['admin_zoom_options'][ $key ] ?? $default; }
function iarf_get_config_secret( string $key ): string { return 'client-secret'; }
function get_transient( string $key ): mixed { return $GLOBALS['admin_zoom_transient']; }
function set_transient( string $key, mixed $value, int $ttl ): bool { $GLOBALS['admin_zoom_transient'] = $value; return true; }
function delete_transient( string $key ): bool { $GLOBALS['admin_zoom_transient'] = false; return true; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }

function wp_remote_get( string $url, array $args = [] ): array|WP_Error {
    $GLOBALS['admin_zoom_http_calls'][] = [ 'method' => 'GET', 'url' => $url, 'args' => $args ];
    if ( ! empty( $GLOBALS['admin_zoom_reconcile_responses'] ) ) return array_shift( $GLOBALS['admin_zoom_reconcile_responses'] );
    return [ 'status' => 200, 'body' => json_encode( [ 'meetings' => [], 'next_page_token' => '' ] ) ];
}

function wp_remote_post( string $url, array $args = [] ): array|WP_Error {
    $GLOBALS['admin_zoom_http_calls'][] = [ 'method' => 'POST', 'url' => $url, 'args' => $args ];
    if ( str_contains( $url, '/oauth/token' ) ) {
        return [ 'status' => 200, 'body' => json_encode( [ 'access_token' => 'access-token', 'expires_in' => 3600 ] ) ];
    }
    $response = $GLOBALS['admin_zoom_create_response'];
    if ( $response instanceof WP_Error ) return $response;
    return $response;
}

function wp_remote_retrieve_response_code( array $response ): int { return (int) ( $response['status'] ?? 0 ); }
function wp_remote_retrieve_body( array $response ): string { return (string) ( $response['body'] ?? '' ); }

/** Minimal idempotency seam for exercising the controller contract in a CLI test. */
final class IARF_Request_Idempotency_Claim {
    public function __construct(
        public int $id,
        public bool $fresh,
        public string $key,
        public mixed $stored = null,
        public int $http_status = 200,
        public string $state = 'processing'
    ) {}
    public function is_fresh(): bool { return $this->fresh; }
    public function status(): int { return $this->http_status; }
    public function is_recovery(): bool { return 'recovering' === $this->state; }
    public function effect_key( string $effect ): string { return 'iarf-' . $effect . '-' . hash( 'sha256', $this->key ); }
}

final class IARF_Request_Idempotency_Store {
    public const MIN_KEY_LENGTH = 16;
    public const MAX_KEY_LENGTH = 128;
    public const KEY_PATTERN = '^[A-Za-z0-9_.:-]{16,128}$';
    private static array $rows = [];
    private static int $next_id = 1;

    public static function key_from_request( mixed $request, array $params = [] ): string|WP_Error {
        $body = trim( (string) ( $params['idempotency_key'] ?? '' ) );
        $header = is_object( $request ) && method_exists( $request, 'get_header' ) ? trim( (string) $request->get_header( 'Idempotency-Key' ) ) : '';
        if ( '' !== $body && '' !== $header && ! hash_equals( $body, $header ) ) return new WP_Error( 'idempotency_key_mismatch', 'Keys differ.', [ 'status' => 400 ] );
        $key = '' !== $body ? $body : $header;
        if ( '' === $key ) return '';
        if ( ! preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/', $key ) ) return new WP_Error( 'invalid_idempotency_key', 'Invalid key.', [ 'status' => 400 ] );
        return $key;
    }

    public function claim( int $actor_id, string $operation, string $key, array $payload ): IARF_Request_Idempotency_Claim|WP_Error {
        $row_key = $actor_id . ':' . $operation . ':' . hash( 'sha256', $key );
        $payload_hash = hash( 'sha256', json_encode( $payload ) );
        if ( isset( self::$rows[ $row_key ] ) ) {
            $row = self::$rows[ $row_key ];
            if ( $row['payload_hash'] !== $payload_hash ) return new WP_Error( 'idempotency_conflict', 'Different input.', [ 'status' => 409 ] );
            if ( 'completed' === $row['state'] ) return new IARF_Request_Idempotency_Claim( $row['id'], false, $key, $row['response'], $row['status'], 'completed' );
            if ( 'ambiguous' === $row['state'] && ! empty( $row['lease_expired'] ) ) return new WP_Error( 'idempotency_recovery_required', 'Reconciliation is required.', [ 'status' => 409 ] );
            return new WP_Error( 'idempotency_in_progress', 'Equivalent request is still in progress.', [ 'status' => 409 ] );
        }
        self::$rows[ $row_key ] = [ 'id' => self::$next_id++, 'payload_hash' => $payload_hash, 'state' => 'processing', 'response' => null, 'status' => 200, 'lease_expired' => false ];
        return new IARF_Request_Idempotency_Claim( self::$rows[ $row_key ]['id'], true, $key );
    }

    public function mark_ambiguous( IARF_Request_Idempotency_Claim $claim ): bool {
        foreach ( self::$rows as &$row ) {
            if ( $row['id'] === $claim->id && 'processing' === $row['state'] ) { $row['state'] = 'ambiguous'; return true; }
        }
        return false;
    }

    public function recover_ambiguous( int $actor_id, string $operation, string $key, array $payload ): IARF_Request_Idempotency_Claim|WP_Error {
        $row_key = $actor_id . ':' . $operation . ':' . hash( 'sha256', $key );
        $payload_hash = hash( 'sha256', json_encode( $payload ) );
        $row = self::$rows[ $row_key ] ?? null;
        if ( ! is_array( $row ) || 'ambiguous' !== $row['state'] || empty( $row['lease_expired'] ) ) return new WP_Error( 'idempotency_recovery_required', 'Not recoverable.', [ 'status' => 409 ] );
        if ( $row['payload_hash'] !== $payload_hash ) return new WP_Error( 'idempotency_conflict', 'Different input.', [ 'status' => 409 ] );
        self::$rows[ $row_key ]['state'] = 'processing';
        self::$rows[ $row_key ]['lease_expired'] = false;
        return new IARF_Request_Idempotency_Claim( $row['id'], true, $key, null, 200, 'recovering' );
    }

    public static function expire_ambiguity( int $actor_id, string $operation, string $key ): void {
        $row_key = $actor_id . ':' . $operation . ':' . hash( 'sha256', $key );
        if ( isset( self::$rows[ $row_key ] ) ) self::$rows[ $row_key ]['lease_expired'] = true;
    }

    public function complete( IARF_Request_Idempotency_Claim $claim, array $response, int $status = 200 ): bool {
        foreach ( self::$rows as &$row ) {
            if ( $row['id'] === $claim->id ) { $row['state'] = 'completed'; $row['response'] = $response; $row['status'] = $status; return true; }
        }
        return false;
    }

    public function release( IARF_Request_Idempotency_Claim $claim ): bool {
        foreach ( self::$rows as $key => $row ) if ( $row['id'] === $claim->id ) { unset( self::$rows[ $key ]); return true; }
        return false;
    }

    public function replay( IARF_Request_Idempotency_Claim $claim ): array {
        return array_merge( (array) $claim->stored, [ 'idempotency_replay' => true, 'replayed' => true ] );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-standalone-zoom-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-admin-zoom-controller.php';

final class AdminZoomRequest {
    public function __construct( private array $json, private array $headers = [] ) {}
    public function get_json_params(): array { return $this->json; }
    public function get_header( string $name ): string { return $this->headers[ strtolower( $name ) ] ?? ''; }
}

final class TestZoomProvider extends IARF_LMS_Zoom_Service {
    public array $responses = [];
    public int $calls = 0;
    public function create_standalone_meeting( array $params, $effect_key = '' ) {
        $this->calls++;
        return array_shift( $this->responses );
    }
}

function admin_zoom_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Admin Zoom creation test failed: {$message}\n" );
        exit( 1 );
    }
}

$future = gmdate( 'Y-m-d\\TH:i:s\\Z', time() + 3600 );
$base = [
    'topic'            => 'Administrator planning session',
    'start_at'         => $future,
    'timezone'         => 'UTC',
    'duration_minutes' => 45,
    'agenda'           => str_repeat( 'a', 1922 ),
    'idempotency_key'  => 'admin-zoom-key-0001',
];

$provider = new TestZoomProvider();
$provider->responses = [ [ 'id' => '123', 'join_url' => 'https://us02web.zoom.us/j/123', 'status' => 'waiting' ] ];
$controller = new IARF_Admin_Zoom_Controller( new IARF_Standalone_Zoom_Service( $provider ) );

$GLOBALS['admin_zoom_is_admin'] = false;
$unauthorized = $controller->create_meeting( new AdminZoomRequest( $base ) );
admin_zoom_assert( is_wp_error( $unauthorized ) && 'rest_forbidden' === $unauthorized->get_error_code(), 'non-administrator cannot call the creation callback' );
$GLOBALS['admin_zoom_is_admin'] = true;

$invalid = $controller->create_meeting( new AdminZoomRequest( array_merge( $base, [ 'start_at' => '2020-01-01T00:00:00Z' ] ) ) );
admin_zoom_assert( is_wp_error( $invalid ) && 'invalid_zoom_start_at' === $invalid->get_error_code(), 'past start_at is rejected before the provider call' );
$invalid_calendar = $controller->create_meeting( new AdminZoomRequest( array_merge( $base, [ 'start_at' => '2030-02-31T12:00:00Z' ] ) ) );
admin_zoom_assert( is_wp_error( $invalid_calendar ) && 'invalid_zoom_start_at' === $invalid_calendar->get_error_code(), 'an impossible RFC3339 calendar date is rejected instead of normalized' );
$invalid_duration = $controller->create_meeting( new AdminZoomRequest( array_merge( $base, [ 'duration_minutes' => 1441, 'idempotency_key' => 'admin-zoom-key-0002' ] ) ) );
admin_zoom_assert( is_wp_error( $invalid_duration ) && 'invalid_zoom_duration' === $invalid_duration->get_error_code(), 'duration above the Zoom bound is rejected' );
$agenda_too_long = $controller->create_meeting( new AdminZoomRequest( array_merge( $base, [ 'agenda' => str_repeat( 'a', 1923 ), 'idempotency_key' => 'admin-zoom-key-0004' ] ) ) );
admin_zoom_assert( is_wp_error( $agenda_too_long ) && 'invalid_zoom_agenda' === $agenda_too_long->get_error_code(), 'agenda space is reserved for the provider reconciliation marker' );
$missing_key = $controller->create_meeting( new AdminZoomRequest( array_diff_key( $base, [ 'idempotency_key' => true ] ) ) );
admin_zoom_assert( is_wp_error( $missing_key ) && 'idempotency_required' === $missing_key->get_error_code(), 'creation requires a stable idempotency key' );
admin_zoom_assert( 0 === $provider->calls, 'invalid requests never reach the provider' );

$first = $controller->create_meeting( new AdminZoomRequest( $base ) );
admin_zoom_assert( $first instanceof WP_REST_Response && 201 === $first->get_status(), 'valid creation at the exact agenda boundary returns 201' );
admin_zoom_assert( [ 'id', 'join_url', 'start_at', 'timezone', 'duration_minutes', 'status' ] === array_keys( $first->get_data() ), 'response is deliberately shaped' );
$replay = $controller->create_meeting( new AdminZoomRequest( $base ) );
admin_zoom_assert( $replay instanceof WP_REST_Response && true === ( $replay->get_data()['idempotency_replay'] ?? false ), 'successful retry replays the bounded response' );
admin_zoom_assert( 1 === $provider->calls, 'idempotent replay does not call Zoom twice' );

$provider->responses[] = new WP_Error( 'zoom_create_failed', 'provider secret body', [ 'status' => 503, 'zoom_error' => 'sensitive provider detail', 'ambiguous' => true, 'retryable' => true ] );
$ambiguous_payload = array_merge( $base, [ 'idempotency_key' => 'admin-zoom-key-0003' ] );
$ambiguous = $controller->create_meeting( new AdminZoomRequest( $ambiguous_payload ) );
admin_zoom_assert( is_wp_error( $ambiguous ) && 'zoom_create_failed' === $ambiguous->get_error_code(), 'provider failures are normalized to a safe public code' );
admin_zoom_assert( ! str_contains( $ambiguous->get_error_message(), 'sensitive provider detail' ) && ! isset( $ambiguous->get_error_data()['zoom_error'] ), 'provider error details are redacted' );
$ambiguous_retry = $controller->create_meeting( new AdminZoomRequest( $ambiguous_payload ) );
admin_zoom_assert( is_wp_error( $ambiguous_retry ) && 'idempotency_in_progress' === $ambiguous_retry->get_error_code(), 'ambiguous provider outcome blocks a duplicate retry until recovery' );
admin_zoom_assert( 2 === $provider->calls, 'ambiguous retry does not call Zoom a second time' );
IARF_Request_Idempotency_Store::expire_ambiguity( 7, 'POST:/iarf/v1/admin/zoom/meetings', 'admin-zoom-key-0003' );
$provider->responses[] = [ 'id' => '124', 'join_url' => 'https://us02web.zoom.us/j/124', 'status' => 'waiting' ];
$ambiguous_recovered = $controller->create_meeting( new AdminZoomRequest( $ambiguous_payload ) );
admin_zoom_assert( $ambiguous_recovered instanceof WP_REST_Response && 201 === $ambiguous_recovered->get_status(), 'expired ambiguity enters the explicit same-key reconciliation path' );
admin_zoom_assert( 3 === $provider->calls, 'recovery calls the provider adapter exactly once with the stable effect identity' );

$provider->responses[] = new WP_Error( 'zoom_create_ambiguous', 'unknown create result', [ 'status' => 503, 'ambiguous' => true, 'retryable' => true ] );
$failed_lookup_payload = array_merge( $base, [ 'idempotency_key' => 'admin-zoom-key-0005' ] );
$controller->create_meeting( new AdminZoomRequest( $failed_lookup_payload ) );
IARF_Request_Idempotency_Store::expire_ambiguity( 7, 'POST:/iarf/v1/admin/zoom/meetings', 'admin-zoom-key-0005' );
$provider->responses[] = new WP_Error( 'http_request_failed', 'private transport detail' );
$failed_lookup = $controller->create_meeting( new AdminZoomRequest( $failed_lookup_payload ) );
admin_zoom_assert( is_wp_error( $failed_lookup ), 'a failed marker lookup during recovery returns a safe error' );
$failed_lookup_retry = $controller->create_meeting( new AdminZoomRequest( $failed_lookup_payload ) );
admin_zoom_assert( is_wp_error( $failed_lookup_retry ) && 'idempotency_in_progress' === $failed_lookup_retry->get_error_code(), 'failed recovery lookup restores ambiguity instead of releasing the provider effect' );
admin_zoom_assert( 5 === $provider->calls, 'a retry after failed recovery lookup cannot reach another provider POST' );

// The topic limit counts characters, as the schema does: 120 Cyrillic letters are
// 240 bytes but well inside the 200-character limit.
$provider->responses[] = [ 'id' => '126', 'join_url' => 'https://us02web.zoom.us/j/126', 'status' => 'waiting' ];
$non_latin = $controller->create_meeting( new AdminZoomRequest( array_merge( $base, [ 'topic' => str_repeat( 'Ж', 120 ), 'idempotency_key' => 'admin-zoom-key-0006' ] ) ) );
admin_zoom_assert( $non_latin instanceof WP_REST_Response && 201 === $non_latin->get_status(), 'a 120-character non-Latin topic is within the 200-character limit' );
$topic_too_long = $controller->create_meeting( new AdminZoomRequest( array_merge( $base, [ 'topic' => str_repeat( 'Ж', 201 ), 'idempotency_key' => 'admin-zoom-key-0007' ] ) ) );
admin_zoom_assert( is_wp_error( $topic_too_long ) && 'invalid_zoom_topic' === $topic_too_long->get_error_code(), 'a 201-character topic is still refused' );

// Exercise the real provider adapter separately: configured host selection,
// RFC3339/timezone mapping, and conservative Zoom settings are all asserted
// without making a live request.
$GLOBALS['admin_zoom_transient'] = false;
$GLOBALS['admin_zoom_http_calls'] = [];
$GLOBALS['admin_zoom_create_response'] = [ 'status' => 201, 'body' => json_encode( [ 'id' => '985001', 'join_url' => 'https://us02web.zoom.us/j/985001', 'start_url' => 'https://us02web.zoom.us/s/private', 'password' => 'secret', 'status' => 'waiting' ] ) ];
$real = ( new IARF_LMS_Zoom_Service() )->create_standalone_meeting( [
    'topic'            => 'Provider contract',
    'start_at'         => '2030-01-01T15:00:00+00:00',
    'timezone'         => 'Europe/Warsaw',
    'duration_minutes' => 30,
    'agenda'           => 'Private agenda',
], 'stable-effect-0001' );
admin_zoom_assert( is_array( $real ) && [ 'id', 'join_url', 'status' ] === array_keys( $real ), 'provider adapter omits start_url and password from its projection' );
$create_calls = array_values( array_filter( $GLOBALS['admin_zoom_http_calls'], static fn( array $call ): bool => 'POST' === $call['method'] && ! str_contains( $call['url'], '/oauth/token' ) ) );
admin_zoom_assert( 1 === count( $create_calls ) && ! str_contains( $create_calls[0]['url'], '/users/me/' ) && str_contains( $create_calls[0]['url'], '/users/host%40example.test/meetings' ), 'standalone creation uses only the configured Zoom host' );
$provider_body = json_decode( (string) $create_calls[0]['args']['body'], true );
admin_zoom_assert( false === $provider_body['settings']['join_before_host'] && true === $provider_body['settings']['waiting_room'] && true === $provider_body['settings']['mute_upon_entry'], 'provider request sends explicit closed security settings' );
admin_zoom_assert( 30 === $provider_body['duration'] && 'Europe/Warsaw' === $provider_body['timezone'] && str_starts_with( $provider_body['agenda'], 'IARF-ADMIN:' ), 'provider request maps bounded fields and a reconciliation marker' );
$GLOBALS['admin_zoom_reconcile_responses'] = [
    [ 'status' => 200, 'body' => json_encode( [ 'meetings' => [ [ 'id' => '985001', 'agenda' => $provider_body['agenda'] ] ], 'next_page_token' => '' ] ) ],
    [ 'status' => 200, 'body' => json_encode( [ 'id' => '985001', 'agenda' => $provider_body['agenda'], 'join_url' => 'https://us02web.zoom.us/j/985001', 'password' => 'secret' ] ) ],
];
$reconciled = ( new IARF_LMS_Zoom_Service() )->create_standalone_meeting( [
    'topic'            => 'Provider contract',
    'start_at'         => '2030-01-01T15:00:00+00:00',
    'timezone'         => 'Europe/Warsaw',
    'duration_minutes' => 30,
    'agenda'           => 'Private agenda',
], 'stable-effect-0001' );
admin_zoom_assert( is_array( $reconciled ) && '985001' === $reconciled['id'], 'a repeated provider effect adopts the one authoritative matching meeting' );
$reconcile_creates = array_values( array_filter( $GLOBALS['admin_zoom_http_calls'], static fn( array $call ): bool => 'POST' === $call['method'] && ! str_contains( $call['url'], '/oauth/token' ) ) );
admin_zoom_assert( 1 === count( $reconcile_creates ), 'provider reconciliation avoids a duplicate create request' );

$controller->register_routes();
$route = $GLOBALS['admin_zoom_routes'][0][2] ?? [];
admin_zoom_assert( '/admin/zoom/meetings' === ( $GLOBALS['admin_zoom_routes'][0][1] ?? '' ) && 'POST' === ( $route['methods'] ?? '' ), 'admin standalone Zoom REST route is registered' );
admin_zoom_assert( 'create' === ( $route['iarf_mcp']['semantics'] ?? '' ) && str_contains( (string) ( $route['iarf_mcp']['response_contract'] ?? '' ), 'start_url' ), 'route exposes MCP metadata with the secret-free response contract' );

echo "Admin Zoom creation tests passed.\n";
