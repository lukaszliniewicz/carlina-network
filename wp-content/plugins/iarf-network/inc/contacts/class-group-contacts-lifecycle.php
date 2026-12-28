<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What happens to a group's directory when people and groups come and go.
 *
 * Access given to a person by name ends when they leave, are removed or are
 * banned, and so does their acceptance of the group's statement: rejoining
 * brings back neither. A deleted account stops being a
 * lead, a "known by" person, a participant or a named audience member, and
 * loses its authorship. A deleted group takes its directory with it, and a
 * daily job empties the trash after its hold.
 *
 * These are maintenance writes made on the site's behalf, not requests from
 * a person, so they change no revision and no updated_at: a record keeps the
 * history its editors wrote.
 */
final class IARF_Group_Contacts_Lifecycle {
    public const DAILY_HOOK = 'iarf_group_contacts_daily';
    private const TRASH_DAYS = 30;

    public static function register_hooks(): void {
        add_action( 'groups_member_after_save', [ __CLASS__, 'on_member_saved' ], 30, 1 );
        add_action( 'groups_member_after_remove', [ __CLASS__, 'on_member_removed' ], 30, 1 );
        add_action( 'bp_groups_member_after_delete', [ __CLASS__, 'on_member_deleted' ], 30, 2 );
        add_action( 'deleted_user', [ __CLASS__, 'on_user_deleted' ], 10, 1 );
        add_action( 'wpmu_delete_user', [ __CLASS__, 'on_user_deleted' ], 10, 1 );
        add_action( 'groups_delete_group', [ __CLASS__, 'on_group_deleted' ], 30, 1 );
        add_action( 'init', [ __CLASS__, 'maybe_schedule' ] );
        add_action( self::DAILY_HOOK, [ __CLASS__, 'run_daily' ] );
    }

    // --- Memberships ----------------------------------------------------

    /** A ban ends named access; any other save changes nothing here. */
    public static function on_member_saved( $member ): void {
        if ( ! is_object( $member ) || empty( $member->group_id ) || empty( $member->user_id ) ) return;
        if ( empty( $member->is_banned ) ) return;
        self::clear_named_access( (int) $member->group_id, (int) $member->user_id, 'banned' );
    }

    /*
     * Every loss of membership ends named access, including the removals the
     * group hierarchy makes: it removes a row only when the person holds no
     * grant to the group any more, never to put it back in the same pass.
     */

    public static function on_member_removed( $member ): void {
        if ( ! is_object( $member ) || empty( $member->group_id ) || empty( $member->user_id ) ) return;
        self::member_left( (int) $member->group_id, (int) $member->user_id );
    }

    public static function on_member_deleted( $user_id, $group_id ): void {
        self::member_left( (int) $group_id, (int) $user_id );
    }

    private static function member_left( int $group_id, int $user_id ): void {
        if ( $group_id <= 0 || $user_id <= 0 || self::still_member( $group_id, $user_id ) ) return;
        self::clear_named_access( $group_id, $user_id, 'left' );
    }

    /** Whether the person still holds a confirmed membership of the group after the event. */
    private static function still_member( int $group_id, int $user_id ): bool {
        global $wpdb;
        if ( ! function_exists( 'buddypress' ) ) return false;
        $members = buddypress()->groups->table_name_members;
        return null !== $wpdb->get_var( $wpdb->prepare(
            'SELECT 1 FROM %i WHERE group_id = %d AND user_id = %d AND is_confirmed = 1 AND is_banned = 0 LIMIT 1',
            $members,
            $group_id,
            $user_id
        ) );
    }

    /**
     * Delete every audience row of this group that names the person, whatever
     * the object type, and their acceptance of the group's statement. The
     * restriction flags stay as they are: a restriction left with nobody in
     * it means managers only, which is the safe reading.
     *
     * @param string $reason 'left' or 'banned'. The change log keeps field
     *                       names and ids only, so the reason is not stored.
     * @return int Rows deleted.
     */
    public static function clear_named_access( int $group_id, int $user_id, string $reason ): int {
        global $wpdb;
        if ( $group_id <= 0 || $user_id <= 0 ) return 0;
        $table = IARF_Group_Contacts_Schema::table( 'audiences' );
        $deleted = IARF_Group_Contacts_Store::transaction( static function () use ( $wpdb, $table, $group_id, $user_id ) {
            $removed = $wpdb->delete( $table, [
                'group_id'       => $group_id,
                'principal_type' => 'user',
                'principal'      => (string) $user_id,
            ] );
            if ( false === $removed ) return IARF_Group_Contacts_Store::storage_error();
            $accepted = IARF_Group_Contacts_Store::forget_acknowledgements( $group_id, $user_id );
            if ( false === $accepted ) return IARF_Group_Contacts_Store::storage_error();
            $fields = [];
            if ( $removed > 0 ) $fields[] = 'audiences';
            if ( $accepted > 0 ) $fields[] = 'statement_accepted';
            if ( $fields && ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, 'access_cleared', $fields, $user_id, 'system' ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return (int) $removed + (int) $accepted;
        } );
        return is_wp_error( $deleted ) ? 0 : (int) $deleted;
    }

    // --- Accounts -------------------------------------------------------

    public static function on_user_deleted( $user_id ): void {
        self::clear_member_references( (int) $user_id, true );
    }

    /**
     * Take one account out of every group's directory: as lead, "known by",
     * participant and named audience member, and its acceptances of group
     * statements go; with authorship (a deleted account), also as author,
     * editor, deleter and actor in the change log.
     *
     * @param bool $with_authorship False for an erasure request, which leaves
     *                              authorship so shared records keep a history.
     * @return int|false The acceptances deleted, every feature counted; false
     *                   when the storage refused the change and nothing was cleared.
     */
    public static function clear_member_references( int $user_id, bool $with_authorship ): int|false {
        if ( $user_id <= 0 ) return 0;
        $outcome = IARF_Group_Contacts_Store::transaction( static function () use ( $user_id, $with_authorship ) {
            global $wpdb;
            $tables = IARF_Group_Contacts_Schema::tables();
            $affected = [];

            $leads = $wpdb->get_col( $wpdb->prepare( 'SELECT group_id FROM %i WHERE lead_user_id = %d', $tables['contacts'], $user_id ) );
            foreach ( (array) $leads as $group_id ) self::mark( $affected, (int) $group_id, 'lead' );
            if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET lead_user_id = NULL WHERE lead_user_id = %d', $tables['contacts'], $user_id ) ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            if ( ! self::remove_from_list_column( $tables['contacts'], 'known_by', $user_id, $affected, 'known_by' ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! self::remove_from_list_column( $tables['entries'], 'participants', $user_id, $affected, 'participants' ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            $audience_groups = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT group_id FROM %i WHERE principal_type = 'user' AND principal = %s",
                $tables['audiences'],
                (string) $user_id
            ) );
            foreach ( (array) $audience_groups as $group_id ) self::mark( $affected, (int) $group_id, 'audiences' );
            if ( false === $wpdb->query( $wpdb->prepare(
                "DELETE FROM %i WHERE principal_type = 'user' AND principal = %s",
                $tables['audiences'],
                (string) $user_id
            ) ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            if ( $with_authorship ) {
                foreach ( [
                    [ $tables['contacts'], 'created_by' ],
                    [ $tables['contacts'], 'updated_by' ],
                    [ $tables['contacts'], 'deleted_by' ],
                    [ $tables['entries'], 'created_by' ],
                    [ $tables['entries'], 'updated_by' ],
                    [ $tables['entries'], 'deleted_by' ],
                    [ $tables['affiliations'], 'created_by' ],
                    [ $tables['affiliations'], 'updated_by' ],
                    [ $tables['labels'], 'created_by' ],
                    [ $tables['labels'], 'updated_by' ],
                    [ $tables['links'], 'created_by' ],
                    [ $tables['settings'], 'updated_by' ],
                    [ $tables['changes'], 'user_id' ],
                ] as [ $table, $column ] ) {
                    if ( ! self::zero_column( $table, $column, $user_id, $affected ) ) {
                        return IARF_Group_Contacts_Store::storage_error();
                    }
                }
            }

            // An acceptance is the person's own data, whatever the feature.
            // Before an upgrade has created their table there are none.
            $accepted_groups = IARF_Group_Contacts_Store::acknowledgements_exist()
                ? $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT group_id FROM %i WHERE user_id = %d', $tables['acknowledgements'], $user_id ) )
                : [];
            foreach ( (array) $accepted_groups as $group_id ) self::mark( $affected, (int) $group_id, 'statement_accepted' );
            $accepted = IARF_Group_Contacts_Store::forget_acknowledgements( 0, $user_id );
            if ( false === $accepted ) return IARF_Group_Contacts_Store::storage_error();

            foreach ( self::ordered_fields( $affected ) as $group_id => $fields ) {
                if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, 'member_cleared', $fields, 0, 'system' ) ) {
                    return IARF_Group_Contacts_Store::storage_error();
                }
            }
            return (int) $accepted;
        } );
        return is_wp_error( $outcome ) ? false : (int) $outcome;
    }

    // --- Groups and the daily job ---------------------------------------

    public static function on_group_deleted( $group_id ): void {
        IARF_Group_Contacts_Store::purge_group( (int) $group_id );
    }

    public static function maybe_schedule(): void {
        if ( wp_next_scheduled( self::DAILY_HOOK ) ) return;
        wp_schedule_event( time() + 3600, 'daily', self::DAILY_HOOK );
    }

    /**
     * Empty the trash after its hold, let the history of writes to official
     * records go after its days, and owe every official group a full
     * reconcile, so each gets one at least nightly whatever events it missed.
     */
    public static function run_daily(): void {
        if ( ! class_exists( 'IARF_Group_Contacts_Records_Service' ) || ! IARF_Group_Contacts_Schema::records_ready() ) return;
        ( new IARF_Group_Contacts_Records_Service() )->purge_trash( self::TRASH_DAYS );
        // The history of writes to official records keeps its 90 days once
        // its table exists, whatever the rest of an upgrade still lacks.
        if ( IARF_Group_Contacts_Store::table_ready( 'official_history' ) ) {
            IARF_Group_Contacts_Official_History::purge_older_than( IARF_Group_Contacts_Official_History::DAYS );
        }
        if ( IARF_Group_Contacts_Schema::is_current() && class_exists( 'IARF_Group_Contacts_Official_Store' ) ) {
            IARF_Group_Contacts_Official_Store::mark_all_due();
            if ( class_exists( 'IARF_Group_Contacts_Reconcile' ) ) IARF_Group_Contacts_Reconcile::schedule( 60 );
        }
    }

    // --- Internals ------------------------------------------------------

    /** @param array<int,array<string,bool>> $affected */
    private static function mark( array &$affected, int $group_id, string $field ): void {
        if ( $group_id <= 0 ) return;
        $affected[ $group_id ][ $field ] = true;
    }

    /**
     * @param array<int,array<string,bool>> $affected
     * @return array<int,string[]> Group id to the field names cleared there, in a stable order.
     */
    private static function ordered_fields( array $affected ): array {
        $order = [ 'lead', 'known_by', 'participants', 'audiences', 'authors', 'statement_accepted' ];
        $ordered = [];
        foreach ( $affected as $group_id => $fields ) {
            $ordered[ $group_id ] = array_values( array_filter( $order, static function ( $field ) use ( $fields ) {
                return isset( $fields[ $field ] );
            } ) );
        }
        ksort( $ordered );
        return $ordered;
    }

    /**
     * Remove one id from a JSON list column, comparing ids as integers so 12
     * never matches 112.
     *
     * @param array<int,array<string,bool>> $affected
     */
    private static function remove_from_list_column( string $table, string $column, int $user_id, array &$affected, string $field ): bool {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, group_id, %i FROM %i WHERE %i LIKE %s ESCAPE '!'",
            $column,
            $table,
            $column,
            IARF_Group_Contacts_Store::like( (string) $user_id )
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            $ids = array_map( 'intval', IARF_Group_Contacts_Store::decode_list( $row[ $column ] ) );
            if ( ! in_array( $user_id, $ids, true ) ) continue;
            $ids = array_values( array_filter( $ids, static function ( $id ) use ( $user_id ) {
                return $id !== $user_id;
            } ) );
            if ( false === $wpdb->update( $table, [ $column => (string) wp_json_encode( $ids ) ], [ 'id' => (int) $row['id'] ] ) ) {
                return false;
            }
            self::mark( $affected, (int) $row['group_id'], $field );
        }
        return true;
    }

    /** @param array<int,array<string,bool>> $affected */
    private static function zero_column( string $table, string $column, int $user_id, array &$affected ): bool {
        global $wpdb;
        $groups = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT group_id FROM %i WHERE %i = %d', $table, $column, $user_id ) );
        foreach ( (array) $groups as $group_id ) self::mark( $affected, (int) $group_id, 'authors' );
        return false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = 0 WHERE %i = %d', $table, $column, $column, $user_id ) );
    }
}
