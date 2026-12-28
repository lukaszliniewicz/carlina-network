<?php
/**
 * A grader's note on a returned or reopened attempt reaches the learner.
 *
 * The grader's return and reopen could carry a reason, but it was only written
 * to the audit log, so the learner never saw what to change. The note is now
 * stored on the attempt as typed, after a check that it is valid UTF-8 and not
 * too long, and shown on the learner's attempt. A later return without a note
 * clears it.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-grading-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

$wpdb             = new Quiz_Fake_Wpdb();
$wpdb->course_row = [ 'id' => 74, 'status' => 'published', 'published_revision_id' => 12, 'slug' => 'course', 'title' => 'Course' ];
$GLOBALS['wpdb']  = $wpdb;
$attempts         = new Quiz_Fake_Attempts();
$assessments      = new Quiz_Fake_Assessments();
$learning         = new Quiz_Fake_Learning();
$artifacts        = new Quiz_Fake_Artifacts();
$service          = new IARF_LMS_Assessment_Attempt_Service( $attempts, $assessments, $learning, $artifacts );
$grading          = new IARF_LMS_Assessment_Grading_Service( $attempts, $learning, $artifacts );

$choice    = quiz_fake_item(
	'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
	'single_choice',
	4,
	true,
	[
		[ 'option_uuid' => 'o1', 'option_text' => 'Yes', 'is_correct' => true ],
		[ 'option_uuid' => 'o2', 'option_text' => 'No', 'is_correct' => false ],
	]
);
$published = quiz_fake_publish( [ 'attempt_policy' => [ 'max_attempts' => 3, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ], [ $choice ] );
$assessments->revisions[9] = $published['revision'];

// One choice, answered and scored automatically, so the grader can return it at once.
$started    = $service->start( 74, 3, [ 'idempotency_key' => 'note-start-0001' ], 8 );
$attempt_id = (int) $started['id'];
$service->save_response( 74, $attempt_id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o2' ], 'expected_attempt_revision' => 1 ], 8 );
$service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 2 ], 8 );

// Returned with a note: the learner sees the note exactly as the grader typed it.
$note     = 'Please look again at question 1 & the <b>working</b>.';
$returned = $grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => 3, 'learner_note' => $note ], 99 );
$assert( ! is_wp_error( $returned ) && 'returned' === $returned['status'], 'The attempt is returned.' );
$assert( $note === $service->get( 74, $attempt_id, 8 )['learner_note'], 'The learner sees the note the grader wrote on return.' );

// Reopened with a note: the learner sees the new note, and the attempt is open for revision.
$revise   = 'Revise the working in question 1.';
$reopened = $grading->reopen( 74, $attempt_id, [ 'expected_attempt_revision' => 4, 'learner_note' => $revise ], 99 );
$assert( ! is_wp_error( $reopened ) && 'reopened' === $reopened['status'], 'The attempt is reopened.' );
$assert( $revise === $service->get( 74, $attempt_id, 8 )['learner_note'], 'The learner sees the note the grader wrote on reopening.' );

// A refused note leaves the attempt as it was.
$bad_text = $grading->reopen( 74, $attempt_id, [ 'expected_attempt_revision' => 4, 'learner_note' => "Not UTF-8: \xC3\x28" ], 99 );
$assert( is_wp_error( $bad_text ) && 'assessment_feedback_encoding' === $bad_text->get_error_code(), 'A note that is not UTF-8 is refused.' );
$too_long = $grading->reopen( 74, $attempt_id, [ 'expected_attempt_revision' => 4, 'learner_note' => str_repeat( 'a', 4001 ) ], 99 );
$assert( is_wp_error( $too_long ) && 'assessment_note_too_long' === $too_long->get_error_code(), 'A note longer than 4000 characters is refused.' );
$assert( $revise === $service->get( 74, $attempt_id, 8 )['learner_note'] && 'reopened' === $attempts->rows[ $attempt_id ]['status'], 'A refused note leaves the earlier note and the status in place.' );

// Resubmitted and returned again without a note: the earlier note is cleared.
$service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 5 ], 8 );
$grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => 6 ], 99 );
$assert( null === $service->get( 74, $attempt_id, 8 )['learner_note'], 'A return without a note clears the earlier note.' );

// Between an update of the plugin and the course migration the column is missing: returning works, a note is refused in words.
$service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 7 ], 8 );
unset( $attempts->rows[ $attempt_id ]['learner_note'] );
$revision = (int) $attempts->rows[ $attempt_id ]['attempt_revision'];
$attempts->rows[ $attempt_id ]['status'] = 'graded';
$refused = $grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => $revision, 'learner_note' => 'See question 1.' ], 99 );
$assert( is_wp_error( $refused ) && 'learner_note_unavailable' === $refused->get_error_code() && 'graded' === $attempts->rows[ $attempt_id ]['status'], 'A note that cannot be stored is refused before anything changes: ' . ( is_wp_error( $refused ) ? $refused->get_error_code() : 'no error' ) );
$returned = $grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => $revision ], 99 );
$assert( ! is_wp_error( $returned ) && 'returned' === $attempts->rows[ $attempt_id ]['status'] && ! array_key_exists( 'learner_note', $attempts->rows[ $attempt_id ] ), 'Without a note the return does not touch the missing column.' );

// The attempt's note is stored with the attempt, and the update accepts the column.
$assert( defined( 'IARF_LMS_Assessment_Attempt_Repository::UPDATABLE_COLUMNS' ) && in_array( 'learner_note', IARF_LMS_Assessment_Attempt_Repository::UPDATABLE_COLUMNS, true ), 'The attempt update accepts the learner note column.' );
$installer = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );
$assert( 1 === preg_match( '/learner_note text DEFAULT NULL/', $installer ), 'The attempts table declares the learner note column.' );
$assert( 1 === preg_match( '/function ensure_learner_note_schema\(/', $installer ), 'The learner note column is checked by the controlled upgrade.' );

fwrite( STDOUT, "lms_learner_note_test: {$assertion_count} assertions passed\n" );
