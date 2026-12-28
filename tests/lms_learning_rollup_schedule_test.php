<?php

declare(strict_types=1);

// Learning summaries are recomputed by queued jobs. Two learners who finish something within the
// same few seconds must both get theirs, and one learner's burst of events must queue one job.
// The stand-in for Action Scheduler follows the real one: its unique flag compares hook and group
// of waiting and running jobs and ignores the arguments.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['jobs'] = [];
$GLOBALS['checks'] = 0;

function check( bool $condition, string $message ): void {
    $GLOBALS['checks']++;
    if ( $condition ) return;
    fwrite( STDERR, "Learning rollup schedule check failed: {$message}\n" );
    exit( 1 );
}

function add_action() {}
function absint( $value ) { return abs( (int) $value ); }

function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '', $unique = false ) {
    if ( $unique ) {
        foreach ( $GLOBALS['jobs'] as $job ) {
            if ( $job['hook'] === $hook && $job['group'] === $group ) return 0;
        }
    }
    $GLOBALS['jobs'][] = [ 'hook' => $hook, 'args' => $args, 'group' => $group, 'status' => 'pending', 'delay' => $timestamp - time() ];
    return count( $GLOBALS['jobs'] );
}

function as_get_scheduled_actions( $query, $format ) {
    check( 'ids' === $format, 'the queue is asked for ids only' );
    return array_keys( array_filter( $GLOBALS['jobs'], static fn( $job ) =>
        $job['hook'] === $query['hook'] && $job['args'] === $query['args']
        && $job['group'] === $query['group'] && $job['status'] === $query['status'] ) );
}

final class IARF_LMS_Learning_Feature_Gate {
    public static function enabled( $feature, $course_id ) { return true; }
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
$delivery = (string) file_get_contents( $root . '/notifications/delivery.php' );
$start = strpos( $delivery, 'function iarf_notification_schedule_action(' );
check( false !== $start, 'the shared scheduling function is found' );
eval( substr( $delivery, $start, strpos( $delivery, "\n}\n", $start ) - $start + 3 ) );
require_once $root . '/lms/learning/class-learning-rollup-service.php';

function jobs_of( string $hook ): array {
    return array_values( array_filter( $GLOBALS['jobs'], static fn( $job ) => $job['hook'] === $hook ) );
}

$participant = 'iarf_lms_recompute_participant_rollup';
$daily = 'iarf_lms_recompute_course_daily_rollup';

IARF_LMS_Learning_Rollup_Service::enqueue( 7, 101, 11, [ '2026-12-25' ] );
IARF_LMS_Learning_Rollup_Service::enqueue( 7, 102, 12, [ '2026-12-25' ] );
check( [ [ 7, 101, 11, 0 ], [ 7, 102, 12, 0 ] ] === array_column( jobs_of( $participant ), 'args' ), 'two learners of one course each get a job' );
check( [ [ 7, '2026-12-25', 0 ] ] === array_column( jobs_of( $daily ), 'args' ), 'the course and day are summed up once for both' );

IARF_LMS_Learning_Rollup_Service::enqueue( 7, 101, 11, [ '2026-12-25' ] );
check( 2 === count( jobs_of( $participant ) ), 'more events of the same learner wait for the job already queued' );

IARF_LMS_Learning_Rollup_Service::enqueue( 8, 201, 11, [ '2026-12-24', '2026-12-25' ] );
check( 3 === count( jobs_of( $participant ) ) && 3 === count( jobs_of( $daily ) ), 'another course and another day are not held back' );

// A job that is running has read its rows already, so an event that arrives now needs a job of its own.
foreach ( $GLOBALS['jobs'] as &$job ) $job['status'] = 'in-progress';
unset( $job );
IARF_LMS_Learning_Rollup_Service::enqueue( 7, 101, 11, [ '2026-12-25' ] );
check( 4 === count( jobs_of( $participant ) ), 'an event during a run is summed up by a later run' );

echo "Learning rollup schedule: {$GLOBALS['checks']} checks passed.\n";
