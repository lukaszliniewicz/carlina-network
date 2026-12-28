<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WordPress's own "Export Personal Data" and "Erase Personal Data" for the
 * people who appear in a group's contacts directory.
 *
 * Both work by email address and cover every group. The export carries only
 * what is about that person: their own record, its affiliations, labels and
 * history, the changes to official records whose values held the address or
 * that were made to the official record their own record mirrors, and, when
 * the address belongs to a site account, the statements that account
 * accepted. A lead, a "known by" person, a participant and an author are
 * other people, so none of them travels; of a change to someone else's
 * record only when it was made, which fields it changed and whether the
 * address was there. Erasure deletes the person's records, those changes and
 * the account's acceptances, and keeps, when suppression is on, a keyed hash
 * so they are not recorded again.
 *
 * These tools work whether or not a group has the directory switched on: the
 * data is still that person's data.
 */
final class IARF_Group_Contacts_Privacy {
    private const PAGE_SIZE = 10;
    private const EXPORT_GROUP = 'network-group-contacts';
    private const HISTORY_GROUP = 'network-group-contact-history';
    private const STATEMENT_GROUP = 'network-group-contact-statements';
    private const OFFICIAL_HISTORY_GROUP = 'iarf-group-contacts-official-history';
    private const SHARING_GROUP = 'iarf-group-contacts-sharing';
    /** The fields of an official record that a change to it can name, in the order the export lists them. */
    private const OFFICIAL_FIELD_KEYS = [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'languages', 'verified_month' ];

    /** How the export names one field of a change to an official record, in the reader's language. */
    private static function official_field_label( string $key ): string {
        return match ( $key ) {
            'display_name' => __( 'Name', 'iarf-network' ),
            'emails' => __( 'Email addresses', 'iarf-network' ),
            'phones' => __( 'Phone numbers', 'iarf-network' ),
            'website' => __( 'Website', 'iarf-network' ),
            'web_profiles' => __( 'Web profiles', 'iarf-network' ),
            'country' => __( 'Country', 'iarf-network' ),
            'languages' => __( 'Languages', 'iarf-network' ),
            'verified_month' => __( 'Last verified', 'iarf-network' ),
            default => $key,
        };
    }

    /** The name of a group contact's entry kind in the export, in the reader's language. */
    private static function entry_kind_label( string $kind ): string {
        return match ( $kind ) {
            'meeting' => __( 'Meeting', 'iarf-network' ),
            'call' => __( 'Call', 'iarf-network' ),
            'email' => __( 'Email', 'iarf-network' ),
            'message' => __( 'Message', 'iarf-network' ),
            'event' => __( 'Event', 'iarf-network' ),
            'note' => __( 'Note', 'iarf-network' ),
            default => $kind,
        };
    }

    public static function register_hooks(): void {
        add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ] );
        add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ] );
    }

    public static function register_exporter( $exporters ): array {
        $exporters['network-group-contacts'] = [
            'exporter_friendly_name' => __( 'Group contacts', 'iarf-network' ),
            'callback'               => [ __CLASS__, 'export' ],
        ];
        return $exporters;
    }

    public static function register_eraser( $erasers ): array {
        $erasers['network-group-contacts'] = [
            'eraser_friendly_name' => __( 'Group contacts', 'iarf-network' ),
            'callback'             => [ __CLASS__, 'erase' ],
        ];
        return $erasers;
    }

    // --- Export ---------------------------------------------------------

    /**
     * While the tables are not at this version an export would leave out
     * levels and acceptances without saying so, so it answers an error
     * instead and WordPress lets the administrator try again.
     *
     * @return array{data:array<int,array<string,mixed>>,done:bool}|WP_Error
     */
    public static function export( $email_address, $page = 1 ): array|WP_Error {
        global $wpdb;
        if ( ! IARF_Group_Contacts_Schema::is_current() ) {
            return new WP_Error( 'contacts_schema_incomplete', __( 'Group contacts are being upgraded, so they cannot be exported yet. Please try again later.', 'iarf-network' ) );
        }
        $email = IARF_Group_Contacts_Suppression::normalise( is_scalar( $email_address ) ? (string) $email_address : '' );
        if ( '' === $email ) return self::export_result( [], true );

        // The account's acceptances and the changes to official records come
        // once, with the first page of records.
        $items = 1 === max( 1, (int) $page ) ? array_merge( self::statement_items( $email ), self::official_history_items( $email ), self::sharing_items( $email ) ) : [];

        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $emails = IARF_Group_Contacts_Schema::table( 'emails' );
        $offset = ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE;
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT c.id FROM %i c INNER JOIN %i e ON e.contact_id = c.id WHERE c.kind = 'person' AND LOWER(e.email) = %s ORDER BY c.id ASC LIMIT %d OFFSET %d",
            $contacts,
            $emails,
            $email,
            self::PAGE_SIZE,
            $offset
        ) ) );
        if ( ! $ids ) return self::export_result( $items, true );

        foreach ( $ids as $id ) {
            $record = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, group_id, display_name, stage, location, country, website, phones, web_profiles, languages, contact_guidance, notes, next_step, next_step_due, verified_month, sources FROM %i WHERE id = %d",
                $contacts,
                $id
            ), ARRAY_A );
            if ( ! is_array( $record ) ) continue;
            $level = self::record_level( (int) $record['id'] );
            $items[] = self::record_item( $record, $level );
            foreach ( self::entry_items( (int) $record['id'], $level ) as $item ) {
                $items[] = $item;
            }
        }
        return self::export_result( $items, count( $ids ) < self::PAGE_SIZE );
    }

    /**
     * @param array<string,mixed> $record
     * @param string              $level  The record's level name, or General.
     */
    private static function record_item( array $record, string $level ): array {
        global $wpdb;
        $contact_id = (int) $record['id'];
        $group_id = (int) $record['group_id'];
        $emails_table = IARF_Group_Contacts_Schema::table( 'emails' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $affiliations = IARF_Group_Contacts_Schema::table( 'affiliations' );
        $labels_table = IARF_Group_Contacts_Schema::table( 'labels' );
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );

        $group = function_exists( 'groups_get_group' ) ? groups_get_group( $group_id ) : null;
        $data = [];
        self::add( $data, __( 'Group', 'iarf-network' ), empty( $group->name ) ? '' : (string) $group->name );
        self::add( $data, __( 'Name', 'iarf-network' ), (string) $record['display_name'] );
        $stages = IARF_Group_Contacts_Settings::stages();
        self::add( $data, __( 'Stage', 'iarf-network' ), $stages[ (string) $record['stage'] ] ?? '' );
        self::add( $data, __( 'Level', 'iarf-network' ), $level );
        self::add( $data, __( 'Location', 'iarf-network' ), (string) $record['location'] );
        self::add( $data, __( 'Country', 'iarf-network' ), (string) $record['country'] );
        self::add( $data, __( 'Website', 'iarf-network' ), (string) $record['website'] );
        $addresses = [];
        $email_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT email, label FROM %i WHERE contact_id = %d ORDER BY id ASC",
            $emails_table,
            $contact_id
        ), ARRAY_A );
        foreach ( (array) $email_rows as $email_row ) {
            $address = trim( (string) $email_row['email'] );
            if ( '' === $address ) continue;
            $label = trim( (string) $email_row['label'] );
            $addresses[] = '' !== $label ? $address . ' (' . $label . ')' : $address;
        }
        self::add( $data, __( 'Email addresses', 'iarf-network' ), implode( ', ', $addresses ) );
        self::add( $data, __( 'Phone numbers', 'iarf-network' ), self::render_list( $record['phones'] ) );
        self::add( $data, __( 'Web profiles', 'iarf-network' ), self::render_list( $record['web_profiles'] ) );
        self::add( $data, __( 'Languages', 'iarf-network' ), self::render_list( $record['languages'] ) );
        self::add( $data, __( 'Contact guidance', 'iarf-network' ), (string) $record['contact_guidance'] );
        self::add( $data, __( 'Notes', 'iarf-network' ), (string) $record['notes'] );
        self::add( $data, __( 'Next step', 'iarf-network' ), (string) $record['next_step'] );
        self::add( $data, __( 'Next step due', 'iarf-network' ), (string) $record['next_step_due'] );
        self::add( $data, __( 'Sources', 'iarf-network' ), (string) $record['sources'] );
        self::add( $data, __( 'Last verified', 'iarf-network' ), (string) $record['verified_month'] );
        self::add( $data, __( 'Labels', 'iarf-network' ), implode( ', ', array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT l.label FROM %i lm INNER JOIN %i l ON l.id = lm.label_id WHERE lm.contact_id = %d ORDER BY l.label ASC",
            $map,
            $labels_table,
            $contact_id
        ) ) ) ) );

        $roles = $wpdb->get_results( $wpdb->prepare(
            "SELECT role_title, organisation_id, note FROM %i WHERE person_id = %d ORDER BY id ASC",
            $affiliations,
            $contact_id
        ), ARRAY_A );
        foreach ( (array) $roles as $role ) {
            $organisation_id = (int) $role['organisation_id'];
            $organisation = $organisation_id > 0 ? (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT display_name FROM %i WHERE id = %d",
                $contacts,
                $organisation_id
            ) ) : '';
            $title = trim( (string) $role['role_title'] );
            if ( '' !== $title && '' !== $organisation ) {
                /* translators: 1: role, 2: organisation name. */
                $value = sprintf( __( '%1$s at %2$s', 'iarf-network' ), $title, $organisation );
            } else {
                $value = '' !== $title ? $title : $organisation;
            }
            self::add( $data, __( 'Role at organisation', 'iarf-network' ), $value );
            self::add( $data, __( 'Affiliation note', 'iarf-network' ), (string) $role['note'] );
        }
        foreach ( self::link_rows( 'contact', [ $contact_id ] )[ $contact_id ] ?? [] as $link ) {
            self::add( $data, __( 'Link label', 'iarf-network' ), $link['label'] );
            self::add( $data, __( 'Link target', 'iarf-network' ), $link['target'] );
        }

        return self::item( self::EXPORT_GROUP, __( 'Group contacts', 'iarf-network' ), 'group-contact-' . $contact_id, $data );
    }

    /**
     * The links kept on records or on history entries: each owner's label and
     * target, in the order they were added.
     *
     * @param int[] $owner_ids
     * @return array<int,array<int,array{label:string,target:string}>> By owner id.
     */
    private static function link_rows( string $owner_type, array $owner_ids ): array {
        global $wpdb;
        $owner_ids = array_values( array_unique( array_filter( array_map( 'intval', $owner_ids ) ) ) );
        if ( ! $owner_ids || ! IARF_Group_Contacts_Store::table_ready( 'links' ) ) return [];
        $placeholders = implode( ',', array_fill( 0, count( $owner_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %d for each id in the list.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT owner_id, label, target_ref FROM %i WHERE owner_type = %s AND owner_id IN ( {$placeholders} ) ORDER BY id ASC",
            ...array_merge( [ IARF_Group_Contacts_Schema::table( 'links' ), $owner_type ], $owner_ids )
        ), ARRAY_A );
        // phpcs:enable
        $links = [];
        foreach ( (array) $rows as $row ) {
            $links[ (int) $row['owner_id'] ][] = [ 'label' => (string) $row['label'], 'target' => (string) $row['target_ref'] ];
        }
        return $links;
    }

    /**
     * One item per history entry, restrictions included, and deleted entries
     * too: they are held until the daily job purges them. An entry without a
     * level of its own states its record's.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function entry_items( int $contact_id, string $record_level ): array {
        global $wpdb;
        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $labels = IARF_Group_Contacts_Schema::table( 'labels' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT e.id, e.occurred_on, e.kind, e.summary, e.deleted_at, l.label AS level FROM %i e LEFT JOIN %i l ON l.id = e.label_id AND l.`rank` > 0 WHERE e.contact_id = %d ORDER BY e.occurred_on ASC, e.id ASC",
            $entries,
            $labels,
            $contact_id
        ), ARRAY_A );
        $links = self::link_rows( 'entry', array_map( static fn( $row ) => (int) $row['id'], (array) $rows ) );
        $items = [];
        foreach ( (array) $rows as $row ) {
            $data = [];
            self::add( $data, __( 'Date', 'iarf-network' ), (string) $row['occurred_on'] );
            self::add( $data, __( 'Kind', 'iarf-network' ), self::entry_kind_label( (string) $row['kind'] ) );
            self::add( $data, __( 'Level', 'iarf-network' ), null === $row['level'] || '' === (string) $row['level'] ? $record_level : (string) $row['level'] );
            self::add( $data, __( 'Summary', 'iarf-network' ), (string) $row['summary'] );
            self::add( $data, __( 'Deleted', 'iarf-network' ), (string) ( $row['deleted_at'] ?? '' ) );
            foreach ( $links[ (int) $row['id'] ] ?? [] as $link ) {
                self::add( $data, __( 'Link label', 'iarf-network' ), $link['label'] );
                self::add( $data, __( 'Link target', 'iarf-network' ), $link['target'] );
            }
            $items[] = self::item( self::HISTORY_GROUP, __( 'Group contacts history', 'iarf-network' ), 'group-contact-entry-' . (int) $row['id'], $data );
        }
        return $items;
    }

    /**
     * One item per statement the account with this address accepted: the
     * group, the version and when. An address without an account has none.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function statement_items( string $email ): array {
        global $wpdb;
        $user = get_user_by( 'email', $email );
        if ( ! is_object( $user ) || empty( $user->ID ) ) return [];
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT group_id, feature, version, accepted_at FROM %i WHERE user_id = %d ORDER BY group_id ASC, feature ASC",
            IARF_Group_Contacts_Schema::table( 'acknowledgements' ),
            (int) $user->ID
        ), ARRAY_A );
        $items = [];
        foreach ( (array) $rows as $row ) {
            $group_id = (int) $row['group_id'];
            $group = function_exists( 'groups_get_group' ) ? groups_get_group( $group_id ) : null;
            $data = [];
            self::add( $data, __( 'Group', 'iarf-network' ), empty( $group->name ) ? '' : (string) $group->name );
            self::add( $data, __( 'Version', 'iarf-network' ), (string) (int) $row['version'] );
            self::add( $data, __( 'Accepted', 'iarf-network' ), (string) IARF_Group_Contacts_Store::iso( $row['accepted_at'] ) );
            $item_id = 'group-statement-' . $group_id . '-' . sanitize_key( (string) $row['feature'] );
            $items[] = self::item( self::STATEMENT_GROUP, __( 'Contacts statement accepted', 'iarf-network' ), $item_id, $data );
        }
        return $items;
    }

    /**
     * One item per change to an official record whose values before or
     * after held this address, or that was made to an official record the
     * person's own records mirror: when, the record's name and which fields
     * it changed; of the addresses, only whether this one was there before
     * and after. The values of the other fields, before and after, only for
     * a change to the person's own record: any other record is someone
     * else's.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function official_history_items( string $email ): array {
        if ( ! IARF_Group_Contacts_Store::table_ready( 'official_history' ) ) return [];
        $own = [];
        foreach ( self::own_official_records( $email ) as $record ) {
            $own[ $record['provider'] . ':' . $record['type'] . ':' . $record['external_id'] ] = $record;
        }
        $rows = [];
        foreach ( IARF_Group_Contacts_Official_History::rows_with_email( $email ) as $row ) $rows[ $row['id'] ] = $row;
        foreach ( IARF_Group_Contacts_Official_History::rows_for_records( array_values( $own ) ) as $row ) $rows[ $row['id'] ] = $row;
        ksort( $rows );

        $items = [];
        foreach ( $rows as $row ) {
            $mine = isset( $own[ $row['provider'] . ':' . $row['type'] . ':' . $row['external_id'] ] );
            $changed = array_values( array_filter( self::OFFICIAL_FIELD_KEYS, static fn( $key ) => array_key_exists( $key, $row['before'] ) || array_key_exists( $key, $row['after'] ) ) );
            $data = [];
            self::add( $data, __( 'When', 'iarf-network' ), (string) IARF_Group_Contacts_Store::iso( $row['created_at'] ) );
            self::add( $data, __( 'Record', 'iarf-network' ), (string) $row['display_name'] );
            self::add( $data, __( 'Fields changed', 'iarf-network' ), implode( ', ', array_map( static fn( $key ) => self::official_field_label( $key ), $changed ) ) );
            foreach ( $changed as $key ) {
                $label = self::official_field_label( $key );
                if ( 'emails' === $key ) {
                    self::add( $data, __( 'Your email address before', 'iarf-network' ), self::holds( $row['before']['emails'] ?? [], $email ) ? __( 'yes', 'iarf-network' ) : __( 'no', 'iarf-network' ) );
                    self::add( $data, __( 'Your email address after', 'iarf-network' ), self::holds( $row['after']['emails'] ?? [], $email ) ? __( 'yes', 'iarf-network' ) : __( 'no', 'iarf-network' ) );
                } elseif ( $mine ) {
                    self::add( $data, sprintf(
                        /* translators: %s: the name of a field of an official record. */
                        __( '%s before', 'iarf-network' ),
                        $label
                    ), self::official_value( $row['before'][ $key ] ?? null ) );
                    self::add( $data, sprintf(
                        /* translators: %s: the name of a field of an official record. */
                        __( '%s after', 'iarf-network' ),
                        $label
                    ), self::official_value( $row['after'][ $key ] ?? null ) );
                }
            }
            $items[] = self::item( self::OFFICIAL_HISTORY_GROUP, __( 'Changes to official records', 'iarf-network' ), 'group-contact-official-change-' . (int) $row['id'], $data );
        }
        return $items;
    }

    /**
     * The group sharing rows that name one of the person's own records: the
     * decision, the name the provider gave and when it was made.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function sharing_items( string $email ): array {
        global $wpdb;
        if ( ! IARF_Group_Contacts_Store::table_ready( 'sharing' ) ) return [];
        $decisions = [
            IARF_Group_Contacts_Official_Store::INCLUDE => __( 'Shared with the group', 'iarf-network' ),
            IARF_Group_Contacts_Official_Store::EXCLUDE => __( 'Kept out of the group', 'iarf-network' ),
            IARF_Group_Contacts_Official_Store::REQUEST => __( 'Requested by a steward', 'iarf-network' ),
        ];
        $items = [];
        foreach ( self::own_official_records( $email ) as $record ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                'SELECT id, group_id, mode, display_name, created_at FROM %i WHERE provider = %s AND external_type = %s AND external_id = %s ORDER BY id ASC',
                IARF_Group_Contacts_Schema::table( 'sharing' ),
                $record['provider'],
                $record['type'],
                $record['external_id']
            ), ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $group = function_exists( 'groups_get_group' ) ? groups_get_group( (int) $row['group_id'] ) : null;
                $data = [];
                self::add( $data, __( 'Group', 'iarf-network' ), empty( $group->name ) ? '' : (string) $group->name );
                self::add( $data, __( 'Name', 'iarf-network' ), (string) $row['display_name'] );
                self::add( $data, __( 'Decision', 'iarf-network' ), $decisions[ (string) $row['mode'] ] ?? '' );
                self::add( $data, __( 'Decided', 'iarf-network' ), (string) IARF_Group_Contacts_Store::iso( $row['created_at'] ) );
                $items[] = self::item( self::SHARING_GROUP, __( 'Sharing with the group', 'iarf-network' ), 'group-contact-sharing-' . (int) $row['id'], $data );
            }
        }
        return $items;
    }

    /** Whether a list of addresses from a change holds this one. */
    private static function holds( $emails, string $email ): bool {
        return in_array( $email, array_map( static fn( $address ) => IARF_Group_Contacts_Suppression::normalise( (string) $address ), (array) $emails ), true );
    }

    /**
     * The official records the person's own records mirror (a person's
     * record holding the address), in every group.
     *
     * @return list<array{provider:string,type:string,external_id:string}>
     */
    private static function own_official_records( string $email ): array {
        global $wpdb;
        if ( ! IARF_Group_Contacts_Store::table_ready( 'external_links' ) ) return [];
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT l.provider, l.external_type, l.external_id FROM %i l INNER JOIN %i c ON c.id = l.contact_id INNER JOIN %i e ON e.contact_id = c.id WHERE c.kind = 'person' AND LOWER(e.email) = %s",
            IARF_Group_Contacts_Schema::table( 'external_links' ),
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            IARF_Group_Contacts_Schema::table( 'emails' ),
            $email
        ), ARRAY_A );
        return self::official_refs( (array) $rows );
    }

    /**
     * The official records these records mirror.
     *
     * @param int[] $contact_ids
     * @return list<array{provider:string,type:string,external_id:string}>
     */
    private static function mirrored_records( array $contact_ids ): array {
        global $wpdb;
        $contact_ids = array_values( array_filter( array_map( 'intval', $contact_ids ), static fn( $id ) => $id > 0 ) );
        if ( ! $contact_ids || ! IARF_Group_Contacts_Store::table_ready( 'external_links' ) ) return [];
        $table = IARF_Group_Contacts_Schema::table( 'external_links' );
        $in = implode( ',', $contact_ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and a list of intval() ids.
        $rows = $wpdb->get_results( "SELECT DISTINCT provider, external_type, external_id FROM {$table} WHERE contact_id IN ( {$in} )", ARRAY_A );
        return self::official_refs( (array) $rows );
    }

    /**
     * Blank the name a provider gave each sharing row that names one of these
     * records. The rows keep their decision: include, exclude or request.
     *
     * @param list<array{provider:string,type:string,external_id:string}> $refs
     * @return int[]|null The ids of the rows that had a name, or null when the storage refused.
     */
    private static function blank_sharing_names( array $refs ): ?array {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'sharing' );
        $ids = [];
        foreach ( $refs as $ref ) {
            $named = $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM %i WHERE provider = %s AND external_type = %s AND external_id = %s AND display_name <> ''",
                $table,
                $ref['provider'],
                $ref['type'],
                $ref['external_id']
            ) );
            if ( ! is_array( $named ) || '' !== (string) $wpdb->last_error ) return null;
            $blanked = $wpdb->update(
                $table,
                [ 'display_name' => '' ],
                [ 'provider' => $ref['provider'], 'external_type' => $ref['type'], 'external_id' => $ref['external_id'] ]
            );
            if ( false === $blanked ) return null;
            $ids = array_merge( $ids, array_map( 'intval', $named ) );
        }
        return $ids;
    }

    /**
     * @param array<int,array<string,mixed>> $rows provider, external_type and external_id.
     * @return list<array{provider:string,type:string,external_id:string}>
     */
    private static function official_refs( array $rows ): array {
        return array_values( array_map( static fn( $row ) => [
            'provider'    => (string) $row['provider'],
            'type'        => (string) $row['external_type'],
            'external_id' => (string) $row['external_id'],
        ], $rows ) );
    }

    /** A field of a change as one readable line: a list as render_list() renders one. */
    private static function official_value( $value ): string {
        if ( is_array( $value ) ) return self::render_list( (string) wp_json_encode( array_values( $value ) ) );
        return is_scalar( $value ) ? (string) $value : '';
    }

    /** The name of a record's level, or General for a record without one. */
    private static function record_level( int $contact_id ): string {
        global $wpdb;
        $name = $wpdb->get_var( $wpdb->prepare(
            "SELECT l.label FROM %i lm INNER JOIN %i l ON l.id = lm.label_id WHERE lm.contact_id = %d AND l.`rank` > 0 ORDER BY l.`rank` DESC, l.id ASC LIMIT 1",
            IARF_Group_Contacts_Schema::table( 'label_map' ),
            IARF_Group_Contacts_Schema::table( 'labels' ),
            $contact_id
        ) );
        return is_string( $name ) && '' !== $name ? $name : __( 'General', 'iarf-network' );
    }

    // --- Erasure --------------------------------------------------------

    /**
     * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
     */
    public static function erase( $email_address, $page = 1 ): array {
        global $wpdb;
        $email = IARF_Group_Contacts_Suppression::normalise( is_scalar( $email_address ) ? (string) $email_address : '' );
        if ( '' === $email ) return self::erase_result( false, false, [], true );

        // Suppress the address even when no record carries it, so a later
        // attempt to record this person is refused.
        if ( IARF_Group_Contacts_Suppression::available() ) {
            IARF_Group_Contacts_Suppression::suppress( IARF_Group_Contacts_Suppression::SITE_WIDE, $email, IARF_Group_Contacts_Suppression::ERASED );
        }

        // The account with this address leaves every directory, and the
        // statements it accepted go: each acceptance is a removed item. So
        // does each change to an official record whose values held the
        // address.
        $statements_removed = false;
        if ( 1 === max( 1, (int) $page ) ) {
            $user = get_user_by( 'email', $email );
            if ( is_object( $user ) && ! empty( $user->ID ) ) {
                $accepted = IARF_Group_Contacts_Lifecycle::clear_member_references( (int) $user->ID, false );
                if ( false === $accepted ) {
                    return self::erase_result( false, true, [ __( 'Group contacts could not be erased. Please try again.', 'iarf-network' ) ], true );
                }
                $statements_removed = $accepted > 0;
            }
            if ( IARF_Group_Contacts_Store::table_ready( 'official_history' ) ) {
                $changes = array_map( static fn( $row ) => (int) $row['id'], IARF_Group_Contacts_Official_History::rows_with_email( $email ) );
                if ( ! IARF_Group_Contacts_Official_History::delete_ids( $changes ) ) {
                    return self::erase_result( $statements_removed, true, [ __( 'Group contacts could not be erased. Please try again.', 'iarf-network' ) ], true );
                }
                if ( $changes ) $statements_removed = true;
            }
        }

        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $emails = IARF_Group_Contacts_Schema::table( 'emails' );
        // No OFFSET: erased records leave the set, so always take the earliest
        // remaining page. A later page then never skips a record.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT c.id, c.group_id, c.kind FROM %i c INNER JOIN %i e ON e.contact_id = c.id WHERE LOWER(e.email) = %s ORDER BY c.id ASC LIMIT %d",
            $contacts,
            $emails,
            $email,
            self::PAGE_SIZE
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
            return self::erase_result( $statements_removed, true, [ __( 'Group contacts could not be erased. Please try again.', 'iarf-network' ) ], true );
        }
        if ( ! $rows ) return self::erase_result( $statements_removed, false, [], true );

        $history = IARF_Group_Contacts_Store::table_ready( 'official_history' );
        $outcome = IARF_Group_Contacts_Store::transaction( static function () use ( $wpdb, $email, $rows, $history ) {
            $emails_table = IARF_Group_Contacts_Schema::table( 'emails' );
            $entries_table = IARF_Group_Contacts_Schema::table( 'entries' );
            $changes_table = IARF_Group_Contacts_Schema::table( 'changes' );

            $person_rows = $organisation_rows = [];
            foreach ( $rows as $row ) {
                if ( 'organisation' === (string) $row['kind'] ) $organisation_rows[] = $row;
                else $person_rows[] = $row;
            }
            $removed = false;
            $sharing_ids = [];

            if ( $person_rows ) {
                $person_ids = array_map( static function ( $row ) {
                    return (int) $row['id'];
                }, $person_rows );
                $groups = [];
                $erased = [];
                foreach ( $person_rows as $row ) {
                    $groups[ (int) $row['group_id'] ] = true;
                    $addresses = $wpdb->get_col( $wpdb->prepare(
                        "SELECT email FROM %i WHERE contact_id = %d ORDER BY id ASC",
                        $emails_table,
                        (int) $row['id']
                    ) );
                    foreach ( (array) $addresses as $address ) {
                        $erased[ IARF_Group_Contacts_Suppression::normalise( (string) $address ) ] = true;
                        if ( ! IARF_Group_Contacts_Suppression::available() ) continue;
                        IARF_Group_Contacts_Suppression::suppress( IARF_Group_Contacts_Suppression::SITE_WIDE, (string) $address, IARF_Group_Contacts_Suppression::ERASED );
                    }
                }

                $in_contacts = implode( ',', $person_ids );
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and a list of intval() ids.
                $entry_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$entries_table} WHERE contact_id IN ( {$in_contacts} )" ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and lists of intval() ids, assembled here.
                $delete_changes = "DELETE FROM {$changes_table} WHERE ( object_type = 'contact' AND object_id IN ( {$in_contacts} ) )";
                if ( $entry_ids ) {
                    $in_entries = implode( ',', $entry_ids );
                    $delete_changes .= " OR ( object_type = 'entry' AND object_id IN ( {$in_entries} ) )";
                }
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement above is fixed SQL plus intval() id lists.
                if ( false === $wpdb->query( $delete_changes ) ) return IARF_Group_Contacts_Store::storage_error();
                // The sharing rows that name the records these people mirror
                // keep their decision, but not the name the provider gave.
                $mirrors = self::mirrored_records( $person_ids );
                $named = self::blank_sharing_names( $mirrors );
                if ( null === $named ) return IARF_Group_Contacts_Store::storage_error();
                $sharing_ids = $named;
                // Every change made to the official records these records
                // mirror goes too, whatever group or route made it: read
                // before the records and their links are purged. So does
                // every change whose addresses held one of these records'
                // addresses, which the eraser keeps out from now on.
                if ( $history ) {
                    $changes = IARF_Group_Contacts_Official_History::delete_for_records( $mirrors );
                    if ( false === $changes ) return IARF_Group_Contacts_Store::storage_error();
                    $holding = [];
                    foreach ( array_keys( $erased ) as $address ) {
                        foreach ( IARF_Group_Contacts_Official_History::rows_with_email( (string) $address ) as $change ) $holding[] = (int) $change['id'];
                    }
                    if ( ! IARF_Group_Contacts_Official_History::delete_ids( $holding ) ) return IARF_Group_Contacts_Store::storage_error();
                }
                if ( ! IARF_Group_Contacts_Store::purge_contacts( $person_ids ) ) return IARF_Group_Contacts_Store::storage_error();
                foreach ( array_keys( $groups ) as $group_id ) {
                    if ( ! IARF_Group_Contacts_Store::log_change( (int) $group_id, 'contact', null, 'erase', [], 0, 'system' ) ) {
                        return IARF_Group_Contacts_Store::storage_error();
                    }
                }
                $removed = true;
            }

            foreach ( $organisation_rows as $row ) {
                $outcome = self::remove_address( (int) $row['id'], $email );
                if ( false === $outcome ) return IARF_Group_Contacts_Store::storage_error();
                if ( $outcome > 0 ) $removed = true;
            }

            return [ 'removed' => $removed, 'sharing_ids' => $sharing_ids ];
        } );

        if ( is_wp_error( $outcome ) ) {
            return self::erase_result( $statements_removed, true, [ __( 'Group contacts could not be erased. Please try again.', 'iarf-network' ) ], true );
        }
        IARF_Group_Contacts_Official_Notices::clear( $outcome['sharing_ids'] );

        return self::erase_result( $statements_removed || ! empty( $outcome['removed'] ), false, [], count( $rows ) < self::PAGE_SIZE );
    }

    /**
     * Take one address off an organisation record, keeping everything else.
     * When it was the primary address and others remain, the lowest remaining
     * id becomes primary.
     *
     * @return int|false 1 when rows were deleted, 0 when there was nothing to
     *                   delete, false when the storage refused the change.
     */
    private static function remove_address( int $contact_id, string $email ) {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'emails' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, is_primary FROM %i WHERE contact_id = %d AND LOWER(email) = %s ORDER BY id ASC",
            $table,
            $contact_id,
            $email
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) return false;
        if ( ! $rows ) return 0;
        $was_primary = false;
        foreach ( $rows as $row ) {
            if ( ! empty( $row['is_primary'] ) ) $was_primary = true;
        }
        if ( false === $wpdb->query( $wpdb->prepare(
            "DELETE FROM %i WHERE contact_id = %d AND LOWER(email) = %s",
            $table,
            $contact_id,
            $email
        ) ) ) {
            return false;
        }
        if ( $was_primary ) {
            $next = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM %i WHERE contact_id = %d ORDER BY id ASC LIMIT 1",
                $table,
                $contact_id
            ) );
            if ( null !== $next ) {
                if ( false === $wpdb->update( $table, [ 'is_primary' => 1 ], [ 'id' => (int) $next ] ) ) return false;
            }
        }
        return 1;
    }

    // --- Shapes ---------------------------------------------------------

    /** @param array<int,array<string,string>> $data */
    private static function item( string $group_id, string $group_label, string $item_id, array $data ): array {
        return [
            'group_id'    => $group_id,
            'group_label' => $group_label,
            'item_id'     => $item_id,
            'data'        => $data,
        ];
    }

    /**
     * The core export page reads each value as HTML, and the text kept here is plain, so every value is
     * escaped as it is added.
     *
     * @param array<int,array<string,string>> $data
     */
    private static function add( array &$data, string $name, $value ): void {
        $value = is_scalar( $value ) ? trim( (string) $value ) : '';
        if ( '' === $value ) return;
        $data[] = [ 'name' => $name, 'value' => esc_html( $value ) ];
    }

    /** A JSON list column as one readable line; malformed or empty values read as nothing. */
    private static function render_list( $stored ): string {
        $parts = [];
        foreach ( IARF_Group_Contacts_Store::decode_list( $stored ) as $entry ) {
            if ( is_scalar( $entry ) ) {
                $text = trim( (string) $entry );
            } elseif ( is_array( $entry ) ) {
                // Phone numbers and web profiles keep their value and label.
                $value = '';
                foreach ( [ 'number', 'url' ] as $key ) {
                    if ( isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) && '' !== trim( (string) $entry[ $key ] ) ) {
                        $value = trim( (string) $entry[ $key ] );
                        break;
                    }
                }
                $label = isset( $entry['label'] ) && is_scalar( $entry['label'] ) ? trim( (string) $entry['label'] ) : '';
                if ( '' !== $value ) {
                    $text = '' !== $label ? $value . ' (' . $label . ')' : $value;
                } else {
                    $values = [];
                    foreach ( $entry as $item ) {
                        if ( is_scalar( $item ) && '' !== trim( (string) $item ) ) $values[] = trim( (string) $item );
                    }
                    $text = implode( ' ', $values );
                }
            } else {
                $text = '';
            }
            if ( '' !== $text ) $parts[] = $text;
        }
        return implode( ', ', $parts );
    }

    /** @param array<int,array<string,mixed>> $data */
    private static function export_result( array $data, bool $done ): array {
        return [ 'data' => $data, 'done' => $done ];
    }

    /** @param string[] $messages */
    private static function erase_result( bool $removed, bool $retained, array $messages, bool $done ): array {
        return [
            'items_removed'  => $removed,
            'items_retained' => $retained,
            'messages'       => $messages,
            'done'           => $done,
        ];
    }
}
