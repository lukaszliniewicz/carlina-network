<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code, private string $message, private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class WP_REST_Server {
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
    public const DELETABLE = 'DELETE';
}

final class WP_REST_Request implements ArrayAccess {
    private array $json;
    private array $params;

    public function __construct( array $json = [], array $params = [] ) {
        $this->json = $json;
        $this->params = $params;
    }
    public function get_json_params(): array { return $this->json; }
    public function get_body_params(): array { return $this->json; }
    public function get_param( string $key ) { return $this->params[ $key ] ?? $this->json[ $key ] ?? null; }
    public function __get( string $key ) { return $this->params[ $key ] ?? null; }
    public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
    public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( mixed $offset ): void { unset( $this->params[ $offset ] ); }
}

final class WP_REST_Response {
    private mixed $data;
    private int $status;
    private array $headers = [];

    public function __construct( mixed $data = null, int $status = 200 ) {
        $this->data = $data;
        $this->status = $status;
    }
    public function set_status( int $status ): void { $this->status = $status; }
    public function get_status(): int { return $this->status; }
    public function get_data(): mixed { return $this->data; }
    public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
    public function get_headers(): array { return $this->headers; }
}

class IARF_Personal_Calendar_Service {
    public const MAX_EXPORT_ITEMS = 500;
    // Mirrors the real constant in class-personal-calendar-service.php, used
    // here as the export item_ids item pattern.
    public const EXPORT_ITEM_ID_PATTERN = '^(?:event|meeting|course|personal|personal-meeting):\d+$|^task:[a-z0-9][a-z0-9_-]{0,47}:[A-Za-z0-9][A-Za-z0-9._-]{0,119}$';
}
class IARF_Personal_Calendar_Preferences_Service {
    public const MAX_VIEWS = 12;
}
class IARF_Personal_Calendar_Reminder_Service {
    // Mirrors the real constant (class-personal-calendar-reminder-service.php),
    // which the controller uses as the item_id route pattern.
    public const ITEM_ID_PATTERN = '^(?:event|meeting|course|personal-meeting|personal):\d+$';
    public static function allowed_lead_minutes(): array { return [ 5, 15, 60 ]; }
}

final class Personal_Calendar_Event_Test_Service {
    public array $calls = [];

    public function list_for_range( int $user_id, $from = '', $to = '' ): array {
        $this->calls[] = [ 'list', $user_id, $from, $to ];
        return [ 'items' => [], 'revision' => 4 ];
    }
    public function preview( int $user_id, array $payload, $existing = null ): array {
        $this->calls[] = [ 'preview', $user_id, $payload, $existing ];
        return [ 'valid' => true, 'revision' => 0, 'persisted' => false ];
    }
    public function create( int $user_id, array $payload ): array {
        $this->calls[] = [ 'create', $user_id, $payload ];
        return [ 'id' => 41, 'revision' => 1, 'replayed' => false, 'event' => $payload ];
    }
    public function get( int $user_id, int $id ): array {
        $this->calls[] = [ 'get', $user_id, $id ];
        return [ 'id' => $id, 'revision' => 1 ];
    }
    public function update( int $user_id, int $id, array $payload ): array {
        $this->calls[] = [ 'update', $user_id, $id, $payload ];
        return [ 'id' => $id, 'revision' => 2, 'replayed' => false ];
    }
    public function delete( int $user_id, int $id, int $expected_revision ): array {
        $this->calls[] = [ 'delete', $user_id, $id, $expected_revision ];
        return [ 'id' => $id, 'deleted' => true, 'revision' => $expected_revision + 1 ];
    }
}

function add_filter( ...$args ): void {}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( mixed $value ): WP_REST_Response {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function rest_url( string $path ): string { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
function wp_json_encode( mixed $value, int $flags = 0 ): string { return (string) json_encode( $value, $flags ); }
function get_current_user_id(): int { return 7; }
function is_user_logged_in(): bool { return true; }
function iarf_user_is_approved( int $user_id ): bool { return $user_id === 7; }
function absint( mixed $value ): int { return abs( (int) $value ); }

$GLOBALS['personal_event_routes'] = [];
function register_rest_route( string $namespace, string $route, mixed $definition ): void {
    $GLOBALS['personal_event_routes'][] = compact( 'namespace', 'route', 'definition' );
}

function personal_event_test_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Personal calendar event transport test failed: {$message}\n" );
        exit( 1 );
    }
}

function personal_event_endpoint( string $route, string $method ): ?array {
    foreach ( $GLOBALS['personal_event_routes'] as $registration ) {
        if ( $registration['namespace'] !== 'iarf/v1' || $registration['route'] !== $route ) continue;
        $endpoints = isset( $registration['definition']['methods'] )
            ? [ $registration['definition'] ]
            : $registration['definition'];
        foreach ( $endpoints as $endpoint ) {
            $methods = is_array( $endpoint['methods'] ?? null )
                ? $endpoint['methods']
                : preg_split( '/\s*,\s*/', (string) ( $endpoint['methods'] ?? '' ) );
            if ( in_array( $method, $methods, true ) ) return $endpoint;
        }
    }
    return null;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-personal-calendar-controller.php';

$events = new Personal_Calendar_Event_Test_Service();
$controller = new IARF_Personal_Calendar_Controller( new IARF_Personal_Calendar_Service(), $events );
$controller->register_routes();

$collection = '/members/me/calendar/personal-events';
$preview = '/members/me/calendar/personal-events/preview';
$item = '/members/me/calendar/personal-events/(?P<id>\d+)';

personal_event_test_assert( personal_event_endpoint( $collection, 'GET' ) !== null, 'personal event collection GET is not registered' );
$create_route = personal_event_endpoint( $collection, 'POST' );
personal_event_test_assert( is_array( $create_route ), 'personal event collection POST is not registered' );
personal_event_test_assert( ( $create_route['args']['idempotency_key']['required'] ?? false ) === true, 'create does not require idempotency_key' );
personal_event_test_assert( ( $create_route['args']['start']['pattern'] ?? '' ) !== '', 'create time schema is missing' );
personal_event_test_assert( strpos( $create_route['args']['start']['description'] ?? '', 'RFC3339' ) !== false, 'create time contract is unclear' );
personal_event_test_assert( ! isset( $create_route['args']['user_id'], $create_route['args']['owner_id'] ), 'create schema exposes target identity fields' );
personal_event_test_assert( strpos( $create_route['iarf_mcp']['privacy'] ?? '', 'Actor-private' ) !== false, 'create privacy guidance is missing' );

$preview_route = personal_event_endpoint( $preview, 'POST' );
personal_event_test_assert( is_array( $preview_route ), 'personal event preview is not registered' );
personal_event_test_assert( ( $preview_route['iarf_mcp']['dry_run'] ?? false ) === true, 'preview is not documented as dry-run' );
personal_event_test_assert( ( $preview_route['args']['title']['required'] ?? false ) === true, 'preview does not use the create shape' );
personal_event_test_assert( ( $preview_route['args']['idempotency_key']['required'] ?? true ) === false, 'preview incorrectly requires idempotency' );

$patch_route = personal_event_endpoint( $item, 'PATCH' );
$delete_route = personal_event_endpoint( $item, 'DELETE' );
$get_route = personal_event_endpoint( $item, 'GET' );
personal_event_test_assert( is_array( $get_route ) && is_array( $patch_route ) && is_array( $delete_route ), 'personal event item methods are incomplete' );
personal_event_test_assert( ( $patch_route['args']['id']['required'] ?? false ) === true, 'PATCH does not expose its item ID schema' );
personal_event_test_assert( ( $patch_route['args']['expected_revision']['required'] ?? false ) === true, 'PATCH does not require expected_revision' );
personal_event_test_assert( ( $delete_route['args']['expected_revision']['required'] ?? false ) === true, 'DELETE does not require expected_revision' );

$request = new WP_REST_Request(
    [
        'title' => 'Private block',
        'start' => '2026-09-01T09:00:00+02:00',
        'end' => '2026-09-01T10:00:00+02:00',
        'timezone' => 'Europe/Warsaw',
        'all_day' => false,
        'idempotency_key' => '550e8400-e29b-41d4-a716-446655440000',
    ]
);
$created = $controller->create_personal_event( $request );
personal_event_test_assert( $created instanceof WP_REST_Response && $created->get_status() === 201, 'create did not return HTTP 201' );
personal_event_test_assert( $events->calls[0][0] === 'create' && $events->calls[0][1] === 7, 'create did not derive owner from current actor' );
personal_event_test_assert( ! array_key_exists( 'user_id', $events->calls[0][2] ), 'create forwarded a target user field' );
personal_event_test_assert( $events->calls[0][2]['starts_at'] === $request->get_json_params()['start'] && ! array_key_exists( 'start', $events->calls[0][2] ), 'timed start was not translated to the domain field' );

$listed = $controller->list_personal_events( new WP_REST_Request( [], [
    'from' => '2026-09-01T00:00:00+02:00',
    'to' => '2026-09-08T00:00:00+02:00',
] ) );
personal_event_test_assert( $listed instanceof WP_REST_Response, 'personal event list did not return a REST response' );
$list_call = end( $events->calls );
personal_event_test_assert( $list_call[0] === 'list' && $list_call[1] === 7, 'list did not derive owner from current actor' );
personal_event_test_assert( $list_call[2] === '2026-08-31 22:00:00' && $list_call[3] === '2026-09-07 22:00:00', 'list did not translate RFC3339 range to UTC MySQL values' );

$preview_response = $controller->preview_personal_event( new WP_REST_Request( [
    'title' => 'Preview only',
    'start' => '2026-09-01',
    'end' => '2026-09-02',
    'all_day' => true,
] ) );
personal_event_test_assert( $preview_response instanceof WP_REST_Response, 'preview did not return a REST response' );
$preview_call = end( $events->calls );
personal_event_test_assert( $preview_call[0] === 'preview', 'preview did not call the non-mutating domain method' );
personal_event_test_assert( $preview_call[2]['start_date'] === '2026-09-01' && ! array_key_exists( 'start', $preview_call[2] ), 'all-day start was not translated to the domain field' );
personal_event_test_assert( strlen( $preview_call[2]['idempotency_key'] ?? '' ) >= 16, 'preview did not receive a transient validation key' );

$forbidden = $controller->create_personal_event( new WP_REST_Request( [
    'title' => 'Wrong target',
    'start' => '2026-09-01T09:00:00Z',
    'end' => '2026-09-01T10:00:00Z',
    'idempotency_key' => '550e8400-e29b-41d4-a716-446655440001',
    'owner_id' => 99,
] ) );
personal_event_test_assert( is_wp_error( $forbidden ) && $forbidden->get_error_code() === 'personal_event_target_forbidden', 'arbitrary owner targeting was not rejected' );

$patched = $controller->update_personal_event( new WP_REST_Request(
    [ 'title' => 'Changed', 'expected_revision' => 1 ],
    [ 'id' => 41 ]
) );
personal_event_test_assert( $patched instanceof WP_REST_Response && end( $events->calls )[0] === 'update', 'PATCH did not dispatch with current actor' );
personal_event_test_assert( end( $events->calls )[1] === 7 && end( $events->calls )[2] === 41, 'PATCH targeted the wrong owner or item' );

$deleted = $controller->delete_personal_event( new WP_REST_Request(
    [ 'expected_revision' => 2 ],
    [ 'id' => 41, 'expected_revision' => 2 ]
) );
personal_event_test_assert( $deleted instanceof WP_REST_Response && end( $events->calls )[0] === 'delete', 'DELETE did not dispatch' );
personal_event_test_assert( end( $events->calls )[3] === 2, 'DELETE did not pass the compare-and-swap revision' );

echo "Personal calendar event transport test passed.\n";
