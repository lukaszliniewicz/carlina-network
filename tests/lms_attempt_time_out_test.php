<?php
/**
 * An attempt whose time runs out is closed with the answers it holds.
 *
 * A required question left empty used to hold the attempt for good: the page
 * could not submit it, the server would not accept it, nothing closed it, no new
 * attempt could start and graders did not see it. Once the time has run out the
 * saved answers count: an empty required question scores zero, and the attempt
 * is closed when the learner submits, when anyone reads it, when the learner
 * starts again, or in the hourly job. Graders see attempts still in progress.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-grading-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php';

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
$job              = new IARF_LMS_Assessment_Attempt_Service( $attempts, $assessments, $learning, $artifacts );

$choice = quiz_fake_item(
	'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
	'single_choice',
	4,
	true,
	[
		[ 'option_uuid' => 'o1', 'option_text' => 'Yes', 'is_correct' => true ],
		[ 'option_uuid' => 'o2', 'option_text' => 'No', 'is_correct' => false ],
	]
);
$essay  = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'long_answer', 5 );
$short  = quiz_fake_item( 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'short_answer', 5 );
$rubric = [
	[ 'criterion_uuid' => 'dddddddd-dddd-dddd-dddd-dddddddddddd', 'item_uuid' => $short['item_uuid'], 'title' => 'Accuracy', 'points' => 3, 'levels' => [] ],
];
$published = quiz_fake_publish(
	[ 'attempt_policy' => [ 'max_attempts' => 7, 'time_limit_minutes' => 30 ], 'evaluation_mode' => 'graded', 'rubric' => $rubric ],
	[ $essay, $short, $choice ]
);
$assessments->revisions[9] = $published['revision'];

/** Makes an open attempt's time run out, as the clock would. */
$run_out = static function ( int $attempt_id ) use ( $attempts ): void {
	// The attempt started an hour ago with a 30-minute limit, so its time limit has run out as well.
	$now                                                 = time();
	$attempts->rows[ $attempt_id ]['started_at']         = gmdate( 'Y-m-d H:i:s', $now - 3600 );
	$attempts->rows[ $attempt_id ]['server_deadline_at'] = gmdate( 'Y-m-d H:i:s', $now - 600 );
};

// Before the time runs out, an empty required question still stops the submission.
$first    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0001' ], 8 );
$first_id = (int) $first['id'];
$service->save_response( 74, $first_id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], 8 );
$service->save_response( 74, $first_id, $essay['item_uuid'], [ 'response' => [ 'text' => 'Half of my essay.' ], 'expected_attempt_revision' => 2 ], 8 );
$early = $service->submit( 74, $first_id, [ 'expected_attempt_revision' => 3 ], 8 );
$assert( is_wp_error( $early ) && 'answers_missing' === $early->get_error_code() && [ $short['item_uuid'] ] === $early->get_error_data()['params']['items'], 'Before the time runs out, an empty required question still stops the submission.' );
$assert( 'in_progress' === $service->get( 74, $first_id, 8 )['status'], 'A refused submission leaves the attempt open.' );

// The time runs out with the choice and essay answered and the short answer empty: the saved answers are submitted.
$run_out( $first_id );
$submitted = $service->submit( 74, $first_id, [ 'expected_attempt_revision' => 3 ], 8 );
$assert( ! is_wp_error( $submitted ), 'After the time has run out the saved answers are submitted: ' . ( is_wp_error( $submitted ) ? $submitted->get_error_code() : '' ) );
$assert( 'needs_grading' === $submitted['status'], 'A closed attempt with a written answer awaits grading.' );

$learner_short = null;
foreach ( $submitted['responses'] as $response ) {
	if ( $short['item_uuid'] === $response['item_uuid'] ) $learner_short = $response;
}
$assert( is_array( $learner_short ) && 'missing' === $learner_short['state'], 'The unanswered question carries the state missing.' );

$teacher = [];
foreach ( $grading->attempt( 74, $first_id, 99 )['responses'] as $response ) {
	$teacher[ $response['item_uuid'] ] = $response;
}
$assert( true === $teacher[ $short['item_uuid'] ]['graded'] && 0.0 === $teacher[ $short['item_uuid'] ]['points'], 'A required question left empty scores zero, and the grader sees it marked.' );
$assert( [ 'text' => '' ] === $teacher[ $short['item_uuid'] ]['response'], 'An unanswered written question reads as empty text, not as a list of no files.' );
$assert( true === $teacher[ $choice['item_uuid'] ]['graded'] && 4.0 === $teacher[ $choice['item_uuid'] ]['points'], 'The answered choice keeps its score.' );
$assert( false === $teacher[ $essay['item_uuid'] ]['graded'] && null === $teacher[ $essay['item_uuid'] ]['points'], 'The answered essay waits for the grader.' );

// The grader marks the essay. Finalising succeeds: the empty rubric question is scored zero, not left unmarked.
$marked    = $grading->save_draft( 74, $first_id, [ 'expected_attempt_revision' => 4, 'responses' => [ [ 'item_uuid' => $essay['item_uuid'], 'manual_points' => 3 ] ] ], 99 );
$assert( ! is_wp_error( $marked ), 'The grader saves a draft of the essay.' );
$finalized = $grading->finalize( 74, $first_id, [ 'expected_attempt_revision' => 5 ], 99 );
$assert( ! is_wp_error( $finalized ) && 'graded' === $finalized['status'] && 7.0 === (float) $finalized['points_earned'], 'Finalising succeeds with the empty rubric question scored zero: ' . ( is_wp_error( $finalized ) ? $finalized->get_error_code() : '' ) );

// Starting again after the time ran out closes the old attempt and begins the next one.
$second    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0002' ], 8 );
$second_id = (int) $second['id'];
$run_out( $second_id );
$third    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0003' ], 8 );
$third_id = (int) $third['id'];
$assert( 3 === (int) $attempts->rows[ $third_id ]['attempt_number'], 'Starting again after the time ran out begins attempt 3.' );
$assert( 'needs_grading' === $attempts->rows[ $second_id ]['status'], 'The attempt that ran out is closed, not left in progress.' );

// Reading an attempt after its time has run out closes it; reading it again changes nothing.
$run_out( $third_id );
$read = $service->get( 74, $third_id, 8 );
$assert( 'needs_grading' === $read['status'] && false === $read['expired'], 'Reading an attempt whose time has run out closes it.' );
$revision_after_read = $attempts->rows[ $third_id ]['attempt_revision'];
$again               = $service->get( 74, $third_id, 8 );
$assert( 'needs_grading' === $again['status'] && $revision_after_read === $attempts->rows[ $third_id ]['attempt_revision'], 'A closed attempt does not change when it is read again.' );

// A grader opening an attempt whose time has run out closes it.
$fourth    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0004' ], 8 );
$fourth_id = (int) $fourth['id'];
$run_out( $fourth_id );
$opened = $grading->attempt( 74, $fourth_id, 99 );
$assert( ! is_wp_error( $opened ) && 'needs_grading' === $opened['status'] && false === $opened['expired'], 'A grader opening an attempt whose time has run out closes it.' );

// A save after the time has run out is refused, and the attempt is closed.
$fifth    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0005' ], 8 );
$fifth_id = (int) $fifth['id'];
$run_out( $fifth_id );
$late = $service->save_response( 74, $fifth_id, $essay['item_uuid'], [ 'response' => [ 'text' => 'Too late.' ], 'expected_attempt_revision' => 1 ], 8 );
$assert( is_wp_error( $late ) && 'assessment_deadline_passed' === $late->get_error_code() && 'needs_grading' === $attempts->rows[ $fifth_id ]['status'], 'A save after the time has run out is refused, and the attempt is closed.' );

// Nobody opens the sixth attempt; the hourly job closes it, and then has nothing left to close.
$sixth    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0006' ], 8 );
$sixth_id = (int) $sixth['id'];
$run_out( $sixth_id );
$assert( 1 === $job->close_due_attempts( 100 ) && 'needs_grading' === $attempts->rows[ $sixth_id ]['status'], 'The hourly job closes the attempt whose time has run out.' );
$assert( 0 === $job->close_due_attempts( 100 ), 'The hourly job has nothing left to close.' );

// An attempt still in time is left alone by the job, and graders' queue lists work in progress.
$seventh    = $service->start( 74, 3, [ 'idempotency_key' => 'timeout-start-0007' ], 8 );
$seventh_id = (int) $seventh['id'];
$assert( 0 === $job->close_due_attempts( 100 ) && 'in_progress' === $attempts->rows[ $seventh_id ]['status'], 'The hourly job leaves an attempt still in time alone.' );

// The page's last save may arrive a few seconds late: it is kept, and nothing closes the attempt before it.
$now = time();
$attempts->rows[ $seventh_id ]['started_at']         = gmdate( 'Y-m-d H:i:s', $now - 1805 );
$attempts->rows[ $seventh_id ]['server_deadline_at'] = gmdate( 'Y-m-d H:i:s', $now - 5 );
$ended = $service->get( 74, $seventh_id, 8 );
$assert( 'in_progress' === $ended['status'] && true === $ended['expired'] && 0 === $job->close_due_attempts( 100 ), 'Seconds after the deadline the attempt says its time is over and is still open for the last save.' );
$last_save = $service->save_response( 74, $seventh_id, $essay['item_uuid'], [ 'response' => [ 'text' => 'My last words.' ], 'expected_attempt_revision' => 1 ], 8 );
$assert( ! is_wp_error( $last_save ), 'The last save is kept although it arrived seconds after the deadline.' );
$closed_by_page = $service->submit( 74, $seventh_id, [ 'expected_attempt_revision' => 2 ], 8 );
$assert( ! is_wp_error( $closed_by_page ) && 'needs_grading' === $closed_by_page['status'], 'The submission that follows is accepted with a required question left empty.' );
$statuses = defined( 'IARF_LMS_Assessment_Attempt_Repository::GRADING_QUEUE_STATUSES' ) ? IARF_LMS_Assessment_Attempt_Repository::GRADING_QUEUE_STATUSES : [];
$assert( in_array( 'in_progress', $statuses, true ), 'The grading queue lists attempts in progress.' );

// The hourly job is registered with WordPress and scheduled hourly.
IARF_LMS_Assessment_Service::register_hooks();
IARF_LMS_Assessment_Service::ensure_time_out_schedule();
$hooked = array_filter(
	$GLOBALS['quiz_fake_actions'] ?? [],
	static fn( $action ) => 'iarf_lms_assessment_time_out' === $action[0] && [ 'IARF_LMS_Assessment_Attempt_Service', 'run_time_out_job' ] === $action[1]
);
$assert( 1 === count( $hooked ), 'The time-out job runs on its hook.' );
$assert( 'hourly' === ( $GLOBALS['quiz_fake_scheduled']['iarf_lms_assessment_time_out'][1] ?? '' ), 'The time-out job is scheduled hourly.' );

fwrite( STDOUT, "lms_attempt_time_out_test: {$assertion_count} assertions passed\n" );
