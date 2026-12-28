<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN', 'example.org' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function get_userdata( $user_id ) {
    return $GLOBALS['phase2_mail_user_exists']
        ? (object) [ 'ID' => (int) $user_id, 'user_email' => 'member@example.test' ]
        : false;
}
function iarf_user_is_site_administrator( $user_id ): bool { return false; }
function iarf_user_is_approved( $user_id ): bool { return $GLOBALS['phase2_mail_user_approved']; }
function iarf_user_approval_error( $user_id ): WP_Error {
    return new WP_Error( 'account_pending_approval', 'The account is not approved.', [ 'status' => 403 ] );
}
function iarf_chat_user_can_access_thread( $user_id, $thread_id ): bool {
    $GLOBALS['phase2_mail_policy_calls'][] = [ (int) $user_id, (int) $thread_id ];
    return (int) $user_id === 42 && (int) $thread_id > 0 && $GLOBALS['phase2_mail_thread_access'];
}
function iarf_rate_limit_identity( ...$args ) { return false; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function wpautop( $value ): string { return '<p>' . str_replace( "\n\n", '</p><p>', (string) $value ) . '</p>'; }
function current_time( $type, $gmt = false ): string { return '2026-07-24 12:00:00'; }
function wp_strip_all_tags( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_trim_words( $value, $number ): string {
    return implode( ' ', array_slice( preg_split( '/\s+/', trim( (string) $value ) ), 0, (int) $number ) );
}
function iarf_chat_trigger_notifications( $thread_id, $message_id, $sender_id ): void {
    $GLOBALS['phase2_mail_notifications']++;
}
function iarf_publish_socket_event( $type, $payload ): void {
    $GLOBALS['phase2_mail_socket_events'][] = [ $type, $payload ];
}
function bp_core_get_user_displayname( $user_id ): string { return 'Member'; }
function iarf_security_audit_event( $event, $context ): void {
    $GLOBALS['phase2_mail_audit'][] = [ $event, $context ];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-email-reply-capability-store.php';

final class Phase2_Inbound_Memory_Repository implements IARF_Email_Reply_Capability_Repository {
    public array $rows = [];
    private int $next_id = 1;

    public function insert( array $row ) {
        $row['id'] = $this->next_id++;
        $this->rows[$row['id']] = $row;
        return $row['id'];
    }
    public function find_by_token_hash( string $token_hash ) {
        foreach ( $this->rows as $row ) if ( $row['token_hash'] === $token_hash ) return $row;
        return null;
    }
    public function claim_issued( int $id, string $source_hash, int $now ) {
        $row =& $this->rows[$id];
        if (
            $row['state'] !== 'issued'
            || $row['expires_at'] <= $now
            || ( $row['source_id_hash'] !== '' && $row['source_id_hash'] !== $source_hash )
        ) return false;
        $row['state'] = 'processing';
        $row['source_id_hash'] = $source_hash;
        $row['processing_at'] = $now;
        $row['updated_at'] = $now;
        $row['attempts']++;
        return true;
    }
    public function reclaim_processing( int $id, string $source_hash, int $now, int $lease_before ) {
        return false;
    }
    public function finish( int $id, string $source_hash, string $state, string $result_json, int $now ) {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' || $row['source_id_hash'] !== $source_hash ) return false;
        $row['state'] = $state;
        $row['result_json'] = $result_json;
        $row['processing_at'] = 0;
        $row['consumed_at'] = $now;
        $row['updated_at'] = $now;
        return true;
    }
    public function release( int $id, string $source_hash, int $now ) {
        $row =& $this->rows[$id];
        if ( $row['state'] !== 'processing' || $row['source_id_hash'] !== $source_hash ) return false;
        $row['state'] = 'issued';
        $row['processing_at'] = 0;
        return true;
    }
    public function expire( int $id, int $now ) { $this->rows[$id]['state'] = 'expired'; return true; }
    public function cleanup( int $before, int $limit ) { return 0; }
}

final class Phase2_Inbound_WPDB {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public array $messages = [];
    public array $commands = [];
    public bool $fail_next_insert = false;

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[ds]/', $replacement, $query, 1 );
        }
        return $query;
    }
    public function get_var( string $query ) {
        return str_contains( $query, 'iarf_chat_participants' ) && $GLOBALS['phase2_mail_thread_access'] ? '1' : null;
    }
    public function query( string $query ) {
        $this->commands[] = trim( $query );
        return 1;
    }
    public function insert( string $table, array $data ) {
        if ( $this->fail_next_insert ) {
            $this->fail_next_insert = false;
            return false;
        }
        $this->insert_id++;
        $this->messages[$this->insert_id] = $data;
        return 1;
    }
    public function update( string $table, array $data, array $where ) { return 1; }
    public function get_col( string $query ): array { return [ 42, 43 ]; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

function phase2_inbound_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_inbound_passes'] = ++$passes;
}

$GLOBALS['phase2_mail_user_exists'] = true;
$GLOBALS['phase2_mail_user_approved'] = true;
$GLOBALS['phase2_mail_thread_access'] = true;
$GLOBALS['phase2_mail_policy_calls'] = [];
$GLOBALS['phase2_mail_notifications'] = 0;
$GLOBALS['phase2_mail_socket_events'] = [];
$GLOBALS['phase2_mail_audit'] = [];
$GLOBALS['wpdb'] = new Phase2_Inbound_WPDB();
$repository = new Phase2_Inbound_Memory_Repository();
$counter = 0;
$store = new IARF_Email_Reply_Capability_Store(
    $repository,
    static fn(): int => 1_780_000_000,
    static function( int $bytes ) use ( &$counter ): string {
        return str_repeat( chr( ++$counter ), $bytes );
    }
);
$GLOBALS['iarf_email_reply_capability_store'] = $store;
$service = new IARF_Messaging_Service();
$source_a = 'email:' . str_repeat( 'a', 64 );
$source_b = 'email:' . str_repeat( 'b', 64 );

$token = $store->issue( 42, 'message', 17, DAY_IN_SECONDS, 'member@example.test' );
$result = $service->handle_inbound_python_reply(
    "reply+{$token}@example.org",
    '<script>alert(1)</script>Hello',
    $source_a,
    'member@example.test',
    [ 'content_format' => 'plain', 'parser_version' => 'mailbox-v2' ]
);
phase2_inbound_assert( ! is_wp_error( $result ) && $result['success'] === true, 'a valid capability creates the bound message' );
phase2_inbound_assert( $GLOBALS['phase2_mail_policy_calls'] === [ [ 42, 17 ] ], 'reply permission uses the capability actor and thread' );
phase2_inbound_assert( count( $GLOBALS['wpdb']->messages ) === 1, 'exactly one message mutation is committed' );
phase2_inbound_assert(
    ! str_contains( reset( $GLOBALS['wpdb']->messages )['content'], '<script>' ),
    'plain email text is escaped before HTML rendering'
);
phase2_inbound_assert(
    in_array( 'START TRANSACTION', $GLOBALS['wpdb']->commands, true )
        && in_array( 'COMMIT', $GLOBALS['wpdb']->commands, true ),
    'the domain mutation and capability completion share a database transaction'
);
phase2_inbound_assert( $GLOBALS['phase2_mail_notifications'] === 1, 'notifications run once after commit' );
phase2_inbound_assert( count( $GLOBALS['phase2_mail_socket_events'] ) === 1, 'a committed email reply reaches connected thread participants' );
phase2_inbound_assert(
    ( $GLOBALS['phase2_mail_audit'][0][1]['parser_version'] ?? '' ) === 'mailbox-v2',
    'the parser version is retained in the inbound audit event'
);

$retry = $service->handle_inbound_python_reply(
    "reply+{$token}@example.org",
    'Changed retry body',
    $source_a,
    'member@example.test'
);
phase2_inbound_assert( $retry === $result, 'same-source retry receives the stored idempotent result' );
phase2_inbound_assert(
    count( $GLOBALS['wpdb']->messages ) === 1 && $GLOBALS['phase2_mail_notifications'] === 1,
    'an idempotent retry performs no duplicate domain or notification work'
);
$different_source = $service->handle_inbound_python_reply(
    "reply+{$token}@example.org",
    'A second reply',
    $source_b,
    'member@example.test'
);
phase2_inbound_assert(
    is_wp_error( $different_source ) && $different_source->get_error_code() === 'inbound_reply_token_used',
    'another mailbox message cannot reuse a consumed address'
);

$removed_token = $store->issue( 42, 'message', 18, DAY_IN_SECONDS, 'member@example.test' );
$GLOBALS['phase2_mail_thread_access'] = false;
$removed = $service->handle_inbound_python_reply(
    "reply+{$removed_token}@example.org",
    'No longer allowed',
    $source_b,
    'member@example.test'
);
phase2_inbound_assert(
    is_wp_error( $removed ) && $removed->get_error_code() === 'forbidden',
    'thread membership is re-evaluated at delivery time'
);
$removed_retry = $store->claim( $removed_token, $source_b, 'member@example.test' );
phase2_inbound_assert(
    is_wp_error( $removed_retry ) && $removed_retry->get_error_code() === 'forbidden',
    'changed-membership denial is stored as a terminal idempotent result'
);

$GLOBALS['phase2_mail_thread_access'] = true;
$transient_token = $store->issue( 42, 'message', 19, DAY_IN_SECONDS, 'member@example.test' );
$GLOBALS['wpdb']->fail_next_insert = true;
$failed = $service->handle_inbound_python_reply(
    "reply+{$transient_token}@example.org",
    'Retry me',
    $source_b,
    'member@example.test'
);
phase2_inbound_assert(
    is_wp_error( $failed ) && $failed->get_error_code() === 'inbound_reply_failed',
    'a transient domain failure returns a retryable server error'
);
$retried = $service->handle_inbound_python_reply(
    "reply+{$transient_token}@example.org",
    'Retry me',
    $source_b,
    'member@example.test'
);
phase2_inbound_assert( ! is_wp_error( $retried ) && $retried['success'], 'the bound source can retry after rollback' );

$pending_token = $store->issue( 42, 'message', 20, DAY_IN_SECONDS, 'member@example.test' );
$GLOBALS['phase2_mail_user_approved'] = false;
$pending = $service->handle_inbound_python_reply(
    "reply+{$pending_token}@example.org",
    'Pending user',
    $source_a,
    'member@example.test'
);
phase2_inbound_assert(
    is_wp_error( $pending ) && $pending->get_error_code() === 'account_pending_approval',
    'approval is re-evaluated immediately before mutation'
);

// --- Replies to activity emails -------------------------------------------
//
// A reply to a group post, reply or mention email is posted in the group's
// thread, which is what the email's notice tells the member. The
// member's mail program sends the reply to the Reply-To as written, now
// named after the group; the handler takes the token from that address and
// posts under the post the email was about, never anywhere private.

define( 'ARRAY_A', 'ARRAY_A' );
function wp_cache_delete( $id, string $group ): bool { return true; }

final class BP_Activity_Activity {
    public int $id = 0;
    public string $type = '';
    public string $component = '';
    public int $item_id = 0;
    public int $user_id = 0;

    public function __construct( int $id ) {
        $row = $GLOBALS['phase2_activity_state']->rows[ $id ] ?? null;
        if ( ! is_array( $row ) ) return;
        $this->id = (int) $row['id'];
        $this->type = (string) $row['type'];
        $this->component = (string) $row['component'];
        $this->item_id = (int) $row['item_id'];
        $this->user_id = (int) ( $row['user_id'] ?? 0 );
    }
}
function buddypress(): object {
    return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}
function iarf_user_can_reply_to_activity( $parent, $user_id ): bool {
    $GLOBALS['phase2_activity_permission_calls'][] = [ (int) $parent->id, (int) $user_id ];
    return $GLOBALS['phase2_activity_can_reply'];
}
function bp_activity_new_comment( array $args ) {
    $id = 900 + count( $GLOBALS['phase2_activity_comments'] );
    $GLOBALS['phase2_activity_comments'][ $id ] = $args;
    return $id;
}
function bp_activity_update_meta( $id, $key, $value ): bool {
    $GLOBALS['phase2_activity_meta'][ (int) $id ][ $key ] = $value;
    return true;
}

require_once __DIR__ . '/fixtures/activity_mutation_database.php';

/** The shared activity SQL fixture, with the transaction commands the handler issues. */
final class Phase2_Activity_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $commands = [];

    public function __construct( private ActivityMutationDatabase $database ) {}
    public function prepare( string $query, ...$args ): string { return $this->database->prepare( $query, ...$args ); }
    public function get_var( string $query ) { return $this->forward( fn() => $this->database->get_var( $query ) ); }
    public function get_row( string $query, $format = null ) { return $this->forward( fn() => $this->database->get_row( $query, $format ) ); }
    public function get_results( string $query, $format = null ) { return $this->forward( fn() => $this->database->get_results( $query, $format ) ); }
    public function query( string $query ) {
        $this->commands[] = trim( $query );
        return 1;
    }
    private function forward( callable $read ) {
        $result = $read();
        $this->last_error = $this->database->last_error;
        return $result;
    }
}

$GLOBALS['phase2_activity_state'] = new ActivityMutationDatabaseState();
$GLOBALS['phase2_activity_state']->rows = [
    // A post in the Congress committee's group, and a reply under it.
    10 => [ 'id' => 10, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0, 'user_id' => 7 ],
    11 => [ 'id' => 11, 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 10, 'secondary_item_id' => 10, 'user_id' => 8 ],
];
$GLOBALS['phase2_activity_comments'] = [];
$GLOBALS['phase2_activity_meta'] = [];
$GLOBALS['phase2_activity_permission_calls'] = [];
$GLOBALS['phase2_activity_can_reply'] = true;
$GLOBALS['phase2_mail_user_approved'] = true;
$GLOBALS['wpdb'] = new Phase2_Activity_WPDB( new ActivityMutationDatabase( $GLOBALS['phase2_activity_state'], 301 ) );
$group_reply_to = static fn( string $token ): string => "Garden Committee (all 12 members) <reply+{$token}@example.org>";

// A reply to the group post email, sent to the named Reply-To.
$post_token = $store->issue( 42, 'activity', 10, DAY_IN_SECONDS, 'member@example.test' );
$posted = $service->handle_inbound_python_reply(
    $group_reply_to( $post_token ),
    "Please keep this between us: I am worried about the budget.",
    'email:' . str_repeat( 'c', 64 ),
    'member@example.test',
    [ 'content_format' => 'plain', 'parser_version' => 'mailbox-v2' ]
);
phase2_inbound_assert( ! is_wp_error( $posted ) && 'comment' === $posted['type'] && 900 === $posted['id'], 'a reply to the group post email, sent to the named Reply-To, is accepted' );
phase2_inbound_assert(
    $GLOBALS['phase2_activity_comments'][900] === [
        'content'     => '<p>Please keep this between us: I am worried about the budget.</p>',
        'user_id'     => 42,
        'activity_id' => 10,
        'parent_id'   => 10,
        'error_type'  => 'wp_error',
    ],
    'it is posted as a reply under the group post, as the member, where the whole group reads it'
);
phase2_inbound_assert( [ [ 10, 42 ] ] === $GLOBALS['phase2_activity_permission_calls'], 'the member\'s right to reply in the group is checked at delivery' );
phase2_inbound_assert( 'email' === ( $GLOBALS['phase2_activity_meta'][900]['source'] ?? '' ), 'the reply is marked as written by email' );
phase2_inbound_assert(
    [ 'START TRANSACTION', 'COMMIT' ] === $GLOBALS['wpdb']->commands,
    'the group reply and the capability completion commit together'
);

// A reply to a mention or reply email is bound to the reply it was about:
// it lands under that reply, in the same group thread.
$GLOBALS['wpdb']->commands = [];
$nested_token = $store->issue( 42, 'activity', 11, DAY_IN_SECONDS, 'member@example.test' );
$nested = $service->handle_inbound_python_reply(
    $group_reply_to( $nested_token ),
    'Agreed.',
    'email:' . str_repeat( 'd', 64 ),
    'member@example.test',
    [ 'content_format' => 'plain', 'parser_version' => 'mailbox-v2' ]
);
phase2_inbound_assert( ! is_wp_error( $nested ) && 901 === $nested['id'], 'a reply to a reply email is accepted' );
phase2_inbound_assert(
    10 === $GLOBALS['phase2_activity_comments'][901]['activity_id'] && 11 === $GLOBALS['phase2_activity_comments'][901]['parent_id'],
    'it is posted under the reply it answers, in the same group thread'
);

// A member who has left the group can no longer post there by email.
$GLOBALS['wpdb']->commands = [];
$left_token = $store->issue( 42, 'activity', 10, DAY_IN_SECONDS, 'member@example.test' );
$GLOBALS['phase2_activity_can_reply'] = false;
$left = $service->handle_inbound_python_reply(
    $group_reply_to( $left_token ),
    'Still here?',
    'email:' . str_repeat( 'e', 64 ),
    'member@example.test',
    [ 'content_format' => 'plain', 'parser_version' => 'mailbox-v2' ]
);
phase2_inbound_assert( is_wp_error( $left ) && 'forbidden' === $left->get_error_code(), 'a member who left the group is refused' );
phase2_inbound_assert( 2 === count( $GLOBALS['phase2_activity_comments'] ) && in_array( 'ROLLBACK', $GLOBALS['wpdb']->commands, true ), 'nothing is posted and the transaction rolls back' );

echo 'Phase 2 inbound-email service tests passed (' . (int) $GLOBALS['phase2_inbound_passes'] . " assertions).\n";
