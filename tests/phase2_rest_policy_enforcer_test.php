<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
final class WP_REST_Response {
    private array $headers = [];

    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
    public function set_status( $status ): void { $this->status = (int) $status; }
    public function header( $name, $value ): void { $this->headers[(string) $name] = (string) $value; }
    public function get_headers(): array { return $this->headers; }
}
final class Phase2_REST_Request {
    public function __construct(
        private string $method,
        private string $route,
        private array $params = [],
        private array $headers = []
    ) {}

    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_param( $name ) { return $this->params[(string) $name] ?? null; }
    public function get_json_params(): array { return $this->params; }
    public function get_header( $name ): string {
        foreach ( $this->headers as $header_name => $value ) {
            if ( strcasecmp( (string) $header_name, (string) $name ) === 0 ) return (string) $value;
        }
        return '';
    }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function sanitize_text_field( $value ): string {
    $value = strip_tags( (string) $value );
    $value = preg_replace( '/[\r\n\t ]+/', ' ', $value );
    return is_string( $value ) ? $value : '';
}
function apply_filters( $hook, $value, ...$args ) {
    return 'iarf_trusted_proxies' === $hook && isset( $GLOBALS['phase2_trusted_proxies'] ) ? $GLOBALS['phase2_trusted_proxies'] : $value;
}
function iarf_rate_limit_identity( $bucket, $identity, $limit, $window_seconds ) {
    $key = (string) $bucket . '|' . (string) $identity;
    $GLOBALS['phase2_rate_counts'][$key] = (int) ( $GLOBALS['phase2_rate_counts'][$key] ?? 0 ) + 1;
    if ( $GLOBALS['phase2_rate_counts'][$key] > (int) $limit ) {
        return new WP_Error(
            'rate_limited',
            'Too many requests.',
            [ 'status' => 429, 'retry_after' => (int) $window_seconds ]
        );
    }
    return false;
}
function iarf_security_audit_event( $event, $context = [] ): void { $GLOBALS['phase2_audit'][] = [ 'event' => $event ] + $context; }
function get_current_user_id(): int { return (int) ( $GLOBALS['phase2_policy_state']['user_id'] ?? 0 ); }
function add_filter( ...$args ): void { $GLOBALS['phase2_filters'][] = $args; }
function remove_filter( $hook, $callback, $priority = 10 ): bool {
    $GLOBALS['phase2_removed'][] = [ $hook, $callback, $priority ];
    return ! empty( $GLOBALS['phase2_core_fields_registered'] );
}
function rest_filter_response_fields( $response, $server, $request ) {
    $GLOBALS['phase2_core_fields_calls'][] = $response;
    return $response;
}
function add_action( ...$args ): void { $GLOBALS['phase2_actions'][] = $args; }
function iarf_verify_meeting_ics_token( $token, $group_id, $meeting_id ): bool {
    return $token === 'meeting-ics-token' && (int) $group_id === 30 && (int) $meeting_id === 101;
}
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
require_once $root . '/wp-content/plugins/iarf-network/inc/security/client-address.php';
function phase2_enforcer_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['phase2_enforcer_passes'] = $passes;
}
$state = [
    'user_id' => 0,
    'accounts' => [
        7 => 'approved',
        8 => 'pending',
        9 => 'approved',
        10 => 'approved',
        11 => 'approved',
        12 => 'approved',
        13 => 'approved',
        14 => 'approved',
        15 => 'approved',
        16 => 'approved',
        17 => 'approved',
        18 => 'approved',
    ],
    'capabilities' => [
        10 => [ 'manage_options' ],
    ],
    'members' => [
        'public.member' => [ 'id' => 7, 'state' => 'approved' ],
        'pending.member' => [ 'id' => 8, 'state' => 'pending' ],
    ],
    'groups' => [
        30 => [
            'exists' => true,
            'visibility' => 'private',
            'members' => [ 7, 11 ],
            'admins' => [ 9 ],
            'invited' => [ 12 ],
        ],
        31 => [
            'exists' => true,
            'visibility' => 'private',
            'members' => [],
            'admins' => [],
            'invited' => [],
        ],
    ],
    'meetings' => [
        101 => [
            'exists' => true,
            'group_id' => 30,
            'scheduling_poll_id' => 201,
            'participants' => [ 13 => 'invited', 14 => 'accepted', 15 => 'active', 16 => 'declined', 18 => 'removed' ],
        ],
        102 => [
            'exists' => true,
            'group_id' => 30,
            'scheduling_poll_id' => 205,
            'participants' => [],
        ],
        103 => [
            'exists' => true,
            'group_id' => 31,
            'participants' => [ 13 => 'active' ],
        ],
    ],
    'polls' => [
        201 => [
            'exists' => true,
            'owner_id' => 9,
            'group_id' => 30,
            'visibility' => 'relationship',
            'meeting_id' => 101,
            'linked_meeting_id' => 101,
        ],
        202 => [
            'exists' => true,
            'owner_id' => 9,
            'group_id' => 30,
            'visibility' => 'relationship',
            'meeting_id' => 0,
            'linked_meeting_id' => 0,
        ],
        203 => [
            'exists' => true,
            'owner_id' => 9,
            'group_id' => 30,
            'visibility' => 'relationship',
            'meeting_id' => 999,
            'linked_meeting_id' => 999,
        ],
        204 => [
            'exists' => true,
            'owner_id' => 9,
            'group_id' => 30,
            'visibility' => 'relationship',
            'meeting_id' => 101,
            'linked_meeting_id' => 101,
        ],
        205 => [
            'exists' => true,
            'owner_id' => 9,
            'group_id' => 30,
            'visibility' => 'relationship',
            // The meeting points to this poll, but the poll does not point
            // back. This one-way state is never a participant grant.
            'meeting_id' => 0,
            'linked_meeting_id' => 0,
        ],
    ],
    'activities' => [
        41 => [ 'exists' => true, 'owner_id' => 7, 'group_id' => 30, 'visibility' => 'private' ],
    ],
    'threads' => [
        55 => [ 'exists' => true, 'participants' => [ 7, 9 ] ],
    ],
    'messages' => [
        91 => [ 'thread_id' => 55, 'owner_id' => 7 ],
    ],
    'work_entries' => [
        501 => [ 'exists' => true, 'owner_id' => 7 ],
    ],
    'courses_by_slug' => [
        'public-course' => [
            'id' => 70,
            'exists' => true,
            'visibility' => 'public',
            'instructor' => false,
            'student' => false,
        ],
        'private-course' => [
            'id' => 71,
            'exists' => true,
            'visibility' => 'relationship',
            'overview_visibility' => 'public',
            'content_visibility' => 'relationship',
            'instructor' => false,
            'student' => true,
        ],
        'draft-course' => [
            'id' => 73,
            'exists' => true,
            'visibility' => 'relationship',
            'overview_visibility' => 'relationship',
            'content_visibility' => 'relationship',
            'instructor' => false,
            'student' => false,
        ],
    ],
    'courses' => [
        71 => [
            'id' => 71,
            'exists' => true,
            'visibility' => 'relationship',
            'overview_visibility' => 'public',
            'content_visibility' => 'relationship',
            'instructor' => false,
            'student' => false,
            'enrollable' => true,
        ],
        72 => [
            'id' => 72,
            'exists' => true,
            'visibility' => 'relationship',
            'instructor' => false,
            'student' => false,
            'enrollable' => true,
        ],
    ],
];
$adapter = [
    'current_user_id' => static fn() => (int) $GLOBALS['phase2_policy_state']['user_id'],
    'account_state' => static fn( int $user_id ) => $GLOBALS['phase2_policy_state']['accounts'][$user_id] ?? 'anonymous',
    'capabilities' => static fn( int $user_id ) => $GLOBALS['phase2_policy_state']['capabilities'][$user_id] ?? [],
    'member_by_slug' => static fn( string $slug ) => $GLOBALS['phase2_policy_state']['members'][$slug] ?? null,
    'group' => static fn( int $id ) => $GLOBALS['phase2_policy_state']['groups'][$id] ?? null,
    'meeting' => static function( int $id, int $user_id ): ?array {
        $meeting = $GLOBALS['phase2_policy_state']['meetings'][$id] ?? null;
        if ( ! is_array( $meeting ) ) return null;
        $meeting['participant_status'] = (string) ( $meeting['participants'][$user_id] ?? '' );
        return $meeting;
    },
    'poll' => static function( int $id, int $user_id ): ?array {
        $poll = $GLOBALS['phase2_policy_state']['polls'][$id] ?? null;
        if ( ! is_array( $poll ) ) return null;
        $meeting_id = (int) ( $poll['meeting_id'] ?? 0 );
        $meeting = $GLOBALS['phase2_policy_state']['meetings'][$meeting_id] ?? null;
        $poll['linked_meeting_id'] = $meeting_id;
        $poll['linked_meeting_valid'] = is_array( $meeting )
            && $meeting_id > 0
            && (int) ( $meeting['group_id'] ?? 0 ) === (int) ( $poll['group_id'] ?? 0 );
        $poll['linked_meeting_bidirectional'] = ! empty( $poll['linked_meeting_valid'] )
            && (int) ( $meeting['scheduling_poll_id'] ?? 0 ) === $id;
        $poll['linked_meeting_participant'] = ! empty( $poll['linked_meeting_bidirectional'] )
            && is_array( $meeting )
            && in_array( (string) ( $meeting['participants'][$user_id] ?? '' ), [ 'invited', 'accepted', 'active' ], true );
        return $poll;
    },
    'activity' => static fn( int $id ) => $GLOBALS['phase2_policy_state']['activities'][$id] ?? null,
    'thread' => static fn( int $id ) => $GLOBALS['phase2_policy_state']['threads'][$id] ?? null,
    'message' => static fn( int $id ) => $GLOBALS['phase2_policy_state']['messages'][$id] ?? null,
    'work_entry' => static fn( int $id ) => $GLOBALS['phase2_policy_state']['work_entries'][$id] ?? null,
    'course' => static fn( int $id ) => $GLOBALS['phase2_policy_state']['courses'][$id] ?? null,
    'course_by_slug' => static fn( string $slug ) => $GLOBALS['phase2_policy_state']['courses_by_slug'][$slug] ?? null,
    'group_topic_access' => static fn( int $group_id, int $user_id, $request ) =>
        $group_id === 30
        && $user_id === 13
        && $request->get_param( 'topic' ) === 'Guest topic'
            ? 'topic_guest'
            : 'none',
];
$GLOBALS['phase2_policy_state'] =& $state;
$GLOBALS['phase2_rate_counts'] = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.14';
$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);
$repository = new IARF_Policy_Repository( $adapter );
$projection_registry = new IARF_Projection_Registry();
$enforcer = new IARF_REST_Policy_Enforcer(
    $inventory,
    $repository,
    new IARF_Policy_Kernel(),
    $projection_registry
);
$create_entry = $inventory->find( 'POST', '/iarf/v1/activity' );
foreach ( [ 'legacy' => [ 'component' => 'groups', 'item_id' => 30 ], 'canonical' => [ 'group_id' => 30 ] ] as $shape => $destination ) {
    foreach ( [ 'activity_update', 'activity_share', 'poll' ] as $type ) {
        $request = new Phase2_REST_Request( 'POST', '/iarf/v1/activity', $destination + [ 'type' => $type, 'secondary_item_id' => 41 ] );
        foreach ( [ 7, 9, 10 ] as $user_id ) {
            $state['user_id'] = $user_id;
            [ , $resource ] = $repository->resolve( $request, $create_entry );
            phase2_enforcer_assert( $resource->type() === 'group' && $resource->id() === 30, "{$shape} {$type} resolves its destination group" );
            phase2_enforcer_assert( $enforcer->authorize( null, $request, $request->get_route(), [] ) === null, "{$shape} {$type} permits a member or administrator" );
        }
        foreach ( [ 0, 8, 13 ] as $user_id ) {
            $state['user_id'] = $user_id;
            phase2_enforcer_assert( is_wp_error( $enforcer->authorize( null, $request, $request->get_route(), [] ) ), "{$shape} {$type} denies anonymous, pending and unrelated actors" );
        }
    }
}
$state['user_id'] = 7;
$state['activities'][31] = [ 'exists' => true, 'owner_id' => 7, 'group_id' => 30, 'visibility' => 'private' ];
$collision = new Phase2_REST_Request( 'POST', '/iarf/v1/activity', [ 'component' => 'groups', 'item_id' => 31, 'type' => 'activity_update' ] );
[ , $resource ] = $repository->resolve( $collision, $create_entry );
phase2_enforcer_assert( $resource->type() === 'group' && $resource->id() === 31, 'a matching activity ID cannot replace the target group' );
phase2_enforcer_assert( is_wp_error( $enforcer->authorize( null, $collision, $collision->get_route(), [] ) ), 'membership in the colliding activity group grants no target-group access' );
unset( $state['activities'][31] );
foreach ( [ [ 'component' => 'groups', 'item_id' => 99999 ], [ 'group_id' => 99999 ] ] as $destination ) {
    $state['user_id'] = 10;
    $missing = new Phase2_REST_Request( 'POST', '/iarf/v1/activity', $destination );
    $denied = $enforcer->authorize( null, $missing, $missing->get_route(), [] );
    phase2_enforcer_assert( is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found', 'missing group destinations remain unavailable to administrators' );
}
$state['user_id'] = 7;
$reply = new Phase2_REST_Request( 'POST', '/iarf/v1/activity', [ 'component' => 'groups', 'type' => 'activity_comment', 'primary_item_id' => 41, 'secondary_item_id' => 41 ] );
[ , $resource ] = $repository->resolve( $reply, $create_entry );
phase2_enforcer_assert( $resource->type() === 'activity' && $resource->id() === 41, 'group replies continue resolving their root activity' );
phase2_enforcer_assert( $enforcer->authorize( null, $reply, $reply->get_route(), [] ) === null, 'group members can still reply' );
$sitewide = new Phase2_REST_Request( 'POST', '/iarf/v1/activity', [ 'component' => 'activity', 'type' => 'activity_update' ] );
[ , $resource ] = $repository->resolve( $sitewide, $create_entry );
phase2_enforcer_assert( $resource->type() === 'activity_collection', 'sitewide creation remains a collection operation' );
phase2_enforcer_assert( $enforcer->authorize( null, $sitewide, $sitewide->get_route(), [] ) === null, 'approved members can still post sitewide' );
foreach ( [ 13 => 'invited', 14 => 'accepted', 15 => 'active' ] as $user_id => $status ) {
    $state['user_id'] = $user_id;
    $request = new Phase2_REST_Request(
        'GET',
        '/iarf/v1/groups/30/meetings/101',
        [ 'id' => 30, 'meeting_id' => 101 ]
    );
    [ $actor, $resource ] = $repository->resolve( $request, $inventory->find( 'GET', $request->get_route() ) );
    phase2_enforcer_assert(
        $resource->type() === 'meeting'
            && $resource->bool_attribute( 'meeting_participant' )
            && empty( $actor->group_relationship( 30 )['member'] ),
        "{$status} participant is resolved as an exact meeting fact, not group membership"
    );
    phase2_enforcer_assert(
        $enforcer->authorize( null, $request, $request->get_route(), [] ) === null,
        "{$status} participant can read the exact meeting"
    );
}
$state['user_id'] = 13;
$wrong_meeting = new Phase2_REST_Request( 'GET', '/iarf/v1/groups/30/meetings/102', [ 'id' => 30, 'meeting_id' => 102 ] );
$wrong_group = new Phase2_REST_Request( 'GET', '/iarf/v1/groups/30/meetings/103', [ 'id' => 30, 'meeting_id' => 103 ] );
foreach ( [ 'wrong meeting' => $wrong_meeting, 'route group mismatch' => $wrong_group ] as $label => $request ) {
    $denied = $enforcer->authorize( null, $request, $request->get_route(), [] );
    phase2_enforcer_assert(
        is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
        "meeting participant cannot use {$label}"
    );
}
foreach ( [
    'group meeting index' => new Phase2_REST_Request( 'GET', '/iarf/v1/groups/30/meetings', [ 'id' => 30 ] ),
    'meeting deletion' => new Phase2_REST_Request( 'DELETE', '/iarf/v1/groups/30/meetings/101', [ 'id' => 30, 'meeting_id' => 101 ] ),
] as $label => $request ) {
    $denied = $enforcer->authorize( null, $request, $request->get_route(), [] );
    phase2_enforcer_assert(
        is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
        "meeting participant receives no {$label} capability"
    );
}
foreach ( [ 16 => 'declined', 17 => 'unrelated', 18 => 'removed' ] as $user_id => $status ) {
    $state['user_id'] = $user_id;
    $request = new Phase2_REST_Request( 'GET', '/iarf/v1/groups/30/meetings/101', [ 'id' => 30, 'meeting_id' => 101 ] );
    $denied = $enforcer->authorize( null, $request, $request->get_route(), [] );
    phase2_enforcer_assert(
        is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
        "{$status} participant cannot read the meeting"
    );
}
phase2_enforcer_assert( $inventory->find( 'HEAD', '/iarf/v1/groups/30/meetings' ) === $inventory->find( 'GET', '/iarf/v1/groups/30/meetings' ), 'HEAD resolves to the GET entry of a route that lists no HEAD' );
phase2_enforcer_assert( null === $inventory->find( 'HEAD', '/iarf/v1/activity' ), 'HEAD never takes the entry of another method' );
$get_index  = new Phase2_REST_Request( 'GET', '/iarf/v1/groups/30/meetings', [ 'id' => 30 ] );
$head_index = new Phase2_REST_Request( 'HEAD', '/iarf/v1/groups/30/meetings', [ 'id' => 30 ] );
$outcome = static fn( $result ): string => is_wp_error( $result ) ? $result->get_error_code() : 'allowed';
$allowed_by_get = 0;
foreach ( [ 0, 7, 9, 10, 16, 17, 18 ] as $user_id ) {
    $state['user_id'] = $user_id;
    $get_outcome = $outcome( $enforcer->authorize( null, $get_index, $get_index->get_route(), [] ) );
    $allowed_by_get += 'allowed' === $get_outcome ? 1 : 0;
    phase2_enforcer_assert( $outcome( $enforcer->authorize( null, $head_index, $head_index->get_route(), [] ) ) === $get_outcome, "HEAD gets the same answer as GET for user {$user_id}" );
}
phase2_enforcer_assert( $allowed_by_get > 0, 'the HEAD comparison includes an actor whom GET allows' );
$state['user_id'] = 13;
$linked_poll_read = new Phase2_REST_Request( 'GET', '/iarf-polls/v1/polls/201', [ 'id' => 201 ] );
$linked_poll_response = new Phase2_REST_Request( 'POST', '/iarf-polls/v1/polls/201/responses', [ 'id' => 201 ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $linked_poll_read, $linked_poll_read->get_route(), [] ) === null
        && $enforcer->authorize( null, $linked_poll_response, $linked_poll_response->get_route(), [] ) === null,
    'exact linked-meeting participant can read and submit their own scheduling response'
);
foreach ( [
    'PATCH' => '/iarf-polls/v1/polls/201',
    'DELETE' => '/iarf-polls/v1/polls/201',
    'POST' => '/iarf-polls/v1/polls/201/call-date',
] as $method => $route ) {
    $request = new Phase2_REST_Request( $method, $route, [ 'id' => 201 ] );
    $denied = $enforcer->authorize( null, $request, $request->get_route(), [] );
    phase2_enforcer_assert(
        is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
        "linked-meeting participant cannot mutate poll through {$method} {$route}"
    );
}
$reschedule_request = new Phase2_REST_Request( 'POST', '/iarf-polls/v1/polls/201/reschedule', [ 'id' => 201 ] );
$reschedule_denied = $enforcer->authorize( null, $reschedule_request, $reschedule_request->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $reschedule_denied ) && $reschedule_denied->get_error_code() === 'rest_not_found',
    'linked-meeting participant cannot reopen or replace a manager-owned scheduling poll'
);
foreach ( [ 202 => 'standalone', 203 => 'orphan', 204 => 'stale', 205 => 'one-way' ] as $poll_id => $label ) {
    $request = new Phase2_REST_Request( 'GET', '/iarf-polls/v1/polls/' . $poll_id, [ 'id' => $poll_id ] );
    $denied = $enforcer->authorize( null, $request, $request->get_route(), [] );
    phase2_enforcer_assert(
        is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
        "meeting participant gets no {$label} poll access"
    );
}
$state['user_id'] = 0;
$ics_request = new Phase2_REST_Request(
    'GET',
    '/iarf/v1/groups/30/meetings/101/ics',
    [ 'id' => 30, 'meeting_id' => 101, 'token' => 'meeting-ics-token' ]
);
phase2_enforcer_assert(
    $enforcer->authorize( null, $ics_request, $ics_request->get_route(), [] ) === null,
    'a valid exact-meeting ICS token remains a narrowly scoped delivery capability'
);
$unknown = new Phase2_REST_Request( 'POST', '/iarf/v1/not-in-inventory' );
$denied = $enforcer->authorize( null, $unknown, $unknown->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_forbidden',
    'a new managed route fails closed until it is inventoried'
);
$unmanaged = new Phase2_REST_Request( 'GET', '/wp/v2/posts' );
phase2_enforcer_assert(
    $enforcer->authorize( null, $unmanaged, $unmanaged->get_route(), [] ) === null,
    'unrelated WordPress routes remain untouched'
);
$profile_option_one = (object) [ 'id' => 1, 'name' => 'First choice' ];
$profile_option_two = (object) [ 'id' => 2, 'name' => 'Second choice' ];
$expected_profile_catalogue = [
    'catalogue_revision' => 'revision-7',
    'native_signature' => 'signature-7',
];
$profile_source = [
    'id' => 7,
    'name' => 'Public Member',
    'slug' => 'public.member',
    'profile_catalogue_available' => true,
    'profile_semantics_managed' => true,
    'profile_catalogue' => array_merge(
        $expected_profile_catalogue,
        [ 'unapproved_extra' => 'must not be restored' ]
    ),
    'email' => 'private@example.test',
    'account_email' => 'private@example.test',
    'profile_email' => 'visible-profile@example.test',
    'unapproved_root_secret' => 'must not be restored',
    'xprofile_groups' => [
        [
            'id' => 3,
            'name' => 'Bio',
            'fields' => [
                0 => [
                    'id' => 3,
                    'name' => 'Bio',
                    'value' => 'Public',
                    'raw_value' => 'Private raw',
                    'options' => [ $profile_option_two, $profile_option_one ],
                    'visibility' => 'adminsonly',
                    'visibility_level' => 'adminsonly',
                    'can_edit' => true,
                ],
                1 => [ 'id' => 4, 'name' => 'Zero', 'value' => '0', 'raw_value' => 0, 'options' => [] ],
                2 => [ 'id' => 5, 'name' => 'Empty', 'value' => '', 'raw_value' => '', 'options' => [ $profile_option_one, $profile_option_two ] ],
            ],
        ],
    ],
];
$profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
$anonymous_profile = $enforcer->authorize( null, $profile, $profile->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $anonymous_profile )
        && $anonymous_profile->get_error_code() === 'rest_not_logged_in'
        && ( $anonymous_profile->get_error_data()['status'] ?? 0 ) === 401,
    'anonymous profile reads are refused'
);
$state['user_id'] = 8;
$pending_profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
$pending_denial = $enforcer->authorize( null, $pending_profile, $pending_profile->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $pending_denial ) && $pending_denial->get_error_code() === 'pending_approval',
    'a pending account cannot read another member profile'
);
$pending_self = new Phase2_REST_Request( 'GET', '/iarf/v1/members/me', [ 'slug' => 'me' ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $pending_self, $pending_self->get_route(), [] ) === null,
    'a pending account still reads its own profile through me'
);
$pending_self_response = $enforcer->after_callbacks( new WP_REST_Response( array_replace( $profile_source, [ 'id' => 8 ] ) ), [], $pending_self );
phase2_enforcer_assert(
    ( $pending_self_response->get_data()['account_email'] ?? '' ) === 'private@example.test',
    'the pending account reads its own profile through the self projection'
);
$state['user_id'] = 9;
phase2_enforcer_assert(
    $enforcer->authorize(
        null,
        $profile,
        '/iarf/v1/members/(?P<slug>[\w.-]+)',
        []
    ) === null,
    'WordPress registered route patterns authorize against the concrete request path'
);
$profile_response = new WP_REST_Response( $profile_source );
$profile_response = $enforcer->after_callbacks( $profile_response, [], $profile );
$profile_data = $profile_response->get_data();
phase2_enforcer_assert(
    ! isset( $profile_data['email'] )
        && ! isset( $profile_data['account_email'] )
        && ($profile_data['profile_email'] ?? '') === 'visible-profile@example.test'
        && ($profile_data['profile_catalogue_available'] ?? null) === true
        && ($profile_data['profile_semantics_managed'] ?? null) === true
        && ! array_key_exists( 'profile_catalogue', $profile_data ),
    'viewer projection strips account email from another member\'s read while preserving a visibility-authorized profile email'
);
$viewer_field = $profile_data['xprofile_groups'][0]['fields'][0] ?? [];
phase2_enforcer_assert(
    ! array_key_exists( 'raw_value', $viewer_field )
        && ! array_key_exists( 'options', $viewer_field )
        && ! array_key_exists( 'can_edit', $viewer_field )
        && ! array_key_exists( 'visibility', $viewer_field )
        && ! array_key_exists( 'visibility_level', $viewer_field ),
    'the viewer projection removes raw profile values, choices, and field controls for another member'
);
$profile_response = $enforcer->post_dispatch( $profile_response, null, $profile );
phase2_enforcer_assert(
    ($profile_response->get_headers()['Cache-Control'] ?? '') === 'no-store, private',
    'viewer-aware member profiles containing optional private email are never cached'
);
$decision_store = new ReflectionProperty( IARF_REST_Policy_Enforcer::class, 'decisions' );
$decision_store->setAccessible( true );
$decisions_before = count( $decision_store->getValue( $enforcer ) );
$unfinished = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
phase2_enforcer_assert( $enforcer->authorize( null, $unfinished, $unfinished->get_route(), [] ) === null, 'the unfinished request is authorised' );
unset( $unfinished );
phase2_enforcer_assert( count( $decision_store->getValue( $enforcer ) ) <= $decisions_before, 'a decision is dropped with its request object' );
$next = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
$next_response = $enforcer->after_callbacks( new WP_REST_Response( $profile_source ), [], $next );
phase2_enforcer_assert( $next_response->get_data() === $profile_source, 'a later request does not inherit an unfinished request\'s projection' );
$state['user_id'] = 9;
$ordinary_profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
phase2_enforcer_assert( $enforcer->authorize( null, $ordinary_profile, $ordinary_profile->get_route(), [] ) === null, 'approved non-owners retain public member reads' );
$ordinary_profile_response = $enforcer->after_callbacks( new WP_REST_Response( $profile_source ), [], $ordinary_profile );
$ordinary_profile_data = $ordinary_profile_response->get_data();
$ordinary_field = $ordinary_profile_data['xprofile_groups'][0]['fields'][0] ?? [];
phase2_enforcer_assert(
    ! array_key_exists( 'account_email', $ordinary_profile_data )
        && ! array_key_exists( 'email', $ordinary_profile_data )
        && ! array_key_exists( 'profile_catalogue', $ordinary_profile_data )
        && ! array_key_exists( 'raw_value', $ordinary_field )
        && ! array_key_exists( 'options', $ordinary_field )
        && ! array_key_exists( 'can_edit', $ordinary_field ),
    'an approved non-owner cannot restore private profile values or email with caller-supplied edit controls'
);
$state['user_id'] = 7;
$owner_profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
phase2_enforcer_assert( $enforcer->authorize( null, $owner_profile, $owner_profile->get_route(), [] ) === null, 'the member owner retains public member reads' );
$owner_profile_response = $enforcer->after_callbacks( new WP_REST_Response( $profile_source ), [], $owner_profile );
$owner_profile_data = $owner_profile_response->get_data();
$owner_fields = $owner_profile_data['xprofile_groups'][0]['fields'] ?? [];
phase2_enforcer_assert(
    ($owner_profile_data['account_email'] ?? '') === 'private@example.test'
        && ($owner_profile_data['email'] ?? '') === 'private@example.test'
        && ($owner_profile_data['profile_catalogue'] ?? null) === $expected_profile_catalogue
        && ! array_key_exists( 'unapproved_extra', $owner_profile_data['profile_catalogue'] ?? [] )
        && ! array_key_exists( 'unapproved_root_secret', $owner_profile_data )
        && ($owner_fields[0]['raw_value'] ?? null) === 'Private raw'
        && ($owner_fields[0]['options'] ?? null) === [ $profile_option_two, $profile_option_one ],
    'the member owner retains private values and email while receiving only approved catalogue tokens'
);
$state['user_id'] = 10;
$admin_profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $admin_profile, $admin_profile->get_route(), [] ) === null,
    'site administrators can read the public-capable member endpoint'
);
$admin_profile_response = $enforcer->after_callbacks(
    new WP_REST_Response( $profile_source ),
    [],
    $admin_profile
);
$admin_profile_data = $admin_profile_response->get_data();
phase2_enforcer_assert(
    ($admin_profile_data['account_email'] ?? '') === 'private@example.test'
        && ($admin_profile_data['email'] ?? '') === 'private@example.test'
        && ($admin_profile_data['profile_email'] ?? '') === 'visible-profile@example.test'
        && ($admin_profile_data['profile_catalogue'] ?? null) === $expected_profile_catalogue,
    'site-administrator member projection preserves canonical account email, compatibility email, and XProfile contact email'
);
$admin_fields = $admin_profile_data['xprofile_groups'][0]['fields'] ?? [];
$admin_field = $admin_fields[0] ?? [];
phase2_enforcer_assert(
    ($admin_field['raw_value'] ?? null) === 'Private raw'
        && ($admin_field['options'] ?? null) === [ $profile_option_two, $profile_option_one ]
        && ($admin_fields[1]['raw_value'] ?? null) === 0
        && ($admin_fields[1]['options'] ?? null) === []
        && ($admin_fields[2]['raw_value'] ?? null) === ''
        && ($admin_fields[2]['options'] ?? null) === [ $profile_option_one, $profile_option_two ]
        && ! array_key_exists( 'can_edit', $admin_field )
        && ! array_key_exists( 'visibility', $admin_field )
        && ! array_key_exists( 'visibility_level', $admin_field ),
    'site administrators regain only canonical raw values and ordered choices, including zero, empty, and empty-list values'
);
phase2_enforcer_assert(
    ! array_key_exists( 'unapproved_root_secret', $admin_profile_data )
        && $profile_source['xprofile_groups'][0]['fields'][0]['raw_value'] === 'Private raw'
        && $profile_option_one->name === 'First choice'
        && $profile_option_two->name === 'Second choice',
    'private projection preserves the source payload and option objects while retaining the top-level allow-list'
);
$admin_profile_response = $enforcer->post_dispatch( $admin_profile_response, null, $admin_profile );
phase2_enforcer_assert(
    ($admin_profile_response->get_headers()['Cache-Control'] ?? '') === 'no-store, private',
    'administrator member responses containing account email are never cached'
);
foreach ( [ 11 => 'bp_moderate', 12 => 'super_admin' ] as $user_id => $capability ) {
    $state['user_id'] = $user_id;
    $state['capabilities'][ $user_id ] = [ $capability ];
    $editor_profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
    phase2_enforcer_assert( $enforcer->authorize( null, $editor_profile, $editor_profile->get_route(), [] ) === null, "{$capability} administrator can read the public member endpoint" );
    $editor_response = $enforcer->after_callbacks( new WP_REST_Response( $profile_source ), [], $editor_profile );
    $editor_data = $editor_response->get_data();
    $editor_field = $editor_data['xprofile_groups'][0]['fields'][0] ?? [];
    phase2_enforcer_assert(
        ($editor_data['account_email'] ?? '') === 'private@example.test'
            && ($editor_data['profile_catalogue'] ?? null) === $expected_profile_catalogue
            && ($editor_field['raw_value'] ?? null) === 'Private raw'
            && ($editor_field['options'] ?? null) === [ $profile_option_two, $profile_option_one ]
            && ! array_key_exists( 'can_edit', $editor_field )
            && ! array_key_exists( 'visibility', $editor_field )
            && ! array_key_exists( 'visibility_level', $editor_field ),
        "{$capability} administrators retain other-member raw values and choices without editor controls"
    );
}
unset( $state['capabilities'][11], $state['capabilities'][12] );
$direct_projection_actor = new IARF_Access_Context( 7, 'approved' );
$direct_projection_admin = new IARF_Access_Context( 10, 'approved', [ 'manage_options' ] );
$direct_projection_cases = [
    'anonymous zero identity' => [
        new IARF_Access_Context( 0, 'anonymous', [ 'manage_options' ] ),
        new IARF_Resource_Reference( 'member', 0 ),
        array_replace( $profile_source, [ 'id' => 0 ] ),
    ],
    'missing actor' => [ null, new IARF_Resource_Reference( 'member', 7 ), $profile_source ],
    'invalid actor' => [ new stdClass(), new IARF_Resource_Reference( 'member', 7 ), $profile_source ],
    'missing resource' => [ $direct_projection_actor, null, $profile_source ],
    'invalid resource' => [ $direct_projection_actor, new stdClass(), $profile_source ],
    'unrelated resource type' => [ $direct_projection_admin, new IARF_Resource_Reference( 'group', 7 ), $profile_source ],
    'mismatched response identity despite caller can_edit' => [
        $direct_projection_admin,
        new IARF_Resource_Reference( 'member', 7 ),
        array_replace( $profile_source, [ 'id' => 8 ] ),
    ],
    'noncanonical response identity' => [
        $direct_projection_actor,
        new IARF_Resource_Reference( 'member', 7 ),
        array_replace( $profile_source, [ 'id' => '07' ] ),
    ],
];
foreach ( [ 'member.viewer', 'member.self' ] as $projection ) {
    foreach ( $direct_projection_cases as $label => $case ) {
        $direct_data = $projection_registry->project( $projection, $case[2], $case[0], $case[1] );
        $direct_field = $direct_data['xprofile_groups'][0]['fields'][0] ?? [];
        phase2_enforcer_assert(
            ! array_key_exists( 'account_email', $direct_data )
                && ! array_key_exists( 'email', $direct_data )
                && ! array_key_exists( 'profile_catalogue', $direct_data )
                && ! array_key_exists( 'raw_value', $direct_field )
                && ! array_key_exists( 'options', $direct_field )
                && ! array_key_exists( 'can_edit', $direct_field )
                && ! array_key_exists( 'unapproved_root_secret', $direct_data ),
            "direct {$projection} projection rejects {$label} for private member data"
        );
    }
}
$canonical_string_id_data = $projection_registry->project(
    'member.viewer',
    array_replace( $profile_source, [ 'id' => '7' ] ),
    $direct_projection_actor,
    new IARF_Resource_Reference( 'member', 7 )
);
phase2_enforcer_assert(
    ($canonical_string_id_data['id'] ?? null) === '7'
        && ($canonical_string_id_data['account_email'] ?? '') === 'private@example.test'
        && ($canonical_string_id_data['profile_catalogue'] ?? null) === $expected_profile_catalogue
        && ($canonical_string_id_data['xprofile_groups'][0]['fields'][0]['raw_value'] ?? null) === 'Private raw',
    'direct viewer projection accepts a canonical positive response ID string matching the member resource'
);
$public_admin_contexts = [
    $direct_projection_admin,
    new IARF_Access_Context( 11, 'approved', [ 'bp_moderate' ] ),
    new IARF_Access_Context( 12, 'approved', [ 'super_admin' ] ),
];
foreach ( $public_admin_contexts as $public_admin_context ) {
    $public_projection_data = $projection_registry->project(
        'member.public',
        $profile_source,
        $public_admin_context,
        new IARF_Resource_Reference( 'member', 7 )
    );
    phase2_enforcer_assert(
        ($public_projection_data['profile_catalogue_available'] ?? null) === true
            && ($public_projection_data['profile_semantics_managed'] ?? null) === true
            && ! array_key_exists( 'profile_catalogue', $public_projection_data ),
        'member.public keeps boolean profile flags but excludes catalogue tokens for administrator contexts'
    );
}
foreach ( [ 'not_friends', 'pending', 'awaiting_response', 'is_friend', 'enemies', null, 1 ] as $friendship ) {
    $known = in_array( $friendship, [ 'not_friends', 'pending', 'awaiting_response', 'is_friend' ], true );
    $friendship_source = array_replace( $profile_source, [ 'friendship_status' => $friendship ] );
    $member_resource = new IARF_Resource_Reference( 'member', 7 );
    $friendship_viewer = $projection_registry->project( 'member.viewer', $friendship_source, new IARF_Access_Context( 8, 'approved', [] ), $member_resource );
    phase2_enforcer_assert(
        ( $friendship_viewer['friendship_status'] ?? null ) === ( $known ? $friendship : null )
            && ! array_key_exists( 'friendship_status', $projection_registry->project( 'member.public', $friendship_source, $direct_projection_admin, $member_resource ) ),
        'a member sees their own friendship with the profile owner, and a public profile never carries one'
    );
}
$malformed_flag_data = $projection_registry->project(
    'member.viewer',
    array_replace( $profile_source, [
        'profile_catalogue_available' => 'true',
        'profile_semantics_managed' => 1,
    ] ),
    $direct_projection_actor,
    new IARF_Resource_Reference( 'member', 7 )
);
phase2_enforcer_assert(
    ! array_key_exists( 'profile_catalogue_available', $malformed_flag_data )
        && ! array_key_exists( 'profile_semantics_managed', $malformed_flag_data ),
    'viewer projection omits profile flags that are not native booleans'
);
$malformed_public_flag_data = $projection_registry->project(
    'member.public',
    array_replace( $profile_source, [
        'profile_catalogue_available' => 'true',
        'profile_semantics_managed' => 1,
    ] ),
    $direct_projection_admin,
    new IARF_Resource_Reference( 'member', 7 )
);
phase2_enforcer_assert(
    ! array_key_exists( 'profile_catalogue_available', $malformed_public_flag_data )
        && ! array_key_exists( 'profile_semantics_managed', $malformed_public_flag_data ),
    'public projection omits profile flags that are not native booleans'
);
$false_flag_data = $projection_registry->project(
    'member.public',
    array_replace( $profile_source, [ 'profile_catalogue_available' => false ] ),
    $direct_projection_admin,
    new IARF_Resource_Reference( 'member', 7 )
);
phase2_enforcer_assert(
    array_key_exists( 'profile_catalogue_available', $false_flag_data )
        && $false_flag_data['profile_catalogue_available'] === false,
    'public projection preserves a native false profile flag'
);
$malformed_catalogues = [
    'non-array catalogue' => 'revision-7/signature-7',
    'missing catalogue revision' => [ 'native_signature' => 'signature-7' ],
    'missing native signature' => [ 'catalogue_revision' => 'revision-7' ],
    'non-string catalogue revision' => [ 'catalogue_revision' => 7, 'native_signature' => 'signature-7' ],
    'non-string native signature' => [ 'catalogue_revision' => 'revision-7', 'native_signature' => false ],
    'empty catalogue revision' => [ 'catalogue_revision' => '', 'native_signature' => 'signature-7' ],
    'empty native signature' => [ 'catalogue_revision' => 'revision-7', 'native_signature' => '' ],
];
foreach ( $malformed_catalogues as $label => $catalogue ) {
    $malformed_catalogue_data = $projection_registry->project(
        'member.viewer',
        array_replace( $profile_source, [ 'profile_catalogue' => $catalogue ] ),
        $direct_projection_actor,
        new IARF_Resource_Reference( 'member', 7 )
    );
    phase2_enforcer_assert(
        ! array_key_exists( 'profile_catalogue', $malformed_catalogue_data ),
        "viewer projection omits {$label}"
    );
}
$extended_profile_source = array_replace( $profile_source, [
    'member_badges' => [
        [ 'id' => 'founder', 'label' => 'Founder', 'icon' => 'heart' ],
        [ 'id' => 'member', 'label' => 'Member', 'icon' => 'user' ],
    ],
    'member_types_display' => [ 'Council Member', 'Trustee' ],
] );
$extended_profile_source['xprofile_groups'][0]['fields'][0]['value_is_status'] = true;
$signed_in_viewer = new IARF_Access_Context( 9, 'approved' );
$signed_in_resource = new IARF_Resource_Reference( 'member', 7 );
foreach ( [ 'member.viewer' => $signed_in_viewer, 'member.self' => $direct_projection_actor ] as $projection => $actor ) {
    $projected_extended = $projection_registry->project( $projection, $extended_profile_source, $actor, $signed_in_resource );
    phase2_enforcer_assert(
        ( $projected_extended['member_badges'] ?? null ) === $extended_profile_source['member_badges']
            && ( $projected_extended['member_types_display'] ?? null ) === $extended_profile_source['member_types_display']
            && true === ( $projected_extended['xprofile_groups'][0]['fields'][0]['value_is_status'] ?? null ),
        "{$projection} keeps the three checked profile shapes for a signed-in viewer"
    );
}
foreach ( [ null, new IARF_Access_Context( 0, 'anonymous' ) ] as $anonymous_actor ) {
    foreach ( [ 'member.public', 'member.viewer' ] as $projection ) {
        $anonymous_projected = $projection_registry->project( $projection, $extended_profile_source, $anonymous_actor, $signed_in_resource );
        phase2_enforcer_assert(
            ! array_key_exists( 'member_badges', $anonymous_projected )
                && ! array_key_exists( 'member_types_display', $anonymous_projected )
                && ! array_key_exists( 'value_is_status', $anonymous_projected['xprofile_groups'][0]['fields'][0] ?? [] ),
            "{$projection} gives a signed-out visitor none of the new profile keys"
        );
    }
}
$malformed_extended = array_replace( $extended_profile_source, [
    'member_badges' => [ [ 'id' => 7, 'label' => 'Bad', 'icon' => 'user' ] ],
    'member_types_display' => [ 'Council Member', 7 ],
] );
$malformed_extended['xprofile_groups'][0]['fields'][0]['value_is_status'] = 1;
$malformed_projected = $projection_registry->project( 'member.viewer', $malformed_extended, $signed_in_viewer, $signed_in_resource );
phase2_enforcer_assert(
    ! array_key_exists( 'member_badges', $malformed_projected )
        && ! array_key_exists( 'member_types_display', $malformed_projected )
        && ! array_key_exists( 'value_is_status', $malformed_projected['xprofile_groups'][0]['fields'][0] ?? [] ),
    'malformed badge, member-type and status shapes are dropped'
);
$extra_badge = $extended_profile_source;
$extra_badge['member_badges'][0]['extra'] = 'must not pass';
phase2_enforcer_assert(
    ! array_key_exists( 'member_badges', $projection_registry->project( 'member.viewer', $extra_badge, $signed_in_viewer, $signed_in_resource ) ),
    'a badge with extra keys is dropped'
);
$me_source = [
    'id' => 7,
    'login' => 'public.member',
    'slug' => 'public.member',
    'name' => 'Public Member',
    'roles' => [ 'subscriber' ],
    'capabilities' => [ 'bp_moderate', 'manage_options' ],
    'permissions' => [ 'manage_site' => [ 'allowed' => true ] ],
    'mcp_scope' => [
        'gateway_access' => true,
        'route_authorization' => 'per-route',
        'allowed_actions' => [ 'manage_site', 'use_network' ],
    ],
];
$state['user_id'] = 7;
$me_request = new Phase2_REST_Request( 'GET', '/iarf/v1/me' );
phase2_enforcer_assert(
    $enforcer->authorize( null, $me_request, $me_request->get_route(), [] ) === null,
    'the signed-in account can read its own /me route'
);
$me_response = $enforcer->after_callbacks( new WP_REST_Response( $me_source ), [], $me_request );
$me_data = $me_response->get_data();
phase2_enforcer_assert(
    ( $me_data['capabilities'] ?? null ) === $me_source['capabilities']
        && ( $me_data['mcp_scope']['allowed_actions'] ?? null ) === $me_source['mcp_scope']['allowed_actions']
        && true === ( $me_data['mcp_scope']['gateway_access'] ?? null )
        && 'per-route' === ( $me_data['mcp_scope']['route_authorization'] ?? null ),
    '/me keeps both lists of strings for the account itself'
);
phase2_enforcer_assert(
    ! array_key_exists( 'capabilities', $projection_registry->project( 'member.self', $me_source, new IARF_Access_Context( 9, 'approved' ), new IARF_Resource_Reference( 'member', 7 ) ) )
        && ! array_key_exists( 'mcp_scope', $projection_registry->project( 'member.self', $me_source, new IARF_Access_Context( 9, 'approved' ), new IARF_Resource_Reference( 'member', 7 ) ) )
        && ! array_key_exists( 'capabilities', $projection_registry->project( 'member.viewer', $me_source, $direct_projection_actor, new IARF_Resource_Reference( 'member', 7 ) ) ),
    'another member or another projection cannot receive account lists'
);
$malformed_me = array_replace( $me_source, [
    'capabilities' => [ 'manage_options', 7 ],
    'mcp_scope' => [
        'gateway_access' => true,
        'route_authorization' => 'per-route',
        'allowed_actions' => [ 'manage_site', false ],
    ],
] );
$malformed_me_data = $projection_registry->project( 'member.self', $malformed_me, $direct_projection_actor, new IARF_Resource_Reference( 'member', 7 ) );
phase2_enforcer_assert(
    ! array_key_exists( 'capabilities', $malformed_me_data )
        && ! array_key_exists( 'allowed_actions', $malformed_me_data['mcp_scope'] ?? [] ),
    '/me drops non-string lists'
);
$state['user_id'] = 0;
$global_search = new Phase2_REST_Request( 'GET', '/iarf/v1/search', [ 'term' => 'rights' ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $global_search, $global_search->get_route(), [] ) === null,
    'anonymous visitors can reach the viewer-aware global search entrypoint'
);
$global_search_response = $enforcer->after_callbacks(
    new WP_REST_Response( [
        'results' => [
            [
                'id' => 'posts:41',
                'title' => 'Human rights',
                'url' => '/human-rights/',
                'access_token' => 'adapter-regression',
            ],
        ],
    ] ),
    [],
    $global_search
);
$global_search_data = $global_search_response->get_data();
phase2_enforcer_assert(
    ($global_search_data['results'][0]['title'] ?? '') === 'Human rights'
        && ($global_search_data['results'][0]['access_token'] ?? 'missing') === '',
    'the explicit search projection preserves results and masks accidental credential fields'
);
$global_search_response = $enforcer->post_dispatch( $global_search_response, null, $global_search );
phase2_enforcer_assert(
    ($global_search_response->get_headers()['Cache-Control'] ?? '') === 'no-store, private'
        && ($global_search_response->get_headers()['Vary'] ?? '') === 'Authorization, Cookie',
    'viewer-aware global search responses cannot enter browser or shared caches'
);
$state['user_id'] = 9;
$hidden_profile = new Phase2_REST_Request(
    'GET',
    '/iarf/v1/members/pending.member',
    [ 'slug' => 'pending.member' ]
);
$denied = $enforcer->authorize( null, $hidden_profile, $hidden_profile->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied )
        && $denied->get_error_code() === 'rest_not_found'
        && ( $denied->get_error_data()['status'] ?? 0 ) === 404,
    'an inaccessible member is returned as a non-enumerating 404'
);
$state['user_id'] = 0;
$public_course = new Phase2_REST_Request(
    'GET',
    '/iarf-lms/v1/courses/by-slug/public-course',
    [ 'slug' => 'public-course' ]
);
phase2_enforcer_assert(
    $enforcer->authorize( null, $public_course, $public_course->get_route(), [] ) === null,
    'an anonymous public course slug resolves to its canonical public course'
);
$private_course = new Phase2_REST_Request(
    'GET',
    '/iarf-lms/v1/courses/by-slug/private-course',
    [ 'slug' => 'private-course' ]
);
phase2_enforcer_assert(
    $enforcer->authorize( null, $private_course, $private_course->get_route(), [] ) === null,
    'an anonymous visitor can read a published restricted course overview'
);
$draft_course = new Phase2_REST_Request(
    'GET',
    '/iarf-lms/v1/courses/by-slug/draft-course',
    [ 'slug' => 'draft-course' ]
);
$denied = $enforcer->authorize( null, $draft_course, $draft_course->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_logged_in',
    'an anonymous visitor cannot read a draft course overview'
);
$restricted_download = new Phase2_REST_Request(
    'GET',
    '/iarf-lms/v1/courses/71/attachments/501/download',
    [ 'id' => 71, 'attachment_id' => 501 ]
);
$denied = $enforcer->authorize( null, $restricted_download, $restricted_download->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_logged_in',
    'public overview visibility does not expose protected course downloads'
);
$state['user_id'] = 8;
$pending_request = new Phase2_REST_Request( 'GET', '/iarf/v1/messages/all' );
$denied = $enforcer->authorize( null, $pending_request, $pending_request->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'pending_approval',
    'pending accounts are denied centrally'
);
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'pending_approval',
    'pending current-actor workspace reads remain denied'
);
$state['user_id'] = 7;
$private_activity = new Phase2_REST_Request( 'GET', '/iarf/v1/activity/41/likes', [ 'id' => 41 ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $private_activity, $private_activity->get_route(), [] ) === null,
    'private-group members retain activity access'
);
$state['user_id'] = 9;
phase2_enforcer_assert(
    $enforcer->authorize( null, $private_activity, $private_activity->get_route(), [] ) === null,
    'group administrators retain activity access'
);
$state['user_id'] = 10;
phase2_enforcer_assert(
    $enforcer->authorize( null, $private_activity, $private_activity->get_route(), [] ) === null,
    'site administrators retain recovery access'
);
$state['user_id'] = 7;
$state['user_id'] = 0;
$permission_callback_denied = new WP_Error(
    'rest_not_logged_in',
    'You must be logged in.',
    [ 'status' => 401 ]
);
$state['user_id'] = 7;
$state['user_id'] = 7;
$state['user_id'] = 0;
$recurrence_permission_callback_denied = new WP_Error(
    'rest_not_logged_in',
    'You must be logged in.',
    [ 'status' => 401 ]
);
$state['user_id'] = 7;
$state['user_id'] = 7;
$state['user_id'] = 0;
$private_note_read_denied = new WP_Error(
    'rest_not_logged_in',
    'You must be logged in.',
    [ 'status' => 401 ]
);
$private_note_update_denied = new WP_Error(
    'rest_forbidden',
    'You cannot edit this task.',
    [ 'status' => 403 ]
);
$state['user_id'] = 7;
$state['user_id'] = 7;
$message = new Phase2_REST_Request( 'POST', '/iarf/v1/messages/91/like', [ 'id' => 91 ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $message, $message->get_route(), [] ) === null,
    'a message ID is canonicalized to its participant thread'
);
$state['user_id'] = 9;
phase2_enforcer_assert(
    $enforcer->authorize( null, $message, $message->get_route(), [] ) === null,
    'another thread participant can react to the canonicalized message'
);
$message_edit = new Phase2_REST_Request( 'POST', '/iarf/v1/messages/91', [ 'id' => 91 ] );
$denied = $enforcer->authorize( null, $message_edit, $message_edit->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'another thread participant cannot edit the canonicalized message'
);
$message_delete = new Phase2_REST_Request( 'DELETE', '/iarf/v1/messages/91', [ 'id' => 91 ] );
$denied = $enforcer->authorize( null, $message_delete, $message_delete->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'another thread participant cannot delete the canonicalized message'
);
$state['user_id'] = 11;
$denied = $enforcer->authorize( null, $message, $message->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'an approved nonparticipant cannot mutate a numeric message'
);
$activity_edit = new Phase2_REST_Request( 'POST', '/iarf/v1/activity/41', [ 'id' => 41 ] );
$state['user_id'] = 7;
phase2_enforcer_assert(
    $enforcer->authorize( null, $activity_edit, $activity_edit->get_route(), [] ) === null,
    'an activity owner can edit their activity'
);
$state['user_id'] = 11;
$denied = $enforcer->authorize( null, $activity_edit, $activity_edit->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'ordinary group membership cannot edit another member activity'
);
$activity_move = new Phase2_REST_Request( 'POST', '/iarf/v1/activity/41/move', [ 'id' => 41 ] );
$state['user_id'] = 7;
$denied = $enforcer->authorize( null, $activity_move, $activity_move->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'activity ownership alone cannot perform group administration commands'
);
$state['user_id'] = 9;
phase2_enforcer_assert(
    $enforcer->authorize( null, $activity_move, $activity_move->get_route(), [] ) === null,
    'group administrators can perform activity administration commands'
);
$state['user_id'] = 7;
$service = new Phase2_REST_Request( 'POST', '/iarf/v1/socket/authorize-thread' );
$denied = $enforcer->authorize( null, $service, $service->get_route(), [] );
phase2_enforcer_assert( is_wp_error( $denied ), 'ordinary user authentication cannot impersonate an internal service' );
IARF_Service_Authentication_Context::mark( $service, 'socket_authorize', 'socket-current' );
phase2_enforcer_assert(
    $enforcer->authorize( null, $service, $service->get_route(), [] ) === null,
    'the exact independently authenticated service scope is accepted'
);
$provider_events_service = new Phase2_REST_Request( 'POST', '/iarf/v1/email/provider-events' );
$provider_events_denied = $enforcer->authorize( null, $provider_events_service, $provider_events_service->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $provider_events_denied ),
    'ordinary requests cannot impersonate provider delivery event ingress'
);
IARF_Service_Authentication_Context::mark( $provider_events_service, 'email_provider_events', 'provider-events-current' );
phase2_enforcer_assert(
    $enforcer->authorize( null, $provider_events_service, $provider_events_service->get_route(), [] ) === null,
    'the exact authenticated provider-event service scope reaches its callback'
);
$state['user_id'] = 7;
$admin = new Phase2_REST_Request( 'GET', '/iarf/v1/admin/users' );
$denied = $enforcer->authorize( null, $admin, $admin->get_route(), [] );
phase2_enforcer_assert( is_wp_error( $denied ), 'approved membership does not imply administrator capability' );
$state['user_id'] = 10;
phase2_enforcer_assert(
    $enforcer->authorize( null, $admin, $admin->get_route(), [] ) === null,
    'declared administrator capabilities retain access'
);
$state['user_id'] = 10;
$malformed_secret_flags = [
    'google_api_key' => true,
    'google_oauth_client_secret' => 1,
    'google_drive_client_secret' => false,
    'youtube_client_secret' => false,
    'encryption_key' => true,
];
phase2_enforcer_assert(
    $enforcer->authorize( null, $admin, $admin->get_route(), [] ) === null,
    'site administrator establishes an allowed generic administrator projection decision'
);
$generic_admin_response = $enforcer->after_callbacks(
    new WP_REST_Response( [ 'secret' => 'raw-secret', 'nested' => [ 'access_token' => 'raw-token' ] ] ),
    [],
    $admin
);
phase2_enforcer_assert(
    $generic_admin_response->get_data() === [ 'secret' => '', 'nested' => [ 'access_token' => '' ] ],
    'generic administrator projections continue masking secret and token fields'
);
$state['user_id'] = 0;
$state['user_id'] = 12;
$accept_invite = new Phase2_REST_Request( 'POST', '/iarf/v1/groups/invites/30/accept', [ 'id' => 30 ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $accept_invite, $accept_invite->get_route(), [] ) === null,
    'an invited member can accept an invite whose route ID is the canonical group ID'
);
$reject_invite = new Phase2_REST_Request( 'POST', '/iarf/v1/groups/invites/30/reject', [ 'id' => 30 ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $reject_invite, $reject_invite->get_route(), [] ) === null,
    'an invited member can reject an invite without group-administrator authority'
);
$state['user_id'] = 13;
$denied = $enforcer->authorize( null, $accept_invite, $accept_invite->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'an uninvited member cannot act on a private-group invitation'
);
$enroll = new Phase2_REST_Request( 'POST', '/iarf-lms/v1/courses/72/enroll', [ 'id' => 72 ] );
phase2_enforcer_assert(
    $enforcer->authorize( null, $enroll, $enroll->get_route(), [] ) === null,
    'a published enrollment course remains joinable before the actor is a student'
);
$state['user_id'] = 7;
$self_leave = new Phase2_REST_Request(
    'POST',
    '/iarf-lms/v1/courses/72/leave',
    [ 'id' => 72, 'user_id' => 9 ]
);
$self_leave_entry = $inventory->find( 'POST', $self_leave->get_route() );
[ , $self_leave_resource ] = $repository->resolve( $self_leave, $self_leave_entry );
phase2_enforcer_assert(
    $self_leave_resource->type() === 'generic'
        && $self_leave_resource->int_attribute( 'owner_id' ) === 7
        && $self_leave_resource->attribute( 'relationship_scope' ) === 'course_self_enrollment',
    'a leave request with a forged user_id still resolves only to the authenticated actor'
);
phase2_enforcer_assert(
    $enforcer->authorize( null, $self_leave, $self_leave->get_route(), [] ) === null,
    'an approved ordinary member can reach only the self-leave action'
);
$self_leave_response = $enforcer->post_dispatch( new WP_REST_Response( [ 'success' => true ] ), null, $self_leave );
phase2_enforcer_assert(
    ( $self_leave_response->get_headers()['Cache-Control'] ?? '' ) === 'no-store, private',
    'the self-leave response is never cached'
);
$state['user_id'] = 0;
$anonymous_self_leave = $enforcer->authorize( null, $self_leave, $self_leave->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $anonymous_self_leave ) && $anonymous_self_leave->get_error_code() === 'rest_not_logged_in',
    'anonymous actors cannot invoke self-leave'
);
$state['user_id'] = 8;
$pending_self_leave = $enforcer->authorize( null, $self_leave, $self_leave->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $pending_self_leave ) && $pending_self_leave->get_error_code() === 'pending_approval',
    'pending accounts cannot invoke self-leave'
);
$state['user_id'] = 9;
$unrelated_edit_denial = $enforcer->authorize( null, $message_edit, $message_edit->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $unrelated_edit_denial ) && $unrelated_edit_denial->get_error_code() === 'rest_not_found',
    'the exact self-leave classifier does not grant an ordinary member unrelated edit permission'
);
$state['user_id'] = 13;
$topic_guest_thread = new Phase2_REST_Request(
    'GET',
    '/iarf/v1/groups/30/topics/shared-thread',
    [ 'id' => 30, 'topic' => 'Guest topic' ]
);
phase2_enforcer_assert(
    $enforcer->authorize( null, $topic_guest_thread, $topic_guest_thread->get_route(), [] ) === null,
    'a named topic guest can read the shared private-group thread'
);
$state['user_id'] = 12;
$denied = $enforcer->authorize( null, $topic_guest_thread, $topic_guest_thread->get_route(), [] );
phase2_enforcer_assert(
    is_wp_error( $denied ) && $denied->get_error_code() === 'rest_not_found',
    'an unrelated invite does not grant access to a private shared topic'
);
$state['user_id'] = 0;
$error_cache = new Phase2_REST_Request( 'GET', '/iarf/v1/tags' );
phase2_enforcer_assert(
    $enforcer->authorize( null, $error_cache, $error_cache->get_route(), [] ) === null,
    'a public route can reach its endpoint callback'
);
$error_response = $enforcer->post_dispatch(
    new WP_REST_Response( [ 'code' => 'upstream_failure' ], 503 ),
    null,
    $error_cache
);
phase2_enforcer_assert(
    ($error_response->get_headers()['Cache-Control'] ?? '') === 'no-store, private',
    'error responses never inherit shared cacheability from an allowed public decision'
);
$permission_denied_request = new Phase2_REST_Request(
    'GET',
    '/iarf-cal/v1/users/search',
    [ 'search' => 'member' ]
);
$permission_denied_response = $enforcer->post_dispatch(
    new WP_REST_Response( [ 'code' => 'rest_not_logged_in' ], 401 ),
    null,
    $permission_denied_request
);
phase2_enforcer_assert(
    ($permission_denied_response->get_headers()['Cache-Control'] ?? '') === 'no-store, private'
        && ($permission_denied_response->get_headers()['Vary'] ?? '') === 'Authorization, Cookie'
        && ($permission_denied_response->get_headers()['X-IARF-Policy-Version'] ?? '') === $inventory->policy_version(),
    'permission-callback denials receive the managed-route cache contract before authorization dispatch'
);
$strong_validator_request = new Phase2_REST_Request( 'GET', '/iarf/v1/tags' );
phase2_enforcer_assert(
    $enforcer->authorize(
        null,
        $strong_validator_request,
        $strong_validator_request->get_route(),
        []
    ) === null,
    'a shared response can establish an entity validator'
);
$strong_validator_response = $enforcer->post_dispatch(
    new WP_REST_Response( [ 'public-topic' ] ),
    null,
    $strong_validator_request
);
$strong_etag = (string) ( $strong_validator_response->get_headers()['ETag'] ?? '' );
$weak_validator_request = new Phase2_REST_Request(
    'GET',
    '/iarf/v1/tags',
    [],
    [ 'If-None-Match' => 'W/' . $strong_etag ]
);
phase2_enforcer_assert(
    $strong_etag !== ''
        && $enforcer->authorize(
            null,
            $weak_validator_request,
            $weak_validator_request->get_route(),
            []
        ) === null,
    'a Cloudflare-style weak validator reaches shared response evaluation'
);
$weak_validator_response = $enforcer->post_dispatch(
    new WP_REST_Response( [ 'public-topic' ] ),
    null,
    $weak_validator_request
);
phase2_enforcer_assert(
    $weak_validator_response->get_status() === 304
        && $weak_validator_response->get_data() === null
        && ($weak_validator_response->get_headers()['ETag'] ?? '') === $strong_etag,
    'GET validators use weak ETag comparison across transforming intermediaries'
);
$state['user_id'] = 7;
$authenticated_public = new Phase2_REST_Request( 'GET', '/iarf/v1/tags' );
phase2_enforcer_assert(
    $enforcer->authorize( null, $authenticated_public, $authenticated_public->get_route(), [] ) === null,
    'an approved member can read a public route'
);
$authenticated_public_response = $enforcer->post_dispatch(
    new WP_REST_Response( [ 'public-topic' ] ),
    null,
    $authenticated_public
);
phase2_enforcer_assert(
    ($authenticated_public_response->get_headers()['Cache-Control'] ?? '') === 'private, no-cache, must-revalidate',
    'authenticated public reads cannot place viewer-relative responses in a shared cache'
);
foreach ( [ 0, 7 ] as $viewer ) {
    $state['user_id'] = $viewer;
    foreach ( [ '/iarf-lms/v1/partner-learning', '/iarf-lms/v1/settings' ] as $path ) {
        $partner_request = new Phase2_REST_Request( 'GET', $path );
        phase2_enforcer_assert( $enforcer->authorize( null, $partner_request, $path, [] ) === null, 'partner read remains accessible to its viewer' );
        $partner_response = $enforcer->post_dispatch( new WP_REST_Response( [ 'enabled' => false ] ), null, $partner_request );
        $cache_control = $partner_response->get_headers()['Cache-Control'] ?? '';
        phase2_enforcer_assert(
            str_contains( $cache_control, 'private' )
                && ( str_contains( $cache_control, 'no-store' ) || str_contains( $cache_control, 'no-cache' ) )
                && ! str_contains( $cache_control, 's-maxage' )
                && ! str_contains( $cache_control, 'stale-' ),
            'partner reads never authorize shared or stale HTTP responses'
        );
    }
}
$state['user_id'] = 0;
$registration_attempts = [];
for ( $attempt = 1; $attempt <= 31; $attempt++ ) {
    $registration = new Phase2_REST_Request( 'POST', '/iarf/v1/register' );
    $registration_attempts[] = $enforcer->authorize( null, $registration, $registration->get_route(), [] );
}
phase2_enforcer_assert(
    $registration_attempts[29] === null,
    'the declared public-write budget preserves legitimate registration attempts'
);
phase2_enforcer_assert(
    is_wp_error( $registration_attempts[30] )
        && $registration_attempts[30]->get_error_code() === 'rate_limited'
        && ( $registration_attempts[30]->get_error_data()['status'] ?? 0 ) === 429,
    'the route inventory rate policy is enforced before an excessive public mutation reaches its callback'
);
$registration_entry = $inventory->find( 'POST', '/iarf/v1/register' );
$registration_rate_bucket = 'rest_public-write_' . (string) ( $registration_entry['id'] ?? 'unknown' );
$GLOBALS['phase2_rate_counts'] = [];
$_SERVER['REMOTE_ADDR'] = '\\<em\\>198.51.100.17\\</em\\>';
$ipv4_registration = new Phase2_REST_Request( 'POST', '/iarf/v1/register' );
$enforcer->authorize( null, $ipv4_registration, $ipv4_registration->get_route(), [] );
phase2_enforcer_assert(
    isset( $GLOBALS['phase2_rate_counts'][ $registration_rate_bucket . '|ip:198.51.100.17' ] ),
    'the public-write rate identity unslashes and sanitizes an IPv4 address'
);
$GLOBALS['phase2_rate_counts'] = [];
$_SERVER['REMOTE_ADDR'] = '2001:db8::17';
$ipv6_registration = new Phase2_REST_Request( 'POST', '/iarf/v1/register' );
$enforcer->authorize( null, $ipv6_registration, $ipv6_registration->get_route(), [] );
phase2_enforcer_assert(
    isset( $GLOBALS['phase2_rate_counts'][ $registration_rate_bucket . '|ip:2001:db8::/64' ] ),
    'the public-write rate identity counts an IPv6 visitor by the /64 network'
);
$forged_identity = static fn( string $address ): string => $registration_rate_bucket . '|ip:' . $address;
$GLOBALS['phase2_rate_counts'] = [];
$_SERVER['REMOTE_ADDR'] = '198.51.100.23';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
$forged_direct = new Phase2_REST_Request( 'POST', '/iarf/v1/register' );
$enforcer->authorize( null, $forged_direct, $forged_direct->get_route(), [] );
phase2_enforcer_assert(
    isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '198.51.100.23' ) ] ) && ! isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '203.0.113.99' ) ] ),
    'a direct visitor who sends a forged X-Forwarded-For is counted at REMOTE_ADDR'
);
$GLOBALS['phase2_rate_counts'] = [];
$GLOBALS['phase2_trusted_proxies'] = [ '10.0.0.1' ];
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99, 198.51.100.23';
$one_proxy = new Phase2_REST_Request( 'POST', '/iarf/v1/register' );
$enforcer->authorize( null, $one_proxy, $one_proxy->get_route(), [] );
phase2_enforcer_assert(
    isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '198.51.100.23' ) ] ) && ! isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '203.0.113.99' ) ] ) && ! isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '10.0.0.1' ) ] ),
    'behind one trusted proxy the counted address is the client the proxy appended, not the forged entry'
);
$GLOBALS['phase2_rate_counts'] = [];
$GLOBALS['phase2_trusted_proxies'] = [ '10.0.0.1', '10.0.0.2' ];
$_SERVER['REMOTE_ADDR'] = '10.0.0.2';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99, 198.51.100.23, 10.0.0.1';
$two_proxies = new Phase2_REST_Request( 'POST', '/iarf/v1/register' );
$enforcer->authorize( null, $two_proxies, $two_proxies->get_route(), [] );
phase2_enforcer_assert(
    isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '198.51.100.23' ) ] ) && ! isset( $GLOBALS['phase2_rate_counts'][ $forged_identity( '203.0.113.99' ) ] ),
    'behind two trusted proxies the counted address is the client before the first proxy, not a forged entry'
);
unset( $GLOBALS['phase2_trusted_proxies'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
$GLOBALS['phase2_rate_counts'] = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.14';
$GLOBALS['phase2_rate_counts'] = [];
$fields_rows = [ (object) [ 'id' => 74, 'title' => 'Course', 'capabilities' => (object) [ 'can_edit' => false ] ], (object) [ 'id' => 75, 'title' => 'Other' ] ];
$fields_request = new Phase2_REST_Request( 'GET', '/iarf-lms/v1/courses', [ '_fields' => 'id' ] );
$fields_response = $enforcer->array_data_for_fields( new WP_REST_Response( $fields_rows ), null, $fields_request );
phase2_enforcer_assert(
    [ [ 'id' => 74, 'title' => 'Course', 'capabilities' => [ 'can_edit' => false ] ], [ 'id' => 75, 'title' => 'Other' ] ] === $fields_response->get_data(),
    'A _fields list read reaches core as arrays with the same values'
);
phase2_enforcer_assert(
    [ [ 'id' => 74 ], [ 'id' => 75 ] ] === array_map( static fn( $row ) => array_intersect_key( $row, [ 'id' => true ] ), $fields_response->get_data() ),
    'Core can keep the requested fields of every row'
);
$single_response = $enforcer->array_data_for_fields( new WP_REST_Response( $fields_rows[0] ), null, new Phase2_REST_Request( 'GET', '/iarf-lms/v1/courses/74', [ '_fields' => 'id' ] ) );
phase2_enforcer_assert( is_array( $single_response->get_data() ) && 74 === $single_response->get_data()['id'], 'A _fields single read reaches core as an array' );
$untouched = [
    'no _fields' => [ new Phase2_REST_Request( 'GET', '/iarf-lms/v1/courses' ), 200 ],
    'unmanaged route' => [ new Phase2_REST_Request( 'GET', '/wp/v2/posts', [ '_fields' => 'id' ] ), 200 ],
    'error answer' => [ $fields_request, 404 ],
];
foreach ( $untouched as $case => [ $untouched_request, $untouched_status ] ) {
    $untouched_response = $enforcer->array_data_for_fields( new WP_REST_Response( $fields_rows, $untouched_status ), null, $untouched_request );
    phase2_enforcer_assert( $fields_rows === $untouched_response->get_data(), 'The _fields conversion leaves this answer alone: ' . $case );
}
function phase2_core_fields_throws( $data ): bool {
    $walk = static function ( $array1, $array2 ) use ( &$walk ) {
        $array1 = array_intersect_key( $array1, $array2 );
        foreach ( $array1 as $key => $value ) {
            if ( is_array( $value ) && is_array( $array2[ $key ] ) ) $array1[ $key ] = $walk( $value, $array2[ $key ] );
        }
        return $array1;
    };
    try {
        if ( is_array( $data ) && [] === array_filter( array_keys( $data ), 'is_string' ) ) {
            foreach ( $data as $item ) $walk( $item, [ 'id' => true ] );
        } else {
            $walk( $data, [ 'id' => true ] );
        }
    } catch ( TypeError $e ) {
        return true;
    }
    return false;
}
$count_request = new Phase2_REST_Request( 'POST', '/iarf-lms/v1/courses/42/audience', [ 'events' => [ [ 'object' => 'course', 'id' => 42, 'metric' => 'open' ] ] ] );
foreach ( [ 0, 7 ] as $user_id ) {
    $state['user_id'] = $user_id;
    $GLOBALS['phase2_rate_counts'] = [];
    $GLOBALS['phase2_audit'] = [];
    for ( $request_number = 1; $request_number <= 120; $request_number++ ) {
        $allowed = $enforcer->authorize( null, $count_request, $count_request->get_route(), [] );
        if ( null !== $allowed ) break;
    }
    phase2_enforcer_assert( null === $allowed && 121 === $request_number, 'audience counting takes 120 requests a minute from one member or address' );
    phase2_enforcer_assert( [] === $GLOBALS['phase2_audit'], 'a counted request leaves no line in the audit log' );
    $limited = $enforcer->authorize( null, $count_request, $count_request->get_route(), [] );
    phase2_enforcer_assert( is_wp_error( $limited ) && 429 === ( $limited->get_error_data()['status'] ?? 0 ), 'audience counting refuses the 121st request in a minute' );
    phase2_enforcer_assert( 1 === count( $GLOBALS['phase2_audit'] ) && 'policy_rate_limited' === $GLOBALS['phase2_audit'][0]['event'] && 0 === $GLOBALS['phase2_audit'][0]['actor_id'], 'a refused count is logged without the member' );
}
$state['user_id'] = 7;
$GLOBALS['phase2_audit'] = [];
$enforcer->authorize( null, new Phase2_REST_Request( 'GET', '/iarf/v1/me' ), '/iarf/v1/me', [] );
phase2_enforcer_assert( [ 7 ] === array_column( $GLOBALS['phase2_audit'], 'actor_id' ), 'other routes keep the member in the audit log' );
foreach ( [ '/iarf-lms/v1/courses/42/audience' => 0, '/iarf-lms/v1/courses/42/enroll' => 7 ] as $route => $named_actor ) {
    $GLOBALS['phase2_audit'] = [];
    $conflict = new class( 'POST', $route ) {
        public function __construct( private string $method, private string $route ) {}
        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
        public function get_url_params(): array { return [ 'id' => '42' ]; }
        public function get_query_params(): array { return [ 'id' => '43' ]; }
        public function get_header( $name ): string { return ''; }
    };
    phase2_enforcer_assert( is_wp_error( $enforcer->before_callbacks( null, [], $conflict ) ), 'a second course id in the address is refused' );
    phase2_enforcer_assert( [ $named_actor ] === array_column( $GLOBALS['phase2_audit'], 'actor_id' ), "refusing it names the member only where the route is not a count: {$route}" );
    phase2_enforcer_assert(
        ( $GLOBALS['phase2_audit'][0]['route'] ?? null ) === str_replace( '/42/', '/{id}/', $route )
            && ( $GLOBALS['phase2_audit'][0]['route_ids'] ?? null ) === 'id=42',
        "the audit line names the route by its pattern and keeps the numeric id beside it: {$route}"
    );
}
$GLOBALS['phase2_audit'] = [];
$named_profile = new Phase2_REST_Request( 'GET', '/iarf/v1/members/public.member', [ 'slug' => 'public.member' ] );
$enforcer->authorize( null, $named_profile, $named_profile->get_route(), [] );
$logged_profile = json_encode( $GLOBALS['phase2_audit'], JSON_UNESCAPED_SLASHES );
phase2_enforcer_assert(
    str_contains( (string) $logged_profile, '/iarf/v1/members/{slug}' ) && ! str_contains( (string) $logged_profile, 'public.member' ),
    'the audit line names a member route by its pattern, never by the member'
);
$GLOBALS['phase2_actions'] = [];
$enforcer->register_hooks();
phase2_enforcer_assert( in_array( [ 'rest_api_init', [ $enforcer, 'take_over_fields_filter' ], 11 ], $GLOBALS['phase2_actions'], true ),
    'The _fields takeover runs on rest_api_init after core adds its filter at priority 10' );
$GLOBALS['phase2_filters'] = [];
$GLOBALS['phase2_removed'] = [];
$GLOBALS['phase2_core_fields_registered'] = true;
$enforcer->take_over_fields_filter();
$fields_hooks = array_values( array_filter( $GLOBALS['phase2_filters'], static fn( $args ) => 'rest_post_dispatch' === $args[0] && [ $enforcer, 'filter_response_fields' ] === $args[1] ) );
phase2_enforcer_assert( 1 === count( $fields_hooks ) && 10 === $fields_hooks[0][2], 'The _fields wrapper takes the place of core\'s filter at priority 10' );
phase2_enforcer_assert( [ [ 'rest_post_dispatch', 'rest_filter_response_fields', 10 ] ] === $GLOBALS['phase2_removed'], 'Core\'s _fields filter is removed' );
$GLOBALS['phase2_filters'] = [];
$GLOBALS['phase2_core_fields_registered'] = false;
$enforcer->take_over_fields_filter();
phase2_enforcer_assert( [] === array_filter( $GLOBALS['phase2_filters'], static fn( $args ) => [ $enforcer, 'filter_response_fields' ] === $args[1] ), 'A site that removed core\'s _fields filter gets no wrapper' );
$served_whole = [
    'list of strings' => [ [ '#NeverAgain', '@member2' ], '/iarf/v1/tags' ],
    'null redirect body' => [ null, '/iarf/v1/identity/google/callback' ],
    'object outside the inventory' => [ (object) [ 'id' => 1 ], '/iarf-site/v1/sections' ],
    'list holding an object' => [ [ (object) [ 'id' => 1 ] ], '/iarf-theme/v1/settings' ],
    'list holding a number' => [ [ [ 'id' => 1 ], 2 ], '/iarf/v1/tags' ],
];
foreach ( $served_whole as $case => [ $data, $route ] ) {
    phase2_enforcer_assert( phase2_core_fields_throws( $data ), 'Core\'s _fields walk throws on this data: ' . $case );
    $GLOBALS['phase2_core_fields_calls'] = [];
    $response = new WP_REST_Response( $data );
    $result = $enforcer->filter_response_fields( $response, null, new Phase2_REST_Request( 'GET', $route, [ '_fields' => 'id' ] ) );
    phase2_enforcer_assert( $result === $response && $data === $result->get_data() && [] === $GLOBALS['phase2_core_fields_calls'],
        'The wrapper serves the data whole without core\'s filter: ' . $case );
}
$to_core = [
    'list of rows' => [ [ [ 'id' => 1, 'title' => 'A' ], [ 'id' => 2 ] ], [ '_fields' => 'id' ] ],
    'empty list' => [ [], [ '_fields' => 'id' ] ],
    'named keys holding an object' => [ [ 'id' => 1, 'meta' => (object) [] ], [ '_fields' => 'id' ] ],
    'no _fields' => [ [ '#NeverAgain', '@member2' ], [] ],
];
foreach ( $to_core as $case => [ $data, $params ] ) {
    if ( [] !== $params ) phase2_enforcer_assert( ! phase2_core_fields_throws( $data ), 'Core\'s _fields walk handles this data: ' . $case );
    $GLOBALS['phase2_core_fields_calls'] = [];
    $response = new WP_REST_Response( $data );
    $enforcer->filter_response_fields( $response, null, new Phase2_REST_Request( 'GET', '/iarf/v1/tags', $params ) );
    phase2_enforcer_assert( [ $response ] === $GLOBALS['phase2_core_fields_calls'], 'The wrapper hands this answer to core\'s filter: ' . $case );
}
echo 'Phase 2 REST policy-enforcer tests passed (' . (int) $GLOBALS['phase2_enforcer_passes'] . " assertions).\n";
