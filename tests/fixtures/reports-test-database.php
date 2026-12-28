<?php
/**
 * The wpdb stand-in the report tests run on: an in-memory SQLite database with the parts of wpdb and of MySQL that the report
 * code depends on, and nothing more.
 *
 * - prepare() fills %s, %d, %f, %i and %% the way wpdb does, quoting strings with the database's own quoting. The arguments may
 *   be spread or given as one array.
 * - Values come back as strings, or null, as wpdb returns them from MySQL. Code that compares a value with an integer fails here.
 * - update() answers the rows it changed, not the rows it matched (MySQL without CLIENT_FOUND_ROWS). An update to the values a row
 *   already holds answers 0.
 * - On a utf8mb3 connection, a write that holds a four-byte character fails with last_error set, as strict MySQL does.
 * - GET_LOCK() and RELEASE_LOCK() keep locks per session and are re-entrant for the holder. A lock another session holds runs
 *   the contention hook (the holder may finish while the caller waits), then answers 0 if it is still held.
 * - Every statement is logged, so a test can count the queries one call takes.
 *
 * The tables are written in SQLite with the production column names; the production CREATE statements are not parsed.
 */
declare(strict_types=1);

if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

final class Reports_Test_Database
{
    public string $prefix = 'wp_';
    public string $base_prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    /** The session the next lock call runs in. A test switches it to act as a second handler. */
    public int $session = 1;
    /** @var list<string> Every statement run, in order. */
    public array $queries = [];
    /** A test sets this to see what a list does when its statement fails: no rows, and last_error set, as wpdb answers. */
    public bool $break_reads = false;
    /** @var null|callable(string, int): void Runs when a session waits on a lock another session holds. */
    public $on_contention = null;

    private string $charset;
    private PDO $pdo;
    /** @var array<string, array{owner: int, depth: int}> */
    private array $locks = [];

    public function __construct(string $charset = 'utf8mb4')
    {
        $this->charset = $charset;
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->sqliteCreateFunction('RAND', static fn(): float => mt_rand() / mt_getrandmax(), 0);
        $this->pdo->sqliteCreateFunction('GET_LOCK', fn($name): int => $this->get_lock((string) $name), 2);
        $this->pdo->sqliteCreateFunction('RELEASE_LOCK', fn($name): int => $this->release_lock((string) $name), 1);
    }

    /** Create the tables a test needs. */
    public function exec_schema(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /** Read a value straight from the database, bypassing the production code and its log. */
    public function scalar(string $sql): ?string
    {
        $value = $this->pdo->query($sql)->fetchColumn();
        return false === $value || null === $value ? null : (string) $value;
    }

    /** WordPress's own escaping for a LIKE pattern: the underscore, the percent sign and the backslash. */
    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    /** @param list<mixed>|mixed ...$args */
    public function prepare($query, ...$args): string
    {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return (string) preg_replace_callback('/%([sdfi%])/', function (array $match) use (&$index, $args): string {
            if ('%' === $match[1]) {
                return '%';
            }
            $value = $args[$index++] ?? null;
            return match ($match[1]) {
                'd' => (string) (int) $value,
                'f' => (string) (float) $value,
                'i' => '`' . str_replace('`', '``', (string) $value) . '`',
                default => $this->pdo->quote((string) $value),
            };
        }, (string) $query);
    }

    /** @return list<object> */
    public function get_results($query = null, $output = OBJECT): array
    {
        $rows = $this->select((string) $query);
        return array_map(fn(array $row) => ARRAY_A === $output ? $row : (object) $row, $rows);
    }

    /** @return object|array<string, mixed>|null */
    public function get_row($query = null, $output = OBJECT, $y = 0)
    {
        $rows = $this->select((string) $query);
        if ([] === $rows) {
            return null;
        }
        return ARRAY_A === $output ? $rows[0] : (object) $rows[0];
    }

    public function get_var($query = null, $x = 0, $y = 0): ?string
    {
        $rows = $this->select((string) $query);
        if ([] === $rows) {
            return null;
        }
        $row = array_values($rows[0]);
        return $row[$x] ?? null;
    }

    /** @return list<string|null> */
    public function get_col($query = null, $x = 0): array
    {
        return array_map(static fn(array $row) => array_values($row)[$x] ?? null, $this->select((string) $query));
    }

    /** @return int|false Rows answered for a read, rows changed for a write, false on failure. */
    public function query($query)
    {
        $sql = (string) $query;
        if (1 === preg_match('/^\s*(SELECT|SHOW)\b/i', $sql)) {
            return count($this->select($sql));
        }
        return $this->execute($sql);
    }

    /** @param array<string, mixed> $data @param mixed $format */
    public function insert(string $table, array $data, $format = null)
    {
        $sql = 'INSERT INTO ' . $this->ident($table) . ' (' . implode(', ', array_map([$this, 'ident'], array_keys($data)))
            . ') VALUES (' . implode(', ', array_map([$this, 'literal'], array_values($data))) . ')';
        $result = $this->execute($sql);
        if (false === $result) {
            return false;
        }
        $this->insert_id = (int) $this->pdo->lastInsertId();
        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     * @return int|false Rows whose values changed.
     */
    public function update(string $table, array $data, array $where, $format = null, $where_format = null)
    {
        $set = [];
        $already = [];
        foreach ($data as $column => $value) {
            $set[] = $this->ident((string) $column) . ' = ' . $this->literal($value);
            $already[] = $this->ident((string) $column) . ' IS ' . $this->literal($value);
        }
        $conditions = $this->conditions($where);
        $changing = $this->select(
            'SELECT COUNT(*) AS changing FROM ' . $this->ident($table) . ' WHERE ' . $conditions
            . ' AND NOT (' . implode(' AND ', $already) . ')'
        );
        $result = $this->execute(
            'UPDATE ' . $this->ident($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . $conditions
        );
        if (false === $result) {
            return false;
        }
        return (int) ($changing[0]['changing'] ?? 0);
    }

    /** @param array<string, mixed> $where @param mixed $format */
    public function delete(string $table, array $where, $format = null)
    {
        return $this->execute('DELETE FROM ' . $this->ident($table) . ' WHERE ' . $this->conditions($where));
    }

    public function get_charset_collate(): string
    {
        return 'utf8mb4' === $this->charset
            ? 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'
            : 'DEFAULT CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci';
    }

    public function get_lock(string $name): int
    {
        $held = $this->locks[$name] ?? null;
        if (null === $held || $held['owner'] === $this->session) {
            $this->locks[$name] = ['owner' => $this->session, 'depth' => (int) ($held['depth'] ?? 0) + 1];
            return 1;
        }
        if (null !== $this->on_contention) {
            ($this->on_contention)($name, $held['owner']);
        }
        if (!isset($this->locks[$name])) {
            $this->locks[$name] = ['owner' => $this->session, 'depth' => 1];
            return 1;
        }
        return 0;
    }

    public function release_lock(string $name): int
    {
        $held = $this->locks[$name] ?? null;
        if (null === $held || $held['owner'] !== $this->session) {
            return 0;
        }
        if ($held['depth'] > 1) {
            $this->locks[$name]['depth']--;
            return 1;
        }
        unset($this->locks[$name]);
        return 1;
    }

    /** Which session holds a lock now, or null. */
    public function lock_holder(string $name): ?int
    {
        return $this->locks[$name]['owner'] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function select(string $sql): array
    {
        $this->queries[] = $sql;
        $this->last_error = $this->break_reads && str_contains($sql, 'iarf_reports') ? 'Reference not supported' : '';
        if ('' !== $this->last_error) {
            return [];
        }
        if (1 === preg_match("/^\s*SHOW TABLES LIKE '([^']+)'\s*$/i", $sql, $match)) {
            // The pattern is a LIKE pattern with backslash escapes, as WordPress escapes it.
            $statement = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE ? ESCAPE '\\'");
            $statement->execute([$match[1]]);
            return array_map(static fn(array $row): array => ['Tables_in_db' => $row['name']], $statement->fetchAll(PDO::FETCH_ASSOC));
        }
        try {
            $rows = $this->pdo->query($this->translate($sql))->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return [];
        }
        return array_map(static fn(array $row): array => array_map(
            static fn($value) => null === $value ? null : (string) $value,
            $row
        ), $rows);
    }

    /** @return int|false */
    private function execute(string $sql)
    {
        $this->queries[] = $sql;
        $this->last_error = '';
        if ('utf8mb3' === $this->charset && 1 === preg_match('/^\s*(INSERT|UPDATE)\b/i', $sql) && 1 === preg_match('/[\x{10000}-\x{10FFFF}]/u', $sql)) {
            $this->last_error = 'Incorrect string value: a four-byte character needs a utf8mb4 column';
            return false;
        }
        try {
            return $this->pdo->exec($this->translate($sql));
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return false;
        }
    }

    /** The few MySQL spellings the report code uses, in SQLite's. */
    private function translate(string $sql): string
    {
        $sql = (string) preg_replace('/^\s*START TRANSACTION\b/i', 'BEGIN', $sql);
        $sql = (string) preg_replace('/^\s*INSERT IGNORE\b/i', 'INSERT OR IGNORE', $sql);
        // MySQL allows UPDATE ... LIMIT n; SQLite does not, so the same rows are picked by rowid.
        if (1 === preg_match('/^\s*UPDATE\s+(`?[A-Za-z0-9_]+`?)\s+SET\s+(.+?)\s+WHERE\s+(.+?)\s+LIMIT\s+(\d+)\s*$/is', $sql, $match)) {
            return "UPDATE {$match[1]} SET {$match[2]} WHERE rowid IN (SELECT rowid FROM {$match[1]} WHERE {$match[3]} LIMIT {$match[4]})";
        }
        return $sql;
    }

    /** @param array<string, mixed> $where */
    private function conditions(array $where): string
    {
        if ([] === $where) {
            return '1 = 1';
        }
        $parts = [];
        foreach ($where as $column => $value) {
            $parts[] = null === $value
                ? $this->ident((string) $column) . ' IS NULL'
                : $this->ident((string) $column) . ' = ' . $this->literal($value);
        }
        return implode(' AND ', $parts);
    }

    private function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /** @param mixed $value */
    private function literal($value): string
    {
        if (null === $value) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return $this->pdo->quote((string) $value);
    }
}
