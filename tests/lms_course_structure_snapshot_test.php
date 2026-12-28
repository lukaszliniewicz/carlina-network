<?php
/**
 * Course texts in the publication snapshot, the Library payload, the review
 * token and the preview diff (P2, packet B2).
 */
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = [] ) { $this->code = (string) $code; $this->message = (string) $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 77; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function rest_url( $path = '' ) { return 'https://network.example/wp-json/' . ltrim( (string) $path, '/' ); }
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['sn_options'] ) ? $GLOBALS['sn_options'][ $name ] : $default; }

function sn_assert( $condition, $message ) {
	if ( ! $condition ) { fwrite( STDERR, "LMS course structure snapshot test failed: {$message}\n" ); exit( 1 ); }
}

class SN_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $queries = [];      // every statement that reached the database
	public $page_queries = []; // those that touched a page table
	public $versions = [];     // key page_id|lang|hash => row
	public $fail_insert = false;
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$i = 0;
		return preg_replace_callback( '/%[dsi]/', static function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, $query );
	}
	private function note( $sql ) {
		$this->queries[] = $sql;
		if ( false !== strpos( $sql, 'iarf_lms_pages' ) || false !== strpos( $sql, 'iarf_lms_page_versions' ) || false !== strpos( $sql, 'iarf_lms_page_translations' ) ) $this->page_queries[] = $sql;
	}
	public function get_var( $sql ) {
		$this->note( $sql );
		if ( 0 === strpos( $sql, 'SHOW TABLES LIKE' ) ) {
			preg_match( "/'(.*)'/", $sql, $m );
			return in_array( $m[1], $GLOBALS['sn_tables'], true ) ? $m[1] : null;
		}
		if ( 0 === strpos( $sql, 'SHOW COLUMNS FROM' ) ) {
			return ! empty( $GLOBALS['sn_state']['available_column'] ) && false !== strpos( $sql, "'available_at'" ) ? 'available_at' : null;
		}
		return null; // no last published snapshot
	}
	public function get_row( $sql, $mode = null ) { $this->note( $sql ); return $GLOBALS['sn_state']['course']; }
	public function get_col( $sql ) { $this->note( $sql ); return array_column( $GLOBALS['sn_state']['syllabus'], 'id' ); }
	public function get_results( $sql, $mode = null ) {
		$this->note( $sql );
		if ( false !== strpos( $sql, 'iarf_lms_section_translations' ) ) {
			if ( ! empty( $GLOBALS['sn_state']['headings_error'] ) ) { $this->last_error = 'boom'; return null; }
			$course = null;
			if ( preg_match( '/course_id = (\d+)/', $sql, $course_match ) ) $course = (int) $course_match[1];
			$owners = [];
			foreach ( (array) ( $GLOBALS['sn_state']['sections'] ?? [] ) as $section ) $owners[ (int) $section['id'] ] = $section;
			$rows = [];
			foreach ( (array) ( $GLOBALS['sn_state']['headings'] ?? [] ) as $row ) {
				if ( 'ready' !== ( $row['status'] ?? 'ready' ) ) continue;
				if ( null !== $course ) {
					$owner = $owners[ (int) $row['section_id'] ] ?? null;
					if ( null === $owner || (int) $owner['course_id'] !== $course ) continue;
				}
				$rows[] = $row;
			}
			usort( $rows, static fn( $l, $r ) => [ (int) $l['section_id'], (string) $l['language_code'] ] <=> [ (int) $r['section_id'], (string) $r['language_code'] ] );
			return $rows;
		}
		if ( false !== strpos( $sql, 'iarf_lms_sections' ) ) {
			$rows = [];
			foreach ( (array) ( $GLOBALS['sn_state']['sections'] ?? [] ) as $row ) $rows[] = $row;
			usort( $rows, static fn( $l, $r ) => (int) $l['id'] <=> (int) $r['id'] );
			return $rows;
		}
		if ( false !== strpos( $sql, 'iarf_lms_unit_settings' ) ) {
			$rows = [];
			foreach ( (array) ( $GLOBALS['sn_state']['settings'] ?? [] ) as $row ) {
				if ( false === strpos( $sql, 'available_at' ) ) unset( $row['available_at'] );
				$rows[] = $row;
			}
			usort( $rows, static fn( $l, $r ) => (int) $l['syllabus_id'] <=> (int) $r['syllabus_id'] );
			return $rows;
		}
		if ( false !== strpos( $sql, 'iarf_lms_pages' ) ) {
			if ( ! empty( $GLOBALS['sn_state']['pages_error'] ) ) { $this->last_error = 'boom'; return null; }
			$rows = [];
			foreach ( $GLOBALS['sn_state']['pages'] as $row ) {
				if ( false === strpos( $sql, ' body,' ) ) unset( $row['body'], $row['outline'] );
				$rows[] = $row;
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'iarf_lms_page_translations' ) ) {
			if ( ! empty( $GLOBALS['sn_state']['translations_error'] ) ) { $this->last_error = 'boom'; return null; }
			// Filter by the status the query itself names, as MySQL would, so a
			// builder that widened its SQL would publish the extra rows here.
			$allowed_statuses = null;
			if ( preg_match( "/status\\s*=\\s*'([^']+)'/", $sql, $status_match ) ) $allowed_statuses = [ $status_match[1] ];
			elseif ( preg_match( "/status\\s+IN\\s*\\(([^)]+)\\)/", $sql, $status_match ) ) { preg_match_all( "/'([^']+)'/", $status_match[1], $quoted ); $allowed_statuses = $quoted[1]; }
			$rows = [];
			foreach ( (array) ( $GLOBALS['sn_state']['translations'] ?? [] ) as $row ) {
				if ( null !== $allowed_statuses && ! in_array( $row['status'] ?? 'ready', $allowed_statuses, true ) ) continue;
				if ( false === strpos( $sql, ' body,' ) ) unset( $row['body'], $row['outline'] );
				$rows[] = $row;
			}
			usort( $rows, static fn( $l, $r ) => [ (int) $l['page_id'], (string) $l['language_code'] ] <=> [ (int) $r['page_id'], (string) $r['language_code'] ] );
			return $rows;
		}
		if ( false !== strpos( $sql, 'iarf_lms_attachments' ) ) return [];
		if ( false !== strpos( $sql, 'iarf_lms_syllabus' ) ) return $GLOBALS['sn_state']['syllabus'];
		throw new RuntimeException( 'Unexpected get_results: ' . $sql );
	}
	public function query( $sql ) {
		$this->note( $sql );
		if ( 0 !== strpos( $sql, 'INSERT INTO wp_iarf_lms_page_versions' ) || ! str_ends_with( $sql, ' ON DUPLICATE KEY UPDATE id = id' ) ) throw new RuntimeException( 'Unexpected write (INSERT IGNORE would swallow truncation and row errors): ' . $sql );
		if ( $this->fail_insert ) { $this->last_error = 'insert failed'; return false; }
		preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'|(?<=[ (,])(\d+)(?=[,)])/", substr( $sql, strpos( $sql, 'VALUES' ) ), $m );
		$values = array_map( static fn( $s, $n ) => '' !== $s ? stripslashes( $s ) : $n, $m[1], $m[2] );
		// course_id, page_id, language_code, body_hash, title, body, word_count, outline, created_at
		$key = $values[1] . '|' . $values[2] . '|' . $values[3];
		if ( isset( $this->versions[ $key ] ) ) return 0;
		$this->versions[ $key ] = [ 'course_id' => $values[0], 'language' => $values[2], 'body_hash' => $values[3], 'title' => $values[4], 'body' => $values[5], 'word_count' => $values[6], 'outline' => $values[7] ];
		return 1;
	}
	public function insert( ...$a ) { throw new RuntimeException( 'Unexpected insert' ); }
	public function update( ...$a ) { throw new RuntimeException( 'Unexpected update' ); }
	public function delete( ...$a ) { throw new RuntimeException( 'Unexpected delete' ); }
}

class IARF_LMS_Localization_Service {
	public static function normalize_language( $value ) {
		$parts = explode( '-', strtolower( str_replace( '_', '-', trim( (string) $value ) ) ) );
		foreach ( $parts as $index => $part ) if ( $index > 0 && 2 === strlen( $part ) ) $parts[ $index ] = strtoupper( $part );
		return implode( '-', $parts );
	}
	public function get_course_languages( $id, $working = false, $tracks = null ) { return [ [ 'language' => 'en', 'source' => true, 'status' => 'draft' ] ]; }
	public function get_source_entities( $id ) { return []; }
	public function get_localizations( $id, $filters = [], $working = false ) { return []; }
	public function get_media_tracks( $id, $working = false ) { return []; }
	public function add_learning_content_coverage( $id, $languages, $working, $loc = null, $syl = null, $tracks = null ) { return $languages; }
}
class IARF_LMS_Contributor_Service {
	public function get_for_course( $id ) { return []; }
	public function get_for_syllabus_ids( $id, $ids ) { return []; }
}
class IARF_LMS_Learning_Feature_Gate { public static function enabled( $feature, $course_id ) { return false; } }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

const SN_MARKER = 'BODY-MARKER-9f3c1a';
function sn_hash( $body ) { return hash( 'sha256', $body ); }
function sn_page( $id, $unit, $sort, $title, $body ) {
	return [ 'id' => $id, 'syllabus_id' => $unit, 'title' => $title, 'sort_order' => $sort, 'body' => $body, 'body_hash' => sn_hash( $body ),
		'word_count' => str_word_count( strip_tags( $body ) ), 'outline' => '[]' ];
}
function sn_translation( $page_id, $language, $title, $body, $status, $source_hash ) {
	return [ 'page_id' => $page_id, 'language_code' => $language, 'title' => $title, 'body' => $body,
		'body_hash' => sn_hash( $body ), 'word_count' => str_word_count( strip_tags( $body ) ), 'outline' => '[]',
		'status' => $status, 'source_body_hash' => $source_hash ];
}
function sn_setup( array $options, array $tables, array $pages, array $extra = [] ) {
	$GLOBALS['sn_options'] = $options;
	$GLOBALS['sn_tables'] = $tables;
	$GLOBALS['sn_state'] = $extra + [
		'course' => [ 'id' => 41, 'title' => 'Source course', 'source_language' => 'EN', 'status' => 'draft', 'content_revision' => 3 ],
		'syllabus' => [
			[ 'id' => 10, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 1, 'title' => 'One' ],
			[ 'id' => 20, 'course_id' => 41, 'parent_id' => 0, 'sort_order' => 2, 'title' => 'Two' ],
			[ 'id' => 11, 'course_id' => 41, 'parent_id' => 10, 'sort_order' => 1, 'title' => 'Slot' ],
		],
		'pages' => $pages,
	];
	IARF_LMS_Course_Structure_Schema::reset_cache();
	$GLOBALS['wpdb'] = new SN_DB();
	return $GLOBALS['wpdb'];
}
function sn_build( $read_only ) {
	$method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'build_snapshot' );
	$method->setAccessible( true );
	return $method->invoke( new IARF_LMS_Publication_Service(), 41, $read_only );
}
function sn_private( $name, ...$args ) {
	$method = new ReflectionMethod( IARF_LMS_Publication_Service::class, $name );
	$method->setAccessible( true );
	return $method->invoke( new IARF_LMS_Publication_Service(), ...$args );
}

$on = [ 'iarf_lms_course_structure_enabled' => '1' ];
$tables = [ 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions' ];
$pages = [
	sn_page( 7, 20, 1, 'Second unit text', '<p>' . SN_MARKER . ' two</p>' ),
	sn_page( 3, 10, 2, 'Later in unit one', '<p>' . SN_MARKER . ' b</p>' ),
	sn_page( 5, 10, 1, 'First in unit one', '<h2 id="h-x">X</h2><p>' . SN_MARKER . ' a</p>' ),
	sn_page( 9, 11, 1, 'On a time slot', '<p>detached by slot</p>' ),
	sn_page( 8, 99, 1, 'Orphan', '<p>detached orphan</p>' ),
	sn_page( 4, 10, 3, 'Empty', '' ),
];

// 1. Order, content, no body, no stray keys.
$db = sn_setup( $on, $tables, $pages );
$snapshot = sn_build( true );
sn_assert( ! is_wp_error( $snapshot ), 'preview build failed' );
sn_assert( 2 === $snapshot['schema'], 'schema changed' );
sn_assert( [ 5, 3, 4, 7 ] === array_column( $snapshot['structure']['pages'], 'id' ), 'pages not in unit order then text order, detached excluded: ' . json_encode( array_column( $snapshot['structure']['pages'], 'id' ) ) );
sn_assert( array_keys( $snapshot['structure']['pages'][0] ) === [ 'id', 'syllabus_id', 'title', 'sort_order', 'body_hash', 'word_count', 'translations' ], 'entry keys wrong' );
sn_assert( [] === $snapshot['structure']['pages'][0]['translations'], 'translations not empty' );
sn_assert( sn_hash( '' ) === $snapshot['structure']['pages'][2]['body_hash'], 'empty body hash wrong' );
sn_assert( array_keys( $snapshot['structure'] ) === [ 'pages' ], 'structure has other keys' );
sn_assert( [] === $snapshot['localizations'], 'texts entered localizations' );
$encoded = json_encode( $snapshot );
sn_assert( false === strpos( $encoded, SN_MARKER ) && false === strpos( $encoded, '<p>' ), 'a body is in the snapshot' );
sn_assert( [] === $db->versions, 'preview wrote versions' );
foreach ( $db->queries as $sql ) sn_assert( 0 !== strpos( $sql, 'INSERT' ), 'preview wrote' );
foreach ( $db->page_queries as $sql ) sn_assert( false === strpos( $sql, ' body,' ), 'preview read bodies' );

// 2. Request/backfill build: versions inserted once, idempotent, hash and language right.
$db = sn_setup( $on, $tables, $pages );
$first = sn_build( false );
sn_assert( ! is_wp_error( $first ), 'write build failed' );
sn_assert( 4 === count( $db->versions ), 'versions: one per published text' );
sn_assert( isset( $db->versions[ '5|en|' . sn_hash( $pages[2]['body'] ) ] ), 'version key (page, lowercase language, hash) missing' );
sn_assert( $pages[2]['body'] === $db->versions[ '5|en|' . sn_hash( $pages[2]['body'] ) ]['body'], 'version body differs' );
sn_assert( isset( $db->versions[ '4|en|' . sn_hash( '' ) ] ), 'empty body version missing' );
$again = sn_build( false );
sn_assert( 4 === count( $db->versions ) && $again['structure'] === $first['structure'], 'second build not idempotent' );
sn_assert( false === strpos( json_encode( $first ), SN_MARKER ), 'body in write-build snapshot' );

// 3. Failures.
$db = sn_setup( $on, $tables, $pages );
$db->fail_insert = true;
$failed = sn_build( false );
sn_assert( is_wp_error( $failed ) && 'publication_structure_read_failed' === $failed->get_error_code() && 503 === $failed->get_error_data()['status'], 'insert failure not reported' );
sn_setup( $on, $tables, $pages, [ 'pages_error' => true ] );
$failed = sn_build( true );
sn_assert( is_wp_error( $failed ) && 'publication_structure_read_failed' === $failed->get_error_code(), 'read failure not reported' );
$bad = $pages; $bad[0]['body'] = '<p>tampered</p>';
sn_setup( $on, $tables, $bad );
$failed = sn_build( false );
sn_assert( is_wp_error( $failed ) && 'publication_structure_read_failed' === $failed->get_error_code(), 'hash mismatch not refused' );

// 4. Tables missing, gate off: no key, no page-table query, payload identical to the no-texts build.
$db = sn_setup( $on, [], $pages );
$missing = sn_build( false );
sn_assert( ! array_key_exists( 'structure', $missing ), 'structure with tables missing' );
foreach ( $db->page_queries as $sql ) sn_assert( 0 === strpos( $sql, 'SHOW TABLES LIKE' ), 'page table queried with tables missing: ' . $sql );
$db = sn_setup( [], $tables, $pages );
$off = sn_build( false );
sn_assert( ! array_key_exists( 'structure', $off ) && [] === $db->page_queries && [] === $db->versions, 'gate off still touched page tables' );
sn_assert( json_encode( $off ) === json_encode( $missing ), 'payload differs between gate off and tables missing' );
$db = sn_setup( [ 'iarf_lms_course_structure_canary_course_ids' => [ 41 ] ], $tables, $pages );
sn_assert( array_key_exists( 'structure', sn_build( true ) ), 'canary course not admitted' );
sn_setup( [ 'iarf_lms_course_structure_canary_course_ids' => [ 42 ] ], $tables, $pages );
sn_assert( ! array_key_exists( 'structure', sn_build( true ) ), 'other canary admitted' );

// 5. Gate on, tables ready, no texts: an empty list, so removal of the last text is visible.
sn_setup( $on, $tables, [] );
sn_assert( [ 'pages' => [] ] === sn_build( true )['structure'], 'empty structure shape' );

// 6. Library payload never sees structure or a body.
sn_setup( $on, $tables, $pages );
$candidate = sn_build( false );
$candidate_json = json_encode( $candidate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$revision = (object) [ 'payload' => $candidate_json, 'checksum' => hash( 'sha256', $candidate_json ) ];
$library = sn_private( 'build_library_projection_payload', $revision );
sn_assert( is_array( $library ) && ! array_key_exists( 'structure', $library ), 'Library payload carries structure' );
sn_assert( false === strpos( json_encode( $library ), SN_MARKER ) && false === strpos( json_encode( $library ), 'body_hash' ), 'Library payload carries text data' );

// 7. Review token: the same content twice gives the same normalised review snapshot; a change changes it.
sn_setup( $on, $tables, $pages );
$one = json_encode( sn_private( 'normalize_review_snapshot', sn_build( true ) ) );
$two = json_encode( sn_private( 'normalize_review_snapshot', sn_build( true ) ) );
sn_assert( $one === $two, 'review snapshot not deterministic' );
$shuffled = array_reverse( $pages );
sn_setup( $on, $tables, $shuffled );
sn_assert( $one === json_encode( sn_private( 'normalize_review_snapshot', sn_build( true ) ) ), 'row order of the database changed the review snapshot' );
$edited = $pages; $edited[1] = sn_page( 3, 10, 2, 'Later in unit one', '<p>edited</p>' );
sn_setup( $on, $tables, $edited );
sn_assert( $one !== json_encode( sn_private( 'normalize_review_snapshot', sn_build( true ) ) ), 'a text edit did not change the review snapshot' );
$reordered = $pages; $reordered[1]['sort_order'] = 0;
sn_setup( $on, $tables, $reordered );
sn_assert( $one !== json_encode( sn_private( 'normalize_review_snapshot', sn_build( true ) ) ), 'a reorder did not change the review snapshot' );
$normalised = sn_private( 'normalize_review_snapshot', $candidate );
sn_assert( array_keys( $normalised['structure']['pages'] ) === [ 'id:3', 'id:4', 'id:5', 'id:7' ], 'normalised pages keyed by id' );

// 8. Preview diff: added, changed, removed, renamed, moved in changes.texts; structure stays out of the generic sections.
sn_setup( $on, $tables, $pages );
$published = sn_build( true );
$next = $published;
$next['structure']['pages'] = array_values( array_filter( $next['structure']['pages'], static fn( $p ) => 4 !== $p['id'] ) ); // removed
$next['structure']['pages'][0]['body_hash'] = sn_hash( 'new' ); $next['structure']['pages'][0]['word_count'] = 1;           // 5 changed
$next['structure']['pages'][1]['title'] = 'Retitled';                                                                      // 3 renamed
$next['structure']['pages'][2]['syllabus_id'] = 10; $next['structure']['pages'][2]['sort_order'] = 4;                     // 7 moved
$next['structure']['pages'][] = [ 'id' => 12, 'syllabus_id' => 20, 'title' => 'Fresh', 'sort_order' => 2, 'body_hash' => sn_hash( 'f' ), 'word_count' => 4, 'translations' => [] ]; // added
list( $changes, $unchanged ) = sn_private( 'diff_preview_snapshots', $published, $next, false );
$by_id = [];
foreach ( $changes['texts'] as $row ) $by_id[ $row['page_id'] ] = $row;
sn_assert( [ 3, 4, 5, 7, 12 ] === array_keys( $by_id ), 'texts changes: ' . json_encode( array_keys( $by_id ) ) );
sn_assert( 'renamed' === $by_id[3]['change'] && 'removed' === $by_id[4]['change'] && 'changed' === $by_id[5]['change'] && 'moved' === $by_id[7]['change'] && 'added' === $by_id[12]['change'], 'change kinds wrong: ' . json_encode( array_column( $by_id, 'change', 'page_id' ) ) );
sn_assert( 'Retitled' === $by_id[3]['title'] && 'Empty' === $by_id[4]['title'] && 1 === $by_id[5]['word_count'] && 4 === $by_id[12]['word_count'], 'title or word count wrong' );
sn_assert( null === $by_id[12]['before'] && null === $by_id[4]['after'] && is_array( $by_id[5]['after'] ), 'before/after summaries wrong' );
sn_assert( 0 === $unchanged['texts'], 'unchanged texts count' );
foreach ( [ 'media', 'text', 'localization_workflow', 'other' ] as $section ) {
	sn_assert( [] === $changes[ $section ], "structure leaked into {$section}" );
	foreach ( $changes[ $section ] as $row ) sn_assert( 0 !== strpos( $row['path'], 'structure.' ), 'structure path' );
}
list( $same, $same_unchanged ) = sn_private( 'diff_preview_snapshots', $published, $published, false );
sn_assert( [] === $same['texts'] && 4 === $same_unchanged['texts'], 'identical snapshots: all texts unchanged' );
sn_assert( [] === $same['other'], 'identical snapshots changed other' );
// First publication with texts, and gate switched off again.
list( $first_changes ) = sn_private( 'diff_preview_snapshots', [], $published, false );
sn_assert( 4 === count( $first_changes['texts'] ) && [ 'added' ] === array_values( array_unique( array_column( $first_changes['texts'], 'change' ) ) ), 'first publication: every text added' );
$without = $published; unset( $without['structure'] );
list( $gone ) = sn_private( 'diff_preview_snapshots', $published, $without, false );
sn_assert( 4 === count( $gone['texts'] ) && [ 'removed' ] === array_values( array_unique( array_column( $gone['texts'], 'change' ) ) ), 'gate off after publication: texts shown as removed' );
// Neither side has texts: the old shape, no texts key.
list( $plain_changes, $plain_unchanged ) = sn_private( 'diff_preview_snapshots', $without, $without, false );
sn_assert( ! array_key_exists( 'texts', $plain_changes ) && ! array_key_exists( 'texts', $plain_unchanged ), 'texts key without texts' );


// 9. Ready text translations: entries in language order, version rows under their
// language, drafts and texts in review left behind. A preview reads no bodies and writes nothing.
$tables_with_translations = array_merge( $tables, [ 'wp_iarf_lms_page_translations' ] );
$translations = [
	sn_translation( 5, 'pt-BR', 'First text, Portuguese', '<h2 id="h-x">X</h2><p>' . SN_MARKER . ' pt</p>', 'ready', sn_hash( $pages[2]['body'] ) ),
	sn_translation( 5, 'de', 'First text, German', '<p>' . SN_MARKER . ' de</p>', 'ready', sn_hash( $pages[2]['body'] ) ),
	sn_translation( 5, 'nl', 'First text, Dutch', '<p>' . SN_MARKER . ' nl</p>', 'draft', sn_hash( $pages[2]['body'] ) ),
	sn_translation( 5, 'fr', 'First text, French', '<p>' . SN_MARKER . ' fr</p>', 'in_review', sn_hash( $pages[2]['body'] ) ),
	sn_translation( 4, 'de', 'Never published', '<p>draft only</p>', 'ready', sn_hash( '' ) ),
	sn_translation( 9, 'de', 'On a detached text', '<p>detached</p>', 'ready', sn_hash( '<p>detached by slot</p>' ) ),
];
$db = sn_setup( $on, $tables_with_translations, $pages, [ 'translations' => $translations ] );
$snapshot = sn_build( true );
sn_assert( ! is_wp_error( $snapshot ), 'translation preview build failed' );
sn_assert( [ 'de', 'pt-BR' ] === array_column( $snapshot['structure']['pages'][0]['translations'], 'language' ), 'ready translations are not in language order: ' . json_encode( $snapshot['structure']['pages'][0]['translations'] ) );
sn_assert( [ 'language', 'title', 'body_hash', 'word_count' ] === array_keys( $snapshot['structure']['pages'][0]['translations'][0] ), 'translation entry keys wrong' );
sn_assert( [] === $snapshot['structure']['pages'][1]['translations'] && [ 'de' ] === array_column( $snapshot['structure']['pages'][2]['translations'], 'language' ), 'a draft translation or a text outside the snapshot was published' );
sn_assert( 'First text, German' === $snapshot['structure']['pages'][0]['translations'][0]['title'] && sn_hash( '<h2 id="h-x">X</h2><p>' . SN_MARKER . ' pt</p>' ) === $snapshot['structure']['pages'][0]['translations'][1]['body_hash'], 'translation titles or hashes wrong' );
sn_assert( [] === $db->versions, 'a translation preview wrote versions' );
foreach ( $db->page_queries as $sql ) sn_assert( false === strpos( $sql, ' body,' ), 'a translation preview read bodies: ' . $sql );

// 10. A request/backfill build writes one version row per ready translation under its language.
$db = sn_setup( $on, $tables_with_translations, $pages, [ 'translations' => $translations ] );
$built = sn_build( false );
sn_assert( ! is_wp_error( $built ), 'translation write build failed' );
sn_assert( isset( $db->versions[ '5|de|' . sn_hash( '<p>' . SN_MARKER . ' de</p>' ) ] ) && isset( $db->versions[ '5|pt-BR|' . sn_hash( '<h2 id="h-x">X</h2><p>' . SN_MARKER . ' pt</p>' ) ] ), 'a ready translation has no content-addressed version row' );
sn_assert( ! isset( $db->versions[ '5|nl|' . sn_hash( '<p>' . SN_MARKER . ' nl</p>' ) ] ), 'a draft translation was written as a version' );
sn_assert( ! isset( $db->versions[ '5|fr|' . sn_hash( '<p>' . SN_MARKER . ' fr</p>' ) ] ), 'a translation in review was written as a published version' );
sn_assert( isset( $db->versions[ '4|de|' . sn_hash( '<p>draft only</p>' ) ] ) && ! isset( $db->versions[ '9|de|' . sn_hash( '<p>detached</p>' ) ] ), 'a ready translation of a text outside the snapshot got a version' );
sn_assert( 4 + 3 === count( $db->versions ), 'versions: one per source text plus one per published translation: ' . count( $db->versions ) );
sn_assert( $built['structure'] === sn_build( false )['structure'], 'a second translation build is not idempotent' );

// 11. A missing translation table publishes nothing (version-1 site), and a bad row stops the build.
sn_setup( $on, $tables, $pages, [ 'translations' => $translations ] );
$no_table = sn_build( true );
sn_assert( [] === $no_table['structure']['pages'][0]['translations'], 'translations were published without their table' );
foreach ( $GLOBALS['wpdb']->page_queries as $sql ) { if ( false === strpos( $sql, 'iarf_lms_page_translations' ) ) continue; sn_assert( 0 === strpos( $sql, 'SHOW TABLES LIKE' ), 'the translation table was queried when missing: ' . $sql ); }
$tampered = $translations; $tampered[0]['body'] = '<p>tampered</p>';
sn_setup( $on, $tables_with_translations, $pages, [ 'translations' => $tampered ] );
$failed = sn_build( false );
sn_assert( is_wp_error( $failed ) && 'publication_structure_read_failed' === $failed->get_error_code(), 'a translation whose body does not match its hash was published' );
sn_setup( $on, $tables_with_translations, $pages, [ 'translations' => $translations, 'translations_error' => true ] );
$failed = sn_build( true );
sn_assert( is_wp_error( $failed ) && 'publication_structure_read_failed' === $failed->get_error_code(), 'a translation read failure was not reported' );

// 12. Sections and "no live meeting" in the snapshot: additive keys, resolved
// unit_ids, ready heading translations in language order, absent when empty.
$section_tables = array_merge( $tables, [ 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' ] );
$sections = [
	[ 'id' => 4, 'course_id' => 41, 'title' => 'Module 2', 'description' => 'Practice' ],
	[ 'id' => 3, 'course_id' => 41, 'title' => 'Module 1', 'description' => 'Foundations' ],
	[ 'id' => 5, 'course_id' => 41, 'title' => 'Empty heading', 'description' => '' ],
];
$settings = [
	[ 'syllabus_id' => 10, 'course_id' => 41, 'section_id' => 3, 'no_meeting' => 0 ],
	[ 'syllabus_id' => 20, 'course_id' => 41, 'section_id' => 4, 'no_meeting' => 1 ],
];
$headings = [
	[ 'section_id' => 3, 'language_code' => 'de', 'title' => 'Modul 1', 'description' => 'Grundlagen', 'status' => 'ready' ],
	[ 'section_id' => 3, 'language_code' => 'fr', 'title' => 'Module un', 'description' => '', 'status' => 'draft' ],
	[ 'section_id' => 3, 'language_code' => 'pt-BR', 'title' => 'Módulo 1', 'description' => '', 'status' => 'ready' ],
	[ 'section_id' => 4, 'language_code' => 'de', 'title' => 'Modul 2', 'description' => '', 'status' => 'ready' ],
];
$db = sn_setup( $on, $section_tables, $pages, [ 'sections' => $sections, 'settings' => $settings, 'headings' => $headings ] );
$snapshot = sn_build( true );
sn_assert( ! is_wp_error( $snapshot ), 'section preview build failed' );
sn_assert( [ 'pages', 'sections', 'no_meeting' ] === array_keys( $snapshot['structure'] ), 'structure keys with sections: ' . json_encode( array_keys( $snapshot['structure'] ) ) );
sn_assert( [ 3, 4 ] === array_column( $snapshot['structure']['sections'], 'id' ), 'sections are not in first-unit order: ' . json_encode( array_column( $snapshot['structure']['sections'], 'id' ) ) );
sn_assert( [ 'id', 'title', 'description', 'unit_ids', 'translations' ] === array_keys( $snapshot['structure']['sections'][0] ), 'section entry keys wrong' );
sn_assert( [ 10 ] === $snapshot['structure']['sections'][0]['unit_ids'] && [ 20 ] === $snapshot['structure']['sections'][1]['unit_ids'], 'resolved unit_ids wrong: ' . json_encode( array_column( $snapshot['structure']['sections'], 'unit_ids' ) ) );
sn_assert( [ 'de', 'pt-BR' ] === array_column( $snapshot['structure']['sections'][0]['translations'], 'language' ), 'ready heading translations are not in language order: ' . json_encode( $snapshot['structure']['sections'][0]['translations'] ) );
sn_assert( [ 'language', 'title', 'description' ] === array_keys( $snapshot['structure']['sections'][0]['translations'][0] ), 'heading translation keys wrong' );
sn_assert( [ 20 ] === $snapshot['structure']['no_meeting'], 'no_meeting wrong' );
sn_assert( 4 === count( $snapshot['structure']['pages'] ), 'pages list changed unexpectedly' );
sn_assert( [] === $db->versions, 'a section preview wrote versions' );
// The Free Library payload never sees the structure block.
$encoded = json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$revision = (object) [ 'payload' => $encoded, 'checksum' => hash( 'sha256', $encoded ) ];
$library  = sn_private( 'build_library_projection_payload', $revision );
sn_assert( is_array( $library ) && ! array_key_exists( 'structure', $library ) && false === strpos( json_encode( $library ), 'Modul' ), 'the Library payload carries sections' );

// A ready translation of a section outside the snapshot (no units) is not published.
$settings_no_units = [ $settings[0] ];
sn_setup( $on, $section_tables, $pages, [ 'sections' => [ $sections[2] ], 'settings' => $settings_no_units, 'headings' => [ $headings[0] ] ] );
$orphan = sn_build( true )['structure'];
sn_assert( [ 'pages' ] === array_keys( $orphan ), 'an empty section or a heading of a section without units entered the snapshot: ' . json_encode( array_keys( $orphan ) ) );
// no_meeting alone still adds its key.
sn_setup( $on, $section_tables, $pages, [ 'sections' => [], 'settings' => [ [ 'syllabus_id' => 20, 'course_id' => 41, 'section_id' => null, 'no_meeting' => 1 ] ], 'headings' => [] ] );
$marked = sn_build( true )['structure'];
sn_assert( [ 'pages', 'no_meeting' ] === array_keys( $marked ) && [ 20 ] === $marked['no_meeting'], 'a no_meeting-only snapshot shape differs' );
// Without the section tables nothing is added and nothing is queried.
sn_setup( $on, $tables, $pages, [ 'sections' => $sections, 'settings' => $settings, 'headings' => $headings ] );
sn_assert( [ 'pages' ] === array_keys( sn_build( true )['structure'] ), 'sections were published without their tables' );

// 13. The preview diff names section and no_meeting changes instead of hiding them.
sn_setup( $on, $section_tables, $pages, [ 'sections' => $sections, 'settings' => $settings, 'headings' => $headings ] );
$published = sn_build( true );
$next = $published;
$next['structure']['sections'] = [
	[ 'id' => 3, 'title' => 'Module One', 'description' => 'Foundations', 'unit_ids' => [ 10 ], 'translations' => $published['structure']['sections'][0]['translations'] ], // renamed
	[ 'id' => 4, 'title' => 'Module 2', 'description' => 'Practice', 'unit_ids' => [ 20 ], 'translations' => $published['structure']['sections'][1]['translations'] ],
	[ 'id' => 6, 'title' => 'Module 3', 'description' => '', 'unit_ids' => [], 'translations' => [] ], // added
];
$next['structure']['no_meeting'] = [ 10 ];
list( $section_changes, $section_unchanged ) = sn_private( 'diff_preview_snapshots', $published, $next, false );
$by_id = [];
foreach ( $section_changes['sections'] as $row ) $by_id[ $row['section_id'] ] = $row;
sn_assert( [ 3, 6 ] === array_keys( $by_id ), 'section changes: ' . json_encode( array_keys( $by_id ) ) );
sn_assert( 'renamed' === $by_id[3]['change'] && 'added' === $by_id[6]['change'], 'section change kinds wrong' );
sn_assert( [ 'syllabus_id' => 10, 'change' => 'added' ] === $section_changes['no_meeting'][0] && [ 'syllabus_id' => 20, 'change' => 'removed' ] === $section_changes['no_meeting'][1], 'no_meeting changes wrong: ' . json_encode( $section_changes['no_meeting'] ) );
sn_assert( 1 === $section_unchanged['sections'] && 'structure.sections.id:3' === $by_id[3]['path'] && null === $by_id[6]['before'] && [ 10 ] === $by_id[3]['before']['unit_ids'], 'section change details wrong' );
// regrouped, described and removed.
$next2 = $published;
$next2['structure']['sections'][0]['unit_ids'] = [ 10, 20 ];
$next2['structure']['sections'][1]['description'] = 'Practice and ritual';
list( $changes2 ) = sn_private( 'diff_preview_snapshots', $published, $next2, false );
sn_assert( 'regrouped' === $changes2['sections'][0]['change'] && 'described' === $changes2['sections'][1]['change'], 'regrouped/described kinds wrong: ' . json_encode( array_column( $changes2['sections'], 'change' ) ) );
$next3 = $published; array_shift( $next3['structure']['sections'] );
list( $changes3 ) = sn_private( 'diff_preview_snapshots', $published, $next3, false );
sn_assert( 'removed' === $changes3['sections'][0]['change'] && null === $changes3['sections'][0]['after'], 'a removed section is not reported' );
// A section change moves the review token and is named, so the review is never silent.
sn_assert( json_encode( sn_private( 'normalize_review_snapshot', $published ) ) !== json_encode( sn_private( 'normalize_review_snapshot', $next ) ), 'a section change did not change the review snapshot' );
foreach ( [ 'media', 'text', 'localization_workflow', 'other', 'texts' ] as $section ) {
	if ( ! isset( $section_changes[ $section ] ) ) continue;
	foreach ( $section_changes[ $section ] as $row ) sn_assert( 0 !== strpos( (string) ( $row['path'] ?? '' ), 'structure.' ), 'a section change leaked into ' . $section );
}
// Without sections the diff keeps its old shape.
sn_setup( $on, $tables, $pages );
$plain = sn_build( true );
list( $plain_changes ) = sn_private( 'diff_preview_snapshots', $plain, $plain, false );
sn_assert( ! array_key_exists( 'sections', $plain_changes ) && ! array_key_exists( 'no_meeting', $plain_changes ), 'the diff invented sections' );

// 14. The heading snapshot query is scoped by course through the sections table,
// and a heading translation change is named instead of being silent.
$db = sn_setup( $on, $section_tables, $pages, [ 'sections' => $sections, 'settings' => $settings, 'headings' => $headings ] );
$scoped = sn_build( true );
$heading_sql = array_values( array_filter( $db->queries, static fn( $sql ) => false !== strpos( $sql, 'iarf_lms_section_translations' ) && false === strpos( $sql, 'SHOW TABLES' ) ) );
sn_assert( 1 === count( $heading_sql ), 'the heading translations are read more than once: ' . count( $heading_sql ) );
sn_assert( false !== strpos( $heading_sql[0], 'INNER JOIN' ) && false !== strpos( $heading_sql[0], 'iarf_lms_sections' ) && 1 === preg_match( '/course_id = 41/', $heading_sql[0] ), 'the heading snapshot query is not scoped to the course: ' . $heading_sql[0] );
sn_assert( $scoped['structure'] === sn_build( true )['structure'], 'the scoped heading query changed the snapshot' );

sn_setup( $on, $section_tables, $pages, [ 'sections' => $sections, 'settings' => $settings, 'headings' => $headings ] );
$with_headings = sn_build( true );
$added_heading = $with_headings;
$added_heading['structure']['sections'][0]['translations'][] = [ 'language' => 'es', 'title' => 'Módulo 1', 'description' => '' ];
list( $heading_changes ) = sn_private( 'diff_preview_snapshots', $with_headings, $added_heading, false );
sn_assert( 1 === count( $heading_changes['sections'] ) && 'translated' === $heading_changes['sections'][0]['change'], 'a new ready heading translation is not named: ' . json_encode( array_column( $heading_changes['sections'], 'change' ) ) );
sn_assert( [ 'es' ] === $heading_changes['sections'][0]['after']['languages'] && [ 'es' ] === $heading_changes['sections'][0]['before']['languages'], 'the translated change does not name the language that changed: ' . json_encode( $heading_changes['sections'][0] ) );
$edited_heading = $with_headings;
$edited_heading['structure']['sections'][0]['translations'][0]['title'] = 'Modul Eins';
list( $edited_changes ) = sn_private( 'diff_preview_snapshots', $with_headings, $edited_heading, false );
sn_assert( 1 === count( $edited_changes['sections'] ) && 'translated' === $edited_changes['sections'][0]['change'] && [ 'de' ] === $edited_changes['sections'][0]['after']['languages'], 'an edited heading translation is not named with its language' );
sn_assert( json_encode( sn_private( 'normalize_review_snapshot', $with_headings ) ) !== json_encode( sn_private( 'normalize_review_snapshot', $edited_heading ) ), 'a heading translation change did not move the review snapshot' );
// A section change still wins over its translations.
$both = $added_heading;
$both['structure']['sections'][0]['title'] = 'Module One';
list( $both_changes ) = sn_private( 'diff_preview_snapshots', $with_headings, $both, false );
sn_assert( 'renamed' === $both_changes['sections'][0]['change'], 'a renamed section with new headings lost its kind' );

// 15. Release dates (P10): dated units only, in unit order, absent without the
// column, and named by the preview diff.
$dated_settings = [
	[ 'syllabus_id' => 10, 'course_id' => 41, 'section_id' => 3, 'no_meeting' => 0, 'available_at' => null ],
	[ 'syllabus_id' => 20, 'course_id' => 41, 'section_id' => 4, 'no_meeting' => 1, 'available_at' => '2027-01-05 09:00:00' ],
];
sn_setup( $on, $section_tables, $pages, [ 'sections' => $sections, 'settings' => $dated_settings, 'headings' => $headings, 'available_column' => true ] );
$dated_snapshot = sn_build( true );
sn_assert( ! is_wp_error( $dated_snapshot ), 'dated preview build failed' );
sn_assert( [ 'pages', 'sections', 'no_meeting', 'available_at' ] === array_keys( $dated_snapshot['structure'] ), 'structure keys with dates: ' . json_encode( array_keys( $dated_snapshot['structure'] ) ) );
sn_assert( [ [ 'syllabus_id' => 20, 'at' => '2027-01-05T09:00:00Z' ] ] === $dated_snapshot['structure']['available_at'], 'snapshot release dates wrong: ' . json_encode( $dated_snapshot['structure']['available_at'] ) );
sn_setup( $on, $section_tables, $pages, [ 'sections' => $sections, 'settings' => $dated_settings, 'headings' => $headings ] );
sn_assert( ! array_key_exists( 'available_at', sn_build( true )['structure'] ), 'release dates were published without their column' );
$changed_dates = $dated_snapshot;
$changed_dates['structure']['available_at'] = [ [ 'syllabus_id' => 20, 'at' => '2027-01-06T09:00:00Z' ], [ 'syllabus_id' => 10, 'at' => '2027-01-01T09:00:00Z' ] ];
list( $date_changes ) = sn_private( 'diff_preview_snapshots', $dated_snapshot, $changed_dates, false );
$date_by_unit = [];
foreach ( $date_changes['available_at'] ?? [] as $row ) $date_by_unit[ $row['syllabus_id'] ] = $row;
sn_assert( 'added' === ( $date_by_unit[10]['change'] ?? '' ) && 'changed' === ( $date_by_unit[20]['change'] ?? '' ) && '2027-01-05T09:00:00Z' === $date_by_unit[20]['before']['at'], 'release date changes are not named: ' . json_encode( $date_changes['available_at'] ?? null ) );
sn_assert( json_encode( sn_private( 'normalize_review_snapshot', $dated_snapshot ) ) !== json_encode( sn_private( 'normalize_review_snapshot', $changed_dates ) ), 'a release date change did not move the review snapshot' );
// Dates alone (no sections, no marks) still publish their key.
sn_setup( $on, $section_tables, $pages, [ 'sections' => [], 'settings' => [ [ 'syllabus_id' => 20, 'course_id' => 41, 'section_id' => null, 'no_meeting' => 0, 'available_at' => '2027-01-05 09:00:00' ] ], 'headings' => [], 'available_column' => true ] );
$dates_only = sn_build( true )['structure'];
sn_assert( [ 'pages', 'available_at' ] === array_keys( $dates_only ), 'a dates-only snapshot shape differs: ' . json_encode( array_keys( $dates_only ) ) );

echo "LMS course structure snapshot test passed.\n";
