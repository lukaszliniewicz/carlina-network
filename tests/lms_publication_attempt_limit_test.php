<?php
/**
 * A job whose runs all ended without a result, such as a time limit or a fatal error, stops after its documented attempts.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

/** A new request whose first job has been claimed $attempts times without a result. */
function attempt_limit_request( int $attempts ): array {
	$db = new Publication_Lifecycle_Database();
	$GLOBALS['wpdb'] = $db;
	wp_set_current_user( 7 );
	lifecycle_seed( $db );
	$service = new IARF_LMS_Publication_Service();
	$request = $service->request_publication( 5, 2, 7 );
	lifecycle_check( ! is_wp_error( $request ), 'request refused: ' . ( is_wp_error( $request ) ? $request->get_error_code() : '' ) );
	$revision_id = (int) $request['revision_id'];
	$jobs        = $db->prefix . 'iarf_lms_sync_jobs';
	$job_id      = (int) $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE revision_id = %d AND job_type = %s', $jobs, $revision_id, 'media_validate' ) );
	// The sweeper leaves a job whose run died failed and due, with the attempts of that run already counted.
	$db->update( $jobs, array( 'job_status' => 'failed', 'attempts' => $attempts, 'next_attempt_at' => '2026-01-01 00:00:00' ), array( 'id' => $job_id ) );
	return array( $service, $db, $job_id, $revision_id );
}

$status = static fn( Publication_Lifecycle_Database $db, int $job_id ): string => (string) $db->get_var( $db->prepare( 'SELECT job_status FROM %i WHERE id = %d', $db->prefix . 'iarf_lms_sync_jobs', $job_id ) );

// The first attempt and five retries are allowed, so the sixth run still runs.
[ $service, $db, $job_id ] = attempt_limit_request( 5 );
$service->process_job( $job_id );
lifecycle_check( 'succeeded' === $status( $db, $job_id ), 'the sixth run was not allowed: ' . $status( $db, $job_id ) );

// Six runs ended without a result: the seventh claim stops the job instead of running it again.
[ $service, $db, $job_id, $revision_id ] = attempt_limit_request( 6 );
$service->process_job( $job_id );
lifecycle_check( 'dead_letter' === $status( $db, $job_id ), 'a job that had used all its attempts was run again: ' . $status( $db, $job_id ) );
$revision = lifecycle_revision( $db, $revision_id );
lifecycle_check( 'failed' === $revision->revision_state && 'publication_attempts_exhausted' === $revision->failure_code, 'the publication did not fail when its attempts ran out' );

// The optional caption sync of a published course stops the same way, and the course stays published.
$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();
$request = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $request ), 'request refused before the caption sync: ' . ( is_wp_error( $request ) ? $request->get_error_code() : '' ) );
$published_revision_id = (int) $request['revision_id'];
lifecycle_run_jobs( $service, $db, $published_revision_id );
lifecycle_expect_published( $db, $published_revision_id, 'publication before the caption sync' );
$db->insert( $db->prefix . 'iarf_lms_sync_jobs', array(
	'course_id'       => 5,
	'revision_id'     => $published_revision_id,
	'job_type'        => 'caption_sync_deferred',
	'job_order'       => 90,
	'job_status'      => 'failed',
	'idempotency_key' => 'attempt-limit-caption-sync',
	'attempts'        => 6,
	'next_attempt_at' => '2026-01-01 00:00:00',
) );
$sync_id = (int) $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE idempotency_key = %s', $db->prefix . 'iarf_lms_sync_jobs', 'attempt-limit-caption-sync' ) );
$service->process_job( $sync_id );
lifecycle_check( 'dead_letter' === $status( $db, $sync_id ), 'a caption sync that had used all its attempts was run again: ' . $status( $db, $sync_id ) );
$reason = (string) $db->get_var( $db->prepare( 'SELECT last_error FROM %i WHERE id = %d', $db->prefix . 'iarf_lms_sync_jobs', $sync_id ) );
lifecycle_check( str_contains( $reason, 'used all its attempts' ), 'the caption sync ran before it was stopped: ' . $reason );
lifecycle_expect_published( $db, $published_revision_id, 'the stopped caption sync' );

echo "LMS publication attempt limit test passed.\n";
