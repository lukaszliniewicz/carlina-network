<?php
/**
 * Course Work for the person asking: what each activity says about its deadline, its time limit and retries; the open
 * work across the person's courses; the work waiting in the courses they grade; and what a failed read or a course
 * that cannot be read does to the answer.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_course_work_list_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-my-course-work-service.php';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$same            = static function ( $expected, $actual, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion.
	}
};
/** A UTC MySQL datetime as the answer writes it: RFC 3339 with a Z. */
$iso             = static function ( string $mysql ): string {
	return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $mysql . ' UTC' ) );
};

$wpdb                       = new Cw_Fake_Wpdb();
$GLOBALS['wpdb']            = $wpdb;
$GLOBALS['cw_current_user'] = 8;
$wpdb->courses[74]          = cw_course( 74, 'Alpha course' );
$attempt_service            = new IARF_LMS_Assessment_Attempt_Service();

/** The entries of one course's answer from course_work(), keyed by placement id. */
$entries_of = static function ( $work ): array {
	$entries = [];
	foreach ( $work['groups'] as $group ) {
		foreach ( $group as $entry ) {
			$entries[ $entry['placement_id'] ] = $entry;
		}
	}
	return $entries;
};

// 1. An attempt running against its time limit is timed, and its deadline is the end of that limit.
$started   = cw_time( -600 );
$limit_end = gmdate( 'Y-m-d H:i:s', strtotime( $started . ' UTC +30 minutes' ) );
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'title' => 'Timed quiz' ] ) ] );
$wpdb->attempts = [ cw_attempt( [
	'id'                 => 1,
	'status'             => 'in_progress',
	'started_at'         => $started,
	'server_deadline_at' => $limit_end,
	'attempt_snapshot'   => cw_snapshot( [ 'time_limit_minutes' => 30 ] ),
] ) ];
$timed = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( 'in_progress', $timed['state'], 'an attempt in progress is listed as in progress' );
$same( true, $timed['timed'], 'an attempt running against its time limit is timed' );
$same( $iso( $limit_end ), $timed['effective_due_at'], 'the effective due date of an open attempt is its own deadline' );

// 2. The same attempt, with a due date that falls before its time limit ends, has the due date as its deadline.
$due = cw_time( 300 );
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $due ] ) ] );
$wpdb->attempts = [ cw_attempt( [
	'id'                 => 1,
	'status'             => 'in_progress',
	'started_at'         => $started,
	'server_deadline_at' => $due,
	'attempt_snapshot'   => cw_snapshot( [ 'time_limit_minutes' => 30 ] ),
] ) ];
$dated = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( false, $dated['timed'], 'an attempt whose due date comes first is not timed' );
$same( $iso( $due ), $dated['effective_due_at'], 'the due date is the deadline when it comes before the time limit' );

// 3. Reopened work shows the deadline the teacher gave, although the due date has passed.
$past_due       = cw_time( -3600 );
$teacher_figure = cw_time( 7200 );
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $past_due ] ) ] );
$wpdb->attempts = [ cw_attempt( [
	'id'                 => 1,
	'status'             => 'reopened',
	'started_at'         => cw_time( -7200 ),
	'server_deadline_at' => $teacher_figure,
] ) ];
$reopened = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( 'in_progress', $reopened['state'], 'reopened work is listed as in progress' );
$same( $iso( $teacher_figure ), $reopened['effective_due_at'], 'reopened work shows the teacher\'s deadline, not the passed due date' );
$same( false, $reopened['timed'], 'reopened work is not timed' );

// 4. Work not yet started is available, and its effective due date is the placement's.
$future = cw_time( 86400 );
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $future ] ) ] );
$wpdb->attempts = [];
$fresh          = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( 'available', $fresh['state'], 'work not yet started is available' );
$same( $iso( $future ), $fresh['effective_due_at'], 'work not yet started is due on the placement\'s date' );
$same( false, $fresh['can_retry'], 'work not yet started cannot be retried' );

// 5. A released attempt that did not pass can be tried again while attempts are left.
$later  = cw_time( 86400 );
$failed = [
	'status'       => 'graded',
	'passed'       => '0',
	'started_at'   => cw_time( -1200 ),
	'submitted_at' => cw_time( -900 ),
	'graded_at'    => cw_time( -600 ),
];
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $later ] ) ] );
$wpdb->attempts = [ cw_attempt( array_merge( $failed, [ 'id' => 1, 'attempt_number' => 1 ] ) ) ];
$retry          = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( 'completed', $retry['state'], 'a released result stays in the completed group' );
$same( true, $retry['can_retry'], 'a failed, released attempt with attempts left can be retried' );

// 6. No retry once the attempts are used up.
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $later ] ) ], [ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ] ] );
$used_up = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( false, $used_up['can_retry'], 'no retry when the attempts are used up' );

// 7. No retry after a pass.
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $later ] ) ] );
$wpdb->attempts = [ cw_attempt( array_merge( $failed, [ 'id' => 1, 'attempt_number' => 1, 'passed' => '1' ] ) ) ];
$passed = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( false, $passed['can_retry'], 'no retry after a pass' );

// 8. No retry while the result is not yet released.
$wpdb->attempts = [ cw_attempt( [ 'id' => 1, 'attempt_number' => 1, 'status' => 'needs_grading', 'passed' => null, 'submitted_at' => cw_time( -900 ) ] ) ];
$unreleased = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( 'awaiting_feedback', $unreleased['state'], 'a submitted attempt awaiting a grade is listed as awaiting feedback' );
$same( false, $unreleased['can_retry'], 'no retry while the result is not released' );

// 9. No retry once the due date has passed.
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => cw_time( -60 ) ] ) ] );
$wpdb->attempts = [ cw_attempt( array_merge( $failed, [ 'id' => 1, 'attempt_number' => 1 ] ) ) ];
$late = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( false, $late['can_retry'], 'no retry once the due date has passed' );

// 10. A voided attempt does not count: the failed attempt before it still leaves the retry open.
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $later ] ) ] );
$wpdb->attempts = [
	cw_attempt( [ 'id' => 2, 'attempt_number' => 2, 'status' => 'voided', 'started_at' => cw_time( -300 ) ] ),
	cw_attempt( array_merge( $failed, [ 'id' => 1, 'attempt_number' => 1 ] ) ),
];
$handed_back = $entries_of( $attempt_service->course_work( 74, 8 ) )[3];
$same( 'available', $handed_back['state'], 'a voided attempt hands the activity back while attempts remain' );
$same( true, $handed_back['can_retry'], 'the failed attempt before a voided one still allows a retry' );

// 11. A failed read of the attempts is an error, never an empty list.
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $later ] ) ] );
$wpdb->attempts = [];
$wpdb->fail_on  = 'iarf_lms_assessment_attempts';
$unread         = $attempt_service->course_work( 74, 8 );
$assert( is_wp_error( $unread ), 'a failed read of the attempts is an error' );
$same( 'assessment_read_failed', $unread->get_error_code(), 'the failed attempts read names the read' );
$same( 500, $unread->get_error_data()['status'] ?? null, 'the failed attempts read is a server error' );
$wpdb->fail_on = null;

// 12. A failed read of the course is an error, not a course that is not published.
$wpdb->fail_on = 'published_revision_id';
$unread_course = $attempt_service->course_work( 74, 8 );
$assert( is_wp_error( $unread_course ) && 500 === ( $unread_course->get_error_data()['status'] ?? null ), 'a failed read of the course is a server error' );
$wpdb->fail_on = null;

// 13. The answer names its course, for the lists that link to it.
cw_publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $later ] ) ] );
$wpdb->attempts = [];
$named = $attempt_service->course_work( 74, 8 );
$same( [ 'id' => 74, 'slug' => 'course-74', 'title' => 'Alpha course' ], $named['course'], 'the course work answer names the course' );

// 14. A site without Course Work: one query for the open work, and nothing in the answer.
$service = new IARF_LMS_My_Course_Work_Service( $attempt_service );
$wpdb->enrolled_course_ids = [];
$wpdb->statements          = [];
$none                      = $service->open_work( 8 );
$same( [ 'items' => [], 'incomplete' => false ], $none, 'a site without Course Work has no open work' );
$same( 1, count( $wpdb->statements ), 'a site without Course Work reads the enrolments once and no more' );

// 15. Fourteen courses, two with Course Work: only those two are read in the published version.
$wpdb->courses[75] = cw_course( 75, 'Beta course' );
cw_publish( 74, [
	cw_placement( [ 'id' => 3, 'title' => 'Alpha quiz', 'due_at' => cw_time( 172800 ) ] ),
	cw_placement( [ 'id' => 5, 'title' => 'Gamma quiz' ] ),
] );
IARF_LMS_Publication_Service::$snapshots[75] = [
	'learning_operations' => [
		'profile'    => [ 'quizzes_enabled' => true, 'assignments_enabled' => false ],
		'placements' => [ cw_placement( [ 'id' => 4, 'title' => 'Beta quiz', 'due_at' => cw_time( 86400 ) ] ) ],
	],
];
$wpdb->enrolled_course_ids         = [ 74, 75 ];
$wpdb->attempts                    = [];
IARF_LMS_Publication_Service::$reads = [];
$ordered = $service->open_work( 8 );
$same( [ 74, 75 ], IARF_LMS_Publication_Service::$reads, 'only the courses with Course Work are read in the published version' );
$same( [ 'Beta quiz', 'Alpha quiz', 'Gamma quiz' ], array_column( $ordered['items'], 'title' ), 'dated work comes first, soonest first, then the undated' );
$same( [ 'start', 'start', 'start' ], array_column( $ordered['items'], 'kind' ), 'work not yet started is listed as a start' );
$same( [ 'id' => 75, 'slug' => 'course-75', 'title' => 'Beta course' ], $ordered['items'][0]['course'], 'each item names its course' );

// 15a. A course the person has left is left out; a completed course stays, because its work is still open to them.
$wpdb->enrolled_course_ids              = [ 74, 75 ];
$wpdb->enrolment_status                 = [ 74 => 'dropped', 75 => 'completed' ];
IARF_LMS_Learning_Repository::$statuses = [ 74 => 'dropped', 75 => 'completed' ];
$learned                                = $service->open_work( 8 );
$same( [ 'Beta quiz' ], array_column( $learned['items'], 'title' ), 'a course the person has left is left out, and a completed course stays' );
$wpdb->enrolment_status                 = [];
IARF_LMS_Learning_Repository::$statuses = [];

// 16. Every kind of open work, from real attempts; the rest is left out.
$wpdb->courses[76] = cw_course( 76, 'Delta course' );
cw_publish( 76, [
	cw_placement( [ 'id' => 11, 'title' => 'Quiz in progress', 'due_at' => cw_time( 432000 ) ] ),
	cw_placement( [ 'id' => 12, 'title' => 'Retry quiz', 'due_at' => cw_time( 86400 ) ] ),
	cw_placement( [ 'id' => 13, 'title' => 'Returned quiz' ] ),
	cw_placement( [ 'id' => 14, 'title' => 'Returned long ago' ] ),
	cw_placement( [ 'id' => 15, 'title' => 'Waiting quiz' ] ),
	cw_placement( [ 'id' => 16, 'title' => 'Passed quiz' ] ),
	cw_placement( [ 'id' => 17, 'title' => 'Upcoming quiz', 'available_at' => cw_time( 86400 ) ] ),
	cw_placement( [ 'id' => 18, 'title' => 'Start quiz' ] ),
] );
$in_progress_deadline = cw_time( 432000 );
$returned_recent      = cw_time( -86400 * 3 );
$wpdb->attempts       = [
	cw_attempt( [ 'id' => 101, 'course_id' => 76, 'assessment_placement_id' => 11, 'status' => 'in_progress', 'started_at' => cw_time( -600 ), 'server_deadline_at' => $in_progress_deadline ] ),
	cw_attempt( [ 'id' => 102, 'course_id' => 76, 'assessment_placement_id' => 12, 'status' => 'graded', 'passed' => '0', 'started_at' => cw_time( -1200 ), 'submitted_at' => cw_time( -900 ), 'graded_at' => cw_time( -600 ) ] ),
	cw_attempt( [ 'id' => 103, 'course_id' => 76, 'assessment_placement_id' => 13, 'status' => 'returned', 'passed' => '1', 'started_at' => cw_time( -86400 * 4 ), 'submitted_at' => cw_time( -86400 * 3 ), 'graded_at' => cw_time( -86400 * 3 ), 'returned_at' => $returned_recent ] ),
	cw_attempt( [ 'id' => 104, 'course_id' => 76, 'assessment_placement_id' => 14, 'status' => 'returned', 'passed' => '1', 'started_at' => cw_time( -86400 * 22 ), 'submitted_at' => cw_time( -86400 * 21 ), 'graded_at' => cw_time( -86400 * 21 ), 'returned_at' => cw_time( -86400 * 20 ) ] ),
	cw_attempt( [ 'id' => 105, 'course_id' => 76, 'assessment_placement_id' => 15, 'status' => 'needs_grading', 'started_at' => cw_time( -900 ), 'submitted_at' => cw_time( -600 ) ] ),
	cw_attempt( [ 'id' => 106, 'course_id' => 76, 'assessment_placement_id' => 16, 'status' => 'graded', 'passed' => '1', 'started_at' => cw_time( -1200 ), 'submitted_at' => cw_time( -900 ), 'graded_at' => cw_time( -600 ) ] ),
];
$wpdb->enrolled_course_ids = [ 76 ];
$delta                     = $service->open_work( 8 );
$same( [ 'Retry quiz', 'Quiz in progress', 'Returned quiz', 'Start quiz' ], array_column( $delta['items'], 'title' ), 'the open work is listed in order, and only the open work' );
$same( [ 'retry', 'in_progress', 'returned', 'start' ], array_column( $delta['items'], 'kind' ), 'each activity has the kind of what the person can do' );
$same( [ 102, 101, 103, null ], array_column( $delta['items'], 'attempt_id' ), 'an item names its attempt, and a new activity has none' );
$same( $iso( $returned_recent ), $delta['items'][2]['returned_at'], 'a returned item carries when it was returned' );
$same( null, $delta['items'][0]['returned_at'], 'an item that is not returned has no returned date' );
$same( false, $delta['items'][1]['timed'], 'an attempt without a time limit is not timed' );

// 16a. A date moved by a publication shows at once, also before the publication has reached the attempt.
$moved_date = cw_time( 864000 );
cw_publish( 76, [ cw_placement( [ 'id' => 11, 'title' => 'Quiz in progress', 'due_at' => $moved_date ] ) ] );
$moved = $service->open_work( 8 );
$same( $iso( $moved_date ), $moved['items'][0]['effective_due_at'], 'an attempt in progress is listed with the date the server will act on' );

// 17. A course that is not published is left out quietly; a course whose snapshot cannot be read is flagged.
$wpdb->courses[77] = cw_course( 77, 'Draft course', [ 'status' => 'draft' ] );
$wpdb->courses[78] = cw_course( 78, 'Broken course' );
IARF_LMS_Publication_Service::$snapshots[78] = new WP_Error( 'publication_snapshot_unreadable', 'The snapshot cannot be read.', [ 'status' => 500 ] );
$wpdb->enrolled_course_ids = [ 74, 75, 77, 78 ];
$partial                   = $service->open_work( 8 );
$same( true, $partial['incomplete'], 'a course that cannot be read makes the answer incomplete' );
$same( [ 'Beta quiz', 'Alpha quiz', 'Gamma quiz' ], array_column( $partial['items'], 'title' ), 'the rest of the list stands when one course cannot be read' );
$wpdb->enrolled_course_ids = [ 74, 75 ];
$complete                  = $service->open_work( 8 );
$same( false, $complete['incomplete'], 'a course that is not published does not make the answer incomplete' );

// 18. A failed read of the enrolments, or of a course's attempts, is an error for the whole list.
$wpdb->fail_on = 'iarf_lms_enrollment';
$wpdb->enrolled_course_ids = [ 74 ];
$enrolment_failed = $service->open_work( 8 );
$assert( is_wp_error( $enrolment_failed ) && 500 === ( $enrolment_failed->get_error_data()['status'] ?? null ), 'a failed read of the enrolments is a server error for the whole list' );
$wpdb->fail_on = 'iarf_lms_assessment_attempts';
$attempts_failed = $service->open_work( 8 );
$assert( is_wp_error( $attempts_failed ) && 'assessment_read_failed' === $attempts_failed->get_error_code(), 'a failed read of a course\'s attempts is a server error for the whole list' );
$wpdb->fail_on = null;

// 19. The answer for the person asking: their open work and their grading, never another person's.
$wpdb->enrolled_course_ids = [ 74 ];
$wpdb->grading_courses     = [];
$answer                    = $service->for_user( 8 );
$same( [ 'items', 'incomplete', 'grading', 'server_now' ], array_keys( $answer ), 'the answer has the items, the grading, the flag and the server clock' );
$assert( str_ends_with( (string) $answer['server_now'], 'Z' ), 'the server clock is in UTC' );
$same( [], $answer['grading'], 'a person who grades nothing has no grading rows' );

// 20. A member who is not approved is refused before anything is read.
IARF_LMS_Access_Policy::$unapproved = [ 8 ];
$wpdb->statements                   = [];
$refused                            = $service->for_user( 8 );
$assert( is_wp_error( $refused ) && 403 === ( $refused->get_error_data()['status'] ?? null ), 'a member who is not approved is refused' );
$same( [], $wpdb->statements, 'a refused member is not read at all' );
IARF_LMS_Access_Policy::$unapproved = [];

// 21. The state of each activity, as the list reads it; the scripted answers keep each state apart.
$scripted = new Cw_Scripted_Course_Work();
$scripted->answers[90] = cw_answer( 90, 'Scripted course', [
	cw_entry( [ 'placement_id' => 1, 'title' => 'Locked quiz', 'state' => 'available', 'lock' => [ 'reason' => 'unit' ] ] ),
	cw_entry( [ 'placement_id' => 2, 'title' => 'Future quiz', 'state' => 'upcoming' ] ),
	cw_entry( [ 'placement_id' => 3, 'title' => 'Closed quiz', 'state' => 'closed' ] ),
	cw_entry( [ 'placement_id' => 4, 'title' => 'Waiting quiz', 'state' => 'awaiting_feedback', 'attempt' => cw_attempt_summary( [ 'status' => 'submitted' ] ) ] ),
	cw_entry( [ 'placement_id' => 5, 'title' => 'Done quiz', 'state' => 'completed', 'attempt' => cw_attempt_summary( [ 'status' => 'graded', 'passed' => true ] ) ] ),
	cw_entry( [ 'placement_id' => 6, 'title' => 'Timed quiz', 'state' => 'in_progress', 'timed' => true, 'effective_due_at' => '2026-12-28T12:00:00Z', 'attempt' => cw_attempt_summary( [ 'id' => 61, 'status' => 'in_progress' ] ) ] ),
	cw_entry( [ 'placement_id' => 7, 'title' => 'Retry quiz', 'state' => 'completed', 'can_retry' => true, 'attempt' => cw_attempt_summary( [ 'id' => 71, 'status' => 'graded', 'passed' => false ] ) ] ),
	cw_entry( [ 'placement_id' => 8, 'title' => 'Recent return', 'state' => 'returned', 'attempt' => cw_attempt_summary( [ 'id' => 81, 'status' => 'returned', 'returned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 86400 * 13 ) ] ) ] ),
	cw_entry( [ 'placement_id' => 9, 'title' => 'Old return', 'state' => 'returned', 'attempt' => cw_attempt_summary( [ 'id' => 91, 'status' => 'returned', 'returned_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 86400 * 15 ) ] ) ] ),
	cw_entry( [ 'placement_id' => 10, 'title' => 'Free quiz', 'state' => 'available' ] ),
] );
$scripted_service          = new IARF_LMS_My_Course_Work_Service( $scripted );
$wpdb->enrolled_course_ids = [ 90 ];
$states                    = $scripted_service->open_work( 8 );
// Dated work first; the undated follow by activity title, so 'Free quiz' comes before 'Retry quiz'.
$same( [ 'Timed quiz', 'Free quiz', 'Recent return', 'Retry quiz' ], array_column( $states['items'], 'title' ), 'a scripted course lists only its open work' );
$same( [ 'in_progress', 'start', 'returned', 'retry' ], array_column( $states['items'], 'kind' ), 'each scripted activity has its kind' );
$same( true, $states['items'][0]['timed'], 'a timed activity stays timed in the list' );
$same( 'Scripted course', $states['items'][0]['course']['title'], 'the scripted course is named' );

// 22. One course that throws does not blank the list, and is flagged.
$scripted->answers[91] = new RuntimeException( 'Unexpected data in the snapshot.' );
$scripted->answers[92] = cw_answer( 92, 'Kept course', [ cw_entry( [ 'placement_id' => 1, 'title' => 'Kept quiz', 'state' => 'available' ] ) ] );
$wpdb->enrolled_course_ids = [ 91, 92 ];
$kept = $scripted_service->open_work( 8 );
$same( true, $kept['incomplete'], 'a course that throws is flagged, not dropped silently' );
$same( [ 'Kept quiz' ], array_column( $kept['items'], 'title' ), 'the other courses still list their open work' );

// 23. Grading: the courses the person may grade, with the work waiting in each, of anybody.
IARF_LMS_Access_Policy::$graders = [ 74 => [ 8 ], 75 => [], 76 => [ 8 ] ];
$wpdb->grading_courses           = [
	[ 'id' => 74, 'slug' => 'course-74', 'title' => 'Alpha course', 'manager_user_id' => 8, 'instructor_id' => 0, 'status' => 'published' ],
	[ 'id' => 75, 'slug' => 'course-75', 'title' => 'Beta course', 'manager_user_id' => 0, 'instructor_id' => 0, 'status' => 'published' ],
	[ 'id' => 76, 'slug' => 'course-76', 'title' => 'Delta course', 'manager_user_id' => 0, 'instructor_id' => 0, 'status' => 'published' ],
];
$oldest  = cw_time( -86400 * 3 );
$wpdb->attempts = [
	cw_attempt( [ 'id' => 201, 'course_id' => 74, 'user_id' => 9, 'assessment_placement_id' => 3, 'status' => 'needs_grading', 'submitted_at' => $oldest ] ),
	cw_attempt( [ 'id' => 202, 'course_id' => 74, 'user_id' => 10, 'assessment_placement_id' => 3, 'status' => 'submitted', 'submitted_at' => cw_time( -3600 ) ] ),
	cw_attempt( [ 'id' => 203, 'course_id' => 74, 'user_id' => 8, 'assessment_placement_id' => 3, 'status' => 'submitted', 'submitted_at' => cw_time( -600 ) ] ),
	cw_attempt( [ 'id' => 204, 'course_id' => 75, 'user_id' => 9, 'assessment_placement_id' => 4, 'status' => 'submitted', 'submitted_at' => cw_time( -60 ) ] ),
	cw_attempt( [ 'id' => 205, 'course_id' => 76, 'user_id' => 9, 'assessment_placement_id' => 5, 'status' => 'graded', 'submitted_at' => cw_time( -60 ) ] ),
];
$grading = $service->grading_for_user( 8 );
$same( [ [
	'course'              => [ 'id' => 74, 'slug' => 'course-74', 'title' => 'Alpha course' ],
	'waiting'             => 3,
	'oldest_submitted_at' => $iso( $oldest ),
] ], $grading, 'the work waiting is counted in each course the person may grade, of anybody, and a course with none is left out' );
$same( [ 'course', 'waiting', 'oldest_submitted_at' ], array_keys( $grading[0] ), 'a grading row names no learner' );
$same( [ 'id', 'slug', 'title' ], array_keys( $grading[0]['course'] ), 'a grading row names only its course' );

// 24. The count shown on the course's card is the count the grading list shows.
$card = ( new IARF_LMS_Assessment_Attempt_Repository() )->waiting_for_grading( [ 74 ] );
$same( 3, $card[74]['waiting'] ?? null, 'the card and the list count the same work' );

$wpdb->deleted_users = [ 10 ];
$same( 2, ( new IARF_LMS_Assessment_Attempt_Repository() )->waiting_for_grading( [ 74 ] )[74]['waiting'] ?? null, 'work of a deleted account, which the grading list cannot show, is not counted' );
$wpdb->deleted_users = [];
$courses_read        = array_values( array_filter( $wpdb->statements, static fn( string $sql ) => str_contains( $sql, 'FROM wp_iarf_lms_courses c' ) ) );
$assert( str_contains( end( $courses_read ), 'COALESCE(NULLIF(c.manager_user_id,0),c.instructor_id)=8' ), 'an instructor counts as the one in charge only where the course has no manager' );

// The title is the published one, not a draft in the course row.
$wpdb->courses[74]['title'] = 'Draft title';
cw_publish( 74, [ cw_placement() ], [], 'Published title' );
$same( 'Published title', $attempt_service->course_work( 74, 8 )['course']['title'], 'the list names the course as learners read it' );
$wpdb->courses[74]['title'] = 'Alpha course';

// 25. A failed read of the grading count or of the courses is an error, never an empty list.
$wpdb->fail_on = 'GROUP BY t.course_id';
$count_failed  = $service->grading_for_user( 8 );
$assert( is_wp_error( $count_failed ) && 500 === ( $count_failed->get_error_data()['status'] ?? null ), 'a failed count of the waiting work is a server error' );
$assert( null === ( new IARF_LMS_Assessment_Attempt_Repository() )->waiting_for_grading( [ 74 ] ), 'a failed count is null, not zero' );
$wpdb->fail_on = 'FROM wp_iarf_lms_courses c';
$courses_failed = $service->grading_for_user( 8 );
$assert( is_wp_error( $courses_failed ), 'a failed read of the courses the person grades is a server error' );
$wpdb->fail_on = null;

// 26. A failed read of the attempts of one learner is null, so it is not taken for no attempts.
$wpdb->fail_on = 'iarf_lms_assessment_attempts';
$assert( null === ( new IARF_LMS_Assessment_Attempt_Repository() )->list_for_learner( 74, 8 ), 'a failed read of a learner\'s attempts is null' );
$wpdb->fail_on = null;

fwrite( STDOUT, "lms_my_course_work_test: {$assertion_count} assertions passed\n" );
