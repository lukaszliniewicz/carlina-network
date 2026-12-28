<?php
/**
 * Standalone behavior/contract test for managed worship-series metadata storage.
 *
 * The table is exercised through a stateful wpdb double that enforces the
 * primary key, revision CAS and checked diagnostics. No WordPress installation,
 * events table or network access is touched.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$plugin_root    = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$temporary_root = rtrim(sys_get_temp_dir(), '/') . '/iarf-worship-series-' . bin2hex(random_bytes(6));
mkdir($temporary_root . '/wp-admin/includes', 0777, true);
file_put_contents(
    $temporary_root . '/wp-admin/includes/upgrade.php',
    "<?php\nfunction dbDelta(\$sql) { \$GLOBALS['worship_series_dbdelta_calls']++; return isset(\$GLOBALS['worship_series_dbdelta']) ? call_user_func(\$GLOBALS['worship_series_dbdelta'], \$sql) : array(); }\n"
);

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
    function apply_filters($hook, $value, ...$args) { return $value; }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) {
        $GLOBALS['worship_series_actions'][] = array($hook, $args);
        return null;
    }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $GLOBALS['worship_series_options'][$key] ?? $default; }
}
if (!function_exists('update_option')) {
    function update_option($key, $value, $autoload = null) {
        $GLOBALS['worship_series_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value) { return json_encode($value); }
}

/**
 * Transaction-control double. It records every control statement so the test
 * can prove the storage helper never starts, commits or rolls back.
 */
final class IARF_Database_Transaction_Control {
    /** @var bool|null */
    public static $state = false;
    /** @var array<int,string> */
    public static $controls = array();
    /** @var int */
    public static $probes = 0;

    public function __construct($database) {}

    public function transaction_state() {
        ++self::$probes;
        return self::$state;
    }

    public function run_query($sql) {
        self::$controls[] = (string) $sql;
        return 1;
    }
}

final class Worship_Series_Fake_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public string $table = 'wp_iarf_cal_worship_series';
    public bool $schema_installed = false;
    public string $engine = 'InnoDB';
    public bool $fail_next_read = false;
    public bool $fail_next_insert = false;
    public bool $swallow_next_insert = false;
    public bool $fail_next_update = false;
    public bool $fail_read_once_after_update = false;
    /** @var string|null */
    public $corrupt_next_read_schedule_json = null;
    /** @var string|null */
    public $corrupt_schedule_json_after_update = null;
    /** @var int|null */
    public $concurrent_revision_once = null;
    public int $insert_calls = 0;
    public int $update_calls = 0;
    /** @var array<string,array<string,mixed>> */
    public array $rows = array();
    /** @var array<int,string> */
    public array $queries = array();
    /** @var array<int,array<string,mixed>> */
    public array $inserts = array();
    /** @var array<int,array<string,mixed>> */
    public array $updates = array();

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
            if ('i' === strtolower($matches[0][1])) {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            if ('d' === strtolower($matches[0][1])) {
                return (string) (int) $value;
            }
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $query);
    }

    public function get_var($query) {
        $this->queries[] = $query;
        $this->last_error = '';
        if (false !== strpos($query, 'SHOW TABLES')) {
            return $this->schema_installed ? $this->table : null;
        }
        return null;
    }

    public function get_results($query, $output = null) {
        $this->queries[] = $query;
        $this->last_error = '';
        if (false !== strpos($query, 'SHOW COLUMNS')) {
            $columns = array(
                array('Field' => 'recurrence_id', 'Type' => 'varchar(36)', 'Null' => 'NO'),
                array('Field' => 'schedule_json', 'Type' => 'longtext', 'Null' => 'NO'),
                array('Field' => 'slots_json', 'Type' => 'longtext', 'Null' => 'NO'),
                array('Field' => 'revision', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO'),
                array('Field' => 'created_at', 'Type' => 'datetime', 'Null' => 'NO'),
                array('Field' => 'updated_at', 'Type' => 'datetime', 'Null' => 'NO'),
            );
            return array_map(static function (array $column) {
                return array('Field' => $column['Field'], 'Type' => $column['Type'], 'Null' => $column['Null']);
            }, $columns);
        }
        if (false !== strpos($query, 'SHOW INDEX')) {
            return array(
                array('Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'recurrence_id'),
            );
        }
        return array();
    }

    public function get_row($query, $output = null) {
        $this->queries[] = $query;
        $this->last_error = '';
        if (false !== strpos($query, 'SHOW TABLE STATUS')) {
            if (!$this->schema_installed) {
                $this->last_error = "Table '{$this->table}' doesn't exist";
                return null;
            }
            return array('Name' => $this->table, 'Engine' => $this->engine);
        }
        if ($this->fail_next_read) {
            $this->fail_next_read = false;
            $this->last_error = 'simulated read failure';
            return null;
        }
        $id = $this->extract_recurrence_id($query);
        if (null === $id) {
            return null;
        }
        $row = $this->rows[$id] ?? null;
        if (null !== $row && null !== $this->corrupt_next_read_schedule_json) {
            $row['schedule_json'] = $this->corrupt_next_read_schedule_json;
            $this->corrupt_next_read_schedule_json = null;
        }
        return $row;
    }

    public function insert($table, $data, $format = null) {
        $this->queries[] = 'INSERT ' . $table;
        $this->inserts[] = array('table' => $table, 'data' => $data);
        ++$this->insert_calls;
        $this->last_error = '';
        if ($this->fail_next_insert) {
            $this->fail_next_insert = false;
            $this->last_error = 'simulated insert failure';
            return false;
        }
        $id = (string) ($data['recurrence_id'] ?? '');
        if (isset($this->rows[$id])) {
            $this->last_error = "Duplicate entry '{$id}' for key 'PRIMARY'";
            return false;
        }
        if ($this->swallow_next_insert) {
            $this->swallow_next_insert = false;
            $this->insert_id = 1;
            return 1;
        }
        $this->rows[$id] = $data;
        $this->insert_id = 1;
        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null) {
        $this->queries[] = 'UPDATE ' . $table;
        $this->updates[] = array('table' => $table, 'data' => $data, 'where' => $where);
        ++$this->update_calls;
        $this->last_error = '';
        if ($this->fail_next_update) {
            $this->fail_next_update = false;
            $this->last_error = 'simulated update failure';
            return false;
        }
        $id = (string) ($where['recurrence_id'] ?? '');
        if (!isset($this->rows[$id])) {
            return 0;
        }
        if (null !== $this->concurrent_revision_once) {
            $this->rows[$id]['revision'] = $this->concurrent_revision_once;
            $this->concurrent_revision_once = null;
        }
        if ((int) $this->rows[$id]['revision'] !== (int) ($where['revision'] ?? 0)) {
            return 0;
        }
        foreach ($data as $key => $value) {
            $this->rows[$id][$key] = $value;
        }
        if ($this->fail_read_once_after_update) {
            $this->fail_read_once_after_update = false;
            $this->fail_next_read = true;
        }
        if (null !== $this->corrupt_schedule_json_after_update) {
            $this->corrupt_next_read_schedule_json = $this->corrupt_schedule_json_after_update;
            $this->corrupt_schedule_json_after_update = null;
        }
        return 1;
    }

    private function extract_recurrence_id(string $query): ?string {
        if (preg_match("/recurrence_id = '([^']*)'/", $query, $matches)) {
            return $matches[1];
        }
        return null;
    }
}

function ws_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Worship series storage contract failed: {$message}\n");
        exit(1);
    }
}

function ws_error_code($value): string {
    return is_wp_error($value) ? (string) $value->get_error_code() : 'not_an_error';
}

function ws_error_status($value): int {
    $data = is_wp_error($value) ? (array) $value->get_error_data() : array();
    return (int) ($data['status'] ?? 0);
}

function ws_expect_error($value, string $code, int $status, string $label): void {
    ws_assert(is_wp_error($value), $label . ': expected WP_Error, got ' . gettype($value));
    ws_assert($code === ws_error_code($value), $label . ': expected ' . $code . ', got ' . ws_error_code($value));
    ws_assert($status === ws_error_status($value), $label . ': expected status ' . $status . ', got ' . ws_error_status($value));
}

function ws_schedule(int $count = 3): array {
    return array(
        'rule'              => array(
            'freq'          => 'WEEKLY',
            'interval'      => 1,
            'byweekday'     => array(7),
            'season_months' => range(1, 12),
            'exclude_dates' => array(),
            'count'         => $count,
        ),
        'first_start_local' => '2026-03-22 10:00:00',
        'first_end_local'   => '2026-03-22 11:00:00',
        'zone'              => 'Europe/Berlin',
    );
}

function ws_slots(array $dates, int $first_event_id = 101): array {
    $slots = array();
    foreach (array_values($dates) as $offset => $date) {
        $slots[] = array(
            'local_date' => $date,
            'event_id'   => $first_event_id + $offset,
            'cancelled'  => false,
        );
    }
    return $slots;
}

$GLOBALS['worship_series_options']  = array();
$GLOBALS['worship_series_actions']  = array();
$GLOBALS['worship_series_dbdelta_calls'] = 0;
$GLOBALS['worship_series_dbdelta']  = static function ($sql) {
    $GLOBALS['worship_series_fake']->schema_installed = true;
    return array();
};

$db = new Worship_Series_Fake_Wpdb();
$GLOBALS['worship_series_fake'] = $db;
$GLOBALS['wpdb'] = $db;

require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-series.php';

ws_assert('wp_iarf_cal_worship_series' === IARF_Cal_Worship_Series_Storage::table(), 'table name must be fully prefixed');
ws_assert(false === IARF_Cal_Worship_Series_Storage::is_available(), 'schema must fail closed before installation');

$plain_slots = ws_slots(array('2026-03-22', '2026-03-29', '2026-04-05'));
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-series-1', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_schema_unavailable', 503, 'insert before install');
ws_expect_error(IARF_Cal_Worship_Series_Storage::get('rec-series-1'), 'iarf_cal_worship_series_schema_unavailable', 503, 'get before install');
ws_assert(0 === $db->insert_calls, 'an unavailable schema must not write');

// A failed dbDelta verification must never mark the schema version.
$db->engine = 'MyISAM';
ws_assert(false === IARF_Cal_Worship_Series_Storage::install_schema(), 'a non-InnoDB table must fail verification');
ws_assert(false === get_option(IARF_Cal_Worship_Series_Storage::SCHEMA_OPTION, false), 'an incomplete install must not mark the schema');
ws_assert(false === IARF_Cal_Worship_Series_Storage::is_available(), 'an incomplete install must stay unavailable');
ws_assert(in_array('iarf_cal_worship_series_schema_incomplete', array_column($GLOBALS['worship_series_actions'], 0), true), 'an incomplete install must report itself');

// DDL inside an active request transaction is refused before dbDelta.
$db->engine = 'InnoDB';
$db->schema_installed = false;
IARF_Database_Transaction_Control::$state = true;
$dbdelta_before = (int) $GLOBALS['worship_series_dbdelta_calls'];
ws_assert(false === IARF_Cal_Worship_Series_Storage::install_schema(), 'install inside a transaction must be refused');
ws_assert($dbdelta_before === (int) $GLOBALS['worship_series_dbdelta_calls'], 'refused install must not run dbDelta');
ws_assert(false === get_option(IARF_Cal_Worship_Series_Storage::SCHEMA_OPTION, false), 'refused install must not mark the schema');

IARF_Database_Transaction_Control::$state = false;
ws_assert(true === IARF_Cal_Worship_Series_Storage::install_schema(), 'a complete InnoDB schema must install');
ws_assert('1' === (string) get_option(IARF_Cal_Worship_Series_Storage::SCHEMA_OPTION, ''), 'a verified install must mark the schema');
ws_assert(true === IARF_Cal_Worship_Series_Storage::is_available(), 'a verified schema must be available');

$good_columns = array(
    array('Field' => 'recurrence_id', 'Type' => 'varchar(36)', 'Null' => 'NO'),
    array('Field' => 'schedule_json', 'Type' => 'longtext', 'Null' => 'NO'),
    array('Field' => 'slots_json', 'Type' => 'longtext', 'Null' => 'NO'),
    array('Field' => 'revision', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO'),
    array('Field' => 'created_at', 'Type' => 'datetime', 'Null' => 'NO'),
    array('Field' => 'updated_at', 'Type' => 'datetime', 'Null' => 'NO'),
);
$good_indexes = array(
    array('Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'recurrence_id'),
);
ws_assert(true === IARF_Cal_Worship_Series_Storage::schema_specification_is_complete($good_columns, $good_indexes, 'InnoDB'), 'the complete spec must pass');
ws_assert(false === IARF_Cal_Worship_Series_Storage::schema_specification_is_complete($good_columns, $good_indexes, 'MyISAM'), 'the spec must require InnoDB');
$missing_revision = $good_columns;
array_splice($missing_revision, 3, 1);
ws_assert(false === IARF_Cal_Worship_Series_Storage::schema_specification_is_complete($missing_revision, $good_indexes, 'InnoDB'), 'the spec must require revision');
ws_assert(false === IARF_Cal_Worship_Series_Storage::schema_specification_is_complete($good_columns, array(), 'InnoDB'), 'the spec must require the primary key');

// --- Insert and read -------------------------------------------------------
IARF_Database_Transaction_Control::$state = true;
ws_assert(true === IARF_Cal_Worship_Series_Storage::insert('rec-series-1', ws_schedule(), $plain_slots), 'a valid insert must succeed');
$record = IARF_Cal_Worship_Series_Storage::get('rec-series-1');
ws_assert(is_array($record), 'a stored series must read back');
ws_assert('rec-series-1' === $record['recurrence_id'], 'identity must round-trip');
ws_assert(1 === $record['revision'], 'a new series starts at revision 1');
ws_assert(ws_schedule() === $record['schedule'], 'the schedule must round-trip exactly');
ws_assert($plain_slots === $record['slots'], 'the slots must round-trip exactly');
ws_assert(1 === preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $record['created_at']), 'created_at must be a UTC datetime');
ws_assert($record['created_at'] === $record['updated_at'], 'a fresh row must share its timestamps');

$stored_schedule = json_decode($db->rows['rec-series-1']['schedule_json'], true);
$stored_slots    = json_decode($db->rows['rec-series-1']['slots_json'], true);
ws_assert(array('rule', 'first_start_local', 'first_end_local', 'zone') === array_keys($stored_schedule), 'the schedule must store only the allowed fields');
foreach ($stored_slots as $stored_slot) {
    ws_assert(array('local_date', 'event_id', 'cancelled') === array_keys($stored_slot), 'a slot must store only its identity fields');
    ws_assert(is_int($stored_slot['event_id']) && is_bool($stored_slot['cancelled']), 'slot types must be preserved');
}
ws_assert(false === strpos($db->rows['rec-series-1']['slots_json'], 'title'), 'slots must never contain event data');
ws_assert(false === strpos($db->rows['rec-series-1']['schedule_json'], 'password'), 'the schedule must never contain secrets');

$inserts_before = $db->insert_calls;
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-series-1', ws_schedule(2), ws_slots(array('2026-03-22', '2026-03-29'))), 'iarf_cal_worship_series_already_exists', 409, 'duplicate identity');
ws_assert($inserts_before + 1 === $db->insert_calls, 'a duplicate identity must actually reach the unique key');
ws_assert(3 === count(json_decode($db->rows['rec-series-1']['slots_json'], true)), 'a duplicate identity must not replace the stored record');

ws_expect_error(IARF_Cal_Worship_Series_Storage::get(str_repeat('a', 37)), 'iarf_cal_worship_series_invalid_recurrence_id', 400, 'over-long identity is not a lookup');
ws_assert(null === IARF_Cal_Worship_Series_Storage::get('rec-missing'), 'a missing record must be null, distinct from failure');

// --- Rejected shapes -------------------------------------------------------
$bad_schedules = array(
    'extra schedule key' => array_merge(ws_schedule(), array('password' => 'hunter2')),
    'unknown rule key'   => array_merge(ws_schedule(), array('rule' => array_merge(ws_schedule()['rule'], array('bysetpos' => array(1))))),
    'lowercase freq'     => array_merge(ws_schedule(), array('rule' => array_merge(ws_schedule()['rule'], array('freq' => 'weekly')))),
    'bad zone'           => array_merge(ws_schedule(), array('zone' => 'Mars/Olympus')),
    'offset zone'        => array_merge(ws_schedule(), array('zone' => '+02:00')),
    'bad start date'     => array_merge(ws_schedule(), array('first_start_local' => '2026-02-30 10:00:00')),
    'T separator'        => array_merge(ws_schedule(), array('first_start_local' => '2026-03-22T10:00:00')),
    'non-string zone'    => array_merge(ws_schedule(), array('zone' => array('Europe/Berlin'))),
    'freetext rule'      => array_merge(ws_schedule(), array('rule' => array_merge(ws_schedule()['rule'], array('note' => 'members only secret')))),
);
foreach ($bad_schedules as $label => $bad_schedule) {
    ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-bad-' . substr(md5($label), 0, 20), $bad_schedule, $plain_slots), 'iarf_cal_worship_series_invalid_schedule', 400, $label);
    ws_assert(!isset($db->rows['rec-bad-' . substr(md5($label), 0, 20)]), $label . ' must not be stored');
}

$bad_slot_sets = array(
    'duplicate date'  => ws_slots(array('2026-03-22', '2026-03-22', '2026-04-05')),
    'duplicate event' => array(
        array('local_date' => '2026-03-22', 'event_id' => 101, 'cancelled' => false),
        array('local_date' => '2026-03-29', 'event_id' => 101, 'cancelled' => false),
    ),
    'unordered'       => ws_slots(array('2026-03-29', '2026-03-22', '2026-04-05')),
    'first date'      => ws_slots(array('2026-03-21', '2026-03-29', '2026-04-05')),
    'zero event'      => array(
        array('local_date' => '2026-03-22', 'event_id' => 0, 'cancelled' => false),
    ),
    'string boolean'  => array(
        array('local_date' => '2026-03-22', 'event_id' => 101, 'cancelled' => 'false'),
    ),
    'title leak'      => array(
        array('local_date' => '2026-03-22', 'event_id' => 101, 'cancelled' => false, 'title' => 'Sunday service'),
    ),
    'missing field'   => array(
        array('local_date' => '2026-03-22', 'event_id' => 101),
    ),
    'empty list'      => array(),
);
foreach ($bad_slot_sets as $label => $bad_slots) {
    ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-bad-slots-' . substr(md5($label), 0, 20), ws_schedule(), $bad_slots), 'iarf_cal_worship_series_invalid_slots', 400, $label);
    ws_assert(!isset($db->rows['rec-bad-slots-' . substr(md5($label), 0, 20)]), $label . ' must not be stored');
}

$many_slots = array();
for ($i = 0; $i <= IARF_Cal_Worship_Series_Storage::MAX_SLOTS; $i++) {
    $many_slots[] = array(
        'local_date' => gmdate('Y-m-d', strtotime('2026-03-22 +' . $i . ' days')),
        'event_id'   => 1000 + $i,
        'cancelled'  => false,
    );
}
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-too-many', ws_schedule(), $many_slots), 'iarf_cal_worship_series_invalid_slots', 400, 'more than 100 slots');
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert(str_repeat('a', 37), ws_schedule(), $plain_slots), 'iarf_cal_worship_series_invalid_recurrence_id', 400, 'over-long identity');
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('REC-BAD', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_invalid_recurrence_id', 400, 'uppercase identity');
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec bad', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_invalid_recurrence_id', 400, 'identity with whitespace');

// --- Malformed stored data -------------------------------------------------
$backup_row = $db->rows['rec-series-1'];
$db->rows['rec-series-1']['slots_json'] = '{"local_date":';
ws_expect_error(IARF_Cal_Worship_Series_Storage::get('rec-series-1'), 'iarf_cal_worship_series_malformed_storage', 500, 'truncated stored JSON');
$db->rows['rec-series-1']['slots_json'] = json_encode(array(array('local_date' => '2026-03-22', 'event_id' => 101, 'cancelled' => false, 'title' => 'leak')));
ws_expect_error(IARF_Cal_Worship_Series_Storage::get('rec-series-1'), 'iarf_cal_worship_series_malformed_storage', 500, 'unknown stored slot field');
$db->rows['rec-series-1'] = $backup_row;
$db->rows['rec-series-1']['revision'] = '1abc';
ws_expect_error(IARF_Cal_Worship_Series_Storage::get('rec-series-1'), 'iarf_cal_worship_series_malformed_storage', 500, 'non-numeric stored revision');
$db->rows['rec-series-1'] = $backup_row;
$db->rows['rec-series-1']['updated_at'] = 'yesterday';
ws_expect_error(IARF_Cal_Worship_Series_Storage::get('rec-series-1'), 'iarf_cal_worship_series_malformed_storage', 500, 'malformed stored timestamp');
$db->rows['rec-series-1'] = $backup_row;

$db->fail_next_read = true;
ws_expect_error(IARF_Cal_Worship_Series_Storage::get('rec-series-1'), 'iarf_cal_worship_series_read_failed', 503, 'a read diagnostic must not look like a missing row');

// --- Caller transaction guard ---------------------------------------------
IARF_Database_Transaction_Control::$state = false;
$guard_inserts = $db->insert_calls;
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-guard', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_transaction_required', 503, 'insert outside a transaction');
IARF_Database_Transaction_Control::$state = null;
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-guard', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_transaction_required', 503, 'insert with unknown transaction state');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 101, 1), 'iarf_cal_worship_series_transaction_required', 503, 'cancellation outside a transaction');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 101, 1), 'iarf_cal_worship_series_transaction_required', 503, 'restoration outside a transaction');
ws_assert($guard_inserts === $db->insert_calls, 'the guard must refuse before writing');
ws_assert(array() === IARF_Database_Transaction_Control::$controls, 'the helper must never start or commit a transaction');

IARF_Database_Transaction_Control::$state = true;

// A write-side database failure must surface and leave no row.
$db->fail_next_insert = true;
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-insert-failure', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_insert_failed', 503, 'insert database failure');
ws_assert(!isset($db->rows['rec-insert-failure']), 'a failed insert must not leave a row');

$db->swallow_next_insert = true;
ws_expect_error(IARF_Cal_Worship_Series_Storage::insert('rec-insert-unverified', ws_schedule(), $plain_slots), 'iarf_cal_worship_series_insert_unverified', 503, 'swallowed insert');
ws_assert(!isset($db->rows['rec-insert-unverified']), 'an unverified insert must not claim success');

// --- Revision CAS and cancellation idempotency -----------------------------
$updates_before = $db->update_calls;
$conflict = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 101, 2);
ws_expect_error($conflict, 'iarf_cal_worship_series_revision_conflict', 409, 'stale revision');
ws_assert(1 === (int) ($conflict->get_error_data()['current_revision'] ?? 0), 'the conflict must report the current revision');
ws_assert($updates_before === $db->update_calls, 'a stale revision must not reach the update');

ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 999, 1), 'iarf_cal_worship_series_slot_not_found', 404, 'event outside the series');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-missing', 101, 1), 'iarf_cal_worship_series_not_found', 404, 'cancellation of a missing series');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 101, 0), 'iarf_cal_worship_series_invalid_revision', 400, 'non-positive revision');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 0, 1), 'iarf_cal_worship_series_invalid_event', 400, 'non-positive event');

$first_cancel = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 101, 1);
ws_assert(is_array($first_cancel), 'a valid cancellation must return metadata');
ws_assert(2 === $first_cancel['revision'], 'cancellation must advance the revision');
ws_assert(true === $first_cancel['slots'][0]['cancelled'], 'the targeted slot must be cancelled');
ws_assert(false === $first_cancel['slots'][1]['cancelled'] && false === $first_cancel['slots'][2]['cancelled'], 'sibling slots must be untouched');
ws_assert(3 === count($first_cancel['slots']), 'cancellation must not remove slots');
ws_assert($record['created_at'] === $first_cancel['created_at'], 'cancellation must not rewrite created_at');

$updates_after_first = $db->update_calls;
$updated_at_after_first = $db->rows['rec-series-1']['updated_at'];
usleep(1000);
$repeat = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 101, 2);
ws_assert(is_array($repeat) && 2 === $repeat['revision'], 'an already-cancelled slot must be an idempotent success');
ws_assert($updates_after_first === $db->update_calls, 'an already-cancelled slot must not be rewritten');
ws_assert($updated_at_after_first === $db->rows['rec-series-1']['updated_at'], 'an already-cancelled slot must not touch updated_at');

// A concurrent writer between read and update must produce a conflict, not a
// blind retry or a false success.
$db->concurrent_revision_once = 9;
$race = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 102, 2);
ws_expect_error($race, 'iarf_cal_worship_series_revision_conflict', 409, 'lost CAS race');
ws_assert(9 === (int) ($race->get_error_data()['current_revision'] ?? 0), 'the lost race must report the fresh revision');

// Restore a coherent revision and cancel the remaining slots. The header and
// every slot stay; this is the durable identity fence.
$db->rows['rec-series-1']['revision'] = 2;
$second_cancel = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 102, 2);
ws_assert(is_array($second_cancel) && 3 === $second_cancel['revision'], 'second cancellation revision');
$third_cancel = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 103, 3);
ws_assert(is_array($third_cancel) && 4 === $third_cancel['revision'], 'third cancellation revision');
foreach ($third_cancel['slots'] as $slot) {
    ws_assert(true === $slot['cancelled'], 'every occurrence must be marked cancelled');
}
$fenced = IARF_Cal_Worship_Series_Storage::get('rec-series-1');
ws_assert(is_array($fenced) && 3 === count($fenced['slots']), 'the header must survive all-cancelled state');

$updates_after_fence = $db->update_calls;
$repeat_all = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-1', 103, 4);
ws_assert(is_array($repeat_all) && 4 === $repeat_all['revision'], 'a fully cancelled series stays idempotent');
ws_assert($updates_after_fence === $db->update_calls, 'a fully cancelled series must not be rewritten');

// --- Restoration CAS and idempotency ---------------------------------------
$restore_updates_before = $db->update_calls;
$restore_conflict = IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 101, 3);
ws_expect_error($restore_conflict, 'iarf_cal_worship_series_revision_conflict', 409, 'stale restore revision');
ws_assert(4 === (int) ($restore_conflict->get_error_data()['current_revision'] ?? 0), 'a stale restoration must report the current revision');
ws_assert($restore_updates_before === $db->update_calls, 'a stale restoration must not reach the update');

ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 999, 4), 'iarf_cal_worship_series_slot_not_found', 404, 'restoration of an event outside the series');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_restored('rec-missing', 101, 4), 'iarf_cal_worship_series_not_found', 404, 'restoration of a missing series');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 101, 0), 'iarf_cal_worship_series_invalid_revision', 400, 'restoration with a non-positive revision');
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 0, 4), 'iarf_cal_worship_series_invalid_event', 400, 'restoration with a non-positive event');

$first_restore = IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 101, 4);
ws_assert(is_array($first_restore), 'a valid restoration must return metadata');
ws_assert(5 === $first_restore['revision'], 'restoration must advance the revision');
ws_assert(false === $first_restore['slots'][0]['cancelled'], 'the targeted slot must be active again');
ws_assert(true === $first_restore['slots'][1]['cancelled'] && true === $first_restore['slots'][2]['cancelled'], 'restoration must not change sibling slots');
ws_assert(3 === count($first_restore['slots']), 'restoration must not remove slots');
ws_assert('101' === (string) $first_restore['slots'][0]['event_id'], 'restoration must keep the original event identity');
ws_assert($record['created_at'] === $first_restore['created_at'], 'restoration must not rewrite created_at');

$updates_after_restore = $db->update_calls;
$restored_at = $db->rows['rec-series-1']['updated_at'];
usleep(1000);
$repeat_restore = IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 101, 5);
ws_assert(is_array($repeat_restore) && 5 === $repeat_restore['revision'], 'an already-active slot must be an idempotent success');
ws_assert($updates_after_restore === $db->update_calls, 'an already-active slot must not be rewritten');
ws_assert($restored_at === $db->rows['rec-series-1']['updated_at'], 'an already-active slot must not touch updated_at');

// A restoration that loses the CAS race reports the fresh revision.
$db->concurrent_revision_once = 11;
$restore_race = IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-1', 102, 5);
ws_expect_error($restore_race, 'iarf_cal_worship_series_revision_conflict', 409, 'lost restoration CAS race');
ws_assert(11 === (int) ($restore_race->get_error_data()['current_revision'] ?? 0), 'a lost restoration race must report the fresh revision');

// An update fault must surface and leave the stored revision intact.
ws_assert(true === IARF_Cal_Worship_Series_Storage::insert('rec-series-2', ws_schedule(2), ws_slots(array('2026-03-22', '2026-03-29'))), 'second series insert');
$db->fail_next_update = true;
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-2', 101, 1), 'iarf_cal_worship_series_update_failed', 503, 'update database failure');
ws_assert(1 === (int) $db->rows['rec-series-2']['revision'], 'a failed update must not advance the revision');
ws_assert(false === json_decode($db->rows['rec-series-2']['slots_json'], true)[0]['cancelled'], 'a failed update must not cancel the slot');

// A restoration update fault surfaces and leaves the marker intact.
ws_assert(is_array(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-series-2', 102, 1)), 'second series cancellation for restoration');
$db->fail_next_update = true;
ws_expect_error(IARF_Cal_Worship_Series_Storage::mark_restored('rec-series-2', 102, 2), 'iarf_cal_worship_series_update_failed', 503, 'restoration update database failure');
ws_assert(2 === (int) $db->rows['rec-series-2']['revision'], 'a failed restoration must not advance the revision');
ws_assert(true === json_decode($db->rows['rec-series-2']['slots_json'], true)[1]['cancelled'], 'a failed restoration must not clear the slot marker');

// --- Repeatable revisions ---------------------------------------------------
function ws_slot(string $date, int $event_id, bool $cancelled = false, ?array $pair = null): array {
    $slot = array('local_date' => $date, 'event_id' => $event_id, 'cancelled' => $cancelled);
    if (null !== $pair) {
        $slot['planned_start_utc'] = $pair[0];
        $slot['planned_end_utc']   = $pair[1];
    }
    return $slot;
}

function ws_revision(array $overrides = array(), int $count = 3): array {
    return array_merge(array(
        'effective_from'    => '2026-03-29',
        'rule'              => array('freq' => 'WEEKLY', 'interval' => 1, 'count' => $count),
        'first_start_local' => '2026-03-29 11:00:00',
        'first_end_local'   => '2026-03-29 12:00:00',
        'zone'              => 'Europe/Berlin',
    ), $overrides);
}

function ws_later_revision(int $count = 2): array {
    return ws_revision(array(
        'effective_from'    => '2026-04-05',
        'first_start_local' => '2026-04-05 12:00:00',
        'first_end_local'   => '2026-04-05 13:00:00',
    ), $count);
}

$revision_dates = array('2026-03-22', '2026-03-29', '2026-04-05');
$revision_slots = array(
    ws_slot('2026-03-22', 201, false, array('2026-03-22 09:00:00', '2026-03-22 10:00:00')),
    ws_slot('2026-03-29', 202, false, array('2026-03-29 09:00:00', '2026-03-29 10:00:00')),
    ws_slot('2026-04-05', 203, false, array('2026-04-05 09:00:00', '2026-04-05 10:00:00')),
);

// An old-format record decodes without a latest_revision key and without slot
// pairs, and cancellation must not add either.
ws_assert(true === IARF_Cal_Worship_Series_Storage::insert('rec-old-format', ws_schedule(), ws_slots($revision_dates, 301)), 'old-format insert');
$old_format = IARF_Cal_Worship_Series_Storage::get('rec-old-format');
ws_assert(is_array($old_format), 'old-format record must read back');
ws_assert(false === array_key_exists('latest_revision', $old_format), 'an unmodified record must not gain a latest_revision key');
foreach ($old_format['slots'] as $old_slot) {
    ws_assert(array('local_date', 'event_id', 'cancelled') === array_keys($old_slot), 'an unmodified slot must not gain a planned pair');
}
$old_schedule_json = $db->rows['rec-old-format']['schedule_json'];
ws_assert(is_array(IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-old-format', 301, 1)), 'old-format cancellation');
ws_assert($old_schedule_json === $db->rows['rec-old-format']['schedule_json'], 'cancellation must not rewrite an unmodified schedule column');

ws_assert(true === IARF_Cal_Worship_Series_Storage::insert('rec-revision-1', ws_schedule(), ws_slots($revision_dates, 201)), 'revision series insert');

// A missing pair on a new slot, wrong zone, invalid date and half pair all fail.
$bad_new = $revision_slots;
$bad_new[] = ws_slot('2026-04-12', 204);
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $bad_new),
    'iarf_cal_worship_series_revision_planned_time_required',
    400,
    'new slot without expected times'
);

$wrong_zone_slots = $revision_slots;
$wrong_zone_slots[2]['planned_start_utc'] = '2026-04-05 22:00:00';
$wrong_zone_slots[2]['planned_end_utc']   = '2026-04-05 23:00:00';
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $wrong_zone_slots),
    'iarf_cal_worship_series_invalid_slots',
    400,
    'planned start outside the slot local date'
);

$invalid_date_slots = $revision_slots;
$invalid_date_slots[2]['planned_start_utc'] = '2026-02-30 09:00:00';
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $invalid_date_slots),
    'iarf_cal_worship_series_invalid_slots',
    400,
    'impossible planned date'
);

$half_pair = $revision_slots;
$half_pair[2] = array(
    'local_date'        => '2026-04-05',
    'event_id'          => 203,
    'cancelled'         => false,
    'planned_start_utc' => '2026-04-05 09:00:00',
);
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $half_pair),
    'iarf_cal_worship_series_invalid_slots',
    400,
    'half a planned pair'
);

$zero_duration = $revision_slots;
$zero_duration[2]['planned_end_utc'] = $zero_duration[2]['planned_start_utc'];
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $zero_duration),
    'iarf_cal_worship_series_invalid_slots',
    400,
    'zero-length planned pair'
);

// Malformed or unsupported revision metadata fails before any write.
$updates_before_revision = $db->update_calls;
$missing_key = ws_revision();
unset($missing_key['effective_from']);
ws_expect_error(IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, $missing_key, $revision_slots), 'iarf_cal_worship_series_invalid_revision_metadata', 400, 'missing effective_from');
ws_expect_error(IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, array_merge(ws_revision(), array('description' => 'secret')), $revision_slots), 'iarf_cal_worship_series_invalid_revision_metadata', 400, 'revision with event data');
ws_expect_error(IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(array('zone' => 'UTC')), $revision_slots), 'iarf_cal_worship_series_revision_zone_mismatch', 400, 'revision zone change');
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(array('effective_from' => '2026-04-06')), $revision_slots),
    'iarf_cal_worship_series_revision_cutoff_invalid',
    400,
    'revision starting before its cutoff'
);
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(array('rule' => array('freq' => 'HOURLY'))), $revision_slots),
    'iarf_cal_worship_series_invalid_revision_metadata',
    400,
    'unsupported revision rule'
);
ws_assert($updates_before_revision === $db->update_calls, 'rejected revision metadata must not reach the update');
ws_assert(1 === (int) $db->rows['rec-revision-1']['revision'], 'rejected revision metadata must not advance the revision');

// Stale revision and a caller transaction are both required.
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 2, ws_revision(), $revision_slots),
    'iarf_cal_worship_series_revision_conflict',
    409,
    'stale revision for apply_revision'
);
IARF_Database_Transaction_Control::$state = false;
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $revision_slots),
    'iarf_cal_worship_series_transaction_required',
    503,
    'apply_revision outside a transaction'
);
IARF_Database_Transaction_Control::$state = true;

// First revision: the original schedule is untouched, the wrapper and slot
// pairs are stored.
$first_revision = IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 1, ws_revision(), $revision_slots);
ws_assert(is_array($first_revision), 'the first revision must succeed');
ws_assert(2 === $first_revision['revision'], 'the first revision must advance the revision');
ws_assert(ws_schedule() === $first_revision['schedule'], 'a revision must not rewrite the original schedule');
ws_assert(ws_revision() === $first_revision['latest_revision'], 'the latest revision must round-trip exactly');
ws_assert($revision_slots === $first_revision['slots'], 'planned slot pairs must round-trip exactly');

$stored_schedule = json_decode($db->rows['rec-revision-1']['schedule_json'], true);
ws_assert(array('rule', 'first_start_local', 'first_end_local', 'zone', 'latest_revision') === array_keys($stored_schedule), 'the schedule column must keep the original wrapper and add only latest_revision');
ws_assert(array_keys(ws_revision()) === array_keys($stored_schedule['latest_revision']), 'the stored revision must keep its closed key order');
ws_assert(false === strpos($db->rows['rec-revision-1']['schedule_json'], 'secret'), 'the schedule column must never carry event data');

// Second revision: the same already-revised slot changes time again, and an
// omitted pair keeps the stored expectation rather than dropping it.
$second_slots = $first_revision['slots'];
$second_slots[2]['planned_start_utc'] = '2026-04-05 10:00:00';
$second_slots[2]['planned_end_utc']   = '2026-04-05 11:00:00';
$second_slots[0] = ws_slot('2026-03-22', 201);
$second_revision = IARF_Cal_Worship_Series_Storage::apply_revision(
    'rec-revision-1',
    2,
    ws_later_revision(2),
    $second_slots
);
ws_assert(is_array($second_revision), 'the second revision must succeed');
ws_assert(3 === $second_revision['revision'], 'the second revision must advance the revision');
ws_assert(ws_schedule() === $second_revision['schedule'], 'the second revision must keep the original schedule');
ws_assert('2026-04-05' === $second_revision['latest_revision']['effective_from'], 'the second revision must replace the stored cutoff');
ws_assert('2026-04-05 12:00:00' === $second_revision['latest_revision']['first_start_local'], 'the second revision must replace the stored replacement schedule');
ws_assert('2026-04-05 10:00:00' === $second_revision['slots'][2]['planned_start_utc'], 'the revised slot must take its new expected time');
ws_assert('2026-03-22 09:00:00' === $second_revision['slots'][0]['planned_start_utc'], 'an omitted pair must keep the stored expectation');

// A revision cannot move its cutoff backwards.
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 3, ws_revision(), $revision_slots),
    'iarf_cal_worship_series_revision_cutoff_invalid',
    400,
    'revision cutoff moving backwards'
);

// Non-destructive slot rules.
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 3, ws_later_revision(2), array($second_slots[0], $second_slots[1])),
    'iarf_cal_worship_series_revision_slot_removed',
    409,
    'dropping an existing slot'
);

$changed_date = $second_slots;
$changed_date[1] = ws_slot('2026-03-30', 202, false, array('2026-03-30 08:00:00', '2026-03-30 09:00:00'));
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 3, ws_later_revision(2), $changed_date),
    'iarf_cal_worship_series_revision_slot_changed',
    409,
    'moving an existing slot to another date'
);

$changed_id = $second_slots;
$changed_id[2]['event_id'] = 999;
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 3, ws_later_revision(2), $changed_id),
    'iarf_cal_worship_series_revision_slot_removed',
    409,
    'replacing an existing event identity'
);

$new_cancelled = $second_slots;
$new_cancelled[] = ws_slot('2026-04-12', 204, true, array('2026-04-12 08:00:00', '2026-04-12 09:00:00'));
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 3, ws_later_revision(3), $new_cancelled),
    'iarf_cal_worship_series_revision_new_slot_cancelled',
    400,
    'a new slot added as cancelled'
);

// Cancellation and restoration keep the revision wrapper and slot pairs.
$cancelled_after_revision = IARF_Cal_Worship_Series_Storage::mark_cancelled('rec-revision-1', 202, 3);
ws_assert(is_array($cancelled_after_revision), 'cancellation after a revision must succeed');
ws_assert(true === $cancelled_after_revision['slots'][1]['cancelled'], 'the cancellation must mark its slot');
ws_assert('2026-03-29 09:00:00' === $cancelled_after_revision['slots'][1]['planned_start_utc'], 'cancellation must keep the planned pair');
ws_assert($second_revision['latest_revision'] === $cancelled_after_revision['latest_revision'], 'cancellation must keep the latest revision');

$restored_after_revision = IARF_Cal_Worship_Series_Storage::mark_restored('rec-revision-1', 202, 4);
ws_assert(is_array($restored_after_revision), 'restoration after a revision must succeed');
ws_assert(false === $restored_after_revision['slots'][1]['cancelled'], 'restoration must clear its marker');
ws_assert('2026-03-29 09:00:00' === $restored_after_revision['slots'][1]['planned_start_utc'], 'restoration must keep the planned pair');
ws_assert($second_revision['latest_revision'] === $restored_after_revision['latest_revision'], 'restoration must keep the latest revision');

// A revision cannot restore something the header still marks cancelled.
$uncancel_slots = $restored_after_revision['slots'];
$uncancel_slots[1]['cancelled'] = true;
$cancel_again = IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 5, ws_later_revision(2), $uncancel_slots);
ws_assert(is_array($cancel_again) && 6 === $cancel_again['revision'], 'a revision may cancel an existing slot');

$uncancel = $cancel_again['slots'];
$uncancel[1]['cancelled'] = false;
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $uncancel),
    'iarf_cal_worship_series_revision_uncancel_unsupported',
    409,
    'a revision restoring a cancelled slot'
);

// Caps block instead of truncating.
$cap_slots = $cancel_again['slots'];
for ($i = 0; $i < 100; $i++) {
    $date = gmdate('Y-m-d', strtotime('2026-04-12 +' . $i . ' days'));
    $cap_slots[] = ws_slot($date, 500 + $i, false, array($date . ' 08:00:00', $date . ' 09:00:00'));
}
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $cap_slots),
    'iarf_cal_worship_series_invalid_slots',
    400,
    'more than 100 slots'
);

$horizon_slots = $cancel_again['slots'];
$horizon_slots[] = ws_slot('2036-04-06', 700, false, array('2036-04-06 08:00:00', '2036-04-06 09:00:00'));
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $horizon_slots),
    'iarf_cal_worship_series_revision_cap_horizon',
    409,
    'a slot beyond ten civil years'
);
ws_assert(6 === (int) $db->rows['rec-revision-1']['revision'], 'a rejected slot list must not advance the revision');

// A lost CAS race surfaces as a conflict, not a false success.
$db->concurrent_revision_once = 12;
$race = IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $cancel_again['slots']);
ws_expect_error($race, 'iarf_cal_worship_series_revision_conflict', 409, 'lost apply_revision CAS race');
ws_assert(12 === (int) ($race->get_error_data()['current_revision'] ?? 0), 'a lost revision race must report the fresh revision');
$db->rows['rec-revision-1']['revision'] = 6;

// An update fault and a corrupt read-back are both reported, never accepted.
$db->fail_next_update = true;
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $cancel_again['slots']),
    'iarf_cal_worship_series_update_failed',
    503,
    'apply_revision update fault'
);

$db->corrupt_schedule_json_after_update = json_encode(ws_schedule());
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $cancel_again['slots']),
    'iarf_cal_worship_series_update_unverified',
    503,
    'apply_revision read-back mismatch'
);
$db->rows['rec-revision-1']['revision'] = 6;

$db->fail_read_once_after_update = true;
ws_expect_error(
    IARF_Cal_Worship_Series_Storage::apply_revision('rec-revision-1', 6, ws_later_revision(2), $cancel_again['slots']),
    'iarf_cal_worship_series_read_failed',
    503,
    'apply_revision read-back fault'
);

// --- Boundary proof --------------------------------------------------------
$table_names = array_column($db->inserts, 'table');
$table_names = array_merge($table_names, array_column($db->updates, 'table'));
foreach ($table_names as $table_name) {
    ws_assert($db->table === $table_name, 'storage must only write its own table');
}
foreach ($db->queries as $query) {
    ws_assert(false === strpos($query, 'iarf_cal_events'), 'storage must never touch the native events table');
}
ws_assert(array() === IARF_Database_Transaction_Control::$controls, 'the helper must never control a transaction');

echo "Worship Calendar series storage contract passed.\n";
