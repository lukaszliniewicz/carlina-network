<?php
/**
 * A site that refuses a member the content of a course refuses it behind every door: course work, reading, starting
 * and answering an attempt, attaching and removing its files, marking an item complete, recording playback, and the
 * course's reminders. A refused member's attempts and enrolment are not read and nothing is written, and course staff
 * pass without the site being asked. The policy and the services are the real ones; the database and the stores are in
 * memory.
 *
 *   php tests/lms_view_refusal_reads_test.php
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
define( 'MB_IN_BYTES', 1048576 );
define( 'DAY_IN_SECONDS', 86400 );
// The file to attach is written by this test, so the check that it came with the request does not apply.
define( 'WP_CLI', true );

const COURSE = 41;
/** A course whose row is gone while an attempt and an enrolment on it are left. */
const LOST_COURSE = 99;
const PLACEMENT   = 3;
const ITEM        = '11111111-1111-1111-1111-111111111111';
const FILE_ITEM   = '22222222-2222-2222-2222-222222222222';

const LEARNER = 7;
const ALLOWED = 9;
/** Enrolled, with an account that still waits for approval. */
const PENDING = 8;
/** A public contributor who takes the course's notices. Not staff. */
const AUTHOR = 31;
/** Has a staff row without any right to manage the course. */
const ANALYST = 21;
/** Named as manager on the course row, without a staff row, as on an older course. */
const MANAGER = 5;
const ADMIN   = 1;
/** A site administrator whose own account still waits for approval. */
const PENDING_ADMIN = 2;
const STAFF         = array( 'an analyst' => ANALYST, 'the manager of an older course' => MANAGER, 'a site administrator' => ADMIN );

$GLOBALS['iarf_test_filters'] = array();
function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
	$GLOBALS['iarf_test_filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['iarf_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function has_filter( $hook ) { return isset( $GLOBALS['iarf_test_filters'][ $hook ] ); }
class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_file_name( $value ) { return basename( (string) $value ); }
function sanitize_mime_type( $value ) { return (string) $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_list_pluck( array $rows, $field ) { return array_column( $rows, $field ); }
function wp_salt( $scheme = 'auth' ) { return 'test-salt'; }
function current_time( $type, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function do_action( $hook, ...$args ) {}
function user_can( $user_id, $capability ) { return in_array( (int) $user_id, array( ADMIN, PENDING_ADMIN ), true ) && 'manage_options' === $capability; }
function get_user_meta( $user_id, $key, $single = false ) { return in_array( (int) $user_id, array( PENDING, PENDING_ADMIN ), true ) ? 'pending' : 'approved'; }

final class IARF_LMS_Learning_Feature_Gate {
	public static function enabled( $flag, $course_id = 0 ) { return true; }
}
final class IARF_LMS_Learning_Audit_Service {
	public static function record( ...$args ) {}
}
final class IARF_LMS_Learning_Rollup_Service {
	public static function enqueue( ...$args ) {}
}
/** The protected media store. It counts the files it is given. */
final class IARF_Protected_Media_Ingest_Service {
	public static int $files = 0;
	public static function ingest_file( $path, array $args ) {
		++self::$files;
		return array( 'object' => array( 'id' => 700 ), 'reference_id' => 1 );
	}
}
final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ) {
		return array( 'contributors' => array( array( 'network_user_id' => AUTHOR, 'receive_notifications' => 1 ) ) );
	}
}
/** The published course, with one activity. It counts its reads. */
final class IARF_LMS_Publication_Service {
	public static int $reads = 0;
	public function get_published_snapshot( $course_id ) {
		++self::$reads;
		return array(
			'learning_operations' => array(
				'profile'    => array( 'quizzes_enabled' => 1 ),
				'placements' => array(
					array(
						'id' => PLACEMENT, 'placement_uuid' => 'placement', 'assessment_id' => 20, 'assessment_revision_id' => 9, 'assessment_revision_checksum' => 'checksum',
						'assessment_type' => 'quiz', 'title' => 'Quiz', 'scope_type' => 'course', 'scope_id' => 0, 'config_revision' => 1, 'checksum' => 'placement-checksum',
					),
				),
			),
		);
	}
}

/** The course, its staff and its enrolments. Rows hold only the columns a statement names, as MySQL returns them. */
final class View_Refusal_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $statements = array();
	public array $progress_writes = array();
	private const COURSE_ROW = array(
		'id' => COURSE, 'title' => 'Course', 'slug' => 'course', 'type' => 'live', 'status' => 'published', 'published_revision_id' => 1201,
		'access_mode' => 'enrollment', 'requires_enrollment' => 1, 'manager_user_id' => MANAGER, 'instructor_id' => 0,
	);
	private const STAFF_ROW = array( 'id' => 1, 'course_id' => COURSE, 'user_id' => ANALYST, 'role' => 'analyst', 'status' => 'active', 'can_edit_course_content' => 0, 'can_manage_course_staff' => 0, 'receive_notifications' => 1 );

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		return vsprintf( str_replace( '%s', "'%s'", (string) $query ), $args );
	}
	public function get_row( $sql, $output = OBJECT ) {
		$this->statements[] = $sql;
		$row = null;
		if ( str_contains( $sql, 'wp_iarf_lms_courses' ) && COURSE === $this->number( $sql, 'id' ) ) $row = self::COURSE_ROW;
		if ( str_contains( $sql, 'wp_iarf_lms_course_staff' ) && ANALYST === $this->number( $sql, 'user_id' ) ) $row = self::STAFF_ROW;
		if ( str_contains( $sql, 'wp_iarf_lms_enrollment' ) ) $row = array( 'id' => 3, 'user_id' => $this->number( $sql, 'user_id' ), 'course_id' => COURSE, 'status' => 'active', 'progress' => '[]' );
		if ( null === $row ) return null;
		$row = $this->named_columns( $sql, $row );
		return ARRAY_A === $output ? $row : (object) $row;
	}
	public function get_var( $sql ) {
		$this->statements[] = $sql;
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) return explode( "'", $sql )[1];
		return str_contains( $sql, 'SELECT manager_user_id' ) && COURSE === $this->number( $sql, 'id' ) ? MANAGER : null;
	}
	public function get_col( $sql ) {
		$this->statements[] = $sql;
		if ( str_contains( $sql, 'wp_iarf_lms_course_staff' ) ) return COURSE === $this->number( $sql, 'course_id' ) ? array( ANALYST ) : array();
		return array( LEARNER, ALLOWED, PENDING );
	}
	public function get_results( $sql, $output = OBJECT ) {
		$this->statements[] = $sql;
		return str_contains( $sql, 'wp_iarf_lms_course_staff' ) ? array( self::STAFF_ROW ) : array();
	}
	public function query( $sql ) {
		$this->statements[] = $sql;
		return 1;
	}
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->progress_writes[] = $data['progress'] ?? null;
		return 1;
	}
	private function number( string $sql, string $column ): int {
		return preg_match( '/\b' . $column . '\s*=\s*(\d+)/', $sql, $match ) ? (int) $match[1] : 0;
	}
	private function named_columns( string $sql, array $row ): array {
		preg_match( '/^\s*SELECT\s+(.+?)\s+FROM/s', $sql, $match );
		return '*' === $match[1] ? $row : array_intersect_key( $row, array_flip( array_map( 'trim', explode( ',', $match[1] ) ) ) );
	}
}

/** One open attempt for each person, numbered as the person is. Every call is remembered. */
final class View_Refusal_Attempts {
	public array $calls = array();
	private array $rows = array();
	private function row( int $id, int $course_id, int $user_id ): array {
		$item  = array( 'item_uuid' => ITEM, 'item_type' => 'short_answer', 'prompt' => 'Question', 'points' => 5, 'settings' => array(), 'options' => array() );
		$items = array( $item, array_merge( $item, array( 'item_uuid' => FILE_ITEM, 'item_type' => 'file_submission' ) ) );
		return array(
			'id' => $id, 'course_id' => $course_id, 'assessment_placement_id' => PLACEMENT, 'user_id' => $user_id, 'attempt_number' => 1, 'attempt_revision' => 1, 'status' => 'in_progress',
			'started_at' => '2026-12-20 10:00:00', 'server_deadline_at' => null, 'points_earned' => 0, 'points_possible' => 5, 'passed' => null,
			'attempt_snapshot' => array( 'assessment' => array( 'assessment_type' => 'quiz', 'title' => 'Quiz', 'instructions' => '', 'items' => $items ), 'policy' => array(), 'rubric' => array() ),
		);
	}
	public function get( $course_id, $attempt_id, $for_update = false ) {
		$this->calls[] = 'get';
		$row = $this->rows[ $attempt_id ] ?? ( LOST_COURSE === $attempt_id ? $this->row( LOST_COURSE, LOST_COURSE, LEARNER ) : $this->row( $attempt_id, COURSE, $attempt_id ) );
		return $course_id === $row['course_id'] ? $row : null;
	}
	public function create( array $record ) {
		$this->calls[] = 'create';
		$this->rows[1000] = $this->row( 1000, COURSE, $record['user_id'] );
		return 1000;
	}
	public function ensure_response( ...$args ) { $this->calls[] = 'ensure_response'; return 1; }
	public function save_response( ...$args ) { $this->calls[] = 'save_response'; return true; }
	public function advance_revision( ...$args ) { $this->calls[] = 'advance_revision'; return true; }
	public function update_attempt( ...$args ) { $this->calls[] = 'update_attempt'; return true; }
	public function list_for_learner( ...$args ) { $this->calls[] = 'list_for_learner'; return array(); }
	public function active_for_placement( ...$args ) { $this->calls[] = 'active_for_placement'; return null; }
	public function find_by_idempotency_key( ...$args ) { $this->calls[] = 'find_by_idempotency_key'; return null; }
	public function attempt_count( ...$args ) { $this->calls[] = 'attempt_count'; return 0; }
	public function next_attempt_number( ...$args ) { $this->calls[] = 'next_attempt_number'; return 1; }
	public function responses( ...$args ) { $this->calls[] = 'responses'; return array(); }
	public function rubric_scores( ...$args ) { $this->calls[] = 'rubric_scores'; return array(); }
}
final class View_Refusal_Assessments {
	public function revision( $revision_id ) {
		return array( 'id' => 9, 'assessment_id' => 20, 'checksum' => 'checksum', 'checksum_valid' => true, 'assessment' => array( 'id' => 20, 'assessment_type' => 'quiz', 'title' => 'Quiz', 'instructions' => '', 'settings' => array(), 'items' => array() ) );
	}
}
/** Everyone is enrolled. The enrolment reads are remembered. */
final class View_Refusal_Learning {
	public int $enrolment_reads = 0;
	public function enrollment( $course_id, $user_id, $for_update = false ) {
		++$this->enrolment_reads;
		return array( 'id' => 3, 'course_id' => $course_id, 'user_id' => $user_id, 'status' => 'active', 'progress' => array() );
	}
	public function recompute_evidence_rollup( $enrollment ) {}
	public function recompute_daily_rollup( $course_id, $day ) {}
	public function course_has_item( $course_id, $syllabus_id ) { return true; }
	public function last_received_at( $enrollment_id ) { return null; }
	public function event_by_session_sequence( $session_uuid, $sequence_no ) { return null; }
	public function insert_event( array $event ) { return array( 'duplicate' => false ); }
	public function media_progress( ...$args ) { return null; }
	public function save_media_progress( ...$args ) { return true; }
}
/** Every attempt has one file, numbered as the attempt is. The lists are left empty. */
final class View_Refusal_Artifacts {
	public function get( $artifact_id ) { return array( 'id' => $artifact_id, 'attempt_id' => $artifact_id, 'item_uuid' => FILE_ITEM, 'media_object_id' => 0, 'removed_at' => null ); }
	public function list_for_attempt( $attempt_id ) { return array(); }
	public function list_for_item( $attempt_id, $item_uuid ) { return array(); }
	public function active_ids_for_item( $attempt_id, $item_uuid ) { return array(); }
	public function find_by_hash_for_item( $attempt_id, $item_uuid, $sha256 ) { return null; }
	public function create( array $record ) { return 1; }
	public function mark_removed( $artifact_id ) { return true; }
}
// An upload and a removal are answered by an attempt service of their own making, which finds its stores by name.
class_alias( View_Refusal_Attempts::class, 'IARF_LMS_Assessment_Attempt_Repository' );
class_alias( View_Refusal_Assessments::class, 'IARF_LMS_Assessment_Repository' );
class_alias( View_Refusal_Learning::class, 'IARF_LMS_Learning_Repository' );
class_alias( View_Refusal_Artifacts::class, 'IARF_LMS_Assessment_Artifact_Repository' );

$lms = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $lms . '/staff/class-course-staff-repository.php';
require_once $lms . '/services/class-access-policy.php';
require_once $lms . '/assessments/class-assessment-attempt-service.php';
require_once $lms . '/assessments/class-assessment-artifact-service.php';
require_once $lms . '/learning/class-learning-event-service.php';
require_once $lms . '/services/class-enrollment-service.php';
require_once $lms . '/services/class-notification-service.php';

$checks   = 0;
$failures = array();
$check    = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	++$checks;
	if ( ! $condition ) $failures[] = $message;
};

/** A site that refuses everyone but the people it is given, without naming a status. It remembers whom it is asked about. */
$asked  = array();
$refuse = static function ( array $allowed = array() ) use ( &$asked ): void {
	$asked                        = array();
	$GLOBALS['iarf_test_filters'] = array();
	add_filter( 'iarf_lms_may_view', static function ( $decision, $course_id, $user_id ) use ( $allowed, &$asked ) {
		$asked[] = $user_id;
		return in_array( $user_id, $allowed, true ) ? $decision : new WP_Error( 'course_paid', 'Join the programme to open this course.', array( 'link' => 'https://iarf.example/join' ) );
	} );
};
$is_refusal = static fn( $answer ): bool => is_wp_error( $answer )
	&& 'course_paid' === $answer->get_error_code()
	&& 'Join the programme to open this course.' === $answer->get_error_message()
	&& array( 'status' => 403, 'link' => 'https://iarf.example/join' ) === $answer->get_error_data();

$db = $attempts = $learning = $service = $files = $events = null;
$reset = static function () use ( &$db, &$attempts, &$learning, &$service, &$files, &$events ): void {
	$db              = new View_Refusal_DB();
	$GLOBALS['wpdb'] = $db;
	$attempts        = new View_Refusal_Attempts();
	$learning        = new View_Refusal_Learning();
	$service         = new IARF_LMS_Assessment_Attempt_Service( $attempts, new View_Refusal_Assessments(), $learning, new View_Refusal_Artifacts() );
	$files           = new IARF_LMS_Assessment_Artifact_Service( $attempts, new View_Refusal_Artifacts() );
	$events          = new IARF_LMS_Learning_Event_Service( $learning );
	IARF_LMS_Publication_Service::$reads        = 0;
	IARF_Protected_Media_Ingest_Service::$files = 0;
};
$answer = array( 'response' => array( 'text' => 'An answer' ), 'expected_attempt_revision' => 1 );
$notes  = tempnam( sys_get_temp_dir(), 'view-refusal' );
file_put_contents( $notes, "Notes for the assignment.\n" );
register_shutdown_function( static fn() => unlink( $notes ) );
$upload   = array( 'name' => 'notes.txt', 'tmp_name' => $notes, 'error' => UPLOAD_ERR_OK, 'type' => 'text/plain' );
$playback = array(
	'event_uuid' => '33333333-3333-4333-8333-333333333333', 'session_uuid' => '44444444-4444-4444-8444-444444444444', 'sequence_no' => 1,
	'event_type' => 'play', 'occurred_at' => gmdate( 'c' ), 'syllabus_id' => 10, 'duration_ms' => 60000,
);
$doors = array(
	'the published context'    => static function ( int $user ) use ( &$service ) { return $service->published_context( COURSE, $user ); },
	'the course work list'     => static function ( int $user ) use ( &$service ) { return $service->course_work( COURSE, $user ); },
	'starting an attempt'      => static function ( int $user ) use ( &$service ) { return $service->start( COURSE, PLACEMENT, array( 'idempotency_key' => 'start-key-1' ), $user ); },
	'reading an attempt'       => static function ( int $user ) use ( &$service ) { return $service->get( COURSE, $user, $user ); },
	'saving an answer'         => static function ( int $user ) use ( &$service, $answer ) { return $service->save_response( COURSE, $user, ITEM, $answer, $user ); },
	'handing work in'          => static function ( int $user ) use ( &$service, $answer ) { return $service->submit( COURSE, $user, $answer, $user ); },
	'attaching a file'         => static function ( int $user ) use ( &$files, $upload ) {
		add_filter( 'iarf_lms_assessment_artifact_scan', static fn() => 'clean' );
		return $files->upload( COURSE, $user, FILE_ITEM, 1, $upload, $user );
	},
	'removing a file'          => static function ( int $user ) use ( &$files ) { return $files->remove( COURSE, $user, $user, 1, $user ); },
	'marking an item complete' => static function ( int $user ) { return ( new IARF_LMS_Enrollment_Service() )->update_progress( COURSE, $user, 10, true ); },
	'recording playback'       => static function ( int $user ) use ( &$events, $playback ) {
		$answer = $events->ingest( COURSE, $user, array( $playback ) );
		// A batch is answered even when nothing in it was recorded, and that is not being let in.
		return is_wp_error( $answer ) || array( $playback['event_uuid'] ) === $answer['accepted'] ? $answer : null;
	},
);

foreach ( $doors as $door => $open ) {
	// 1. A refused member gets the site's message and link with 403. Their attempts and enrolment are not read, and nothing is written.
	$reset();
	$refuse();
	$check( $is_refusal( $open( LEARNER ) ), "{$door}: a refused member gets the site's refusal, with 403" );
	$check( array( LEARNER ) === array_values( array_unique( $asked ) ), "{$door}: the site is asked about the member" );
	$check( array() === $attempts->calls && 0 === $learning->enrolment_reads && 0 === IARF_LMS_Publication_Service::$reads, "{$door}: a refused member's attempts, enrolment and course are not read" );
	$check( array() === $db->progress_writes && ! in_array( 'START TRANSACTION', $db->statements, true ) && 0 === IARF_Protected_Media_Ingest_Service::$files, "{$door}: a refused member writes nothing" );

	// 2. The same door opens to a member the site allows, so the refusal alone closed it.
	$reset();
	$refuse( array( ALLOWED ) );
	$check( is_array( $open( ALLOWED ) ), "{$door}: a member the site allows is let in" );

	// 3. Staff pass, and the site is not asked about them.
	foreach ( STAFF as $who => $user ) {
		$reset();
		$refuse();
		$check( is_array( $open( $user ) ), "{$door}: {$who} is not refused" );
		$check( array() === $asked, "{$door}: the site is not asked about {$who}" );
	}
}

// 4. Course work asks about a visitor too. A pending account is refused as before, whatever the site says.
$reset();
$refuse();
$check( $is_refusal( $service->published_context( COURSE ) ), 'the published context: a visitor is refused' );
$refuse( array( PENDING ) );
$pending = $service->published_context( COURSE, PENDING );
$check( is_wp_error( $pending ) && 'course_work_forbidden' === $pending->get_error_code() && array() === $asked, 'the published context: a pending account is refused before the site is asked' );
$pending = ( new IARF_LMS_Enrollment_Service() )->update_progress( COURSE, PENDING, 10, true );
$check( is_wp_error( $pending ) && 'account_pending' === $pending->get_error_code() && array() === $asked, 'marking an item complete: a pending account is refused before the site is asked' );
$pending = $doors['recording playback']( PENDING );
$check( is_wp_error( $pending ) && 'learning_events_forbidden' === $pending->get_error_code() && array() === $asked, 'recording playback: a pending account is refused before the site is asked' );
$check( is_array( $service->get( COURSE, PENDING_ADMIN, PENDING_ADMIN ) ) && array() === $asked, 'reading an attempt: a site administrator is not refused, whatever the state of their own account' );

// 5. Without a course row nobody can be recognised as staff or put to the site, so the answer is no where a site asks.
$refuse( array( LEARNER ) );
$lost = $service->get( LOST_COURSE, LOST_COURSE, LEARNER );
$check( is_wp_error( $lost ) && array( 'status' => 404 ) === $lost->get_error_data(), 'an attempt on a course that cannot be read is not found' );

// 6. A course's reminders and notices reach nobody the site refuses, and still reach its staff.
$recipients = static function ( int $course_id ): array {
	$ids = ( new ReflectionMethod( IARF_LMS_Notification_Service::class, 'get_operational_recipient_ids' ) )->invoke( new IARF_LMS_Notification_Service(), $course_id );
	sort( $ids );
	return $ids;
};
$GLOBALS['iarf_test_filters'] = array();
$reset();
$check( array( MANAGER, LEARNER, PENDING, ALLOWED, ANALYST, AUTHOR ) === $recipients( COURSE ), 'reminders: with no site filter every recipient stays' );
$reset();
$refuse( array( ALLOWED ) );
$check( array( MANAGER, ALLOWED, ANALYST ) === $recipients( COURSE ), 'reminders: the refused members and the refused contributor are left out, the staff and the allowed member stay' );
sort( $asked );
$check( array( LEARNER, PENDING, ALLOWED, AUTHOR ) === $asked, 'reminders: the site is asked once about each person who is not staff' );
$staff_reads = array_filter( $db->statements, static fn( $sql ) => str_contains( $sql, 'SELECT * FROM wp_iarf_lms_course_staff' ) );
$check( 1 === count( $staff_reads ), 'reminders: the staff rows are read once for the whole list' );
$reset();
$refuse( array( LEARNER ) );
$check( array() === $recipients( LOST_COURSE ), 'reminders: a course that cannot be read reminds nobody' );

if ( array() !== $failures ) {
	foreach ( $failures as $failure ) fwrite( STDERR, "FAIL: {$failure}\n" );
	fwrite( STDERR, count( $failures ) . " of {$checks} checks failed.\n" );
	exit( 1 );
}
echo "LMS view refusal reads: {$checks} checks passed.\n";
