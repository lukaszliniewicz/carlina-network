<?php
/**
 * The reminder window job queues category reminders for each series occurrence and group reminders for each event
 * whose group admin set a rule, for the coming days. A group rule is only kept when a group admin saves it. The job
 * only adds rows, and a reminder that already exists in any status is never queued again.
 *
 * Run with: php tests/calendar_reminder_window_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

$GLOBALS['window_test'] = array('user' => 0, 'scheduled' => array());

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function get_option($name, $default = false) { return 'iarf_cal_worship_category_id' === $name ? 5 : $default; }
function get_current_user_id() { return (int) $GLOBALS['window_test']['user']; }
function groups_is_user_member($user_id, $group_id) { return 10 === (int) $group_id && in_array((int) $user_id, $GLOBALS['window_test']['members'] ?? array(1, 2), true); }
function get_userdata($user_id) {
    $email = array(1 => 'ann@example.test', 2 => 'ben-new@example.test')[(int) $user_id] ?? null;
    return null === $email ? false : (object) array('ID' => (int) $user_id, 'user_email' => $email);
}
function groups_is_user_admin($user_id, $group_id) { return 5 === (int) $user_id && 10 === (int) $group_id; }
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    $GLOBALS['window_test']['scheduled'][] = array($hook, $args, $delay, $group);
    return true;
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

/** Only the answer the window job reads: event 99 has its publication set to suppress reminders. */
final class IARF_LMS_Publication_Notification_Policy {
    public static function for_event($event) {
        return array('announcements' => 'inherit', 'reminders' => 99 === (int) $event->id ? 'suppress' : 'inherit');
    }
}

function window_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar reminder window test failed: {$message}\n");
        exit(1);
    }
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, user_email TEXT NOT NULL);
CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_confirmed INTEGER NOT NULL DEFAULT 1, is_banned INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '', title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, organisers TEXT, recurrence_id TEXT, recurrence_type TEXT, group_reminder_choice TEXT, group_reminder_by_admin INTEGER);
CREATE TABLE wp_iarf_cal_reminder_subscriptions (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '', email TEXT NOT NULL, user_id INTEGER NOT NULL DEFAULT 0, categories TEXT, organisers TEXT, remind_before INTEGER NOT NULL DEFAULT 0, timezone TEXT NOT NULL DEFAULT 'UTC', token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active');
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', by_rule INTEGER NOT NULL DEFAULT 0, created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$now = strtotime('2026-12-25 12:00:00 UTC');
$day = DAY_IN_SECONDS;
$at = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', $now + $seconds);

foreach (array(1 => 'ann@example.test', 2 => 'ben@example.test', 3 => 'cara@example.test', 4 => 'dee@example.test', 5 => 'admin@example.test') as $id => $email) {
    $db->insert('wp_users', array('ID' => $id, 'user_email' => $email));
}
// Group 10: Ann and Ben are confirmed members; Cara is banned and Dee has not confirmed.
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 1, 'is_confirmed' => 1, 'is_banned' => 0));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 2, 'is_confirmed' => 1, 'is_banned' => 0));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 3, 'is_confirmed' => 1, 'is_banned' => 1));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 4, 'is_confirmed' => 0, 'is_banned' => 0));

$event_rows = array(
    // Series occurrence in the window: category subscribers get their reminders.
    array('id' => 1, 'start' => $at(2 * $day), 'recurrence_id' => 'S1'),
    // Series occurrence beyond the window: nothing yet.
    array('id' => 2, 'start' => $at(20 * $day), 'recurrence_id' => 'S1'),
    // Series occurrence starting soon: both reminder times have passed.
    array('id' => 3, 'start' => $at(30 * 60), 'recurrence_id' => 'S1'),
    // Single group event with a rule set by the group admin: members get one reminder.
    array('id' => 4, 'start' => $at(2 * $day), 'working_group_id' => 10, 'group_reminder_choice' => '60', 'group_reminder_by_admin' => 1),
    // Single group event whose rule was not set by an admin: nothing.
    array('id' => 5, 'start' => $at(2 * $day), 'working_group_id' => 10, 'group_reminder_choice' => '60', 'group_reminder_by_admin' => 0),
    // Single group event with every lead time: the 7-day lead has already passed.
    array('id' => 6, 'start' => $at(2 * $day), 'working_group_id' => 10, 'group_reminder_choice' => 'all', 'group_reminder_by_admin' => 1),
    // Series occurrence whose publication suppresses reminders: nothing.
    array('id' => 99, 'start' => $at(2 * $day), 'recurrence_id' => 'S2'),
    // Series occurrence inside a working group: category subscribers are not reminded for group events.
    array('id' => 8, 'start' => $at(2 * $day), 'recurrence_id' => 'S3', 'working_group_id' => 10),
);
foreach ($event_rows as $row) {
    $row['start_date'] = $row['start'];
    unset($row['start']);
    $inserted = $db->insert('wp_iarf_cal_events', $row + array(
        'title' => 'Event ' . $row['id'], 'description' => '', 'event_timezone' => 'UTC', 'status' => 'approved',
        'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'allowed_users' => null, 'created_by' => 1,
        'slug' => 'event-' . $row['id'], 'online_link' => '', 'organisers' => '', 'recurrence_type' => null,
        'recurrence_id' => $row['recurrence_id'] ?? null, 'working_group_id' => $row['working_group_id'] ?? null,
        'group_reminder_choice' => $row['group_reminder_choice'] ?? null, 'group_reminder_by_admin' => $row['group_reminder_by_admin'] ?? 0,
    ));
    window_assert(false !== $inserted, 'Event fixture ' . $row['id'] . ' must be stored.');
}

$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 1, 'email' => 'ann@example.test', 'user_id' => 1, 'categories' => '3', 'organisers' => '', 'remind_before' => 60, 'status' => 'active'));
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 2, 'email' => 'ben@example.test', 'user_id' => 2, 'categories' => '3', 'organisers' => '', 'remind_before' => 1440, 'status' => 'active'));
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 3, 'email' => 'cy@example.test', 'user_id' => 0, 'categories' => '9', 'organisers' => '', 'remind_before' => 60, 'status' => 'active'));
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 4, 'email' => 'dee@example.test', 'user_id' => 4, 'categories' => '3', 'organisers' => '', 'remind_before' => 60, 'status' => 'unsubscribed'));

// First run: 2 category reminders for event 1, 2 group reminders for event 4 and 4 for event 6.
$queued = IARF_Cal_Database::refresh_reminder_window($now);
window_assert(8 === $queued, 'The first run must queue 8 reminders, got ' . var_export($queued, true) . '.');

$ann_series = $db->get_row("SELECT notify_at, type FROM wp_iarf_cal_notifications WHERE event_id = 1 AND email = 'ann@example.test'");
window_assert(null !== $ann_series && 'individual' === $ann_series->type, 'A series occurrence in the window must remind its category subscriber.');
window_assert($at(2 * $day - 3600) === $ann_series->notify_at, 'A category reminder must be due one lead before the occurrence starts.');
window_assert(1 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id = 1 AND email = 'ben@example.test'"), 'Each subscriber must get the reminder for its own lead time.');
window_assert(0 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id IN (2, 3, 5, 8, 99)"), 'Occurrences beyond the window, starting too soon, without a rule, in a group or suppressed must get no rows.');
window_assert(0 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE email = 'cy@example.test' OR email = 'dee@example.test'"), 'Subscribers in other categories or who have unsubscribed must get no rows.');
window_assert(2 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id = 4 AND type = 'group'"), 'A group rule must reach each confirmed member once.');
window_assert(4 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id = 6 AND type = 'group'"), 'An every-lead rule must queue each lead that is still ahead.');
window_assert(0 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE email IN ('cara@example.test', 'dee@example.test') AND type = 'group'"), 'Banned and unconfirmed members must not get group reminders.');

// A second run adds nothing, and a reminder that was sent is not queued again.
window_assert(0 === IARF_Cal_Database::refresh_reminder_window($now), 'A run with nothing new must queue nothing.');
$db->update('wp_iarf_cal_notifications', array('status' => 'sent'), array('event_id' => 1, 'email' => 'ann@example.test'));
window_assert(0 === IARF_Cal_Database::refresh_reminder_window($now), 'A sent reminder must not be queued again.');
window_assert(8 === (int) $db->scalar('SELECT COUNT(*) FROM wp_iarf_cal_notifications'), 'The job must only add rows.');

// Each date of an event with several sessions carries the group's rule and gets its reminders.
$db->insert('wp_iarf_cal_events', array('id' => 11, 'title' => 'Session', 'start_date' => $at(3 * $day), 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'session', 'parent_id' => 12, 'category_id' => 3, 'working_group_id' => 10, 'group_reminder_choice' => '1440', 'group_reminder_by_admin' => 1));
$db->insert('wp_iarf_cal_events', array('id' => 12, 'title' => 'Course', 'start_date' => $at(3 * $day), 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'parent', 'category_id' => 3, 'working_group_id' => 10, 'group_reminder_choice' => '1440', 'group_reminder_by_admin' => 1));
window_assert(2 === IARF_Cal_Database::refresh_reminder_window($now), 'A session must remind each member once, and its parent nobody.');
window_assert(2 === (int) $db->scalar('SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id = 11'), 'The reminders must belong to the session.');

// A queued reminder is sent only while its rule still asks for it.
$row = static fn(string $where) => $db->get_row("SELECT * FROM wp_iarf_cal_notifications WHERE $where LIMIT 1");
$event = static fn(int $id) => $db->get_row("SELECT * FROM wp_iarf_cal_events WHERE id = $id");
$wanted = static fn(object $reminder): bool => IARF_Cal_Database::reminder_still_wanted($reminder, $event((int) $reminder->event_id));
$group_row = $row("event_id = 4 AND user_id = 1");
window_assert($wanted($group_row), 'A group reminder must go out while the rule stands.');
$GLOBALS['window_test']['members'] = array(2);
window_assert(!$wanted($group_row), 'A person who has left the group must get none, whoever may see the event.');
unset($GLOBALS['window_test']['members']);
$db->update('wp_iarf_cal_events', array('group_reminder_choice' => '1440'), array('id' => 4));
window_assert(!$wanted($group_row), 'A lead the group admin has given up must not be sent.');
$db->update('wp_iarf_cal_events', array('group_reminder_choice' => null, 'group_reminder_by_admin' => 0), array('id' => 4));
window_assert(!$wanted($group_row), 'A rule the group admin has stopped must send nothing.');

// Ben's account has a new address, and his rule still has the old one: the rule is his all the same.
$ben_row = $row("event_id = 1 AND user_id = 2");
window_assert($wanted($ben_row), 'A category reminder must go out while the rule stands.');
$ben_rule = IARF_Cal_Database::get_reminder_rule(2, 'ben-new@example.test');
window_assert($ben_rule && 2 === (int) $ben_rule->id, 'An account\'s rule must be found by the account.');
window_assert(3 === (int) IARF_Cal_Database::get_reminder_rule(0, 'cy@example.test')->id, 'A subscriber without an account must be found by address.');

// Ben chooses one hour in place of one day. The queued reminder moves; one he set for the event himself stays.
$db->insert('wp_iarf_cal_notifications', array('event_id' => 6, 'email' => 'ben@example.test', 'user_id' => 2, 'notify_at' => $at($day), 'remind_before' => 1440, 'token' => 't', 'type' => 'individual', 'by_rule' => 0));
$future = gmdate('Y-m-d H:i:s', time() + 5 * $day);
$db->update('wp_iarf_cal_events', array('start_date' => $future), array('id' => 1));
$choice = array('categories' => array(3), 'organisers' => array(), 'remind_before' => 60, 'timezone' => 'UTC');
window_assert(false !== IARF_Cal_Database::add_or_update_reminder_subscription('ben@example.test', 2, $choice), 'Ben must be able to change his rule.');
$moved = $row("id = " . (int) $ben_row->id);
window_assert(60 === (int) $moved->remind_before && gmdate('Y-m-d H:i:s', strtotime($future . ' UTC') - 3600) === $moved->notify_at, 'A queued reminder must move to the new lead.');
window_assert($wanted($moved) && !$wanted($ben_row), 'The new lead must be sent and the old one not.');
$own = $row("event_id = 6 AND type = 'individual' AND user_id = 2");
window_assert(1440 === (int) $own->remind_before && $wanted($own), 'A reminder set for one event must stay as it is.');
$db->update('wp_iarf_cal_reminder_subscriptions', array('categories' => '9'), array('id' => 2));
window_assert(!$wanted($moved), 'A category Ben no longer follows must not be sent.');
$db->update('wp_iarf_cal_reminder_subscriptions', array('categories' => '3', 'status' => 'unsubscribed'), array('id' => 2));
window_assert(!$wanted($moved) && $wanted($own), 'After an unsubscribe only the reminders Ben set himself must be sent.');

// Setting a reminder for an event that the rule has queued already makes it Ben's own.
IARF_Cal_Database::add_notification(1, 'ben@example.test', 2, $moved->notify_at, 'individual', 60, true);
window_assert(1 === (int) $row('id = ' . (int) $moved->id)->by_rule, 'The rule must leave its own reminder as it is.');
IARF_Cal_Database::add_notification(1, 'ben@example.test', 2, $moved->notify_at, 'individual', 60);
window_assert(0 === (int) $row('id = ' . (int) $moved->id)->by_rule, 'The member\'s own choice must take the reminder over.');
$GLOBALS['window_test']['scheduled'] = array();

// A timetable of worship services brings no reminders, and another category full of dates no more than five a day.
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 9, 'email' => 'eve@example.test', 'user_id' => 0, 'categories' => '5,6', 'organisers' => '', 'remind_before' => 60, 'status' => 'active'));
foreach (range(100, 139) as $id) {
    $db->insert('wp_iarf_cal_events', array('id' => $id, 'title' => 'Date', 'start_date' => $at(4 * $day + ($id - 100) * 60), 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'single', 'recurrence_id' => 'T' . $id, 'category_id' => $id < 120 ? 5 : 6));
}
IARF_Cal_Database::refresh_reminder_window($now);
window_assert(0 === (int) $db->scalar('SELECT COUNT(*) FROM wp_iarf_cal_notifications n INNER JOIN wp_iarf_cal_events e ON e.id = n.event_id WHERE e.category_id = 5'), 'Worship services must not bring reminders.');
window_assert(5 === (int) $db->scalar("SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE email = 'eve@example.test'"), 'One rule must bring no more than five reminders a day.');
$db->insert('wp_iarf_cal_events', array('id' => 140, 'title' => 'Next day', 'start_date' => $at(5 * $day), 'event_timezone' => 'UTC', 'status' => 'approved', 'event_type' => 'single', 'recurrence_id' => 'T140', 'category_id' => 6));
window_assert(1 === IARF_Cal_Database::refresh_reminder_window($now), 'The next day must have its own five.');
$GLOBALS['window_test']['scheduled'] = array();

// The group rule an admin saves is kept; anything else is not.
$GLOBALS['window_test']['user'] = 5;
window_assert(array('group_reminder_choice' => '60', 'group_reminder_by_admin' => 1) === IARF_Cal_Database::group_reminder_rule('60', 10), 'A group admin\'s choice must be stored and marked as an admin\'s.');
window_assert(array('group_reminder_choice' => null, 'group_reminder_by_admin' => 0) === IARF_Cal_Database::group_reminder_rule('', 10), 'An admin\'s empty choice must clear the rule.');
window_assert(array() === IARF_Cal_Database::group_reminder_rule('60', 11), 'A group the user does not administer must leave the rule alone.');
$GLOBALS['window_test']['user'] = 1;
window_assert(array() === IARF_Cal_Database::group_reminder_rule('60', 10), 'A member who is not an admin must not store a group rule.');

// A save queues the job, so a new rule reaches its coming reminders without waiting for the daily run.
IARF_Cal_Database::queue_reminder_window_refresh();
window_assert(array(array('iarf_cal_refresh_reminder_window', array(), 0, 'iarf-calendar')) === $GLOBALS['window_test']['scheduled'], 'A save must queue the window job in the calendar group.');

echo "Calendar reminder window test passed.\n";
