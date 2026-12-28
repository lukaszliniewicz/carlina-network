<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Whether the current viewer may read a group. Public groups are for everyone;
 * any other group is for its members, its administrators and site
 * administrators. The group's REST routes, its custom pages, their links and
 * its forum themes all follow this one rule.
 */
if ( ! function_exists( 'iarf_viewer_can_access_group' ) ) {
    function iarf_viewer_can_access_group( $group ) {
        if ( ! $group || empty( $group->id ) ) return false;
        if ( (string) ( $group->status ?? '' ) === 'public' ) return true;

        $user_id = get_current_user_id();
        if ( ! $user_id ) return false;

        $group_id = (int) $group->id;
        return ( function_exists( 'groups_is_user_member' ) && groups_is_user_member( $user_id, $group_id ) )
            || ( function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $user_id, $group_id ) )
            || current_user_can( 'manage_options' )
            || is_super_admin( $user_id );
    }
}
