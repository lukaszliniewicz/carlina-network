<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The history of writes to official records as site administrators read it
 * in Admin > Contacts, and undoing one of them (phase 3e).
 *
 * An undo writes the values a change replaced back to the source, as the
 * site administrator, guarded by the revision the change left: if the
 * record changed since, nothing is written. It is itself a change, recorded
 * like any other, so it can be undone in turn. While the change's group is
 * official and its record still linked to the source record, the undo holds
 * the group's reconcile lock and the record takes the source's answer at
 * once. A change of addresses is not undone while an address it involves,
 * before it or in the record now, may not be recorded: the undo could
 * neither write it back nor leave it out without changing what the change
 * did not change. The provider is never called inside a transaction. The
 * route's permission decides who may read and undo.
 */
final class IARF_Group_Contacts_Official_History_Service {
    public const MAX_LIMIT = 100;

    /**
     * A page of the history, newest first.
     *
     * @return array{items:list<array<string,mixed>>,next_before_id:?int}
     */
    public function page( int $limit, ?int $before_id, ?int $group_id ): array {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return [ 'items' => [], 'next_before_id' => null ];
        $page = IARF_Group_Contacts_Official_History::page( $limit, $before_id, $group_id );
        return [ 'items' => self::items( $page['items'] ), 'next_before_id' => $page['next_before_id'] ];
    }

    /**
     * Undo one change: the values it replaced are written back to the
     * source, and the change is marked undone.
     *
     * @return array{undone:array<string,mixed>,undo:array<string,mixed>|null}|WP_Error
     *         undo is null when the undo itself could not be recorded (the
     *         write stands and is logged).
     */
    public function undo( int $history_id, int $user_id ): array|WP_Error {
        $row = IARF_Group_Contacts_Schema::is_current() ? IARF_Group_Contacts_Official_History::get( $history_id ) : null;
        if ( null === $row ) return self::not_found();
        if ( null !== $row['undone_at'] ) return self::undone_already();
        $provider = IARF_Group_Contacts_Providers::get( $row['provider'] );
        if ( null === $provider ) return IARF_Group_Contacts_Sharing_Service::provider_not_found();
        if ( ! IARF_Group_Contacts_Provider_Calls::writable( $provider ) ) return IARF_Group_Contacts_Official_Records_Service::read_only_refusal( $provider );

        $group_id = $row['group_id'];
        $locked = null !== self::linked_link( $row );
        if ( $locked && ! IARF_Group_Contacts_Reconcile::lock( $group_id, IARF_Group_Contacts_Official_Service::LOCK_WAIT ) ) return IARF_Group_Contacts_Official_Service::busy();
        try {
            $undone = $this->undo_locked( $history_id, $provider, $user_id, $locked );
        } finally {
            if ( $locked ) IARF_Group_Contacts_Reconcile::unlock( $group_id );
        }
        if ( is_wp_error( $undone ) ) return $undone;

        $rows = [];
        foreach ( null !== $undone ? [ $history_id, $undone ] : [ $history_id ] as $id ) {
            $row = IARF_Group_Contacts_Official_History::get( $id );
            if ( null !== $row ) $rows[] = $row;
        }
        $items = self::items( $rows );
        return [ 'undone' => $items[0] ?? [], 'undo' => null !== $undone ? ( $items[1] ?? null ) : null ];
    }

    /**
     * The undo's read, write and records, under the group's lock when
     * $locked.
     *
     * @return int|null|WP_Error The undo's own history row, or null when it
     *                           could not be recorded.
     */
    private function undo_locked( int $history_id, IARF_Group_Contacts_Provider $provider, int $user_id, bool $locked ): int|null|WP_Error {
        // Read again: another undo may have finished while this one waited.
        $row = IARF_Group_Contacts_Official_History::get( $history_id );
        if ( null === $row ) return self::not_found();
        if ( null !== $row['undone_at'] ) return self::undone_already();

        $ref = [ 'type' => $row['type'], 'id' => $row['external_id'] ];
        // A source that cannot answer is unavailable; one without the record, not found.
        $before = IARF_Group_Contacts_Official_Records_Service::read_record( $provider, $ref, IARF_Group_Contacts_Reconcile::SYSTEM_ACTOR );
        if ( is_wp_error( $before ) ) return $before;
        if ( (int) $before['revision'] !== $row['revision_after'] ) return self::changed_since( (int) $before['revision'] );
        if ( array_key_exists( 'emails', $row['before'] ) || array_key_exists( 'emails', $row['after'] ) ) {
            $involved = array_merge( (array) ( $row['before']['emails'] ?? [] ), (array) ( $before['fields']['emails'] ?? [] ) );
            foreach ( $involved as $email ) {
                if ( IARF_Group_Contacts_Suppression::is_suppressed( $row['group_id'], (string) $email ) ) return self::address_unavailable( $provider );
            }
        }

        $keys = array_keys( $row['before'] );
        // A guard: no address suppressed is ever written back.
        $values = IARF_Group_Contacts_Official_History::without_suppressed( $row['before'], $row['group_id'] );
        // The record holds what the change replaced already (the history left
        // out an address suppressed before the change, for one): nothing to
        // put back, and the change stays as it is, not marked undone.
        if ( IARF_Group_Contacts_Official_History::values_of( $before['fields'], $keys ) == $values ) return self::nothing_to_undo();
        $answer = IARF_Group_Contacts_Provider_Calls::update( $provider, $ref, $values, $row['revision_after'], [ 'role' => 'site_admin', 'user_id' => $user_id ] );
        if ( is_wp_error( $answer ) ) {
            if ( 'provider_conflict' === $answer->get_error_code() ) {
                $data = $answer->get_error_data();
                return self::changed_since( (int) ( is_array( $data ) ? ( $data['current_revision'] ?? 0 ) : 0 ) );
            }
            return IARF_Group_Contacts_Official_Records_Service::write_refusal( $answer, $provider, $row['group_id'], $row['provider'], [ 'role' => 'site_admin', 'user_id' => $user_id ] );
        }

        $via = IARF_Group_Contacts_Request_Origin::current();
        // The source took the values without a new revision: it holds them
        // already, so nothing was put back.
        if ( (int) $answer['revision'] === (int) $before['revision'] ) return self::nothing_to_undo();
        $undo_id = IARF_Group_Contacts_Official_History::record_or_log( [
            'group_id'        => $row['group_id'],
            'contact_id'      => $row['contact_id'],
            'provider'        => $row['provider'],
            'type'            => $row['type'],
            'external_id'     => $row['external_id'],
            'display_name'    => (string) $answer['fields']['display_name'],
            'before'          => IARF_Group_Contacts_Official_History::values_of( $before['fields'], $keys ),
            'after'           => IARF_Group_Contacts_Official_History::values_of( $answer['fields'], $keys ),
            'revision_before' => (int) $before['revision'],
            'revision_after'  => (int) $answer['revision'],
            'user_id'         => $user_id,
            'role'            => 'site_admin',
            'via'             => $via,
            'undo_of'         => $row['id'],
        ] );
        IARF_Group_Contacts_Official_History::mark_undone( $row['id'], $user_id );

        // The record the change was made through takes the source's answer
        // now, as the write-through's conflict branch applies one; every
        // group that holds the record brings its own up to date.
        if ( $locked ) {
            $link = self::linked_link( $row );
            if ( null !== $link ) {
                $writer = new IARF_Group_Contacts_Mirror_Writer( $row['group_id'], $row['provider'] );
                $applied = $writer->apply( $answer, IARF_Group_Contacts_Mirror_Writer::item_of( $link ), $link );
                if ( is_wp_error( $applied ) ) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The source took the undo; the group's next reconcile applies it.
                    error_log( sprintf( 'iarf-network: group contacts: an undone change could not be applied to its record yet (group %d, contact %d).', $row['group_id'], (int) $row['contact_id'] ) );
                }
                IARF_Group_Contacts_Store::log_change( $row['group_id'], 'contact', (int) $row['contact_id'], 'official_undone', $keys, $user_id, $via );
            }
        }
        foreach ( IARF_Group_Contacts_Official_Store::holders( $row['provider'], $row['type'], $row['external_id'] ) as $holder => $how ) {
            if ( IARF_Group_Contacts_Official_Store::EXCLUDE !== $how ) IARF_Group_Contacts_Official_Store::mark_due( (int) $holder );
        }
        return $undo_id;
    }

    /**
     * The link of the row's record to its source record, while the row's
     * group is official and the record is still linked to it; else null.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function linked_link( array $row ): ?array {
        $group_id = (int) $row['group_id'];
        $contact_id = (int) ( $row['contact_id'] ?? 0 );
        if ( $group_id <= 0 || $contact_id <= 0 ) return null;
        IARF_Group_Contacts_Official_Store::forget( $group_id );
        if ( ! IARF_Group_Contacts_Official_Store::is_official( $group_id ) ) return null;
        $link = IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id );
        $same = null !== $link && $link['group_id'] === $group_id && IARF_Group_Contacts_Official_Store::LINKED === $link['status']
            && $link['provider'] === $row['provider'] && $link['external_type'] === $row['type'] && $link['external_id'] === $row['external_id'];
        return $same ? $link : null;
    }

    /**
     * Rows as the routes answer them.
     *
     * @param list<array<string,mixed>> $rows As IARF_Group_Contacts_Official_History gives them.
     * @return list<array<string,mixed>>
     */
    public static function items( array $rows ): array {
        if ( ! $rows ) return [];
        $people = [];
        $groups = [];
        $contacts = [];
        foreach ( $rows as $row ) {
            $people[] = $row['user_id'];
            if ( null !== $row['undone_by'] ) $people[] = $row['undone_by'];
            if ( $row['group_id'] > 0 ) $groups[ $row['group_id'] ] = true;
            if ( null !== $row['contact_id'] ) $contacts[] = $row['contact_id'];
        }
        $names = IARF_Group_Contacts_Store::names( $people );
        $person = static fn( ?int $user_id ) => null !== $user_id && isset( $names[ $user_id ] ) ? [ 'id' => $user_id, 'name' => $names[ $user_id ] ] : null;
        foreach ( array_keys( $groups ) as $group_id ) $groups[ $group_id ] = IARF_Group_Contacts_Official_Service::group_name( (int) $group_id );
        $existing = self::existing_contacts( $contacts );
        $latest = IARF_Group_Contacts_Official_History::latest_ids( array_map( static fn( $row ) => [ 'provider' => $row['provider'], 'type' => $row['type'], 'external_id' => $row['external_id'] ], $rows ) );

        $items = [];
        foreach ( $rows as $row ) {
            $fields = array_values( array_filter( IARF_Group_Contacts_Provider_Calls::WRITE_KEYS, static fn( $key ) => array_key_exists( $key, $row['before'] ) || array_key_exists( $key, $row['after'] ) ) );
            $undone = null !== $row['undone_at'];
            $items[] = [
                'id'           => $row['id'],
                'group'        => $row['group_id'] > 0 ? [ 'id' => $row['group_id'], 'name' => (string) $groups[ $row['group_id'] ] ] : null,
                'contact_id'   => null !== $row['contact_id'] && isset( $existing[ $row['contact_id'] ] ) ? $row['contact_id'] : null,
                'provider'     => $row['provider'],
                'type'         => $row['type'],
                'external_id'  => $row['external_id'],
                'display_name' => $row['display_name'],
                'fields'       => $fields,
                'before'       => $row['before'] ? $row['before'] : (object) [],
                'after'        => $row['after'] ? $row['after'] : (object) [],
                'by'           => $person( $row['user_id'] > 0 ? $row['user_id'] : null ),
                'role'         => $row['role'],
                'via'          => $row['via'],
                'at'           => IARF_Group_Contacts_Store::iso( $row['created_at'] ),
                'undo_of'      => $row['undo_of'],
                'undone'       => $undone ? [ 'by' => $person( $row['undone_by'] ), 'at' => IARF_Group_Contacts_Store::iso( $row['undone_at'] ) ] : null,
                'can_undo'     => ! $undone && ( $latest[ $row['provider'] . ':' . $row['type'] . ':' . $row['external_id'] ] ?? 0 ) === $row['id'],
            ];
        }
        return $items;
    }

    /**
     * The ids among these that still have a record, kept as keys.
     *
     * @param int[] $contact_ids
     * @return array<int,true>
     */
    private static function existing_contacts( array $contact_ids ): array {
        global $wpdb;
        $contact_ids = array_values( array_unique( array_filter( array_map( 'intval', $contact_ids ), static fn( $id ) => $id > 0 ) ) );
        if ( ! $contact_ids ) return [];
        $in = implode( ',', $contact_ids );
        $table = IARF_Group_Contacts_Schema::table( 'contacts' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The prefixed table name and a list of intval() contact ids.
        $found = (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE id IN ( {$in} )" );
        return array_fill_keys( array_map( 'intval', $found ), true );
    }

    // --- Refusals --------------------------------------------------------

    public static function not_found(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_history_not_found', __( 'This change is no longer in the history.', 'iarf-network' ), 404 );
    }

    /** The record holds what the change replaced already. */
    public static function nothing_to_undo(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_history_nothing_to_undo', __( 'The record already holds what this change replaced, so there is nothing to undo.', 'iarf-network' ), 409 );
    }

    public static function undone_already(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_history_undone', __( 'This change has already been undone.', 'iarf-network' ), 409 );
    }

    /** An email address the change involves must not be recorded again. */
    public static function address_unavailable( IARF_Group_Contacts_Provider $provider ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_history_address_unavailable',
            /* translators: %s: the name of the source of official records, such as "Example records". */
            sprintf( __( 'This change cannot be undone here, because an email address it involves must not be recorded again. Make any change still needed in %s.', 'iarf-network' ), IARF_Group_Contacts_Official_Records_Service::source_name( $provider ) ),
            409
        );
    }

    public static function changed_since( int $current_revision ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_history_changed_since',
            __( 'This record has changed since, so this change can no longer be undone here.', 'iarf-network' ),
            409,
            [ 'current_revision' => $current_revision ]
        );
    }
}
