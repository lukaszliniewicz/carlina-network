<?php
/**
 * Focused same-link language/filter contract for the worship query adapter.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

if (!class_exists('WP_Error')) {
    class WP_Error {
        public $code;
        public $message;
        public $data;
        public function __construct($code = '', $message = '', $data = array()) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
}
if (!function_exists('__')) {
    function __($text, $domain = null) { return $text; }
}
if (!function_exists('__')) {
    function __($text, $domain = null) { return $text; }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value) { return json_encode($value); }
}
if (!function_exists('add_action')) {
    function add_action(...$args) { return null; }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return 'iarf_cal_worship_category_id' === $key ? 5 : $default; }
}
class Worship_Query_Fake_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $col_rows = array();
    public $col_error = '';
    public function prepare($query, ...$args) { return $query; }
    public function get_var($query) { return !empty($GLOBALS['worship_category_exists']) ? 5 : null; }
    public function get_col($query) {
        $this->last_error = $this->col_error;
        return $this->col_rows;
    }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($value) { return (string) $value; }
}
if (!function_exists('home_url')) {
    function home_url($path = '/') { return 'https://example.test' . $path; }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
}

class IARF_Cal_Worship_Relation {
    const MAX_LANGUAGES = 10;
    const MAX_LINKS = 20;
    public static function is_available() { return true; }
    public static function event_exists_sql($filter) { return '1 = 1'; }
    public static function links_for_events($ids) { return array(); }
    public static function replace_event_links($id, $links) { return true; }
    public static function delete_for_events($ids) { return null; }
}

class IARF_Cal_Worship_Catalogue {
    const TYPES = array('live_meeting', 'live_broadcast', 'recording');
    public static function fetch() { return array(); }
    public static function filter($items, $filters) { return $items; }
    public static function normalize_region($region) { return sanitize_key($region); }
    public static function search_text($text) { return strtolower((string) $text); }
}

set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$GLOBALS['wpdb'] = new Worship_Query_Fake_Wpdb();
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-query.php';

function worship_query_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Worship query contract failed: {$message}\n");
        exit(1);
    }
}

$valid = IARF_Cal_Worship_Query::normalize_filters(array(
    'search' => 'Sunday',
    'type' => 'live_meeting',
    'region' => 'Europe',
    'country' => 'de',
    'language' => 'EN',
    'organisation' => 10,
    'community' => 100,
    'offering' => 'live-en',
));
worship_query_assert(!is_wp_error($valid), 'valid filters rejected');
worship_query_assert('DE' === $valid['country'] && 'en' === $valid['language'] && 'europe' === $valid['region'], 'filters were not normalized');

$offering_without_community = IARF_Cal_Worship_Query::normalize_filters(array('offering' => 'live-en'));
worship_query_assert(is_wp_error($offering_without_community), 'offering without community accepted');

$bad_language = IARF_Cal_Worship_Query::normalize_filters(array('language' => 'english'));
worship_query_assert(is_wp_error($bad_language), 'invalid language accepted');

$extended_language = IARF_Cal_Worship_Query::normalize_filters(array('language' => 'KHA'));
worship_query_assert(!is_wp_error($extended_language) && 'kha' === $extended_language['language'], 'reviewed three-letter language filter was not normalized');

$extended_write = IARF_Cal_Worship_Query::normalize_write_links(array(
    array('entity_id' => 100, 'offering_id' => 'live-kha', 'languages' => array('KHA', 'pbv')),
));
worship_query_assert(!is_wp_error($extended_write) && array('kha', 'pbv') === $extended_write[0]['languages'], 'reviewed three-letter occurrence override was not accepted');

$und_write = IARF_Cal_Worship_Query::normalize_write_links(array(
    array('entity_id' => 100, 'offering_id' => 'live-und', 'languages' => array('und')),
));
worship_query_assert(is_wp_error($und_write), 'query-only und was accepted as a stored occurrence language');

$long_write = IARF_Cal_Worship_Query::normalize_write_links(array(
    array('entity_id' => 100, 'offering_id' => 'live-long', 'languages' => array('engl')),
));
worship_query_assert(is_wp_error($long_write), 'four-letter occurrence language was accepted');

$bad_country = IARF_Cal_Worship_Query::normalize_filters(array('country' => 'Germany'));
worship_query_assert(is_wp_error($bad_country), 'invalid country accepted');

$items = array(
    array('entity_id' => 100, 'offering_id' => 'live-en', 'languages' => array('en')),
    array('entity_id' => 100, 'offering_id' => 'rec-pl', 'languages' => array('pl')),
    array('entity_id' => 100, 'offering_id' => 'live-und', 'languages' => array()),
);

$english = IARF_Cal_Worship_Query::link_filter($items, 'en');
worship_query_assert(1 === count($english['inherit']), 'English inherited tuple count is wrong');
worship_query_assert(2 === count($english['override_only']), 'English override-only tuple count is wrong');

$unknown = IARF_Cal_Worship_Query::link_filter($items, 'und');
worship_query_assert(1 === count($unknown['inherit']), 'unknown inherited tuple count is wrong');
worship_query_assert('live-und' === $unknown['inherit'][0][1], 'unknown inherited tuple is wrong');

$all = IARF_Cal_Worship_Query::link_filter($items, '');
worship_query_assert(3 === count($all['inherit']) && 0 === count($all['override_only']), 'empty language filter did not inherit all tuples');

$GLOBALS['worship_category_exists'] = false;
$stale = IARF_Cal_Worship_Query::collection_args(array());
worship_query_assert(is_wp_error($stale) && 503 === (int) ($stale->get_error_data()['status'] ?? 0), 'stale category option was not rejected');
$GLOBALS['worship_category_exists'] = true;
$valid_collection = IARF_Cal_Worship_Query::collection_args(array());
worship_query_assert(is_array($valid_collection) && !empty($valid_collection['categories']), 'configured category collection failed');
worship_query_assert(!empty($valid_collection['single_events_only']), 'worship collection did not opt into dated single rows');

// Link targets: a new finite series, a plain single and one persisted series
// occurrence are link-capable; conversions, multi-session rows and sessions are not.
$series_create = IARF_Cal_Worship_Query::target_supports_links(array(
    'event_type' => 'single', 'is_recurring' => true, 'mode' => 'create', 'start_date' => '2026-03-22 10:00:00',
));
worship_query_assert(true === $series_create, 'new linked series target was rejected');
$occasion = IARF_Cal_Worship_Query::target_supports_links(array(
    'event_type' => 'single', 'recurrence_id' => 'rec-abc', 'mode' => 'update', 'start_date' => '2026-03-22 10:00:00',
));
worship_query_assert(true === $occasion, 'persisted series occurrence link target was rejected');
$conversion = IARF_Cal_Worship_Query::target_supports_links(array(
    'event_type' => 'single', 'is_recurring' => true, 'mode' => 'update', 'start_date' => '2026-03-22 10:00:00',
));
worship_query_assert(is_wp_error($conversion) && 400 === (int) ($conversion->get_error_data()['status'] ?? 0), 'single-to-series link conversion was accepted');
$multi = IARF_Cal_Worship_Query::target_supports_links(array(
    'has_sessions' => true, 'start_date' => '2026-03-22 10:00:00',
));
worship_query_assert(is_wp_error($multi) && 400 === (int) ($multi->get_error_data()['status'] ?? 0), 'multi-session link target was accepted');
$session = IARF_Cal_Worship_Query::target_supports_links(array(
    'event_type' => 'session', 'parent_id' => 10, 'start_date' => '2026-03-22 10:00:00',
));
worship_query_assert(is_wp_error($session) && 400 === (int) ($session->get_error_data()['status'] ?? 0), 'session link target was accepted');
$undated = IARF_Cal_Worship_Query::target_supports_links(array('event_type' => 'single', 'start_date' => ''));
worship_query_assert(is_wp_error($undated) && 400 === (int) ($undated->get_error_data()['status'] ?? 0), 'undated link target was accepted');

// Bounded series schedule: local wall-clock stepping across DST and no silent
// truncation of a finite end date or an occurrence count.
$berlin = new DateTimeZone('Europe/Berlin');
$weekly = IARF_Cal_Worship_Query::series_schedule_contract(
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2026-04-05'),
    '2026-03-22 10:00:00',
    $berlin
);
worship_query_assert(is_array($weekly) && 'weekly' === $weekly['frequency'] && 3 === $weekly['count'], 'weekly on-date count across DST was wrong');
$biweekly = IARF_Cal_Worship_Query::series_schedule_contract(
    array('recurrence_type' => 'biweekly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2026-04-05'),
    '2026-03-22 10:00:00',
    $berlin
);
worship_query_assert(is_array($biweekly) && 2 === $biweekly['count'], 'biweekly on-date count was wrong');
$triweekly = IARF_Cal_Worship_Query::series_schedule_contract(
    array('recurrence_type' => 'triweekly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2026-04-12'),
    '2026-03-22 10:00:00',
    $berlin
);
worship_query_assert(is_array($triweekly) && 2 === $triweekly['count'], 'triweekly on-date count was wrong');
$counted = IARF_Cal_Worship_Query::series_schedule_contract(
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'after_occurrences', 'recurrence_occurrences' => '3'),
    '2026-03-22 10:00:00',
    $berlin
);
worship_query_assert(is_array($counted) && 3 === $counted['count'], 'occurrence-count series was wrong');

foreach (array(
    array('recurrence_type' => 'monthly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2026-05-22'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'after_occurrences', 'recurrence_occurrences' => '0'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'after_occurrences', 'recurrence_occurrences' => '101'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'after_occurrences', 'recurrence_occurrences' => '2.5'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2026-02-30'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2026-03-01'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'on_date', 'recurrence_end_date' => '2029-12-31'),
    array('recurrence_type' => 'weekly', 'recurrence_end_type' => 'forever'),
) as $index => $invalid_schedule) {
    $invalid_series = IARF_Cal_Worship_Query::series_schedule_contract($invalid_schedule, '2026-03-22 10:00:00', $berlin);
    worship_query_assert(is_wp_error($invalid_series) && 400 === (int) ($invalid_series->get_error_data()['status'] ?? 0), 'invalid bounded series was accepted: ' . $index);
}

// Stable keyed series identity: deterministic, actor-independent, site-scoped,
// shaped like an existing native recurrence id and never the raw key.
$GLOBALS['wpdb']->prefix = 'wp_';
$keyed_series = IARF_Cal_Worship_Query::series_recurrence_id_for_key('0123456789abcdef');
worship_query_assert(1 === preg_match('/^rec-[a-f0-9]{32}$/', $keyed_series), 'keyed series identity shape is wrong');
worship_query_assert($keyed_series === IARF_Cal_Worship_Query::series_recurrence_id_for_key('0123456789abcdef'), 'keyed series identity is not deterministic');
worship_query_assert($keyed_series !== IARF_Cal_Worship_Query::series_recurrence_id_for_key('fedcba9876543210'), 'different keys shared a series identity');
$GLOBALS['wpdb']->prefix = 'wp_2_';
worship_query_assert($keyed_series !== IARF_Cal_Worship_Query::series_recurrence_id_for_key('0123456789abcdef'), 'keyed series identity was not site-scoped');
$GLOBALS['wpdb']->prefix = 'wp_';
$empty_key_identity = IARF_Cal_Worship_Query::series_recurrence_id_for_key('');
worship_query_assert(is_wp_error($empty_key_identity), 'empty key derived a series identity');

// The fresh-claim fence reads every row for the identity, including statuses
// the caller cannot see, and reports a database failure instead of assuming
// the series is absent.
$GLOBALS['wpdb']->col_rows = array('7', '9');
$GLOBALS['wpdb']->col_error = '';
worship_query_assert(array(7, 9) === IARF_Cal_Worship_Query::series_rows_for_recurrence_id('rec-abc'), 'series row read did not return integer IDs');
$GLOBALS['wpdb']->col_error = 'database unavailable';
$failed_rows = IARF_Cal_Worship_Query::series_rows_for_recurrence_id('rec-abc');
worship_query_assert(is_wp_error($failed_rows) && 503 === (int) ($failed_rows->get_error_data()['status'] ?? 0), 'checked series row read swallowed a database error');
$GLOBALS['wpdb']->col_error = '';
$GLOBALS['wpdb']->col_rows = array();

echo "Worship query same-link contract passed.\n";
