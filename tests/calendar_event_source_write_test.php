<?php
/**
 * An ordinary calendar event cannot be made a course or meeting event by an update that names its source.
 * The source a request names is authorised as on create: sync must be asked for and the caller must manage that
 * source. An authorised course manager may still attach and edit a course event.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar_includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once __DIR__ . '/fixtures/calendar-multisession-database.php';

if (!function_exists('get_option')) {
    function get_option($name, $default = false) {
        return $default;
    }
}
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = array()) {
        return false;
    }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = array()) {
        return true;
    }
}
if (!function_exists('get_date_from_gmt')) {
    function get_date_from_gmt($text, $format = 'Y-m-d H:i:s') {
        return (new DateTime($text, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Warsaw'))->format($format);
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($value) {
        return $value;
    }
}
require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

final class Source_Write_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

/** User 31 manages course 301 and nothing else. */
class IARF_LMS_Access_Policy {
    public static function can_manage_course_id($course_id, $user_id) {
        return 301 === (int) $course_id && 31 === (int) $user_id;
    }
}

function source_write_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['source_write_assertions'] = ($GLOBALS['source_write_assertions'] ?? 0) + 1;
}

function source_write_params(string $title, array $extra = array()): array {
    return array_merge(array(
        'title' => $title,
        'description' => '<p>Body</p>',
        'start_date' => '2027-05-10T10:00',
        'end_date' => '2027-05-10T11:00',
        'event_timezone' => 'UTC',
        'location_type' => 'online',
        'online_link' => 'https://example.test/meet',
        'organiser_type' => 'community',
        'category_id' => 7,
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ), $extra);
}

/** The stored row of an event by its title, or null. */
function source_write_row(string $title): ?array {
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] ?? array() as $row) {
        if ($title === ($row['title'] ?? '')) {
            return $row;
        }
    }
    return null;
}

function source_write_refused($result, string $code): bool {
    return is_wp_error($result) && $code === $result->get_error_code() && 403 === (int) ($result->get_error_data()['status'] ?? 0);
}

$controller = (new ReflectionClass('Source_Write_Test_Controller'))->newInstanceWithoutConstructor();
calendar_save_reset();

/* An ordinary event is updated with its empty source fields, as the event form sends them. */
$created = $controller->create_item(new Calendar_Save_Request(source_write_params('Ordinary talk')));
source_write_assert(!is_wp_error($created), 'the ordinary event is created');
$ordinary = source_write_row('Ordinary talk');
source_write_assert(is_array($ordinary) && '' === (string) ($ordinary['source_type'] ?? ''), 'the ordinary event has no source');
$ordinary_id = (int) $ordinary['id'];
$echoed = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $ordinary_id,
    'title' => 'Ordinary talk, corrected',
    'source_type' => '',
    'source_id' => 0,
    'source_sub_id' => 0,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
source_write_assert(!is_wp_error($echoed), 'an ordinary event keeps taking its empty source fields on update: ' . (is_wp_error($echoed) ? $echoed->get_error_code() : ''));

/* An update that names a course source for an ordinary event is refused without sync, and without the right to manage the course. */
$without_sync = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $ordinary_id,
    'source_type' => 'iarf_lms',
    'source_id' => 301,
    'source_sub_id' => 14,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
source_write_assert(source_write_refused($without_sync, 'rest_invalid_source_owner'), 'an update naming a course without sync is refused with 403');
source_write_assert('' === (string) (source_write_row('Ordinary talk, corrected')['source_type'] ?? ''), 'a refused update leaves the ordinary event without a source');

$unmanaged = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $ordinary_id,
    'source_type' => 'iarf_lms',
    'source_id' => 999,
    'source_sub_id' => 14,
    'source_sync' => true,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
source_write_assert(source_write_refused($unmanaged, 'rest_invalid_source_owner'), 'an update naming a course the user does not manage is refused with 403');

/* The same request on create is refused as well. */
$created_without_sync = $controller->create_item(new Calendar_Save_Request(source_write_params('Forged course', array(
    'source_type' => 'iarf_lms',
    'source_id' => 301,
    'source_sub_id' => 14,
))));
source_write_assert(source_write_refused($created_without_sync, 'rest_invalid_source_owner'), 'a course source on create without sync is refused with 403');
source_write_assert(null === source_write_row('Forged course'), 'a refused create writes no event');

/* A course manager who asks for sync attaches the event to the course. */
$attached = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $ordinary_id,
    'source_type' => 'iarf_lms',
    'source_id' => 301,
    'source_sub_id' => 14,
    'source_sync' => true,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
source_write_assert(!is_wp_error($attached), 'a course manager who asks for sync attaches the event: ' . (is_wp_error($attached) ? $attached->get_error_code() : ''));
$attached_row = source_write_row('Ordinary talk, corrected');
source_write_assert('iarf_lms' === (string) ($attached_row['source_type'] ?? '') && 301 === (int) ($attached_row['source_id'] ?? 0), 'the attached event carries the course source');

/* A title change on the course event needs no source fields and no sync flag. */
$retitled = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $ordinary_id,
    'title' => 'Course talk',
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
source_write_assert(!is_wp_error($retitled), 'a title change on the course event still saves: ' . (is_wp_error($retitled) ? $retitled->get_error_code() : ''));
source_write_assert('iarf_lms' === (string) (source_write_row('Course talk')['source_type'] ?? ''), 'the title change keeps the course source');

echo "Calendar event source write test passed ({$GLOBALS['source_write_assertions']} assertions).\n";
