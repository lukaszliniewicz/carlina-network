<?php
/**
 * A meeting announcement of any script can be queued for notification. The queue refuses a job whose JSON
 * arguments exceed 8,000 characters, and a long non-Latin announcement passes that limit once encoded, so the
 * text is kept with its activity and the job carries only its digest. Runs the real queue, the real identity
 * and the real restore over stand-ins for the scheduler, the activity meta and the WordPress helpers.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['queued'] = [];
$GLOBALS['activity_meta'] = [];

function add_action( ...$args ): bool {
	return true;
}

function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}

function absint( $value ): int {
	return abs( (int) $value );
}

function sanitize_text_field( $value ): string {
	return trim( strip_tags( (string) $value ) );
}

function wp_kses_post( $value ): string {
	return (string) $value;
}

function bp_activity_update_meta( $activity_id, $key, $value ): bool {
	$GLOBALS['activity_meta'][ (int) $activity_id ][ (string) $key ] = $value;
	return true;
}

function bp_activity_get_meta( $activity_id, $key = '', $single = false ) {
	return $GLOBALS['activity_meta'][ (int) $activity_id ][ (string) $key ] ?? '';
}

/**
 * Action Scheduler stores a job's arguments as JSON and refuses a job whose arguments exceed 8,000 characters.
 * A refusal returns 0, which the queue reports as a failed enqueue.
 */
function iarf_test_queue_job( string $hook, array $args ): int {
	if ( strlen( (string) json_encode( $args ) ) > 8000 ) return 0;
	$GLOBALS['queued'][] = [ 'hook' => $hook, 'args' => $args ];
	return count( $GLOBALS['queued'] );
}

function as_enqueue_async_action( $hook, $args = [], $group = '' ): int {
	return iarf_test_queue_job( (string) $hook, (array) $args );
}

function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '' ): int {
	return iarf_test_queue_job( (string) $hook, (array) $args );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Meeting announcement queue test failed: {$message}\n" );
		exit( 1 );
	}
}

$activity_id = 77;
$meeting_id = 41;
$start_at = '2026-12-30T10:00:00Z';
// About 4,800 Cyrillic characters: over the 8,000-character limit once JSON-encoded.
$announcement = '<p>' . str_repeat( 'Встреча участников проекта, повестка и решения. ', 100 ) . '</p>';
check( mb_strlen( $announcement, 'UTF-8' ) > 4500, 'The test announcement is shorter than the case it exercises' );

$context = [
	'meeting_id'         => $meeting_id,
	'start_at'           => $start_at,
	'occurrence_kind'    => 'meeting_schedule',
	'occurrence_version' => 2,
	'announcement_snapshot' => $announcement,
];

$scheduled = iarf_schedule_activity_notification_action( 'iarf_async_group_notification', $activity_id, 0, 0, $context );
check( (bool) $scheduled, 'A meeting announcement of about 4,800 characters could not be queued' );
check( 1 === count( $GLOBALS['queued'] ), 'The announcement was not queued as one job' );

$job_args = $GLOBALS['queued'][0]['args'];
check( strlen( (string) json_encode( $job_args ) ) <= 8000, 'The queued job is still over the scheduler limit' );
check( ! array_key_exists( 'announcement_snapshot', $job_args[2] ), 'The queued job still carries the announcement text' );

$digest = hash( 'sha256', $announcement );
check( ( $job_args[2]['announcement_snapshot_key'] ?? '' ) === $digest, 'The queued job does not carry the digest of the stored announcement' );
check( $announcement === bp_activity_get_meta( $activity_id, '_iarf_announcement_snapshot_' . $digest, true ), 'The announcement was not stored with its activity' );

// The worker reads the same text back, so the job is delivered under the same occurrence as before.
$restored = iarf_restore_notification_announcement( $activity_id, $job_args[2] );
check( is_array( $restored ) && ( $restored['announcement_snapshot'] ?? null ) === $announcement, 'The worker did not read back the announcement that was queued' );
check( ! array_key_exists( 'announcement_snapshot_key', $restored ), 'The restored context still carries the key' );
check(
	iarf_meeting_schedule_delivery_identity( $meeting_id, $start_at, $restored['announcement_snapshot'] )['source_id']
		=== iarf_meeting_schedule_delivery_identity( $meeting_id, $start_at, $announcement )['source_id'],
	'The restored announcement names a different delivery'
);

// A job queued before announcements were stored carries its text, and still runs.
$inline_context = [ 'meeting_id' => $meeting_id, 'start_at' => $start_at, 'occurrence_kind' => 'meeting_schedule', 'occurrence_version' => 2, 'announcement_snapshot' => '<p>Earlier job</p>' ];
check( iarf_restore_notification_announcement( $activity_id, $inline_context ) === $inline_context, 'A job queued with its text inline is not read unchanged' );

// A short announcement is stored the same way and restored exactly.
$short_context = [ 'meeting_id' => $meeting_id, 'start_at' => $start_at, 'occurrence_kind' => 'meeting_schedule', 'occurrence_version' => 2, 'announcement_snapshot' => '<p>Short.</p>' ];
iarf_schedule_activity_notification_action( 'iarf_async_group_notification', $activity_id, 0, 0, $short_context );
$short_args = $GLOBALS['queued'][1]['args'];
check( ( iarf_restore_notification_announcement( $activity_id, $short_args[2] )['announcement_snapshot'] ?? null ) === '<p>Short.</p>', 'A short announcement did not survive being stored and read back' );

// Fail closed: a missing or altered stored text never stands in for the queued announcement.
$GLOBALS['activity_meta'][ $activity_id ]['_iarf_announcement_snapshot_' . $digest ] = 'Altered text';
check( null === iarf_restore_notification_announcement( $activity_id, $job_args[2] ), 'An altered stored announcement was delivered' );
unset( $GLOBALS['activity_meta'][ $activity_id ]['_iarf_announcement_snapshot_' . $digest ] );
check( null === iarf_restore_notification_announcement( $activity_id, $job_args[2] ), 'A job whose stored announcement is missing was delivered' );
check( null === iarf_restore_notification_announcement( $activity_id, [ 'announcement_snapshot_key' => 'not-a-digest' ] ), 'A malformed key was accepted' );

echo "Meeting announcement queue test passed ({$checks} assertions).\n";
