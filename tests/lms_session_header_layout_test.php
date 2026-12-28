<?php
/**
 * Per-session `header_layout` (Pandatask 868): the session banner layout
 * override with the same inheritance semantics as `image_fit` — NULL
 * inherits the course layout, occurrences never store their own.
 *
 *   php ../tests/lms_session_header_layout_test.php     (from frontend/)
 *
 * Covers the exact frontend bodies: syllabus replacement/patch items
 * carrying `"header_layout": null | "immersive" | "split"`, and covers
 * PATCH `{"target":"session_cover","expected_revision":12,
 * "syllabus_id":168,"header_layout":"split"|null}`. Before the column
 * exists a null write is a skipped no-op and a non-null write is a 503
 * naming `wp iarf-lms session-layout-schema apply --yes`. (The write
 * side of publication snapshots is pinned in
 * lms_publication_snapshot_builder_test.php; the read side — legacy
 * snapshot rows without the key normalising to null — is checked here.)
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT_K' ) ) define( 'OBJECT_K', 'OBJECT_K' );

final class Layout_Test_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
if ( ! class_exists( 'WP_Error' ) ) class_alias( Layout_Test_Error::class, 'WP_Error' );
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ) { return (string) $value; }
function absint( $value ) { return abs( (int) $value ); }
function esc_url_raw( $value, $protocols = null ) { return (string) $value; }
function current_user_can( $capability ) { return false; }
function user_can( $user_id, $capability = '', $object_id = null ) { return 1 === (int) $user_id; }
function wp_list_pluck( $rows, $field ) { return array_map( static fn( $row ) => is_object( $row ) ? ( $row->{$field} ?? null ) : ( $row[$field] ?? null ), $rows ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id() { return 1; }
function get_post_type( $id ) { return 'attachment'; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function get_post_meta( $id, $key, $single = false ) { return ''; }
function update_post_meta( $id, $key, $value ) { return true; }
$GLOBALS['layout_options'] = array( 'iarf_lms_localization_migration_pending' => '0' );
function get_option( $name, $default = false ) { return $GLOBALS['layout_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['layout_options'][ $name ] = $value; return true; }
// No callback of the site refuses a course.
function apply_filters( $hook, $value, ...$args ) { return $value; }

final class IARF_LMS_Contributor_Service {
	public static function public_roles() { return [ 'instructor' ]; }
	public function attach_to_courses( $courses, $user_id ) { return $courses; }
	public function save_for_syllabus( $course_id, $syllabus_id, $contributors, $notify = false ) { return true; }
	public function get_for_course( $course_id ) { return []; }
	public function get_for_syllabus_ids( $course_id, $ids ) { return []; }
}
final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $kind = '', $item = null ) { return 'https://example.test/course'; }
	public static function unique_syllabus_slug( $course_id, $title ) { return 'session-slug'; }
}
final class IARF_LMS_Publication_Service {
	public function get_published_snapshots( $course_ids ) { return []; }
}
final class IARF_LMS_Course_Image_Media_Service {
	public static function delivery_fields( $id ) {
		if ( 203 === (int) $id ) return null;
		return [ 'url' => 'https://example.test/' . $id . '.jpg', 'original_url' => 'https://example.test/' . $id . '.jpg', 'srcset' => '', 'sizes' => '', 'width' => 900, 'height' => 600, 'alt' => 'Image ' . $id ];
	}
	public static function is_network_attachment( $id ) { return true; }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $plugin . '/services/class-syllabus-contract.php';
require_once $plugin . '/services/class-course-cover-service.php';
require_once $plugin . '/services/class-course-projection-service.php';
require_once $plugin . '/services/class-course-draft-write-service.php';
require_once $plugin . '/services/class-cover-mutation-service.php';
require_once $plugin . '/services/class-course-image-import-service.php';
require_once $plugin . '/api/class-course-cover-controller.php';

$checks = 0;
function layout_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}

// ---------------------------------------------------------------- contract
$existing_rows = [
	[ 'id' => 168, 'parent_id' => 0, 'title' => 'Opening session', 'description' => '', 'library_sync_mode' => 'owned',
		'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover',
		'header_layout' => 'split', 'start_date' => '2026-10-11 12:00:00', 'duration_minutes' => 60 ],
	[ 'id' => 169, 'parent_id' => 168, 'title' => 'Opening slot', 'description' => '', 'library_sync_mode' => 'owned',
		'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain',
		'header_layout' => 'immersive', 'start_date' => '2026-10-11 13:00:00', 'duration_minutes' => 45 ],
];

layout_check( 'split' === IARF_LMS_Syllabus_Contract::normalize_header_layout( 'split' ), 'normalize split' );
layout_check( 'immersive' === IARF_LMS_Syllabus_Contract::normalize_header_layout( 'immersive' ), 'normalize immersive' );
layout_check( null === IARF_LMS_Syllabus_Contract::normalize_header_layout( 'fill' ), 'normalize invalid to null' );
layout_check( null === IARF_LMS_Syllabus_Contract::normalize_header_layout( null ), 'normalize null' );

$snapshot = IARF_LMS_Syllabus_Contract::writable_snapshot( $existing_rows, [] );
layout_check( 'split' === $snapshot['items'][0]['header_layout'], 'writable snapshot lost the stored parent layout' );
layout_check( ! array_key_exists( 'header_layout', $snapshot['items'][0]['occurrences'][0] ), 'writable snapshot exposed an occurrence layout' );
$legacy = IARF_LMS_Syllabus_Contract::writable_snapshot( [ [ 'id' => 7, 'parent_id' => 0, 'title' => 'Legacy', 'library_sync_mode' => 'owned' ] ], [] );
layout_check( array_key_exists( 'header_layout', $legacy['items'][0] ) && null === $legacy['items'][0]['header_layout'], 'a row without the column key did not snapshot as null' );
$invalid_stored = IARF_LMS_Syllabus_Contract::writable_snapshot( [ [ 'id' => 7, 'parent_id' => 0, 'title' => 'Legacy', 'library_sync_mode' => 'owned', 'header_layout' => 'fill' ] ], [] );
layout_check( null === $invalid_stored['items'][0]['header_layout'], 'an invalid stored layout did not snapshot as null' );

// The syllabus revision token must move exactly when the layout does.
$token_split = IARF_LMS_Syllabus_Contract::revision( $existing_rows, [] );
$rows_immersive = $existing_rows;
$rows_immersive[0]['header_layout'] = 'immersive';
layout_check( $token_split !== IARF_LMS_Syllabus_Contract::revision( $rows_immersive, [] ), 'syllabus revision token ignored a layout change' );
layout_check( $token_split === IARF_LMS_Syllabus_Contract::revision( $existing_rows, [] ), 'syllabus revision token is unstable' );

$parent_item = static fn( $extra ) => array_merge( [ 'id' => 168, 'title' => 'Opening session', 'library_sync_mode' => 'owned',
	'occurrences' => [ [ 'id' => 169, 'title' => 'Opening slot', 'library_sync_mode' => 'owned' ] ] ], $extra );
foreach ( [ 'split', 'immersive', null ] as $layout_value ) {
	$validated = IARF_LMS_Syllabus_Contract::validate_replacement(
		[ 'items' => [ $parent_item( [ 'header_layout' => $layout_value ] ) ], 'course_materials' => [] ], $existing_rows );
	layout_check( ! is_wp_error( $validated ) && $validated['items'][0]['header_layout'] === $layout_value, 'syllabus write refused a valid parent layout ' . var_export( $layout_value, true ) );
}
$validated = IARF_LMS_Syllabus_Contract::validate_replacement(
	[ 'items' => [ $parent_item( [] ) ], 'course_materials' => [] ], $existing_rows );
layout_check( ! is_wp_error( $validated ) && ! array_key_exists( 'header_layout', $validated['items'][0] ), 'omitted layout was not left omitted by validation' );

$bad = IARF_LMS_Syllabus_Contract::validate_replacement(
	[ 'items' => [ $parent_item( [ 'header_layout' => 'fill' ] ) ], 'course_materials' => [] ], $existing_rows );
layout_check( is_wp_error( $bad ) && 'invalid_session_header_layout' === $bad->get_error_code()
	&& 400 === $bad->get_error_data()['status'] && '/items/0/header_layout' === $bad->get_error_data()['path'],
	'invalid parent layout was not a 400 invalid_session_header_layout with its field path' );

foreach ( [ 'split', null ] as $child_layout ) {
	$item = $parent_item( [] );
	$item['occurrences'][0]['header_layout'] = $child_layout;
	$rejected = IARF_LMS_Syllabus_Contract::validate_replacement( [ 'items' => [ $item ], 'course_materials' => [] ], $existing_rows );
	layout_check( is_wp_error( $rejected ) && 'occurrence_cover_inherited' === $rejected->get_error_code()
		&& 400 === $rejected->get_error_data()['status'] && 168 === $rejected->get_error_data()['parent_session_id']
		&& '/items/0/occurrences/0/header_layout' === $rejected->get_error_data()['path'],
		'replacement accepted an occurrence layout ' . var_export( $child_layout, true ) );
}

$patch_set = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	[ 'expected_revision' => 12, 'header_layout' => 'immersive' ], $existing_rows, [], 168 );
layout_check( ! is_wp_error( $patch_set ) && 'immersive' === $patch_set['items'][0]['header_layout'], 'parent layout patch failed' );
$patch_null = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	[ 'expected_revision' => 12, 'header_layout' => null ], $existing_rows, [], 168 );
layout_check( ! is_wp_error( $patch_null ) && null === $patch_null['items'][0]['header_layout'], 'parent layout null patch did not clear' );
$patch_omit = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	[ 'expected_revision' => 12, 'image_fit' => 'contain' ], $existing_rows, [], 168 );
layout_check( ! is_wp_error( $patch_omit ) && 'split' === $patch_omit['items'][0]['header_layout'], 'omitting header_layout in a patch reset the stored layout' );
$patch_child = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	[ 'expected_revision' => 12, 'header_layout' => 'split' ], $existing_rows, [], 169 );
layout_check( is_wp_error( $patch_child ) && 'occurrence_cover_inherited' === $patch_child->get_error_code()
	&& 168 === $patch_child->get_error_data()['parent_session_id'] && '/header_layout' === $patch_child->get_error_data()['path'],
	'focused occurrence layout patch was not rejected like image_fit' );
$patch_bad = IARF_LMS_Syllabus_Contract::build_patch_replacement(
	[ 'expected_revision' => 12, 'header_layout' => 'fill' ], $existing_rows, [], 168 );
layout_check( is_wp_error( $patch_bad ) && 'invalid_session_header_layout' === $patch_bad->get_error_code(), 'invalid parent layout patch accepted' );

// Preview changed_fields names a layout-only change.
$normalized = IARF_LMS_Syllabus_Contract::validate_replacement(
	[ 'items' => [ $parent_item( [ 'header_layout' => 'immersive' ] ) ], 'course_materials' => [] ], $existing_rows );
$preview = IARF_LMS_Syllabus_Contract::build_preview( $normalized, $existing_rows, [] );
layout_check( ! is_wp_error( $preview ) && [ 'header_layout' ] === $preview['changes']['update'][0]['changed_fields'], 'preview did not report a layout-only change as header_layout' );
$normalized_same = IARF_LMS_Syllabus_Contract::validate_replacement(
	[ 'items' => [ $parent_item( [ 'header_layout' => 'split' ] ) ], 'course_materials' => [] ], $existing_rows );
$preview_same = IARF_LMS_Syllabus_Contract::build_preview( $normalized_same, $existing_rows, [] );
layout_check( ! is_wp_error( $preview_same ) && 0 === $preview_same['summary']['update'], 'preview reported an unchanged layout as an update' );

// Schemas: parents advertise the field, occurrences do not.
$parent_schema = IARF_LMS_Syllabus_Contract::item_schema( true, false );
layout_check( isset( $parent_schema['properties']['header_layout'] )
	&& [ 'immersive', 'split', null ] === $parent_schema['properties']['header_layout']['enum']
	&& [ 'string', 'null' ] === $parent_schema['properties']['header_layout']['type'], 'parent item schema lacks the nullable layout' );
$occurrence_schema = IARF_LMS_Syllabus_Contract::item_schema( false, true );
layout_check( ! isset( $occurrence_schema['properties']['header_layout'] ), 'occurrence item schema advertises header_layout' );

// ------------------------------------------------- draft writer (SQL layer)
final class Layout_Writer_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = [];
	public array $updates = [];
	public array $inserts = [];
	public bool $layout_present = true;
	public int $insert_id = 0;
	private int $next_id = 500;
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$sql = str_replace( '%i', '%s', (string) $sql );
		$i = 0;
		return (string) preg_replace_callback( '/%[sd]/', static function ( $m ) use ( $args, &$i ) {
			$v = $args[ $i++ ] ?? null;
			return 'd' === $m[0][1] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}
	public function get_var( $sql ) {
		$this->last_error = '';
		if ( str_contains( $sql, 'SHOW COLUMNS' ) && str_contains( $sql, 'header_layout' ) ) return $this->layout_present ? 'header_layout' : null;
		return null;
	}
	public function get_row( $sql ) {
		if ( str_contains( $sql, 'iarf_lms_courses' ) ) return (object) [ 'type' => 'live' ];
		if ( preg_match( '/WHERE id = (\d+) AND course_id = (\d+)/', $sql, $m ) ) return $this->rows[(int) $m[1]] ?? null;
		return null;
	}
	public function get_col( $sql ) {
		if ( str_contains( $sql, 'iarf_lms_syllabus' ) ) return array_map( 'intval', array_keys( $this->rows ) );
		return [];
	}
	public function get_results( $sql, $format = null ) { return []; }
	public function update( $table, $data, $where ) {
		$id = (int) ( $where['id'] ?? 0 );
		$this->updates[ $id ] = $data;
		if ( isset( $this->rows[ $id ] ) ) foreach ( $data as $k => $v ) $this->rows[ $id ]->{$k} = $v;
		return 1;
	}
	public function insert( $table, $data ) {
		$this->inserts[] = $data;
		$this->insert_id = $this->next_id++;
		$row = (object) $data;
		$row->id = $this->insert_id;
		$this->rows[ $this->insert_id ] = $row;
		return 1;
	}
	public function delete( $table, $where ) { return 1; }
}

function layout_writer_rows(): array {
	return [
		168 => (object) [ 'id' => 168, 'course_id' => 41, 'parent_id' => 0, 'title' => 'Opening session', 'description' => '',
			'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover',
			'header_layout' => 'split', 'start_date' => '2026-10-11 12:00:00', 'duration_minutes' => 60,
			'publish_to_calendar' => 0, 'library_sync_mode' => 'owned', 'zoom_mode' => 'none', 'zoom_meeting_id' => '',
			'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '' ],
		169 => (object) [ 'id' => 169, 'course_id' => 41, 'parent_id' => 168, 'title' => 'Opening slot', 'description' => '',
			'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain',
			'header_layout' => 'immersive', 'start_date' => '2026-10-11 13:00:00', 'duration_minutes' => 45,
			'publish_to_calendar' => 0, 'library_sync_mode' => 'owned', 'zoom_mode' => 'none', 'zoom_meeting_id' => '',
			'zoom_join_url' => '', 'zoom_passcode' => '', 'recording_url' => '' ],
	];
}

$writer = new IARF_LMS_Course_Draft_Write_Service();
$needs_column = new ReflectionMethod( $writer, 'syllabus_header_layout_needs_column' );
$needs_column->setAccessible( true );
layout_check( true === $needs_column->invoke( $writer, [ [ 'id' => 168, 'header_layout' => 'split' ] ] ), 'needs-column missed a non-null parent layout' );
layout_check( false === $needs_column->invoke( $writer, [ [ 'id' => 168, 'header_layout' => null ] ] ), 'needs-column flagged a null layout' );
layout_check( false === $needs_column->invoke( $writer, [ [ 'id' => 168 ] ] ), 'needs-column flagged an omitted layout' );

// replace_syllabus_rows takes inserted IDs by reference, so invoke it
// through invokeArgs to capture them.
$run_replace = static function ( bool $present, callable $mutate_items ) use ( $writer, $existing_rows ) {
	$db = new Layout_Writer_DB();
	$db->rows = layout_writer_rows();
	$db->layout_present = $present;
	$GLOBALS['wpdb'] = $db;
	IARF_LMS_Session_Header_Layout_Schema::reset_cache();
	$items = IARF_LMS_Syllabus_Contract::writable_snapshot( $existing_rows, [] )['items'];
	$mutate_items( $items );
	$inserted = [];
	$method = new ReflectionMethod( $writer, 'replace_syllabus_rows' );
	$method->setAccessible( true );
	$result = $method->invokeArgs( $writer, [ 41, $items, [], &$inserted ] );
	return [ $db, $result, $inserted, $items ];
};

[ $db, $result ] = $run_replace( true, static function ( &$items ) { $items[0]['header_layout'] = null; } );
layout_check( true === $result && array_key_exists( 'header_layout', $db->updates[168] ) && null === $db->updates[168]['header_layout'], 'clearing the layout did not write NULL with the column present' );
layout_check( ! array_key_exists( 'header_layout', $db->updates[169] ), 'writer stored a layout for an occurrence' );

[ $db, $result ] = $run_replace( true, static function ( &$items ) { unset( $items[0]['header_layout'] ); } );
layout_check( true === $result && 'split' === $db->updates[168]['header_layout'], 'omitting the layout in a replacement did not preserve the stored value' );

[ $db, $result ] = $run_replace( false, static function ( &$items ) { $items[0]['header_layout'] = null; } );
layout_check( true === $result && ! array_key_exists( 'header_layout', $db->updates[168] ), 'a null write touched the missing column in SQL' );

[ $db, $result, $inserted ] = $run_replace( true, static function ( &$items ) {
	$items[] = [ 'title' => 'New session', 'header_layout' => 'immersive',
		'occurrences' => [ [ 'title' => 'New slot' ] ] ];
} );
$new_parent = null;
$new_child = null;
foreach ( $db->inserts as $insert ) {
	if ( 0 === (int) $insert['parent_id'] && 'New session' === $insert['title'] ) $new_parent = $insert;
	if ( 'New slot' === $insert['title'] ) $new_child = $insert;
}
layout_check( true === $result && null !== $new_parent && 'immersive' === $new_parent['header_layout'], 'new parent insert did not store its layout' );
layout_check( null !== $new_child && ! array_key_exists( 'header_layout', $new_child ), 'new occurrence insert stored a layout' );

// Non-null write before the column exists: 503 naming the command, from
// update_syllabus itself (the seam every syllabus write passes through).
$absent_db = new Layout_Writer_DB();
$absent_db->rows = layout_writer_rows();
$absent_db->layout_present = false;
$GLOBALS['wpdb'] = $absent_db;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$unavailable = $writer->update_syllabus( 41, [ [ 'id' => 168, 'title' => 'Opening session', 'header_layout' => 'split' ] ], [], 12 );
layout_check( is_wp_error( $unavailable ) && 'session_header_layout_schema_unavailable' === $unavailable->get_error_code()
	&& 503 === $unavailable->get_error_data()['status']
	&& str_contains( $unavailable->get_error_message(), 'wp iarf-lms session-layout-schema apply --yes' ),
	'a non-null layout before the column exists was not a 503 naming the schema command' );

// ------------------------------------------------------------ covers PATCH
final class Layout_Cover_Course_Service {
	public static object $course;
	public static array $rows = [];
	public static array $course_writes = [];
	public static array $syllabus_writes = [];
	public static bool $writer_unavailable = false;
	public function get_course_record( $id ) { return 41 === (int) $id ? clone self::$course : null; }
	public function get_syllabus_write_snapshot( $id ) {
		return [ 'items' => self::$rows, 'course_materials' => [], 'revision_attachments' => [] ];
	}
	public function update_course( $id, $write, &$applied = null ) {
		$applied = null;
		if ( $write['expected_revision'] !== self::$course->content_revision ) return new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
		self::$course_writes[] = $write;
		foreach ( $write as $k => $v ) {
			if ( 'expected_revision' === $k ) continue;
			if ( 'image_position' === $k ) { self::$course->image_position_x = $v['x']; self::$course->image_position_y = $v['y']; }
			else self::$course->{$k} = $v;
		}
		self::$course->content_revision++;
		$applied = self::$course->content_revision;
		return true;
	}
	public function update_syllabus( $id, $items, $materials, $expected_revision, &$created = null, &$applied = null ) {
		$created = [];
		$applied = null;
		// Mirror the real writer's schema gate at this seam (pinned against
		// the real writer above): a non-null layout with no column is the
		// 503; a null layout is a skipped no-op.
		foreach ( (array) $items as $item ) {
			if ( is_array( $item ) && array_key_exists( 'header_layout', $item ) && null !== $item['header_layout'] && self::$writer_unavailable ) {
				return new WP_Error( 'session_header_layout_schema_unavailable',
					'Session header layouts are unavailable until the syllabus column exists. Run `wp iarf-lms session-layout-schema apply --yes` first.',
					[ 'status' => 503, 'field' => 'header_layout' ] );
			}
		}
		if ( $expected_revision !== self::$course->content_revision ) return new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
		self::$syllabus_writes[] = $items;
		foreach ( $items as $item ) {
			foreach ( self::$rows as &$row ) {
				if ( (int) $row['id'] !== (int) $item['id'] ) continue;
				if ( array_key_exists( 'image_attachment_id', $item ) ) $row['image_attachment_id'] = $item['image_attachment_id'];
				if ( array_key_exists( 'image_fit', $item ) ) $row['image_fit'] = $item['image_fit'];
				if ( array_key_exists( 'header_layout', $item ) ) $row['header_layout'] = $item['header_layout'];
				if ( isset( $item['image_position'] ) ) { $row['image_position_x'] = $item['image_position']['x']; $row['image_position_y'] = $item['image_position']['y']; }
			}
			unset( $row );
		}
		self::$course->content_revision++;
		$applied = self::$course->content_revision;
		return true;
	}
}

Layout_Cover_Course_Service::$course = (object) [
	'id' => 41, 'content_revision' => 12, 'cover_mode' => 'schedule',
	'header_layout' => 'immersive', 'header_image_fit' => 'contain',
	'image_attachment_id' => 200, 'image_url' => '', 'image_thumbnail_path' => '',
	'image_position_x' => 50, 'image_position_y' => 50,
	'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => '', 'catalogue_image_thumbnail_path' => '',
	'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50,
	'library_item_id' => 0,
];
$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );
Layout_Cover_Course_Service::$rows = [
	[ 'id' => 168, 'parent_id' => 0, 'title' => 'Opening session', 'library_sync_mode' => 'owned', 'start_date' => $future, 'duration_minutes' => 60,
		'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover', 'header_layout' => 'split' ],
	[ 'id' => 169, 'parent_id' => 168, 'title' => 'Opening slot', 'library_sync_mode' => 'owned', 'start_date' => $future, 'duration_minutes' => 60,
		'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain', 'header_layout' => 'immersive' ],
	[ 'id' => 170, 'parent_id' => 0, 'title' => 'Plain session', 'library_sync_mode' => 'owned', 'start_date' => $future, 'duration_minutes' => 60,
		'image_attachment_id' => 0, 'image_position_x' => 50, 'image_position_y' => 50, 'image_fit' => null, 'header_layout' => null ],
];
$covers = new IARF_LMS_Cover_Mutation_Service( new Layout_Cover_Course_Service() );

// Exact frontend body: layout-only counts as a change.
$result = $covers->update( 41, [ 'target' => 'session_cover', 'expected_revision' => 12, 'syllabus_id' => 168, 'header_layout' => 'immersive' ], 1 );
layout_check( ! is_wp_error( $result ) && 13 === $result['content_revision'] && 'immersive' === $result['header_layout']
	&& 'immersive' === $result['effective_header_layout'] && [ 'header_layout' => 'immersive' ] === $result['requested_assignment']
	&& 'immersive' === Layout_Cover_Course_Service::$rows[0]['header_layout'],
	'session_cover header_layout-only PATCH failed' );

// Exact frontend body with null: clears to inherit the course.
$result = $covers->update( 41, [ 'target' => 'session_cover', 'expected_revision' => 13, 'syllabus_id' => 168, 'header_layout' => null ], 1 );
layout_check( ! is_wp_error( $result ) && null === $result['header_layout'] && 'immersive' === $result['effective_header_layout']
	&& null === Layout_Cover_Course_Service::$rows[0]['header_layout'],
	'session_cover header_layout null did not clear to inherit' );

// Combined with position, fit, and attachment assignment.
$result = $covers->update( 41, [ 'target' => 'session_cover', 'expected_revision' => 14, 'syllabus_id' => 168,
	'attachment_id' => 0, 'image_position' => [ 'x' => 10, 'y' => 90 ], 'image_fit' => 'contain', 'header_layout' => 'split' ], 1 );
layout_check( ! is_wp_error( $result ) && 'split' === $result['header_layout'] && 'split' === $result['effective_header_layout']
	&& 'contain' === $result['image_fit'] && 0 === $result['attachment_id'],
	'combined session_cover PATCH did not apply layout with position/fit/attachment' );
layout_check( isset( $result['requested_assignment']['header_layout'] ) && isset( $result['requested_assignment']['image_fit'] )
	&& isset( $result['requested_assignment']['image_position'] ) && isset( $result['requested_assignment']['attachment_id'] ),
	'combined PATCH receipt lost part of the requested assignment' );

// Omission preserves the stored split layout.
$result = $covers->update( 41, [ 'target' => 'session_cover', 'expected_revision' => 15, 'syllabus_id' => 168, 'image_fit' => 'cover' ], 1 );
layout_check( ! is_wp_error( $result ) && 'split' === Layout_Cover_Course_Service::$rows[0]['header_layout'], 'omitting header_layout in a covers PATCH reset it' );

// Rejections leave the revision untouched.
$revision_before = Layout_Cover_Course_Service::$course->content_revision;
$writes_before = count( Layout_Cover_Course_Service::$syllabus_writes ) + count( Layout_Cover_Course_Service::$course_writes );
$catalogue = $covers->update( 41, [ 'target' => 'catalogue_image', 'expected_revision' => $revision_before, 'header_layout' => 'split' ], 1 );
layout_check( is_wp_error( $catalogue ) && 'invalid_cover_field' === $catalogue->get_error_code() && 400 === $catalogue->get_error_data()['status'], 'catalogue_image accepted header_layout' );
$course_null = $covers->update( 41, [ 'target' => 'course_cover', 'expected_revision' => $revision_before, 'header_layout' => null ], 1 );
layout_check( is_wp_error( $course_null ) && 'invalid_header_layout' === $course_null->get_error_code() && 400 === $course_null->get_error_data()['status'], 'course_cover accepted a null header_layout' );
$bad_session = $covers->update( 41, [ 'target' => 'session_cover', 'syllabus_id' => 168, 'expected_revision' => $revision_before, 'header_layout' => 'fill' ], 1 );
layout_check( is_wp_error( $bad_session ) && 'invalid_session_header_layout' === $bad_session->get_error_code()
	&& 400 === $bad_session->get_error_data()['status'] && '/header_layout' === $bad_session->get_error_data()['path'], 'invalid session layout was not a 400 with its path' );
$empty = $covers->update( 41, [ 'target' => 'session_cover', 'syllabus_id' => 168, 'expected_revision' => $revision_before ], 1 );
layout_check( is_wp_error( $empty ) && 'empty_cover_patch' === $empty->get_error_code(), 'an empty session_cover patch was accepted' );
$occurrence = $covers->update( 41, [ 'target' => 'session_cover', 'syllabus_id' => 169, 'expected_revision' => $revision_before, 'header_layout' => 'split' ], 1 );
layout_check( is_wp_error( $occurrence ) && 'occurrence_cover_inherited' === $occurrence->get_error_code() && 168 === $occurrence->get_error_data()['parent_session_id'], 'occurrence session_cover layout was not rejected to its parent' );
layout_check( Layout_Cover_Course_Service::$course->content_revision === $revision_before
	&& count( Layout_Cover_Course_Service::$syllabus_writes ) + count( Layout_Cover_Course_Service::$course_writes ) === $writes_before,
	'a rejected covers layout reached a writer' );

// Course target keeps today's behaviour.
$result = $covers->update( 41, [ 'target' => 'course_cover', 'expected_revision' => $revision_before, 'header_layout' => 'split' ], 1 );
layout_check( ! is_wp_error( $result ) && 'split' === $result['header_layout'] && 'split' === Layout_Cover_Course_Service::$course->header_layout, 'course_cover layout write broke' );
$result = $covers->update( 41, [ 'target' => 'session_cover', 'syllabus_id' => 170, 'expected_revision' => Layout_Cover_Course_Service::$course->content_revision, 'header_layout' => 'immersive' ], 1 );
layout_check( ! is_wp_error( $result ) && 'immersive' === $result['header_layout'] && 'immersive' === $result['effective_header_layout'], 'session layout override did not beat the course layout' );

// Writer 503 propagates through the covers PATCH; a null write still works.
// With the column missing no session can hold a stored override, so the
// fixture first drops every stored layout to the column default.
Layout_Cover_Course_Service::$rows[0]['header_layout'] = null;
Layout_Cover_Course_Service::$rows[2]['header_layout'] = null;
Layout_Cover_Course_Service::$writer_unavailable = true;
$revision_before = Layout_Cover_Course_Service::$course->content_revision;
$unavailable = $covers->update( 41, [ 'target' => 'session_cover', 'syllabus_id' => 168, 'expected_revision' => $revision_before, 'header_layout' => 'immersive' ], 1 );
layout_check( is_wp_error( $unavailable ) && 'session_header_layout_schema_unavailable' === $unavailable->get_error_code()
	&& 503 === $unavailable->get_error_data()['status'] && str_contains( $unavailable->get_error_message(), 'wp iarf-lms session-layout-schema apply --yes' ),
	'covers PATCH did not surface the writer 503 naming the schema command' );
$null_ok = $covers->update( 41, [ 'target' => 'session_cover', 'syllabus_id' => 168, 'expected_revision' => $revision_before, 'header_layout' => null ], 1 );
layout_check( ! is_wp_error( $null_ok ) && null === Layout_Cover_Course_Service::$rows[0]['header_layout'], 'a null layout write was refused while the column is missing' );
Layout_Cover_Course_Service::$writer_unavailable = false;

// Covers schema document.
$cover_schema = IARF_LMS_Cover_Mutation_Service::schema_document();
layout_check( [ 'string', 'null' ] === $cover_schema['properties']['header_layout']['type']
	&& [ 'immersive', 'split', null ] === $cover_schema['properties']['header_layout']['enum']
	&& str_contains( $cover_schema['properties']['header_layout']['description'], 'session_cover' )
	&& str_contains( $cover_schema['properties']['header_layout']['description'], 'inherit' ),
	'covers schema does not document nullable session header_layout' );

// --------------------------------------------------------------- covers GET
final class Layout_Request implements ArrayAccess {
	private array $route;
	private array $body;
	public function __construct( array $body = [], array $route = [] ) { $this->body = $body; $this->route = $route + [ 'id' => 41 ]; }
	public function get_json_params() { return $this->body; }
	public function offsetExists( $key ): bool { return isset( $this->route[ $key ] ); }
	public function offsetGet( $key ): mixed { return $this->route[ $key ] ?? null; }
	public function offsetSet( $key, $value ): void { $this->route[ $key ] = $value; }
	public function offsetUnset( $key ): void { unset( $this->route[ $key ] ); }
}
// Restore the fixture the GET reads: 168 split, 169 stray immersive, 170 null.
Layout_Cover_Course_Service::$rows[0]['header_layout'] = 'split';
Layout_Cover_Course_Service::$rows[0]['image_attachment_id'] = 202;
Layout_Cover_Course_Service::$course->header_layout = 'immersive';
Layout_Cover_Course_Service::$course->cover_mode = 'schedule';
$controller = new IARF_LMS_Course_Cover_Controller( new Layout_Cover_Course_Service(), static fn( $id ) => 41 === (int) $id );
$read = $controller->get_cover( new Layout_Request() );
$by_id = [];
foreach ( $read['session_covers'] as $cover ) $by_id[ $cover['syllabus_id'] ] = $cover;
layout_check( 'split' === $by_id[168]['header_layout'] && 'split' === $by_id[168]['effective_header_layout'], 'covers GET lost the session layout' );
layout_check( 'split' === $by_id[169]['header_layout'] && 'split' === $by_id[169]['effective_header_layout'] && true === $by_id[169]['inherited'] && 168 === $by_id[169]['cover_syllabus_id'], 'covers GET did not report the parent layout to the occurrence' );
layout_check( null === $by_id[170]['header_layout'] && 'immersive' === $by_id[170]['effective_header_layout'], 'covers GET did not inherit the course layout for a null session' );
layout_check( 'split' === ( $read['effective_hero']['header_layout'] ?? null ), 'covers GET effective hero lost the parent layout' );

// ------------------------------------------------------- course GET hydrate
$projection = new IARF_LMS_Course_Projection_Service();
$hydrate_item = new ReflectionMethod( $projection, 'hydrate_syllabus_image' );
$hydrate_item->setAccessible( true );
$parent_item = (object) [ 'id' => 168, 'parent_id' => 0, 'title' => 'Opening', 'image_attachment_id' => 202,
	'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover', 'header_layout' => 'split' ];
$child_item = (object) [ 'id' => 169, 'parent_id' => 168, 'title' => 'Slot', 'image_attachment_id' => 201,
	'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain', 'header_layout' => 'immersive' ];
$hydrate_item->invoke( $projection, $parent_item );
layout_check( 'split' === $parent_item->header_layout, 'course GET parent lost its layout' );
$hydrate_item->invoke( $projection, $child_item );
layout_check( null === $child_item->header_layout, 'course GET occurrence without its owner exposed a dormant layout' );
$hydrate_item->invoke( $projection, $child_item, $parent_item );
layout_check( 'split' === $child_item->header_layout, 'course GET occurrence did not inherit the parent layout' );
$legacy_item = (object) [ 'id' => 170, 'parent_id' => 0, 'title' => 'Legacy snapshot row', 'image_attachment_id' => 0,
	'image_position_x' => 50, 'image_position_y' => 50 ];
$hydrate_item->invoke( $projection, $legacy_item );
layout_check( property_exists( $legacy_item, 'header_layout' ) && null === $legacy_item->header_layout, 'a pre-column snapshot row did not normalise to null on read' );
$legacy_item->header_layout = 'fill';
$hydrate_item->invoke( $projection, $legacy_item );
layout_check( null === $legacy_item->header_layout, 'an invalid snapshot layout did not normalise to null on read' );

// --------------------------------------------------------------------- hero
$hydrate_course = new ReflectionMethod( $projection, 'hydrate_course_image' );
$hydrate_course->setAccessible( true );
$now = time();
$hero_parent = [ 'id' => 168, 'parent_id' => 0, 'title' => 'Opening', 'start_date' => gmdate( 'Y-m-d H:i:s', $now - 300 ),
	'duration_minutes' => 60, 'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67,
	'image_fit' => 'cover', 'header_layout' => 'split' ];
$hero_child = [ 'id' => 169, 'parent_id' => 168, 'title' => 'Slot', 'start_date' => gmdate( 'Y-m-d H:i:s', $now - 300 ),
	'duration_minutes' => 60, 'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96,
	'image_fit' => 'contain', 'header_layout' => 'immersive' ];
$hero_course = static fn( $mode = 'schedule' ) => (object) [
	'title' => 'Course', 'image_attachment_id' => 200, 'image_position_x' => 10, 'image_position_y' => 90,
	'catalogue_image_attachment_id' => 0, 'catalogue_image_position_x' => 30, 'catalogue_image_position_y' => 70,
	'cover_mode' => $mode, 'header_layout' => 'immersive', 'header_image_fit' => 'contain',
];
$projected = $hydrate_course->invoke( $projection, $hero_course(), [ $hero_parent, $hero_child ] );
layout_check( 'session' === $projected->hero_image['source'] && 'split' === $projected->hero_image['header_layout'], 'schedule hero did not carry the hero parent layout' );
$fixed = $hydrate_course->invoke( $projection, $hero_course( 'fixed' ), [ $hero_parent, $hero_child ] );
layout_check( 'item' === $fixed->hero_image['source'] && array_key_exists( 'header_layout', $fixed->hero_image ) && null === $fixed->hero_image['header_layout'], 'course-cover hero layout was not explicit null' );
$legacy_parent = $hero_parent;
unset( $legacy_parent['header_layout'] );
$legacy_hero = $hydrate_course->invoke( $projection, $hero_course(), [ $legacy_parent, $hero_child ] );
layout_check( 'session' === $legacy_hero->hero_image['source'] && null === $legacy_hero->hero_image['header_layout'], 'hero from a pre-column row did not carry explicit null' );

// ---------------------------------------------------------- catalogue list
final class Layout_Catalogue_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public object $course;
	public array $syllabus_rows = [];
	public bool $layout_present = false;
	public array $syllabus_queries = [];
	public function __construct() {
		$this->course = (object) [
			'id' => 41, 'title' => 'Course', 'slug' => 'course', 'status' => 'published',
			'published_revision_id' => 0, 'header_layout' => 'immersive', 'header_image_fit' => 'contain', 'cover_mode' => 'schedule',
			'image_attachment_id' => 0, 'image_url' => '', 'image_thumbnail_path' => '', 'image_position_x' => 50, 'image_position_y' => 50,
			'catalogue_image_attachment_id' => 0, 'catalogue_image_url' => '', 'catalogue_image_thumbnail_path' => '',
			'catalogue_image_position_x' => 50, 'catalogue_image_position_y' => 50,
			'timezone' => 'UTC', 'first_session_date' => null, 'last_session_date' => null,
			'next_session_date' => null, 'next_session_id' => 0, 'next_session_title' => '', 'next_session_duration_minutes' => 0,
		];
	}
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$sql = str_replace( '%i', '%s', (string) $sql );
		$i = 0;
		return (string) preg_replace_callback( '/%[sd]/', static function ( $m ) use ( $args, &$i ) {
			$v = $args[ $i++ ] ?? null;
			return 'd' === $m[0][1] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $sql );
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'SHOW COLUMNS' ) && str_contains( $sql, 'header_layout' ) ) return $this->layout_present ? 'header_layout' : null;
		return null;
	}
	public function get_results( $sql, $format = null ) {
		if ( str_contains( $sql, "FROM {$this->prefix}iarf_lms_enrollment" ) ) return [];
		if ( str_contains( $sql, 'FROM wp_iarf_lms_courses c WHERE' ) ) return [ clone $this->course ];
		if ( str_contains( $sql, 'iarf_lms_syllabus' ) ) {
			$this->syllabus_queries[] = $sql;
			if ( ! str_contains( $sql, 'image_fit' ) ) throw new RuntimeException( 'Catalogue syllabus query omitted parent image fit.' );
			return $this->syllabus_rows;
		}
		throw new RuntimeException( 'Unexpected catalogue SQL: ' . $sql );
	}
}

$catalogue = new IARF_LMS_Course_Projection_Service();
$list_parent = [ 'id' => 168, 'course_id' => 41, 'parent_id' => 0, 'title' => 'Opening', 'start_date' => $future,
	'duration_minutes' => 60, 'image_attachment_id' => 202, 'image_position_x' => 33, 'image_position_y' => 67, 'image_fit' => 'cover' ];
$list_child = [ 'id' => 169, 'course_id' => 41, 'parent_id' => 168, 'title' => 'Slot', 'start_date' => $future,
	'duration_minutes' => 60, 'image_attachment_id' => 201, 'image_position_x' => 4, 'image_position_y' => 96, 'image_fit' => 'contain' ];

$list_db = new Layout_Catalogue_DB();
$list_db->layout_present = true;
$with_layout = $list_parent;
$with_layout['header_layout'] = 'split';
$with_child_layout = $list_child;
$with_child_layout['header_layout'] = 'immersive';
$list_db->syllabus_rows = [ $with_layout, $with_child_layout ];
$GLOBALS['wpdb'] = $list_db;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$list_present = $catalogue->get_courses( 'all', 1 );
layout_check( 1 === count( $list_present ) && str_contains( $list_db->syllabus_queries[0] ?? '', 'header_layout' ), 'catalogue query omitted header_layout although the column exists' );
layout_check( 'split' === ( $list_present[0]->hero_image['header_layout'] ?? null ), 'catalogue hero_image did not carry the hero session layout' );

$list_db = new Layout_Catalogue_DB();
$list_db->layout_present = false;
$list_db->syllabus_rows = [ $list_parent, $list_child ];
$GLOBALS['wpdb'] = $list_db;
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$list_absent = $catalogue->get_courses( 'all', 1 );
layout_check( 1 === count( $list_absent ) && ! str_contains( $list_db->syllabus_queries[0] ?? '', 'header_layout' ), 'catalogue query named header_layout before the column exists' );
layout_check( array_key_exists( 'header_layout', $list_absent[0]->hero_image ) && null === $list_absent[0]->hero_image['header_layout'], 'catalogue hero_image layout was not explicit null before the column exists' );

echo "LMS session header layout: {$checks} checks passed.\n";
