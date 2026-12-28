<?php
/**
 * A group event's reminders in the personal calendar come back after a trash and a restore. A trashed event
 * suspends them. Restored where the member can see it, they are active again at their time. Restored as private,
 * which members cannot see, they wait until the event is approved again. Only a deleted event cancels them.
 *
 * Run with: php tests/personal_calendar_reminder_restore_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

final class WP_Error {
    public function __construct(public string $code = '', public string $message = '', public array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function add_action(...$args) {}
function add_filter(...$args) {}
function apply_filters($hook, $value, ...$args) { return $value; }
function do_action(...$args) {}
function absint($value) { return abs((int) $value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_textarea_field($value) { return trim((string) $value); }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $value)); }
function esc_url_raw($value) { return (string) $value; }
function get_user_meta($user_id, $key, $single = false) { return 'iarf_approval_status' === $key ? ($GLOBALS['account_state'][(int) $user_id] ?? '') : ''; }
function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function iarf_calendar_member_zone($user_id, $timezone = '') { return 'UTC'; }
function as_schedule_single_action($timestamp, $hook, $args = array(), $group = '', $unique = false) {
    $GLOBALS['scheduled'][] = array((int) $args[0], (int) $args[1]);
    return 1;
}
function as_has_scheduled_action($hook, $args = null, $group = '') { return false; }
function as_unschedule_all_actions($hook, $args = null, $group = '') { return true; }

// The member's calendar as the reminder service reads it. A test sets $GLOBALS['calendar_items'][user_id].
final class IARF_Personal_Calendar_Service {
    public function get_calendar($user_id) {
        return array('items' => $GLOBALS['calendar_items'][(int) $user_id] ?? array());
    }
}

$plugin = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once $plugin . '/inc/security/class-account-suspension.php';
require_once $plugin . '/inc/services/class-personal-calendar-reminder-service.php';

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_personal_calendar_reminders (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    item_key TEXT NOT NULL,
    event_id INTEGER NOT NULL DEFAULT 0,
    meeting_id INTEGER NOT NULL DEFAULT 0,
    course_id INTEGER NOT NULL DEFAULT 0,
    syllabus_id INTEGER NOT NULL DEFAULT 0,
    group_id INTEGER NOT NULL DEFAULT 0,
    title TEXT NOT NULL DEFAULT '',
    action_url TEXT NOT NULL DEFAULT '',
    lead_minutes INTEGER NOT NULL,
    notify_at TEXT NOT NULL,
    start_at TEXT NOT NULL,
    all_day INTEGER NOT NULL DEFAULT 0,
    timezone TEXT NOT NULL DEFAULT 'UTC',
    channels TEXT NOT NULL DEFAULT 'email',
    status TEXT NOT NULL DEFAULT 'active',
    revision INTEGER NOT NULL DEFAULT 1,
    attempts INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    sent_at TEXT NULL,
    UNIQUE (user_id, item_key, lead_minutes)
);
SQL);
$GLOBALS['wpdb'] = $db;

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "Personal calendar reminder restore test failed: {$message}\n");
        exit(1);
    }
};

$start = time() + 3 * DAY_IN_SECONDS;
$start_sql = gmdate('Y-m-d H:i:s', $start);
$notify_sql = gmdate('Y-m-d H:i:s', $start - 3600);
$event_item = static fn(): array => array(
    'id' => 'event:7', 'event_id' => 7, 'title' => 'Planning', 'start' => gmdate('Y-m-d\TH:i:s\Z', $start),
    'allDay' => false, 'timezone' => 'UTC', 'url' => 'https://example.test/events/7',
);
$seed = static function (int $id) use ($db, $start_sql, $notify_sql): void {
    $db->insert('wp_iarf_personal_calendar_reminders', array(
        'id' => $id, 'user_id' => 7, 'item_key' => 'event:7', 'event_id' => 7, 'meeting_id' => 0, 'course_id' => 0,
        'syllabus_id' => 0, 'group_id' => 0, 'title' => 'Planning', 'action_url' => 'https://example.test/events/7',
        'lead_minutes' => 60, 'notify_at' => $notify_sql, 'start_at' => $start_sql, 'all_day' => 0, 'timezone' => 'UTC',
        'channels' => 'email', 'status' => 'active', 'revision' => 1, 'attempts' => 0, 'last_error' => null,
        'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'), 'sent_at' => null,
    ));
};
$reminder = static fn(int $id) => $db->get_row("SELECT status, revision FROM wp_iarf_personal_calendar_reminders WHERE id = {$id}");
$reset = static function () use ($db): void {
    $db->query('DELETE FROM wp_iarf_personal_calendar_reminders');
    $GLOBALS['scheduled'] = array();
};

// Trashed, then restored where the member can see the event again: the reminder is active, with a new revision, queued for its time.
$reset();
$GLOBALS['calendar_items'] = array(7 => array($event_item()));
$seed(1);
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'trashed');
$check('suspended' === $reminder(1)->status, 'A trashed event suspends its reminder.');
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'restored');
$check('active' === $reminder(1)->status, 'A restored event the member can see gets its reminder back.');
$check(2 === (int) $reminder(1)->revision, 'The returned reminder takes a new revision.');
$check(in_array(array(1, 2), $GLOBALS['scheduled'], true), 'The returned reminder is queued again for its time.');

// Restored as private, which members cannot see: the reminder waits, and returns when the event is approved again.
$reset();
$GLOBALS['calendar_items'] = array(7 => array($event_item()));
$seed(2);
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'trashed');
$GLOBALS['calendar_items'] = array(7 => array());
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'restored');
$check('suspended' === $reminder(2)->status, 'A reminder waits while its event is private and out of the member\'s view.');
$GLOBALS['calendar_items'] = array(7 => array($event_item()));
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'updated');
$check('active' === $reminder(2)->status, 'The reminder returns once the event is approved again.');

// Trashed, then deleted: the reminder is cancelled, as before.
$reset();
$GLOBALS['calendar_items'] = array(7 => array($event_item()));
$seed(3);
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'trashed');
$GLOBALS['calendar_items'] = array(7 => array());
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'deleted');
$check('cancelled' === $reminder(3)->status, 'A trashed event that is then deleted cancels its reminder.');

// A suspended member's calendar is closed. An edit of the event must not cost them the reminder, but its deletion does.
$reset();
$GLOBALS['account_state'][7] = 'suspended';
$GLOBALS['calendar_items'] = array(7 => array());
$seed(5);
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'updated');
$check('active' === $reminder(5)->status, 'An edit while the member is suspended leaves the reminder alone.');
IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder(5, 1);
$check('suspended' === $reminder(5)->status, 'A reminder that falls due during the suspension is held back, not cancelled.');
$GLOBALS['account_state'][7] = 'approved';
$GLOBALS['calendar_items'] = array(7 => array($event_item()));
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'updated');
$check('active' === $reminder(5)->status, 'After the suspension the reminder follows its event again.');
$GLOBALS['account_state'][7] = 'suspended';
$GLOBALS['calendar_items'] = array(7 => array());
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'deleted');
$check('cancelled' === $reminder(5)->status, 'A deleted event cancels the reminder of a suspended member too.');
$GLOBALS['account_state'] = array();

// An active reminder whose event is saved with no change keeps its status and revision.
$reset();
$GLOBALS['calendar_items'] = array(7 => array($event_item()));
$seed(4);
IARF_Personal_Calendar_Reminder_Service::event_changed(7, 'updated');
$check('active' === $reminder(4)->status && 1 === (int) $reminder(4)->revision, 'A save that changes nothing leaves an active reminder as it is.');

echo "Personal calendar reminder restore: {$checks} checks passed\n";
