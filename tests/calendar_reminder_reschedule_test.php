<?php
/**
 * Moving an event's start moves its queued reminders with it, whichever path made the change. A reminder still to
 * come follows the new start, one that has passed waits as expired, and a reminder already sent stays as it is. A
 * failed reschedule fails the update, so a caller's transaction can roll it back.
 *
 * Run with: php tests/calendar_reminder_reschedule_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('ARRAY_A', 'ARRAY_A');

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { return $value; }
function do_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function get_option($name, $default = false) { return $default; }

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function reschedule_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar reminder reschedule test failed: {$message}\n");
        exit(1);
    }
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$at = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', time() + $seconds);
$hour = 3600;
$day = 86400;
$start = $at(3 * $day);
$db->insert('wp_iarf_cal_events', ['id' => 1, 'title' => 'Planning', 'description' => '', 'start_date' => $start, 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null, 'allowed_users' => null, 'created_by' => 1, 'slug' => 'planning', 'online_link' => '']);

$reminder = static fn(int $id, string $status, string $notify_at, int $user_id = 7, string $email = 'ann@example.test') => [
    'id' => $id, 'event_id' => 1, 'email' => $email, 'user_id' => $user_id, 'notify_at' => $notify_at,
    'remind_before' => 60, 'status' => $status, 'token' => "token{$id}", 'type' => 'individual', 'created_at' => gmdate('Y-m-d H:i:s'),
];
$db->insert('wp_iarf_cal_notifications', $reminder(1, 'pending', gmdate('Y-m-d H:i:s', strtotime($start . ' UTC') - 3600)));

$rows = static fn(string $status = '') => $db->get_results(
    "SELECT id, status, notify_at, remind_before, user_id FROM wp_iarf_cal_notifications" . ('' === $status ? '' : " WHERE status = '{$status}'") . ' ORDER BY id'
);
$set_start = static function (string $new_start): bool {
    IARF_Cal_Database::begin_deferred_event_effects();
    try {
        return false !== IARF_Cal_Database::update_event(1, ['start_date' => $new_start]);
    } finally {
        IARF_Cal_Database::discard_deferred_event_effects();
    }
};

// A reminder still to come moves with the event, so it is sent one hour before the new start.
$later = $at(5 * $day);
reschedule_assert($set_start($later), 'Moving the event must succeed.');
$row = $rows()[0];
reschedule_assert('pending' === $row->status && gmdate('Y-m-d H:i:s', strtotime($later . ' UTC') - 3600) === $row->notify_at, 'A pending reminder must follow a later start.');

// Moved earlier, so the reminder time has already passed: it stays queued but dormant, and is not sent.
$soon = $at(30 * 60);
reschedule_assert($set_start($soon), 'Moving the event earlier must succeed.');
$row = $rows()[0];
reschedule_assert('reschedule_expired' === $row->status, 'A reminder whose time has passed must not stay pending.');

// Moved back to a time that is ahead again, the dormant reminder is due again.
$later = $at(6 * $day);
reschedule_assert($set_start($later), 'Moving the event back must succeed.');
$row = $rows()[0];
reschedule_assert('pending' === $row->status, 'A dormant reminder must become pending again when its time is ahead.');

// Ann's reminder was sent for the old time and her queued reminder for the same lead follows the event. Ben's was
// sent, so a move does not send him a second one. Cara's failed and is not revived.
$past = gmdate('Y-m-d H:i:s', time() - 2 * $hour);
$db->insert('wp_iarf_cal_notifications', $reminder(2, 'sent', $past, 7));
$db->insert('wp_iarf_cal_notifications', $reminder(3, 'sent', $past, 9, 'ben@example.test'));
$db->insert('wp_iarf_cal_notifications', $reminder(4, 'failed', $past, 10, 'cara@example.test'));
$moved = $at(7 * $day);
reschedule_assert($set_start($moved), 'Moving the event after reminders were sent must succeed.');
$sent_row = $db->get_row('SELECT status, notify_at FROM wp_iarf_cal_notifications WHERE id = 2');
reschedule_assert('sent' === $sent_row->status && $past === $sent_row->notify_at, 'A reminder that was already sent must stay as it was.');
$ben_sent = $db->get_row('SELECT status, notify_at FROM wp_iarf_cal_notifications WHERE id = 3');
reschedule_assert('sent' === $ben_sent->status && $past === $ben_sent->notify_at, 'A sent reminder must stay sent and keep its time.');
$failed_row = $db->get_row('SELECT status FROM wp_iarf_cal_notifications WHERE id = 4');
reschedule_assert('failed' === $failed_row->status, 'A reminder that failed to send must not be revived.');
$ann = $db->get_results("SELECT notify_at FROM wp_iarf_cal_notifications WHERE status = 'pending' AND email = 'ann@example.test'");
reschedule_assert(1 === count($ann) && gmdate('Y-m-d H:i:s', strtotime($moved . ' UTC') - 3600) === $ann[0]->notify_at, 'A waiting reminder must follow the event with no duplicate for the same lead.');
$ben = $db->get_results("SELECT status FROM wp_iarf_cal_notifications WHERE email = 'ben@example.test' ORDER BY id");
reschedule_assert(['sent'] === array_map(static fn($row) => $row->status, $ben), 'A move must not send a person a second reminder for the same event.');

// Saving the same start again changes nothing, so no repeat reminder is queued.
$before = $rows();
reschedule_assert($set_start($moved), 'Saving an unchanged start must succeed.');
reschedule_assert($before == $rows(), 'An unchanged start must not change any reminder.');

// Moved to a time whose reminder has already passed: Ann's queued reminder waits as expired.
reschedule_assert($set_start($soon), 'Moving the event into the near future must succeed.');
$ann_after = $db->get_results("SELECT status FROM wp_iarf_cal_notifications WHERE email = 'ann@example.test' ORDER BY id");
reschedule_assert(['reschedule_expired', 'sent'] === array_map(static fn($row) => $row->status, $ann_after), 'A reminder whose new time has passed must wait as expired, not be sent.');

// If the reminders cannot be read, the update reports failure, so a caller's transaction can roll it back.
$start_now = $db->scalar('SELECT start_date FROM wp_iarf_cal_events WHERE id = 1');
$db->exec_schema('ALTER TABLE wp_iarf_cal_notifications RENAME TO wp_iarf_cal_notifications_hidden');
$failed_move = $set_start($at(9 * $day));
$db->exec_schema('ALTER TABLE wp_iarf_cal_notifications_hidden RENAME TO wp_iarf_cal_notifications');
reschedule_assert(false === $failed_move, 'A reschedule that cannot be completed must fail the update.');
reschedule_assert($start_now === $db->scalar('SELECT start_date FROM wp_iarf_cal_events WHERE id = 1'), 'A failed reschedule must leave the event at its start.');

// If the event row is refused, the reminders go back to the start they had.
$before_refusal = $rows();
$db->exec_schema("CREATE TRIGGER refuse_event_update BEFORE UPDATE ON wp_iarf_cal_events BEGIN SELECT RAISE(FAIL, 'refused'); END;");
$refused = $set_start($at(12 * $day));
$db->exec_schema('DROP TRIGGER refuse_event_update');
reschedule_assert(false === $refused, 'An event row that cannot be written must fail the update.');
reschedule_assert($before_refusal == $rows(), 'A refused event write must put the reminders back where they were.');

echo "Calendar reminder reschedule test passed.\n";
