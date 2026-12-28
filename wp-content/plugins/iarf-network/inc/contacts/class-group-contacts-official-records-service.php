<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Linking a group's record to an official record, and proposing a group's
 * record to the source as a new official record, for stewards and site
 * administrators, in the app or through an agent the site and the group
 * allow (phases 3d and 3e).
 *
 * Both hold the group's reconcile lock from their first read to their last
 * write, call the provider before the transaction that changes the group and
 * never inside it, and answer the contact id: the caller reads the record as
 * its own route answers it. The only notice either sends is the one a
 * steward's link to a member's or an individual's record sends to site
 * administrators, once committed.
 */
final class IARF_Group_Contacts_Official_Records_Service {
    /**
     * Link the group's record to an official record it does not hold yet,
     * or link a remembered record to its own official record again. The
     * group includes the official record from then on.
     *
     * @param array<string,mixed>            $ref    type and id.
     * @param array{role:string,user_id:int} $actor  site_admin or steward.
     * @param IARF_Group_Contacts_Policy|null $policy In the group, whose edit right is checked again under the lock.
     */
    public function link( int $group_id, int $contact_id, array $ref, array $actor, ?IARF_Group_Contacts_Policy $policy = null ): int|WP_Error {
        $provider = self::provider_of( $group_id );
        if ( is_wp_error( $provider ) ) return $provider;
        $ref = [ 'type' => $ref['type'] ?? null, 'id' => $ref['id'] ?? null ];
        if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( $ref ) ) return IARF_Group_Contacts_Sharing_Service::invalid_ref();
        return $this->locked( $group_id, fn() => self::edit_refusal( $policy, $contact_id ) ?? $this->link_locked( $group_id, $contact_id, $ref, $actor ) );
    }

    /**
     * Propose the group's record to the source as a new official record in
     * one of the group's scopes, and link the record to it. The scope holds
     * the new record, so no include is saved. Unless $confirm_new, a likely
     * duplicate in the source stops it, with the matches to link to instead.
     *
     * @param array{role:string,user_id:int} $actor  site_admin or steward.
     * @param IARF_Group_Contacts_Policy|null $policy In the group, whose edit right is checked again under the lock.
     */
    public function propose( int $group_id, int $contact_id, string $scope_id, bool $confirm_new, array $actor, ?IARF_Group_Contacts_Policy $policy = null ): int|WP_Error {
        $provider = self::provider_of( $group_id );
        if ( is_wp_error( $provider ) ) return $provider;
        if ( ! IARF_Group_Contacts_Provider_Calls::writable( $provider ) ) return self::read_only_refusal( $provider );
        return $this->locked( $group_id, fn() => self::edit_refusal( $policy, $contact_id ) ?? $this->propose_locked( $group_id, $contact_id, $scope_id, $confirm_new, $actor ) );
    }

    // --- A site administrator's records outside groups (3e) -------------------

    /**
     * A provider record as a site administrator reads it outside any group:
     * the fields the Network may write, its organisation, and the groups
     * that hold it with their linked records.
     *
     * @return array{record:array<string,mixed>}|WP_Error
     */
    public function source_record( string $provider_key, string $type, string $id, int $user_id ): array|WP_Error {
        $provider = IARF_Group_Contacts_Providers::get( $provider_key );
        if ( null === $provider ) return IARF_Group_Contacts_Sharing_Service::provider_not_found();
        $ref = [ 'type' => $type, 'id' => $id ];
        if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( $ref ) ) return IARF_Group_Contacts_Sharing_Service::invalid_ref();
        $record = self::read_as_site_admin( $provider, $ref, $user_id );
        if ( is_wp_error( $record ) ) return $record;
        return [ 'record' => self::source_view( $provider_key, $record ) ];
    }

    /**
     * A site administrator changes a provider record outside any group: the
     * record is read first (the values before), then written as the site
     * administrator, guarded by the revision they last saw; the change goes
     * into the history and every group that holds the record is due for a
     * reconcile, which brings its record up to date. A read showing another
     * revision than the one they saw is a conflict, and nothing is written.
     *
     * @param array<string,mixed> $fields Contract 3d section 2 keys, checked again here.
     * @return array{record:array<string,mixed>}|WP_Error The record as source_record() answers it, after the write.
     */
    public function update_source_record( string $provider_key, string $type, string $id, int $expected_revision, array $fields, int $user_id ): array|WP_Error {
        $provider = IARF_Group_Contacts_Providers::get( $provider_key );
        if ( null === $provider ) return IARF_Group_Contacts_Sharing_Service::provider_not_found();
        $ref = [ 'type' => $type, 'id' => $id ];
        if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( $ref ) ) return IARF_Group_Contacts_Sharing_Service::invalid_ref();
        $refusal = self::fields_refusal( $fields );
        if ( null !== $refusal ) return $refusal;
        // An address erased or kept out site-wide is never written back.
        if ( self::suppressed( IARF_Group_Contacts_Suppression::SITE_WIDE, (array) ( $fields['emails'] ?? [] ) ) ) return IARF_Group_Contacts_Store::address_unavailable();
        if ( ! IARF_Group_Contacts_Provider_Calls::writable( $provider ) ) return self::read_only_refusal( $provider );

        // No write without the values it replaces.
        $before = self::read_as_site_admin( $provider, $ref, $user_id );
        if ( is_wp_error( $before ) ) return $before;
        if ( (int) $before['revision'] !== $expected_revision ) return self::source_conflict( $provider, (int) $before['revision'] );
        $actor = [ 'role' => 'site_admin', 'user_id' => $user_id ];
        $record = IARF_Group_Contacts_Provider_Calls::update( $provider, $ref, $fields, $expected_revision, $actor );
        if ( is_wp_error( $record ) ) {
            if ( 'provider_conflict' !== $record->get_error_code() ) return self::write_refusal( $record, $provider, 0, $provider_key, $actor );
            $data = $record->get_error_data();
            return self::source_conflict( $provider, (int) ( is_array( $data ) ? ( $data['current_revision'] ?? 0 ) : 0 ) );
        }
        // A write that changed nothing in the source leaves no history.
        if ( (int) $record['revision'] !== (int) $before['revision'] ) {
            $keys = array_keys( $fields );
            IARF_Group_Contacts_Official_History::record_or_log( [
                'group_id'        => 0,
                'contact_id'      => null,
                'provider'        => $provider_key,
                'type'            => $type,
                'external_id'     => $id,
                'display_name'    => (string) $record['fields']['display_name'],
                'before'          => IARF_Group_Contacts_Official_History::values_of( $before['fields'], $keys ),
                'after'           => IARF_Group_Contacts_Official_History::values_of( $record['fields'], $keys ),
                'revision_before' => (int) $before['revision'],
                'revision_after'  => (int) $record['revision'],
                'user_id'         => $user_id,
                'role'            => 'site_admin',
                'via'             => IARF_Group_Contacts_Request_Origin::current(),
            ] );
        }
        foreach ( array_keys( self::holder_groups( $provider_key, $type, $id ) ) as $group_id ) {
            IARF_Group_Contacts_Official_Store::mark_due( $group_id );
        }
        return [ 'record' => self::source_view( $provider_key, $record ) ];
    }

    /**
     * Why the fields of a write outside groups cannot be sent, or null: they
     * must be an object of 1 to 8 contract 3d section 2 keys, each value as
     * IARF_Group_Contacts_Provider_Calls::checked_field() takes it, a phone
     * or web profile with exactly its two strings. A refusal names the key
     * at fault, or "fields" when the whole is not such an object.
     */
    public static function fields_refusal( $fields ): ?WP_Error {
        $message = __( 'Give the fields to change as an object of the source\'s fields, each in its own format.', 'iarf-network' );
        if ( ! is_array( $fields ) || ! $fields || array_is_list( $fields ) || count( $fields ) > count( IARF_Group_Contacts_Provider_Calls::WRITE_KEYS ) ) {
            return IARF_Group_Contacts_Store::invalid( 'fields', $message );
        }
        foreach ( $fields as $key => $value ) {
            if ( ! is_string( $key ) || ! in_array( $key, IARF_Group_Contacts_Provider_Calls::WRITE_KEYS, true ) ) return IARF_Group_Contacts_Store::invalid( 'fields', $message );
            if ( null === IARF_Group_Contacts_Provider_Calls::checked_field( $key, $value ) ) return IARF_Group_Contacts_Store::invalid( $key, $message );
            if ( 'phones' !== $key && 'web_profiles' !== $key ) continue;
            $shape = 'phones' === $key ? [ 'label', 'number' ] : [ 'label', 'url' ];
            foreach ( $value as $entry ) {
                $keys = array_keys( $entry );
                sort( $keys );
                if ( $keys !== $shape ) return IARF_Group_Contacts_Store::invalid( $key, $message );
            }
        }
        return null;
    }

    /**
     * The groups that hold a provider record (an include or a scope, not an
     * exclude), each with its linked record, if any.
     *
     * @return array<int,?int> Group id to contact id.
     */
    public static function holder_groups( string $provider_key, string $type, string $id ): array {
        $holders = [];
        foreach ( IARF_Group_Contacts_Official_Store::holders( $provider_key, $type, $id ) as $group_id => $how ) {
            if ( IARF_Group_Contacts_Official_Store::EXCLUDE === $how ) continue;
            $link = IARF_Group_Contacts_Official_Store::links( $group_id, $provider_key )[ $type . ':' . $id ] ?? null;
            $holders[ $group_id ] = null !== $link && IARF_Group_Contacts_Official_Store::LINKED === $link['status'] ? (int) $link['contact_id'] : null;
        }
        return $holders;
    }

    /** The source takes no writes from the Network. */
    public static function read_only_refusal( IARF_Group_Contacts_Provider $provider ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_official_read_only',
            /* translators: %s: the name of the source of official records, such as "Example records". */
            sprintf( __( '%s does not accept changes from groups.', 'iarf-network' ), self::source_name( $provider ) ),
            409
        );
    }

    /**
     * @param array{type:string,id:string} $ref
     * @return array<string,mixed>|WP_Error
     */
    private static function read_as_site_admin( IARF_Group_Contacts_Provider $provider, array $ref, int $user_id ): array|WP_Error {
        return self::read_record( $provider, $ref, [ 'role' => 'site_admin', 'user_id' => $user_id ] );
    }

    /**
     * One record read from the source as this actor: a source that cannot
     * answer is unavailable; one that answers without the record does not
     * have it.
     *
     * @param array{type:string,id:string}   $ref
     * @param array{role:string,user_id:int} $actor
     * @return array<string,mixed>|WP_Error As IARF_Group_Contacts_Provider_Calls::records() gives it.
     */
    public static function read_record( IARF_Group_Contacts_Provider $provider, array $ref, array $actor ): array|WP_Error {
        $read = IARF_Group_Contacts_Provider_Calls::records( $provider, [ $ref ], $actor );
        if ( is_wp_error( $read ) ) return IARF_Group_Contacts_Official_Service::provider_unavailable();
        return $read['items'][ $ref['type'] . ':' . $ref['id'] ] ?? IARF_Group_Contacts_Sharing_Service::record_not_found();
    }

    /** The record changed in the source since the site administrator read it outside groups. */
    private static function source_conflict( IARF_Group_Contacts_Provider $provider, int $current_revision ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_official_conflict',
            /* translators: %s: the name of the source of official records, such as "Example records". */
            sprintf( __( 'This record changed in %s since you read it. Read it again before you change it.', 'iarf-network' ), self::source_name( $provider ) ),
            409,
            [ 'current_revision' => $current_revision ]
        );
    }

    /**
     * @param array<string,mixed> $record As IARF_Group_Contacts_Provider_Calls gives it.
     * @return array<string,mixed>
     */
    private static function source_view( string $provider_key, array $record ): array {
        $fields = [];
        foreach ( IARF_Group_Contacts_Provider_Calls::WRITE_KEYS as $key ) {
            if ( array_key_exists( $key, $record['fields'] ) ) $fields[ $key ] = $record['fields'][ $key ];
        }
        $holders = [];
        foreach ( self::holder_groups( $provider_key, (string) $record['type'], (string) $record['id'] ) as $group_id => $contact_id ) {
            $holders[] = [ 'group' => [ 'id' => $group_id, 'name' => IARF_Group_Contacts_Official_Service::group_name( $group_id ) ], 'contact_id' => $contact_id ];
        }
        return [
            'provider'     => $provider_key,
            'type'         => (string) $record['type'],
            'external_id'  => (string) $record['id'],
            'revision'     => (int) $record['revision'],
            'admin_only'   => $record['admin_only'],
            'fields'       => $fields,
            'organisation' => $record['fields']['organisation'] ?? null,
            'holders'      => $holders,
        ];
    }

    /**
     * The record as the person may reach it once the lock is held: a record
     * restricted or hidden since the route checked it is refused as an update
     * would refuse it. Null when they may still edit it, or with no policy
     * (an administrator's route).
     */
    private static function edit_refusal( ?IARF_Group_Contacts_Policy $policy, int $contact_id ): ?WP_Error {
        if ( null === $policy || $policy->can_edit_contact( $contact_id ) ) return null;
        return $policy->can_view_contact( $contact_id ) ? IARF_Group_Contacts_Store::forbidden() : IARF_Group_Contacts_Store::not_found();
    }

    // --- Under the lock ----------------------------------------------------

    /**
     * @param array{type:string,id:string}   $ref
     * @param array{role:string,user_id:int} $actor
     */
    private function link_locked( int $group_id, int $contact_id, array $ref, array $actor ): int|WP_Error {
        $official = self::official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        $provider = IARF_Group_Contacts_Providers::get( $official['provider'] );
        if ( null === $provider ) return IARF_Group_Contacts_Official_Service::provider_unavailable();
        $contact = self::contact_of( $group_id, $contact_id );
        if ( null === $contact ) return IARF_Group_Contacts_Store::not_found();
        $link = IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id );
        $same = null !== $link && $link['provider'] === $official['provider'] && $link['external_type'] === $ref['type'] && $link['external_id'] === $ref['id'];
        if ( null !== $link && ( IARF_Group_Contacts_Official_Store::LINKED === $link['status'] || ! $same ) ) return self::link_refusal( $link );

        $read = IARF_Group_Contacts_Provider_Calls::records( $provider, [ $ref ], $actor );
        if ( is_wp_error( $read ) ) return IARF_Group_Contacts_Official_Service::provider_unavailable();
        $record = $read['items'][ $ref['type'] . ':' . $ref['id'] ] ?? null;
        if ( null === $record ) return IARF_Group_Contacts_Sharing_Service::record_not_found();
        // A member's or an individual's record: a steward links it only where
        // the group lets stewards share such records.
        $steward = 'steward' === $actor['role'];
        if ( $steward && $record['admin_only'] && empty( $official['stewards_share'] ) ) return IARF_Group_Contacts_Sharing_Service::admin_only_refusal();
        // Nor over a site administrator's exclude of one: that stays theirs.
        $kept_out = IARF_Group_Contacts_Official_Store::sharing_for_checked( $group_id, $official['provider'], $ref['type'], $ref['id'] );
        if ( is_wp_error( $kept_out ) ) return $kept_out;
        if ( $steward && IARF_Group_Contacts_Sharing_Service::site_admin_exclude( $kept_out, $record['admin_only'] ) ) return IARF_Group_Contacts_Sharing_Service::site_admin_exclude_refusal();
        if ( $record['kind'] !== (string) $contact['kind'] ) {
            return IARF_Group_Contacts_Store::error( 'contacts_official_kind', __( 'A person can only be linked to a person, and an organisation to an organisation.', 'iarf-network' ), 400 );
        }
        if ( self::suppressed( $group_id, $record['fields']['emails'] ) ) return IARF_Group_Contacts_Store::address_unavailable();
        $held = IARF_Group_Contacts_Official_Store::links( $group_id, $official['provider'] )[ $ref['type'] . ':' . $ref['id'] ] ?? null;
        if ( null !== $held && IARF_Group_Contacts_Official_Store::LINKED === $held['status'] && (int) $held['contact_id'] !== $contact_id ) {
            return IARF_Group_Contacts_Store::error( 'contacts_official_held', __( 'Another record in this group is already linked to that record.', 'iarf-network' ), 409, [ 'contact_id' => (int) $held['contact_id'] ] );
        }

        $user_id = (int) $actor['user_id'];
        $via = IARF_Group_Contacts_Request_Origin::current();
        $writer = new IARF_Group_Contacts_Mirror_Writer( $group_id, $official['provider'] );
        // A steward's include of a member's or an individual's record waits
        // for a site administrator's review.
        $steward_shared = $steward && (bool) $record['admin_only'];
        $role = (string) $actor['role'];
        $linked = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $contact_id, $official, $ref, $record, $link, $user_id, $role, $via, $writer, $steward_shared ) {
            // The group includes the record now: an exclude, request or
            // declined request of it is replaced; an include stays as it is.
            $row = IARF_Group_Contacts_Official_Store::sharing_for_checked( $group_id, $official['provider'], $ref['type'], $ref['id'] );
            if ( is_wp_error( $row ) ) return $row;
            $included = null === $row || IARF_Group_Contacts_Official_Store::INCLUDE !== $row['mode'];
            if ( $included ) {
                $saved = IARF_Group_Contacts_Official_Store::save_sharing( $group_id, $official['provider'], $ref['type'], $ref['id'], IARF_Group_Contacts_Official_Store::INCLUDE, (string) $record['fields']['display_name'], (bool) $record['admin_only'], $user_id, $role, $steward_shared );
                if ( ! $saved ) return IARF_Group_Contacts_Store::storage_error();
            }
            $change_id = $writer->link_existing( $contact_id, $record, $link, $user_id, 'linked', $via );
            if ( is_wp_error( $change_id ) ) return $change_id;
            IARF_Group_Contacts_Official_Store::mark_due( $group_id );
            $now = $included ? IARF_Group_Contacts_Official_Store::sharing_for( $group_id, $official['provider'], $ref['type'], $ref['id'] ) : null;
            return [ 'replaced' => null !== $row && $included ? $row['id'] : 0, 'sharing_id' => null !== $now ? $now['id'] : 0, 'change_id' => $change_id ];
        } );
        if ( is_wp_error( $linked ) ) return $linked;
        // Once committed: the notices of a row the include replaced go, and a
        // steward's include of an admin_only record is announced.
        if ( $linked['replaced'] > 0 ) IARF_Group_Contacts_Official_Notices::clear( [ $linked['replaced'] ] );
        if ( $steward_shared && $linked['sharing_id'] > 0 ) {
            IARF_Group_Contacts_Official_Notices::send( IARF_Group_Contacts_Official_Notices::STEWARD_SHARED, $linked['sharing_id'], $group_id, $linked['change_id'], $user_id );
        }
        return $contact_id;
    }

    /** @param array{role:string,user_id:int} $actor */
    private function propose_locked( int $group_id, int $contact_id, string $scope_id, bool $confirm_new, array $actor ): int|WP_Error {
        $official = self::official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        $provider = IARF_Group_Contacts_Providers::get( $official['provider'] );
        if ( null === $provider ) return IARF_Group_Contacts_Official_Service::provider_unavailable();
        if ( ! in_array( $scope_id, $official['scopes'], true ) ) return self::scope_refusal();
        $contact = self::contact_of( $group_id, $contact_id );
        if ( null === $contact ) return IARF_Group_Contacts_Store::not_found();
        $link = IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id );
        if ( null !== $link ) return self::link_refusal( $link );

        $kind = (string) $contact['kind'];
        $fields = self::fields_of( $contact );
        if ( count( $fields['emails'] ) > IARF_Group_Contacts_Provider_Calls::MAX_EMAILS ) return self::too_many_addresses( $provider );
        // A suppressed address is never mirrored, so the record could not be
        // linked once the source held it.
        if ( self::suppressed( $group_id, $fields['emails'] ) ) return IARF_Group_Contacts_Store::address_unavailable();

        $record = IARF_Group_Contacts_Provider_Calls::create( $provider, $kind, $fields, $scope_id, $actor, $confirm_new );
        if ( is_wp_error( $record ) ) return self::write_refusal( $record, $provider, $group_id, $official['provider'], $actor );

        $user_id = (int) $actor['user_id'];
        $via = IARF_Group_Contacts_Request_Origin::current();
        $writer = new IARF_Group_Contacts_Mirror_Writer( $group_id, $official['provider'] );
        $linked = IARF_Group_Contacts_Store::transaction( static function () use ( $group_id, $contact_id, $record, $user_id, $via, $writer ) {
            $written = $writer->link_existing( $contact_id, $record, null, $user_id, 'proposed', $via );
            if ( is_wp_error( $written ) ) return $written;
            IARF_Group_Contacts_Official_Store::mark_due( $group_id );
            return $contact_id;
        } );
        return is_wp_error( $linked ) ? $linked : $contact_id;
    }

    // --- Shared with writing through -----------------------------------------

    /**
     * A provider's refusal of a write as the group's routes answer it.
     * provider_conflict is the caller's to handle before this.
     *
     * @param string                         $provider_key With $group_id, for the hits of a duplicate.
     * @param array{role:string,user_id:int} $actor        As whom the write was sent; a steward's duplicate matches carry no administrators-only people.
     */
    public static function write_refusal( WP_Error $error, IARF_Group_Contacts_Provider $provider, int $group_id, string $provider_key, array $actor ): WP_Error {
        $data = $error->get_error_data();
        $data = is_array( $data ) ? $data : [];
        $name = self::source_name( $provider );
        switch ( $error->get_error_code() ) {
            case 'provider_duplicate':
                [ $links, $sharing ] = IARF_Group_Contacts_Sharing_Service::group_state( $group_id, $provider_key );
                $matches = IARF_Group_Contacts_Sharing_Service::hide_admin_only_people( (array) ( $data['matches'] ?? [] ), $group_id, $actor );
                return IARF_Group_Contacts_Store::error(
                    'contacts_official_duplicate',
                    /* translators: %s: the name of the source of official records, such as "Example records". */
                    sprintf( __( '%s may already have this record. Link to it, or add it as new.', 'iarf-network' ), $name ),
                    409,
                    [ 'matches' => IARF_Group_Contacts_Sharing_Service::with_group( $matches, $links, $sharing ) ]
                );
            case 'provider_invalid_fields':
                $fields = array_values( (array) ( $data['fields'] ?? [] ) );
                return IARF_Group_Contacts_Store::error( 'contacts_invalid', $error->get_error_message(), 400, [ 'field' => (string) ( $fields[0] ?? '' ), 'fields' => $fields ] );
            case 'provider_unknown_scope':
                return self::scope_refusal();
            case 'provider_forbidden':
                return IARF_Group_Contacts_Store::error(
                    'contacts_official_forbidden',
                    /* translators: %s: the name of the source of official records, such as "Example records". */
                    sprintf( __( '%s did not allow this change.', 'iarf-network' ), $name ),
                    403
                );
            case 'provider_not_found':
                return IARF_Group_Contacts_Sharing_Service::record_not_found();
        }
        return IARF_Group_Contacts_Official_Service::provider_unavailable();
    }

    /** More addresses than the source keeps for one record. */
    public static function too_many_addresses( IARF_Group_Contacts_Provider $provider ): WP_Error {
        return IARF_Group_Contacts_Store::invalid(
            'emails',
            /* translators: %s: the name of the source of official records, such as "Example records". */
            sprintf( __( '%s keeps at most three email addresses for a record. Remove one first.', 'iarf-network' ), self::source_name( $provider ) )
        );
    }

    /**
     * What the admin routes answer after a link or a proposal: the record's
     * id, revision and link, never its fields.
     *
     * @return array{contact_id:int,revision:int,official:array{status:string,type:string,external_id:string}|null}
     */
    public static function summary( int $group_id, int $contact_id ): array {
        global $wpdb;
        $revision = $wpdb->get_var( $wpdb->prepare( 'SELECT revision FROM %i WHERE id = %d AND group_id = %d', IARF_Group_Contacts_Schema::table( 'contacts' ), $contact_id, $group_id ) );
        $link = IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id );
        return [
            'contact_id' => $contact_id,
            'revision'   => (int) $revision,
            'official'   => null === $link ? null : [ 'status' => (string) $link['status'], 'type' => (string) $link['external_type'], 'external_id' => (string) $link['external_id'] ],
        ];
    }

    public static function source_name( IARF_Group_Contacts_Provider $provider ): string {
        return IARF_Group_Contacts_Provider_Calls::labels( $provider )['name'];
    }

    // --- Internals -----------------------------------------------------------

    /**
     * @param callable(): (int|WP_Error) $work
     */
    private function locked( int $group_id, callable $work ): int|WP_Error {
        if ( ! IARF_Group_Contacts_Reconcile::lock( $group_id, IARF_Group_Contacts_Official_Service::LOCK_WAIT ) ) return IARF_Group_Contacts_Official_Service::busy();
        try {
            return $work();
        } finally {
            IARF_Group_Contacts_Reconcile::unlock( $group_id );
        }
    }

    /** The group's registered provider, or why there is none. */
    private static function provider_of( int $group_id ): IARF_Group_Contacts_Provider|WP_Error {
        $official = self::official_of( $group_id );
        if ( is_wp_error( $official ) ) return $official;
        return IARF_Group_Contacts_Providers::get( $official['provider'] ) ?? IARF_Group_Contacts_Official_Service::provider_unavailable();
    }

    /** @return array<string,mixed>|WP_Error The designation, read anew. */
    private static function official_of( int $group_id ): array|WP_Error {
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return IARF_Group_Contacts_Official_Service::not_official();
        IARF_Group_Contacts_Official_Store::forget( $group_id );
        return IARF_Group_Contacts_Official_Store::get( $group_id ) ?? IARF_Group_Contacts_Official_Service::not_official();
    }

    /** @return array<string,mixed>|null The group's record, when it exists and is not in the trash. */
    private static function contact_of( int $group_id, int $contact_id ): ?array {
        global $wpdb;
        if ( $contact_id <= 0 ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d AND group_id = %d AND deleted_at IS NULL',
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            $contact_id,
            $group_id
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /**
     * A record with a link already: linked to an official record, or
     * remembered (or departed) from one, which only that record may link.
     *
     * @param array<string,mixed> $link
     */
    private static function link_refusal( array $link ): WP_Error {
        $provider = IARF_Group_Contacts_Providers::get( (string) $link['provider'] );
        $name = null !== $provider ? self::source_name( $provider ) : IARF_Group_Contacts_Provider_Calls::fallback_labels()['name'];
        if ( IARF_Group_Contacts_Official_Store::LINKED === $link['status'] ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_official_linked',
                /* translators: %s: the name of the source of official records, such as "Example records". */
                sprintf( __( 'This record is already linked to a record in %s.', 'iarf-network' ), $name ),
                409
            );
        }
        return IARF_Group_Contacts_Store::error(
            'contacts_official_remembered',
            /* translators: %s: the name of the source of official records, such as "Example records". */
            sprintf( __( 'This record was shared from %s before. It can only be linked to that record again.', 'iarf-network' ), $name ),
            409
        );
    }

    private static function scope_refusal(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_official_scope', __( 'Choose one of the group\'s categories.', 'iarf-network' ), 400 );
    }

    /** @param string[] $emails */
    private static function suppressed( int $group_id, array $emails ): bool {
        foreach ( $emails as $email ) {
            if ( IARF_Group_Contacts_Suppression::is_suppressed( $group_id, (string) $email ) ) return true;
        }
        return false;
    }

    /**
     * What a proposal sends: the record's own values of the fields the
     * source keeps, never an organisation or a parent. Addresses primary
     * first; languages for a person only.
     *
     * @param array<string,mixed> $contact
     * @return array<string,mixed>
     */
    private static function fields_of( array $contact ): array {
        global $wpdb;
        $emails = array_map( static fn( $email ) => strtolower( (string) $email ), (array) $wpdb->get_col( $wpdb->prepare(
            'SELECT email FROM %i WHERE contact_id = %d ORDER BY is_primary DESC, id ASC',
            IARF_Group_Contacts_Schema::table( 'emails' ),
            (int) $contact['id']
        ) ) );
        $phones = [];
        foreach ( IARF_Group_Contacts_Store::decode_list( $contact['phones'] ) as $phone ) {
            if ( is_array( $phone ) ) $phones[] = [ 'number' => (string) ( $phone['number'] ?? '' ), 'label' => (string) ( $phone['label'] ?? '' ) ];
        }
        $profiles = [];
        foreach ( IARF_Group_Contacts_Store::decode_list( $contact['web_profiles'] ) as $profile ) {
            if ( is_array( $profile ) ) $profiles[] = [ 'url' => (string) ( $profile['url'] ?? '' ), 'label' => (string) ( $profile['label'] ?? '' ) ];
        }
        $fields = [
            'display_name'   => (string) $contact['display_name'],
            'emails'         => array_values( array_unique( $emails ) ),
            'phones'         => $phones,
            'website'        => (string) $contact['website'],
            'web_profiles'   => $profiles,
            'country'        => (string) $contact['country'],
            'verified_month' => (string) $contact['verified_month'],
        ];
        if ( 'person' === $contact['kind'] ) {
            $fields['languages'] = array_values( array_map( 'strval', array_filter( IARF_Group_Contacts_Store::decode_list( $contact['languages'] ), 'is_string' ) ) );
        }
        return $fields;
    }
}
