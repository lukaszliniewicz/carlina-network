<?php
/**
 * The groups a new member joins when the account is approved, the claim that makes that happen once in the life of the
 * account, and the first steps a new member sees for a month: a photo, a group, and how often mail comes.
 *
 * Joining is quiet. groups_join_group() sends no mail or notification, and the feed leaves out the joined_group activity it
 * records (iarf_activity_discussion_types()).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_New_Member_Groups {
    public const OPTION      = 'iarf_new_member_groups';
    public const META        = 'iarf_first_steps';
    public const MAX         = 20;
    public const WINDOW_DAYS = 30;

    private const STEPS = [ 'email', 'all' ];

    public static function register_hooks(): void {
        add_action( 'add_user_meta', [ __CLASS__, 'before_first_status' ], 10, 3 );
        add_action( 'update_user_meta', [ __CLASS__, 'before_status_change' ], 10, 4 );
        add_action( 'added_user_meta', [ __CLASS__, 'on_user_meta_added' ], 10, 4 );
        add_action( 'updated_user_meta', [ __CLASS__, 'on_user_meta_updated' ], 10, 4 );
        add_action( 'groups_delete_group', [ __CLASS__, 'on_group_deleted' ], 10, 1 );
    }

    /** An account from before approvals were recorded has no status and counts as approved; writing one makes nobody new. */
    public static function before_first_status( $user_id, $meta_key, $meta_value ): void {
        if ( 'iarf_approval_status' !== $meta_key || 'approved' !== $meta_value || ! iarf_user_is_approved( (int) $user_id ) ) return;
        $user = get_userdata( (int) $user_id );
        if ( $user && strtotime( $user->user_registered . ' UTC' ) < time() - 86400 ) self::settle( (int) $user_id );
    }

    /** Nor is somebody new whose suspension ends. A restore by an administrator welcomes nobody, and leaves open first steps open. */
    public static function before_status_change( $meta_id, $user_id, $meta_key, $meta_value ): void {
        if ( 'iarf_approval_status' !== $meta_key || 'approved' !== $meta_value || IARF_Account_Suspension::restoring() ) return;
        if ( 'suspended' === get_user_meta( (int) $user_id, 'iarf_approval_status', true ) ) self::settle( (int) $user_id );
    }

    /** The first approval writes iarf_approved_at, once. An account made as incomplete and written complete later comes here too. */
    public static function on_user_meta_added( $meta_id, $user_id, $meta_key, $meta_value ): void {
        if ( 'iarf_approved_at' === $meta_key || self::completes( $meta_key, $meta_value ) ) {
            self::welcome_from_hook( (int) $user_id );
        }
    }

    public static function on_user_meta_updated( $meta_id, $user_id, $meta_key, $meta_value ): void {
        if ( self::completes( $meta_key, $meta_value ) ) {
            self::welcome_from_hook( (int) $user_id );
        }
    }

    /** A group that is deleted leaves the list; chosen() also skips it, so a missed event changes nothing. */
    public static function on_group_deleted( $group_id ): void {
        $stored = get_option( self::OPTION, [] );
        if ( ! is_array( $stored ) || ! in_array( (int) $group_id, $stored, true ) ) return;
        update_option( self::OPTION, array_values( array_filter( $stored, static fn( $id ): bool => (int) $id !== (int) $group_id ) ), false );
    }

    /** The administrator's list in its own order: only groups that exist. A malformed option gives an empty list. */
    public static function chosen(): array {
        $stored = get_option( self::OPTION, [] );
        if ( ! is_array( $stored ) || count( $stored ) > self::MAX ) return [];

        $ids = [];
        foreach ( $stored as $value ) {
            if ( ! is_int( $value ) || $value < 1 ) return [];
            if ( ! in_array( $value, $ids, true ) ) $ids[] = $value;
        }
        return array_values( array_filter( $ids, static fn( int $id ): bool => null !== self::fetch_group( $id ) ) );
    }

    /**
     * Stores the list in the order given. Repeated numbers count once. A group that does not exist, or more than MAX
     * groups, refuses the whole list and nothing is saved.
     *
     * @param int[] $ids
     * @return int[]|WP_Error
     */
    public static function save( array $ids ): array|WP_Error {
        $clean = [];
        foreach ( $ids as $id ) {
            if ( ! is_int( $id ) || $id < 1 ) {
                return new WP_Error( 'new_member_groups_invalid', __( 'The list of groups is not valid.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            if ( ! in_array( $id, $clean, true ) ) $clean[] = $id;
        }
        if ( count( $clean ) > self::MAX ) {
            return new WP_Error( 'new_member_groups_too_many', __( 'A list can hold at most 20 groups.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        foreach ( $clean as $id ) {
            if ( null === self::fetch_group( $id ) ) {
                return new WP_Error( 'new_member_groups_unknown', __( 'One of the groups does not exist. Nothing was saved.', 'iarf-network' ), [ 'status' => 400 ] );
            }
        }

        update_option( self::OPTION, $clean, false );
        if ( get_option( self::OPTION, [] ) !== $clean ) {
            return new WP_Error( 'new_member_groups_unavailable', __( 'The list could not be saved. Please try again.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }
        return $clean;
    }

    /**
     * Joins the chosen groups, once: only for an approved account whose sign-up is complete. The claim is written before the
     * first join and is never removed, so leaving a group, a second approval or a retried mail does not join anyone again.
     * Each group is tried on its own; a failure is logged and the rest go on. Does nothing when BuddyPress groups are off.
     */
    public static function welcome( int $user_id ): void {
        if ( $user_id <= 0 || ! self::groups_active() ) return;
        if ( ! iarf_user_is_approved( $user_id ) ) return;
        if ( '' === (string) get_user_meta( $user_id, 'iarf_approved_at', true ) ) return;
        if ( '1' === (string) get_user_meta( $user_id, 'iarf_registration_incomplete', true ) ) return;

        $chosen = self::chosen();
        if ( [] === $chosen ) return;
        if ( ! add_user_meta( $user_id, self::META, [ 'groups' => [], 'done' => [] ], true ) ) return;

        $joined = [];
        foreach ( $chosen as $group_id ) {
            try {
                if ( groups_is_user_member( $user_id, $group_id ) ) {
                    if ( self::make_direct( $user_id, $group_id ) ) $joined[] = $group_id;
                    continue;
                }
                $result = groups_join_group( $group_id, $user_id );
            } catch ( Throwable $error ) {
                error_log( '[IARF first steps] Joining group ' . $group_id . ' failed for user ' . $user_id . ': ' . $error->getMessage() );
                continue;
            }
            if ( ! $result ) {
                error_log( '[IARF first steps] Joining group ' . $group_id . ' failed for user ' . $user_id . '.' );
                continue;
            }
            $joined[] = $group_id;
        }

        if ( [] !== $joined && false === update_user_meta( $user_id, self::META, [ 'groups' => $joined, 'done' => [] ] ) ) {
            error_log( '[IARF first steps] The joined groups of user ' . $user_id . ' could not be recorded.' );
        }
    }

    /** The groups joined at approval that the member is still in and that still exist: id, plain name and link. */
    public static function joined_at_approval( int $user_id ): array {
        $joined = [];
        foreach ( self::state( $user_id )['groups'] as $group_id ) {
            $group = self::fetch_group( $group_id );
            if ( null === $group || ! groups_is_user_member( $user_id, $group_id ) ) continue;
            $joined[] = [
                'id'   => (int) $group->id,
                'name' => self::plain_name( $group ),
                'link' => '/network/groups/' . $group->slug,
            ];
        }
        return $joined;
    }

    /** Cheap enough for every page view: approved, approved less than WINDOW_DAYS ago, and the first steps not hidden. */
    public static function offered( int $user_id ): bool {
        if ( $user_id <= 0 || ! iarf_user_is_approved( $user_id ) ) return false;

        $approved = self::approved_at( $user_id );
        if ( null === $approved || time() - $approved >= 86400 * self::WINDOW_DAYS ) return false;
        return ! in_array( 'all', self::state( $user_id )['done'], true );
    }

    /** The first steps as the member sees them, filled in even when show is false; groups is null on a site without groups. */
    public static function steps( int $user_id ): array {
        $state  = self::state( $user_id );
        $photo  = function_exists( 'bp_get_user_has_avatar' ) && (bool) bp_get_user_has_avatar( $user_id );
        $active = self::groups_active();
        $groups = ! $active || self::in_a_group_beyond( $user_id, $state['groups'] );
        $prefs  = iarf_notification_get_preferences( $user_id, false );
        $often  = (string) ( $prefs['email_frequency'] ?? 'immediate' );
        // Anything but the default was chosen, for instance from the link in a mail.
        $email  = in_array( 'email', $state['done'], true ) || 'immediate' !== $often;

        return [
            'show'   => self::offered( $user_id ) && ! ( $photo && $groups && $email ),
            'photo'  => $photo,
            'groups' => $active ? [ 'done' => $groups, 'joined' => self::joined_at_approval( $user_id ) ] : null,
            'email'  => [ 'done' => $email, 'frequency' => $often ],
        ];
    }

    /** Marks one step done, keeping the groups. Marking a step that is done again changes nothing. */
    public static function mark( int $user_id, string $step ): bool {
        if ( $user_id <= 0 || ! in_array( $step, self::STEPS, true ) ) return false;
        // The record is also the claim of welcome(), which is still to come for an unfinished sign-up.
        if ( '1' === (string) get_user_meta( $user_id, 'iarf_registration_incomplete', true ) ) return false;

        $state = self::state( $user_id );
        if ( in_array( $step, $state['done'], true ) ) return true;
        $value = [ 'groups' => $state['groups'], 'done' => array_merge( $state['done'], [ $step ] ) ];

        if ( '' === get_user_meta( $user_id, self::META, true ) ) {
            return (bool) add_user_meta( $user_id, self::META, $value, true );
        }
        return (bool) update_user_meta( $user_id, self::META, $value );
    }

    /** The administrator's view: the list, and every group of the site by name, hidden ones too. */
    public static function admin_state(): array {
        if ( ! self::groups_active() ) return [ 'chosen' => [], 'groups' => [] ];
        $list = [];
        $found = groups_get_groups( [ 'show_hidden' => true, 'per_page' => false, 'type' => 'alphabetical' ] );
        foreach ( (array) ( $found['groups'] ?? [] ) as $group ) {
            $list[] = [
                'id'     => (int) $group->id,
                'name'   => self::plain_name( $group ),
                'status' => (string) $group->status,
            ];
        }
        return [ 'chosen' => self::chosen(), 'groups' => $list ];
    }

    private static function completes( $meta_key, $meta_value ): bool {
        return 'iarf_registration_incomplete' === $meta_key && '0' === (string) $meta_value;
    }

    private static function welcome_from_hook( int $user_id ): void {
        try {
            self::welcome( $user_id );
        } catch ( Throwable $error ) {
            error_log( '[IARF first steps] Joining the new-member groups failed for user ' . $user_id . ': ' . $error->getMessage() );
        }
    }

    /** Uses up the one chance to be welcomed, so that this account joins nothing and sees no first steps. */
    private static function settle( int $user_id ): void {
        add_user_meta( $user_id, self::META, [ 'groups' => [], 'done' => [ 'all' ] ], true );
    }

    /**
     * A group above this one on the list has just brought it along. The membership becomes the member's own, as if they had
     * joined by hand, so it outlasts the group above. False when it was their own already.
     */
    private static function make_direct( int $user_id, int $group_id ): bool {
        $hierarchy = IARF_Group_Hierarchy_Service::instance();
        if ( ! $hierarchy->has_inherited_grant( $group_id, $user_id ) || $hierarchy->has_direct_grant( $group_id, $user_id ) ) return false;
        $hierarchy->add_direct_grant( $group_id, $user_id );
        return true;
    }

    private static function groups_active(): bool {
        return function_exists( 'groups_join_group' ) && function_exists( 'bp_is_active' ) && bp_is_active( 'groups' );
    }

    private static function fetch_group( int $group_id ): ?object {
        if ( ! function_exists( 'groups_get_group' ) ) return null;
        $group = groups_get_group( $group_id );
        return is_object( $group ) && ! empty( $group->id ) ? $group : null;
    }

    private static function plain_name( object $group ): string {
        return wp_specialchars_decode( stripslashes( (string) $group->name ), ENT_QUOTES );
    }

    /** The claim and the member's steps, read as stored; anything malformed reads as none. */
    private static function state( int $user_id ): array {
        $raw    = get_user_meta( $user_id, self::META, true );
        $groups = [];
        $done   = [];
        if ( is_array( $raw ) ) {
            foreach ( (array) ( $raw['groups'] ?? [] ) as $id ) {
                if ( is_int( $id ) && $id > 0 ) $groups[] = $id;
            }
            foreach ( (array) ( $raw['done'] ?? [] ) as $step ) {
                if ( in_array( $step, self::STEPS, true ) ) $done[] = $step;
            }
        }
        return [ 'groups' => array_values( array_unique( $groups ) ), 'done' => array_values( array_unique( $done ) ) ];
    }

    private static function approved_at( int $user_id ): ?int {
        $value  = (string) get_user_meta( $user_id, 'iarf_approved_at', true );
        $moment = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
        return false === $moment ? null : $moment->getTimestamp();
    }

    /**
     * Whether the member is in a group of their own choice, hidden ones too: not one joined at approval, nor one that came
     * with the membership of a group above it.
     */
    private static function in_a_group_beyond( int $user_id, array $joined_at_approval ): bool {
        $found = groups_get_user_groups( $user_id );
        foreach ( (array) ( $found['groups'] ?? [] ) as $group_id ) {
            if ( in_array( (int) $group_id, $joined_at_approval, true ) ) continue;
            $hierarchy = IARF_Group_Hierarchy_Service::instance();
            if ( $hierarchy->has_inherited_grant( $group_id, $user_id ) && ! $hierarchy->has_direct_grant( $group_id, $user_id ) ) continue;
            return true;
        }
        return false;
    }
}
