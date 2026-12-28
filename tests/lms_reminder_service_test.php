<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

final class IARF_Test_WP_Error {
	public $code;

	public function __construct( $code ) {
		$this->code = $code;
	}
}

function is_wp_error( $value ) {
	return $value instanceof IARF_Test_WP_Error;
}

function iarf_test_callback_key( $callback ) {
	if ( is_array( $callback ) ) return ( is_object( $callback[0] ) ? spl_object_hash( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
	return is_string( $callback ) ? $callback : spl_object_hash( $callback );
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$key = iarf_test_callback_key( $callback );
	$GLOBALS['iarf_test_hooks']['filters'][$hook][$priority][$key] = array( $callback, (int) $accepted_args );
	return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$key = iarf_test_callback_key( $callback );
	$GLOBALS['iarf_test_hooks']['actions'][$hook][$priority][$key] = array( $callback, (int) $accepted_args );
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	$priorities = $GLOBALS['iarf_test_hooks']['filters'][$hook] ?? array();
	ksort( $priorities );
	foreach ( $priorities as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$call_args = array_slice( array_merge( array( $value ), $args ), 0, $entry[1] );
			$value = call_user_func_array( $entry[0], $call_args );
		}
	}
	return $value;
}

function wp_get_schedules() {
	return apply_filters( 'cron_schedules', array(
		'hourly' => array( 'interval' => 3600, 'display' => 'Once Hourly' ),
	) );
}

function wp_get_scheduled_event( $hook, $args = array(), $timestamp = '' ) {
	$matches = array_values( array_filter( $GLOBALS['iarf_test_cron_events'], static function ( $event ) use ( $hook, $args, $timestamp ) {
		return $event['hook'] === $hook
			&& $event['args'] === $args
			&& ( '' === $timestamp || (int) $event['timestamp'] === (int) $timestamp );
	} ) );
	if ( empty( $matches ) ) return false;
	usort( $matches, static function ( $left, $right ) {
		return $left['timestamp'] <=> $right['timestamp'];
	} );
	$event = $matches[0];
	return (object) array(
		'hook'     => $event['hook'],
		'timestamp'=> (int) $event['timestamp'],
		'schedule' => $event['schedule'],
		'args'     => $event['args'],
		'interval' => (int) $event['interval'],
	);
}

function wp_clear_scheduled_hook( $hook, $args = array(), $wp_error = false ) {
	if ( ! empty( $GLOBALS['iarf_test_clear_failure'] ) ) return false;
	$before = count( $GLOBALS['iarf_test_cron_events'] );
	$GLOBALS['iarf_test_cron_events'] = array_values( array_filter( $GLOBALS['iarf_test_cron_events'], static function ( $event ) use ( $hook, $args ) {
		return $event['hook'] !== $hook || $event['args'] !== $args;
	} ) );
	return $before - count( $GLOBALS['iarf_test_cron_events'] );
}

function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array(), $wp_error = false ) {
	if ( 'error' === $GLOBALS['iarf_test_schedule_failure'] ) return new IARF_Test_WP_Error( 'schedule_failed' );
	if ( 'false' === $GLOBALS['iarf_test_schedule_failure'] ) return false;
	$schedules = wp_get_schedules();
	if ( ! isset( $schedules[$recurrence]['interval'] ) ) return new IARF_Test_WP_Error( 'invalid_schedule' );
	$GLOBALS['iarf_test_cron_events'][] = array(
		'hook'      => $hook,
		'timestamp' => (int) $timestamp,
		'schedule'  => $recurrence,
		'args'      => $args,
		'interval'  => (int) $schedules[$recurrence]['interval'],
	);
	return true;
}

function iarf_reminder_is_suppressed_by_recovery( $notify_at ) {
	$cutoff = (int) ( $GLOBALS['iarf_test_recovery_cutoff'] ?? 0 );
	$notify_timestamp = strtotime( $notify_at . ' UTC' );
	return $cutoff > 0 && false !== $notify_timestamp && $notify_timestamp <= $cutoff;
}

function iarf_calendar_timed_delivery_identity( $kind, $id, $start_at, $lead_minutes ) {
	$source = apply_filters( 'iarf_calendar_timed_delivery_source', array( 'kind' => $kind, 'id' => (int) $id ), $start_at );
	$GLOBALS['iarf_test_identity_calls'][] = array( $kind, (int) $id, $start_at, (int) $lead_minutes, $source );
	$start = new DateTimeImmutable( (string) $start_at, new DateTimeZone( 'UTC' ) );
	$canonical_start = $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	return array(
		'source_type' => (string) ( $source['kind'] ?? '' ),
		'source_id'   => (int) ( $source['id'] ?? 0 ),
		'delivery_key'=> hash( 'sha256', serialize( array( $source['kind'] ?? '', (int) ( $source['id'] ?? 0 ), $canonical_start, (int) $lead_minutes ) ) ),
	);
}

function iarf_test_delivery_key( $source_type, $source_id, $user_id, $channel ) {
	return serialize( array( (string) $source_type, (int) $source_id, (int) $user_id, (string) $channel ) );
}

function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $user_id, $channel, $maximum = 5 ) {
	$key = iarf_test_delivery_key( $source_type, $source_id, $user_id, $channel );
	return (int) ( $GLOBALS['iarf_test_delivery_state'][$key]['failed_attempts'] ?? 0 ) >= (int) $maximum;
}

function iarf_notification_deliver_once( $source_type, $source_id, $user_id, $channel, $delivery ) {
	$key = iarf_test_delivery_key( $source_type, $source_id, $user_id, $channel );
	++$GLOBALS['iarf_test_delivery_calls'];
	if ( 'sent' === ( $GLOBALS['iarf_test_delivery_state'][$key]['status'] ?? '' ) ) return true;
	$result = (bool) call_user_func( $delivery );
	if ( $result ) {
		$GLOBALS['iarf_test_delivery_state'][$key]['status'] = 'sent';
	} else {
		$GLOBALS['iarf_test_delivery_state'][$key]['failed_attempts'] = (int) ( $GLOBALS['iarf_test_delivery_state'][$key]['failed_attempts'] ?? 0 ) + 1;
	}
	return $result;
}

final class IARF_Events_Repository {
	public static function event_source( $event_id ) {
		return $GLOBALS['wpdb']->calendar_events[(int) $event_id] ?? null;
	}
}

final class IARF_Test_WPDB {
	public $prefix = 'wp_';
	public $courses = array();
	public $revisions = array();
	public $syllabus = array();
	public $calendar_events = array();
	public $updates = array();
	public $prepared_queries = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
		$this->prepared_queries[] = $query;
		$index = 0;
		return preg_replace_callback( '/%([dsif])/', function ( $match ) use ( &$index, $args ) {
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
			$revision_id = (int) ( $course['published_revision_id'] ?? 0 );
			$revision = $this->revisions[$revision_id] ?? null;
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
		if ( preg_match( '/FROM `?wp_iarf_cal_events`? WHERE id\s*=\s*(\d+)/i', $query, $match ) ) {
			$event = $this->calendar_events[(int) $match[1]] ?? null;
			return $event ? (object) $event : null;
		}
		return null;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->updates[] = array( $table, $data, $where, $format, $where_format );
		return 1;
	}
}

function iarf_reminder_test_assert( $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS reminder service test failed: {$message}\n" );
		exit( 1 );
	}
}

function iarf_reminder_test_session( $id, $parent_id, $start_date, $title, $reminder_sent = 0 ) {
	return array(
		'id'            => (int) $id,
		'parent_id'     => (int) $parent_id,
		'start_date'    => $start_date,
		'title'         => (string) $title,
		'reminder_sent' => (int) $reminder_sent,
	);
}

function iarf_reminder_test_add_course( IARF_Test_WPDB $wpdb, $id, $status, $revision_id, $current_enabled, array $snapshot, $revision_state = 'published' ) {
	$wpdb->courses[(int) $id] = array(
		'id'                   => (int) $id,
		'status'               => $status,
		'published_revision_id'=> (int) $revision_id,
		'enable_reminders'     => (int) $current_enabled,
	);
	if ( $revision_id > 0 ) {
		$wpdb->revisions[(int) $revision_id] = array(
			'revision_state' => $revision_state,
			'payload'        => json_encode( $snapshot ),
		);
	}
}

$GLOBALS['iarf_test_hooks'] = array( 'filters' => array(), 'actions' => array() );
$GLOBALS['iarf_test_cron_events'] = array();
$GLOBALS['iarf_test_schedule_failure'] = '';
$GLOBALS['iarf_test_clear_failure'] = false;
$GLOBALS['iarf_test_recovery_cutoff'] = 0;
$GLOBALS['iarf_test_identity_calls'] = array();
$GLOBALS['iarf_test_delivery_state'] = array();
$GLOBALS['iarf_test_delivery_calls'] = 0;

if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-reminder-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php';

IARF_LMS_Reminder_Service::register_hooks();
IARF_LMS_Reminder_Service::register_hooks();
iarf_reminder_test_assert(
	1 === count( $GLOBALS['iarf_test_hooks']['filters']['iarf_calendar_timed_delivery_source'][10] ?? array() ),
	'repeated hook registration should not duplicate the source normalizer'
);
iarf_reminder_test_assert(
	300 === IARF_LMS_Reminder_Service::cron_schedules( array() )['iarf_lms_reminders_five_minutes']['interval'],
	'the recurring schedule must run every 300 seconds'
);

$GLOBALS['iarf_test_cron_events'] = array();
iarf_reminder_test_assert( true === IARF_LMS_Reminder_Service::ensure_schedule(), 'a missing reminder event should be restored' );
iarf_reminder_test_assert( 1 === count( $GLOBALS['iarf_test_cron_events'] ), 'a restored reminder event should be unique' );
$first_event = $GLOBALS['iarf_test_cron_events'][0];
iarf_reminder_test_assert( 'iarf_lms_reminders_five_minutes' === $first_event['schedule'] && 300 === $first_event['interval'], 'the restored event should use the five-minute recurrence' );
iarf_reminder_test_assert( 0 === $first_event['timestamp'] % 300 && $first_event['timestamp'] >= time() && $first_event['timestamp'] <= time() + 300, 'the restored event should begin at the next five-minute boundary' );
iarf_reminder_test_assert( true === IARF_LMS_Reminder_Service::ensure_schedule(), 'repeating schedule setup should succeed' );
iarf_reminder_test_assert( 1 === count( $GLOBALS['iarf_test_cron_events'] ) && $first_event['timestamp'] === $GLOBALS['iarf_test_cron_events'][0]['timestamp'], 'repeated setup should preserve the one existing event' );

$GLOBALS['iarf_test_cron_events'] = array( array(
	'hook'      => 'iarf_lms_check_reminders',
	'timestamp' => time() + 3600,
	'schedule'  => 'hourly',
	'args'      => array(),
	'interval'  => 3600,
) );
iarf_reminder_test_assert( true === IARF_LMS_Reminder_Service::ensure_schedule(), 'a legacy hourly event should be replaced' );
iarf_reminder_test_assert( 1 === count( $GLOBALS['iarf_test_cron_events'] ) && 300 === $GLOBALS['iarf_test_cron_events'][0]['interval'], 'legacy migration should leave one five-minute event' );

$GLOBALS['iarf_test_cron_events'] = array();
$GLOBALS['iarf_test_schedule_failure'] = 'error';
iarf_reminder_test_assert( false === IARF_LMS_Reminder_Service::ensure_schedule(), 'a WP_Error scheduling failure should be returned as failure' );
iarf_reminder_test_assert( empty( $GLOBALS['iarf_test_cron_events'] ), 'a failed scheduling attempt should not create an event' );
$GLOBALS['iarf_test_schedule_failure'] = 'false';
iarf_reminder_test_assert( false === IARF_LMS_Reminder_Service::ensure_schedule(), 'a false scheduling failure should be returned as failure' );
$GLOBALS['iarf_test_schedule_failure'] = '';

$now = ( new DateTimeImmutable( '2026-10-23 10:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$utc = static function ( $timestamp ) {
	return gmdate( 'Y-m-d H:i:s', $timestamp );
};
$slot_one = $utc( $now + 2 * 3600 );
$slot_two = $utc( $now + 4 * 3600 );
$boundary = $utc( $now + DAY_IN_SECONDS );
$published_syllabus = array(
	iarf_reminder_test_session( 151, 0, $utc( $now + 3600 ), 'Container row' ),
	iarf_reminder_test_session( 152, 151, $slot_one, 'Published first slot', 1 ),
	iarf_reminder_test_session( 153, 151, $slot_two, 'Published second slot' ),
	iarf_reminder_test_session( 154, 0, null, 'Null date' ),
	iarf_reminder_test_session( 155, 0, 'not-a-date', 'Invalid date' ),
	iarf_reminder_test_session( 156, 999, $utc( $now + 3 * 3600 ), 'Orphan child' ),
	iarf_reminder_test_session( 157, 0, $utc( $now ), 'At current instant' ),
	iarf_reminder_test_session( 158, 0, $boundary, 'At 24-hour boundary' ),
	iarf_reminder_test_session( 159, 0, $utc( $now + DAY_IN_SECONDS + 1 ), 'Beyond 24-hour boundary' ),
	iarf_reminder_test_session( 160, 0, $utc( $now - 1 ), 'Past session' ),
);
$published_snapshot = array(
	'course' => array(
		'title'           => 'Published course title',
		'timezone'        => 'Europe/Warsaw',
		'image_url'       => 'published-image',
		'instructor_id'   => 77,
		'enable_reminders'=> 1,
	),
	'syllabus' => $published_syllabus,
	'publication_options' => array( 'notification_policy' => array( 'reminders' => 'inherit' ) ),
);
$wpdb = new IARF_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
iarf_reminder_test_add_course( $wpdb, 77, 'published', 73, 1, $published_snapshot );
iarf_reminder_test_add_course( $wpdb, 88, 'draft', 81, 1, array_merge( $published_snapshot, array( 'syllabus' => array( iarf_reminder_test_session( 880, 0, $slot_one, 'Unpublished course row' ) ) ) ) );
iarf_reminder_test_add_course( $wpdb, 89, 'published', 82, 0, array_merge( $published_snapshot, array( 'syllabus' => array( iarf_reminder_test_session( 890, 0, $slot_one, 'Current reminder setting off' ) ) ) ) );
$snapshot_disabled = $published_snapshot;
$snapshot_disabled['course']['enable_reminders'] = 0;
$snapshot_disabled['syllabus'] = array( iarf_reminder_test_session( 900, 0, $slot_one, 'Published snapshot setting off' ) );
iarf_reminder_test_add_course( $wpdb, 90, 'published', 83, 1, $snapshot_disabled );
$snapshot_suppressed = $published_snapshot;
$snapshot_suppressed['publication_options']['notification_policy']['reminders'] = 'suppress';
$snapshot_suppressed['syllabus'] = array( iarf_reminder_test_session( 910, 0, $slot_one, 'Published policy suppressed' ) );
iarf_reminder_test_add_course( $wpdb, 91, 'published', 84, 1, $snapshot_suppressed );
iarf_reminder_test_add_course( $wpdb, 92, 'published', 0, 1, $published_snapshot );

// Current draft timing and titles intentionally differ from the published snapshot.
foreach ( array( 152, 153 ) as $session_id ) {
	$wpdb->syllabus[$session_id] = array( 'course_id' => 77, 'start_date' => $utc( $now + 20 * DAY_IN_SECONDS ), 'title' => 'Mutable draft title' );
}
$wpdb->syllabus[158] = array( 'course_id' => 77, 'start_date' => $utc( $now + 30 * DAY_IN_SECONDS ), 'title' => 'Mutable boundary title' );
$wpdb->calendar_events[1275] = array( 'source_type' => 'iarf_lms', 'source_id' => 77, 'source_sub_id' => 151 );
$wpdb->calendar_events[1276] = array( 'source_type' => 'iarf_lms', 'source_id' => 77, 'source_sub_id' => 151 );
$wpdb->calendar_events[1277] = array( 'source_type' => 'external', 'source_id' => 999, 'source_sub_id' => 0 );
$wpdb->calendar_events[1278] = array( 'source_type' => 'iarf_lms', 'source_id' => 77, 'source_sub_id' => 152 );
$wpdb->calendar_events[1279] = array( 'source_type' => 'iarf_lms', 'source_id' => 77, 'source_sub_id' => 152 );
$wpdb->syllabus[880] = array( 'course_id' => 88, 'start_date' => $slot_one, 'title' => 'Unpublished current row' );

$due = IARF_LMS_Reminder_Service::due_sessions( $now );
$due_by_id = array();
foreach ( $due as $session ) $due_by_id[(int) $session->id] = $session;
iarf_reminder_test_assert( array( 152, 158 ) === array_keys( $due_by_id ), 'only published leaves inside the strict 24-hour window should be selected, with a repeated session due once at its first slot' );
iarf_reminder_test_assert( array( 152, 153 ) === array_map( static function ( $row ) { return (int) $row['id']; }, $due_by_id[152]->occurrences ), 'a repeated session reminder should carry every grouped slot in start order' );
iarf_reminder_test_assert( is_array( $due_by_id[152]->series ) && 151 === (int) $due_by_id[152]->series['id'] && 'Container row' === $due_by_id[152]->series['title'], 'a repeated session reminder should carry its published parent session' );
iarf_reminder_test_assert( array( 158 ) === array_map( static function ( $row ) { return (int) $row['id']; }, $due_by_id[158]->occurrences ) && null === $due_by_id[158]->series, 'a standalone session should remain its own single slot' );
iarf_reminder_test_assert( 'Published first slot' === $due_by_id[152]->title && $slot_one === $due_by_id[152]->start_date, 'selection should use the published title and date rather than changed draft values' );
iarf_reminder_test_assert( 'Published course title' === $due_by_id[152]->course_title && 'Europe/Warsaw' === $due_by_id[152]->course_timezone && 'published-image' === $due_by_id[152]->course_image && 77 === $due_by_id[152]->instructor_id, 'course metadata should come from the published snapshot' );
iarf_reminder_test_assert( 'lms_session' === $due_by_id[152]->reminder_source_kind && 151 === $due_by_id[152]->reminder_source_id, 'a published series leaf should use its stable parent tuple' );

$GLOBALS['iarf_test_recovery_cutoff'] = $now - ( 21 * 3600 );
$recovery_due = IARF_LMS_Reminder_Service::due_sessions( $now );
$recovery_ids = array_map( static function ( $session ) { return (int) $session->id; }, $recovery_due );
iarf_reminder_test_assert( array( 158 ) === $recovery_ids, 'the recovery cutoff should suppress a repeated session by its first slot and permit a later reminder' );
$GLOBALS['iarf_test_recovery_cutoff'] = 0;

$personal_one = IARF_LMS_Reminder_Service::canonical_delivery_source( array( 'kind' => 'course_session', 'id' => 152 ), $slot_one );
$calendar_one = IARF_LMS_Reminder_Service::canonical_delivery_source( array( 'kind' => 'event', 'id' => 1275 ), $slot_one );
$lms_one = array( 'kind' => 'lms_session', 'id' => 151 );
iarf_reminder_test_assert( $personal_one === $lms_one && $calendar_one === $lms_one, 'personal-calendar, Calendar, and LMS reminder origins should share the same published occurrence tuple' );
$identity_lms_one = iarf_calendar_timed_delivery_identity( 'lms_session', 151, $slot_one, 1440 );
$identity_personal_one = iarf_calendar_timed_delivery_identity( 'course_session', 152, $slot_one, 1440 );
$identity_calendar_one = iarf_calendar_timed_delivery_identity( 'event', 1275, $slot_one, 1440 );
iarf_reminder_test_assert( $identity_lms_one['delivery_key'] === $identity_personal_one['delivery_key'] && $identity_lms_one['delivery_key'] === $identity_calendar_one['delivery_key'], 'all three published occurrence origins should produce one timed-delivery identity' );

$personal_two_identity = iarf_calendar_timed_delivery_identity( 'course_session', 153, $slot_two, 1440 );
$calendar_two = IARF_LMS_Reminder_Service::canonical_delivery_source( array( 'kind' => 'event', 'id' => 1276 ), $slot_two );
iarf_reminder_test_assert( $calendar_two === $lms_one, 'a Calendar child carrying its published parent scope should normalize to the series tuple' );
iarf_reminder_test_assert( $personal_two_identity['delivery_key'] !== iarf_calendar_timed_delivery_identity( 'course_session', 152, $slot_one, 1440 )['delivery_key'], 'different slots in one series should retain distinct start-based delivery keys' );
iarf_reminder_test_assert( $lms_one === IARF_LMS_Reminder_Service::canonical_delivery_source( array( 'kind' => 'event', 'id' => 1279 ), $slot_one ), 'an exact published leaf scope should remain compatible with parent-scoped Calendar projections' );

$unrelated_source = array( 'kind' => 'event', 'id' => 1277, 'extra' => 'preserved' );
iarf_reminder_test_assert( $unrelated_source === IARF_LMS_Reminder_Service::canonical_delivery_source( $unrelated_source, $slot_one ), 'non-LMS Calendar identities should be preserved' );
$draft_source = array( 'kind' => 'course_session', 'id' => 880 );
iarf_reminder_test_assert( $draft_source === IARF_LMS_Reminder_Service::canonical_delivery_source( $draft_source, $slot_one ), 'unpublished course sessions should not be canonicalized' );

// Exercise only the delivery guard; callbacks are in-memory and never send.
$notification_service = new IARF_LMS_Notification_Service();
$delivery_guard = new ReflectionMethod( 'IARF_LMS_Notification_Service', 'deliver_reminder_once' );
$delivery_guard->setAccessible( true );
$failed_callback = static function () { return false; };
for ( $attempt = 0; $attempt < 5; ++$attempt ) {
	$attempt_result = $delivery_guard->invoke( $notification_service, 'lms_session', 151, 42, 'push', $failed_callback );
	iarf_reminder_test_assert( false === $attempt_result, 'failed reminder attempts should remain failed in the shared ledger' );
}
iarf_reminder_test_assert( false === $delivery_guard->invoke( $notification_service, 'lms_session', 151, 42, 'push', $failed_callback ), 'a sixth attempt should stop after five recorded failures' );
iarf_reminder_test_assert( 5 === $GLOBALS['iarf_test_delivery_calls'], 'an exhausted channel should not call the shared delivery ledger again' );
$success_callback_calls = 0;
$success_callback = static function () use ( &$success_callback_calls ) {
	++$success_callback_calls;
	return true;
};
iarf_reminder_test_assert( true === $delivery_guard->invoke( $notification_service, 'lms_session', 151, 42, 'in_app', $success_callback ), 'a different channel should keep its independent delivery state' );
iarf_reminder_test_assert( true === $delivery_guard->invoke( $notification_service, 'lms_session', 151, 42, 'in_app', $success_callback ), 'successful reminder delivery should remain idempotent in the shared ledger' );
iarf_reminder_test_assert( 1 === $success_callback_calls, 'a delivered channel should not call its transport a second time' );
iarf_reminder_test_assert( 7 === $GLOBALS['iarf_test_delivery_calls'], 'the successful channel should use the existing ledger while the exhausted one remains blocked' );

iarf_reminder_test_assert( ! empty( $wpdb->prepared_queries ), 'database reads should use prepared statements' );

// Grouping of repeated-session slots (time-zone alternatives) into one reminder.
$group_ids = static function ( array $groups ) {
	return array_map( static function ( array $group ) {
		return array_map( static function ( $row ) { return (int) $row['id']; }, $group );
	}, $groups );
};
$hour = 3600;
$span_rows = array(
	iarf_reminder_test_session( 404, 400, $utc( $now + 3 * $hour + 2 * DAY_IN_SECONDS + 1 ), 'Beyond the span' ),
	iarf_reminder_test_session( 403, 400, $utc( $now + 3 * $hour + 2 * DAY_IN_SECONDS ), 'At the span' ),
	iarf_reminder_test_session( 402, 400, $utc( $now + 3 * $hour ), 'Same start, higher ID' ),
	iarf_reminder_test_session( 401, 400, $utc( $now + 3 * $hour ), 'Same start, lower ID' ),
	iarf_reminder_test_session( 405, 400, 'not-a-date', 'Undated' ),
);
iarf_reminder_test_assert(
	array( array( 401, 402, 403 ), array( 404 ) ) === $group_ids( IARF_LMS_Reminder_Service::occurrence_groups( $span_rows ) ),
	'slots within 48 hours of the first slot should share one group and a later slot should open the next group'
);
iarf_reminder_test_assert( array() === IARF_LMS_Reminder_Service::occurrence_groups( array() ), 'a session without dated slots should have no reminder groups' );

$wpdb = new IARF_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$repeated_snapshot = $published_snapshot;
$repeated_snapshot['syllabus'] = array(
	iarf_reminder_test_session( 500, 0, null, 'Started series' ),
	iarf_reminder_test_session( 501, 500, $utc( $now - $hour ), 'Started first slot' ),
	iarf_reminder_test_session( 502, 500, $utc( $now + 5 * $hour ), 'Upcoming second slot' ),
	iarf_reminder_test_session( 510, 0, null, 'Spread series' ),
	iarf_reminder_test_session( 511, 510, $utc( $now + 3 * $hour ), 'Spread first slot' ),
	iarf_reminder_test_session( 512, 510, $utc( $now + 30 * $hour ), 'Spread second slot' ),
	iarf_reminder_test_session( 513, 510, $utc( $now + 3 * $hour + 2 * DAY_IN_SECONDS + 60 ), 'Spread encore' ),
);
iarf_reminder_test_add_course( $wpdb, 93, 'published', 85, 1, $repeated_snapshot );
$repeated_due = IARF_LMS_Reminder_Service::due_sessions( $now );
iarf_reminder_test_assert(
	array( 511 ) === array_map( static function ( $session ) { return (int) $session->id; }, $repeated_due ),
	'a slot after a started first slot should not be re-anchored, and a slot outside the window should not be due on its own'
);
iarf_reminder_test_assert( array( 511, 512 ) === array_map( static function ( $row ) { return (int) $row['id']; }, $repeated_due[0]->occurrences ), 'every slot in the group should be listed, including one beyond the first 24 hours' );
iarf_reminder_test_assert( 510 === $repeated_due[0]->reminder_source_id && 'lms_session' === $repeated_due[0]->reminder_source_kind, 'a grouped reminder should keep the stable parent source' );
$encore_due = IARF_LMS_Reminder_Service::due_sessions( $now + 3 * $hour + 2 * DAY_IN_SECONDS + 60 - 23 * $hour );
iarf_reminder_test_assert(
	array( 513 ) === array_map( static function ( $session ) { return (int) $session->id; }, $encore_due )
		&& array( 513 ) === array_map( static function ( $row ) { return (int) $row['id']; }, $encore_due[0]->occurrences ),
	'a slot beyond the grouping span should receive its own reminder'
);

echo "LMS reminder service test passed.\n";
