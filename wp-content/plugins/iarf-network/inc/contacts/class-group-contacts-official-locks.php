<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What holds an official group's membership boundary: while a group holds
 * official records, only a site administrator may make it public, give it a
 * parent, have it include inherited members, or invite to it without being
 * one of its admins. Everyone else is refused, in the app and through agents
 * alike. A site administrator may still change a held setting; Admin >
 * Contacts then shows the condition that no longer holds.
 *
 * The Network's own services ask the checks below before they write. The two
 * BuddyPress filters are the net for every other path (its REST routes, its
 * admin and front-end screens).
 */
final class IARF_Group_Contacts_Official_Locks {
    /**
     * BuddyPress grants groups_send_invitation in its own bp_user_can filter
     * at priority 10, added after this one: ours runs later, on its answer.
     */
    private const USER_CAN_PRIORITY = 20;

    public static function register_hooks(): void {
        add_filter( 'groups_group_status_before_save', [ __CLASS__, 'status_before_save' ], 10, 2 );
        add_filter( 'bp_user_can', [ __CLASS__, 'user_can' ], self::USER_CAN_PRIORITY, 5 );
    }

    /**
     * A site administrator as the admin routes and the group hierarchy decide
     * it: manage_options or a super admin.
     */
    public static function is_site_admin( int $user_id ): bool {
        if ( $user_id <= 0 ) return false;
        return user_can( $user_id, 'manage_options' )
            || ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) );
    }

    /**
     * Whether the locks hold this group for this person. Nobody signed in is
     * held, except an operator's WP-CLI command run without --user.
     */
    public static function holds( int $group_id, int $user_id ): bool {
        if ( $group_id <= 0 || self::is_site_admin( $user_id ) ) return false;
        if ( $user_id <= 0 && defined( 'WP_CLI' ) && WP_CLI ) return false;
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return false;
        return IARF_Group_Contacts_Official_Store::is_official( $group_id );
    }

    public static function refusal( string $field ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'group_official_locked',
            __( 'This group holds official records, so only a site administrator can change this setting.', 'iarf-network' ),
            403,
            [ 'field' => $field ]
        );
    }

    /** Making the group public. Private and hidden may change between them. */
    public static function status( int $group_id, string $status, string $current, int $user_id ): ?WP_Error {
        if ( 'public' !== $status || 'public' === $current ) return null;
        return self::holds( $group_id, $user_id ) ? self::refusal( 'status' ) : null;
    }

    /** Giving the group a parent, by request or approval. Removing one is not held. */
    public static function parent( int $group_id, int $user_id ): ?WP_Error {
        return self::holds( $group_id, $user_id ) ? self::refusal( 'parent_group_id' ) : null;
    }

    /** Counting members who belong only through a parent group. */
    public static function include_inherited( int $group_id, int $user_id ): ?WP_Error {
        return self::holds( $group_id, $user_id ) ? self::refusal( 'include_inherited' ) : null;
    }

    /** Inviting someone, unless the inviter is an admin of the group. */
    public static function invitation( int $group_id, int $user_id ): ?WP_Error {
        if ( ! self::holds( $group_id, $user_id ) ) return null;
        if ( function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $user_id, $group_id ) ) return null;
        return self::refusal( 'invitations' );
    }

    /**
     * BuddyPress saves a group's status: a non-administrator's change to
     * public keeps the stored status instead.
     *
     * @param mixed $status
     * @param mixed $group_id
     * @return mixed
     */
    public static function status_before_save( $status = '', $group_id = 0 ) {
        if ( 'public' !== $status || ! is_numeric( $group_id ) ) return $status;
        $group_id = (int) $group_id;
        $user_id = get_current_user_id();
        try {
            if ( ! self::holds( $group_id, $user_id ) ) return $status;
            $stored = self::stored_status( $group_id );
        } catch ( \Throwable $failure ) {
            return $status;
        }
        if ( '' === $stored || 'public' === $stored ) return $status;
        self::note( 'status', $group_id, $user_id );
        return $stored;
    }

    /**
     * BuddyPress asks whether a person may invite to a group.
     *
     * @param mixed $retval
     * @param mixed $user_id
     * @param mixed $capability
     * @param mixed $site_id
     * @param mixed $args
     * @return mixed
     */
    public static function user_can( $retval = false, $user_id = 0, $capability = '', $site_id = 0, $args = [] ) {
        if ( ! $retval || 'groups_send_invitation' !== $capability || ! is_array( $args ) ) return $retval;
        $group_id = (int) ( $args['group_id'] ?? 0 );
        try {
            if ( null === self::invitation( $group_id, (int) $user_id ) ) return $retval;
        } catch ( \Throwable $failure ) {
            return $retval;
        }
        self::note( 'invitations', $group_id, (int) $user_id );
        return false;
    }

    /** The status in the groups table, not a copy BuddyPress may already have changed. */
    private static function stored_status( int $group_id ): string {
        global $wpdb;
        $groups = function_exists( 'buddypress' ) ? ( buddypress()->groups ?? null ) : null;
        $table = is_object( $groups ) && ! empty( $groups->table_name ) ? (string) $groups->table_name : '';
        if ( '' !== $table ) {
            return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $table, $group_id ) );
        }
        $group = function_exists( 'groups_get_group' ) ? groups_get_group( $group_id ) : null;
        return is_object( $group ) ? (string) ( $group->status ?? '' ) : '';
    }

    private static function note( string $field, int $group_id, int $user_id ): void {
        IARF_Group_Contacts_Providers::log_once(
            "locked:{$field}:{$group_id}:{$user_id}",
            "iarf-network: group contacts: a change to {$field} of official group {$group_id} by user {$user_id} was held back."
        );
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'contacts_official_locked', [ 'group_id' => $group_id, 'actor_id' => $user_id, 'field' => $field ] );
        }
    }
}
