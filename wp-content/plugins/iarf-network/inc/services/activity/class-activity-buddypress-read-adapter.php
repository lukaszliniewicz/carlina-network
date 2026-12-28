<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Native reads honor Network's canonical audience, including outside localisation. */
final class IARF_Activity_BuddyPress_Read_Adapter {
    public static function register_hooks(): void {
        // BuddyPress's hook order is allowed, user_id, activity (not activity, user_id).
        add_filter( 'bp_activity_user_can_read', [ self::class, 'can_read' ], PHP_INT_MAX, 3 );
        add_filter( 'rest_post_dispatch', [ self::class, 'denied_response' ], PHP_INT_MAX, 3 );
    }

    public static function can_read( $allowed, $user_id, $activity ): bool {
        if ( true !== $allowed ) return false;
        if ( ! is_object( $activity ) ) return false;
        $actor = filter_var( $user_id, FILTER_VALIDATE_INT );
        if ( false === $actor || $actor < 0 || empty( $activity->id ) || ! function_exists( 'iarf_user_can_view_activity' ) ) return false;
        try {
            // This canonical predicate resolves the root and already owns course,
            // group, author, moderator, meeting and shared-topic exceptions.
            return true === iarf_user_can_view_activity( $activity, $actor );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    public static function denied_response( $response, $server, $request ) {
        if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request ) return $response;
        if ( 'GET' !== $request->get_method() || ! preg_match( '#^/buddypress/v1/activity/\d+/?$#D', $request->get_route() ) ) return $response;
        if ( $response->get_status() >= 400 && $response->get_status() < 500 ) {
            $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
            $response->header( 'Vary', 'Authorization, Cookie', false );
        }
        return $response;
    }
}
