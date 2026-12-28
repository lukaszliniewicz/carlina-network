<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/*
 * What a queued notification may quote: the activity an approved member sees, whatever user the
 * job happens to run as. Loaded by each file that calls it.
 */

/**
 * Run an activity read as a signed-out member sees it. A queued job runs as whoever started the
 * queue runner: from an administrator's wp-admin request the approval guard is skipped, under
 * WP-Cron nobody is signed in. What an email quotes must not depend on which.
 *
 * @template T
 * @param callable(): T $callback
 * @return T
 */
function iarf_notification_read_as_member( callable $callback ) {
    return class_exists( 'IARF_Activity_Approval_Guard' )
        ? IARF_Activity_Approval_Guard::as_signed_out_reader( $callback )
        : $callback();
}

/**
 * The part of a conversation an approved member can see, whoever runs the job: the post, and
 * replies by visible authors whose parent is kept (the feed drops a hidden reply with everything
 * below it). Order is kept.
 *
 * @param object[] $activities The post and its replies; a reply names its parent in `secondary_item_id`.
 * @return object[]
 */
function iarf_notification_member_visible_thread( array $activities, int $root_id ): array {
    $kept = [];
    foreach ( $activities as $activity ) {
        if ( empty( $activity->id ) ) continue;
        $owner_id = filter_var( $activity->user_id ?? null, FILTER_VALIDATE_INT );
        if ( false !== $owner_id && function_exists( 'iarf_activity_owner_is_visible' ) && iarf_activity_owner_is_visible( $owner_id, 0 ) ) {
            $kept[ (int) $activity->id ] = true;
        }
    }

    do {
        $changed = false;
        foreach ( $activities as $activity ) {
            if ( empty( $activity->id ) ) continue;
            $activity_id = (int) $activity->id;
            if ( $activity_id === $root_id || ! isset( $kept[ $activity_id ] ) ) continue;
            if ( ! isset( $kept[ (int) ( $activity->secondary_item_id ?? 0 ) ] ) ) {
                unset( $kept[ $activity_id ] );
                $changed = true;
            }
        }
    } while ( $changed );

    return array_values( array_filter(
        $activities,
        static fn( $activity ) => isset( $kept[ (int) ( $activity->id ?? 0 ) ] )
    ) );
}
