<?php
/**
 * A finalised grade releases the result; written feedback waits for return.
 *
 * Course Work used to show every finalised attempt as "awaiting feedback"
 * until staff also pressed "Return to participant", even though the course
 * was already completed and the certificate issued. Now `auto_graded`,
 * `graded` and `returned` count as a released result, `submitted` and
 * `needs_grading` stay awaiting feedback, and manual attempts carry a
 * separate `feedback_pending` flag until returned.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};

// The private projections are the learner-facing read contract; exercise them
// directly with in-memory attempts (no repositories are touched on these paths).
$service  = new IARF_LMS_Assessment_Attempt_Service( new stdClass(), new stdClass(), new stdClass(), new stdClass() );
$call     = static function ( string $method, array $args ) use ( $service ): mixed {
	$reflection = new ReflectionMethod( $service, $method );
	$reflection->setAccessible( true );
	return $reflection->invokeArgs( $service, $args );
};
$state_of = static fn( array $attempt ): string => $call( 'course_work_state', array( array(), $attempt ) ); // phpcs:ignore WordPress.CodeAnalysis.EmptyMethod -- Helper name mirrors the service under test.
$summary_of = static fn( array $attempt ): array => $call( 'attempt_summary', array( $attempt ) );
$learner_of = static fn( array $attempt, array $responses ): array => $call( 'learner_attempt_projection', array( $attempt, $responses, array(), array(), 8 ) );

$choice_item = array(
	'item_uuid' => '11111111-1111-1111-1111-111111111111',
	'item_type' => 'single_choice',
	'prompt' => 'Choose one.',
	'points' => 10,
	'options' => array(),
	'settings' => array( 'required' => true ),
);
$manual_item = array(
	'item_uuid' => '22222222-2222-2222-2222-222222222222',
	'item_type' => 'short_answer',
	'prompt' => 'Explain.',
	'points' => 5,
	'options' => array(),
	'settings' => array( 'required' => true ),
);

$make_attempt = static function ( string $status, array $items, bool $passed = true ) use ( $choice_item ): array {
	return array(
		'id' => 5,
		'course_id' => 74,
		'assessment_placement_id' => 3,
		'user_id' => 8,
		'attempt_number' => 1,
		'attempt_revision' => 4,
		'status' => $status,
		'started_at' => '2026-12-09 10:00:00',
		'submitted_at' => '2026-12-09 10:05:00',
		'graded_at' => '2026-12-09 11:00:00',
		'returned_at' => 'returned' === $status ? '2026-12-09 12:00:00' : null,
		'server_deadline_at' => null,
		'points_earned' => 12.0,
		'points_possible' => 15.0,
		'passed' => $passed,
		'attempt_snapshot' => array(
			'assessment' => array(
				'id' => 20,
				'assessment_type' => 'quiz',
				'evaluation_mode' => 'graded',
				'title' => 'Quiz',
				'instructions' => '',
				'items' => $items,
			),
			'policy' => array( 'feedback_mode' => 'after_grading' ),
			'rubric' => array(),
		),
	);
};

$responses_for = static function ( array $items ) use ( $manual_item ): array {
	$responses = array();
	foreach ( $items as $item ) {
		$is_manual = (string) $item['item_uuid'] === (string) $manual_item['item_uuid'];
		$responses[] = array(
			'item_uuid' => $item['item_uuid'],
			'response' => $is_manual ? array( 'text' => 'My answer.' ) : array( 'selected_option_uuid' => 'option-1' ),
			'last_saved_at' => '2026-12-09 10:04:00',
			'grader_feedback' => $is_manual ? 'Written feedback from the grader.' : '',
			'auto_points' => $is_manual ? 0.0 : 10.0,
			'manual_points' => $is_manual ? 2.0 : 0.0,
		);
	}
	return $responses;
};

$failure = null;
try {
	// Auto-only quiz: submission auto-grades it, so it shows completed.
	$auto = $make_attempt( 'auto_graded', array( $choice_item ) );
	$assert_same( 'completed', $state_of( $auto ), 'An auto-graded quiz must show completed in Course Work.' );
	$summary = $summary_of( $auto );
	$assert_same( false, $summary['feedback_pending'], 'An auto-only quiz has no feedback to wait for.' );
	$assert_same( 12.0, $summary['points_earned'], 'An auto-graded quiz must release its score.' );
	$assert_same( true, $summary['passed'], 'An auto-graded quiz must release its pass result.' );

	// Work submitted but not yet graded stays awaiting feedback.
	$submitted = $make_attempt( 'submitted', array( $choice_item ) );
	$assert_same( 'awaiting_feedback', $state_of( $submitted ), 'Submitted ungraded work must stay awaiting feedback.' );

	// Mixed quiz, grade finalised but not returned: the result is released,
	// the written feedback is still pending and hidden.
	$graded = $make_attempt( 'graded', array( $choice_item, $manual_item ) );
	$assert_same( 'completed', $state_of( $graded ), 'A finalised mixed quiz must show completed, not awaiting feedback.' );
	$summary = $summary_of( $graded );
	$assert_same( true, $summary['feedback_pending'], 'A finalised mixed quiz must flag its written feedback as pending.' );
	$assert_same( 12.0, $summary['points_earned'], 'A finalised mixed quiz must release its score.' );
	$assert_same( true, $summary['passed'], 'A finalised mixed quiz must release its pass result.' );
	$learner = $learner_of( $graded, $responses_for( array( $choice_item, $manual_item ) ) );
	$assert_same( true, $learner['feedback_pending'], 'The learner projection must flag pending written feedback.' );
	$assert_same( 12.0, $learner['points_earned'], 'The learner projection must release the finalised score.' );
	$assert_same( true, $learner['passed'], 'The learner projection must release the finalised pass result.' );
	$manual_response = $learner['responses'][1] ?? array();
	$assert_same( '', $manual_response['feedback'] ?? null, 'Written feedback must stay hidden until the attempt is returned.' );
	$assert_same( 2.0, $manual_response['points'] ?? null, 'Released manual points must be visible before return.' );

	// An activity that never releases feedback has none to wait for, and its times are sent with their zone.
	$silent = $graded;
	$silent['attempt_snapshot']['policy']['feedback_mode'] = 'never';
	$assert_same( false, $summary_of( $silent )['feedback_pending'], 'An activity that never releases feedback must not promise any.' );
	$stamped                      = $responses_for( array( $choice_item ) );
	$stamped[0]['last_saved_at']  = '2026-12-26 04:00:00';
	$assert_same( '2026-12-26T04:00:00Z', $learner_of( $graded, $stamped )['responses'][0]['saved_at'], 'The time of a saved answer must carry its zone.' );

	// Mixed quiz still needing a grader: nothing is released yet.
	$needs_grading = $make_attempt( 'needs_grading', array( $choice_item, $manual_item ), false );
	$assert_same( 'awaiting_feedback', $state_of( $needs_grading ), 'Work needing grading must stay awaiting feedback.' );
	$summary = $summary_of( $needs_grading );
	$assert_same( true, $summary['feedback_pending'], 'Ungraded manual work must flag pending feedback.' );
	$assert_same( null, $summary['points_earned'], 'An ungraded attempt must not release a score.' );
	$assert_same( null, $summary['passed'], 'An ungraded attempt must not release a pass result.' );
	$learner = $learner_of( $needs_grading, $responses_for( array( $choice_item, $manual_item ) ) );
	$assert_same( null, $learner['passed'], 'The learner projection must not release an ungraded result.' );
	$assert_same( '', $learner['responses'][1]['feedback'] ?? null, 'Ungraded written feedback must stay hidden.' );

	// Returned attempt: its own state, no pending feedback, feedback visible.
	$returned = $make_attempt( 'returned', array( $choice_item, $manual_item ) );
	$assert_same( 'returned', $state_of( $returned ), 'A returned attempt must keep its returned state.' );
	$summary = $summary_of( $returned );
	$assert_same( false, $summary['feedback_pending'], 'A returned attempt has no pending feedback.' );
	$learner = $learner_of( $returned, $responses_for( array( $choice_item, $manual_item ) ) );
	$assert_same( false, $learner['feedback_pending'], 'The returned learner projection must clear pending feedback.' );
	$assert_same( 'Written feedback from the grader.', $learner['responses'][1]['feedback'] ?? null, 'Returned written feedback must be visible.' );
} catch ( Throwable $error ) {
	$failure = $error;
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL LMS attempt result release: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS LMS attempt result release ({$assertion_count} assertions).\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed CLI-only assertion receipt.
