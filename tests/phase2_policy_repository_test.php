<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class BP_Activity_Activity {
    public $id = 0;
    public $type = '';
    public $component = '';
    public $item_id = 0;
    public $user_id = 0;
    public $is_spam = 0;

    public function __construct( int $id ) {
        $record = $GLOBALS['phase2_repository_activities'][$id] ?? null;
        if ( ! is_array( $record ) ) return;
        foreach ( $record as $field => $value ) $this->{$field} = $value;
    }
}

$root = dirname( __DIR__ );
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
] as $file ) {
    require $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}

function phase2_repository_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['phase2_repository_passes'] = $passes;
}

$GLOBALS['phase2_repository_activities'] = [
    41 => [
        'id'        => 41,
        'type'      => 'activity_update',
        'component' => 'groups',
        'item_id'   => 30,
        'user_id'   => 7,
        'is_spam'   => 0,
    ],
    42 => [
        'id'        => 42,
        'type'      => 'activity_comment',
        'component' => 'activity',
        'item_id'   => 41,
        'user_id'   => 8,
        'is_spam'   => 0,
    ],
];

$repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => 8,
    'account_state'   => static fn() => 'approved',
    'capabilities'    => static fn() => [],
    'group'           => static fn( int $id ) => [
        'exists'     => $id === 30,
        'visibility' => 'private',
        'members'    => [ 8 ],
        'admins'     => [],
    ],
] );

$request = new class {
    public function get_param( string $name ) {
        return $name === 'id' ? 42 : null;
    }
};
$entry = [
    'auth_class'      => 'relationship',
    'data_class'      => 'relationship',
    'projection'      => 'activity.relationship',
    'cache_policy'    => 'private',
    'public_mutation' => false,
    'resource'        => [
        'type'     => 'activity',
        'resolver' => 'activity:id',
    ],
];

[ $actor, $resource ] = $repository->resolve( $request, $entry );
phase2_repository_assert( $actor->user_id() === 8, 'the repository resolves the current actor' );
phase2_repository_assert( $resource->id() === 42, 'the comment remains the canonical edited resource' );
phase2_repository_assert( $resource->int_attribute( 'owner_id' ) === 8, 'comment ownership remains attached to the comment author' );
phase2_repository_assert(
    $resource->int_attribute( 'group_id' ) === 30,
    'an activity comment inherits its canonical root activity group'
);
phase2_repository_assert(
    $resource->attribute( 'visibility' ) === 'private',
    'an activity comment inherits the root group visibility'
);
phase2_repository_assert(
    ! empty( $actor->group_relationship( 30 )['member'] ),
    'the inherited group relationship is available to the deterministic kernel'
);

$group_search_request = new class {
    public function get_param( string $name ) {
        return $name === 'id' ? 30 : null;
    }
};
$group_search_entry = [
    'auth_class'      => 'relationship',
    'data_class'      => 'relationship',
    'projection'      => 'group.relationship',
    'cache_policy'    => 'no-store',
    'public_mutation' => false,
    'resource'        => [
        'type'     => 'group',
        'resolver' => 'group:id',
    ],
];
[ $group_search_actor, $group_search_resource ] = $repository->resolve(
    $group_search_request,
    $group_search_entry
);
phase2_repository_assert(
    $group_search_resource->attribute( 'cache_policy' ) === 'no-store',
    'private group resolution cannot weaken an explicitly non-storable search route'
);
phase2_repository_assert(
    ! empty( $group_search_actor->group_relationship( 30 )['member'] ),
    'group search resolves the current relationship for central authorization'
);

// Sending a message, with the route's own inventory entry and the two bodies the
// app sends: recipients alone for a new conversation, id for a reply. The actor is
// not in conversation 1, which is what a cast of the recipients list would name.
$inventory = json_decode(
    (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ),
    true
);
$send_entries = array_values( array_filter(
    (array) ( $inventory['routes'] ?? [] ),
    static fn( $route ) => ( $route['path'] ?? '' ) === '/iarf/v1/messages'
        && in_array( 'POST', (array) ( $route['methods'] ?? [] ), true )
) );
phase2_repository_assert( count( $send_entries ) === 1, 'the inventory has one entry for sending a message' );
$send_entry = $send_entries[0];
$message_repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => 8,
    'account_state'   => static fn() => 'approved',
    'capabilities'    => static fn() => [],
    'thread'          => static fn( int $id ) => [
        1  => [ 'exists' => true, 'participants' => [ 3, 4 ] ],
        55 => [ 'exists' => true, 'participants' => [ 8, 24 ] ],
    ][ $id ] ?? null,
] );
$send_request = static fn( array $body ) => new class( $body ) {
    private array $body;
    public function __construct( array $body ) { $this->body = $body; }
    public function get_param( string $name ) { return $this->body[ $name ] ?? null; }
};
$message_kernel = new IARF_Policy_Kernel();
foreach ( [
    'recipients alone'      => [ 'recipients' => [ 24 ], 'message' => 'Hello' ],
    'a null id'             => [ 'id' => null, 'recipients' => [ 24 ], 'message' => 'Hello' ],
    'a zero id'             => [ 'id' => 0, 'recipients' => [ 24 ], 'message' => 'Hello' ],
    'two recipients'        => [ 'recipients' => [ 24, 31 ], 'message' => 'Hello' ],
] as $label => $body ) {
    [ $sender, $destination ] = $message_repository->resolve( $send_request( $body ), $send_entry );
    phase2_repository_assert(
        $destination->type() === 'thread_collection' && $destination->id() === 0,
        "a message sent with {$label} starts a conversation, it does not name conversation 1"
    );
    phase2_repository_assert(
        $message_kernel->decide( $sender, $destination, (string) $send_entry['action'] )->is_allowed(),
        "an approved member may start a conversation with {$label}"
    );
}
[ $sender, $destination ] = $message_repository->resolve( $send_request( [ 'id' => 55, 'message' => 'Hello' ] ), $send_entry );
phase2_repository_assert(
    $destination->type() === 'thread' && $destination->id() === 55,
    'a reply names its conversation'
);
phase2_repository_assert(
    $message_kernel->decide( $sender, $destination, (string) $send_entry['action'] )->reason() === 'thread_participant',
    'a participant may reply in their conversation'
);
[ $sender, $destination ] = $message_repository->resolve( $send_request( [ 'id' => 1, 'message' => 'Hello' ] ), $send_entry );
phase2_repository_assert(
    ! $message_kernel->decide( $sender, $destination, (string) $send_entry['action'] )->is_allowed(),
    'a member cannot reply in a conversation they are not part of'
);

$pending_repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => 8,
    'account_state'   => static fn() => 'pending',
    'capabilities'    => static fn() => [],
] );
$me_request = new class {
    public function get_param( string $name ) {
        return $name === 'slug' ? 'me' : null;
    }
};
$member_entry = [
    'auth_class'      => 'public',
    'data_class'      => 'public',
    'projection'      => 'member.public',
    'cache_policy'    => 'private',
    'public_mutation' => false,
    'resource'        => [
        'type'     => 'member',
        'resolver' => 'member_slug:slug',
    ],
];
[ $pending_actor, $self_resource ] = $pending_repository->resolve( $me_request, $member_entry );
phase2_repository_assert( $pending_actor->account_state() === 'pending', 'the pending self-service actor state is preserved' );
phase2_repository_assert( $self_resource->id() === 8, 'the reserved me slug resolves to the current actor' );
phase2_repository_assert( $self_resource->int_attribute( 'owner_id' ) === 8, 'the pending self-service resource preserves ownership' );
phase2_repository_assert( $self_resource->attribute( 'projection' ) === 'member.self', 'the me route uses the self projection' );
phase2_repository_assert( $self_resource->attribute( 'data_class' ) === 'private', 'the me route is classified as private data' );
phase2_repository_assert( $self_resource->attribute( 'cache_policy' ) === 'no-store', 'the me route cannot be cached' );

$course_repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => 0,
    'account_state'   => static fn() => 'anonymous',
    'capabilities'    => static fn() => [],
    'course'          => static fn( int $id ) => [
        'id'                  => $id,
        'exists'              => true,
        'instructor'          => false,
        'student'             => false,
        'overview_visibility' => 'public',
        'content_visibility'  => 'relationship',
        'visibility'          => 'relationship',
    ],
] );
$course_request = new class {
    public function get_param( string $name ) {
        return $name === 'id' ? 91 : null;
    }
};
$course_entry = [
    'auth_class'      => 'public',
    'data_class'      => 'public',
    'projection'      => 'course.public',
    'cache_policy'    => 'no-store',
    'public_mutation' => false,
    'resource'        => [
        'type'     => 'course',
        'resolver' => 'course:id',
        'scope'    => 'course_overview',
    ],
];
[ , $course_overview_resource ] = $course_repository->resolve( $course_request, $course_entry );
phase2_repository_assert(
    $course_overview_resource->attribute( 'visibility' ) === 'public',
    'published course overview routes use public metadata visibility'
);
$course_entry['resource']['scope'] = 'course_content';
[ , $course_content_resource ] = $course_repository->resolve( $course_request, $course_entry );
phase2_repository_assert(
    $course_content_resource->attribute( 'visibility' ) === 'relationship',
    'course content routes retain their protected access-mode visibility'
);

// Route resources come from the URL segments only: a body or query value
// that differs from the URL segment must not change which resource the
// policy layer checks. Genuine request fields keep the merged bag.
$route_request = static fn( array $url, array $merged ) => new class( $url, $merged ) {
    public function __construct( private array $url, private array $merged ) {}
    public function get_url_params(): array { return $this->url; }
    public function get_param( string $name ) { return $this->merged[ $name ] ?? null; }
};

$seen_course_ids = [];
$captured_course_repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => 8,
    'account_state'   => static fn() => 'approved',
    'capabilities'    => static fn() => [],
    'course'          => static function ( int $id ) use ( &$seen_course_ids ) {
        $seen_course_ids[] = $id;
        return [
            'exists'              => true,
            'instructor'          => false,
            'student'             => false,
            'overview_visibility' => 'public',
            'content_visibility'  => 'relationship',
            'visibility'          => 'relationship',
        ];
    },
] );
[ , $url_course_resource ] = $captured_course_repository->resolve(
    $route_request( [ 'id' => 91 ], [ 'id' => 6 ] ),
    $course_entry
);
phase2_repository_assert( $url_course_resource->id() === 91, 'a merged body course id must not override the URL course id' );
phase2_repository_assert( $seen_course_ids === [ 91 ], 'the course adapter must only be asked about the URL course' );

[ , $url_group_resource ] = $repository->resolve(
    $route_request( [ 'id' => 30 ], [ 'id' => 99 ] ),
    $group_search_entry
);
phase2_repository_assert( $url_group_resource->id() === 30, 'a merged body group id must not override the URL group id' );
phase2_repository_assert(
    $url_group_resource->attribute( 'visibility' ) === 'private',
    'the URL group resolves with its own facts, not the body group missing facts'
);

[ , $url_activity_resource ] = $repository->resolve(
    $route_request( [ 'id' => 42 ], [ 'id' => 41 ] ),
    $entry
);
phase2_repository_assert( $url_activity_resource->id() === 42, 'a merged body activity id must not override the URL activity id' );

$slug_repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn() => 8,
    'account_state'   => static fn() => 'approved',
    'capabilities'    => static fn() => [],
    'member_by_slug'  => static fn( string $slug ) => $slug === 'someone' ? [ 'id' => 7, 'state' => 'approved' ] : null,
] );
[ , $url_member_resource ] = $slug_repository->resolve(
    $route_request( [ 'slug' => 'someone' ], [ 'slug' => 'me' ] ),
    $member_entry
);
phase2_repository_assert( $url_member_resource->id() === 7, 'a merged body slug must not override the URL slug' );

[ $sender, $destination ] = $message_repository->resolve(
    $route_request( [], [ 'id' => 55, 'message' => 'Hello' ] ),
    $send_entry
);
phase2_repository_assert(
    $destination->type() === 'thread' && $destination->id() === 55,
    'a request_thread resolver still reads its conversation id from the request body'
);

echo 'Phase 2 policy repository tests passed (' . (int) $GLOBALS['phase2_repository_passes'] . " assertions).\n";
