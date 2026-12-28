<?php
/**
 * In-memory SQLite stand-in for the WordPress database object used by the
 * Calendar reminder and subscription code.
 *
 * It runs the SQL the production classes build, with the same placeholders and
 * the same failure reporting as wpdb (last_error, false on failure), so a test
 * reads back the rows the code really wrote. The few MySQL functions that the
 * reminder code uses are registered with the same meaning.
 */
declare(strict_types=1);

if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

final class Calendar_Reminder_Sqlite_Database
{
    public string $options = 'wp_options';
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public int $insert_id = 0;
    public string $last_error = '';

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->sqliteCreateFunction('FIND_IN_SET', static function ($needle, $list): int {
            if (null === $needle || null === $list || '' === (string) $list) {
                return 0;
            }
            $position = array_search((string) $needle, explode(',', (string) $list), true);
            return false === $position ? 0 : $position + 1;
        }, 2);
        $this->pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
        $this->pdo->sqliteCreateFunction('GET_LOCK', static fn(): int => 1, 2);
        $this->pdo->sqliteCreateFunction('RELEASE_LOCK', static fn(): int => 1, 1);
        $this->pdo->sqliteCreateFunction('UUID', static fn(): string => bin2hex(random_bytes(16)), 0);
    }

    /** Create the tables a test needs, written in SQLite syntax with the production column names. */
    public function exec_schema(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /** Read one column of one row without going through the production code. */
    public function scalar(string $sql)
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    public function prepare($query, ...$args): string
    {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return (string) preg_replace_callback('/%([dfsi%])/', function (array $match) use (&$index, $args): string {
            if ('%' === $match[1]) {
                return '%';
            }
            $value = $args[$index++] ?? null;
            if ('d' === $match[1]) {
                return (string) (int) $value;
            }
            if ('f' === $match[1]) {
                return (string) (float) $value;
            }
            if ('i' === $match[1]) {
                return '`' . str_replace('`', '', (string) $value) . '`';
            }
            return $this->pdo->quote((string) $value);
        }, (string) $query);
    }

    public function query($sql)
    {
        $sql = $this->sqlite_statement((string) $sql);
        $this->last_error = '';
        try {
            $statement = $this->pdo->query($sql);
            return $statement->rowCount();
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return false;
        }
    }

    public function get_var($sql)
    {
        $row = $this->fetch((string) $sql, PDO::FETCH_NUM);
        return is_array($row) ? $row[0] : null;
    }

    public function get_row($sql, $output = OBJECT)
    {
        $row = $this->fetch((string) $sql, ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ);
        return false === $row ? null : $row;
    }

    public function get_results($sql, $output = OBJECT)
    {
        $rows = $this->fetch((string) $sql, ARRAY_A === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ, true);
        return false === $rows ? null : $rows;
    }

    public function get_col($sql)
    {
        $rows = $this->fetch((string) $sql, PDO::FETCH_NUM, true);
        return false === $rows ? [] : array_map(static fn(array $row) => $row[0], $rows);
    }

    public function insert($table, $data, $format = null)
    {
        $columns = array_keys($data);
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $sql = sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode('`, `', $columns), $marks);
        return $this->execute($sql, array_values($data));
    }

    public function update($table, $data, $where, $format = null, $where_format = null)
    {
        $set = implode(', ', array_map(static fn($column) => "`{$column}` = ?", array_keys($data)));
        $conditions = implode(' AND ', array_map(static fn($column) => "`{$column}` = ?", array_keys($where)));
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, $set, $conditions);
        return $this->execute($sql, array_merge(array_values($data), array_values($where)));
    }

    public function delete($table, $where, $format = null)
    {
        $conditions = implode(' AND ', array_map(static fn($column) => "`{$column}` = ?", array_keys($where)));
        return $this->execute(sprintf('DELETE FROM `%s` WHERE %s', $table, $conditions), array_values($where));
    }

    /** Pass-through for the transaction statements the Calendar code issues. */
    private function sqlite_statement(string $sql): string
    {
        $sql = str_ireplace('START TRANSACTION', 'BEGIN', $sql);
        $sql = str_ireplace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
        // SQLite compares text byte by byte already, so MySQL's BINARY before an expression is dropped.
        $sql = preg_replace('/\bBINARY (?=LOWER\()/', '', $sql);
        $sql = preg_replace('/^SHOW TABLES LIKE /i', "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ", $sql);
        $sql = preg_replace('/^SHOW COLUMNS FROM `?(\w+)`?$/i', "SELECT name AS Field FROM pragma_table_info('$1')", $sql);
        return str_ireplace(' FOR UPDATE', '', $sql);
    }

    private function fetch(string $sql, int $mode, bool $all = false)
    {
        $this->last_error = '';
        try {
            $statement = $this->pdo->query($this->sqlite_statement($sql));
            return $all ? $statement->fetchAll($mode) : $statement->fetch($mode);
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return false;
        }
    }

    private function execute(string $sql, array $values)
    {
        $this->last_error = '';
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute(array_map(static fn($value) => is_bool($value) ? (int) $value : $value, $values));
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return $statement->rowCount();
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return false;
        }
    }
}
