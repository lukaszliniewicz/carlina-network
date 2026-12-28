<?php
/**
 * The queued Calendar reminder sweep sends the oldest due reminders first, in batches with a time budget. When
 * rows remain it schedules an immediate follow-up. It claims each row before sending, so two runs never send
 * the same reminder twice, and it logs one line with the number of reminders that came too late.
 *
 * Run with: php tests/calendar_reminder_sweep_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$GLOBALS['sweep_test'] = ['sent' => [], 'scheduled' => [], 'budget' => null];

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) {
    return 'iarf_cal_reminder_send_budget_seconds' === $hook && null !== $GLOBALS['sweep_test']['budget']
        ? $GLOBALS['sweep_test']['budget']
        : $value;
}
function get_option($name, $default = false) { return $default; }
function iarf_reminder_is_suppressed_by_recovery($notify_at) { return false; }
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    $GLOBALS['sweep_test']['scheduled'][] = [$hook, $args, $delay];
    return true;
}
function get_user_by($field, $value) { return false; }
function get_userdata($id) { return $GLOBALS['sweep_test']['users'][(int) $id] ?? false; }
function user_can($user_id, $capability) { return false; }
function current_user_can($capability) { return false; }

require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

final class IARF_LMS_Publication_Notification_Policy {
    public static function for_event($event) { return ['announcements' => 'inherit', 'reminders' => 'inherit']; }
}
final class IARF_Cal_Helpers {
    public static function send_event_reminder_notification($notification, $event) {
        $GLOBALS['sweep_test']['sent'][] = (int) $notification->id;
        return true;
    }
}

function sweep_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar reminder sweep test failed: {$message}\n");
        exit(1);
    }
}

/** Load the production queue sweep from iarf-cal.php without booting the whole Calendar. */
function sweep_load_callback(string $source): void {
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
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, source_type TEXT, source_id INTEGER NOT NULL DEFAULT 0, recurrence_id TEXT, ask_attendance INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$future = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
$past = gmdate('Y-m-d H:i:s', time() - 3600);
foreach ([
    ['id' => 1, 'title' => 'Open lecture', 'start_date' => $future],
    ['id' => 2, 'title' => 'Started already', 'start_date' => $past],
] as $event) {
    $db->insert('wp_iarf_cal_events', $event + ['description' => '', 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null, 'allowed_users' => null, 'created_by' => 1, 'slug' => 'event-' . $event['id'], 'online_link' => '']);
}

// 105 reminders, each one minute apart, all due. The first 100 by sending time are the oldest.
for ($id = 1; $id <= 105; ++$id) {
    $db->insert('wp_iarf_cal_notifications', [
        'id' => $id, 'event_id' => 1, 'email' => "member{$id}@example.test", 'user_id' => 0,
        'notify_at' => gmdate('Y-m-d H:i:s', strtotime('2026-01-01 00:00:00 UTC') + $id * 60),
        'remind_before' => 60, 'status' => 'pending', 'token' => "t{$id}", 'type' => 'individual',
    ]);
}

$source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php');
sweep_load_callback($source);
$statuses = static fn(array $ids) => array_map(static fn($id) => (string) $db->scalar("SELECT status FROM wp_iarf_cal_notifications WHERE id = {$id}"), $ids);

// A run that is out of time claims nothing, leaves every row due and asks for an immediate follow-up.
$GLOBALS['sweep_test']['budget'] = 0;
iarf_cal_process_notifications();
sweep_assert([] === $GLOBALS['sweep_test']['sent'], 'A run that is out of time must not send anything.');
sweep_assert(1 === count($GLOBALS['sweep_test']['scheduled']) && 'iarf_cal_send_notifications_batch' === $GLOBALS['sweep_test']['scheduled'][0][0], 'A run that is out of time must schedule an immediate follow-up.');
sweep_assert(['pending'] === $statuses([1]), 'Rows left by an exhausted budget must stay pending.');

// A batch sends the oldest due rows, and asks for a follow-up because more may be waiting.
$GLOBALS['sweep_test']['budget'] = null;
$GLOBALS['sweep_test']['scheduled'] = [];
iarf_cal_process_notifications();
$sent = $GLOBALS['sweep_test']['sent'];
sweep_assert(range(1, 100) === array_slice($sent, 0, 100) && 100 === count($sent), 'A full batch must send the oldest 100 due reminders, oldest first.');
sweep_assert(1 === count($GLOBALS['sweep_test']['scheduled']), 'A full batch must schedule a follow-up while rows remain.');
sweep_assert(['pending', 'pending', 'pending', 'pending', 'pending'] === $statuses([101, 102, 103, 104, 105]), 'Rows beyond the batch must stay pending for the follow-up.');

// The follow-up sends the rest, and a short batch does not schedule another.
$GLOBALS['sweep_test']['scheduled'] = [];
iarf_cal_process_notifications();
sweep_assert(105 === count($GLOBALS['sweep_test']['sent']) && count(array_unique($GLOBALS['sweep_test']['sent'])) === 105, 'Every reminder must be sent exactly once across runs.');
sweep_assert([] === $GLOBALS['sweep_test']['scheduled'], 'A batch with no rows left must not schedule another follow-up.');

// A reminder whose event has already started is cancelled, and the run logs how many came too late.
$db->insert('wp_iarf_cal_notifications', ['id' => 201, 'event_id' => 2, 'email' => 'late@example.test', 'user_id' => 0, 'notify_at' => '2026-01-01 00:00:00', 'remind_before' => 60, 'status' => 'pending', 'token' => 't201', 'type' => 'individual']);
$log = tempnam(sys_get_temp_dir(), 'calendar-sweep-');
ini_set('error_log', $log);
iarf_cal_process_notifications();
$logged = (string) file_get_contents($log);
unlink($log);
sweep_assert(['cancelled'] === $statuses([201]), 'A reminder for an event that has started must be cancelled.');
sweep_assert(1 === substr_count($logged, 'Calendar:') && str_contains($logged, ' 1 '), 'The run must log one line with the number of reminders that came too late.');

// A row another run has already claimed is not sent again.
$db->insert('wp_iarf_cal_notifications', ['id' => 301, 'event_id' => 1, 'email' => 'claimed@example.test', 'user_id' => 0, 'notify_at' => '2026-01-01 00:00:00', 'remind_before' => 60, 'status' => 'pending', 'token' => 't301', 'type' => 'individual']);
sweep_assert(IARF_Cal_Database::claim_notification(301), 'The first claim on a due reminder must succeed.');
sweep_assert(!IARF_Cal_Database::claim_notification(301), 'A second claim on the same reminder must fail.');
$before = count($GLOBALS['sweep_test']['sent']);
iarf_cal_process_notifications();
sweep_assert($before === count($GLOBALS['sweep_test']['sent']) && ['sending'] === $statuses([301]), 'A reminder claimed by another run must not be sent by this one.');

// A claim a stopped run left behind is released once it is older than fifteen minutes, and the next run sends it. A
// claim made a few minutes ago may belong to a run that is still sending, so it stays as it is.
$db->insert('wp_iarf_cal_notifications', ['id' => 401, 'event_id' => 1, 'email' => 'stale@example.test', 'user_id' => 0, 'notify_at' => '2026-01-01 00:00:00', 'remind_before' => 60, 'type' => 'individual', 'status' => 'sending', 'claimed_at' => gmdate('Y-m-d H:i:s', time() - 20 * MINUTE_IN_SECONDS), 'token' => 'stale']);
$db->insert('wp_iarf_cal_notifications', ['id' => 402, 'event_id' => 1, 'email' => 'fresh@example.test', 'user_id' => 0, 'notify_at' => '2026-01-01 00:00:00', 'remind_before' => 60, 'type' => 'individual', 'status' => 'sending', 'claimed_at' => gmdate('Y-m-d H:i:s', time() - 2 * MINUTE_IN_SECONDS), 'token' => 'fresh']);
iarf_cal_process_notifications();
sweep_assert(in_array(401, $GLOBALS['sweep_test']['sent'], true), 'A claim left by a stopped run must be sent by the next run.');
sweep_assert(!in_array(402, $GLOBALS['sweep_test']['sent'], true) && ['sending'] === $statuses([402]), 'A recent claim must not be released while its run may still be sending.');
sweep_assert(['sent'] === $statuses([401]), 'A released reminder must end as sent.');

// Replies. A member who said they cannot come to the present start of an event is not reminded, and the reminder waits for
// another start, with no failed send. A guest, a member who said yes, and a member whose "no" was for an earlier start are reminded.
$GLOBALS['sweep_test']['users'] = array(
    7 => (object) array( 'ID' => 7, 'user_email' => 'declined@example.test' ),
    8 => (object) array( 'ID' => 8, 'user_email' => 'yes@example.test' ),
    9 => (object) array( 'ID' => 9, 'user_email' => 'moved@example.test' ),
);
$asked_start = gmdate('Y-m-d H:i:s', time() + 20 * 86400);
$old_start   = gmdate('Y-m-d H:i:s', time() + 10 * 86400);
$db->insert('wp_iarf_cal_events', array(
    'id' => 9, 'title' => 'Asked talk', 'start_date' => $asked_start, 'description' => '', 'event_timezone' => 'UTC',
    'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null,
    'allowed_users' => null, 'created_by' => 1, 'slug' => 'asked-talk', 'online_link' => null,
    'source_type' => '', 'source_id' => 0, 'recurrence_id' => null, 'ask_attendance' => 1,
));
IARF_Attendance_Replies::$declined['event:9:7:' . $asked_start] = true;
IARF_Attendance_Replies::$declined['event:9:9:' . $old_start] = true;
foreach ( array(
    array( 'id' => 901, 'email' => 'declined@example.test', 'user_id' => 7 ),
    array( 'id' => 902, 'email' => 'yes@example.test', 'user_id' => 8 ),
    array( 'id' => 903, 'email' => 'guest@example.test', 'user_id' => 0 ),
    array( 'id' => 904, 'email' => 'moved@example.test', 'user_id' => 9 ),
) as $reminder ) {
    $db->insert('wp_iarf_cal_notifications', array(
        'id' => $reminder['id'], 'event_id' => 9, 'email' => $reminder['email'], 'user_id' => $reminder['user_id'],
        'notify_at' => '2026-01-01 00:00:00', 'remind_before' => 60, 'status' => 'pending',
        'token' => 't' . $reminder['id'], 'type' => 'individual',
    ));
}
$sent_before = count($GLOBALS['sweep_test']['sent']);
iarf_cal_process_notifications();
$new_sent = array_slice($GLOBALS['sweep_test']['sent'], $sent_before);
sweep_assert(!in_array(901, $new_sent, true) && ['reschedule_expired'] === $statuses([901]), 'A member who said no for the present start is not reminded, and the reminder waits for another start.');
sweep_assert(in_array(902, $new_sent, true) && in_array(903, $new_sent, true) && in_array(904, $new_sent, true), 'A member who said yes, a guest and a member whose no was for an earlier start are reminded.');
sweep_assert(['sent'] === $statuses([902]) && ['sent'] === $statuses([903]) && ['sent'] === $statuses([904]), 'Those reminders end as sent, none is failed.');

// The event moves: the "no" was for the old start, so the reminder that waited follows, and is sent once it is due.
$later_start = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
sweep_assert(IARF_Cal_Database::reschedule_event_reminders(9, $later_start), 'The reminders of a moved event are moved.');
$db->update('wp_iarf_cal_events', array( 'start_date' => $later_start ), array( 'id' => 9 ));
sweep_assert(['pending'] === $statuses([901]) && ['sent'] === $statuses([902]), 'Only the reminder held back by a no waits for the new start; one already sent is not sent again.');
$db->update('wp_iarf_cal_notifications', array( 'notify_at' => '2026-01-01 00:00:00' ), array( 'id' => 901 ));
iarf_cal_process_notifications();
sweep_assert(901 === end($GLOBALS['sweep_test']['sent']) && ['sent'] === $statuses([901]), 'The member is reminded of the new start.');

echo "Calendar reminder sweep test passed.\n";
