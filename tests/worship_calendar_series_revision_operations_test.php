<?php
/**
 * Standalone behavior test for managed worship-series revision preview and apply.
 *
 * The real controller class is loaded from a temporary source copy that composes
 * the new trait, so the trait's calls to the controller's private lock,
 * transaction, public-field and relation-projection helpers run unmodified. The
 * real series storage, reconciliation planner and recurrence planner are used.
 * WordPress, the REST layer, the event/relation/query services, the overlap
 * reader and the database connection are deterministic doubles, so no fixture,
 * browser, network or installed WordPress is needed.
 *
 * Covered: preview shape and zero side effects, stale revision, stale preview
 * fingerprint (with no replacement fingerprint returned), route-only identity,
 * the closed query contract, permissions, time update, cancellation, addition
 * with an explicit template including its reviewed content language and
 * optional organiser names, future freeze, unsupported row scope, per-date
 * overlap, pairwise overlap introduced by the revision, pre-existing overlap
 * tolerated, exact IDs links times and metadata, nth-write rollback, an
 * unproven first rollback with a single final cleanup, an outer deferred queue
 * left alone, planner marker/native-status consistency, and uncertain commit
 * handling.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$plugin_root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$calendar    = $plugin_root . '/inc/modules/events/calendar/includes';
$abspath     = rtrim(sys_get_temp_dir(), '/') . '/iarf-worship-revision-' . bin2hex(random_bytes(6));
mkdir($abspath, 0777, true);

define('ABSPATH', $abspath . '/');
define('ARRAY_A', 'ARRAY_A');

/* -------------------------------------------------------------------------
 * Minimal WordPress surface.
 * ---------------------------------------------------------------------- */

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public $code;
        public $message;
        public $data;

        public function __construct($code = '', $message = '', $data = array())
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data()
        {
            return $this->data;
        }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}
if (!function_exists('__')) {
    function __($text, $domain = null)
    {
        return $text;
    }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args)
    {
        return $value;
    }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args)
    {
        return null;
    }
}
if (!function_exists('add_action')) {
    function add_action($hook, $callback = null, $priority = 10, $accepted = 1)
    {
        return true;
    }
}
if (!function_exists('add_filter')) {
    function add_filter($hook, $callback = null, $priority = 10, $accepted = 1)
    {
        return true;
    }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false)
    {
        return $GLOBALS['revision_options'][$key] ?? $default;
    }
}
if (!function_exists('update_option')) {
    function update_option($key, $value, $autoload = null)
    {
        $GLOBALS['revision_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value, $flags = 0)
    {
        return json_encode($value, $flags);
    }
}
if (!function_exists('is_user_logged_in')) {
    function is_user_logged_in()
    {
        return (int) ($GLOBALS['revision_user'] ?? 0) > 0;
    }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return (int) ($GLOBALS['revision_user'] ?? 0);
    }
}
if (!function_exists('current_user_can')) {
    function current_user_can($capability, ...$args)
    {
        return !empty($GLOBALS['revision_caps'][$capability]);
    }
}
if (!function_exists('number_format_i18n')) {
    function number_format_i18n($number, $decimals = 0)
    {
        return number_format((float) $number, (int) $decimals);
    }
}
if (!function_exists('rest_authorization_required_code')) {
    function rest_authorization_required_code()
    {
        return 401;
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value)
    {
        $value = strip_tags((string) $value);
        $value = preg_replace('/[\r\n\t]+/', ' ', $value);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
        return trim(preg_replace('/\s+/', ' ', $value));
    }
}
if (!function_exists('wp_kses_post')) {
    function wp_kses_post($value)
    {
        return strip_tags((string) $value);
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($value)
    {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
    }
}
if (!function_exists('absint')) {
    function absint($value)
    {
        return abs((int) $value);
    }
}
if (!function_exists('wp_set_current_user')) {
    function wp_set_current_user($user_id)
    {
        $GLOBALS['revision_user'] = (int) $user_id;
    }
}

if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller
    {
        protected $namespace;
        protected $rest_base;
        public $schema;
    }
}
if (!class_exists('WP_REST_Server')) {
    class WP_REST_Server
    {
        const READABLE = 'GET';
        const CREATABLE = 'POST';
        const EDITABLE = 'POST, PUT, PATCH';
        const DELETABLE = 'DELETE';
    }
}
if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        private $data;
        private $status;
        private $headers = array();

        public function __construct($data = null, $status = 200)
        {
            $this->data = $data;
            $this->status = (int) $status;
        }

        public function get_data()
        {
            return $this->data;
        }

        public function set_data($data)
        {
            $this->data = $data;
        }

        public function get_status()
        {
            return $this->status;
        }

        public function set_status($status)
        {
            $this->status = (int) $status;
        }

        public function header($key, $value)
        {
            $this->headers[$key] = $value;
        }

        public function get_headers()
        {
            return $this->headers;
        }
    }
}
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private $json = array();
        private $url = array();
        private $query = array();

        public function __construct($method = 'POST', $route = '')
        {
        }

        public function set_json_params(array $params)
        {
            $this->json = $params;
            return $this;
        }

        public function set_url_params(array $params)
        {
            $this->url = $params;
            return $this;
        }

        public function set_query_params(array $params)
        {
            $this->query = $params;
            return $this;
        }

        public function get_json_params()
        {
            return $this->json;
        }

        public function get_param($key)
        {
            if (array_key_exists($key, $this->url)) {
                return $this->url[$key];
            }
            if (array_key_exists($key, $this->query)) {
                return $this->query[$key];
            }
            return null;
        }

        public function get_url_params()
        {
            return $this->url;
        }

        public function get_query_params()
        {
            return $this->query;
        }

        public function get_params()
        {
            return array_merge($this->json, $this->url, $this->query);
        }
    }
}

/* -------------------------------------------------------------------------
 * Deterministic doubles for the reconnectable collaborators.
 * ---------------------------------------------------------------------- */

/**
 * Transaction-control double over the fake connection.
 *
 * Modes:
 * - normal: START snapshots, COMMIT keeps, ROLLBACK restores.
 * - unknown_commit: COMMIT reports failure but keeps the rows (verified commit).
 * - unknown_commit_reverted: COMMIT reports failure and the rows are gone.
 * - commit_needs_rollback: COMMIT leaves the transaction open, so the
 *   controller's commit helper rolls back and reports rolled_back.
 * - rollback_fails_once: the first ROLLBACK reports failure and keeps the
 *   transaction open, so only the request's final cleanup can restore the rows.
 */
final class IARF_Database_Transaction_Control
{
    /** @var bool|null */
    public static $state = false;
    /** @var string */
    public static $mode = 'normal';
    /** @var array<int,string> */
    public static $controls = array();
    /** @var bool */
    public static $rollback_failed_once = false;

    public function __construct($database)
    {
    }

    public function transaction_state()
    {
        return self::$state;
    }

    public function run_control_and_observe($sql)
    {
        self::$controls[] = (string) $sql;
        $sql = strtoupper(trim((string) $sql));
        $wpdb = $GLOBALS['revision_wpdb'];

        if (0 === strpos($sql, 'START TRANSACTION')) {
            if (true === self::$state) {
                return array(false, true);
            }
            $wpdb->snapshot();
            self::$state = true;
            return array(true, true);
        }

        if (0 === strpos($sql, 'COMMIT')) {
            if ('commit_needs_rollback' === self::$mode) {
                return array(false, true);
            }
            if ('unknown_commit' === self::$mode) {
                self::$state = false;
                return array(false, false);
            }
            if ('unknown_commit_reverted' === self::$mode) {
                $wpdb->restore();
                self::$state = false;
                return array(false, false);
            }
            self::$state = false;
            return array(true, false);
        }

        if (0 === strpos($sql, 'ROLLBACK')) {
            if ('rollback_fails_once' === self::$mode && !self::$rollback_failed_once) {
                self::$rollback_failed_once = true;
                return array(false, true);
            }
            $wpdb->restore();
            self::$state = false;
            return array(true, false);
        }

        return array(false, null);
    }
}

/**
 * Stateful wpdb double for the calendar events, relations and series header.
 */
final class Revision_Fake_Wpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public int $category_id = 7;
    /** @var array<int,array<string,mixed>> */
    public array $events = array();
    /** @var array<int,array<int,array<string,mixed>>> */
    public array $relations = array();
    /** @var array<string,array<string,mixed>> */
    public array $series = array();
    /** @var array<string,mixed> */
    private array $snapshot = array();
    /** @var array<int,string> */
    public array $queries = array();
    public int $event_inserts = 0;
    public int $event_updates = 0;
    public int $series_updates = 0;
    /** A silent no-op update: the row reports success but is not changed. */
    public bool $swallow_event_update_once = false;

    public function __construct()
    {
        $this->events = array();
        $this->relations = array();
        $this->series = array();
    }

    public function snapshot(): void
    {
        $this->snapshot = array(
            'events' => $this->events,
            'relations' => $this->relations,
            'series' => $this->series,
        );
    }

    public function restore(): void
    {
        $this->events = $this->snapshot['events'] ?? array();
        $this->relations = $this->snapshot['relations'] ?? array();
        $this->series = $this->snapshot['series'] ?? array();
    }

    public function prepare($query, ...$args)
    {
        if (1 === count($args) && is_array($args[0])) {
            $args = array_values($args[0]);
        }
        $index = 0;
        return preg_replace_callback('/%[idsf]/', function ($matches) use (&$index, $args) {
            $value = $args[$index] ?? '';
            ++$index;
            switch (strtolower($matches[0][1])) {
                case 'i':
                    return '`' . str_replace('`', '``', (string) $value) . '`';
                case 'd':
                    return (string) (int) $value;
                case 'f':
                    return (string) (float) $value;
                default:
                    return "'" . str_replace("'", "''", (string) $value) . "'";
            }
        }, (string) $query);
    }

    public function get_var($query, $x = 0, $y = 0)
    {
        $this->queries[] = (string) $query;
        $this->last_error = '';
        if (false !== strpos($query, 'GET_LOCK') || false !== strpos($query, 'RELEASE_LOCK')) {
            return 1;
        }
        if (false !== strpos($query, 'SHOW TABLES')) {
            return 'wp_iarf_cal_worship_series';
        }
        if (false !== strpos($query, 'wp_iarf_cal_categories')) {
            return (string) $this->category_id;
        }
        return null;
    }

    public function get_row($query, $output = null)
    {
        $this->queries[] = (string) $query;
        $this->last_error = '';
        if (false !== strpos($query, 'wp_iarf_cal_worship_series')) {
            $id = $this->extract_recurrence_id($query);
            if (null === $id || !isset($this->series[$id])) {
                return null;
            }
            $row = $this->series[$id];
            return ARRAY_A === $output ? $row : (object) $row;
        }
        return null;
    }

    public function get_results($query, $output = null)
    {
        $this->queries[] = (string) $query;
        $this->last_error = '';

        if (false !== strpos($query, 'information_schema.TABLES')) {
            $tables = array();
            if (preg_match('/IN \((.*)\)/s', (string) $query, $match)) {
                preg_match_all("/'([^']+)'/", $match[1], $names);
                foreach ($names[1] as $name) {
                    $tables[] = array('TABLE_NAME' => $name, 'ENGINE' => 'InnoDB');
                }
            }
            return $tables;
        }

        if (false !== strpos($query, 'wp_iarf_cal_events') && false !== strpos($query, 'recurrence_id')) {
            $id = $this->extract_recurrence_id($query);
            $rows = array();
            if (null !== $id) {
                foreach ($this->events as $row) {
                    if ((string) $row['recurrence_id'] === $id) {
                        $rows[] = $row;
                    }
                }
            }
            usort($rows, static function (array $left, array $right) {
                $by_start = strcmp((string) $left['start_date'], (string) $right['start_date']);
                return 0 !== $by_start ? $by_start : ((int) $left['id'] <=> (int) $right['id']);
            });
            $rows = array_slice($rows, 0, 101);
            return $this->output_rows($rows, $output);
        }

        if (false !== strpos($query, 'wp_iarf_cal_worship_relations')) {
            $ids = array();
            if (preg_match('/event_id IN \(([^)]*)\)/i', (string) $query, $match)) {
                foreach (explode(',', $match[1]) as $raw_id) {
                    $ids[] = (int) trim($raw_id);
                }
            }
            $rows = array();
            foreach ($ids as $event_id) {
                foreach ($this->relations[$event_id] ?? array() as $row) {
                    $rows[] = $row;
                }
            }
            return $this->output_rows($rows, $output);
        }

        return array();
    }

    public function insert($table, $data, $format = null)
    {
        $this->queries[] = 'INSERT ' . $table;
        $this->last_error = '';
        if (false !== strpos((string) $table, 'wp_iarf_cal_events')) {
            ++$this->event_inserts;
            $next = 0;
            foreach (array_keys($this->events) as $id) {
                $next = max($next, (int) $id);
            }
            $id = $next + 1;
            $row = array_merge(revision_default_event_row(), $data);
            $row['id'] = $id;
            $this->events[$id] = $row;
            $this->insert_id = $id;
            return 1;
        }
        if (false !== strpos((string) $table, 'wp_iarf_cal_worship_series')) {
            $id = (string) ($data['recurrence_id'] ?? '');
            if (isset($this->series[$id])) {
                $this->last_error = "Duplicate entry '{$id}' for key 'PRIMARY'";
                return false;
            }
            $this->series[$id] = $data;
            $this->insert_id = 1;
            return 1;
        }
        return false;
    }

    public function update($table, $data, $where, $format = null, $where_format = null)
    {
        $this->queries[] = 'UPDATE ' . $table;
        $this->last_error = '';
        if (false !== strpos((string) $table, 'wp_iarf_cal_events')) {
            ++$this->event_updates;
            $id = (int) ($where['id'] ?? 0);
            if (!isset($this->events[$id])) {
                return 0;
            }
            if ($this->swallow_event_update_once) {
                $this->swallow_event_update_once = false;
                return 1;
            }
            foreach ($data as $key => $value) {
                $this->events[$id][$key] = $value;
            }
            return 1;
        }
        if (false !== strpos((string) $table, 'wp_iarf_cal_worship_series')) {
            ++$this->series_updates;
            $id = (string) ($where['recurrence_id'] ?? '');
            if (!isset($this->series[$id])) {
                return 0;
            }
            if ((int) $this->series[$id]['revision'] !== (int) ($where['revision'] ?? 0)) {
                return 0;
            }
            foreach ($data as $key => $value) {
                $this->series[$id][$key] = $value;
            }
            return 1;
        }
        return false;
    }

    public function set_relations(int $event_id, array $links): void
    {
        $rows = array();
        foreach ($links as $link) {
            $languages = isset($link['languages']) && is_array($link['languages'])
                ? implode(',', array_values(array_unique(array_map('strval', $link['languages']))))
                : null;
            $rows[] = array(
                'event_id' => $event_id,
                'entity_id' => (int) $link['entity_id'],
                'offering_id' => (string) $link['offering_id'],
                'language_codes' => '' === $languages ? null : $languages,
            );
        }
        $this->relations[$event_id] = $rows;
    }

    private function output_rows(array $rows, $output)
    {
        if (ARRAY_A === $output) {
            return $rows;
        }
        return array_map(static function (array $row) {
            return (object) $row;
        }, $rows);
    }

    private function extract_recurrence_id(string $query): ?string
    {
        if (preg_match("/recurrence_id = '([^']*)'/", $query, $matches)) {
            return $matches[1];
        }
        return null;
    }
}

/**
 * Event service double: inserts, updates, slugs and deferred effect counters.
 */
final class IARF_Cal_Database
{
    public static int $flushes = 0;
    public static int $discards = 0;

    // The same moderation rule as the calendar's database class: the capability is edit_others_posts by default.
    public static function current_user_can_moderate_events(): bool
    {
        return (bool) current_user_can('edit_others_posts');
    }
    public static bool $deferred = false;
    public static int $update_calls = 0;
    public static int $insert_calls = 0;
    public static int $fail_update_call = 0;
    public static int $fail_insert_call = 0;
    /** @var array<int,array{event_id:int,operation:string}> */
    public static array $update_operations = array();

    public static function begin_deferred_event_effects()
    {
        self::$deferred = true;
    }

    public static function discard_deferred_event_effects()
    {
        self::$deferred = false;
        ++self::$discards;
    }

    public static function flush_deferred_event_effects()
    {
        self::$deferred = false;
        ++self::$flushes;
        return array();
    }

    public static function insert_event($data)
    {
        ++self::$insert_calls;
        if (self::$fail_insert_call > 0 && self::$insert_calls === self::$fail_insert_call) {
            return false;
        }
        $wpdb = $GLOBALS['revision_wpdb'];
        $inserted = $wpdb->insert('wp_iarf_cal_events', $data, null);
        return false === $inserted ? false : (int) $wpdb->insert_id;
    }

    public static function update_event($event_id, $data, $operation = 'updated')
    {
        ++self::$update_calls;
        self::$update_operations[] = array('event_id' => (int) $event_id, 'operation' => (string) $operation);
        if (self::$fail_update_call > 0 && self::$update_calls === self::$fail_update_call) {
            return false;
        }
        return $GLOBALS['revision_wpdb']->update('wp_iarf_cal_events', $data, array('id' => (int) $event_id));
    }

    public static function generate_slug($title, $event_id = 0)
    {
        $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', (string) $title), '-'));
        return '' === $slug ? 'event-' . (int) $event_id : $slug . '-' . (int) $event_id;
    }

    public static function get_organiser_types()
    {
        return array((object) array('slug' => 'iarf', 'name' => 'IARF'));
    }

    /**
     * Same normalisation contract as the calendar database helper.
     *
     * @param mixed $value Stored or supplied organiser names.
     * @return array<int,string>
     */
    public static function normalize_organiser_names($value)
    {
        if (!is_array($value)) {
            $value = explode(',', (string) $value);
        }
        $names = array();
        foreach ($value as $item) {
            $name = trim(sanitize_text_field((string) $item));
            if ('' !== $name && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    public static function organisers_to_storage($organisers)
    {
        return implode(',', self::normalize_organiser_names($organisers));
    }

    public static function organisers_to_display($organisers)
    {
        return implode(', ', self::normalize_organiser_names($organisers));
    }

    public static function reset(): void
    {
        self::$flushes = 0;
        self::$discards = 0;
        self::$deferred = false;
        self::$update_calls = 0;
        self::$insert_calls = 0;
        self::$fail_update_call = 0;
        self::$fail_insert_call = 0;
        self::$update_operations = array();
    }
}

/** Category, link validation and series lock double. */
final class IARF_Cal_Worship_Query
{
    public static int $category = 7;
    /** @var array<int,string> */
    public static array $lock_calls = array();

    public static function category_id()
    {
        return self::$category;
    }

    public static function category_exists($category_id)
    {
        return (int) $category_id === self::$category;
    }

    public static function acquire_series_lock($recurrence_id)
    {
        self::$lock_calls[] = 'acquire:' . (string) $recurrence_id;
        return true;
    }

    public static function release_series_lock($recurrence_id)
    {
        self::$lock_calls[] = 'release:' . (string) $recurrence_id;
    }

    public static function normalize_write_links($raw)
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return new WP_Error('iarf_cal_worship_links_invalid', 'links must be a list', array('status' => 400));
        }
        if (count($raw) > 20) {
            return new WP_Error('iarf_cal_worship_links_too_many', 'too many links', array('status' => 400));
        }
        $links = array();
        $seen = array();
        foreach ($raw as $index => $link) {
            if (!is_array($link)) {
                return new WP_Error('iarf_cal_worship_link_invalid', 'link must be an object', array('status' => 400, 'link_index' => $index));
            }
            $entity = (int) ($link['entity_id'] ?? 0);
            $offering = (string) ($link['offering_id'] ?? '');
            if ($entity < 1 || '' === $offering) {
                return new WP_Error('iarf_cal_worship_link_invalid', 'link identity invalid', array('status' => 400, 'link_index' => $index));
            }
            $key = $entity . ':' . $offering;
            if (isset($seen[$key])) {
                return new WP_Error('iarf_cal_worship_link_duplicate', 'duplicate link', array('status' => 400, 'link_index' => $index));
            }
            $seen[$key] = true;
            // Mirror the production wire/normalised distinction: absence
            // becomes null, but an explicitly supplied null is invalid.
            $entry = array('entity_id' => $entity, 'offering_id' => $offering, 'languages' => null);
            if (array_key_exists('languages', $link)) {
                if (!is_array($link['languages']) || !array_is_list($link['languages'])) {
                    return new WP_Error('iarf_cal_worship_link_invalid_languages', 'Occurrence languages must be a list.', array('status' => 400, 'link_index' => $index));
                }
                $entry['languages'] = array_values(array_map('strval', $link['languages']));
            }
            $links[] = $entry;
        }
        return $links;
    }

    public static function validate_write_links($raw, $event_category_id, $target = array())
    {
        $links = self::normalize_write_links($raw);
        if (is_wp_error($links)) {
            return $links;
        }
        if (array() === $links) {
            return array();
        }
        if ((int) $event_category_id !== self::$category) {
            return new WP_Error('iarf_cal_worship_category_mismatch', 'worship category required', array('status' => 409));
        }
        $index = array();
        foreach (IARF_Cal_Worship_Catalogue::fetch() as $item) {
            $index[(int) $item['entity_id'] . ':' . (string) $item['offering_id']] = true;
        }
        foreach ($links as $position => $link) {
            if (!isset($index[$link['entity_id'] . ':' . $link['offering_id']])) {
                return new WP_Error(
                    'iarf_cal_worship_unknown_offering',
                    'unknown offering',
                    array('status' => 400, 'link_index' => $position, 'entity_id' => $link['entity_id'], 'offering_id' => $link['offering_id'])
                );
            }
        }
        return $links;
    }

    public static function apply_write_links($event_id, $links)
    {
        $GLOBALS['revision_wpdb']->set_relations((int) $event_id, (array) $links);
        return true;
    }

    public static function reset(): void
    {
        self::$lock_calls = array();
    }
}

/** Relation store double: read-through plus deferred scope counters. */
final class IARF_Cal_Worship_Relation
{
    public static int $scopes = 0;
    public static int $flushes = 0;
    public static int $discards = 0;

    public static function table()
    {
        return 'wp_iarf_cal_worship_relations';
    }

    public static function is_available()
    {
        return true;
    }

    public static function begin_deferred_relation_effects()
    {
        if (self::$scopes > 0) {
            return new WP_Error('iarf_cal_worship_deferred_scope_nested', 'nested scope', array('status' => 503));
        }
        ++self::$scopes;
        return true;
    }

    public static function discard_deferred_relation_effects()
    {
        self::$scopes = 0;
        ++self::$discards;
    }

    public static function flush_deferred_relation_effects()
    {
        self::$scopes = 0;
        ++self::$flushes;
        return array();
    }

    public static function for_event($event_id)
    {
        return $GLOBALS['revision_wpdb']->relations[(int) $event_id] ?? array();
    }

    public static function reset(): void
    {
        self::$scopes = 0;
        self::$flushes = 0;
        self::$discards = 0;
    }
}

/** Published catalogue double. */
final class IARF_Cal_Worship_Catalogue
{
    /** @var array<int,array<string,mixed>> */
    public static array $items = array();

    public static function fetch()
    {
        return self::$items;
    }

    /** No worship source or filter answer: the controller keeps its local checks. */
    public static function source()
    {
        return null;
    }
}

/**
 * Overlap-check double with the real contract's shape and semantics.
 *
 * It reads a controlled list of protected published events, so a move or an
 * addition can be shown to see a sibling or a third-party interval exactly as
 * the real bounded read would.
 */
final class IARF_Cal_Worship_Series_Preview
{
    /** @var array<int,array<string,mixed>> */
    public static array $others = array();
    /** @var array<int,array<string,mixed>> */
    public static array $calls = array();
    public static bool $unavailable = false;

    public static function check_overlaps($occurrences, $links, $event_category_id, $excluded_event_id = 0)
    {
        self::$calls[] = array(
            'occurrences' => count((array) $occurrences),
            'links' => array_map(static function ($link) {
                return $link['entity_id'] . ':' . $link['offering_id'];
            }, (array) $links),
            'excluded' => (int) $excluded_event_id,
        );
        if (self::$unavailable) {
            return new WP_Error(
                'iarf_cal_worship_series_preview_check_unavailable',
                'unavailable',
                array('status' => 503)
            );
        }

        $items = array();
        foreach (self::$others as $other) {
            if ((int) $other['event_id'] === (int) $excluded_event_id) {
                continue;
            }
            if (empty($other['published'])) {
                continue;
            }
            foreach ((array) $occurrences as $occurrence) {
                if (!self::collides((string) $other['start'], (string) $other['end'], (string) $occurrence['start_utc'], (string) $occurrence['end_utc'])) {
                    continue;
                }
                $shared = array();
                foreach ((array) $links as $link) {
                    foreach ((array) $other['links'] as $other_link) {
                        if ((int) $other_link['entity_id'] === (int) $link['entity_id'] && (string) $other_link['offering_id'] === (string) $link['offering_id']) {
                            $shared[] = (int) $link['entity_id'] . ':' . (string) $link['offering_id'];
                        }
                    }
                }
                if (array() === $shared) {
                    continue;
                }
                $items[] = array(
                    'event_id' => (int) $other['event_id'],
                    'links' => array_values(array_unique($shared)),
                    'event_start_utc' => (string) $other['start'],
                    'event_end_utc' => (string) $other['end'],
                    'preview_start_utc' => (string) $occurrence['start_utc'],
                    'preview_end_utc' => (string) $occurrence['end_utc'],
                    'match' => $other['start'] === $occurrence['start_utc'] && $other['end'] === $occurrence['end_utc'] ? 'exact' : 'overlap',
                    'series_id' => null,
                    'slot_cancelled' => false,
                    'state' => 'active',
                    'blocking' => true,
                );
                break;
            }
        }

        return array(
            'items' => $items,
            'can_create' => array() === $items,
            'check' => array(
                'status' => 'complete',
                'truncated' => false,
                'reconciliation_unknown' => false,
                'scanned_events' => count(self::$others),
            ),
        );
    }

    private static function collides($event_start, $event_end, $occurrence_start, $occurrence_end)
    {
        if ($event_start === $occurrence_start) {
            return true;
        }
        return strcmp($event_start, $occurrence_end) < 0 && strcmp($occurrence_start, $event_end) < 0;
    }

    public static function reset(): void
    {
        self::$others = array();
        self::$calls = array();
        self::$unavailable = false;
    }
}

/* -------------------------------------------------------------------------
 * Load the real storage, planner and controller-with-trait.
 * ---------------------------------------------------------------------- */

require_once $calendar . '/class-iarf-cal-worship-recurrence.php';
require_once $calendar . '/class-iarf-cal-worship-series.php';
require_once $calendar . '/class-iarf-cal-worship-series-reconciliation.php';
require_once $calendar . '/class-iarf-cal-event-language.php';

if (!function_exists('iarf_network_enabled_registry_languages')) {
    /**
     * The languages this harness pretends are enabled on the site.
     *
     * @return array<int,string>
     */
    function iarf_network_enabled_registry_languages()
    {
        return array('en', 'nl', 'de');
    }
}

require_once $calendar . '/rest-api/trait-iarf-cal-worship-series-revision.php';

// Skip the controller's optional runtime dependency: these are referenced only
// by the managed-create path, which this harness never calls.
if (!class_exists('IARF_Request_Idempotency_Store')) {
    class IARF_Request_Idempotency_Store
    {
    }
}
if (!class_exists('IARF_Request_Idempotency_Claim')) {
    class IARF_Request_Idempotency_Claim
    {
    }
}

$controller_source = (string) file_get_contents($calendar . '/rest-api/class-iarf-cal-rest-events-controller.php');
$controller_source = preg_replace('/^require_once .*$/m', '', $controller_source);
$controller_copy = $abspath . '/class-iarf-cal-rest-events-controller-harness.php';
file_put_contents($controller_copy, $controller_source);
require_once $controller_copy;

/* -------------------------------------------------------------------------
 * Fixtures and helpers.
 * ---------------------------------------------------------------------- */

$GLOBALS['revision_options'] = array('iarf_cal_worship_series_schema_version' => '1');
$GLOBALS['revision_user'] = 0;
$GLOBALS['revision_caps'] = array();
$GLOBALS['revision_wpdb'] = new Revision_Fake_Wpdb();
$GLOBALS['wpdb'] = $GLOBALS['revision_wpdb'];
$GLOBALS['revision_controller'] = new IARF_Cal_REST_Events_Controller();

function revision_default_event_row(): array
{
    return array(
        'id' => 0,
        'title' => 'Sunday Worship',
        'description' => 'Weekly public worship',
        'start_date' => '',
        'end_date' => '',
        'event_timezone' => 'Europe/Amsterdam',
        'status' => 'approved',
        'recurrence_id' => '',
        'event_type' => 'single',
        'parent_id' => 0,
        'category_id' => 7,
        'all_day' => 0,
        'working_group_id' => 0,
        'allowed_users' => null,
        'source_type' => null,
        'source_id' => 0,
        'source_sub_id' => 0,
        'source_revision' => null,
        'requires_registration' => 0,
        'registration_link' => null,
        'registration_deadline' => null,
        'online_link' => null,
        'override_link' => null,
        'use_override_link' => 0,
        'organiser_type' => 'iarf',
        'organiser_detail' => 'IARF',
        'organisers' => '',
        'location_type' => 'online',
        'location_detail' => '',
        'contact_person' => null,
        'read_more_link' => null,
        'course_link' => null,
        'image_url' => null,
        'video_url' => null,
        'recurrence_type' => 'structured',
        'recurrence_end_type' => 'after_occurrences',
        'recurrence_end_date' => null,
        'recurrence_occurrences' => 4,
        'slug' => '',
        'created_by' => 1,
        'content_language' => null,
        'created_at' => '2027-01-01 00:00:00',
        'updated_at' => '2027-01-01 00:00:00',
    );
}

function revision_token(): string
{
    static $counter = 0;
    ++$counter;
    return str_pad(dechex($counter), 32, 'f');
}

/**
 * Create one managed series with checked native rows and relations.
 *
 * @param array<string,mixed> $options anchor, count, start_local, end_local.
 * @return array<string,mixed>
 */
function revision_fixture(array $options = array()): array
{
    $wpdb = new Revision_Fake_Wpdb();
    $GLOBALS['revision_wpdb'] = $wpdb;
    $GLOBALS['wpdb'] = $wpdb;

    IARF_Cal_Database::reset();
    IARF_Cal_Worship_Query::reset();
    IARF_Cal_Worship_Relation::reset();
    IARF_Cal_Worship_Series_Preview::reset();
    IARF_Cal_Worship_Catalogue::$items = array(
        array('entity_id' => 3, 'offering_id' => 'sunday-service'),
        array('entity_id' => 3, 'offering_id' => 'evening-prayer'),
    );
    IARF_Cal_Worship_Query::$category = 7;
    $GLOBALS['revision_options']['iarf_cal_worship_category_id'] = 7;
    $GLOBALS['revision_options']['iarf_cal_worship_series_schema_version'] = '1';

    $anchor = (string) ($options['anchor'] ?? '2027-01-03');
    $count = (int) ($options['count'] ?? 4);
    $start_clock = (string) ($options['start_clock'] ?? '10:00:00');
    $end_clock = (string) ($options['end_clock'] ?? '11:00:00');
    $end_day_offset = (int) ($options['end_day_offset'] ?? 0);
    $zone = new DateTimeZone('Europe/Amsterdam');
    $utc = new DateTimeZone('UTC');

    $schedule = array(
        'rule' => array('freq' => 'WEEKLY', 'count' => $count),
        'first_start_local' => $anchor . ' ' . $start_clock,
        'first_end_local' => (new DateTimeImmutable($anchor, $utc))->modify('+' . $end_day_offset . ' days')->format('Y-m-d') . ' ' . $end_clock,
        'zone' => 'Europe/Amsterdam',
    );

    $recurrence_id = 'rec-' . revision_token();
    $slots = array();
    $day = new DateTimeImmutable($anchor, $utc);
    for ($index = 0; $index < $count; ++$index) {
        $date = $day->modify('+' . (7 * $index) . ' days')->format('Y-m-d');
        $local_start = $date . ' ' . $start_clock;
        $local_end = $date . ' ' . $end_clock;
        if ($end_day_offset > 0) {
            $local_end = $day->modify('+' . (7 * $index + $end_day_offset) . ' days')->format('Y-m-d') . ' ' . $end_clock;
        }
        $start_utc = (new DateTimeImmutable($local_start, $zone))->setTimezone($utc)->format('Y-m-d H:i:s');
        $end_utc = (new DateTimeImmutable($local_end, $zone))->setTimezone($utc)->format('Y-m-d H:i:s');

        $event_id = 101 + $index;
        $wpdb->events[$event_id] = array_merge(
            revision_default_event_row(),
            array(
                'id' => $event_id,
                'start_date' => $start_utc,
                'end_date' => $end_utc,
                'recurrence_id' => $recurrence_id,
                'recurrence_occurrences' => $count,
                'slug' => 'sunday-worship-' . $event_id,
            )
        );
        $wpdb->set_relations($event_id, array(array('entity_id' => 3, 'offering_id' => 'sunday-service')));
        $slots[] = array('local_date' => $date, 'event_id' => $event_id, 'cancelled' => false);
    }

    IARF_Database_Transaction_Control::$state = true;
    $inserted = IARF_Cal_Worship_Series_Storage::insert($recurrence_id, $schedule, $slots);
    IARF_Database_Transaction_Control::$state = false;
    if (is_wp_error($inserted)) {
        fwrite(STDERR, 'fixture header insert failed: ' . $inserted->get_error_code() . "\n");
        exit(1);
    }

    revision_sync_protected_intervals();

    return array(
        'recurrence_id' => $recurrence_id,
        'anchor' => $anchor,
        'count' => $count,
        'wpdb' => $wpdb,
        'event_ids' => array_keys($wpdb->events),
        'slots' => $slots,
    );
}

/**
 * Publish every fixture row as a protected interval for the overlap double.
 *
 * @return void
 */
function revision_sync_protected_intervals(): void
{
    $wpdb = $GLOBALS['revision_wpdb'];
    $others = array();
    foreach ($wpdb->events as $event_id => $row) {
        $links = array();
        foreach ($wpdb->relations[(int) $event_id] ?? array() as $link) {
            $links[] = array('entity_id' => (int) $link['entity_id'], 'offering_id' => (string) $link['offering_id']);
        }
        $others[] = array(
            'event_id' => (int) $event_id,
            'start' => (string) $row['start_date'],
            'end' => (string) $row['end_date'],
            'links' => $links,
            'published' => 'approved' === (string) $row['status'],
        );
    }
    IARF_Cal_Worship_Series_Preview::$others = $others;
}

function revision_request(array $body, string $recurrence_id): WP_REST_Request
{
    $request = new WP_REST_Request('POST', '/iarf-cal/v1/worship-series/' . $recurrence_id . '/revise');
    $request->set_url_params(array('recurrence_id' => $recurrence_id));
    $request->set_json_params($body);
    return $request;
}

function revision_preview(array $body, string $recurrence_id)
{
    return $GLOBALS['revision_controller']->preview_managed_series_revision(revision_request($body, $recurrence_id));
}

function revision_apply(array $body, string $recurrence_id)
{
    return $GLOBALS['revision_controller']->apply_managed_series_revision(revision_request($body, $recurrence_id));
}

function revision_body(array $options = array()): array
{
    return array(
        'expected_revision' => (int) ($options['expected_revision'] ?? 1),
        'effective_from' => (string) ($options['effective_from'] ?? '2026-12-01'),
        'replacement' => array(
            'rule' => array('freq' => 'WEEKLY', 'count' => (int) ($options['count'] ?? 4)),
            'first_start_local' => (string) ($options['first_start_local'] ?? '2027-01-03 10:00:00'),
            'first_end_local' => (string) ($options['first_end_local'] ?? '2027-01-03 11:00:00'),
        ),
    );
}

function revision_template(string $offering = 'sunday-service'): array
{
    return array(
        'title' => 'Sunday Worship (new date)',
        'description' => 'A reviewed additional public service.',
        'organiser_type' => 'iarf',
        'content_language' => 'en',
        'worship_links' => array(array('entity_id' => 3, 'offering_id' => $offering)),
    );
}

function revision_assert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Worship series revision operations failed: {$message}\n");
        exit(1);
    }
}

function revision_error($value): WP_Error
{
    if (!is_wp_error($value)) {
        revision_assert(false, 'expected a WP_Error, got ' . (is_object($value) ? get_class($value) : gettype($value)));
    }
    return $value;
}

function revision_status($value): int
{
    if ($value instanceof WP_REST_Response) {
        return (int) $value->get_status();
    }
    $error = revision_error($value);
    $data = (array) $error->get_error_data();
    return (int) ($data['status'] ?? 0);
}

function revision_data($value): array
{
    revision_assert($value instanceof WP_REST_Response, 'expected a REST response');
    $data = $value->get_data();
    revision_assert(is_array($data), 'expected response data');
    return $data;
}

function revision_action(array $data, string $local_date): ?array
{
    foreach ((array) $data['actions'] as $action) {
        if ((string) $action['local_date'] === $local_date) {
            return $action;
        }
    }
    return null;
}

function revision_row(int $event_id): array
{
    return $GLOBALS['revision_wpdb']->events[$event_id] ?? array();
}

function revision_header(string $recurrence_id): array
{
    $header = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
    revision_assert(is_array($header), 'header should be readable');
    return $header;
}

function revision_reset_request_state(): void
{
    IARF_Database_Transaction_Control::$mode = 'normal';
    IARF_Database_Transaction_Control::$state = false;
    IARF_Database_Transaction_Control::$controls = array();
    IARF_Database_Transaction_Control::$rollback_failed_once = false;
}

$GLOBALS['revision_assertions'] = 0;
function revision_ok(string $name, callable $test): void
{
    revision_reset_request_state();
    $GLOBALS['revision_user'] = 11;
    $GLOBALS['revision_caps'] = array('edit_posts' => true, 'edit_others_posts' => true);
    $test();
    ++$GLOBALS['revision_assertions'];
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed finite CLI scenario names, never HTML or user content.
    echo "ok - {$name}\n";
}

/* -------------------------------------------------------------------------
 * Scenarios.
 * ---------------------------------------------------------------------- */

revision_ok('registered route arguments are closed and split by operation', static function () {
    $controller = $GLOBALS['revision_controller'];
    $preview = $controller->worship_series_revision_preview_args();
    $apply = $controller->worship_series_revision_apply_args();

    foreach (array('recurrence_id', 'expected_revision', 'effective_from', 'replacement', 'new_slot_template') as $key) {
        revision_assert(isset($preview[$key]), 'preview arg ' . $key);
        revision_assert(isset($apply[$key]), 'apply arg ' . $key);
    }
    revision_assert(!isset($preview['preview_fingerprint']), 'preview forbids the fingerprint argument');
    revision_assert(true === ($apply['preview_fingerprint']['required'] ?? false), 'apply requires the fingerprint');
    revision_assert('^rec-[a-z0-9]{1,32}$' === ($preview['recurrence_id']['pattern'] ?? ''), 'route identity pattern');
    revision_assert(true === ($preview['expected_revision']['required'] ?? false), 'revision is required');
    revision_assert(1 === ($preview['expected_revision']['minimum'] ?? 0), 'revision minimum');

    $replacement = $preview['replacement'];
    revision_assert(false === $replacement['additionalProperties'], 'replacement is a closed object');
    revision_assert(array('rule', 'first_start_local', 'first_end_local') === array_keys($replacement['properties']), 'replacement has exactly three fields');
    revision_assert(!isset($replacement['properties']['zone']), 'replacement never accepts a zone');

    $rule = $replacement['properties']['rule'];
    revision_assert(false === $rule['additionalProperties'], 'rule is closed');
    revision_assert(array('freq') === $rule['required'], 'rule requires freq');

    $template = $preview['new_slot_template'];
    revision_assert(false === $template['additionalProperties'], 'template is a closed object');
    revision_assert(false === ($template['required'] ?? true), 'template is never an argument-level requirement');
    revision_assert(array('title', 'description', 'organiser_type', 'organiser_detail', 'content_language', 'worship_links') === array_keys($template['properties']), 'template has exactly six fields');
    revision_assert('string' === $template['properties']['content_language']['type'], 'template requires an explicit language tag');
    revision_assert(false === strpos((string) $template['properties']['content_language']['pattern'], '|'), 'language pattern is a single BCP 47 shape');
    revision_assert(false === $template['properties']['worship_links']['items']['additionalProperties'], 'link items are closed');
    revision_assert(array('entity_id', 'offering_id') === $template['properties']['worship_links']['items']['required'], 'link items require identity');

    revision_assert(is_string(json_encode($preview)) && is_string(json_encode($apply)), 'schemas are plain data');
});

revision_ok('preview is read-only and reports the planned time changes', static function () {
    $fixture = revision_fixture();
    $before_events = $GLOBALS['revision_wpdb']->events;
    $before_series = $GLOBALS['revision_wpdb']->series;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_preview($body, $fixture['recurrence_id']);
    $data = revision_data($preview);

    revision_assert(true === $data['can_apply'], 'can_apply must be true');
    revision_assert(null === $data['blocker'], 'no blocker expected');
    revision_assert(4 === (int) $data['counts']['update_time'], 'all four dates move');
    revision_assert(1 === (int) $data['revision'], 'current revision reported');
    revision_assert('sha256:' === substr((string) $data['preview_fingerprint'], 0, 7), 'preview fingerprint shape');
    revision_assert((string) $data['fingerprint'] === (string) $data['preview_fingerprint'] ? false : true, 'fingerprints are distinct concepts');
    revision_assert('update_time' === (string) revision_action($data, '2027-01-03')['action'], 'first date is update_time');
    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'preview must not change events');
    revision_assert($before_series === $GLOBALS['revision_wpdb']->series, 'preview must not change the header');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'no event update');
    revision_assert(0 === $GLOBALS['revision_wpdb']->series_updates, 'no header update');
    revision_assert(0 === IARF_Cal_Database::$flushes && 0 === IARF_Cal_Worship_Relation::$flushes, 'no effects');
});

revision_ok('a stale revision is refused before reading native rows', static function () {
    $fixture = revision_fixture();
    $body = revision_body(array('expected_revision' => 5));
    $preview = revision_preview($body, $fixture['recurrence_id']);

    revision_assert(409 === revision_status($preview), '409 expected');
    revision_assert('iarf_cal_worship_series_revision_conflict' === revision_error($preview)->get_error_code(), 'stable conflict code');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'no write');
});

revision_ok('a stale preview fingerprint is refused with no write and no replacement fingerprint', static function () {
    $fixture = revision_fixture();
    $preview = revision_data(revision_preview(revision_body(), $fixture['recurrence_id']));

    // A native correction between preview and apply must invalidate the review.
    $GLOBALS['revision_wpdb']->events[101]['start_date'] = '2027-01-03 08:30:00';
    $body = revision_body();
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    $apply = revision_apply($body, $fixture['recurrence_id']);
    revision_assert(409 === revision_status($apply), '409 expected');
    revision_assert('iarf_cal_worship_series_revision_preview_stale' === revision_error($apply)->get_error_code(), 'stale preview code');

    $data = (array) revision_error($apply)->get_error_data();
    revision_assert(true === $data['retryable'], 'stale preview says to preview again');
    revision_assert(!array_key_exists('preview_fingerprint', $data), 'a stale 409 never hands back a fresh fingerprint');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'no event write');
    revision_assert(0 === $GLOBALS['revision_wpdb']->series_updates, 'no header write');
});

revision_ok('the series identity is read from the route only and query parameters are refused', static function () {
    $fixture = revision_fixture();
    $route = '/iarf-cal/v1/worship-series/' . $fixture['recurrence_id'] . '/revision-preview';

    // A body field may not stand in for the route segment.
    $body_identity = new WP_REST_Request('POST', $route);
    $body_identity->set_json_params(revision_body() + array('recurrence_id' => $fixture['recurrence_id']));
    $preview = $GLOBALS['revision_controller']->preview_managed_series_revision($body_identity);
    revision_assert(400 === revision_status($preview), 'body identity is refused');
    revision_assert('iarf_cal_worship_series_revision_identity_invalid' === revision_error($preview)->get_error_code(), 'route identity required');

    // Neither may a query parameter.
    $query_identity = new WP_REST_Request('POST', $route);
    $query_identity->set_query_params(array('recurrence_id' => $fixture['recurrence_id']));
    $query_identity->set_json_params(revision_body());
    $preview = $GLOBALS['revision_controller']->preview_managed_series_revision($query_identity);
    revision_assert(400 === revision_status($preview), 'query identity is refused');
    revision_assert('iarf_cal_worship_series_revision_identity_invalid' === revision_error($preview)->get_error_code(), 'identity stays authoritative in the URL');

    // With the correct route, any query parameter is refused outright.
    $request = revision_request(revision_body(), $fixture['recurrence_id']);
    $request->set_query_params(array('context' => 'edit'));
    $preview = $GLOBALS['revision_controller']->preview_managed_series_revision($request);
    revision_assert(400 === revision_status($preview), 'query parameters are refused');
    revision_assert('iarf_cal_worship_series_revision_query_not_accepted' === revision_error($preview)->get_error_code(), 'query contract code');
    $data = (array) revision_error($preview)->get_error_data();
    revision_assert(array('context') === $data['fields'], 'reported query field');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'nothing written');
});

// The pre-dispatch step that the app runs for every REST request, taken from its source as the other tests do.
$localisation_source = (string) file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localisation.php');
if (1 !== preg_match('/^function iarf_network_drop_rest_locale_flag_v1\(.*?^}$/ms', $localisation_source, $drop_match)) {
    throw new RuntimeException('The pre-dispatch flag step is missing.');
}
eval($drop_match[0]); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- The localisation file cannot load without WordPress; only this step is taken.

revision_ok('plain permalinks send the route as rest_route, which the pre-dispatch step takes out before the revision reads its query', static function () {
    $fixture = revision_fixture();
    $route = '/iarf-cal/v1/worship-series/' . $fixture['recurrence_id'] . '/revise';

    $bare = revision_request(revision_body(), $fixture['recurrence_id']);
    $bare->set_query_params(array('rest_route' => $route));
    $refused = $GLOBALS['revision_controller']->preview_managed_series_revision($bare);
    revision_assert('iarf_cal_worship_series_revision_query_not_accepted' === revision_error($refused)->get_error_code(), 'the revision still refuses a query parameter it is given');

    $request = revision_request(revision_body(), $fixture['recurrence_id']);
    $request->set_query_params(array('rest_route' => $route));
    iarf_network_drop_rest_locale_flag_v1(null, null, $request);
    $preview = revision_data($GLOBALS['revision_controller']->preview_managed_series_revision($request));
    revision_assert(isset($preview['preview_fingerprint']), 'a plain-permalink request previews a reviewable revision');
});

revision_ok('permissions require a logged-in editor on both operations', static function () {
    $fixture = revision_fixture();
    $request = revision_request(array(), $fixture['recurrence_id']);

    $GLOBALS['revision_user'] = 11;
    $GLOBALS['revision_caps'] = array('edit_posts' => true, 'edit_others_posts' => true);
    revision_assert(true === $GLOBALS['revision_controller']->managed_series_revision_permissions_check($request), 'an editor is allowed');

    $GLOBALS['revision_user'] = 0;
    revision_assert(401 === revision_status($GLOBALS['revision_controller']->managed_series_revision_permissions_check($request)), 'anonymous is 401');
    revision_assert(401 === revision_status(revision_preview(revision_body(), $fixture['recurrence_id'])), 'preview anonymous is 401');

    // A contributor may author posts but does not moderate events, so cannot revise a series others made.
    $GLOBALS['revision_user'] = 13;
    $GLOBALS['revision_caps'] = array('edit_posts' => true);
    revision_assert(403 === revision_status($GLOBALS['revision_controller']->managed_series_revision_permissions_check($request)), 'a contributor is 403');
    revision_assert(403 === revision_status(revision_apply(revision_body(), $fixture['recurrence_id'])), 'a contributor cannot apply a revision');

    $GLOBALS['revision_user'] = 12;
    $GLOBALS['revision_caps'] = array();
    revision_assert(403 === revision_status($GLOBALS['revision_controller']->managed_series_revision_permissions_check($request)), 'no capability is 403');
    revision_assert(403 === revision_status(revision_apply(revision_body(), $fixture['recurrence_id'])), 'apply without capability is 403');
});

revision_ok('apply moves exact times, keeps IDs and links, and bumps the header once', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];
    $before = $GLOBALS['revision_wpdb']->events;
    $before_relations = $GLOBALS['revision_wpdb']->relations;
    $before_header = revision_header($recurrence_id);

    $preview = revision_data(revision_preview(
        revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00')),
        $recurrence_id
    ));
    $calls_after_preview = count(IARF_Cal_Worship_Series_Preview::$calls);
    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    $apply = revision_apply($body, $recurrence_id);
    $data = revision_data($apply);
    revision_assert(200 === (int) $apply->get_status(), '200 expected');
    revision_assert(true === $data['applied'], 'applied flag');
    revision_assert(2 === (int) $data['revision'], 'revision bumped');
    revision_assert(array(101, 102, 103, 104) === array_map('intval', $data['event_ids']), 'exact IDs retained');
    revision_assert(array() === $data['added_event_ids'], 'no additions');

    $zone = new DateTimeZone('Europe/Amsterdam');
    foreach (array(101, 102, 103, 104) as $event_id) {
        $row = revision_row($event_id);
        $start = (new DateTimeImmutable($row['start_date'], new DateTimeZone('UTC')))->setTimezone($zone)->format('H:i:s');
        $end = (new DateTimeImmutable($row['end_date'], new DateTimeZone('UTC')))->setTimezone($zone)->format('H:i:s');
        revision_assert('11:00:00' === $start && '12:00:00' === $end, 'local times moved for ' . $event_id);
        revision_assert($before[$event_id]['title'] === $row['title'], 'title preserved');
        revision_assert($before[$event_id]['description'] === $row['description'], 'description preserved');
        revision_assert($before[$event_id]['status'] === $row['status'], 'status preserved');
        revision_assert($before_relations[$event_id] === $GLOBALS['revision_wpdb']->relations[$event_id], 'links preserved');
    }

    $header = revision_header($recurrence_id);
    revision_assert(2 === (int) $header['revision'], 'stored revision is 2');
    revision_assert($before_header['schedule'] === $header['schedule'], 'original schedule untouched');
    revision_assert('2026-12-01' === $header['latest_revision']['effective_from'], 'latest revision recorded');
    revision_assert('2027-01-03 11:00:00' === $header['latest_revision']['first_start_local'], 'replacement start recorded');
    revision_assert(4 === count($header['slots']), 'all slots retained');
    foreach ($header['slots'] as $index => $slot) {
        revision_assert((int) $before_header['slots'][$index]['event_id'] === (int) $slot['event_id'], 'slot ID preserved');
        revision_assert($before_header['slots'][$index]['local_date'] === $slot['local_date'], 'slot date preserved');
        revision_assert(isset($slot['planned_start_utc'], $slot['planned_end_utc']), 'planned pair stored');
        revision_assert(false === $slot['cancelled'], 'slot stays active');
    }

    revision_assert(1 === IARF_Cal_Worship_Relation::$flushes, 'relation effects flushed once');
    revision_assert(1 === IARF_Cal_Database::$flushes, 'event effects flushed once');
    revision_assert(4 === count(IARF_Cal_Worship_Series_Preview::$calls) - $calls_after_preview, 'one overlap check per moved date');
    foreach (array_slice(IARF_Cal_Worship_Series_Preview::$calls, $calls_after_preview) as $call) {
        revision_assert($call['excluded'] > 0, 'a move excludes exactly its own row');
    }
});

revision_ok('apply cancels one removed future date and keeps its row and links', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];
    $relations = $GLOBALS['revision_wpdb']->relations[104];

    $preview = revision_data(revision_preview(revision_body(array('count' => 3)), $recurrence_id));
    revision_assert('cancel' === revision_action($preview, '2027-01-24')['action'], 'fourth date cancels');
    revision_assert(1 === (int) $preview['counts']['cancel'], 'one cancellation');
    revision_assert(true === $preview['can_apply'], 'cancellation is applicable');

    $body = revision_body(array('count' => 3));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    $data = revision_data(revision_apply($body, $recurrence_id));

    revision_assert(array(104) === array_map('intval', $data['cancelled_event_ids']), 'exact cancelled ID');
    $cancel_operations = array_values(array_map(
        static function (array $call) {
            return $call['operation'];
        },
        array_filter(IARF_Cal_Database::$update_operations, static function (array $call) {
            return 104 === $call['event_id'];
        })
    ));
    revision_assert(array('trashed') === $cancel_operations, 'revision cancel must report the trashed operation so personal reminders are suspended');
    $row = revision_row(104);
    revision_assert('trash' === $row['status'], 'row moved to trash, not deleted');
    revision_assert($relations === $GLOBALS['revision_wpdb']->relations[104], 'links retained on cancellation');
    $header = revision_header($recurrence_id);
    revision_assert(true === $header['slots'][3]['cancelled'], 'slot marked cancelled');
    revision_assert(104 === (int) $header['slots'][3]['event_id'], 'cancelled slot keeps its ID');

    // Repeating the now-stale request must not write a second time.
    $repeat = revision_apply($body, $recurrence_id);
    revision_assert(409 === revision_status($repeat), 'repeat is fenced by the revision');
    revision_assert(2 === (int) revision_header($recurrence_id)['revision'], 'revision unchanged after repeat');
});

revision_ok('a revision can move some dates and cancel another in one transaction', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];

    $body = revision_body(array(
        'count' => 3,
        'first_start_local' => '2027-01-03 11:00:00',
        'first_end_local' => '2027-01-03 12:00:00',
    ));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    revision_assert(3 === (int) $preview['counts']['update_time'], 'three dates move');
    revision_assert(1 === (int) $preview['counts']['cancel'], 'one date cancels');
    revision_assert(true === $preview['can_apply'], 'mixed revision applies');

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    $data = revision_data(revision_apply($body, $recurrence_id));

    revision_assert(array(101, 102, 103) === array_map('intval', $data['updated_event_ids']), 'exact updated IDs');
    revision_assert(array(104) === array_map('intval', $data['cancelled_event_ids']), 'exact cancelled ID');
    foreach (array(101, 102, 103) as $moved_id) {
        $moved_operations = array_values(array_map(
            static function (array $call) {
                return $call['operation'];
            },
            array_filter(IARF_Cal_Database::$update_operations, static function (array $call) use ($moved_id) {
                return $moved_id === $call['event_id'];
            })
        ));
        revision_assert(array('updated') === $moved_operations, 'time moves keep the default updated operation');
    }
    $mixed_cancel_operations = array_values(array_map(
        static function (array $call) {
            return $call['operation'];
        },
        array_filter(IARF_Cal_Database::$update_operations, static function (array $call) {
            return 104 === $call['event_id'];
        })
    ));
    revision_assert(array('trashed') === $mixed_cancel_operations, 'mixed revision cancel reports trashed');
    $header = revision_header($recurrence_id);
    revision_assert(4 === count($header['slots']), 'every slot retained');
    foreach (array(0, 1, 2) as $index) {
        revision_assert(isset($header['slots'][$index]['planned_start_utc']), 'moved slot has a planned pair');
        revision_assert(false === $header['slots'][$index]['cancelled'], 'moved slot active');
    }
    revision_assert(true === $header['slots'][3]['cancelled'], 'cancelled slot marker');
    revision_assert(!isset($header['slots'][3]['planned_start_utc']), 'cancelled slot keeps no new pair');
});

revision_ok('a started date is frozen, never cancelled', static function () {
    $fixture = revision_fixture(array('anchor' => '2026-11-29', 'count' => 4));
    $recurrence_id = $fixture['recurrence_id'];

    $body = revision_body(array(
        'count' => 3,
        'effective_from' => '2026-12-01',
        'first_start_local' => '2026-12-06 10:00:00',
        'first_end_local' => '2026-12-06 11:00:00',
    ));
    $preview = revision_data(revision_preview($body, $recurrence_id));

    revision_assert('keep' === revision_action($preview, '2026-11-29')['action'], 'started date is kept');
    revision_assert(0 === (int) $preview['counts']['cancel'], 'nothing is cancelled');
    revision_assert(true === $preview['can_apply'], 'frozen plan applies');

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    revision_data(revision_apply($body, $recurrence_id));

    $row = revision_row(101);
    revision_assert('approved' === $row['status'], 'started row untouched');
    $header = revision_header($recurrence_id);
    revision_assert(false === $header['slots'][0]['cancelled'], 'started slot not cancelled');
});

revision_ok('an addition requires an explicit template and then materialises one reviewed row', static function () {
    $fixture = revision_fixture(array('count' => 3));
    $recurrence_id = $fixture['recurrence_id'];
    $before_events = count($GLOBALS['revision_wpdb']->events);

    $body = revision_body(array('count' => 5));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    revision_assert(false === $preview['can_apply'], 'cannot apply without a template');
    revision_assert('iarf_cal_worship_series_revision_addition_template_required' === (string) $preview['blocker']['code'], 'template blocker');
    revision_assert(2 === (int) $preview['counts']['add'], 'two additions planned');

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    $blocked = revision_apply($body, $recurrence_id);
    revision_assert(409 === revision_status($blocked), 'apply blocked');
    revision_assert($before_events === count($GLOBALS['revision_wpdb']->events), 'no row created');

    unset($body['preview_fingerprint']);
    $body['new_slot_template'] = revision_template();
    $preview = revision_data(revision_preview($body, $recurrence_id));
    revision_assert(true === $preview['can_apply'], 'template makes it applicable');
    revision_assert('Sunday Worship (new date)' === $preview['addition_template']['title'], 'exact reviewed template returned');
    revision_assert('en' === (string) $preview['addition_template']['content_language'], 'reviewed language echoed in the preview');
    $template_links = $preview['addition_template']['worship_links'];
    revision_assert(1 === count($template_links), 'one template link returned');
    revision_assert(3 === (int) $template_links[0]['entity_id'] && 'sunday-service' === (string) $template_links[0]['offering_id'], 'exact template link returned');

    // The title limit counts characters: 200 Cyrillic letters are 400 bytes and still fit 255 characters.
    $cyrillic = revision_template();
    $cyrillic['title'] = str_repeat('Ж', 200);
    $body['new_slot_template'] = $cyrillic;
    $fits = revision_data(revision_preview($body, $recurrence_id));
    revision_assert(true === $fits['can_apply'], '200 Cyrillic letters fit the 255-character title');
    $cyrillic['title'] = str_repeat('Ж', 256);
    $body['new_slot_template'] = $cyrillic;
    $too_long = revision_preview($body, $recurrence_id);
    revision_assert(400 === revision_status($too_long), '256 characters are refused with 400');
    revision_assert('new_slot_template.title' === (revision_error($too_long)->get_error_data()['field'] ?? ''), 'the refusal names the title field');
    $body['new_slot_template'] = revision_template();

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    $data = revision_data(revision_apply($body, $recurrence_id));
    revision_assert(2 === count($data['added_event_ids']), 'two additions reported');
    revision_assert($before_events + 2 === count($GLOBALS['revision_wpdb']->events), 'exactly two rows created');

    $zone = new DateTimeZone('Europe/Amsterdam');
    foreach ($data['added_event_ids'] as $index => $event_id) {
        $row = revision_row((int) $event_id);
        $date = '2027-01-24' === $row['start_date'] ? '' : '';
        $local = (new DateTimeImmutable($row['start_date'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i:s');
        $expected = 0 === $index ? '2027-01-24 10:00:00' : '2027-01-31 10:00:00';
        revision_assert($local === $expected, 'addition local time ' . $local);
        revision_assert('approved' === $row['status'], 'addition is approved');
        revision_assert('single' === $row['event_type'] && 0 === (int) $row['parent_id'], 'addition is a single occurrence');
        revision_assert($recurrence_id === $row['recurrence_id'], 'addition keeps the series identity');
        revision_assert('Sunday Worship (new date)' === $row['title'], 'addition title from template');
        revision_assert('A reviewed additional public service.' === $row['description'], 'addition description from template');
        revision_assert('iarf' === $row['organiser_type'], 'addition organiser from template');
        revision_assert('en' === (string) $row['content_language'], 'addition keeps the explicitly reviewed language');
        revision_assert('' === (string) $row['organiser_detail'] && '' === (string) $row['organisers'], 'no organiser names invented without a reviewed value');
        revision_assert('online' === $row['location_type'], 'addition is an online row');
        revision_assert('' === (string) $row['online_link'] && '' === (string) $row['override_link'], 'no direct access URL');
        revision_assert(0 === (int) $row['requires_registration'] && 0 === (int) $row['working_group_id'], 'no registration or group scope');
        revision_assert('structured' === $row['recurrence_type'], 'structured recurrence metadata');
        revision_assert('sunday-worship-new-date-' . $event_id === $row['slug'], 'slug generated');
        $links = $GLOBALS['revision_wpdb']->relations[(int) $event_id] ?? array();
        revision_assert(1 === count($links) && 'sunday-service' === $links[0]['offering_id'], 'typed link written');
    }

    $header = revision_header($recurrence_id);
    revision_assert(5 === count($header['slots']), 'five slots stored');
    revision_assert(isset($header['slots'][3]['planned_start_utc']), 'added slot carries a planned pair');
    revision_assert(false === $header['slots'][3]['cancelled'], 'added slot is active');
    revision_assert(array(101, 102, 103) === array_slice(array_map('intval', array_column($header['slots'], 'event_id')), 0, 3), 'existing IDs retained in order');
});

revision_ok('an addition keeps its reviewed non-default language and organiser names', static function () {
    $fixture = revision_fixture(array('count' => 3));
    $recurrence_id = $fixture['recurrence_id'];

    $english = revision_body(array('count' => 4));
    $english['new_slot_template'] = revision_template();
    $english_preview = revision_data(revision_preview($english, $recurrence_id));

    $body = revision_body(array('count' => 4));
    $body['new_slot_template'] = revision_template();
    $body['new_slot_template']['content_language'] = 'de';
    $body['new_slot_template']['organiser_detail'] = 'IARF, Local Group';
    $preview = revision_data(revision_preview($body, $recurrence_id));

    revision_assert(true === $preview['can_apply'], 'reviewed addition applies');
    revision_assert('de' === (string) $preview['addition_template']['content_language'], 'non-default language echoed');
    revision_assert('IARF, Local Group' === (string) $preview['addition_template']['organiser_detail'], 'display names echoed');
    revision_assert(!array_key_exists('organisers', $preview['addition_template']), 'the preview does not publish a second organiser representation');
    revision_assert(
        $english_preview['preview_fingerprint'] !== $preview['preview_fingerprint'],
        'a different reviewed language changes the preview fingerprint'
    );

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    $data = revision_data(revision_apply($body, $recurrence_id));
    revision_assert(1 === count($data['added_event_ids']), 'one addition reported');

    $row = revision_row((int) $data['added_event_ids'][0]);
    revision_assert('de' === (string) $row['content_language'], 'language persisted exactly as reviewed');
    revision_assert('IARF, Local Group' === (string) $row['organiser_detail'], 'display organiser names persisted');
    revision_assert('IARF,Local Group' === (string) $row['organisers'], 'stored organiser names persisted');
});

revision_ok('an unsupported or missing language, or an unsafe organiser name, is refused', static function () {
    $fixture = revision_fixture(array('count' => 3));
    $recurrence_id = $fixture['recurrence_id'];

    $body = revision_body(array('count' => 4));
    $body['new_slot_template'] = revision_template();
    $body['new_slot_template']['content_language'] = 'fr';
    $preview = revision_preview($body, $recurrence_id);
    revision_assert(400 === revision_status($preview), 'unsupported language is 400');
    revision_assert('invalid_content_language' === revision_error($preview)->get_error_code(), 'language registry code');

    $body = revision_body(array('count' => 4));
    $body['new_slot_template'] = revision_template();
    unset($body['new_slot_template']['content_language']);
    $preview = revision_preview($body, $recurrence_id);
    revision_assert(400 === revision_status($preview), 'missing language is 400');
    revision_assert('iarf_cal_worship_series_revision_template_invalid' === revision_error($preview)->get_error_code(), 'template code');
    $data = (array) revision_error($preview)->get_error_data();
    revision_assert('new_slot_template.content_language' === (string) $data['field'], 'missing language field reported');

    $body = revision_body(array('count' => 4));
    $body['new_slot_template'] = revision_template();
    $body['new_slot_template']['organiser_detail'] = 'Ask for the meeting password 482913';
    $preview = revision_preview($body, $recurrence_id);
    revision_assert(400 === revision_status($preview), 'credential in organiser names is 400');
    revision_assert('iarf_cal_worship_series_direct_link_unsupported' === revision_error($preview)->get_error_code(), 'shared public-field check');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'nothing written');
});

revision_ok('an addition that overlaps a protected published date is blocked', static function () {
    $fixture = revision_fixture(array('count' => 3));
    $recurrence_id = $fixture['recurrence_id'];

    // A third-party published offering at the exact new time on the new date.
    IARF_Cal_Worship_Series_Preview::$others[] = array(
        'event_id' => 900,
        'start' => (new DateTimeImmutable('2027-01-24 10:00:00', new DateTimeZone('Europe/Amsterdam')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'end' => (new DateTimeImmutable('2027-01-24 11:00:00', new DateTimeZone('Europe/Amsterdam')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'links' => array(array('entity_id' => 3, 'offering_id' => 'sunday-service')),
        'published' => true,
    );

    $body = revision_body(array('count' => 5));
    $body['new_slot_template'] = revision_template();
    $preview = revision_data(revision_preview($body, $recurrence_id));
    revision_assert(false === $preview['can_apply'], 'overlap blocks the revision');
    revision_assert('iarf_cal_worship_series_revision_overlap_conflict' === (string) $preview['blocker']['code'], 'overlap blocker');
    revision_assert(900 === (int) $preview['blocker']['conflicts'][0]['event_id'], 'exact conflicting ID');

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    $apply = revision_apply($body, $recurrence_id);
    revision_assert(409 === revision_status($apply), 'apply refused');
    revision_assert('iarf_cal_worship_series_revision_overlap_conflict' === revision_error($apply)->get_error_code(), 'apply reports the same conflict');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_inserts, 'nothing inserted');
});

revision_ok('a pre-existing overlap between unchanged dates does not blanket-fail', static function () {
    // Eight-day weekly occurrences genuinely overlap their successor before any
    // revision. A same-schedule revision keeps them, so it must not add a new
    // conflict and must not refuse the old one.
    $fixture = revision_fixture(array('end_day_offset' => 8));
    $first = $GLOBALS['revision_wpdb']->events[101];
    $second = $GLOBALS['revision_wpdb']->events[102];
    revision_assert(
        strcmp((string) $first['end_date'], (string) $second['start_date']) > 0,
        'fixture rows must overlap before the revision'
    );
    revision_sync_protected_intervals();

    $unchanged = revision_body(array('first_end_local' => '2027-01-11 11:00:00'));
    $preview = revision_preview($unchanged, $fixture['recurrence_id']);
    $data = revision_data($preview);
    revision_assert(true === $data['can_apply'], 'unchanged overlapping history is tolerated');
    revision_assert(null === $data['blocker'], 'no blocker');
    revision_assert(0 === (int) $data['counts']['update_time'], 'nothing is moved');
});

revision_ok('a newly introduced pairwise overlap blocks the revision', static function () {
    $fixture = revision_fixture(array(
        'anchor' => '2027-01-03',
        'count' => 3,
        'start_clock' => '23:00:00',
        'end_clock' => '05:00:00',
        'end_day_offset' => 1,
    ));
    $recurrence_id = $fixture['recurrence_id'];

    // A daily 30-hour schedule: the 3rd and 4th occurrences overlap each other.
    $body = revision_body(array(
        'count' => 2,
        'first_start_local' => '2027-01-03 23:00:00',
        'first_end_local' => '2027-01-05 05:00:00',
    ));
    $body['replacement']['rule'] = array('freq' => 'DAILY', 'count' => 2);
    $body['new_slot_template'] = revision_template();

    $preview = revision_data(revision_preview($body, $recurrence_id));
    revision_assert(false === $preview['can_apply'], 'pairwise overlap blocks');
    revision_assert('iarf_cal_worship_series_revision_pairwise_overlap' === (string) $preview['blocker']['code'], 'pairwise blocker code');

    $body['preview_fingerprint'] = $preview['preview_fingerprint'];
    revision_assert(409 === revision_status(revision_apply($body, $recurrence_id)), 'apply refused');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'nothing updated');
});

revision_ok('an unsupported native row scope blocks the revision', static function () {
    $fixture = revision_fixture();
    $GLOBALS['revision_wpdb']->events[103]['working_group_id'] = 42;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $fixture['recurrence_id']));
    revision_assert(false === $preview['can_apply'], 'group-owned row blocks');
    revision_assert('iarf_cal_worship_series_revision_row_unsupported' === (string) $preview['blocker']['code'], 'row blocker code');
    revision_assert('group' === (string) $preview['blocker']['reason'], 'row blocker reason');
    revision_assert(103 === (int) $preview['blocker']['event_id'], 'exact offending row');
});

revision_ok('a native row outside the managed slot set fails closed', static function () {
    $fixture = revision_fixture();
    // 101 rows for the series while the header has four slots.
    for ($index = 0; $index < 97; ++$index) {
        $id = 500 + $index;
        $GLOBALS['revision_wpdb']->events[$id] = array_merge(
            revision_default_event_row(),
            array(
                'id' => $id,
                'start_date' => '2027-02-01 09:00:00',
                'end_date' => '2027-02-01 10:00:00',
                'recurrence_id' => $fixture['recurrence_id'],
            )
        );
    }

    $preview = revision_preview(revision_body(), $fixture['recurrence_id']);
    revision_assert(409 === revision_status($preview), '409 expected');
    revision_assert('iarf_cal_worship_series_revision_native_row_limit' === revision_error($preview)->get_error_code(), 'row limit code');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'nothing updated');
});

revision_ok('a stored cancellation marker contradicting the native status fails closed', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];

    // The planner owns marker/native-status consistency; this proves the trait
    // passes the header and rows through unchanged instead of duplicating it.
    $stored = $GLOBALS['revision_wpdb']->series[$recurrence_id];
    $slots = json_decode((string) $stored['slots_json'], true);
    revision_assert(is_array($slots) && 4 === count($slots), 'fixture header slots readable');
    $slots[3]['cancelled'] = true;
    $GLOBALS['revision_wpdb']->series[$recurrence_id]['slots_json'] = json_encode($slots);

    $preview = revision_preview(revision_body(), $recurrence_id);
    revision_assert(409 === revision_status($preview), '409 expected');
    revision_assert(
        'iarf_cal_worship_series_reconciliation_native_status_mismatch' === revision_error($preview)->get_error_code(),
        'planner status marker mismatch code: ' . revision_error($preview)->get_error_code()
    );
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'nothing updated');
    revision_assert(1 === (int) revision_header($recurrence_id)['revision'], 'header untouched');
});

revision_ok('a failed write inside the transaction rolls back every row and the header', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];
    $before_events = $GLOBALS['revision_wpdb']->events;
    $before_series = $GLOBALS['revision_wpdb']->series;
    $before_relations = $GLOBALS['revision_wpdb']->relations;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    IARF_Cal_Database::$fail_update_call = 2;
    $apply = revision_apply($body, $recurrence_id);

    revision_assert(503 === revision_status($apply), '503 expected');
    $data = (array) revision_error($apply)->get_error_data();
    revision_assert(false === $data['committed'], 'not committed');
    revision_assert(true === $data['rolled_back'], 'verified rollback');
    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'events restored byte for byte');
    revision_assert($before_series === $GLOBALS['revision_wpdb']->series, 'header restored');
    revision_assert($before_relations === $GLOBALS['revision_wpdb']->relations, 'relations unchanged');
    revision_assert(0 === IARF_Cal_Worship_Relation::$flushes && 0 === IARF_Cal_Database::$flushes, 'no effects flushed');
    revision_assert(0 === IARF_Cal_Worship_Relation::$scopes, 'relation scope closed');
});

revision_ok('a first rollback failure reports recovery and is cleaned up once, never flushed', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];
    $before_events = $GLOBALS['revision_wpdb']->events;
    $before_series = $GLOBALS['revision_wpdb']->series;
    $before_relations = $GLOBALS['revision_wpdb']->relations;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    // The abort rollback is unproven; only the finally block may clean up.
    IARF_Database_Transaction_Control::$mode = 'rollback_fails_once';
    IARF_Cal_Database::$fail_update_call = 2;
    $apply = revision_apply($body, $recurrence_id);

    revision_assert(503 === revision_status($apply), '503 expected');
    revision_assert('iarf_cal_worship_series_revision_recovery_required' === revision_error($apply)->get_error_code(), 'recovery code');
    $data = (array) revision_error($apply)->get_error_data();
    revision_assert(true === $data['recovery_required'], 'recovery required');
    revision_assert('rollback_unverified' === (string) $data['reason'], 'unproven rollback is never reported as success');
    revision_assert(!array_key_exists('rolled_back', $data) || true !== $data['rolled_back'], 'no rollback success claim');

    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'final cleanup restored the events');
    revision_assert($before_series === $GLOBALS['revision_wpdb']->series, 'final cleanup restored the header');
    revision_assert($before_relations === $GLOBALS['revision_wpdb']->relations, 'relations untouched');

    $rollbacks = 0;
    foreach (IARF_Database_Transaction_Control::$controls as $control) {
        if (0 === strpos($control, 'ROLLBACK')) {
            ++$rollbacks;
        }
    }
    revision_assert(2 === $rollbacks, 'one bounded retry, exactly two rollback attempts');
    revision_assert(false === IARF_Database_Transaction_Control::$state, 'connection idle after cleanup');
    revision_assert(0 === IARF_Cal_Database::$flushes && 0 === IARF_Cal_Worship_Relation::$flushes, 'no effects flushed');
    revision_assert(0 === IARF_Cal_Worship_Relation::$scopes, 'relation scope closed');
});

revision_ok('a transaction that never started leaves an outer deferred queue alone', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    // An outer owner holds a queue and the connection reports an unknown state.
    IARF_Cal_Database::$deferred = true;
    IARF_Database_Transaction_Control::$state = null;
    $apply = revision_apply($body, $recurrence_id);

    revision_assert(503 === revision_status($apply), '503 expected');
    revision_assert('iarf_cal_worship_series_transaction_unavailable' === revision_error($apply)->get_error_code(), 'transaction refusal');
    revision_assert(0 === IARF_Cal_Database::$discards, 'a queue this request did not open is never discarded');
    revision_assert(true === IARF_Cal_Database::$deferred, 'outer event queue intact');
    revision_assert(1 === IARF_Cal_Worship_Relation::$discards, 'only this request relation scope was dropped');
    revision_assert(0 === IARF_Cal_Worship_Relation::$scopes, 'relation scope closed');
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'nothing written');
});

revision_ok('a failed addition insert rolls back without a new ID', static function () {
    $fixture = revision_fixture(array('count' => 3));
    $recurrence_id = $fixture['recurrence_id'];
    $before_events = $GLOBALS['revision_wpdb']->events;

    $body = revision_body(array('count' => 5));
    $body['new_slot_template'] = revision_template();
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    IARF_Cal_Database::$fail_insert_call = 2;
    $apply = revision_apply($body, $recurrence_id);
    revision_assert(503 === revision_status($apply), '503 expected');
    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'no row survives');
    revision_assert(3 === count($GLOBALS['revision_wpdb']->events), 'row count unchanged');
    revision_assert(1 === (int) revision_header($recurrence_id)['revision'], 'header revision unchanged');
});

revision_ok('a silent no-op native write is caught before the commit', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];
    $before_events = $GLOBALS['revision_wpdb']->events;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    $GLOBALS['revision_wpdb']->swallow_event_update_once = true;
    $apply = revision_apply($body, $recurrence_id);

    revision_assert(503 === revision_status($apply), '503 expected');
    $data = (array) revision_error($apply)->get_error_data();
    revision_assert(false === $data['committed'] && true === $data['rolled_back'], 'verified rollback');
    revision_assert('precommit_verification' === (string) ($data['step'] ?? ''), 'pre-commit verification step');
    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'silent write rolled back');
    revision_assert(1 === (int) revision_header($recurrence_id)['revision'], 'header unchanged');
});

revision_ok('an uncertain commit is trusted only after an exact idle read-back', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    IARF_Database_Transaction_Control::$mode = 'unknown_commit';
    $apply = revision_apply($body, $recurrence_id);

    revision_assert(200 === (int) $apply->get_status(), 'verified unknown commit succeeds');
    revision_assert(2 === (int) revision_header($recurrence_id)['revision'], 'committed state kept');
    revision_assert(1 === IARF_Cal_Worship_Relation::$flushes && 1 === IARF_Cal_Database::$flushes, 'effects flushed once after proof');
});

revision_ok('an uncertain commit whose rows are gone is never reported as success', static function () {
    $fixture = revision_fixture();
    $recurrence_id = $fixture['recurrence_id'];
    $before_events = $GLOBALS['revision_wpdb']->events;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $recurrence_id));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    IARF_Database_Transaction_Control::$mode = 'unknown_commit_reverted';
    $apply = revision_apply($body, $recurrence_id);

    revision_assert(503 === revision_status($apply), '503 expected');
    revision_assert('iarf_cal_worship_series_revision_recovery_required' === revision_error($apply)->get_error_code(), 'recovery code');
    $data = (array) revision_error($apply)->get_error_data();
    revision_assert(true === $data['recovery_required'], 'recovery required');
    revision_assert($recurrence_id === $data['worship_series']['recurrence_id'], 'bounded series identity');
    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'rolled back state');
    revision_assert(1 === (int) revision_header($recurrence_id)['revision'], 'header at the original revision');
    revision_assert(0 === IARF_Cal_Worship_Relation::$flushes && 0 === IARF_Cal_Database::$flushes, 'no effects flushed');
});

revision_ok('a commit that needs rollback reports a verified non-commit', static function () {
    $fixture = revision_fixture();
    $before_events = $GLOBALS['revision_wpdb']->events;

    $body = revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00'));
    $preview = revision_data(revision_preview($body, $fixture['recurrence_id']));
    $body['preview_fingerprint'] = $preview['preview_fingerprint'];

    IARF_Database_Transaction_Control::$mode = 'commit_needs_rollback';
    $apply = revision_apply($body, $fixture['recurrence_id']);

    revision_assert(503 === revision_status($apply), '503 expected');
    $data = (array) revision_error($apply)->get_error_data();
    revision_assert(false === $data['committed'] && true === $data['rolled_back'], 'clean rollback reported');
    revision_assert($before_events === $GLOBALS['revision_wpdb']->events, 'events restored');
    revision_assert(0 === IARF_Cal_Database::$flushes, 'no effects flushed');
});

revision_ok('the request body is closed and the fingerprint is mandatory for apply', static function () {
    $fixture = revision_fixture();

    $body = revision_body();
    $body['zone'] = 'Europe/Amsterdam';
    $preview = revision_preview($body, $fixture['recurrence_id']);
    revision_assert(400 === revision_status($preview), 'unknown top-level field is 400');
    revision_assert('iarf_cal_worship_series_revision_unknown_fields' === revision_error($preview)->get_error_code(), 'unknown field code');

    // The identity belongs to the route, never to the body.
    $body = revision_body();
    $body['recurrence_id'] = $fixture['recurrence_id'];
    $preview = revision_preview($body, $fixture['recurrence_id']);
    revision_assert(400 === revision_status($preview), 'a body identity is an unknown field');
    $data = (array) revision_error($preview)->get_error_data();
    revision_assert(array('recurrence_id') === $data['fields'], 'body identity reported as refused');

    $body = revision_body();
    $body['replacement']['zone'] = 'Europe/Amsterdam';
    $preview = revision_preview($body, $fixture['recurrence_id']);
    revision_assert(400 === revision_status($preview), 'replacement zone is refused');

    $apply = revision_apply(revision_body(), $fixture['recurrence_id']);
    revision_assert(400 === revision_status($apply), 'missing preview fingerprint is 400');
    revision_assert('iarf_cal_worship_series_revision_fingerprint_required' === revision_error($apply)->get_error_code(), 'fingerprint required code');

    $body = revision_body();
    $body['new_slot_template'] = revision_template();
    $preview = revision_preview($body, $fixture['recurrence_id']);
    revision_assert(400 === revision_status($preview), 'unused template is refused');
    revision_assert('iarf_cal_worship_series_revision_template_unused' === revision_error($preview)->get_error_code(), 'unused template code');

    $body = revision_body(array('count' => 5));
    $body['new_slot_template'] = revision_template();
    $body['new_slot_template']['organiser_type'] = 'not-a-real-type';
    $preview = revision_preview($body, $fixture['recurrence_id']);
    revision_assert(400 === revision_status($preview), 'unknown organiser type is refused');
    revision_assert('iarf_cal_worship_series_revision_organiser_unknown' === revision_error($preview)->get_error_code(), 'organiser code');

    $body = revision_body(array('count' => 5));
    $body['new_slot_template'] = revision_template('unknown-offering');
    $preview = revision_preview($body, $fixture['recurrence_id']);
    revision_assert(400 === revision_status($preview), 'unknown offering is refused');
    revision_assert('iarf_cal_worship_unknown_offering' === revision_error($preview)->get_error_code(), 'offering code');
});

revision_ok('an unavailable overlap check is an error, not a silent approval', static function () {
    $fixture = revision_fixture();
    IARF_Cal_Worship_Series_Preview::$unavailable = true;
    $preview = revision_preview(
        revision_body(array('first_start_local' => '2027-01-03 11:00:00', 'first_end_local' => '2027-01-03 12:00:00')),
        $fixture['recurrence_id']
    );
    revision_assert(503 === revision_status($preview), '503 expected');
    revision_assert(
        false !== strpos((string) revision_error($preview)->get_error_code(), 'check_unavailable'),
        'overlap unavailable code: ' . revision_error($preview)->get_error_code()
    );
    revision_assert(0 === $GLOBALS['revision_wpdb']->event_updates, 'no write on an unavailable check');
});

$GLOBALS['revision_user'] = 0;
rev_assert_summary();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only numeric summary, never HTML or user content.
echo "Worship series revision operations: {$GLOBALS['revision_assertions']} scenarios passed\n";

function rev_assert_summary(): void
{
    revision_assert($GLOBALS['revision_assertions'] > 0, 'at least one scenario ran');
}
