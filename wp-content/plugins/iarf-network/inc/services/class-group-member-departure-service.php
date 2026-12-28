<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Ends a person's access through a group's meetings and discussions when they are
 * banned, removed or leave: their meeting invitations, guest access and subscriptions to
 * the group's discussions go at that moment. Invitations to people who were never members
 * are not touched by these events, and a later invitation works as usual.
 */
final class IARF_Group_Member_Departure_Service {
    private const SUBSCRIBERS_META = 'iarf_activity_subscribers';

    public static function register_hooks(): void {
        add_action( 'groups_member_after_save', [ __CLASS__, 'on_member_saved' ], 40, 1 );
        add_action( 'groups_member_after_remove', [ __CLASS__, 'on_member_removed' ], 40, 1 );
        add_action( 'bp_groups_member_after_delete', [ __CLASS__, 'on_member_left' ], 40, 2 );
    }

    /** A ban ends the access whatever else the person still holds. */
    public static function on_member_saved( $member ): void {
        if ( ! is_object( $member ) || empty( $member->is_banned ) ) return;
        self::end_access( (int) ( $member->group_id ?? 0 ), (int) ( $member->user_id ?? 0 ) );
    }

    public static function on_member_removed( $member ): void {
        if ( ! is_object( $member ) ) return;
        self::end_access_unless_member( (int) ( $member->group_id ?? 0 ), (int) ( $member->user_id ?? 0 ) );
    }

    public static function on_member_left( $user_id, $group_id ): void {
        self::end_access_unless_member( (int) $group_id, (int) $user_id );
    }

    /** Access the person keeps through a membership that still exists (for example, one inherited from a parent group) stays. */
    private static function end_access_unless_member( int $group_id, int $user_id ): void {
        if ( $group_id <= 0 || $user_id <= 0 || self::is_confirmed_member( $group_id, $user_id ) ) return;
        self::end_access( $group_id, $user_id );
    }

    private static function end_access( int $group_id, int $user_id ): void {
        if ( $group_id <= 0 || $user_id <= 0 ) return;
        iarf_meetings_remove_user_invitations( $group_id, $user_id );
        iarf_topic_access_remove_guests( $group_id, $user_id );
        self::unsubscribe_from_discussions( $group_id, $user_id );
        /** Fires when a person left a group, was removed from it or was banned, once their invitations are gone. */
        do_action( 'iarf_group_member_access_ended', $group_id, $user_id );
    }

    private static function is_confirmed_member( int $group_id, int $user_id ): bool {
        global $wpdb;
        $members = buddypress()->groups->table_name_members;
        return null !== $wpdb->get_var( $wpdb->prepare(
            'SELECT 1 FROM %i WHERE group_id = %d AND user_id = %d AND is_confirmed = 1 AND is_banned = 0 LIMIT 1',
            $members,
            $group_id,
            $user_id
        ) );
    }

    /** Take the person off the reply subscriptions of this group's discussions, and of no other. */
    private static function unsubscribe_from_discussions( int $group_id, int $user_id ): void {
        global $wpdb;
        $bp = buddypress();
        $activity_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT m.activity_id
             FROM {$bp->activity->table_name_meta} m
             INNER JOIN {$bp->activity->table_name} a ON a.id = m.activity_id
             WHERE a.component = 'groups'
               AND a.item_id = %d
               AND m.meta_key = %s
               AND m.meta_value LIKE %s",
            $group_id,
            self::SUBSCRIBERS_META,
            '%i:' . $user_id . ';%'
        ) );
        foreach ( array_map( 'intval', (array) $activity_ids ) as $activity_id ) {
            // The LIKE filter also matches a list index equal to the id, so the list is checked here.
            $subscribers = bp_activity_get_meta( $activity_id, self::SUBSCRIBERS_META, true );
            if ( ! is_array( $subscribers ) ) continue;
            $subscribers = array_map( 'intval', $subscribers );
            if ( ! in_array( $user_id, $subscribers, true ) ) continue;
            bp_activity_update_meta( $activity_id, self::SUBSCRIBERS_META, array_values( array_diff( $subscribers, [ $user_id ] ) ) );
        }
    }
}
