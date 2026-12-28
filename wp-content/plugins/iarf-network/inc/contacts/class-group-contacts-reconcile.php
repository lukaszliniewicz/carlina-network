<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps an official group's mirrors in step with its provider.
 *
 * One code path: the end of a request that received a change event, the
 * cron job, the nightly pass, WP-CLI and a site administrator's "run now"
 * all come through run_group(). It reads what the group holds with one
 * index() call, compares the set and the revisions with the group's links,
 * fetches only what differs, in batches within a budget, and writes each
 * record in its own transaction. The provider is called only from here,
 * never inside a transaction.
 *
 * It never removes a mirror because of a provider error, an unknown scope or
 * an empty answer while the group has linked mirrors: it flags the group
 * (its status and detail) instead.
 */
final class IARF_Group_Contacts_Reconcile {
    public const CRON_HOOK = 'iarf_group_contacts_reconcile';
    /** Seconds from a change that owes a reconcile to the cron run that takes it. */
    public const CHANGE_DELAY = 30;
    private const CRON_ERASURES = 200;
    private const CRON_GROUPS = 20;
    private const CRON_BUDGET = 200;
    private const CRON_SECONDS = 40;
    private const CRON_AGAIN = 60;
    private const BACKOFF_SECONDS = 60;
    private const BACKOFF_MAX = 3600;
    private const SUPPRESSED_REFS = 50;
    private const SKIPPED_REMEMBERED = 500;
    public const SYSTEM_ACTOR = [ 'role' => 'system', 'user_id' => 0 ];

    public static function register_hooks(): void {
        add_action( self::CRON_HOOK, [ __CLASS__, 'cron' ] );
    }

    /**
     * Reconcile one group, fetching at most $budget records.
     *
     * Status: ok, incomplete (records left for the next run), unknown_scopes,
     * empty_answer, provider_unavailable, provider_missing; busy when another
     * run holds the group, not_official, or schema_incomplete while the
     * tables are not at their version. `remaining` says whether a reconcile
     * is still owed.
     *
     * @return array{status:string,remaining:bool,counts:array<string,int>}
     */
    public static function run_group( int $group_id, int $budget ): array {
        $counts = IARF_Group_Contacts_Official_Store::empty_detail()['counts'];
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return self::summary( 'schema_incomplete', false, $counts );
        if ( $group_id <= 0 ) return self::summary( 'not_official', false, $counts );

        if ( ! self::lock( $group_id, 0 ) ) return self::summary( 'busy', true, $counts );
        try {
            return self::run_locked( $group_id, max( 0, $budget ) );
        } catch ( \Throwable $failure ) {
            IARF_Group_Contacts_Providers::log_once( 'reconcile:' . $group_id, 'iarf-network: group contacts: the reconcile of group ' . $group_id . ' stopped (' . get_class( $failure ) . ').' );
            try {
                $official = IARF_Group_Contacts_Official_Store::get( $group_id );
                if ( null !== $official ) {
                    return self::back_off( $official, 'incomplete', 'storage_unavailable', IARF_Group_Contacts_Official_Store::empty_detail(), $official['scope_labels'] );
                }
            } catch ( \Throwable $ignored ) {
                // The database is failing: the nightly pass marks the group due again.
                unset( $ignored );
            }
            return self::summary( 'incomplete', true, $counts );
        } finally {
            self::unlock( $group_id );
        }
    }

    /**
     * Take the group's reconcile lock, waiting at most $wait seconds. Whoever
     * changes what an official group holds outside a run (ending its official
     * status) takes it too, so a run never writes half-way through that.
     */
    public static function lock( int $group_id, int $wait ): bool {
        global $wpdb;
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $group_id ), max( 0, $wait ) ) );
    }

    public static function unlock( int $group_id ): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $group_id ) ) );
    }

    /**
     * A linked mirror leaves the group: to the trash, marked as no longer
     * shared, its link kept. The reconcile's departure, and the one ending a
     * group's official status uses with action official_ended.
     *
     * @param array<string,mixed> $link As IARF_Group_Contacts_Official_Store gives it.
     * @return true|WP_Error
     */
    public static function depart( int $group_id, array $link, string $action ): bool|WP_Error {
        $writer = new IARF_Group_Contacts_Mirror_Writer( $group_id, (string) $link['provider'] );
        return $writer->depart( $link, $action );
    }

    private static function lock_name( int $group_id ): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_gc_reconcile_' . $group_id;
    }

    /**
     * Runs due groups (due_at <= now), oldest first. With $until, starts no
     * group after that time (microtime).
     *
     * @return int groups run
     */
    public static function run_due( int $max_groups, int $budget, ?float $until = null ): int {
        if ( $max_groups <= 0 || ! IARF_Group_Contacts_Schema::is_current() ) return 0;
        $ran = 0;
        foreach ( IARF_Group_Contacts_Official_Store::due_groups( IARF_Group_Contacts_Store::now(), $max_groups ) as $group_id ) {
            if ( null !== $until && microtime( true ) >= $until ) break;
            if ( 'busy' !== self::run_group( $group_id, $budget )['status'] ) $ran++;
        }
        return $ran;
    }

    /**
     * Purge every mirror that holds or remembers a provider record the
     * provider erased, in every group, with the includes and excludes that
     * name it. Oldest first; a failure leaves the record queued, and so does
     * a reconcile that is running for one of the provider's official groups,
     * because that run may have fetched the record before it was erased.
     *
     * @return int refs processed
     */
    public static function process_erasures( int $limit ): int {
        global $wpdb;
        if ( $limit <= 0 || ! IARF_Group_Contacts_Schema::is_current() ) return 0;
        $table = IARF_Group_Contacts_Schema::table( 'erasures' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, provider, external_type, external_id FROM %i ORDER BY queued_at ASC, id ASC LIMIT %d',
            $table,
            $limit
        ), ARRAY_A );
        $done = 0;
        foreach ( (array) $rows as $row ) {
            $groups = self::official_groups( (string) $row['provider'] );
            if ( null === $groups ) {
                $wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = attempts + 1 WHERE id = %d', $table, (int) $row['id'] ) );
                continue;
            }
            $held = [];
            foreach ( $groups as $group_id ) {
                if ( ! self::lock( $group_id, 0 ) ) break;
                $held[] = $group_id;
            }
            if ( count( $held ) < count( $groups ) ) {
                foreach ( $held as $group_id ) self::unlock( $group_id );
                continue;
            }
            try {
                $erased = IARF_Group_Contacts_Store::transaction( static fn() => self::erase( $row ) );
            } finally {
                foreach ( $held as $group_id ) self::unlock( $group_id );
            }
            if ( is_array( $erased ) ) {
                IARF_Group_Contacts_Official_Notices::clear( $erased );
                $done++;
                continue;
            }
            $wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = attempts + 1 WHERE id = %d', $table, (int) $row['id'] ) );
        }
        return $done;
    }

    /**
     * The official groups of one provider, in id order, or null when the
     * table could not be read.
     *
     * @return int[]|null
     */
    private static function official_groups( string $provider ): ?array {
        global $wpdb;
        $groups = $wpdb->get_col( $wpdb->prepare(
            'SELECT group_id FROM %i WHERE provider = %s ORDER BY group_id ASC',
            IARF_Group_Contacts_Schema::table( 'official' ),
            $provider
        ) );
        if ( ! is_array( $groups ) || '' !== (string) $wpdb->last_error ) return null;
        return array_map( 'intval', $groups );
    }

    /**
     * The cron job: erasures first, then due groups for at most 40 seconds,
     * then again in a minute while anything is owed.
     */
    public static function cron(): void {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return;
        $started = microtime( true );
        self::process_erasures( self::CRON_ERASURES );
        self::run_due( self::CRON_GROUPS, self::CRON_BUDGET, $started + self::CRON_SECONDS );
        self::schedule( self::CRON_AGAIN );
    }

    /**
     * Schedule the cron job in $delay seconds, or when the next group is
     * owed if that is later, unless nothing is owed. A run already set for
     * the same time or an earlier one stays; a later one is replaced, so at
     * most one run is ever queued. True when a run is scheduled.
     */
    public static function schedule( int $delay ): bool {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return false;
        $at = time() + max( 1, $delay );
        if ( ! self::erasures_queued() ) {
            $due = IARF_Group_Contacts_Official_Store::next_due();
            if ( null === $due ) return false;
            $due_at = strtotime( $due . ' UTC' );
            if ( false !== $due_at ) $at = max( $at, $due_at );
        }
        $next = wp_next_scheduled( self::CRON_HOOK );
        if ( false !== $next ) {
            if ( $next <= $at ) return true;
            wp_clear_scheduled_hook( self::CRON_HOOK );
        }
        return false !== wp_schedule_single_event( $at, self::CRON_HOOK );
    }

    /** Whether erased provider records wait to be purged, or a group is owed a reconcile now. */
    public static function work_remains(): bool {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return false;
        return self::erasures_queued() || (bool) IARF_Group_Contacts_Official_Store::due_groups( IARF_Group_Contacts_Store::now(), 1 );
    }

    // --- One group ---------------------------------------------------------

    /** @return array{status:string,remaining:bool,counts:array<string,int>} */
    private static function run_locked( int $group_id, int $budget ): array {
        IARF_Group_Contacts_Official_Store::forget( $group_id );
        $official = IARF_Group_Contacts_Official_Store::get( $group_id );
        if ( null === $official ) return self::summary( 'not_official', false, IARF_Group_Contacts_Official_Store::empty_detail()['counts'] );
        IARF_Group_Contacts_Official_Store::claim( $group_id );

        $detail = IARF_Group_Contacts_Official_Store::empty_detail();
        $group_scopes = $official['scopes'];
        $scope_labels = array_intersect_key( $official['scope_labels'], array_fill_keys( $group_scopes, true ) );

        // 1. The provider.
        $provider = IARF_Group_Contacts_Providers::get( $official['provider'] );
        if ( null === $provider ) return self::back_off( $official, 'provider_missing', 'provider_missing', $detail, $scope_labels );

        // 2. Read: the scopes' labels, then what the group holds.
        $scopes = IARF_Group_Contacts_Provider_Calls::scopes( $provider );
        if ( is_wp_error( $scopes ) ) return self::back_off( $official, 'provider_unavailable', (string) $scopes->get_error_code(), $detail, $scope_labels );
        $known = [];
        foreach ( $scopes as $scope ) $known[ $scope['id'] ] = $scope['label'];
        foreach ( $group_scopes as $scope_id ) {
            // A scope the provider no longer knows keeps the label it had.
            if ( isset( $known[ $scope_id ] ) ) $scope_labels[ $scope_id ] = $known[ $scope_id ];
        }

        // A failed read of the group's rows or of its links stops the run before anything is classified: an
        // empty answer from a failed read would look like nothing asked for, and every linked record would leave.
        $sharing = IARF_Group_Contacts_Official_Store::sharing_checked( $group_id, $official['provider'] );
        $links = IARF_Group_Contacts_Official_Store::links_checked( $group_id, $official['provider'] );
        if ( null === $sharing || null === $links ) return self::back_off( $official, 'incomplete', 'storage_unavailable', $detail, $scope_labels );

        $includes = $excluded = [];
        foreach ( $sharing as $row ) {
            $ref = [ 'type' => $row['type'], 'id' => $row['id_ext'] ];
            if ( IARF_Group_Contacts_Official_Store::INCLUDE === $row['mode'] ) $includes[] = $ref;
            if ( IARF_Group_Contacts_Official_Store::EXCLUDE === $row['mode'] ) $excluded[ $row['type'] . ':' . $row['id_ext'] ] = true;
        }
        $index = IARF_Group_Contacts_Provider_Calls::index( $provider, $group_scopes, $includes );
        if ( is_wp_error( $index ) ) return self::back_off( $official, 'provider_unavailable', (string) $index->get_error_code(), $detail, $scope_labels );

        // 3. The held set, without the excluded.
        $held = [];
        foreach ( $index['items'] as $item ) {
            $key = $item['type'] . ':' . $item['id'];
            if ( ! isset( $excluded[ $key ] ) ) $held[ $key ] = $item;
        }
        $linked = array_filter( $links, static fn( $link ) => IARF_Group_Contacts_Official_Store::LINKED === $link['status'] );

        // 4. Guards: nothing departs on an answer that may be partial.
        $status = 'ok';
        $may_depart = true;
        if ( $index['unknown_scopes'] ) {
            $status = 'unknown_scopes';
            $may_depart = false;
            $detail['unknown_scopes'] = $index['unknown_scopes'];
        }
        if ( ! $held && $linked ) {
            if ( 'ok' === $status ) $status = 'empty_answer';
            $may_depart = false;
        }

        // 5. Classify. A link that does not know yet whether only a site
        // administrator may share its record is fetched as well, so links
        // made before schema 4 learn it within a few runs' budgets.
        $fetch = [];
        foreach ( $held as $key => $item ) {
            $link = $links[ $key ] ?? null;
            if ( null !== $link && IARF_Group_Contacts_Official_Store::LINKED === $link['status'] && $link['external_revision'] === $item['revision'] && null !== $link['admin_only'] ) {
                self::keep( $link, $item );
                continue;
            }
            $fetch[ $key ] = [ 'item' => $item, 'link' => $link ];
        }
        // A linked record not held leaves when the answer may be trusted. Three
        // local decisions need no complete answer: a record withdrawn by hand,
        // a record whose only reason was an include that is gone, and any
        // record when nothing at all is asked for.
        $asked = [];
        foreach ( $includes as $ref ) $asked[ $ref['type'] . ':' . $ref['id'] ] = true;
        $departing = [];
        foreach ( $linked as $key => $link ) {
            if ( isset( $held[ $key ] ) ) continue;
            $local = isset( $excluded[ $key ] )
                || ( ! $group_scopes && ! $includes )
                || ( ! isset( $asked[ $key ] ) && '' === (string) $link['via_type'] && ! $link['scopes'] );
            if ( $may_depart || $local ) $departing[] = $link;
        }

        // 6. Depart: local, no fetch.
        $writer = new IARF_Group_Contacts_Mirror_Writer( $group_id, $official['provider'] );
        $failed = 0;
        foreach ( $departing as $link ) {
            if ( is_wp_error( self::depart( $group_id, $link, 'left_scope' ) ) ) $failed++;
            else $detail['counts']['departed']++;
        }

        // 7. Fetch, the longest unchecked first, within the budget. A record that
        // the last run could not save, at the revision it still has, comes last.
        $remembered = (array) ( $official['detail']['skipped'] ?? [] );
        $order = array_keys( $fetch );
        usort( $order, static function ( $a, $b ) use ( $fetch, $remembered ) {
            $left_skipped = ( $remembered[ $a ] ?? null ) === $fetch[ $a ]['item']['revision'];
            $right_skipped = ( $remembered[ $b ] ?? null ) === $fetch[ $b ]['item']['revision'];
            if ( $left_skipped !== $right_skipped ) return $left_skipped ? 1 : -1;
            $left = $fetch[ $a ]['link']['checked_at'] ?? null;
            $right = $fetch[ $b ]['link']['checked_at'] ?? null;
            if ( $left === $right ) return 0;
            if ( null === $left ) return -1;
            if ( null === $right ) return 1;
            return strcmp( $left, $right );
        } );
        $batch = array_slice( $order, 0, $budget );
        $left_over = count( $order ) - count( $batch );
        $skipped = [];
        $saved = 0;
        if ( $batch ) {
            $refs = [];
            foreach ( $batch as $key ) $refs[] = [ 'type' => $fetch[ $key ]['item']['type'], 'id' => $fetch[ $key ]['item']['id'] ];
            $records = IARF_Group_Contacts_Provider_Calls::records( $provider, $refs, self::SYSTEM_ACTOR );
            if ( is_wp_error( $records ) ) return self::back_off( $official, 'provider_unavailable', (string) $records->get_error_code(), $detail, $scope_labels );

            // 8. Apply each record in its own transaction. A missing one is
            // skipped: the next index drops it, and then it departs.
            foreach ( $batch as $key ) {
                $revision = $fetch[ $key ]['item']['revision'];
                $record = $records['items'][ $key ] ?? null;
                if ( null === $record ) {
                    $skipped[ $key ] = $revision;
                    continue;
                }
                $applied = $writer->apply( $record, $fetch[ $key ]['item'], $fetch[ $key ]['link'] );
                if ( is_wp_error( $applied ) ) {
                    $failed++;
                    $skipped[ $key ] = $revision;
                    continue;
                }
                if ( 'suppressed' === $applied['outcome'] ) $skipped[ $key ] = $revision;
                else $saved++;
                if ( $applied['departed'] ) $detail['counts']['departed']++;
                switch ( $applied['outcome'] ) {
                    case 'added':
                        $detail['counts']['added']++;
                        break;
                    case 'matched':
                        $detail['counts']['matched']++;
                        break;
                    case 'refreshed':
                        $detail['counts']['refreshed']++;
                        break;
                    case 'returned':
                    case 'relinked':
                        $detail['counts']['returned']++;
                        break;
                    case 'suppressed':
                        $detail['suppressed']['count']++;
                        if ( count( $detail['suppressed']['refs'] ) < self::SUPPRESSED_REFS ) {
                            $detail['suppressed']['refs'][] = [ 'type' => $record['type'], 'id' => $record['id'] ];
                        }
                        break;
                }
            }
        }

        // 9. Relationships between the linked mirrors.
        $relationships = $writer->relationships();
        $failed += $relationships['failed'];

        // 10. Finish.
        $detail['counts']['held'] = count( $held );
        $detail['counts']['linked'] = IARF_Group_Contacts_Official_Store::count_linked( $group_id, $official['provider'] );
        // What this run could not save is remembered with its revision, and so is what it did not reach.
        $kept = [];
        foreach ( $remembered as $key => $revision ) {
            if ( isset( $fetch[ $key ] ) && ! in_array( $key, $batch, true ) && $fetch[ $key ]['item']['revision'] === $revision ) $kept[ $key ] = $revision;
        }
        $detail['skipped'] = array_slice( $skipped + $kept, 0, self::SKIPPED_REMEMBERED, true );
        $remaining = $left_over > 0 || $failed > 0;
        if ( $failed > 0 ) $detail['error'] = 'storage_unavailable';
        if ( 'ok' === $status && $remaining ) $status = 'incomplete';

        if ( 'ok' === $status ) {
            // Whatever is owed now was owed since the claim: leave it.
            IARF_Group_Contacts_Official_Store::record_run( $group_id, $status, $detail, $scope_labels, 0, null, false );
            return self::summary( $status, false, $detail['counts'] );
        }
        if ( $left_over > 0 && $saved > 0 ) {
            // The budget ran out and this run saved something: continue where
            // it stopped, as soon as a run is free. A run that saved nothing
            // backs off below, so a record that cannot be saved does not
            // repeat every minute.
            IARF_Group_Contacts_Official_Store::record_run( $group_id, $status, $detail, $scope_labels, 0, $official['due_at'] ?? IARF_Group_Contacts_Store::now(), true );
            return self::summary( $status, true, $detail['counts'] );
        }
        // A record could not be saved, or a guard stopped departures: try
        // again later, less often each time, so a record that always fails
        // is not fetched again every minute.
        return self::back_off( $official, $status, $failed > 0 ? 'storage_unavailable' : '', $detail, $scope_labels );
    }

    /**
     * A held record whose revision has not moved: no fetch and no change to
     * the record; the link learns its scopes and organisation if they moved.
     *
     * @param array<string,mixed> $link
     * @param array<string,mixed> $item
     */
    private static function keep( array $link, array $item ): void {
        global $wpdb;
        $via = $item['via'];
        $values = [
            'scopes'   => $item['scopes'],
            'via_type' => is_array( $via ) ? $via['type'] : '',
            'via_id'   => is_array( $via ) ? $via['id'] : '',
        ];
        if ( $values['scopes'] === $link['scopes'] && $values['via_type'] === $link['via_type'] && $values['via_id'] === $link['via_id'] ) return;
        $values['scopes'] = (string) wp_json_encode( $values['scopes'] );
        $values['checked_at'] = IARF_Group_Contacts_Store::now();
        $wpdb->update( IARF_Group_Contacts_Schema::table( 'external_links' ), $values, [ 'id' => (int) $link['id'] ] );
    }

    /**
     * After a provider error, a missing provider, a guard or a failed save:
     * the run counts as failed and the next one waits 60 seconds, doubling
     * each time, at most an hour.
     *
     * @param array<string,mixed>  $official
     * @param array<string,mixed>  $detail
     * @param array<string,string> $scope_labels
     * @return array{status:string,remaining:bool,counts:array<string,int>}
     */
    private static function back_off( array $official, string $status, string $error, array $detail, array $scope_labels ): array {
        $attempts = (int) $official['attempts'] + 1;
        $delay = (int) min( self::BACKOFF_SECONDS * ( 2 ** min( $attempts - 1, 12 ) ), self::BACKOFF_MAX );
        if ( '' !== $error ) $detail['error'] = $error;
        IARF_Group_Contacts_Official_Store::record_run( (int) $official['group_id'], $status, $detail, $scope_labels, $attempts, gmdate( 'Y-m-d H:i:s', time() + $delay ), false );
        return self::summary( $status, true, $detail['counts'] );
    }

    /**
     * @param array<string,int> $counts
     * @return array{status:string,remaining:bool,counts:array<string,int>}
     */
    private static function summary( string $status, bool $remaining, array $counts ): array {
        return [ 'status' => $status, 'remaining' => $remaining, 'counts' => $counts ];
    }

    // --- Erasures ----------------------------------------------------------

    /**
     * One erased provider record, inside the caller's transaction: its
     * mirrors, the rows that name it and the history of the Network's writes
     * to it go.
     *
     * @param array<string,mixed> $row
     * @return int[]|WP_Error The ids of the rows that named it, whose notices
     *                        the caller clears once this is committed.
     */
    private static function erase( array $row ): array|WP_Error {
        global $wpdb;
        $links_table = IARF_Group_Contacts_Schema::table( 'external_links' );
        $where = [ 'provider' => (string) $row['provider'], 'external_type' => (string) $row['external_type'], 'external_id' => (string) $row['external_id'] ];
        $sharing_ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT id FROM %i WHERE provider = %s AND external_type = %s AND external_id = %s',
            IARF_Group_Contacts_Schema::table( 'sharing' ),
            $where['provider'],
            $where['external_type'],
            $where['external_id']
        ) );
        if ( ! is_array( $sharing_ids ) ) return IARF_Group_Contacts_Store::storage_error();
        $links = $wpdb->get_results( $wpdb->prepare(
            'SELECT contact_id, group_id FROM %i WHERE provider = %s AND external_type = %s AND external_id = %s ORDER BY id ASC',
            $links_table,
            $where['provider'],
            $where['external_type'],
            $where['external_id']
        ), ARRAY_A );
        if ( ! is_array( $links ) ) return IARF_Group_Contacts_Store::storage_error();
        $contact_ids = array_map( static fn( $link ) => (int) $link['contact_id'], $links );
        if ( $contact_ids && ! IARF_Group_Contacts_Store::purge_contacts( $contact_ids ) ) return IARF_Group_Contacts_Store::storage_error();
        if ( false === $wpdb->delete( $links_table, $where ) ) return IARF_Group_Contacts_Store::storage_error();
        if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'sharing' ), $where ) ) return IARF_Group_Contacts_Store::storage_error();
        if ( ! IARF_Group_Contacts_Official_History::delete_for_record( $where['provider'], $where['external_type'], $where['external_id'] ) ) {
            return IARF_Group_Contacts_Store::storage_error();
        }
        foreach ( $links as $link ) {
            if ( ! IARF_Group_Contacts_Store::log_change( (int) $link['group_id'], 'contact', (int) $link['contact_id'], 'erased_by_provider', [], 0, 'system' ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
        }
        if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'erasures' ), [ 'id' => (int) $row['id'] ] ) ) return IARF_Group_Contacts_Store::storage_error();
        return array_map( 'intval', $sharing_ids );
    }

    private static function erasures_queued(): bool {
        global $wpdb;
        return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', IARF_Group_Contacts_Schema::table( 'erasures' ) ) );
    }
}
