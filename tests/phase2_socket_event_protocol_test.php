<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_filter( ...$arguments ): bool { return true; }
function add_action(): void {}
function get_option( $key, $default = false ) { return $default; }
function update_option(): bool { return true; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/chat-core.php';

function phase2_socket_event_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_socket_event_passes'] = ++$passes;
}

$secret = 'socket-event-secret-0123456789abcdef';
$event_id = '0123456789abcdef0123456789abcdef';
$serialized = iarf_build_socket_event_envelope(
    'message_deleted',
    [ 'thread_id' => 12, 'message_id' => 44, 'recipients' => [ 9, 7, 9 ] ],
    $secret,
    'socket-event-dev-current',
    1_780_000_000,
    $event_id
);
phase2_socket_event_assert( is_string( $serialized ), 'valid event produces an envelope' );
$envelope = json_decode( $serialized, true );
phase2_socket_event_assert( $envelope['schema'] === 'iarf.socket.envelope' && $envelope['version'] === 1, 'envelope is versioned' );
phase2_socket_event_assert( $envelope['key_id'] === 'socket-event-dev-current', 'envelope carries only the key identifier' );
$event = json_decode( $envelope['payload'], true );
phase2_socket_event_assert( $event['schema'] === 'iarf.socket.event' && $event['version'] === 1, 'event is versioned' );
phase2_socket_event_assert( $event['event_id'] === $event_id && $event['emitted_at'] === 1_780_000_000, 'event has replay and freshness claims' );
phase2_socket_event_assert( $event['recipients'] === [ 9, 7 ], 'recipient identifiers are bounded and deduplicated' );
phase2_socket_event_assert(
    hash_equals( 'v1=' . hash_hmac( 'sha256', $envelope['payload'], $secret ), $envelope['signature'] ),
    'signature authenticates the exact serialized payload'
);
$new_message_serialized = iarf_build_socket_event_envelope(
    'new_message',
    [
        'thread_id'   => 12,
        'sender_id'   => 7,
        'sender_name' => 'Sender',
        'preview'     => 'Sent an attachment',
        'message'     => [
            'id'             => 45,
            'thread_id'      => 12,
            'sender_id'      => 7,
            'message'        => [ 'rendered' => '' ],
            'date'           => '2026-09-05T20:00:00Z',
            'iarf_likes'     => [],
            'has_attachment' => true,
        ],
        'recipients'  => [ 7, 9 ],
    ],
    $secret,
    'socket-event-dev-current',
    1_780_000_000,
    '4123456789abcdef0123456789abcdef'
);
phase2_socket_event_assert( is_string( $new_message_serialized ), 'new-message events accept the URL-free attachment hint' );
$new_message_event = json_decode( json_decode( $new_message_serialized, true )['payload'], true );
phase2_socket_event_assert(
    $new_message_event['message']['has_attachment'] === true
    && ! isset( $new_message_event['message']['attachments'] )
    && ! str_contains( wp_json_encode( $new_message_event ), '/assets/' ),
    'new-message events carry only an attachment invalidation hint, never signed media URLs'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'new_message',
        [
            'thread_id'   => 12,
            'sender_id'   => 7,
            'sender_name' => 'Sender',
            'preview'     => 'Sent an attachment',
            'message'     => [
                'id'             => 45,
                'message'        => [ 'rendered' => '' ],
                'date'           => '2026-09-05T20:00:00Z',
                'iarf_likes'     => [],
                'has_attachment' => 'yes',
            ],
            'recipients'  => [ 7, 9 ],
        ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        '5123456789abcdef0123456789abcdef'
    ) ),
    'new-message attachment hints fail closed unless they are boolean'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'new_message',
        [
            'thread_id'   => 12,
            'sender_id'   => 7,
            'sender_name' => 'Sender',
            'preview'     => 'Sent an attachment',
            'message'     => [
                'id'             => 45,
                'message'        => [ 'rendered' => '' ],
                'date'           => '2026-09-05T20:00:00Z',
                'iarf_likes'     => [],
                'has_attachment' => null,
            ],
            'recipients'  => [ 7, 9 ],
        ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        '6123456789abcdef0123456789abcdef'
    ) ),
    'new-message attachment hints reject explicit null values'
);
$notification_serialized = iarf_build_socket_event_envelope(
    'notification_changed',
    [ 'user_id' => 42, 'notification_id' => 91, 'change' => 'created' ],
    $secret,
    'socket-event-dev-current',
    1_780_000_000,
    '1123456789abcdef0123456789abcdef'
);
phase2_socket_event_assert( is_string( $notification_serialized ), 'notification invalidations use the signed event protocol' );
$notification_event = json_decode( json_decode( $notification_serialized, true )['payload'], true );
phase2_socket_event_assert(
    $notification_event['user_id'] === 42
    && $notification_event['notification_id'] === 91
    && $notification_event['change'] === 'created'
    && ! isset( $notification_event['text'] ),
    'notification events carry identifiers and change state without presentation content'
);
$task_board_activity_serialized = iarf_build_socket_event_envelope(
    'task_board_activity_changed',
    [
        'activity_id' => 601,
        'group_id'    => 10,
        'change'      => 'task_completed',
        'promoted'    => true,
        'recipients'  => [ 8, 12, 8 ],
    ],
    $secret,
    'socket-event-dev-current',
    1_780_000_000,
    '3123456789abcdef0123456789abcdef'
);
phase2_socket_event_assert( is_string( $task_board_activity_serialized ), 'task-board activity invalidations use the signed event protocol' );
$task_board_activity_event = json_decode( json_decode( $task_board_activity_serialized, true )['payload'], true );
phase2_socket_event_assert(
    $task_board_activity_event['activity_id'] === 601
    && $task_board_activity_event['group_id'] === 10
    && $task_board_activity_event['change'] === 'task_completed'
    && $task_board_activity_event['promoted'] === true
    && $task_board_activity_event['recipients'] === [ 8, 12 ]
    && ! isset( $task_board_activity_event['task_id'] )
    && ! isset( $task_board_activity_event['task'] )
    && ! isset( $task_board_activity_event['content'] ),
    'task-board activity events carry only scoped board identifiers and lifecycle state'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'task_board_activity_changed',
        [
            'activity_id' => 601,
            'group_id'    => 0,
            'change'      => 'task_completed',
            'promoted'    => true,
            'recipients'  => [ 8 ],
        ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'invalid task-board activity group targets fail closed'
);

phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'notification_changed',
        [ 'user_id' => 42, 'notification_id' => -1, 'change' => 'created' ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'invalid notification identifiers fail closed'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'unknown',
        [],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'unknown event types fail closed'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'thread_access_revoked',
        [ 'thread_id' => 12, 'user_id' => 0 ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'invalid revocation targets fail closed'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'message_deleted',
        [ 'thread_id' => 12, 'message_id' => 44, 'recipients' => range( 1, 1001 ) ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'oversized recipient sets fail closed'
);

$update_serialized = iarf_build_socket_event_envelope(
    'message_updated',
    [ 'thread_id' => 12, 'message_id' => 44, 'recipients' => [ 9, 7, 9 ] ],
    $secret,
    'socket-event-dev-current',
    1_780_000_000,
    $event_id
);
phase2_socket_event_assert( is_string( $update_serialized ), 'a message update produces an envelope' );
$update = is_string( $update_serialized )
    ? json_decode( json_decode( $update_serialized, true )['payload'], true )
    : [];
$update_keys = array_keys( $update );
sort( $update_keys );
phase2_socket_event_assert(
    $update_keys === [ 'emitted_at', 'event_id', 'message_id', 'recipients', 'schema', 'thread_id', 'type', 'version' ]
        && $update['type'] === 'message_updated'
        && $update['recipients'] === [ 9, 7 ],
    'a message update carries the ids and the deduplicated members, and nothing else'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'message_updated',
        [ 'thread_id' => 12, 'message_id' => 44, 'recipients' => [ 9 ], 'preview' => 'Hello' ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'a message update with text fails closed'
);
phase2_socket_event_assert(
    is_wp_error( iarf_build_socket_event_envelope(
        'message_updated',
        [ 'thread_id' => 12, 'message_id' => 44 ],
        $secret,
        'socket-event-dev-current',
        1_780_000_000,
        $event_id
    ) ),
    'a message update without members fails closed'
);

echo 'Phase 2 socket event protocol tests passed (' . (int) $GLOBALS['phase2_socket_event_passes'] . " assertions).\n";

// A member who changes a switch tells the relay which member, and both states, and nothing else.
$presence_event_id = str_repeat( 'b', 32 );
$presence_event = iarf_build_socket_event_envelope(
    'presence_visibility_changed',
    [ 'user_id' => 7, 'shows_online' => false, 'sends_receipts' => true ],
    $secret,
    'socket-event-dev-current',
    1_780_000_000,
    $presence_event_id
);
phase2_socket_event_assert( is_string( $presence_event ), 'a switch change produces an envelope' );
$presence_event_body = json_decode( json_decode( $presence_event, true )['payload'], true );
phase2_socket_event_assert(
    ( $presence_event_body['type'] ?? '' ) === 'presence_visibility_changed'
        && ( $presence_event_body['user_id'] ?? null ) === 7
        && ( $presence_event_body['shows_online'] ?? null ) === false
        && ( $presence_event_body['sends_receipts'] ?? null ) === true,
    'the switch change carries the member and both new states'
);
foreach ( [
    [ 'user_id' => 7, 'shows_online' => 'no', 'sends_receipts' => true ],
    [ 'user_id' => 7, 'shows_online' => true, 'sends_receipts' => 1 ],
    [ 'user_id' => 0, 'shows_online' => true, 'sends_receipts' => true ],
    [ 'user_id' => 7, 'shows_online' => true, 'sends_receipts' => true, 'extra' => 1 ],
] as $bad_presence ) {
    phase2_socket_event_assert(
        is_wp_error( iarf_build_socket_event_envelope( 'presence_visibility_changed', $bad_presence, $secret, 'socket-event-dev-current', 1_780_000_000, $presence_event_id ) ),
        'a malformed switch change is refused: ' . wp_json_encode( $bad_presence )
    );
}
echo "Phase 2 presence envelope assertions passed.\n";
