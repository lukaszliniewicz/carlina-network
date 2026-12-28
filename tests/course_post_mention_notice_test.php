<?php
/**
 * A mention in a course post reaches the member it names in the channels they chose for mentions, whatever
 * their setting for the course. @course:participants reaches the members who take the course's posts at once.
 * The course's own notice leaves out the members a mention of the post reached, and nobody else. Runs the
 * real LMS trigger, mention handler, queued mention batch and course notice over one SQLite database;
 * channels, preferences and the ledger are stand-ins.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

final class CourseMentionDB {
	public string $prefix = 'wp_';
	public string $usermeta = 'wp_usermeta';
	public string $users = 'wp_users';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL, type TEXT NOT NULL, item_id INTEGER NOT NULL, content TEXT NOT NULL, secondary_item_id INTEGER NOT NULL DEFAULT 0, date_recorded TEXT NOT NULL DEFAULT \'\')' );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_lms_courses (id INTEGER PRIMARY KEY, title TEXT NOT NULL, status TEXT NOT NULL, published_revision_id INTEGER NOT NULL DEFAULT 0, access_mode TEXT NOT NULL, requires_enrollment INTEGER NOT NULL DEFAULT 0, manager_user_id INTEGER NOT NULL DEFAULT 0, instructor_id INTEGER NOT NULL DEFAULT 0)' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_lms_enrollment (id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, status TEXT NOT NULL)' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_lms_course_staff (id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'active\', receive_notifications INTEGER NOT NULL DEFAULT 1)' );
	}

	public function prepare( string $sql, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( '%d' === $match[0] ) return (string) (int) $value;
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $sql );
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function get_var( string $sql ) {
		$value = $this->pdo->query( $sql )->fetchColumn();
		return false === $value ? null : $value;
	}

	public function get_col( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_row( string $sql ) {
		$row = $this->pdo->query( $sql )->fetch( PDO::FETCH_OBJ );
		return $row ?: null;
	}

	public function get_results( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
	}
}

$GLOBALS['wpdb'] = new CourseMentionDB();

final class BP_Activity_Activity {
	public int $id = 0;
	public int $user_id = 0;
	public string $component = '';
	public string $type = '';
	public int $item_id = 0;
	public int $secondary_item_id = 0;
	public string $content = '';
	public string $date_recorded = '';
	public string $action = '';

	public function __construct( int $id = 0 ) {
		$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT * FROM wp_bp_activity WHERE id = ?' );
		$statement->execute( [ $id ] );
		$row = $statement->fetch( PDO::FETCH_ASSOC );
		if ( ! $row ) return;
		$this->id = (int) $row['id'];
		$this->user_id = (int) $row['user_id'];
		$this->component = (string) $row['component'];
		$this->type = (string) $row['type'];
		$this->item_id = (int) $row['item_id'];
		$this->secondary_item_id = (int) $row['secondary_item_id'];
		$this->content = (string) $row['content'];
		$this->date_recorded = (string) $row['date_recorded'];
	}
}

final class IARF_LMS_Permalink_Service {
	public static function course_url( $course_id, $tab = '' ) { return 'https://example.test/courses/' . (int) $course_id . '/' . $tab; }
}
final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ) { return [ 'contributors' => [] ]; }
}
final class IARF_Email_Delivery_Service {}
final class IARF_Outbound_Email {}

function maybe_unserialize( $value ) {
	$data = @unserialize( (string) $value );
	return ( false === $data && 'b:0;' !== $value ) ? $value : $data;
}

function bp_activity_get_meta( $activity_id, $key = '', $single = false ) {
	$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ? ORDER BY id' );
	$statement->execute( [ (int) $activity_id, (string) $key ] );
	$values = array_map( 'maybe_unserialize', $statement->fetchAll( PDO::FETCH_COLUMN ) );
	if ( ! $values ) return $single ? '' : [];
	return $single ? $values[0] : $values;
}

function bp_activity_update_meta( $activity_id, $key, $value ) {
	$pdo = $GLOBALS['wpdb']->pdo;
	$pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	$stored = ( is_array( $value ) || is_object( $value ) ) ? serialize( $value ) : (string) $value;
	$pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' )->execute( [ (int) $activity_id, (string) $key, $stored ] );
	return true;
}

function bp_activity_delete_meta( $activity_id, $key ) {
	$GLOBALS['wpdb']->pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	return true;
}

function bp_activity_find_mentions( $content ) {
	preg_match_all( '/data-user="(\d+)"/', (string) $content, $matches );
	return array_fill_keys( array_map( 'intval', $matches[1] ), true );
}

function bp_activity_get( $args ) { return [ 'activities' => [] ]; }
function buddypress() { return (object) [ 'groups' => (object) [ 'table_name_members' => 'wp_bp_groups_members' ] ]; }
function user_can( $user_id, $capability ): bool { return false; }
function bp_core_get_user_displayname( $user_id ) { return 'Member ' . (int) $user_id; }
function get_avatar_url( $user_id ) { return '/avatars/' . (int) $user_id; }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'user_email' => 'member' . (int) $user_id . '@example.test', 'user_nicename' => 'member-' . (int) $user_id ]; }
function bp_core_current_time() { return '2026-12-25 10:00:00'; }
function current_time( $type, $gmt = false ) { return '2026-12-25 10:00:00'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_locale() { return 'en_US'; }
function switch_to_locale( $locale ) { return true; }
function restore_previous_locale() { return true; }
function get_user_meta( ...$args ) { return ''; }
function get_option( $name, $default = false ) { return $default; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function esc_url_raw( $url ) { return (string) $url; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_trim_words( $text, $limit, $more = '...' ) { return trim( strip_tags( (string) $text ) ); }
function wp_kses( $content, $allowed = [] ) { return (string) $content; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_strip_all_tags( $html ) { return strip_tags( (string) $html ); }
function wpautop( $text ) { return '<p>' . (string) $text . '</p>'; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, (array) $args ); }
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { return $text; }
function add_action( ...$args ) { $GLOBALS['hooks'][ $args[0] ][] = $args[1]; return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function has_filter( $hook ) { return false; }
function do_action( ...$args ) {}
function is_multisite() { return false; }
function get_avatar( ...$args ) { return ''; }
function iarf_activity_share_delivery_source_type( $activity ) { return 'activity'; }
function iarf_activity_share_course_id( $activity ) { return 0; }
function iarf_clean_notification_snippet( $html ) { return trim( strip_tags( (string) $html ) ); }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return []; }
function iarf_generate_reply_to( ...$args ) { return null; }
function iarf_enrich_email_content( $id, $html ) { return (string) $html; }
function iarf_build_conversation_history_html( $items, $viewer_id = 0 ) { return ''; }
function iarf_notification_get_calendar_event_title( $content ) { return ''; }
function iarf_get_activity_attachments( $id ) { return []; }
function iarf_notification_activity_email_subject( $activity_id, $fallback ) { return $fallback; }
function date_i18n( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?? time() ); }
function iarf_user_is_approved( $user_id ) { return true; }
function iarf_activity_owner_is_visible( $owner_id, $viewer_id ) { return true; }
function iarf_notification_defer_until_activity_quiet( $activity_id, $hook, $args = [] ) { return 'ready'; }
function iarf_notification_schedule_retry( ...$args ) { throw new RuntimeException( 'Unexpected retry from a stand-in' ); }
function iarf_send_web_push( ...$args ) { return true; }
function iarf_send_notification_email( $args ) { return true; }
function bp_notifications_add_notification( $args ) { return 1; }

/** Each member's preferences; a member without an entry takes the defaults. */
function iarf_notification_get_preferences( $user_id, $persist_migration = true ) {
	return $GLOBALS['prefs'][ (int) $user_id ] ?? [ 'courses' => [], 'email_frequency' => 'immediate' ];
}

/** Every channel is open for mentions, so what a member is told depends on their course setting only. */
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity', $force_notify_all = false, $digest_frequency = '' ) {
	return true;
}

/** The ledger, as the notice path sees it: a sent row is final, a failed row may be claimed again. */
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) {
	$key = "{$source_type}:{$source_id}:{$recipient_id}:{$channel}";
	if ( 'sent' === ( $GLOBALS['ledger'][ $key ] ?? null ) ) return true;
	$result = $callback();
	$GLOBALS['ledger'][ $key ] = false === $result ? 'failed' : 'sent';
	if ( false !== $result ) $GLOBALS['delivered'][] = [ (string) $source_type, (int) $source_id, (int) $recipient_id, (string) $channel ];
	return false !== $result;
}

function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ) {
	$GLOBALS['scheduled'][] = [ $hook, $args ];
	return true;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-course-tags.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-hooks.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/audience.php';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
// The watchdog helpers live in delivery.php, which this harness does not load. Stubbed as not queued, they leave each run to its own work.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return false; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Course post mention notice test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Whether $user_id was told through $source about $id. */
function told( int $user_id, string $source, int $id ): bool {
	foreach ( $GLOBALS['delivered'] as [ $s, $i, $recipient, $channel ] ) {
		if ( $s === $source && $i === $id && $recipient === $user_id ) return true;
	}
	return false;
}

function told_any( int $user_id, int $id ): bool {
	foreach ( $GLOBALS['delivered'] as [ $s, $i, $recipient, $channel ] ) {
		if ( $i === $id && $recipient === $user_id ) return true;
	}
	return false;
}

function post( int $id, int $author, string $content, string $tags, array $meta = [] ): void {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, item_id, content) VALUES (?, ?, ?, ?, ?, ?)' )
		->execute( [ $id, $author, 'activity', 'activity_update', 0, $content ] );
	bp_activity_update_meta( $id, 'iarf_activity_tags', $tags );
	foreach ( $meta as $key => $value ) bp_activity_update_meta( $id, $key, $value );
}

$pdo = $GLOBALS['wpdb']->pdo;
$pdo->exec( "INSERT INTO wp_iarf_lms_courses (id, title, status, published_revision_id, access_mode, requires_enrollment, manager_user_id, instructor_id) VALUES (9, 'Practice', 'published', 1, 'members', 0, 5, 5)" );
foreach ( [ [ 42, 'active' ], [ 43, 'active' ], [ 44, 'active' ], [ 45, 'active' ], [ 46, 'active' ] ] as [ $user_id, $status ] ) {
	$pdo->prepare( 'INSERT INTO wp_iarf_lms_enrollment (course_id, user_id, status) VALUES (?, ?, ?)' )->execute( [ 9, $user_id, $status ] );
}
$GLOBALS['prefs'] = [
	42 => [ 'courses' => [ 9 => 'all_posts' ], 'email_frequency' => 'immediate' ],
	43 => [ 'courses' => [ 9 => 'announcements' ], 'email_frequency' => 'immediate' ],
	44 => [ 'courses' => [ 9 => 'daily' ], 'email_frequency' => 'immediate' ],
	45 => [ 'courses' => [ 9 => 'none' ], 'email_frequency' => 'immediate' ],
	46 => [ 'courses' => [ 9 => 'all_posts' ], 'email_frequency' => 'immediate' ],
];
$GLOBALS['ledger'] = [];
$GLOBALS['delivered'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['hooks'] = $GLOBALS['hooks'] ?? [];

$trigger = static function ( int $activity_id ): void {
	IARF_LMS_Hooks::trigger_course_activity_notification( $activity_id );
};
$course_notice = static function ( int $activity_id ): void {
	( new IARF_LMS_Notification_Service() )->notify_course_post( $activity_id, 9, 0 );
};

// 1. A discussion post by the course manager names 42 (all posts), 43 (announcements only) and 44 (a digest).
post( 101, 5, '<p>Please read this, <a data-user="42">Member</a>, <a data-user="43">Member</a> and <a data-user="44">Member</a></p>', 'course-9' );
$trigger( 101 );
iarf_handle_mentions( 101 );
check( told( 42, 'activity', 101 ) && told( 43, 'activity', 101 ) && told( 44, 'activity', 101 ), 'A direct mention did not reach every member it names, whatever their course setting' );
$course_notice( 101 );
check( ! told( 42, 'course_activity', 101 ), 'The course notice repeated the mention to a member who takes the posts at once' );
check( told( 46, 'course_activity', 101 ), 'The course notice did not reach a member who takes the posts at once and was not named' );
check( ! told( 43, 'course_activity', 101 ) && ! told( 44, 'course_activity', 101 ), 'The course notice reached a member who did not take the posts at once' );
check( ! told( 45, 'course_activity', 101 ) && ! told( 45, 'activity', 101 ), 'A member who chose no course messages was told of the post' );

// 2. @course:participants by the manager reaches the members who take posts at once: 42 and 46, not 43, 44 or 45.
post( 102, 5, '<p>Update <span data-id="course:participants">Participants</span></p>', 'course-9' );
$trigger( 102 );
iarf_handle_mentions( 102 );
$participant_job = array_values( array_filter( $GLOBALS['scheduled'], static fn( $job ) => 'iarf_async_mention_processing' === $job[0] && 'course_participants' === ( $job[1][1] ?? '' ) ) );
check( 1 === count( $participant_job ), '@course:participants did not queue exactly one batch' );
$batch = $GLOBALS['hooks']['iarf_async_mention_processing'][0];
$queued_before = count( $GLOBALS['scheduled'] );
$batch( ...$participant_job[0][1] );
// The planning run only queues its cohorts. Each one sends on its own run, as the scheduler calls it.
foreach ( array_slice( $GLOBALS['scheduled'], $queued_before ) as $queued ) {
	if ( 'iarf_async_notify_cohort_batch' === $queued[0] ) $GLOBALS['hooks']['iarf_async_notify_cohort_batch'][0]( ...$queued[1] );
}
check( told( 42, 'activity', 102 ) && told( 46, 'activity', 102 ), '@course:participants did not reach the members who take the posts at once' );
check( ! told_any( 43, 102 ) && ! told_any( 44, 102 ) && ! told_any( 45, 102 ), '@course:participants reached a member who does not take the posts at once' );
$course_notice( 102 );
check( ! told( 42, 'course_activity', 102 ) && ! told( 46, 'course_activity', 102 ), 'The course notice repeated @course:participants to the members it reached' );
check( ! told_any( 43, 102 ) && ! told_any( 44, 102 ) && ! told_any( 45, 102 ), 'The course notice reached a member who does not take the posts at once' );

echo "Course post mention notice test passed ({$checks} assertions).\n";
