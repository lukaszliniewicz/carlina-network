<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Labels of a group's contacts directory: the plain tags an editor applies,
 * and the rules a manager may give one afterwards.
 *
 * A label the caller cannot see behaves exactly like one that does not exist.
 * The list, the counts and the lead check all take their visibility from the
 * policy, never from a rule written here.
 */
final class IARF_Group_Contacts_Labels_Service {

    /**
     * The labels this person may be shown, with how many records they can see
     * carrying each one.
     *
     * @return array{items:array<int,array<string,mixed>>,people:array<int,array<string,mixed>>}|WP_Error
     */
    public function list( IARF_Group_Contacts_Policy $policy ): array|WP_Error {
        if ( ! $policy->can_view() ) return IARF_Group_Contacts_Store::forbidden();

        $labels = $policy->labels();
        $ids = array_values( array_filter( array_map( 'intval', $policy->visible_label_ids() ) ) );
        $counts = $this->counts( $policy, $ids );

        $items = [];
        $people_ids = [];
        foreach ( $ids as $label_id ) {
            if ( ! isset( $labels[ $label_id ] ) ) continue;
            $items[] = $this->shape( $labels[ $label_id ], $counts[ $label_id ] ?? 0 );
            foreach ( [ 'view', 'edit' ] as $capability ) {
                foreach ( (array) ( $labels[ $label_id ][ $capability ]['users'] ?? [] ) as $user_id ) {
                    $people_ids[] = (int) $user_id;
                }
            }
        }

        return [
            'items'  => $items,
            'people' => IARF_Group_Contacts_Store::people( $policy->group_id(), $people_ids ),
        ];
    }

    /**
     * Create a label. A name alone makes a plain label, which any editor may
     * add. Anything else (a level, audiences, the default flags, keeping it
     * from external services) is a label rule, so it takes someone who may
     * loosen, and keeping it from external services takes a group admin too.
     *
     * @param array<string,mixed> $input label, rank, view, edit, kept_from_external, default_person, default_organisation.
     * @return array<string,mixed>|WP_Error
     */
    public function create( IARF_Group_Contacts_Policy $policy, array $input ): array|WP_Error {
        if ( ! $policy->can_edit() ) return IARF_Group_Contacts_Store::forbidden();

        if ( ! array_key_exists( 'label', $input ) ) {
            return IARF_Group_Contacts_Store::invalid( 'label', __( 'Give the label a name.', 'iarf-network' ) );
        }
        $label = IARF_Group_Contacts_Store::clean_line( $input['label'], 100, 'label' );
        if ( is_wp_error( $label ) ) return $label;
        if ( '' === $label ) {
            return IARF_Group_Contacts_Store::invalid( 'label', __( 'Give the label a name.', 'iarf-network' ) );
        }

        $new = [
            'rank'                 => 0,
            'view_restricted'      => 0,
            'edit_restricted'      => 0,
            'kept_from_external'   => 0,
            'default_person'       => 0,
            'default_organisation' => 0,
        ];
        $audiences = [];
        $fields = [ 'label' ];

        if ( array_key_exists( 'rank', $input ) ) {
            $rank = self::clean_rank( $input['rank'] );
            if ( is_wp_error( $rank ) ) return $rank;
            $new['rank'] = $rank;
        }
        foreach ( [ 'view' => 'view_restricted', 'edit' => 'edit_restricted' ] as $capability => $flag ) {
            if ( ! array_key_exists( $capability, $input ) || null === $input[ $capability ] ) continue;
            if ( ! is_array( $input[ $capability ] ) ) {
                return IARF_Group_Contacts_Store::invalid( $capability, __( 'An audience is a list of roles and people.', 'iarf-network' ) );
            }
            $audience = $policy->validate_audience( $input[ $capability ] );
            if ( is_wp_error( $audience ) ) return $audience;
            $new[ $flag ] = 1;
            $audiences[ $capability ] = $audience;
        }
        foreach ( [ 'kept_from_external', 'default_person', 'default_organisation' ] as $flag ) {
            if ( array_key_exists( $flag, $input ) ) $new[ $flag ] = self::flag( $input[ $flag ] );
        }
        foreach ( [ 'rank' => 'rank', 'view_restricted' => 'view_audience', 'edit_restricted' => 'edit_audience', 'kept_from_external' => 'kept_from_external', 'default_person' => 'default_person', 'default_organisation' => 'default_organisation' ] as $column => $field ) {
            if ( 0 !== $new[ $column ] ) $fields[] = $field;
        }

        // Every value left at its default makes the plain label an editor may add.
        if ( count( $fields ) > 1 ) {
            // Where contacts are kept from agents a level is placed in the app
            // only: where it lands decides who reads the kept ones, and the
            // level rules would answer from levels the agent cannot see.
            if ( $new['rank'] > 0 && [] !== $policy->loosen_refusal() ) return self::app_only_error( [ 'rank' ] );
            if ( ! $policy->can_loosen() ) return IARF_Group_Contacts_Store::forbidden( $policy->loosen_refusal() );
            if ( $new['kept_from_external'] && ! $policy->can_change_settings() ) return IARF_Group_Contacts_Store::forbidden();
        }

        $group_id = $policy->group_id();
        $level_error = $this->level_rules( $policy->labels(), 0, $new );
        if ( is_wp_error( $level_error ) ) return $level_error;
        if ( $this->label_id_by_name( $policy, $label ) > 0 ) return $this->exists_error();

        $places_level = $new['rank'] > 0;
        if ( $places_level && ! IARF_Group_Contacts_Settings::ensure_row( $group_id ) ) return IARF_Group_Contacts_Store::storage_error();
        $result = IARF_Group_Contacts_Store::transaction( function () use ( $policy, $group_id, $label, $new, $audiences, $fields, $places_level ) {
            global $wpdb;
            // Checked again where the write happens, after any save placing a
            // level in this group has finished: it may have taken the rank.
            if ( $places_level && ! IARF_Group_Contacts_Settings::lock( $group_id ) ) return IARF_Group_Contacts_Store::storage_error();
            $level_error = $this->level_rules( IARF_Group_Contacts_Store::labels( $group_id ), 0, $new );
            if ( is_wp_error( $level_error ) ) return $level_error;

            $now = IARF_Group_Contacts_Store::now();
            $inserted = $wpdb->insert( IARF_Group_Contacts_Schema::table( 'labels' ), [
                'group_id'   => $group_id,
                'label'      => $label,
                'revision'   => 1,
                'created_by' => max( 0, $policy->user_id() ),
                'created_at' => $now,
                'updated_by' => max( 0, $policy->user_id() ),
                'updated_at' => $now,
            ] + $new );
            if ( false === $inserted ) {
                $error = strtolower( (string) $wpdb->last_error );
                if ( str_contains( $error, 'duplicate' ) || str_contains( $error, 'constraint' ) ) {
                    return self::exists_error();
                }
                return IARF_Group_Contacts_Store::storage_error();
            }
            $label_id = (int) $wpdb->insert_id;
            foreach ( $audiences as $capability => $audience ) {
                if ( ! IARF_Group_Contacts_Store::replace_audience( $group_id, 'label', $label_id, $capability, $audience ) ) {
                    return IARF_Group_Contacts_Store::storage_error();
                }
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'label', $label_id, 'create', $fields, $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return $label_id;
        } );

        $policy->forget_labels();
        if ( is_wp_error( $result ) ) return $result;

        $labels = IARF_Group_Contacts_Store::labels( $group_id );
        if ( ! isset( $labels[ $result ] ) ) return IARF_Group_Contacts_Store::storage_error();
        return $this->shape( $labels[ $result ], 0 );
    }

    /**
     * Rename a label or change its rules: someone who may loosen, since every
     * audience and level here is a restriction. A label the caller cannot see
     * answers 404 before anything else.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>|WP_Error
     */
    public function update( IARF_Group_Contacts_Policy $policy, int $label_id, int $expected_revision, array $changes ): array|WP_Error {
        $labels = $policy->labels();
        if ( ! isset( $labels[ $label_id ] ) || ! in_array( $label_id, array_map( 'intval', $policy->visible_label_ids() ), true ) ) {
            return IARF_Group_Contacts_Store::not_found();
        }
        // Agents never change label rules where contacts are kept from them
        // (see IARF_Group_Contacts_Policy::can_loosen()).
        if ( ! $policy->can_loosen() ) return IARF_Group_Contacts_Store::forbidden( $policy->loosen_refusal() );
        $current = $labels[ $label_id ];
        $group_id = $policy->group_id();

        $new = [
            'label'                => (string) $current['label'],
            'rank'                 => (int) $current['rank'],
            'view_restricted'      => (int) $current['view_restricted'],
            'edit_restricted'      => (int) $current['edit_restricted'],
            'kept_from_external'   => (int) $current['kept_from_external'],
            'default_person'       => (int) $current['default_person'],
            'default_organisation' => (int) $current['default_organisation'],
        ];
        $audiences = [];
        $fields = [];

        if ( array_key_exists( 'label', $changes ) ) {
            $label = IARF_Group_Contacts_Store::clean_line( $changes['label'], 100, 'label' );
            if ( is_wp_error( $label ) ) return $label;
            if ( '' === $label ) {
                return IARF_Group_Contacts_Store::invalid( 'label', __( 'Give the label a name.', 'iarf-network' ) );
            }
            if ( $label !== $current['label'] ) {
                $taken = $this->label_id_by_name( $policy, $label );
                if ( $taken > 0 && $taken !== $label_id ) return $this->exists_error();
                $new['label'] = $label;
                $fields[] = 'label';
            }
        }

        if ( array_key_exists( 'rank', $changes ) ) {
            $rank = self::clean_rank( $changes['rank'] );
            if ( is_wp_error( $rank ) ) return $rank;
            if ( $rank !== (int) $current['rank'] ) {
                $new['rank'] = $rank;
                $fields[] = 'rank';
            }
        }

        foreach ( [ 'view' => 'view_restricted', 'edit' => 'edit_restricted' ] as $capability => $flag ) {
            if ( ! array_key_exists( $capability, $changes ) ) continue;
            $requested = $changes[ $capability ];
            if ( null === $requested ) {
                $new[ $flag ] = 0;
                $audiences[ $capability ] = IARF_Group_Contacts_Store::empty_audience();
            } elseif ( is_array( $requested ) ) {
                $audience = $policy->validate_audience( $requested );
                if ( is_wp_error( $audience ) ) return $audience;
                $new[ $flag ] = 1;
                $audiences[ $capability ] = $audience;
            } else {
                return IARF_Group_Contacts_Store::invalid( $capability, __( 'An audience is a list of roles and people.', 'iarf-network' ) );
            }
            $fields[] = $capability . '_audience';
        }

        foreach ( [ 'default_person', 'default_organisation' ] as $flag ) {
            if ( ! array_key_exists( $flag, $changes ) ) continue;
            $new[ $flag ] = self::flag( $changes[ $flag ] );
            if ( $new[ $flag ] !== (int) $current[ $flag ] ) $fields[] = $flag;
        }

        if ( array_key_exists( 'kept_from_external', $changes ) ) {
            $kept = self::flag( $changes['kept_from_external'] );
            if ( $kept !== (int) $current['kept_from_external'] ) {
                if ( ! $policy->can_change_settings() ) return IARF_Group_Contacts_Store::forbidden();
                $new['kept_from_external'] = $kept;
                $fields[] = 'kept_from_external';
            }
        }

        // A request that changes nothing still has to name the right revision:
        // a stale one is a conflict. Nothing is written and nothing is logged.
        if ( ! $fields ) {
            if ( $expected_revision !== (int) $current['revision'] ) {
                return IARF_Group_Contacts_Store::conflict( (int) $current['revision'] );
            }
            $counts = $this->counts( $policy, [ $label_id ] );
            return $this->shape( $current, $counts[ $label_id ] ?? 0 );
        }

        // Taking anything out of what external services never see (clearing
        // the flag, moving a level below the lowest kept one, or making a kept
        // level an ordinary label, which hands its entries back to their
        // records) is a group admin's decision, and never an agent's.
        $after = $labels;
        $after[ $label_id ] = array_merge( $current, $new );
        $released = $this->released_fields( $labels, $after, array_values( array_intersect( $fields, [ 'kept_from_external', 'rank' ] ) ) );
        if ( ! $released && 0 === (int) $new['rank'] && (int) $current['rank'] > 0
            && in_array( $label_id, IARF_Group_Contacts_Policy::kept_label_ids( $labels ), true ) ) {
            $released = [ 'rank' ];
        }
        if ( $released ) {
            if ( $policy->is_external() ) return self::app_only_error( $released );
            if ( ! $policy->can_change_settings() ) return IARF_Group_Contacts_Store::forbidden();
        }

        $level_error = $this->level_rules( $labels, $label_id, $new );
        if ( is_wp_error( $level_error ) ) return $level_error;

        $rank_changed = in_array( 'rank', $fields, true );
        $places_level = (int) $new['rank'] > 0;
        if ( $places_level && ! IARF_Group_Contacts_Settings::ensure_row( $group_id ) ) return IARF_Group_Contacts_Store::storage_error();
        $result = IARF_Group_Contacts_Store::transaction( function () use ( $policy, $group_id, $label_id, $expected_revision, $new, $audiences, $fields, $current, $rank_changed, $places_level ) {
            global $wpdb;
            // As in create(): the rules are read again once the group's level saves are ours.
            if ( $places_level && ! IARF_Group_Contacts_Settings::lock( $group_id ) ) return IARF_Group_Contacts_Store::storage_error();
            $level_error = $this->level_rules( IARF_Group_Contacts_Store::labels( $group_id ), $label_id, $new );
            if ( is_wp_error( $level_error ) ) return $level_error;

            $table = IARF_Group_Contacts_Schema::table( 'labels' );
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET label = %s, `rank` = %d, view_restricted = %d, edit_restricted = %d, kept_from_external = %d, default_person = %d, default_organisation = %d, revision = revision + 1, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d AND revision = %d",
                $table,
                $new['label'],
                $new['rank'],
                $new['view_restricted'],
                $new['edit_restricted'],
                $new['kept_from_external'],
                $new['default_person'],
                $new['default_organisation'],
                max( 0, $policy->user_id() ),
                IARF_Group_Contacts_Store::now(),
                $label_id,
                $group_id,
                $expected_revision
            ) );
            if ( 1 !== $updated ) {
                $revision = (int) $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $table, $label_id, $group_id ) );
                return IARF_Group_Contacts_Store::conflict( $revision );
            }

            foreach ( $audiences as $capability => $audience ) {
                if ( ! IARF_Group_Contacts_Store::replace_audience( $group_id, 'label', $label_id, $capability, $audience ) ) {
                    return IARF_Group_Contacts_Store::storage_error();
                }
            }

            // A label that stops being a level stops being the level of any entry.
            if ( $rank_changed && 0 === (int) $new['rank'] && ! self::release_entry_levels( $group_id, $label_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }

            // A change to who may see the label, or to where it sits among the
            // levels, must not leave a record's lead unable to see it. A rename
            // or a default flag hides nothing, so it is not held up by a lead
            // who lost sight of a record another way.
            if ( isset( $audiences['view'] ) || $rank_changed ) {
                $checked = [ $label_id ];
                if ( $rank_changed || (int) $current['rank'] > 0 ) {
                    $checked = array_merge( $checked, array_keys( $policy->ranked_labels() ) );
                }
                $lead_failure = self::lead_failure( $policy, $group_id, $checked );
                if ( is_wp_error( $lead_failure ) ) return $lead_failure;
            }

            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'label', $label_id, 'update', $fields, $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return true;
        } );

        $policy->forget_labels();
        if ( is_wp_error( $result ) ) return $result;

        $labels = IARF_Group_Contacts_Store::labels( $group_id );
        if ( ! isset( $labels[ $label_id ] ) ) return IARF_Group_Contacts_Store::storage_error();
        $counts = $this->counts( $policy, [ $label_id ] );
        return $this->shape( $labels[ $label_id ], $counts[ $label_id ] ?? 0 );
    }

    /**
     * Delete a label. Records that carried it simply lose it, and entries
     * whose level it was follow their record again; for a restricting label
     * that is loosening, which is why it takes someone who may loosen. A label
     * the caller cannot see answers 404 before anything else.
     *
     * @return array{id:int,deleted:bool}|WP_Error
     */
    public function delete( IARF_Group_Contacts_Policy $policy, int $label_id, int $expected_revision ): array|WP_Error {
        $labels = $policy->labels();
        if ( ! isset( $labels[ $label_id ] ) || ! in_array( $label_id, array_map( 'intval', $policy->visible_label_ids() ), true ) ) {
            return IARF_Group_Contacts_Store::not_found();
        }
        if ( ! $policy->can_loosen() ) return IARF_Group_Contacts_Store::forbidden( $policy->loosen_refusal() );
        // Deleting a label kept from agents opens its records to them, as
        // clearing the flag would, and so does deleting the lowest kept level
        // when higher levels were kept only through it: a group admin's call.
        $after = $labels;
        unset( $after[ $label_id ] );
        $released = in_array( $label_id, IARF_Group_Contacts_Policy::kept_label_ids( $labels ), true )
            || $this->released_fields( $labels, $after, [ 'label' ] );
        if ( $released ) {
            if ( $policy->is_external() ) return self::app_only_error( [ 'kept_from_external' ] );
            if ( ! $policy->can_change_settings() ) return IARF_Group_Contacts_Store::forbidden();
        }
        $group_id = $policy->group_id();

        $result = IARF_Group_Contacts_Store::transaction( static function () use ( $policy, $group_id, $label_id, $expected_revision ) {
            global $wpdb;
            $table = IARF_Group_Contacts_Schema::table( 'labels' );
            $deleted = $wpdb->query( $wpdb->prepare(
                "DELETE FROM %i WHERE id = %d AND group_id = %d AND revision = %d",
                $table,
                $label_id,
                $group_id,
                $expected_revision
            ) );
            if ( 1 !== $deleted ) {
                $revision = (int) $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $table, $label_id, $group_id ) );
                return IARF_Group_Contacts_Store::conflict( $revision );
            }

            if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'label_id' => $label_id ] ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! self::release_entry_levels( $group_id, $label_id ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Store::delete_audiences( 'label', [ $label_id ] ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            if ( ! IARF_Group_Contacts_Store::log_change( $group_id, 'label', $label_id, 'delete', [ 'label' ], $policy->user_id(), $policy->via() ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
            return true;
        } );

        $policy->forget_labels();
        if ( is_wp_error( $result ) ) return $result;
        return [ 'id' => $label_id, 'deleted' => true ];
    }

    // --- Internals ------------------------------------------------------

    /** @param array<string,mixed> $label */
    private function shape( array $label, int $count ): array {
        return [
            'id'                   => (int) $label['id'],
            'label'                => (string) $label['label'],
            'rank'                 => (int) ( $label['rank'] ?? 0 ),
            'view'                 => empty( $label['view_restricted'] ) ? null : IARF_Group_Contacts_Store::normalise_audience( $label['view'] ?? [] ),
            'edit'                 => empty( $label['edit_restricted'] ) ? null : IARF_Group_Contacts_Store::normalise_audience( $label['edit'] ?? [] ),
            'kept_from_external'   => ! empty( $label['kept_from_external'] ),
            'default_person'       => ! empty( $label['default_person'] ),
            'default_organisation' => ! empty( $label['default_organisation'] ),
            'restricting'          => IARF_Group_Contacts_Policy::label_restricts( $label ),
            'count'                => max( 0, $count ),
            'revision'             => (int) $label['revision'],
        ];
    }

    /**
     * Live records the caller can see, per label, in one grouped query.
     *
     * @param int[] $label_ids
     * @return array<int,int>
     */
    private function counts( IARF_Group_Contacts_Policy $policy, array $label_ids ): array {
        global $wpdb;
        $label_ids = array_values( array_filter( array_map( 'intval', $label_ids ) ) );
        if ( ! $label_ids ) return [];

        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $label_ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table names and intval() ids; visibility is the policy's own fragment.
        $rows = $wpdb->get_results( "SELECT lm.label_id, COUNT(*) AS total FROM {$map} lm INNER JOIN {$contacts} c ON c.id = lm.contact_id WHERE lm.label_id IN ( {$in} ) AND " . $policy->visible_where( 'c' ) . ' GROUP BY lm.label_id', ARRAY_A );

        $counts = [];
        foreach ( (array) $rows as $row ) {
            $counts[ (int) $row['label_id'] ] = (int) $row['total'];
        }
        return $counts;
    }

    /**
     * The label of this name, ignoring case, among those the caller can see.
     *
     * A name held only by labels out of the caller's sight is free to them:
     * refusing it would confirm that a hidden label exists and what it is
     * called. Managers may then see two labels of the same name.
     */
    private function label_id_by_name( IARF_Group_Contacts_Policy $policy, string $label ): int {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'labels' );
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM %i WHERE group_id = %d AND LOWER(label) = LOWER(%s) ORDER BY id ASC",
            $table,
            $policy->group_id(),
            $label
        ) ) );
        $visible = array_map( 'intval', $policy->visible_label_ids() );
        foreach ( $ids as $id ) {
            if ( in_array( $id, $visible, true ) ) return $id;
        }
        return 0;
    }

    /**
     * Refuse a change that would hide a record from its own lead.
     *
     * Runs inside the write transaction, with the caller's label cache already
     * dropped, so every policy built here reads the rules as they now stand.
     * Each lead is asked once, in one query, about every record they lead that
     * carries one of these labels.
     *
     * @param int[] $label_ids
     */
    private static function lead_failure( IARF_Group_Contacts_Policy $policy, int $group_id, array $label_ids ): ?WP_Error {
        global $wpdb;
        // The caller is told only of records they can see, judged by the
        // rules as they stand outside this transaction, which the refusal
        // rolls back. A copy keeps those rules.
        $caller = clone $policy;
        $policy->forget_labels();
        $label_ids = array_values( array_unique( array_filter( array_map( 'intval', $label_ids ) ) ) );
        if ( ! $label_ids ) return null;

        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $label_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of intval() label ids.
            "SELECT DISTINCT c.id, c.lead_user_id FROM %i lm INNER JOIN %i c ON c.id = lm.contact_id WHERE lm.label_id IN ( {$in} ) AND c.group_id = %d AND c.deleted_at IS NULL AND c.lead_user_id IS NOT NULL ORDER BY c.id ASC",
            $map,
            $contacts,
            $group_id
        ), ARRAY_A );
        if ( ! $rows ) return null;

        $by_lead = [];
        foreach ( $rows as $row ) $by_lead[ (int) $row['lead_user_id'] ][] = (int) $row['id'];

        $failing = [];
        foreach ( $by_lead as $lead_id => $contact_ids ) {
            $lead = IARF_Group_Contacts_Policy::for_user( $group_id, $lead_id, IARF_Group_Contacts_Request_Origin::APP );
            // A lead who has left the group sees nothing anyway and is reassigned in the app.
            if ( ! $lead->is_member() ) continue;
            $seen = array_fill_keys( $lead->would_view_contact_ids( $contact_ids ), true );
            foreach ( $contact_ids as $contact_id ) {
                if ( ! isset( $seen[ $contact_id ] ) ) $failing[] = $contact_id;
            }
        }
        if ( ! $failing ) return null;
        $failing = $caller->visible_contact_ids( $failing );
        sort( $failing );

        return IARF_Group_Contacts_Store::error(
            'contacts_lead_cannot_see',
            __( 'Some records with this label have a lead who would no longer see them. Choose other leads first.', 'iarf-network' ),
            400,
            [ 'contact_ids' => array_slice( $failing, 0, 20 ) ]
        );
    }

    /**
     * A rank of 0 to 4: whole numbers only, sent as a number or as digits.
     *
     * @param mixed $value
     */
    private static function clean_rank( $value ): int|WP_Error {
        $rank = -1;
        if ( is_int( $value ) ) $rank = $value;
        elseif ( is_string( $value ) && preg_match( '/^[0-9]$/', $value ) ) $rank = (int) $value;
        if ( $rank < 0 || $rank > IARF_Group_Contacts_Settings::MAX_RANK ) {
            return IARF_Group_Contacts_Store::invalid_param( 'rank', __( 'Give a level from 1 to 4, or 0 for an ordinary label.', 'iarf-network' ) );
        }
        return $rank;
    }

    /**
     * The rules every level obeys, checked against the group's other labels:
     * ranks are unique, and at most one level is a default for each kind.
     *
     * @param array<int,array<string,mixed>> $labels   The group's labels as stored.
     * @param int                            $label_id The label being changed; 0 for a new one.
     * @param array<string,int|string>       $new      Its values after the change.
     */
    private function level_rules( array $labels, int $label_id, array $new ): ?WP_Error {
        $rank = (int) $new['rank'];
        if ( $rank <= 0 ) return null;
        foreach ( $labels as $id => $other ) {
            if ( (int) $id === $label_id || (int) ( $other['rank'] ?? 0 ) <= 0 ) continue;
            if ( (int) $other['rank'] === $rank ) {
                return IARF_Group_Contacts_Store::error( 'contacts_rank_taken', __( 'Another label of this group already has this level.', 'iarf-network' ), 400, [ 'field' => 'rank' ] );
            }
            foreach ( [ 'default_person', 'default_organisation' ] as $flag ) {
                if ( ! empty( $new[ $flag ] ) && ! empty( $other[ $flag ] ) ) {
                    return IARF_Group_Contacts_Store::error( 'contacts_one_default_level', __( 'Only one level can be given to every new record of a kind.', 'iarf-network' ), 400, [ 'field' => $flag ] );
                }
            }
        }
        // A label that becomes a level must not give a record a second level.
        if ( $label_id > 0 && (int) ( $labels[ $label_id ]['rank'] ?? 0 ) <= 0 && self::shares_record_with_level( $label_id ) ) {
            return IARF_Group_Contacts_Policy::one_level_error();
        }
        return null;
    }

    /** Whether a record carries this label beside a level, the record's trash included. */
    private static function shares_record_with_level( int $label_id ): bool {
        global $wpdb;
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $labels = IARF_Group_Contacts_Schema::table( 'labels' );
        return null !== $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM %i lm INNER JOIN %i other ON other.contact_id = lm.contact_id INNER JOIN %i l ON l.id = other.label_id WHERE lm.label_id = %d AND other.label_id <> %d AND l.`rank` > 0 LIMIT 1",
            $map,
            $map,
            $labels,
            $label_id,
            $label_id
        ) );
    }

    /**
     * The fields of a change that take a label out of what external services
     * never see, judged on the whole label set before and after.
     *
     * @param array<int,array<string,mixed>> $before
     * @param array<int,array<string,mixed>> $after
     * @param string[]                       $fields The fields that moved.
     * @return string[]
     */
    private function released_fields( array $before, array $after, array $fields ): array {
        if ( ! $fields ) return [];
        $kept_after = array_fill_keys( IARF_Group_Contacts_Policy::kept_label_ids( $after ), true );
        foreach ( IARF_Group_Contacts_Policy::kept_label_ids( $before ) as $id ) {
            if ( isset( $after[ $id ] ) && ! isset( $kept_after[ $id ] ) ) return $fields;
        }
        return [];
    }

    /** Entries whose level this label was follow their record again. */
    private static function release_entry_levels( int $group_id, int $label_id ): bool {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            "UPDATE %i SET label_id = NULL WHERE group_id = %d AND label_id = %d",
            IARF_Group_Contacts_Schema::table( 'entries' ),
            $group_id,
            $label_id
        ) );
    }

    /** @param string[] $fields */
    private static function app_only_error( array $fields ): WP_Error {
        return IARF_Group_Contacts_Store::error(
            'contacts_setting_app_only',
            __( 'This can be changed in the app only, not by agents or connected apps.', 'iarf-network' ),
            403,
            [ 'fields' => array_values( $fields ) ]
        );
    }

    private static function flag( $value ): int {
        return in_array( $value, [ true, 1, '1', 'true' ], true ) ? 1 : 0;
    }

    private static function exists_error(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_label_exists', __( 'This group already has a label with that name.', 'iarf-network' ), 409 );
    }
}
