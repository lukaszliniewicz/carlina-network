<?php
/**
 * The calendar schema upgrade runs under a named lock, records its version only when every statement
 * succeeded and the schema of this release is in place, waits before retrying a failed run, and does
 * not alter tables that a fresh install has yet to create. A reminder queue without its attempts column gets it on
 * the next request after the update, and a queue that still lacks it does not hold back the release.
 *
 * The upgrade functions are read from the bootstrap by their declarations and run as the file declares
 * them, against an in-memory stand-in for $wpdb.
 */
declare(strict_types=1);
function iarf_network_short_name(): string { return 'IARF'; }

ini_set('error_log', '/dev/null');
if (!defined('IARF_CAL_VERSION')) {
    define('IARF_CAL_VERSION', '1.3.33');
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}

$root = dirname(__DIR__);
$bootstrap = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php';

function upgrade_test_load_functions(string $file, array $names): void {
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || T_FUNCTION !== $tokens[$i][0]) {
            continue;
        }
        $j = $i + 1;
        while (is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
            $j++;
        }
        $name = is_array($tokens[$j]) ? $tokens[$j][1] : '';
        if (!in_array($name, $names, true)) {
            continue;
        }
        $code = '';
        $depth = 0;
        $opened = false;
        for ($k = $i; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $code .= $text;
            if ('{' === $text) {
                $depth++;
                $opened = true;
            } elseif ('}' === $text && --$depth === 0 && $opened) {
                break;
            }
        }
        eval($code);
    }
}

$GLOBALS['upgrade_options'] = array();
$GLOBALS['upgrade_transients'] = array();

function get_option($name, $default = false) {
    return array_key_exists($name, $GLOBALS['upgrade_options']) ? $GLOBALS['upgrade_options'][$name] : $default;
}

function update_option($name, $value, $autoload = null) {
    $GLOBALS['upgrade_options'][$name] = $value;
    return true;
}

function get_transient($name) {
    return $GLOBALS['upgrade_transients'][$name] ?? false;
}

function set_transient($name, $value, $expiration = 0) {
    $GLOBALS['upgrade_transients'][$name] = $value;
    return true;
}

function iarf_cal_generate_missing_slugs() {
}

function iarf_cal_add_rewrite_rules() {
}

function iarf_cal_normalize_legacy_dash_slugs() {
}

function flush_rewrite_rules($hard = true) {
}

class IARF_Cal_Database {
    public static function create_tables() {
        $GLOBALS['upgrade_db']->create_schema();
    }

    // The per-request course seed check has no work in this upgrade test.
    public static function complete_course_publication_seed() {
    }

    public static function insert_default_data() {
    }

    public static function migrate_organiser_types() {
    }

    // The 1.3.34 category and course steps are tested in their own tests.
    public static function migrate_category_kinds($current_version) {
    }

    public static function migrate_course_publication_settings($current_version) {
    }

    public static function sync_shadow_post($event_id) {
    }
}

/** In-memory stand-in for the parts of $wpdb the upgrade uses. */
final class Upgrade_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $lock_free = true;
    /** @var array<string,array{indexes:array<string,bool>,columns:array<string,bool>}> */
    public array $tables = array();
    /** Statements containing this text fail. */
    public string $failing = '';
    public int $statements = 0;
    public int $failed_statements = 0;
    /** Whether the table definitions this release creates add the reminder queue's attempts column. */
    public bool $dbdelta_adds_attempts = true;
    /** Whether the table definitions this release creates add the reply switch of calendar events. */
    public bool $dbdelta_adds_ask_attendance = true;

    public function prepare($query, ...$args) {
        $index = 0;
        return preg_replace_callback('/%[sd]/', function ($match) use (&$index, $args) {
            $value = $args[$index] ?? '';
            $index++;
            return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
        }, (string) $query);
    }

    public function get_var($sql) {
        if (preg_match("/SELECT (GET_LOCK|RELEASE_LOCK)\\(/", (string) $sql, $match)) {
            return 'GET_LOCK' === $match[1] ? ($this->lock_free ? '1' : '0') : '1';
        }
        if (preg_match("/SHOW TABLES LIKE '([^']*)'/", (string) $sql, $match)) {
            return isset($this->tables[$match[1]]) ? $match[1] : null;
        }
        return null;
    }

    public function get_row($sql) {
        $sql = (string) $sql;
        if (preg_match("/SHOW INDEXES FROM (\\S+) WHERE Key_name = '([^']*)'/", $sql, $match)) {
            $table = str_replace('`', '', $match[1]);
            return isset($this->tables[$table]['indexes'][$match[2]]) ? (object) array('Key_name' => $match[2]) : null;
        }
        if (preg_match("/SHOW COLUMNS FROM (\\S+) LIKE '([^']*)'/", $sql, $match)) {
            $table = str_replace('`', '', $match[1]);
            return isset($this->tables[$table]['columns'][$match[2]]) ? (object) array('Field' => $match[2]) : null;
        }
        return null;
    }

    public function get_col($sql) {
        return array();
    }

    public function query($sql) {
        $sql = (string) $sql;
        $this->statements++;
        if ('' !== $this->failing && false !== strpos($sql, $this->failing)) {
            return $this->fail($sql);
        }
        if (preg_match('/^ALTER TABLE (\S+) (?:DROP INDEX (\w+)|ADD (?:KEY|INDEX) (\w+))/', $sql, $match)) {
            $table = $match[1];
            if (!isset($this->tables[$table])) {
                return $this->fail($sql);
            }
            if ('' !== ($match[2] ?? '')) {
                unset($this->tables[$table]['indexes'][$match[2]]);
            } else {
                $this->tables[$table]['indexes'][$match[3]] = true;
            }
            return 1;
        }
        return 0;
    }

    private function fail(string $sql) {
        $this->failed_statements++;
        $this->last_error = 'Injected failure for: ' . $sql;
        return false;
    }

    /** The schema this release creates: every table, column and index the upgrade checks. */
    public function create_schema() {
        $p = $this->prefix;
        $this->tables = array(
            $p . 'iarf_cal_events'        => array('indexes' => array('parent_session_sort' => true, 'status_event_start' => true, 'category_status_start' => true, 'group_status_start' => true), 'columns' => $this->event_columns()),
            $p . 'iarf_cal_rosters'       => array('indexes' => array('group_id' => true), 'columns' => array()),
            $p . 'iarf_cal_roster_items'  => array('indexes' => array('roster_date' => true), 'columns' => array()),
            $p . 'iarf_cal_notifications' => array('indexes' => array(), 'columns' => $this->notification_columns()),
            $p . 'iarf_cal_categories'    => array('indexes' => array(), 'columns' => array('kind' => true)),
        );
    }

    /** The event columns this release relies on; the reply switch only when the definitions add it. */
    private function event_columns(): array {
        $columns = array('source_sub_id' => true);
        if ($this->dbdelta_adds_ask_attendance) {
            $columns['ask_attendance'] = true;
        }
        return $columns;
    }

    /** The reminder queue's columns this release creates; the attempts column only when the definitions add it. */
    private function notification_columns(): array {
        $columns = array('remind_before' => true);
        if ($this->dbdelta_adds_attempts) {
            $columns['attempts'] = true;
        }
        return $columns;
    }

    /** A site on an older release: the same tables, without the indexes the new release adds. */
    public function older_schema() {
        $this->create_schema();
        unset($this->tables[$this->prefix . 'iarf_cal_events']['indexes']['parent_session_sort']);
    }
}

upgrade_test_load_functions($bootstrap, array(
    'iarf_cal_check_upgrade',
    'iarf_cal_run_upgrade',
    'iarf_cal_table_exists',
    'iarf_cal_column_exists',
    'iarf_cal_schema_is_present',
));

$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $assertions++;
};

/** The stored public answers are given up under the release that was recorded at that moment. */
function iarf_cal_bump_public_cache_version() {
    $GLOBALS['upgrade_cache_bumps'][] = get_option('iarf_cal_version');
}

function upgrade_test_reset(string $version): Upgrade_Test_DB {
    $GLOBALS['upgrade_cache_bumps'] = array();
    $GLOBALS['upgrade_options'] = array('iarf_cal_version' => $version);
    $GLOBALS['upgrade_transients'] = array();
    $GLOBALS['upgrade_db'] = new Upgrade_Test_DB();
    $GLOBALS['wpdb'] = $GLOBALS['upgrade_db'];
    return $GLOBALS['upgrade_db'];
}

// 1. A site with every table and index of this release records the release.
$db = upgrade_test_reset('1.3.30');
$db->create_schema();
iarf_cal_check_upgrade();
$check('1.3.33' === get_option('iarf_cal_version'), 'a complete run records the release');
$check(false === get_transient('iarf_cal_schema_upgrade_retry'), 'a complete run sets no retry');
$check(0 === $db->failed_statements, 'a complete run fails no statement');
$check(array('1.3.33') === $GLOBALS['upgrade_cache_bumps'], 'the answers stored by the release before are given up once, after the release is recorded');
iarf_cal_check_upgrade();
$check(1 === count($GLOBALS['upgrade_cache_bumps']), 'a site at this release keeps its stored answers');

// 2. A failed index statement keeps the old version and schedules a retry.
$db = upgrade_test_reset('1.3.30');
$db->older_schema();
$db->failing = 'parent_session_sort';
iarf_cal_check_upgrade();
$check('1.3.30' === get_option('iarf_cal_version'), 'a failed statement leaves the recorded version unchanged');
$check(false !== get_transient('iarf_cal_schema_upgrade_retry'), 'a failed run schedules a retry');
$check(array() === $GLOBALS['upgrade_cache_bumps'], 'a failed run leaves the stored answers alone');
$statements_before_retry = $db->statements;
iarf_cal_check_upgrade();
$check($statements_before_retry === $db->statements, 'no statement is run again before the retry window ends');

// 3. A request that cannot take the lock leaves the upgrade to the request holding it.
$db = upgrade_test_reset('1.3.30');
$db->older_schema();
$db->lock_free = false;
iarf_cal_check_upgrade();
$check(0 === $db->statements, 'a request that finds the lock taken runs no statement');
$check('1.3.30' === get_option('iarf_cal_version'), 'a request that finds the lock taken records nothing');
$check(false === get_transient('iarf_cal_schema_upgrade_retry'), 'a request that finds the lock taken schedules no retry');

// 4. A fresh install creates its tables and indexes without altering tables that do not exist yet.
$db = upgrade_test_reset('0.0.0');
iarf_cal_check_upgrade();
$check(0 === $db->failed_statements, 'a fresh install alters no table before it exists');
$check('1.3.33' === get_option('iarf_cal_version'), 'a fresh install records the release once its schema is in place');
$check(true === iarf_cal_schema_is_present(), 'the schema check passes after a fresh install');

// 5. A site on the previous release has a reminder queue without the attempts column. The next request after the update adds
//    it, records the release, and runs nothing more on the requests after.
$db = upgrade_test_reset('1.3.32');
$db->create_schema();
$queue = $db->prefix . 'iarf_cal_notifications';
unset($db->tables[$queue]['columns']['attempts']);
iarf_cal_check_upgrade();
$check(isset($db->tables[$queue]['columns']['attempts']), 'the next request after the update adds the attempts column');
$check('1.3.33' === get_option('iarf_cal_version'), 'the upgrade that adds the attempts column records the release');
$check(0 === $db->failed_statements, 'adding the attempts column fails no statement');
$statements_after_upgrade = $db->statements;
iarf_cal_check_upgrade();
$check($statements_after_upgrade === $db->statements, 'the request after the upgrade runs no statement');

// 6. Where the definitions do not add the column, the release is still recorded, so the other steps do not run on every
//    request, and the log says that reminders go without retries until the column is added.
$log = tempnam(sys_get_temp_dir(), 'upgrade-log-');
ini_set('error_log', $log);
$db = upgrade_test_reset('1.3.32');
$db->dbdelta_adds_attempts = false;
$db->create_schema();
iarf_cal_check_upgrade();
$check('1.3.33' === get_option('iarf_cal_version'), 'a queue without the attempts column still records the release');
$check(!isset($db->tables[$queue]['columns']['attempts']), 'the test model leaves the column out, as a failed definition would');
$logged = (string) file_get_contents($log);
$check(str_contains($logged, 'has no attempts column'), 'the upgrade logs that the reminder queue has no attempts column');
ini_set('error_log', '/dev/null');
unlink($log);

// 8. The reply switch is a column of the events table. A site whose definitions do not add it is not recorded at the
//    release, so the next request runs the upgrade again; once the column is in place the release is recorded.
$events_table = $db->prefix . 'iarf_cal_events';
$db = upgrade_test_reset('1.3.32');
$db->dbdelta_adds_ask_attendance = false;
$db->create_schema();
iarf_cal_check_upgrade();
$check('1.3.32' === get_option('iarf_cal_version'), 'a site without the reply column is not recorded as upgraded');
$check(!isset($db->tables[$events_table]['columns']['ask_attendance']), 'the test model leaves the reply column out, as a failed definition would');
$db->dbdelta_adds_ask_attendance = true;
$db->create_schema();
unset($GLOBALS['upgrade_transients']['iarf_cal_schema_upgrade_retry']); // the retry window of a failed run has passed
iarf_cal_check_upgrade();
$check(version_compare((string) get_option('iarf_cal_version'), '1.3.32', '>'), 'the next upgrade with the column in place records the release');
$check(isset($db->tables[$events_table]['columns']['ask_attendance']), 'the reply column is in place after the retry');

// 7. The release that adds the column is the one this code ships: the version in the bootstrap is at least that release.
$bootstrap_source = (string) file_get_contents($bootstrap);
preg_match("/define\('IARF_CAL_VERSION', '([^']+)'\)/", $bootstrap_source, $version_match);
$check(isset($version_match[1]) && version_compare($version_match[1], '1.3.33', '>='), 'the bootstrap version must be at least the release that adds the attempts column');

echo "Calendar schema upgrade test passed ({$assertions} assertions).\n";
