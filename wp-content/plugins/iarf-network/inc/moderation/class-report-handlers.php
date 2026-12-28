<?php
/**
 * Who may handle a report. A site administrator decides about every case except what they wrote. A group administrator or
 * moderator decides about posts and replies in a group they staff now, except what they wrote and what a site administrator
 * wrote. Membership is read on each use, so a ban or a removal takes effect at once.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Handlers {
    /** The capability the app reads for the report page. It is a navigation hint; the routes apply the rules themselves. */
    public const CAPABILITY = 'iarf_handle_reports';

    public static function is_site_administrator( int $user_id ): bool {
        return $user_id > 0 && iarf_user_is_site_administrator( $user_id );
    }

    /** The groups in which the member is an administrator or a moderator now, banned memberships and unconfirmed ones left out. @return int[] */
    public static function staff_group_ids( int $user_id ): array {
        global $wpdb;
        if ( $user_id <= 0 ) return [];
        $found = $wpdb->get_col( $wpdb->prepare(
            'SELECT group_id FROM %i WHERE user_id = %d AND is_banned = 0 AND is_confirmed = 1 AND (is_admin = 1 OR is_mod = 1) ORDER BY group_id ASC',
            self::members_table(),
            $user_id
        ) );
        return array_values( array_unique( array_map( 'intval', is_array( $found ) ? $found : [] ) ) );
    }

    /** The approved members who staff a group now, lowest ID first. @return int[] */
    public static function staff_of_group( int $group_id ): array {
        global $wpdb;
        if ( $group_id <= 0 ) return [];
        $found = $wpdb->get_col( $wpdb->prepare(
            'SELECT user_id FROM %i WHERE group_id = %d AND is_banned = 0 AND is_confirmed = 1 AND (is_admin = 1 OR is_mod = 1) ORDER BY user_id ASC',
            self::members_table(),
            $group_id
        ) );
        $ids = [];
        foreach ( array_map( 'intval', is_array( $found ) ? $found : [] ) as $id ) {
            if ( iarf_user_is_approved( $id ) ) $ids[] = $id;
        }
        return $ids;
    }

    /** Whether the member may open the report page at all: approved, and a site administrator or staff of a group. */
    public static function may_handle_any( int $user_id ): bool {
        if ( $user_id <= 0 || ! iarf_user_is_approved( $user_id ) ) return false;
        return self::is_site_administrator( $user_id ) || [] !== self::staff_group_ids( $user_id );
    }

    /**
     * Whether the member may decide about this case now. The author of a thing never decides about it.
     *
     * @param int[] $author_ids As authors_of() gives them.
     */
    public static function may_handle( int $user_id, string $kind, array $author_ids, int $group_id ): bool {
        if ( $user_id <= 0 || in_array( $user_id, $author_ids, true ) || ! iarf_user_is_approved( $user_id ) ) return false;
        if ( self::is_site_administrator( $user_id ) ) return true;
        if ( 'activity' !== $kind || $group_id <= 0 ) return false;
        if ( ! in_array( $group_id, self::staff_group_ids( $user_id ), true ) ) return false;
        foreach ( $author_ids as $author_id ) {
            if ( self::is_site_administrator( $author_id ) ) return false;
        }
        return true;
    }

    /**
     * Whose words the reports are about: as the reports have it, and as the thing itself has it. An erasure empties the reports'
     * column, and somebody who keeps their account afterwards is still the author of what they wrote.
     *
     * @param array<int, array<string, mixed>> $reports
     * @param array<string, mixed>|null        $thing
     * @return int[]
     */
    public static function authors_of( array $reports, ?array $thing ): array {
        $ids = array_map( 'intval', array_column( $reports, 'author_id' ) );
        if ( null !== $thing ) $ids[] = (int) $thing['author_id'];
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /** The approved site administrators, lowest ID first. @return int[] */
    public static function site_administrators(): array {
        $ids = array_map( 'intval', get_users( [ 'capability__in' => [ 'manage_options', 'bp_moderate' ], 'fields' => 'ID' ] ) );
        if ( is_multisite() ) {
            foreach ( get_super_admins() as $login ) {
                $user = get_user_by( 'login', $login );
                if ( $user instanceof WP_User ) $ids[] = (int) $user->ID;
            }
        }
        $ids = array_filter( array_unique( $ids ), static fn( int $id ): bool => iarf_user_is_approved( $id ) && self::is_site_administrator( $id ) );
        sort( $ids );
        return $ids;
    }

    /**
     * Whether an administrator may open the file of a private message: only while a report about that message is open, and only
     * that file. The media policy asks here for everyone who does not take part in the conversation.
     */
    public static function may_open_reported_file( int $user_id, int $message_id ): bool {
        if ( ! self::is_site_administrator( $user_id ) ) return false;
        $open = IARF_Report_Store::open_of_thing( 'message', $message_id );
        return [] !== $open && self::may_handle( $user_id, 'message', self::authors_of( $open, IARF_Report_Things::current( 'message', $message_id ) ), 0 );
    }

    /**
     * Makes the capability true for the accounts that may handle reports now. The central route gate asks user_can() for the
     * capability each route names, so without this the administrators and the group staff that can_handle() admits would be refused.
     */
    public static function register_hooks(): void {
        add_filter( 'user_has_cap', [ __CLASS__, 'project_capability' ], 10, 4 );
    }

    /**
     * @param array<string, bool> $allcaps
     * @param array<int, mixed>   $caps
     * @param array<int, mixed>   $args
     * @return array<string, bool>
     */
    public static function project_capability( $allcaps, $caps, $args, $user ): array {
        $allcaps = is_array( $allcaps ) ? $allcaps : [];
        if ( ! in_array( self::CAPABILITY, (array) $caps, true ) || ! is_object( $user ) || empty( $user->ID ) ) return $allcaps;
        if ( self::may_handle_any( (int) $user->ID ) ) $allcaps[ self::CAPABILITY ] = true;
        return $allcaps;
    }

    public static function groups_table(): string {
        global $wpdb;
        return function_exists( 'buddypress' ) ? (string) buddypress()->groups->table_name : $wpdb->prefix . 'bp_groups';
    }

    public static function members_table(): string {
        global $wpdb;
        return function_exists( 'buddypress' ) ? (string) buddypress()->groups->table_name_members : $wpdb->prefix . 'bp_groups_members';
    }
}
