<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Shared storage helpers of the group contacts directory: membership facts,
 * audiences, labels with their rules, the change log and transactions.
 *
 * Nothing here decides access. The policy class does; services ask it.
 */
final class IARF_Group_Contacts_Store {

    /**
     * Every action the change log is written with, by the kind of object it names. The change log
     * screen words each one (frontend/src/features/groups/contacts/changeLog.ts), and
     * tests/group_contacts_change_vocabulary_test.php keeps this list in step with that screen's fixture.
     */
    public const CHANGE_ACTIONS = [
        'contact'  => [ 'create', 'update', 'trash', 'restore', 'purge', 'restrict', 'loosen', 'link_add', 'link_remove', 'address_refused', 'erase', 'erased_by_provider', 'written_through', 'relink', 'linked_by_match', 'linked', 'proposed', 'match_ambiguous', 'parent_cycle', 'official_undone', 'official_ended', 'left_scope', 'left_scope_suppressed' ],
        'entry'    => [ 'create', 'update', 'delete', 'restore', 'restrict', 'loosen', 'link_add', 'link_remove' ],
        'label'    => [ 'create', 'update', 'delete' ],
        'settings' => [ 'update', 'edit', 'access_cleared', 'member_cleared', 'official_set', 'official_changed', 'official_ended', 'sharing_include', 'sharing_exclude', 'sharing_request', 'sharing_removed', 'sharing_kept', 'request_approved', 'request_declined', 'request_withdrawn' ],
    ];

    /**
     * Every field a change-log row names: a record's own fields, an entry's, a label's, the contacts
     * settings' and the official designation's. A field the server starts to write goes here too.
     */
    public const CHANGE_FIELDS = [
        'kind', 'display_name', 'sort_name', 'stage', 'parent_id', 'location', 'country', 'website', 'emails', 'phones', 'web_profiles', 'languages', 'contact_guidance', 'notes', 'sources', 'verified_month', 'next_step', 'next_step_due', 'known_by', 'lead_user_id', 'labels', 'affiliations', 'new_organisation', 'restrictions', 'view_audience', 'edit_audience', 'objected', 'links', 'deleted_at',
        'occurred_on', 'summary', 'participants', 'view', 'level',
        'label', 'rank', 'kept_from_external', 'default_person', 'default_organisation', 'view_restricted', 'edit_restricted',
        'restrict_by', 'entry_editing', 'include_inherited', 'api_access', 'api_full_until', 'calendar', 'guidance', 'statement', 'statement_required', 'statement_version', 'statement_accepted', 'audiences', 'manage_audience',
        'provider', 'scopes', 'stewards', 'stewards_share_admin_only',
    ];
    private static $transaction_depth = 0;
    /** @var callable[] Run once the open transaction commits; dropped if it rolls back. */
    private static $after_commit = [];

    public static function now(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    public static function today(): string {
        return gmdate( 'Y-m-d' );
    }

    public static function members_table(): string {
        global $wpdb;
        if ( function_exists( 'buddypress' ) ) {
            $bp = buddypress();
            if ( is_object( $bp ) && isset( $bp->groups->table_name_members ) ) {
                return (string) $bp->groups->table_name_members;
            }
        }
        return $wpdb->prefix . 'bp_groups_members';
    }

    /**
     * What the membership table says about one person in one group.
     *
     * Every row for the pair is read, because a banned row can sit beside a
     * fresh confirmed one after a parent-group sync: a ban always wins here.
     *
     * @return array{confirmed:bool,banned:bool,admin:bool,mod:bool,inherited_only:bool}
     */
    public static function membership_facts( int $group_id, int $user_id ): array {
        global $wpdb;
        $facts = [ 'confirmed' => false, 'banned' => false, 'admin' => false, 'mod' => false, 'inherited_only' => false ];
        if ( $group_id <= 0 || $user_id <= 0 ) return $facts;

        $members = self::members_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT is_admin, is_mod, is_confirmed, is_banned FROM %i WHERE group_id = %d AND user_id = %d",
            $members,
            $group_id,
            $user_id
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            if ( ! empty( $row['is_banned'] ) ) {
                $facts['banned'] = true;
                continue;
            }
            if ( empty( $row['is_confirmed'] ) ) continue;
            $facts['confirmed'] = true;
            if ( ! empty( $row['is_admin'] ) ) $facts['admin'] = true;
            if ( ! empty( $row['is_mod'] ) ) $facts['mod'] = true;
        }
        if ( $facts['banned'] ) {
            $facts['confirmed'] = $facts['admin'] = $facts['mod'] = false;
            return $facts;
        }
        if ( $facts['confirmed'] ) {
            $facts['inherited_only'] = in_array( $user_id, self::inherited_only_ids( $group_id, [ $user_id ] ), true );
        }
        return $facts;
    }

    /**
     * membership_facts() for several people of one group, from one read of the
     * membership table and one of the hierarchy grants.
     *
     * @param int[] $user_ids
     * @return array<int,array{confirmed:bool,banned:bool,admin:bool,mod:bool,inherited_only:bool}>
     */
    public static function membership_facts_for( int $group_id, array $user_ids ): array {
        global $wpdb;
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( $id ) => $id > 0 ) ) );
        $facts = [];
        foreach ( $user_ids as $user_id ) {
            $facts[ $user_id ] = [ 'confirmed' => false, 'banned' => false, 'admin' => false, 'mod' => false, 'inherited_only' => false ];
        }
        if ( $group_id <= 0 || ! $user_ids ) return $facts;

        $in = implode( ',', $user_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() user ids.
            "SELECT user_id, is_admin, is_mod, is_confirmed, is_banned FROM %i WHERE group_id = %d AND user_id IN ( {$in} )",
            self::members_table(),
            $group_id
        ), ARRAY_A );
        foreach ( (array) $rows as $row ) {
            $user_id = (int) $row['user_id'];
            if ( ! isset( $facts[ $user_id ] ) ) continue;
            if ( ! empty( $row['is_banned'] ) ) {
                $facts[ $user_id ]['banned'] = true;
                continue;
            }
            if ( empty( $row['is_confirmed'] ) ) continue;
            $facts[ $user_id ]['confirmed'] = true;
            if ( ! empty( $row['is_admin'] ) ) $facts[ $user_id ]['admin'] = true;
            if ( ! empty( $row['is_mod'] ) ) $facts[ $user_id ]['mod'] = true;
        }
        $confirmed = [];
        foreach ( $facts as $user_id => $one ) {
            if ( $one['banned'] ) {
                $facts[ $user_id ]['confirmed'] = $facts[ $user_id ]['admin'] = $facts[ $user_id ]['mod'] = false;
            } elseif ( $one['confirmed'] ) {
                $confirmed[] = $user_id;
            }
        }
        foreach ( self::inherited_only_ids( $group_id, $confirmed ) as $user_id ) {
            $facts[ $user_id ]['inherited_only'] = true;
        }
        return $facts;
    }

    /**
     * Current members who may hold contacts rights in a group: confirmed, never
     * banned, and direct members unless the group counts inherited ones.
     * Group administrators always count.
     *
     * @return int[]
     */
    public static function current_member_ids( int $group_id, bool $include_inherited ): array {
        global $wpdb;
        if ( $group_id <= 0 ) return [];
        $members = self::members_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT user_id, is_admin, is_confirmed, is_banned FROM %i WHERE group_id = %d",
            $members,
            $group_id
        ), ARRAY_A );
        $confirmed = $admins = $banned = [];
        foreach ( (array) $rows as $row ) {
            $user_id = (int) $row['user_id'];
            if ( ! empty( $row['is_banned'] ) ) {
                $banned[ $user_id ] = true;
            } elseif ( ! empty( $row['is_confirmed'] ) ) {
                $confirmed[ $user_id ] = true;
                if ( ! empty( $row['is_admin'] ) ) $admins[ $user_id ] = true;
            }
        }
        $ids = array_keys( array_diff_key( $confirmed, $banned ) );
        if ( ! $include_inherited && $ids ) {
            $inherited = array_fill_keys( self::inherited_only_ids( $group_id, $ids ), true );
            $ids = array_values( array_filter( $ids, static function ( $id ) use ( $inherited, $admins ) {
                return isset( $admins[ $id ] ) || ! isset( $inherited[ $id ] );
            } ) );
        }
        sort( $ids );
        return array_map( 'intval', $ids );
    }

    /**
     * Which of these members hold their place only through a parent group.
     *
     * @param int[] $user_ids
     * @return int[]
     */
    public static function inherited_only_ids( int $group_id, array $user_ids ): array {
        global $wpdb;
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
        if ( ! $user_ids || ! function_exists( 'iarf_group_hierarchy_grants_table' ) ) return [];
        $grants = iarf_group_hierarchy_grants_table();
        $in = implode( ',', $user_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed grants table and a list of intval() user ids.
            "SELECT user_id, source_type FROM %i WHERE group_id = %d AND user_id IN ( {$in} )",
            $grants,
            $group_id
        ), ARRAY_A );
        $parent = $direct = [];
        foreach ( (array) $rows as $row ) {
            if ( 'parent' === $row['source_type'] ) $parent[ (int) $row['user_id'] ] = true;
            if ( 'direct' === $row['source_type'] ) $direct[ (int) $row['user_id'] ] = true;
        }
        return array_map( 'intval', array_keys( array_diff_key( $parent, $direct ) ) );
    }

    /** @return array{roles:string[],users:int[]} */
    public static function empty_audience(): array {
        return [ 'roles' => [], 'users' => [] ];
    }

    /** @return array{roles:string[],users:int[]} */
    public static function audience( string $object_type, int $object_id, string $capability ): array {
        $all = self::audiences_for( $object_type, [ $object_id ] );
        return $all[ $object_id ][ $capability ] ?? self::empty_audience();
    }

    /**
     * Audiences of several objects of one type.
     *
     * @param int[] $object_ids
     * @return array<int,array<string,array{roles:string[],users:int[]}>> Object id, then right.
     */
    public static function audiences_for( string $object_type, array $object_ids ): array {
        global $wpdb;
        $object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
        if ( ! $object_ids ) return [];
        $table = IARF_Group_Contacts_Schema::table( 'audiences' );
        $in = implode( ',', $object_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed audiences table and a list of intval() object ids.
            "SELECT object_id, capability, principal_type, principal FROM %i WHERE object_type = %s AND object_id IN ( {$in} ) ORDER BY id ASC",
            $table,
            $object_type
        ), ARRAY_A );
        $audiences = [];
        foreach ( (array) $rows as $row ) {
            $object_id = (int) $row['object_id'];
            $capability = (string) $row['capability'];
            $audiences[ $object_id ][ $capability ] = $audiences[ $object_id ][ $capability ] ?? self::empty_audience();
            if ( 'role' === $row['principal_type'] ) {
                $audiences[ $object_id ][ $capability ]['roles'][] = (string) $row['principal'];
            } elseif ( 'user' === $row['principal_type'] ) {
                $audiences[ $object_id ][ $capability ]['users'][] = (int) $row['principal'];
            }
        }
        return $audiences;
    }

    /**
     * Replace one audience. The caller has validated it against the group's
     * current members and decided that the actor may make the change.
     *
     * @param array{roles?:string[],users?:int[]} $audience
     */
    public static function replace_audience( int $group_id, string $object_type, int $object_id, string $capability, array $audience ): bool {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'audiences' );
        if ( false === $wpdb->delete( $table, [ 'object_type' => $object_type, 'object_id' => $object_id, 'capability' => $capability ] ) ) {
            return false;
        }
        $audience = self::normalise_audience( $audience );
        foreach ( $audience['roles'] as $role ) {
            if ( false === $wpdb->insert( $table, [
                'group_id' => $group_id, 'object_type' => $object_type, 'object_id' => $object_id,
                'capability' => $capability, 'principal_type' => 'role', 'principal' => $role,
            ] ) ) return false;
        }
        foreach ( $audience['users'] as $user_id ) {
            if ( false === $wpdb->insert( $table, [
                'group_id' => $group_id, 'object_type' => $object_type, 'object_id' => $object_id,
                'capability' => $capability, 'principal_type' => 'user', 'principal' => (string) $user_id,
            ] ) ) return false;
        }
        return true;
    }

    /** @param int[] $object_ids */
    public static function delete_audiences( string $object_type, array $object_ids ): bool {
        global $wpdb;
        $object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
        if ( ! $object_ids ) return true;
        $table = IARF_Group_Contacts_Schema::table( 'audiences' );
        $in = implode( ',', $object_ids );
        return false !== $wpdb->query( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed audiences table and a list of intval() object ids.
            "DELETE FROM %i WHERE object_type = %s AND object_id IN ( {$in} )",
            $table,
            $object_type
        ) );
    }

    /**
     * Known roles and positive ids only, each once.
     *
     * @param mixed $audience
     * @return array{roles:string[],users:int[]}
     */
    public static function normalise_audience( $audience ): array {
        $audience = is_array( $audience ) ? $audience : [];
        $roles = array_values( array_unique( array_intersect(
            array_map( 'strval', (array) ( $audience['roles'] ?? [] ) ),
            IARF_Group_Contacts_Settings::ROLES
        ) ) );
        $users = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $audience['users'] ?? [] ) ), static function ( $id ) {
            return $id > 0;
        } ) ) );
        sort( $roles );
        sort( $users );
        return [ 'roles' => $roles, 'users' => $users ];
    }

    /**
     * The group's labels with their rules and audiences, keyed by id.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function labels( int $group_id ): array {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'labels' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, group_id, label, `rank`, view_restricted, edit_restricted, kept_from_external, default_person, default_organisation, revision FROM %i WHERE group_id = %d ORDER BY label ASC, id ASC",
            $table,
            $group_id
        ), ARRAY_A );
        $labels = [];
        foreach ( (array) $rows as $row ) {
            $id = (int) $row['id'];
            $labels[ $id ] = [
                'id'                   => $id,
                'group_id'             => (int) $row['group_id'],
                'label'                => (string) $row['label'],
                'rank'                 => max( 0, (int) $row['rank'] ),
                'view_restricted'      => ! empty( $row['view_restricted'] ),
                'edit_restricted'      => ! empty( $row['edit_restricted'] ),
                'kept_from_external'   => ! empty( $row['kept_from_external'] ),
                'default_person'       => ! empty( $row['default_person'] ),
                'default_organisation' => ! empty( $row['default_organisation'] ),
                'revision'             => (int) $row['revision'],
                'view'                 => self::empty_audience(),
                'edit'                 => self::empty_audience(),
            ];
        }
        foreach ( self::audiences_for( 'label', array_keys( $labels ) ) as $id => $by_capability ) {
            foreach ( [ 'view', 'edit' ] as $capability ) {
                if ( isset( $by_capability[ $capability ] ) ) $labels[ $id ][ $capability ] = $by_capability[ $capability ];
            }
        }
        return $labels;
    }

    /**
     * Delete records for good, with everything that hangs on them: addresses,
     * affiliations on either side (the provider's included), history, links,
     * labels, audiences, the link to a provider record and the history of
     * the Network's writes to that record made through these records.
     * Change-log rows stay; they hold ids and field names only. The caller
     * decides whether this may happen and logs it.
     *
     * @param int[] $contact_ids
     */
    public static function purge_contacts( array $contact_ids ): bool {
        global $wpdb;
        $contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ) ) ) );
        if ( ! $contact_ids ) return true;
        $in = implode( ',', $contact_ids );
        $tables = IARF_Group_Contacts_Schema::tables();
        $external = self::table_ready( 'external_links' );
        $history = self::table_ready( 'official_history' );
        return self::transaction( static function () use ( $wpdb, $tables, $in, $external, $history, $contact_ids ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed entries table and a list of intval() contact ids.
            $entry_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$tables['entries']} WHERE contact_id IN ( {$in} )" ) );
            $statements = [
                "DELETE FROM {$tables['links']} WHERE owner_type = 'contact' AND owner_id IN ( {$in} )",
                "DELETE FROM {$tables['audiences']} WHERE object_type = 'contact' AND object_id IN ( {$in} )",
                "DELETE FROM {$tables['emails']} WHERE contact_id IN ( {$in} )",
                "DELETE FROM {$tables['affiliations']} WHERE person_id IN ( {$in} ) OR organisation_id IN ( {$in} )",
                "DELETE FROM {$tables['label_map']} WHERE contact_id IN ( {$in} )",
                "DELETE FROM {$tables['entries']} WHERE contact_id IN ( {$in} )",
                "UPDATE {$tables['contacts']} SET parent_id = NULL WHERE parent_id IN ( {$in} )",
                "DELETE FROM {$tables['contacts']} WHERE id IN ( {$in} )",
            ];
            if ( $external ) {
                array_unshift( $statements, "DELETE FROM {$tables['external_links']} WHERE contact_id IN ( {$in} )" );
            }
            if ( $entry_ids ) {
                $entries_in = implode( ',', $entry_ids );
                array_unshift(
                    $statements,
                    "DELETE FROM {$tables['links']} WHERE owner_type = 'entry' AND owner_id IN ( {$entries_in} )",
                    "DELETE FROM {$tables['audiences']} WHERE object_type = 'entry' AND object_id IN ( {$entries_in} )"
                );
            }
            foreach ( $statements as $statement ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statements above are fixed SQL plus intval() id lists.
                if ( false === $wpdb->query( $statement ) ) {
                    return self::storage_error();
                }
            }
            if ( $history && ! IARF_Group_Contacts_Official_History::delete_for_contacts( $contact_ids ) ) {
                return self::storage_error();
            }
            return true;
        } ) === true;
    }

    /**
     * Delete a group's whole directory: records, labels, audiences, settings,
     * its change log, its own suppression list, the members' acceptances of
     * its statement, and its official designation with its links, includes
     * and excludes, the history of the Network's writes made through the
     * group and the site administrators' notices about its includes and
     * requests. Stewards are audience rows and go with the audiences.
     */
    public static function purge_group( int $group_id ): bool {
        global $wpdb;
        if ( $group_id <= 0 ) return false;
        $tables = IARF_Group_Contacts_Schema::tables();
        $contact_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE group_id = %d", $tables['contacts'], $group_id ) ) );
        if ( ! self::purge_contacts( $contact_ids ) ) return false;
        $sharing_ids = self::table_ready( 'sharing' )
            ? array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE group_id = %d", $tables['sharing'], $group_id ) ) )
            : [];
        $names = [ 'labels', 'audiences', 'changes', 'suppressions', 'settings' ];
        foreach ( [ 'external_links', 'sharing', 'official' ] as $name ) {
            if ( self::table_ready( $name ) ) $names[] = $name;
        }
        if ( self::table_ready( 'official_history' ) && ! IARF_Group_Contacts_Official_History::delete_for_group( $group_id ) ) return false;
        foreach ( $names as $name ) {
            if ( false === $wpdb->delete( $tables[ $name ], [ 'group_id' => $group_id ] ) ) return false;
        }
        if ( self::acknowledgements_exist() && false === $wpdb->delete( $tables['acknowledgements'], [ 'group_id' => $group_id, 'feature' => IARF_Group_Contacts_Settings::STATEMENT_FEATURE ] ) ) {
            return false;
        }
        IARF_Group_Contacts_Settings::forget( $group_id );
        if ( class_exists( 'IARF_Group_Contacts_Official_Store' ) ) IARF_Group_Contacts_Official_Store::forget( $group_id );
        if ( class_exists( 'IARF_Group_Contacts_Official_Notices' ) ) IARF_Group_Contacts_Official_Notices::clear( $sharing_ids );
        return true;
    }

    // --- Acceptances of a group's statement -------------------------------

    /**
     * The versions these people accepted, and when, keyed by user id. Someone
     * who never accepted has no entry.
     *
     * @param int[] $user_ids
     * @return array<int,array{version:int,accepted_at:string}>
     */
    public static function acknowledgements( int $group_id, string $feature, array $user_ids ): array {
        global $wpdb;
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( $id ) => $id > 0 ) ) );
        if ( $group_id <= 0 || ! $user_ids ) return [];
        $in = implode( ',', $user_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() user ids.
            "SELECT user_id, version, accepted_at FROM %i WHERE group_id = %d AND feature = %s AND user_id IN ( {$in} )",
            IARF_Group_Contacts_Schema::table( 'acknowledgements' ),
            $group_id,
            $feature
        ), ARRAY_A );
        $accepted = [];
        foreach ( (array) $rows as $row ) {
            $accepted[ (int) $row['user_id'] ] = [ 'version' => max( 0, (int) $row['version'] ), 'accepted_at' => (string) $row['accepted_at'] ];
        }
        return $accepted;
    }

    /**
     * Record that a member accepted this version: one row per member, the
     * latest version only. Accepting the version already held changes nothing
     * and keeps its date.
     *
     * @return array{version:int,accepted_at:string,changed:bool}|WP_Error
     */
    public static function accept_statement( int $group_id, string $feature, int $user_id, int $version ) {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'acknowledgements' );
        $held = self::acknowledgements( $group_id, $feature, [ $user_id ] )[ $user_id ] ?? null;
        if ( null !== $held && $held['version'] === $version ) {
            return $held + [ 'changed' => false ];
        }
        $now = self::now();
        if ( null === $held ) {
            $written = $wpdb->insert( $table, [
                'group_id'    => $group_id,
                'feature'     => $feature,
                'user_id'     => $user_id,
                'version'     => $version,
                'accepted_at' => $now,
            ] );
        } else {
            $written = $wpdb->update( $table, [ 'version' => $version, 'accepted_at' => $now ], [ 'group_id' => $group_id, 'feature' => $feature, 'user_id' => $user_id ] );
        }
        if ( false === $written ) return self::storage_error();
        return [ 'version' => $version, 'accepted_at' => $now, 'changed' => true ];
    }

    /**
     * Forget what a person accepted in one group, or in every group when the
     * group id is 0.
     *
     * @return int|false Rows deleted.
     */
    public static function forget_acknowledgements( int $group_id, int $user_id ) {
        global $wpdb;
        if ( $user_id <= 0 || ! self::acknowledgements_exist() ) return 0;
        $where = [ 'user_id' => $user_id ];
        if ( $group_id > 0 ) $where['group_id'] = $group_id;
        return $wpdb->delete( IARF_Group_Contacts_Schema::table( 'acknowledgements' ), $where );
    }

    /**
     * Whether the acceptances table is there to clear. It is new in version
     * 2: while an upgrade has not created it there is nothing in it, and a
     * clean-up that also takes away named access must not fail for its sake.
     * Asked of the database only while the schema is not current.
     */
    public static function acknowledgements_exist(): bool {
        return self::table_ready( 'acknowledgements' );
    }

    /**
     * Whether a table added since version 1 is there to read or clear: a
     * clean-up that runs while an upgrade has not created it yet must not fail
     * for its sake, as there is nothing in it. Asked of the database only
     * while the schema is not current.
     */
    public static function table_ready( string $name ): bool {
        return IARF_Group_Contacts_Schema::is_current() || IARF_Group_Contacts_Schema::has_table( $name );
    }

    /**
     * A LIKE pattern matching text that contains the term. Use it with
     * "LIKE %s ESCAPE '!'": an exclamation mark is the same single character
     * to MariaDB and to the tests' SQLite, unlike a backslash.
     */
    public static function like( string $term ): string {
        return '%' . str_replace( [ '!', '%', '_' ], [ '!!', '!%', '!_' ], $term ) . '%';
    }

    /** A stored UTC date and time as ISO 8601, or null. */
    public static function iso( $stored ): ?string {
        $stored = is_string( $stored ) ? trim( $stored ) : '';
        if ( '' === $stored || 0 === strpos( $stored, '0000-00-00' ) ) return null;
        return str_replace( ' ', 'T', $stored ) . 'Z';
    }

    /**
     * Names for the people a response mentions, keyed by id. A deleted
     * account has no entry. `member` says whether the person is a current
     * member of the group, so the app can show "former member".
     *
     * @param int[] $user_ids
     * @return array<int,array{id:int,name:string,member:bool}>
     */
    public static function people( int $group_id, array $user_ids ): array {
        $names = self::names( $user_ids );
        if ( ! $names ) return [];
        $settings = IARF_Group_Contacts_Settings::get( $group_id );
        $members = array_fill_keys( self::current_member_ids( $group_id, ! empty( $settings['include_inherited'] ) ), true );
        $people = [];
        foreach ( $names as $user_id => $name ) {
            $people[ $user_id ] = [
                'id'     => $user_id,
                'name'   => $name,
                'member' => isset( $members[ $user_id ] ),
            ];
        }
        return $people;
    }

    /**
     * Display names keyed by id, the accounts and their profile names read
     * for the whole list at once rather than one person at a time. A deleted
     * account has no entry.
     *
     * @param int[] $user_ids
     * @return array<int,string>
     */
    public static function names( array $user_ids ): array {
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
        if ( ! $user_ids ) return [];
        if ( function_exists( 'cache_users' ) ) cache_users( $user_ids );
        if ( function_exists( 'bp_core_get_user_displaynames' ) ) bp_core_get_user_displaynames( $user_ids );
        $names = [];
        foreach ( $user_ids as $user_id ) {
            $user = get_userdata( $user_id );
            if ( ! is_object( $user ) ) continue;
            $name = function_exists( 'bp_core_get_user_displayname' ) ? (string) bp_core_get_user_displayname( $user_id ) : '';
            $names[ $user_id ] = '' !== $name ? $name : (string) $user->display_name;
        }
        return $names;
    }

    // --- Errors every contacts route answers with ------------------------

    /** @param array<string,mixed> $extra */
    public static function error( string $code, string $message, int $status, array $extra = [] ): WP_Error {
        return new WP_Error( $code, $message, [ 'status' => $status ] + $extra );
    }

    /** A record, entry, label or link that does not exist, belongs to another group or is hidden from the caller. */
    public static function not_found(): WP_Error {
        return self::error( 'contacts_not_found', __( 'This does not exist, or you cannot see it.', 'iarf-network' ), 404 );
    }

    /** @param array<string,mixed> $extra Such as a policy's loosen_refusal(). */
    public static function forbidden( array $extra = [] ): WP_Error {
        return self::error( 'contacts_forbidden', __( 'You are not allowed to do this in this group\'s contacts.', 'iarf-network' ), 403, $extra );
    }

    /** Someone else saved first. Only for something the caller can see. */
    public static function conflict( int $current_revision ): WP_Error {
        return self::error( 'contacts_conflict', __( 'Someone else changed this in the meantime. Reload it and try again.', 'iarf-network' ), 409, [ 'current_revision' => $current_revision ] );
    }

    /** @param string $field The request field at fault. */
    public static function invalid( string $field, string $message ): WP_Error {
        return self::error( 'contacts_invalid', $message, 400, [ 'field' => $field ] );
    }

    /** A value outside its schema, in the shape WordPress gives a REST argument that fails validation. */
    public static function invalid_param( string $param, string $message ): WP_Error {
        return self::error( 'rest_invalid_param', $message, 400, [ 'params' => [ $param => $message ] ] );
    }

    /**
     * One neutral answer for an address that is suppressed or belongs to a
     * record the caller cannot see. It never says which.
     */
    public static function address_unavailable(): WP_Error {
        return self::error( 'contacts_address_unavailable', __( 'This address cannot be added here. A manager of this group\'s contacts can tell you more.', 'iarf-network' ), 409 );
    }

    /** A record, member or meeting named in a request that does not exist in this group or is hidden from the caller. */
    public static function reference_unknown( string $field ): WP_Error {
        return self::error( 'contacts_reference_unknown', __( 'Something this refers to does not exist in this group.', 'iarf-network' ), 400, [ 'field' => $field ] );
    }

    public static function storage_error(): WP_Error {
        return self::error( 'contacts_storage_unavailable', __( 'Contacts could not be saved. Please try again.', 'iarf-network' ), 503 );
    }

    // --- Cleaning request values -----------------------------------------

    /** One line of plain text, or a WP_Error naming the field when it is too long. */
    public static function clean_line( $value, int $max, string $field ) {
        $value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
        return self::length( $value ) > $max ? self::too_long( $field, $max ) : $value;
    }

    /**
     * Plain text that may run over several lines, stored as typed, or a WP_Error naming the field when
     * it is too long. Angle brackets and percent signs stay: every output that prints the text escapes it.
     */
    public static function clean_text( $value, int $max, string $field ) {
        $value = is_scalar( $value ) ? wp_check_invalid_utf8( (string) $value, true ) : '';
        $value = str_replace( [ "\r\n", "\r" ], "\n", $value );
        $value = trim( (string) preg_replace( '/(?![\t\n])\p{Cc}/u', '', $value ) );
        return self::length( $value ) > $max ? self::too_long( $field, $max ) : $value;
    }

    /** A calendar date as YYYY-MM-DD, null for none, or a WP_Error. */
    public static function clean_date( $value, string $field ) {
        if ( null === $value || '' === $value ) return null;
        $value = is_string( $value ) ? trim( $value ) : '';
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );
        if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
            return self::invalid( $field, __( 'Give the date as year, month and day.', 'iarf-network' ) );
        }
        return $value;
    }

    /**
     * Ids of accounts that exist, each once, or a WP_Error when one does not
     * or there are too many.
     *
     * @return int[]|WP_Error
     */
    public static function clean_user_ids( $value, int $max, string $field, array $already_named = [] ) {
        $ids = array_values( array_unique( array_map( 'intval', is_array( $value ) ? $value : [] ) ) );
        if ( count( $ids ) > $max ) {
            /* translators: %d: the largest number of people that may be named. */
            return self::invalid( $field, sprintf( __( 'Name at most %d people.', 'iarf-network' ), $max ) );
        }
        $already_named = array_map( 'intval', $already_named );
        foreach ( $ids as $id ) {
            if ( $id <= 0 || ! is_object( get_userdata( $id ) ) ) return self::reference_unknown( $field );
            // Only approved accounts can be named, so an id never turns up the
            // name of an applicant. Someone already named may stay after their
            // account changes. Pending and missing answer alike.
            if ( ! in_array( $id, $already_named, true ) && ! self::approved_account( $id ) ) return self::reference_unknown( $field );
        }
        sort( $ids );
        return $ids;
    }

    public static function approved_account( int $user_id ): bool {
        return function_exists( 'iarf_user_is_approved' ) && iarf_user_is_approved( $user_id );
    }

    /** A JSON list column as an array; anything else stored there reads as empty. */
    public static function decode_list( $stored ): array {
        $list = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
        return is_array( $list ) ? array_values( $list ) : [];
    }

    private static function length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
    }

    private static function too_long( string $field, int $max ): WP_Error {
        /* translators: %d: the largest number of characters allowed. */
        return self::invalid( $field, sprintf( __( 'This is too long: use at most %d characters.', 'iarf-network' ), $max ) );
    }

    /**
     * Record who changed which fields. Names of fields and ids only: a value
     * or an address never enters the log.
     *
     * @param string[] $fields
     * @return int|false The new row's id, which a notice of the change uses
     *                   once, or false when the row was not written.
     */
    public static function log_change( int $group_id, string $object_type, ?int $object_id, string $action, array $fields, int $user_id, string $via ) {
        global $wpdb;
        $fields = array_values( array_unique( array_filter( array_map( 'sanitize_key', $fields ) ) ) );
        $written = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'changes' ), [
            'group_id'       => $group_id,
            'object_type'    => sanitize_key( $object_type ),
            'object_id'      => $object_id,
            'action'         => sanitize_key( $action ),
            'changed_fields' => implode( ',', $fields ),
            'via'            => in_array( $via, [ 'app', 'agent', 'api', 'system' ], true ) ? $via : 'app',
            'user_id'        => max( 0, $user_id ),
            'created_at'     => self::now(),
        ] );
        return false === $written ? false : (int) $wpdb->insert_id;
    }

    /**
     * Where a failed write was raised: class, file and line. The message is
     * left out, since it may hold a record's text.
     */
    private static function log_failure( Throwable $failure ): void {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An operator must learn why a contacts write failed.
        error_log( sprintf( 'iarf-network: contacts write failed: %s at %s:%d', get_class( $failure ), $failure->getFile(), $failure->getLine() ) );
    }

    /** Whether a transaction this plugin opened is open in this request. */
    public static function in_transaction(): bool {
        return self::$transaction_depth > 0;
    }

    /**
     * Run a multi-table write as one transaction.
     *
     * The operation returns its result; a WP_Error or an exception rolls
     * everything back. A nested call joins the transaction already open.
     *
     * @return mixed The operation's result, or a WP_Error.
     */
    public static function transaction( callable $operation ) {
        global $wpdb;
        if ( self::$transaction_depth > 0 ) {
            return $operation();
        }
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return self::storage_error();
        }
        self::$transaction_depth = 1;
        try {
            $result = $operation();
        } catch ( Throwable $failure ) {
            self::log_failure( $failure );
            $result = self::storage_error();
        } finally {
            self::$transaction_depth = 0;
        }
        $after = self::$after_commit;
        self::$after_commit = [];
        if ( is_wp_error( $result ) ) {
            $wpdb->query( 'ROLLBACK' );
            return $result;
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return self::storage_error();
        }
        foreach ( $after as $callback ) $callback();
        return $result;
    }

    /**
     * Run $callback once the transaction open now has committed, or at once
     * when none is open. If that transaction rolls back, nothing queued for it runs.
     */
    public static function after_commit( callable $callback ): void {
        if ( self::$transaction_depth > 0 ) {
            self::$after_commit[] = $callback;
            return;
        }
        $callback();
    }
}
