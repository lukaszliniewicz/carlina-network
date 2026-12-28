<?php
/**
 * The teacher's preview of an assessment: the learner's view, the limits of one placement, and what the server makes of
 * answers sent for checking.
 *
 * A preview reads and writes nothing, gives no answer away before answers are sent, and scores the same answers to the
 * same points, total and pass as a real attempt, including exactly at the pass mark. The real classes run over the
 * stand-ins in this file, which record every database call and every action.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test doubles live beside the test.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Minimal WordPress error double. */
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

function absint( $value ): int {
	return abs( (int) $value );
}

function sanitize_key( $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_strip_all_tags( $text ): string {
	return trim( strip_tags( (string) $text ) );
}

function wp_list_pluck( array $list, $field ): array {
	$values = [];
	foreach ( $list as $key => $row ) {
		$values[ $key ] = is_array( $row ) ? ( $row[ $field ] ?? null ) : null;
	}
	return $values;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function current_time( $type, $gmt = 0 ) {
	unset( $type, $gmt );
	return gmdate( 'Y-m-d H:i:s' );
}

function rest_ensure_response( $data ) {
	return $data;
}

function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

/** Records every action, so a read-only path can be shown to fire none. */
function do_action( $hook, ...$args ) {
	$GLOBALS['preview_test_actions'][] = [ $hook, $args ];
	return null;
}

final class IARF_LMS_Access_Policy {
	public static function learner_view_refusal( $course_id, $user_id ) {
		unset( $course_id, $user_id );
		return null;
	}
}

final class IARF_LMS_Learning_Audit_Service {
	/** @var list<array<int,mixed>> */
	public static array $events = [];

	public static function record( ...$args ) {
		self::$events[] = $args;
	}
}

/**
 * The database the real repositories read and write. Each call is logged with its statement. The statements matched
 * here are the ones the preview and the attempt path issue; the rest answer as an empty table.
 */
final class Preview_Test_Wpdb {
	public string $prefix = 'wp_';
	/** @var list<array{0: string, 1: string}> */
	public array $calls = [];
	/** @var array<int,array<string,mixed>> */
	public array $assessments = [];
	/** @var list<array<string,mixed>> */
	public array $items = [];
	/** @var list<array<string,mixed>> */
	public array $options = [];
	/** @var array<int,array<string,mixed>> */
	public array $placements = [];
	/** @var list<array<string,mixed>> */
	public array $syllabus = [];

	public function prepare( $query, ...$args ) {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', static function ( array $match ) use ( &$index, $args ) {
			$value = $args[ $index++ ] ?? '';
			return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
		}, (string) $query );
	}

	public function get_var( $sql ) {
		$this->calls[] = [ 'get_var', (string) $sql ];
		return preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $sql, $match ) ? $match[1] : null;
	}

	public function get_row( $sql, $output = ARRAY_A ) {
		unset( $output );
		$sql = (string) $sql;
		$this->calls[] = [ 'get_row', $sql ];
		if ( preg_match( '/iarf_lms_assessments WHERE id=(\d+) AND course_id=(\d+)/', $sql, $match ) ) {
			$row = $this->assessments[ (int) $match[1] ] ?? null;
			return $row && (int) $row['course_id'] === (int) $match[2] ? $row : null;
		}
		return null;
	}

	public function get_results( $sql, $output = ARRAY_A ) {
		unset( $output );
		$sql = (string) $sql;
		$this->calls[] = [ 'get_results', $sql ];
		if ( preg_match( '/iarf_lms_assessment_items WHERE assessment_id=(\d+)/', $sql, $match ) ) {
			return array_values( array_filter( $this->items, static fn( array $row ) => (int) $row['assessment_id'] === (int) $match[1] ) );
		}
		if ( preg_match( '/iarf_lms_assessment_item_options WHERE item_id IN \(([\d,]+)\)/', $sql, $match ) ) {
			$ids = array_map( 'intval', explode( ',', $match[1] ) );
			return array_values( array_filter( $this->options, static fn( array $row ) => in_array( (int) $row['item_id'], $ids, true ) ) );
		}
		if ( str_contains( $sql, 'iarf_lms_assessment_placements p' ) ) {
			preg_match( '/p\.course_id=(\d+)/', $sql, $course );
			$without_retired = str_contains( $sql, "p.status <> 'retired'" );
			$rows = array_values( array_filter( $this->placements, static fn( array $row ) => (int) $row['course_id'] === (int) $course[1] && ( ! $without_retired || 'retired' !== $row['status'] ) ) );
			usort( $rows, static fn( array $a, array $b ) => [ $a['sort_order'], $a['id'] ] <=> [ $b['sort_order'], $b['id'] ] );
			return $rows;
		}
		if ( preg_match( '/iarf_lms_syllabus WHERE course_id=(\d+) AND id IN \(([\d,]+)\)/', $sql, $match ) ) {
			$ids = array_map( 'intval', explode( ',', $match[2] ) );
			return array_values( array_filter( $this->syllabus, static fn( array $row ) => (int) $row['course_id'] === (int) $match[1] && in_array( (int) $row['id'], $ids, true ) ) );
		}
		return [];
	}

	public function get_col( $sql ) {
		$this->calls[] = [ 'get_col', (string) $sql ];
		return [];
	}

	public function query( $sql ) {
		$this->calls[] = [ 'query', (string) $sql ];
		return 1;
	}

	public function insert( $table, $row, $format = null ) {
		unset( $row, $format );
		$this->calls[] = [ 'insert', (string) $table ];
		return 1;
	}

	public function update( $table, $row, $where, $format = null, $where_format = null ) {
		unset( $row, $where, $format, $where_format );
		$this->calls[] = [ 'update', (string) $table ];
		return 1;
	}

	public function delete( $table, $where, $format = null ) {
		unset( $where, $format );
		$this->calls[] = [ 'delete', (string) $table ];
		return 1;
	}
}

/**
 * Attempts and their responses, with the reads and writes the attempt service makes. Rows come back as the repository
 * returns them: numbers as numbers, `passed` as a flag or null, responses decoded.
 */
final class Preview_Test_Attempts {
	/** @var array<int,array<string,mixed>> */
	public array $rows = [];
	/** @var array<int,array<string,mixed>> */
	public array $response_rows = [];
	private int $next_response_id = 1;

	public function get( $course_id, $attempt_id, $for_update = false ) {
		unset( $for_update );
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		if ( ! $row || (int) $row['course_id'] !== (int) $course_id ) return null;
		return array_merge( $row, [
			'passed' => null === $row['passed'] ? null : (bool) $row['passed'],
			'points_earned' => (float) $row['points_earned'],
			'points_possible' => (float) $row['points_possible'],
			'attempt_revision' => (int) $row['attempt_revision'],
		] );
	}

	public function responses( $attempt_id ) {
		$rows = array_values( array_filter( $this->response_rows, static fn( array $row ) => (int) $row['attempt_id'] === (int) $attempt_id ) );
		return array_map( static fn( array $row ) => array_merge( $row, [
			'auto_points' => (float) $row['auto_points'],
			'manual_points' => (float) $row['manual_points'],
			'graded_by' => (int) $row['graded_by'],
		] ), $rows );
	}

	public function rubric_scores( $attempt_id ) {
		unset( $attempt_id );
		return [];
	}

	public function ensure_response( $attempt_id, $item_uuid, array $empty = [ 'artifact_ids' => [] ] ) {
		foreach ( $this->response_rows as $row ) {
			if ( (int) $row['attempt_id'] === (int) $attempt_id && $row['item_uuid'] === (string) $item_uuid ) return (int) $row['id'];
		}
		$id = $this->next_response_id++;
		$this->response_rows[ $id ] = [
			'id' => $id,
			'attempt_id' => (int) $attempt_id,
			'item_uuid' => (string) $item_uuid,
			'response' => $empty,
			'auto_points' => 0.0,
			'manual_points' => 0.0,
			'grading_status' => 'ungraded',
			'grader_feedback' => '',
			'graded_by' => 0,
			'last_saved_at' => '2026-12-28 10:00:00',
		];
		return $id;
	}

	public function save_response( $attempt_id, $item_uuid, $encoded_response, $response_hash ) {
		unset( $response_hash );
		$id = $this->ensure_response( $attempt_id, $item_uuid );
		$this->response_rows[ $id ]['response'] = json_decode( (string) $encoded_response, true );
		return true;
	}

	public function advance_revision( $attempt_id, $expected_revision ) {
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		if ( ! $row || (int) $row['attempt_revision'] !== (int) $expected_revision ) return false;
		++$this->rows[ (int) $attempt_id ]['attempt_revision'];
		return true;
	}

	public function update_response_grade( $response_id, array $grade ) {
		if ( ! isset( $this->response_rows[ (int) $response_id ] ) ) return false;
		$this->response_rows[ (int) $response_id ] = array_merge( $this->response_rows[ (int) $response_id ], $grade );
		return true;
	}

	public function update_attempt( $attempt_id, array $changes, $expected_revision = null ) {
		$row = $this->rows[ (int) $attempt_id ] ?? null;
		if ( ! $row ) return false;
		if ( null !== $expected_revision && (int) $row['attempt_revision'] !== (int) $expected_revision ) return false;
		$revision = null === $expected_revision ? (int) $row['attempt_revision'] : (int) $row['attempt_revision'] + 1;
		$this->rows[ (int) $attempt_id ] = array_merge( $row, $changes, [ 'attempt_revision' => $revision ] );
		return true;
	}
}

final class Preview_Test_Learning {
	public function enrollment( $course_id, $user_id, $for_update = false ) {
		unset( $course_id, $user_id, $for_update );
		return null;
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

final class Preview_Test_Artifacts {
	public function list_for_attempt( $attempt_id, $include_removed = false ) {
		unset( $attempt_id, $include_removed );
		return [];
	}

	public function active_ids_for_item( $attempt_id, $item_uuid ) {
		unset( $attempt_id, $item_uuid );
		return [];
	}
}

/** The request the route trait and the controller read: URL segments and body parameters. */
final class Preview_Test_Request {
	/**
	 * @param array<string,mixed> $params Body parameters.
	 * @param array<string,mixed> $url    URL segments.
	 */
	public function __construct( private array $params, private array $url = [] ) {}
	public function get_param( $key ) { return $this->params[ $key ] ?? null; }
	public function has_param( $key ) { return array_key_exists( $key, $this->params ); }
	public function get_url_params() { return $this->url; }
}

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once $plugin_inc . '/lms/assessments/class-assessment-scoring.php';
require_once $plugin_inc . '/lms/assessments/class-assessment-repository.php';
require_once $plugin_inc . '/lms/assessments/class-assessment-service.php';
require_once $plugin_inc . '/lms/assessments/class-assessment-attempt-service.php';
require_once $plugin_inc . '/lms/assessments/class-assessment-controller.php';
require_once $plugin_inc . '/class-mcp-lms-tools.php';

const PREVIEW_TEST_COURSE = 74;
const PREVIEW_TEST_LEARNER = 8;

$preview_test_assertions = 0;
$preview_check = static function ( bool $condition, string $message ) use ( &$preview_test_assertions ): void {
	++$preview_test_assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Assessment preview test failed: {$message}\n" );
		exit( 1 );
	}
};

/** A UUID of the shape the validators accept, from a number. */
function preview_test_uuid( int $number ): string {
	return sprintf( '00000000-0000-4000-8000-%012d', $number );
}

function preview_test_item_uuid( int $assessment, int $index ): string {
	return preview_test_uuid( $assessment * 1000 + $index );
}

function preview_test_option_uuid( int $assessment, int $index, int $option ): string {
	return preview_test_uuid( 1000000000 + $assessment * 100000 + $index * 100 + $option );
}

/**
 * Adds a draft assessment as the repository reads it back: its settings, its items in order, and each item's options.
 *
 * @param list<array<string,mixed>> $items
 */
function preview_test_add_assessment( Preview_Test_Wpdb $db, int $id, array $settings, array $items, int $course = PREVIEW_TEST_COURSE ): void {
	$db->assessments[ $id ] = [
		'id' => $id,
		'course_id' => $course,
		'assessment_type' => 'quiz',
		'title' => 'Quiz ' . $id,
		'instructions' => '',
		'status' => 'draft',
		'draft_revision' => 1,
		'published_revision_id' => null,
		'sort_order' => 0,
		'created_by' => 1,
		'settings' => json_encode( $settings ),
	];
	foreach ( $items as $index => $item ) {
		$item_id = $id * 1000 + $index;
		$db->items[] = [
			'id' => $item_id,
			'assessment_id' => $id,
			'item_uuid' => preview_test_item_uuid( $id, $index ),
			'item_type' => $item['type'],
			'prompt' => 'Question ' . $index,
			'guidance' => '',
			'points' => (string) $item['points'],
			'sort_order' => $index,
			'settings' => json_encode( [ 'required' => $item['required'] ?? true, 'accepted_file_types' => [], 'max_file_size_mb' => 20, 'max_files' => 5 ] ),
		];
		foreach ( $item['options'] ?? [] as $option_index => $option ) {
			$db->options[] = [
				'id' => $item_id * 100 + $option_index,
				'item_id' => $item_id,
				'option_uuid' => preview_test_option_uuid( $id, $index, $option_index ),
				'option_text' => $option[0],
				'is_correct' => $option[1] ? 1 : 0,
				'sort_order' => $option_index,
				'score_value' => 0,
			];
		}
	}
}

/** Adds a placement of an assessment. `$fields` overrides the defaults of a course-scope, active placement. */
function preview_test_add_placement( Preview_Test_Wpdb $db, int $id, int $assessment, string $status = 'active', array $fields = [] ): void {
	$db->placements[ $id ] = array_merge( [
		'id' => $id,
		'course_id' => PREVIEW_TEST_COURSE,
		'assessment_id' => $assessment,
		'assessment_revision_id' => 0,
		'scope_type' => 'course',
		'scope_id' => 0,
		'required' => 1,
		'sort_order' => $id,
		'config_revision' => 1,
		'attempt_policy_override' => '{}',
		'available_at' => null,
		'due_at' => null,
		'status' => $status,
		'title' => 'Quiz',
		'assessment_type' => 'quiz',
		'attempt_count' => 0,
	], $fields );
}

function preview_test_fixtures( Preview_Test_Wpdb $db ): void {
	$db->syllabus[] = [ 'id' => 5, 'course_id' => PREVIEW_TEST_COURSE, 'parent_id' => 0, 'title' => 'Unit 1', 'start_date' => null ];

	// Graded, with every answer type, a rubric on the short answer, and two live placements.
	preview_test_add_assessment( $db, 20, [
		'evaluation_mode' => 'graded',
		'attempt_policy' => [ 'max_attempts' => 2, 'passing_percent' => 70, 'time_limit_minutes' => 0 ],
		'rubric' => [ [
			'criterion_uuid' => preview_test_uuid( 700000000001 ),
			'item_uuid' => preview_test_item_uuid( 20, 3 ),
			'label' => 'Argument',
			'description' => '',
			'points' => 5,
			'levels' => [
				[ 'level_uuid' => preview_test_uuid( 800000000001 ), 'label' => 'None', 'description' => '', 'points' => 0 ],
				[ 'level_uuid' => preview_test_uuid( 800000000002 ), 'label' => 'Full', 'description' => '', 'points' => 5 ],
			],
		] ],
	], [
		[ 'type' => 'single_choice', 'points' => 5, 'options' => [ [ 'Paris', true ], [ 'Lyon', false ], [ 'Nice', false ] ] ],
		[ 'type' => 'multiple_response', 'points' => 5, 'options' => [ [ 'Red', true ], [ 'Blue', true ], [ 'Green', false ] ] ],
		[ 'type' => 'true_false', 'points' => 5, 'options' => [ [ 'True', true ], [ 'False', false ] ] ],
		[ 'type' => 'short_answer', 'points' => 5 ],
		[ 'type' => 'long_answer', 'points' => 5, 'required' => false ],
		[ 'type' => 'file_submission', 'points' => 5, 'required' => false ],
	] );
	preview_test_add_placement( $db, 3, 20, 'active', [ 'attempt_policy_override' => '{"max_attempts":3,"time_limit_minutes":20}' ] );
	preview_test_add_placement( $db, 6, 20, 'retired', [ 'attempt_policy_override' => '{"max_attempts":1}' ] );
	preview_test_add_placement( $db, 9, 20, 'active', [
		'scope_type' => 'unit',
		'scope_id' => 5,
		'available_at' => '2026-12-20 09:30:00',
		'due_at' => '2027-01-10 18:00:00',
		'attempt_policy_override' => '{"max_attempts":1}',
	] );

	// Graded in pass/fail, with a pass mark of 75: four items of five points, one of them optional.
	preview_test_add_assessment( $db, 21, [
		'evaluation_mode' => 'pass_fail',
		'attempt_policy' => [ 'max_attempts' => 1, 'passing_percent' => 75 ],
	], [
		[ 'type' => 'single_choice', 'points' => 5, 'options' => [ [ 'A', true ], [ 'B', false ] ] ],
		[ 'type' => 'multiple_response', 'points' => 5, 'options' => [ [ 'X', true ], [ 'Y', true ], [ 'Z', false ] ] ],
		[ 'type' => 'true_false', 'points' => 5, 'options' => [ [ 'T', true ], [ 'F', false ] ] ],
		[ 'type' => 'single_choice', 'points' => 5, 'required' => false, 'options' => [ [ 'A', true ], [ 'B', false ] ] ],
	] );
	preview_test_add_placement( $db, 4, 21, 'active' );
	preview_test_add_placement( $db, 5, 21, 'retired' );

	// An assessment of another course, with a placement of its own.
	preview_test_add_assessment( $db, 30, [ 'evaluation_mode' => 'graded' ], [ [ 'type' => 'short_answer', 'points' => 1 ] ], 99 );
	preview_test_add_placement( $db, 7, 30, 'active', [ 'course_id' => 99 ] );

	// The largest assessment the rules allow: 200 written items, and one long answer.
	$two_hundred = [];
	for ( $index = 0; $index < 200; $index++ ) {
		$two_hundred[] = [ 'type' => 'short_answer', 'points' => 1, 'required' => false ];
	}
	preview_test_add_assessment( $db, 50, [ 'evaluation_mode' => 'graded' ], $two_hundred );
	preview_test_add_assessment( $db, 51, [ 'evaluation_mode' => 'graded' ], [ [ 'type' => 'long_answer', 'points' => 1, 'required' => false ] ] );
}

/** The placement row as the repository lists it. */
function preview_test_placement( IARF_LMS_Assessment_Repository $repository, int $placement_id ): array {
	foreach ( $repository->list_placements( PREVIEW_TEST_COURSE, true ) as $row ) {
		if ( (int) $row['id'] === $placement_id ) return $row;
	}
	throw new RuntimeException( "Placement {$placement_id} is missing from the fixture." );
}

/** Every key anywhere in a value, depth first. */
function preview_test_keys( $value ): array {
	$keys = [];
	if ( ! is_array( $value ) ) return $keys;
	foreach ( $value as $key => $nested ) {
		$keys[] = (string) $key;
		$keys = array_merge( $keys, preview_test_keys( $nested ) );
	}
	return $keys;
}

/**
 * Starts an attempt the way start() lays it out (the snapshot built from the assessment and the placement, with the
 * merged policy), answers it through save_response() and submits it through submit(). Returns the stored attempt as
 * the repository reads it back, or the error the service gave.
 *
 * @param array<string,mixed> $assessment The hydrated assessment.
 * @param array<string,mixed> $placement  The placement row.
 * @param array<string,mixed> $answers    Raw answers by item uuid, as the page sends them.
 * @return array<string,mixed>|WP_Error
 */
function preview_test_attempt( IARF_LMS_Assessment_Attempt_Service $service, Preview_Test_Attempts $attempts, int $attempt_id, array $assessment, array $placement, array $answers ) {
	$policy = IARF_LMS_Assessment_Scoring::merged_policy( (array) ( $assessment['settings']['attempt_policy'] ?? [] ), (array) ( $placement['attempt_policy_override'] ?? [] ) );
	$build = new ReflectionMethod( IARF_LMS_Assessment_Attempt_Service::class, 'build_attempt_snapshot' );
	$snapshot = $build->invoke( $service, [
		'id' => (int) $assessment['id'],
		'assessment_type' => 'quiz',
		'title' => (string) $assessment['title'],
		'instructions' => '',
		'items' => $assessment['items'],
		'settings' => $assessment['settings'],
	], $placement, $policy, 'seed-' . $attempt_id );
	$attempts->rows[ $attempt_id ] = [
		'id' => $attempt_id,
		'course_id' => PREVIEW_TEST_COURSE,
		'assessment_placement_id' => (int) $placement['id'],
		'user_id' => PREVIEW_TEST_LEARNER,
		'attempt_number' => 1,
		'attempt_revision' => 1,
		'status' => 'in_progress',
		'started_at' => '2026-12-28 10:00:00',
		'submitted_at' => null,
		'graded_at' => null,
		'returned_at' => null,
		'server_deadline_at' => null,
		'learner_note' => null,
		'points_earned' => 0.0,
		'points_possible' => (float) $snapshot['points_possible'],
		'passed' => null,
		'attempt_snapshot' => $snapshot,
	];
	foreach ( $answers as $uuid => $value ) {
		$revision = (int) $attempts->rows[ $attempt_id ]['attempt_revision'];
		$saved = $service->save_response( PREVIEW_TEST_COURSE, $attempt_id, (string) $uuid, [ 'response' => $value, 'expected_attempt_revision' => $revision ], PREVIEW_TEST_LEARNER );
		if ( is_wp_error( $saved ) ) return $saved;
	}
	$submitted = $service->submit( PREVIEW_TEST_COURSE, $attempt_id, [ 'expected_attempt_revision' => (int) $attempts->rows[ $attempt_id ]['attempt_revision'] ], PREVIEW_TEST_LEARNER );
	if ( is_wp_error( $submitted ) ) return $submitted;
	return (array) $attempts->get( PREVIEW_TEST_COURSE, $attempt_id );
}

$db = new Preview_Test_Wpdb();
$GLOBALS['wpdb'] = $db;
preview_test_fixtures( $db );
$repository = new IARF_LMS_Assessment_Repository();
$assessment_service = new IARF_LMS_Assessment_Service( $repository );
$attempts = new Preview_Test_Attempts();
$attempt_service = new IARF_LMS_Assessment_Attempt_Service( $attempts, $repository, new Preview_Test_Learning(), new Preview_Test_Artifacts() );

$graded_answers = [
	preview_test_item_uuid( 20, 0 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 20, 0, 0 ) ],
	preview_test_item_uuid( 20, 1 ) => [ 'selected_option_uuids' => [ preview_test_option_uuid( 20, 1, 0 ), preview_test_option_uuid( 20, 1, 1 ) ] ],
	preview_test_item_uuid( 20, 2 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 20, 2, 1 ) ],
	preview_test_item_uuid( 20, 3 ) => [ 'text' => 'Short answer.' ],
];

// 1. A preview reads and writes nothing, with and without answers, and fires no action.
$db->calls = [];
IARF_LMS_Learning_Audit_Service::$events = [];
$GLOBALS['preview_test_actions'] = [];
$plain = $assessment_service->preview( PREVIEW_TEST_COURSE, 20 );
$preview_check( ! is_wp_error( $plain ), 'a plain preview returned an error' );
$preview_check( [] === $plain['issues'], 'the graded fixture is not valid, so the parity checks would prove nothing' );
$preview_check( count( $db->calls ) > 0, 'the preview read nothing, so the read-only check proves nothing' );
foreach ( $db->calls as [ $method, $sql ] ) {
	$preview_check( in_array( $method, [ 'get_var', 'get_row', 'get_results', 'get_col' ], true ), "a preview called {$method}" );
	$preview_check( 1 === preg_match( '/^\s*(SELECT|SHOW)\b/i', (string) $sql ), "a preview ran a statement that is not a read: {$sql}" );
}
$preview_check( [] === IARF_LMS_Learning_Audit_Service::$events, 'a preview wrote an audit entry' );
$preview_check( [] === $GLOBALS['preview_test_actions'], 'a preview fired an action' );

$db->calls = [];
$checked = $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 3, $graded_answers );
$preview_check( ! is_wp_error( $checked ), 'a checked preview returned an error' );
foreach ( $db->calls as [ $method, $sql ] ) {
	$preview_check( 1 === preg_match( '/^\s*(SELECT|SHOW)\b/i', (string) $sql ), "a checked preview ran a statement that is not a read: {$sql}" );
}
$preview_check( [] === IARF_LMS_Learning_Audit_Service::$events && [] === $GLOBALS['preview_test_actions'], 'a checked preview wrote or fired something' );
$preview_check( [] === $attempts->rows && [] === $attempts->response_rows, 'a preview stored an attempt or an answer' );

// 2. Nothing the learner must not see reaches the answer before answers are sent.
$preview_check( null === $plain['result'], 'a preview without responses returned a result' );
$preview_check( ! in_array( 'is_correct', preview_test_keys( $plain ), true ), 'the answer carries is_correct' );
$preview_check( ! str_contains( (string) wp_json_encode( $plain ), 'is_correct' ), 'the answer text carries is_correct' );
foreach ( $plain['assessment']['items'] as $item ) {
	foreach ( $item['options'] as $option ) {
		$preview_check( [ 'option_uuid', 'option_text' ] === array_keys( $option ), 'an option carries more than its identifier and text' );
	}
}
$empty_check = $assessment_service->preview( PREVIEW_TEST_COURSE, 21, 4, [] );
$preview_check( ! is_wp_error( $empty_check ), 'a preview with empty responses returned an error' );
$preview_check( 4 === count( $empty_check['result']['items'] ), 'empty responses did not check every question' );
foreach ( $empty_check['result']['items'] as $row ) {
	$preview_check( [ 'item_uuid', 'outcome', 'points', 'points_possible' ] === array_keys( $row ), 'a question result says more than its outcome and points' );
	$preview_check( in_array( $row['outcome'], [ 'right', 'wrong', 'unanswered', 'person' ], true ), 'an outcome is not one of the four' );
}
$preview_check( ! in_array( 'is_correct', preview_test_keys( $checked ), true ), 'a checked answer carries is_correct' );

// 3. Limits: the placement the preview names, the one live placement it takes by default, and none when there are two.
$preview_check( null === $plain['placement'] && [ 3, 9 ] === array_map( static fn( $row ) => $row['id'], $plain['placements'] ), 'two live placements were not listed and left unchosen' );
$preview_check( null === $plain['placements'][0]['scope'] && [ 'title' => 'Unit 1' ] === $plain['placements'][1]['scope'], 'the unit title of a placement was not read' );
$unit = $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 9 );
$preview_check( ! is_wp_error( $unit ) && [] === $unit['issues'], 'the unit placement preview was refused or invalid' );
$preview_check( 9 === $unit['placement']['id'] && '2026-12-20T09:30:00Z' === $unit['placement']['available_at'] && '2027-01-10T18:00:00Z' === $unit['placement']['due_at'], 'the dates of a placement were not given in UTC' );
$preview_check( 1 === $unit['policy']['max_attempts'] && 70.0 === $unit['policy']['passing_percent'], 'the placement override or the assessment policy was not applied' );
$course_wide = $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 3 );
$preview_check( 3 === $course_wide['policy']['max_attempts'] && 20 === $course_wide['policy']['time_limit_minutes'], 'a placement did not take its own limits over the assessment' );
$single = $assessment_service->preview( PREVIEW_TEST_COURSE, 21 );
$preview_check( [] === $single['issues'], 'the pass/fail fixture is not valid' );
$preview_check( 4 === $single['placement']['id'] && [ 4 ] === array_map( static fn( $row ) => $row['id'], $single['placements'] ), 'the only live placement was not taken, or a retired one was listed' );
$preview_check( 75.0 === $single['policy']['passing_percent'], 'the pass mark of the assessment was not in the policy' );

// 4. Refusals: nothing learned from them, and the same code for what does not exist.
$refusals = [
	'another course' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 30 ), 'assessment_not_found' ],
	'another assessment\'s placement' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 4 ), 'assessment_placement_not_found' ],
	'a retired placement' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 21, 5 ), 'assessment_placement_not_found' ],
	'a retired placement of its own assessment' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 6 ), 'assessment_placement_not_found' ],
	'a placement of another course' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 7 ), 'assessment_placement_not_found' ],
	'an unknown item' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 0, [ 'not-an-item' => [ 'text' => 'x' ] ] ), 'assessment_item_not_found' ],
	'an option of another question' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 0, [ preview_test_item_uuid( 20, 0 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 20, 2, 0 ) ] ] ), 'invalid_assessment_response' ],
	'an attached file' => [ $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 0, [ preview_test_item_uuid( 20, 5 ) => [ 'artifact_ids' => [ 7 ] ] ] ), 'assessment_artifact_mismatch' ],
];
foreach ( $refusals as $label => [ $result, $code ] ) {
	$preview_check( is_wp_error( $result ), "{$label} was not refused" );
	$preview_check( $code === $result->get_error_code(), "{$label} was refused with {$result->get_error_code()}, not {$code}" );
	$preview_check( [ 'status' => $result->get_error_data()['status'] ?? null ] === $result->get_error_data(), "{$label} told the caller more than the status" );
}

// 5. Parity with real attempts: the same answers give the same points, total and pass, for each question type.
$graded_assessment = $repository->get_assessment( PREVIEW_TEST_COURSE, 20 );
$graded_attempt = preview_test_attempt( $attempt_service, $attempts, 1, $graded_assessment, preview_test_placement( $repository, 3 ), $graded_answers );
$preview_check( is_array( $graded_attempt ), 'the graded attempt was refused: ' . ( is_wp_error( $graded_attempt ) ? $graded_attempt->get_error_code() : '' ) );
$graded_preview = $assessment_service->preview( PREVIEW_TEST_COURSE, 20, 3, $graded_answers );
$preview_check( 10.0 === $graded_preview['result']['points_earned'] && 10.0 === $graded_attempt['points_earned'], 'the graded total differs from the attempt' );
$preview_check( 30.0 === $graded_preview['result']['points_possible'] && 30.0 === $graded_attempt['points_possible'], 'the possible total differs from the attempt' );
$preview_check( null === $graded_preview['result']['passed'] && null === $graded_attempt['passed'] && 'needs_grading' === $graded_attempt['status'], 'a written answer did not leave the pass to a person, in both' );
$preview_check( true === $graded_preview['result']['graded_by_person'], 'a written answer was not reported as graded by a person' );
$outcomes = array_map( static fn( $row ) => $row['outcome'], $graded_preview['result']['items'] );
$preview_check( [ 'right', 'right', 'wrong', 'person', 'person', 'person' ] === $outcomes, 'the question outcomes are not right, right, wrong, then written and file answers as persons' );
$attempt_points = [];
foreach ( $attempts->responses( 1 ) as $row ) {
	$attempt_points[ (string) $row['item_uuid'] ] = $row['auto_points'];
}
$preview_check( 4 === count( $attempt_points ), 'the attempt did not hold the four answers it was given' );
foreach ( $graded_preview['result']['items'] as $row ) {
	if ( isset( $attempt_points[ $row['item_uuid'] ] ) ) {
		$preview_check( $attempt_points[ $row['item_uuid'] ] === (float) $row['points'], 'a question scored differently in the preview from the attempt' );
	}
}
$learner_view = $attempt_service->get( PREVIEW_TEST_COURSE, 1, PREVIEW_TEST_LEARNER );
$preview_check( $graded_preview['assessment']['rubric'] === $learner_view['assessment']['rubric'] && 1 === count( $graded_preview['assessment']['rubric'] ), 'the rubric a preview shows is not the one a learner gets' );

// Pass/fail: the pass mark met exactly, then a total below it with an optional question left out.
$pass_fail_assessment = $repository->get_assessment( PREVIEW_TEST_COURSE, 21 );
$exact_answers = [
	preview_test_item_uuid( 21, 0 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 21, 0, 0 ) ],
	preview_test_item_uuid( 21, 1 ) => [ 'selected_option_uuids' => [ preview_test_option_uuid( 21, 1, 0 ), preview_test_option_uuid( 21, 1, 1 ) ] ],
	preview_test_item_uuid( 21, 2 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 21, 2, 0 ) ],
	preview_test_item_uuid( 21, 3 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 21, 3, 1 ) ],
];
$exact_attempt = preview_test_attempt( $attempt_service, $attempts, 2, $pass_fail_assessment, preview_test_placement( $repository, 4 ), $exact_answers );
$preview_check( is_array( $exact_attempt ), 'the exact-pass attempt was refused' );
$exact_preview = $assessment_service->preview( PREVIEW_TEST_COURSE, 21, 4, $exact_answers );
$preview_check( 'auto_graded' === $exact_attempt['status'], 'the exact-pass attempt did not auto-grade' );
$preview_check( 15.0 === $exact_preview['result']['points_earned'] && 15.0 === $exact_attempt['points_earned'], 'the exact-pass total differs' );
$preview_check( true === $exact_preview['result']['passed'] && true === $exact_attempt['passed'], 'a total exactly at the pass mark did not pass in both' );
$preview_check( [] === $exact_preview['assessment']['rubric'], 'a pass/fail assessment showed a rubric' );

$below_answers = [
	preview_test_item_uuid( 21, 0 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 21, 0, 0 ) ],
	preview_test_item_uuid( 21, 1 ) => [ 'selected_option_uuids' => [ preview_test_option_uuid( 21, 1, 0 ) ] ],
	preview_test_item_uuid( 21, 2 ) => [ 'selected_option_uuid' => preview_test_option_uuid( 21, 2, 0 ) ],
];
$below_attempt = preview_test_attempt( $attempt_service, $attempts, 3, $pass_fail_assessment, preview_test_placement( $repository, 4 ), $below_answers );
$preview_check( is_array( $below_attempt ), 'the below-pass attempt was refused' );
$below_preview = $assessment_service->preview( PREVIEW_TEST_COURSE, 21, 4, $below_answers );
$preview_check( 10.0 === $below_preview['result']['points_earned'] && 10.0 === $below_attempt['points_earned'], 'the below-pass total differs' );
$preview_check( false === $below_preview['result']['passed'] && false === $below_attempt['passed'], 'a total below the pass mark passed' );
$preview_check( 'unanswered' === $below_preview['result']['items'][3]['outcome'] && 0.0 === $below_preview['result']['items'][3]['points'], 'an optional question left out was not unanswered' );
$preview_check( $below_attempt['points_earned'] === $below_preview['result']['points_earned'], 'an unanswered question scored differently in the attempt' );

// 6. Bounded input: a long answer is refused at the same limit, and 200 answers are checked without their text coming back.
$too_long = $assessment_service->preview( PREVIEW_TEST_COURSE, 50, 0, [ preview_test_item_uuid( 50, 0 ) => [ 'text' => str_repeat( 'a', 5001 ) ] ] );
$preview_check( is_wp_error( $too_long ) && 'assessment_response_too_long' === $too_long->get_error_code(), 'a short answer over 5,000 characters was accepted' );
$too_long_attempt = preview_test_attempt( $attempt_service, $attempts, 4, $repository->get_assessment( PREVIEW_TEST_COURSE, 51 ), preview_test_placement( $repository, 3 ), [ preview_test_item_uuid( 51, 0 ) => [ 'text' => str_repeat( 'b', 100001 ) ] ] );
$preview_check( is_wp_error( $too_long_attempt ) && 'assessment_response_too_long' === $too_long_attempt->get_error_code(), 'a real attempt did not refuse the same long answer' );
$just_fits = $assessment_service->preview( PREVIEW_TEST_COURSE, 51, 0, [ preview_test_item_uuid( 51, 0 ) => [ 'text' => str_repeat( 'b', 100000 ) ] ] );
$preview_check( ! is_wp_error( $just_fits ) && 1.0 === $just_fits['result']['points_possible'], 'a long answer at the limit was refused' );
$many = [];
for ( $index = 0; $index < 200; $index++ ) {
	$many[ preview_test_item_uuid( 50, $index ) ] = [ 'text' => str_repeat( 'a', 5000 ) ];
}
$full = $assessment_service->preview( PREVIEW_TEST_COURSE, 50, 0, $many );
$preview_check( ! is_wp_error( $full ) && 200 === count( $full['result']['items'] ) && 200.0 === $full['result']['points_possible'], 'two hundred answers were not all checked' );
$preview_check( ! str_contains( (string) wp_json_encode( $full ), str_repeat( 'a', 50 ) ), 'a learner\'s text came back in the preview' );

// 7. The controller and the assistant tool pass the placement and the responses on.
$controller = new IARF_LMS_Assessment_Controller();
$url = [ 'id' => PREVIEW_TEST_COURSE, 'assessment_id' => 20 ];
$none = $controller->preview_assessment( new Preview_Test_Request( [], $url ) );
$preview_check( is_array( $none ) && null === $none['result'], 'a request without responses asked for a check' );
$empty_request = $controller->preview_assessment( new Preview_Test_Request( [ 'responses' => [] ], $url ) );
$preview_check( is_array( $empty_request ) && 6 === count( $empty_request['result']['items'] ), 'an empty responses object did not ask for a check' );
$null_request = $controller->preview_assessment( new Preview_Test_Request( [ 'responses' => null ], $url ) );
$preview_check( is_wp_error( $null_request ) && 'invalid_assessment_response' === $null_request->get_error_code(), 'null responses were read as no check' );
$chosen = $controller->preview_assessment( new Preview_Test_Request( [ 'placement_id' => 9 ], $url ) );
$preview_check( is_array( $chosen ) && 9 === $chosen['placement']['id'], 'the controller did not pass the placement on' );
$wrong_placement = $controller->preview_assessment( new Preview_Test_Request( [ 'placement_id' => 4 ], $url ) );
$preview_check( is_wp_error( $wrong_placement ) && 'assessment_placement_not_found' === $wrong_placement->get_error_code(), 'the controller accepted another assessment\'s placement' );

$operation = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_assessments', [ 'action' => 'preview', 'course_id' => PREVIEW_TEST_COURSE, 'assessment_id' => 20, 'placement_id' => 9, 'body' => [ 'responses' => $graded_answers ] ] );
$preview_check( is_array( $operation ) && 'POST' === $operation['method'], 'the assistant tool did not map the preview to a POST' );
$preview_check( '/iarf-lms/v1/courses/74/management/assessments/20/preview' === $operation['arguments']['path'], 'the assistant tool built another path' );
$preview_check( 9 === $operation['arguments']['body']['placement_id'] && $graded_answers === $operation['arguments']['body']['responses'], 'the assistant tool did not pass the placement and the responses on' );
$no_placement = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_assessments', [ 'action' => 'preview', 'course_id' => PREVIEW_TEST_COURSE, 'assessment_id' => 20 ] );
$preview_check( ! array_key_exists( 'placement_id', $no_placement['arguments']['body'] ), 'a preview without a placement sent one' );
$validate = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_assessments', [ 'action' => 'validate', 'course_id' => PREVIEW_TEST_COURSE, 'assessment_id' => 20, 'placement_id' => 9 ] );
$preview_check( [] === $validate['arguments']['body'], 'the validate action began to send a placement' );

// 8. The shared helper keeps its meaning for the grading service.
$preview_check( true === IARF_LMS_Assessment_Attempt_Service::response_is_empty( [ 'text' => '   ' ] ), 'a blank text was not empty' );
$preview_check( false === IARF_LMS_Assessment_Attempt_Service::response_is_empty( [ 'text' => 'x' ] ), 'a written text was empty' );

// The pass mark is compared without the rounding of a division: 57 of 100 points meet 57 percent.
foreach ( [ 29, 57, 58 ] as $mark ) {
	$preview_check( IARF_LMS_Assessment_Scoring::passed( (float) $mark, 100.0, (float) $mark ), "{$mark} of 100 points did not meet a pass mark of {$mark} percent" );
	$preview_check( ! IARF_LMS_Assessment_Scoring::passed( $mark - 0.5, 100.0, (float) $mark ), "half a point below {$mark} percent passed" );
}
$preview_check( ! IARF_LMS_Assessment_Scoring::passed( 2.0, 3.0, 67.0 ), 'two of three points met a pass mark of 67 percent' );
$preview_check( ! IARF_LMS_Assessment_Scoring::passed( 2.0, 3.0, 66.667 ), 'two of three points met a pass mark just above two thirds' );
$preview_check( IARF_LMS_Assessment_Scoring::passed( 2.0, 3.0, 66.666 ), 'two of three points did not meet a pass mark just below two thirds' );
$preview_check( IARF_LMS_Assessment_Scoring::passed( 0.0, 0.0, 70.0 ), 'an activity without points did not pass' );

fwrite( STDOUT, "lms_assessment_preview_test: {$preview_test_assertions} assertions passed\n" );
