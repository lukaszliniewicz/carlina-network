<?php
/**
 * Member data is for signed-in, approved members only.
 *
 * The member directory and its schema, and member profiles refuse
 * signed-out and unapproved callers; `members/me` stays open to any signed-in
 * account, which the pending screen needs. BuddyPress and the WordPress user
 * routes are closed the same way on requests the HTTP client makes, while the
 * Network's own internal dispatches, WP-Cron and WP-CLI are not affected.
 *
 * Runs the real account-containment gate and member-data guard
 * (security-core.php), the real route inventory, cache matrix, policy
 * repository, kernel and REST enforcer, and the permission callbacks the real
 * controllers register. WordPress dispatch order is emulated as in
 * lms_pending_visitor_read_test.php; endpoint callbacks are stand-ins.
 */

declare(strict_types=1);

// The REST enforcer audits every decision through error_log().
ini_set( 'error_log', '/dev/null' );

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
    private array $headers = [];

    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
    public function set_status( $status ): void { $this->status = (int) $status; }
    public function header( $name, $value ): void { $this->headers[ (string) $name ] = (string) $value; }
    public function get_headers(): array { return $this->headers; }
}

final class MDA_Request {
    public function __construct(
        private string $method,
        private string $route,
        private array $params = []
    ) {}

    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_param( $name ) { return $this->params[ (string) $name ] ?? null; }
    public function get_json_params(): array { return $this->params; }
    public function get_query_params(): array { return $this->params; }
    public function get_header( $name ): string { return ''; }
}

$GLOBALS['mda_filters'] = [];
$GLOBALS['mda_routes'] = [];
$GLOBALS['mda_current_user'] = 0;
$GLOBALS['mda_transients'] = [];
$GLOBALS['mda_callback_runs'] = 0;
$GLOBALS['mda_serving'] = false;
$GLOBALS['mda_doing_cron'] = false;

// 7 approved, 8 pending, 9 suspended.
$GLOBALS['mda_user_meta'] = [
    7 => [ 'iarf_approval_status' => 'approved' ],
    8 => [ 'iarf_approval_status' => 'pending' ],
    9 => [ 'iarf_approval_status' => 'suspended' ],
];
$GLOBALS['mda_slugs'] = [ 'approved.member' => 7, 'pending.member' => 8 ];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response || $value instanceof WP_Error ? $value : new WP_REST_Response( $value );
}
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, JSON_UNESCAPED_SLASHES | (int) $flags ); }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['mda_filters'][ (string) $hook ][ (int) $priority ][] = [ $callback, (int) $accepted_args ];
}
function add_action( ...$args ): void {}
function apply_filters( $hook, $value, ...$args ) {
    $registered = $GLOBALS['mda_filters'][ (string) $hook ] ?? [];
    ksort( $registered );
    foreach ( $registered as $callbacks ) {
        foreach ( $callbacks as [ $callback, $accepted_args ] ) {
            $value = $callback( ...array_slice( array_merge( [ $value ], $args ), 0, max( 1, $accepted_args ) ) );
        }
    }
    return $value;
}
function get_current_user_id(): int { return (int) $GLOBALS['mda_current_user']; }
function wp_set_current_user( $id, $name = '' ): void { $GLOBALS['mda_current_user'] = (int) $id; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function get_user_meta( $user_id, $key, $single = true ) {
    return $GLOBALS['mda_user_meta'][ (int) $user_id ][ (string) $key ] ?? '';
}
function get_userdata( $user_id ) { return false; }
function get_user_by( $field, $value ) {
    $id = $field === 'slug' ? ( $GLOBALS['mda_slugs'][ (string) $value ] ?? 0 ) : 0;
    return $id > 0 ? (object) [ 'ID' => $id ] : false;
}
function user_can( $user_id, $capability ): bool { return false; }
function current_user_can( $capability ): bool { return false; }
function is_super_admin( $user_id = null ): bool { return false; }
function get_option( $key, $default = false ) { return $default; }
// The sign-up route lists the site's languages: an English site that names no others.
function get_locale(): string { return 'en_US'; }
function add_option( ...$args ): bool { return true; }
function delete_option( ...$args ): bool { return true; }
function get_transient( $key ) { return $GLOBALS['mda_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl ): bool {
    $GLOBALS['mda_transients'][ $key ] = $value;
    return true;
}
function wp_schedule_single_event( ...$args ): bool { return true; }
function register_rest_route( $namespace, $route, $args = [] ): bool {
    $GLOBALS['mda_routes'][ '/' . $namespace . $route ] = $args;
    return true;
}
function esc_url_raw( $url ): string { return (string) $url; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function untrailingslashit( $value ): string { return rtrim( (string) $value, '/\\' ); }
function rest_authorization_required_code(): int { return is_user_logged_in() ? 403 : 401; }
function absint( $value ): int { return abs( (int) $value ); }
function wp_is_serving_rest_request(): bool { return (bool) $GLOBALS['mda_serving']; }
function wp_doing_cron(): bool { return (bool) $GLOBALS['mda_doing_cron']; }

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/security-core.php';
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-route-policy-inventory.php',
    'class-cache-classification-matrix.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-projection-registry.php',
    'class-rest-policy-enforcer.php',
] as $file ) {
    require $plugin . 'inc/security/' . $file;
}
require $plugin . 'inc/directory/class-directory-configuration.php';
require $plugin . 'inc/directory/class-directory-request-schemas.php';
require $plugin . 'inc/api/class-directory-controller.php';
require $plugin . 'inc/api/class-system-controller.php';
require $plugin . 'inc/api/class-member-controller.php';

$enforcer = IARF_REST_Policy_Enforcer::from_plugin_path( $plugin );
$enforcer->register_hooks();

// The real route registrations; the controllers' services are never called.
( new IARF_Directory_Controller() )->register_routes();
( new ReflectionClass( IARF_System_Controller::class ) )->newInstanceWithoutConstructor()->register_routes();
( new ReflectionClass( IARF_Member_Controller::class ) )->newInstanceWithoutConstructor()->register_routes();

$passes = 0;
function mda_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

/** The permission callback a controller registered for a route pattern. */
function mda_permission( string $pattern ): callable {
    $callback = $GLOBALS['mda_routes'][ $pattern ]['permission_callback'] ?? null;
    mda_assert( is_callable( $callback ), "{$pattern} registers a permission callback" );
    return $callback;
}

/** A stand-in endpoint: the member row a profile or directory read returns. */
function mda_member_read( $request ): array {
    $GLOBALS['mda_callback_runs']++;
    return [ 'id' => get_current_user_id(), 'name' => 'Member', 'route' => $request->get_route() ];
}

/**
 * Mirror WP_REST_Server::dispatch() and respond_to_request() for one matched
 * handler. $served is the `rest_route` WordPress is serving over HTTP, or null
 * outside a REST request; a request whose route differs is an internal one.
 */
function mda_dispatch( int $user_id, string $method, string $route, array $params = [], ?callable $permission = null, ?string $served = null ): array {
    $GLOBALS['mda_current_user'] = $user_id;
    $GLOBALS['mda_callback_runs'] = 0;
    $GLOBALS['mda_serving'] = $served !== null;
    $GLOBALS['wp'] = (object) [ 'query_vars' => $served === null ? [] : [ 'rest_route' => $served ] ];
    $request = new MDA_Request( $method, $route, $params );
    $handler = [ 'callback' => 'mda_member_read' ];

    $response = apply_filters( 'rest_pre_dispatch', null, null, $request );
    if ( $response === null ) {
        $response = apply_filters( 'rest_request_before_callbacks', null, $handler, $request );
        if ( ! is_wp_error( $response ) ) {
            $permitted = $permission ? $permission( $request ) : true;
            if ( is_wp_error( $permitted ) ) {
                $response = $permitted;
            } elseif ( $permitted !== true ) {
                $response = new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', [ 'status' => rest_authorization_required_code() ] );
            }
        }
        if ( ! is_wp_error( $response ) ) {
            $dispatch_result = apply_filters( 'rest_dispatch_request', null, $request, $route, $handler );
            $response = $dispatch_result !== null ? $dispatch_result : mda_member_read( $request );
        }
        $response = apply_filters( 'rest_request_after_callbacks', $response, $handler, $request );
    }
    if ( is_wp_error( $response ) ) {
        $data = $response->get_error_data();
        $response = new WP_REST_Response(
            [ 'code' => $response->get_error_code(), 'message' => $response->get_error_message(), 'data' => $data ],
            is_array( $data ) ? (int) ( $data['status'] ?? 500 ) : 500
        );
    }
    $response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $response ), null, $request );

    return [
        'status'       => $response->get_status(),
        'code'         => is_array( $response->get_data() ) ? ( $response->get_data()['code'] ?? '' ) : '',
        'user_after'   => get_current_user_id(),
        'callback_ran' => $GLOBALS['mda_callback_runs'] > 0,
    ];
}

function mda_assert_refused( array $result, int $status, string $code, string $message ): void {
    mda_assert(
        $result['status'] === $status && $result['code'] === $code && ! $result['callback_ran'],
        "{$message} (got {$result['status']} {$result['code']})"
    );
}

function mda_assert_reached( array $result, string $message ): void {
    mda_assert( $result['status'] === 200 && $result['callback_ran'], "{$message} (got {$result['status']} {$result['code']})" );
}

$inventory = json_decode( (string) file_get_contents( $plugin . 'config/route-policy-inventory.json' ), true );
$inventory_entry = static function ( string $path ) use ( $inventory ): array {
    foreach ( $inventory['routes'] as $entry ) {
        if ( $entry['path'] === $path && $entry['methods'] === [ 'GET' ] ) return $entry;
    }
    mda_assert( false, "{$path} is in the route inventory" );
    return [];
};

// --- The Network's member routes. ------------------------------------------

$profile_pattern = '/iarf/v1/members/(?P<slug>[\w.-]+)';
$member_routes = [
    // Registered pattern => [ concrete route, params, expected permission callback ]
    '/iarf/v1/directory/members' => [ '/iarf/v1/directory/members', [ 'page' => '1' ], 'iarf_rest_require_approved_user' ],
    '/iarf/v1/directory/schema'  => [ '/iarf/v1/directory/schema', [], 'iarf_rest_require_approved_user' ],
    $profile_pattern             => [ '/iarf/v1/members/approved.member', [ 'slug' => 'approved.member' ], 'IARF_Member_Controller::can_read_member_profile' ],
];
foreach ( $member_routes as $pattern => [ $route, $params, $permission_name ] ) {
    $registered = $GLOBALS['mda_routes'][ $pattern ]['permission_callback'] ?? null;
    $registered_name = is_array( $registered ) ? get_class( $registered[0] ) . '::' . $registered[1] : $registered;
    mda_assert( $registered_name === $permission_name, "{$pattern} registers {$permission_name}" );
    $entry = $inventory_entry( $pattern );
    mda_assert(
        $entry['permission_callback'] === $permission_name && $entry['auth_class'] === 'approved_member',
        "the inventory classifies {$pattern} as an approved-member read with the registered callback"
    );

    $permission = mda_permission( $pattern );
    mda_assert_refused( mda_dispatch( 0, 'GET', $route, $params, $permission, $route ), 401, 'rest_not_logged_in', "a signed-out visitor is asked to sign in for {$route}" );
    mda_assert_refused( mda_dispatch( 8, 'GET', $route, $params, $permission, $route ), 403, 'pending_approval', "a pending account is refused {$route}" );
    mda_assert_refused( mda_dispatch( 9, 'GET', $route, $params, $permission, $route ), 403, 'account_suspended', "a suspended account is refused {$route}" );
    mda_assert_reached( mda_dispatch( 7, 'GET', $route, $params, $permission, $route ), "an approved member reads {$route}" );
}

// The permission callbacks refuse on their own, before the enforcer.
$GLOBALS['mda_current_user'] = 0;
$profile_permission = mda_permission( $profile_pattern );
$anonymous = $profile_permission( new MDA_Request( 'GET', '/iarf/v1/members/approved.member', [ 'slug' => 'approved.member' ] ) );
mda_assert( is_wp_error( $anonymous ) && $anonymous->get_error_data()['status'] === 401, 'the profile permission callback refuses a signed-out read' );
$GLOBALS['mda_current_user'] = 8;
$pending = $profile_permission( new MDA_Request( 'GET', '/iarf/v1/members/approved.member', [ 'slug' => 'approved.member' ] ) );
mda_assert( is_wp_error( $pending ) && $pending->get_error_code() === 'pending_approval', 'the profile permission callback refuses a pending account' );
mda_assert( $profile_permission( new MDA_Request( 'GET', '/iarf/v1/members/me', [ 'slug' => 'me' ] ) ) === true, 'the profile permission callback admits a pending account reading me' );

// members/me: any signed-in account, the pending screen reads it.
$me = [ 'slug' => 'me' ];
mda_assert_refused( mda_dispatch( 0, 'GET', '/iarf/v1/members/me', $me, $profile_permission, '/iarf/v1/members/me' ), 401, 'rest_not_logged_in', 'a signed-out visitor has no me' );
$pending_me = mda_dispatch( 8, 'GET', '/iarf/v1/members/me', $me, $profile_permission, '/iarf/v1/members/me' );
mda_assert_reached( $pending_me, 'a pending account reads its own profile through me' );
mda_assert( $pending_me['user_after'] === 8, 'me is read as the pending account itself, not as a visitor' );
mda_assert_reached( mda_dispatch( 9, 'GET', '/iarf/v1/members/me', $me, $profile_permission, '/iarf/v1/members/me' ), 'a suspended account reads its own profile through me' );
mda_assert_reached( mda_dispatch( 7, 'GET', '/iarf/v1/members/me', $me, $profile_permission, '/iarf/v1/members/me' ), 'an approved member reads its own profile through me' );
mda_assert_refused(
    mda_dispatch( 8, 'GET', '/iarf/v1/members/pending.member', [ 'slug' => 'pending.member' ], $profile_permission, '/iarf/v1/members/pending.member' ),
    403,
    'pending_approval',
    'a pending account reading its own slug is still refused: only me is exempt'
);

// --- BuddyPress and the WordPress user routes on client requests. ------------

foreach ( [
    '/buddypress/v1/members',
    '/buddypress/v1/activity',
    '/buddypress/v1/xprofile/fields',
    '/buddypress/v1/xprofile/3/data/7',
    '/buddypress/v1/groups',
    '/buddypress/v1',
    '/wp/v2/users',
    '/wp/v2/users/7',
    '/wp/v2/users/me',
    '/iarf/v1/activity/topics',
    '/iarf/v1/activity/pinned',
    '/iarf/v1/tags',
    '/iarf/v1/tags/peace/topics',
    '/iarf-cal/v1/groups',
] as $route ) {
    mda_assert_refused( mda_dispatch( 0, 'GET', $route, [], null, $route ), 401, 'rest_not_logged_in', "a signed-out visitor is asked to sign in for {$route}" );
    mda_assert_refused( mda_dispatch( 8, 'GET', $route, [], null, $route ), 403, 'pending_approval', "a pending account is refused {$route}" );
    mda_assert_refused( mda_dispatch( 9, 'GET', $route, [], null, $route ), 403, 'account_suspended', "a suspended account is refused {$route}" );
    mda_assert_reached( mda_dispatch( 7, 'GET', $route, [], null, $route ), "an approved member reaches {$route}" );
}

// Writes are closed too, and the route is compared as WordPress serves it.
mda_assert_refused( mda_dispatch( 8, 'PUT', '/wp/v2/users/me', [ 'name' => 'Changed' ], null, '/wp/v2/users/me' ), 403, 'pending_approval', 'a pending account cannot edit its WordPress user' );
mda_assert_refused( mda_dispatch( 8, 'POST', '/buddypress/v1/activity', [], null, '/buddypress/v1/activity' ), 403, 'pending_approval', 'a pending account cannot post BuddyPress activity' );
mda_assert_refused( mda_dispatch( 0, 'GET', '/buddypress/v1/members', [], null, '/buddypress/v1/members/' ), 401, 'rest_not_logged_in', 'a trailing slash on the served route is the same request' );
mda_assert_refused( mda_dispatch( 0, 'GET', '/BuddyPress/V1/Members', [], null, '/BuddyPress/V1/Members' ), 401, 'rest_not_logged_in', 'route case does not matter, as in WordPress routing' );

// A batch request carries the client's own requests.
mda_assert_refused( mda_dispatch( 8, 'PUT', '/wp/v2/users/me', [ 'name' => 'Changed' ], null, '/batch/v1' ), 403, 'pending_approval', 'a batched user edit is a client request' );
mda_assert_reached( mda_dispatch( 7, 'PUT', '/wp/v2/users/me', [ 'name' => 'Changed' ], null, '/batch/v1' ), 'an approved member can batch a user edit' );

// CORS preflight describes the route and carries no member data.
mda_assert_reached( mda_dispatch( 0, 'OPTIONS', '/buddypress/v1/members', [], null, '/buddypress/v1/members' ), 'the guard leaves OPTIONS to WordPress' );

// Other routes and look-alikes are untouched.
mda_assert_reached( mda_dispatch( 0, 'GET', '/wp/v2/posts', [], null, '/wp/v2/posts' ), 'a signed-out visitor still reads posts' );
mda_assert( ! iarf_rest_is_member_data_route( '/wp/v2/users-directory' ), 'a route that merely starts with users is not the user route' );
mda_assert( ! iarf_rest_is_member_data_route( '/buddypress/v10/members' ), 'another BuddyPress version is not this namespace' );
// A group's own access check follows this one, so only the refusals are asked here.
foreach ( [ '/iarf/v1/groups/3/topics', '/iarf/v1/groups/3/settings' ] as $route ) {
    mda_assert_refused( mda_dispatch( 0, 'GET', $route, [], null, $route ), 401, 'rest_not_logged_in', "a signed-out visitor is asked to sign in for {$route}" );
    mda_assert_refused( mda_dispatch( 8, 'GET', $route, [], null, $route ), 403, 'pending_approval', "a pending account is refused {$route}" );
}
foreach ( [ '/iarf/v1/activity/7/context', '/iarf/v1/groups/3/pages', '/iarf/v1/tagset', '/iarf-cal/v1/groups/3/roster', '/iarf-cal/v1/events', '/iarf-lms/v1/settings' ] as $mda_other ) {
    mda_assert( ! iarf_rest_is_member_data_route( $mda_other ), "{$mda_other} keeps its own rule" );
}
mda_assert( ! iarf_rest_is_member_data_route( '/x/buddypress/v1/members' ), 'the namespace is anchored at the start' );

// --- Internal dispatches, WP-Cron and WP-CLI are not the client's requests. ---

mda_assert_reached(
    mda_dispatch( 0, 'GET', '/buddypress/v1/members', [], null, '/iarf-lms/v1/courses' ),
    'an internal rest_do_request() while a signed-out visitor is served is not blocked'
);
mda_assert_reached(
    mda_dispatch( 8, 'GET', '/buddypress/v1/xprofile/fields', [], null, '/iarf/v1/members/me' ),
    'an internal BuddyPress read inside a pending account\'s own request is not blocked'
);
mda_assert_reached(
    mda_dispatch( 7, 'GET', '/buddypress/v1/members', [], null, '/iarf/v1/directory/members' ),
    'the member directory\'s internal BuddyPress read still works'
);
mda_assert_reached( mda_dispatch( 0, 'GET', '/wp/v2/users', [], null, null ), 'a page load\'s internal user read is not blocked' );

$GLOBALS['mda_doing_cron'] = true;
mda_assert_reached( mda_dispatch( 0, 'GET', '/buddypress/v1/members', [], null, null ), 'a WP-Cron internal BuddyPress read is not blocked' );
mda_assert_reached(
    mda_dispatch( 0, 'GET', '/buddypress/v1/members', [], null, '/buddypress/v1/members' ),
    'WP-Cron is never a client request, even with a REST route set'
);
$GLOBALS['mda_doing_cron'] = false;

// Defined last: a constant cannot be undefined again.
define( 'WP_CLI', true );
mda_assert_reached( mda_dispatch( 0, 'GET', '/wp/v2/users', [], null, null ), 'a WP-CLI user read is not blocked' );
mda_assert_reached(
    mda_dispatch( 0, 'GET', '/buddypress/v1/activity', [], null, '/buddypress/v1/activity' ),
    'WP-CLI is never a client request, even with a REST route set'
);

echo "Member data access tests passed ({$passes} assertions).\n";
