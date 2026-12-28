<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The records service: listing, reading and changing a group's contacts.
 *
 * Every query here carries the policy's WHERE clause and every single-record
 * decision asks the policy first, so a record the caller may not see behaves
 * like one that does not exist. Nothing in this file decides access.
 */
final class IARF_Group_Contacts_Records_Service {
    /** The code a write-through's trial answers when the whole edit would save. */
    private const TRIAL_PASSED = 'contacts_trial_passed';

    private const MAX_EMAILS       = 10;
    private const MAX_EMAIL_LENGTH = 190;
    private const MAX_NAME         = 255;
    private const MAX_SORT_NAME    = 190;
    private const MAX_AFFILIATIONS = 20;
    private const MAX_KNOWN_BY     = 20;
    private const MAX_LANGUAGES    = 10;
    private const MAX_PER_PAGE     = 100;
    private const MAX_SEARCH       = 100;
    private const MAX_PARENT_DEPTH = 20;
    private const PURGE_BATCH      = 200;

    /** Free text columns and the length each one allows. */
    private const TEXT_LIMITS = [
        'contact_guidance' => 2000,
        'notes'            => 20000,
        'sources'          => 2000,
        'next_step'        => 1000,
    ];

    /** One-line columns and the length each one allows. */
    private const LINE_LIMITS = [
        'location' => 190,
        'country'  => 100,
    ];

    /** The request keys a record accepts. */
    public const FIELDS = [
        'kind', 'display_name', 'sort_name', 'stage', 'parent_id', 'location', 'country',
        'website', 'emails', 'phones', 'web_profiles', 'languages', 'contact_guidance',
        'notes', 'sources', 'verified_month', 'next_step', 'next_step_due', 'known_by',
        'lead_user_id', 'labels', 'affiliations', 'new_organisation', 'restrictions',
    ];

    // --- Reading ---------------------------------------------------------

    /**
     * The group's people and organisations, filtered, sorted and paged.
     *
     * @param array<string,mixed> $filters kind, stage, label, lead, language, due,
     *                                      trash, search, sort, page, per_page.
     * @return array{items:array,total:int,page:int,per_page:int,has_more:bool,people:array}|WP_Error
     */
    public function list( IARF_Group_Contacts_Policy $policy, array $filters ): array|WP_Error {
        global $wpdb;
        if ( ! $policy->can_view() ) return IARF_Group_Contacts_Store::forbidden();
        $trash = ! empty( $filters['trash'] );
        if ( $trash && ! $policy->can_manage() ) return IARF_Group_Contacts_Store::forbidden();

        $page = $this->filter_int( $filters, 'page', 1, PHP_INT_MAX, 1 );
        $per_page = $this->filter_int( $filters, 'per_page', 1, self::MAX_PER_PAGE, 50 );

        $clauses = [ $policy->visible_where( 'c', $trash ) ];
        $args = [];

        $kind = $this->filter_string( $filters, 'kind' );
        if ( null !== $kind ) {
            if ( ! in_array( $kind, IARF_Group_Contacts_Settings::KINDS, true ) ) {
                return IARF_Group_Contacts_Store::invalid( 'kind', __( 'Choose a person or an organisation.', 'iarf-network' ) );
            }
            $clauses[] = 'c.kind = %s';
            $args[] = $kind;
        }

        $stage = $this->filter_string( $filters, 'stage' );
        if ( null !== $stage ) {
            if ( ! in_array( $stage, IARF_Group_Contacts_Settings::STAGES, true ) ) {
                return IARF_Group_Contacts_Store::invalid( 'stage', __( 'Choose one of the stages.', 'iarf-network' ) );
            }
            $clauses[] = 'c.stage = %s';
            $args[] = $stage;
        }

        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $label = isset( $filters['label'] ) ? (int) $filters['label'] : 0;
        if ( $label > 0 ) {
            // A label the caller may not see answers like one that does not exist.
            if ( ! in_array( $label, $policy->visible_label_ids(), true ) ) {
                return $this->empty_page( $page, $per_page );
            }
            $clauses[] = "EXISTS ( SELECT 1 FROM {$map} lm WHERE lm.contact_id = c.id AND lm.label_id = %d )";
            $args[] = $label;
        }

        $lead = isset( $filters['lead'] ) ? (int) $filters['lead'] : 0;
        if ( $lead > 0 ) {
            $clauses[] = 'c.lead_user_id = %d';
            $args[] = $lead;
        }

        $language = $this->filter_string( $filters, 'language' );
        if ( null !== $language ) {
            [ $unless_sql, $unless_value ] = IARF_Group_Contacts_Mirror_Rules::unless_departed_owning( 'c', 'languages' );
            $clauses[] = "c.languages LIKE %s ESCAPE '!' AND {$unless_sql}";
            $args[] = IARF_Group_Contacts_Store::like( '"' . $language . '"' );
            $args[] = $unless_value;
        }

        if ( ! empty( $filters['due'] ) ) {
            $clauses[] = 'c.next_step_due IS NOT NULL AND c.next_step_due <= %s';
            $args[] = IARF_Group_Contacts_Store::today();
        }

        $search = $this->search_term( $filters );
        if ( null !== $search ) {
            $search_sql = $this->search_where( $policy, $search, $search_args );
            $clauses[] = $search_sql;
            $args = array_merge( $args, $search_args );
        }

        $where = implode( ' AND ', $clauses );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );

        $count_sql = "SELECT COUNT(*) FROM %i c WHERE {$where}";
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $count_sql holds a bound table name and the where clause; prepared() runs it through prepare().
        $total = (int) $wpdb->get_var( $this->prepared( $count_sql, array_merge( [ $contacts ], $args ) ) );
        if ( $total <= 0 ) return $this->empty_page( $page, $per_page );

        $order = $this->order_by( $this->filter_string( $filters, 'sort' ) );
        $select = "SELECT c.id, c.kind, c.display_name, c.sort_name, c.stage, c.lead_user_id, c.next_step_due, c.view_restricted, c.updated_at, c.deleted_at FROM %i c WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d";
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- $select holds a bound table name, the where clause and the fixed sort clause; prepared() runs it through prepare().
        $rows = $wpdb->get_results( $this->prepared( $select, array_merge( [ $contacts ], $args, [ $per_page, ( $page - 1 ) * $per_page ] ) ), ARRAY_A );
        if ( ! is_array( $rows ) ) return IARF_Group_Contacts_Store::storage_error();

        $items = $this->summaries( $policy, $rows );
        $lead_ids = [];
        foreach ( $items as $item ) {
            if ( null !== $item['lead_user_id'] ) $lead_ids[] = $item['lead_user_id'];
        }

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'has_more' => $page * $per_page < $total,
            'people'   => IARF_Group_Contacts_Store::people( $policy->group_id(), $lead_ids ),
        ];
    }

    /** One record, for someone who may see it; managers may also open the trash. */
    public function get( IARF_Group_Contacts_Policy $policy, int $contact_id ): array|WP_Error {
        if ( $contact_id <= 0 ) return IARF_Group_Contacts_Store::not_found();
        if ( ! $policy->can_view_contact( $contact_id ) && ! $policy->can_view_contact( $contact_id, true ) ) {
            return IARF_Group_Contacts_Store::not_found();
        }
        return $this->record( $policy, $contact_id );
    }

    // --- Writing ---------------------------------------------------------

    /**
     * A new person or organisation, with its addresses, labels, affiliations and restrictions.
     *
     * @param array<string,mixed> $input
     * @return array{id:int,revision:int,visible:bool,record:array|null,notice:string|null,organisation_id?:int}|WP_Error
     */
    public function create( IARF_Group_Contacts_Policy $policy, array $input ): array|WP_Error {
        global $wpdb;
        if ( ! $policy->can_edit() ) return IARF_Group_Contacts_Store::forbidden();
        $group = $policy->group_id();

        $data = $this->clean_input( $policy, $input, true );
        if ( is_wp_error( $data ) ) return $data;

        $refused = $this->refused_addresses( $policy, $data['emails'] );
        if ( $refused ) {
            // Logged before the transaction: the refusal must survive the rollback.
            IARF_Group_Contacts_Store::log_change( $group, 'contact', null, 'address_refused', [], $policy->user_id(), $policy->via() );
            return IARF_Group_Contacts_Store::address_unavailable();
        }

        if ( null !== $data['labels'] ) {
            // The policy decides which labels may be applied, restricting ones included.
            $change = $policy->check_label_change( [], $data['labels'] );
            if ( is_wp_error( $change ) ) return $change;
            $data['labels'] = $change['add'];
        }

        $parent_id = $data['columns']['parent_id'] ?? null;
        if ( null !== $parent_id ) {
            if ( 'organisation' !== $data['kind'] ) {
                return IARF_Group_Contacts_Store::invalid( 'parent_id', __( 'Only organisations can sit under another organisation.', 'iarf-network' ) );
            }
            if ( ! $this->visible_of_kind( $policy, [ (int) $parent_id ], 'organisation' ) ) {
                return IARF_Group_Contacts_Store::reference_unknown( 'parent_id' );
            }
        }

        $outcome = IARF_Group_Contacts_Store::transaction( function () use ( $policy, $data, $group ) {
            global $wpdb;
            $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
            $now = IARF_Group_Contacts_Store::now();
            $user = $policy->user_id();
            $kind = $data['kind'];

            $row = [ 'group_id' => $group, 'kind' => $kind, 'revision' => 1, 'created_by' => $user, 'updated_by' => $user, 'created_at' => $now, 'updated_at' => $now, 'view_restricted' => 0, 'edit_restricted' => 0 ] + $data['columns'];
            if ( false === $wpdb->insert( $contacts, $row ) ) return IARF_Group_Contacts_Store::storage_error();
            $id = (int) $wpdb->insert_id;
            if ( $id <= 0 ) return IARF_Group_Contacts_Store::storage_error();

            // Labels: the requested ones, every default for this kind, and
            // nothing else; of a requested level and the default one, the higher.
            $label_ids = $this->one_level( $policy, array_merge( $data['labels'] ?? [], $policy->default_label_ids( $kind ) ) );
            if ( ! $this->write_labels( $id, $label_ids ) ) return IARF_Group_Contacts_Store::storage_error();

            if ( ! $this->write_emails( $id, $group, $data['emails'] ) ) return IARF_Group_Contacts_Store::storage_error();

            $organisation_id = null;
            if ( null !== $data['new_organisation'] ) {
                $organisation = $this->insert_organisation( $policy, $data['new_organisation']['display_name'] );
                if ( is_wp_error( $organisation ) ) return $organisation;
                $organisation_id = $organisation;
                $item = [ 'other' => $organisation_id, 'role_title' => '', 'is_current' => true, 'note' => '' ];
                if ( ! $this->insert_affiliation( $policy, $id, $kind, $item ) ) return IARF_Group_Contacts_Store::reference_unknown( 'new_organisation' );
            }

            if ( ! empty( $data['affiliations'] ) ) {
                $failed = $this->insert_affiliations( $policy, $id, $kind, $data['affiliations'] );
                if ( is_wp_error( $failed ) ) return $failed;
            }

            $restriction = $this->apply_restrictions( $policy, $id, true, $data['restrictions'] );
            if ( is_wp_error( $restriction ) ) return $restriction;
            if ( $restriction['columns'] ) {
                $updated = $wpdb->update( $contacts, $restriction['columns'], [ 'id' => $id ] );
                if ( false === $updated ) return IARF_Group_Contacts_Store::storage_error();
            }

            $policy->forget_labels();
            $lead = $data['columns']['lead_user_id'] ?? null;
            if ( null !== $lead && ! IARF_Group_Contacts_Policy::for_user( $group, (int) $lead, 'app' )->would_view_contact( $id ) ) {
                return IARF_Group_Contacts_Store::error(
                    'contacts_lead_cannot_see',
                    __( 'The lead would not be able to see this record. Choose another lead, or change the restriction.', 'iarf-network' ),
                    400,
                    [ 'field' => 'lead_user_id' ]
                );
            }

            $fields = array_keys( $data['given'] );
            IARF_Group_Contacts_Store::log_change( $group, 'contact', $id, 'create', $fields, $user, $policy->via() );
            return [ 'id' => $id, 'organisation_id' => $organisation_id ];
        } );
        if ( is_wp_error( $outcome ) ) return $outcome;

        $id = (int) $outcome['id'];
        $policy->forget_labels();
        $visible = $policy->can_view_contact( $id );
        $response = [
            'id'       => $id,
            'revision' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT revision FROM %i WHERE id = %d', IARF_Group_Contacts_Schema::table( 'contacts' ), $id ) ),
            'visible'  => $visible,
            'record'   => $visible ? $this->record( $policy, $id ) : null,
            'notice'   => $visible ? null : __( 'Saved. This group restricts new records, so you will not see this one until a manager has reviewed it.', 'iarf-network' ),
        ];
        if ( is_wp_error( $response['record'] ) ) return $response['record'];

        if ( null !== $outcome['organisation_id'] ) {
            // The response names the new organisation only when the caller may see it.
            if ( $policy->can_view_contact( (int) $outcome['organisation_id'] ) ) {
                $response['organisation_id'] = (int) $outcome['organisation_id'];
            }
        }
        return $response;
    }

    /**
     * Change the keys that are present, and only those.
     *
     * @param array<string,mixed> $changes
     */
    public function update( IARF_Group_Contacts_Policy $policy, int $contact_id, int $expected_revision, array $changes ): array|WP_Error {
        global $wpdb;
        $group = $policy->group_id();
        if ( $contact_id <= 0 ) return IARF_Group_Contacts_Store::not_found();
        if ( ! $policy->can_edit_contact( $contact_id ) ) {
            return $policy->can_view_contact( $contact_id ) ? IARF_Group_Contacts_Store::forbidden() : IARF_Group_Contacts_Store::not_found();
        }

        $before = $this->contact_row( $contact_id, $group );
        if ( null === $before ) return IARF_Group_Contacts_Store::not_found();

        // What the official records own stays as they say, unless this
        // person may write it through to them: then every such field of the
        // edit goes to the source first (write_through()).
        $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );
        $through = IARF_Group_Contacts_Mirror_Rules::refused_fields( $link, $changes );
        if ( $through ) {
            $refused = array_values( array_diff( $through, $policy->official_writable_fields( $link ) ) );
            if ( $refused ) return IARF_Group_Contacts_Mirror_Rules::field_refusal( $refused );
        }

        $data = $this->clean_input( $policy, $changes, false, IARF_Group_Contacts_Store::decode_list( $before['known_by'] ) );
        if ( is_wp_error( $data ) ) return $data;

        if ( ! $data['given'] ) {
            // Nothing was sent to change: no new revision and nothing in the log.
            if ( $expected_revision !== (int) $before['revision'] ) {
                return IARF_Group_Contacts_Store::conflict( (int) $before['revision'] );
            }
            return $this->get( $policy, $contact_id );
        }

        $emails = $data['emails'] ?? null;
        if ( null !== $emails ) {
            // A linked record keeps no more addresses than its source does.
            if ( null !== $link && IARF_Group_Contacts_Mirror_Rules::is_linked( $link ) && count( $emails ) > IARF_Group_Contacts_Provider_Calls::MAX_EMAILS ) {
                $provider = IARF_Group_Contacts_Providers::get( (string) $link['provider'] );
                if ( null !== $provider ) return IARF_Group_Contacts_Official_Records_Service::too_many_addresses( $provider );
            }
            $own = $this->own_emails( $contact_id );
            $refused = $this->refused_addresses( $policy, $emails, $own );
            if ( $refused ) {
                IARF_Group_Contacts_Store::log_change( $group, 'contact', null, 'address_refused', [], $policy->user_id(), $policy->via() );
                return IARF_Group_Contacts_Store::address_unavailable();
            }
        }

        if ( $through && null !== $link ) return $this->write_through( $policy, $contact_id, $expected_revision, $changes, $data, $link );

        $outcome = IARF_Group_Contacts_Store::transaction( fn() => $this->save_update( $policy, $contact_id, $expected_revision, $changes, $data, null ) );
        if ( is_wp_error( $outcome ) ) return $outcome;

        $policy->forget_labels();
        return $this->get( $policy, (int) $outcome );
    }

    /**
     * The update's writes, in the caller's transaction. With $written, the
     * owned fields of $data are the source's answer to a write through, and
     * the link learns that answer in the same transaction.
     *
     * @param array<string,mixed>      $changes
     * @param array<string,mixed>      $data    As clean_input() gives it.
     * @param array<string,mixed>|null $written writer, link, record and sent (the fields sent);
     *                                          or trial, for the try before the source is written.
     * @return int|WP_Error The record's id.
     */
    private function save_update( IARF_Group_Contacts_Policy $policy, int $contact_id, int $expected_revision, array $changes, array $data, ?array $written ) {
        global $wpdb;
        $group = $policy->group_id();
        $emails = $data['emails'] ?? null;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $now = IARF_Group_Contacts_Store::now();
        $user = $policy->user_id();

        // Inside the transaction the record is checked again: one that became
        // hidden answers 404, never a conflict with its revision.
        if ( ! $policy->can_edit_contact( $contact_id ) ) {
            return $policy->can_view_contact( $contact_id ) ? IARF_Group_Contacts_Store::forbidden() : IARF_Group_Contacts_Store::not_found();
        }
        $current = $this->contact_row( $contact_id, $group );
        if ( null === $current ) return IARF_Group_Contacts_Store::not_found();
        // A reconcile may have linked it in the meantime. A write through
        // holds the reconcile lock, so its link is the one it wrote to.
        $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );
        $refused = IARF_Group_Contacts_Mirror_Rules::refused_fields( $link, $changes );
        if ( null !== $written ) $refused = array_values( array_diff( $refused, $policy->official_writable_fields( $link ) ) );
        if ( $refused ) return IARF_Group_Contacts_Mirror_Rules::field_refusal( $refused );

        // Labels first: hidden ones on the record stay whatever is sent.
        $restriction_fields = [];
        $label_actions = [];
        if ( null !== $data['labels'] ) {
            $current_labels = $this->label_ids( $contact_id );
            $change = $policy->check_label_change( $current_labels, $data['labels'] );
            if ( is_wp_error( $change ) ) return $change;
            if ( $change['add'] || $change['remove'] ) {
                if ( ! $this->write_labels( $contact_id, $change['add'] ) ) return IARF_Group_Contacts_Store::storage_error();
                if ( $change['remove'] ) {
                    $in = implode( ',', array_map( 'intval', $change['remove'] ) );
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name, intval() record id and a list of intval() label ids.
                    if ( false === $wpdb->query( 'DELETE FROM ' . IARF_Group_Contacts_Schema::table( 'label_map' ) . ' WHERE contact_id = ' . (int) $contact_id . " AND label_id IN ( {$in} )" ) ) {
                        return IARF_Group_Contacts_Store::storage_error();
                    }
                }
                $labels = $policy->labels();
                $raised_to = 0;
                foreach ( $change['add'] as $label_id ) $raised_to = max( $raised_to, (int) ( $labels[ $label_id ]['rank'] ?? 0 ) );
                foreach ( array_merge( $change['add'], $change['remove'] ) as $label_id ) {
                    if ( isset( $labels[ $label_id ] ) && IARF_Group_Contacts_Policy::label_restricts( $labels[ $label_id ] ) ) {
                        $rank = (int) ( $labels[ $label_id ]['rank'] ?? 0 );
                        // Leaving a level for a higher one raises the record.
                        $raised = $rank > 0 && $raised_to > $rank;
                        $label_actions[] = in_array( $label_id, $change['add'], true ) || $raised ? 'restrict' : 'loosen';
                        $restriction_fields['labels'] = true;
                    }
                }
                $policy->forget_labels();
            }
        }

        // Restrictions, then the parent, then the affiliations.
        $restriction = $this->apply_restrictions( $policy, $contact_id, false, $data['restrictions'] );
        if ( is_wp_error( $restriction ) ) return $restriction;
        $columns = $data['columns'];
        foreach ( $restriction['columns'] as $column => $value ) {
            $columns[ $column ] = $value;
            $restriction_fields[ 'view' === substr( $column, 0, 4 ) ? 'view_audience' : 'edit_audience' ] = true;
        }

        if ( array_key_exists( 'parent_id', $data['columns'] ) ) {
            $parent = $this->resolve_parent( $policy, $contact_id, $current, $data['columns']['parent_id'] );
            if ( is_wp_error( $parent ) ) return $parent;
            if ( $parent['change'] ) $columns['parent_id'] = $parent['value'];
            else unset( $columns['parent_id'] );
        }

        if ( null !== $data['affiliations'] ) {
            $failed = $this->replace_affiliations( $policy, $contact_id, (string) $current['kind'], $data['affiliations'] );
            if ( is_wp_error( $failed ) ) return $failed;
        }

        if ( null !== $emails ) {
            if ( false === $wpdb->delete( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $contact_id ] ) ) return IARF_Group_Contacts_Store::storage_error();
            if ( ! $this->write_emails( $contact_id, $group, $emails ) ) return IARF_Group_Contacts_Store::storage_error();
        }

        if ( isset( $columns['sort_name'] ) && '' === $columns['sort_name'] ) {
            $columns['sort_name'] = self::sort_name_for( (string) ( $columns['display_name'] ?? $current['display_name'] ) );
        }

        $assignments = [ 'revision = revision + 1', 'updated_by = %d', 'updated_at = %s' ];
        $args = [ $user, $now ];
        foreach ( $columns as $column => $value ) {
            // A nullable column must become SQL NULL: %d would turn it into
            // zero and %s into an empty string.
            if ( null === $value && in_array( $column, [ 'lead_user_id', 'parent_id', 'next_step_due' ], true ) ) {
                $assignments[] = $column . ' = NULL';
            } elseif ( in_array( $column, [ 'lead_user_id', 'parent_id', 'view_restricted', 'edit_restricted' ], true ) ) {
                $assignments[] = $column . ' = %d';
                $args[] = (int) $value;
            } else {
                $assignments[] = $column . ' = %s';
                $args[] = $value;
            }
        }
        $args[] = $contact_id;
        $args[] = $expected_revision;
        $sql = "UPDATE %i SET " . implode( ', ', $assignments ) . ' WHERE id = %d AND revision = %d';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The record update: $sql is fixed SQL with a bound table name and placeholders; prepared() runs it through prepare().
        $updated = $wpdb->query( $this->prepared( $sql, array_merge( [ $contacts ], $args ) ) );
        if ( 1 !== $updated ) {
            $revision = $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $contacts, $contact_id, $group ) );
            if ( null === $revision ) return IARF_Group_Contacts_Store::not_found();
            return IARF_Group_Contacts_Store::conflict( (int) $revision );
        }

        $policy->forget_labels();
        if ( ! $policy->is_manager() && ! $policy->can_view_contact( $contact_id ) ) {
            return IARF_Group_Contacts_Store::error( 'contacts_restriction_excludes_you', __( 'You can only add a restriction that still includes you.', 'iarf-network' ), 403 );
        }

        // A newly chosen lead, and a lead who is still a member, must keep
        // seeing the record. A lead who has left shows as a former member
        // until someone reassigns the record, and blocks no other edit.
        $lead_changed = array_key_exists( 'lead_user_id', $columns );
        $lead = $lead_changed ? $columns['lead_user_id'] : $current['lead_user_id'];
        $lead_policy = null !== $lead && '' !== (string) $lead ? IARF_Group_Contacts_Policy::for_user( $group, (int) $lead, 'app' ) : null;
        if ( null !== $lead_policy && ( $lead_changed || $lead_policy->is_member() ) && ! $lead_policy->would_view_contact( $contact_id ) ) {
            return IARF_Group_Contacts_Store::error(
                'contacts_lead_cannot_see',
                __( 'The lead would not be able to see this record. Choose another lead, or change the restriction.', 'iarf-network' ),
                400,
                [ 'field' => 'lead_user_id' ]
            );
        }

        if ( isset( $written['writer'] ) && ! $written['writer']->written_through( (int) $written['link']['id'], $written['record'] ) ) {
            return IARF_Group_Contacts_Store::storage_error();
        }

        IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, 'update', array_keys( $data['given'] ), $user, $policy->via() );
        if ( isset( $written['sent'] ) ) {
            IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, 'written_through', $written['sent'], $user, $policy->via() );
        }
        if ( $restriction_fields ) {
            $action = in_array( 'loosen', $label_actions, true ) || ! empty( $restriction['actions']['loosen'] ) ? 'loosen' : 'restrict';
            IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, $action, array_keys( $restriction_fields ), $user, $policy->via() );
        }
        return $contact_id;
    }

    /**
     * An edit of a linked record that changes fields its source owns, by a
     * steward or site administrator, in the app or through an agent the site
     * and the group allow: under the group's reconcile lock, the record is
     * read from the source (the values before), then the source is written,
     * outside any transaction, guarded by the revisions both sides last saw,
     * and the change goes into the history of writes to official records;
     * then the record is saved with the source's answer for every owned
     * field and the edit for the group's own, in one revision step. If the
     * source cannot be read or refuses, nothing is saved. If the record
     * changed in the group meanwhile, the source's change stands and is
     * applied as the reconcile would apply it, and the editor gets a
     * conflict.
     *
     * @param array<string,mixed> $changes
     * @param array<string,mixed> $data    As clean_input() gives it.
     * @param array<string,mixed> $seen    The link as the edit was checked against it.
     */
    private function write_through( IARF_Group_Contacts_Policy $policy, int $contact_id, int $expected_revision, array $changes, array $data, array $seen ): array|WP_Error {
        $group = $policy->group_id();
        if ( ! IARF_Group_Contacts_Reconcile::lock( $group, IARF_Group_Contacts_Official_Service::LOCK_WAIT ) ) return IARF_Group_Contacts_Official_Service::busy();
        try {
            $outcome = $this->write_through_locked( $policy, $contact_id, $expected_revision, $changes, $data, $seen );
        } finally {
            IARF_Group_Contacts_Reconcile::unlock( $group );
        }
        if ( is_wp_error( $outcome ) ) return $outcome;
        $policy->forget_labels();
        return $this->get( $policy, $outcome );
    }

    /**
     * @param array<string,mixed> $changes
     * @param array<string,mixed> $data
     * @param array<string,mixed> $seen
     */
    private function write_through_locked( IARF_Group_Contacts_Policy $policy, int $contact_id, int $expected_revision, array $changes, array $data, array $seen ): int|WP_Error {
        $group = $policy->group_id();
        $current = $this->contact_row( $contact_id, $group );
        if ( null === $current ) return IARF_Group_Contacts_Store::not_found();
        $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );
        $same = null !== $link && IARF_Group_Contacts_Mirror_Rules::is_linked( $link )
            && $link['provider'] === $seen['provider'] && $link['external_type'] === $seen['external_type'] && $link['external_id'] === $seen['external_id'];
        if ( ! $same || (int) $current['revision'] !== $expected_revision ) return IARF_Group_Contacts_Store::conflict( (int) $current['revision'] );
        $writable = $policy->official_writable_fields( $link );
        $through = IARF_Group_Contacts_Mirror_Rules::refused_fields( $link, $changes );
        $refused = array_values( array_diff( $through, $writable ) );
        if ( $refused ) return IARF_Group_Contacts_Mirror_Rules::field_refusal( $refused );
        $provider = IARF_Group_Contacts_Providers::get( (string) $link['provider'] );
        $actor = $policy->steward_actor();
        if ( null === $provider || null === $actor ) return IARF_Group_Contacts_Mirror_Rules::field_refusal( $through );

        // The whole edit is tried first and rolled back, so that the group's
        // own checks (labels, restrictions, the lead) never refuse an edit
        // whose official details the source has already saved.
        $trial = IARF_Group_Contacts_Store::transaction( function () use ( $policy, $contact_id, $expected_revision, $changes, $data ) {
            $saved = $this->save_update( $policy, $contact_id, $expected_revision, $changes, $data, [ 'trial' => true ] );
            return is_wp_error( $saved ) ? $saved : new WP_Error( self::TRIAL_PASSED );
        } );
        $policy->forget_labels();
        if ( self::TRIAL_PASSED !== $trial->get_error_code() ) return $trial;

        $ref = [ 'type' => (string) $link['external_type'], 'id' => (string) $link['external_id'] ];
        $sent = self::provider_fields( $data, $through );
        $writer = new IARF_Group_Contacts_Mirror_Writer( $group, (string) $link['provider'] );
        // No write without the values it replaces: the record as the source
        // holds it now. One the group has not seen yet is a conflict, as the
        // source would answer it.
        $before = self::source_record( $provider, $ref );
        if ( is_wp_error( $before ) ) return $before;
        if ( (int) $before['revision'] !== (int) $link['external_revision'] ) return $this->source_changed( $writer, $before, $link, $provider, $contact_id, $group );
        // A steward never writes a member's or an individual's record, as the
        // source holds it now, whatever the group's copy still says. The link
        // learns it at once, so the record stops offering those fields.
        if ( 'steward' === $policy->steward_role() && false !== $before['admin_only'] ) {
            IARF_Group_Contacts_Official_Store::set_link_admin_only( (int) $link['id'], is_bool( $before['admin_only'] ) ? $before['admin_only'] : null );
            return IARF_Group_Contacts_Mirror_Rules::field_refusal( $through );
        }

        $record = IARF_Group_Contacts_Provider_Calls::update( $provider, $ref, $sent, (int) $link['external_revision'], $actor );
        if ( is_wp_error( $record ) ) {
            if ( 'provider_conflict' !== $record->get_error_code() ) {
                return IARF_Group_Contacts_Official_Records_Service::write_refusal( $record, $provider, $group, (string) $link['provider'], $actor );
            }
            // The source changed since the editor read it: the record takes
            // the source's values now, and the editor checks them again.
            $fresh = self::source_record( $provider, $ref );
            if ( is_wp_error( $fresh ) ) return $fresh;
            return $this->source_changed( $writer, $fresh, $link, $provider, $contact_id, $group );
        }
        // A write that changed nothing in the source leaves no history.
        if ( (int) $record['revision'] !== (int) $before['revision'] ) {
            IARF_Group_Contacts_Official_History::record_or_log( [
                'group_id'        => $group,
                'contact_id'      => $contact_id,
                'provider'        => (string) $link['provider'],
                'type'            => $ref['type'],
                'external_id'     => $ref['id'],
                'display_name'    => (string) $record['fields']['display_name'],
                'before'          => IARF_Group_Contacts_Official_History::values_of( $before['fields'], array_keys( $sent ) ),
                'after'           => IARF_Group_Contacts_Official_History::values_of( $record['fields'], array_keys( $sent ) ),
                'revision_before' => (int) $before['revision'],
                'revision_after'  => (int) $record['revision'],
                'user_id'         => $policy->user_id(),
                'role'            => (string) $policy->steward_role(),
                'via'             => $policy->via(),
            ] );
        }

        $official = $this->with_official_values( $data, $record, $current );
        $written = [ 'writer' => $writer, 'link' => $link, 'record' => $record, 'sent' => array_keys( $sent ) ];
        $saved = IARF_Group_Contacts_Store::transaction( fn() => $this->save_update( $policy, $contact_id, $expected_revision, $changes, $official, $written ) );
        if ( ! is_wp_error( $saved ) ) return (int) $saved;

        // The source's change stands whatever stopped the save: the record
        // takes it as the reconcile would, and the editor's own fields wait.
        $applied = $writer->apply( $record, IARF_Group_Contacts_Mirror_Writer::item_of( $link ), $link );
        if ( is_wp_error( $applied ) ) return $applied;
        if ( 'contacts_conflict' === $saved->get_error_code() ) return IARF_Group_Contacts_Store::conflict( $this->revision_of( $contact_id, $group ) );
        return $saved;
    }

    /**
     * The record as the source holds it now, read as the reconcile reads it:
     * unavailable when the source cannot answer, not found when it answers
     * without the record.
     *
     * @param array{type:string,id:string} $ref
     * @return array<string,mixed>|WP_Error
     */
    private static function source_record( IARF_Group_Contacts_Provider $provider, array $ref ): array|WP_Error {
        return IARF_Group_Contacts_Official_Records_Service::read_record( $provider, $ref, IARF_Group_Contacts_Reconcile::SYSTEM_ACTOR );
    }

    /**
     * The source holds a revision the group has not seen: the record takes
     * the source's values, as the reconcile would apply them, and the editor
     * gets a conflict to check them again.
     *
     * @param array<string,mixed> $fresh The record as the source holds it now.
     * @param array<string,mixed> $link
     */
    private function source_changed( IARF_Group_Contacts_Mirror_Writer $writer, array $fresh, array $link, IARF_Group_Contacts_Provider $provider, int $contact_id, int $group ): WP_Error {
        $applied = $writer->apply( $fresh, IARF_Group_Contacts_Mirror_Writer::item_of( $link ), $link );
        if ( is_wp_error( $applied ) ) return $applied;
        return IARF_Group_Contacts_Store::error(
            'contacts_official_conflict',
            /* translators: %s: the name of the source of official records, such as "Example records". */
            sprintf( __( 'This record changed in %s since you opened it. Its details are up to date now: check them and try again.', 'iarf-network' ), IARF_Group_Contacts_Official_Records_Service::source_name( $provider ) ),
            409,
            [ 'current_revision' => $this->revision_of( $contact_id, $group ) ]
        );
    }

    /**
     * The owned fields of an edit as the source takes them (contract 3d,
     * section 2): addresses as a list, primary first.
     *
     * @param array<string,mixed> $data   As clean_input() gives it.
     * @param list<string>        $fields
     * @return array<string,mixed>
     */
    private static function provider_fields( array $data, array $fields ): array {
        $sent = [];
        foreach ( $fields as $field ) {
            if ( ! in_array( $field, IARF_Group_Contacts_Provider_Calls::WRITE_KEYS, true ) ) continue;
            if ( 'emails' === $field ) {
                $primary = $others = [];
                foreach ( (array) ( $data['emails'] ?? [] ) as $email ) {
                    if ( empty( $email['is_primary'] ) ) $others[] = (string) $email['email'];
                    else $primary[] = (string) $email['email'];
                }
                $sent['emails'] = array_merge( $primary, $others );
            } elseif ( in_array( $field, [ 'phones', 'web_profiles', 'languages' ], true ) ) {
                $sent[ $field ] = array_values( IARF_Group_Contacts_Store::decode_list( $data['columns'][ $field ] ?? '[]' ) );
            } else {
                $sent[ $field ] = (string) ( $data['columns'][ $field ] ?? '' );
            }
        }
        return $sent;
    }

    /**
     * The edit with every field the source owns taken from its answer:
     * addresses in its order, each with the label the edit gave it, else the
     * one the record had; the sort name following a changed name as the
     * reconcile makes it follow.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed> $record  As IARF_Group_Contacts_Provider_Calls gives it.
     * @param array<string,mixed> $current The record's row.
     * @return array<string,mixed>
     */
    private function with_official_values( array $data, array $record, array $current ): array {
        $fields = $record['fields'];
        $columns = $data['columns'];
        $name = (string) $fields['display_name'];
        $columns['display_name'] = $name;
        if ( ! array_key_exists( 'sort_name', $columns ) && $name !== (string) $current['display_name'] ) {
            $sort = (string) $current['sort_name'];
            if ( '' === $sort || self::sort_name_for( (string) $current['display_name'] ) === $sort ) $columns['sort_name'] = self::sort_name_for( $name );
        }
        $columns['phones'] = (string) wp_json_encode( IARF_Group_Contacts_Mirror_Writer::phones( $fields['phones'] ) );
        $columns['web_profiles'] = (string) wp_json_encode( IARF_Group_Contacts_Mirror_Writer::profiles( $fields['web_profiles'] ) );
        foreach ( [ 'website', 'country', 'verified_month' ] as $column ) $columns[ $column ] = (string) $fields[ $column ];
        if ( null !== $fields['languages'] ) $columns['languages'] = (string) wp_json_encode( IARF_Group_Contacts_Mirror_Writer::languages( $fields['languages'] ) );

        $labels = [];
        foreach ( (array) ( $data['emails'] ?? [] ) as $email ) $labels[ (string) $email['email'] ] = (string) $email['label'];
        foreach ( $this->email_labels( (int) $current['id'] ) as $email => $label ) {
            if ( ! isset( $labels[ $email ] ) ) $labels[ $email ] = $label;
        }
        $emails = [];
        foreach ( array_values( $fields['emails'] ) as $position => $email ) {
            $emails[] = [ 'email' => (string) $email, 'label' => $labels[ $email ] ?? '', 'is_primary' => 0 === $position ];
        }
        $data['columns'] = $columns;
        $data['emails'] = $emails;
        return $data;
    }

    /** @return array<string,string> The record's addresses, lower-cased, with their labels. */
    private function email_labels( int $contact_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT email, label FROM %i WHERE contact_id = %d ORDER BY is_primary DESC, id ASC', IARF_Group_Contacts_Schema::table( 'emails' ), $contact_id ), ARRAY_A );
        $labels = [];
        foreach ( (array) $rows as $row ) {
            $email = strtolower( (string) $row['email'] );
            if ( ! isset( $labels[ $email ] ) ) $labels[ $email ] = (string) $row['label'];
        }
        return $labels;
    }

    private function revision_of( int $contact_id, int $group ): int {
        $row = $this->contact_row( $contact_id, $group );
        return null === $row ? 0 : (int) $row['revision'];
    }

    /**
     * Move a record to the trash, or purge it when someone asked not to be recorded.
     *
     * @return array{id:int,deleted:bool,revision?:int,purged?:bool}|WP_Error
     */
    public function delete( IARF_Group_Contacts_Policy $policy, int $contact_id, int $expected_revision, bool $never_record_again = false, bool $permanent = false ): array|WP_Error {
        $group = $policy->group_id();
        if ( $contact_id <= 0 ) return IARF_Group_Contacts_Store::not_found();
        if ( ! $policy->can_edit_contact( $contact_id ) ) {
            return $policy->can_view_contact( $contact_id ) ? IARF_Group_Contacts_Store::forbidden() : IARF_Group_Contacts_Store::not_found();
        }
        // A record shared from official records leaves only when they stop sharing it.
        $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );
        if ( IARF_Group_Contacts_Mirror_Rules::is_linked( $link ) ) return IARF_Group_Contacts_Mirror_Rules::trash_refusal( $link );
        // Forgetting for good keeps the addresses out; deleting for good, which is for a record with no address, keeps nothing out.
        $permanent = $permanent && ! $never_record_again;
        $purges = $never_record_again || $permanent;
        // It cannot be undone, so no agent setting opens it to agents.
        if ( $purges && $policy->is_external() ) return self::app_only_error();
        if ( $purges && ! $policy->can_loosen() ) return IARF_Group_Contacts_Store::forbidden();
        if ( $never_record_again && ! IARF_Group_Contacts_Suppression::available() ) {
            // Without the list of refused addresses the record would only be
            // deleted, and could be added again tomorrow.
            return IARF_Group_Contacts_Store::error(
                'contacts_suppression_unavailable',
                __( 'This site is not keeping a list of people who asked not to be recorded, so that cannot be promised here. Move the record to the trash instead.', 'iarf-network' ),
                409
            );
        }

        $outcome = IARF_Group_Contacts_Store::transaction( function () use ( $policy, $contact_id, $expected_revision, $never_record_again, $permanent, $purges, $group ) {
            global $wpdb;
            $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
            $user = $policy->user_id();

            if ( ! $policy->can_edit_contact( $contact_id ) ) {
                return $policy->can_view_contact( $contact_id ) ? IARF_Group_Contacts_Store::forbidden() : IARF_Group_Contacts_Store::not_found();
            }
            $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );
            if ( IARF_Group_Contacts_Mirror_Rules::is_linked( $link ) ) return IARF_Group_Contacts_Mirror_Rules::trash_refusal( $link );
            if ( $purges && $policy->is_external() ) return self::app_only_error();
            if ( $purges && ! $policy->can_loosen() ) return IARF_Group_Contacts_Store::forbidden();

            if ( $purges ) {
                $current = $this->contact_row( $contact_id, $group );
                if ( null === $current ) return IARF_Group_Contacts_Store::not_found();
                if ( (int) $current['revision'] !== $expected_revision ) return IARF_Group_Contacts_Store::conflict( (int) $current['revision'] );

                $addresses = $this->own_emails( $contact_id );
                if ( $never_record_again && ! $addresses ) {
                    // With no address there is nothing to keep out, so the promise is refused rather than kept on paper.
                    return IARF_Group_Contacts_Store::error(
                        'contacts_no_address_to_keep_out',
                        __( 'This contact has no email address, so nothing could keep the person out of the group. Delete it for good instead.', 'iarf-network' ),
                        409
                    );
                }
                if ( $permanent && $addresses ) {
                    return IARF_Group_Contacts_Store::error(
                        'contacts_address_to_keep_out',
                        __( 'This contact has an email address. Delete it and never record again, so that address is kept out of the group.', 'iarf-network' ),
                        409
                    );
                }
                if ( $this->held_elsewhere( $group, $contact_id, $addresses ) ) {
                    // Purging this record while another here keeps the address
                    // would promise something the directory does not do.
                    return IARF_Group_Contacts_Store::error(
                        'contacts_address_held_elsewhere',
                        __( 'Another record in this directory, perhaps in the trash, has the same email address. Delete that record or remove the address from it first.', 'iarf-network' ),
                        409
                    );
                }
                foreach ( $addresses as $email ) {
                    if ( ! IARF_Group_Contacts_Suppression::suppress( $group, $email, IARF_Group_Contacts_Suppression::OBJECTED ) ) {
                        return IARF_Group_Contacts_Store::storage_error();
                    }
                }
                if ( ! IARF_Group_Contacts_Store::purge_contacts( [ $contact_id ] ) ) return IARF_Group_Contacts_Store::storage_error();
                IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, 'purge', $never_record_again ? [ 'objected' ] : [], $user, $policy->via() );
                return [ 'id' => $contact_id, 'deleted' => true, 'purged' => true ];
            }

            $sql = "UPDATE %i SET deleted_at = %s, deleted_by = %d, revision = revision + 1, updated_by = %d, updated_at = %s WHERE id = %d AND revision = %d AND group_id = %d AND deleted_at IS NULL";
            $now = IARF_Group_Contacts_Store::now();
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The move to the trash: $sql is fixed SQL with a bound table name and placeholders; prepared() runs it through prepare().
            $updated = $wpdb->query( $this->prepared( $sql, array_merge( [ $contacts ], [ $now, $user, $user, $now, $contact_id, $expected_revision, $group ] ) ) );
            if ( 1 !== $updated ) {
                $revision = $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM %i WHERE id = %d AND group_id = %d", $contacts, $contact_id, $group ) );
                if ( null === $revision ) return IARF_Group_Contacts_Store::not_found();
                return IARF_Group_Contacts_Store::conflict( (int) $revision );
            }
            IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, 'trash', [], $user, $policy->via() );
            return [ 'id' => $contact_id, 'deleted' => true, 'revision' => $expected_revision + 1 ];
        } );
        return $outcome;
    }

    /**
     * Whether another record of the group, live or in the trash, has one of these addresses.
     *
     * @param string[] $addresses
     */
    private function held_elsewhere( int $group, int $contact_id, array $addresses ): bool {
        global $wpdb;
        if ( ! $addresses ) return false;
        $emails = IARF_Group_Contacts_Schema::table( 'emails' );
        $placeholders = implode( ',', array_fill( 0, count( $addresses ), '%s' ) );
        $sql = "SELECT 1 FROM %i WHERE group_id = %d AND contact_id <> %d AND email IN ( {$placeholders} ) LIMIT 1";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL with a bound table name and one %s placeholder per address.
        return null !== $wpdb->get_var( $this->prepared( $sql, array_merge( [ $emails, $group, $contact_id ], array_values( $addresses ) ) ) );
    }

    private static function app_only_error(): WP_Error {
        return IARF_Group_Contacts_Store::error( 'contacts_app_only', __( 'This cannot be undone, so it can be done in the app only, not by agents or connected apps.', 'iarf-network' ), 403 );
    }

    /**
     * Bring a record back from the trash: managers, in the app or through an
     * agent with everything where nothing is kept from agents. A record that
     * left its official source comes back as the group's own, without the
     * details the source owned, and the answer carries a `notice` saying so.
     */
    public function restore( IARF_Group_Contacts_Policy $policy, int $contact_id ): array|WP_Error {
        global $wpdb;
        $group = $policy->group_id();
        if ( ! $policy->can_loosen() ) return IARF_Group_Contacts_Store::forbidden( $policy->loosen_refusal() );
        if ( $contact_id <= 0 || ! $policy->can_view_contact( $contact_id, true ) ) return IARF_Group_Contacts_Store::not_found();

        $outcome = IARF_Group_Contacts_Store::transaction( function () use ( $policy, $contact_id, $group ) {
            global $wpdb;
            $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
            if ( ! $policy->can_view_contact( $contact_id, true ) ) return IARF_Group_Contacts_Store::not_found();

            $sql = "UPDATE %i SET deleted_at = NULL, deleted_by = NULL, revision = revision + 1, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d AND deleted_at IS NOT NULL";
            $now = IARF_Group_Contacts_Store::now();
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The restore from the trash: $sql is fixed SQL with a bound table name and placeholders; prepared() runs it through prepare().
            $updated = $wpdb->query( $this->prepared( $sql, array_merge( [ $contacts ], [ $policy->user_id(), $now, $contact_id, $group ] ) ) );
            // A record restored or purged in the meantime is no longer in the trash.
            if ( 1 !== $updated ) return IARF_Group_Contacts_Store::not_found();

            $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );
            if ( null === $link || IARF_Group_Contacts_Official_Store::DEPARTED !== $link['status'] ) {
                IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, 'restore', [], $policy->user_id(), $policy->via() );
                return null;
            }
            $cleared = IARF_Group_Contacts_Mirror_Rules::forget_owned( $contact_id, $link );
            if ( is_wp_error( $cleared ) ) return $cleared;
            $cleared[] = 'official_removed';
            IARF_Group_Contacts_Store::log_change( $group, 'contact', $contact_id, 'restore', $cleared, $policy->user_id(), $policy->via() );
            return IARF_Group_Contacts_Mirror_Rules::restore_notice( $link );
        } );
        if ( is_wp_error( $outcome ) ) return $outcome;

        $record = $this->get( $policy, $contact_id );
        if ( is_string( $outcome ) && is_array( $record ) ) $record['notice'] = $outcome;
        return $record;
    }

    // --- The duplicate check ---------------------------------------------

    /**
     * Whether a person with this name or these addresses is already visible,
     * and which addresses the add form could not use.
     *
     * @param array<string,mixed> $input name, emails
     * @return array{matches:array,unavailable:bool}|WP_Error
     */
    public function matches( IARF_Group_Contacts_Policy $policy, array $input ): array|WP_Error {
        global $wpdb;
        if ( ! $policy->can_edit() ) return IARF_Group_Contacts_Store::forbidden();
        $group = $policy->group_id();

        $emails = [];
        if ( isset( $input['emails'] ) && is_array( $input['emails'] ) ) {
            foreach ( array_slice( $input['emails'], 0, self::MAX_EMAILS ) as $raw ) {
                $email = is_scalar( $raw ) ? sanitize_email( (string) $raw ) : '';
                if ( '' === $email || ! is_email( $email ) ) continue;
                $emails[ IARF_Group_Contacts_Suppression::normalise( $email ) ] = true;
            }
        }
        $emails = array_keys( $emails );

        $unavailable = $emails && $this->refused_addresses( $policy, $emails );
        if ( $unavailable ) {
            IARF_Group_Contacts_Store::log_change( $group, 'contact', null, 'address_refused', [], $policy->user_id(), $policy->via() );
        }

        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $email_table = IARF_Group_Contacts_Schema::table( 'emails' );
        $rows = [];
        $seen = [];

        if ( $emails ) {
            $lower = array_map( 'strtolower', $emails );
            $in = implode( ',', array_fill( 0, count( $lower ), '%s' ) );
            $sql = "SELECT c.id, c.kind, c.display_name, c.sort_name, c.stage, c.lead_user_id, c.next_step_due, c.view_restricted, c.updated_at, c.deleted_at FROM %i c WHERE " . $policy->visible_where( 'c' ) . " AND EXISTS ( SELECT 1 FROM %i me WHERE me.contact_id = c.id AND LOWER(me.email) IN ( {$in} ) ) ORDER BY c.id ASC LIMIT 10";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds bound table names and the policy's own fragment; prepared() runs it through prepare().
            $found = $wpdb->get_results( $this->prepared( $sql, array_merge( [ $contacts, $email_table ], $lower ) ), ARRAY_A );
            if ( ! is_array( $found ) ) return IARF_Group_Contacts_Store::storage_error();
            foreach ( $found as $row ) {
                $rows[] = $row;
                $seen[ (int) $row['id'] ] = true;
            }
        }

        $name = isset( $input['name'] ) && is_string( $input['name'] ) ? sanitize_text_field( $input['name'] ) : '';
        if ( $this->text_length( trim( $name ) ) >= 3 && count( $rows ) < 10 ) {
            $like = IARF_Group_Contacts_Store::like( $this->lower( trim( $name ) ) );
            $exclude = $seen ? ' AND c.id NOT IN ( ' . implode( ',', array_map( 'intval', array_keys( $seen ) ) ) . ' )' : '';
            $sql = "SELECT c.id, c.kind, c.display_name, c.sort_name, c.stage, c.lead_user_id, c.next_step_due, c.view_restricted, c.updated_at, c.deleted_at FROM %i c WHERE " . $policy->visible_where( 'c' ) . " AND LOWER(c.display_name) LIKE %s ESCAPE '!'{$exclude} ORDER BY LOWER(c.sort_name) ASC, c.id ASC LIMIT %d";
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds a bound table name, the policy's own fragment and an intval() id list; prepared() runs it through prepare().
            $found = $wpdb->get_results( $this->prepared( $sql, array_merge( [ $contacts ], [ $like, 10 - count( $rows ) ] ) ), ARRAY_A );
            if ( ! is_array( $found ) ) return IARF_Group_Contacts_Store::storage_error();
            foreach ( $found as $row ) $rows[] = $row;
        }

        return [
            'matches'     => $this->summaries( $policy, $rows ),
            'unavailable' => $unavailable,
        ];
    }

    // --- The daily job ---------------------------------------------------

    /** Purge records and history entries that have sat in the trash long enough. */
    public function purge_trash( int $older_than_days = 30 ): int {
        global $wpdb;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $entries = IARF_Group_Contacts_Schema::table( 'entries' );
        $links = IARF_Group_Contacts_Schema::table( 'links' );
        $audiences = IARF_Group_Contacts_Schema::table( 'audiences' );
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, $older_than_days ) * DAY_IN_SECONDS );
        $purged = 0;

        while ( true ) {
            $batch = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, group_id FROM %i WHERE deleted_at IS NOT NULL AND deleted_at < %s ORDER BY id ASC LIMIT %d",
                $contacts,
                $cutoff,
                self::PURGE_BATCH
            ), ARRAY_A );
            if ( ! $batch ) break;
            $ids = array_map( static function ( $row ) {
                return (int) $row['id'];
            }, $batch );
            if ( ! IARF_Group_Contacts_Store::purge_contacts( $ids ) ) break;
            foreach ( $batch as $row ) {
                IARF_Group_Contacts_Store::log_change( (int) $row['group_id'], 'contact', (int) $row['id'], 'purge', [], 0, 'system' );
            }
            $purged += count( $ids );
        }

        while ( true ) {
            $batch = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM %i WHERE deleted_at IS NOT NULL AND deleted_at < %s ORDER BY id ASC LIMIT %d",
                $entries,
                $cutoff,
                self::PURGE_BATCH
            ) ) );
            if ( ! $batch ) break;
            $in = implode( ',', $batch );
            $done = IARF_Group_Contacts_Store::transaction( static function () use ( $wpdb, $entries, $links, $audiences, $in ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed links table and a list of intval() entry ids.
                if ( false === $wpdb->query( "DELETE FROM {$links} WHERE owner_type = 'entry' AND owner_id IN ( {$in} )" ) ) return IARF_Group_Contacts_Store::storage_error();
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed audiences table and a list of intval() entry ids.
                if ( false === $wpdb->query( "DELETE FROM {$audiences} WHERE object_type = 'entry' AND object_id IN ( {$in} )" ) ) return IARF_Group_Contacts_Store::storage_error();
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed entries table and a list of intval() entry ids.
                if ( false === $wpdb->query( "DELETE FROM {$entries} WHERE id IN ( {$in} )" ) ) return IARF_Group_Contacts_Store::storage_error();
                return true;
            } );
            if ( true !== $done ) break;
        }

        return $purged;
    }

    // --- Reading shapes --------------------------------------------------

    /**
     * @param array<int,array<string,mixed>> $rows Contact rows.
     * @return array<int,array<string,mixed>>
     */
    private function summaries( IARF_Group_Contacts_Policy $policy, array $rows ): array {
        if ( ! $rows ) return [];
        $ids = array_map( static function ( $row ) {
            return (int) $row['id'];
        }, $rows );
        $visible_labels = array_fill_keys( $policy->visible_label_ids(), true );
        $restricting = [];
        foreach ( $policy->labels() as $label_id => $label ) {
            if ( ! empty( $label['view_restricted'] ) ) $restricting[ (int) $label_id ] = true;
        }
        $labels = $this->labels_for( $ids, $visible_labels );
        $levels = $this->levels_for( $ids, $visible_labels );
        $emails = $this->primary_emails( $ids );
        $people_rows = [];
        foreach ( $rows as $row ) {
            if ( 'person' === $row['kind'] ) $people_rows[] = (int) $row['id'];
        }
        $affiliations = $this->first_affiliations( $policy, $people_rows );
        $links = IARF_Group_Contacts_Mirror_Rules::links( $ids );

        $items = [];
        foreach ( $rows as $row ) {
            $id = (int) $row['id'];
            $record_labels = $labels[ $id ] ?? [];
            $restricted = ! empty( $row['view_restricted'] );
            if ( ! $restricted ) {
                foreach ( $record_labels as $label_id ) {
                    if ( isset( $restricting[ $label_id ] ) ) {
                        $restricted = true;
                        break;
                    }
                }
            }
            $link = $links[ $id ] ?? null;
            $primary_email = $emails[ $id ] ?? '';
            // A mirror that left its source shows none of the addresses it brought.
            if ( null !== $link && IARF_Group_Contacts_Official_Store::DEPARTED === $link['status'] && in_array( 'emails', (array) $link['owned'], true ) ) $primary_email = '';
            $items[] = [
                'id'             => $id,
                'kind'           => (string) $row['kind'],
                'display_name'   => (string) $row['display_name'],
                'sort_name'      => (string) $row['sort_name'],
                'stage'          => (string) $row['stage'],
                'affiliation'    => $affiliations[ $id ] ?? null,
                'primary_email'  => $primary_email,
                'labels'         => $record_labels,
                'level'          => $levels[ $id ] ?? null,
                'lead_user_id'   => null === $row['lead_user_id'] ? null : (int) $row['lead_user_id'],
                'next_step_due'  => $this->date_or_null( $row['next_step_due'] ?? null ),
                'restricted'     => $restricted,
                'updated_at'     => IARF_Group_Contacts_Store::iso( $row['updated_at'] ?? null ),
                'deleted_at'     => IARF_Group_Contacts_Store::iso( $row['deleted_at'] ?? null ),
                'official'       => null !== $link ? (string) $link['status'] : null,
            ];
        }
        return $items;
    }

    /** The full record a detail pane shows. */
    private function record( IARF_Group_Contacts_Policy $policy, int $contact_id ): array|WP_Error {
        global $wpdb;
        $group = $policy->group_id();
        $row = $this->contact_row( $contact_id, $group );
        if ( null === $row ) return IARF_Group_Contacts_Store::not_found();

        $summary = $this->summaries( $policy, [ $row ] )[0];
        unset( $summary['affiliation'], $summary['primary_email'], $summary['official'] );
        $link = IARF_Group_Contacts_Mirror_Rules::link( $contact_id );

        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $emails_table = IARF_Group_Contacts_Schema::table( 'emails' );
        $email_rows = $wpdb->get_results( $wpdb->prepare( "SELECT email, label, is_primary FROM %i WHERE contact_id = %d ORDER BY is_primary DESC, id ASC", $emails_table, $contact_id ), ARRAY_A );
        $emails = [];
        foreach ( (array) $email_rows as $email ) {
            $emails[] = [
                'email'      => (string) $email['email'],
                'label'      => (string) $email['label'],
                'is_primary' => ! empty( $email['is_primary'] ),
            ];
        }

        $phones = [];
        foreach ( IARF_Group_Contacts_Store::decode_list( $row['phones'] ) as $phone ) {
            if ( ! is_array( $phone ) ) continue;
            $phones[] = [ 'number' => (string) ( $phone['number'] ?? '' ), 'label' => (string) ( $phone['label'] ?? '' ) ];
        }
        $profiles = [];
        foreach ( IARF_Group_Contacts_Store::decode_list( $row['web_profiles'] ) as $profile ) {
            if ( ! is_array( $profile ) ) continue;
            $profiles[] = [ 'url' => (string) ( $profile['url'] ?? '' ), 'label' => (string) ( $profile['label'] ?? '' ) ];
        }
        $languages = array_values( array_map( 'strval', IARF_Group_Contacts_Store::decode_list( $row['languages'] ) ) );
        $known_by = array_values( array_map( 'intval', IARF_Group_Contacts_Store::decode_list( $row['known_by'] ) ) );

        $parent = null;
        if ( 'organisation' === $row['kind'] && ! empty( $row['parent_id'] ) ) {
            $parent_id = (int) $row['parent_id'];
            if ( $policy->can_view_contact( $parent_id ) ) {
                $parent_row = $wpdb->get_row( $wpdb->prepare( "SELECT id, display_name FROM %i WHERE id = %d AND group_id = %d", $contacts, $parent_id, $group ), ARRAY_A );
                if ( is_array( $parent_row ) ) {
                    $parent = [ 'id' => (int) $parent_row['id'], 'display_name' => (string) $parent_row['display_name'] ];
                }
            }
        }

        $affiliations = $this->record_affiliations( $policy, $contact_id, (string) $row['kind'] );

        $view_audience = null;
        $edit_audience = null;
        if ( ! empty( $row['view_restricted'] ) ) $view_audience = IARF_Group_Contacts_Store::audience( 'contact', $contact_id, 'view' );
        if ( ! empty( $row['edit_restricted'] ) ) $edit_audience = IARF_Group_Contacts_Store::audience( 'contact', $contact_id, 'edit' );

        $can_edit = $policy->can_edit_contact( $contact_id );
        $who = $policy->who_can_see( $contact_id );

        $people_ids = [ (int) $row['created_by'], (int) $row['updated_by'] ];
        if ( null !== $row['deleted_by'] ) $people_ids[] = (int) $row['deleted_by'];
        if ( null !== $summary['lead_user_id'] ) $people_ids[] = (int) $summary['lead_user_id'];
        foreach ( $known_by as $user_id ) $people_ids[] = $user_id;
        foreach ( [ $who['group'] ?? [], $who['managers'] ?? [], $who['record'] ?? [] ] as $audience ) {
            if ( is_array( $audience ) ) foreach ( (array) ( $audience['users'] ?? [] ) as $user_id ) $people_ids[] = (int) $user_id;
        }
        foreach ( (array) ( $who['labels'] ?? [] ) as $label ) {
            foreach ( (array) ( $label['users'] ?? [] ) as $user_id ) $people_ids[] = (int) $user_id;
        }

        return IARF_Group_Contacts_Mirror_Rules::hide_departed( $summary + [
            'group_id'         => (int) $row['group_id'],
            'parent'           => $parent,
            'location'         => (string) $row['location'],
            'country'          => (string) $row['country'],
            'website'          => (string) $row['website'],
            'emails'           => $emails,
            'phones'           => $phones,
            'web_profiles'     => $profiles,
            'languages'        => $languages,
            'contact_guidance' => (string) ( $row['contact_guidance'] ?? '' ),
            'notes'            => (string) ( $row['notes'] ?? '' ),
            'sources'          => (string) ( $row['sources'] ?? '' ),
            'verified_month'   => (string) $row['verified_month'],
            'known_by'         => $known_by,
            'next_step'        => (string) ( $row['next_step'] ?? '' ),
            'affiliations'     => $affiliations,
            'restrictions'     => [ 'view' => $view_audience, 'edit' => $edit_audience ],
            'who_can_see'      => $who,
            'can'              => [
                'edit'     => $can_edit,
                'restrict' => $can_edit && $policy->can_add_restrictions(),
                'loosen'   => $policy->can_loosen(),
            ],
            'revision'         => (int) $row['revision'],
            'created_by'       => (int) $row['created_by'],
            'created_at'       => IARF_Group_Contacts_Store::iso( $row['created_at'] ),
            'updated_by'       => (int) $row['updated_by'],
            'deleted_by'       => null === $row['deleted_by'] ? null : (int) $row['deleted_by'],
            'people'           => IARF_Group_Contacts_Store::people( $group, $people_ids ),
            'official'         => IARF_Group_Contacts_Mirror_Rules::official( $link, $policy ),
        ], $link );
    }

    /** @param int[] $ids @param array<int,bool> $visible @return array<int,int[]> */
    private function labels_for( array $ids, array $visible ): array {
        global $wpdb;
        if ( ! $ids || ! $visible ) return [];
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $in = implode( ',', array_map( 'intval', $ids ) );
        $visible_ids = implode( ',', array_map( 'intval', array_keys( $visible ) ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and two lists of intval() ids.
        $rows = $wpdb->get_results( "SELECT contact_id, label_id FROM {$map} WHERE contact_id IN ( {$in} ) AND label_id IN ( {$visible_ids} ) ORDER BY label_id ASC", ARRAY_A );
        $labels = [];
        foreach ( (array) $rows as $row ) $labels[ (int) $row['contact_id'] ][] = (int) $row['label_id'];
        return $labels;
    }

    /**
     * Each record's level, in one query for the page: the highest-ranked
     * label it carries, named only when the caller may see that label. A
     * record without one is General, which is null.
     *
     * @param int[]            $ids
     * @param array<int,bool>  $visible
     * @return array<int,array{id:int,name:string,rank:int}>
     */
    private function levels_for( array $ids, array $visible ): array {
        global $wpdb;
        if ( ! $ids || ! $visible ) return [];
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $labels_table = IARF_Group_Contacts_Schema::table( 'labels' );
        $in = implode( ',', array_map( 'intval', $ids ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table names and a list of intval() ids.
        $rows = $wpdb->get_results( "SELECT lm.contact_id, l.id, l.label, l.`rank` FROM {$map} lm INNER JOIN {$labels_table} l ON l.id = lm.label_id WHERE lm.contact_id IN ( {$in} ) AND l.`rank` > 0 ORDER BY l.`rank` DESC, l.id ASC", ARRAY_A );
        $levels = [];
        foreach ( (array) $rows as $row ) {
            $contact_id = (int) $row['contact_id'];
            if ( isset( $levels[ $contact_id ] ) || ! isset( $visible[ (int) $row['id'] ] ) ) continue;
            $levels[ $contact_id ] = [ 'id' => (int) $row['id'], 'name' => (string) $row['label'], 'rank' => (int) $row['rank'] ];
        }
        return $levels;
    }

    /**
     * Keep one level in a set of labels: the highest-ranked one. A new record
     * that asks for one level and receives a default one keeps the higher.
     *
     * @param int[] $label_ids
     * @return int[]
     */
    private function one_level( IARF_Group_Contacts_Policy $policy, array $label_ids ): array {
        return IARF_Group_Contacts_Policy::one_level_of( $policy->labels(), $label_ids );
    }

    /** @param int[] $ids @return array<int,string> */
    private function primary_emails( array $ids ): array {
        global $wpdb;
        if ( ! $ids ) return [];
        $table = IARF_Group_Contacts_Schema::table( 'emails' );
        $in = implode( ',', array_map( 'intval', $ids ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name and a list of intval() record ids.
        $rows = $wpdb->get_results( "SELECT contact_id, email FROM {$table} WHERE contact_id IN ( {$in} ) ORDER BY contact_id ASC, is_primary DESC, id ASC", ARRAY_A );
        $emails = [];
        foreach ( (array) $rows as $row ) {
            $contact_id = (int) $row['contact_id'];
            if ( ! isset( $emails[ $contact_id ] ) ) $emails[ $contact_id ] = (string) $row['email'];
        }
        return $emails;
    }

    /**
     * The first current affiliation whose organisation the caller can see.
     *
     * @param int[] $person_ids
     * @return array<int,array{organisation:array{id:int,display_name:string},role_title:string}>
     */
    private function first_affiliations( IARF_Group_Contacts_Policy $policy, array $person_ids ): array {
        global $wpdb;
        $person_ids = array_values( array_filter( array_map( 'intval', $person_ids ) ) );
        if ( ! $person_ids ) return [];
        $affiliations = IARF_Group_Contacts_Schema::table( 'affiliations' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $person_ids );
        $where = $policy->visible_where( 'o' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table names, intval() ids and the policy's own fragment; no request value reaches this SQL.
        $rows = $wpdb->get_results( "SELECT a.person_id, a.organisation_id, a.role_title, o.display_name FROM {$affiliations} a INNER JOIN {$contacts} o ON o.id = a.organisation_id WHERE a.group_id = " . (int) $policy->group_id() . " AND a.is_current = 1 AND a.person_id IN ( {$in} ) AND {$where} ORDER BY a.id ASC", ARRAY_A );
        $first = [];
        foreach ( (array) $rows as $row ) {
            $person_id = (int) $row['person_id'];
            if ( isset( $first[ $person_id ] ) ) continue;
            $first[ $person_id ] = [
                'organisation' => [ 'id' => (int) $row['organisation_id'], 'display_name' => (string) $row['display_name'] ],
                'role_title'   => (string) $row['role_title'],
            ];
        }
        return $first;
    }

    /** @return array<int,array<string,mixed>> Affiliations whose other end the caller can see. */
    private function record_affiliations( IARF_Group_Contacts_Policy $policy, int $contact_id, string $kind ): array {
        global $wpdb;
        $affiliations = IARF_Group_Contacts_Schema::table( 'affiliations' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.id, a.person_id, a.organisation_id, a.role_title, a.is_current, a.note, a.source, p.display_name AS person_name, o.display_name AS organisation_name FROM %i a INNER JOIN %i p ON p.id = a.person_id INNER JOIN %i o ON o.id = a.organisation_id WHERE a.group_id = %d AND ( a.person_id = %d OR a.organisation_id = %d ) ORDER BY a.is_current DESC, a.id ASC",
            $affiliations,
            $contacts,
            $contacts,
            $policy->group_id(),
            $contact_id,
            $contact_id
        ), ARRAY_A );

        $other_ids = [];
        foreach ( (array) $rows as $row ) {
            $other = 'person' === $kind ? (int) $row['organisation_id'] : (int) $row['person_id'];
            $other_ids[] = $other;
        }
        $visible = array_fill_keys( $policy->visible_contact_ids( $other_ids ), true );

        $list = [];
        foreach ( (array) $rows as $row ) {
            $other = 'person' === $kind ? (int) $row['organisation_id'] : (int) $row['person_id'];
            if ( ! isset( $visible[ $other ] ) ) continue;
            $list[] = [
                'id'             => (int) $row['id'],
                'person'         => [ 'id' => (int) $row['person_id'], 'display_name' => (string) $row['person_name'] ],
                'organisation'   => [ 'id' => (int) $row['organisation_id'], 'display_name' => (string) $row['organisation_name'] ],
                'role_title'     => (string) $row['role_title'],
                'is_current'     => ! empty( $row['is_current'] ),
                'note'           => (string) ( $row['note'] ?? '' ),
                'source'         => 'provider' === ( $row['source'] ?? '' ) ? 'provider' : '',
            ];
        }
        return $list;
    }

    // --- Validating a request --------------------------------------------

    /**
     * Clean one create or update payload. Only the keys present are returned,
     * except the defaults a new record needs.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>|WP_Error
     */
    private function clean_input( IARF_Group_Contacts_Policy $policy, array $input, bool $creating, array $known_by_before = [] ) {
        $group = $policy->group_id();
        $out = [
            'kind'             => 'person',
            'columns'          => [],
            'emails'           => $creating ? [] : null,
            'labels'           => null,
            'affiliations'     => $creating ? [] : null,
            'restrictions'     => [],
            'new_organisation' => null,
            'given'            => array_fill_keys( array_values( array_intersect( array_keys( $input ), self::FIELDS ) ), true ),
        ];

        if ( $creating ) {
            if ( array_key_exists( 'kind', $input ) && null !== $input['kind'] && '' !== $input['kind'] ) {
                $kind = is_string( $input['kind'] ) ? sanitize_key( $input['kind'] ) : '';
                if ( ! in_array( $kind, IARF_Group_Contacts_Settings::KINDS, true ) ) {
                    return IARF_Group_Contacts_Store::invalid( 'kind', __( 'Choose a person or an organisation.', 'iarf-network' ) );
                }
                $out['kind'] = $kind;
            }
        } elseif ( array_key_exists( 'kind', $input ) ) {
            return IARF_Group_Contacts_Store::invalid( 'kind', __( 'A record cannot change between a person and an organisation.', 'iarf-network' ) );
        }
        if ( array_key_exists( 'new_organisation', $input ) && ! $creating ) {
            return IARF_Group_Contacts_Store::invalid( 'new_organisation', __( 'Add the organisation as its own record instead.', 'iarf-network' ) );
        }
        $kind = $out['kind'];

        if ( $creating ) {
            $name = IARF_Group_Contacts_Store::clean_line( $input['display_name'] ?? '', self::MAX_NAME, 'display_name' );
            if ( is_wp_error( $name ) ) return $name;
            if ( '' === $name ) return IARF_Group_Contacts_Store::invalid( 'display_name', __( 'Give this record a name.', 'iarf-network' ) );
            $out['columns']['display_name'] = $name;
            $sort = IARF_Group_Contacts_Store::clean_line( $input['sort_name'] ?? '', self::MAX_SORT_NAME, 'sort_name' );
            if ( is_wp_error( $sort ) ) return $sort;
            $out['columns']['sort_name'] = '' !== $sort ? $sort : self::sort_name_for( $name );
            $stage = isset( $input['stage'] ) && is_string( $input['stage'] ) ? sanitize_key( $input['stage'] ) : '';
            if ( '' !== $stage && ! in_array( $stage, IARF_Group_Contacts_Settings::STAGES, true ) ) {
                return IARF_Group_Contacts_Store::invalid( 'stage', __( 'Choose one of the stages.', 'iarf-network' ) );
            }
            $out['columns']['stage'] = '' !== $stage ? $stage : 'identified';
        } else {
            if ( array_key_exists( 'display_name', $input ) ) {
                $name = IARF_Group_Contacts_Store::clean_line( $input['display_name'], self::MAX_NAME, 'display_name' );
                if ( is_wp_error( $name ) ) return $name;
                if ( '' === $name ) return IARF_Group_Contacts_Store::invalid( 'display_name', __( 'Give this record a name.', 'iarf-network' ) );
                $out['columns']['display_name'] = $name;
            }
            if ( array_key_exists( 'sort_name', $input ) ) {
                $sort = IARF_Group_Contacts_Store::clean_line( $input['sort_name'], self::MAX_SORT_NAME, 'sort_name' );
                if ( is_wp_error( $sort ) ) return $sort;
                $out['columns']['sort_name'] = $sort;
            }
            if ( array_key_exists( 'stage', $input ) ) {
                $stage = is_string( $input['stage'] ) ? sanitize_key( $input['stage'] ) : '';
                if ( ! in_array( $stage, IARF_Group_Contacts_Settings::STAGES, true ) ) {
                    return IARF_Group_Contacts_Store::invalid( 'stage', __( 'Choose one of the stages.', 'iarf-network' ) );
                }
                $out['columns']['stage'] = $stage;
            }
        }

        foreach ( self::LINE_LIMITS as $field => $max ) {
            if ( array_key_exists( $field, $input ) ) {
                $value = IARF_Group_Contacts_Store::clean_line( $input[ $field ], $max, $field );
                if ( is_wp_error( $value ) ) return $value;
                $out['columns'][ $field ] = $value;
            } elseif ( $creating ) {
                $out['columns'][ $field ] = '';
            }
        }
        foreach ( self::TEXT_LIMITS as $field => $max ) {
            if ( array_key_exists( $field, $input ) ) {
                $value = IARF_Group_Contacts_Store::clean_text( $input[ $field ], $max, $field );
                if ( is_wp_error( $value ) ) return $value;
                $out['columns'][ $field ] = $value;
            } elseif ( $creating ) {
                $out['columns'][ $field ] = '';
            }
        }

        if ( array_key_exists( 'website', $input ) ) {
            $website = $this->clean_website( $input['website'], 'website' );
            if ( is_wp_error( $website ) ) return $website;
            $out['columns']['website'] = $website;
        } elseif ( $creating ) {
            $out['columns']['website'] = '';
        }

        if ( array_key_exists( 'verified_month', $input ) ) {
            $month = is_scalar( $input['verified_month'] ) ? trim( (string) $input['verified_month'] ) : '';
            if ( '' !== $month && ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
                return IARF_Group_Contacts_Store::invalid( 'verified_month', __( 'Give the month as year and month, like 2026-03.', 'iarf-network' ) );
            }
            $out['columns']['verified_month'] = $month;
        } elseif ( $creating ) {
            $out['columns']['verified_month'] = '';
        }

        if ( array_key_exists( 'next_step_due', $input ) ) {
            $due = IARF_Group_Contacts_Store::clean_date( $input['next_step_due'], 'next_step_due' );
            if ( is_wp_error( $due ) ) return $due;
            $out['columns']['next_step_due'] = $due;
        }

        if ( array_key_exists( 'known_by', $input ) ) {
            $known = IARF_Group_Contacts_Store::clean_user_ids( $input['known_by'], self::MAX_KNOWN_BY, 'known_by', $known_by_before );
            if ( is_wp_error( $known ) ) return $known;
            $out['columns']['known_by'] = (string) wp_json_encode( array_values( $known ) );
        } elseif ( $creating ) {
            $out['columns']['known_by'] = '[]';
        }

        if ( array_key_exists( 'lead_user_id', $input ) ) {
            $lead = $input['lead_user_id'];
            if ( null === $lead || '' === $lead || 0 === (int) $lead ) {
                $out['columns']['lead_user_id'] = null;
            } elseif ( ! is_numeric( $lead ) ) {
                return IARF_Group_Contacts_Store::reference_unknown( 'lead_user_id' );
            } else {
                $lead = (int) $lead;
                $members = IARF_Group_Contacts_Store::current_member_ids( $group, ! empty( $policy->settings()['include_inherited'] ) );
                if ( ! in_array( $lead, $members, true ) ) return IARF_Group_Contacts_Store::reference_unknown( 'lead_user_id' );
                $out['columns']['lead_user_id'] = $lead;
            }
        }

        if ( array_key_exists( 'parent_id', $input ) ) {
            $parent = $input['parent_id'];
            if ( null === $parent || '' === $parent || 0 === (int) $parent ) {
                $out['columns']['parent_id'] = null;
            } elseif ( is_numeric( $parent ) ) {
                $out['columns']['parent_id'] = (int) $parent;
            } else {
                return IARF_Group_Contacts_Store::reference_unknown( 'parent_id' );
            }
        }

        foreach ( [ 'phones' => 'clean_phones', 'web_profiles' => 'clean_profiles', 'languages' => 'clean_languages' ] as $field => $method ) {
            if ( array_key_exists( $field, $input ) ) {
                $clean = $this->$method( $input[ $field ] );
                if ( is_wp_error( $clean ) ) return $clean;
                $out['columns'][ $field ] = (string) wp_json_encode( $clean );
            } elseif ( $creating ) {
                $out['columns'][ $field ] = '[]';
            }
        }

        if ( array_key_exists( 'emails', $input ) ) {
            $emails = $this->clean_emails( $input['emails'] );
            if ( is_wp_error( $emails ) ) return $emails;
            $out['emails'] = $emails;
        }

        if ( array_key_exists( 'labels', $input ) ) {
            $labels = is_array( $input['labels'] ) ? array_values( array_unique( array_map( 'intval', $input['labels'] ) ) ) : [];
            $out['labels'] = array_values( array_filter( $labels ) );
        }

        if ( array_key_exists( 'affiliations', $input ) ) {
            $affiliations = $this->clean_affiliations( $input['affiliations'] );
            if ( is_wp_error( $affiliations ) ) return $affiliations;
            $out['affiliations'] = $affiliations;
        }

        if ( array_key_exists( 'restrictions', $input ) ) {
            $restrictions = $this->clean_restrictions( $policy, $input['restrictions'] );
            if ( is_wp_error( $restrictions ) ) return $restrictions;
            $out['restrictions'] = $restrictions;
        }

        if ( array_key_exists( 'new_organisation', $input ) ) {
            if ( 'person' !== $kind ) {
                return IARF_Group_Contacts_Store::invalid( 'new_organisation', __( 'Only a person can be given a new organisation to join.', 'iarf-network' ) );
            }
            $raw = $input['new_organisation'];
            $name = is_array( $raw ) ? IARF_Group_Contacts_Store::clean_line( $raw['display_name'] ?? '', self::MAX_NAME, 'new_organisation' ) : '';
            if ( is_wp_error( $name ) ) return $name;
            if ( '' === $name ) return IARF_Group_Contacts_Store::invalid( 'new_organisation', __( 'Give the organisation a name.', 'iarf-network' ) );
            $out['new_organisation'] = [ 'display_name' => $name ];
        }

        return $out;
    }

    /** @return array<int,array{email:string,label:string,is_primary:bool}>|WP_Error */
    private function clean_emails( $value ) {
        if ( ! is_array( $value ) ) return IARF_Group_Contacts_Store::invalid( 'emails', __( 'Give each address as an email address and a label.', 'iarf-network' ) );
        $list = [];
        foreach ( $value as $item ) {
            if ( ! is_array( $item ) ) return IARF_Group_Contacts_Store::invalid( 'emails', __( 'Give each address as an email address and a label.', 'iarf-network' ) );
            $raw = is_scalar( $item['email'] ?? null ) ? sanitize_email( (string) $item['email'] ) : '';
            if ( '' === $raw || ! is_email( $raw ) ) {
                return IARF_Group_Contacts_Store::invalid( 'emails', __( 'Give a valid email address.', 'iarf-network' ) );
            }
            if ( strlen( $raw ) > self::MAX_EMAIL_LENGTH ) {
                /* translators: %d: the largest number of characters an email address may have. */
                return IARF_Group_Contacts_Store::invalid( 'emails', sprintf( __( 'An email address can have at most %d characters.', 'iarf-network' ), self::MAX_EMAIL_LENGTH ) );
            }
            $email = IARF_Group_Contacts_Suppression::normalise( $raw );
            $label = IARF_Group_Contacts_Store::clean_line( $item['label'] ?? '', 60, 'emails' );
            if ( is_wp_error( $label ) ) return $label;
            $primary = ! empty( $item['is_primary'] );
            if ( ! isset( $list[ $email ] ) ) {
                $list[ $email ] = [ 'email' => $email, 'label' => $label, 'is_primary' => false, 'wanted' => $primary ];
            } elseif ( $primary ) {
                $list[ $email ]['wanted'] = true;
            }
            if ( count( $list ) > self::MAX_EMAILS ) {
                /* translators: %d: the largest number of addresses allowed. */
                return IARF_Group_Contacts_Store::invalid( 'emails', sprintf( __( 'Add at most %d email addresses.', 'iarf-network' ), self::MAX_EMAILS ) );
            }
        }
        $primary_set = false;
        foreach ( $list as $email => $item ) {
            if ( $item['wanted'] ) {
                $list[ $email ]['is_primary'] = true;
                $primary_set = true;
                break;
            }
        }
        if ( ! $primary_set && $list ) {
            $first = array_key_first( $list );
            $list[ $first ]['is_primary'] = true;
        }
        return array_values( $list );
    }

    /** @return array<int,array{number:string,label:string}>|WP_Error */
    private function clean_phones( $value ) {
        if ( ! is_array( $value ) ) return IARF_Group_Contacts_Store::invalid( 'phones', __( 'Give each phone number as a number and a label.', 'iarf-network' ) );
        $list = [];
        foreach ( $value as $item ) {
            if ( ! is_array( $item ) ) return IARF_Group_Contacts_Store::invalid( 'phones', __( 'Give each phone number as a number and a label.', 'iarf-network' ) );
            $number = IARF_Group_Contacts_Store::clean_line( $item['number'] ?? '', 40, 'phones' );
            if ( is_wp_error( $number ) ) return $number;
            if ( '' === $number ) return IARF_Group_Contacts_Store::invalid( 'phones', __( 'Give the phone number.', 'iarf-network' ) );
            $label = IARF_Group_Contacts_Store::clean_line( $item['label'] ?? '', 60, 'phones' );
            if ( is_wp_error( $label ) ) return $label;
            $list[] = [ 'number' => $number, 'label' => $label ];
            if ( count( $list ) > 10 ) return IARF_Group_Contacts_Store::invalid( 'phones', __( 'Add at most 10 phone numbers.', 'iarf-network' ) );
        }
        return $list;
    }

    /** @return array<int,array{url:string,label:string}>|WP_Error */
    private function clean_profiles( $value ) {
        if ( ! is_array( $value ) ) return IARF_Group_Contacts_Store::invalid( 'web_profiles', __( 'Give each profile as a web address and a label.', 'iarf-network' ) );
        $list = [];
        foreach ( $value as $item ) {
            if ( ! is_array( $item ) ) return IARF_Group_Contacts_Store::invalid( 'web_profiles', __( 'Give each profile as a web address and a label.', 'iarf-network' ) );
            $url = $this->clean_website( $item['url'] ?? '', 'web_profiles' );
            if ( is_wp_error( $url ) ) return $url;
            if ( '' === $url ) return IARF_Group_Contacts_Store::invalid( 'web_profiles', __( 'Give the web address.', 'iarf-network' ) );
            $label = IARF_Group_Contacts_Store::clean_line( $item['label'] ?? '', 60, 'web_profiles' );
            if ( is_wp_error( $label ) ) return $label;
            $list[] = [ 'url' => $url, 'label' => $label ];
            if ( count( $list ) > 10 ) return IARF_Group_Contacts_Store::invalid( 'web_profiles', __( 'Add at most 10 profiles.', 'iarf-network' ) );
        }
        return $list;
    }

    /** @return string[]|WP_Error */
    private function clean_languages( $value ) {
        if ( ! is_array( $value ) ) return IARF_Group_Contacts_Store::invalid( 'languages', __( 'Give language codes such as en or pt-BR.', 'iarf-network' ) );
        $list = [];
        foreach ( $value as $item ) {
            $code = is_scalar( $item ) ? trim( (string) $item ) : '';
            if ( '' === $code || ! preg_match( '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $code ) ) {
                return IARF_Group_Contacts_Store::invalid( 'languages', __( 'Give language codes such as en or pt-BR.', 'iarf-network' ) );
            }
            if ( ! in_array( $code, $list, true ) ) $list[] = $code;
            if ( count( $list ) > self::MAX_LANGUAGES ) return IARF_Group_Contacts_Store::invalid( 'languages', __( 'Add at most 10 languages.', 'iarf-network' ) );
        }
        return $list;
    }

    /** @return array<int,array<string,mixed>>|WP_Error */
    private function clean_affiliations( $value ) {
        if ( ! is_array( $value ) ) return IARF_Group_Contacts_Store::invalid( 'affiliations', __( 'Give each affiliation as a record and a role.', 'iarf-network' ) );
        if ( count( $value ) > self::MAX_AFFILIATIONS ) {
            /* translators: %d: the largest number of affiliations allowed. */
            return IARF_Group_Contacts_Store::invalid( 'affiliations', sprintf( __( 'Add at most %d affiliations.', 'iarf-network' ), self::MAX_AFFILIATIONS ) );
        }
        $list = [];
        foreach ( $value as $item ) {
            if ( ! is_array( $item ) ) return IARF_Group_Contacts_Store::invalid( 'affiliations', __( 'Give each affiliation as a record and a role.', 'iarf-network' ) );
            $other = 0;
            foreach ( [ 'organisation_id', 'person_id' ] as $key ) {
                if ( isset( $item[ $key ] ) && (int) $item[ $key ] > 0 ) $other = (int) $item[ $key ];
            }
            if ( $other <= 0 ) return IARF_Group_Contacts_Store::reference_unknown( 'affiliations' );
            $role = IARF_Group_Contacts_Store::clean_line( $item['role_title'] ?? '', 190, 'affiliations' );
            if ( is_wp_error( $role ) ) return $role;
            $note = IARF_Group_Contacts_Store::clean_text( $item['note'] ?? '', 2000, 'affiliations' );
            if ( is_wp_error( $note ) ) return $note;
            $list[] = [
                'id'         => isset( $item['id'] ) ? (int) $item['id'] : 0,
                'other'      => $other,
                'role_title' => $role,
                'is_current' => ! isset( $item['is_current'] ) || ! empty( $item['is_current'] ),
                'note'       => $note,
            ];
        }
        return $list;
    }

    /** @return array<string,array{roles:string[],users:int[]}|null>|WP_Error */
    private function clean_restrictions( IARF_Group_Contacts_Policy $policy, $value ) {
        if ( ! is_array( $value ) ) return IARF_Group_Contacts_Store::invalid( 'restrictions', __( 'Give each restriction as roles and people, or nothing to lift it.', 'iarf-network' ) );
        $out = [];
        foreach ( [ 'view', 'edit' ] as $capability ) {
            if ( ! array_key_exists( $capability, $value ) ) continue;
            if ( null === $value[ $capability ] ) {
                $out[ $capability ] = null;
                continue;
            }
            $audience = $policy->validate_audience( $value[ $capability ] );
            if ( is_wp_error( $audience ) ) return $audience;
            $out[ $capability ] = $audience;
        }
        return $out;
    }

    /** A http or https address, or an empty string; anything else is invalid. */
    private function clean_website( $value, string $field ) {
        $value = is_scalar( $value ) ? trim( (string) $value ) : '';
        if ( '' === $value ) return '';
        $url = esc_url_raw( $value, [ 'http', 'https' ] );
        if ( '' === $url ) return IARF_Group_Contacts_Store::invalid( $field, __( 'Give a web address that starts with http:// or https://.', 'iarf-network' ) );
        if ( strlen( $url ) > 500 ) {
            /* translators: %d: the largest number of characters allowed. */
            return IARF_Group_Contacts_Store::invalid( $field, sprintf( __( 'This is too long: use at most %d characters.', 'iarf-network' ), 500 ) );
        }
        return $url;
    }

    // --- Applying the parts of a write -----------------------------------

    /** @param int[] $label_ids */
    private function write_labels( int $contact_id, array $label_ids ): bool {
        global $wpdb;
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        foreach ( array_values( array_unique( array_map( 'intval', $label_ids ) ) ) as $label_id ) {
            if ( $label_id <= 0 ) continue;
            $inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i ( contact_id, label_id ) VALUES ( %d, %d )', $map, $contact_id, $label_id ) );
            if ( false === $inserted ) return false;
        }
        return true;
    }

    /** @param array<int,array{email:string,label:string,is_primary:bool}> $emails */
    private function write_emails( int $contact_id, int $group, array $emails ): bool {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'emails' );
        foreach ( $emails as $email ) {
            $inserted = $wpdb->insert( $table, [
                'contact_id' => $contact_id,
                'group_id'   => $group,
                'email'      => (string) $email['email'],
                'label'      => (string) $email['label'],
                'is_primary' => empty( $email['is_primary'] ) ? 0 : 1,
            ] );
            if ( false === $inserted ) return false;
        }
        return true;
    }

    /** Create an organisation for a new person and answer its id. */
    private function insert_organisation( IARF_Group_Contacts_Policy $policy, string $name ) {
        global $wpdb;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $now = IARF_Group_Contacts_Store::now();
        $user = $policy->user_id();
        $row = [
            'group_id'       => $policy->group_id(),
            'kind'           => 'organisation',
            'display_name'   => $name,
            'sort_name'      => self::sort_name_for( $name ),
            'stage'          => 'identified',
            'location'       => '',
            'country'        => '',
            'website'        => '',
            'phones'         => '[]',
            'web_profiles'   => '[]',
            'languages'      => '[]',
            'known_by'       => '[]',
            'verified_month' => '',
            'view_restricted' => 0,
            'edit_restricted' => 0,
            'revision'       => 1,
            'created_by'     => $user,
            'updated_by'     => $user,
            'created_at'     => $now,
            'updated_at'     => $now,
        ];
        if ( false === $wpdb->insert( $contacts, $row ) ) return IARF_Group_Contacts_Store::storage_error();
        $id = (int) $wpdb->insert_id;
        if ( $id <= 0 ) return IARF_Group_Contacts_Store::storage_error();

        $labels = $policy->default_label_ids( 'organisation' );
        if ( ! $this->write_labels( $id, $labels ) ) return IARF_Group_Contacts_Store::storage_error();
        IARF_Group_Contacts_Store::log_change( $policy->group_id(), 'contact', $id, 'create', [ 'display_name' ], $user, $policy->via() );
        return $id;
    }

    /** @param array<string,mixed> $item */
    private function insert_affiliation( IARF_Group_Contacts_Policy $policy, int $contact_id, string $kind, array $item ): bool {
        global $wpdb;
        $now = IARF_Group_Contacts_Store::now();
        $row = [
            'group_id'    => $policy->group_id(),
            'person_id'   => 'person' === $kind ? $contact_id : (int) $item['other'],
            'organisation_id' => 'person' === $kind ? (int) $item['other'] : $contact_id,
            'role_title'  => (string) $item['role_title'],
            'is_current'  => empty( $item['is_current'] ) ? 0 : 1,
            'note'        => (string) $item['note'],
            'created_by'  => $policy->user_id(),
            'created_at'  => $now,
            'updated_by'  => $policy->user_id(),
            'updated_at'  => $now,
        ];
        return false !== $wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), $row );
    }

    /**
     * Insert the affiliations of a new record, checking the other end each time.
     *
     * @param array<int,array<string,mixed>> $items
     */
    private function insert_affiliations( IARF_Group_Contacts_Policy $policy, int $contact_id, string $kind, array $items ) {
        $other_ids = [];
        foreach ( $items as $item ) $other_ids[] = (int) $item['other'];
        $others = array_fill_keys( $this->visible_of_kind( $policy, $other_ids, $this->other_kind( $kind ) ), true );
        foreach ( $items as $item ) {
            if ( ! isset( $others[ (int) $item['other'] ] ) ) return IARF_Group_Contacts_Store::reference_unknown( 'affiliations' );
            $refused = $this->other_end_refusal( $policy, (int) $item['other'] );
            if ( null !== $refused ) return $refused;
        }
        foreach ( $items as $item ) {
            if ( ! $this->insert_affiliation( $policy, $contact_id, $kind, $item ) ) return IARF_Group_Contacts_Store::storage_error();
            $recorded = $this->record_other_end_change( $policy, (int) $item['other'] );
            if ( is_wp_error( $recorded ) ) return $recorded;
        }
        return true;
    }

    /**
     * A change to an affiliation changes the record at its other end too, so the caller must be allowed to edit that
     * record. The refusal names it only to someone who may see it.
     */
    private function other_end_refusal( IARF_Group_Contacts_Policy $policy, int $other ) {
        if ( $policy->can_edit_contact( $other ) ) return null;
        if ( $policy->can_view_contact( $other ) ) {
            $row = $this->contact_row( $other, $policy->group_id() );
            return IARF_Group_Contacts_Store::error(
                'contacts_other_end_locked',
                sprintf(
                    /* translators: %s: the name of another contact record, which the member may see but not edit. */
                    __( 'You cannot change this affiliation, because you may not edit %s.', 'iarf-network' ),
                    (string) ( $row['display_name'] ?? '' )
                ),
                403,
                [ 'field' => 'affiliations' ]
            );
        }
        return IARF_Group_Contacts_Store::error( 'contacts_other_end_locked', __( 'You cannot change this affiliation, because you may not edit the record at its other end.', 'iarf-network' ), 403, [ 'field' => 'affiliations' ] );
    }

    /** The record at the other end of a changed affiliation takes a new revision and a history entry. */
    private function record_other_end_change( IARF_Group_Contacts_Policy $policy, int $other ) {
        global $wpdb;
        $updated = $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET revision = revision + 1, updated_by = %d, updated_at = %s WHERE id = %d AND group_id = %d',
            IARF_Group_Contacts_Schema::table( 'contacts' ),
            $policy->user_id(),
            IARF_Group_Contacts_Store::now(),
            $other,
            $policy->group_id()
        ) );
        if ( 1 !== $updated ) return IARF_Group_Contacts_Store::storage_error();
        IARF_Group_Contacts_Store::log_change( $policy->group_id(), 'contact', $other, 'update', [ 'affiliations' ], $policy->user_id(), $policy->via() );
        return true;
    }

    /**
     * Replace only the affiliations the caller can see; hidden ones stay put,
     * and so do those the official records own.
     *
     * @param array<int,array<string,mixed>> $items
     */
    private function replace_affiliations( IARF_Group_Contacts_Policy $policy, int $contact_id, string $kind, array $items ) {
        global $wpdb;
        $table = IARF_Group_Contacts_Schema::table( 'affiliations' );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, person_id, organisation_id, source, role_title, is_current, note FROM %i WHERE group_id = %d AND ( person_id = %d OR organisation_id = %d ) ORDER BY id ASC",
            $table,
            $policy->group_id(),
            $contact_id,
            $contact_id
        ), ARRAY_A );

        $other_ids = [];
        $existing = [];
        $stored = [];
        $official = [];
        foreach ( (array) $rows as $row ) {
            // The official records' own affiliations change only with them.
            if ( 'provider' === ( $row['source'] ?? '' ) ) {
                $official[ (int) $row['id'] ] = true;
                continue;
            }
            $other = 'person' === $kind ? (int) $row['organisation_id'] : (int) $row['person_id'];
            $existing[ (int) $row['id'] ] = $other;
            $stored[ (int) $row['id'] ] = [
                'other'      => $other,
                'role_title' => (string) $row['role_title'],
                'is_current' => (int) $row['is_current'],
                'note'       => (string) $row['note'],
            ];
            $other_ids[] = $other;
        }
        $visible = array_fill_keys( $policy->visible_contact_ids( $other_ids ), true );
        $visible_affiliations = [];
        foreach ( $existing as $affiliation_id => $other ) {
            if ( isset( $visible[ $other ] ) ) $visible_affiliations[ $affiliation_id ] = $other;
        }

        $wanted = [];
        $new = [];
        foreach ( $items as $item ) {
            if ( $item['id'] > 0 ) {
                if ( isset( $official[ (int) $item['id'] ] ) ) return IARF_Group_Contacts_Mirror_Rules::field_refusal( [ 'affiliations' ] );
                if ( ! isset( $visible_affiliations[ (int) $item['id'] ] ) ) return IARF_Group_Contacts_Store::reference_unknown( 'affiliations' );
                $wanted[ (int) $item['id'] ] = $item;
            } else {
                $new[] = $item;
            }
        }

        $wanted_others = array_merge( array_values( array_map( static function ( $item ) {
            return (int) $item['other'];
        }, $wanted ) ), array_map( static function ( $item ) {
            return (int) $item['other'];
        }, $new ) );
        $visible_others = array_fill_keys( $this->visible_of_kind( $policy, $wanted_others, $this->other_kind( $kind ) ), true );

        // The record at the other end of every changed, added or removed affiliation changes with it, so the caller
        // must be able to edit it. Affiliations sent back unchanged need no check. Hidden ends are refused below.
        $others = [];
        foreach ( $wanted as $affiliation_id => $item ) {
            $before = $stored[ $affiliation_id ];
            $after = [
                'other'      => (int) $item['other'],
                'role_title' => (string) $item['role_title'],
                'is_current' => empty( $item['is_current'] ) ? 0 : 1,
                'note'       => (string) $item['note'],
            ];
            if ( $after === $before ) continue;
            $others[ $before['other'] ] = true;
            $others[ $after['other'] ] = true;
        }
        foreach ( $new as $item ) $others[ (int) $item['other'] ] = true;
        foreach ( $visible_affiliations as $affiliation_id => $other ) {
            if ( ! isset( $wanted[ $affiliation_id ] ) ) $others[ $other ] = true;
        }
        $visible_ends = array_fill_keys( $policy->visible_contact_ids( array_keys( $others ) ), true );
        foreach ( array_keys( $others ) as $other ) {
            if ( ! isset( $visible_ends[ $other ] ) ) continue;
            $refused = $this->other_end_refusal( $policy, (int) $other );
            if ( null !== $refused ) return $refused;
        }

        foreach ( $wanted as $affiliation_id => $item ) {
            if ( ! isset( $visible_others[ (int) $item['other'] ] ) ) return IARF_Group_Contacts_Store::reference_unknown( 'affiliations' );
            $data = [
                'role_title' => $item['role_title'],
                'is_current' => empty( $item['is_current'] ) ? 0 : 1,
                'note'       => $item['note'],
                'updated_by' => $policy->user_id(),
                'updated_at' => IARF_Group_Contacts_Store::now(),
            ];
            $data['person_id'] = 'person' === $kind ? $contact_id : (int) $item['other'];
            $data['organisation_id'] = 'person' === $kind ? (int) $item['other'] : $contact_id;
            if ( false === $wpdb->update( $table, $data, [ 'id' => $affiliation_id, 'group_id' => $policy->group_id() ] ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
        }

        foreach ( $new as $item ) {
            if ( ! isset( $visible_others[ (int) $item['other'] ] ) ) return IARF_Group_Contacts_Store::reference_unknown( 'affiliations' );
            if ( ! $this->insert_affiliation( $policy, $contact_id, $kind, $item ) ) return IARF_Group_Contacts_Store::storage_error();
        }

        foreach ( array_keys( $visible_affiliations ) as $affiliation_id ) {
            if ( isset( $wanted[ $affiliation_id ] ) ) continue;
            if ( false === $wpdb->delete( $table, [ 'id' => $affiliation_id, 'group_id' => $policy->group_id() ] ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
        }

        foreach ( array_keys( $others ) as $other ) {
            if ( ! isset( $visible_ends[ $other ] ) ) continue;
            $recorded = $this->record_other_end_change( $policy, (int) $other );
            if ( is_wp_error( $recorded ) ) return $recorded;
        }
        return true;
    }

    /**
     * Set the restriction columns and audiences for the capabilities present.
     *
     * @param array<string,array|null> $restrictions
     * @return array{columns:array<string,int>,actions:array<string,bool>}|WP_Error
     */
    private function apply_restrictions( IARF_Group_Contacts_Policy $policy, int $contact_id, bool $creating, array $restrictions ) {
        $columns = [];
        $actions = [ 'restrict' => false, 'loosen' => false ];
        foreach ( $restrictions as $capability => $requested_audience ) {
            if ( ! in_array( $capability, [ 'view', 'edit' ], true ) ) continue;
            if ( $creating ) {
                $current = [ 'restricted' => false ];
            } else {
                $current = [ 'restricted' => $this->flag_for( $contact_id, $capability ) ] + IARF_Group_Contacts_Store::audience( 'contact', $contact_id, $capability );
            }
            if ( null === $requested_audience ) {
                $requested = [ 'restricted' => false ];
            } else {
                $requested = [ 'restricted' => true ] + $requested_audience;
            }
            $change = $policy->check_restriction_change( $current, $requested );
            if ( is_wp_error( $change ) ) return $change;
            if ( 'none' === $change ) continue;

            $actions[ $change ] = true;
            $columns[ $capability . '_restricted' ] = empty( $requested['restricted'] ) ? 0 : 1;
            $audience = empty( $requested['restricted'] ) ? IARF_Group_Contacts_Store::empty_audience() : $requested;
            if ( ! IARF_Group_Contacts_Store::replace_audience( $policy->group_id(), 'contact', $contact_id, $capability, $audience ) ) {
                return IARF_Group_Contacts_Store::storage_error();
            }
        }
        return [ 'columns' => $columns, 'actions' => $actions ];
    }

    /** The restriction flag as stored now. */
    private function flag_for( int $contact_id, string $capability ): bool {
        global $wpdb;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $column = 'edit' === $capability ? 'edit_restricted' : 'view_restricted';
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT %i FROM %i WHERE id = %d", $column, $contacts, $contact_id ) );
    }

    /**
     * Work out whether the parent actually changes and whether it is allowed.
     *
     * @param array<string,mixed> $current
     * @return array{change:bool,value:int|null}|WP_Error
     */
    private function resolve_parent( IARF_Group_Contacts_Policy $policy, int $contact_id, array $current, ?int $requested ) {
        $stored_parent = empty( $current['parent_id'] ) ? null : (int) $current['parent_id'];
        $current_parent = $stored_parent;
        if ( null !== $current_parent ) {
            // A parent in the trash, or gone, holds nothing in place: the
            // record can be moved under another or taken out from under it.
            $parent_row = $this->contact_row( $current_parent, $policy->group_id() );
            if ( null === $parent_row || null !== $parent_row['deleted_at'] ) $current_parent = null;
        }

        if ( null !== $current_parent && ! $policy->can_view_contact( $current_parent ) ) {
            // A parent the caller cannot see is not theirs to move or keep by request.
            if ( null !== $requested ) return IARF_Group_Contacts_Store::reference_unknown( 'parent_id' );
            return [ 'change' => false, 'value' => null ];
        }
        if ( 'organisation' !== $current['kind'] ) {
            if ( null === $requested ) return [ 'change' => false, 'value' => null ];
            return IARF_Group_Contacts_Store::invalid( 'parent_id', __( 'Only organisations can sit under another organisation.', 'iarf-network' ) );
        }
        if ( $requested === $stored_parent ) return [ 'change' => false, 'value' => $requested ];
        if ( null === $requested ) return [ 'change' => true, 'value' => null ];

        $parent = $this->visible_of_kind( $policy, [ $requested ], 'organisation' );
        if ( ! $parent ) return IARF_Group_Contacts_Store::reference_unknown( 'parent_id' );
        if ( $requested === $contact_id ) {
            return IARF_Group_Contacts_Store::invalid( 'parent_id', __( 'An organisation cannot sit under itself.', 'iarf-network' ) );
        }
        $walk = $requested;
        for ( $step = 0; $step < self::MAX_PARENT_DEPTH && null !== $walk; $step++ ) {
            if ( $walk === $contact_id ) {
                return IARF_Group_Contacts_Store::invalid( 'parent_id', __( 'An organisation cannot sit under itself.', 'iarf-network' ) );
            }
            $row = $this->contact_row( (int) $walk, $policy->group_id() );
            $walk = null === $row || empty( $row['parent_id'] ) ? null : (int) $row['parent_id'];
        }
        if ( null !== $walk ) {
            // The walk stopped at its limit without reaching the top, so it cannot say there is no loop.
            return IARF_Group_Contacts_Store::invalid( 'parent_id', __( 'That organisation already sits under too many others to take another level.', 'iarf-network' ) );
        }
        return [ 'change' => true, 'value' => $requested ];
    }

    /** @param int[] $ids @return int[] The ids that are live, visible records of this kind. */
    private function visible_of_kind( IARF_Group_Contacts_Policy $policy, array $ids, string $kind ): array {
        global $wpdb;
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        if ( ! $ids ) return [];
        $visible = $policy->visible_contact_ids( $ids );
        if ( ! $visible ) return [];
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $in = implode( ',', $visible );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name, a list of intval() ids and a fixed kind literal.
        $rows = $wpdb->get_results( "SELECT id FROM {$contacts} WHERE id IN ( {$in} ) AND kind = '" . ( 'organisation' === $kind ? 'organisation' : 'person' ) . "'", ARRAY_A );
        return array_map( static function ( $row ) {
            return (int) $row['id'];
        }, (array) $rows );
    }

    private function other_kind( string $kind ): string {
        return 'person' === $kind ? 'organisation' : 'person';
    }

    // --- Small helpers ---------------------------------------------------

    /** @return string[] Normalised addresses that must be refused. */
    private function refused_addresses( IARF_Group_Contacts_Policy $policy, array $emails, array $own = [] ): array {
        $own = array_fill_keys( array_map( 'strtolower', $own ), true );
        $refused = [];
        foreach ( $emails as $email ) {
            if ( is_array( $email ) ) $email = $email['email'] ?? '';
            $email = strtolower( (string) $email );
            if ( '' === $email || isset( $own[ $email ] ) ) continue;
            if ( $this->address_unavailable( $policy, $email ) ) $refused[] = $email;
        }
        return array_values( array_unique( $refused ) );
    }

    /** Whether the address is suppressed or sits on a record this caller cannot see. */
    private function address_unavailable( IARF_Group_Contacts_Policy $policy, string $email ): bool {
        global $wpdb;
        if ( IARF_Group_Contacts_Suppression::is_suppressed( $policy->group_id(), $email ) ) return true;
        $emails = IARF_Group_Contacts_Schema::table( 'emails' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $sql = "SELECT 1 FROM %i e INNER JOIN %i c ON c.id = e.contact_id WHERE c.group_id = %d AND LOWER(e.email) = %s AND NOT " . $policy->visible_where( 'c' );
        if ( $policy->can_manage() ) {
            // For a manager the trash is visible too, so an address there is not hidden.
            $sql .= ' AND NOT ' . $policy->visible_where( 'c', true );
        }
        $sql .= ' LIMIT 1';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds bound table names and the policy's own fragments; prepared() runs it through prepare().
        return (bool) $wpdb->get_var( $this->prepared( $sql, array_merge( [ $emails, $contacts ], [ $policy->group_id(), $email ] ) ) );
    }

    /** @return string[] The record's own addresses, normalised. */
    private function own_emails( int $contact_id ): array {
        global $wpdb;
        $emails = IARF_Group_Contacts_Schema::table( 'emails' );
        return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT email FROM %i WHERE contact_id = %d ORDER BY id ASC", $emails, $contact_id ) ) );
    }

    /** @return int[] */
    private function label_ids( int $contact_id ): array {
        global $wpdb;
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT label_id FROM %i WHERE contact_id = %d", $map, $contact_id ) ) );
    }

    /** @return array<string,mixed>|null */
    private function contact_row( int $contact_id, int $group ): ?array {
        global $wpdb;
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND group_id = %d", $contacts, $contact_id, $group ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /**
     * The search clause shared by list, with the policy's visible organisations.
     *
     * @param array<int,string>|null $args Receives the values in placeholder order.
     * @param-out array<int,string> $args
     */
    private function search_where( IARF_Group_Contacts_Policy $policy, string $term, ?array &$args ): string {
        $args = [];
        $like = IARF_Group_Contacts_Store::like( $this->lower( $term ) );
        $emails = IARF_Group_Contacts_Schema::table( 'emails' );
        $affiliations = IARF_Group_Contacts_Schema::table( 'affiliations' );
        $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
        $map = IARF_Group_Contacts_Schema::table( 'label_map' );
        $labels = IARF_Group_Contacts_Schema::table( 'labels' );

        $clauses = [
            "LOWER(c.display_name) LIKE %s ESCAPE '!'",
            "LOWER(c.sort_name) LIKE %s ESCAPE '!'",
        ];
        $args = [ $like, $like ];

        // A departed mirror keeps its source's addresses until it is restored,
        // hidden: they must not make it match.
        [ $unless_sql, $unless_value ] = IARF_Group_Contacts_Mirror_Rules::unless_departed_owning( 'c', 'emails' );
        $clauses[] = "( EXISTS ( SELECT 1 FROM {$emails} se WHERE se.contact_id = c.id AND LOWER(se.email) LIKE %s ESCAPE '!' ) AND {$unless_sql} )";
        $args[] = $like;
        $args[] = $unless_value;

        // A hidden record must never make another one match: an affiliation is
        // searched only when the caller can see both the person and the
        // organisation it joins. Otherwise a hidden person's role would surface
        // their organisation, and a hidden organisation's name its people.
        $clauses[] = "EXISTS ( SELECT 1 FROM {$affiliations} sa INNER JOIN {$contacts} so ON so.id = sa.organisation_id INNER JOIN {$contacts} sp ON sp.id = sa.person_id WHERE ( sa.person_id = c.id OR sa.organisation_id = c.id ) AND " . $policy->visible_where( 'so' ) . ' AND ' . $policy->visible_where( 'sp' ) . " AND ( LOWER(sa.role_title) LIKE %s ESCAPE '!' OR LOWER(so.display_name) LIKE %s ESCAPE '!' ) )";
        $args[] = $like;
        $args[] = $like;

        $visible_labels = $policy->visible_label_ids();
        if ( $visible_labels ) {
            $clauses[] = "EXISTS ( SELECT 1 FROM {$map} sm INNER JOIN {$labels} sl ON sl.id = sm.label_id WHERE sm.contact_id = c.id AND sm.label_id IN ( " . implode( ',', array_map( 'intval', $visible_labels ) ) . " ) AND LOWER(sl.label) LIKE %s ESCAPE '!' )";
            $args[] = $like;
        }

        return '( ' . implode( ' OR ', $clauses ) . ' )';
    }

    private function order_by( ?string $sort ): string {
        if ( 'updated' === $sort ) return 'c.updated_at DESC, c.id DESC';
        if ( 'due' === $sort ) return '( c.next_step_due IS NULL ) ASC, c.next_step_due ASC, LOWER(c.sort_name) ASC, c.id ASC';
        return 'LOWER(c.sort_name) ASC, c.id ASC';
    }

    /** @return array{items:array,total:int,page:int,per_page:int,has_more:bool,people:array} */
    private function empty_page( int $page, int $per_page ): array {
        return [ 'items' => [], 'total' => 0, 'page' => $page, 'per_page' => $per_page, 'has_more' => false, 'people' => [] ];
    }

    private function search_term( array $filters ): ?string {
        if ( ! isset( $filters['search'] ) || ! is_string( $filters['search'] ) ) return null;
        $term = trim( $filters['search'] );
        if ( $this->text_length( $term ) < 2 ) return null;
        return $this->text_length( $term ) > self::MAX_SEARCH ? $this->text_slice( $term, self::MAX_SEARCH ) : $term;
    }

    private function filter_string( array $filters, string $key ): ?string {
        if ( ! isset( $filters[ $key ] ) || ! is_scalar( $filters[ $key ] ) ) return null;
        $value = trim( (string) $filters[ $key ] );
        return '' === $value ? null : $value;
    }

    private function filter_int( array $filters, string $key, int $min, int $max, int $default ): int {
        if ( ! isset( $filters[ $key ] ) || ! is_numeric( $filters[ $key ] ) ) return $default;
        return max( $min, min( $max, (int) $filters[ $key ] ) );
    }

    /**
     * Prepare a statement assembled from fixed pieces. Every caller binds at
     * least its table name, so there is always a value to bind.
     *
     * @param array<int,int|string> $args
     */
    private function prepared( string $sql, array $args ): string {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The one wrapper: $sql comes from callers that pass fixed SQL, bound table names and placeholders.
        return (string) $wpdb->prepare( $sql, $args );
    }

    /**
     * The sort name a record gets from its name when it has none of its own:
     * the name, cut to what the sort column holds.
     */
    public static function sort_name_for( string $name ): string {
        return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::MAX_SORT_NAME ) : substr( $name, 0, self::MAX_SORT_NAME );
    }

    private function date_or_null( $value ): ?string {
        $value = null === $value ? '' : trim( (string) $value );
        return '' === $value ? null : $value;
    }

    private function text_length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
    }

    private function text_slice( string $value, int $length ): string {
        return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
    }

    private function lower( string $value ): string {
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value );
    }
}

