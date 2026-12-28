<?php
/**
 * Queued notifications respect account approval whoever runs the queue: who is told about an
 * activity (recipient approval and every author in its thread) and what an email quotes (the
 * thread an approved member can see, read in the guard's signed-out scope).
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['view_current_user'] = 99;
$GLOBALS['view_pending'] = [ 8, 12 ];
$GLOBALS['view_guard_viewers'] = [];
$GLOBALS['view_activities'] = [
    // Group post by an approved member, with replies: 101 by a pending member, 102 under it, 103 beside it.
    100 => [ 'type' => 'activity_update', 'user_id' => 7, 'component' => 'groups', 'item_id' => 25, 'secondary_item_id' => 0 ],
    101 => [ 'type' => 'activity_comment', 'user_id' => 8, 'component' => 'groups', 'item_id' => 100, 'secondary_item_id' => 100 ],
    102 => [ 'type' => 'activity_comment', 'user_id' => 11, 'component' => 'groups', 'item_id' => 100, 'secondary_item_id' => 101 ],
    103 => [ 'type' => 'activity_comment', 'user_id' => 11, 'component' => 'groups', 'item_id' => 100, 'secondary_item_id' => 100 ],
    // Post by a pending member, with an approved member's reply.
    200 => [ 'type' => 'activity_update', 'user_id' => 8, 'component' => 'groups', 'item_id' => 25, 'secondary_item_id' => 0 ],
    201 => [ 'type' => 'activity_comment', 'user_id' => 11, 'component' => 'groups', 'item_id' => 200, 'secondary_item_id' => 200 ],
    // A reply whose parent is gone, and one with a malformed author.
    300 => [ 'type' => 'activity_comment', 'user_id' => 11, 'component' => 'groups', 'item_id' => 100, 'secondary_item_id' => 999 ],
    301 => [ 'type' => 'activity_comment', 'user_id' => 'x', 'component' => 'groups', 'item_id' => 100, 'secondary_item_id' => 100 ],
];

#[AllowDynamicProperties]
class BP_Activity_Activity {
    public $id = 0;
    public function __construct( $activity_id ) {
        $row = $GLOBALS['view_activities'][ (int) $activity_id ] ?? null;
        if ( null === $row ) return;
        $this->id = (int) $activity_id;
        foreach ( $row as $key => $value ) $this->{$key} = $value;
    }
}
class WP_Error {
    public function __construct( ...$args ) {}
}

function add_filter( ...$args ): void {}
function get_current_user_id(): int { return (int) $GLOBALS['view_current_user']; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'user_status' => 0, 'spam' => 0, 'deleted' => 0 ]; }
function user_can( $user_id, $capability ) { return 99 === (int) $user_id && 'manage_options' === $capability; }
function groups_is_user_member( $user_id, $group_id ) { return 25 === (int) $group_id && in_array( (int) $user_id, [ 3, 7, 8, 11, 12 ], true ); }
function groups_is_user_admin( $user_id, $group_id ) { return false; }
function groups_is_user_mod( $user_id, $group_id ) { return false; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) { return ''; }
// The approval rules themselves are covered by activity_owner_approval_test.php.
function iarf_user_is_site_administrator( $user_id ): bool { return 99 === (int) $user_id; }
function iarf_user_is_approved( $user_id ): bool { return (int) $user_id > 0 && ! in_array( (int) $user_id, $GLOBALS['view_pending'], true ); }
function iarf_activity_owner_is_visible( int $owner_id, int $viewer_id ): bool {
    if ( $owner_id <= 0 || $owner_id === $viewer_id || iarf_user_is_site_administrator( $viewer_id ) ) return true;
    return ! in_array( $owner_id, $GLOBALS['view_pending'], true );
}
function iarf_activity_hidden_owner_ids( int $viewer_id ): array {
    $GLOBALS['view_guard_viewers'][] = $viewer_id;
    return iarf_user_is_site_administrator( $viewer_id ) ? [] : array_values( array_diff( $GLOBALS['view_pending'], [ $viewer_id ] ) );
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $plugin . 'class-activity-approval-guard.php';
require $plugin . 'notifications/audience.php';

function view_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}
function view_activity( int $id ): BP_Activity_Activity { return new BP_Activity_Activity( $id ); }
function view_ids( array $activities ): array { return array_map( static fn( $activity ) => (int) $activity->id, $activities ); }

// Who a notification depends on: the activity's author, the replies above it, the post's author.
view_assert( iarf_notification_activity_thread_owner_ids( view_activity( 102 ) ) === [ 11, 8, 7 ], 'a reply depends on its own author, the replies above it and the post\'s author' );
view_assert( iarf_notification_activity_thread_owner_ids( view_activity( 100 ) ) === [ 7 ], 'a post depends on its own author' );
view_assert( false === iarf_notification_activity_thread_owner_ids( view_activity( 300 ) ), 'a reply whose parent cannot be read fails closed' );
view_assert( false === iarf_notification_activity_thread_owner_ids( view_activity( 301 ) ), 'a malformed author fails closed' );
// A readable chain of 25 replies ending at post 100: only the depth limit stops it.
for ( $id = 400; $id <= 424; $id++ ) {
    $GLOBALS['view_activities'][ $id ] = [ 'type' => 'activity_comment', 'user_id' => 11, 'component' => 'groups', 'item_id' => 100, 'secondary_item_id' => 424 === $id ? 100 : $id + 1 ];
}
view_assert( iarf_notification_activity_thread_owner_ids( view_activity( 410 ) ) === [ 11, 7 ], 'a chain of 15 replies is followed to its post' );
view_assert( false === iarf_notification_activity_thread_owner_ids( view_activity( 400 ) ), 'a chain deeper than the guard follows (20) fails closed' );

// Who is told at all.
view_assert( iarf_notification_recipient_can_view_activity( 3, view_activity( 103 ) ), 'an approved group member is told of a reply by visible authors' );
view_assert( iarf_notification_recipient_can_view_activity( 3, 103 ), 'the gate still accepts an activity id' );
view_assert( ! iarf_notification_recipient_can_view_activity( 12, view_activity( 103 ) ), 'a pending recipient is told nothing, even in scope' );
view_assert( ! iarf_notification_recipient_can_view_activity( 3, view_activity( 102 ) ), 'a member is not told of a reply under a pending author\'s reply, which the feed hides' );
view_assert( ! iarf_notification_recipient_can_view_activity( 3, view_activity( 201 ) ), 'a member is not told of a reply under a pending author\'s post' );
view_assert( ! iarf_notification_recipient_can_view_activity( 3, view_activity( 101 ) ), 'a member is not told of a pending author\'s own reply' );
view_assert( iarf_notification_recipient_can_view_activity( 99, view_activity( 201 ) ), 'an administrator is still told, as they can see the thread' );
view_assert( ! iarf_notification_recipient_can_view_activity( 3, view_activity( 300 ) ), 'an unreadable thread is not sent' );

// What an email quotes: the thread as an approved member sees it.
$new_reply = (object) [ 'id' => 104, 'user_id' => 10, 'secondary_item_id' => 103, 'date_recorded' => '2026-11-26 10:00:00' ];
$thread = [ view_activity( 100 ), view_activity( 101 ), view_activity( 102 ), view_activity( 103 ), $new_reply ];
view_assert( view_ids( iarf_notification_member_visible_thread( $thread, 100 ) ) === [ 100, 103, 104 ], 'a pending author\'s reply goes with everything under it; the rest keeps its order, including a reply not yet in the query' );
view_assert( iarf_notification_member_visible_thread( [ view_activity( 200 ), view_activity( 201 ) ], 200 ) === [], 'nothing is quoted from a pending author\'s post' );
view_assert( view_ids( iarf_notification_member_visible_thread( [ view_activity( 100 ), view_activity( 301 ), view_activity( 300 ) ], 100 ) ) === [ 100 ], 'malformed or orphaned replies are not quoted' );
$GLOBALS['view_current_user'] = 8;
view_assert( view_ids( iarf_notification_member_visible_thread( $thread, 100 ) ) === [ 100, 103, 104 ], 'the quoted thread does not depend on who runs the job' );
$GLOBALS['view_current_user'] = 99;

// The thread is read in the guard's signed-out scope, so an administrator's request reads as a member's.
$guard = new IARF_Activity_Approval_Guard();
$GLOBALS['view_guard_viewers'] = [];
$where = iarf_notification_read_as_member( static fn() => $guard->filter_where_conditions( [] ) );
view_assert( $GLOBALS['view_guard_viewers'] === [ 0 ] && in_array( 'a.user_id NOT IN (8,12)', $where, true ), 'an email read started by an administrator filters as a signed-out reader' );
view_assert( $guard->filter_where_conditions( [] ) === [], 'outside the read the administrator is unfiltered again' );

// Every job that quotes a thread or lists posts reads it this way.
$source = static fn( string $file ): string => (string) file_get_contents( $plugin . 'notifications/' . $file );
foreach ( [ 'handlers-activity.php', 'handlers-mentions.php' ] as $file ) {
    $code = $source( $file );
    view_assert( str_contains( $code, "require_once __DIR__ . '/member-view.php';" ), "{$file} loads the member view itself" );
    view_assert( substr_count( $code, 'bp_activity_get(' ) === substr_count( $code, 'iarf_notification_read_as_member( static fn() => bp_activity_get(' ), "{$file} reads every activity list as a member" );
    view_assert( str_contains( $code, '$history_map = iarf_notification_member_visible_thread( $history_map, (int) $root_id );' ), "{$file} quotes only the visible thread" );
}
$digests = $source( 'digests.php' );
view_assert( str_contains( $digests, "require_once __DIR__ . '/member-view.php';" ) && str_contains( $digests, 'iarf_notification_read_as_member( static fn() => bp_activity_get( $args ) )' ), 'digests list posts as a member reads them' );
view_assert( substr_count( $digests, 'bp_activity_get(' ) === 1, 'digests have no other activity list' );

echo "Notification approval view tests passed.\n";
