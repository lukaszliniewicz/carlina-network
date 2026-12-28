<?php
/**
 * Course deletion and the optional text tables (P2, packet B2).
 *
 * The deletion service is loaded without its require of the real lifecycle
 * transaction so that a stub can state what the delete transaction admitted.
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = [] ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function do_action( ...$args ) { $GLOBALS['sd_actions'][] = $args[0]; }

function sd_assert( $condition, $message ) {
	if ( ! $condition ) { fwrite( STDERR, "LMS course structure deletion test failed: {$message}\n" ); exit( 1 ); }
}

class IARF_LMS_Course_Lifecycle_Transaction {
	public static $structure = true;
	public static $sections = false;
	public static $log = [];
	public function __construct( $database ) {}
	public function start( $operation ) { self::$log[] = 'start:' . $operation; return true; }
	public function commit() { self::$log[] = 'commit'; return true; }
	public function rollback() { self::$log[] = 'rollback'; return true; }
	public function learning_schema_ready() { return false; }
	public function structure_schema_ready() { return self::$structure; }
	public function sections_schema_ready() { return self::$sections; }
}

class SD_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $deleted = [];
	public $translation_table = false;
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$i = 0;
		return preg_replace_callback( '/%[dsi]/', static function ( $m ) use ( &$i, $args ) { $v = $args[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'"; }, $query );
	}
	public function get_row( $sql ) { return (object) [ 'id' => 5, 'published_revision_id' => 0, 'status' => 'draft', 'publication_state' => 'working' ]; }
	public function get_results( $sql ) { return []; }
	public function get_col( $sql ) {
		if ( false !== strpos( $sql, 'iarf_lms_sections' ) && false !== strpos( $sql, 'course_id = 5' ) ) return [ 8, 9 ];
		return [];
	}
	public function get_var( $sql ) {
		if ( 0 !== strpos( $sql, 'SHOW TABLES' ) ) return '0';
		return $this->translation_table && false !== strpos( $sql, 'wp_iarf_lms_page_translations' ) ? 'wp_iarf_lms_page_translations' : null;
	}
	public function query( $sql ) { throw new RuntimeException( 'Unexpected query: ' . $sql ); }
	public function delete( $table, $where ) { $this->deleted[] = [ $table, $where ]; return 1; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-structure-schema.php';
$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-deletion-service.php' );
$source = preg_replace( '/^<\?php\s*/', '', $source );
$source = str_replace( "require_once __DIR__ . '/class-course-lifecycle-transaction.php';", '', $source, $replaced );
sd_assert( 1 === $replaced, 'service no longer requires the lifecycle transaction in the expected form' );
eval( $source );

function sd_run( bool $structure, bool $translations = false, bool $sections = false ) {
	IARF_LMS_Course_Lifecycle_Transaction::$structure = $structure;
	IARF_LMS_Course_Lifecycle_Transaction::$sections  = $sections;
	IARF_LMS_Course_Lifecycle_Transaction::$log = [];
	$GLOBALS['wpdb'] = new SD_DB();
	$GLOBALS['wpdb']->translation_table = $translations;
	$GLOBALS['sd_section_tables'] = $sections;
	IARF_LMS_Course_Structure_Schema::reset_cache();
	$GLOBALS['sd_actions'] = [];
	$result = ( new IARF_LMS_Course_Deletion_Service() )->delete( 5 );
	sd_assert( true === $result, 'deletion failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
	return array_column( $GLOBALS['wpdb']->deleted, 0 );
}

$tables = sd_run( true );
sd_assert( in_array( 'wp_iarf_lms_pages', $tables, true ) && in_array( 'wp_iarf_lms_page_versions', $tables, true ), 'admitted text tables were not cleared: ' . implode( ',', $tables ) );
foreach ( $GLOBALS['wpdb']->deleted as $row ) {
	if ( in_array( $row[0], [ 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions' ], true ) ) sd_assert( [ 'course_id' => 5 ] === $row[1], 'text rows not scoped by course_id' );
}
sd_assert( array_search( 'wp_iarf_lms_pages', $tables, true ) < array_search( 'wp_iarf_lms_syllabus', $tables, true ), 'texts must go before the syllabus' );
sd_assert( 'wp_iarf_lms_courses' === end( $tables ), 'course row must go last' );
sd_assert( [ 'start:delete', 'commit' ] === IARF_LMS_Course_Lifecycle_Transaction::$log && [ 'iarf_lms_course_deleted' ] === $GLOBALS['sd_actions'], 'transaction or hook sequence changed' );

// A version-2 site also clears its text translations, in the same optional set.
$with_translations = sd_run( true, true );
sd_assert( in_array( 'wp_iarf_lms_page_translations', $with_translations, true ), 'admitted translation table was not cleared' );
sd_assert( array_search( 'wp_iarf_lms_page_versions', $with_translations, true ) < array_search( 'wp_iarf_lms_page_translations', $with_translations, true ) && array_search( 'wp_iarf_lms_page_translations', $with_translations, true ) < array_search( 'wp_iarf_lms_syllabus', $with_translations, true ), 'translations must go after the text tables and before the syllabus' );

$baseline = sd_run( false, true );
sd_assert( ! in_array( 'wp_iarf_lms_pages', $baseline, true ) && ! in_array( 'wp_iarf_lms_page_versions', $baseline, true ) && ! in_array( 'wp_iarf_lms_page_translations', $baseline, true ), 'text tables touched when not admitted' );
sd_assert( array_values( array_diff( $with_translations, [ 'wp_iarf_lms_page_versions', 'wp_iarf_lms_pages', 'wp_iarf_lms_page_translations' ] ) ) === $baseline, 'other deletions changed' );

// A version-3 site also clears its sections, settings and heading translations.
$with_sections = sd_run( true, true, true );
sd_assert( in_array( 'wp_iarf_lms_sections', $with_sections, true ) && in_array( 'wp_iarf_lms_unit_settings', $with_sections, true ), 'admitted section tables were not cleared: ' . implode( ',', $with_sections ) );
foreach ( $GLOBALS['wpdb']->deleted as $row ) {
	if ( in_array( $row[0], [ 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings' ], true ) ) sd_assert( [ 'course_id' => 5 ] === $row[1], 'section rows not scoped by course_id' );
	if ( 'wp_iarf_lms_section_translations' === $row[0] ) sd_assert( in_array( $row[1], [ [ 'section_id' => 8 ], [ 'section_id' => 9 ] ], true ), 'heading translations not scoped to the course sections: ' . json_encode( $row[1] ) );
}
sd_assert( 2 === count( array_filter( $GLOBALS['wpdb']->deleted, static fn( $row ) => 'wp_iarf_lms_section_translations' === $row[0] ) ), 'every course section should have its heading translations cleared' );
sd_assert( array_search( 'wp_iarf_lms_section_translations', $with_sections, true ) < array_search( 'wp_iarf_lms_sections', $with_sections, true ) && array_search( 'wp_iarf_lms_unit_settings', $with_sections, true ) < array_search( 'wp_iarf_lms_syllabus', $with_sections, true ), 'section rows must go before the syllabus and after their translations' );
$sections_only = sd_run( false, false, true );
sd_assert( in_array( 'wp_iarf_lms_sections', $sections_only, true ) && ! in_array( 'wp_iarf_lms_pages', $sections_only, true ), 'the section set is not independent of the text tables' );
$without_sections = sd_run( true, true, false );
sd_assert( ! in_array( 'wp_iarf_lms_sections', $without_sections, true ) && ! in_array( 'wp_iarf_lms_unit_settings', $without_sections, true ) && ! in_array( 'wp_iarf_lms_section_translations', $without_sections, true ), 'section tables touched when not admitted' );
sd_assert( $with_translations === $without_sections, 'a version-2 delete differs once the section set exists in code' );

echo "LMS course structure deletion test passed.\n";
