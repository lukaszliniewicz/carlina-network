<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The site-wide side of group contacts, for site administrators: whether the
 * site offers contacts to its groups, whether erased and objecting people are
 * kept out, where the suppression key comes from, and which groups use
 * contacts, how much they hold and who has access.
 *
 * Switching contacts off hides every group's directory and keeps its data;
 * switching suppression off stops checking the stored hashes and keeps them.
 * Neither deletes anything. The two switches stay the options phase 1 reads,
 * so a site that set them with WP-CLI keeps its values; this service adds a
 * revision and who changed them last. A third switch lets the administrators'
 * agents change what official groups hold; it too changes in the app only.
 */
final class IARF_Group_Contacts_Site_Service {
    public const META_OPTION = 'iarf_group_contacts_site';
    private const GROUP_LIMIT = 200;

    /** The switches update() accepts, each to its option. */
    private const SWITCHES = [
        'available'          => IARF_Group_Contacts_Settings::SITE_OPTION,
        'suppression'        => IARF_Group_Contacts_Settings::SUPPRESSION_OPTION,
        'agents_site_routes' => IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION,
    ];

    /** @return array<string,mixed> */
    public function get(): array {
        $meta = self::meta();
        $usage = $this->usage();
        $key = IARF_Group_Contacts_Suppression::key_status();
        $updated_by = null;
        if ( $meta['updated_by'] > 0 ) {
            $user = get_userdata( $meta['updated_by'] );
            $updated_by = [
                'id'   => $meta['updated_by'],
                'name' => $user ? (string) $user->display_name : '',
            ];
        }
        $current = IARF_Group_Contacts_Schema::is_current();
        return [
            'revision'           => $meta['revision'],
            'available'          => IARF_Group_Contacts_Settings::site_available(),
            // Contacts stay closed until the tables are at this version.
            'schema_current'     => $current,
            'schema_missing'     => $current ? [] : IARF_Group_Contacts_Schema::missing(),
            'suppression'        => [
                'enabled'                => IARF_Group_Contacts_Settings::suppression_enabled(),
                'available'              => IARF_Group_Contacts_Suppression::available(),
                'key'                    => $key['source'],
                'dedicated_key_rejected' => $key['dedicated_rejected'],
                'kept_out'               => IARF_Group_Contacts_Suppression::counts(),
            ],
            'groups'             => $usage['groups'],
            'totals'             => $usage['totals'],
            'updated_by'         => $updated_by,
            'updated_at'         => IARF_Group_Contacts_Store::iso( $meta['updated_at'] ),
            'agents_site_routes' => IARF_Group_Contacts_Settings::agents_site_routes(),
            'providers'          => $this->providers(),
        ];
    }

    /**
     * Change the switches if nobody changed them since the caller read them.
     * Only `available`, `suppression` and `agents_site_routes` are accepted,
     * as booleans. Suppression stays on while any group is official.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>|WP_Error
     */
    public function update( int $expected_revision, array $changes, int $user_id ): array|WP_Error {
        foreach ( array_keys( $changes ) as $field ) {
            if ( ! isset( self::SWITCHES[ $field ] ) ) {
                return IARF_Group_Contacts_Store::invalid(
                    (string) $field,
                    __( 'Only whether contacts are offered, whether erased people are kept out and what agents may change can be changed here.', 'iarf-network' )
                );
            }
            if ( ! is_bool( $changes[ $field ] ) ) {
                return IARF_Group_Contacts_Store::invalid( (string) $field, __( 'Send true or false.', 'iarf-network' ) );
            }
        }
        if ( ! $changes ) {
            return IARF_Group_Contacts_Store::invalid( 'available', __( 'Nothing to change was sent.', 'iarf-network' ) );
        }

        $meta = self::meta();
        if ( $expected_revision !== $meta['revision'] ) {
            return IARF_Group_Contacts_Store::conflict( $meta['revision'] );
        }
        // Official records rest on the suppression list: a mirror must never
        // bring back an address someone asked to have kept out.
        if ( false === ( $changes['suppression'] ?? null ) && IARF_Group_Contacts_Schema::is_current() && IARF_Group_Contacts_Official_Store::any() ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_suppression_official',
                __( 'Some groups hold official records, which rely on keeping erased people out. End their official status before switching this off.', 'iarf-network' ),
                409,
                [ 'field' => 'suppression' ]
            );
        }

        foreach ( self::SWITCHES as $field => $option ) {
            if ( array_key_exists( $field, $changes ) ) update_option( $option, $changes[ $field ] ? '1' : '0', true );
        }
        update_option( self::META_OPTION, [
            'revision'   => $meta['revision'] + 1,
            'updated_by' => max( 0, $user_id ),
            'updated_at' => IARF_Group_Contacts_Store::now(),
        ], false );

        return $this->get();
    }

    /** @return array{revision:int,updated_by:int,updated_at:string} */
    private static function meta(): array {
        $stored = get_option( self::META_OPTION, [] );
        $stored = is_array( $stored ) ? $stored : [];
        return [
            'revision'   => max( 0, (int) ( $stored['revision'] ?? 0 ) ),
            'updated_by' => max( 0, (int) ( $stored['updated_by'] ?? 0 ) ),
            'updated_at' => (string) ( $stored['updated_at'] ?? '' ),
        ];
    }

    /**
     * Groups that turned contacts on or still hold records, with their counts.
     * A group can hold records with contacts turned off: they stay hidden
     * until it is turned on again or the group is deleted.
     *
     * @return array{groups:array<int,array<string,mixed>>,totals:array<string,int>}
     */
    private function usage(): array {
        global $wpdb;
        $by_group = [];

        $meta_table = $this->groupmeta_table();
        if ( '' !== $meta_table ) {
            $enabled = $wpdb->get_col( $wpdb->prepare(
                "SELECT group_id FROM %i WHERE meta_key = %s AND meta_value = %s",
                $meta_table,
                IARF_Group_Contacts_Settings::FEATURE_META,
                '1'
            ) );
            foreach ( (array) $enabled as $group_id ) {
                $by_group[ (int) $group_id ] = [ 'enabled' => true, 'records' => 0, 'trashed' => 0 ];
            }
        }

        // Official groups are always listed, even with nothing in them yet.
        $official = IARF_Group_Contacts_Schema::is_current() ? IARF_Group_Contacts_Official_Store::all() : [];
        foreach ( array_keys( $official ) as $group_id ) {
            $by_group[ $group_id ] = ( $by_group[ $group_id ] ?? [ 'enabled' => false ] ) + [ 'records' => 0, 'trashed' => 0 ];
        }

        $counts = $wpdb->get_results( $wpdb->prepare(
            "SELECT group_id, SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS records, SUM(CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END) AS trashed FROM %i GROUP BY group_id",
            IARF_Group_Contacts_Schema::table( 'contacts' )
        ), ARRAY_A );
        foreach ( (array) $counts as $row ) {
            $group_id = (int) $row['group_id'];
            $by_group[ $group_id ] = ( $by_group[ $group_id ] ?? [ 'enabled' => false ] ) + [ 'records' => 0, 'trashed' => 0 ];
            $by_group[ $group_id ]['records'] = (int) $row['records'];
            $by_group[ $group_id ]['trashed'] = (int) $row['trashed'];
        }

        $totals = [ 'groups_enabled' => 0, 'records' => 0, 'trashed' => 0 ];
        $groups = [];
        foreach ( $by_group as $group_id => $usage ) {
            $totals['groups_enabled'] += $usage['enabled'] ? 1 : 0;
            $totals['records'] += $usage['records'];
            $totals['trashed'] += $usage['trashed'];
            $group = function_exists( 'groups_get_group' ) ? groups_get_group( $group_id ) : null;
            $groups[] = [
                'id'       => $group_id,
                'name'     => is_object( $group ) && ! empty( $group->name ) ? (string) $group->name : '',
                'slug'     => is_object( $group ) && ! empty( $group->slug ) ? (string) $group->slug : '',
                'enabled'  => $usage['enabled'],
                'records'  => $usage['records'],
                'trashed'  => $usage['trashed'],
                'official' => $official[ $group_id ] ?? null,
            ];
        }
        // Official groups first, so the limit below never drops one.
        usort( $groups, static fn( array $a, array $b ): int => [ null !== $b['official'], $b['enabled'], $b['records'], $a['name'] ] <=> [ null !== $a['official'], $a['enabled'], $a['records'], $b['name'] ] );

        $groups = array_slice( $groups, 0, self::GROUP_LIMIT );
        $group_ids = array_map( 'intval', array_column( $groups, 'id' ) );
        $admins = $this->admins( $group_ids );
        // Who has access, the levels and the agent and statement settings come
        // from the version 2 tables: left out until those are complete.
        $current = IARF_Group_Contacts_Schema::is_current();
        $levels = $current ? $this->levels( $group_ids ) : [];
        foreach ( $groups as &$group ) {
            $id = (int) $group['id'];
            $group += $current
                ? $this->access( $id, $levels[ $id ] ?? [], (int) $group['records'], $admins[ $id ] ?? [] )
                : [ 'admins' => $admins[ $id ] ?? [] ];
        }
        unset( $group );

        return [ 'groups' => $groups, 'totals' => $totals ];
    }

    /**
     * Who has access to one group's contacts, computed from the policy: how
     * many members would open them with contacts on (the statement aside),
     * the live records at each level and at none, the group admins and the
     * agent and statement settings.
     *
     * @param array<int,array{rank:int,name:string,records:int}> $levels
     * @param array<int,array{id:int,name:string}>               $admins
     * @return array<string,mixed>
     */
    private function access( int $group_id, array $levels, int $records, array $admins ): array {
        $settings = IARF_Group_Contacts_Settings::get( $group_id );
        $member_ids = IARF_Group_Contacts_Store::current_member_ids( $group_id, ! empty( $settings['include_inherited'] ) );
        $viewers = 0;
        foreach ( IARF_Group_Contacts_Policy::for_members( $group_id, $member_ids, IARF_Group_Contacts_Request_Origin::APP, true ) as $policy ) {
            if ( $policy->would_view() ) ++$viewers;
        }

        $levelled = array_sum( array_column( $levels, 'records' ) );
        return [
            'viewers'            => $viewers,
            'levels'             => array_values( $levels ),
            'general_records'    => max( 0, $records - $levelled ),
            'admins'             => $admins,
            'api_access'         => (string) $settings['api_access'],
            'api_full_until'     => IARF_Group_Contacts_Store::iso( $settings['api_full_until'] ?? null ),
            'statement_required' => ! empty( $settings['statement_required'] ),
        ];
    }

    /**
     * The admins of the listed groups, by group, in one query, with every
     * name read at once. A deleted account is left out.
     *
     * @param int[] $group_ids
     * @return array<int,array<int,array{id:int,name:string}>>
     */
    private function admins( array $group_ids ): array {
        global $wpdb;
        if ( ! $group_ids ) return [];
        $members = IARF_Group_Contacts_Store::members_table();
        $in = implode( ',', array_map( 'intval', $group_ids ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- BuddyPress's own table name and a list of intval() ids.
        $rows = (array) $wpdb->get_results( "SELECT group_id, user_id FROM {$members} WHERE group_id IN ( {$in} ) AND is_admin = 1 AND is_confirmed = 1 AND is_banned = 0 ORDER BY group_id ASC, user_id ASC", ARRAY_A );
        $names = IARF_Group_Contacts_Store::names( array_column( $rows, 'user_id' ) );
        $admins = [];
        foreach ( $rows as $row ) {
            $user_id = (int) $row['user_id'];
            if ( isset( $names[ $user_id ] ) ) $admins[ (int) $row['group_id'] ][] = [ 'id' => $user_id, 'name' => $names[ $user_id ] ];
        }
        return $admins;
    }

    /**
     * The levels of the listed groups, lowest first, with their live records,
     * in one query. A record carries one level at most.
     *
     * @param int[] $group_ids
     * @return array<int,array<int,array{rank:int,name:string,records:int}>>
     */
    private function levels( array $group_ids ): array {
        global $wpdb;
        $group_ids = array_values( array_filter( array_map( 'intval', $group_ids ) ) );
        if ( ! $group_ids ) return [];
        $labels = IARF_Group_Contacts_Schema::table( 'labels' );
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $group_ids );
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table names and a list of intval() group ids.
            "SELECT l.group_id, l.`rank`, l.label, COUNT(c.id) AS records FROM {$labels} l LEFT JOIN {$map} lm ON lm.label_id = l.id LEFT JOIN {$contacts} c ON c.id = lm.contact_id AND c.deleted_at IS NULL WHERE l.group_id IN ( {$in} ) AND l.`rank` > 0 GROUP BY l.id, l.group_id, l.`rank`, l.label ORDER BY l.group_id ASC, l.`rank` ASC",
            ARRAY_A
        );
        $levels = [];
        foreach ( (array) $rows as $row ) {
            $levels[ (int) $row['group_id'] ][] = [
                'rank'    => (int) $row['rank'],
                'name'    => (string) $row['label'],
                'records' => (int) $row['records'],
            ];
        }
        return $levels;
    }

    /** @return list<array{key:string,name:string}> The registered sources of official records. */
    private function providers(): array {
        $providers = [];
        foreach ( IARF_Group_Contacts_Providers::all() as $key => $provider ) {
            $providers[] = [ 'key' => (string) $key, 'name' => IARF_Group_Contacts_Provider_Calls::labels( $provider )['name'] ];
        }
        return $providers;
    }

    private function groupmeta_table(): string {
        if ( ! function_exists( 'buddypress' ) ) return '';
        $groups = buddypress()->groups ?? null;
        return is_object( $groups ) && ! empty( $groups->table_name_groupmeta ) ? (string) $groups->table_name_groupmeta : '';
    }
}
