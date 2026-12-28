<?php
/**
 * A generic recurring event is planned only from an interval the forms offer and an end that exists,
 * and every later date keeps its registration deadline the same distance before it.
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

final class Recurrence_Guard_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

function recurrence_guard_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['recurrence_guard_assertions'] = ($GLOBALS['recurrence_guard_assertions'] ?? 0) + 1;
}

function recurrence_guard_rows(string $title): array {
    $rows = array();
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        if ($title === $row['title']) {
            $rows[] = $row;
        }
    }
    usort($rows, static function ($left, $right) {
        return strcmp((string) $left['start_date'], (string) $right['start_date']);
    });
    return $rows;
}

/** A recurring series as the event modal sends it, in UTC so that the stored times read directly. */
function recurrence_guard_params(string $title, array $extra = array()): array {
    return array_merge(array(
        'title' => $title,
        'description' => '<p>Body</p>',
        'start_date' => '2027-03-10T10:00',
        'end_date' => '2027-03-10T11:00',
        'event_timezone' => 'UTC',
        'location_type' => 'online',
        'online_link' => 'https://example.test/meet',
        'organiser_type' => 'community',
        'category_id' => 7,
        'is_recurring' => 1,
        'recurrence_type' => 'weekly',
        'recurrence_end_type' => 'after_occurrences',
        'recurrence_occurrences' => 3,
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ), $extra);
}

function recurrence_guard_create(Recurrence_Guard_Test_Controller $controller, string $title, array $extra = array()) {
    calendar_save_reset();
    $GLOBALS['calendar_save_can_edit'] = true;
    return $controller->create_item(new Calendar_Save_Request(recurrence_guard_params($title, $extra)));
}

$controller = (new ReflectionClass('Recurrence_Guard_Test_Controller'))->newInstanceWithoutConstructor();

/* An interval the forms do not offer is refused before any date is planned. */
$refused = recurrence_guard_create($controller, 'Unknown interval', array('recurrence_type' => 'daily'));
recurrence_guard_assert(is_wp_error($refused) && 400 === ($refused->get_error_data()['status'] ?? null), 'a daily series is refused with 400');
recurrence_guard_assert(array() === recurrence_guard_rows('Unknown interval'), 'a refused daily series writes no rows');

/* An end on a date with no date is refused; it must not run to the limit of 100. */
$no_end = recurrence_guard_create($controller, 'No end date', array('recurrence_end_type' => 'on_date', 'recurrence_end_date' => ''));
recurrence_guard_assert(is_wp_error($no_end) && 400 === ($no_end->get_error_data()['status'] ?? null), 'an end on a date without the date is refused with 400');
recurrence_guard_assert(array() === recurrence_guard_rows('No end date'), 'a series without its end date writes no rows');

/* A valid series keeps its dates: every second week, three occurrences. */
$valid = recurrence_guard_create($controller, 'Biweekly', array('recurrence_type' => 'biweekly'));
recurrence_guard_assert(!is_wp_error($valid), 'a biweekly series with three occurrences is created');
$dates = array_map(static function ($row) {
    return substr((string) $row['start_date'], 0, 10);
}, recurrence_guard_rows('Biweekly'));
recurrence_guard_assert(array('2027-03-10', '2027-03-24', '2027-04-07') === $dates, 'a biweekly series steps two weeks: ' . implode(', ', $dates));

/* A deadline two days before the first date stays two days before every later date. */
$deadline = recurrence_guard_create($controller, 'Deadline', array(
    'requires_registration' => 1,
    'registration_link' => 'https://example.test/register',
    'registration_deadline' => '2027-03-08T10:00',
));
recurrence_guard_assert(!is_wp_error($deadline), 'a series with a registration deadline is created');
$pairs = array_map(static function ($row) {
    return array(substr((string) $row['start_date'], 0, 10) . ' ' . substr((string) $row['start_date'], 11, 5), (string) $row['registration_deadline']);
}, recurrence_guard_rows('Deadline'));
recurrence_guard_assert(array(
    array('2027-03-10 10:00', '2027-03-08 10:00:00'),
    array('2027-03-17 10:00', '2027-03-15 10:00:00'),
    array('2027-03-24 10:00', '2027-03-22 10:00:00'),
) === $pairs, 'each deadline is two days before its own date: ' . json_encode($pairs));

echo 'Calendar event recurrence guards test passed (' . (int) ($GLOBALS['recurrence_guard_assertions'] ?? 0) . " assertions).\n";
