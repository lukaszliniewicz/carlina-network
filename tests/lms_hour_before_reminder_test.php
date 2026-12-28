<?php
/**
 * The optional one-hour-before LMS session reminder.
 *
 * Covers selection (a single-slot session starting within the next hour,
 * never one already started and never a repeated session), the separate
 * 60-minute delivery identity, the hour-before wording, and that the
 * per-course switch being off leaves the 24-hour reminder outputs unchanged.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['hour_test'] = array(
	'emails' => array(),
	'pushes' => array(),
	'in_app' => array(),
	'ledger' => array(),
	'identity_calls' => array(),
	'options' => array(),
	'recovery_cutoff' => 0,
	'hooks' => array( 'filters' => array(), 'actions' => array() ),
);

final class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

function hour_test_callback_key( $callback ) {
	if ( is_array( $callback ) ) return ( is_object( $callback[0] ) ? spl_object_hash( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
	return is_string( $callback ) ? $callback : spl_object_hash( $callback );
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$key = hour_test_callback_key( $callback );
	$GLOBALS['hour_test']['hooks']['filters'][$hook][$priority][$key] = array( $callback, (int) $accepted_args );
	return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$key = hour_test_callback_key( $callback );
	$GLOBALS['hour_test']['hooks']['actions'][$hook][$priority][$key] = array( $callback, (int) $accepted_args );
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	$priorities = $GLOBALS['hour_test']['hooks']['filters'][$hook] ?? array();
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$call_args = array_slice( array_merge( array( $value ), $args ), 0, $entry[1] );
			$value = call_user_func_array( $entry[0], $call_args );
		}
	}
	return $value;
}

function get_option( $name, $default = false ) {
	return $GLOBALS['hour_test']['options'][$name] ?? $default;
}

function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['hour_test']['options'][$name] = $value;
	return true;
}

function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_trim_words( $text, $words = 55, $more = '...' ) { return (string) $text; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) {
	$value = trim( (string) $value );
	if ( ! preg_match( '#^https?://#i', $value ) ) return '';
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}
function __( $text, $domain = 'default' ) { return $text; }
function esc_html__( $text, $domain = 'default' ) { return esc_html( __( $text, $domain ) ); }
function _n( $single, $plural, $number, $domain = 'default' ) { return 1 === (int) $number ? $single : $plural; }
function _x( $text, $context = '', $domain = 'default' ) { return $text; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $when = new DateTimeImmutable( '@' . ( null === $timestamp ? time() : (int) $timestamp ) );
    return $when->setTimezone( $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone( 'UTC' ) )->format( $format );
}
function home_url( $path = '' ) { return 'https://network.test' . $path; }
function get_bloginfo( $show = '' ) { return 'Network'; }
function bp_core_current_time() { return '2026-12-10 10:00:00'; }

function get_userdata( $user_id ) {
	return (object) array(
		'ID' => (int) $user_id,
		'display_name' => 'Member ' . (int) $user_id,
		'user_email' => 'member' . (int) $user_id . '@example.test',
	);
}

function iarf_member_message_timezone( $user_id ) {
	return array( 'zone' => 'UTC', 'source' => 'utc' );
}

function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $stream = '' ) {
	return 'transactional' === $stream;
}

function iarf_reminder_is_suppressed_by_recovery( $notify_at ) {
	$cutoff = (int) $GLOBALS['hour_test']['recovery_cutoff'];
	$notify_timestamp = strtotime( $notify_at . ' UTC' );
	return $cutoff > 0 && false !== $notify_timestamp && $notify_timestamp <= $cutoff;
}

function iarf_calendar_timed_delivery_identity( $kind, $id, $start_at, $lead_minutes ) {
	$source = apply_filters( 'iarf_calendar_timed_delivery_source', array( 'kind' => $kind, 'id' => (int) $id ), $start_at );
	$GLOBALS['hour_test']['identity_calls'][] = array( (string) $kind, (int) $id, (string) $start_at, (int) $lead_minutes, $source );
	$start = new DateTimeImmutable( (string) $start_at, new DateTimeZone( 'UTC' ) );
	$canonical_start = $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	$delivery_key = hash( 'sha256', serialize( array( $source['kind'] ?? '', (int) ( $source['id'] ?? 0 ), $canonical_start, (int) $lead_minutes ) ) );
	// Like the real identity, the ledger id folds in the lead, so the
	// 24-hour and 60-minute reminders keep separate ledger entries.
	return array(
		'source_type' => 'calendar_reminder',
		'source_id' => (int) hexdec( substr( $delivery_key, 0, 15 ) ),
		'delivery_key' => $delivery_key,
	);
}

function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $user_id, $channel, $maximum = 5 ) {
	return false;
}

function iarf_notification_deliver_once( $source_type, $source_id, $user_id, $channel, $delivery ) {
	$key = serialize( array( (string) $source_type, (int) $source_id, (int) $user_id, (string) $channel ) );
	if ( ! empty( $GLOBALS['hour_test']['ledger'][$key] ) ) return true;
	$result = false !== call_user_func( $delivery );
	if ( $result ) $GLOBALS['hour_test']['ledger'][$key] = true;
	return $result;
}

function iarf_send_web_push( $user_id, array $payload ) {
	$GLOBALS['hour_test']['pushes'][] = array( 'user_id' => (int) $user_id ) + $payload;
	return true;
}

function bp_notifications_add_notification( array $args ) {
	$GLOBALS['hour_test']['in_app'][] = $args;
	return count( $GLOBALS['hour_test']['in_app'] );
}

function iarf_send_notification_email( array $args ) {
	$GLOBALS['hour_test']['emails'][] = $args;
	return true;
}

final class IARF_Email_Delivery_Service {}
final class IARF_Outbound_Email {}

final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ) {
		return array( 'contributors' => array() );
	}
}

/** No site filter is registered here, so nobody is refused. */
final class IARF_LMS_Access_Policy {
	public static function unrefused_user_ids( $course_id, array $user_ids ): array { return $user_ids; }
}

final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $tab = '', $session = null ) {
		$slug = is_object( $session ) ? (string) ( $session->slug ?? '' ) : '';
		$course_id = is_object( $course ) ? (int) $course->id : (int) $course;
		return 'https://network.test/network/courses/course-' . $course_id . '/' . $tab . ( '' !== $slug ? '/' . $slug : '' ) . '/';
	}
}

final class IARF_Events_Repository {
	public static function event_source( $event_id ) {
		return $GLOBALS['wpdb']->calendar_events[(int) $event_id] ?? null;
	}
}

final class Hour_Test_WPDB {
	public $prefix = 'wp_';
	public $courses = array();
	public $revisions = array();
	public $enrollments = array();
	public $syllabus = array();
	public $calendar_events = array();
	public $updates = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
		$index = 0;
		return preg_replace_callback( '/%([dsif])/', static function ( $match ) use ( &$index, $args ) {
			$format = $match[1];
			$value = $args[$index] ?? null;
			++$index;
			if ( 'd' === $format ) return (string) (int) $value;
			if ( 'f' === $format ) return (string) (float) $value;
			if ( 'i' === $format ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			return "'" . addslashes( (string) $value ) . "'";
		}, $query );
	}

	public function get_col( $query ) {
		if ( preg_match( '/iarf_lms_enrollment WHERE course_id = (\d+)/', $query, $match ) ) {
			return $this->enrollments[(int) $match[1]] ?? array();
		}
		if ( ! preg_match( '/SELECT id FROM `?wp_iarf_lms_courses`?/i', $query ) ) return array();
		preg_match( '/id\s*>\s*(\d+)/i', $query, $after_match );
		preg_match( '/LIMIT\s+(\d+)/i', $query, $limit_match );
		$after = (int) ( $after_match[1] ?? 0 );
		$limit = (int) ( $limit_match[1] ?? 100 );
		$ids = array();
		foreach ( $this->courses as $id => $course ) {
			if ( (int) $id <= $after ) continue;
			if ( 'published' !== (string) ( $course['status'] ?? '' ) ) continue;
			if ( (int) ( $course['published_revision_id'] ?? 0 ) < 1 || 1 !== (int) ( $course['enable_reminders'] ?? 0 ) ) continue;
			$ids[] = (int) $id;
		}
		sort( $ids, SORT_NUMERIC );
		return array_slice( $ids, 0, $limit );
	}

	public function get_results( $query, $output = null ) {
		if ( false === strpos( $query, 'SELECT c.id AS course_id,r.payload' ) ) return array();
		preg_match( '/c\.id IN\s*\(([^)]*)\)/i', $query, $ids_match );
		$ids = array_filter( array_map( 'intval', explode( ',', $ids_match[1] ?? '' ) ) );
		$rows = array();
		foreach ( $ids as $id ) {
			$course = $this->courses[$id] ?? null;
			if ( ! $course || 'published' !== (string) ( $course['status'] ?? '' ) ) continue;
			$revision = $this->revisions[(int) ( $course['published_revision_id'] ?? 0 )] ?? null;
			if ( ! $revision || 'published' !== $revision['revision_state'] ) continue;
			$rows[] = array( 'course_id' => $id, 'payload' => $revision['payload'] );
		}
		return $rows;
	}

	public function get_var( $query ) {
		if ( preg_match( '/SELECT course_id FROM `?wp_iarf_lms_syllabus`? WHERE id\s*=\s*(\d+)/i', $query, $match ) ) {
			return $this->syllabus[(int) $match[1]]['course_id'] ?? null;
		}
		if ( false !== strpos( $query, 'SELECT r.payload FROM' ) && preg_match( '/WHERE c\.id\s*=\s*(\d+)/i', $query, $match ) ) {
			$course = $this->courses[(int) $match[1]] ?? null;
			if ( ! $course || 'published' !== (string) ( $course['status'] ?? '' ) ) return null;
			$revision = $this->revisions[(int) ( $course['published_revision_id'] ?? 0 )] ?? null;
			return $revision && 'published' === $revision['revision_state'] ? $revision['payload'] : null;
		}
		return null;
	}

	public function get_row( $query, $output = null ) {
		return null;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->updates[] = array( 'table' => $table, 'data' => $data, 'where' => $where );
		return 1;
	}
}

function hour_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS hour-before reminder test failed: {$message}\n" );
		exit( 1 );
	}
}

function hour_test_row( $id, $parent_id, $start, $title ) {
	return array(
		'id' => (int) $id,
		'parent_id' => (int) $parent_id,
		'slug' => 'slot-' . (int) $id,
		'title' => $title,
		'description' => '',
		'start_date' => $start,
		'duration_minutes' => 60,
		'zoom_join_url' => '',
		'zoom_passcode' => '',
		'reminder_sent' => 0,
	);
}

function hour_test_reset_outbox(): void {
	$GLOBALS['hour_test']['emails'] = array();
	$GLOBALS['hour_test']['pushes'] = array();
	$GLOBALS['hour_test']['in_app'] = array();
	$GLOBALS['hour_test']['identity_calls'] = array();
	if ( isset( $GLOBALS['wpdb'] ) ) $GLOBALS['wpdb']->updates = array();
}

function hour_test_reset_ledger(): void {
	$GLOBALS['hour_test']['ledger'] = array();
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/plain-text.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-reminder-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php';

IARF_LMS_Reminder_Service::register_hooks();

$utc = static function ( int $timestamp ): string { return gmdate( 'Y-m-d H:i:s', $timestamp ); };
// Whole minutes keep the boundary fixtures predictable at process time too.
$base = time() - ( time() % 60 );
$soon_start = $utc( $base + 59 * 60 );

$wpdb = new Hour_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$wpdb->courses[77] = array(
	'id' => 77,
	'status' => 'published',
	'published_revision_id' => 73,
	'enable_reminders' => 1,
);
$wpdb->revisions[73] = array(
	'revision_state' => 'published',
	'payload' => json_encode( array(
		'course' => array(
			'title' => 'Hour course',
			'timezone' => 'UTC',
			'image_url' => '',
			'instructor_id' => 5,
			'enable_reminders' => 1,
			'hour_before_reminder' => 1,
		),
		'syllabus' => array(
			hour_test_row( 201, 0, $soon_start, 'Soon single' ),
			hour_test_row( 202, 0, $utc( $base + 61 * 60 ), 'Just over an hour' ),
			hour_test_row( 203, 0, $utc( $base - 60 ), 'Already started' ),
			hour_test_row( 210, 0, null, 'Repeated container' ),
			hour_test_row( 211, 210, $soon_start, 'Repeated first' ),
			hour_test_row( 212, 210, $utc( $base + 2 * 3600 ), 'Repeated second' ),
			hour_test_row( 220, 0, $utc( $base + 12 * 3600 ), 'Later single' ),
		),
		'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
	) ),
);
$wpdb->syllabus[201] = array( 'course_id' => 77, 'start_date' => $soon_start, 'title' => 'Soon single' );
$wpdb->enrollments[77] = array( 42 );

// Republish the fixture snapshot with other switch combinations.
$set_snapshot = static function ( $enable_reminders, $hour_before_reminder ) use ( $wpdb, $soon_start, $utc, $base ): void {
	$course = array(
		'title' => 'Hour course',
		'timezone' => 'UTC',
		'image_url' => '',
		'instructor_id' => 5,
		'enable_reminders' => $enable_reminders,
	);
	if ( null !== $hour_before_reminder ) $course['hour_before_reminder'] = $hour_before_reminder;
	$wpdb->revisions[73]['payload'] = json_encode( array(
		'course' => $course,
		'syllabus' => array(
			hour_test_row( 201, 0, $soon_start, 'Soon single' ),
			hour_test_row( 202, 0, $utc( $base + 61 * 60 ), 'Just over an hour' ),
			hour_test_row( 203, 0, $utc( $base - 60 ), 'Already started' ),
			hour_test_row( 210, 0, null, 'Repeated container' ),
			hour_test_row( 211, 210, $soon_start, 'Repeated first' ),
			hour_test_row( 212, 210, $utc( $base + 2 * 3600 ), 'Repeated second' ),
			hour_test_row( 220, 0, $utc( $base + 12 * 3600 ), 'Later single' ),
		),
		'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
	) );
};

// --- Selection at a fixed instant. ---
$due_hour = IARF_LMS_Reminder_Service::due_hour_before_sessions( $base );
hour_test_assert(
	array( 201 ) === array_map( static function ( $session ) { return (int) $session->id; }, $due_hour ),
	'only the single-slot session 59 minutes ahead should be due in the next hour'
);
hour_test_assert( 1 === count( $due_hour[0]->occurrences ), 'the hour-before session should carry its single slot' );
hour_test_assert(
	! in_array( 211, array_map( static function ( $session ) { return (int) $session->id; }, $due_hour ), true ),
	'the repeated session should get no hour-before reminder, even though its first slot starts within the hour'
);

$due_day = IARF_LMS_Reminder_Service::due_sessions( $base );
hour_test_assert(
	array( 201, 202, 211, 220 ) === array_map( static function ( $session ) { return (int) $session->id; }, $due_day ),
	'the default 24-hour selection should stay as it was, including the repeated session at its first slot'
);
hour_test_assert(
	array( 201 ) === array_map( static function ( $session ) { return (int) $session->id; }, IARF_LMS_Reminder_Service::due_sessions( $base, 3600, true ) ),
	'a one-hour lead with single-slot filtering should match the hour-before selection'
);

// Recovery suppression applies to the hour-before notify time (start minus one hour).
$GLOBALS['hour_test']['recovery_cutoff'] = $base - 30;
hour_test_assert(
	array() === IARF_LMS_Reminder_Service::due_hour_before_sessions( $base ),
	'the recovery cutoff should suppress the hour-before reminder by its notify time'
);
$GLOBALS['hour_test']['recovery_cutoff'] = 0;

// --- The 60-minute identity deduplicates independently, and matches a
// member's own 60-minute calendar reminder for the same session. ---
$personal_source = IARF_LMS_Reminder_Service::canonical_delivery_source( array( 'kind' => 'course_session', 'id' => 201 ), $soon_start );
hour_test_assert(
	array( 'kind' => 'lms_session', 'id' => 201 ) === $personal_source,
	'a personal calendar course-session source should canonicalize to the published session'
);
$hour_identity = iarf_calendar_timed_delivery_identity( 'lms_session', 201, $soon_start, 60 );
$personal_identity = iarf_calendar_timed_delivery_identity( 'course_session', 201, $soon_start, 60 );
$day_identity = iarf_calendar_timed_delivery_identity( 'lms_session', 201, $soon_start, 1440 );
hour_test_assert( $hour_identity['delivery_key'] === $personal_identity['delivery_key'], 'the LMS hour-before identity should match a member 60-minute calendar reminder for the same session' );
hour_test_assert( $hour_identity['delivery_key'] !== $day_identity['delivery_key'], 'the 60-minute identity should differ from the 24-hour identity' );

// --- Delivery with the course switch off sends nothing extra. ---
$service = new IARF_LMS_Notification_Service();
$set_snapshot( 1, 0 );
hour_test_reset_outbox();
hour_test_reset_ledger();
$service->process_reminders();

hour_test_assert( 4 === count( $GLOBALS['hour_test']['emails'] ), 'with the course switch off only the four 24-hour reminders should be emailed' );
foreach ( $GLOBALS['hour_test']['emails'] as $email ) {
	hour_test_assert( ! str_contains( $email['subject'], 'Starting soon:' ), 'with the course switch off no email should use the hour-before subject' );
}
$soon_email_off = null;
foreach ( $GLOBALS['hour_test']['emails'] as $email ) {
	if ( str_contains( $email['subject'], 'Soon single' ) ) $soon_email_off = $email;
}
hour_test_assert(
	null !== $soon_email_off && 'Reminder: Session "Soon single" in "Hour course"' === $soon_email_off['subject'],
	'with the course switch off the 24-hour subject should be unchanged'
);
foreach ( $GLOBALS['hour_test']['pushes'] as $push ) {
	hour_test_assert( 'Session starting soon' !== $push['title'], 'with the course switch off no push should use the hour-before title' );
}
foreach ( $GLOBALS['hour_test']['in_app'] as $item ) {
	hour_test_assert( 'course_reminder' === $item['component_action'], 'with the course switch off every in-app item should keep the 24-hour action' );
}
foreach ( $GLOBALS['hour_test']['identity_calls'] as $call ) {
	hour_test_assert( 60 !== $call[3], 'with the course switch off no 60-minute delivery identity should be used' );
}
$updates_off = $wpdb->updates;
hour_test_assert( 5 === count( $updates_off ), 'with the course switch off reminder_sent should be marked for the five listed slots only' );

// --- Delivery with the course switch on adds one hour-before reminder. ---
$set_snapshot( 1, 1 );
hour_test_reset_outbox();
hour_test_reset_ledger();
$service->process_reminders();

hour_test_assert( 5 === count( $GLOBALS['hour_test']['emails'] ), 'with the course switch on exactly one extra email should be sent' );
$hour_email = null;
foreach ( $GLOBALS['hour_test']['emails'] as $email ) {
	if ( 'Starting soon: Session "Soon single" in "Hour course"' === $email['subject'] ) $hour_email = $email;
}
hour_test_assert( null !== $hour_email, 'the hour-before email should use the Starting soon subject' );
hour_test_assert( str_contains( $hour_email['content'], 'starts in about an hour' ), 'the hour-before email body should say the session starts in about an hour' );
hour_test_assert( str_contains( $hour_email['preheader'], 'starts in about an hour' ), 'the hour-before preheader should say the session starts in about an hour' );

$hour_pushes = array_values( array_filter( $GLOBALS['hour_test']['pushes'], static function ( $push ) {
	return 'Session starting soon' === $push['title'];
} ) );
hour_test_assert( 1 === count( $hour_pushes ), 'exactly one push should use the hour-before title' );
hour_test_assert( str_contains( $hour_pushes[0]['body'], 'starts in about an hour' ), 'the hour-before push body should say the session starts in about an hour' );

$hour_in_app = array_values( array_filter( $GLOBALS['hour_test']['in_app'], static function ( $item ) {
	return 'course_reminder_hour_before' === $item['component_action'];
} ) );
hour_test_assert( 1 === count( $hour_in_app ) && 201 === (int) $hour_in_app[0]['secondary_item_id'], 'exactly one in-app item should use the hour-before action for the soon session' );

$hour_identity_calls = array_values( array_filter( $GLOBALS['hour_test']['identity_calls'], static function ( $call ) {
	return 60 === $call[3];
} ) );
hour_test_assert( 1 === count( $hour_identity_calls ), 'exactly one delivery identity should use a 60-minute lead' );
hour_test_assert(
	'lms_session' === $hour_identity_calls[0][4]['kind'] && 201 === (int) $hour_identity_calls[0][4]['id'] && $soon_start === $hour_identity_calls[0][2],
	'the 60-minute identity should be for the soon single-slot session at its start'
);

// The hour-before loop must not touch reminder_sent: the marked slots are
// exactly the ones the 24-hour loop marked with the course switch off.
hour_test_assert( $updates_off === $wpdb->updates, 'reminder_sent marks should be identical with the course switch on, so the hour-before reminder adds none' );

// A second run in the same window sends nothing new on either lead.
hour_test_reset_outbox();
$service->process_reminders();
hour_test_assert(
	array() === $GLOBALS['hour_test']['emails'] && array() === $GLOBALS['hour_test']['pushes'] && array() === $GLOBALS['hour_test']['in_app'],
	'a second run should not resend the 24-hour or hour-before reminders'
);

// --- The 24-hour switch off sends nothing, even with hour-before on. ---
$set_snapshot( 0, 1 );
hour_test_assert(
	array() === IARF_LMS_Reminder_Service::due_hour_before_sessions( $base ),
	'with enable_reminders off in the snapshot no hour-before session should be due, even with hour_before_reminder on'
);
hour_test_assert(
	array() === IARF_LMS_Reminder_Service::due_sessions( $base ),
	'with enable_reminders off in the snapshot no 24-hour session should be due either'
);
hour_test_reset_outbox();
hour_test_reset_ledger();
$service->process_reminders();
hour_test_assert(
	array() === $GLOBALS['hour_test']['emails'] && array() === $GLOBALS['hour_test']['pushes'] && array() === $GLOBALS['hour_test']['in_app'],
	'with enable_reminders off in the snapshot process_reminders should send nothing on either lead'
);

// --- An old snapshot without the hour-before key means off. ---
$set_snapshot( 1, null );
hour_test_assert(
	array() === IARF_LMS_Reminder_Service::due_hour_before_sessions( $base ),
	'a snapshot without hour_before_reminder should select no hour-before session'
);
hour_test_assert(
	array( 201, 202, 211, 220 ) === array_map( static function ( $session ) { return (int) $session->id; }, IARF_LMS_Reminder_Service::due_sessions( $base ) ),
	'a snapshot without hour_before_reminder should leave the 24-hour selection unchanged'
);

echo "LMS hour-before reminder test passed.\n";
