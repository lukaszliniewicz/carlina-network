<?php
/**
 * The structure token (P8d follow-up 2): sections are fenced by the token
 * they were read at, on the structure save and on a syllabus replacement.
 *
 * Reuses the section service test fixture (classes and helpers only), then
 * drives the real section service and syllabus contract/controller over it:
 * a stale token is refused 409 structure_revision_conflict and writes
 * nothing, a current token passes, an absent token keeps the old
 * content-revision-only behaviour, and the token moves when sections,
 * membership, the unit list or the unit order change.
 *
 *   php ../tests/lms_structure_revision_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'IARF_SECTION_FIXTURE_ONLY', true );
require __DIR__ . '/lms_course_section_service_test.php';

$db = new Section_Service_Test_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['iarf_test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 5 ) );
$db->courses[5] = array( 'id' => 5, 'title' => 'Course C', 'status' => 'published', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 3, 'published_revision_id' => 50, 'publication_state' => 'published', 'sync_state' => 'idle' );
$titles = array( 1 => 'Foundations', 2 => 'Reading the sources', 3 => 'Ritual', 4 => 'Practice', 5 => 'Chant', 6 => 'Recap', 7 => 'Question hour' );
foreach ( $titles as $index => $title ) {
	$db->syllabus[ 10 + $index ] = array( 'id' => 10 + $index, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => $index - 1, 'title' => $title, 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
}
$service = new IARF_LMS_Section_Service();
as_user( 7 );

$checks = 0;
function token_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function token_error( $result, string $code, int $status ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null );
}
$revision5 = static fn() => (int) $db->courses[5]['content_revision'];
$read_token = static function () use ( $service ) {
	$read = $service->read_structure( 5 );
	return is_array( $read ) ? ( $read['structure_revision'] ?? null ) : null;
};
$sections5 = static function () use ( $service ) {
	$payload = array();
	foreach ( $service->read_structure( 5 )['structure']['sections'] as $entry ) {
		$payload[] = array( 'id' => $entry['id'], 'title' => $entry['title'], 'description' => $entry['description'], 'unit_ids' => $entry['unit_ids'] );
	}
	foreach ( $service->read_structure( 5 )['structure']['empty_sections'] ?? array() as $entry ) {
		$payload[] = array( 'id' => $entry['id'], 'title' => $entry['title'], 'description' => $entry['description'], 'unit_ids' => array() );
	}
	return $payload;
};

// --- The token is issued by the read and by a save -------------------------------
$created = $service->save_structure( 5, array(
	'sections'         => array(
		array( 'title' => 'Module 1', 'description' => '', 'unit_ids' => array( 11, 12 ) ),
		array( 'title' => 'Module 2', 'description' => '', 'unit_ids' => array( 13, 14 ) ),
	),
	'expected_revision' => $revision5(),
), 7 );
token_check( is_array( $created ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', (string) ( $created['structure_revision'] ?? '' ) ), 'the structure save returns no structure_revision token' );
$token1 = $created['structure_revision'];
token_check( $token1 === $read_token(), 'the structure read and the save report different tokens' );
token_check( true === $service->assert_expected_structure_revision( 5, $token1 ), 'the current token does not pass the fence helper' );
token_check( true === $service->assert_expected_structure_revision( 5, null ) && true === $service->assert_expected_structure_revision( 5, '' ), 'an absent token is not accepted as unfenced' );

// --- Another author's rename moves the token; a stale save writes nothing --------
$payload = $sections5();
$payload[0]['title'] = 'Modules';
$renamed = $service->save_structure( 5, array( 'sections' => $payload, 'expected_revision' => $revision5() ), 7 );
token_check( is_array( $renamed ), 'the other author\u2019s rename (no token) was refused' );
$token2 = $renamed['structure_revision'];
token_check( is_string( $token2 ) && $token2 !== $token1, 'renaming a section did not move the token' );

$before_stale = $db->fingerprint();
$stale_payload = $sections5();
$stale_payload[1]['title'] = 'Overwritten Module 2';
$stale = $service->save_structure( 5, array(
	'sections'                  => $stale_payload,
	'expected_revision'         => $revision5(),
	'expected_structure_revision' => $token1,
), 7 );
token_check( token_error( $stale, 'structure_revision_conflict', 409 ), 'a stale structure token is not refused 409 structure_revision_conflict' );
token_check( $token2 === ( $stale->get_error_data()['current_structure_revision'] ?? null ), 'the refusal does not report the current token' );
token_check( $before_stale === $db->fingerprint(), 'a stale structure save wrote changes anyway' );
token_check( token_error( $service->assert_expected_structure_revision( 5, $token1 ), 'structure_revision_conflict', 409 ), 'the fence helper accepts a stale token' );

$malformed = $service->save_structure( 5, array(
	'sections'                  => $sections5(),
	'expected_revision'         => $revision5(),
	'expected_structure_revision' => 'not-a-token',
), 7 );
token_check( token_error( $malformed, 'invalid_structure_revision', 400 ), 'a malformed structure token is not refused 400' );

// --- A current token passes, and dry runs report the stored token ----------------
$current_payload = $sections5();
$current_payload[1]['title'] = 'Module Two';
$saved = $service->save_structure( 5, array(
	'sections'                  => $current_payload,
	'expected_revision'         => $revision5(),
	'expected_structure_revision' => $token2,
), 7 );
token_check( is_array( $saved ) && 'Module Two' === $saved['structure']['sections'][1]['title'], 'a save with the current token did not pass' );
$token3 = $saved['structure_revision'];
token_check( $token3 !== $token2, 'the rename under a current token did not move the token' );

$dry = $service->save_structure( 5, array(
	'sections'                  => $sections5(),
	'expected_revision'         => $revision5(),
	'expected_structure_revision' => $token3,
	'dry_run'                   => true,
), 7 );
token_check( is_array( $dry ) && $token3 === $dry['structure_revision'], 'a dry run does not report the stored token' );

// --- Moving a unit between sections, adding a unit, reordering: the token moves -
$moved_payload = $sections5();
$moved_payload[0]['unit_ids'][] = 14;
$moved_payload[1]['unit_ids'] = array_values( array_diff( $moved_payload[1]['unit_ids'], array( 14 ) ) );
$moved = $service->save_structure( 5, array(
	'sections'                  => $moved_payload,
	'expected_revision'         => $revision5(),
	'expected_structure_revision' => $token3,
), 7 );
token_check( is_array( $moved ) && $moved['structure_revision'] !== $token3, 'moving a unit between sections did not move the token' );
$token4 = $moved['structure_revision'];

$db->syllabus[18] = array( 'id' => 18, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => 7, 'title' => 'Late unit', 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
token_check( $read_token() !== $token4, 'adding a unit did not move the token' );
$token5 = $read_token();
$db->syllabus[18]['sort_order'] = -1;
token_check( $read_token() !== $token5, 'reordering the units did not move the token' );

// --- The syllabus contract carries the field ---------------------------------------
$validated = IARF_LMS_Syllabus_Contract::validate_replacement( array(
	'items'                        => array(),
	'course_materials'             => array(),
	'expected_revision'            => $revision5(),
	'expected_structure_revision'  => $read_token(),
), array(), array() );
token_check( ! is_wp_error( $validated ) && $read_token() === $validated['expected_structure_revision'], 'the replacement contract does not carry a valid structure token' );
$bad = IARF_LMS_Syllabus_Contract::validate_replacement( array(
	'items'                        => array(),
	'course_materials'             => array(),
	'expected_structure_revision'  => 'nope',
), array(), array() );
token_check( token_error( $bad, 'invalid_structure_revision', 400 ), 'the replacement contract accepts a malformed structure token' );

// --- The plan save fences sections ----------------------------------------------------
$stub = new class( $db ) {
	public $updates = 0;
	public function __construct( private $db ) {}
	public function get_syllabus_write_snapshot( $course_id ) {
		$items = array();
		foreach ( $this->db->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $course_id ) $items[] = $unit;
		usort( $items, static fn( $l, $r ) => array( $l['sort_order'], $l['id'] ) <=> array( $r['sort_order'], $r['id'] ) );
		return array( 'items' => $items, 'course_materials' => array(), 'revision_attachments' => array() );
	}
	public function get_course_record( $course_id ) { return (object) $this->db->courses[ (int) $course_id ]; }
	public function get_syllabus_warnings() { return array(); }
	public function update_syllabus( $course_id, $items, $materials, $expected_revision = null ) {
		unset( $course_id, $items, $materials, $expected_revision );
		++$this->updates;
		return true;
	}
};
$syllabus_controller = new IARF_LMS_Syllabus_Controller(
	$stub,
	null,
	static fn() => true,
	static fn() => new WP_Error( 'x', 'x' ),
	static fn( $course_id ) => true
);
$snapshot = $stub->get_syllabus_write_snapshot( 5 );
$writable = IARF_LMS_Syllabus_Contract::writable_snapshot( $snapshot['items'], $snapshot['revision_attachments'] );
token_check( ! is_wp_error( $writable ), 'the writable snapshot for the plan-save fence failed' );
$plan_request = static function ( $token ) use ( $writable, $revision5 ) {
	return new WP_REST_Request( array( 'id' => 5 ), array(), array(
		'items'                        => $writable['items'],
		'course_materials'             => array(),
		'expected_revision'            => $revision5(),
		'expected_structure_revision'  => $token,
	) );
};
$refused = $syllabus_controller->update_syllabus( $plan_request( $token1 ) );
token_check( token_error( $refused, 'structure_revision_conflict', 409 ), 'a plan save over changed sections is not refused 409' );
token_check( 0 === $stub->updates, 'a refused plan save wrote the syllabus anyway' );

$current_token = $read_token();
$applied = $syllabus_controller->update_syllabus( $plan_request( $current_token ) );
token_check( $applied instanceof WP_REST_Response && 1 === $stub->updates, 'a plan save with the current structure token did not pass' );
token_check( $current_token === ( $applied->get_data()['structure_revision'] ?? null ), 'the plan save does not return the structure token it left behind' );

echo "LMS structure revision: {$checks} checks passed.\n";
