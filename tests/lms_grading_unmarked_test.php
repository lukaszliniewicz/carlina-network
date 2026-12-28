<?php
/**
 * A grader's draft marks only the answers that have points.
 *
 * An answer saved without points stays unmarked, its feedback is kept, and
 * finalising names it. A cleared mark returns the answer to unmarked.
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

$first     = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'short_answer', 5 );
$second    = quiz_fake_item( 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'long_answer', 5 );
$published = quiz_fake_publish(
	[ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ],
	[ $first, $second ]
);
$assessments->revisions[9] = $published['revision'];

$started    = $service->start( 74, 3, [ 'idempotency_key' => 'unmarked-start-0001' ], 8 );
$attempt_id = (int) $started['id'];
$service->save_response( 74, $attempt_id, $first['item_uuid'], [ 'response' => [ 'text' => 'First answer.' ], 'expected_attempt_revision' => 1 ], 8 );
$service->save_response( 74, $attempt_id, $second['item_uuid'], [ 'response' => [ 'text' => 'Second answer.' ], 'expected_attempt_revision' => 2 ], 8 );
$submitted = $service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 3 ], 8 );
$assert( ! is_wp_error( $submitted ) && 'needs_grading' === $submitted['status'], 'The attempt awaits grading.' );

$draft = $grading->save_draft(
	74,
	$attempt_id,
	[
		'expected_attempt_revision' => 4,
		'responses'                 => [
			[ 'item_uuid' => $first['item_uuid'], 'manual_points' => 3, 'feedback' => 'Clear.' ],
			[ 'item_uuid' => $second['item_uuid'], 'feedback' => 'Add an example.' ],
		],
	],
	99
);
$assert( ! is_wp_error( $draft ), 'The draft is saved.' );
$by_item = [];
foreach ( $draft['responses'] as $response ) {
	$by_item[ $response['item_uuid'] ] = $response;
}
$assert( 'draft' === $by_item[ $first['item_uuid'] ]['grading_status'] && 3.0 === $by_item[ $first['item_uuid'] ]['points'], 'An answer given points is drafted with them.' );
$assert( 'ungraded' === $by_item[ $second['item_uuid'] ]['grading_status'], 'An answer saved without points is not drafted.' );
$assert( false === $by_item[ $second['item_uuid'] ]['graded'] && null === $by_item[ $second['item_uuid'] ]['points'], 'An answer saved without points reads as unmarked, not zero.' );
$assert( 'Add an example.' === $by_item[ $second['item_uuid'] ]['grader_feedback'], 'Feedback on an unmarked answer is kept.' );

$unfinished = $grading->finalize( 74, $attempt_id, [ 'expected_attempt_revision' => 5 ], 99 );
$assert( is_wp_error( $unfinished ) && 'grades_missing' === $unfinished->get_error_code(), 'Finalising refuses the unmarked answer.' );
$assert( [ $second['item_uuid'] ] === $unfinished->get_error_data()['params']['items'], 'Only the unmarked answer is named.' );

$cleared = $grading->save_draft(
	74,
	$attempt_id,
	[
		'expected_attempt_revision' => 5,
		'responses'                 => [ [ 'item_uuid' => $first['item_uuid'], 'manual_points' => null ] ],
	],
	99
);
$assert( ! is_wp_error( $cleared ), 'A cleared mark is saved.' );
$by_item = [];
foreach ( $cleared['responses'] as $response ) {
	$by_item[ $response['item_uuid'] ] = $response;
}
$assert( 'ungraded' === $by_item[ $first['item_uuid'] ]['grading_status'] && null === $by_item[ $first['item_uuid'] ]['points'], 'A cleared mark returns the answer to unmarked.' );
$assert( 'Clear.' === $by_item[ $first['item_uuid'] ]['grader_feedback'], 'Feedback survives a cleared mark.' );

fwrite( STDOUT, "lms_grading_unmarked_test: {$assertion_count} assertions passed\n" );
