<?php
/**
 * A voided attempt gives the learner the activity back.
 *
 * Voiding is the grader's second chance. The attempt no longer counts towards
 * the limit, the activity reads as available again, and the learner can start
 * a new attempt. Its number is one past the highest so far, so a voided number
 * is never reused.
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
$published = quiz_fake_publish( [ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ], [ $choice ] );
$assessments->revisions[9] = $published['revision'];

/** The Course Work entry of the one placement, wherever its state puts it. */
$entry_of = static function ( array $work ): array {
	foreach ( $work['groups'] as $group ) {
		foreach ( $group as $entry ) {
			return $entry;
		}
	}
	return [];
};

// The first attempt is taken and answered, so the single attempt is used.
$first = $service->start( 74, 3, [ 'idempotency_key' => 'voided-start-0001' ], 8 );
$assert( ! is_wp_error( $first ) && 1 === (int) $first['attempt_number'], 'The first attempt is number 1.' );
$first_id = (int) $first['id'];
$service->save_response( 74, $first_id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], 8 );
$submitted = $service->submit( 74, $first_id, [ 'expected_attempt_revision' => 2 ], 8 );
$assert( ! is_wp_error( $submitted ), 'The first attempt is submitted.' );

$before = $entry_of( $service->course_work( 74, 8 ) );
$assert( 'completed' === $before['state'] && 1 === $before['attempts_used'], 'A used single attempt reads as completed.' );
$refused = $service->start( 74, 3, [ 'idempotency_key' => 'voided-start-0002' ], 8 );
$assert( is_wp_error( $refused ) && 'attempt_limit_reached' === $refused->get_error_code(), 'No second attempt starts while the limit is used.' );

// The grader voids it: it no longer counts, and the activity is open again.
$voided = $grading->void( 74, $first_id, [ 'reason' => 'Second chance for this learner', 'expected_attempt_revision' => 3 ], 99 );
$assert( ! is_wp_error( $voided ) && 'voided' === $voided['status'], 'The attempt is voided.' );

$after = $entry_of( $service->course_work( 74, 8 ) );
$assert( 'available' === $after['state'], 'A voided latest attempt reads as available.' );
$assert( 0 === $after['attempts_used'] && null === $after['attempt'], 'A voided attempt does not count and is not shown as the current one.' );

$second = $service->start( 74, 3, [ 'idempotency_key' => 'voided-start-0003' ], 8 );
$assert( ! is_wp_error( $second ), 'The learner can start again after a void: ' . ( is_wp_error( $second ) ? $second->get_error_code() : '' ) );
$assert( 2 === (int) $second['attempt_number'], 'The new attempt takes the next number, not the voided one again.' );
$assert( 'in_progress' === $second['status'], 'The new attempt is in progress.' );
$assert( 'in_progress' === $entry_of( $service->course_work( 74, 8 ) )['state'], 'Course Work shows the new attempt as in progress.' );

// The limit counts the attempts that are not voided: the new one uses it again.
$service->save_response( 74, (int) $second['id'], $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o2' ], 'expected_attempt_revision' => 1 ], 8 );
$second_submitted = $service->submit( 74, (int) $second['id'], [ 'expected_attempt_revision' => 2 ], 8 );
$assert( ! is_wp_error( $second_submitted ), 'The second attempt is submitted.' );
$blocked = $service->start( 74, 3, [ 'idempotency_key' => 'voided-start-0004' ], 8 );
$assert( is_wp_error( $blocked ) && 'attempt_limit_reached' === $blocked->get_error_code(), 'The limit applies again once the new attempt is used.' );

fwrite( STDOUT, "lms_attempt_voided_restart_test: {$assertion_count} assertions passed\n" );
