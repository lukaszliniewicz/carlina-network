<?php
/**
 * A completion rule on a repeated session is met by a completed or waived tick
 * on any of its time slots, as session progress already counts it. A rule on
 * one time slot still needs that slot, and a slot the published plan does not
 * have does not count.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/completion/class-completion-rule-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/completion/class-completion-rule-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php';

/** The statements the evaluator runs: the learner's item ticks and an empty rollup. */
final class Slot_Completion_Fake_Wpdb {
	public $prefix = 'wp_';
	public $last_error = '';
	public $items = [];
	public $updates = [];

	public function prepare( $query, ...$args ) {
		unset( $args );
		return $query;
	}

	public function get_row( $query, $output = null ) {
		unset( $output );
		if ( false !== strpos( $query, 'iarf_lms_participant_rollups' ) ) {
			return [ 'completion_status' => 'not_started', 'last_activity_at' => null, 'completed_required_items' => 0, 'live_minutes_attended' => 0, 'active_learning_seconds' => 0, 'video_unique_seconds' => 0 ];
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		unset( $output );
		if ( false !== strpos( $query, 'iarf_lms_learner_item_progress' ) ) {
			return $this->items;
		}
		return [];
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
		return 1;
	}
}

/** Stands in for the learning repository: one enrolment and an evidence recompute that always succeeds. */
final class Slot_Completion_Fake_Learning {
	public function enrollment( $course_id, $user_id ) {
		return [ 'id' => 7, 'course_id' => (int) $course_id, 'user_id' => (int) $user_id, 'status' => 'active' ];
	}

	public function recompute_evidence_rollup( array $enrollment ) {
		unset( $enrollment );
		return true;
	}
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

// The published plan: Session B repeats on two time slots (5 and 6).
$plan = [
	[ 'id' => 1, 'parent_id' => 0, 'title' => 'Session A', 'sort_order' => 1 ],
	[ 'id' => 2, 'parent_id' => 0, 'title' => 'Session B', 'sort_order' => 2 ],
	[ 'id' => 5, 'parent_id' => 2, 'title' => 'Session B, 14 May', 'sort_order' => 1 ],
	[ 'id' => 6, 'parent_id' => 2, 'title' => 'Session B, 21 May', 'sort_order' => 2 ],
];
$snapshot_with = static function ( array $rules ) use ( $plan ) {
	return [
		'syllabus' => $plan,
		'learning_operations' => [
			'profile' => [ 'progress_mode' => 'pass_fail' ],
			'completion_rule_set' => [ 'rules' => [ 'version' => 1, 'operator' => 'all', 'rules' => $rules ] ],
		],
	];
};
$session_b_rule = [ [ 'type' => 'syllabus_item_completed', 'syllabus_id' => 2 ] ];
$slot_5_rule    = [ [ 'type' => 'syllabus_item_completed', 'syllabus_id' => 5 ] ];

$wpdb        = new Slot_Completion_Fake_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$service     = new IARF_LMS_Completion_Rule_Service( new stdClass(), new Slot_Completion_Fake_Learning() );

$status_for = static function ( array $items ) use ( $service, $wpdb ) {
	$wpdb->items = $items;
	$result      = $service->evaluate_learner( 74, 9, true );
	return is_array( $result ) ? $result['status'] : 'disabled';
};

// A tick on one time slot completes the repeated session it belongs to.
IARF_LMS_Publication_Service::$snapshot = $snapshot_with( $session_b_rule );
$assert( 'completed' === $status_for( [ [ 'syllabus_id' => 5, 'status' => 'completed' ] ] ), 'A completed time slot meets a rule on its session.' );
$assert( 'completed' === $status_for( [ [ 'syllabus_id' => 6, 'status' => 'waived' ] ] ), 'A waived time slot meets a rule on its session, whichever slot it is.' );
$assert( 'in_progress' === $status_for( [ [ 'syllabus_id' => 5, 'status' => 'in_progress' ] ] ), 'An unfinished time slot does not meet a rule on its session.' );
$assert( 'in_progress' === $status_for( [ [ 'syllabus_id' => 9, 'status' => 'completed' ] ] ), 'A time slot the published plan does not have does not count.' );

// The rule on the session itself still counts a tick on the session row.
$assert( 'completed' === $status_for( [ [ 'syllabus_id' => 2, 'status' => 'completed' ] ] ), 'A tick on the session row itself still meets its rule.' );

// A rule on one time slot needs that slot; a sibling slot does not meet it.
IARF_LMS_Publication_Service::$snapshot = $snapshot_with( $slot_5_rule );
$assert( 'in_progress' === $status_for( [ [ 'syllabus_id' => 6, 'status' => 'completed' ] ] ), 'A sibling time slot does not meet a rule on a different time slot.' );
$assert( 'completed' === $status_for( [ [ 'syllabus_id' => 5, 'status' => 'completed' ] ] ), 'The time slot named in the rule meets it.' );

// The same rule through satisfaction(), which the record and progress use.
IARF_LMS_Publication_Service::$snapshot = $snapshot_with( $session_b_rule );
$wpdb->items = [ [ 'syllabus_id' => 6, 'status' => 'completed' ] ];
$satisfaction = $service->satisfaction( 74, 9 );
$assert( is_array( $satisfaction ) && true === $satisfaction['passed'] && 1 === $satisfaction['rules_met'], 'Satisfaction counts a time slot tick towards the session rule.' );

fwrite( STDOUT, "lms_time_slot_completion_test: {$assertion_count} assertions passed\n" );
