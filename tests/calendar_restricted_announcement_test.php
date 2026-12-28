<?php
/**
 * A new event restricted to named people is not announced to general category subscribers. An open event
 * still reaches them, at the address the subscription holds now.
 *
 * Run with: php tests/calendar_restricted_announcement_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { return $value; }
function do_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function get_option($name, $default = false) { return $default; }
function get_bloginfo($show = '') { return 'Network'; }
function home_url($path = '') { return 'https://network.example.test' . $path; }
function site_url($path = '') { return 'https://network.example.test' . $path; }
function add_query_arg(...$args) { return 'https://network.example.test/?' . http_build_query($args[0] ?? []); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_html__($text, $domain = 'default') { return $text; }
function __($text, $domain = 'default') { return $text; }
function _x($text, $context = '', $domain = 'default') { unset($context, $domain); return $text; }
function iarf_member_message_timezone(int $user_id): array {
    $calendar_zones = array(1 => 'Europe/Warsaw');
    return isset($calendar_zones[$user_id]) ? array('zone' => $calendar_zones[$user_id], 'source' => 'calendar') : array('zone' => 'UTC', 'source' => 'utc');
}
function wp_date($format, $timestamp = null, $timezone = null) { $date = new DateTime('@' . (int) ($timestamp ?? time())); $date->setTimezone($timezone instanceof DateTimeZone ? $timezone : new DateTimeZone('UTC')); return $date->format((string) $format); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_kses_post($text) { return (string) $text; }
function get_permalink($post = 0) { return 'https://network.example.test/event/'; }
function current_time($type, $gmt = 0) { return gmdate('Y-m-d H:i:s'); }
function wp_timezone_string() { return 'UTC'; }
function trailingslashit($value) { return rtrim((string) $value, '/\\') . '/'; }
function iarf_get_email_template($args) { return '<html>' . $args['content'] . '</html>'; }
function get_userdata($user_id) {
    return 7 === (int) $user_id ? (object) ['ID' => 7, 'user_email' => 'ann.new@example.test'] : false;
}
function get_user_by($field, $value) { return false; }
function user_can($user_id, $capability) { return false; }

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';

/** Records the mail the calendar hands to the delivery service, instead of sending it. */
final class IARF_Outbound_Email {
    public array $args;
    public function __construct(array $args) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
    public static function dispatch($email) {
        $GLOBALS['announcement_test']['mail'][] = $email->args['to'];
        return true;
    }
}

function announcement_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Restricted announcement test failed: {$message}\n");
        exit(1);
    }
}

$GLOBALS['announcement_test'] = ['mail' => []];
$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, organisers TEXT, recurrence_id TEXT, recurrence_type TEXT);
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, notify_at TEXT NOT NULL, remind_before INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', token TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'individual', by_rule INTEGER NOT NULL DEFAULT 0, created_at TEXT);
CREATE TABLE wp_iarf_cal_reminder_subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER NULL, email TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', categories TEXT, organisers TEXT, remind_before INTEGER NOT NULL DEFAULT 60, created_at TEXT, updated_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$db->insert('wp_iarf_cal_subscriptions', ['email' => 'ann.new@example.test', 'user_id' => 7, 'categories' => '3', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);
$db->insert('wp_iarf_cal_subscriptions', ['email' => 'legacy@example.test', 'user_id' => null, 'categories' => '3', 'organisers' => '', 'token' => '', 'status' => 'active', 'timezone' => 'UTC']);

$future = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
$event = static fn(int $id, ?string $allowed) => (object) [
    'id' => $id, 'title' => 'Event ' . $id, 'description' => 'Details', 'start_date' => $future, 'event_timezone' => 'UTC',
    'status' => 'approved', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null,
    'allowed_users' => $allowed, 'created_by' => 1, 'slug' => 'event-' . $id, 'online_link' => '', 'organisers' => '',
    'recurrence_id' => null, 'recurrence_type' => null,
];

IARF_Cal_Helpers::send_new_event_notifications($event(1, '31'));
announcement_assert([] === $GLOBALS['announcement_test']['mail'], 'An event restricted to named people must not be announced to general subscribers.');

IARF_Cal_Helpers::send_new_event_notifications($event(2, null));
$mail = $GLOBALS['announcement_test']['mail'];
sort($mail);
announcement_assert(['ann.new@example.test', 'legacy@example.test'] === $mail, 'An open event must reach each subscriber at the address the subscription holds now.');

$GLOBALS['announcement_test']['mail'] = [];
IARF_Cal_Helpers::send_new_event_notifications($event(3, '7'));
announcement_assert(['ann.new@example.test'] === $GLOBALS['announcement_test']['mail'], 'a restricted event reaches the named subscriber who may see it, and no one else');

// Reminders for a restricted event are queued only for the subscribers who may see it.
$db->insert('wp_iarf_cal_reminder_subscriptions', ['id' => 1, 'user_id' => 7, 'email' => 'ann.new@example.test', 'status' => 'active', 'timezone' => 'UTC', 'categories' => '3', 'organisers' => '']);
$db->insert('wp_iarf_cal_reminder_subscriptions', ['id' => 2, 'user_id' => 31, 'email' => 'named@example.test', 'status' => 'active', 'timezone' => 'UTC', 'categories' => '3', 'organisers' => '']);
$db->insert('wp_iarf_cal_reminder_subscriptions', ['id' => 3, 'user_id' => 0, 'email' => 'guest@example.test', 'status' => 'active', 'timezone' => 'UTC', 'categories' => '3', 'organisers' => '']);
$restricted_reminders = $event(4, '31');
$restricted_reminders->start_date = gmdate('Y-m-d H:i:s', time() + 3 * 86400);
IARF_Cal_Helpers::create_reminders_for_event($restricted_reminders);
$queued = $db->get_col('SELECT email FROM wp_iarf_cal_notifications WHERE event_id = 4 ORDER BY email');
announcement_assert(['named@example.test'] === $queued, 'a restricted event\'s reminders are queued only for a subscriber who may see it');

echo "Restricted announcement test passed.\n";
