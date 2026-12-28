<?php
/**
 * What a member reads of a conversation, message by message. The client shows "(edited)" when
 * is_edited is true. Loads the real messaging service over small WordPress stubs and a fake $wpdb
 * that answers the queries the thread read makes.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

// A small filter registry. BuddyPress registers stripslashes_deep on the message content filter
// (bp-messages-filters.php); the registry starts with that registration, as a site has it.
$GLOBALS['read_shape_filters'] = [];
function add_filter( string $hook, $callback, int $priority = 10 ): bool {
    $GLOBALS['read_shape_filters'][ $hook ][ $priority ][] = $callback;
    return true;
}
function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
    $found = false;
    foreach ( $GLOBALS['read_shape_filters'][ $hook ][ $priority ] ?? [] as $index => $registered ) {
        if ( $registered === $callback ) {
            unset( $GLOBALS['read_shape_filters'][ $hook ][ $priority ][ $index ] );
            $found = true;
        }
    }
    return $found;
}
function has_filter( string $hook, $callback ): bool {
    foreach ( $GLOBALS['read_shape_filters'][ $hook ] ?? [] as $callbacks ) {
        if ( in_array( $callback, $callbacks, true ) ) return true;
    }
    return false;
}
function apply_filters( string $hook, $value ) {
    $buckets = $GLOBALS['read_shape_filters'][ $hook ] ?? [];
    ksort( $buckets );
    foreach ( $buckets as $callbacks ) {
        foreach ( $callbacks as $callback ) {
            $value = $callback( $value );
        }
    }
    return $value;
}
function stripslashes_deep( $value ) {
    return is_array( $value ) ? array_map( 'stripslashes_deep', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
add_filter( 'bp_get_the_thread_message_content', 'stripslashes_deep' );
function current_time( string $type, $gmt = false ): string { return '2026-12-25 10:00:00'; }
function iarf_member_sends_read_receipts( int $user_id ): bool { return true; }
// The participant rule of inc/chat-core.php, which this test does not load: the member is in the conversation.
function iarf_chat_user_can_access_thread( $user_id, $thread_id ): bool { return true; }
function get_userdata( int $user_id ) {
    return (object) [ 'ID' => $user_id, 'display_name' => 'Member ' . $user_id, 'user_nicename' => 'member-' . $user_id ];
}
function get_avatar_url( int $user_id ): string { return 'https://example.test/avatar-' . $user_id . '.png'; }

final class Read_Shape_WPDB {
    public string $prefix = 'wp_';

    public function prepare( string $query, ...$args ): array {
        return [ $query, $args ];
    }

    public function get_results( $prepared ): array {
        [ $query, $args ] = $prepared;
        if ( str_contains( $query, 'FROM wp_iarf_chat_messages' ) ) {
            // The query orders the newest first; the service reverses the page to read it oldest first.
            $rows = $GLOBALS['read_shape_messages'];
            usort( $rows, static fn( array $a, array $b ): int => $b['id'] <=> $a['id'] );
            return array_map( static fn( array $row ): object => (object) $row, $rows );
        }
        return [];
    }

    public function get_row( $prepared ) {
        [ $query ] = $prepared;
        if ( str_contains( $query, 'SELECT sender_id, content, type FROM wp_iarf_chat_messages' ) ) {
            return (object) [ 'sender_id' => 5, 'content' => $GLOBALS['read_shape_push_content'], 'type' => 'text' ];
        }
        if ( str_contains( $query, 'SELECT subject, type' ) ) {
            return (object) [ 'subject' => 'Plans', 'type' => 'private' ];
        }
        return null;
    }

    public function get_var( $prepared ) {
        [ $query ] = $prepared;
        if ( str_contains( $query, 'SELECT content FROM wp_iarf_chat_messages' ) ) {
            return $GLOBALS['read_shape_push_content'];
        }
        if ( str_contains( $query, 'SELECT subject FROM wp_iarf_chat_threads' ) ) {
            return '';
        }
        return null;
    }

    public function get_col( $prepared ): array {
        [ $query ] = $prepared;
        return str_contains( $query, 'FROM wp_iarf_chat_participants' ) ? $GLOBALS['read_shape_recipients'] : [];
    }
}

$GLOBALS['wpdb'] = new Read_Shape_WPDB();

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$GLOBALS['read_shape_failures'] = [];
$GLOBALS['read_shape_checks']   = 0;

function read_shape_assert( bool $condition, string $message ): void {
    $GLOBALS['read_shape_checks']++;
    if ( ! $condition ) {
        $GLOBALS['read_shape_failures'][] = $message;
    }
}

$service = new IARF_Messaging_Service();

// 1. The stored flag reaches the reader as a boolean: an edited message is marked, an unedited one is not.
//    The database returns the column as a string, as wpdb does.
$GLOBALS['read_shape_messages'] = [
    [ 'id' => 31, 'thread_id' => 12, 'sender_id' => 7, 'type' => 'text', 'content' => 'Typed first', 'meta' => null, 'is_edited' => '1', 'created_at' => '2026-12-25 09:00:00' ],
    [ 'id' => 32, 'thread_id' => 12, 'sender_id' => 8, 'type' => 'text', 'content' => 'Answer', 'meta' => null, 'is_edited' => '0', 'created_at' => '2026-12-25 09:05:00' ],
];
$thread = $service->get_single_thread( 12, 7, 0, false );
$edited = $thread['messages'][0];
$plain  = $thread['messages'][1];
read_shape_assert( array_key_exists( 'is_edited', $edited ), 'the thread read names the edited flag on each message' );
read_shape_assert( true === ( $edited['is_edited'] ?? null ), 'an edited message reads as is_edited true' );
read_shape_assert( false === ( $plain['is_edited'] ?? null ), 'an unedited message reads as is_edited false' );

// 2. The author reads her own stored markup, so an edit starts from what was typed. Anyone else reads
//    the rendered text only.
$GLOBALS['read_shape_messages'] = [
    [ 'id' => 41, 'thread_id' => 12, 'sender_id' => 7, 'type' => 'text', 'content' => "Great news \u{1F389}\n\nSee you &amp; &lt;there&gt;", 'meta' => null, 'is_edited' => '0', 'created_at' => '2026-12-25 09:10:00' ],
    [ 'id' => 42, 'thread_id' => 12, 'sender_id' => 8, 'type' => 'text', 'content' => 'Thanks', 'meta' => null, 'is_edited' => '0', 'created_at' => '2026-12-25 09:11:00' ],
];
$author_view = $service->get_single_thread( 12, 7, 0, false )['messages'];
read_shape_assert( ( $author_view[0]['message']['raw'] ?? null ) === "Great news \u{1F389}\n\nSee you &amp; &lt;there&gt;", 'the author reads the stored markup of her own message' );
read_shape_assert( ! array_key_exists( 'raw', $author_view[1]['message'] ), 'a member does not read the stored markup of someone else\'s message' );
$member_view = $service->get_single_thread( 12, 8, 0, false )['messages'];
read_shape_assert( ! array_key_exists( 'raw', $member_view[0]['message'] ), 'another member reads the rendered text of the author\'s message only' );
read_shape_assert( ( $member_view[1]['message']['raw'] ?? null ) === 'Thanks', 'a member reads the stored markup of her own message' );

// 3. A backslash is text. The stored text is not slashed, so the reader keeps it, and BuddyPress's
//    slash filter is back in place once the message has been rendered.
$GLOBALS['read_shape_messages'] = [
    [ 'id' => 51, 'thread_id' => 12, 'sender_id' => 7, 'type' => 'text', 'content' => 'Open C:\\Users\\Ann and type \\o/', 'meta' => null, 'is_edited' => '0', 'created_at' => '2026-12-25 09:20:00' ],
];
$slashed = $service->get_single_thread( 12, 7, 0, false )['messages'][0]['message']['rendered'];
read_shape_assert( 'Open C:\\Users\\Ann and type \\o/' === $slashed, 'a backslash in a message reads back as typed' );
read_shape_assert( has_filter( 'bp_get_the_thread_message_content', 'stripslashes_deep' ), 'BuddyPress keeps its slash filter after a message is read' );

// 4. The push for a one-to-one message carries the text as typed, backslashes included. The handler
//    runs over the same stand-ins: an approved recipient, push on, and the message text shown.
function add_action( ...$args ): bool { return true; }
function __( string $text, string $domain = 'default' ): string { return $text; }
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
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function bp_core_get_user_displayname( $user_id ): string { return 'Member ' . $user_id; }
function iarf_user_is_approved( int $user_id ): bool { return true; }
function iarf_notification_channel_is_enabled( ...$args ): bool { return true; }
function iarf_member_shows_message_text( $user_id ): bool { return true; }
function iarf_notification_deliver_once( string $type, $source_id, $recipient_id, string $channel, callable $callback ): bool { return (bool) $callback(); }
function iarf_web_push_deliver( $user_id, array $payload ): array {
    $GLOBALS['read_shape_pushes'][] = $payload;
    return [ 'accepted' => [ 1 ], 'failed' => [] ];
}
function iarf_notification_schedule_retry( ...$args ): void {}
function iarf_notification_resolve_channel_preferences( $user_id, $group_id = 0, $context = '' ): array { return [ 'email_frequency' => 'immediate' ]; }
function iarf_notification_schedule_action( ...$args ): void {
    if ( 'iarf_async_chat_push' === ( $args[0] ?? '' ) ) $GLOBALS['read_shape_push_jobs'][] = $args[1];
}
$GLOBALS['read_shape_push_content'] = 'Open C:\\Users\\Ann and type \\o/';
$GLOBALS['read_shape_recipients']   = [ 8 ];
$GLOBALS['read_shape_pushes']       = [];
// The batch watchdog is queued by delivery.php, which this test does not load.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return true; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php';
iarf_chat_trigger_notifications( 12, 51, 7 );
foreach ( $GLOBALS['read_shape_push_jobs'] ?? [] as $push_args ) {
    iarf_process_chat_push( ...$push_args );
}
$push = $GLOBALS['read_shape_pushes'][0] ?? null;
read_shape_assert( null !== $push && 'Open C:\\Users\\Ann and type \\o/' === $push['body'], 'a push for a one-to-one message carries the text as typed' );

if ( ! empty( $GLOBALS['read_shape_failures'] ) ) {
    foreach ( $GLOBALS['read_shape_failures'] as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}

echo "Chat message read shape checks passed ({$GLOBALS['read_shape_checks']} assertions).\n";
