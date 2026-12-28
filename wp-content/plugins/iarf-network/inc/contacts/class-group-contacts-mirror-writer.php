<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The reconcile's writes to one official group: a provider record applied to
 * its mirror, a mirror leaving the scope, and the relationships between
 * mirrors. Each record is written in its own transaction; nothing here calls
 * the provider.
 *
 * While linked, the provider owns the fields in OWNED (and languages when it
 * holds them, an organisation's parent, a person's current organisation) and
 * the group owns everything else: notes, stage, lead, next step, known by,
 * labels, restrictions, entries, links, sources, contact guidance, location
 * and the group's own affiliations are never written here. Every change the
 * reconcile makes is logged with `via` system and no user, field names only;
 * a link a person makes (link_existing()) names that person and their route.
 */
final class IARF_Group_Contacts_Mirror_Writer {
    /** Fields the provider owns on every mirror. */
    public const OWNED = [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month' ];
    private const MAX_PARENT_DEPTH = 20;
    private const MAX_LANGUAGES = 10;
    private const MAX_PROFILE_LABEL = 60;
    /** Details a record holds once, which stay the group's own while the provider leaves them empty. */
    private const SINGLE_DETAILS = [ 'website', 'country', 'verified_month' ];

    /** @var int */
    private $group_id;
    /** @var string */
    private $provider;
    /** @var array<int,array<string,mixed>>|null The group's labels, read once per run. */
    private $labels = null;
    /** @var array<int,bool> Records this run created: their relationships are part of their creation. */
    private $created = [];

    public function __construct( int $group_id, string $provider ) {
        $this->group_id = $group_id;
        $this->provider = $provider;
    }

    /**
     * Apply one fetched provider record. $link is the group's link to it, if
     * any; $item is its index entry (scopes and via).
     *
     * @param array<string,mixed>      $record As IARF_Group_Contacts_Provider_Calls::records() gives it.
     * @param array<string,mixed>      $item   As IARF_Group_Contacts_Provider_Calls::index() gives it.
     * @param array<string,mixed>|null $link   As IARF_Group_Contacts_Official_Store::links() gives it.
     * @return array{outcome:string,departed:bool}|WP_Error outcome: added, matched, refreshed, returned, relinked or suppressed.
     */
    public function apply( array $record, array $item, ?array $link ): array|WP_Error {
        // An organisation keeps its record without a suppressed address, as the eraser leaves it.
        if ( 'organisation' === (string) $record['kind'] ) {
            $record['fields']['emails'] = array_values( array_filter(
                $record['fields']['emails'],
                fn( $email ) => ! IARF_Group_Contacts_Suppression::is_suppressed( $this->group_id, (string) $email )
            ) );
        }
        foreach ( $record['fields']['emails'] as $email ) {
            if ( ! IARF_Group_Contacts_Suppression::is_suppressed( $this->group_id, $email ) ) continue;
            // A suppressed address is never mirrored. A mirror that has one now
            // leaves; one in the trash or kept as the group's own stays so.
            $departed = false;
            if ( null !== $link && IARF_Group_Contacts_Official_Store::LINKED === $link['status'] ) {
                $left = $this->depart( $link, 'left_scope_suppressed' );
                if ( is_wp_error( $left ) ) return $left;
                $departed = true;
            }
            return [ 'outcome' => 'suppressed', 'departed' => $departed ];
        }

        return IARF_Group_Contacts_Store::transaction( function () use ( $record, $item, $link ) {
            $departed = false;
            $contact = null !== $link ? $this->contact_row( (int) $link['contact_id'], true ) : null;
            if ( null !== $link && null === $contact ) {
                // The mirror is gone: its link goes, and the record comes in
                // again as an addition.
                if ( ! $this->delete_link( (int) $link['id'] ) ) return IARF_Group_Contacts_Store::storage_error();
                $link = null;
            } elseif ( null !== $link && $contact['kind'] !== $record['kind'] ) {
                // The provider record changed kind: a linked mirror leaves as
                // any other would, and a departed or remembered one stays as
                // it is. Either keeps its link, so a restore still knows what
                // the provider owned and an erasure still reaches it. The
                // record comes in again as a new mirror of the right kind.
                if ( IARF_Group_Contacts_Official_Store::LINKED === $link['status'] ) {
                    $left = $this->depart_now( $link, 'left_scope', [ 'kind' ] );
                    if ( is_wp_error( $left ) ) return $left;
                    $departed = true;
                }
                $link = null;
            }

            $outcome = null === $link
                ? $this->add( $record, $item )
                : $this->update_mirror( $record, $item, $link, $contact );
            if ( is_wp_error( $outcome ) ) return $outcome;
            if ( ! $this->refresh_sharing_name( $record ) ) return IARF_Group_Contacts_Store::storage_error();
            return [ 'outcome' => $outcome, 'departed' => $departed ];
        } );
    }

    /**
     * A mirror leaves the scope: to the trash, marked as no longer shared,
     * without its provider-owned affiliation. Its fields, addresses and link
     * stay, so an erasure can still reach it.
     *
     * @param array<string,mixed> $link
     * @return true|WP_Error
     */
    public function depart( array $link, string $action = 'left_scope' ): bool|WP_Error {
        return IARF_Group_Contacts_Store::transaction( fn() => $this->depart_now( $link, $action ) );
    }

    /**
     * Step 9 of the reconcile: a person whose provider organisation is a
     * linked mirror here has exactly one provider-owned affiliation to it, and
     * otherwise none; an organisation's parent is the mirror of its provider
     * parent, or none. Only linked mirrors are touched. A cycle is refused
     * and logged, never written. A record this run created keeps revision 1
     * and its creation's log row, which names these fields already.
     *
     * @return array{changed:int,failed:int} Records changed, and records whose change could not be saved.
     */
    public function relationships(): array {
        global $wpdb;
        $links = array_filter( IARF_Group_Contacts_Official_Store::links( $this->group_id, $this->provider ), static function ( $link ) {
            return IARF_Group_Contacts_Official_Store::LINKED === $link['status'];
        } );
        if ( ! $links ) return [ 'changed' => 0, 'failed' => 0 ];
        $mirrors = [];
        foreach ( $links as $key => $link ) $mirrors[ $key ] = (int) $link['contact_id'];
        $in = implode( ',', array_map( 'intval', $mirrors ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() contact ids.
            "SELECT id, kind, parent_id, deleted_at FROM %i WHERE group_id = %d AND id IN ( {$in} )",
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            $this->group_id
        ), ARRAY_A );
        $contacts = [];
        foreach ( (array) $rows as $row ) $contacts[ (int) $row['id'] ] = $row;
        $person_ids = array_keys( array_filter( $contacts, static fn( $row ) => 'person' === $row['kind'] ) );
        $affiliations = $this->provider_affiliations( $person_ids );

        $changed = $failed = 0;
        foreach ( $links as $link ) {
            $contact_id = (int) $link['contact_id'];
            if ( ! isset( $contacts[ $contact_id ] ) ) continue;
            $target = null;
            if ( '' !== $link['rel_type'] && '' !== $link['rel_id'] ) {
                $target_id = $mirrors[ $link['rel_type'] . ':' . $link['rel_id'] ] ?? null;
                $target_row = null !== $target_id ? ( $contacts[ $target_id ] ?? null ) : null;
                if ( is_array( $target_row ) && 'organisation' === $target_row['kind'] && null === $target_row['deleted_at'] ) $target = (int) $target_id;
            }
            // A relationship that already holds is not opened in a transaction: the same test runs again inside it.
            $quiet = isset( $this->created[ $contact_id ] );
            if ( 'person' === $contacts[ $contact_id ]['kind'] ) {
                if ( self::affiliation_holds( $affiliations[ $contact_id ] ?? [], $target, (string) $link['rel_role'] ) ) continue;
                $outcome = $this->set_affiliation( $contact_id, $target, (string) $link['rel_role'], $quiet );
            } else {
                $parent = empty( $contacts[ $contact_id ]['parent_id'] ) ? null : (int) $contacts[ $contact_id ]['parent_id'];
                if ( $parent === $target ) continue;
                $outcome = $this->set_parent( $contact_id, $target, $quiet );
            }
            if ( true === $outcome ) $changed++;
            if ( is_wp_error( $outcome ) ) $failed++;
        }
        return [ 'changed' => $changed, 'failed' => $failed ];
    }

    /**
     * Link a record the group already has to a provider record, at a
     * person's request: the provider's fields written over it as a match
     * writes them (labels of addresses it had stay), one revision step, and
     * a link with no scopes or organisation yet, which the next reconcile's
     * keep() fills. A remembered link of the same record is linked again.
     * Logged as $action with the fields that changed, the person and their
     * route.
     *
     * Runs in the caller's transaction when there is one. Takes no lock and
     * calls nothing: the caller holds the group's reconcile lock, has read
     * the record from the provider and checked the contact, its kind and that
     * no other mirror of the group is linked to the record.
     *
     * @param array<string,mixed>      $record As IARF_Group_Contacts_Provider_Calls::records() gives it.
     * @param array<string,mixed>|null $link   The contact's remembered link to this record, or null.
     * @return int|WP_Error The id of the change-log row, for a notice of the
     *                      link (0 when the row was not written).
     */
    public function link_existing( int $contact_id, array $record, ?array $link, int $user_id, string $action, string $via ): int|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $contact_id, $record, $link, $user_id, $action, $via ) {
            $contact = $this->contact_row( $contact_id, true );
            if ( null === $contact || null !== $contact['deleted_at'] ) return IARF_Group_Contacts_Store::not_found();
            $item = [ 'scopes' => [], 'via' => null ];
            $saved = null === $link
                ? $this->insert_link( $contact_id, $record, $item, $user_id )
                : $this->update_link( (int) $link['id'], $record, $item, true, $user_id );
            if ( ! $saved ) return IARF_Group_Contacts_Store::storage_error();
            $changed = $this->write_fields( $contact, $record['fields'], [], $user_id );
            if ( is_wp_error( $changed ) ) return $changed;
            if ( ! $changed && ! $this->touch( $contact_id, $user_id ) ) return IARF_Group_Contacts_Store::storage_error();
            if ( ! $this->refresh_sharing_name( $record ) ) return IARF_Group_Contacts_Store::storage_error();
            $change_id = IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, $action, $changed, $user_id, $via );
            return false === $change_id ? 0 : $change_id;
        } );
    }

    /**
     * After a write through to the provider, in the caller's transaction:
     * the link learns the record's revision, owned fields and admin_only as
     * the provider answered them. Its scopes and organisation stay.
     *
     * @param array<string,mixed> $record
     */
    public function written_through( int $link_id, array $record ): bool {
        global $wpdb;
        return false !== $wpdb->update( IARF_Group_Contacts_Schema::table( 'external_links' ), [
            'external_revision' => (int) $record['revision'],
            'owned'             => (string) wp_json_encode( $this->owned( $record ) ),
            'admin_only'        => IARF_Group_Contacts_Official_Store::flag( (bool) $record['admin_only'] ),
            'source_items'      => (string) wp_json_encode( self::given_by_source( $record['fields'] ) ),
            'checked_at'        => IARF_Group_Contacts_Store::now(),
        ], [ 'id' => $link_id ] );
    }

    /**
     * What an index entry would say of a linked record, from its link: for
     * applying a record the provider answered outside a reconcile, as the
     * reconcile would.
     *
     * @param array<string,mixed> $link
     * @return array{scopes:list<string>,via:array{type:string,id:string}|null}
     */
    public static function item_of( array $link ): array {
        $via = '' !== (string) $link['via_type'] && '' !== (string) $link['via_id'] ? [ 'type' => (string) $link['via_type'], 'id' => (string) $link['via_id'] ] : null;
        return [ 'scopes' => array_values( array_map( 'strval', (array) $link['scopes'] ) ), 'via' => $via ];
    }

    // --- Adding ----------------------------------------------------------

    /**
     * A record new to the group: linked to the one live record of the same
     * kind that shares an address and has no link to this provider, or
     * created. Two or more such records are never guessed between.
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $item
     * @return string|WP_Error matched or added
     */
    private function add( array $record, array $item ): string|WP_Error {
        $matches = $this->matches( (string) $record['kind'], $record['fields']['emails'] );
        // One record sharing an address is the same person or organisation only when its name is the same too.
        if ( 1 === count( $matches ) && $this->same_name( $matches[0], (string) $record['fields']['display_name'] ) ) {
            $contact_id = $matches[0];
            $contact = $this->contact_row( $contact_id, true );
            if ( null === $contact ) return IARF_Group_Contacts_Store::storage_error();
            if ( ! $this->insert_link( $contact_id, $record, $item ) ) return IARF_Group_Contacts_Store::storage_error();
            $changed = $this->write_fields( $contact, $this->with_own_details( $contact, $record['fields'], self::given_by_source( $record['fields'] ) ), [] );
            if ( is_wp_error( $changed ) ) return $changed;
            IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, 'linked_by_match', $changed, 0, 'system' );
            return 'matched';
        }

        $contact_id = $this->insert_record( $record );
        if ( is_wp_error( $contact_id ) ) return $contact_id;
        if ( ! $this->insert_link( $contact_id, $record, $item ) ) return IARF_Group_Contacts_Store::storage_error();
        $this->created[ $contact_id ] = true;
        IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, 'create', $this->owned( $record ), 0, 'system' );
        if ( $matches ) {
            IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, 'match_ambiguous', [], 0, 'system' );
        }
        return 'added';
    }

    /** Whether a live record of the group has this name, ignoring case and the spacing between words. */
    private function same_name( int $contact_id, string $name ): bool {
        $contact = $this->contact_row( $contact_id, false );
        return null !== $contact && self::name_key( (string) $contact['display_name'] ) === self::name_key( $name );
    }

    private static function name_key( string $name ): string {
        $key = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $key ) : strtolower( $key );
    }

    /**
     * The provider's fields joined with the details the group's own record
     * held before it was linked: addresses, phones, web profiles and
     * languages the provider never gave stay beside the provider's, and a
     * website, country or checked month of the group's own stays while the
     * provider leaves it empty. What the provider gave before and gives no
     * longer goes.
     *
     * @param array<string,mixed>         $contact The record's row.
     * @param array<string,mixed>         $fields  The provider's fields.
     * @param array<string,string[]>|null $given   Fingerprints of what the provider gave at the last fetch; null when
     *                                             that is not known, and the provider's fields then stand alone.
     * @return array<string,mixed>
     */
    private function with_own_details( array $contact, array $fields, ?array $given ): array {
        if ( null === $given ) return $fields;
        $held = [
            'emails'       => $this->emails_of( (int) $contact['id'] ),
            'phones'       => self::phones( IARF_Group_Contacts_Store::decode_list( $contact['phones'] ) ),
            'web_profiles' => self::profiles( IARF_Group_Contacts_Store::decode_list( $contact['web_profiles'] ) ),
            'languages'    => self::languages( IARF_Group_Contacts_Store::decode_list( $contact['languages'] ) ),
        ];
        foreach ( $held as $field => $items ) {
            if ( null === $fields[ $field ] ) continue;
            $source = self::source_values( $field, $fields[ $field ] );
            $own = [];
            foreach ( self::source_values( $field, $items ) as $position => $value ) {
                if ( in_array( $value, $source, true ) || in_array( self::fingerprint( $field, $value ), $given[ $field ] ?? [], true ) ) continue;
                $own[ $position ] = $items[ $position ];
            }
            if ( ! $own ) continue;
            // The group's own first item stays first: for addresses it is the primary one.
            $fields[ $field ] = 0 === array_key_first( $own )
                ? array_merge( array_values( $own ), $fields[ $field ] )
                : array_merge( $fields[ $field ], array_values( $own ) );
        }
        foreach ( self::SINGLE_DETAILS as $column ) {
            $value = (string) $contact[ $column ];
            if ( '' !== (string) $fields[ $column ] || '' === $value ) continue;
            if ( ! in_array( self::fingerprint( $column, $value ), $given[ $column ] ?? [], true ) ) $fields[ $column ] = $value;
        }
        return $fields;
    }

    /**
     * What identifies each item of a list field, in the field's order.
     *
     * @param array<int,mixed> $items
     * @return array<int,string>
     */
    private static function source_values( string $field, array $items ): array {
        $key = [ 'phones' => 'number', 'web_profiles' => 'url' ][ $field ] ?? '';
        return array_map(
            static fn( $item ) => '' === $key ? strtolower( (string) $item ) : (string) ( $item[ $key ] ?? '' ),
            array_values( $items )
        );
    }

    /**
     * What the provider gives now, as fingerprints: enough to know these
     * details again, without a second copy of anyone's address or number.
     *
     * @param array<string,mixed> $fields
     * @return array<string,string[]>
     */
    private static function given_by_source( array $fields ): array {
        $lists = [
            'emails'       => $fields['emails'],
            'phones'       => self::phones( $fields['phones'] ),
            'web_profiles' => self::profiles( $fields['web_profiles'] ),
            'languages'    => self::languages( $fields['languages'] ?? [] ),
        ];
        $given = [];
        foreach ( $lists as $field => $items ) {
            $given[ $field ] = array_map( static fn( $value ) => self::fingerprint( $field, $value ), self::source_values( $field, $items ) );
        }
        foreach ( self::SINGLE_DETAILS as $column ) {
            $given[ $column ] = '' === (string) $fields[ $column ] ? [] : [ self::fingerprint( $column, (string) $fields[ $column ] ) ];
        }
        return $given;
    }

    private static function fingerprint( string $field, string $value ): string {
        return substr( hash( 'sha256', $field . '|' . $value ), 0, 16 );
    }

    /**
     * The addresses a record holds, primary first, in the order the record keeps them.
     *
     * @return string[]
     */
    private function emails_of( int $contact_id ): array {
        global $wpdb;
        $rows = $wpdb->get_col( $wpdb->prepare( 'SELECT email FROM %i WHERE contact_id = %d ORDER BY is_primary DESC, id ASC', IARF_Group_Contacts_Schema::table( 'emails' ), $contact_id ) );
        return array_map( 'strval', (array) $rows );
    }

    /**
     * Live records of the group, of this kind, with one of these addresses
     * and no link to this provider.
     *
     * @param string[] $emails Lower-cased.
     * @return int[]
     */
    private function matches( string $kind, array $emails ): array {
        global $wpdb;
        if ( ! $emails ) return [];
        $placeholders = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
        $sql = "SELECT DISTINCT c.id FROM %i c INNER JOIN %i e ON e.contact_id = c.id WHERE c.group_id = %d AND c.deleted_at IS NULL AND c.kind = %s AND LOWER(e.email) IN ( {$placeholders} ) AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.contact_id = c.id AND l.provider = %s ) ORDER BY c.id ASC";
        $args = array_merge(
            [ IARF_Group_Contacts_Schema::table( 'contacts' ), IARF_Group_Contacts_Schema::table( 'emails' ), $this->group_id, $kind ],
            array_values( $emails ),
            [ IARF_Group_Contacts_Schema::table( 'external_links' ), $this->provider ]
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixed SQL with bound table names and one %s placeholder per address.
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) );
    }

    /**
     * A new mirror: the provider's fields, the group's default labels for its
     * kind (one level at most), no restriction, no author.
     *
     * @param array<string,mixed> $record
     */
    private function insert_record( array $record ): int|WP_Error {
        global $wpdb;
        $fields = $record['fields'];
        $kind = (string) $record['kind'];
        $now = IARF_Group_Contacts_Store::now();
        $languages = null === $fields['languages'] ? [] : self::languages( $fields['languages'] );
        $inserted = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'contacts' ), [
            'group_id'         => $this->group_id,
            'kind'             => $kind,
            'display_name'     => (string) $fields['display_name'],
            'sort_name'        => IARF_Group_Contacts_Records_Service::sort_name_for( (string) $fields['display_name'] ),
            'stage'            => 'identified',
            'notes'            => '',
            'location'         => '',
            'country'          => (string) $fields['country'],
            'website'          => (string) $fields['website'],
            'phones'           => (string) wp_json_encode( self::phones( $fields['phones'] ) ),
            'web_profiles'     => (string) wp_json_encode( self::profiles( $fields['web_profiles'] ) ),
            'languages'        => (string) wp_json_encode( $languages ),
            'contact_guidance' => '',
            'known_by'         => '[]',
            'next_step'        => '',
            'verified_month'   => (string) $fields['verified_month'],
            'sources'          => '',
            'view_restricted'  => 0,
            'edit_restricted'  => 0,
            'revision'         => 1,
            'created_by'       => 0,
            'created_at'       => $now,
            'updated_by'       => 0,
            'updated_at'       => $now,
        ] );
        $contact_id = (int) $wpdb->insert_id;
        if ( false === $inserted || $contact_id <= 0 ) return IARF_Group_Contacts_Store::storage_error();

        $labels = $this->labels();
        $label_ids = IARF_Group_Contacts_Policy::one_level_of( $labels, IARF_Group_Contacts_Policy::default_labels_of( $labels, $kind ) );
        foreach ( $label_ids as $label_id ) {
            $written = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i ( contact_id, label_id ) VALUES ( %d, %d )', IARF_Group_Contacts_Schema::table( 'label_map' ), $contact_id, $label_id ) );
            if ( false === $written ) return IARF_Group_Contacts_Store::storage_error();
        }
        $emails = $this->replace_emails( $contact_id, $fields['emails'] );
        if ( is_wp_error( $emails ) ) return $emails;
        return $contact_id;
    }

    // --- Updating --------------------------------------------------------

    /**
     * A record already linked, departed or remembered: the provider's fields
     * again; a departed one comes back from the trash, a remembered one is
     * linked again.
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $item
     * @param array<string,mixed> $link
     * @param array<string,mixed> $contact
     * @return string|WP_Error refreshed, returned or relinked
     */
    private function update_mirror( array $record, array $item, array $link, array $contact ): string|WP_Error {
        $status = (string) $link['status'];
        $extra = [];
        // A copy the group trashed comes out of the trash with its link, whether the link departed or was remembered.
        if ( in_array( $status, [ IARF_Group_Contacts_Official_Store::DEPARTED, IARF_Group_Contacts_Official_Store::REMEMBERED ], true ) && null !== $contact['deleted_at'] ) {
            $extra = [ 'deleted_at = NULL', 'deleted_by = NULL' ];
        }
        $changed = $this->write_fields( $contact, $this->with_own_details( $contact, $record['fields'], $link['source_items'] ?? null ), $extra );
        if ( is_wp_error( $changed ) ) return $changed;
        if ( ! $this->update_link( (int) $link['id'], $record, $item, IARF_Group_Contacts_Official_Store::LINKED !== $status ) ) {
            return IARF_Group_Contacts_Store::storage_error();
        }
        $contact_id = (int) $contact['id'];
        if ( IARF_Group_Contacts_Official_Store::DEPARTED === $status ) {
            IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, 'restore', $changed, 0, 'system' );
            return 'returned';
        }
        if ( IARF_Group_Contacts_Official_Store::REMEMBERED === $status ) {
            IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, 'relink', $changed, 0, 'system' );
            return 'relinked';
        }
        if ( $changed ) IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, 'update', $changed, 0, 'system' );
        return 'refreshed';
    }

    /**
     * Write the provider's fields to a record, and only those that differ.
     * The revision moves by one when anything on the record changed.
     *
     * @param array<string,mixed> $contact The record's row.
     * @param array<string,mixed> $fields  The provider's fields.
     * @param string[]            $extra   Fixed assignments that change the record too (leaving the trash).
     * @param int                 $user_id Who made the change: 0 for the reconcile.
     * @return string[]|WP_Error The names of the fields that changed.
     */
    private function write_fields( array $contact, array $fields, array $extra, int $user_id = 0 ): array|WP_Error {
        global $wpdb;
        $contact_id = (int) $contact['id'];
        $set = [];
        $changed = [];

        $name = (string) $fields['display_name'];
        if ( $name !== (string) $contact['display_name'] ) {
            $set['display_name'] = $name;
            $changed[] = 'display_name';
            // The sort name follows the name unless someone gave it one of its own.
            $sort = (string) $contact['sort_name'];
            if ( '' === $sort || IARF_Group_Contacts_Records_Service::sort_name_for( (string) $contact['display_name'] ) === $sort ) {
                $new_sort = IARF_Group_Contacts_Records_Service::sort_name_for( $name );
                if ( $new_sort !== $sort ) {
                    $set['sort_name'] = $new_sort;
                    $changed[] = 'sort_name';
                }
            }
        }

        $lists = [
            'phones'       => [ self::phones( $fields['phones'] ), self::phones( IARF_Group_Contacts_Store::decode_list( $contact['phones'] ) ) ],
            'web_profiles' => [ self::profiles( $fields['web_profiles'] ), self::profiles( IARF_Group_Contacts_Store::decode_list( $contact['web_profiles'] ) ) ],
        ];
        if ( null !== $fields['languages'] ) {
            $lists['languages'] = [ self::languages( $fields['languages'] ), self::languages( IARF_Group_Contacts_Store::decode_list( $contact['languages'] ) ) ];
        }
        foreach ( $lists as $column => [ $wanted, $held ] ) {
            if ( $wanted === $held ) continue;
            $set[ $column ] = (string) wp_json_encode( $wanted );
            $changed[] = $column;
        }
        foreach ( [ 'website', 'country', 'verified_month' ] as $column ) {
            if ( (string) $fields[ $column ] === (string) $contact[ $column ] ) continue;
            $set[ $column ] = (string) $fields[ $column ];
            $changed[] = $column;
        }

        $emails = $this->replace_emails( $contact_id, $fields['emails'] );
        if ( is_wp_error( $emails ) ) return $emails;
        if ( $emails ) $changed[] = 'emails';

        if ( ! $changed && ! $extra ) return [];
        $assignments = array_merge( $extra, [ 'revision = revision + 1', 'updated_by = %d', 'updated_at = %s' ] );
        $args = [ IARF_Group_Contacts_Schema::table( 'contacts' ), max( 0, $user_id ), IARF_Group_Contacts_Store::now() ];
        foreach ( $set as $column => $value ) {
            $assignments[] = $column . ' = %s';
            $args[] = $value;
        }
        $args[] = $contact_id;
        $args[] = $this->group_id;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed column names from this method with their placeholders, and fixed NULL assignments; the values are passed as one array.
        $updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $assignments ) . ' WHERE id = %d AND group_id = %d', $args ) );
        if ( 1 !== $updated ) return IARF_Group_Contacts_Store::storage_error();
        return $changed;
    }

    /**
     * Make the record's addresses the provider's, in its order, the first
     * primary, keeping the label of an address the record already had.
     *
     * @param string[] $emails Lower-cased, primary first.
     * @return bool|WP_Error Whether anything changed.
     */
    private function replace_emails( int $contact_id, array $emails ): bool|WP_Error {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'emails' );
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT email, label, is_primary FROM %i WHERE contact_id = %d ORDER BY is_primary DESC, id ASC', $table, $contact_id ), ARRAY_A );
        $held = [];
        $labels = [];
        foreach ( (array) $rows as $row ) {
            $email = strtolower( (string) $row['email'] );
            $held[] = [ $email, empty( $row['is_primary'] ) ? 0 : 1 ];
            if ( ! isset( $labels[ $email ] ) ) $labels[ $email ] = (string) $row['label'];
        }
        $wanted = [];
        foreach ( array_values( $emails ) as $position => $email ) $wanted[] = [ $email, 0 === $position ? 1 : 0 ];
        if ( $wanted === $held ) return false;

        if ( false === $wpdb->delete( $table, [ 'contact_id' => $contact_id ] ) ) return IARF_Group_Contacts_Store::storage_error();
        foreach ( $wanted as [ $email, $primary ] ) {
            $inserted = $wpdb->insert( $table, [
                'contact_id' => $contact_id,
                'group_id'   => $this->group_id,
                'email'      => $email,
                'label'      => $labels[ $email ] ?? '',
                'is_primary' => $primary,
            ] );
            if ( false === $inserted ) return IARF_Group_Contacts_Store::storage_error();
        }
        return true;
    }

    // --- Leaving ---------------------------------------------------------

    /**
     * @param array<string,mixed> $link
     * @param string[]            $fields Field names for the log.
     * @return true|WP_Error
     */
    private function depart_now( array $link, string $action, array $fields = [] ): bool|WP_Error {
        global $wpdb;
        $contact_id = (int) $link['contact_id'];
        $now = IARF_Group_Contacts_Store::now();
        $trashed = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET deleted_at = %s, deleted_by = NULL, revision = revision + 1, updated_by = 0, updated_at = %s WHERE id = %d AND group_id = %d AND deleted_at IS NULL',
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            $now,
            $now,
            $contact_id,
            $this->group_id
        ) );
        if ( false === $trashed ) return IARF_Group_Contacts_Store::storage_error();
        $moved = $wpdb->update(
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            [ 'status' => IARF_Group_Contacts_Official_Store::DEPARTED, 'checked_at' => $now ],
            [ 'id' => (int) $link['id'] ]
        );
        if ( false === $moved ) return IARF_Group_Contacts_Store::storage_error();
        if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'person_id' => $contact_id, 'source' => 'provider' ] ) ) {
            return IARF_Group_Contacts_Store::storage_error();
        }
        IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $contact_id, $action, $fields, 0, 'system' );
        return true;
    }

    // --- Relationships ---------------------------------------------------

    /** @return bool|WP_Error Whether the record changed. */
    private function set_affiliation( int $person_id, ?int $organisation_id, string $role, bool $quiet ): bool|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $person_id, $organisation_id, $role, $quiet ) {
            global $wpdb;
            $table = IARF_Group_Contacts_Schema::table( 'affiliations' );
            $rows = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT id, organisation_id, role_title, is_current FROM %i WHERE person_id = %d AND source = 'provider' ORDER BY id ASC",
                $table,
                $person_id
            ), ARRAY_A );
            $first = $rows[0] ?? null;
            if ( self::affiliation_holds( $rows, $organisation_id, $role ) ) return false;

            $now = IARF_Group_Contacts_Store::now();
            $keep = 0;
            if ( null !== $organisation_id && is_array( $first ) ) {
                $keep = (int) $first['id'];
                $updated = $wpdb->update( $table, [ 'organisation_id' => $organisation_id, 'role_title' => $role, 'is_current' => 1, 'updated_by' => 0, 'updated_at' => $now ], [ 'id' => $keep ] );
                if ( false === $updated ) return IARF_Group_Contacts_Store::storage_error();
            } elseif ( null !== $organisation_id ) {
                $inserted = $wpdb->insert( $table, [
                    'group_id'        => $this->group_id,
                    'person_id'       => $person_id,
                    'organisation_id' => $organisation_id,
                    'role_title'      => $role,
                    'is_current'      => 1,
                    'source'          => 'provider',
                    'note'            => '',
                    'created_by'      => 0,
                    'created_at'      => $now,
                    'updated_by'      => 0,
                    'updated_at'      => $now,
                ] );
                if ( false === $inserted ) return IARF_Group_Contacts_Store::storage_error();
            }
            foreach ( $rows as $row ) {
                if ( (int) $row['id'] === $keep ) continue;
                if ( false === $wpdb->delete( $table, [ 'id' => (int) $row['id'] ] ) ) return IARF_Group_Contacts_Store::storage_error();
            }
            if ( $quiet ) return true;
            if ( ! $this->touch( $person_id ) ) return IARF_Group_Contacts_Store::storage_error();
            IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $person_id, 'update', [ 'affiliations' ], 0, 'system' );
            return true;
        } );
    }

    /**
     * Whether a person's provider-owned affiliations already are what a relationship asks: none when it names no
     * organisation, otherwise exactly one, current, for that organisation and role.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    private static function affiliation_holds( array $rows, ?int $organisation_id, string $role ): bool {
        if ( null === $organisation_id ) return [] === $rows;
        $first = $rows[0] ?? null;
        return 1 === count( $rows ) && (int) $first['organisation_id'] === $organisation_id && (string) $first['role_title'] === $role && ! empty( $first['is_current'] );
    }

    /**
     * The provider-owned affiliations of these people, in the order set_affiliation() reads them, grouped by person.
     *
     * @param int[] $person_ids
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function provider_affiliations( array $person_ids ): array {
        global $wpdb;
        if ( ! $person_ids ) return [];
        $in = implode( ',', array_map( 'intval', $person_ids ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() contact ids.
            "SELECT id, person_id, organisation_id, role_title, is_current FROM %i WHERE person_id IN ( {$in} ) AND source = 'provider' ORDER BY id ASC",
            IARF_Group_Contacts_Schema::table( 'affiliations' )
        ), ARRAY_A );
        $grouped = [];
        foreach ( (array) $rows as $row ) $grouped[ (int) $row['person_id'] ][] = $row;
        return $grouped;
    }

    /** @return bool|WP_Error Whether the record changed. */
    private function set_parent( int $organisation_id, ?int $parent_id, bool $quiet ): bool|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $organisation_id, $parent_id, $quiet ) {
            global $wpdb;
            $row = $this->contact_row( $organisation_id, true );
            if ( null === $row ) return false;
            $current = empty( $row['parent_id'] ) ? null : (int) $row['parent_id'];
            if ( $current === $parent_id ) return false;
            if ( null !== $parent_id && $this->would_cycle( $organisation_id, $parent_id ) ) {
                IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $organisation_id, 'parent_cycle', [ 'parent_id' ], 0, 'system' );
                return false;
            }
            $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
            $updated = null === $parent_id
                ? $wpdb->query( $wpdb->prepare( 'UPDATE %i SET parent_id = NULL WHERE id = %d', $contacts, $organisation_id ) )
                : $wpdb->query( $wpdb->prepare( 'UPDATE %i SET parent_id = %d WHERE id = %d', $contacts, $parent_id, $organisation_id ) );
            if ( 1 !== $updated ) return IARF_Group_Contacts_Store::storage_error();
            if ( $quiet ) return true;
            if ( ! $this->touch( $organisation_id ) ) return IARF_Group_Contacts_Store::storage_error();
            IARF_Group_Contacts_Store::log_change( $this->group_id, 'contact', $organisation_id, 'update', [ 'parent_id' ], 0, 'system' );
            return true;
        } );
    }

    /**
     * Whether putting the organisation under this parent would make a loop,
     * as the records service judges it: a walk up from the parent that meets
     * the organisation, or that is too deep to say.
     */
    private function would_cycle( int $organisation_id, int $parent_id ): bool {
        $walk = $parent_id;
        for ( $step = 0; $step < self::MAX_PARENT_DEPTH && null !== $walk; $step++ ) {
            if ( $walk === $organisation_id ) return true;
            $row = $this->contact_row( $walk, false );
            $walk = null === $row || empty( $row['parent_id'] ) ? null : (int) $row['parent_id'];
        }
        return null !== $walk;
    }

    /** One revision more for a record changed by its relationships, or linked by a person. */
    private function touch( int $contact_id, int $user_id = 0 ): bool {
        global $wpdb;
        return 1 === $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET revision = revision + 1, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d',
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            max( 0, $user_id ),
            IARF_Group_Contacts_Store::now(),
            $contact_id,
            $this->group_id
        ) );
    }

    // --- Links -----------------------------------------------------------

    /**
     * @param array<string,mixed> $record
     * @param array<string,mixed> $item
     */
    private function insert_link( int $contact_id, array $record, array $item, int $user_id = 0 ): bool {
        global $wpdb;
        if ( $this->linked_elsewhere( $record, 0 ) ) return false;
        $now = IARF_Group_Contacts_Store::now();
        return false !== $wpdb->insert( IARF_Group_Contacts_Schema::table( 'external_links' ), [
            'contact_id'    => $contact_id,
            'group_id'      => $this->group_id,
            'provider'      => $this->provider,
            'external_type' => (string) $record['type'],
            'external_id'   => (string) $record['id'],
            'status'        => IARF_Group_Contacts_Official_Store::LINKED,
            'linked_by'     => max( 0, $user_id ),
            'linked_at'     => $now,
        ] + $this->link_values( $record, $item, $now ) );
    }

    /**
     * @param array<string,mixed> $record
     * @param array<string,mixed> $item
     */
    private function update_link( int $link_id, array $record, array $item, bool $linked_again, ?int $user_id = null ): bool {
        global $wpdb;
        if ( $linked_again && $this->linked_elsewhere( $record, $link_id ) ) return false;
        $now = IARF_Group_Contacts_Store::now();
        $values = [ 'status' => IARF_Group_Contacts_Official_Store::LINKED ] + $this->link_values( $record, $item, $now );
        if ( $linked_again ) $values['linked_at'] = $now;
        if ( null !== $user_id ) $values['linked_by'] = max( 0, $user_id );
        return false !== $wpdb->update( IARF_Group_Contacts_Schema::table( 'external_links' ), $values, [ 'id' => $link_id ] );
    }

    /**
     * What a link learns from each fetch: the provider revision, the scopes
     * and organisation that hold the record, the provider's relationship,
     * which fields the provider owns and whether only a site administrator
     * may share the record.
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $item
     * @return array<string,int|string|null>
     */
    private function link_values( array $record, array $item, string $now ): array {
        $rel = 'person' === $record['kind'] ? $record['fields']['organisation'] : $record['fields']['parent'];
        $via = $item['via'] ?? null;
        return [
            'external_revision' => (int) $record['revision'],
            'scopes'            => (string) wp_json_encode( array_values( $item['scopes'] ?? [] ) ),
            'via_type'          => is_array( $via ) ? (string) $via['type'] : '',
            'via_id'            => is_array( $via ) ? (string) $via['id'] : '',
            'rel_type'          => is_array( $rel ) ? (string) $rel['type'] : '',
            'rel_id'            => is_array( $rel ) ? (string) $rel['id'] : '',
            'rel_role'          => is_array( $rel ) ? (string) ( $rel['role_title'] ?? '' ) : '',
            'owned'             => (string) wp_json_encode( $this->owned( $record ) ),
            'admin_only'        => IARF_Group_Contacts_Official_Store::flag( (bool) $record['admin_only'] ),
            'source_items'      => (string) wp_json_encode( self::given_by_source( $record['fields'] ) ),
            'checked_at'        => $now,
        ];
    }

    /**
     * The record's fields the provider owns while linked.
     *
     * @param array<string,mixed> $record
     * @return string[]
     */
    private function owned( array $record ): array {
        $owned = self::OWNED;
        if ( null !== $record['fields']['languages'] ) $owned[] = 'languages';
        $owned[] = 'organisation' === $record['kind'] ? 'parent_id' : 'affiliations';
        return $owned;
    }

    /**
     * Whether the group has a linked row for this provider record other than
     * $except_id: a record is linked to one mirror per group at most.
     *
     * @param array<string,mixed> $record
     */
    private function linked_elsewhere( array $record, int $except_id ): bool {
        global $wpdb;
        return null !== $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM %i WHERE group_id = %d AND provider = %s AND external_type = %s AND external_id = %s AND status = %s AND id <> %d LIMIT 1',
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            $this->group_id,
            $this->provider,
            (string) $record['type'],
            (string) $record['id'],
            IARF_Group_Contacts_Official_Store::LINKED,
            $except_id
        ) );
    }

    private function delete_link( int $link_id ): bool {
        global $wpdb;
        return false !== $wpdb->delete( IARF_Group_Contacts_Schema::table( 'external_links' ), [ 'id' => $link_id ] );
    }

    /**
     * A group's row for this record (include, exclude or request) shows the
     * record's name and whether only a site administrator may share it.
     *
     * @param array<string,mixed> $record
     */
    private function refresh_sharing_name( array $record ): bool {
        return IARF_Group_Contacts_Official_Store::refresh_sharing( $this->group_id, $this->provider, (string) $record['type'], (string) $record['id'], (string) $record['fields']['display_name'], (bool) $record['admin_only'] );
    }

    // --- Reading ---------------------------------------------------------

    /** @return array<string,mixed>|null */
    private function contact_row( int $contact_id, bool $lock ): ?array {
        global $wpdb;
        $sql = $lock ? 'SELECT * FROM %i WHERE id = %d AND group_id = %d FOR UPDATE' : 'SELECT * FROM %i WHERE id = %d AND group_id = %d';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- One of two fixed statements.
        $row = $wpdb->get_row( $wpdb->prepare( $sql, IARF_Group_Contacts_Schema::table( 'contacts' ), $contact_id, $this->group_id ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /** @return array<int,array<string,mixed>> */
    private function labels(): array {
        if ( null === $this->labels ) $this->labels = IARF_Group_Contacts_Store::labels( $this->group_id );
        return $this->labels;
    }

    // --- Values as the records service stores them -------------------------

    /** @return list<array{number:string,label:string}> */
    public static function phones( array $phones ): array {
        $list = [];
        foreach ( $phones as $phone ) {
            if ( ! is_array( $phone ) ) continue;
            $list[] = [ 'number' => (string) ( $phone['number'] ?? '' ), 'label' => (string) ( $phone['label'] ?? '' ) ];
        }
        return $list;
    }

    /**
     * Web profiles the group can show as links: http and https addresses
     * only, labels cut to what the records service allows.
     *
     * @return list<array{url:string,label:string}>
     */
    public static function profiles( array $profiles ): array {
        $list = [];
        foreach ( $profiles as $profile ) {
            if ( ! is_array( $profile ) ) continue;
            $url = trim( (string) ( $profile['url'] ?? '' ) );
            if ( strlen( $url ) > 500 || '' === esc_url_raw( $url, [ 'http', 'https' ] ) || ! preg_match( '~^https?://~i', $url ) ) continue;
            $label = sanitize_text_field( (string) ( $profile['label'] ?? '' ) );
            $label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::MAX_PROFILE_LABEL ) : substr( $label, 0, self::MAX_PROFILE_LABEL );
            $list[] = [ 'url' => $url, 'label' => $label ];
        }
        return $list;
    }

    /**
     * Language codes the records service accepts, each once, at most ten.
     *
     * @return list<string>
     */
    public static function languages( array $languages ): array {
        $list = [];
        foreach ( $languages as $code ) {
            $code = is_string( $code ) ? trim( $code ) : '';
            if ( ! preg_match( '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $code ) || in_array( $code, $list, true ) ) continue;
            $list[] = $code;
            if ( count( $list ) >= self::MAX_LANGUAGES ) break;
        }
        return $list;
    }
}
