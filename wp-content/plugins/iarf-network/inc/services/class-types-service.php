<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Types_Service {

    public function get_member_types() {
        $custom = $this->custom_types('iarf_member_types');
        $all = bp_get_member_types([], 'objects');
        $data = [];
        foreach($all as $slug => $obj) {
            $is_custom = isset($custom[$slug]);
            $show_label = $is_custom ? (bool)($custom[$slug]['show_label'] ?? false) : (isset($obj->show_label) ? (bool)$obj->show_label : false);
            $data[] = [
                'slug' => $slug,
                'name' => $obj->labels['name'],
                'singular_name' => isset($obj->labels['singular_name']) ? $obj->labels['singular_name'] : $obj->labels['name'],
                'show_label' => $show_label,
                'is_custom' => $is_custom,
                'member_count' => count($this->member_type_member_ids($slug))
            ];
        }
        return $data;
    }

    /**
     * Creating a type never replaces one. An explicit slug already in use is refused, and without a slug
     * the name gives one that is free. Changing a type sends `update` with its existing slug.
     */
    public function save_member_type($params) {
        $name = sanitize_text_field($params['name'] ?? '');
        if ('' === $name) return new WP_Error('missing', 'Name required', ['status'=>400]);
        $singular_name = !empty($params['singular_name']) ? sanitize_text_field($params['singular_name']) : $name;
        $show_label = !empty($params['show_label']);
        $requested = sanitize_key($params['slug'] ?? '');

        if (!empty($params['update'])) {
            if ('' === $requested || !$this->member_type_is_registered($requested)) {
                return new WP_Error('invalid_type', 'Member type does not exist', ['status'=>404]);
            }
            $slug = $requested;
        } elseif ('' !== $requested) {
            if ($this->member_type_slug_taken($requested)) {
                return new WP_Error('slug_taken', 'A member type with this slug already exists.', ['status'=>409]);
            }
            $slug = $requested;
        } else {
            $slug = $this->free_slug($name, 'member-type', fn($candidate) => $this->member_type_slug_taken($candidate));
            if (is_wp_error($slug)) return $slug;
        }

        $types = $this->custom_types('iarf_member_types');
        $types[$slug] = [
            'name' => $name,
            'singular_name' => $singular_name,
            'show_label' => $show_label
        ];
        update_option('iarf_member_types', $types);
        return ['success'=>true, 'slug'=>$slug];
    }

    /** Removes the type from its members and from the site, then reports how many members it was removed from. */
    public function delete_member_type($slug) {
        $slug = sanitize_key((string) $slug);
        $custom = $this->custom_types('iarf_member_types');
        if ('' === $slug || !isset($custom[$slug])) {
            return new WP_Error('invalid_type', 'Only a custom member type can be deleted.', ['status'=>404]);
        }

        $member_ids = $this->member_type_member_ids($slug);
        foreach ($member_ids as $user_id) {
            bp_remove_member_type($user_id, $slug);
        }
        if ([] !== $this->member_type_member_ids($slug)) {
            return new WP_Error('delete_failed', 'Some members could not be updated, so the member type was kept. Try again.', ['status'=>500]);
        }

        $term = $this->member_type_term($slug);
        if (null !== $term && true !== wp_delete_term($term->term_id, bp_get_member_type_tax_name())) {
            return new WP_Error('delete_failed', 'The member type could not be removed.', ['status'=>500]);
        }

        unset($custom[$slug]);
        update_option('iarf_member_types', $custom);
        return ['success'=>true, 'members'=>count($member_ids)];
    }

    public function get_type_members($slug) {
        $tax = bp_get_member_type_tax_name();
        $term = get_term_by('slug', $slug, $tax);
        if ( ! $term ) return [];

        $user_ids = get_objects_in_term( $term->term_id, $tax );
        if ( empty( $user_ids ) || is_wp_error( $user_ids ) ) return [];

        $users = [];
        $user_query = new WP_User_Query([
            'include' => $user_ids,
            'orderby' => 'display_name',
            'fields' => ['ID', 'display_name', 'user_email']
        ]);

        if ( ! empty( $user_query->results ) ) {
            foreach($user_query->results as $u) {
                $users[] = [
                    'id' => $u->ID,
                    'name' => $u->display_name,
                    'email' => $u->user_email,
                    'avatar' => get_avatar_url($u->ID)
                ];
            }
        }
        return $users;
    }

    public function set_type_members($slug, $params) {
        $user_id = isset($params['user_id']) ? (int) $params['user_id'] : 0;
        $action = isset($params['action']) ? $params['action'] : ''; 
        
        if ( ! $user_id || ! get_userdata( $user_id ) ) return new WP_Error( 'invalid_user', 'Valid User ID is required', [ 'status' => 400 ] );
        if ( ! bp_get_member_type_object( $slug ) ) return new WP_Error( 'invalid_type', 'Member type does not exist', [ 'status' => 404 ] );
        
        if($action === 'add') {
            $result = bp_set_member_type($user_id, $slug, true); 
            if ( is_wp_error( $result ) || false === $result ) return new WP_Error( 'bp_error', 'Failed to set member type', [ 'status' => 500 ] );
        } elseif($action === 'remove') {
            $result = bp_remove_member_type($user_id, $slug);
            if ( is_wp_error( $result ) ) return new WP_Error( 'bp_error', 'Failed to remove member type', [ 'status' => 500 ] );
        } else {
            return new WP_Error( 'invalid_action', 'Action must be add or remove', [ 'status' => 400 ] );
        }
        return ['success'=>true];
    }

    public function get_group_types() {
        $custom = $this->custom_types('iarf_group_types');
        $all = bp_groups_get_group_types([], 'objects');
        $data = [];
        foreach($all as $slug => $obj) {
            $is_custom = isset($custom[$slug]);
            $data[] = [
                'slug' => $slug,
                'name' => $obj->labels['name'],
                'is_custom' => $is_custom || in_array( $slug, [ 'archived', 'subgroup' ], true ),
                'is_system' => in_array( $slug, [ 'archived', 'subgroup' ], true ),
                'group_count' => count($this->group_type_group_ids($slug))
            ];
        }
        return $data;
    }

    /** Creating a group type never replaces one: an explicit slug in use is refused, and without one the name gives a free slug. */
    public function save_group_type($params) {
        $name = sanitize_text_field($params['name'] ?? '');
        if ('' === $name) return new WP_Error('missing', 'Name required', ['status'=>400]);
        $requested = sanitize_key($params['slug'] ?? '');
        if (in_array($requested, ['archived', 'subgroup'], true)) return new WP_Error('reserved', 'This group type is managed by the system', ['status'=>400]);

        if ('' !== $requested) {
            if ($this->group_type_slug_taken($requested)) {
                return new WP_Error('slug_taken', 'A group type with this slug already exists.', ['status'=>409]);
            }
            $slug = $requested;
        } else {
            $slug = $this->free_slug($name, 'group-type', fn($candidate) => $this->group_type_slug_taken($candidate));
            if (is_wp_error($slug)) return $slug;
        }

        $types = $this->custom_types('iarf_group_types');
        $types[$slug] = [ 'name' => $name, 'singular_name' => $name ];
        update_option('iarf_group_types', $types);
        return ['success'=>true, 'slug'=>$slug];
    }

    /** Removes the type from every group that carries it, then from the site. */
    public function delete_group_type($slug) {
        if(in_array($slug, ['archived', 'subgroup'], true)) return new WP_Error('reserved', 'Cannot delete system type', ['status'=>400]);
        $slug = sanitize_key((string) $slug);
        $custom = $this->custom_types('iarf_group_types');
        if ('' === $slug || !isset($custom[$slug])) {
            return new WP_Error('invalid_type', 'Only a custom group type can be deleted.', ['status'=>404]);
        }

        $group_ids = $this->group_type_group_ids($slug);
        foreach ($group_ids as $group_id) {
            bp_groups_remove_group_type($group_id, $slug);
        }
        if ([] !== $this->group_type_group_ids($slug)) {
            return new WP_Error('delete_failed', 'Some groups could not be updated, so the group type was kept. Try again.', ['status'=>500]);
        }

        unset($custom[$slug]);
        update_option('iarf_group_types', $custom);
        return ['success'=>true, 'groups'=>count($group_ids)];
    }

    /** Member IDs carrying a member type, from its term. */
    private function member_type_member_ids(string $slug): array {
        $term = $this->member_type_term($slug);
        if (null === $term) return [];
        $ids = get_objects_in_term($term->term_id, bp_get_member_type_tax_name());
        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    private function member_type_term(string $slug): ?WP_Term {
        if ('' === $slug) return null;
        $term = get_term_by('slug', $slug, bp_get_member_type_tax_name());
        return $term instanceof WP_Term ? $term : null;
    }

    private function member_type_is_registered(string $slug): bool {
        return isset($this->custom_types('iarf_member_types')[$slug]) || !empty(bp_get_member_type_object($slug));
    }

    /** A term left by an earlier delete still holds its members, so its slug stays taken. */
    private function member_type_slug_taken(string $slug): bool {
        return $this->member_type_is_registered($slug) || null !== $this->member_type_term($slug);
    }

    /** Group IDs carrying a group type, hidden groups included. */
    private function group_type_group_ids(string $slug): array {
        if ('' === $slug) return [];
        $groups = groups_get_groups(['group_type' => $slug, 'per_page' => -1, 'show_hidden' => true]);
        return array_map(static fn($group) => (int) $group->id, $groups['groups'] ?? []);
    }

    private function group_type_slug_taken(string $slug): bool {
        return isset($this->custom_types('iarf_group_types')[$slug])
            || !empty(bp_groups_get_group_type_object($slug))
            || [] !== $this->group_type_group_ids($slug);
    }

    /** A slug from the name that nothing uses yet, numbered when the plain one is taken. */
    private function free_slug(string $name, string $fallback, callable $taken) {
        $base = sanitize_key(sanitize_title($name));
        if ('' === $base) $base = $fallback;
        $slug = $base;
        for ($number = 2; $taken($slug) && $number <= 100; $number++) {
            $slug = $base . '-' . $number;
        }
        return $taken($slug) ? new WP_Error('slug_taken', 'No free slug is left for this name.', ['status'=>409]) : $slug;
    }

    private function custom_types(string $option): array {
        $types = get_option($option, []);
        return is_array($types) ? $types : [];
    }

    public function get_type_groups($slug) {
        $groups_query = groups_get_groups([
            'group_type' => $slug,
            'per_page' => -1,
            'show_hidden' => true
        ]);
        
        $data = [];
        if ( !empty($groups_query['groups']) ) {
            foreach($groups_query['groups'] as $g) {
                $data[] = [
                    'id' => $g->id,
                    'name' => $g->name,
                    'status' => $g->status,
                    'avatar' => class_exists( 'IARF_Group_Avatar_Derivative_Service' )
                        ? IARF_Group_Avatar_Derivative_Service::get_group_avatar_url( $g->id, 'thumb' )
                        : bp_core_fetch_avatar(['item_id' => $g->id, 'object' => 'group', 'type' => 'thumb', 'html' => false])
                ];
            }
        }
        return $data;
    }

    public function set_type_groups($slug, $params) {
        if ( $slug === 'subgroup' ) {
            return new WP_Error( 'managed_type', 'Subgroup labels are managed by group hierarchy settings.', [ 'status' => 400 ] );
        }

        $group_id = isset($params['group_id']) ? (int) $params['group_id'] : 0;
        $action = isset($params['action']) ? $params['action'] : '';
        
        if ( ! $group_id ) return new WP_Error( 'invalid_group', 'Group ID required', [ 'status' => 400 ] );

        if($action === 'add') {
            bp_groups_set_group_type($group_id, $slug, true);
        } elseif($action === 'remove') {
            bp_groups_remove_group_type($group_id, $slug);
        }
        return ['success'=>true];
    }
}
