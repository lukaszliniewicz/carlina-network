<?php

/**
 * The poll route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_polls_test.php
 *
 * Family "polls": the scheduler poll routes (iarf-polls/v1), the activity poll routes and the group poll list. The
 * group poll list is checked by the real IARF_Polls_Controller::check_group_access over the matrix's group world.
 * The other poll routes are decided in the handler: they admit signed-in accounts or everyone, and the poll service
 * decides. The rules are in tests/fixtures/route_policy_callback_agreement_support.php; the list is in
 * tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-access.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-polls-controller.php';

function get_current_user_id() {
    return (int) $GLOBALS['route_policy_callback_user'];
}

function is_user_logged_in() {
    return (int) $GLOBALS['route_policy_callback_user'] > 0;
}

// A single site's super administrator is one who may delete users, as WordPress reports it: the site administrator.
function is_super_admin( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    return (int) $user_id === 42;
}

function current_user_can( $capability ) {
    return $capability === 'manage_options' && (int) $GLOBALS['route_policy_callback_user'] === 42;
}

function groups_is_user_member( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['members'] ?? [], true );
}

function groups_is_user_admin( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['admins'] ?? [], true );
}

function groups_is_user_mod( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['mods'] ?? [], true );
}

function groups_get_group( $args ) {
    $group_id = (int) ( $args['group_id'] ?? 0 );
    $group = route_policy_actor_matrix_groups()[ $group_id ] ?? null;
    return $group === null ? false : (object) [ 'id' => $group_id, 'status' => $group['visibility'] ];
}

function groups_get_groupmeta( $group_id, $key = '', $single = true ) {
    return '';
}

$polls = ( new ReflectionClass( 'IARF_Polls_Controller' ) )->newInstanceWithoutConstructor();

route_policy_agreement_run(
    'polls',
    static fn( array $entry ): bool => $entry['path'] !== '/iarf-polls/v1'
        && ( str_starts_with( (string) $entry['callback'], 'IARF_Polls_Controller::' )
            || str_starts_with( (string) $entry['path'], '/iarf-polls/v1/' )
            || str_starts_with( (string) $entry['path'], '/iarf/v1/activity-polls/' ) ),
    [
        'IARF_Polls_Controller::check_group_access' => static fn( object $request ) => $polls->check_group_access( $request ),
    ],
    // The closures of the scheduler poll and activity poll registrations, each `function () { return is_user_logged_in(); }`
    // (inc/api/class-polls-controller.php, the routes registered from line 22 on).
    [
        'POST /iarf-polls/v1/polls',
        'DELETE /iarf-polls/v1/polls/(?P<id>\d+)',
        'PATCH /iarf-polls/v1/polls/(?P<id>\d+)',
        'PUT /iarf-polls/v1/polls/(?P<id>\d+)',
        'POST /iarf-polls/v1/polls/(?P<id>\d+)/call-date',
        'POST /iarf-polls/v1/polls/(?P<id>\d+)/reschedule',
        'DELETE /iarf-polls/v1/polls/(?P<id>\d+)/responses/(?P<response_id>\d+)',
        'POST /iarf/v1/activity-polls/vote',
    ]
);
