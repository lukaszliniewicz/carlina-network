<?php
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
final class WP_Error {
    private string $code; private $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id() { return 7; }
function get_post_type( $id ) { return isset( $GLOBALS['cover_assets'][$id] ) ? 'attachment' : ''; }
function get_post_mime_type( $id ) { return $GLOBALS['cover_assets'][$id]['mime'] ?? ''; }
function user_can( $user, $cap, $id = null ) { return ! empty( $GLOBALS['cover_assets'][$id]['permitted'] ); }
function get_post( $id ) { return (object) [ 'post_excerpt' => '', 'post_content' => '' ]; }
function wp_get_attachment_metadata( $id ) { return [ 'width' => 10, 'height' => 10 ]; }
function wp_get_attachment_url( $id ) { return 'https://example.test/' . $id . '.png'; }
function get_attached_file( $id ) { return '/tmp/' . $id . '.png'; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['cover_meta'][$id][$key] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['cover_meta'][$id][$key] = $value; return true; }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function wp_json_encode( $data ) { return json_encode( $data ); }
function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $key, $GLOBALS['cover_options'] ?? [] ) ) return false;
    $GLOBALS['cover_options'][$key] = $value;
    return true;
}
function get_option( $key, $default = false ) { return $GLOBALS['cover_options'][$key] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['cover_options'][$key] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['cover_options'][$key] ); return true; }
function rest_url( $path = '' ) { return 'https://example.test/' . ltrim( $path, '/' ); }
function wp_schedule_single_event( $timestamp, $hook, $args = [] ) { return true; }
class IARF_Media_Registry {
    public static function get_object_by_attachment_id( $id ) { return ! empty( $GLOBALS['cover_assets'][$id]['private'] ) ? [ 'id' => $id ] : null; }
    public static function get_references( $id ) { return []; }
}
class IARF_Media_Access_Policy {
    public static function can_view_object( $object, $refs, $actor ) { return ! empty( $GLOBALS['cover_assets'][$object['id']]['permitted'] ); }
    public static function is_public( $object, $refs ) { return ! empty( $GLOBALS['cover_assets'][$object['id']]['permitted'] ); }
}
class IARF_LMS_Course_Image_Media_Service {
    public static function delivery_fields( $id ) { return ! empty( $GLOBALS['cover_assets'][$id]['deliverable'] ) ? [ 'url' => 'https://example.test/' . $id . '.png' ] : null; }
    public static function is_network_attachment( $id ) { return ! empty( $GLOBALS['cover_assets'][$id]['private'] ); }
}
class IARF_Protected_Media_Ingest_Service {
    public static array $compensated = [];
    public static function compensate_attachment( $id ) { self::$compensated[] = $id; return true; }
}
class IARF_Image_Import_Service {
    public const DESTINATION_PROTECTED = 'protected';
    public const DEFAULT_MAX_BYTES = 8388608;
    public static int $calls = 0;
    public static bool $replay = false;
    public static array $keys = [];
    public static array $inputs = [];
    public function import( $destination, $params, $actor ) {
        self::$calls++;
        self::$keys[] = $params['idempotency_key'] ?? '';
        self::$inputs[] = $params;
        $id = 200;
        $GLOBALS['cover_assets'][$id] = [ 'mime' => 'image/png', 'permitted' => true, 'deliverable' => true ];
        return [ 'attachment_id' => $id, 'idempotency_replay' => self::$replay,
            'source_checksum_sha256' => str_repeat( 'a', 64 ), 'source_checksum_available' => true,
            'processed_checksum_sha256' => str_repeat( 'b', 64 ) ];
    }
}
class IARF_Course_Service {
    public static object $course;
    public static array $rows = [];
    public static array $writes = [];
    public static array $syllabus_writes = [];
    public static bool $fail_write = false;
    public static bool $uncertain_write = false;
    public static bool $unknown_write = false;
    public static bool $advance_after_write = false;
    public static bool $advance_between_readbacks = false;
    public static bool $fail_readback_after_write = false;
    public static bool $fail_snapshot_after_write = false;
    public static bool $after_write = false;
    public function get_course_record( $id ) {
        if ( self::$after_write && self::$fail_readback_after_write ) return null;
        return 5 === (int) $id ? clone self::$course : null;
    }
    public function get_syllabus_write_snapshot( $id ) {
        if ( self::$after_write && self::$fail_snapshot_after_write ) return new WP_Error( 'snapshot_unavailable', '', [ 'status' => 503 ] );
        if ( self::$after_write && self::$advance_between_readbacks ) {
            self::$advance_between_readbacks = false;
            self::$course->content_revision++;
            self::$rows[0]['image_attachment_id'] = 300;
        }
        return [ 'items' => self::$rows, 'course_materials' => [], 'revision_attachments' => [] ];
    }
    public function update_course( $id, $write, &$applied_content_revision = null ) {
        $applied_content_revision = null;
        if ( self::$unknown_write ) return new WP_Error( 'unknown_write_outcome', '', null );
        if ( self::$fail_write ) return new WP_Error( 'course_update_failed', '', [ 'status' => 500 ] );
        if ( self::$uncertain_write ) return new WP_Error( 'course_commit_failed', '', [ 'status' => 503, 'reconciliation_required' => true, 'retryable' => false ] );
        if ( $write['expected_revision'] !== self::$course->content_revision ) return new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
        self::$writes[] = $write;
        foreach ( $write as $key => $value ) {
            if ( 'expected_revision' === $key ) continue;
            if ( 'image_position' === $key || 'catalogue_image_position' === $key ) {
                self::$course->{$key . '_x'} = $value['x']; self::$course->{$key . '_y'} = $value['y'];
            } else self::$course->$key = $value;
        }
        self::$course->content_revision++;
        $applied_content_revision = self::$course->content_revision;
        self::$after_write = true;
        if ( self::$advance_after_write ) {
            self::$course->content_revision += 2;
            if ( array_key_exists( 'image_attachment_id', $write ) ) self::$course->image_attachment_id = 300;
            if ( array_key_exists( 'header_image_fit', $write ) ) self::$course->header_image_fit = 'contain' === $write['header_image_fit'] ? 'cover' : 'contain';
        }
        return true;
    }
    public function update_syllabus( $id, $items, $materials, $expected_revision, &$created_ids = null, &$applied_content_revision = null ) {
        $created_ids = [];
        $applied_content_revision = null;
        if ( self::$fail_write ) return new WP_Error( 'syllabus_update_failed', '', [ 'status' => 500 ] );
        if ( self::$uncertain_write ) return new WP_Error( 'syllabus_commit_failed', '', [ 'status' => 503, 'reconciliation_required' => true, 'retryable' => false ] );
        if ( $expected_revision !== self::$course->content_revision ) return new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
        self::$syllabus_writes[] = [ 'items' => $items, 'materials' => $materials, 'expected_revision' => $expected_revision ];
        self::$rows = $items; self::$course->content_revision++;
        $applied_content_revision = self::$course->content_revision;
        self::$after_write = true;
        if ( self::$advance_after_write ) {
            self::$course->content_revision += 2;
            self::$rows[0]['image_attachment_id'] = 300;
            if ( array_key_exists( 'image_fit', self::$rows[0] ) ) self::$rows[0]['image_fit'] = 'cover' === self::$rows[0]['image_fit'] ? 'contain' : 'cover';
        }
        return true;
    }
}
final class CoverLayout_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $ready = true;
    public function prepare( $sql, ...$args ) { return (string) $sql; }
    public function get_var( $sql ) { return $this->ready ? 'header_layout' : null; }
}
class IARF_LMS_Syllabus_Contract {
    public static int $patch_calls = 0;
    public static function normalize_image_fit( $value ) { return is_string( $value ) && in_array( $value, [ 'contain', 'cover' ], true ) ? $value : null; }
    public static function normalize_header_layout( $value ) { return is_string( $value ) && in_array( $value, [ 'immersive', 'split' ], true ) ? $value : null; }
    public static function build_patch_replacement( $params, $rows, $attachments, $id ) {
        self::$patch_calls++;
        foreach ( $rows as &$row ) {
            if ( (int) $row['id'] !== $id ) continue;
            if ( array_key_exists( 'image_attachment_id', $params ) ) {
                if ( $row['image_attachment_id'] !== $params['image_attachment_id'] && ! isset( $params['image_position'] ) ) {
                    $row['image_position_x'] = 50; $row['image_position_y'] = 50;
                }
                $row['image_attachment_id'] = $params['image_attachment_id'];
            }
            if ( isset( $params['image_position'] ) ) {
                $row['image_position_x'] = $params['image_position']['x']; $row['image_position_y'] = $params['image_position']['y'];
            }
            if ( array_key_exists( 'image_fit', $params ) ) $row['image_fit'] = $params['image_fit'];
            if ( array_key_exists( 'header_layout', $params ) ) $row['header_layout'] = $params['header_layout'];
            return [ 'items' => $rows, 'course_materials' => [] ];
        }
        return new WP_Error( 'foreign_syllabus_id', '', [ 'status' => 400 ] );
    }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-cover-service.php';
final class CoverRequest implements ArrayAccess {
    private array $route; private array $body;
    public function __construct( array $body = [], array $route = [] ) { $this->body = $body; $this->route = $route + [ 'id' => 5 ]; }
    public function get_json_params() { return $this->body; }
    public function offsetExists( $key ): bool { return array_key_exists( $key, $this->route ); }
    public function offsetGet( $key ): mixed { return $this->route[$key] ?? null; }
    public function offsetSet( $key, $value ): void { $this->route[$key] = $value; }
    public function offsetUnset( $key ): void { unset( $this->route[$key] ); }
}
function cover_assert( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-cover-mutation-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-cover-upload-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-cover-controller.php';
$GLOBALS['cover_assets'] = [ 100 => [ 'mime' => 'image/png', 'permitted' => true, 'deliverable' => true ],
    101 => [ 'mime' => 'image/png', 'permitted' => false, 'deliverable' => true, 'private' => true ],
    102 => [ 'mime' => 'application/pdf', 'permitted' => true, 'deliverable' => true ] ];
IARF_Course_Service::$course = (object) [ 'id' => 5, 'content_revision' => 3, 'image_attachment_id' => 100, 'image_url' => 'stale',
    'image_thumbnail_path' => 'stale', 'image_position_x' => 20, 'image_position_y' => 30,
    'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => '', 'catalogue_image_thumbnail_path' => '',
    'catalogue_image_position_x' => 40, 'catalogue_image_position_y' => 60, 'cover_mode' => 'fixed', 'header_layout' => 'immersive', 'header_image_fit' => 'contain' ];
IARF_Course_Service::$rows = [ [ 'id' => 8, 'image_attachment_id' => 100, 'image_position_x' => 30, 'image_position_y' => 70 ] ];
$GLOBALS['cover_options'] = [ 'iarf_lms_localization_migration_pending' => '0' ];
$service = new IARF_LMS_Cover_Mutation_Service( new IARF_Course_Service() );
$result = $service->update( 5, [ 'target' => 'catalogue_image', 'expected_revision' => 3, 'attachment_id' => 100, 'image_position' => [ 'x' => 0, 'y' => 100 ] ], 7 );
cover_assert( ! is_wp_error( $result ) && 100 === $result['effective_attachment_id'] && 0.0 === $result['image_position']['x'], 'catalogue assignment failed' );
cover_assert( IARF_Course_Service::$course->image_url === 'stale' && IARF_Course_Service::$rows[0]['image_attachment_id'] === 100, 'catalogue assignment crossed target' );
$result = $service->update( 5, [ 'target' => 'catalogue_image', 'expected_revision' => 4, 'attachment_id' => 0 ], 7 );
cover_assert( 0 === $result['attachment_id'] && 100 === $result['effective_attachment_id'] && '' === IARF_Course_Service::$course->catalogue_image_url, 'catalogue clear did not fall back' );
$result = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8, 'expected_revision' => 5, 'attachment_id' => 0 ], 7 );
cover_assert( 0 === $result['attachment_id'] && 50.0 === $result['image_position']['x'] && 100 === IARF_Course_Service::$course->image_attachment_id, 'session clear crossed target or missed crop reset' );
cover_assert( is_wp_error( $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 99, 'expected_revision' => 6, 'attachment_id' => 100 ], 7 ) ), 'foreign syllabus accepted' );
cover_assert( is_wp_error( $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => 6, 'attachment_id' => 101 ], 7 ) ), 'private inaccessible image accepted' );
cover_assert( is_wp_error( $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => 6, 'attachment_id' => 102 ], 7 ) ), 'non-image accepted' );
$writes_before_invalid_fit = count( IARF_Course_Service::$writes );
$invalid_fit = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => 6, 'header_image_fit' => 'fill' ], 7 );
cover_assert( is_wp_error( $invalid_fit ) && 400 === $invalid_fit->get_error_data()['status']
    && $writes_before_invalid_fit === count( IARF_Course_Service::$writes ), 'invalid fit was not rejected before mutation' );
$catalogue_fit = $service->update( 5, [ 'target' => 'catalogue_image', 'expected_revision' => 6, 'header_image_fit' => 'cover' ], 7 );
cover_assert( is_wp_error( $catalogue_fit ) && 400 === $catalogue_fit->get_error_data()['status']
    && $writes_before_invalid_fit === count( IARF_Course_Service::$writes ), 'fit was accepted for catalogue_image or mutated the course' );
$session_fit = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8, 'expected_revision' => 6, 'header_image_fit' => 'cover' ], 7 );
cover_assert( is_wp_error( $session_fit ) && 400 === $session_fit->get_error_data()['status']
    && $writes_before_invalid_fit === count( IARF_Course_Service::$writes ), 'fit was accepted for session_cover or mutated the course' );
$wrong_image_fit = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => 6, 'image_fit' => 'cover' ], 7 );
cover_assert( is_wp_error( $wrong_image_fit ) && 'image_fit_requires_session_cover' === $wrong_image_fit->get_error_code(), 'session image_fit was accepted for course_cover' );
$controller = new IARF_LMS_Course_Cover_Controller( new IARF_Course_Service(), static fn( $id ) => $id === 5 );
cover_assert( 'forbidden' === $controller->get_cover( new CoverRequest( [], [ 'id' => 6 ] ) )->get_error_code(), 'read authorization missing' );
$read = $controller->get_cover( new CoverRequest() );
cover_assert( count( $read['session_covers'] ) === 1 && ! isset( $read['items'] ) && $read['content_revision'] === 6, 'bounded read failed' );
$original_rows = IARF_Course_Service::$rows;
IARF_Course_Service::$rows = [
    [ 'id' => 20, 'parent_id' => 0, 'image_attachment_id' => 100, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover', 'header_layout' => 'split' ],
    [ 'id' => 21, 'parent_id' => 20, 'image_attachment_id' => 200, 'image_position_x' => 1, 'image_position_y' => 99, 'image_fit' => 'contain', 'header_layout' => 'immersive' ],
];
$inherited_read = $controller->get_cover( new CoverRequest() );
$top_cover = $inherited_read['session_covers'][0];
$occurrence_cover = $inherited_read['session_covers'][1];
cover_assert( 20 === $top_cover['syllabus_id'] && 0 === $top_cover['parent_id'] && 20 === $top_cover['cover_syllabus_id']
    && false === $top_cover['inherited'] && 100 === $top_cover['attachment_id'], 'top-level cover owner was not reported' );
cover_assert( 21 === $occurrence_cover['syllabus_id'] && 20 === $occurrence_cover['parent_id']
    && 20 === $occurrence_cover['cover_syllabus_id'] && true === $occurrence_cover['inherited']
    && 100 === $occurrence_cover['attachment_id'] && [ 'x' => 33.0, 'y' => 67.0 ] === $occurrence_cover['image_position'],
    'Cover GET exposed legacy child art or missed the parent crop and owner' );
cover_assert( 'cover' === $top_cover['image_fit'] && 'cover' === $top_cover['effective_image_fit']
    && 'cover' === $occurrence_cover['image_fit'] && 'cover' === $occurrence_cover['effective_image_fit'], 'Cover GET did not report inherited owner fit' );
cover_assert( 'split' === $top_cover['header_layout'] && 'split' === $top_cover['effective_header_layout']
    && 'split' === $occurrence_cover['header_layout'] && 'split' === $occurrence_cover['effective_header_layout'],
    'Cover GET did not report the parent session layout to its occurrence' );
cover_assert( ! array_key_exists( 'image_attachment_id', $occurrence_cover ) && ! array_key_exists( 'legacy_image_attachment_id', $occurrence_cover ),
    'Cover GET returned raw child artwork' );
foreach ( [ 103, 104 ] as $asset_id ) $GLOBALS['cover_assets'][$asset_id] = [ 'mime' => 'image/png', 'permitted' => true, 'deliverable' => true ];
IARF_Course_Service::$course->cover_mode = 'schedule';
$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );
IARF_Course_Service::$rows = [
    [ 'id' => 20, 'parent_id' => 0, 'title' => 'Parent session', 'start_date' => $future, 'duration_minutes' => 60,
        'image_attachment_id' => 103, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover' ],
    [ 'id' => 21, 'parent_id' => 20, 'title' => 'Occurrence caption', 'start_date' => $future, 'duration_minutes' => 60,
        'image_attachment_id' => 104, 'image_position_x' => 1, 'image_position_y' => 99, 'image_fit' => 'contain' ],
];
$scheduled_read = $controller->get_cover( new CoverRequest() );
cover_assert( 'session_cover' === $scheduled_read['effective_hero']['source'] && 103 === $scheduled_read['effective_hero']['attachment_id']
    && [ 'x' => 33.0, 'y' => 67.0 ] === $scheduled_read['effective_hero']['image_position']
    && 21 === $scheduled_read['effective_hero']['session_id'] && 'Occurrence caption' === $scheduled_read['effective_hero']['session_title']
    && 'upcoming' === $scheduled_read['effective_hero']['phase'] && 103 === $scheduled_read['catalogue_image']['effective_attachment_id'],
    'scheduled hero or catalogue used child legacy artwork or lost the selected occurrence caption' );
cover_assert( 'cover' === $scheduled_read['effective_hero']['image_fit'] && 'cover' === $scheduled_read['effective_hero']['effective_image_fit'], 'scheduled cover GET hero lost the parent image fit' );
IARF_Course_Service::$rows[0]['image_attachment_id'] = 0;
$coverless_parent_read = $controller->get_cover( new CoverRequest() );
$coverless_occurrence = $coverless_parent_read['session_covers'][1];
cover_assert( 20 === $coverless_occurrence['cover_syllabus_id'] && 0 === $coverless_occurrence['attachment_id']
    && [ 'x' => 33.0, 'y' => 67.0 ] === $coverless_occurrence['image_position'] && 'cover' === $coverless_occurrence['image_fit'],
    'Cover GET exposed occurrence art when its parent had no image' );
cover_assert( 'course_cover' === $coverless_parent_read['effective_hero']['source'] && null === $coverless_parent_read['effective_hero']['image_fit']
    && 'contain' === $coverless_parent_read['effective_hero']['effective_image_fit']
    && 21 === $coverless_parent_read['effective_hero']['session_id'] && 'Occurrence caption' === $coverless_parent_read['effective_hero']['session_title'],
    'Course-art hero fallback retained an undelivered parent fit or lost selected occurrence provenance' );
IARF_Course_Service::$course->cover_mode = 'fixed';
IARF_Course_Service::$rows = $original_rows;
$read_fit = $read['course_cover']['header_image_fit'] ?? null;
cover_assert( 'contain' === $read_fit, 'cover GET did not return normalized default fit' );
IARF_Course_Service::$course->header_image_fit = 'invalid';
$legacy_fit_read = $controller->get_cover( new CoverRequest() );
cover_assert( 'contain' === $legacy_fit_read['course_cover']['header_image_fit'], 'cover GET did not normalize an invalid legacy fit' );
IARF_Course_Service::$course->header_image_fit = 'contain';
$schema = $controller->schema( new CoverRequest( [], [ 'operation' => 'update' ] ) );
cover_assert( isset( $schema['properties']['target'] ) && [ 'contain', 'cover' ] === $schema['properties']['header_image_fit']['enum'], 'update schema fit enum unavailable' );
cover_assert( [ 'contain', 'cover', null ] === $schema['properties']['image_fit']['enum'], 'session cover image_fit schema enum unavailable' );
cover_assert( [ 'immersive', 'split', null ] === $schema['properties']['header_layout']['enum'] && [ 'string', 'null' ] === $schema['properties']['header_layout']['type'], 'session cover header_layout schema enum unavailable' );
cover_assert( str_contains( $schema['properties']['header_layout']['description'] ?? '', 'session_cover' ) && str_contains( $schema['properties']['header_layout']['description'] ?? '', 'inherit' ), 'header_layout schema does not explain null inheritance' );
cover_assert( str_contains( $schema['properties']['target']['description'] ?? '', 'parent session' ), 'cover schema does not explain session_cover ownership' );
$import_schema = $controller->schema( new CoverRequest( [], [ 'operation' => 'import' ] ) );
cover_assert( str_contains( $import_schema['properties']['assignment_target']['description'] ?? '', 'parent session' ), 'import schema does not explain session_cover ownership' );
cover_assert( [ 'immersive', 'split', null ] === $import_schema['properties']['header_layout']['enum'] && [ 'string', 'null' ] === $import_schema['properties']['header_layout']['type'], 'import schema does not expose nullable session header_layout' );
cover_assert( str_contains( $import_schema['properties']['header_layout']['description'] ?? '', 'session_cover' ) && str_contains( $import_schema['properties']['header_layout']['description'] ?? '', 'inherit' ), 'import header_layout schema does not explain session-only inheritance' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';
$mcp_cover_schema_method = new ReflectionMethod( IARF_MCP_LMS_Tools::class, 'cover_body_schema' );
$mcp_cover_schema = $mcp_cover_schema_method->invoke( null );
cover_assert( [ 'contain', 'cover' ] === $mcp_cover_schema['properties']['header_image_fit']['enum'], 'MCP covers schema did not expose the fit enum' );
cover_assert( [ 'contain', 'cover', null ] === $mcp_cover_schema['properties']['image_fit']['enum'], 'MCP covers schema did not expose nullable session image_fit' );
cover_assert( [ 'immersive', 'split', null ] === $mcp_cover_schema['properties']['header_layout']['enum'] && [ 'string', 'null' ] === $mcp_cover_schema['properties']['header_layout']['type'], 'MCP covers schema did not expose nullable session header_layout' );
cover_assert( str_contains( $mcp_cover_schema['properties']['header_layout']['description'] ?? '', 'session_cover' ), 'MCP header_layout schema does not explain session_cover inheritance' );
cover_assert( str_contains( $mcp_cover_schema['properties']['header_layout']['description'] ?? '', 'start_upload' ), 'MCP header_layout schema does not explain the staged-upload session restriction' );
cover_assert( 'unknown_cover_field' === $controller->update( new CoverRequest( [ 'target' => 'course_cover', 'expected_revision' => 6, 'status' => 'published' ] ) )->get_error_code(), 'unknown update field accepted' );
cover_assert( 'assignment_target_required' === $controller->import_image( new CoverRequest( [ 'source_url' => 'https://example.test/a.png' ] ) )->get_error_code(), 'implicit import assignment accepted' );
$adapter = new IARF_LMS_Course_Image_Import_Service();
cover_assert( 'expected_revision_required' === $adapter->import( 5, [ 'source_url' => 'https://example.test/a.png', 'assignment_target' => 'course_cover' ], 7 )->get_error_code() && 0 === IARF_Image_Import_Service::$calls, 'missing revision acquired media' );
cover_assert( 'course_revision_conflict' === $adapter->import( 5, [ 'source_url' => 'https://example.test/a.png', 'assignment_target' => 'course_cover', 'expected_revision' => 5 ], 7 )->get_error_code() && 0 === IARF_Image_Import_Service::$calls, 'stale revision acquired media' );
cover_assert( 'conflicting_assignment_target' === $adapter->import( 5, [ 'attachment_id' => 100, 'assignment_target' => 'catalogue_image', 'attach_to_course' => true, 'expected_revision' => 6 ], 7 )->get_error_code(), 'contradictory legacy flag accepted' );
$upload_importer = new class {
    public int $calls = 0;
    public function import( $course_id, $params, $actor ) { $this->calls++; return new WP_Error( 'unexpected_upload_import', '', [ 'status' => 500 ] ); }
};
IARF_Course_Service::$rows = [
    [ 'id' => 20, 'parent_id' => 0, 'image_attachment_id' => 100, 'image_position_x' => 33, 'image_position_y' => 67 ],
    [ 'id' => 21, 'parent_id' => 20, 'image_attachment_id' => 200, 'image_position_x' => 1, 'image_position_y' => 99 ],
];
$revision = IARF_Course_Service::$course->content_revision;
$preflight_error = $service->preflight( 5, 'session_cover', 21, $revision );
cover_assert( is_wp_error( $preflight_error ) && 'occurrence_cover_inherited' === $preflight_error->get_error_code()
    && 400 === $preflight_error->get_error_data()['status'] && 20 === $preflight_error->get_error_data()['parent_session_id']
    && '/syllabus_id' === $preflight_error->get_error_data()['path'], 'shared preflight did not identify the parent session' );
$writes_before_child_rejection = count( IARF_Course_Service::$writes );
$syllabus_writes_before_child_rejection = count( IARF_Course_Service::$syllabus_writes );
$patch_calls_before_child_rejection = IARF_LMS_Syllabus_Contract::$patch_calls;
$child_mutation = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 21,
    'expected_revision' => $revision, 'attachment_id' => 100 ], 7 );
cover_assert( is_wp_error( $child_mutation ) && 'occurrence_cover_inherited' === $child_mutation->get_error_code()
    && 20 === $child_mutation->get_error_data()['parent_session_id']
    && $writes_before_child_rejection === count( IARF_Course_Service::$writes )
    && $syllabus_writes_before_child_rejection === count( IARF_Course_Service::$syllabus_writes )
    && $patch_calls_before_child_rejection === IARF_LMS_Syllabus_Contract::$patch_calls,
    'child cover mutation reached the syllabus writer' );
$import_calls_before_child_rejection = IARF_Image_Import_Service::$calls;
$child_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/child.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 21, 'expected_revision' => $revision ], 7 );
cover_assert( is_wp_error( $child_import ) && 'occurrence_cover_inherited' === $child_import->get_error_code()
    && 20 === $child_import->get_error_data()['parent_session_id']
    && $import_calls_before_child_rejection === IARF_Image_Import_Service::$calls,
    'child image import acquired an asset before the shared preflight' );
$uploader = new IARF_LMS_Cover_Upload_Service( new IARF_Course_Service(), $upload_importer,
    static fn( $course_id, $actor ) => 5 === (int) $course_id && 7 === (int) $actor, sys_get_temp_dir() . '/iarf-cover-contract-test' );
$GLOBALS['cover_options'] = [ 'iarf_lms_localization_migration_pending' => '0' ];
$child_upload_start = $uploader->start( 5, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 21,
    'expected_revision' => $revision, 'file_name' => 'child.png', 'file_type' => 'image/png', 'file_size' => 12,
    'idempotency_key' => 'occurrence-start-test' ], 7 );
cover_assert( is_wp_error( $child_upload_start ) && 'occurrence_cover_inherited' === $child_upload_start->get_error_code()
    && 20 === $child_upload_start->get_error_data()['parent_session_id']
    && ! array_filter( array_keys( $GLOBALS['cover_options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ),
    'staged upload start did not reject an occurrence before creating a ticket' );
$upload_id = str_repeat( 'a', 64 );
$GLOBALS['cover_options']['iarf_lms_cover_upload_' . $upload_id] = [ 'course_id' => 5, 'actor' => 7, 'phase' => 'received',
    'expires_at' => time() + 3600, 'params' => [ 'assignment_target' => 'session_cover', 'syllabus_id' => 21,
        'expected_revision' => $revision, 'file_size' => 12 ], 'source_checksum_sha256' => str_repeat( 'b', 64 ) ];
$child_upload_complete = $uploader->complete( 5, $upload_id, 7 );
cover_assert( is_wp_error( $child_upload_complete ) && 'occurrence_cover_inherited' === $child_upload_complete->get_error_code()
    && 20 === $child_upload_complete->get_error_data()['parent_session_id'] && 0 === $upload_importer->calls
    && $writes_before_child_rejection === count( IARF_Course_Service::$writes )
    && 'received' === $GLOBALS['cover_options']['iarf_lms_cover_upload_' . $upload_id]['phase'],
    'staged upload completion reached asset import before occurrence preflight' );
IARF_Course_Service::$rows = $original_rows;
IARF_Course_Service::$fail_write = true;
$failed = $adapter->import( 5, [ 'source_url' => 'https://example.test/a.png', 'assignment_target' => 'course_cover', 'expected_revision' => 6 ], 7 );
cover_assert( is_wp_error( $failed ) && IARF_Protected_Media_Ingest_Service::$compensated === [ 200 ], 'new failed import not compensated' );
IARF_Image_Import_Service::$replay = true;
$failed = $adapter->import( 5, [ 'source_url' => 'https://example.test/a.png', 'assignment_target' => 'course_cover', 'expected_revision' => 6 ], 7 );
cover_assert( is_wp_error( $failed ) && count( IARF_Protected_Media_Ingest_Service::$compensated ) === 1, 'replayed import was deleted' );
IARF_Course_Service::$fail_write = false;
$imported = $controller->import_image( new CoverRequest( [ 'source_url' => 'https://example.test/a.png', 'assignment_target' => 'none' ] ) );
cover_assert( $imported['save_state'] === 'imported' && $imported['source_checksum_sha256'] === str_repeat( 'a', 64 ), 'compact checksum receipt failed' );
$key_none = end( IARF_Image_Import_Service::$keys );
IARF_Image_Import_Service::$replay = false;
$assigned = $controller->import_image( new CoverRequest( [ 'source_url' => 'https://example.test/a.png', 'assignment_target' => 'catalogue_image', 'expected_revision' => 6 ] ) );
cover_assert( $assigned['target'] === 'catalogue_image' && $assigned['attachment_id'] === 200 && $assigned['content_revision'] === 7, 'explicit catalogue import failed' );
cover_assert( $key_none !== end( IARF_Image_Import_Service::$keys ) && 100 === IARF_Course_Service::$course->image_attachment_id, 'import target leaked into another image or reused idempotency key' );
$legacy = $adapter->import( 5, [ 'attachment_id' => 100, 'expected_revision' => 7 ], 7 );
cover_assert( ! is_wp_error( $legacy ) && $legacy['attached_to_course'] === true && $legacy['assignment_target'] === 'course_cover', 'legacy attach_to_course default changed' );
$before = count( IARF_Protected_Media_Ingest_Service::$compensated );
IARF_Course_Service::$fail_write = true;
$reused_failure = $adapter->import( 5, [ 'attachment_id' => 100, 'assignment_target' => 'course_cover', 'expected_revision' => 8 ], 7 );
cover_assert( is_wp_error( $reused_failure ) && count( IARF_Protected_Media_Ingest_Service::$compensated ) === $before, 'reused attachment was deleted after failed assignment' );
IARF_Course_Service::$fail_write = false;
$GLOBALS['cover_assets'][300] = [ 'mime' => 'image/png', 'permitted' => true, 'deliverable' => true ];
IARF_Course_Service::$course->image_attachment_id = 0;
IARF_Course_Service::$course->image_url = '';
IARF_Course_Service::$course->image_thumbnail_path = '';
IARF_Course_Service::$course->catalogue_image_attachment_id = 0;
IARF_Course_Service::$course->catalogue_image_url = '';
IARF_Course_Service::$course->catalogue_image_thumbnail_path = '';
IARF_Course_Service::$course->catalogue_image_position_x = 40;
IARF_Course_Service::$course->catalogue_image_position_y = 60;
IARF_Course_Service::$rows = [ [ 'id' => 8, 'start_date' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
    'duration_minutes' => 60, 'image_attachment_id' => 300, 'image_position_x' => 15, 'image_position_y' => 85 ] ];
$read = $controller->get_cover( new CoverRequest() );
cover_assert( 300 === $read['effective_hero']['attachment_id'] && 'upcoming' === $read['effective_hero']['phase']
    && 300 === $read['catalogue_image']['effective_attachment_id']
    && 40.0 === $read['catalogue_image']['image_position']['x'], 'blank manual catalogue did not use next hero with independent crop' );
$before_revision = IARF_Course_Service::$course->content_revision;
$result = $service->update( 5, [ 'target' => 'catalogue_image', 'expected_revision' => $before_revision, 'attachment_id' => 0 ], 7 );
cover_assert( ! is_wp_error( $result ) && 300 === $result['effective_attachment_id']
    && $before_revision + 1 === $result['content_revision'], 'catalogue mutation fallback missed next hero or committed revision' );

$before_revision = IARF_Course_Service::$course->content_revision;
$fit_only = $controller->update( new CoverRequest( [ 'target' => 'course_cover', 'expected_revision' => $before_revision, 'header_image_fit' => 'cover' ] ) );
$fit_only_write = IARF_Course_Service::$writes[array_key_last( IARF_Course_Service::$writes )];
cover_assert( ! is_wp_error( $fit_only ) && $before_revision + 1 === $fit_only['content_revision']
    && 'cover' === $fit_only['header_image_fit'] && 'cover' === $fit_only_write['header_image_fit']
    && [ 'expected_revision', 'header_image_fit' ] === array_keys( $fit_only_write ), 'course_cover fit-only guarded write failed' );
$fit_read = $controller->get_cover( new CoverRequest() );
cover_assert( 'cover' === $fit_read['course_cover']['header_image_fit'], 'course_cover fit-only write did not read back through the API' );

IARF_Course_Service::$advance_after_write = true;
$before_revision = IARF_Course_Service::$course->content_revision;
$course_advanced = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $before_revision,
    'attachment_id' => 100, 'header_image_fit' => 'contain' ], 7 );
cover_assert( ! is_wp_error( $course_advanced ) && $before_revision + 1 === $course_advanced['content_revision']
    && $before_revision + 3 === $course_advanced['observed_content_revision']
    && 100 === $course_advanced['requested_assignment']['attachment_id']
    && 'contain' === $course_advanced['requested_assignment']['header_image_fit']
    && 100 === $course_advanced['attachment_id'] && 300 === $course_advanced['observed_state']['attachment_id'],
    'course n+2 readback mislabeled the committed assignment or revision' );
cover_assert( 'contain' === $course_advanced['header_image_fit'] && 'cover' === $course_advanced['observed_state']['header_image_fit'],
    'course n+2 readback mislabeled requested and observed image fit' );
$before_revision = IARF_Course_Service::$course->content_revision;
$session_advanced = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => $before_revision, 'attachment_id' => 100 ], 7 );
cover_assert( ! is_wp_error( $session_advanced ) && $before_revision + 1 === $session_advanced['content_revision']
    && $before_revision + 3 === $session_advanced['observed_content_revision']
    && 8 === $session_advanced['syllabus_id'] && 100 === $session_advanced['attachment_id']
    && 300 === $session_advanced['observed_state']['attachment_id'],
    'session n+2 readback mislabeled the committed assignment or revision' );
IARF_Course_Service::$advance_after_write = false;

$before_revision = IARF_Course_Service::$course->content_revision;
$before_imports = IARF_Image_Import_Service::$calls;
$before_writes = count( IARF_Course_Service::$writes ) + count( IARF_Course_Service::$syllabus_writes );
$before_compensation = count( IARF_Protected_Media_Ingest_Service::$compensated );
IARF_Course_Service::$after_write = false;
IARF_Course_Service::$advance_between_readbacks = true;
$session_revision_race = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-race.png',
    'assignment_target' => 'session_cover', 'syllabus_id' => 8, 'expected_revision' => $before_revision ], 7 );
$session_race_data = is_wp_error( $session_revision_race ) ? $session_revision_race->get_error_data() : [];
cover_assert( is_wp_error( $session_revision_race ) && 'session_cover_readback_failed' === $session_revision_race->get_error_code()
    && true === $session_race_data['assignment_committed'] && $before_revision + 1 === $session_race_data['content_revision']
    && 200 === $session_race_data['attachment_id'] && ! isset( $session_race_data['observed_content_revision'] )
    && $before_revision + 2 === IARF_Course_Service::$course->content_revision && 300 === IARF_Course_Service::$rows[0]['image_attachment_id'],
    'session revision race did not return the n+1 committed receipt after an n+2 syllabus read' );
cover_assert( IARF_Image_Import_Service::$calls === $before_imports + 1
    && count( IARF_Course_Service::$writes ) + count( IARF_Course_Service::$syllabus_writes ) === $before_writes + 1
    && count( IARF_Protected_Media_Ingest_Service::$compensated ) === $before_compensation,
    'session revision race retried the write or compensated its committed asset' );

IARF_Course_Service::$after_write = false;
$before_revision = IARF_Course_Service::$course->content_revision;
$before_imports = IARF_Image_Import_Service::$calls;
$before_writes = count( IARF_Course_Service::$writes ) + count( IARF_Course_Service::$syllabus_writes );
IARF_Course_Service::$advance_between_readbacks = true;
$catalogue_revision_race = $service->update( 5, [ 'target' => 'catalogue_image', 'attachment_id' => 0,
    'expected_revision' => $before_revision ], 7 );
$catalogue_race_data = is_wp_error( $catalogue_revision_race ) ? $catalogue_revision_race->get_error_data() : [];
cover_assert( is_wp_error( $catalogue_revision_race ) && 'catalogue_cover_readback_failed' === $catalogue_revision_race->get_error_code()
    && true === $catalogue_race_data['assignment_committed'] && $before_revision + 1 === $catalogue_race_data['content_revision']
    && 0 === $catalogue_race_data['attachment_id'] && ! isset( $catalogue_race_data['observed_content_revision'] )
    && $before_revision + 2 === IARF_Course_Service::$course->content_revision && 300 === IARF_Course_Service::$rows[0]['image_attachment_id'],
    'catalogue fallback revision race did not return the n+1 committed receipt after an n+2 syllabus read' );
cover_assert( IARF_Image_Import_Service::$calls === $before_imports
    && count( IARF_Course_Service::$writes ) + count( IARF_Course_Service::$syllabus_writes ) === $before_writes + 1,
    'catalogue fallback revision race imported an asset or retried the write' );

$before_compensation = count( IARF_Protected_Media_Ingest_Service::$compensated );
IARF_Course_Service::$after_write = false;
IARF_Course_Service::$fail_readback_after_write = true;
$committed = $adapter->import( 5, [ 'source_url' => 'https://example.test/committed.png',
    'assignment_target' => 'course_cover', 'expected_revision' => IARF_Course_Service::$course->content_revision ], 7 );
cover_assert( is_wp_error( $committed ) && 'course_cover_readback_failed' === $committed->get_error_code()
    && 503 === $committed->get_error_data()['status'] && false === $committed->get_error_data()['retryable']
    && true === $committed->get_error_data()['reconciliation_required']
    && true === $committed->get_error_data()['assignment_committed']
    && 200 === $committed->get_error_data()['attachment_id']
    && count( IARF_Protected_Media_Ingest_Service::$compensated ) === $before_compensation,
    'committed course assignment lost asset or reconciliation receipt' );
IARF_Course_Service::$fail_readback_after_write = false;
IARF_Course_Service::$after_write = false;
IARF_Course_Service::$fail_snapshot_after_write = true;
$committed_session = $adapter->import( 5, [ 'source_url' => 'https://example.test/session.png',
    'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision ], 7 );
cover_assert( is_wp_error( $committed_session ) && 'session_cover_readback_failed' === $committed_session->get_error_code()
    && 8 === $committed_session->get_error_data()['syllabus_id']
    && true === $committed_session->get_error_data()['assignment_committed']
    && count( IARF_Protected_Media_Ingest_Service::$compensated ) === $before_compensation,
    'committed session assignment lost asset or reconciliation receipt' );
IARF_Course_Service::$fail_snapshot_after_write = false;
IARF_Course_Service::$after_write = false;
IARF_Course_Service::$uncertain_write = true;
$uncertain = $adapter->import( 5, [ 'source_url' => 'https://example.test/uncertain.png',
    'assignment_target' => 'course_cover', 'expected_revision' => IARF_Course_Service::$course->content_revision ], 7 );
cover_assert( is_wp_error( $uncertain ) && true === $uncertain->get_error_data()['reconciliation_required']
    && count( IARF_Protected_Media_Ingest_Service::$compensated ) === $before_compensation,
    'uncertain assignment deleted acquired asset' );
IARF_Course_Service::$uncertain_write = false;
IARF_Course_Service::$unknown_write = true;
$unknown = $adapter->import( 5, [ 'source_url' => 'https://example.test/unknown.png',
    'assignment_target' => 'course_cover', 'expected_revision' => IARF_Course_Service::$course->content_revision ], 7 );
cover_assert( is_wp_error( $unknown ) && count( IARF_Protected_Media_Ingest_Service::$compensated ) === $before_compensation,
    'assignment error without outcome metadata deleted acquired asset' );

// Parent session fit-only/reset and crop-only PATCHes remain independent.
IARF_Course_Service::$unknown_write = false;
IARF_Course_Service::$fail_write = false;
IARF_Course_Service::$uncertain_write = false;
IARF_Course_Service::$advance_after_write = false;
IARF_Course_Service::$after_write = false;
$fit_revision = IARF_Course_Service::$course->content_revision;
$fit_only = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => $fit_revision, 'image_fit' => 'cover' ], 7 );
cover_assert( ! is_wp_error( $fit_only ) && 'cover' === $fit_only['image_fit'] && 'cover' === $fit_only['effective_image_fit']
    && 'cover' === IARF_Course_Service::$rows[0]['image_fit'] && [ 'image_fit' => 'cover' ] === $fit_only['requested_assignment'],
    'Parent session image_fit-only write or committed receipt failed' );
$crop_revision = IARF_Course_Service::$course->content_revision;
$parent_crop = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8, 'expected_revision' => $crop_revision,
    'image_position' => [ 'x' => 12.5, 'y' => 87.5 ] ], 7 );
cover_assert( ! is_wp_error( $parent_crop ) && [ 'x' => 12.5, 'y' => 87.5 ] === $parent_crop['image_position']
    && 'cover' === IARF_Course_Service::$rows[0]['image_fit'], 'Parent crop-only PATCH failed or reset the fit' );
$reset_revision = IARF_Course_Service::$course->content_revision;
$reset_fit = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => $reset_revision, 'image_fit' => null ], 7 );
cover_assert( ! is_wp_error( $reset_fit ) && null === $reset_fit['image_fit']
    && 'cover' === $reset_fit['effective_image_fit'] && null === IARF_Course_Service::$rows[0]['image_fit'],
    'Explicit null did not clear parent override and inherit course.header_image_fit' );
// Parent session layout-only set/clear/preserve, independent of fit.
$layout_only = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split' ], 7 );
cover_assert( ! is_wp_error( $layout_only ) && 'split' === $layout_only['header_layout'] && 'split' === $layout_only['effective_header_layout']
    && 'split' === IARF_Course_Service::$rows[0]['header_layout'] && [ 'header_layout' => 'split' ] === $layout_only['requested_assignment'],
    'Parent session header_layout-only write or committed receipt failed' );
$layout_cleared = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => null ], 7 );
cover_assert( ! is_wp_error( $layout_cleared ) && null === $layout_cleared['header_layout']
    && 'immersive' === $layout_cleared['effective_header_layout'] && null === IARF_Course_Service::$rows[0]['header_layout'],
    'Explicit null did not clear the session layout override and inherit course.header_layout' );
$layout_set = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split' ], 7 );
cover_assert( ! is_wp_error( $layout_set ) && 'split' === IARF_Course_Service::$rows[0]['header_layout'], 'Session layout re-set failed' );
$layout_preserved = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'image_position' => [ 'x' => 40, 'y' => 60 ] ], 7 );
cover_assert( ! is_wp_error( $layout_preserved ) && 'split' === IARF_Course_Service::$rows[0]['header_layout'],
    'Omitting header_layout reset the stored session layout' );
$writes_before_layout_rejections = count( IARF_Course_Service::$writes ) + count( IARF_Course_Service::$syllabus_writes );
$catalogue_layout = $service->update( 5, [ 'target' => 'catalogue_image',
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split' ], 7 );
cover_assert( is_wp_error( $catalogue_layout ) && 'invalid_cover_field' === $catalogue_layout->get_error_code()
    && 400 === $catalogue_layout->get_error_data()['status'], 'header_layout was accepted for catalogue_image' );
$course_null_layout = $service->update( 5, [ 'target' => 'course_cover',
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => null ], 7 );
cover_assert( is_wp_error( $course_null_layout ) && 'invalid_header_layout' === $course_null_layout->get_error_code()
    && 400 === $course_null_layout->get_error_data()['status'], 'null header_layout was accepted for course_cover' );
$bad_session_layout = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'fill' ], 7 );
cover_assert( is_wp_error( $bad_session_layout ) && 'invalid_session_header_layout' === $bad_session_layout->get_error_code()
    && 400 === $bad_session_layout->get_error_data()['status'] && '/header_layout' === $bad_session_layout->get_error_data()['path'],
    'Invalid session header_layout was not rejected with 400' );
cover_assert( $writes_before_layout_rejections === count( IARF_Course_Service::$writes ) + count( IARF_Course_Service::$syllabus_writes ),
    'A rejected session header_layout reached a writer' );
$uncertain_revision = IARF_Course_Service::$course->content_revision;
IARF_Course_Service::$uncertain_write = true;
$uncertain_fit = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => $uncertain_revision, 'image_fit' => 'contain' ], 7 );
cover_assert( is_wp_error( $uncertain_fit ) && 'syllabus_commit_failed' === $uncertain_fit->get_error_code()
    && true === $uncertain_fit->get_error_data()['reconciliation_required']
    && 8 === $uncertain_fit->get_error_data()['syllabus_id']
    && [ 'image_fit' => 'contain' ] === $uncertain_fit->get_error_data()['requested_assignment'],
    'Uncertain fit write lost the requested assignment from reconciliation evidence' );
IARF_Course_Service::$uncertain_write = false;
$writes_before_stale_fit = count( IARF_Course_Service::$syllabus_writes );
$stale_fit = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => $fit_revision, 'image_fit' => 'contain' ], 7 );
cover_assert( is_wp_error( $stale_fit ) && 'course_revision_conflict' === $stale_fit->get_error_code()
    && $writes_before_stale_fit === count( IARF_Course_Service::$syllabus_writes ), 'Stale session fit PATCH reached the syllabus writer' );

// Image import retains the fit through preflight, assignment, and its compact result.
$import_revision = IARF_Course_Service::$course->content_revision;
$fit_import_calls = IARF_Image_Import_Service::$calls;
$fit_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-fit.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => $import_revision, 'image_fit' => 'cover' ], 7 );
cover_assert( ! is_wp_error( $fit_import ) && IARF_Image_Import_Service::$calls === $fit_import_calls + 1
    && 'cover' === IARF_Image_Import_Service::$inputs[array_key_last( IARF_Image_Import_Service::$inputs )]['image_fit']
    && 'cover' === $fit_import['assignment']['image_fit'] && 'cover' === IARF_Course_Service::$rows[0]['image_fit'],
    'Parent session image import dropped image_fit before assignment or receipt' );

// Image import retains the session layout the same way, with the column present.
$layout_db = new CoverLayout_DB();
$GLOBALS['wpdb'] = $layout_db;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$layout_calls_before = IARF_Image_Import_Service::$calls;
$wrong_layout_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/layout-course.png', 'assignment_target' => 'course_cover',
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split' ], 7 );
cover_assert( is_wp_error( $wrong_layout_import ) && 'header_layout_requires_session_cover' === $wrong_layout_import->get_error_code()
    && 400 === $wrong_layout_import->get_error_data()['status'] && '/header_layout' === $wrong_layout_import->get_error_data()['path']
    && $layout_calls_before === IARF_Image_Import_Service::$calls,
    'session header_layout was accepted for a course_cover import or acquired media first' );
$implicit_layout_import = $adapter->import( 5, [ 'attachment_id' => 100,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split' ], 7 );
cover_assert( is_wp_error( $implicit_layout_import ) && 'header_layout_requires_session_cover' === $implicit_layout_import->get_error_code()
    && $layout_calls_before === IARF_Image_Import_Service::$calls,
    'session header_layout was accepted without an explicit session_cover import target' );
$bad_layout_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/layout-bad.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'fill' ], 7 );
cover_assert( is_wp_error( $bad_layout_import ) && 'invalid_session_header_layout' === $bad_layout_import->get_error_code()
    && 400 === $bad_layout_import->get_error_data()['status'] && '/header_layout' === $bad_layout_import->get_error_data()['path']
    && $layout_calls_before === IARF_Image_Import_Service::$calls,
    'invalid session header_layout was accepted for an import or acquired media first' );
$layout_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-layout.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'immersive' ], 7 );
cover_assert( ! is_wp_error( $layout_import ) && IARF_Image_Import_Service::$calls === $layout_calls_before + 1
    && 'immersive' === IARF_Image_Import_Service::$inputs[array_key_last( IARF_Image_Import_Service::$inputs )]['header_layout']
    && 'immersive' === $layout_import['assignment']['header_layout'] && 'immersive' === $layout_import['assignment']['effective_header_layout']
    && 'immersive' === IARF_Course_Service::$rows[0]['header_layout'],
    'Parent session image import dropped header_layout before assignment or receipt' );
$layout_null_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-layout-null.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => null ], 7 );
cover_assert( ! is_wp_error( $layout_null_import )
    && array_key_exists( 'header_layout', IARF_Image_Import_Service::$inputs[array_key_last( IARF_Image_Import_Service::$inputs )] )
    && null === IARF_Image_Import_Service::$inputs[array_key_last( IARF_Image_Import_Service::$inputs )]['header_layout']
    && null === $layout_null_import['assignment']['header_layout'] && 'immersive' === $layout_null_import['assignment']['effective_header_layout']
    && null === IARF_Course_Service::$rows[0]['header_layout'],
    'Explicit null did not clear the session layout override on import and inherit course.header_layout' );
$layout_reset_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-layout-reset.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split' ], 7 );
cover_assert( ! is_wp_error( $layout_reset_import ) && 'split' === IARF_Course_Service::$rows[0]['header_layout'], 'Session layout re-set on import failed' );
$layout_omitted_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-layout-omitted.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'image_fit' => 'contain' ], 7 );
cover_assert( ! is_wp_error( $layout_omitted_import )
    && ! array_key_exists( 'header_layout', IARF_Image_Import_Service::$inputs[array_key_last( IARF_Image_Import_Service::$inputs )] )
    && 'split' === $layout_omitted_import['assignment']['header_layout'] && 'split' === IARF_Course_Service::$rows[0]['header_layout'],
    'Omitting header_layout reset the stored session layout on import' );

// A non-null layout is refused with 503 before any asset is acquired while
// the column is missing; a null write remains a no-op through import/start.
$layout_db->ready = false;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$layout_calls_before_503 = IARF_Image_Import_Service::$calls;
$unavailable_layout_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-layout-503.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'immersive' ], 7 );
cover_assert( is_wp_error( $unavailable_layout_import ) && 'session_header_layout_schema_unavailable' === $unavailable_layout_import->get_error_code()
    && 503 === $unavailable_layout_import->get_error_data()['status'] && 'header_layout' === $unavailable_layout_import->get_error_data()['field']
    && $layout_calls_before_503 === IARF_Image_Import_Service::$calls && 'split' === IARF_Course_Service::$rows[0]['header_layout'],
    'Missing layout column did not refuse a non-null import layout with 503 before acquiring media' );
$layout_null_missing_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/session-layout-null-missing.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 8, 'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => null ], 7 );
cover_assert( ! is_wp_error( $layout_null_missing_import ) && IARF_Image_Import_Service::$calls === $layout_calls_before_503 + 1
    && null === IARF_Course_Service::$rows[0]['header_layout'],
    'A null layout import was refused while the layout column is missing' );
$upload_keys_before_layout_503 = count( array_filter( array_keys( $GLOBALS['cover_options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) );
$layout_upload_503 = $uploader->start( 5, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => 'split',
    'file_name' => 'layout.png', 'file_type' => 'image/png', 'file_size' => 12, 'idempotency_key' => 'layout-503-start' ], 7 );
cover_assert( is_wp_error( $layout_upload_503 ) && 'session_header_layout_schema_unavailable' === $layout_upload_503->get_error_code()
    && 503 === $layout_upload_503->get_error_data()['status'] && 'header_layout' === $layout_upload_503->get_error_data()['field']
    && $upload_keys_before_layout_503 === count( array_filter( array_keys( $GLOBALS['cover_options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) ),
    'Missing layout column did not refuse a non-null staged layout at start with 503' );
$layout_null_upload_ticket = $uploader->start( 5, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => IARF_Course_Service::$course->content_revision, 'header_layout' => null,
    'file_name' => 'layout-null.png', 'file_type' => 'image/png', 'file_size' => 12, 'idempotency_key' => 'layout-null-start' ], 7 );
cover_assert( is_array( $layout_null_upload_ticket ) && isset( $layout_null_upload_ticket['upload_id'] ),
    'A null staged layout was refused at start while the layout column is missing' );
unset( $GLOBALS['cover_options']['iarf_lms_cover_upload_' . $layout_null_upload_ticket['upload_id']],
    $GLOBALS['cover_options']['iarf_lms_cover_upload_idem_' . hash( 'sha256', '7:5:layout-null-start' )] );
$layout_db->ready = true;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();

// An occurrence refuses a layout through import and staged upload, to its parent.
$saved_layout_rows = IARF_Course_Service::$rows;
IARF_Course_Service::$rows = [
    [ 'id' => 20, 'parent_id' => 0, 'image_attachment_id' => 100, 'image_position_x' => 33, 'image_position_y' => 67 ],
    [ 'id' => 21, 'parent_id' => 20, 'image_attachment_id' => 200, 'image_position_x' => 1, 'image_position_y' => 99 ],
];
$layout_revision = IARF_Course_Service::$course->content_revision;
$layout_calls_before_child = IARF_Image_Import_Service::$calls;
$child_layout_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/child-layout.png', 'assignment_target' => 'session_cover',
    'syllabus_id' => 21, 'expected_revision' => $layout_revision, 'header_layout' => 'split' ], 7 );
cover_assert( is_wp_error( $child_layout_import ) && 'occurrence_cover_inherited' === $child_layout_import->get_error_code()
    && 20 === $child_layout_import->get_error_data()['parent_session_id']
    && $layout_calls_before_child === IARF_Image_Import_Service::$calls,
    'child image import with a layout acquired an asset before the shared preflight' );
$upload_keys_before_child_layout = count( array_filter( array_keys( $GLOBALS['cover_options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) );
$child_layout_upload_start = $uploader->start( 5, [ 'assignment_target' => 'session_cover', 'syllabus_id' => 21,
    'expected_revision' => $layout_revision, 'header_layout' => 'split',
    'file_name' => 'child-layout.png', 'file_type' => 'image/png', 'file_size' => 12, 'idempotency_key' => 'layout-child-start' ], 7 );
cover_assert( is_wp_error( $child_layout_upload_start ) && 'occurrence_cover_inherited' === $child_layout_upload_start->get_error_code()
    && 20 === $child_layout_upload_start->get_error_data()['parent_session_id']
    && $upload_keys_before_child_layout === count( array_filter( array_keys( $GLOBALS['cover_options'] ), static fn( $key ) => str_starts_with( $key, 'iarf_lms_cover_upload_' ) ) ),
    'staged upload start with a layout did not reject an occurrence before creating a ticket' );
$child_layout_upload_id = str_repeat( 'd', 64 );
$GLOBALS['cover_options']['iarf_lms_cover_upload_' . $child_layout_upload_id] = [ 'course_id' => 5, 'actor' => 7, 'phase' => 'received',
    'expires_at' => time() + 3600, 'params' => [ 'assignment_target' => 'session_cover', 'syllabus_id' => 21,
        'expected_revision' => $layout_revision, 'header_layout' => 'split', 'file_size' => 12 ], 'source_checksum_sha256' => str_repeat( 'b', 64 ) ];
$upload_importer_calls_before_child_layout = $upload_importer->calls;
$child_layout_upload_complete = $uploader->complete( 5, $child_layout_upload_id, 7 );
cover_assert( is_wp_error( $child_layout_upload_complete ) && 'occurrence_cover_inherited' === $child_layout_upload_complete->get_error_code()
    && 20 === $child_layout_upload_complete->get_error_data()['parent_session_id'] && $upload_importer_calls_before_child_layout === $upload_importer->calls
    && 'received' === $GLOBALS['cover_options']['iarf_lms_cover_upload_' . $child_layout_upload_id]['phase'],
    'staged upload completion with a layout reached asset import before occurrence preflight' );
unset( $GLOBALS['cover_options']['iarf_lms_cover_upload_' . $child_layout_upload_id] );
IARF_Course_Service::$rows = $saved_layout_rows;
unset( $GLOBALS['wpdb'] );
IARF_LMS_Session_Header_Layout_Schema::reset_cache();

// The shared pending gate blocks all direct assignment/import acquisition.
// Alt text is stored on the image itself and needs no draft revision.
foreach ( [ 'fail_write', 'uncertain_write', 'unknown_write', 'advance_after_write', 'advance_between_readbacks', 'fail_readback_after_write', 'fail_snapshot_after_write' ] as $flag ) {
    IARF_Course_Service::$$flag = false;
}
$GLOBALS['cover_assets'][400] = [ 'mime' => 'image/png', 'permitted' => true, 'deliverable' => true ];
$GLOBALS['cover_assets'][401] = [ 'mime' => 'image/png', 'permitted' => false, 'deliverable' => true ];
IARF_Course_Service::$course->image_attachment_id = 400;
IARF_Course_Service::$course->catalogue_image_attachment_id = 0;
$alt_revision = IARF_Course_Service::$course->content_revision;
$alt_writes = count( IARF_Course_Service::$writes );
$alt_only = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_revision, 'alt_text' => "  A haloed\nfigure <b>praying</b> " ], 7 );
cover_assert( is_array( $alt_only ) && 400 === $alt_only['attachment_id'] && 'A haloed figure praying' === $alt_only['alt_text']
    && $alt_revision === $alt_only['content_revision'] && false === $alt_only['assignment_committed']
    && 'A haloed figure praying' === $GLOBALS['cover_meta'][400]['_wp_attachment_image_alt'], 'Alt text alone was not stored on the assigned cover image' );
cover_assert( $alt_revision === IARF_Course_Service::$course->content_revision && $alt_writes === count( IARF_Course_Service::$writes ), 'Alt text alone wrote the course draft' );
$alt_stale = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_revision - 1, 'alt_text' => 'stale' ], 7 );
cover_assert( is_wp_error( $alt_stale ) && 'course_revision_conflict' === $alt_stale->get_error_code() && 'A haloed figure praying' === $GLOBALS['cover_meta'][400]['_wp_attachment_image_alt'], 'Stale alt text write was accepted' );
$alt_none = $service->update( 5, [ 'target' => 'catalogue_image', 'expected_revision' => $alt_revision, 'alt_text' => 'No own image' ], 7 );
cover_assert( is_wp_error( $alt_none ) && 'cover_alt_text_without_image' === $alt_none->get_error_code(), 'Alt text without a target image was accepted' );
$alt_bad = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_revision, 'alt_text' => [ 'x' ] ], 7 );
cover_assert( is_wp_error( $alt_bad ) && 'invalid_alt_text' === $alt_bad->get_error_code(), 'Non-string alt text was accepted' );
IARF_Course_Service::$course->image_attachment_id = 401;
$alt_forbidden = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_revision, 'alt_text' => 'Not mine' ], 7 );
cover_assert( is_wp_error( $alt_forbidden ) && 403 === $alt_forbidden->get_error_data()['status'] && ! isset( $GLOBALS['cover_meta'][401] ), 'Alt text was written to an image the actor cannot edit' );
$alt_with_assignment = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_revision, 'attachment_id' => 400, 'alt_text' => 'Assigned with alt' ], 7 );
cover_assert( is_array( $alt_with_assignment ) && true === $alt_with_assignment['assignment_committed'] && 'Assigned with alt' === $alt_with_assignment['alt_text']
    && 400 === IARF_Course_Service::$course->image_attachment_id && $alt_revision + 1 === $alt_with_assignment['content_revision'], 'Alt text with an assignment did not commit both' );
$alt_failed_revision = IARF_Course_Service::$course->content_revision;
IARF_Course_Service::$fail_write = true;
$alt_failed = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_failed_revision, 'image_position' => [ 'x' => 10, 'y' => 20 ], 'alt_text' => 'Should not land' ], 7 );
IARF_Course_Service::$fail_write = false;
cover_assert( is_wp_error( $alt_failed ) && 'Assigned with alt' === $GLOBALS['cover_meta'][400]['_wp_attachment_image_alt'], 'Alt text landed although the cover write failed' );
cover_assert( array_key_exists( 'alt_text', IARF_LMS_Cover_Mutation_Service::schema_document()['properties'] ), 'Cover update schema does not advertise alt_text' );
$alt_rev = IARF_Course_Service::$course->content_revision;
$alt_clear = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_rev, 'alt_text' => '' ], 7 );
cover_assert( is_array( $alt_clear ) && '' === $alt_clear['alt_text'] && '' === $GLOBALS['cover_meta'][400]['_wp_attachment_image_alt'], 'An empty alt_text did not clear the image alt text' );
$alt_multibyte = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_rev, 'alt_text' => str_repeat( 'é', 1000 ) ], 7 );
cover_assert( is_array( $alt_multibyte ), 'A 1000-character multibyte alt text was rejected' );
$alt_too_long = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_rev, 'alt_text' => str_repeat( 'é', 1001 ) ], 7 );
cover_assert( is_wp_error( $alt_too_long ) && 'invalid_alt_text' === $alt_too_long->get_error_code(), 'A 1001-character alt text was accepted' );
IARF_Course_Service::$rows = [ [ 'id' => 8, 'parent_id' => 0, 'image_attachment_id' => 400, 'image_position_x' => 50, 'image_position_y' => 50 ] ];
$alt_session = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8, 'expected_revision' => $alt_rev, 'alt_text' => 'Session art' ], 7 );
cover_assert( is_array( $alt_session ) && 400 === $alt_session['attachment_id'] && 8 === $alt_session['syllabus_id'] && 'Session art' === $GLOBALS['cover_meta'][400]['_wp_attachment_image_alt'], 'Alt text alone did not reach the session image' );
$GLOBALS['cover_assets'][402] = [ 'mime' => 'image/png', 'permitted' => true, 'deliverable' => true ];
IARF_Course_Service::$course->catalogue_image_attachment_id = 402;
$alt_catalogue = $service->update( 5, [ 'target' => 'catalogue_image', 'expected_revision' => $alt_rev, 'alt_text' => 'Card art' ], 7 );
cover_assert( is_array( $alt_catalogue ) && 402 === $alt_catalogue['attachment_id'] && 'Card art' === $GLOBALS['cover_meta'][402]['_wp_attachment_image_alt'], 'Alt text alone did not reach the catalogue image' );
IARF_Course_Service::$after_write = false;
IARF_Course_Service::$fail_readback_after_write = true;
$alt_readback = $service->update( 5, [ 'target' => 'course_cover', 'expected_revision' => $alt_rev, 'image_position' => [ 'x' => 40, 'y' => 60 ], 'alt_text' => 'Committed alt' ], 7 );
IARF_Course_Service::$fail_readback_after_write = false;
cover_assert( is_wp_error( $alt_readback ) && 'Committed alt' === $GLOBALS['cover_meta'][400]['_wp_attachment_image_alt'], 'Alt text was lost when only the read-back failed after a committed cover write' );
$GLOBALS['cover_options']['iarf_lms_localization_migration_pending'] = '1';
$pending_revision = IARF_Course_Service::$course->content_revision;
$writes_before_pending = count( IARF_Course_Service::$writes );
$syllabus_writes_before_pending = count( IARF_Course_Service::$syllabus_writes );
$imports_before_pending = IARF_Image_Import_Service::$calls;
$stale_pending_revision = $pending_revision + 1;
$stale_pending_mutation = $service->update( 5, [ 'target' => 'course_cover',
    'expected_revision' => $stale_pending_revision, 'attachment_id' => 100 ], 7 );
cover_assert( is_wp_error( $stale_pending_mutation ) && 'lms_migration_pending' === $stale_pending_mutation->get_error_code()
    && 503 === $stale_pending_mutation->get_error_data()['status']
    && $writes_before_pending === count( IARF_Course_Service::$writes ),
    'Pending migration did not win a stale cover mutation before any writer call' );
$pending_mutation = $service->update( 5, [ 'target' => 'session_cover', 'syllabus_id' => 8,
    'expected_revision' => $pending_revision, 'image_fit' => 'contain' ], 7 );
cover_assert( is_wp_error( $pending_mutation ) && 'lms_migration_pending' === $pending_mutation->get_error_code()
    && 503 === $pending_mutation->get_error_data()['status'], 'Pending migration did not block a direct session fit write with 503' );
$pending_import = $adapter->import( 5, [ 'source_url' => 'https://example.test/pending.png', 'assignment_target' => 'course_cover',
    'expected_revision' => $stale_pending_revision ], 7 );
cover_assert( is_wp_error( $pending_import ) && 'lms_migration_pending' === $pending_import->get_error_code()
    && 503 === $pending_import->get_error_data()['status'] && $imports_before_pending === IARF_Image_Import_Service::$calls,
    'Pending migration did not win a stale import preflight before acquiring an asset' );
$pending_asset_only = $adapter->import( 5, [ 'source_url' => 'https://example.test/pending-asset.png', 'assignment_target' => 'none' ], 7 );
cover_assert( is_wp_error( $pending_asset_only ) && 'lms_migration_pending' === $pending_asset_only->get_error_code()
    && $imports_before_pending === IARF_Image_Import_Service::$calls, 'Pending migration did not block an asset-only image import' );
$GLOBALS['cover_options']['iarf_lms_authoring_schema_migration_pending'] = '1';
$pending_occurrence_rows = [
    [ 'id' => 20, 'parent_id' => 0, 'image_attachment_id' => 100, 'image_position_x' => 33, 'image_position_y' => 67 ],
    [ 'id' => 21, 'parent_id' => 20, 'image_attachment_id' => 200, 'image_position_x' => 1, 'image_position_y' => 99 ],
];
IARF_Course_Service::$rows = $pending_occurrence_rows;
$closed_gate_occurrence = $service->preflight( 5, 'session_cover', 21, $stale_pending_revision );
cover_assert( is_wp_error( $closed_gate_occurrence ) && 'lms_migration_pending' === $closed_gate_occurrence->get_error_code()
    && 503 === $closed_gate_occurrence->get_error_data()['status'], 'Closed migration gate did not precede stale revision and occurrence resolution' );
$GLOBALS['cover_options']['iarf_lms_localization_migration_pending'] = '0';
$open_gate_occurrence = $service->preflight( 5, 'session_cover', 21, $pending_revision );
cover_assert( is_wp_error( $open_gate_occurrence ) && 'occurrence_cover_inherited' === $open_gate_occurrence->get_error_code()
    && 20 === $open_gate_occurrence->get_error_data()['parent_session_id'], 'Open migration gate did not retain the actionable occurrence owner error' );
cover_assert( $writes_before_pending === count( IARF_Course_Service::$writes )
    && $syllabus_writes_before_pending === count( IARF_Course_Service::$syllabus_writes ), 'Pending direct mutation reached a writer' );
unset( $GLOBALS['cover_options']['iarf_lms_localization_migration_pending'] );
$missing_gate = IARF_LMS_Cover_Mutation_Service::migration_pending_error();
cover_assert( is_wp_error( $missing_gate ) && 'lms_migration_pending' === $missing_gate->get_error_code()
    && 503 === $missing_gate->get_error_data()['status'], 'Missing global migration readiness did not fail closed with 503' );
echo "LMS cover MCP mutation contract passed.\n";
