<?php
/**
 * Share links: the real published reads and download grants they open.
 *
 * Exercises the real API course read, page service, course download targets,
 * download controller, and the security policy pipeline over an in-memory
 * $wpdb fake. Only WordPress functions and unrelated services are stubbed.
 */

declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'ARRAY_N' ) ) define( 'ARRAY_N', 'ARRAY_N' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['share_test_options'] = array(
	'iarf_lms_share_links_enabled'                  => '1',
	'iarf_lms_share_links_schema_version'           => '1',
	'iarf_lms_localization_migration_pending'       => '0',
	'iarf_lms_db_version'                           => '1.14.0',
	'iarf_lms_localized_public_reads_enabled'       => '1',
	'iarf_lms_course_structure_enabled'             => '1',
	'iarf_lms_course_structure_canary_course_ids'   => array( 42 ),
	'iarf_lms_localized_public_canary_course_ids'   => array(),
	'iarf_lms_catalogue_group_overrides'            => array(),
	'iarf_lms_recording_plan_default'               => 'unspecified',
);
$GLOBALS['share_test_user']       = 0;
$GLOBALS['share_test_checks']     = 0;
$GLOBALS['share_test_rest_server'] = null;

function share_check( bool $condition, string $message ): void {
	++$GLOBALS['share_test_checks'];
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
}

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
	public function add_data( $data ) { $this->data = array_merge( $this->data, (array) $data ); }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'default' ) { return $text; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( $value ) { return strtolower( trim( preg_replace( '/[^a-z0-9]+/', '-', (string) $value ), '-' ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_unslash( $value ) { return $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function wp_list_pluck( $list, $field ) {
	$values = array();
	foreach ( (array) $list as $row ) $values[] = is_object( $row ) ? ( $row->{$field} ?? null ) : ( $row[ $field ] ?? null );
	return $values;
}
function get_option( $name, $default = false ) { return $GLOBALS['share_test_options'][ $name ] ?? $default; }
function get_current_user_id() { return (int) $GLOBALS['share_test_user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can( $user, $capability ) { return 1 === (int) $user && 'manage_options' === $capability; }
function current_user_can( $capability ) { return false; }
function get_user_meta() { return ''; }
function iarf_user_is_approved( $user_id ) { return (int) $user_id > 0; }
function wp_salt( $scheme = 'auth' ) { return 'share-reads-test-' . $scheme; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
function esc_url_raw( $url, $protocols = null ) { return trim( (string) $url ); }
function add_query_arg( $key, $value = null, $url = null ) {
	if ( is_array( $key ) ) { $args = $key; $url = (string) $value; } else { $args = array( $key => $value ); $url = (string) $url; }
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
}
function wp_create_nonce( $action = -1 ) { return 'testnonce'; }
function get_the_title() { return ''; }
function do_action( $hook, ...$args ) {}
function free_library_get_catalogue_url() { return 'https://library.test/catalogue'; }
function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); }
function rest_get_server() { return $GLOBALS['share_test_rest_server']; }

class WP_REST_Response {
	public array $headers = array();
	public function __construct( public $data = null, public int $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
	public function header( $key, $value ) { $this->headers[ (string) $key ] = (string) $value; }
}

class WP_REST_Request implements ArrayAccess {
	private string $method;
	private array $params;
	private array $url_params = array();
	private bool $url_params_set = false;
	private array $query_params = array();
	public function __construct( $method = 'GET', $params_or_route = array() ) {
		$this->method = strtoupper( (string) $method );
		if ( is_string( $params_or_route ) ) { $this->params = array(); } else { $this->params = (array) $params_or_route; }
	}
	public function get_method() { return $this->method; }
	public function get_param( $key ) {
		$key = (string) $key;
		return $this->params[ $key ] ?? ( array_key_exists( $key, $this->url_params ) ? $this->url_params[ $key ] : ( $this->query_params[ $key ] ?? null ) );
	}
	public function get_url_params() { return $this->url_params_set ? $this->url_params : $this->params; }
	public function set_url_params( $params ) { $this->url_params = (array) $params; $this->url_params_set = true; }
	public function set_query_params( $params ) { $this->query_params = (array) $params; }
	public function get_query_params() { return $this->query_params; }
	public function offsetExists( mixed $offset ): bool { return null !== $this->get_param( $offset ); }
	public function offsetGet( mixed $offset ): mixed { return $this->get_param( $offset ); }
	public function offsetSet( mixed $offset, mixed $value ): void { $this->params[ (string) $offset ] = $value; }
	public function offsetUnset( mixed $offset ): void { unset( $this->params[ (string) $offset ] ); }
}
class WP_REST_Server { public const READABLE = 'GET'; }
final class Share_Test_REST_Server {
	public array $routes = array();
	public function get_routes() { return $this->routes; }
}
/* Unrelated services kept as finite stubs; the reads under test stay real. */
final class IARF_LMS_Enrollment_Service {}
final class IARF_LMS_Zoom_Service {}
final class IARF_LMS_Library_Sync_Service {}
final class IARF_LMS_Course_Staff_Repository {
	public static function begin_read_scope() {}
	public static function end_read_scope() {}
	public function is_available() { return false; }
	public function get( $course_id, $user_id, $fresh = false, $lock = false ) { return null; }
}
final class IARF_LMS_Contributor_Service {
	public static function public_roles() { return array( 'instructor', 'speaker' ); }
	public function get_for_course( $course_id ) { return array( 'contributors' => array(), 'organisers' => array() ); }
	public function get_for_syllabus_ids( $course_id, $ids ) { return array(); }
	public function attach_to_course( $course, $user_id, $relationships = null ) { $course->contributors = array(); $course->organisers = array(); return $course; }
	public function attach_to_courses( $courses, $user_id = 0 ) { return (array) $courses; }
}
final class IARF_LMS_Learning_Audit_Service {
	public static function record( ...$args ) { return true; }
}
final class IARF_LMS_Publication_Service {
	public static array $snapshots = array();
	public function get_published_snapshot( $course_id ) { return self::$snapshots[ (int) $course_id ] ?? null; }
	public function get_active_candidate_revision_id( $course_id ) { return 0; }
}
final class IARF_LMS_Translation_Invitation_Service {
	const CAPABILITY_TARGET_TRANSLATION = 'target_translation';
	const CAPABILITY_SOURCE_SUBTITLES = 'source_subtitles';
	public function granted_languages_for_user( $course_id, $user_id ) { return array(); }
	public function capabilities_for_user( $course_id, $language, $user_id ) { return array(); }
}

final class Share_Reads_WPDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	public array $course = array();
	public array $enrollments = array();
	public array $share_links = array();
	public array $versions = array();
	public array $page_versions = array();
	public array $tables = array( 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions' );

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$index = 0;
		return (string) preg_replace_callback( '/%[dsi]/', function ( $match ) use ( &$index, $args ) {
			$value = $args[ $index++ ] ?? '';
			return '%d' === $match[0] ? (string) (int) $value : ( '%i' === $match[0] ? '`' . str_replace( '`', '``', (string) $value ) . '`' : "'" . str_replace( "'", "''", (string) $value ) . "'" );
		}, (string) $query );
	}
	private function row( array $row, $output ) { return ARRAY_A === $output ? $row : (object) $row; }
	private function rows( array $rows, $output ) { return array_map( fn( $row ) => $this->row( (array) $row, $output ), array_values( $rows ) ); }
	private function enrollment( $course_id, $user_id ) { return $this->enrollments[ (int) $course_id . ':' . (int) $user_id ] ?? null; }
	public function get_var( $query ) {
		$this->last_error = '';
		$q = (string) $query;
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $q, $m ) ) return in_array( $m[1], $this->tables, true ) ? $m[1] : null;
		if ( false !== stripos( $q, 'SHOW COLUMNS FROM' ) ) return null;
		if ( false !== stripos( $q, 'iarf_content_languages' ) && false !== stripos( $q, 'is_default' ) ) return 'en';
		if ( false !== stripos( $q, 'iarf_lms_enrollment' ) && false !== stripos( $q, 'COUNT(*)' ) ) {
			preg_match( '/course_id\s*=\s*(\d+)/', $q, $m );
			$count = 0;
			foreach ( $this->enrollments as $key => $status ) if ( (int) $key === (int) $m[1] && in_array( $status, array( 'active', 'completed' ), true ) ) ++$count;
			return (string) $count;
		}
		if ( false !== stripos( $q, 'iarf_lms_enrollment' ) ) {
			preg_match( '/course_id\s*=\s*(\d+)/', $q, $cm );
			preg_match( '/user_id\s*=\s*(\d+)/', $q, $um );
			$status = $this->enrollment( (int) ( $cm[1] ?? 0 ), (int) ( $um[1] ?? 0 ) );
			return false !== stripos( $q, 'SELECT progress' ) ? ( null === $status ? null : '[]' ) : ( null === $status ? '' : (string) $status );
		}
		return preg_match( '/SELECT content_revision FROM .*iarf_lms_courses WHERE id = (\d+)/i', $q, $m ) && (int) $m[1] === (int) ( $this->course['id'] ?? 0 ) ? (string) $this->course['content_revision'] : null;
	}
	public function get_row( $query, $output = OBJECT ) {
		$this->last_error = '';
		$q = (string) $query;
		if ( preg_match( '/FROM\s+`?wp_iarf_lms_courses`?\s+WHERE\s+id\s*=\s*(\d+)/i', $q, $m ) ) {
			if ( empty( $this->course ) || (int) $m[1] !== (int) $this->course['id'] ) return null;
			$row = $this->course;
			if ( preg_match( '/SELECT\s+(.+?)\s+FROM/i', $q, $s ) && '*' !== trim( $s[1] ) ) $row = array_intersect_key( $row, array_flip( array_map( 'trim', explode( ',', $s[1] ) ) ) );
			return $this->row( $row, $output );
		}
		if ( false !== stripos( $q, 'iarf_lms_enrollment' ) ) {
			preg_match( '/course_id\s*=\s*(\d+)/', $q, $cm );
			preg_match( '/user_id\s*=\s*(\d+)/', $q, $um );
			$status = $this->enrollment( (int) ( $cm[1] ?? 0 ), (int) ( $um[1] ?? 0 ) );
			if ( null === $status ) return null;
			return $this->row( array( 'course_id' => (int) ( $cm[1] ?? 0 ), 'user_id' => (int) ( $um[1] ?? 0 ), 'status' => $status, 'progress' => '[]' ), $output );
		}
		if ( false !== stripos( $q, 'iarf_lms_page_versions' ) ) {
			if ( preg_match( "/course_id\s*=\s*(\d+)\s+AND\s+page_id\s*=\s*(\d+)\s+AND\s+language_code\s*=\s*'([^']*)'\s+AND\s+body_hash\s*=\s*'([^']*)'/i", $q, $m ) ) {
				$key = $m[1] . ':' . $m[2] . ':' . $m[3] . ':' . $m[4];
				return isset( $this->page_versions[ $key ] ) ? $this->row( $this->page_versions[ $key ], $output ) : null;
			}
			return null;
		}
		return null;
	}
	public function get_results( $query, $output = OBJECT ) {
		$this->last_error = '';
		$q = (string) $query;
		if ( false !== stripos( $q, 'iarf_lms_share_links' ) && false !== stripos( $q, 'selector IN' ) ) {
			preg_match( '/selector IN \(([^)]+)\)/i', $q, $m );
			preg_match_all( "/'([^']+)'/", (string) ( $m[1] ?? '' ), $sm );
			$after = preg_match( "/expires_at > '([^']+)'/i", $q, $tm ) ? $tm[1] : '';
			$rows = array();
			foreach ( $this->share_links as $row ) {
				if ( in_array( $row['selector'], $sm[1], true ) && empty( $row['revoked_at'] ) && ( '' === $after || strcmp( (string) $row['expires_at'], $after ) > 0 ) ) $rows[] = $row;
			}
			return $this->rows( $rows, $output );
		}
		if ( false !== stripos( $q, 'free_library_item_versions' ) && false !== stripos( $q, 'INNER JOIN' ) ) {
			preg_match( '/v\.item_id IN \(([^)]+)\)/i', $q, $m );
			$item_ids = array_map( 'intval', explode( ',', (string) ( $m[1] ?? '' ) ) );
			$rows = array();
			foreach ( $this->versions as $row ) if ( (int) ( $row['item_id'] ?? 0 ) > 0 && in_array( (int) $row['item_id'], $item_ids, true ) ) $rows[] = array_intersect_key( $row, array_flip( array( 'id', 'item_id', 'source_version_id', 'source_type', 'file_type', 'original_filename' ) ) );
			return $this->rows( $rows, $output );
		}
		if ( false !== stripos( $q, 'free_library_item_versions' ) && preg_match( '/WHERE id IN \(([^)]+)\)/i', $q, $m ) ) {
			$rows = array();
			foreach ( array_map( 'intval', explode( ',', $m[1] ) ) as $id ) if ( isset( $this->versions[ $id ] ) ) $rows[] = $this->versions[ $id ];
			return $this->rows( $rows, $output );
		}
		return array();
	}
	public function get_col( $query ) {
		$q = (string) $query;
		if ( false !== stripos( $q, 'contributors' ) || false !== stripos( $q, 'free_library_authors' ) ) return array();
		$rows = $this->get_results( $q, ARRAY_A );
		return array_map( static fn( $row ) => current( $row ), $rows );
	}
	public function query( $query ) { $this->last_error = ''; return 1; }
	public function insert( $table, $row ) { $this->insert_id = 1; return 1; }
	public function update( ...$args ) { return 1; }
	public function delete( ...$args ) { return 1; }
}

$root = dirname( __DIR__ );
$inc  = $root . '/wp-content/plugins/iarf-network/inc/';
foreach ( array(
	'class-database-transaction-control.php', 'services/class-session-cookie-rule.php',
	'security/class-policy-action.php', 'security/class-access-context.php', 'security/class-resource-reference.php',
	'security/class-policy-decision.php', 'security/class-policy-kernel.php',
	'security/class-service-authentication-context.php', 'security/class-policy-repository.php',
	'lms/services/class-permalink-service.php', 'lms/services/class-access-policy.php',
	'lms/services/class-share-link-schema.php', 'lms/services/class-share-grant.php',
	'lms/services/class-share-access.php', 'lms/services/class-share-link-service.php',
	'lms/services/class-syllabus-contract.php', 'lms/services/class-localization-service.php',
	'lms/services/class-page-service.php', 'lms/services/class-course-service.php',
	'lms/api/class-lms-api-controller.php',
) as $file ) require_once $inc . $file;

$wpdb = new Share_Reads_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['share_test_rest_server'] = new Share_Test_REST_Server();
$course_id = 42;
/* Fixture markers: unique per field, entity, translation and track surface. */
$mk_count = 0;
$mk = static function ( string $name ) use ( &$mk_count ): string { return 'MKR_' . strtoupper( $name ) . '_' . ( ++$mk_count ) . '_Z'; };
$groups = array( 'A' => array(), 'A1' => array(), 'B' => array(), 'CW' => array() );
$add_group = static function ( string $group, string $marker ) use ( &$groups ): void { $groups[ $group ][] = $marker; };
$group_of_syllabus = static fn( int $id ): string => 10 === $id ? 'A' : ( 11 === $id ? 'A1' : 'B' );
$zoom_markers = $raw_track_markers = $timeline_markers = $version_filenames = $session_markers = $attachment_markers = $german_markers = array();
$public_tracks = array( 'A' => array(), 'A1' => array(), 'B' => array(), 'CW' => array() );
$strip_fields = array_values( array_diff( IARF_LMS_Unit_Progression::STRIP_FIELDS, array( 'attachments' ) ) );
if ( ! in_array( 'description', $strip_fields, true ) ) $strip_fields[] = 'description';
/* Published live course; every session, slot and attachment gets unique markers. */
$session_defs = array(
	10 => array( 'key' => 'SA', 'title' => 'Session A', 'parent' => 0, 'sort' => 0 ), 11 => array( 'key' => 'S1', 'title' => 'Slot A1', 'parent' => 10, 'sort' => 0 ),
	20 => array( 'key' => 'SB', 'title' => 'Session B', 'parent' => 0, 'sort' => 1 ),
); // id => published session/slot fixture.
$syllabus_rows = array();
foreach ( $session_defs as $id => $def ) {
	$group = $group_of_syllabus( $id );
	$row = array(
		'id' => $id, 'course_id' => $course_id, 'parent_id' => $def['parent'], 'slug' => 'session-' . $id,
		'title' => $def['title'], 'description' => '', 'sort_order' => $def['sort'], 'calendar_event_id' => 0,
		'zoom_mode' => 'manual', 'start_date' => '2026-09-01 10:00:00', 'duration_minutes' => 60,
		'publish_to_calendar' => 0, 'reminder_sent' => 0, 'image_attachment_id' => 0, 'image_thumbnail_path' => '',
		'image_position_x' => 50, 'image_position_y' => 50, 'image_fit' => null, 'header_layout' => null,
		'library_sync_mode' => 'owned', 'recording_plan' => 'inherit',
	);
	foreach ( $strip_fields as $field ) {
		$marker = $mk( 'SYL_' . $id . '_' . $field );
		$row[ $field ] = $marker;
		$session_markers[ $id ][ $field ] = $marker;
		$add_group( $group, $marker );
		if ( in_array( $field, IARF_LMS_Share_Grant::LIVE_FIELDS, true ) ) $zoom_markers[] = $marker;
	}
	$syllabus_rows[] = $row;
}
$zoom_markers = array_values( array_unique( $zoom_markers ) );
$attachment_defs = array(
	20 => array( 'key' => 'ATTA', 'syllabus' => 10, 'library_item' => 501, 'version' => 1301, 'title' => 'Material A' ), 12 => array( 'key' => 'ATT1', 'syllabus' => 11, 'library_item' => 504, 'version' => 1311, 'title' => 'Material A1' ),
	10 => array( 'key' => 'ATTB', 'syllabus' => 20, 'library_item' => 502, 'version' => 1321, 'title' => 'Material B' ), 40 => array( 'key' => 'ATCW', 'syllabus' => 0, 'library_item' => 503, 'version' => 1331, 'title' => 'Material CW' ),
); // Attachment A id 20 collides with session B; attachment B id 10 collides with session A.
$attachment_rows = array();
foreach ( $attachment_defs as $id => $def ) {
	$group = 0 === $def['syllabus'] ? 'CW' : $group_of_syllabus( $def['syllabus'] );
	$row = array(
		'id' => $id, 'course_id' => $course_id, 'syllabus_id' => $def['syllabus'], 'library_item_id' => $def['library_item'],
		'library_sync_mode' => 'owned', 'url' => '', 'custom_title' => $def['title'], 'title' => $def['title'],
		'description' => '', 'sort_order' => 0, 'context' => 'resource', 'document_options' => null,
	);
	foreach ( array( 'description', 'url', 'gdrive_file_id', 'is_encrypted', 'original_filename', 'file_version_id', 'youtube_id', 'media_url', 'subtitle_url', 'subtitle_version_id', 'subtitle_filename', 'subtitle_gdrive_id', 'subtitle_language' ) as $field ) {
		$marker = $mk( 'ATT_' . $id . '_' . $field );
		$row[ $field ] = $marker;
		$attachment_markers[ $id ][ $field ] = $marker;
		$add_group( $group, $marker );
	}
	$attachment_rows[] = $row;
}
$track_rows = array();
$next_track_id = 700;
$add_track = static function ( string $name, string $entity_type, int $entity_id, string $role, string $language, int $version_id, string $timeline_marker, string $group ) use ( &$track_rows, &$next_track_id, &$versions, &$raw_track_markers, &$public_tracks, $mk, $add_group, $attachment_defs, $course_id, &$version_filenames ) {
	$id = $next_track_id++;
	$raw_label = $mk( 'TRK_' . $name . '_LABEL' );
	$raw_hash = $mk( 'TRK_' . $name . '_HASH' );
	$public_marker = $mk( 'TRK_' . $name . '_PUBLIC' );
	$filename = $mk( 'FILE_' . $version_id );
	array_push( $raw_track_markers, $raw_label, $raw_hash, $raw_hash . '_A', $raw_hash . '_B' );
	array_push( $public_tracks[ $group ], $public_marker, $timeline_marker );
	$add_group( $group, $public_marker );
	$add_group( $group, $filename );
	$version_filenames[ $version_id ] = $filename;
	$versions[ $version_id ] = array(
		'id' => $version_id, 'item_id' => 'attachment' === $entity_type ? (int) ( $attachment_defs[ $entity_id ]['library_item'] ?? 0 ) : 0,
		'source_version_id' => 0, 'source_type' => 'local_file', 'file_type' => 'application/pdf',
		'version_role' => 'main', 'readiness_status' => 'ready', 'original_filename' => $filename,
	);
	$track_rows[] = array(
		'id' => $id, 'course_id' => $course_id, 'entity_type' => $entity_type, 'entity_id' => $entity_id, 'role' => $role, 'dub_mode' => '',
		'language_code' => $language, 'timeline_group' => $timeline_marker, 'label' => $raw_label, 'readiness_status' => 'ready', 'is_default' => true,
		'sort_order' => $id, 'announce_on_publish' => true, 'source_hash' => $raw_hash,
		'sources' => array(
			array( 'id' => $id * 10 + 1, 'track_id' => $id, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => $version_id, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => $raw_hash . '_A', 'provider_managed' => false, 'is_default' => true ),
			array( 'id' => $id * 10 + 2, 'track_id' => $id, 'provider' => 'youtube', 'provider_ref' => $public_marker, 'library_version_id' => 0, 'source_url' => '', 'readiness_status' => 'ready', 'source_hash' => $raw_hash . '_B', 'provider_managed' => false, 'is_default' => false ),
		),
	);
};
foreach ( array( 10 => 'SA', 11 => 'S1', 20 => 'SB' ) as $syllabus_id => $key ) {
	$group = $group_of_syllabus( $syllabus_id );
	$timeline = $mk( 'TIMELINE_' . $key );
	$timeline_markers[ $syllabus_id ] = $timeline;
	$add_group( $group, $timeline );
	$main_version = array( 10 => 1101, 11 => 1111, 20 => 1201 )[ $syllabus_id ];
	$add_track( $key . '_MAIN_EN', 'syllabus', $syllabus_id, 'main', 'en', $main_version, $timeline, $group );
	$add_track( $key . '_SUB_EN', 'syllabus', $syllabus_id, 'subtitle', 'en', $main_version + 1, $timeline, $group );
	$add_track( $key . '_SUB_DE', 'syllabus', $syllabus_id, 'subtitle', 'de', $main_version + 2, $timeline, $group );
}
foreach ( array( 20 => 'ATTA', 12 => 'ATT1', 10 => 'ATTB', 40 => 'ATCW' ) as $attachment_id => $key ) {
	$syllabus_id = $attachment_defs[ $attachment_id ]['syllabus'];
	$group = 0 === $syllabus_id ? 'CW' : $group_of_syllabus( $syllabus_id );
	$timeline = $mk( 'TIMELINE_' . $key );
	$timeline_markers[ 'att:' . $attachment_id ] = $timeline;
	$add_group( $group, $timeline );
	$add_track( $key . '_MAIN_EN', 'attachment', $attachment_id, 'main', 'en', $attachment_defs[ $attachment_id ]['version'], $timeline, $group );
}
$wpdb->versions = $versions;
$german_rows = array();
$add_german = static function ( string $entity_type, int $entity_id, ?string $group ) use ( $mk, &$german_rows, &$german_markers, $add_group ): void {
	$title = $mk( 'DE_' . $entity_type . '_' . $entity_id . '_TITLE' );
	$description = $mk( 'DE_' . $entity_type . '_' . $entity_id . '_DESC' );
	$german_rows[] = array( 'language' => 'de', 'language_code' => 'de', 'entity_type' => $entity_type, 'entity_id' => $entity_id, 'title' => $title, 'description' => $description, 'status' => 'published', 'workflow_status' => 'published' );
	$german_markers[ $entity_type ][ $entity_id ] = array( 'title' => $title, 'description' => $description );
	if ( null !== $group ) { $add_group( $group, $title ); $add_group( $group, $description ); }
};
$add_german( 'course', $course_id, null );
foreach ( array( array( 'syllabus', 10, 'A' ), array( 'syllabus', 11, 'A1' ), array( 'syllabus', 20, 'B' ), array( 'attachment', 20, 'A' ), array( 'attachment', 12, 'A1' ), array( 'attachment', 10, 'B' ), array( 'attachment', 40, 'CW' ) ) as $g ) $add_german( ...$g );
$pages = array();
$structure_pages = array();
foreach ( array( 101 => array( 'syllabus' => 10, 'group' => 'A', 'key' => 'A' ), 102 => array( 'syllabus' => 11, 'group' => 'A1', 'key' => '1' ), 103 => array( 'syllabus' => 20, 'group' => 'B', 'key' => 'B' ) ) as $page_id => $def ) {
	$title = 'Reading ' . $def['key'];
	$body = '<p>' . $mk( 'PAGE_' . $def['key'] . '_BODY' ) . '</p>';
	$de_body = '<p>' . $mk( 'PAGE_' . $def['key'] . '_BODY_DE' ) . '</p>';
	$body_hash = hash( 'sha256', $body );
	$de_hash = hash( 'sha256', $de_body );
	$body_marker = trim( strip_tags( $body ) );
	$de_marker = trim( strip_tags( $de_body ) );
	$pages[ $page_id ] = array( 'source_body' => $body, 'de_body' => $de_body );
	$structure_pages[] = array(
		'id' => $page_id, 'syllabus_id' => $def['syllabus'], 'title' => $title, 'sort_order' => 0, 'body_hash' => $body_hash,
		'word_count' => 5, 'outline' => array(), 'translations' => array( array( 'language' => 'de', 'title' => $title, 'body_hash' => $de_hash, 'word_count' => 5 ) ),
	);
	$wpdb->page_versions[ $course_id . ':' . $page_id . ':en:' . $body_hash ] = array( 'body' => $body, 'outline' => '[]', 'created_at' => '2026-09-01 10:00:00' );
	$wpdb->page_versions[ $course_id . ':' . $page_id . ':de:' . $de_hash ] = array( 'body' => $de_body, 'outline' => '[]', 'created_at' => '2026-09-01 10:00:00' );
	$add_group( $def['group'], $body_marker );
	$add_group( $def['group'], $de_marker );
}
$course_row = array(
	'id' => $course_id, 'slug' => 'share-reads-course', 'title' => 'Course Title', 'description' => 'Course Description', 'type' => 'live',
	'status' => 'published', 'instructor_id' => 1, 'manager_user_id' => 1, 'access_mode' => 'enrollment', 'requires_enrollment' => 1, 'units_open' => 'all',
	'public_preview' => 0, 'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50,
	'catalogue_image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_thumbnail_path' => '', 'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50,
	'timezone' => 'UTC', 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'library_sync_error' => '', 'source_language' => 'en', 'content_revision' => 5,
	'published_revision_id' => 77, 'publication_state' => 'published', 'sync_state' => 'idle', 'max_enrollment' => 0, 'hour_before_reminder' => 0,
	'recording_plan' => 'unspecified', 'cover_mode' => 'fixed', 'header_layout' => 'immersive', 'header_image_fit' => 'contain',
);
$wpdb->course = $course_row;
$wpdb->enrollments = array( $course_id . ':301' => 'active' );
IARF_LMS_Publication_Service::$snapshots[ $course_id ] = array(
	'course' => array_merge( $course_row, array( 'status' => 'published' ) ), 'syllabus' => $syllabus_rows,
	'attachments' => $attachment_rows, 'media_tracks' => $track_rows, 'localizations' => $german_rows,
	'languages' => array(
		array( 'language' => 'en', 'delivery_level' => 'text', 'status' => 'published', 'completion_percent' => 100, 'source' => true ),
		array( 'language' => 'de', 'delivery_level' => 'subtitled', 'status' => 'published', 'completion_percent' => 100, 'source' => false ),
	),
	'course_relationships' => array( 'contributors' => array(), 'organisers' => array() ), 'syllabus_relationships' => array(),
	'structure' => array( 'pages' => $structure_pages, 'available_at' => array() ),
);
$make_link = static function ( int $id, int $syllabus_id, bool $include_live ) use ( $course_id ): array {
	$row = array(
		'id' => $id, 'course_id' => $course_id, 'syllabus_id' => $syllabus_id, 'selector' => 'SEL' . str_pad( (string) $id, 13, '0', STR_PAD_LEFT ),
		'include_live' => $include_live ? 1 : 0, 'note' => '', 'created_by' => 1, 'created_at' => '2026-12-01 00:00:00',
		'expires_at' => '2099-01-01 00:00:00', 'revoked_at' => null, 'revoked_by' => 0, 'open_count' => 0, 'last_opened_at' => null,
	);
	$row['token'] = IARF_LMS_Share_Access::token( (object) $row );
	return $row;
};
$link_a = $make_link( 1, 10, false );
$link_a_live = $make_link( 2, 10, true );
$link_whole = $make_link( 3, 0, false );
foreach ( array( $link_a, $link_a_live, $link_whole ) as $link ) {
	$stored = $link;
	unset( $stored['token'] );
	$wpdb->share_links[] = $stored;
}
$visit = static function ( array $tokens = array() ): void {
	$_COOKIE = $tokens ? array( IARF_LMS_Share_Access::COOKIE => implode( '.', $tokens ) ) : array();
	IARF_LMS_Share_Access::reset();
};
$as_user = static function ( int $user_id ): void { $GLOBALS['share_test_user'] = $user_id; };
$json = static fn( $value ): string => (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$find_private_property = static function ( $value, string $path = '' ) use ( &$find_private_property ): ?string {
	if ( is_object( $value ) ) $value = get_object_vars( $value );
	if ( ! is_array( $value ) ) return null;
	foreach ( $value as $key => $item ) {
		$next = '' === $path ? (string) $key : $path . '.' . $key;
		if ( is_string( $key ) && str_starts_with( $key, '_iarf_' ) ) return $next;
		$found = $find_private_property( $item, $next );
		if ( null !== $found ) return $found;
	}
	return null;
};
$assert_absent = static function ( string $text, array $markers, string $label ): void {
	foreach ( array_values( array_unique( $markers ) ) as $marker ) share_check( ! str_contains( $text, $marker ), "{$label} leaked marker {$marker}" );
};
$assert_present = static function ( string $text, array $markers, string $label ): void {
	foreach ( array_values( array_unique( $markers ) ) as $marker ) share_check( str_contains( $text, $marker ), "{$label} lost expected marker {$marker}" );
};
$assert_no_private = static function ( $value, string $label ) use ( $find_private_property ): void {
	$found = $find_private_property( $value );
	share_check( null === $found, "{$label} exposed internal property {$found}" );
};
$controller = new IARF_LMS_API_Controller();
$course_service = new IARF_Course_Service();
$page_service = new IARF_LMS_Page_Service();
$localization = new IARF_LMS_Localization_Service();
$read_course = static function ( int $user_id, string $lang = '' ) use ( $controller, $course_id ): array {
	$GLOBALS['share_test_user'] = $user_id;
	$response = $controller->get_course( new WP_REST_Request( 'GET', array( 'id' => $course_id, 'lang' => $lang ) ) );
	share_check( $response instanceof WP_REST_Response, 'course read did not return a REST response' );
	$data = $response->get_data();
	share_check( is_object( $data ), 'course read returned no course object' );
	return array( $data, (string) json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
};
$find_item = static function ( $course, int $id ) use ( &$find_item ) {
	foreach ( (array) ( $course->syllabus ?? array() ) as $item ) {
		if ( (int) $item->id === $id ) return $item;
		foreach ( (array) ( $item->occurrences ?? array() ) as $occurrence ) {
			if ( (int) $occurrence->id === $id ) return $occurrence;
		}
	}
	return null;
};
$visible_source = array( 'A' => array(), 'A1' => array(), 'B' => array(), 'CW' => array() );
foreach ( array( 10 => 'A', 11 => 'A1', 20 => 'B' ) as $sid => $group ) {
	$main = array( 10 => 1101, 11 => 1111, 20 => 1201 )[ $sid ];
	$visible_source[ $group ] = array_merge( $visible_source[ $group ], array(
		$session_markers[ $sid ]['description'], $session_markers[ $sid ]['recording_url'],
		$version_filenames[ $main ], $version_filenames[ $main + 1 ], $timeline_markers[ $sid ],
	), $public_tracks[ $group ] );
}
foreach ( array( 20 => 'A', 12 => 'A1', 10 => 'B', 40 => 'CW' ) as $aid => $group ) {
	$visible_source[ $group ] = array_merge( $visible_source[ $group ], array(
		$attachment_markers[ $aid ]['description'], $version_filenames[ $attachment_defs[ $aid ]['version'] ], $timeline_markers[ 'att:' . $aid ],
	), $public_tracks[ $group ] );
}
$german_visible_a = array(
	$german_markers['course'][ $course_id ]['title'],
	$german_markers['syllabus'][10]['title'], $german_markers['syllabus'][10]['description'],
	$german_markers['syllabus'][11]['title'], $german_markers['syllabus'][11]['description'],
	$german_markers['attachment'][20]['title'], $german_markers['attachment'][20]['description'],
	$german_markers['attachment'][12]['title'], $german_markers['attachment'][12]['description'],
);
$all_raw_tracks = array_values( array_unique( $raw_track_markers ) );
$all_site_content = array_merge( $groups['A'], $groups['A1'], $groups['B'], $groups['CW'] );
/* 1a. No cookie, user 0: nothing protected and no share_access. */
$as_user( 0 );
$visit();
list( $no_cookie, $no_cookie_json ) = $read_course( 0 );
$assert_absent( $no_cookie_json, array_merge( $all_site_content, $all_raw_tracks, $zoom_markers ), 'anonymous course read' );
share_check( ! property_exists( $no_cookie, 'share_access' ), 'anonymous course read carried share_access without a link' );
$assert_no_private( $no_cookie, 'anonymous course read' );
/* 1b. Link to session A, user 0: A and A1 open, B and course-wide material stay shut. */
$visit( array( $link_a['token'] ) );
list( $link_a_data, $link_a_json ) = $read_course( 0 );
$assert_absent( $link_a_json, array_merge( $groups['B'], $groups['CW'], $all_raw_tracks ), 'link-to-A course read' );
$assert_present( $link_a_json, array_merge( $visible_source['A'], $visible_source['A1'] ), 'link-to-A course read' );
$assert_absent( $link_a_json, $zoom_markers, 'link-to-A course read without live' );
share_check( property_exists( $link_a_data, 'share_access' ) && is_array( $link_a_data->share_access ), 'link-to-A course read omitted share_access facts' );
$share_facts = $link_a_data->share_access;
share_check( null === $share_facts['whole'] && 1 === count( $share_facts['units'] ) && 10 === (int) ( $share_facts['units'][0]['id'] ?? 0 ) && str_ends_with( (string) ( $share_facts['units'][0]['expires_at'] ?? '' ), 'Z' ), 'link-to-A share_access did not name only session A with an instant expiry' );
share_check( false === ( $link_a_data->capabilities['can_view_content'] ?? null ), 'link-to-A course read changed can_view_content' );
share_check( ! str_contains( $link_a_json, '"reader_url"' ) && ! str_contains( $link_a_json, '/reader/' ), 'link-to-A course read exposed a Library reader link' );
$assert_no_private( $link_a_data, 'link-to-A course read' );
/* 1c. Link to A in German: A German markers only, never B or the course-wide material. */
$visit( array( $link_a['token'] ) );
list( $de_data, $de_json ) = $read_course( 0, 'de' );
$assert_absent( $de_json, array_merge( $groups['B'], $groups['CW'] ), 'link-to-A German course read' );
$assert_present( $de_json, array_merge( $german_visible_a, $visible_source['A'], $visible_source['A1'] ), 'link-to-A German course read' );
$assert_absent( $de_json, $all_raw_tracks, 'link-to-A German course read' );
$assert_no_private( $de_data, 'link-to-A German course read' );
/* 1d. Link to A with include_live: A and A1 meetings open, B still closed. */
$visit( array( $link_a_live['token'] ) );
list( $live_data, $live_json ) = $read_course( 0 );
$assert_absent( $live_json, array_merge( $groups['B'], $groups['CW'], $all_raw_tracks ), 'link-to-A live course read' );
$assert_present( $live_json, array( $session_markers[10]['zoom_join_url'], $session_markers[10]['zoom_passcode'], $session_markers[10]['zoom_meeting_id'], $session_markers[11]['zoom_join_url'], $session_markers[11]['zoom_passcode'], $session_markers[11]['zoom_meeting_id'] ), 'link-to-A live course read' );
$item_a = $find_item( $live_data, 10 );
$item_a1 = $find_item( $live_data, 11 );
share_check( $item_a && $item_a->zoom_join_url === $session_markers[10]['zoom_join_url'] && $item_a->zoom_passcode === $session_markers[10]['zoom_passcode'] && $item_a->zoom_meeting_id === $session_markers[10]['zoom_meeting_id'] && $item_a->manual_zoom_url === $session_markers[10]['zoom_join_url'] && $item_a->manual_zoom_passcode === $session_markers[10]['zoom_passcode'], 'link-to-A live read did not carry session A manual Zoom fields' );
share_check( $item_a1 && $item_a1->zoom_join_url === $session_markers[11]['zoom_join_url'] && $item_a1->zoom_passcode === $session_markers[11]['zoom_passcode'] && $item_a1->zoom_meeting_id === $session_markers[11]['zoom_meeting_id'], 'link-to-A live read did not carry slot A1 Zoom fields' );
$assert_no_private( $live_data, 'link-to-A live course read' );
/* 1e. Whole-course link: every published item opens, no live meeting fields. */
$visit( array( $link_whole['token'] ) );
list( $whole_data, $whole_json ) = $read_course( 0 );
$assert_present( $whole_json, array_merge( $visible_source['A'], $visible_source['A1'], $visible_source['B'], $visible_source['CW'] ), 'whole-course link read' );
$assert_absent( $whole_json, array_merge( $zoom_markers, $all_raw_tracks ), 'whole-course link read without live' );
$assert_no_private( $whole_data, 'whole-course link read' );
/* 1f. An enrolled member reads the same course with or without a share cookie. */
$visit();
$member_plain = $read_course( 301 )[0];
$visit( array( $link_a['token'] ) );
$member_shared = $read_course( 301 )[0];
share_check( $member_plain == $member_shared, 'enrolled member read changed when a share cookie was present' );
share_check( true === ( $member_shared->capabilities['can_view_content'] ?? null ), 'enrolled member read did not carry content access' );
$assert_no_private( $member_shared, 'enrolled member course read' );
/* 1g. The SEO four-argument course read ignores a held link. */
$visit( array( $link_a['token'] ) );
$seo_held = $course_service->get_course( $course_id, 0 );
$seo_held = $localization->enrich_course_response( $seo_held, '', false, false );
$visit();
$seo_clean = $course_service->get_course( $course_id, 0 );
$seo_clean = $localization->enrich_course_response( $seo_clean, '', false, false );
share_check( $seo_held == $seo_clean, 'SEO four-argument course read changed under a held share link' );
share_check( $seo_held->syllabus == $no_cookie->syllabus && $seo_held->course_materials == $no_cookie->course_materials, 'SEO four-argument course read exposed content that differs from the anonymous baseline' );
$assert_absent( $json( $seo_held ), array_merge( $all_site_content, $all_raw_tracks ), 'SEO four-argument course read' );
share_check( ! property_exists( $seo_held, 'share_access' ), 'SEO four-argument course read carried share_access' );
$assert_no_private( $seo_held, 'SEO four-argument course read' );
/* 1h. The media-tracks route permission still refuses user 0 with a share cookie. */
$as_user( 0 );
$visit( array( $link_a['token'] ) );
$media_denied = $controller->check_media_read_permission( new WP_REST_Request( 'GET', array( 'id' => $course_id ) ) );
share_check( is_wp_error( $media_denied ) && 'forbidden' === $media_denied->get_error_code() && 403 === ( $media_denied->get_error_data()['status'] ?? 0 ), 'media-tracks route was not refused for user 0 holding a share cookie' );
/* 2. Page texts: only the shared session text carries a body. */
$visit();
$page_a_plain = $page_service->get_page( $course_id, 101, 0 );
$page_b_plain = $page_service->get_page( $course_id, 103, 0 );
share_check( is_array( $page_a_plain ) && null === $page_a_plain['body'], 'page A without a link carried a body' );
share_check( is_array( $page_b_plain ) && null === $page_b_plain['body'], 'page B without a link carried a body' );
$visit( array( $link_a['token'] ) );
$page_a_shared = $page_service->get_page( $course_id, 101, 0 );
$page_b_shared = $page_service->get_page( $course_id, 103, 0 );
share_check( is_array( $page_a_shared ) && is_string( $page_a_shared['body'] ) && str_contains( $page_a_shared['body'], trim( strip_tags( $pages[101]['source_body'] ) ) ), 'page A through a link to A did not carry its body' );
share_check( is_array( $page_b_shared ) && null === $page_b_shared['body'], 'page B through a link to A carried a body' );
$page_a_de = $page_service->get_page( $course_id, 101, 0, 'de' );
$page_b_de = $page_service->get_page( $course_id, 103, 0, 'de' );
share_check( is_array( $page_a_de ) && is_string( $page_a_de['body'] ) && str_contains( $page_a_de['body'], trim( strip_tags( $pages[101]['de_body'] ) ) ), 'page A through a link in German did not carry its translated body' );
share_check( is_array( $page_b_de ) && null === $page_b_de['body'], 'page B through a link in German carried a body' );
/* 3. Download targets: the shared row opens; other rows refuse 401/403. */
$visit( array( $link_a['token'] ) );
$target_a_attachment = $course_service->get_attachment_download_target( $course_id, 20, 0 );
share_check( is_array( $target_a_attachment ) && str_ends_with( (string) ( $target_a_attachment['route'] ?? '' ), '/1301' ) && true === ( $target_a_attachment['check_permission'] ?? null ) && $course_id === (int) ( $target_a_attachment['query']['lms_course_id'] ?? 0 ), 'link to A did not open attachment A with check_permission and course scope' );
foreach ( array( array( 10, 'media', 1101 ), array( 10, 'subtitle', 1102 ), array( 11, 'media', 1111 ), array( 11, 'subtitle', 1112 ) ) as $case ) {
	$target = $course_service->get_syllabus_download_target( $course_id, $case[0], $case[1], 0 );
	share_check( is_array( $target ) && str_ends_with( (string) ( $target['route'] ?? '' ), '/' . $case[2] ) && true === ( $target['check_permission'] ?? null ) && $course_id === (int) ( $target['query']['lms_course_id'] ?? 0 ), "link to A did not open syllabus {$case[0]} {$case[1]} with check_permission and course scope" );
}
$forbidden_targets_401 = array(
	'attachment B' => $course_service->get_attachment_download_target( $course_id, 10, 0 ),
	'attachment course-wide' => $course_service->get_attachment_download_target( $course_id, 40, 0 ),
	'syllabus B' => $course_service->get_syllabus_download_target( $course_id, 20, 'media', 0 ),
);
foreach ( $forbidden_targets_401 as $label => $error ) share_check( is_wp_error( $error ) && 'forbidden' === $error->get_error_code() && 401 === ( $error->get_error_data()['status'] ?? 0 ), "link to A did not answer WP_Error 401 for {$label}" );
$visit( array( $link_a['token'] ) );
$member_a_target = $course_service->get_attachment_download_target( $course_id, 20, 302 );
share_check( is_array( $member_a_target ) && true === ( $member_a_target['check_permission'] ?? null ) && $course_id === (int) ( $member_a_target['query']['lms_course_id'] ?? 0 ), 'a signed-in non-enrolled member via link did not get the shared target with check_permission' );
foreach ( array( 'attachment B' => $course_service->get_attachment_download_target( $course_id, 10, 302 ), 'attachment course-wide' => $course_service->get_attachment_download_target( $course_id, 40, 302 ), 'syllabus B' => $course_service->get_syllabus_download_target( $course_id, 20, 'media', 302 ) ) as $label => $error ) share_check( is_wp_error( $error ) && 'forbidden' === $error->get_error_code() && 403 === ( $error->get_error_data()['status'] ?? 0 ), "link to A did not answer WP_Error 403 for signed-in member on {$label}" );
$visit( array( $link_a['token'] ) );
$member_a_attachment = $course_service->get_attachment_download_target( $course_id, 20, 301 );
$member_a_syllabus = $course_service->get_syllabus_download_target( $course_id, 10, 'media', 301 );
share_check( is_array( $member_a_attachment ) && ! array_key_exists( 'check_permission', $member_a_attachment ), 'enrolled member attachment target carried check_permission' );
share_check( is_array( $member_a_syllabus ) && ! array_key_exists( 'check_permission', $member_a_syllabus ), 'enrolled member syllabus target carried check_permission' );
/* 4. Download controller consults the handler permission callback only when check_permission is set. */
final class Share_Test_Download_Course_Service extends IARF_Course_Service {
	public array $target = array();
	public function __construct() {}
	public function get_attachment_download_target( $course_id, $attachment_id, $user_id, $args = array() ) { return $this->target; }
	public function get_syllabus_download_target( $course_id, $syllabus_id, $kind, $user_id, $view = '' ) { return $this->target; }
}
$download_stub = new Share_Test_Download_Course_Service();
$download_controller = new IARF_LMS_Course_Download_Controller( $download_stub );
$route = '/free-library/v1/downloads/version/(?P<version_id>\d+)';
$run_download = static function ( array $target, callable $permission, int $user_id, string $method = 'activity' ) use ( $download_stub, $download_controller, $route ): array {
	$download_stub->target = $target;
	$calls = array( 'permission' => 0, 'callback' => 0 );
	$GLOBALS['share_test_user'] = $user_id;
	$GLOBALS['share_test_rest_server']->routes = array(
		$route => array( array(
			'methods' => array( 'GET' => true ),
			'callback' => static function ( $request ) use ( &$calls ) { ++$calls['callback']; return array( 'served' => true, 'query' => $request->get_query_params() ); },
			'permission_callback' => static function ( $request ) use ( &$calls, $permission ) { ++$calls['permission']; return $permission( $request ); },
		) ),
	);
	$request = new WP_REST_Request( 'GET', array( 'id' => $GLOBALS['share_course_id'] ?? 42, 'attachment_id' => 20, 'syllabus_id' => 10, 'kind' => 'media' ) );
	$result = 'syllabus' === $method ? $download_controller->download_syllabus_file( $request ) : $download_controller->download_attachment( $request );
	return array( $result, $calls );
};
$target_check = array( 'route' => '/free-library/v1/downloads/version/1301', 'query' => array( 'lms_course_id' => 42 ), 'check_permission' => true );
list( $result, $calls ) = $run_download( $target_check, static fn() => false, 0, 'attachment' );
share_check( is_wp_error( $result ) && 'forbidden' === $result->get_error_code() && 401 === ( $result->get_error_data()['status'] ?? 0 ), 'download controller did not return forbidden 401 when handler permission refused user 0' );
share_check( 1 === $calls['permission'] && 0 === $calls['callback'], 'download controller called the handler callback despite permission refusal' );
list( $result, $calls ) = $run_download( $target_check, static fn() => false, 302, 'syllabus' );
share_check( is_wp_error( $result ) && 'forbidden' === $result->get_error_code() && 403 === ( $result->get_error_data()['status'] ?? 0 ), 'download controller did not return forbidden 403 when handler permission refused a signed-in member' );
share_check( 1 === $calls['permission'] && 0 === $calls['callback'], 'download controller called the syllabus callback despite permission refusal' );
list( $result, $calls ) = $run_download( $target_check, static fn() => true, 0, 'attachment' );
share_check( is_array( $result ) && true === ( $result['served'] ?? false ) && 1 === $calls['permission'] && 1 === $calls['callback'], 'download controller did not call an allowed handler exactly once' );
list( $result, $calls ) = $run_download( array( 'route' => '/free-library/v1/downloads/version/1301', 'query' => array( 'lms_course_id' => 42 ) ), static fn() => false, 0, 'attachment' );
share_check( is_array( $result ) && true === ( $result['served'] ?? false ) && 0 === $calls['permission'] && 1 === $calls['callback'], 'download controller consulted permission callback without check_permission' );
/* 5. Policy pipeline: only the two download callbacks gain a held link, never before auth or for drafts. */
$inventory = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
$entry_for = static function ( string $callback ) use ( $inventory ): array {
	foreach ( (array) ( $inventory['routes'] ?? array() ) as $route ) if ( (string) ( $route['callback'] ?? '' ) === $callback ) return $route;
	throw new RuntimeException( 'Inventory route missing: ' . $callback );
};
$download_entry = $entry_for( 'IARF_LMS_API_Controller::download_attachment' );
$syllabus_entry = $entry_for( 'IARF_LMS_API_Controller::download_syllabus_file' );
$media_entry = $entry_for( 'IARF_LMS_API_Controller::get_media_tracks' );
$policy_for = static fn( int $user_id ): IARF_Policy_Repository => new IARF_Policy_Repository( array(
	'current_user_id' => static fn() => $user_id,
	'account_state' => static fn() => $user_id > 0 ? 'approved' : 'anonymous',
	'capabilities' => static fn() => array(),
	'course' => static fn( $id, $user ) => array( 'exists' => (int) $id === $course_id, 'content_visibility' => 'relationship', 'overview_visibility' => 'relationship', 'student' => false, 'instructor' => false, 'staff_reader' => false, 'draft_preview' => false, 'enrollable' => false ),
) );
$kernel = new IARF_Policy_Kernel();
$decide = static function ( array $entry, array $params, IARF_Policy_Repository $repository ) use ( $kernel ) {
	$request = new WP_REST_Request( 'GET', $params );
	[ $actor, $resource ] = $repository->resolve( $request, $entry );
	return $kernel->decide( $actor, $resource, (string) $entry['action'] );
};
$as_user( 0 );
$course_policy = array( 'id' => $course_id, 'attachment_id' => 20, 'syllabus_id' => 10, 'kind' => 'media' );
$visit( array( $link_a['token'] ) );
$repo_anon = $policy_for( 0 );
foreach ( array( 'attachment' => $download_entry, 'syllabus' => $syllabus_entry ) as $label => $entry ) {
	$decision = $decide( $entry, $course_policy, $repo_anon );
	share_check( $decision->is_allowed() && 'course_share_link' === $decision->reason() && 'no-store' === $decision->cache_policy(), "policy pipeline did not allow shared {$label} download with no-store" );
} // Both download callbacks gain the held link only in the repository's narrow branch.
$media_decision = $decide( $media_entry, $course_policy, $repo_anon );
share_check( ! $media_decision->is_allowed(), 'policy pipeline allowed get_media_tracks while a share link was held' );
$other_content_entry = array_replace( $download_entry, array( 'callback' => 'IARF_LMS_API_Controller::get_media_tracks' ) );
share_check( ! $decide( $other_content_entry, $course_policy, $repo_anon )->is_allowed(), 'policy pipeline allowed another course_content read callback through a share link' );
$visit();
foreach ( array( 'attachment' => $download_entry, 'syllabus' => $syllabus_entry ) as $label => $entry ) {
	$decision = $decide( $entry, $course_policy, $repo_anon );
	share_check( ! $decision->is_allowed() && 'authentication_required' === $decision->reason(), "policy pipeline did not deny unauthenticated {$label} download without a link" );
}
$visit( array( $link_a['token'] ) );
$draft_decision = $decide( $download_entry, $course_policy + array( 'view' => 'working_draft' ), $repo_anon );
share_check( ! $draft_decision->is_allowed(), 'policy pipeline allowed a working_draft request through a share link for user 0' );
$repo_member = $policy_for( 302 );
$member_draft = $decide( $download_entry, $course_policy + array( 'view' => 'working_draft' ), $repo_member );
share_check( ! $member_draft->is_allowed(), 'policy pipeline allowed a working_draft request through a share link for a signed-in member' );
$member_plain = $decide( $media_entry, $course_policy, $repo_member );
share_check( ! $member_plain->is_allowed(), 'policy pipeline allowed get_media_tracks for a signed-in member without standing' );

echo 'LMS share link reads test passed (' . $GLOBALS['share_test_checks'] . " checks).\n";
