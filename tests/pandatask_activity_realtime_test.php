<?php

define( 'ABSPATH', __DIR__ );

$GLOBALS['pandatask_realtime_actions'] = [];
$GLOBALS['pandatask_realtime_events'] = [];
$GLOBALS['pandatask_realtime_member_args'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['pandatask_realtime_actions'][] = [ $hook, $callback, $priority, $accepted_args ];
}

function groups_get_group_members( $args ) {
    $GLOBALS['pandatask_realtime_member_args'][] = $args;
    return [
        'members' => [
            (object) [ 'ID' => 12 ],
            (object) [ 'ID' => 8 ],
            (object) [ 'ID' => 12 ],
        ],
    ];
}

function iarf_publish_socket_event( $type, $data ) {
    $GLOBALS['pandatask_realtime_events'][] = [ 'type' => $type, 'data' => $data ];
    return true;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/pandatask-activity.php';

function pandatask_realtime_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, $message . "\n" );
        exit( 1 );
    }
}

pandatask_realtime_assert(
    $GLOBALS['pandatask_realtime_actions'] === [
        [ 'pandatask_board_activity_projected', 'iarf_pandatask_board_activity_realtime_publish', 10, 7 ],
    ],
    'Pandatask board projection hook is not registered with the expected contract'
);

$board_result = iarf_pandatask_board_activity_realtime_publish(
    601,
    'group_10',
    10,
    'task_completed',
    true,
    8,
    243
);
pandatask_realtime_assert( true === $board_result, 'valid board projection did not publish' );
pandatask_realtime_assert( count( $GLOBALS['pandatask_realtime_events'] ) === 1, 'board projection did not publish exactly once' );
pandatask_realtime_assert(
    isset( $GLOBALS['pandatask_realtime_member_args'][0]['exclude_admins_mods'] )
    && false === $GLOBALS['pandatask_realtime_member_args'][0]['exclude_admins_mods'],
    'group recipient lookup excluded admins/moderators'
);

$event = $GLOBALS['pandatask_realtime_events'][0];
pandatask_realtime_assert( $event['type'] === 'task_board_activity_changed', 'wrong board realtime event type' );
pandatask_realtime_assert( $event['data']['activity_id'] === 601, 'board activity ID missing from realtime event' );
pandatask_realtime_assert( $event['data']['group_id'] === 10, 'group ID missing from board realtime event' );
pandatask_realtime_assert( $event['data']['change'] === 'task_completed', 'semantic board change missing from realtime event' );
pandatask_realtime_assert( $event['data']['recipients'] === [ 8, 12 ], 'group recipients were not deduplicated and sorted' );
pandatask_realtime_assert( ! isset( $event['data']['task_id'], $event['data']['task'], $event['data']['name'], $event['data']['content'] ), 'task presentation data leaked into board realtime event' );

pandatask_realtime_assert(
    false === iarf_pandatask_board_activity_realtime_publish( 601, 'group_9', 10, 'task_completed', true, 8, 243 ),
    'mismatched board/group target did not fail closed'
);

pandatask_realtime_assert(
    false === iarf_pandatask_board_activity_realtime_publish( 601, 'group_10', 10, 'unexpected', true, 8, 243 ),
    'unknown board event did not fail closed'
);

echo "Pandatask activity realtime test passed.\n";
