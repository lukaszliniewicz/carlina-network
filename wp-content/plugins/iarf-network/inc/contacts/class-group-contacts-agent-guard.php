<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps agents and API clients away from the group changes that would add a
 * reader of contacts kept from external services: who belongs to the group
 * and in what role, invitations and requests to join it (either makes the
 * person a member at once when the other is pending), its status and its
 * parent. Only in a group that keeps some contacts from external services (a
 * protected group), and through the Network's and BuddyPress's group routes
 * alike. Deleting a group whose directory holds records is refused to them
 * in every group, because it purges the directory at once.
 *
 * Members flow from a group to its children and their children, so every
 * route but deletion also counts a group as protected when a protected
 * descendant includes inherited members.
 *
 * The app is never refused. Routes are matched on the request path before
 * anything is read, so other requests cost one string test. Each target is
 * resolved the way the route's own callback resolves it, from the request's
 * parameters in WordPress's order, so a body value that overrides the path
 * is the value tested.
 */
final class IARF_Group_Contacts_Agent_Guard {
    private const EDITABLE = [ 'POST', 'PUT', 'PATCH' ];

    /** How many generations of children are followed. */
    private const MAX_DEPTH = 10;

    /**
     * Rule name to methods and path pattern. WordPress matches routes
     * anchored and without regard to case, and so does this. BuddyPress
     * registers its updates as EDITABLE, which includes POST.
     */
    private const ROUTES = [
        'add_member'        => [ [ 'POST' ], '#^/iarf/v1/groups/\d+/add-member/?$#i' ],
        'invite'            => [ [ 'POST' ], '#^/iarf/v1/groups/\d+/invites/?$#i' ],
        'promote_member'    => [ [ 'POST' ], '#^/iarf/v1/groups/\d+/members/\d+/promote/?$#i' ],
        'group_settings'    => [ [ 'POST' ], '#^/iarf/v1/groups/\d+/settings/?$#i' ],
        'request_parent'    => [ [ 'POST' ], '#^/iarf/v1/groups/\d+/parents/?$#i' ],
        'approve_parent'    => [ [ 'POST' ], '#^/iarf/v1/groups/\d+/parents/\d+/approve/?$#i' ],
        'accept_invite'     => [ [ 'POST' ], '#^/iarf/v1/groups/invites/\d+/accept/?$#i' ],
        'bp_update_group'   => [ self::EDITABLE, '#^/buddypress/v1/groups/\d+/?$#i' ],
        'bp_delete_group'   => [ [ 'DELETE' ], '#^/buddypress/v1/groups/\d+/?$#i' ],
        'bp_add_member'     => [ [ 'POST' ], '#^/buddypress/v1/groups/\d+/members/?$#i' ],
        'bp_update_member'  => [ self::EDITABLE, '#^/buddypress/v1/groups/\d+/members/\d+/?$#i' ],
        'bp_invite'         => [ [ 'POST' ], '#^/buddypress/v1/groups/invites/?$#i' ],
        'bp_request'        => [ [ 'POST' ], '#^/buddypress/v1/groups/membership-requests/?$#i' ],
        'bp_accept_request' => [ self::EDITABLE, '#^/buddypress/v1/groups/membership-requests/\d+/?$#i' ],
        'bp_accept_invite'  => [ self::EDITABLE, '#^/buddypress/v1/groups/invites/\d+/?$#i' ],
    ];

    /*
     * Groups found protected, or holding records, in this request. Only a
     * finding is kept: a group can become protected part-way through a batch
     * of calls, never the other way round outside the app.
     */

    /** @var array<int,true> */
    private static $protected = [];

    /** @var array<int,true> */
    private static $with_records = [];

    /** @var array<int,int> Group to the protected descendant that reads its members. */
    private static $protected_through = [];

    public static function register_hooks(): void {
        // Core checks the route's permission callback before rest_dispatch_request, and the policy enforcer answers
        // there at priority 10. Answering at 5 means a request the route refuses gets the route's own refusal.
        add_filter( 'rest_dispatch_request', [ __CLASS__, 'before_dispatch' ], 5, 4 );
    }

    /**
     * Runs once core has passed the route's permission callback, and before the policy enforcer.
     *
     * @param mixed $dispatch_result Null, or the result an earlier filter gave.
     * @param mixed $request         The request.
     * @param mixed $route           The route pattern core matched.
     * @param mixed $handler         The route handler core matched.
     * @return mixed The result unchanged, or a refusal.
     */
    public static function before_dispatch( $dispatch_result, $request, $route = '', $handler = null ) {
        if ( null !== $dispatch_result || ! $request instanceof WP_REST_Request ) return $dispatch_result;
        $rule = self::match( (string) $request->get_route(), strtoupper( (string) $request->get_method() ) );
        if ( null === $rule || ! IARF_Group_Contacts_Request_Origin::is_external() ) return $dispatch_result;

        if ( 'bp_delete_group' === $rule ) {
            $group_id = self::buddypress_group_id( $request );
            if ( ! self::holds_records( $group_id ) ) return $dispatch_result;
            return self::refuse( $request, [ 'group_id' => $group_id ], 'contacts_group_delete_app_only', __( 'This group\'s contacts directory holds records, so the group can be deleted in the app only.', 'iarf-network' ) );
        }

        $refusal = self::refusal_for( $rule, $request );
        if ( null === $refusal ) return $dispatch_result;
        return self::refuse( $request, $refusal, 'contacts_agent_refused', __( 'This group keeps some contacts from agents and connected apps, so this change can be made in the app only.', 'iarf-network' ) );
    }

    /** Forget what this request has found, for tests. */
    public static function forget(): void {
        self::$protected = [];
        self::$with_records = [];
        self::$protected_through = [];
    }

    private static function match( string $route, string $method ): ?string {
        // Most requests are not about groups: one substring test settles them.
        if ( false === stripos( $route, '/groups/' ) ) return null;
        foreach ( self::ROUTES as $rule => [ $methods, $pattern ] ) {
            if ( in_array( $method, $methods, true ) && 1 === preg_match( $pattern, $route ) ) return $rule;
        }
        return null;
    }

    /**
     * @return array{group_id:int,protected_group_id?:int}|null The group to
     *         refuse the request for (0 when it cannot be resolved) and, when
     *         the protection is a descendant's, that descendant; or null to
     *         let the request through.
     */
    private static function refusal_for( string $rule, WP_REST_Request $request ): ?array {
        switch ( $rule ) {
            case 'add_member':
            case 'invite':
            case 'request_parent':
            case 'approve_parent':
                // In both parent routes the path's group is the child, which gains the parent's members.
                return self::if_reaches_protected( self::int_param( $request, 'id' ) );
            case 'promote_member':
                return 'member' === self::network_role( $request ) ? null : self::if_reaches_protected( self::int_param( $request, 'id' ) );
            case 'group_settings':
                return self::network_settings_refusal( $request );
            case 'accept_invite':
                // The Network accepts the caller's own invitation to the group in the path.
                return self::if_reaches_protected_or_unresolved( self::int_param( $request, 'id' ) );
            case 'bp_update_group':
                return self::buddypress_group_refusal( $request );
            case 'bp_add_member':
                return self::if_reaches_protected( self::int_param( $request, 'group_id' ) );
            case 'bp_invite':
            case 'bp_request':
                // The group is in the body here, not the path, so it may be
                // missing. A request to join is accepted at once where the
                // person already holds an invitation.
                return self::if_reaches_protected_or_unresolved( self::int_param( $request, 'group_id' ) );
            case 'bp_update_member':
                return self::buddypress_member_raises( $request ) ? self::if_reaches_protected( self::int_param( $request, 'group_id' ) ) : null;
            case 'bp_accept_request':
                return self::if_reaches_protected_or_unresolved( self::buddypress_invitation_group( 'request', self::int_param( $request, 'request_id' ) ) );
            case 'bp_accept_invite':
                return self::if_reaches_protected_or_unresolved( self::buddypress_invitation_group( 'invite', self::int_param( $request, 'invite_id' ) ) );
        }
        return null;
    }

    /**
     * The group itself is protected, or a member it gains would reach a
     * protected descendant that includes inherited members.
     *
     * @return array{group_id:int,protected_group_id?:int}|null
     */
    private static function if_reaches_protected( int $group_id ): ?array {
        if ( self::is_protected( $group_id ) ) return [ 'group_id' => $group_id ];
        $descendant = self::protected_descendant( $group_id );
        return null === $descendant ? null : [ 'group_id' => $group_id, 'protected_group_id' => $descendant ];
    }

    /** @return array{group_id:int,protected_group_id?:int}|null */
    private static function if_reaches_protected_or_unresolved( int $group_id ): ?array {
        return $group_id <= 0 ? [ 'group_id' => 0 ] : self::if_reaches_protected( $group_id );
    }

    /** A parameter as the controllers read it: `(int) $request['key']`. */
    private static function int_param( WP_REST_Request $request, string $key ): int {
        return (int) $request->get_param( $key );
    }

    // --- The Network's group routes ---------------------------------------

    /**
     * The role as the controller reads it: the JSON body's `role`, `admin`
     * when absent. Only `member` demotes; the service promotes on anything
     * else it accepts.
     *
     * @return mixed
     */
    private static function network_role( WP_REST_Request $request ) {
        return self::json_body( $request )['role'] ?? 'admin';
    }

    /**
     * The controller hands the JSON body, and only that, to the service,
     * which takes `status` through sanitize_key() and `parent_group_id` as an
     * integer: 0 detaches every parent, which only removes inherited members;
     * another id requests that parent and changes nothing when it is already
     * an active one.
     *
     * @return array{group_id:int,protected_group_id?:int}|null
     */
    private static function network_settings_refusal( WP_REST_Request $request ): ?array {
        $body = self::json_body( $request );
        $public = array_key_exists( 'status', $body ) && 'public' === self::key( $body['status'] );
        $parent = array_key_exists( 'parent_group_id', $body ) ? (int) $body['parent_group_id'] : 0;
        if ( ! $public && $parent <= 0 ) return null;

        $group_id = self::int_param( $request, 'id' );
        $refusal = self::if_reaches_protected( $group_id );
        if ( null === $refusal ) return null;
        if ( $public && 'public' !== self::current_status( $group_id ) ) return $refusal;
        if ( $parent > 0 ) {
            $current = array_map( 'intval', (array) IARF_Group_Hierarchy_Service::instance()->get_parent_ids( $group_id ) );
            if ( ! in_array( $parent, $current, true ) ) return $refusal;
        }
        return null;
    }

    /**
     * The JSON body as these controllers pass it on. WordPress gives null for
     * a body that is not JSON, which the controllers read as no values.
     *
     * @return array<mixed>
     */
    private static function json_body( WP_REST_Request $request ): array {
        return $request->get_json_params() ?: [];
    }

    // --- BuddyPress's group routes ----------------------------------------

    /** As BP_REST_Groups_Endpoint::get_group_object(): `group_id` when given, otherwise `id`. */
    private static function buddypress_group_id( WP_REST_Request $request ): int {
        $group_id = $request->get_param( 'group_id' );
        return ! empty( $group_id ) ? (int) $group_id : self::int_param( $request, 'id' );
    }

    /**
     * BuddyPress applies `status` and `parent_id` only when they are not empty.
     *
     * @return array{group_id:int,protected_group_id?:int}|null
     */
    private static function buddypress_group_refusal( WP_REST_Request $request ): ?array {
        $status = $request->get_param( 'status' );
        $parent = $request->get_param( 'parent_id' );
        $public = ! empty( $status ) && 'public' === self::key( $status );
        if ( ! $public && empty( $parent ) ) return null;

        $group_id = self::buddypress_group_id( $request );
        $refusal = self::if_reaches_protected( $group_id );
        if ( null === $refusal ) return null;
        if ( $public && 'public' !== self::current_status( $group_id ) ) return $refusal;
        if ( ! empty( $parent ) && (int) $parent !== self::current_parent( $group_id ) ) return $refusal;
        return null;
    }

    /**
     * Whether a membership update unbans or raises a role. BuddyPress calls
     * groups_promote_member() with the given role for `promote`, and for
     * `demote` with any role but `member`; `action` defaults to `promote`
     * and `role` to `member`.
     */
    private static function buddypress_member_raises( WP_REST_Request $request ): bool {
        $action = $request->get_param( 'action' ) ?? 'promote';
        $role = $request->get_param( 'role' ) ?? 'member';
        if ( 'unban' === $action ) return true;
        return in_array( $action, [ 'promote', 'demote' ], true ) && 'member' !== $role;
    }

    /**
     * The group of a membership request or an invitation, found as the
     * BuddyPress endpoint finds it; 0 when it cannot be found.
     *
     * @param string $kind 'request' or 'invite'.
     */
    private static function buddypress_invitation_group( string $kind, int $id ): int {
        if ( $id <= 0 ) return 0;
        $found = [];
        if ( 'request' === $kind && function_exists( 'groups_get_requests' ) ) {
            $found = groups_get_requests( [ 'id' => $id ] );
        } elseif ( 'invite' === $kind && function_exists( 'groups_get_invites' ) ) {
            $found = groups_get_invites( [ 'id' => $id ] );
        }
        $first = is_array( $found ) && $found ? current( $found ) : null;
        return is_object( $first ) && isset( $first->item_id ) ? max( 0, (int) $first->item_id ) : 0;
    }

    // --- Current group state ----------------------------------------------

    private static function current_status( int $group_id ): string {
        if ( ! function_exists( 'groups_get_group' ) ) return '';
        $group = groups_get_group( $group_id );
        return isset( $group->status ) ? (string) $group->status : '';
    }

    private static function current_parent( int $group_id ): int {
        if ( ! function_exists( 'groups_get_group' ) ) return 0;
        $group = groups_get_group( $group_id );
        return isset( $group->parent_id ) ? (int) $group->parent_id : 0;
    }

    /** @param mixed $value */
    private static function key( $value ): string {
        return is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
    }

    // --- Lookups ------------------------------------------------------------

    /**
     * A group with any label kept from external services. A failed read
     * counts as protected: the guard does not open on an error.
     */
    private static function is_protected( int $group_id ): bool {
        global $wpdb;
        if ( $group_id <= 0 ) return false;
        if ( isset( self::$protected[ $group_id ] ) ) return true;
        $found = $wpdb->get_var( $wpdb->prepare(
            'SELECT 1 FROM %i WHERE group_id = %d AND kept_from_external = 1 LIMIT 1',
            IARF_Group_Contacts_Schema::table( 'labels' ),
            $group_id
        ) );
        if ( null === $found && '' === (string) $wpdb->last_error ) return false;
        if ( null !== $found ) self::$protected[ $group_id ] = true;
        return true;
    }

    /**
     * The first protected descendant that includes inherited members, nearest
     * first, or null. Descendants are the hierarchy's active children,
     * followed as the hierarchy passes members down, at most MAX_DEPTH
     * generations and each group once. Both conditions are read for the
     * whole set in one query; a failed read counts as found (0).
     */
    private static function protected_descendant( int $group_id ): ?int {
        global $wpdb;
        if ( $group_id <= 0 ) return null;
        if ( isset( self::$protected_through[ $group_id ] ) ) return self::$protected_through[ $group_id ];
        $descendants = self::descendants( $group_id );
        if ( ! $descendants ) return null;

        $found = $wpdb->get_col( $wpdb->prepare(
            'SELECT s.group_id FROM %i s WHERE s.group_id IN ( ' . implode( ',', array_fill( 0, count( $descendants ), '%d' ) ) . ' ) AND s.include_inherited = 1'
                . ' AND EXISTS ( SELECT 1 FROM %i l WHERE l.group_id = s.group_id AND l.kept_from_external = 1 )',
            array_merge( [ IARF_Group_Contacts_Schema::table( 'settings' ) ], $descendants, [ IARF_Group_Contacts_Schema::table( 'labels' ) ] )
        ) );
        if ( '' !== (string) $wpdb->last_error ) return 0;
        $found = array_map( 'intval', (array) $found );
        foreach ( $descendants as $descendant ) {
            if ( in_array( $descendant, $found, true ) ) return self::$protected_through[ $group_id ] = $descendant;
        }
        return null;
    }

    /** @return int[] The group's descendants, nearest generation first. */
    private static function descendants( int $group_id ): array {
        $hierarchy = IARF_Group_Hierarchy_Service::instance();
        $seen = [ $group_id => true ];
        $generation = [ $group_id ];
        $descendants = [];
        for ( $depth = 0; $depth < self::MAX_DEPTH && $generation; $depth++ ) {
            $next = [];
            foreach ( $generation as $parent_id ) {
                foreach ( (array) $hierarchy->get_child_ids( $parent_id ) as $child_id ) {
                    $child_id = (int) $child_id;
                    if ( $child_id <= 0 || isset( $seen[ $child_id ] ) ) continue;
                    $seen[ $child_id ] = true;
                    $next[] = $child_id;
                }
            }
            $descendants = array_merge( $descendants, $next );
            $generation = $next;
        }
        return $descendants;
    }

    /** A group whose directory holds any record, trashed ones included. A failed read counts as holding. */
    private static function holds_records( int $group_id ): bool {
        global $wpdb;
        if ( $group_id <= 0 ) return false;
        if ( isset( self::$with_records[ $group_id ] ) ) return true;
        $found = $wpdb->get_var( $wpdb->prepare(
            'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1',
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            $group_id
        ) );
        if ( null === $found && '' === (string) $wpdb->last_error ) return false;
        if ( null !== $found ) self::$with_records[ $group_id ] = true;
        return true;
    }

    /** @param array{group_id:int,protected_group_id?:int} $refusal */
    private static function refuse( WP_REST_Request $request, array $refusal, string $code, string $message ): WP_Error {
        $context = [
            'route'    => (string) $request->get_route(),
            'method'   => strtoupper( (string) $request->get_method() ),
            'group_id' => $refusal['group_id'],
            'actor_id' => get_current_user_id(),
        ];
        if ( isset( $refusal['protected_group_id'] ) ) $context['protected_group_id'] = $refusal['protected_group_id'];
        iarf_security_audit_event( 'contacts_agent_refused', $context );
        return new WP_Error( $code, $message, [ 'status' => 403 ] );
    }
}
