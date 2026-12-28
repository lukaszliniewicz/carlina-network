<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Who may receive an event's meeting links.
 *
 * Every output that can carry a join link reads the event through project():
 * the page, the REST responses, the schema, the .ics download and the Google
 * link. An approved member may have the links, and anyone may for an event
 * marked as not needing a sign-in. Everyone else may not, including a
 * signed-in account that is not approved.
 *
 * A withheld link leaves the address out of the object itself, so no output
 * built from it can carry the address. Hiding a button in the browser is not
 * enough.
 */
final class IARF_Cal_Meeting_Links {

    /**
     * Whether the viewer may receive the event's links.
     *
     * @param object $event            Event row or display object.
     * @param bool   $viewer_is_member Whether the viewer is an approved member.
     * @return bool
     */
    public static function may_join( $event, $viewer_is_member ) {
        return ! empty( $event->login_not_required ) || (bool) $viewer_is_member;
    }

    /**
     * Remove the meeting links from an object the viewer may not have them through.
     *
     * A withheld link sets join_requires_sign_in, so the page can offer a
     * sign-in in place of the join. Sessions are cleared the same way, because a
     * session can carry its parent's link.
     *
     * @param object $event            Event display object, changed in place.
     * @param bool   $viewer_is_member Whether the viewer is an approved member.
     * @return object
     */
    public static function project( $event, $viewer_is_member ) {
        if ( ! is_object( $event ) || self::may_join( $event, $viewer_is_member ) ) {
            return $event;
        }

        // Only a stored link is withheld. An empty field keeps the value it was stored with.
        if ( ! empty( $event->online_link ) || ! empty( $event->override_link ) ) {
            $event->join_requires_sign_in = true;
            $event->online_link           = '';
            $event->override_link         = '';
        }

        if ( isset( $event->sessions ) && is_array( $event->sessions ) ) {
            foreach ( $event->sessions as $session ) {
                self::project( $session, $viewer_is_member );
            }
        }

        return $event;
    }
}
