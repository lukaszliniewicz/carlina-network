<?php
/**
 * Course Work in the personal calendar: the open work that becomes a deadline, how the registry takes it, how a
 * deadline reads in a calendar file (transparent, titled "Coursework due", no title, details or link outside the
 * site) and the conflict check, which leaves deadlines out.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_course_work_list_doubles.php';

function wp_strip_all_tags( $value ) {
	return strip_tags( (string) $value );
}

function wp_trim_words( $text, $words = 55, $more = '...' ) {
	$parts = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
	return count( $parts ) > $words ? implode( ' ', array_slice( $parts, 0, $words ) ) . $more : implode( ' ', $parts );
}

function get_bloginfo( $field = '' ) {
	return 'language' === $field ? 'en' : 'Generic Community';
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require_once $plugin . 'inc/services/class-personal-calendar-task-provider-registry.php';
require_once $plugin . 'inc/services/class-personal-calendar-service.php';
require_once $plugin . 'inc/lms/services/class-permalink-service.php';
require_once $plugin . 'inc/lms/assessments/class-assessment-attempt-repository.php';
require_once $plugin . 'inc/lms/assessments/class-assessment-attempt-service.php';
require_once $plugin . 'inc/lms/assessments/class-my-course-work-service.php';
require_once $plugin . 'inc/lms/assessments/class-course-work-calendar-provider.php';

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
/** A UTC MySQL datetime as the calendar rows give it: RFC 3339 with a Z. */
$iso             = static function ( string $mysql ): string {
	return gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $mysql . ' UTC' ) );
};

$wpdb            = new Cw_Fake_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$now  = time();
$from = gmdate( 'Y-m-d H:i:s', $now - 3600 );
$to   = gmdate( 'Y-m-d H:i:s', $now + 7 * 86400 );

// One course with work in every state, so the calendar must pick out the open, dated work alone.
$essay_due  = cw_time( 2 * 86400 );
$open_due   = cw_time( 86400 );
$retake_due = cw_time( 3 * 86400 );
$started    = cw_time( -600 );
$timed_end  = gmdate( 'Y-m-d H:i:s', strtotime( $started . ' UTC +30 minutes' ) );
$returned   = cw_time( -86400 * 3 );

$wpdb->courses[74] = cw_course( 74, 'Alpha course' );
cw_publish( 74, [
	cw_placement( [ 'id' => 3, 'title' => 'Essay quiz', 'due_at' => $essay_due ] ),
	cw_placement( [ 'id' => 5, 'title' => 'Timed exam', 'due_at' => cw_time( 3 * 86400 ) ] ),
	cw_placement( [ 'id' => 6, 'title' => 'Upcoming quiz', 'available_at' => cw_time( 86400 ) ] ),
	cw_placement( [ 'id' => 7, 'title' => 'Returned quiz' ] ),
	cw_placement( [ 'id' => 8, 'title' => 'Undated quiz' ] ),
	cw_placement( [ 'id' => 9, 'title' => 'Open quiz', 'due_at' => $open_due ] ),
	cw_placement( [ 'id' => 10, 'title' => 'Retake quiz', 'due_at' => $retake_due ] ),
] );
$wpdb->attempts = [
	cw_attempt( [ 'id' => 51, 'course_id' => 74, 'assessment_placement_id' => 5, 'status' => 'in_progress', 'started_at' => $started, 'server_deadline_at' => $timed_end, 'attempt_snapshot' => cw_snapshot( [ 'time_limit_minutes' => 30 ] ) ] ),
	cw_attempt( [ 'id' => 71, 'course_id' => 74, 'assessment_placement_id' => 7, 'status' => 'returned', 'passed' => '1', 'started_at' => cw_time( -86400 * 4 ), 'submitted_at' => cw_time( -86400 * 3 ), 'graded_at' => cw_time( -86400 * 3 ), 'returned_at' => $returned ] ),
	cw_attempt( [ 'id' => 91, 'course_id' => 74, 'assessment_placement_id' => 9, 'status' => 'in_progress', 'started_at' => cw_time( -300 ), 'server_deadline_at' => $open_due ] ),
	cw_attempt( [ 'id' => 101, 'course_id' => 74, 'assessment_placement_id' => 10, 'status' => 'graded', 'passed' => '0', 'started_at' => cw_time( -1200 ), 'submitted_at' => cw_time( -900 ), 'graded_at' => cw_time( -600 ) ] ),
];
$wpdb->enrolled_course_ids = [ 74 ];

// 1. The provider registers itself with the registry once the hook fires.
IARF_LMS_Course_Work_Calendar_Provider::register_hooks();
$registrations = array_values( array_filter(
	$GLOBALS['cw_actions'] ?? [],
	static fn( array $call ): bool => IARF_Personal_Calendar_Task_Provider_Registry::REGISTER_ACTION === $call[0]
) );
$same( 1, count( $registrations ), 'the provider hooks the registry\'s registration action once' );
$same( [ 'IARF_LMS_Course_Work_Calendar_Provider', 'register_deadline_provider' ], $registrations[0][1], 'the hook names the provider\'s registration method' );
call_user_func( $registrations[0][1], IARF_Personal_Calendar_Task_Provider_Registry::class );
$providers = IARF_Personal_Calendar_Task_Provider_Registry::providers();
$assert( isset( $providers['coursework'] ), 'the course work provider is registered under its key' );

// 2. The provider's rows: only the open, dated work, soonest first.
$rows = IARF_LMS_Course_Work_Calendar_Provider::list_for_range( 8, $from, $to );
$same( [ '9', '3', '10' ], array_column( $rows, 'external_id' ), 'only the open, dated work is a calendar row, soonest first' );
$same( [
	'external_id'     => '9',
	'user_id'         => 8,
	'title'           => 'Open quiz',
	'description'     => 'Alpha course',
	'due_at'          => $iso( $open_due ),
	'all_day'         => false,
	'timezone'        => 'UTC',
	'status'          => 'in_progress',
	'action_url'      => 'https://network.example.test/network/courses/course-74/work/9',
	'external_title'  => 'Coursework due',
	'external_hidden' => false,
], $rows[0], 'a row names the activity, its course, its deadline and its own address, and is marked for outside copies' );
$same( 'open', $rows[1]['status'], 'work not yet started is an open row' );
$same( $iso( $essay_due ), $rows[1]['due_at'], 'the deadline of a row is the effective due date' );

// 3. A range is half open: a deadline outside it is left out.
$narrow = IARF_LMS_Course_Work_Calendar_Provider::list_for_range( 8, $from, gmdate( 'Y-m-d H:i:s', $now + 86400 + 3600 ) );
$same( [ '9' ], array_column( $narrow, 'external_id' ), 'a deadline after the range is left out' );

// 4. The registry takes the rows, gives each a task id, and keeps the statuses the calendar accepts.
$registry_rows = IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 8, $from, $to );
$same( [ 'task:coursework:9', 'task:coursework:3', 'task:coursework:10' ], array_column( $registry_rows, 'id' ), 'the registry takes every row and gives it a task id' );
$same( [ 'in_progress', 'open', 'open' ], array_column( $registry_rows, 'status' ), 'the registry keeps the status of each row' );
$same( 'Coursework due', $registry_rows[0]['external_title'], 'the registry keeps the outside title' );

// 5. A failed read adds no deadlines, and does not stop the calendar.
$wpdb->fail_on = 'iarf_lms_enrollment';
$assert( is_wp_error( IARF_LMS_Course_Work_Calendar_Provider::list_for_range( 8, $from, $to ) ), 'a failed read of the enrolments is an error for the provider' );
$same( [], IARF_Personal_Calendar_Task_Provider_Registry::list_for_range( 8, $from, $to ), 'the registry leaves a failed provider out and returns the rest' );
$wpdb->fail_on = null;

// 6. A person with no course work costs one read.
$wpdb->enrolled_course_ids = [];
$wpdb->statements          = [];
$same( [], IARF_LMS_Course_Work_Calendar_Provider::list_for_range( 9, $from, $to ), 'a person with no course work has no deadlines' );
$same( 1, count( $wpdb->statements ), 'a person with no course work costs one read' );
$wpdb->enrolled_course_ids = [ 74 ];

// 7. How a deadline reads in a calendar file.
$service        = new IARF_Personal_Calendar_Service();
$task_item_of   = new ReflectionMethod( $service, 'task_deadline_item' );
$task_item_of->setAccessible( true );
$calendar_to_ics = new ReflectionMethod( $service, 'calendar_to_ics' );
$calendar_to_ics->setAccessible( true );
$annotate_conflicts = new ReflectionMethod( $service, 'annotate_conflicts' );
$annotate_conflicts->setAccessible( true );

$task_item = $task_item_of->invoke( $service, $registry_rows[0] );
$same( [ 'task' ], $task_item['sources'], 'a deadline is a task in the calendar' );
$same( false, $task_item['allDay'], 'a deadline with a time is not an all-day item' );
$same( 'Coursework due', $task_item['external_title'], 'a deadline carries the outside title' );

$ics = $calendar_to_ics->invoke( $service, [ $task_item ], 'Calendar' );
$assert( str_contains( $ics, 'TRANSP:TRANSPARENT' ), 'a deadline does not block time in other calendars' );
$assert( str_contains( $ics, 'SUMMARY:Coursework due' ), 'a deadline outside the site is titled "Coursework due"' );
$assert( ! str_contains( $ics, 'Open quiz' ) && ! str_contains( $ics, 'Alpha course' ), 'the activity and course names stay out of a copy outside the site' );
$assert( ! preg_match( '/^(URL|DESCRIPTION)[:;]/m', $ics ), 'a copy outside the site has no link and no description' );
// The site's host appears only in the event's UID, which every event carries.
foreach ( preg_split( '/\r?\n/', $ics ) as $line ) {
	if ( str_contains( $line, 'network.example.test' ) ) $assert( str_starts_with( $line, 'UID' ), 'the site address appears only in the event identifier' );
}

$event = [
	'id'              => 'personal:1',
	'title'           => 'Dentist',
	'start'           => '2026-12-30T10:00:00Z',
	'end'             => '2026-12-30T11:00:00Z',
	'allDay'          => false,
	'sources'         => [ 'personal' ],
	'description'     => '',
	'location'        => '',
	'url'             => '',
	'action_url'      => '',
	'external_title'  => '',
	'external_hidden' => false,
];
$event_ics = $calendar_to_ics->invoke( $service, [ $event ], 'Calendar' );
$assert( str_contains( $event_ics, 'TRANSP:OPAQUE' ), 'an appointment still blocks time in other calendars' );

// An all-day deadline differs from an all-day event only in its transparency.
$all_day = [
	'id'              => 'personal:2',
	'title'           => 'Holiday',
	'start'           => '2026-12-30',
	'end'             => '2026-12-31',
	'allDay'          => true,
	'sources'         => [ 'personal' ],
	'description'     => '',
	'location'        => '',
	'url'             => '',
	'action_url'      => '',
	'external_title'  => '',
	'external_hidden' => false,
];
$all_day_task = array_merge( $all_day, [ 'sources' => [ 'task' ] ] );
$ics_event    = $calendar_to_ics->invoke( $service, [ $all_day ], 'Calendar' );
$ics_task     = $calendar_to_ics->invoke( $service, [ $all_day_task ], 'Calendar' );
$assert( str_contains( $ics_event, 'VALUE=DATE:20261230' ), 'the all-day event is written as a date' );
$strip = static fn( string $ics ): string => (string) preg_replace( '/^(TRANSP:|DTSTAMP:).*$/m', '', $ics );
$same( $strip( $ics_event ), $strip( $ics_task ), 'an all-day deadline differs from an all-day event only in its transparency' );
$assert( str_contains( $ics_event, 'TRANSP:OPAQUE' ) && str_contains( $ics_task, 'TRANSP:TRANSPARENT' ), 'the transparency of each follows its source' );

// 8. The conflict check: an overlap between events is reported; a deadline is never in one, and never hides an event.
$items = [
	[ 'id' => 'personal:1', 'start' => '2026-12-30T09:00:00Z', 'end' => '2026-12-30T10:00:00Z', 'allDay' => false, 'sources' => [ 'personal' ] ],
	[ 'id' => 'personal:2', 'start' => '2026-12-30T09:30:00Z', 'end' => '2026-12-30T10:30:00Z', 'allDay' => false, 'sources' => [ 'personal' ] ],
	[ 'id' => 'task:coursework:9', 'start' => '2026-12-30T09:45:00Z', 'end' => '2026-12-30T10:15:00Z', 'allDay' => false, 'sources' => [ 'task' ] ],
];
$annotate_conflicts->invokeArgs( $service, [ &$items ] );
$same( [ 'personal:2' ], $items[0]['conflict_ids'], 'two overlapping events are still reported, and the deadline is not one of them' );
$same( 1, $items[0]['conflict_count'], 'the overlap count leaves the deadline out' );
$same( [ 'personal:1' ], $items[1]['conflict_ids'], 'the overlap is reported on both events' );
$same( [], $items[2]['conflict_ids'], 'a deadline is never in a conflict' );
$same( 0, $items[2]['conflict_count'], 'a deadline has no conflicts' );

fwrite( STDOUT, "lms_course_work_calendar_test: {$assertion_count} assertions passed\n" );
