<?php
/**
 * Network realtime enhancement for Pandatask's generic BuddyPress task
 * activity projection. Pandatask remains authoritative and portable; this file
 * only publishes a scoped cache-invalidation hint to current group members.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function iarf_pandatask_activity_group_recipient_ids( $group_id ) {
    $group_id = (int) $group_id;
    if ( $group_id < 1 || ! function_exists( 'groups_get_group_members' ) ) return [];

    $result = groups_get_group_members( [
        'group_id'            => $group_id,
        'page'                => 1,
        'per_page'            => 1000,
        'exclude_admins_mods' => false,
    ] );
    $members = is_array( $result ) ? ( $result['members'] ?? [] ) : [];
    $ids = [];

    foreach ( (array) $members as $member ) {
        $user_id = (int) ( $member->ID ?? $member->id ?? 0 );
        if ( $user_id > 0 && ! in_array( $user_id, $ids, true ) ) $ids[] = $user_id;
    }

    sort( $ids, SORT_NUMERIC );
    return $ids;
}

function iarf_pandatask_board_activity_realtime_publish( $activity_id, $board_name, $group_id, $event, $promoted, $actor_id, $task_id ) {
    $activity_id = (int) $activity_id;
    $group_id = (int) $group_id;
    $board_name = (string) $board_name;
    $event = (string) $event;
    $allowed_events = [
        'task_created',
        'task_updated',
        'task_completed',
        'task_reopened',
        'task_started',
        'task_moved_in',
        'task_moved_out',
        'task_deleted',
        'migrated',
        'settings_updated',
    ];

    if (
        $activity_id < 1
        || $group_id < 1
        || $board_name !== 'group_' . $group_id
        || ! in_array( $event, $allowed_events, true )
        || ! function_exists( 'iarf_publish_socket_event' )
    ) {
        return false;
    }

    $recipients = iarf_pandatask_activity_group_recipient_ids( $group_id );
    if ( empty( $recipients ) ) return false;

    return iarf_publish_socket_event( 'task_board_activity_changed', [
        'activity_id' => $activity_id,
        'group_id'    => $group_id,
        'change'      => $event,
        'promoted'    => (bool) $promoted,
        'recipients'  => $recipients,
    ] );
}

add_action( 'pandatask_board_activity_projected', 'iarf_pandatask_board_activity_realtime_publish', 10, 7 );
