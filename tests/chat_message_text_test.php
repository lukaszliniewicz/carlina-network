<?php

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
/**
 * What a member types is stored as markup. The conversation list, the socket
 * notice, the system messages and the edit path must show the same text the
 * member typed, decoded once. Loads the real messaging service over small
 * WordPress stubs and a fake $wpdb.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function apply_filters( string $hook, $value ) { return $value; }
function add_filter( string $hook, $callback, int $priority = 10 ): bool { return true; }
function remove_filter( string $hook, $callback, int $priority = 10 ): bool { return true; }
function current_time( string $type, $gmt = false ): string { return '2026-12-25 10:00:00'; }
function wp_kses_post( $content ): string { return (string) $content; }
function user_can( int $user_id, string $capability ): bool { return 9 === $user_id && 'manage_options' === $capability; }
// The participant rule of inc/chat-core.php, which this test does not load. An administrator who is not
// in the conversation is refused by that rule (see chat_admin_private_access_test.php).
function iarf_chat_user_can_access_thread( $user_id, $thread_id ): bool {
    global $wpdb;
    return (bool) $wpdb->get_var( $wpdb->prepare(
        "SELECT 1 FROM {$wpdb->prefix}iarf_chat_participants p INNER JOIN {$wpdb->prefix}iarf_chat_threads t ON t.id = p.thread_id WHERE p.thread_id = %d AND p.user_id = %d LIMIT 1",
        (int) $thread_id,
        (int) $user_id
    ) );
}
function get_userdata( int $user_id ) {
    return isset( $GLOBALS['chat_text_names'][ $user_id ] ) ? (object) [ 'ID' => $user_id, 'display_name' => $GLOBALS['chat_text_names'][ $user_id ] ] : false;
}
function bp_core_get_user_displayname( $user_id ): string { return $GLOBALS['chat_text_names'][ (int) $user_id ] ?? 'Member'; }
function iarf_publish_socket_event( string $type, array $data ): void { $GLOBALS['chat_text_events'][] = [ $type, $data ]; }
function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
    return trim( strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', $text ) ) );
}
function wp_trim_words( string $text, int $num_words = 55, ?string $more = null ): string {
    $more  = null === $more ? '&hellip;' : $more;
    $text  = trim( (string) preg_replace( '/[\n\r\t ]+/', ' ', $text ), ' ' );
    $words = explode( ' ', $text, $num_words + 1 );
    if ( count( $words ) > $num_words ) {
        array_pop( $words );
        return implode( ' ', $words ) . $more;
    }
    return implode( ' ', $words );
}

final class Chat_Text_WPDB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $threads = [];
    public array $participants = [];
    public array $messages = [];
    public array $writes = [];

    public function prepare( string $query, ...$args ): string {
        $queue = $args;
        return (string) preg_replace_callback( '/%[ds]/', static function ( array $match ) use ( &$queue ): string {
            $value = array_shift( $queue );
            return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, $query );
    }

    public function get_row( string $sql ) {
        if ( preg_match( '/FROM \S*iarf_chat_threads WHERE id = (\d+)/', $sql, $m ) ) {
            return isset( $this->threads[ (int) $m[1] ] ) ? (object) $this->threads[ (int) $m[1] ] : null;
        }
        if ( preg_match( '/FROM \S*iarf_chat_messages WHERE id = (\d+)/', $sql, $m ) ) {
            return isset( $this->messages[ (int) $m[1] ] ) ? (object) $this->messages[ (int) $m[1] ] : null;
        }
        if ( preg_match( '/FROM \S*iarf_chat_messages WHERE thread_id = (\d+) ORDER BY created_at DESC LIMIT 1/', $sql, $m ) ) {
            $rows = array_values( array_filter( $this->messages, static fn( array $row ): bool => (int) $row['thread_id'] === (int) $m[1] ) );
            usort( $rows, static fn( array $a, array $b ): int => strcmp( $b['created_at'], $a['created_at'] ) );
            return isset( $rows[0] ) ? (object) $rows[0] : null;
        }
        return null;
    }

    public function get_var( string $sql ) {
        if ( preg_match( '/SELECT 1\s+FROM \S*iarf_chat_participants p\s+INNER JOIN \S*iarf_chat_threads t ON t\.id = p\.thread_id\s+WHERE p\.thread_id = (\d+) AND p\.user_id = (\d+)/s', $sql, $m ) ) {
            return in_array( (int) $m[2], $this->participants[ (int) $m[1] ] ?? [], true ) ? 1 : null;
        }
        if ( preg_match( '/SELECT 1 FROM \S*iarf_chat_participants WHERE thread_id = (\d+) AND user_id = (\d+)/', $sql, $m ) ) {
            return in_array( (int) $m[2], $this->participants[ (int) $m[1] ] ?? [], true ) ? 1 : null;
        }
        if ( preg_match( '/SELECT id FROM \S*iarf_chat_threads WHERE id = (\d+) FOR UPDATE/', $sql, $m ) ) {
            return isset( $this->threads[ (int) $m[1] ] ) ? (int) $m[1] : null;
        }
        return null;
    }

    public function get_col( string $sql ): array {
        if ( preg_match( '/SELECT user_id FROM \S*iarf_chat_participants WHERE thread_id = (\d+)/', $sql, $m ) ) {
            return array_map( 'strval', $this->participants[ (int) $m[1] ] ?? [] );
        }
        return [];
    }

    public function query( string $sql ) {
        $this->writes[] = [ 'query', $sql ];
        return 1;
    }

    public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
        $this->writes[] = [ 'update', $table, $data, $where ];
        if ( isset( $where['id'] ) && str_ends_with( $table, 'iarf_chat_messages' ) ) {
            $this->messages[ (int) $where['id'] ] = array_merge( $this->messages[ (int) $where['id'] ], $data );
        }
        if ( isset( $where['id'] ) && str_ends_with( $table, 'iarf_chat_threads' ) ) {
            $this->threads[ (int) $where['id'] ] = array_merge( $this->threads[ (int) $where['id'] ], $data );
        }
        return 1;
    }

    public function insert( string $table, array $data ) {
        $this->writes[] = [ 'insert', $table, $data ];
        if ( str_ends_with( $table, 'iarf_chat_messages' ) ) {
            $this->insert_id = max( array_keys( $this->messages ) ) + 1;
            $this->messages[ $this->insert_id ] = $data + [ 'id' => $this->insert_id ];
        }
        return 1;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$GLOBALS['chat_text_failures'] = [];
$GLOBALS['chat_text_checks']   = 0;

function chat_text_assert( bool $condition, string $message ): void {
    $GLOBALS['chat_text_checks']++;
    if ( ! $condition ) {
        $GLOBALS['chat_text_failures'][] = $message;
    }
}

function chat_text_decode( string $html ): string {
    return html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

function chat_text_fixture(): Chat_Text_WPDB {
    $db = new Chat_Text_WPDB();
    $db->threads[7]      = [ 'id' => 7, 'type' => 'group', 'subject' => 'Old name', 'last_message_preview' => '' ];
    $db->threads[8]      = [ 'id' => 8, 'type' => 'private', 'subject' => '', 'last_message_preview' => '' ];
    $db->participants[7] = [ 1, 2 ];
    $db->messages[11]    = [ 'id' => 11, 'thread_id' => 7, 'sender_id' => 2, 'type' => 'text', 'content' => 'Earlier', 'created_at' => '2026-12-25 09:00:00' ];
    $db->messages[12]    = [ 'id' => 12, 'thread_id' => 7, 'sender_id' => 1, 'type' => 'text', 'content' => 'Old text', 'created_at' => '2026-12-25 09:30:00' ];
    $GLOBALS['chat_text_names']  = [ 1 => 'Ann', 2 => 'Ann & <Bo>', 9 => 'Admin Bo' ];
    $GLOBALS['chat_text_events'] = [];
    return $db;
}

/** The last list preview the service wrote for a thread, as stored. */
function chat_text_list_column( Chat_Text_WPDB $db, int $thread_id ): ?string {
    $column = null;
    foreach ( $db->writes as $write ) {
        if ( 'update' === $write[0] && str_ends_with( $write[1], 'iarf_chat_threads' ) && isset( $write[3]['id'] ) && (int) $write[3]['id'] === $thread_id && array_key_exists( 'last_message_preview', $write[2] ) ) {
            $column = $write[2]['last_message_preview'];
        }
    }
    return $column;
}

// The list reads a notice as its sentence in the reader's language; any other column is shown as stored.
function chat_text_list_shown( ?string $column ): string {
    return IARF_Messaging_Notice::html( $column ) ?? (string) $column;
}

function chat_text_event( string $type ): ?array {
    foreach ( $GLOBALS['chat_text_events'] as [ $event_type, $data ] ) {
        if ( $event_type === $type ) {
            return $data;
        }
    }
    return null;
}

$service = new IARF_Messaging_Service();

// 1. The helpers: one decoded text, and the escaped form for the list column.
try {
    chat_text_assert( '<anna@example.org>' === IARF_Messaging_Service::message_preview_text( '&lt;anna@example.org&gt;' ), 'a typed <anna@example.org> reads back as that text' );
    chat_text_assert( '&lt;anna@example.org&gt;' === IARF_Messaging_Service::message_preview_html( '&lt;anna@example.org&gt;' ), 'the list column keeps the text escaped once' );
    chat_text_assert( '&amp;' === IARF_Messaging_Service::message_preview_text( '&amp;amp;' ), 'a typed &amp; is not decoded twice' );
    chat_text_assert( '&amp;amp;' === IARF_Messaging_Service::message_preview_html( '&amp;amp;' ), 'a typed &amp; is escaped exactly once in the column' );
    chat_text_assert( 'Sent an attachment' === IARF_Messaging_Service::message_preview_text( '<img src="x.jpg">' ), 'an image-only message reads as an attachment' );
    chat_text_assert( 'one two three four five six seven eight nine ten…' === IARF_Messaging_Service::message_preview_text( 'one two three four five six seven eight nine ten eleven' ), 'the cut keeps a real ellipsis, not an entity' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'the preview helpers run: ' . $error->getMessage() );
}

// 2. Editing the newest message: the list follows it, and open windows are told with ids only.
//    An edit never announces a message as new.
try {
    $db = chat_text_fixture();
    $GLOBALS['wpdb'] = $db;
    $result = $service->update_message_content_with_attachment( 12, 1, '&lt;anna@example.org&gt;' );
    chat_text_assert( ! is_wp_error( $result ), 'the author can edit her own message' );
    chat_text_assert( '&lt;anna@example.org&gt;' === ( $result['message']['raw'] ?? null ), 'the author gets the stored markup back from her edit, for the next edit' );
    chat_text_assert( '&lt;anna@example.org&gt;' === chat_text_list_column( $db, 7 ), 'the list shows the edited text, escaped once' );
    chat_text_assert( '<anna@example.org>' === chat_text_decode( (string) chat_text_list_column( $db, 7 ) ), 'the list decodes to what was typed' );
    $slashed = $service->update_message_content_with_attachment( 12, 1, 'C:\\Users\\Ann and \\o/' );
    chat_text_assert( 'C:\\Users\\Ann and \\o/' === ( $slashed['message']['rendered'] ?? null ), 'an edited message keeps its backslashes in the reply' );
    chat_text_assert( null === chat_text_event( 'new_message' ), 'an edit never publishes new_message' );
    $event = chat_text_event( 'message_updated' );
    chat_text_assert( null !== $event, 'an edit publishes message_updated so open windows refresh' );
    if ( null !== $event ) {
        $keys = array_keys( $event );
        sort( $keys );
        chat_text_assert( [ 'message_id', 'recipients', 'thread_id' ] === $keys, 'the event carries the ids and the members only' );
        chat_text_assert( 7 === (int) $event['thread_id'] && 12 === (int) $event['message_id'], 'the event names the thread and the edited message' );
        chat_text_assert( [ 1, 2 ] === array_map( 'intval', $event['recipients'] ), 'every member of the thread, the editor included, is a recipient' );
    }
} catch ( Throwable $error ) {
    chat_text_assert( false, 'an author edit runs: ' . $error->getMessage() );
}

// 3. An administrator who takes part in the conversation edits a member's message: the same ids-only
// event, and no notice. Only participation lets an administrator in (see chat_admin_private_access_test.php).
try {
    $db = chat_text_fixture();
    $db->participants[7][] = 9;
    $GLOBALS['wpdb'] = $db;
    $result = $service->update_message_content_with_attachment( 12, 9, 'Tom &amp; Jerry' );
    chat_text_assert( ! is_wp_error( $result ), 'an administrator can edit a member\'s message' );
    chat_text_assert( ! array_key_exists( 'raw', $result['message'] ), 'an administrator\'s edit of a member\'s message returns no stored markup' );
    chat_text_assert( null === chat_text_event( 'new_message' ), 'an administrator\'s edit never publishes new_message' );
    $event = chat_text_event( 'message_updated' );
    chat_text_assert( null !== $event && [ 1, 2, 9 ] === array_map( 'intval', $event['recipients'] ), 'the administrator\'s edit is announced to the thread\'s members, the administrator included' );
    chat_text_assert( 'Tom & Jerry' === chat_text_decode( (string) chat_text_list_column( $db, 7 ) ), 'the list shows the administrator\'s text' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'an administrator edit runs: ' . $error->getMessage() );
}

// 3b. An administrator outside the conversation is refused as not found, and nothing changes.
try {
    $db = chat_text_fixture();
    $GLOBALS['wpdb'] = $db;
    $result = $service->update_message_content_with_attachment( 12, 9, 'Tom &amp; Jerry' );
    chat_text_assert( is_wp_error( $result ) && 'not_found' === $result->get_error_code() && 404 === ( $result->get_error_data()['status'] ?? 0 ), 'an administrator outside the conversation is refused as not found' );
    chat_text_assert( null === chat_text_event( 'message_updated' ), 'a refused administrator edit announces nothing' );
    chat_text_assert( 'Old text' === $db->messages[12]['content'], 'a refused administrator edit leaves the text alone' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'a refused administrator edit runs: ' . $error->getMessage() );
}

// 3c. The notice that a member left names that member as its sender; it still cannot be rewritten or removed by them.
try {
    $db = chat_text_fixture();
    $db->messages[13] = [ 'id' => 13, 'thread_id' => 7, 'sender_id' => 1, 'type' => 'system', 'content' => 'A notice', 'created_at' => '2026-12-25 09:40:00' ];
    $GLOBALS['wpdb'] = $db;
    foreach ( [ 'edit' => $service->update_message_content_with_attachment( 13, 1, 'Never happened' ), 'removal' => $service->delete_single_message( 13, 1 ) ] as $what => $result ) {
        chat_text_assert( is_wp_error( $result ) && 'conversation_notice' === $result->get_error_code() && 403 === ( $result->get_error_data()['status'] ?? 0 ), "a notice refuses the {$what} by the member it names" );
    }
    chat_text_assert( 'A notice' === ( $db->messages[13]['content'] ?? null ), 'the notice stays as it was' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'a change to a notice runs: ' . $error->getMessage() );
}

// 3d. A member who has left the conversation cannot change the messages they wrote there; the text stays as it was.
try {
    $db = chat_text_fixture();
    $db->participants[7] = [ 2 ];
    $GLOBALS['wpdb'] = $db;
    $result = $service->update_message_content_with_attachment( 12, 1, 'Changed after leaving' );
    chat_text_assert( is_wp_error( $result ) && 'not_found' === $result->get_error_code() && 404 === ( $result->get_error_data()['status'] ?? 0 ), 'a member who has left refuses to edit their old message as not found' );
    chat_text_assert( 'Old text' === $db->messages[12]['content'], 'an edit refused after leaving leaves the text alone' );
    chat_text_assert( null === chat_text_event( 'message_updated' ), 'an edit refused after leaving announces nothing' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'an edit after leaving runs: ' . $error->getMessage() );
}

// 4. Renaming the conversation writes a system message that is markup, so the name and subject are escaped.
try {
    $db = chat_text_fixture();
    $GLOBALS['wpdb'] = $db;
    $result = $service->update_thread_subject( 7, 2, 'Tom & <Jerry>' );
    chat_text_assert( ! is_wp_error( $result ), 'a member can rename a conversation she is in' );
    $system = null;
    foreach ( $db->writes as $write ) {
        if ( 'insert' === $write[0] && 'system' === ( $write[2]['type'] ?? '' ) ) {
            $system = $write[2]['content'];
        }
    }
    chat_text_assert(
        [ 'kind' => 'subject_set', 'values' => [ 'actor' => 'Ann & <Bo>', 'subject' => 'Tom & <Jerry>' ] ] === IARF_Messaging_Notice::decode( $system ),
        'the system message stores its kind and its values as typed'
    );
    $plain = 'Ann & <Bo> named the conversation "Tom & <Jerry>"';
    chat_text_assert( $plain === chat_text_decode( chat_text_list_shown( chat_text_list_column( $db, 7 ) ) ), 'the list shows the system message as the same text' );
    $event = chat_text_event( 'new_message' );
    chat_text_assert( null !== $event && $plain === $event['preview'], 'the notice carries the decoded system text' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'a rename runs: ' . $error->getMessage() );
}

// 5. The shared refresh after a delete: an empty thread says so.
try {
    $db = chat_text_fixture();
    $GLOBALS['wpdb'] = $db;
    $service->refresh_thread_preview( 8 );
    chat_text_assert( 'No messages' === chat_text_list_shown( chat_text_list_column( $db, 8 ) ), 'an empty thread shows No messages' );
    $service->refresh_thread_preview( 7 );
    chat_text_assert( 'Old text' === chat_text_decode( (string) chat_text_list_column( $db, 7 ) ), 'the refresh takes the newest message' );
} catch ( Throwable $error ) {
    chat_text_assert( false, 'the shared refresh runs: ' . $error->getMessage() );
}

if ( ! empty( $GLOBALS['chat_text_failures'] ) ) {
    foreach ( $GLOBALS['chat_text_failures'] as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}

echo "Chat message text checks passed ({$GLOBALS['chat_text_checks']} assertions).\n";
