<?php
/**
 * Only a publisher can set an event's status on update. A member's update
 * leaves the stored status as it is, whatever the request says. A member's
 * title change still returns an approved event to pending, as before.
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

final class Status_Update_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

function status_update_controller(): Status_Update_Test_Controller {
    return (new ReflectionClass('Status_Update_Test_Controller'))->newInstanceWithoutConstructor();
}

function status_update_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['status_update_assertions'] = ($GLOBALS['status_update_assertions'] ?? 0) + 1;
}

function status_update_row(int $id): array {
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        if ((int) $row['id'] === $id) {
            return $row;
        }
    }
    return array();
}

/** An update request that suppresses reminders and announcements, which this test does not exercise. */
function status_update_request(array $fields): Calendar_Save_Request {
    return new Calendar_Save_Request(array_merge($fields, array('notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'))));
}

function status_update_approvals(): array {
    return array_values(array_filter($GLOBALS['calendar_save_effects'] ?? array(), static function ($effect) {
        return 'approval_notification' === $effect[0];
    }));
}

function status_update_params(string $title, array $extra = array()): array {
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

/** Create an event as the given kind of user and return its id. */
function status_update_create(Status_Update_Test_Controller $controller, bool $editor, string $title, array $extra = array()): int {
    $GLOBALS['calendar_save_can_edit'] = $editor;
    $created = $controller->create_item(new Calendar_Save_Request(status_update_params($title, $extra)));
    status_update_assert(!is_wp_error($created), "the probe '{$title}' must be created");
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        if ($title === $row['title']) {
            return (int) $row['id'];
        }
    }
    status_update_assert(false, "the probe '{$title}' must be stored");
    return 0;
}

/* A member cannot approve a pending event by sending status ---------------- */
calendar_save_reset();
$controller = status_update_controller();
$pending = status_update_create($controller, false, 'Member pending');
status_update_assert('pending' === status_update_row($pending)['status'], 'a member creates a pending event');
$GLOBALS['calendar_save_can_edit'] = false;
$result = $controller->update_item(status_update_request(array('id' => $pending, 'status' => 'approved')));
status_update_assert(!is_wp_error($result), 'a member status-only update must not fail: ' . (is_wp_error($result) ? $result->get_error_code() : ''));
status_update_assert('pending' === status_update_row($pending)['status'], 'a member must not approve a pending event by sending status');
status_update_assert(array() === status_update_approvals(), 'a member must not trigger an approval notification');

/* A member cannot revive an archived or private event ---------------------- */
calendar_save_reset();
$controller = status_update_controller();
$archived = status_update_create($controller, true, 'Editor archived');
$controller->update_item(status_update_request(array('id' => $archived, 'status' => 'archived')));
status_update_assert('archived' === status_update_row($archived)['status'], 'an editor archives the event');
$GLOBALS['calendar_save_can_edit'] = false;
$controller->update_item(status_update_request(array('id' => $archived, 'status' => 'approved')));
status_update_assert('archived' === status_update_row($archived)['status'], 'a member must not revive an archived event');

/* A member's ordinary edit keeps today's rules ------------------------------ */
calendar_save_reset();
$controller = status_update_controller();
$approved = status_update_create($controller, true, 'Approved by editor');
$GLOBALS['calendar_save_can_edit'] = false;
$description_only = $controller->update_item(status_update_request(array('id' => $approved, 'description' => '<p>Corrected</p>')));
status_update_assert(!is_wp_error($description_only), 'a member description edit must succeed');
status_update_assert('approved' === status_update_row($approved)['status'], 'a description edit keeps an approved event approved');
$title_change = $controller->update_item(status_update_request(array('id' => $approved, 'title' => 'Approved by editor, retitled')));
status_update_assert(!is_wp_error($title_change), 'a member title edit must succeed');
status_update_assert('pending' === status_update_row($approved)['status'], 'a member title change returns an approved event to pending');

/* A member's multi-session update cannot approve the parent ---------------- */
calendar_save_reset();
$controller = status_update_controller();
$sessions = array(
    array('title' => 'Part one', 'start_date' => '2027-03-06 10:00:00', 'end_date' => '2027-03-06 11:00:00'),
    array('title' => 'Part two', 'start_date' => '2027-03-07 10:00:00', 'end_date' => '2027-03-07 11:00:00'),
);
$parent = status_update_create($controller, false, 'Member conference', array('has_sessions' => true, 'sessions' => $sessions));
status_update_assert('pending' === status_update_row($parent)['status'], 'a member creates a pending multi-session event');
$GLOBALS['calendar_save_can_edit'] = false;
$multi = $controller->update_item(new Calendar_Save_Request(status_update_params('Member conference', array(
    'id' => $parent,
    'has_sessions' => true,
    'sessions' => $sessions,
    'status' => 'approved',
))));
status_update_assert(!is_wp_error($multi), 'a member multi-session update must succeed: ' . (is_wp_error($multi) ? $multi->get_error_code() : ''));
status_update_assert('pending' === status_update_row($parent)['status'], 'a member must not approve a multi-session parent by sending status');
status_update_assert(array() === status_update_approvals(), 'a member must not trigger an approval notification for a parent');

/* An editor still sets status ----------------------------------------------- */
calendar_save_reset();
$controller = status_update_controller();
$editor_event = status_update_create($controller, true, 'Editor sets status');
$controller->update_item(status_update_request(array('id' => $editor_event, 'status' => 'private')));
status_update_assert('private' === status_update_row($editor_event)['status'], 'an editor sets an event private');

echo 'Calendar event status update test passed (' . (int) ($GLOBALS['status_update_assertions'] ?? 0) . " assertions).\n";
