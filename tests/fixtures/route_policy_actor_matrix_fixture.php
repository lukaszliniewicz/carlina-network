<?php

/**
 * Stand-ins and rendering for the route policy actor matrix.
 *
 * Every inventory route and method is resolved by the real IARF_Policy_Repository, with the
 * readers it calls replaced by the stand-ins below, and decided by the real IARF_Policy_Kernel.
 * The people and resources form one canonical world: the private group 1001 and its parent group
 * 1002, with a course, a meeting, a topic and owned records about 1001. A route
 * placeholder takes a canonical value: 1001 for an id, 1002 for a parent id, 33 for a user id, and a
 * word for anything else.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$route_policy_matrix_security = dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/security/';
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-route-policy-inventory.php',
] as $route_policy_matrix_file ) {
    require_once $route_policy_matrix_security . $route_policy_matrix_file;
}

/**
 * The thirteen actors, in column order. The letter is the column's code in the matrix.
 *
 * @return array<string,array{label:string,user:int}>
 */
function route_policy_actor_matrix_actors(): array {
    return [
        'V' => [ 'label' => 'visitor', 'user' => 0 ],
        'U' => [ 'label' => 'unapproved account', 'user' => 31 ],
        'M' => [ 'label' => 'member without relation', 'user' => 32 ],
        'G' => [ 'label' => 'group member', 'user' => 33 ],
        'R' => [ 'label' => 'group moderator', 'user' => 34 ],
        'A' => [ 'label' => 'group administrator', 'user' => 35 ],
        'P' => [ 'label' => 'parent-group administrator', 'user' => 36 ],
        'O' => [ 'label' => 'owner of the resource', 'user' => 37 ],
        'T' => [ 'label' => 'topic guest or meeting participant', 'user' => 38 ],
        'C' => [ 'label' => 'course author', 'user' => 39 ],
        'S' => [ 'label' => 'course staff', 'user' => 40 ],
        'E' => [ 'label' => 'WordPress Editor', 'user' => 41 ],
        'X' => [ 'label' => 'administrator', 'user' => 42 ],
    ];
}

/**
 * The canonical group facts, as the repository's group reader reports them to the viewer. A
 * moderator is an administrator here, as the default group reader reports it.
 */
function route_policy_actor_matrix_groups(): array {
    return [
        1001 => [ 'visibility' => 'private', 'members' => [ 33, 34, 35 ], 'admins' => [ 35 ], 'mods' => [ 34 ] ],
        1002 => [ 'visibility' => 'private', 'members' => [ 36 ], 'admins' => [ 36 ], 'mods' => [] ],
    ];
}

function route_policy_actor_matrix_group( int $group_id, int $user_id ): array {
    $group = route_policy_actor_matrix_groups()[ $group_id ] ?? null;
    if ( $group === null ) {
        return [ 'exists' => false ];
    }

    return [
        'exists'     => true,
        'visibility' => $group['visibility'],
        'member'     => in_array( $user_id, $group['members'], true ),
        'admin'      => in_array( $user_id, $group['admins'], true ) || in_array( $user_id, $group['mods'], true ),
        'is_invited' => false,
    ];
}

/**
 * Facts for a record owned by actor 37 in group 1001, such as an event, a roster or a poll.
 */
function route_policy_actor_matrix_owned( int $id ): ?array {
    if ( $id !== 1001 ) {
        return null;
    }

    return [
        'exists'                          => true,
        'owner_id'                        => 37,
        'group_id'                        => 1001,
        'visibility'                      => 'private',
        'linked_meeting_id'               => 0,
        'linked_meeting_valid'            => false,
        'linked_meeting_bidirectional'    => false,
        'linked_meeting_participant'      => false,
    ];
}

/**
 * The course 1001: members read it, its author manages it, and its staff read it.
 */
function route_policy_actor_matrix_course( int $user_id ): array {
    return [
        'id'                  => 1001,
        'exists'              => true,
        'visibility'          => 'member',
        'overview_visibility' => 'member',
        'content_visibility'  => 'member',
        'enrollable'          => true,
        'instructor'          => $user_id === 39,
        'student'             => false,
        'staff_reader'        => $user_id === 40,
        'draft_preview'       => false,
    ];
}

/**
 * The readers the repository calls, for one viewer. Any id outside the canonical world is missing.
 */
function route_policy_actor_matrix_adapters( int $user_id ): array {
    return [
        'current_user_id'    => static fn(): int => $user_id,
        'account_state'      => static fn( int $id ): string => $id === 31 ? 'pending' : 'approved',
        'capabilities'       => static function ( int $id ): array {
            return match ( $id ) {
                41 => [ 'edit_posts' ],
                42 => [ 'manage_options', 'bp_moderate' ],
                default => [],
            };
        },
        'group'              => static fn( int $group_id, int $id ): array => route_policy_actor_matrix_group( $group_id, $id ),
        'group_topic_access' => static fn( int $group_id, int $id ): string => $group_id === 1001 && $id === 38 ? 'topic_guest' : 'none',
        'group_page'         => static fn( int $page_id ): ?array => $page_id === 1001 ? [ 'group_id' => 1001 ] : null,
        'group_invite'       => static fn( int $invite_id ): ?array => $invite_id === 1001 ? [ 'group_id' => 1001, 'user_id' => 32 ] : null,
        'activity'           => static fn( int $activity_id ): ?array => $activity_id === 1001
            ? [ 'exists' => true, 'owner_id' => 37, 'group_id' => 1001, 'visibility' => 'private' ]
            : null,
        'thread'             => static fn( int $thread_id ): ?array => $thread_id === 1001
            ? [ 'exists' => true, 'participants' => [ 37 ] ]
            : null,
        'message'            => static fn( int $message_id ): ?array => $message_id === 1001 ? [ 'thread_id' => 1001, 'owner_id' => 37 ] : null,
        'work_entry'         => static fn( int $entry_id ): ?array => $entry_id === 1001 ? [ 'exists' => true, 'owner_id' => 37 ] : null,
        'roster'             => static fn( int $id ): ?array => route_policy_actor_matrix_owned( $id ),
        'roster_item'        => static fn( int $id ): ?array => route_policy_actor_matrix_owned( $id ),
        'calendar_event'     => static fn( int $id ): ?array => route_policy_actor_matrix_owned( $id ),
        'poll'               => static fn( int $id ): ?array => route_policy_actor_matrix_owned( $id ),
        'meeting'            => static fn( int $meeting_id, int $id ): ?array => $meeting_id === 1001
            ? [ 'exists' => true, 'group_id' => 1001, 'participant_status' => $id === 38 ? 'invited' : '' ]
            : null,
        'course'             => static fn( int $course_id, int $id ): ?array => $course_id === 1001
            ? route_policy_actor_matrix_course( $id )
            : null,
        'course_by_slug'     => static fn( string $slug, int $id ): ?array => route_policy_actor_matrix_course( $id ),
        'member_by_slug'     => static fn( string $slug ): ?array => [ 'id' => 32, 'state' => 'approved' ],
    ];
}

/**
 * Replace each route placeholder with its canonical value. Returns the concrete path and the
 * URL parameters the request carries.
 *
 * @return array{0:string,1:array<string,int|string>}
 */
function route_policy_actor_matrix_concrete( string $path ): array {
    $params = [];
    $concrete = preg_replace_callback(
        '/\(\?P<([a-zA-Z_]+)>((?:[^()]|\([^()]*\))*)\)/',
        static function ( array $match ) use ( &$params ): string {
            $name = $match[1];
            if ( $name === 'parent_id' ) {
                $value = 1002;
            } elseif ( $name === 'user_id' ) {
                $value = 33;
            } elseif ( str_contains( $match[2], '\d' ) ) {
                $value = 1001;
            } else {
                $value = 'sample';
            }
            $params[ $name ] = $value;
            return (string) $value;
        },
        $path
    );

    return [ $concrete ?? $path, $params ];
}

/**
 * The request as the enforcer reads it: URL parameters only.
 */
function route_policy_actor_matrix_request( array $url_params ): object {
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

/**
 * The matrix lines for one inventory: one per record and method, as "mask METHOD path action".
 *
 * @return array<int,string>
 */
function route_policy_actor_matrix_admits( array $entry, int $user_id, array $url_params ): bool {
    $repository = new IARF_Policy_Repository( route_policy_actor_matrix_adapters( $user_id ) );
    [ $access, $resource ] = $repository->resolve( route_policy_actor_matrix_request( $url_params ), $entry );

    return ( new IARF_Policy_Kernel() )->decide( $access, $resource, (string) $entry['action'] )->is_allowed();
}

function route_policy_actor_matrix_lines( IARF_Route_Policy_Inventory $inventory ): array {
    $actors = route_policy_actor_matrix_actors();
    $rows = [];

    foreach ( $inventory->entries() as $entry ) {
        $path = (string) $entry['path'];
        [ $concrete, $url_params ] = route_policy_actor_matrix_concrete( $path );

        $mask = '';
        foreach ( $actors as $code => $actor ) {
            $mask .= route_policy_actor_matrix_admits( $entry, $actor['user'], $url_params ) ? $code : '.';
        }

        foreach ( $entry['methods'] as $method ) {
            $rows[] = [ $path, (string) $method, sprintf( '%s %s %s %s', $mask, $method, $path, $entry['action'] ), $concrete ];
        }
    }

    usort( $rows, static fn( array $a, array $b ): int => [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ] );

    return array_map( static fn( array $row ): string => $row[2], $rows );
}

/**
 * The whole golden file: a header that names the columns, then the matrix lines.
 */
function route_policy_actor_matrix_render( IARF_Route_Policy_Inventory $inventory ): string {
    $columns = [];
    foreach ( route_policy_actor_matrix_actors() as $code => $actor ) {
        $columns[] = $code . ' ' . $actor['label'];
    }

    $header = [
        '# Route policy actor matrix. Generated by ops/build-route-policy-actor-matrix.php from the reviewed',
        '# inventory, the policy kernel and the stand-ins in tests/fixtures/route_policy_actor_matrix_fixture.php.',
        '# Do not edit by hand. Policy version ' . $inventory->policy_version() . '.',
        '# Columns, left to right: ' . implode( '; ', $columns ) . '.',
        '# A letter means the kernel lets that actor through the route and method; a dot means it does not.',
        '# Lines are sorted by route path, then method.',
    ];

    return implode( "\n", array_merge( $header, route_policy_actor_matrix_lines( $inventory ) ) ) . "\n";
}
