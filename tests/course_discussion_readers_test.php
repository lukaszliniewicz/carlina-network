<?php
/**
 * Who may read a course's discussion, and so be told of a reply or a mention in it, is the LMS access
 * policy's can_read_discussion(): a members-mode course is read by every approved member, an enrolment
 * course by its enrolled members and its staff, and a pending or inactive account reads nothing. Runs the
 * real audience check, access policy and staff repository over one SQLite database. Accounts, activities
 * and the WordPress helpers around them are stand-ins.
 */
declare(strict_types=1);

// No site filter is registered in this harness, so each filter keeps its default value.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

final class CourseReaderDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $statements = 0;
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_lms_courses (id INTEGER PRIMARY KEY, title TEXT NOT NULL, status TEXT NOT NULL, published_revision_id INTEGER NOT NULL DEFAULT 0, access_mode TEXT NOT NULL, manager_user_id INTEGER NOT NULL DEFAULT 0, instructor_id INTEGER NOT NULL DEFAULT 0)' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_lms_enrollment (id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, status TEXT NOT NULL)' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_lms_course_staff (id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL, status TEXT NOT NULL, can_edit_course_content INTEGER NOT NULL DEFAULT 0, can_manage_course_staff INTEGER NOT NULL DEFAULT 0, receive_notifications INTEGER NOT NULL DEFAULT 0, created_by INTEGER NOT NULL DEFAULT 0)' );
	}

	public function prepare( string $sql, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( '%d' === $match[0] ) {
				return (string) (int) $value;
			}
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $sql );
	}

	public function get_var( string $sql ) {
		$this->statements++;
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $match ) ) {
			return $match[1];
		}
		$value = $this->pdo->query( $sql )->fetchColumn();
		return false === $value ? null : $value;
	}

	public function get_col( string $sql ): array {
		$this->statements++;
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_row( string $sql, $output = OBJECT ) {
		$this->statements++;
		$statement = $this->pdo->query( $sql );
		$row = ARRAY_A === $output ? $statement->fetch( PDO::FETCH_ASSOC ) : $statement->fetch( PDO::FETCH_OBJ );
		return $row ?: null;
	}

	public function get_results( string $sql, $output = OBJECT ): array {
		$this->statements++;
		$statement = $this->pdo->query( $sql );
		return ARRAY_A === $output ? $statement->fetchAll( PDO::FETCH_ASSOC ) : $statement->fetchAll( PDO::FETCH_OBJ );
	}
}

$GLOBALS['wpdb'] = new CourseReaderDB();

function absint( $value ): int {
	return abs( (int) $value );
}

function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}

function add_action( ...$args ): bool {
	return true;
}

function user_can( $user_id, $capability ): bool {
	return false;
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	return $GLOBALS['user_meta'][ (int) $user_id ][ $key ] ?? '';
}

function get_userdata( $user_id ) {
	return (object) [ 'ID' => (int) $user_id, 'spam' => 0, 'deleted' => 0 ];
}

function bp_activity_get_meta( $activity_id, $key = '', $single = false ) {
	return $GLOBALS['activity_meta'][ (int) $activity_id ][ $key ] ?? '';
}

/** Account approval is stored as the registration step; the approval check reads the same value. */
function iarf_user_is_approved( $user_id ): bool {
	return 'pending' !== get_user_meta( (int) $user_id, 'iarf_approval_status', true );
}

function iarf_activity_owner_is_visible( int $owner_id, int $viewer_id ): bool {
	return true;
}

final class BP_Activity_Activity {
	public int $id = 0;
	public int $user_id = 0;
	public string $type = 'activity_update';
	public string $component = 'activity';
	public int $item_id = 0;
	public int $secondary_item_id = 0;

	public function __construct( int $id = 0 ) {
		foreach ( $GLOBALS['activities'][ $id ] ?? [] as $field => $value ) {
			$this->$field = $value;
		}
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-course-tags.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/audience.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Course discussion readers test failed: {$message}\n" );
		exit( 1 );
	}
}

$pdo = $GLOBALS['wpdb']->pdo;
$pdo->exec( "INSERT INTO wp_iarf_lms_courses (id, title, status, published_revision_id, access_mode, manager_user_id) VALUES
	(9, 'Open course', 'published', 1, 'members', 5),
	(10, 'Enrolment course', 'published', 1, 'enrollment', 5)" );
$pdo->exec( "INSERT INTO wp_iarf_lms_enrollment (course_id, user_id, status) VALUES (9, 42, 'active'), (10, 42, 'active')" );
$pdo->exec( "INSERT INTO wp_iarf_lms_course_staff (course_id, user_id, role, status) VALUES
	(9, 60, 'grader', 'active'),
	(10, 60, 'grader', 'active'),
	(10, 63, 'grader', 'inactive')" );
$GLOBALS['user_meta'] = [ 62 => [ 'iarf_approval_status' => 'pending' ] ];
$GLOBALS['activities'] = [
	901 => [ 'id' => 901, 'user_id' => 5 ],
	910 => [ 'id' => 910, 'user_id' => 5 ],
	920 => [ 'id' => 920, 'user_id' => 5 ],
	999 => [ 'id' => 999, 'user_id' => 5 ],
];
$GLOBALS['activity_meta'] = [
	901 => [ 'iarf_activity_tags' => 'course-9' ],
	910 => [ 'iarf_activity_tags' => 'course-10' ],
	920 => [],
	999 => [ 'iarf_activity_tags' => 'course-999' ],
];
$post9 = new BP_Activity_Activity( 901 );
$post10 = new BP_Activity_Activity( 910 );
$plain = new BP_Activity_Activity( 920 );
$missing_course_post = new BP_Activity_Activity( 999 );

// Each person, checked alone.
check( iarf_notification_recipient_can_view_activity( 60, $post9 ), 'A course grader who is not enrolled was not told of a post in a members-mode course' );
check( iarf_notification_recipient_can_view_activity( 61, $post9 ), 'An approved member who is not enrolled was not told of a post in a members-mode course' );
check( ! iarf_notification_recipient_can_view_activity( 62, $post9 ), 'A pending account was told of a post in a members-mode course' );
check( ! iarf_notification_recipient_can_view_activity( 61, $post10 ), 'A member who is not enrolled was told of a post in an enrolment-only course' );
check( iarf_notification_recipient_can_view_activity( 42, $post10 ), 'An enrolled member was not told of a post in an enrolment-only course' );
check( iarf_notification_recipient_can_view_activity( 60, $post10 ), 'A course grader was not told of a post in an enrolment-only course' );
check( ! iarf_notification_recipient_can_view_activity( 63, $post10 ), 'A staff row that is no longer active still let its holder read the course' );
check( ! iarf_notification_recipient_can_view_activity( 60, $missing_course_post ), 'A post tagged with a course that does not exist was readable' );
check( iarf_notification_recipient_can_view_activity( 61, $plain ), 'A post outside any course stopped reaching an approved member' );

// The same people, read for a list at once.
$recipients = [ 42, 60, 61, 62, 63 ];
$readers = iarf_notification_activity_course_readers( $post10, $recipients );
check( [ 42, 60 ] === $readers, 'Read for a list, the readers of an enrolment-only course were not the enrolled member and the grader' );
foreach ( $recipients as $user_id ) {
	$alone = iarf_notification_recipient_can_view_activity( $user_id, $post10 );
	check( $alone === iarf_notification_recipient_can_view_activity( $user_id, $post10, $readers ), "The list reading for member {$user_id} differs from the single check" );
}
check( null === iarf_notification_activity_course_readers( $plain, [ 42, 61 ] ), 'A post outside any course was given course readers' );
check( [] === iarf_notification_course_readers( 999, [ 42 ] ), 'A course that does not exist gave readers' );

// A list of forty members is read in a fixed few queries, not several per member.
$members = range( 1000, 1039 );
$GLOBALS['wpdb']->statements = 0;
$member_readers = iarf_notification_course_readers( 9, $members );
check( count( $member_readers ) === 40, 'Forty approved members were not all told of a post in a members-mode course' );
check( $GLOBALS['wpdb']->statements <= 6, 'Reading a members-mode course for forty members took ' . $GLOBALS['wpdb']->statements . ' queries; a list should take a fixed few' );

echo "Course discussion readers test passed ({$checks} assertions).\n";
