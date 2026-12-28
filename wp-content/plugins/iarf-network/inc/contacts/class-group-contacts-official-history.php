<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The history of the Network's writes to provider records: one row per
 * update() that changed a record in its source, through a group (a
 * steward's or site administrator's edit), outside any group (a site
 * administrator's route) or by an undo.
 *
 * A row holds the values of exactly the keys written, before and after, in
 * the shapes of contract 3d section 2 (addresses lower-cased, and never one
 * suppressed site-wide or for the row's group), with both revisions, who
 * wrote, in which role and through which route. Rows go
 * after DAYS days, undone or not, and with the records, groups and
 * addresses they hold when those are erased. Storage only: the history
 * service decides who may read and undo.
 */
final class IARF_Group_Contacts_Official_History {
    /** How long a row is kept. */
    public const DAYS = 90;

    /**
     * Record one write. A row is written only for a write whose answer has a
     * revision other than the one read before it; the caller checks that.
     *
     * @param array{group_id:int,contact_id:?int,provider:string,type:string,external_id:string,display_name:string,before:array<string,mixed>,after:array<string,mixed>,revision_before:int,revision_after:int,user_id:int,role:string,via:string,undo_of?:?int} $row
     * @return int|false The new row's id.
     */
    public static function record( array $row ): int|false {
        global $wpdb;
        $group_id = max( 0, (int) $row['group_id'] );
        $contact_id = (int) ( $row['contact_id'] ?? 0 );
        $undo_of = (int) ( $row['undo_of'] ?? 0 );
        $inserted = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'official_history' ), [
            'group_id'        => $group_id,
            'contact_id'      => $contact_id > 0 ? $contact_id : null,
            'provider'        => (string) $row['provider'],
            'external_type'   => (string) $row['type'],
            'external_id'     => (string) $row['external_id'],
            'display_name'    => (string) $row['display_name'],
            'fields_before'   => self::encode( self::without_suppressed( $row['before'], $group_id ) ),
            'fields_after'    => self::encode( self::without_suppressed( $row['after'], $group_id ) ),
            'revision_before' => max( 0, (int) $row['revision_before'] ),
            'revision_after'  => max( 0, (int) $row['revision_after'] ),
            'user_id'         => max( 0, (int) $row['user_id'] ),
            'role'            => (string) $row['role'],
            'via'             => in_array( $row['via'], [ 'app', 'agent', 'api', 'system' ], true ) ? $row['via'] : 'app',
            'created_at'      => IARF_Group_Contacts_Store::now(),
            'undo_of'         => $undo_of > 0 ? $undo_of : null,
        ] );
        return false === $inserted ? false : (int) $wpdb->insert_id;
    }

    /**
     * Record one write that the source has already taken: a failure to
     * record it is logged, naming the group and record, never a value, and
     * the write stands.
     *
     * @param array{group_id:int,contact_id:?int,provider:string,type:string,external_id:string,display_name:string,before:array<string,mixed>,after:array<string,mixed>,revision_before:int,revision_after:int,user_id:int,role:string,via:string,undo_of?:?int} $row
     * @return int|null The new row's id, or null when it was not recorded.
     */
    public static function record_or_log( array $row ): ?int {
        $id = self::record( $row );
        if ( false !== $id ) return $id;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An operator must learn that a write to the source has no history row.
        error_log( sprintf(
            'iarf-network: group contacts: a write to an official record was not recorded in its history (group %d, contact %d, provider %s).',
            (int) $row['group_id'],
            (int) ( $row['contact_id'] ?? 0 ),
            sanitize_key( (string) $row['provider'] )
        ) );
        return null;
    }

    /**
     * The values of these keys in a record's fields, in contract 3d section 2
     * order, addresses lower-cased: what a row keeps of a write.
     *
     * @param array<string,mixed> $fields As IARF_Group_Contacts_Provider_Calls gives them.
     * @param list<string>        $keys
     * @return array<string,mixed>
     */
    public static function values_of( array $fields, array $keys ): array {
        $values = [];
        foreach ( IARF_Group_Contacts_Provider_Calls::WRITE_KEYS as $key ) {
            if ( ! in_array( $key, $keys, true ) || ! array_key_exists( $key, $fields ) ) continue;
            $value = $fields[ $key ];
            if ( 'emails' === $key && is_array( $value ) ) {
                $value = array_values( array_map( static fn( $email ) => strtolower( trim( (string) $email ) ), $value ) );
            }
            $values[ $key ] = $value;
        }
        return $values;
    }

    /**
     * The values with every address suppressed site-wide or for this group
     * (0: site-wide only) left out of emails: such an address is never kept
     * in the history, and so never written back by an undo.
     *
     * @param array<string,mixed> $values As values_of() gives them.
     * @return array<string,mixed>
     */
    public static function without_suppressed( array $values, int $group_id ): array {
        if ( ! isset( $values['emails'] ) || ! is_array( $values['emails'] ) ) return $values;
        $values['emails'] = array_values( array_filter(
            $values['emails'],
            static fn( $email ) => ! IARF_Group_Contacts_Suppression::is_suppressed( max( 0, $group_id ), (string) $email )
        ) );
        return $values;
    }

    /**
     * One row, or null.
     *
     * @return array{id:int,group_id:int,contact_id:?int,provider:string,type:string,external_id:string,display_name:string,before:array<string,mixed>,after:array<string,mixed>,revision_before:int,revision_after:int,user_id:int,role:string,via:string,created_at:string,undo_of:?int,undone_by:?int,undone_at:?string}|null
     */
    public static function get( int $id ): ?array {
        global $wpdb;
        if ( $id <= 0 ) return null;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', IARF_Group_Contacts_Schema::table( 'official_history' ), $id ), ARRAY_A );
        return is_array( $row ) ? self::values( $row ) : null;
    }

    /**
     * Rows newest first, before an id when one is given, of one group when
     * one is given (0 for writes outside any group).
     *
     * @return array{items:list<array<string,mixed>>,next_before_id:?int} next_before_id when more rows follow.
     */
    public static function page( int $limit, ?int $before_id, ?int $group_id ): array {
        global $wpdb;
        $limit = max( 1, $limit );
        $where = '1 = 1';
        $args = [ IARF_Group_Contacts_Schema::table( 'official_history' ) ];
        if ( null !== $before_id ) {
            $where .= ' AND id < %d';
            $args[] = $before_id;
        }
        if ( null !== $group_id ) {
            $where .= ' AND group_id = %d';
            $args[] = $group_id;
        }
        $args[] = $limit + 1;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds fixed conditions with placeholders only, whose values come in the one array.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d", $args ), ARRAY_A );
        $items = array_map( static fn( $row ) => self::values( $row ), (array) $rows );
        $more = count( $items ) > $limit;
        $items = array_slice( $items, 0, $limit );
        return [ 'items' => $items, 'next_before_id' => $more && $items ? $items[ count( $items ) - 1 ]['id'] : null ];
    }

    /**
     * The newest row of each of these provider records, keyed
     * "provider:type:id".
     *
     * @param list<array{provider:string,type:string,external_id:string}> $records
     * @return array<string,int>
     */
    public static function latest_ids( array $records ): array {
        global $wpdb;
        [ $where, $args ] = self::record_conditions( $records );
        if ( '' === $where ) return [];
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds fixed conditions with placeholders only, whose values come in the one array.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT provider, external_type, external_id, MAX(id) AS latest FROM %i WHERE {$where} GROUP BY provider, external_type, external_id", $args ), ARRAY_A );
        $latest = [];
        foreach ( (array) $rows as $row ) {
            $latest[ $row['provider'] . ':' . $row['external_type'] . ':' . $row['external_id'] ] = (int) $row['latest'];
        }
        return $latest;
    }

    /** Mark a row undone by this person now. True when it was not undone and is now. */
    public static function mark_undone( int $id, int $user_id ): bool {
        global $wpdb;
        return 1 === $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET undone_by = %d, undone_at = %s WHERE id = %d AND undone_at IS NULL',
            IARF_Group_Contacts_Schema::table( 'official_history' ),
            max( 0, $user_id ),
            IARF_Group_Contacts_Store::now(),
            $id
        ) );
    }

    /** Delete the rows older than this many days, undone or not. @return int Rows deleted. */
    public static function purge_older_than( int $days ): int {
        global $wpdb;
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE FROM %i WHERE created_at < %s',
            IARF_Group_Contacts_Schema::table( 'official_history' ),
            gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS )
        ) );
        return false === $deleted ? 0 : (int) $deleted;
    }

    /** @param int[] $contact_ids The rows of writes made through these records go. */
    public static function delete_for_contacts( array $contact_ids ): bool {
        $contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ), static fn( $id ) => $id > 0 ) ) );
        if ( ! $contact_ids ) return true;
        return self::delete_where( 'contact_id IN ( ' . implode( ',', $contact_ids ) . ' )' );
    }

    /** Every row of a provider record goes, whatever group it was written through. */
    public static function delete_for_record( string $provider, string $type, string $id ): bool {
        global $wpdb;
        return false !== $wpdb->delete( IARF_Group_Contacts_Schema::table( 'official_history' ), [ 'provider' => $provider, 'external_type' => $type, 'external_id' => $id ] );
    }

    /** The rows of writes made through the group go. */
    public static function delete_for_group( int $group_id ): bool {
        global $wpdb;
        if ( $group_id <= 0 ) return true;
        return false !== $wpdb->delete( IARF_Group_Contacts_Schema::table( 'official_history' ), [ 'group_id' => $group_id ] );
    }

    /**
     * The rows whose values before or after hold this address, oldest
     * first, for the privacy exporter and eraser. Addresses are kept
     * lower-cased, so the match ignores case.
     *
     * @return list<array<string,mixed>>
     */
    public static function rows_with_email( string $email ): array {
        global $wpdb;
        $email = strtolower( trim( $email ) );
        if ( '' === $email ) return [];
        $like = IARF_Group_Contacts_Store::like( $email );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM %i WHERE fields_before LIKE %s ESCAPE '!' OR fields_after LIKE %s ESCAPE '!' ORDER BY id ASC",
            IARF_Group_Contacts_Schema::table( 'official_history' ),
            $like,
            $like
        ), ARRAY_A );
        $held = [];
        foreach ( (array) $rows as $row ) {
            $row = self::values( $row );
            foreach ( [ $row['before'], $row['after'] ] as $values ) {
                if ( in_array( $email, array_map( static fn( $address ) => strtolower( (string) $address ), (array) ( $values['emails'] ?? [] ) ), true ) ) {
                    $held[] = $row;
                    break;
                }
            }
        }
        return $held;
    }

    /**
     * Every row of these provider records, oldest first, whatever group
     * they were written through: for the privacy exporter.
     *
     * @param list<array{provider:string,type:string,external_id:string}> $records
     * @return list<array<string,mixed>>
     */
    public static function rows_for_records( array $records ): array {
        global $wpdb;
        [ $where, $args ] = self::record_conditions( $records );
        if ( '' === $where ) return [];
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds fixed conditions with placeholders only, whose values come in the one array.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id ASC", $args ), ARRAY_A );
        return array_values( array_map( static fn( $row ) => self::values( $row ), (array) $rows ) );
    }

    /**
     * Delete every row of these provider records, whatever group they were
     * written through: for the privacy eraser.
     *
     * @param list<array{provider:string,type:string,external_id:string}> $records
     * @return int|false How many rows went, or false when the storage refused.
     */
    public static function delete_for_records( array $records ): int|false {
        global $wpdb;
        [ $where, $args ] = self::record_conditions( $records );
        if ( '' === $where ) return 0;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds fixed conditions with placeholders only, whose values come in the one array.
        $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$where}", $args ) );
        return false === $deleted ? false : (int) $deleted;
    }

    /** @param int[] $ids */
    public static function delete_ids( array $ids ): bool {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) ) );
        if ( ! $ids ) return true;
        return self::delete_where( 'id IN ( ' . implode( ',', $ids ) . ' )' );
    }

    // --- Internals -------------------------------------------------------

    /**
     * One condition per provider record, joined by OR, with the table name
     * and the records' values to prepare it with; an empty condition for no
     * records.
     *
     * @param list<array{provider:string,type:string,external_id:string}> $records
     * @return array{0:string,1:list<string>}
     */
    private static function record_conditions( array $records ): array {
        $conditions = [];
        $args = [ IARF_Group_Contacts_Schema::table( 'official_history' ) ];
        $seen = [];
        foreach ( $records as $record ) {
            $key = $record['provider'] . ':' . $record['type'] . ':' . $record['external_id'];
            if ( isset( $seen[ $key ] ) ) continue;
            $seen[ $key ] = true;
            $conditions[] = '( provider = %s AND external_type = %s AND external_id = %s )';
            array_push( $args, $record['provider'], $record['type'], $record['external_id'] );
        }
        return [ implode( ' OR ', $conditions ), $args ];
    }

    /** @param string $where Fixed SQL with intval() id lists only. */
    private static function delete_where( string $where ): bool {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'official_history' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The prefixed table name and a list of intval() ids.
        return false !== $wpdb->query( "DELETE FROM {$table} WHERE {$where}" );
    }

    /** @param array<string,mixed> $values */
    private static function encode( array $values ): string {
        return (string) wp_json_encode( (object) $values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /** @return array<string,mixed> A stored JSON object; anything else reads as empty. */
    private static function decode( $stored ): array {
        $decoded = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;
        return is_array( $decoded ) ? $decoded : [];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id:int,group_id:int,contact_id:?int,provider:string,type:string,external_id:string,display_name:string,before:array<string,mixed>,after:array<string,mixed>,revision_before:int,revision_after:int,user_id:int,role:string,via:string,created_at:string,undo_of:?int,undone_by:?int,undone_at:?string}
     */
    private static function values( array $row ): array {
        $contact_id = (int) ( $row['contact_id'] ?? 0 );
        $undo_of = (int) ( $row['undo_of'] ?? 0 );
        $undone_by = (int) ( $row['undone_by'] ?? 0 );
        $undone_at = is_string( $row['undone_at'] ?? null ) && '' !== $row['undone_at'] ? (string) $row['undone_at'] : null;
        return [
            'id'              => (int) $row['id'],
            'group_id'        => (int) $row['group_id'],
            'contact_id'      => $contact_id > 0 ? $contact_id : null,
            'provider'        => (string) $row['provider'],
            'type'            => (string) $row['external_type'],
            'external_id'     => (string) $row['external_id'],
            'display_name'    => (string) $row['display_name'],
            'before'          => self::decode( $row['fields_before'] ),
            'after'           => self::decode( $row['fields_after'] ),
            'revision_before' => (int) $row['revision_before'],
            'revision_after'  => (int) $row['revision_after'],
            'user_id'         => (int) $row['user_id'],
            'role'            => (string) $row['role'],
            'via'             => (string) $row['via'],
            'created_at'      => (string) $row['created_at'],
            'undo_of'         => $undo_of > 0 ? $undo_of : null,
            'undone_by'       => null !== $undone_at && $undone_by > 0 ? $undone_by : null,
            'undone_at'       => $undone_at,
        ];
    }
}
