<?php
/** Finite response-presentation checks with explicit Library and selection doubles. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
final class WP_Error {
	private string $code;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function get_current_user_id(): int { return 9; }
function free_library_get_catalogue_url(): string { return $GLOBALS['presenter_base']; }

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-reading-start-presenter.php';

$checks = 0;
function assert_presenter( bool $passed, string $message ): void {
	global $checks;
	++$checks;
	if ( ! $passed ) { throw new RuntimeException( $message ); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion diagnostics.
}
function stored_start( int $id = 11 ): array {
	return array( 'version_id' => $id, 'toc_entry_id' => 'toc_' . str_repeat( 'a', 24 ), 'toc_revision' => str_repeat( 'b', 64 ), 'source_fingerprint' => str_repeat( 'c', 64 ), 'label' => 'Chapter eight', 'target' => array( 'type' => 'pdf', 'page' => 8 ), 'source_kind' => 'manual' );
}
function material_fixture( $starts = null ): object {
	return (object) array(
		'id' => 40, 'library_item_id' => 0, 'reading_starts' => $starts,
		'download_url' => '/downloads/material/40', 'download_available' => true,
		'document_choices' => array( array( 'library_item_id' => 60, 'versions' => array(
			array( 'id' => 11, 'file_type' => 'pdf', 'reader_url' => 'https://example.test/subsite/library/reader/11', 'download_url' => '/downloads/11' ),
			(object) array( 'id' => 12, 'file_type' => 'epub', 'reader_url' => 'https://example.test/subsite/library/reader/12', 'download_url' => '/downloads/12' ),
		) ) ),
	);
}
function source_tracks( int $id = 11 ): array {
	return array( array( 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 40, 'role' => 'main', 'readiness_status' => 'ready', 'sources' => array( array( 'library_version_id' => $id, 'readiness_status' => 'ready' ) ) ) );
}
$base = 'https://example.test/subsite/library/';
$GLOBALS['presenter_base'] = $base;

// Deliberately execute before the optional core/navigation doubles are declared.
$missing = material_fixture( array( stored_start() ) );
$missing->reader_url = $base . 'reader/11';
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $missing, 5, $base, array() );
assert_presenter( '' === $missing->reader_url && 'needs_review' === $missing->reading_start_status, 'Missing selection service must fail closed for a nonempty stored assignment.' );
assert_presenter( '' === $missing->document_choices[0]['versions'][0]['reader_url'] && '' === $missing->document_choices[0]['versions'][1]->reader_url, 'Missing canonical decoder blocks potential assigned choice readers generically.' );
assert_presenter( '/downloads/material/40' === $missing->download_url && '/downloads/12' === $missing->document_choices[0]['versions'][1]->download_url, 'Missing selection service must not change download access.' );
$empty = material_fixture(); $empty->reader_url = $base . 'reader/11';
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $empty, 5, $base, array() );
assert_presenter( $base . 'reader/11' === $empty->reader_url, 'An old unassigned material remains readable without the optional service.' );

if ( ! class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
	final class IARF_LMS_Resource_Reading_Start_Service {
		public static array $calls = array();
		public static array $responses = array();
		public static function decode( $stored ) {
			if ( null === $stored || '' === $stored ) { return array(); }
			if ( is_string( $stored ) ) { $stored = json_decode( $stored, true ); }
			return is_array( $stored ) ? $stored : new WP_Error( 'corrupt' );
		}
		public static function hydrate_for_version( $starts, int $id, int $course = 0 ) {
			self::$calls[] = array( $id, $course );
			foreach ( $starts as $entry ) {
				if ( $entry['version_id'] === $id ) { return self::$responses[$id] ?? new WP_Error( 'unavailable' ); }
			}
			return array( 'status' => 'whole_document', 'reader_path' => null, 'label' => '', 'review_required' => false );
		}
		public static function encode( array $entries ): string { return json_encode( $entries ); }
	}
}
if ( ! class_exists( 'Free_Library_Version_Navigation_Service' ) ) {
	final class Free_Library_Version_Navigation_Service {
		public static array $calls = array();
		public static array $responses = array();
		public function read( int $id, int $course = 0 ) {
			self::$calls[] = array( $id, $course );
			return self::$responses[$id] ?? new WP_Error( 'denied' );
		}
	}
}
function reset_presenter(): void {
	IARF_LMS_Resource_Reading_Start_Service::$calls = array();
	IARF_LMS_Resource_Reading_Start_Service::$responses = array( 11 => array( 'status' => 'assigned', 'reader_path' => '/subsite/library/reader/11?reader_page=8', 'label' => 'Chapter eight', 'review_required' => false ) );
	Free_Library_Version_Navigation_Service::$calls = array();
	Free_Library_Version_Navigation_Service::$responses = array();
}

reset_presenter();
$stored = json_encode( array( stored_start() ) );
$material = material_fixture( $stored ); $material->reader_url = $base . 'reader/11';
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks() );
$pdf = $material->document_choices[0]['versions'][0];
assert_presenter( $base . 'reader/11?reader_page=8' === $pdf['reader_url'] && 'assigned' === $pdf['reading_start_status'] && 'Chapter eight' === $pdf['reading_start_label'], 'Exact choice version receives its assigned chapter and label.' );
assert_presenter( $base . 'reader/12' === $material->document_choices[0]['versions'][1]->reader_url && ! isset( $material->document_choices[0]['versions'][1]->reading_start_status ), 'A second format never inherits the first reading start.' );
assert_presenter( $base . 'reader/11?reader_page=8' === $material->reader_url, 'Bare reader gets the same exact-version reading start.' );
assert_presenter( '/downloads/11' === $pdf['download_url'] && true === $material->download_available, 'Assignment leaves download links and availability unchanged.' );
assert_presenter( $stored === $material->reading_starts && false === strpos( IARF_LMS_Resource_Reading_Start_Service::encode( json_decode( $material->reading_starts, true ) ), 'reader_path' ), 'Hydration neither mutates canonical storage nor puts URLs into encoded assignments.' );
assert_presenter( array() === Free_Library_Version_Navigation_Service::$calls, 'An existing published bare reader is not replaced by a raw-source preview.' );
assert_presenter( in_array( array( 11, 5 ), IARF_LMS_Resource_Reading_Start_Service::$calls, true ), 'Fresh hydration receives the explicit course authority.' );

foreach ( array( new WP_Error( 'denied' ), array( 'status' => 'needs_review', 'reader_path' => null, 'label' => 'Chapter eight', 'review_required' => true ) ) as $failure ) {
	reset_presenter(); IARF_LMS_Resource_Reading_Start_Service::$responses[11] = $failure;
	$material = material_fixture( array( stored_start() ) ); $material->reader_url = $base . 'reader/11';
	IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, array() );
	assert_presenter( '' === $material->reader_url && 'needs_review' === $material->reading_start_status && true === $material->reading_start_review_required, 'A missing/stale assignment never silently opens at the beginning.' );
	assert_presenter( '' === $material->document_choices[0]['versions'][0]['reader_url'] && '/downloads/11' === $material->document_choices[0]['versions'][0]['download_url'], 'A denied assignment clears only its reader link.' );
	assert_presenter( $base . 'reader/12' === $material->document_choices[0]['versions'][1]->reader_url, 'A failed assignment does not block a different unassigned format.' );
}
reset_presenter(); IARF_LMS_Resource_Reading_Start_Service::$responses[11]['review_required'] = true;
$material = material_fixture( array( stored_start() ) );
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, array() );
assert_presenter( true === $material->document_choices[0]['versions'][0]['reading_start_review_required'] && '' !== $material->document_choices[0]['versions'][0]['reader_url'], 'Cosmetic TOC review preserves the freshly approved target.' );
reset_presenter(); $material = material_fixture( '{broken' ); $material->reader_url = $base . 'reader/11';
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks() );
assert_presenter( '' === $material->reader_url && '' === $material->document_choices[0]['versions'][1]->reader_url && '' === $material->reading_start_label, 'Corrupt canonical storage generically blocks all potential assigned reader targets.' );
assert_presenter( '/downloads/material/40' === $material->download_url && '{broken' === $material->reading_starts && array() === Free_Library_Version_Navigation_Service::$calls, 'Corrupt assignment handling preserves stored bytes/downloads and does not authorize guessed previews.' );

foreach ( array( '//evil.test/subsite/library/reader/11', 'https://evil.test/subsite/library/reader/11', 'https://example.test/subsite/library/reader/11', '/wp-admin/reader/11', '/subsite/subsite/library/reader/11', '/subsite/library/reader/12', '/subsite/library/reader/11/other', "/subsite/library/reader/11\n", '/subsite/library\\reader/11' ) as $unsafe_path ) {
	reset_presenter(); IARF_LMS_Resource_Reading_Start_Service::$responses[11]['reader_path'] = $unsafe_path;
	$material = material_fixture( array( stored_start() ) ); $material->reader_url = $base . 'reader/11';
	IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, array() );
	assert_presenter( '' === $material->reader_url && 'needs_review' === $material->reading_start_status, 'Reject an unsafe, foreign, private or mismatched service reader path.' );
}
reset_presenter(); $port_base = 'https://example.test:8443/subsite/library/';
$material = material_fixture( array( stored_start() ) ); $material->reader_url = $port_base . 'reader/11';
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $port_base, array() );
assert_presenter( 'https://example.test:8443/subsite/library/reader/11?reader_page=8' === $material->reader_url, 'Preserve base origin/port and append the subsite path exactly once.' );

reset_presenter(); $material = material_fixture(); $material->file_version_id = 11;
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks( 0 ) );
assert_presenter( ! isset( $material->reader_url ) && array() === Free_Library_Version_Navigation_Service::$calls, 'No canonical main source means no draft preview, even with a legacy flat mirror.' );
reset_presenter(); $material = material_fixture();
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks() );
assert_presenter( ! isset( $material->reader_url ) && array( array( 11, 5 ) ) === Free_Library_Version_Navigation_Service::$calls, 'Library denial never invents a stage reader URL.' );
reset_presenter(); Free_Library_Version_Navigation_Service::$responses[11] = array( 'format' => 'pdf', 'reader_path' => '/subsite/library/reader/11?lms_course_id=5&view=working_draft' );
$material = material_fixture();
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks() );
assert_presenter( $base . 'reader/11?lms_course_id=5&view=working_draft' === $material->reader_url && 'pdf' === $material->reader_format, 'Authorized working preview preserves Library course/view query parameters.' );
assert_presenter( 0 === $material->library_item_id && ! isset( $material->authors ) && ! isset( $material->library_version_id ), 'A draft preview does not fabricate catalogue metadata or persisted pointers.' );
reset_presenter(); Free_Library_Version_Navigation_Service::$responses[11] = array( 'format' => 'pdf', 'reader_path' => '/subsite/library/reader/11?lms_course_id=5&view=working_draft' );
IARF_LMS_Resource_Reading_Start_Service::$responses[11]['reader_path'] .= '&lms_course_id=5&view=working_draft';
$material = material_fixture( array( stored_start() ) );
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks() );
assert_presenter( $base . 'reader/11?reader_page=8&lms_course_id=5&view=working_draft' === $material->reader_url, 'Assigned working preview retains both exact target and fresh working grant.' );
reset_presenter(); IARF_LMS_Resource_Reading_Start_Service::$responses[101] = array( 'status' => 'assigned', 'reader_path' => '/subsite/library/reader/101?reader_page=8', 'label' => 'Published chapter', 'review_required' => false );
$material = material_fixture( array( stored_start( 101 ) ) ); $material->reader_url = $base . 'reader/101';
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks( 11 ) );
assert_presenter( $base . 'reader/101?reader_page=8' === $material->reader_url && array() === Free_Library_Version_Navigation_Service::$calls, 'Published bare mapping remains on delivery version instead of reverting to its stage source.' );
foreach ( array( '/wp-admin/reader/11', '//evil.test/reader/11' ) as $path ) {
	reset_presenter(); Free_Library_Version_Navigation_Service::$responses[11] = array( 'format' => 'pdf', 'reader_path' => $path );
	$material = material_fixture(); IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, $base, source_tracks() );
	assert_presenter( ! isset( $material->reader_url ), 'An authorized navigation response still needs a valid Library reader pathname.' );
}

// Integration uses the actual reader service with a bounded published-version database double.
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-reader-service.php';
$wpdb = new class {
	public string $prefix = 'wp_'; public string $last_error = ''; public int $reads = 0;
	public function prepare( $query, $ids ): string { return $query; }
	public function get_results( $query ): array {
		++$this->reads;
		return array( (object) array( 'id' => 101, 'item_id' => 80, 'source_version_id' => 11, 'source_type' => 'local_file', 'file_type' => 'pdf', 'original_filename' => 'book.pdf' ) );
	}
};
reset_presenter(); Free_Library_Version_Navigation_Service::$responses[11] = array( 'format' => 'pdf', 'reader_path' => '/subsite/library/reader/11?lms_course_id=5&view=working_draft' );
$course = (object) array( 'id' => 5, 'capabilities' => array( 'can_view_content' => true, 'can_manage_course' => true ), 'course_materials' => array( material_fixture() ), 'media_tracks' => source_tracks() );
IARF_LMS_Resource_Reader_Service::enrich_course( $course );
assert_presenter( $base . 'reader/11?lms_course_id=5&view=working_draft' === $course->course_materials[0]->reader_url && 0 === $wpdb->reads, 'Reader integrates authorized draft preview in its no-primary-item branch.' );
$before = count( Free_Library_Version_Navigation_Service::$calls );
$course->capabilities['can_view_content'] = false;
IARF_LMS_Resource_Reader_Service::enrich_course( $course );
assert_presenter( ! isset( $course->course_materials[0]->reader_url ) && $before === count( Free_Library_Version_Navigation_Service::$calls ), 'Outer content denial prevents preview/resource metadata enrichment.' );
$course->capabilities = array( 'can_view_content' => true, 'can_translate' => true );
IARF_LMS_Resource_Reader_Service::enrich_course( $course );
assert_presenter( $before === count( Free_Library_Version_Navigation_Service::$calls ), 'Translator redaction remains an early return.' );
reset_presenter(); IARF_LMS_Resource_Reading_Start_Service::$responses[101] = array( 'status' => 'assigned', 'reader_path' => '/subsite/library/reader/101?reader_page=8', 'label' => 'Published chapter', 'review_required' => false );
$material = material_fixture( array( stored_start( 101 ) ) ); $material->library_item_id = 80;
$course = (object) array( 'id' => 5, 'capabilities' => array( 'can_view_content' => true ), 'course_materials' => array( $material ), 'media_tracks' => source_tracks() );
IARF_LMS_Resource_Reader_Service::enrich_course( $course );
assert_presenter( $base . 'reader/101?reader_page=8' === $course->course_materials[0]->reader_url && 1 === $wpdb->reads && array() === Free_Library_Version_Navigation_Service::$calls, 'Reader integrates assigned start after exact published-copy resolution.' );

fwrite( STDOUT, 'Passed ' . $checks . " reading-start presenter checks (standalone doubles; no native or browser claims).\n" );
