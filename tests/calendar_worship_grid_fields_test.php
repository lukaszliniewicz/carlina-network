<?php
/**
 * Worship month-grid fast path: field-for-field equality with the full path.
 *
 * A worship request whose _fields are all grid fields must return exactly
 * the values the full preparation returns for those fields (types included),
 * without the tag/LMS/catalogue prewarm work. If any row in the page needs
 * the full path, the whole request is served by the full path instead.
 * Non-worship and non-grid _fields requests keep the old path, including
 * the per_page cap of 100, which only a worship grid request may exceed
 * (up to 500). The real controller and the real display-projection trait
 * run here; the database, catalogue and media helpers around them are
 * stubbed.
 *
 * Run with: php tests/calendar_worship_grid_fields_test.php
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$repository_root = dirname(__DIR__);
$calendar_includes = $repository_root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

if (!defined('ABSPATH')) {
    define('ABSPATH', $repository_root . '/');
}

$GLOBALS['grid_test_actor'] = 0;
$GLOBALS['grid_test_filters'] = array();
$GLOBALS['grid_test_options'] = array(
    'iarf_cal_event_url_base' => 'event',
    'iarf_cal_default_page' => 55,
);

if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller {
        protected $namespace;
        protected $rest_base;
        public $schema = null;

        public function get_collection_params() {
            return array(
                'per_page' => array(
                    'description'       => 'Maximum number of items to be returned in result set.',
                    'type'              => 'integer',
                    'default'           => 10,
                    'minimum'           => 1,
                    'maximum'           => 100,
                    'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => 'absint',
                ),
                'page' => array(
                    'type'              => 'integer',
                    'default'           => 1,
                    'minimum'           => 1,
                    'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => 'absint',
                ),
                'orderby' => array(
                    'type'              => 'string',
                    'default'           => 'date',
                    'enum'              => array(),
                    'validate_callback' => 'rest_validate_request_arg',
                ),
            );
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response {
        private $data;
        public $status;
        private array $links = array();

        public function __construct($data = null, $status = 200) {
            $this->data = $data;
            $this->status = $status;
        }

        public function get_data() {
            return $this->data;
        }

        public function set_data($data) {
            $this->data = $data;
        }

        public function add_links($links) {
            foreach ((array) $links as $rel => $items) {
                if (isset($items['href'])) {
                    $items = array($items);
                }
                foreach ((array) $items as $item) {
                    $this->links[$rel][] = array(
                        'href' => (string) ($item['href'] ?? ''),
                        'attributes' => (array) ($item['attributes'] ?? array()),
                    );
                }
            }
        }

        public function get_links(): array {
            return $this->links;
        }
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public $data = array()) {}

        public function get_error_code() { return $this->code; }

        public function get_error_message() { return $this->message; }

        public function get_error_messages() { return array($this->message); }

        public function get_error_data() { return $this->data; }
    }
}

function is_wp_error($thing) { return $thing instanceof WP_Error; }
// Core's integer schema validation, in core's order (type, bounds,
// integer), for validate_per_page() outside WordPress.
function rest_validate_value_from_schema($value, $args, $param = '') {
    if (!is_numeric($value)) {
        return new WP_Error('rest_invalid_type', sprintf('%1$s is not of type %2$s.', $param, 'integer'), array('param' => $param));
    }
    if ($value > $args['maximum'] || $value < $args['minimum']) {
        return new WP_Error('rest_out_of_bounds', sprintf('%1$s must be between %2$d (inclusive) and %3$d (inclusive)', $param, $args['minimum'], $args['maximum']));
    }
    if (round((float) $value) !== (float) $value) {
        return new WP_Error('rest_invalid_type', sprintf('%1$s is not of type %2$s.', $param, 'integer'), array('param' => $param));
    }
    return true;
}
function __($text, $domain = null) { return $text; }
function add_action(...$args) {}
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['grid_test_filters'][$hook][] = array('callback' => $callback, 'priority' => (int) $priority, 'accepted_args' => (int) $accepted_args);
}
function apply_filters($hook, $value, ...$args) {
    $filters = $GLOBALS['grid_test_filters'][$hook] ?? array();
    usort($filters, static fn($a, $b) => $a['priority'] <=> $b['priority']);
    foreach ($filters as $filter) {
        $accepted = array_slice($args, 0, max(0, $filter['accepted_args'] - 1));
        $value = call_user_func_array($filter['callback'], array_merge(array($value), $accepted));
    }
    return $value;
}
function get_current_user_id() { return (int) $GLOBALS['grid_test_actor']; }
function is_user_logged_in() { return (int) $GLOBALS['grid_test_actor'] > 0; }
function current_user_can($capability) { return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && (int) $GLOBALS['grid_test_actor'] > 0; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function rest_sanitize_boolean($value) { return filter_var($value, FILTER_VALIDATE_BOOLEAN); }
function absint($value) { return abs((int) $value); }
function rest_url($path = '') { return 'https://calendar.test/wp-json/' . ltrim((string) $path, '/'); }
function wp_parse_slug_list($input) {
    if (is_array($input)) {
        return array_values(array_filter(array_map('trim', $input), static fn($v) => '' !== $v));
    }
    return array_values(array_filter(array_map('trim', explode(',', (string) $input)), static fn($v) => '' !== $v));
}
function get_option($key, $default = false) { return $GLOBALS['grid_test_options'][$key] ?? $default; }
function get_permalink($id) { return 'https://calendar.test/calendar-page/'; }
function home_url($path = '') { return 'https://calendar.test' . ('' !== (string) $path ? '/' . ltrim((string) $path, '/') : ''); }
function trailingslashit($value) { return rtrim((string) $value, '/') . '/'; }
function wpautop($value) { return $value; }
function wp_kses_post($value) { return $value; }
function wp_get_attachment_image_src($id, $size) { return false; }
function get_user_by($field, $value) { return false; }
function iarf_cal_event_content_language($item) { return 'en'; }
function iarf_cal_public_events_cache_params_are_safe($request) { return false; }
function iarf_cal_public_cache_key($type, $parts = array()) { return $type . ':' . json_encode($parts); }
function iarf_cal_public_cache_get($key) { return false; }
function iarf_cal_public_cache_set($key, $value) { return true; }

class Grid_Test_Request implements ArrayAccess {
    public function __construct(private array $params = array()) {}
    public function get_param($key) { return $this->params[$key] ?? null; }
    public function set_param($key, $value) { $this->params[$key] = $value; }
    public function get_params() { return $this->params; }
    public function offsetExists($offset): bool { return isset($this->params[$offset]); }
    public function offsetGet($offset): mixed { return $this->params[$offset] ?? null; }
    public function offsetSet($offset, $value): void { $this->params[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->params[$offset]); }
}

class IARF_Cal_Worship_Query {
    public const PRESET_WORSHIP = 'worship';
    public const PRESET_GENERAL = 'general';
    public static array $preload_calls = array();
    public static array $links_by_event = array();

    public static function preset($request) {
        $preset = $request->get_param('preset');
        return in_array($preset, array('worship', 'general'), true) ? $preset : '';
    }

    public static function collection_args($request) {
        return array(
            'categories' => array(5),
            'categories_exclude' => array(),
            'worship_link_sql' => '',
            'public_only' => true,
            'requires_start_date' => true,
            'single_events_only' => true,
        );
    }

    public static function preload_links($event_ids) {
        self::$preload_calls[] = array_values(array_map('intval', (array) $event_ids));
    }

    public static function links_for_event($event_id, $staff = false) {
        return self::$links_by_event[(int) $event_id] ?? array();
    }

    public static function revision_for_event($event_id) { return 'rev-1'; }
    public static function series_has_raw_links($recurrence_id) { return false; }
}

class IARF_Cal_Database {
    public static array $fixtures = array();
    public static array $tags_calls = array();
    public static array $tags_by_id = array();

    public static function current_user_can_moderate_events() {
        return current_user_can('edit_others_posts');
    }

    public static function get_events_with_categories($args = array()) {
        $fixtures = unserialize(serialize(self::$fixtures));
        $limit = (int) ($args['limit'] ?? -1);
        $offset = (int) ($args['offset'] ?? 0);
        if ($limit > 0) {
            return array_slice($fixtures, $offset, $limit);
        }
        return array_slice($fixtures, $offset);
    }

    public static function get_event_tags_for_events($event_ids) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $event_ids), static fn($id) => $id > 0)));
        self::$tags_calls[] = $ids;
        $map = array();
        foreach ($ids as $id) {
            $map[$id] = self::$tags_by_id[$id] ?? array();
        }
        return $map;
    }

    public static function get_event_tags($id) { return self::$tags_by_id[(int) $id] ?? array(); }
    public static function get_event_organisers($event) { return array(); }
    public static function organisers_to_display($names) { return ''; }
    public static function current_user_has_member_access() { return (int) $GLOBALS['grid_test_actor'] > 0; }
    public static function user_can_view_event($event, $user_id = 0, $context = 'view') { return true; }
}

class IARF_Cal_Protected_Media {
    public static function apply_to_event($event) { return $event; }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/avatar-privacy.php';
require_once $calendar_includes . '/traits/trait-iarf-cal-display-projection.php';

class IARF_Cal_Helpers {
    use IARF_Cal_Display_Projection_Trait;

    public static array $prewarm_calls = array();

    public static function prewarm_contributors($events) {
        unset($events);
    }
    public static function prewarm_lms_enrollments($events) {
        self::$prewarm_calls[] = array_map(static fn($e) => (int) ($e->id ?? 0), (array) $events);
    }

    // Copy of the real helper in trait-iarf-cal-media-export-helpers.php.
    public static function get_event_url($event) {
        $base = trim(get_option('iarf_cal_event_url_base', 'event'), '/');
        if ($base === '') {
            $base = 'event';
        }
        if (empty($event->slug)) {
            return '#';
        }
        $default_page_id = get_option('iarf_cal_default_page', 0);
        if ($default_page_id) {
            $page_url = get_permalink($default_page_id);
            return trailingslashit(rtrim($page_url, '/')) . trailingslashit($base) . $event->slug . '/';
        }
        return home_url(trailingslashit('/' . $base . '/' . $event->slug));
    }

    public static function normalize_image_position($value) { return (string) $value; }
    public static function get_event_image_variants($id) { return array(); }
    public static function get_event_image_variants_from_local_url($url) { return array(); }
    public static function resolve_attachment_id_from_image_url($url) { return 0; }
    public static function apply_public_event_image_delivery($event, $image_id = 0) { return $event; }
    public static function get_google_calendar_url($event) { return ''; }
    public static function get_ics_url($event) { return ''; }
}

require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

$checks = 0;
function grid_assert(bool $condition, string $message): void {
    global $checks;
    ++$checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function grid_assert_same($expected, $actual, string $path): void {
    global $checks;
    ++$checks;
    if (is_array($expected) && is_array($actual)) {
        $expected_keys = array_keys($expected);
        $actual_keys = array_keys($actual);
        sort($expected_keys);
        sort($actual_keys);
        if ($expected_keys !== $actual_keys) {
            throw new RuntimeException($path . ': key sets differ, expected [' . implode(',', $expected_keys) . '] got [' . implode(',', $actual_keys) . ']');
        }
        foreach ($expected as $key => $value) {
            grid_assert_same($value, $actual[$key], $path . '.' . $key);
        }
        return;
    }
    if ($expected !== $actual) {
        throw new RuntimeException($path . ': expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
    }
}

function grid_event(array $overrides = array()) {
    $event = (object) array(
        'id' => '101',
        'title' => 'Morning Prayer',
        'description' => '',
        'status' => 'approved',
        'event_type' => 'single',
        'slug' => 'morning-prayer',
        'start_date' => '2027-01-03 10:00:00',
        'end_date' => '2027-01-03 11:00:00',
        'all_day' => '0',
        'use_override_link' => '0',
        'override_link' => '',
        'event_timezone' => 'Europe/London',
        'sessions' => array(),
        'image_id' => 0,
        'image_url' => '',
        'image_position' => '',
        'image_width' => 0,
        'image_height' => 0,
        'video_id' => 0,
        'video_url' => '',
        'video_type' => '',
        'source_type' => '',
        'source_id' => 0,
        'source_sub_id' => 0,
        'contributors' => '',
        'course_link' => '',
        'contact_user_id' => 0,
        'contact_display_name' => '',
        'created_by' => 1,
        'parent_id' => 0,
        'recurrence_id' => '',
        'highlighted' => '0',
    );
    foreach ($overrides as $key => $value) {
        $event->{$key} = $value;
    }
    return $event;
}

function grid_project($data, $request) {
    $fields = wp_parse_slug_list($request->get_param('_fields'));
    if (empty($fields)) {
        return $data;
    }
    $top_level = array();
    $nested_sessions = array();
    foreach ($fields as $field) {
        if (0 === strpos($field, 'sessions.')) {
            $nested_sessions[] = substr($field, strlen('sessions.'));
            $top_level[] = 'sessions';
        } elseif (false === strpos($field, '.')) {
            $top_level[] = $field;
        }
    }
    $top_level = array_unique($top_level);
    foreach (array_keys($data) as $key) {
        if (!in_array($key, $top_level, true)) {
            unset($data[$key]);
        }
    }
    if (!empty($nested_sessions) && isset($data['sessions']) && is_array($data['sessions'])) {
        foreach ($data['sessions'] as &$session) {
            foreach (array_keys($session) as $key) {
                if (!in_array('sessions.' . $key, $fields, true)) {
                    unset($session[$key]);
                }
            }
        }
        unset($session);
    }
    return $data;
}

function grid_reference_item($controller, $stored, array $params, array $tags_map) {
    $request = new Grid_Test_Request($params);
    $clone = unserialize(serialize($stored));
    $prepared = IARF_Cal_Helpers::prepare_event_for_display($clone, null, $tags_map);
    $response = $controller->prepare_item_for_response($prepared, $request);
    $item = $controller->prepare_response_for_collection($response);
    return grid_project(is_array($item) ? $item : array(), $request);
}

function grid_reset_counters(): void {
    IARF_Cal_Database::$tags_calls = array();
    IARF_Cal_Helpers::$prewarm_calls = array();
    IARF_Cal_Worship_Query::$preload_calls = array();
}

function grid_run_get_items($controller, array $fixtures, array $params) {
    IARF_Cal_Database::$fixtures = $fixtures;
    grid_reset_counters();
    $request = new Grid_Test_Request($params);
    $response = $controller->get_items($request);
    grid_assert($response instanceof WP_REST_Response, 'get_items did not return a response');
    return $response->get_data();
}

/**
 * Run get_items() and reduce its output the way core reduces a
 * collection response for _fields, using the request as get_items()
 * left it (the full path may have extended _fields during
 * preparation). This is the HTTP-visible result of a full-path
 * request; the fast path already returns only the requested fields.
 */
function grid_run_get_items_projected($controller, array $fixtures, array $params) {
    IARF_Cal_Database::$fixtures = $fixtures;
    grid_reset_counters();
    $request = new Grid_Test_Request($params);
    $response = $controller->get_items($request);
    grid_assert($response instanceof WP_REST_Response, 'get_items did not return a response');
    $data = $response->get_data();
    grid_assert(is_array($data), 'get_items data is not an array');
    return array_map(
        static fn($item) => grid_project(is_array($item) ? $item : array(), $request),
        $data
    );
}

/**
 * The wrapping core applies to a validate_callback error in
 * WP_REST_Request::has_valid_params(): the error message becomes the
 * per-parameter detail, and the response code is rest_invalid_param
 * with a 400 status.
 */
function grid_core_wrapped_validate_error(WP_Error $error, string $param) {
    return new WP_Error(
        'rest_invalid_param',
        sprintf(__('Invalid parameter(s): %s'), $param),
        array(
            'status' => 400,
            'params' => array($param => implode(' ', $error->get_error_messages())),
        )
    );
}

$grid_fields = 'id,title,event_type,event_url,use_override_link,override_link,start_date,end_date,all_day,event_timezone,sessions';
$single_fixtures = array(
    grid_event(array('id' => '101', 'title' => 'Fish &amp; Chips &quot;Service&quot;')),
    grid_event(array(
        'id' => '102', 'title' => 'All day vigil', 'slug' => 'all-day-vigil',
        'all_day' => '1', 'use_override_link' => '', 'end_date' => null, 'override_link' => null,
        'start_date' => '2027-01-04 00:00:00', 'event_timezone' => 'UTC',
    )),
    grid_event(array(
        'id' => '103', 'title' => 'Override service', 'slug' => 'override-service',
        'use_override_link' => '1', 'override_link' => 'https://example.test/join',
    )),
    grid_event(array(
        'id' => '104', 'title' => 'Series Sunday', 'slug' => 'series-sunday',
        'recurrence_id' => 'rec-abc123',
    )),
    grid_event(array('id' => '105', 'title' => 'No slug', 'slug' => '')),
);
IARF_Cal_Worship_Query::$links_by_event = array(
    104 => array(array('entity_id' => 10, 'offering_id' => 'live-one')),
);
IARF_Cal_Database::$tags_by_id = array(101 => array('Music'), 201 => array('SessionTag'));
$tags_map = array(101 => array('Music'), 102 => array(), 103 => array(), 104 => array(), 105 => array(), 106 => array(), 107 => array(), 201 => array('SessionTag'));

$controller = new IARF_Cal_REST_Events_Controller();
$GLOBALS['grid_test_actor'] = 0;

// Fast path: singles, guest. No prewarm work at all.
$params = array('preset' => 'worship', '_fields' => $grid_fields, 'per_page' => 100, 'page' => 1);
$fast = grid_run_get_items($controller, $single_fixtures, $params);
grid_assert(IARF_Cal_Database::$tags_calls === array(), 'fast path queried tags');
grid_assert(IARF_Cal_Helpers::$prewarm_calls === array(), 'fast path prewarmed LMS enrolments');
grid_assert(IARF_Cal_Worship_Query::$preload_calls === array(), 'fast path preloaded worship links');
foreach ($single_fixtures as $index => $stored) {
    $expected = grid_reference_item($controller, $stored, $params, $tags_map);
    grid_assert_same($expected, $fast[$index], 'worship-grid[' . $stored->id . ']');
}
grid_assert($fast[0]['id'] === '101', 'id type changed (string from the row must stay)');
grid_assert($fast[0]['all_day'] === false && $fast[0]['use_override_link'] === false, 'boolean casts differ');
grid_assert($fast[0]['title'] === 'Fish &amp; Chips &quot;Service&quot;', 'entity-encoded title changed');
grid_assert($fast[0]['event_url'] === 'https://calendar.test/calendar-page/event/morning-prayer/', 'event_url differs');
grid_assert($fast[1]['all_day'] === true && $fast[1]['use_override_link'] === false, 'all-day/empty-string casts differ');
grid_assert($fast[1]['end_date'] === null && $fast[1]['override_link'] === null, 'stored nulls changed');
// A visitor gets no conference-page link from the grid, and the flag still says the event has one.
grid_assert($fast[2]['use_override_link'] === true && $fast[2]['override_link'] === '', 'a visitor received the conference-page link');
// An approved member keeps it. Fresh rows, because the projection changes the row it is given.
$GLOBALS['grid_test_actor'] = 9;
$member_rows = array(grid_event(array(
    'id' => '103', 'title' => 'Override service', 'slug' => 'override-service',
    'use_override_link' => '1', 'override_link' => 'https://example.test/join',
)));
$member_fast = grid_run_get_items($controller, $member_rows, $params);
grid_assert($member_fast[0]['override_link'] === 'https://example.test/join', 'an approved member lost the conference-page link');
$GLOBALS['grid_test_actor'] = 0;
grid_assert($fast[4]['event_url'] === '#', 'slugless event_url differs');
grid_assert(!array_key_exists('worship_links', $fast[3]) && !array_key_exists('description', $fast[3]), 'fast item leaked non-grid fields');

// Subset without a timezone: the full path injects event_timezone, so the
// fast path must too.
$params_subset = array('preset' => 'worship', '_fields' => 'id,start_date', 'per_page' => 100, 'page' => 1);
$fast_subset = grid_run_get_items($controller, array($single_fixtures[0]), $params_subset);
$expected_subset = grid_reference_item($controller, $single_fixtures[0], $params_subset, $tags_map);
grid_assert_same($expected_subset, $fast_subset[0], 'worship-grid-subset');

// Parent with sessions: the whole request takes the full path, for
// bare and nested sessions alike. The projection stands in for core's
// _fields filtering of that full-path output.
$session = grid_event(array(
    'id' => '201', 'title' => 'Second sitting', 'slug' => 'second-sitting',
    'event_type' => 'session', 'parent_id' => 106,
    'start_date' => '2027-01-03 15:00:00', 'end_date' => '2027-01-03 16:00:00',
    'all_day' => '', 'event_timezone' => '',
));
$parent = grid_event(array(
    'id' => '106', 'title' => 'Parent service', 'slug' => 'parent-service',
    'event_type' => 'parent', 'all_day' => '1', 'event_timezone' => 'Europe/Paris',
    'sessions' => array($session),
));
$params_parent = array('preset' => 'worship', '_fields' => $grid_fields, 'per_page' => 100, 'page' => 1);
$fast_parent = grid_run_get_items_projected($controller, array($parent), $params_parent);
grid_assert(IARF_Cal_Worship_Query::$preload_calls !== array(), 'parent page did not preload links');
grid_assert_same(grid_reference_item($controller, $parent, $params_parent, $tags_map), $fast_parent[0], 'worship-grid-parent');
grid_assert($fast_parent[0]['sessions'][0]['event_timezone'] === 'Europe/Paris', 'session timezone inheritance lost on the full path');

$params_nested = array('preset' => 'worship', '_fields' => 'id,title,sessions.id,sessions.start_date,sessions.event_timezone', 'per_page' => 100, 'page' => 1);
$fast_nested = grid_run_get_items_projected($controller, array($parent), $params_nested);
grid_assert_same(grid_reference_item($controller, $parent, $params_nested, $tags_map), $fast_nested[0], 'worship-grid-nested-sessions');

// Archived title prefix is editor-dependent: the full path must reproduce it.
$archived = grid_event(array('id' => '107', 'title' => 'Old Service', 'status' => 'archived'));
$GLOBALS['grid_test_actor'] = 9;
$fast_archived = grid_run_get_items_projected($controller, array($archived), $params);
grid_assert_same(grid_reference_item($controller, $archived, $params, $tags_map), $fast_archived[0], 'worship-grid-archived');
grid_assert($fast_archived[0]['title'] === '[ARCHIVED] Old Service', 'archived prefix lost');
$GLOBALS['grid_test_actor'] = 0;

// A mixed page is served entirely by the full path: the fast-eligible
// row beside the parent is prewarmed, preloaded and tagged with the
// rest of the page, and every item equals its full-path reference.
$mixed_parent = grid_run_get_items_projected($controller, array($single_fixtures[0], $parent), $params_parent);
grid_assert(IARF_Cal_Helpers::$prewarm_calls === array(array(101, 106)), 'mixed page did not prewarm every event');
grid_assert(IARF_Cal_Worship_Query::$preload_calls === array(array(101, 106)), 'mixed page did not preload every event');
grid_assert(IARF_Cal_Database::$tags_calls === array(array(101, 106, 201)), 'mixed page did not query tags for every event');
grid_assert(count($mixed_parent) === 2 && $mixed_parent[0]['id'] === '101' && $mixed_parent[1]['id'] === '106', 'mixed page order changed');
grid_assert_same(grid_reference_item($controller, $single_fixtures[0], $params_parent, $tags_map), $mixed_parent[0], 'worship-grid-mixed-single');
grid_assert_same(grid_reference_item($controller, $parent, $params_parent, $tags_map), $mixed_parent[1], 'worship-grid-mixed-parent');

// The same for an archived row beside a fast-eligible row, as an editor.
$GLOBALS['grid_test_actor'] = 9;
$mixed_archived = grid_run_get_items_projected($controller, array($single_fixtures[0], $archived), $params);
grid_assert(IARF_Cal_Helpers::$prewarm_calls === array(array(101, 107)), 'archived mixed page did not prewarm every event');
grid_assert(IARF_Cal_Worship_Query::$preload_calls === array(array(101, 107)), 'archived mixed page did not preload every event');
grid_assert_same(grid_reference_item($controller, $single_fixtures[0], $params, $tags_map), $mixed_archived[0], 'worship-grid-mixed-archived-single');
grid_assert_same(grid_reference_item($controller, $archived, $params, $tags_map), $mixed_archived[1], 'worship-grid-mixed-archived');
grid_assert($mixed_archived[1]['title'] === '[ARCHIVED] Old Service', 'archived prefix lost on a mixed page');

// And for a private row beside a fast-eligible row, as an editor.
$private = grid_event(array('id' => '108', 'title' => 'Closed Service', 'status' => 'private'));
$tags_map[108] = array();
$mixed_private = grid_run_get_items_projected($controller, array($single_fixtures[0], $private), $params);
grid_assert(IARF_Cal_Helpers::$prewarm_calls === array(array(101, 108)), 'private mixed page did not prewarm every event');
grid_assert(IARF_Cal_Worship_Query::$preload_calls === array(array(101, 108)), 'private mixed page did not preload every event');
grid_assert_same(grid_reference_item($controller, $single_fixtures[0], $params, $tags_map), $mixed_private[0], 'worship-grid-mixed-private-single');
grid_assert_same(grid_reference_item($controller, $private, $params, $tags_map), $mixed_private[1], 'worship-grid-mixed-private');
grid_assert($mixed_private[1]['title'] === '[PRIVATE] Closed Service', 'private prefix lost on a mixed page');
$GLOBALS['grid_test_actor'] = 0;

// Non-worship and non-grid _fields requests take the old full path.
foreach (array(
    'non-worship' => array('preset' => '', '_fields' => $grid_fields, 'per_page' => 100, 'page' => 1),
    'non-grid-fields' => array('preset' => 'worship', '_fields' => 'id,description', 'per_page' => 100, 'page' => 1),
    'no-fields' => array('preset' => 'worship', 'per_page' => 100, 'page' => 1),
) as $label => $old_params) {
    $old = grid_run_get_items($controller, array($single_fixtures[0]), $old_params);
    grid_assert(IARF_Cal_Helpers::$prewarm_calls !== array(), $label . ': old path did not prewarm');
    grid_assert(IARF_Cal_Worship_Query::$preload_calls !== array(), $label . ': old path did not preload links');
    grid_assert(IARF_Cal_Database::$tags_calls !== array(), $label . ': old path did not query tags');
    grid_assert(array_key_exists('description', $old[0]), $label . ': old path output was reduced');
}

// Page size: the schema allows 500, validation applies 500 only to a
// worship grid request and keeps 100 (with core's old error) otherwise.
$collection_params = $controller->get_collection_params();
grid_assert(($collection_params['per_page']['maximum'] ?? null) === 500, 'per_page schema maximum is not 500');
grid_assert(($collection_params['per_page']['minimum'] ?? null) === 1, 'per_page schema minimum changed');
grid_assert(($collection_params['per_page']['validate_callback'] ?? null) === array($controller, 'validate_per_page'), 'per_page validate_callback is not the controller validator');
grid_assert(($collection_params['per_page']['sanitize_callback'] ?? null) === array($controller, 'sanitize_per_page'), 'per_page sanitize_callback changed');

$grid_request = new Grid_Test_Request(array('preset' => 'worship', '_fields' => $grid_fields, 'per_page' => 500, 'page' => 1));
grid_assert($controller->validate_per_page(500, $grid_request, 'per_page') === true, 'grid per_page 500 refused');
grid_assert($controller->validate_per_page(100, $grid_request, 'per_page') === true, 'grid per_page 100 refused');
$grid_over = $controller->validate_per_page(501, $grid_request, 'per_page');
grid_assert(is_wp_error($grid_over), 'grid per_page 501 accepted');
grid_assert($grid_over->get_error_code() === 'rest_out_of_bounds', 'grid per_page 501 error code changed');
grid_assert($grid_over->get_error_message() === 'per_page must be between 1 (inclusive) and 500 (inclusive)', 'grid per_page 501 message changed');

foreach (array(
    'worship non-grid fields' => array('preset' => 'worship', '_fields' => 'id,description', 'per_page' => 101, 'page' => 1),
    'worship no fields' => array('preset' => 'worship', 'per_page' => 101, 'page' => 1),
    'grid fields without the worship preset' => array('preset' => '', '_fields' => $grid_fields, 'per_page' => 101, 'page' => 1),
    'general preset with grid fields' => array('preset' => 'general', '_fields' => $grid_fields, 'per_page' => 101, 'page' => 1),
) as $label => $non_grid_params) {
    $non_grid_request = new Grid_Test_Request($non_grid_params);
    $error = $controller->validate_per_page(101, $non_grid_request, 'per_page');
    grid_assert(is_wp_error($error), $label . ': per_page 101 accepted');
    grid_assert($error->get_error_code() === 'rest_out_of_bounds', $label . ': inner error code changed');
    grid_assert($error->get_error_message() === 'per_page must be between 1 (inclusive) and 100 (inclusive)', $label . ': inner error message changed');
    $wrapped = grid_core_wrapped_validate_error($error, 'per_page');
    grid_assert($wrapped->get_error_code() === 'rest_invalid_param', $label . ': wrapped error code is not rest_invalid_param');
    grid_assert($wrapped->get_error_message() === 'Invalid parameter(s): per_page', $label . ': wrapped error message changed');
    grid_assert(($wrapped->get_error_data()['status'] ?? null) === 400, $label . ': wrapped error status is not 400');
    grid_assert(($wrapped->get_error_data()['params']['per_page'] ?? null) === 'per_page must be between 1 (inclusive) and 100 (inclusive)', $label . ': wrapped per_page detail changed');
    grid_assert($controller->validate_per_page(100, $non_grid_request, 'per_page') === true, $label . ': per_page 100 refused');
}

// Sanitising caps at the same per-request maximum (the backstop for
// direct calls, where no validation has run).
grid_assert($controller->sanitize_per_page(500, $grid_request) === 500, 'grid sanitize did not keep 500');
grid_assert($controller->sanitize_per_page(501, $grid_request) === 500, 'grid sanitize did not cap at 500');
grid_assert($controller->sanitize_per_page(500, new Grid_Test_Request(array('preset' => 'worship', '_fields' => 'id,description'))) === 100, 'non-grid sanitize did not cap at 100');
grid_assert($controller->sanitize_per_page(500) === 100, 'request-less sanitize did not cap at 100');
grid_assert($controller->sanitize_per_page(0, $grid_request) === 50, 'grid sanitize default changed');

// A grid request with per_page 500 returns up to 500 items in one page,
// still on the fast path, and the next page continues after them.
$many_fixtures = array();
for ($i = 0; $i < 550; ++$i) {
    $many_fixtures[] = grid_event(array('id' => (string) (1000 + $i), 'slug' => 'many-' . $i, 'title' => 'Many ' . $i));
}
$many_page = grid_run_get_items($controller, $many_fixtures, array('preset' => 'worship', '_fields' => $grid_fields, 'per_page' => 500, 'page' => 1));
grid_assert(count($many_page) === 500, 'grid per_page 500 page is not 500 items');
grid_assert($many_page[0]['id'] === '1000' && $many_page[499]['id'] === '1499', 'grid per_page 500 page bounds changed');
grid_assert(IARF_Cal_Database::$tags_calls === array() && IARF_Cal_Helpers::$prewarm_calls === array(), 'grid per_page 500 page left the fast path');
$many_page_two = grid_run_get_items($controller, $many_fixtures, array('preset' => 'worship', '_fields' => $grid_fields, 'per_page' => 500, 'page' => 2));
grid_assert(count($many_page_two) === 50 && $many_page_two[0]['id'] === '1500', 'grid per_page 500 second page changed');

echo 'Calendar worship grid fields test passed (' . $checks . " checks).\n";
