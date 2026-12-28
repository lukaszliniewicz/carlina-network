<?php
/**
 * A queued calendar reminder is sent only while its recipient may see the event, judged by the rule the event
 * page uses. A member who has left the group, someone the event does not name, a guest for a restricted event
 * and a deleted account get no mail: the row is cancelled instead of sent.
 *
 * Run with: php tests/calendar_reminder_visibility_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { return $value; }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function get_option($name, $default = false) { return $default; }
function iarf_reminder_is_suppressed_by_recovery($notify_at) { return false; }

$GLOBALS['visibility_test'] = [
    'users' => [
        7 => (object) ['ID' => 7, 'user_email' => 'ann@example.test'],
        8 => (object) ['ID' => 8, 'user_email' => 'ben@example.test'],
        9 => (object) ['ID' => 9, 'user_email' => 'cara@example.test'],
        31 => (object) ['ID' => 31, 'user_email' => 'dan@example.test'],
    ],
    'approved' => [7, 8, 9, 31],
    // Group 5 has one member now: user 8 has left it, and user 7 never joined.
    'members' => [5 => [9]],
    'sent' => [],
];
function iarf_user_is_approved($user_id) { return in_array((int) $user_id, $GLOBALS['visibility_test']['approved'], true); }
function user_can($user_id, $capability) { return false; }
function groups_is_user_admin($user_id, $group_id) { return false; }
function groups_is_user_mod($user_id, $group_id) { return false; }
function groups_is_user_member($user_id, $group_id) { return in_array((int) $user_id, $GLOBALS['visibility_test']['members'][(int) $group_id] ?? [], true); }
function get_userdata($user_id) { return $GLOBALS['visibility_test']['users'][(int) $user_id] ?? false; }
function get_user_by($field, $value) {
    foreach ($GLOBALS['visibility_test']['users'] as $user) {
        if ('email' === $field && strcasecmp((string) $user->user_email, (string) $value) === 0) return $user;
    }
    return false;
}

require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

final class IARF_LMS_Publication_Notification_Policy {
    public static function for_event($event) { return ['announcements' => 'inherit', 'reminders' => 'inherit']; }
}
final class IARF_Cal_Helpers {
    public static function send_event_reminder_notification($notification, $event) {
        $GLOBALS['visibility_test']['sent'][] = (int) $notification->id;
        return true;
    }
}

function visibility_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar reminder visibility test failed: {$message}\n");
        exit(1);
    }
}

/** Load the production queue sweep from iarf-cal.php without booting the whole Calendar. */
function visibility_load_sweep(string $source): void {
    $tokens = token_get_all($source);
    $offset = 0;
    foreach ($tokens as $index => $token) {
        $text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && T_FUNCTION === $token[0]) {
            $next = $index + 1;
            while (isset($tokens[$next]) && is_array($tokens[$next]) && T_WHITESPACE === $tokens[$next][0]) ++$next;
            if (isset($tokens[$next]) && is_array($tokens[$next]) && 'iarf_cal_process_notifications' === $tokens[$next][1]) {
                $depth = 0;
                $started = false;
                $end = $offset;
                for ($i = $index; isset($tokens[$i]); ++$i) {
                    $end += strlen(is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]);
                    if ('{' === $tokens[$i]) { ++$depth; $started = true; }
                    if ('}' === $tokens[$i] && $started && 0 === --$depth) {
                        eval(substr($source, $offset, $end - $offset));
                        return;
                    }
                }
            }
        }
        $offset += strlen($text);
    }
    throw new RuntimeException('The queue sweep was not found.');
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$future = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
$event = static fn(int $id, string $title, ?string $allowed, ?int $group) => [
    'id' => $id, 'title' => $title, 'description' => '', 'start_date' => $future, 'event_timezone' => 'UTC', 'status' => 'approved',
    'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => $group, 'allowed_users' => $allowed,
    'created_by' => 1, 'slug' => 'event-' . $id, 'online_link' => 'https://meet.example.test/room',
];
foreach ([
    $event(1, 'Open lecture', null, null),
    $event(2, 'Restricted talk', '31', null),
    $event(3, 'Group meeting', null, 5),
] as $row) {
    $db->insert('wp_iarf_cal_events', $row);
}

$row = static fn(int $id, int $event_id, string $email, int $user_id) => [
    'id' => $id, 'event_id' => $event_id, 'email' => $email, 'user_id' => $user_id,
    'notify_at' => '2026-01-01 10:00:00', 'remind_before' => 60, 'status' => 'pending', 'token' => 'token' . $id, 'type' => 'individual',
];
foreach ([
    $row(1, 2, 'ann@example.test', 7),        // Not named by the restricted event.
    $row(2, 2, 'dan@example.test', 31),       // Named by it.
    $row(3, 3, 'ben@example.test', 8),        // Has left the group.
    $row(4, 3, 'cara@example.test', 9),       // Still in the group.
    $row(5, 1, 'stranger@example.test', 0),   // A guest, for an open event.
    $row(6, 2, 'stranger@example.test', 0),   // A guest, for a restricted event.
    $row(7, 1, 'ann@example.test', 7),        // A member, for an open event.
    $row(8, 1, 'gone@example.test', 99),      // An account that no longer exists.
] as $notification) {
    $db->insert('wp_iarf_cal_notifications', $notification);
}

visibility_load_sweep(file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php'));
iarf_cal_process_notifications();

$sent = $GLOBALS['visibility_test']['sent'];
sort($sent);
visibility_assert([2, 4, 5, 7] === $sent, 'Only the rows whose recipient may see the event at send time may be sent.');
$statuses = [];
foreach ($db->get_results('SELECT id, status FROM wp_iarf_cal_notifications ORDER BY id') as $stored) {
    $statuses[(int) $stored->id] = (string) $stored->status;
}
visibility_assert(['cancelled', 'sent', 'cancelled', 'sent', 'sent', 'cancelled', 'sent', 'cancelled'] === array_values($statuses), 'Rows that may not be seen are cancelled, and rows that were sent are recorded as sent.');

echo "Calendar reminder visibility test passed.\n";
