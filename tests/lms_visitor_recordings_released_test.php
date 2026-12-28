<?php
/**
 * Recordings withheld from readers who may not open them.
 *
 * A reader who may not open a course's content gets the same course with the
 * recording links and tracks removed. Each session it removes says only whether a
 * released recording exists, using the rule the course player applies to a watcher:
 * not upcoming, and a recording link or a playable ready track in the published copy.
 * Exercises the real API course read over an in-memory $wpdb fake. Only WordPress
 * functions and unrelated services are stubbed.
 */

declare(strict_types=1);

// The access policy asks the site's filters; with none registered the value passes through unchanged.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) { return $value; }
}


if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'ARRAY_N' ) ) define( 'ARRAY_N', 'ARRAY_N' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['released_test_options'] = array(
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
$GLOBALS['released_test_user']       = 0;
$GLOBALS['released_test_checks']     = 0;
$GLOBALS['released_test_rest_server'] = null;

function released_check( bool $condition, string $message ): void {
	++$GLOBALS['released_test_checks'];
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
function get_option( $name, $default = false ) { return $GLOBALS['released_test_options'][ $name ] ?? $default; }
function get_current_user_id() { return (int) $GLOBALS['released_test_user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can( $user, $capability ) { return 1 === (int) $user && 'manage_options' === $capability; }
function current_user_can( $capability ) { return false; }
function get_user_meta() { return ''; }
function iarf_user_is_approved( $user_id ) { return (int) $user_id > 0; }
function wp_salt( $scheme = 'auth' ) { return 'released-test-' . $scheme; }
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
function rest_get_server() { return $GLOBALS['released_test_rest_server']; }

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
final class Released_Test_REST_Server {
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

final class Released_Reads_WPDB {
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

$wpdb = new Released_Reads_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['released_test_rest_server'] = new Released_Test_REST_Server();
$course_id = 42;
$visitor   = 0;
$member    = 302;  // Signed in, not enrolled in a course that asks for enrolment.
$enrolled  = 301;

/* Session fixtures: one per state the rule tells apart. */
$session_defs = array(
	10 => array( 'title' => 'Past webinar', 'parent' => 0, 'sort' => 0, 'start' => '2000-01-01 10:00:00' ),
	20 => array( 'title' => 'Recording still processing', 'parent' => 0, 'sort' => 1, 'start' => '2000-01-08 10:00:00' ),
	30 => array( 'title' => 'Future webinar', 'parent' => 0, 'sort' => 2, 'start' => '2099-01-01 10:00:00' ),
	40 => array( 'title' => 'Past, no recording', 'parent' => 0, 'sort' => 3, 'start' => '2000-01-15 10:00:00' ),
	50 => array( 'title' => 'Past, library recording', 'parent' => 0, 'sort' => 4, 'start' => '2000-01-22 10:00:00' ),
	60 => array( 'title' => 'Past, with a time slot', 'parent' => 0, 'sort' => 5, 'start' => '2000-01-29 10:00:00' ),
	61 => array( 'title' => 'Time slot recording', 'parent' => 60, 'sort' => 0, 'start' => '2000-01-29 11:00:00' ),
);
/* Every field a reader may not see carries a marker, so a leak shows in the JSON. The published copy has no recording_url: the snapshot builder removes it. */
$strip_fields = array_values( array_diff( IARF_LMS_Unit_Progression::STRIP_FIELDS, array( 'attachments', 'description', 'recording_url' ) ) );
$syllabus_rows = array();
foreach ( $session_defs as $id => $def ) {
	$row = array(
		'id' => $id, 'course_id' => $course_id, 'parent_id' => $def['parent'], 'slug' => 'session-' . $id,
		'title' => $def['title'], 'description' => '', 'sort_order' => $def['sort'], 'calendar_event_id' => 0,
		'zoom_mode' => 'manual', 'start_date' => $def['start'], 'duration_minutes' => 60,
		'publish_to_calendar' => 0, 'reminder_sent' => 0, 'image_attachment_id' => 0, 'image_thumbnail_path' => '',
		'image_position_x' => 50, 'image_position_y' => 50, 'image_fit' => null, 'header_layout' => null,
		'library_sync_mode' => 'owned', 'recording_plan' => 'inherit',
	);
	foreach ( $strip_fields as $field ) $row[ $field ] = 'MKR_' . $id . '_' . strtoupper( $field ) . '_Z';
	$syllabus_rows[] = $row;
}

$track_row = static function ( int $id, int $entity_id, string $readiness, array $sources ) use ( $course_id ): array {
	return array(
		'id' => $id, 'course_id' => $course_id, 'entity_type' => 'syllabus', 'entity_id' => $entity_id, 'role' => 'main', 'dub_mode' => '',
		'language_code' => 'en', 'timeline_group' => 'original', 'label' => 'Recording', 'readiness_status' => $readiness, 'is_default' => true,
		'sources' => $sources,
	);
};
$youtube_source = static fn( int $id, string $readiness, string $ref ): array => array(
	'id' => $id, 'track_id' => 0, 'provider' => 'youtube', 'provider_ref' => $ref, 'library_version_id' => 0,
	'source_url' => '', 'readiness_status' => $readiness, 'is_default' => true,
);
$track_rows = array(
	$track_row( 1, 10, 'ready', array( $youtube_source( 11, 'ready', 'QmAbCdEfGhI' ) ) ),
	$track_row( 2, 20, 'processing', array( $youtube_source( 21, 'processing', 'PrcAbCdEfGh' ) ) ),
	$track_row( 3, 30, 'ready', array( $youtube_source( 31, 'ready', 'FutAbCdEfGh' ) ) ),
	$track_row( 4, 50, 'ready', array( array( 'id' => 41, 'track_id' => 4, 'provider' => 'library', 'provider_ref' => '', 'library_version_id' => 77, 'source_url' => '', 'readiness_status' => 'ready', 'is_default' => true ) ) ),
	$track_row( 5, 61, 'ready', array( $youtube_source( 51, 'ready', 'SlotAbCdEfG' ) ) ),
);
$secrets = array( 'QmAbCdEfGhI', 'PrcAbCdEfGh', 'FutAbCdEfGh', 'SlotAbCdEfG', 'downloads/version/77' );

$course_row = array(
	'id' => $course_id, 'slug' => 'released-course', 'title' => 'Course Title', 'description' => 'Course Description', 'type' => 'webinar',
	'status' => 'published', 'instructor_id' => 1, 'manager_user_id' => 1, 'access_mode' => 'enrollment', 'requires_enrollment' => 1, 'units_open' => 'all',
	'public_preview' => 0, 'image_url' => '', 'image_attachment_id' => 0, 'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50,
	'catalogue_image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_thumbnail_path' => '', 'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50,
	'timezone' => 'UTC', 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'library_sync_error' => '', 'source_language' => 'en', 'content_revision' => 5,
	'published_revision_id' => 77, 'publication_state' => 'published', 'sync_state' => 'idle', 'max_enrollment' => 0, 'hour_before_reminder' => 0,
	'recording_plan' => 'unspecified', 'cover_mode' => 'fixed', 'header_layout' => 'immersive', 'header_image_fit' => 'contain',
);
$wpdb->course      = $course_row;
$wpdb->enrollments = array( $course_id . ':' . $enrolled => 'active' );
IARF_LMS_Publication_Service::$snapshots[ $course_id ] = array(
	'course' => array_merge( $course_row, array( 'status' => 'published' ) ), 'syllabus' => $syllabus_rows,
	'attachments' => array(), 'media_tracks' => $track_rows, 'localizations' => array(),
	'languages' => array( array( 'language' => 'en', 'delivery_level' => 'text', 'status' => 'published', 'completion_percent' => 100, 'source' => true ) ),
	'course_relationships' => array( 'contributors' => array(), 'organisers' => array() ), 'syllabus_relationships' => array(),
	'structure' => array( 'pages' => array(), 'available_at' => array() ),
);

$controller = new IARF_LMS_API_Controller();
$read_course = static function ( int $user_id ) use ( $controller, $course_id ): array {
	$GLOBALS['released_test_user'] = $user_id;
	$response = $controller->get_course( new WP_REST_Request( 'GET', array( 'id' => $course_id, 'lang' => '' ) ) );
	released_check( $response instanceof WP_REST_Response, 'course read did not return a REST response' );
	$data = $response->get_data();
	released_check( is_object( $data ), 'course read returned no course object' );
	return array( $data, (string) json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
};
$item_by_id = static function ( $course, int $id ): ?object {
	foreach ( (array) $course->syllabus as $unit ) {
		if ( (int) $unit->id === $id ) return $unit;
		foreach ( (array) ( $unit->occurrences ?? array() ) as $slot ) {
			if ( (int) $slot->id === $id ) return $slot;
		}
	}
	return null;
};

/* Visitor and signed-in member without enrolment: the recordings are withheld and only flagged. */
$withheld = array( 10 => true, 20 => false, 30 => false, 40 => false, 50 => true, 60 => false, 61 => true );
foreach ( array( 'visitor' => $visitor, 'member' => $member ) as $label => $reader ) {
	[ $course_data, $json ] = $read_course( $reader );
	foreach ( $withheld as $id => $released ) {
		$item = $item_by_id( $course_data, $id );
		released_check( null !== $item, "{$label} read lost session {$id}" );
		released_check( isset( $item->recording_released ) && $released === $item->recording_released, "{$label} read says recording_released " . var_export( $item->recording_released ?? null, true ) . " for session {$id}, expected " . var_export( $released, true ) );
	}
	released_check( array() === $course_data->media_tracks, "{$label} read carries course media tracks" );
	foreach ( $secrets as $secret ) released_check( ! str_contains( $json, $secret ), "{$label} read leaked {$secret}" );
	released_check( 0 === preg_match( '/MKR_/', $json ), "{$label} read leaked a stripped field" );
	/* The flag is the only thing a withheld session adds: a released and an unreleased session have the same fields. */
	released_check(
		array_keys( get_object_vars( $item_by_id( $course_data, 10 ) ) ) === array_keys( get_object_vars( $item_by_id( $course_data, 40 ) ) ),
		"{$label} read gives a released session other fields than an unreleased one"
	);
}

/* Enrolled member: sees the tracks and no flag. */
[ $enrolled_course, $enrolled_json ] = $read_course( $enrolled );
foreach ( array_keys( $withheld ) as $id ) {
	$item = $item_by_id( $enrolled_course, $id );
	released_check( null !== $item && ! property_exists( $item, 'recording_released' ), "enrolled read marks session {$id}" );
}
released_check( str_contains( $enrolled_json, 'QmAbCdEfGhI' ) && str_contains( $enrolled_json, 'downloads/version/77' ), 'enrolled read lost its recording tracks' );

/* Locked units: in an in-order course a reader without progress has the later units locked, so their recordings are withheld too. */
/* Only self-paced courses lock units by order. */
$wpdb->course['type'] = 'self-paced';
$wpdb->course['units_open'] = 'in_order';
IARF_LMS_Publication_Service::$snapshots[ $course_id ]['course']['type'] = 'self-paced';
IARF_LMS_Publication_Service::$snapshots[ $course_id ]['course']['units_open'] = 'in_order';
[ $locked_course, $locked_json ] = $read_course( $enrolled );
released_check( null !== $item_by_id( $locked_course, 10 ) && null === $item_by_id( $locked_course, 10 )->lock && ! property_exists( $item_by_id( $locked_course, 10 ), 'recording_released' ), 'open unit 10 is locked or flagged for the enrolled member' );
foreach ( array( 20 => false, 30 => false, 40 => false, 50 => true, 60 => false, 61 => true ) as $id => $released ) {
	$item = $item_by_id( $locked_course, $id );
	released_check( null !== $item && null !== $item->lock, "in-order course does not lock session {$id}" );
	released_check( isset( $item->recording_released ) && $released === $item->recording_released, "locked session {$id} says recording_released " . var_export( $item->recording_released ?? null, true ) );
}
released_check( str_contains( $locked_json, 'QmAbCdEfGhI' ) && ! str_contains( $locked_json, 'downloads/version/77' ) && ! str_contains( $locked_json, 'SlotAbCdEfG' ), 'locked units kept their recording tracks' );

/* Structured data and the no-script article read no recording field, so the flag cannot put a video there. */
foreach ( array( 'seo-handler.php', 'equivalents-v1/class-public-equivalents-v1.php' ) as $structured ) {
	$source = (string) file_get_contents( $inc . $structured );
	released_check( '' !== $source, "{$structured} could not be read" );
	released_check( ! str_contains( $source, 'recording_released' ) && ! str_contains( $source, 'VideoObject' ), "{$structured} reads the released-recording flag or emits a video" );
}

echo 'LMS visitor recordings released test passed (' . $GLOBALS['released_test_checks'] . " checks).\n";
