<?php
/**
 * GET /iarf-lms/v1/courses/{id} carries `syllabus_revision` for editors only.
 *
 * Runs the real API controller, course service/projection, localization
 * enrichment, syllabus controller and syllabus contract over an in-memory
 * $wpdb fake, following tests/lms_course_preview_access_test.php. The editor
 * token must equal the focused edit read's `syllabus_revision` and a preview's
 * `current_revision`, must change when an attachment row is inserted, and must
 * be absent (with no write-snapshot queries) for non-editors.
 */

declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'ARRAY_N' ) ) define( 'ARRAY_N', 'ARRAY_N' );

class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class WP_REST_Response {
    private array $headers = [];
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function header( $key, $value ): void { $this->headers[ (string) $key ] = (string) $value; }
    public function get_headers(): array { return $this->headers; }
}

class WP_REST_Request implements ArrayAccess {
    public function __construct( private string $method = 'GET', private array $params = [], private array $json = [] ) {}
    public function get_param( $key ) { return $this->params[ (string) $key ] ?? $this->json[ (string) $key ] ?? null; }
    public function get_json_params(): array { return $this->json; }
    public function get_params(): array { return array_merge( $this->params, $this->json ); }
    public function offsetExists( $offset ): bool { return isset( $this->params[ $offset ] ) || isset( $this->json[ $offset ] ); }
    public function offsetGet( $offset ): mixed { return $this->params[ $offset ] ?? $this->json[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

$GLOBALS['srtest_current_user'] = 0;
$GLOBALS['srtest_options'] = [
    'iarf_lms_localization_migration_pending' => '0',
    'iarf_lms_db_version' => '1.14.0',
    'iarf_lms_localized_public_reads_enabled' => '0',
    'iarf_lms_localized_public_canary_course_ids' => [],
    'iarf_lms_catalogue_group_overrides' => [],
];
$GLOBALS['srtest_warnings'] = [];
set_error_handler( static function ( $severity, $message, $file, $line ) {
    if ( error_reporting() & $severity ) $GLOBALS['srtest_warnings'][] = "{$message} ({$file}:{$line})";
    return true;
} );

$passes = 0;
function srtest_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        foreach ( $GLOBALS['srtest_warnings'] as $warning ) fwrite( STDERR, "  warning: {$warning}\n" );
        exit( 1 );
    }
    $passes++;
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response || $value instanceof WP_Error ? $value : new WP_REST_Response( $value ); }
function get_current_user_id(): int { return (int) $GLOBALS['srtest_current_user']; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function current_user_can( $capability ): bool { return false; }
function user_can( $user_id, $capability ): bool { return false; }
function get_user_meta( $user_id, $key, $single = false ) { return ''; }
function get_userdata( $user_id ) { return false; }
function get_option( $key, $default = false ) { return $GLOBALS['srtest_options'][ $key ] ?? $default; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( $value ): string { return strtolower( preg_replace( '/[^a-z0-9\-]+/', '-', (string) $value ) ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function absint( $value ): int { return abs( (int) $value ); }
function rest_url( $path = '' ): string { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function home_url( $path = '' ): string { return 'https://example.test' . $path; }
function trailingslashit( $value ): string { return rtrim( (string) $value, '/' ) . '/'; }
function wp_normalize_path( $path ): string { return str_replace( '\\', '/', (string) $path ); }
function esc_url_raw( $url, $protocols = null ): string { return trim( (string) $url ); }
function get_post_mime_type( $id ) { return ''; }
function get_post_type( $id ) { return ''; }
function attachment_url_to_postid( $url ) { return 0; }
function get_the_title( $id ) { return ''; }
function wp_upload_dir(): array { return [ 'baseurl' => 'https://example.test/uploads', 'error' => '' ]; }
function do_action( $hook, ...$arguments ): void {}
function __( $text, $domain = 'default' ) { return $text; }
function wp_create_nonce( $action ): string { return 'testnonce'; }
function add_query_arg( $key, $value = null, $url = '' ) {
    if ( is_array( $key ) ) { $pairs = $key; $url = (string) $value; } else { $pairs = [ (string) $key => $value ]; $url = (string) $url; }
    $sep = strpos( $url, '?' ) === false ? '?' : '&';
    $parts = [];
    foreach ( $pairs as $k => $v ) $parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
    return $url . $sep . implode( '&', $parts );
}
function wp_list_pluck( $list, $field ) {
    $values = [];
    foreach ( (array) $list as $row ) $values[] = is_object( $row ) ? ( $row->{$field} ?? null ) : ( $row[ $field ] ?? null );
    return $values;
}

if ( ! class_exists( 'IARF_LMS_Course_Staff_Repository' ) ) {
    class IARF_LMS_Course_Staff_Repository {
        public static function begin_read_scope() {}
        public static function end_read_scope() {}
        public function is_available(): bool { return false; }
        public function get( $course_id, $user_id, $fresh = false, $lock = false ) { return null; }
    }
}
if ( ! class_exists( 'IARF_LMS_Permalink_Service' ) ) {
    class IARF_LMS_Permalink_Service {
        public static function resolve_course( $identifier ) {
            global $wpdb;
            foreach ( (array) $wpdb->courses as $course ) {
                if ( (int) $identifier === (int) $course['id'] || (string) $identifier === (string) ( $course['slug'] ?? '' ) ) return (object) $course;
            }
            return null;
        }
        public static function course_url( $course, $context = '', $item = null ) {
            return 'https://example.test/courses/' . (int) ( is_object( $course ) ? $course->id : 0 );
        }
    }
}
if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
    class IARF_LMS_Publication_Service {
        public static array $snapshots = [];
        public function get_published_snapshot( $course_id ) {
            $course_id = (int) $course_id;
            return self::$snapshots[ $course_id ] ?? [];
        }
        public function get_published_snapshots( $course_ids ) {
            $result = [];
            foreach ( (array) $course_ids as $course_id ) $result[ (int) $course_id ] = self::$snapshots[ (int) $course_id ] ?? [];
            return $result;
        }
        public function get_active_candidate_revision_id( $course_id ): int { return 0; }
    }
}
if ( ! class_exists( 'IARF_LMS_Contributor_Service' ) ) {
    class IARF_LMS_Contributor_Service {
        public function get_for_course( $course_id ) { return [ 'contributors' => [], 'organisers' => [] ]; }
        public function get_for_syllabus_ids( $course_id, $ids ) {
            $result = [];
            foreach ( (array) $ids as $id ) $result[ (int) $id ] = [];
            return $result;
        }
        public function attach_to_course( $course, $user_id, $relationships = null ) {
            $course->contributors = [];
            $course->organisers = [];
            return $course;
        }
    }
}

final class Syllabus_Revision_Test_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $courses = [];
    public array $syllabus_rows = [];
    public array $attachment_rows = [];
    public array $version_rows = [];
    /** Write-snapshot reads are the only ones joining syllabus contributors without authors. */
    public int $write_snapshot_reads = 0;

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
        $index = 0;
        return (string) preg_replace_callback( '/%[dsi]/', static function ( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? '';
            if ( '%d' === $match[0] ) return (string) (int) $value;
            if ( '%i' === $match[0] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            return "'" . addslashes( (string) $value ) . "'";
        }, (string) $query );
    }

    private function convert( array $rows, $output ) {
        if ( 'ARRAY_A' === $output ) return array_values( $rows );
        return array_map( static fn ( $row ) => (object) $row, array_values( $rows ) );
    }

    private function course_id_in( string $query ): int {
        return preg_match( '/course_id = (\d+)/', $query, $m ) ? (int) $m[1] : 0;
    }

    public function get_var( $query ) {
        $this->last_error = '';
        $query = (string) $query;
        if ( false !== stripos( $query, 'SHOW TABLES LIKE' ) ) {
            return preg_match( "/'([^']+)'/", $query, $m ) ? $m[1] : null;
        }
        if ( preg_match( '/SELECT id FROM \S*iarf_lms_courses WHERE id = (\d+)/', $query, $m ) ) {
            return isset( $this->courses[ (int) $m[1] ] ) ? $m[1] : null;
        }
        if ( false !== stripos( $query, 'COUNT(*)' ) ) return '0';
        if ( false !== stripos( $query, 'iarf_lms_enrollment' ) ) return '';
        if ( false !== stripos( $query, 'SELECT source_language FROM' ) ) return 'en';
        return null;
    }

    public function get_row( $query, $output = OBJECT ) {
        $this->last_error = '';
        $query = (string) $query;
        if ( preg_match( '/FROM\s+(\S*iarf_lms_courses)\s+WHERE id = (\d+)/i', $query, $m ) ) {
            $row = $this->courses[ (int) $m[2] ] ?? null;
            if ( null === $row ) return null;
            return 'ARRAY_A' === $output ? $row : (object) $row;
        }
        if ( preg_match( "/FROM\s+\S*iarf_lms_courses\s+WHERE slug = '([^']+)'/i", $query, $m ) ) {
            foreach ( $this->courses as $row ) if ( ( $row['slug'] ?? '' ) === $m[1] ) return 'ARRAY_A' === $output ? $row : (object) $row;
            return null;
        }
        return null;
    }

    public function get_results( $query, $output = OBJECT ) {
        $this->last_error = '';
        $query = (string) $query;
        if ( false !== stripos( $query, 'iarf_lms_syllabus_contributors' ) && false !== stripos( $query, 'library_author_id' ) && false === stripos( $query, 'JOIN' ) ) {
            $this->write_snapshot_reads++;
            return $this->convert( [], $output );
        }
        if ( false !== stripos( $query, 'iarf_lms_media_tracks' ) || false !== stripos( $query, 'iarf_lms_media_sources' ) ) return $this->convert( [], $output );
        if ( false !== stripos( $query, 'iarf_lms_course_languages' ) ) return $this->convert( [], $output );
        if ( false !== stripos( $query, 'iarf_lms_localizations' ) ) return $this->convert( [], $output );
        if ( false !== stripos( $query, 'free_library_item_versions' ) ) {
            $ids = [];
            if ( preg_match( '/WHERE id IN \(([^)]+)\)/', $query, $m ) ) $ids = array_map( 'intval', explode( ',', $m[1] ) );
            return $this->convert( array_values( array_filter( $this->version_rows, static fn ( $row ) => in_array( (int) $row['id'], $ids, true ) ) ), $output );
        }
        if ( false !== stripos( $query, 'iarf_lms_syllabus_contributors' ) ) return $this->convert( [], $output );
        if ( false !== stripos( $query, 'iarf_lms_syllabus' ) ) {
            $course_id = $this->course_id_in( $query );
            $rows = $course_id ? array_values( array_filter( $this->syllabus_rows, static fn ( $row ) => (int) $row['course_id'] === $course_id ) ) : $this->syllabus_rows;
            return $this->convert( $rows, $output );
        }
        if ( false !== stripos( $query, 'iarf_lms_attachments' ) ) {
            $rows = $this->attachment_rows;
            if ( false !== stripos( $query, 'syllabus_id = 0' ) ) {
                $course_id = $this->course_id_in( $query );
                $rows = array_values( array_filter( $rows, static fn ( $row ) => (int) $row['course_id'] === $course_id && 0 === (int) $row['syllabus_id'] ) );
            } elseif ( preg_match( '/syllabus_id IN \(([^)]+)\)/', $query, $m ) ) {
                $ids = array_map( 'intval', explode( ',', $m[1] ) );
                $rows = array_values( array_filter( $rows, static fn ( $row ) => in_array( (int) $row['syllabus_id'], $ids, true ) ) );
            } else {
                $course_id = $this->course_id_in( $query );
                if ( $course_id ) $rows = array_values( array_filter( $rows, static fn ( $row ) => (int) $row['course_id'] === $course_id ) );
            }
            return $this->convert( $rows, $output );
        }
        return $this->convert( [], $output );
    }

    public function get_col( $query ) { return []; }
    public function query( $sql ) { return 1; }
    public function insert( ...$args ) { return 1; }
    public function update( ...$args ) { return 1; }
    public function delete( ...$args ) { return 1; }
}

$root = dirname( __DIR__ );
$services = $root . '/wp-content/plugins/iarf-network/inc/lms/services/';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once $services . 'class-course-preview-service.php';
require_once $services . 'class-syllabus-contract.php';
require_once $services . 'class-localization-service.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
require_once $services . 'class-course-service.php';
require_once $services . 'class-share-access.php';

$GLOBALS['wpdb'] = new Syllabus_Revision_Test_WPDB();
$wpdb = $GLOBALS['wpdb'];

$course_row = [
    'id' => 11, 'slug' => 'revision-course', 'title' => 'Working Draft Title', 'description' => 'Working description',
    'type' => 'self-paced', 'status' => 'published', 'instructor_id' => 501, 'manager_user_id' => 501,
    'access_mode' => 'members', 'requires_enrollment' => 0, 'image_url' => '', 'image_attachment_id' => 0,
    'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50,
    'catalogue_image_url' => '', 'catalogue_image_attachment_id' => 0, 'catalogue_image_thumbnail_path' => '',
    'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50, 'timezone' => 'UTC',
    'library_item_id' => 0, 'library_sync_mode' => 'owned', 'library_sync_error' => '', 'source_language' => 'en',
    'content_revision' => 5, 'published_revision_id' => 77, 'publication_state' => 'published', 'sync_state' => 'idle',
    'max_enrollment' => 0,
];
$wpdb->courses = [ 11 => $course_row ];

$syllabus_row = [
    'id' => 31, 'course_id' => 11, 'parent_id' => 0, 'slug' => 'session-one', 'title' => 'Working Session',
    'description' => 'Working session text', 'sort_order' => 0, 'calendar_event_id' => 0,
    'file_version_id' => 0, 'subtitle_version_id' => 0, 'gdrive_file_id' => '', 'subtitle_gdrive_id' => '',
    'subtitle_language' => 'en', 'is_encrypted' => 0, 'original_filename' => '', 'youtube_id' => '',
    'zoom_mode' => 'none', 'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '',
    'duration_minutes' => 60, 'publish_to_calendar' => 0, 'reminder_sent' => 0, 'start_date' => '2026-09-01 16:00:00',
    'library_sync_mode' => 'owned', 'library_item_id' => 0, 'image_attachment_id' => 0, 'image_thumbnail_path' => '',
    'image_position_x' => 50, 'image_position_y' => 50, 'image_fit' => null,
];
$wpdb->syllabus_rows = [ $syllabus_row ];

$material_row = [
    'id' => 51, 'course_id' => 11, 'syllabus_id' => 0, 'library_item_id' => 0, 'library_sync_mode' => 'owned',
    'url' => 'https://example.org/global-material', 'custom_title' => 'Global Material', 'title' => 'Global Material',
    'description' => 'Global text', 'sort_order' => 0, 'context' => 'reading', 'document_options' => null,
];
$session_attachment_row = [
    'id' => 52, 'course_id' => 11, 'syllabus_id' => 31, 'library_item_id' => 0, 'library_sync_mode' => 'owned',
    'url' => '', 'custom_title' => 'Session Handout', 'title' => 'Session Handout',
    'description' => '', 'sort_order' => 0, 'context' => 'reading', 'document_options' => null,
];
$wpdb->attachment_rows = [ $material_row, $session_attachment_row ];

$published_syllabus_row = $syllabus_row;
$published_syllabus_row['title'] = 'Published Session';
IARF_LMS_Publication_Service::$snapshots = [
    11 => [
        'course' => array_merge( $course_row, [ 'title' => 'Published Title', 'content_revision' => 4 ] ),
        'syllabus' => [ $published_syllabus_row ],
        'attachments' => [ $material_row ],
        'languages' => [],
        'localizations' => [],
        'media_tracks' => [],
        'course_relationships' => [ 'contributors' => [], 'organisers' => [] ],
        'syllabus_relationships' => [],
    ],
];

$controller_reflection = new ReflectionClass( 'IARF_LMS_API_Controller' );
$controller = $controller_reflection->newInstanceWithoutConstructor();
foreach ( [
    'course_service' => new IARF_Course_Service(),
    'localization_service' => new IARF_LMS_Localization_Service(),
    'publication_service' => new IARF_LMS_Publication_Service(),
] as $property => $value ) {
    $ref = new ReflectionProperty( 'IARF_LMS_API_Controller', $property );
    $ref->setAccessible( true );
    $ref->setValue( $controller, $value );
}

function srtest_course_read(): WP_REST_Response {
    global $controller;
    $response = $controller->get_course( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) );
    srtest_assert( $response instanceof WP_REST_Response, 'course read did not return a REST response' );
    return $response;
}

// Editor (course manager 501): working draft data plus the syllabus token.
$GLOBALS['srtest_current_user'] = 501;
$wpdb->write_snapshot_reads = 0;
$editor_data = srtest_course_read()->get_data();
srtest_assert( is_object( $editor_data ), 'editor course read has no body' );
srtest_assert( 'Working Session' === ( $editor_data->syllabus[0]->title ?? null ), 'editor did not read the working syllabus (published snapshot leak?)' );
srtest_assert( 1 === count( (array) ( $editor_data->course_materials ?? [] ) ), 'editor course_materials missing from course read' );
srtest_assert( property_exists( $editor_data, 'syllabus_revision' ), 'editor course read carries no syllabus_revision' );
$token = (string) ( $editor_data->syllabus_revision ?? '' );
srtest_assert( 1 === preg_match( '/^[0-9a-f]{64}$/', $token ), 'editor syllabus_revision is not a 64-char hex token' );
srtest_assert( $wpdb->write_snapshot_reads >= 1, 'editor course read took no write snapshot for its token' );

// The focused edit read hashes the same snapshot.
$edit_response = $controller->get_syllabus_edit( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) );
srtest_assert( $edit_response instanceof WP_REST_Response, 'focused edit read failed' );
$edit_data = $edit_response->get_data();
srtest_assert( ( $edit_data['syllabus_revision'] ?? null ) === $token, 'course-read token differs from focused edit read token' );

// A replacement preview reports the same current revision.
$course_service = new IARF_Course_Service();
$snapshot = $course_service->get_syllabus_write_snapshot( 11 );
srtest_assert( ! is_wp_error( $snapshot ), 'write snapshot read failed' );
srtest_assert( $token === IARF_LMS_Syllabus_Contract::revision( $snapshot['items'], $snapshot['revision_attachments'] ), 'course-read token differs from direct Contract revision of the write snapshot' );
$writable = IARF_LMS_Syllabus_Contract::writable_snapshot( $snapshot['items'], $snapshot['revision_attachments'] );
srtest_assert( ! is_wp_error( $writable ), 'writable snapshot failed' );
$preview_response = $controller->preview_syllabus( new WP_REST_Request(
    'POST',
    [ 'id' => 11 ],
    [ 'items' => $writable['items'], 'course_materials' => $writable['course_materials'], 'expected_revision' => 5 ]
) );
srtest_assert( $preview_response instanceof WP_REST_Response, 'syllabus preview failed' );
$preview_data = $preview_response->get_data();
srtest_assert( ( $preview_data['current_revision'] ?? null ) === $token, 'course-read token differs from preview current_revision' );

// Inserting an attachment row for the course changes the token everywhere.
$wpdb->attachment_rows[] = [
    'id' => 53, 'course_id' => 11, 'syllabus_id' => 31, 'library_item_id' => 0, 'library_sync_mode' => 'owned',
    'url' => '', 'custom_title' => 'Inserted Handout', 'title' => 'Inserted Handout',
    'description' => '', 'sort_order' => 1, 'context' => 'reading', 'document_options' => null,
];
$editor_data_after = srtest_course_read()->get_data();
$token_after = (string) ( $editor_data_after->syllabus_revision ?? '' );
srtest_assert( '' !== $token_after && $token_after !== $token, 'editor token did not change after inserting an attachment row' );
srtest_assert( 2 === count( (array) ( $editor_data_after->syllabus[0]->attachments ?? [] ) ), 'inserted attachment missing from editor course read syllabus' );
$edit_after = $controller->get_syllabus_edit( new WP_REST_Request( 'GET', [ 'id' => 11 ] ) )->get_data();
srtest_assert( ( $edit_after['syllabus_revision'] ?? null ) === $token_after, 'changed course-read token differs from focused edit read token' );

// Columns that jobs keep (the reminder cron, the Zoom recording webhook, calendar sync) do
// not make a held syllabus stale: an author's form must not be refused for them.
$GLOBALS['srtest_current_user'] = $editor_user ?? $GLOBALS['srtest_current_user'];
foreach ( [ 'reminder_sent' => 1, 'recording_url' => 'https://zoom.example.test/rec/1', 'calendar_event_id' => 77 ] as $column => $value ) {
    $wpdb->syllabus_rows[0][ $column ] = $value;
    $job_token = (string) ( srtest_course_read()->get_data()->syllabus_revision ?? '' );
    srtest_assert( $job_token === $token_after, "a job's {$column} write moved the syllabus token" );
}
// A meeting id that publication creates for a unit with auto-Zoom on is written back by a
// stale replacement, so it still moves the token.
$GLOBALS['srtest_current_user'] = $editor_user ?? $GLOBALS['srtest_current_user'];
$wpdb->syllabus_rows[0]['zoom_mode'] = 'generated';
$auto_zoom_token = (string) ( srtest_course_read()->get_data()->syllabus_revision ?? '' );
$wpdb->syllabus_rows[0]['zoom_meeting_id'] = '81234567890';
$meeting_token = (string) ( srtest_course_read()->get_data()->syllabus_revision ?? '' );
srtest_assert( '' !== $meeting_token && $meeting_token !== $auto_zoom_token, 'a new meeting id did not move the syllabus token' );

// Non-editors: learner and anonymous reads carry no token and take no write snapshot.
foreach ( [ 502, 0 ] as $non_editor ) {
    $GLOBALS['srtest_current_user'] = $non_editor;
    $wpdb->write_snapshot_reads = 0;
    $data = srtest_course_read()->get_data();
    srtest_assert( is_object( $data ) && ! property_exists( $data, 'syllabus_revision' ), "non-editor ({$non_editor}) course read leaked syllabus_revision" );
    srtest_assert( 0 === $wpdb->write_snapshot_reads, "non-editor ({$non_editor}) course read took a write snapshot" );
}
$GLOBALS['srtest_current_user'] = 502;
$learner_data = srtest_course_read()->get_data();
srtest_assert( 'Published Title' === ( $learner_data->title ?? null ), 'learner did not read the published snapshot course' );

srtest_assert( [] === $GLOBALS['srtest_warnings'], 'PHP warnings/notices were raised: ' . implode( ' | ', $GLOBALS['srtest_warnings'] ) );
echo "Course syllabus revision read tests passed ({$passes} assertions).\n";
