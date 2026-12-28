<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Applies the shared account-approval decision at BuddyPress activity boundaries.
 */
class IARF_Activity_Approval_Guard {
    private bool $hooks_registered = false;
    private static int $signed_out_depth = 0;

    /**
     * Run $callback with activity reads filtered as a signed-out reader sees them, whoever the
     * current user is. Queued jobs run as whoever started the queue runner (an administrator's
     * wp-admin request, which skips the guard, or nobody under WP-Cron); inside this they read
     * the same either way. It can only narrow what is read.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function as_signed_out_reader( callable $callback ) {
        self::$signed_out_depth++;
        try {
            return $callback();
        } finally {
            self::$signed_out_depth--;
        }
    }

    public function register_hooks(): void {
        if ( $this->hooks_registered ) return;
        add_filter( 'bp_activity_get_where_conditions', [ $this, 'filter_where_conditions' ], 10, 1 );
        add_filter( 'bp_activity_user_can_read', [ $this, 'filter_activity_read' ], 10, 3 );
        add_filter( 'bp_activity_get', [ $this, 'filter_activity_results' ], PHP_INT_MAX, 2 );
        // A post opened on its own (its permalink, GET /buddypress/v1/activity/{id}) comes from
        // bp_activity_get_specific(), which returns the same shape under its own filter. Its
        // WHERE clause is already guarded; without this its replies came back unfiltered.
        add_filter( 'bp_activity_get_specific', [ $this, 'filter_activity_results' ], PHP_INT_MAX, 2 );
        $this->hooks_registered = true;
    }

    public function filter_where_conditions( $where ) {
        if ( ! is_array( $where ) ) return $where;
        if ( ! function_exists( 'iarf_activity_hidden_owner_ids' ) ) return $this->append_where_condition( $where, '1=0' );

        $viewer_id = $this->viewer_id();
        // BuddyPress posts "A and B are now friends" for everybody. Whose friend somebody is concerns the two of them.
        if ( ! $this->viewer_is_admin( $viewer_id ) ) {
            $where = $this->append_where_condition( $where, sprintf( "(a.component <> 'friends' OR (%1\$d > 0 AND %1\$d IN (a.user_id, a.secondary_item_id)))", $viewer_id ) );
        }

        $ids = iarf_activity_hidden_owner_ids( $viewer_id );
        if ( false === $ids ) return $this->append_where_condition( $where, '1=0' );
        if ( ! $ids ) return $where;

        return $this->append_where_condition( $where, 'a.user_id NOT IN (' . implode( ',', $ids ) . ')' );
    }

    public function filter_activity_read( $allowed, $viewer_id, $activity ) {
        if ( ! $allowed ) return $allowed;

        $owner_id = $this->activity_owner_id( $activity );
        if ( null === $owner_id ) return false;
        if ( ! function_exists( 'iarf_activity_owner_is_visible' ) ) return false;
        try {
            return iarf_activity_owner_is_visible( $owner_id, (int) $viewer_id );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    public function filter_activity_results( $result, $args = [] ) {
        if ( ! is_array( $result ) ) return $result;
        $viewer_id = $this->viewer_id();
        if ( $this->viewer_is_admin( $viewer_id ) ) return $result;
        if ( ! isset( $result['activities'] ) || ! is_array( $result['activities'] ) || ! $result['activities'] ) return $result;
        if ( ! function_exists( 'iarf_activity_owner_is_visible' ) ) return $this->clear_root_children( $result );

        $roots = $result['activities'];
        $node_count = 0;
        $authors = [];
        $path = [];
        try {
            foreach ( $roots as $root ) {
                if ( ! $this->inspect_node( $root, 0, $node_count, $authors, $path ) ) {
                    return $this->clear_root_children( $result );
                }
            }
            if ( $authors ) {
                if ( ! function_exists( 'cache_users' ) ) return $this->clear_root_children( $result );
                cache_users( array_values( array_unique( $authors ) ) );
            }

            $projected = [];
            $project_count = 0;
            foreach ( $roots as $key => $root ) {
                $copy = $this->project_root( $root, $viewer_id, $project_count );
                if ( null === $copy ) return $this->clear_root_children( $result );
                $projected[ $key ] = $copy;
            }
            $result['activities'] = $projected;
            return $result;
        } catch ( Throwable $error ) {
            return $this->clear_root_children( $result );
        }
    }

    private function viewer_id(): int {
        if ( self::$signed_out_depth > 0 ) return 0;
        return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
    }

    private function viewer_is_admin( int $viewer_id ): bool {
        return $viewer_id > 0
            && function_exists( 'iarf_user_is_site_administrator' )
            && iarf_user_is_site_administrator( $viewer_id );
    }

    private function append_where_condition( array $where, string $condition ): array {
        $base = 'iarf_activity_owner_approval';
        $key = $base;
        $suffix = 2;
        while ( array_key_exists( $key, $where ) ) $key = $base . '_' . $suffix++;
        $where[ $key ] = $condition;
        return $where;
    }

    private function normalize_id( $value ): ?int {
        if ( is_int( $value ) ) return $value;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;
        $digits = ltrim( $value, '0' );
        if ( '' === $digits ) return 0;
        $max = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $max ) || ( strlen( $digits ) === strlen( $max ) && strcmp( $digits, $max ) > 0 ) ) return null;
        return (int) $digits;
    }

    private function activity_owner_id( $activity ): ?int {
        if ( ! is_object( $activity ) || ! property_exists( $activity, 'user_id' ) ) return null;
        return $this->normalize_id( $activity->user_id );
    }

    /**
     * A post with no replies gets `children = false` when BuddyPress reads its "no replies"
     * marker from the object cache (`get_activity_comments()`), which a persistent
     * cache does on most requests. That is an empty thread, not a malformed one: treating it as
     * malformed would clear the replies of every post on the page for members. Null holds nothing either and is accepted the same way.
     */
    private function has_no_children( object $node ): bool {
        return ! property_exists( $node, 'children' ) || false === $node->children || null === $node->children;
    }

    private function valid_children_collection( array $children ): bool {
        if ( array_is_list( $children ) ) return true;
        foreach ( array_keys( $children ) as $key ) {
            $activity_id = $this->normalize_id( $key );
            if ( null === $activity_id || $activity_id <= 0 ) return false;
        }
        return true;
    }

    private function inspect_node( $node, int $depth, int &$node_count, array &$authors, array &$path ): bool {
        if ( ! is_object( $node ) || $depth > 20 || ++$node_count > 5000 ) return false;
        $owner_id = $this->activity_owner_id( $node );
        if ( null === $owner_id ) return false;
        if ( $owner_id > 0 ) $authors[] = $owner_id;

        $object_id = spl_object_id( $node );
        if ( isset( $path[ $object_id ] ) ) return false;
        $path[ $object_id ] = true;
        if ( ! $this->has_no_children( $node ) ) {
            if ( ! is_array( $node->children ) || ! $this->valid_children_collection( $node->children ) ) {
                unset( $path[ $object_id ] );
                return false;
            }
            foreach ( $node->children as $child ) {
                if ( ! $this->inspect_node( $child, $depth + 1, $node_count, $authors, $path ) ) {
                    unset( $path[ $object_id ] );
                    return false;
                }
            }
        }
        unset( $path[ $object_id ] );
        return true;
    }

    private function project_root( $root, int $viewer_id, int &$node_count ) {
        if ( ! is_object( $root ) || ++$node_count > 5000 ) return null;
        $copy = clone $root;
        if ( $this->has_no_children( $root ) ) return $copy;

        $children = [];
        foreach ( $root->children as $key => $child ) {
            $projected_child = $this->project_child( $child, $viewer_id, 1, $node_count );
            if ( false === $projected_child ) return null;
            if ( null !== $projected_child ) $children[ $key ] = $projected_child;
        }
        $copy->children = $children;
        return $copy;
    }

    private function project_child( $child, int $viewer_id, int $depth, int &$node_count ) {
        if ( ! is_object( $child ) || $depth > 20 || ++$node_count > 5000 ) return false;
        $owner_id = $this->activity_owner_id( $child );
        if ( null === $owner_id ) return false;
        if ( ! iarf_activity_owner_is_visible( $owner_id, $viewer_id ) ) return null;

        $copy = clone $child;
        if ( $this->has_no_children( $child ) ) return $copy;
        if ( ! is_array( $child->children ) || ! $this->valid_children_collection( $child->children ) ) return false;

        $children = [];
        foreach ( $child->children as $key => $grandchild ) {
            $projected_child = $this->project_child( $grandchild, $viewer_id, $depth + 1, $node_count );
            if ( false === $projected_child ) return false;
            if ( null !== $projected_child ) $children[ $key ] = $projected_child;
        }
        $copy->children = $children;
        return $copy;
    }

    private function clear_root_children( array $result ): array {
        if ( ! isset( $result['activities'] ) || ! is_array( $result['activities'] ) ) return $result;
        foreach ( $result['activities'] as $key => $root ) {
            if ( is_object( $root ) ) {
                $copy = clone $root;
                if ( property_exists( $copy, 'children' ) ) $copy->children = [];
                $result['activities'][ $key ] = $copy;
            } elseif ( is_array( $root ) && array_key_exists( 'children', $root ) ) {
                $root['children'] = [];
                $result['activities'][ $key ] = $root;
            }
        }
        return $result;
    }
}
