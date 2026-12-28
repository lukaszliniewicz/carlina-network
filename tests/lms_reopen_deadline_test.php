<?php
/**
 * A reopened attempt gets the deadline the grader sets, or none.
 *
 * Reopening used to leave the deadline of the first attempt in place, so a
 * learner asked to revise after a time limit or due date had passed saw "time
 * ended" and could not change anything. Reopening now takes an optional
 * deadline_at; without it the reopened attempt has no deadline.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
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
$published = quiz_fake_publish( [ 'attempt_policy' => [ 'max_attempts' => 3, 'time_limit_minutes' => 30 ], 'evaluation_mode' => 'graded' ], [ $choice ] );
$assessments->revisions[9] = $published['revision'];

// The first attempt is answered, graded and returned, and its time has since run out.
$started    = $service->start( 74, 3, [ 'idempotency_key' => 'reopen-start-0001' ], 8 );
$attempt_id = (int) $started['id'];
$service->save_response( 74, $attempt_id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o2' ], 'expected_attempt_revision' => 1 ], 8 );
$service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 2 ], 8 );
$grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => 3 ], 99 );
$attempts->rows[ $attempt_id ]['server_deadline_at'] = gmdate( 'Y-m-d H:i:s', time() - 600 );

// Reopened without a deadline: the learner can revise, and no deadline is shown.
$reopened = $grading->reopen( 74, $attempt_id, [ 'expected_attempt_revision' => 4 ], 99 );
$assert( ! is_wp_error( $reopened ) && 'reopened' === $reopened['status'], 'The attempt is reopened.' );
$assert( null === $reopened['server_deadline_at'], 'A reopened attempt without a new deadline has none.' );
$revised = $service->save_response( 74, $attempt_id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 5 ], 8 );
$assert( ! is_wp_error( $revised ), 'The learner can change an answer after a reopening: ' . ( is_wp_error( $revised ) ? $revised->get_error_code() : '' ) );
$assert( null === $revised['deadline_at'] && false === $revised['expired'], 'The learner sees no deadline on the reopened attempt.' );
$service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 6 ], 8 );
$grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => 7 ], 99 );

// A deadline the grader sets is the one the learner is shown and works to.
$new_deadline = time() + 3600;
$instant      = gmdate( 'Y-m-d\TH:i:s\Z', $new_deadline );
$second       = $grading->reopen( 74, $attempt_id, [ 'expected_attempt_revision' => 8, 'deadline_at' => $instant ], 99 );
$assert( ! is_wp_error( $second ) && $instant === $second['deadline_at'], 'The grader\'s deadline is kept as the reopened attempt\'s deadline.' );
$shown = $service->get( 74, $attempt_id, 8 );
$assert( $instant === $shown['deadline_at'] && false === $shown['expired'], 'The learner is shown the deadline the grader set.' );

// The learner resubmits and the work is returned again; a deadline that has already passed is refused.
$service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 9 ], 8 );
$grading->return_attempt( 74, $attempt_id, [ 'expected_attempt_revision' => 10 ], 99 );
$past    = gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 );
$refused = $grading->reopen( 74, $attempt_id, [ 'expected_attempt_revision' => 11, 'deadline_at' => $past ], 99 );
$assert( is_wp_error( $refused ) && 'deadline_at_invalid' === $refused->get_error_code(), 'A deadline in the past is refused.' );
$assert( 'returned' === $attempts->rows[ $attempt_id ]['status'], 'A refused reopening leaves the attempt returned.' );

fwrite( STDOUT, "lms_reopen_deadline_test: {$assertion_count} assertions passed\n" );
