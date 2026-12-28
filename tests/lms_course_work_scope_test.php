<?php
/**
 * Course Work shows a session as it is published.
 *
 * A manager may rename or move a session in the working copy before publishing.
 * The learner's Course Work reads the session from the published snapshot, the
 * same rows the item's unit locks come from, and not from the working table.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';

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
$assessments      = new Quiz_Fake_Assessments();
$service          = new IARF_LMS_Assessment_Attempt_Service( new Quiz_Fake_Attempts(), $assessments, new Quiz_Fake_Learning(), new Quiz_Fake_Artifacts() );

$item      = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'short_answer', 5 );
$published = quiz_fake_publish(
	[ 'attempt_policy' => [ 'max_attempts' => 1, 'time_limit_minutes' => 0 ], 'evaluation_mode' => 'graded' ],
	[ $item ],
	[ 'scope_type' => 'syllabus_item', 'scope_id' => 20 ]
);
$assessments->revisions[9] = $published['revision'];

// Published: the session is called "Session one" and starts in March.
IARF_LMS_Publication_Service::$snapshot['syllabus'] = [
	[ 'id' => 20, 'parent_id' => 0, 'title' => 'Session one', 'start_date' => '2026-03-01' ],
];
// Working copy: the manager has renamed it and moved it, and has not published yet.
$wpdb->syllabus_rows = [
	[ 'id' => 20, 'parent_id' => 0, 'title' => 'Renamed draft', 'start_date' => '2026-04-01' ],
];

$work  = $service->course_work( 74, 8 );
$entry = $work['groups']['available'][0] ?? null;
$assert( is_array( $entry ), 'The placement is listed as available.' );
$assert( is_array( $entry['scope'] ) && 'Session one' === $entry['scope']['title'], 'The session title is the published one, not the draft.' );
$assert( '2026-03-01' === $entry['scope']['start_date'], 'The session date is the published one, not the draft.' );

fwrite( STDOUT, "lms_course_work_scope_test: {$assertion_count} assertions passed\n" );
