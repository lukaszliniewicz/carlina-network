<?php
/** E2 content translation storage: explicit install, verification and refusal. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(private string $code, private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }

$GLOBALS['content_schema_options'] = [];
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['content_schema_options']) ? $GLOBALS['content_schema_options'][$name] : $default; }
function add_option($name, $value, $deprecated = '', $autoload = null): bool {
    if (array_key_exists($name, $GLOBALS['content_schema_options'])) return false;
    $GLOBALS['content_schema_options'][$name] = $value;
    return true;
}
function update_option($name, $value, $autoload = null): bool {
    $GLOBALS['content_schema_options'][$name] = $value;
    return true;
}

final class Content_Translation_Schema_DB {
    public string $last_error = '';
    public string $prefix = 'wp_';
    public string $engine = 'InnoDB';
    public array $columns = [];
    public array $options = [];
    public bool $table_exists = false;
    public bool $in_transaction = false;
    public bool $suppressed = false;
    public array $queries = [];
    public array $last_args = [];

    public function __construct() { $this->columns = self::expected_columns(); }

    public static function expected_columns(): array {
        return [
            ['Field' => 'source_kind', 'Type' => 'varchar(32)', 'Null' => 'NO'],
            ['Field' => 'source_key', 'Type' => 'varchar(64)', 'Null' => 'NO'],
            ['Field' => 'target_language', 'Type' => 'varchar(35)', 'Null' => 'NO'],
            ['Field' => 'working_revision', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO'],
            ['Field' => 'published_revision', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO'],
            ['Field' => 'state_json', 'Type' => 'longtext', 'Null' => 'NO'],
            ['Field' => 'updated_at', 'Type' => 'datetime', 'Null' => 'NO'],
            ['Field' => 'working_status', 'Type' => 'varchar(16)', 'Null' => 'YES'],
            ['Field' => 'working_written_as', 'Type' => 'varchar(6)', 'Null' => 'YES'],
            ['Field' => 'working_source_digest', 'Type' => 'char(64)', 'Null' => 'YES'],
            ['Field' => 'has_draft', 'Type' => 'tinyint(1)', 'Null' => 'NO'],
            ['Field' => 'live_mode', 'Type' => 'varchar(6)', 'Null' => 'YES'],
            ['Field' => 'live_source_digest', 'Type' => 'char(64)', 'Null' => 'YES'],
            ['Field' => 'live_version_id', 'Type' => 'bigint unsigned', 'Null' => 'YES'],
        ];
    }

    public function prepare(string $query, ...$args): string {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $this->last_args = $args;
        $index = 0;
        return preg_replace_callback('/%([isd])/i', function ($matches) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            if ('i' === strtolower($matches[1])) return '`' . str_replace('`', '``', (string) $value) . '`';
            if ('d' === strtolower($matches[1])) return (string) (int) $value;
            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value) . "'";
        }, $query);
    }

    public function query(string $sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        $statement = strtoupper(trim($sql));
        if (str_starts_with($statement, 'SAVEPOINT ')) return 0;
        if (str_starts_with($statement, 'RELEASE SAVEPOINT ')) {
            if (!$this->in_transaction) { $this->last_error = 'SAVEPOINT does not exist'; return false; }
            return 0;
        }
        if ('START TRANSACTION' === $statement) { $this->in_transaction = true; return 0; }
        if (str_starts_with($statement, 'CREATE TABLE')) { $this->table_exists = true; return true; }
        if (str_starts_with($statement, 'ALTER TABLE')) return true;
        return 0;
    }

    public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }

    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, '@@session.autocommit')) return '1';
        if (str_contains($sql, 'SELECT ENGINE')) return $this->table_exists ? $this->engine : null;
        if (str_contains($sql, 'SHOW COLUMNS FROM') && str_contains($sql, 'LIKE')) {
            $name = (string) end($this->last_args);
            if (!$this->table_exists) return null;
            foreach ($this->columns as $column) if ($column['Field'] === $name) return $name;
            return null;
        }
        if (str_contains($sql, 'SHOW TABLES LIKE')) return $this->table_exists ? (string) end($this->last_args) : null;
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return '1';
        return null;
    }

    public function get_results(string $sql, $output = null): array|false {
        $this->last_error = '';
        if (str_contains($sql, 'information_schema.TABLES')) return false;
        if (str_contains($sql, 'SHOW COLUMNS')) return $this->table_exists ? $this->columns : [];
        if (str_contains($sql, 'SHOW INDEX')) {
            if (!$this->table_exists) return [];
            $rows = [];
            foreach (['source_kind', 'source_key', 'target_language'] as $index => $column) {
                $rows[] = ['Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Sub_part' => null, 'Seq_in_index' => (string) ($index + 1), 'Column_name' => $column];
            }
            foreach (['target_language', 'live_mode', 'has_draft'] as $index => $column) {
                $rows[] = ['Key_name' => 'queue', 'Non_unique' => 1, 'Sub_part' => null, 'Seq_in_index' => (string) ($index + 1), 'Column_name' => $column];
            }
            return $rows;
        }
        return [];
    }

    public function get_row(string $sql, $output = null) {
        if (str_contains($sql, 'SHOW ERRORS')) return ['Code' => 1305];
        return null;
    }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-content-translation-schema.php';

function content_schema_assert($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['content_schema_assertions'] = ($GLOBALS['content_schema_assertions'] ?? 0) + 1;
}
function content_schema_reset(): Content_Translation_Schema_DB {
    $GLOBALS['content_schema_options'] = ['iarf_activity_translations_schema_version' => 2];
    return new Content_Translation_Schema_DB();
}

/* Status is inert before installation. */
$db = content_schema_reset();
$status = IARF_Content_Translation_Schema::status($db);
content_schema_assert(false === $status['ready'] && false === $status['enabled'], 'status must be inert before install');

/* Install creates the verified table and both options. */
$installed = IARF_Content_Translation_Schema::install($db);
content_schema_assert(true === $installed, 'install must succeed: ' . (is_wp_error($installed) ? $installed->get_error_code() : ''));
content_schema_assert($db->table_exists, 'install must create the table');
content_schema_assert(2 === $GLOBALS['content_schema_options']['iarf_content_translations_schema_version'], 'install must record version 2');
content_schema_assert(array_key_exists('iarf_event_translations_enabled', $GLOBALS['content_schema_options']), 'install must add the enable flag');
content_schema_assert(false === $GLOBALS['content_schema_options']['iarf_event_translations_enabled'], 'the enable flag must default to false');
$status = IARF_Content_Translation_Schema::status($db);
content_schema_assert(true === $status['ready'] && false === $status['enabled'], 'a ready store is not enabled');
$GLOBALS['content_schema_options']['iarf_activity_translations_schema_version'] = 1;
content_schema_assert(false === IARF_Content_Translation_Schema::status($db)['ready'], 'the event store needs the activity store at version 2');
$GLOBALS['content_schema_options']['iarf_activity_translations_schema_version'] = 2;
content_schema_assert(true === IARF_Content_Translation_Schema::status($db)['ready'], 'a current activity store readies the event store');

/* Reinstall preserves an explicit enable. */
$GLOBALS['content_schema_options']['iarf_event_translations_enabled'] = true;
content_schema_assert(true === IARF_Content_Translation_Schema::install($db), 'reinstall must succeed');
content_schema_assert(true === $GLOBALS['content_schema_options']['iarf_event_translations_enabled'], 'reinstall must not overwrite the enable flag');
content_schema_assert(true === IARF_Content_Translation_Schema::status($db)['enabled'], 'enabled follows the flag');

/* A wrong pre-existing table is refused, not migrated silently. */
$db = content_schema_reset();
$db->table_exists = true;
$db->columns = [['Field' => 'id', 'Type' => 'bigint(20)', 'Null' => 'NO']];
$refused = IARF_Content_Translation_Schema::install($db);
content_schema_assert(is_wp_error($refused) && 'translation_schema_unavailable' === $refused->get_error_code(), 'a wrong table must be refused');
content_schema_assert(503 === ($refused->get_error_data()['status'] ?? 0), 'a refused table is a 503');
content_schema_assert(!isset($GLOBALS['content_schema_options']['iarf_content_translations_schema_version']), 'a refused table must not record a version');

/* A non-InnoDB table is refused. */
$db = content_schema_reset();
$db->table_exists = true;
$db->engine = 'MyISAM';
content_schema_assert(is_wp_error(IARF_Content_Translation_Schema::install($db)), 'a non-InnoDB table must be refused');

/* A future version is refused rather than downgraded. */
$db = content_schema_reset();
$GLOBALS['content_schema_options']['iarf_content_translations_schema_version'] = 3;
content_schema_assert(is_wp_error(IARF_Content_Translation_Schema::install($db)), 'a future schema version must be refused');

/* Table identity is stable. */
content_schema_assert('wp_iarf_content_translations' === IARF_Content_Translation_Schema::tables($db)['translations'], 'the table identity must be stable');

echo 'Content translation schema test passed (', $GLOBALS['content_schema_assertions'] ?? 0, " assertions).\n";
