<?php
/**
 * Standalone contract/behaviour test for the linked worship series preview.
 *
 * The preview is exercised against a stateful wpdb double that records every
 * read and refuses every write. No WordPress installation, native Calendar
 * table or network request is touched.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$plugin_root    = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$temporary_root = rtrim(sys_get_temp_dir(), '/') . '/iarf-worship-preview-' . bin2hex(random_bytes(6));
mkdir($temporary_root, 0777, true);

define('ABSPATH', $temporary_root . '/');
define('ARRAY_A', 'ARRAY_A');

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
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return 'iarf_cal_worship_source' === $hook ? ($GLOBALS['preview_worship_source'] ?? $value) : $value; }
}
if (!function_exists('add_action')) {
    function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
        $GLOBALS['preview_added_actions'][] = array($hook, $callback);
        return true;
    }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) {
        $GLOBALS['preview_done_actions'][] = array($hook, $args);
        return null;
    }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $GLOBALS['preview_options'][$key] ?? $default; }
}
if (!function_exists('update_option')) {
    function update_option($key, $value, $autoload = null) {
        $GLOBALS['preview_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('get_transient')) {
    function get_transient($key) { return $GLOBALS['preview_transients'][$key] ?? false; }
}
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0) {
        $GLOBALS['preview_transients'][$key] = $value;
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($key) {
        unset($GLOBALS['preview_transients'][$key]);
        return true;
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value) { return trim((string) $value); }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value) { return json_encode($value); }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return 1; }
}
if (!function_exists('is_user_logged_in')) {
    function is_user_logged_in() { return (bool) ($GLOBALS['preview_logged_in'] ?? false); }
}
if (!function_exists('current_user_can')) {
    function current_user_can($capability) {
        return 'edit_posts' === $capability && (bool) ($GLOBALS['preview_edit_posts'] ?? false);
    }
}
if (!function_exists('add_filter')) {
    function add_filter() {}
}
if (!function_exists('rest_authorization_required_code')) {
    function rest_authorization_required_code() { return 401; }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($value) { return (string) $value; }
}

if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller {}
}
if (!class_exists('WP_REST_Server')) {
    class WP_REST_Server {
        const READABLE  = 'GET';
        const CREATABLE = 'POST';
        const EDITABLE  = 'POST, PUT, PATCH';
    }
}
if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response {
        public $data;
        public $status;
        public $headers = array();
        public function __construct($data = null, $status = 200) {
            $this->data = $data;
            $this->status = (int) $status;
        }
        public function header($key, $value) { $this->headers[(string) $key] = $value; }
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
    }
}
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request {
        private $params;
        public function __construct(array $params = array()) { $this->params = $params; }
        public function get_param($key) { return $this->params[$key] ?? null; }
    }
}
if (!function_exists('register_rest_route')) {
    function register_rest_route($namespace, $route, $args, $override = false) {
        $GLOBALS['preview_routes'][] = array(
            'namespace' => $namespace,
            'route'     => $route,
            'args'      => $args,
        );
        return true;
    }
}

/**
 * Stateful, read-recording, write-refusing wpdb double.
 */
final class Worship_Preview_Fake_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public int $writes = 0;
    /** @var array<int,string> */
    public array $queries = array();
    /** @var array<int,object> */
    public array $conflict_rows = array();
    /** @var array<string,array<string,mixed>> */
    public array $series_rows = array();

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }

    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback('/%[idsf]/', function ($matches) use (&$index, $args) {
            $value = $args[$index] ?? '';
            ++$index;
            $type = strtolower($matches[0][1]);
            if ('i' === $type) {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            if ('d' === $type) {
                return (string) (int) $value;
            }
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, (string) $query);
    }

    public function get_var($query) {
        $this->queries[] = (string) $query;
        $this->last_error = '';
        if (false !== strpos($query, 'iarf_cal_categories')) {
            return 5;
        }
        return null;
    }

    public function get_results($query, $output = null) {
        $this->queries[] = (string) $query;
        $this->last_error = '';
        if (false !== strpos($query, 'iarf_cal_worship_links') && false !== strpos($query, 'iarf_cal_events')) {
            preg_match_all("/r\\.entity_id = (\\d+) AND r\\.offering_id = '([^']*)'/", (string) $query, $matches, PREG_SET_ORDER);
            $allowed = array();
            foreach ($matches as $match) {
                $allowed[$match[1] . ':' . $match[2]] = true;
            }
            $rows = array();
            foreach ($this->conflict_rows as $row) {
                if (self::overlap_row_matches($row, (string) $query, $allowed)) {
                    $rows[] = $row;
                }
            }
            if (preg_match('/LIMIT (\\d+)/', (string) $query, $limit)) {
                $rows = array_slice($rows, 0, (int) $limit[1]);
            }
            return $rows;
        }
        return array();
    }

    /**
     * Minimal model of the overlap predicates this test needs to prove.
     *
     * It deliberately enforces category, audience, grouped, all-day, event
     * type and status boundaries so the test cannot pass by over-returning
     * rows the real SQL would exclude. Time overlap remains the helper's job.
     *
     * @param object                $row     Candidate row.
     * @param string                $query   Prepared SQL.
     * @param array<string,bool>    $allowed Selected entity:offering keys.
     */
    private static function overlap_row_matches(object $row, string $query, array $allowed): bool {
        $key = (int) ($row->entity_id ?? 0) . ':' . (string) ($row->offering_id ?? '');
        if (!isset($allowed[$key])) {
            return false;
        }
        // The time predicate of the real read: a row is read only when it starts with a planned occurrence
        // or overlaps one half-openly, which is the rule of collides().
        if (preg_match_all('/\(e\.start_date = \'([^\']*)\' OR \(e\.start_date < \'([^\']*)\' AND COALESCE\(e\.end_date, e\.start_date\) > \'([^\']*)\'\)\)/', $query, $times, PREG_SET_ORDER)) {
            $row_start = (string) ($row->start_date ?? '');
            $row_end   = (string) ($row->end_date ?? '');
            if ('' === $row_end) {
                $row_end = $row_start;
            }
            $collides = false;
            foreach ($times as $time) {
                if ($row_start === $time[1] || ($row_start < $time[2] && $row_end > $time[3])) {
                    $collides = true;
                    break;
                }
            }
            if (!$collides) {
                return false;
            }
        }
        if (preg_match('/e\\.id <> (\\d+)/', $query, $exclude) && (int) ($row->id ?? 0) === (int) $exclude[1]) {
            return false;
        }
        if (preg_match('/e\\.category_id = (\\d+)/', $query, $match) && (int) ($row->category_id ?? 0) !== (int) $match[1]) {
            return false;
        }
        if (false !== strpos($query, 'e.all_day = 0') && 1 === (int) ($row->all_day ?? 0)) {
            return false;
        }
        if (false !== strpos($query, 'e.working_group_id IS NULL') && (int) ($row->working_group_id ?? 0) > 0) {
            return false;
        }
        if (false !== strpos($query, "e.allowed_users IS NULL OR e.allowed_users = ''") && '' !== (string) ($row->allowed_users ?? '')) {
            return false;
        }
        if (false !== strpos($query, 'e.event_type')) {
            $event_type = (string) ($row->event_type ?? 'single');
            if (!in_array($event_type, array('', 'single'), true)) {
                return false;
            }
        }

        $status = (string) ($row->status ?? 'approved');
        if ('approved' === $status && false !== strpos($query, "e.status = 'approved'")) {
            return true;
        }
        if ('trash' === $status && false !== strpos($query, "e.status = 'trash'")) {
            if (false !== strpos($query, 'e.recurrence_id IS NOT NULL') && '' === trim((string) ($row->recurrence_id ?? ''))) {
                return false;
            }
            return true;
        }
        return false;
    }

    public function get_row($query, $output = null) {
        $this->queries[] = (string) $query;
        $this->last_error = '';
        if (false !== strpos($query, 'iarf_cal_worship_series') && preg_match("/recurrence_id = '([^']*)'/", (string) $query, $match)) {
            return $this->series_rows[$match[1]] ?? null;
        }
        return null;
    }

    public function insert($table, $data, $format = null) { ++$this->writes; return false; }
    public function update($table, $data, $where, $format = null, $where_format = null) { ++$this->writes; return false; }
    public function delete($table, $where, $format = null) { ++$this->writes; return false; }
    public function query($query) { ++$this->writes; return false; }
}

function preview_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Worship series preview contract failed: {$message}\n");
        exit(1);
    }
}

function preview_error_code($value): string {
    return is_wp_error($value) ? (string) $value->get_error_code() : 'not_an_error';
}

function preview_error_status($value): int {
    $data = is_wp_error($value) ? (array) $value->get_error_data() : array();
    return (int) ($data['status'] ?? 0);
}

function preview_expect_error($value, string $code, int $status, string $label): void {
    preview_assert(is_wp_error($value), $label . ': expected WP_Error, got ' . gettype($value));
    preview_assert($code === preview_error_code($value), $label . ': expected ' . $code . ', got ' . preview_error_code($value));
    preview_assert($status === preview_error_status($value), $label . ': expected status ' . $status . ', got ' . preview_error_status($value));
}

function preview_params(array $overrides = array()): array {
    return array_merge(
        array(
            'start_date'              => '2026-03-22 10:00:00',
            'end_date'                => '2026-03-22 11:00:00',
            'event_timezone'          => 'Europe/Berlin',
            'worship_recurrence_rule' => array(
                'freq'      => 'WEEKLY',
                'interval'  => 1,
                'byweekday' => array(7),
                'count'     => 3,
            ),
            'worship_links'           => array(
                array('entity_id' => 7, 'offering_id' => 'sun', 'languages' => array('en')),
            ),
        ),
        $overrides
    );
}

function preview_event(int $id, string $start, string $end, string $offering = 'sun', string $recurrence_id = '', string $title = 'Secret title', array $overrides = array()): object {
    return (object) array_merge(
        array(
            'id'            => $id,
            'start_date'    => $start,
            'end_date'      => $end,
            'recurrence_id' => $recurrence_id,
            'entity_id'     => 7,
            'offering_id'   => $offering,
            'status'        => 'approved',
            'category_id'   => 5,
            'all_day'       => 0,
            'working_group_id' => null,
            'allowed_users' => null,
            'event_type'    => 'single',
            'title'         => $title,
            'description'   => 'Secret description',
            'online_link'   => 'https://example.test/private',
        ),
        $overrides
    );
}

function preview_series_row(string $recurrence_id, int $event_id, bool $cancelled): array {
    $schedule = array(
        'rule'              => array(
            'freq'          => 'WEEKLY',
            'interval'      => 1,
            'byweekday'     => array(7),
            'season_months' => range(1, 12),
            'exclude_dates' => array(),
            'count'         => 1,
        ),
        'first_start_local' => '2026-03-22 10:00:00',
        'first_end_local'   => '2026-03-22 11:00:00',
        'zone'              => 'Europe/Berlin',
    );
    return array(
        'recurrence_id' => $recurrence_id,
        'schedule_json' => json_encode($schedule),
        'slots_json'    => json_encode(
            array(
                array('local_date' => '2026-03-22', 'event_id' => $event_id, 'cancelled' => $cancelled),
            )
        ),
        'revision'      => 1,
        'created_at'    => '2026-03-01 00:00:00',
        'updated_at'    => '2026-03-01 00:00:00',
    );
}

$GLOBALS['preview_options']       = array(
    'iarf_cal_worship_category_id'        => 5,
    'iarf_cal_worship_schema_version'     => '1',
    'iarf_cal_worship_series_schema_version' => '1',
);
$GLOBALS['preview_transients']    = array();
$GLOBALS['preview_added_actions'] = array();
$GLOBALS['preview_done_actions']  = array();
$GLOBALS['preview_routes']        = array();
$GLOBALS['preview_logged_in']     = true;
$GLOBALS['preview_edit_posts']    = true;

$db = new Worship_Preview_Fake_Wpdb();
$GLOBALS['wpdb'] = $db;

require_once $plugin_root . '/inc/helpers.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-relation.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-query.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-recurrence.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-series.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-worship-series-preview-controller.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';
$GLOBALS['preview_worship_source'] = new Worship_Source_Stand_In(array(
    'cache_version' => 'test-v1',
    'catalogue'     => array(
        'groups' => array(
            array(
                'id'          => 10,
                'name'        => 'Test Organisation',
                'name_en'     => 'Test Organisation',
                'profile_url' => 'https://example.test/org/10',
                'communities' => array(
                    array(
                        'id'          => 7,
                        'name'        => 'Test Community',
                        'country'     => 'DE',
                        'region'      => 'europe',
                        'profile_url' => 'https://example.test/community/7',
                        'entries'     => array(
                            array(
                                'id'        => 'sun',
                                'type'      => 'live_meeting',
                                'title'     => 'Sunday gathering',
                                'languages' => array('en'),
                            ),
                            array(
                                'id'        => 'wed',
                                'type'      => 'live_meeting',
                                'title'     => 'Wednesday gathering',
                                'languages' => array('de'),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));

// --- Valid rule and DST -----------------------------------------------------
$valid = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(is_array($valid), 'a valid preview must return an array');
preview_assert(3 === $valid['count'], 'the planner count must be preserved');
preview_assert(3 === count($valid['occurrences']), 'every occurrence must be returned');
preview_assert(array('start_local', 'end_local', 'start_utc', 'end_utc') === array_keys($valid['occurrences'][0]), 'the occurrence shape must stay stable');
preview_assert('2026-03-22 10:00:00' === $valid['occurrences'][0]['start_local'], 'the first local start must round-trip');
preview_assert('2026-03-22 09:00:00' === $valid['occurrences'][0]['start_utc'], 'Europe/Berlin is UTC+1 before the spring transition');
preview_assert('2026-03-29 10:00:00' === $valid['occurrences'][1]['start_local'], 'the local wall clock must stay stable across DST');
preview_assert('2026-03-29 08:00:00' === $valid['occurrences'][1]['start_utc'], 'Europe/Berlin is UTC+2 after the spring transition');
preview_assert(true === $valid['can_create'], 'a conflict-free preview may allow creation');
preview_assert(array() === $valid['conflicts'], 'a conflict-free preview must report no conflicts');
preview_assert('complete' === $valid['conflict_check']['status'], 'a bounded complete check must say so');

$gap = IARF_Cal_Worship_Series_Preview::preview(preview_params(array(
    'start_date' => '2026-03-29 02:30:00',
    'end_date'   => '2026-03-29 03:30:00',
)));
preview_expect_error($gap, 'iarf_cal_worship_recurrence_local_time_gap', 400, 'spring-forward gap');

$fold = IARF_Cal_Worship_Series_Preview::preview(preview_params(array(
    'start_date' => '2026-10-25 02:30:00',
    'end_date'   => '2026-10-25 03:30:00',
)));
preview_expect_error($fold, 'iarf_cal_worship_recurrence_local_time_ambiguous', 400, 'autumn fold');

// --- Input bounds and validated links ---------------------------------------
$queries_before_zone = count($db->queries);
$invalid_zone = IARF_Cal_Worship_Series_Preview::preview(preview_params(array('event_timezone' => 'Mars/Olympus')));
preview_expect_error($invalid_zone, 'iarf_cal_worship_series_preview_timezone_invalid', 400, 'invalid IANA zone');
preview_assert($queries_before_zone === count($db->queries), 'an invalid zone must fail before any database read');

$unknown_offering = IARF_Cal_Worship_Series_Preview::preview(preview_params(array(
    'worship_links' => array(array('entity_id' => 7, 'offering_id' => 'missing')),
)));
preview_expect_error($unknown_offering, 'iarf_cal_worship_unknown_offering', 400, 'unknown published offering');

$too_many_links = array();
for ($i = 0; $i < 21; $i++) {
    $too_many_links[] = array('entity_id' => 7, 'offering_id' => 'sun-' . $i);
}
preview_expect_error(
    IARF_Cal_Worship_Series_Preview::preview(preview_params(array('worship_links' => $too_many_links))),
    'iarf_cal_worship_links_too_many',
    400,
    'more than twenty links'
);

preview_expect_error(
    IARF_Cal_Worship_Series_Preview::preview(preview_params(array(
        'worship_recurrence_rule' => array('freq' => 'WEEKLY', 'byweekday' => array(7), 'count' => 101),
    ))),
    'iarf_cal_worship_recurrence_count_invalid',
    400,
    'more than one hundred occurrences'
);

preview_expect_error(
    IARF_Cal_Worship_Series_Preview::preview(preview_params(array('start_date' => '2026-02-30 10:00:00'))),
    'iarf_cal_worship_recurrence_start_invalid',
    400,
    'impossible local date'
);

// --- Exact, overlapping and precise link-only conflicts ---------------------
$db->conflict_rows = array(preview_event(501, '2026-03-22 09:30:00', '2026-03-22 10:30:00'));
$overlap = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(is_array($overlap), 'an overlapping preview must still return a preview');
preview_assert(false === $overlap['can_create'], 'an overlapping linked occurrence must block creation');
preview_assert(1 === count($overlap['conflicts']), 'the overlapping occurrence must be reported once');
preview_assert(501 === $overlap['conflicts'][0]['event_id'], 'the conflict must name the native event ID');
preview_assert('overlap' === $overlap['conflicts'][0]['match'], 'a partial overlap must be labelled overlap');
preview_assert(true === $overlap['conflicts'][0]['blocking'], 'a stored approved occurrence must block');
preview_assert(array(array('entity_id' => 7, 'offering_id' => 'sun')) === $overlap['conflicts'][0]['links'], 'the conflict must name only the selected link');
preview_assert('active' === $overlap['conflicts'][0]['state'], 'an unmanaged single event is active');
preview_assert(null === $overlap['conflicts'][0]['series_id'], 'an unmanaged single event has no series ID');
preview_assert(false === strpos((string) json_encode($overlap), 'Secret'), 'the title, description and links of an event the viewer may not see must never leak');

// The overlap read itself; a second read asks for the titles of events the viewer may see.
$last_overlap_read = static fn(array $queries): string => (string) current(array_slice(array_filter($queries, static fn(string $query): bool => false !== strpos($query, 'e.recurrence_id IS NOT NULL')), -1));
$conflict_sql = $last_overlap_read($db->queries);
foreach (array("e.status = 'approved'", "e.status = 'trash'", 'e.recurrence_id IS NOT NULL', 'e.all_day = 0', 'e.working_group_id IS NULL', 'e.allowed_users', "e.event_type", 'LIMIT 201') as $required_clause) {
    preview_assert(false !== strpos($conflict_sql, $required_clause), 'the overlap read must enforce ' . $required_clause);
}
preview_assert(false !== strpos($conflict_sql, 'SELECT e.id, e.start_date, e.end_date, e.recurrence_id, e.status'), 'the overlap read must select the native status');
preview_assert(false === strpos($conflict_sql, 'e.title') && false === strpos($conflict_sql, 'description'), 'the overlap read must not select event text');

$db->conflict_rows = array(preview_event(502, '2026-03-22 09:00:00', '2026-03-22 10:00:00'));
$exact = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $exact['can_create'] && 'exact' === $exact['conflicts'][0]['match'], 'an identical interval must be labelled exact');

$db->conflict_rows = array(
    preview_event(503, '2026-03-22 12:00:00', '2026-03-22 13:00:00'),
    preview_event(504, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'wed'),
);
$precise = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(array() === $precise['conflicts'], 'a different time or a different selected link must not conflict');
preview_assert(true === $precise['can_create'], 'only exact or overlapping selected links block');

// --- Managed slot reconciliation -------------------------------------------
$db->series_rows = array('rec-cancelled' => preview_series_row('rec-cancelled', 601, true));
$db->conflict_rows = array(preview_event(
    601,
    '2026-03-22 09:00:00',
    '2026-03-22 10:00:00',
    'sun',
    'rec-cancelled',
    'Secret title',
    array('status' => 'trash')
));
$cancelled = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $cancelled['can_create'], 'a verified managed cancellation still protects its slot');
preview_assert('cancelled' === $cancelled['conflicts'][0]['state'], 'a verified trash slot must be reported as cancelled');
preview_assert(true === $cancelled['conflicts'][0]['slot_cancelled'], 'the cancelled slot flag must be reported');
preview_assert(true === $cancelled['conflicts'][0]['blocking'], 'a verified cancellation remains blocking');
preview_assert('rec-cancelled' === $cancelled['conflicts'][0]['series_id'], 'the bounded series ID must be reported');
preview_assert(false === $cancelled['conflict_check']['reconciliation_unknown'], 'a readable header is not unknown');

$db->series_rows = array();
$db->conflict_rows = array(preview_event(602, '2026-03-22 09:00:00', '2026-03-22 10:00:00', 'sun', 'rec-missing'));
// An approved date of an ordinary recurring series has no managed header: it is a plain clash, named,
// and it blocks creation without making the check incomplete.
$ordinary = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $ordinary['can_create'], 'an approved clash with an ordinary recurring date blocks creation');
preview_assert(602 === $ordinary['conflicts'][0]['event_id'], 'the clash names its event');
preview_assert('active' === $ordinary['conflicts'][0]['state'], 'an approved date with no managed header is an ordinary active clash');
preview_assert(false === $ordinary['conflict_check']['reconciliation_unknown'], 'an ordinary recurring date is not unknown reconciliation');
preview_assert('complete' === $ordinary['conflict_check']['status'], 'an ordinary recurring date does not make the check incomplete');

// A trash row with a series identity but no readable header is uncertain, not
// a verified cancellation, and must not expose event details.
$db->series_rows = array();
$db->conflict_rows = array(preview_event(
    605,
    '2026-03-22 09:00:00',
    '2026-03-22 10:00:00',
    'sun',
    'rec-missing-trash',
    'Secret title',
    array('status' => 'trash')
));
$unknown_trash = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $unknown_trash['can_create'], 'unreadable managed trash must fail closed');
preview_assert(array() === $unknown_trash['conflicts'], 'unreadable managed trash must not expose event details');
preview_assert(true === $unknown_trash['conflict_check']['reconciliation_unknown'], 'unreadable managed trash is unknown');
preview_assert('incomplete' === $unknown_trash['conflict_check']['status'], 'unreadable managed trash is incomplete');

// Proven generic trash has no series identity and is outside the managed slot
// model; it must not block or leak.
$db->series_rows = array();
$db->conflict_rows = array(preview_event(
    606,
    '2026-03-22 09:00:00',
    '2026-03-22 10:00:00',
    'sun',
    '',
    'Secret title',
    array('status' => 'trash')
));
$unmanaged_trash = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(true === $unmanaged_trash['can_create'], 'proven unmanaged trash does not protect a managed slot');
preview_assert(array() === $unmanaged_trash['conflicts'], 'proven unmanaged trash must not be reported');

// The native row and the header must agree in both directions.
$db->series_rows = array('rec-approved-cancelled' => preview_series_row('rec-approved-cancelled', 603, true));
$db->conflict_rows = array(preview_event(
    603,
    '2026-03-22 09:00:00',
    '2026-03-22 10:00:00',
    'sun',
    'rec-approved-cancelled'
));
preview_expect_error(
    IARF_Cal_Worship_Series_Preview::preview(preview_params()),
    'iarf_cal_worship_series_preview_check_unavailable',
    503,
    'an approved row with a cancelled header slot'
);

$db->series_rows = array('rec-trash-active' => preview_series_row('rec-trash-active', 604, false));
$db->conflict_rows = array(preview_event(
    604,
    '2026-03-22 09:00:00',
    '2026-03-22 10:00:00',
    'sun',
    'rec-trash-active',
    'Secret title',
    array('status' => 'trash')
));
preview_expect_error(
    IARF_Cal_Worship_Series_Preview::preview(preview_params()),
    'iarf_cal_worship_series_preview_check_unavailable',
    503,
    'a trash row with an active header slot'
);

// --- Multi-link grouping and boundary --------------------------------------
$multi_params = preview_params();
$multi_params['worship_links'] = array(
    array('entity_id' => 7, 'offering_id' => 'sun'),
    array('entity_id' => 7, 'offering_id' => 'wed'),
);
$db->series_rows = array();
$db->conflict_rows = array(
    preview_event(801, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'sun'),
    preview_event(802, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'wed', '', 'Secret title', array('status' => 'private')),
    preview_event(803, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'wed', '', 'Secret title', array('all_day' => 1)),
    preview_event(804, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'wed', '', 'Secret title', array('category_id' => 99)),
    preview_event(805, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'wed', '', 'Secret title', array('working_group_id' => 3)),
    preview_event(806, '2026-03-22 09:30:00', '2026-03-22 10:30:00', 'wed', '', 'Secret title', array('allowed_users' => '1')),
    preview_event(807, '2026-03-22 12:00:00', '2026-03-22 13:00:00', 'wed'),
);
$multi = IARF_Cal_Worship_Series_Preview::preview($multi_params);
preview_assert(false === $multi['can_create'], 'a multi-link overlap must block creation');
preview_assert(1 === count($multi['conflicts']), 'only the public matching row may be reported');
preview_assert(801 === $multi['conflicts'][0]['event_id'], 'the public sun row must be the only conflict');
$multi_sql = $last_overlap_read($db->queries);
preview_assert(
    1 === preg_match("/AND \\(\\(r\\.entity_id = 7 AND r\\.offering_id = 'sun'\\) OR \\(r\\.entity_id = 7 AND r\\.offering_id = 'wed'\\)\\)/", $multi_sql),
    'the overlap read must group every link alternative inside one AND clause'
);
preview_assert(false === strpos((string) json_encode($multi), 'Secret'), 'restricted rows must not leak text');
foreach (array(802, 803, 804, 805, 806, 807) as $excluded_id) {
    preview_assert(false === strpos((string) json_encode($multi), '"event_id":' . $excluded_id), 'excluded rows must not be reported: ' . $excluded_id);
}

$db->conflict_rows = array(
    preview_event(900, '2026-03-22 08:00:00', '2026-03-22 09:00:00'),
    preview_event(901, '2026-03-22 10:00:00', '2026-03-22 11:00:00'),
    preview_event(902, '2026-03-22 09:00:00', '2026-03-22 09:00:00'),
    preview_event(903, '2026-03-22 09:30:00', '2026-03-22 09:30:00'),
    preview_event(904, '2026-03-22 10:00:00', '2026-03-22 10:00:00'),
);
$boundary = IARF_Cal_Worship_Series_Preview::preview(preview_params());
$boundary_ids = array_map(static function (array $item): int {
    return (int) $item['event_id'];
}, $boundary['conflicts']);
preview_assert(!in_array(900, $boundary_ids, true), 'an event ending at the preview start does not overlap');
preview_assert(!in_array(901, $boundary_ids, true), 'an event starting at the preview end does not overlap');
preview_assert(in_array(902, $boundary_ids, true), 'a zero-length event at the preview start collides');
preview_assert(in_array(903, $boundary_ids, true), 'a zero-length event inside the preview collides');
preview_assert(!in_array(904, $boundary_ids, true), 'a zero-length event at the preview end does not collide');

// --- Bounded read ----------------------------------------------------------
$db->series_rows = array();
$db->conflict_rows = array();
for ($i = 0; $i < 201; $i++) {
    $db->conflict_rows[] = preview_event(1000 + $i, '2026-03-22 09:30:00', '2026-03-22 10:30:00');
}
$row_bound = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $row_bound['can_create'], 'a truncated row scan must not allow creation');
preview_assert(true === $row_bound['conflict_check']['truncated'], 'the row bound must be declared');
preview_assert('incomplete' === $row_bound['conflict_check']['status'], 'a truncated row scan is incomplete');
preview_assert(200 === $row_bound['conflict_check']['scanned_events'], 'the row bound is applied before event counting');
preview_assert(20 === count($row_bound['conflicts']), 'the report bound still caps returned conflicts');
preview_assert(isset($row_bound['conflict_check']['message']) && false !== strpos((string) $row_bound['conflict_check']['message'], 'More existing dates'), 'a truncated check has its own message');

$db->conflict_rows = array();
for ($i = 0; $i < 21; $i++) {
    $db->conflict_rows[] = preview_event(1200 + $i, '2026-03-22 09:30:00', '2026-03-22 10:30:00');
}
$report_bound = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $report_bound['can_create'], 'a truncated report must not allow creation');
preview_assert(true === $report_bound['conflict_check']['truncated'], 'the report bound must be declared');
preview_assert('incomplete' === $report_bound['conflict_check']['status'], 'a truncated report is incomplete');
preview_assert(21 === $report_bound['conflict_check']['scanned_events'], 'all scanned events are counted before the report cap');
preview_assert(20 === count($report_bound['conflicts']), 'at most twenty conflicts are returned');

// --- Unrelated services in the period do not use up the row bound -----------
// 250 half-hour services on Monday to Saturday sit inside the series period but touch no Sunday
// occurrence. Only the clash on the first Sunday may be read and reported.
$db->conflict_rows = array();
$unrelated_base = strtotime('2026-03-23 00:00:00 UTC');
for ($i = 0; $i < 250; $i++) {
    $db->conflict_rows[] = preview_event(
        1500 + $i,
        gmdate('Y-m-d H:i:s', $unrelated_base + $i * 1800),
        gmdate('Y-m-d H:i:s', $unrelated_base + $i * 1800 + 1800)
    );
}
$db->conflict_rows[] = preview_event(1750, '2026-03-22 09:30:00', '2026-03-22 10:30:00');
$clash_only = IARF_Cal_Worship_Series_Preview::preview(preview_params());
preview_assert(false === $clash_only['can_create'], 'a real clash among unrelated services still blocks creation');
preview_assert('complete' === $clash_only['conflict_check']['status'], 'unrelated services do not make the check incomplete');
preview_assert(false === $clash_only['conflict_check']['truncated'], 'unrelated services do not reach the row bound');
preview_assert(array(1750) === array_map(static function ($conflict) {
    return $conflict['event_id'];
}, $clash_only['conflicts']), 'only the clashing event is reported');

// --- Public reuse point for the managed create path -------------------------
$db->series_rows = array();
$db->conflict_rows = array(preview_event(701, '2026-03-22 09:30:00', '2026-03-22 10:30:00'));
$reuse_plan = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'interval' => 1, 'byweekday' => array(7), 'count' => 3),
    '2026-03-22 10:00:00',
    '2026-03-22 11:00:00',
    new DateTimeZone('Europe/Berlin')
);
preview_assert(is_array($reuse_plan), 'the planner must be reusable directly');
$reuse_links = IARF_Cal_Worship_Query::validate_write_links(
    array(array('entity_id' => 7, 'offering_id' => 'sun')),
    5,
    array(
        'event_type'   => 'single',
        'is_recurring' => true,
        'has_sessions' => false,
        'start_date'   => '2026-03-22 10:00:00',
        'mode'         => 'create',
    )
);
preview_assert(is_array($reuse_links), 'the create path can validate links before checking overlaps');
$reuse = IARF_Cal_Worship_Series_Preview::check_overlaps($reuse_plan['occurrences'], $reuse_links, 5);
preview_assert(is_array($reuse), 'check_overlaps must be callable with prevalidated inputs');
preview_assert(array('items', 'can_create', 'check') === array_keys($reuse), 'the public helper shape must stay stable');
preview_assert(false === $reuse['can_create'] && 701 === $reuse['items'][0]['event_id'], 'the public helper must find the same exact/overlapping rows');

// The restore path may exclude exactly the one retained row it is about to
// publish again. Every other row still blocks, and the default call is
// unchanged.
$self_excluded = IARF_Cal_Worship_Series_Preview::check_overlaps($reuse_plan['occurrences'], $reuse_links, 5, 701);
preview_assert(is_array($self_excluded), 'check_overlaps must accept one excluded event ID');
preview_assert(true === $self_excluded['can_create'] && array() === $self_excluded['items'], 'the excluded row must not report itself');
preview_assert('complete' === $self_excluded['check']['status'], 'an excluded self-row must not make the check incomplete');
$db->conflict_rows[] = preview_event(702, '2026-03-22 09:30:00', '2026-03-22 10:30:00');
$other_blocks = IARF_Cal_Worship_Series_Preview::check_overlaps($reuse_plan['occurrences'], $reuse_links, 5, 701);
preview_assert(false === $other_blocks['can_create'], 'an exclusion must not hide another conflicting row');
preview_assert(702 === $other_blocks['items'][0]['event_id'], 'the exclusion must leave the other row reported');
preview_assert(1 === count($other_blocks['items']), 'the exclusion must remove exactly the named row');
$db->conflict_rows = array();

// --- Route registration and permissions ------------------------------------
$controller = new IARF_Cal_REST_Worship_Series_Preview_Controller();
preview_assert(!empty($GLOBALS['preview_added_actions']), 'the controller must hook rest_api_init');
$controller->register_routes();
preview_assert(1 === count($GLOBALS['preview_routes']), 'the preview controller must register exactly one route');
$route = $GLOBALS['preview_routes'][0];
preview_assert('iarf-cal/v1' === $route['namespace'], 'the route must use the Calendar namespace');
preview_assert('/worship-series-preview' === $route['route'], 'the route path must be /worship-series-preview');
preview_assert('POST' === $route['args'][0]['methods'], 'the preview must be POST only');
preview_assert(array('start_date', 'end_date', 'event_timezone', 'worship_recurrence_rule', 'worship_links') === array_keys($route['args'][0]['args']), 'the registered arguments must stay closed and ordered');
preview_assert(true === $route['args'][0]['args']['start_date']['required'], 'start_date is required');
preview_assert(true === $route['args'][0]['args']['end_date']['required'], 'end_date is required');
preview_assert(true === $route['args'][0]['args']['event_timezone']['required'], 'event_timezone is required');
preview_assert(1 === $route['args'][0]['args']['worship_links']['minItems'] && 20 === $route['args'][0]['args']['worship_links']['maxItems'], 'links are bounded');
preview_assert(false === $route['args'][0]['args']['worship_recurrence_rule']['additionalProperties'], 'the recurrence rule is closed');

$zone_validator = $route['args'][0]['args']['event_timezone']['validate_callback'];
preview_assert(true === $zone_validator('Europe/Berlin'), 'the route must accept a real IANA zone');
preview_assert(is_wp_error($zone_validator('Mars/Olympus')), 'the route must refuse a non-IANA zone');

$links_validator = $route['args'][0]['args']['worship_links']['validate_callback'];
preview_assert(true === $links_validator(array(array('entity_id' => 7, 'offering_id' => 'sun'))), 'the route must reuse link validation for a valid link');
preview_assert(is_wp_error($links_validator(array(array('entity_id' => 0, 'offering_id' => 'sun')))), 'the route must reuse link validation for a bad entity');
preview_assert(is_wp_error($links_validator(array(array('entity_id' => 7, 'offering_id' => 'sun', 'title' => 'unexpected')))), 'the route must reuse link validation for an unknown field');

$permission = $route['args'][0]['permission_callback'];
$GLOBALS['preview_logged_in'] = false;
$GLOBALS['preview_edit_posts'] = true;
preview_assert(401 === preview_error_status($permission()), 'a signed-out request must be refused');
$GLOBALS['preview_logged_in'] = true;
$GLOBALS['preview_edit_posts'] = false;
preview_assert(403 === preview_error_status($permission()), 'a logged-in non-editor must be refused');
$GLOBALS['preview_edit_posts'] = true;
preview_assert(true === $permission(), 'a logged-in editor may preview');

// --- Endpoint callback -----------------------------------------------------
$db->conflict_rows = array();
$request = new WP_REST_Request(preview_params());
$response = $controller->preview_item($request);
preview_assert($response instanceof WP_REST_Response, 'the endpoint must return a REST response');
preview_assert(200 === $response->get_status(), 'a valid preview must answer 200');
preview_assert(isset($response->headers['Cache-Control']) && false !== strpos($response->headers['Cache-Control'], 'no-store'), 'the preview must never be cached');
$data = $response->get_data();
preview_assert(array('rule', 'count', 'occurrences', 'conflicts', 'can_create', 'conflict_check') === array_keys($data), 'the response must expose only the documented preview fields');
preview_assert(true === $data['can_create'], 'the endpoint must pass through the preview decision');

// --- No mutation, no side effects -----------------------------------------
preview_assert(0 === $db->writes, 'the preview must never write to the database');
preview_assert(array() === $GLOBALS['preview_done_actions'], 'the preview must not dispatch actions');

echo "Worship Calendar series preview contract passed.\n";
