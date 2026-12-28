<?php
/**
 * A recurring series is edited one date at a time. An edit that names one
 * occurrence, sent as the group form and the calendar form send it, changes
 * that row only. Whole-series rewrites and conversions into a multi-session
 * event are refused with 409 and change nothing.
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
if (!function_exists('groups_is_user_admin')) {
    // The editor manages working group 42 and no other.
    function groups_is_user_admin($user_id, $group_id) {
        return 42 === (int) $group_id;
    }
}
require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

final class Series_Edit_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

function series_edit_controller(): Series_Edit_Test_Controller {
    return (new ReflectionClass('Series_Edit_Test_Controller'))->newInstanceWithoutConstructor();
}

function series_edit_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['series_edit_assertions'] = ($GLOBALS['series_edit_assertions'] ?? 0) + 1;
}

/** Every event row, keyed by id, so a test can compare the whole table. */
function series_edit_table(): array {
    $rows = array();
    foreach ($GLOBALS['wpdb']->tables['wp_iarf_cal_events'] as $row) {
        $rows[(int) $row['id']] = $row;
    }
    ksort($rows);
    return $rows;
}

function series_edit_series(string $series_id): array {
    return array_filter(series_edit_table(), static function ($row) use ($series_id) {
        return (string) ($row['recurrence_id'] ?? '') === $series_id;
    });
}

/** The payload the React group form sends when it saves an existing event. */
function series_edit_group_form_payload(int $id, string $title, string $start, string $end, array $extra = array()): array {
    return array_merge(array(
        'id' => $id,
        'title' => $title,
        'image_url' => '',
        'description' => '<p>Body</p>',
        'start_date' => $start,
        'end_date' => $end,
        'event_timezone' => 'UTC',
        'sessions' => array(),
        'location_type' => 'online',
        'location_detail' => '',
        'online_link' => 'https://example.test/meet',
        'online_link_pending' => 0,
        'country' => '',
        'requires_registration' => 0,
        'registration_link' => '',
        'registration_deadline' => '',
        'is_recurring' => 0,
        'has_sessions' => 0,
        'organiser_type' => 'member_group',
        'organiser_detail' => 'Weekly group',
        'category_id' => 7,
        'group_reminder_choice' => '',
        'working_group_id' => 42,
    ), $extra);
}

/** The payload the calendar's own edit form sends, as it builds it today. */
function series_edit_calendar_form_payload(int $id, string $title, string $start, string $end, array $extra = array()): array {
    return array_merge(array(
        'id' => $id,
        'title' => $title,
        'description' => '<p>Body</p>',
        'start_date' => $start,
        'end_date' => $end,
        'event_timezone' => 'UTC',
        'location_type' => 'online',
        'online_link' => 'https://example.test/meet',
        'organisers' => array('Weekly group'),
        'organiser_detail' => 'Weekly group',
        'organiser_type' => 'member_group',
        'category_id' => 7,
        'working_group_id' => 42,
        'tags' => array(),
        'all_day' => false,
        'login_not_required' => false,
        'requires_registration' => false,
        'use_override_link' => false,
        'is_private' => false,
        'is_recurring' => false,
        'has_sessions' => false,
        'recurrence_type' => 'monthly',
        'recurrence_end_type' => 'on_date',
        'recurrence_end_date' => '',
        'recurrence_occurrences' => 10,
    ), $extra);
}

/* Seed: a weekly series with past and future dates ------------------------- */
calendar_save_reset();
$GLOBALS['calendar_save_can_edit'] = false;
$controller = series_edit_controller();
$created = $controller->create_item(new Calendar_Save_Request(array(
    'title' => 'Weekly group',
    'description' => '<p>Body</p>',
    'start_date' => '2026-12-01 10:00:00',
    'end_date' => '2026-12-01 11:00:00',
    'event_timezone' => 'UTC',
    'location_type' => 'online',
    'online_link' => 'https://example.test/meet',
    'organiser_type' => 'member_group',
    'organiser_detail' => 'Weekly group',
    'category_id' => 7,
    'working_group_id' => 42,
    'is_recurring' => true,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 6,
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
series_edit_assert(!is_wp_error($created), 'the seed series must be created');

$series_rows = array_values(array_filter(series_edit_table(), static function ($row) {
    return 'Weekly group' === $row['title'];
}));
series_edit_assert(6 === count($series_rows), 'six occurrences must be created');
$series_id = (string) $series_rows[0]['recurrence_id'];
series_edit_assert('' !== $series_id, 'occurrences must share a recurrence id');
$dates = array_values(array_map(static fn($row) => $row['start_date'], series_edit_series($series_id)));
sort($dates);
series_edit_assert('2026-12-01 10:00:00' === $dates[0] && '2027-01-05 10:00:00' === $dates[5], 'the seed must run from 1 December to 5 January, so it holds past and future dates');

$ids = array_keys(series_edit_series($series_id));
$second = (int) $ids[1];
$fourth = (int) $ids[3];
$first = (int) $ids[0];

/* 1. Group form: one date, exact payload ---------------------------------- */
$before = series_edit_table();
$second_row = $before[$second];
$result = $controller->update_item(new Calendar_Save_Request(series_edit_group_form_payload(
    $second,
    'Weekly group, room changed',
    '2026-12-08T10:00',
    '2026-12-08T11:00'
)));
series_edit_assert(!is_wp_error($result), 'a one-date group edit must succeed: ' . (is_wp_error($result) ? $result->get_error_code() : ''));
$after = series_edit_table();
series_edit_assert(count($after) === count($before), 'a one-date group edit must not add or remove rows');
foreach ($before as $id => $row) {
    if ($id === $second) {
        continue;
    }
    series_edit_assert(isset($after[$id]) && $after[$id] === $row, "group edit changed row {$id}, which the request did not name");
}
series_edit_assert('Weekly group, room changed' === $after[$second]['title'], 'the named date must take the new title');
series_edit_assert($second_row['start_date'] === $after[$second]['start_date'], 'the named date must keep its start');
series_edit_assert($series_id === (string) $after[$second]['recurrence_id'], 'the named date must keep the series identity');

/* 2. Calendar form, as it sends recurrence fields today ------------------- */
$before = series_edit_table();
$result = $controller->update_item(new Calendar_Save_Request(series_edit_calendar_form_payload(
    $fourth,
    'Weekly group, calendar form',
    '2026-12-22 10:00:00',
    '2026-12-22 11:00:00'
)));
series_edit_assert(!is_wp_error($result), 'a one-date calendar edit must succeed: ' . (is_wp_error($result) ? $result->get_error_code() : ''));
$after = series_edit_table();
series_edit_assert(count($after) === count($before), 'a one-date calendar edit must not add or remove rows');
foreach ($before as $id => $row) {
    if ($id === $fourth) {
        continue;
    }
    series_edit_assert(isset($after[$id]) && $after[$id] === $row, "calendar edit changed row {$id}, which the request did not name");
}
series_edit_assert('weekly' === $after[$fourth]['recurrence_type'], 'a one-date edit must not rewrite the series pattern');

/* 3. Calendar form, sending only what the date means ---------------------- */
$before = series_edit_table();
$payload = series_edit_calendar_form_payload($first, 'Weekly group, first date', '2026-12-01 10:00:00', '2026-12-01 11:00:00');
unset($payload['recurrence_type'], $payload['recurrence_end_type'], $payload['recurrence_end_date'], $payload['recurrence_occurrences']);
$result = $controller->update_item(new Calendar_Save_Request($payload));
series_edit_assert(!is_wp_error($result), 'an edit without recurrence fields must succeed');
$after = series_edit_table();
foreach ($before as $id => $row) {
    if ($id === $first) {
        continue;
    }
    series_edit_assert(isset($after[$id]) && $after[$id] === $row, "edit without recurrence fields changed row {$id}");
}

/* 4. A whole-series rewrite is refused and changes nothing ---------------- */
$before = series_edit_table();
$rewrite = $controller->update_item(new Calendar_Save_Request(series_edit_group_form_payload(
    $second,
    'Weekly group, rewritten',
    '2026-12-08T10:00',
    '2026-12-08T11:00',
    array(
        'is_recurring' => 1,
        'recurrence_type' => 'weekly',
        'recurrence_end_type' => 'after_occurrences',
        'recurrence_occurrences' => 2,
    )
)));
series_edit_assert(is_wp_error($rewrite), 'a whole-series rewrite must be refused');
series_edit_assert(409 === (int) ($rewrite->get_error_data()['status'] ?? 0), 'a whole-series rewrite must answer 409');
series_edit_assert($before === series_edit_table(), 'a refused whole-series rewrite must change no row');

/* 5. A conversion into a multi-session event is refused and changes nothing */
$before = series_edit_table();
$sessions = array(
    array('title' => 'Part one', 'start_date' => '2026-12-08 10:00:00', 'end_date' => '2026-12-08 11:00:00'),
    array('title' => 'Part two', 'start_date' => '2026-12-09 10:00:00', 'end_date' => '2026-12-09 11:00:00'),
);
$multi = $controller->update_item(new Calendar_Save_Request(series_edit_group_form_payload(
    $second,
    'Weekly group',
    '2026-12-08T10:00',
    '2026-12-08T11:00',
    array('has_sessions' => 1, 'sessions' => $sessions)
)));
series_edit_assert(is_wp_error($multi), 'a conversion into a multi-session event must be refused');
series_edit_assert(409 === (int) ($multi->get_error_data()['status'] ?? 0), 'a multi-session conversion must answer 409');
series_edit_assert($before === series_edit_table(), 'a refused multi-session conversion must change no row');

/* A group admin's reminder rule reaches the row through the same save -------- */
$save_rule = static function (string $choice) use ($controller, $second) {
    $result = $controller->update_item(new Calendar_Save_Request(series_edit_group_form_payload(
        $second,
        'Weekly group, room changed',
        '2026-12-08T10:00',
        '2026-12-08T11:00',
        array('group_reminder_choice' => $choice)
    )));
    series_edit_assert(!is_wp_error($result), 'an edit with a reminder rule must succeed: ' . (is_wp_error($result) ? $result->get_error_code() : ''));
    $row = series_edit_table()[$second];
    return array($row['group_reminder_choice'] ?? null, (int) ($row['group_reminder_by_admin'] ?? 0));
};
series_edit_assert(array('1440', 1) === $save_rule('1440'), 'a rule the group admin chose must be stored on the event');
series_edit_assert(array(null, 0) === $save_rule(''), 'an empty choice must clear the rule');
series_edit_assert(array('all', 1) === $save_rule('all'), 'the choice of every lead time must be stored');

echo 'Calendar series single-date edit test passed (' . (int) ($GLOBALS['series_edit_assertions'] ?? 0) . " assertions).\n";
