<?php
/** Bounded standalone contract tests; the database and Library are explicit doubles. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	private string $code;
	private $data;
	public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->data = $data; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_current_user_id(): int { return 12; }

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-reading-start-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-document-resource-resolver.php';

$checks = 0;
function check( $condition, string $message ): void {
	global $checks;
	++$checks;
	if ( ! $condition ) { throw new RuntimeException( $message ); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion diagnostics, never an HTTP response.
}
function error_is( $value, string $code ): bool { return is_wp_error( $value ) && $code === $value->get_error_code(); }
function input( int $id = 1 ): array {
	return array( 'version_id' => $id, 'toc_entry_id' => 'toc_' . str_repeat( 'a', 24 ), 'toc_revision' => str_repeat( 'b', 64 ), 'source_fingerprint' => str_repeat( 'c', 64 ) );
}
function canonical( int $id = 1 ): array {
	return input( $id ) + array( 'label' => 'Chapter two', 'target' => array( 'type' => 'pdf', 'page' => 14 ), 'source_kind' => 'manual' );
}
function attachment(): array {
	return array( 'id' => 40, 'course_id' => 5, 'library_item_id' => 0, 'library_sync_mode' => 'owned', 'document_options' => array() );
}

check( array() === IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array(), attachment(), 5 ), 'Missing Library must permit empty writes.' );
check( array() === IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( null, attachment(), array(), 5 ), 'Missing Library must permit unassigned publication.' );
check( 'whole_document' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( null, 1 )['status'], 'Missing Library must permit unassigned hydration.' );
check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ), 'library_navigation_unavailable' ), 'Nonempty writes need Library.' );
check( 'needs_review' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( array( canonical() ), 1 )['status'], 'Assigned hydration without Library must not fall back.' );

// Conditional declaration deliberately allows the preceding missing-dependency cases.
if ( ! class_exists( 'Free_Library_Version_Navigation_Service' ) ) {
	final class Free_Library_Version_Navigation_Service {
		public static array $selections = array();
		public static array $denied = array();
		public static array $calls = array();
		public static bool $substitute_version = false;
		public static string $reader_prefix = '/library/read/';
		public function resolve_selection( $id, $entry, $revision, $fingerprint, $course = 0 ) {
			self::$calls[] = array( 'resolve', $id, $course );
			if ( isset( self::$denied[$id] ) ) { return new WP_Error( 'library_denied' ); }
			$value = self::$selections[$id] ?? null;
			if ( ! $value || $value['toc_entry_id'] !== $entry || $value['toc_revision'] !== $revision || $value['source_fingerprint'] !== $fingerprint ) { return new WP_Error( 'stale_selection' ); }
			if ( self::$substitute_version ) { $value['version_id'] = 999; }
			return $value + array( 'reader_path' => '/library/read/' . $id . '#page=14' );
		}
		public function approved_selection_path( array $selection, $course = 0 ) {
			$id = $selection['version_id'];
			self::$calls[] = array( 'approve', $id, $course );
			$current = self::$selections[$id] ?? null;
			if ( isset( self::$denied[$id] ) || ! $current || $selection['source_fingerprint'] !== $current['source_fingerprint'] ) { return new WP_Error( 'library_denied_or_changed' ); }
			return array( 'reader_path' => self::$reader_prefix . $id . '#page=' . ( $selection['target']['page'] ?? 1 ), 'label' => $selection['label'], 'review_required' => $current['toc_revision'] !== $selection['toc_revision'] );
		}
		public function rebind_selection( array $selection, $delivery, $course = 0 ) {
			self::$calls[] = array( 'rebind', $selection['version_id'], $delivery, $course );
			if ( isset( self::$denied[$delivery] ) || ! isset( self::$selections[$delivery] ) ) { return new WP_Error( 'rebind_denied' ); }
			return self::$selections[$delivery] + array( 'reader_path' => '/library/read/' . $delivery );
		}
	}
}

if ( in_array( '--legacy-projection', $argv, true ) ) {
	// This process deliberately has no canonical Library projection method.
	final class Free_Library_Document_Resource_Service {}
	$wpdb = new class {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public bool $fail = false;
		public array $rows = array();
		public array $errors_before_read = array();
		public function prepare( $query, ...$args ): string { return $query; }
		public function get_results( $query, $output ): array {
			$this->errors_before_read[] = $this->last_error;
			if ( $this->fail ) { $this->last_error = 'Synthetic legacy projection fault.'; }
			return false !== strpos( $query, 'SELECT DISTINCT s.library_version_id' ) ? array( array( 'library_version_id' => 1 ) ) : $this->rows;
		}
	};
	$wpdb->rows = array( array( 'id' => 101, 'source_version_id' => 1 ) );
	check( 101 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Older Library fallback retains its exact source mapping.' );
	$wpdb->last_error = 'Unrelated earlier failure.';
	check( 101 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ) && '' === end( $wpdb->errors_before_read ), 'Legacy projection clears last_error before its checked lookup.' );
	$wpdb->rows[] = array( 'id' => 102, 'source_version_id' => 1 );
	check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Legacy ambiguous projection remains zero.' );
	$wpdb->rows[] = array( 'id' => 1, 'source_version_id' => 0 );
	check( 1 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Legacy exact ID keeps priority over source-lineage matches.' );
	$wpdb->rows = array( array( 'id' => 101, 'source_version_id' => 99 ) );
	check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Legacy missing mapping remains zero.' );
	$wpdb->rows = array( array( 'id' => 101, 'source_version_id' => 1 ) );
	$wpdb->fail = true;
	check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Legacy lookup faults fail closed despite returned rows.' );
	$wpdb->fail = false; $wpdb->last_error = '';
	$published = attachment(); $published['library_item_id'] = 80;
	$tracks = array( array( 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 40, 'role' => 'main', 'readiness_status' => 'ready', 'sources' => array( array( 'library_version_id' => 1, 'readiness_status' => 'ready' ) ) ) );
	$error = IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, $tracks, 5 );
	check( error_is( $error, 'library_projection_service_unavailable' ) && 503 === $error->get_error_data()['status'], 'New assigned starts require the paired Library projection feature.' );
	check( array() === IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array(), $published, $tracks, 5 ), 'Unassigned old resources remain compatible with older Library.' );
	fwrite( STDOUT, 'Passed ' . $checks . " legacy projection/missing-pair checks (standalone doubles).\n" );
	exit;
}

if ( ! class_exists( 'Free_Library_Document_Resource_Service' ) ) {
	final class Free_Library_Document_Resource_Service {
	public static array $items = array();
	public static array $calls = array();
	public static array $projection_calls = array();
	public static bool $mismatch = false;
	public static bool $override_projection = false;
	public static $projection_override;
	public static function describe( $item, $user, $pins, $context ) {
		self::$calls[] = array( $item, $user, $pins, $context );
		if ( ! isset( self::$items[$item] ) ) { return new WP_Error( 'library_denied' ); }
		return array( 'item_id' => self::$mismatch ? 999 : $item, 'versions' => self::$items[$item] );
	}
	public static function resolve_projected_version( $item, $source, $course = 0 ) {
		global $wpdb;
		self::$projection_calls[] = array( $item, $source, $course );
		if ( self::$override_projection ) { return self::$projection_override; }
		if ( $wpdb->fail ) { return new WP_Error( 'library_projection_lookup_failed', '', array( 'status' => 503 ) ); }
		$ids = array();
		foreach ( $wpdb->versions as $id => $version ) {
			if ( $version['item_id'] === $item && ( $id === $source || $version['source_version_id'] === $source ) && 'ready' === $version['readiness_status'] && in_array( $version['version_role'], array( 'main', 'translated_document' ), true ) ) { $ids[] = $id; }
		}
		return 1 === count( $ids ) ? $ids[0] : new WP_Error( 'reading_start_projection_missing', '', array( 'status' => 409 ) );
	}
}
}

final class Reading_Start_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $fail = false;
	public array $queries = array();
	public array $sources = array();
	public array $tracks = array();
	public array $versions = array();
	public array $attachments = array();
	public function prepare( $query, ...$args ): string {
		$index = 0;
		return preg_replace_callback( '/%d/', static function() use ( &$index, $args ) { return (string) (int) $args[$index++]; }, $query );
	}
	public function get_results( $query, $output ): array {
		$this->queries[] = $query;
		$this->last_error = $this->fail ? 'Synthetic checked read failure.' : '';
		$rows = array();
		if ( false !== strpos( $query, 'SELECT DISTINCT s.library_version_id' ) ) {
			check( false !== strpos( $query, "t.role = 'main'" ) && false !== strpos( $query, "s.readiness_status = 'ready'" ) && false !== strpos( $query, 'a.course_id = t.course_id' ), 'Membership SQL must retain role, readiness and attachment-course joins.' );
			preg_match( '/t.course_id = (\d+).*t.entity_id = (\d+)/s', $query, $matches );
			foreach ( $this->tracks as $track ) {
				$a = $this->attachments[$track['entity_id']] ?? null;
				if ( ! $a || $a['course_id'] !== $track['course_id'] || (int) $matches[1] !== $track['course_id'] || (int) $matches[2] !== $track['entity_id'] || 'attachment' !== $track['entity_type'] || 'main' !== $track['role'] || 'ready' !== $track['readiness_status'] ) { continue; }
				foreach ( $this->sources as $source ) {
					$v = $this->versions[$source['library_version_id']] ?? null;
					if ( $source['track_id'] === $track['id'] && 'ready' === $source['readiness_status'] && $v && 'ready' === $v['readiness_status'] && in_array( $v['version_role'], array( 'main', 'translated_document' ), true ) ) { $rows[] = array( 'library_version_id' => $source['library_version_id'] ); }
				}
			}
			return $rows;
		}
		// Any Network-side projection SQL is a regression when the paired Library method exists.
		throw new RuntimeException( 'Unexpected SQL in reading-start tests.' );
	}
}

function reset_fixture(): void {
	global $wpdb;
	$wpdb = new Reading_Start_DB();
	$wpdb->attachments = array( 40 => array( 'course_id' => 5 ), 90 => array( 'course_id' => 6 ) );
	$wpdb->tracks = array(
		array( 'id' => 10, 'course_id' => 5, 'entity_type' => 'attachment', 'entity_id' => 40, 'role' => 'main', 'readiness_status' => 'ready' ),
		array( 'id' => 20, 'course_id' => 6, 'entity_type' => 'attachment', 'entity_id' => 90, 'role' => 'main', 'readiness_status' => 'ready' ),
	);
	$wpdb->sources = array( array( 'track_id' => 10, 'library_version_id' => 1, 'readiness_status' => 'ready' ), array( 'track_id' => 20, 'library_version_id' => 3, 'readiness_status' => 'ready' ) );
	$wpdb->versions = array();
	foreach ( array( 1 => 50, 2 => 60, 3 => 70, 101 => 80 ) as $id => $item ) {
		$wpdb->versions[$id] = array( 'item_id' => $item, 'source_version_id' => 101 === $id ? 1 : 0, 'readiness_status' => 'ready', 'version_role' => 'main' );
	}
	Free_Library_Version_Navigation_Service::$selections = array( 1 => canonical( 1 ), 2 => canonical( 2 ), 3 => canonical( 3 ), 101 => canonical( 101 ) );
	Free_Library_Version_Navigation_Service::$calls = array();
	Free_Library_Version_Navigation_Service::$denied = array();
	Free_Library_Version_Navigation_Service::$substitute_version = false;
	Free_Library_Version_Navigation_Service::$reader_prefix = '/library/read/';
	Free_Library_Document_Resource_Service::$items = array( 60 => array( array( 'id' => 2, 'file_type' => 'pdf' ) ), 70 => array( array( 'id' => 3, 'file_type' => 'epub' ) ) );
	Free_Library_Document_Resource_Service::$calls = array();
	Free_Library_Document_Resource_Service::$projection_calls = array();
	Free_Library_Document_Resource_Service::$mismatch = false;
	Free_Library_Document_Resource_Service::$override_projection = false;
}
function snapshot_tracks(): array {
	global $wpdb;
	$track = $wpdb->tracks[0];
	$track['sources'] = array( $wpdb->sources[0] );
	return array( $track );
}

check( array( input() ) === IARF_LMS_Resource_Reading_Start_Service::normalize_input( array( input() ) ), 'Minimal input must remain unchanged.' );
foreach ( array( null, '', '[]', array( 2 => input() ), array_fill( 0, 21, input() ), array( input(), input() ), array( input() + array( 'target' => array() ) ) ) as $invalid ) {
	check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::normalize_input( $invalid ) ), 'Strict list, fields, count and unique version validation.' );
}
foreach ( array( 'version_id' => array( 0, -1, '1', 1.0, true ), 'toc_entry_id' => array( 'toc_1', str_repeat( 'a', 24 ) ), 'toc_revision' => array( 1, str_repeat( 'B', 64 ) ), 'source_fingerprint' => array( null, str_repeat( 'f', 63 ) ) ) as $key => $values ) {
	foreach ( $values as $value ) { $entry = input(); $entry[$key] = $value; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::normalize_input( array( $entry ) ) ), 'Identifier type and syntax must be strict: ' . $key ); }
}
foreach ( array( '{}', 'null', 'false', '[', '{"0":{}}', array( input() ), array( canonical() + array( 'reader_path' => '/secret' ) ) ) as $invalid ) {
	check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::decode( $invalid ) ), 'Corrupt stored selections must not be cleared silently.' );
}
check( array( canonical() ) === IARF_LMS_Resource_Reading_Start_Service::decode( json_encode( array( canonical() ) ) ), 'Canonical stored selection round trip.' );
check( array( input() ) === IARF_LMS_Resource_Reading_Start_Service::writable_input( json_encode( array( canonical() ) ) ), 'Stored selections project onto exactly the four writable identifiers.' );
check( array( input(), input( 2 ) ) === IARF_LMS_Resource_Reading_Start_Service::writable_input( array( canonical(), canonical( 2 ) ) ), 'Writable projection preserves version order and independent selections.' );
foreach ( array( null, '', array(), '[]' ) as $empty ) {
	check( array() === IARF_LMS_Resource_Reading_Start_Service::writable_input( $empty ), 'Writable projection preserves unassigned legacy resources.' );
}
foreach ( array( '{}', 'null', '[', array( input() ), array( canonical() + array( 'reader_path' => '/secret' ) ) ) as $invalid ) {
	check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::writable_input( $invalid ) ), 'Writable projection must reject corruption before dropping canonical fields.' );
}
check( null === IARF_LMS_Resource_Reading_Start_Service::encode( array() ), 'Empty encoded assignment is null.' );
foreach ( array( array( 'type' => 'pdf', 'page' => 0 ), array( 'type' => 'pdf', 'page' => '4' ), array( 'type' => 'pdf', 'page' => 4, 'url' => 'https://bad.test' ), array( 'type' => 'epub', 'href' => 'https://bad.test/x' ), array( 'type' => 'epub', 'href' => '//bad.test/x' ), array( 'type' => 'epub', 'href' => "chapter\n.xhtml" ) ) as $target ) {
	$entry = canonical(); $entry['target'] = $target; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::encode( array( $entry ) ) ), 'Reject unsafe or unnormalized stored targets.' );
}
$epub = canonical( 2 ); $epub['target'] = array( 'type' => 'epub', 'href' => '../Text/chapter.xhtml?edition=2#start' ); $epub['source_kind'] = 'epub3_nav';
check( array( $epub ) === IARF_LMS_Resource_Reading_Start_Service::decode( array( $epub ) ), 'Keep Library-compatible parent-relative, query and fragment targets.' );

reset_fixture();
$written = IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 );
check( array( canonical() ) === $written, 'Owned main source selected from the exact attachment.' );
check( false === strpos( IARF_LMS_Resource_Reading_Start_Service::encode( $written ), 'reader_path' ), 'Never persist navigation delivery paths.' );
check( false === strpos( IARF_LMS_Resource_Reading_Start_Service::encode( $written ), '/library/' ), 'Never persist derived delivery URLs.' );
check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 3 ) ), attachment(), 5 ), 'reading_start_version_not_member' ), 'Another course source must not confer membership.' );
check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 6 ), 'reading_start_course_mismatch' ), 'A foreign course ID is not a permission bypass.' );
foreach ( array( 'readiness_status' => 'pending', 'role' => 'translated_document', 'entity_type' => 'syllabus' ) as $field => $value ) {
	reset_fixture(); $wpdb->tracks[0][$field] = $value; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ) ), 'Only ready canonical attachment main tracks qualify.' );
}
reset_fixture(); $wpdb->sources[0]['readiness_status'] = 'pending'; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ) ), 'Pending sources do not qualify.' );
reset_fixture(); $wpdb->versions[1]['readiness_status'] = 'pending'; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ) ), 'Pending Library versions do not qualify.' );
reset_fixture(); $wpdb->fail = true; check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ), 'reading_start_database_error' ), 'A checked membership read error must fail closed, even with returned rows.' );
reset_fixture(); Free_Library_Version_Navigation_Service::$denied[1] = true; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ) ), 'Course membership never bypasses fresh Library authority.' );
reset_fixture(); Free_Library_Version_Navigation_Service::$substitute_version = true; check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), attachment(), 5 ), 'reading_start_selection_mismatch' ), 'Navigation cannot substitute another version.' );

reset_fixture(); $linked = attachment(); $linked['library_sync_mode'] = 'linked'; $linked['library_item_id'] = 60;
check( array( canonical( 2 ) ) === IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 2 ) ), $linked, 5 ), 'Primary linked item membership uses ordinary Library descriptor policy.' );
check( array( 60, 12, array(), 'view' ) === Free_Library_Document_Resource_Service::$calls[0], 'Descriptor context stays view, using the current user.' );
check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input() ), $linked, 5 ) ), 'Owned sources do not grant access to an unrelated linked item.' );
$alternative = attachment(); $alternative['document_options'] = array( array( 'library_item_id' => 60, 'version_ids' => array( 2 ) ) );
check( array( canonical( 2 ) ) === IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 2 ) ), $alternative, 5 ), 'Curated option exact pin qualifies.' );
$alternative['document_options'][0]['version_ids'] = array( 99 ); check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 2 ) ), $alternative, 5 ) ), 'An unpinned alternative version does not qualify.' );
Free_Library_Document_Resource_Service::$mismatch = true; check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 2 ) ), $linked, 5 ), 'library_descriptor_mismatch' ), 'Descriptor item mismatch is rejected.' );
reset_fixture(); Free_Library_Document_Resource_Service::$items[60][0]['file_type'] = 'epub'; check( error_is( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 2 ) ), $linked, 5 ), 'reading_start_format_mismatch' ), 'A stale descriptor format cannot authorize a different target format.' );

reset_fixture(); $published = attachment(); $published['library_item_id'] = 80;
$final = IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, snapshot_tracks(), 5 );
check( array( canonical( 101 ) ) === $final, 'Publication binds to the exact source-version projection.' );
check( array( array( 80, 1, 5 ) ) === Free_Library_Document_Resource_Service::$projection_calls, 'Publication forwards explicit working-course authority to the canonical Library lookup.' );
check( in_array( array( 'rebind', 1, 101, 5 ), Free_Library_Version_Navigation_Service::$calls, true ), 'Source-to-delivery binding calls Library rebind.' );
check( array( canonical( 101 ) ) === IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( $final, $published, snapshot_tracks(), 5 ), 'An already-delivery selection remains exact and is freshly approved.' );
check( array( canonical( 101 ) ) === IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 101 ) ), $published, 5 ), 'Owned primary projection membership requires source track lineage.' );
check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, array(), 5 ) ), 'Publication must include the selected main source.' );
reset_fixture(); unset( $wpdb->versions[101] ); check( error_is( IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, snapshot_tracks(), 5 ), 'reading_start_projection_missing' ), 'Missing exact mapping blocks publication.' );
reset_fixture(); $wpdb->versions[102] = $wpdb->versions[101]; check( error_is( IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, snapshot_tracks(), 5 ), 'reading_start_projection_missing' ), 'Ambiguous mapping blocks publication.' );
reset_fixture(); $wpdb->versions[101]['source_version_id'] = 3; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 101 ) ), $published, 5 ) ), 'A projection from another course does not inherit membership.' );
reset_fixture(); Free_Library_Version_Navigation_Service::$denied[101] = true; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, snapshot_tracks(), 5 ) ), 'Delivery authorization cannot be bypassed during publication.' );
reset_fixture(); check( array( canonical( 2 ) ) === IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical( 2 ) ), $linked, array(), 5 ), 'Linked selections retain the same exact version.' );

reset_fixture(); $before_queries = count( $wpdb->queries );
check( 101 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Existing resolver delegates paired projection mapping to Library.' );
check( array( array( 80, 1, 0 ) ) === Free_Library_Document_Resource_Service::$projection_calls, 'Existing resolver uses ordinary course-zero Library authority.' );
check( $before_queries === count( $wpdb->queries ), 'Paired resolver emits no Network Library-projection SQL.' );
unset( $wpdb->versions[101] ); check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Paired missing mapping preserves the legacy zero interface.' );
reset_fixture(); $wpdb->versions[102] = $wpdb->versions[101]; check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Paired ambiguous mapping preserves the legacy zero interface.' );
reset_fixture(); $wpdb->fail = true; check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Paired lookup faults preserve the legacy zero interface.' );
reset_fixture(); $failure = new WP_Error( 'library_projection_lookup_failed', '', array( 'status' => 503 ) );
Free_Library_Document_Resource_Service::$override_projection = true; Free_Library_Document_Resource_Service::$projection_override = $failure;
check( $failure === IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, snapshot_tracks(), 5 ), 'Reading-start publication propagates canonical Library mapping errors.' );
check( $failure === IARF_LMS_Resource_Reading_Start_Service::resolve_for_write( array( input( 101 ) ), $published, 5 ), 'Projection membership propagates Library infrastructure errors instead of misreporting membership.' );
foreach ( array( 0, -1, '101', 101.0, true, false, null, INF, NAN, array( 'id' => 101 ) ) as $invalid ) {
	reset_fixture(); Free_Library_Document_Resource_Service::$override_projection = true; Free_Library_Document_Resource_Service::$projection_override = $invalid;
	$error = IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( array( canonical() ), $published, snapshot_tracks(), 5 );
	check( error_is( $error, 'reading_start_projection_invalid' ), 'Canonical Library projection results must be finite positive PHP integers.' );
	check( 0 === IARF_LMS_Document_Resource_Resolver::primary_projection_version( 80, 1 ), 'Legacy resolver rejects invalid paired return types without coercion.' );
}

reset_fixture(); $assigned = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( array( canonical() ), 1, 5 );
check( 'assigned' === $assigned['status'] && '/library/read/1#page=14' === $assigned['reader_path'] && false === $assigned['review_required'], 'Fresh hydration retains the assigned target.' );
check( 'whole_document' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( array( canonical() ), 2, 5 )['status'], 'A second format/version never inherits the first reading start.' );
Free_Library_Version_Navigation_Service::$selections[1]['toc_revision'] = str_repeat( 'd', 64 );
$reviewed = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( array( canonical() ), 1, 5 );
check( 'assigned' === $reviewed['status'] && true === $reviewed['review_required'] && '/library/read/1#page=14' === $reviewed['reader_path'], 'Cosmetic TOC changes retain the approved target and flag review.' );
Free_Library_Version_Navigation_Service::$selections[1]['source_fingerprint'] = str_repeat( 'e', 64 );
$stale = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( array( canonical() ), 1, 5 );
check( 'needs_review' === $stale['status'] && null === $stale['reader_path'], 'Changed source bytes remove the path instead of opening at the beginning.' );
reset_fixture(); Free_Library_Version_Navigation_Service::$denied[1] = true; check( 'needs_review' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( array( canonical() ), 1, 5 )['status'], 'Denied Library access returns no assigned delivery path.' );

// Working rows retain their staged pin while the document choice uses its
// authorized published projection. Hydration must bridge that exact lineage.
reset_fixture(); $working = attachment(); $working['library_item_id'] = 80;
$stored = array( canonical() ); $before_stored = $stored;
$projected = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $stored, 101, 5, $working, snapshot_tracks() );
check( 'assigned' === $projected['status'] && '/library/read/101#page=14' === $projected['reader_path'], 'A working staged pin opens at its chapter on the exact published document.' );
check( $before_stored === $stored && in_array( array( 'rebind', 1, 101, 5 ), Free_Library_Version_Navigation_Service::$calls, true ), 'Working hydration uses Library rebinding without changing stored selections.' );
check( array( array( 80, 1, 5 ) ) === Free_Library_Document_Resource_Service::$projection_calls, 'Working projection keeps the exact course/item/source authority.' );
check( 'whole_document' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $stored, 2, 5, $working, snapshot_tracks() )['status'], 'An unrelated document version never inherits the projected reading start.' );
foreach ( array( array_replace( $working, array( 'course_id' => 6 ) ), array_replace( $working, array( 'library_sync_mode' => 'linked' ) ) ) as $unrelated ) {
    reset_fixture();
    check( 'whole_document' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $stored, 101, 5, $unrelated, snapshot_tracks() )['status'] && array() === Free_Library_Document_Resource_Service::$projection_calls, 'A foreign course or linked resource cannot borrow owned-copy lineage.' );
}
reset_fixture(); $foreign_tracks = snapshot_tracks(); $foreign_tracks[0]['entity_id'] = 90;
check( 'whole_document' === IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $stored, 101, 5, $working, $foreign_tracks )['status'] && array() === Free_Library_Document_Resource_Service::$projection_calls, 'Another material source cannot authorize a projected assignment.' );
reset_fixture(); Free_Library_Document_Resource_Service::$override_projection = true; Free_Library_Document_Resource_Service::$projection_override = new WP_Error( 'denied_projection' );
$unavailable = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $stored, 101, 5, $working, snapshot_tracks() );
check( 'needs_review' === $unavailable['status'] && null === $unavailable['reader_path'], 'A denied or ambiguous projection never falls back to the document beginning.' );
reset_fixture(); Free_Library_Version_Navigation_Service::$denied[101] = true;
$unavailable = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $stored, 101, 5, $working, snapshot_tracks() );
check( 'needs_review' === $unavailable['status'] && null === $unavailable['reader_path'], 'A denied rebinding never publishes a guessed chapter URL.' );

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-reading-start-presenter.php';
reset_fixture(); Free_Library_Version_Navigation_Service::$reader_prefix = '/library/reader/';
$material = (object) ( $working + array(
    'reading_starts' => json_encode( $stored ), 'reader_url' => 'https://example.test/library/reader/101',
    'download_url' => '/protected/download/101', 'selected_document_item_id' => 80,
    'document_choices' => array(
        array( 'library_item_id' => 80, 'versions' => array( array( 'id' => 101, 'reader_url' => 'https://example.test/library/reader/101' ) ) ),
        array( 'library_item_id' => 60, 'versions' => array( array( 'id' => 2, 'reader_url' => 'https://example.test/library/reader/2' ) ) ),
    ),
) );
$stored_bytes = $material->reading_starts;
IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, 5, 'https://example.test/library/', snapshot_tracks() );
check( 'https://example.test/library/reader/101#page=14' === $material->reader_url && $material->reader_url === $material->document_choices[0]['versions'][0]['reader_url'], 'The working material and primary choice both open the projected chapter.' );
check( 'https://example.test/library/reader/2' === $material->document_choices[1]['versions'][0]['reader_url'] && '/protected/download/101' === $material->download_url && $stored_bytes === $material->reading_starts, 'Primary projection hydration preserves alternatives, downloads and stored pins.' );

// Exercise delegation to the real canonicalizer interface without adding a Library dependency.
if ( ! class_exists( 'Free_Library_Version_TOC_Service' ) ) {
	final class Free_Library_Version_TOC_Service {
	public static int $calls = 0;
	public function canonicalize_entries( $entries ) {
		++self::$calls;
		if ( 'normalize-me.xhtml' === $entries[0]['target']['href'] ) { $entries[0]['target']['href'] = 'normalized.xhtml'; }
		return $entries;
	}
}
}
check( array( $epub ) === IARF_LMS_Resource_Reading_Start_Service::decode( array( $epub ) ), 'Canonical Library-compatible parent-relative query target is preserved.' );
$epub['target']['href'] = 'normalize-me.xhtml'; check( is_wp_error( IARF_LMS_Resource_Reading_Start_Service::decode( array( $epub ) ) ), 'Stored targets needing canonicalization must not be silently repaired.' );
check( 2 === Free_Library_Version_TOC_Service::$calls, 'Stored EPUB targets delegate canonical syntax to Library.' );

fwrite( STDOUT, 'Passed ' . $checks . " reading-start contract checks (standalone doubles; no native database or browser claims).\n" );
