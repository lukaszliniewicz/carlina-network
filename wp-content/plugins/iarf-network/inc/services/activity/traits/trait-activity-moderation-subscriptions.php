<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pinning, flattening, notification settings, likes, themes, and moderation permission endpoints.
 *
 * Composed into IARF_Activity_Service to preserve the established REST-facing API.
 */
trait IARF_Activity_Moderation_Subscriptions_Trait {
public function set_pinned_activity($request) {
    $activity_id = (int) $request->get_param('activity_id');
    $context = $request->get_param('context');
    $group_id = (int) $request->get_param('group_id');

    if ( $activity_id > 0 ) {
        $activity = new BP_Activity_Activity( $activity_id );
        if ( empty( $activity->id ) || ! empty( $activity->is_spam ) ) {
            return new WP_Error( 'not_found', 'Activity not found.', [ 'status' => 404 ] );
        }

        if (
            $context === 'site'
            && ! iarf_user_can_view_activity( $activity, 0 )
        ) {
            return new WP_Error( 'invalid_pinned_activity', 'Only public activity can be pinned site-wide.', [ 'status' => 400 ] );
        }

        if (
            $context === 'group'
            && (
                (string) $activity->component !== 'groups'
                || (int) $activity->item_id !== $group_id
                || ! iarf_user_can_view_activity( $activity, get_current_user_id() )
            )
        ) {
            return new WP_Error( 'invalid_pinned_activity', 'Pinned activity must belong to this group.', [ 'status' => 400 ] );
        }
    }

    if ( $context === 'site' ) {
        if ( $activity_id > 0 ) {
            update_option('iarf_site_pinned_activity_id', $activity_id);
        } else {
            delete_option('iarf_site_pinned_activity_id');
        }
    } elseif ( $context === 'group' && $group_id ) {
        if ( $activity_id > 0 ) {
            groups_update_groupmeta($group_id, 'iarf_pinned_activity_id', $activity_id);
        } else {
            groups_delete_groupmeta($group_id, 'iarf_pinned_activity_id');
        }
    } else {
        return new WP_Error('invalid_context', 'Invalid context provided', ['status' => 400]);
    }

    return ['success' => true];
}

public function get_pinned_activity($request) {
    $context = $request->get_param('context');
    $group_id = (int) $request->get_param('group_id');
    $activity_id = 0;

    if ( $context === 'site' ) {
        $activity_id = (int) get_option('iarf_site_pinned_activity_id');
    } elseif ( $context === 'group' && $group_id ) {
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'not_found', 'Group not found.', [ 'status' => 404 ] );
        }
        if ( ! iarf_user_has_full_group_access( get_current_user_id(), $group_id ) ) {
            return new WP_Error( 'rest_forbidden', 'You cannot view this group.', [ 'status' => 403 ] );
        }
        $activity_id = (int) groups_get_groupmeta($group_id, 'iarf_pinned_activity_id', true);
    } else {
        return new WP_Error( 'invalid_context', 'A valid pin context is required.', [ 'status' => 400 ] );
    }

    if ( ! $activity_id ) {
        return rest_ensure_response(null);
    }

    $canonical = new BP_Activity_Activity( $activity_id );
    if (
        empty( $canonical->id )
        || ! iarf_user_can_view_activity( $canonical, get_current_user_id() )
        || ( $context === 'group' && ( (string) $canonical->component !== 'groups' || (int) $canonical->item_id !== $group_id ) )
    ) {
        return rest_ensure_response(null);
    }

    $activities = bp_activity_get([
        'in' => [$activity_id],
        'show_hidden' => true,
        'display_comments' => 'threaded'
    ]);

    if ( empty($activities['activities']) ) {
        return rest_ensure_response(null);
    }

    $activity = $activities['activities'][0];

    return rest_ensure_response($this->format_activity_tree_for_response($activity));
}

public function toggle_activity_subscription( $request ) {
    $user_id = get_current_user_id();
    $params = $request->get_json_params();
    $activity_id = isset($params['id']) ? (int)$params['id'] : 0;

    if ( ! $activity_id ) return new WP_Error('missing_id', 'ID required', ['status'=>400]);

    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) {
        return new WP_Error('not_found', 'Activity not found', ['status' => 404]);
    }

    $root_id = ( $activity->type === 'activity_comment' && ! empty( $activity->item_id ) )
        ? (int) $activity->item_id
        : (int) $activity->id;

    $root_activity = new BP_Activity_Activity( $root_id );
    if ( empty( $root_activity->id ) ) {
        return new WP_Error('not_found', 'Root activity not found', ['status' => 404]);
    }

    if ( $root_activity->component === 'groups' && ! empty( $root_activity->item_id ) ) {
        $group_id = (int) $root_activity->item_id;
        $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );

        if ( ! empty( $topic_title ) ) {
            $can_access = iarf_can_view_group_topic( $user_id, $group_id, $topic_title );
        } else {
            $can_access = iarf_user_has_full_group_access( $user_id, $group_id );
        }

        if ( ! $can_access ) {
            return new WP_Error('rest_forbidden', 'You do not have access to this discussion.', ['status' => 403]);
        }
    }

    $subscribers = bp_activity_get_meta( $root_id, 'iarf_activity_subscribers', true );
    if ( ! is_array( $subscribers ) ) $subscribers = [];

    $is_subscribed = false;

    if ( in_array( $user_id, $subscribers ) ) {
        // Unsubscribe
        $subscribers = array_values( array_diff( $subscribers, [$user_id] ) );
        $is_subscribed = false;
    } else {
        // Subscribe
        $subscribers[] = $user_id;
        $is_subscribed = true;
    }

    bp_activity_update_meta( $root_id, 'iarf_activity_subscribers', $subscribers );

    return ['success' => true, 'is_subscribed' => $is_subscribed];
}

public function move_flatten_activity($request) {
    global $wpdb;
    $bp = buddypress();
    $params = $request->get_json_params();
    $store = new IARF_Activity_Move_Store( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
    return $store->move( (int) $request['id'], sanitize_text_field( $params['topic'] ?? '' ), get_current_user_id() );
}

public function set_activity_notify_all($request) {
    return $this->mutation_coordinator()->run_for_activity( (int) $request['id'], function () use ( $request ) {
        return $this->set_activity_notify_all_admitted( $request );
    }, null, false );
}

private function set_activity_notify_all_admitted($request) {
    $requested_id = (int) $request['id'];
    $params = $request->get_json_params() ?: [];
    if ( ! array_key_exists( 'enabled', $params ) ) {
        return new WP_Error(
            'notify_all_enabled_required',
            'The enabled boolean is required; this endpoint is an idempotent setter, not a toggle.',
            [ 'status' => 400, 'path' => '/enabled' ]
        );
    }
    $enabled = (bool) $params['enabled'];

    $activity = new BP_Activity_Activity( $requested_id );
    if ( empty( $activity->id ) ) {
        return new WP_Error( 'not_found', 'Activity not found.', [ 'status' => 404 ] );
    }

    $root_id = $requested_id;
    $resolved_from_reply = false;
    if ( 'activity_comment' === (string) $activity->type ) {
        $root_id = (int) $activity->item_id;
        $resolved_from_reply = true;
        $activity = new BP_Activity_Activity( $root_id );
        if ( empty( $activity->id ) ) {
            return new WP_Error( 'missing_root', 'The reply root activity no longer exists.', [ 'status' => 409 ] );
        }
    }

    $group_id = 'groups' === $activity->component ? (int) $activity->item_id : 0;
    if ( ! is_user_logged_in() || ( ! current_user_can( 'manage_options' ) && ( $group_id <= 0 || ! groups_is_user_admin( get_current_user_id(), $group_id ) ) ) ) return new WP_Error( 'rest_forbidden', 'You cannot change this activity policy.', [ 'status' => 403 ] );

    $effective_state = static function( $root ) {
        $explicit = (bool) bp_activity_get_meta( (int) $root->id, '_iarf_notify_all', true );
        $topic_forced = false;
        $topic_title = (string) bp_activity_get_meta( (int) $root->id, 'iarf_topic_title', true );
        if ( ! $explicit && 'groups' === (string) $root->component && (int) $root->item_id > 0 && '' !== $topic_title ) {
            $notify_topics = groups_get_groupmeta( (int) $root->item_id, 'iarf_notify_all_topics', true );
            $topic_forced = is_array( $notify_topics ) && in_array( $topic_title, $notify_topics, true );
        }
        return [
            'explicit'     => $explicit,
            'topic_forced' => $topic_forced,
            'effective'    => $explicit || $topic_forced,
        ];
    };

    $before = $effective_state( $activity );
    $requested_mode = $enabled ? 'notify_all' : 'normal';
    bp_activity_update_meta( $root_id, '_iarf_notification_mode_requested', $requested_mode );
    if ( $enabled ) {
        bp_activity_update_meta( $root_id, '_iarf_notify_all', 1 );
    } else {
        bp_activity_delete_meta( $root_id, '_iarf_notify_all' );
    }
    $after = $effective_state( $activity );

    return [
        'success'             => true,
        'requested_id'        => $requested_id,
        'root_id'             => $root_id,
        'resolved_from_reply' => $resolved_from_reply,
        'requested_mode'      => $requested_mode,
        'before'              => $before,
        'after'               => $after,
        'is_notify_all'       => (bool) $after['effective'],
        'notifications_sent'  => 0,
    ];
}

public function set_activity_theme($request) {
    return $this->mutation_coordinator()->run_for_activity( (int) $request['id'], function () use ( $request ) {
        return $this->set_activity_theme_admitted( $request );
    } );
}

private function set_activity_theme_admitted($request) {
    global $wpdb;
    $bp = buddypress();
    $activity_id = (int) $request['id'];
    $params = $request->get_json_params();
    $new_theme = sanitize_key($params['theme'] ?? '');

    $activity = new BP_Activity_Activity($activity_id);
    if (empty($activity->id)) return new WP_Error('not_found', 'Activity not found', ['status' => 404]);

    // If it's a comment, target the root activity
    $root_id = $activity_id;
    if ($activity->type === 'activity_comment') {
        $root_id = $activity->item_id;
        $activity = new BP_Activity_Activity($root_id); // Re-fetch root to get accurate component/item_id
        if ( empty( $activity->id ) ) {
            return new WP_Error( 'missing_root', 'The reply root activity no longer exists.', [ 'status' => 409 ] );
        }
    }

    $topic_title = bp_activity_get_meta($root_id, 'iarf_topic_title', true);
    $group_id = ($activity->component === 'groups') ? $activity->item_id : 0;
    if ( ! is_user_logged_in() || ( ! current_user_can( 'manage_options' ) && ( $group_id <= 0 || ! groups_is_user_admin( get_current_user_id(), (int) $group_id ) ) ) ) return new WP_Error( 'rest_forbidden', 'You cannot change this activity theme.', [ 'status' => 403 ] );
    $resolved_theme = $this->resolve_activity_theme(
        [ 'type' => (string) $activity->type, 'theme' => $new_theme ],
        [ 'group_id' => (int) $group_id, 'root_activity' => $activity ]
    );
    if ( is_wp_error( $resolved_theme ) ) return $resolved_theme;
    $clean_new_theme = (string) ( $resolved_theme['slug'] ?? '' );

    // 1. Update the theme for the root post
    if ( '' === $clean_new_theme ) {
        bp_activity_delete_meta($root_id, 'iarf_theme_slug');
    } else {
        bp_activity_update_meta($root_id, 'iarf_theme_slug', $clean_new_theme);
    }

    // 2. Safely update all activities sharing this topic title in this context to keep things tidy
    if ($topic_title) {
        $sql = $wpdb->prepare("
            SELECT a.id FROM {$bp->activity->table_name} a
            JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
            WHERE a.component = %s AND a.item_id = %d
            AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s
        ", $activity->component, $activity->item_id, $topic_title);

        $activity_ids = $wpdb->get_col($sql);
        if (!empty($activity_ids)) {
            foreach ($activity_ids as $act_id) {
                if ($act_id == $root_id) continue;
                if ( '' === $clean_new_theme ) {
                    bp_activity_delete_meta($act_id, 'iarf_theme_slug');
                } else {
                    bp_activity_update_meta($act_id, 'iarf_theme_slug', $clean_new_theme);
                }
            }
        }

        // 3. Keep the index synced
        $wpdb->update( $wpdb->prefix . 'iarf_topics_index',
            ['theme_slug' => $clean_new_theme],
            ['title' => $topic_title, 'group_id' => $group_id]
        );
    }

    // Clear cache for root post
    wp_cache_delete($root_id, 'bp_activity');

    // Re-trigger the background index sync to be completely certain everything lines up
    if ( function_exists('iarf_trigger_index_sync_for_activity') ) {
        iarf_trigger_index_sync_for_activity( $root_id );
    }

    return ['success' => true, 'theme' => $resolved_theme];
}

public function get_theme_subscriptions($request) {
    $user_id = get_current_user_id();
    $subs = get_user_meta($user_id, 'iarf_theme_subscriptions', true);
    return rest_ensure_response(is_array($subs) ? $subs : []);
}

public function get_activity_likes($request) {
    $activity_id = (int)$request['id'];
    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) {
        return new WP_Error( 'not_found', 'Activity not found.', [ 'status' => 404 ] );
    }
    if ( ! iarf_user_can_view_activity( $activity, get_current_user_id() ) ) {
        return new WP_Error( 'rest_forbidden', 'You cannot view these reactions.', [ 'status' => 403 ] );
    }

    $favoriters = bp_activity_get_meta( $activity_id, 'iarf_favoriters', true );
    if ( ! is_array( $favoriters ) ) return rest_ensure_response([]);

    $users = [];
    foreach( $favoriters as $uid ) {
        $u = get_userdata($uid);
        if ($u) {
            $users[] = [
                'id' => $uid,
                'name' => $u->display_name,
                'slug' => $u->user_nicename,
                'avatar' => get_avatar_url($uid, ['size' => 48])
            ];
        }
    }
    return rest_ensure_response($users);
}

public function toggle_theme_subscription($request) {
    $user_id = get_current_user_id();
    $params = $request->get_json_params();

    $context = sanitize_text_field($params['context'] ?? '');
    $slug = sanitize_text_field($params['slug'] ?? '');

    if (empty($context) || empty($slug)) return new WP_Error('invalid', 'Missing data', ['status'=>400]);

    $key = $context . ':' . $slug;
    $subs = get_user_meta($user_id, 'iarf_theme_subscriptions', true);
    if (!is_array($subs)) $subs = [];

    $is_subscribed = false;

    if (in_array($key, $subs)) {
        $subs = array_values(array_diff($subs, [$key]));
    } else {
        $subs[] = $key;
        $is_subscribed = true;
    }

    update_user_meta($user_id, 'iarf_theme_subscriptions', $subs);
    return ['success' => true, 'is_subscribed' => $is_subscribed];
}

public function can_delete_topic_permissions($request) {
    if ( ! is_user_logged_in() ) return false;

    // The same reading as the handler and the route policy: the group a request
    // is admitted for is the group it deletes in. Refuse an unreadable or
    // contradictory request outright, administrators included.
    $topic = IARF_Topic_Delete_Request::read( $request );
    if ( is_wp_error( $topic ) ) return $topic;

    if ( current_user_can('manage_options') ) return true;

    return $topic['group_id'] > 0 && (bool) groups_is_user_admin( get_current_user_id(), $topic['group_id'] );
}

public function check_pin_permissions($request) {
    $context = $request->get_param('context');
    $group_id = $request->get_param('group_id');
    $user_id = get_current_user_id();

    if ( $context === 'site' ) {
        return current_user_can('manage_options');
    }

    if ( $context === 'group' && $group_id ) {
        return groups_is_user_admin($user_id, $group_id) || is_super_admin();
    }

    return false;
}

}
