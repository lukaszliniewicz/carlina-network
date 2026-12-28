<?php
/**
 * Share links: who may make them, what they open, and when they stop.
 *
 * The real link, cookie, grant, access-policy, Library gateway, media policy
 * and delivery classes over a real SQL engine (SQLite behind a $wpdb shim).
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['share_options'] = array(
	'iarf_lms_share_links_enabled'             => '1',
	// The Library gateway answers only on an up-to-date schema.
	'iarf_lms_db_version'                      => '1.13.5',
	'iarf_lms_localization_migration_pending'  => '0',
	'iarf_lms_state_migration_pending'         => '0',
	'iarf_lms_learning_migration_pending'      => '0',
);
$GLOBALS['share_user']    = 0;
$GLOBALS['share_admins']  = array( 1 );
$GLOBALS['share_blocked'] = array();
$GLOBALS['share_checks']  = 0;

function share_check( bool $condition, string $message ): void {
	++$GLOBALS['share_checks'];
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}
class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text ) { return $text; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return $value; }
function get_option( $name, $default = false ) { return $GLOBALS['share_options'][ $name ] ?? $default; }
function get_current_user_id() { return $GLOBALS['share_user']; }
function user_can( $user, $capability ) { return in_array( (int) $user, $GLOBALS['share_admins'], true ); }
function get_user_meta() { return ''; }
function iarf_user_is_approved( $user_id ) { return ! in_array( (int) $user_id, $GLOBALS['share_blocked'], true ); }
function get_userdata( $id ) { return (object) array( 'display_name' => 'Person ' . $id ); }
function get_current_blog_id() { return 1; }
function wp_salt( $scheme = 'auth' ) { return 'share-test-' . $scheme; }
function is_ssl() { return true; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . $path; }
function esc_url_raw( $url ) { return (string) $url; }
function add_query_arg( $key, $value, $url = null ) {
	$args = is_array( $key ) ? $key : array( $key => $value );
	$url  = is_array( $key ) ? $value : $url;
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
}

final class Share_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	private SQLite3 $db;
	public function __construct() {
		$this->db = new SQLite3( ':memory:' );
		// SQLite knows IF() since 3.48, MySQL always did.
		$this->db->createFunction( 'IF', static fn( $condition, $then, $else ) => $condition ? $then : $else, 3 );
		$this->db->enableExceptions( true );
		foreach ( array(
			'CREATE TABLE wp_iarf_lms_share_links (id INTEGER PRIMARY KEY, course_id INT, syllabus_id INT DEFAULT 0, selector TEXT UNIQUE, include_live INT DEFAULT 0, note TEXT DEFAULT "", created_by INT, created_at TEXT, expires_at TEXT, revoked_at TEXT, revoked_by INT DEFAULT 0, open_count INT DEFAULT 0, last_opened_at TEXT)',
			'CREATE TABLE wp_iarf_lms_courses (id INT, status TEXT, access_mode TEXT, published_revision_id INT, instructor_id INT, manager_user_id INT)',
			'CREATE TABLE wp_iarf_lms_enrollment (course_id INT, user_id INT, status TEXT)',
			'CREATE TABLE wp_iarf_lms_syllabus (id INT, course_id INT, parent_id INT)',
			'CREATE TABLE wp_free_library_authors (id INT, network_user_id INT, author_type TEXT)',
			'CREATE TABLE wp_iarf_lms_course_contributors (course_id INT, library_author_id INT, role TEXT)',
			'CREATE TABLE wp_iarf_lms_syllabus_contributors (course_id INT, syllabus_id INT, library_author_id INT, role TEXT)',
		) as $sql ) {
			$this->db->exec( $sql );
		}
	}
	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		return preg_replace_callback(
			'/%[ids]/',
			function ( $match ) use ( &$args ) {
				$value = array_shift( $args );
				if ( '%i' === $match[0] ) return '"' . $value . '"';
				return '%d' === $match[0] ? (string) (int) $value : "'" . SQLite3::escapeString( (string) $value ) . "'";
			},
			$sql
		);
	}
	public function get_results( $sql ) {
		$rows   = array();
		$result = $this->db->query( $sql );
		while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) $rows[] = (object) $row;
		return $rows;
	}
	public function get_row( $sql ) { return $this->get_results( $sql )[0] ?? null; }
	public function get_col( $sql ) { return array_map( static fn( $row ) => current( (array) $row ), $this->get_results( $sql ) ); }
	public function get_var( $sql ) {
		// Every table the gateway looks for is there.
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $match ) ) return $match[1];
		return $this->get_col( $sql )[0] ?? null;
	}
	public function query( $sql ) { $this->db->exec( $sql ); return $this->db->changes(); }
	public function insert( $table, $row ) {
		$sql = 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_map( static fn( $v ) => "'" . SQLite3::escapeString( (string) $v ) . "'", $row ) ) . ')';
		$this->db->exec( $sql );
		$this->insert_id = $this->db->lastInsertRowID();
		return 1;
	}
}

final class IARF_LMS_Share_Link_Schema {
	public static bool $ready = true;
	public static function table() { return 'wp_iarf_lms_share_links'; }
	public static function ready() { return self::$ready; }
}
final class IARF_LMS_Course_Staff_Repository {
	public static array $staff = array();
	public function get( $course_id, $user_id ) { return self::$staff[ $course_id ][ $user_id ] ?? null; }
}
final class IARF_LMS_Learning_Audit_Service {
	public static array $events = array();
	public static function record( ...$event ) { self::$events[] = $event; return true; }
}
final class IARF_LMS_Publication_Service {
	public static array $snapshots = array();
	public function get_published_snapshot( $course_id ) { return self::$snapshots[ $course_id ] ?? null; }
	public function get_last_published_snapshot( $course_id ) { return $this->get_published_snapshot( $course_id ); }
}
final class IARF_LMS_Permalink_Service { public static function course_url( $course ) { return ''; } }
final class IARF_LMS_DB_Installer { public static function db_version() { return '1.13.5'; } }
final class IARF_Media_Registry {
	public static array $references = array();
	public static function get_references( $id ) { return self::$references; }
	public static function get_variant() { return null; }
}

// Speakers are credited through the Library's authors.
final class Free_Library {}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
foreach ( array( 'lms/services/class-access-policy', 'lms/services/class-unit-progression', 'lms/services/class-share-grant', 'lms/services/class-share-access', 'lms/services/class-lms-connections', 'lms/services/class-share-link-service', 'lms/services/class-library-gateway', 'services/class-media-access-policy', 'services/class-media-url-signer', 'services/class-media-delivery-service' ) as $file ) {
	require_once $inc . $file . '.php';
}

$track = static function ( string $type, int $id, int $version ): array {
	return array(
		'course_id'        => 5,
		'entity_type'      => $type,
		'entity_id'        => $id,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'sources'          => array( array( 'library_version_id' => $version, 'readiness_status' => 'ready' ) ),
	);
};
$snapshot = array(
	'course'       => array( 'id' => 5, 'status' => 'published', 'access_mode' => 'enrollment', 'type' => 'live' ),
	// Session 10 with a time slot 11, session 20; attachment 20 belongs to session 10
	// so that a session and an attachment share a number.
	'syllabus'     => array(
		array( 'id' => 10, 'course_id' => 5, 'parent_id' => 0 ),
		array( 'id' => 11, 'course_id' => 5, 'parent_id' => 10 ),
		array( 'id' => 20, 'course_id' => 5, 'parent_id' => 0 ),
	),
	'attachments'  => array(
		array( 'id' => 20, 'syllabus_id' => 10 ),
		array( 'id' => 30, 'syllabus_id' => 20 ),
		array( 'id' => 40, 'syllabus_id' => 0 ),
	),
	'media_tracks' => array(
		$track( 'syllabus', 10, 100 ),
		$track( 'syllabus', 11, 110 ),
		$track( 'syllabus', 20, 200 ),
		$track( 'attachment', 20, 120 ),
		$track( 'attachment', 30, 230 ),
		$track( 'attachment', 40, 400 ),
		$track( 'course', 5, 500 ),
	),
);

$wpdb = new Share_Test_DB();
IARF_LMS_Publication_Service::$snapshots[5] = $snapshot;
$wpdb->insert( 'wp_iarf_lms_courses', array( 'id' => 5, 'status' => 'published', 'access_mode' => 'enrollment', 'published_revision_id' => 9, 'instructor_id' => 0, 'manager_user_id' => 0 ) );
$wpdb->insert( 'wp_iarf_lms_courses', array( 'id' => 6, 'status' => 'published', 'access_mode' => 'enrollment', 'published_revision_id' => 9, 'instructor_id' => 0, 'manager_user_id' => 0 ) );
foreach ( array( array( 10, 0 ), array( 11, 10 ), array( 20, 0 ) ) as list( $id, $parent ) ) {
	$wpdb->insert( 'wp_iarf_lms_syllabus', array( 'id' => $id, 'course_id' => 5, 'parent_id' => $parent ) );
}
// Accounts: 1 admin, 2 staff instructor, 3 grader, 4 speaker of time slot 11, 5 speaker of the course, 6 guest, 7 nobody.
foreach ( array( 4, 5, 6 ) as $user ) {
	$wpdb->insert( 'wp_free_library_authors', array( 'id' => 900 + $user, 'network_user_id' => $user, 'author_type' => 'network' ) );
}
$wpdb->insert( 'wp_iarf_lms_syllabus_contributors', array( 'course_id' => 5, 'syllabus_id' => 11, 'library_author_id' => 904, 'role' => 'speaker' ) );
$wpdb->insert( 'wp_iarf_lms_course_contributors', array( 'course_id' => 5, 'library_author_id' => 905, 'role' => 'speaker' ) );
$wpdb->insert( 'wp_iarf_lms_course_contributors', array( 'course_id' => 5, 'library_author_id' => 906, 'role' => 'guest' ) );
IARF_LMS_Course_Staff_Repository::$staff[5] = array( 2 => array( 'role' => 'instructor' ), 3 => array( 'role' => 'grader' ) );
$course = IARF_LMS_Access_Policy::course( 5 );

$visit = static function ( array $tokens ): void {
	$_COOKIE = $tokens ? array( IARF_LMS_Share_Access::COOKIE => implode( '.', $tokens ) ) : array();
	IARF_LMS_Share_Access::reset();
};
$create = static function ( int $user, array $input = array() ) use ( $course ) {
	return IARF_LMS_Share_Link_Service::create( $course, $user, $input );
};
$opens = static function () use ( $snapshot ): array {
	$grant = IARF_LMS_Share_Access::grant_for( 5, $snapshot );
	return $grant ? array_values( array_map( static fn( $t ) => $t['sources'][0]['library_version_id'], array_filter( $snapshot['media_tracks'], array( $grant, 'opens_track' ) ) ) ) : array();
};
$plays = static function ( int $version ): string {
	$answer = IARF_LMS_Library_Gateway::authorize_published_media_read( 5, $version, get_current_user_id() );
	return $answer['decision'] . ':' . $answer['reason'];
};

// 1. Who may share what.
share_check( array( 'whole' => true, 'units' => array(), 'live' => true, 'manage' => true ) === IARF_LMS_Share_Link_Service::rights( $course, 1 ), 'an admin shares anything and manages every link' );
share_check( array( 'whole' => true, 'units' => array(), 'live' => true, 'manage' => false ) === IARF_LMS_Share_Link_Service::rights( $course, 2 ), 'a staff instructor shares anything' );
share_check( array( 'whole' => false, 'units' => array( 10 ), 'live' => false, 'manage' => false ) === IARF_LMS_Share_Link_Service::rights( $course, 4 ), 'a speaker of a time slot shares its session' );
share_check( true === IARF_LMS_Share_Link_Service::rights( $course, 5 )['whole'], 'a speaker of the whole course shares it' );
foreach ( array( 0, 3, 6, 7 ) as $user ) {
	$rights = IARF_LMS_Share_Link_Service::rights( $course, $user );
	share_check( ! $rights['whole'] && ! $rights['units'] && ! $rights['live'], "account {$user} shares nothing" );
}
share_check( 'share_link_forbidden' === $create( 4, array( 'unit_id' => 20 ) )->code, "a speaker cannot share someone else's session" );
share_check( 'share_link_forbidden' === $create( 4 )->code, 'a session speaker cannot share the whole item' );
share_check( 'share_link_forbidden' === $create( 4, array( 'unit_id' => 10, 'include_live' => true ) )->code, 'a speaker cannot open a live meeting' );
share_check( 'share_link_days_invalid' === $create( 4, array( 'unit_id' => 10, 'days' => 365 ) )->code, 'a speaker cannot share for a year' );
share_check( 'share_link_days_invalid' === $create( 1, array( 'days' => 12 ) )->code, 'only listed end dates' );
share_check( 'share_link_not_published' === $create( 1, array( 'unit_id' => 99 ) )->code, 'an unpublished session cannot be shared' );
share_check( 'share_link_not_published' === $create( 1, array( 'unit_id' => 11 ) )->code, 'a link names a session, not a time slot' );

// 2. A link to one session opens that session and its time slot, and nothing else.
$one = $create( 4, array( 'unit_id' => 10, 'note' => ' For <b>Ana</b> ' ) );
share_check( 48 === strlen( $one['token'] ) && 'For Ana' === $one['note'] && $one['works'], 'a link is made with a clean note' );
$stored = $wpdb->get_row( 'SELECT * FROM wp_iarf_lms_share_links WHERE id = ' . $one['id'] );
share_check( ! str_contains( serialize( $stored ), substr( $one['token'], 16 ) ), 'the database alone cannot rebuild the link' );
$visit( array() );
share_check( array() === $opens() && 'deny:policy_denied' === $plays( 100 ), 'a visitor without a link sees nothing' );
$opened = IARF_LMS_Share_Access::open( $one['token'] );
share_check( array( 'course_id' => 5, 'unit_id' => 10 ) === array_slice( $opened, 0, 2 ), 'opening says where the link leads' );
share_check( array( 100, 110, 120 ) === $opens(), 'one session: its recording, time slot and reading' );
foreach ( array( 100, 110, 120 ) as $version ) {
	share_check( 'allow:published_content_allowed' === $plays( $version ), "version {$version} plays, for the one reason the Library accepts" );
}
foreach ( array( 200, 230, 400, 500 ) as $version ) {
	share_check( 'deny:policy_denied' === $plays( $version ), "version {$version} of something else stays closed" );
}
$grant = IARF_LMS_Share_Access::grant_for( 5, $snapshot );
share_check( ! $grant->opens_whole() && $grant->opens_row( '10' ) && $grant->opens_row( 11 ) && ! $grant->opens_row( 20 ) && ! $grant->opens_row( 0 ) && ! $grant->opens_row( 999 ), 'rows: the session and its slot only' );
share_check( $grant->opens_attachment( 20 ) && ! $grant->opens_attachment( 30 ) && ! $grant->opens_attachment( 40 ) && ! $grant->opens_attachment( 10 ), 'attachments are told apart from sessions with the same number' );
share_check( ! $grant->opens_live( 10 ), 'live meetings stay closed unless asked for' );
share_check( null === $grant->facts()['whole'] && 10 === $grant->facts()['units'][0]['id'] && str_ends_with( $grant->facts()['units'][0]['expires_at'], 'Z' ), 'the page learns what is open and until when' );
share_check( null === IARF_LMS_Share_Access::grant_for( 6, $snapshot ) && ! IARF_LMS_Share_Access::holds_link( 6 ), 'the link says nothing about another course' );
share_check( null === IARF_LMS_Share_Access::grant_for( 5, null ), 'without a published snapshot nothing is open' );
$without = $snapshot;
unset( $without['syllabus'][0], $without['syllabus'][1] );
share_check( null === IARF_LMS_Share_Access::grant_for( 5, $without ), 'a session that has left the item opens nothing, never the whole item' );
share_check( true === $grant->lifts_lock( 10, array( 'reason' => 'date' ) ) && false === $grant->lifts_lock( 20, array( 'reason' => 'order' ) ), 'a lock gives way on the shared session only' );

// 3. The public answer never changes: user 0 also means "may be cached for everyone".
share_check( false === IARF_LMS_Access_Policy::can_view_content( $course, 0 ), 'the global access rule knows nothing of links' );
IARF_Media_Registry::$references = array( array( 'reference_type' => 'lms_course', 'role' => 'text_figure_published', 'reference_id' => 5 ) );
$figure = array( 'id' => 77, 'uuid' => 'aaaaaaaa-1111-4222-8333-bbbbbbbbbbbb', 'state' => 'ready', 'checksum_sha256' => str_repeat( 'a', 64 ), 'policy_generation' => 1 );
share_check( false === IARF_Media_Access_Policy::is_public( $figure, IARF_Media_Registry::$references ), "a members' figure is not public while a link is held" );
share_check( '' === IARF_Media_Delivery_Service::url_for( $figure, 'original', 0 ), 'a figure has no address outside a shared text' );
$address = IARF_Media_Delivery_Service::url_for( $figure, 'original', 0, true );
share_check( '' !== $address && ! str_contains( $address, 'hash=' ), 'in a shared text it has an address without the hash that would let it be cached' );
$visit( array() );
share_check( '' === IARF_Media_Delivery_Service::url_for( $figure, 'original', 0, true ), 'and none for a visitor without the link' );

// 4. The whole item, live meetings, and several links together.
$whole = $create( 1, array( 'include_live' => true, 'days' => 365 ) );
$visit( array( $whole['token'] ) );
share_check( array( 100, 110, 200, 120, 230, 400 ) === $opens(), 'the whole item, its own materials included; unknown kinds of track stay closed' );
$grant = IARF_LMS_Share_Access::grant_for( 5, $snapshot );
share_check( $grant->opens_live( 11 ) && $grant->opens_live( 20 ), 'live meetings open when asked for' );
share_check( $grant->lifts_lock( 20, array( 'reason' => 'order' ) ) && ! $grant->lifts_lock( 20, array( 'reason' => 'date' ) ), 'a release date still holds for the whole item' );
$two = $create( 1, array( 'unit_id' => 20 ) );
$visit( array( $two['token'], $one['token'] ) );
share_check( array( 100, 110, 200, 120, 230 ) === $opens(), 'two session links open both sessions, not the item' );

// 5. Tampering.
foreach ( array(
	'a changed MAC'      => substr( $one['token'], 0, 47 ) . ( 'a' === $one['token'][47] ? 'b' : 'a' ),
	'another MAC'        => substr( $one['token'], 0, 16 ) . substr( $two['token'], 16 ),
	'the selector alone' => substr( $one['token'], 0, 16 ),
	'nonsense'           => str_repeat( '%', 48 ),
	'nothing'            => '',
) as $case => $token ) {
	$visit( array() );
	share_check( is_wp_error( IARF_LMS_Share_Access::open( $token ) ) && ! $_COOKIE, "{$case} opens nothing and leaves no cookie" );
	$visit( array( $token ) );
	share_check( array() === $opens(), "{$case} in the cookie opens nothing" );
}
share_check( is_wp_error( IARF_LMS_Share_Access::open( array( $one['token'] ) ) ), 'a token that is not text is refused' );
$wpdb->query( 'UPDATE wp_iarf_lms_share_links SET syllabus_id = 0 WHERE id = ' . $one['id'] );
$visit( array( $one['token'] ) );
share_check( array() === $opens(), 'widening the stored row breaks the link instead of widening it' );
$wpdb->query( 'UPDATE wp_iarf_lms_share_links SET syllabus_id = 10 WHERE id = ' . $one['id'] );

// 6. Everything that stops a link stops it at the next read.
$stops = static function ( string $why, callable $stop, callable $undo ) use ( $visit, $one, $opens, $plays ): void {
	$visit( array( $one['token'] ) );
	share_check( array( 100, 110, 120 ) === $opens(), "the link works before: {$why}" );
	$stop();
	$visit( array( $one['token'] ) );
	share_check( array() === $opens() && str_starts_with( $plays( 100 ), 'deny:' ) && ! IARF_LMS_Share_Access::holds_link( 5 ), $why );
	share_check( 'share_link_closed' === IARF_LMS_Share_Access::open( $one['token'] )->code, "opening it again says so: {$why}" );
	$undo();
};
$set = static fn( string $sql ) => static function () use ( $sql, $one ) { $GLOBALS['wpdb']->query( str_replace( ':id', (string) $one['id'], $sql ) ); };
$stops( 'the site switch', static function () { $GLOBALS['share_options']['iarf_lms_share_links_enabled'] = '0'; }, static function () { $GLOBALS['share_options']['iarf_lms_share_links_enabled'] = '1'; } );
$stops( 'the missing table', static function () { IARF_LMS_Share_Link_Schema::$ready = false; }, static function () { IARF_LMS_Share_Link_Schema::$ready = true; } );
$stops( 'the end date', $set( "UPDATE wp_iarf_lms_share_links SET expires_at = '2020-01-01 00:00:00' WHERE id = :id" ), $set( "UPDATE wp_iarf_lms_share_links SET expires_at = '2099-01-01 00:00:00' WHERE id = :id" ) );
$stops( 'a suspended maker', static function () { $GLOBALS['share_blocked'] = array( 4 ); }, static function () { $GLOBALS['share_blocked'] = array(); } );
$stops( 'a speaker taken off the session', $set( 'UPDATE wp_iarf_lms_syllabus_contributors SET library_author_id = 0' ), $set( 'UPDATE wp_iarf_lms_syllabus_contributors SET library_author_id = 904' ) );
$stops( 'a course taken back to draft', $set( "UPDATE wp_iarf_lms_courses SET status = 'draft' WHERE id = 5" ), $set( "UPDATE wp_iarf_lms_courses SET status = 'published' WHERE id = 5" ) );

// 7. Listing, counting and ending.
$list = static fn( int $user ) => array_column( IARF_LMS_Share_Link_Service::list_links( $course, $user ), 'id' );
share_check( array( $two['id'], $whole['id'], $one['id'] ) === $list( 1 ), 'an admin sees every link' );
share_check( array( $one['id'] ) === $list( 4 ), 'a speaker sees their own' );
$visit( array() );
IARF_LMS_Share_Access::open( $one['token'] );
IARF_LMS_Share_Access::open( $one['token'] );
$seen = IARF_LMS_Share_Link_Service::list_links( $course, 4 )[0];
share_check( 2 === $seen['open_count'] && null !== $seen['last_opened_at'], 'a browser counts once, however often it comes back' );
share_check( $one['token'] === $seen['token'], 'the same link can be copied again' );
share_check( 'share_link_not_found' === IARF_LMS_Share_Link_Service::end( $course, 5, $one['id'] )->code, "a speaker cannot end someone else's link" );
share_check( 'share_link_not_found' === IARF_LMS_Share_Link_Service::end( IARF_LMS_Access_Policy::course( 6 ), 1, $one['id'] )->code, 'nor can it be ended through another course' );
share_check( true === IARF_LMS_Share_Link_Service::end( $course, 1, $one['id'] )['ended'] && array() === $opens(), 'an admin ends it, and it stops within the same request' );
share_check( array() === $list( 4 ), 'an ended link leaves the list' );
share_check( array( 'share_link_created', 'share_link_ended' ) === array_values( array_unique( array_column( IARF_LMS_Learning_Audit_Service::$events, 0 ) ) ), 'making and ending are recorded' );
$visit( array() );
for ( $i = 0; $i < 7; $i++ ) {
	$last = $create( 1, array( 'unit_id' => 20 ) );
	IARF_LMS_Share_Access::open( $last['token'] );
}
share_check( 5 === count( explode( '.', $_COOKIE[ IARF_LMS_Share_Access::COOKIE ] ) ) && str_starts_with( $_COOKIE[ IARF_LMS_Share_Access::COOKIE ], $last['token'] ), 'a browser keeps the five newest links' );
for ( $i = 0; $i < 30; $i++ ) $limit = $create( 1 );
share_check( is_wp_error( $limit ) && 'share_link_limit' === $limit->code, 'a course has a limit of active links' );

echo "LMS share access test passed ({$GLOBALS['share_checks']} checks).\n";
