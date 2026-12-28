<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The history of a group contact: what happened, and the links that go with
 * it.
 *
 * An entry belongs to one record and, like the record, may carry an audience
 * narrower than the group's, and a level of its own: a ranked label, so that
 * the sensitive part of an ordinary contact's history can sit higher than the
 * record. A link belongs to a record or to one entry and
 * points at a web address or at one of the group's own meetings; a meeting is
 * resolved for the reader every time and never copied.
 *
 * Nothing here decides access. The policy does, and every read carries its
 * WHERE clause, so an entry the caller may not see is as absent as one that
 * never existed.
 */
final class IARF_Group_Contacts_Entries_Service {
    public const MAX_LINKS_PER_OWNER = 50;
    public const SUMMARY_MAX_LENGTH = 20000;
    public const PARTICIPANTS_MAX = 20;
    public const LABEL_MAX_LENGTH = 190;
    public const URL_MAX_LENGTH = 1000;

    // --- Reading ---------------------------------------------------------

    /**
     * One record's history, newest first, as far as the caller may see it.
     *
     * @param array<string,mixed> $args page, per_page.
     * @return array<string,mixed>|WP_Error
     */
    public function list( IARF_Group_Contacts_Policy $policy, int $contact_id, array $args ): array|WP_Error {
        global $wpdb;
        // A manager may read the history of a record in the trash; the history stays read-only there.
        $trashed = ! $policy->can_view_contact( $contact_id );
        if ( $trashed && ! $policy->can_view_contact( $contact_id, true ) ) return IARF_Group_Contacts_Store::not_found();

        $page = max( 1, (int) ( $args['page'] ?? 1 ) );
        $per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 50 ) ) );

        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $where = 'e.contact_id = ' . (int) $contact_id
            . ' AND e.group_id = ' . (int) $policy->group_id()
            . ' AND ' . $policy->entries_where( 'e', 'c', false, $trashed );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table names, integers and the policy's own clause only.
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$entries} e INNER JOIN {$contacts} c ON c.id = e.contact_id WHERE {$where}" );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The where clause is the policy's own, built from integers; the limit and offset are prepared.
        $sql = "SELECT e.id, e.contact_id, e.occurred_on, e.kind, e.summary, e.participants, e.view_restricted, e.label_id, e.revision, e.created_by, e.created_at, e.updated_by, e.updated_at FROM %i e INNER JOIN %i c ON c.id = e.contact_id WHERE {$where} ORDER BY e.occurred_on DESC, e.id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The list statement built just above; its values are prepared.
            $sql,
            $entries,
            $contacts,
            $per_page,
            ( $page - 1 ) * $per_page
        ), ARRAY_A );
        $rows = is_array( $rows ) ? $rows : [];

        $entry_ids = array_map( 'intval', array_column( $rows, 'id' ) );
        $links = $this->links_by_owner( $policy, 'entry', $entry_ids );
        $audiences = IARF_Group_Contacts_Store::audiences_for( 'entry', $entry_ids );
        $may_edit = $policy->entry_edit_rights( $contact_id, $rows, $trashed );

        $items = [];
        $people = [];
        foreach ( $rows as $row ) {
            $entry_id = (int) $row['id'];
            $audience = $audiences[ $entry_id ]['view'] ?? IARF_Group_Contacts_Store::empty_audience();
            $items[] = $this->entry_shape( $policy, $row, $links[ $entry_id ] ?? [], $audience, $may_edit[ $entry_id ] ?? false );

            $people[] = (int) $row['created_by'];
            $people = array_merge( $people, array_map( 'intval', IARF_Group_Contacts_Store::decode_list( $row['participants'] ) ) );
            if ( ! empty( $row['view_restricted'] ) ) {
                $people = array_merge( $people, $audience['users'] );
            }
        }

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'has_more' => $page * $per_page < $total,
            'people'   => IARF_Group_Contacts_Store::people( $policy->group_id(), $people ),
        ];
    }

    // --- Entries ---------------------------------------------------------

    /**
     * Add an entry to a record the caller may edit.
     *
     * @param array<string,mixed> $input occurred_on, kind, summary, participants, restricted, level.
     * @return array<string,mixed>|WP_Error
     */
    public function create( IARF_Group_Contacts_Policy $policy, int $contact_id, array $input ): array|WP_Error {
        if ( ! $policy->can_view_contact( $contact_id ) ) return IARF_Group_Contacts_Store::not_found();
        if ( ! $policy->can_edit_contact( $contact_id ) ) return IARF_Group_Contacts_Store::forbidden();

        $values = $this->entry_values( $input );
        if ( is_wp_error( $values ) ) return $values;
        $requested = $this->restriction( $policy, $input['restricted'] ?? null );
        if ( is_wp_error( $requested ) ) return $requested;
        $change = $policy->check_restriction_change( [ 'restricted' => false ], $requested );
        if ( is_wp_error( $change ) ) return $change;
        $level = $this->level( $policy, $input['level'] ?? null );
        if ( is_wp_error( $level ) ) return $level;
        $level_change = $this->check_level_change( $policy, null, $level );
        if ( is_wp_error( $level_change ) ) return $level_change;

        return IARF_Group_Contacts_Store::transaction( function () use ( $policy, $contact_id, $values, $requested, $level ) {
            global $wpdb;
            if ( ! $policy->can_view_contact( $contact_id ) ) return IARF_Group_Contacts_Store::not_found();
            if ( ! $policy->can_edit_contact( $contact_id ) ) return IARF_Group_Contacts_Store::forbidden();

            $group_id = $policy->group_id();
            $user_id = max( 0, $policy->user_id() );
            $now = IARF_Group_Contacts_Store::now();
            $restricted = ! empty( $requested['restricted'] );

            $inserted = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'entries' ), [
                'group_id'        => $group_id,
                'contact_id'      => $contact_id,
                'occurred_on'     => $values['occurred_on'],
                'kind'            => $values['kind'],
                'summary'         => $values['summary'],
                'participants'    => $values['participants'],
                'view_restricted' => $restricted ? 1 : 0,
                'label_id'        => $level,
                'revision'        => 1,
                'created_by'      => $user_id,
                'created_at'      => $now,
                'updated_by'      => $user_id,
                'updated_at'      => $now,
            ] );
            if ( false === $inserted ) return IARF_Group_Contacts_Store::storage_error();
            $entry_id = (int) $wpdb->insert_id;

            if ( $restricted && ! IARF_Group_Contacts_Store::replace_audience( $group_id, 'entry', $entry_id, 'view', $requested ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            // A restricted entry, or one above its record's level, never moves
            // the record's last-updated time: that would tell a reader who
            // cannot see the entry that it exists.
            if ( $this->seen_with_record( $policy, $contact_id, $restricted, $level ) && ! $this->touch_record( $group_id, $contact_id, $user_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            $fields = array_keys( $values );
            if ( $restricted ) $fields[] = 'view';
            if ( null !== $level ) $fields[] = 'level';
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, 'create', $fields, $user_id, $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return $this->read_entry( $policy, $entry_id, $group_id );
        } );
    }

    /**
     * Save the first entry of a record created by the quick-add form.
     *
     * Only for that route, which calls this inside its own transaction right
     * after creating the record. There is no access check: a group may
     * restrict new records so that their own creator cannot see them, and the
     * first entry must still be saved.
     *
     * @param array<string,mixed> $input occurred_on, kind, summary.
     * @return int|WP_Error The new entry's id.
     */
    public function add_first_entry( int $group_id, int $contact_id, array $input, int $user_id, string $via ): int|WP_Error {
        $values = $this->entry_values( $input, false );
        if ( is_wp_error( $values ) ) return $values;

        return IARF_Group_Contacts_Store::transaction( function () use ( $group_id, $contact_id, $values, $user_id, $via ) {
            global $wpdb;
            $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
            $live = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM %i WHERE id = %d AND group_id = %d AND deleted_at IS NULL",
                $contacts,
                $contact_id,
                $group_id
            ) );
            if ( null === $live || (int) $live !== $contact_id ) return IARF_Group_Contacts_Store::not_found();

            $now = IARF_Group_Contacts_Store::now();
            $user_id = max( 0, $user_id );
            // The quick-add form records no participants and no restriction.
            $inserted = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'entries' ), [
                'group_id'        => $group_id,
                'contact_id'      => $contact_id,
                'occurred_on'     => $values['occurred_on'],
                'kind'            => $values['kind'],
                'summary'         => $values['summary'],
                'participants'    => $values['participants'],
                'view_restricted' => 0,
                'revision'        => 1,
                'created_by'      => $user_id,
                'created_at'      => $now,
                'updated_by'      => $user_id,
                'updated_at'      => $now,
            ] );
            if ( false === $inserted ) return IARF_Group_Contacts_Store::storage_error();
            $entry_id = (int) $wpdb->insert_id;

            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, 'create', [ 'occurred_on', 'kind', 'summary' ], $user_id, $via ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return $entry_id;
        } );
    }

    /**
     * Correct an entry. Only the keys given are changed.
     *
     * @param array<string,mixed> $changes occurred_on, kind, summary, participants, restricted, level.
     * @return array<string,mixed>|WP_Error
     */
    public function update( IARF_Group_Contacts_Policy $policy, int $entry_id, int $expected_revision, array $changes ): array|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $policy, $entry_id, $expected_revision, $changes ) {
            global $wpdb;
            $group_id = $policy->group_id();
            $entries = IARF_Group_Contacts_Schema::table( 'entries' );

            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, contact_id, created_by, revision, view_restricted, label_id, participants FROM %i WHERE id = %d AND group_id = %d",
                $entries,
                $entry_id,
                $group_id
            ), ARRAY_A );
            if ( ! is_array( $row ) || ! $policy->can_view_entry( $entry_id ) ) return IARF_Group_Contacts_Store::not_found();

            $contact_id = (int) $row['contact_id'];
            $created_by = (int) $row['created_by'];
            if ( ! $policy->can_edit_entry( $entry_id, $contact_id, $created_by ) ) return IARF_Group_Contacts_Store::forbidden();

            // The request is read only after access: nothing about a hidden
            // entry, not even a remark on a field, reaches its caller.
            $values = $this->changed_values( $changes, IARF_Group_Contacts_Store::decode_list( $row['participants'] ) );
            if ( is_wp_error( $values ) ) return $values;
            $has_restriction = array_key_exists( 'restricted', $changes );

            $before_restricted = ! empty( $row['view_restricted'] );
            $after_restricted = $before_restricted;
            $change = 'none';
            $requested = null;
            if ( $has_restriction ) {
                $requested = $this->restriction( $policy, $changes['restricted'] );
                if ( is_wp_error( $requested ) ) return $requested;
                $current = [ 'restricted' => $before_restricted ] + IARF_Group_Contacts_Store::audience( 'entry', $entry_id, 'view' );
                $change = $policy->check_restriction_change( $current, $requested );
                if ( is_wp_error( $change ) ) return $change;
                $after_restricted = ! empty( $requested['restricted'] );
            }

            $before_level = empty( $row['label_id'] ) ? null : (int) $row['label_id'];
            $after_level = $before_level;
            $level_change = 'none';
            // The level the entry already has passes unchanged, so an entry can
            // be sent back whole.
            if ( array_key_exists( 'level', $changes ) && ! self::same_level( $changes['level'], $before_level ) ) {
                $after_level = $this->level( $policy, $changes['level'] );
                if ( is_wp_error( $after_level ) ) return $after_level;
                $level_change = $this->check_level_change( $policy, $before_level, $after_level );
                if ( is_wp_error( $level_change ) ) return $level_change;
            }

            $set = [];
            $args = [];
            foreach ( $values as $column => $value ) {
                $set[] = "{$column} = %s";
                $args[] = $value;
            }
            if ( 'none' !== $change ) {
                $set[] = 'view_restricted = %d';
                $args[] = $after_restricted ? 1 : 0;
            }
            if ( 'none' !== $level_change ) {
                // NULL is written as NULL: prepare() would make it a zero.
                if ( null === $after_level ) {
                    $set[] = 'label_id = NULL';
                } else {
                    $set[] = 'label_id = %d';
                    $args[] = $after_level;
                }
            }
            if ( ! $set ) return $this->read_entry( $policy, $entry_id, $group_id );

            $set[] = 'revision = revision + 1';
            $set[] = 'updated_by = %d';
            $args[] = max( 0, $policy->user_id() );
            $set[] = 'updated_at = %s';
            $args[] = IARF_Group_Contacts_Store::now();
            $args[] = $entry_id;
            $args[] = $group_id;
            $args[] = max( 0, $expected_revision );

            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The SET values are unpacked from $args, so their number is not static.
            $updated = $wpdb->query( $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The SET column names come from a fixed list; every value is in $args.
                "UPDATE %i SET " . implode( ', ', $set ) . ' WHERE id = %d AND group_id = %d AND revision = %d',
                $entries,
                ...$args
            ) );
            if ( 1 !== $updated ) {
                $current = $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $entries, $entry_id, $group_id ) );
                return null === $current
                    ? IARF_Group_Contacts_Store::not_found()
                    : IARF_Group_Contacts_Store::conflict( (int) $current );
            }

            if ( 'none' !== $change && ! IARF_Group_Contacts_Store::replace_audience( $group_id, 'entry', $entry_id, 'view', $requested ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            // An editor may tighten only as far as their own sight reaches.
            if ( ! $policy->is_manager() && ! $policy->can_view_entry( $entry_id ) ) {
                return IARF_Group_Contacts_Store::error( 'contacts_restriction_excludes_you', __( 'You can only add a restriction that still includes you.', 'iarf-network' ), 403 );
            }
            // Only a change everyone who sees the record also sees, before and
            // after, may move the record's last-updated time.
            if ( $this->seen_with_record( $policy, $contact_id, $before_restricted, $before_level )
                && $this->seen_with_record( $policy, $contact_id, $after_restricted, $after_level )
                && ! $this->touch_record( $group_id, $contact_id, $policy->user_id() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            $fields = array_keys( $values );
            if ( 'none' !== $change ) $fields[] = 'view';
            if ( 'none' !== $level_change ) $fields[] = 'level';
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, 'update', $fields, $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( 'none' !== $change
                && ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, $change, [ 'view' ], $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( 'none' !== $level_change
                && ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, $level_change, [ 'level' ], $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return $this->read_entry( $policy, $entry_id, $group_id );
        } );
    }

    /**
     * Soft-delete an entry. The daily job purges it later.
     *
     * @return array{id:int,deleted:bool,revision:int}|WP_Error
     */
    public function delete( IARF_Group_Contacts_Policy $policy, int $entry_id, int $expected_revision ): array|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $policy, $entry_id, $expected_revision ) {
            global $wpdb;
            $group_id = $policy->group_id();
            $entries = IARF_Group_Contacts_Schema::table( 'entries' );

            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, contact_id, created_by, revision, view_restricted, label_id FROM %i WHERE id = %d AND group_id = %d",
                $entries,
                $entry_id,
                $group_id
            ), ARRAY_A );
            if ( ! is_array( $row ) || ! $policy->can_view_entry( $entry_id ) ) return IARF_Group_Contacts_Store::not_found();

            $contact_id = (int) $row['contact_id'];
            $created_by = (int) $row['created_by'];
            if ( ! $policy->can_edit_entry( $entry_id, $contact_id, $created_by ) ) return IARF_Group_Contacts_Store::forbidden();
            $seen_with_record = $this->seen_with_record( $policy, $contact_id, ! empty( $row['view_restricted'] ), empty( $row['label_id'] ) ? null : (int) $row['label_id'] );

            $user_id = max( 0, $policy->user_id() );
            $now = IARF_Group_Contacts_Store::now();
            $deleted = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET revision = revision + 1, deleted_at = %s, deleted_by = %d, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d AND revision = %d",
                $entries,
                $now,
                $user_id,
                $user_id,
                $now,
                $entry_id,
                $group_id,
                max( 0, $expected_revision )
            ) );
            if ( 1 !== $deleted ) {
                $current = $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $entries, $entry_id, $group_id ) );
                return null === $current
                    ? IARF_Group_Contacts_Store::not_found()
                    : IARF_Group_Contacts_Store::conflict( (int) $current );
            }

            if ( $seen_with_record && ! $this->touch_record( $group_id, $contact_id, $user_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, 'delete', [ 'deleted_at' ], $user_id, $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return [ 'id' => $entry_id, 'deleted' => true, 'revision' => max( 0, $expected_revision ) + 1 ];
        } );
    }

    /**
     * Restore a soft-deleted entry while the daily job has not purged it. Whoever may edit the entry
     * may restore it. A deleted entry is missing to anyone who may not see it, as it is for deleting.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function restore( IARF_Group_Contacts_Policy $policy, int $entry_id, int $expected_revision ): array|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $policy, $entry_id, $expected_revision ) {
            global $wpdb;
            $group_id = $policy->group_id();
            $entries = IARF_Group_Contacts_Schema::table( 'entries' );

            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, contact_id, created_by, revision, deleted_at, view_restricted, label_id FROM %i WHERE id = %d AND group_id = %d",
                $entries,
                $entry_id,
                $group_id
            ), ARRAY_A );
            if ( ! is_array( $row ) || ! $policy->can_view_deleted_entry( $entry_id ) ) return IARF_Group_Contacts_Store::not_found();
            if ( null === $row['deleted_at'] ) return IARF_Group_Contacts_Store::conflict( (int) $row['revision'] );

            $contact_id = (int) $row['contact_id'];
            $created_by = (int) $row['created_by'];
            if ( ! $policy->can_edit_entry( $entry_id, $contact_id, $created_by, true ) ) return IARF_Group_Contacts_Store::forbidden();
            $seen_with_record = $this->seen_with_record( $policy, $contact_id, ! empty( $row['view_restricted'] ), empty( $row['label_id'] ) ? null : (int) $row['label_id'] );

            $user_id = max( 0, $policy->user_id() );
            $now = IARF_Group_Contacts_Store::now();
            $restored = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET revision = revision + 1, deleted_at = NULL, deleted_by = NULL, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d AND revision = %d AND deleted_at IS NOT NULL",
                $entries,
                $user_id,
                $now,
                $entry_id,
                $group_id,
                max( 0, $expected_revision )
            ) );
            if ( 1 !== $restored ) {
                $current = $wpdb->get_row( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $entries, $entry_id, $group_id ), ARRAY_A );
                return is_array( $current )
                    ? IARF_Group_Contacts_Store::conflict( (int) $current['revision'] )
                    : IARF_Group_Contacts_Store::not_found();
            }

            if ( $seen_with_record && ! $this->touch_record( $group_id, $contact_id, $user_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'entry', $entry_id, 'restore', [ 'deleted_at' ], $user_id, $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return $this->read_entry( $policy, $entry_id, $group_id );
        } );
    }

    // --- Links -----------------------------------------------------------

    /**
     * Attach a web address, or one of the group's meetings, to a record or one
     * of its entries.
     *
     * @param array<string,mixed> $input target_type, target_ref, label, entry_id.
     * @return array<string,mixed>|WP_Error
     */
    public function create_link( IARF_Group_Contacts_Policy $policy, int $contact_id, array $input ): array|WP_Error {
        $entry_id = max( 0, (int) ( $input['entry_id'] ?? 0 ) );
        $owner_type = $entry_id > 0 ? 'entry' : 'contact';
        $owner_id = $entry_id > 0 ? $entry_id : $contact_id;

        // Access first: a hidden record or entry answers 404, never a remark
        // about the link the caller tried to add to it.
        $owner = $this->owner( $policy->group_id(), $owner_type, $owner_id, $contact_id );
        if ( null === $owner || ! $this->may_view_owner( $policy, $owner ) ) return IARF_Group_Contacts_Store::not_found();
        if ( ! $this->may_edit_owner( $policy, $owner ) ) return IARF_Group_Contacts_Store::forbidden();

        $target_type = is_scalar( $input['target_type'] ?? null ) ? sanitize_key( (string) $input['target_type'] ) : '';
        if ( ! in_array( $target_type, [ 'url', 'meeting' ], true ) ) {
            // Tasks come in a later phase; anything unknown is the same answer.
            return IARF_Group_Contacts_Store::error( 'contacts_link_type_unavailable', __( 'This kind of link is not available yet.', 'iarf-network' ), 400, [ 'field' => 'target_type' ] );
        }

        $label = IARF_Group_Contacts_Store::clean_line( $input['label'] ?? '', self::LABEL_MAX_LENGTH, 'label' );
        if ( is_wp_error( $label ) ) return $label;

        if ( 'url' === $target_type ) {
            $target_ref = $this->url_ref( $input['target_ref'] ?? null );
        } else {
            $target_ref = $this->meeting_ref( $policy, $input['target_ref'] ?? null );
        }
        if ( is_wp_error( $target_ref ) ) return $target_ref;

        return IARF_Group_Contacts_Store::transaction( function () use ( $policy, $contact_id, $owner_type, $owner_id, $target_type, $target_ref, $label ) {
            global $wpdb;
            $group_id = $policy->group_id();
            $owner = $this->owner( $group_id, $owner_type, $owner_id, $contact_id );
            if ( null === $owner || ! $this->may_view_owner( $policy, $owner ) ) return IARF_Group_Contacts_Store::not_found();
            if ( ! $this->may_edit_owner( $policy, $owner ) ) return IARF_Group_Contacts_Store::forbidden();

            $links = IARF_Group_Contacts_Schema::table( 'links' );
            $used = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE group_id = %d AND owner_type = %s AND owner_id = %d",
                $links,
                $group_id,
                $owner_type,
                $owner_id
            ) );
            if ( $used >= self::MAX_LINKS_PER_OWNER ) {
                return IARF_Group_Contacts_Store::invalid( 'target_ref', __( 'This already has as many links as it can hold.', 'iarf-network' ) );
            }

            $user_id = max( 0, $policy->user_id() );
            $inserted = $wpdb->insert( $links, [
                'group_id'    => $group_id,
                'owner_type'  => $owner_type,
                'owner_id'    => $owner_id,
                'target_type' => $target_type,
                'target_ref'  => $target_ref,
                'label'       => (string) $label,
                'created_by'  => $user_id,
                'created_at'  => IARF_Group_Contacts_Store::now(),
            ] );
            if ( false === $inserted ) return IARF_Group_Contacts_Store::storage_error();
            $link_id = (int) $wpdb->insert_id;

            if ( ! $owner['restricted'] && ! $this->touch_record( $group_id, $owner['contact_id'], $user_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, $owner_type, $owner_id, 'link_add', [ 'links' ], $user_id, $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            return $this->resolve_link( $policy, [
                'id'          => $link_id,
                'owner_type'  => $owner_type,
                'owner_id'    => $owner_id,
                'target_type' => $target_type,
                'target_ref'  => $target_ref,
                'label'       => (string) $label,
            ] );
        } );
    }

    /**
     * Remove a link.
     *
     * @return array{id:int,deleted:bool}|WP_Error
     */
    public function delete_link( IARF_Group_Contacts_Policy $policy, int $link_id ): array|WP_Error {
        return IARF_Group_Contacts_Store::transaction( function () use ( $policy, $link_id ) {
            global $wpdb;
            $group_id = $policy->group_id();
            $links = IARF_Group_Contacts_Schema::table( 'links' );

            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, owner_type, owner_id FROM %i WHERE id = %d AND group_id = %d",
                $links,
                $link_id,
                $group_id
            ), ARRAY_A );
            if ( ! is_array( $row ) ) return IARF_Group_Contacts_Store::not_found();

            $owner = $this->owner( $group_id, (string) $row['owner_type'], (int) $row['owner_id'] );
            if ( null === $owner || ! $this->may_view_owner( $policy, $owner ) ) return IARF_Group_Contacts_Store::not_found();
            if ( ! $this->may_edit_owner( $policy, $owner ) ) return IARF_Group_Contacts_Store::forbidden();

            if ( false === $wpdb->delete( $links, [ 'id' => $link_id, 'group_id' => $group_id ] ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            $user_id = max( 0, $policy->user_id() );
            if ( ! $owner['restricted'] && ! $this->touch_record( $group_id, $owner['contact_id'], $user_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, $owner['type'], $owner['id'], 'link_remove', [ 'links' ], $user_id, $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return [ 'id' => $link_id, 'deleted' => true ];
        } );
    }

    /**
     * The links on a record itself, oldest first, resolved for the caller.
     * Entry links travel inside their entry, from list().
     *
     * @return array<int,array<string,mixed>>
     */
    public function links_for_contact( IARF_Group_Contacts_Policy $policy, int $contact_id ): array {
        if ( ! $policy->can_view_contact( $contact_id ) && ! $policy->can_view_contact( $contact_id, true ) ) return [];
        $links = $this->links_by_owner( $policy, 'contact', [ $contact_id ] );
        return $links[ $contact_id ] ?? [];
    }

    // --- Shapes ----------------------------------------------------------

    /**
     * @param array<string,mixed>                      $row      An entry row.
     * @param array<int,array<string,mixed>>           $links    The entry's links.
     * @param array{roles:string[],users:int[]}        $audience Its view audience.
     * @param bool                                     $may_edit Whether this person may change the entry.
     * @return array<string,mixed>
     */
    private function entry_shape( IARF_Group_Contacts_Policy $policy, array $row, array $links, array $audience, bool $may_edit ): array {
        $entry_id = (int) $row['id'];
        $contact_id = (int) $row['contact_id'];
        $created_by = (int) $row['created_by'];
        return [
            'id'           => $entry_id,
            'contact_id'   => $contact_id,
            'occurred_on'  => (string) $row['occurred_on'],
            'kind'         => (string) $row['kind'],
            'summary'      => (string) $row['summary'],
            'participants' => array_map( 'intval', IARF_Group_Contacts_Store::decode_list( $row['participants'] ) ),
            'restricted'   => empty( $row['view_restricted'] ) ? null : $audience,
            'level'        => $this->level_shape( $policy, empty( $row['label_id'] ) ? 0 : (int) $row['label_id'] ),
            'links'        => $links,
            'can'          => [ 'edit' => $may_edit ],
            'revision'     => (int) $row['revision'],
            'created_by'   => $created_by,
            'created_at'   => IARF_Group_Contacts_Store::iso( $row['created_at'] ),
            'updated_by'   => (int) $row['updated_by'],
            'updated_at'   => IARF_Group_Contacts_Store::iso( $row['updated_at'] ),
        ];
    }

    /**
     * A stored link as the caller may see it. A meeting is looked up every
     * time, for this reader: a meeting they may not view is a link with no
     * title and no address, and nothing else about it.
     *
     * @param array<string,mixed> $row A link row.
     * @return array<string,mixed>
     */
    private function resolve_link( IARF_Group_Contacts_Policy $policy, array $row ): array {
        $target_type = (string) $row['target_type'];
        $link = [
            'id'          => (int) $row['id'],
            'owner_type'  => (string) $row['owner_type'],
            'owner_id'    => (int) $row['owner_id'],
            'target_type' => $target_type,
            'label'       => (string) $row['label'],
            'url'         => null,
            'title'       => null,
            'available'   => false,
        ];
        if ( 'url' === $target_type ) {
            $link['url'] = (string) $row['target_ref'];
            $link['available'] = true;
        } elseif ( 'meeting' === $target_type ) {
            $meeting = $this->meeting_row( $policy->group_id(), (int) $row['target_ref'], $policy->user_id() );
            if ( null !== $meeting ) {
                $link['title'] = (string) $meeting->title;
                $link['url'] = $this->meeting_url( $policy->group_id(), (int) $row['target_ref'] );
                $link['available'] = true;
            }
        }
        return $link;
    }

    /** @return array<string,mixed>|WP_Error */
    private function read_entry( IARF_Group_Contacts_Policy $policy, int $entry_id, int $group_id ) {
        global $wpdb;
        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, contact_id, occurred_on, kind, summary, participants, view_restricted, label_id, revision, created_by, created_at, updated_by, updated_at FROM %i WHERE id = %d AND group_id = %d",
            $entries,
            $entry_id,
            $group_id
        ), ARRAY_A );
        if ( ! is_array( $row ) ) return IARF_Group_Contacts_Store::storage_error();

        $links = $this->links_by_owner( $policy, 'entry', [ $entry_id ] );
        return $this->entry_shape(
            $policy,
            $row,
            $links[ $entry_id ] ?? [],
            IARF_Group_Contacts_Store::audience( 'entry', $entry_id, 'view' ),
            $policy->can_edit_entry( $entry_id, (int) $row['contact_id'], (int) $row['created_by'] )
        );
    }

    // --- Owners and meetings ---------------------------------------------

    /**
     * The owner of a link, as far as the link's own access test needs it.
     *
     * @return array{type:string,id:int,contact_id:int,created_by:int,restricted:bool}|null
     */
    private function owner( int $group_id, string $owner_type, int $owner_id, int $must_contact_id = 0 ): ?array {
        global $wpdb;
        if ( 'contact' === $owner_type ) {
            $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, view_restricted FROM %i WHERE id = %d AND group_id = %d",
                $contacts,
                $owner_id,
                $group_id
            ), ARRAY_A );
            if ( ! is_array( $row ) ) return null;
            return [
                'type'       => 'contact',
                'id'         => (int) $row['id'],
                'contact_id' => (int) $row['id'],
                'created_by' => 0,
                'restricted' => ! empty( $row['view_restricted'] ),
            ];
        }
        if ( 'entry' === $owner_type ) {
            $entries = IARF_Group_Contacts_Schema::table( 'entries' );
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, contact_id, created_by, view_restricted, label_id FROM %i WHERE id = %d AND group_id = %d",
                $entries,
                $owner_id,
                $group_id
            ), ARRAY_A );
            if ( ! is_array( $row ) ) return null;
            // A link may name an entry only of the record it was asked for.
            if ( $must_contact_id > 0 && (int) $row['contact_id'] !== $must_contact_id ) return null;
            $level_rank = empty( $row['label_id'] ) ? 0 : self::label_rank( (int) $row['label_id'] );
            return [
                'type'       => 'entry',
                'id'         => (int) $row['id'],
                'contact_id' => (int) $row['contact_id'],
                'created_by' => (int) $row['created_by'],
                // Hidden from some who see the record: its audience, or a level above the record's.
                'restricted' => ! empty( $row['view_restricted'] ) || $level_rank > self::record_level_rank( (int) $row['contact_id'] ),
            ];
        }
        return null;
    }

    /** @param array{type:string,id:int,contact_id:int,created_by:int,restricted:bool} $owner */
    private function may_view_owner( IARF_Group_Contacts_Policy $policy, array $owner ): bool {
        return 'entry' === $owner['type']
            ? $policy->can_view_entry( $owner['id'] )
            : $policy->can_view_contact( $owner['id'] );
    }

    /** @param array{type:string,id:int,contact_id:int,created_by:int,restricted:bool} $owner */
    private function may_edit_owner( IARF_Group_Contacts_Policy $policy, array $owner ): bool {
        return 'entry' === $owner['type']
            ? $policy->can_edit_entry( $owner['id'], $owner['contact_id'], $owner['created_by'] )
            : $policy->can_edit_contact( $owner['id'] );
    }

    /**
     * The meeting row when it belongs to this group and this person may view
     * it, or null. Its title is read here, for the reader, and never stored.
     */
    private function meeting_row( int $group_id, int $meeting_id, int $user_id ): ?object {
        if ( $meeting_id <= 0 || $user_id <= 0 ) return null;
        // Without the Meetings service there is no way to tell a meeting the
        // reader may see from one they may not.
        if ( ! class_exists( 'IARF_Meetings_Service' ) || ! class_exists( 'IARF_Meeting_Read_Store' ) ) return null;

        $service = new IARF_Meetings_Service();
        // Checked for this reader, not for whoever happens to be signed in:
        // an agent passes the policy's user explicitly.
        if ( ! $service->can_view_meeting( $group_id, $meeting_id, $user_id ) ) return null;

        $row = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        return is_object( $row ) && isset( $row->title ) ? $row : null;
    }

    /**
     * The meeting's page in the app, where the Meetings screens put it. Only
     * ever built for a meeting the reader may view.
     */
    private function meeting_url( int $group_id, int $meeting_id ): ?string {
        if ( ! function_exists( 'groups_get_group' ) ) return null;
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( empty( $group->slug ) ) return null;
        return home_url( '/network/groups/' . rawurlencode( (string) $group->slug ) . '/meetings/' . $meeting_id );
    }

    // --- Validation ------------------------------------------------------

    /**
     * Every value a new entry needs.
     *
     * @param array<string,mixed> $input
     * @param bool                $with_participants False for the quick-add form, which takes none.
     * @return array{occurred_on:string,kind:string,summary:string,participants:string}|WP_Error
     */
    private function entry_values( array $input, bool $with_participants = true ) {
        $occurred_on = $this->occurred_on( $input['occurred_on'] ?? null, true );
        if ( is_wp_error( $occurred_on ) ) return $occurred_on;
        $kind = $this->entry_kind( $input['kind'] ?? 'note' );
        if ( is_wp_error( $kind ) ) return $kind;
        $summary = $this->entry_summary( $input['summary'] ?? '' );
        if ( is_wp_error( $summary ) ) return $summary;

        $participants = [];
        if ( $with_participants ) {
            $participants = IARF_Group_Contacts_Store::clean_user_ids( $input['participants'] ?? [], self::PARTICIPANTS_MAX, 'participants' );
            if ( is_wp_error( $participants ) ) return $participants;
        }
        return [
            'occurred_on'  => $occurred_on,
            'kind'         => $kind,
            'summary'      => $summary,
            'participants' => wp_json_encode( array_map( 'intval', $participants ) ),
        ];
    }

    /**
     * The keys an update actually changes, cleaned. A key that is absent is
     * left alone; one that is given and wrong is refused.
     *
     * @param array<string,mixed> $changes
     * @return array<string,string>|WP_Error
     */
    private function changed_values( array $changes, array $already_named = [] ) {
        $values = [];
        if ( array_key_exists( 'occurred_on', $changes ) ) {
            $occurred_on = $this->occurred_on( $changes['occurred_on'], false );
            if ( is_wp_error( $occurred_on ) ) return $occurred_on;
            $values['occurred_on'] = $occurred_on;
        }
        if ( array_key_exists( 'kind', $changes ) ) {
            $kind = $this->entry_kind( $changes['kind'] );
            if ( is_wp_error( $kind ) ) return $kind;
            $values['kind'] = $kind;
        }
        if ( array_key_exists( 'summary', $changes ) ) {
            $summary = $this->entry_summary( $changes['summary'] );
            if ( is_wp_error( $summary ) ) return $summary;
            $values['summary'] = $summary;
        }
        if ( array_key_exists( 'participants', $changes ) ) {
            $participants = IARF_Group_Contacts_Store::clean_user_ids( $changes['participants'], self::PARTICIPANTS_MAX, 'participants', $already_named );
            if ( is_wp_error( $participants ) ) return $participants;
            $values['participants'] = wp_json_encode( array_map( 'intval', $participants ) );
        }
        return $values;
    }

    /** A date, today when none is given, and never more than a day ahead. */
    private function occurred_on( $value, bool $default_today ): string|WP_Error {
        if ( null === $value || '' === $value ) {
            return $default_today
                ? IARF_Group_Contacts_Store::today()
                : IARF_Group_Contacts_Store::invalid( 'occurred_on', __( 'Give the date as year, month and day.', 'iarf-network' ) );
        }
        $date = IARF_Group_Contacts_Store::clean_date( $value, 'occurred_on' );
        if ( is_wp_error( $date ) ) return $date;
        // One day of slack absorbs the time-zone difference between the
        // person's calendar and the UTC date the directory stores.
        $latest = gmdate( 'Y-m-d', strtotime( IARF_Group_Contacts_Store::today() . ' +1 day' ) );
        if ( (string) $date > $latest ) {
            return IARF_Group_Contacts_Store::invalid( 'occurred_on', __( 'A history entry cannot be dated in the future.', 'iarf-network' ) );
        }
        return (string) $date;
    }

    private function entry_kind( $value ): string|WP_Error {
        $kind = is_scalar( $value ) ? (string) $value : '';
        if ( ! in_array( $kind, IARF_Group_Contacts_Settings::ENTRY_KINDS, true ) ) {
            return IARF_Group_Contacts_Store::invalid( 'kind', __( 'Choose one of the listed kinds.', 'iarf-network' ) );
        }
        return $kind;
    }

    private function entry_summary( $value ): string|WP_Error {
        $summary = IARF_Group_Contacts_Store::clean_text( $value, self::SUMMARY_MAX_LENGTH, 'summary' );
        if ( is_wp_error( $summary ) ) return $summary;
        if ( '' === $summary ) {
            return IARF_Group_Contacts_Store::invalid( 'summary', __( 'Write what happened.', 'iarf-network' ) );
        }
        return $summary;
    }

    /**
     * The audience an entry should carry, in the shape the restriction rule
     * expects.
     *
     * @param mixed $audience
     * @return array{restricted:bool,roles?:string[],users?:int[]}|WP_Error
     */
    private function restriction( IARF_Group_Contacts_Policy $policy, $audience ) {
        if ( null === $audience ) return [ 'restricted' => false ];
        if ( ! is_array( $audience ) ) {
            return IARF_Group_Contacts_Store::invalid( 'restricted', __( 'An audience names roles and members.', 'iarf-network' ) );
        }
        $validated = $policy->validate_audience( $audience );
        if ( is_wp_error( $validated ) ) return $validated;
        return [ 'restricted' => true ] + $validated;
    }

    /**
     * The level an entry asks for: null to follow its record, or a level of
     * the group this person passes, cumulatively, for viewing and editing. A
     * level they cannot pass answers like one that does not exist.
     *
     * @param mixed $value
     */
    private function level( IARF_Group_Contacts_Policy $policy, $value ): int|null|WP_Error {
        if ( null === $value ) return null;
        $label_id = 0;
        if ( is_int( $value ) ) $label_id = $value;
        elseif ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/', $value ) ) $label_id = (int) $value;
        $labels = $policy->labels();
        if ( $label_id <= 0 || (int) ( $labels[ $label_id ]['rank'] ?? 0 ) <= 0 || ! $policy->passes_label_id( $label_id, 'edit' ) ) {
            return IARF_Group_Contacts_Store::error( 'contacts_invalid_level', __( 'Choose one of the levels you can see and edit.', 'iarf-network' ), 400, [ 'field' => 'level' ] );
        }
        return $label_id;
    }

    /**
     * Raising an entry's level is adding a restriction; lowering it, or
     * letting it follow its record again, is loosening one.
     *
     * @return string|WP_Error 'none', 'restrict' or 'loosen'.
     */
    private function check_level_change( IARF_Group_Contacts_Policy $policy, ?int $before, ?int $after ) {
        if ( $before === $after ) return 'none';
        $labels = $policy->labels();
        $before_rank = null === $before ? 0 : (int) ( $labels[ $before ]['rank'] ?? 0 );
        $after_rank = null === $after ? 0 : (int) ( $labels[ $after ]['rank'] ?? 0 );
        if ( $after_rank < $before_rank ) {
            if ( ! $policy->can_loosen() ) {
                return IARF_Group_Contacts_Store::error( 'contacts_restriction_forbidden', __( 'Only a manager can change or remove a restriction, in the app.', 'iarf-network' ), 403, $policy->loosen_refusal() );
            }
            return 'loosen';
        }
        if ( ! $policy->can_add_restrictions() ) {
            return IARF_Group_Contacts_Store::error( 'contacts_restriction_forbidden', __( 'Only managers can add restrictions in this group.', 'iarf-network' ), 403 );
        }
        return 'restrict';
    }

    /** @param mixed $requested */
    private static function same_level( $requested, ?int $current ): bool {
        if ( null === $requested ) return null === $current;
        $id = is_int( $requested ) ? $requested : ( is_string( $requested ) && preg_match( '/^[1-9][0-9]*$/', $requested ) ? (int) $requested : -1 );
        return null !== $current && $id === $current;
    }

    /** @return array{id:int,name:string,rank:int}|null An entry's level as the caller is shown it; null follows the record. */
    private function level_shape( IARF_Group_Contacts_Policy $policy, int $label_id ): ?array {
        if ( $label_id <= 0 ) return null;
        $label = $policy->labels()[ $label_id ] ?? null;
        if ( ! is_array( $label ) || (int) ( $label['rank'] ?? 0 ) <= 0 ) return null;
        return [ 'id' => $label_id, 'name' => (string) $label['label'], 'rank' => (int) $label['rank'] ];
    }

    /**
     * Whether everyone who sees the record also sees this entry: it has no
     * audience of its own and no level above the record's.
     */
    private function seen_with_record( IARF_Group_Contacts_Policy $policy, int $contact_id, bool $restricted, ?int $level ): bool {
        if ( $restricted ) return false;
        if ( null === $level ) return true;
        $rank = (int) ( $policy->labels()[ $level ]['rank'] ?? 0 );
        return $rank <= self::record_level_rank( $contact_id );
    }

    private static function label_rank( int $label_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT `rank` FROM %i WHERE id = %d', IARF_Group_Contacts_Schema::table( 'labels' ), $label_id ) );
    }

    /** The rank of a record's level, 0 for General. */
    private static function record_level_rank( int $contact_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT MAX(l.`rank`) FROM %i lm INNER JOIN %i l ON l.id = lm.label_id WHERE lm.contact_id = %d AND l.`rank` > 0',
            IARF_Group_Contacts_Schema::table( 'label_map' ),
            IARF_Group_Contacts_Schema::table( 'labels' ),
            $contact_id
        ) );
    }

    /** @return string|WP_Error */
    private function url_ref( $value ) {
        $raw = is_scalar( $value ) ? trim( (string) $value ) : '';
        $url = '' === $raw ? '' : esc_url_raw( $raw );
        $scheme = '' === $url ? '' : strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        if ( '' === $url || ! in_array( $scheme, [ 'http', 'https' ], true ) || $this->length( $url ) > self::URL_MAX_LENGTH ) {
            return IARF_Group_Contacts_Store::invalid( 'target_ref', __( 'Give a web address that starts with http:// or https://.', 'iarf-network' ) );
        }
        return $url;
    }

    /** @return string|WP_Error The meeting's id as stored. */
    private function meeting_ref( IARF_Group_Contacts_Policy $policy, $value ) {
        $meeting_id = is_scalar( $value ) ? (int) $value : 0;
        if ( $meeting_id <= 0 || null === $this->meeting_row( $policy->group_id(), $meeting_id, $policy->user_id() ) ) {
            return IARF_Group_Contacts_Store::reference_unknown( 'target_ref' );
        }
        return (string) $meeting_id;
    }

    // --- Small shared helpers ---------------------------------------------

    /**
     * Move a record's last-updated time without touching its revision: only
     * unrestricted changes may be visible through the way the list sorts.
     */
    private function touch_record( int $group_id, int $contact_id, int $user_id ): bool {
        global $wpdb;
        return false !== $wpdb->update(
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            [
                'updated_at' => IARF_Group_Contacts_Store::now(),
                'updated_by' => max( 0, $user_id ),
            ],
            [ 'id' => $contact_id, 'group_id' => $group_id ]
        );
    }

    /**
     * @param int[] $owner_ids
     * @return array<int,array<int,array<string,mixed>>> Links by owner id, oldest first.
     */
    private function links_by_owner( IARF_Group_Contacts_Policy $policy, string $owner_type, array $owner_ids ): array {
        global $wpdb;
        $owner_ids = array_values( array_unique( array_filter( array_map( 'intval', $owner_ids ) ) ) );
        if ( ! $owner_ids ) return [];

        $table = IARF_Group_Contacts_Schema::table( 'links' );
        $in = implode( ',', $owner_ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed links table and intval() ids; the group and type are prepared.
        $sql = "SELECT id, owner_type, owner_id, target_type, target_ref, label FROM %i WHERE group_id = %d AND owner_type = %s AND owner_id IN ( {$in} ) ORDER BY id ASC";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The links statement built just above; its values are prepared.
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $table, $policy->group_id(), $owner_type ), ARRAY_A );
        $links = [];
        foreach ( (array) $rows as $row ) {
            $links[ (int) $row['owner_id'] ][] = $this->resolve_link( $policy, $row );
        }
        return $links;
    }

    private function length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
    }
}
