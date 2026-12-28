<?php
/**
 * Contradictory route parameters are refused before permission callbacks.
 *
 * WordPress resolves get_param() in JSON, POST, GET, URL order, so a body or
 * query value of the same name as a URL segment shadows the segment the
 * policy repository resolved. The enforcer's rest_request_before_callbacks
 * filter now refuses any differing duplicate on a managed route (400
 * rest_route_param_conflict), passes equal duplicates and nulls (isset
 * semantics, as in WP_REST_Request::get_param()), and leaves unmanaged
 * routes and an already-answered request untouched.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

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

final class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
}

/**
 * Request double with WordPress parameter sources kept apart, so the test
 * can place the same name in URL, query, body and JSON independently.
 * get_param() follows core order with isset() semantics (null is skipped).
 */
final class Route_Param_Conflict_Request {
    /**
     * @param array<string,mixed> $url   URL segment parameters.
     * @param array<string,mixed> $query Query parameters.
     * @param array<string,mixed> $body  Form body parameters.
     * @param array<string,mixed> $json  JSON body parameters.
     */
    public function __construct(
        private string $method,
        private string $route,
        private array $url = [],
        private array $query = [],
        private array $body = [],
        private array $json = []
    ) {}

    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_url_params(): array { return $this->url; }
    public function get_query_params(): array { return $this->query; }
    public function get_body_params(): array { return $this->body; }
    public function get_json_params(): array { return $this->json; }
    public function get_header( $name ): string { return ''; }

    public function get_param( $name ) {
        foreach ( [ $this->json, $this->body, $this->query, $this->url ] as $source ) {
            if ( isset( $source[ (string) $name ] ) ) return $source[ (string) $name ];
        }
        return null;
    }

    public function get_params(): array {
        return array_merge( $this->url, $this->query, $this->body, $this->json );
    }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function sanitize_key( $value ): string {
    return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id(): int { return 7; }
function add_filter( ...$args ): void { $GLOBALS['route_param_filters'][] = $args; }
function add_action( ...$args ): void {}
function iarf_security_audit_event( $event, $context = [] ): void {
    $GLOBALS['route_param_audits'][] = [ $event, $context ];
}
function iarf_rate_limit_identity( ...$args ) { return false; }

$GLOBALS['route_param_audits'] = [];
// Capture hook registrations instead of discarding them.
$GLOBALS['route_param_filters'] = [];

$root = dirname( __DIR__ );
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-route-policy-inventory.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-projection-registry.php',
    'class-rest-policy-enforcer.php',
] as $file ) {
    require $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}

function route_param_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['route_param_passes'] = $passes;
}

$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);
$enforcer = new IARF_REST_Policy_Enforcer(
    $inventory,
    new IARF_Policy_Repository(),
    new IARF_Policy_Kernel(),
    new IARF_Projection_Registry()
);

// The filter is registered for rest_request_before_callbacks.
$enforcer->register_hooks();
$before_callbacks_hook = null;
foreach ( $GLOBALS['route_param_filters'] as $registration ) {
    if ( 'rest_request_before_callbacks' === ( $registration[0] ?? null ) ) {
        $before_callbacks_hook = $registration;
        break;
    }
}
route_param_assert(
    $before_callbacks_hook !== null
        && [ $enforcer, 'before_callbacks' ] === ( $before_callbacks_hook[1] ?? null ),
    'register_hooks registers before_callbacks on rest_request_before_callbacks'
);

$activity_route = '/iarf/v1/activity/74/context';
$roster_route   = '/pandatask/v1/work-entries/501';

// A differing query value contradicts the URL segment.
$request = new Route_Param_Conflict_Request( 'GET', $activity_route, [ 'id' => '74' ], [ 'id' => '75' ] );
$result  = $enforcer->before_callbacks( null, [], $request );
route_param_assert( $result instanceof WP_Error, 'a differing query id is refused' );
route_param_assert( 'rest_route_param_conflict' === $result->get_error_code(), 'the refusal carries the conflict code' );
route_param_assert( 400 === ( $result->get_error_data()['status'] ?? 0 ), 'the refusal is a 400' );
route_param_assert( 'id' === ( $result->get_error_data()['field'] ?? null ), 'the refusal names the conflicting field' );
route_param_assert( str_contains( $result->get_error_message(), 'id' ), 'the refusal message names the field' );
route_param_assert(
    ( $GLOBALS['route_param_audits'][ count( $GLOBALS['route_param_audits'] ) - 1 ][0] ?? null ) === 'policy_route_param_conflict',
    'the refusal is recorded as a security audit event'
);

// A differing form body value contradicts the URL segment.
$request = new Route_Param_Conflict_Request( 'POST', '/iarf-cal/v1/rosters/74/generate', [ 'roster_id' => '74' ], [], [ 'roster_id' => 75 ] );
$result  = $enforcer->before_callbacks( null, [], $request );
route_param_assert(
    $result instanceof WP_Error && 'rest_route_param_conflict' === $result->get_error_code()
        && 'roster_id' === ( $result->get_error_data()['field'] ?? null ),
    'a differing body roster_id is refused and named'
);

// A differing JSON value contradicts the URL segment.
$request = new Route_Param_Conflict_Request( 'POST', $activity_route, [ 'id' => '74' ], [], [], [ 'id' => 75 ] );
$result  = $enforcer->before_callbacks( null, [], $request );
route_param_assert(
    $result instanceof WP_Error && 'rest_route_param_conflict' === $result->get_error_code(),
    'a differing JSON id is refused'
);

// A non-scalar duplicate cannot be compared with the segment.
$request = new Route_Param_Conflict_Request( 'POST', $activity_route, [ 'id' => '74' ], [], [], [ 'id' => [ 74 ] ] );
$result  = $enforcer->before_callbacks( null, [], $request );
route_param_assert(
    $result instanceof WP_Error && 'rest_route_param_conflict' === $result->get_error_code(),
    'a non-scalar JSON id is refused'
);

// Equal duplicates pass in every source, whatever their PHP type.
$request = new Route_Param_Conflict_Request(
    'POST',
    $activity_route,
    [ 'id' => '74' ],
    [ 'id' => '74' ],
    [ 'id' => 74 ],
    [ 'id' => '74' ]
);
route_param_assert(
    null === $enforcer->before_callbacks( null, [], $request ),
    'equal duplicates in query, body and JSON pass'
);

// A null value is transparent under core get_param() isset() semantics: it
// never shadows the URL segment, so it cannot make the gates diverge.
$request = new Route_Param_Conflict_Request( 'POST', $activity_route, [ 'id' => '74' ], [], [], [ 'id' => null ] );
route_param_assert(
    null === $enforcer->before_callbacks( null, [], $request ),
    'a null JSON id passes, matching get_param() isset() semantics'
);

// Names that are not URL segments are ordinary request fields.
$request = new Route_Param_Conflict_Request( 'GET', $activity_route, [ 'id' => '74' ], [ 'page' => '2' ], [], [ 'filter' => 'x' ] );
route_param_assert(
    null === $enforcer->before_callbacks( null, [], $request ),
    'non-segment parameters are untouched'
);

// An unmanaged route is untouched, conflict or not.
$request = new Route_Param_Conflict_Request( 'GET', '/wp/v2/posts/74', [ 'id' => '74' ], [ 'id' => '75' ] );
route_param_assert(
    null === $enforcer->before_callbacks( null, [], $request ),
    'an unmanaged route is untouched'
);

// A managed Pandatask route is covered the same way.
$request = new Route_Param_Conflict_Request( 'GET', $roster_route, [ 'id' => '501' ], [ 'id' => '502' ] );
$result  = $enforcer->before_callbacks( null, [], $request );
route_param_assert(
    $result instanceof WP_Error && 'rest_route_param_conflict' === $result->get_error_code(),
    'a differing query id on a managed Pandatask route is refused'
);

// A request already answered with a WP_Error passes through untouched.
$request = new Route_Param_Conflict_Request( 'GET', $activity_route, [ 'id' => '74' ], [ 'id' => '75' ] );
$earlier = new WP_Error( 'rest_forbidden', 'No.', [ 'status' => 403 ] );
route_param_assert(
    $earlier === $enforcer->before_callbacks( $earlier, [], $request ),
    'an existing WP_Error response passes through untouched'
);

// WordPress matches routes without regard to letter case, so /IARF/v1/...
// reaches the /iarf/v1/... handler. Such a path must stay managed, and with
// no exact policy entry it is refused as unclassified (fail closed).
foreach ( [ '/IARF/v1/me', '/Iarf/v1/activity/74/context', '/IARF-CAL/v1/containers/74/generate-blocks', '/iarf-lms/V1/courses' ] as $mixed ) {
    route_param_assert( $inventory->is_managed_route( $mixed ), "a mixed-case path is still managed: {$mixed}" );
    route_param_assert( null === $inventory->find( 'GET', $mixed ), "a mixed-case path has no policy entry: {$mixed}" );
}
route_param_assert( is_array( $inventory->find( 'GET', '/iarf/v1/me' ) ), 'the lower-case path keeps its policy entry' );
route_param_assert( ! $inventory->is_managed_route( '/WP/v2/posts' ), 'an unmanaged namespace stays unmanaged in any case' );

$GLOBALS['route_param_audits'] = [];
$result = $enforcer->authorize( null, new Route_Param_Conflict_Request( 'GET', '/IARF/v1/activity/74/context', [ 'id' => '74' ] ), '/iarf/v1/activity/(?P<id>\\d+)/context', [] );
route_param_assert(
    $result instanceof WP_Error && 'rest_forbidden' === $result->get_error_code() && 403 === ( $result->get_error_data()['status'] ?? null ),
    'authorize refuses a mixed-case namespace with 403'
);
route_param_assert(
    'policy_route_unclassified' === ( $GLOBALS['route_param_audits'][0][0] ?? null ),
    'the mixed-case refusal is audited as unclassified'
);
$result = $enforcer->before_callbacks( null, [], new Route_Param_Conflict_Request( 'POST', '/IARF-CAL/v1/containers/74/generate-blocks', [ 'id' => '74' ], [], [], [ 'id' => 75 ] ) );
route_param_assert(
    $result instanceof WP_Error && 'rest_route_param_conflict' === $result->get_error_code(),
    'the conflict check also covers a mixed-case namespace'
);

echo "Route parameter conflict tests passed ({$GLOBALS['route_param_passes']} assertions).\n";
