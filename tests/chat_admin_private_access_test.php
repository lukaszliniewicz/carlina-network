<?php

declare(strict_types=1);

// Administrators and moderators take part in a conversation only when they are in it. The real
// chat access rule, messaging service, media policy and socket policy adapter run over an
// in-memory SQLite database, so each route is checked against the code it runs.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code = '', string $message = '', $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = is_array( $data ) ? $data : [];
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function sanitize_key( $key ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function wp_unslash( $value ) {
    return $value;
}

function current_time( string $type, bool $gmt = false ): string {
    return '2026-12-25 12:00:00';
}

function get_current_user_id(): int {
    return 0;
}

function get_option( string $name, $default = false ) {
    return $GLOBALS['chat_admin_options'][ $name ] ?? $default;
}

function get_transient( string $key ) {
    return $GLOBALS['chat_admin_transients'][ $key ] ?? false;
}

function set_transient( string $key, $value, int $ttl = 0 ): bool {
    $GLOBALS['chat_admin_transients'][ $key ] = $value;
    return true;
}

function delete_transient( string $key ): bool {
    unset( $GLOBALS['chat_admin_transients'][ $key ] );
    return true;
}

function apply_filters( string $tag, $value, ...$args ) {
    return $value;
}
function add_filter( string $tag, $callback, int $priority = 10 ): bool { return true; }
function remove_filter( string $tag, $callback, int $priority = 10 ): bool { return true; }

// chat-core.php registers its schema hook when loaded; the schema is not what this test checks.
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    return true;
}

// Sanitising and presentation helpers the send, edit and delete paths pass through unchanged here.
function wp_kses_post( $value ): string {
    return (string) $value;
}

function esc_html( $value ): string {
    return htmlspecialchars( (string) $value, ENT_QUOTES );
}

function wp_json_encode( $value ) {
    return json_encode( $value );
}

function wp_trim_words( $text, int $num_words = 55, $more = null ): string {
    return implode( ' ', array_slice( preg_split( '/\s+/', trim( (string) $text ) ) ?: [], 0, $num_words ) );
}

function wp_strip_all_tags( $text, bool $remove_breaks = false ): string {
    return trim( strip_tags( (string) $text ) );
}

function sanitize_mime_type( $value ): string {
    return (string) $value;
}

function do_action( string $hook, ...$args ): void {
}

function current_user_can( string $capability ): bool {
    return false;
}

function get_userdata( int $user_id ) {
    return $user_id > 0 ? (object) [ 'ID' => $user_id, 'display_name' => 'Member ' . $user_id ] : false;
}

function bp_core_get_user_displayname( $user_id ): string {
    return 'Member ' . (int) $user_id;
}

function get_avatar_url( $id_or_email, $args = null ): string {
    return '';
}

function delete_user_meta( int $user_id, string $key, $value = '' ): bool {
    return true;
}

function bp_messages_get_meta( $message_id, string $key = '', bool $single = true ) {
    return $single ? '' : [];
}

function bp_messages_update_meta( $message_id, string $key, $value ): bool {
    return true;
}

function __( string $text, string $domain = '' ): string {
    return $text;
}

function rest_ensure_response( $value ) {
    return $value;
}

// Only user 9 holds the administrator role in this test.
function user_can( int $user_id, string $capability ): bool {
    return 9 === $user_id && 'manage_options' === $capability;
}

function is_super_admin( int $user_id ): bool {
    return false;
}

// The rule of inc/security-core.php, copied because that file runs hooks when loaded.
function iarf_user_is_site_administrator( $user_id ): bool {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return false;
    if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bp_moderate' ) ) return true;
    return is_super_admin( $user_id );
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require $plugin . '/chat-core.php';
require $plugin . '/services/class-messaging-service.php';
require $plugin . '/services/class-media-access-policy.php';
require $plugin . '/security/class-policy-action.php';
require $plugin . '/security/class-access-context.php';
require $plugin . '/security/class-resource-reference.php';
require $plugin . '/security/class-policy-decision.php';
require $plugin . '/security/class-policy-kernel.php';
require $plugin . '/security/class-socket-policy-adapter.php';

/** An in-memory stand-in for $wpdb that runs the SQL the chat code sends, over SQLite. */
final class Chat_Admin_Database {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    private PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_chat_threads (id INTEGER PRIMARY KEY, type TEXT, subject TEXT, participant_key TEXT, last_message_preview TEXT, last_sender_id INTEGER, updated_at TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_chat_participants (id INTEGER PRIMARY KEY AUTOINCREMENT, thread_id INTEGER, user_id INTEGER, unread_count INTEGER DEFAULT 0, is_deleted INTEGER DEFAULT 0, last_read_at TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_chat_messages (id INTEGER PRIMARY KEY, thread_id INTEGER, sender_id INTEGER, type TEXT, content TEXT, meta TEXT, is_edited INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_bp_messages_meta (id INTEGER PRIMARY KEY, message_id INTEGER, meta_key TEXT, meta_value TEXT)' );
        $this->pdo->exec( "INSERT INTO wp_iarf_chat_threads (id, type, subject, participant_key, last_message_preview, updated_at) VALUES
            (7, 'private', 'Private talk', 'key-7', 'Private text', '2026-12-24 10:00:00'),
            (8, 'private', 'Admin talk', 'key-8', 'Talk', '2026-12-24 10:00:00')" );
        $this->pdo->exec( 'INSERT INTO wp_iarf_chat_participants (thread_id, user_id, unread_count, is_deleted, last_read_at) VALUES
            (7, 1, 2, 0, NULL), (7, 2, 0, 0, NULL), (8, 1, 0, 0, NULL), (8, 9, 0, 0, NULL)' );
        $this->pdo->exec( "INSERT INTO wp_iarf_chat_messages (id, thread_id, sender_id, content, meta, created_at, updated_at) VALUES
            (12, 7, 1, 'Private text', NULL, '2026-12-24 10:00:00', NULL),
            (13, 7, 2, 'Reply', NULL, '2026-12-24 10:01:00', NULL),
            (20, 8, 1, 'Talk', NULL, '2026-12-24 10:02:00', NULL),
            (30, 7, 4, 'Written before leaving', NULL, '2026-12-24 09:00:00', NULL)" );
    }

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return (string) preg_replace_callback(
            '/%[ds%]/',
            function ( array $match ) use ( &$index, $args ): string {
                if ( '%%' === $match[0] ) return '%';
                $value = $args[ $index++ ] ?? null;
                return '%d' === $match[0] ? (string) (int) $value : (string) $this->pdo->quote( (string) $value );
            },
            $query
        );
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function get_var( string $sql ) {
        $row = $this->pdo->query( $this->sql( $sql ) )->fetch( PDO::FETCH_NUM );
        return false === $row ? null : $row[0];
    }

    public function get_row( string $sql ) {
        $row = $this->pdo->query( $this->sql( $sql ) )->fetch( PDO::FETCH_OBJ );
        return false === $row ? null : $row;
    }

    public function get_col( string $sql ): array {
        return $this->pdo->query( $this->sql( $sql ) )->fetchAll( PDO::FETCH_COLUMN );
    }

    public function get_results( string $sql ): array {
        if ( preg_match( '/^\s*SHOW COLUMNS/i', $sql ) ) {
            return [ (object) [ 'Field' => 'participant_key' ] ];
        }
        if ( preg_match( '/^\s*SHOW INDEX/i', $sql ) ) {
            return [ (object) [ 'Key_name' => 'participant_key', 'Non_unique' => 0, 'Column_name' => 'participant_key', 'Seq_in_index' => 1 ] ];
        }
        return $this->pdo->query( $this->sql( $sql ) )->fetchAll( PDO::FETCH_OBJ );
    }

    /** @return int|false */
    public function query( string $sql ) {
        $statement = strtoupper( trim( $sql ) );
        if ( in_array( $statement, [ 'START TRANSACTION', 'BEGIN' ], true ) ) {
            $this->pdo->exec( 'BEGIN' );
            return 0;
        }
        if ( in_array( $statement, [ 'COMMIT', 'ROLLBACK' ], true ) ) {
            $this->pdo->exec( $statement );
            return 0;
        }
        return $this->pdo->exec( $this->sql( $sql ) );
    }

    /** @return int|false */
    public function update( string $table, array $data, array $where ) {
        $set = implode( ', ', array_map( fn( $column ) => $column . ' = ' . $this->value( $data[ $column ] ), array_keys( $data ) ) );
        return $this->pdo->exec( "UPDATE {$table} SET {$set} WHERE " . $this->condition( $where ) );
    }

    /** @return int|false */
    public function delete( string $table, array $where ) {
        return $this->pdo->exec( "DELETE FROM {$table} WHERE " . $this->condition( $where ) );
    }

    // SQLite has no row locks, and one connection serialises these tests anyway.
    private function sql( string $sql ): string {
        return str_ireplace( ' FOR UPDATE', '', $sql );
    }

    private function condition( array $where ): string {
        return implode( ' AND ', array_map( fn( $column ) => $column . ' = ' . $this->value( $where[ $column ] ), array_keys( $where ) ) );
    }

    private function value( $value ): string {
        if ( null === $value ) return 'NULL';
        return is_int( $value ) ? (string) $value : (string) $this->pdo->quote( (string) $value );
    }
}

function chat_admin_fresh_database(): Chat_Admin_Database {
    $GLOBALS['chat_admin_options'] = [ 'iarf_chat_db_version' => '1.2.0', 'iarf_chat_schema_migration_pending' => '0' ];
    $GLOBALS['chat_admin_transients'] = [];
    $GLOBALS['chat_admin_events'] = [];
    $GLOBALS['wpdb'] = new Chat_Admin_Database();
    return $GLOBALS['wpdb'];
}

function chat_admin_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['chat_admin_passes'] = ++$passes;
}

function chat_admin_error_is( $result, string $code, int $status ): bool {
    return is_wp_error( $result )
        && $result->get_error_code() === $code
        && ( $result->get_error_data()['status'] ?? 0 ) === $status;
}

function chat_admin_value( $db, string $sql ) {
    return $db->get_var( $sql );
}

$service = new IARF_Messaging_Service();

// 1. An administrator who is not in a conversation gets the same not-found answer on every route.
$db = chat_admin_fresh_database();
chat_admin_assert( chat_admin_error_is( $service->get_single_thread( 7, 9 ), 'not_found', 404 ), 'an administrator outside a conversation cannot read it' );
chat_admin_assert( chat_admin_error_is( $service->mark_thread_read( 7, 9 ), 'not_found', 404 ), 'an administrator outside a conversation cannot mark it read' );
chat_admin_assert( 2 === (int) chat_admin_value( $db, 'SELECT unread_count FROM wp_iarf_chat_participants WHERE thread_id = 7 AND user_id = 1' ), 'a refused read leaves the members\' unread counts alone' );
chat_admin_assert( chat_admin_error_is( $service->update_thread_subject( 7, 9, 'Renamed' ), 'not_found', 404 ), 'an administrator outside a conversation cannot rename it' );
chat_admin_assert( 'Private talk' === chat_admin_value( $db, 'SELECT subject FROM wp_iarf_chat_threads WHERE id = 7' ), 'a refused rename leaves the subject alone' );
chat_admin_assert( chat_admin_error_is( $service->delete_single_message( 12, 9 ), 'not_found', 404 ), 'an administrator outside a conversation cannot delete a message in it' );
chat_admin_assert( 1 === (int) chat_admin_value( $db, 'SELECT COUNT(*) FROM wp_iarf_chat_messages WHERE id = 12' ), 'a refused delete keeps the message' );
chat_admin_assert( chat_admin_error_is( $service->update_message_content_with_attachment( 12, 9, 'Edited' ), 'not_found', 404 ), 'an administrator outside a conversation cannot edit a message in it' );
chat_admin_assert( 'Private text' === chat_admin_value( $db, 'SELECT content FROM wp_iarf_chat_messages WHERE id = 12' ), 'a refused edit keeps the text' );
chat_admin_assert( chat_admin_error_is( $service->toggle_message_like( 12, 9 ), 'not_found', 404 ), 'an administrator outside a conversation cannot react to a message in it' );
chat_admin_assert( chat_admin_error_is( $service->send_message_custom( 9, [ 'id' => 7, 'message' => 'Hello' ] ), 'not_found', 404 ), 'an administrator outside a conversation cannot post in it' );
chat_admin_assert( 3 === (int) chat_admin_value( $db, 'SELECT COUNT(*) FROM wp_iarf_chat_messages WHERE thread_id = 7' ), 'a refused post adds no message' );
chat_admin_assert( chat_admin_error_is( $service->delete_thread( 7, 9 ), 'not_found', 404 ), 'an administrator outside a conversation cannot delete it for themselves either' );
chat_admin_assert( 2 === (int) chat_admin_value( $db, 'SELECT COUNT(*) FROM wp_iarf_chat_participants WHERE thread_id = 7 AND is_deleted = 0' ), 'a refused delete changes no participant row' );
chat_admin_assert( ! iarf_chat_user_can_access_thread( 9, 7 ), 'the access rule refuses an administrator outside the conversation' );
chat_admin_assert( false === iarf_chat_admin_may_open_reported_thread( 9, 7 ), 'the reported-conversation place returns false' );

// 2. Anyone else who is not in it, and a conversation that does not exist, get the identical answer.
$db = chat_admin_fresh_database();
$outsider = $service->get_single_thread( 7, 3 );
$administrator = $service->get_single_thread( 7, 9 );
$missing = $service->get_single_thread( 99, 9 );
chat_admin_assert( chat_admin_error_is( $outsider, 'not_found', 404 ), 'a member outside the conversation gets not found' );
chat_admin_assert( $outsider->get_error_message() === $administrator->get_error_message() && $administrator->get_error_message() === $missing->get_error_message(), 'a member, an administrator and a missing conversation read the same' );
$outsider_delete = $service->delete_single_message( 12, 3 );
$missing_delete = $service->delete_single_message( 999, 3 );
chat_admin_assert( chat_admin_error_is( $outsider_delete, 'not_found', 404 ) && chat_admin_error_is( $missing_delete, 'not_found', 404 ), 'a message outside the member\'s reach and a missing message get the same not found' );

// 3. Inside a conversation, an administrator keeps moderation, as any participant has it in the rule.
$db = chat_admin_fresh_database();
$result = $service->update_message_content_with_attachment( 20, 9, 'Moderated' );
chat_admin_assert( ! is_wp_error( $result ), 'an administrator who takes part in a conversation may edit a member\'s message: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ' ' . $result->get_error_message() : '' ) );
chat_admin_assert( 'Moderated' === chat_admin_value( $db, 'SELECT content FROM wp_iarf_chat_messages WHERE id = 20' ), 'the edit is saved' );
$result = $service->delete_single_message( 20, 9 );
chat_admin_assert( ! is_wp_error( $result ), 'an administrator who takes part in a conversation may delete a member\'s message in it' );
chat_admin_assert( 0 === (int) chat_admin_value( $db, 'SELECT COUNT(*) FROM wp_iarf_chat_messages WHERE id = 20' ), 'the deletion is saved' );
chat_admin_assert( chat_admin_error_is( $service->delete_single_message( 13, 1 ), 'forbidden', 403 ), 'a member who takes part but is not an administrator still cannot delete another member\'s message' );
chat_admin_assert( 1 === (int) chat_admin_value( $db, 'SELECT COUNT(*) FROM wp_iarf_chat_messages WHERE id = 13' ), 'that refused delete keeps the message' );

// 4. A member who left a conversation keeps the right to delete their own message, as before.
$db = chat_admin_fresh_database();
$result = $service->delete_single_message( 30, 4 );
chat_admin_assert( ! is_wp_error( $result ), 'a member who left a conversation can still delete their own message' );

// 5. Media: a chat attachment opens only for those in its conversation, not for an administrator outside it.
$chat_attachment = [ 'id' => 1, 'owner_user_id' => 1, 'state' => 'ready' ];
$chat_reference = [
    'reference_type' => 'chat_thread',
    'reference_id' => 7,
    'reference_sub_id' => 12,
    'role' => 'message_attachment',
    'visibility' => 'chat_private',
    'owner_user_id' => 1,
    'group_id' => 0,
];
chat_admin_assert( ! IARF_Media_Access_Policy::can_view_object( $chat_attachment, [ $chat_reference ], 9 ), 'an administrator outside the conversation cannot open its attachment' );
// The one exception is a file that was reported, for as long as IARF_Report_Handlers says so (reports_test.php tests that rule).
final class IARF_Report_Handlers {
    public static array $asked = [];
    public static function may_open_reported_file( int $user_id, int $message_id ): bool {
        self::$asked[] = [ $user_id, $message_id ];
        return 9 === $user_id && 77 === $message_id;
    }
}
chat_admin_assert( ! IARF_Media_Access_Policy::can_view_object( $chat_attachment, [ $chat_reference ], 9 ), 'nor while another message is the one that was reported' );
chat_admin_assert( [ 9, (int) $chat_reference['reference_sub_id'] ] === end( IARF_Report_Handlers::$asked ), 'the report rule is asked about the very message the file belongs to' );
chat_admin_assert( IARF_Media_Access_Policy::can_view_object( $chat_attachment, [ [ 'reference_sub_id' => 77 ] + $chat_reference ], 9 ), 'an administrator can open the file of a reported message' );
chat_admin_assert( ! IARF_Media_Access_Policy::can_view_object( $chat_attachment, [ $chat_reference ], 3 ), 'a member outside the conversation cannot open its attachment' );
chat_admin_assert( IARF_Media_Access_Policy::can_view_object( $chat_attachment, [ $chat_reference ], 2 ), 'a participant can open the attachment' );
chat_admin_assert( IARF_Media_Access_Policy::can_view_object( [ 'id' => 2, 'owner_user_id' => 1, 'state' => 'ready' ], [], 9 ), 'an administrator keeps access to protected media that is not a chat attachment' );

// 6. The live connection: the same rule, decided by the policy kernel.
$participants = [ 7 => [ 1, 2 ], 8 => [ 1, 9 ] ];
$adapter = new IARF_Socket_Policy_Adapter(
    new IARF_Policy_Kernel(),
    static fn( int $user_id ): string => 'approved',
    static fn( int $user_id ): array => 9 === $user_id ? [ 'manage_options' ] : [],
    static function ( int $thread_id ) use ( $participants ): array {
        return [
            'exists' => isset( $participants[ $thread_id ] ),
            'participants' => $participants[ $thread_id ] ?? [],
        ];
    }
);
chat_admin_assert( ! $adapter->authorize_thread( 9, 7 )->is_allowed(), 'an administrator outside the conversation may not join it on the live connection' );
chat_admin_assert( ! $adapter->authorize_thread( 3, 7 )->is_allowed(), 'a member outside the conversation may not join it on the live connection' );
chat_admin_assert( $adapter->authorize_thread( 1, 7 )->is_allowed(), 'a participant may join the conversation on the live connection' );
$inside = $adapter->authorize_thread( 9, 8 );
chat_admin_assert( $inside->is_allowed() && 'thread_participant' === $inside->reason(), 'an administrator who takes part may join on the live connection' );

echo 'Chat administrator access tests passed (' . (int) $GLOBALS['chat_admin_passes'] . " assertions).\n";
