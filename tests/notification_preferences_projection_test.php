<?php

declare(strict_types=1);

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
    public function header( $name, $value ): void { $this->headers[$name] = $value; }
    public function get_headers(): array { return $this->headers; }
}
final class Notification_Preferences_Request {
    public function __construct( private string $method ) {}
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return '/iarf/v1/members/me/notifications'; }
    public function get_param( $name ) { return null; }
    public function get_header( $name ): string { return ''; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function iarf_rate_limit_identity( ...$args ) { return false; }
function preferences_projection_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

$root = dirname( __DIR__ );
foreach ( [ 'class-policy-action.php', 'class-access-context.php', 'class-resource-reference.php', 'class-policy-decision.php', 'class-policy-kernel.php', 'class-route-policy-inventory.php', 'class-service-authentication-context.php', 'class-policy-repository.php', 'class-projection-registry.php', 'class-rest-policy-enforcer.php' ] as $file ) {
    require $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}
$inventory = IARF_Route_Policy_Inventory::from_file( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' );
$registry = new IARF_Projection_Registry();
$user_id = 42;
$repository = new IARF_Policy_Repository( [
    'current_user_id' => static function () use ( &$user_id ): int { return $user_id; },
    'account_state' => static fn( int $id ): string => $id === 8 ? 'pending' : 'approved',
    'capabilities' => static fn(): array => [],
] );
$enforcer = new IARF_REST_Policy_Enforcer( $inventory, $repository, new IARF_Policy_Kernel(), $registry );
$data = [
    'schema_version' => 8, 'email_frequency' => 'weekly', 'push_enabled' => false, 'in_app_enabled' => true,
    'network_digest_frequency' => 'never', 'comment_view_mode' => 'flat',
    'messages' => [ 'email_frequency' => 'none', 'push_enabled' => false ],
    'scheduling_poll_organizer' => [ 'email_enabled' => false, 'in_app_enabled' => true, 'push_enabled' => false ],
    'library_sharing' => [ 'email_enabled' => false, 'in_app_enabled' => true, 'push_enabled' => false ],
    'coursework' => [ 'email_enabled' => true, 'in_app_enabled' => true, 'push_enabled' => false ],
    'groups' => (object) [], 'courses' => [ 23 => 'announcements' ],
    'global_default' => 'weekly', 'messages_email_frequency' => 'none',
    'privacy' => [ 'show_message_text' => false, 'show_online' => false, 'read_receipts' => false ],
    'email_subscriptions' => [
        'schema_version' => 1, 'suppression_available' => true,
        'global_optional' => [ 'enabled' => true, 'protected' => false ],
        'streams' => [ 'library_share' => [ 'enabled' => false, 'effective_enabled' => false, 'configurable' => true ] ],
    ],
];
$envelope = [ 'success' => true, 'preferences' => $data, 'email_subscriptions' => $data['email_subscriptions'] ];
$routes = [];
foreach ( [ 'GET' => $data, 'POST' => $envelope ] as $method => $payload ) {
    $request = new Notification_Preferences_Request( $method );
    $entry = $inventory->find( $method, $request->get_route() );
    preferences_projection_assert( $entry['projection'] === 'notification_preferences.self' && $entry['schema']['response'] === 'projection:notification_preferences.self', 'Exact GET and POST handlers have a dedicated projection.' );
    preferences_projection_assert( $entry['auth_class'] === 'self' && $entry['resource'] === [ 'type' => 'member', 'resolver' => 'current_actor', 'scope' => '' ] && $entry['cache_policy'] === 'no-store', 'The current actor and private cache boundary are retained.' );
    preferences_projection_assert( null === $enforcer->authorize( null, $request, $request->get_route(), [] ), 'The actual route policy allows the approved owner.' );
    $response = $enforcer->after_callbacks( new WP_REST_Response( $payload ), [], $request );
    $response = $enforcer->post_dispatch( $response, null, $request );
    preferences_projection_assert( $response->get_data() === $payload, 'The complete GET DTO or POST envelope survives the actual response enforcer without changing choices.' );
    preferences_projection_assert( ( $response->get_headers()['Cache-Control'] ?? '' ) === 'no-store, private', 'Both methods remain uncacheable.' );
    foreach ( [ 0, 8 ] as $denied_id ) {
        $user_id = $denied_id;
        preferences_projection_assert( is_wp_error( $enforcer->authorize( null, new Notification_Preferences_Request( $method ), $request->get_route(), [] ) ), 'Anonymous and pending accounts remain denied.' );
    }
    $user_id = 42;
    $routes[] = [ 'namespace' => $entry['namespace'], 'methods' => $entry['methods'], 'path' => $entry['path'], 'callback' => $entry['callback'], 'permission_callback' => $entry['permission_callback'], 'args' => $entry['schema']['request'] ];
}

$self = new IARF_Access_Context( 42, 'approved' );
$member = new IARF_Resource_Reference( 'member', 42 );
foreach ( [ [ null, $member ], [ new IARF_Access_Context( 0, 'anonymous' ), $member ], [ $self, null ], [ $self, new IARF_Resource_Reference( 'member', 7 ) ], [ new IARF_Access_Context( 99, 'approved', [ 'manage_options' ] ), $member ], [ $self, new IARF_Resource_Reference( 'group', 42 ) ] ] as [ $actor, $resource ] ) {
    preferences_projection_assert( [] === $registry->project( 'notification_preferences.self', $data, $actor, $resource ), 'Only the matching authenticated actor can receive their preferences.' );
}
foreach ( [ null, 'invalid', [], [ 'schema_version' => '7' ], [ 'success' => true, 'preferences' => null ], [ 'success' => false, 'preferences' => $data ] ] as $malformed ) {
    preferences_projection_assert( [] === $registry->project( 'notification_preferences.self', $malformed, $self, $member ), 'Malformed preference DTOs fail closed.' );
}
$expanded = $data + [ 'account_email' => 'private@example.invalid', 'password' => 'secret' ];
$expanded['email_subscriptions']['account_email'] = 'private@example.invalid';
preferences_projection_assert( $data === $registry->project( 'notification_preferences.self', $expanded, $self, $member ), 'Only preference and subscription DTO fields are exposed.' );
$expanded['messages']['access_token'] = 'secret';
preferences_projection_assert( '' === $registry->project( 'notification_preferences.self', $expanded, $self, $member )['messages']['access_token'], 'The central secret-field safeguard remains active.' );

// Every setting the service keeps reaches the member's own screen. One that is missing here is saved, shows its
// default for ever and cannot be switched back.
require $root . '/wp-content/plugins/iarf-network/inc/notifications/preferences.php';
$defaults = iarf_notification_default_preferences();
$missing = array_diff( array_keys( $defaults ), array_keys( $registry->project( 'notification_preferences.self', $defaults, $self, $member ) ) );
preferences_projection_assert( [] === $missing, 'These settings are kept but not returned: ' . implode( ', ', $missing ) );

$fixture = tempnam( sys_get_temp_dir(), 'notification-preferences-routes-' );
try {
    file_put_contents( $fixture, json_encode( [ 'routes' => $routes ], JSON_THROW_ON_ERROR ) );
    exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $fixture ), $output, $status );
    $generated = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
    preferences_projection_assert( $status === 0 && count( $generated['routes'] ) === 2, 'The real generator fixture contains only the exact preference handlers.' );
    foreach ( $generated['routes'] as $entry ) {
        preferences_projection_assert( $inventory->find( $entry['methods'][0], $entry['path'] ) === $entry, 'The real generator and committed policy agree exactly.' );
    }
} finally {
    unlink( $fixture );
}
echo "Notification preferences projection test passed.\n";
