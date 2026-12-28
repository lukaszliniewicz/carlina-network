<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Making a group official, as a site administrator does it in Admin >
 * Contacts: the designation, its conditions, its stewards, and ending it.
 *
 * The provider is called before any transaction opens (its scopes), never
 * inside one. Nothing here reconciles: a designation marks the group due and
 * the reconcile does the rest, outside the request.
 */
final class IARF_Group_Contacts_Official_Service {
    public const MAX_SCOPES = 20;
    public const MAX_STEWARDS = 20;
    /**
     * How long a change to what an official group holds waits for the
     * group's reconcile lock, which a run, an end of the official status and
     * every such change take, so none of them interleave.
     */
    public const LOCK_WAIT = 5;
    private const END_BATCH = 200;

    /** Each condition and whether it refuses a designation, in the order they are listed. */
    private const CONDITIONS = [
        'contacts_unavailable' => true,
        'schema_not_current'   => true,
        'provider_missing'     => true,
        'group_public'         => true,
        'group_has_parent'     => true,
        'include_inherited'    => true,
        'key_not_dedicated'    => true,
        'suppression_off'      => true,
        'group_contacts_off'   => false,
    ];

    /**
     * The designation as Admin > Contacts shows it.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function view( int $group_id ): array|WP_Error {
        $group = self::group( $group_id );
        if ( null === $group ) return self::group_not_found();
        $current = IARF_Group_Contacts_Schema::is_current();
        $official = $current ? IARF_Group_Contacts_Official_Store::get( $group_id ) : null;

        $view = [
            'group'      => [
                'id'     => $group_id,
                'name'   => self::plain( (string) ( $group->name ?? '' ) ),
                'status' => (string) ( $group->status ?? '' ),
            ],
            'official'   => null,
            'stewards'   => [],
            'sharing'    => [],
            'mirrors'    => $current ? IARF_Group_Contacts_Official_Store::mirror_counts( $group_id ) : [ 'linked' => 0, 'departed' => 0, 'remembered' => 0 ],
            'conditions' => $this->conditions( $group_id ),
            'members'    => $this->members( $group_id ),
        ];
        if ( null === $official ) return $view;

        $provider = IARF_Group_Contacts_Providers::get( $official['provider'] );
        $labels = null !== $provider ? IARF_Group_Contacts_Provider_Calls::labels( $provider ) : IARF_Group_Contacts_Provider_Calls::fallback_labels();
        // A scope the provider no longer lists keeps the label stored when it
        // was chosen. Without an answer, every scope reads as known.
        $listed = null !== $provider ? IARF_Group_Contacts_Provider_Calls::scopes( $provider ) : null;
        $known = is_array( $listed ) ? self::labels_by_id( $listed ) : null;
        $scopes = [];
        foreach ( $official['scopes'] as $scope_id ) {
            $scopes[] = [
                'id'    => $scope_id,
                'label' => $known[ $scope_id ] ?? $official['scope_labels'][ $scope_id ] ?? $scope_id,
                'known' => null === $known || isset( $known[ $scope_id ] ),
            ];
        }

        $official_by = null;
        if ( $official['official_by'] > 0 ) {
            $name = IARF_Group_Contacts_Store::names( [ $official['official_by'] ] )[ $official['official_by'] ] ?? null;
            if ( null !== $name ) $official_by = [ 'id' => $official['official_by'], 'name' => $name ];
        }

        $detail = $official['detail'];
        $view['official'] = [
            'provider'      => $official['provider'],
            'provider_name' => $labels['name'],
            'scopes'        => $scopes,
            // Whether the group's stewards include and keep out members' and
            // individuals' records themselves, without asking.
            'stewards_share_admin_only' => $official['stewards_share'],
            'revision'      => $official['revision'],
            'official_by'   => $official_by,
            'official_at'   => IARF_Group_Contacts_Store::iso( $official['official_at'] ),
            'reconcile'     => [
                'status'         => $official['status'],
                'due'            => null !== $official['due_at'],
                'reconciled_at'  => IARF_Group_Contacts_Store::iso( $official['reconciled_at'] ),
                'unknown_scopes' => array_values( array_map( 'strval', (array) $detail['unknown_scopes'] ) ),
                'suppressed'     => (int) ( $detail['suppressed']['count'] ?? 0 ),
                'counts'         => array_map( 'intval', (array) $detail['counts'] ),
            ],
        ];
        $view['stewards'] = self::people( IARF_Group_Contacts_Official_Store::stewards( $group_id ) );

        $view['sharing'] = self::sharing_rows( $group_id, $official, null );
        return $view;
    }

    /**
     * What a steward, or a site administrator in the group's own pages, sees
     * of the group's official records: the source, the scopes as last read,
     * the last reconcile and the group's includes, excludes and requests.
     * No record fields, and no addresses.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function steward_view( IARF_Group_Contacts_Policy $policy ): array|WP_Error {
        $group_id = $policy->group_id();
        $official = IARF_Group_Contacts_Schema::is_current() ? IARF_Group_Contacts_Official_Store::get( $group_id ) : null;
        if ( null === $official ) return self::not_official();
        $provider = IARF_Group_Contacts_Providers::get( $official['provider'] );
        $labels = null !== $provider ? IARF_Group_Contacts_Provider_Calls::labels( $provider ) : IARF_Group_Contacts_Provider_Calls::fallback_labels();
        $scopes = [];
        foreach ( $official['scopes'] as $scope_id ) {
            $scopes[] = [ 'id' => $scope_id, 'label' => $official['scope_labels'][ $scope_id ] ?? $scope_id ];
        }
        return [
            'role'                 => $policy->steward_role(),
            'provider_name'        => $labels['name'],
            'badge'                => $labels['badge'],
            'writable'             => null !== $provider && IARF_Group_Contacts_Provider_Calls::writable( $provider ),
            'may_share_admin_only' => $policy->may_share_admin_only(),
            'scopes'               => $scopes,
            'reconcile'            => [
                'status'        => $official['status'],
                'due'           => null !== $official['due_at'],
                'reconciled_at' => IARF_Group_Contacts_Store::iso( $official['reconciled_at'] ),
            ],
            'counts'               => [ 'linked' => IARF_Group_Contacts_Official_Store::count_linked( $group_id, $official['provider'] ) ],
            'sharing'              => self::sharing_rows( $group_id, $official, $policy ),
        ];
    }

    /**
     * Stewards' requests that wait for a decision, in every official group,
     * the oldest first, for Admin > Contacts.
     *
     * @return list<array{id:int,group:array{id:int,name:string},type:string,external_id:string,display_name:string,requested_by:array{id:int,name:string}|null,requested_at:?string}>
     */
    public function requests( int $limit ): array {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return [];
        $rows = IARF_Group_Contacts_Official_Store::requests( $limit );
        $names = IARF_Group_Contacts_Store::names( array_column( $rows, 'created_by' ) );
        $groups = [];
        $requests = [];
        foreach ( $rows as $row ) {
            $group_id = $row['group_id'];
            if ( ! array_key_exists( $group_id, $groups ) ) $groups[ $group_id ] = self::group_name( $group_id );
            $requests[] = [
                'id'           => $row['id'],
                'group'        => [ 'id' => $group_id, 'name' => $groups[ $group_id ] ],
                'type'         => $row['type'],
                'external_id'  => $row['id_ext'],
                'display_name' => $row['display_name'],
                'requested_by' => isset( $names[ $row['created_by'] ] ) ? [ 'id' => $row['created_by'], 'name' => $names[ $row['created_by'] ] ] : null,
                'requested_at' => IARF_Group_Contacts_Store::iso( $row['created_at'] ),
            ];
        }
        return $requests;
    }

    /**
     * Members' and individuals' records stewards included where their group
     * lets them, which no site administrator has reviewed yet, in every
     * official group, the oldest include first, for Admin > Contacts. Who
     * shared is who decided a request by including it, else who included.
     *
     * @return list<array{id:int,group:array{id:int,name:string},type:string,external_id:string,display_name:string,shared_by:array{id:int,name:string}|null,shared_at:?string,contact_id:?int}>
     */
    public function shared( int $limit ): array {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return [];
        $rows = IARF_Group_Contacts_Official_Store::shared( $limit );
        $people = [];
        foreach ( $rows as $row ) $people[] = $row['approved_by'] ?? $row['created_by'];
        $names = IARF_Group_Contacts_Store::names( $people );
        $groups = $links = [];
        $shared = [];
        foreach ( $rows as $row ) {
            $group_id = $row['group_id'];
            if ( ! array_key_exists( $group_id, $groups ) ) {
                $groups[ $group_id ] = self::group_name( $group_id );
                $official = IARF_Group_Contacts_Official_Store::get( $group_id );
                $links[ $group_id ] = null !== $official ? IARF_Group_Contacts_Official_Store::links( $group_id, $official['provider'] ) : [];
            }
            $by = $row['approved_by'] ?? $row['created_by'];
            $link = $links[ $group_id ][ $row['type'] . ':' . $row['id_ext'] ] ?? null;
            $shared[] = [
                'id'           => $row['id'],
                'group'        => [ 'id' => $group_id, 'name' => $groups[ $group_id ] ],
                'type'         => $row['type'],
                'external_id'  => $row['id_ext'],
                'display_name' => $row['display_name'],
                'shared_by'    => isset( $names[ $by ] ) ? [ 'id' => $by, 'name' => $names[ $by ] ] : null,
                'shared_at'    => IARF_Group_Contacts_Store::iso( $row['approved_at'] ?? $row['created_at'] ),
                'contact_id'   => null !== $link && IARF_Group_Contacts_Official_Store::LINKED === $link['status'] ? (int) $link['contact_id'] : null,
            ];
        }
        return $shared;
    }

    /**
     * Whether this person is one of the group's stewards now: named a
     * steward of an official group, and still an approved, confirmed, not
     * banned member of the group itself.
     */
    public static function is_steward( int $group_id, int $user_id ): bool {
        if ( $group_id <= 0 || $user_id <= 0 || ! IARF_Group_Contacts_Schema::is_current() || ! IARF_Group_Contacts_Official_Store::is_official( $group_id ) ) return false;
        if ( ! in_array( $user_id, IARF_Group_Contacts_Official_Store::stewards( $group_id ), true ) ) return false;
        return ! self::refused_stewards( $group_id, [ $user_id ] );
    }

    /**
     * The group's includes, excludes, requests and declined requests, with
     * who made and who decided each. A row names its linked mirror for a
     * site administrator's view, and for a group reader only when they may
     * see that record. For a group reader each row also says whether they
     * may remove it (can_remove), by the rules the removal applies, with the
     * stored admin_only: the removal asks the source again.
     *
     * @param array<string,mixed> $official As IARF_Group_Contacts_Official_Store::get() gives it.
     * @return list<array<string,mixed>>
     */
    private static function sharing_rows( int $group_id, array $official, ?IARF_Group_Contacts_Policy $reader ): array {
        $provider = (string) $official['provider'];
        $links = IARF_Group_Contacts_Official_Store::links( $group_id, $provider );
        $rows = IARF_Group_Contacts_Official_Store::sharing( $group_id, $provider );
        $people = [];
        foreach ( $rows as $row ) {
            $people[] = $row['created_by'];
            if ( null !== $row['approved_by'] ) $people[] = $row['approved_by'];
            if ( null !== $row['reviewed_by'] ) $people[] = $row['reviewed_by'];
        }
        $names = IARF_Group_Contacts_Store::names( $people );
        $person = static fn( ?int $user_id ) => null !== $user_id && isset( $names[ $user_id ] ) ? [ 'id' => $user_id, 'name' => $names[ $user_id ] ] : null;
        $sharing = [];
        foreach ( $rows as $row ) {
            $link = $links[ $row['type'] . ':' . $row['id_ext'] ] ?? null;
            $linked = null !== $link && IARF_Group_Contacts_Official_Store::LINKED === $link['status'];
            $contact_id = $linked ? (int) $link['contact_id'] : null;
            if ( null !== $contact_id && null !== $reader && ! $reader->can_view_contact( $contact_id ) ) $contact_id = null;
            $item = [
                'id'             => $row['id'],
                'mode'           => $row['mode'],
                'type'           => $row['type'],
                'external_id'    => $row['id_ext'],
                'display_name'   => $row['display_name'],
                'linked'         => $linked,
                'admin_only'     => $row['admin_only'],
                'created_by'     => $person( $row['created_by'] > 0 ? $row['created_by'] : null ),
                'created_at'     => IARF_Group_Contacts_Store::iso( $row['created_at'] ),
                'decided_by'     => $person( $row['approved_by'] ),
                'decided_at'     => IARF_Group_Contacts_Store::iso( $row['approved_at'] ),
                // A steward's include of a member's or an individual's record,
                // and the site administrator who reviewed it since, if any.
                'steward_shared' => $row['steward_shared'],
                'reviewed_by'    => $person( $row['reviewed_by'] ),
                'reviewed_at'    => IARF_Group_Contacts_Store::iso( $row['reviewed_at'] ),
                'contact_id'     => $contact_id,
            ];
            if ( null !== $reader ) $item['can_remove'] = self::may_remove( $reader, $row, $official );
            $sharing[] = $item;
        }
        return $sharing;
    }

    /**
     * Whether this reader of the steward view may remove the row: nobody
     * whose route writes nothing in the group, a site administrator always,
     * a steward as the removal decides with the row's stored admin_only.
     *
     * @param array<string,mixed> $row      As IARF_Group_Contacts_Official_Store::sharing() gives it.
     * @param array<string,mixed> $official
     */
    private static function may_remove( IARF_Group_Contacts_Policy $reader, array $row, array $official ): bool {
        if ( ! $reader->writes_allowed() ) return false;
        if ( 'steward' !== $reader->steward_role() ) return true;
        return null === IARF_Group_Contacts_Sharing_Service::steward_removal_refusal( $row, $official, $row['admin_only'] );
    }

    /**
     * The conditions that hold for the group now, each with whether it
     * refuses a designation. For an official group, the blocking ones are
     * those that no longer hold as they did when it was made official.
     *
     * @return list<array{code:string,blocking:bool}>
     */
    public function conditions( int $group_id ): array {
        $official = IARF_Group_Contacts_Schema::is_current() ? IARF_Group_Contacts_Official_Store::get( $group_id ) : null;
        return $this->conditions_for( $group_id, null !== $official ? $official['provider'] : null );
    }

    /**
     * Make a group official, or change its scopes and stewards, and whether
     * its stewards may share members' and individuals' records: null keeps
     * that as it is (off for a new designation).
     *
     * @param mixed[] $scopes   Scope ids of the provider, as strings.
     * @param mixed[] $stewards User ids.
     * @return array<string,mixed>|WP_Error The view.
     */
    public function designate( int $group_id, int $expected_revision, string $provider, array $scopes, array $stewards, int $user_id, ?bool $stewards_share = null ): array|WP_Error {
        if ( null === self::group( $group_id ) ) return self::group_not_found();
        if ( ! preg_match( IARF_Group_Contacts_Providers::KEY_PATTERN, $provider ) ) {
            return IARF_Group_Contacts_Store::invalid( 'provider', __( 'Choose where the official records come from.', 'iarf-network' ) );
        }
        $scopes = self::scope_ids( $scopes );
        if ( is_wp_error( $scopes ) ) return $scopes;
        $stewards = self::user_ids( $stewards );
        if ( is_wp_error( $stewards ) ) return $stewards;

        if ( ! IARF_Group_Contacts_Schema::is_current() ) return self::blocked( $this->conditions_for( $group_id, $provider ) ) ?? IARF_Group_Contacts_Store::storage_error();

        // Saved while the official status ends, a designation would leave the
        // group official with every mirror gone.
        if ( ! IARF_Group_Contacts_Reconcile::lock( $group_id, self::LOCK_WAIT ) ) return self::busy();
        try {
            $saved = $this->designate_locked( $group_id, $expected_revision, $provider, $scopes, $stewards, $user_id, $stewards_share );
        } finally {
            IARF_Group_Contacts_Reconcile::unlock( $group_id );
            IARF_Group_Contacts_Official_Store::forget( $group_id );
        }
        if ( is_wp_error( $saved ) ) return $saved;
        return $this->view( $group_id );
    }

    /**
     * The designation's read, checks and write, under the group's reconcile
     * lock. The provider is asked for its scopes before the transaction.
     *
     * @param list<string> $scopes
     * @param list<int>    $stewards
     * @return true|WP_Error
     */
    private function designate_locked( int $group_id, int $expected_revision, string $provider, array $scopes, array $stewards, int $user_id, ?bool $stewards_share ): bool|WP_Error {
        IARF_Group_Contacts_Official_Store::forget( $group_id );
        $current = IARF_Group_Contacts_Official_Store::get( $group_id );
        $revision = null !== $current ? $current['revision'] : 0;
        if ( $expected_revision !== $revision ) return IARF_Group_Contacts_Store::conflict( $revision );
        if ( null !== $current && $current['provider'] !== $provider ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_official_provider_fixed',
                __( 'An official group keeps its source of records. End its official status first, then make it official again.', 'iarf-network' ),
                400,
                [ 'field' => 'provider' ]
            );
        }
        $blocked = self::blocked( $this->conditions_for( $group_id, $provider ) );
        if ( null !== $blocked ) return $blocked;

        $refused = self::refused_stewards( $group_id, $stewards );
        if ( $refused ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_official_steward_invalid',
                __( 'Stewards must be approved members of this group itself, not banned and not members only through a parent group.', 'iarf-network' ),
                400,
                [ 'user_ids' => $refused ]
            );
        }

        $source = IARF_Group_Contacts_Providers::get( $provider );
        $listed = null !== $source ? IARF_Group_Contacts_Provider_Calls::scopes( $source ) : null;
        if ( ! is_array( $listed ) ) return self::provider_unavailable();
        $labels = self::labels_by_id( $listed );
        $unknown = array_values( array_filter( $scopes, static fn( $scope_id ) => ! isset( $labels[ $scope_id ] ) ) );
        if ( $unknown ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_official_scope_unknown',
                __( 'The source of records no longer offers some of these scopes. Reload the list and choose again.', 'iarf-network' ),
                400,
                [ 'scopes' => $unknown ]
            );
        }
        $scope_labels = [];
        foreach ( $scopes as $scope_id ) $scope_labels[ $scope_id ] = $labels[ $scope_id ];

        $before_stewards = null !== $current ? IARF_Group_Contacts_Official_Store::stewards( $group_id ) : [];
        $fields = [];
        if ( null === $current ) $fields[] = 'provider';
        if ( null === $current ? (bool) $scopes : $scopes !== $current['scopes'] ) $fields[] = 'scopes';
        if ( $stewards !== $before_stewards ) $fields[] = 'stewards';
        $share = $stewards_share ?? ( null !== $current && $current['stewards_share'] );
        if ( null === $current ? $share : $share !== $current['stewards_share'] ) $fields[] = 'stewards_share';
        // Sent back as it was: no new revision and nothing in the log.
        if ( null !== $current && ! $fields ) return true;

        $via = IARF_Group_Contacts_Request_Origin::current();
        $saved = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $current, $expected_revision, $provider, $scopes, $scope_labels, $stewards, $share, $fields, $user_id, $via ) {
            $written = null === $current
                ? IARF_Group_Contacts_Official_Store::insert_designation( $group_id, $provider, $scopes, $scope_labels, $user_id, $share )
                : IARF_Group_Contacts_Official_Store::update_designation( $group_id, $expected_revision, $scopes, $scope_labels, $user_id, $share );
            if ( ! $written ) {
                // Another administrator saved first, or the database refused.
                IARF_Group_Contacts_Official_Store::forget( $group_id );
                $now = IARF_Group_Contacts_Official_Store::get( $group_id );
                return null !== $now || null !== $current ? IARF_Group_Contacts_Store::conflict( null !== $now ? $now['revision'] : 0 ) : IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Official_Store::replace_stewards( $group_id, $stewards ) ) return IARF_Group_Contacts_Store::storage_error();
            IARF_Group_Contacts_Official_Store::mark_due( $group_id );
            $action = null === $current ? 'official_set' : 'official_changed';
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, $action, $fields, $user_id, $via ) ) return IARF_Group_Contacts_Store::storage_error();
            return true;
        } );
        return is_wp_error( $saved ) ? $saved : true;
    }

    /**
     * End a group's official status. Every linked mirror leaves as it would
     * leave the scope, its link kept as departed, so managers may restore it
     * as the group's own and an erasure still reaches it.
     *
     * @return array<string,mixed>|WP_Error The view.
     */
    public function end( int $group_id, int $expected_revision, int $user_id ): array|WP_Error {
        if ( null === self::group( $group_id ) ) return self::group_not_found();
        $current = IARF_Group_Contacts_Schema::is_current() ? IARF_Group_Contacts_Official_Store::get( $group_id ) : null;
        if ( null === $current ) return self::not_official();
        if ( $expected_revision !== $current['revision'] ) return IARF_Group_Contacts_Store::conflict( $current['revision'] );

        // No reconcile may bring a mirror back while the others leave, and no
        // designation or include may be saved meanwhile.
        if ( ! IARF_Group_Contacts_Reconcile::lock( $group_id, self::LOCK_WAIT ) ) return self::busy();
        $via = IARF_Group_Contacts_Request_Origin::current();
        try {
            // A change saved since the check above wins: read it again under the lock.
            IARF_Group_Contacts_Official_Store::forget( $group_id );
            $current = IARF_Group_Contacts_Official_Store::get( $group_id );
            if ( null === $current ) return self::not_official();
            if ( $expected_revision !== $current['revision'] ) return IARF_Group_Contacts_Store::conflict( $current['revision'] );

            $seen = [];
            while ( true ) {
                $batch = IARF_Group_Contacts_Official_Store::linked_links( $group_id, self::END_BATCH );
                if ( ! $batch ) break;
                foreach ( $batch as $link ) {
                    // A link that stays linked after its departure would loop.
                    if ( isset( $seen[ $link['id'] ] ) ) return IARF_Group_Contacts_Store::storage_error();
                    $seen[ $link['id'] ] = true;
                }
                $departed = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $batch ) {
                    foreach ( $batch as $link ) {
                        $left = IARF_Group_Contacts_Reconcile::depart( $group_id, $link, 'official_ended' );
                        if ( is_wp_error( $left ) ) return $left;
                    }
                    return true;
                } );
                if ( is_wp_error( $departed ) ) return $departed;
            }

            // Their notices go with the includes and requests, once it is done.
            $sharing_ids = IARF_Group_Contacts_Official_Store::sharing_ids( $group_id );
            $ended = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $expected_revision, $user_id, $via ) {
                if ( ! IARF_Group_Contacts_Official_Store::delete_designation( $group_id, $expected_revision ) ) {
                    $now = IARF_Group_Contacts_Official_Store::get( $group_id );
                    return null !== $now ? IARF_Group_Contacts_Store::conflict( $now['revision'] ) : self::not_official();
                }
                if ( ! IARF_Group_Contacts_Official_Store::replace_stewards( $group_id, [] ) ) return IARF_Group_Contacts_Store::storage_error();
                if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, 'official_ended', [], $user_id, $via ) ) return IARF_Group_Contacts_Store::storage_error();
                return true;
            } );
            if ( is_wp_error( $ended ) ) return $ended;
            IARF_Group_Contacts_Official_Notices::clear( $sharing_ids );
        } finally {
            IARF_Group_Contacts_Reconcile::unlock( $group_id );
            IARF_Group_Contacts_Official_Store::forget( $group_id );
        }
        return $this->view( $group_id );
    }

    /**
     * The registered providers with their scopes, for Admin > Contacts. A
     * provider that cannot answer is listed with its error code.
     *
     * @return list<array{key:string,name:string,badge:string,scopes:list<array{id:string,label:string,description:string}>,error:string}>
     */
    public function providers(): array {
        $providers = [];
        foreach ( IARF_Group_Contacts_Providers::all() as $key => $provider ) {
            $labels = IARF_Group_Contacts_Provider_Calls::labels( $provider );
            $scopes = IARF_Group_Contacts_Provider_Calls::scopes( $provider );
            $providers[] = [
                'key'    => (string) $key,
                'name'   => $labels['name'],
                'badge'  => $labels['badge'],
                'scopes' => is_array( $scopes ) ? $scopes : [],
                'error'  => is_wp_error( $scopes ) ? (string) $scopes->get_error_code() : '',
            ];
        }
        return $providers;
    }

    // --- Shared with the sharing service and the controller ---------------

    /** The BuddyPress group, or null when there is none with this id. */
    public static function group( int $group_id ): ?object {
        if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) return null;
        $group = groups_get_group( $group_id );
        return ! empty( $group->id ) ? $group : null;
    }

    /** The group's name as plain text, or '' when there is no such group. */
    public static function group_name( int $group_id ): string {
        $group = self::group( $group_id );
        return null === $group ? '' : self::plain( (string) ( $group->name ?? '' ) );
    }

    public static function group_not_found(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_group_not_found', __( 'There is no group with this id.', 'iarf-network' ), 404 );
    }

    public static function not_official(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_not_official', __( 'This group does not hold official records.', 'iarf-network' ), 404 );
    }

    /** The group's reconcile lock is held: a run, an end or another change is under way. */
    public static function busy(): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_official_busy',
            __( 'This group\'s official records are being brought up to date. Try again in a minute.', 'iarf-network' ),
            409
        );
    }

    public static function provider_unavailable(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_provider_unavailable', __( 'The official records could not be read just now. Try again later.', 'iarf-network' ), 503 );
    }

    // --- Internals -------------------------------------------------------

    /** @return list<array{code:string,blocking:bool}> */
    private function conditions_for( int $group_id, ?string $provider ): array {
        $group = self::group( $group_id );
        $holds = [
            'contacts_unavailable' => ! IARF_Group_Contacts_Settings::site_available(),
            'schema_not_current'   => ! IARF_Group_Contacts_Schema::is_current(),
            // A group that is not official yet: no provider to choose from.
            'provider_missing'     => null === $provider ? ! IARF_Group_Contacts_Providers::all() : null === IARF_Group_Contacts_Providers::get( $provider ),
            'group_public'         => null !== $group && 'public' === (string) ( $group->status ?? '' ),
            'group_has_parent'     => self::has_parent( $group_id ),
            'include_inherited'    => ! empty( IARF_Group_Contacts_Settings::get( $group_id )['include_inherited'] ),
            'key_not_dedicated'    => 'dedicated' !== IARF_Group_Contacts_Suppression::key_status()['source'],
            'suppression_off'      => ! IARF_Group_Contacts_Settings::suppression_enabled(),
            'group_contacts_off'   => ! IARF_Group_Contacts_Settings::group_enabled( $group_id ),
        ];
        $conditions = [];
        foreach ( self::CONDITIONS as $code => $blocking ) {
            if ( $holds[ $code ] ) $conditions[] = [ 'code' => $code, 'blocking' => $blocking ];
        }
        return $conditions;
    }

    /** @param list<array{code:string,blocking:bool}> $conditions */
    private static function blocked( array $conditions ): ?WP_Error {
        $codes = array_values( array_map( static fn( $condition ) => $condition['code'], array_filter( $conditions, static fn( $condition ) => $condition['blocking'] ) ) );
        if ( ! $codes ) return null;
        return IARF_Group_Contacts_Store::error(
            'contacts_official_blocked',
            __( 'This group cannot hold official records until the conditions listed are met.', 'iarf-network' ),
            409,
            [ 'conditions' => $codes ]
        );
    }

    /** An active or pending parent in the group hierarchy. */
    private static function has_parent( int $group_id ): bool {
        global $wpdb;
        if ( ! function_exists( 'iarf_group_hierarchy_edges_table' ) ) return false;
        return null !== $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM %i WHERE child_group_id = %d AND status IN ( 'active', 'pending' ) LIMIT 1",
            iarf_group_hierarchy_edges_table(),
            $group_id
        ) );
    }

    /**
     * Candidates for steward: approved, confirmed members of the group itself,
     * not banned, by name.
     *
     * @return list<array{id:int,name:string,role:string}>
     */
    private function members( int $group_id ): array {
        $ids = array_values( array_filter( IARF_Group_Contacts_Store::current_member_ids( $group_id, false ), [ IARF_Group_Contacts_Store::class, 'approved_account' ] ) );
        if ( ! $ids ) return [];
        $facts = IARF_Group_Contacts_Store::membership_facts_for( $group_id, $ids );
        $names = IARF_Group_Contacts_Store::names( $ids );
        $members = [];
        foreach ( $ids as $user_id ) {
            if ( ! isset( $names[ $user_id ] ) ) continue;
            $role = ! empty( $facts[ $user_id ]['admin'] ) ? 'admin' : ( ! empty( $facts[ $user_id ]['mod'] ) ? 'mod' : 'member' );
            $members[] = [ 'id' => $user_id, 'name' => $names[ $user_id ], 'role' => $role ];
        }
        usort( $members, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) ?: $a['id'] <=> $b['id'] );
        return $members;
    }

    /**
     * The ids that cannot be stewards: anyone not an approved, confirmed,
     * not banned member of the group itself. Decides both who may be named
     * a steward and whether a named steward still is one.
     *
     * @param int[] $user_ids
     * @return int[]
     */
    public static function refused_stewards( int $group_id, array $user_ids ): array {
        if ( ! $user_ids ) return [];
        $facts = IARF_Group_Contacts_Store::membership_facts_for( $group_id, $user_ids );
        $refused = [];
        foreach ( $user_ids as $user_id ) {
            $one = $facts[ $user_id ] ?? null;
            $direct = is_array( $one ) && $one['confirmed'] && ! $one['banned'] && ( ! $one['inherited_only'] || $one['admin'] );
            if ( ! $direct || ! is_object( get_userdata( $user_id ) ) || ! IARF_Group_Contacts_Store::approved_account( $user_id ) ) $refused[] = $user_id;
        }
        return $refused;
    }

    /**
     * @param mixed[] $scopes
     * @return list<string>|WP_Error Each once, sorted.
     */
    private static function scope_ids( array $scopes ): array|WP_Error {
        $ids = [];
        foreach ( $scopes as $scope_id ) {
            if ( ! IARF_Group_Contacts_Provider_Calls::is_id( $scope_id ) || isset( $ids[ $scope_id ] ) ) {
                return IARF_Group_Contacts_Store::invalid( 'scopes', __( 'Give each scope once, by its id.', 'iarf-network' ) );
            }
            $ids[ $scope_id ] = $scope_id;
        }
        if ( count( $ids ) > self::MAX_SCOPES ) {
            /* translators: %d: the largest number of scopes allowed. */
            return IARF_Group_Contacts_Store::invalid( 'scopes', sprintf( __( 'Choose at most %d scopes.', 'iarf-network' ), self::MAX_SCOPES ) );
        }
        $ids = array_values( $ids );
        sort( $ids, SORT_STRING );
        return $ids;
    }

    /**
     * @param mixed[] $user_ids
     * @return list<int>|WP_Error Each once, sorted.
     */
    private static function user_ids( array $user_ids ): array|WP_Error {
        $ids = [];
        foreach ( $user_ids as $user_id ) {
            $id = is_int( $user_id ) || ( is_string( $user_id ) && ctype_digit( $user_id ) ) ? (int) $user_id : 0;
            if ( $id <= 0 || isset( $ids[ $id ] ) ) {
                return IARF_Group_Contacts_Store::invalid( 'stewards', __( 'Give each steward once, by their user id.', 'iarf-network' ) );
            }
            $ids[ $id ] = $id;
        }
        if ( count( $ids ) > self::MAX_STEWARDS ) {
            /* translators: %d: the largest number of stewards allowed. */
            return IARF_Group_Contacts_Store::invalid( 'stewards', sprintf( __( 'Choose at most %d stewards.', 'iarf-network' ), self::MAX_STEWARDS ) );
        }
        $ids = array_values( $ids );
        sort( $ids );
        return $ids;
    }

    /**
     * @param list<array{id:string,label:string,description:string}> $scopes
     * @return array<string,string>
     */
    private static function labels_by_id( array $scopes ): array {
        $labels = [];
        foreach ( $scopes as $scope ) $labels[ $scope['id'] ] = $scope['label'];
        return $labels;
    }

    /**
     * @param int[] $user_ids
     * @return list<array{id:int,name:string}> A deleted account is left out.
     */
    private static function people( array $user_ids ): array {
        $people = [];
        foreach ( IARF_Group_Contacts_Store::names( $user_ids ) as $user_id => $name ) {
            $people[] = [ 'id' => (int) $user_id, 'name' => $name ];
        }
        return $people;
    }

    private static function plain( string $name ): string {
        return html_entity_decode( wp_strip_all_tags( stripslashes( $name ) ), ENT_QUOTES, 'UTF-8' );
    }
}
