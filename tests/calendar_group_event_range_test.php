<?php
/**
 * A day-range view of an events list asks for the events that run into those days.
 *
 * An event that began before the range and is still running in it (a multi-day event, or a
 * multi-session event whose parent spans several weeks) belongs to the range, so a start-date
 * window alone would drop it. The real query builder runs here over an in-memory SQLite table.
 *
 * Run with: php tests/calendar_group_event_range_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

function __($text, $domain = null) { return $text; }
function add_action(...$args) {}
function add_filter(...$args) {}
function apply_filters($hook, $value, ...$args) { return $value; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function esc_sql($value) { return is_array($value) ? array_map('addslashes', $value) : addslashes((string) $value); }
function get_current_user_id() { return 0; }
function is_user_logged_in() { return false; }
function current_user_can($capability) { return false; }
function get_option($key, $default = false) { return $default; }

set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

final class Range_Test_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';

    public function __construct(public PDO $db) {}

    public function prepare($sql, ...$params) {
        if (1 === count($params) && is_array($params[0])) $params = $params[0];
        $index = 0;
        return preg_replace_callback('/%[dsi]/', function ($match) use (&$index, $params) {
            if (!array_key_exists($index, $params)) throw new RuntimeException('Missing SQL parameter.');
            $value = $params[$index++];
            if ('%d' === $match[0]) return (string) (int) $value;
            if ('%i' === $match[0]) return '`' . str_replace('`', '``', (string) $value) . '`';
            return $this->db->quote((string) $value);
        }, $sql);
    }

    public function get_results($sql) {
        $this->last_error = '';
        try {
            return $this->db->query($sql)->fetchAll(PDO::FETCH_OBJ);
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return null;
        }
    }

    public function esc_like($text) { return addcslashes((string) $text, '_%\\'); }
}

$range_checks = 0;
function range_assert(bool $condition, string $message): void {
    global $range_checks;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
    ++$range_checks;
}

$db = class_exists('Pdo\\Sqlite') ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['wpdb'] = new Range_Test_Wpdb($db);
$db->exec("CREATE TABLE wp_iarf_cal_events (
    id INTEGER PRIMARY KEY, title TEXT NOT NULL, description TEXT DEFAULT '',
    status TEXT DEFAULT 'approved', category_id INTEGER DEFAULT 5,
    start_date TEXT NULL, end_date TEXT NULL, all_day INTEGER DEFAULT 0,
    event_type TEXT DEFAULT 'single', recurrence_id TEXT DEFAULT NULL,
    allowed_users TEXT DEFAULT NULL, working_group_id INTEGER DEFAULT 0,
    highlighted INTEGER DEFAULT 0, parent_id INTEGER DEFAULT 0
)");
$db->exec("CREATE TABLE wp_iarf_cal_categories (id INTEGER PRIMARY KEY, category_name TEXT, kind TEXT NOT NULL DEFAULT '')");
$db->exec("INSERT INTO wp_iarf_cal_categories (id, category_name) VALUES (5, 'Service')");

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

$insert = $db->prepare('INSERT INTO wp_iarf_cal_events (id, title, start_date, end_date) VALUES (?, ?, ?, ?)');
$events = [
    [1, 'Earlier in November', '2026-11-20 10:00:00', '2026-11-20 11:00:00'],
    [2, 'Multi-day from 1 December', '2026-12-01 10:00:00', '2026-12-03 18:00:00'],
    [3, 'Single day in December', '2026-12-05 10:00:00', '2026-12-05 11:00:00'],
    [4, 'Undated', null, null],
    [5, 'Open-ended from 3 December', '2026-12-03 09:00:00', null],
    [6, 'Ended before the range', '2026-11-30 09:00:00', '2026-12-01 08:00:00'],
    [7, 'January, after the range', '2027-01-10 09:00:00', '2027-01-10 10:00:00'],
];
foreach ($events as $row) {
    $insert->execute($row);
}

$ids = static function (array $args): array {
    $rows = IARF_Cal_Database::get_events_with_categories(array_merge(array(
        'upcoming' => null,
        'limit' => 100,
        'prioritize_highlighted' => false,
    ), $args));
    return array_map(static fn($row) => (int) $row->id, $rows);
};

// The range 2 to 31 December: every event that runs into it, in start order. Event 2 began on
// 1 December but runs until the 3rd; 1 and 6 ended before the range; 4 is undated; 7 starts later.
$range = $ids(array('end_date_after' => '2026-12-02', 'start_date_before' => '2026-12-31'));
range_assert($range === array(2, 5, 3), 'A day range must include the events running into it: ' . json_encode($range));

// A start-date window misses event 2, which is why the list asks for an overlap.
$starting_only = $ids(array('start_date_after' => '2026-12-02', 'start_date_before' => '2026-12-31'));
range_assert($starting_only === array(5, 3), 'The start window alone is expected to miss event 2: ' . json_encode($starting_only));

// The end boundary is a day: an event that ends on the first day of the range is still in it.
$from_third = $ids(array('end_date_after' => '2026-12-03', 'start_date_before' => '2026-12-31'));
range_assert($from_third === array(2, 5, 3), 'An event ending on the first day counts: ' . json_encode($from_third));

// Without a start limit, an event that starts after the range end is still listed by its end.
$open_ahead = $ids(array('end_date_after' => '2026-12-02'));
range_assert($open_ahead === array(2, 5, 3, 7), 'Only the end bound applies when no start bound is given: ' . json_encode($open_ahead));

fwrite(STDOUT, "calendar group event range: $range_checks checks passed\n");
