<?php
/**
 * Publication lifecycle harness: the real publisher over a wpdb-shaped adapter on SQLite.
 *
 * The tables carry the columns that lms-db-installer.php defines for the
 * publication flows. The adapter rewrites only the MySQL spellings SQLite
 * lacks (row locks, UTC_TIMESTAMP, transaction control) and answers the
 * session probes the way MySQL does, so transaction_state() can tell an open
 * transaction from an idle connection.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'OBJECT_K' ) ) {
	define( 'OBJECT_K', 'OBJECT_K' );
}
if ( ! defined( 'LIFECYCLE_NOW' ) ) {
	// Earlier than any real run: the publisher compares queued due times with the real clock.
	define( 'LIFECYCLE_NOW', '2026-01-01 00:00:00' );
}

final class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function current_time( $type = 'mysql', $gmt = false ) {
	return 'timestamp' === $type ? strtotime( LIFECYCLE_NOW . ' UTC' ) : LIFECYCLE_NOW;
}

function get_current_user_id(): int {
	return (int) ( $GLOBALS['lifecycle_actor'] ?? 0 );
}

function wp_set_current_user( int $user_id ): void {
	$GLOBALS['lifecycle_actor'] = $user_id;
}

function wp_json_encode( $value, int $flags = 0 ) {
	return json_encode( $value, $flags );
}

function sanitize_key( $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ?? '' );
}

function __( string $text, string $domain = '' ): string {
	// Translations for the locale in force; a test that answers by locale sets both.
	return $GLOBALS['lifecycle_translations'][ $GLOBALS['lifecycle_locale'] ?? '' ][ $text ] ?? $text;
}

function get_option( string $name, $default = false ) {
	return $GLOBALS['lifecycle_options'][ $name ] ?? $default;
}

function absint( $value ): int {
	return abs( (int) $value );
}

function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_url( $url ): string {
	return (string) $url;
}

function _n( string $single, string $plural, int $number, string $domain = '' ): string {
	return 1 === $number ? $single : $plural;
}

function current_user_can( string $capability ): bool {
	return false;
}

function update_option( string $name, $value, $autoload = null ): bool {
	$GLOBALS['lifecycle_options'][ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	unset( $GLOBALS['lifecycle_options'][ $name ] );
	return true;
}

function as_schedule_recurring_action( ...$arguments ): int {
	return 1;
}

function wp_schedule_event( ...$arguments ): bool {
	return true;
}

function rest_url( string $path = '' ): string {
	return '/' . ltrim( $path, '/' );
}

function add_action( ...$arguments ): void {
	$GLOBALS['lifecycle_hooks'][ (string) $arguments[0] ][] = $arguments[1] ?? null;
}

function do_action( ...$arguments ): void {
	$GLOBALS['lifecycle_actions'][] = $arguments;
}

function apply_filters( string $hook, $value, ...$arguments ) {
	return $value;
}

function as_has_scheduled_action( ...$arguments ): bool {
	return false;
}

function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique = false ): int {
	$GLOBALS['lifecycle_scheduled'][] = array( $hook, $args );
	return 1;
}

function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
	$GLOBALS['lifecycle_unscheduled'][] = array( $hook, $args );
}

function wp_next_scheduled( string $hook, array $args = array() ) {
	return false;
}

function wp_schedule_single_event( int $timestamp, string $hook, array $args = array() ): bool {
	$GLOBALS['lifecycle_scheduled'][] = array( $hook, $args );
	return true;
}

function wp_clear_scheduled_hook( string $hook, array $args = array() ): void {}

function home_url( string $path = '' ): string {
	return 'https://www.example.org' . $path;
}

function get_userdata( $user_id ) {
	return (object) array( 'ID' => (int) $user_id, 'user_email' => 'manager' . (int) $user_id . '@example.test' );
}

function iarf_notification_channel_is_enabled( ...$arguments ): bool {
	return true;
}

/** Runs the delivery once per source, recipient and channel, as the notification kernel does. */
function iarf_notification_deliver_once( $source, $source_id, $user_id, $channel, callable $delivery ): bool {
	$key = $source . ':' . (int) $source_id . ':' . (int) $user_id . ':' . $channel;
	if ( isset( $GLOBALS['lifecycle_delivered'][ $key ] ) ) return true;
	$GLOBALS['lifecycle_delivered'][ $key ] = true;
	return (bool) $delivery();
}

function iarf_send_notification_email( array $args ): bool {
	$GLOBALS['lifecycle_mail'][] = $args;
	return true;
}

final class IARF_LMS_Localization_Service {
	public static function normalize_language( $value ): string {
		return strtolower( trim( (string) $value ) );
	}

	public function get_course_languages( $course_id, $working = false, ?array $prefetched_media_tracks = null ) {
		return array();
	}

	public function get_source_entities( $course_id ) {
		return array();
	}

	public function get_localizations( $course_id, $filters = array(), $working = false ) {
		return array();
	}

	public function get_media_tracks( $course_id, $working = false ) {
		return $GLOBALS['lifecycle_media_tracks'] ?? array();
	}

	public function add_learning_content_coverage( $course_id, $languages, $working, $localizations = null, $syllabus = null, $tracks = null ) {
		return $languages;
	}

	public function assert_expected_revision( $course_id, $expected_revision, $lock = false ) {
		$course = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT content_revision FROM %i WHERE id = %d', $GLOBALS['wpdb']->prefix . 'iarf_lms_courses', (int) $course_id ) );
		if ( ! $course || (int) $course->content_revision !== (int) $expected_revision ) {
			return new WP_Error( 'course_revision_conflict', 'The course changed.', array( 'status' => 409 ) );
		}
		return true;
	}
}

final class IARF_LMS_Access_Policy {
	public static function can_manage( $course, $actor ): bool {
		return (int) $actor > 0 && in_array( (int) $actor, array( (int) $course->manager_user_id, (int) $course->instructor_id ), true );
	}
}

// A test that loads the real contributor service first keeps it; every other lifecycle test gets this stand-in.
if ( ! class_exists( 'IARF_LMS_Contributor_Service', false ) ) {
	final class IARF_LMS_Contributor_Service {
		public function get_for_course( $course_id ) {
			return array();
		}

		public function get_for_syllabus_ids( $course_id, $ids ) {
			return array();
		}
	}
}

final class IARF_LMS_Learning_Feature_Gate {
	public static function enabled( $feature, $course_id ): bool {
		return false;
	}
}

final class IARF_LMS_Learning_Profile_Service {
	public function snapshot( $course_id, $read_only, &$would_create_learning_profile ) {
		$would_create_learning_profile = false;
		return null;
	}

	public function validate_for_publication( $course_id, $profile ) {
		return array();
	}
}

final class IARF_LMS_Assessment_Service {
	public function publication_snapshot( $course_id, $user_id, $read_only, &$pending_revisions ) {
		$pending_revisions = array();
		return array();
	}
}

final class IARF_LMS_Metrics_Service {
	public static function elapsed_ms( $time ): int {
		return 0;
	}

	public static function record( ...$arguments ): void {}
}

/** Records the course-service calls the publisher makes; the lifecycle tests have no Zoom, calendar or Library integrations. */
final class IARF_Course_Service {
	public function reconcile_publication_integrations( ...$arguments ) {
		return array( 'syllabus' => array(), 'zoom' => array() );
	}

	public function apply_publication_integration_state( ...$arguments ) {
		return true;
	}

	public function mark_publication_integration_journal_compensating( ...$arguments ) {
		return true;
	}

	public function publication_integration_state_from_journal( ...$arguments ) {
		return array( 'syllabus' => array(), 'zoom' => array() );
	}

	public function compensate_publication_integrations( ...$arguments ) {
		// Record the promote job's status when its effects are undone: the worker must still hold the job.
		$db = $GLOBALS['wpdb'];
		$GLOBALS['lifecycle_compensation'][] = (string) $db->get_var( $db->prepare( 'SELECT job_status FROM %i WHERE job_type = %s ORDER BY id DESC LIMIT 1', $db->prefix . 'iarf_lms_sync_jobs', 'promote' ) );
		$GLOBALS['lifecycle_undo_users'][] = get_current_user_id();
		if ( ! empty( $GLOBALS['lifecycle_undo_error'] ) ) return $GLOBALS['lifecycle_undo_error'];
		return true;
	}

	public function reset_publication_integration_journal( ...$arguments ) {
		return true;
	}

	public function validate_publication_integrations( $course_id, $snapshot = null, $zoom_policy = null ) {
		return true;
	}

	public function sync_publication_activity( $course_id, $snapshot = null ) {
		$GLOBALS['lifecycle_activity'][] = array( 'sync', (int) $course_id, null !== $snapshot );
		return true;
	}

	public function resync_publication_activity( $course_id, $snapshot = null ) {
		$GLOBALS['lifecycle_activity'][] = array( 'resync', (int) $course_id, null !== $snapshot );
		return true;
	}
}

/** Fail the current lifecycle test with the step that broke. */
function lifecycle_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Publication lifecycle: ' . $message );
	}
}

/** Seed the course the lifecycle tests publish: a draft at content revision 2 with one dated session. */
function lifecycle_seed( Publication_Lifecycle_Database $db ): void {
	$db->query( $db->prepare(
		'INSERT INTO %i (id, slug, title, instructor_id, manager_user_id, status, content_revision, published_revision_id, publication_state, sync_state, library_sync_mode, library_item_id, show_in_library, source_language, timezone)
		 VALUES (5, %s, %s, 7, 7, %s, 2, 0, %s, %s, %s, 0, 0, %s, %s)',
		$db->prefix . 'iarf_lms_courses',
		'lifecycle-course',
		'Lifecycle course',
		'draft',
		'draft',
		'idle',
		'owned',
		'en',
		'UTC'
	) );
	$db->query( $db->prepare(
		'INSERT INTO %i (id, course_id, parent_id, title, sort_order, zoom_mode, recording_plan, start_date, publish_to_calendar)
		 VALUES (31, 5, 0, %s, 1, %s, %s, %s, 0)',
		$db->prefix . 'iarf_lms_syllabus',
		'Session one',
		'none',
		'unspecified',
		'2027-01-10 10:00:00'
	) );
}

function lifecycle_course( Publication_Lifecycle_Database $db ): stdClass {
	$course = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', $db->prefix . 'iarf_lms_courses', 5 ) );
	lifecycle_check( is_object( $course ), 'the course row is missing' );
	return $course;
}

function lifecycle_revision( Publication_Lifecycle_Database $db, int $revision_id ): ?stdClass {
	return $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE id = %d', $db->prefix . 'iarf_lms_course_revisions', $revision_id ) );
}

/** The editor's save: the syllabus text changes and the content revision advances. Returns the new revision. */
function lifecycle_edit_draft( Publication_Lifecycle_Database $db, string $title ): int {
	$next = (int) lifecycle_course( $db )->content_revision + 1;
	$db->update( $db->prefix . 'iarf_lms_syllabus', array( 'title' => $title ), array( 'id' => 31 ) );
	$db->update( $db->prefix . 'iarf_lms_courses', array( 'content_revision' => $next ), array( 'id' => 5 ) );
	return $next;
}

/** Run the revision's unfinished jobs in order, through the same entry point the scheduler uses. */
function lifecycle_run_jobs( IARF_LMS_Publication_Service $service, Publication_Lifecycle_Database $db, int $revision_id ): void {
	for ( $guard = 0; $guard < 20; $guard++ ) {
		$pending = $db->get_results( $db->prepare(
			'SELECT id FROM %i WHERE revision_id = %d AND job_status <> %s ORDER BY job_order, id',
			$db->prefix . 'iarf_lms_sync_jobs',
			$revision_id,
			'succeeded'
		) );
		if ( ! $pending ) {
			return;
		}
		$job_id = (int) $pending[0]->id;
		$result = $service->process_job( $job_id );
		lifecycle_check( ! is_wp_error( $result ), 'job ' . $job_id . ' failed with ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
	}
	throw new RuntimeException( 'Publication lifecycle: jobs for revision ' . $revision_id . ' did not finish.' );
}

/** The course is live on this revision: status, pointer and revision state agree. */
function lifecycle_expect_published( Publication_Lifecycle_Database $db, int $revision_id, string $step ): void {
	$course = lifecycle_course( $db );
	lifecycle_check( 'published' === $course->status, $step . ': the course is not published' );
	lifecycle_check( $revision_id === (int) $course->published_revision_id, $step . ': the pointer is ' . $course->published_revision_id . ', not ' . $revision_id );
	$revision = lifecycle_revision( $db, $revision_id );
	lifecycle_check( is_object( $revision ) && 'published' === $revision->revision_state, $step . ': the revision is not published' );
}

/**
 * The announcement-card calls the publisher made, in order: 'announce' creates the card when it is missing,
 * 'update' changes an existing card only, and 'refresh' brings the card in line after a withdrawal.
 */
function lifecycle_activity(): array {
	return array_map(
		static function ( array $call ): string {
			[ $method, , $with_snapshot ] = $call;
			if ( ! $with_snapshot ) {
				return 'refresh';
			}
			return 'resync' === $method ? 'announce' : 'update';
		},
		$GLOBALS['lifecycle_activity'] ?? array()
	);
}

/** The publisher type-hints the WordPress connection class; the adapter stands in for it. */
class wpdb {}

/**
 * A wpdb-shaped adapter over one in-memory SQLite database.
 */
class Publication_Lifecycle_Database extends wpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public $last_result = null;
	public int $insert_id = 0;
	public int $num_rows = 0;
	public int $rows_affected = 0;
	public array $statements = array();
	private PDO $pdo;
	private bool $suppressed = false;
	private bool $explicit = false;
	private array $savepoints = array();
	private int $error_code = 0;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->sqliteCreateFunction( 'UTC_TIMESTAMP', static fn() => LIFECYCLE_NOW, 0 );
		foreach ( self::schema( $this->prefix ) as $sql ) {
			$this->pdo->exec( $sql );
		}
	}

	/** @return string[] */
	private static function schema( string $p ): array {
		return array(
			"CREATE TABLE {$p}iarf_lms_courses (
				id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT, title TEXT NOT NULL DEFAULT '', description TEXT,
				type TEXT NOT NULL DEFAULT 'self-paced', status TEXT NOT NULL DEFAULT 'draft',
				recording_plan TEXT NOT NULL DEFAULT 'unspecified', cover_mode TEXT NOT NULL DEFAULT 'fixed',
				header_layout TEXT NOT NULL DEFAULT 'immersive', header_image_fit TEXT NOT NULL DEFAULT 'contain',
				instructor_id INTEGER NOT NULL, manager_user_id INTEGER NOT NULL DEFAULT 0, bp_group_id INTEGER DEFAULT 0,
				requires_enrollment INTEGER DEFAULT 0, access_mode TEXT NOT NULL DEFAULT 'members', image_url TEXT,
				image_attachment_id INTEGER DEFAULT 0, image_thumbnail_path TEXT,
				image_position_x TEXT NOT NULL DEFAULT '50.00', image_position_y TEXT NOT NULL DEFAULT '50.00',
				catalogue_image_url TEXT, catalogue_image_attachment_id INTEGER DEFAULT 0, catalogue_image_thumbnail_path TEXT,
				catalogue_image_position_x TEXT NOT NULL DEFAULT '50.00', catalogue_image_position_y TEXT NOT NULL DEFAULT '50.00',
				instructor_name_override TEXT, instructor_bio_override TEXT, instructor_image_override TEXT,
				instructor_image_attachment_id INTEGER DEFAULT 0, instructor_photo_path TEXT, timezone TEXT DEFAULT 'UTC',
				library_item_id INTEGER DEFAULT 0, library_sync_mode TEXT DEFAULT 'owned', library_sync_error TEXT,
				show_in_library INTEGER DEFAULT 0, public_preview INTEGER DEFAULT 0, content_locking INTEGER DEFAULT 0,
				units_open TEXT NOT NULL DEFAULT 'all', enable_reminders INTEGER DEFAULT 0,
				hour_before_reminder INTEGER DEFAULT 0, is_completed INTEGER DEFAULT 0, max_enrollment INTEGER DEFAULT 0,
				notify_participants INTEGER DEFAULT 1, source_language TEXT NOT NULL DEFAULT 'en',
				content_revision INTEGER NOT NULL DEFAULT 1, published_revision_id INTEGER NOT NULL DEFAULT 0,
				publication_state TEXT NOT NULL DEFAULT 'draft', sync_state TEXT NOT NULL DEFAULT 'idle',
				created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
			)",
			"CREATE TABLE {$p}iarf_lms_syllabus (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, parent_id INTEGER DEFAULT 0, slug TEXT,
				library_item_id INTEGER DEFAULT 0, title TEXT NOT NULL DEFAULT '', image_attachment_id INTEGER NOT NULL DEFAULT 0,
				image_position_x TEXT NOT NULL DEFAULT '50.00', image_position_y TEXT NOT NULL DEFAULT '50.00', image_fit TEXT,
				header_layout TEXT, sort_order INTEGER DEFAULT 0, calendar_event_id INTEGER DEFAULT 0,
				library_sync_mode TEXT DEFAULT 'owned', file_version_id INTEGER DEFAULT 0, subtitle_version_id INTEGER DEFAULT 0,
				gdrive_file_id TEXT, subtitle_gdrive_id TEXT, subtitle_language TEXT, is_encrypted INTEGER DEFAULT 0,
				original_filename TEXT, youtube_id TEXT, zoom_mode TEXT NOT NULL DEFAULT 'none', zoom_meeting_id TEXT,
				zoom_join_url TEXT, zoom_passcode TEXT, recording_url TEXT, recording_plan TEXT NOT NULL DEFAULT 'unspecified',
				description TEXT, duration_minutes INTEGER DEFAULT 0, publish_to_calendar INTEGER DEFAULT 0,
				reminder_sent INTEGER DEFAULT 0, start_date TEXT
			)",
			"CREATE TABLE {$p}iarf_lms_attachments (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, syllabus_id INTEGER NOT NULL,
				library_item_id INTEGER NOT NULL DEFAULT 0, library_sync_mode TEXT DEFAULT 'owned', file_version_id INTEGER DEFAULT 0,
				sort_order INTEGER DEFAULT 0, gdrive_file_id TEXT, is_encrypted INTEGER DEFAULT 0, original_filename TEXT,
				url TEXT, context TEXT, custom_title TEXT, description TEXT, document_options TEXT, reading_starts TEXT
			)",
			"CREATE TABLE {$p}iarf_lms_course_languages (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, language_code TEXT NOT NULL,
				delivery_level TEXT NOT NULL, workflow_status TEXT NOT NULL, completion_percent INTEGER NOT NULL DEFAULT 0,
				translator_user_id INTEGER NOT NULL DEFAULT 0, reviewer_user_id INTEGER NOT NULL DEFAULT 0,
				created_at TEXT, updated_at TEXT
			)",
			"CREATE TABLE {$p}iarf_lms_localizations (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, entity_type TEXT NOT NULL,
				entity_id INTEGER NOT NULL, language_code TEXT NOT NULL, title TEXT, description TEXT,
				workflow_status TEXT NOT NULL, source_hash TEXT NOT NULL, is_stale INTEGER NOT NULL DEFAULT 0,
				provenance TEXT NOT NULL, reviewed_via TEXT, revision INTEGER NOT NULL DEFAULT 1,
				translator_user_id INTEGER NOT NULL DEFAULT 0, reviewer_user_id INTEGER NOT NULL DEFAULT 0,
				review_notes TEXT, reviewed_at TEXT, published_at TEXT, created_at TEXT, updated_at TEXT
			)",
			"CREATE TABLE {$p}iarf_lms_course_revisions (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, content_revision INTEGER NOT NULL,
				revision_state TEXT NOT NULL DEFAULT 'candidate', payload TEXT NOT NULL, checksum TEXT NOT NULL,
				author_user_id INTEGER NOT NULL DEFAULT 0, failure_code TEXT NOT NULL DEFAULT '', failure_message TEXT,
				created_at TEXT DEFAULT CURRENT_TIMESTAMP, published_at TEXT DEFAULT NULL,
				UNIQUE (course_id, content_revision)
			)",
			"CREATE TABLE {$p}iarf_lms_sync_jobs (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, revision_id INTEGER NOT NULL,
				job_type TEXT NOT NULL, job_order INTEGER NOT NULL DEFAULT 0, job_status TEXT NOT NULL DEFAULT 'queued',
				idempotency_key TEXT NOT NULL UNIQUE, payload TEXT, before_state TEXT, attempts INTEGER NOT NULL DEFAULT 0,
				next_attempt_at TEXT DEFAULT NULL, locked_at TEXT DEFAULT NULL, lease_token TEXT DEFAULT NULL,
				started_at TEXT DEFAULT NULL, last_error TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
				updated_at TEXT DEFAULT CURRENT_TIMESTAMP, completed_at TEXT DEFAULT NULL,
				duration_ms INTEGER NOT NULL DEFAULT 0
			)",
			"CREATE TABLE {$p}iarf_lms_media_tracks (
				id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, entity_type TEXT NOT NULL,
				entity_id INTEGER NOT NULL, role TEXT NOT NULL, dub_mode TEXT NOT NULL, language_code TEXT NOT NULL,
				timeline_group TEXT NOT NULL, label TEXT NOT NULL, readiness_status TEXT NOT NULL,
				is_default INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 0,
				announce_on_publish INTEGER NOT NULL DEFAULT 0, source_hash TEXT NOT NULL, created_at TEXT, updated_at TEXT
			)",
			"CREATE TABLE {$p}iarf_cal_events (
				id INTEGER PRIMARY KEY, event_type TEXT NOT NULL DEFAULT 'session', status TEXT NOT NULL DEFAULT 'pending',
				start_date TEXT NOT NULL, source_type TEXT, source_id INTEGER NOT NULL DEFAULT 0,
				source_sub_id INTEGER NOT NULL DEFAULT 0, parent_id INTEGER NOT NULL DEFAULT 0, updated_at TEXT
			)",
			"CREATE TABLE {$p}iarf_lms_media_sources (
				id INTEGER PRIMARY KEY AUTOINCREMENT, track_id INTEGER NOT NULL, provider TEXT NOT NULL,
				provider_ref TEXT NOT NULL, library_version_id INTEGER NOT NULL DEFAULT 0, source_url TEXT,
				readiness_status TEXT NOT NULL, source_hash TEXT NOT NULL, provider_managed INTEGER NOT NULL DEFAULT 0,
				is_default INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT
			)",
		);
	}

	public function suppress_errors( $suppress = true ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = (bool) $suppress;
		return $previous;
	}

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return preg_replace_callback(
			'/%([sdfi%])/',
			function ( array $match ) use ( &$index, $args ): string {
				if ( '%' === $match[1] ) {
					return '%';
				}
				if ( ! array_key_exists( $index, $args ) ) {
					throw new RuntimeException( 'Missing prepared value.' );
				}
				$value = $args[ $index++ ];
				if ( 'd' === $match[1] ) {
					return (string) (int) $value;
				}
				if ( 'f' === $match[1] ) {
					return (string) (float) $value;
				}
				if ( 'i' === $match[1] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return $this->pdo->quote( (string) $value );
			},
			$query
		);
	}

	public function get_var( string $query, int $x = 0, int $y = 0 ) {
		$row = $this->select( $query );
		if ( false === $row ) {
			return null;
		}
		$first = $row[0] ?? null;
		return null === $first ? null : array_values( (array) $first )[0];
	}

	public function get_row( string $query, $output = OBJECT, int $y = 0 ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return $this->diagnostic( $output );
		}
		$rows = $this->select( $query );
		return ( false === $rows || ! isset( $rows[0] ) ) ? null : $this->shape( $rows[0], $output );
	}

	public function get_results( string $query, $output = OBJECT ) {
		$rows = $this->select( $query );
		if ( false === $rows ) {
			return array();
		}
		if ( OBJECT_K !== $output ) {
			return array_map( fn( $row ) => $this->shape( $row, $output ), $rows );
		}
		$keyed = array();
		foreach ( $rows as $row ) {
			$keyed[ array_values( (array) $row )[0] ] = $this->shape( $row, OBJECT );
		}
		return $keyed;
	}

	public function get_col( string $query, int $x = 0 ): array {
		$rows = $this->select( $query );
		if ( false === $rows ) {
			return array();
		}
		return array_map( static fn( $row ) => array_values( (array) $row )[ $x ] ?? null, $rows );
	}

	public function query( string $query ) {
		$this->last_error     = '';
		$this->last_result    = null;
		$this->rows_affected  = 0;
		$this->error_code     = 0;
		$statement            = trim( $query );
		$this->statements[]   = $statement;

		if ( 'START TRANSACTION' === $statement ) {
			return $this->begin();
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $statement ) {
			return $this->finish( true );
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $statement ) {
			return $this->finish( false );
		}
		if ( 1 === preg_match( '/^SAVEPOINT `?(\w+)`?$/', $statement, $match ) ) {
			if ( $this->explicit ) {
				$this->pdo->exec( 'SAVEPOINT ' . $match[1] );
				$this->savepoints[ $match[1] ] = true;
			}
			return 0;
		}
		if ( 1 === preg_match( '/^RELEASE SAVEPOINT `?(\w+)`?$/', $statement, $match ) ) {
			if ( $this->explicit && isset( $this->savepoints[ $match[1] ] ) ) {
				$this->pdo->exec( 'RELEASE SAVEPOINT ' . $match[1] );
				unset( $this->savepoints[ $match[1] ] );
				return 0;
			}
			$this->last_error = 'SAVEPOINT does not exist';
			$this->error_code = 1305;
			return false;
		}

		$sql = $this->normalize( $statement );
		try {
			if ( 1 === preg_match( '/^\s*SELECT\b/i', $sql ) ) {
				$rows              = $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
				$this->last_result = $rows;
				$this->num_rows    = count( $rows );
				return $this->num_rows;
			}
			$count               = $this->pdo->exec( $sql );
			$this->rows_affected = $count;
			$this->num_rows      = $count;
			if ( 1 === preg_match( '/^\s*INSERT\b/i', $sql ) ) {
				$this->insert_id = (int) $this->pdo->lastInsertId();
			}
			return $count;
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	public function insert( string $table, array $data, $format = null ) {
		$columns = array_keys( $data );
		$values  = array_map( fn( $value ) => null === $value ? 'NULL' : $this->pdo->quote( (string) $value ), array_values( $data ) );
		return $this->query( sprintf( 'INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode( '`,`', $columns ), implode( ',', $values ) ) );
	}

	public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
		$set   = array();
		foreach ( $data as $column => $value ) {
			$set[] = sprintf( '`%s` = %s', $column, null === $value ? 'NULL' : $this->pdo->quote( (string) $value ) );
		}
		$clauses = array();
		foreach ( $where as $column => $value ) {
			$clauses[] = sprintf( '`%s` = %s', $column, $this->pdo->quote( (string) $value ) );
		}
		$identical = 0;
		$matched   = 0;
		if ( ! empty( $GLOBALS['lifecycle_changed_rows'] ) ) {
			// MySQL reports only the rows whose values changed; SQLite reports every row the statement matched.
			$equal = array();
			foreach ( $data as $column => $value ) {
				$equal[] = null === $value ? sprintf( '`%s` IS NULL', $column ) : sprintf( '`%s` = %s', $column, $this->pdo->quote( (string) $value ) );
			}
			$matched   = (int) $this->pdo->query( sprintf( 'SELECT COUNT(*) FROM `%s` WHERE %s', $table, implode( ' AND ', $clauses ) ) )->fetchColumn();
			$identical = (int) $this->pdo->query( sprintf( 'SELECT COUNT(*) FROM `%s` WHERE %s AND %s', $table, implode( ' AND ', $clauses ), implode( ' AND ', $equal ) ) )->fetchColumn();
		}
		$changed = $this->query( sprintf( 'UPDATE `%s` SET %s WHERE %s', $table, implode( ', ', $set ), implode( ' AND ', $clauses ) ) );
		return $matched > 0 && $identical === $matched ? 0 : $changed;
	}

	/** Delete the rows matching every column of $where, as wpdb::delete does. */
	public function delete( string $table, array $where, $where_format = null ) {
		$clauses = array();
		foreach ( $where as $column => $value ) {
			$clauses[] = sprintf( '`%s` = %s', $column, $this->pdo->quote( (string) $value ) );
		}
		return $this->query( sprintf( 'DELETE FROM `%s` WHERE %s', $table, implode( ' AND ', $clauses ) ) );
	}

	/** Start the explicit transaction the publisher's control statements expect. */
	private function begin() {
		if ( $this->explicit ) {
			$this->last_error = 'Transaction already active.';
			return false;
		}
		$this->pdo->beginTransaction();
		$this->explicit = true;
		return 0;
	}

	private function finish( bool $commit ) {
		if ( ! $this->explicit ) {
			return 0;
		}
		$commit ? $this->pdo->commit() : $this->pdo->rollBack();
		$this->explicit   = false;
		$this->savepoints = array();
		return 0;
	}

	/** Strip MySQL row-lock syntax; the single fixture connection never contends. */
	private function normalize( string $sql ): string {
		$sql = (string) preg_replace( '/\s+FOR UPDATE\s*$/i', '', $sql );
		// MySQL's no-op duplicate-key clause keeps the existing row, which is SQLite's DO NOTHING.
		return (string) preg_replace( '/\s+ON DUPLICATE KEY UPDATE id = id\s*$/i', ' ON CONFLICT DO NOTHING', $sql );
	}

	/** @return array<int,object>|false */
	private function select( string $query ) {
		$this->last_error = '';
		$this->error_code = 0;
		if ( str_contains( $query, 'information_schema.TABLES' ) ) {
			return $this->engine_rows( $query );
		}
		// A table probe answers from the schema the adapter holds, so a table counts only if it was created.
		if ( 1 === preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $query, $match ) ) {
			$found = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
			$found->execute( array( $match[1] ) );
			$name = $found->fetchColumn();
			return false === $name ? array() : array( (object) array( 'Tables' => $name ) );
		}
		if ( 'SELECT @@session.autocommit' === $query ) {
			return array( (object) array( 'autocommit' => 1 ) );
		}
		$this->statements[] = $query;
		try {
			$rows            = $this->pdo->query( $this->normalize( $query ) )->fetchAll( PDO::FETCH_OBJ );
			$this->num_rows  = count( $rows );
			return $rows;
		} catch ( PDOException $error ) {
			$this->num_rows   = 0;
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	/** Report every named table that exists, as InnoDB; the publisher admits only InnoDB tables. @return object[] */
	private function engine_rows( string $query ): array {
		preg_match_all( "/'([^']+)'/", $query, $names );
		$rows = array();
		foreach ( array_unique( $names[1] ) as $name ) {
			$found = $this->pdo->prepare( "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?" );
			$found->execute( array( $name ) );
			if ( false !== $found->fetchColumn() ) {
				// A "SELECT ENGINE" lookup reads its first column, so that shape answers with the ENGINE column alone.
				$rows[] = 1 === preg_match( '/^\s*SELECT\s+ENGINE\b/i', $query ) ? (object) array( 'ENGINE' => 'InnoDB' ) : (object) array( 'table_name' => $name, 'table_engine' => 'InnoDB' );
			}
		}
		return $rows;
	}

	private function shape( $row, $output ) {
		return ARRAY_A === $output ? (array) $row : (object) $row;
	}

	private function diagnostic( $output ) {
		if ( 0 === $this->error_code ) {
			return null;
		}
		return ARRAY_A === $output ? array( 'Code' => $this->error_code ) : (object) array( 'Code' => $this->error_code );
	}
}
