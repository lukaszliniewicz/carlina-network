<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(public string $code, public string $message = '') {}
}

function is_wp_error($value): bool {
    return $value instanceof WP_Error;
}

function sanitize_mime_type($value): string {
    return strtolower(trim((string) $value));
}

function wp_json_encode($value, $flags = 0): string {
    return (string) json_encode($value, $flags);
}

final class Iarf_Chat_Media_Command_Test_Wpdb {
    public string $prefix = 'wp_';
    public int $transactions = 0;
    public array $queries = [];
    public array $rows;
    public ?int $deleteBeforeMessageLock = null;
    public ?int $replaceBeforeMessageLock = null;

    public function __construct(array $rows) {
        $this->rows = $rows;
    }

    public function get_results($query) {
        $this->queries[] = (string) $query;
        preg_match('/WHERE id > (\d+)/', (string) $query, $matches);
        $last_id = (int) ($matches[1] ?? 0);
        preg_match('/LIMIT (\d+)/', (string) $query, $limit_matches);
        $limit = (int) ($limit_matches[1] ?? 500);
        return array_slice(array_values(array_filter(
            $this->rows,
            static fn($row): bool => (int) $row->id > $last_id
        )), 0, $limit);
    }

    public function get_var($query) {
        if (preg_match('/iarf_chat_threads WHERE id = (\d+)/', (string) $query, $matches)) {
            $thread_id = (int) $matches[1];
            foreach ($this->rows as $row) {
                if ((int) $row->thread_id === $thread_id) return $thread_id;
            }
        }
        return null;
    }

    public function get_row($query, $output = null) {
        unset($output);
        if (preg_match("/iarf_media_objects WHERE uuid = '([^']+)'/", (string) $query, $matches)) {
            return IARF_Media_Registry::$objects[strtolower(stripslashes($matches[1]))] ?? null;
        }
        if (preg_match('/iarf_chat_messages WHERE id = (\d+)/', (string) $query, $matches)) {
            $message_id = (int) $matches[1];
            if ($this->deleteBeforeMessageLock === $message_id) {
                $this->rows = array_values(array_filter(
                    $this->rows,
                    static fn($row): bool => (int) $row->id !== $message_id
                ));
                $this->deleteBeforeMessageLock = null;
                return null;
            }
            foreach ($this->rows as $row) {
                if ((int) $row->id !== $message_id) continue;
                if ($this->replaceBeforeMessageLock === $message_id) {
                    $row->meta = '{"attachment":{"version":1,"attachment_id":999}}';
                    $this->replaceBeforeMessageLock = null;
                }
                return $row;
            }
        }
        return null;
    }

    public function prepare($query, ...$args) {
        return preg_replace_callback('/%[ds]/', static function ($match) use (&$args): string {
            $arg = array_shift($args);
            return '%d' === $match[0]
                ? (string) (int) $arg
                : "'" . addslashes((string) $arg) . "'";
        }, $query);
    }

    public function query($query) {
        if ('START TRANSACTION' === $query) {
            $this->transactions++;
            return true;
        }
        return 'COMMIT' === $query || 'ROLLBACK' === $query ? true : 0;
    }

    public function update($table, $data, $where, $formats = null, $where_formats = null) {
        unset($formats, $where_formats);
        foreach ($this->rows as $row) {
            if ((int) $row->id === (int) ($where['id'] ?? 0)) {
                foreach ((array) $data as $field => $value) $row->{$field} = $value;
                return 1;
            }
        }
        return 0;
    }
}

final class IARF_Media_Registry {
    public static array $objects = [];
    public static array $references = [];
    public static array $released = [];

    public static function get_object_by_uuid($uuid) {
        return self::$objects[strtolower((string) $uuid)] ?? null;
    }

    public static function upsert_reference($object_id, $args) {
        self::$references[] = ['object_id' => (int) $object_id] + (array) $args;
        return count(self::$references);
    }

    public static function release_request_cache_for_object($object_id): void {
        self::$released[] = (int) $object_id;
    }
}

$locked = false;
function iarf_chat_acquire_schema_lock($timeout = 0): bool {
    global $locked;
    unset($timeout);
    if ($locked) return false;
    $locked = true;
    return true;
}
function iarf_chat_release_schema_lock(): void {
    global $locked;
    $locked = false;
}

final class WP_CLI {
    public static array $lines = [];

    public static function line($value): void {
        self::$lines[] = (string) $value;
    }
    public static function success($value): void {
        self::$lines[] = 'success:' . (string) $value;
    }
    public static function error($value): void {
        throw new RuntimeException((string) $value);
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-chat-media-attachments-command.php';

$uuid_one = '11111111-1111-4111-8111-111111111111';
$uuid_two = '22222222-2222-4222-8222-222222222222';
IARF_Media_Registry::$objects = [
    $uuid_one => [
        'id' => 41,
        'uuid' => $uuid_one,
        'legacy_attachment_id' => 501,
        'owner_user_id' => 7,
        'state' => 'ready',
        'original_name' => 'photo.png',
        'mime_type' => 'image/png',
    ],
    $uuid_two => [
        'id' => 42,
        'uuid' => $uuid_two,
        'legacy_attachment_id' => 502,
        'owner_user_id' => 8,
        'state' => 'ready',
        'original_name' => 'document.pdf',
        'mime_type' => 'application/pdf',
    ],
];

$rows = [
    (object) [ 'id' => 1, 'thread_id' => 9, 'sender_id' => 7, 'content' => "legacy /assets/{$uuid_one}/original", 'meta' => null ],
    (object) [ 'id' => 2, 'thread_id' => 9, 'sender_id' => 23, 'content' => "legacy /assets/{$uuid_one}/original", 'meta' => null ],
    (object) [ 'id' => 3, 'thread_id' => 9, 'sender_id' => 7, 'content' => "/assets/{$uuid_one}/a /assets/{$uuid_two}/b", 'meta' => null ],
    (object) [ 'id' => 4, 'thread_id' => 9, 'sender_id' => 7, 'content' => '/assets/not-a-uuid/original', 'meta' => null ],
    (object) [ 'id' => 5, 'thread_id' => 9, 'sender_id' => 7, 'content' => 'already structured', 'meta' => '{"attachment":{"version":1}}' ],
];
$wpdb = new Iarf_Chat_Media_Command_Test_Wpdb($rows);
$GLOBALS['wpdb'] = $wpdb;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Chat media attachment command test failed: {$message}\n");
        exit(1);
    }
};

$command = new IARF_Chat_Media_Attachments_Command();
$scan = new ReflectionMethod(IARF_Chat_Media_Attachments_Command::class, 'scan');
$scan->setAccessible(true);
$preflight = $scan->invoke($command, false);
$assert(1 === $preflight['eligible'], 'preflight identifies exactly one eligible owner-matched candidate');
$assert(1 === $preflight['owner_mismatch'], 'preflight reports owner mismatch');
$assert(2 === $preflight['invalid'], 'preflight reports multi-UUID and invalid-UUID candidates');
$assert(1 === $preflight['already_structured'], 'preflight skips structured metadata');
$assert(str_contains($wpdb->queries[0] ?? '', 'LIMIT 500'), 'migration scans use bounded keyset batches');
$assert(null === $rows[0]->meta && str_contains($rows[0]->content, $uuid_one), 'preflight leaves metadata and legacy content unchanged');
$assert(0 === $wpdb->transactions, 'preflight performs no write transaction');

try {
    $command->verify([], []);
    $assert(false, 'verify must fail while an eligible candidate remains');
} catch (RuntimeException $error) {
    $assert('Chat media attachment verification failed.' === $error->getMessage(), 'verify uses a fixed failure token');
}

$command->apply([], ['yes' => true]);
$assert(1 === count(IARF_Media_Registry::$references), 'apply creates one chat attachment reference');
$assert(str_contains((string) $rows[0]->meta, '"attachment_id":501'), 'apply persists the object-derived attachment metadata');
$assert("legacy /assets/{$uuid_one}/original" === $rows[0]->content, 'apply does not rewrite legacy message content');
$assert([41] === IARF_Media_Registry::$released, 'apply releases per-object request caches after the row transaction');

$before_transactions = $wpdb->transactions;
$command->apply([], ['yes' => true]);
$assert($before_transactions === $wpdb->transactions, 'repeated apply is idempotent for an already structured message');

$verify_failed = false;
try {
    $command->verify([], []);
} catch (RuntimeException $error) {
    $verify_failed = 'Chat media attachment verification failed.' === $error->getMessage();
}
$assert($verify_failed, 'verify remains nonzero for invalid or mismatched legacy candidates');
$wpdb->rows = [ $rows[0], $rows[4] ];
$command->verify([], []);
$assert(0 === count(array_filter(WP_CLI::$lines, static fn(string $line): bool => str_contains($line, 'https://'))), 'CLI output contains no URLs');

$apply_one = new ReflectionMethod(IARF_Chat_Media_Attachments_Command::class, 'apply_one');
$apply_one->setAccessible(true);
$deleted_race = (object) [ 'id' => 6, 'thread_id' => 10, 'sender_id' => 7, 'content' => "/assets/{$uuid_one}/original", 'meta' => null ];
$wpdb->rows[] = $deleted_race;
$wpdb->deleteBeforeMessageLock = 6;
$before_references = count(IARF_Media_Registry::$references);
$assert('skipped' === $apply_one->invoke($command, $deleted_race, IARF_Media_Registry::$objects[$uuid_one]), 'a concurrently deleted candidate is skipped');
$assert($before_references === count(IARF_Media_Registry::$references), 'a concurrently deleted candidate cannot create a dangling reference');

$replaced_race = (object) [ 'id' => 7, 'thread_id' => 10, 'sender_id' => 7, 'content' => "/assets/{$uuid_one}/original", 'meta' => null ];
$wpdb->rows[] = $replaced_race;
$wpdb->replaceBeforeMessageLock = 7;
$assert('skipped' === $apply_one->invoke($command, $replaced_race, IARF_Media_Registry::$objects[$uuid_one]), 'a concurrently replaced candidate is skipped');
$assert($before_references === count(IARF_Media_Registry::$references), 'a concurrently replaced candidate cannot create a stale reference');

echo "Chat media attachment command test passed (preflight/apply/verify, idempotency, ownership, UUID cardinality, and content preservation).\n";
