<?php
/**
 * Written answers and grader feedback are stored as they were typed.
 *
 * Both screens show the text as plain text, so the filter that was applied on
 * the way in only changed what people wrote: '&' came back as '&amp;', and a
 * '<' that did not start a tag cut the rest of the sentence. The text is now
 * stored as typed, after a check that it is valid UTF-8.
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

$essay     = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'long_answer', 5 );
$published = quiz_fake_publish( [ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ], [ $essay ] );
$assessments->revisions[9] = $published['revision'];

$typed = "If x <5 then we wait. The rest of my essay. Tom & Jerry say <3 \"hi\" and café ✓";

$started    = $service->start( 74, 3, [ 'idempotency_key' => 'typed-start-0001' ], 8 );
$attempt_id = (int) $started['id'];
$saved      = $service->save_response( 74, $attempt_id, $essay['item_uuid'], [ 'response' => [ 'text' => $typed ], 'expected_attempt_revision' => 1 ], 8 );
$assert( ! is_wp_error( $saved ), 'The answer is saved.' );
$assert( $typed === $saved['responses'][0]['response']['text'], 'The learner\'s answer comes back exactly as typed.' );

$broken = $service->save_response( 74, $attempt_id, $essay['item_uuid'], [ 'response' => [ 'text' => "Not UTF-8: \xC3\x28" ], 'expected_attempt_revision' => 2 ], 8 );
$assert( is_wp_error( $broken ) && 'assessment_response_encoding' === $broken->get_error_code(), 'An answer that is not UTF-8 is refused.' );
$assert( $typed === $service->get( 74, $attempt_id, 8 )['responses'][0]['response']['text'], 'A refused answer leaves the saved one in place.' );

$submitted = $service->submit( 74, $attempt_id, [ 'expected_attempt_revision' => 2 ], 8 );
$assert( ! is_wp_error( $submitted ) && 'needs_grading' === $submitted['status'], 'The attempt awaits grading.' );

$feedback = 'Check the step where x <5 and say why & how.';
$draft    = $grading->save_draft( 74, $attempt_id, [
	'expected_attempt_revision' => 3,
	'responses'                 => [ [ 'item_uuid' => $essay['item_uuid'], 'manual_points' => 3, 'feedback' => $feedback ] ],
], 99 );
$assert( ! is_wp_error( $draft ), 'The grader\'s draft is saved.' );
$stored = null;
foreach ( $grading->attempt( 74, $attempt_id, 99 )['responses'] as $response ) {
	$stored = $response['grader_feedback'];
}
$assert( $feedback === $stored, 'The grader\'s feedback is stored exactly as typed.' );

fwrite( STDOUT, "lms_answer_text_as_typed_test: {$assertion_count} assertions passed\n" );
