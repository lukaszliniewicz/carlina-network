<?php
/**
 * What the calendar's reminder mails say, and to whom.
 *
 * A reminder goes to the one person it is set for. It gives the start in the zone that person reads times in, named,
 * in the site's date and time formats, and it is written in that person's language. An all-day event's date is its
 * own calendar date, so a reader in a zone behind the event's zone is not shown the day before.
 *
 * Run with: php tests/calendar_reminder_mail_test.php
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
        fwrite(STDERR, "Calendar reminder mail test failed: {$message}\n");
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
// Event 21: a timed reminder for 18:00 UTC in Warsaw. Event 22: an all-day event that starts at 23:00 UTC on 4 February,
// which is 5 February in Warsaw, where the event is held.
$db->insert('wp_iarf_cal_events', $event_row(21, array('title' => 'Timed reminder', 'event_timezone' => 'Europe/Warsaw')));
$db->insert('wp_iarf_cal_events', $event_row(22, array('title' => 'Festival day', 'start_date' => '2027-02-04 23:00:00', 'event_timezone' => 'Europe/Warsaw', 'all_day' => 1)));

// Ann reads times in her account zone, Warsaw. Ben is a member with no account zone, so he reads the event's zone, and the zone
// on his reminder does not count for a member. Cy has no account, so the zone on his reminder applies: New York.
$db->exec_schema('CREATE TABLE wp_iarf_cal_reminder_subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER NULL, email TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'active\', timezone TEXT NOT NULL DEFAULT \'UTC\', created_at TEXT, updated_at TEXT);');
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 1, 'user_id' => 2, 'email' => 'ben@example.test', 'status' => 'active', 'timezone' => 'America/New_York'));
$db->insert('wp_iarf_cal_reminder_subscriptions', array('id' => 2, 'user_id' => 0, 'email' => 'cy@example.test', 'status' => 'active', 'timezone' => 'America/New_York'));

$notice_ann = (object) array('user_id' => 1, 'email' => 'ann@example.test', 'type' => 'personal');
$notice_ben = (object) array('user_id' => 2, 'email' => 'ben@example.test', 'type' => 'personal');
$notice_cy = (object) array('user_id' => 0, 'email' => 'cy@example.test', 'type' => 'personal');

$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_event_reminder_notification($notice_ann, IARF_Cal_Database::get_event(21));
$ann = $GLOBALS['mail_test']['mail'];
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_event_reminder_notification($notice_ben, IARF_Cal_Database::get_event(21));
$ben_timed = $GLOBALS['mail_test']['mail'];
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_event_reminder_notification($notice_ben, IARF_Cal_Database::get_event(22));
$ben_allday = $GLOBALS['mail_test']['mail'];

$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_event_reminder_notification($notice_cy, IARF_Cal_Database::get_event(21));
$cy_timed = $GLOBALS['mail_test']['mail'];

// Who receives it: the one person the reminder is set for, once.
mail_test_assert(1 === count($ann) && 'ann@example.test' === $ann[0]['to'], 'Ann must get her one reminder.');
mail_test_assert(1 === count($ben_timed) && 'ben@example.test' === $ben_timed[0]['to'], 'Ben must get his one reminder.');
mail_test_assert(1 === count($ben_allday) && 'ben@example.test' === $ben_allday[0]['to'], 'Ben must get the all-day reminder once.');

// Timed event, Ann: her zone, named, in the site's formats; subject in her language.
mail_test_assert('Reminder: Timed reminder, Tue, Jan 12, 2027 7:00 PM CET' === $ann[0]['subject'], 'The reminder subject must give the start in her zone, named, in the calendar wording: ' . $ann[0]['subject']);
mail_test_assert(str_contains($ann[0]['plain'], 'The event is scheduled to start on: Tue, Jan 12, 2027 7:00 PM CET.'), 'The start must be in her zone, named, in the site format.');
mail_test_assert('pl_PL' === $ann[0]['locale'], "Ann's reminder must be written in her account language, pl_PL, not " . var_export($ann[0]['locale'], true));

// Timed event, Ben: the zone on his reminder rule, New York, named.
mail_test_assert(str_contains($ben_timed[0]['plain'], 'The event is scheduled to start on: Tue, Jan 12, 2027 7:00 PM CET.'), 'Ben, a member with no calendar zone, must see the start in the zone of the event, named.');
mail_test_assert(str_contains($ben_timed[0]['plain'], 'To stop receiving all automatic reminders'), 'A personal reminder must keep its link to stop automatic reminders.');

// All-day event: its own date, whatever zone the reader is in.
mail_test_assert('Reminder: Festival day, Fri, Feb 5, 2027' === $ben_allday[0]['subject'], 'An all-day reminder must give the event date, February 5, not the reader-zone date: ' . $ben_allday[0]['subject']);
mail_test_assert(str_contains($ben_allday[0]['plain'], 'The event date is: Fri, Feb 5, 2027.'), 'An all-day reminder must state the event date in the event zone.');

mail_test_assert(1 === count($cy_timed) && 'cy@example.test' === $cy_timed[0]['to'], 'A subscriber without an account must get the reminder once.');
mail_test_assert(str_contains($cy_timed[0]['plain'], 'The event is scheduled to start on: Tue, Jan 12, 2027 1:00 PM EST.'), 'A subscriber without an account must see the start in the zone of the reminder, named.');

echo "Calendar reminder mail test passed.\n";
