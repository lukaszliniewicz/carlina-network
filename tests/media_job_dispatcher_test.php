<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_test_meta'] = [];
$GLOBALS['iarf_test_group_meta'] = [];
$GLOBALS['iarf_test_user_meta'] = [];
$GLOBALS['iarf_test_actions'] = [];
$GLOBALS['iarf_test_derivative_result'] = [ 'status' => 'failed' ];
$GLOBALS['iarf_test_artifact_state'] = [];

function add_action() {}
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function update_post_meta( $id, $key, $value ) { $GLOBALS['iarf_test_meta'][(int) $id][ $key ] = $value; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['iarf_test_meta'][(int) $id][ $key ] ?? ''; }
function delete_post_meta( $id, $key ) { unset( $GLOBALS['iarf_test_meta'][(int) $id][ $key ] ); }
function wp_next_scheduled() { return false; }
function wp_schedule_single_event() { return true; }
function wp_unschedule_event() { return true; }
function groups_update_groupmeta( $id, $key, $value ) { $GLOBALS['iarf_test_group_meta'][(int) $id][ $key ] = $value; }
function groups_get_groupmeta( $id, $key, $single = false ) { return $GLOBALS['iarf_test_group_meta'][(int) $id][ $key ] ?? ''; }
function groups_delete_groupmeta( $id, $key ) { unset( $GLOBALS['iarf_test_group_meta'][(int) $id][ $key ] ); }
function update_user_meta( $id, $key, $value ) { $GLOBALS['iarf_test_user_meta'][(int) $id][ $key ] = $value; }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['iarf_test_user_meta'][(int) $id][ $key ] ?? ''; }
function delete_user_meta( $id, $key ) { unset( $GLOBALS['iarf_test_user_meta'][(int) $id][ $key ] ); }

function as_has_scheduled_action( $hook, $args, $group ) {
    foreach ( $GLOBALS['iarf_test_actions'] as $action ) {
        if ( $action['hook'] === $hook && $action['args'] === $args && $action['group'] === $group ) return true;
    }
    return false;
}

function as_schedule_single_action( $timestamp, $hook, $args, $group, $unique ) {
    $GLOBALS['iarf_test_actions'][] = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
    return count( $GLOBALS['iarf_test_actions'] );
}

function as_unschedule_all_actions( $hook, $args, $group ) {
    $GLOBALS['iarf_test_actions'] = array_values( array_filter( $GLOBALS['iarf_test_actions'], static function( $action ) use ( $hook, $args, $group ) {
        return ! ( $action['hook'] === $hook && $action['args'] === $args && $action['group'] === $group );
    } ) );
}

class IARF_Media_Derivative_Service {
    public static function process_attachment_job( $attachment_id, $reason, $attempt ) {
        $GLOBALS['iarf_test_last_job'] = compact( 'attachment_id', 'reason', 'attempt' );
        return $GLOBALS['iarf_test_derivative_result'];
    }
}

class IARF_Group_Avatar_Derivative_Service {
    const GROUPMETA_JOB_ATTEMPT = 'group_attempt';
    const GROUPMETA_JOB_REASON = 'group_reason';

    public static function process_group_avatar_job( $group_id, $reason, $attempt ) {
        $GLOBALS['iarf_test_last_group_job'] = compact( 'group_id', 'reason', 'attempt' );
        return $GLOBALS['iarf_test_derivative_result'];
    }
}

class IARF_User_Avatar_Media_Service {
    const META_JOB_ATTEMPT = 'user_attempt';
    const META_JOB_REASON = 'user_reason';

    public static function process_user_avatar_job( $user_id, $reason, $attempt ) {
        $GLOBALS['iarf_test_last_user_job'] = compact( 'user_id', 'reason', 'attempt' );
        return $GLOBALS['iarf_test_derivative_result'];
    }
}

class IARF_Meetings_Service {
    public static function set_artifact_job_state( $id, $attempt, $reason ) { $GLOBALS['iarf_test_artifact_state'][(int) $id] = compact( 'attempt', 'reason' ); }
    public static function get_artifact_job_state( $id ) { return $GLOBALS['iarf_test_artifact_state'][(int) $id] ?? [ 'attempt' => 0, 'reason' => '' ]; }
    public static function clear_artifact_job_state( $id ) { $GLOBALS['iarf_test_artifact_state'][(int) $id] = [ 'attempt' => 0, 'reason' => '' ]; }
    public static function process_artifact_job( $artifact_id, $reason, $attempt ) {
        $GLOBALS['iarf_test_last_artifact_job'] = compact( 'artifact_id', 'reason', 'attempt' );
        return $GLOBALS['iarf_test_derivative_result'];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-job-dispatcher.php';

function assert_job( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media job dispatcher test failed: {$message}\n" );
        exit( 1 );
    }
}

assert_job( IARF_Media_Job_Dispatcher::schedule_media_derivative( 71, 'uploaded' ), 'the first derivative action must be scheduled' );
assert_job( count( $GLOBALS['iarf_test_actions'] ) === 1 && $GLOBALS['iarf_test_actions'][0]['unique'] === false, 'one entity-scoped initial action must exist' );
update_post_meta( 71, IARF_Media_Job_Dispatcher::META_ATTEMPT, 3 );
update_post_meta( 71, IARF_Media_Job_Dispatcher::META_REASON, 'retry_uploaded' );
assert_job( ! IARF_Media_Job_Dispatcher::schedule_media_derivative( 71, 'uploaded' ), 'a duplicate pending action must be suppressed' );
assert_job( get_post_meta( 71, IARF_Media_Job_Dispatcher::META_ATTEMPT, true ) === 3, 'a duplicate event must not reset pending retry state' );
update_post_meta( 71, IARF_Media_Job_Dispatcher::META_ATTEMPT, 0 );
update_post_meta( 71, IARF_Media_Job_Dispatcher::META_REASON, 'uploaded' );

IARF_Media_Job_Dispatcher::process_media_derivative( 71 );
assert_job( $GLOBALS['iarf_test_last_job']['attachment_id'] === 71, 'the worker must process the intended attachment' );
assert_job( $GLOBALS['iarf_test_last_job']['attempt'] === 0, 'the first worker attempt must be recorded' );
assert_job( get_post_meta( 71, IARF_Media_Job_Dispatcher::META_ATTEMPT, true ) === 1, 'a failed action must persist its retry attempt' );
assert_job( count( $GLOBALS['iarf_test_actions'] ) === 2 && $GLOBALS['iarf_test_actions'][1]['unique'] === false, 'a retry must be scheduled even while the current action is running' );

$GLOBALS['iarf_test_derivative_result'] = [ 'status' => 'ready' ];
IARF_Media_Job_Dispatcher::process_media_derivative( 71 );
assert_job( get_post_meta( 71, IARF_Media_Job_Dispatcher::META_ATTEMPT, true ) === '', 'successful work must clear retry state' );

IARF_Media_Job_Dispatcher::cancel_media_derivative( 71 );
assert_job( count( $GLOBALS['iarf_test_actions'] ) === 0, 'attachment deletion must cancel only that attachment actions' );

$GLOBALS['iarf_test_derivative_result'] = [ 'status' => 'failed' ];
assert_job( IARF_Media_Job_Dispatcher::schedule_group_avatar( 12, 'avatar_changed' ), 'a group avatar action must be scheduled' );
IARF_Media_Job_Dispatcher::process_group_avatar( 12 );
assert_job( $GLOBALS['iarf_test_last_group_job']['group_id'] === 12, 'the group avatar worker must process the intended group' );
assert_job( groups_get_groupmeta( 12, IARF_Group_Avatar_Derivative_Service::GROUPMETA_JOB_ATTEMPT, true ) === 1, 'a failed group avatar action must persist its retry attempt' );
IARF_Media_Job_Dispatcher::cancel_group_avatar( 12 );
assert_job( count( $GLOBALS['iarf_test_actions'] ) === 0, 'group avatar deletion must cancel its pending actions' );

assert_job( IARF_Media_Job_Dispatcher::schedule_user_avatar( 31, 'avatar_uploaded' ), 'a user avatar action must be scheduled' );
IARF_Media_Job_Dispatcher::process_user_avatar( 31 );
assert_job( $GLOBALS['iarf_test_last_user_job']['user_id'] === 31, 'the user avatar worker must process the intended user' );
assert_job( get_user_meta( 31, IARF_User_Avatar_Media_Service::META_JOB_ATTEMPT, true ) === 1, 'a failed user avatar action must persist its retry attempt' );
IARF_Media_Job_Dispatcher::cancel_user_avatar( 31 );
assert_job( count( $GLOBALS['iarf_test_actions'] ) === 0, 'user avatar deletion must cancel its pending actions' );

assert_job( IARF_Media_Job_Dispatcher::schedule_meeting_artifact( 44, 'uploaded' ), 'a meeting artifact action must be scheduled' );
IARF_Media_Job_Dispatcher::process_meeting_artifact( 44 );
assert_job( $GLOBALS['iarf_test_last_artifact_job']['artifact_id'] === 44, 'the meeting artifact worker must process the intended artifact' );
assert_job( IARF_Meetings_Service::get_artifact_job_state( 44 )['attempt'] === 1, 'a failed meeting artifact action must persist its retry attempt' );
IARF_Media_Job_Dispatcher::cancel_meeting_artifact( 44 );
assert_job( count( $GLOBALS['iarf_test_actions'] ) === 0, 'meeting artifact deletion must cancel its pending actions' );

echo "Media job dispatcher test passed.\n";
