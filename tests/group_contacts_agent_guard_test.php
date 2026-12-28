<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The agent guard: in a group that keeps contacts from external services, an
 * agent or API client cannot add members, raise a role, make the group public
 * or give it a parent, through the Network's routes or BuddyPress's; nobody
 * outside the app deletes a group whose directory holds records. The app is
 * never refused, unchanged values pass, and other routes are not read at all.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-agent-guard.php';

const PROTECTED_GROUP = 5;
const OPEN_GROUP = 6;
const EMPTY_PROTECTED_GROUP = 7;
const TRASH_ONLY_GROUP = 8;
const PUBLIC_PROTECTED_GROUP = 9;
const PARENT_GROUP = 3;
const ACTOR = 1;
const MEMBER = 20;

const AGENT_MESSAGE = 'This group keeps some contacts from agents and connected apps, so this change can be made in the app only.';

/** Stands in for the security log; records each event. */
function iarf_security_audit_event( $event, $context = [] ) {
    $GLOBALS['audit_events'][] = [ 'event' => $event, 'context' => $context ];
}

/** BuddyPress keeps invitations and membership requests in one table, told apart by type. */
function fixture_invitation_rows( string $type, $args ): array {
    $id = (int) ( $args['id'] ?? 0 );
    $row = $GLOBALS['fixture_invitations'][ $id ] ?? null;
    if ( ! $row || $type !== $row['type'] ) return [];
    return [ $id => (object) [ 'id' => $id, 'item_id' => $row['group_id'], 'user_id' => MEMBER ] ];
}
function groups_get_invites( $args = [] ) { return fixture_invitation_rows( 'invite', $args ); }
function groups_get_requests( $args = [] ) { return fixture_invitation_rows( 'request', $args ); }

/** Stands in for the Network's hierarchy service: active parents and children per group. */
final class IARF_Group_Hierarchy_Service {
    public static int $reads = 0;
    public static int $child_reads = 0;
    private static ?self $instance = null;

    public static function instance(): self {
        return self::$instance ??= new self();
    }

    /** @return int[] */
    public function get_parent_ids( $group_id ): array {
        self::$reads++;
        return $GLOBALS['fixture_parents'][ (int) $group_id ] ?? [];
    }

    /** @return int[] */
    public function get_child_ids( $parent_id ): array {
        self::$child_reads++;
        return $GLOBALS['fixture_children'][ (int) $parent_id ] ?? [];
    }
}

function guard_world(): Group_Contacts_Fixture_DB {
    $db = contacts_world();
    IARF_Group_Contacts_Agent_Guard::forget();
    IARF_Group_Contacts_Agent_Guard::register_hooks();
    IARF_Group_Hierarchy_Service::$reads = 0;
    IARF_Group_Hierarchy_Service::$child_reads = 0;
    $GLOBALS['audit_events'] = [];
    $GLOBALS['fixture_parents'] = [];
    $GLOBALS['fixture_children'] = [];
    $GLOBALS['fixture_invitations'] = [
        31 => [ 'type' => 'request', 'group_id' => PROTECTED_GROUP ],
        32 => [ 'type' => 'request', 'group_id' => OPEN_GROUP ],
        41 => [ 'type' => 'invite', 'group_id' => PROTECTED_GROUP ],
        42 => [ 'type' => 'invite', 'group_id' => OPEN_GROUP ],
    ];
    contacts_user( ACTOR, 'Acting admin' );
    wp_set_current_user( ACTOR );

    foreach ( [ PROTECTED_GROUP, OPEN_GROUP, EMPTY_PROTECTED_GROUP, TRASH_ONLY_GROUP, PARENT_GROUP ] as $group_id ) contacts_group( $group_id );
    contacts_group( PUBLIC_PROTECTED_GROUP, [ 'status' => 'public' ] );

    contacts_label( PROTECTED_GROUP, 'Partner' );
    contacts_label( PROTECTED_GROUP, 'Confidential', [ 'kept_from_external' => true, 'view' => [ 'roles' => [], 'users' => [ ACTOR ] ] ] );
    contacts_label( OPEN_GROUP, 'Restricted', [ 'view' => [ 'roles' => [ 'moderators' ], 'users' => [] ] ] );
    contacts_label( EMPTY_PROTECTED_GROUP, 'Confidential', [ 'kept_from_external' => true ] );
    contacts_label( PUBLIC_PROTECTED_GROUP, 'Confidential', [ 'kept_from_external' => true ] );

    contacts_record( PROTECTED_GROUP, 'Ada Lovelace' );
    contacts_record( OPEN_GROUP, 'Mary Somerville' );
    contacts_record( TRASH_ONLY_GROUP, 'Caroline Herschel', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ACTOR ] );
    return $db;
}

function as_origin( string $origin ): void {
    IARF_Group_Contacts_Request_Origin::override( $origin );
}

/** A request as the stand-in REST server builds it from a route, its URL parameters and an optional JSON body. */
function build_request( string $method, string $route, array $params = [], ?array $json = null ): WP_REST_Request {
    $request = new WP_REST_Request( $method, $route );
    foreach ( $params as $key => $value ) $request->set_param( $key, $value );
    if ( null !== $json ) $request->set_json( $json );
    return $request;
}

/**
 * Core's order for one request: the callbacks before the permission check, the route's permission callback, then
 * rest_dispatch_request, where the guard and the policy enforcer answer. Returns what core would respond with.
 *
 * @return mixed
 */
function dispatch_in_core_order( WP_REST_Request $request, string $route, bool $permitted, $earlier = null ) {
    $handler = [ 'methods' => [ $request->get_method() => true ] ];
    $response = apply_filters( 'rest_request_before_callbacks', $earlier, $handler, $request );
    if ( ! is_wp_error( $response ) && ! $permitted ) {
        $response = new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', [ 'status' => 403 ] );
    }
    if ( ! is_wp_error( $response ) ) {
        $response = apply_filters( 'rest_dispatch_request', null, $request, $route, $handler );
    }
    return $response;
}

/**
 * Run one request through the guard, as WordPress would once the route has admitted it.
 *
 * @param array<string,mixed>      $params URL and query parameters.
 * @param array<string,mixed>|null $json    The JSON body, which overrides them as in WordPress.
 * @param mixed                    $earlier An error an earlier callback already set, or null.
 * @return array{result:mixed,queries:int,events:array<int,array<string,mixed>>}
 */
function run_guard( string $method, string $route, array $params = [], ?array $json = null, $earlier = null ): array {
    global $wpdb;
    $request = build_request( $method, $route, $params, $json );
    $statements = count( $wpdb->statements );
    $events = count( $GLOBALS['audit_events'] );
    $result = dispatch_in_core_order( $request, $route, true, $earlier );
    return [
        'result'  => $result,
        'queries' => count( $wpdb->statements ) - $statements,
        'events'  => array_slice( $GLOBALS['audit_events'], $events ),
    ];
}

/**
 * Every row of the table that refuses in a protected group, built for one
 * group: [ label, method, route, URL parameters, JSON body ].
 *
 * @return array<int,array{0:string,1:string,2:string,3:array<string,mixed>,4:array<string,mixed>|null}>
 */
function refusing_cases( int $group ): array {
    $request = PROTECTED_GROUP === $group ? 31 : 32;
    $invite = PROTECTED_GROUP === $group ? 41 : 42;
    $id = (string) $group;
    $member = (string) MEMBER;
    return [
        [ 'Network add-member', 'POST', "/iarf/v1/groups/{$id}/add-member", [ 'id' => $id ], [ 'user_id' => MEMBER ] ],
        [ 'Network invitation sent (it accepts a pending request at once)', 'POST', "/iarf/v1/groups/{$id}/invites", [ 'id' => $id ], [ 'user_id' => MEMBER ] ],
        [ 'Network promote to admin', 'POST', "/iarf/v1/groups/{$id}/members/{$member}/promote", [ 'id' => $id, 'user_id' => $member ], [ 'role' => 'admin' ] ],
        [ 'Network promote to moderator', 'POST', "/iarf/v1/groups/{$id}/members/{$member}/promote", [ 'id' => $id, 'user_id' => $member ], [ 'role' => 'mod' ] ],
        [ 'Network promote without a role (the controller reads admin)', 'POST', "/iarf/v1/groups/{$id}/members/{$member}/promote", [ 'id' => $id, 'user_id' => $member ], null ],
        [ 'Network promote with role true (the service promotes it to admin)', 'POST', "/iarf/v1/groups/{$id}/members/{$member}/promote", [ 'id' => $id, 'user_id' => $member ], [ 'role' => true ] ],
        [ 'Network settings making the group public', 'POST', "/iarf/v1/groups/{$id}/settings", [ 'id' => $id ], [ 'name' => 'Renamed', 'status' => 'public' ] ],
        [ 'Network settings making the group public, in capitals', 'POST', "/iarf/v1/groups/{$id}/settings", [ 'id' => $id ], [ 'status' => 'PUBLIC' ] ],
        [ 'Network settings giving a parent', 'POST', "/iarf/v1/groups/{$id}/settings", [ 'id' => $id ], [ 'parent_group_id' => PARENT_GROUP ] ],
        [ 'Network parent request', 'POST', "/iarf/v1/groups/{$id}/parents", [ 'id' => $id ], [ 'parent_id' => PARENT_GROUP ] ],
        [ 'Network parent approval for the child', 'POST', "/iarf/v1/groups/{$id}/parents/" . PARENT_GROUP . '/approve', [ 'id' => $id, 'parent_id' => (string) PARENT_GROUP ], null ],
        [ 'Network invitation acceptance', 'POST', "/iarf/v1/groups/invites/{$id}/accept", [ 'id' => $id ], null ],
        [ 'BuddyPress group made public (PUT)', 'PUT', "/buddypress/v1/groups/{$id}", [ 'id' => $id, 'status' => 'public' ], null ],
        [ 'BuddyPress group given a parent (PATCH)', 'PATCH', "/buddypress/v1/groups/{$id}", [ 'id' => $id, 'parent_id' => PARENT_GROUP ], null ],
        [ 'BuddyPress group made public (POST, also EDITABLE)', 'POST', "/buddypress/v1/groups/{$id}", [ 'id' => $id ], [ 'status' => 'public' ] ],
        [ 'BuddyPress member added', 'POST', "/buddypress/v1/groups/{$id}/members", [ 'group_id' => $id ], [ 'user_id' => MEMBER ] ],
        [ 'BuddyPress member promoted to moderator', 'PUT', "/buddypress/v1/groups/{$id}/members/{$member}", [ 'group_id' => $id, 'user_id' => $member, 'action' => 'promote', 'role' => 'mod' ], null ],
        [ 'BuddyPress member promoted to admin (POST)', 'POST', "/buddypress/v1/groups/{$id}/members/{$member}", [ 'group_id' => $id, 'user_id' => $member, 'action' => 'promote', 'role' => 'admin' ], null ],
        [ 'BuddyPress "demote" to admin, which promotes', 'PATCH', "/buddypress/v1/groups/{$id}/members/{$member}", [ 'group_id' => $id, 'user_id' => $member, 'action' => 'demote', 'role' => 'admin' ], null ],
        [ 'BuddyPress member unbanned', 'PUT', "/buddypress/v1/groups/{$id}/members/{$member}", [ 'group_id' => $id, 'user_id' => $member, 'action' => 'unban', 'role' => 'member' ], null ],
        [ 'BuddyPress invitation sent', 'POST', '/buddypress/v1/groups/invites', [], [ 'group_id' => $group, 'user_id' => MEMBER ] ],
        [ 'BuddyPress membership request sent (it accepts a pending invitation at once)', 'POST', '/buddypress/v1/groups/membership-requests', [], [ 'group_id' => $group, 'user_id' => MEMBER ] ],
        [ 'BuddyPress membership request accepted', 'PUT', "/buddypress/v1/groups/membership-requests/{$request}", [ 'request_id' => (string) $request ], null ],
        [ 'BuddyPress invitation accepted', 'PATCH', "/buddypress/v1/groups/invites/{$invite}", [ 'invite_id' => (string) $invite ], null ],
    ];
}

// --- Registration ---------------------------------------------------------

$db = guard_world();
$registered = $GLOBALS['fixture_hooks']['rest_dispatch_request'][5][0] ?? null;
check_same( [ 'IARF_Group_Contacts_Agent_Guard', 'before_dispatch' ], $registered[0] ?? null, 'the guard answers on rest_dispatch_request at priority 5, after the permission callback and before the enforcer at 10' );
check_same( 4, $registered[1] ?? null, 'the guard takes the result, the request, the route and the handler' );
check( ! str_contains( print_r( $GLOBALS['fixture_hooks']['rest_request_before_callbacks'] ?? [], true ), 'Agent_Guard' ), 'the guard does not answer before the permission callback' );
check(
    str_contains( (string) file_get_contents( __DIR__ . '/../wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' ), 'IARF_Group_Contacts_Agent_Guard::register_hooks();' ),
    'the plugin loader registers the guard with the other contacts hooks'
);

// --- The route's own permission check comes first ---------------------------

as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$protected_id = (string) PROTECTED_GROUP;
$protected_route = "/iarf/v1/groups/{$protected_id}/add-member";
$protected_request = static fn() => build_request( 'POST', $protected_route, [ 'id' => $protected_id ], [ 'user_id' => MEMBER ] );
$events_before = count( $GLOBALS['audit_events'] );
$route_refusal = dispatch_in_core_order( $protected_request(), $protected_route, false );
check(
    is_wp_error( $route_refusal ) && 'rest_forbidden' === $route_refusal->get_error_code(),
    'an agent that the route refuses gets the route\'s own refusal, even in a protected group'
);
check_same( [], array_slice( $GLOBALS['audit_events'], $events_before ), 'the route\'s refusal writes no contacts audit event and tells nothing about the group' );
check_error( dispatch_in_core_order( $protected_request(), $protected_route, true ), 'contacts_agent_refused', 'an agent that the route admits is still refused in a protected group' );

// --- Every refusing row, for agents and API clients ------------------------

foreach ( [ IARF_Group_Contacts_Request_Origin::AGENT, IARF_Group_Contacts_Request_Origin::API ] as $origin ) {
    $db = guard_world();
    as_origin( $origin );
    foreach ( refusing_cases( PROTECTED_GROUP ) as [ $label, $method, $route, $params, $json ] ) {
        $run = run_guard( $method, $route, $params, $json );
        check_error( $run['result'], 'contacts_agent_refused', "{$origin}: {$label} is refused in a protected group" );
        if ( $run['result'] instanceof WP_Error ) {
            check_same( AGENT_MESSAGE, $run['result']->get_error_message(), "{$origin}: {$label} says why" );
            check_same( [ 'status' => 403 ], $run['result']->get_error_data(), "{$origin}: {$label} answers 403" );
        }
        check_same( 1, count( $run['events'] ), "{$origin}: {$label} writes one audit event" );
        check_same( [
            'event'   => 'contacts_agent_refused',
            'context' => [ 'route' => $route, 'method' => $method, 'group_id' => PROTECTED_GROUP, 'actor_id' => ACTOR ],
        ], $run['events'][0] ?? null, "{$origin}: {$label} audits the route, method, group and actor" );
    }

    foreach ( refusing_cases( OPEN_GROUP ) as [ $label, $method, $route, $params, $json ] ) {
        $run = run_guard( $method, $route, $params, $json );
        check_same( null, $run['result'], "{$origin}: {$label} passes in a group that keeps nothing from agents" );
        check_same( [], $run['events'], "{$origin}: {$label} in an open group writes no audit event" );
    }
}

// --- The app is never refused, and costs no query --------------------------

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::APP );
$app_cases = array_merge( refusing_cases( PROTECTED_GROUP ), [
    [ 'BuddyPress group deleted with records', 'DELETE', '/buddypress/v1/groups/' . PROTECTED_GROUP, [ 'id' => (string) PROTECTED_GROUP ], null ],
    [ 'BuddyPress unknown membership request accepted', 'PUT', '/buddypress/v1/groups/membership-requests/99', [ 'request_id' => '99' ], null ],
] );
foreach ( $app_cases as [ $label, $method, $route, $params, $json ] ) {
    $run = run_guard( $method, $route, $params, $json );
    check_same( null, $run['result'], "app: {$label} passes" );
    check_same( 0, $run['queries'], "app: {$label} runs no query" );
    check_same( [], $run['events'], "app: {$label} writes no audit event" );
}

// --- Unchanged values, demotions, bans and removals pass -------------------

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$GLOBALS['fixture_parents'][ PROTECTED_GROUP ] = [ PARENT_GROUP ];
$GLOBALS['fixture_groups'][ PROTECTED_GROUP ]['parent_id'] = PARENT_GROUP;
$p = (string) PROTECTED_GROUP;
$m = (string) MEMBER;
$passing = [
    [ 'Network settings resending private', 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'status' => 'private', 'name' => 'Same' ] ],
    [ 'Network settings resending the current parent', 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'parent_group_id' => PARENT_GROUP ] ],
    [ 'Network settings hiding the group', 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'status' => 'hidden' ] ],
    [ 'Network demotion to member', 'POST', "/iarf/v1/groups/{$p}/members/{$m}/promote", [ 'id' => $p, 'user_id' => $m ], [ 'role' => 'member' ] ],
    [ 'Network removal', 'DELETE', "/iarf/v1/groups/{$p}/members/{$m}", [ 'id' => $p, 'user_id' => $m ], null ],
    [ 'Network parent removal', 'DELETE', "/iarf/v1/groups/{$p}/parents/" . PARENT_GROUP, [ 'id' => $p, 'parent_id' => (string) PARENT_GROUP ], null ],
    [ 'BuddyPress group resending private', 'PUT', "/buddypress/v1/groups/{$p}", [ 'id' => $p, 'status' => 'private' ], null ],
    [ 'BuddyPress group resending its parent', 'PATCH', "/buddypress/v1/groups/{$p}", [ 'id' => $p, 'parent_id' => PARENT_GROUP ], null ],
    [ 'BuddyPress group with an empty parent, which BuddyPress ignores', 'PUT', "/buddypress/v1/groups/{$p}", [ 'id' => $p, 'parent_id' => 0, 'name' => 'Renamed' ], null ],
    [ 'BuddyPress demotion to member', 'PUT', "/buddypress/v1/groups/{$p}/members/{$m}", [ 'group_id' => $p, 'user_id' => $m, 'action' => 'demote', 'role' => 'member' ], null ],
    [ 'BuddyPress ban', 'PUT', "/buddypress/v1/groups/{$p}/members/{$m}", [ 'group_id' => $p, 'user_id' => $m, 'action' => 'ban', 'role' => 'member' ], null ],
    [ 'BuddyPress promote to member, which changes nothing', 'PATCH', "/buddypress/v1/groups/{$p}/members/{$m}", [ 'group_id' => $p, 'user_id' => $m, 'action' => 'promote', 'role' => 'member' ], null ],
    [ 'BuddyPress update with its defaults (promote, member)', 'PUT', "/buddypress/v1/groups/{$p}/members/{$m}", [ 'group_id' => $p, 'user_id' => $m ], null ],
    [ 'BuddyPress removal', 'DELETE', "/buddypress/v1/groups/{$p}/members/{$m}", [ 'group_id' => $p, 'user_id' => $m ], null ],
    [ 'BuddyPress membership request rejected', 'DELETE', '/buddypress/v1/groups/membership-requests/31', [ 'request_id' => '31' ], null ],
];
foreach ( $passing as [ $label, $method, $route, $params, $json ] ) {
    $run = run_guard( $method, $route, $params, $json );
    check_same( null, $run['result'], "agent: {$label} passes in a protected group" );
    check_same( [], $run['events'], "agent: {$label} writes no audit event" );
}

$run = run_guard( 'POST', '/iarf/v1/groups/' . PUBLIC_PROTECTED_GROUP . '/settings', [ 'id' => (string) PUBLIC_PROTECTED_GROUP ], [ 'status' => 'public' ] );
check_same( null, $run['result'], 'agent: resending public for a group that is already public passes' );
$run = run_guard( 'PUT', '/buddypress/v1/groups/' . PUBLIC_PROTECTED_GROUP, [ 'id' => (string) PUBLIC_PROTECTED_GROUP, 'status' => 'public' ], null );
check_same( null, $run['result'], 'agent: BuddyPress resending public for a public group passes' );

$run = run_guard( 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'parent_group_id' => 4 ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: a second parent beside the current one is refused' );
foreach ( [ 0, '', null, '0' ] as $no_parent ) {
    $run = run_guard( 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'parent_group_id' => $no_parent ] );
    check_same( null, $run['result'], 'agent: parent_group_id ' . json_encode( $no_parent ) . ' only detaches the current parent, which narrows, and passes' );
}
$run = run_guard( 'PATCH', "/buddypress/v1/groups/{$p}", [ 'id' => $p, 'parent_id' => 4 ], null );
check_error( $run['result'], 'contacts_agent_refused', 'agent: BuddyPress moving the group to another parent is refused' );

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$run = run_guard( 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'parent_group_id' => 0 ] );
check_same( null, $run['result'], 'agent: parent_group_id 0 for a group with no parent passes' );
check_same( 0, IARF_Group_Hierarchy_Service::$reads, 'agent: parent_group_id 0 needs no read of the parents' );
check_same( 0, $run['queries'], 'agent: parent_group_id 0 alone runs no query' );
$run = run_guard( 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'parent_group_id' => PARENT_GROUP ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: a first parent for a protected group is refused' );
check_same( 1, IARF_Group_Hierarchy_Service::$reads, 'the parents are read when a parent is sent' );
$run = run_guard( 'POST', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ], [ 'name' => 'Renamed', 'features' => [ 'calendar' => true ] ] );
check_same( null, $run['result'], 'agent: other settings of a protected group pass' );
check_same( 0, $run['queries'], 'agent: settings without status or parent run no query' );
check_same( 1, IARF_Group_Hierarchy_Service::$reads, 'the parents are read only when parent_group_id is sent' );

// The link's child is the group tested, never the parent.
$run = run_guard( 'POST', '/iarf/v1/groups/' . OPEN_GROUP . "/parents/{$p}/approve", [ 'id' => (string) OPEN_GROUP, 'parent_id' => $p ], null );
check_same( null, $run['result'], 'agent: approving a protected group as the parent of an open child passes' );

// --- The group is the one the callback acts on ------------------------------

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$open = (string) OPEN_GROUP;
$run = run_guard( 'POST', "/iarf/v1/groups/{$open}/add-member", [ 'id' => $open ], [ 'id' => PROTECTED_GROUP, 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: a JSON id that overrides the path is the group tested, as the controller reads it' );
check_same( PROTECTED_GROUP, $run['events'][0]['context']['group_id'] ?? null, 'agent: the audit names the group the controller would have changed' );
$run = run_guard( 'PUT', "/buddypress/v1/groups/{$open}", [ 'id' => $open, 'group_id' => (string) PROTECTED_GROUP, 'status' => 'public' ], null );
check_error( $run['result'], 'contacts_agent_refused', 'agent: BuddyPress acts on group_id before id, and so does the guard' );
$run = run_guard( 'POST', "/IARF/V1/Groups/{$p}/Add-Member/", [ 'id' => $p ], [ 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: routes match without regard to case or a trailing slash, as WordPress matches them' );
$run = run_guard( 'PUT', "/buddypress/v1/groups/{$p}", [ 'id' => $p, 'status' => 'public ' ], null );
check_error( $run['result'], 'contacts_agent_refused', 'agent: a status sanitised to public is tested as public' );

// --- Unresolvable invitations and requests ---------------------------------

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
foreach ( [
    [ 'an unknown membership request', 'PUT', '/buddypress/v1/groups/membership-requests/99', [ 'request_id' => '99' ] ],
    [ 'an invitation id sent as a membership request', 'PUT', '/buddypress/v1/groups/membership-requests/41', [ 'request_id' => '41' ] ],
    [ 'an unknown invitation', 'PATCH', '/buddypress/v1/groups/invites/99', [ 'invite_id' => '99' ] ],
    [ 'invitation 0', 'POST', '/buddypress/v1/groups/invites/0', [ 'invite_id' => '0' ] ],
    [ 'a Network invitation to group 0', 'POST', '/iarf/v1/groups/invites/0/accept', [ 'id' => '0' ] ],
    [ 'a BuddyPress invitation sent without a group', 'POST', '/buddypress/v1/groups/invites', [ 'user_id' => (string) MEMBER ] ],
    [ 'a BuddyPress invitation sent to group 0', 'POST', '/buddypress/v1/groups/invites/', [ 'group_id' => '0', 'user_id' => (string) MEMBER ] ],
    [ 'a BuddyPress membership request without a group', 'POST', '/buddypress/v1/groups/membership-requests', [ 'user_id' => (string) MEMBER ] ],
    [ 'a BuddyPress membership request to group 0', 'POST', '/buddypress/v1/groups/membership-requests/', [ 'group_id' => '0' ] ],
] as [ $label, $method, $route, $params ] ) {
    $run = run_guard( $method, $route, $params );
    check_error( $run['result'], 'contacts_agent_refused', "agent: {$label} cannot be resolved and is refused" );
    check_same( 0, $run['events'][0]['context']['group_id'] ?? null, "agent: {$label} is audited with group 0" );
}

// --- Group deletion -------------------------------------------------------

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::API );
foreach ( [
    [ OPEN_GROUP, 'a group that keeps nothing from agents but holds a record' ],
    [ PROTECTED_GROUP, 'a protected group holding a record' ],
    [ TRASH_ONLY_GROUP, 'a group whose only record is in the trash' ],
] as [ $group_id, $label ] ) {
    $run = run_guard( 'DELETE', '/buddypress/v1/groups/' . $group_id, [ 'id' => (string) $group_id ] );
    check_error( $run['result'], 'contacts_group_delete_app_only', "api: deleting {$label} is refused" );
    if ( $run['result'] instanceof WP_Error ) check_same( [ 'status' => 403 ], $run['result']->get_error_data(), "api: deleting {$label} answers 403" );
    check_same( [ 'route' => '/buddypress/v1/groups/' . $group_id, 'method' => 'DELETE', 'group_id' => $group_id, 'actor_id' => ACTOR ], $run['events'][0]['context'] ?? null, "api: deleting {$label} is audited" );
    check_same( 'contacts_agent_refused', $run['events'][0]['event'] ?? null, "api: deleting {$label} is audited as a refusal" );
}
foreach ( [ EMPTY_PROTECTED_GROUP => 'a protected group with no records', 4 => 'a group without a directory' ] as $group_id => $label ) {
    $run = run_guard( 'DELETE', '/buddypress/v1/groups/' . $group_id, [ 'id' => (string) $group_id ] );
    check_same( null, $run['result'], "api: deleting {$label} passes" );
    check_same( [], $run['events'], "api: deleting {$label} writes no audit event" );
}
$run = run_guard( 'DELETE', '/buddypress/v1/groups/4', [ 'id' => '4', 'group_id' => (string) OPEN_GROUP ] );
check_error( $run['result'], 'contacts_group_delete_app_only', 'api: deletion tests the group BuddyPress would delete (group_id before id)' );

// --- Routes the guard does not match are not read ---------------------------

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
foreach ( [
    [ 'GET', "/iarf/v1/groups/{$p}/settings", [ 'id' => $p ] ],
    [ 'GET', "/buddypress/v1/groups/{$p}", [ 'id' => $p ] ],
    [ 'GET', "/buddypress/v1/groups/{$p}/members", [ 'group_id' => $p ] ],
    [ 'GET', "/iarf/v1/groups/{$p}/invites", [ 'id' => $p ] ],
    [ 'POST', "/iarf/v1/groups/{$p}/contacts", [ 'id' => $p ] ],
    [ 'POST', "/iarf/v1/groups/{$p}/contacts/1/restore", [ 'id' => $p, 'contact_id' => '1' ] ],
    [ 'GET', '/buddypress/v1/groups/invites', [ 'group_id' => $p ] ],
    [ 'GET', '/buddypress/v1/groups/membership-requests', [ 'group_id' => $p ] ],
    [ 'POST', "/buddypress/v1/groups/{$p}/members/{$m}/extra", [ 'group_id' => $p ] ],
    [ 'POST', '/iarf/v1/activity', [] ],
    [ 'PATCH', '/wp/v2/users/1', [ 'id' => '1' ] ],
] as [ $method, $route, $params ] ) {
    $run = run_guard( $method, $route, $params );
    check_same( null, $run['result'], "agent: {$method} {$route} is not the guard's and passes" );
    check_same( 0, $run['queries'], "agent: {$method} {$route} runs no query" );
}

// --- An earlier error is returned as it is ----------------------------------

$earlier = new WP_Error( 'rest_invalid_param', 'Invalid parameter(s): role', [ 'status' => 400 ] );
$run = run_guard( 'POST', "/iarf/v1/groups/{$p}/add-member", [ 'id' => $p ], [ 'user_id' => MEMBER ], $earlier );
check( $earlier === $run['result'], 'agent: an error already set is returned unchanged' );
check_same( 0, $run['queries'], 'agent: an error already set costs no query' );
check_same( [], $run['events'], 'agent: an error already set writes no audit event' );

// --- One query per group, a found protection kept, a failed read refusing ----

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$labels_table = IARF_Group_Contacts_Schema::table( 'labels' );
$first = run_guard( 'POST', "/iarf/v1/groups/{$p}/add-member", [ 'id' => $p ], [ 'user_id' => MEMBER ] );
$second = run_guard( 'POST', "/buddypress/v1/groups/{$p}/members", [ 'group_id' => $p ], [ 'user_id' => MEMBER ] );
check_same( 1, $first['queries'], 'a protected group is found with one query' );
check( str_contains( $db->statements[ count( $db->statements ) - 1 ], $labels_table ), 'the one query reads the labels table' );
check_same( 0, $second['queries'], 'a protected group found once is not read again in the same request' );
$open_first = run_guard( 'POST', "/iarf/v1/groups/{$open}/add-member", [ 'id' => $open ], [ 'user_id' => MEMBER ] );
contacts_label( OPEN_GROUP, 'Confidential', [ 'kept_from_external' => true ] );
$open_second = run_guard( 'POST', "/iarf/v1/groups/{$open}/add-member", [ 'id' => $open ], [ 'user_id' => MEMBER ] );
check_same( null, $open_first['result'], 'an open group passes' );
check_error( $open_second['result'], 'contacts_agent_refused', 'a group protected later in the same request is refused: an open finding is not kept' );

$db = guard_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$db->fail_sql = 'kept_from_external';
$run = run_guard( 'POST', "/iarf/v1/groups/{$open}/add-member", [ 'id' => $open ], [ 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'a failed read of the labels refuses rather than opens' );
$db->fail_sql = IARF_Group_Contacts_Schema::table( 'contacts' );
$run = run_guard( 'DELETE', '/buddypress/v1/groups/4', [ 'id' => '4' ] );
check_error( $run['result'], 'contacts_group_delete_app_only', 'a failed read of the records refuses the deletion rather than allowing it' );

// --- Members reach protected descendants that include inherited members ------

const TOP = 10;
const CHILD = 11;
const GRANDCHILD = 12;

/** A parent, child and grandchild under the guard world; returns the database. */
function family_world(): Group_Contacts_Fixture_DB {
    $db = guard_world();
    foreach ( [ TOP, CHILD, GRANDCHILD ] as $group_id ) contacts_group( $group_id );
    $GLOBALS['fixture_children'] = [ TOP => [ CHILD ], CHILD => [ GRANDCHILD ] ];
    $GLOBALS['fixture_invitations'][33] = [ 'type' => 'request', 'group_id' => TOP ];
    $GLOBALS['fixture_invitations'][43] = [ 'type' => 'invite', 'group_id' => TOP ];
    return $db;
}

/**
 * The rows that add a member or raise a role, aimed at TOP.
 *
 * @return array<int,array{0:string,1:string,2:string,3:array<string,mixed>,4:array<string,mixed>|null}>
 */
function member_cases(): array {
    $top = (string) TOP;
    $member = (string) MEMBER;
    return [
        [ 'Network add-member', 'POST', "/iarf/v1/groups/{$top}/add-member", [ 'id' => $top ], [ 'user_id' => MEMBER ] ],
        [ 'Network promote', 'POST', "/iarf/v1/groups/{$top}/members/{$member}/promote", [ 'id' => $top, 'user_id' => $member ], [ 'role' => 'mod' ] ],
        [ 'Network invitation acceptance', 'POST', "/iarf/v1/groups/invites/{$top}/accept", [ 'id' => $top ], null ],
        [ 'Network invitation sent', 'POST', "/iarf/v1/groups/{$top}/invites", [ 'id' => $top ], [ 'user_id' => MEMBER ] ],
        [ 'BuddyPress invitation sent', 'POST', '/buddypress/v1/groups/invites', [], [ 'group_id' => TOP, 'user_id' => MEMBER ] ],
        [ 'BuddyPress membership request sent', 'POST', '/buddypress/v1/groups/membership-requests', [], [ 'group_id' => TOP, 'user_id' => MEMBER ] ],
        [ 'BuddyPress member added', 'POST', "/buddypress/v1/groups/{$top}/members", [ 'group_id' => $top ], [ 'user_id' => MEMBER ] ],
        [ 'BuddyPress member promoted', 'PUT', "/buddypress/v1/groups/{$top}/members/{$member}", [ 'group_id' => $top, 'user_id' => $member, 'action' => 'promote', 'role' => 'admin' ], null ],
        [ 'BuddyPress member unbanned', 'PATCH', "/buddypress/v1/groups/{$top}/members/{$member}", [ 'group_id' => $top, 'user_id' => $member, 'action' => 'unban' ], null ],
        [ 'BuddyPress membership request accepted', 'PUT', '/buddypress/v1/groups/membership-requests/33', [ 'request_id' => '33' ], null ],
        [ 'BuddyPress invitation accepted', 'PATCH', '/buddypress/v1/groups/invites/43', [ 'invite_id' => '43' ], null ],
    ];
}

/**
 * The rows that change the group itself, aimed at TOP: [ label, method, route, URL parameters, JSON body ].
 *
 * @return array<int,array{0:string,1:string,2:string,3:array<string,mixed>,4:array<string,mixed>|null}>
 */
function structure_cases(): array {
    $top = (string) TOP;
    return [
        [ 'making the group public', 'POST', "/iarf/v1/groups/{$top}/settings", [ 'id' => $top ], [ 'status' => 'public' ] ],
        [ 'giving the group a new parent in its settings', 'POST', "/iarf/v1/groups/{$top}/settings", [ 'id' => $top ], [ 'parent_group_id' => PARENT_GROUP ] ],
        [ 'a parent request', 'POST', "/iarf/v1/groups/{$top}/parents", [ 'id' => $top ], [ 'parent_id' => PARENT_GROUP ] ],
        [ 'a parent approval', 'POST', "/iarf/v1/groups/{$top}/parents/" . PARENT_GROUP . '/approve', [ 'id' => $top, 'parent_id' => (string) PARENT_GROUP ], null ],
        [ 'BuddyPress making the group public', 'PUT', "/buddypress/v1/groups/{$top}", [ 'id' => $top, 'status' => 'public' ], null ],
        [ 'BuddyPress giving the group a parent', 'PATCH', "/buddypress/v1/groups/{$top}", [ 'id' => $top, 'parent_id' => PARENT_GROUP ], null ],
    ];
}

$db = family_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
contacts_label( CHILD, 'Confidential', [ 'kept_from_external' => true ] );
contacts_configure( CHILD, [ 'include_inherited' => true ] );
foreach ( member_cases() as [ $label, $method, $route, $params, $json ] ) {
    $run = run_guard( $method, $route, $params, $json );
    check_error( $run['result'], 'contacts_agent_refused', "agent: {$label} in the parent of a protected child that includes inherited members is refused" );
    check_same( [ 'route' => $route, 'method' => $method, 'group_id' => TOP, 'actor_id' => ACTOR, 'protected_group_id' => CHILD ], $run['events'][0]['context'] ?? null, "agent: {$label} audits the parent and names the protected child" );
}
$reads = IARF_Group_Hierarchy_Service::$child_reads;
$run = run_guard( 'POST', '/iarf/v1/groups/' . TOP . '/add-member', [ 'id' => (string) TOP ], [ 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: the parent stays refused' );
check_same( $reads, IARF_Group_Hierarchy_Service::$child_reads, 'a protected descendant found once is not looked for again in the same request' );
check_same( 1, $run['queries'], 'a cached descendant costs only the parent\'s own label query' );

// Every row but deletion looks down the hierarchy; what changes nothing still passes.
foreach ( structure_cases() as [ $label, $method, $route, $params, $json ] ) {
    $run = run_guard( $method, $route, $params, $json );
    check_error( $run['result'], 'contacts_agent_refused', "agent: {$label} of the parent of a protected child that includes inherited members is refused" );
    check_same( CHILD, $run['events'][0]['context']['protected_group_id'] ?? null, "agent: {$label} names the protected child" );
}
$GLOBALS['fixture_parents'][ TOP ] = [ PARENT_GROUP ];
$GLOBALS['fixture_groups'][ TOP ]['parent_id'] = PARENT_GROUP;
foreach ( [
    [ 'POST', '/iarf/v1/groups/' . TOP . '/settings', [ 'id' => (string) TOP ], [ 'status' => 'private', 'parent_group_id' => PARENT_GROUP ], 'resending the parent\'s settings' ],
    [ 'POST', '/iarf/v1/groups/' . TOP . '/settings', [ 'id' => (string) TOP ], [ 'parent_group_id' => 0 ], 'detaching the parent\'s own parent' ],
    [ 'PUT', '/buddypress/v1/groups/' . TOP, [ 'id' => (string) TOP, 'status' => 'private', 'parent_id' => PARENT_GROUP ], null, 'BuddyPress resending the parent\'s settings' ],
    [ 'PUT', '/buddypress/v1/groups/' . TOP . '/members/' . MEMBER, [ 'group_id' => (string) TOP, 'user_id' => (string) MEMBER, 'action' => 'demote', 'role' => 'member' ], null, 'a demotion in the parent' ],
    [ 'DELETE', '/buddypress/v1/groups/' . TOP, [ 'id' => (string) TOP ], null, 'deleting the parent, which holds no records' ],
] as [ $method, $route, $params, $json, $label ] ) {
    $run = run_guard( $method, $route, $params, $json );
    check_same( null, $run['result'], "agent: {$label} passes" );
}

// Adding to the child itself is refused for the child, with no descendant named.
$run = run_guard( 'POST', '/iarf/v1/groups/' . CHILD . '/add-member', [ 'id' => (string) CHILD ], [ 'user_id' => MEMBER ] );
check_same( [ 'route' => '/iarf/v1/groups/' . CHILD . '/add-member', 'method' => 'POST', 'group_id' => CHILD, 'actor_id' => ACTOR ], $run['events'][0]['context'] ?? null, 'agent: a protected group itself is audited without a descendant' );

$db = family_world();
as_origin( IARF_Group_Contacts_Request_Origin::API );
contacts_label( CHILD, 'Confidential', [ 'kept_from_external' => true ] );
foreach ( array_merge( member_cases(), structure_cases() ) as [ $label, $method, $route, $params, $json ] ) {
    $run = run_guard( $method, $route, $params, $json );
    check_same( null, $run['result'], "api: {$label} in the parent of a protected child that does not include inherited members passes" );
}
contacts_configure( CHILD, [ 'include_inherited' => true ] );
contacts_configure( GRANDCHILD, [ 'include_inherited' => true ] );
contacts_label( GRANDCHILD, 'Partner' );
$run = run_guard( 'POST', '/iarf/v1/groups/' . GRANDCHILD . '/add-member', [ 'id' => (string) GRANDCHILD ], [ 'user_id' => MEMBER ] );
check_same( null, $run['result'], 'api: a grandchild that includes inherited members but keeps nothing passes' );

$db = family_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
contacts_label( GRANDCHILD, 'Confidential', [ 'kept_from_external' => true ] );
contacts_configure( GRANDCHILD, [ 'include_inherited' => true ] );
$run = run_guard( 'POST', '/iarf/v1/groups/' . TOP . '/add-member', [ 'id' => (string) TOP ], [ 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: a member added two generations above a protected grandchild that includes inherited members is refused' );
check_same( GRANDCHILD, $run['events'][0]['context']['protected_group_id'] ?? null, 'agent: the audit names the grandchild' );
check_same( 3, IARF_Group_Hierarchy_Service::$child_reads, 'the children of the group, its child and its grandchild are each read once' );
check_same( 2, $run['queries'], 'the parent\'s labels and the descendants\' settings and labels: two queries' );
check( str_contains( $db->statements[ count( $db->statements ) - 1 ], 'IN ( 11,12 )' ), 'the descendants are read as one set' );

// Children are followed the way the hierarchy passes members down, never up.
$run = run_guard( 'POST', '/iarf/v1/groups/' . GRANDCHILD . '/parents', [ 'id' => (string) GRANDCHILD ], [ 'parent_id' => TOP ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: the protected grandchild still refuses a parent request for itself' );
$db = family_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
contacts_label( TOP, 'Confidential', [ 'kept_from_external' => true ] );
contacts_configure( TOP, [ 'include_inherited' => true ] );
$run = run_guard( 'POST', '/iarf/v1/groups/' . CHILD . '/add-member', [ 'id' => (string) CHILD ], [ 'user_id' => MEMBER ] );
check_same( null, $run['result'], 'agent: a member added to a child does not reach its protected parent and passes' );

// A cycle stops at the first repeat; a chain stops after ten generations.
$db = family_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$GLOBALS['fixture_children'] = [ TOP => [ CHILD, TOP ], CHILD => [ GRANDCHILD, TOP ], GRANDCHILD => [ CHILD, TOP ] ];
$run = run_guard( 'POST', '/iarf/v1/groups/' . TOP . '/add-member', [ 'id' => (string) TOP ], [ 'user_id' => MEMBER ] );
check_same( null, $run['result'], 'agent: a cycle in the hierarchy with nothing protected passes' );
check_same( 3, IARF_Group_Hierarchy_Service::$child_reads, 'agent: a cycle reads each group\'s children once and stops' );
contacts_label( GRANDCHILD, 'Confidential', [ 'kept_from_external' => true ] );
contacts_configure( GRANDCHILD, [ 'include_inherited' => true ] );
$run = run_guard( 'POST', '/iarf/v1/groups/' . CHILD . '/add-member', [ 'id' => (string) CHILD ], [ 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: in a cycle, the protected group is still found' );

foreach ( [ 10 => true, 11 => false ] as $generation => $refused ) {
    $db = guard_world();
    as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
    $chain = range( 100, 100 + $generation );
    foreach ( $chain as $index => $group_id ) {
        contacts_group( $group_id );
        if ( isset( $chain[ $index + 1 ] ) ) $GLOBALS['fixture_children'][ $group_id ] = [ $chain[ $index + 1 ] ];
    }
    $last = end( $chain );
    contacts_label( $last, 'Confidential', [ 'kept_from_external' => true ] );
    contacts_configure( $last, [ 'include_inherited' => true ] );
    $run = run_guard( 'POST', '/iarf/v1/groups/100/add-member', [ 'id' => '100' ], [ 'user_id' => MEMBER ] );
    if ( $refused ) {
        check_error( $run['result'], 'contacts_agent_refused', "agent: a protected descendant {$generation} generations down is found" );
    } else {
        check_same( null, $run['result'], "agent: the search stops after ten generations, so generation {$generation} is not reached" );
    }
    check( IARF_Group_Hierarchy_Service::$child_reads <= 10, "agent: at most ten generations are read (generation {$generation})" );
}

$db = family_world();
as_origin( IARF_Group_Contacts_Request_Origin::AGENT );
$db->fail_sql = 'include_inherited';
$run = run_guard( 'POST', '/iarf/v1/groups/' . TOP . '/add-member', [ 'id' => (string) TOP ], [ 'user_id' => MEMBER ] );
check_error( $run['result'], 'contacts_agent_refused', 'agent: a failed read of the descendants refuses rather than opens' );
check_same( 0, $run['events'][0]['context']['protected_group_id'] ?? null, 'agent: a failed read names no descendant' );
$run = run_guard( 'POST', '/iarf/v1/groups/' . TOP . '/add-member', [ 'id' => (string) TOP ], [ 'user_id' => MEMBER ] );
check_same( null, $run['result'], 'agent: a failed read is not kept: the next request reads again and passes' );

IARF_Group_Contacts_Request_Origin::override( null );
finish( 'group_contacts_agent_guard_test' );
