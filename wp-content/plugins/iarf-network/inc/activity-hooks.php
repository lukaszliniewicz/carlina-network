<?php
/**
 * Activity Hooks - REST Filtering & Meta Propagation
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/services/activity/class-activity-buddypress-write-adapter.php';
require_once __DIR__ . '/services/activity/class-activity-buddypress-read-adapter.php';
IARF_Activity_Thread_Fence::register_hooks();
IARF_Activity_BuddyPress_Write_Adapter::register_hooks();
IARF_Activity_BuddyPress_Read_Adapter::register_hooks();

/**
 * Avoid WordPress target-hint permission probes that omit the activity ID.
 *
 * WordPress 7.0 probes every REST response's self link to infer allowed methods.
 * BuddyPress 14.5.0 passes that incomplete request to its item permission check,
 * causing repeated warnings while serializing activity collections.
 */
function iarf_add_bp_activity_target_hints( $links, $activity ) {
    if ( isset( $links['self'] ) && is_array( $links['self'] ) ) {
        $links['self']['targetHints'] = [
            'allow' => [ 'GET' ],
        ];
    }

    return $links;
}
add_filter( 'bp_rest_activity_prepare_links', 'iarf_add_bp_activity_target_hints', 10, 2 );

/**
 * Let members put more than one link in a post or reply in the feed.
 *
 * BuddyPress applies WordPress's limit for public comments (Settings > Discussion, two links
 * by default) to posts and replies in the feed, counts every address in the markup, images
 * included, and refuses the whole post at that number. Administrators are exempt, so only
 * ordinary members ever met it: a recommended book carries its cover and its link, a
 * recommended video its link and its player, and the feed answered "Could not create activity".
 *
 * The limit is lifted only while BuddyPress checks an activity before it is saved, and only
 * where iarf_activity_link_limit_lifted() allows it. BuddyPress's own word hold runs at the same
 * point, so a word on the site's moderation list still refuses the post, as the disallowed list does.
 */
add_filter( 'pre_option_comment_max_links', 'iarf_activity_no_link_limit_while_saving' );

/**
 * The value BuddyPress reads as its link limit. Zero means no limit, and it applies only while
 * an activity is being checked before it is saved.
 *
 * @param mixed $preset The value another filter has set for the option, or false.
 * @return mixed
 */
function iarf_activity_no_link_limit_while_saving( $preset ) {
    if ( ! doing_action( 'bp_activity_before_save' ) || ! iarf_activity_link_limit_lifted() ) {
        return $preset;
    }

    return 0;
}

function iarf_activity_link_limit_lifted(): bool {
    /**
     * Whether members may put more than two links in a post or reply in the feed. This is on by default; a site
     * that wants BuddyPress's limit returns false. The word hold stays, and BuddyPress also matches the
     * moderation words against the author's display name, e-mail address, website, IP address and browser
     * string, so a post is held for those too.
     */
    return (bool) apply_filters( 'iarf_activity_link_limit_lifted', true );
}

/**
 * Whether BuddyPress refused a post or reply for a word on the site's moderation or disallowed list
 * (Settings > Discussion). It gives the reason only to a caller that asks with error_type wp_error.
 */
function iarf_activity_held_by_site_words( WP_Error $refusal ): bool {
    return in_array( $refusal->get_error_code(), [ 'bp_moderation_word_match', 'bp_moderation_disallowed_key_match' ], true );
}

/**
 * The answer to a member whose post or reply the word lists refuse. The sentence names the author's
 * own details too, because a word there holds everything they write.
 */
function iarf_activity_site_words_error(): WP_Error {
    return new WP_Error(
        'activity_held_by_site_words',
        __( 'This could not be published because your text, name, email address or website contains a word that this site does not allow.', 'iarf-network' ),
        [ 'status' => 422 ]
    );
}

/**
 * Activity types that members write themselves: posts and group topics (activity_update),
 * shares of posts, courses and Library items (activity_share), opinion and scheduling
 * polls, recommendations and group meetings. Replies stay threaded under their post.
 * Task changes, joins, friendships, profile and avatar updates, course and Library
 * additions and calendar announcements are system activity and stay out.
 *
 * @return string[]
 */
function iarf_activity_discussion_types(): array {
    return [
        'activity_update',
        'activity_share',
        'iarf_poll',
        'new_scheduling_poll',
        'new_recommendation',
        'new_group_meeting',
    ];
}

/**
 * Narrow BuddyPress activity query arguments to member discussions.
 *
 * Only the action list changes: BuddyPress REST puts the group, component, user and
 * secondary IDs in the same `filter` array, and replacing it outright dropped them.
 * An explicit `type` request is kept to its discussion types.
 *
 * @param array<string,mixed> $args bp_activity_get() arguments.
 * @return array<string,mixed>
 */
function iarf_activity_discussion_args( array $args ): array {
    $filter    = is_array( $args['filter'] ?? null ) ? $args['filter'] : [];
    $types     = iarf_activity_discussion_types();
    $requested = $filter['action'] ?? [];
    if ( is_string( $requested ) ) {
        $requested = array_filter( array_map( 'trim', explode( ',', $requested ) ) );
    }
    if ( is_array( $requested ) && [] !== $requested ) {
        $types = array_values( array_intersect( $types, $requested ) );
        // Nothing requested is a discussion: match no type rather than every type.
        if ( [] === $types ) $types = [ 'iarf_no_discussion_type' ];
    }
    $filter['action'] = $types;
    $args['filter']   = $filter;
    return $args;
}

/**
 * Allow filtering activity by 'tag', 'theme', 'iarf_topic_title' or 'display_scope'
 */
add_filter( 'bp_rest_activity_get_items_query_args', function( $args, $request ) {
    // 1. Tag Filtering
    $tag = $request->get_param( 'tag' );
    if ( ! empty( $tag ) ) {
        $meta_query = isset($args['meta_query']) ? $args['meta_query'] : [];
        // Tags are stored as one comma-separated string, some with spaces after the commas, so the tag must be a whole entry of it.
        $meta_query[] = [
            'key'     => 'iarf_activity_tags',
            'value'   => '(^|,)[[:space:]]*' . preg_quote( (string) $tag, '~' ) . '[[:space:]]*(,|$)',
            'compare' => 'REGEXP'
        ];
        $args['meta_query'] = $meta_query;
    }

    // 2. Discussion Scope: only what members wrote (see iarf_activity_discussion_args()).
    if ( 'discussion' === $request->get_param( 'display_scope' ) ) {
        $args = iarf_activity_discussion_args( $args );
    }

    // 3. Theme Filtering
    $theme = $request->get_param( 'theme' );
    if ( ! empty( $theme ) ) {
        $meta_query = isset($args['meta_query']) ? $args['meta_query'] : [];
        if ( $theme === 'general' ) {
            $meta_query[] = [
                'key'     => 'iarf_theme_slug',
                'compare' => 'NOT EXISTS'
            ];
        } else {
            $meta_query[] = [
                'key'     => 'iarf_theme_slug',
                'value'   => sanitize_key( $theme ),
                'compare' => '='
            ];
        }
        $args['meta_query'] = $meta_query;
    }

    // 4. Topic Filtering
    $topic = $request->get_param( 'iarf_topic_title' );
    if ( ! empty( $topic ) ) {
        $meta_query = isset($args['meta_query']) ? $args['meta_query'] : [];
        $meta_query[] = [
            'key'     => 'iarf_topic_title',
            'value'   => $topic,
            'compare' => '='
        ];
        $args['meta_query'] = $meta_query;
    }

    return $args;
}, 30, 2 );

/**
 * Ensure comments inherit the topic of their parent post
 */
function iarf_propagate_topic_to_comment($comment_content, $user_id, $activity_id, $comment_id) {
    $topic_title = bp_activity_get_meta($activity_id, 'iarf_topic_title', true);

    if ($topic_title) {
        bp_activity_update_meta($comment_id, 'iarf_topic_title', $topic_title);
    }
}
add_action('bp_activity_posted_comment', 'iarf_propagate_topic_to_comment', 10, 4);

/** Adapt the standard BuddyPress posted hooks; retain the legacy four-argument bridge above. */
function iarf_propagate_topic_to_posted_comment( $comment_id, $args, $activity ) {
    if ( ! is_array( $args ) || (int) $comment_id <= 0 || (int) ( $args['activity_id'] ?? 0 ) <= 0 ) return;
    iarf_propagate_topic_to_comment(
        '',
        (int) ( $args['user_id'] ?? 0 ),
        (int) $args['activity_id'],
        (int) $comment_id
    );
}
add_action( 'bp_activity_comment_posted', 'iarf_propagate_topic_to_posted_comment', 10, 3 );
add_action( 'bp_activity_comment_posted_notification_skipped', 'iarf_propagate_topic_to_posted_comment', 10, 3 );

/**
 * Auto-Sync Topic Index on Activity Create/Edit
 */
add_action('bp_activity_after_save', function($activity) {
    if ( function_exists('iarf_trigger_index_sync_for_activity') ) {
        iarf_trigger_index_sync_for_activity( $activity->id );
    }
}, 10, 1);

/**
 * Defer Recalculation on Deletion to ensure DB reflects final state
 */
add_action( 'bp_before_activity_delete', 'iarf_schedule_topic_recalc_for_deleted_activities', 10, 1 );

add_action('iarf_async_recalc_topic', function($title, $group_id) {
    $title = sanitize_text_field( (string) $title );
    $group_id = (int) $group_id;
    if ( $title === '' ) return;

    if ( function_exists('iarf_recalculate_topic_index') ) {
        iarf_recalculate_topic_index( $title, $group_id );
    }

    if (
        $group_id > 0
        && function_exists( 'iarf_topic_access_get_root_activity_id' )
        && function_exists( 'iarf_topic_access_delete_topic' )
    ) {
        $root_id = (int) iarf_topic_access_get_root_activity_id( $group_id, $title );
        if ( $root_id <= 0 ) {
            iarf_topic_access_delete_topic( $group_id, $title );
        }
    }
}, 10, 2);

/**
 * Fix for BuddyPress Activity & Messages HTML being stripped
 */
function iarf_allow_rich_text_tags( $allowedtags ) {
    if ( function_exists('iarf_allowed_activity_tags') ) {
        return iarf_allowed_activity_tags( $allowedtags );
    }
    
    // Fallback if helpers aren't fully loaded
    $allowedtags['span'] = array(
        'class' => true,
        'style' => true,
        'data-id' => true,
        'data-type' => true,
        'data-label' => true,
        'data-denotation-char' => true,
    );
    $allowedtags['div'] = array(
        'class' => true,
        'style' => true,
        'contenteditable' => true,
    );
    $allowedtags['p'] = array(
        'class' => true,
        'style' => true,
    );
    $allowedtags['br'] = array();
    
    return $allowedtags;
}

add_filter( 'bp_activity_allowed_tags', 'iarf_allow_rich_text_tags', 20 );
add_filter( 'bp_messages_allowed_tags', 'iarf_allow_rich_text_tags', 20 );
