<?php

declare(strict_types=1);

/** The account routes through the real policy enforcer and committed inventory. */
define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
final class WP_REST_Response {
    private array $headers = [];
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
    public function header( $name, $value ): void { $this->headers[ $name ] = $value; }
    public function get_headers(): array { return $this->headers; }
}
final class Account_Route_Request {
    public function __construct( private string $method, private string $route ) {}
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_param( $name ) { return null; }
    public function get_header( $name ): string { return ''; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function iarf_rate_limit_identity( ...$args ) { return false; }
$passes = 0;
function account_projection_assert( bool $condition, string $message ): void { global $passes; if ( ! $condition ) { throw new RuntimeException( $message ); } ++$passes; }

$root = dirname( __DIR__ );
foreach ( [ 'class-policy-action.php', 'class-access-context.php', 'class-resource-reference.php', 'class-policy-decision.php', 'class-policy-kernel.php', 'class-route-policy-inventory.php', 'class-service-authentication-context.php', 'class-policy-repository.php', 'class-projection-registry.php', 'class-cache-classification-matrix.php', 'class-rest-policy-enforcer.php' ] as $file ) {
    require_once $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}
$inventory = IARF_Route_Policy_Inventory::from_file( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' );
account_projection_assert( [] === $inventory->validate(), 'The committed inventory stays structurally valid.' );
$registry = new IARF_Projection_Registry();
$user_id = 42;
$repository = new IARF_Policy_Repository( [
    'current_user_id' => static function () use ( &$user_id ): int { return $user_id; },
    'account_state' => static fn( int $id ): string => $id === 8 ? 'pending' : 'approved',
    'capabilities' => static fn(): array => [],
] );
$enforcer = new IARF_REST_Policy_Enforcer( $inventory, $repository, new IARF_Policy_Kernel(), $registry );
$leaky = [ 'user_pass' => '$P$hash', 'hash' => str_repeat( 'a', 64 ), 'token' => 'secret', 'ID' => 42 ];
$payloads = [
    'GET' => [ 'email' => 'ada@example.org', 'pending_email' => 'new@example.org', 'pending_expires_at' => '2026-11-19T20:00:00+00:00' ],
    'POST' => [ 'success' => true, 'email' => 'ada@example.org', 'pending_email' => 'new@example.org', 'password_changed' => true ],
];
foreach ( $payloads as $method => $payload ) {
    $request = new Account_Route_Request( $method, '/iarf/v1/members/42/account' );
    $entry = $inventory->find( $method, $request->get_route() );
    account_projection_assert( is_array( $entry ) && 'self' === $entry['auth_class'] && 'account_credentials.self' === $entry['projection'] && 'no-store' === $entry['cache_policy'], $method . ' account route is a self, no-store route with its own projection.' );
    $user_id = 42;
    account_projection_assert( null === $enforcer->authorize( null, $request, $request->get_route(), [] ), $method . ': the approved owner is allowed.' );
    $response = $enforcer->after_callbacks( new WP_REST_Response( $payload + $leaky ), [], $request );
    $response = $enforcer->post_dispatch( $response, null, $request );
    account_projection_assert( $payload === $response->get_data(), $method . ': the account fields survive and nothing else leaves.' );
    account_projection_assert( 'no-store, private' === ( $response->get_headers()['Cache-Control'] ?? '' ), $method . ': responses are never cached.' );
    $user_id = 0;
    account_projection_assert( is_wp_error( $enforcer->authorize( null, new Account_Route_Request( $method, '/iarf/v1/members/42/account' ), '/iarf/v1/members/42/account', [] ) ), $method . ': anonymous requests are refused.' );
}

$self = new IARF_Access_Context( 42, 'approved' );
foreach ( [ [ null, new IARF_Resource_Reference( 'member', 42 ) ], [ $self, new IARF_Resource_Reference( 'member', 7 ) ], [ new IARF_Access_Context( 0, 'anonymous' ), new IARF_Resource_Reference( 'member', 42 ) ] ] as [ $actor, $resource ] ) {
    account_projection_assert( [] === $registry->project( 'account_credentials.self', $payloads['GET'], $actor, $resource ), 'Only the matching signed-in member receives the account state.' );
}

// Confirmation goes through the authenticated account route; no public route changes an address.
account_projection_assert( null === $inventory->find( 'GET', '/iarf/v1/account/confirm-email' ), 'No public confirmation route remains.' );

printf( "Account route policy fixtures passed (%d assertions).\n", $passes );
