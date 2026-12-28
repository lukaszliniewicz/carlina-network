<?php
/** Narrow document-resources migration (1.13.9 -> 1.14.0) + publication pin guard. */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('WP_CLI', true);

class WP_Error {
    private $code; private $message; private $data;
    public function __construct($code = '', $message = '', $data = []) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
    public function add_data($data) { $this->data = $data; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim((string) $value); }
function wp_json_encode($value, $options = 0) { return json_encode($value, $options); }
function wp_list_pluck($list, $field) {
    $out = [];
    foreach ((array) $list as $row) { $row = (array) $row; $out[] = $row[$field] ?? null; }
    return $out;
}

final class WP_CLI {
    public static function line($message) {}
    public static function warning($message) {}
    public static function success($message) {}
    public static function add_command($name, $callable) {}
    public static function error($message) {
        if ($message instanceof WP_Error) $message = $message->get_error_message();
        throw new RuntimeException((string) $message);
    }
}

$GLOBALS['test_options'] = [];
function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['test_options']) ? $GLOBALS['test_options'][$key] : $default;
}
function update_option($key, $value, $autoload = null) {
    unset($autoload);
    $GLOBALS['test_options'][$key] = $value;
    return true;
}
function add_option($key, $value, $deprecated = '', $autoload = false) {
    unset($deprecated, $autoload);
    if (!array_key_exists($key, $GLOBALS['test_options'])) $GLOBALS['test_options'][$key] = $value;
    return true;
}

function check_resources($ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "Document-resources migration test failed: {$message}\n"); exit(1); }
}

/** Fake Library descriptor service for the publication pin-guard check. */
final class Free_Library_Document_Resource_Service {
    public static function describe_many(array $requests, $user_id = 0, $context = 'view') {
        unset($user_id, $context);
        $out = [];
        foreach ($requests as $request) {
            $request = (array) $request;
            $out[(int) $request['item_id']] = self::describe((int) $request['item_id'], 0, $request['version_ids'] ?? []);
        }
        return $out;
    }
    public static function describe($item_id, $user_id = 0, $version_ids = [], $context = 'view') {
        unset($user_id, $context);
        $catalogue = [
            100 => [
                'item_id' => 100, 'title' => 'Source', 'language_codes' => ['en'],
                'edition_label' => '', 'metadata_only' => false, 'permalink' => '',
                'contributors' => [], 'provenance' => [],
                'versions' => [
                    ['id' => 50, 'language_codes' => ['en'], 'file_type' => 'pdf', 'label' => 'PDF',
                     'reader_url' => 'https://library.test/reader/50', 'download_url' => 'https://library.test/dl/50', 'external_url' => ''],
                ],
            ],
            200 => [
                'item_id' => 200, 'title' => 'German translation', 'language_codes' => ['de'],
                'edition_label' => '', 'metadata_only' => false, 'permalink' => '',
                'contributors' => [], 'provenance' => [],
                'versions' => [
                    ['id' => 60, 'language_codes' => ['de'], 'file_type' => 'pdf', 'label' => 'PDF (DE)',
                     'reader_url' => 'https://library.test/reader/60', 'download_url' => 'https://library.test/dl/60', 'external_url' => ''],
                ],
            ],
            300 => [
                'item_id' => 300, 'title' => 'External French edition', 'language_codes' => ['fr'],
                'edition_label' => '', 'metadata_only' => true, 'permalink' => '',
                'contributors' => [], 'provenance' => [],
                'versions' => [
                    ['id' => 70, 'language_codes' => ['fr'], 'file_type' => 'pdf', 'label' => 'External PDF',
                     'reader_url' => '', 'download_url' => '', 'external_url' => 'https://extern.example/doc-fr.pdf'],
                ],
            ],
        ];
        if (!isset($catalogue[(int) $item_id])) {
            return new WP_Error('library_document_not_found', 'No such item.', ['status' => 404]);
        }
        $descriptor = $catalogue[(int) $item_id];
        $pins = array_values(array_unique(array_map('intval', (array) $version_ids)));
        if ($pins) {
            $known = array_map('intval', wp_list_pluck($descriptor['versions'], 'id'));
            foreach ($pins as $pin) {
                if (!in_array($pin, $known, true)) {
                    return new WP_Error('pinned_version_unavailable', 'Bad pin.', ['status' => 404]);
                }
            }
        }
        return $descriptor;
    }
}

/** Minimal wpdb fake: SHOW TABLES/COLUMNS reads + one targeted ALTER. No other DDL. */
final class Fake_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $tables = [];
    public array $course_columns = [];
    public array $attachment_columns = [];
    public array $ddl_log = [];
    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        foreach ($args as $arg) {
            $replacement = is_int($arg) || is_float($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
            $query = preg_replace('/%[dsf]/', $replacement, $query, 1);
        }
        return $query;
    }
    public function get_var($query) {
        if (str_contains((string) $query, 'SHOW TABLES LIKE')) {
            if (preg_match("/'([^']+)'/", (string) $query, $m)) {
                $table = $m[1];
                return in_array($table, $this->tables, true) ? $table : null;
            }
            return null;
        }
        return null;
    }
    public function get_col($query, $index = 0) {
        unset($index);
        if (preg_match('/SHOW COLUMNS FROM `([^`]+)`/', (string) $query, $m)) {
            if ('wp_iarf_lms_courses' === $m[1]) return $this->course_columns;
            if ('wp_iarf_lms_attachments' === $m[1]) return $this->attachment_columns;
        }
        return [];
    }
    public function get_results($query, $output = ARRAY_A) {
        unset($output);
        if (preg_match("/SHOW COLUMNS FROM `([^`]+)` LIKE 'document_options'/", (string) $query, $m)) {
            if ('wp_iarf_lms_attachments' === $m[1] && in_array('document_options', $this->attachment_columns, true)) {
                return [['Field' => 'document_options', 'Type' => 'longtext', 'Null' => 'YES', 'Default' => null]];
            }
            return [];
        }
        return [];
    }
    public function query($query) {
        $this->ddl_log[] = (string) $query;
        if (preg_match('/ALTER TABLE `([^`]+)` ADD COLUMN `document_options` longtext NULL/i', (string) $query, $m)) {
            if ('wp_iarf_lms_attachments' === $m[1] && !in_array('document_options', $this->attachment_columns, true)) {
                $this->attachment_columns[] = 'document_options';
            }
            return 1;
        }
        return 0;
    }
}

function fresh_db(bool $with_column): Fake_WPDB {
    $db = new Fake_WPDB();
    $db->tables = ['wp_iarf_lms_courses', 'wp_iarf_lms_subtitle_drafts', 'wp_iarf_lms_attachments'];
    $db->course_columns = ['id', 'image_position_x', 'image_position_y', 'source_language'];
    $db->attachment_columns = ['id', 'course_id', 'syllabus_id', 'library_item_id'];
    if ($with_column) $db->attachment_columns[] = 'document_options';
    return $db;
}

function fresh_options(string $db_version): void {
    $GLOBALS['test_options'] = [
        'iarf_lms_db_version' => $db_version,
        'iarf_lms_subtitle_drafts_schema_version' => '1.13.8',
        'iarf_lms_localization_migration_pending' => '1',
        'iarf_lms_state_migration_pending' => '0',
        'iarf_lms_learning_migration_pending' => '0',
        'free_library_localization_migration_pending' => 'no',
    ];
}

$root = dirname(__DIR__);
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-document-resources-migration-command.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-document-resource-resolver.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

check_resources(class_exists('IARF_LMS_Document_Resources_Migration_Command'), 'narrow command class missing');
check_resources('1.14.0' === IARF_LMS_DB_Installer::db_version(), 'installer target must stay 1.14.0');

$command = new IARF_LMS_Document_Resources_Migration_Command();

// 1. Preflight on 1.13.9 without the column: not verified, and no DDL.
$GLOBALS['wpdb'] = fresh_db(false);
fresh_options('1.13.9');
$report = $command->audit();
check_resources(false === $report['column_ready'], 'column must read missing before apply');
check_resources(false === empty($report['blockers']), 'preflight must report blockers before apply');
check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'preflight must perform no DDL');
try {
    $command->verify([], []);
    check_resources(false, 'verify must fail before apply');
} catch (RuntimeException $e) {
    check_resources(true, 'verify failed as expected');
}
check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'verify must perform no DDL');

// 2. Apply without --yes refuses before any DDL.
$GLOBALS['wpdb'] = fresh_db(false);
fresh_options('1.13.9');
try {
    $command->apply([], []);
    check_resources(false, 'apply without --yes must refuse');
} catch (RuntimeException $e) {
    check_resources(str_contains($e->getMessage(), '--yes'), 'apply refusal must name --yes');
}
check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'refused apply must perform no DDL');
check_resources('1.13.9' === get_option('iarf_lms_db_version'), 'refused apply must not advance version');

// 3. Old baselines fail closed to the full controlled migration with no DDL.
$GLOBALS['wpdb'] = fresh_db(false);
fresh_options('1.12.0');
try {
    $command->apply([], ['yes' => true]);
    check_resources(false, 'old baseline apply must fail closed');
} catch (RuntimeException $e) {
    check_resources(str_contains($e->getMessage(), 'wp iarf-lms migration apply --yes'), 'old baseline must redirect to the full migration');
}
check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'old baseline must perform no DDL');
check_resources('1.12.0' === get_option('iarf_lms_db_version'), 'old baseline version must not move');

// 4. Missing prerequisites block before any DDL.
$GLOBALS['wpdb'] = fresh_db(false);
$GLOBALS['wpdb']->tables = ['wp_iarf_lms_courses', 'wp_iarf_lms_attachments'];
fresh_options('1.13.9');
try {
    $command->apply([], ['yes' => true]);
    check_resources(false, 'prerequisite failure must block apply');
} catch (RuntimeException $e) {
    check_resources(true, 'prerequisites blocked as expected');
}
check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'blocked apply must perform no DDL');

// 5. Happy path: single ALTER, exact shape, version advance, own pending cleared.
$GLOBALS['wpdb'] = fresh_db(false);
fresh_options('1.13.9');
$command->apply([], ['yes' => true]);
$ddl = array_values(array_filter($GLOBALS['wpdb']->ddl_log, static fn($q) => str_contains(strtoupper($q), 'ALTER TABLE')));
check_resources(1 === count($ddl) && str_contains($ddl[0], 'document_options'), 'apply must run exactly one targeted ALTER');
check_resources('1.14.0' === get_option('iarf_lms_db_version'), 'apply must advance to 1.14.0 after exact verify');
check_resources('0' === (string) get_option('iarf_lms_localization_migration_pending'), 'apply must clear own pending when unrelated gates are clear');
$final = $command->audit();
check_resources(true === $final['column_ready'] && empty($final['blockers']), 'audit must verify after apply');
$command->verify([], []);
check_resources('0' === (string) get_option('iarf_lms_localization_migration_pending'), 'verify must observe a clear gate after apply, never set one');

// 6. Repeat apply is a safe no-op: no second ALTER, still verified.
$ddl_before = count($GLOBALS['wpdb']->ddl_log);
$command->apply([], ['yes' => true]);
check_resources($ddl_before === count($GLOBALS['wpdb']->ddl_log), 'repeat apply must not repeat DDL');
check_resources('1.14.0' === get_option('iarf_lms_db_version'), 'repeat apply must keep 1.14.0');
check_resources('0' === (string) get_option('iarf_lms_localization_migration_pending'), 'repeat apply must leave the gate clear');
$command->verify([], []);

// 7. Publication guard: hosted alternatives require exact pins; catalogue-only stays deliberate.
$hosted = ['id' => 11, 'library_item_id' => 100, 'file_version_id' => 50, 'document_options' => [
    ['library_item_id' => 200, 'version_ids' => [60], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => ''],
]];
$validated = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication($hosted, [], []);
check_resources(!is_wp_error($validated), 'pinned hosted alternative must validate');
$unpinned_hosted = ['id' => 11, 'library_item_id' => 100, 'file_version_id' => 50, 'document_options' => [
    ['library_item_id' => 200, 'version_ids' => [], 'preferred_languages' => ['de'], 'label' => '', 'suitability' => 'complete', 'scope_note' => ''],
]];
$blocked = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication($unpinned_hosted, [], []);
check_resources(is_wp_error($blocked) && 'invalid_document_alternative' === $blocked->get_error_code(), 'empty-pinned hosted alternative must block publication');
$data = $blocked->get_error_data();
check_resources('version_pins_required' === ($data['unavailable_reason'] ?? ''), 'empty-pin block must name version_pins_required');
$catalogue = ['id' => 11, 'library_item_id' => 100, 'file_version_id' => 50, 'document_options' => [
    ['library_item_id' => 300, 'version_ids' => [], 'preferred_languages' => ['fr'], 'label' => '', 'suitability' => 'supplementary', 'scope_note' => ''],
]];
$validated = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication($catalogue, [], []);
check_resources(!is_wp_error($validated), 'catalogue-only choice must stay deliberate with empty pins');
unset($GLOBALS['wpdb']);

// 8. Release guidance contracts carried in code (no behavior change here).
$routes_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php');
check_resources(str_contains($routes_source, "'resource_item_id'"), 'download route must declare resource_item_id');
$mcp_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php');
check_resources(str_contains($mcp_source, 'document_options') && str_contains($mcp_source, 'expected_revision') && str_contains($mcp_source, 'dry_run') && str_contains($mcp_source, 'course_materials'), 'MCP syllabus guidance must name document_options, expected_revision, dry_run, and course_materials');
$narrow_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-document-resources-migration-command.php');
foreach (['seed_content_languages', 'check-gdrive', 'complete_controlled_upgrade'] as $forbidden) {
    check_resources(!str_contains($narrow_source, $forbidden), 'narrow command must not contain ' . $forbidden);
}
check_resources(str_contains($narrow_source, "WP_CLI::add_command( 'iarf-lms document-resources'"), 'narrow command must register iarf-lms document-resources');
check_resources(str_contains($narrow_source, "const TARGET_VERSION = '1.14.0'"), 'narrow target must be a pinned constant');
check_resources(str_contains($narrow_source, 'does not match this narrow migration target'), 'narrow command must refuse unexpected installer scopes');
check_resources(str_contains($narrow_source, 'free_library_localization_migration_pending'), 'narrow command must check Library readiness');
check_resources(str_contains($narrow_source, "update_option( 'iarf_lms_db_version', self::TARGET_VERSION )"), 'marker advance must use the pinned target only');

// 9. A set gate is never a success: column ready plus marker current but
// pending set must fail verify, then converge via apply with no DDL.
$GLOBALS['wpdb'] = fresh_db(true);
fresh_options('1.14.0');
$report = $command->audit();
check_resources(false === $report['verified'], 'audit must not verify while the gate is set');
check_resources(true === (bool) array_filter($report['blockers'], static fn($b) => str_contains((string) $b, 'still pending')), 'audit must name the set gate');
try {
    $command->verify([], []);
    check_resources(false, 'verify must fail while the gate is set');
} catch (RuntimeException $e) {
    check_resources(str_contains($e->getMessage(), 'still pending'), 'verify failure must name the set gate');
}
$ddl_before = count($GLOBALS['wpdb']->ddl_log);
$command->apply([], ['yes' => true]);
$ddl = array_values(array_filter($GLOBALS['wpdb']->ddl_log, static fn($q) => str_contains(strtoupper($q), 'ALTER TABLE')));
check_resources(0 === count($ddl), 'converging apply must perform no DDL when the column is already exact');
check_resources($ddl_before === count($GLOBALS['wpdb']->ddl_log), 'converging apply must perform no DDL at all');
check_resources('1.14.0' === get_option('iarf_lms_db_version'), 'converging apply must keep 1.14.0');
check_resources('0' === (string) get_option('iarf_lms_localization_migration_pending'), 'converging apply must clear the gate');
$command->verify([], []);

// 10. Library readiness fails closed before any DDL: pending 'yes', '1',
// and an absent option must all block apply without touching the schema.
foreach (['yes', '1'] as $library_flag) {
    $GLOBALS['wpdb'] = fresh_db(false);
    fresh_options('1.13.9');
    $GLOBALS['test_options']['free_library_localization_migration_pending'] = $library_flag;
    $report = $command->audit();
    check_resources(true === (bool) array_filter($report['library_blockers'], static fn($b) => str_contains((string) $b, 'Library')), 'audit must name the pending Library migration');
    try {
        $command->apply([], ['yes' => true]);
        check_resources(false, 'Library-pending apply must refuse for flag ' . $library_flag);
    } catch (RuntimeException $e) {
        check_resources(str_contains($e->getMessage(), 'Library'), 'Library refusal must name the Library migration');
    }
    check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'Library-blocked apply must perform no DDL');
    check_resources('1.13.9' === get_option('iarf_lms_db_version'), 'Library-blocked apply must not advance version');
    check_resources('1' === (string) get_option('iarf_lms_localization_migration_pending'), 'Library-blocked apply must leave the gate set');
}
$GLOBALS['wpdb'] = fresh_db(false);
fresh_options('1.13.9');
unset($GLOBALS['test_options']['free_library_localization_migration_pending']);
try {
    $command->apply([], ['yes' => true]);
    check_resources(false, 'absent Library option must fail closed');
} catch (RuntimeException $e) {
    check_resources(str_contains($e->getMessage(), 'Library'), 'absent Library option must block on Library readiness');
}
check_resources(0 === count($GLOBALS['wpdb']->ddl_log), 'absent Library option must perform no DDL');
unset($GLOBALS['wpdb']);

// 11. The narrow target is pinned: audit and installer probes agree on
// 1.14.0, so a future installer scope can only be refused, never claimed.
check_resources('1.14.0' === IARF_LMS_Document_Resources_Migration_Command::TARGET_VERSION, 'narrow target must stay pinned to 1.14.0');
check_resources('1.14.0' === $command->installer_version(), 'installer scope must currently match the pinned narrow target');
$GLOBALS['wpdb'] = fresh_db(true);
fresh_options('1.14.0');
$GLOBALS['test_options']['iarf_lms_localization_migration_pending'] = '0';
$report = $command->audit();
check_resources('1.14.0' === $report['target_version'] && '1.14.0' === $report['installer_version'], 'audit must report the pinned target and matching installer scope');
check_resources(true === $report['verified'], 'audit must verify a converged scope with a clear gate');
unset($GLOBALS['wpdb']);

echo "Document-resources migration tests passed.\n";
