<?php
/**
 * Course texts in the course read and the syllabus read (P2 contract 5.3, 5.4):
 * the structure block sits beside the items, a course with no text rows reads
 * exactly as before apart from `structure: {pages: []}`, and the switch or
 * missing tables change nothing else. Also pins the wiring: loader, routes,
 * route-policy inventory entries and the draft-preview policy for the text read.
 *
 *   php ../tests/lms_course_structure_read_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['test_options'] = array();
$GLOBALS['test_user']    = 0;

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WP_REST_Response {
	public $data;
	public function __construct( $data = null ) { $this->data = $data; }
	public function get_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) ); }
function get_option( $name, $default = false ) { return $GLOBALS['test_options'][ $name ] ?? $default; }
function user_can( $user_id, $capability ) { return false; }
function get_user_meta( $user_id, $key, $single = false ) { return ''; }
function get_current_user_id() { return (int) $GLOBALS['test_user']; }
function is_user_logged_in() { return (int) $GLOBALS['test_user'] > 0; }
function __( $text, $domain = 'default' ) { return $text; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( $hook, ...$args ) {}
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); }
function wp_list_pluck( $list, $field ) { return array_map( static fn( $row ) => is_object( $row ) ? $row->{$field} : $row[ $field ], (array) $list ); }
function get_the_title( $id ) { return ''; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function esc_url_raw( $url ) { return (string) $url; }
function wp_kses_post( $value ) { return (string) $value; }
function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }

class IARF_LMS_Course_Staff_Repository {
	public function get( $course_id, $user_id, $fresh = false, $lock = false ) { return null; }
}
class IARF_LMS_Localization_Service {
	public static function normalize_language( $code ) { return strtolower( trim( (string) $code ) ); }
}
class IARF_LMS_Publication_Service {
	public static $snapshots = array();
	public function get_published_snapshot( $course_id ) { return self::$snapshots[ (int) $course_id ] ?? null; }
}
class IARF_LMS_Permalink_Service {
	public static function resolve_course( $identifier ) {
		$row = $GLOBALS['wpdb']->courses[ (int) $identifier ] ?? null;
		return $row ? (object) $row : null;
	}
	public static function course_url( $course, $context = '', $item = null ) { return 'https://example.test/courses/' . (int) $course->id; }
}
class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ) { return array( 'contributors' => array(), 'organisers' => array() ); }
	public function get_for_syllabus_ids( $course_id, $ids ) { return array(); }
	public function attach_to_course( $course, $user_id, $relationships = null ) { $course->contributors = $relationships['contributors'] ?? array(); $course->organisers = $relationships['organisers'] ?? array(); return $course; }
}

/** A forgiving read-only $wpdb: course rows, page rows and table presence. */
class Structure_Read_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $courses = array();
	public $syllabus = array();
	public $pages = array();
	public $page_tables = true;
	public $available_column = false;
	public $enrollment_active = false;
	public $enrollment_progress = '[]';
	public $section_tables = false;
	public $sections = array();
	public $settings = array();
	public $page_queries = 0;
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$index = 0;
		return (string) preg_replace_callback(
			'/%([sdi])/',
			static function ( $match ) use ( $args, &$index ) {
				$value = $args[ $index++ ] ?? '';
				return 'd' === $match[1] ? (string) (int) $value : ( 'i' === $match[1] ? '`' . $value . '`' : "'" . addslashes( (string) $value ) . "'" );
			},
			(string) $query
		);
	}
	public function esc_like( $value ) { return $value; }
	public function get_var( $sql ) {
		$this->last_error = '';
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $sql, $match ) ) {
			if ( str_ends_with( $match[1], 'iarf_lms_course_languages' ) ) return null;
			if ( ! $this->page_tables && preg_match( '/iarf_lms_page(s|_versions)$/', $match[1] ) ) return null;
			if ( ! $this->section_tables && preg_match( '/iarf_lms_(sections|unit_settings|section_translations)$/', $match[1] ) ) return null;
			return $match[1];
		}
		if ( str_contains( $sql, 'COUNT(*)' ) ) return '0';
		if ( str_contains( $sql, 'SHOW COLUMNS' ) ) return $this->available_column ? 'available_at' : null;
		if ( str_contains( $sql, 'iarf_lms_enrollment' ) ) return $this->enrollment_active ? $this->enrollment_progress : null;
		return null;
	}
	public function get_row( $sql, $output = OBJECT ) {
		$this->last_error = '';
		if ( str_contains( $sql, 'iarf_lms_enrollment' ) ) {
			if ( ! $this->enrollment_active ) return null;
			$row = array( 'status' => 'active', 'progress' => $this->enrollment_progress );
			return ARRAY_A === $output ? $row : (object) $row;
		}
		if ( preg_match( '/FROM\s+`?wp_iarf_lms_courses`?\s+WHERE id = (\d+)/', $sql, $match ) && isset( $this->courses[ (int) $match[1] ] ) ) {
			$row = $this->courses[ (int) $match[1] ];
			return ARRAY_A === $output ? $row : (object) $row;
		}
		return null;
	}
	public function get_results( $sql, $output = OBJECT ) {
		$this->last_error = '';
		$rows = array();
		if ( str_contains( $sql, '`wp_iarf_lms_sections`' ) ) {
			foreach ( $this->sections as $section ) $rows[] = $section;
			usort( $rows, static fn( $l, $r ) => (int) $l['id'] <=> (int) $r['id'] );
			return array_map( static fn( $row ) => (object) $row, $rows );
		}
		if ( str_contains( $sql, '`wp_iarf_lms_unit_settings`' ) ) {
			foreach ( $this->settings as $setting ) $rows[] = $setting;
			usort( $rows, static fn( $l, $r ) => (int) $l['syllabus_id'] <=> (int) $r['syllabus_id'] );
			return array_map( static fn( $row ) => (object) $row, $rows );
		}
		if ( str_contains( $sql, '`wp_iarf_lms_pages`' ) ) {
			++$this->page_queries;
			preg_match( '/course_id = (\d+)/', $sql, $match );
			foreach ( $this->pages as $page ) if ( (int) $page['course_id'] === (int) $match[1] ) $rows[] = $page;
		} elseif ( str_contains( $sql, 'FROM wp_iarf_lms_syllabus WHERE course_id' ) ) {
			preg_match( '/course_id = (\d+)/', $sql, $match );
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $match[1] ) $rows[] = $unit;
			usort( $rows, static fn( $l, $r ) => [ (int) $l['parent_id'], (int) $l['sort_order'], (int) $l['id'] ] <=> [ (int) $r['parent_id'], (int) $r['sort_order'], (int) $r['id'] ] );
		} elseif ( str_contains( $sql, '`wp_iarf_lms_syllabus`' ) && str_contains( $sql, 'parent_id = 0' ) ) {
			preg_match( '/course_id = (\d+)/', $sql, $match );
			foreach ( $this->syllabus as $unit ) if ( (int) $unit['course_id'] === (int) $match[1] && 0 === (int) $unit['parent_id'] ) $rows[] = $unit;
		}
		return array_map( static fn( $row ) => (object) $row, $rows );
	}
	public function get_col( $sql ) { $this->last_error = ''; return array(); }
}

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';
require_once $plugin . '/inc/lms/services/class-syllabus-contract.php';
require_once $plugin . '/inc/lms/services/class-access-policy.php';
require_once $plugin . '/inc/lms/services/class-course-preview-grant-repository.php';
require_once $plugin . '/inc/lms/services/class-course-preview-service.php';
require_once $plugin . '/inc/lms/services/class-course-projection-service.php';
require_once $plugin . '/inc/lms/services/class-page-service.php';
require_once $plugin . '/inc/lms/api/class-syllabus-controller.php';

$checks = 0;
function read_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function without_structure( $course ): string {
	$copy = (array) json_decode( (string) json_encode( $course ), true );
	unset( $copy['structure'] );
	return (string) json_encode( $copy );
}

$db = new Structure_Read_DB();
$GLOBALS['wpdb'] = $db;
$base_course = array( 'title' => 'Course', 'description' => 'Text', 'type' => 'self-paced', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'timezone' => 'UTC', 'max_enrollment' => 0, 'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '', 'library_item_id' => 0, 'publication_state' => 'published', 'sync_state' => 'idle' );
$db->courses[11] = array( 'id' => 11, 'slug' => 'draft', 'status' => 'draft', 'content_revision' => 3, 'published_revision_id' => 0 ) + $base_course;
$db->courses[12] = array( 'id' => 12, 'slug' => 'published', 'status' => 'published', 'content_revision' => 5, 'published_revision_id' => 70 ) + $base_course;
IARF_LMS_Publication_Service::$snapshots[12] = array(
	'course'                 => array( 'id' => 12, 'slug' => 'published', 'title' => 'Published', 'description' => '', 'type' => 'self-paced', 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'timezone' => 'UTC', 'max_enrollment' => 0, 'manager_user_id' => 7, 'instructor_id' => 7, 'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '' ),
	'syllabus'               => array(),
	'attachments'            => array(),
	'media_tracks'           => array(),
	'languages'              => array(),
	'localizations'          => array(),
	'course_relationships'   => array( 'contributors' => array(), 'organisers' => array() ),
	'syllabus_relationships' => array(),
);
$projection = new IARF_LMS_Course_Projection_Service();

// --- No text rows: only structure differs, and it is { pages: [] } -----------------
$reads = array(
	'learner on a published course' => array( 12, 9, array( 'pages' => array() ) ),
	'manager on a draft course'     => array( 11, 7, array( 'pages' => array(), 'detached_pages' => array() ) ),
);
foreach ( $reads as $label => list( $course_id, $user, $structure_on ) ) {
	$GLOBALS['test_user'] = $user;
	$GLOBALS['test_options'] = array();
	$off = $projection->get_course( $course_id, $user );
	read_check( is_object( $off ) && array( 'pages' => array() ) === $off->structure, "{$label}: switch off is not exactly { pages: [] }" );
	$db->page_tables = false;
	IARF_LMS_Course_Structure_Schema::reset_cache();
	$GLOBALS['test_options'] = array( 'iarf_lms_course_structure_enabled' => '1' );
	$missing = $projection->get_course( $course_id, $user );
	read_check( array( 'pages' => array() ) === $missing->structure, "{$label}: missing tables is not exactly { pages: [] }" );
	$db->page_tables = true;
	IARF_LMS_Course_Structure_Schema::reset_cache();
	$on = $projection->get_course( $course_id, $user );
	read_check( $structure_on === $on->structure, "{$label}: structure with no rows differs" );
	read_check( without_structure( $off ) === without_structure( $on ) && without_structure( $off ) === without_structure( $missing ), "{$label}: another course key changed" );
	foreach ( (array) $on->syllabus as $item ) read_check( ! property_exists( $item, 'structure' ) && ! property_exists( $item, 'pages' ), "{$label}: texts went inside an item" );
}

// --- With rows: working readers see them beside the items; learners see the snapshot ----
$GLOBALS['test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 11, 12 ) );
$db->syllabus = array( array( 'id' => 31, 'course_id' => 11, 'parent_id' => 0, 'sort_order' => 0 ), array( 'id' => 41, 'course_id' => 12, 'parent_id' => 0, 'sort_order' => 0 ) );
$db->pages = array(
	array( 'id' => 1, 'course_id' => 11, 'syllabus_id' => 31, 'title' => 'Reader', 'sort_order' => 0, 'word_count' => 441 ),
	array( 'id' => 2, 'course_id' => 11, 'syllabus_id' => 99, 'title' => 'Orphan', 'sort_order' => 0, 'word_count' => 3 ),
	array( 'id' => 3, 'course_id' => 12, 'syllabus_id' => 41, 'title' => 'Draft only', 'sort_order' => 0, 'word_count' => 5 ),
);
$GLOBALS['test_user'] = 7;
$manager = $projection->get_course( 11, 7 );
read_check( array( 'pages' => array( array( 'id' => 1, 'syllabus_id' => 31, 'title' => 'Reader', 'sort_order' => 0, 'reading_minutes' => 3, 'word_count' => 441 ) ), 'detached_pages' => array( array( 'id' => 2, 'title' => 'Orphan' ) ) ) === $manager->structure, 'the manager course read structure differs' );
$GLOBALS['test_user'] = 9;
$learner = $projection->get_course( 12, 9 );
read_check( array( 'pages' => array() ) === $learner->structure, 'a learner saw working texts on a published course without them in its snapshot' );
IARF_LMS_Publication_Service::$snapshots[12]['structure'] = array( 'pages' => array( array( 'id' => 3, 'syllabus_id' => 41, 'title' => 'Published title', 'sort_order' => 0, 'body_hash' => str_repeat( 'a', 64 ), 'word_count' => 600, 'translations' => array() ) ) );
$learner = $projection->get_course( 12, 9 );
read_check( array( 'pages' => array( array( 'id' => 3, 'syllabus_id' => 41, 'title' => 'Published title', 'sort_order' => 0, 'reading_minutes' => 3, 'word_count' => 600 ) ) ) === $learner->structure, 'a learner did not get the snapshot structure' );
read_check( ! isset( $learner->_iarf_published_structure ) && ! array_key_exists( 'structure', (array) ( $learner->_iarf_published_syllabus ?? array() ) ), 'the structure leaked into another key' );

// --- A published copy never decides whether a member's biography is shown --------------
$published_snapshot = IARF_LMS_Publication_Service::$snapshots[12];
$member_copy = array( 'library_author_id' => 5, 'author_type' => 'network', 'network_user_id' => 9, 'name' => 'Member', 'bio' => 'Copied from a profile' );
$typed_copy  = array( 'library_author_id' => 0, 'name' => 'Guest', 'bio' => 'Typed for the course' );
IARF_LMS_Publication_Service::$snapshots[12] = array(
	'syllabus'               => array( array( 'id' => 41, 'course_id' => 12, 'parent_id' => 0, 'sort_order' => 0, 'zoom_passcode' => '' ) ),
	'course_relationships'   => array( 'contributors' => array( $member_copy, $typed_copy ), 'organisers' => array( $member_copy ) ),
	'syllabus_relationships' => array( 41 => array( $member_copy, $typed_copy ) ),
) + $published_snapshot;
$with_people = $projection->get_course( 12, 9 );
read_check( array( '', 'Typed for the course' ) === array_column( $with_people->contributors, 'bio' ) && array( '' ) === array_column( $with_people->organisers, 'bio' ), 'a course page printed the copied biography of a member it could not check' );
read_check( array( '', 'Typed for the course' ) === array_column( $with_people->syllabus[0]->contributors, 'bio' ), 'a session printed the copied biography of a member it could not check' );
IARF_LMS_Publication_Service::$snapshots[12] = $published_snapshot;

// --- view=working_draft follows the course read's rule ------------------------------
$source = $projection->resolve_read_source( (object) $db->courses[12], 9, '' );
read_check( is_array( $source ) && is_array( $source['published_snapshot'] ) && false === $source['preview']['use_draft'], 'a learner was not routed to the snapshot' );
read_check( null === $projection->resolve_read_source( (object) $db->courses[12], 7, '' )['published_snapshot'], 'a manager was routed to the snapshot' );
$denied = $projection->resolve_read_source( (object) $db->courses[12], 9, 'working_draft' );
read_check( is_wp_error( $denied ) && 'preview_forbidden' === $denied->get_error_code(), 'an ungranted learner was allowed a preview' );
read_check( is_wp_error( $projection->resolve_read_source( (object) $db->courses[12], 9, 'other' ) ), 'an unknown view was accepted' );

// --- The syllabus read carries the structure beside the items -----------------------
$course_service = new class() {
	public function get_syllabus_write_snapshot( $id ) { return array( 'items' => array(), 'revision_attachments' => array(), 'course_materials' => array() ); }
	public function get_course_record( $id ) { return (object) $GLOBALS['wpdb']->courses[ (int) $id ]; }
};
$syllabus_controller = new IARF_LMS_Syllabus_Controller( $course_service, null, static fn() => true, static fn() => new WP_Error( 'x' ), static fn( $id ) => true );
$request  = new class() implements ArrayAccess {
	public function offsetExists( $offset ): bool { return in_array( $offset, array( 'id' ), true ); }
	public function offsetGet( $offset ): mixed { return 'id' === $offset ? 11 : null; }
	public function offsetSet( $offset, $value ): void {}
	public function offsetUnset( $offset ): void {}
	public function get_param( $key ) { return null; }
};
$syllabus = $syllabus_controller->get_syllabus_edit( $request )->get_data();
read_check( isset( $syllabus['items'], $syllabus['structure'] ) && array( 1 ) === array_column( $syllabus['structure']['pages'], 'id' ) && array( array( 'id' => 2, 'title' => 'Orphan' ) ) === $syllabus['structure']['detached_pages'], 'GET /syllabus lacks the structure beside the items' );
$GLOBALS['test_options'] = array();
$syllabus = $syllabus_controller->get_syllabus_edit( $request )->get_data();
read_check( array( 'pages' => array() ) === $syllabus['structure'], 'GET /syllabus with the switch off is not { pages: [] }' );

// --- Sections beside the texts, when the tables are there ---------------------------
$db->section_tables = true;
$db->sections = array(
	array( 'id' => 6, 'course_id' => 11, 'title' => 'Module 1', 'description' => 'Foundations' ),
	array( 'id' => 7, 'course_id' => 11, 'title' => 'Module 2', 'description' => 'Going deeper' ),
);
$db->settings = array( array( 'syllabus_id' => 31, 'course_id' => 11, 'section_id' => 6, 'no_meeting' => 1 ) );
$GLOBALS['test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 11, 12 ) );
IARF_LMS_Course_Structure_Schema::reset_cache();
$GLOBALS['test_user'] = 7;
$manager_sections = $projection->get_course( 11, 7 )->structure;
read_check( array( 6 ) === array_column( $manager_sections['sections'], 'id' ) && 'Module 1' === $manager_sections['sections'][0]['title'] && array( 31 ) === $manager_sections['sections'][0]['unit_ids'] && false === $manager_sections['sections'][0]['split'] && array( 31 ) === $manager_sections['no_meeting'], 'the manager course read lacks the working sections' );
read_check( array( array( 'id' => 7, 'title' => 'Module 2', 'description' => 'Going deeper' ) ) === $manager_sections['empty_sections'], 'the manager course read lacks the empty sections or their descriptions' );
$syllabus = $syllabus_controller->get_syllabus_edit( $request )->get_data();
read_check( array( 6 ) === array_column( $syllabus['structure']['sections'], 'id' ) && array( array( 'id' => 7, 'title' => 'Module 2', 'description' => 'Going deeper' ) ) === $syllabus['structure']['empty_sections'], 'GET /syllabus lacks the sections beside the items or their descriptions' );
IARF_LMS_Publication_Service::$snapshots[12]['structure']['sections'] = array( array( 'id' => 9, 'title' => 'Published heading', 'description' => '', 'unit_ids' => array( 41 ), 'translations' => array( array( 'language' => 'de', 'title' => 'Veröffentlichter Titel', 'description' => '' ) ) ) );
IARF_LMS_Publication_Service::$snapshots[12]['structure']['no_meeting'] = array( 41 );
$GLOBALS['test_user'] = 9;
$learner_sections = $projection->get_course( 12, 9 )->structure;
read_check( array( 41 ) === $learner_sections['sections'][0]['unit_ids'] && 'Published heading' === $learner_sections['sections'][0]['title'] && array( 41 ) === $learner_sections['no_meeting'], 'the learner published read lacks the sections' );
read_check( ! array_key_exists( 'empty_sections', $learner_sections ) && ! array_key_exists( 'split', $learner_sections['sections'][0] ), 'the learner read leaked manager-only section keys' );
$db->section_tables = false;
$db->sections = array();
$db->settings = array();
IARF_LMS_Course_Structure_Schema::reset_cache();

// --- Wiring: loader, routes, inventory, preview policy ---------------------------------
$loader = (string) file_get_contents( $plugin . '/inc/lms/class-lms-loader.php' );
foreach ( array( 'services/class-course-structure-schema.php', 'services/class-course-structure-gate.php', 'services/class-page-normalizer.php', 'services/class-section-service.php', 'services/class-page-service.php', 'services/class-page-translation-service.php', 'api/class-page-controller.php', 'api/class-page-translation-controller.php', 'api/class-structure-controller.php', 'class-lms-course-structure-command.php' ) as $file ) {
	read_check( str_contains( $loader, "'{$file}'" ), "the loader does not require {$file}" );
}
read_check( strpos( $loader, 'class-lms-course-structure-command.php' ) > strpos( $loader, "defined( 'WP_CLI' )" ), 'the command is loaded outside WP-CLI' );
$routes = (string) file_get_contents( $plugin . '/inc/lms/api/routes.php' );
$expected_routes = array(
	array( 'GET', '/courses/(?P<id>\d+)/pages', 'list_pages', 'IARF_LMS_API_Controller::check_edit_permission', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'GET', '/courses/(?P<id>\d+)/pages/schema', 'get_schema', 'IARF_LMS_API_Controller::check_edit_permission', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'POST', '/courses/(?P<id>\d+)/syllabus/(?P<syllabus_id>\d+)/pages', 'create_page', 'IARF_LMS_API_Controller::check_edit_permission', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'POST', '/courses/(?P<id>\d+)/syllabus/(?P<syllabus_id>\d+)/pages/order', 'reorder_pages', 'IARF_LMS_API_Controller::check_edit_permission', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'GET', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)', 'get_page', '__return_true', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'PUT', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)', 'update_page', 'IARF_LMS_API_Controller::check_edit_permission', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'DELETE', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)', 'delete_page', 'IARF_LMS_API_Controller::check_edit_permission', '$page_controller', 'IARF_LMS_Page_Controller' ),
	array( 'GET', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations', 'list_translations', 'IARF_LMS_API_Controller::check_page_translation_permission', '$page_translation_controller', 'IARF_LMS_Page_Translation_Controller' ),
	array( 'GET', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)', 'get_translation', 'IARF_LMS_API_Controller::check_page_translation_permission', '$page_translation_controller', 'IARF_LMS_Page_Translation_Controller' ),
	array( 'PUT', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)', 'save_translation', 'IARF_LMS_API_Controller::check_page_translation_permission', '$page_translation_controller', 'IARF_LMS_Page_Translation_Controller' ),
	array( 'DELETE', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)', 'delete_translation', 'IARF_LMS_API_Controller::check_page_translation_permission', '$page_translation_controller', 'IARF_LMS_Page_Translation_Controller' ),
	array( 'POST', '/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)/translations/(?P<language>[A-Za-z0-9-]+)/status', 'set_status', 'IARF_LMS_API_Controller::check_page_translation_permission', '$page_translation_controller', 'IARF_LMS_Page_Translation_Controller' ),
	array( 'GET', '/courses/(?P<id>\d+)/structure', 'get_structure', 'IARF_LMS_API_Controller::check_edit_permission', '$structure_controller', 'IARF_LMS_Structure_Controller' ),
	array( 'PUT', '/courses/(?P<id>\d+)/structure', 'save_structure', 'IARF_LMS_API_Controller::check_edit_permission', '$structure_controller', 'IARF_LMS_Structure_Controller' ),
	array( 'GET', '/courses/(?P<id>\d+)/structure/translations', 'list_translations', 'IARF_LMS_API_Controller::check_page_translation_permission', '$structure_controller', 'IARF_LMS_Structure_Controller' ),
	array( 'PUT', '/courses/(?P<id>\d+)/structure/translations/(?P<language>[A-Za-z0-9-]+)', 'save_translations', 'IARF_LMS_API_Controller::check_page_translation_permission', '$structure_controller', 'IARF_LMS_Structure_Controller' ),
);
$inventory = json_decode( (string) file_get_contents( $plugin . '/config/route-policy-inventory.json' ), true );
$by_id     = array();
foreach ( $inventory['routes'] as $entry ) $by_id[ $entry['id'] ] = $entry;
read_check( count( $inventory['routes'] ) === $inventory['route_count'], 'route_count does not match the routes' );
foreach ( $expected_routes as list( $method, $path, $callback, $permission, $controller_var, $class ) ) {
	read_check( (bool) preg_match( "#register_rest_route\(\\\$ns, '" . preg_quote( $path, '#' ) . "', \[\s*'methods' => '{$method}',\s*'callback' => \[" . preg_quote( $controller_var, '#' ) . ", '{$callback}'\]#", $routes ), "{$method} {$path} is not registered to {$callback}" );
	$full = '/iarf-lms/v1' . $path;
	$id   = substr( hash( 'sha256', 'iarf-lms/v1|' . $method . '|' . $full . '|' . $class . '::' . $callback ), 0, 20 );
	read_check( isset( $by_id[ $id ] ) && $full === $by_id[ $id ]['path'] && $permission === $by_id[ $id ]['permission_callback'], "{$method} {$path} has no inventory entry" );
	$scope = 'get_page' === $callback ? 'course_overview' : 'course_management';
	read_check( $scope === $by_id[ $id ]['resource']['scope'] && 'course' === $by_id[ $id ]['resource']['type'], "{$method} {$path} inventory classification differs" );
}
// The translator boundary lives in the permission callback: the language comes
// from the route, so a translator assigned to another language is refused there.
$api_controller = (string) file_get_contents( $plugin . '/inc/lms/api/class-lms-api-controller.php' );
read_check( (bool) preg_match( '/function check_page_translation_permission\( \$request \).*?is_assigned_translator\( \$course_id, \$request->get_param\( .language. \) \)/s', $api_controller ), 'the translation permission does not read the language from the route' );
read_check( (bool) preg_match( '/^\d{4}-\d{2}-\d{2}\.\d+$/', $inventory['policy_version'] ), 'policy_version is malformed' );
read_check( json_encode( $inventory, JSON_PRETTY_PRINT ) !== false, 'inventory does not re-encode' );

$security = $plugin . '/inc/security/';
foreach ( array( 'class-policy-action.php', 'class-access-context.php', 'class-resource-reference.php', 'class-policy-decision.php', 'class-service-authentication-context.php', 'class-policy-repository.php', 'class-policy-kernel.php' ) as $file ) require_once $security . $file;
$preview_active = true;
$repository     = new IARF_Policy_Repository( array(
	'current_user_id' => static fn() => 9,
	'account_state'   => static fn() => 'approved',
	'capabilities'    => static fn() => array(),
	'course'          => static function ( int $id ) use ( &$preview_active ): array {
		return array( 'id' => $id, 'exists' => true, 'instructor' => false, 'student' => false, 'draft_preview' => $preview_active, 'overview_visibility' => 'relationship', 'content_visibility' => 'relationship', 'enrollable' => false );
	},
) );
$page_entry = $by_id[ substr( hash( 'sha256', 'iarf-lms/v1|GET|/iarf-lms/v1/courses/(?P<id>\d+)/pages/(?P<page_id>\d+)|IARF_LMS_Page_Controller::get_page' ), 0, 20 ) ];
$decide     = static function ( array $params ) use ( $repository, $page_entry ) {
	$request = new class( $params ) {
		public function __construct( private array $params ) {}
		public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
	};
	list( $actor, $resource ) = $repository->resolve( $request, $page_entry );
	return ( new IARF_Policy_Kernel() )->decide( $actor, $resource, $page_entry['action'] );
};
read_check( $decide( array( 'id' => 11, 'page_id' => 1, 'view' => 'working_draft' ) )->is_allowed(), 'a granted draft preview of a text is blocked by the route policy' );
read_check( ! $decide( array( 'id' => 11, 'page_id' => 1 ) )->is_allowed(), 'a draft text is readable without the preview selector' );
$preview_active = false;
read_check( ! $decide( array( 'id' => 11, 'page_id' => 1, 'view' => 'working_draft' ) )->is_allowed(), 'a revoked preview still reads a draft text' );

// --- Unit progression (P10): locks, stripping, progression, track filtering ---------
$db->section_tables = true;
IARF_LMS_Course_Structure_Schema::reset_cache();
$snapshot12 = IARF_LMS_Publication_Service::$snapshots[12];
$snapshot12['course']['type'] = 'self-paced';
$snapshot12['course']['units_open'] = 'in_order';
$snapshot12['syllabus'] = array(
	array( 'id' => 41, 'course_id' => 12, 'parent_id' => 0, 'sort_order' => 0, 'title' => 'First', 'description' => 'First body', 'zoom_join_url' => 'https://zoom.example/41', 'duration_minutes' => 45, 'start_date' => null ),
	array( 'id' => 51, 'course_id' => 12, 'parent_id' => 41, 'sort_order' => 0, 'title' => 'First slot', 'description' => 'Slot body', 'zoom_join_url' => 'https://zoom.example/51', 'duration_minutes' => 45, 'start_date' => null ),
	array( 'id' => 42, 'course_id' => 12, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Second', 'description' => 'Second body', 'zoom_join_url' => 'https://zoom.example/42', 'duration_minutes' => 30, 'start_date' => null ),
	array( 'id' => 43, 'course_id' => 12, 'parent_id' => 0, 'sort_order' => 2, 'title' => 'Third', 'description' => 'Third body', 'zoom_join_url' => 'https://zoom.example/43', 'duration_minutes' => 20, 'start_date' => null ),
);
$snapshot12['attachments'] = array(
	array( 'id' => 71, 'course_id' => 12, 'syllabus_id' => 43 ),
	array( 'id' => 72, 'course_id' => 12, 'syllabus_id' => 0 ),
);
$snapshot12['media_tracks'] = array(
	array( 'course_id' => 12, 'entity_type' => 'syllabus', 'entity_id' => 41 ),
	array( 'course_id' => 12, 'entity_type' => 'syllabus', 'entity_id' => 51 ),
	array( 'course_id' => 12, 'entity_type' => 'syllabus', 'entity_id' => 43 ),
	array( 'course_id' => 12, 'entity_type' => 'attachment', 'entity_id' => 71 ),
	array( 'course_id' => 12, 'entity_type' => 'attachment', 'entity_id' => 72 ),
);
IARF_LMS_Publication_Service::$snapshots[12] = $snapshot12;
$GLOBALS['test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 11, 12 ) );
$GLOBALS['test_user'] = 9;
$db->enrollment_active = true;
$db->enrollment_progress = '[41]';
$ordered = $projection->get_course( 12, 9 );
$by_id = array();
foreach ( $ordered->syllabus as $item ) $by_id[ (int) $item->id ] = $item;
read_check( 'in_order' === $ordered->units_open && array( 'units_open' => 'in_order', 'next_unit_id' => 42, 'completed_units' => 1, 'total_units' => 3 ) === $ordered->progression, 'in-order progression differs: ' . json_encode( $ordered->progression ?? null ) );
read_check( null === $by_id[41]->lock && null === $by_id[42]->lock && array( 'reason' => 'order', 'after_unit_id' => 42 ) === $by_id[43]->lock, 'in-order locks differ: ' . json_encode( array_map( static fn( $item ) => $item->lock, $by_id ) ) );
read_check( null === $by_id[41]->occurrences[0]->lock && 'First body' === $by_id[41]->description && ! property_exists( $by_id[43], 'description' ) && ! property_exists( $by_id[43], 'zoom_join_url' ) && 'Third' === $by_id[43]->title && 20 === (int) $by_id[43]->duration_minutes, 'a locked unit was not stripped like a non-viewer unit' );
read_check( array( 41, 51, 72 ) === array_map( static fn( $track ) => (int) $track['entity_id'], $ordered->_iarf_published_media_tracks ), 'locked units kept public media tracks' );
// A ticked slot completes its unit.
$db->enrollment_progress = '[51]';
$slot_done = $projection->get_course( 12, 9 );
read_check( 1 === $slot_done->progression['completed_units'] && null === $slot_done->syllabus[1]->lock, 'a ticked slot did not complete its unit' );
// Dated mode: only future dates lock, whatever the ticks.
IARF_LMS_Publication_Service::$snapshots[12]['course']['units_open'] = 'dated';
IARF_LMS_Publication_Service::$snapshots[12]['structure']['available_at'] = array(
	array( 'syllabus_id' => 42, 'at' => '2000-01-01T09:00:00Z' ),
	array( 'syllabus_id' => 43, 'at' => '2999-01-01T09:00:00Z' ),
);
$db->enrollment_progress = '[]';
$dated = $projection->get_course( 12, 9 );
read_check( array( 'units_open' => 'dated', 'next_unit_id' => 41, 'completed_units' => 0, 'total_units' => 3 ) === $dated->progression, 'dated progression differs: ' . json_encode( $dated->progression ?? null ) );
read_check( array( 'reason' => 'date', 'opens_at' => '2999-01-01T09:00:00Z' ) === $dated->syllabus[2]->lock && null === $dated->syllabus[1]->lock, 'dated locks differ' );
// A public viewer with no progress opens only the first unit in order mode.
IARF_LMS_Publication_Service::$snapshots[12]['course']['units_open'] = 'in_order';
unset( IARF_LMS_Publication_Service::$snapshots[12]['structure']['available_at'] );
$db->enrollment_active = false;
$GLOBALS['test_user'] = 0;
$public = $projection->get_course( 12, 0 );
read_check( is_object( $public ) && null === $public->syllabus[0]->lock && array( 'reason' => 'order', 'after_unit_id' => 41 ) === $public->syllabus[1]->lock && array( 'reason' => 'order', 'after_unit_id' => 41 ) === $public->syllabus[2]->lock, 'a public viewer did not get only the first unit open' );
read_check( array( 'units_open' => 'in_order', 'next_unit_id' => 41, 'completed_units' => 0, 'total_units' => 3 ) === $public->progression, 'public progression differs' );
// A manager bypasses locks on the working read.
$db->courses[11]['units_open'] = 'in_order';
$db->syllabus[] = array( 'id' => 32, 'course_id' => 11, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'Working second' );
$GLOBALS['test_user'] = 7;
$managed = $projection->get_course( 11, 7 );
read_check( is_object( $managed ) && null === $managed->syllabus[0]->lock && null === $managed->syllabus[1]->lock && 31 === $managed->progression['next_unit_id'], 'a manager did not bypass unit locks' );
unset( IARF_LMS_Publication_Service::$snapshots[12]['course']['units_open'] );
$GLOBALS['test_user'] = 9;
read_check( 'all' === $projection->get_course( 12, 9 )->units_open, 'a course without the column did not read units_open as all' );

echo "LMS course-structure reads: {$checks} checks passed.\n";
