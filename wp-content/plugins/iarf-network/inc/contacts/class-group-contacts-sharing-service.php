<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Includes and excludes for an official group, stewards' requests and site
 * administrators' decisions on them, and the provider search they choose
 * records from.
 *
 * An include brings a provider record into the group whatever its scopes; an
 * exclude keeps one out that a scope would bring. Either marks the group due
 * for a reconcile and changes no mirror in the request. A steward includes
 * and excludes records that are not admin_only; for one that is, a steward
 * asks, and a site administrator approves (an include) or declines. Where
 * the group lets stewards share (stewards_share), a steward includes and
 * excludes those too, without asking, and each include of one waits for a
 * site administrator's review (steward_shared) until kept or removed. A site
 * administrator's exclude of one stays theirs: no steward lifts it or
 * includes over it.
 */
final class IARF_Group_Contacts_Sharing_Service {
    public const MODES = [ IARF_Group_Contacts_Official_Store::INCLUDE, IARF_Group_Contacts_Official_Store::EXCLUDE ];
    public const STEWARD_MODES = [ IARF_Group_Contacts_Official_Store::INCLUDE, IARF_Group_Contacts_Official_Store::EXCLUDE, IARF_Group_Contacts_Official_Store::REQUEST ];
    /** A site administrator's decision on a request, and the mode it gives the row. */
    public const DECISIONS = [ 'approve' => IARF_Group_Contacts_Official_Store::INCLUDE, 'decline' => IARF_Group_Contacts_Official_Store::DECLINED ];

    /** @var IARF_Group_Contacts_Official_Service */
    private $official;

    public function __construct( ?IARF_Group_Contacts_Official_Service $official = null ) {
        $this->official = $official ?? new IARF_Group_Contacts_Official_Service();
    }

    /**
     * Include or exclude one provider record. An include becomes an exclude
     * and the other way round.
     *
     * @return array<string,mixed>|WP_Error The view.
     */
    public function add( int $group_id, string $type, string $external_id, string $mode, int $user_id ): array|WP_Error {
        return $this->locked( $group_id, fn() => $this->add_locked( $group_id, $type, $external_id, $mode, $user_id ) );
    }

    /** @return array<string,mixed>|WP_Error The view. */
    public function remove( int $group_id, int $sharing_id, int $user_id ): array|WP_Error {
        return $this->locked( $group_id, fn() => $this->remove_locked( $group_id, $sharing_id, $user_id ) );
    }

    /**
     * A site administrator approves a steward's request (it becomes an
     * include) or declines it (a declined row the steward can clear).
     *
     * @return array<string,mixed>|WP_Error The view.
     */
    public function decide( int $group_id, int $sharing_id, string $decision, int $user_id ): array|WP_Error {
        if ( ! isset( self::DECISIONS[ $decision ] ) ) {
            return IARF_Group_Contacts_Store::invalid( 'decision', __( 'Choose whether to approve or decline the request.', 'iarf-network' ) );
        }
        return $this->locked( $group_id, fn() => $this->decide_locked( $group_id, $sharing_id, $decision, $user_id ) );
    }

    /**
     * A steward's include, exclude or request, or a site administrator's
     * from the group's own pages. The record is named by type and
     * external_id or, for an exclude only, by the contact_id of a linked
     * mirror of the group.
     *
     * @param array<string,mixed>            $ref_or_contact
     * @param array{role:string,user_id:int} $actor site_admin or steward.
     * @return true|WP_Error
     */
    public function steward_add( int $group_id, array $ref_or_contact, string $mode, array $actor ): bool|WP_Error {
        if ( ! in_array( $mode, self::STEWARD_MODES, true ) ) {
            return IARF_Group_Contacts_Store::invalid( 'mode', __( 'Choose whether to include the record, keep it out or ask for it.', 'iarf-network' ) );
        }
        return $this->under_lock( $group_id, fn() => $this->steward_add_locked( $group_id, $ref_or_contact, $mode, $actor ) );
    }

    /**
     * A steward removes a request, a declined request, or an include or
     * exclude of a record that is not admin_only, or of any record where the
     * group lets stewards share; a site administrator removes any row.
     *
     * @param array{role:string,user_id:int} $actor site_admin or steward.
     * @return true|WP_Error
     */
    public function steward_remove( int $group_id, int $sharing_id, array $actor ): bool|WP_Error {
        return $this->under_lock( $group_id, fn() => $this->steward_remove_locked( $group_id, $sharing_id, $actor ) );
    }

    /**
     * Runs a change under the group's reconcile lock, so that an include is
     * never saved while the official status ends, then answers the view.
     *
     * @param callable(): (true|WP_Error) $change
     * @return array<string,mixed>|WP_Error
     */
    private function locked( int $group_id, callable $change ): array|WP_Error {
        $changed = $this->under_lock( $group_id, $change );
        if ( is_wp_error( $changed ) ) return $changed;
        return $this->official->view( $group_id );
    }

    /**
     * @param callable(): (true|WP_Error) $change
     * @return true|WP_Error
     */
    private function under_lock( int $group_id, callable $change ): bool|WP_Error {
        if ( null === IARF_Group_Contacts_Official_Service::group( $group_id ) ) return IARF_Group_Contacts_Official_Service::group_not_found();
        if ( ! IARF_Group_Contacts_Reconcile::lock( $group_id, IARF_Group_Contacts_Official_Service::LOCK_WAIT ) ) return IARF_Group_Contacts_Official_Service::busy();
        try {
            return $change();
        } finally {
            IARF_Group_Contacts_Reconcile::unlock( $group_id );
        }
    }

    /** @return true|WP_Error */
    private function add_locked( int $group_id, string $type, string $external_id, string $mode, int $user_id ): bool|WP_Error {
        $official = $this->official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        if ( ! in_array( $mode, self::MODES, true ) ) {
            return IARF_Group_Contacts_Store::invalid( 'mode', __( 'Choose whether to include or exclude the record.', 'iarf-network' ) );
        }
        $ref = [ 'type' => $type, 'id' => $external_id ];
        if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( $ref ) ) return self::invalid_ref();
        return $this->save_locked( $group_id, $official, $ref, $mode, [ 'role' => 'site_admin', 'user_id' => $user_id ] );
    }

    /**
     * @param array<string,mixed>            $ref_or_contact
     * @param array{role:string,user_id:int} $actor
     * @return true|WP_Error
     */
    private function steward_add_locked( int $group_id, array $ref_or_contact, string $mode, array $actor ): bool|WP_Error {
        $official = $this->official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        if ( array_key_exists( 'contact_id', $ref_or_contact ) ) {
            // Keeping out a record the group holds, named by its mirror.
            if ( IARF_Group_Contacts_Official_Store::EXCLUDE !== $mode ) return self::invalid_ref();
            $contact_id = $ref_or_contact['contact_id'];
            $contact_id = is_int( $contact_id ) || ( is_string( $contact_id ) && ctype_digit( $contact_id ) ) ? (int) $contact_id : 0;
            $link = $contact_id > 0 ? IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id ) : null;
            if ( null === $link || $link['group_id'] !== $group_id || $link['provider'] !== $official['provider'] || IARF_Group_Contacts_Official_Store::LINKED !== $link['status'] ) {
                return IARF_Group_Contacts_Store::not_found();
            }
            $ref = [ 'type' => $link['external_type'], 'id' => $link['external_id'] ];
        } else {
            $ref = [ 'type' => $ref_or_contact['type'] ?? null, 'id' => $ref_or_contact['external_id'] ?? null ];
            if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( $ref ) ) return self::invalid_ref();
        }
        return $this->save_locked( $group_id, $official, $ref, $mode, $actor );
    }

    /**
     * Save an include, exclude or request under the group's lock, after
     * reading the record from the provider as the actor. Once committed, the
     * notices of a row it replaced or decided go, a steward's new request or
     * include of an admin_only record is announced to site administrators,
     * and a site administrator's include over a request tells the steward
     * who asked that it was approved.
     *
     * @param array<string,mixed>            $official
     * @param array{type:string,id:string}   $ref
     * @param array{role:string,user_id:int} $actor
     * @return true|WP_Error
     */
    private function save_locked( int $group_id, array $official, array $ref, string $mode, array $actor ): bool|WP_Error {
        $steward = 'steward' === $actor['role'];
        // A site administrator, and a steward where the group lets stewards
        // share members' and individuals' records, includes those records
        // instead of asking for them.
        $shares = ! $steward || ! empty( $official['stewards_share'] );
        $existing = IARF_Group_Contacts_Official_Store::sharing_for_checked( $group_id, $official['provider'], $ref['type'], $ref['id'] );
        if ( is_wp_error( $existing ) ) return $existing;
        if ( IARF_Group_Contacts_Official_Store::REQUEST === $mode && $shares ) {
            // A steward who may include it need not ask, unless a site
            // administrator's exclude stands, which no steward lifts: read
            // the record as the include would, and say so.
            if ( $steward && null !== $existing && IARF_Group_Contacts_Official_Store::EXCLUDE === $existing['mode'] ) {
                $record = $this->record_of( $official['provider'], $ref, $actor );
                if ( is_wp_error( $record ) ) return $record;
                if ( self::site_admin_exclude( $existing, $record['admin_only'] ) ) return self::site_admin_exclude_refusal();
            }
            return self::request_not_needed();
        }
        // Sent again as it stands: nothing to read, save, log or reconcile.
        if ( null !== $existing && $existing['mode'] === $mode ) return true;

        $record = $this->record_of( $official['provider'], $ref, $actor );
        if ( is_wp_error( $record ) ) return $record;
        $admin_only = (bool) $record['admin_only'];
        if ( ! $shares && $admin_only && IARF_Group_Contacts_Official_Store::REQUEST !== $mode ) return self::admin_only_refusal();
        if ( $steward && IARF_Group_Contacts_Official_Store::INCLUDE === $mode && self::site_admin_exclude( $existing, $record['admin_only'] ) ) {
            return self::site_admin_exclude_refusal();
        }
        if ( IARF_Group_Contacts_Official_Store::REQUEST === $mode ) {
            if ( ! $admin_only ) return self::request_not_needed();
            // Already included: nothing to ask. Kept out: a site administrator decided.
            if ( null !== $existing && IARF_Group_Contacts_Official_Store::INCLUDE === $existing['mode'] ) return true;
            if ( null !== $existing && IARF_Group_Contacts_Official_Store::EXCLUDE === $existing['mode'] ) {
                return IARF_Group_Contacts_Store::error( 'contacts_sharing_excluded', __( 'A site administrator keeps this record out of the group.', 'iarf-network' ), 409 );
            }
        }
        // An include over a request, by whoever may share the record, is its approval.
        $approval = $shares && IARF_Group_Contacts_Official_Store::INCLUDE === $mode && null !== $existing && IARF_Group_Contacts_Official_Store::REQUEST === $existing['mode'];
        // A steward's include of a member's or an individual's record waits
        // for a site administrator's review.
        $steward_shared = $steward && $admin_only && IARF_Group_Contacts_Official_Store::INCLUDE === $mode;

        $user_id = (int) $actor['user_id'];
        $role = (string) $actor['role'];
        $via = IARF_Group_Contacts_Request_Origin::current();
        $name = (string) $record['fields']['display_name'];
        $saved = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $official, $ref, $mode, $existing, $approval, $steward_shared, $name, $admin_only, $user_id, $role, $via ) {
            $done = $approval
                ? IARF_Group_Contacts_Official_Store::decide_request( $group_id, (int) $existing['id'], $mode, $user_id, $steward_shared )
                    && IARF_Group_Contacts_Official_Store::refresh_sharing( $group_id, $official['provider'], $ref['type'], $ref['id'], $name, $admin_only )
                : IARF_Group_Contacts_Official_Store::save_sharing( $group_id, $official['provider'], $ref['type'], $ref['id'], $mode, $name, $admin_only, $user_id, $role, $steward_shared );
            if ( ! $done ) return IARF_Group_Contacts_Store::storage_error();
            IARF_Group_Contacts_Official_Store::mark_due( $group_id );
            $action = $approval ? 'request_approved' : 'sharing_' . $mode;
            $change_id = IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, $action, [], $user_id, $via );
            if ( false === $change_id ) return IARF_Group_Contacts_Store::storage_error();
            $row = IARF_Group_Contacts_Official_Store::sharing_for( $group_id, $official['provider'], $ref['type'], $ref['id'] );
            return [ 'change_id' => $change_id, 'sharing_id' => null !== $row ? $row['id'] : 0 ];
        } );
        if ( is_wp_error( $saved ) ) return $saved;

        if ( null !== $existing ) IARF_Group_Contacts_Official_Notices::clear( [ $existing['id'] ] );
        $notice = IARF_Group_Contacts_Official_Store::REQUEST === $mode
            ? IARF_Group_Contacts_Official_Notices::REQUEST
            : ( $steward_shared ? IARF_Group_Contacts_Official_Notices::STEWARD_SHARED : null );
        if ( null !== $notice ) IARF_Group_Contacts_Official_Notices::send( $notice, $saved['sharing_id'], $group_id, $saved['change_id'], $user_id );
        // A site administrator's include over a request is its approval, and
        // the steward who asked is told of it, as of a decision.
        if ( $approval && 'site_admin' === $role ) IARF_Group_Contacts_Official_Notices::send_decided( $saved['sharing_id'], $group_id, $saved['change_id'], $user_id );
        return true;
    }

    /** @return true|WP_Error */
    private function remove_locked( int $group_id, int $sharing_id, int $user_id ): bool|WP_Error {
        $official = $this->official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        return $this->delete_locked( $group_id, $sharing_id, $user_id, 'sharing_removed' );
    }

    /**
     * @param array{role:string,user_id:int} $actor
     * @return true|WP_Error
     */
    private function steward_remove_locked( int $group_id, int $sharing_id, array $actor ): bool|WP_Error {
        $official = $this->official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        $row = $sharing_id > 0 ? IARF_Group_Contacts_Official_Store::sharing_row( $group_id, $sharing_id ) : null;
        if ( null === $row ) return self::sharing_not_found();
        $action = 'sharing_removed';
        if ( 'steward' === $actor['role'] ) {
            if ( IARF_Group_Contacts_Official_Store::REQUEST === $row['mode'] ) {
                $action = 'request_withdrawn';
            } elseif ( null !== self::steward_removal_refusal( $row, $official, null ) ) {
                // An include or exclude the steward may not remove if the
                // record is admin_only. The row's flag may be stale (an
                // excluded record is never fetched by the reconcile), so the
                // source is asked again.
                $record = $this->record_of( $official['provider'], [ 'type' => $row['type'], 'id' => $row['id_ext'] ], $actor );
                if ( is_wp_error( $record ) ) return $record;
                $refusal = self::steward_removal_refusal( $row, $official, $record['admin_only'] );
                if ( null !== $refusal ) return $refusal;
            }
        }
        return $this->delete_locked( $group_id, $sharing_id, (int) $actor['user_id'], $action );
    }

    /** @return true|WP_Error */
    private function delete_locked( int $group_id, int $sharing_id, int $user_id, string $action ): bool|WP_Error {
        $via = IARF_Group_Contacts_Request_Origin::current();
        $removed = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $sharing_id, $user_id, $via, $action ) {
            if ( $sharing_id <= 0 || null === IARF_Group_Contacts_Official_Store::sharing_row( $group_id, $sharing_id ) || ! IARF_Group_Contacts_Official_Store::delete_sharing( $group_id, $sharing_id ) ) {
                return self::sharing_not_found();
            }
            IARF_Group_Contacts_Official_Store::mark_due( $group_id );
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, $action, [], $user_id, $via ) ) return IARF_Group_Contacts_Store::storage_error();
            return true;
        } );
        if ( is_wp_error( $removed ) ) return $removed;
        IARF_Group_Contacts_Official_Notices::clear( [ $sharing_id ] );
        return true;
    }

    /** @return true|WP_Error */
    private function decide_locked( int $group_id, int $sharing_id, string $decision, int $user_id ): bool|WP_Error {
        $official = $this->official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        $row = $sharing_id > 0 ? IARF_Group_Contacts_Official_Store::sharing_row( $group_id, $sharing_id ) : null;
        if ( null === $row ) return self::sharing_not_found();
        if ( IARF_Group_Contacts_Official_Store::REQUEST !== $row['mode'] ) {
            return IARF_Group_Contacts_Store::error( 'contacts_request_not_pending', __( 'This request has already been answered or withdrawn.', 'iarf-network' ), 409 );
        }
        $mode = self::DECISIONS[ $decision ];
        $via = IARF_Group_Contacts_Request_Origin::current();
        $decided = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $sharing_id, $decision, $mode, $user_id, $via ) {
            if ( ! IARF_Group_Contacts_Official_Store::decide_request( $group_id, $sharing_id, $mode, $user_id ) ) return IARF_Group_Contacts_Store::storage_error();
            if ( IARF_Group_Contacts_Official_Store::INCLUDE === $mode ) IARF_Group_Contacts_Official_Store::mark_due( $group_id );
            $action = 'approve' === $decision ? 'request_approved' : 'request_declined';
            $change_id = IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, $action, [], $user_id, $via );
            if ( false === $change_id ) return IARF_Group_Contacts_Store::storage_error();
            return $change_id;
        } );
        if ( is_wp_error( $decided ) ) return $decided;
        // The administrators' notices go first, so the steward's notice of
        // the decision, sent after the clear, stands.
        IARF_Group_Contacts_Official_Notices::clear( [ $sharing_id ] );
        IARF_Group_Contacts_Official_Notices::send_decided( $sharing_id, $group_id, (int) $decided, $user_id );
        return true;
    }

    /**
     * A site administrator keeps what a steward shared: a steward's include
     * of a member's or an individual's record, waiting for review, records
     * who reviewed it and when, and its notices go.
     *
     * @return array<string,mixed>|WP_Error The view.
     */
    public function keep( int $group_id, int $sharing_id, int $user_id ): array|WP_Error {
        return $this->locked( $group_id, fn() => $this->keep_locked( $group_id, $sharing_id, $user_id ) );
    }

    /** @return true|WP_Error */
    private function keep_locked( int $group_id, int $sharing_id, int $user_id ): bool|WP_Error {
        $official = $this->official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        $row = $sharing_id > 0 ? IARF_Group_Contacts_Official_Store::sharing_row( $group_id, $sharing_id ) : null;
        if ( null === $row ) return self::sharing_not_found();
        $via = IARF_Group_Contacts_Request_Origin::current();
        $kept = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $sharing_id, $user_id, $via ) {
            if ( ! IARF_Group_Contacts_Official_Store::keep_shared( $group_id, $sharing_id, $user_id ) ) {
                return IARF_Group_Contacts_Store::error( 'contacts_sharing_not_review', __( 'This record is not waiting for a review.', 'iarf-network' ), 409 );
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'settings', null, 'sharing_kept', [], $user_id, $via ) ) return IARF_Group_Contacts_Store::storage_error();
            return true;
        } );
        if ( is_wp_error( $kept ) ) return $kept;
        IARF_Group_Contacts_Official_Notices::clear( [ $sharing_id ] );
        return true;
    }

    /**
     * The record as the provider gives it to this actor, or why not.
     *
     * @param array{type:string,id:string}   $ref
     * @param array{role:string,user_id:int} $actor
     * @return array<string,mixed>|WP_Error
     */
    private function record_of( string $provider_key, array $ref, array $actor ): array|WP_Error {
        $provider = IARF_Group_Contacts_Providers::get( $provider_key );
        if ( null === $provider ) return IARF_Group_Contacts_Official_Service::provider_unavailable();
        $read = IARF_Group_Contacts_Provider_Calls::records( $provider, [ $ref ], $actor );
        if ( is_wp_error( $read ) ) return IARF_Group_Contacts_Official_Service::provider_unavailable();
        return $read['items'][ $ref['type'] . ':' . $ref['id'] ] ?? self::record_not_found();
    }

    /**
     * The provider's hits for a site administrator or a steward, as the
     * provider answers that actor (a steward's carry no addresses). With a
     * group, each hit says whether the group holds it as a linked mirror and
     * which (contact_id), and how the group includes, excludes or asks for
     * it, from the Network's own tables.
     *
     * @param array{role:string,user_id:int} $actor
     * @return list<array<string,mixed>>|WP_Error
     */
    public function search( string $provider_key, string $text, string $kind, int $limit, int $group_id, array $actor ): array|WP_Error {
        $provider = IARF_Group_Contacts_Providers::get( $provider_key );
        if ( null === $provider ) return self::provider_not_found();
        if ( $group_id > 0 && null === IARF_Group_Contacts_Official_Service::group( $group_id ) ) return IARF_Group_Contacts_Official_Service::group_not_found();
        $text = trim( $text );
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
        if ( $length < 2 || $length > 100 ) {
            return IARF_Group_Contacts_Store::invalid_param( 'text', __( 'Search with 2 to 100 characters.', 'iarf-network' ) );
        }
        if ( ! in_array( $kind, [ '', 'person', 'organisation' ], true ) ) {
            return IARF_Group_Contacts_Store::invalid_param( 'kind', __( 'Choose people, organisations, or both.', 'iarf-network' ) );
        }
        if ( $limit < 1 || $limit > IARF_Group_Contacts_Provider_Calls::SEARCH_LIMIT ) {
            return IARF_Group_Contacts_Store::invalid_param( 'limit', __( 'Ask for 1 to 20 results.', 'iarf-network' ) );
        }

        $hits = IARF_Group_Contacts_Provider_Calls::search( $provider, $text, $kind, $actor, $limit );
        if ( is_wp_error( $hits ) ) return IARF_Group_Contacts_Official_Service::provider_unavailable();

        // The limit above applies to what the provider returned, before
        // administrators-only people are hidden from a steward, so a steward
        // may get fewer hits than asked.
        $hits = self::hide_admin_only_people( $hits, $group_id, $actor );
        if ( $group_id <= 0 || ! IARF_Group_Contacts_Schema::is_current() ) return $hits;

        [ $links, $sharing ] = self::group_state( $group_id, $provider_key );
        return self::with_group( $hits, $links, $sharing );
    }

    /**
     * A steward's hits without administrators-only people: members' and
     * individuals' records and the contacts of member organisations and
     * partners, unless the group lets its stewards share such records, where
     * a site administrator has already trusted them with those records. With
     * no group a steward is treated as not sharing. Administrators-only
     * organisations stay, so a steward may still ask for one, and a site
     * administrator sees everything. Used for search hits and for the
     * matches of a duplicate refusal alike: neither may show a steward a
     * person they may not be trusted with.
     *
     * @param list<array<string,mixed>>      $hits
     * @param array{role:string,user_id:int} $actor
     * @return list<array<string,mixed>>
     */
    public static function hide_admin_only_people( array $hits, int $group_id, array $actor ): array {
        if ( 'steward' !== $actor['role'] ) return $hits;
        $shares = false;
        if ( $group_id > 0 && IARF_Group_Contacts_Schema::is_current() ) {
            $official = IARF_Group_Contacts_Official_Store::get( $group_id );
            $shares = null !== $official && ! empty( $official['stewards_share'] );
        }
        if ( $shares ) return $hits;
        return array_values( array_filter( $hits, static fn( $hit ) => !( 'person' === ( $hit['kind'] ?? null ) && ! empty( $hit['admin_only'] ) ) ) );
    }

    /**
     * Each hit with what the group has of it.
     *
     * @param list<array<string,mixed>> $hits
     * @param array<string,array>       $links   The group's links, keyed "type:id".
     * @param array<string,array>       $sharing The group's rows, keyed "type:id".
     * @return list<array<string,mixed>>
     */
    public static function with_group( array $hits, array $links, array $sharing ): array {
        foreach ( $hits as &$hit ) {
            $key = $hit['type'] . ':' . $hit['id'];
            $held = IARF_Group_Contacts_Official_Store::LINKED === ( $links[ $key ]['status'] ?? null );
            $hit['group'] = [
                'held'       => $held,
                'sharing'    => $sharing[ $key ]['mode'] ?? '',
                'sharing_id' => isset( $sharing[ $key ] ) ? $sharing[ $key ]['id'] : null,
                'contact_id' => $held ? (int) $links[ $key ]['contact_id'] : null,
            ];
        }
        unset( $hit );
        return $hits;
    }

    /**
     * The group's links and rows for its provider, keyed "type:id", for
     * with_group().
     *
     * @return array{0:array<string,array>,1:array<string,array>}
     */
    public static function group_state( int $group_id, string $provider_key ): array {
        $sharing = [];
        foreach ( IARF_Group_Contacts_Official_Store::sharing( $group_id, $provider_key ) as $row ) {
            $sharing[ $row['type'] . ':' . $row['id_ext'] ] = $row;
        }
        return [ IARF_Group_Contacts_Official_Store::links( $group_id, $provider_key ), $sharing ];
    }

    /** @return array<string,mixed>|WP_Error The group's designation. */
    private function official_of( int $group_id ): array|WP_Error {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return IARF_Group_Contacts_Official_Service::not_official();
        // Read under the lock, never from an earlier read in this request.
        IARF_Group_Contacts_Official_Store::forget( $group_id );
        $official = IARF_Group_Contacts_Official_Store::get( $group_id );
        return null === $official ? IARF_Group_Contacts_Official_Service::not_official() : $official;
    }

    /** A provider key no registered provider has. */
    public static function provider_not_found(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_provider_not_found', __( 'No source of official records has this name.', 'iarf-network' ), 404 );
    }

    public static function admin_only_refusal(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_official_admin_only', __( 'Only a site administrator can change how this record is shared with the group.', 'iarf-network' ), 403 );
    }

    /**
     * Why a steward may not remove this sharing row, or null: an include or
     * exclude of a record that is admin_only, or not known not to be (null),
     * unless the group lets stewards share such records; even then, not a
     * site administrator's exclude of one. A request is withdrawn and a
     * declined request cleared whatever the record.
     *
     * @param array<string,mixed> $row      As IARF_Group_Contacts_Official_Store::sharing_row() gives it.
     * @param array<string,mixed> $official As IARF_Group_Contacts_Official_Store::get() gives it.
     */
    public static function steward_removal_refusal( array $row, array $official, ?bool $admin_only ): ?WP_Error {
        if ( in_array( $row['mode'], [ IARF_Group_Contacts_Official_Store::REQUEST, IARF_Group_Contacts_Official_Store::DECLINED ], true ) ) return null;
        if ( false === $admin_only ) return null;
        if ( empty( $official['stewards_share'] ) ) return self::admin_only_refusal();
        return self::site_admin_exclude( $row, $admin_only ) ? self::site_admin_exclude_refusal() : null;
    }

    /**
     * Whether the row is an exclude a site administrator made, as one, of a
     * record that is admin_only, or not known not to be (null): one only a
     * site administrator lifts. The role recorded when the row was written
     * decides, whatever has become of that person's role or account since.
     *
     * @param array<string,mixed>|null $row As IARF_Group_Contacts_Official_Store::sharing_row() gives it.
     */
    public static function site_admin_exclude( ?array $row, ?bool $admin_only ): bool {
        return null !== $row && IARF_Group_Contacts_Official_Store::EXCLUDE === $row['mode'] && false !== $admin_only
            && 'site_admin' === $row['created_role'];
    }

    public static function site_admin_exclude_refusal(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_official_admin_only', __( 'A site administrator kept this record out of the group. Only a site administrator can let it back in.', 'iarf-network' ), 403 );
    }

    public static function record_not_found(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_provider_record_not_found', __( 'This record does not exist in the source of official records.', 'iarf-network' ), 404 );
    }

    private static function request_not_needed(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_request_not_needed', __( 'You can include this record yourself.', 'iarf-network' ), 400 );
    }

    private static function sharing_not_found(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_sharing_not_found', __( 'This group does not include or exclude that record.', 'iarf-network' ), 404 );
    }

    public static function invalid_ref(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_invalid_ref', __( 'Name the record by its type and id as the source of records gives them.', 'iarf-network' ), 400 );
    }
}
