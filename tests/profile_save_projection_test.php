<?php

declare(strict_types=1);

/** The answer to a profile save, through the real policy enforcer and committed inventory. */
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
final class Profile_Save_Request {
    public function __construct( private string $route ) {}
    public function get_method(): string { return 'POST'; }
    public function get_route(): string { return $this->route; }
    public function get_param( $name ) { return null; }
    public function get_header( $name ): string { return ''; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function iarf_rate_limit_identity( ...$args ) { return false; }
$passes = 0;
function profile_save_assert( bool $condition, string $message ): void { global $passes; if ( ! $condition ) { throw new RuntimeException( $message ); } ++$passes; }

$root = dirname( __DIR__ );
foreach ( [ 'class-policy-action.php', 'class-access-context.php', 'class-resource-reference.php', 'class-policy-decision.php', 'class-policy-kernel.php', 'class-route-policy-inventory.php', 'class-service-authentication-context.php', 'class-policy-repository.php', 'class-projection-registry.php', 'class-cache-classification-matrix.php', 'class-rest-policy-enforcer.php' ] as $file ) {
    require_once $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}
$inventory = IARF_Route_Policy_Inventory::from_file( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' );
$registry = new IARF_Projection_Registry();
$repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn(): int => 42,
    'account_state' => static fn(): string => 'approved',
    'capabilities' => static fn(): array => [],
] );
$enforcer = new IARF_REST_Policy_Enforcer( $inventory, $repository, new IARF_Policy_Kernel(), $registry );

$saved = [ 'success' => true, 'status' => 'saved', 'updated' => [ 5 ], 'persisted' => [ 'core.bio' ], 'failed' => [], 'pending' => [], 'skipped' => [], 'recoverable' => false, 'errors' => [] ];
$partial = [ 'success' => false, 'status' => 'partial_failure', 'updated' => [ 5 ], 'persisted' => [ 'core.bio' ], 'failed' => [ 'core.website' ], 'pending' => [ 'core.phone' ], 'skipped' => [ 'core.bio' ], 'recoverable' => true, 'errors' => [ 6, 7 ] ];
$partial_visibility = $partial + [ 'visibility' => [ 'persisted' => [ 'core.bio' ], 'failed' => [ 'core.website' ], 'pending' => [ 'core.phone' ] ] ];
$refused = [ 'code' => 'profile_values_invalid', 'message' => 'One or more profile values are invalid.', 'data' => [ 'status' => 400, 'errors' => [ 'core.website' => 'Enter a web address.' ] ] ];
$conflict = [ 'code' => 'profile_values_conflict', 'message' => 'This profile changed.', 'data' => [ 'status' => 409 ] ];
$leaky = [ 'values' => [ 'core.phone' => 'private' ], 'user_email' => 'private@example.test' ];

foreach ( [ 'saved' => [ $saved, 200 ], 'partial' => [ $partial, 200 ], 'partial with visibility' => [ $partial_visibility, 200 ], 'refused' => [ $refused, 400 ], 'conflict' => [ $conflict, 409 ] ] as $label => [ $payload, $status ] ) {
    // An administrator saves another member's profile through the same route.
    foreach ( [ 42, 7 ] as $owner_id ) {
        $request = new Profile_Save_Request( "/iarf/v1/members/{$owner_id}/profile" );
        profile_save_assert( null === $enforcer->authorize( null, $request, $request->get_route(), [] ), "{$label}: the route is admitted." );
        $response = $enforcer->after_callbacks( new WP_REST_Response( $payload + $leaky, $status ), [], $request );
        $response = $enforcer->post_dispatch( $response, null, $request );
        $received = $response->get_data();
        ksort( $received );
        $expected = $payload;
        ksort( $expected );
        profile_save_assert( $expected === $received, "{$label}: the whole report arrives and nothing else does." );
        profile_save_assert( 'no-store, private' === ( $response->get_headers()['Cache-Control'] ?? '' ), "{$label}: never cached." );
    }
}

$self = new IARF_Access_Context( 42, 'approved' );
$own = new IARF_Resource_Reference( 'member', 42 );
$malformed = [ 'success' => 'yes', 'status' => 'odd', 'failed' => [ 'core.bio', [ 'nested' ], null ], 'errors' => 'text' ];
profile_save_assert( [ 'failed' => [ 'core.bio' ] ] === $registry->project( 'profile_save.self', $malformed, $self, $own ), 'Parts of the wrong type are left out.' );
$odd_refusal = [ 'code' => 'x', 'message' => [ 'a' ], 'data' => [ 'status' => '400', 'errors' => [ 'core.bio' => 'Too long.', 'core.phone' => [ 'private' ] ], 'debug' => 'trace' ] ];
profile_save_assert( [ 'code' => 'x', 'message' => '', 'data' => [ 'errors' => [ 'core.bio' => 'Too long.' ] ] ] === $registry->project( 'profile_save.self', $odd_refusal, $self, $own ), 'A refusal carries only its code, message, status and field messages.' );
foreach ( [ [ null, $own ], [ $self, new IARF_Resource_Reference( 'member', 7 ) ], [ new IARF_Access_Context( 0, 'anonymous' ), $own ] ] as [ $actor, $resource ] ) {
    profile_save_assert( [] === $registry->project( 'profile_save.self', $saved, $actor, $resource ), 'Only the signed-in member who saved receives the report.' );
}

printf( "Profile save report fixtures passed (%d assertions).\n", $passes );
