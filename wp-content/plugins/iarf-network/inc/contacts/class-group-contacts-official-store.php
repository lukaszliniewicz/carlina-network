<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Official groups, their includes and excludes, and the links between
 * mirrors and provider records.
 *
 * Besides the reconcile's per-record writes and the purges, this is the only
 * code that reads or writes those three tables. Times are stored UTC as
 * IARF_Group_Contacts_Store::now() gives them, and returned as stored.
 */
final class IARF_Group_Contacts_Official_Store {
    public const LINKED = 'linked';
    public const DEPARTED = 'departed';
    public const REMEMBERED = 'remembered';
    public const INCLUDE = 'include';
    public const EXCLUDE = 'exclude';
    /**
     * A steward asked a site administrator to include a record, and what
     * became of a request that was declined. Neither holds anything: the
     * reconcile and holders() read include and exclude rows only.
     */
    public const REQUEST = 'request';
    public const DECLINED = 'declined';
    /** The audience capability under which a group's stewards are stored. */
    public const STEWARD = 'steward';

    /** @var array<int,bool> Whether a group is official, as read in this request. */
    private static $official = [];

    /** @var array<int,int[]> The stewards of each group read in this request. */
    private static $stewards = [];

    /**
     * The group's designation as stored now: read anew on every call.
     *
     * @phpstan-impure
     * @return array{group_id:int,provider:string,scopes:list<string>,scope_labels:array<string,string>,revision:int,official_by:int,official_at:string,updated_by:int,updated_at:string,due_at:?string,attempts:int,reconciled_at:?string,status:string,detail:array,stewards_share:bool}|null
     */
    public static function get( int $group_id ): ?array {
        global $wpdb;
        if ( $group_id <= 0 ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT group_id, provider, scopes, scope_labels, revision, official_by, official_at, updated_by, updated_at, due_at, attempts, reconciled_at, status, detail, stewards_share FROM %i WHERE group_id = %d',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $group_id
        ), ARRAY_A );
        self::$official[ $group_id ] = is_array( $row );
        if ( ! is_array( $row ) ) return null;

        $labels = [];
        foreach ( self::decode_object( $row['scope_labels'] ) as $scope_id => $label ) {
            if ( is_string( $label ) ) $labels[ (string) $scope_id ] = $label;
        }
        $detail = self::decode_object( $row['detail'] );
        return [
            'group_id'      => (int) $row['group_id'],
            'provider'      => (string) $row['provider'],
            'scopes'        => self::string_list( $row['scopes'] ),
            'scope_labels'  => $labels,
            'revision'      => (int) $row['revision'],
            'official_by'   => (int) $row['official_by'],
            'official_at'   => (string) $row['official_at'],
            'updated_by'    => (int) $row['updated_by'],
            'updated_at'    => (string) $row['updated_at'],
            'due_at'        => self::time_or_null( $row['due_at'] ),
            'attempts'      => max( 0, (int) $row['attempts'] ),
            'reconciled_at' => self::time_or_null( $row['reconciled_at'] ),
            'status'        => (string) $row['status'],
            'detail'        => $detail ? $detail + self::empty_detail() : self::empty_detail(),
            // Whether the group's stewards may include and keep out members'
            // and individuals' records themselves.
            'stewards_share' => 1 === (int) $row['stewards_share'],
        ];
    }

    /** Whether the group is official. Read once per request; forget() reads it again. */
    public static function is_official( int $group_id ): bool {
        global $wpdb;
        if ( $group_id <= 0 ) return false;
        if ( ! isset( self::$official[ $group_id ] ) ) {
            self::$official[ $group_id ] = null !== $wpdb->get_var( $wpdb->prepare(
                'SELECT 1 FROM %i WHERE group_id = %d LIMIT 1',
                IARF_Group_Contacts_Schema::table( 'official' ),
                $group_id
            ) );
        }
        return self::$official[ $group_id ];
    }

    /**
     * A reconcile is owed from now, unless one is owed already at an earlier
     * time. A later time, which a failed run set to back off, is brought
     * forward: a change a person makes should not wait for the back-off to end.
     * True when the group is official and a reconcile is owed.
     *
     * The cron run that takes it is scheduled once the caller's change is
     * committed, so a change that rolls back owes nothing.
     */
    public static function mark_due( int $group_id ): bool {
        global $wpdb;
        if ( $group_id <= 0 ) return false;
        $now = IARF_Group_Contacts_Store::now();
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET due_at = %s WHERE group_id = %d AND (due_at IS NULL OR due_at > %s)',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $now,
            $group_id,
            $now
        ) );
        if ( false === $updated ) return false;
        self::forget( $group_id );
        $official = self::is_official( $group_id );
        if ( $official ) {
            IARF_Group_Contacts_Store::after_commit(
                static fn() => IARF_Group_Contacts_Reconcile::schedule( IARF_Group_Contacts_Reconcile::CHANGE_DELAY )
            );
        }
        return $official;
    }

    /** mark_due() for every official group of this provider. @return int Rows changed. */
    public static function mark_provider_due( string $provider ): int {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET due_at = %s WHERE provider = %s AND due_at IS NULL',
            IARF_Group_Contacts_Schema::table( 'official' ),
            IARF_Group_Contacts_Store::now(),
            $provider
        ) );
        return false === $updated ? 0 : (int) $updated;
    }

    /** mark_due() for every official group, for the nightly full pass. @return int Rows changed. */
    public static function mark_all_due(): int {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET due_at = %s WHERE due_at IS NULL',
            IARF_Group_Contacts_Schema::table( 'official' ),
            IARF_Group_Contacts_Store::now()
        ) );
        return false === $updated ? 0 : (int) $updated;
    }

    /**
     * Official groups owed a reconcile by this time, the longest owed first.
     *
     * @return int[]
     */
    public static function due_groups( string $by, int $limit ): array {
        global $wpdb;
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            'SELECT group_id FROM %i WHERE due_at IS NOT NULL AND due_at <= %s ORDER BY due_at ASC, group_id ASC LIMIT %d',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $by,
            max( 1, $limit )
        ) ) );
    }

    /** The earliest time any official group is owed a reconcile, or null when none is. */
    public static function next_due(): ?string {
        global $wpdb;
        return self::time_or_null( $wpdb->get_var( $wpdb->prepare(
            'SELECT MIN(due_at) FROM %i WHERE due_at IS NOT NULL',
            IARF_Group_Contacts_Schema::table( 'official' )
        ) ) );
    }

    /**
     * The group's rows for this provider: includes, excludes, requests and
     * declined requests, oldest first.
     *
     * @return list<array{id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}>
     */
    public static function sharing( int $group_id, string $provider ): array {
        return self::sharing_checked( $group_id, $provider ) ?? [];
    }

    /**
     * The group's rows for this provider, as sharing() gives them, or null when
     * the rows could not be read. An empty list is a real answer: a run that
     * decides what leaves must be able to tell a failed read from nothing asked.
     *
     * @return list<array<string,mixed>>|null
     */
    public static function sharing_checked( int $group_id, string $provider ): ?array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE group_id = %d AND provider = %s ORDER BY id ASC',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            $group_id,
            $provider
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return null;
        return array_values( array_map( static fn( $row ) => self::sharing_values( $row ), (array) $rows ) );
    }

    /**
     * The group's row for one provider record, or null.
     *
     * @return array{id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}|null
     */
    public static function sharing_for( int $group_id, string $provider, string $type, string $id ): ?array {
        $row = self::sharing_for_checked( $group_id, $provider, $type, $id );
        return is_array( $row ) ? $row : null;
    }

    /**
     * The group's row for one provider record: null when there is none, or a
     * WP_Error when the rows could not be read, so that a change never acts on
     * a row it could not see.
     *
     * @return array{id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}|WP_Error|null
     */
    public static function sharing_for_checked( int $group_id, string $provider, string $type, string $id ): array|WP_Error|null {
        $rows = self::sharing_checked( $group_id, $provider );
        if ( null === $rows ) return IARF_Group_Contacts_Store::storage_error();
        foreach ( $rows as $row ) {
            if ( $row['type'] === $type && $row['id_ext'] === $id ) return $row;
        }
        return null;
    }

    /**
     * The group's links to the provider, one per provider record, keyed
     * "type:id". A record can have several rows (see the schema): the linked
     * one wins, and otherwise the newest (highest id).
     *
     * @return array<string,array>
     */
    public static function links( int $group_id, string $provider ): array {
        return self::links_checked( $group_id, $provider ) ?? [];
    }

    /**
     * As links(), or null when the rows could not be read: a run that decides
     * what leaves must not take a failed read for a group with no links.
     *
     * @return array<string,array>|null
     */
    public static function links_checked( int $group_id, string $provider ): ?array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE group_id = %d AND provider = %s ORDER BY id ASC',
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            $group_id,
            $provider
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return null;
        $links = [];
        foreach ( (array) $rows as $row ) {
            $link = self::link_row( $row );
            $key = $link['external_type'] . ':' . $link['external_id'];
            if ( self::LINKED === ( $links[ $key ]['status'] ?? null ) ) continue;
            $links[ $key ] = $link;
        }
        return $links;
    }

    /** How many mirrors of the group are linked to this provider now. */
    public static function count_linked( int $group_id, string $provider ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE group_id = %d AND provider = %s AND status = %s',
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            $group_id,
            $provider,
            self::LINKED
        ) );
    }

    public static function link_for_contact( int $contact_id ): ?array {
        return self::links_for_contacts( [ $contact_id ] )[ $contact_id ] ?? null;
    }

    /** @return array<int,array> link rows keyed by contact id, for these contacts */
    public static function links_for_contacts( array $contact_ids ): array {
        global $wpdb;
        $contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ), static fn( $id ) => $id > 0 ) ) );
        if ( ! $contact_ids ) return [];
        $in = implode( ',', $contact_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() contact ids.
            "SELECT * FROM %i WHERE contact_id IN ( {$in} ) ORDER BY id ASC",
            IARF_Group_Contacts_Schema::table( 'external_links' )
        ), ARRAY_A );
        $links = [];
        foreach ( (array) $rows as $row ) {
            $link = self::link_row( $row );
            if ( ! isset( $links[ $link['contact_id'] ] ) ) $links[ $link['contact_id'] ] = $link;
        }
        return $links;
    }

    /**
     * The groups that hold a provider record, and how: 'include' or
     * 'exclude' when a row of the group names it, otherwise 'scope' for a
     * linked mirror. From the Network's own tables only.
     *
     * @return array<int,string> Group id to sharing.
     */
    public static function holders( string $provider, string $type, string $id ): array {
        global $wpdb;
        $holders = [];
        $links = $wpdb->get_col( $wpdb->prepare(
            'SELECT group_id FROM %i WHERE provider = %s AND external_type = %s AND external_id = %s AND status = %s',
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            $provider,
            $type,
            $id,
            self::LINKED
        ) );
        foreach ( (array) $links as $group_id ) $holders[ (int) $group_id ] = 'scope';
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT group_id, mode FROM %i WHERE provider = %s AND external_type = %s AND external_id = %s',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            $provider,
            $type,
            $id
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            if ( in_array( $row['mode'], [ self::INCLUDE, self::EXCLUDE ], true ) ) $holders[ (int) $row['group_id'] ] = (string) $row['mode'];
        }
        ksort( $holders );
        return $holders;
    }

    /** Whether any official group of this provider has this scope among its scopes. */
    public static function scope_in_use( string $provider, string $scope_id ): bool {
        global $wpdb;
        $rows = $wpdb->get_col( $wpdb->prepare(
            'SELECT scopes FROM %i WHERE provider = %s',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $provider
        ) );
        foreach ( (array) $rows as $scopes ) {
            if ( in_array( $scope_id, self::string_list( $scopes ), true ) ) return true;
        }
        return false;
    }

    // --- Designation (Admin > Contacts) ---------------------------------

    /**
     * Every official group with its provider, last status, whether a
     * reconcile is owed and how many stewards' requests wait for a decision,
     * for the site's list of groups.
     *
     * @return array<int,array{provider:string,status:string,due:bool,requests:int}>
     */
    public static function all(): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT group_id, provider, status, due_at FROM %i ORDER BY group_id ASC',
            IARF_Group_Contacts_Schema::table( 'official' )
        ), ARRAY_A );
        $open = $wpdb->get_results( $wpdb->prepare(
            'SELECT s.group_id, COUNT(*) AS total FROM %i s INNER JOIN %i o ON o.group_id = s.group_id AND o.provider = s.provider WHERE s.mode = %s GROUP BY s.group_id',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            IARF_Group_Contacts_Schema::table( 'official' ),
            self::REQUEST
        ), ARRAY_A );
        $requests = [];
        foreach ( (array) $open as $row ) $requests[ (int) $row['group_id'] ] = (int) $row['total'];
        $all = [];
        foreach ( (array) $rows as $row ) {
            $group_id = (int) $row['group_id'];
            $all[ $group_id ] = [
                'provider' => (string) $row['provider'],
                'status'   => (string) $row['status'],
                'due'      => null !== self::time_or_null( $row['due_at'] ),
                'requests' => $requests[ $group_id ] ?? 0,
            ];
        }
        return $all;
    }

    /**
     * Stewards' requests that wait for a decision, in every official group,
     * the oldest first.
     *
     * @return list<array{id:int,group_id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}>
     */
    public static function requests( int $limit ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT s.* FROM %i s INNER JOIN %i o ON o.group_id = s.group_id AND o.provider = s.provider WHERE s.mode = %s ORDER BY s.created_at ASC, s.id ASC LIMIT %d',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            IARF_Group_Contacts_Schema::table( 'official' ),
            self::REQUEST,
            max( 1, $limit )
        ), ARRAY_A );
        $requests = [];
        foreach ( (array) $rows as $row ) $requests[] = [ 'group_id' => (int) $row['group_id'] ] + self::sharing_values( $row );
        return $requests;
    }

    /**
     * Members' and individuals' records a steward included where the group
     * lets stewards share them, which no site administrator has reviewed
     * yet, in every official group, the oldest include first.
     *
     * @return list<array{id:int,group_id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}>
     */
    public static function shared( int $limit ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT s.* FROM %i s INNER JOIN %i o ON o.group_id = s.group_id AND o.provider = s.provider WHERE s.mode = %s AND s.steward_shared = 1 AND s.reviewed_at IS NULL ORDER BY COALESCE(s.approved_at, s.created_at) ASC, s.id ASC LIMIT %d',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            IARF_Group_Contacts_Schema::table( 'official' ),
            self::INCLUDE,
            max( 1, $limit )
        ), ARRAY_A );
        $shared = [];
        foreach ( (array) $rows as $row ) $shared[] = [ 'group_id' => (int) $row['group_id'] ] + self::sharing_values( $row );
        return $shared;
    }

    /**
     * A site administrator looked at what a steward shared and keeps it:
     * who and when are recorded on the row. True when the row was such an
     * include of that group, still waiting, and is reviewed now.
     */
    public static function keep_shared( int $group_id, int $sharing_id, int $user_id ): bool {
        global $wpdb;
        return 1 === $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET reviewed_by = %d, reviewed_at = %s WHERE id = %d AND group_id = %d AND mode = %s AND steward_shared = 1 AND reviewed_at IS NULL',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            max( 0, $user_id ),
            IARF_Group_Contacts_Store::now(),
            $sharing_id,
            $group_id,
            self::INCLUDE
        ) );
    }

    /** Whether any group is official, for the switches that official groups depend on. */
    public static function any(): bool {
        global $wpdb;
        return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', IARF_Group_Contacts_Schema::table( 'official' ) ) );
    }

    /**
     * Make a group official, owed its first reconcile now.
     *
     * @param list<string>         $scopes
     * @param array<string,string> $scope_labels
     */
    public static function insert_designation( int $group_id, string $provider, array $scopes, array $scope_labels, int $user_id, bool $stewards_share = false ): bool {
        global $wpdb;
        $now = IARF_Group_Contacts_Store::now();
        $inserted = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'official' ), [
            'group_id'     => $group_id,
            'provider'     => $provider,
            'scopes'       => (string) wp_json_encode( $scopes ),
            'scope_labels' => (string) wp_json_encode( (object) $scope_labels ),
            'revision'     => 1,
            'official_by'  => max( 0, $user_id ),
            'official_at'  => $now,
            'updated_by'   => max( 0, $user_id ),
            'updated_at'   => $now,
            'due_at'       => $now,
            'attempts'     => 0,
            'status'       => '',
            'detail'       => (string) wp_json_encode( self::empty_detail() ),
            'stewards_share' => $stewards_share ? 1 : 0,
        ] );
        self::forget( $group_id );
        return false !== $inserted;
    }

    /**
     * Change an official group's scopes, and whether its stewards may share
     * members' and individuals' records, if nobody changed the designation
     * since $expected_revision. True when it was this revision. The reconcile
     * is owed from now, and the failed attempts of earlier runs are cleared.
     *
     * @param list<string>         $scopes
     * @param array<string,string> $scope_labels
     */
    public static function update_designation( int $group_id, int $expected_revision, array $scopes, array $scope_labels, int $user_id, bool $stewards_share ): bool {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET scopes = %s, scope_labels = %s, stewards_share = %d, revision = revision + 1, updated_by = %d, updated_at = %s, due_at = %s, attempts = 0 WHERE group_id = %d AND revision = %d',
            IARF_Group_Contacts_Schema::table( 'official' ),
            (string) wp_json_encode( $scopes ),
            (string) wp_json_encode( (object) $scope_labels ),
            $stewards_share ? 1 : 0,
            max( 0, $user_id ),
            IARF_Group_Contacts_Store::now(),
            IARF_Group_Contacts_Store::now(),
            $group_id,
            $expected_revision
        ) );
        return 1 === $updated;
    }

    /** End a group's official status at this revision: its row and its includes and excludes go. Links stay. */
    public static function delete_designation( int $group_id, int $expected_revision ): bool {
        global $wpdb;
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE FROM %i WHERE group_id = %d AND revision = %d',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $group_id,
            $expected_revision
        ) );
        self::forget( $group_id );
        if ( 1 !== $deleted ) return false;
        return false !== $wpdb->delete( IARF_Group_Contacts_Schema::table( 'sharing' ), [ 'group_id' => $group_id ] );
    }

    /** @return int[] The group's stewards, as stored. */
    public static function stewards( int $group_id ): array {
        if ( ! isset( self::$stewards[ $group_id ] ) ) {
            $users = array_map( 'intval', IARF_Group_Contacts_Store::audience( 'group', $group_id, self::STEWARD )['users'] );
            sort( $users );
            self::$stewards[ $group_id ] = $users;
        }
        return self::$stewards[ $group_id ];
    }

    /** @param int[] $user_ids */
    public static function replace_stewards( int $group_id, array $user_ids ): bool {
        unset( self::$stewards[ $group_id ] );
        return IARF_Group_Contacts_Store::replace_audience( $group_id, 'group', $group_id, self::STEWARD, [ 'roles' => [], 'users' => $user_ids ] );
    }

    /**
     * One row of the group, any provider and mode.
     *
     * @return array{id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}|null
     */
    public static function sharing_row( int $group_id, int $sharing_id ): ?array {
        foreach ( self::sharing_rows( $group_id ) as $row ) {
            if ( $row['id'] === $sharing_id ) return $row;
        }
        return null;
    }

    /**
     * Include, exclude or ask for a provider record: one row per record and
     * group, so a new mode replaces the row as it was, its decision and its
     * review included. Deciding a request is decide_request(), which keeps
     * who asked. $role is the role the maker acts in (site_admin or
     * steward), kept with them. $steward_shared marks a steward's include of
     * a member's or an individual's record, which waits for a site
     * administrator's review.
     */
    public static function save_sharing( int $group_id, string $provider, string $type, string $id, string $mode, string $display_name, ?bool $admin_only, int $user_id, string $role, bool $steward_shared = false ): bool {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'sharing' );
        $where = [ 'group_id' => $group_id, 'provider' => $provider, 'external_type' => $type, 'external_id' => $id ];
        $values = [
            'mode'           => $mode,
            'display_name'   => $display_name,
            'admin_only'     => self::flag( $admin_only ),
            'created_by'     => max( 0, $user_id ),
            'created_role'   => in_array( $role, [ 'site_admin', 'steward' ], true ) ? $role : '',
            'created_at'     => IARF_Group_Contacts_Store::now(),
            'approved_by'    => null,
            'approved_at'    => null,
            'steward_shared' => $steward_shared ? 1 : 0,
            'reviewed_by'    => null,
            'reviewed_at'    => null,
        ];
        $existing = $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM %i WHERE group_id = %d AND provider = %s AND external_type = %s AND external_id = %s',
            $table,
            $group_id,
            $provider,
            $type,
            $id
        ) );
        if ( null !== $existing ) return false !== $wpdb->update( $table, $values, [ 'id' => (int) $existing ] );
        return false !== $wpdb->insert( $table, $where + $values );
    }

    /**
     * A decision on a request, by a site administrator or by a steward where
     * the group lets stewards share: it becomes an include or a declined
     * row, and records who decided and when; who asked and when stay. True
     * when the row was a request of that group and is decided now.
     */
    public static function decide_request( int $group_id, int $sharing_id, string $mode, int $user_id, bool $steward_shared = false ): bool {
        global $wpdb;
        if ( ! in_array( $mode, [ self::INCLUDE, self::DECLINED ], true ) ) return false;
        return 1 === $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET mode = %s, approved_by = %d, approved_at = %s, steward_shared = %d, reviewed_by = NULL, reviewed_at = NULL WHERE id = %d AND group_id = %d AND mode = %s',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            $mode,
            max( 0, $user_id ),
            IARF_Group_Contacts_Store::now(),
            $steward_shared ? 1 : 0,
            $sharing_id,
            $group_id,
            self::REQUEST
        ) );
    }

    /**
     * What a row shows of its record, as the provider gave it last: its name,
     * and whether only a site administrator may share it.
     */
    public static function refresh_sharing( int $group_id, string $provider, string $type, string $id, string $display_name, bool $admin_only ): bool {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET display_name = %s, admin_only = %d WHERE group_id = %d AND provider = %s AND external_type = %s AND external_id = %s',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            $display_name,
            $admin_only ? 1 : 0,
            $group_id,
            $provider,
            $type,
            $id
        ) );
    }

    /**
     * What a link knows of whether its record is a member's or an
     * individual's, as the source has just said: 1 when it is, 0 when not,
     * NULL while unknown.
     */
    public static function set_link_admin_only( int $link_id, ?bool $admin_only ): bool {
        global $wpdb;
        if ( $link_id <= 0 ) return false;
        return false !== $wpdb->update( IARF_Group_Contacts_Schema::table( 'external_links' ), [ 'admin_only' => self::flag( $admin_only ) ], [ 'id' => $link_id ] );
    }

    /** @return int[] The ids of every row of the group, any provider and mode. */
    public static function sharing_ids( int $group_id ): array {
        return array_map( static fn( $row ) => $row['id'], self::sharing_rows( $group_id ) );
    }

    /** True when the row of that group was there and is gone. */
    public static function delete_sharing( int $group_id, int $sharing_id ): bool {
        global $wpdb;
        return 1 === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'sharing' ), [ 'id' => $sharing_id, 'group_id' => $group_id ] );
    }

    /**
     * The group's linked mirrors, any provider, oldest link first.
     *
     * @return list<array<string,mixed>>
     */
    public static function linked_links( int $group_id, int $limit ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE group_id = %d AND status = %s ORDER BY id ASC LIMIT %d',
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            $group_id,
            self::LINKED,
            max( 1, $limit )
        ), ARRAY_A );
        return array_values( array_map( static fn( $row ) => self::link_row( $row ), (array) $rows ) );
    }

    /** @return array{linked:int,departed:int,remembered:int} The group's link rows by status. */
    public static function mirror_counts( int $group_id ): array {
        global $wpdb;
        $counts = [ self::LINKED => 0, self::DEPARTED => 0, self::REMEMBERED => 0 ];
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT status, COUNT(*) AS total FROM %i WHERE group_id = %d GROUP BY status',
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            $group_id
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            if ( isset( $counts[ $row['status'] ] ) ) $counts[ $row['status'] ] = (int) $row['total'];
        }
        return $counts;
    }

    /** @return list<array{id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}> Any provider. */
    private static function sharing_rows( int $group_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE group_id = %d ORDER BY id ASC',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            $group_id
        ), ARRAY_A );
        return array_values( array_map( static fn( $row ) => self::sharing_values( $row ), (array) $rows ) );
    }

    // --- The reconcile's bookkeeping -------------------------------------

    /**
     * Take the owed reconcile for the run about to start: due_at clears, so
     * a change the provider announces while the run reads its answers marks
     * the group due again instead of being lost when the run finishes.
     */
    public static function claim( int $group_id ): bool {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET due_at = NULL WHERE group_id = %d',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $group_id
        ) );
    }

    /**
     * Record how a run ended. Never touches the designation's revision, so a
     * site administrator's change is never refused because the reconcile ran.
     *
     * @param array<string,mixed>  $detail
     * @param array<string,string> $scope_labels
     * @param string|null          $due_at  When the next run is owed; null leaves due_at as it is.
     * @param bool                 $if_unset Set $due_at only when no run is owed already.
     */
    public static function record_run( int $group_id, string $status, array $detail, array $scope_labels, int $attempts, ?string $due_at, bool $if_unset ): bool {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'official' );
        $values = [
            $table,
            $status,
            (string) wp_json_encode( $detail + self::empty_detail() ),
            (string) wp_json_encode( (object) $scope_labels ),
            max( 0, $attempts ),
            IARF_Group_Contacts_Store::now(),
        ];
        if ( null === $due_at ) {
            $due_sql = '';
        } elseif ( $if_unset ) {
            $due_sql = ', due_at = COALESCE(due_at, %s)';
            $values[] = $due_at;
        } else {
            $due_sql = ', due_at = %s';
            $values[] = $due_at;
        }
        $values[] = $group_id;
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The values are passed as one array, so their number is not static.
        return false !== $wpdb->query( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $due_sql is empty or a fixed assignment with its own placeholder.
            "UPDATE %i SET status = %s, detail = %s, scope_labels = %s, attempts = %d, reconciled_at = %s{$due_sql} WHERE group_id = %d",
            $values
        ) );
    }

    /** @return array{unknown_scopes:list<string>,suppressed:array{count:int,refs:list<array{type:string,id:string}>},counts:array<string,int>,error:string} */
    public static function empty_detail(): array {
        return [
            'unknown_scopes' => [],
            'suppressed'     => [ 'count' => 0, 'refs' => [] ],
            'counts'         => [ 'held' => 0, 'linked' => 0, 'added' => 0, 'matched' => 0, 'refreshed' => 0, 'returned' => 0, 'departed' => 0 ],
            'error'          => '',
        ];
    }

    /** Read whether groups are official, and their stewards, from the database again. */
    public static function forget( ?int $group_id = null ): void {
        if ( null === $group_id ) {
            self::$official = [];
            self::$stewards = [];
        } else {
            unset( self::$official[ $group_id ], self::$stewards[ $group_id ] );
        }
    }

    // --- Internals -------------------------------------------------------

    /**
     * What the provider gave at the last fetch, as fingerprints by field, or null when that is not known.
     *
     * @return array<string,string[]>|null
     */
    private static function fingerprints_or_null( mixed $stored ): ?array {
        $given = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
        return is_array( $given ) ? array_map( static fn( $items ) => array_map( 'strval', (array) $items ), $given ) : null;
    }

    /** @param array<string,mixed> $row */
    private static function link_row( array $row ): array {
        return [
            'id'                => (int) $row['id'],
            'contact_id'        => (int) $row['contact_id'],
            'group_id'          => (int) $row['group_id'],
            'provider'          => (string) $row['provider'],
            'external_type'     => (string) $row['external_type'],
            'external_id'       => (string) $row['external_id'],
            'external_revision' => (int) $row['external_revision'],
            'status'            => (string) $row['status'],
            'scopes'            => self::string_list( $row['scopes'] ),
            'via_type'          => (string) $row['via_type'],
            'via_id'            => (string) $row['via_id'],
            'rel_type'          => (string) $row['rel_type'],
            'rel_id'            => (string) $row['rel_id'],
            'rel_role'          => (string) $row['rel_role'],
            'owned'             => self::string_list( $row['owned'] ?? null ),
            'admin_only'        => self::flag_or_null( $row['admin_only'] ?? null ),
            'source_items'      => self::fingerprints_or_null( $row['source_items'] ?? null ),
            'linked_by'         => (int) $row['linked_by'],
            'linked_at'         => (string) $row['linked_at'],
            'checked_at'        => self::time_or_null( $row['checked_at'] ),
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,mode:string,type:string,id_ext:string,display_name:string,admin_only:?bool,created_by:int,created_role:string,created_at:string,approved_by:?int,approved_at:?string,steward_shared:bool,reviewed_by:?int,reviewed_at:?string}
     */
    private static function sharing_values( array $row ): array {
        $approved_by = (int) ( $row['approved_by'] ?? 0 );
        $reviewed_by = (int) ( $row['reviewed_by'] ?? 0 );
        return [
            'id'             => (int) $row['id'],
            'mode'           => (string) $row['mode'],
            'type'           => (string) $row['external_type'],
            'id_ext'         => (string) $row['external_id'],
            'display_name'   => (string) $row['display_name'],
            'admin_only'     => self::flag_or_null( $row['admin_only'] ?? null ),
            'created_by'     => (int) $row['created_by'],
            'created_role'   => (string) ( $row['created_role'] ?? '' ),
            'created_at'     => (string) $row['created_at'],
            'approved_by'    => $approved_by > 0 ? $approved_by : null,
            'approved_at'    => self::time_or_null( $row['approved_at'] ?? null ),
            'steward_shared' => 1 === (int) ( $row['steward_shared'] ?? 0 ),
            'reviewed_by'    => $reviewed_by > 0 ? $reviewed_by : null,
            'reviewed_at'    => self::time_or_null( $row['reviewed_at'] ?? null ),
        ];
    }

    /** A stored admin_only: NULL while the provider has not said. */
    private static function flag_or_null( $stored ): ?bool {
        return null === $stored || '' === $stored ? null : (bool) (int) $stored;
    }

    /** An admin_only to store: 1, 0 or NULL, never a PHP boolean. */
    public static function flag( ?bool $value ): ?int {
        return null === $value ? null : ( $value ? 1 : 0 );
    }

    /** @return list<string> A JSON list column of strings; anything else reads as empty. */
    private static function string_list( $stored ): array {
        return array_values( array_map( 'strval', array_filter( IARF_Group_Contacts_Store::decode_list( $stored ), 'is_string' ) ) );
    }

    /** @return array<string,mixed> A JSON object column; anything else reads as empty. */
    private static function decode_object( $stored ): array {
        $decoded = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
        return is_array( $decoded ) ? $decoded : [];
    }

    private static function time_or_null( $stored ): ?string {
        $stored = is_string( $stored ) ? trim( $stored ) : '';
        return '' === $stored || 0 === strpos( $stored, '0000-00-00' ) ? null : $stored;
    }
}
