<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Group_Hierarchy_Service {
    const MAX_DEPTH = 5;
    const MAX_PARENTS = 2;
    /** Marks a direct grant that a promotion added to a member whose only membership was inherited. */
    const PROMOTION_SOURCE = 'promotion';

    private static $instance = null;
    private $sync_depth = 0;

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'groups_member_after_save', [ $this, 'handle_member_saved' ], 20, 1 );
        add_action( 'bp_groups_member_after_delete', [ $this, 'handle_member_deleted' ], 20, 2 );
        add_action( 'groups_member_after_remove', [ $this, 'handle_member_removed' ], 20, 1 );
        add_action( 'groups_delete_group', [ $this, 'handle_group_deleted' ], 20, 1 );
        add_action( 'deleted_user', [ $this, 'handle_user_deleted' ], 20, 1 );
        add_action( 'wpmu_delete_user', [ $this, 'handle_user_deleted' ], 20, 1 );
        add_action( 'init', [ $this, 'maybe_bootstrap_existing_hierarchies' ], 30 );
        add_action( 'iarf_group_hierarchy_reconcile', [ $this, 'reconcile_all' ] );

        if ( ! wp_next_scheduled( 'iarf_group_hierarchy_reconcile' ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'iarf_group_hierarchy_reconcile' );
        }
    }

    public function maybe_bootstrap_existing_hierarchies() {
        if ( ! function_exists( 'groups_get_groups' ) ) return;
        if ( get_option( 'iarf_group_hierarchy_bootstrapped' ) === '1' ) return;

        foreach ( $this->get_subgroup_ids() as $child_id ) {
            $this->seed_direct_grants( $child_id );
        }

        $this->reconcile_all();
        update_option( 'iarf_group_hierarchy_bootstrapped', '1' );
    }

    public function handle_member_saved( $member ) {
        if ( $this->is_syncing() || empty( $member->group_id ) || empty( $member->user_id ) ) return;

        $group_id = (int) $member->group_id;
        $user_id = (int) $member->user_id;

        if ( ! empty( $member->is_confirmed ) && empty( $member->is_banned ) ) {
            $this->add_grant( $group_id, $user_id, 'direct', 0 );
        }

        $this->sync_user_to_children( $group_id, $user_id );
    }

    public function handle_member_deleted( $user_id, $group_id ) {
        if ( $this->is_syncing() ) return;

        $user_id = (int) $user_id;
        $group_id = (int) $group_id;

        $this->drop_direct_grant( $group_id, $user_id );
        $this->ensure_effective_membership( $group_id, $user_id );
        $this->sync_user_to_children( $group_id, $user_id );
    }

    public function handle_member_removed( $member ) {
        if ( empty( $member->user_id ) || empty( $member->group_id ) ) return;
        $this->handle_member_deleted( (int) $member->user_id, (int) $member->group_id );
    }

    public function handle_group_deleted( $group_id ) {
        global $wpdb;

        $group_id = (int) $group_id;
        $children = $this->get_child_ids( $group_id );

        foreach ( $children as $child_id ) {
            $this->remove_parent_grants( $child_id, $group_id );
        }

        $edges_table = iarf_group_hierarchy_edges_table();
        $grants_table = iarf_group_hierarchy_grants_table();
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$edges_table} WHERE parent_group_id = %d OR child_group_id = %d",
            $group_id,
            $group_id
        ) );
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$grants_table} WHERE group_id = %d OR source_group_id = %d",
            $group_id,
            $group_id
        ) );

        foreach ( $children as $child_id ) {
            $this->sync_legacy_parent( $child_id );
            $this->sync_subgroup_type( $child_id );
        }
    }

    public function handle_user_deleted( $user_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();
        $wpdb->delete( $table, [ 'user_id' => (int) $user_id ], [ '%d' ] );
    }

    public function get_parent_ids( $group_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT parent_group_id
             FROM {$table}
             WHERE child_group_id = %d AND status = 'active'
             ORDER BY is_primary DESC, activated_at ASC, id ASC",
            (int) $group_id
        ) ) );
    }

    public function get_child_ids( $parent_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT child_group_id
             FROM {$table}
             WHERE parent_group_id = %d AND status = 'active'
             ORDER BY child_group_id ASC",
            (int) $parent_id
        ) ) );
    }

    public function get_visible_parents( $group_id, $user_id = 0 ) {
        return $this->summaries( $this->visible_ids( $this->get_parent_ids( $group_id ), $user_id ) );
    }

    public function get_visible_children( $parent_id, $user_id = 0 ) {
        return $this->summaries( $this->visible_ids( $this->get_child_ids( $parent_id ), $user_id ) );
    }

    /** A hidden group's name, slug and counts are for its members, its administrators and site administrators. */
    private function visible_to( $group_id, $user_id ) {
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        if ( ! $group || empty( $group->id ) ) return false;
        if ( $group->status !== 'hidden' ) return true;

        $user_id = (int) $user_id;
        return $user_id > 0 && (
            $this->is_site_admin( $user_id )
            || groups_is_user_member( $user_id, $group->id )
            || groups_is_user_admin( $user_id, $group->id )
        );
    }

    private function visible_ids( array $group_ids, $user_id ) {
        return array_values( array_filter( $group_ids, fn( $group_id ) => $this->visible_to( $group_id, $user_id ) ) );
    }

    private function summaries( array $group_ids ) {
        return array_values( array_filter( array_map( [ $this, 'get_group_summary' ], $group_ids ) ) );
    }

    public function get_subgroup_ids() {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return array_map( 'intval', $wpdb->get_col(
            "SELECT DISTINCT child_group_id FROM {$table} WHERE status = 'active' ORDER BY child_group_id ASC"
        ) );
    }

    public function get_group_summary( $group_id ) {
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        if ( ! $group || empty( $group->id ) ) return null;

        return [
            'id' => (int) $group->id,
            'name' => $group->name,
            'slug' => $group->slug,
            'status' => $group->status,
            'total_member_count' => (int) $group->total_member_count,
            'avatar' => class_exists( 'IARF_Group_Avatar_Derivative_Service' )
                ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $group->id, 'thumb' )
                : bp_core_fetch_avatar( [
                    'item_id' => $group->id,
                    'object' => 'group',
                    'type' => 'thumb',
                    'html' => false
                ] )
        ];
    }

    /**
     * The hierarchy as one viewer may see it: a hidden parent or subgroup, and
     * every request or relationship that names one, is left out for anyone else.
     */
    public function get_hierarchy_data( $group_id, $include_children = true, $include_membership_counts = true, $include_relationships = false, $viewer_id = null ) {
        $viewer_id = null === $viewer_id ? (int) get_current_user_id() : (int) $viewer_id;
        $parents = $this->get_visible_parents( $group_id, $viewer_id );
        $children = $include_children ? $this->get_visible_children( $group_id, $viewer_id ) : [];

        $data = [
            'is_subgroup' => ! empty( $parents ),
            'parent_group' => $parents[0] ?? null,
            'parent_groups' => $parents,
            'parent_count' => count( $parents ),
            'subgroups' => $children,
            'subgroup_count' => $include_children ? count( $children ) : count( $this->visible_ids( $this->get_child_ids( $group_id ), $viewer_id ) )
        ];

        if ( $include_membership_counts ) {
            $data['membership_counts'] = $this->get_membership_counts( $group_id );
        }

        if ( $include_relationships ) {
            $data['parent_relationships'] = array_values( array_filter(
                $this->get_parent_relationships( $group_id ),
                fn( $relationship ) => $this->visible_to( $relationship['parent_group']['id'], $viewer_id )
            ) );
            // This group's administrators answer the requests sent to it, so they see each one, a hidden group's included.
            $decides_requests = $viewer_id > 0 && groups_is_user_admin( $viewer_id, (int) $group_id );
            $data['incoming_parent_requests'] = array_values( array_filter(
                $this->get_incoming_parent_requests( $group_id ),
                fn( $request ) => $decides_requests || $this->visible_to( $request['child_group']['id'], $viewer_id )
            ) );
        }

        return $data;
    }

    public function get_parent_options( $child_id, $user_id = 0 ) {
        $user_id = (int) $user_id;
        $is_site_admin = $user_id && ( user_can( $user_id, 'manage_options' ) || is_super_admin( $user_id ) );
        $result = groups_get_groups( [
            'per_page' => -1,
            'show_hidden' => true,
            'populate_extras' => false,
            'orderby' => 'name',
            'order' => 'ASC'
        ] );

        $options = [];
        $current_parent_ids = $child_id ? $this->get_parent_ids( $child_id ) : [];
        $relationships = $child_id ? $this->get_relationship_status_map( $child_id ) : [];
        foreach ( $result['groups'] ?? [] as $group ) {
            if ( (int) $group->id === (int) $child_id ) continue;
            $is_current = in_array( (int) $group->id, $current_parent_ids, true );
            $can_see = $group->status === 'public'
                || groups_is_user_member( $user_id, $group->id )
                || groups_is_user_admin( $user_id, $group->id );
            if ( $user_id && ! $is_site_admin && ! $is_current && ! $can_see ) continue;
            if ( $child_id && ! $is_current && is_wp_error( $this->validate_parent( $child_id, $group->id ) ) ) continue;

            $summary = $this->get_group_summary( $group->id );
            if ( ! $summary ) continue;
            $summary['relationship_status'] = $relationships[(int) $group->id] ?? null;
            $options[] = $summary;
        }
        return array_values( array_filter( $options ) );
    }

    public function set_parent( $child_id, $parent_id, $created_by = 0 ) {
        // Compatibility adapter for older clients that still submit parent_group_id.
        $child_id = (int) $child_id;
        $parent_id = (int) $parent_id;

        if ( $parent_id === 0 ) {
            return $this->detach_parent( $child_id, $created_by );
        }

        return $this->request_parent( $child_id, $parent_id, $created_by );
    }

    public function detach_parent( $child_id, $actor_id = 0 ) {
        $child_id = (int) $child_id;
        foreach ( $this->get_parent_relationships( $child_id ) as $relationship ) {
            $removed = $this->remove_parent( $child_id, (int) $relationship['parent_group']['id'], $actor_id );
            if ( is_wp_error( $removed ) ) return $removed;
        }
        return $this->get_hierarchy_data( $child_id, true, true, true );
    }

    public function request_parent( $child_id, $parent_id, $actor_id = 0 ) {
        global $wpdb;

        $child_id = (int) $child_id;
        $parent_id = (int) $parent_id;
        $actor_id = (int) $actor_id;

        if ( ! $this->can_manage_child( $actor_id, $child_id ) ) {
            return new WP_Error( 'child_permission_denied', __( 'You must be an administrator of the child group.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $locked = $this->official_lock( $child_id, $actor_id );
        if ( null !== $locked ) return $locked;

        if ( ! $this->can_see_group( $actor_id, groups_get_group( [ 'group_id' => $parent_id ] ) ) ) {
            return new WP_Error( 'group_not_found', __( 'Parent or subgroup not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $existing = $this->get_relationship( $child_id, $parent_id );
        if ( $existing && $existing->status === 'active' ) {
            return $this->get_hierarchy_data( $child_id, true, true, true );
        }

        $validation = $this->validate_parent( $child_id, $parent_id );
        if ( is_wp_error( $validation ) ) return $validation;

        if ( $this->count_open_parent_relationships( $child_id, $parent_id ) >= self::MAX_PARENTS ) {
            return new WP_Error( 'too_many_parents', __( 'A group may have at most two parent groups.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $can_activate = $this->is_site_admin( $actor_id ) || groups_is_user_admin( $actor_id, $parent_id );
        $status = $can_activate ? 'active' : 'pending';
        $now = current_time( 'mysql', true );
        $table = iarf_group_hierarchy_edges_table();
        $is_primary = empty( $this->get_parent_ids( $child_id ) ) ? 1 : 0;

        $saved = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table}
                (parent_group_id, child_group_id, status, is_primary, requested_by, approved_by, created_at, activated_at, updated_at)
             VALUES (%d, %d, %s, %d, %d, %d, %s, NULLIF(%s, ''), %s)
             ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                is_primary = VALUES(is_primary),
                requested_by = VALUES(requested_by),
                approved_by = VALUES(approved_by),
                activated_at = VALUES(activated_at),
                updated_at = VALUES(updated_at)",
            $parent_id,
            $child_id,
            $status,
            $is_primary,
            $actor_id,
            $can_activate ? $actor_id : 0,
            $now,
            $can_activate ? $now : '',
            $now
        ) );

        if ( false === $saved ) {
            return new WP_Error( 'parent_save_failed', __( 'Could not save the parent relationship.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        if ( $this->count_open_parent_relationships( $child_id ) > self::MAX_PARENTS ) {
            $this->revoke_unapplied_relationship( $child_id, $parent_id );
            return new WP_Error( 'too_many_parents', __( 'A group may have at most two parent groups.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        if ( $can_activate ) {
            $post_validation = $this->validate_parent( $child_id, $parent_id );
            if ( is_wp_error( $post_validation ) ) {
                $this->revoke_unapplied_relationship( $child_id, $parent_id );
                return $post_validation;
            }
            $this->activate_parent_relationship( $child_id, $parent_id );
        }

        return $this->get_hierarchy_data( $child_id, true, true, true );
    }

    public function approve_parent( $child_id, $parent_id, $actor_id = 0 ) {
        global $wpdb;

        $child_id = (int) $child_id;
        $parent_id = (int) $parent_id;
        $actor_id = (int) $actor_id;
        $relationship = $this->get_relationship( $child_id, $parent_id );

        if ( ! $relationship || $relationship->status !== 'pending' ) {
            return new WP_Error( 'relationship_not_pending', __( 'This parent relationship is not pending.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        if ( ! $this->is_site_admin( $actor_id ) && ! groups_is_user_admin( $actor_id, $parent_id ) ) {
            if ( ! $this->can_see_group( $actor_id, groups_get_group( [ 'group_id' => $parent_id ] ) ) ) {
                return new WP_Error( 'relationship_not_pending', __( 'This parent relationship is not pending.', 'iarf-network' ), [ 'status' => 404 ] );
            }
            return new WP_Error( 'parent_permission_denied', __( 'You must be an administrator of the parent group.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $locked = $this->official_lock( $child_id, $actor_id );
        if ( null !== $locked ) return $locked;
        if ( count( $this->get_parent_ids( $child_id ) ) >= self::MAX_PARENTS ) {
            return new WP_Error( 'too_many_parents', __( 'A group may have at most two parent groups.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $validation = $this->validate_parent( $child_id, $parent_id );
        if ( is_wp_error( $validation ) ) return $validation;

        $table = iarf_group_hierarchy_edges_table();
        $now = current_time( 'mysql', true );
        $updated = $wpdb->update( $table, [
            'status' => 'active',
            'is_primary' => empty( $this->get_parent_ids( $child_id ) ) ? 1 : 0,
            'approved_by' => $actor_id,
            'activated_at' => $now,
            'updated_at' => $now
        ], [
            'child_group_id' => $child_id,
            'parent_group_id' => $parent_id,
            'status' => 'pending'
        ], [ '%s', '%d', '%d', '%s', '%s' ], [ '%d', '%d', '%s' ] );

        if ( false === $updated ) {
            return new WP_Error( 'parent_save_failed', __( 'Could not approve the parent relationship.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        if ( 0 === $updated ) {
            return new WP_Error( 'relationship_changed', __( 'This parent relationship changed before it could be approved.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        if ( count( $this->get_parent_ids( $child_id ) ) > self::MAX_PARENTS ) {
            $this->revoke_unapplied_relationship( $child_id, $parent_id );
            return new WP_Error( 'too_many_parents', __( 'A group may have at most two parent groups.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $post_validation = $this->validate_parent( $child_id, $parent_id );
        if ( is_wp_error( $post_validation ) ) {
            $this->revoke_unapplied_relationship( $child_id, $parent_id );
            return $post_validation;
        }

        $this->activate_parent_relationship( $child_id, $parent_id );
        return $this->decision_hierarchy( $child_id, $parent_id, $actor_id );
    }

    public function remove_parent( $child_id, $parent_id, $actor_id = 0 ) {
        global $wpdb;

        $child_id = (int) $child_id;
        $parent_id = (int) $parent_id;
        $actor_id = (int) $actor_id;
        $relationship = $this->get_relationship( $child_id, $parent_id );

        if ( ! $relationship || $relationship->status === 'revoked' ) {
            return new WP_Error( 'relationship_not_found', __( 'Parent relationship not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        if (
            ! $this->is_site_admin( $actor_id )
            && ! groups_is_user_admin( $actor_id, $child_id )
            && ! groups_is_user_admin( $actor_id, $parent_id )
        ) {
            if ( ! $this->can_see_group( $actor_id, groups_get_group( [ 'group_id' => $parent_id ] ) ) ) {
                return new WP_Error( 'relationship_not_found', __( 'Parent relationship not found.', 'iarf-network' ), [ 'status' => 404 ] );
            }
            return new WP_Error( 'relationship_permission_denied', __( 'You must administer either related group.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $table = iarf_group_hierarchy_edges_table();
        $updated = $wpdb->update( $table, [
            'status' => 'revoked',
            'is_primary' => 0,
            'updated_at' => current_time( 'mysql', true )
        ], [
            'child_group_id' => $child_id,
            'parent_group_id' => $parent_id,
            'status' => $relationship->status
        ], [ '%s', '%d', '%s' ], [ '%d', '%d', '%s' ] );

        if ( false === $updated ) {
            return new WP_Error( 'parent_save_failed', __( 'Could not remove the parent relationship.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        if ( 0 === $updated ) {
            return new WP_Error( 'relationship_changed', __( 'This parent relationship changed before it could be removed.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        if ( $relationship->status === 'active' ) {
            $this->remove_parent_grants( $child_id, $parent_id );
        }

        $this->sync_legacy_parent( $child_id );
        $this->sync_subgroup_type( $child_id );
        return $this->decision_hierarchy( $child_id, $parent_id, $actor_id );
    }

    public function validate_parent( $child_id, $parent_id ) {
        $child_id = (int) $child_id;
        $parent_id = (int) $parent_id;

        if ( ! $child_id || ! $parent_id || $child_id === $parent_id ) {
            return new WP_Error( 'invalid_parent', __( 'A group cannot be its own parent.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $child = groups_get_group( [ 'group_id' => $child_id ] );
        $parent = groups_get_group( [ 'group_id' => $parent_id ] );
        if ( ! $child || empty( $child->id ) || ! $parent || empty( $parent->id ) ) {
            return new WP_Error( 'group_not_found', __( 'Parent or subgroup not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        if ( $this->has_descendant( $child_id, $parent_id ) ) {
            return new WP_Error( 'hierarchy_cycle', __( 'This parent would create a group hierarchy cycle.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $levels = $this->get_max_ancestor_edges( $parent_id ) + 1 + $this->get_max_descendant_edges( $child_id ) + 1;
        if ( $levels > self::MAX_DEPTH ) {
            return new WP_Error( 'hierarchy_too_deep', __( 'Group hierarchies may be at most five levels deep.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        return true;
    }

    public function get_parent_relationships( $child_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE child_group_id = %d AND status IN ('active', 'pending')
             ORDER BY status = 'active' DESC, is_primary DESC, created_at ASC",
            (int) $child_id
        ) );

        return array_values( array_filter( array_map( function( $row ) {
            $parent = $this->get_group_summary( (int) $row->parent_group_id );
            if ( ! $parent ) return null;
            return [
                'id' => (int) $row->id,
                'status' => $row->status,
                'is_primary' => (bool) $row->is_primary,
                'requested_by' => (int) $row->requested_by,
                'approved_by' => (int) $row->approved_by,
                'created_at' => $row->created_at,
                'activated_at' => $row->activated_at,
                'parent_group' => $parent
            ];
        }, $rows ) ) );
    }

    public function get_incoming_parent_requests( $parent_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE parent_group_id = %d AND status = 'pending'
             ORDER BY created_at ASC",
            (int) $parent_id
        ) );

        return array_values( array_filter( array_map( function( $row ) {
            $child = $this->get_group_summary( (int) $row->child_group_id );
            if ( ! $child ) return null;
            return [
                'id' => (int) $row->id,
                'status' => $row->status,
                'requested_by' => (int) $row->requested_by,
                'created_at' => $row->created_at,
                'child_group' => $child
            ];
        }, $rows ) ) );
    }

    public function add_direct_grant( $group_id, $user_id ) {
        return $this->add_grant( (int) $group_id, (int) $user_id, 'direct', 0 );
    }

    /**
     * Runs a BuddyPress change of role. Its save changes no membership, so the save does not
     * add a direct grant; the promotion records its own grant.
     */
    public function change_role( callable $change ) {
        return $this->with_sync( $change );
    }

    /**
     * A promotion keeps its member in the group while the promotion lasts, even when the parent
     * group goes. A member whose only membership came from the parent is marked, so that taking the
     * promotion back returns them to that membership alone.
     */
    public function grant_promotion( $group_id, $user_id ) {
        $group_id = (int) $group_id;
        $user_id = (int) $user_id;
        if ( $this->has_direct_grant( $group_id, $user_id ) ) return;

        $inherited_only = $this->has_inherited_grant( $group_id, $user_id );
        $this->add_grant( $group_id, $user_id, 'direct', 0 );
        if ( $inherited_only ) {
            $this->add_grant( $group_id, $user_id, self::PROMOTION_SOURCE, 0 );
        }
    }

    /** Taking a promotion back drops the direct grant that the promotion added, and nothing else. */
    public function release_promotion( $group_id, $user_id ) {
        $group_id = (int) $group_id;
        $user_id = (int) $user_id;
        if ( ! $this->has_grant( $group_id, $user_id, self::PROMOTION_SOURCE, 0 ) ) return;

        $this->drop_direct_grant( $group_id, $user_id );
        $this->ensure_effective_membership( $group_id, $user_id );
        $this->sync_user_to_children( $group_id, $user_id );
    }

    public function has_direct_grant( $group_id, $user_id ) {
        return $this->has_grant( (int) $group_id, (int) $user_id, 'direct', 0 );
    }

    public function has_inherited_grant( $group_id, $user_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE group_id = %d AND user_id = %d AND source_type = 'parent' LIMIT 1",
            (int) $group_id,
            (int) $user_id
        ) );
    }

    public function get_member_source( $group_id, $user_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        $direct = $this->has_direct_grant( $group_id, $user_id );
        $source_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT source_group_id FROM {$table} WHERE group_id = %d AND user_id = %d AND source_type = 'parent'",
            (int) $group_id,
            (int) $user_id
        ) ) );

        $inherited_from = array_values( array_filter( array_map( [ $this, 'get_group_summary' ], $source_ids ) ) );
        if ( ! $direct && empty( $inherited_from ) && $this->is_effective_member( $group_id, $user_id ) ) {
            $direct = true;
        }

        return [
            'direct' => (bool) $direct,
            'inherited' => ! empty( $inherited_from ),
            'inherited_only' => ! $direct && ! empty( $inherited_from ),
            'inherited_from' => $inherited_from
        ];
    }

    public function remove_direct_member( $group_id, $user_id ) {
        $group_id = (int) $group_id;
        $user_id = (int) $user_id;

        if ( groups_is_user_creator( $user_id, $group_id ) ) {
            return new WP_Error( 'cannot_remove_creator', __( 'Cannot remove the group creator.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $source = $this->get_member_source( $group_id, $user_id );
        if ( $source['inherited_only'] ) {
            return new WP_Error(
                'inherited_member',
                __( 'This member is inherited from the parent group and cannot be removed here.', 'iarf-network' ),
                [ 'status' => 409 ]
            );
        }

        $this->drop_direct_grant( $group_id, $user_id );

        if ( $this->has_any_grant( $group_id, $user_id ) ) {
            return [ 'success' => true, 'still_member' => true, 'membership_source' => $this->get_member_source( $group_id, $user_id ) ];
        }

        $removed = $this->with_sync( function() use ( $group_id, $user_id ) {
            return groups_remove_member( $user_id, $group_id, get_current_user_id() );
        } );

        if ( ! $removed ) {
            return new WP_Error( 'remove_failed', __( 'Could not remove member.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $this->sync_user_to_children( $group_id, $user_id );
        return [ 'success' => true, 'still_member' => false ];
    }

    public function reconcile_all() {
        if ( ! function_exists( 'groups_get_groups' ) ) return;
        $this->remove_stale_parent_grants();
        $subgroup_ids = $this->get_subgroup_ids();

        foreach ( $subgroup_ids as $child_id ) {
            $this->sync_legacy_parent( $child_id );
            $this->sync_subgroup_type( $child_id );
            $this->reconcile_direct_grants( $child_id );
            foreach ( $this->get_parent_ids( $child_id ) as $parent_id ) {
                $this->sync_parent_members( $parent_id, $child_id );
            }
        }

        $typed = groups_get_groups( [
            'group_type' => 'subgroup',
            'per_page' => -1,
            'show_hidden' => true,
            'populate_extras' => false
        ] );
        foreach ( $typed['groups'] ?? [] as $group ) {
            if ( empty( $this->get_parent_ids( $group->id ) ) ) {
                bp_groups_remove_group_type( $group->id, 'subgroup' );
            }
        }
    }

    private function remove_stale_parent_grants() {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        $sources = $wpdb->get_results(
            "SELECT DISTINCT group_id, source_group_id FROM {$table} WHERE source_type = 'parent'"
        );

        foreach ( $sources as $source ) {
            if ( ! $this->has_active_relationship( (int) $source->group_id, (int) $source->source_group_id ) ) {
                $this->remove_parent_grants( (int) $source->group_id, (int) $source->source_group_id );
            }
        }
    }

    private function activate_parent_relationship( $child_id, $parent_id ) {
        if ( count( $this->get_parent_ids( $child_id ) ) === 1 ) {
            $this->seed_direct_grants( $child_id );
        }

        $this->sync_legacy_parent( $child_id );
        $this->sync_subgroup_type( $child_id );
        $this->sync_parent_members( $parent_id, $child_id );
    }

    private function revoke_unapplied_relationship( $child_id, $parent_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return false !== $wpdb->update( $table, [
            'status' => 'revoked',
            'is_primary' => 0,
            'updated_at' => current_time( 'mysql', true )
        ], [
            'child_group_id' => (int) $child_id,
            'parent_group_id' => (int) $parent_id
        ], [ '%s', '%d', '%s' ], [ '%d', '%d' ] );
    }

    private function sync_legacy_parent( $child_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();
        $parent_ids = $this->get_parent_ids( $child_id );
        $primary_parent_id = $parent_ids ? (int) $parent_ids[0] : 0;

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET is_primary = 0 WHERE child_group_id = %d AND status = 'active'",
            (int) $child_id
        ) );
        if ( $primary_parent_id ) {
            $wpdb->update( $table, [ 'is_primary' => 1 ], [
                'child_group_id' => (int) $child_id,
                'parent_group_id' => $primary_parent_id,
                'status' => 'active'
            ], [ '%d' ], [ '%d', '%d', '%s' ] );
        }

        groups_create_group( [ 'group_id' => (int) $child_id, 'parent_id' => $primary_parent_id ] );
    }

    private function sync_subgroup_type( $child_id ) {
        if ( $this->get_parent_ids( $child_id ) ) {
            bp_groups_set_group_type( $child_id, 'subgroup', true );
        } else {
            bp_groups_remove_group_type( $child_id, 'subgroup' );
        }
    }

    private function get_relationship( $child_id, $parent_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE child_group_id = %d AND parent_group_id = %d LIMIT 1",
            (int) $child_id,
            (int) $parent_id
        ) );
    }

    private function get_relationship_status_map( $child_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT parent_group_id, status FROM {$table}
             WHERE child_group_id = %d AND status IN ('active', 'pending')",
            (int) $child_id
        ) );
        $map = [];
        foreach ( $rows as $row ) {
            $map[(int) $row->parent_group_id] = $row->status;
        }
        return $map;
    }

    private function count_open_parent_relationships( $child_id, $exclude_parent_id = 0 ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE child_group_id = %d
               AND parent_group_id != %d
               AND status IN ('active', 'pending')",
            (int) $child_id,
            (int) $exclude_parent_id
        ) );
    }

    private function has_active_relationship( $child_id, $parent_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_edges_table();

        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE child_group_id = %d AND parent_group_id = %d AND status = 'active'
             LIMIT 1",
            (int) $child_id,
            (int) $parent_id
        ) );
    }

    /** A group that holds official records takes a parent only from a site administrator. */
    private function official_lock( $child_id, $actor_id ) {
        if ( ! class_exists( 'IARF_Group_Contacts_Official_Locks' ) ) return null;
        return IARF_Group_Contacts_Official_Locks::parent( (int) $child_id, (int) $actor_id );
    }

    private function is_site_admin( $user_id ) {
        return $user_id && ( user_can( $user_id, 'manage_options' ) || is_super_admin( $user_id ) );
    }

    /**
     * Whether a user may see a group as a parent candidate. The rule matches the
     * parent options list: public groups, groups the user belongs to, and every
     * group for a site administrator. Anyone else must be told that the group does
     * not exist, so a hidden group cannot be found by its ID.
     */
    private function can_see_group( $user_id, $group ) {
        if ( ! is_object( $group ) || empty( $group->id ) ) return false;
        if ( $this->is_site_admin( $user_id ) ) return true;
        if ( 'public' === $group->status ) return true;
        return (bool) $user_id && ( groups_is_user_member( $user_id, $group->id ) || groups_is_user_admin( $user_id, $group->id ) );
    }

    private function can_manage_child( $user_id, $child_id ) {
        return $this->is_site_admin( $user_id ) || groups_is_user_admin( $user_id, $child_id );
    }

    /**
     * The hierarchy that answers an approval or a removal. The subgroup's administrators get the
     * subgroup's; a parent administrator, who may decide a request to a hidden subgroup without
     * belonging to it, gets the parent's, so the answer carries nothing else of the subgroup.
     */
    private function decision_hierarchy( $child_id, $parent_id, $actor_id ) {
        $administers_child = $this->can_manage_child( (int) $actor_id, (int) $child_id );
        return $this->get_hierarchy_data( $administers_child ? (int) $child_id : (int) $parent_id, true, true, true );
    }

    private function has_descendant( $group_id, $candidate_id, $visited = [] ) {
        $group_id = (int) $group_id;
        $candidate_id = (int) $candidate_id;
        if ( $group_id === $candidate_id ) return true;
        if ( isset( $visited[$group_id] ) ) return false;
        $visited[$group_id] = true;

        foreach ( $this->get_child_ids( $group_id ) as $child_id ) {
            if ( $this->has_descendant( $child_id, $candidate_id, $visited ) ) return true;
        }
        return false;
    }

    private function get_max_ancestor_edges( $group_id, $visited = [] ) {
        $group_id = (int) $group_id;
        if ( isset( $visited[$group_id] ) ) return self::MAX_DEPTH;
        $visited[$group_id] = true;

        $max = 0;
        foreach ( $this->get_parent_ids( $group_id ) as $parent_id ) {
            $max = max( $max, 1 + $this->get_max_ancestor_edges( $parent_id, $visited ) );
        }
        return $max;
    }

    private function get_max_descendant_edges( $group_id, $visited = [] ) {
        $group_id = (int) $group_id;
        if ( isset( $visited[$group_id] ) ) return self::MAX_DEPTH;
        $visited[$group_id] = true;

        $max = 0;
        foreach ( $this->get_child_ids( $group_id ) as $child_id ) {
            $max = max( $max, 1 + $this->get_max_descendant_edges( $child_id, $visited ) );
        }
        return $max;
    }

    private function sync_parent_members( $parent_id, $child_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        $parent_users = $this->get_effective_member_ids( $parent_id );
        $granted_users = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$table} WHERE group_id = %d AND source_type = 'parent' AND source_group_id = %d",
            (int) $child_id,
            (int) $parent_id
        ) ) );

        foreach ( array_unique( array_merge( $parent_users, $granted_users ) ) as $user_id ) {
            $this->sync_user_to_child( $parent_id, $child_id, $user_id );
            $this->sync_user_to_children( $child_id, $user_id );
        }
    }

    private function sync_user_to_children( $parent_id, $user_id, $visited = [] ) {
        $parent_id = (int) $parent_id;
        if ( isset( $visited[$parent_id] ) ) return;
        $visited[$parent_id] = true;

        foreach ( $this->get_child_ids( $parent_id ) as $child_id ) {
            $this->sync_user_to_child( $parent_id, $child_id, $user_id );
            $this->sync_user_to_children( $child_id, $user_id, $visited );
        }
    }

    private function sync_user_to_child( $parent_id, $child_id, $user_id ) {
        if ( $this->is_effective_member( $parent_id, $user_id ) ) {
            $this->add_grant( $child_id, $user_id, 'parent', $parent_id );
        } else {
            $this->delete_grant( $child_id, $user_id, 'parent', $parent_id );
        }

        $this->ensure_effective_membership( $child_id, $user_id );
    }

    private function ensure_effective_membership( $group_id, $user_id ) {
        $has_grant = $this->has_any_grant( $group_id, $user_id );
        $is_member = $this->is_effective_member( $group_id, $user_id );

        if ( $has_grant && ! $is_member ) {
            return $this->with_sync( function() use ( $group_id, $user_id ) {
                return $this->add_effective_membership_silently( $group_id, $user_id );
            } );
        }

        if ( ! $has_grant && $is_member ) {
            if ( groups_is_user_creator( $user_id, $group_id ) ) {
                $this->add_grant( $group_id, $user_id, 'direct', 0 );
                return true;
            }
            return $this->with_sync( function() use ( $group_id, $user_id ) {
                return $this->remove_effective_membership_silently( $group_id, $user_id );
            } );
        }

        return true;
    }

    private function add_effective_membership_silently( $group_id, $user_id ) {
        if ( groups_check_user_has_invite( $user_id, $group_id ) ) {
            groups_delete_invite( $user_id, $group_id );
        }
        if ( groups_check_for_membership_request( $user_id, $group_id ) ) {
            groups_delete_membership_request( 0, $user_id, $group_id );
        }
        if ( $this->is_effective_member( $group_id, $user_id ) ) {
            return true;
        }

        $member = new BP_Groups_Member();
        $member->group_id = (int) $group_id;
        $member->user_id = (int) $user_id;
        $member->inviter_id = 0;
        $member->is_admin = 0;
        $member->is_mod = 0;
        $member->user_title = '';
        $member->date_modified = bp_core_current_time();
        $member->is_confirmed = 1;

        return (bool) $member->save();
    }

    private function remove_effective_membership_silently( $group_id, $user_id ) {
        $member = new BP_Groups_Member( (int) $user_id, (int) $group_id );
        return (bool) $member->remove();
    }

    private function reconcile_direct_grants( $group_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        $user_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$table} WHERE group_id = %d AND source_type = 'direct'",
            (int) $group_id
        ) ) );

        foreach ( $user_ids as $user_id ) {
            $this->ensure_effective_membership( $group_id, $user_id );
            $this->sync_user_to_children( $group_id, $user_id );
        }
    }

    private function remove_parent_grants( $child_id, $parent_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        $user_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$table} WHERE group_id = %d AND source_type = 'parent' AND source_group_id = %d",
            (int) $child_id,
            (int) $parent_id
        ) ) );

        foreach ( $user_ids as $user_id ) {
            $this->delete_grant( $child_id, $user_id, 'parent', $parent_id );
            $this->ensure_effective_membership( $child_id, $user_id );
            $this->sync_user_to_children( $child_id, $user_id );
        }
    }

    private function seed_direct_grants( $group_id ) {
        foreach ( $this->get_effective_member_ids( $group_id ) as $user_id ) {
            if ( ! $this->has_any_grant( $group_id, $user_id ) ) {
                $this->add_grant( $group_id, $user_id, 'direct', 0 );
            }
        }
    }

    private function get_effective_member_ids( $group_id ) {
        global $wpdb;
        $bp = buddypress();

        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$bp->groups->table_name_members} WHERE group_id = %d AND is_confirmed = 1 AND is_banned = 0",
            (int) $group_id
        ) ) );
    }

    private function is_effective_member( $group_id, $user_id ) {
        global $wpdb;
        $bp = buddypress();

        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$bp->groups->table_name_members} WHERE group_id = %d AND user_id = %d AND is_confirmed = 1 AND is_banned = 0 LIMIT 1",
            (int) $group_id,
            (int) $user_id
        ) );
    }

    private function get_membership_counts( $group_id ) {
        global $wpdb;
        $bp = buddypress();
        $table = iarf_group_hierarchy_grants_table();

        $inherited_only = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT parent_grants.user_id)
             FROM {$table} parent_grants
             INNER JOIN {$bp->groups->table_name_members} effective_members
               ON effective_members.group_id = parent_grants.group_id
              AND effective_members.user_id = parent_grants.user_id
              AND effective_members.is_confirmed = 1
              AND effective_members.is_banned = 0
             LEFT JOIN {$table} direct_grants
               ON direct_grants.group_id = parent_grants.group_id
              AND direct_grants.user_id = parent_grants.user_id
              AND direct_grants.source_type = 'direct'
             WHERE parent_grants.group_id = %d
               AND parent_grants.source_type = 'parent'
               AND direct_grants.id IS NULL",
            (int) $group_id
        ) );

        $total = count( $this->get_effective_member_ids( $group_id ) );

        return [
            'direct' => max( 0, $total - $inherited_only ),
            'inherited' => $inherited_only,
            'total' => $total
        ];
    }

    private function add_grant( $group_id, $user_id, $source_type, $source_group_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        return false !== $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$table} (group_id, user_id, source_type, source_group_id, created_at)
             VALUES (%d, %d, %s, %d, %s)",
            (int) $group_id,
            (int) $user_id,
            sanitize_key( $source_type ),
            (int) $source_group_id,
            current_time( 'mysql', true )
        ) );
    }

    /** The direct grant and the promotion marker that goes with it are always removed together. */
    private function drop_direct_grant( $group_id, $user_id ) {
        $this->delete_grant( $group_id, $user_id, 'direct', 0 );
        $this->delete_grant( $group_id, $user_id, self::PROMOTION_SOURCE, 0 );
    }

    private function delete_grant( $group_id, $user_id, $source_type, $source_group_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        return false !== $wpdb->delete( $table, [
            'group_id' => (int) $group_id,
            'user_id' => (int) $user_id,
            'source_type' => sanitize_key( $source_type ),
            'source_group_id' => (int) $source_group_id
        ], [ '%d', '%d', '%s', '%d' ] );
    }

    private function has_grant( $group_id, $user_id, $source_type, $source_group_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE group_id = %d AND user_id = %d AND source_type = %s AND source_group_id = %d LIMIT 1",
            (int) $group_id,
            (int) $user_id,
            sanitize_key( $source_type ),
            (int) $source_group_id
        ) );
    }

    private function has_any_grant( $group_id, $user_id ) {
        global $wpdb;
        $table = iarf_group_hierarchy_grants_table();

        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE group_id = %d AND user_id = %d LIMIT 1",
            (int) $group_id,
            (int) $user_id
        ) );
    }

    private function is_syncing() {
        return $this->sync_depth > 0;
    }

    private function with_sync( $callback ) {
        $this->sync_depth++;
        try {
            return call_user_func( $callback );
        } finally {
            $this->sync_depth--;
        }
    }
}
