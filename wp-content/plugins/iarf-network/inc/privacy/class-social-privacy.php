<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-personal-data-support.php';

/** BuddyPress data the Network erases: group memberships, the notices about the member, and the member's link in posts. */
final class IARF_Social_Privacy {
    /**
     * Ends the member's group memberships through BuddyPress, so that its hooks and caches run. A membership where the
     * member is the only admin stays: the group keeps an admin. BuddyPress puts a site administrator in place of an only
     * admin when the account itself is deleted.
     */
    public static function erase_group_memberships( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $members = $wpdb->prefix . 'bp_groups_members';
        if ( ! IARF_Personal_Data_Support::table_exists( $members ) ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );

        $groups = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT group_id FROM {$members} WHERE user_id = %d", $user_id ) );
        $kept   = $wpdb->get_col( $wpdb->prepare(
            "SELECT m.group_id FROM {$members} m
             WHERE m.user_id = %d AND m.is_admin = 1 AND m.is_confirmed = 1 AND m.is_banned = 0
               AND NOT EXISTS (
                   SELECT 1 FROM {$members} o
                   WHERE o.group_id = m.group_id AND o.user_id <> %d AND o.is_admin = 1 AND o.is_confirmed = 1 AND o.is_banned = 0
               )",
            $user_id,
            $user_id
        ) );
        if ( ! is_array( $groups ) || ! is_array( $kept ) || '' !== (string) $wpdb->last_error ) {
            return self::failure( __( 'Group memberships could not be read.', 'iarf-network' ) );
        }
        if ( [] !== $groups && ! class_exists( 'BP_Groups_Member' ) ) {
            return self::failure( __( 'Group memberships could not be ended.', 'iarf-network' ) );
        }

        $kept  = array_map( 'intval', $kept );
        $ended = false;
        foreach ( array_diff( array_map( 'intval', $groups ), $kept ) as $group_id ) {
            $deleted = BP_Groups_Member::delete( $user_id, (int) $group_id );
            if ( true === $deleted ) {
                $ended = true;
                continue;
            }
            // BuddyPress answers false when no row went, which also happens when the membership ended a moment earlier.
            if ( self::is_member( $user_id, (int) $group_id ) ) {
                return self::failure( __( 'Group memberships could not be ended.', 'iarf-network' ) );
            }
        }

        $messages = [];
        if ( [] !== $kept ) {
            $messages[] = sprintf( _n(
                'The member is the only admin of %d group, so that membership stays until another admin is appointed.',
                'The member is the only admin of %d groups, so those memberships stay until another admin is appointed.',
                count( $kept ),
                'iarf-network'
            ), count( $kept ) );
        }
        return IARF_Personal_Data_Support::erase_result( $ended, [] !== $kept, $messages, true );
    }

    /** Whether the member still has a row in the group. A failed lookup counts as a row, so that nothing is taken for done. */
    private static function is_member( int $user_id, int $group_id ): bool {
        global $wpdb;
        $members = $wpdb->prefix . 'bp_groups_members';
        $count   = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$members} WHERE user_id = %d AND group_id = %d", $user_id, $group_id ) );
        if ( '' !== (string) $wpdb->last_error || null === $count ) return true;
        return (int) $count > 0;
    }

    /**
     * The notices about the member go, one call per notice, unless somebody replied to them: a notice with a reply stays,
     * as a post does. Posts and replies stay too, and the member's name and profile address come out of every row that
     * names the member: the member's own rows, and the friendships of other people that name the member as the friend.
     * This runs before the profile erasure, so the member's current name and address are still there to be matched.
     */
    public static function erase_activity( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email, $page );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $table = $wpdb->prefix . 'bp_activity';
        if ( ! IARF_Personal_Data_Support::table_exists( $table ) ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $account = get_user_by( 'id', $user_id );
        $name    = $account ? (string) $account->display_name : '';
        $slug    = $account ? (string) $account->user_nicename : '';

        $removed = false;
        $kept    = false;
        $last    = 0;
        do {
            $notices = $wpdb->get_results( $wpdb->prepare(
                "SELECT a.id, EXISTS (
                    SELECT 1 FROM {$table} c WHERE c.type = 'activity_comment' AND c.item_id = a.id
                 ) AS replied
                 FROM {$table} a
                 WHERE a.id > %d AND (
                    (a.user_id = %d AND (
                        (a.component = 'members' AND a.type IN ('new_member', 'last_activity', 'new_avatar'))
                        OR (a.component = 'xprofile' AND a.type = 'updated_profile')
                        OR (a.component = 'groups' AND a.type = 'joined_group')
                    ))
                    OR (a.component = 'friends' AND a.type = 'friendship_created' AND (a.user_id = %d OR a.secondary_item_id = %d))
                 )
                 ORDER BY a.id ASC LIMIT 500",
                $last,
                $user_id,
                $user_id,
                $user_id
            ), ARRAY_A );
            if ( ! is_array( $notices ) || '' !== (string) $wpdb->last_error ) {
                return self::failure( __( 'Activity notices could not be read.', 'iarf-network' ) );
            }
            foreach ( $notices as $notice ) {
                $id   = (int) $notice['id'];
                $last = max( $last, $id );
                if ( (int) $notice['replied'] ) {
                    $kept = true;
                    continue;
                }
                // BuddyPress deletes the first id of a list only, so each notice gets its own call.
                if ( false === bp_activity_delete_by_activity_id( $id ) ) {
                    return self::failure( __( 'Activity notices could not be erased.', 'iarf-network' ) );
                }
                $removed = true;
            }
        } while ( 500 === count( $notices ) );

        $changed = false;
        $last    = 0;
        do {
            $address = '%' . $wpdb->esc_like( '/members/' . $slug . '/' ) . '%';
            $rows    = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, user_id, type, item_id, action, primary_link FROM {$table}
                 WHERE id > %d AND (user_id = %d OR action LIKE %s OR primary_link LIKE %s
                    OR (component = 'friends' AND type = 'friendship_created' AND secondary_item_id = %d))
                 ORDER BY id ASC LIMIT 500",
                $last,
                $user_id,
                $address,
                $address,
                $user_id
            ), ARRAY_A );
            if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
                return self::failure( __( 'Activity posts could not be read.', 'iarf-network' ) );
            }
            foreach ( $rows as $row ) {
                $id     = (int) $row['id'];
                $last   = max( $last, $id );
                $action = self::former_action( (string) $row['action'], $slug, $name, (int) $row['user_id'] === $user_id );
                $link   = self::former_link( (string) $row['primary_link'], $slug, $user_id );
                if ( $action === (string) $row['action'] && $link === (string) $row['primary_link'] ) continue;
                // Only the two columns change. A save would run BuddyPress's and the Network's save hooks, which mail the people mentioned.
                $updated = $wpdb->update( $table, [ 'action' => $action, 'primary_link' => $link ], [ 'id' => $id ] );
                if ( false === $updated ) {
                    return self::failure( __( 'Some posts could not be updated.', 'iarf-network' ) );
                }
                wp_cache_delete( $id, 'bp_activity' );
                if ( 'activity_comment' === (string) $row['type'] ) wp_cache_delete( (int) $row['item_id'], 'bp_activity_comments' );
                $changed = true;
            }
        } while ( 500 === count( $rows ) );
        if ( $changed ) {
            wp_cache_delete( 'bp_activity_sitewide_front', 'bp' );
            if ( function_exists( 'bp_activity_reset_cache_incrementor' ) ) bp_activity_reset_cache_incrementor();
        }

        return IARF_Personal_Data_Support::erase_result( $removed || $changed, $kept, [], true );
    }

    /**
     * Replaces the links to the member in an action, and only those: a link that carries the member's profile address or, in the
     * member's own rows, a link that shows the member's name. Other people's links stay.
     */
    /**
     * Replaces the member's profile links in an activity row. In the member's own rows BuddyPress writes the member's profile link
     * first, also in a friendship notice, so that first link is the member's whatever address or name it shows: a member who changed
     * both still has the old link in older rows. Other profile links change only when they carry the member's current address.
     */
    private static function former_action( string $action, string $slug, string $name, bool $own ): string {
        $former = __( 'Former member', 'iarf-network' );
        $first  = true;
        $action = (string) preg_replace_callback( '#<a\b[^>]*>.*?</a>#is', static function ( array $match ) use ( $slug, $own, $former, &$first ): string {
            if ( ! preg_match( '#href=["\']([^"\']*)["\']#i', $match[0], $href ) || ! str_contains( $href[1], '/members/' ) ) return $match[0];
            $own_link = $own && $first;
            $first    = false;
            $current  = '' !== $slug && str_contains( $href[1], '/members/' . $slug . '/' );
            return $own_link || $current ? $former : $match[0];
        }, $action );
        if ( $own && '' !== $name && str_starts_with( $action, $name ) ) return $former . substr( $action, strlen( $name ) );
        return $action;
    }

    /** The profile address names the member by the slug the account had; that part changes to the former-member address. */
    private static function former_link( string $link, string $slug, int $user_id ): string {
        if ( '' === $slug ) return $link;
        return str_replace( '/members/' . $slug . '/', '/members/former-member-' . $user_id . '/', $link );
    }

    private static function failure( string $message ): array {
        $outcome = IARF_Personal_Data_Support::erase_result( false, true, [ $message ], true );
        $outcome['failed'] = true;
        return $outcome;
    }
}
