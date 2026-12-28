<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT_K' ) ) define( 'OBJECT_K', 'OBJECT_K' );
class WP_Error {
    private string $code;
    private array $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->data = (array) $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( (string) $value ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function wp_kses_post( $value ) { return (string) $value; }
function absint( $value ) { return abs( (int) $value ); }
function esc_url_raw( $value, $protocols = null ) { return (string) $value; }
function current_user_can( $capability ) { return false; }
function user_can( $user_id, $capability ) { return 1 === (int) $user_id; }
function get_current_user_id() { return 1; }
function get_post_field( $field, $id ) { return [ 202 => 1, 203 => 1, 204 => 9 ][ (int) $id ] ?? 0; }
function wp_list_pluck( $rows, $field ) { return array_map( static fn( $row ) => is_object( $row ) ? ( $row->{$field} ?? null ) : ( $row[$field] ?? null ), $rows ); }
function get_post_type( $id ) { return 'attachment'; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
// No callback of the site refuses a course.
function apply_filters( $hook, $value, ...$args ) { return $value; }
class IARF_LMS_Contributor_Service {
    public static function public_roles() { return [ 'instructor' ]; }
    public function attach_to_courses( $courses, $user_id ) { return $courses; }
    public function save_for_syllabus( $course_id, $syllabus_id, $contributors, $notify = false ) { return true; }
}
class IARF_LMS_Permalink_Service { public static function course_url( $course ) { return 'https://example.test/course'; } }
class IARF_LMS_Publication_Service {
    public static ?array $snapshot = null;
    public function get_published_snapshots( $course_ids ) { return null === self::$snapshot ? [] : [ 9 => self::$snapshot ]; }
}
class IARF_LMS_Course_Image_Media_Service {
    public static function delivery_fields( $id ) {
        if ( 203 === (int) $id ) return null;
        return [ 'url' => 'https://example.test/' . $id . '.jpg', 'original_url' => 'https://example.test/' . $id . '.jpg', 'srcset' => '', 'sizes' => '', 'width' => 900, 'height' => 600, 'alt' => 'Image ' . $id ];
    }
    public static function is_network_attachment( $id ) { return true; }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-syllabus-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-cover-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-image-import-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php';

function cover_assert( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }
$now = strtotime( '2026-10-10 12:00:00 UTC' );
$row = static fn( $id, $date, $duration = 60, $parent = 0 ) => [ 'id' => $id, 'parent_id' => $parent, 'start_date' => $date, 'duration_minutes' => $duration, 'title' => 'Session ' . $id ];
$select = static fn( $rows, $instant ) => IARF_LMS_Course_Cover_Service::select_session( $rows, $instant );
$active = $row( 1, '2026-10-10 11:30:00' );
$future = $row( 2, '2026-10-10 13:00:00' );
cover_assert( 1 === $select( [ $active, $future ], $now )['session']['id'], 'active session must win' );
cover_assert( 'current' === $select( [ $active ], $now )['phase'], 'active phase missing' );
cover_assert( '2026-10-10T12:30:00Z' === $select( [ $active ], $now )['changes_at'], 'end boundary wrong' );
cover_assert( 2 === $select( [ $active, $future ], $now + 1800 )['session']['id'], 'exact end must advance' );
cover_assert( 'upcoming' === $select( [ $future ], $now )['phase'], 'future phase missing' );
cover_assert( '2026-10-10T13:00:00Z' === $select( [ $future ], $now )['changes_at'], 'future boundary wrong' );
cover_assert( null === $select( [ $active ], $now + 3600 )['session'], 'past session selected' );
cover_assert( null === $select( [ $row( 3, null ), $row( 4, '2026-99-99 13:00:00' ) ], $now )['session'], 'undated/invalid selected' );
cover_assert( 1 === $select( [ $row( 1, '2026-10-10 11:00:00', 180 ), $row( 2, '2026-10-10 11:30:00', 120 ) ], $now )['session']['id'], 'earliest overlapping active start must retain its cover' );
cover_assert( 2 === $select( [ $row( 1, '2026-10-10 11:00:00', 90 ), $row( 2, '2026-10-10 11:30:00', 120 ) ], $now + 1800 )['session']['id'], 'later overlapping session must take over at first end' );
cover_assert( 1 === $select( [ $row( 2, '2026-10-10 11:30:00' ), $row( 1, '2026-10-10 11:30:00' ) ], $now )['session']['id'], 'active ID tie break wrong' );
cover_assert( 1 === $select( [ $row( 2, '2026-10-10 13:00:00' ), $row( 1, '2026-10-10 13:00:00' ) ], $now )['session']['id'], 'future ID tie break wrong' );
cover_assert( 3 === $select( [ $row( 1, '2026-10-10 11:00:00' ), $row( 3, '2026-10-10 11:15:00', 60, 1 ) ], $now )['session']['id'], 'grouping parent selected' );

$existing = [ [ 'id' => 1, 'parent_id' => 0, 'title' => 'One', 'library_sync_mode' => 'owned', 'image_attachment_id' => 8, 'image_position_x' => 17, 'image_position_y' => 83, 'image_fit' => 'cover', 'header_layout' => 'split' ] ];
$payload = [ 'items' => [ [ 'id' => 1, 'title' => 'One', 'library_sync_mode' => 'owned' ] ], 'course_materials' => [] ];
$validated = IARF_LMS_Syllabus_Contract::validate_replacement( $payload, $existing );
cover_assert( ! is_wp_error( $validated ), 'omitted image rejected' );
$snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $existing, [] );
cover_assert( 8 === $snapshot['items'][0]['image_attachment_id'] && 17.0 === $snapshot['items'][0]['image_position']['x'], 'writable snapshot lost image' );
cover_assert( 'cover' === $snapshot['items'][0]['image_fit'], 'writable snapshot lost parent image fit' );
cover_assert( 'split' === $snapshot['items'][0]['header_layout'], 'writable snapshot lost parent header layout' );
$bad = $payload;
$bad['items'][0]['image_attachment_id'] = -1;
cover_assert( 'invalid_session_image' === IARF_LMS_Syllabus_Contract::validate_replacement( $bad, $existing )->get_error_code(), 'negative attachment accepted' );
foreach ( [ INF, NAN, -1, 101, '50', true ] as $bad_crop ) {
    $bad = $payload;
    $bad['items'][0]['image_position'] = [ 'x' => $bad_crop, 'y' => 50 ];
    cover_assert( 'invalid_session_image_position' === IARF_LMS_Syllabus_Contract::validate_replacement( $bad, $existing )->get_error_code(), 'invalid crop accepted' );
}
$bad = $payload;
$bad['items'][0]['image_url'] = 'https://example.test/private.jpg';
cover_assert( 'read_only_syllabus_field' === IARF_LMS_Syllabus_Contract::validate_replacement( $bad, $existing )->get_error_code(), 'delivery URL write accepted' );
$bad = $payload;
$bad['items'][0]['made_up_image'] = 1;
cover_assert( 'unknown_syllabus_field' === IARF_LMS_Syllabus_Contract::validate_replacement( $bad, $existing )->get_error_code(), 'unknown image field accepted' );
$patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 2, 'image_attachment_id' => 9 ], $existing, [], 1 );
cover_assert( ! is_wp_error( $patch ) && ! isset( $patch['items'][0]['image_position'] ), 'replacement without crop must reset it' );
$same = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 2, 'image_attachment_id' => 8 ], $existing, [], 1 );
cover_assert( ! is_wp_error( $same ) && 17.0 === $same['items'][0]['image_position']['x'], 'same identity lost crop' );
$grouped_existing = [
    [ 'id' => 20, 'parent_id' => 0, 'title' => 'Group', 'description' => '', 'library_sync_mode' => 'owned',
        'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover', 'header_layout' => 'split', 'start_date' => '2026-10-11 12:00:00', 'duration_minutes' => 60 ],
    [ 'id' => 21, 'parent_id' => 20, 'title' => 'Child', 'description' => '', 'library_sync_mode' => 'owned',
        'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain', 'header_layout' => 'immersive', 'start_date' => '2026-10-11 13:00:00', 'duration_minutes' => 45 ],
];
$grouped_snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $grouped_existing, [] );
$snapshot_child = $grouped_snapshot['items'][0]['occurrences'][0];
cover_assert( ! array_key_exists( 'image_attachment_id', $snapshot_child ) && ! array_key_exists( 'image_position', $snapshot_child ), 'writable occurrence snapshot exposed stored legacy artwork' );
cover_assert( ! array_key_exists( 'image_fit', $snapshot_child ) && 'cover' === $grouped_snapshot['items'][0]['image_fit'], 'writable occurrence snapshot exposed its dormant fit or lost parent fit' );
cover_assert( ! array_key_exists( 'header_layout', $snapshot_child ) && 'split' === $grouped_snapshot['items'][0]['header_layout'], 'writable occurrence snapshot exposed its dormant layout or lost parent layout' );
$schemas = IARF_LMS_Syllabus_Contract::schema_document();
cover_assert( ! isset( $schemas['occurrence']['properties']['image_attachment_id'] ) && ! isset( $schemas['occurrence']['properties']['image_position'] ) && ! isset( $schemas['occurrence']['properties']['image_fit'] ) && ! isset( $schemas['occurrence']['properties']['header_layout'] ), 'occurrence schema advertises writable image or layout fields' );
cover_assert( isset( $schemas['replacement']['items']['items']['properties']['occurrences']['items']['properties']['image_attachment_id'] ) === false
    && isset( $schemas['single_item_patch']['image_attachment_id'] ) && isset( $schemas['single_item_patch']['image_fit'] ) && isset( $schemas['single_item_patch']['header_layout'] ), 'nested occurrence schema removed top-level PATCH image/layout fields or retained child fields' );
$replacement_with_child_image = [ 'items' => [ [ 'id' => 20, 'title' => 'Group', 'library_sync_mode' => 'owned',
    'image_attachment_id' => 202, 'image_position' => [ 'x' => 33, 'y' => 67 ], 'occurrences' => [
        [ 'id' => 21, 'title' => 'Child', 'library_sync_mode' => 'owned', 'image_attachment_id' => 201 ],
    ],
] ], 'course_materials' => [] ];
$child_image_error = IARF_LMS_Syllabus_Contract::validate_replacement( $replacement_with_child_image, $grouped_existing );
cover_assert( is_wp_error( $child_image_error ) && 'occurrence_cover_inherited' === $child_image_error->get_error_code()
    && 400 === $child_image_error->get_error_data()['status'] && 20 === $child_image_error->get_error_data()['parent_session_id']
    && '/items/0/occurrences/0/image_attachment_id' === $child_image_error->get_error_data()['path'], 'replacement accepted a child image or returned no actionable parent error' );
$replacement_with_child_crop = $replacement_with_child_image;
$replacement_with_child_crop['items'][0]['occurrences'][0] = [ 'id' => 21, 'title' => 'Child', 'library_sync_mode' => 'owned' ];
$replacement_with_child_crop['items'][0]['occurrences'][0]['image_position'] = [ 'x' => 1, 'y' => 99 ];
$child_crop_error = IARF_LMS_Syllabus_Contract::validate_replacement( $replacement_with_child_crop, $grouped_existing );
cover_assert( is_wp_error( $child_crop_error ) && 'occurrence_cover_inherited' === $child_crop_error->get_error_code()
    && 20 === $child_crop_error->get_error_data()['parent_session_id']
    && '/items/0/occurrences/0/image_position' === $child_crop_error->get_error_data()['path'], 'replacement accepted a child crop' );
$replacement_with_child_fit = $replacement_with_child_image;
$replacement_with_child_fit['items'][0]['occurrences'][0] = [ 'id' => 21, 'title' => 'Child', 'library_sync_mode' => 'owned', 'image_fit' => null ];
$child_fit_error = IARF_LMS_Syllabus_Contract::validate_replacement( $replacement_with_child_fit, $grouped_existing );
cover_assert( is_wp_error( $child_fit_error ) && 'occurrence_cover_inherited' === $child_fit_error->get_error_code()
    && 20 === $child_fit_error->get_error_data()['parent_session_id']
    && '/items/0/occurrences/0/image_fit' === $child_fit_error->get_error_data()['path'], 'replacement accepted a child fit, including explicit null' );
$create_with_child_image = IARF_LMS_Syllabus_Contract::build_create_replacement( [
    'expected_revision' => 3,
    'item' => [ 'title' => 'New group', 'library_sync_mode' => 'owned', 'occurrences' => [
        [ 'title' => 'New child', 'library_sync_mode' => 'owned', 'image_attachment_id' => 201 ],
    ] ],
], $grouped_existing, [] );
cover_assert( is_wp_error( $create_with_child_image ) && 'occurrence_cover_inherited' === $create_with_child_image->get_error_code()
    && 0 === $create_with_child_image->get_error_data()['parent_session_id'], 'create accepted a child image or missed the new parent ID' );
$create_with_child_fit = IARF_LMS_Syllabus_Contract::build_create_replacement( [
    'expected_revision' => 3,
    'item' => [ 'title' => 'New group', 'library_sync_mode' => 'owned', 'occurrences' => [
        [ 'title' => 'New child', 'library_sync_mode' => 'owned', 'image_fit' => null ],
    ] ],
], $grouped_existing, [] );
cover_assert( is_wp_error( $create_with_child_fit ) && 'occurrence_cover_inherited' === $create_with_child_fit->get_error_code()
    && 0 === $create_with_child_fit->get_error_data()['parent_session_id'], 'create accepted an explicit-null child fit' );
$child_image_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'image_attachment_id' => 201 ], $grouped_existing, [], 21 );
cover_assert( is_wp_error( $child_image_patch ) && 'occurrence_cover_inherited' === $child_image_patch->get_error_code()
    && 20 === $child_image_patch->get_error_data()['parent_session_id'] && '/image_attachment_id' === $child_image_patch->get_error_data()['path'], 'focused child image PATCH was not rejected with parent guidance' );
$child_crop_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'image_position' => [ 'x' => 1, 'y' => 99 ] ], $grouped_existing, [], 21 );
cover_assert( is_wp_error( $child_crop_patch ) && 'occurrence_cover_inherited' === $child_crop_patch->get_error_code()
    && 20 === $child_crop_patch->get_error_data()['parent_session_id'], 'focused child crop PATCH was not rejected' );
$child_fit_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'image_fit' => null ], $grouped_existing, [], 21 );
cover_assert( is_wp_error( $child_fit_patch ) && 'occurrence_cover_inherited' === $child_fit_patch->get_error_code()
    && 20 === $child_fit_patch->get_error_data()['parent_session_id'] && '/image_fit' === $child_fit_patch->get_error_data()['path'], 'focused child fit PATCH was not rejected' );
$child_layout_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'header_layout' => null ], $grouped_existing, [], 21 );
cover_assert( is_wp_error( $child_layout_patch ) && 'occurrence_cover_inherited' === $child_layout_patch->get_error_code()
    && 400 === $child_layout_patch->get_error_data()['status'] && 20 === $child_layout_patch->get_error_data()['parent_session_id'] && '/header_layout' === $child_layout_patch->get_error_data()['path'], 'focused child layout PATCH was not rejected, including explicit null' );
$replacement_with_child_layout = $replacement_with_child_image;
$replacement_with_child_layout['items'][0]['occurrences'][0] = [ 'id' => 21, 'title' => 'Child', 'library_sync_mode' => 'owned', 'header_layout' => 'split' ];
$child_layout_error = IARF_LMS_Syllabus_Contract::validate_replacement( $replacement_with_child_layout, $grouped_existing );
cover_assert( is_wp_error( $child_layout_error ) && 'occurrence_cover_inherited' === $child_layout_error->get_error_code()
    && 20 === $child_layout_error->get_error_data()['parent_session_id']
    && '/items/0/occurrences/0/header_layout' === $child_layout_error->get_error_data()['path'], 'replacement accepted a child layout' );
$child_metadata_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3,
    'title' => 'Updated occurrence', 'start_time' => '2026-10-11T14:00:00Z', 'duration' => 55,
    'attachments' => [ [ 'url' => 'https://example.test/reading.pdf', 'title' => 'Reading', 'library_sync_mode' => 'owned' ] ],
], $grouped_existing, [], 21 );
cover_assert( ! is_wp_error( $child_metadata_patch ) && 'Updated occurrence' === $child_metadata_patch['items'][0]['occurrences'][0]['title']
    && 55 === $child_metadata_patch['items'][0]['occurrences'][0]['duration']
    && 'https://example.test/reading.pdf' === $child_metadata_patch['items'][0]['occurrences'][0]['attachments'][0]['url']
    && ! array_key_exists( 'image_attachment_id', $child_metadata_patch['items'][0]['occurrences'][0] ), 'ordinary child PATCH failed or reintroduced legacy cover fields' );
$parent_crop_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3,
    'image_position' => [ 'x' => 18, 'y' => 82 ] ], $grouped_existing, [], 20 );
cover_assert( ! is_wp_error( $parent_crop_patch ) && 202 === $parent_crop_patch['items'][0]['image_attachment_id']
    && [ 'x' => 18, 'y' => 82 ] == $parent_crop_patch['items'][0]['image_position'], 'parent cover crop PATCH failed' );
$parent_fit_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'image_fit' => 'contain' ], $grouped_existing, [], 20 );
cover_assert( ! is_wp_error( $parent_fit_patch ) && 'contain' === $parent_fit_patch['items'][0]['image_fit'], 'parent cover fit PATCH failed' );
$parent_fit_reset = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'image_fit' => null ], $grouped_existing, [], 20 );
cover_assert( ! is_wp_error( $parent_fit_reset ) && null === $parent_fit_reset['items'][0]['image_fit'], 'parent cover fit reset failed' );
$bad_fit = $payload;
$bad_fit['items'][0]['image_fit'] = 'fill';
cover_assert( 'invalid_session_image_fit' === IARF_LMS_Syllabus_Contract::validate_replacement( $bad_fit, $existing )->get_error_code(), 'invalid parent fit accepted' );
$parent_layout_patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'header_layout' => 'immersive' ], $grouped_existing, [], 20 );
cover_assert( ! is_wp_error( $parent_layout_patch ) && 'immersive' === $parent_layout_patch['items'][0]['header_layout'], 'parent layout PATCH failed' );
$parent_layout_reset = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'header_layout' => null ], $grouped_existing, [], 20 );
cover_assert( ! is_wp_error( $parent_layout_reset ) && null === $parent_layout_reset['items'][0]['header_layout'], 'parent layout reset failed' );
$parent_layout_preserved = IARF_LMS_Syllabus_Contract::build_patch_replacement( [ 'expected_revision' => 3, 'image_fit' => 'contain' ], $grouped_existing, [], 20 );
cover_assert( ! is_wp_error( $parent_layout_preserved ) && 'split' === $parent_layout_preserved['items'][0]['header_layout'], 'omitting header_layout reset the stored parent layout' );
$bad_layout = $payload;
$bad_layout['items'][0]['header_layout'] = 'fill';
$bad_layout_result = IARF_LMS_Syllabus_Contract::validate_replacement( $bad_layout, $existing );
cover_assert( is_wp_error( $bad_layout_result ) && 'invalid_session_header_layout' === $bad_layout_result->get_error_code()
    && 400 === $bad_layout_result->get_error_data()['status'] && '/items/0/header_layout' === $bad_layout_result->get_error_data()['path'], 'invalid parent layout was not rejected with 400 and its field path' );
$legacy_layout = IARF_LMS_Syllabus_Contract::writable_snapshot( [ [ 'id' => 2, 'parent_id' => 0, 'title' => 'Legacy', 'library_sync_mode' => 'owned', 'header_layout' => 'fill' ] ], [] );
cover_assert( null === $legacy_layout['items'][0]['header_layout'], 'invalid or missing stored layout did not normalize to null' );
$legacy_fit = IARF_LMS_Syllabus_Contract::writable_snapshot( [ [ 'id' => 2, 'parent_id' => 0, 'title' => 'Legacy', 'library_sync_mode' => 'owned', 'image_fit' => 'fill' ] ], [] );
cover_assert( null === $legacy_fit['items'][0]['image_fit'], 'invalid or missing stored fit did not normalize to null' );
$projection = new IARF_LMS_Course_Projection_Service();
$hydrate = new ReflectionMethod( $projection, 'hydrate_course_image' );
$course = static fn( $mode = 'schedule' ) => (object) [
    'title' => 'Course', 'image_attachment_id' => 200, 'image_position_x' => 10, 'image_position_y' => 90,
    'catalogue_image_attachment_id' => 0, 'catalogue_image_position_x' => 30, 'catalogue_image_position_y' => 70,
    'cover_mode' => $mode,
];
$current = gmdate( 'Y-m-d H:i:s', time() - 300 );
$parent = [ 'id' => 20, 'parent_id' => 0, 'title' => 'Group', 'start_date' => $current, 'duration_minutes' => 60, 'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67 ];
$child = [ 'id' => 21, 'parent_id' => 20, 'title' => 'Child', 'start_date' => $current, 'duration_minutes' => 60,
    'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain', 'header_layout' => 'immersive' ];
$parent['image_fit'] = 'cover';
$parent['header_layout'] = 'split';
$projected = $hydrate->invoke( $projection, $course(), [ $parent, $child ] );
cover_assert( 'session' === $projected->hero_image['source'] && 21 === $projected->hero_image['session_id'] && 'Child' === $projected->hero_image['session_title'], 'selected child identity missing' );
cover_assert( 202 === $projected->hero_image['attachment_id'] && [ 'x' => 33.0, 'y' => 67.0 ] === $projected->hero_image['position'], 'child did not inherit parent image for hero' );
cover_assert( 'cover' === $projected->hero_image['image_fit'] && 'cover' === $projected->hero_image['effective_image_fit'], 'scheduled child hero did not inherit the parent fit' );
cover_assert( 'split' === $projected->hero_image['header_layout'], 'scheduled child hero did not inherit the parent layout' );
cover_assert( 200 === $projected->image_attachment_id && 'https://example.test/202.jpg' === $projected->catalogue_image_url, 'manual identity changed or catalogue did not use effective hero' );
cover_assert( [ 'x' => 30.0, 'y' => 70.0 ] === $projected->catalogue_image_position, 'catalogue crop changed' );
$parent_item = (object) $parent;
$child_item = (object) array_merge( $child, [ 'image_url' => 'https://example.test/legacy-child.jpg', 'image_thumbnail_path' => 'legacy-child.jpg' ] );
$hydrate_item = new ReflectionMethod( $projection, 'hydrate_syllabus_image' );
$hydrate_item->invoke( $projection, $parent_item );
$hydrate_item->invoke( $projection, $child_item );
cover_assert( 0 === $child_item->image_attachment_id && '' === $child_item->image_url && '' === $child_item->image_thumbnail_path,
    'occurrence without its parent exposed legacy child artwork' );
cover_assert( null === $child_item->header_layout, 'occurrence without its parent exposed its dormant layout' );
$hydrate_item->invoke( $projection, $child_item, $parent_item );
cover_assert( 202 === $child_item->image_attachment_id && [ 'x' => 33.0, 'y' => 67.0 ] === $child_item->image_position,
    'detail occurrence did not inherit parent attachment and crop' );
cover_assert( 'cover' === $parent_item->image_fit && 'cover' === $child_item->image_fit, 'detail occurrence did not inherit the parent fit' );
cover_assert( 'split' === $parent_item->header_layout && 'split' === $child_item->header_layout, 'detail occurrence did not inherit the parent layout' );
foreach ( [ 'image_url', 'image_original_url', 'image_srcset', 'image_sizes', 'image_width', 'image_height', 'image_alt' ] as $field ) {
    cover_assert( $child_item->{$field} === $parent_item->{$field}, 'detail occurrence did not inherit parent delivery field ' . $field );
}
$imageless = [ 'id' => 22, 'parent_id' => 0, 'title' => 'Imageless', 'start_date' => $current, 'duration_minutes' => 60, 'image_attachment_id' => 0 ];
$fallback = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $course(), [ $imageless ] );
cover_assert( 'item' === $fallback->hero_image['source'] && 0 === $fallback->hero_image['session_id'] && 'fixed' === $fallback->hero_image['phase'] && null !== $fallback->hero_image['changes_at'], 'imageless session fallback or boundary wrong' );
$fixed = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $course('fixed'), [ $parent, $child ] );
cover_assert( 'item' === $fixed->hero_image['source'] && null === $fixed->hero_image['changes_at'], 'fixed mode scheduled an image' );
$next_start = gmdate( 'Y-m-d H:i:s', time() + 3600 );
$next_parent = array_merge( $parent, [ 'start_date' => $next_start ] );
$next_child = array_merge( $child, [ 'start_date' => $next_start ] );
$blank_manual = (object) [
    'title' => 'Course', 'image_attachment_id' => 0, 'image_position_x' => 10, 'image_position_y' => 90,
    'catalogue_image_attachment_id' => 0, 'catalogue_image_position_x' => 30, 'catalogue_image_position_y' => 70,
    'cover_mode' => 'fixed',
];
$blank_manual_projection = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), clone $blank_manual, [ $next_parent, $next_child ] );
cover_assert( 'fixed' === $blank_manual_projection->cover_mode && 0 === $blank_manual_projection->image_attachment_id, 'scheduled fallback mutated fixed mode or manual identity' );
cover_assert( 'session' === $blank_manual_projection->hero_image['source'] && 21 === $blank_manual_projection->hero_image['session_id'] && 'upcoming' === $blank_manual_projection->hero_image['phase'], 'blank fixed cover did not use the next leaf occurrence' );
cover_assert( 202 === $blank_manual_projection->hero_image['attachment_id'] && [ 'x' => 33.0, 'y' => 67.0 ] === $blank_manual_projection->hero_image['position'], 'blank fixed cover did not inherit the parent image and crop' );
cover_assert( 'cover' === $blank_manual_projection->hero_image['image_fit'], 'scheduled catalogue hero lost parent fit' );
cover_assert( 'https://example.test/202.jpg' === $blank_manual_projection->catalogue_image_url && true === $blank_manual_projection->catalogue_image_uses_cover, 'default catalogue card did not fall back to the scheduled cover' );
cover_assert( [ 'x' => 30.0, 'y' => 70.0 ] === $blank_manual_projection->catalogue_image_position, 'scheduled fallback changed the independent catalogue crop' );
$no_image_row = [ 'id' => 22, 'parent_id' => 0, 'title' => 'No image', 'start_date' => $next_start, 'duration_minutes' => 60, 'image_attachment_id' => 0 ];
$no_image_projection = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), clone $blank_manual, [ $no_image_row ] );
cover_assert( '' === $no_image_projection->hero_image['url'] && '' === $no_image_projection->catalogue_image_url, 'no-image schedule produced a cover' );
$no_session_projection = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), clone $blank_manual, [] );
cover_assert( '' === $no_session_projection->hero_image['url'] && null === $no_session_projection->hero_image['changes_at'], 'no scheduled session did not remain blank' );
$parent_without_cover = array_merge( $parent, [ 'image_attachment_id' => 0 ] );
$no_parent_cover = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), clone $blank_manual, [ $parent_without_cover, $child ] );
cover_assert( 0 === $no_parent_cover->hero_image['attachment_id'] && 21 === $no_parent_cover->hero_image['session_id']
    && 'Child' === $no_parent_cover->hero_image['session_title'] && 'current' === $no_parent_cover->hero_image['phase']
    && '' === $no_parent_cover->catalogue_image_url, 'child legacy art escaped a coverless parent or selected caption/phase were lost' );
cover_assert( null === $no_parent_cover->hero_image['image_fit'] && 'contain' === $no_parent_cover->hero_image['effective_image_fit'],
    'course-art fallback retained the parent session fit without delivering its image' );
$custom_card = clone $blank_manual;
$custom_card->catalogue_image_attachment_id = 201;
$custom_card->catalogue_image_position_x = 19;
$custom_card->catalogue_image_position_y = 81;
$custom_card_projection = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $custom_card, [ $next_parent, $next_child ] );
cover_assert( 'session' === $custom_card_projection->hero_image['source'] && 202 === $custom_card_projection->hero_image['attachment_id'], 'custom card changed the scheduled hero' );
cover_assert( 201 === $custom_card_projection->catalogue_image_attachment_id && 'https://example.test/201.jpg' === $custom_card_projection->catalogue_image_url && false === $custom_card_projection->catalogue_image_uses_cover, 'explicit catalogue card was replaced by scheduled cover' );
cover_assert( [ 'x' => 19.0, 'y' => 81.0 ] === $custom_card_projection->catalogue_image_position, 'explicit catalogue crop changed' );
$old_snapshot = $course();
unset( $old_snapshot->cover_mode );
$old = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $old_snapshot, [ $parent, $child ] );
cover_assert( 'fixed' === $old->cover_mode && 'item' === $old->hero_image['source'], 'old published snapshot borrowed working schedule' );
$default_layout = $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), (object) [ 'title' => 'Old row' ], [] );
cover_assert( 'immersive' === $default_layout->header_layout, 'missing historical header layout did not default immersive' );
cover_assert( 'contain' === $default_layout->header_image_fit, 'missing historical header image fit did not default contain' );
$bad_layout = $course();
$bad_layout->header_layout = 'unknown';
cover_assert( 'immersive' === $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $bad_layout, [] )->header_layout, 'invalid historical header layout did not default immersive' );
$bad_fit = $course();
$bad_fit->header_image_fit = 'unknown';
cover_assert( 'contain' === $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $bad_fit, [] )->header_image_fit, 'invalid historical header image fit did not default contain' );
$draft_layout = $course('schedule');
$draft_layout->header_layout = 'split';
cover_assert( 'split' === $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $draft_layout, [ $parent, $child ] )->header_layout, 'draft split layout did not survive hydration' );
$draft_layout->header_image_fit = 'cover';
cover_assert( 'cover' === $hydrate->invoke( new IARF_LMS_Course_Projection_Service(), $draft_layout, [ $parent, $child ] )->header_image_fit, 'draft fit did not survive hydration independently of layout' );
$writer = new IARF_LMS_Course_Draft_Write_Service();
cover_assert( true === $writer->validate_course_params( [ 'header_image_fit' => 'contain' ], false ), 'valid contain fit rejected' );
cover_assert( true === $writer->validate_course_params( [ 'header_image_fit' => 'cover' ], false ), 'valid cover fit rejected' );
$invalid_fit = $writer->validate_course_params( [ 'header_image_fit' => 'fill' ], false );
cover_assert( is_wp_error( $invalid_fit ) && 400 === $invalid_fit->get_error_data()['status'], 'invalid course fit was not rejected with 400' );
cover_assert( [ 'header_image_fit' => 'cover' ] === $writer->prepare_course_data( [ 'header_image_fit' => 'cover' ] ), 'course writer did not persist fit independently' );
$translator_card = (object) [ 'id' => 9, 'header_layout' => 'split', 'header_image_fit' => 'cover', 'private_provider_token' => 'hidden' ];
( new ReflectionMethod( $projection, 'project_translator_course_card' ) )->invoke( $projection, $translator_card );
cover_assert( 'split' === $translator_card->header_layout && 'cover' === $translator_card->header_image_fit && ! isset( $translator_card->private_provider_token ), 'translator card lost fit/layout or leaked private field' );
$translator_detail = (object) [ 'id' => 9, 'header_layout' => 'split', 'header_image_fit' => 'cover', 'private_provider_token' => 'hidden' ];
( new ReflectionMethod( $projection, 'project_translator_source_workspace' ) )->invoke( $projection, $translator_detail );
cover_assert( 'split' === $translator_detail->header_layout && 'cover' === $translator_detail->header_image_fit && ! isset( $translator_detail->private_provider_token ), 'translator detail lost fit/layout or leaked private field' );
$child_item = (object) $child;
$hydrate_item->invoke( $projection, $child_item );
cover_assert( '' === $child_item->image_url && 0 === $child_item->image_attachment_id, 'parent image fabricated in child own delivery' );
class Session_Image_Write_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare( $sql, ...$args ) { return vsprintf( $sql, $args ); }
    public function get_results( $sql, $format = null ) { return [ [ 'id' => 1, 'image_attachment_id' => 203 ] ]; }
}
$wpdb = new Session_Image_Write_DB();
$admit = new ReflectionMethod( IARF_LMS_Course_Draft_Write_Service::class, 'admit_syllabus_images' );
$writer = new IARF_LMS_Course_Draft_Write_Service();
cover_assert( true === $admit->invoke( $writer, 5, [ [ 'id' => 1, 'image_attachment_id' => 203 ] ] ), 'unchanged unavailable image was re-admitted' );
$denied = $admit->invoke( $writer, 5, [ [ 'id' => 1, 'image_attachment_id' => 203 ], [ 'id' => 0, 'image_attachment_id' => 203 ] ] );
cover_assert( is_wp_error( $denied ) && 403 === $denied->get_error_data()['status'], 'new unavailable image was accepted' );
cover_assert( true === $admit->invoke( $writer, 5, [ [ 'id' => 1, 'image_attachment_id' => 202 ] ] ), 'readable changed image was rejected' );
// Readable to the viewer, but another member's file that is not public: refused as a missing image.
$foreign = $admit->invoke( $writer, 5, [ [ 'id' => 1, 'image_attachment_id' => 204 ] ], 2 );
cover_assert( is_wp_error( $foreign ) && 'course_image_attachment_not_found' === $foreign->get_error_code(), 'readable image of another member was admitted' );

// Exercise the actual catalogue snapshot overlay: a public reader never
// borrows the mutable working layout when the published snapshot predates it.
class Session_Cover_Catalogue_DB {
    public string $prefix = 'wp_';
    public object $course;
    public array $syllabus_rows = [];
    public function __construct() {
        $this->course = (object) [
            'id' => 9, 'title' => 'Course', 'slug' => 'course', 'status' => 'published',
            'published_revision_id' => 41, 'header_layout' => 'split', 'header_image_fit' => 'cover', 'cover_mode' => 'fixed',
            'image_attachment_id' => 200, 'image_position_x' => 50, 'image_position_y' => 50,
            'catalogue_image_attachment_id' => 0, 'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50,
            'timezone' => 'UTC', 'first_session_date' => null, 'last_session_date' => null,
            'next_session_date' => null, 'next_session_id' => 0, 'next_session_title' => '',
        ];
    }
    public function prepare( $sql, ...$args ) { return vsprintf( $sql, 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args ); }
    public function get_var( $sql ) { return null; }
    public function get_results( $sql, $format = null ) {
        if ( str_contains( $sql, 'FROM wp_iarf_lms_enrollment' ) ) return [];
        if ( str_contains( $sql, 'FROM wp_iarf_lms_courses c WHERE' ) ) return [ clone $this->course ];
        if ( str_contains( $sql, 'FROM wp_iarf_lms_syllabus' ) ) {
            if ( ! str_contains( $sql, 'image_fit' ) ) throw new RuntimeException( 'Catalogue syllabus query omitted parent image fit.' );
            return $this->syllabus_rows;
        }
        throw new RuntimeException( 'Unexpected catalogue SQL.' );
    }
}
$wpdb = new Session_Cover_Catalogue_DB();
$snapshot_course = get_object_vars( $wpdb->course );
unset( $snapshot_course['header_layout'] );
unset( $snapshot_course['header_image_fit'] );
IARF_LMS_Publication_Service::$snapshot = [ 'course' => $snapshot_course, 'syllabus' => [] ];
$catalogue = new IARF_LMS_Course_Projection_Service();
cover_assert( 'split' === $catalogue->get_courses( 'all', 1 )[0]->header_layout, 'manager draft layout lost' );
cover_assert( 'cover' === $catalogue->get_courses( 'all', 1 )[0]->header_image_fit, 'manager draft fit lost' );
cover_assert( 'immersive' === $catalogue->get_courses( 'all', 0 )[0]->header_layout, 'public old snapshot borrowed draft layout' );
cover_assert( 'contain' === $catalogue->get_courses( 'all', 0 )[0]->header_image_fit, 'public old snapshot borrowed draft fit' );
$wpdb->course->header_layout = 'immersive';
$wpdb->course->header_image_fit = 'contain';
IARF_LMS_Publication_Service::$snapshot['course']['header_layout'] = 'split';
IARF_LMS_Publication_Service::$snapshot['course']['header_image_fit'] = 'cover';
cover_assert( 'split' === $catalogue->get_courses( 'all', 0 )[0]->header_layout, 'public snapshot split layout lost' );
cover_assert( 'cover' === $catalogue->get_courses( 'all', 0 )[0]->header_image_fit, 'public snapshot fit lost' );
IARF_LMS_Publication_Service::$snapshot['course']['header_layout'] = 'unknown';
IARF_LMS_Publication_Service::$snapshot['course']['header_image_fit'] = 'unknown';
cover_assert( 'immersive' === $catalogue->get_courses( 'all', 0 )[0]->header_layout, 'invalid published layout did not default immersive' );
cover_assert( 'contain' === $catalogue->get_courses( 'all', 0 )[0]->header_image_fit, 'invalid published fit did not default contain' );
$future_snapshot_time = gmdate( 'Y-m-d H:i:s', time() + 3600 );
IARF_LMS_Publication_Service::$snapshot['course']['cover_mode'] = 'schedule';
IARF_LMS_Publication_Service::$snapshot['course']['image_attachment_id'] = 0;
IARF_LMS_Publication_Service::$snapshot['course']['catalogue_image_attachment_id'] = 0;
IARF_LMS_Publication_Service::$snapshot['syllabus'] = [
    [ 'id' => 20, 'course_id' => 9, 'parent_id' => 0, 'title' => 'Published parent', 'start_date' => $future_snapshot_time,
        'duration_minutes' => 60, 'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67 ],
    [ 'id' => 21, 'course_id' => 9, 'parent_id' => 20, 'title' => 'Published occurrence caption', 'start_date' => $future_snapshot_time,
        'duration_minutes' => 60, 'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96 ],
];
$published_schedule = $catalogue->get_courses( 'all', 0 )[0];
cover_assert( 'session' === $published_schedule->hero_image['source'] && 202 === $published_schedule->hero_image['attachment_id']
    && [ 'x' => 33.0, 'y' => 67.0 ] === $published_schedule->hero_image['position']
    && 21 === $published_schedule->hero_image['session_id'] && 'Published occurrence caption' === $published_schedule->hero_image['session_title']
    && 'upcoming' === $published_schedule->hero_image['phase'] && 'https://example.test/202.jpg' === $published_schedule->catalogue_image_url,
    'historical published catalogue snapshot selected legacy occurrence artwork instead of its parent' );
cover_assert( null === $published_schedule->hero_image['image_fit'] && 'contain' === $published_schedule->hero_image['effective_image_fit'],
    'historical snapshot without session fit borrowed a draft fit instead of its own course default' );

// The live catalogue reader must fetch the parent fit too, then keep selected
// occurrence provenance while using the parent artwork, crop, and fit.
$wpdb->course->cover_mode = 'schedule';
$wpdb->syllabus_rows = [
    [ 'id' => 20, 'course_id' => 9, 'parent_id' => 0, 'title' => 'Manager parent', 'start_date' => $future_snapshot_time,
        'duration_minutes' => 60, 'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover' ],
    [ 'id' => 21, 'course_id' => 9, 'parent_id' => 20, 'title' => 'Manager occurrence caption', 'start_date' => $future_snapshot_time,
        'duration_minutes' => 60, 'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain' ],
];
$management_schedule = $catalogue->get_courses( 'all', 1 )[0];
cover_assert( 'session' === $management_schedule->hero_image['source'] && 202 === $management_schedule->hero_image['attachment_id']
    && [ 'x' => 33.0, 'y' => 67.0 ] === $management_schedule->hero_image['position']
    && 'cover' === $management_schedule->hero_image['image_fit']
    && 21 === $management_schedule->hero_image['session_id'] && 'Manager occurrence caption' === $management_schedule->hero_image['session_title'],
    'live catalogue schedule lost the parent fit/artwork or selected occurrence provenance' );

// A canonical replacement omits the child's legacy image fields. Exercise
// the existing draft writer boundary and prove omission preserves stored ID,
// crop, and dormant fit without projecting them back into the writable snapshot.
class Session_Cover_Preservation_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $rows;
    public array $updates = [];
    public function __construct( $rows ) { $this->rows = $rows; }
    public function prepare( $sql, ...$args ) { return vsprintf( str_replace( '%i', '%s', $sql ), 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args ); }
    public function get_row( $sql ) {
        if ( str_contains( $sql, 'FROM wp_iarf_lms_courses' ) ) return (object) [ 'type' => 'live' ];
        if ( preg_match( '/WHERE id = (\d+) AND course_id = (\d+)/', $sql, $match ) ) return $this->rows[(int) $match[1]] ?? null;
        return null;
    }
    public function get_var( $sql ) {
        if ( str_contains( $sql, 'SHOW COLUMNS' ) && str_contains( $sql, 'header_layout' ) ) return 'header_layout';
        return null;
    }
    public function get_col( $sql ) {
        if ( str_contains( $sql, 'FROM wp_iarf_lms_syllabus' ) ) return array_keys( $this->rows );
        return [];
    }
    public function get_results( $sql, $format = null ) { return []; }
    public function update( $table, $data, $where ) { $this->updates[(int) $where['id']] = $data; return 1; }
    public function delete( $table, $where ) { return 1; }
}
$preservation_db = new Session_Cover_Preservation_DB( [
    20 => (object) [ 'id' => 20, 'course_id' => 5, 'parent_id' => 0, 'title' => 'Group', 'description' => '', 'image_attachment_id' => 202,
        'image_position_x' => 33, 'image_position_y' => 67, 'start_date' => '2026-10-11 12:00:00', 'duration_minutes' => 60,
        'image_fit' => 'cover', 'header_layout' => 'split', 'library_sync_mode' => 'owned', 'zoom_mode' => 'none' ],
    21 => (object) [ 'id' => 21, 'course_id' => 5, 'parent_id' => 20, 'title' => 'Child', 'description' => '', 'image_attachment_id' => 201,
        'image_position_x' => 4, 'image_position_y' => 96, 'start_date' => '2026-10-11 13:00:00', 'duration_minutes' => 45,
        'image_fit' => 'contain', 'header_layout' => 'immersive', 'library_sync_mode' => 'owned', 'zoom_mode' => 'none' ],
] );
$wpdb = $preservation_db;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$inserted = [];
$replace_rows = new ReflectionMethod( IARF_LMS_Course_Draft_Write_Service::class, 'replace_syllabus_rows' );
$write_result = $replace_rows->getClosure( $writer )( 5, $grouped_snapshot['items'], [], $inserted );
cover_assert( true === $write_result && 201 === $preservation_db->updates[21]['image_attachment_id']
    && 4.0 === $preservation_db->updates[21]['image_position_x'] && 96.0 === $preservation_db->updates[21]['image_position_y']
    && 'contain' === $preservation_db->updates[21]['image_fit'] && 'cover' === $preservation_db->updates[20]['image_fit'],
    'omitting child image fields from the writable snapshot changed stored legacy artwork or dormant fit' );
cover_assert( 'split' === $preservation_db->updates[20]['header_layout'] && ! array_key_exists( 'header_layout', $preservation_db->updates[21] ),
    'writer did not store the parent layout or wrote a layout for the occurrence' );
echo "LMS session cover selection and contract passed.\n";
