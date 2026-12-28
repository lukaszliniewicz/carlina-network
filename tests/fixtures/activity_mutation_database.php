<?php
/** Strict two-connection SQL fixture for the real activity mutation coordinator. */
declare(strict_types=1);

final class ActivityMutationDatabaseState {
    public array $rows = [];
    public array $meta = [];
    public array $locks = [];
    public array $events = [];
    public $before_read = null;

    public function bind(array &$rows, array &$meta): void {
        $this->rows =& $rows;
        $this->meta =& $meta;
    }
}

final class ActivityMutationDatabase {
    public string $last_error = '';
    public string $prefix = 'wp_';
    public bool $fail_next_read = false;

    public function __construct(public ActivityMutationDatabaseState $state, public int $connection) {}

    public function prepare(string $sql, ...$args): string {
        if (preg_match('/\b(?:START TRANSACTION|BEGIN|COMMIT|ROLLBACK)\b/i', $sql)) {
            throw new RuntimeException('Unexpected transaction control: ' . $sql);
        }
        $index = 0;
        $prepared = preg_replace_callback('/%[ids]/', static function (array $match) use ($args, &$index): string {
            if (!array_key_exists($index, $args)) throw new RuntimeException('Missing SQL argument');
            $value = $args[$index++];
            if ($match[0] === '%d') return (string) (int) $value;
            if ($match[0] === '%i') return '`' . str_replace('`', '``', (string) $value) . '`';
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $sql);
        if (!is_string($prepared) || $index !== count($args) || preg_match('/%[ids]/', $prepared)) {
            throw new RuntimeException('Unexpected SQL arguments: ' . $sql);
        }
        return $prepared;
    }

    private function read(string $sql): void {
        if ($this->fail_next_read) {
            $this->fail_next_read = false;
            $this->last_error = 'fixture read failure';
            throw new RuntimeException('Fixture read failure');
        }
        $hook = $this->state->before_read;
        if ($hook !== null) $hook($sql, $this->state, $this);
    }

    private function lock_name(string $sql, string $function): string {
        $suffix = $function === 'GET_LOCK' ? ',0' : '';
        $tail = $function === 'IS_USED_LOCK' ? ' AS owner,CONNECTION_ID\(\) AS connection' : '';
        if (!preg_match('/^SELECT ' . $function . "\('([^']+)'" . $suffix . '\)' . $tail . '$/', $sql, $match)) {
            throw new RuntimeException('Unexpected lock SQL: ' . $sql);
        }
        return $match[1];
    }

    public function get_var(string $sql) {
        if (str_starts_with($sql, 'SELECT GET_LOCK(')) {
            $name = $this->lock_name($sql, 'GET_LOCK');
            $this->state->events[] = ['GET', $this->connection, $name];
            if (isset($this->state->locks[$name]) && $this->state->locks[$name] !== $this->connection) return 0;
            $this->state->locks[$name] = $this->connection;
            return 1;
        }
        if (str_starts_with($sql, 'SELECT RELEASE_LOCK(')) {
            $name = $this->lock_name($sql, 'RELEASE_LOCK');
            $this->state->events[] = ['RELEASE', $this->connection, $name];
            if (($this->state->locks[$name] ?? null) !== $this->connection) return 0;
            unset($this->state->locks[$name]);
            return 1;
        }
        throw new RuntimeException('Unexpected scalar SQL: ' . $sql);
    }

    public function get_row(string $sql, $format = null) {
        if (str_starts_with($sql, 'SELECT IS_USED_LOCK(')) {
            $name = $this->lock_name($sql, 'IS_USED_LOCK');
            $this->state->events[] = ['OWNER', $this->connection, $name];
            return ['owner' => $this->state->locks[$name] ?? null, 'connection' => $this->connection];
        }
        if (preg_match('/^SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM `wp_bp_activity` WHERE id=(\d+) FOR UPDATE$/', $sql, $match)) {
            $this->read($sql);
            $id = (int) $match[1];
            $this->state->events[] = ['ROW', $this->connection, $id, true];
            return $this->projection($this->state->rows[$id] ?? null);
        }
        throw new RuntimeException('Unexpected row SQL: ' . $sql);
    }

    private function projection(?array $row): ?array {
        if ($row === null) return null;
        $keys = ['id', 'type', 'component', 'item_id', 'secondary_item_id', 'hide_sitewide'];
        $projected = [];
        foreach ($keys as $key) {
            if ($key === 'hide_sitewide' && !array_key_exists($key, $row)) {
                $projected[$key] = 0;
            } elseif (!array_key_exists($key, $row)) {
                throw new RuntimeException('Fixture activity row missing ' . $key);
            } else {
                $projected[$key] = $row[$key];
            }
        }
        return $projected;
    }

    private function unquote(string $value): string { return str_replace("''", "'", $value); }

    public function get_results(string $sql, $format = null): array {
        $this->read($sql);
        if (preg_match('/^SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM `wp_bp_activity` WHERE id=(\d+)( FOR UPDATE)?$/', $sql, $match)) {
            $id = (int) $match[1];
            $this->state->events[] = ['ROW', $this->connection, $id, !empty($match[2])];
            $row = $this->projection($this->state->rows[$id] ?? null);
            return $row === null ? [] : [$row];
        }
        if (preg_match("/^SELECT meta_value FROM `wp_bp_activity_meta` WHERE activity_id=(\\d+) AND meta_key='iarf_topic_title' ORDER BY id( FOR UPDATE)?$/", $sql, $match)) {
            $id = (int) $match[1];
            $this->state->events[] = ['TOPIC', $this->connection, $id, !empty($match[2])];
            $values = $this->state->meta[$id]['iarf_topic_title'] ?? [];
            if (!is_array($values)) $values = [$values];
            return array_map(static fn($value): array => ['meta_value' => $value], $values);
        }
        $pattern = "/^SELECT DISTINCT a.id FROM `wp_bp_activity` a JOIN `wp_bp_activity_meta` m ON m.activity_id=a.id WHERE a.component='((?:[^']|'')*)'(?: AND a.item_id=(\\d+))? AND a.type!='activity_comment' AND m.meta_key='iarf_topic_title' AND m.meta_value IN \\(((?:'(?:[^']|'')*'(?:,)?)+)\\) ORDER BY a.id( FOR UPDATE)?$/";
        if (preg_match($pattern, $sql, $match)) {
            $component = $this->unquote($match[1]);
            $group = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : null;
            $titles = array_map(fn(string $value): string => $this->unquote(substr($value, 1, -1)), explode(',', $match[3]));
            $ids = [];
            foreach ($this->state->rows as $id => $raw) {
                $row = $this->projection($raw);
                if ($row['component'] !== $component || $row['type'] === 'activity_comment') continue;
                if ($group !== null && (int) $row['item_id'] !== $group) continue;
                $values = $this->state->meta[$id]['iarf_topic_title'] ?? [];
                if (!is_array($values)) $values = [$values];
                if (array_intersect($values, $titles)) $ids[] = (int) $id;
            }
            sort($ids, SORT_NUMERIC);
            $this->state->events[] = ['ROOTS', $this->connection, $component, $group, $titles, !empty($match[4]), $ids];
            return array_map(static fn(int $id): array => ['id' => $id], $ids);
        }
        throw new RuntimeException('Unexpected results SQL: ' . $sql);
    }
}
