<?php
/**
 * Erasing a member, which also runs before an account is deleted, removes the member's Calendar subscriptions,
 * reminder preferences and reminders. Rows are matched by the account's id and by its address, so a subscription
 * from before subscriptions were tied to accounts goes too. An id of zero removes nothing.
 *
 * Run with: php tests/calendar_deleted_member_rows_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('a', (int) $length); }

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php';

function deleted_member_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Deleted-member Calendar rows test failed: {$message}\n");
        exit(1);
    }
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_reminder_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, categories TEXT, organisers TEXT, remind_before INTEGER NOT NULL DEFAULT 1440, timezone TEXT NOT NULL DEFAULT 'UTC', token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', created_at TEXT);
SQL);

$subscription = static fn(int $id, string $email, ?int $user_id) => ['id' => $id, 'email' => $email, 'user_id' => $user_id, 'categories' => '3', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC'];
$reminder = static fn(int $id, string $email, int $user_id) => ['id' => $id, 'email' => $email, 'user_id' => $user_id, 'categories' => '3', 'organisers' => '', 'remind_before' => 60, 'timezone' => 'UTC', 'token' => '', 'status' => 'active'];
$notification = static fn(int $id, string $email, int $user_id, string $status) => ['id' => $id, 'event_id' => 1, 'email' => $email, 'user_id' => $user_id, 'notify_at' => '2030-01-01 10:00:00', 'remind_before' => 60, 'status' => $status, 'token' => 'token' . $id, 'type' => 'individual'];

foreach ([
    $subscription(1, 'ann@example.test', 7),
    $subscription(2, 'ann@example.test', null),
    $subscription(3, 'ben@example.test', 8),
    $subscription(4, 'anon@example.test', null),
] as $row) {
    $db->insert('wp_iarf_cal_subscriptions', $row);
}
foreach ([$reminder(1, 'ann@example.test', 7), $reminder(2, 'ben@example.test', 8)] as $row) {
    $db->insert('wp_iarf_cal_reminder_subscriptions', $row);
}
foreach ([
    $notification(1, 'ann@example.test', 7, 'pending'),
    $notification(2, 'ann@example.test', 7, 'sent'),
    $notification(3, 'ben@example.test', 8, 'pending'),
    $notification(4, 'ann@example.test', 0, 'reschedule_expired'),
    $notification(5, 'ann@example.test', 7, 'sending'),
] as $row) {
    $db->insert('wp_iarf_cal_notifications', $row);
}
$GLOBALS['wpdb'] = $db;

$ids = static fn(string $table) => $db->get_col("SELECT id FROM {$table} ORDER BY id");

// An id of zero names nobody, so nothing may be removed, whatever address comes with it.
$outcome = IARF_Events_Repository::erase_personal_data(0, 'ben@example.test');
deleted_member_assert(false === $outcome['removed'], 'A zero account id must not run any delete.');
deleted_member_assert([1, 2, 3, 4] === array_map('intval', $ids('wp_iarf_cal_subscriptions')), 'A zero account id must leave every subscription in place.');

// The account's rows go by its id and by its address, including the legacy row that has no id.
$outcome = IARF_Events_Repository::erase_personal_data(7, 'ann@example.test');
deleted_member_assert(true === $outcome['removed'], 'Removing one account must report that rows went.');
deleted_member_assert([3, 4] === array_map('intval', $ids('wp_iarf_cal_subscriptions')), 'Only the removed account and its address may lose subscriptions.');
deleted_member_assert([2] === array_map('intval', $ids('wp_iarf_cal_reminder_subscriptions')), 'The removed account keeps no reminder preference, and another member keeps theirs.');
deleted_member_assert([3] === array_map('intval', $ids('wp_iarf_cal_notifications')), 'Every reminder of the account goes, sent ones included, and another member keeps theirs.');

// A subscription stored under an earlier address of the account goes by the account's id.
$db->insert('wp_iarf_cal_subscriptions', $subscription(5, 'ben-old@example.test', 8));
IARF_Events_Repository::erase_personal_data(8, 'ben@example.test');
deleted_member_assert([4] === array_map('intval', $ids('wp_iarf_cal_subscriptions')), 'A subscription under an earlier address must go with the account, and a visitor keeps theirs.');

echo "Deleted-member Calendar rows test passed.\n";
