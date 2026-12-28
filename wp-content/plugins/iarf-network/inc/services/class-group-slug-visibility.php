<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Opens a hidden group by its address for the people who may know it exists.
 *
 * The group page asks BuddyPress's collection route for one slug. In 14.5.7
 * that route leaves hidden groups out for everyone but community moderators,
 * after its own query filter has run, so a member could no longer open the page
 * of a hidden group. BuddyPress's rule stays in force unless its own visibility
 * check lets the current user see every hidden group asked for.
 */
final class IARF_Group_Slug_Visibility {
    /** @var array<int, string>|null Slugs whose next group query may include hidden groups. */
    private static $admitted = null;

    /**
     * @param array<string, mixed> $args Group query arguments with a `slug` list.
     * @return array<string, mixed>
     */
    public static function prepare( array $args ): array {
        self::$admitted = null;
        $slugs = self::slugs( $args );
        if ( [] !== $slugs && self::may_see_hidden( $slugs ) ) {
            self::$admitted = $slugs;
            add_filter( 'bp_before_groups_get_groups_parse_args', [ self::class, 'admit' ] );
        }
        return $args;
    }

    /**
     * Applies to the one query it was prepared for, then removes itself.
     *
     * @param mixed $args Group query arguments.
     * @return mixed
     */
    public static function admit( $args ) {
        if ( ! is_array( $args ) || self::slugs( $args ) !== self::$admitted ) {
            return $args;
        }
        remove_filter( 'bp_before_groups_get_groups_parse_args', [ self::class, 'admit' ] );
        self::$admitted = null;
        $args['show_hidden'] = true;
        $args['status__not_in'] = array_values( array_diff( wp_parse_list( $args['status__not_in'] ?? [] ), [ 'hidden' ] ) );
        return $args;
    }

    /** @param array<int, string> $slugs */
    private static function may_see_hidden( array $slugs ): bool {
        $hidden = false;
        foreach ( $slugs as $slug ) {
            $group_id = (int) groups_get_id( $slug );
            $group = $group_id > 0 ? groups_get_group( $group_id ) : null;
            if ( ! $group || 'hidden' !== $group->status ) {
                continue;
            }
            if ( ! $group->is_visible ) {
                return false;
            }
            $hidden = true;
        }
        return $hidden;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, string>
     */
    private static function slugs( array $args ): array {
        return array_values( array_filter( array_map( 'strval', (array) ( $args['slug'] ?? [] ) ), 'strlen' ) );
    }
}
