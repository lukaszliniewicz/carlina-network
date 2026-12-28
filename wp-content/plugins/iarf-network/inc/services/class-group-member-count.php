<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The stored number of a group's members, kept equal to its list of members.
 *
 * BuddyPress counts again whenever somebody joins or leaves, but leaves out people who have never been active,
 * unless an administrator makes the change. The list shows everybody.
 */
final class IARF_Group_Member_Count {
    private const META_KEY = 'total_member_count';

    public static function register_hooks(): void {
        // Right after BuddyPress's own count.
        add_action( 'groups_member_after_save', [ __CLASS__, 'after_change' ], 11 );
        add_action( 'groups_member_after_remove', [ __CLASS__, 'after_change' ], 11 );
        add_action( 'bp_groups_member_after_delete', [ __CLASS__, 'after_change' ], 11, 2 );
        // Once a day for every group: an account that was deleted or marked leaves no change in a group.
        add_action( 'iarf_group_hierarchy_reconcile', [ __CLASS__, 'correct' ], 20, 0 );
    }

    /** @param BP_Groups_Member|int $member The membership that changed, or the person's number. */
    public static function after_change( $member, $group_id = 0 ): void {
        $group_id = is_object( $member ) ? (int) $member->group_id : (int) $group_id;
        if ( $group_id ) self::correct( $group_id );
    }

    /** Stores the number of members where the stored one differs: of one group, or of all. */
    public static function correct( int $group_id = 0 ): void {
        global $wpdb;
        $groups = buddypress()->groups;
        $rows   = $wpdb->get_results( $wpdb->prepare(
            "SELECT g.id,COUNT(u.ID) AS members FROM %i g
             LEFT JOIN %i m ON m.group_id=g.id AND m.is_confirmed=1 AND m.is_banned=0
             LEFT JOIN {$wpdb->users} u ON u.ID=m.user_id AND u.user_status=0
             WHERE %d IN (0,g.id) GROUP BY g.id",
            $groups->table_name, $groups->table_name_members, $group_id
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            if ( (int) $row['members'] === (int) groups_get_groupmeta( (int) $row['id'], self::META_KEY ) ) continue;
            groups_update_groupmeta( (int) $row['id'], self::META_KEY, (int) $row['members'] );
        }
    }
}
