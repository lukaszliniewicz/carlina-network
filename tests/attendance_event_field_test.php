<?php
/**
 * The reply switch of calendar events as the events routes take it. A request that does not send the switch leaves the
 * stored value alone, a new event starts without it, a value that is sent is stored as a boolean, and the sessions and
 * dates of a series take the value of the request. The public schema and the route policy request schemas carry it as a boolean.
 */
declare(strict_types=1);

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
		$datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
		if ( false === $datetime ) return gmdate( $format, 0 );
		$datetime->setTimezone( new DateTimeZone( 'Europe/Warsaw' ) );
		return $datetime->format( $format );
	}
}

$root              = dirname( __DIR__ );
$calendar_includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once __DIR__ . '/fixtures/calendar-multisession-database.php';

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $default;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		return false;
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		return true;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}
require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

final class Attendance_Field_Controller extends IARF_Cal_REST_Events_Controller {
	public function prepare_item_for_response( $item, $request ) {
		return new WP_REST_Response( (array) $item, 200 );
	}
}

$assertions = 0;
function attendance_field_assert( bool $condition, string $message ): void {
	global $assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	$assertions++;
}

function attendance_field_params( string $title, array $extra = array() ): array {
	return array_merge(
		array(
			'title'               => $title,
			'description'         => '<p>Body</p>',
			'start_date'          => '2027-03-10T10:00',
			'end_date'            => '2027-03-10T11:00',
			'event_timezone'      => 'UTC',
			'location_type'       => 'online',
			'online_link'         => 'https://example.test/meet',
			'organiser_type'      => 'community',
			'category_id'         => 7,
			'notification_policy' => array( 'announcements' => 'suppress', 'reminders' => 'suppress' ),
		),
		$extra
	);
}

/** The data of the events insert that wrote a title, as the database received it. */
function attendance_field_insert_data( string $title ): array {
	foreach ( $GLOBALS['wpdb']->write_log as $entry ) {
		if ( 'insert' === $entry[0] && 'wp_iarf_cal_events' === $entry[1] && $title === ( $entry[2]['title'] ?? '' ) ) {
			return $entry[2];
		}
	}
	return array();
}

/** The data of the last update of an event row, as the database received it. */
function attendance_field_last_update( int $event_id ): array {
	$found = array();
	foreach ( $GLOBALS['wpdb']->write_log as $entry ) {
		if ( 'update' === $entry[0] && 'wp_iarf_cal_events' === $entry[1] && (int) ( $entry[2]['id'] ?? 0 ) === $event_id ) {
			$found = $entry[3];
		}
	}
	return $found;
}

function attendance_field_row( int $event_id ): array {
	foreach ( $GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row ) {
		if ( $event_id === (int) $row['id'] ) {
			return $row;
		}
	}
	return array();
}

function attendance_field_rows_titled( string $title ): array {
	return array_values(
		array_filter(
			$GLOBALS['wpdb']->tables['wp_iarf_cal_events'],
			static function ( $row ) use ( $title ) {
				return $title === ( $row['title'] ?? '' );
			}
		)
	);
}

/** Finds the first array in a decoded inventory whose id is the route's id. */
function attendance_field_route( $node, string $route_id ) {
	if ( ! is_array( $node ) ) {
		return null;
	}
	if ( ( $node['id'] ?? null ) === $route_id && isset( $node['schema'] ) ) {
		return $node;
	}
	foreach ( $node as $child ) {
		$found = attendance_field_route( $child, $route_id );
		if ( null !== $found ) {
			return $found;
		}
	}
	return null;
}

$controller = ( new ReflectionClass( 'Attendance_Field_Controller' ) )->newInstanceWithoutConstructor();
$GLOBALS['calendar_save_can_edit'] = true;
calendar_save_reset();

// 1. The public schema describes the switch as a boolean that is read and written.
$schema = $controller->get_public_item_schema();
attendance_field_assert( 'boolean' === ( $schema['properties']['ask_attendance']['type'] ?? '' ), 'the public schema types ask_attendance as a boolean' );
attendance_field_assert( in_array( 'edit', $schema['properties']['ask_attendance']['context'] ?? array(), true ), 'the reply switch is part of the edit context' );

// 2. A new event that does not send the switch is written without it, so the column default (off) applies.
$controller->create_item( new Calendar_Save_Request( attendance_field_params( 'Plain event' ) ) );
attendance_field_assert( ! array_key_exists( 'ask_attendance', attendance_field_insert_data( 'Plain event' ) ), 'an event saved without the switch is inserted without the column' );
$plain = attendance_field_rows_titled( 'Plain event' );
attendance_field_assert( 1 === count( $plain ) && 0 === (int) $plain[0]['ask_attendance'], 'a new event without the switch is off' );

// 3. A new event that asks for replies stores the value as 1.
$asked_result = $controller->create_item( new Calendar_Save_Request( attendance_field_params( 'Asked event', array( 'ask_attendance' => true ) ) ) );
attendance_field_assert( ! is_wp_error( $asked_result ), 'an event with the switch on is created' );
$asked = attendance_field_rows_titled( 'Asked event' );
attendance_field_assert( 1 === count( $asked ) && 1 === (int) $asked[0]['ask_attendance'], 'the switch is stored as 1' );
$asked_id = (int) $asked[0]['id'];

// 4. The form's text value "false" is stored as 0.
$controller->create_item( new Calendar_Save_Request( attendance_field_params( 'Declined event', array( 'ask_attendance' => 'false' ) ) ) );
$declined = attendance_field_rows_titled( 'Declined event' );
attendance_field_assert( 1 === count( $declined ) && 0 === (int) $declined[0]['ask_attendance'], 'a text "false" is stored as 0' );

// 5. An older client saves the event again without the switch: the stored value stays, also when the date moves.
$retitled = $controller->update_item( new Calendar_Save_Request( array(
	'id'                  => $asked_id,
	'title'               => 'Asked event, retitled',
	'start_date'          => '2027-03-11T10:00',
	'end_date'            => '2027-03-11T11:00',
	'notification_policy' => array( 'announcements' => 'suppress', 'reminders' => 'suppress' ),
) ) );
attendance_field_assert( ! is_wp_error( $retitled ), 'the older client save succeeds' );
attendance_field_assert( ! array_key_exists( 'ask_attendance', attendance_field_last_update( $asked_id ) ), 'the update does not write the switch it was not sent' );
attendance_field_assert( 1 === (int) attendance_field_row( $asked_id )['ask_attendance'], 'an older client does not switch the replies off' );

// 6. The organiser switches the replies off and on again, and each save stores what it sent.
$controller->update_item( new Calendar_Save_Request( array( 'id' => $asked_id, 'ask_attendance' => false ) ) );
attendance_field_assert( 0 === (int) attendance_field_row( $asked_id )['ask_attendance'], 'a sent false switches the replies off' );
$controller->update_item( new Calendar_Save_Request( array( 'id' => $asked_id, 'ask_attendance' => true ) ) );
attendance_field_assert( 1 === (int) attendance_field_row( $asked_id )['ask_attendance'], 'a sent true switches the replies on again' );

// 7. Sessions of a multi-session event take the switch of their parent, as the other event settings do.
$multi = $controller->create_item( new Calendar_Save_Request( attendance_field_params(
	'Asked sessions',
	array(
		'has_sessions'        => 1,
		'ask_attendance'      => true,
		'sessions'            => array(
			array( 'title' => 'Session one', 'start_date' => '2027-03-10T10:00', 'end_date' => '2027-03-10T11:00' ),
			array( 'title' => 'Session two', 'start_date' => '2027-03-17T10:00', 'end_date' => '2027-03-17T11:00' ),
		),
	)
) ) );
attendance_field_assert( ! is_wp_error( $multi ), 'the multi-session event is created: ' . ( is_wp_error( $multi ) ? $multi->get_error_code() : '' ) );
$multi_rows = attendance_field_rows_titled( 'Asked sessions' );
attendance_field_assert( 1 === count( $multi_rows ) && 'parent' === $multi_rows[0]['event_type'] && 1 === (int) $multi_rows[0]['ask_attendance'], 'the parent event stores the switch' );
$session_rows = array_values( array_filter(
	$GLOBALS['wpdb']->tables['wp_iarf_cal_events'],
	static function ( $row ) use ( $multi_rows ) {
		return (int) $row['parent_id'] === (int) $multi_rows[0]['id'] && 'session' === $row['event_type'];
	}
) );
attendance_field_assert( 2 === count( $session_rows ), 'both sessions are stored' );
foreach ( $session_rows as $session ) {
	attendance_field_assert( 1 === (int) $session['ask_attendance'], 'each session carries the switch of the request' );
}

// 8. The dates of a recurring series carry the value too. They have a recurrence id, so they take no replies of their own.
$series = $controller->create_item( new Calendar_Save_Request( attendance_field_params(
	'Asked series',
	array(
		'start_date'             => '2027-06-02T10:00',
		'end_date'               => '2027-06-02T11:00',
		'is_recurring'           => 1,
		'recurrence_type'        => 'weekly',
		'recurrence_end_type'    => 'after_occurrences',
		'recurrence_occurrences' => 3,
		'status'                 => 'pending',
		'ask_attendance'         => true,
	)
) ) );
attendance_field_assert( ! is_wp_error( $series ), 'the recurring series is created: ' . ( is_wp_error( $series ) ? $series->get_error_code() : '' ) );
$series_rows = attendance_field_rows_titled( 'Asked series' );
attendance_field_assert( 3 === count( $series_rows ), 'three dates are stored for the series' );
foreach ( $series_rows as $date ) {
	attendance_field_assert( '' !== (string) ( $date['recurrence_id'] ?? '' ), 'each date keeps the recurrence id of its series' );
	attendance_field_assert( 1 === (int) $date['ask_attendance'], 'each date of the series carries the switch of the request' );
}

// 8b. Editing one date of that series without the switch saves that date on its own, and its switch stays as it was.
$one_date = (int) $series_rows[1]['id'];
$edited = $controller->update_item( new Calendar_Save_Request( array(
	'id'                  => $one_date,
	'title'               => 'Asked series, second date moved',
	'start_date'          => '2027-06-09T10:00',
	'end_date'            => '2027-06-09T11:00',
	'notification_policy' => array( 'announcements' => 'suppress', 'reminders' => 'suppress' ),
) ) );
attendance_field_assert( ! is_wp_error( $edited ), 'one date of a series is edited on its own: ' . ( is_wp_error( $edited ) ? $edited->get_error_code() : '' ) );
attendance_field_assert( 'Asked series, second date moved' === attendance_field_row( $one_date )['title'], 'the edited date takes the new title' );
attendance_field_assert( ! array_key_exists( 'ask_attendance', attendance_field_last_update( $one_date ) ), 'the single-date edit does not write the switch' );
attendance_field_assert( 1 === (int) attendance_field_row( $one_date )['ask_attendance'], 'the edited date keeps its switch' );

// 9. The two event write routes accept the switch as a boolean, in the JSON inventory and in its generated PHP twin.
$route_id_create = '1317d995529400c4ffba';
$route_id_update = 'eb786cc871b681fc8cb5';
$config          = $root . '/wp-content/plugins/iarf-network/config';
$json_inventory  = json_decode( (string) file_get_contents( $config . '/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/wp-content/plugins/iarf-network/' );
}
$php_inventory = require $config . '/route-policy-inventory.php';
foreach ( array( $route_id_create, $route_id_update ) as $route_id ) {
	$json_route = attendance_field_route( $json_inventory, $route_id );
	$php_route  = attendance_field_route( $php_inventory, $route_id );
	attendance_field_assert( null !== $json_route && null !== $php_route, "route {$route_id} is in both inventories" );
	attendance_field_assert( 'boolean' === ( $json_route['schema']['request']['ask_attendance']['type'] ?? '' ), "route {$route_id} takes ask_attendance as a boolean in the JSON" );
	attendance_field_assert( 'boolean' === ( $php_route['schema']['request']['ask_attendance']['type'] ?? '' ), "route {$route_id} takes ask_attendance as a boolean in the PHP twin" );
}

// 10. Each item of the personal calendar carries the gathering it stands for: a meeting or a private meeting, an event that
//     asks for replies, or null. The event rules are the contract's; the stand-in follows them.
require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}
if ( ! function_exists( 'iarf_plain_text_lines' ) ) {
	function iarf_plain_text_lines( $text ) {
		return (string) $text;
	}
}
$calendar_service = ( new ReflectionClass( 'IARF_Personal_Calendar_Service' ) )->newInstanceWithoutConstructor();
$build_item       = static function ( string $method, array $arguments ) use ( $calendar_service ) {
	$reflection = new ReflectionMethod( $calendar_service, $method );
	$reflection->setAccessible( true );
	return $reflection->invokeArgs( $calendar_service, $arguments );
};
$event_row        = static function ( array $overrides ) {
	return (object) array_merge(
		array(
			'id'               => 9,
			'title'            => 'Event',
			'description'      => '',
			'start_date'       => '2027-03-10 10:00:00',
			'end_date'         => '2027-03-10 11:00:00',
			'all_day'          => 0,
			'event_timezone'   => 'UTC',
			'location_detail'  => '',
			'category_name'    => 'Community',
			'working_group_id' => 0,
			'source_type'      => '',
			'source_id'        => 0,
			'source_sub_id'    => 0,
			'event_type'       => 'single',
			'parent_id'        => 0,
			'recurrence_id'    => null,
			'ask_attendance'   => 0,
		),
		$overrides
	);
};
$meeting_row      = (object) array(
	'id'               => 12,
	'group_id'         => 3,
	'title'            => 'Board',
	'description'      => '',
	'start_at'         => '2027-01-15 12:30:00',
	'duration_minutes' => 60,
	'timezone'         => 'UTC',
);
$private_row      = (object) array(
	'id'               => 4,
	'title'            => 'Mine',
	'description'      => '',
	'start_at'         => '2027-01-15 12:30:00',
	'duration_minutes' => 30,
	'timezone'         => 'UTC',
);

$asked_item = $build_item( 'calendar_event_item', array( $event_row( array( 'ask_attendance' => 1 ) ), false ) );
attendance_field_assert( array( 'kind' => 'event', 'id' => 9 ) === $asked_item['attendance'], 'an event that asks for replies is the gathering of its item' );
$plain_item = $build_item( 'calendar_event_item', array( $event_row( array() ), false ) );
attendance_field_assert( array_key_exists( 'attendance', $plain_item ) && null === $plain_item['attendance'], 'an event that does not ask has no attendance, and the key is there' );
$sourced_item = $build_item( 'calendar_event_item', array( $event_row( array( 'source_type' => 'iarf_meeting', 'source_id' => 5, 'ask_attendance' => 1 ) ), false ) );
attendance_field_assert( array( 'kind' => 'meeting', 'id' => 5 ) === $sourced_item['attendance'], 'an event published from a meeting stands for that meeting' );
$group_meeting = $build_item( 'meeting_item', array( $meeting_row ) );
attendance_field_assert( array( 'kind' => 'meeting', 'id' => 12 ) === $group_meeting['attendance'], 'a group meeting item stands for its meeting' );
$private_meeting = $build_item( 'personal_meeting_item', array( $private_row ) );
attendance_field_assert( array( 'kind' => 'private_meeting', 'id' => 4 ) === $private_meeting['attendance'], 'a private meeting item stands for the private meeting with its own kind' );
$own_item = $build_item( 'personal_event_item', array( array( 'id' => 3, 'title' => 'Dentist', 'starts_at' => '2027-03-10 10:00:00', 'ends_at' => '2027-03-10 11:00:00', 'timezone' => 'UTC', 'all_day' => false ) ) );
attendance_field_assert( is_array( $own_item ) && array_key_exists( 'attendance', $own_item ) && null === $own_item['attendance'], 'a personal event item has attendance null' );
$task_item = $build_item( 'task_deadline_item', array( array( 'id' => 'task:pandatask:abc123', 'title' => 'Report', 'due_at' => '2027-03-10 10:00:00', 'all_day' => false ) ) );
attendance_field_assert( is_array( $task_item ) && array_key_exists( 'attendance', $task_item ) && null === $task_item['attendance'], 'a task deadline item has attendance null' );

echo "Attendance event field test passed ({$assertions} assertions).\n";
