<?php
/**
 * The wp-admin Trash button moves an event to Trash and leaves the row, so a
 * restore brings it back. A hard delete happens only when the request asks
 * for one: force=true, as the permanent-delete and series-delete buttons send.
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
if (!function_exists('register_rest_route')) {
    function register_rest_route($namespace, $route, $args = array(), $override = false) {
        $GLOBALS['trash_test_routes'][$route] = $args;
    }
}
if (!function_exists('groups_is_user_admin')) {
    function groups_is_user_admin($user_id, $group_id) {
        return false;
    }
}
if (!class_exists('WP_REST_Server')) {
    final class WP_REST_Server {
        public const READABLE = 'GET';
        public const CREATABLE = 'POST';
        public const EDITABLE = 'POST, PUT, PATCH';
        public const DELETABLE = 'DELETE';
    }
}
require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

final class Trash_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }

    // Base-class helpers that route registration uses; the endpoint args are inline.
    public function get_endpoint_args_for_item_schema($method = 'POST') {
        return array();
    }

    public function get_context_param($args = array()) {
        return array();
    }

    public function get_collection_params() {
        return array();
    }
}

function trash_test_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['trash_test_assertions'] = ($GLOBALS['trash_test_assertions'] ?? 0) + 1;
}

function trash_test_row(int $id): ?array {
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        if ((int) $row['id'] === $id) {
            return $row;
        }
    }
    return null;
}

function trash_test_titled(string $title): array {
    return array_values(array_filter($GLOBALS['wpdb']->tables['wp_iarf_cal_events'], static function ($row) use ($title) {
        return $title === $row['title'];
    }));
}

/**
 * The DELETE endpoint of the single-event route, as registered. WordPress
 * fills a missing parameter from its route default and sanitizes a boolean
 * before the handler runs; this applies the same two steps.
 */
function trash_test_delete_request(array $params): Calendar_Save_Request {
    $endpoint = null;
    foreach ($GLOBALS['trash_test_routes'] as $route => $args) {
        if (false === strpos($route, '(?P<id>')) {
            continue;
        }
        foreach ((array) $args as $endpoint_args) {
            if (is_array($endpoint_args) && 'DELETE' === ($endpoint_args['methods'] ?? null)) {
                $endpoint = $endpoint_args;
            }
        }
    }
    trash_test_assert(is_array($endpoint), 'the single-event DELETE endpoint must be registered');
    foreach ((array) ($endpoint['args'] ?? array()) as $name => $arg) {
        if (!array_key_exists($name, $params) && array_key_exists('default', $arg)) {
            $params[$name] = $arg['default'];
        }
        if (array_key_exists($name, $params) && 'boolean' === ($arg['type'] ?? null)) {
            $params[$name] = rest_sanitize_boolean($params[$name]);
        }
    }
    return new Calendar_Save_Request($params);
}

function trash_test_controller(): Trash_Test_Controller {
    return (new ReflectionClass('Trash_Test_Controller'))->newInstanceWithoutConstructor();
}

/* Registration: the endpoint the admin calls ------------------------------- */
calendar_save_reset();
$GLOBALS['calendar_save_can_edit'] = true;
$GLOBALS['trash_test_routes'] = array();
$controller = trash_test_controller();
$controller->register_routes();

/* The Trash button sends no force parameter: the event is trashed, not erased */
$created = $controller->create_item(new Calendar_Save_Request(array(
    'title' => 'Trash me',
    'description' => '<p>Body</p>',
    'start_date' => '2027-08-06 10:00:00',
    'end_date' => '2027-08-06 11:00:00',
    'event_timezone' => 'UTC',
    'location_type' => 'online',
    'online_link' => 'https://example.test/meet',
    'organiser_type' => 'community',
    'category_id' => 7,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
trash_test_assert(!is_wp_error($created), 'the probe event must be created');
$event = trash_test_titled('Trash me')[0];
$id = (int) $event['id'];

$trashed = $controller->delete_item(trash_test_delete_request(array('id' => $id)));
trash_test_assert(!is_wp_error($trashed), 'the Trash request must succeed: ' . (is_wp_error($trashed) ? $trashed->get_error_code() : ''));
$row = trash_test_row($id);
trash_test_assert(null !== $row, 'the Trash button must keep the event row');
trash_test_assert('trash' === $row['status'], 'the Trash button must set the status to trash');
trash_test_assert(!empty($row['updated_at']) && abs((int) strtotime($row['updated_at'] . ' UTC') - time()) <= 120, 'a trashed event must carry the UTC time');

/* Restoring the event from Trash brings it back ---------------------------- */
$restored = $controller->update_item(new Calendar_Save_Request(array('id' => $id, 'status' => 'private')));
trash_test_assert(!is_wp_error($restored), 'a restore from Trash must succeed');
trash_test_assert('private' === trash_test_row($id)['status'], 'a restore from Trash must bring the event back out of Trash');

/* The Trash button, sending force=false explicitly ------------------------ */
$second = $controller->create_item(new Calendar_Save_Request(array(
    'title' => 'Trash explicitly',
    'description' => '<p>Body</p>',
    'start_date' => '2027-08-07 10:00:00',
    'end_date' => '2027-08-07 11:00:00',
    'event_timezone' => 'UTC',
    'location_type' => 'online',
    'online_link' => 'https://example.test/meet',
    'organiser_type' => 'community',
    'category_id' => 7,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
trash_test_assert(!is_wp_error($second), 'the second probe event must be created');
$second_id = (int) trash_test_titled('Trash explicitly')[0]['id'];
$controller->delete_item(trash_test_delete_request(array('id' => $second_id, 'force' => 'false')));
trash_test_assert('trash' === trash_test_row($second_id)['status'], 'force=false must trash the event');

/* Permanent delete still erases, when it asks for it ---------------------- */
$controller->delete_item(trash_test_delete_request(array('id' => $second_id, 'force' => 'true')));
trash_test_assert(null === trash_test_row($second_id), 'force=true must erase the event');

/* Delete Series still erases the whole series, when it asks for it --------- */
$series = $controller->create_item(new Calendar_Save_Request(array(
    'title' => 'Series to erase',
    'description' => '<p>Body</p>',
    'start_date' => '2027-09-06 10:00:00',
    'end_date' => '2027-09-06 11:00:00',
    'event_timezone' => 'UTC',
    'location_type' => 'online',
    'online_link' => 'https://example.test/meet',
    'organiser_type' => 'community',
    'category_id' => 7,
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 3,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
trash_test_assert(!is_wp_error($series), 'the probe series must be created');
$series_rows = trash_test_titled('Series to erase');
trash_test_assert(3 === count($series_rows), 'the probe series must have three occurrences');
$series_post_ids = array_map(static fn($row) => (int) $row['wp_post_id'], $series_rows);
trash_test_assert(3 === count(array_filter($series_post_ids)), 'each occurrence of the probe series must have a public post');
$GLOBALS['calendar_save_effects'] = array();
$controller->delete_item(trash_test_delete_request(array(
    'id' => (int) $series_rows[0]['id'],
    'force' => 'true',
    'delete_series' => 'true',
)));
trash_test_assert(array() === trash_test_titled('Series to erase'), 'Delete Series must erase every occurrence');
foreach ($series_rows as $series_row) {
    $series_id = (int) $series_row['id'];
    trash_test_assert(in_array('hook:' . $series_id . ':deleted', $GLOBALS['calendar_save_effects'], true), "Delete Series must report occurrence $series_id to the change hooks");
}
foreach ($series_post_ids as $post_id) {
    trash_test_assert(in_array('shadow-delete:' . $post_id, $GLOBALS['calendar_save_effects'], true), "Delete Series must delete the public post $post_id of an occurrence");
}

echo 'Calendar event admin trash test passed (' . (int) ($GLOBALS['trash_test_assertions'] ?? 0) . " assertions).\n";
