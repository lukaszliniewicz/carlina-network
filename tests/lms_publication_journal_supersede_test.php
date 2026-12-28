<?php
/**
 * A draft save leaves a job alone while its Zoom or calendar work is not yet undone. The worker undoes that work first.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();
$jobs    = $db->prefix . 'iarf_lms_sync_jobs';

// The publication failed and its undo failed too: the promote job is failed and still owns a calendar event.
$request = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $request ), 'request refused: ' . ( is_wp_error( $request ) ? $request->get_error_code() : '' ) );
$revision_id = (int) $request['revision_id'];
$promote_id  = (int) $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE revision_id = %d AND job_type = %s', $jobs, $revision_id, 'promote' ) );
$media_id    = (int) $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE revision_id = %d AND job_type = %s', $jobs, $revision_id, 'media_validate' ) );
$journal     = json_encode( array( 'integration_operations' => array( 'calendar:create:31' => array( 'status' => 'completed', 'provider_id' => 901 ) ) ) );
$db->update( $jobs, array( 'job_status' => 'failed', 'before_state' => $journal ), array( 'id' => $promote_id ) );
$db->update( $db->prefix . 'iarf_lms_course_revisions', array( 'revision_state' => 'failed', 'failure_code' => 'compensation_failed' ), array( 'id' => $revision_id ) );

// The author edits the draft. The job that still owns the event stays, and the worker undoes the event first.
$changed = lifecycle_edit_draft( $db, 'Session one, revised' );
$service->supersede_stale_candidates( 5, $changed );
$status  = static fn( int $job_id ): string => (string) $db->get_var( $db->prepare( 'SELECT job_status FROM %i WHERE id = %d', $jobs, $job_id ) );
lifecycle_check( 'failed' === $status( $promote_id ), 'the draft save cancelled a job that still owns a calendar event' );
lifecycle_check( 'cancelled' === $status( $media_id ), 'the draft save kept a job without external effects' );
$unscheduled = array_map( static fn( $call ) => $call[1]['job_id'] ?? null, $GLOBALS['lifecycle_unscheduled'] ?? array() );
lifecycle_check( ! in_array( $promote_id, $unscheduled, true ), 'the draft save unscheduled the job that still owns a calendar event' );

$service->process_job( $promote_id );
lifecycle_check( 'cancelled' === $status( $promote_id ), 'the worker did not set the job aside' );
lifecycle_check( array( 'running' ) === ( $GLOBALS['lifecycle_compensation'] ?? null ), 'the calendar event was not undone while the worker held the job' );

echo "LMS publication journal supersede test passed.\n";
