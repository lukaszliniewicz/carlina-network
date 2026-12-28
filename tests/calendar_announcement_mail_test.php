<?php
/**
 * What the calendar's announcement mails say, and to whom.
 *
 * Recipients are the same as before: subscribers who are active, account holders who may see the event, and group
 * members who are confirmed and not banned. Each mail is written in the recipient's own language, with its date in the
 * site's date format and the time in the zone it is shown in, named. A multi-session group event names its sessions.
 * The description is cut by characters, not bytes, so a cut never splits a letter.
 *
 * Run with: php tests/calendar_announcement_mail_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$GLOBALS['mail_test'] = array(
    'mail' => array(),
    'sent' => array(),
    'ledger' => array(),
);

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { unset($special, $extra); return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function iarf_cal_bump_public_cache_version() {}
function maybe_unserialize($value) { return is_string($value) && preg_match('/^[aObidsN]:/', $value) ? unserialize($value) : $value; }
function get_option($name, $default = false) {
    $defaults = array('date_format' => 'F j, Y', 'time_format' => 'g:i a');
    $value = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
    if (null === $value || false === $value) {
        return $defaults[$name] ?? $default;
    }
    return maybe_unserialize($value);
}
function update_option($name, $value, $autoload = null) {
    unset($autoload);
    delete_option($name);
    $GLOBALS['wpdb']->insert('wp_options', array('option_name' => $name, 'option_value' => serialize($value), 'autoload' => 'no'));
    return true;
}
function delete_option($name) {
    $GLOBALS['wpdb']->delete('wp_options', array('option_name' => $name));
    return true;
}
function home_url($path = '') { return 'https://network.example.test' . $path; }
function site_url($path = '') { return 'https://network.example.test' . $path; }
function add_query_arg(...$args) { return 'https://network.example.test/?' . http_build_query($args[0] ?? array()); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_html__($text, $domain = 'default') { unset($domain); return $text; }
function __($text, $domain = 'default') { unset($domain); return $text; }
function _x($text, $context = '', $domain = 'default') { unset($context, $domain); return $text; }
function iarf_member_message_timezone(int $user_id): array {
    $calendar_zones = array(1 => 'Europe/Warsaw');
    return isset($calendar_zones[$user_id]) ? array('zone' => $calendar_zones[$user_id], 'source' => 'calendar') : array('zone' => 'UTC', 'source' => 'utc');
}
function wp_strip_all_tags($text, $remove_breaks = false) { unset($remove_breaks); return trim(strip_tags((string) $text)); }
function wp_kses_post($text) { return (string) $text; }
function get_permalink($post = 0) { unset($post); return 'https://network.example.test/event/'; }
function current_time($type, $gmt = 0) { unset($type, $gmt); return gmdate('Y-m-d H:i:s'); }
function wp_timezone_string() { return 'UTC'; }
function trailingslashit($value) { return rtrim((string) $value, '/\\') . '/'; }
function get_bloginfo($show = '') { unset($show); return 'Network'; }
function wp_date($format, $timestamp = null, $timezone = null) {
    $date = new DateTime('@' . (int) ($timestamp ?? time()));
    $date->setTimezone($timezone instanceof DateTimeZone ? $timezone : new DateTimeZone('UTC'));
    return $date->format((string) $format);
}
function user_can($user_id, $capability) { unset($user_id, $capability); return false; }
function iarf_get_email_template($args) { return '<html>' . $args['content'] . '</html>'; }

/** Member preferences the mail reads: Ann's account is in Polish and her zone is Warsaw; Ben has neither. */
function get_user_meta($user_id, $key = '', $single = false) {
    unset($single);
    $meta = array(
        1 => array('locale' => 'pl_PL', 'timezone_string' => 'Europe/Warsaw'),
        2 => array('timezone_string' => ''),
    );
    return $meta[(int) $user_id][$key] ?? '';
}
function groups_is_user_member($user_id, $group_id) { return in_array((int) $user_id, array(1, 2), true) && 10 === (int) $group_id; }
function groups_get_group($args) {
    unset($args);
    return (object) array('id' => 10, 'name' => 'Working group', 'slug' => 'working');
}
function bp_get_group_url($group = 0, $path_chunks = array()) {
    unset($path_chunks);
    return 'https://network.example.test/groups/' . $group->slug . '/';
}
function get_userdata($user_id) {
    $users = array(
        1 => array('ID' => 1, 'user_email' => 'ann@example.test', 'display_name' => 'Ann'),
        2 => array('ID' => 2, 'user_email' => 'ben@example.test', 'display_name' => 'Ben'),
        3 => array('ID' => 3, 'user_email' => 'cara@example.test', 'display_name' => 'Cara'),
    );
    return isset($users[(int) $user_id]) ? (object) $users[(int) $user_id] : false;
}
function get_user_by($field, $value) {
    foreach (array(1, 2, 3) as $id) {
        $user = get_userdata($id);
        if ('email' === $field && $user && $user->user_email === $value) {
            return $user;
        }
    }
    return false;
}
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    unset($hook, $args, $delay, $group);
    return true;
}
/** Runs the callback the first time a key is seen, as the real delivery ledger does. */
function iarf_notification_deliver_once($source_type, $source_id, $recipient_id, $channel, $callback) {
    $key = implode(':', array($source_type, $source_id, $recipient_id, $channel));
    if (isset($GLOBALS['mail_test']['ledger'][$key])) {
        return true;
    }
    $GLOBALS['mail_test']['ledger'][$key] = true;
    return (bool) $callback();
}

final class IARF_Outbound_Email {
    public array $args;
    public function __construct(array $args) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
    /** Records what each mail says, and the locale it was written in. */
    public static function dispatch($email) {
        $args = $email->args;
        $GLOBALS['mail_test']['mail'][] = array(
            'to' => $args['to'],
            'subject' => $args['subject'],
            'plain' => $args['plain_text'],
            'html' => $args['html'],
            'locale' => IARF_Mail_Locale::active_locale(),
        );
        return true;
    }
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';

function mail_test_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar announcement mail test failed: {$message}\n");
        exit(1);
    }
}

/** The mails sent to one address with one subject, across every run of the test. */
function mail_test_sent(string $address, string $subject): array {
    return array_values(array_filter($GLOBALS['mail_test']['sent'], static fn($mail) => $mail['to'] === $address && $mail['subject'] === $subject));
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, wp_post_id INTEGER NULL, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, organisers TEXT, recurrence_id TEXT, recurrence_type TEXT, all_day INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
CREATE TABLE wp_iarf_cal_event_tags (id INTEGER PRIMARY KEY, event_id INTEGER NOT NULL, tag TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, status TEXT);
CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_confirmed INTEGER NOT NULL DEFAULT 1, is_banned INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$event_row = static fn(int $id, array $extra = array()) => $extra + array(
    'id' => $id, 'title' => 'Event ' . $id, 'description' => 'Details', 'start_date' => '2027-01-12 18:00:00', 'event_timezone' => 'UTC',
    'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null,
    'allowed_users' => null, 'created_by' => 99, 'slug' => 'event-' . $id, 'online_link' => '', 'organisers' => '',
    'recurrence_id' => null, 'recurrence_type' => null, 'all_day' => 0,
);
// Event 10: a timed meeting in Warsaw. Event 11: an all-day event. Event 12: a parent with two sessions in Warsaw.
// Event 15: a late call in New York. Event 16: a working group event with two sessions. Event 19: a long description.
$db->insert('wp_iarf_cal_events', $event_row(10, array('title' => 'Timed meeting', 'description' => 'Details of the meeting.', 'event_timezone' => 'Europe/Warsaw')));
$db->insert('wp_iarf_cal_events', $event_row(11, array('title' => 'Festival day', 'start_date' => '2027-02-05 00:00:00', 'all_day' => 1)));
$db->insert('wp_iarf_cal_events', $event_row(12, array('title' => 'Study weekend', 'start_date' => '2027-03-01 09:00:00', 'event_timezone' => 'Europe/Warsaw', 'event_type' => 'parent')));
$db->insert('wp_iarf_cal_events', $event_row(13, array('title' => 'Study weekend: Friday', 'start_date' => '2027-03-05 17:00:00', 'event_timezone' => 'Europe/Warsaw', 'event_type' => 'session', 'parent_id' => 12, 'category_id' => null)));
$db->insert('wp_iarf_cal_events', $event_row(14, array('title' => 'Study weekend: Saturday', 'start_date' => '2027-03-06 09:00:00', 'event_timezone' => 'Europe/Warsaw', 'event_type' => 'session', 'parent_id' => 12, 'category_id' => null)));
$db->insert('wp_iarf_cal_events', $event_row(15, array('title' => 'Late call', 'start_date' => '2027-04-10 23:30:00', 'event_timezone' => 'America/New_York')));
$db->insert('wp_iarf_cal_events', $event_row(16, array('title' => 'Working session', 'start_date' => '2027-03-01 09:00:00', 'event_timezone' => 'Europe/Warsaw', 'event_type' => 'parent', 'category_id' => null, 'working_group_id' => 10)));
$db->insert('wp_iarf_cal_events', $event_row(17, array('title' => 'Working session: Friday', 'start_date' => '2027-03-05 17:00:00', 'event_timezone' => 'Europe/Warsaw', 'event_type' => 'session', 'parent_id' => 16, 'category_id' => null, 'working_group_id' => 10)));
$db->insert('wp_iarf_cal_events', $event_row(18, array('title' => 'Working session: Saturday', 'start_date' => '2027-03-06 09:00:00', 'event_timezone' => 'Europe/Warsaw', 'event_type' => 'session', 'parent_id' => 16, 'category_id' => null, 'working_group_id' => 10)));
// A description of 299 letters and one Polish letter, then more text: cut at 300 bytes it would split that letter.
$db->insert('wp_iarf_cal_events', $event_row(19, array('title' => 'Long description', 'start_date' => '2027-05-01 10:00:00', 'description' => str_repeat('x', 299) . "\u{017C}" . ' more words after it')));

// Ann (account, Polish, Warsaw), Ben (account, English, UTC by default), Cy (no account, New York), Dee (unsubscribed).
$db->insert('wp_iarf_cal_subscriptions', array('id' => 1, 'email' => 'ann@example.test', 'user_id' => 1, 'categories' => '3', 'organisers' => '', 'status' => 'active', 'timezone' => 'Europe/Warsaw'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 2, 'email' => 'ben@example.test', 'user_id' => 2, 'categories' => '3', 'organisers' => '', 'status' => 'active', 'timezone' => 'UTC'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 3, 'email' => 'cy@example.test', 'user_id' => 0, 'categories' => '3', 'organisers' => '', 'status' => 'active', 'timezone' => 'America/New_York'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 4, 'email' => 'dee@example.test', 'user_id' => 4, 'categories' => '3', 'organisers' => '', 'status' => 'unsubscribed', 'timezone' => 'UTC'));

// Working group 10: Ann and Ben are confirmed members, Cara is banned.
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 1, 'is_confirmed' => 1, 'is_banned' => 0));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 2, 'is_confirmed' => 1, 'is_banned' => 0));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 3, 'is_confirmed' => 1, 'is_banned' => 1));

// Category announcements: a timed event, an all-day event, a parent with sessions, a New York event and a long description.
foreach (array(10, 11, 12, 15, 19) as $event_id) {
    $GLOBALS['mail_test']['mail'] = array();
    $kinds = IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event($event_id));
    mail_test_assert(array('category') === $kinds, "Event {$event_id} must start a category announcement.");
    mail_test_assert('done' === IARF_Cal_Helpers::run_announcement_batch($event_id, 'category', 50), "Event {$event_id} must send in one page.");
    $GLOBALS['mail_test']['category_' . $event_id] = $GLOBALS['mail_test']['mail'];
    $GLOBALS['mail_test']['sent'] = array_merge($GLOBALS['mail_test']['sent'], $GLOBALS['mail_test']['mail']);
}

// Recipients, as before: active subscribers only, each once.
$timed = $GLOBALS['mail_test']['category_10'];
$recipients = array_map(static fn($mail) => $mail['to'], $timed);
sort($recipients);
mail_test_assert(array('ann@example.test', 'ben@example.test', 'cy@example.test') === $recipients, 'The timed event must reach the three active subscribers, each once, and not the unsubscribed one: ' . implode(', ', $recipients));

// Subject, as before.
$ben = mail_test_sent('ben@example.test', 'New Network event: Timed meeting');
mail_test_assert(1 === count($ben), 'Ben must get the timed event under its subject, New Network event: Timed meeting.');
$ben_plain = $ben[0]['plain'];
$cy = mail_test_sent('cy@example.test', 'New Network event: Timed meeting');
$ann = mail_test_sent('ann@example.test', 'New Network event: Timed meeting');
mail_test_assert(1 === count($cy) && 1 === count($ann), 'Ann and Cy must each get the timed event under the same subject.');

// Timed event: the date and time in the zone the subscriber chose, with the zone named, in the site's format.
mail_test_assert(str_contains($ben_plain, 'Tue, Jan 12, 2027 7:00 PM CET'), 'Ben, a member with no calendar zone, must see the time in the zone of the event, named: ' . $ben_plain);
mail_test_assert(str_contains($cy[0]['plain'], 'Tue, Jan 12, 2027 1:00 PM EST'), 'Cy, in New York, must see the time in New York with the zone named.');
mail_test_assert(str_contains($ann[0]['plain'], 'Tue, Jan 12, 2027 7:00 PM CET'), 'Ann, in Warsaw, must see the time in Warsaw with the zone named.');

// Language: each mail is written in its recipient's language. Ann's account is Polish; Ben has none, so the site's English.
mail_test_assert('pl_PL' === $ann[0]['locale'], "Ann's mail must be written in her account language, pl_PL, not " . var_export($ann[0]['locale'], true));
mail_test_assert(IARF_Mail_Locale::site_english_locale() === $ben[0]['locale'], "Ben's mail must be written in the site's English, not " . var_export($ben[0]['locale'], true));

// All-day event: the calendar date alone, without a time or a zone.
$festival = mail_test_sent('ben@example.test', 'New Network event: Festival day');
mail_test_assert(1 === count($festival) && str_contains($festival[0]['plain'], 'Date: Fri, Feb 5, 2027'), 'An all-day event must give its date alone.');
mail_test_assert(!str_contains($festival[0]['plain'], 'UTC') && !str_contains($festival[0]['plain'], 'pm'), 'An all-day event must give no time and no zone.');

// Multi-session event: each session with its own date and time in the subscriber's zone.
$study = mail_test_sent('ben@example.test', 'New Network event: Study weekend');
mail_test_assert(1 === count($study), 'Ben must get the study weekend under its subject.');
mail_test_assert(str_contains($study[0]['plain'], 'Study weekend: Friday: Fri, Mar 5, 2027 6:00 PM CET'), 'Each session of a multi-session event must give its own date and time with the zone named.');

// New York event: the subscriber in New York sees the local time with the zone named, and Ben sees UTC.
$late = mail_test_sent('ben@example.test', 'New Network event: Late call');
mail_test_assert(1 === count($late) && str_contains($late[0]['plain'], 'Sat, Apr 10, 2027 7:30 PM EDT'), 'Ben, a member with no calendar zone, must see the late call in the zone of the event, named.');
$late_cy = mail_test_sent('cy@example.test', 'New Network event: Late call');
mail_test_assert(1 === count($late_cy) && str_contains($late_cy[0]['plain'], 'Sat, Apr 10, 2027 7:30 PM EDT'), 'Cy must see the late call at 7:30 pm in New York.');

// Long description: cut by characters, so the Polish letter survives whole and the text stays valid UTF-8.
$long = mail_test_sent('ben@example.test', 'New Network event: Long description');
mail_test_assert(1 === count($long), 'Ben must get the long description under its subject.');
mail_test_assert(str_contains($long[0]['plain'], str_repeat('x', 299) . "\u{017C}..."), 'A long description must be cut after 300 characters, keeping its letters whole.');
mail_test_assert(mb_check_encoding($long[0]['plain'], 'UTF-8') && mb_check_encoding($long[0]['html'], 'UTF-8'), 'A cut description must stay valid UTF-8 in both parts of the mail.');

// Paragraphs in a description: each block ends in a space in the plain text, so its paragraphs do not run together.
$db->insert('wp_iarf_cal_events', $event_row(20, array('title' => 'Two paragraphs', 'start_date' => '2027-05-02 10:00:00', 'description' => '<p>First paragraph.</p><p>Second paragraph.</p>')));
$GLOBALS['mail_test']['mail'] = array();
mail_test_assert(array('category') === IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(20)), 'An event with paragraphs must start a category announcement.');
mail_test_assert('done' === IARF_Cal_Helpers::run_announcement_batch(20, 'category', 50), 'An event with paragraphs must send in one page.');
$paragraphs = array_values(array_filter($GLOBALS['mail_test']['mail'], static fn($mail) => 'ben@example.test' === $mail['to'] && 'New Network event: Two paragraphs' === $mail['subject']));
mail_test_assert(1 === count($paragraphs) && str_contains($paragraphs[0]['plain'], 'First paragraph. Second paragraph.'), 'Paragraphs in a description must stay apart in the plain text, not run together.');

// Group announcement: confirmed, unbanned members only. Its sessions are named by their own titles.
$GLOBALS['mail_test']['mail'] = array();
mail_test_assert(array('group') === IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(16)), 'A working group event must start a group announcement.');
mail_test_assert('done' === IARF_Cal_Helpers::run_announcement_batch(16, 'group', 50), 'A group announcement must finish in one page.');
$GLOBALS['mail_test']['sent'] = array_merge($GLOBALS['mail_test']['sent'], $GLOBALS['mail_test']['mail']);
$group_recipients = array_map(static fn($mail) => $mail['to'], $GLOBALS['mail_test']['mail']);
sort($group_recipients);
mail_test_assert(array('ann@example.test', 'ben@example.test') === $group_recipients, 'A group announcement must reach the confirmed, unbanned members once each: ' . implode(', ', $group_recipients));

$group_ben = mail_test_sent('ben@example.test', 'New event in Working group: Working session');
mail_test_assert(1 === count($group_ben), 'Ben must get the group announcement under its subject.');
mail_test_assert(str_starts_with($group_ben[0]['plain'], 'Dear Ben,'), 'The group announcement must greet the member by name.');
mail_test_assert(str_contains($group_ben[0]['plain'], "- Friday: Fri, Mar 5, 2027 6:00 PM CET\n"), 'A multi-session group event must name its sessions with their dates and times.');
mail_test_assert(str_contains($group_ben[0]['plain'], "- Saturday: Sat, Mar 6, 2027 10:00 AM CET\n"), 'Each session of a group event must be listed.');

$group_ann = mail_test_sent('ann@example.test', 'New event in Working group: Working session');
mail_test_assert(1 === count($group_ann), 'Ann must get the group announcement under its subject.');
mail_test_assert(str_contains($group_ann[0]['plain'], "- Friday: Fri, Mar 5, 2027 6:00 PM CET\n"), 'A group member must see the sessions in their own zone, named.');
mail_test_assert('pl_PL' === $group_ann[0]['locale'], "Ann's group announcement must be written in pl_PL, not " . var_export($group_ann[0]['locale'], true));

echo "Calendar announcement mail test passed.\n";
