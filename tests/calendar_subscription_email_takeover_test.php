<?php
/**
 * A subscription row holds one address, and the unique key on email allows one row per address. A save that takes an
 * address moves the row that still holds it: another account's row goes to that account's current address (or goes
 * when the account has been deleted), and an address-only row goes when the saving account has a row of its own. An
 * address that is another account's current address is refused. Both subscription tables follow the same rule.
 *
 * Run with: php tests/calendar_subscription_email_takeover_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

/** Accounts 1 to 3 exist. Account 9 has been deleted. */
$GLOBALS['takeover_test'] = array('users' => array(
    1 => 'ann@example.test',
    2 => 'ben@example.test',
    3 => 'cara@example.test',
));

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function iarf_cal_bump_public_cache_version() {}
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function iarf_notification_schedule_action(...$args) { unset($args); return true; }
function get_userdata($user_id) {
    $email = $GLOBALS['takeover_test']['users'][(int) $user_id] ?? null;
    return null === $email ? false : (object) array('ID' => (int) $user_id, 'user_email' => $email);
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function takeover_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar subscription takeover test failed: {$message}\n");
        exit(1);
    }
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_reminder_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER DEFAULT 0, categories TEXT, organisers TEXT, remind_before INTEGER NOT NULL DEFAULT 1440, timezone TEXT NOT NULL DEFAULT 'UTC', token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, start_date TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, event_id INTEGER, email TEXT, user_id INTEGER, notify_at TEXT, remind_before INTEGER, status TEXT, type TEXT, by_rule INTEGER);
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$email_of = static fn(string $table, int $id) => (string) $db->get_var("SELECT email FROM $table WHERE id = $id");
$count_of = static fn(string $table, string $email) => (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM $table WHERE email = %s", $email));
$owner_of = static fn(string $table, string $email) => (int) $db->get_var($db->prepare("SELECT user_id FROM $table WHERE email = %s", $email));

// Ann changed her address, and her row still holds the old one. Ben takes the old address for his own row.
$db->insert('wp_iarf_cal_subscriptions', array('id' => 1, 'email' => 'old-ann@example.test', 'user_id' => 1, 'categories' => '3', 'organisers' => '', 'status' => 'active'));
takeover_assert(false !== IARF_Cal_Database::add_or_update_subscription('old-ann@example.test', array(3), array(), 'UTC', 2), 'Ben must be able to take an address still stored on Ann\'s row.');
takeover_assert('ann@example.test' === $email_of('wp_iarf_cal_subscriptions', 1), 'Ann\'s row must move to her current account address.');
takeover_assert(1 === $count_of('wp_iarf_cal_subscriptions', 'old-ann@example.test') && 2 === $owner_of('wp_iarf_cal_subscriptions', 'old-ann@example.test'), 'Ben\'s row must hold the address he saved.');

// Cara changes to an address that an address-only row still holds. Her own row takes the address, and the old row goes.
$db->insert('wp_iarf_cal_subscriptions', array('id' => 3, 'email' => 'cara-old@example.test', 'user_id' => 3, 'categories' => '3', 'organisers' => '', 'status' => 'active'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 4, 'email' => 'cara@example.test', 'user_id' => 0, 'categories' => '5', 'organisers' => '', 'status' => 'active'));
takeover_assert(false !== IARF_Cal_Database::add_or_update_subscription('cara@example.test', array(3), array(), 'UTC', 3), 'Cara must be able to change to an address held by an address-only row.');
takeover_assert('cara@example.test' === $email_of('wp_iarf_cal_subscriptions', 3), 'Cara\'s own row must hold her new address.');
takeover_assert(0 === (int) $db->get_var('SELECT COUNT(*) FROM wp_iarf_cal_subscriptions WHERE id = 4'), 'The address-only row must go once the account has its own row.');

// Ann's address is her own, so Ben cannot take it, and her row keeps it.
takeover_assert(false === IARF_Cal_Database::add_or_update_subscription('ann@example.test', array(3), array(), 'UTC', 2), 'An account\'s live address must not be taken by another account.');
takeover_assert('ann@example.test' === $email_of('wp_iarf_cal_subscriptions', 1), 'A refused save must leave the other account\'s row as it was.');

// A row left by a deleted account goes when another account takes its address.
$db->insert('wp_iarf_cal_subscriptions', array('id' => 5, 'email' => 'gone@example.test', 'user_id' => 9, 'categories' => '3', 'organisers' => '', 'status' => 'active'));
takeover_assert(false !== IARF_Cal_Database::add_or_update_subscription('gone@example.test', array(3), array(), 'UTC', 2), 'An address left by a deleted account must be free to take.');
takeover_assert(0 === (int) $db->get_var('SELECT COUNT(*) FROM wp_iarf_cal_subscriptions WHERE id = 5'), 'The row of a deleted account must go.');

// The reminder preferences follow the same rule.
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 1, 'email' => 'old-remind@example.test', 'user_id' => 1, 'categories' => '3', 'organisers' => '', 'remind_before' => 60, 'status' => 'active'));
takeover_assert(false !== IARF_Cal_Database::add_or_update_reminder_subscription('old-remind@example.test', 2, array('categories' => array(3), 'organisers' => array(), 'remind_before' => 60, 'timezone' => 'UTC')), 'Ben must be able to take an address still stored on Ann\'s reminder preference.');
takeover_assert('ann@example.test' === $email_of('wp_iarf_cal_reminder_subscriptions', 1), 'Ann\'s reminder preference must move to her current account address.');

echo "Calendar subscription takeover test passed.\n";
