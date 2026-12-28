<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );

function add_filter( ...$args ) {}
$registered_actions = [];
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['registered_actions'][$hook][] = [$callback, $accepted_args];
}
function do_action( $hook, ...$args ) {
    foreach ( $GLOBALS['registered_actions'][$hook] ?? [] as [$callback, $accepted_args] ) {
        $callback( ...array_slice( $args, 0, $accepted_args ) );
    }
}
$activity_meta = [10 => ['iarf_topic_title' => 'Existing topic'], 11 => []];
$meta_reads = [];
$meta_writes = [];
function bp_activity_get_meta( $id, $key, $single ) {
    $GLOBALS['meta_reads'][] = [$id, $key, $single];
    return $GLOBALS['activity_meta'][$id][$key] ?? '';
}
function bp_activity_update_meta( $id, $key, $value ) {
    $GLOBALS['meta_writes'][] = [$id, $key, $value];
    $GLOBALS['activity_meta'][$id][$key] = $value;
    return true;
}
set_error_handler( static function ( $severity, $message, $file, $line ) {
    throw new ErrorException( $message, 0, $severity, $file, $line );
} );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-hooks.php';

$links = [
    'self' => [
        'href' => 'https://example.test/wp-json/buddypress/v1/activity/42',
    ],
    'collection' => [
        'href' => 'https://example.test/wp-json/buddypress/v1/activity/',
    ],
];

$filtered = iarf_add_bp_activity_target_hints( $links, (object) [ 'id' => 42 ] );

if ( [ 'GET' ] !== ( $filtered['self']['targetHints']['allow'] ?? null ) ) {
    fwrite( STDERR, "BuddyPress activity self link does not declare GET target hints.\n" );
    exit( 1 );
}

if ( $links['collection'] !== $filtered['collection'] ) {
    fwrite( STDERR, "BuddyPress activity target-hint compatibility changed unrelated links.\n" );
    exit( 1 );
}

$checks = 2; // Retained target-hint assertions above.
$assert = static function ( bool $ok, string $message ) use ( &$checks ): void {
    $checks++;
    if ( ! $ok ) throw new RuntimeException( $message );
};
// Actual BuddyPress 14.5 producer signature: comment ID, parsed arguments, root activity.
foreach ( ['bp_activity_comment_posted', 'bp_activity_comment_posted_notification_skipped'] as $index => $hook ) {
    $id = 21 + $index;
    $meta_reads = $meta_writes = [];
    do_action( $hook, $id, ['activity_id' => 10, 'parent_id' => 999, 'user_id' => 7], (object) ['id' => 10] );
    $assert( 'Existing topic' === ( $activity_meta[$id]['iarf_topic_title'] ?? null ), "$hook did not inherit its root topic" );
    $assert( [[10, 'iarf_topic_title', true]] === $meta_reads, "$hook confused root, comment, parent or user IDs" );
    $assert( [[$id, 'iarf_topic_title', 'Existing topic']] === $meta_writes, "$hook did not write exactly its new reply" );
}
$meta_reads = $meta_writes = [];
do_action( 'bp_activity_comment_posted', 23, ['activity_id' => 11], (object) ['id' => 11] );
$assert( [] === $meta_writes && ! isset( $activity_meta[23] ), 'A root without a topic invented reply metadata' );
foreach ( [[0, ['activity_id' => 10]], [24, []], [25, null]] as [$id, $args] ) {
    $meta_reads = $meta_writes = [];
    do_action( 'bp_activity_comment_posted', $id, $args, null );
    $assert( [] === $meta_reads && [] === $meta_writes, 'Malformed hook inputs accessed another activity' );
}
$meta_reads = $meta_writes = [];
do_action( 'bp_activity_posted_comment', 'Legacy content', 7, 10, 30 );
$assert( [[30, 'iarf_topic_title', 'Existing topic']] === $meta_writes, 'Legacy four-argument callback compatibility changed' );
// "Just Discussions": BuddyPress REST builds `filter` from group_id/component/primary_id/
// user_id/type before our hook; the hook narrows the action list and keeps the rest.
$discussion = iarf_activity_discussion_types();
foreach ( ['activity_update', 'activity_share', 'iarf_poll', 'new_scheduling_poll', 'new_recommendation', 'new_group_meeting'] as $type ) {
    $assert( in_array( $type, $discussion, true ), "Discussions leave out $type" );
}
foreach ( ['activity_comment', 'joined_group', 'created_group', 'friendship_created', 'new_member', 'new_avatar', 'updated_profile', 'task_created', 'task_completed', 'new_course', 'iarf_cal_new_event'] as $type ) {
    $assert( ! in_array( $type, $discussion, true ), "Discussions include system activity $type" );
}
$group_feed = iarf_activity_discussion_args( [
    'display_comments' => 'threaded',
    'show_hidden' => true,
    'filter' => ['object' => 'groups', 'primary_id' => 12, 'user_id' => 3, 'action' => ''],
] );
$assert( 'groups' === $group_feed['filter']['object'] && 12 === $group_feed['filter']['primary_id'] && 3 === $group_feed['filter']['user_id'], 'Discussion scope dropped the group or user filter' );
$assert( $discussion === $group_feed['filter']['action'] && 'threaded' === $group_feed['display_comments'] && true === $group_feed['show_hidden'], 'Discussion scope changed unrelated arguments' );
$hub = iarf_activity_discussion_args( ['filter' => [], 'scope' => false] );
$assert( ['action' => $discussion] === $hub['filter'] && ! array_key_exists( 'type', $hub ), 'Hub discussion scope is not exactly the discussion types' );
$asked = iarf_activity_discussion_args( ['filter' => ['action' => 'activity_share,joined_group']] );
$assert( ['activity_share'] === $asked['filter']['action'], 'An explicit type request widened past discussions' );
$none = iarf_activity_discussion_args( ['filter' => ['action' => ['joined_group']]] );
$assert( ['iarf_no_discussion_type'] === $none['filter']['action'], 'A system-only type request fell back to every discussion' );
restore_error_handler();
echo "BuddyPress REST compatibility test passed ($checks checks; controlled hook registry/metadata, not installed BuddyPress).\n";
