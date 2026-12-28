<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** BuddyPress topic root/latest persistence projection. */
final class IARF_Activity_Topic_Repository {
    public function row_key( $title, $group_id ) {
        return (int) $group_id . ':' . md5( (string) $title );
    }

    public function scopes_for_rows( $rows ) {
        if ( empty( $rows ) || ! is_array( $rows ) ) return [];

        $scopes = [];
        foreach ( $rows as $row ) {
            $title = isset( $row->title ) ? (string) $row->title : '';
            if ( $title === '' ) continue;

            $group_id = isset( $row->group_id ) ? (int) $row->group_id : 0;
            $key = $this->row_key( $title, $group_id );
            if ( isset( $scopes[ $key ] ) ) continue;

            $scopes[ $key ] = [
                'key' => $key,
                'title' => $title,
                'group_id' => $group_id,
                'component' => $group_id > 0 ? 'groups' : 'activity',
            ];
        }

        return $scopes;
    }

    /**
     * Owner filter for a reader: no posts by hidden owners, and no replies under a hidden post
     * or directly under a hidden reply (the feed drops a hidden reply with everything below it;
     * deeper nesting is rare and not followed here).
     *
     * @param int[] $hidden_owner_ids From `iarf_activity_hidden_owner_ids()`.
     * @return array{join: string, where: string}
     */
    private function owner_visibility_sql( array $hidden_owner_ids, $include_replies ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $hidden_owner_ids ), static fn( $id ) => $id > 0 ) ) );
        if ( ! $ids ) return [ 'join' => '', 'where' => '' ];

        $list = implode( ',', $ids );
        if ( ! $include_replies ) return [ 'join' => '', 'where' => "AND a.user_id NOT IN ($list)" ];

        $table = buddypress()->activity->table_name;
        return [
            'join' => "LEFT JOIN {$table} thread_root ON a.type = 'activity_comment' AND thread_root.id = a.item_id
                 LEFT JOIN {$table} thread_parent ON a.type = 'activity_comment' AND thread_parent.id = a.secondary_item_id",
            'where' => "AND a.user_id NOT IN ($list)
                   AND ( a.type != 'activity_comment' OR ( thread_root.user_id NOT IN ($list) AND thread_parent.user_id NOT IN ($list) ) )",
        ];
    }

    /**
     * SQL keeping only topic index rows with a first post the reader can see; '' when nobody is
     * hidden from them. The columns are the outer query's title and group id. $hide_sitewide is
     * the list's own rule, as given to `root_rows()`, so a row kept here has a first post there.
     *
     * @param int[] $hidden_owner_ids From `iarf_activity_hidden_owner_ids()`.
     */
    public function visible_root_exists_sql( $title_column, $group_column, array $hidden_owner_ids, $hide_sitewide = false ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $hidden_owner_ids ), static fn( $id ) => $id > 0 ) ) );
        if ( ! $ids ) return '';

        $bp = buddypress();
        $list = implode( ',', $ids );
        $group_sitewide = $hide_sitewide ? ' AND visible_root.hide_sitewide = 0' : '';
        return "AND EXISTS (
                SELECT 1
                FROM {$bp->activity->table_name} visible_root
                INNER JOIN {$bp->activity->table_name_meta} visible_topic
                    ON visible_topic.activity_id = visible_root.id
                    AND visible_topic.meta_key = 'iarf_topic_title'
                    AND visible_topic.meta_value = {$title_column}
                WHERE visible_root.type != 'activity_comment'
                  AND visible_root.is_spam = 0
                  AND visible_root.user_id NOT IN ($list)
                  AND (
                    ({$group_column} = 0 AND visible_root.component = 'activity' AND visible_root.hide_sitewide = 0)
                    OR
                    ({$group_column} > 0 AND visible_root.component = 'groups' AND visible_root.item_id = {$group_column}{$group_sitewide})
                  )
            ) ";
    }

    /**
     * First post of each topic, by an owner the reader can see. A reply moves its post's
     * `date_recorded` to the reply's time and keeps the original in `iarf_created_at`, so the
     * order uses that.
     */
    public function root_rows( $scopes, $hide_sitewide = false, array $hidden_owner_ids = [] ) {
        global $wpdb;
        $bp = buddypress();

        if ( empty( $scopes ) ) return [];

        $selects = [];
        $args = [];
        $hidden_sql = $hide_sitewide ? 'AND a.hide_sitewide = 0' : '';
        $owner = $this->owner_visibility_sql( $hidden_owner_ids, false );

        foreach ( $scopes as $scope ) {
            $item_sql = '';
            $select_args = [
                $scope['key'],
                $scope['title'],
                $scope['component'],
            ];

            if ( (int) $scope['group_id'] > 0 ) {
                $item_sql = 'AND a.item_id = %d';
                $select_args[] = (int) $scope['group_id'];
            }

            $selects[] = "
                (SELECT %s AS topic_key, a.content, a.user_id
                 FROM {$bp->activity->table_name} a
                 JOIN {$bp->activity->table_name_meta} m ON a.id = m.activity_id
                 LEFT JOIN {$bp->activity->table_name_meta} created_meta
                    ON a.id = created_meta.activity_id AND created_meta.meta_key = 'iarf_created_at'
                 WHERE m.meta_key = 'iarf_topic_title'
                   AND m.meta_value = %s
                   AND a.component = %s
                   $item_sql
                   AND a.type != 'activity_comment'
                   AND a.is_spam = 0
                   $hidden_sql
                   {$owner['where']}
                 ORDER BY COALESCE(created_meta.meta_value, a.date_recorded) ASC, a.id ASC
                 LIMIT 1)";
            $args = array_merge( $args, $select_args );
        }

        $rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $selects ), $args ) );
        $by_key = [];
        foreach ( $rows as $row ) {
            $by_key[ $row->topic_key ] = $row;
        }

        return $by_key;
    }

    /**
     * Posts and replies of one topic, as a subquery of their activity ids. A reply belongs to the
     * topic of its post: BuddyPress files a reply under component 'activity' with the post's id
     * as `item_id` (not the group's), and replies written before October 2026 carry no topic meta
     * of their own, so neither of those finds them. The post decides (component, group, topic,
     * spam and, when the list needs it, the sitewide flag); the caller adds the spam, owner and
     * ordering rules of the activity itself.
     *
     * @return array{sql: string, args: array} Placeholders bound by `args`, in order.
     */
    private function topic_members_sql( array $scope, $hide_sitewide ) {
        $bp = buddypress();
        $table = $bp->activity->table_name;
        $item_sql = '';
        $post_args = [ $scope['title'], $scope['component'] ];
        if ( (int) $scope['group_id'] > 0 ) {
            $item_sql = 'AND r.item_id = %d';
            $post_args[] = (int) $scope['group_id'];
        }
        $hidden_sql = $hide_sitewide ? 'AND r.hide_sitewide = 0' : '';

        $meta_join = "JOIN {$bp->activity->table_name_meta} m
                        ON m.activity_id = r.id AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s";
        $post_where = "WHERE r.component = %s $item_sql AND r.type != 'activity_comment' AND r.is_spam = 0 $hidden_sql";

        return [
            'sql' => "SELECT r.id AS activity_id FROM {$table} r $meta_join $post_where
                      UNION ALL
                      SELECT c.id FROM {$table} r $meta_join
                        JOIN {$table} c ON c.item_id = r.id AND c.type = 'activity_comment' $post_where",
            'args' => array_merge( $post_args, $post_args ),
        ];
    }

    /** Latest post or reply of each topic that the reader can see. */
    public function latest_rows( $scopes, $hide_sitewide = false, array $hidden_owner_ids = [] ) {
        global $wpdb;
        $bp = buddypress();

        if ( empty( $scopes ) ) return [];

        $selects = [];
        $args = [];
        $owner = $this->owner_visibility_sql( $hidden_owner_ids, true );

        foreach ( $scopes as $scope ) {
            $members = $this->topic_members_sql( $scope, $hide_sitewide );

            $selects[] = "
                (SELECT %s AS topic_key,
                        a.content,
                        a.user_id,
                        a.date_recorded,
                        a.id,
                        a.type,
                        COALESCE(created_meta.meta_value, a.date_recorded) AS activity_date
                 FROM ( {$members['sql']} ) topic
                 JOIN {$bp->activity->table_name} a ON a.id = topic.activity_id
                 LEFT JOIN {$bp->activity->table_name_meta} created_meta
                    ON a.id = created_meta.activity_id AND created_meta.meta_key = 'iarf_created_at'
                 {$owner['join']}
                 WHERE a.is_spam = 0
                   {$owner['where']}
                 ORDER BY CASE
                    WHEN a.type = 'activity_comment' THEN a.date_recorded
                    ELSE COALESCE(created_meta.meta_value, a.date_recorded)
                 END DESC
                 LIMIT 1)";
            $args = array_merge( $args, [ $scope['key'] ], $members['args'] );
        }

        $rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $selects ), $args ) );
        $by_key = [];
        foreach ( $rows as $row ) {
            $by_key[ $row->topic_key ] = $row;
        }

        return $by_key;
    }

    /**
     * Topic index rows as a reader from whom someone is hidden sees them. The index stores its
     * starter (`author_id`), `post_count` and `last_active` over every author; each row takes
     * them from the first post and the posts and replies the reader can see. A row with no
     * visible post is dropped (the list's SQL already requires one, so only a race gets here).
     *
     * @param object[] $rows  Topic index rows.
     * @param array    $roots From `root_rows()` with the same hidden owners.
     * @param int[]    $hidden_owner_ids
     * @return object[]
     */
    public function visible_index_rows( array $rows, $scopes, array $roots, $hide_sitewide, array $hidden_owner_ids ) {
        $stats = $this->visible_stats( $scopes, $hide_sitewide, $hidden_owner_ids );
        $kept = [];
        foreach ( $rows as $row ) {
            $title = isset( $row->title ) ? (string) $row->title : '';
            $key = $this->row_key( $title, isset( $row->group_id ) ? (int) $row->group_id : 0 );
            if ( $title === '' || ! isset( $roots[ $key ] ) ) continue;

            $row->author_id = (int) $roots[ $key ]->user_id;
            $row->post_count = max( 1, (int) ( $stats[ $key ]->post_count ?? 1 ) );
            if ( ! empty( $stats[ $key ]->last_active ) ) $row->last_active = $stats[ $key ]->last_active;
            $kept[] = $row;
        }
        return $kept;
    }

    /**
     * Posts and replies per topic that the reader can see, and the last activity among them,
     * worked out as `iarf_recalculate_topic_index()` works out `post_count` and `last_active`
     * (which count every author).
     *
     * @param int[] $hidden_owner_ids From `iarf_activity_hidden_owner_ids()`.
     * @return array<string, object{post_count: int, last_active: string}> By topic key.
     */
    public function visible_stats( $scopes, $hide_sitewide, array $hidden_owner_ids ) {
        global $wpdb;
        $bp = buddypress();

        if ( empty( $scopes ) ) return [];

        $selects = [];
        $args = [];
        $owner = $this->owner_visibility_sql( $hidden_owner_ids, true );

        foreach ( $scopes as $scope ) {
            $members = $this->topic_members_sql( $scope, $hide_sitewide );

            $selects[] = "
                (SELECT %s AS topic_key, COUNT(DISTINCT a.id) AS post_count, MAX(a.date_recorded) AS last_active
                 FROM ( {$members['sql']} ) topic
                 JOIN {$bp->activity->table_name} a ON a.id = topic.activity_id
                 {$owner['join']}
                 WHERE a.is_spam = 0
                   {$owner['where']})";
            $args = array_merge( $args, [ $scope['key'] ], $members['args'] );
        }

        $rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $selects ), $args ) );
        $by_key = [];
        foreach ( (array) $rows as $row ) {
            $by_key[ $row->topic_key ] = (object) [ 'post_count' => (int) $row->post_count, 'last_active' => (string) $row->last_active ];
        }

        return $by_key;
    }
}
