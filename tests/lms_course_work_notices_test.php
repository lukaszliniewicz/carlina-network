<?php
/**
 * Notices about coursework, from the job that finds the people to the message each of them gets.
 *
 * The real attempt service, preferences and delivery ledger run over a small database. The mail, push and bell
 * transports and the queue are stand-ins that note what they were given.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

const HOUR_IN_SECONDS   = 3600;
const MINUTE_IN_SECONDS = 60;

require_once __DIR__ . '/lms_course_work_list_doubles.php';
require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';

$notice_options = [];
$notice_meta    = [];
$notice_queue   = [];
$notice_sent    = [];
$notice_fail    = [];

function get_option( $name, $fallback = false ) {
	return $GLOBALS['notice_options'][ $name ] ?? $fallback;
}
function update_option( $name, $value, $autoload = null ): bool {
	unset( $autoload );
	$GLOBALS['notice_options'][ $name ] = $value;
	return true;
}
function get_user_meta( $user_id, $key, $single = false ) {
	unset( $single );
	return $GLOBALS['notice_meta'][ (int) $user_id ][ $key ] ?? '';
}
function update_user_meta( $user_id, $key, $value ): bool {
	$GLOBALS['notice_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}
function update_meta_cache( $type, $ids ): bool {
	return 'user' === $type && [] !== $ids;
}
function get_userdata( $user_id ) {
	return (object) [ 'ID' => (int) $user_id, 'user_email' => "person{$user_id}@example.test", 'display_name' => "Person {$user_id}" ];
}
function add_filter( ...$args ): void {
	unset( $args );
}
function wp_next_scheduled( $hook, $args = [] ) {
	return in_array( [ $hook, $args ], array_map( static fn( array $job ): array => [ $job['hook'], $job['args'] ], $GLOBALS['notice_queue'] ), true );
}
function wp_schedule_single_event( $time, $hook, $args = [] ): bool {
	$GLOBALS['notice_queue'][] = [ 'hook' => $hook, 'args' => $args, 'in' => $time - time() ];
	return true;
}
function wp_timezone(): DateTimeZone {
	return new DateTimeZone( 'Europe/Warsaw' );
}
function wp_date( $format, $timestamp = null, $timezone = null ): string {
	return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone ?? wp_timezone() )->format( $format );
}
function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_html__( $text, $domain = 'default' ): string {
	unset( $domain );
	return esc_html( $text );
}
function esc_url( $url ): string {
	return (string) $url;
}
function _x( $text, $context, $domain = 'default' ): string {
	unset( $context, $domain );
	return $text;
}
function _n( $one, $many, $count, $domain = 'default' ): string {
	unset( $domain );
	return 1 === (int) $count ? $one : $many;
}
function sanitize_title( $value ): string {
	return strtolower( (string) $value );
}
function bp_core_current_time(): string {
	return gmdate( 'Y-m-d H:i:s' );
}
function iarf_member_message_timezone( int $user_id ): array {
	return [ 'zone' => 9 === $user_id ? 'America/New_York' : 'Europe/Warsaw', 'source' => 'calendar' ];
}
function notice_transport( string $channel, int $user_id, array $message ): bool {
	if ( in_array( $channel, $GLOBALS['notice_fail'], true ) ) return false;
	$GLOBALS['notice_sent'][] = [ 'channel' => $channel, 'user' => $user_id, 'locale_of' => IARF_Mail_Locale::$inside, 'message' => $message ];
	return true;
}
function iarf_send_notification_email( $message ): bool {
	return notice_transport( 'email', (int) $message['target_user']->ID, $message );
}
function iarf_send_web_push( $user_id, $message ): bool {
	return notice_transport( 'push', (int) $user_id, $message );
}
function bp_notifications_add_notification( $message ) {
	return notice_transport( 'in_app', (int) $message['user_id'], $message ) ? 1 : false;
}

final class IARF_Mail_Locale {
	public static int $inside = 0;
	public static function in_locale( int $user_id, callable $compose ) {
		$before       = self::$inside;
		self::$inside = $user_id;
		try {
			return $compose();
		} finally {
			self::$inside = $before;
		}
	}
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
foreach ( [
	'notifications/preferences.php',
	'notifications/delivery.php',
	'notifications/calendar-time.php',
	'lms/services/class-permalink-service.php',
	'lms/services/class-published-snapshot-reader.php',
	'lms/services/class-publication-notification-policy.php',
	'lms/services/class-notification-service.php',
	'lms/assessments/class-assessment-service.php',
	'lms/assessments/class-assessment-deadlines.php',
	'lms/assessments/class-assessment-attempt-repository.php',
	'lms/assessments/class-assessment-attempt-service.php',
	'lms/assessments/class-my-course-work-service.php',
	'lms/services/class-course-work-notice-text.php',
	'lms/services/class-course-work-notification-service.php',
] as $file ) require_once $inc . $file;

$count  = 0;
$same   = static function ( $expected, $actual, string $message ) use ( &$count ): void {
	++$count;
	if ( $expected !== $actual ) throw new RuntimeException( $message . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion.
};
$assert = static function ( bool $condition, string $message ) use ( $same ): void {
	$same( true, $condition, $message );
};

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema( "
	CREATE TABLE wp_users (ID INTEGER PRIMARY KEY);
	CREATE TABLE wp_iarf_lms_courses (id INTEGER PRIMARY KEY, status TEXT, published_revision_id INTEGER, slug TEXT, title TEXT, manager_user_id INTEGER DEFAULT 0, instructor_id INTEGER DEFAULT 0);
	CREATE TABLE wp_iarf_lms_course_revisions (id INTEGER PRIMARY KEY, payload TEXT, revision_state TEXT);
	CREATE TABLE wp_iarf_lms_assessments (id INTEGER PRIMARY KEY, title TEXT);
	CREATE TABLE wp_iarf_lms_assessment_placements (id INTEGER PRIMARY KEY, course_id INTEGER, assessment_id INTEGER);
	CREATE TABLE wp_iarf_lms_enrollment (course_id INTEGER, user_id INTEGER, status TEXT);
	CREATE TABLE wp_iarf_lms_course_staff (course_id INTEGER, user_id INTEGER, status TEXT, receive_notifications INTEGER);
	CREATE TABLE wp_iarf_lms_assessment_attempts (id INTEGER PRIMARY KEY, assessment_id INTEGER, assessment_revision_id INTEGER, assessment_placement_id INTEGER, course_id INTEGER, course_revision_id INTEGER, placement_config_revision INTEGER, enrollment_id INTEGER, user_id INTEGER, attempt_number INTEGER, attempt_revision INTEGER, grader_user_id INTEGER, status TEXT, started_at TEXT, server_deadline_at TEXT, submitted_at TEXT, graded_at TEXT, returned_at TEXT, points_earned REAL, points_possible REAL, passed INTEGER, learner_note TEXT, attempt_snapshot TEXT, idempotency_key TEXT);
	CREATE TABLE wp_iarf_notification_deliveries (source_type TEXT, source_id INTEGER, recipient_id INTEGER, channel TEXT, status TEXT, attempts INTEGER, locked_at TEXT, sent_at TEXT, last_error TEXT, created_at TEXT, updated_at TEXT, PRIMARY KEY (source_type, source_id, recipient_id, channel));
" );
$wpdb            = $db;
$GLOBALS['wpdb'] = $db;
$service         = new IARF_LMS_Course_Work_Notification_Service();
$now             = time();
$at              = static fn( int $seconds ): string => gmdate( 'Y-m-d H:i:s', $now + $seconds );

foreach ( range( 1, 12 ) as $id ) $db->insert( 'wp_users', [ 'ID' => $id ] );
/** Publishes a course for both readers of a published version, with its learners. */
$publish = static function ( int $course_id, array $placements, string $title, array $options = [] ) use ( $db ): void {
	cw_publish( $course_id, $placements, [], $title );
	$snapshot = IARF_LMS_Publication_Service::$snapshots[ $course_id ] + [ 'publication_options' => [ 'notification_policy' => $options ] ];
	IARF_LMS_Publication_Service::$snapshots[ $course_id ] = $snapshot;
	$db->delete( 'wp_iarf_lms_course_revisions', [ 'id' => $course_id * 10 ] );
	$db->insert( 'wp_iarf_lms_course_revisions', [ 'id' => $course_id * 10, 'payload' => json_encode( $snapshot ), 'revision_state' => 'published' ] );
	if ( ! $db->get_var( "SELECT id FROM wp_iarf_lms_courses WHERE id={$course_id}" ) ) {
		$db->insert( 'wp_iarf_lms_courses', [ 'id' => $course_id, 'status' => 'published', 'published_revision_id' => $course_id * 10, 'slug' => "course-{$course_id}", 'title' => 'A title still in draft', 'manager_user_id' => 1 ] );
		$db->insert( 'wp_iarf_lms_assessment_placements', [ 'id' => $course_id, 'course_id' => $course_id, 'assessment_id' => 20 ] );
	}
};
$enrol   = static fn( int $course_id, int $user_id, string $status = 'active' ) => $db->insert( 'wp_iarf_lms_enrollment', [ 'course_id' => $course_id, 'user_id' => $user_id, 'status' => $status ] );
$attempt = static fn( array $row ) => $db->insert( 'wp_iarf_lms_assessment_attempts', cw_attempt( $row ) );
$prefer  = static function ( int $user_id, array $change ) use ( &$notice_meta ): void {
	$notice_meta[ $user_id ][ IARF_NOTIFICATION_PREFERENCES_META_KEY ] = iarf_notification_apply_preferences_update( $notice_meta[ $user_id ][ IARF_NOTIFICATION_PREFERENCES_META_KEY ] ?? [], $change );
};
/** Empties the queue, running its jobs, and returns what was sent as "user channel". */
$run   = static function () use ( &$notice_queue, &$notice_sent ): array {
	$notice_sent = [];
	$jobs        = $notice_queue;
	$notice_queue = [];
	foreach ( $jobs as $job ) {
		$method = [
			IARF_LMS_Course_Work_Notification_Service::DUE_HOOK     => 'run_due',
			IARF_LMS_Course_Work_Notification_Service::RESULT_HOOK  => 'run_result',
			IARF_LMS_Course_Work_Notification_Service::GRADING_HOOK => 'run_to_grade',
		][ $job['hook'] ];
		IARF_LMS_Course_Work_Notification_Service::$method( ...$job['args'] );
	}
	$sent = array_map( static fn( array $row ): string => $row['user'] . ' ' . $row['channel'], $notice_sent );
	sort( $sent );
	return $sent;
};
$mail  = static fn( int $user_id ): array => array_values( array_filter( $GLOBALS['notice_sent'], static fn( array $row ): bool => 'email' === $row['channel'] && $user_id === $row['user'] ) )[0] ?? [];
$clear = static function () use ( $db, &$notice_queue, &$notice_sent, &$notice_meta ): void {
	foreach ( [ 'wp_iarf_lms_assessment_attempts', 'wp_iarf_lms_enrollment', 'wp_iarf_lms_course_staff', 'wp_iarf_notification_deliveries', 'wp_iarf_lms_courses', 'wp_iarf_lms_assessment_placements' ] as $table ) $db->query( "DELETE FROM {$table}" );
	$notice_queue = [];
	$notice_sent  = [];
	$notice_meta  = [];
	IARF_LMS_Learning_Repository::$people = [];
};

// 1. Due within a day: those who have not handed in are told once, by mail and in the Network, and nobody else is.
$db->insert( 'wp_iarf_lms_assessments', [ 'id' => 20, 'title' => 'Reading quiz' ] );
$due = $at( 20 * 3600 );
$publish( 74, [ cw_placement( [ 'id' => 3, 'title' => 'Reading quiz', 'due_at' => $due ] ) ], 'Alpha <course>' );
foreach ( [ 5, 6, 7, 8, 9 ] as $id ) $enrol( 74, $id );
$enrol( 74, 10, 'dropped' );
$enrol( 74, 11, 'completed' );
$attempt( [ 'id' => 1, 'user_id' => 6, 'status' => 'needs_grading', 'submitted_at' => $at( -60 ) ] );
$attempt( [ 'id' => 2, 'user_id' => 7, 'status' => 'in_progress', 'server_deadline_at' => $due ] );
$attempt( [ 'id' => 3, 'user_id' => 8, 'status' => 'voided' ] );
$prefer( 5, [ 'coursework' => [ 'email_enabled' => false, 'in_app_enabled' => false ] ] );
$service->queue_due( $now );
$same( [ [ 74, 7, 0 ], [ 74, 8, 0 ], [ 74, 9, 0 ] ], array_column( $notice_queue, 'args' ), 'only learners with work left, whom a notice can reach, are queued' );
$same( [ '7 email', '7 in_app', '8 email', '8 in_app', '9 email', '9 in_app' ], $run(), 'each of them is told by mail and in the Network; push is off until it is chosen' );
$letter = $mail( 9 );
$same( 9, $letter['locale_of'], 'the mail is written in the recipient\'s language' );
$same( 'coursework', $letter['message']['stream'], 'the mail belongs to the coursework stream' );
$same( 'Due soon: "Reading quiz"', $letter['message']['subject'], 'the subject names the activity' );
$assert( str_contains( $letter['message']['content'], esc_html( wp_date( 'g:i A T', strtotime( $due . ' UTC' ), new DateTimeZone( 'America/New_York' ) ) ) ), 'the time is the recipient\'s own, with its zone' );
$assert( str_contains( $letter['message']['content'], 'Alpha &lt;course&gt;' ) && ! str_contains( $letter['message']['content'], 'still in draft' ), 'the course has its published title, escaped' );
$same( 'https://network.example.test/network/courses/course-74/work/3/', $letter['message']['link'], 'the mail leads to the activity' );
$assert( str_contains( $mail( 7 )['message']['content'], 'You have started it.' ) && str_contains( $letter['message']['content'], 'You have not started it yet.' ), 'the mail knows whether the work was begun' );
$service->queue_due( $now + 3600 );
$same( [], $notice_queue, 'the next hour has nobody left to tell' );

// 1a. A date that moves is a new date; one that moves out of the day is not due yet.
$publish( 74, [ cw_placement( [ 'id' => 3, 'title' => 'Reading quiz', 'due_at' => $at( 3 * 86400 ) ] ) ], 'Alpha' );
$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET server_deadline_at=NULL WHERE id=2" );
$service->queue_due( $now );
$same( [], $notice_queue, 'work due in three days is not due soon' );
$publish( 74, [ cw_placement( [ 'id' => 3, 'title' => 'Reading quiz', 'due_at' => $at( 23 * 3600 ) ] ) ], 'Alpha' );
$service->queue_due( $now );
$same( [ '8 email', '8 in_app', '9 email', '9 in_app' ], $run(), 'a new date is told anew, and an attempt freed of its deadline is left alone' );

// 1b. Between the queue and the message, the work is handed in, the person leaves, or the course falls silent.
$publish( 74, [ cw_placement( [ 'id' => 3, 'title' => 'Reading quiz', 'due_at' => $at( 22 * 3600 ) ] ) ], 'Alpha' );
$service->queue_due( $now );
$attempt( [ 'id' => 4, 'user_id' => 8, 'attempt_number' => 2, 'status' => 'auto_graded', 'passed' => 1, 'submitted_at' => $at( 0 ) ] );
IARF_LMS_Learning_Repository::$people = [ 9 => 'dropped' ];
$same( [], $run(), 'work handed in, or a course left, in the meantime is not reminded of' );
IARF_LMS_Learning_Repository::$people = [];
$publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $at( 22 * 3600 ) ] ) ], 'Alpha', [ 'reminders' => 'suppress' ] );
$service->queue_due( $now );
$same( [], $notice_queue, 'a course published with its reminders suppressed sends none' );

// 1c. Locked, not open yet, or running against a time limit: no reminder.
$clear();
$publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $at( 7200 ), 'available_at' => $at( 3600 ) ] ) ], 'Alpha' );
$enrol( 74, 8 );
$service->queue_due( $now );
$same( [], $notice_queue, 'work that is not open yet is not reminded of' );
$publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $at( 7200 ) ] ) ], 'Alpha' );
$attempt( [ 'id' => 5, 'user_id' => 8, 'started_at' => $at( -600 ), 'server_deadline_at' => $at( 1200 ), 'attempt_snapshot' => cw_snapshot( [ 'time_limit_minutes' => 30 ] ) ] );
$service->queue_due( $now );
$same( [], $run(), 'somebody working against a time limit is left in peace' );

// 1d. A reopened attempt runs to the date its grader set, though the activity itself is closed.
$db->query( 'DELETE FROM wp_iarf_lms_assessment_attempts' );
$publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $at( -86400 ) ] ) ], 'Alpha' );
$attempt( [ 'id' => 6, 'user_id' => 8, 'status' => 'reopened', 'server_deadline_at' => $at( 5 * 3600 ) ] );
$service->queue_due( $now );
$same( [ '8 email', '8 in_app' ], $run(), 'reopened work is reminded of by its own deadline' );

// 1e. The switches: "Off" for the course stops its mail only; the general switches stop everything.
$clear();
$publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $due ] ) ], 'Alpha' );
foreach ( [ 7, 8, 9 ] as $id ) $enrol( 74, $id );
$prefer( 7, [ 'courses' => [ 74 => 'none' ], 'push_enabled' => true, 'coursework' => [ 'push_enabled' => true ] ] );
$prefer( 8, [ 'email_frequency' => 'none' ] );
$prefer( 9, [ 'email_frequency' => 'none', 'in_app_enabled' => false ] );
$service->queue_due( $now );
$same( [ '7 in_app', '7 push', '8 in_app' ], $run(), 'each switch stops what it says it stops' );

// 1f. A mail that fails is tried again, and the bell beside it does not ring twice.
$clear();
$publish( 74, [ cw_placement( [ 'id' => 3, 'due_at' => $due ] ) ], 'Alpha' );
$enrol( 74, 8 );
$service->queue_due( $now );
$notice_fail = [ 'email' ];
$same( [ '8 in_app' ], $run(), 'the bell rings though the mail failed' );
$same( [ [ 74, 8, 1 ] ], array_column( $notice_queue, 'args' ), 'the failed mail is queued again' );
$notice_fail = [];
$same( [ '8 email' ], $run(), 'the second try sends the mail alone' );

// 2. Results. Everything within ten minutes is one notice, which says where the work stands at the end.
$clear();
$publish( 74, [ cw_placement( [ 'id' => 3 ] ) ], 'Alpha' );
$enrol( 74, 8 );
$titled = cw_snapshot();
$titled['assessment']['title'] = 'Reading quiz';
$attempt( [ 'id' => 7, 'user_id' => 8, 'status' => 'graded', 'attempt_revision' => 4, 'attempt_snapshot' => $titled, 'points_earned' => 4.5 ] );
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET status='returned', attempt_revision=5, learner_note='Well argued' WHERE id=7" );
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$same( [ 600 ], array_column( $notice_queue, 'in' ), 'one notice waits ten minutes for both changes' );
$same( [ '8 email', '8 in_app' ], $run(), 'the learner is told once' );
$letter = $mail( 8 )['message'];
$same( 'Returned to you: "Reading quiz"', $letter['subject'], 'the notice says where the work stands' );
$assert( ! str_contains( json_encode( $letter ), 'Well argued' ) && ! str_contains( $letter['content'], '4.5' ), 'neither the comment nor the score is in the mail' );
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$same( [], $run(), 'the same result is not told twice' );
$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET status='reopened', attempt_revision=6, server_deadline_at='{$at( 3 * 86400 )}' WHERE id=7" );
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$notice_fail = [ 'email' ];
$same( [ '8 in_app' ], $run(), 'a reopening is news again' );
$notice_fail = [];
$db->query( 'UPDATE wp_iarf_lms_assessment_attempts SET attempt_revision=7 WHERE id=7' );
$same( [ '8 email' ], $run(), 'a retry after the learner has saved an answer still belongs to the same notice' );
$assert( str_contains( $mail( 8 )['message']['content'], 'Please hand it in by' ), 'a reopening names its deadline' );
$service->queue_due( $now + 2 * 86400 + 7200 );
$same( [ [ 74, 8, 0 ] ], array_column( $notice_queue, 'args' ), 'a deadline three days away is reminded of when its day comes' );
$notice_queue = [];
$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET attempt_revision=8, server_deadline_at='{$at( 6 * 3600 )}' WHERE id=7" );
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$service->queue_due( $now );
$same( [ [ 74, 7, 0, 0 ] ], array_column( $notice_queue, 'args' ), 'the hourly job does not remind of work that has just been opened again for a few hours' );
$same( [ '8 email', '8 in_app' ], $run(), 'which is announced with its deadline' );
$service->queue_due( $now + 3600 );
$same( [], $notice_queue, 'and not reminded of later' );
$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET attempt_revision=9, server_deadline_at='{$at( -60 )}' WHERE id=7" );
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$same( [], $run(), 'a notice that comes after the new deadline is not sent' );
$db->query( 'ALTER TABLE wp_iarf_lms_assessment_attempts RENAME TO away' );
IARF_LMS_Course_Work_Notification_Service::run_result( 74, 7 );
$db->query( 'ALTER TABLE away RENAME TO wp_iarf_lms_assessment_attempts' );
$same( [ [ 74, 7, 1, 0 ] ], array_column( $notice_queue, 'args' ), 'a result that could not be read is asked for again' );
$notice_queue = [];
foreach ( [ 'in_progress', 'submitted', 'needs_grading', 'auto_graded', 'voided' ] as $status ) {
	$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET status='{$status}', attempt_revision=attempt_revision+1 WHERE id=7" );
	IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
	$same( [], $run(), "an attempt that is {$status} by then is no result to tell of" );
}
$db->query( "UPDATE wp_iarf_lms_assessment_attempts SET status='graded' WHERE id=7" );
IARF_LMS_Learning_Repository::$people = [ 8 => 'dropped' ];
IARF_LMS_Course_Work_Notification_Service::queue_result( 74, 7 );
$same( [], $run(), 'somebody who has left the course is not told' );

// 3. Work to grade: one notice a day for each grader, and only when something new came in.
$clear();
$publish( 74, [ cw_placement( [ 'id' => 3 ] ) ], 'Alpha' );
$publish( 75, [ cw_placement( [ 'id' => 4 ] ) ], 'Beta' );
IARF_LMS_Access_Policy::$graders = [ 74 => [ 1, 2, 3 ], 75 => [ 1 ] ];
foreach ( [ 2 => 1, 3 => 0, 4 => 1 ] as $id => $wants ) $db->insert( 'wp_iarf_lms_course_staff', [ 'course_id' => 74, 'user_id' => $id, 'status' => 'active', 'receive_notifications' => $wants ] );
$morning = ( new DateTimeImmutable( 'today 08:20', wp_timezone() ) )->getTimestamp();
$before  = gmdate( 'Y-m-d H:i:s', $morning - 7200 );
$attempt( [ 'id' => 8, 'user_id' => 8, 'status' => 'needs_grading', 'submitted_at' => $before ] );
$attempt( [ 'id' => 9, 'user_id' => 9, 'status' => 'needs_grading', 'submitted_at' => gmdate( 'Y-m-d H:i:s', $morning - 5 * 86400 ) ] );
$attempt( [ 'id' => 10, 'user_id' => 9, 'course_id' => 75, 'assessment_placement_id' => 4, 'status' => 'needs_grading', 'submitted_at' => $before ] );
$service->queue_to_grade( $morning - 3600 );
$same( [], $notice_queue, 'nobody is told before the morning' );
$db->query( 'ALTER TABLE wp_iarf_lms_course_staff RENAME TO away' );
$service->queue_to_grade( $morning );
$db->query( 'ALTER TABLE away RENAME TO wp_iarf_lms_course_staff' );
$same( [], $notice_queue, 'a failed read tells nobody' );
$service->queue_to_grade( $morning );
$same( [ '1 email', '1 in_app', '2 email', '2 in_app' ], $run(), 'and does not count as the day\'s notice: the manager and the staff who grade and want the course\'s notices are told, once each' );
$letter = $mail( 1 )['message'];
$same( '3 submissions are waiting for grading', $letter['subject'], 'the number is what is waiting now, in all the courses' );
$assert( str_contains( $letter['content'], '/network/courses/course-74/manage/grading/' ) && str_contains( $letter['content'], '/network/courses/course-75/manage/grading/' ), 'each course leads to its own grading list' );
$assert( ! str_contains( $letter['content'], 'Person' ), 'no learner is named' );
$same( 'https://network.example.test/network/courses/course-74/manage/grading/', $mail( 2 )['message']['link'], 'one course is one step away' );
$service->queue_to_grade( $morning + 3600 );
$same( [], $notice_queue, 'the rest of the day is quiet' );
$service->queue_to_grade( $morning + 86400 );
$same( [], $notice_queue, 'a day on which nothing came in is quiet, though work is waiting' );
$attempt( [ 'id' => 11, 'user_id' => 7, 'status' => 'submitted', 'submitted_at' => gmdate( 'Y-m-d H:i:s', $morning + 86400 + 60 ) ] );
$prefer( 1, [ 'courses' => [ 74 => 'none' ] ] );
$service->queue_to_grade( $morning + 2 * 86400 );
$same( [ '1 email', '1 in_app', '2 email', '2 in_app' ], $run(), 'something new is told the next morning' );
$assert( ! str_contains( $mail( 1 )['message']['content'], 'course-74' ), 'a course set to Off is left out of the mail' );
$attempt( [ 'id' => 13, 'user_id' => 7, 'status' => 'submitted', 'submitted_at' => gmdate( 'Y-m-d H:i:s', $morning + 2 * 86400 + 60 ) ] );
$db->insert( 'wp_iarf_lms_course_staff', [ 'course_id' => 74, 'user_id' => 1, 'status' => 'active', 'receive_notifications' => 0 ] );
$service->queue_to_grade( $morning + 3 * 86400 );
$same( [ '2 email', '2 in_app' ], $run(), 'a manager for whom the course\'s notices are switched off is not told' );

// 4. The sentences in the Network.
$bell = static fn( string $action, int $item, int $second ): array => (array) IARF_LMS_Course_Work_Notice_Text::bell( $action, $item, $second );
$publish( 74, [ cw_placement( [ 'id' => 3, 'title' => 'Reading quiz' ] ) ], 'Alpha' );
$db->query( "UPDATE wp_iarf_lms_assessments SET title='A quiz still being rewritten'" );
$attempt( [ 'id' => 12, 'user_id' => 8, 'status' => 'graded', 'attempt_snapshot' => $titled ] );
$same( 'Coursework reminder: "Reading quiz" in "Alpha"', $bell( 'coursework_due', 74, 3 )['text'], 'a reminder has the published titles' );
$same( [ 'text' => 'Your work on "Reading quiz" in "Alpha" has been graded', 'link' => 'https://network.example.test/network/courses/course-74/work/3/' ], $bell( 'coursework_graded', 74, 12 ), 'a result leads to the activity' );
$same( 'https://network.example.test/network/courses/course-74/manage/grading/', $bell( 'coursework_to_grade', 74, 1 )['link'], 'one course to grade leads to its list' );
$same( 'https://network.example.test/network/courses?view=mine', $bell( 'coursework_to_grade', 0, 2 )['link'], 'several lead to My Learning' );
$same( 'There is news about your coursework', $bell( 'coursework_returned', 74, 999 )['text'], 'a result that is gone still has a sentence' );
$same( [], $bell( 'coursework_graded', 999, 12 ), 'a course that is gone has none' );

fwrite( STDOUT, "lms_course_work_notices_test: {$count} assertions passed\n" );
