<?php
/**
 * The shapes the learner's Course Work page and the grading screens build on.
 *
 * A Course Work item says how long and how often an activity may be taken and
 * how it is scored. An attempt says when its time ends, whether that time has
 * passed, and how each answer stands. A teacher reads a response as unmarked
 * until somebody marks it, and finalising names every unmarked item.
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

$wpdb                      = new Quiz_Fake_Wpdb();
$wpdb->course_row          = [ 'id' => 74, 'status' => 'published', 'published_revision_id' => 12, 'slug' => 'course', 'title' => 'Course' ];
$GLOBALS['wpdb']           = $wpdb;
$attempts                  = new Quiz_Fake_Attempts();
$assessments               = new Quiz_Fake_Assessments();
$learning                  = new Quiz_Fake_Learning();
$artifacts                 = new Quiz_Fake_Artifacts();
$service                   = new IARF_LMS_Assessment_Attempt_Service( $attempts, $assessments, $learning, $artifacts );
$grading                   = new IARF_LMS_Assessment_Grading_Service( $attempts, $learning, $artifacts );

$short  = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'short_answer', 5 );
$long   = quiz_fake_item( 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'long_answer', 5 );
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

$published = quiz_fake_publish(
	[ 'attempt_policy' => [ 'max_attempts' => 2, 'time_limit_minutes' => 30 ], 'evaluation_mode' => 'graded' ],
	[ $short, $long, $choice ]
);
$assessments->revisions[9] = $published['revision'];

$pass_fail_revision                                      = $published['revision'];
$pass_fail_revision['id']                                = 10;
$pass_fail_revision['assessment']['settings']['evaluation_mode'] = 'pass_fail';
$pass_fail_revision['assessment']['settings']['attempt_policy']  = [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ];
$assessments->revisions[10]                              = $pass_fail_revision;
$pass_fail_placement                                     = $published['placement'];
$pass_fail_placement['id']                               = 4;
$pass_fail_placement['placement_uuid']                   = '44444444-4444-4444-4444-444444444444';
$pass_fail_placement['assessment_revision_id']           = 10;
IARF_LMS_Publication_Service::$snapshot['learning_operations']['placements'][] = $pass_fail_placement;

// Course Work: the limits and the result kind of each activity.
$work = $service->course_work( 74, 8 );
$by_placement = [];
foreach ( $work['groups'] as $group ) {
	foreach ( $group as $entry ) {
		$by_placement[ $entry['placement_id'] ] = $entry;
	}
}
$graded = $by_placement[3];
$assert( 30 === $graded['time_limit_minutes'], 'A time limit in minutes is listed on the item.' );
$assert( 2 === $graded['max_attempts'], 'The attempt limit is listed on the item.' );
$assert( 0 === $graded['attempts_used'], 'No attempt has been used yet.' );
$assert( 'points' === $graded['result_kind'], 'A graded activity is a points result.' );
$assert( null === $graded['lock'], 'An open activity has no lock.' );
$pass_fail = $by_placement[4];
$assert( null === $pass_fail['time_limit_minutes'], 'No time limit is null, not zero.' );
$assert( 1 === $pass_fail['max_attempts'], 'The placement reads its own attempt limit.' );
$assert( 'pass_fail' === $pass_fail['result_kind'], 'A pass/fail review is a pass_fail result.' );

// The learner's attempt: its deadline, the server's clock and the answer states.
$started = $service->start( 74, 3, [ 'idempotency_key' => 'quiz-start-0001' ], 8 );
$assert( ! is_wp_error( $started ), 'The attempt starts.' );
$attempt_id = (int) $started['id'];
$assert( is_string( $started['deadline_at'] ) && str_ends_with( $started['deadline_at'], 'Z' ), 'The deadline is UTC with a Z.' );
$assert( is_string( $started['server_now'] ) && str_ends_with( $started['server_now'], 'Z' ), 'The server clock is UTC with a Z.' );
$assert( false === $started['expired'], 'A fresh attempt has not expired.' );
$assert( null === $started['learner_note'], 'No note has been written yet.' );

$saved = $service->save_response( 74, $attempt_id, $short['item_uuid'], [ 'response' => [ 'text' => 'Written answer.' ], 'expected_attempt_revision' => 1 ], 8 );
$assert( ! is_wp_error( $saved ), 'The written answer is saved.' );
$states = [];
foreach ( $saved['responses'] as $response ) {
	$states[ $response['item_uuid'] ] = $response['state'];
}
$assert( 'answered' === $states[ $short['item_uuid'] ], 'A saved answer carries the state answered.' );

// In time, unanswered required items refuse the submission and name themselves.
$refused = $service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 2 ], 8 );
$assert( is_wp_error( $refused ) && 'answers_missing' === $refused->get_error_code(), 'Missing required answers are refused in time.' );
$assert( [ $long['item_uuid'], $choice['item_uuid'] ] === $refused->get_error_data()['params']['items'], 'The refusal lists the unanswered items under params.items.' );

$service->save_response( 74, $attempt_id, $long['item_uuid'], [ 'response' => [ 'text' => 'Long answer.' ], 'expected_attempt_revision' => 2 ], 8 );
$service->save_response( 74, $attempt_id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 3 ], 8 );
$submitted = $service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 4 ], 8 );
$assert( ! is_wp_error( $submitted ) && 'needs_grading' === $submitted['status'], 'A complete attempt with written answers awaits grading.' );

// The grader's view: unmarked responses carry no points, the auto-scored one does.
$teacher = $grading->attempt( 74, $attempt_id, 99 );
$assert( ! is_wp_error( $teacher ), 'The grader reads the attempt.' );
$teacher_by_item = [];
foreach ( $teacher['responses'] as $response ) {
	$teacher_by_item[ $response['item_uuid'] ] = $response;
}
$assert( false === $teacher_by_item[ $short['item_uuid'] ]['graded'] && null === $teacher_by_item[ $short['item_uuid'] ]['points'], 'An unmarked response is not graded and has no points.' );
$assert( true === $teacher_by_item[ $choice['item_uuid'] ]['graded'] && 4.0 === $teacher_by_item[ $choice['item_uuid'] ]['points'], 'An auto-scored response is graded with its points.' );
$assert( is_string( $teacher['deadline_at'] ) && str_ends_with( $teacher['deadline_at'], 'Z' ) && false === $teacher['expired'], 'The grader sees the deadline and that it has not passed.' );

// Finalising names every unmarked item, not only the first.
$unfinished = $grading->finalize( 74, $attempt_id, [ 'expected_attempt_revision' => 5 ], 99 );
$assert( is_wp_error( $unfinished ) && 'grades_missing' === $unfinished->get_error_code(), 'Finalising refuses unmarked responses.' );
$assert( 400 === $unfinished->get_error_data()['status'], 'Unmarked responses are a 400.' );
$assert( [ $short['item_uuid'], $long['item_uuid'] ] === $unfinished->get_error_data()['params']['items'], 'Every unmarked item is named under params.items.' );

fwrite( STDOUT, "lms_attempt_shapes_contract_test: {$assertion_count} assertions passed\n" );
