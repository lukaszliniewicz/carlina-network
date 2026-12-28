<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Closes BuddyPress's own pages, feeds and AJAX lists.
 *
 * The app under /network/ replaces them and asks for an approved account.
 * BuddyPress leaves its versions open to anyone, RSS feeds of member posts
 * included.
 */
final class IARF_BuddyPress_Front_Door {
    private const DIRECTORIES = [ 'activity', 'groups', 'members' ];
    /** The tabs of a group that the app has under the same name. */
    private const GROUP_TABS = [ 'members', 'manage', 'tasks', 'events', 'meetings', 'roster' ];

    public static function register_hooks(): void {
        // Feed readers never sign in, so an open feed has only outside readers.
        add_filter( 'bp_activity_enable_feeds', '__return_false' );
        add_filter( 'bp_map_meta_caps', [ self::class, 'restrict_background_views' ], 10, 3 );
    }

    /**
     * Refuses BuddyPress's AJAX lists and embeds to anyone without an approved account.
     *
     * Pages are redirected instead, and the Network's REST policy covers the
     * BuddyPress routes, so the Network's own internal reads are left alone.
     *
     * @param mixed $caps Capabilities BuddyPress mapped.
     * @param mixed $cap Capability asked for.
     * @param mixed $user_id Account asking.
     * @return mixed
     */
    public static function restrict_background_views( $caps, $cap, $user_id ) {
        if ( 'bp_view' !== $cap || ! self::is_background_view() ) return $caps;
        return (int) $user_id > 0 && iarf_user_is_approved( (int) $user_id ) ? $caps : [ 'do_not_allow' ];
    }

    /**
     * The app address for the BuddyPress page being served, or an empty string.
     *
     * Reads the component and not bp_is_directory(), which BuddyPress sets only
     * after its feeds have been sent.
     */
    public static function app_url(): string {
        if ( function_exists( 'bp_is_user' ) && bp_is_user() ) {
            return home_url( '/network/members/' . bp_get_displayed_user_username() . '/' );
        }
        if ( function_exists( 'bp_is_group' ) && bp_is_group() ) {
            $action = (string) bp_current_action();
            // The old planning screen sat under the group's admin tab; the app keeps the roster on its own tab.
            if ( function_exists( 'bp_is_group_admin_screen' ) && bp_is_group_admin_screen( 'roster' ) ) {
                $action = 'roster';
            }
            $page = in_array( $action, self::GROUP_TABS, true ) ? $action . '/' : '';
            return home_url( '/network/groups/' . bp_get_current_group_slug() . '/' . $page );
        }
        $component = function_exists( 'bp_current_component' ) ? (string) bp_current_component() : '';
        return in_array( $component, self::DIRECTORIES, true ) ? home_url( "/network/$component/" ) : '';
    }

    private static function is_background_view(): bool {
        return wp_doing_ajax() || 0 === stripos( iarf_rest_served_route(), '/oembed/' );
    }
}
