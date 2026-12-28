<?php
/**
 * A Calendar announcement subscription belongs to the member's account. The row keeps the account id, so the
 * member still finds it after an address change, mail goes to the account's present address, a row without an
 * account keeps its stored address, and a row held by another account is never read or taken over.
 *
 * Run with: php tests/calendar_subscription_owner_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
$GLOBALS['owner_test_users'] = [];
function get_userdata($user_id) { return $GLOBALS['owner_test_users'][(int) $user_id] ?? false; }
function get_user_by($field, $value) {
    foreach ($GLOBALS['owner_test_users'] as $user) {
        if ('email' === $field && strcasecmp((string) $user->user_email, (string) $value) === 0) return $user;
    }
    return false;
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function owner_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar subscription owner test failed: {$message}\n");
        exit(1);
    }
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, user_email TEXT NOT NULL);
SQL);
$GLOBALS['wpdb'] = $db;

$account = static function (int $id, string $email): object {
    $user = (object) ['ID' => $id, 'user_email' => $email];
    $GLOBALS['owner_test_users'][$id] = $user;
    $GLOBALS['wpdb']->insert('wp_users', ['ID' => $id, 'user_email' => $email]);
    return $user;
};
$row_for = static fn(string $email) => $db->get_row("SELECT * FROM wp_iarf_cal_subscriptions WHERE email = '{$email}'");
$count_for = static fn(string $email): int => (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_subscriptions WHERE email = '{$email}'");

// A new member's first subscription carries the account id.
$account(7, 'ann@example.test');
owner_assert((bool) IARF_Cal_Database::add_or_update_subscription('ann@example.test', [3, 4], ['Board'], 'UTC', 7), 'A new subscription must be stored.');
owner_assert(7 === (int) $row_for('ann@example.test')->user_id, 'A new subscription must carry the account id.');

// After an address change the same member's saved preferences are found by account, not by the old address.
$GLOBALS['owner_test_users'][7]->user_email = 'ann.new@example.test';
$db->update('wp_users', ['user_email' => 'ann.new@example.test'], ['ID' => 7]);
owner_assert((bool) IARF_Cal_Database::add_or_update_subscription('ann.new@example.test', [5], ['Board'], 'UTC', 7), 'Saving after an address change must update the existing row.');
owner_assert(1 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_subscriptions WHERE user_id = 7"), 'Saving after an address change must not create a second row.');
owner_assert('ann.new@example.test' === (string) $row_for('ann.new@example.test')->email, 'The row must take the account\'s current address.');
$projection = IARF_Cal_Database::get_subscription_projection_by_email('ann.new@example.test', 7);
owner_assert(true === $projection['present'] && [5] === $projection['category_ids'], 'The account must read its own row by its id after an address change.');

// A row written before accounts were linked is claimed by the account that holds its address.
$db->insert('wp_iarf_cal_subscriptions', ['email' => 'old@example.test', 'user_id' => null, 'categories' => '2', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);
$account(8, 'old@example.test');
owner_assert((bool) IARF_Cal_Database::add_or_update_subscription('old@example.test', [6], [], 'UTC', 8), 'An account must be able to claim a legacy row by its address.');
owner_assert(8 === (int) $row_for('old@example.test')->user_id && 1 === $count_for('old@example.test'), 'A legacy row must be claimed in place, without a duplicate.');

// A row left by an account that no longer exists goes, and the account that holds the address takes it over.
$db->insert('wp_iarf_cal_subscriptions', ['email' => 'shared@example.test', 'user_id' => 9, 'categories' => '1', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);
$account(10, 'shared@example.test');
owner_assert((bool) IARF_Cal_Database::add_or_update_subscription('shared@example.test', [2], [], 'UTC', 10), 'An account must be able to take an address left on a deleted account\'s row.');
owner_assert(1 === $count_for('shared@example.test') && 10 === (int) $row_for('shared@example.test')->user_id, 'Only the saving account may hold the address afterwards.');
owner_assert(10 === (int) $row_for('shared@example.test')->user_id && '2' === (string) $row_for('shared@example.test')->categories, 'The saving account must hold its own preferences for the address.');
owner_assert(true === IARF_Cal_Database::get_subscription_projection_by_email('shared@example.test', 10)['present'], 'The saving account must read the row it now holds.');
owner_assert(false === IARF_Cal_Database::get_subscription_projection_by_email('shared@example.test', 0)['present'], 'An anonymous read must not show a row that belongs to an account.');

// Mail goes to the account's present address. A row whose account has gone is not sent to its stored address.
owner_assert(['user_id' => 7, 'email' => 'ann.new@example.test'] === IARF_Cal_Database::calendar_mail_recipient(7, 'ann@example.test'), 'Mail for a linked row must go to the account\'s present address.');
owner_assert(null === IARF_Cal_Database::calendar_mail_recipient(99, 'gone@example.test'), 'A row whose account no longer exists must not be sent to its stored address.');
owner_assert(['user_id' => 0, 'email' => 'stranger@example.test'] === IARF_Cal_Database::calendar_mail_recipient(0, 'stranger@example.test'), 'An address without an account must keep its stored address.');
owner_assert(['user_id' => 10, 'email' => 'shared@example.test'] === IARF_Cal_Database::calendar_mail_recipient(0, 'shared@example.test'),'An unlinked row whose address belongs to an account must be treated as that account.');

// The one-off command links old rows, counting only unless it is asked to apply.
$db->insert('wp_iarf_cal_subscriptions', ['email' => 'cli@example.test', 'user_id' => null, 'categories' => '2', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);
$db->insert('wp_iarf_cal_subscriptions', ['email' => 'twin@example.test', 'user_id' => null, 'categories' => '2', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);
$db->insert('wp_iarf_cal_subscriptions', ['email' => 'nobody@example.test', 'user_id' => null, 'categories' => '2', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);
$account(11, 'cli@example.test');
$account(12, 'twin@example.test');
$account(13, 'twin@example.test');
$dry = IARF_Cal_Database::link_legacy_subscriptions(false);
owner_assert(1 === $dry['matched'] && 1 === $dry['ambiguous'] && 0 === $dry['updated'], 'A dry run must count one matched row and one ambiguous row without writing.');
owner_assert(null === $row_for('cli@example.test')->user_id, 'A dry run must leave the row unlinked.');
$applied = IARF_Cal_Database::link_legacy_subscriptions(true);
owner_assert(1 === $applied['updated'], 'Applying must link the one row that matches exactly one account.');
owner_assert(11 === (int) $row_for('cli@example.test')->user_id, 'The linked row must carry the matching account id.');
owner_assert(null === $row_for('twin@example.test')->user_id && null === $row_for('nobody@example.test')->user_id, 'Ambiguous and unmatched rows must stay as they are.');

echo "Calendar subscription owner test passed.\n";
