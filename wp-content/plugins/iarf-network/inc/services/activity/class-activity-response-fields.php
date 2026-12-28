<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The stored fields of an activity that a REST response may repeat.
 *
 * BuddyPress joins the author's account to each activity it loads, email address and
 * login name included, and hangs the replies under `children` in the same form. Neither
 * is for readers; responses give replies as `comments`.
 */
final class IARF_Activity_Response_Fields {
    /**
     * @param object $activity Activity as BuddyPress loads it.
     * @return array<string, mixed>
     */
    public static function from( $activity ): array {
        $fields = get_object_vars( $activity );
        unset( $fields['user_email'], $fields['user_login'], $fields['children'] );
        return $fields;
    }
}
