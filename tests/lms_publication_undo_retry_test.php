<?php
/**
 * An undo that keeps failing is retried on the job's schedule, then set aside with its journal, and the
 * course's managers are told once which Zoom meetings and calendar events may still exist.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service   = new IARF_LMS_Publication_Service();
$jobs      = $db->prefix . 'iarf_lms_sync_jobs';
$revisions = $db->prefix . 'iarf_lms_course_revisions';

// A publication failed and left a Zoom meeting and a calendar event behind. The author then edited the draft.
$request = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $request ), 'request refused: ' . ( is_wp_error( $request ) ? $request->get_error_code() : '' ) );
$revision_id = (int) $request['revision_id'];
$promote_id  = (int) $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE revision_id = %d AND job_type = %s', $jobs, $revision_id, 'promote' ) );
$journal     = json_encode( array( 'integration_operations' => array(
	'calendar:create:31' => array( 'status' => 'completed', 'provider_id' => 901, 'before' => array( 'id' => 31, 'title' => 'Session one' ) ),
	'zoom:create:31'     => array( 'status' => 'completed', 'result' => array( 'id' => 777 ), 'before' => array( 'id' => 31, 'title' => 'Session one' ) ),
) ) );
$db->update( $jobs, array( 'job_status' => 'failed', 'before_state' => $journal ), array( 'id' => $promote_id ) );
$db->update( $revisions, array( 'revision_state' => 'failed', 'failure_code' => 'compensation_failed' ), array( 'id' => $revision_id ) );
$changed = lifecycle_edit_draft( $db, 'Session one, revised' );
$service->supersede_stale_candidates( 5, $changed );
$revision_before = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', $revisions, $revision_id ) );

$status = static fn(): string => (string) $db->get_var( $db->prepare( 'SELECT job_status FROM %i WHERE id = %d', $jobs, $promote_id ) );
$due    = static function () use ( $db, $jobs, $promote_id ): void {
	$db->update( $jobs, array( 'next_attempt_at' => '2025-12-31 00:00:00' ), array( 'id' => $promote_id ) );
};
$undos  = static fn(): int => count( $GLOBALS['lifecycle_compensation'] ?? array() );

// Every undo fails.
$GLOBALS['lifecycle_undo_error'] = new WP_Error( 'publication_compensation_failed', 'The Zoom meeting could not be removed.' );

// A run before the retry is due does not undo anything.
$db->update( $jobs, array( 'next_attempt_at' => '2099-01-01 00:00:00' ), array( 'id' => $promote_id ) );
$service->process_job( $promote_id );
lifecycle_check( 0 === $undos(), 'an undo ran before its retry was due' );

// The first attempt fails and the next one is due after the first delay of the retry list, thirty seconds. The
// scheduler runs it without a signed-in user; the undo still acts as the manager who asked for the publication,
// because the calendar and Zoom refuse a caller without rights.
wp_set_current_user( 0 );
$due();
$service->process_job( $promote_id );
lifecycle_check( array( 7 ) === ( $GLOBALS['lifecycle_undo_users'] ?? array() ), 'the undo did not run as the person who asked for the publication' );
lifecycle_check( 0 === get_current_user_id(), 'the undo left its user signed in for the next job' );
$wait = strtotime( (string) $db->get_var( $db->prepare( 'SELECT next_attempt_at FROM %i WHERE id = %d', $jobs, $promote_id ) ) . ' UTC' ) - time();
lifecycle_check( $wait >= 25 && $wait <= 35, 'the first retry of a failed undo was not scheduled after thirty seconds' );

// Seven claims in all: the first attempt and five retries each run the undo; the sixth failure sets the job aside,
// and the seventh claim finds nothing to run.
$runs = array( $undos() );
for ( $claim = 2; $claim <= 7; $claim++ ) {
	$due();
	$service->process_job( $promote_id );
	$runs[] = $undos();
	if ( 6 === $claim ) {
		lifecycle_check( 'dead_letter' === $status(), 'the sixth failed undo did not set the job aside' );
	}
	if ( 2 === $claim ) {
		$second = strtotime( (string) $db->get_var( $db->prepare( 'SELECT next_attempt_at FROM %i WHERE id = %d', $jobs, $promote_id ) ) . ' UTC' ) - time();
		lifecycle_check( $second >= 115 && $second <= 125, 'the second retry of a failed undo was not scheduled after two minutes' );
	}
}
lifecycle_check( array( 1, 2, 3, 4, 5, 6, 6 ) === $runs, 'the undo ran ' . implode( ',', $runs ) . ' times instead of six, then stopped' );
lifecycle_check( 'dead_letter' === $status(), 'the job was not set aside after its last attempt' );
$revision_after = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', $revisions, $revision_id ) );
lifecycle_check( $revision_before == $revision_after, 'setting the job aside changed the superseded revision' );

$kept = json_decode( (string) $db->get_var( $db->prepare( 'SELECT before_state FROM %i WHERE id = %d', $jobs, $promote_id ) ), true );
lifecycle_check( isset( $kept['integration_operations']['zoom:create:31'], $kept['integration_operations']['calendar:create:31'] ), 'setting the job aside dropped its journal' );

// The managers are told once, in plain words, by the titles of what may still exist.
$mail = $GLOBALS['lifecycle_mail'] ?? array();
lifecycle_check( 1 === count( $mail ), 'the course managers were not told exactly once: ' . count( $mail ) );
lifecycle_check( 'manager7@example.test' === ( $mail[0]['to'] ?? '' ), 'the notice went to someone other than the course manager' );
$content = (string) ( $mail[0]['content'] ?? '' );
lifecycle_check( str_contains( $content, 'Zoom meeting' ) && str_contains( $content, 'calendar event' ) && str_contains( $content, 'Session one' ), 'the notice does not name the Zoom meeting and the calendar event by title' );
foreach ( array( 'undo', 'superseded', 'journal', 'compensat', 'attempt' ) as $internal ) {
	lifecycle_check( ! str_contains( $content, $internal ), 'the notice uses the internal word "' . $internal . '"' );
}

// Another run of the set-aside job tells no one again.
$service->process_job( $promote_id );
lifecycle_check( 1 === count( $GLOBALS['lifecycle_mail'] ?? array() ), 'the managers were told more than once' );

echo "LMS publication undo retry test passed.\n";
