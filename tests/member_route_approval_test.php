<?php

// Runs the real member query service over stand-ins for WordPress and BuddyPress. An account that is not approved is
// hidden from BuddyPress's member routes and WordPress's user routes, whether asked for in a list by name or by ID,
// from everyone except the account itself and administrators. The Network's internal dispatches keep what they ask for.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['route_hooks'] = [];
$GLOBALS['route_viewer'] = 0;
$GLOBALS['route_viewer_manages_options'] = false;
$GLOBALS['route_can_view_members'] = true;
$GLOBALS['route_unapproved_ids'] = [ 4, 5 ];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $callback, $priority, $accepted_args ); }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['route_hooks'][ $hook ] = $callback;
}
function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}
function get_current_user_id() {
    return (int) $GLOBALS['route_viewer'];
}
function current_user_can( $capability ) {
    return 'manage_options' === $capability && ! empty( $GLOBALS['route_viewer_manages_options'] );
}
function iarf_user_is_site_administrator( $user_id ) {
    return in_array( (int) $user_id, [ 9 ], true );
}
function iarf_user_is_approved( $user_id ) {
    return in_array( (int) $user_id, [ 2, 3, 9 ], true );
}
function iarf_unapproved_user_ids() {
    return $GLOBALS['route_unapproved_ids'];
}
function iarf_rest_is_client_request( $request ) {
    return is_object( $request ) && method_exists( $request, 'is_client' ) && $request->is_client();
}
function bp_current_user_can( $capability, $args = [] ) {
    return 'bp_view' === $capability && ! empty( $GLOBALS['route_can_view_members'] );
}
// Each catalogue marks its own texts, so a message shows whose wording it is.
function get_translations_for_domain( $domain ) {
	return new class( $domain ) {
		public function __construct( private string $domain ) {}
		public function translate( $text ) { return "{$this->domain}: {$text}"; }
	};
}
function __( $text, $domain = 'default' ) {
    return $text;
}

final class WP_Error {
    public function __construct( public string $code, public string $message, public array $data = [] ) {}
}

final class Member_Route_Request {
    public function __construct( private array $params, private bool $client = true, private string $route = '/buddypress/v1/members' ) {}
    public function get_param( $name ) {
        return $this->params[ $name ] ?? null;
    }
    public function get_route(): string {
        return $this->route;
    }
    public function get_method(): string {
        return 'GET';
    }
    public function is_client(): bool {
        return $this->client;
    }
}

function route_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';

$service = IARF_Member_Query_Privacy_Service::instance();
$item_permission = $GLOBALS['route_hooks']['bp_rest_members_get_item_permissions_check'] ?? null;
route_assert( is_callable( $item_permission ), 'the single member permission check is not registered' );

// Lists asked for by name: an approved member gets only the approved accounts, and nothing when none remain.
$GLOBALS['route_viewer'] = 2;
$named = $service->filter_member_query_args( [ 'user_ids' => [ 2, 4, 3, 5 ] ], new Member_Route_Request( [] ) );
route_assert( $named['user_ids'] === [ 2, 3 ], 'an unapproved account was returned when asked for by name' );

$none = $service->filter_member_query_args( [ 'user_ids' => [ 4, 5 ] ], new Member_Route_Request( [] ) );
route_assert( $none['user_ids'] === [ 0 ], 'a list of hidden accounts alone did not match nobody' );

$GLOBALS['route_unapproved_ids'] = false;
$unreadable = $service->filter_member_query_args( [ 'user_ids' => [ 2, 3 ] ], new Member_Route_Request( [] ) );
route_assert( $unreadable['user_ids'] === [ 0 ], 'a list asked for by name was returned while the approval list could not be read' );
$GLOBALS['route_unapproved_ids'] = [ 4, 5 ];

$GLOBALS['route_viewer'] = 9;
$administrator = $service->filter_member_query_args( [ 'user_ids' => [ 4, 5 ] ], new Member_Route_Request( [] ) );
route_assert( $administrator['user_ids'] === [ 4, 5 ], 'an administrator lost an account asked for by name' );

$GLOBALS['route_viewer'] = 4;
$own = $service->filter_member_query_args( [ 'user_ids' => [ 4, 2, 5 ] ], new Member_Route_Request( [] ) );
route_assert( $own['user_ids'] === [ 4, 2 ], 'a member was hidden from their own account' );

$GLOBALS['route_viewer'] = 2;
$internal = $service->filter_member_query_args( [ 'user_ids' => [ 4 ] ], new Member_Route_Request( [], false ) );
route_assert( $internal['user_ids'] === [ 4 ], 'an internal dispatch lost an account it asked for' );

$listed = $service->filter_member_query_args( [ 'exclude' => [ 11 ] ], new Member_Route_Request( [] ) );
route_assert( $listed['exclude'] === [ 11, 4, 5 ], 'an ordinary list no longer excludes hidden accounts' );

// A single member: an approved account is shown, a hidden one gets the refusal for a member who does not exist.
$approved = $item_permission( true, new Member_Route_Request( [ 'id' => 3 ] ) );
route_assert( true === $approved, 'an approved member was refused' );

$hidden = $item_permission( true, new Member_Route_Request( [ 'id' => 4 ] ) );
route_assert(
    $hidden instanceof WP_Error && 'bp_rest_member_invalid_id' === $hidden->code && 404 === $hidden->data['status'],
    'a hidden account did not get the refusal for a missing member'
);
route_assert( 'buddypress: Invalid member ID.' === $hidden->message, 'a hidden account is told apart by the wording of its refusal' );

$edit_refusal = $item_permission(
    new WP_Error( 'bp_rest_authorization_required', 'Refused.', [ 'status' => 403 ] ),
    new Member_Route_Request( [ 'id' => 4 ] )
);
route_assert(
    $edit_refusal instanceof WP_Error && 'bp_rest_member_invalid_id' === $edit_refusal->code,
    'a hidden account refused for the edit context was told apart from a missing member'
);

$approved_refusal = new WP_Error( 'bp_rest_authorization_required', 'Refused.', [ 'status' => 403 ] );
route_assert(
    $item_permission( $approved_refusal, new Member_Route_Request( [ 'id' => 3 ] ) ) === $approved_refusal,
    'an approved member refused for the edit context was changed'
);

route_assert(
    true === $item_permission( true, new Member_Route_Request( [ 'id' => 4 ], false ) ),
    'an internal dispatch was refused a hidden account'
);

$GLOBALS['route_can_view_members'] = false;
$no_member_access = new WP_Error( 'bp_rest_authorization_required', 'Refused.', [ 'status' => 403 ] );
route_assert(
    $item_permission( $no_member_access, new Member_Route_Request( [ 'id' => 4 ] ) ) === $no_member_access,
    'a viewer without member access got a different refusal for a hidden account'
);
$GLOBALS['route_can_view_members'] = true;

$GLOBALS['route_viewer'] = 4;
route_assert( true === $item_permission( true, new Member_Route_Request( [ 'id' => 4 ] ) ), 'a member could not see their own account' );

$GLOBALS['route_viewer'] = 9;
route_assert( true === $item_permission( true, new Member_Route_Request( [ 'id' => 4 ] ) ), 'an administrator could not see a hidden account' );

// WordPress's own user routes answer an unapproved account as they answer an unknown one, and leave it out of the list.
$user_item = $GLOBALS['route_hooks']['rest_pre_dispatch'] ?? null;
route_assert( is_callable( $user_item ), 'the WordPress user route check is not registered' );
$GLOBALS['route_viewer'] = 2;
$user_refusal = $user_item( null, null, new Member_Route_Request( [], true, '/wp/v2/users/4' ) );
route_assert(
    $user_refusal instanceof WP_Error && 'rest_user_invalid_id' === $user_refusal->code && 404 === $user_refusal->data['status'],
    'an unapproved WordPress user did not get the refusal for an unknown user'
);
route_assert( null === $user_item( null, null, new Member_Route_Request( [], true, '/wp/v2/users/3' ) ), 'an approved WordPress user was refused' );
route_assert( null === $user_item( null, null, new Member_Route_Request( [], false, '/wp/v2/users/4' ) ), 'an internal WordPress user read was refused' );
route_assert( null === $user_item( null, null, new Member_Route_Request( [], true, '/wp/v2/users/me' ) ), 'the current user route was refused' );

$user_list = $GLOBALS['route_hooks']['rest_user_query'] ?? null;
route_assert( is_callable( $user_list ), 'the WordPress user list is not filtered' );
$listed_users = $user_list( [ 'exclude' => [ 11 ] ], new Member_Route_Request( [], true, '/wp/v2/users' ) );
route_assert( $listed_users['exclude'] === [ 11, 4, 5 ], 'the WordPress user list still includes unapproved accounts' );
$internal_users = $user_list( [ 'exclude' => [ 11 ] ], new Member_Route_Request( [], false, '/wp/v2/users' ) );
route_assert( $internal_users === [ 'exclude' => [ 11 ] ], 'an internal WordPress user list was changed' );
$GLOBALS['route_unapproved_ids'] = false;
$unreadable_users = $user_list( [], new Member_Route_Request( [], true, '/wp/v2/users' ) );
route_assert( $unreadable_users['include'] === [ 0 ], 'the WordPress user list was returned while the approval list could not be read' );
$GLOBALS['route_unapproved_ids'] = [ 4, 5 ];
$GLOBALS['route_viewer'] = 9;
route_assert( null === $user_item( null, null, new Member_Route_Request( [], true, '/wp/v2/users/4' ) ), 'an administrator could not read a WordPress user' );

// A group's member list leaves out accounts that are not approved, in the query itself, so its total and paging stay right.
// The arguments follow BuddyPress's group member endpoint, which passes its own defaults on to the filter.
$group_args = static fn( array $extra = [] ): array => array_merge( [
    'group_id' => 5,
    'group_role' => [ 'member' ],
    'type' => 'last_joined',
    'per_page' => 20,
    'page' => 1,
    'search_terms' => false,
    'exclude' => false,
    'exclude_admins_mods' => false,
    'exclude_banned' => false,
], $extra );
$group_request = static fn( bool $client = true ) => new Member_Route_Request( [], $client, '/buddypress/v1/groups/5/members' );
$group_filter = $GLOBALS['route_hooks']['bp_rest_group_members_get_items_query_args'] ?? null;
route_assert( is_callable( $group_filter ), 'the group member list is not filtered' );

$GLOBALS['route_viewer'] = 2;
$group_list = $group_filter( $group_args(), $group_request() );
route_assert( $group_list['exclude'] === [ 4, 5 ], 'a group member list still includes accounts that are not approved' );
route_assert( 5 === $group_list['group_id'] && 20 === $group_list['per_page'] && 1 === $group_list['page'], 'the group member query lost its group or its paging' );

$group_with_exclude = $group_filter( $group_args( [ 'exclude' => [ 11 ] ] ), $group_request() );
route_assert( $group_with_exclude['exclude'] === [ 11, 4, 5 ], 'a group member list dropped the exclusions it was asked for' );

$GLOBALS['route_viewer'] = 4;
$own_group = $group_filter( $group_args(), $group_request() );
route_assert( $own_group['exclude'] === [ 5 ], 'a member was hidden from their own membership of a group' );

$GLOBALS['route_viewer'] = 9;
route_assert( $group_filter( $group_args(), $group_request() ) === $group_args(), 'an administrator lost members of a group' );

$GLOBALS['route_viewer'] = 2;
route_assert( $group_filter( $group_args(), $group_request( false ) ) === $group_args(), 'an internal dispatch lost members of a group' );

$GLOBALS['route_unapproved_ids'] = false;
$unreadable_group = $group_filter( $group_args(), $group_request() );
route_assert( 0 === $unreadable_group['group_id'], 'a group member list was returned while the approval list could not be read' );
$GLOBALS['route_unapproved_ids'] = [ 4, 5 ];

echo "Member account approval routes test passed.\n";
