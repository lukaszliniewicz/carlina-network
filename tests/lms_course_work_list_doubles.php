<?php
/**
 * Stand-ins for the Course Work list tests. The real attempt service, attempt repository and My Course Work service
 * run over them: the WordPress functions they call, the access policy and the published snapshot, and a $wpdb that
 * answers the statements those services send, by table and clauses, from rows the test places in it.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's underscore test names.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test doubles live in one shared file.

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_data(): mixed {
			return $this->data;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

function absint( $value ): int {
	return abs( (int) $value );
}

function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
}

function sanitize_text_field( $value ): string {
	return trim( strip_tags( (string) $value ) );
}

function esc_url_raw( $value ): string {
	return (string) $value;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function wp_salt( $scheme = 'auth' ): string {
	return 'test-salt-' . $scheme;
}

function current_time( $type, $gmt = 0 ) {
	unset( $type, $gmt );
	return gmdate( 'Y-m-d H:i:s' );
}

function home_url( $path = '/' ): string {
	return 'https://network.example.test' . $path;
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function __( $text, $domain = 'default' ) {
	unset( $domain );
	return $text;
}

function wp_list_pluck( $list, $field, $index_key = null ) {
	unset( $index_key );
	return array_column( array_map( static fn( $row ) => (array) $row, (array) $list ), $field );
}

function get_current_user_id(): int {
	return (int) ( $GLOBALS['cw_current_user'] ?? 0 );
}

function user_can( $user_id, $capability ): bool {
	unset( $user_id, $capability );
	return false;
}

function do_action( $hook, ...$args ) {
	unset( $hook, $args );
}

/** Records each hook a service registers, so a test can check the wiring. */
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	unset( $priority, $accepted_args );
	$GLOBALS['cw_actions'][] = [ $hook, $callback ];
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

/** Feature switches of the site: every feature is on. */
final class IARF_LMS_Learning_Feature_Gate {
	public static function enabled( $flag, $course_id = 0 ): bool {
		unset( $flag, $course_id );
		return true;
	}
}

/** Approval and the course's graders. Everybody is approved, and nobody grades, until a test says otherwise. */
final class IARF_LMS_Access_Policy {
	/** @var int[] Members who are not approved. */
	public static array $unapproved = [];
	/** @var array<int,int[]> Course id => the user ids who may grade it. */
	public static array $graders = [];

	public static function is_network_member( $user_id ): bool {
		return ! in_array( (int) $user_id, self::$unapproved, true );
	}

	/** No site filter is registered here, so nobody is refused. */
	public static function learner_view_refusal( $course_id, $user_id ) {
		unset( $course_id, $user_id );
		return null;
	}

	public static function can_grade_assessments( $course, $user_id ): bool {
		return in_array( (int) $user_id, self::$graders[ (int) ( $course->id ?? 0 ) ] ?? [], true );
	}

	public static function course( $course_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", $course_id ) );
	}

	/** The learner's enrolment, from the same place the attempt service asks. */
	public static function enrollment_status( $course_id, $user_id ): string {
		return (string) ( ( new IARF_LMS_Learning_Repository() )->enrollment( $course_id, $user_id )['status'] ?? '' );
	}

	/** Everybody but the members who are not approved. */
	public static function unrefused_user_ids( $course_id, array $user_ids ): array {
		unset( $course_id );
		return array_values( array_diff( $user_ids, self::$unapproved ) );
	}
}

/** The published snapshot of each course. A WP_Error stands for a snapshot that cannot be read. */
final class IARF_LMS_Publication_Service {
	/** @var array<int,mixed> */
	public static array $snapshots = [];
	/** @var int[] The courses whose snapshot was read, in order. */
	public static array $reads = [];

	public function get_published_snapshot( $course_id ) {
		self::$reads[] = (int) $course_id;
		return self::$snapshots[ (int) $course_id ] ?? null;
	}
}

/** The learner's enrolment: active in every course unless a test overrides it. */
final class IARF_LMS_Learning_Repository {
	/** @var array<int,string> Course id => enrolment status. */
	public static array $statuses = [];
	/** @var array<int,string> User id => enrolment status, for a person who differs from the rest of the course. */
	public static array $people = [];

	public function enrollment( $course_id, $user_id, $for_update = false ) {
		unset( $for_update );
		$status = self::$people[ (int) $user_id ] ?? self::$statuses[ (int) $course_id ] ?? 'active';
		return $status ? [ 'id' => 3, 'status' => $status, 'course_id' => (int) $course_id, 'user_id' => (int) $user_id, 'progress' => [] ] : null;
	}
}

/** The published revisions of assessments, by revision id. */
final class IARF_LMS_Assessment_Repository {
	/** @var array<int,array<string,mixed>> */
	public static array $revisions = [];

	public function revision( $revision_id ) {
		return self::$revisions[ (int) $revision_id ] ?? null;
	}
}

/** Uploaded files. The Course Work list never reads them. */
final class IARF_LMS_Assessment_Artifact_Repository {
	public function list_for_attempt( $attempt_id, $include_removed = false ) {
		unset( $attempt_id, $include_removed );
		return [];
	}
}

/**
 * The $wpdb the repositories and services use. It answers the statements the Course Work reads by the table and
 * clauses they name, and keeps a log of every statement so that a test can count them.
 */
final class Cw_Fake_Wpdb {
	public $prefix = 'wp_';
	public $users  = 'wp_users';
	/** @var int[] Accounts that are gone: a join on the users table leaves their work out. */
	public array $deleted_users = [];
	public string $last_error = '';
	/** @var string[] Every statement sent, in order. */
	public array $statements = [];
	/** @var array<int,array<string,mixed>> Attempt rows, as the table stores them. */
	public array $attempts = [];
	/** @var int[] Courses in which the person is enrolled and that have an activity row. */
	public array $enrolled_course_ids = [];
	/** @var array<int,string> Course id => enrolment status; a course not listed is active. */
	public array $enrolment_status = [];
	/** @var array<int,array<string,mixed>> Course rows by id, as the published-course read finds them. */
	public array $courses = [];
	/** @var array<int,array<string,mixed>> Courses the managing and staffing query finds for the person. */
	public array $grading_courses = [];
	/** A statement containing this text fails, as a lost connection does. */
	public ?string $fail_on = null;

	public function prepare( $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$index = 0;
		return (string) preg_replace_callback( '/%[sd]/', static function ( $match ) use ( &$index, $args ) {
			$value = $args[ $index++ ] ?? '';
			return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
		}, (string) $query );
	}

	public function query( $sql ) {
		$this->begin( $sql );
		return $this->fails( $sql ) ? false : 1;
	}

	public function get_row( $sql, $output = OBJECT ) {
		$sql = $this->begin( $sql );
		if ( $this->fails( $sql ) ) return null;
		if ( 1 === preg_match( '/FROM wp_iarf_lms_courses WHERE id=(\d+)/', $sql, $match ) ) {
			$row = $this->courses[ (int) $match[1] ] ?? null;
			if ( null === $row ) return null;
			return ARRAY_A === $output ? $row : (object) $row;
		}
		return null;
	}

	public function get_results( $sql, $output = OBJECT ) {
		$sql = $this->begin( $sql );
		if ( $this->fails( $sql ) ) return [];
		$rows = [];
		if ( str_contains( $sql, 'FROM wp_iarf_lms_courses c' ) ) {
			$rows = $this->grading_courses;
		} elseif ( str_contains( $sql, 'GROUP BY t.course_id' ) ) {
			$rows = $this->waiting_rows( $sql, $this->quoted_list( $sql, 't\.status' ) );
		} elseif ( 1 === preg_match( '/course_id=(\d+) AND user_id=(\d+)/', $sql, $match ) ) {
			$rows = array_values( array_filter( $this->attempts, static fn( array $row ) => (int) $row['course_id'] === (int) $match[1] && (int) $row['user_id'] === (int) $match[2] ) );
		}
		return ARRAY_A === $output ? $rows : array_map( static fn( array $row ) => (object) $row, $rows );
	}

	public function get_col( $sql ) {
		$sql = $this->begin( $sql );
		if ( $this->fails( $sql ) ) return [];
		if ( ! str_contains( $sql, 'FROM wp_iarf_lms_enrollment en' ) ) return [];
		$allowed = $this->quoted_list( $sql, 'en\.status' );
		return array_values( array_filter(
			$this->enrolled_course_ids,
			fn( $course_id ) => in_array( $this->enrolment_status[ (int) $course_id ] ?? 'active', $allowed, true )
		) );
	}

	/** The quoted values of the IN list that follows the column the pattern names, as the statement gives them. */
	private function quoted_list( string $sql, string $column_pattern ): array {
		if ( 1 !== preg_match( '/' . $column_pattern . ' IN \(([^)]*)\)/', $sql, $match ) ) return [];
		preg_match_all( "/'([^']*)'/", $match[1], $values );
		return $values[1];
	}

	public function get_var( $sql ) {
		$this->begin( $sql );
		return null;
	}

	/** Rows of attempts waiting for a grade: the statuses the statement names, one row per course of its IN list that has any. */
	private function waiting_rows( string $sql, array $statuses ): array {
		$ids = 1 === preg_match( '/course_id IN \(([\d,]+)\)/', $sql, $match ) ? array_map( 'intval', explode( ',', $match[1] ) ) : [];
		$gone = str_contains( $sql, 'INNER JOIN wp_users u ON u.ID=t.user_id' ) ? $this->deleted_users : [];
		$rows = [];
		foreach ( $ids as $course_id ) {
			$waiting = array_values( array_filter( $this->attempts, static fn( array $row ) => (int) $row['course_id'] === $course_id && in_array( $row['status'], $statuses, true ) && ! in_array( (int) $row['user_id'], $gone, true ) ) );
			if ( ! $waiting ) continue;
			$rows[] = [
				'course_id'           => $course_id,
				'waiting'             => count( $waiting ),
				'oldest_submitted_at' => min( array_column( $waiting, 'submitted_at' ) ),
			];
		}
		return $rows;
	}

	/** Logs a statement, prepares it when it still has placeholders, and clears the last error as a new query does. */
	private function begin( $sql ): string {
		$sql = (string) $sql;
		$this->statements[] = $sql;
		$this->last_error   = '';
		return $sql;
	}

	private function fails( string $sql ): bool {
		if ( null === $this->fail_on || ! str_contains( $sql, $this->fail_on ) ) return false;
		$this->last_error = 'Simulated database failure.';
		return true;
	}
}

/** The attempt snapshot as the start of an attempt writes it; the policy values the test gives replace the defaults. */
function cw_snapshot( array $policy = [] ): array {
	return [
		'schema'          => 2,
		'assessment'      => [ 'id' => 20, 'assessment_type' => 'quiz', 'evaluation_mode' => 'graded', 'title' => 'Quiz', 'instructions' => '', 'items' => [] ],
		'policy'          => $policy + [ 'max_attempts' => 2, 'time_limit_minutes' => 0, 'passing_percent' => 70, 'feedback_mode' => 'after_grading' ],
		'rubric'          => [],
		'points_possible' => 5.0,
	];
}

/** An attempt row as the table holds it: the snapshot as JSON, the flags as the database writes them. */
function cw_attempt( array $overrides = [] ): array {
	$row = [
		'id'                       => 1,
		'assessment_id'            => 20,
		'assessment_revision_id'   => 9,
		'assessment_placement_id'  => 3,
		'course_id'                => 74,
		'course_revision_id'       => 12,
		'placement_config_revision' => 1,
		'enrollment_id'            => 3,
		'user_id'                  => 8,
		'attempt_number'           => 1,
		'attempt_revision'         => 1,
		'grader_user_id'           => 0,
		'status'                   => 'in_progress',
		'started_at'               => gmdate( 'Y-m-d H:i:s', time() - 600 ),
		'server_deadline_at'       => null,
		'submitted_at'             => null,
		'graded_at'                => null,
		'returned_at'              => null,
		'points_earned'            => 0.0,
		'points_possible'          => 5.0,
		'passed'                   => null,
		'learner_note'             => null,
		'attempt_snapshot'         => wp_json_encode( cw_snapshot() ),
		'idempotency_key'          => 'cw-key-' . uniqid(),
	];
	$row = array_merge( $row, $overrides );
	if ( is_array( $row['attempt_snapshot'] ) ) $row['attempt_snapshot'] = wp_json_encode( $row['attempt_snapshot'] );
	return $row;
}

/** A quiz placement of the published snapshot, with the dates the test gives it. */
function cw_placement( array $overrides = [] ): array {
	return array_merge( [
		'id'                           => 3,
		'placement_uuid'               => '33333333-3333-3333-3333-333333333333',
		'assessment_id'                => 20,
		'assessment_revision_id'       => 9,
		'assessment_revision_checksum' => 'rev-checksum',
		'assessment_type'              => 'quiz',
		'title'                        => 'Quiz',
		'scope_type'                   => 'course',
		'scope_id'                     => 0,
		'required'                     => true,
		'sort_order'                   => 1,
		'availability_mode'            => 'inherited',
		'available_at'                 => null,
		'due_at'                       => null,
		'attempt_policy_override'      => [],
		'completion_contribution'      => 'counts',
		'config_revision'              => 1,
		'checksum'                     => 'placement-checksum',
	], $overrides );
}

/** The published snapshot of a course with these placements, and the revision they refer to. */
function cw_publish( int $course_id, array $placements, array $revision_settings = [], string $title = '' ): void {
	IARF_LMS_Publication_Service::$snapshots[ $course_id ] = [
		'learning_operations' => [
			'profile'    => [ 'quizzes_enabled' => true, 'assignments_enabled' => false ],
			'placements' => $placements,
		],
	];
	if ( '' !== $title ) IARF_LMS_Publication_Service::$snapshots[ $course_id ]['course'] = [ 'title' => $title ];
	IARF_LMS_Assessment_Repository::$revisions[9] = [
		'id'             => 9,
		'assessment_id'  => 20,
		'checksum'       => 'rev-checksum',
		'checksum_valid' => true,
		'assessment'     => [
			'id'         => 20,
			'title'      => 'Quiz',
			'items'      => [],
			'settings'   => $revision_settings + [
				'evaluation_mode' => 'graded',
				'attempt_policy'  => [ 'max_attempts' => 2, 'time_limit_minutes' => 0 ],
				'rubric'          => [],
			],
		],
	];
}

/** A course row as the published-course read returns it. */
function cw_course( int $course_id, string $title = 'Course', array $overrides = [] ): array {
	return array_merge( [
		'id'                    => $course_id,
		'status'                => 'published',
		'published_revision_id' => 12,
		'slug'                  => 'course-' . $course_id,
		'title'                 => $title,
	], $overrides );
}

/** A UTC MySQL datetime $seconds from now. */
function cw_time( int $seconds ): string {
	return gmdate( 'Y-m-d H:i:s', time() + $seconds );
}

/**
 * A course_work() answer built by hand, for the tests of how the list reads each state. Each entry is given its
 * state and the fields course_work() gives it; the unit lock is null unless the test sets one.
 */
final class Cw_Scripted_Course_Work {
	/** @var array<int,mixed> Answer by course id: an array, a WP_Error, or an exception to throw. */
	public array $answers = [];
	/** @var int[] Courses asked for, in order. */
	public array $asked = [];

	public function course_work( $course_id, $user_id, $scope_type = '', $scope_id = 0 ) {
		unset( $user_id, $scope_type, $scope_id );
		$this->asked[] = (int) $course_id;
		$answer        = $this->answers[ (int) $course_id ] ?? [];
		if ( $answer instanceof Throwable ) throw $answer;
		return $answer;
	}
}

/** One activity of a scripted answer. */
function cw_entry( array $overrides ): array {
	return array_merge( [
		'placement_id'     => 1,
		'title'            => 'Activity',
		'assessment_type'  => 'quiz',
		'required'         => true,
		'state'            => 'available',
		'lock'             => null,
		'attempt'          => null,
		'effective_due_at' => null,
		'timed'            => false,
		'can_retry'        => false,
	], $overrides );
}

/** A scripted answer for a course: its entries, grouped by state as course_work() groups them. */
function cw_answer( int $course_id, string $title, array $entries ): array {
	$groups = [ 'available' => [], 'upcoming' => [], 'in_progress' => [], 'awaiting_feedback' => [], 'returned' => [], 'completed' => [], 'closed' => [] ];
	foreach ( $entries as $entry ) {
		$groups[ $entry['state'] ][] = $entry;
	}
	return [
		'course_id' => $course_id,
		'course'    => [ 'id' => $course_id, 'slug' => 'course-' . $course_id, 'title' => $title ],
		'groups'    => $groups,
	];
}

/** The attempt summary an entry carries, as attempt_summary() gives it. */
function cw_attempt_summary( array $overrides = [] ): array {
	return array_merge( [
		'id'             => 1,
		'attempt_number' => 1,
		'status'         => 'in_progress',
		'submitted_at'   => null,
		'deadline_at'    => null,
		'returned_at'    => null,
		'passed'         => null,
	], $overrides );
}
