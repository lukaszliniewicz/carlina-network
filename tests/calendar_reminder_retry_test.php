<?php
/**
 * A queued Calendar reminder that fails to send is tried again while its event is ahead: after 5, 30 and 120 minutes,
 * then given up with one line in the log. A waiting retry is claimed only once it is due, so an overlapping run cannot
 * send it early. A signed-in member's reminder that the delivery ledger already holds is not sent again when its
 * claim is released. Moving the event moves a waiting retry with it, and its tries start again. A queue without the tries
 * column still sends reminders as before, marks a failed one failed with a line in the log, and counts tries once the
 * column is added.
 *
 * Run with: php tests/calendar_reminder_retry_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
define('ARRAY_A', 'ARRAY_A');

$GLOBALS['retry_test'] = ['calls' => [], 'outcomes' => [], 'ledger' => [], 'scheduled' => []];

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function get_option($name, $default = false) { unset($name); return $default; }
function iarf_reminder_is_suppressed_by_recovery($notify_at) { unset($notify_at); return false; }
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    unset($group);
    $GLOBALS['retry_test']['scheduled'][] = [$hook, $args, $delay];
    return true;
}
function get_userdata($user_id) {
    return 7 === (int) $user_id ? (object) ['ID' => 7, 'user_email' => 'member@example.test'] : false;
}
function get_user_by($field, $value) { unset($field, $value); return false; }
function user_can($user_id, $capability) { unset($user_id, $capability); return false; }
function iarf_calendar_timed_delivery_identity($source_kind, $source_id, $start_at, $lead_minutes) {
    return [
        'source_type' => 'calendar_reminder',
        'source_id' => crc32($source_kind . '|' . $source_id . '|' . $start_at . '|' . $lead_minutes),
    ];
}

/** Runs the callback unless the ledger already holds a sent delivery, as the real ledger does for an account. */
function iarf_notification_deliver_once($source_type, $source_id, $recipient_id, $channel, $callback) {
    $key = implode(':', [$source_type, $source_id, $recipient_id, $channel]);
    if ('sent' === ($GLOBALS['retry_test']['ledger'][$key] ?? '')) {
        return true;
    }
    $sent = false !== $callback();
    $GLOBALS['retry_test']['ledger'][$key] = $sent ? 'sent' : 'failed';
    return $sent;
}

final class IARF_LMS_Publication_Notification_Policy {
    public static function for_event($event) { unset($event); return ['announcements' => 'inherit', 'reminders' => 'inherit']; }
}
final class IARF_Cal_Helpers {
    /** The mail itself is out of scope here: each reminder answers with the outcome the test set for its ID. */
    public static function send_event_reminder_notification($notification, $event) {
        unset($event);
        $id = (int) $notification->id;
        $GLOBALS['retry_test']['calls'][$id] = ($GLOBALS['retry_test']['calls'][$id] ?? 0) + 1;
        return 'ok' === ($GLOBALS['retry_test']['outcomes'][$id] ?? 'ok');
    }
}

function retry_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar reminder retry test failed: {$message}\n");
        exit(1);
    }
}

/** Load the production queue sweep from iarf-cal.php without booting the whole Calendar. */
function retry_load_callback(string $source): void {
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

require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', by_rule INTEGER NOT NULL DEFAULT 0, created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$now = time();
$future = gmdate('Y-m-d H:i:s', $now + 30 * DAY_IN_SECONDS);
$soon = gmdate('Y-m-d H:i:s', $now + 3 * MINUTE_IN_SECONDS);
foreach ([
    ['id' => 1, 'title' => 'Open lecture', 'start_date' => $future],
    ['id' => 2, 'title' => 'Starts in three minutes', 'start_date' => $soon],
    ['id' => 3, 'title' => 'Moved lecture', 'start_date' => $future],
] as $event) {
    $db->insert('wp_iarf_cal_events', $event + ['description' => '', 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null, 'allowed_users' => null, 'created_by' => 1, 'slug' => 'event-' . $event['id'], 'online_link' => '']);
}

/** Queue one reminder that is due now, for an anonymous subscriber unless the row says otherwise. */
function retry_insert(Calendar_Reminder_Sqlite_Database $db, array $row): void {
    $db->insert('wp_iarf_cal_notifications', $row + [
        'event_id' => 1, 'email' => 'member@example.test', 'user_id' => 0, 'notify_at' => '2000-01-01 00:00:00',
        'remind_before' => 60, 'status' => 'pending', 'attempts' => 0, 'token' => 't' . $row['id'],
        'type' => 'individual', 'by_rule' => 0,
    ]);
}
$status = static fn(int $id): string => (string) $GLOBALS['wpdb']->scalar("SELECT status FROM wp_iarf_cal_notifications WHERE id = {$id}");
$attempts = static fn(int $id): int => (int) $GLOBALS['wpdb']->scalar("SELECT attempts FROM wp_iarf_cal_notifications WHERE id = {$id}");
$notify_at = static fn(int $id): int => strtotime((string) $GLOBALS['wpdb']->scalar("SELECT notify_at FROM wp_iarf_cal_notifications WHERE id = {$id}") . ' UTC');
$calls = static fn(int $id): int => $GLOBALS['retry_test']['calls'][$id] ?? 0;
$make_due = static fn(int $id) => $GLOBALS['wpdb']->update('wp_iarf_cal_notifications', ['notify_at' => '2000-01-01 00:00:00'], ['id' => $id]);
$near = static fn(int $timestamp, int $expected): bool => abs($timestamp - $expected) <= 60;

$source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php');
retry_load_callback($source);

retry_assert(method_exists('IARF_Cal_Database', 'reminder_retry_wait_minutes'), 'The retry waits must be stated in one place.');
retry_assert([5, 30, 120, null] === array_map(static fn(int $attempt) => IARF_Cal_Database::reminder_retry_wait_minutes($attempt), [1, 2, 3, 4]), 'A failed attempt must wait 5, 30 and 120 minutes, then give up.');

// A failed send goes back to the queue for a later try, and the attempt is counted.
$log = tempnam(sys_get_temp_dir(), 'calendar-retry-');
ini_set('error_log', $log);
retry_insert($db, ['id' => 10, 'email' => 'anonymous@example.test']);
$GLOBALS['retry_test']['outcomes'][10] = 'fail';
iarf_cal_process_notifications();
retry_assert('pending' === $status(10) && 1 === $attempts(10), 'A failed send must go back to pending with one attempt counted.');
retry_assert($near($notify_at(10), $now + 5 * MINUTE_IN_SECONDS), 'The first retry must wait five minutes.');
retry_assert(1 === $calls(10), 'The first send must have been tried once.');

// A retry that is not yet due is not sent.
iarf_cal_process_notifications();
retry_assert(1 === $calls(10), 'A waiting retry must not be sent before its time.');

// Each later failure waits longer, and the fourth failure gives the reminder up with one line in the log.
$make_due(10);
iarf_cal_process_notifications();
retry_assert('pending' === $status(10) && 2 === $attempts(10) && $near($notify_at(10), time() + 30 * MINUTE_IN_SECONDS), 'The second failure must wait thirty minutes.');
$make_due(10);
iarf_cal_process_notifications();
retry_assert('pending' === $status(10) && 3 === $attempts(10) && $near($notify_at(10), time() + 120 * MINUTE_IN_SECONDS), 'The third failure must wait a hundred and twenty minutes.');
$make_due(10);
iarf_cal_process_notifications();
retry_assert('failed' === $status(10) && 4 === $attempts(10) && 4 === $calls(10), 'After three retries the reminder must be given up as failed.');
$make_due(10);
iarf_cal_process_notifications();
retry_assert(4 === $calls(10), 'A reminder given up must not be sent again.');
$logged = (string) file_get_contents($log);
retry_assert(1 === substr_count($logged, 'reminder 10 ') && str_contains($logged, 'given up'), 'Giving up must write one line in the log.');

// A reminder that succeeds on a retry ends as sent.
retry_insert($db, ['id' => 11, 'email' => 'retried@example.test']);
$GLOBALS['retry_test']['outcomes'][11] = 'fail';
iarf_cal_process_notifications();
$make_due(11);
$GLOBALS['retry_test']['outcomes'][11] = 'ok';
iarf_cal_process_notifications();
retry_assert('sent' === $status(11) && 2 === $attempts(11) && 2 === $calls(11), 'A reminder that succeeds on a retry must end as sent.');

// A retry that would fall after the event has started is not queued.
retry_insert($db, ['id' => 12, 'event_id' => 2, 'email' => 'late@example.test']);
$GLOBALS['retry_test']['outcomes'][12] = 'fail';
iarf_cal_process_notifications();
retry_assert('failed' === $status(12) && 1 === $attempts(12), 'A retry after the start of the event must not be queued.');

// Two runs: an overlapping run holding an old copy of the queue cannot claim a retry that is still waiting.
retry_insert($db, ['id' => 13, 'email' => 'overlap@example.test']);
$GLOBALS['retry_test']['outcomes'][13] = 'fail';
iarf_cal_process_notifications();
retry_assert(IARF_Cal_Database::notifications_count_tries(), 'The queue with the attempts column must report that it counts tries.');
retry_assert(!IARF_Cal_Database::claim_notification(13, true), 'A run holding an old copy of the queue must not claim a retry that is still waiting.');
retry_assert('pending' === $status(13) && 1 === $attempts(13), 'A refused claim must leave the waiting retry as it was.');
$make_due(13);
retry_assert(IARF_Cal_Database::claim_notification(13, true), 'The first claim on a due retry must succeed.');
retry_assert(!IARF_Cal_Database::claim_notification(13, true), 'A second claim on the same due retry must fail.');
retry_assert(2 === $attempts(13), 'Each successful claim must count as one attempt.');

// A signed-in member whose reminder the ledger already holds as sent is not mailed again when the claim is released.
$identity = iarf_calendar_timed_delivery_identity('event', 1, $future, 60);
$GLOBALS['retry_test']['ledger'][implode(':', [$identity['source_type'], $identity['source_id'], 7, 'email'])] = 'sent';
retry_insert($db, [
    'id' => 20, 'user_id' => 7, 'email' => 'member@example.test', 'status' => 'sending',
    'claimed_at' => gmdate('Y-m-d H:i:s', $now - 20 * MINUTE_IN_SECONDS), 'attempts' => 1,
]);
iarf_cal_process_notifications();
retry_assert(0 === $calls(20), 'A reminder the ledger holds as sent must not be mailed again.');
retry_assert('sent' === $status(20), 'A reminder the ledger holds as sent must end as sent when its claim is released.');

// Moving the event moves a waiting retry to the new start, and its tries start again.
retry_insert($db, ['id' => 30, 'event_id' => 3, 'email' => 'moved@example.test', 'status' => 'pending', 'attempts' => 2, 'notify_at' => gmdate('Y-m-d H:i:s', $now + 30 * MINUTE_IN_SECONDS)]);
$new_start = gmdate('Y-m-d H:i:s', $now + 10 * DAY_IN_SECONDS);
retry_assert(IARF_Cal_Database::reschedule_event_reminders(3, $new_start), 'Moving the event must succeed.');
retry_assert('pending' === $status(30) && 0 === $attempts(30) && $near($notify_at(30), strtotime($new_start . ' UTC') - 60 * MINUTE_IN_SECONDS), 'A waiting retry must move to the new start with its tries reset.');

// If the moved reminder's time has already passed, it waits as expired and is not sent.
IARF_Cal_Database::reschedule_event_reminders(3, gmdate('Y-m-d H:i:s', $now + 30 * MINUTE_IN_SECONDS));
retry_assert('reschedule_expired' === $status(30), 'A moved retry whose time has passed must wait as expired.');
iarf_cal_process_notifications();
retry_assert(0 === $calls(30), 'An expired reminder must not be sent.');

// A queue without the tries column, as on a site whose tables were upgraded by hand. Reminders are still claimed and
// sent as before, a failed one is marked failed with a line in the log instead of being retried, and moving the event
// touches no column that is missing. A column added by hand is counted from the next run.
$legacy = new Calendar_Reminder_Sqlite_Database();
$legacy->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', by_rule INTEGER NOT NULL DEFAULT 0, created_at TEXT);
SQL);
foreach ([
    ['id' => 1, 'title' => 'Open lecture', 'start_date' => $future],
    ['id' => 3, 'title' => 'Moved lecture', 'start_date' => $future],
] as $event) {
    $legacy->insert('wp_iarf_cal_events', $event + ['description' => '', 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null, 'allowed_users' => null, 'created_by' => 1, 'slug' => 'event-' . $event['id'], 'online_link' => '']);
}
$legacy_insert = static function (array $row) use ($legacy): void {
    $legacy->insert('wp_iarf_cal_notifications', $row + [
        'event_id' => 1, 'email' => 'member@example.test', 'user_id' => 0, 'notify_at' => '2000-01-01 00:00:00',
        'remind_before' => 60, 'status' => 'pending', 'token' => 'legacy' . $row['id'], 'type' => 'individual', 'by_rule' => 0,
    ]);
};
$GLOBALS['wpdb'] = $legacy;
retry_assert(!IARF_Cal_Database::notifications_count_tries(), 'A queue without the column must report that it does not count tries.');

$legacy_insert(['id' => 101, 'email' => 'sent@example.test']);
$legacy_insert(['id' => 102, 'email' => 'failing@example.test']);
$legacy_insert(['id' => 104, 'event_id' => 3, 'email' => 'moved@example.test', 'notify_at' => gmdate('Y-m-d H:i:s', $now + 30 * MINUTE_IN_SECONDS)]);
$legacy_insert(['id' => 105, 'email' => 'early@example.test', 'notify_at' => $future]);
$GLOBALS['retry_test']['outcomes'][101] = 'ok';
$GLOBALS['retry_test']['outcomes'][102] = 'fail';
iarf_cal_process_notifications();
retry_assert('sent' === $status(101) && 1 === $calls(101), 'A reminder must still be sent on a queue without the column.');
retry_assert('failed' === $status(102) && 1 === $calls(102), 'A failed reminder on a queue without the column must be marked failed, not retried.');
$logged = (string) file_get_contents($log);
retry_assert(str_contains($logged, 'reminder 102 could not be sent and was marked failed'), 'A reminder marked failed without the column must say so in the log.');

// The claim works as before without counting tries, and still refuses a reminder whose time has moved on.
$legacy_insert(['id' => 103, 'email' => 'claimed@example.test']);
retry_assert(IARF_Cal_Database::claim_notification(103), 'A due reminder must be claimed on a queue without the column.');
retry_assert('sending' === $status(103) && !IARF_Cal_Database::claim_notification(103), 'A second claim of the same reminder must fail on a queue without the column.');
retry_assert(!IARF_Cal_Database::claim_notification(105), 'A reminder that is not yet due must not be claimed on a queue without the column.');

// Moving the event works without the column.
$legacy_start = gmdate('Y-m-d H:i:s', $now + 10 * DAY_IN_SECONDS);
retry_assert(IARF_Cal_Database::reschedule_event_reminders(3, $legacy_start), 'Moving an event must succeed on a queue without the column.');
retry_assert('pending' === $status(104) && $near($notify_at(104), strtotime($legacy_start . ' UTC') - 60 * MINUTE_IN_SECONDS), 'A waiting reminder must move with its event on a queue without the column.');

// The column added by hand is counted from the next run.
$legacy->exec_schema("ALTER TABLE wp_iarf_cal_notifications ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0");
retry_assert(IARF_Cal_Database::notifications_count_tries(), 'A column added by hand must be seen by the next run.');
$legacy_insert(['id' => 106, 'email' => 'added@example.test']);
$GLOBALS['retry_test']['outcomes'][106] = 'fail';
iarf_cal_process_notifications();
retry_assert('pending' === $status(106) && 1 === $attempts(106), 'Once the column is there, a failed reminder must wait for a retry and count the try.');

ini_set('error_log', '');
unlink($log);
echo "Calendar reminder retry test passed.\n";
