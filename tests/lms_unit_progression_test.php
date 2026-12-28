<?php
/**
 * Self-paced unit progression (P10): the pure lock rule, the units_open course
 * setting and its fail-closed schema guard, download and progress-tick locks,
 * and Course Work locks with the attempt-start refusal.
 *
 *   php ../tests/lms_unit_progression_test.php     (from frontend/)
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class WP_REST_Response {
	public $data;
	public function __construct( $data = null ) { $this->data = $data; }
	public function header( $name, $value ) {}
}
function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( $value ) { return trim( (string) $value ); }
function wp_kses_post( $value ) { return (string) $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_list_pluck( $list, $field ) { return array_map( static fn( $row ) => is_object( $row ) ? $row->{$field} : $row[ $field ], (array) $list ); }
function get_user_meta( $user_id, $key, $single = false ) { return ''; }
function user_can( $user_id, $capability ) { return 1 === (int) $user_id && 'manage_options' === $capability; }
function get_current_user_id() { return (int) ( $GLOBALS['prog_user'] ?? 9 ); }
function is_user_logged_in() { return (int) ( $GLOBALS['prog_user'] ?? 9 ) > 0; }
function do_action( $hook, ...$args ) {}
function __( $text, $domain = 'default' ) { return $text; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function has_filter( $hook ) { return false; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function get_option( $name, $default = false ) { return $GLOBALS['prog_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['prog_options'][ $name ] = $value; return true; }
function get_the_title( $id ) { return ''; }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
$GLOBALS['prog_options'] = array();
$GLOBALS['prog_user'] = 9;

class IARF_LMS_Publication_Service {
	public static $snapshots = array();
	public function get_published_snapshot( $course_id ) { return self::$snapshots[ (int) $course_id ] ?? null; }
}
/** The item belongs to the course when its draft holds it. */
class IARF_LMS_Learning_Repository {
	public function course_has_item( $course_id, $syllabus_id ) {
		foreach ( $GLOBALS['wpdb']->syllabus as $row ) if ( (int) $row['id'] === (int) $syllabus_id && (int) $row['course_id'] === (int) $course_id ) return true;
		return false;
	}
}
class IARF_LMS_Learning_Feature_Gate {
	public static function enabled( $feature, $course_id = 0 ) { return true; }
}
class IARF_LMS_Localization_Service {
	public static function normalize_language( $code ) { return strtolower( str_replace( '_', '-', trim( (string) $code ) ) ); }
	public function language_exists( $code ) { return true; }
	public function get_media_tracks( $course_id, $working = false ) { return array(); }
}

final class Prog_Test_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $courses = array();
	public $syllabus = array();
	public $settings = array();
	public $enrollments = array();
	public $units_open_column = false;
	public $available_column = false;
	public $tx_open = false;
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
		$index = 0;
		return (string) preg_replace_callback( '/%([sdi])/', static function ( $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? '';
			return 'd' === $match[1] ? (string) (int) $value : ( 'i' === $match[1] ? (string) $value : "'" . addslashes( (string) $value ) . "'" );
		}, (string) $query );
	}
	private function enrollment_for( $sql ) {
		if ( ! preg_match( '/course_id = (\d+).*user_id = (\d+)/s', $sql, $a ) && ! preg_match( '/user_id = (\d+).*course_id = (\d+)/s', $sql, $b ) ) return null;
		if ( isset( $a ) && $a ) return $this->enrollments[ $a[1] . ':' . $a[2] ] ?? null;
		return $this->enrollments[ $b[2] . ':' . $b[1] ] ?? null;
	}
	public function get_var( $sql ) {
		$this->last_error = '';
		if ( str_contains( $sql, 'SHOW COLUMNS' ) ) {
			if ( str_contains( $sql, 'iarf_lms_courses' ) && $this->units_open_column ) return 'units_open';
			if ( str_contains( $sql, 'iarf_lms_unit_settings' ) && $this->available_column ) return 'available_at';
			return null;
		}
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) {
			preg_match( "/'([^']+)'/", $sql, $m );
			return $m[1] ?? null;
		}
		if ( str_contains( $sql, 'SELECT status FROM' ) && str_contains( $sql, 'iarf_lms_enrollment' ) ) {
			$row = $this->enrollment_for( $sql );
			return $row['status'] ?? '';
		}
		if ( str_contains( $sql, 'SELECT progress FROM' ) && str_contains( $sql, 'iarf_lms_enrollment' ) ) {
			$row = $this->enrollment_for( $sql );
			return $row['progress'] ?? null;
		}
		if ( str_contains( $sql, 'SELECT id FROM' ) && str_contains( $sql, 'iarf_lms_syllabus' ) ) {
			preg_match( '/id = (\d+).*course_id = (\d+)/s', $sql, $m );
			foreach ( $this->syllabus as $row ) {
				if ( (int) $row['id'] === (int) ( $m[1] ?? 0 ) && (int) $row['course_id'] === (int) ( $m[2] ?? 0 ) ) return (string) $row['id'];
			}
			return null;
		}
		if ( str_contains( $sql, 'COUNT(*)' ) ) return '0';
		return null;
	}
	public function get_row( $sql, $output = OBJECT ) {
		$this->last_error = '';
		if ( str_contains( $sql, 'iarf_lms_enrollment' ) ) {
			$row = $this->enrollment_for( $sql );
			if ( ! $row ) return null;
			return ARRAY_A === $output ? $row : (object) $row;
		}
		if ( str_contains( $sql, 'iarf_lms_courses' ) ) {
			preg_match( '/id\s*=\s*(\d+)/', $sql, $m );
			$row = $this->courses[ (int) ( $m[1] ?? 0 ) ] ?? null;
			if ( ! $row ) return null;
			return ARRAY_A === $output ? $row : (object) $row;
		}
		return null;
	}
	public function get_results( $sql, $output = OBJECT ) {
		$this->last_error = '';
		if ( str_contains( $sql, 'iarf_lms_unit_settings' ) ) {
			preg_match( '/course_id = (\d+)/', $sql, $m );
			$rows = array();
			foreach ( $this->settings as $row ) if ( (int) $row['course_id'] === (int) ( $m[1] ?? 0 ) && null !== ( $row['available_at'] ?? null ) ) $rows[] = $row;
			return $rows;
		}
		if ( str_contains( $sql, 'iarf_lms_syllabus' ) ) {
			preg_match( '/course_id = (\d+)/', $sql, $m );
			$rows = array();
			foreach ( $this->syllabus as $row ) if ( (int) $row['course_id'] === (int) ( $m[1] ?? 0 ) ) $rows[] = $row;
			usort( $rows, static fn( $l, $r ) => [ (int) $l['parent_id'], (int) $l['sort_order'], (int) $l['id'] ] <=> [ (int) $r['parent_id'], (int) $r['sort_order'], (int) $r['id'] ] );
			return ARRAY_A === $output ? $rows : array_map( static fn( $row ) => (object) $row, $rows );
		}
		return array();
	}
	public function get_col( $sql ) { $this->last_error = ''; return array(); }
	public function query( $sql ) {
		$this->last_error = '';
		if ( 'START TRANSACTION' === $sql ) { $this->tx_open = true; return true; }
		if ( 'COMMIT' === $sql || 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) { $this->tx_open = false; return true; }
		if ( 'ROLLBACK' === $sql || 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) { $this->tx_open = false; return true; }
		return 0;
	}
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->last_error = '';
		if ( str_ends_with( (string) $table, 'iarf_lms_enrollment' ) && isset( $data['progress'] ) ) {
			foreach ( $this->enrollments as $key => $row ) {
				if ( (int) $row['id'] === (int) ( $where['id'] ?? 0 ) ) $this->enrollments[ $key ]['progress'] = $data['progress'];
			}
			return 1;
		}
		return 0;
	}
	public function insert( $table, $data, $format = null ) { $this->last_error = ''; return 1; }
	public function delete( $table, $where, $format = null ) { $this->last_error = ''; return 0; }
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
$db = new Prog_Test_DB();
$GLOBALS['wpdb'] = $db;
require_once $root . '/services/class-access-policy.php';
require_once $root . '/services/class-unit-progression.php';
require_once $root . '/services/class-course-draft-write-service.php';
require_once $root . '/services/class-enrollment-service.php';
require_once $root . '/services/class-course-service.php';
require_once $root . '/assessments/class-assessment-attempt-service.php';

$checks = 0;
function prog_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
	++$checks;
}
function prog_error( $result, string $code, int $status ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null );
}

// --- The pure lock rule ----------------------------------------------------------------
$now = strtotime( '2027-01-01T00:00:00Z' );
$units = array(
	array( 'id' => 10, 'slot_ids' => array( 11 ), 'available_at' => null ),
	array( 'id' => 20, 'slot_ids' => array(), 'available_at' => null ),
	array( 'id' => 30, 'slot_ids' => array(), 'available_at' => null ),
);
$all = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'all', $units, array(), false, $now );
prog_check( array( 10 => null, 20 => null, 30 => null ) === $all['locks'] && array( 'units_open' => 'all', 'next_unit_id' => 10, 'completed_units' => 0, 'total_units' => 3 ) === $all['progression'], 'all mode differs' );
$order_none = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'in_order', $units, array(), false, $now );
prog_check( null === $order_none['locks'][10] && array( 'reason' => 'order', 'after_unit_id' => 10 ) === $order_none['locks'][20] && array( 'reason' => 'order', 'after_unit_id' => 10 ) === $order_none['locks'][30] && 10 === $order_none['progression']['next_unit_id'], 'in-order with no ticks does not open only the first unit' );
$order_slot = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'in_order', $units, array( 11 ), false, $now );
prog_check( null === $order_slot['locks'][20] && array( 'reason' => 'order', 'after_unit_id' => 20 ) === $order_slot['locks'][30] && 1 === $order_slot['progression']['completed_units'] && 20 === $order_slot['progression']['next_unit_id'], 'a ticked slot did not complete its unit in order' );
$order_gap = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'in_order', $units, array( 20 ), false, $now );
prog_check( null === $order_gap['locks'][20] && array( 'reason' => 'order', 'after_unit_id' => 10 ) === $order_gap['locks'][30], 'a finished unit locked again behind an unfinished earlier unit' );
$order_done = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'in_order', $units, array( 10, 20, 30 ), false, $now );
prog_check( null === $order_done['progression']['next_unit_id'] && 3 === $order_done['progression']['completed_units'], 'all done still has a next unit' );
$dated_units = array(
	array( 'id' => 10, 'slot_ids' => array(), 'available_at' => '2026-01-01 09:00:00' ),
	array( 'id' => 20, 'slot_ids' => array(), 'available_at' => '2027-06-01T09:00:00Z' ),
	array( 'id' => 30, 'slot_ids' => array(), 'available_at' => null ),
);
$dated = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'dated', $dated_units, array( 20 ), false, $now );
prog_check( null === $dated['locks'][10] && array( 'reason' => 'date', 'opens_at' => '2027-06-01T09:00:00Z' ) === $dated['locks'][20] && null === $dated['locks'][30] && 10 === $dated['progression']['next_unit_id'], 'dated locks differ (a ticked future unit stays locked, next skips it)' );
$bypassed = IARF_LMS_Unit_Progression::evaluate( 'self-paced', 'in_order', $units, array(), true, $now );
prog_check( array( 10 => null, 20 => null, 30 => null ) === $bypassed['locks'] && 10 === $bypassed['progression']['next_unit_id'] && 'in_order' === $bypassed['progression']['units_open'], 'the bypass did not open every unit' );
$inert = IARF_LMS_Unit_Progression::evaluate( 'live', 'in_order', $units, array(), false, $now );
prog_check( 'all' === $inert['progression']['units_open'] && array( 10 => null, 20 => null, 30 => null ) === $inert['locks'], 'a non-self-paced course was not inert' );
prog_check( 'all' === IARF_LMS_Unit_Progression::normalize_units_open( 'bogus' ) && 'all' === IARF_LMS_Unit_Progression::normalize_units_open( null ), 'an unrecognised mode did not normalise to all' );

// --- units_open on the course draft write ------------------------------------------------
$writer = new IARF_LMS_Course_Draft_Write_Service();
$db->units_open_column = false;
IARF_LMS_Course_Structure_Schema::reset_cache();
$refused = $writer->validate_course_params( array( 'units_open' => 'in_order' ), false );
prog_check( prog_error( $refused, 'lms_progression_schema_unavailable', 503 ) && str_contains( $refused->get_error_message(), 'wp iarf-lms course-structure apply --yes' ), 'a non-default mode before the column is not the fail-closed 503 naming the command' );
prog_check( true === $writer->validate_course_params( array( 'units_open' => 'all' ), false ), 'the default mode before the column is not a no-op' );
prog_check( prog_error( $writer->validate_course_params( array( 'units_open' => 'weekly' ), false ), 'invalid_units_open', 400 ), 'an unknown mode is not 400' );
prog_check( ! array_key_exists( 'units_open', $writer->prepare_course_data( array( 'units_open' => 'all' ) ) ), 'the default mode was written before the column exists' );
$db->units_open_column = true;
IARF_LMS_Course_Structure_Schema::reset_cache();
prog_check( true === $writer->validate_course_params( array( 'units_open' => 'dated' ), false ), 'a dated mode after the column is refused' );
prog_check( 'dated' === $writer->prepare_course_data( array( 'units_open' => 'dated' ) )['units_open'], 'the dated mode was not prepared for storage' );
// Schema probe cache: toggling the column needs a reset, as in production applies.
prog_check( true === IARF_LMS_Course_Structure_Schema::units_open_ready(), 'the units_open probe does not read the column' );

// --- Fixtures for the service-level enforcement -------------------------------------------
$db->courses[41] = array(
	'id' => 41, 'title' => 'Progression course', 'type' => 'self-paced', 'status' => 'published',
	'published_revision_id' => 9, 'access_mode' => 'members', 'requires_enrollment' => 0,
	'units_open' => 'dated', 'manager_user_id' => 0, 'instructor_id' => 0,
	'source_language' => 'en', 'timezone' => 'UTC', 'content_revision' => 2,
);
$db->syllabus = array(
	array( 'id' => 10, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'One' ),
	array( 'id' => 20, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Two' ),
	array( 'id' => 21, 'course_id' => 41, 'parent_id' => 20, 'sort_order' => 0, 'title' => 'Two slot' ),
);
$db->available_column = true;
$db->settings[20] = array( 'syllabus_id' => 20, 'course_id' => 41, 'available_at' => '2999-01-01 09:00:00' );
$db->enrollments['41:9'] = array( 'id' => 7, 'user_id' => 9, 'course_id' => 41, 'status' => 'active', 'progress' => '[10,20]' );
$db->enrollments['41:1'] = array( 'id' => 8, 'user_id' => 1, 'course_id' => 41, 'status' => 'active', 'progress' => '[]' );
IARF_LMS_Course_Structure_Schema::reset_cache();
IARF_LMS_Publication_Service::$snapshots[41] = array(
	'course' => array( 'id' => 41, 'type' => 'self-paced', 'units_open' => 'dated', 'status' => 'published', 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'manager_user_id' => 0, 'instructor_id' => 0 ),
	'syllabus' => array(
		array( 'id' => 10, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'One' ),
		array( 'id' => 20, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Two' ),
		array( 'id' => 21, 'course_id' => 41, 'parent_id' => 20, 'sort_order' => 0, 'title' => 'Two slot' ),
	),
	'attachments' => array(
		array( 'id' => 71, 'course_id' => 41, 'syllabus_id' => 20 ),
		array( 'id' => 72, 'course_id' => 41, 'syllabus_id' => 0 ),
	),
	'media_tracks' => array(),
	'structure' => array( 'available_at' => array( array( 'syllabus_id' => 20, 'at' => '2999-01-01T09:00:00Z' ) ) ),
	'learning_operations' => array(
		'profile' => array( 'quizzes_enabled' => 1, 'assignments_enabled' => 0 ),
		'placements' => array(
			array( 'id' => 901, 'placement_uuid' => 'p1', 'assessment_id' => 5, 'assessment_revision_id' => 501, 'assessment_revision_checksum' => 'checksum-1', 'assessment_type' => 'quiz', 'title' => 'Quiz on two', 'scope_type' => 'syllabus_item', 'scope_id' => 20, 'required' => 0, 'available_at' => '', 'due_at' => '' ),
			array( 'id' => 902, 'placement_uuid' => 'p2', 'assessment_id' => 6, 'assessment_revision_id' => 502, 'assessment_revision_checksum' => 'checksum-2', 'assessment_type' => 'quiz', 'title' => 'Course quiz', 'scope_type' => 'course', 'scope_id' => 0, 'required' => 0, 'available_at' => '', 'due_at' => '' ),
		),
	),
);
$courses = new IARF_Course_Service();

// --- Downloads of a locked unit -------------------------------------------------------------
$locked_attachment = $courses->get_attachment_download_target( 41, 71, 9 );
prog_check( prog_error( $locked_attachment, 'lms_unit_locked', 403 ) && array( 'reason' => 'date', 'opens_at' => '2999-01-01T09:00:00Z' ) === $locked_attachment->get_error_data()['lock'], 'a locked unit attachment download is not 403 lms_unit_locked with the lock' );
$locked_syllabus = $courses->get_syllabus_download_target( 41, 21, 'media', 9 );
prog_check( prog_error( $locked_syllabus, 'lms_unit_locked', 403 ), 'a locked unit slot download is not 403 lms_unit_locked' );
$open_attachment = $courses->get_attachment_download_target( 41, 72, 9 );
prog_check( ! ( is_wp_error( $open_attachment ) && 'lms_unit_locked' === $open_attachment->get_error_code() ), 'a course-wide attachment was refused as locked' );
$open_syllabus = $courses->get_syllabus_download_target( 41, 10, 'media', 9 );
prog_check( ! ( is_wp_error( $open_syllabus ) && 'lms_unit_locked' === $open_syllabus->get_error_code() ), 'an open unit download was refused as locked' );
$manager_attachment = $courses->get_attachment_download_target( 41, 71, 1 );
prog_check( ! ( is_wp_error( $manager_attachment ) && 'lms_unit_locked' === $manager_attachment->get_error_code() ), 'a manager was refused a locked unit download' );

// --- Progress ticks ----------------------------------------------------------------------------
$GLOBALS['prog_user'] = 9;
$enrollment_service = new IARF_LMS_Enrollment_Service();
$before_progress = $db->enrollments['41:9']['progress'];
$ticked_locked = $enrollment_service->update_progress( 41, 9, 21, true );
prog_check( prog_error( $ticked_locked, 'lms_unit_locked', 409 ) && $before_progress === $db->enrollments['41:9']['progress'] && array( 'reason' => 'date' ) === array_intersect_key( $ticked_locked->get_error_data()['lock'], array( 'reason' => true ) ), 'ticking a locked slot complete is not 409 lms_unit_locked and changed progress' );
$unticked = $enrollment_service->update_progress( 41, 9, 20, false );
prog_check( is_array( $unticked ) && ! in_array( 20, $unticked, true ), 'unticking a locked unit was refused' );
$db->enrollments['41:9']['progress'] = '[20]';
$ticked_open = $enrollment_service->update_progress( 41, 9, 10, true );
prog_check( is_array( $ticked_open ) && in_array( 10, $ticked_open, true ), 'ticking an open unit was refused' );

// --- Course Work locks and attempt start ---------------------------------------------------------
class Prog_Attempts {
	public function list_for_learner( $course_id, $user_id ) { return array(); }
	public function active_for_placement( $placement_id, $user_id ) { return null; }
	public function find_by_idempotency_key( $key ) { return null; }
	public function attempt_count( $placement_id, $user_id ) { return 0; }
}
class Prog_Assessments {
	public function revision( $id ) { return null; }
}
class Prog_Learning {
	public function enrollment( $course_id, $user_id, $for_update = false ) {
		global $wpdb;
		return $wpdb->enrollments[ $course_id . ':' . $user_id ] ?? null;
	}
}
class Prog_Artifacts {}
$attempt_service = new IARF_LMS_Assessment_Attempt_Service( new Prog_Attempts(), new Prog_Assessments(), new Prog_Learning(), new Prog_Artifacts() );
$work = $attempt_service->course_work( 41, 9 );
prog_check( is_array( $work ), 'Course Work did not return its groups' );
$items = array();
foreach ( $work['groups'] as $group ) foreach ( $group as $item ) $items[ $item['placement_id'] ] = $item;
prog_check( isset( $items[901], $items[902] ) && array( 'reason' => 'date', 'message' => 'This unit is not open yet.', 'opens_at' => '2999-01-01T09:00:00Z' ) === $items[901]['lock'] && null === $items[902]['lock'], 'Course Work items do not carry their unit locks: ' . json_encode( $items ) );
$started_locked = $attempt_service->start( 41, 901, array( 'idempotency_key' => '12345678' ), 9 );
prog_check( prog_error( $started_locked, 'lms_unit_locked', 409 ), 'starting an attempt on a locked unit is not 409 lms_unit_locked' );
$started_open = $attempt_service->start( 41, 902, array( 'idempotency_key' => '12345678' ), 9 );
prog_check( is_wp_error( $started_open ) && 'lms_unit_locked' !== $started_open->get_error_code(), 'starting a course-wide attempt was refused as locked' );

// --- Media track filtering helper and the media-tracks route -------------------------------
$filtered = IARF_LMS_Unit_Progression::filter_media_tracks(
	array(
		array( 'entity_type' => 'syllabus', 'entity_id' => 10 ),
		array( 'entity_type' => 'syllabus', 'entity_id' => 21 ),
		array( 'entity_type' => 'attachment', 'entity_id' => 71 ),
		array( 'entity_type' => 'attachment', 'entity_id' => 72 ),
	),
	array( 10 => 10, 20 => 20, 21 => 20 ),
	array( 10 => null, 20 => array( 'reason' => 'date', 'opens_at' => '2999-01-01T09:00:00Z' ) ),
	array( 71 => 20, 72 => 0 )
);
prog_check( array( 10, 72 ) === array_map( static fn( $track ) => $track['entity_id'], $filtered ), 'the track filter did not drop locked unit and slot tracks' );

require_once $root . '/api/class-course-media-track-controller.php';
IARF_LMS_Publication_Service::$snapshots[41]['media_tracks'] = array(
	array( 'course_id' => 41, 'entity_type' => 'syllabus', 'entity_id' => 10, 'role' => 'main', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'is_default' => 1, 'sources' => array( array( 'provider' => 'youtube', 'provider_ref' => 'abcdefghijk', 'readiness_status' => 'ready', 'is_default' => 1 ) ) ),
	array( 'course_id' => 41, 'entity_type' => 'syllabus', 'entity_id' => 20, 'role' => 'main', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'is_default' => 1, 'sources' => array( array( 'provider' => 'youtube', 'provider_ref' => 'abcdefghijk', 'readiness_status' => 'ready', 'is_default' => 1 ) ) ),
	array( 'course_id' => 41, 'entity_type' => 'attachment', 'entity_id' => 71, 'role' => 'main', 'dub_mode' => '', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'is_default' => 1, 'sources' => array( array( 'provider' => 'youtube', 'provider_ref' => 'abcdefghijk', 'readiness_status' => 'ready', 'is_default' => 1 ) ) ),
);
class Prog_Request implements ArrayAccess {
	public function __construct( private array $url = array() ) {}
	public function get_param( $key ) { return null; }
	public function offsetExists( $offset ): bool { return isset( $this->url[ $offset ] ); }
	public function offsetGet( $offset ): mixed { return $this->url[ $offset ] ?? null; }
	public function offsetSet( $offset, $value ): void { $this->url[ $offset ] = $value; }
	public function offsetUnset( $offset ): void { unset( $this->url[ $offset ] ); }
}
$track_controller = new IARF_LMS_Course_Media_Track_Controller(
	$courses,
	new IARF_LMS_Localization_Service(),
	new IARF_LMS_Publication_Service(),
	static fn( $course_id ) => false,
	static fn( $feature, $course_id = 0 ) => true,
	static fn( $label ) => new WP_Error( 'disabled', $label )
);
$GLOBALS['prog_user'] = 9;
$track_response = $track_controller->get_media_tracks( new Prog_Request( array( 'id' => 41 ) ) );
$track_ids = array_map( static fn( $track ) => (int) $track['entity_id'], $track_response->data['media_tracks'] );
prog_check( array( 10 ) === $track_ids, 'the media-tracks route served a locked unit track: ' . json_encode( $track_ids ) );
$GLOBALS['prog_user'] = 1;
$manager_tracks = $track_controller->get_media_tracks( new Prog_Request( array( 'id' => 41 ) ) );
prog_check( array( 10, 20, 71 ) === array_map( static fn( $track ) => (int) $track['entity_id'], $manager_tracks->data['media_tracks'] ), 'a bypass viewer lost locked unit tracks on the route' );
$GLOBALS['prog_user'] = 9;

// --- Working-rows tick (no published snapshot) --------------------------------------------------
$db->courses[42] = array( 'id' => 42, 'title' => 'Working dated', 'type' => 'self-paced', 'status' => 'draft', 'published_revision_id' => 0, 'access_mode' => 'members', 'requires_enrollment' => 0, 'units_open' => 'dated', 'manager_user_id' => 0, 'instructor_id' => 0, 'source_language' => 'en', 'timezone' => 'UTC', 'content_revision' => 1 );
$db->syllabus[] = array( 'id' => 60, 'course_id' => 42, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'W one' );
$db->syllabus[] = array( 'id' => 61, 'course_id' => 42, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'W two' );
$db->settings[61] = array( 'syllabus_id' => 61, 'course_id' => 42, 'available_at' => '2999-01-01 09:00:00' );
$db->enrollments['42:9'] = array( 'id' => 11, 'user_id' => 9, 'course_id' => 42, 'status' => 'active', 'progress' => '[]' );
$working_tick = $enrollment_service->update_progress( 42, 9, 61, true );
prog_check( prog_error( $working_tick, 'lms_unit_locked', 409 ), 'ticking a locked working unit complete is not 409' );

// --- Scoped unit activities carry the same lock -----------------------------------------------------
$scoped = $attempt_service->course_work( 41, 9, 'syllabus_item', 20 );
$scoped_items = array();
foreach ( $scoped['groups'] as $group ) foreach ( $group as $item ) $scoped_items[] = $item;
prog_check( 1 === count( $scoped_items ) && null !== $scoped_items[0]['lock'], 'a scoped unit activity read did not carry its lock' );

// --- What the calendar prints for everyone stays on the closed session's own page ---------------------
$listed = (object) array( 'id' => 80, 'parent_id' => 0, 'publish_to_calendar' => 1, 'description' => 'What the talk is about', 'zoom_join_url' => 'https://zoom.example/j/1', 'attachments' => array( 1 ) );
$unlisted = (object) array( 'id' => 81, 'parent_id' => 0, 'publish_to_calendar' => 0, 'description' => 'Notes for those enrolled' );
$slot = (object) array( 'id' => 82, 'parent_id' => 80, 'publish_to_calendar' => 1, 'description' => 'A note on this time slot' );
foreach ( array( $listed, $unlisted, $slot ) as $row ) IARF_LMS_Unit_Progression::strip_item_content( $row );
prog_check( 'What the talk is about' === ( $listed->description ?? null ), 'the description the calendar prints was taken from the session page' );
prog_check( ! isset( $listed->zoom_join_url ) && ! isset( $listed->attachments ), 'a listed session kept its link or files' );
prog_check( ! isset( $unlisted->description ), 'a session outside the calendar kept its description' );
prog_check( ! isset( $slot->description ), 'a time slot, whose note the calendar leaves out, kept it' );

echo "LMS unit progression: {$checks} checks passed.\n";
