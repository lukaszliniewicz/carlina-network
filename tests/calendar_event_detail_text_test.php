<?php
/**
 * What the event page prints for a visitor. Its own words go through translation. Its dates are the calendar wording
 * (iarf_calendar_span_wording() and iarf_calendar_day_wording()): a timed event in UTC with the zone named, an all-day
 * event by its own calendar day in its own zone, and each session in UTC. The hero's date ribbon takes the site's time
 * format. The page's script rewrites the times for each reader, so this is the text for a reader without scripts.
 *
 * Run with: php tests/calendar_event_detail_text_test.php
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
function esc_html__($text, $domain = 'default') { $GLOBALS['detail_test']['strings'][] = array((string) $text, (string) $domain); return $text; }
function esc_attr__($text, $domain = 'default') { return esc_html__($text, $domain); }
function iarf_network_name(): string { return 'Network'; }
function is_user_logged_in(): bool { return $GLOBALS['detail_test']['signed_in'] ?? false; }
function wp_login_url($redirect = '') { return 'https://example.test/sign-in/?redirect_to=' . rawurlencode((string) $redirect); }
function get_current_user_id(): int { return 0; }
function __($text, $domain = 'default') { $GLOBALS['detail_test']['strings'][] = array((string) $text, (string) $domain); return $text; }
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
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-attendance-replies.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';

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

$GLOBALS['detail_test'] = array('strings' => array());

function detail_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'Calendar event detail text test failed: ' . $message . "\n");
        exit(1);
    }
}

function detail_event(array $overrides = array()): object {
    return (object) array_merge(array(
        'id' => 1, 'title' => 'Event', 'description' => 'Details', 'start_date' => '2027-01-12 18:00:00', 'end_date' => null,
        'event_timezone' => 'UTC', 'all_day' => 0, 'location_type' => 'online', 'online_link' => 'https://meet.example.test/room',
        'online_link_pending' => 0, 'join_requires_sign_in' => 0, 'login_not_required' => '0', 'location_detail' => '',
        'image_url' => '', 'image_position' => '', 'sessions' => array(), 'recurrence_id' => null, 'recurrence_type' => null,
        'created_by' => 1, 'category_name' => '', 'country' => '', 'contact_person' => '', 'contact_is_bp_user' => 0,
        'working_group_id' => 0, 'requires_registration' => 0, 'registration_link' => '', 'registration_deadline' => null,
        'course_link' => '', 'read_more_link' => '', 'video_url' => '', 'video_type' => '', 'tags' => array(),
        'contributors' => array(), 'organisers' => array(), 'status' => 'approved', 'slug' => 'event', 'event_type' => 'single',
        'parent_id' => 0,
    ), $overrides);
}

function detail_html(object $event): string {
    ob_start();
    IARF_Cal_Helpers::render_event_details($event);
    return (string) ob_get_clean();
}

function detail_translated(string $text): bool {
    return in_array(array($text, 'iarf-network'), $GLOBALS['detail_test']['strings'], true);
}

// A single timed event with a registration deadline. Its start is in the hero's date ribbon, in the site's time format.
$timed = detail_html(detail_event(array(
    'requires_registration' => 1, 'registration_link' => 'https://reg.example.test/join', 'registration_deadline' => '2027-01-10 09:00:00',
)));
detail_assert(!str_contains($timed, 'Warning') && !str_contains($timed, 'Notice'), 'The page must print no warning or notice.');
detail_assert(str_contains($timed, '<span class="date-day">12</span>') && str_contains($timed, '<span class="date-month">Jan</span>'), 'The hero ribbon must show the start day and month.');
detail_assert(str_contains($timed, '<span class="date-time">6:00 pm</span>') && str_contains($timed, '<span class="date-zone">UTC</span>'), 'The hero ribbon must show the time in the site format, with its zone named.');
detail_assert(str_contains($timed, 'Sun, Jan 10, 2027 9:00 AM UTC'), 'The registration deadline must show in the calendar wording, in UTC with the zone named.');
// The page is a visitor's here, so it offers to sign in for reminders; a member gets the 'Notify' button.
foreach (array('Description', 'Registration', 'Register', 'Sign in to get reminders', 'Share', 'Link', 'Join Online') as $fixed) {
    detail_assert(detail_translated($fixed), "The page's own word '$fixed' must go through translation with the iarf-network domain.");
}

// A recurring timed event has no ribbon, so its start is in the date paragraph, in the calendar wording.
$recurring = detail_html(detail_event(array('recurrence_id' => 5, 'recurrence_type' => 'weekly')));
detail_assert(str_contains($recurring, 'Tue, Jan 12, 2027 6:00 PM UTC'), 'A recurring event must show its start in the calendar wording, in UTC with the zone named.');
detail_assert(detail_translated('Date & Time') && detail_translated('This is a recurring event. Please check the calendar for all occurrences.'), 'The date heading and the recurrence notice must go through translation.');

// A recurring all-day event in Warsaw that starts at 23:00 UTC on 4 February, which is 5 February in Warsaw.
$all_day = detail_html(detail_event(array(
    'start_date' => '2027-02-04 23:00:00', 'all_day' => 1, 'event_timezone' => 'Europe/Warsaw', 'recurrence_id' => 6, 'recurrence_type' => 'weekly',
    'location_type' => 'physical', 'online_link' => '', 'location_detail' => 'Hall 4',
)));
detail_assert(str_contains($all_day, 'Fri, Feb 5, 2027') && !str_contains($all_day, 'Thu, Feb 4, 2027'), 'An all-day event must show its own calendar day in its own zone.');
detail_assert(detail_translated('Date') && detail_translated('Address'), 'The all-day date and address headings must go through translation.');

// A parent event with one session, which the page lists with the session's own start.
$session = (object) array(
    'id' => 31, 'title' => 'Friday', 'start_date' => '2027-03-05 17:00:00', 'end_date' => null, 'event_timezone' => 'UTC', 'all_day' => 0,
);
$parent = detail_event(array('id' => 30, 'title' => 'Study weekend', 'start_date' => '2027-03-01 09:00:00', 'location_type' => 'physical', 'online_link' => '', 'location_detail' => 'Hall 4', 'sessions' => array($session)));
$sessions = detail_html($parent);
detail_assert(str_contains($sessions, 'Fri, Mar 5, 2027 5:00 PM UTC'), 'A session must show its own start in the calendar wording, in UTC with the zone named.');
detail_assert(detail_translated('To accommodate our members from different parts of the globe, this event will be repeated.'), 'The session notice must go through translation.');

// The place for replies is only for members, and it is the one the page's script expects: its own test reads the same file.
$box = trim((string) file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/tests/fixtures/attendance-box.html'));
$asking = array('id' => 9, 'ask_attendance' => 1, 'start_date' => '2027-01-15 12:30:00', 'event_timezone' => 'Europe/Warsaw');
detail_assert(!str_contains(detail_html(detail_event($asking)), 'iarf-cal-attendance'), 'A visitor must get no place for replies.');
$GLOBALS['detail_test']['signed_in'] = true;
detail_assert(str_contains(detail_html(detail_event($asking)), $box), 'A member must get the place for replies that the script expects.');
detail_assert(!str_contains(detail_html(detail_event(array('ask_attendance' => 0) + $asking)), 'iarf-cal-attendance'), 'An event that does not ask must have no place for replies.');

echo "Calendar event detail text test passed.\n";
