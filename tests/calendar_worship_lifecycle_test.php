<?php
/**
 * Bounded lifecycle regressions for keyed worship series and occurrence patches.
 *
 * This is a focused, database-shaped harness: it loads the real Calendar
 * database, transaction-control, worship relation/query, planner, managed
 * series storage and controller code against a stateful in-memory SQL adapter.
 * It covers canonical and legacy series planning, atomic create and metadata
 * commit, rollback proofs, replay and identity fences, fail-closed managed
 * mutations, edit-context flags, lock lookup failures and the explicit
 * recurrence_scope=occurrence patch, plus the restore-only revision control
 * and the reviewed baseline metadata preserved by cancel and restore.
 *
 * @package IARF_Network
 */

declare(strict_types=1);
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
        $datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
        if ( false === $datetime ) return gmdate( $format, 0 );
        $datetime->setTimezone( new DateTimeZone( 'Europe/Warsaw' ) );
        return $datetime->format( $format );
    }
}

define('ABSPATH', __DIR__ . '/');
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
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function __($text, $domain = null) { return $text; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
function sanitize_title($value) { return strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', (string) $value), '-')); }
function wp_json_encode($value) { return json_encode($value); }
function wp_kses_post($value) { return (string) $value; }
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function rest_sanitize_boolean($value) { return filter_var($value, FILTER_VALIDATE_BOOLEAN); }
function current_user_can($capability) { return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && !empty($GLOBALS['lc_can_edit']); }
function user_can($user_id, $capability) { return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && 31 === (int) $user_id && !empty($GLOBALS['lc_can_edit']); }
function get_current_user_id() { return 31; }
function is_user_logged_in() { return true; }
function get_option($key, $default = false) { return $GLOBALS['lc_options'][$key] ?? $default; }
function absint($value) { return abs((int) $value); }
function wp_trim_words($text, $num_words = 55) { return (string) $text; }
function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim((string) $path, '/'); }
function rest_authorization_required_code() { return 401; }
function wp_update_post($post_data, $wp_error = false) {
    $post_id = (int) ($post_data['ID'] ?? 0);
    if (isset($GLOBALS['lc_posts'][$post_id])) {
        $GLOBALS['lc_posts'][$post_id]->post_name = (string) ($post_data['post_name'] ?? '');
        $GLOBALS['lc_posts'][$post_id]->post_title = (string) ($post_data['post_title'] ?? '');
        return $post_id;
    }
    return $wp_error ? new WP_Error('test_post_missing', 'post missing') : 0;
}
function wp_insert_post($post_data, $wp_error = false) {
    static $next = 900;
    ++$next;
    $GLOBALS['lc_sequence'][] = 'shadow';
    $GLOBALS['lc_posts'][$next] = (object) array(
        'ID' => $next,
        'post_name' => (string) ($post_data['post_name'] ?? ''),
        'post_title' => (string) ($post_data['post_title'] ?? ''),
    );
    $GLOBALS['lc_shadow_posts'][] = $next;
    return $next;
}
function get_post($post_id) { return $GLOBALS['lc_posts'][(int) $post_id] ?? null; }
function set_post_thumbnail($post_id, $attachment_id) { return true; }
function delete_post_thumbnail($post_id) { return true; }
function wp_delete_post($post_id, $force_delete = false) {
    unset($GLOBALS['lc_posts'][(int) $post_id]);
    return true;
}
function do_action($hook, ...$args) { $GLOBALS['lc_hooks'][] = $hook; $GLOBALS['lc_hook_args'][] = array_merge(array($hook), $args); $GLOBALS['lc_sequence'][] = 'hook:' . $hook; }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function apply_filters($hook, $value, ...$args) { return 'iarf_cal_worship_source' === $hook ? ($GLOBALS['lc_worship_source'] ?? $value) : $value; }
function iarf_cal_bump_public_cache_version() { $GLOBALS['lc_cache_bumps']++; $GLOBALS['lc_sequence'][] = 'cache'; return true; }
function iarf_cal_register_event_image_source($event, $reason = 'event_saved') { return true; }

if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller { protected $schema = null; }
}
if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response {
        public $data;
        public $status;
        public function __construct($data = null, $status = 200) { $this->data = $data; $this->status = (int) $status; }
        public function set_status($status) { $this->status = (int) $status; }
        public function get_status() { return $this->status; }
        public function get_data() { return $this->data; }
        public function set_data($data) { $this->data = $data; }
        public function add_links($links) { return true; }
    }
}
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request {}
}

class Lifecycle_Request extends WP_REST_Request implements ArrayAccess {
    private $params;
    private $json;
    public function __construct($params, $json = null) { $this->params = (array) $params; $this->json = $json; }
    public function get_params() { return $this->params; }
    public function get_param($key) { return $this->params[$key] ?? null; }
    public function get_json_params() { return is_array($this->json) ? $this->json : null; }
    public function offsetExists($offset): bool { return array_key_exists($offset, $this->params); }
    public function offsetGet($offset): mixed { return $this->params[$offset] ?? null; }
    public function offsetSet($offset, $value): void { $this->params[$offset] = $value; }
    public function offsetUnset($offset): void { unset($this->params[$offset]); }
}

class IARF_Cal_Helpers {
    public static function forget_event_announcements($event_id) {
        unset($event_id);
    }
    public static function prepare_event_for_display($event) {
        if (is_object($event)) { $event->event_url = 'https://example.test/calendar/' . (int) $event->id; }
        return $event;
    }
    public static function send_rejection_notification($event, $reason) {
        $GLOBALS['lc_rejection_notifications'] = (int) ($GLOBALS['lc_rejection_notifications'] ?? 0) + 1;
        return true;
    }
}
class IARF_Cal_Protected_Media {
    public static function sync_event($event) { return true; }
    public static function picture_error_for_event($event): string { return ''; }
    public static function release_unused_pictures($attachment_ids) { unset($attachment_ids); }
    public static function apply_event_save($event, $picture_changed = true) { unset($picture_changed); return self::sync_event($event); }
}

final class IARF_Request_Idempotency_Claim {
    public function __construct(
        private int $id,
        private bool $fresh,
        private ?array $response = null,
        private int $status = 200,
        private string $token = ''
    ) {}
    public function id() { return $this->id; }
    public function is_fresh() { return $this->fresh; }
    public function response() { return $this->response; }
    public function status() { return $this->status; }
    public function token() { return $this->token; }
    public function is_checkpoint() { return false; }
    public function is_recovery() { return false; }
}

final class IARF_Request_Idempotency_Store {
    /** @var array<string,array<string,mixed>> */
    public static array $rows = array();
    public static array $calls = array();
    public static bool $fail_release = false;
    private static int $next_id = 1;

    public static function reset(): void { self::$rows = array(); self::$calls = array(); self::$fail_release = false; self::$next_id = 1; }
    public static function key_from_request($request, array $params = []) {
        return (string) ($params['idempotency_key'] ?? '');
    }
    public function claim($actor_id, $operation, $key, array $payload) {
        $k = $operation . '|' . $key;
        self::$calls[] = 'claim';
        if (!isset(self::$rows[$k])) {
            $token = 'token-' . self::$next_id;
            self::$rows[$k] = array('id' => self::$next_id++, 'state' => 'processing', 'token' => $token, 'response' => null, 'status' => 200);
            return new IARF_Request_Idempotency_Claim(self::$rows[$k]['id'], true, null, 200, $token);
        }
        $row = self::$rows[$k];
        if ('completed' === $row['state']) {
            return new IARF_Request_Idempotency_Claim($row['id'], false, $row['response'], $row['status'], $row['token']);
        }
        if ('ambiguous' === $row['state']) {
            return new WP_Error('idempotency_recovery_required', 'Recovery required.', array('status' => 409, 'retryable' => false));
        }
        return new WP_Error('idempotency_in_progress', 'In progress.', array('status' => 409, 'retryable' => true));
    }
    public function complete(IARF_Request_Idempotency_Claim $claim, array $response, $http_status = 200) {
        foreach (self::$rows as $k => $row) {
            if ($row['id'] === $claim->id() && $row['token'] === $claim->token()) {
                self::$rows[$k]['state'] = 'completed';
                self::$rows[$k]['response'] = $response;
                self::$rows[$k]['status'] = (int) $http_status;
                return true;
            }
        }
        return false;
    }
    public function release_without_effects(IARF_Request_Idempotency_Claim $claim) {
        if (self::$fail_release) { return false; }
        foreach (self::$rows as $k => $row) {
            if ($row['id'] === $claim->id() && $row['token'] === $claim->token()) {
                unset(self::$rows[$k]);
                return true;
            }
        }
        return false;
    }
    public function mark_ambiguous(IARF_Request_Idempotency_Claim $claim) {
        foreach (self::$rows as $k => $row) {
            if ($row['id'] === $claim->id() && $row['token'] === $claim->token()) {
                self::$rows[$k]['state'] = 'ambiguous';
                return true;
            }
        }
        return false;
    }
    public function replay(IARF_Request_Idempotency_Claim $claim) {
        $response = is_array($claim->response()) ? $claim->response() : array();
        $response['idempotency_replay'] = true;
        $response['replayed'] = true;
        return $response;
    }
}

function lc_event_row($id, $overrides = array()) {
    return array_merge(array(
        'id' => (int) $id,
        'title' => 'Event',
        'description' => 'Description',
        'image_id' => 0,
        'image_url' => '',
        'image_position' => 'center center',
        'video_id' => 0,
        'video_url' => '',
        'video_type' => null,
        'working_group_id' => 0,
        'organiser_type' => 'community',
        'organiser_detail' => '',
        'organisers' => '',
        'contributors' => null,
        'source_type' => '',
        'source_id' => 0,
        'source_sub_id' => 0,
        'source_revision' => null,
        'category_id' => 5,
        'created_by' => 31,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
        'status' => 'approved',
        'slug' => 'event-' . (int) $id,
        'wp_post_id' => 0,
        'event_timezone' => 'Europe/Berlin',
        'all_day' => 0,
        'highlighted' => 0,
        'login_not_required' => 0,
        'requires_registration' => 0,
        'registration_link' => null,
        'registration_deadline' => null,
        'use_override_link' => 0,
        'override_link' => null,
        'parent_id' => 0,
        'event_type' => 'single',
        'content_language' => null,
        'recurrence_id' => null,
        'recurrence_type' => null,
        'recurrence_end_type' => null,
        'recurrence_end_date' => null,
        'recurrence_occurrences' => null,
        'group_reminder_choice' => null,
        'allowed_users' => null,
        'location_type' => 'online',
        'location_detail' => '',
        'online_link' => 'https://example.test/live',
        'online_link_pending' => 0,
        'country' => '',
        'read_more_link' => '',
        'course_link' => null,
        'contact_person' => '',
        'contact_user_id' => null,
        'start_date' => '2026-03-22 09:00:00',
        'end_date' => '2026-03-22 10:00:00',
    ), $overrides);
}

final class Lifecycle_DB_Adapter {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public bool $in_transaction = false;
    public bool $suppressed = false;
    public array $tables = array();
    public array $control_calls = array();
    public array $write_log = array();
    public array $lock_calls = array();
    public array $engine_overrides = array();
    public array $link_insert_transaction_state = array();
    public string $fail_insert_table = '';
    public int $fail_insert_at = 0;
    public array $insert_counts = array();
    public string $commit_mode = '';
    public bool $ambiguous_drops_header = false;
    public bool $fail_begin = false;
    public bool $fail_rollback = false;
    public bool $fail_event_update = false;
    public bool $fail_series_update = false;
    public bool $drop_series_planned = false;
    public bool $recurrence_lookup_error = false;
    public bool $fail_series_rows_lookup = false;
    public bool $fail_overlap_check = false;
    public int $lock_result = 1;
    public bool $fail_series_links_lookup = false;
    public bool $throw_on_event_read = false;
    public bool $throw_on_series_read = false;
    public bool $change_recurrence_on_second_read = false;
    public int $recurrence_reads = 0;
    private ?string $snapshot = null;
    private int $last_mysql_code = 0;

    public function __construct() {
        $this->tables = array(
            'wp_iarf_cal_events' => array(),
            'wp_iarf_cal_tags' => array(),
            'wp_iarf_cal_event_tags' => array(),
            'wp_iarf_cal_categories' => array(
                array('id' => 5, 'category_name' => 'Service'),
            ),
            'wp_iarf_cal_worship_links' => array(),
            'wp_iarf_cal_worship_series' => array(),
        );
    }

    public function reset_failures(): void {
        $this->fail_insert_table = '';
        $this->fail_insert_at = 0;
        $this->insert_counts = array();
        $this->commit_mode = '';
        $this->ambiguous_drops_header = false;
        $this->fail_begin = false;
        $this->fail_rollback = false;
        $this->fail_event_update = false;
        $this->fail_series_update = false;
        $this->drop_series_planned = false;
        $this->recurrence_lookup_error = false;
        $this->fail_series_rows_lookup = false;
        $this->fail_overlap_check = false;
        $this->lock_result = 1;
        $this->fail_series_links_lookup = false;
        $this->throw_on_event_read = false;
        $this->throw_on_series_read = false;
        $this->change_recurrence_on_second_read = false;
        $this->recurrence_reads = 0;
        $this->control_calls = array();
        $this->write_log = array();
        $this->link_insert_transaction_state = array();
    }

    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) { $args = $args[0]; }
        $index = 0;
        return preg_replace_callback('/%([idsf])/i', function ($m) use (&$index, $args) {
            $value = $args[$index++] ?? null;
            $type = strtolower($m[1]);
            if ('i' === $type) { return '`' . str_replace('`', '``', (string) $value) . '`'; }
            if ('d' === $type) { return (string) (int) $value; }
            if ('f' === $type) { return (string) (float) $value; }
            return "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), (string) $value) . "'";
        }, $query);
    }

    public function suppress_errors($suppress = true) { $previous = $this->suppressed; $this->suppressed = (bool) $suppress; return $previous; }

    public function get_var($query) {
        $this->last_error = '';
        $this->last_mysql_code = 0;
        if (false !== strpos($query, '@@session.autocommit')) { return 1; }
        if (false !== strpos($query, 'GET_LOCK')) {
            $name = '';
            if (preg_match("/GET_LOCK\\('([^']*)'/", $query, $lock_match)) {
                $name = stripslashes($lock_match[1]);
            }
            $this->lock_calls[] = 'acquire:' . $name;
            return $this->lock_result;
        }
        if (false !== strpos($query, 'RELEASE_LOCK')) {
            $name = '';
            if (preg_match("/RELEASE_LOCK\\('([^']*)'/", $query, $lock_match)) {
                $name = stripslashes($lock_match[1]);
            }
            $this->lock_calls[] = 'release:' . $name;
            return 1;
        }
        if (false !== strpos($query, 'INNER JOIN') && false !== strpos($query, 'recurrence_id')) {
            if ($this->fail_series_links_lookup) {
                $this->last_error = 'Injected series link lookup failure.';
                return false;
            }
            $this->last_error = '';
            if (!preg_match('/recurrence_id\s*=\s*\'([^\']*)\'/i', $query, $m)) {
                return null;
            }
            $series = stripslashes($m[1]);
            $event_series = array();
            foreach ($this->tables['wp_iarf_cal_events'] as $event_row) {
                $event_series[(int) $event_row['id']] = (string) ($event_row['recurrence_id'] ?? '');
            }
            foreach ($this->tables['wp_iarf_cal_worship_links'] as $link_row) {
                if (($event_series[(int) $link_row['event_id']] ?? '') === $series) {
                    return '1';
                }
            }
            return null;
        }
        if (preg_match('/SHOW\s+TABLES\s+LIKE\s+\'(.*)\'/i', $query, $m)) {
            $table = stripslashes($m[1]);
            return array_key_exists($table, $this->tables) ? $table : null;
        }
        if (preg_match('/SELECT\s+recurrence_id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m)) {
            ++$this->recurrence_reads;
            if ($this->recurrence_lookup_error) {
                $this->last_error = 'Injected recurrence lookup failure.';
                return false;
            }
            $row = $this->find_row('wp_iarf_cal_events', 'id', (int) $m[1]);
            if ($this->change_recurrence_on_second_read && $this->recurrence_reads > 1) {
                return 'rec-changed';
            }
            return $row ? $row['recurrence_id'] : null;
        }
        if (preg_match('/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_categories`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m)) {
            $row = $this->find_row('wp_iarf_cal_categories', 'id', (int) $m[1]);
            return $row ? $row['id'] : null;
        }
        if (preg_match('/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_tags`?\s+WHERE\s+tag_name/i', $query)) { return null; }
        if (preg_match('/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+slug/i', $query)) { return null; }
        // Unverified-store row probe (IARF_Cal_Worship_Series_Storage::find_for_series()).
        if (preg_match('/SELECT\s+1\s+FROM\s+`?wp_iarf_cal_worship_series`?\s+WHERE\s+recurrence_id\s*=\s*\'([^\']*)\'/i', $query, $m)) {
            if ($this->throw_on_series_read) {
                throw new RuntimeException('Injected series read exception.');
            }
            if (!array_key_exists('wp_iarf_cal_worship_series', $this->tables)) {
                $this->last_error = "Table 'wp_iarf_cal_worship_series' doesn't exist";
                return null;
            }
            return isset($this->tables['wp_iarf_cal_worship_series'][stripslashes($m[1])]) ? '1' : null;
        }
        return null;
    }

    public function get_row($query, $output = null) {
        if (false !== stripos($query, 'SHOW ERRORS LIMIT 1')) {
            $code = $this->last_mysql_code;
            $this->last_error = '';
            return $this->format_row(array('Code' => $code), $output);
        }
        $this->last_error = '';
        $this->last_mysql_code = 0;
        if (preg_match('/SELECT\s+\*\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m)) {
            if ($this->throw_on_event_read) {
                throw new RuntimeException('Injected event read exception.');
            }
            $row = $this->find_row('wp_iarf_cal_events', 'id', (int) $m[1]);
            return $row ? $this->format_row($row, $output) : null;
        }
        if (preg_match('/SELECT\s+event_type\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m)) {
            $row = $this->find_row('wp_iarf_cal_events', 'id', (int) $m[1]);
            return $row ? $this->format_row(array('event_type' => $row['event_type']), $output) : null;
        }
        if (preg_match('/SELECT\s+\*\s+FROM\s+`?wp_iarf_cal_notifications`?\s+WHERE\s+id\s*=\s*(\d+)/i', $query, $m)) { return null; }
        if (preg_match('/SELECT\s+recurrence_id,\s*schedule_json,\s*slots_json,\s*revision,\s*created_at,\s*updated_at\s+FROM\s+`?wp_iarf_cal_worship_series`?\s+WHERE\s+recurrence_id\s*=\s*\'([^\']*)\'/i', $query, $m)) {
            if ($this->throw_on_series_read) {
                throw new RuntimeException('Injected series read exception.');
            }
            return $this->tables['wp_iarf_cal_worship_series'][stripslashes($m[1])] ?? null;
        }
        return null;
    }

    public function get_results($query, $output = null) {
        $this->last_error = '';
        $this->last_mysql_code = 0;
        if (false !== strpos($query, 'information_schema.TABLES')) {
            preg_match_all("/'([^']+)'/", $query, $m);
            $rows = array();
            foreach ($m[1] as $table) {
                if (!array_key_exists($table, $this->tables) || 'missing' === ($this->engine_overrides[$table] ?? '')) { continue; }
                $rows[] = array('TABLE_NAME' => $table, 'ENGINE' => $this->engine_overrides[$table] ?? 'InnoDB');
            }
            return $rows;
        }
        // Faithful double of IARF_Cal_Worship_Series_Preview::check_overlaps():
        // read approved public single worship events joined to the requested
        // (entity_id, offering_id) tuples within the bounded time window.
        if (false !== strpos($query, 'INNER JOIN') && false !== strpos($query, 'r.entity_id =') && false !== strpos($query, 'e.start_date')) {
            if ($this->fail_overlap_check) {
                $this->last_error = 'Injected overlap read failure.';
                return false;
            }
            if (!preg_match('/e\.category_id = (\d+)/', $query, $category_match)) {
                $this->last_error = 'Unrecognised overlap query.';
                return false;
            }
            $category_id = (int) $category_match[1];
            $tuples = array();
            preg_match_all("/r\\.entity_id = (\\d+) AND r\\.offering_id = '((?:[^'\\\\]|\\\\.)*)'/", $query, $tuple_matches, PREG_SET_ORDER);
            foreach ($tuple_matches as $tuple) {
                $tuples[(int) $tuple[1] . ':' . stripslashes($tuple[2])] = array(
                    'entity_id' => (int) $tuple[1],
                    'offering_id' => stripslashes($tuple[2]),
                );
            }
            if (!$tuples) {
                return array();
            }
            preg_match_all("/'(\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2})'/", $query, $date_matches);
            $bounds = $date_matches[1] ?? array();
            $earliest = $bounds ? min($bounds) : null;
            $latest = $bounds ? max($bounds) : null;
            $excluded_id = preg_match('/AND e\\.id <> (\\d+)/', $query, $excluded_match) ? (int) $excluded_match[1] : 0;
            $rows = array();
            foreach ($this->tables['wp_iarf_cal_events'] as $event) {
                if ($excluded_id > 0 && (int) $event['id'] === $excluded_id) { continue; }
                if ((int) $event['category_id'] !== $category_id) { continue; }
                $native_status = (string) $event['status'];
                $native_series = trim((string) ($event['recurrence_id'] ?? ''));
                if ('approved' !== $native_status && !('trash' === $native_status && '' !== $native_series)) { continue; }
                if ('' !== (string) ($event['allowed_users'] ?? '')) { continue; }
                if ((int) ($event['working_group_id'] ?? 0) > 0) { continue; }
                if (!in_array((string) ($event['event_type'] ?? ''), array('', 'single'), true)) { continue; }
                if (!empty($event['all_day'])) { continue; }
                $start = (string) ($event['start_date'] ?? '');
                $end = (string) ($event['end_date'] ?? $start);
                if ('' === $start) { continue; }
                if (null !== $earliest && strcmp($end, $earliest) < 0) { continue; }
                if (null !== $latest && strcmp($start, $latest) > 0) { continue; }
                foreach ($this->tables['wp_iarf_cal_worship_links'] as $link) {
                    if ((int) $link['event_id'] !== (int) $event['id']) { continue; }
                    $key = (int) $link['entity_id'] . ':' . (string) $link['offering_id'];
                    if (!isset($tuples[$key])) { continue; }
                    $rows[] = array(
                        'id' => (int) $event['id'],
                        'start_date' => $start,
                        'end_date' => $end,
                        'recurrence_id' => $event['recurrence_id'] ?? null,
                        'status' => $native_status,
                        'entity_id' => (int) $link['entity_id'],
                        'offering_id' => (string) $link['offering_id'],
                    );
                }
            }
            usort($rows, static function ($a, $b) {
                return array($a['start_date'], $a['id'], $a['entity_id'], $a['offering_id']) <=> array($b['start_date'], $b['id'], $b['entity_id'], $b['offering_id']);
            });
            return $this->format_rows(array_slice($rows, 0, 201), $output);
        }
        if (preg_match('/SELECT\s+event_id,\s*entity_id,\s*offering_id,\s*language_codes\s+FROM\s+`?wp_iarf_cal_worship_links`?\s+WHERE\s+event_id\s+IN\s*\(([^)]+)\)/i', $query, $m)) {
            $ids = array_map('intval', array_map('trim', explode(',', $m[1])));
            $rows = array();
            foreach ($this->tables['wp_iarf_cal_worship_links'] as $row) {
                if (in_array((int) $row['event_id'], $ids, true)) { $rows[] = $row; }
            }
            usort($rows, static function ($a, $b) {
                return array((int) $a['event_id'], (int) $a['entity_id'], (string) $a['offering_id']) <=> array((int) $b['event_id'], (int) $b['entity_id'], (string) $b['offering_id']);
            });
            return $this->format_rows($rows, $output);
        }
        if (false !== strpos($query, 'wp_iarf_cal_categories')) { return $this->format_rows($this->tables['wp_iarf_cal_categories'], $output); }
        if (preg_match('/SELECT\s+\*\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+parent_id\s*=\s*(\d+)/i', $query, $m)) {
            $rows = array_values(array_filter($this->tables['wp_iarf_cal_events'], static fn($row) => (int) $row['parent_id'] === (int) $m[1]));
            return $this->format_rows($rows, $output);
        }
        if (false !== strpos($query, 'wp_iarf_cal_notifications')) { return array(); }
        return array();
    }

    public function get_col($query) {
        if (preg_match('/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+recurrence_id\s*=\s*\'(.*)\'\s+ORDER\s+BY\s+start_date/i', $query, $m)) {
            $this->last_error = '';
            if ($this->fail_series_rows_lookup) {
                $this->last_error = 'Injected series rows read failure.';
                return false;
            }
            $id = stripslashes($m[1]);
            $rows = array_values(array_filter($this->tables['wp_iarf_cal_events'], static fn($row) => (string) ($row['recurrence_id'] ?? '') === $id));
            usort($rows, static function ($a, $b) {
                return array((string) $a['start_date'], (int) $a['id']) <=> array((string) $b['start_date'], (int) $b['id']);
            });
            return array_map(static fn($row) => $row['id'], $rows);
        }
        if (preg_match('/SELECT\s+id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+parent_id/i', $query)) {
            return array_map(static fn($row) => $row['id'], $this->tables['wp_iarf_cal_events']);
        }
        // Whole-series delete reads its IDs without an order.
        if (preg_match('/^SELECT\s+id\s+FROM\s+`?wp_iarf_cal_events`?\s+WHERE\s+recurrence_id\s*=\s*\'([^\']*)\'\s*$/i', trim($query), $m)) {
            $this->last_error = '';
            $id = stripslashes($m[1]);
            $rows = array_filter($this->tables['wp_iarf_cal_events'], static fn($row) => (string) ($row['recurrence_id'] ?? '') === $id);
            return array_values(array_map(static fn($row) => $row['id'], $rows));
        }
        $rows = $this->get_results($query, ARRAY_A);
        return array_map(static fn($row) => reset($row), $rows);
    }

    public function query($query) {
        $this->last_error = '';
        $this->last_mysql_code = 0;
        $statement = strtoupper(trim($query));
        if ('START TRANSACTION' === $statement) {
            $this->control_calls[] = 'START';
            $GLOBALS['lc_sequence'][] = 'start';
            if ($this->fail_begin) { return $this->fail_query('Injected start failure.', 1213); }
            $this->snapshot = serialize($this->tables);
            $this->in_transaction = true;
            return 0;
        }
        if ('COMMIT AND NO CHAIN NO RELEASE' === $statement) {
            $this->control_calls[] = 'COMMIT';
            $GLOBALS['lc_sequence'][] = 'commit';
            if ('ambiguous' === $this->commit_mode) {
                $this->in_transaction = false;
                $this->snapshot = null;
                if ($this->ambiguous_drops_header) {
                    $this->tables['wp_iarf_cal_worship_series'] = array();
                }
                return $this->fail_query('Commit outcome is ambiguous.', 2013);
            }
            if ('fail_active' === $this->commit_mode) { return $this->fail_query('Injected commit failure.', 1213); }
            $this->in_transaction = false;
            $this->snapshot = null;
            return 0;
        }
        if ('ROLLBACK AND NO CHAIN NO RELEASE' === $statement) {
            $this->control_calls[] = 'ROLLBACK';
            $GLOBALS['lc_sequence'][] = 'rollback';
            if ($this->fail_rollback) { return $this->fail_query('Injected rollback failure.', 1213); }
            if (null !== $this->snapshot) { $this->tables = unserialize($this->snapshot, array('allowed_classes' => false)); }
            $this->in_transaction = false;
            $this->snapshot = null;
            return 0;
        }
        if (preg_match('/^SAVEPOINT\s+/i', $query)) { return 0; }
        if (preg_match('/^RELEASE\s+SAVEPOINT\s+/i', $query)) {
            if (!$this->in_transaction) { return $this->fail_query('Unknown savepoint.', 1305); }
            return 0;
        }
        if (preg_match('/^DELETE\s+FROM\s+`?([a-zA-Z0-9_]+)`?\s+WHERE\s+([a-zA-Z0-9_]+)\s+IN\s*\(([^)]+)\)/i', trim($query), $m)) {
            $table = $m[1];
            $field = $m[2];
            $ids = array_map('intval', explode(',', $m[3]));
            $before = count($this->tables[$table] ?? array());
            $this->tables[$table] = array_values(array_filter($this->tables[$table] ?? array(), static fn($row) => !in_array((int) ($row[$field] ?? 0), $ids, true)));
            return $before - count($this->tables[$table]);
        }
        return 0;
    }

    public function insert($table, $data, $format = null) {
        $this->last_error = '';
        $this->last_mysql_code = 0;
        $this->write_log[] = array('insert', $table, $data);
        $this->insert_counts[$table] = ($this->insert_counts[$table] ?? 0) + 1;
        if ($this->fail_insert_table === $table && $this->insert_counts[$table] >= $this->fail_insert_at) {
            return $this->fail_query('Injected insert failure on ' . $table . '.', 1062);
        }
        if ('wp_iarf_cal_events' === $table) {
            $id = $this->next_id($table);
            $row = lc_event_row($id, $data);
            $row['id'] = $id;
            $this->tables[$table][] = $row;
            $this->insert_id = $id;
            return 1;
        }
        if ('wp_iarf_cal_worship_links' === $table) {
            $this->link_insert_transaction_state[] = $this->in_transaction;
            $this->tables[$table][] = array(
                'event_id' => (int) ($data['event_id'] ?? 0),
                'entity_id' => (int) ($data['entity_id'] ?? 0),
                'offering_id' => (string) ($data['offering_id'] ?? ''),
                'language_codes' => $data['language_codes'] ?? null,
            );
            $this->insert_id = 0;
            return 1;
        }
        if ('wp_iarf_cal_tags' === $table) {
            $id = $this->next_id($table);
            $this->tables[$table][] = array('id' => $id, 'tag_name' => (string) ($data['tag_name'] ?? ''));
            $this->insert_id = $id;
            return 1;
        }
        if ('wp_iarf_cal_worship_series' === $table) {
            $id = (string) ($data['recurrence_id'] ?? '');
            if (isset($this->tables[$table][$id])) {
                $this->last_error = "Duplicate entry '{$id}' for key 'PRIMARY'";
                return false;
            }
            $this->tables[$table][$id] = $data;
            $this->insert_id = 1;
            return 1;
        }
        $this->tables[$table][] = $data;
        $this->insert_id = 0;
        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null) {
        $this->last_error = '';
        $this->last_mysql_code = 0;
        $this->write_log[] = array('update', $table, $where, $data);
        if ('wp_iarf_cal_events' === $table && $this->fail_event_update) {
            $this->fail_event_update = false;
            return $this->fail_query('Injected event update failure.', 1213);
        }
        if ('wp_iarf_cal_worship_series' === $table && $this->fail_series_update) {
            $this->fail_series_update = false;
            return $this->fail_query('Injected series update failure.', 1213);
        }
        if ('wp_iarf_cal_worship_series' === $table && $this->drop_series_planned && isset($data['slots_json'])) {
            // Simulates one storage write that rewrites the slot list but loses
            // the optional planned-time pair. The storage read-back checks only
            // the revision and marker, so the transition verification is the
            // last fence that can notice the drift.
            $slots = json_decode((string) $data['slots_json'], true);
            if (is_array($slots)) {
                foreach ($slots as $slot_index => $slot) {
                    unset($slots[$slot_index]['planned_start_utc'], $slots[$slot_index]['planned_end_utc']);
                }
                $data['slots_json'] = json_encode($slots);
            }
        }
        if (!isset($this->tables[$table])) { return 0; }
        $count = 0;
        foreach ($this->tables[$table] as &$row) {
            if (!$this->matches($row, $where)) { continue; }
            foreach ($data as $field => $value) { $row[$field] = $value; }
            ++$count;
        }
        unset($row);
        return $count;
    }

    public function delete($table, $where, $where_format = null) {
        $this->last_error = '';
        $this->last_mysql_code = 0;
        $this->write_log[] = array('delete', $table, $where);
        $before = count($this->tables[$table] ?? array());
        $this->tables[$table] = array_values(array_filter($this->tables[$table] ?? array(), fn($row) => !$this->matches($row, $where)));
        return $before - count($this->tables[$table]);
    }

    public function find_test_event($id) { return $this->find_row('wp_iarf_cal_events', 'id', (int) $id); }
    public function table_rows($table) { return $this->tables[$table] ?? array(); }

    private function find_row($table, $field, $value) {
        foreach ($this->tables[$table] ?? array() as $row) {
            if (array_key_exists($field, $row) && (string) $row[$field] === (string) $value) { return $row; }
        }
        return null;
    }
    private function next_id($table) {
        $ids = array_map(static fn($row) => (int) ($row['id'] ?? 0), $this->tables[$table] ?? array());
        return $ids ? max($ids) + 1 : 1;
    }
    private function matches($row, $where) {
        foreach ($where as $field => $value) {
            if (!array_key_exists($field, $row) || (string) $row[$field] !== (string) $value) { return false; }
        }
        return true;
    }
    private function fail_query($message, $code) { $this->last_error = $message; $this->last_mysql_code = $code; return false; }
    private function format_row($row, $output) { return ARRAY_A === $output ? $row : (object) $row; }
    private function format_rows($rows, $output) { return array_map(fn($row) => $this->format_row($row, $output), $rows); }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-recurrence.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-series.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-worship-series-preview-controller.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';
$GLOBALS['lc_worship_source'] = new Worship_Source_Stand_In(array(
    'cache_version' => 'source-test-1',
    'catalogue' => array(array(
        'member' => array('id' => 10, 'name' => 'Test member'),
        'community' => array('id' => 100, 'name' => 'Test community', 'country' => 'GB', 'entries' => array(
            array('id' => 'live-en', 'type' => 'live_meeting', 'languages' => array('en'), 'title' => 'English service'),
            array('id' => 'live-fr', 'type' => 'live_meeting', 'languages' => array('fr'), 'title' => 'French service'),
        )),
    )),
));

class Lifecycle_Test_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        if ('edit' === $request->get_param('context')) {
            // Exercise the real staff edit-context projection, including the
            // series lock flags and managed summary.
            return parent::prepare_item_for_response($item, $request);
        }
        return new WP_REST_Response(array(
            'id' => (int) $item->id,
            'title' => (string) $item->title,
            'start_date' => (string) $item->start_date,
            'end_date' => (string) $item->end_date,
            'event_timezone' => (string) $item->event_timezone,
        ), 200);
    }
}

class Raw_Projection_Controller extends IARF_Cal_REST_Events_Controller {
    public function prepare_item_for_response($item, $request) {
        return parent::prepare_item_for_response($item, $request);
    }
}

final class IARF_Cal_Helperless_Prepare {
    public static function prepare($db, $event_id) {
        $event = IARF_Cal_Database::get_event((int) $event_id);
        $prepared = IARF_Cal_Helpers::prepare_event_for_display($event);
        return (new Raw_Projection_Controller())->prepare_item_for_response(
            $prepared,
            lc_request(array('id' => (int) $event_id, 'context' => 'edit'))
        )->get_data();
    }
}

function lc_assert($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "Worship lifecycle failed: {$message}\n");
        exit(1);
    }
}
function lc_error_status($error) {
    $data = is_wp_error($error) ? (array) $error->get_error_data() : array();
    return (int) ($data['status'] ?? 0);
}
function lc_reset() {
    $db = new Lifecycle_DB_Adapter();
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['lc_options'] = array(
        'iarf_cal_worship_category_id' => 5,
        'iarf_cal_worship_schema_version' => '1',
        'iarf_cal_worship_series_schema_version' => '1',
        'timezone_string' => 'UTC',
    );
    $GLOBALS['lc_can_edit'] = true;
    $GLOBALS['lc_posts'] = array();
    $GLOBALS['lc_shadow_posts'] = array();
    $GLOBALS['lc_hooks'] = array();
    $GLOBALS['lc_sequence'] = array();
    $GLOBALS['lc_cache_bumps'] = 0;
    $GLOBALS['lc_rejection_notifications'] = 0;
    IARF_Request_Idempotency_Store::reset();
    IARF_Cal_Worship_Query::reset_request_cache();
    IARF_Cal_Worship_Relation::discard_deferred_relation_effects();
    IARF_Cal_Database::discard_deferred_event_effects();
    return $db;
}
function lc_request($params) { return new Lifecycle_Request($params); }
function lc_controller() { return new Lifecycle_Test_Controller(); }
function lc_series_payload($key, $overrides = array()) {
    return array_merge(array(
        'title' => 'Linked weekly series',
        'description' => 'A weekly worship service',
        'category_id' => 5,
        'organiser_type' => 'community',
        'location_type' => 'online',
        'online_link' => '',
        'online_link_pending' => true,
        'event_timezone' => 'Europe/Berlin',
        'start_date' => '2026-03-22 10:00:00',
        'end_date' => '2026-03-22 11:00:00',
        'is_recurring' => true,
        'recurrence_type' => 'weekly',
        'recurrence_end_type' => 'after_occurrences',
        'recurrence_occurrences' => 2,
        'worship_links' => array(array('entity_id' => 100, 'offering_id' => 'live-en')),
        'idempotency_key' => $key,
    ), $overrides);
}
function lc_seed_occurrence_series($db) {
    $rows = array(
        10 => lc_event_row(10, array(
            'title' => 'Original service', 'description' => 'Original description',
            'recurrence_id' => 'rec-occurrence-test', 'recurrence_type' => 'weekly',
            'recurrence_end_type' => 'after_occurrences', 'recurrence_occurrences' => 3,
            'start_date' => '2026-03-22 09:00:00', 'end_date' => '2026-03-22 10:00:00',
        )),
        11 => lc_event_row(11, array(
            'title' => 'Second service', 'recurrence_id' => 'rec-occurrence-test',
            'start_date' => '2026-03-29 08:00:00', 'end_date' => '2026-03-29 09:00:00',
        )),
        12 => lc_event_row(12, array(
            'title' => 'Third service', 'recurrence_id' => 'rec-occurrence-test',
            'start_date' => '2026-04-05 08:00:00', 'end_date' => '2026-04-05 09:00:00',
        )),
    );
    $db->tables['wp_iarf_cal_events'] = array_values($rows);
    $db->tables['wp_iarf_cal_worship_links'] = array(
        array('event_id' => 10, 'entity_id' => 100, 'offering_id' => 'live-en', 'language_codes' => null),
        array('event_id' => 10, 'entity_id' => 100, 'offering_id' => 'live-fr', 'language_codes' => null),
    );
}
function lc_occurrence_params($overrides = array()) {
    return array_merge(array(
        'id' => 10,
        'recurrence_scope' => 'occurrence',
        'title' => 'Corrected service',
        'description' => 'Corrected description',
        'start_date' => '2026-03-29 10:00:00',
        'end_date' => '2026-03-29 11:00:00',
        'event_timezone' => 'Europe/Berlin',
    ), $overrides);
}
function lc_advanced_payload($key, array $rule, $overrides = array()) {
    $payload = lc_series_payload($key, $overrides);
    unset(
        $payload['recurrence_type'],
        $payload['recurrence_end_type'],
        $payload['recurrence_end_date'],
        $payload['recurrence_occurrences'],
        // The structured series contract takes its join route from the
        // directory offering and never carries a direct room link.
        $payload['online_link']
    );
    $payload['location_type'] = 'online';
    $payload['bypass_requirements'] = true;
    $payload['worship_recurrence_rule'] = $rule;
    return $payload;
}
function lc_series_event_rows($db, $recurrence_id) {
    $rows = array_values(array_filter(
        $db->table_rows('wp_iarf_cal_events'),
        static fn($row) => (string) ($row['recurrence_id'] ?? '') === (string) $recurrence_id
    ));
    usort($rows, static fn($a, $b) => array((string) $a['start_date'], (int) $a['id']) <=> array((string) $b['start_date'], (int) $b['id']));
    return $rows;
}
function lc_edit_context($db, $event_id) {
    $event = IARF_Cal_Database::get_event((int) $event_id);
    $prepared = IARF_Cal_Helpers::prepare_event_for_display($event);
    return lc_controller()->prepare_item_for_response($prepared, lc_request(array('id' => (int) $event_id, 'context' => 'edit')))->get_data();
}

// ---- 1. Successful keyed linked-series commit --------------------------------
$db = lc_reset();
$response = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-key-success-01')));
lc_assert($response instanceof WP_REST_Response, 'successful create did not return a response (' . (is_wp_error($response) ? $response->get_error_code() . ': ' . $response->get_error_message() . ' ' . wp_json_encode($response->get_error_data()) : gettype($response)) . ')');
$data = $response->get_data();
lc_assert(2 === (int) ($data['worship_series_receipt']['event_count'] ?? 0), 'successful create receipt count is wrong');
$recurrence_id = (string) $data['worship_series_receipt']['recurrence_id'];
$created = array_values(array_filter($db->table_rows('wp_iarf_cal_events'), static fn($row) => $row['recurrence_id'] === $recurrence_id));
lc_assert(2 === count($created), 'successful create did not persist exactly two occurrences');
lc_assert(2 === count($db->table_rows('wp_iarf_cal_worship_links')), 'successful create did not persist one link per occurrence');
lc_assert(array('START', 'COMMIT') === $db->control_calls, 'successful create did not own exactly one commit');
lc_assert(array(true, true) === $db->link_insert_transaction_state, 'relation replacement did not join the caller transaction');
lc_assert(2 === count($GLOBALS['lc_shadow_posts']), 'deferred shadow posts were not flushed once per committed event');
lc_assert('completed' === array_values(IARF_Request_Idempotency_Store::$rows)[0]['state'], 'successful create did not complete its ledger claim');
$commit_at = array_search('commit', $GLOBALS['lc_sequence'], true);
$relation_hook_at = array_search('hook:iarf_calendar_worship_links_changed', $GLOBALS['lc_sequence'], true);
$shadow_at = array_search('shadow', $GLOBALS['lc_sequence'], true);
lc_assert(false !== $commit_at && false !== $relation_hook_at && false !== $shadow_at, 'the effect order could not be observed');
lc_assert($commit_at < $relation_hook_at, 'a relation hook ran before the verified COMMIT');
lc_assert($relation_hook_at < $shadow_at, 'a shadow post was created before the relation hook');
$header = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
lc_assert(is_array($header), 'successful create did not persist its managed header');
lc_assert(1 === (int) $header['revision'], 'a fresh managed header must start at revision 1');
lc_assert(array('2026-03-22', '2026-03-29') === array_column($header['slots'], 'local_date'), 'managed slots did not keep the planned local dates');
lc_assert(array_map(static fn($row) => (int) $row['id'], $created) === array_column($header['slots'], 'event_id'), 'managed slots did not map to the native IDs in order');
lc_assert('WEEKLY' === $header['schedule']['rule']['freq'] && 'Europe/Berlin' === $header['schedule']['zone'], 'managed schedule did not record the canonical rule and zone');

// ---- 2. nth event insert failure rolls back and releases the claim ----------
$db = lc_reset();
$db->fail_insert_table = 'wp_iarf_cal_events';
$db->fail_insert_at = 2;
$failure = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-key-event-fail-01')));
lc_assert(is_wp_error($failure), 'nth event insert failure was not reported');
lc_assert(true === ($failure->get_error_data()['rolled_back'] ?? null), 'nth event insert failure did not report a verified rollback');
lc_assert(false === ($failure->get_error_data()['committed'] ?? null), 'nth event insert failure claimed a commit');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'nth event insert failure left event rows');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_worship_links')), 'nth event insert failure left relation rows');
lc_assert(array('START', 'ROLLBACK') === $db->control_calls, 'nth event insert failure did not roll back exactly once');
lc_assert(array() === $GLOBALS['lc_shadow_posts'], 'nth event insert failure flushed deferred shadow posts');
lc_assert(array() === $GLOBALS['lc_hooks'], 'nth event insert failure dispatched deferred hooks');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'nth event insert failure did not release the empty claim');
$db->reset_failures();
$retry = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-key-event-fail-01')));
lc_assert($retry instanceof WP_REST_Response, 'released key did not allow a clean retry');

// ---- 3. nth relation insert failure rolls back event and link rows ----------
$db = lc_reset();
$payload = lc_series_payload('lifecycle-key-link-fail-01', array(
    'worship_links' => array(
        array('entity_id' => 100, 'offering_id' => 'live-en'),
        array('entity_id' => 100, 'offering_id' => 'live-fr'),
    ),
));
$db->fail_insert_table = 'wp_iarf_cal_worship_links';
$db->fail_insert_at = 2;
$failure = lc_controller()->create_item(lc_request($payload));
lc_assert(is_wp_error($failure), 'nth relation insert failure was not reported');
lc_assert(true === ($failure->get_error_data()['rolled_back'] ?? null), 'nth relation insert failure did not report a verified rollback');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'nth relation insert failure left event rows');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_worship_links')), 'nth relation insert failure left relation rows');
lc_assert(array('START', 'ROLLBACK') === $db->control_calls, 'nth relation insert failure did not roll back exactly once');
lc_assert(array() === $GLOBALS['lc_shadow_posts'], 'nth relation insert failure flushed deferred shadow posts');
lc_assert(array() === $GLOBALS['lc_hooks'], 'nth relation insert failure dispatched deferred hooks');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'nth relation insert failure did not release the empty claim');

// ---- 4. Ambiguous COMMIT is verified, never assumed ------------------------
// A lost COMMIT response on an idle connection with the exact expected header,
// native and relation rows is treated as committed, so the deferred effects run
// once and the claim completes.
$db = lc_reset();
$db->commit_mode = 'ambiguous';
$response = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-key-commit-unknown-01')));
lc_assert($response instanceof WP_REST_Response, 'a verified idle ambiguous commit was not accepted (' . (is_wp_error($response) ? $response->get_error_code() : gettype($response)) . ')');
lc_assert(false === ($response->get_data()['idempotency_replay'] ?? true), 'a fresh verified commit reported a replay');
lc_assert('completed' === array_values(IARF_Request_Idempotency_Store::$rows)[0]['state'], 'a verified commit did not complete its ledger claim');
lc_assert(2 === count($GLOBALS['lc_shadow_posts']), 'verified commit did not flush deferred projection effects once per event');

// When the expected header is absent after the ambiguous COMMIT, nothing is
// dispatched: the claim stays ambiguous and the caller gets recovery state.
$db = lc_reset();
$db->commit_mode = 'ambiguous';
$db->ambiguous_drops_header = true;
$failure = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-key-commit-unknown-02')));
lc_assert(is_wp_error($failure), 'an unverified ambiguous commit did not fail closed');
lc_assert(true === ($failure->get_error_data()['recovery_required'] ?? null), 'an unverified ambiguous commit did not require recovery');
lc_assert(2 === count($failure->get_error_data()['pending_effect_event_ids'] ?? array()), 'an unverified commit did not report its pending effect event IDs');
lc_assert('ambiguous' === array_values(IARF_Request_Idempotency_Store::$rows)[0]['state'], 'an unverified commit released or overwrote the claim');
lc_assert(array() === array_values(array_filter($db->write_log, static fn($entry) => 'delete' === $entry[0] && 'wp_iarf_cal_events' === $entry[1])), 'an unverified commit performed destructive event compensation');
lc_assert(array() === $GLOBALS['lc_shadow_posts'], 'an unverified commit flushed deferred projection effects');
lc_assert(array() === $GLOBALS['lc_hooks'], 'an unverified commit dispatched deferred hooks');

// ---- 5. Explicit staff-only occurrence patch preserves the series -----------
$db = lc_reset();
lc_seed_occurrence_series($db);
$sibling_before = array($db->find_test_event(11), $db->find_test_event(12));
$response = lc_controller()->update_item(lc_request(lc_occurrence_params()));
lc_assert($response instanceof WP_REST_Response, 'occurrence patch did not return a response (' . (is_wp_error($response) ? $response->get_error_code() . ': ' . $response->get_error_message() . ' ' . wp_json_encode($response->get_error_data()) : gettype($response)) . ')');
$patched = $db->find_test_event(10);
lc_assert('Corrected service' === $patched['title'] && 'Corrected description' === $patched['description'], 'occurrence patch did not change the whitelisted text');
lc_assert('2026-03-29 08:00:00' === $patched['start_date'] && '2026-03-29 09:00:00' === $patched['end_date'], 'occurrence patch converted local times incorrectly');
lc_assert('rec-occurrence-test' === $patched['recurrence_id'], 'occurrence patch changed the native series identity');
lc_assert('single' === $patched['event_type'] && 0 === (int) $patched['parent_id'], 'occurrence patch changed the native event type');
lc_assert($sibling_before === array($db->find_test_event(11), $db->find_test_event(12)), 'occurrence patch changed a sibling row');
lc_assert(2 === count($db->table_rows('wp_iarf_cal_worship_links')), 'occurrence patch changed relation rows');
$receipt = $response->get_data()['notification_receipt'] ?? array();
lc_assert('suppressed' === ($receipt['announcements']['status'] ?? ''), 'occurrence patch did not suppress announcements');
lc_assert('suppressed' === ($receipt['reminders']['status'] ?? ''), 'occurrence patch did not suppress reminders');

$start_only = lc_controller()->update_item(lc_request(array(
    'id' => 10,
    'recurrence_scope' => 'occurrence',
    'start_date' => '2026-03-29 10:30:00',
)));
lc_assert($start_only instanceof WP_REST_Response, 'start-only occurrence patch failed');
$patched = $db->find_test_event(10);
lc_assert('2026-03-29 08:30:00' === $patched['start_date'] && '2026-03-29 09:30:00' === $patched['end_date'], 'start-only patch did not preserve the occurrence duration');

// An end equal to the start is refused: the revision snapshot cannot plan a date that does not run.
$equal_end = lc_controller()->update_item(lc_request(array(
    'id' => 10,
    'recurrence_scope' => 'occurrence',
    'start_date' => '2026-03-29 10:30:00',
    'end_date' => '2026-03-29 10:30:00',
)));
lc_assert(is_wp_error($equal_end) && 'iarf_cal_event_occurrence_end_before_start' === $equal_end->get_error_code(), 'an occurrence patch whose end equals its start is refused');
lc_assert($db->find_test_event(10) === $patched, 'a refused equal-end occurrence patch changed the row');

// ---- 6. Invalid or out-of-scope occurrence changes are refused --------------
$invalid_cases = array(
    'status' => array('status' => 'pending'),
    'category' => array('category_id' => 7),
    'links' => array('worship_links' => array()),
    'empty title' => array('title' => ''),
    'gap local time' => array('start_date' => '2026-03-29 02:30:00', 'end_date' => '2026-03-29 03:30:00'),
    'ambiguous local time' => array('start_date' => '2026-10-25 02:30:00', 'end_date' => '2026-10-25 03:30:00'),
    'end before start' => array('start_date' => '2026-03-29 10:00:00', 'end_date' => '2026-03-29 09:00:00'),
    'invalid date' => array('start_date' => '2026-02-30 10:00:00'),
);
foreach ($invalid_cases as $label => $overrides) {
    $db = lc_reset();
    lc_seed_occurrence_series($db);
    $before = $db->find_test_event(10);
    $result = lc_controller()->update_item(lc_request(lc_occurrence_params($overrides)));
    lc_assert(is_wp_error($result), 'invalid occurrence change was accepted: ' . $label);
    lc_assert(400 === lc_error_status($result), 'invalid occurrence change did not return 400: ' . $label);
    lc_assert($before === $db->find_test_event(10), 'invalid occurrence change mutated the event: ' . $label);
}

$db = lc_reset();
lc_seed_occurrence_series($db);
$GLOBALS['lc_can_edit'] = false;
$forbidden = lc_controller()->update_item(lc_request(lc_occurrence_params()));
lc_assert(is_wp_error($forbidden) && 403 === lc_error_status($forbidden), 'non-staff occurrence patch was not refused');

$db = lc_reset();
lc_seed_occurrence_series($db);
$unlinked = lc_controller()->update_item(lc_request(lc_occurrence_params(array('id' => 11))));
lc_assert(is_wp_error($unlinked) && 409 === lc_error_status($unlinked), 'unlinked occurrence patch was not refused');

// ---- 7. Lock lookup errors and changed state fail closed --------------------
$db = lc_reset();
lc_seed_occurrence_series($db);
$db->recurrence_lookup_error = true;
$before = $db->find_test_event(10);
$lookup = lc_controller()->update_item(lc_request(lc_occurrence_params()));
lc_assert(is_wp_error($lookup) && 'iarf_cal_event_lock_state_unavailable' === $lookup->get_error_code(), 'update did not fail closed on a recurrence lookup error');
lc_assert(503 === lc_error_status($lookup), 'update lookup error did not return 503');
lc_assert($before === $db->find_test_event(10), 'update lookup error mutated the event');
$delete = lc_controller()->delete_item(lc_request(array('id' => 10, 'force' => true)));
lc_assert(is_wp_error($delete) && 'iarf_cal_event_lock_state_unavailable' === $delete->get_error_code(), 'delete did not fail closed on a recurrence lookup error');

$db = lc_reset();
lc_seed_occurrence_series($db);
$db->change_recurrence_on_second_read = true;
$before = $db->find_test_event(10);
$changed = lc_controller()->update_item(lc_request(lc_occurrence_params()));
lc_assert(is_wp_error($changed) && 'iarf_cal_event_lock_state_changed' === $changed->get_error_code(), 'update did not detect a series change under the lock');
lc_assert(409 === lc_error_status($changed), 'series change under the lock did not return 409');
lc_assert($before === $db->find_test_event(10), 'series change under the lock mutated the event');

// ---- 8. Advanced canonical rule: every second day -------------------------
$db = lc_reset();
$daily_rule = array('freq' => 'DAILY', 'interval' => 2, 'count' => 3);
$response = lc_controller()->create_item(lc_request(lc_advanced_payload('lifecycle-advanced-daily-01', $daily_rule, array(
    'start_date' => '2026-05-01 09:00:00',
    'end_date' => '2026-05-01 10:00:00',
))));
lc_assert($response instanceof WP_REST_Response, 'advanced daily series failed (' . (is_wp_error($response) ? $response->get_error_code() . ': ' . $response->get_error_message() : gettype($response)) . ')');
$data = $response->get_data();
$receipt = $data['worship_series_receipt'] ?? array();
lc_assert(3 === (int) ($receipt['event_count'] ?? 0), 'advanced daily receipt count is wrong');
lc_assert(true === ($receipt['advanced'] ?? false), 'advanced daily rule was not marked advanced');
lc_assert(1 === (int) ($receipt['managed_revision'] ?? 0), 'advanced daily receipt lacks the managed revision');
lc_assert('DAILY' === ($receipt['schedule']['rule']['freq'] ?? ''), 'advanced daily receipt lacks the canonical rule');
$rows = lc_series_event_rows($db, (string) $receipt['recurrence_id']);
lc_assert(3 === count($rows), 'advanced daily did not persist three occurrences');
lc_assert(
    array('2026-05-01 07:00:00', '2026-05-03 07:00:00', '2026-05-05 07:00:00') === array_column($rows, 'start_date'),
    'advanced daily UTC starts were wrong',
    array_column($rows, 'start_date')
);
foreach ($rows as $row) {
    lc_assert('structured' === (string) $row['recurrence_type'], 'advanced occurrence did not store the structured native type');
    lc_assert('after_occurrences' === (string) $row['recurrence_end_type'], 'advanced occurrence did not store its native end type');
    lc_assert(3 === (int) $row['recurrence_occurrences'], 'advanced occurrence did not store its native count');
    lc_assert(null === $row['recurrence_end_date'], 'advanced count series stored an end date');
}
$header = IARF_Cal_Worship_Series_Storage::get((string) $receipt['recurrence_id']);
lc_assert(is_array($header) && 3 === count($header['slots']), 'advanced daily header slots are wrong');
lc_assert(array('2026-05-01', '2026-05-03', '2026-05-05') === array_column($header['slots'], 'local_date'), 'advanced daily slot dates are wrong');

// ---- 9. First and third Sunday of each month ------------------------------
$db = lc_reset();
$ordinal_rule = array(
    'freq' => 'MONTHLY',
    'byordinal' => array(
        array('weekday' => 7, 'ordinal' => 1),
        array('weekday' => 7, 'ordinal' => 3),
    ),
    'count' => 4,
);
$response = lc_controller()->create_item(lc_request(lc_advanced_payload('lifecycle-advanced-ordinal-01', $ordinal_rule, array(
    'start_date' => '2026-01-04 10:00:00',
    'end_date' => '2026-01-04 11:00:00',
))));
lc_assert($response instanceof WP_REST_Response, 'first/third Sunday series failed (' . (is_wp_error($response) ? $response->get_error_code() . ': ' . $response->get_error_message() : gettype($response)) . ')');
$rows = lc_series_event_rows($db, (string) $response->get_data()['worship_series_receipt']['recurrence_id']);
lc_assert(
    array('2026-01-04 09:00:00', '2026-01-18 09:00:00', '2026-02-01 09:00:00', '2026-02-15 09:00:00') === array_column($rows, 'start_date'),
    'first/third Sunday UTC starts were wrong',
    array_column($rows, 'start_date')
);
$header = IARF_Cal_Worship_Series_Storage::get((string) $response->get_data()['worship_series_receipt']['recurrence_id']);
lc_assert(2 === count($header['schedule']['rule']['byordinal']), 'ordinal rule was not stored canonically');

// ---- 10. An excluded local gap date never fails the plan ------------------
$db = lc_reset();
$gap_rule = array('freq' => 'DAILY', 'count' => 2, 'exclude_dates' => array('2026-03-29'));
$response = lc_controller()->create_item(lc_request(lc_advanced_payload('lifecycle-advanced-gap-01', $gap_rule, array(
    'start_date' => '2026-03-28 02:30:00',
    'end_date' => '2026-03-28 03:30:00',
))));
lc_assert($response instanceof WP_REST_Response, 'excluded gap series failed (' . (is_wp_error($response) ? $response->get_error_code() . ': ' . $response->get_error_message() : gettype($response)) . ')');
$rows = lc_series_event_rows($db, (string) $response->get_data()['worship_series_receipt']['recurrence_id']);
lc_assert(
    array('2026-03-28 01:30:00', '2026-03-30 00:30:00') === array_column($rows, 'start_date'),
    'excluded gap UTC starts were wrong',
    array_column($rows, 'start_date')
);
$header = IARF_Cal_Worship_Series_Storage::get((string) $response->get_data()['worship_series_receipt']['recurrence_id']);
lc_assert(array('2026-03-28', '2026-03-30') === array_column($header['slots'], 'local_date'), 'excluded gap slot dates are wrong');

// ---- 11. Legacy weekly linked series keep their contract across DST -------
$db = lc_reset();
$response = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-legacy-dst-01', array(
    'recurrence_occurrences' => 4,
    'start_date' => '2026-03-22 10:00:00',
    'end_date' => '2026-03-22 11:00:00',
))));
lc_assert($response instanceof WP_REST_Response, 'legacy weekly DST series failed (' . (is_wp_error($response) ? $response->get_error_code() . ': ' . $response->get_error_message() : gettype($response)) . ')');
$data = $response->get_data()['worship_series_receipt'];
lc_assert(false === ($data['advanced'] ?? true), 'legacy weekly series was mislabelled advanced');
$rows = lc_series_event_rows($db, (string) $data['recurrence_id']);
lc_assert(4 === count($rows), 'legacy weekly series lost occurrences');
lc_assert(
    array('2026-03-22 09:00:00', '2026-03-29 08:00:00', '2026-04-05 08:00:00', '2026-04-12 08:00:00') === array_column($rows, 'start_date'),
    'legacy weekly UTC starts did not follow the DST offset',
    array_column($rows, 'start_date')
);
foreach ($rows as $row) {
    lc_assert('weekly' === (string) $row['recurrence_type'], 'legacy weekly series lost its native recurrence_type');
}
$header = IARF_Cal_Worship_Series_Storage::get((string) $data['recurrence_id']);
lc_assert('WEEKLY' === $header['schedule']['rule']['freq'] && 1 === $header['schedule']['rule']['interval'], 'legacy weekly was not adapted to the planner');

// ---- 12. A failed header insert rolls back every native and relation row --
$db = lc_reset();
$db->fail_insert_table = 'wp_iarf_cal_worship_series';
$db->fail_insert_at = 1;
$failure = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-header-fail-01')));
lc_assert(is_wp_error($failure), 'a failed header insert was not reported');
lc_assert(true === ($failure->get_error_data()['rolled_back'] ?? null), 'a failed header insert did not report a verified rollback');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'a failed header insert left event rows');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_worship_links')), 'a failed header insert left relation rows');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_worship_series')), 'a failed header insert left a header');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'a failed header insert did not release the empty claim');
lc_assert(array() === $GLOBALS['lc_shadow_posts'], 'a failed header insert flushed projection effects');
lc_assert(array() === $GLOBALS['lc_hooks'], 'a failed header insert dispatched deferred hooks');

// ---- 13. Replay returns the historical managed receipt --------------------
$db = lc_reset();
$first = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-replay-01')));
lc_assert($first instanceof WP_REST_Response, 'replay fixture create failed');
$first_receipt = $first->get_data()['worship_series_receipt'];
$second = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-replay-01')));
lc_assert($second instanceof WP_REST_Response, 'replay did not return a response');
$second_data = $second->get_data();
lc_assert(true === ($second_data['idempotency_replay'] ?? false), 'replay was not marked as a replay');
lc_assert($first_receipt['event_ids'] === ($second_data['worship_series_receipt']['event_ids'] ?? array()), 'replay did not return the original event IDs');
lc_assert(1 === (int) ($second_data['worship_series_receipt']['managed_revision'] ?? 0), 'replay lost the managed revision');
lc_assert($first_receipt['schedule'] === ($second_data['worship_series_receipt']['schedule'] ?? null), 'replay lost the canonical schedule');
lc_assert(2 === count(lc_series_event_rows($db, (string) $first_receipt['recurrence_id'])), 'replay created a second series');
lc_assert(1 === count($db->table_rows('wp_iarf_cal_worship_series')), 'replay created a second header');

// ---- 14. A retained header fences identity after hard-deleted rows --------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-fence-01')));
lc_assert($created instanceof WP_REST_Response, 'fence fixture create failed');
$fence_id = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$fence_header = IARF_Cal_Worship_Series_Storage::get($fence_id);
$fence_slots = $fence_header['slots'];
foreach ($fence_slots as $index => $slot) {
    $fence_slots[$index]['cancelled'] = true;
}
$db->tables['wp_iarf_cal_worship_series'][$fence_id]['slots_json'] = json_encode($fence_slots);
$db->tables['wp_iarf_cal_events'] = array_values(array_filter(
    $db->tables['wp_iarf_cal_events'],
    static fn($row) => (string) ($row['recurrence_id'] ?? '') !== $fence_id
));
$db->tables['wp_iarf_cal_worship_links'] = array();
IARF_Request_Idempotency_Store::$rows = array();
$retry = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-fence-01')));
lc_assert(is_wp_error($retry) && 'iarf_cal_worship_series_collision' === $retry->get_error_code(), 'a retained all-cancelled header did not fence a fresh claim');
lc_assert(409 === lc_error_status($retry), 'a retained header collision did not return 409');
lc_assert(0 === count(lc_series_event_rows($db, $fence_id)), 'a fenced retry created native rows');
lc_assert(1 === count($db->table_rows('wp_iarf_cal_worship_series')), 'a fenced retry replaced the header');
// A collision is deterministic, not ambiguous: the released key reports the
// same identities again on a repeated attempt.
$retry_ids = array_map('intval', $retry->get_error_data()['worship_series']['event_ids'] ?? array());
lc_assert(array(1, 2) === $retry_ids, 'a fenced retry did not report the stable slot IDs');
$retry_again = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-fence-01')));
lc_assert(is_wp_error($retry_again) && 'iarf_cal_worship_series_collision' === $retry_again->get_error_code(), 'a repeated collision became a different outcome');
lc_assert($retry_ids === array_map('intval', $retry_again->get_error_data()['worship_series']['event_ids'] ?? array()), 'a repeated collision reported different IDs');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'a collision left an ambiguous ledger row');
lc_assert(0 === count(lc_series_event_rows($db, $fence_id)), 'a repeated collision created native rows');
lc_assert(1 === count($db->table_rows('wp_iarf_cal_worship_series')), 'a repeated collision replaced the header');

// ---- 15. Wrong rule contexts are refused, never ignored -------------------
$wrong_contexts = array(
    'generic single' => array('title' => 'One event', 'worship_links' => array(array('entity_id' => 100, 'offering_id' => 'live-en')), 'worship_recurrence_rule' => array('freq' => 'DAILY', 'count' => 1)),
    'empty links' => array_merge(lc_series_payload('lifecycle-context-empty-links'), array('worship_links' => array(), 'worship_recurrence_rule' => array('freq' => 'DAILY', 'count' => 1))),
    'has sessions' => array_merge(lc_series_payload('lifecycle-context-sessions'), array('has_sessions' => true, 'worship_recurrence_rule' => array('freq' => 'DAILY', 'count' => 1))),
);
foreach ($wrong_contexts as $label => $payload) {
    $db = lc_reset();
    $result = lc_controller()->create_item(lc_request($payload));
    lc_assert(is_wp_error($result) && 'iarf_cal_worship_recurrence_rule_context_invalid' === $result->get_error_code(), 'wrong rule context was accepted: ' . $label);
    lc_assert(400 === lc_error_status($result), 'wrong rule context did not return 400: ' . $label);
    lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'wrong rule context wrote an event: ' . $label);
}
$db = lc_reset();
lc_seed_occurrence_series($db);
$before = $db->find_test_event(10);
$update_rule = lc_controller()->update_item(lc_request(array('id' => 10, 'worship_recurrence_rule' => array('freq' => 'DAILY', 'count' => 1))));
lc_assert(is_wp_error($update_rule) && 'iarf_cal_worship_recurrence_rule_context_invalid' === $update_rule->get_error_code(), 'an update accepted a recurrence rule');
lc_assert(400 === lc_error_status($update_rule), 'an update rule rejection did not return 400');
lc_assert($before === $db->find_test_event(10), 'an update rule rejection mutated the event');

// ---- 16. Permissions and legacy-rule conflicts ----------------------------
$db = lc_reset();
$GLOBALS['lc_can_edit'] = false;
$forbidden = lc_controller()->create_item(lc_request(lc_advanced_payload('lifecycle-permission-01', array('freq' => 'DAILY', 'count' => 1))));
lc_assert(is_wp_error($forbidden) && 403 === lc_error_status($forbidden), 'a non-staff advanced series was not refused');
$GLOBALS['lc_can_edit'] = true;

$conflict_payload = lc_advanced_payload('lifecycle-conflict-01', array('freq' => 'DAILY', 'interval' => 2, 'count' => 2));
$conflict_payload['recurrence_type'] = 'weekly';
$conflict = lc_controller()->create_item(lc_request($conflict_payload));
lc_assert(is_wp_error($conflict) && 'iarf_cal_worship_recurrence_rule_conflict' === $conflict->get_error_code(), 'a contradictory legacy type was accepted');
lc_assert('recurrence_type' === ($conflict->get_error_data()['field'] ?? ''), 'a legacy type conflict named the wrong field');

$end_conflict = lc_advanced_payload('lifecycle-conflict-02', array('freq' => 'WEEKLY', 'count' => 3));
$end_conflict['recurrence_end_type'] = 'on_date';
$conflict = lc_controller()->create_item(lc_request($end_conflict));
lc_assert(is_wp_error($conflict) && 'iarf_cal_worship_recurrence_rule_conflict' === $conflict->get_error_code(), 'a contradictory legacy end type was accepted');
lc_assert('recurrence_end_type' === ($conflict->get_error_data()['field'] ?? ''), 'a legacy end conflict named the wrong field');

$matching = lc_advanced_payload('lifecycle-conflict-03', array('freq' => 'WEEKLY', 'count' => 2));
$matching['recurrence_type'] = 'weekly';
$matching['recurrence_end_type'] = 'after_occurrences';
$matching['recurrence_occurrences'] = 2;
$accepted = lc_controller()->create_item(lc_request($matching));
lc_assert($accepted instanceof WP_REST_Response, 'matching explicit legacy fields were refused (' . (is_wp_error($accepted) ? $accepted->get_error_code() : gettype($accepted)) . ')');
lc_assert(true === ($accepted->get_data()['worship_series_receipt']['advanced'] ?? false), 'a canonical rule was not authoritative');

$db = lc_reset();
$missing_end = lc_advanced_payload('lifecycle-missing-end-01', array('freq' => 'DAILY', 'count' => 2));
unset($missing_end['end_date']);
$missing_end_result = lc_controller()->create_item(lc_request($missing_end));
lc_assert(is_wp_error($missing_end_result) && 'iarf_cal_worship_series_end_required' === $missing_end_result->get_error_code(), 'a series without an explicit end was accepted');
lc_assert(400 === lc_error_status($missing_end_result), 'a missing series end did not return 400');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'a missing series end wrote event rows');

$db = lc_reset();
$deadline_payload = lc_advanced_payload('lifecycle-deadline-01', array('freq' => 'DAILY', 'count' => 2), array(
    'registration_deadline' => '2026-05-01 08:00:00',
    'requires_registration' => true,
    'registration_link' => 'https://example.test/register',
));
$deadline_result = lc_controller()->create_item(lc_request($deadline_payload));
lc_assert(is_wp_error($deadline_result) && 'iarf_cal_worship_series_registration_unsupported' === $deadline_result->get_error_code(), 'a linked series silently dropped a registration deadline');
lc_assert(400 === lc_error_status($deadline_result), 'a linked series deadline did not return 400');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'a refused deadline wrote event rows');

// ---- 17. Managed cancellation is a tombstone, never a delete --------------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-01')));
lc_assert($created instanceof WP_REST_Response, 'the cancellation fixture series failed');
$create_data = $created->get_data()['worship_series_receipt'];
$recurrence_id = (string) $create_data['recurrence_id'];
$series_ids = array_map('intval', $create_data['event_ids']);
$target_id = $series_ids[0];
$sibling_id = $series_ids[1];
$header_before = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
$header_rows_before = count($db->table_rows('wp_iarf_cal_worship_series'));
$rows_before = count($db->table_rows('wp_iarf_cal_events'));
$links_before = count($db->table_rows('wp_iarf_cal_worship_links'));
$target_links_before = IARF_Cal_Worship_Relation::for_event($target_id);
$sibling_before = $db->find_test_event($sibling_id);

// The generic whole-series delete remains blocked for a managed series.
$blocked = lc_controller()->delete_item(lc_request(array(
    'id' => $target_id,
    'force' => true,
    'delete_series' => true,
    'worship_series_revision' => 1,
)));
lc_assert(is_wp_error($blocked) && 'iarf_cal_worship_series_delete_blocked' === $blocked->get_error_code(), 'a managed whole-series delete was not blocked');
lc_assert(409 === lc_error_status($blocked), 'a managed whole-series delete did not return 409');
lc_assert(true === ($blocked->get_error_data()['managed'] ?? false), 'a managed whole-series delete did not mark itself managed');

// The explicit managed revision is mandatory for one occurrence.
$missing = lc_controller()->delete_item(lc_request(array('id' => $target_id, 'force' => true)));
lc_assert(is_wp_error($missing) && 'iarf_cal_worship_series_revision_required' === $missing->get_error_code(), 'a managed cancel without a revision was not refused');
lc_assert(400 === lc_error_status($missing), 'a managed cancel without a revision did not return 400');

// A reason would trigger the generic rejection email, so it is refused here.
$reason = lc_controller()->delete_item(lc_request(array(
    'id' => $target_id,
    'force' => true,
    'worship_series_revision' => 1,
    'reason' => 'Please remove this date',
)));
lc_assert(is_wp_error($reason) && 'iarf_cal_worship_series_reason_unsupported' === $reason->get_error_code(), 'a managed cancel accepted a rejection reason');
lc_assert(400 === lc_error_status($reason), 'a managed cancel reason did not return 400');
lc_assert(0 === (int) $GLOBALS['lc_rejection_notifications'], 'a refused managed cancel sent a rejection notification');

// A stale revision is a conflict before any native or header write.
$stale = lc_controller()->delete_item(lc_request(array('id' => $target_id, 'force' => true, 'worship_series_revision' => 99)));
lc_assert(is_wp_error($stale) && 'iarf_cal_worship_series_revision_conflict' === $stale->get_error_code(), 'a stale managed revision was not refused');
lc_assert(409 === lc_error_status($stale), 'a stale managed revision did not return 409');
lc_assert(1 === (int) ($stale->get_error_data()['current_revision'] ?? 0), 'a stale managed revision did not report the current revision');
lc_assert('approved' === (string) $db->find_test_event($target_id)['status'], 'a stale managed revision mutated the native row');
lc_assert($header_before === IARF_Cal_Worship_Series_Storage::get($recurrence_id), 'a stale managed revision rewrote the header');

// A managed cancellation is staff-only even for the creator.
$GLOBALS['lc_can_edit'] = false;
$forbidden = lc_controller()->delete_item(lc_request(array('id' => $target_id, 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($forbidden) && 403 === lc_error_status($forbidden), 'a non-staff managed cancel was not refused');
$GLOBALS['lc_can_edit'] = true;
lc_assert('approved' === (string) $db->find_test_event($target_id)['status'], 'a non-staff managed cancel changed the row');

$cancelled = lc_controller()->delete_item(lc_request(array('id' => $target_id, 'force' => true, 'worship_series_revision' => 1)));
lc_assert($cancelled instanceof WP_REST_Response, 'a managed cancel failed (' . (is_wp_error($cancelled) ? $cancelled->get_error_code() . ': ' . $cancelled->get_error_message() . ' ' . wp_json_encode($cancelled->get_error_data()) : gettype($cancelled)) . ')');
$cancel_data = $cancelled->get_data();
lc_assert(true === ($cancel_data['cancelled'] ?? null), 'a managed cancel did not report cancellation');
lc_assert(false === ($cancel_data['already_cancelled'] ?? null), 'a fresh managed cancel reported a replay');
lc_assert(false === ($cancel_data['notifications_sent'] ?? null), 'a managed cancel claimed a notification');
lc_assert(2 === (int) ($cancel_data['worship_series']['revision'] ?? 0), 'a managed cancel did not advance the revision');
lc_assert(1 === (int) ($cancel_data['worship_series']['cancelled_count'] ?? 0), 'a managed cancel counted the wrong slots');
lc_assert('2026-03-22' === (string) ($cancel_data['worship_series']['local_date'] ?? ''), 'a managed cancel reported the wrong slot date');

$header_after = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
lc_assert('trash' === (string) $db->find_test_event($target_id)['status'], 'a managed cancel did not soft-cancel the native row');
lc_assert(true === $header_after['slots'][0]['cancelled'], 'a managed cancel did not mark the durable slot');
lc_assert(false === $header_after['slots'][1]['cancelled'], 'a managed cancel marked a sibling slot');
lc_assert(2 === (int) $header_after['revision'], 'a managed cancel stored the wrong revision');
lc_assert($sibling_before === $db->find_test_event($sibling_id), 'a managed cancel changed the sibling row');
lc_assert($rows_before === count($db->table_rows('wp_iarf_cal_events')), 'a managed cancel removed a native row');
lc_assert($links_before === count($db->table_rows('wp_iarf_cal_worship_links')), 'a managed cancel removed a relation row');
lc_assert($target_links_before === IARF_Cal_Worship_Relation::for_event($target_id), 'a managed cancel changed the cancelled row links');
lc_assert($header_rows_before === count($db->table_rows('wp_iarf_cal_worship_series')), 'a managed cancel removed the header');
lc_assert(array() === array_values(array_filter($db->write_log, static fn($entry) => 'delete' === $entry[0] && in_array($entry[1], array('wp_iarf_cal_events', 'wp_iarf_cal_worship_series'), true))), 'a managed cancel hard-deleted a native or header row');
lc_assert(0 === (int) $GLOBALS['lc_rejection_notifications'], 'a managed cancel sent a rejection notification');
lc_assert(array('START', 'COMMIT', 'START', 'COMMIT') === $db->control_calls, 'a managed cancel did not own exactly one transaction');

// A same-key create replay is a receipt, never a repair or resurrection.
$replay = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-01')));
lc_assert($replay instanceof WP_REST_Response, 'a cancelled series replay failed');
$replay_data = $replay->get_data();
lc_assert(true === ($replay_data['idempotency_replay'] ?? null), 'a cancelled series replay was not a replay');
lc_assert($series_ids === array_map('intval', $replay_data['worship_series_receipt']['event_ids'] ?? array()), 'a cancelled series replay changed the receipt');
lc_assert('trash' === (string) $db->find_test_event($target_id)['status'], 'a same-key replay resurrected the cancelled row');
lc_assert(2 === (int) IARF_Cal_Worship_Series_Storage::get($recurrence_id)['revision'], 'a same-key replay rewrote the header');
lc_assert(2 === count($db->table_rows('wp_iarf_cal_events')), 'a same-key replay created a row');

// Repeating the cancellation at the current revision is a read-only success.
$control_before_repeat = $db->control_calls;
$repeat = lc_controller()->delete_item(lc_request(array('id' => $target_id, 'force' => true, 'worship_series_revision' => 2)));
lc_assert($repeat instanceof WP_REST_Response, 'a repeated managed cancel failed');
lc_assert(true === ($repeat->get_data()['already_cancelled'] ?? null), 'a repeated managed cancel was not a no-op');
lc_assert(2 === (int) ($repeat->get_data()['worship_series']['revision'] ?? 0), 'a repeated managed cancel moved the revision');
lc_assert($control_before_repeat === $db->control_calls, 'a repeated managed cancel opened a transaction');

// A stale retry after cancellation is still a conflict, not a second write.
$stale_repeat = lc_controller()->delete_item(lc_request(array('id' => $target_id, 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($stale_repeat) && 409 === lc_error_status($stale_repeat), 'a stale repeat after cancellation was not refused');
lc_assert(2 === (int) ($stale_repeat->get_error_data()['current_revision'] ?? 0), 'a stale repeat reported the wrong revision');

// The last occurrence can be cancelled too; the header and every native ID remain.
$last = lc_controller()->delete_item(lc_request(array('id' => $sibling_id, 'force' => true, 'worship_series_revision' => 2)));
lc_assert($last instanceof WP_REST_Response, 'cancelling the last occurrence failed');
lc_assert(3 === (int) ($last->get_data()['worship_series']['revision'] ?? 0), 'cancelling the last occurrence stored the wrong revision');
lc_assert(2 === (int) ($last->get_data()['worship_series']['cancelled_count'] ?? 0), 'cancelling the last occurrence lost a marker');
$fully_cancelled = IARF_Cal_Worship_Series_Storage::get($recurrence_id);
lc_assert(is_array($fully_cancelled) && 2 === count($fully_cancelled['slots']), 'the header disappeared after the last cancellation');
lc_assert(true === $fully_cancelled['slots'][1]['cancelled'], 'the last slot was not marked cancelled');
lc_assert('trash' === (string) $db->find_test_event($sibling_id)['status'], 'the last native row was not soft-cancelled');
lc_assert($series_ids === array_map(static fn($row) => (int) $row['id'], lc_series_event_rows($db, $recurrence_id)), 'cancelling the last occurrence changed the native IDs');
lc_assert($links_before === count($db->table_rows('wp_iarf_cal_worship_links')), 'cancelling the last occurrence removed relation rows');

$last_repeat = lc_controller()->delete_item(lc_request(array('id' => $sibling_id, 'force' => true, 'worship_series_revision' => 3)));
lc_assert($last_repeat instanceof WP_REST_Response && true === ($last_repeat->get_data()['already_cancelled'] ?? null), 'a repeated last cancellation was not a no-op');

// The existing admin status route cannot restore a cancelled managed row:
// the managed series lock refuses the whole-row update.
$restore_attempt = lc_controller()->update_item(lc_request(array('id' => $target_id, 'status' => 'private')));
lc_assert(is_wp_error($restore_attempt) && 'iarf_cal_worship_series_locked' === $restore_attempt->get_error_code(), 'a cancelled managed occurrence could be restored through the status route');
lc_assert(409 === lc_error_status($restore_attempt), 'a cancelled managed restore did not return 409');
lc_assert('trash' === (string) $db->find_test_event($target_id)['status'], 'a refused restore changed the cancelled row');

// Cancelled rows are not member or public events, but the retained row proves
// they remain available for staff audit and the native series fence.
$cancelled_row = IARF_Cal_Database::get_event($target_id);
lc_assert(!IARF_Cal_Database::user_can_view_event($cancelled_row, 0), 'a cancelled row remained publicly viewable');
lc_assert(!IARF_Cal_Database::user_can_view_event($cancelled_row, 77), 'a cancelled row remained member-viewable');

// A moved native date no longer matches its durable slot and is refused.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-slot-01')));
$slot_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
foreach ($db->tables['wp_iarf_cal_events'] as &$slot_row) {
    if ((int) $slot_row['id'] === $slot_ids[0]) {
        $slot_row['start_date'] = '2026-03-23 09:00:00';
    }
}
unset($slot_row);
$slot_mismatch = lc_controller()->delete_item(lc_request(array('id' => $slot_ids[0], 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($slot_mismatch) && 'iarf_cal_worship_series_slot_mismatch' === $slot_mismatch->get_error_code(), 'a moved native date was not rejected against its slot');
lc_assert(409 === lc_error_status($slot_mismatch), 'a moved native date did not return 409');
lc_assert('approved' === (string) $db->find_test_event($slot_ids[0])['status'], 'a moved native date was cancelled');
lc_assert(1 === (int) IARF_Cal_Worship_Series_Storage::get((string) $created->get_data()['worship_series_receipt']['recurrence_id'])['revision'], 'a moved native date rewrote the header');

// An extra native row outside the durable slot set is refused as well.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-slot-set-01')));
$set_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$set_recurrence = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$db->tables['wp_iarf_cal_events'][] = lc_event_row(99, array(
    'title' => 'Phantom occurrence',
    'recurrence_id' => $set_recurrence,
    'start_date' => '2026-04-12 08:00:00',
    'end_date' => '2026-04-12 09:00:00',
));
$set_mismatch = lc_controller()->delete_item(lc_request(array('id' => $set_ids[0], 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($set_mismatch) && 'iarf_cal_worship_series_slot_set_mismatch' === $set_mismatch->get_error_code(), 'an extra native row was not rejected against the slot set');
lc_assert(409 === lc_error_status($set_mismatch), 'an extra native row did not return 409');
lc_assert('approved' === (string) $db->find_test_event($set_ids[0])['status'], 'an extra native row allowed a cancellation');
lc_assert(1 === (int) IARF_Cal_Worship_Series_Storage::get($set_recurrence)['revision'], 'an extra native row rewrote the header');

// A source-owned managed occurrence still needs its source permission.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-source-01')));
$source_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
foreach ($db->tables['wp_iarf_cal_events'] as &$source_row) {
    if ((int) $source_row['id'] === $source_ids[0]) {
        $source_row['source_type'] = 'iarf_lms';
        $source_row['source_id'] = 42;
    }
}
unset($source_row);
$source_blocked = lc_controller()->delete_item(lc_request(array('id' => $source_ids[0], 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($source_blocked) && 403 === lc_error_status($source_blocked), 'a managed cancel ignored the source owner');
lc_assert('approved' === (string) $db->find_test_event($source_ids[0])['status'], 'a source-blocked managed cancel changed the row');

// Native status failure rolls back before the marker is written.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-rowfail-01')));
$rowfail_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$rowfail_recurrence = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$rowfail_event = $db->find_test_event($rowfail_ids[0]);
$db->control_calls = array();
$db->fail_event_update = true;
$rowfail_result = lc_controller()->delete_item(lc_request(array('id' => $rowfail_ids[0], 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($rowfail_result), 'an injected native update failure was not reported');
lc_assert(503 === lc_error_status($rowfail_result), 'an injected native update failure did not return 503');
lc_assert(true === ($rowfail_result->get_error_data()['rolled_back'] ?? null), 'an injected native update failure did not report a verified rollback');
lc_assert($rowfail_event === $db->find_test_event($rowfail_ids[0]), 'a native update failure changed the event row');
lc_assert(1 === (int) IARF_Cal_Worship_Series_Storage::get($rowfail_recurrence)['revision'], 'a native update failure rewrote the header');
lc_assert(array('START', 'ROLLBACK') === $db->control_calls, 'a native update failure did not roll back exactly once');
lc_assert(array() === array_values(array_filter($db->write_log, static fn($entry) => 'update' === $entry[0] && 'wp_iarf_cal_worship_series' === $entry[1])), 'a native update failure still wrote the marker');

// Marker failure rolls back the native status and leaves no deferred effect.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-cancel-rollback-01')));
$rollback_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$rollback_recurrence = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$rollback_event = $db->find_test_event($rollback_ids[0]);
$rollback_header = IARF_Cal_Worship_Series_Storage::get($rollback_recurrence);
$rollback_links = IARF_Cal_Worship_Relation::for_event($rollback_ids[0]);
$shadow_before = count($GLOBALS['lc_shadow_posts']);
$hooks_before = count($GLOBALS['lc_hooks']);
$db->control_calls = array();
$db->fail_series_update = true;
$rollback_failure = lc_controller()->delete_item(lc_request(array('id' => $rollback_ids[0], 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($rollback_failure), 'an injected marker failure was not reported');
lc_assert(503 === lc_error_status($rollback_failure), 'an injected marker failure did not return 503');
lc_assert(false === ($rollback_failure->get_error_data()['committed'] ?? null), 'an injected marker failure claimed a commit');
lc_assert(true === ($rollback_failure->get_error_data()['rolled_back'] ?? null), 'an injected marker failure did not report a verified rollback');
lc_assert($rollback_event === $db->find_test_event($rollback_ids[0]), 'a marker failure did not roll back the native status');
lc_assert($rollback_header === IARF_Cal_Worship_Series_Storage::get($rollback_recurrence), 'a marker failure did not roll back the header');
lc_assert($rollback_links === IARF_Cal_Worship_Relation::for_event($rollback_ids[0]), 'a marker failure changed relation rows');
lc_assert(array('START', 'ROLLBACK') === $db->control_calls, 'a marker failure did not roll back exactly once');
lc_assert($shadow_before === count($GLOBALS['lc_shadow_posts']), 'a marker failure flushed a deferred shadow post');
lc_assert($hooks_before === count($GLOBALS['lc_hooks']), 'a marker failure dispatched a deferred hook');
lc_assert(0 === (int) $GLOBALS['lc_rejection_notifications'], 'a marker failure sent a rejection notification');

// An unmanaged event keeps the existing hard-delete behaviour, and the
// managed revision argument is refused rather than ignored.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(30, array('recurrence_id' => null)));
$generic = lc_controller()->delete_item(lc_request(array('id' => 30, 'force' => true)));
lc_assert($generic instanceof WP_REST_Response && true === ($generic->get_data()['deleted'] ?? null), 'an unmanaged delete stopped deleting');
lc_assert(null === $db->find_test_event(30), 'an unmanaged delete kept the row');

$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(31, array('recurrence_id' => 'rec-generic')));
$unmanaged_revision = lc_controller()->delete_item(lc_request(array('id' => 31, 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($unmanaged_revision) && 'iarf_cal_worship_series_not_managed' === $unmanaged_revision->get_error_code(), 'an unmanaged delete ignored the managed revision');
lc_assert(400 === lc_error_status($unmanaged_revision), 'an unmanaged managed-revision delete did not return 400');
lc_assert(null !== $db->find_test_event(31), 'an unmanaged managed-revision delete removed the row');

// ---- 18. A managed header blocks a whole-series rebuild after unlink ------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-managed-lock-01')));
$create_data = $created->get_data()['worship_series_receipt'];
$target_id = (int) $create_data['event_ids'][0];
$db->tables['wp_iarf_cal_worship_links'] = array();
IARF_Cal_Worship_Query::reset_request_cache();
$before = $db->find_test_event($target_id);
$blocked = lc_controller()->update_item(lc_request(array('id' => $target_id, 'title' => 'Renamed service')));
lc_assert(is_wp_error($blocked) && 'iarf_cal_worship_series_locked' === $blocked->get_error_code(), 'a managed series was rebuilt after its raw links were removed');
lc_assert(409 === lc_error_status($blocked), 'a managed series rebuild did not return 409');
lc_assert($before === $db->find_test_event($target_id), 'a blocked managed rebuild mutated the event');

// ---- 19. Staff edit-context flags and the bounded managed summary ---------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-flags-01')));
$create_data = $created->get_data()['worship_series_receipt'];
$managed_id = (int) $create_data['event_ids'][0];
$flags = lc_edit_context($db, $managed_id);
lc_assert(true === ($flags['worship_series_locked'] ?? null), 'a managed occurrence was not reported locked');
lc_assert(true === ($flags['worship_occurrence_editable'] ?? null), 'a linked managed occurrence was not reported editable');
lc_assert(true === ($flags['worship_series_managed'] ?? null), 'a managed occurrence was not reported managed');
lc_assert(1 === (int) ($flags['worship_series']['revision'] ?? 0), 'the managed summary lost its revision');
lc_assert(2 === (int) ($flags['worship_series']['occurrence_count'] ?? 0), 'the managed summary lost its slot count');
lc_assert('Europe/Berlin' === ($flags['worship_series']['zone'] ?? ''), 'the managed summary lost its zone');

$db = lc_reset();
lc_seed_occurrence_series($db);
$unmanaged = lc_edit_context($db, 10);
lc_assert(true === ($unmanaged['worship_series_locked'] ?? null), 'a raw-linked series was not reported locked');
lc_assert(true === ($unmanaged['worship_occurrence_editable'] ?? null), 'a linked occurrence was not reported editable');
lc_assert(!isset($unmanaged['worship_series']), 'an unmanaged series invented a managed summary');
$sibling = lc_edit_context($db, 11);
lc_assert(true === ($sibling['worship_series_locked'] ?? null), 'a sibling of a linked series was not reported locked');
lc_assert(false === ($sibling['worship_occurrence_editable'] ?? null), 'an unlinked sibling was reported editable');

$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(
    lc_event_row(20, array('recurrence_id' => 'rec-generic', 'recurrence_type' => 'weekly')),
    lc_event_row(21, array('recurrence_id' => 'rec-generic', 'start_date' => '2026-03-29 09:00:00', 'end_date' => '2026-03-29 10:00:00')),
);
$plain = lc_edit_context($db, 20);
lc_assert(false === ($plain['worship_series_locked'] ?? null), 'a generic series was reported locked');
lc_assert(false === ($plain['worship_occurrence_editable'] ?? null), 'a generic series occurrence was reported editable');
lc_assert(!isset($plain['worship_series']), 'a generic series invented a managed summary');

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-flags-02')));
$managed_id = (int) $created->get_data()['worship_series_receipt']['event_ids'][0];
$db->fail_series_links_lookup = true;
$failed_flags = lc_edit_context($db, $managed_id);
lc_assert(true === ($failed_flags['worship_series_locked'] ?? null), 'a failed series lookup did not fail closed to locked');
lc_assert(false === ($failed_flags['worship_occurrence_editable'] ?? null), 'a failed series lookup did not fail closed to not editable');

$db->fail_series_links_lookup = false;
$db->throw_on_series_read = true;
$thrown_flags = lc_edit_context($db, $managed_id);
lc_assert(true === ($thrown_flags['worship_series_locked'] ?? null), 'a thrown series read did not fail closed to locked');
lc_assert(false === ($thrown_flags['worship_occurrence_editable'] ?? null), 'a thrown series read did not fail closed to not editable');
lc_assert(!isset($thrown_flags['worship_series']), 'a thrown series read leaked a partial managed summary');

$GLOBALS['lc_can_edit'] = false;
$guest_event = IARF_Cal_Helperless_Prepare::prepare($db, $managed_id);
lc_assert(!array_key_exists('worship_series_locked', $guest_event), 'a non-staff edit context leaked the lock flag');
lc_assert(!array_key_exists('worship_series', $guest_event), 'a non-staff edit context leaked the managed summary');
$GLOBALS['lc_can_edit'] = true;

// ---- 20. Registered occurrences with a deadline accept text-only fixes ----
$db = lc_reset();
lc_seed_occurrence_series($db);
$db->tables['wp_iarf_cal_events'][0]['requires_registration'] = 1;
$db->tables['wp_iarf_cal_events'][0]['registration_deadline'] = '2026-03-20 23:00:00';
foreach (array('start_date', 'end_date', 'event_timezone') as $time_field) {
    $before = $db->find_test_event(10);
    $value = 'event_timezone' === $time_field ? 'Europe/Paris' : '2026-03-29 10:00:00';
    $blocked = lc_controller()->update_item(lc_request(array('id' => 10, 'recurrence_scope' => 'occurrence', $time_field => $value)));
    lc_assert(is_wp_error($blocked) && 'iarf_cal_event_occurrence_registration_locked' === $blocked->get_error_code(), 'a registered deadline occurrence accepted a time edit: ' . $time_field);
    lc_assert(409 === lc_error_status($blocked), 'a registered deadline edit did not return 409: ' . $time_field);
    lc_assert($before === $db->find_test_event(10), 'a refused registered deadline edit mutated the event: ' . $time_field);
}
$text_only = lc_controller()->update_item(lc_request(array('id' => 10, 'recurrence_scope' => 'occurrence', 'title' => 'Registered title fix')));
lc_assert($text_only instanceof WP_REST_Response, 'a title-only correction on a registered deadline occurrence was refused');
lc_assert('Registered title fix' === $db->find_test_event(10)['title'], 'a title-only correction did not apply');

// ---- 21. Managed slot identity allows time-only corrections --------------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-slot-identity-01')));
$create_data = $created->get_data()['worship_series_receipt'];
$slot_event = (int) $create_data['event_ids'][0];
$slot_date = (string) $create_data['schedule']['first_start_local'];
$slot_day = substr($slot_date, 0, 10);
$moved = lc_controller()->update_item(lc_request(array(
    'id' => $slot_event,
    'recurrence_scope' => 'occurrence',
    'start_date' => gmdate('Y-m-d', strtotime($slot_day . ' +7 days')) . ' 10:00:00',
)));
lc_assert(is_wp_error($moved) && 'iarf_cal_event_occurrence_slot_identity' === $moved->get_error_code(), 'a managed occurrence was moved to a different local date');
lc_assert(409 === lc_error_status($moved), 'a managed slot date move did not return 409');
$zone_move = lc_controller()->update_item(lc_request(array(
    'id' => $slot_event,
    'recurrence_scope' => 'occurrence',
    'event_timezone' => 'Europe/Paris',
)));
lc_assert(is_wp_error($zone_move) && 'iarf_cal_event_occurrence_slot_identity' === $zone_move->get_error_code(), 'a managed occurrence changed its time zone');
$time_only = lc_controller()->update_item(lc_request(array(
    'id' => $slot_event,
    'recurrence_scope' => 'occurrence',
    'start_date' => $slot_day . ' 10:30:00',
    'end_date' => $slot_day . ' 11:30:00',
    'event_timezone' => 'Europe/Berlin',
)));
lc_assert($time_only instanceof WP_REST_Response, 'a time-only managed occurrence correction was refused (' . (is_wp_error($time_only) ? $time_only->get_error_code() : gettype($time_only)) . ')');
$patched = $db->find_test_event($slot_event);
lc_assert('2026-03-22 09:30:00' === (string) $patched['start_date'], 'a time-only managed correction stored the wrong UTC start', $patched['start_date']);
lc_assert('2026-03-22 10:30:00' === (string) $patched['end_date'], 'a time-only managed correction did not preserve the duration', $patched['end_date']);
$header = IARF_Cal_Worship_Series_Storage::get((string) $create_data['recurrence_id']);
lc_assert($slot_day === $header['slots'][0]['local_date'], 'a time-only correction rewrote the managed slot identity');

// ---- 22. A thrown native read is not a missing row -----------------------
$db = lc_reset();
lc_seed_occurrence_series($db);
$db->throw_on_event_read = true;
$read_error = lc_controller()->delete_item(lc_request(array('id' => 10, 'force' => true)));
lc_assert(is_wp_error($read_error) && 'iarf_cal_event_lock_state_unavailable' === $read_error->get_error_code(), 'a thrown native read was treated as a missing row');
lc_assert(503 === lc_error_status($read_error), 'a thrown native read did not fail closed with 503');
lc_assert($db->find_test_event(10) !== null, 'a thrown native read mutated or removed the event');

// ---- 23. A checked pre-write read failure releases the key ----------------
$db = lc_reset();
$db->fail_series_rows_lookup = true;
$read_failure = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-prewrite-read-01')));
lc_assert(is_wp_error($read_failure) && 'iarf_cal_worship_series_state_unavailable' === $read_failure->get_error_code(), 'a pre-write read failure did not return its checked error');
lc_assert(503 === lc_error_status($read_failure), 'a pre-write read failure did not return 503');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'a pre-write read failure froze the retry key');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'a pre-write read failure wrote an event');
$db->fail_series_rows_lookup = false;
$read_retry = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-prewrite-read-01')));
lc_assert($read_retry instanceof WP_REST_Response, 'the released key did not succeed once the read recovered (' . (is_wp_error($read_retry) ? $read_retry->get_error_code() : gettype($read_retry)) . ')');
lc_assert(2 === count($db->table_rows('wp_iarf_cal_events')), 'the recovered retry did not create the series');

// ---- 24. A failed claim release is a truthful store failure ---------------
$db = lc_reset();
$release_key = 'lifecycle-collision-release-01';
$release_recurrence = IARF_Cal_Worship_Query::series_recurrence_id_for_key($release_key);
$db->tables['wp_iarf_cal_events'][] = lc_event_row(50, array('recurrence_id' => $release_recurrence));
IARF_Request_Idempotency_Store::$fail_release = true;
$store_failure = lc_controller()->create_item(lc_request(lc_series_payload($release_key)));
lc_assert(is_wp_error($store_failure) && 'idempotency_store_failed' === $store_failure->get_error_code(), 'a failed claim release was not reported as a store failure');
lc_assert(503 === lc_error_status($store_failure), 'a failed claim release did not return 503');
lc_assert(true === ($store_failure->get_error_data()['recovery_required'] ?? null), 'a failed claim release did not report recovery state');
lc_assert('processing' === (array_values(IARF_Request_Idempotency_Store::$rows)[0]['state'] ?? ''), 'a failed release silently changed the ledger state');
IARF_Request_Idempotency_Store::$fail_release = false;

// A native-row collision is equally deterministic and names the row IDs.
$db = lc_reset();
$native_key = 'lifecycle-native-collision-01';
$native_recurrence = IARF_Cal_Worship_Query::series_recurrence_id_for_key($native_key);
$db->tables['wp_iarf_cal_events'][] = lc_event_row(70, array('recurrence_id' => $native_recurrence));
$native_first = lc_controller()->create_item(lc_request(lc_series_payload($native_key)));
lc_assert(is_wp_error($native_first) && 'iarf_cal_worship_series_collision' === $native_first->get_error_code(), 'a native-row collision was not reported');
lc_assert(array(70) === array_map('intval', $native_first->get_error_data()['worship_series']['event_ids'] ?? array()), 'a native-row collision did not report its stable IDs');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'a native-row collision froze the retry key');
$native_second = lc_controller()->create_item(lc_request(lc_series_payload($native_key)));
lc_assert(is_wp_error($native_second) && 'iarf_cal_worship_series_collision' === $native_second->get_error_code(), 'a repeated native-row collision became a different outcome');
lc_assert(array(70) === array_map('intval', $native_second->get_error_data()['worship_series']['event_ids'] ?? array()), 'a repeated native-row collision changed its IDs');

// ---- 25. Existing overlapping linked dates refuse a new series ------------
$db = lc_reset();
$db->tables['wp_iarf_cal_events'][] = lc_event_row(40, array(
    'title' => 'Existing service',
    'category_id' => 5,
    'status' => 'approved',
    'recurrence_id' => null,
    'event_type' => 'single',
    'all_day' => 0,
    'start_date' => '2026-03-22 09:00:00',
    'end_date' => '2026-03-22 10:00:00',
));
$db->tables['wp_iarf_cal_worship_links'][] = array('event_id' => 40, 'entity_id' => 100, 'offering_id' => 'live-en', 'language_codes' => null);
$overlap = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-overlap-01')));
lc_assert(is_wp_error($overlap) && 'iarf_cal_worship_series_overlap_conflict' === $overlap->get_error_code(), 'an overlapping linked event did not refuse the series (' . (is_wp_error($overlap) ? $overlap->get_error_code() : gettype($overlap)) . ')');
lc_assert(409 === lc_error_status($overlap), 'an overlap conflict did not return 409');
lc_assert(true === ($overlap->get_error_data()['rolled_back'] ?? null), 'an overlap conflict was not rolled back');
lc_assert(false === ($overlap->get_error_data()['committed'] ?? null), 'an overlap conflict claimed a commit');
$overlap_items = $overlap->get_error_data()['conflicts'] ?? array();
lc_assert(is_array($overlap_items) && 40 === (int) ($overlap_items[0]['event_id'] ?? 0), 'the overlap conflict did not name the existing event');
lc_assert('exact' === (string) ($overlap_items[0]['match'] ?? ''), 'the overlap conflict did not classify the exact slot');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'an overlap conflict did not release the retry key');
lc_assert(1 === count($db->table_rows('wp_iarf_cal_events')), 'an overlap conflict inserted a series row');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_worship_series')), 'an overlap conflict inserted a header');
lc_assert(array() === $GLOBALS['lc_shadow_posts'] && array() === $GLOBALS['lc_hooks'], 'an overlap conflict dispatched an effect');
$db->tables['wp_iarf_cal_worship_links'] = array();
IARF_Cal_Worship_Query::reset_request_cache();
$overlap_retry = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-overlap-01')));
lc_assert($overlap_retry instanceof WP_REST_Response, 'the released overlap key did not create the series after the conflict was removed (' . (is_wp_error($overlap_retry) ? $overlap_retry->get_error_code() : gettype($overlap_retry)) . ')');
lc_assert(3 === count($db->table_rows('wp_iarf_cal_events')), 'the overlap retry did not create exactly two series rows');

// ---- 26. An incomplete overlap read refuses and releases ------------------
$db = lc_reset();
$db->fail_overlap_check = true;
$check_failure = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-overlap-read-01')));
lc_assert(is_wp_error($check_failure) && 'iarf_cal_worship_series_preview_check_unavailable' === $check_failure->get_error_code(), 'an unavailable overlap read was not refused');
lc_assert(503 === lc_error_status($check_failure), 'an unavailable overlap read did not return 503');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'an unavailable overlap read did not release the retry key');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'an unavailable overlap read inserted a row');
$db->fail_overlap_check = false;
$check_retry = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-overlap-read-01')));
lc_assert($check_retry instanceof WP_REST_Response, 'the released overlap-read key did not retry successfully');

// ---- 27. Publication lock order and bounded timeout -----------------------
$db = lc_reset();
$locked_create = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-lock-order-01')));
lc_assert($locked_create instanceof WP_REST_Response, 'the lock-order fixture create failed');
$lock_calls = $db->lock_calls;
lc_assert(count($lock_calls) >= 4, 'the create did not report both advisory locks');
$publication_acquires = array_keys($lock_calls, 'acquire:iarf_worship_publication_0', true);
$publication_releases = array_keys($lock_calls, 'release:iarf_worship_publication_0', true);
$series_acquires = array_keys(array_filter($lock_calls, static fn($call) => 0 === strpos($call, 'acquire:iarf_worship_series_0_')));
$series_releases = array_keys(array_filter($lock_calls, static fn($call) => 0 === strpos($call, 'release:iarf_worship_series_0_')));
lc_assert(1 === count($publication_acquires) && 1 === count($publication_releases), 'the publication lock was not acquired and released exactly once');
lc_assert(1 === count($series_acquires) && 1 === count($series_releases), 'the series lock was not acquired and released exactly once');
lc_assert(0 === (int) $publication_acquires[0], 'the publication lock was not acquired first');
lc_assert($publication_acquires[0] < $series_acquires[0], 'the series lock was acquired before the publication lock');
lc_assert($series_releases[0] < $publication_releases[0], 'the publication lock was released before the series lock');
lc_assert(count($lock_calls) - 1 === (int) $publication_releases[0], 'the publication lock was not released last');

$db = lc_reset();
$db->lock_result = 0;
$lock_timeout = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-lock-timeout-01')));
lc_assert(is_wp_error($lock_timeout) && 'iarf_cal_worship_publication_lock_timeout' === $lock_timeout->get_error_code(), 'a publication lock timeout was not reported');
lc_assert(409 === lc_error_status($lock_timeout), 'a publication lock timeout did not return 409');
lc_assert(true === ($lock_timeout->get_error_data()['retryable'] ?? null), 'a publication lock timeout was not retryable');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows, 'a publication lock timeout consumed a claim');
lc_assert(0 === count($db->table_rows('wp_iarf_cal_events')), 'a publication lock timeout wrote a row');

// ---- 28. Raw JSON rule shape is checked before schema sanitization --------
$db = lc_reset();
$raw_unknown_payload = lc_advanced_payload('lifecycle-raw-rule-unknown-01', array('freq' => 'WEEKLY', 'count' => 2));
$raw_unknown = lc_controller()->create_item(new Lifecycle_Request(
    $raw_unknown_payload,
    array_merge($raw_unknown_payload, array('worship_recurrence_rule' => array('freq' => 'WEEKLY', 'count' => 2, 'byweekdays' => array(7))))
));
lc_assert(is_wp_error($raw_unknown) && 'iarf_cal_worship_recurrence_rule_unknown_key' === $raw_unknown->get_error_code(), 'a sanitized-away unknown rule key was accepted');
lc_assert(400 === lc_error_status($raw_unknown), 'an unknown raw rule key did not return 400');
lc_assert('byweekdays' === ($raw_unknown->get_error_data()['field'] ?? ''), 'an unknown raw rule key named the wrong field');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows && 0 === count($db->table_rows('wp_iarf_cal_events')), 'an unknown raw rule key had effects');

$db = lc_reset();
$sanitized_ordinal = array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 7, 'ordinal' => 1)), 'count' => 1);
$raw_ordinal_payload = lc_advanced_payload('lifecycle-raw-rule-unknown-02', $sanitized_ordinal);
$raw_ordinal = lc_controller()->create_item(new Lifecycle_Request(
    $raw_ordinal_payload,
    array_merge($raw_ordinal_payload, array('worship_recurrence_rule' => array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 7, 'ordinal' => 1, 'zone' => 'UTC')), 'count' => 1)))
));
lc_assert(is_wp_error($raw_ordinal) && 'iarf_cal_worship_recurrence_rule_unknown_key' === $raw_ordinal->get_error_code(), 'a nested unknown rule key was accepted');
lc_assert('byordinal.zone' === ($raw_ordinal->get_error_data()['field'] ?? ''), 'a nested unknown rule key named the wrong field');

$db = lc_reset();
$raw_valid_payload = lc_advanced_payload('lifecycle-raw-rule-valid-01', array('freq' => 'DAILY', 'count' => 2));
$raw_valid = lc_controller()->create_item(new Lifecycle_Request($raw_valid_payload, $raw_valid_payload));
lc_assert($raw_valid instanceof WP_REST_Response, 'a matching raw rule object was refused (' . (is_wp_error($raw_valid) ? $raw_valid->get_error_code() : gettype($raw_valid)) . ')');

// ---- 29. Linked series take access only from typed catalogue links ---------
$db = lc_reset();
$legacy_room_payload = lc_series_payload('lifecycle-direct-link-legacy-01');
$legacy_room_payload['online_link'] = 'https://zoom.us/j/123456789';
$legacy_room = lc_controller()->create_item(lc_request($legacy_room_payload));
lc_assert(is_wp_error($legacy_room) && 'iarf_cal_worship_series_direct_link_unsupported' === $legacy_room->get_error_code(), 'a legacy weekly series accepted a plain direct room URL');
lc_assert(400 === lc_error_status($legacy_room), 'a legacy direct room URL did not return 400');
lc_assert('online_link' === ($legacy_room->get_error_data()['field'] ?? ''), 'a legacy direct room URL named the wrong field');
lc_assert(false === strpos($legacy_room->get_error_message(), '123456789'), 'a direct room error echoed the supplied URL');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows && 0 === count($db->table_rows('wp_iarf_cal_events')), 'a refused legacy room URL had effects');

$db = lc_reset();
$plain_access_payload = lc_series_payload('lifecycle-direct-link-legacy-02');
$plain_access_payload['online_link'] = 'https://example.test/live';
$plain_access = lc_controller()->create_item(lc_request($plain_access_payload));
lc_assert(is_wp_error($plain_access) && 'iarf_cal_worship_series_direct_link_unsupported' === $plain_access->get_error_code(), 'a legacy weekly series accepted a non-empty native online_link');
lc_assert('online_link' === ($plain_access->get_error_data()['field'] ?? ''), 'a plain native online_link named the wrong field');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows && 0 === count($db->table_rows('wp_iarf_cal_events')), 'a refused plain online_link had effects');

$db = lc_reset();
$structured_room_payload = lc_advanced_payload('lifecycle-direct-link-structured-01', array('freq' => 'WEEKLY', 'count' => 2));
$structured_room_payload['online_link'] = 'https://meet.google.com/abc-defg-hij';
$structured_room = lc_controller()->create_item(lc_request($structured_room_payload));
lc_assert(is_wp_error($structured_room) && 'iarf_cal_worship_series_direct_link_unsupported' === $structured_room->get_error_code(), 'a structured series accepted a plain direct room URL');
lc_assert('online_link' === ($structured_room->get_error_data()['field'] ?? ''), 'a structured direct room URL named the wrong field');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows && 0 === count($db->table_rows('wp_iarf_cal_events')), 'a refused structured room URL had effects');

$db = lc_reset();
$override_payload = lc_series_payload('lifecycle-direct-link-legacy-03');
$override_payload['use_override_link'] = true;
$override_payload['override_link'] = 'https://example.test/room';
$override = lc_controller()->create_item(lc_request($override_payload));
lc_assert(is_wp_error($override) && 'iarf_cal_worship_series_direct_link_unsupported' === $override->get_error_code(), 'a legacy weekly series accepted a non-empty override link');
lc_assert('override_link' === ($override->get_error_data()['field'] ?? ''), 'an override link named the wrong field');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows && 0 === count($db->table_rows('wp_iarf_cal_events')), 'a refused override link had effects');

$db = lc_reset();
$credential_payload = lc_advanced_payload('lifecycle-direct-link-structured-02', array('freq' => 'WEEKLY', 'count' => 2));
$credential_payload['description'] = 'Join at https://example.test/room?pwd=secret';
$credential = lc_controller()->create_item(lc_request($credential_payload));
lc_assert(is_wp_error($credential) && 'iarf_cal_worship_series_direct_link_unsupported' === $credential->get_error_code(), 'a structured series accepted a credential-bearing embedded URL');
lc_assert('description' === ($credential->get_error_data()['field'] ?? ''), 'a credential-bearing embedded URL named the wrong field');
lc_assert(false === strpos($credential->get_error_message(), 'secret'), 'a credential error echoed the supplied value');
lc_assert(array() === IARF_Request_Idempotency_Store::$rows && 0 === count($db->table_rows('wp_iarf_cal_events')), 'a refused embedded credential had effects');

// An ordinary informative link is not a room and remains publishable.
$db = lc_reset();
$benign_payload = lc_advanced_payload('lifecycle-direct-link-structured-03', array('freq' => 'WEEKLY', 'count' => 2));
$benign_payload['description'] = 'More about the community: https://example.test/about';
$benign = lc_controller()->create_item(lc_request($benign_payload));
lc_assert($benign instanceof WP_REST_Response, 'a structured series refused a benign informative link (' . (is_wp_error($benign) ? $benign->get_error_code() : gettype($benign)) . ')');

// A managed occurrence correction may not add a room address or credential.
$db = lc_reset();
lc_seed_occurrence_series($db);
$before_unsafe_correction = $db->find_test_event(10);
$unsafe_correction = lc_controller()->update_item(lc_request(lc_occurrence_params(array(
    'title' => 'Corrected service',
    'description' => 'Join at https://zoom.us/j/987654321',
))));
lc_assert(is_wp_error($unsafe_correction) && 'iarf_cal_worship_series_direct_link_unsupported' === $unsafe_correction->get_error_code(), 'an occurrence correction accepted a direct room URL');
lc_assert('description' === ($unsafe_correction->get_error_data()['field'] ?? ''), 'an unsafe occurrence correction named the wrong field');
lc_assert($before_unsafe_correction === $db->find_test_event(10), 'a refused unsafe correction mutated the occurrence');
$safe_correction = lc_controller()->update_item(lc_request(lc_occurrence_params(array(
    'title' => 'Corrected service',
    'description' => 'Read more at https://example.test/about',
))));
lc_assert($safe_correction instanceof WP_REST_Response, 'a safe occurrence correction was refused (' . (is_wp_error($safe_correction) ? $safe_correction->get_error_code() : gettype($safe_correction)) . ')');
lc_assert('Read more at https://example.test/about' === $db->find_test_event(10)['description'], 'a safe correction did not store its informative link');

// A link-only write on a recurring date must not publish an unsafe stored
// description that predates this privacy rule.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(70, array(
    'recurrence_id' => 'rec-link-only-unsafe',
    'recurrence_type' => 'weekly',
    'description' => 'Join at https://example.test/room?pwd=stored-secret',
    'online_link' => '',
)));
IARF_Cal_Worship_Query::reset_request_cache();
$unsafe_edit = lc_edit_context($db, 70);
$unsafe_link_only = lc_controller()->update_item(lc_request(array(
    'id' => 70,
    'worship_links' => array(array('entity_id' => 100, 'offering_id' => 'live-en')),
    'worship_revision' => (string) ($unsafe_edit['worship_revision'] ?? ''),
)));
lc_assert(is_wp_error($unsafe_link_only) && 'iarf_cal_worship_series_direct_link_unsupported' === $unsafe_link_only->get_error_code(), 'a link-only write published an unsafe stored description');
lc_assert('description' === ($unsafe_link_only->get_error_data()['field'] ?? ''), 'an unsafe link-only write named the wrong field');
lc_assert(0 === count(IARF_Cal_Worship_Relation::for_event(70)), 'a refused link-only write stored a relation');

$db->tables['wp_iarf_cal_events'][] = lc_event_row(72, array(
    'recurrence_id' => 'rec-link-only-native-access',
    'recurrence_type' => 'weekly',
    'description' => 'Safe description',
    'online_link' => 'https://zoom.us/j/111222333',
));
IARF_Cal_Worship_Query::reset_request_cache();
$native_edit = lc_edit_context($db, 72);
$native_link_only = lc_controller()->update_item(lc_request(array(
    'id' => 72,
    'worship_links' => array(array('entity_id' => 100, 'offering_id' => 'live-en')),
    'worship_revision' => (string) ($native_edit['worship_revision'] ?? ''),
)));
lc_assert(is_wp_error($native_link_only) && 'iarf_cal_worship_series_direct_link_unsupported' === $native_link_only->get_error_code(), 'a link-only write published a stored native room URL');
lc_assert('online_link' === ($native_link_only->get_error_data()['field'] ?? ''), 'a stored native room URL named the wrong field');
lc_assert(0 === count(IARF_Cal_Worship_Relation::for_event(72)), 'a refused native-access link-only write stored a relation');

$db->tables['wp_iarf_cal_events'][] = lc_event_row(71, array(
    'recurrence_id' => 'rec-link-only-safe',
    'recurrence_type' => 'weekly',
    'description' => 'More at https://example.test/about',
    'online_link' => '',
));
IARF_Cal_Worship_Query::reset_request_cache();
$safe_edit = lc_edit_context($db, 71);
$safe_link_only = lc_controller()->update_item(lc_request(array(
    'id' => 71,
    'worship_links' => array(array('entity_id' => 100, 'offering_id' => 'live-en')),
    'worship_revision' => (string) ($safe_edit['worship_revision'] ?? ''),
)));
lc_assert($safe_link_only instanceof WP_REST_Response, 'a link-only write refused a benign stored description (' . (is_wp_error($safe_link_only) ? $safe_link_only->get_error_code() : gettype($safe_link_only)) . ')');
lc_assert(1 === count(IARF_Cal_Worship_Relation::for_event(71)), 'a safe link-only write did not store its relation');

// ---- 30. Unavailable managed metadata blocks destructive recurrence ------
function lc_set_series_store_available($available) {
    $GLOBALS['lc_options']['iarf_cal_worship_series_schema_version'] = $available ? '1' : '';
}

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-outage-legacy-01')));
$outage_legacy_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$outage_legacy_recurrence = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$legacy_row_before = $db->find_test_event($outage_legacy_ids[0]);
$legacy_header_before = IARF_Cal_Worship_Series_Storage::get($outage_legacy_recurrence);
lc_set_series_store_available(false);
$db->control_calls = array();
$outage_delete = lc_controller()->delete_item(lc_request(array('id' => $outage_legacy_ids[0], 'force' => true, 'worship_series_revision' => 1)));
lc_assert(is_wp_error($outage_delete) && 'iarf_cal_worship_series_state_unavailable' === $outage_delete->get_error_code(), 'a linked recurring delete did not fail closed during a metadata outage');
lc_assert(503 === lc_error_status($outage_delete), 'a linked recurring delete outage did not return 503');
lc_assert(array() === $db->control_calls, 'a blocked recurring delete opened a transaction');
lc_assert($legacy_row_before === $db->find_test_event($outage_legacy_ids[0]), 'a blocked recurring delete changed the row');
$legacy_row_before = $db->find_test_event($outage_legacy_ids[0]);
$outage_update = lc_controller()->update_item(lc_request(array('id' => $outage_legacy_ids[0], 'title' => 'Renamed during outage')));
lc_assert(is_wp_error($outage_update) && 'iarf_cal_worship_series_state_unavailable' === $outage_update->get_error_code(), 'a linked recurring rebuild did not fail closed during a metadata outage');
lc_assert(503 === lc_error_status($outage_update), 'a linked recurring rebuild outage did not return 503');
lc_assert($legacy_row_before === $db->find_test_event($outage_legacy_ids[0]), 'a blocked recurring rebuild changed the row');
lc_set_series_store_available(true);
lc_assert($legacy_header_before === IARF_Cal_Worship_Series_Storage::get($outage_legacy_recurrence), 'a blocked outage write changed the header');

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_advanced_payload('lifecycle-outage-structured-01', array('freq' => 'WEEKLY', 'count' => 2))));
$outage_structured_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$outage_structured_recurrence = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_advanced_payload('lifecycle-outage-structured-01', array('freq' => 'WEEKLY', 'count' => 2))));
$outage_structured_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$outage_structured_recurrence = (string) $created->get_data()['worship_series_receipt']['recurrence_id'];
$structured_linked_row_before = $db->find_test_event($outage_structured_ids[0]);
lc_set_series_store_available(false);
$structured_linked_delete = lc_controller()->delete_item(lc_request(array('id' => $outage_structured_ids[0], 'force' => true)));
lc_assert(is_wp_error($structured_linked_delete) && 'iarf_cal_worship_series_state_unavailable' === $structured_linked_delete->get_error_code(), 'a linked structured delete was not blocked during an outage');
lc_assert($structured_linked_row_before === $db->find_test_event($outage_structured_ids[0]), 'a linked structured delete changed its row during an outage');
$structured_linked_update = lc_controller()->update_item(lc_request(array('id' => $outage_structured_ids[0], 'title' => 'Structured during outage')));
lc_assert(is_wp_error($structured_linked_update) && 'iarf_cal_worship_series_state_unavailable' === $structured_linked_update->get_error_code(), 'a linked structured rebuild was not blocked during an outage');
lc_assert($structured_linked_row_before === $db->find_test_event($outage_structured_ids[0]), 'a linked structured rebuild changed its row during an outage');
lc_set_series_store_available(true);
lc_assert(1 === (int) IARF_Cal_Worship_Series_Storage::get($outage_structured_recurrence)['revision'], 'a blocked structured outage write changed the managed header');

$db->tables['wp_iarf_cal_worship_links'] = array();
IARF_Cal_Worship_Query::reset_request_cache();
$structured_row_before = $db->find_test_event($outage_structured_ids[0]);
lc_set_series_store_available(false);
$structured_delete = lc_controller()->delete_item(lc_request(array('id' => $outage_structured_ids[0], 'force' => true)));
lc_assert(is_wp_error($structured_delete) && 'iarf_cal_worship_series_state_unavailable' === $structured_delete->get_error_code(), 'a managed formerly-linked delete was not blocked during an outage');
lc_assert($structured_row_before === $db->find_test_event($outage_structured_ids[0]), 'a managed formerly-linked delete hard-deleted its row during an outage');
$structured_update = lc_controller()->update_item(lc_request(array('id' => $outage_structured_ids[0], 'title' => 'Rebuilt during outage')));
lc_assert(is_wp_error($structured_update) && 'iarf_cal_worship_series_state_unavailable' === $structured_update->get_error_code(), 'a managed formerly-linked rebuild was not blocked during an outage');
lc_assert($structured_row_before === $db->find_test_event($outage_structured_ids[0]), 'a managed formerly-linked rebuild changed its row during an outage');
lc_set_series_store_available(true);
lc_assert(1 === (int) IARF_Cal_Worship_Series_Storage::get($outage_structured_recurrence)['revision'], 'a blocked outage write changed the managed header');

// A healthy store leaves an ordinary generic series deletable and rebuildable.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(60, array('recurrence_id' => 'rec-generic-healthy', 'recurrence_type' => 'weekly')));
$generic_delete = lc_controller()->delete_item(lc_request(array('id' => 60, 'force' => true)));
lc_assert($generic_delete instanceof WP_REST_Response && true === ($generic_delete->get_data()['deleted'] ?? null), 'a healthy generic series stopped deleting');
lc_assert(null === $db->find_test_event(60), 'a healthy generic delete kept the row');

$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(61, array('recurrence_id' => 'rec-generic-healthy-2', 'recurrence_type' => 'weekly')));
$generic_update = lc_controller()->update_item(lc_request(array(
    'id' => 61,
    'title' => 'Renamed generic',
    'description' => 'Updated description',
    'event_timezone' => 'Europe/Berlin',
    'category_id' => 5,
    'organiser_type' => 'community',
    'location_type' => 'online',
    'online_link' => 'https://example.test/live',
    'start_date' => '2026-03-22 10:00:00',
    'end_date' => '2026-03-22 11:00:00',
)));
lc_assert($generic_update instanceof WP_REST_Response, 'a healthy generic series rebuild failed (' . (is_wp_error($generic_update) ? $generic_update->get_error_code() : gettype($generic_update)) . ')');

// While the store is unverified (first-request install, awaiting its retry),
// a readable table with no header row for this series proves it generic: a
// managed series always has its header. The generic series stays deletable.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(62, array('recurrence_id' => 'rec-generic-outage', 'recurrence_type' => 'weekly')));
lc_set_series_store_available(false);
$generic_unverified = lc_controller()->delete_item(lc_request(array('id' => 62, 'force' => true)));
lc_assert($generic_unverified instanceof WP_REST_Response && true === ($generic_unverified->get_data()['deleted'] ?? null), 'a generic series was blocked while the store was unverified but its table had no header for it');
lc_assert(null === $db->find_test_event(62), 'a generic delete kept its row while the store was unverified');
lc_set_series_store_available(true);

// When the unverified table cannot be read, identity is unknown: fail closed.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(64, array('recurrence_id' => 'rec-generic-unreadable', 'recurrence_type' => 'weekly')));
$generic_row_before = $db->find_test_event(64);
lc_set_series_store_available(false);
$db->throw_on_series_read = true;
$generic_outage = lc_controller()->delete_item(lc_request(array('id' => 64, 'force' => true)));
$db->throw_on_series_read = false;
lc_assert(is_wp_error($generic_outage) && 'iarf_cal_worship_series_state_unavailable' === $generic_outage->get_error_code(), 'a destructive recurring delete was allowed when the unverified series table could not be read');
lc_assert($generic_row_before === $db->find_test_event(64), 'a blocked outage delete changed the generic row');
lc_set_series_store_available(true);

// An identity format the store never writes cannot have a header: generic.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(65, array('recurrence_id' => 'Legacy_Series.1', 'recurrence_type' => 'weekly')));
$legacy_format_delete = lc_controller()->delete_item(lc_request(array('id' => 65, 'force' => true)));
lc_assert($legacy_format_delete instanceof WP_REST_Response && true === ($legacy_format_delete->get_data()['deleted'] ?? null), 'a generic series with a legacy identity format could not be deleted');

// A table proven absent is the one safe unmanaged state: no header can exist.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(63, array('recurrence_id' => 'rec-generic-no-table', 'recurrence_type' => 'weekly')));
unset($db->tables['wp_iarf_cal_worship_series']);
lc_set_series_store_available(false);
$no_table_delete = lc_controller()->delete_item(lc_request(array('id' => 63, 'force' => true)));
lc_assert($no_table_delete instanceof WP_REST_Response && true === ($no_table_delete->get_data()['deleted'] ?? null), 'a generic series was blocked when the managed table is proven absent');
lc_assert(null === $db->find_test_event(63), 'a generic series delete kept its row when the managed table is absent');

// A persisted structured recurrence keeps durable identity even when the
// managed table is proven absent, so it must not be rebuilt or hard-deleted.
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(64, array('recurrence_id' => 'rec-structured-no-table', 'recurrence_type' => 'structured')));
$structured_no_table_before = $db->find_test_event(64);
$structured_no_table_delete = lc_controller()->delete_item(lc_request(array('id' => 64, 'force' => true)));
lc_assert(is_wp_error($structured_no_table_delete) && 'iarf_cal_worship_series_locked' === $structured_no_table_delete->get_error_code(), 'a structured series hard-deleted when the managed table is proven absent');
lc_assert(409 === lc_error_status($structured_no_table_delete), 'a blocked structured no-table delete did not return 409');
lc_assert($structured_no_table_before === $db->find_test_event(64), 'a blocked structured no-table delete changed its row');
$structured_no_table_update = lc_controller()->update_item(lc_request(array('id' => 64, 'title' => 'Rebuilt without metadata')));
lc_assert(is_wp_error($structured_no_table_update) && 'iarf_cal_worship_series_locked' === $structured_no_table_update->get_error_code(), 'a structured series rebuilt when the managed table is proven absent');
lc_assert($structured_no_table_before === $db->find_test_event(64), 'a blocked structured no-table rebuild changed its row');

// A raw worship relation is enough to block a hard delete even when the
// managed table is absent and the series type is generic.
$db->tables['wp_iarf_cal_events'] = array(lc_event_row(65, array('recurrence_id' => 'rec-raw-links-no-table', 'recurrence_type' => 'weekly')));
$db->tables['wp_iarf_cal_worship_links'] = array(array('event_id' => 65, 'entity_id' => 100, 'offering_id' => 'live-en', 'language_codes' => null));
IARF_Cal_Worship_Query::reset_request_cache();
$raw_link_before = $db->find_test_event(65);
$raw_link_delete = lc_controller()->delete_item(lc_request(array('id' => 65, 'force' => true)));
lc_assert(is_wp_error($raw_link_delete) && 'iarf_cal_worship_series_locked' === $raw_link_delete->get_error_code(), 'a recurring row with raw links hard-deleted when the managed table is absent');
lc_assert($raw_link_before === $db->find_test_event(65), 'a blocked raw-link no-table delete changed its row');
lc_set_series_store_available(true);

// ---- 31. Restoring one retained cancelled managed occurrence ---------------
function lc_future_series_payload($key, $overrides = array()) {
    $day = gmdate('Y-m-d', strtotime('+30 days'));
    return lc_series_payload($key, array_merge(array(
        'event_timezone' => 'UTC',
        'start_date' => $day . ' 10:00:00',
        'end_date' => $day . ' 11:00:00',
    ), $overrides));
}
function lc_restore_params($event_id, $revision, $overrides = array()) {
    return array_merge(array(
        'id' => (int) $event_id,
        'recurrence_scope' => 'restore_occurrence',
        'worship_series_revision' => (int) $revision,
    ), $overrides);
}
function lc_cancel_for_restore($event_id, $revision) {
    $cancelled = lc_controller()->delete_item(lc_request(array(
        'id' => (int) $event_id,
        'force' => true,
        'worship_series_revision' => (int) $revision,
    )));
    lc_assert($cancelled instanceof WP_REST_Response, 'the restore fixture cancellation failed (' . (is_wp_error($cancelled) ? $cancelled->get_error_code() : gettype($cancelled)) . ')');
    return $cancelled;
}

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-01')));
lc_assert($created instanceof WP_REST_Response, 'the restore fixture series failed (' . (is_wp_error($created) ? $created->get_error_code() : gettype($created)) . ')');
$restore_receipt = $created->get_data()['worship_series_receipt'];
$restore_recurrence = (string) $restore_receipt['recurrence_id'];
$restore_ids = array_map('intval', $restore_receipt['event_ids']);
$restore_target = $restore_ids[0];
$restore_sibling = $restore_ids[1];
$restore_links_before = IARF_Cal_Worship_Relation::for_event($restore_target);
$restore_sibling_before = $db->find_test_event($restore_sibling);
$restore_rows_before = count($db->table_rows('wp_iarf_cal_events'));
lc_cancel_for_restore($restore_target, 1);
$trash_row = $db->find_test_event($restore_target);
lc_assert('trash' === (string) $trash_row['status'], 'the restore fixture did not cancel its row');

// The staff edit context of a retained cancelled row reports the lifecycle
// state, the bounded slot list and a preflight restore flag only.
$trash_context = lc_edit_context($db, $restore_target);
lc_assert(true === ($trash_context['worship_series_managed'] ?? null), 'the cancelled row lost its managed flag');
lc_assert(true === ($trash_context['worship_series_locked'] ?? null), 'the cancelled row was not reported locked');
lc_assert(false === ($trash_context['worship_occurrence_editable'] ?? null), 'a cancelled occurrence was reported editable');
lc_assert(true === ($trash_context['worship_occurrence_restorable'] ?? null), 'a future cancelled occurrence was not reported restorable');
lc_assert(2 === (int) ($trash_context['worship_series']['revision'] ?? 0), 'the cancelled edit context lost the current revision');
$trash_slots = $trash_context['worship_series']['slots'] ?? array();
lc_assert(2 === count($trash_slots), 'the bounded slot list is incomplete');
lc_assert($restore_target === (int) $trash_slots[0]['event_id'] && true === $trash_slots[0]['cancelled'], 'the cancelled slot is not reported first');
lc_assert($restore_sibling === (int) $trash_slots[1]['event_id'] && false === $trash_slots[1]['cancelled'], 'the active sibling slot is wrong');
lc_assert(array('local_date', 'event_id', 'cancelled') === array_keys($trash_slots[0]), 'the bounded slot list added fields');

// A trashed managed occurrence is readable in staff edit context only.
$GLOBALS['lc_can_edit'] = false;
$public_trash = lc_controller()->get_item(lc_request(array('id' => $restore_target, 'context' => 'edit')));
lc_assert(is_wp_error($public_trash) && 404 === lc_error_status($public_trash), 'a non-staff edit read exposed a cancelled managed row');
$public_view = lc_controller()->get_item(lc_request(array('id' => $restore_target, 'context' => 'view')));
lc_assert(is_wp_error($public_view) && 404 === lc_error_status($public_view), 'a public view exposed a cancelled managed row');
$GLOBALS['lc_can_edit'] = true;
$staff_trash = lc_controller()->get_item(lc_request(array('id' => $restore_target, 'context' => 'edit')));
lc_assert($staff_trash instanceof WP_REST_Response, 'staff could not read the retained cancelled occurrence');
$staff_trash_data = $staff_trash->get_data();
lc_assert('trash' === ($staff_trash_data['status'] ?? ''), 'the staff read lost the trashed status');
lc_assert(true === ($staff_trash_data['worship_occurrence_restorable'] ?? null), 'the staff read lost the restore flag');
lc_assert(false === ($staff_trash_data['worship_occurrence_editable'] ?? null), 'the staff read reported the trashed row editable');

// Closed request: only the operation and its revision are mutable inputs.
$missing_revision = lc_controller()->update_item(lc_request(array('id' => $restore_target, 'recurrence_scope' => 'restore_occurrence')));
lc_assert(is_wp_error($missing_revision) && 'iarf_cal_worship_series_revision_required' === $missing_revision->get_error_code(), 'a restore without a revision was not refused');
lc_assert(400 === lc_error_status($missing_revision), 'a restore without a revision did not return 400');
$extra_field = lc_controller()->update_item(lc_request(lc_restore_params($restore_target, 2, array('title' => 'Renamed by restore'))));
lc_assert(is_wp_error($extra_field) && 'iarf_cal_worship_series_restore_field_unsupported' === $extra_field->get_error_code(), 'a restore accepted another mutable field');
lc_assert(array('title') === ($extra_field->get_error_data()['fields'] ?? array()), 'a refused restore named the wrong field');
lc_assert('trash' === (string) $db->find_test_event($restore_target)['status'], 'a refused restore changed the row');

$GLOBALS['lc_can_edit'] = false;
$nonstaff_restore = lc_controller()->update_item(lc_request(lc_restore_params($restore_target, 2)));
lc_assert(is_wp_error($nonstaff_restore) && 403 === lc_error_status($nonstaff_restore), 'a non-staff restore was not refused');
$GLOBALS['lc_can_edit'] = true;
lc_assert('trash' === (string) $db->find_test_event($restore_target)['status'], 'a non-staff restore changed the row');

// A stale revision is a conflict before any row or header write.
$stale_restore = lc_controller()->update_item(lc_request(lc_restore_params($restore_target, 1)));
lc_assert(is_wp_error($stale_restore) && 'iarf_cal_worship_series_revision_conflict' === $stale_restore->get_error_code(), 'a stale restore revision was not refused');
lc_assert(409 === lc_error_status($stale_restore), 'a stale restore revision did not return 409');
lc_assert(2 === (int) ($stale_restore->get_error_data()['current_revision'] ?? 0), 'a stale restore reported the wrong revision');
lc_assert('trash' === (string) $db->find_test_event($restore_target)['status'], 'a stale restore changed the row');

// The restore takes the site publication lock before the series lock and
// releases them in the reverse order, matching the managed create order.
$db->lock_calls = array();
$db->control_calls = array();
$write_log_before_restore = count($db->write_log);
$restore = lc_controller()->update_item(lc_request(lc_restore_params($restore_target, 2)));
lc_assert($restore instanceof WP_REST_Response, 'a valid restore failed (' . (is_wp_error($restore) ? $restore->get_error_code() . ': ' . $restore->get_error_message() . ' ' . wp_json_encode($restore->get_error_data()) : gettype($restore)) . ')');
$restore_data = $restore->get_data();
lc_assert(true === ($restore_data['restored'] ?? null), 'a restore did not report restoration');
lc_assert(false === ($restore_data['already_restored'] ?? null), 'a fresh restore reported a replay');
lc_assert($restore_target === (int) ($restore_data['id'] ?? 0), 'a restore reported a different event ID');
lc_assert(false === ($restore_data['notifications_sent'] ?? null), 'a restore claimed a notification');
lc_assert(3 === (int) ($restore_data['worship_series']['revision'] ?? 0), 'a restore did not advance the revision');
lc_assert(0 === (int) ($restore_data['worship_series']['cancelled_count'] ?? -1), 'a restore kept a cancellation marker');
$restore_lock_calls = $db->lock_calls;
$publication_acquire = array_keys($restore_lock_calls, 'acquire:iarf_worship_publication_0', true);
$series_acquire = array_keys(array_filter($restore_lock_calls, static fn($call) => 0 === strpos($call, 'acquire:iarf_worship_series_0_')));
$publication_release = array_keys($restore_lock_calls, 'release:iarf_worship_publication_0', true);
$series_release = array_keys(array_filter($restore_lock_calls, static fn($call) => 0 === strpos($call, 'release:iarf_worship_series_0_')));
lc_assert(1 === count($publication_acquire) && 1 === count($series_acquire), 'the restore did not take both advisory locks once');
lc_assert($publication_acquire[0] < $series_acquire[0], 'the restore took the series lock before the publication lock');
lc_assert($series_release[0] < $publication_release[0], 'the restore released the publication lock before the series lock');
lc_assert(array('START', 'COMMIT') === $db->control_calls, 'a restore did not own exactly one transaction');

$restored_row = $db->find_test_event($restore_target);
lc_assert('approved' === (string) $restored_row['status'], 'a restore did not approve the native row');
lc_assert($restore_target === (int) $restored_row['id'], 'a restore changed the native ID');
lc_assert((string) $trash_row['start_date'] === (string) $restored_row['start_date'], 'a restore changed the native start');
lc_assert($restore_sibling_before === $db->find_test_event($restore_sibling), 'a restore changed the sibling row');
lc_assert($restore_links_before === IARF_Cal_Worship_Relation::for_event($restore_target), 'a restore changed the retained links');
lc_assert($restore_rows_before === count($db->table_rows('wp_iarf_cal_events')), 'a restore added or removed a native row');
$restored_header = IARF_Cal_Worship_Series_Storage::get($restore_recurrence);
lc_assert(3 === (int) $restored_header['revision'], 'a restore stored the wrong revision');
lc_assert(false === $restored_header['slots'][0]['cancelled'], 'a restore did not clear the slot marker');
lc_assert($restore_target === (int) $restored_header['slots'][0]['event_id'], 'a restore changed the slot event ID');
$restore_writes = array_slice($db->write_log, $write_log_before_restore);
lc_assert(array() === array_values(array_filter($restore_writes, static fn($entry) => 'delete' === $entry[0])), 'a restore deleted a row');
lc_assert(array() === array_filter($restore_writes, static fn($entry) => 'insert' === $entry[0]), 'a restore inserted a new row');

// A repeated request at the current revision is a read-only success.
$control_before_repeat = $db->control_calls;
$repeat_restore = lc_controller()->update_item(lc_request(lc_restore_params($restore_target, 3)));
lc_assert($repeat_restore instanceof WP_REST_Response, 'a repeated restore failed');
lc_assert(true === ($repeat_restore->get_data()['already_restored'] ?? null), 'a repeated restore was not a no-op');
lc_assert(3 === (int) ($repeat_restore->get_data()['worship_series']['revision'] ?? 0), 'a repeated restore moved the revision');
lc_assert($control_before_repeat === $db->control_calls, 'a repeated restore opened a transaction');
lc_assert($restored_row === $db->find_test_event($restore_target), 'a repeated restore rewrote the row');

// ---- 32. Restore refusals are quiet and fail closed ----------------------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-refuse-01')));
$refuse_receipt = $created->get_data()['worship_series_receipt'];
$refuse_recurrence = (string) $refuse_receipt['recurrence_id'];
$refuse_target = (int) $refuse_receipt['event_ids'][0];
lc_cancel_for_restore($refuse_target, 1);

// A retained link that is no longer a published eligible offering refuses.
$db->tables['wp_iarf_cal_worship_links'] = array_values(array_map(
    static function ($row) use ($refuse_target) {
        if ((int) $row['event_id'] === $refuse_target) {
            $row['offering_id'] = 'live-unknown';
        }
        return $row;
    },
    $db->tables['wp_iarf_cal_worship_links']
));
IARF_Cal_Worship_Query::reset_request_cache();
$stale_link_restore = lc_controller()->update_item(lc_request(lc_restore_params($refuse_target, 2)));
lc_assert(is_wp_error($stale_link_restore) && 'iarf_cal_worship_unknown_offering' === $stale_link_restore->get_error_code(), 'a restore accepted a stale retained link');
lc_assert('trash' === (string) $db->find_test_event($refuse_target)['status'], 'a stale-link restore changed the row');

// A retained occurrence without any link cannot be restored here.
$db->tables['wp_iarf_cal_worship_links'] = array_values(array_filter(
    $db->tables['wp_iarf_cal_worship_links'],
    static fn($row) => (int) $row['event_id'] !== $refuse_target
));
IARF_Cal_Worship_Query::reset_request_cache();
$unlinked_restore = lc_controller()->update_item(lc_request(lc_restore_params($refuse_target, 2)));
lc_assert(is_wp_error($unlinked_restore) && 'iarf_cal_worship_series_restore_links_required' === $unlinked_restore->get_error_code(), 'a restore without links was not refused');
lc_assert(409 === lc_error_status($unlinked_restore), 'a linkless restore did not return 409');

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-refuse-02')));
$refuse_two = $created->get_data()['worship_series_receipt'];
$refuse_two_target = (int) $refuse_two['event_ids'][0];
lc_cancel_for_restore($refuse_two_target, 1);

// A retained access route in the stored public fields refuses the republication.
foreach ($db->tables['wp_iarf_cal_events'] as &$privacy_row) {
    if ((int) $privacy_row['id'] === $refuse_two_target) {
        $privacy_row['description'] = 'Join at https://zoom.us/j/987654321';
    }
}
unset($privacy_row);
$privacy_restore = lc_controller()->update_item(lc_request(lc_restore_params($refuse_two_target, 2)));
lc_assert(is_wp_error($privacy_restore) && 'iarf_cal_worship_series_direct_link_unsupported' === $privacy_restore->get_error_code(), 'a restore republished an unsafe stored access route');

// A source-owned or registration-bearing occurrence is refused.
foreach ($db->tables['wp_iarf_cal_events'] as &$scope_row) {
    if ((int) $scope_row['id'] === $refuse_two_target) {
        $scope_row['description'] = 'Safe description';
        $scope_row['source_type'] = 'iarf_lms';
        $scope_row['source_id'] = 42;
    }
}
unset($scope_row);
$source_restore = lc_controller()->update_item(lc_request(lc_restore_params($refuse_two_target, 2)));
lc_assert(is_wp_error($source_restore) && 'iarf_cal_worship_series_restore_unsupported' === $source_restore->get_error_code(), 'a source-owned restore was not refused');
lc_assert('source_owned' === ($source_restore->get_error_data()['reason'] ?? ''), 'a source-owned restore named the wrong reason');
foreach ($db->tables['wp_iarf_cal_events'] as &$scope_row) {
    if ((int) $scope_row['id'] === $refuse_two_target) {
        $scope_row['source_type'] = '';
        $scope_row['source_id'] = 0;
        $scope_row['requires_registration'] = 1;
        $scope_row['registration_deadline'] = gmdate('Y-m-d', strtotime('+20 days')) . ' 12:00:00';
    }
}
unset($scope_row);
$registration_restore = lc_controller()->update_item(lc_request(lc_restore_params($refuse_two_target, 2)));
lc_assert(is_wp_error($registration_restore) && 'registration' === ($registration_restore->get_error_data()['reason'] ?? ''), 'a registration-bearing restore was not refused');

// Contradictory durable and native state is not repaired by a restore.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-refuse-03')));
$conflict_receipt = $created->get_data()['worship_series_receipt'];
$conflict_recurrence = (string) $conflict_receipt['recurrence_id'];
$conflict_target = (int) $conflict_receipt['event_ids'][0];
lc_cancel_for_restore($conflict_target, 1);
foreach ($db->tables['wp_iarf_cal_events'] as &$conflict_row) {
    if ((int) $conflict_row['id'] === $conflict_target) {
        $conflict_row['status'] = 'approved';
    }
}
unset($conflict_row);
$state_conflict = lc_controller()->update_item(lc_request(lc_restore_params($conflict_target, 2)));
lc_assert(is_wp_error($state_conflict) && 'iarf_cal_worship_series_state_conflict' === $state_conflict->get_error_code(), 'a cancelled slot with a live native row was not refused');
lc_assert(409 === lc_error_status($state_conflict), 'an inconsistent restore state did not return 409');
lc_assert('approved' === (string) $db->find_test_event($conflict_target)['status'], 'an inconsistent restore state was repaired');

// A moved native date no longer matches its durable slot.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-refuse-04')));
$moved_receipt = $created->get_data()['worship_series_receipt'];
$moved_target = (int) $moved_receipt['event_ids'][0];
lc_cancel_for_restore($moved_target, 1);
foreach ($db->tables['wp_iarf_cal_events'] as &$moved_row) {
    if ((int) $moved_row['id'] === $moved_target) {
        $moved_row['start_date'] = gmdate('Y-m-d', strtotime('+31 days')) . ' 10:00:00';
        $moved_row['end_date'] = gmdate('Y-m-d', strtotime('+31 days')) . ' 11:00:00';
    }
}
unset($moved_row);
$moved_restore = lc_controller()->update_item(lc_request(lc_restore_params($moved_target, 2)));
lc_assert(is_wp_error($moved_restore) && 'iarf_cal_worship_series_slot_mismatch' === $moved_restore->get_error_code(), 'a moved native date was restored');

// An extra native row outside the durable slot set is refused.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-refuse-05')));
$set_receipt = $created->get_data()['worship_series_receipt'];
$set_target = (int) $set_receipt['event_ids'][0];
lc_cancel_for_restore($set_target, 1);
$db->tables['wp_iarf_cal_events'][] = lc_event_row(97, array(
    'title' => 'Phantom restore occurrence',
    'recurrence_id' => (string) $set_receipt['recurrence_id'],
    'start_date' => gmdate('Y-m-d', strtotime('+51 days')) . ' 10:00:00',
    'end_date' => gmdate('Y-m-d', strtotime('+51 days')) . ' 11:00:00',
    'event_timezone' => 'UTC',
));
$set_restore = lc_controller()->update_item(lc_request(lc_restore_params($set_target, 2)));
lc_assert(is_wp_error($set_restore) && 'iarf_cal_worship_series_slot_set_mismatch' === $set_restore->get_error_code(), 'an extra native row allowed a restore');

// An unavailable managed store fails closed before any write.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-refuse-06')));
$outage_restore_receipt = $created->get_data()['worship_series_receipt'];
$outage_restore_target = (int) $outage_restore_receipt['event_ids'][0];
lc_cancel_for_restore($outage_restore_target, 1);
lc_set_series_store_available(false);
$db->control_calls = array();
$outage_restore = lc_controller()->update_item(lc_request(lc_restore_params($outage_restore_target, 2)));
lc_assert(is_wp_error($outage_restore) && 'iarf_cal_worship_series_state_unavailable' === $outage_restore->get_error_code(), 'a restore did not fail closed during a metadata outage');
lc_assert(503 === lc_error_status($outage_restore), 'a restore outage did not return 503');
lc_assert(array() === $db->control_calls, 'a blocked restore opened a transaction');
lc_assert('trash' === (string) $db->find_test_event($outage_restore_target)['status'], 'a blocked restore changed the row');
lc_set_series_store_available(true);

// ---- 33. Past denial and the overlap fence -------------------------------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_series_payload('lifecycle-restore-past-01')));
$past_receipt = $created->get_data()['worship_series_receipt'];
$past_target = (int) $past_receipt['event_ids'][0];
lc_cancel_for_restore($past_target, 1);
$past_restore = lc_controller()->update_item(lc_request(lc_restore_params($past_target, 2)));
lc_assert(is_wp_error($past_restore) && 'iarf_cal_worship_series_restore_started' === $past_restore->get_error_code(), 'a past occurrence was restored');
lc_assert(409 === lc_error_status($past_restore), 'a past restore did not return 409');
lc_assert('trash' === (string) $db->find_test_event($past_target)['status'], 'a past restore changed the row');
$past_flags = lc_edit_context($db, $past_target);
lc_assert(false === ($past_flags['worship_occurrence_restorable'] ?? null), 'a past occurrence was reported restorable');

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-overlap-01')));
$overlap_receipt = $created->get_data()['worship_series_receipt'];
$overlap_target = (int) $overlap_receipt['event_ids'][0];
lc_cancel_for_restore($overlap_target, 1);
$cancelled_interval = $db->find_test_event($overlap_target);
$db->tables['wp_iarf_cal_events'][] = lc_event_row(96, array(
    'title' => 'Competing published service',
    'recurrence_id' => null,
    'category_id' => 5,
    'status' => 'approved',
    'start_date' => (string) $cancelled_interval['start_date'],
    'end_date' => (string) $cancelled_interval['end_date'],
    'event_timezone' => 'UTC',
));
$db->tables['wp_iarf_cal_worship_links'][] = array('event_id' => 96, 'entity_id' => 100, 'offering_id' => 'live-en', 'language_codes' => null);
IARF_Cal_Worship_Query::reset_request_cache();
$overlap_restore = lc_controller()->update_item(lc_request(lc_restore_params($overlap_target, 2)));
lc_assert(is_wp_error($overlap_restore) && 'iarf_cal_worship_series_restore_overlap_conflict' === $overlap_restore->get_error_code(), 'an overlapping published date did not refuse the restore');
lc_assert(409 === lc_error_status($overlap_restore), 'an overlapping restore did not return 409');
lc_assert(96 === (int) ($overlap_restore->get_error_data()['conflicts'][0]['event_id'] ?? 0), 'an overlapping restore named the wrong event');
lc_assert('trash' === (string) $db->find_test_event($overlap_target)['status'], 'an overlapping restore changed the row');
$db->tables['wp_iarf_cal_worship_links'] = array_values(array_filter(
    $db->tables['wp_iarf_cal_worship_links'],
    static fn($row) => 96 !== (int) $row['event_id']
));
IARF_Cal_Worship_Query::reset_request_cache();
$overlap_retry = lc_controller()->update_item(lc_request(lc_restore_params($overlap_target, 2)));
lc_assert($overlap_retry instanceof WP_REST_Response, 'the restore did not succeed once the competing link was gone (' . (is_wp_error($overlap_retry) ? $overlap_retry->get_error_code() : gettype($overlap_retry)) . ')');
lc_assert(3 === (int) ($overlap_retry->get_data()['worship_series']['revision'] ?? 0), 'the recovered restore stored the wrong revision');

// ---- 34. Restore rollback and ambiguous commit --------------------------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-restore-rollback-01')));
$rollback_restore_receipt = $created->get_data()['worship_series_receipt'];
$rollback_restore_recurrence = (string) $rollback_restore_receipt['recurrence_id'];
$rollback_restore_target = (int) $rollback_restore_receipt['event_ids'][0];
lc_cancel_for_restore($rollback_restore_target, 1);
$rollback_restore_row = $db->find_test_event($rollback_restore_target);
$rollback_restore_header = IARF_Cal_Worship_Series_Storage::get($rollback_restore_recurrence);
$rollback_restore_links = IARF_Cal_Worship_Relation::for_event($rollback_restore_target);
$shadow_before_restore = count($GLOBALS['lc_shadow_posts']);
$hooks_before_restore = count($GLOBALS['lc_hooks']);
$db->control_calls = array();
$db->fail_series_update = true;
$rollback_restore = lc_controller()->update_item(lc_request(lc_restore_params($rollback_restore_target, 2)));
lc_assert(is_wp_error($rollback_restore), 'an injected restore marker failure was not reported');
lc_assert('iarf_cal_worship_series_update_failed' === $rollback_restore->get_error_code(), 'an injected restore marker failure used the wrong code');
lc_assert(503 === lc_error_status($rollback_restore), 'an injected restore failure did not return 503');
lc_assert(true === ($rollback_restore->get_error_data()['rolled_back'] ?? null), 'an injected restore failure did not report a verified rollback');
lc_assert(false === ($rollback_restore->get_error_data()['committed'] ?? null), 'an injected restore failure claimed a commit');
lc_assert($rollback_restore_row === $db->find_test_event($rollback_restore_target), 'a rolled-back restore kept the native status change');
lc_assert($rollback_restore_header === IARF_Cal_Worship_Series_Storage::get($rollback_restore_recurrence), 'a rolled-back restore rewrote the header');
lc_assert($rollback_restore_links === IARF_Cal_Worship_Relation::for_event($rollback_restore_target), 'a rolled-back restore changed the links');
lc_assert(array('START', 'ROLLBACK') === $db->control_calls, 'a rolled-back restore did not roll back exactly once');
lc_assert($shadow_before_restore === count($GLOBALS['lc_shadow_posts']), 'a rolled-back restore flushed a projection effect');
lc_assert($hooks_before_restore === count($GLOBALS['lc_hooks']), 'a rolled-back restore dispatched a deferred hook');

$db->reset_failures();
$db->control_calls = array();
$db->commit_mode = 'ambiguous';
$ambiguous_restore = lc_controller()->update_item(lc_request(lc_restore_params($rollback_restore_target, 2)));
lc_assert($ambiguous_restore instanceof WP_REST_Response, 'a verified idle ambiguous restore commit was not accepted (' . (is_wp_error($ambiguous_restore) ? $ambiguous_restore->get_error_code() : gettype($ambiguous_restore)) . ')');
lc_assert(true === ($ambiguous_restore->get_data()['restored'] ?? null), 'a verified ambiguous commit did not report a restore');
lc_assert('approved' === (string) $db->find_test_event($rollback_restore_target)['status'], 'a verified ambiguous commit did not keep the restored status');
lc_assert(3 === (int) IARF_Cal_Worship_Series_Storage::get($rollback_restore_recurrence)['revision'], 'a verified ambiguous commit lost the revision');

// ---- 35. Lifecycle scope and the restore-only revision control -----------
function lc_header_identity($header) {
    unset($header['revision'], $header['updated_at']);
    return $header;
}
function lc_seed_reviewed_baseline($db, $recurrence_id) {
    $row = $db->tables['wp_iarf_cal_worship_series'][$recurrence_id] ?? null;
    lc_assert(is_array($row), 'the reviewed baseline fixture lost its header');
    $schedule = json_decode((string) $row['schedule_json'], true);
    $slots = json_decode((string) $row['slots_json'], true);
    $zones = (string) $schedule['zone'];
    $second = (string) $slots[1]['local_date'];
    $schedule['latest_revision'] = array(
        'effective_from'    => $second,
        'rule'              => $schedule['rule'],
        'first_start_local' => $second . ' 10:00:00',
        'first_end_local'   => $second . ' 11:00:00',
        'zone'              => $zones,
    );
    foreach ($slots as $slot_index => $slot) {
        $slots[$slot_index] = array(
            'local_date'        => (string) $slot['local_date'],
            'event_id'          => (int) $slot['event_id'],
            'cancelled'         => (bool) $slot['cancelled'],
            'planned_start_utc' => (string) $slot['local_date'] . ' 10:00:00',
            'planned_end_utc'   => (string) $slot['local_date'] . ' 11:00:00',
        );
    }
    $db->tables['wp_iarf_cal_worship_series'][$recurrence_id]['schedule_json'] = json_encode($schedule);
    $db->tables['wp_iarf_cal_worship_series'][$recurrence_id]['slots_json'] = json_encode($slots);
}

$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-review-scope-01')));
lc_assert($created instanceof WP_REST_Response, 'the scope-review fixture failed');
$scope_receipt = $created->get_data()['worship_series_receipt'];
$scope_target = (int) $scope_receipt['event_ids'][0];
$scope_sibling = (int) $scope_receipt['event_ids'][1];
$scope_links = IARF_Cal_Worship_Relation::for_event($scope_target);
lc_cancel_for_restore($scope_target, 1);
$scope_row = $db->find_test_event($scope_target);

// The route and the edit flag agree: a cancelled managed date is not editable.
$scope_flags = lc_edit_context($db, $scope_target);
lc_assert(false === ($scope_flags['worship_occurrence_editable'] ?? null), 'a cancelled occurrence was reported editable');
$cancelled_patch = lc_controller()->update_item(lc_request(array(
    'id'               => $scope_target,
    'recurrence_scope' => 'occurrence',
    'title'            => 'Renamed after cancellation',
)));
lc_assert(is_wp_error($cancelled_patch) && 'iarf_cal_event_occurrence_cancelled' === $cancelled_patch->get_error_code(), 'a cancelled managed occurrence accepted a field correction');
lc_assert(409 === lc_error_status($cancelled_patch), 'a cancelled occurrence correction did not return 409');
lc_assert($scope_row === $db->find_test_event($scope_target), 'a refused cancelled-occurrence correction changed the row');

// A link-only update is not a back door into the retained cancelled row.
$cancelled_link_update = lc_controller()->update_item(lc_request(array(
    'id'               => $scope_target,
    'worship_links'    => array(array('entity_id' => 100, 'offering_id' => 'live-fr')),
    'worship_revision' => IARF_Cal_Worship_Query::revision_for_event($scope_target),
)));
lc_assert(is_wp_error($cancelled_link_update) && 'iarf_cal_worship_series_occurrence_cancelled' === $cancelled_link_update->get_error_code(), 'a cancelled managed occurrence accepted a link-only update');
lc_assert(409 === lc_error_status($cancelled_link_update), 'a cancelled link-only update did not return 409');
lc_assert($scope_links === IARF_Cal_Worship_Relation::for_event($scope_target), 'a refused cancelled link-only update rewrote the links');
lc_assert($scope_row === $db->find_test_event($scope_target), 'a refused cancelled link-only update changed the row');

// worship_series_revision is restore-only: it is refused as a clear 400 on a
// plain update and on an occurrence correction, never treated as payload.
foreach (array('plain', 'occurrence', 'links') as $variant) {
    $probe = array('id' => $scope_sibling, 'worship_series_revision' => 1);
    if ('plain' === $variant) {
        $probe['title'] = 'Revision control probe';
    } elseif ('occurrence' === $variant) {
        $probe['recurrence_scope'] = 'occurrence';
        $probe['title'] = 'Revision control probe';
    } else {
        $probe['worship_links'] = array(array('entity_id' => 100, 'offering_id' => 'live-en'));
        $probe['worship_revision'] = IARF_Cal_Worship_Query::revision_for_event($scope_sibling);
    }
    $revision_scope = lc_controller()->update_item(lc_request($probe));
    lc_assert(is_wp_error($revision_scope) && 'iarf_cal_worship_series_revision_scope' === $revision_scope->get_error_code(), 'a restore-only revision control was not refused on a ' . $variant . ' update');
    lc_assert(400 === lc_error_status($revision_scope), 'a restore-only revision control did not return 400 on a ' . $variant . ' update');
    lc_assert('/worship_series_revision' === ($revision_scope->get_error_data()['path'] ?? ''), 'a restore-only revision refusal named the wrong field');
}
lc_assert('approved' === (string) $db->find_test_event($scope_sibling)['status'], 'a refused revision-control update changed the sibling row');

// DELETE keeps its contract: the same revision still cancels one date.
$scope_cancel = lc_controller()->delete_item(lc_request(array(
    'id' => $scope_sibling, 'force' => true, 'worship_series_revision' => 2,
)));
lc_assert($scope_cancel instanceof WP_REST_Response, 'the managed DELETE revision contract changed');
lc_assert(3 === (int) ($scope_cancel->get_data()['worship_series']['revision'] ?? 0), 'a managed DELETE stored the wrong revision');
lc_assert('trash' === (string) $db->find_test_event($scope_sibling)['status'], 'a managed DELETE stopped cancelling the row');

// The response schema documents the actual flags, the bounded slots and the
// retained trash status, while the writable enum stays closed.
$item_schema = lc_controller()->get_public_item_schema();
lc_assert(true === ($item_schema['properties']['worship_occurrence_restorable']['readonly'] ?? false), 'the restore flag is missing from the response schema');
$slot_schema = $item_schema['properties']['worship_series']['properties']['slots'] ?? array();
lc_assert('array' === ($slot_schema['type'] ?? ''), 'the bounded slot list is missing from the response schema');
lc_assert(array('local_date', 'event_id', 'cancelled') === array_keys($slot_schema['items']['properties'] ?? array()), 'the bounded slot schema exposes different fields');
lc_assert(in_array('trash', $item_schema['properties']['status']['enum'] ?? array(), true), 'the response schema still forbids the retained trash status');
lc_assert(!in_array('trash', IARF_Cal_REST_Events_Controller::EVENT_MUTABLE_STATUSES, true), 'trash became a writable status');

// ---- 36. Reviewed baselines survive cancel and restore -------------------
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-baseline-01')));
lc_assert($created instanceof WP_REST_Response, 'the reviewed baseline fixture failed');
$baseline_receipt = $created->get_data()['worship_series_receipt'];
$baseline_recurrence = (string) $baseline_receipt['recurrence_id'];
$baseline_target = (int) $baseline_receipt['event_ids'][0];
lc_seed_reviewed_baseline($db, $baseline_recurrence);
$baseline = IARF_Cal_Worship_Series_Storage::get($baseline_recurrence);
lc_assert(is_array($baseline['latest_revision'] ?? null), 'the fixture lost its latest_revision wrapper');
lc_assert(isset($baseline['slots'][0]['planned_start_utc'], $baseline['slots'][1]['planned_end_utc']), 'the fixture lost its planned pairs');

lc_cancel_for_restore($baseline_target, 1);
$after_cancel = IARF_Cal_Worship_Series_Storage::get($baseline_recurrence);
lc_assert($baseline['latest_revision'] === $after_cancel['latest_revision'], 'a cancellation rewrote latest_revision');
lc_assert($baseline['schedule'] === $after_cancel['schedule'], 'a cancellation rewrote the original schedule');
lc_assert($baseline['slots'][1] === $after_cancel['slots'][1], 'a cancellation rewrote a sibling baseline slot');
$expected_cancelled_slot = $baseline['slots'][0];
$expected_cancelled_slot['cancelled'] = true;
lc_assert($expected_cancelled_slot === $after_cancel['slots'][0], 'a cancellation rewrote the retained baseline slot beyond its marker');
$expected_cancelled_header = $baseline;
$expected_cancelled_header['slots'][0] = $expected_cancelled_slot;
lc_assert(lc_header_identity($expected_cancelled_header) === lc_header_identity($after_cancel), 'a cancellation rewrote other stored baseline metadata');

$baseline_restore = lc_controller()->update_item(lc_request(lc_restore_params($baseline_target, 2)));
lc_assert($baseline_restore instanceof WP_REST_Response, 'a baseline restore failed (' . (is_wp_error($baseline_restore) ? $baseline_restore->get_error_code() : gettype($baseline_restore)) . ')');
$after_restore = IARF_Cal_Worship_Series_Storage::get($baseline_recurrence);
lc_assert($baseline['latest_revision'] === $after_restore['latest_revision'], 'a restore rewrote latest_revision');
lc_assert($baseline['schedule'] === $after_restore['schedule'], 'a restore rewrote the original schedule');
lc_assert(lc_header_identity($baseline) === lc_header_identity($after_restore), 'a restore changed stored baseline metadata beyond revision and marker');

// A committed transition that silently loses a reviewed planned pair is not
// accepted as verified.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-baseline-drift-01')));
lc_assert($created instanceof WP_REST_Response, 'the baseline drift fixture failed');
$drift_receipt = $created->get_data()['worship_series_receipt'];
$drift_target = (int) $drift_receipt['event_ids'][0];
lc_seed_reviewed_baseline($db, (string) $drift_receipt['recurrence_id']);
$db->drop_series_planned = true;
$drift_cancel = lc_controller()->delete_item(lc_request(array(
    'id' => $drift_target, 'force' => true, 'worship_series_revision' => 1,
)));
lc_assert(is_wp_error($drift_cancel) && 'iarf_cal_worship_series_cancel_unverified' === $drift_cancel->get_error_code(), 'a header drift was accepted as a verified cancellation');
lc_assert(503 === lc_error_status($drift_cancel), 'a header drift did not return 503');
lc_assert(false === ($drift_cancel->get_error_data()['verified'] ?? null), 'a header drift was reported as verified');
lc_assert(true === ($drift_cancel->get_error_data()['recovery_required'] ?? null), 'a header drift did not require recovery');
lc_assert(!isset(IARF_Cal_Worship_Series_Storage::get((string) $drift_receipt['recurrence_id'])['slots'][0]['planned_start_utc']), 'the drift fixture kept its planned pair');
$db->drop_series_planned = false;

// ---- 37. Reminder operations and verified generic deletes (review fixes) --
// Cancel and restore report trashed/restored, so members' personal reminders
// are suspended on cancellation and rescheduled on restore, not cancelled.
$db = lc_reset();
$created = lc_controller()->create_item(lc_request(lc_future_series_payload('lifecycle-reminder-ops-01')));
lc_assert($created instanceof WP_REST_Response, 'the reminder operation fixture failed (' . (is_wp_error($created) ? $created->get_error_code() : gettype($created)) . ')');
$ops_ids = array_map('intval', $created->get_data()['worship_series_receipt']['event_ids']);
$GLOBALS['lc_hook_args'] = array();
lc_cancel_for_restore($ops_ids[0], 1);
lc_assert(in_array(array('iarf_calendar_event_changed', $ops_ids[0], 'trashed'), $GLOBALS['lc_hook_args'], true), 'a managed cancellation was not reported as trashed');
lc_assert(!in_array(array('iarf_calendar_event_changed', $ops_ids[0], 'updated'), $GLOBALS['lc_hook_args'], true), 'a managed cancellation was also reported as updated');
$GLOBALS['lc_hook_args'] = array();
$ops_restored = lc_controller()->update_item(lc_request(lc_restore_params($ops_ids[0], 2)));
lc_assert($ops_restored instanceof WP_REST_Response, 'the reminder operation restore failed (' . (is_wp_error($ops_restored) ? $ops_restored->get_error_code() : gettype($ops_restored)) . ')');
lc_assert(in_array(array('iarf_calendar_event_changed', $ops_ids[0], 'restored'), $GLOBALS['lc_hook_args'], true), 'a managed restore was not reported as restored');

// With the verified store showing no header, a generic series with linked
// dates deletes as it did before managed series existed: links go with rows.
$db = lc_reset();
$db->tables['wp_iarf_cal_events'] = array(
    lc_event_row(66, array('recurrence_id' => 'rec-generic-linked', 'recurrence_type' => 'weekly')),
    lc_event_row(67, array('recurrence_id' => 'rec-generic-linked', 'recurrence_type' => 'weekly')),
    lc_event_row(68, array('recurrence_id' => 'rec-generic-linked', 'recurrence_type' => 'weekly')),
);
$db->tables['wp_iarf_cal_worship_links'][] = array('event_id' => 66, 'entity_id' => 100, 'offering_id' => 'live-en', 'language_codes' => null);
$db->tables['wp_iarf_cal_worship_links'][] = array('event_id' => 67, 'entity_id' => 100, 'offering_id' => 'live-en', 'language_codes' => null);
IARF_Cal_Worship_Query::reset_request_cache();
$linked_single = lc_controller()->delete_item(lc_request(array('id' => 66, 'force' => true)));
lc_assert($linked_single instanceof WP_REST_Response && true === ($linked_single->get_data()['deleted'] ?? null), 'a verified generic series refused to delete a linked date (' . (is_wp_error($linked_single) ? $linked_single->get_error_code() : gettype($linked_single)) . ')');
lc_assert(null === $db->find_test_event(66), 'the deleted linked date kept its row');
lc_assert(0 === count(IARF_Cal_Worship_Relation::for_event(66)), 'the deleted linked date kept its link');
lc_assert(null !== $db->find_test_event(67), 'a single-date delete removed a sibling');

// Without a verified store the same links still fail closed.
lc_set_series_store_available(false);
IARF_Cal_Worship_Query::reset_request_cache();
$linked_unverified = lc_controller()->delete_item(lc_request(array('id' => 67, 'force' => true)));
lc_set_series_store_available(true);
lc_assert(is_wp_error($linked_unverified) && 'iarf_cal_worship_series_locked' === $linked_unverified->get_error_code(), 'linked dates were hard-deleted while the store was unverified');
lc_assert(null !== $db->find_test_event(67), 'a refused unverified delete removed the row');

IARF_Cal_Worship_Query::reset_request_cache();
$linked_whole = lc_controller()->delete_item(lc_request(array('id' => 67, 'force' => true, 'delete_series' => true)));
lc_assert($linked_whole instanceof WP_REST_Response && true === ($linked_whole->get_data()['deleted'] ?? null), 'a verified generic series refused a whole-series delete (' . (is_wp_error($linked_whole) ? $linked_whole->get_error_code() : gettype($linked_whole)) . ')');
lc_assert(null === $db->find_test_event(67) && null === $db->find_test_event(68), 'a whole-series delete kept a row');
lc_assert(0 === count(IARF_Cal_Worship_Relation::for_event(67)), 'a whole-series delete kept a link');

echo "Calendar worship lifecycle regression passed.\n";
