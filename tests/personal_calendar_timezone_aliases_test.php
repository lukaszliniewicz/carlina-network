<?php
/**
 * Personal calendar saves accept the retired IANA names browsers report, store
 * the canonical name PHP lists today, and still refuse unknown zone names.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

final class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code, $message = '', $data = array()) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function add_action() {}
function add_filter() {}
function do_action($hook, ...$args) {}
function get_option($key, $default = false) { return $GLOBALS['tz_options'][$key] ?? $default; }
function update_option($key, $value) { $GLOBALS['tz_options'][$key] = $value; return true; }
function dbDelta($sql) { return array(); }
function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_textarea_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $value)); }
function absint($value) { return abs((int) $value); }
function esc_url_raw($value) { return (string) $value; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_list_pluck($list, $field) { return array_map(static fn($item) => $item[$field] ?? '', $list); }
function rest_sanitize_boolean($value) { return (bool) $value; }
function get_userdata($user_id) { return false; }
function get_user_meta($user_id, $key, $single = false) { return $GLOBALS['tz_meta'][(int) $user_id][$key] ?? ''; }
function update_user_meta($user_id, $key, $value) { $GLOBALS['tz_meta'][(int) $user_id][$key] = $value; return true; }
function delete_user_meta($user_id, $key) { unset($GLOBALS['tz_meta'][(int) $user_id][$key]); return true; }
function wp_next_scheduled($hook, $args = array()) { return false; }
function wp_clear_scheduled_hook($hook, $args = array()) { return true; }
function as_has_scheduled_action($hook, $args = array(), $group = '') { return false; }
function as_schedule_single_action($timestamp, $hook, $args = array(), $group = '', $unique = false) { return 1; }
function home_url($path = '') { return 'https://calendar.test' . $path; }

final class Timezone_Alias_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $rows = array();
    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }
    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $index = 0;
        return preg_replace_callback('/%[dsf]/', static function ($match) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            return '%s' === $match[0][1] ? "'" . str_replace("'", "''", (string) $value) . "'" : (string) (int) $value;
        }, $query);
    }
    public function get_var($query) {
        return false !== strpos($query, 'SHOW TABLES') ? $this->prefix . 'iarf_personal_calendar_events' : null;
    }
    public function get_row($query) {
        foreach ($this->rows as $row) {
            if (preg_match('/\bid\s*=\s*(\d+)/', $query, $id) && (int) $id[1] !== (int) $row['id']) continue;
            if (preg_match('/user_id\s*=\s*(\d+)/', $query, $user) && (int) $user[1] !== (int) $row['user_id']) continue;
            if (preg_match("/item_key\s*=\s*'([^']*)'/", $query, $key) && $key[1] !== (string) $row['item_key']) continue;
            return (object) $row;
        }
        return null;
    }
    public function get_results($query) { return array_map(static fn($row) => (object) $row, $this->rows); }
    public function insert($table, $data) {
        $data['id'] = count($this->rows) + 1;
        $this->rows[] = $data;
        $this->insert_id = $data['id'];
        return 1;
    }
    public function update($table, $data, $where) {
        foreach ($this->rows as &$row) {
            if ((int) $row['id'] === (int) ($where['id'] ?? 0)) {
                foreach ($data as $key => $value) $row[$key] = $value;
                return 1;
            }
        }
        return 0;
    }
}
$GLOBALS['wpdb'] = new Timezone_Alias_WPDB();
$GLOBALS['tz_options'] = array();
$GLOBALS['tz_meta'] = array();

$plugin = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
require_once $plugin . '/inc/helpers.php';
require_once $plugin . '/inc/services/class-personal-calendar-event-service.php';
require_once $plugin . '/inc/services/class-personal-calendar-reminder-service.php';
require_once $plugin . '/inc/services/class-personal-calendar-preferences-service.php';
require_once $plugin . '/inc/notifications/calendar-time.php';
if (!function_exists('_x')) { function _x($text, $context = '', $domain = '') { return $text; } }
if (!function_exists('wp_date')) { function wp_date($format, $timestamp, $timezone) { return (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)->format($format); } }

function tz_alias_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$events = new IARF_Personal_Calendar_Event_Service();
$created = $events->create(7, array(
    'title' => 'India gathering',
    'starts_at' => '2026-12-01T10:00:00+05:30',
    'ends_at' => '2026-12-01T11:00:00+05:30',
    'timezone' => 'Asia/Calcutta',
    'idempotency_key' => 'tz-alias-event-v1',
));
tz_alias_assert(!is_wp_error($created), 'a private event accepts Asia/Calcutta');
tz_alias_assert('Asia/Kolkata' === $created['timezone'], 'the event stores the canonical zone');
$bad_event = $events->create(7, array(
    'title' => 'Unknown zone',
    'starts_at' => '2026-12-01T10:00:00Z',
    'ends_at' => '2026-12-01T11:00:00Z',
    'timezone' => 'Not/AZone',
    'idempotency_key' => 'tz-alias-event-v2',
));
tz_alias_assert(is_wp_error($bad_event) && 422 === $bad_event->get_error_data()['status'], 'an unknown event zone is refused');

$preferences = new IARF_Personal_Calendar_Preferences_Service();
$current = $preferences->get_preferences(7);
$saved = $preferences->update_preferences(7, array(
    'expected_revision' => $current['revision'],
    'timezone' => 'America/Buenos_Aires',
));
tz_alias_assert(!is_wp_error($saved), 'preferences accept America/Buenos_Aires');
tz_alias_assert('America/Argentina/Buenos_Aires' === $saved['timezone'], 'preferences store the canonical zone');
$bad_preferences = $preferences->update_preferences(7, array(
    'expected_revision' => $saved['revision'],
    'timezone' => 'Not/AZone',
));
tz_alias_assert(is_wp_error($bad_preferences) && 422 === $bad_preferences->get_error_data()['status'], 'an unknown preference zone is refused');
// A saved view opens again in the layout it was saved with.
$views = array();
foreach (array('timeGridWeek', 'listMonth', 'dayGridMonth', 'timegridweek', array('timeGridWeek')) as $index => $layout) {
    $views[] = array('id' => 'view-' . $index, 'name' => 'View ' . $index, 'sources' => array('meeting'), 'mode' => 'calendar', 'calendar_view' => $layout);
}
$latest = $preferences->get_preferences(7);
$with_views = $preferences->update_preferences(7, array('expected_revision' => $latest['revision'], 'views' => $views));
tz_alias_assert(!is_wp_error($with_views), 'saved views are accepted');
tz_alias_assert(
    array('timeGridWeek', 'listMonth', 'dayGridMonth', 'dayGridMonth', 'dayGridMonth') === array_column($with_views['views'], 'calendar_view'),
    'a saved view keeps its layout, and an unknown layout becomes the month'
);

tz_alias_assert('Europe/Kyiv' === $preferences->normalize_preferences(array('timezone' => 'Europe/Kiev'))['timezone'], 'normalising preferences canonicalises Europe/Kiev');

tz_alias_assert(
    str_contains(iarf_calendar_time_wording('2026-12-01 14:30:00', false, 'Asia/Calcutta', 0), '8:00 PM IST'),
    'reminder text formats a browser-reported alias in its canonical zone'
);
$reminders = new IARF_Personal_Calendar_Reminder_Service();
$bad_reminder = $reminders->upsert_reminder(7, array('timezone' => 'Not/AZone', 'lead_minutes' => 15, 'channels' => array('email')));
tz_alias_assert(is_wp_error($bad_reminder) && 'calendar_timezone_invalid' === $bad_reminder->get_error_code(), 'an unknown reminder zone is refused');

echo "Personal calendar browser timezone alias tests passed\n";
