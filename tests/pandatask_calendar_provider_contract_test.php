<?php

define( 'ABSPATH', __DIR__ );

$GLOBALS['pandatask_calendar_hooks'] = array();
$GLOBALS['pandatask_calendar_tasks'] = array();

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['pandatask_calendar_hooks'][ $hook ][] = $callback;
}
function do_action( $hook, ...$args ) {
    foreach ( $GLOBALS['pandatask_calendar_hooks'][ $hook ] ?? array() as $callback ) call_user_func_array( $callback, $args );
}
function apply_filters( $hook, $value ) { return $value; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_timezone_string() { return $GLOBALS['pandatask_calendar_timezone'] ?? 'Europe/Warsaw'; }
function esc_url_raw( $value ) { return (string) $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_trim_words( $value, $count ) { return (string) $value; }
function is_wp_error( $value ) { return false; }

$range_method = in_array( '--legacy', $argv, true ) ? '' : <<<'PHP'
    public function getCalendarTasksForUser( ...$args ) {
        $GLOBALS['pandatask_calendar_range_args'] = $args;
        return $GLOBALS['pandatask_calendar_tasks'];
    }
PHP;
$service_class = <<<'PHP'
namespace Pandatask\Application\Task;
final class TaskService {
    public function getTasksForUserAcrossBoards( ...$args ) {
        $GLOBALS['pandatask_calendar_service_args'] = $args;
        return $GLOBALS['pandatask_calendar_tasks'];
    }
RANGE_METHOD
}
PHP;
eval( str_replace( 'RANGE_METHOD', $range_method, $service_class ) );

eval( <<<'PHP'
namespace Pandatask\Infrastructure\Notifications;
final class TaskBoardUrlResolver {
    public static function resolve( $board_name, $task_id = 0 ) {
        return 'https://network.example.test/tasks/' . (int) $task_id;
    }
}
PHP );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-task-provider-registry.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandatask-calendar-provider.php';

function pandatask_calendar_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "PandaTask calendar provider failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['pandatask_calendar_tasks'] = array(
    (object) array(
        'id' => 41,
        'name' => 'Prepare workshop outline',
        'description' => '<p>Draft the facilitation plan.</p>',
        'deadline' => '2026-09-12',
        'status' => 'pending',
        'board_name' => 'user_7',
    ),
    (object) array(
        'id' => 42,
        'name' => 'Already complete',
        'description' => '',
        'deadline' => '2026-09-13',
        'status' => 'done',
        'board_name' => 'user_7',
    ),
    (object) array(
        'id' => 43,
        'name' => 'Outside range',
        'description' => '',
        'deadline' => '2026-10-13',
        'status' => 'in-progress',
        'board_name' => 'group_9',
    ),
);

IARF_Pandatask_Calendar_Provider::register_hooks();
$capabilities = IARF_Personal_Calendar_Task_Provider_Registry::capabilities();
$rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, '2026-09-01 00:00:00', '2026-10-01 00:00:00' );

pandatask_calendar_assert( true === $capabilities['available'] && array( 'pandatask' ) === $capabilities['providers'], 'PandaTask registers only when its task service is available' );
pandatask_calendar_assert( 1 === count( $rows ), 'only open actor-authorized tasks in the requested range are projected' );
pandatask_calendar_assert( 'task:pandatask:41' === $rows[0]['id'] && true === $rows[0]['all_day'], 'deadline identity and all-day semantics are stable' );
pandatask_calendar_assert( 'https://network.example.test/tasks/41' === $rows[0]['action_url'], 'task rows link through PandaTask ownership' );
if ( in_array( '--legacy', $argv, true ) ) {
    pandatask_calendar_assert( 7 === $GLOBALS['pandatask_calendar_service_args'][0] && 'pending_in-progress' === $GLOBALS['pandatask_calendar_service_args'][4], 'Legacy PandaTask retains its actor-scoped open-task query' );
} else {
    pandatask_calendar_assert( array( 7, '2026-09-01', '2026-10-02' ) === $GLOBALS['pandatask_calendar_range_args'], 'PandaTask receives the site-local all-day date envelope, including the partial upper day' );
}
$rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, '2026-09-12 10:00:00', '2026-09-12 11:00:00' );
pandatask_calendar_assert( 1 === count( $rows ) && 'task:pandatask:41' === $rows[0]['id'], 'A partial-day range includes an overlapping all-day task' );
$GLOBALS['pandatask_calendar_tasks'][] = (object) array( 'id' => 44, 'name' => 'Upper day', 'deadline' => '2026-09-13', 'status' => 'pending', 'board_name' => 'user_7' );
$rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, '2026-09-12 10:00:00', '2026-09-12 22:00:00' );
pandatask_calendar_assert( 1 === count( $rows ), 'An exact local-midnight upper boundary excludes that day' );
$rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, '2026-09-12 10:00:00', '2026-09-12 23:00:00' );
pandatask_calendar_assert( 2 === count( $rows ), 'A partial upper day is admitted and normalized by the registry' );
foreach ( array( array( '2026-03-29', '2026-03-30', '2026-03-28 23:00:00', '2026-03-29 22:00:00' ), array( '2026-10-25', '2026-10-26', '2026-10-24 22:00:00', '2026-10-25 23:00:00' ) ) as $case ) {
    $GLOBALS['pandatask_calendar_tasks'] = array( (object) array( 'id' => 51, 'name' => 'DST day', 'deadline' => $case[0], 'status' => 'pending' ), (object) array( 'id' => 52, 'name' => 'Next day', 'deadline' => $case[1], 'status' => 'pending' ) );
    $rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 7, $case[2], $case[3] );
    pandatask_calendar_assert( 1 === count( $rows ) && 'task:pandatask:51' === $rows[0]['id'], 'Site timezone boundaries preserve 23- and 25-hour DST days' );
}
pandatask_calendar_assert( array() === IARF_Pandatask_Calendar_Provider::list_deadlines( 7, '2026-10-01 00:00:00', '2026-09-01 00:00:00' ), 'Reversed ranges fail before service reads' );

echo "PandaTask calendar provider tests passed.\n";
