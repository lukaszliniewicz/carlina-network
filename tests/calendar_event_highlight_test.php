<?php
/**
 * Only a publisher can highlight an event. The highlight is written once the
 * event is saved and approved, and only then does it take the highlight from
 * the other events. A member's request, or an editor's request for an event
 * that is not approved, leaves the highlight where it is.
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
        return gmdate($format, strtotime($text . ' UTC'));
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

final class Highlight_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

function highlight_controller(): Highlight_Test_Controller {
    return (new ReflectionClass('Highlight_Test_Controller'))->newInstanceWithoutConstructor();
}

function highlight_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['highlight_assertions'] = ($GLOBALS['highlight_assertions'] ?? 0) + 1;
}

function highlight_of(int $id): int {
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        if ((int) $row['id'] === $id) {
            return (int) $row['highlighted'];
        }
    }
    return -1;
}

function highlight_params(string $title, array $extra = array()): array {
    return array_merge(array(
        'title' => $title,
        'description' => '<p>Body</p>',
        'start_date' => '2027-03-06 10:00:00',
        'end_date' => '2027-03-06 11:00:00',
        'event_timezone' => 'UTC',
        'location_type' => 'online',
        'online_link' => 'https://example.test/meet',
        'organiser_type' => 'community',
        'category_id' => 7,
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ), $extra);
}

/** Create an event as a publisher or a member, and return its id. */
function highlight_create(Highlight_Test_Controller $controller, bool $publisher, string $title, array $extra = array()): int {
    $GLOBALS['calendar_save_can_edit'] = $publisher;
    $created = $controller->create_item(new Calendar_Save_Request(highlight_params($title, $extra)));
    highlight_assert(!is_wp_error($created), "the probe '{$title}' must be created");
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        if ($title === $row['title']) {
            return (int) $row['id'];
        }
    }
    highlight_assert(false, "the probe '{$title}' must be stored");
    return 0;
}

/** Ask for an update as a publisher or a member and require that it is saved. */
function highlight_update(Highlight_Test_Controller $controller, bool $publisher, int $id, array $fields): void {
    $GLOBALS['calendar_save_can_edit'] = $publisher;
    $result = $controller->update_item(new Calendar_Save_Request(array_merge($fields, array(
        'id' => $id,
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ))));
    highlight_assert(!is_wp_error($result), 'the update of ' . $id . ' must be saved: ' . (is_wp_error($result) ? $result->get_error_code() : ''));
}

calendar_save_reset();
$controller = highlight_controller();

/* An editor highlights an approved event; the highlight is written after the save */
$staff = highlight_create($controller, true, 'Staff highlight', array('status' => 'approved'));
highlight_update($controller, true, $staff, array('highlighted' => true));
highlight_assert(1 === highlight_of($staff), 'an editor highlights an approved event');

/* A member's request for the highlight, on an event of their own, changes nothing */
$member = highlight_create($controller, false, 'Member pending');
highlight_assert(0 === highlight_of($member), 'a member creates an event without a highlight');
highlight_update($controller, false, $member, array('highlighted' => true));
highlight_assert(0 === highlight_of($member), 'a member cannot highlight an event');
highlight_assert(1 === highlight_of($staff), 'a member request does not take the staff highlight away');

/* An editor's highlight on an event that is not approved changes nothing */
$draft = highlight_create($controller, true, 'Editor pending', array('status' => 'pending'));
highlight_update($controller, true, $draft, array('highlighted' => true));
highlight_assert(0 === highlight_of($draft), 'an event that is not approved does not take the highlight');
highlight_assert(1 === highlight_of($staff), 'and leaves the staff highlight where it was');

/* An editor's highlight on an approved event moves the highlight from the others */
$second = highlight_create($controller, true, 'Second approved', array('status' => 'approved'));
highlight_update($controller, true, $second, array('highlighted' => true));
highlight_assert(1 === highlight_of($second), 'an approved event takes the highlight');
highlight_assert(0 === highlight_of($staff), 'and the others lose theirs');

echo 'Calendar event highlight test passed (' . (int) ($GLOBALS['highlight_assertions'] ?? 0) . " assertions).\n";
