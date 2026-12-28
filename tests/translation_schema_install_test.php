<?php
/** A fresh version 2 install of the translation schema, against a schema-aware double. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function add_action($hook, $callback, $priority = 10): void {}
$GLOBALS['upgrade_options'] = [];
$GLOBALS['upgrade_order'] = [];
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['upgrade_options']) ? $GLOBALS['upgrade_options'][$name] : $default; }
function add_option($name, $value, $deprecated = '', $autoload = null): bool {
    if (array_key_exists($name, $GLOBALS['upgrade_options'])) return false;
    $GLOBALS['upgrade_options'][$name] = $value;
    return true;
}
function update_option($name, $value, $autoload = null): bool {
    $GLOBALS['upgrade_options'][$name] = $value;
    $GLOBALS['upgrade_order'][] = 'option:' . $name;
    return true;
}
function wp_json_encode($value, $flags = 0) { return json_encode($value, (int) $flags); }

final class Upgrade_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $structures = [];
    public array $activity_rows = [];
    public array $event_rows = [];
    public array $versions = [];
    public array $events = [];
    public array $rows_queries = [];
    public array $activity_content = [];
    public int $insert_id = 0;
    public bool $fail_transaction = false;
    public bool $lose_cas = false;
    public bool $in_transaction = false;
    public bool $suppressed = false;
    public array $last = ['sql' => '', 'args' => []];
    private ?array $before = null;
    private int $before_insert = 0;

    public function prepare(string $query, ...$args): string {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $index = 0;
        $sql = preg_replace_callback('/%([isd])/i', function ($matches) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            if ('i' === strtolower($matches[1])) return '`' . str_replace('`', '``', (string) $value) . '`';
            if ('d' === strtolower($matches[1])) return (string) (int) $value;
            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value) . "'";
        }, $query);
        $this->last = ['sql' => $sql, 'args' => $args];
        return $sql;
    }

    public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }

    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, '@@session.autocommit')) return '1';
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return '1';
        $args = $this->last['args'] ?? [];
        if (str_contains($sql, 'SHOW TABLES LIKE')) {
            $table = (string) ($args[0] ?? '');
            return isset($this->structures[$table]) ? $table : null;
        }
        if (str_contains($sql, 'SHOW COLUMNS') && str_contains($sql, 'LIKE')) {
            $table = (string) ($args[0] ?? '');
            $name = (string) ($args[1] ?? '');
            if (!isset($this->structures[$table])) return null;
            foreach ($this->structures[$table]['columns'] as $column) if ($column['Field'] === $name) return $name;
            return null;
        }
        if (str_contains($sql, 'SELECT ENGINE')) {
            $table = (string) ($args[0] ?? '');
            return $this->structures[$table]['engine'] ?? null;
        }
        if (str_contains($sql, 'COUNT(*)') && str_contains($sql, 'live_version_id IS NULL')) {
            $table = (string) ($args[0] ?? '');
            $rows = 'wp_iarf_activity_translations' === $table ? $this->activity_rows : $this->event_rows;
            $count = 0;
            foreach ($rows as $row) if (null !== ($row['live_mode'] ?? null) && null === ($row['live_version_id'] ?? null)) ++$count;
            return (string) $count;
        }
        return null;
    }

    public function get_row(string $sql, $output = null) {
        $this->last_error = '';
        $args = $this->last['args'] ?? [];
        if (str_contains($sql, 'SHOW ERRORS')) return ['Code' => 1305];
        if (str_contains($sql, 'FROM `wp_iarf_translation_versions`') || str_contains($sql, 'FROM `wp_iarf_translation_versions`')) {
            [, $kind, $key, $language] = $args;
            $matches = array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language && (null !== $row['written_by'] || null !== $row['accepted_by'])));
            usort($matches, static fn($a, $b) => $b['id'] <=> $a['id']);
            return $matches[0] ?? null;
        }
        if (str_contains($sql, 'FROM `wp_bp_activity`')) {
            $id = (int) ($args[1] ?? 0);
            return array_key_exists($id, $this->activity_content) ? ['content' => $this->activity_content[$id]] : null;
        }
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`')) {
            if (str_contains($sql, 'recurrence_id=')) {
                $recurrence = (string) ($args[1] ?? '');
                $rows = array_values(array_filter($this->events, static fn($row) => $row['recurrence_id'] === $recurrence && 'approved' === $row['status']));
                usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
                return $rows[0] ?? null;
            }
            $id = (int) ($args[1] ?? 0);
            return $this->events[$id] ?? null;
        }
        return null;
    }

    public function get_results(string $sql, $output = null): array|false {
        $this->last_error = '';
        $args = $this->last['args'] ?? [];
        if (str_contains($sql, 'SHOW COLUMNS')) {
            $table = (string) ($args[0] ?? '');
            return $this->structures[$table]['columns'] ?? [];
        }
        if (str_contains($sql, 'SHOW INDEX')) {
            $table = (string) ($args[0] ?? '');
            $rows = [];
            foreach ($this->structures[$table]['indexes'] ?? [] as $name => $index) {
                foreach ($index['columns'] as $position => $column) {
                    $rows[] = ['Key_name' => $name, 'Non_unique' => $index['unique'] ? 0 : 1, 'Sub_part' => null, 'Seq_in_index' => (string) ($position + 1), 'Column_name' => $column];
                }
            }
            return $rows;
        }
        $table = (string) ($args[0] ?? '');
        if ($table === 'wp_iarf_activity_translations') {
            $this->rows_queries[] = $sql;
            $rows = array_values($this->activity_rows);
            foreach ($rows as &$row) $row['item_key'] = (string) $row['activity_id'];
            unset($row);
            if (str_contains($sql, 'activity_id >')) {
                $key1 = (int) ($args[1] ?? 0);
                $key2 = (int) ($args[2] ?? 0);
                $language = (string) ($args[3] ?? '');
                $rows = array_values(array_filter($rows, static fn($row) => (int) $row['activity_id'] > $key1 || ((int) $row['activity_id'] === $key2 && strcmp((string) $row['target_language'], $language) > 0)));
            }
            usort($rows, static fn($a, $b) => [(int) $a['activity_id'], $a['target_language']] <=> [(int) $b['activity_id'], $b['target_language']]);
            return $this->page($rows, $sql);
        }
        if ($table === 'wp_iarf_content_translations') {
            $this->rows_queries[] = $sql;
            $rows = array_values($this->event_rows);
            foreach ($rows as &$row) $row['item_key'] = (string) $row['source_key'];
            unset($row);
            if (str_contains($sql, 'source_key >')) {
                $key1 = (string) ($args[2] ?? '');
                $key2 = (string) ($args[3] ?? '');
                $language = (string) ($args[4] ?? '');
                $rows = array_values(array_filter($rows, static fn($row) => (string) $row['source_key'] > $key1 || ((string) $row['source_key'] === $key2 && strcmp((string) $row['target_language'], $language) > 0)));
            }
            usort($rows, static fn($a, $b) => [$a['source_key'], $a['target_language']] <=> [$b['source_key'], $b['target_language']]);
            return $this->page($rows, $sql);
        }
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`')) {
            if (str_contains($sql, 'recurrence_id =')) {
                $recurrence = (string) ($args[1] ?? '');
                $rows = array_values(array_filter($this->events, static fn($row) => (string) ($row['recurrence_id'] ?? '') === $recurrence));
                usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
                return $rows;
            }
            $ids = array_values(array_filter($args, 'is_int'));
            $rows = [];
            foreach ($ids as $id) if (isset($this->events[$id])) $rows[] = $this->events[$id];
            return $rows;
        }
        return [];
    }

    private function page(array $rows, string $sql): array {
        $limit = preg_match('/LIMIT (\d+)/', $sql, $matches) ? (int) $matches[1] : count($rows);
        $offset = preg_match('/OFFSET (\d+)/', $sql, $matches) ? (int) $matches[1] : 0;
        return array_slice($rows, $offset, $limit);
    }

    public function query(string $sql) {
        $this->last_error = '';
        $statement = strtoupper(trim($sql));
        if ($this->fail_transaction && in_array($statement, ['START TRANSACTION', 'COMMIT', 'ROLLBACK'], true)) { $this->last_error = 'injected transaction failure'; return false; }
        if (str_starts_with($statement, 'SAVEPOINT')) return 0;
        if (str_starts_with($statement, 'RELEASE SAVEPOINT')) { if (!$this->in_transaction) { $this->last_error = 'SAVEPOINT does not exist'; return false; } return 0; }
        if ('START TRANSACTION' === $statement) {
            $this->in_transaction = true;
            $this->before = [$this->activity_rows, $this->event_rows, $this->versions];
            $this->before_insert = $this->insert_id;
            $GLOBALS['upgrade_order'][] = 'ddl:START TRANSACTION';
            return 0;
        }
        if (str_starts_with($statement, 'COMMIT')) { $this->in_transaction = false; $this->before = null; return 0; }
        if (str_starts_with($statement, 'ROLLBACK')) { $this->restore(); return 0; }
        if (str_starts_with($statement, 'CREATE TABLE')) {
            $table = (string) ($this->last['args'][0] ?? '');
            if (!isset($this->structures[$table])) $this->structures[$table] = $this->definition($table);
            $GLOBALS['upgrade_order'][] = 'ddl:CREATE ' . $table;
            return true;
        }
        if (str_starts_with($statement, 'ALTER TABLE')) {
            $table = (string) ($this->last['args'][0] ?? '');
            $this->apply_alter($table, $sql);
            $GLOBALS['upgrade_order'][] = 'ddl:ALTER ' . $table . ' ' . $sql;
            return true;
        }
        if (str_starts_with($statement, 'INSERT INTO')) {
            $this->insert_version($sql);
            return 1;
        }
        if (str_starts_with($statement, 'UPDATE')) {
            return $this->update_row();
        }
        return 0;
    }

    private function restore(): void {
        if (null !== $this->before) {
            [$this->activity_rows, $this->event_rows, $this->versions] = $this->before;
            $this->insert_id = $this->before_insert;
        }
        $this->in_transaction = false;
        $this->before = null;
        $GLOBALS['upgrade_order'][] = 'ddl:ROLLBACK';
    }

    private function update_row(): int {
        $args = $this->last['args'];
        $table = (string) array_shift($args);
        $state = (string) array_shift($args);
        $guard = (string) array_pop($args);
        $language = (string) array_pop($args);
        $key = (string) array_pop($args);
        $rows = &$this->activity_rows;
        $index = null;
        if ($table === 'wp_iarf_content_translations') $rows = &$this->event_rows;
        foreach ($rows as $name => $row) {
            $match = 'wp_iarf_activity_translations' === $table ? ((string) $row['activity_id'] === $key) : ((string) $row['source_key'] === $key);
            if ($match && (string) $row['target_language'] === $language) { $index = $name; break; }
        }
        if ($this->lose_cas || null === $index || (string) $rows[$index]['state_json'] !== $guard) return 0;
        $decoded = json_decode($state, true, 64, JSON_THROW_ON_ERROR);
        $kind = 'wp_iarf_activity_translations' === $table ? 'activity' : 'cal_event';
        $columns = IARF_Translation_Record::columns($kind, ['state' => $decoded]);
        $rows[$index]['state_json'] = $state;
        foreach ($columns as $name => $value) $rows[$index][$name] = $value;
        $GLOBALS['upgrade_order'][] = 'ddl:UPDATE ' . $table;
        return 1;
    }

    private function insert_version(string $sql): void {
        $start = strpos($sql, 'VALUES (');
        $values = $this->split_values(substr($sql, $start + 8, -1));
        $columns = ['source_kind', 'source_key', 'target_language', 'title', 'html', 'unit_hashes', 'source_hash', 'mode', 'written_by', 'accepted_by', 'accepted_at', 'accepted_via', 'published_by', 'published_at', 'replaced_at', 'machine_check', 'worker'];
        $row = array_combine($columns, $values);
        $this->insert_id = max(array_column($this->versions, 'id') ?: [0]) + 1;
        $row['id'] = $this->insert_id;
        $this->versions[] = $row;
        $GLOBALS['upgrade_order'][] = 'ddl:INSERT versions';
    }

    /** Split the VALUES list on top-level commas, honouring quoted strings. */
    private function split_values(string $list): array {
        $values = [];
        $current = '';
        $quoted = false;
        for ($i = 0, $length = strlen($list); $i < $length; $i++) {
            $char = $list[$i];
            if ($quoted) {
                if ('\\' === $char && $i + 1 < $length) { $current .= $char . $list[++$i]; continue; }
                if ("'" === $char) $quoted = false;
                $current .= $char;
                continue;
            }
            if ("'" === $char) { $quoted = true; $current .= $char; continue; }
            if (',' === $char) { $values[] = $this->value(trim($current)); $current = ''; continue; }
            $current .= $char;
        }
        $values[] = $this->value(trim($current));
        return $values;
    }

    private function value(string $token) {
        if ('NULL' === $token) return null;
        if (preg_match('/^-?\d+$/', $token)) return (int) $token;
        if (str_starts_with($token, "'") && str_ends_with($token, "'")) return stripcslashes(substr($token, 1, -1));
        return $token;
    }

    private function apply_alter(string $table, string $sql): void {
        if (preg_match('/ADD COLUMN (\w+)/', $sql, $matches)) {
            $name = $matches[1];
            foreach ($this->definition($table)['columns'] as $column) {
                if ($column['Field'] === $name) { $this->structures[$table]['columns'][] = $column; return; }
            }
        }
        if (preg_match('/ADD KEY (\w+) \(([^)]*)\)/', $sql, $matches)) {
            $this->structures[$table]['indexes'][$matches[1]] = ['unique' => false, 'columns' => array_map('trim', explode(',', $matches[2]))];
        }
    }

    /** The version 2 structure of a known table. */
    public function definition(string $table): array {
        $definitions = [
            'wp_iarf_activity_translations' => [
                ['activity_id', 'bigint unsigned', 'NO'], ['target_language', 'varchar(35)', 'NO'], ['working_revision', 'bigint unsigned', 'NO'], ['active_revision', 'bigint unsigned', 'NO'], ['state_json', 'longtext', 'NO'], ['updated_at', 'datetime', 'NO'],
                ['working_status', 'varchar(16)', 'YES'], ['working_written_as', 'varchar(6)', 'YES'], ['working_source_digest', 'char(64)', 'YES'], ['has_draft', 'tinyint(1)', 'NO'], ['live_mode', 'varchar(6)', 'YES'], ['live_source_digest', 'char(64)', 'YES'], ['live_version_id', 'bigint unsigned', 'YES'],
            ],
            'wp_iarf_translation_runs' => [
                ['id', 'char(36)', 'NO'], ['actor_id', 'bigint unsigned', 'NO'], ['resource_key', 'varchar(191)', 'NO'], ['start_key', 'char(64)', 'NO'], ['request_hash', 'char(64)', 'NO'], ['revision', 'bigint unsigned', 'NO'], ['state_json', 'longtext', 'NO'], ['created_at', 'datetime', 'NO'], ['updated_at', 'datetime', 'NO'],
            ],
            'wp_iarf_translation_batches' => [
                ['id', 'char(36)', 'NO'], ['run_id', 'char(36)', 'NO'], ['ordinal', 'int unsigned', 'NO'], ['state_json', 'longtext', 'NO'], ['updated_at', 'datetime', 'NO'],
            ],
            'wp_iarf_translation_versions' => [
                ['id', 'bigint unsigned', 'NO'], ['source_kind', 'varchar(32)', 'NO'], ['source_key', 'varchar(64)', 'NO'], ['target_language', 'varchar(35)', 'NO'], ['title', 'text', 'YES'], ['html', 'longtext', 'NO'], ['unit_hashes', 'text', 'YES'], ['source_hash', 'char(64)', 'NO'], ['mode', 'varchar(10)', 'NO'], ['written_by', 'bigint unsigned', 'YES'], ['accepted_by', 'bigint unsigned', 'YES'], ['accepted_at', 'datetime', 'YES'], ['accepted_via', 'varchar(6)', 'YES'], ['published_by', 'bigint unsigned', 'YES'], ['published_at', 'datetime', 'NO'], ['replaced_at', 'datetime', 'YES'], ['machine_check', 'longtext', 'YES'], ['worker', 'varchar(80)', 'YES'],
            ],
            'wp_iarf_translation_suggestions' => [
                ['id', 'bigint unsigned', 'NO'], ['source_kind', 'varchar(32)', 'NO'], ['source_key', 'varchar(64)', 'NO'], ['target_language', 'varchar(35)', 'NO'], ['passage_key', 'varchar(191)', 'NO'], ['fingerprint', 'char(64)', 'NO'], ['text', 'longtext', 'NO'], ['text_hash', 'char(64)', 'NO'], ['note', 'text', 'NO'], ['state', 'varchar(10)', 'NO'], ['base_text', 'longtext', 'YES'], ['suggested_by', 'bigint unsigned', 'NO'], ['by_via', 'varchar(6)', 'NO'], ['created_at', 'datetime', 'NO'], ['decided_by', 'bigint unsigned', 'YES'], ['decided_via', 'varchar(6)', 'YES'], ['decided_at', 'datetime', 'YES'], ['decided_note', 'text', 'YES'],
            ],
            'wp_iarf_content_translations' => [
                ['source_kind', 'varchar(32)', 'NO'], ['source_key', 'varchar(64)', 'NO'], ['target_language', 'varchar(35)', 'NO'], ['working_revision', 'bigint unsigned', 'NO'], ['published_revision', 'bigint unsigned', 'NO'], ['state_json', 'longtext', 'NO'], ['updated_at', 'datetime', 'NO'],
                ['working_status', 'varchar(16)', 'YES'], ['working_written_as', 'varchar(6)', 'YES'], ['working_source_digest', 'char(64)', 'YES'], ['has_draft', 'tinyint(1)', 'NO'], ['live_mode', 'varchar(6)', 'YES'], ['live_source_digest', 'char(64)', 'YES'], ['live_version_id', 'bigint unsigned', 'YES'],
            ],
        ];
        $columns = [];
        foreach ($definitions[$table] as [$field, $type, $null]) $columns[] = ['Field' => $field, 'Type' => $type, 'Null' => $null];
        $indexes = [];
        if ('wp_iarf_activity_translations' === $table) {
            $indexes['PRIMARY'] = ['unique' => true, 'columns' => ['activity_id', 'target_language']];
            $indexes['queue'] = ['unique' => false, 'columns' => ['target_language', 'live_mode', 'has_draft']];
        } elseif ('wp_iarf_content_translations' === $table) {
            $indexes['PRIMARY'] = ['unique' => true, 'columns' => ['source_kind', 'source_key', 'target_language']];
            $indexes['queue'] = ['unique' => false, 'columns' => ['target_language', 'live_mode', 'has_draft']];
        } elseif ('wp_iarf_translation_suggestions' === $table) {
            $indexes['PRIMARY'] = ['unique' => true, 'columns' => ['id']];
            unset($indexes['item']);
            $indexes['queue'] = ['unique' => false, 'columns' => ['target_language', 'state', 'source_kind', 'source_key']];
            $indexes['person_hour'] = ['unique' => false, 'columns' => ['suggested_by', 'created_at']];
            $indexes['person_passage'] = ['unique' => false, 'columns' => ['suggested_by', 'source_kind', 'source_key', 'target_language', 'passage_key', 'state', 'text_hash']];
        } elseif ('wp_iarf_translation_runs' === $table) {
            $indexes['PRIMARY'] = ['unique' => true, 'columns' => ['id']];
            $indexes['actor_resource_start'] = ['unique' => true, 'columns' => ['actor_id', 'resource_key', 'start_key']];
        } elseif ('wp_iarf_translation_batches' === $table) {
            $indexes['PRIMARY'] = ['unique' => true, 'columns' => ['id']];
            $indexes['run_ordinal'] = ['unique' => true, 'columns' => ['run_id', 'ordinal']];
        } else {
            $indexes['PRIMARY'] = ['unique' => true, 'columns' => ['id']];
            $indexes['item'] = ['unique' => false, 'columns' => ['source_kind', 'source_key', 'target_language', 'id']];
        }
        return ['engine' => 'InnoDB', 'columns' => $columns, 'indexes' => $indexes];
    }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-schema.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-content-translation-schema.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-event-translation-service.php';

function upgrade_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['upgrade_assertions'] = ($GLOBALS['upgrade_assertions'] ?? 0) + 1;
}
function upgrade_reset(): Upgrade_Test_DB {
    $GLOBALS['upgrade_options'] = [];
    $GLOBALS['upgrade_order'] = [];
    $db = new Upgrade_Test_DB();
    $GLOBALS['wpdb'] = $db;
    return $db;
}
/* A fresh install creates version 2 directly. */
$db = upgrade_reset();
$installed = IARF_Activity_Translation_Schema::install($db);
upgrade_assert(true === $installed, 'a fresh activity install must succeed: ' . (is_wp_error($installed) ? $installed->get_error_code() : ''));
upgrade_assert(isset($db->structures['wp_iarf_activity_translations'], $db->structures['wp_iarf_translation_versions'], $db->structures['wp_iarf_translation_suggestions']), 'install creates the translation, version and suggestion tables');
upgrade_assert(13 === count($db->structures['wp_iarf_activity_translations']['columns']), 'install creates every version 2 column');
upgrade_assert(2 === $GLOBALS['upgrade_options']['iarf_activity_translations_schema_version'], 'install records version 2');
upgrade_assert(true === IARF_Activity_Translation_Schema::status($db)['ready'], 'a version 2 store is ready');

echo 'Translation schema install test passed ('  . ($GLOBALS['upgrade_assertions'] ?? 0) . " assertions).\n";
