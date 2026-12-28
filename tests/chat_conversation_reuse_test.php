<?php
/**
 * Which conversation a message joins when no participant key matches. The lookup runs the real service
 * SQL over a SQLite copy of the chat tables. A legacy conversation is reopened only when it is of the same
 * kind as the message and nobody has left it; a departure is recorded as a notice in the conversation.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function __( string $text, string $domain = 'default' ): string {
    return $text;
}

// The real key is a digest of the sorted member ids; a readable stand-in keeps the rows easy to follow.
function iarf_chat_participant_key( array $user_ids ): string {
    return 'key-' . implode( '-', $user_ids );
}

/** The fake $wpdb: the placeholders the lookup uses, over SQLite. */
final class ConversationReuseDb {
    public string $prefix = 'wp_';
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_chat_threads (id INTEGER PRIMARY KEY, type TEXT NOT NULL, participant_key TEXT UNIQUE)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_chat_participants (thread_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (thread_id, user_id))' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_chat_messages (id INTEGER PRIMARY KEY, thread_id INTEGER NOT NULL, sender_id INTEGER NOT NULL, content TEXT NOT NULL, type TEXT NOT NULL)' );
    }

    /** Fills the %s and %d placeholders in order, as wpdb::prepare() does, quoting the values. */
    public function prepare( string $query, ...$args ): string {
        $position = 0;
        return preg_replace_callback(
            '/%([sd])/',
            function ( array $match ) use ( &$position, $args ): string {
                $value = $args[ $position++ ];
                return 'd' === $match[1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
            },
            $query
        );
    }

    public function get_var( string $sql ) {
        $value = $this->pdo->query( $sql )->fetchColumn();
        return false === $value ? null : $value;
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }
}

function seed_thread( ConversationReuseDb $db, int $id, string $type, array $members, ?string $key = null ): void {
    $db->pdo->prepare( 'INSERT INTO wp_iarf_chat_threads (id, type, participant_key) VALUES (?, ?, ?)' )
        ->execute( [ $id, $type, $key ] );
    $insert = $db->pdo->prepare( 'INSERT INTO wp_iarf_chat_participants (thread_id, user_id) VALUES (?, ?)' );
    foreach ( $members as $user_id ) {
        $insert->execute( [ $id, $user_id ] );
    }
}

function seed_notice( ConversationReuseDb $db, int $thread_id, string $content ): void {
    $db->pdo->prepare( "INSERT INTO wp_iarf_chat_messages (thread_id, sender_id, content, type) VALUES (?, 1, ?, 'system')" )
        ->execute( [ $thread_id, $content ] );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$GLOBALS['reuse_failures'] = [];
$GLOBALS['reuse_checks'] = 0;

function reuse_expect_thread( string $label, int $expected, int $actual ): void {
    $GLOBALS['reuse_checks']++;
    if ( $expected !== $actual ) {
        $GLOBALS['reuse_failures'][] = sprintf( '%s (expected thread %d, got %d)', $label, $expected, $actual );
    }
}

$db = new ConversationReuseDb();
$GLOBALS['wpdb'] = $db;
$service = new IARF_Messaging_Service();
$find = static fn( array $user_ids ): int => $service->find_existing_thread( $user_ids );

// A group in which a member has left. The departure notice and the cleared key are what leave_thread writes.
seed_thread( $db, 1, 'group', [ 2, 3 ] );
seed_notice( $db, 1, 'Ann left the conversation' );
reuse_expect_thread( 'a group somebody left is not reopened by a two-person message', 0, $find( [ 2, 3 ] ) );

seed_thread( $db, 2, 'group', [ 4, 5, 6 ] );
seed_notice( $db, 2, 'Eve left the conversation' );
reuse_expect_thread( 'a group somebody left is not reopened by a group message', 0, $find( [ 4, 5, 6 ] ) );

// A conversation that nobody has left: the legacy duplicate of the same kind is reopened.
seed_thread( $db, 3, 'private', [ 8, 9 ] );
reuse_expect_thread( 'a two-person message reopens the two-person conversation it matches', 3, $find( [ 9, 8 ] ) );

seed_thread( $db, 4, 'group', [ 10, 11, 12 ] );
reuse_expect_thread( 'a group message reopens the group it matches, when nobody has left', 4, $find( [ 12, 10, 11 ] ) );

// A group that lost a member to erasure leaves no notice, but it is still a group.
seed_thread( $db, 5, 'group', [ 13, 14 ] );
reuse_expect_thread( 'a two-person message does not reopen a group of another kind', 0, $find( [ 13, 14 ] ) );

// Two legacy duplicates: the older conversation is the one reopened.
seed_thread( $db, 6, 'private', [ 16, 17 ] );
seed_thread( $db, 7, 'private', [ 16, 17 ] );
reuse_expect_thread( 'the older of two matching conversations is reopened', 6, $find( [ 16, 17 ] ) );

// A subject change is a system notice too, and it is not a departure.
seed_thread( $db, 8, 'private', [ 18, 19 ] );
seed_notice( $db, 8, 'Ann named the conversation "Team"' );
reuse_expect_thread( 'a conversation renamed by a member is still reopened', 8, $find( [ 19, 18 ] ) );

// A departure stored with its name as a value is a departure, as the sentence was; a rename stored that way is not.
seed_thread( $db, 30, 'private', [ 40, 41 ] );
seed_notice( $db, 30, IARF_Messaging_Notice::encode( 'departure', [ 'actor' => 'Ann' ] ) );
reuse_expect_thread( 'a departure stored with its name is not reopened', 0, $find( [ 41, 40 ] ) );

seed_thread( $db, 31, 'private', [ 42, 43 ] );
seed_notice( $db, 31, IARF_Messaging_Notice::encode( 'subject_set', [ 'actor' => 'Ann', 'subject' => 'Team' ] ) );
reuse_expect_thread( 'a rename stored with its values is still reopened', 31, $find( [ 43, 42 ] ) );

// A conversation with its participant key is found by the key, as before.
seed_thread( $db, 9, 'private', [ 20, 21 ], 'key-20-21' );
reuse_expect_thread( 'a conversation found by its participant key is reopened', 9, $find( [ 21, 20 ] ) );

if ( ! empty( $GLOBALS['reuse_failures'] ) ) {
    foreach ( $GLOBALS['reuse_failures'] as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}

echo "Chat conversation reuse checks passed ({$GLOBALS['reuse_checks']} assertions).\n";
