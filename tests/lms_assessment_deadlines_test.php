<?php
/**
 * Deadlines of work already begun.
 *
 * A published due date that moves later moves the deadline of an attempt in
 * progress with it, never past the attempt's own time limit. An earlier date
 * shortens nothing, a removed date frees the attempt from the date and not
 * from its time limit, and an attempt that began with no deadline never gets
 * one. Work already closed stays closed, a reopened attempt keeps the deadline
 * its grader gave, and moving a deadline does not change the attempt revision,
 * so the learner's open page does not conflict. Work that waits for grading can
 * be reopened with its answers and the teacher's marks kept.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

require_once __DIR__ . '/lms_quiz_server_doubles.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-grading-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php';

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
$job              = new IARF_LMS_Assessment_Attempt_Service( $attempts, $assessments, $learning, $artifacts );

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
$essay  = quiz_fake_item( 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'long_answer', 5 );

/** Publishes the quiz with a time limit in minutes (0 for none) and a due date (null for none). */
$publish = static function ( int $time_limit_minutes, ?string $due, array $items ) use ( $assessments ): void {
	$published                 = quiz_fake_publish(
		[ 'attempt_policy' => [ 'max_attempts' => 99, 'time_limit_minutes' => $time_limit_minutes ], 'evaluation_mode' => 'graded' ],
		$items,
		[ 'due_at' => $due ]
	);
	$assessments->revisions[9] = $published['revision'];
};
/** Changes the due date the published version carries, as a later publication does. */
$due_on = static function ( ?string $due ): void {
	IARF_LMS_Publication_Service::$snapshot['learning_operations']['placements'][0]['due_at'] = $due;
};
/** A UTC MySQL time the given number of seconds from now. */
$when = static fn ( int $seconds ): string => gmdate( 'Y-m-d H:i:s', time() + $seconds );
/** The form an answer shows for a stored UTC time. */
$rfc = static fn ( string $stored ): string => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $stored . ' UTC' ) );
/** Every scenario is a learner of their own, so that no open attempt of an earlier scenario is picked up. */
$learner = 100;
$begin   = static function () use ( $service, &$learner ): array {
	$user    = ++$learner;
	$attempt = $service->start( 74, 3, [ 'idempotency_key' => 'deadline-start-' . $user ], $user );
	return [ $user, (int) $attempt['id'] ];
};

// An extension published after the due time, for work that nobody has closed, lets the learner go on.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['server_deadline_at'] = $when( -1200 );
$extension = $when( 3600 );
$due_on( $extension );
$view = $service->get( 74, $id, $user );
$assert( 'in_progress' === $view['status'] && false === $view['expired'], 'An extension published after the due time leaves the work open for the learner.' );
$assert( $rfc( $extension ) === $view['deadline_at'], 'The learner is shown the extended date.' );
$saved = $service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$assert( ! is_wp_error( $saved ), 'The learner saves after the extension.' );

// Work that the hourly job has already closed stays closed when the date is extended afterwards.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['server_deadline_at'] = $when( -1200 );
$due_on( $when( -1200 ) );
$job->close_due_attempts( 100 );
$assert( 'needs_grading' === $attempts->rows[ $id ]['status'], 'The hourly job closes work whose time has run out.' );
$due_on( $when( 3600 ) );
$closed = $service->get( 74, $id, $user );
$assert( 'needs_grading' === $closed['status'] && false === $closed['expired'], 'Work that is already closed stays closed when its date is extended.' );

// The hourly job asks for the published date before it closes, so an extension it finds stops the closing.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['server_deadline_at'] = $when( -60 );
$extension = $when( 3600 );
$due_on( $extension );
$job->close_due_attempts( 100 );
$assert( 'in_progress' === $attempts->rows[ $id ]['status'] && $extension === $attempts->rows[ $id ]['server_deadline_at'], 'The hourly job moves an extended deadline and leaves the attempt open.' );

// Moving a deadline does not change the attempt revision, so the page the learner has open can still save.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$revision = (int) $attempts->rows[ $id ]['attempt_revision'];
$attempts->rows[ $id ]['server_deadline_at'] = $when( -60 );
$due_on( $when( 3600 ) );
$service->get( 74, $id, $user );
$assert( $revision === (int) $attempts->rows[ $id ]['attempt_revision'], 'Moving a deadline leaves the attempt revision alone.' );
$saved = $service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => $revision ], $user );
$assert( ! is_wp_error( $saved ), 'The learner saves with the revision the page holds after the deadline moved.' );

// The publication hook never ran: the next read of the attempt still finds the later date.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$later = $when( 18000 );
$due_on( $later );
$view = $service->get( 74, $id, $user );
$assert( $rfc( $later ) === $view['deadline_at'] && 'in_progress' === $view['status'], 'The next read finds the later date, though no publication moved the deadline.' );

// A later date moves a timed attempt only as far as its time limit: the date that stood at the start is not the new deadline.
$publish( 30, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$started = $when( -1200 );
$attempts->rows[ $id ]['started_at']          = $started;
$attempts->rows[ $id ]['server_deadline_at'] = $when( 300 );
$due_on( $when( 7200 ) );
$view   = $service->get( 74, $id, $user );
$limit  = gmdate( 'Y-m-d H:i:s', strtotime( $started . ' UTC' ) + 1800 );
$assert( $limit === $attempts->rows[ $id ]['server_deadline_at'] && $rfc( $limit ) === $view['deadline_at'], 'A later due date moves a timed attempt no further than its time limit.' );
$assert( false === $view['expired'], 'The timed attempt goes on until its time limit.' );

// A removed due date frees a timed attempt from the date; its time limit still applies.
$publish( 30, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$started = $when( -1200 );
$attempts->rows[ $id ]['started_at']          = $started;
$attempts->rows[ $id ]['server_deadline_at'] = $when( 300 );
$due_on( null );
$view  = $service->get( 74, $id, $user );
$limit = gmdate( 'Y-m-d H:i:s', strtotime( $started . ' UTC' ) + 1800 );
$assert( $limit === $attempts->rows[ $id ]['server_deadline_at'] && false === $view['expired'], 'A removed due date frees a timed attempt from the date, and its time limit still applies.' );

// A removed due date frees an untimed attempt from its deadline altogether.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$due_on( null );
$view = $service->get( 74, $id, $user );
$assert( null === $attempts->rows[ $id ]['server_deadline_at'] && null === $view['deadline_at'] && false === $view['expired'], 'A removed due date frees an untimed attempt from its deadline.' );

// An attempt that began with no deadline never gets one, however late the date is set.
$publish( 0, null, [ $choice, $essay ] );
[ $user, $id ] = $begin();
$due_on( $when( 3600 ) );
$view = $service->get( 74, $id, $user );
$assert( null === $attempts->rows[ $id ]['server_deadline_at'] && null === $view['deadline_at'], 'An attempt that began with no deadline never gets one.' );

// A reopened attempt is untouched by a later date, with no deadline of its own.
$publish( 0, $when( 7200 ), [ $choice ] );
[ $user, $id ] = $begin();
$service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$service->submit( 74, $id, [ 'expected_attempt_revision' => 2 ], $user );
$grading->return_attempt( 74, $id, [ 'expected_attempt_revision' => 3 ], 99 );
$grading->reopen( 74, $id, [ 'expected_attempt_revision' => 4 ], 99 );
$due_on( $when( 18000 ) );
$view = $service->get( 74, $id, $user );
$assert( 'reopened' === $view['status'] && null === $view['deadline_at'], 'A reopened attempt without a deadline keeps none when the date is extended.' );

// A reopened attempt keeps the deadline its grader gave, whatever the published date says.
$publish( 0, $when( 7200 ), [ $choice ] );
[ $user, $id ] = $begin();
$service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$service->submit( 74, $id, [ 'expected_attempt_revision' => 2 ], $user );
$grading->return_attempt( 74, $id, [ 'expected_attempt_revision' => 3 ], 99 );
$instant = $when( 3600 );
$grading->reopen( 74, $id, [ 'expected_attempt_revision' => 4, 'deadline_at' => $rfc( $instant ) ], 99 );
$due_on( $when( 18000 ) );
$view = $service->get( 74, $id, $user );
$assert( $rfc( $instant ) === $view['deadline_at'], 'A reopened attempt keeps the deadline its grader gave.' );

// Work waiting for grading can be reopened, and its answers and the teacher's marks are kept.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$service->save_response( 74, $id, $essay['item_uuid'], [ 'response' => [ 'text' => 'My essay.' ], 'expected_attempt_revision' => 2 ], $user );
$submitted = $service->submit( 74, $id, [ 'expected_attempt_revision' => 3 ], $user );
$assert( ! is_wp_error( $submitted ) && 'needs_grading' === $submitted['status'], 'The attempt with an essay waits for grading.' );
$grading->save_draft( 74, $id, [ 'expected_attempt_revision' => 4, 'responses' => [ [ 'item_uuid' => $essay['item_uuid'], 'manual_points' => 3 ] ] ], 99 );
$reopened = $grading->reopen( 74, $id, [ 'expected_attempt_revision' => 5 ], 99 );
$assert( ! is_wp_error( $reopened ) && 'reopened' === $reopened['status'], 'Work that waits for grading can be reopened: ' . ( is_wp_error( $reopened ) ? $reopened->get_error_code() : '' ) );
$kept = [];
foreach ( $attempts->responses( $id ) as $row ) $kept[ $row['item_uuid'] ] = $row;
$assert( str_contains( json_encode( $kept[ $essay['item_uuid'] ]['response'] ), 'My essay.' ) && 3.0 === (float) $kept[ $essay['item_uuid'] ]['manual_points'], 'Reopening from waiting for grading keeps the answer and the teacher\'s mark.' );

// Starting again while the work is open returns it, even when the publication moved its deadline.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['server_deadline_at'] = $when( -60 );
$due_on( $when( 3600 ) );
$again = $service->start( 74, 3, [ 'idempotency_key' => 'deadline-start-again' ], $user );
$assert( (int) $again['id'] === $id && 'in_progress' === $again['status'], 'Starting again returns the open attempt whose deadline was extended.' );

// A submission after an extension is not taken as a time-out: the required question still has to be answered.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$attempts->rows[ $id ]['server_deadline_at'] = $when( -60 );
$due_on( $when( 3600 ) );
$refused = $service->submit( 74, $id, [ 'expected_attempt_revision' => 2 ], $user );
$assert( is_wp_error( $refused ) && 'answers_missing' === $refused->get_error_code() && 'in_progress' === $attempts->rows[ $id ]['status'], 'A submission after an extension still has to answer the required questions.' );

// A save far from the deadline does not read the published version: the stored deadline stays as it is.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$stored = $attempts->rows[ $id ]['server_deadline_at'];
$due_on( $when( 36000 ) );
$saved = $service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$assert( ! is_wp_error( $saved ) && $stored === $attempts->rows[ $id ]['server_deadline_at'], 'A save far from the deadline leaves the stored deadline as it is.' );

// A save near the deadline reads the published date, so the learner sees it and goes on.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['server_deadline_at'] = $when( 300 );
$extension = $when( 3600 );
$due_on( $extension );
$saved = $service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
$assert( ! is_wp_error( $saved ) && $extension === $attempts->rows[ $id ]['server_deadline_at'] && $rfc( $extension ) === $saved['deadline_at'], 'A save near the deadline takes the published date.' );

// A grader who opens an attempt whose date was extended finds it open.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['server_deadline_at'] = $when( -60 );
$due_on( $when( 3600 ) );
$opened = $grading->attempt( 74, $id, 99 );
$assert( ! is_wp_error( $opened ) && 'in_progress' === $opened['status'] && false === $opened['expired'], 'A grader opening an attempt whose date was extended finds it open.' );

// The page hands in by itself when its time is up. A date that was moved or removed in the meantime wins: nothing is handed in.
foreach ( [ 'moved' => $when( 3600 ), 'removed' => null ] as $name => $date ) {
	$publish( 0, $when( 7200 ), [ $choice, $essay ] );
	[ $user, $id ] = $begin();
	$service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
	$service->save_response( 74, $id, $essay['item_uuid'], [ 'response' => [ 'text' => 'Half a thought' ], 'expected_attempt_revision' => 2 ], $user );
	$attempts->rows[ $id ]['server_deadline_at'] = $when( -2 );
	$due_on( $date );
	$refused = $service->submit( 74, $id, [ 'expected_attempt_revision' => 3, 'at_deadline' => true ], $user );
	$assert( is_wp_error( $refused ) && 'assessment_deadline_moved' === $refused->get_error_code() && 409 === $refused->get_error_data()['status'], "A page that hands in at a {$name} date is told so." );
	$assert( 'in_progress' === $attempts->rows[ $id ]['status'] && 3 === (int) $attempts->rows[ $id ]['attempt_revision'], "Nothing is handed in at a {$name} date." );
	$assert( $date === $attempts->rows[ $id ]['server_deadline_at'], "The attempt keeps the {$name} date." );
	// The learner's own button means what it says, whatever the date.
	$handed_in = $service->submit( 74, $id, [ 'expected_attempt_revision' => 3 ], $user );
	$assert( ! is_wp_error( $handed_in ) && 'needs_grading' === $handed_in['status'], "The learner can hand in before a {$name} date." );
}

// With the time really up, or up to the grace time before it by the server's clock, the page's submission is taken.
foreach ( [ -2 => 'after the end', 20 => 'on a clock a little ahead' ] as $seconds => $name ) {
	$publish( 0, $when( 7200 ), [ $choice, $essay ] );
	[ $user, $id ] = $begin();
	$service->save_response( 74, $id, $choice['item_uuid'], [ 'response' => [ 'selected_option_uuid' => 'o1' ], 'expected_attempt_revision' => 1 ], $user );
	$service->save_response( 74, $id, $essay['item_uuid'], [ 'response' => [ 'text' => 'Half a thought' ], 'expected_attempt_revision' => 2 ], $user );
	$attempts->rows[ $id ]['server_deadline_at'] = $when( $seconds );
	$due_on( $when( $seconds ) );
	$handed_in = $service->submit( 74, $id, [ 'expected_attempt_revision' => 3, 'at_deadline' => 'true' ], $user );
	$assert( ! is_wp_error( $handed_in ) && 'needs_grading' === $handed_in['status'], "The page hands in {$name}." );
}

// The pass mark and the rule for counting attempts are for the course team; the number of attempts is not.
$publish( 0, $when( 7200 ), [ $choice, $essay ] );
[ $user, $id ] = $begin();
$attempts->rows[ $id ]['attempt_snapshot']['policy']['passing_percent']  = 60;
$attempts->rows[ $id ]['attempt_snapshot']['policy']['scoring_strategy'] = 'best';
$shown = $service->get( 74, $id, $user )['policy'];
$assert( ! isset( $shown['passing_percent'] ) && ! isset( $shown['scoring_strategy'] ), 'The learner is not sent the pass mark.' );
$assert( 99 === (int) $shown['max_attempts'], 'The learner is still sent how many attempts there are.' );

fwrite( STDOUT, "lms_assessment_deadlines_test: {$assertion_count} assertions passed\n" );
