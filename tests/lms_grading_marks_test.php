<?php
/**
 * A rubric marks an item only through its criteria.
 *
 * Saving a grader's draft used to mark every rubric item as drafted, even one
 * with no criterion scored, so the item looked graded and its points read zero.
 * Such an item now stays unmarked, and finalising names it.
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

$scored_item   = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'short_answer', 5 );
$unscored_item = quiz_fake_item( 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'long_answer', 5 );
$rubric        = [
	[ 'criterion_uuid' => 'dddddddd-dddd-dddd-dddd-dddddddddddd', 'item_uuid' => $scored_item['item_uuid'], 'title' => 'Accuracy', 'points' => 3, 'levels' => [] ],
	[ 'criterion_uuid' => 'eeeeeeee-eeee-eeee-eeee-eeeeeeeeeeee', 'item_uuid' => $unscored_item['item_uuid'], 'title' => 'Depth', 'points' => 3, 'levels' => [] ],
];
$published     = quiz_fake_publish(
	[ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded', 'rubric' => $rubric ],
	[ $scored_item, $unscored_item ]
);
$assessments->revisions[9] = $published['revision'];

$started    = $service->start( 74, 3, [ 'idempotency_key' => 'rubric-start-0001' ], 8 );
$attempt_id = (int) $started['id'];
$service->save_response( 74, $attempt_id, $scored_item['item_uuid'], [ 'response' => [ 'text' => 'First answer.' ], 'expected_attempt_revision' => 1 ], 8 );
$service->save_response( 74, $attempt_id, $unscored_item['item_uuid'], [ 'response' => [ 'text' => 'Second answer.' ], 'expected_attempt_revision' => 2 ], 8 );
$submitted = $service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 3 ], 8 );
$assert( ! is_wp_error( $submitted ) && 'needs_grading' === $submitted['status'], 'The attempt awaits grading.' );

// One criterion has been scored; the other item has none.
$attempts->rubric[ $attempt_id ] = [
	[ 'attempt_id' => $attempt_id, 'item_uuid' => $scored_item['item_uuid'], 'criterion_uuid' => $rubric[0]['criterion_uuid'], 'level_uuid' => '', 'points' => 2.0 ],
];
$draft = $grading->save_draft( 74, $attempt_id, [ 'expected_attempt_revision' => 4, 'responses' => [] ], 99 );
$assert( ! is_wp_error( $draft ), 'The draft is saved.' );
$by_item = [];
foreach ( $draft['responses'] as $response ) {
	$by_item[ $response['item_uuid'] ] = $response;
}
$assert( 'draft' === $by_item[ $scored_item['item_uuid'] ]['grading_status'], 'A scored criterion drafts its item.' );
$assert( 'ungraded' === $by_item[ $unscored_item['item_uuid'] ]['grading_status'], 'An item with no criterion scored is not drafted.' );
$assert( true === $by_item[ $scored_item['item_uuid'] ]['graded'] && 2.0 === $by_item[ $scored_item['item_uuid'] ]['points'], 'A criterion marks its item with the criterion points.' );
$assert( false === $by_item[ $unscored_item['item_uuid'] ]['graded'] && null === $by_item[ $unscored_item['item_uuid'] ]['points'], 'An item with no criterion scored stays unmarked.' );

$unfinished = $grading->finalize( 74, $attempt_id, [ 'expected_attempt_revision' => 5 ], 99 );
$assert( is_wp_error( $unfinished ) && 'grades_missing' === $unfinished->get_error_code(), 'Finalising refuses the unscored item.' );
$assert( [ $unscored_item['item_uuid'] ] === $unfinished->get_error_data()['params']['items'], 'Only the unscored item is named.' );

fwrite( STDOUT, "lms_grading_marks_test: {$assertion_count} assertions passed\n" );
