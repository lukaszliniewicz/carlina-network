<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What a mirror is in the group's directory: what it shows, which of its
 * fields nobody in the group may change while it is linked, that it cannot be
 * moved to the trash from the directory, and how a mirror that left comes
 * back as the group's own record.
 *
 * Reads the Network's own links only. The provider is asked for its labels
 * and, for a linked mirror, where the reader may open the record; never for
 * the record itself.
 */
final class IARF_Group_Contacts_Mirror_Rules {
    /**
     * The provider-owned fields a departed mirror hides: the owned name, the
     * key the single read shows it under, and the value shown instead.
     */
    private const HIDDEN_WHEN_DEPARTED = [
        'emails'         => [ 'emails', [] ],
        'phones'         => [ 'phones', [] ],
        'web_profiles'   => [ 'web_profiles', [] ],
        'website'        => [ 'website', '' ],
        'country'        => [ 'country', '' ],
        'verified_month' => [ 'verified_month', '' ],
        'languages'      => [ 'languages', [] ],
        'parent_id'      => [ 'parent', null ],
    ];

    /** The record's link, or null for a record that never came from a provider. */
    public static function link( int $contact_id ): ?array {
        if ( $contact_id <= 0 || ! IARF_Group_Contacts_Schema::is_current() ) return null;
        return IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id );
    }

    /**
     * Links of a page of records, in one read.
     *
     * @param int[] $contact_ids
     * @return array<int,array<string,mixed>>
     */
    public static function links( array $contact_ids ): array {
        if ( ! $contact_ids || ! IARF_Group_Contacts_Schema::is_current() ) return [];
        return IARF_Group_Contacts_Official_Store::links_for_contacts( $contact_ids );
    }

    public static function is_linked( ?array $link ): bool {
        return null !== $link && IARF_Group_Contacts_Official_Store::LINKED === $link['status'];
    }

    /**
     * The request keys that name a field the provider owns on a linked
     * mirror, kind included. Affiliations are not among them: a change to
     * them keeps the provider's own rows as they are.
     *
     * @param array<string,mixed> $changes
     * @return list<string>
     */
    public static function refused_fields( ?array $link, array $changes ): array {
        if ( ! self::is_linked( $link ) ) return [];
        $owned = array_diff( array_merge( (array) $link['owned'], [ 'kind' ] ), [ 'affiliations' ] );
        return array_values( array_filter( array_map( 'strval', array_keys( $changes ) ), static fn( $field ) => in_array( $field, $owned, true ) ) );
    }

    /** @param list<string> $fields */
    public static function field_refusal( array $fields ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_field_official',
            __( 'These details come from the official records and cannot be changed in the group.', 'iarf-network' ),
            403,
            [ 'fields' => $fields ]
        );
    }

    /** @param array<string,mixed> $link */
    public static function trash_refusal( array $link ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_official_record',
            sprintf(
                /* translators: %s: the name of the source of official records, such as "Example records". */
                __( 'This record is shared from %s. A site administrator can stop sharing it with this group in Admin > Contacts.', 'iarf-network' ),
                self::labels( (string) $link['provider'] )['name']
            ),
            403
        );
    }

    /** @param array<string,mixed> $link */
    public static function restore_notice( array $link ): string {
        return sprintf(
            /* translators: %s: the name of the source of official records, such as "Example records". */
            __( 'Restored as the group\'s own record. Its details from %s were removed.', 'iarf-network' ),
            self::labels( (string) $link['provider'] )['name']
        );
    }

    /**
     * How a record relates to its source, for the single-record read, and
     * what the reader may do about it: the fields they may write through to
     * the source (Policy::official_writable_fields()), and whether they may
     * stop sharing the record with the group (a steward or site
     * administrator on a route that acts for official records, a linked
     * record, and a site administrator, a record that is not admin_only, or
     * a steward of a group that lets stewards share admin_only records).
     *
     * @return array{badge:string,status:string,scopes:list<string>,owned:list<string>,url:string,admin_only:?bool,writable:list<string>,can_remove:bool}|null
     */
    public static function official( ?array $link, IARF_Group_Contacts_Policy $policy ): ?array {
        if ( null === $link ) return null;
        $provider = IARF_Group_Contacts_Providers::get( (string) $link['provider'] );
        $labels = null !== $provider ? IARF_Group_Contacts_Provider_Calls::labels( $provider ) : IARF_Group_Contacts_Provider_Calls::fallback_labels();
        $linked = self::is_linked( $link );

        $scopes = [];
        $designation = IARF_Group_Contacts_Official_Store::get( $policy->group_id() );
        if ( null !== $designation ) {
            foreach ( (array) $link['scopes'] as $scope_id ) {
                $scopes[] = (string) ( $designation['scope_labels'][ $scope_id ] ?? $scope_id );
            }
        }
        $url = '';
        if ( $linked && null !== $provider ) {
            $url = IARF_Group_Contacts_Provider_Calls::record_url( $provider, [ 'type' => (string) $link['external_type'], 'id' => (string) $link['external_id'] ], $policy->user_id() );
        }
        $admin_only = $link['admin_only'] ?? null;
        return [
            'badge'      => $labels['badge'],
            'status'     => (string) $link['status'],
            'scopes'     => $scopes,
            'owned'      => $linked ? array_values( array_map( 'strval', (array) $link['owned'] ) ) : [],
            'url'        => $url,
            'admin_only' => is_bool( $admin_only ) ? $admin_only : null,
            'writable'   => $policy->official_writable_fields( $link ),
            'can_remove' => $linked && $policy->can_steward() && ( false === $admin_only || $policy->may_share_admin_only() ),
        ];
    }

    /**
     * A departed mirror sits in the trash no longer shared: it shows none of
     * the details its source owned.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    public static function hide_departed( array $record, ?array $link ): array {
        if ( null === $link || IARF_Group_Contacts_Official_Store::DEPARTED !== $link['status'] ) return $record;
        foreach ( self::HIDDEN_WHEN_DEPARTED as $field => [ $key, $empty ] ) {
            if ( in_array( $field, (array) $link['owned'], true ) && array_key_exists( $key, $record ) ) $record[ $key ] = $empty;
        }
        return $record;
    }

    /**
     * A WHERE fragment, for the records under $alias, that leaves out a
     * departed mirror whose source owned $field: what it hides must not make
     * it match a search or a filter either.
     *
     * @return array{0:string,1:string} The fragment, and the value of its one placeholder.
     */
    public static function unless_departed_owning( string $alias, string $field ): array {
        return [
            'NOT EXISTS ( SELECT 1 FROM ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . " dl WHERE dl.contact_id = {$alias}.id AND dl.status = '" . IARF_Group_Contacts_Official_Store::DEPARTED . "' AND dl.owned LIKE %s ESCAPE '!' )",
            IARF_Group_Contacts_Store::like( '"' . $field . '"' ),
        ];
    }

    /**
     * A departed mirror restored from the trash becomes the group's own
     * record: every field its source owned is cleared (the name stays), its
     * provider-owned affiliation goes, and its link is remembered. Inside the
     * caller's transaction; the caller has moved the revision.
     *
     * @param array<string,mixed> $link
     * @return list<string>|WP_Error The fields cleared.
     */
    public static function forget_owned( int $contact_id, array $link ): array|WP_Error {
        global $wpdb;
        $owned = (array) $link['owned'];
        $columns = [];
        $cleared = [];
        foreach ( [ 'phones' => '[]', 'web_profiles' => '[]', 'website' => '', 'country' => '', 'verified_month' => '', 'languages' => '[]' ] as $field => $empty ) {
            if ( ! in_array( $field, $owned, true ) ) continue;
            $columns[ $field ] = $empty;
            $cleared[] = $field;
        }
        if ( in_array( 'emails', $owned, true ) ) {
            if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $contact_id ] ) ) return IARF_Group_Contacts_Store::storage_error();
            $cleared[] = 'emails';
        }
        if ( $columns && false === $wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), $columns, [ 'id' => $contact_id ] ) ) {
            return IARF_Group_Contacts_Store::storage_error();
        }
        if ( in_array( 'parent_id', $owned, true ) ) {
            if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET parent_id = NULL WHERE id = %d', IARF_Group_Contacts_Schema::table( 'contacts' ), $contact_id ) ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            $cleared[] = 'parent_id';
        }
        if ( in_array( 'affiliations', $owned, true ) ) {
            if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'person_id' => $contact_id, 'source' => 'provider' ] ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            $cleared[] = 'affiliations';
        }
        $remembered = $wpdb->update(
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            [ 'status' => IARF_Group_Contacts_Official_Store::REMEMBERED ],
            [ 'id' => (int) $link['id'] ]
        );
        if ( false === $remembered ) return IARF_Group_Contacts_Store::storage_error();
        return $cleared;
    }

    /** @return array{name:string,badge:string} */
    private static function labels( string $provider_key ): array {
        $provider = IARF_Group_Contacts_Providers::get( $provider_key );
        return null !== $provider ? IARF_Group_Contacts_Provider_Calls::labels( $provider ) : IARF_Group_Contacts_Provider_Calls::fallback_labels();
    }
}
