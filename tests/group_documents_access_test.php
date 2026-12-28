<?php

declare(strict_types=1);

// Group Documents are for approved accounts on every documents route, as a group's topics and settings are.
//
// Dispatches each documents route that the real IARF_Group_Controller registers, through the real REST guard in
// security-core.php and the controller's permission callbacks, as a signed-out visitor, a pending account, an
// approved non-member and an approved member of a public and of a private group. Internal dispatches keep working.
// Renaming, moving and deleting a file are for group administrators, moderators and site administrators; uploads and
// new folders stay open to members. Asking for a file's link is open to members, who get the file's own address where
// the group is open to its members only; where links are open, the service refuses members who may not manage documents.
// Where a group administrator has switched Documents off, reads and writes alike are refused to members and group
// administrators; a site administrator still reaches them.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function sanitize_key( mixed $key ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
function wp_is_serving_rest_request(): bool { return (bool) $GLOBALS['docs_serving']; }
function wp_doing_cron(): bool { return false; }
function get_current_user_id(): int { return (int) $GLOBALS['docs_user']; }
function rest_authorization_required_code(): int { return get_current_user_id() > 0 ? 403 : 401; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function user_can( int $user_id, string $capability ): bool { return false; }
function current_user_can( string $capability ): bool { return $capability === 'manage_options' && in_array( get_current_user_id(), $GLOBALS['docs_site_admins'], true ); }
function is_super_admin( mixed $user_id = null ): bool { return in_array( get_current_user_id(), $GLOBALS['docs_site_admins'], true ); }
function get_user_meta( int $user_id, string $key, bool $single = false ): mixed { return $GLOBALS['docs_meta'][ $user_id ][ $key ] ?? ''; }
function groups_get_group( array $args ): ?object {
    $id = (int) ( $args['group_id'] ?? 0 );
    return isset( $GLOBALS['docs_groups'][ $id ] ) ? (object) [ 'id' => $id, 'status' => $GLOBALS['docs_groups'][ $id ]['status'] ] : null;
}
function groups_is_user_member( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['docs_groups'][ $group_id ]['members'] ?? [], true ); }
function groups_is_user_admin( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['docs_groups'][ $group_id ]['admins'] ?? [], true ); }
function groups_is_user_mod( int $user_id, int $group_id ): bool { return in_array( $user_id, $GLOBALS['docs_groups'][ $group_id ]['mods'] ?? [], true ); }
function groups_get_groupmeta( int $group_id, string $key, bool $single = true ): string { return $GLOBALS['docs_groupmeta'][ $group_id ][ $key ] ?? ''; }
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['docs_filters'][ $hook ][ $priority ][] = $callback;
    return true;
}
function add_action( mixed ...$args ): void {}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
    $by_priority = $GLOBALS['docs_filters'][ $hook ] ?? [];
    ksort( $by_priority );
    foreach ( $by_priority as $callbacks ) {
        foreach ( $callbacks as $callback ) {
            $value = $callback( $value, ...$args );
        }
    }
    return $value;
}
function register_rest_route( string $namespace, string $route, array $args, bool $override = false ): bool {
    $GLOBALS['docs_routes'][] = [ 'full' => '/' . $namespace . $route, 'pattern' => '#^/' . $namespace . $route . '$#', 'args' => $args ];
    return true;
}

final class Docs_Request implements ArrayAccess {
    public function __construct( private string $method, private string $route, private array $params ) {}
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_param( string $name ): mixed { return $this->params[ $name ] ?? null; }
    public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
    public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void {}
    public function offsetUnset( mixed $offset ): void {}
}

$GLOBALS['docs_meta'] = [
    8 => [ 'iarf_approval_status' => 'pending' ],
    7 => [ 'iarf_approval_status' => 'approved' ],
    9 => [ 'iarf_approval_status' => 'approved' ],
    10 => [ 'iarf_approval_status' => 'approved' ],
    12 => [ 'iarf_approval_status' => 'approved' ],
    6 => [ 'iarf_approval_status' => 'approved' ],
];
$GLOBALS['docs_groups'] = [
    3 => [ 'status' => 'private', 'members' => [ 7, 10 ], 'admins' => [ 10 ] ],
    5 => [ 'status' => 'public', 'members' => [ 7, 12 ], 'mods' => [ 12 ] ],
    // Documents switched off by the group's administrator.
    11 => [ 'status' => 'private', 'members' => [ 7, 10, 12 ], 'admins' => [ 10 ], 'mods' => [ 12 ] ],
];
$GLOBALS['docs_groupmeta'] = [ 11 => [ 'iarf_docs_enabled' => '0' ] ];
$GLOBALS['docs_site_admins'] = [ 6 ];
$GLOBALS['docs_routes'] = [];
$GLOBALS['docs_filters'] = [];

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/security-core.php';
require $plugin . 'inc/services/class-group-service.php';
require $plugin . 'inc/api/class-group-controller.php';

( new ReflectionClass( IARF_Group_Controller::class ) )->newInstanceWithoutConstructor()->register_routes();

$checks = 0;
function docs_check( bool $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) {
        fwrite( STDERR, "Group documents access failed: {$message}\n" );
        exit( 1 );
    }
    $checks++;
}

/** The route and URL parameters a concrete path matches, as WordPress resolves them. */
function docs_match( string $method, string $path ): ?array {
    foreach ( $GLOBALS['docs_routes'] as $registered ) {
        if ( preg_match( $registered['pattern'], $path, $matches ) !== 1 ) continue;
        if ( strtoupper( (string) $registered['args']['methods'] ) !== strtoupper( $method ) ) continue;
        return [ $registered['args'], array_filter( $matches, 'is_string', ARRAY_FILTER_USE_KEY ) ];
    }
    return null;
}

/**
 * Mirror WP_REST_Server::respond_to_request(): the pre-dispatch filters, then the route's permission
 * callback. $served is the REST route WordPress is serving, or null for an internal dispatch.
 */
function docs_dispatch( int $user_id, string $method, string $path, ?string $served = null ): array {
    $served ??= $path;
    $GLOBALS['docs_user'] = $user_id;
    $GLOBALS['docs_serving'] = true;
    $GLOBALS['wp'] = (object) [ 'query_vars' => [ 'rest_route' => $served ] ];
    [ $args, $params ] = docs_match( $method, $path ) ?? [ null, null ];
    docs_check( is_array( $args ), "{$method} {$path} is a registered route" );
    $request = new Docs_Request( strtoupper( $method ), $path, $params );

    $result = apply_filters( 'rest_pre_dispatch', null, null, $request );
    if ( $result === null ) {
        $permitted = call_user_func( $args['permission_callback'], $request );
        if ( is_wp_error( $permitted ) ) {
            $result = $permitted;
        } elseif ( $permitted !== true ) {
            $result = new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', [ 'status' => rest_authorization_required_code() ] );
        }
    }
    if ( $result === null ) return [ 'reached' => true, 'status' => 200, 'code' => '' ];
    return [ 'reached' => false, 'status' => (int) ( $result->data['status'] ?? 500 ), 'code' => $result->code ];
}

// Every documents route the controller registers, with its ids filled in.
$documents = array_values( array_filter( $GLOBALS['docs_routes'], static fn( array $r ): bool => str_contains( $r['full'], '/groups/(?P<id>\d+)/docs' ) ) );
docs_check( count( $documents ) === 12, 'the controller registers the documents routes' );

function docs_path( string $full, int $group_id ): string {
    return str_replace( [ '(?P<id>\d+)', '(?P<file_id>[\w-]+)' ], [ (string) $group_id, 'file42' ], $full );
}

foreach ( $documents as $registered ) {
    $method = (string) $registered['args']['methods'];
    $is_read = $method === 'GET';
    $changes_file = str_contains( $registered['full'], '(?P<file_id>' );
    // Who the group's files are open to, and who may change the files of a folder, is for administrators: moderators
    // and members are refused it. Every other change to a file is reached by members; the service decides from the
    // folder's choice who may make it (group_documents_change_policy_test.php).
    $admin_only = str_ends_with( $registered['full'], '/docs/access' ) || str_ends_with( $registered['full'], '/change-policy' ) || str_ends_with( $registered['full'], '/docs/sharing/retry' );

    foreach ( [ 3, 5 ] as $group_id ) {
        $path = docs_path( $registered['full'], $group_id );
        $label = "{$method} {$path}";

        $visitor = docs_dispatch( 0, $method, $path );
        docs_check( ! $visitor['reached'] && $visitor['status'] === 401 && $visitor['code'] === 'rest_not_logged_in', "a signed-out visitor is asked to sign in for {$label}" );

        $pending = docs_dispatch( 8, $method, $path );
        docs_check( ! $pending['reached'] && $pending['status'] === 403 && $pending['code'] === 'pending_approval', "a pending account is refused {$label}" );

        $member = docs_dispatch( 7, $method, $path );
        if ( $admin_only ) {
            docs_check( ! $member['reached'] && $member['status'] === 403 && $member['code'] === 'rest_forbidden', "an approved member is refused {$label}" );
        } else {
            docs_check( $member['reached'], "an approved member reaches {$label}" );
        }

        // The group administrator of group 3 and the moderator of group 5 are both members, as is the site administrator.
        if ( $admin_only ) {
            docs_check( $group_id !== 3 || docs_dispatch( 10, $method, $path )['reached'], "a group administrator reaches {$label}" );
            docs_check( ! docs_dispatch( 12, $method, $path )['reached'], "a group moderator is refused {$label}" );
        } else {
            $manager = docs_dispatch( $group_id === 3 ? 10 : 12, $method, $path );
            docs_check( $manager['reached'], "a group administrator or moderator reaches {$label}" );
        }
        docs_check( docs_dispatch( 6, $method, $path )['reached'], "a site administrator reaches {$label}" );

        $outsider = docs_dispatch( 9, $method, $path );
        if ( $is_read && $group_id === 5 ) {
            docs_check( $outsider['reached'], "an approved account reads the documents of a public group: {$label}" );
        } else {
            docs_check( ! $outsider['reached'] && $outsider['status'] === 403 && $outsider['code'] === 'rest_forbidden', "an approved non-member is refused {$label}" );
        }
    }
}

// With Documents switched off, members and group administrators and moderators are refused on every route, reads and writes alike.
foreach ( $documents as $registered ) {
    $method = (string) $registered['args']['methods'];
    $path = docs_path( $registered['full'], 11 );
    $label = "{$method} {$path}";

    foreach ( [ 7 => 'an approved member', 10 => 'a group administrator', 12 => 'a group moderator' ] as $user_id => $who ) {
        $refused = docs_dispatch( $user_id, $method, $path );
        docs_check( ! $refused['reached'] && $refused['status'] === 403 && $refused['code'] === 'rest_forbidden', "{$who} is refused {$label} while Documents are off" );
    }
    docs_check( docs_dispatch( 6, $method, $path )['reached'], "a site administrator reaches {$label} while Documents are off" );
}

// An internal dispatch, made while a signed-out visitor is served, is not the client's request.
docs_check(
    docs_dispatch( 0, 'GET', docs_path( '/iarf/v1/groups/(?P<id>\d+)/docs', 5 ), '/iarf-lms/v1/courses' )['reached'],
    'an internal dispatch of the documents list is not blocked'
);

fwrite( STDOUT, "Group documents access passed ({$checks} checks).\n" );
