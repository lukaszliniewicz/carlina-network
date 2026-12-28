<?php
/** Focused real-service regression for missing schedule activity persistence. */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );
$meetingActivityRoot = getenv( 'IARF_MEETING_ACTIVITY_TEST_ROOT' );
if ( ! is_string( $meetingActivityRoot ) || '' === $meetingActivityRoot ) $meetingActivityRoot = dirname( __DIR__ );
$meetingActivityRoot = realpath( $meetingActivityRoot ) ?: $meetingActivityRoot;
putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $meetingActivityRoot );
if ( ! defined( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY' ) ) define( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY', true );
require_once __DIR__ . '/meeting_creation_persistence_test.php';
if ( is_file( $meetingActivityRoot . '/wp-content/plugins/iarf-network/inc/services/class-meeting-activity-service.php' ) ) {
	require_once $meetingActivityRoot . '/wp-content/plugins/iarf-network/inc/services/class-meeting-activity-service.php';
}

function meeting_schedule_missing_activity_assert( bool $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( $message );
}
function meeting_schedule_missing_activity_trace_position( string $kind, ?string $purpose = null ): ?int {
	foreach ( $GLOBALS['meeting_creation_trace'] as $index => $event ) {
		if ( $kind !== ( $event['kind'] ?? '' ) ) continue;
		if ( null !== $purpose && $purpose !== ( $event['purpose'] ?? '' ) ) continue;
		return $index;
	}
	return null;
}

try {
	meeting_creation_reset();
	$meeting = meeting_creation_seed_meeting( [
		'id' => 41,
		'group_id' => 5,
		'title' => 'Planning meeting',
		'announcement' => '<p>Snapshot created when the date was called.</p>',
		'activity_id' => 0,
		'publish_activity' => 1,
		'notify_all' => 0,
	] );
	$meeting->completion_actor_user_id = 55;
	$service = new IARF_Meetings_Service();
	$method = new ReflectionMethod( IARF_Meetings_Service::class, 'send_meeting_schedule_notification' );
	$method->setAccessible( true );
	$first = $method->invoke( $service, $meeting, '' );
	$queue = $GLOBALS['meeting_creation_effects']['notifications'];
	$activityId = (int) ( $queue[0]['activity_id'] ?? 0 );
	$activity = $GLOBALS['wpdb']->activities[$activityId] ?? null;
	$context = $queue[0]['context'] ?? [];
	meeting_schedule_missing_activity_assert(
		! is_wp_error( $first )
		&& 1 === count( $queue )
		&& 'iarf_async_group_notification' === ( $queue[0]['hook'] ?? '' )
		&& $activityId > 0
		&& 'meeting_schedule' === ( $context['occurrence_kind'] ?? '' )
		&& 41 === (int) ( $context['meeting_id'] ?? 0 )
		&& '<p>Snapshot created when the date was called.</p>' === ( $context['announcement_snapshot'] ?? '' )
		&& hash( 'sha256', (string) $meeting->announcement ) === ( $context['announcement_sha256'] ?? '' ),
		'schedule notification did not create and queue its missing activity source'
	);
	meeting_schedule_missing_activity_assert(
		is_object( $activity )
		&& 'groups' === $activity->component
		&& 'new_group_meeting' === $activity->type
		&& 5 === (int) $activity->item_id
		&& 41 === (int) $activity->secondary_item_id
		&& '<p>Snapshot created when the date was called.</p>' === $activity->content
		&& 55 === (int) $activity->user_id
		&& 41 === (int) ( $GLOBALS['meeting_creation_effects']['activity_meta'][$activityId]['iarf_meeting_id'] ?? 0 ),
		'the persisted activity lost its source scope, opaque post body, manager actor or meeting metadata'
	);
	$storedMeeting = $GLOBALS['wpdb']->meetings[41] ?? null;
	$queueSnapshot = $GLOBALS['meeting_creation_effects']['durable_state_at_queues'][0] ?? [];
	$activityLinkWrite = meeting_schedule_missing_activity_trace_position( 'write', 'activity_link' );
	$notificationQueue = meeting_schedule_missing_activity_trace_position( 'notification_queue' );
	meeting_schedule_missing_activity_assert(
		is_object( $storedMeeting)
		&& $activityId === (int) ( $storedMeeting->activity_id ?? 0 )
		&& $activityId === (int) ( $queueSnapshot['meeting_activity_id'] ?? 0 )
		&& true === ( $queueSnapshot['source_exists'] ?? false )
		&& null !== $activityLinkWrite
		&& null !== $notificationQueue
		&& $activityLinkWrite < $notificationQueue,
		'the activity row and canonical meeting pointer must be persisted before the schedule queue is accepted'
	);

	$GLOBALS['meeting_creation_notification_queue_success'] = false;
	$retry = $method->invoke( $service, clone $storedMeeting, '' );
	meeting_schedule_missing_activity_assert(
		is_wp_error( $retry )
		&& 'notification_enqueue_failed' === $retry->get_error_code()
		&& 1 === count( $GLOBALS['meeting_creation_effects']['activity_attempts'] )
		&& $activityId === (int) $GLOBALS['wpdb']->meetings[41]->activity_id
		&& isset( $GLOBALS['wpdb']->activities[$activityId] ),
		'a rejected queue did not surface its error while retaining the verified activity for retry'
	);

	echo wp_json_encode( [
		'fixture' => 'meeting_schedule_missing_activity',
		'root' => $meetingActivityRoot,
		'assertions' => 4,
		'meeting_id' => 41,
		'activity_id' => $activityId,
		'content_sha256' => hash( 'sha256', (string) ( $activity->content ?? '' ) ),
		'actor_id' => (int) ( $activity->user_id ?? 0 ),
		'measurements' => meeting_creation_effect_counts(),
	], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	fwrite( STDERR, 'Meeting missing-activity schedule test failed: ' . $throwable->getMessage() . PHP_EOL );
	exit( 1 );
}
