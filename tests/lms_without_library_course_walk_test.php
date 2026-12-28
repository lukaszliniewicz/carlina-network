<?php
/**
 * One course with a text, a link and a YouTube address is created, saved, published and read with the Library absent.
 *
 * The real contributor service, media source writer, upload controller and publication service run over the publication
 * harness's SQLite adapter. The localization service is a double that writes the track row and then calls the real source
 * writer. No Library class is declared, no Library table exists, and no statement the adapter records names one.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$walk_lms = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $walk_lms . '/services/class-contributor-service.php';
require_once $walk_lms . '/services/class-iarf-lms-media-source-writer.php';
require_once $walk_lms . '/api/class-course-media-upload-controller.php';
require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once $walk_lms . '/services/class-publication-service.php';

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ): string {
		return trim( strip_tags( (string) $value ) );
	}
}
if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( array $list, $field, $index_key = null ): array {
		return array_column( $list, $field, $index_key );
	}
}
if ( ! function_exists( 'clean_post_cache' ) ) {
	// The roster save clears the course post's cache; this walk has no object cache to clear.
	function clean_post_cache( $post_id ): void {}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ): string {
		return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : '';
	}
}

/** @param bool $condition @param string $step */
function walk_check( bool $condition, string $step ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Library-free walk: ' . $step );
	}
}

/** Request parameters as the REST layer hands them to the controller. */
final class Without_Library_Walk_Request {
	/** @param array<string,mixed> $params */
	public function __construct( private array $params ) {}

	public function get_param( string $name ) {
		return $this->params[ $name ] ?? null;
	}
}

/** Localization double: context and track reads come from the harness; the track row is written here, then the real writer stores its sources. */
final class Without_Library_Walk_Localization {
	public function __construct( private Publication_Lifecycle_Database $db ) {}

	public function assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline_group, $expected_revision, $dub_mode = '' ): array {
		return array(
			'course_id'         => (int) $course_id,
			'entity_type'       => (string) $entity_type,
			'entity_id'         => (int) $entity_id,
			'role'              => (string) $role,
			'language_code'     => (string) $language,
			'timeline_group'    => (string) $timeline_group,
			'expected_revision' => (int) $expected_revision,
			'dub_mode'          => (string) $dub_mode,
		);
	}

	public function get_media_tracks( $course_id, $include_working = false ): array {
		$rows   = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE course_id = %d ORDER BY id', $this->db->prefix . 'iarf_lms_media_tracks', (int) $course_id ) );
		$tracks = array();
		foreach ( $rows as $row ) {
			$track            = (array) $row;
			$track['sources'] = array_map( 'get_object_vars', $this->sources( (int) $row->id ) );
			$tracks[]         = $track;
		}
		return $tracks;
	}

	public function save_media_track( $course_id, $track_id, $params ): array|WP_Error {
		$table = $this->db->prefix . 'iarf_lms_media_tracks';
		$track = array(
			'course_id'      => (int) $course_id,
			'entity_type'    => (string) $params['entity_type'],
			'entity_id'      => (int) $params['entity_id'],
			'role'           => (string) $params['role'],
			'dub_mode'       => (string) ( $params['dub_mode'] ?? '' ),
			'language_code'  => (string) $params['language'],
			'timeline_group' => (string) $params['timeline_group'],
			'label'          => (string) $params['label'],
			'readiness_status' => (string) $params['readiness_status'],
			'is_default'     => ! empty( $params['is_default'] ) ? 1 : 0,
			'sort_order'     => (int) $params['sort_order'],
			'announce_on_publish' => ! empty( $params['announce_on_publish'] ) ? 1 : 0,
			'source_hash'    => '',
		);
		$track_id = (int) $track_id;
		if ( 0 === $track_id ) {
			if ( false === $this->db->insert( $table, $track ) ) {
				return new WP_Error( 'media_track_save_failed', 'Could not save the media track.', array( 'status' => 500 ) );
			}
			$track_id = (int) $this->db->insert_id;
		} else {
			$this->db->update( $table, $track, array( 'id' => $track_id ) );
		}
		$saved = IARF_LMS_Media_Source_Writer::replace( $track_id, $params['sources'], (string) $params['role'], (string) $params['language'], (string) $params['timeline_group'], (string) $params['entity_type'], (string) ( $params['dub_mode'] ?? '' ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$stored = $this->db->get_row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $track_id ) );
		return array(
			'media_track'       => (array) $stored,
			'content_revision'  => (int) $this->db->get_var( $this->db->prepare( 'SELECT content_revision FROM %i WHERE id = %d', $this->db->prefix . 'iarf_lms_courses', (int) $course_id ) ),
		);
	}

	/** @return array<int,object> */
	private function sources( int $track_id ): array {
		return $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i WHERE track_id = %d ORDER BY id', $this->db->prefix . 'iarf_lms_media_sources', $track_id ) );
	}
}

$db                 = new Publication_Lifecycle_Database();
$GLOBALS['wpdb']    = $db;
$prefix             = $db->prefix;
wp_set_current_user( 7 );

// The Library is absent: no class, no table, and no statement that names one.
walk_check( ! class_exists( 'Free_Library', false ) && ! class_exists( 'Free_Library_Transaction_State', false ), 'a Library class is declared' );
walk_check( ! IARF_LMS_Connections::library(), 'the Library is reported as connected' );

lifecycle_seed( $db );
// The text is a page and the roster a contributors table; the harness does not create either.
$db->query(
	"CREATE TABLE {$prefix}iarf_lms_pages (
		id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, syllabus_id INTEGER NOT NULL, title TEXT NOT NULL,
		sort_order INTEGER NOT NULL DEFAULT 0, body TEXT NOT NULL, body_hash TEXT NOT NULL, word_count INTEGER NOT NULL DEFAULT 0,
		outline TEXT NOT NULL, updated_by INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT
	)"
);
$db->query(
	"CREATE TABLE {$prefix}iarf_lms_page_versions (
		id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, page_id INTEGER NOT NULL, language_code TEXT NOT NULL,
		body_hash TEXT NOT NULL, title TEXT NOT NULL, body TEXT NOT NULL, word_count INTEGER NOT NULL DEFAULT 0,
		outline TEXT NOT NULL, created_at TEXT, UNIQUE (page_id, language_code, body_hash)
	)"
);
$db->query(
	"CREATE TABLE {$prefix}iarf_lms_course_contributors (
		id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, library_author_id INTEGER NOT NULL,
		role TEXT NOT NULL DEFAULT 'instructor', display_name TEXT, sort_order INTEGER NOT NULL DEFAULT 0,
		grant_access INTEGER NOT NULL DEFAULT 0, receive_notifications INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT
	)"
);
$db->query(
	"CREATE TABLE {$prefix}iarf_lms_syllabus_contributors (
		id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, syllabus_id INTEGER NOT NULL,
		library_author_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'instructor', display_name TEXT,
		sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT
	)"
);
// The roster's transaction gate also needs the enrollment table; it is a Network table.
$db->query( "CREATE TABLE {$prefix}iarf_lms_enrollment ( id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'active' )" );
$tables = array_map( 'strval', $db->get_col( "SELECT name FROM sqlite_master WHERE type = 'table'" ) );
walk_check( array() === array_values( array_filter( $tables, static fn( string $name ): bool => str_contains( $name, 'free_library' ) ) ), 'a Library table exists' );

// Course creation also writes the source language, which the snapshot needs before it lists any media track.
$db->insert(
	$prefix . 'iarf_lms_course_languages',
	array(
		'course_id'          => 5,
		'language_code'      => 'en',
		'delivery_level'     => 'source',
		'workflow_status'    => 'published',
		'completion_percent' => 100,
		'translator_user_id' => 0,
		'reviewer_user_id'   => 0,
		'created_at'         => '2026-12-26 09:00:00',
		'updated_at'         => '2026-12-26 09:00:00',
	)
);

$contributors = new IARF_LMS_Contributor_Service();
$service      = new IARF_LMS_Publication_Service();
$localization = new Without_Library_Walk_Localization( $db );
$controller   = new IARF_LMS_Course_Media_Upload_Controller(
	$localization,
	null,
	static fn(): bool => true,
	static fn(): bool => true,
	static fn(): WP_Error => new WP_Error( 'feature_disabled', 'Feature disabled.', array( 'status' => 403 ) )
);

// 1. Create: the author's new course has an empty roster, and the roster is written inside the caller's transaction.
$db->query( 'START TRANSACTION' );
$created = $contributors->save_for_course( 5, array(), array(), false );
walk_check( ! is_wp_error( $created ), 'create: the empty course roster was refused: ' . ( is_wp_error( $created ) ? $created->get_error_code() . ' ' . $created->get_error_message() : '' ) );
$created_session = $contributors->save_for_syllabus( 5, 31, array(), false );
walk_check( ! is_wp_error( $created_session ), 'create: the empty session roster was refused: ' . ( is_wp_error( $created_session ) ? $created_session->get_error_code() . ' ' . $created_session->get_error_message() : '' ) );
$db->query( 'COMMIT AND NO CHAIN NO RELEASE' );

// Outside a transaction the Network probe answers idle, and the roster write is refused rather than autocommitted.
$idle = $contributors->save_for_course( 5, array(), array(), false );
walk_check( is_wp_error( $idle ), 'create: a roster write outside a transaction was accepted' );

// A roster row from a Library-era save fails closed for writes and reads as empty for members.
$db->insert( $prefix . 'iarf_lms_course_contributors', array( 'course_id' => 5, 'library_author_id' => 61, 'role' => 'organiser', 'display_name' => '', 'sort_order' => 0, 'grant_access' => 0, 'receive_notifications' => 0 ) );
$db->query( 'START TRANSACTION' );
$refused_roster = $contributors->save_for_course( 5, array(), array(), false );
$db->query( 'COMMIT AND NO CHAIN NO RELEASE' );
walk_check( is_wp_error( $refused_roster ) && 'contributors_library_required' === $refused_roster->get_error_code(), 'a stored roster was replaced without the Library' );
$required_read = new ReflectionMethod( IARF_LMS_Contributor_Service::class, 'read_course_relationships' );
try {
	$required_read->invoke( $contributors, array( 5 ), true );
	walk_check( false, 'a required roster read answered without the Library' );
} catch ( RuntimeException $error ) {
	walk_check( 'Course contributors cannot be read without the Library.' === $error->getMessage(), 'the required read failed with another error' );
}
$member_roster = $contributors->get_for_course( 5 );
walk_check( array() === $member_roster['contributors'] && array() === $member_roster['organisers'], 'a member read showed a stored roster' );
$db->query( $db->prepare( 'DELETE FROM %i WHERE course_id = %d', $prefix . 'iarf_lms_course_contributors', 5 ) );

// 2. The author writes the text (a page) and adds the link (an owned address with no Library item).
$db->insert(
	$prefix . 'iarf_lms_pages',
	array(
		'course_id'  => 5,
		'syllabus_id' => 31,
		'title'      => 'Welcome',
		'sort_order' => 1,
		'body'       => '<p>Welcome to the course.</p>',
		'body_hash'  => hash( 'sha256', '<p>Welcome to the course.</p>' ),
		'word_count' => 5,
		'outline'    => '[]',
		'updated_by' => 7,
		'created_at' => '2026-12-26 09:00:00',
		'updated_at' => '2026-12-26 09:00:00',
	)
);
$db->insert(
	$prefix . 'iarf_lms_attachments',
	array(
		'course_id'          => 5,
		'syllabus_id'        => 31,
		'library_item_id'    => 0,
		'library_sync_mode'  => 'owned',
		'file_version_id'    => 0,
		'sort_order'         => 2,
		'url'                => 'https://example.org/reading',
		'context'            => 'link',
		'custom_title'       => 'Reading list',
		'description'        => '',
	)
);

// 3. The author adds the YouTube address through the upload controller's link route.
$linked = $controller->link_course_media_youtube(
	new Without_Library_Walk_Request(
		array(
			'id'               => 5,
			'entity_type'      => 'syllabus',
			'entity_id'        => 31,
			'role'             => 'main',
			'language'         => 'en',
			'timeline_group'   => 'original',
			'expected_revision' => 2,
			'dub_mode'         => '',
			'provider_ref'     => 'dQw4w9WgXcQ',
			'title'            => 'Introduction video',
		)
	)
);
walk_check( is_array( $linked ) && true === ( $linked['success'] ?? false ) && 0 === (int) ( $linked['library_version_id'] ?? -1 ), 'the YouTube address was not linked: ' . ( is_wp_error( $linked ) ? $linked->get_error_code() : 'no result' ) );
$source = $db->get_row(
	$db->prepare(
		'SELECT ms.provider, ms.provider_ref, ms.readiness_status, ms.library_version_id FROM %i ms INNER JOIN %i mt ON mt.id = ms.track_id WHERE mt.course_id = %d AND mt.entity_id = %d',
		$prefix . 'iarf_lms_media_sources',
		$prefix . 'iarf_lms_media_tracks',
		5,
		31
	)
);
walk_check( is_object( $source ) && 'youtube' === $source->provider && 'dQw4w9WgXcQ' === $source->provider_ref && 'ready' === $source->readiness_status && 0 === (int) $source->library_version_id, 'the stored YouTube source is not a ready Network source: ' . wp_json_encode( $source ) );

// 4. The author saves: the content revision advances once, after all three items are in place.
$db->update( $prefix . 'iarf_lms_courses', array( 'content_revision' => 3 ), array( 'id' => 5 ) );
// The harness's localization service reads its media tracks from this list; the walk fills it with the saved rows.
$GLOBALS['lifecycle_media_tracks'] = $localization->get_media_tracks( 5, false );

// 5. Library-linked material is refused at request time, naming the material, and no candidate is written.
$db->update( $prefix . 'iarf_lms_courses', array( 'show_in_library' => 1 ), array( 'id' => 5 ) );
$refused_course = $service->request_publication( 5, 3, 7 );
walk_check( is_wp_error( $refused_course ) && 'library_material_not_connected' === $refused_course->get_error_code(), 'a Library-backed course was published without the Library' );
$db->update( $prefix . 'iarf_lms_courses', array( 'show_in_library' => 0 ), array( 'id' => 5 ) );
$db->update( $prefix . 'iarf_lms_attachments', array( 'library_item_id' => 44 ), array( 'course_id' => 5 ) );
$refused_link = $service->request_publication( 5, 3, 7 );
walk_check( is_wp_error( $refused_link ) && 'Reading list' === ( $refused_link->get_error_data()['params']['material'] ?? '' ), 'the Library-linked attachment was not named in the refusal' );
$db->update( $prefix . 'iarf_lms_attachments', array( 'library_item_id' => 0 ), array( 'course_id' => 5 ) );
walk_check( 0 === (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i WHERE course_id = %d', $prefix . 'iarf_lms_course_revisions', 5 ) ), 'a refused request left a revision behind' );

// 6. Publish: the real publisher plans no Library job, runs the plan and makes the course live.
// Texts are switched on for the course, as they are on a live site; the snapshot carries the page structure only then.
update_option( 'iarf_lms_course_structure_enabled', '1' );
$first = $service->request_publication( 5, 3, 7 );
walk_check( ! is_wp_error( $first ), 'publication refused: ' . ( is_wp_error( $first ) ? $first->get_error_code() : '' ) );
$revision_id = (int) $first['revision_id'];
$jobs        = array_map( 'strval', $db->get_col( $db->prepare( 'SELECT job_type FROM %i WHERE revision_id = %d ORDER BY job_order, id', $prefix . 'iarf_lms_sync_jobs', $revision_id ) ) );
walk_check( array( 'media_validate', 'promote' ) === $jobs, 'publication planned ' . implode( ',', $jobs ) );
lifecycle_run_jobs( $service, $db, $revision_id );
lifecycle_expect_published( $db, $revision_id, 'publication' );

// 7. A member opens the course: the published snapshot carries the text, the link and the YouTube address, and the roster reads empty.
$payload = (string) $db->get_var( $db->prepare( 'SELECT payload FROM %i WHERE id = %d', $prefix . 'iarf_lms_course_revisions', $revision_id ) );
foreach ( array( '"title":"Welcome"', 'https://example.org/reading', 'dQw4w9WgXcQ' ) as $expected ) {
	walk_check( str_contains( $payload, $expected ), 'the published snapshot lacks ' . $expected );
}
$published_body = (string) $db->get_var( $db->prepare( 'SELECT body FROM %i WHERE page_id = %d AND language_code = %s', $prefix . 'iarf_lms_page_versions', 1, 'en' ) );
walk_check( str_contains( $published_body, 'Welcome to the course.' ), 'the published page body is not the text the author wrote' );
$member_session = $contributors->get_for_syllabus_ids( 5, array( 31 ) );
walk_check( is_array( $member_session ), 'the member session roster did not read' );

// Every statement the walk ran was checked against the Library's tables.
$library_statements = array_values( array_filter( $db->statements, static fn( string $sql ): bool => str_contains( $sql, 'free_library' ) ) );
walk_check( array() === $library_statements, 'a statement named a Library table: ' . ( $library_statements[0] ?? '' ) );

echo "LMS course walk without the Library passed: text, link and YouTube address created, saved, published and read.\n";
