<?php
/**
 * Shared harness for the course catalogue: the real list projection, access
 * policy, staff and grant readers, and the course search provider, run over a
 * SQLite database that executes the SQL those classes build.
 *
 * The adapter answers the way the WordPress wpdb does for these queries: every
 * scalar comes back as a string, NULL stays null, SHOW TABLES LIKE reports a
 * table that exists. Services outside the catalogue (contributors, localised
 * text, unit progression storage) are stand-ins that return their input.
 *
 * It counts the statements it runs and the bytes they return, so a test can
 * assert what a read costs.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( $value ): string { return trim( (string) preg_replace( '/[^a-z0-9\-_]+/', '-', strtolower( trim( strip_tags( (string) $value ) ) ) ), '-' ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ): string { return (string) $url; }
function esc_url_raw( $url, $protocols = null ): string { unset( $protocols ); return trim( (string) $url ); }
function wp_strip_all_tags( $value, $remove_breaks = false ): string { unset( $remove_breaks ); return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
function remove_accents( $value ): string { return (string) $value; }
function trailingslashit( $value ): string { return rtrim( (string) $value, '/\\' ) . '/'; }
function untrailingslashit( $value ): string { return rtrim( (string) $value, '/\\' ); }
function home_url( $path = '' ): string { return 'https://network.example' . (string) $path; }
function get_bloginfo( $show = '' ): string { unset( $show ); return 'IARF Network'; }
function current_time( $type = 'mysql', $gmt = false ) { unset( $type, $gmt ); return gmdate( 'Y-m-d H:i:s' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function __( $text, $domain = '' ): string { unset( $domain ); return (string) $text; }
function _x( $text, $context = '', $domain = '' ): string { unset( $context, $domain ); return (string) $text; }
function _n( $single, $plural, $number, $domain = '' ): string { unset( $domain ); return 1 === (int) $number ? (string) $single : (string) $plural; }
function add_action( ...$args ): bool { unset( $args ); return true; }
function add_filter( ...$args ): bool { unset( $args ); return true; }
function remove_filter( ...$args ): bool { unset( $args ); return true; }
function do_action( ...$args ): void { unset( $args ); }
function apply_filters( $hook, $value, ...$args ) { unset( $hook, $args ); return $value; }
/** Options the test sets for the request; anything else answers with the default. */
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['catalogue_harness_options'] ?? array() ) ? $GLOBALS['catalogue_harness_options'][ $name ] : $default; }
function rest_ensure_response( $response ) { return $response; }
function wp_doing_cron(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function strip_shortcodes( $content ): string { return (string) preg_replace( '/\[[^\]]*\]/', '', (string) $content ); }
function wp_create_nonce( $action = -1 ): string { unset( $action ); return 'nonce'; }
function wp_safe_redirect( $location, $status = 302 ): bool { unset( $location, $status ); return true; }
function wp_normalize_path( $path ): string { return str_replace( '\\', '/', (string) $path ); }
function wp_upload_dir(): array { return array( 'baseurl' => '', 'basedir' => '', 'error' => 'No upload storage in this isolated test.' ); }
function wp_get_attachment_image_src( $attachment_id, $size = 'thumbnail', $icon = false ) { unset( $attachment_id, $size, $icon ); return false; }
function wp_get_attachment_image_srcset( $attachment_id, $size = 'thumbnail' ) { unset( $attachment_id, $size ); return false; }
function wp_list_pluck( array $list, $field ): array {
	$values = array();
	foreach ( $list as $key => $item ) {
		$values[ $key ] = is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
	}
	return $values;
}
function add_query_arg( $key, $value = null, $url = '' ): string {
	$pairs = is_array( $key ) ? $key : array( (string) $key => $value );
	$base  = is_array( $key ) ? (string) $value : (string) $url;
	$query = http_build_query( $pairs, '', '&', PHP_QUERY_RFC3986 );
	return $base . ( '' === $query ? '' : ( str_contains( $base, '?' ) ? '&' : '?' ) . $query );
}

/** The viewer of the current request: id, whether signed in, and site administration. */
function catalogue_harness_set_viewer( int $user_id, bool $administrator = false ): void {
	$GLOBALS['catalogue_harness_viewer'] = array( 'id' => $user_id, 'admin' => $administrator );
}

function get_current_user_id(): int { return (int) ( $GLOBALS['catalogue_harness_viewer']['id'] ?? 0 ); }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function user_can( $user, $capability ): bool { return 'manage_options' === $capability && (int) $user === (int) ( $GLOBALS['catalogue_harness_viewer']['id'] ?? 0 ) && ! empty( $GLOBALS['catalogue_harness_viewer']['admin'] ); }
function current_user_can( $capability ): bool { return user_can( get_current_user_id(), $capability ); }
function is_super_admin( $user_id = 0 ): bool { return (int) $user_id > 0 && user_can( $user_id, 'manage_options' ); }
function get_user_meta( $user_id, $key, $single = false ) { unset( $single ); return 'iarf_approval_status' === $key ? ( $GLOBALS['catalogue_harness_pending'][ (int) $user_id ] ?? '' ) : ''; }
function get_userdata( $user_id ) { return (object) array( 'ID' => (int) $user_id, 'display_name' => 'Member ' . (int) $user_id, 'user_email' => 'member' . (int) $user_id . '@example.test' ); }

/**
 * A persistent object cache stand-in. With $persistent false a new request
 * starts with an empty cache, as a site without a persistent backend does.
 */
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	unset( $force );
	$found = array_key_exists( $key, $GLOBALS['catalogue_harness_cache'][ $group ] ?? array() );
	return $found ? $GLOBALS['catalogue_harness_cache'][ $group ][ $key ] : false;
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ): bool {
	unset( $expire );
	$GLOBALS['catalogue_harness_cache'][ $group ][ $key ] = $data;
	return true;
}

function wp_cache_delete( $key, $group = '' ): bool {
	unset( $GLOBALS['catalogue_harness_cache'][ $group ][ $key ] );
	return true;
}

/** Start a new request: the request-scoped caches are cleared; a persistent cache survives. */
function catalogue_harness_new_request( bool $persistent ): void {
	if ( ! $persistent ) $GLOBALS['catalogue_harness_cache'] = array();
}

/** Stand-ins for services outside the catalogue. */
final class IARF_LMS_Contributor_Service {
	public function attach_to_courses( array $courses, $viewer_user_id ): array {
		unset( $viewer_user_id );
		return $courses;
	}

	public function get_for_syllabus_ids( $course_id, $syllabus_ids ): array {
		unset( $course_id, $syllabus_ids );
		return array();
	}

	/** Other contributor reads answer with what they were given: the harness holds no contributors. */
	public function __call( $name, $arguments ) {
		unset( $name );
		return $arguments[0] ?? array();
	}
}

final class IARF_LMS_Localization_Service {
	public static function normalize_language( $language ): string {
		return strtolower( trim( (string) $language ) );
	}

	public function enrich_course_response( $course, $requested = null, $editor = false, $site_default = false ) {
		unset( $requested, $editor, $site_default );
		return $course;
	}
}

final class IARF_LMS_Learning_Feature_Gate {
	public static function enabled( $feature, $course_id ): bool {
		unset( $feature, $course_id );
		return false;
	}

	public static function features(): array {
		return array();
	}
}

/** Share links are off in the harness. */
final class IARF_LMS_Share_Access {
	public static function enabled(): bool {
		return false;
	}

	public static function grant_for( $course_id, $snapshot = null ) {
		unset( $course_id, $snapshot );
		return null;
	}
}

/** The SQLite-backed wpdb. */
final class Catalogue_Harness_Database {
	public string $prefix = 'wp_';
	public string $last_error = '';
	/** Statements run through this adapter. */
	public int $queries = 0;
	/** Bytes of the scalar values the statements returned. */
	public int $bytes_read = 0;
	/** When an array, the start of every statement run through this adapter is appended to it. */
	public ?array $statements = null;
	private PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->sqliteCreateFunction( 'UTC_TIMESTAMP', static fn(): string => gmdate( 'Y-m-d H:i:s' ), 0 );
		foreach ( catalogue_harness_schema( $this->prefix ) as $statement ) {
			$this->pdo->exec( $statement );
		}
	}

	/** Seed rows directly, without counting them as reads. */
	public function seed( string $table, array $row ): void {
		$columns = array_keys( $row );
		$statement = $this->pdo->prepare(
			'INSERT INTO `' . $table . '` (`' . implode( '`,`', $columns ) . '`) VALUES (' . implode( ',', array_fill( 0, count( $columns ), '?' ) ) . ')'
		);
		$statement->execute( array_values( $row ) );
	}

	public function prepare( $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
		$index = 0;
		return (string) preg_replace_callback( '/%(%|[dsfi])/', static function ( array $match ) use ( &$index, $args ): string {
			if ( '%' === $match[1] ) return '%';
			$value = $args[ $index++ ] ?? null;
			return match ( $match[1] ) {
				'd' => (string) (int) $value,
				'f' => (string) (float) $value,
				'i' => '`' . str_replace( '`', '', (string) $value ) . '`',
				default => "'" . str_replace( "'", "''", (string) $value ) . "'",
			};
		}, (string) $query );
	}

	public function get_results( $query, $output = OBJECT ) {
		$rows = $this->fetch( (string) $query );
		if ( ARRAY_A === $output ) return $rows;
		return array_map( static fn( array $row ): object => (object) $row, $rows );
	}

	public function get_row( $query, $output = OBJECT, $y = 0 ) {
		$rows = $this->get_results( $query, $output );
		return $rows[ (int) $y ] ?? null;
	}

	public function get_col( $query, $x = 0 ): array {
		$column = array();
		foreach ( $this->get_results( $query, ARRAY_A ) as $row ) {
			$column[] = array_values( $row )[ (int) $x ] ?? null;
		}
		return $column;
	}

	public function get_var( $query, $x = 0, $y = 0 ) {
		$row = $this->get_results( $query, ARRAY_A )[ (int) $y ] ?? null;
		return null === $row ? null : ( array_values( $row )[ (int) $x ] ?? null );
	}

	public function query( $query ) {
		++$this->queries;
		$this->last_error = '';
		try {
			return $this->pdo->exec( (string) $query );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	/** @return array<int,array<string,?string>> */
	private function fetch( string $query ): array {
		++$this->queries;
		if ( is_array( $this->statements ) ) $this->statements[] = substr( preg_replace( '/\s+/', ' ', $query ), 0, 110 );
		$this->last_error = '';
		try {
			if ( preg_match( "/^\s*SHOW TABLES LIKE '([^']+)'\s*$/", $query, $match ) ) {
				$statement = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
				$statement->execute( array( $match[1] ) );
				$rows = $statement->fetchAll( PDO::FETCH_ASSOC );
			} else {
				$rows = $this->pdo->query( $query )->fetchAll( PDO::FETCH_ASSOC );
			}
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return array();
		}
		$clean = array();
		foreach ( $rows as $row ) {
			$line = array();
			foreach ( $row as $key => $value ) {
				$line[ (string) $key ] = null === $value ? null : (string) $value;
				if ( null !== $value ) $this->bytes_read += strlen( (string) $value );
			}
			$clean[] = $line;
		}
		return $clean;
	}
}

/** The tables the catalogue reads, with the columns the installer creates for them. */
function catalogue_harness_schema( string $p ): array {
	return array(
		"CREATE TABLE {$p}iarf_lms_courses (
			id INTEGER PRIMARY KEY, slug TEXT, title TEXT NOT NULL DEFAULT '', description TEXT,
			type TEXT NOT NULL DEFAULT 'self-paced', status TEXT NOT NULL DEFAULT 'draft',
			recording_plan TEXT NOT NULL DEFAULT 'unspecified', cover_mode TEXT NOT NULL DEFAULT 'fixed',
			header_layout TEXT NOT NULL DEFAULT 'immersive', header_image_fit TEXT NOT NULL DEFAULT 'contain',
			instructor_id INTEGER NOT NULL DEFAULT 0, manager_user_id INTEGER NOT NULL DEFAULT 0,
			bp_group_id INTEGER DEFAULT 0, requires_enrollment INTEGER DEFAULT 0,
			access_mode TEXT NOT NULL DEFAULT 'members', image_url TEXT, image_attachment_id INTEGER DEFAULT 0,
			image_thumbnail_path TEXT, image_position_x REAL DEFAULT 50, image_position_y REAL DEFAULT 50,
			catalogue_image_url TEXT, catalogue_image_attachment_id INTEGER DEFAULT 0,
			catalogue_image_thumbnail_path TEXT, catalogue_image_position_x REAL DEFAULT 50,
			catalogue_image_position_y REAL DEFAULT 50, instructor_name_override TEXT,
			instructor_bio_override TEXT, instructor_image_override TEXT, instructor_image_attachment_id INTEGER DEFAULT 0,
			instructor_photo_path TEXT, timezone TEXT DEFAULT 'UTC', library_item_id INTEGER DEFAULT 0,
			library_sync_mode TEXT DEFAULT 'owned', library_sync_error TEXT, show_in_library INTEGER DEFAULT 0,
			public_preview INTEGER DEFAULT 0, content_locking INTEGER DEFAULT 0,
			units_open TEXT NOT NULL DEFAULT 'all', enable_reminders INTEGER DEFAULT 0,
			hour_before_reminder INTEGER DEFAULT 0, is_completed INTEGER DEFAULT 0, max_enrollment INTEGER DEFAULT 0,
			notify_participants INTEGER DEFAULT 1, source_language TEXT NOT NULL DEFAULT 'en',
			content_revision INTEGER NOT NULL DEFAULT 1, published_revision_id INTEGER NOT NULL DEFAULT 0,
			publication_state TEXT NOT NULL DEFAULT 'draft', sync_state TEXT NOT NULL DEFAULT 'idle',
			created_at TEXT, updated_at TEXT
		)",
		"CREATE TABLE {$p}iarf_lms_syllabus (
			id INTEGER PRIMARY KEY, course_id INTEGER NOT NULL, parent_id INTEGER DEFAULT 0, slug TEXT,
			title TEXT NOT NULL DEFAULT '', description TEXT, image_attachment_id INTEGER DEFAULT 0,
			image_position_x REAL DEFAULT 50, image_position_y REAL DEFAULT 50, image_fit TEXT,
			header_layout TEXT, sort_order INTEGER DEFAULT 0, duration_minutes INTEGER DEFAULT 60,
			start_date TEXT, reminder_sent INTEGER DEFAULT 0, library_item_id INTEGER DEFAULT 0,
			calendar_event_id INTEGER DEFAULT 0, publish_to_calendar INTEGER DEFAULT 0,
			zoom_mode TEXT DEFAULT 'none', zoom_meeting_id TEXT, zoom_join_url TEXT, zoom_passcode TEXT,
			recording_url TEXT, recording_plan TEXT DEFAULT 'inherit', youtube_id TEXT, gdrive_file_id TEXT,
			is_encrypted INTEGER DEFAULT 0, original_filename TEXT, file_version_id INTEGER DEFAULT 0,
			subtitle_version_id INTEGER DEFAULT 0
		)",
		"CREATE TABLE {$p}iarf_lms_enrollment (
			id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, course_id INTEGER NOT NULL,
			status TEXT DEFAULT 'pending', progress TEXT, date_enrolled TEXT
		)",
		"CREATE TABLE {$p}iarf_lms_course_staff (
			id INTEGER PRIMARY KEY, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
			role TEXT NOT NULL DEFAULT 'instructor', status TEXT NOT NULL DEFAULT 'active',
			can_edit_course_content INTEGER DEFAULT 0, can_manage_course_staff INTEGER DEFAULT 0,
			can_manage_assessments INTEGER DEFAULT 0, can_view_learning_analytics INTEGER DEFAULT 0,
			can_view_participant_identity INTEGER DEFAULT 0, can_grade_assessments INTEGER DEFAULT 0,
			can_manage_completion_rules INTEGER DEFAULT 0, can_manage_certificates INTEGER DEFAULT 0,
			can_export_learning_data INTEGER DEFAULT 0, receive_notifications INTEGER DEFAULT 1,
			created_by INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT
		)",
		"CREATE TABLE {$p}iarf_lms_course_revisions (
			id INTEGER PRIMARY KEY, course_id INTEGER NOT NULL, content_revision INTEGER NOT NULL,
			revision_state TEXT NOT NULL DEFAULT 'candidate', payload TEXT NOT NULL,
			checksum TEXT NOT NULL DEFAULT '', author_user_id INTEGER DEFAULT 0,
			failure_code TEXT DEFAULT '', failure_message TEXT, created_at TEXT, published_at TEXT
		)",
	);
}

/** Load the real catalogue classes once, after the stand-ins above. */
function catalogue_harness_boot(): void {
	static $booted = false;
	if ( $booted ) return;
	$booted = true;
	$plugin = dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/';
	foreach ( array(
		'inc/lms/services/class-syllabus-contract.php',
		'inc/lms/services/class-permalink-service.php',
		'inc/lms/services/class-published-snapshot-reader.php',
		'inc/lms/services/class-publication-service.php',
		'inc/lms/services/class-access-policy.php',
		'inc/lms/staff/class-course-staff-repository.php',
		'inc/lms/services/class-course-preview-grant-repository.php',
		'inc/lms/services/class-course-projection-service.php',
	) as $file ) {
		require_once $plugin . $file;
	}
}

/** Build the published snapshot payload a revision stores, for the fields the catalogue reads. */
function catalogue_harness_payload( int $course_id, array $course, array $syllabus = array() ): string {
	return (string) json_encode( array(
		'course'               => array_merge( array(
			'id'                    => $course_id,
			'slug'                  => 'course-' . $course_id,
			'type'                  => 'live',
			'access_mode'           => 'public',
			'requires_enrollment'   => 0,
			'public_preview'        => 0,
			'units_open'            => 'all',
			'timezone'              => 'UTC',
			'source_language'       => 'en',
			'cover_mode'            => 'fixed',
			'header_layout'         => 'immersive',
			'header_image_fit'      => 'contain',
			'image_position_x'      => 50,
			'image_position_y'      => 50,
			'catalogue_image_position_x' => 50,
			'catalogue_image_position_y' => 50,
			'recording_plan'        => 'unspecified',
			'enable_reminders'      => 0,
			'hour_before_reminder'  => 0,
		), $course ),
		'syllabus'             => $syllabus,
		'languages'            => array(),
		'localizations'        => array(),
		'media_tracks'         => array(),
		'course_relationships' => array(),
		'attachments'          => array(),
	) );
}

/** The tables of the harness, filled with the four course states the matrix uses. */
function catalogue_harness_seed_matrix( Catalogue_Harness_Database $db ): void {
	$p = $db->prefix;
	$courses = array(
		// Draft: never published. Managed by user 30.
		11 => array( 'title' => 'Colloquium draft', 'status' => 'draft', 'publication_state' => 'draft', 'access_mode' => 'public', 'manager_user_id' => 30, 'published_revision_id' => 0 ),
		// Published, open to visitors.
		12 => array( 'title' => 'Colloquium open', 'status' => 'published', 'publication_state' => 'published', 'access_mode' => 'public', 'published_revision_id' => 1201 ),
		// Taken back: a draft again, with its old published pointer kept, as the withdrawal leaves it. Managed by user 30.
		13 => array( 'title' => 'Colloquium withdrawn', 'status' => 'draft', 'publication_state' => 'draft', 'access_mode' => 'members', 'manager_user_id' => 30, 'published_revision_id' => 1301 ),
		// Published, for members only.
		14 => array( 'title' => 'Colloquium members', 'status' => 'published', 'publication_state' => 'published', 'access_mode' => 'members', 'published_revision_id' => 1401 ),
	);
	foreach ( $courses as $id => $fields ) {
		$db->seed( "{$p}iarf_lms_courses", array_merge( array(
			'id'            => $id,
			'slug'          => 'course-' . $id,
			'type'          => 'live',
			'instructor_id' => 31,
			'created_at'    => sprintf( '2026-11-%02d 10:00:00', $id - 10 ),
			'updated_at'    => '2026-12-01 10:00:00',
		), $fields ) );
	}
	$syllabus = array( array( 'id' => 9001, 'title' => 'Opening session', 'start_date' => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) . ' 10:00:00', 'duration_minutes' => 60, 'sort_order' => 1 ) );
	foreach ( array( 1201 => 12, 1301 => 13, 1401 => 14 ) as $revision_id => $course_id ) {
		$db->seed( "{$p}iarf_lms_course_revisions", array(
			'id'               => $revision_id,
			'course_id'        => $course_id,
			'content_revision' => 1,
			'revision_state'   => 'published',
			'payload'          => catalogue_harness_payload( $course_id, array( 'title' => $courses[ $course_id ]['title'] ), array_map( static function ( array $row ) use ( $course_id, $revision_id ): array {
				return $row + array( 'id' => $revision_id * 10 + $course_id, 'course_id' => $course_id, 'parent_id' => 0 );
			}, $syllabus ) ),
			'checksum'         => str_repeat( '0', 64 ),
			'created_at'       => '2026-12-01 10:00:00',
		) );
	}
	$db->seed( "{$p}iarf_lms_enrollment", array( 'user_id' => 41, 'course_id' => 12, 'status' => 'active' ) );
	$db->seed( "{$p}iarf_lms_enrollment", array( 'user_id' => 41, 'course_id' => 14, 'status' => 'active' ) );
}
