<?php
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function iarf_network_short_name(): string { return 'IARF'; }
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	private string $code;
	private string $message;
	public function __construct( string $code = '', string $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ?? '' ); }
function get_option( $name, $default = false ) {
	if ( 'iarf_cal_notifications_disabled' === $name ) return (bool) ( $GLOBALS['calendar_notifications_disabled'] ?? false );
	return $default;
}
function __( $text, $domain = null ): string { return (string) $text; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function _n( $single, $plural, $number, $domain = null ): string { return 1 === (int) $number ? (string) $single : (string) $plural; }
function iarf_ensure_resource_activity( array $activity ) {
	$GLOBALS['recording_activity_calls'][] = $activity;
	return 501;
}

final class IARF_Outbound_Email {
	public function __construct( array $message ) {}
}
final class IARF_Email_Delivery_Service {
	public static int $dispatch_calls = 0;
	public static function dispatch( $message ): bool { ++self::$dispatch_calls; return true; }
}

final class Quiet_Republish_DB {
	public string $prefix = 'wp_';
	public string $previous_payload = '';
	public array $queries = [];
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_var( $sql ) {
		$this->queries[] = (string) $sql;
		return str_contains( (string) $sql, 'SELECT payload' ) ? $this->previous_payload : null;
	}
	public function get_results( $sql, $output = null ) {
		$this->queries[] = (string) $sql;
		if ( str_contains( (string) $sql, 'free_library_item_versions' ) ) {
			return [ [
				'id' => 44,
				'author_id' => 8,
				'source_type' => 'youtube',
				'source_value' => 'abcdefghijk',
				'version_role' => 'main',
				'language_code' => 'en',
				'timeline_group' => 'original',
				'readiness_status' => 'ready',
				'playback_compatible' => 1,
				'file_type' => 'video/mp4',
				'original_filename' => 'recording.mp4',
			] ];
		}
		return [];
	}
}

final class IARF_LMS_Localization_Service {
	public static function normalize_language( $language ): string { return strtolower( trim( (string) $language ) ); }
}

final class IARF_Course_Service {
	public static int $sync_calls = 0;
	public static int $resync_calls = 0;
	public function sync_publication_activity( $course_id ) { ++self::$sync_calls; return true; }
	public function resync_publication_activity( $course_id ) { ++self::$resync_calls; return true; }
}

final class IARF_Cal_Database {
	public static array $events = [];
	public static array $subscriptions = [];
	public static array $notifications = [];
	public static array $lookups = [];
	public static array $subscription_reads = [];
	public static int $inserts = 0;
	public static int $updates = 0;
	public static function get_event( $event_id ) {
		self::$lookups[] = (int) $event_id;
		return self::$events[(int) $event_id] ?? null;
	}
	public static function reminder_notify_at( $start_utc, $lead_minutes ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( $start_utc . ' UTC' ) - (int) $lead_minutes * 60 );
	}
	public static function get_reminder_subscriptions_for_event( $event ) {
		self::$subscription_reads[] = (int) $event->id;
		return self::$subscriptions[(int) $event->id] ?? [];
	}
	public static function add_notification( $event_id, $email, $user_id, $notify_at, $type = 'individual', $remind_before = 0 ) {
		$key = implode( '|', [ (int) $event_id, (string) $email, (string) $type, (int) $remind_before ] );
		if ( isset( self::$notifications[$key] ) ) {
			self::$notifications[$key]['notify_at'] = (string) $notify_at;
			self::$notifications[$key]['user_id'] = (int) $user_id;
			++self::$updates;
			return 0;
		}
		self::$notifications[$key] = [
			'event_id' => (int) $event_id,
			'email' => (string) $email,
			'user_id' => (int) $user_id,
			'notify_at' => (string) $notify_at,
			'status' => 'pending',
			'type' => (string) $type,
			'remind_before' => (int) $remind_before,
		];
		++self::$inserts;
		return 1;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-notification-reminders.php';

final class IARF_Cal_Helpers { use IARF_Cal_Notification_Reminders_Trait; }

function quiet_republish_check( $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		exit( 1 );
	}
}

function quiet_republish_snapshot( int $course_id, array $policy, array $syllabus = [], array $media_tracks = [] ): array {
	return [
		'course' => [ 'id' => $course_id, 'title' => 'Quiet republish fixture' ],
		'publication_options' => [ 'notification_policy' => $policy ],
		'syllabus' => $syllabus,
		'media_tracks' => $media_tracks,
	];
}

function quiet_republish_revision( int $course_id, int $revision_id, array $snapshot ): object {
	$payload = (string) wp_json_encode( $snapshot );
	return (object) [
		'id' => $revision_id,
		'course_id' => $course_id,
		'payload' => $payload,
		'checksum' => hash( 'sha256', $payload ),
	];
}

function quiet_republish_run( IARF_LMS_Publication_Service $service, ?array $prior_snapshot, array $published, int $revision_id ): void {
	$GLOBALS['wpdb']->previous_payload = null === $prior_snapshot ? '' : (string) wp_json_encode( $prior_snapshot );
	$method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'sync_promotion_activities' );
	$method->invoke( $service, (object) [ 'id' => 77 ], quiet_republish_revision( 77, $revision_id, $published ) );
}

$GLOBALS['wpdb'] = new Quiet_Republish_DB();
$GLOBALS['recording_activity_calls'] = [];
$service = new IARF_LMS_Publication_Service();
$suppress_all = [ 'announcements' => 'suppress', 'reminders' => 'suppress' ];
$quiet = [ 'announcements' => 'suppress', 'reminders' => 'inherit' ];
$defaults = [ 'announcements' => 'default', 'reminders' => 'inherit' ];

// A quiet republish refreshes the existing course activity and emits no new recording activity.
$previous = quiet_republish_snapshot( 77, $suppress_all );
$published = quiet_republish_snapshot( 77, $suppress_all, [], [ [
	'entity_type' => 'syllabus',
	'entity_id' => 10,
	'role' => 'main',
	'readiness_status' => 'ready',
	'language_code' => 'en',
	'timeline_group' => 'original',
	'sources' => [ [ 'library_version_id' => 44, 'readiness_status' => 'ready' ] ],
] ] );
$recording_delta = $published['media_tracks'];
quiet_republish_run( $service, $previous, $published, 102 );
quiet_republish_check( 1 === IARF_Course_Service::$sync_calls && 0 === IARF_Course_Service::$resync_calls, 'Quiet republish did not refresh the existing course activity without creating a new one.' );
quiet_republish_check( [] === $GLOBALS['recording_activity_calls'], 'Quiet republish emitted a recording activity.' );

// One eligible published event is reconciled, duplicate IDs collapse, and the real reminder trait upserts a pending row on replay.
$event = static function ( int $id, int $source_id, string $status = 'approved', int $working_group_id = 0, string $start_date = '2099-01-01 12:00:00' ): object {
	return (object) [
		'id' => $id,
		'status' => $status,
		'source_type' => 'iarf_lms',
		'source_id' => $source_id,
		'parent_id' => 0,
		'event_type' => 'single',
		'working_group_id' => $working_group_id,
		'category_id' => 9,
		'start_date' => $start_date,
		'event_timezone' => 'UTC',
	];
};
IARF_Cal_Database::$events = [
	101 => $event( 101, 77 ),
	104 => $event( 104, 88 ),
	105 => $event( 105, 77, 'pending' ),
	106 => $event( 106, 77, 'approved', 42 ),
	107 => $event( 107, 77 ),
	108 => $event( 108, 77, 'approved', 0, '2000-01-01 12:00:00' ),
];
$subscription = (object) [ 'email' => 'subscriber@example.test', 'user_id' => 23, 'timezone' => 'UTC', 'remind_before' => 60 ];
foreach ( [ 101, 106, 107, 108 ] as $event_id ) IARF_Cal_Database::$subscriptions[$event_id] = [ $subscription ];
$transition_rows = [
	[ 'id' => 1, 'parent_id' => 0, 'publish_to_calendar' => 1, 'calendar_event_id' => 101 ],
	[ 'id' => 2, 'parent_id' => '0', 'publish_to_calendar' => true, 'calendar_event_id' => 101 ],
	[ 'id' => 3, 'parent_id' => 1, 'publish_to_calendar' => 1, 'calendar_event_id' => 102 ],
	[ 'id' => 4, 'parent_id' => 0, 'publish_to_calendar' => 0, 'calendar_event_id' => 103 ],
	[ 'id' => 5, 'parent_id' => 0, 'publish_to_calendar' => 1, 'calendar_event_id' => 104 ],
	[ 'id' => 6, 'parent_id' => 0, 'publish_to_calendar' => 1, 'calendar_event_id' => 105 ],
	[ 'id' => 7, 'parent_id' => 0, 'publish_to_calendar' => 1, 'calendar_event_id' => 106 ],
	[ 'id' => 9, 'parent_id' => 0, 'publish_to_calendar' => 1, 'calendar_event_id' => 108 ],
];
$previous = quiet_republish_snapshot( 77, $suppress_all, $transition_rows );
$published = quiet_republish_snapshot( 77, $quiet, $transition_rows );
quiet_republish_run( $service, $previous, $published, 103 );
quiet_republish_run( $service, $previous, $published, 103 );
quiet_republish_check( [ 101, 104, 105, 106, 108, 101, 104, 105, 106, 108 ] === IARF_Cal_Database::$lookups, 'Calendar lookups did not filter top-level published IDs, de-duplicate repeats, or preserve event identity checks.' );
quiet_republish_check( 1 === count( IARF_Cal_Database::$notifications ) && 1 === IARF_Cal_Database::$inserts && 1 === IARF_Cal_Database::$updates, 'Reminder replay duplicated or failed to update the existing pending row.' );
quiet_republish_check( 101 === (int) ( array_values( IARF_Cal_Database::$notifications )[0]['event_id'] ?? 0 ), 'The eligible subscriber reminder was not associated with its Calendar event.' );
quiet_republish_check( 0 === count( $GLOBALS['recording_activity_calls'] ), 'Quiet suppress-to-inherit transition emitted a recording announcement.' );

// Global disable remains enforced by the Calendar helper, while the policy transition can safely replay later.
IARF_Cal_Database::$events = [ 107 => $event( 107, 77 ) ];
IARF_Cal_Database::$subscriptions = [ 107 => [ $subscription ] ];
IARF_Cal_Database::$notifications = [];
IARF_Cal_Database::$inserts = 0;
$GLOBALS['calendar_notifications_disabled'] = true;
$single_event = [ [ 'id' => 1, 'parent_id' => 0, 'publish_to_calendar' => 1, 'calendar_event_id' => 107 ] ];
quiet_republish_run( $service, quiet_republish_snapshot( 77, $suppress_all, $single_event ), quiet_republish_snapshot( 77, $quiet, $single_event ), 104 );
quiet_republish_check( [] === IARF_Cal_Database::$notifications, 'Calendar global disable was bypassed by publication reconciliation.' );
$GLOBALS['calendar_notifications_disabled'] = false;

// Suppression that remains active and a first default publication do not queue reminders.
IARF_Cal_Database::$lookups = [];
IARF_Cal_Database::$notifications = [];
IARF_Cal_Database::$inserts = 0;
quiet_republish_run( $service, quiet_republish_snapshot( 77, $suppress_all, $single_event ), quiet_republish_snapshot( 77, $suppress_all, $single_event ), 105 );
quiet_republish_run( $service, null, quiet_republish_snapshot( 77, $defaults, $single_event ), 106 );
quiet_republish_check( [] === IARF_Cal_Database::$lookups && [] === IARF_Cal_Database::$notifications, 'Remaining suppression or first default publication queued a reminder.' );
quiet_republish_check( 1 === IARF_Course_Service::$resync_calls, 'First default publication no longer creates the legacy course publication activity.' );

// Existing legacy eligibility remains: a later announced recording delta is still emitted.
$legacy_previous = quiet_republish_snapshot( 77, $defaults );
$legacy_current = quiet_republish_snapshot( 77, $defaults, [], $recording_delta );
quiet_republish_run( $service, $legacy_previous, $legacy_current, 107 );
quiet_republish_check( 1 === count( $GLOBALS['recording_activity_calls'] ), 'Default announcement policy stopped emitting a new recording activity.' );
quiet_republish_check( 0 === IARF_Email_Delivery_Service::$dispatch_calls, 'Publication reconciliation sent an outbound email instead of queuing reminders.' );

echo "LMS publication quiet republish test passed.\n";
