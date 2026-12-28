<?php
/**
 * Writes of calendar events that must not report success with part of their content missing: a
 * session that fails to save takes the whole event with it.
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

final class Write_Guard_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return new WP_REST_Response((array) $item, 200);
    }
}

/** Fails the second session row of an event, and nothing else. */
final class Write_Guard_Session_Failure_DB extends Calendar_Save_DB_Adapter {
    private int $session_inserts = 0;

    public function insert($table, $data) {
        if ('wp_iarf_cal_events' === $table && !empty($data['parent_id'])) {
            $this->session_inserts++;
            if (2 === $this->session_inserts) {
                $this->last_error = 'Injected session insert failure.';
                return false;
            }
        }
        return parent::insert($table, $data);
    }
}

function write_guard_assert($condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['write_guard_assertions'] = ($GLOBALS['write_guard_assertions'] ?? 0) + 1;
}

function write_guard_rows(string $table, callable $keep): array {
    return array_values(array_filter($GLOBALS['wpdb']->tables[$table] ?? array(), $keep));
}

/** The dates of one series by title, in start order. */
function write_guard_series(string $title): array {
    $rows = write_guard_rows('wp_iarf_cal_events', static function ($row) use ($title) {
        return $title === ($row['title'] ?? '');
    });
    usort($rows, static function ($left, $right) {
        return strcmp((string) $left['start_date'], (string) $right['start_date']);
    });
    return $rows;
}

function write_guard_params(string $title, array $extra = array()): array {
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
        'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
    ), $extra);
}

$controller = (new ReflectionClass('Write_Guard_Test_Controller'))->newInstanceWithoutConstructor();

/* A session that does not save fails the whole event, and the parent and earlier sessions are removed. */
calendar_save_reset();
$GLOBALS['wpdb'] = new Write_Guard_Session_Failure_DB();
$GLOBALS['calendar_save_can_edit'] = true;
$sessions = array(
    array('title' => 'Session one', 'start_date' => '2027-03-10T10:00', 'end_date' => '2027-03-10T11:00'),
    array('title' => 'Session two', 'start_date' => '2027-03-17T10:00', 'end_date' => '2027-03-17T11:00'),
);
$multisession = $controller->create_item(new Calendar_Save_Request(write_guard_params('Two sessions', array(
    'has_sessions' => 1,
    'sessions' => $sessions,
))));
write_guard_assert(is_wp_error($multisession) && 'rest_db_error' === $multisession->get_error_code(), 'a session that does not save makes the create fail with rest_db_error');
$left = write_guard_rows('wp_iarf_cal_events', static function ($row) {
    return in_array($row['title'] ?? '', array('Two sessions', 'Session one', 'Session two'), true);
});
write_guard_assert(array() === $left, 'a failed multi-session create leaves no event or session row: ' . count($left) . ' left');

/* A title correction keeps the address the event already has, so links shared before it still work. */
calendar_save_reset();
$GLOBALS['wpdb'] = new Calendar_Save_DB_Adapter();
$GLOBALS['calendar_save_can_edit'] = true;
$created = $controller->create_item(new Calendar_Save_Request(write_guard_params('Address before', array('start_date' => '2027-04-07T10:00', 'end_date' => '2027-04-07T11:00'))));
write_guard_assert(!is_wp_error($created), 'the event for the address check is created');
$address_row = write_guard_rows('wp_iarf_cal_events', static function ($row) {
    return 'Address before' === ($row['title'] ?? '');
});
write_guard_assert(1 === count($address_row) && '' !== (string) $address_row[0]['slug'], 'the created event has an address');
$address = (string) $address_row[0]['slug'];
$event_id = (int) $address_row[0]['id'];
$retitled = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $event_id,
    'title' => 'Address after',
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
write_guard_assert(!is_wp_error($retitled), 'the title correction is saved');
$after_row = write_guard_rows('wp_iarf_cal_events', static function ($row) use ($event_id) {
    return $event_id === (int) ($row['id'] ?? 0);
});
write_guard_assert('Address after' === ($after_row[0]['title'] ?? ''), 'the title is corrected');
write_guard_assert($address === ($after_row[0]['slug'] ?? null), 'the address stays when the title changes: ' . ($after_row[0]['slug'] ?? 'none'));

/* A correction to the parent alone keeps a multi-session event's sessions: their ids, titles and instants. */
calendar_save_reset();
$GLOBALS['wpdb'] = new Calendar_Save_DB_Adapter();
$GLOBALS['calendar_save_can_edit'] = true;
$multi = $controller->create_item(new Calendar_Save_Request(write_guard_params('Keep sessions', array(
    'has_sessions' => 1,
    'sessions' => array(
        array('title' => 'Keep one', 'start_date' => '2027-05-05T10:00', 'end_date' => '2027-05-05T11:00'),
        array('title' => 'Keep two', 'start_date' => '2027-05-12T10:00', 'end_date' => '2027-05-12T11:30'),
    ),
))));
write_guard_assert(!is_wp_error($multi), 'the multi-session event for the keep check is created');
$parent_rows = write_guard_rows('wp_iarf_cal_events', static function ($row) {
    return 'Keep sessions' === ($row['title'] ?? '');
});
write_guard_assert(1 === count($parent_rows), 'one parent row is stored for the multi-session event');
$parent_id = (int) $parent_rows[0]['id'];
$session_shape = static function (array $rows): array {
    return array_map(static function ($row) {
        return array((int) $row['id'], $row['title'], $row['start_date'], $row['end_date']);
    }, $rows);
};
$session_rows = static function () use ($parent_id): array {
    $rows = write_guard_rows('wp_iarf_cal_events', static function ($row) use ($parent_id) {
        return 'session' === ($row['event_type'] ?? '') && $parent_id === (int) ($row['parent_id'] ?? 0);
    });
    usort($rows, static function ($a, $b) {
        return strcmp((string) $a['start_date'], (string) $b['start_date']);
    });
    return $rows;
};
$before = $session_shape($session_rows());
write_guard_assert(2 === count($before), 'two session rows are stored before the correction');
$renamed = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $parent_id,
    'title' => 'Keep sessions renamed',
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
write_guard_assert(!is_wp_error($renamed), 'a correction without a sessions list is saved: ' . (is_wp_error($renamed) ? $renamed->get_error_code() . ' ' . $renamed->get_error_message() : ''));
$parent_after = write_guard_rows('wp_iarf_cal_events', static function ($row) use ($parent_id) {
    return $parent_id === (int) ($row['id'] ?? 0);
});
write_guard_assert('Keep sessions renamed' === ($parent_after[0]['title'] ?? ''), 'the parent title is corrected');
write_guard_assert($before === $session_shape($session_rows()), 'the sessions keep their ids, titles and times when the request does not name them');

/* Approving one date of a pending series approves the series; highlighting or archiving changes the date asked for. */
calendar_save_reset();
$GLOBALS['wpdb'] = new Calendar_Save_DB_Adapter();
$GLOBALS['calendar_save_can_edit'] = true;
$series = $controller->create_item(new Calendar_Save_Request(write_guard_params('Pending series', array(
    'start_date' => '2027-06-02T10:00',
    'end_date' => '2027-06-02T11:00',
    'is_recurring' => 1,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 3,
    'status' => 'pending',
))));
write_guard_assert(!is_wp_error($series), 'the pending series is created: ' . (is_wp_error($series) ? $series->get_error_code() : ''));
$series_dates = write_guard_series('Pending series');
write_guard_assert(3 === count($series_dates), 'three dates are stored for the series');
$series_ids = array_map(static function ($row) {
    return (int) $row['id'];
}, $series_dates);

$approved = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $series_ids[1],
    'status' => 'approved',
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
)));
write_guard_assert(!is_wp_error($approved), 'approving a date of the series is saved: ' . (is_wp_error($approved) ? $approved->get_error_code() . ' ' . $approved->get_error_message() : ''));
write_guard_assert(array('approved', 'approved', 'approved') === array_column(write_guard_series('Pending series'), 'status'), 'approval approves every pending date of the series');

$highlighted = $controller->update_item(new Calendar_Save_Request(array('id' => $series_ids[2], 'highlighted' => 1)));
write_guard_assert(!is_wp_error($highlighted), 'highlighting one date is saved: ' . (is_wp_error($highlighted) ? $highlighted->get_error_code() : ''));
$after_highlight = write_guard_series('Pending series');
write_guard_assert(array('approved', 'approved', 'approved') === array_column($after_highlight, 'status'), 'highlighting leaves every status as it was');
write_guard_assert(array(0, 0, 1) === array_map(static function ($row) {
    return (int) ($row['highlighted'] ?? 0);
}, $after_highlight), 'only the date asked for is highlighted');

$archived = $controller->update_item(new Calendar_Save_Request(array('id' => $series_ids[0], 'status' => 'archived')));
write_guard_assert(!is_wp_error($archived), 'archiving one date is saved: ' . (is_wp_error($archived) ? $archived->get_error_code() : ''));
write_guard_assert(array('archived', 'approved', 'approved') === array_column(write_guard_series('Pending series'), 'status'), 'archiving changes only the date asked for');

/* Moderating calendar events is an editor's job: a contributor keeps authoring but does not moderate. */
calendar_save_reset();
$GLOBALS['calendar_save_can_edit'] = true;
$GLOBALS['calendar_save_contributor'] = true;
write_guard_assert(true === current_user_can('edit_posts'), 'a contributor keeps the authoring capability');
write_guard_assert(false === IARF_Cal_Database::current_user_can_moderate_events(), 'a contributor does not moderate calendar events');
unset($GLOBALS['calendar_save_contributor']);
write_guard_assert(true === IARF_Cal_Database::current_user_can_moderate_events(), 'an editor moderates calendar events');
write_guard_assert('edit_others_posts' === IARF_Cal_Database::moderation_capability(), 'the moderation capability defaults to edit_others_posts');

/* A pending weekly year: approving one date posts one card and sends one notification, for the date asked for. */
calendar_save_reset();
$GLOBALS['wpdb'] = new Calendar_Save_DB_Adapter();
$GLOBALS['calendar_save_can_edit'] = true;
$year = $controller->create_item(new Calendar_Save_Request(write_guard_params('Pending year', array(
    'start_date' => '2027-01-04T10:00',
    'end_date' => '2027-01-04T11:00',
    'is_recurring' => 1,
    'recurrence_type' => 'weekly',
    'recurrence_end_type' => 'after_occurrences',
    'recurrence_occurrences' => 52,
    'status' => 'pending',
    'notification_policy' => array('announcements' => 'suppress', 'reminders' => 'suppress'),
))));
write_guard_assert(!is_wp_error($year), 'the pending year is created: ' . (is_wp_error($year) ? $year->get_error_code() : ''));
$year_ids = array_map(static function ($row) {
    return (int) $row['id'];
}, write_guard_series('Pending year'));
write_guard_assert(52 === count($year_ids), 'fifty-two dates are stored for the year');
$GLOBALS['calendar_save_effects'] = array();

$approved_year = $controller->update_item(new Calendar_Save_Request(array(
    'id' => $year_ids[26],
    'status' => 'approved',
    'notification_policy' => array('announcements' => 'default', 'reminders' => 'suppress'),
)));
write_guard_assert(!is_wp_error($approved_year), 'approving one date of the year is saved: ' . (is_wp_error($approved_year) ? $approved_year->get_error_code() : ''));
write_guard_assert(52 === count(array_filter(write_guard_series('Pending year'), static function ($row) {
    return 'approved' === $row['status'];
})), 'approval approves all fifty-two dates');
$year_effects = $GLOBALS['calendar_save_effects'];
$year_cards = array_values(array_filter($year_effects, static function ($effect) {
    return is_string($effect) && 0 === strpos($effect, 'activity:');
}));
write_guard_assert(array('activity:' . $year_ids[26]) === $year_cards, 'approval posts one card, for the date asked for (posted ' . count($year_cards) . ')');
write_guard_assert(1 === count(array_filter($year_effects, static function ($effect) {
    return is_array($effect) && 'approval_notification' === $effect[0];
})), 'approval sends one notification');

echo 'Calendar event write guards test passed (' . (int) ($GLOBALS['write_guard_assertions'] ?? 0) . " assertions).\n";
