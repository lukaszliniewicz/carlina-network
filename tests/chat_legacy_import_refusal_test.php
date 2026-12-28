<?php
/**
 * The BuddyPress message import keeps the old thread ids, so it must not run once new conversations exist: an old
 * thread would then gain the old recipients inside a conversation somebody started since. The real function in
 * chat-core.php runs here against SQLite tables with the production column names; WordPress helpers are stand-ins.
 */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
ini_set( 'error_log', '/dev/null' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = 'default' ): string { return $text; }
function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool { unset( $hook, $callback, $priority, $accepted_args ); return true; }
function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool { unset( $hook, $callback, $priority, $accepted_args ); return true; }
function buddypress(): object {
    return (object) [ 'messages' => (object) [
        'table_name_messages'   => 'wp_bp_messages_messages',
        'table_name_recipients' => 'wp_bp_messages_recipients',
    ] ];
}
function wp_trim_words( string $text, int $num_words = 55 ): string { return implode( ' ', array_slice( preg_split( '/\s+/', trim( $text ) ) ?: [], 0, $num_words ) ); }
function current_time( string $type, bool $gmt = false ): string { unset( $type, $gmt ); return '2026-12-20 10:00:00'; }
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['legacy_import_options'][ $name ] ?? $default; }
function update_option( string $name, mixed $value, mixed $autoload = null ): bool { unset( $autoload ); $GLOBALS['legacy_import_options'][ $name ] = $value; return true; }

function iarf_network_short_name(): string { return 'IARF'; }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/chat-core.php';

/** The tables the import reads and writes, in SQLite. get_var() answers SHOW TABLES like MySQL does. */
final class Legacy_Import_WPDB {
    public string $prefix = 'wp_';
    private PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        foreach ( [
            'CREATE TABLE wp_iarf_chat_threads (id INTEGER PRIMARY KEY, subject TEXT, updated_at TEXT, last_message_preview TEXT, type TEXT)',
            'CREATE TABLE wp_iarf_chat_messages (id INTEGER PRIMARY KEY, thread_id INTEGER, sender_id INTEGER, content TEXT, created_at TEXT, type TEXT)',
            'CREATE TABLE wp_iarf_chat_participants (thread_id INTEGER, user_id INTEGER, is_deleted INTEGER, unread_count INTEGER, last_read_at TEXT)',
            'CREATE TABLE wp_bp_messages_messages (id INTEGER PRIMARY KEY, thread_id INTEGER, sender_id INTEGER, subject TEXT, message TEXT, date_sent TEXT)',
            'CREATE TABLE wp_bp_messages_recipients (id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, is_deleted INTEGER, unread_count INTEGER)',
        ] as $sql ) {
            $this->pdo->exec( $sql );
        }
    }

    public function prepare( string $query, mixed ...$args ): string {
        $index = 0;
        return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( &$index, $args ): string {
            $value = $args[ $index++ ];
            return '%d' === $match[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
        }, $query );
    }

    public function get_var( string $sql ): mixed {
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $sql, $m ) ) {
            $found = $this->pdo->query( 'SELECT name FROM sqlite_master WHERE type = "table" AND name = ' . $this->pdo->quote( $m[1] ) )->fetchColumn();
            return false === $found ? null : $found;
        }
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_NUM );
        return false === $row ? null : $row[0];
    }

    public function get_results( string $sql ): array {
        return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
    }

    public function insert( string $table, array $data ): int {
        $columns = array_keys( $data );
        $values  = array_map( fn( $value ) => null === $value ? 'NULL' : $this->pdo->quote( (string) $value ), array_values( $data ) );
        $this->pdo->exec( "INSERT INTO {$table} (" . implode( ',', $columns ) . ') VALUES (' . implode( ',', $values ) . ')' );
        return 1;
    }

    public function exec( string $sql ): void {
        $this->pdo->exec( $sql );
    }

    public function count( string $table ): int {
        return (int) $this->pdo->query( "SELECT COUNT(*) FROM {$table}" )->fetchColumn();
    }
}

function legacy_import_assert( bool $condition, string $message ): void {
    if ( $condition ) return;
    fwrite( STDERR, "FAIL legacy chat import: {$message}\n" );
    exit( 1 );
}

/** BuddyPress history: thread 5 between members 1 and 2, with one message. */
function legacy_import_history( Legacy_Import_WPDB $db ): void {
    $db->exec( "INSERT INTO wp_bp_messages_messages (id, thread_id, sender_id, subject, message, date_sent) VALUES (1, 5, 1, 'Old talk', 'Hello from the old inbox', '2026-11-01 09:00:00')" );
    $db->exec( 'INSERT INTO wp_bp_messages_recipients (id, thread_id, user_id, is_deleted, unread_count) VALUES (1, 5, 1, 0, 0), (2, 5, 2, 0, 1)' );
}

// 1. A conversation exists already: the import refuses, and it neither merges the old recipients nor marks itself done.
$db = new Legacy_Import_WPDB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['legacy_import_options'] = [];
legacy_import_history( $db );
$db->exec( "INSERT INTO wp_iarf_chat_threads (id, subject, updated_at, last_message_preview, type) VALUES (5, 'New talk', '2026-12-19 08:00:00', '', 'private')" );
$db->exec( "INSERT INTO wp_iarf_chat_participants (thread_id, user_id, is_deleted, unread_count, last_read_at) VALUES (5, 3, 0, 0, '2026-12-19 08:00:00')" );
$result = iarf_chat_run_migration();
legacy_import_assert( is_wp_error( $result ) && 'chat_migration_conversations_exist' === $result->get_error_code(), 'the import refuses once a conversation exists' );
legacy_import_assert( 1 === $db->count( 'wp_iarf_chat_participants' ), 'the old recipients are not added to the new conversation' );
legacy_import_assert( 0 === $db->count( 'wp_iarf_chat_messages' ), 'no old message is copied in' );
legacy_import_assert( ! get_option( 'iarf_chat_migration_complete_v1' ), 'a refused import does not mark itself complete' );

// 2. No conversation yet: the same history is imported, as before.
$db = new Legacy_Import_WPDB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['legacy_import_options'] = [];
legacy_import_history( $db );
$result = iarf_chat_run_migration();
legacy_import_assert( null === $result, 'an import with no conversations runs' );
legacy_import_assert( 1 === $db->count( 'wp_iarf_chat_messages' ) && 1 === $db->count( 'wp_iarf_chat_threads' ) && 2 === $db->count( 'wp_iarf_chat_participants' ), 'the old thread, its message and both recipients are imported' );
legacy_import_assert( true === get_option( 'iarf_chat_migration_complete_v1' ), 'a finished import is marked complete' );

echo "PASS legacy chat import refusal\n";
