<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The change log of one group's contacts directory.
 *
 * Every row holds field names and ids only. The log follows current
 * visibility: a manager reading it in the app sees the group's whole history,
 * while an agent or API client is not told about a record, entry or label it
 * cannot see now, even if the change happened in front of it.
 */
final class IARF_Group_Contacts_Changes_Service {
    /** The `via` filter: one route, or `external` for agents and API clients together. */
    public const VIA_FILTERS = [ 'app', 'agent', 'api', 'system', 'external' ];

    /**
     * Newest first, filtered by object if asked.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed>|WP_Error
     */
    public function list( IARF_Group_Contacts_Policy $policy, array $args ): array|WP_Error {
        global $wpdb;
        if ( ! $policy->can_manage() ) return IARF_Group_Contacts_Store::forbidden();

        $group_id = $policy->group_id();
        $page = max( 1, (int) ( $args['page'] ?? 1 ) );
        $per_page = (int) ( $args['per_page'] ?? 50 );
        if ( $per_page < 1 ) $per_page = 50;
        $per_page = min( 100, $per_page );
        $offset = ( $page - 1 ) * $per_page;

        $types = [ 'contact', 'entry', 'label', 'settings' ];
        $object_type = isset( $args['object_type'] ) && in_array( $args['object_type'], $types, true ) ? (string) $args['object_type'] : '';
        $object_id = isset( $args['object_id'] ) ? (int) $args['object_id'] : 0;

        $table = IARF_Group_Contacts_Schema::table( 'changes' );
        $where = [ 'ch.group_id = ' . (int) $group_id ];
        if ( '' !== $object_type ) {
            $where[] = $this->quote_string( $object_type );
        }
        if ( $object_id > 0 ) {
            $where[] = 'ch.object_id = ' . $object_id;
        }
        $via = isset( $args['via'] ) && in_array( $args['via'], self::VIA_FILTERS, true ) ? (string) $args['via'] : '';
        if ( 'external' === $via ) {
            $where[] = "ch.via IN ( 'agent', 'api' )";
        } elseif ( '' !== $via ) {
            $where[] = $wpdb->prepare( 'ch.via = %s', $via );
        }
        $where_sql = implode( ' AND ', array_merge( $where, $this->visibility_filters( $policy ) ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Where clause built from integers, a fixed value and the policy's own fragments.
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} ch WHERE {$where_sql}" );

        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The where clause is built from integers and the policy's own fragments; page size and offset are prepared.
            "SELECT ch.id, ch.object_type, ch.object_id, ch.action, ch.changed_fields, ch.via, ch.user_id, ch.created_at FROM %i ch WHERE {$where_sql} ORDER BY ch.created_at DESC, ch.id DESC LIMIT %d OFFSET %d",
            $table,
            $per_page,
            $offset
        ), ARRAY_A );

        $rows = (array) $rows;
        $names = $this->object_names( $policy, $rows );

        $items = [];
        $people_ids = [];
        foreach ( $rows as $row ) {
            $type = (string) $row['object_type'];
            $id = null === $row['object_id'] ? null : (int) $row['object_id'];
            $items[] = [
                'id'             => (int) $row['id'],
                'object_type'    => $type,
                'object_id'      => $id,
                'object_name'    => null === $id ? null : ( $names[ $type ][ $id ] ?? null ),
                'action'         => (string) $row['action'],
                'changed_fields' => array_values( array_filter( explode( ',', (string) $row['changed_fields'] ), static function ( string $field ): bool {
                    return '' !== $field;
                } ) ),
                'via'            => (string) $row['via'],
                'user_id'        => (int) $row['user_id'],
                'created_at'     => IARF_Group_Contacts_Store::iso( $row['created_at'] ),
            ];
            $people_ids[] = (int) $row['user_id'];
        }

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'has_more' => $offset + $per_page < $total,
            'people'   => IARF_Group_Contacts_Store::people( $group_id, $people_ids ),
        ];
    }

    /**
     * How many changes agents and API clients made in this group in the last
     * seven days, for the managers' notice on the Contacts tab.
     */
    public function agent_changes_7d( IARF_Group_Contacts_Policy $policy ): int {
        global $wpdb;
        if ( ! $policy->can_manage() ) return 0;
        // The rows the change log would show this caller, and no others.
        $where = implode( ' AND ', array_merge( [ "ch.via IN ( 'agent', 'api' )" ], $this->visibility_filters( $policy ) ) );
        return (int) $wpdb->get_var( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A fixed value and the policy's own fragments.
            "SELECT COUNT(*) FROM %i ch WHERE ch.group_id = %d AND ch.created_at >= %s AND {$where}",
            IARF_Group_Contacts_Schema::table( 'changes' ),
            $policy->group_id(),
            gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
        ) );
    }

    // --- Internals ------------------------------------------------------

    /**
     * The conditions on `ch` that keep from a reader the rows they may not be
     * told about.
     *
     * @return string[]
     */
    private function visibility_filters( IARF_Group_Contacts_Policy $policy ): array {
        $filters = [];
        if ( $policy->is_external() ) $filters[] = $this->external_filter( $policy );
        $levels = $this->hidden_entry_levels( $policy );
        if ( '' !== $levels ) $filters[] = $levels;
        return $filters;
    }

    /**
     * Rows about entries whose own level is hidden from the caller are left
     * out, as the entries themselves are. Empty when no level is hidden.
     */
    private function hidden_entry_levels( IARF_Group_Contacts_Policy $policy ): string {
        $hidden = array_values( array_filter( array_map( 'intval', $policy->hidden_label_ids() ) ) );
        if ( ! $hidden ) return '';
        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $group_id = (int) $policy->group_id();
        return "NOT ( ch.object_type = 'entry' AND EXISTS ( SELECT 1 FROM {$entries} le WHERE le.id = ch.object_id AND le.group_id = {$group_id} AND le.label_id IN ( " . implode( ',', $hidden ) . ' ) ) )';
    }

    /**
     * Rows about a record, entry or label the caller cannot see now are left
     * out. A row about something that no longer exists stays: it names no one.
     */
    private function external_filter( IARF_Group_Contacts_Policy $policy ): string {
        $group_id = (int) $policy->group_id();
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $labels = IARF_Group_Contacts_Schema::table( 'labels' );
        $live = $policy->visible_where( 'c' );
        $trash = $policy->visible_where( 'c', true );

        $visible_labels = array_values( array_filter( array_map( 'intval', $policy->visible_label_ids() ) ) );
        $hidden_label = $visible_labels ? 'l.id NOT IN ( ' . implode( ',', $visible_labels ) . ' )' : '1 = 1';

        return '( '
            . "NOT ( ch.object_type = 'contact' AND EXISTS ( SELECT 1 FROM {$contacts} c WHERE c.id = ch.object_id AND c.group_id = {$group_id} AND NOT ( {$live} ) AND NOT ( {$trash} ) ) )"
            . " AND NOT ( ch.object_type = 'entry' AND EXISTS ( SELECT 1 FROM {$entries} e INNER JOIN {$contacts} c ON c.id = e.contact_id WHERE e.id = ch.object_id AND e.group_id = {$group_id} AND NOT ( {$live} ) AND NOT ( {$trash} ) ) )"
            . " AND NOT ( ch.object_type = 'label' AND EXISTS ( SELECT 1 FROM {$labels} l WHERE l.id = ch.object_id AND l.group_id = {$group_id} AND {$hidden_label} ) )"
            . ' )';
    }

    /**
     * Current names for the rows a reader may be told about, in a few bulk
     * reads. An entry is named after its record; a settings row has no name.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,array<int,string>>
     */
    private function object_names( IARF_Group_Contacts_Policy $policy, array $rows ): array {
        global $wpdb;
        $group_id = (int) $policy->group_id();
        $contacts_table = IARF_Group_Contacts_Schema::table( 'contacts' );
        $entries_table = IARF_Group_Contacts_Schema::table( 'entries' );
        $live = $policy->visible_where( 'c' );
        $trash = $policy->visible_where( 'c', true );
        $entries = $policy->entries_where( 'e', 'c' );

        $contact_ids = $entry_ids = $label_ids = [];
        foreach ( $rows as $row ) {
            $id = null === $row['object_id'] ? 0 : (int) $row['object_id'];
            if ( $id <= 0 ) continue;
            if ( 'contact' === $row['object_type'] ) $contact_ids[] = $id;
            if ( 'entry' === $row['object_type'] ) $entry_ids[] = $id;
            if ( 'label' === $row['object_type'] ) $label_ids[] = $id;
        }

        $names = [ 'contact' => [], 'entry' => [], 'label' => [] ];

        if ( $contact_ids ) {
            $in = implode( ',', array_values( array_unique( $contact_ids ) ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name, intval() ids and the policy's own fragments only.
            $found = $wpdb->get_results( "SELECT c.id, c.display_name FROM {$contacts_table} c WHERE c.id IN ( {$in} ) AND ( {$live} OR {$trash} )", ARRAY_A );
            foreach ( (array) $found as $row ) $names['contact'][ (int) $row['id'] ] = (string) $row['display_name'];
        }

        if ( $entry_ids ) {
            $in = implode( ',', array_values( array_unique( $entry_ids ) ) );
            // Only an entry the reader may open now is named, like a label:
            // a deleted entry, or one in a record in the trash, has no name.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table names, intval() ids, an int group id and the policy's own fragment only.
            $found = $wpdb->get_results( "SELECT e.id, c.display_name FROM {$entries_table} e INNER JOIN {$contacts_table} c ON c.id = e.contact_id WHERE e.id IN ( {$in} ) AND e.group_id = {$group_id} AND {$entries}", ARRAY_A );
            foreach ( (array) $found as $row ) $names['entry'][ (int) $row['id'] ] = (string) $row['display_name'];
        }

        if ( $label_ids ) {
            $visible = array_fill_keys( array_map( 'intval', $policy->visible_label_ids() ), true );
            $labels = $policy->labels();
            foreach ( array_unique( $label_ids ) as $label_id ) {
                if ( isset( $visible[ $label_id ], $labels[ $label_id ] ) ) {
                    $names['label'][ $label_id ] = (string) $labels[ $label_id ]['label'];
                }
            }
        }

        return $names;
    }

    private function quote_string( string $value ): string {
        global $wpdb;
        return $wpdb->prepare( 'ch.object_type = %s', $value );
    }
}
