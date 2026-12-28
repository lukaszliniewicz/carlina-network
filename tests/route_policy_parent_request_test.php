<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$root = dirname( __DIR__ );
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-route-policy-inventory.php',
] as $file ) {
    require $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}

function parent_request_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

/**
 * Subgroup 1001 with a parent 1002, and an unrelated group 1003.
 *
 * Actor 7 administers only the parent, 8 only the subgroup, 9 is a member of the subgroup,
 * 11 a member of the parent, 12 a pending account that administers the parent, 13 is a site
 * administrator and 14 administers only the unrelated group.
 */
function parent_request_groups( string $subgroup_visibility ): array {
    return [
        1001 => [ 'exists' => true, 'visibility' => $subgroup_visibility, 'members' => [ 9 ], 'admins' => [ 8 ], 'invited' => [] ],
        1002 => [ 'exists' => true, 'visibility' => 'private', 'members' => [ 11 ], 'admins' => [ 7, 12 ], 'invited' => [] ],
        1003 => [ 'exists' => true, 'visibility' => 'private', 'members' => [], 'admins' => [ 14 ], 'invited' => [] ],
    ];
}

/**
 * Run the real repository and kernel for one request, as the enforcer does.
 */
function parent_request_decide( array $entry, object $request, int $actor_id, string $subgroup_visibility ): IARF_Policy_Decision {
    $groups = parent_request_groups( $subgroup_visibility );
    $repository = new IARF_Policy_Repository( [
        'current_user_id' => static fn(): int => $actor_id,
        'account_state'   => static fn( int $user_id ): string => $user_id === 12 ? 'pending' : 'approved',
        'capabilities'    => static fn( int $user_id ): array => $user_id === 13 ? [ 'manage_options' ] : [],
        'group'           => static fn( int $group_id ): array => $groups[ $group_id ] ?? [ 'exists' => false ],
    ] );
    [ $actor, $resource ] = $repository->resolve( $request, $entry );

    return ( new IARF_Policy_Kernel() )->decide( $actor, $resource, (string) $entry['action'] );
}

function parent_request_url_request( array $url_params ): object {
    return new class( $url_params ) {
        private array $params;

        public function __construct( array $params ) {
            $this->params = $params;
        }

        public function get_url_params(): array {
            return $this->params;
        }

        public function get_param( string $name ) {
            return $this->params[ $name ] ?? null;
        }
    };
}

$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);

// The three routes that a subgroup's parent link is approved, rejected or removed through.
$parent_link_routes = [
    [ 'POST', '/iarf/v1/groups/1001/parents/1002/approve', 'manage' ],
    [ 'POST', '/iarf/v1/groups/1001/parents/1002/reject', 'manage' ],
    [ 'DELETE', '/iarf/v1/groups/1001/parents/1002', 'delete' ],
];

// Whether the kernel lets each actor through the parent-link routes, whatever the subgroup's visibility.
$expected_for_parent_link = [
    0  => false, // visitor
    7  => true,  // administers the parent group only
    8  => true,  // administers the subgroup; the service then decides approve or remove
    9  => false, // member of the subgroup
    10 => false, // no relation to either group
    11 => false, // member of the parent group only
    12 => false, // pending account administering the parent group
    13 => true,  // site administrator
    14 => false, // administers an unrelated group
];

$checks = 0;
foreach ( [ 'public', 'private', 'hidden' ] as $subgroup_visibility ) {
    foreach ( $parent_link_routes as [ $method, $path, $action ] ) {
        $entry = $inventory->find( $method, $path );
        parent_request_assert( is_array( $entry ), "{$method} {$path} is registered in the inventory" );
        parent_request_assert(
            ( $entry['resource']['resolver'] ?? '' ) === 'group_parent:id,parent_id',
            "{$method} {$path} resolves the parent group as well as the subgroup"
        );
        parent_request_assert( $entry['action'] === $action, "{$method} {$path} keeps its declared action" );

        $request = parent_request_url_request( [ 'id' => 1001, 'parent_id' => 1002 ] );
        foreach ( $expected_for_parent_link as $actor_id => $expected ) {
            $decision = parent_request_decide( $entry, $request, $actor_id, $subgroup_visibility );
            parent_request_assert(
                $decision->is_allowed() === $expected,
                sprintf(
                    '%s %s (subgroup %s): actor %d expected %s, kernel said %s (%s)',
                    $method,
                    $path,
                    $subgroup_visibility,
                    $actor_id,
                    $expected ? 'allowed' : 'refused',
                    $decision->is_allowed() ? 'allowed' : 'refused',
                    $decision->reason()
                )
            );
            if ( $actor_id === 7 && $expected ) {
                parent_request_assert(
                    $decision->reason() === 'parent_group_admin',
                    "{$method} {$path}: the parent administrator is admitted as a parent group administrator"
                );
            }
            $checks++;
        }
    }
}

// The parent administrator gains these three routes and nothing else of the subgroup, which may be
// hidden and which they do not belong to.
$other_subgroup_routes = [
    [ 'GET', '/iarf/v1/groups/1001/settings' ],
    [ 'GET', '/iarf/v1/groups/1001/parents' ],
    [ 'POST', '/iarf/v1/groups/1001/settings' ],
    [ 'POST', '/iarf/v1/groups/1001/members/9/promote' ],
    [ 'DELETE', '/iarf/v1/groups/1001/members/9' ],
];
foreach ( [ 'hidden', 'private' ] as $subgroup_visibility ) {
    foreach ( $other_subgroup_routes as [ $method, $path ] ) {
        $entry = $inventory->find( $method, $path );
        parent_request_assert( is_array( $entry ), "{$method} {$path} is registered in the inventory" );
        parent_request_assert(
            ( $entry['resource']['resolver'] ?? '' ) === 'group:id',
            "{$method} {$path} still resolves the subgroup alone"
        );

        $request = parent_request_url_request( [ 'id' => 1001, 'parent_id' => 1002, 'user_id' => 9 ] );
        $decision = parent_request_decide( $entry, $request, 7, $subgroup_visibility );
        parent_request_assert(
            ! $decision->is_allowed(),
            "{$method} {$path} (subgroup {$subgroup_visibility}): the parent administrator is still refused"
        );
        $checks++;
    }
}

fwrite( STDOUT, "route policy parent-request checks passed: {$checks}\n" );
