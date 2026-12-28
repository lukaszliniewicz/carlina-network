<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_SOCKET_JWT_SECRET', '0123456789abcdef0123456789abcdef' );
define( 'IARF_SOCKET_SERVICE_SECRET', 'abcdef0123456789abcdef0123456789' );
define( 'IARF_DOCS_SYNC_SERVICE_SECRET', '123456789abcdef0123456789abcdef0' );
define( 'IARF_MEETING_ICS_SECRET', 'fedcba9876543210fedcba9876543210' );
define( 'IARF_SOCKET_URL', 'https://dev.example.org' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code = '', string $message = '', array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class Stage1_Managed_Route_Inventory {
    public function is_managed_route( $route ): bool {
        return str_starts_with( (string) $route, '/iarf/' );
    }
}

final class IARF_REST_Policy_Enforcer {
    public function inventory(): Stage1_Managed_Route_Inventory {
        return new Stage1_Managed_Route_Inventory();
    }
}

$GLOBALS['stage1_user_meta'] = [];
$GLOBALS['stage1_options'] = [];
$GLOBALS['stage1_transients'] = [];
$GLOBALS['stage1_current_user'] = 0;
$GLOBALS['stage1_admins'] = [];
$GLOBALS['stage1_routes'] = [];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value ): string { return (string) json_encode( $value, JSON_UNESCAPED_SLASHES ); }
function add_action( $hook, $callback, ...$args ): void {
    if ( $hook === 'rest_api_init' && is_callable( $callback ) ) $callback();
}
function add_filter( ...$args ): void {}
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) { return false; }
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) { return true; }
function wp_cache_delete( $key, $group = '' ) { return true; }
// The options table's unique key, for the replay claims: an ignored insert affects no row.
final class Stage1_Test_Database {
    public $options = 'wp_options';
    public function prepare( $sql, ...$args ) { return [ 'sql' => (string) $sql, 'args' => $args ]; }
    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
    public function query( $statement ) {
        if ( ! is_array( $statement ) || ! str_contains( $statement['sql'], 'INSERT' ) ) return 0;
        [ $name, $value ] = $statement['args'];
        if ( array_key_exists( $name, $GLOBALS['stage1_options'] ) ) return str_contains( $statement['sql'], 'INSERT IGNORE' ) ? 0 : false;
        $GLOBALS['stage1_options'][ $name ] = $value;
        return 1;
    }
}
$GLOBALS['wpdb'] = new Stage1_Test_Database();
function get_current_user_id(): int { return (int) $GLOBALS['stage1_current_user']; }
function get_user_meta( $user_id, $key, $single = true ) {
    return $GLOBALS['stage1_user_meta'][(int) $user_id][(string) $key] ?? '';
}
function get_userdata( $user_id ) { return $GLOBALS['stage1_users'][(int) $user_id] ?? false; }
function user_can( $user_id, $capability ): bool {
    return ! empty( $GLOBALS['stage1_admins'][(int) $user_id] );
}
function is_super_admin( $user_id = null ): bool {
    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;
    return ! empty( $GLOBALS['stage1_admins'][$user_id] );
}
function get_transient( $key ) { return $GLOBALS['stage1_transients'][$key] ?? false; }
function set_transient( $key, $value, $ttl ): bool {
    $GLOBALS['stage1_transients'][$key] = $value;
    return true;
}
function get_option( $key, $default = false ) { return $GLOBALS['stage1_options'][$key] ?? $default; }
function add_option( $key, $value, $deprecated = '', $autoload = true ): bool {
    if ( array_key_exists( $key, $GLOBALS['stage1_options'] ) ) return false;
    $GLOBALS['stage1_options'][$key] = $value;
    return true;
}
function delete_option( $key ): bool {
    if ( ! array_key_exists( $key, $GLOBALS['stage1_options'] ) ) return false;
    unset( $GLOBALS['stage1_options'][$key] );
    return true;
}
function wp_schedule_single_event( ...$args ): bool { return true; }
function esc_url_raw( $url ): string { return filter_var( $url, FILTER_VALIDATE_URL ) ? (string) $url : ''; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function untrailingslashit( $value ): string { return rtrim( (string) $value, '/\\' ); }
function register_rest_route( $namespace, $route, $args ): bool {
    $GLOBALS['stage1_routes'][$namespace . $route] = $args;
    return true;
}
function rest_ensure_response( $value ) { return $value; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-service-authentication-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-replay-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-request-verifier.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-integration-gateway.php';
$GLOBALS['iarf_integration_gateway'] = IARF_Integration_Gateway::default_gateway();

final class Stage1_Request {
    public function __construct(
        private string $body,
        private array $headers,
        private string $method,
        private string $route
    ) {}

    public function get_body(): string { return $this->body; }
    public function get_header( $name ): string { return $this->headers[strtolower( (string) $name )] ?? ''; }
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_json_params(): array { return (array) json_decode( $this->body, true ); }
}

function stage1_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function stage1_error_code( $value ): string {
    return is_wp_error( $value ) ? $value->get_error_code() : '';
}

$GLOBALS['stage1_user_meta'][7]['iarf_approval_status'] = 'approved';
$GLOBALS['stage1_user_meta'][8]['iarf_approval_status'] = 'pending';
$GLOBALS['stage1_user_meta'][9]['iarf_approval_status'] = 'suspended';
$GLOBALS['stage1_admins'][10] = true;

stage1_assert( iarf_user_approval_status( 11 ) === 'approved', 'legacy account without metadata remains approved before an explicit cutoff' );
$GLOBALS['stage1_options']['iarf_registration_approval_cutoff_v1'] = '2026-10-12 18:00:00';
$GLOBALS['stage1_users'][11] = (object) [ 'user_registered' => '2026-10-12 17:59:59' ];
$GLOBALS['stage1_users'][12] = (object) [ 'user_registered' => '2026-10-12 18:00:00' ];
$GLOBALS['stage1_users'][13] = (object) [ 'user_registered' => '2026-10-12 18:00:01' ];
stage1_assert( iarf_user_approval_status( 11 ) === 'approved', 'pre-cutoff historical account is preserved without a metadata write' );
stage1_assert( iarf_user_approval_status( 12 ) === 'pending', 'account at the cutoff defaults to pending' );
stage1_assert( iarf_user_approval_status( 13 ) === 'pending', 'post-cutoff missing approval is pending' );
stage1_assert( iarf_user_approval_status( 14 ) === 'pending', 'unknown account cannot inherit legacy approval' );
$GLOBALS['stage1_user_meta'][13]['iarf_approval_status'] = 'approved';
stage1_assert( iarf_user_approval_status( 13 ) === 'approved', 'explicit trusted approval remains authoritative' );
stage1_assert( ! isset( $GLOBALS['stage1_user_meta'][11] ), 'approval reads do not initialize historical account metadata' );
unset( $GLOBALS['stage1_options']['iarf_registration_approval_cutoff_v1'] );

stage1_assert( iarf_user_is_approved( 7 ), 'approved user passes' );
stage1_assert( ! iarf_user_is_approved( 8 ), 'pending user is denied' );
stage1_assert( stage1_error_code( iarf_user_approval_error( 8 ) ) === 'pending_approval', 'pending error is stable' );
stage1_assert( stage1_error_code( iarf_user_approval_error( 9 ) ) === 'account_suspended', 'suspension error is stable' );
stage1_assert( iarf_user_is_approved( 10 ), 'site administrator remains available for recovery' );
stage1_assert( iarf_user_is_approved( 11 ), 'legacy user with blank metadata remains approved' );

$token = iarf_generate_socket_jwt( 7, 1760000000 );
stage1_assert( is_string( $token ) && substr_count( $token, '.' ) === 2, 'socket token is issued' );
$verified = iarf_verify_socket_jwt( $token, 1760000030 );
stage1_assert( ! is_wp_error( $verified ) && (int) $verified['id'] === 7, 'valid token verifies' );
stage1_assert( ( $verified['aud'] ?? '' ) === 'iarf-socket', 'audience is pinned' );
stage1_assert( ( $verified['iss'] ?? '' ) === 'iarf-network', 'issuer is pinned' );
stage1_assert( ! empty( $verified['jti'] ), 'token has a unique identifier' );

$parts = explode( '.', $token );
$tampered_payload = json_decode( (string) iarf_base64url_decode( $parts[1] ), true );
$tampered_payload['id'] = 8;
$tampered = $parts[0] . '.' . iarf_base64url_encode( wp_json_encode( $tampered_payload ) ) . '.' . $parts[2];
stage1_assert( stage1_error_code( iarf_verify_socket_jwt( $tampered, 1760000030 ) ) === 'invalid_socket_token', 'tampering is rejected' );
stage1_assert( stage1_error_code( iarf_verify_socket_jwt( iarf_generate_socket_jwt( 7, 1000 ), 2000 ) ) === 'invalid_socket_token', 'expired token is rejected' );

$body = '{"thread_id":17,"token":"fixture"}';
$timestamp = time();
$nonce = 'abcdefghijklmnopqrstuvwx';
$signature = IARF_Signed_Request_Verifier::signature(
    IARF_SOCKET_SERVICE_SECRET,
    'socket_authorize',
    'POST',
    '/iarf/v1/socket/authorize-thread',
    $timestamp,
    $nonce,
    $body
);
$request = new Stage1_Request( $body, [
    'content-type' => 'application/json',
    'x-iarf-timestamp' => (string) $timestamp,
    'x-iarf-nonce' => $nonce,
    'x-iarf-signature' => $signature,
], 'POST', '/iarf/v1/socket/authorize-thread' );

stage1_assert(
    iarf_verify_service_request( $request, 'IARF_SOCKET_SERVICE_SECRET', 'socket_authorize' ) === true,
    'valid exact-body service signature passes'
);
stage1_assert(
    stage1_error_code( iarf_verify_service_request( $request, 'IARF_SOCKET_SERVICE_SECRET', 'socket_authorize' ) ) === 'service_request_replayed',
    'service nonce replay is rejected'
);
$bad_body_request = new Stage1_Request( $body . ' ', [
    'content-type' => 'application/json',
    'x-iarf-timestamp' => (string) $timestamp,
    'x-iarf-nonce' => 'zyxwvutsrqponmlkjihgfedc',
    'x-iarf-signature' => $signature,
], 'POST', '/iarf/v1/socket/authorize-thread' );
stage1_assert(
    stage1_error_code( iarf_verify_service_request( $bad_body_request, 'IARF_SOCKET_SERVICE_SECRET', 'socket_authorize' ) ) === 'invalid_service_request',
    'body mutation invalidates the service signature'
);

$gateway = $GLOBALS['iarf_integration_gateway'];
$GLOBALS['iarf_integration_gateway'] = null;
stage1_assert(
    stage1_error_code( iarf_get_config_secret( 'IARF_SOCKET_SERVICE_SECRET' ) ) === 'integration_not_configured',
    'a secret is not read from a constant when the integration gateway is not loaded'
);
stage1_assert(
    stage1_error_code( iarf_verify_service_request( $request, 'IARF_SOCKET_SERVICE_SECRET', 'socket_authorize' ) ) === 'integration_not_configured',
    'a service request is refused when the integration gateway is not loaded'
);
$GLOBALS['iarf_integration_gateway'] = $gateway;

$zip_body = "PK\x03\x04fixture";
$zip_timestamp = time();
$zip_nonce = 'docsabcdefghijklmnopqrst';
$zip_signature = IARF_Signed_Request_Verifier::signature(
    IARF_DOCS_SYNC_SERVICE_SECRET,
    'document_sync',
    'POST',
    '/iarf-docs/v1/sync',
    $zip_timestamp,
    $zip_nonce,
    $zip_body
);
$zip_request = new Stage1_Request( $zip_body, [
    'content-type' => 'application/zip',
    'x-iarf-timestamp' => (string) $zip_timestamp,
    'x-iarf-nonce' => $zip_nonce,
    'x-iarf-signature' => $zip_signature,
], 'POST', '/iarf-docs/v1/sync' );
stage1_assert(
    iarf_verify_service_request(
        $zip_request,
        'IARF_DOCS_SYNC_SERVICE_SECRET',
        'document_sync',
        1024,
        [ 'application/zip' ]
    ) === true,
    'a purpose-scoped service may explicitly allow exact ZIP bytes'
);

$ics = iarf_generate_meeting_ics_token( 3, 17, $timestamp + 3600 );
stage1_assert( iarf_verify_meeting_ics_token( $ics, 3, 17, $timestamp ), 'scoped ICS token verifies' );
stage1_assert( ! iarf_verify_meeting_ics_token( $ics, 3, 18, $timestamp ), 'ICS token cannot cross meetings' );
stage1_assert( ! iarf_verify_meeting_ics_token( $ics, 3, 17, $timestamp + 3601 ), 'expired ICS token is rejected' );

$GLOBALS['stage1_current_user'] = 8;
$gate_request = new Stage1_Request( '', [], 'GET', '/iarf/v1/groups' );
stage1_assert(
    stage1_error_code( iarf_rest_enforce_account_approval( null, null, $gate_request ) ) === 'pending_approval',
    'global REST gate rejects pending users'
);
$GLOBALS['iarf_rest_policy_enforcer'] = new IARF_REST_Policy_Enforcer();
stage1_assert(
    stage1_error_code( iarf_rest_enforce_account_approval( null, null, $gate_request ) ) === 'pending_approval',
    'global REST gate rejects pending users before managed-route permission callbacks'
);
unset( $GLOBALS['iarf_rest_policy_enforcer'] );
$privacy_status_request = new Stage1_Request( '', [], 'GET', '/iarf/v1/privacy/status' );
stage1_assert(
    iarf_rest_enforce_account_approval( null, null, $privacy_status_request ) === null,
    'global REST gate delegates pending-account privacy status to the inventory policy'
);
$privacy_create_request = new Stage1_Request( '', [], 'POST', '/iarf/v1/privacy/requests' );
stage1_assert(
    iarf_rest_enforce_account_approval( null, null, $privacy_create_request ) === null,
    'global REST gate delegates pending-account privacy requests to the inventory policy'
);
$search_request = new Stage1_Request( '', [], 'GET', '/iarf/v1/search' );
stage1_assert(
    iarf_rest_enforce_account_approval( null, null, $search_request ) === null,
    'global REST gate delegates anonymous-capable search to its restricted-user projection'
);
$push_request = new Stage1_Request( '', [], 'GET', '/iarf/v1/push/devices' );
stage1_assert(
    stage1_error_code( iarf_rest_enforce_account_approval( null, null, $push_request ) ) === 'pending_approval',
    'account lifecycle exception does not leak into pending-member push access'
);
$public_request = new Stage1_Request( '', [], 'GET', '/wp/v2/posts' );
stage1_assert(
    iarf_rest_enforce_account_approval( null, null, $public_request ) === null,
    'global gate does not alter unrelated namespaces'
);

stage1_assert( isset( $GLOBALS['stage1_routes']['iarf/v1/socket/token'] ), 'socket token route is registered' );
stage1_assert(
    $GLOBALS['stage1_routes']['iarf/v1/socket/token']['permission_callback'] === 'iarf_rest_require_approved_user',
    'socket token route requires approval'
);

// The relay asks whether a member is listed as online and whether they send read receipts. Only a well-formed
// member id gets an answer.
function iarf_member_shows_online( $user_id ) { return $GLOBALS['stage1_shows_online'][ (int) $user_id ] ?? true; }
function iarf_member_sends_read_receipts( $user_id ) { return $GLOBALS['stage1_receipts'][ (int) $user_id ] ?? true; }
$GLOBALS['stage1_shows_online'] = [ 701 => false, 702 => true, 703 => true ];
$GLOBALS['stage1_receipts'] = [ 701 => true, 702 => true, 703 => false ];
stage1_assert( isset( $GLOBALS['stage1_routes']['iarf/v1/socket/presence'] ), 'socket presence route is registered' );
stage1_assert(
    $GLOBALS['stage1_routes']['iarf/v1/socket/presence']['permission_callback'] === 'iarf_socket_service_request_permissions',
    'socket presence route needs the signed service request'
);
$presence_request = static fn( array $params ) => new class( $params ) {
    public function __construct( private array $params ) {}
    public function get_json_params(): array { return $this->params; }
};
stage1_assert(
    iarf_rest_socket_presence( $presence_request( [ 'user_id' => 701 ] ) ) === [ 'shows_online' => false, 'sends_receipts' => true ],
    'a member who turned the listing off is answered as not listed, with their receipts switch'
);
stage1_assert(
    iarf_rest_socket_presence( $presence_request( [ 'user_id' => 703 ] ) ) === [ 'shows_online' => true, 'sends_receipts' => false ],
    'the listing and the receipts switch are answered separately'
);
foreach ( [ [ 'user_id' => '702' ], [ 'user_id' => 0 ], [ 'user_id' => 702, 'extra' => true ], [] ] as $malformed ) {
    $refused = iarf_rest_socket_presence( $presence_request( $malformed ) );
    stage1_assert( is_wp_error( $refused ) && $refused->get_error_code() === 'socket_presence_denied', 'a malformed presence request is refused' );
}

// The audit line keeps the route pattern and its numeric ids, and never a token or a field the log does not allow.
$audit_file = tempnam( sys_get_temp_dir(), 'iarf-audit' );
ini_set( 'error_log', $audit_file );
iarf_security_audit_event( 'policy_allowed', [
    'actor_id' => 7,
    'route' => '/iarf/v1/calendar/feed/{token}',
    'route_ids' => 'id=42',
    'method' => 'GET',
    'token' => 'secret-token',
] );
ini_restore( 'error_log' );
$audit_line = (string) file_get_contents( $audit_file );
unlink( $audit_file );
stage1_assert(
    str_contains( $audit_line, '"route":"/iarf/v1/calendar/feed/{token}"' ) && str_contains( $audit_line, '"route_ids":"id=42"' ),
    'the audit line keeps the route pattern and the numeric ids'
);
stage1_assert( ! str_contains( $audit_line, 'secret-token' ), 'the audit line never carries a token' );

echo "Stage 1 security core tests passed.\n";
