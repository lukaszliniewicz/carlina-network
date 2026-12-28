<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Topic listing, creation, grouping, theme movement, and notification preference endpoints.
 *
 * Composed into IARF_Activity_Service to preserve the established REST-facing API.
 */
trait IARF_Activity_Topic_Endpoints_Trait {
    public function get_group_topics($request) {
        global $wpdb;
        $bp = buddypress();
        $group_id = (int) $request['id'];
        $user_id = get_current_user_id();

    // Permissions
    $group = $this->group($group_id);
    if ( ! $group || empty( $group->id ) ) {
        return new WP_Error( 'group_not_found', 'Group not found.', [ 'status' => 404 ] );
    }
    if ( $group->status !== 'public' ) {
        if ( ! groups_is_user_member( $user_id, $group_id ) && ! groups_is_user_admin( $user_id, $group_id ) && ! groups_is_user_mod( $user_id, $group_id ) && ! iarf_topic_access_is_site_admin( $user_id ) ) {
            return new WP_Error( 'rest_forbidden', 'You do not have access to this group.', [ 'status' => 403 ] );
        }
    }

    $page = max( 1, $request->get_param('page') ? intval($request->get_param('page')) : 1 );
    $per_page = max( 1, min( 50, $request->get_param('per_page') ? intval($request->get_param('per_page')) : 5 ) );
    $offset = ($page - 1) * $per_page;
    $theme = $request->get_param('heading') ?: 'all';

    $hidden_owner_ids = iarf_activity_hidden_owner_ids( (int) get_current_user_id() );
    if ( false === $hidden_owner_ids ) return rest_ensure_response( [] );

    $table = $wpdb->prefix . 'iarf_topics_index';

    // Build Indexed Query
    $sql = "SELECT * FROM $table WHERE group_id = %d " . $this->topic_repository()->visible_root_exists_sql( "$table.title", "$table.group_id", $hidden_owner_ids );
    $args = [$group_id];

    if ( $theme !== 'all' ) {
        if ( $theme === 'general' ) {
            $sql .= "AND theme_slug = '' ";
        } else {
            $sql .= "AND theme_slug = %s ";
            $args[] = sanitize_key($theme);
        }
    }

    $sql .= "ORDER BY last_active DESC LIMIT %d, %d";
    $args[] = $offset;
    $args[] = $per_page;

    $results = $wpdb->get_results( $wpdb->prepare($sql, $args) );
    $results = $this->hydrate_topic_row_summaries( $results, false, $hidden_owner_ids );

    $notifies = $this->group_meta($group_id, 'iarf_notify_all_topics', true) ?: [];
    $this->prime_user_avatars( wp_list_pluck( $results, 'author_id' ), [ 'full' ] );

    // Format for React
    foreach($results as $row) {
        $author = $this->user($row->author_id);
        $row->author_name = $author ? $author->display_name : bp_core_get_user_displayname($row->author_id);
        $row->author_avatar = ['thumb' => $this->bp_avatar_url($row->author_id, 'full')];
        $row->last_active_iso = gmdate('c', strtotime($row->last_active));
        $row->time_since = iarf_human_time_diff(strtotime($row->last_active));
        $row->is_notify_all = in_array( $row->title, (array) $notifies, true );
    }

    return rest_ensure_response($results);
}

public function get_shared_group_topic_thread($request) {
    $group_id = (int) $request['id'];
    $user_id = get_current_user_id();
    $topic_title = $request->get_param('topic') ?: $request->get_param('topic_title');
    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    $requested_root_id = (int) $request->get_param('root_id');

    if ( $group_id <= 0 ) {
        return new WP_Error( 'missing_group', 'Group ID is required.', [ 'status' => 400 ] );
    }

    $group = groups_get_group( [ 'group_id' => $group_id ] );
    if ( empty( $group ) || empty( $group->id ) ) {
        return new WP_Error( 'group_not_found', 'Group not found.', [ 'status' => 404 ] );
    }

    if ( $topic_title === '' && $requested_root_id > 0 ) {
        $topic_title = iarf_topic_access_normalize_title( bp_activity_get_meta( $requested_root_id, 'iarf_topic_title', true ) );
    }

    if ( $topic_title === '' ) {
        return new WP_Error( 'missing_topic', 'Topic title is required.', [ 'status' => 400 ] );
    }

    $access_mode = iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title );
    if ( $access_mode === 'none' && $requested_root_id > 0 && function_exists( 'iarf_meetings_user_is_participant' ) ) {
        $meeting_id = (int) bp_activity_get_meta( $requested_root_id, 'iarf_meeting_id', true );
        // A meeting opens the thread of its own root post, under that post's title and no other.
        $root_topic = iarf_topic_access_normalize_title( bp_activity_get_meta( $requested_root_id, 'iarf_topic_title', true ) );
        if ( $meeting_id > 0 && $root_topic === $topic_title && iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id ) ) {
            $access_mode = 'topic_guest';
        }
    }
    if ( ! in_array( $access_mode, [ 'full_group', 'topic_guest' ], true ) ) {
        return new WP_Error( 'rest_forbidden', 'You do not have access to this topic.', [ 'status' => 403 ] );
    }

    $root_id = $this->get_group_topic_root_id( $group_id, $topic_title, $requested_root_id );
    if ( $root_id <= 0 ) {
        return new WP_Error( 'topic_not_found', 'Topic thread was not found.', [ 'status' => 404 ] );
    }

    $activities = bp_activity_get([
        'in' => [$root_id],
        'show_hidden' => true,
        'display_comments' => 'threaded',
        'sort' => 'ASC'
    ]);

    if ( empty($activities['activities']) ) {
        return new WP_Error( 'topic_not_found', 'Topic thread was not found.', [ 'status' => 404 ] );
    }

    $root_activity = $activities['activities'][0];

    return rest_ensure_response([
        'access_mode' => $access_mode,
        'group_id' => $group_id,
        'group_slug' => $group->slug,
        'group_name' => $group->name,
        'topic_title' => $topic_title,
        'root_id' => (int) $root_id,
        'guests' => iarf_can_invite_external_to_topic( $user_id, $group_id ) ? iarf_topic_access_guest_list( $group_id, $topic_title ) : [],
        // Guest access is given only in a group that is not public, and only by the viewers who may invite outsiders.
        'can_manage_guests' => $group->status !== 'public' && iarf_can_invite_external_to_topic( $user_id, $group_id ),
        'activity' => $this->format_activity_tree_for_response($root_activity)
    ]);
}

public function revoke_topic_guest($request) {
    $group_id = (int) $request['id'];
    $topic_title = iarf_topic_access_normalize_title( $request->get_param('topic') );
    $guest_id = (int) $request->get_param('user_id');

    $group = groups_get_group( [ 'group_id' => $group_id ] );
    if ( empty( $group ) || empty( $group->id ) ) {
        return new WP_Error( 'group_not_found', 'Group not found.', [ 'status' => 404 ] );
    }
    if ( $topic_title === '' || $guest_id <= 0 ) {
        return new WP_Error( 'invalid_guest_request', 'A topic title and a guest are required.', [ 'status' => 400 ] );
    }
    if ( ! in_array( $guest_id, iarf_get_topic_guest_user_ids( $group_id, $topic_title ), true ) ) {
        return new WP_Error( 'guest_not_found', 'This person has no guest access to the topic.', [ 'status' => 404 ] );
    }
    if ( ! iarf_topic_access_revoke( $group_id, $topic_title, $guest_id ) ) {
        return new WP_Error( 'guest_revoke_failed', 'Could not remove the guest access.', [ 'status' => 500 ] );
    }
    iarf_topic_access_unfollow_topic( $group_id, $topic_title, $guest_id );

    return rest_ensure_response( [
        'revoked' => true,
        'group_id' => $group_id,
        'topic_title' => $topic_title,
        'user_id' => $guest_id,
    ] );
}

public function resolve_activity_context($request) {
    // The route names the activity; a query or body id of the same name must
    // not redirect this lookup to a different activity than the route (and
    // the policy enforcer) addressed.
    $url_params = is_object($request) && method_exists($request, 'get_url_params')
        ? (array) $request->get_url_params()
        : [];
    $activity_id = isset($url_params['id']) && is_scalar($url_params['id'])
        ? (int) $url_params['id']
        : (int) $request['id'];
    $user_id = get_current_user_id();

    if ( $activity_id <= 0 ) {
        return new WP_Error( 'missing_activity', 'Activity ID is required.', [ 'status' => 400 ] );
    }

    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) {
        return new WP_Error( 'activity_not_found', 'Activity not found.', [ 'status' => 404 ] );
    }

    $root_id = ( $activity->type === 'activity_comment' && ! empty($activity->item_id) )
        ? (int) $activity->item_id
        : (int) $activity->id;

    $root_activity = new BP_Activity_Activity( $root_id );
    if ( empty( $root_activity->id ) ) {
        return new WP_Error( 'activity_not_found', 'Root activity not found.', [ 'status' => 404 ] );
    }

    // Answer exactly as the activity read routes do: an activity the caller
    // may not view is indistinguishable from one that does not exist, so its
    // group, topic and access details are never disclosed here.
    if ( ! function_exists( 'iarf_user_can_view_activity' ) || ! iarf_user_can_view_activity( $root_activity, $user_id ) ) {
        return new WP_Error( 'activity_not_found', 'Activity not found.', [ 'status' => 404 ] );
    }

    $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );
    $topic_title = iarf_topic_access_normalize_title( $topic_title );

    $payload = [
        'activity_id' => $activity_id,
        'root_id' => $root_id,
        'component' => $root_activity->component,
        'group_id' => 0,
        'group_slug' => null,
        'group_name' => null,
        'topic_title' => $topic_title ?: null,
        'access_mode' => 'full_group',
        'can_view' => true,
    ];

    if ( $root_activity->component === 'groups' && ! empty($root_activity->item_id) ) {
        $group_id = (int) $root_activity->item_id;
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( empty( $group ) || empty( $group->id ) ) {
            return new WP_Error( 'group_not_found', 'Group not found.', [ 'status' => 404 ] );
        }

        if ( $topic_title ) {
            $access_mode = iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title );
            $can_view = in_array( $access_mode, [ 'full_group', 'topic_guest' ], true );
        } else {
            $access_mode = iarf_user_has_full_group_access( $user_id, $group_id ) ? 'full_group' : 'none';
            $can_view = ( $access_mode === 'full_group' );
        }

        $payload['group_id'] = $group_id;
        $payload['group_slug'] = $group->slug;
        $payload['group_name'] = $group->name;
        $payload['access_mode'] = $access_mode;
        $payload['can_view'] = $can_view;
    }

    return rest_ensure_response( $payload );
}

public function get_tagged_topics($request) {
    global $wpdb;
    $bp = buddypress();
    $tag = trim( sanitize_text_field( $request['tag'] ) );
    if ( $tag === '' ) {
        return new WP_Error( 'missing_tag', 'A tag is required.', [ 'status' => 400 ] );
    }

    $page = max( 1, $request->get_param('page') ? intval($request->get_param('page')) : 1 );
    $per_page = max( 1, min( 50, $request->get_param('per_page') ? intval($request->get_param('per_page')) : 5 ) );
    $offset = ($page - 1) * $per_page;

    $hidden_owner_ids = iarf_activity_hidden_owner_ids( (int) get_current_user_id() );
    if ( false === $hidden_owner_ids ) return rest_ensure_response( [] );
    // Grouped from visible posts only, so the first poster, count and last activity are what the
    // reader can see.
    $owner_sql = $hidden_owner_ids ? 'AND a.user_id NOT IN (' . implode( ',', array_map( 'intval', $hidden_owner_ids ) ) . ')' : '';

    $sql = $wpdb->prepare("
        SELECT
            m.meta_value as title,
            MAX(a.date_recorded) as last_active,
            COUNT(a.id) as post_count,
            CASE WHEN a.component = 'groups' THEN a.item_id ELSE 0 END as group_id,
            CAST(SUBSTRING_INDEX(GROUP_CONCAT(a.user_id ORDER BY a.date_recorded ASC, a.id ASC), ',', 1) AS UNSIGNED) as author_id
        FROM {$bp->activity->table_name} a
        JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
        JOIN {$bp->activity->table_name_meta} m_tags ON a.id = m_tags.activity_id
        LEFT JOIN {$bp->groups->table_name} g ON a.component = 'groups' AND g.id = a.item_id
        WHERE m.meta_key = 'iarf_topic_title'
        AND m_tags.meta_key = 'iarf_activity_tags'
        AND FIND_IN_SET(%s, REPLACE(m_tags.meta_value, ', ', ',')) > 0
        AND a.is_spam = 0
        AND a.hide_sitewide = 0
        AND (a.component != 'groups' OR g.status = 'public')
        $owner_sql
        GROUP BY m.meta_value, CASE WHEN a.component = 'groups' THEN a.item_id ELSE 0 END
        ORDER BY last_active DESC
        LIMIT %d, %d
    ", $tag, $offset, $per_page);

    $results = $wpdb->get_results($sql);
    $results = $this->hydrate_topic_row_summaries( $results, true, $hidden_owner_ids, false );
    $this->prime_user_avatars( wp_list_pluck( $results, 'author_id' ), [ 'full' ] );

    foreach($results as $row) {
        if($row->author_id) {
             $author = $this->user($row->author_id);
             $row->author_name = $author ? $author->display_name : bp_core_get_user_displayname($row->author_id);
             $row->author_avatar = [
                 'thumb' => $this->bp_avatar_url($row->author_id, 'full')
             ];
        }
        $row->time_since = iarf_human_time_diff(strtotime($row->last_active));

        // NEW: Fetch group info if it belongs to a group
        if ($row->group_id) {
            $g = $this->group($row->group_id);
            if ($g) {
                $row->group_name = $g->name;
                $row->group_slug = $g->slug;
            }
        }
    }

    return rest_ensure_response($results);
}

public function get_all_tags() {
    global $wpdb;
    $bp = buddypress();

    $cached_tags = get_transient( self::ACTIVITY_TAGS_CACHE_KEY );
    if ( is_array( $cached_tags ) ) {
        return rest_ensure_response( $cached_tags );
    }

    // Cache only tags attached to demonstrably public, non-spam activity.
    $tags = $wpdb->get_col( $wpdb->prepare(
        "SELECT DISTINCT m.meta_value
         FROM {$bp->activity->table_name_meta} m
         INNER JOIN {$bp->activity->table_name} a ON a.id = m.activity_id
         LEFT JOIN {$bp->groups->table_name} g ON a.component = 'groups' AND g.id = a.item_id
         WHERE m.meta_key = %s
           AND a.is_spam = 0
           AND a.hide_sitewide = 0
           AND (a.component != 'groups' OR g.status = 'public')",
        'iarf_activity_tags'
    ) );

    $all_tags = $this->normalize_activity_tag_values( $tags );
    set_transient( self::ACTIVITY_TAGS_CACHE_KEY, $all_tags, self::ACTIVITY_TAGS_CACHE_TTL );

    return rest_ensure_response( array_values( $all_tags ) );
}

public function get_global_topics($request) {
    global $wpdb;
    $bp = buddypress();

    $page = max( 1, $request->get_param('page') ? intval($request->get_param('page')) : 1 );
    $per_page = max( 1, min( 50, $request->get_param('per_page') ? intval($request->get_param('per_page')) : 5 ) );
    $offset = ($page - 1) * $per_page;
    $theme = $request->get_param('heading') ?: 'all';

    $hidden_owner_ids = iarf_activity_hidden_owner_ids( (int) get_current_user_id() );
    if ( false === $hidden_owner_ids ) return rest_ensure_response( [] );

    $table = $wpdb->prefix . 'iarf_topics_index';
    $groups_table = $bp->groups->table_name;
    $activity_table = $bp->activity->table_name;
    $activity_meta_table = $bp->activity->table_name_meta;

    // The index is a projection and can briefly be stale after moderation or
    // visibility changes. Require at least one currently public canonical row
    // before returning any indexed title or author metadata.
    $sql = "SELECT t.*, g.name as group_name, g.slug as group_slug
            FROM $table t
            LEFT JOIN $groups_table g ON t.group_id = g.id
            WHERE (t.group_id = 0 OR g.status = 'public')
            AND EXISTS (
                SELECT 1
                FROM $activity_table public_activity
                INNER JOIN $activity_meta_table public_topic
                    ON public_topic.activity_id = public_activity.id
                    AND public_topic.meta_key = 'iarf_topic_title'
                    AND public_topic.meta_value = t.title
                WHERE public_activity.is_spam = 0
                  AND public_activity.hide_sitewide = 0
                  AND (
                    (t.group_id = 0 AND public_activity.component = 'activity')
                    OR
                    (t.group_id > 0 AND public_activity.component = 'groups' AND public_activity.item_id = t.group_id)
                  )
            ) " . $this->topic_repository()->visible_root_exists_sql( 't.title', 't.group_id', $hidden_owner_ids, true );
    $args = [];

    if ( $theme !== 'all' ) {
        if ( $theme === 'general' ) {
            $sql .= "AND t.theme_slug = '' ";
        } else {
            $sql .= "AND t.theme_slug = %s ";
            $args[] = sanitize_key($theme);
        }
    }

    $sql .= "ORDER BY t.last_active DESC LIMIT %d, %d";
    $args[] = $offset;
    $args[] = $per_page;

    $results = $wpdb->get_results( $wpdb->prepare($sql, $args) );
    $results = $this->hydrate_topic_row_summaries( $results, true, $hidden_owner_ids );
    $this->prime_user_avatars( wp_list_pluck( $results, 'author_id' ), [ 'full' ] );

    foreach($results as $row) {
        $author = $this->user($row->author_id);
        $row->author_name = $author ? $author->display_name : bp_core_get_user_displayname($row->author_id);
        $row->author_avatar = ['thumb' => $this->bp_avatar_url($row->author_id, 'full')];
        $row->last_active_iso = gmdate('c', strtotime($row->last_active));
        $row->time_since = iarf_human_time_diff(strtotime($row->last_active));

        // Clean group name if it exists
        if ( !empty($row->group_name) ) {
            $row->group_name = stripslashes($row->group_name);
        }
    }

    return rest_ensure_response($results);
}

public function delete_whole_topic($request) {
    $topic = IARF_Topic_Delete_Request::read( $request );
    if ( is_wp_error( $topic ) ) return $topic;

    return $this->mutation_coordinator()->run_for_topic( $topic['group_id'], $topic['title'], function () use ( $request, $topic ) {
        $allowed = $this->can_delete_topic_permissions( $request );
        if ( is_wp_error( $allowed ) ) return $allowed;
        if ( $allowed !== true ) return new WP_Error( 'rest_forbidden', 'You cannot delete this topic.', [ 'status' => 403 ] );
        return $this->delete_whole_topic_admitted( $topic );
    } );
}

/**
 * @param array{title:string,group_id:int} $topic The topic as the permission callback read it.
 */
private function delete_whole_topic_admitted(array $topic) {
    global $wpdb;
    $bp = buddypress();

    $title = $topic['title'];
    $group_id = $topic['group_id'];

    if ( empty($title) ) return new WP_Error('missing_title', 'Topic title required', ['status' => 400]);

    // Build Query to find IDs. Roots only: BuddyPress files a reply under component 'activity' and it
    // carries its post's topic title, so the sitewide scope would otherwise match replies in group
    // threads. A root's own replies are removed with it.
    $sql = "
        SELECT a.id FROM {$bp->activity->table_name} a
        JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
        WHERE m.meta_key = 'iarf_topic_title'
        AND m.meta_value = %s
        AND a.type <> 'activity_comment'
    ";

    $query_args = [$title];

    if ( $group_id ) {
        $sql .= " AND a.component = 'groups' AND a.item_id = %d";
        $query_args[] = $group_id;
    } else {
        // The sitewide topic is the roots the list shows, which excludes posts hidden from the sitewide feed.
        $sql .= " AND a.component = 'activity' AND a.hide_sitewide = 0"; // Global scope
    }

    $ids = $wpdb->get_col( $wpdb->prepare($sql, ...$query_args) );

    if ( empty($ids) ) {
        return ['deleted' => 0, 'message' => 'No posts found in this topic'];
    }

    global $wpdb;
    $wpdb->query('START TRANSACTION');

    try {
        // Use BP delete function to handle cleanup (comments, meta, files)
        // BuddyPress returns false for a post it refuses to delete. The topic then stays whole.
        foreach ( $ids as $act_id ) {
            if ( false === bp_activity_delete( [ 'id' => $act_id ] ) ) {
                throw new RuntimeException( 'A post of the topic could not be deleted.' );
            }
        }

        if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_topics_index', ['title' => $title, 'group_id' => $group_id] ) ) {
            throw new RuntimeException( 'The topic index row could not be deleted.' );
        }

        if ( $group_id > 0 && false === iarf_topic_access_delete_topic( $group_id, $title ) ) {
            throw new RuntimeException( 'The topic access grants could not be deleted.' );
        }

        if ( false === $wpdb->query('COMMIT') ) {
            throw new RuntimeException( 'The topic deletion could not be committed.' );
        }
        return ['success' => true, 'deleted' => count($ids)];
    } catch (Exception $e) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('transaction_failed', 'Failed to delete topic completely', ['status' => 500]);
    }
}

public function move_topic_to_theme($request) {
    $params = $request->get_json_params();
    return $this->mutation_coordinator()->run_for_topic( (int) $request['id'], sanitize_text_field( $params['topic'] ?? '' ), function () use ( $request ) {
        return $this->move_topic_to_theme_admitted( $request );
    } );
}

private function move_topic_to_theme_admitted($request) {
    global $wpdb;
    $bp = buddypress();

    $group_id = (int)$request['id'];
    $params = $request->get_json_params();
    $topic_title = sanitize_text_field($params['topic'] ?? '');
    $new_theme = sanitize_key($params['theme'] ?? '');

    if ( ! is_user_logged_in() || ( ! current_user_can( 'manage_options' ) && ! groups_is_user_admin( get_current_user_id(), $group_id ) ) ) return new WP_Error( 'rest_forbidden', 'You cannot change this topic theme.', [ 'status' => 403 ] );

    if (!$topic_title) return new WP_Error('missing_params', 'Topic required', ['status'=>400]);
    $resolved_theme = $this->resolve_activity_theme(
        [ 'type' => 'activity_update', 'theme' => $new_theme ],
        [ 'group_id' => $group_id, 'root_activity' => null ]
    );
    if ( is_wp_error( $resolved_theme ) ) return $resolved_theme;
    $clean_new_theme = (string) ( $resolved_theme['slug'] ?? '' );

    $sql = $wpdb->prepare("
        SELECT a.id FROM {$bp->activity->table_name} a
        JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
        WHERE a.component = 'groups' AND a.item_id = %d
        AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s
    ", $group_id, $topic_title);

    $activity_ids = $wpdb->get_col($sql);

    if (!empty($activity_ids)) {
        foreach ($activity_ids as $act_id) {
            if ( '' === $clean_new_theme ) {
                bp_activity_delete_meta($act_id, 'iarf_theme_slug');
            } else {
                bp_activity_update_meta($act_id, 'iarf_theme_slug', $clean_new_theme);
            }
        }
    }

    $wpdb->update( $wpdb->prefix . 'iarf_topics_index',
        ['theme_slug' => $clean_new_theme],
        ['title' => $topic_title, 'group_id' => $group_id]
    );

    return ['success' => true, 'updated' => count($activity_ids), 'theme' => $resolved_theme];
}

public function toggle_topic_notify_all($request) {
    $group_id = $request['id'];
    $params = $request->get_json_params();
    $title = sanitize_text_field($params['title'] ?? '');
    $enabled = !empty($params['enabled']);

    $notifies = groups_get_groupmeta($group_id, 'iarf_notify_all_topics', true);
    if (!is_array($notifies)) $notifies = [];

    if ($enabled && !in_array($title, $notifies)) {
        $notifies[] = $title;
    } elseif (!$enabled) {
        $notifies = array_values(array_diff($notifies, [$title]));
    }

    groups_update_groupmeta($group_id, 'iarf_notify_all_topics', $notifies);
    return ['success' => true, 'notifies' => $notifies];
}

}
