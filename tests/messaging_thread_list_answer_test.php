<?php

declare(strict_types=1);

// The conversation list the server answers, produced by the real service from canned rows. The same
// answer is kept as a fixture for frontend/tests/thread-item-server-answer.test.mjs, which renders it
// with ThreadItem, so the screen is tested with what the server really sends. Run with
// IARF_WRITE_THREAD_FIXTURE=1 to rewrite the fixture after an intended change.

date_default_timezone_set( 'UTC' );
define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function __( $text, $domain = 'default' ) {
    return (string) $text;
}

function rest_ensure_response( $data ) {
    return $data;
}

function get_avatar_url( $user_id, $args = [] ): string {
    return 'https://example.test/avatar/' . (int) $user_id;
}

// The member who asks for the list is 7; the other participants are named here.
function get_userdata( int $user_id ): object|false {
    $names = [ 3 => 'Bo', 5 => 'Ann' ];
    return isset( $names[ $user_id ] ) ? (object) [ 'ID' => $user_id, 'display_name' => $names[ $user_id ], 'user_email' => '' ] : false;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

final class ThreadListAnswerDb {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $last_error = '';
    /** @var list<object> */
    public array $threads = [];
    /** @var array<int, int> conversation => the other participant */
    public array $other_participant = [];

    public function prepare( string $sql, ...$args ): string {
        $values = array_map( static fn( $arg ): string|int => is_int( $arg ) ? $arg : "'" . addslashes( (string) $arg ) . "'", $args );
        return vsprintf( $sql, $values );
    }

    public function get_results( string $sql ): array {
        if ( str_contains( $sql, 'FROM wp_iarf_chat_participants WHERE thread_id IN' ) ) {
            $rows = [];
            foreach ( $this->other_participant as $thread_id => $user_id ) {
                $rows[] = (object) [ 'thread_id' => $thread_id, 'user_id' => 7 ];
                $rows[] = (object) [ 'thread_id' => $thread_id, 'user_id' => $user_id ];
            }
            return $rows;
        }
        return str_contains( $sql, 'FROM wp_iarf_chat_threads t' ) ? $this->threads : [];
    }

    public function get_col( string $sql ): array {
        return [];
    }

    public function get_var( string $sql ): mixed {
        return null;
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function query( string $sql ): int {
        return 0;
    }
}

function thread_list_answer_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Thread list answer test failed: {$message}\n" );
        exit( 1 );
    }
}

$db = new ThreadListAnswerDb();
$thread = static fn( int $id, string $type, string $subject, string $updated, string $preview ): object => (object) [
    'id' => $id,
    'type' => $type,
    'subject' => $subject,
    'updated_at' => $updated,
    'last_message_preview' => $preview,
    'unread_count' => 0,
];
$db->threads = [
    $thread( 41, 'private', '', '2026-12-26 10:04:00', IARF_Messaging_Notice::encode( 'departure', [ 'actor' => 'Ann' ] ) ),
    $thread( 40, 'group', 'Team & more', '2026-12-26 10:03:00', IARF_Messaging_Notice::encode( 'subject_set', [ 'actor' => 'Bo', 'subject' => 'Team & more' ] ) ),
    $thread( 39, 'private', '', '2026-12-26 10:02:00', IARF_Messaging_Notice::encode( 'attachment' ) ),
    $thread( 38, 'private', '', '2026-12-26 10:01:00', 'Lunch &amp; tea?' ),
    $thread( 37, 'private', '', '2026-12-26 10:00:00', 'Ann left the conversation' ),
];
$db->other_participant = [ 41 => 5, 40 => 3, 39 => 3, 38 => 5, 37 => 3 ];
$GLOBALS['wpdb'] = $db;

$answer = ( new IARF_Messaging_Service() )->get_all_threads( 7 );
thread_list_answer_assert( is_array( $answer ) && 5 === count( $answer ), 'the list answers every conversation' );
thread_list_answer_assert( 'Bo' === $answer[1]->recipients[0]['name'] ?? '', 'the list names the other member of each conversation' );

$json = json_encode( $answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";

$by_id = [];
foreach ( $answer as $row ) {
    $by_id[ (int) $row->id ] = $row;
}
foreach ( [ 41, 40, 39 ] as $notice_id ) {
    thread_list_answer_assert( $by_id[ $notice_id ]->last_message_preview === $by_id[ $notice_id ]->excerpt, "conversation {$notice_id} sends the same sentence in both fields" );
}
thread_list_answer_assert( 'Ann left the conversation' === $by_id[41]->last_message_preview, 'a departure is sent as its sentence' );
thread_list_answer_assert( 'Bo named the conversation "Team &amp; more"' === $by_id[40]->last_message_preview, 'a rename is sent with its values escaped' );
thread_list_answer_assert( 'Sent an attachment' === $by_id[39]->last_message_preview, 'an attachment is sent as its sentence' );
thread_list_answer_assert( 'Lunch &amp; tea?' === $by_id[38]->last_message_preview, 'a member message keeps its stored escaped text' );
thread_list_answer_assert( 'Ann left the conversation' === $by_id[37]->last_message_preview, 'an English sentence stored before the change is shown as stored' );
thread_list_answer_assert( ! str_contains( $json, 'iarf-notice' ), 'no stored notice data leaves in the list' );
$fixture = dirname( __DIR__ ) . '/frontend/tests/fixtures/messaging-thread-list-answer.json';
if ( '1' === getenv( 'IARF_WRITE_THREAD_FIXTURE' ) ) {
    file_put_contents( $fixture, $json );
}
thread_list_answer_assert( is_file( $fixture ) && file_get_contents( $fixture ) === $json, 'the frontend fixture matches the server answer; regenerate it with IARF_WRITE_THREAD_FIXTURE=1' );

echo "Thread list answer checks passed.\n";
