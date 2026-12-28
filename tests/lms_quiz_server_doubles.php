<?php
/**
 * Doubles for the quiz server tests: an in-memory attempt store that keeps the
 * table's unique keys, a $wpdb stand-in for the transaction calls, the policy
 * classes the assessment services ask, and the WordPress functions they call.
 * Each test requires this file and then fills in the rows it needs.
 *
 * The attempt store keeps rows in the shape the repository returns them
 * (integers cast, the snapshot decoded), so the services see what they see in
 * production.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test doubles live in one shared file.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Minimal WordPress error double. */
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

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function absint( $value ) {
	return abs( (int) $value );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function wp_list_pluck( array $list, $field ) {
	$values = [];
	foreach ( $list as $key => $row ) {
		$values[ $key ] = is_array( $row ) ? ( $row[ $field ] ?? null ) : ( $row->$field ?? null );
	}
	return $values;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function wp_salt( $scheme = 'auth' ) {
	return 'test-salt-' . $scheme;
}

function current_time( $type, $gmt = 0 ) {
	unset( $type, $gmt );
	return gmdate( 'Y-m-d H:i:s' );
}

function do_action( $hook, ...$args ) {
	unset( $hook, $args );
	return null;
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $GLOBALS['lms_test_words'][ $text ] ?? $text;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	/** Records each hook a service registers, so a test can check the wiring. */
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		unset( $priority, $accepted_args );
		$GLOBALS['quiz_fake_actions'][] = [ $hook, $callback ];
		return true;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) {
		return $GLOBALS['quiz_fake_scheduled'][ $hook ] ?? false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = [], $wp_error = false ) {
		unset( $args, $wp_error );
		$GLOBALS['quiz_fake_scheduled'][ $hook ] = [ $timestamp, $recurrence ];
		return true;
	}
}

function get_userdata( $user_id ) {
	return $GLOBALS['quiz_fake_users'][ (int) $user_id ] ?? false;
}

function get_avatar_url( $user_id ) {
	unset( $user_id );
	return '';
}

final class IARF_LMS_Learning_Feature_Gate {
	public static function enabled( $flag, $course_id = 0 ) {
		unset( $flag, $course_id );
		return true;
	}
}

final class IARF_LMS_Access_Policy {
	public static function can_manage_certificates( $course, $user_id ) {
		unset( $course, $user_id );
		return true;
	}

	public static $course = [ 'id' => 74 ];
	public static $may_grade = true;
	public static function course( $course_id ) {
		unset( $course_id );
		return self::$course;
	}
	public static function can_grade_assessments( $course, $user_id ) {
		unset( $course, $user_id );
		return self::$may_grade;
	}
	public static function can_manage_assessments( $course, $user_id ) {
		unset( $course, $user_id );
		return true;
	}
	public static $may_view_identity = true;
	public static function can_view_participant_identity( $course, $user_id ) {
		unset( $course, $user_id );
		return self::$may_view_identity;
	}
	public static function is_network_member( $user_id ) {
		unset( $user_id );
		return true;
	}
	/** No site filter is registered here, so nobody is refused. */
	public static function learner_view_refusal( $course_id, $user_id ) {
		unset( $course_id, $user_id );
		return null;
	}
}

final class IARF_LMS_Publication_Service {
	public static $snapshot = [];
	public function get_published_snapshot( $course_id ) {
		unset( $course_id );
		return self::$snapshot;
	}

	public function get_published_snapshots( array $course_ids, $include_archived = false ) {
		unset( $include_archived );
		return array_fill_keys( array_map( 'intval', $course_ids ), self::$snapshot );
	}
}

final class IARF_LMS_Learning_Audit_Service {
	public static $events = [];
	public static function record( ...$args ) {
		self::$events[] = $args;
	}
}

/** $wpdb for the calls the services make around their transactions. */
if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user_id, $capability ): bool {
		return false;
	}
}

final class Quiz_Fake_Wpdb {
	public $prefix = 'wp_';
	public $users = 'wp_users';
	public $insert_id = 0;
	public string $last_error = '';
	/** @var int[] Members the course team added. */
	public array $added = [];
	/** @var array<string,mixed> Returned for every get_row(): the published course. */
	public array $course_row = [];
	/** @var array<int,array<string,mixed>> Working syllabus rows, which an unpublished edit may change. */
	public array $syllabus_rows = [];
	public function prepare( $query, ...$args ) {
		unset( $args );
		return $query;
	}
	public function query( $sql ) {
		unset( $sql );
		return 1;
	}
	public function get_row( $sql, $output = ARRAY_A ) {
		unset( $output );
		return str_contains( (string) $sql, 'iarf_lms_courses' ) ? $this->course_row : null;
	}
	public function get_results( $sql, $output = ARRAY_A ) {
		unset( $output );
		return str_contains( (string) $sql, 'iarf_lms_syllabus' ) ? $this->syllabus_rows : [];
	}
	public function get_var( $sql ) {
		return str_starts_with( (string) $sql, 'SHOW TABLES' ) ? $this->prefix . 'iarf_lms_learning_audit_events' : 0;
	}
	public function get_col( $sql ) {
		return str_contains( (string) $sql, 'iarf_lms_learning_audit_events' ) ? $this->added : [];
	}
	public function insert( $table, $row ) {
		unset( $table, $row );
		return 1;
	}
	public function update( $table, $row, $where ) {
		unset( $table, $row, $where );
		return 1;
	}
	public function delete( $table, $where, $format = null ) {
		unset( $table, $where, $format );
		return 1;
	}
}

/**
 * Attempts and their responses, with the unique keys of the installed tables:
 * one attempt number per learner and placement, one idempotency key.
 */
final class Quiz_Fake_Attempts {
	/** @var array<int,array<string,mixed>> */
	public array $rows = [];
	/** @var array<int,array<string,mixed>> */
	public array $responses = [];
	/** @var array<int,array<int,array<string,mixed>>> Rubric scores by attempt, as rows. */
	public array $rubric = [];
	private int $next_attempt = 1;
	private int $next_response = 1;

	public function get( $course_id, $attempt_id, $for_update = false ) {
		unset( $for_update );
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		return $row && (int) $row['course_id'] === (int) $course_id ? $row : null;
	}

	/** Returns 0 when the unique keys refuse the row, as the failed insert does. */
	public function create( array $record ) {
		foreach ( $this->rows as $row ) {
			if ( (int) $row['assessment_placement_id'] === (int) $record['assessment_placement_id']
				&& (int) $row['user_id'] === (int) $record['user_id']
				&& (int) $row['attempt_number'] === (int) $record['attempt_number'] ) {
				return 0;
			}
			if ( $row['idempotency_key'] === $record['idempotency_key'] ) return 0;
		}
		$id = $this->next_attempt++;
		$row = $record;
		$row['id'] = $id;
		$row['attempt_revision'] = (int) ( $record['attempt_revision'] ?? 1 );
		$row['attempt_snapshot'] = is_string( $record['attempt_snapshot'] ) ? json_decode( $record['attempt_snapshot'], true ) : $record['attempt_snapshot'];
		$row['learner_note'] = null;
		$this->rows[ $id ] = $row;
		return $id;
	}

	/** Open attempts whose time ran out before $now_utc, oldest first (as the repository answers). */
	public function expired_open( $now_utc, $limit ) {
		$found = [];
		foreach ( $this->rows as $row ) {
			if ( in_array( $row['status'], [ 'in_progress', 'reopened' ], true ) && ! empty( $row['server_deadline_at'] ) && $row['server_deadline_at'] < $now_utc ) $found[] = $row;
		}
		usort( $found, static fn( $a, $b ) => $a['id'] <=> $b['id'] );
		return array_slice( $found, 0, (int) $limit );
	}

	public function attempt_count( $placement_id, $user_id ) {
		return count( array_filter( $this->rows, static function ( $row ) use ( $placement_id, $user_id ) {
			return (int) $row['assessment_placement_id'] === (int) $placement_id && (int) $row['user_id'] === (int) $user_id && 'voided' !== $row['status'];
		} ) );
	}

	/** One past the highest attempt number, voided attempts included, as the repository counts it. */
	public function next_attempt_number( $placement_id, $user_id ) {
		$numbers = [ 0 ];
		foreach ( $this->rows as $row ) {
			if ( (int) $row['assessment_placement_id'] === (int) $placement_id && (int) $row['user_id'] === (int) $user_id ) $numbers[] = (int) $row['attempt_number'];
		}
		return max( $numbers ) + 1;
	}

	public function active_for_placement( $placement_id, $user_id ) {
		$open = array_filter( $this->rows, static function ( $row ) use ( $placement_id, $user_id ) {
			return (int) $row['assessment_placement_id'] === (int) $placement_id && (int) $row['user_id'] === (int) $user_id && in_array( $row['status'], [ 'in_progress', 'reopened' ], true );
		} );
		usort( $open, static fn( $a, $b ) => $b['attempt_number'] <=> $a['attempt_number'] );
		return $open[0] ?? null;
	}

	public function find_by_idempotency_key( $key ) {
		foreach ( $this->rows as $row ) {
			if ( $row['idempotency_key'] === $key ) return $row;
		}
		return null;
	}

	public function list_for_learner( $course_id, $user_id ) {
		$rows = array_values( array_filter( $this->rows, static function ( $row ) use ( $course_id, $user_id ) {
			return (int) $row['course_id'] === (int) $course_id && (int) $row['user_id'] === (int) $user_id;
		} ) );
		usort( $rows, static fn( $a, $b ) => [ (int) $a['assessment_placement_id'], -(int) $a['attempt_number'] ] <=> [ (int) $b['assessment_placement_id'], -(int) $b['attempt_number'] ] );
		return $rows;
	}

	public function responses( $attempt_id ) {
		return array_values( array_filter( $this->responses, static fn( $row ) => (int) $row['attempt_id'] === (int) $attempt_id ) );
	}

	public function rubric_scores( $attempt_id ) {
		return array_values( $this->rubric[ (int) $attempt_id ] ?? [] );
	}

	public function response_for_item( $attempt_id, $item_uuid ) {
		foreach ( $this->responses as $row ) {
			if ( (int) $row['attempt_id'] === (int) $attempt_id && $row['item_uuid'] === (string) $item_uuid ) return $row;
		}
		return null;
	}

	public function ensure_response( $attempt_id, $item_uuid, array $empty = [ 'artifact_ids' => [] ] ) {
		$existing = $this->response_for_item( $attempt_id, $item_uuid );
		if ( $existing ) return (int) $existing['id'];
		$id = $this->next_response++;
		$this->responses[ $id ] = [
			'id' => $id,
			'attempt_id' => (int) $attempt_id,
			'item_uuid' => (string) $item_uuid,
			'response' => $empty,
			'auto_points' => 0.0,
			'manual_points' => 0.0,
			'grading_status' => 'ungraded',
			'grader_feedback' => '',
			'graded_by' => 0,
			'last_saved_at' => gmdate( 'Y-m-d H:i:s' ),
		];
		return $id;
	}

	public function save_response( $attempt_id, $item_uuid, $encoded_response, $response_hash ) {
		unset( $response_hash );
		$id = $this->ensure_response( $attempt_id, $item_uuid );
		$this->responses[ $id ] = array_merge( $this->responses[ $id ], [
			'response' => json_decode( (string) $encoded_response, true ),
			'auto_points' => 0.0,
			'manual_points' => 0.0,
			'grading_status' => 'ungraded',
			'grader_feedback' => '',
			'graded_by' => 0,
		] );
		return true;
	}

	public function advance_revision( $attempt_id, $expected_revision ) {
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		if ( ! $row || (int) $row['attempt_revision'] !== (int) $expected_revision ) return false;
		$this->rows[ (int) $attempt_id ]['attempt_revision']++;
		return true;
	}

	public function update_response_grade( $response_id, array $grade ) {
		if ( ! isset( $this->responses[ (int) $response_id ] ) ) return false;
		foreach ( [ 'auto_points', 'manual_points' ] as $key ) {
			if ( array_key_exists( $key, $grade ) ) $grade[ $key ] = (float) $grade[ $key ];
		}
		$this->responses[ (int) $response_id ] = array_merge( $this->responses[ (int) $response_id ], $grade );
		return true;
	}

	public function update_attempt( $attempt_id, array $changes, $expected_revision = null ) {
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		if ( ! $row ) return false;
		if ( null !== $expected_revision && (int) $row['attempt_revision'] !== (int) $expected_revision ) return false;
		foreach ( $changes as $column => $value ) {
			$this->rows[ (int) $attempt_id ][ $column ] = $value;
		}
		$this->rows[ (int) $attempt_id ]['attempt_revision']++;
		return true;
	}

	/** Attempts in progress of a course that have a deadline. */
	public function in_progress_with_deadline( $course_id ) {
		return array_values( array_filter( $this->rows, static fn( $row ) => (int) $row['course_id'] === (int) $course_id && 'in_progress' === $row['status'] && null !== $row['server_deadline_at'] ) );
	}

	/** Moves a deadline as the conditional write does: only in progress, and only from the deadline the attempt still holds. The revision stays. */
	public function move_deadline( $attempt_id, $from, $to ) {
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		if ( ! $row || 'in_progress' !== $row['status'] || (string) $row['server_deadline_at'] !== (string) $from ) return false;
		$this->rows[ (int) $attempt_id ]['server_deadline_at'] = null === $to || '' === (string) $to ? null : (string) $to;
		return true;
	}
}

/** Revisions of published assessments, by id. */
final class Quiz_Fake_Assessments {
	/** @var array<int,array<string,mixed>> */
	public array $revisions = [];
	public function revision( $revision_id ) {
		return $this->revisions[ (int) $revision_id ] ?? null;
	}
}

/** The learner's enrolment; the rollups are not under test here. */
final class Quiz_Fake_Learning {
	public function enrollment( $course_id, $user_id, $for_update = false ) {
		unset( $for_update );
		return [ 'id' => 3, 'status' => 'active', 'course_id' => (int) $course_id, 'user_id' => (int) $user_id, 'progress' => [] ];
	}
	public function recompute_evidence_rollup( $enrollment ) {
		unset( $enrollment );
		return true;
	}
	public function recompute_daily_rollup( $course_id, $day ) {
		unset( $course_id, $day );
		return true;
	}
}

/** Uploaded files of attempts, kept as the repository keeps them. */
final class Quiz_Fake_Artifacts {
	/** @var array<int,array<string,mixed>> */
	public array $rows = [];
	private int $next_id = 1;

	public function get( $artifact_id ) {
		return $this->rows[ (int) $artifact_id ] ?? null;
	}
	public function list_for_attempt( $attempt_id, $include_removed = false ) {
		return array_values( array_filter( $this->rows, static fn( $row ) => (int) $row['attempt_id'] === (int) $attempt_id && ( $include_removed || null === $row['removed_at'] ) ) );
	}
	public function list_for_item( $attempt_id, $item_uuid ) {
		return array_values( array_filter( $this->list_for_attempt( $attempt_id ), static fn( $row ) => $row['item_uuid'] === (string) $item_uuid ) );
	}
	public function active_ids_for_item( $attempt_id, $item_uuid ) {
		return array_map( static fn( $row ) => (int) $row['id'], $this->list_for_item( $attempt_id, $item_uuid ) );
	}
	public function find_by_hash( $attempt_id, $sha256 ) {
		foreach ( $this->list_for_attempt( $attempt_id ) as $row ) {
			if ( $row['sha256'] === (string) $sha256 ) return $row;
		}
		return null;
	}
	public function find_by_hash_for_item( $attempt_id, $item_uuid, $sha256 ) {
		foreach ( $this->list_for_item( $attempt_id, $item_uuid ) as $row ) {
			if ( $row['sha256'] === (string) $sha256 ) return $row;
		}
		return null;
	}
	public function create( array $record ) {
		$id = $this->next_id++;
		$this->rows[ $id ] = array_merge( [ 'removed_at' => null ], $record, [ 'id' => $id ] );
		return $id;
	}
	public function mark_removed( $artifact_id ) {
		if ( ! isset( $this->rows[ (int) $artifact_id ] ) || null !== $this->rows[ (int) $artifact_id ]['removed_at'] ) return false;
		$this->rows[ (int) $artifact_id ]['removed_at'] = gmdate( 'Y-m-d H:i:s' );
		return true;
	}
}

/**
 * A published course with one quiz placement and a revision whose settings the
 * test chooses. Returns the state the tests need to start attempts.
 */
function quiz_fake_publish( array $revision_settings, array $items, array $placement_overrides = [] ) {
	$revision = [
		'id' => 9,
		'assessment_id' => 20,
		'checksum' => 'rev-checksum',
		'checksum_valid' => true,
		'assessment' => [
			'id' => 20,
			'assessment_type' => 'quiz',
			'title' => 'Quiz',
			'instructions' => '',
			'settings' => $revision_settings + [ 'evaluation_mode' => 'graded', 'attempt_policy' => [ 'max_attempts' => 2, 'time_limit_minutes' => 0 ], 'rubric' => [] ],
			'items' => $items,
		],
	];
	$placement = array_merge( [
		'id' => 3,
		'placement_uuid' => '33333333-3333-3333-3333-333333333333',
		'assessment_id' => 20,
		'assessment_revision_id' => 9,
		'assessment_revision_checksum' => 'rev-checksum',
		'assessment_type' => 'quiz',
		'title' => 'Quiz',
		'scope_type' => 'course',
		'scope_id' => 0,
		'required' => true,
		'sort_order' => 1,
		'availability_mode' => 'always',
		'available_at' => null,
		'due_at' => null,
		'attempt_policy_override' => [],
		'completion_contribution' => 'counts',
		'config_revision' => 1,
		'checksum' => 'placement-checksum',
	], $placement_overrides );
	IARF_LMS_Publication_Service::$snapshot = [
		'learning_operations' => [
			'profile' => [ 'quizzes_enabled' => true, 'assignments_enabled' => false ],
			'placements' => [ $placement ],
		],
	];
	return [ 'revision' => $revision, 'placement' => $placement ];
}

/** Items in the shape the published snapshot carries them. */
function quiz_fake_item( $uuid, $type, $points = 5, $required = true, array $options = [] ) {
	return [
		'item_uuid' => $uuid,
		'item_type' => $type,
		'prompt' => 'Question',
		'guidance' => '',
		'points' => $points,
		'options' => $options,
		'settings' => [ 'required' => $required, 'accepted_file_types' => [], 'max_file_size_mb' => 20, 'max_files' => 5 ],
	];
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	/**
	 * Stands in for WordPress's wp_kses_post() with the two behaviours seen on
	 * plain sentences: an ampersand becomes &amp;, and a '<' that does not open
	 * a tag cuts the rest of the text.
	 */
	function wp_kses_post( $data ) {
		$data = str_replace( '&', '&amp;', (string) $data );
		if ( preg_match( '/<(?![a-zA-Z\/!?])/', $data, $match, PREG_OFFSET_CAPTURE ) ) {
			$data = substr( $data, 0, $match[0][1] );
		}
		return $data;
	}
}
