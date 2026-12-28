<?php
/** Shared-post presentation. A share never grants access to its original. */
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-tags.php';

function iarf_activity_course_id_from_tags( $tags ) {
    $course_ids = IARF_Course_Tags::course_ids( $tags );
    return $course_ids ? $course_ids[0] : 0;
}

function iarf_activity_share_course_id( $activity, $tags = null ) {
    if ( 'activity_share' !== (string) ( $activity->type ?? '' ) ) return 0;
    if ( null === $tags ) $tags = bp_activity_get_meta( (int) ( $activity->id ?? 0 ), 'iarf_activity_tags', true );
    return iarf_activity_course_id_from_tags( $tags );
}

/**
 * Also used on reads so existing shares do not need a database rewrite.
 * BuddyPress rebuilds an activity headline on every read, so the stored
 * English action is never reused: every variant is assembled from data.
 * Called on writes with an args object that has no id yet.
 */
function iarf_activity_share_action( $activity, $tags = null ) {
    if ( iarf_activity_share_course_id( $activity, $tags ) ) {
        $author = function_exists( 'bp_core_get_userlink' )
            ? bp_core_get_userlink( (int) $activity->user_id )
            : esc_html( bp_core_get_user_displayname( (int) $activity->user_id ) );
        /* translators: %s: member display name link. */
        return sprintf( __( '%s shared to a course.', 'iarf-network' ), $author );
    }

    $user_link = function_exists( 'bp_core_get_userlink' )
        ? bp_core_get_userlink( (int) $activity->user_id )
        : esc_html( bp_core_get_user_displayname( (int) $activity->user_id ) );
    $original = ! empty( $activity->secondary_item_id ) ? new BP_Activity_Activity( (int) $activity->secondary_item_id ) : null;
    // A share never grants access to its original, so name the original's author only to readers who may see it.
    $hidden = $original && ! empty( $original->id ) && function_exists( 'iarf_user_can_view_activity' )
        && ! iarf_user_can_view_activity( $original, get_current_user_id() );
    if ( ! $original || empty( $original->id ) || $hidden ) {
        /* translators: %s: member display name link. */
        return sprintf( __( '%s shared a post', 'iarf-network' ), $user_link );
    }
    $is_self_share = (int) $original->user_id === (int) $activity->user_id;
    $group = ( 'groups' === (string) ( $activity->component ?? '' ) && ! empty( $activity->item_id ) && function_exists( 'groups_get_group' ) )
        ? groups_get_group( (int) $activity->item_id )
        : null;

    if ( $group && ! empty( $group->id ) ) {
        $group_link = '<a href="' . esc_url( bp_get_group_url( $group ) ) . '">' . esc_html( stripslashes( (string) $group->name ) ) . '</a>';
        if ( $is_self_share ) {
            /* translators: 1: member display name link, 2: group name link. */
            return sprintf( __( '%1$s shared their post in the group %2$s', 'iarf-network' ), $user_link, $group_link );
        }
        /* translators: 1: member display name link, 2: original author display name link, 3: group name link. */
        return sprintf( __( '%1$s shared %2$s\'s post in the group %3$s', 'iarf-network' ), $user_link, bp_core_get_userlink( (int) $original->user_id ), $group_link );
    }

    if ( $is_self_share ) {
        /* translators: %s: member display name link. */
        return sprintf( __( '%s shared their post', 'iarf-network' ), $user_link );
    }
    /* translators: 1: member display name link, 2: original author display name link. */
    return sprintf( __( '%1$s shared %2$s\'s post', 'iarf-network' ), $user_link, bp_core_get_userlink( (int) $original->user_id ) );
}

/** Course, mention and author deliveries must deduplicate the same share. */
function iarf_activity_share_delivery_source_type( $activity ) {
    return iarf_activity_share_course_id( $activity ) ? 'course_activity' : 'activity';
}

/**
 * Resolve and render a share separately for each delivery recipient, not the
 * worker's logged-in user. Check every intermediate share before following it.
 * No recipient-specific content is cached or reused between recipients.
 *
 * The text preview prioritizes the original; HTML preserves the sharer's note
 * and attributes each original, including its own attachments and rich cards.
 */
function iarf_shared_post_notification_payload( $activity, $recipient_id, $include_html = true ) {
    $empty = [ 'html' => '', 'text' => '', 'preview_activity' => null, 'attachments' => [] ];
    $recipient_id = (int) $recipient_id;
    if ( ! function_exists( 'iarf_user_can_view_activity' ) || ! iarf_user_can_view_activity( $activity, $recipient_id ) ) return $empty;

    $chain = [ $activity ];
    $seen = [ (int) $activity->id => true ];
    $unavailable = false;
    $current = $activity;
    while ( 'activity_share' === (string) ( $current->type ?? '' ) ) {
        $original_id = (int) ( $current->secondary_item_id ?? 0 );
        if ( $original_id <= 0 || isset( $seen[$original_id] ) || count( $chain ) >= 8 ) {
            $unavailable = true;
            break;
        }
        $original = new BP_Activity_Activity( $original_id );
        if ( empty( $original->id ) || ! empty( $original->is_spam ) || ! iarf_user_can_view_activity( $original, $recipient_id ) ) {
            $unavailable = true;
            break;
        }
        $seen[$original_id] = true;
        $chain[] = $original;
        $current = $original;
    }

    $previous_user_id = get_current_user_id();
    $switch_user = function_exists( 'wp_set_current_user' ) && $previous_user_id !== $recipient_id;
    if ( $switch_user ) wp_set_current_user( $recipient_id );
    try {
        $html = '';
        $text = '';
        $preview_activity = null;
        $preview_attachments = [];
        foreach ( $chain as $index => $post ) {
            $content = (string) ( $post->content ?? '' );
            if ( function_exists( 'iarf_authorize_activity_inline_media_html' ) ) {
                $content = iarf_authorize_activity_inline_media_html( $content );
            }
            $attachments = function_exists( 'iarf_get_activity_attachments' ) ? iarf_get_activity_attachments( (int) $post->id ) : [];
            $post_text = iarf_clean_notification_snippet( $content );
            if ( '' === trim( $post_text ) && ! empty( $attachments ) ) $post_text = ( class_exists( 'IARF_Mail_Locale', false ) && IARF_Mail_Locale::in_mail_switch() ) ? __( 'Shared an attachment', 'iarf-network' ) : 'Shared an attachment';
            if ( '' !== trim( $post_text ) ) $text = $post_text;
            // Prefer the original's media, never metadata from an inaccessible post.
            if ( 0 === $index || ! empty( $attachments ) || '' !== trim( $content ) ) {
                $preview_activity = clone $post;
                $preview_activity->content = $content;
                $preview_attachments = $attachments;
            }
            if ( ! $include_html ) continue;
            $formatted = iarf_notification_content_has_card_shortcode( $content ) ? $content : wpautop( stripslashes( $content ) );
            $body = iarf_enrich_email_content( (int) $post->id, $formatted );
            if ( 0 === $index ) {
                if ( '' !== trim( $content ) || ! empty( $attachments ) ) $html .= $body;
            } else {
                $author = esc_html( bp_core_get_user_displayname( (int) $post->user_id ) );
                /* translators: %s: display name of the original post's author. */
                $original_label = sprintf( ( class_exists( 'IARF_Mail_Locale', false ) && IARF_Mail_Locale::in_mail_switch() ) ? __( '%s\'s original post:', 'iarf-network' ) : '%s\'s original post:', $author );
                $html .= "<div style='border-left:3px solid #D1D5DB; padding-left:16px; margin:16px 0;'><p><strong>{$original_label}</strong></p>{$body}</div>";
            }
        }
        if ( $unavailable ) {
            $notice = ( class_exists( 'IARF_Mail_Locale', false ) && IARF_Mail_Locale::in_mail_switch() ) ? __( 'The original post is unavailable or you do not have access to it.', 'iarf-network' ) : 'The original post is unavailable or you do not have access to it.';
            if ( $include_html ) $html .= '<p><em>' . esc_html( $notice ) . '</em></p>';
            if ( '' === trim( $text ) ) $text = $notice;
        }
        if ( '' === trim( $text ) ) $text = ( class_exists( 'IARF_Mail_Locale', false ) && IARF_Mail_Locale::in_mail_switch() ) ? __( 'Shared a post', 'iarf-network' ) : 'Shared a post';
        return [ 'html' => $html, 'text' => $text, 'preview_activity' => $preview_activity, 'attachments' => $preview_attachments ];
    } finally {
        if ( $switch_user ) wp_set_current_user( $previous_user_id );
    }
}
