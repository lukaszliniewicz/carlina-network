<?php
/**
 * New-event announcements go out in pages. Each page is recorded, the next page is queued while recipients remain,
 * account holders are sent through the delivery ledger so a replayed page does not mail them twice, and an event
 * restricted to named people reaches only those people. Each announcement keeps its own state, so an event approved
 * during another event's run is still announced, and deleting an event removes its state.
 *
 * Run with: php tests/calendar_announcement_batch_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$GLOBALS['batch_test'] = array(
    'mail' => array(),
    'scheduled' => array(),
    'ledger' => array(),
    'on_dispatch' => null,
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
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function iarf_cal_bump_public_cache_version() {}
function maybe_unserialize($value) { return is_string($value) && preg_match('/^[aObidsN]:/', $value) ? unserialize($value) : $value; }
/** Options live in the fixture's options table, as they do in WordPress, so the resume query reads the same rows. */
function get_option($name, $default = false) {
    $value = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
    return (null === $value || false === $value) ? $default : maybe_unserialize($value);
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
function wp_date($format, $timestamp = null, $timezone = null) { $date = new DateTime('@' . (int) ($timestamp ?? time())); $date->setTimezone($timezone instanceof DateTimeZone ? $timezone : new DateTimeZone('UTC')); return $date->format((string) $format); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_kses_post($text) { return (string) $text; }
function get_permalink($post = 0) { unset($post); return 'https://network.example.test/event/'; }
function current_time($type, $gmt = 0) { unset($type, $gmt); return gmdate('Y-m-d H:i:s'); }
function wp_timezone_string() { return 'UTC'; }
function trailingslashit($value) { return rtrim((string) $value, '/\\') . '/'; }
function get_bloginfo($show = '') { unset($show); return 'Network'; }
function get_user_meta($user_id, $key = '', $single = false) { unset($user_id, $key, $single); return ''; }
function user_can($user_id, $capability) { unset($user_id, $capability); return false; }
function iarf_get_email_template($args) { return '<html>' . $args['content'] . '</html>'; }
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
        4 => array('ID' => 4, 'user_email' => 'dee@example.test', 'display_name' => 'Dee'),
    );
    return isset($users[(int) $user_id]) ? (object) $users[(int) $user_id] : false;
}
function get_user_by($field, $value) {
    foreach (array(1, 2, 3, 4) as $id) {
        $user = get_userdata($id);
        if ('email' === $field && $user && $user->user_email === $value) {
            return $user;
        }
    }
    return false;
}
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    $GLOBALS['batch_test']['scheduled'][] = array($hook, $args, $delay, $group);
    return true;
}
/** Records each ledger key and runs the callback only the first time a key is seen, as the real claim does. */
function iarf_notification_deliver_once($source_type, $source_id, $recipient_id, $channel, $callback) {
    $key = implode(':', array($source_type, $source_id, $recipient_id, $channel));
    if (isset($GLOBALS['batch_test']['ledger'][$key])) {
        return true;
    }
    $GLOBALS['batch_test']['ledger'][$key] = true;
    return (bool) $callback();
}

final class IARF_Outbound_Email {
    public array $args;
    public function __construct(array $args) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
    public static function dispatch($email) {
        $GLOBALS['batch_test']['mail'][] = $email->args['to'];
        if (null !== $GLOBALS['batch_test']['on_dispatch']) {
            $callback = $GLOBALS['batch_test']['on_dispatch'];
            $GLOBALS['batch_test']['on_dispatch'] = null;
            $callback();
        }
        return true;
    }
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';

function batch_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar announcement batch test failed: {$message}\n");
        exit(1);
    }
}

function batch_mail_count(string $address): int {
    return count(array_filter($GLOBALS['batch_test']['mail'], static fn($to) => $to === $address));
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, wp_post_id INTEGER NULL, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, organisers TEXT, recurrence_id TEXT, recurrence_type TEXT);
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
CREATE TABLE wp_iarf_cal_event_tags (id INTEGER PRIMARY KEY, event_id INTEGER NOT NULL, tag TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, status TEXT);
CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_confirmed INTEGER NOT NULL DEFAULT 1, is_banned INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$start = gmdate('Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS);
$event_row = static fn(int $id, array $extra = array()) => $extra + array(
    'id' => $id, 'title' => 'Event ' . $id, 'description' => 'Details', 'start_date' => $start, 'event_timezone' => 'UTC',
    'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null,
    'allowed_users' => null, 'created_by' => 99, 'slug' => 'event-' . $id, 'online_link' => '', 'organisers' => '',
    'recurrence_id' => null, 'recurrence_type' => null,
);
$db->insert('wp_iarf_cal_events', $event_row(2));
$db->insert('wp_iarf_cal_events', $event_row(3, array('allowed_users' => '2')));
$db->insert('wp_iarf_cal_events', $event_row(4, array('category_id' => null, 'working_group_id' => 10)));
$db->insert('wp_iarf_cal_events', $event_row(5, array('category_id' => null, 'working_group_id' => 10, 'allowed_users' => '2')));
$db->insert('wp_iarf_cal_events', $event_row(6));
$db->insert('wp_iarf_cal_events', $event_row(7));
$db->insert('wp_iarf_cal_events', $event_row(8));

// Ann and Ben subscribe through their accounts; Ann's row still holds an address she has since changed from.
// Cy has no account. Dee has unsubscribed.
$db->insert('wp_iarf_cal_subscriptions', array('id' => 1, 'email' => 'old-ann@example.test', 'user_id' => 1, 'categories' => '3', 'organisers' => '', 'status' => 'active'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 2, 'email' => 'ben@example.test', 'user_id' => 2, 'categories' => '3', 'organisers' => '', 'status' => 'active'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 3, 'email' => 'cy@example.test', 'user_id' => 0, 'categories' => '3', 'organisers' => '', 'status' => 'active'));
$db->insert('wp_iarf_cal_subscriptions', array('id' => 4, 'email' => 'dee@example.test', 'user_id' => 4, 'categories' => '3', 'organisers' => '', 'status' => 'unsubscribed'));

// Working group 10: Ann and Ben are confirmed members, Cara is banned and Dee has not confirmed.
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 1, 'is_confirmed' => 1, 'is_banned' => 0));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 2, 'is_confirmed' => 1, 'is_banned' => 0));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 3, 'is_confirmed' => 1, 'is_banned' => 1));
$db->insert('wp_bp_groups_members', array('group_id' => 10, 'user_id' => 4, 'is_confirmed' => 0, 'is_banned' => 0));

$event2 = IARF_Cal_Database::get_event(2);
$event5 = IARF_Cal_Database::get_event(5);
batch_assert(is_object($event2) && is_object($event5), 'The event fixtures must load.');

// Category announcement in pages of two: Ann and Ben, then Cy.
batch_assert(array('category') === IARF_Cal_Helpers::start_event_announcements($event2), 'An open category event must start a category announcement.');
batch_assert(array(array('iarf_cal_announce_batch', array(2, 'category'), 0, 'iarf-calendar')) === $GLOBALS['batch_test']['scheduled'], 'Starting must queue the first page.');
batch_assert('continued' === IARF_Cal_Helpers::run_announcement_batch(2, 'category', 2), 'A full page must queue the next page.');
batch_assert(1 === batch_mail_count('ann@example.test') && 1 === batch_mail_count('ben@example.test'), 'The first page must reach Ann and Ben at their current account addresses.');
batch_assert(0 === batch_mail_count('old-ann@example.test'), 'An old address must not be used for a linked subscriber.');
batch_assert(2 === count($GLOBALS['batch_test']['scheduled']), 'A page that is not the last must queue the next page.');
batch_assert('done' === IARF_Cal_Helpers::run_announcement_batch(2, 'category', 2), 'The last page must finish the announcement.');
batch_assert(1 === batch_mail_count('cy@example.test'), 'The last page must reach the anonymous subscriber.');
batch_assert(null === get_option('iarf_cal_announcement_2_category', null), 'A finished announcement must leave no state behind.');
batch_assert('idle' === IARF_Cal_Helpers::run_announcement_batch(2, 'category', 2), 'Running a finished announcement again must do nothing.');

// A page that is replayed after its cursor was lost does not mail account holders a second time.
update_option('iarf_cal_announcement_2_category', array('cursor' => 0, 'updated' => time()), false);
batch_assert('continued' === IARF_Cal_Helpers::run_announcement_batch(2, 'category', 2), 'A replayed page must still queue the next page.');
batch_assert(1 === batch_mail_count('ann@example.test') && 1 === batch_mail_count('ben@example.test'), 'A replayed page must not mail account holders again.');
batch_assert(!isset($GLOBALS['batch_test']['ledger']['calendar_announcement:2:0:email']), 'Anonymous recipients must not be keyed in the ledger.');
delete_option('iarf_cal_announcement_2_category');


// Group announcements: confirmed, unbanned members who may see the event.
batch_assert(array('group') === IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(4)), 'A working group event must start a group announcement.');
batch_assert('done' === IARF_Cal_Helpers::run_announcement_batch(4, 'group', 50), 'A group announcement must finish in one page.');
batch_assert(2 === batch_mail_count('ann@example.test') && 2 === batch_mail_count('ben@example.test'), 'Confirmed members must each get the group announcement.');
batch_assert(0 === batch_mail_count('cara@example.test') && 0 === batch_mail_count('dee@example.test'), 'Banned and unconfirmed members must not get the group announcement.');

// A restricted group event reaches only the people it is restricted to.
batch_assert(array('group') === IARF_Cal_Helpers::start_event_announcements($event5), 'A restricted group event must still start its group announcement.');
batch_assert('done' === IARF_Cal_Helpers::run_announcement_batch(5, 'group', 50), 'A restricted group announcement must finish.');
batch_assert(2 === batch_mail_count('ann@example.test'), 'A group announcement restricted to Ben must not reach Ann.');
batch_assert(3 === batch_mail_count('ben@example.test'), 'Ben may see both group events and must be mailed for each.');

// Event 7 sends its first page. Event 6 is approved during that send and must still be announced.
batch_assert(array('category') === IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(7)), 'Event 7 must start.');
$GLOBALS['batch_test']['on_dispatch'] = static function () {
    IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(6));
};
batch_assert('continued' === IARF_Cal_Helpers::run_announcement_batch(7, 'category', 2), 'Event 7 must send its first page and queue the next.');
batch_assert(is_array(get_option('iarf_cal_announcement_6_category', null)), 'Event 6 must keep its own state while event 7 is sent.');
$cy_before = batch_mail_count('cy@example.test');
batch_assert('done' === IARF_Cal_Helpers::run_announcement_batch(6, 'category', 50), 'Event 6 must run to the end.');
batch_assert(isset($GLOBALS['batch_test']['ledger']['calendar_announcement:6:1:email'], $GLOBALS['batch_test']['ledger']['calendar_announcement:6:2:email']), 'Account holders must be recorded for event 6.');
batch_assert($cy_before + 1 === batch_mail_count('cy@example.test'), 'Event 6 must reach the anonymous subscriber.');
batch_assert('done' === IARF_Cal_Helpers::run_announcement_batch(7, 'category', 50), 'Event 7 must finish after its first page.');

// Deleting an event removes its announcement state.
batch_assert(array('category') === IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(8)), 'Event 8 must start.');
batch_assert(is_array(get_option('iarf_cal_announcement_8_category', null)), 'Event 8 must have state before it is deleted.');
batch_assert(false !== IARF_Cal_Database::delete_event(8), 'Event 8 must be deleted.');
batch_assert(null === get_option('iarf_cal_announcement_8_category', null), 'Deleting an event must remove its announcement state.');

// Resume: only a state that has not moved for fifteen minutes is queued again.
update_option('iarf_cal_announcement_4_group', array('cursor' => 1, 'updated' => time() - 3600), false);
update_option('iarf_cal_announcement_2_category', array('cursor' => 2, 'updated' => time()), false);
$scheduled_before = count($GLOBALS['batch_test']['scheduled']);
IARF_Cal_Helpers::resume_stalled_announcements();
$resumed = array_slice($GLOBALS['batch_test']['scheduled'], $scheduled_before);
batch_assert(array(array('iarf_cal_announce_batch', array(4, 'group'), 0, 'iarf-calendar')) === $resumed, 'Only a stalled announcement must be queued again.');

// An event that is no longer approved stops its announcement and drops the state.
$db->update('wp_iarf_cal_events', array('status' => 'trash'), array('id' => 2));
batch_assert('stopped' === IARF_Cal_Helpers::run_announcement_batch(2, 'category', 2), 'An event that is no longer approved must stop its announcement.');
batch_assert(null === get_option('iarf_cal_announcement_2_category', null), 'A stopped announcement must leave no state behind.');

// An event restricted to named people is announced to the category subscribers who may see it, and to no one else.
$ann_before = batch_mail_count('ann@example.test');
$ben_before = batch_mail_count('ben@example.test');
batch_assert(array('category') === IARF_Cal_Helpers::start_event_announcements(IARF_Cal_Database::get_event(3)), 'A restricted event starts a category announcement.');
batch_assert('done' === IARF_Cal_Helpers::run_announcement_batch(3, 'category', 50), 'A restricted category announcement must finish.');
batch_assert($ben_before + 1 === batch_mail_count('ben@example.test'), 'The named subscriber gets a restricted event announcement.');
batch_assert($ann_before === batch_mail_count('ann@example.test'), 'A subscriber the event does not name gets no restricted event announcement.');
echo "Calendar announcement batch test passed.\n";
