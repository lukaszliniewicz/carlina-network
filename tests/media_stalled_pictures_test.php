<?php

declare(strict_types=1);

// A picture whose job stopped does not stay queued for ever. The daily clean-up queues such a picture once more, at most
// 50 pictures a run, and marks it failed after three take-ups. A picture with a job still waiting, and one whose status is
// less than an hour old (a new upload), is left alone. The clean-up is one daily event, and deactivation clears it.

require __DIR__ . '/fixtures/media_readiness_backend.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php';

$GLOBALS['cron'] = [];
$GLOBALS['cron_scheduled'] = [];

function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['readiness_meta'][ (int) $id ][ $key ] ?? '';
}

function update_post_meta( $id, $key, $value ): bool {
	$GLOBALS['readiness_meta'][ (int) $id ][ $key ] = is_array( $value ) ? $value : (string) $value;
	return true;
}

function delete_post_meta( $id, $key ): bool {
	unset( $GLOBALS['readiness_meta'][ (int) $id ][ $key ] );
	return true;
}

function get_post_type( $id ): string {
	return 'attachment';
}

function get_post_mime_type( $id ): string {
	return 'image/jpeg';
}

function get_attached_file( $id ): string {
	return 'counted://uploads/photo-' . (int) $id . '.jpg';
}

function wp_attachment_is_image( $id ): bool {
	return true;
}

/** The attachments whose status is one of the given values, lowest ID first, as the clean-up's query returns them. */
function get_posts( array $args ): array {
	$wanted = $args['meta_query'][0]['value'];
	$ids = [];
	foreach ( $GLOBALS['readiness_meta'] as $id => $meta ) {
		if ( in_array( $meta[ IARF_Media_Derivative_Service::META_STATUS ] ?? '', $wanted, true ) ) {
			$ids[] = (int) $id;
		}
	}
	sort( $ids );
	return array_slice( $ids, 0, (int) $args['posts_per_page'] );
}

function wp_next_scheduled( $hook, $args = [] ) {
	return $GLOBALS['cron'][ $hook ] ?? false;
}

function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [] ): bool {
	$GLOBALS['cron'][ $hook ] = $recurrence;
	$GLOBALS['cron_scheduled'][] = [ $recurrence, $hook ];
	return true;
}

function wp_clear_scheduled_hook( $hook ): int {
	$cleared = isset( $GLOBALS['cron'][ $hook ] ) ? 1 : 0;
	unset( $GLOBALS['cron'][ $hook ] );
	return $cleared;
}

/** A photo in the uploads folder, marked as one the plugin serves. */
function stalled_photo( int $id ): void {
	file_put_contents( readiness_dir( 'uploads' ) . '/photo-' . $id . '.jpg', readiness_photo( $id ) );
	update_post_meta( $id, '_iarf_app_media', '1' );
}

/** A picture left in a status by a job that stopped. A null age means no status time was ever stored. */
function stalled_picture( int $id, string $status, ?int $age_seconds ): void {
	stalled_photo( $id );
	update_post_meta( $id, IARF_Media_Derivative_Service::META_STATUS, $status );
	if ( null !== $age_seconds ) {
		status_aged( $id, $age_seconds );
	}
}

function status_aged( int $id, int $age_seconds ): void {
	update_post_meta( $id, IARF_Media_Derivative_Service::META_STATUS_AT, time() - $age_seconds );
}

/** The job for this picture dies: Action Scheduler no longer has it. */
function job_dies( int $id ): void {
	$GLOBALS['readiness_jobs'] = array_values( array_filter(
		$GLOBALS['readiness_jobs'],
		static fn( array $job ): bool => $job !== [ IARF_Media_Job_Dispatcher::MEDIA_DERIVATIVE_HOOK, [ $id ] ]
	) );
}

function jobs_for( int $id ): int {
	return count( array_filter(
		$GLOBALS['readiness_jobs'],
		static fn( array $job ): bool => $job === [ IARF_Media_Job_Dispatcher::MEDIA_DERIVATIVE_HOOK, [ $id ] ]
	) );
}

function status_of( int $id ): string {
	return (string) get_post_meta( $id, IARF_Media_Derivative_Service::META_STATUS, true );
}

function status_time_of( int $id ): int {
	return (int) get_post_meta( $id, IARF_Media_Derivative_Service::META_STATUS_AT, true );
}

function take_ups_of( int $id ): int {
	return (int) get_post_meta( $id, IARF_Media_Derivative_Service::META_STALLED_TAKE_UPS, true );
}

function reason_of( int $id ): string {
	return (string) get_post_meta( $id, IARF_Media_Job_Dispatcher::META_REASON, true );
}

/** Pictures in the range that are still queued or retrying with no job: the ones the clean-up has yet to take up. */
function waiting_count( int $from, int $to ): int {
	$count = 0;
	for ( $id = $from; $id <= $to; $id++ ) {
		if ( in_array( status_of( $id ), [ 'queued', 'retrying' ], true ) && 0 === jobs_for( $id ) ) {
			$count++;
		}
	}
	return $count;
}

// A new upload gets the time its status was written, so the clean-up can tell it from a stalled picture.
stalled_photo( 6 );
$before_upload = time();
readiness_check( false !== IARF_Media_Derivative_Service::queue_attachment( 6 ), 'an upload queues its job' );
$upload_time = status_time_of( 6 );
readiness_check( $upload_time >= $before_upload && $upload_time <= time(), 'a queued status carries the time it was written' );

// A dead job is taken up once. The job it gets is a living one, so a second run leaves it alone.
stalled_picture( 1, 'queued', 7200 );
stalled_picture( 5, 'retrying', null ); // No time was stored: an old row counts as old.
$first = IARF_Media_Derivative_Service::sweep_stalled_pictures();
readiness_check( 2 === $first['requeued'] && 0 === $first['failed'], 'a run takes up both pictures whose jobs died' );
readiness_check( 1 === jobs_for( 1 ) && 1 === jobs_for( 5 ), 'each of them has one job again' );
readiness_check( 'stalled' === reason_of( 1 ), 'the new job carries the reason stalled' );
readiness_check( 1 === take_ups_of( 1 ) && 'queued' === status_of( 1 ) && 'queued' === status_of( 5 ), 'the take-up is counted and both are queued' );
status_aged( 1, 7200 ); // An hour later, the new job is still waiting for its turn.
$again = IARF_Media_Derivative_Service::sweep_stalled_pictures();
readiness_check( 0 === $again['requeued'] && 1 === jobs_for( 1 ) && 1 === take_ups_of( 1 ), 'a picture with a job waiting is not taken up again' );

// A living job is left alone, however old its status.
stalled_picture( 2, 'queued', 7200 );
$GLOBALS['readiness_jobs'][] = [ IARF_Media_Job_Dispatcher::MEDIA_DERIVATIVE_HOOK, [ 2 ] ];
$living_time = status_time_of( 2 );
$living = IARF_Media_Derivative_Service::sweep_stalled_pictures();
readiness_check( 0 === $living['requeued'] && 0 === $living['failed'], 'a run leaves a picture with a living job alone' );
readiness_check(
	$living_time === status_time_of( 2 ) && 0 === take_ups_of( 2 ) && '' === reason_of( 2 ) && 1 === jobs_for( 2 ) && 'queued' === status_of( 2 ),
	'the living picture keeps its status time, its job and no take-up'
);

// Three take-ups, each time the job dies again; the fourth stall marks the picture failed.
stalled_picture( 3, 'queued', 7200 );
for ( $take = 1; $take <= 3; $take++ ) {
	$run = IARF_Media_Derivative_Service::sweep_stalled_pictures();
	readiness_check( 1 === $run['requeued'] && $take === take_ups_of( 3 ) && 1 === jobs_for( 3 ), "take-up {$take} queues the picture once" );
	job_dies( 3 );
	status_aged( 3, 7200 );
}
$fourth = IARF_Media_Derivative_Service::sweep_stalled_pictures();
readiness_check( 1 === $fourth['failed'] && 0 === $fourth['requeued'], 'the fourth stall marks the picture failed rather than queuing it' );
readiness_check(
	'failed' === status_of( 3 ) && IARF_Media_Derivative_Service::STALLED_ERROR === get_post_meta( 3, IARF_Media_Derivative_Service::META_ERROR, true ) && 0 === jobs_for( 3 ),
	'the failed picture has the plain error text and no job'
);
readiness_check( 0 === array_sum( IARF_Media_Derivative_Service::sweep_stalled_pictures() ), 'a failed picture is not looked at again' );

// A new upload is untouched while its status is less than an hour old, even with no job. Past the hour it is taken up.
stalled_photo( 4 );
IARF_Media_Derivative_Service::queue_attachment( 4 );
job_dies( 4 );
$new_time = status_time_of( 4 );
$new_upload = IARF_Media_Derivative_Service::sweep_stalled_pictures();
readiness_check( 0 === $new_upload['requeued'] && 0 === jobs_for( 4 ), 'a new upload with no job is untouched inside its first hour' );
readiness_check( 'queued' === status_of( 4 ) && $new_time === status_time_of( 4 ) && 0 === take_ups_of( 4 ), 'the new upload keeps its status, its time and no take-up' );
status_aged( 4, 3700 );
$past_hour = IARF_Media_Derivative_Service::sweep_stalled_pictures();
readiness_check( 1 === $past_hour['requeued'] && 1 === jobs_for( 4 ) && 1 === take_ups_of( 4 ), 'once its status is over an hour old, the same picture is taken up' );

// One daily event, scheduled once and cleared on deactivation.
IARF_Media_Derivative_Service::schedule_stalled_sweep();
IARF_Media_Derivative_Service::schedule_stalled_sweep();
readiness_check(
	1 === count( $GLOBALS['cron_scheduled'] ) && [ 'daily', IARF_Media_Derivative_Service::STALLED_SWEEP_HOOK ] === $GLOBALS['cron_scheduled'][0],
	'the clean-up is one daily event, scheduled once'
);
IARF_Media_Derivative_Service::deactivate_stalled_sweep();
readiness_check( ! isset( $GLOBALS['cron'][ IARF_Media_Derivative_Service::STALLED_SWEEP_HOOK ] ), 'deactivation clears the daily event' );

// A run takes up at most 50 pictures, lowest ID first. The rest wait for the next run.
for ( $id = 100; $id <= 159; $id++ ) {
	stalled_picture( $id, 'queued', 7200 );
}
$waiting_before = waiting_count( 100, 159 );
$first_run = IARF_Media_Derivative_Service::sweep_stalled_pictures();
$waiting_after_first = waiting_count( 100, 159 );
$lowest_taken_up = 1 === jobs_for( 149 ) && 0 === jobs_for( 150 ); // Read before the second run takes 150 up.
$second_run = IARF_Media_Derivative_Service::sweep_stalled_pictures();
$waiting_after_second = waiting_count( 100, 159 );

readiness_check( 50 === $first_run['requeued'], 'the first run takes up exactly 50 pictures' );
readiness_check( $lowest_taken_up, 'the first run takes up the lowest IDs first' );
readiness_check( 10 === $second_run['requeued'] && 0 === $waiting_after_second, 'the second run takes up the rest, once each' );
readiness_check( 60 === array_sum( array_map( static fn( int $id ): int => (int) ( 1 === take_ups_of( $id ) && 1 === jobs_for( $id ) ), range( 100, 159 ) ) ), 'each picture has one take-up and one job' );

readiness_finish( 'media_stalled_pictures_test', [
	'Pictures 100 to 159 waiting with no job: before ' . $waiting_before . ', after the first run ' . $waiting_after_first . ', after the second run ' . $waiting_after_second . '.',
	'Taken up: ' . $first_run['requeued'] . ' in the first run, ' . $second_run['requeued'] . ' in the second.',
] );
