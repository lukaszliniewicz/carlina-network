<?php

declare(strict_types=1);

// Adding members to a course: who may, who is refused and why, that the record and the enrolment stand or fall together,
// the one notice, and that the course team does not get the address of somebody it added.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private mixed $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}
final class WP_User { public function __construct( public int $ID, public string $display_name, public string $user_email ) {} }
final class IARF_Mail_Locale { public static function in_locale( $user_id, callable $write ) { $GLOBALS['written_for'][] = $user_id; return $write(); } }
final class IARF_LMS_Permalink_Service { public static function course_url( $course ) { return 'https://example.test/courses/' . $course->id; } }
final class IARF_LMS_Contributor_Service { public function get_for_course( $id ) { return [ 'contributors' => [] ]; } }
final class IARF_LMS_Course_Staff_Repository {
    public function get( $course_id, $user_id, $active, $lock ) { return $GLOBALS['team'][ $user_id ] ?? null; }
}

// 1 administrator, 2 course manager, 3 instructor on the team, 10 to 19 members, 18 waiting for approval, 19 suspended.
$people = [ 1 => 'Ada Admin', 2 => 'Mona Manager', 3 => 'Ivo Instructor', 10 => 'Anna', 11 => 'Boris', 12 => 'Clara', 13 => 'Dora', 14 => 'Emil', 18 => 'Pia Pending', 19 => 'Sam Suspended' ];
$GLOBALS['meta']  = [ 18 => 'pending', 19 => 'suspended' ];
$GLOBALS['team']  = [ 3 => [ 'role' => 'instructor', 'can_edit_course_content' => 1, 'can_manage_course_staff' => 0 ] ];
$GLOBALS['wants'] = [];
foreach ( [ 'queued', 'mails', 'bell', 'retries', 'ledger', 'actions', 'written_for' ] as $name ) $GLOBALS[ $name ] = [];

function __( $text, $domain ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( $hook, $callback ) { $GLOBALS['listeners'][ $hook ][] = $callback; }
function do_action( $hook, ...$args ) { $GLOBALS['actions'][] = [ $hook, $args ]; foreach ( $GLOBALS['listeners'][ $hook ] ?? [] as $listener ) $listener( ...$args ); }
function apply_filters( $hook, $value, ...$args ) { return 'iarf_lms_may_enrol' === $hook && 14 === $args[1] ? new WP_Error( 'fee_unpaid', 'Pay first.' ) : $value; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ); }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_current_user_id() { return 0; }
function get_user_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ] ?? 'approved'; }
function get_userdata( $id ) { global $people; return isset( $people[ $id ] ) ? new WP_User( $id, $people[ $id ], "person$id@example.test" ) : false; }
function get_avatar_url( $id ) { return ''; }
function user_can( $user, $capability ) { return 1 === (int) $user; }
function bp_core_current_time() { return '2026-12-28 10:00:00'; }
function bp_notifications_add_notification( $notice ) { $GLOBALS['bell'][] = $notice; return 5; }
function iarf_email_effective_brand() { return [ 'organisation_name' => 'Example', 'preference_center_url' => 'https://example.test/settings' ]; }
function iarf_send_notification_email( $mail ) { $GLOBALS['mails'][] = $mail; return $GLOBALS['post_office'] ?? true; }
function iarf_notification_channel_is_enabled( $user, $channel, $group, $context ) { return $GLOBALS['wants'][ $user ][ $channel ] ?? true; }
function iarf_notification_schedule_action( $hook, $args ) { $GLOBALS['queued'][] = [ $hook, $args ]; return true; }
function iarf_notification_schedule_retry( $hook, $args, $attempt ) { $GLOBALS['retries'][] = [ $hook, $args, $attempt ]; }
function iarf_notification_deliver_once( $kind, $source, $recipient, $channel, $send ) {
    $key = "$kind-$source-$recipient-$channel";
    return ! empty( $GLOBALS['ledger'][ $key ] ) || ( $GLOBALS['ledger'][ $key ] = $send() );
}

/** The database methods the services use, over SQLite, so that transactions and unique keys are real. */
final class Course_Database {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $last_error = '';
    public int $insert_id = 0;
    private PDO $pdo;
    public function __construct() { $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] ); }
    public function prepare( $query, ...$args ) {
        $args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
        return preg_replace_callback( '/%[ds]/', function ( $mark ) use ( &$args ) { $value = array_shift( $args ); return '%d' === $mark[0] ? (string) (int) $value : $this->pdo->quote( (string) $value ); }, $query );
    }
    private function run( string $query ): ?PDOStatement {
        $this->last_error = '';
        if ( preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $query, $name ) ) $query = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '{$name[1]}'";
        try { return $this->pdo->query( str_replace( [ 'START TRANSACTION', ' FOR UPDATE' ], [ 'BEGIN', '' ], $query ) ); }
        catch ( PDOException $error ) { $this->last_error = $error->getMessage(); return null; }
    }
    public function query( $query ) { return $this->run( $query ) ? 0 : false; }
    public function get_row( $query, $output = null ) { $row = $this->run( $query )?->fetch( PDO::FETCH_OBJ ); return $row ?: null; }
    public function get_results( $query, $output = null ) { return $this->run( $query )?->fetchAll( PDO::FETCH_OBJ ) ?? []; }
    public function get_col( $query ) { return $this->run( $query )?->fetchAll( PDO::FETCH_COLUMN ) ?? []; }
    public function get_var( $query ) { $value = $this->run( $query )?->fetchColumn(); return false === $value ? null : $value; }
    public function insert( $table, array $data, $formats = null ) {
        if ( ! $this->run( "INSERT INTO $table (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( fn( $value ) => $this->pdo->quote( (string) $value ), $data ) ) . ')' ) ) return false;
        $this->insert_id = (int) $this->pdo->lastInsertId();
        return 1;
    }
}

$wpdb = new Course_Database();
$wpdb->query( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT, user_email TEXT, user_nicename TEXT)' );
foreach ( $people as $id => $name ) $wpdb->insert( 'wp_users', [ 'ID' => $id, 'display_name' => $name, 'user_email' => "person$id@example.test", 'user_nicename' => "person$id" ] );
$wpdb->query( 'CREATE TABLE wp_iarf_lms_courses (id INTEGER PRIMARY KEY, title TEXT, status TEXT, published_revision_id INTEGER, max_enrollment INTEGER, manager_user_id INTEGER, instructor_id INTEGER)' );
foreach ( [ [ 7, 'published', 4, 0 ], [ 8, 'draft', 0, 0 ], [ 9, 'published', 4, 1 ] ] as [ $id, $status, $revision, $places ] ) {
    $wpdb->insert( 'wp_iarf_lms_courses', [ 'id' => $id, 'title' => 'Trees & <i>Us</i>', 'status' => $status, 'published_revision_id' => $revision, 'max_enrollment' => $places, 'manager_user_id' => 2, 'instructor_id' => 3 ] );
}
$wpdb->query( "CREATE TABLE wp_iarf_lms_enrollment (id INTEGER PRIMARY KEY, user_id INTEGER, course_id INTEGER, status TEXT, progress TEXT DEFAULT '', date_enrolled TEXT, UNIQUE (user_id, course_id))" );
$audit = 'CREATE TABLE wp_iarf_lms_learning_audit_events (id INTEGER PRIMARY KEY, event_uuid TEXT, event_type TEXT, course_id INTEGER, actor_user_id INTEGER, target_type TEXT, target_id INTEGER, reason TEXT, before_checksum TEXT, after_checksum TEXT, context TEXT, correlation_id TEXT, created_at TEXT)';
$wpdb->query( $audit );

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/';
require dirname( $inc ) . '/learning/class-learning-audit-service.php';
require $inc . 'class-access-policy.php';
require $inc . 'class-enrollment-service.php';
require $inc . 'class-participant-adding-service.php';

$checks = 0;
$expect = static function ( mixed $wanted, mixed $got, string $what ) use ( &$checks ): void {
    ++$checks;
    if ( $wanted === $got ) return;
    fwrite( STDERR, "FAIL: $what\nwanted " . var_export( $wanted, true ) . "\ngot " . var_export( $got, true ) . "\n" );
    exit( 1 );
};
$codes  = static fn( $answer ): array => array_column( array_map( static fn( $one ) => [ $one['user_id'], $one['code'] ?? 'added' ], $answer['results'] ), 1, 0 );
$status = static fn( int $user, int $course = 7 ) => $wpdb->get_var( "SELECT status FROM wp_iarf_lms_enrollment WHERE user_id = $user AND course_id = $course" );
$course = IARF_LMS_Access_Policy::course( 7 );
$adding = new IARF_LMS_Participant_Adding_Service();
IARF_LMS_Participant_Adding_Service::register_hooks();

// Who may.
$expect( [ true, true, false, false, false, false ], array_map( static fn( int $id ) => IARF_LMS_Access_Policy::can_add_participants( $course, $id ), [ 1, 2, 3, 10, 18, 0 ] ), 'administrators and the course manager may add people; an instructor, a member, an applicant and a visitor may not' );
$expect( true, IARF_LMS_Access_Policy::can_manage( $course, 3 ), 'the instructor keeps the right to edit' );
$expect( false, IARF_LMS_Access_Policy::can_add_participants( null, 1 ), 'no course, no right' );

// Every answer, in the order of the names.
foreach ( [ 11 => 'active', 12 => 'withdrawn', 13 => 'dropped' ] as $id => $was ) $wpdb->insert( 'wp_iarf_lms_enrollment', [ 'user_id' => $id, 'course_id' => 7, 'status' => $was, 'date_enrolled' => '2026-10-01 09:00:00' ] );
$answer = $adding->add( 7, [ 10, 11, 12, 13, 14, 18, 19, 99, 2, 3, 10 ], 2 );
$expect( [ 10 => 'added', 11 => 'already_enrolled', 12 => 'left_course', 13 => 'enrollment_removed', 14 => 'fee_unpaid', 18 => 'user_not_found', 19 => 'user_not_found', 99 => 'user_not_found', 2 => 'course_team', 3 => 'course_team' ], $codes( $answer ), 'each person is answered once, with the reason' );
$expect( [ '', '', '' ], array_column( array_slice( $answer['results'], 5, 3 ), 'name' ), 'an applicant and a suspended member are not named' );
$expect( [ 'active', 'withdrawn', 'dropped', null, null ], array_map( $status, [ 10, 12, 13, 18, 2 ] ), 'only the added person takes part; leaving and removal stand' );
$expect( [ [ 'iarf_lms_user_added', [ 7, 10, 2 ] ], [ 'iarf_lms_user_enrolled', [ 7, 10 ] ] ], $GLOBALS['actions'], 'the notice comes first, then progress and statistics start as for somebody who enrolled' );
$expect( [ [ 'iarf_lms_send_added_notice', [ 7, 10, 2 ] ] ], $GLOBALS['queued'], 'one notice is queued, for the added person' );
$event = $wpdb->get_row( 'SELECT * FROM wp_iarf_lms_learning_audit_events' );
$expect( [ 'participant_added', '2', '1' ], [ $event->event_type, (string) $event->actor_user_id, (string) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_iarf_lms_learning_audit_events' ) ], 'the record says who added them' );

// A draft, a full course, no course.
$expect( 'not_enrollable', $adding->add( 8, [ 10 ], 1 )->get_error_code(), 'nobody is added to a draft' );
$expect( 'not_found', $adding->add( 77, [ 10 ], 1 )->get_error_code(), 'nor to a course that does not exist' );
$expect( [ 10 => 'added', 11 => 'course_full' ], $codes( $adding->add( 9, [ 10, 11 ], 1 ) ), 'the places of the course hold for added people too' );

// Without the record there is no enrolment.
$wpdb->query( 'ALTER TABLE wp_iarf_lms_learning_audit_events RENAME TO away' );
$expect( [ 1 => 'enrollment_failed' ], $codes( $adding->add( 7, [ 1 ], 1 ) ), 'a failed record refuses the addition' );
$expect( null, $status( 1 ), 'and leaves no enrolment behind' );
$wpdb->query( 'ALTER TABLE away RENAME TO wp_iarf_lms_learning_audit_events' );

// The list: the team sees who was added, and not their address.
$list = static fn( int $viewer, bool $staff ): array => array_column( array_map( static fn( $row ) => [ (int) $row->user_id, [ $row->user_email ?? null, $row->was_added ?? null ] ], ( new IARF_LMS_Enrollment_Service() )->get_enrollments( 7, $viewer, $staff ) ), 1, 0 );
$expect( [ [ '', true ], [ 'person11@example.test', false ] ], [ $list( 2, true )[10], $list( 2, true )[11] ], 'the manager sees the address of the person who enrolled only' );
$expect( [ 'person10@example.test', true ], $list( 1, true )[10], 'an administrator sees both' );
$expect( [ null, null ], $list( 11, false )[10], 'other participants see neither' );
$expect( 'e.user_id NOT IN (10)', ( new IARF_LMS_Added_Participants( 7, 2 ) )->shown_sql( 'e.user_id' ), 'a search by address leaves the added person out' );
$expect( [ '1=1', '1=1' ], [ ( new IARF_LMS_Added_Participants( 7, 1 ) )->shown_sql( 'e.user_id' ), ( new IARF_LMS_Added_Participants( 8, 2 ) )->shown_sql( 'e.user_id' ) ], 'but not for an administrator, nor where nobody was added' );
$wpdb->query( 'ALTER TABLE wp_iarf_lms_learning_audit_events RENAME COLUMN target_type TO broken' );
$unread = new IARF_LMS_Added_Participants( 7, 2 );
$expect( [ '', '1=0' ], [ $unread->address( 11, 'person11@example.test' ), $unread->shown_sql( 'e.user_id' ) ], 'when the record cannot be read, no address is shown' );
$wpdb->query( 'ALTER TABLE wp_iarf_lms_learning_audit_events RENAME COLUMN broken TO target_type' );

// The notice.
$send = static function ( int $user, int $attempt = 0 ): array {
    $GLOBALS['mails'] = $GLOBALS['bell'] = $GLOBALS['retries'] = [];
    IARF_LMS_Participant_Adding_Service::send_notice( 7, $user, 2, $attempt );
    return [ count( $GLOBALS['mails'] ), count( $GLOBALS['bell'] ), count( $GLOBALS['retries'] ) ];
};
$GLOBALS['post_office'] = false;
$expect( [ 1, 0, 1 ], $send( 10, 1 ), 'a mail that fails is tried again' );
$expect( [ [ 'iarf_lms_send_added_notice', [ 7, 10, 2, 2 ], 1 ] ], $GLOBALS['retries'], 'as the next attempt' );
$GLOBALS['post_office'] = true;
$expect( [ 1, 0, 0 ], $send( 10 ), 'one mail' );
$mail = $GLOBALS['mails'][0];
$expect( [ 'person10@example.test', 'You have been added to "Trees & <i>Us</i>"', 'https://example.test/courses/7' ], [ $mail['to'], $mail['subject'], $mail['link'] ], 'to the person, with the course' );
$expect( true, str_contains( $mail['content'], 'Mona Manager has added you to the course &quot;Trees &amp; &lt;i&gt;Us&lt;/i&gt;&quot;.' ), 'it names who added them, and nothing in it is markup of theirs' );
$expect( 10, end( $GLOBALS['written_for'] ), 'in the language of the person' );
$expect( [ 0, 0, 0 ], $send( 10 ), 'and never twice' );

$adding->add( 7, [ 1 ], 1 );
$GLOBALS['wants'][1] = [ 'email' => false ];
$expect( [ 0, 1, 0 ], $send( 1 ), 'somebody without mail finds it under the bell' );
$expect( [ 'lms', 'course_added', 7 ], [ $GLOBALS['bell'][0]['component_name'], $GLOBALS['bell'][0]['component_action'], $GLOBALS['bell'][0]['item_id'] ], 'as a notice of the course' );
$expect( [ 0, 0, 0 ], $send( 12 ), 'somebody who has left hears nothing' );
$expect( [ 0, 0, 0 ], $send( 99 ), 'nor does an account that is gone' );
$wpdb->query( "UPDATE wp_iarf_lms_courses SET status = 'draft' WHERE id = 7" );
$GLOBALS['ledger'] = [];
$expect( [ 0, 0, 0 ], $send( 10 ), 'nor anybody about a course that was withdrawn' );

echo "Adding participants: $checks checks passed.\n";
