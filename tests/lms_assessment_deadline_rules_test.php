<?php
/**
 * The rule for the deadline of an attempt in progress, and the moves that apply it.
 *
 * A published due date that moves later moves the deadline with it, never past
 * the attempt's time limit and never earlier than the deadline it has. A removed
 * date frees the attempt from the date and keeps its time limit. The published
 * version is read when the attempt is opened or near its deadline, not on every
 * save far from it, and a move is one conditional write that leaves the revision
 * alone.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-deadlines.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

// The rule alone: an attempt started at 17:45 with a 30-minute limit, due at 18:00 as the date stood.
$rule = static function ( array $overrides = [] ): array {
	return $overrides + [
		'id'                      => 1,
		'course_id'               => 74,
		'assessment_placement_id' => 3,
		'status'                  => 'in_progress',
		'started_at'              => '2027-01-20 17:45:00',
		'server_deadline_at'      => '2027-01-20 18:00:00',
		'attempt_snapshot'        => [ 'policy' => [ 'time_limit_minutes' => 30 ] ],
	];
};
$untimed = [ 'attempt_snapshot' => [ 'policy' => [ 'time_limit_minutes' => 0 ] ] ];
$rule_for = static fn ( array $attempt, ?string $due ): ?string => IARF_LMS_Assessment_Deadlines::deadline_for( $attempt, $due );

// An attempt that began with no deadline never gets one.
$assert( null === $rule_for( $rule( $untimed + [ 'server_deadline_at' => null ] ), '2027-01-20 20:00:00' ), 'An attempt that began with no deadline never gets one.' );

// A later date moves the deadline; an earlier one, or one still before the deadline, shortens nothing.
$assert( '2027-01-20 20:00:00' === $rule_for( $rule( $untimed ), '2027-01-20 20:00:00' ), 'A later date moves an untimed deadline.' );
$assert( '2027-01-20 18:00:00' === $rule_for( $rule( $untimed ), '2027-01-10 18:00:00' ), 'A date earlier than the deadline does not shorten it.' );
$assert( '2027-01-20 18:00:00' === $rule_for( $rule( $untimed ), '2027-01-15 18:00:00' ), 'A date between the first one and the deadline does not shorten it either.' );

// A timed attempt: the date moves it only as far as its time limit, which ends at 18:15.
$assert( '2027-01-20 18:15:00' === $rule_for( $rule(), '2027-01-20 20:00:00' ), 'A later date moves a timed attempt no further than its time limit.' );
$assert( '2027-01-20 18:05:00' === $rule_for( $rule(), '2027-01-20 18:05:00' ), 'A later date inside the time limit moves a timed attempt to that date.' );
$assert( '2027-01-20 18:00:00' === $rule_for( $rule(), '2027-01-20 17:50:00' ), 'An earlier date does not shorten a timed attempt.' );

// A removed date frees the attempt from the date: an untimed one has no deadline, a timed one keeps its time limit.
$assert( null === $rule_for( $rule( $untimed ), null ), 'A removed date frees an untimed attempt from its deadline.' );
$assert( null === $rule_for( $rule( $untimed ), '' ), 'An empty date is no date.' );
$assert( '2027-01-20 18:15:00' === $rule_for( $rule(), null ), 'A removed date frees a timed attempt from the date, not from its time limit.' );

// A deadline already later than the time limit is never brought back.
$beyond = $rule( [ 'server_deadline_at' => '2027-01-20 19:00:00' ] );
$assert( '2027-01-20 19:00:00' === $rule_for( $beyond, '2027-01-20 18:30:00' ), 'A deadline is never made earlier than the one the attempt has.' );
$assert( '2027-01-20 19:00:00' === $rule_for( $beyond, null ), 'A removed date does not make a deadline earlier either.' );

// A deadline that came from the time limit stays within it, whatever the date says.
$limited = $rule( [ 'server_deadline_at' => '2027-01-20 18:15:00' ] );
$assert( '2027-01-20 18:15:00' === $rule_for( $limited, '2027-01-20 18:30:00' ), 'A later date does not move a timed attempt past its time limit.' );

// Attempts that are no longer in progress keep what they have.
$assert( '2027-01-20 18:00:00' === $rule_for( $rule( [ 'status' => 'reopened' ] + $untimed ), '2027-01-25 18:00:00' ), 'A reopened attempt keeps the deadline it has.' );
$assert( '2027-01-20 18:00:00' === $rule_for( $rule( [ 'status' => 'needs_grading' ] + $untimed ), '2027-01-25 18:00:00' ), 'Work that is no longer in progress keeps its deadline.' );
$assert( null === $rule_for( $rule( [ 'status' => 'reopened', 'server_deadline_at' => null ] ), '2027-01-25 18:00:00' ), 'A reopened attempt without a deadline keeps none.' );

// The moves. The attempts are rows of the fake store; the published version is the snapshot the publication stand-in returns.
$attempts  = new Quiz_Fake_Attempts();
$deadlines = new IARF_LMS_Assessment_Deadlines( $attempts );
$when      = static fn ( int $seconds ): string => gmdate( 'Y-m-d H:i:s', time() + $seconds );
$learner   = 200;
$insert    = static function ( array $overrides ) use ( $attempts, &$learner ): int {
	$learner++;
	return $attempts->create( $overrides + [
		'assessment_id'             => 20,
		'assessment_revision_id'    => 9,
		'assessment_placement_id'   => 3,
		'course_id'                 => 74,
		'course_revision_id'        => 12,
		'placement_config_revision' => 1,
		'placement_checksum'        => 'placement-checksum',
		'enrollment_id'             => 9,
		'user_id'                   => $learner,
		'attempt_number'            => 1,
		'attempt_revision'          => 1,
		'status'                    => 'in_progress',
		'started_at'                => gmdate( 'Y-m-d H:i:s', time() - 600 ),
		'server_deadline_at'        => null,
		'points_possible'           => 5.0,
		'attempt_snapshot'          => [ 'policy' => [ 'time_limit_minutes' => 0 ] ],
		'idempotency_key'           => 'rule-key-' . $learner,
	] );
};
$publish   = static function ( array $placements ): void {
	IARF_LMS_Publication_Service::$snapshot = [ 'learning_operations' => [ 'placements' => $placements ] ];
};
$due_value = $when( 36000 );
$publish( [ [ 'id' => 3, 'due_at' => $due_value ] ] );

// A save far from the deadline does not read the published version.
$far    = $insert( [ 'server_deadline_at' => $when( 7200 ) ] );
$before = $attempts->rows[ $far ]['server_deadline_at'];
$deadlines->refresh( $attempts->get( 74, $far ) );
$assert( $before === $attempts->rows[ $far ]['server_deadline_at'], 'Far from its deadline, an attempt is not asked for the published date.' );

// Opening the attempt asks, however far off the deadline is; the move keeps the revision.
$opened = $insert( [ 'server_deadline_at' => $when( 7200 ) ] );
$moved  = $deadlines->refresh( $attempts->get( 74, $opened ), true );
$assert( $due_value === $attempts->rows[ $opened ]['server_deadline_at'] && $due_value === $moved['server_deadline_at'], 'Opening an attempt takes the published date, though its deadline is far off.' );
$assert( 1 === (int) $attempts->rows[ $opened ]['attempt_revision'], 'A move of the deadline does not change the attempt revision.' );

// Near the deadline a save asks, and the learner goes on.
$near = $insert( [ 'server_deadline_at' => $when( 300 ) ] );
$deadlines->refresh( $attempts->get( 74, $near ) );
$assert( $due_value === $attempts->rows[ $near ]['server_deadline_at'], 'Near the deadline a save takes the published date.' );

// A removed date frees an untimed attempt that is near its deadline.
$publish( [ [ 'id' => 3, 'due_at' => null ] ] );
$freed = $insert( [ 'server_deadline_at' => $when( 300 ) ] );
$deadlines->refresh( $attempts->get( 74, $freed ), true );
$assert( null === $attempts->rows[ $freed ]['server_deadline_at'], 'A removed date frees the attempt from its deadline.' );
$publish( [ [ 'id' => 3, 'due_at' => $due_value ] ] );

// A placement the published version does not list, or no published version at all, changes nothing.
$unlisted = $insert( [ 'server_deadline_at' => $when( 300 ) ] );
$stored   = $attempts->rows[ $unlisted ]['server_deadline_at'];
$publish( [ [ 'id' => 9, 'due_at' => $due_value ] ] );
$deadlines->refresh( $attempts->get( 74, $unlisted ), true );
$assert( $stored === $attempts->rows[ $unlisted ]['server_deadline_at'], 'A placement that the published version does not list keeps its deadline.' );
IARF_LMS_Publication_Service::$snapshot = [];
$deadlines->refresh( $attempts->get( 74, $unlisted ), true );
$assert( $stored === $attempts->rows[ $unlisted ]['server_deadline_at'], 'With no published version, the deadline is kept.' );
$publish( [ [ 'id' => 3, 'due_at' => $due_value ] ] );

// A deadline that another writer has moved meanwhile is read back, not overwritten.
$raced   = $insert( [ 'server_deadline_at' => $when( 300 ) ] );
$stale   = $attempts->get( 74, $raced );
$elsewhere = $when( 600 );
$attempts->rows[ $raced ]['server_deadline_at'] = $elsewhere;
$read    = $deadlines->refresh( $stale, true );
$assert( $elsewhere === $attempts->rows[ $raced ]['server_deadline_at'] && $elsewhere === $read['server_deadline_at'], 'A deadline that moved meanwhile is read back and not overwritten.' );

// A reopened attempt is never moved.
$reopened = $insert( [ 'status' => 'reopened', 'server_deadline_at' => $when( 300 ) ] );
$stored   = $attempts->rows[ $reopened ]['server_deadline_at'];
$deadlines->refresh( $attempts->get( 74, $reopened ), true );
$assert( $stored === $attempts->rows[ $reopened ]['server_deadline_at'], 'A reopened attempt keeps its deadline when the date is extended.' );

// The publication moves every attempt in progress of the course that the new published date changes, and counts them.
$attempts->rows = [];
$publish( [ [ 'id' => 3, 'due_at' => '2027-01-20 20:00:00' ], [ 'id' => 4, 'due_at' => '2027-01-20 18:30:00' ] ] );
$untimed_moved = $insert( [ 'server_deadline_at' => '2027-01-20 18:00:00', 'attempt_snapshot' => [ 'policy' => [ 'time_limit_minutes' => 0 ] ] ] );
$timed_capped  = $insert( [ 'assessment_placement_id' => 4, 'server_deadline_at' => '2027-01-20 18:15:00', 'started_at' => '2027-01-20 17:45:00', 'attempt_snapshot' => [ 'policy' => [ 'time_limit_minutes' => 30 ] ] ] );
$no_deadline   = $insert( [ 'server_deadline_at' => null ] );
$reopened_row  = $insert( [ 'status' => 'reopened', 'server_deadline_at' => '2027-01-20 18:00:00' ] );
$other_course  = $insert( [ 'course_id' => 75, 'server_deadline_at' => '2027-01-20 18:00:00' ] );
$unlisted_row  = $insert( [ 'assessment_placement_id' => 9, 'server_deadline_at' => '2027-01-20 18:00:00' ] );
$moved_count   = $deadlines->refresh_course( 74 );
$assert( 1 === $moved_count, 'The publication moves one attempt here, and counts it: ' . $moved_count );
$assert( '2027-01-20 20:00:00' === $attempts->rows[ $untimed_moved ]['server_deadline_at'], 'An untimed attempt takes the later published date.' );
$assert( '2027-01-20 18:15:00' === $attempts->rows[ $timed_capped ]['server_deadline_at'], 'A timed attempt stays within its time limit when the publication moves the date.' );
$assert( null === $attempts->rows[ $no_deadline ]['server_deadline_at'], 'An attempt without a deadline is not given one by a publication.' );
$assert( '2027-01-20 18:00:00' === $attempts->rows[ $reopened_row ]['server_deadline_at'], 'A reopened attempt is not moved by a publication.' );
$assert( '2027-01-20 18:00:00' === $attempts->rows[ $other_course ]['server_deadline_at'], 'An attempt of another course is not moved.' );
$assert( '2027-01-20 18:00:00' === $attempts->rows[ $unlisted_row ]['server_deadline_at'], 'An attempt on a placement the publication does not list is not moved.' );
IARF_LMS_Publication_Service::$snapshot = [];
$assert( 0 === $deadlines->refresh_course( 74 ), 'A course without a published version moves nothing.' );

// A read of the course's attempts that fails is reported as null; a read that finds none is zero.
IARF_LMS_Publication_Service::$snapshot = [ 'learning_operations' => [ 'placements' => [ [ 'id' => 3, 'due_at' => '2027-01-20 20:00:00' ] ] ] ];
$wpdb                                   = new Quiz_Fake_Wpdb();
$wpdb->last_error                       = 'Lost connection to the database server.';
$assert( null === ( new IARF_LMS_Assessment_Deadlines( new IARF_LMS_Assessment_Attempt_Repository() ) )->refresh_course( 74 ), 'A course whose attempts cannot be read gives null, not a count of none.' );
$wpdb->last_error = '';
$assert( 0 === ( new IARF_LMS_Assessment_Deadlines( new IARF_LMS_Assessment_Attempt_Repository() ) )->refresh_course( 74 ), 'A course whose attempts read cleanly and are none gives zero.' );

// The publication hook is registered on the course revision that the publication fires.
$GLOBALS['quiz_fake_actions'] = [];
IARF_LMS_Assessment_Deadlines::register_hooks();
$hooked = array_filter(
	$GLOBALS['quiz_fake_actions'],
	static fn( $action ) => 'iarf_lms_course_revision_published' === $action[0] && [ 'IARF_LMS_Assessment_Deadlines', 'handle_published' ] === $action[1]
);
$assert( 1 === count( $hooked ), 'The publication hook moves deadlines.' );

fwrite( STDOUT, "lms_assessment_deadline_rules_test: {$assertion_count} assertions passed\n" );
