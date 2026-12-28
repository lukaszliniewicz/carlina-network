<?php
/** Disposable, offline recording-plan migration contract checks. */
declare(strict_types=1);

define('ABSPATH', sys_get_temp_dir() . '/iarf-recording-plan-test-' . getmypid() . '/');
define('ARRAY_A', 'ARRAY_A');
define('WP_CLI', true);
final class WP_Error {
    public function __construct(private string $code, private string $message) {}
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
$GLOBALS['options'] = [];
$GLOBALS['fail_option'] = null;
$GLOBALS['option_writes'] = [];
$GLOBALS['cache_deletes'] = [];
$GLOBALS['option_cache'] = [];
$GLOBALS['option_autoload'] = [];
$GLOBALS['cache_delete_fault'] = false;
function maybe_serialize($value): string { return is_array($value) || is_object($value) ? serialize($value) : (string) $value; }
function maybe_unserialize($value) { $result = @unserialize($value); return false === $result && 'b:0;' !== $value ? $value : $result; }
function get_option($key, $default = false) {
    if (array_key_exists($key, $GLOBALS['option_cache'])) return $GLOBALS['option_cache'][$key] ?? $default;
    if (isset($GLOBALS['option_cache']['alloptions'][$key])) return $GLOBALS['option_cache']['alloptions'][$key];
    if (isset($GLOBALS['option_cache']['notoptions'][$key])) return $default;
    return $GLOBALS['options'][$key] ?? $default;
}
function update_option($key, $value, $autoload = null): bool {
    unset($autoload);
    $GLOBALS['option_writes'][] = $key;
    if ($GLOBALS['fail_option'] === $key) return false;
    if (get_option($key, null) === $value) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function wp_cache_delete($key, $group): void {
    if ($GLOBALS['cache_delete_fault']) { $GLOBALS['cache_delete_fault'] = false; throw new RuntimeException('simulated crash before cache invalidation'); }
    $GLOBALS['cache_deletes'][] = [$key, $group];
    unset($GLOBALS['option_cache'][$key]);
}
final class WP_CLI {
    public static array $registered = [];
    public static array $reports = [];
    public static function line($message): void { self::$reports[] = $message; }
    public static function success($message): void { unset($message); }
    public static function error($message): never { throw new RuntimeException($message); }
    public static function add_command($name, $callback): void { self::$registered[$name] = $callback; }
}

final class RecordingPlanDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $columns = [];
    public array $courses = [];
    public array $syllabus = [];
    public array $snapshots = [['id' => 33, 'snapshot_json' => '{"syllabus":[{"id":7}]}', 'checksum' => 'immutable']];
    public array $queries = [];
    public array $reads = [];
    public array $ddl = [];
    public ?string $fail_sql = null;
    public ?string $fail_metadata = null;
    public bool $lock_available = true;
    public bool $table_exists = true;
    public bool $invalid_values = false;
    public string $engine = 'InnoDB';
    public $before_commit = null;
    private ?array $transaction = null;
    public function __construct() {
        $this->columns = ['courses' => [['Field' => 'id']], 'syllabus' => [['Field' => 'id']]];
        $this->courses = [
            ['id' => 1, 'updated_at' => '2026-01-01 00:00:00', 'content_revision' => 8, 'published_revision_id' => 33, 'publication_state' => 'published', 'notify_participants' => 0, 'sync_state' => 'idle'],
            ['id' => 4, 'updated_at' => '2026-01-02 00:00:00', 'content_revision' => 2, 'published_revision_id' => 0, 'publication_state' => 'draft', 'notify_participants' => 1, 'sync_state' => 'idle'],
        ];
        $this->syllabus = [['id' => 7, 'course_id' => 1, 'recording_url' => '', 'calendar_event_id' => 24, 'reminder_sent' => 1]];
    }
    public function get_charset_collate(): string { return 'DEFAULT CHARSET=utf8mb4'; }
    public function esc_like($text): string { return addcslashes($text, '_%\\'); }
    public function prepare($sql, ...$args): string {
        foreach ($args as $arg) {
            $replacement = is_int($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
            $sql = preg_replace_callback('/%[ds]/', static fn() => $replacement, $sql, 1);
        }
        return $sql;
    }
    public function get_var($sql) {
        $this->last_error = ''; $this->reads[] = $sql;
        if (str_contains($sql, 'GET_LOCK')) return $this->lock_available ? '1' : '0';
        if (str_contains($sql, 'RELEASE_LOCK')) return '1';
        if (str_starts_with($sql, 'SHOW TABLES')) {
            if (!$this->table_exists) return null;
            return preg_match("/LIKE '([^']+)'/", $sql, $match) ? str_replace('\\', '', $match[1]) : null;
        }
        if (str_starts_with($sql, 'SELECT COUNT(*)')) {
            $rows = str_contains($sql, 'syllabus') ? $this->syllabus : $this->courses;
            if (!str_contains($sql, 'WHERE')) return count($rows);
            if ($this->invalid_values) return 1;
            $allowed = str_contains($sql, 'syllabus') ? ['inherit', 'planned', 'not_planned'] : ['unspecified', 'planned', 'not_planned'];
            return count(array_filter($rows, static fn($row) => !in_array($row['recording_plan'] ?? null, $allowed, true)));
        }
        throw new RuntimeException('Unexpected read: ' . $sql);
    }
    public function get_results($sql, $output = ARRAY_A) {
        unset($output); $this->last_error = ''; $this->reads[] = $sql;
        if (str_starts_with($sql, 'SELECT option_name, option_value FROM `wp_options`')) {
            $names = [IARF_LMS_Recording_Plan_Command::LEGACY_OPTION, IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION, IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION, IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION];
            $rows = [];
            foreach ($names as $name) if (array_key_exists($name, $GLOBALS['options'])) $rows[] = ['option_name' => $name, 'option_value' => maybe_serialize($GLOBALS['options'][$name])];
            return $rows;
        }
        if (str_starts_with($sql, 'SHOW TABLE STATUS')) return [['Engine' => $this->engine]];
        if (str_starts_with($sql, 'SHOW COLUMNS')) {
            $suffix = str_contains($sql, 'syllabus') ? 'syllabus' : 'courses';
            if ($this->fail_metadata === $suffix) { $this->last_error = 'metadata unavailable'; return null; }
            return $this->columns[$suffix];
        }
        if (str_starts_with($sql, 'SELECT id, recording_plan')) return array_map(static fn($row) => ['id' => $row['id'], 'recording_plan' => $row['recording_plan']], $this->courses);
        throw new RuntimeException('Unexpected results: ' . $sql);
    }
    public function add_column(string $suffix, string $default): void {
        $this->columns[$suffix][] = ['Field' => 'recording_plan', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => $default, 'Extra' => ''];
        $property = 'courses' === $suffix ? 'courses' : 'syllabus';
        foreach ($this->{$property} as &$row) $row['recording_plan'] ??= $default;
        unset($row);
    }
    public function query($sql) {
        $this->last_error = ''; $this->queries[] = $sql;
        if (null !== $this->fail_sql && str_contains($sql, $this->fail_sql)) { $this->last_error = 'injected failure'; return false; }
        if ('START TRANSACTION' === $sql) { $this->transaction = [$this->courses, $GLOBALS['options'], $GLOBALS['option_autoload']]; return 0; }
        if ('COMMIT' === $sql) { if (null !== $this->before_commit) ($this->before_commit)(); $this->transaction = null; return 0; }
        if ('ROLLBACK' === $sql) {
            if (null !== $this->transaction) [$this->courses, $GLOBALS['options'], $GLOBALS['option_autoload']] = $this->transaction;
            $this->transaction = null; return 0;
        }
        if (preg_match("/^INSERT INTO `wp_options` .*?VALUES \('([^']+)', '(.*)', 'no'\) ON DUPLICATE/s", $sql, $match)) {
            $name = $match[1];
            if ($GLOBALS['fail_option'] === $name) { $this->last_error = 'Could not persist injected option'; return false; }
            $GLOBALS['options'][$name] = maybe_unserialize(stripslashes($match[2]));
            $GLOBALS['option_autoload'][$name] = 'no';
            return 1;
        }
        if (str_starts_with($sql, 'ALTER TABLE')) {
            $suffix = str_contains($sql, 'syllabus') ? 'syllabus' : 'courses';
            $this->ddl[] = $sql;
            $this->add_column($suffix, 'courses' === $suffix ? 'unspecified' : 'inherit');
            return 0;
        }
        if (preg_match('/^UPDATE `wp_iarf_lms_courses` SET recording_plan = \'planned\', updated_at = updated_at WHERE id = (\d+) AND BINARY recording_plan = \'unspecified\'$/', $sql, $match)) {
            foreach ($this->courses as &$row) {
                if ((int) $row['id'] === (int) $match[1] && 'unspecified' === $row['recording_plan']) { $row['recording_plan'] = 'planned'; unset($row); return 1; }
            }
            unset($row); return 0;
        }
        throw new RuntimeException('Unexpected write: ' . $sql);
    }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/class-lms-recording-plan-command.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
$checks = 0;
function check($ok, string $message): void {
    ++$GLOBALS['checks'];
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function denied(callable $callback, string $fragment): void {
    try { $callback(); } catch (RuntimeException $error) { check(str_contains($error->getMessage(), $fragment), 'expected error: ' . $fragment . '; got ' . $error->getMessage()); return; }
    throw new RuntimeException('Expected denial: ' . $fragment);
}
function reset_db(): RecordingPlanDB {
    $GLOBALS['options'] = [
        'iarf_lms_db_version' => '1.14.0',
        'iarf_lms_localization_migration_pending' => '1',
        'free_library_localization_migration_pending' => '1',
        'iarf_lms_state_migration_pending' => '1',
        'iarf_lms_learning_migration_pending' => '1',
    ];
    $GLOBALS['fail_option'] = null; $GLOBALS['option_writes'] = []; $GLOBALS['cache_deletes'] = [];
    $GLOBALS['option_cache'] = []; $GLOBALS['option_autoload'] = []; $GLOBALS['cache_delete_fault'] = false;
    return $GLOBALS['wpdb'] = new RecordingPlanDB();
}
function unrelated_hash(RecordingPlanDB $db): string {
    $courses = $db->courses; $items = $db->syllabus;
    foreach ($courses as &$row) unset($row['recording_plan']); unset($row);
    foreach ($items as &$row) unset($row['recording_plan']); unset($row);
    $flags = array_filter($GLOBALS['options'], static fn($key) => !str_starts_with($key, 'iarf_lms_recording_plan_'), ARRAY_FILTER_USE_KEY);
    return hash('sha256', serialize([$courses, $items, $db->snapshots, $flags]));
}
$command = new IARF_LMS_Recording_Plan_Command();
$init = ['yes' => true, 'initialize-existing' => true, 'site-default' => 'planned'];
check('IARF_LMS_Recording_Plan_Command' === WP_CLI::$registered['iarf-lms recording-plan'], 'CLI registration');
$db = reset_db(); $before = serialize([$db->courses, $db->syllabus, $GLOBALS['options']]);
$command->preflight([], []);
denied(fn() => $command->verify([], []), 'verification failed');
check([] === $db->queries && [] === $GLOBALS['option_writes'], 'preflight/verify no DDL, DML or option writes');
check($before === serialize([$db->courses, $db->syllabus, $GLOBALS['options']]), 'read-only state unchanged');
$report = $command->audit();
check('unspecified' === $report['site_default'] && null === $report['initialization'], 'generic default and receipt reported');
denied(fn() => $command->apply([], []), '--yes');
check([] === $db->queries, 'denied apply no SQL mutation');
foreach ([['yes' => true, 'site-default' => 'planned'], ['yes' => true, 'initialize-existing' => true], ['yes' => true, 'initialize-existing' => true, 'site-default' => 'not_planned']] as $flags) denied(fn() => $command->apply([], $flags), 'together');
$hash = unrelated_hash($db);
$command->apply([], ['yes' => true]);
check(2 === count($db->ddl), 'exactly two additive columns');
check('unspecified' === $db->courses[0]['recording_plan'] && 'inherit' === $db->syllabus[0]['recording_plan'], 'neutral DB defaults');
check(!isset($GLOBALS['options'][IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION]), 'generic apply does not adopt site default');
check(!isset($GLOBALS['options'][IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION]), 'generic apply no receipt');
check($hash === unrelated_hash($db), 'generic apply preserves revisions/snapshots/flags');
$report = $command->audit();
check($report['verified'] && 'varchar(20)' === $report['columns']['courses']['physical']['Type'] && 'NO' === $report['columns']['syllabus']['physical']['Null'] && 'inherit' === $report['columns']['syllabus']['physical']['Default'], 'report physical type/default/nullability');
$command->verify([], []); $command->apply([], ['yes' => true]);
check(2 === count($db->ddl), 'generic retries no DDL');
$command->apply([], $init);
check(['planned', 'planned'] === array_column($db->courses, 'recording_plan'), 'IARF baseline courses planned');
check('inherit' === $db->syllabus[0]['recording_plan'], 'existing items inherit new baseline');
check([1 => 'planned', 4 => 'planned'] === get_option(IARF_LMS_Recording_Plan_Command::LEGACY_OPTION), 'legacy map exact captured IDs');
check('planned' === get_option(IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION), 'IARF site default planned');
$receipt = get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION);
check(2 === $receipt['course_count'] && 2 === $receipt['courses_updated'] && [1, 4] === $receipt['course_ids'] && 1 === $receipt['syllabus_count'] && null === $receipt['source_settings_before'][IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION], 'receipt exact counts, IDs and prior setting');
check($hash === unrelated_hash($db), 'initialization preserves revisions/publications/timestamps/notifications/snapshot bytes/flags');
$db->courses[0]['recording_plan'] = 'not_planned';
$db->courses[] = array_merge($db->courses[0], ['id' => 91, 'recording_plan' => 'unspecified']);
$GLOBALS['options'][IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION] = 'not_planned';
$before = serialize([$db->courses, $GLOBALS['options']]);
$command->apply([], $init);
check($before === serialize([$db->courses, $GLOBALS['options']]), 'retry preserves later edits, new courses, site default and exact receipt');

$db = reset_db(); $db->add_column('courses', 'unspecified'); $db->add_column('syllabus', 'inherit');
$db->courses[0]['recording_plan'] = 'not_planned'; $db->syllabus[0]['recording_plan'] = 'not_planned';
$GLOBALS['options'][IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION] = 'unspecified';
$command->apply([], $init);
check('not_planned' === $db->courses[0]['recording_plan'] && 'not_planned' === $db->syllabus[0]['recording_plan'], 'explicit existing course/item overrides preserved');
check([1 => 'not_planned', 4 => 'planned'] === get_option(IARF_LMS_Recording_Plan_Command::LEGACY_OPTION), 'legacy map reflects preserved explicit choices');
check(1 === get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION)['courses_explicit_preserved'], 'preserved overrides reported');

foreach (['1.13.9', '1.14.1'] as $baseline) {
    $db = reset_db(); $GLOBALS['options']['iarf_lms_db_version'] = $baseline;
    denied(fn() => $command->apply([], ['yes' => true]), 'exactly 1.14.0');
    check([] === $db->queries && [] === $GLOBALS['option_writes'], 'baseline mismatch fails before mutation');
}
foreach (['Type' => 'varchar(40)', 'Null' => 'YES', 'Default' => 'planned', 'Extra' => 'STORED GENERATED'] as $field => $value) {
    $db = reset_db(); $db->add_column('courses', 'unspecified'); $db->columns['courses'][1][$field] = $value;
    denied(fn() => $command->apply([], ['yes' => true]), 'Conflicting');
    check([] === $db->queries && [] === $GLOBALS['option_writes'], 'conflicting shape fails closed: ' . $field);
}
$db = reset_db(); $db->add_column('courses', 'unspecified'); $db->courses[0]['recording_plan'] = 'PLANNED';
denied(fn() => $command->apply([], ['yes' => true]), 'Invalid or unreadable');
check([] === $db->queries, 'noncanonical values fail before DDL');
$db = reset_db(); $db->add_column('syllabus', 'inherit'); $db->syllabus[0]['recording_plan'] = 'unspecified';
denied(fn() => $command->apply([], ['yes' => true]), 'Invalid or unreadable');
check([] === $db->queries, 'syllabus rejects unspecified outside strict item enum');
$db = reset_db(); $db->prefix = 'wp_bad`';
denied(fn() => $command->apply([], ['yes' => true]), 'Invalid LMS table prefix');
check([] === $db->reads && [] === $db->queries, 'invalid prefix never reaches database');
$db = reset_db(); $db->table_exists = false;
denied(fn() => $command->apply([], ['yes' => true]), 'Missing or unreadable');
$db = reset_db(); $db->fail_metadata = 'syllabus';
denied(fn() => $command->apply([], ['yes' => true]), 'Unreadable column metadata');
check([] === $db->queries, 'failed metadata not mistaken for missing column');
$db = reset_db(); $db->lock_available = false;
denied(fn() => $command->apply([], ['yes' => true]), 'lock is unavailable');
check([] === $db->queries, 'mutex collision no mutation');
$db = reset_db(); $db->engine = 'MyISAM';
denied(fn() => $command->apply([], $init), 'InnoDB');
check([] === $db->queries, 'nontransactional initialization refused before DDL');
$db = reset_db(); $db->fail_sql = 'ALTER TABLE `wp_iarf_lms_syllabus`';
denied(fn() => $command->apply([], $init), 'injected failure');
check(1 === count($db->ddl) && !isset($GLOBALS['options'][IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION]), 'partial DDL no success marker');
$db->fail_sql = null; $command->apply([], $init);
check(2 === count($db->ddl) && $command->audit()['verified'], 'partial DDL retry adds only missing column');
foreach (['UPDATE ', 'COMMIT'] as $failure) {
    $db = reset_db(); $hash = unrelated_hash($db); $db->fail_sql = $failure;
    denied(fn() => $command->apply([], $init), 'injected failure');
    check(['unspecified', 'unspecified'] === array_column($db->courses, 'recording_plan'), 'transaction rolls back courses on ' . $failure);
    check(null === get_option(IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION, null) && null === get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION, null), 'failed transaction no receipt/marker');
    check($hash === unrelated_hash($db), 'failed transaction preserves unrelated state');
    check([] === $GLOBALS['cache_deletes'] && [] === $GLOBALS['option_writes'], 'rollback never publishes or invalidates WordPress caches');
    $db->fail_sql = null; $command->apply([], $init); check($command->audit()['verified'], 'transaction retry succeeds');
}
$db = reset_db(); $GLOBALS['fail_option'] = IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION;
denied(fn() => $command->apply([], $init), 'Could not persist');
check(null === get_option(IARF_LMS_Recording_Plan_Command::LEGACY_OPTION, null) && null === get_option(IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION, null), 'option failure rolls back earlier option writes');
check(['unspecified', 'unspecified'] === array_column($db->courses, 'recording_plan'), 'option failure rolls back DML');
$db = reset_db(); $GLOBALS['options'][IARF_LMS_Recording_Plan_Command::LEGACY_OPTION] = [1 => 'planned'];
denied(fn() => $command->apply([], $init), 'without an initialization receipt');
check([] === $db->queries, 'orphaned legacy map fails closed');

// Persistent-cache state is deliberately independent of transactional options.
// A cache entry left by an older pre-COMMIT publication must not be authority.
$db = reset_db();
$cached_receipt = $receipt; $cached_receipt['initialized_at'] = 'uncommitted-cache-only';
$GLOBALS['option_cache'] = [
    IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION => $cached_receipt,
    IARF_LMS_Recording_Plan_Command::LEGACY_OPTION => [1 => 'not_planned', 4 => 'planned'],
    IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION => 'not_planned',
    IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION => '1.14.5',
    'unrelated_cached_key' => 'retain-me',
];
check(null === $command->audit()['initialization'], 'audit uses committed DB truth despite cached completed receipt');
$command->apply([], $init);
check(['planned', 'planned'] === array_column($db->courses, 'recording_plan'), 'cached completed receipt cannot bypass real initialization');
check('uncommitted-cache-only' !== get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION)['initialized_at'], 'database receipt replaces stale cached completion');
check([1 => 'planned', 4 => 'planned'] === get_option(IARF_LMS_Recording_Plan_Command::LEGACY_OPTION), 'stale cached legacy map cannot alter committed adoption');
check('retain-me' === $GLOBALS['option_cache']['unrelated_cached_key'], 'cache healing preserves unrelated keys');
check([] === $GLOBALS['option_writes'], 'command never invokes cache-publishing update_option');

$db = reset_db();
$GLOBALS['option_cache'] = [
    IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION => null,
    IARF_LMS_Recording_Plan_Command::LEGACY_OPTION => null,
    IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION => 'unspecified',
    IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION => null,
    'alloptions' => ['another_option' => 'still-cached'],
    'notoptions' => [IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION => true],
    'unrelated_cached_key' => 'retain-me',
];
$cache_before = $GLOBALS['option_cache'];
$db->before_commit = static function() use ($cache_before): void {
    check($cache_before === $GLOBALS['option_cache'], 'all persistent caches unchanged before COMMIT');
    check([] === $GLOBALS['cache_deletes'], 'no cache invalidation before COMMIT');
    check(null === get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION, null), 'uncommitted receipt not published to WordPress');
    check('unspecified' === get_option(IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION), 'uncommitted default not published to WordPress');
};
$command->apply([], $init);
check('planned' === get_option(IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION), 'committed default visible after scoped invalidation');
check(['no', 'no', 'no', 'no'] === array_values($GLOBALS['option_autoload']), 'all four direct option upserts disable autoload');
check(6 === count($GLOBALS['cache_deletes']), 'only own four option keys plus alloptions/notoptions invalidated');
check(['unrelated_cached_key' => 'retain-me'] === $GLOBALS['option_cache'], 'post-COMMIT invalidation leaves unrelated cache intact');

// Simulate termination at the first post-COMMIT cache deletion. Database state
// remains committed, while cached negative/default entries retain older values.
$db = reset_db();
$GLOBALS['option_cache'] = [
    IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION => null,
    IARF_LMS_Recording_Plan_Command::LEGACY_OPTION => null,
    IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION => 'unspecified',
    IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION => null,
    'alloptions' => [IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION => 'unspecified'],
    'notoptions' => [IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION => true],
];
$GLOBALS['cache_delete_fault'] = true;
denied(fn() => $command->apply([], $init), 'simulated crash before cache invalidation');
check(isset($GLOBALS['options'][IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION]), 'COMMIT survives post-commit invalidation interruption');
check(null === get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION, null), 'separate persistent cache remains stale after interruption');
check(null !== $command->audit()['initialization'], 'direct DB audit sees committed receipt through stale negative cache');
$db->courses[0]['recording_plan'] = 'not_planned';
$db->courses[] = array_merge($db->courses[0], ['id' => 92, 'recording_plan' => 'unspecified']);
$committed_before_retry = serialize([$db->courses, $GLOBALS['options']]);
$command->apply([], $init);
check($committed_before_retry === serialize([$db->courses, $GLOBALS['options']]), 'committed receipt retry preserves later edits/new courses and exact receipt');
check(null !== get_option(IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION, null), 'retry heals stale receipt cache');
check('planned' === get_option(IARF_LMS_Recording_Plan_Command::DEFAULT_OPTION), 'retry heals stale site default cache');
check([1 => 'planned', 4 => 'planned'] === get_option(IARF_LMS_Recording_Plan_Command::LEGACY_OPTION), 'retry heals stale legacy-default cache');
check(6 === count($GLOBALS['cache_deletes']), 'retry evicts only allowed six cache keys');

// Exercise the full install's DDL and physical verification without WordPress
// bootstrap, sockets, dbDelta reconciliation or external plugin update checks.
function dbDelta($sql): void {
    $GLOBALS['install_ddl'][] = $sql;
    if (preg_match('/CREATE TABLE wp_iarf_lms_(courses|syllabus) \(/', $sql, $match)) {
        if (str_contains($sql, "recording_plan varchar(20) NOT NULL DEFAULT '")) $GLOBALS['wpdb']->add_column($match[1], 'courses' === $match[1] ? 'unspecified' : 'inherit');
    }
}
mkdir(ABSPATH . 'wp-admin/includes', 0700, true);
file_put_contents(ABSPATH . 'wp-admin/includes/upgrade.php', "<?php\n// Disposable test bootstrap.\n");
try {
    $db = reset_db(); $GLOBALS['install_ddl'] = [];
    check(true === IARF_LMS_DB_Installer::install(), 'controlled full install verifies recording scope');
    check('1.14.0' === IARF_LMS_DB_Installer::db_version(), 'base installer marker pinned');
    check('1.14.5' === get_option(IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION), 'full install stamps independent scope');
    check('unspecified' === $db->courses[0]['recording_plan'] && 'inherit' === $db->syllabus[0]['recording_plan'], 'fresh DDL includes neutral columns');
    check(!isset($GLOBALS['options'][IARF_LMS_Recording_Plan_Command::INITIALIZATION_OPTION]), 'full install never implicitly initializes IARF baseline');
    $db = reset_db(); $db->fail_metadata = 'syllabus';
    check(is_wp_error(IARF_LMS_DB_Installer::install()), 'installer fails physical verification');
    check(!isset($GLOBALS['options'][IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION]), 'installer never stamps unverified scope');
    $db = reset_db(); $GLOBALS['fail_option'] = IARF_LMS_Recording_Plan_Command::SCHEMA_OPTION;
    check(is_wp_error(IARF_LMS_DB_Installer::install()), 'installer propagates marker persistence failure');
} finally {
    unlink(ABSPATH . 'wp-admin/includes/upgrade.php');
    rmdir(ABSPATH . 'wp-admin/includes'); rmdir(ABSPATH . 'wp-admin'); rmdir(ABSPATH);
}
echo 'Recording-plan migration: ' . $checks . " checks passed.\n";
