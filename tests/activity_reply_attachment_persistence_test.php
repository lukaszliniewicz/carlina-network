<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['activity_reply_attachment_events'] = [];
$GLOBALS['activity_reply_attachment_rows'] = [];
$GLOBALS['activity_reply_attachment_meta'] = [];
$GLOBALS['activity_reply_attachment_values'] = [];
$GLOBALS['activity_reply_attachment_raw_values'] = [];
$GLOBALS['activity_reply_attachment_next_id'] = 1000;
$GLOBALS['activity_reply_attachment_hooks'] = [];
$GLOBALS['activity_reply_attachment_post_allowed'] = true;
$GLOBALS['activity_reply_attachment_add_mode'] = 'normal';
$GLOBALS['activity_reply_attachment_add_attempts'] = 0;
$GLOBALS['activity_reply_attachment_mentions_result'] = true;
$GLOBALS['activity_reply_attachment_audience_result'] = null;
$GLOBALS['activity_reply_attachment_probe'] = null;
$GLOBALS['activity_reply_attachment_assertions'] = 0;

final class Activity_Reply_Attachment_WP_Error {
    public function __construct(
        private string $code,
        private string $message = '',
        private array $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class_alias( Activity_Reply_Attachment_WP_Error::class, 'WP_Error' );
}

#[AllowDynamicProperties]
final class BP_Activity_Activity {
    public int $id = 0;

    public function __construct( int $id ) {
        foreach ( $GLOBALS['activity_reply_attachment_rows'][ $id ] ?? [] as $key => $value ) {
            $this->{$key} = $value;
        }
    }

    public function save(): bool {
        $GLOBALS['activity_reply_attachment_rows'][ $this->id ] = get_object_vars( $this );
        return true;
    }
}

final class IARF_Request_Idempotency_Claim {}

final class IARF_Request_Idempotency_Store {
    public static function key_from_request( $request, array $params ): string {
        unset( $request, $params );
        return '';
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}
function wp_cache_delete( $id, string $group ): bool { unset( $id, $group ); return true; }

function activity_reply_attachment_assert( bool $condition, string $message ): void {
    $GLOBALS['activity_reply_attachment_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Activity reply attachment regression failed: {$message}\n" );
        exit( 1 );
    }
}

function activity_reply_attachment_reset( string $label ): void {
    $root_id = 10;
    $GLOBALS['activity_reply_attachment_events'] = [];
    $GLOBALS['activity_reply_attachment_rows'] = [
        $root_id => [
            'id'              => $root_id,
            'user_id'         => 7,
            'type'            => 'activity_update',
            'component'       => 'activity',
            'item_id'         => 0,
            'secondary_item_id' => 0,
            'content'         => 'Root activity',
            'action'          => 'Posted an update',
            'is_spam'         => 0,
        ],
    ];
    $GLOBALS['activity_reply_attachment_meta'] = [];
    $GLOBALS['activity_reply_attachment_values'] = [];
    $GLOBALS['activity_reply_attachment_raw_values'] = [];
    $GLOBALS['activity_reply_attachment_next_id'] = 1000;
    $GLOBALS['activity_reply_attachment_case'] = $label;
    $GLOBALS['activity_reply_attachment_hooks'] = [
        'bp_activity_posted_update|iarf_trigger_new_activity_from_bp|10' => true,
    ];
    $GLOBALS['activity_reply_attachment_post_allowed'] = true;
    $GLOBALS['activity_reply_attachment_add_mode'] = 'normal';
    $GLOBALS['activity_reply_attachment_add_attempts'] = 0;
    $GLOBALS['activity_reply_attachment_mentions_result'] = true;
    $GLOBALS['activity_reply_attachment_audience_result'] = null;
    $GLOBALS['activity_reply_attachment_probe'] = null;
}

function activity_reply_attachment_event( string $kind, int $activity_id = 0, array $extra = [] ): void {
    $GLOBALS['activity_reply_attachment_events'][] = array_merge(
        [
            'kind'        => $kind,
            'activity_id' => $activity_id,
            'case'        => $GLOBALS['activity_reply_attachment_case'] ?? '',
        ],
        $extra
    );
}

function activity_reply_attachment_hook_key( string $hook, string $callback, int $priority ): string {
    return $hook . '|' . $callback . '|' . $priority;
}

function add_action( string $hook, $callback = null, int $priority = 10, int $accepted_args = 1 ): void {
    unset( $accepted_args );
    $GLOBALS['activity_reply_attachment_hooks'][ activity_reply_attachment_hook_key( $hook, (string) $callback, $priority ) ] = true;
    if ( 'bp_activity_posted_update' === $hook && 'iarf_trigger_new_activity_from_bp' === $callback ) {
        activity_reply_attachment_event( 'hook_add' );
    }
}
function remove_action( string $hook, $callback = null, int $priority = 10 ): void {
    unset( $GLOBALS['activity_reply_attachment_hooks'][ activity_reply_attachment_hook_key( $hook, (string) $callback, $priority ) ] );
    if ( 'bp_activity_posted_update' === $hook && 'iarf_trigger_new_activity_from_bp' === $callback ) {
        activity_reply_attachment_event( 'hook_remove' );
    }
}
function add_filter( ...$args ): void { unset( $args ); }
function remove_filter( ...$args ): void { unset( $args ); }
function apply_filters( $hook, $value, ...$args ) { unset( $hook, $args ); return $value; }
function do_action( string $hook, ...$args ): void {
    if ( 'iarf_new_activity' === $hook ) {
        $activity_id = (int) ( $args[0] ?? 0 );
        activity_reply_attachment_event( 'new_activity', $activity_id );
        activity_reply_attachment_probe( 'effect_callback', $activity_id );
    }
}

function get_current_user_id(): int { return 42; }
function current_user_can( string $capability ): bool { unset( $capability ); return false; }
function is_super_admin(): bool { return false; }
function get_transient( string $key ) { unset( $key ); return false; }
function set_transient( string $key, $value, int $expiration ): bool { unset( $key, $value, $expiration ); return true; }
function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ) ?? '';
}
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value, int $flags = 0 ): string { return (string) json_encode( $value, $flags ); }
function wp_kses( $value, array $allowed_html ): string { unset( $allowed_html ); return (string) $value; }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ): string { return (string) $value; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
function bp_core_get_user_displayname( int $user_id ): string { return "Member {$user_id}"; }
function bp_core_get_userlink( int $user_id ): string { return '<a href="https://example.test/members/' . $user_id . '">Member ' . $user_id . '</a>'; }
function bp_get_group_url( object $group ): string { return 'https://example.test/groups/' . $group->slug . '/'; }
function current_time( string $type ): string { unset( $type ); return '2026-09-09 10:00:00'; }

function activity_reply_attachment_probe( string $phase, int $activity_id = 0 ): void {
    $probe = $GLOBALS['activity_reply_attachment_probe'] ?? null;
    if ( is_callable( $probe ) ) {
        $probe( $phase, $activity_id );
    }
}

final class WP_REST_Response {
    public function __construct( private array $data, public int $status = 200 ) {}
    public function get_data(): array { return $this->data; }
}

final class Activity_Reply_Attachment_Request implements ArrayAccess {
    public function __construct( int $id, private array $params ) { $this->params['id'] = $id; }
    public function get_json_params(): array { return $this->params; }
    public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
    public function offsetExists( $offset ): bool { return array_key_exists( $offset, $this->params ); }
    public function offsetGet( $offset ) { return $this->params[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

function buddypress(): object {
    return (object) [
        'activity' => (object) [
            'table_name'      => 'wp_bp_activity',
            'table_name_meta' => 'wp_bp_activity_meta',
        ],
    ];
}

function groups_get_group( array $args ): object {
    $group_id = (int) ( $args['group_id'] ?? 0 );
    return (object) [
        'id'     => $group_id,
        'name'   => 3 === $group_id ? 'Fixture group' : "Fixture group {$group_id}",
        'slug'   => 3 === $group_id ? 'fixture-group' : "fixture-group-{$group_id}",
        'status' => 'public',
    ];
}

function groups_get_groupmeta( int $group_id, string $key, bool $single = true ) {
    unset( $group_id, $key, $single );
    return [];
}

function iarf_user_can_post_to_group( int $user_id, int $group_id ): bool {
    unset( $user_id, $group_id );
    return (bool) $GLOBALS['activity_reply_attachment_post_allowed'];
}

function iarf_notification_validate_audience( $raw, int $actor_id, int $group_id, string $topic_title ) {
    activity_reply_attachment_event( 'audience_validate', 0, [
        'raw' => $raw,
        'actor_id' => $actor_id,
        'group_id' => $group_id,
        'topic_title' => $topic_title,
    ] );
    $result = $GLOBALS['activity_reply_attachment_audience_result'];
    return null !== $result ? $result : [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];
}

function iarf_notification_save_activity_audience( int $activity_id, array $audience, int $actor_id ): void {
    $GLOBALS['activity_reply_attachment_meta'][ $activity_id ]['iarf_notification_audience'] = $audience;
    activity_reply_attachment_event( 'audience_saved', $activity_id, [ 'audience' => $audience, 'actor_id' => $actor_id ] );
    activity_reply_attachment_probe( 'effect_callback', $activity_id );
}

function iarf_handle_mentions( BP_Activity_Activity $activity ): void {
    activity_reply_attachment_event( 'mentions', $activity->id );
    activity_reply_attachment_probe( 'effect_callback', $activity->id );
}

function get_post( int $attachment_id ): ?object {
    if ( ! in_array( $attachment_id, [ 701, 702 ], true ) ) return null;
    return (object) [ 'ID' => $attachment_id, 'post_type' => 'attachment', 'post_author' => 42 ];
}

function get_post_mime_type( int $attachment_id ): string {
    return [ 701 => 'application/pdf', 702 => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ][ $attachment_id ] ?? '';
}

function iarf_activity_allowed_mimes(): array { return [ 'pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ]; }

function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ) {
    unset( $single );
    return $GLOBALS['activity_reply_attachment_meta'][ $activity_id ][ $key ] ?? '';
}

function bp_activity_update_meta( int $activity_id, string $key, $value ): bool {
    $GLOBALS['activity_reply_attachment_meta'][ $activity_id ][ $key ] = $value;
    activity_reply_attachment_event( 'meta_update', $activity_id, [ 'key' => $key, 'value' => $value ] );
    if ( 'iarf_topic_title' === $key ) {
        activity_reply_attachment_probe( 'metadata_callback', $activity_id );
    }
    return true;
}

// Production stores the guest answer in the topic access core, which this test does not load.
function iarf_topic_access_remember_guest_answer( int $activity_id, bool $granted ): void {
    if ( $granted ) bp_activity_update_meta( $activity_id, '_iarf_grant_guest_access', 1 ); else bp_activity_delete_meta( $activity_id, '_iarf_grant_guest_access' );
}
function bp_activity_delete_meta( int $activity_id, string $key ): bool {
    unset( $GLOBALS['activity_reply_attachment_meta'][ $activity_id ][ $key ] );
    return true;
}

function iarf_get_activity_attachments( int $activity_id ): array {
    return $GLOBALS['activity_reply_attachment_values'][ $activity_id ] ?? [];
}

function iarf_set_activity_attachments( int $activity_id, array $attachment_ids, $raw_attachments = null ): void {
    $GLOBALS['activity_reply_attachment_values'][ $activity_id ] = array_values( $attachment_ids );
    $GLOBALS['activity_reply_attachment_raw_values'][ $activity_id ] = $raw_attachments;
    activity_reply_attachment_event(
        'attachments',
        $activity_id,
        [ 'attachment_ids' => array_values( $attachment_ids ) ]
    );
}

function bp_activity_new_comment( array $args ): int {
    $activity_id = ++$GLOBALS['activity_reply_attachment_next_id'];
    $root = $GLOBALS['activity_reply_attachment_rows'][ (int) $args['activity_id'] ] ?? [];
    $GLOBALS['activity_reply_attachment_rows'][ $activity_id ] = [
        'id'                => $activity_id,
        'user_id'           => (int) $args['user_id'],
        'type'              => 'activity_comment',
        'component'         => (string) ( $root['component'] ?? 'activity' ),
        'item_id'           => (int) $args['activity_id'],
        'secondary_item_id' => (int) $args['parent_id'],
        'content'           => (string) $args['content'],
        'action'            => 'Replied to an activity',
        'is_spam'           => 0,
    ];
    activity_reply_attachment_event( 'create', $activity_id );
    return $activity_id;
}

function bp_activity_add( array $args ): int {
    $GLOBALS['activity_reply_attachment_add_attempts']++;
    activity_reply_attachment_event( 'primary_add', 0, [
        'component' => (string) ( $args['component'] ?? '' ),
        'type' => (string) ( $args['type'] ?? '' ),
        'item_id' => (int) ( $args['item_id'] ?? 0 ),
    ] );
    activity_reply_attachment_probe( 'primary_add', 0 );
    if ( 'throw' === $GLOBALS['activity_reply_attachment_add_mode'] ) {
        throw new RuntimeException( 'Injected activity add failure.' );
    }
    if ( 'zero' === $GLOBALS['activity_reply_attachment_add_mode'] ) {
        return 0;
    }

    $activity_id = ++$GLOBALS['activity_reply_attachment_next_id'];
    $GLOBALS['activity_reply_attachment_rows'][ $activity_id ] = [
        'id'                => $activity_id,
        'user_id'           => (int) $args['user_id'],
        'type'              => (string) $args['type'],
        'component'         => (string) $args['component'],
        'item_id'           => (int) $args['item_id'],
        'secondary_item_id' => (int) ( $args['secondary_item_id'] ?? 0 ),
        'content'           => (string) $args['content'],
        'action'            => (string) ( $args['action'] ?? 'Posted an update' ),
        'is_spam'           => 0,
    ];
    activity_reply_attachment_event( 'create', $activity_id );
    return $activity_id;
}

function iarf_trigger_index_sync_for_activity( int $activity_id ): void {
    activity_reply_attachment_event( 'index', $activity_id );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-content-tools.php';
require_once __DIR__ . '/fixtures/activity_mutation_database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/class-activity-mutation-coordinator.php';

$trait_path = getenv( 'IARF_ACTIVITY_WRITE_TRAIT_PATH' );
if ( ! is_string( $trait_path ) || '' === $trait_path ) {
    $trait_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php';
}
activity_reply_attachment_assert( is_file( $trait_path ), 'the real activity write trait could not be located' );
require_once $trait_path;

$topic_trait_path = getenv( 'IARF_ACTIVITY_TOPIC_TRAIT_PATH' );
if ( ! is_string( $topic_trait_path ) || '' === $topic_trait_path ) {
    $topic_trait_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';
}
activity_reply_attachment_assert( is_file( $topic_trait_path ), 'the real activity topic endpoint trait could not be located' );
require_once $topic_trait_path;

final class Activity_Reply_Attachment_Harness {
    use IARF_Activity_Write_Operations_Trait;
    use IARF_Activity_Content_Tools_Trait;
    use IARF_Activity_Topic_Endpoints_Trait;

    private function mutation_coordinator(): IARF_Activity_Mutation_Coordinator {
        global $wpdb;
        $bp = buddypress();
        return new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
    }

    public function check_update_activity_permissions( $request ): bool {
        unset( $request );
        return true;
    }

    public function normalized_activity_request( $request ) {
        return IARF_Activity_Write_Contract::normalize( $request );
    }

    public function check_create_activity_permissions( $request ): bool {
        unset( $request );
        return true;
    }

    public function activity_notification_context( array $params ): array {
        $root = null;
        if ( 'activity_comment' === (string) ( $params['type'] ?? '' ) ) {
            $root = new BP_Activity_Activity( (int) $params['primary_item_id'] );
        }
        return [
            'root_activity' => $root,
            'group'         => null,
            'group_id'      => 0,
            'topic_title'   => '',
        ];
    }

    public function resolve_activity_theme( array $params, array $context ): array {
        unset( $params );
        return [
            'slug'        => null,
            'label'       => 'General',
            'description' => 'Fixture theme',
            'color'       => null,
            'scope'       => ( (int) ( $context['group_id'] ?? 0 ) > 0 ) ? 'group' : 'sitewide',
        ];
    }

    public function validate_activity_notification_policy( array $params, array $context, int $user_id ): array {
        unset( $context, $user_id );
        $requested = (string) ( $params['notification_mode'] ?? 'normal' );
        return [ 'requested' => $requested, 'resolved' => $requested ];
    }

    private function can_post_to_course_discussions( $tags, $user_id ): bool {
        $GLOBALS['activity_reply_attachment_course_checks'][] = [ 'tags' => $tags, 'user_id' => (int) $user_id ];
        return (bool) ( $GLOBALS['activity_reply_attachment_course_allowed'] ?? true );
    }

    public function validate_group_topic_mentions( $content, int $actor_id, int $group_id, $topic_title ) {
        unset( $content, $actor_id, $group_id, $topic_title );
        return $GLOBALS['activity_reply_attachment_mentions_result'];
    }

    public function activity_idempotency_replay( int $user_id, array $params ) {
        unset( $user_id, $params );
        return null;
    }

    public function begin_activity_idempotency( int $user_id, array $params ) {
        unset( $user_id, $params );
        return null;
    }

    public function apply_activity_notification_policy( int $activity_id, array $policy ): void {
        bp_activity_update_meta( $activity_id, '_iarf_notification_mode_requested', (string) ( $policy['requested'] ?? 'normal' ) );
    }

    public function save_activity_tags_meta( int $activity_id, $tags ): bool {
        bp_activity_update_meta( $activity_id, 'iarf_activity_tags', $tags );
        activity_reply_attachment_event( 'tags_saved', $activity_id, [ 'tags' => $tags ] );
        activity_reply_attachment_probe( 'metadata_callback', $activity_id );
        return true;
    }

    public function activity_write_response( int $activity_id, bool $idempotency_replay = false ): array {
        $activity = new BP_Activity_Activity( $activity_id );
        return [
            'success'            => true,
            'created'            => ! $idempotency_replay,
            'idempotency_replay' => $idempotency_replay,
            'id'                 => $activity_id,
            'type'               => (string) $activity->type,
            'iarf_attachments'   => iarf_get_activity_attachments( $activity_id ),
        ];
    }

    public function checkpoint_activity_idempotency( $claim, array $response ): bool {
        unset( $claim );
        $activity_id = (int) ( $response['id'] ?? 0 );
        activity_reply_attachment_event(
            'checkpoint',
            $activity_id,
            [ 'attachment_ids' => iarf_get_activity_attachments( $activity_id ), 'notification_subject' => bp_activity_get_meta( $activity_id, 'iarf_notification_subject' ) ]
        );
        return true;
    }

    public function complete_activity_idempotency( $claim, array $response ): bool {
        unset( $claim, $response );
        return true;
    }
}

$activity_reply_attachment_db_state = new ActivityMutationDatabaseState();
$activity_reply_attachment_db_state->bind( $GLOBALS['activity_reply_attachment_rows'], $GLOBALS['activity_reply_attachment_meta'] );
$wpdb = new ActivityMutationDatabase( $activity_reply_attachment_db_state, 101 );
$GLOBALS['wpdb'] = $wpdb;
$harness = new Activity_Reply_Attachment_Harness();

activity_reply_attachment_reset( 'comment-with-files' );
$comment_with_files = $harness->create_activity_custom( [
    'type'            => 'activity_comment',
    'content'         => 'Attached is the draft.',
    'notification_subject' => 'Draft for Friday’s meeting',
    'primary_item_id' => 10,
    'attachments'     => [
        [ 'attachment_id' => 701, 'name' => 'Draft PDF' ],
        [ 'id' => 702, 'name' => 'Meeting brief' ],
    ],
    'notification_mode' => 'normal',
] );
activity_reply_attachment_assert( is_array( $comment_with_files ), 'a text reply with valid owned files should succeed' );
$comment_id = (int) ( $comment_with_files['id'] ?? 0 );
activity_reply_attachment_assert( $comment_id > 0, 'the reply response must contain the created comment ID' );
activity_reply_attachment_assert(
    [ 701, 702 ] === ( $GLOBALS['activity_reply_attachment_values'][ $comment_id ] ?? null ),
    'the reply must persist both attachment IDs on its returned comment ID'
);
activity_reply_attachment_assert(
    [
        [ 'attachment_id' => 701, 'name' => 'Draft PDF' ],
        [ 'id' => 702, 'name' => 'Meeting brief' ],
    ] === ( $GLOBALS['activity_reply_attachment_raw_values'][ $comment_id ] ?? null ),
    'create must pass raw attachment names to the attachment setter'
);

$comment_events = array_values( array_filter(
    $GLOBALS['activity_reply_attachment_events'],
    static fn( array $event ): bool => (int) $event['activity_id'] === $comment_id
) );
$comment_kinds = array_column( $comment_events, 'kind' );
$attachment_position = array_search( 'attachments', $comment_kinds, true );
$checkpoint_position = array_search( 'checkpoint', $comment_kinds, true );
$new_activity_position = array_search( 'new_activity', $comment_kinds, true );
$index_position = array_search( 'index', $comment_kinds, true );
activity_reply_attachment_assert( false !== $attachment_position, 'the file-backed reply must save attachments' );
activity_reply_attachment_assert( false !== $checkpoint_position, 'the file-backed reply must checkpoint' );
activity_reply_attachment_assert(
    false !== $attachment_position && false !== $checkpoint_position && $attachment_position < $checkpoint_position,
    'reply attachments must be saved before the checkpoint'
);
activity_reply_attachment_assert(
    false !== $checkpoint_position && false !== $new_activity_position && $checkpoint_position < $new_activity_position,
    'the reply checkpoint must precede the iarf_new_activity effect'
);
activity_reply_attachment_assert(
    false !== $checkpoint_position && false !== $index_position && $checkpoint_position < $index_position,
    'the reply checkpoint must precede the index effect'
);
$checkpoint_event = $comment_events[ (int) $checkpoint_position ] ?? [];
activity_reply_attachment_assert(
    ($checkpoint_event['notification_subject'] ?? '') === 'Draft for Friday’s meeting',
    'the reply checkpoint must observe its persisted notification subject'
);
activity_reply_attachment_assert(
    [ 701, 702 ] === ( $checkpoint_event['attachment_ids'] ?? null ),
    'the reply checkpoint must observe both saved attachment IDs'
);

activity_reply_attachment_reset( 'comment-text-only' );
$text_only_comment = $harness->create_activity_custom( [
    'type'            => 'activity_comment',
    'content'         => 'Just a text reply.',
    'primary_item_id' => 10,
    'notification_mode' => 'normal',
] );
activity_reply_attachment_assert( is_array( $text_only_comment ), 'a text-only reply should succeed' );
$text_only_id = (int) ( $text_only_comment['id'] ?? 0 );
activity_reply_attachment_assert( $text_only_id > 0, 'the text-only reply response must contain an ID' );
activity_reply_attachment_assert(
    [] === ( $GLOBALS['activity_reply_attachment_values'][ $text_only_id ] ?? [] ),
    'the text-only reply must retain an empty attachment set'
);
$text_only_kinds = array_column( $GLOBALS['activity_reply_attachment_events'], 'kind' );
activity_reply_attachment_assert(
    1 === count( array_filter( $text_only_kinds, static fn( string $kind ): bool => 'checkpoint' === $kind ) ),
    'the text-only reply must checkpoint exactly once'
);
activity_reply_attachment_assert(
    0 === count( array_filter( $text_only_kinds, static fn( string $kind ): bool => 'attachments' === $kind ) ),
    'the text-only reply must not write an empty attachment row'
);

// A reply that says yes stores the answer the mention scan reads on the root post's title; a reply without it stores none.
$answered_reply = $harness->create_activity_custom( [
    'type'               => 'activity_comment',
    'content'            => 'Ask the outsider to join.',
    'primary_item_id'    => 10,
    'notification_mode'  => 'normal',
    'grant_guest_access' => true,
] );
activity_reply_attachment_assert( is_array( $answered_reply ), 'a reply with the guest answer should succeed' );
$answered_id = (int) ( $answered_reply['id'] ?? 0 );
activity_reply_attachment_assert(
    1 === ( $GLOBALS['activity_reply_attachment_meta'][ $answered_id ]['_iarf_grant_guest_access'] ?? null ),
    'a reply with the guest answer must store the answer for the mention scan'
);
activity_reply_attachment_assert(
    ! isset( $GLOBALS['activity_reply_attachment_meta'][ $text_only_id ]['_iarf_grant_guest_access'] ),
    'a reply without the guest answer must not store one'
);

activity_reply_attachment_reset( 'ordinary-update-with-files' );
$ordinary_update = $harness->create_activity_custom( [
    'type'            => 'activity_update',
    'content'         => 'The draft is ready for review.',
    'notification_subject' => 'New draft ready',
    'attachments'     => [
        [ 'attachment_id' => 701, 'name' => 'Initial PDF' ],
        [ 'attachment_id' => 702, 'name' => 'Initial DOCX' ],
    ],
    'notification_mode' => 'normal',
] );
activity_reply_attachment_assert( is_array( $ordinary_update ), 'an ordinary update with valid owned files should succeed' );
$ordinary_id = (int) ( $ordinary_update['id'] ?? 0 );
activity_reply_attachment_assert(
    [ 701, 702 ] === ( $GLOBALS['activity_reply_attachment_values'][ $ordinary_id ] ?? null ),
    'the ordinary update must persist both attachment IDs'
);
activity_reply_attachment_assert(
    [
        [ 'attachment_id' => 701, 'name' => 'Initial PDF' ],
        [ 'attachment_id' => 702, 'name' => 'Initial DOCX' ],
    ] === ( $GLOBALS['activity_reply_attachment_raw_values'][ $ordinary_id ] ?? null ),
    'ordinary create must pass raw attachment names to the attachment setter'
);

$ordinary_events = array_values( array_filter(
    $GLOBALS['activity_reply_attachment_events'],
    static fn( array $event ): bool => (int) $event['activity_id'] === $ordinary_id
) );
$ordinary_kinds = array_column( $ordinary_events, 'kind' );
activity_reply_attachment_assert(
    1 === count( array_filter( $ordinary_kinds, static fn( string $kind ): bool => 'attachments' === $kind ) ),
    'the ordinary update must save attachments exactly once'
);
$ordinary_attachment_position = array_search( 'attachments', $ordinary_kinds, true );
$ordinary_checkpoint_position = array_search( 'checkpoint', $ordinary_kinds, true );
$ordinary_new_activity_position = array_search( 'new_activity', $ordinary_kinds, true );
$ordinary_index_position = array_search( 'index', $ordinary_kinds, true );
activity_reply_attachment_assert(
    false !== $ordinary_attachment_position
    && false !== $ordinary_checkpoint_position
    && $ordinary_attachment_position < $ordinary_checkpoint_position,
    'ordinary update attachments must be saved before the checkpoint'
);
activity_reply_attachment_assert(
    false !== $ordinary_checkpoint_position
    && false !== $ordinary_new_activity_position
    && false !== $ordinary_index_position
    && $ordinary_checkpoint_position < $ordinary_new_activity_position
    && $ordinary_checkpoint_position < $ordinary_index_position,
    'ordinary update checkpoint must precede both explicit effects'
);
$ordinary_checkpoint_event = $ordinary_events[ (int) $ordinary_checkpoint_position ] ?? [];
activity_reply_attachment_assert(
    ($ordinary_checkpoint_event['notification_subject'] ?? '') === 'New draft ready',
    'the post checkpoint must observe its persisted notification subject'
);
activity_reply_attachment_assert(
    [ 701, 702 ] === ( $ordinary_checkpoint_event['attachment_ids'] ?? null ),
    'ordinary update checkpoint must observe both saved attachment IDs'
);

$edited = $harness->update_activity_content( new Activity_Reply_Attachment_Request( $ordinary_id, [
    'content' => 'The revised draft is ready for review.',
    'attachments' => [
        [ 'attachment_id' => 701 ],
        [ 'attachment_id' => 702, 'name' => 'Revised DOCX' ],
    ],
] ) );
activity_reply_attachment_assert( $edited instanceof WP_REST_Response, 'an author attachment edit should return a REST response' );
activity_reply_attachment_assert(
    [
        [ 'attachment_id' => 701 ],
        [ 'attachment_id' => 702, 'name' => 'Revised DOCX' ],
    ] === ( $GLOBALS['activity_reply_attachment_raw_values'][ $ordinary_id ] ?? null ),
    'edit must pass raw attachment names to the attachment setter'
);

echo json_encode( [ 'status' => 'passed', 'total_checks' => $GLOBALS['activity_reply_attachment_assertions'] ], JSON_THROW_ON_ERROR ) . "\n";
