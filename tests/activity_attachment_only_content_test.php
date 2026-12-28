<?php
/**
 * Attachment-only posts and edits through the real activity write trait, and the
 * reply rule that still applies to replies.
 *
 * BuddyPress 14.5.7 refuses an activity_update with no text inside save(), and
 * refuses a reply with no text before it saves. The stand-ins below apply the
 * same checks in the same order as BuddyPress's class-bp-activity-activity.php
 * save() and bp-activity-functions.php bp_activity_new_comment().
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['attachment_only_rows'] = [];
$GLOBALS['attachment_only_meta'] = [];
$GLOBALS['attachment_only_values'] = [];
$GLOBALS['attachment_only_hooks'] = [];
$GLOBALS['attachment_only_next_id'] = 1000;
$GLOBALS['attachment_only_add_mode'] = 'save';
$GLOBALS['attachment_only_assertions'] = 0;

final class Attachment_Only_WP_Error {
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
    class_alias( Attachment_Only_WP_Error::class, 'WP_Error' );
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

final class WP_REST_Response {
    public function __construct( private array $data = [], public int $status = 200 ) {}
    public function get_data(): array { return $this->data; }
}

function attachment_only_assert( bool $condition, string $message ): void {
    $GLOBALS['attachment_only_assertions']++;
    if ( ! $condition ) {
        fwrite( STDERR, "Attachment-only content regression failed: {$message}\n" );
        exit( 1 );
    }
}

// Hook registry with WordPress's priority order and accepted-argument rules.
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['attachment_only_hooks'][ $hook ][ $priority ][] = [ $callback, $accepted_args ];
    return true;
}

function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    return add_filter( $hook, $callback, $priority, $accepted_args );
}

function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
    foreach ( $GLOBALS['attachment_only_hooks'][ $hook ][ $priority ] ?? [] as $index => [ $registered ] ) {
        if ( $registered === $callback ) {
            unset( $GLOBALS['attachment_only_hooks'][ $hook ][ $priority ][ $index ] );
            return true;
        }
    }
    return false;
}

function remove_action( string $hook, $callback, int $priority = 10 ): bool {
    return remove_filter( $hook, $callback, $priority );
}

/** @return array<int, array{0: mixed, 1: int}> */
function attachment_only_callbacks( string $hook ): array {
    $priorities = $GLOBALS['attachment_only_hooks'][ $hook ] ?? [];
    ksort( $priorities );
    return array_merge( [], ...array_values( $priorities ) );
}

function attachment_only_callback_count( string $hook ): int {
    return count( attachment_only_callbacks( $hook ) );
}

function apply_filters( string $hook, $value, ...$args ) {
    foreach ( attachment_only_callbacks( $hook ) as [ $callback, $accepted_args ] ) {
        $value = $callback( $value, ...array_slice( $args, 0, max( 0, $accepted_args - 1 ) ) );
    }
    return $value;
}

function do_action( string $hook, ...$args ): void {
    foreach ( attachment_only_callbacks( $hook ) as [ $callback, $accepted_args ] ) {
        $callback( ...array_slice( $args, 0, $accepted_args ) );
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
function wp_kses( $value, array $allowed_html ): string { unset( $allowed_html ); return (string) $value; }
function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
function current_time( string $type ): string { unset( $type ); return '2026-12-24 10:00:00'; }
function wp_cache_delete( $key, string $group = '' ): bool { unset( $key, $group ); return true; }

function get_post( int $post_id ): ?object {
    if ( ! in_array( $post_id, [ 701, 702 ], true ) ) {
        return null;
    }
    return (object) [ 'ID' => $post_id, 'post_type' => 'attachment', 'post_author' => 42 ];
}

function get_post_mime_type( int $attachment_id ): string {
    return in_array( $attachment_id, [ 701, 702 ], true ) ? 'application/pdf' : '';
}

function iarf_activity_allowed_mimes(): array {
    return [ 'pdf' => 'application/pdf' ];
}

function groups_get_group( array $args ): object {
    return (object) [ 'id' => (int) ( $args['group_id'] ?? 0 ), 'status' => 'public' ];
}

function iarf_user_can_post_to_group( int $user_id, int $group_id ): bool {
    unset( $user_id, $group_id );
    return true;
}

function iarf_notification_validate_audience( $raw, ...$context ): array {
    unset( $raw, $context );
    return [ 'version' => 1, 'mode' => 'normal', 'user_ids' => [] ];
}

function iarf_notification_save_activity_audience( int $activity_id, array $audience, int $actor_id ): void {
    unset( $activity_id, $audience, $actor_id );
}

function iarf_trigger_index_sync_for_activity( int $activity_id ): void {
    unset( $activity_id );
}

function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ) {
    unset( $single );
    return $GLOBALS['attachment_only_meta'][ $activity_id ][ $key ] ?? '';
}

function bp_activity_update_meta( int $activity_id, string $key, $value ): bool {
    $GLOBALS['attachment_only_meta'][ $activity_id ][ $key ] = $value;
    return true;
}

// Production stores the guest answer in the topic access core, which this test does not load.
function iarf_topic_access_remember_guest_answer( int $activity_id, bool $granted ): void {
    if ( $granted ) bp_activity_update_meta( $activity_id, '_iarf_grant_guest_access', 1 ); else bp_activity_delete_meta( $activity_id, '_iarf_grant_guest_access' );
}
function bp_activity_delete_meta( int $activity_id, string $key ): bool {
    unset( $GLOBALS['attachment_only_meta'][ $activity_id ][ $key ] );
    return true;
}

function iarf_get_activity_attachments( int $activity_id ): array {
    return $GLOBALS['attachment_only_values'][ $activity_id ] ?? [];
}

function iarf_set_activity_attachments( int $activity_id, array $attachment_ids, $raw_attachments = null ): void {
    unset( $raw_attachments );
    $GLOBALS['attachment_only_values'][ $activity_id ] = array_values( $attachment_ids );
}

function buddypress(): object {
    return (object) [
        'activity' => (object) [
            'table_name'      => 'wp_bp_activity',
            'table_name_meta' => 'wp_bp_activity_meta',
        ],
    ];
}

/**
 * BuddyPress 14.5.7 BP_Activity_Activity. save() applies the content rule
 * before anything is written, as the real class does.
 */
final class BP_Activity_Activity {
    public int $id = 0;
    public int $user_id = 0;
    public string $component = '';
    public string $type = '';
    public string $content = '';
    public string $action = '';
    public string $primary_link = '';
    public int $item_id = 0;
    public int $secondary_item_id = 0;
    public string $date_recorded = '';
    public int $hide_sitewide = 0;
    public int $is_spam = 0;

    public function __construct( int $id = 0 ) {
        foreach ( $GLOBALS['attachment_only_rows'][ $id ] ?? [] as $key => $value ) {
            $this->{$key} = $value;
        }
    }

    public function save(): bool {
        if ( '' === $this->component || '' === $this->type ) {
            return false;
        }
        $requires_content = (bool) apply_filters( 'bp_activity_type_requires_content', 'activity_update' === $this->type, $this->type );
        if ( $requires_content && ! $this->content ) {
            return false;
        }
        if ( 0 === $this->id ) {
            $this->id = ++$GLOBALS['attachment_only_next_id'];
        }
        $GLOBALS['attachment_only_rows'][ $this->id ] = get_object_vars( $this );
        return true;
    }
}

/** BuddyPress 14.5.7 bp_activity_add(): returns false when save() refuses. */
function bp_activity_add( $args = '' ) {
    $r = array_merge(
        [
            'id'                => 0,
            'action'            => '',
            'content'           => '',
            'component'         => '',
            'type'              => '',
            'primary_link'      => '',
            'user_id'           => 0,
            'item_id'           => 0,
            'secondary_item_id' => 0,
            'recorded_time'     => '2026-12-24 10:00:00',
            'hide_sitewide'     => 0,
            'is_spam'           => 0,
        ],
        (array) $args
    );

    $activity                    = new BP_Activity_Activity( (int) $r['id'] );
    $activity->user_id           = (int) $r['user_id'];
    $activity->component         = (string) $r['component'];
    $activity->type              = (string) $r['type'];
    $activity->content           = (string) $r['content'];
    $activity->primary_link      = (string) $r['primary_link'];
    $activity->item_id           = (int) $r['item_id'];
    $activity->secondary_item_id = (int) $r['secondary_item_id'];
    $activity->date_recorded     = (string) $r['recorded_time'];
    $activity->hide_sitewide     = (int) $r['hide_sitewide'];
    $activity->is_spam           = (int) $r['is_spam'];
    $activity->action            = (string) $r['action'];

    if ( 'throw' === $GLOBALS['attachment_only_add_mode'] ) {
        throw new RuntimeException( 'Injected BuddyPress failure.' );
    }
    if ( 'refuse' === $GLOBALS['attachment_only_add_mode'] ) {
        return false;
    }
    if ( false === $activity->save() ) {
        return false;
    }
    return $activity->id;
}

/**
 * BuddyPress 14.5.7 bp_activity_new_comment(): refuses an empty reply before it
 * reaches bp_activity_add(), and applies bp_activity_comment_content to the text.
 */
function bp_activity_new_comment( $args = '' ) {
    $r = array_merge(
        [
            'content'     => '',
            'user_id'     => 0,
            'activity_id' => 0,
            'parent_id'   => 0,
        ],
        (array) $args
    );
    if ( empty( $r['content'] ) || empty( $r['user_id'] ) || empty( $r['activity_id'] ) ) {
        return false;
    }
    if ( empty( $r['parent_id'] ) ) {
        $r['parent_id'] = $r['activity_id'];
    }

    $activity = new BP_Activity_Activity( (int) $r['activity_id'] );
    if ( empty( $activity->date_recorded ) ) {
        return false;
    }

    $comment_content = apply_filters( 'bp_activity_comment_content', $r['content'], 'new' );
    $comment_id      = bp_activity_add(
        [
            'content'           => $comment_content,
            'component'         => 'activity',
            'type'              => 'activity_comment',
            'user_id'           => $r['user_id'],
            'item_id'           => $r['activity_id'],
            'secondary_item_id' => $r['parent_id'],
            'hide_sitewide'     => $activity->hide_sitewide,
        ]
    );
    if ( false === $comment_id ) {
        return false;
    }

    do_action( 'bp_activity_comment_posted', $comment_id, $r, $activity );
    return $comment_id;
}

final class IARF_Request_Idempotency_Claim {}

final class IARF_Request_Idempotency_Store {
    public static function key_from_request( $request, array $params ): string {
        unset( $request, $params );
        return '';
    }
}

final class Attachment_Only_Request implements ArrayAccess {
    private array $params;

    public function __construct( int $id, array $params ) {
        $this->params = array_merge( $params, [ 'id' => $id ] );
    }

    public function get_json_params(): array { return $this->params; }
    public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
    public function offsetExists( $offset ): bool { return array_key_exists( $offset, $this->params ); }
    public function offsetGet( $offset ) { return $this->params[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-content-tools.php';
require_once __DIR__ . '/fixtures/activity_mutation_database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/class-activity-mutation-coordinator.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php';

final class Attachment_Only_Harness {
    use IARF_Activity_Write_Operations_Trait;
    use IARF_Activity_Content_Tools_Trait;

    private function mutation_coordinator(): IARF_Activity_Mutation_Coordinator {
        global $wpdb;
        $bp = buddypress();
        return new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
    }

    public function check_update_activity_permissions( $request ): bool {
        unset( $request );
        return true;
    }

    public function check_create_activity_permissions( $request ): bool {
        unset( $request );
        return true;
    }

    public function normalized_activity_request( $request ) {
        return IARF_Activity_Write_Contract::normalize( $request );
    }

    public function activity_notification_context( array $params ): array {
        $group_id = 'groups' === ( $params['component'] ?? '' ) ? (int) ( $params['item_id'] ?? 0 ) : 0;
        $root     = 'activity_comment' === ( $params['type'] ?? '' )
            ? new BP_Activity_Activity( (int) $params['primary_item_id'] )
            : null;
        return [
            'root_activity' => $root,
            'group'         => null,
            'group_id'      => $group_id,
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
        unset( $tags, $user_id );
        return true;
    }

    public function validate_group_topic_mentions( $content, int $actor_id, int $group_id, $topic_title ) {
        unset( $content, $actor_id, $group_id, $topic_title );
        return true;
    }

    public function activity_idempotency_replay( int $user_id, array $params ) {
        unset( $user_id, $params );
        return null;
    }

    public function begin_activity_idempotency( int $user_id, array $params ) {
        unset( $user_id, $params );
        return null;
    }

    private function release_activity_idempotency( $claim ): void {
        unset( $claim );
    }

    public function apply_activity_notification_policy( int $activity_id, array $policy ): void {
        bp_activity_update_meta( $activity_id, '_iarf_notification_mode_requested', (string) ( $policy['requested'] ?? 'normal' ) );
    }

    public function save_activity_tags_meta( int $activity_id, $tags ): bool {
        bp_activity_update_meta( $activity_id, 'iarf_activity_tags', $tags );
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
        unset( $claim, $response );
        return true;
    }

    public function complete_activity_idempotency( $claim, array $response ): bool {
        unset( $claim, $response );
        return true;
    }
}

function attachment_only_row( int $id, int $user_id, string $component, string $type, int $item_id, string $content ): array {
    return [
        'id'                => $id,
        'user_id'           => $user_id,
        'component'         => $component,
        'type'              => $type,
        'item_id'           => $item_id,
        'secondary_item_id' => 0,
        'content'           => $content,
        'action'            => 'Posted an update',
        'primary_link'      => '',
        'date_recorded'     => '2026-12-24 09:00:00',
        'hide_sitewide'     => 0,
        'is_spam'           => 0,
    ];
}

function attachment_only_reset(): void {
    $GLOBALS['attachment_only_rows'] = [
        10 => attachment_only_row( 10, 7, 'activity', 'activity_update', 0, 'Root update' ),
        20 => attachment_only_row( 20, 42, 'activity', 'activity_update', 0, 'Old text' ),
        21 => attachment_only_row( 21, 42, 'activity', 'activity_update', 0, 'Keep me' ),
        30 => attachment_only_row( 30, 7, 'groups', 'activity_update', 3, 'Group update' ),
    ];
    $GLOBALS['attachment_only_meta']   = [];
    $GLOBALS['attachment_only_values'] = [ 20 => [ 701 ] ];
    $GLOBALS['attachment_only_hooks']  = [];
    $GLOBALS['attachment_only_add_mode'] = 'save';
    $GLOBALS['attachment_only_next_id']  = 1000;
}

$attachment_only_state = new ActivityMutationDatabaseState();
$attachment_only_state->bind( $GLOBALS['attachment_only_rows'], $GLOBALS['attachment_only_meta'] );
$wpdb = new ActivityMutationDatabase( $attachment_only_state, 101 );
$GLOBALS['wpdb'] = $wpdb;
$harness = new Attachment_Only_Harness();

$photo = [ [ 'attachment_id' => 701, 'name' => 'Photo' ] ];

// A photo with no text, posted to the main feed.
attachment_only_reset();
$feed_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => '',
    'attachments'       => $photo,
    'notification_mode' => 'normal',
] );
attachment_only_assert( is_array( $feed_post ), 'a post with validated attachments and no text must be saved' );
$feed_id = (int) $feed_post['id'];
attachment_only_assert( '' === $GLOBALS['attachment_only_rows'][ $feed_id ]['content'], 'the feed post keeps empty text' );
attachment_only_assert( [ 701 ] === ( $GLOBALS['attachment_only_values'][ $feed_id ] ?? null ), 'the feed post keeps its attachment' );
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'the content rule is back after a saved post' );

// The same photo, posted to a group.
attachment_only_reset();
$group_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => '',
    'component'         => 'groups',
    'item_id'           => 3,
    'attachments'       => [ [ 'id' => 702, 'name' => 'Brief' ] ],
    'notification_mode' => 'normal',
] );
attachment_only_assert( is_array( $group_post ), 'a group post with validated attachments and no text must be saved' );
$group_post_id = (int) $group_post['id'];
attachment_only_assert(
    'groups' === $GLOBALS['attachment_only_rows'][ $group_post_id ]['component']
        && 3 === (int) $GLOBALS['attachment_only_rows'][ $group_post_id ]['item_id'],
    'the group post keeps its group'
);
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'the content rule is back after a saved group post' );

// Nothing to show: no text and no attachments stays refused.
attachment_only_reset();
$empty_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => '',
    'notification_mode' => 'normal',
] );
attachment_only_assert(
    is_wp_error( $empty_post ) && 'missing_content' === $empty_post->get_error_code(),
    'a post with neither text nor attachments must stay refused'
);
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'a refused empty post leaves no content override' );

// Attachments that do not validate do not turn an empty post into a valid one.
attachment_only_reset();
$invalid_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => '',
    'attachments'       => [ [ 'attachment_id' => 999 ] ],
    'notification_mode' => 'normal',
] );
attachment_only_assert(
    is_wp_error( $invalid_post ) && 'invalid_attachment' === $invalid_post->get_error_code(),
    'an attachment that does not validate must not let an empty post through'
);

// BuddyPress refuses the save: the caller sees the failure and the rule is back.
attachment_only_reset();
$GLOBALS['attachment_only_add_mode'] = 'refuse';
$refused_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => '',
    'attachments'       => $photo,
    'notification_mode' => 'normal',
] );
$GLOBALS['attachment_only_add_mode'] = 'save';
attachment_only_assert(
    is_wp_error( $refused_post ) && 'create_failed' === $refused_post->get_error_code(),
    'a save that BuddyPress refuses must still be reported as a failure'
);
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'a refused save puts the content rule back' );

// BuddyPress throws during the save: the write reports an uncertain outcome and the rule is back.
attachment_only_reset();
$GLOBALS['attachment_only_add_mode'] = 'throw';
$thrown_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => '',
    'attachments'       => $photo,
    'notification_mode' => 'normal',
] );
$GLOBALS['attachment_only_add_mode'] = 'save';
attachment_only_assert(
    is_wp_error( $thrown_post ) && 'activity_mutation_uncertain' === $thrown_post->get_error_code(),
    'a save that throws must be reported as an uncertain write'
);
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'a save that throws puts the content rule back' );

// Editing a post with attachments: clearing its text keeps the stored attachments.
attachment_only_reset();
$kept_edit = $harness->update_activity_content( new Attachment_Only_Request( 20, [ 'content' => '' ] ) );
attachment_only_assert( $kept_edit instanceof WP_REST_Response, 'clearing the text of a post with attachments must save the edit' );
attachment_only_assert( '' === $GLOBALS['attachment_only_rows'][20]['content'], 'the edited post keeps empty text' );
attachment_only_assert( [ 701 ] === $GLOBALS['attachment_only_values'][20], 'the edited post keeps its stored attachment' );
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'the content rule is back after an edit' );

// Editing with replacement attachments and no text.
attachment_only_reset();
$replaced_edit = $harness->update_activity_content( new Attachment_Only_Request( 20, [
    'content'     => '',
    'attachments' => [ [ 'attachment_id' => 702, 'name' => 'Brief' ] ],
] ) );
attachment_only_assert( $replaced_edit instanceof WP_REST_Response, 'an edit with validated replacement attachments and no text must save' );
attachment_only_assert( [ 702 ] === $GLOBALS['attachment_only_values'][20], 'the edit stores the replacement attachment' );

// Editing to nothing at all stays refused, and the stored text is left alone.
attachment_only_reset();
$cleared_edit = $harness->update_activity_content( new Attachment_Only_Request( 21, [ 'content' => '' ] ) );
attachment_only_assert(
    is_wp_error( $cleared_edit ) && 'update_failed' === $cleared_edit->get_error_code(),
    'an edit that leaves neither text nor attachments must stay refused'
);
attachment_only_assert( 'Keep me' === $GLOBALS['attachment_only_rows'][21]['content'], 'a refused edit leaves the stored text alone' );
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'a refused edit puts the content rule back' );

// A group post's text can be cleared while its attachments stay.
attachment_only_reset();
$GLOBALS['attachment_only_rows'][31]   = attachment_only_row( 31, 42, 'groups', 'activity_update', 3, 'Group text' );
$GLOBALS['attachment_only_values'][31] = [ 701 ];
$group_edit = $harness->update_activity_content( new Attachment_Only_Request( 31, [ 'content' => '' ] ) );
attachment_only_assert( $group_edit instanceof WP_REST_Response, 'clearing the text of a group post with attachments must save the edit' );
attachment_only_assert(
    '' === $GLOBALS['attachment_only_rows'][31]['content'] && 'groups' === $GLOBALS['attachment_only_rows'][31]['component'],
    'the group post keeps its group and empty text'
);
attachment_only_assert( 0 === attachment_only_callback_count( 'bp_activity_type_requires_content' ), 'the content rule is back after a group edit' );

// Replies still need a message: the write contract refuses files without text, and
// BuddyPress never sees the reply. This pins the rule so it changes only by decision.
attachment_only_reset();
$reply_with_files = $harness->create_activity_custom( [
    'type'              => 'activity_comment',
    'content'           => '',
    'primary_item_id'   => 10,
    'attachments'       => [ [ 'attachment_id' => 701, 'name' => 'Draft' ] ],
    'notification_mode' => 'normal',
] );
attachment_only_assert(
    is_wp_error( $reply_with_files ) && 'missing_reply_content' === $reply_with_files->get_error_code(),
    'a reply with files and no text must still be refused by the write contract'
);

attachment_only_reset();
$empty_reply = $harness->create_activity_custom( [
    'type'              => 'activity_comment',
    'content'           => '',
    'primary_item_id'   => 10,
    'notification_mode' => 'normal',
] );
attachment_only_assert(
    is_wp_error( $empty_reply ) && 'missing_reply_content' === $empty_reply->get_error_code(),
    'a reply with neither text nor files must stay refused'
);

// Text posts and replies are unchanged.
attachment_only_reset();
$text_post = $harness->create_activity_custom( [
    'type'              => 'activity_update',
    'content'           => 'Hello from the feed.',
    'notification_mode' => 'normal',
] );
attachment_only_assert( is_array( $text_post ), 'a text post must still be saved' );
attachment_only_assert(
    'Hello from the feed.' === $GLOBALS['attachment_only_rows'][ (int) $text_post['id'] ]['content'],
    'a text post stores its text'
);

$text_reply = $harness->create_activity_custom( [
    'type'              => 'activity_comment',
    'content'           => 'Thanks.',
    'primary_item_id'   => 10,
    'notification_mode' => 'normal',
] );
attachment_only_assert( is_array( $text_reply ), 'a text reply must still be saved' );
attachment_only_assert(
    'Thanks.' === $GLOBALS['attachment_only_rows'][ (int) $text_reply['id'] ]['content'],
    'a text reply stores its text'
);

echo 'Activity attachment-only content: ' . $GLOBALS['attachment_only_assertions'] . " assertions passed\n";
