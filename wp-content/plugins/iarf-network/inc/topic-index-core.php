<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * 1. Install the Projection Table
 */
/** Raise it when the table changes, so that an update installs the change. */
const IARF_TOPICS_INDEX_DB_VERSION = '1.0.0';

function iarf_topics_index_install() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    if ( ! function_exists( 'dbDelta' ) ) {
        require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    }

    $table = $wpdb->prefix . 'iarf_topics_index';

    $sql = "CREATE TABLE $table (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        title varchar(255) NOT NULL,
        group_id bigint(20) DEFAULT 0,
        theme_slug varchar(100) DEFAULT '',
        author_id bigint(20) NOT NULL,
        post_count int(11) DEFAULT 1,
        last_active datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_topic (title(191), group_id),
        KEY sorting_index (group_id, theme_slug, last_active)
    ) ENGINE=InnoDB $charset_collate;";

    dbDelta( $sql );
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
        return new WP_Error( 'iarf_topics_index_missing', 'The topic index table could not be created.' );
    }
    update_option( 'iarf_topics_index_db_version', IARF_TOPICS_INDEX_DB_VERSION, false );
    return true;
}

/**
 * 2. The Recalculation Engine
 * Calculates the absolute truth of a topic from raw BP tables and UPSERTs the index.
 */
/**
 * Return a finite error when the topic projection cannot be verified.
 */
function iarf_topic_index_unavailable() {
    return new WP_Error( 'topic_index_unavailable', 'The topic index could not be verified safely.', [ 'status' => 503 ] );
}

/**
 * @param object $database
 * @phpstan-impure
 */
function iarf_topic_index_database_clean( $database ) {
    return isset( $database->last_error ) && is_string( $database->last_error ) && '' === $database->last_error;
}

/** @param object $database */
function iarf_topic_index_prepare( $database, $format, ...$args ) {
    $database->last_error = '';
    $sql = $database->prepare( $format, ...$args );
    if ( ! is_string( $sql ) || ! iarf_topic_index_database_clean( $database ) ) {
        throw new RuntimeException();
    }
    return $sql;
}

function iarf_recalculate_topic_index( $title, $group_id = 0 ) {
    if ( empty( $title ) ) return true;

    global $wpdb;
    try {
        if ( ! function_exists( 'buddypress' ) ) return iarf_topic_index_unavailable();
        $bp = buddypress();
        if ( empty( $bp->activity->table_name ) || empty( $bp->activity->table_name_meta ) ) {
            return iarf_topic_index_unavailable();
        }

        $table = $wpdb->prefix . 'iarf_topics_index';
        $activity_table = $bp->activity->table_name;
        $meta_table = $bp->activity->table_name_meta;
        $is_group = (int) $group_id > 0;
        $comp = $is_group ? 'groups' : 'activity';
        $item_sql = $is_group ? iarf_topic_index_prepare( $wpdb, 'AND a.item_id = %d', (int) $group_id ) : '';
        $visibility_sql = $is_group ? '' : ' AND a.hide_sitewide = 0';

        // Find the canonical root. A clean null means the topic has no live root.
        $root_sql = iarf_topic_index_prepare( $wpdb, "
            SELECT a.id, a.user_id, m2.meta_value as theme_slug
            FROM %i a
            JOIN %i m ON a.id = m.activity_id AND m.meta_key = 'iarf_topic_title'
            LEFT JOIN %i m2 ON a.id = m2.activity_id AND m2.meta_key = 'iarf_theme_slug'
            WHERE a.component = %s $item_sql AND m.meta_value = %s AND a.type != 'activity_comment'
            AND a.is_spam = 0 $visibility_sql
            ORDER BY a.date_recorded ASC LIMIT 1 FOR UPDATE
        ", $activity_table, $meta_table, $meta_table, $comp, $title );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $root = $wpdb->get_row( $root_sql );
        if ( ! iarf_topic_index_database_clean( $wpdb ) ) throw new RuntimeException();

        if ( null === $root ) {
            $wpdb->last_error = '';
            $deleted = $wpdb->delete( $table, [ 'title' => $title, 'group_id' => (int) $group_id ] );
            if ( ! is_int( $deleted ) || $deleted < 0 || ! iarf_topic_index_database_clean( $wpdb ) ) {
                throw new RuntimeException();
            }
            return true;
        }
        if ( ! is_object( $root ) || ! isset( $root->id, $root->user_id )
            || ! preg_match( '/^[1-9][0-9]*$/D', (string) $root->id )
            || ! preg_match( '/^[0-9]+$/D', (string) $root->user_id )
            || ! property_exists( $root, 'theme_slug' )
            || ( null !== $root->theme_slug && ! is_string( $root->theme_slug ) ) ) {
            throw new RuntimeException();
        }

        // Count the topic's posts and its replies. A reply belongs to the topic of its post: BuddyPress
        // files it under component 'activity' with the post's id as item_id (never the group's), and
        // replies written before October 2026 carry no topic meta, so the post decides, not the reply.
        // `IARF_Activity_Topic_Repository::topic_members_sql()` applies the same rule to what a
        // reader sees.
        $post_item_sql = $is_group ? iarf_topic_index_prepare( $wpdb, 'AND r.item_id = %d', (int) $group_id ) : '';
        $post_visibility_sql = $is_group ? '' : ' AND r.hide_sitewide = 0';
        $stats_sql = iarf_topic_index_prepare( $wpdb, "
            SELECT
                COUNT(DISTINCT a.id) as post_count,
                MAX(a.date_recorded) as last_active
            FROM %i a
            JOIN (
                SELECT r.id AS activity_id
                FROM %i r
                JOIN %i m ON m.activity_id = r.id AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s
                WHERE r.component = %s $post_item_sql AND r.type != 'activity_comment'
                AND r.is_spam = 0 $post_visibility_sql
                UNION ALL
                SELECT c.id
                FROM %i r
                JOIN %i m ON m.activity_id = r.id AND m.meta_key = 'iarf_topic_title' AND m.meta_value = %s
                JOIN %i c ON c.item_id = r.id AND c.type = 'activity_comment'
                WHERE r.component = %s $post_item_sql AND r.type != 'activity_comment'
                AND r.is_spam = 0 $post_visibility_sql
            ) topic ON topic.activity_id = a.id
            WHERE a.is_spam = 0
            FOR UPDATE
        ", $activity_table, $activity_table, $meta_table, $title, $comp, $activity_table, $meta_table, $title, $activity_table, $comp );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $stats = $wpdb->get_row( $stats_sql );
        if ( ! iarf_topic_index_database_clean( $wpdb ) || ! is_object( $stats )
            || ! isset( $stats->post_count, $stats->last_active )
            || ! preg_match( '/^[1-9][0-9]*$/D', (string) $stats->post_count )
            || ! is_string( $stats->last_active )
            || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $stats->last_active ) ) {
            throw new RuntimeException();
        }
        $date_parts = sscanf( $stats->last_active, '%d-%d-%d %d:%d:%d' );
        if ( ! is_array( $date_parts )
            || ! checkdate( $date_parts[1], $date_parts[2], $date_parts[0] )
            || $date_parts[3] > 23 || $date_parts[4] > 59 || $date_parts[5] > 59 ) {
            throw new RuntimeException();
        }

        // author_id intentionally remains insert-only to preserve the existing upsert behavior.
        $upsert_sql = iarf_topic_index_prepare( $wpdb, "
            INSERT INTO %i (title, group_id, theme_slug, author_id, post_count, last_active)
            VALUES (%s, %d, %s, %d, %d, %s)
            ON DUPLICATE KEY UPDATE
                theme_slug = VALUES(theme_slug),
                post_count = VALUES(post_count),
                last_active = VALUES(last_active)
        ",
            $table,
            $title,
            (int) $group_id,
            $root->theme_slug ?: '',
            (int) $root->user_id,
            (int) $stats->post_count,
            $stats->last_active
        );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $written = $wpdb->query( $upsert_sql );
        if ( ! is_int( $written ) || $written < 0 || ! iarf_topic_index_database_clean( $wpdb ) ) {
            throw new RuntimeException();
        }
        return true;
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    }
}

/**
 * 3. Full Rebuild Helper
 */
function iarf_topic_index_source_combinations() {
    if ( ! function_exists( 'buddypress' ) ) {
        return new WP_Error( 'missing_buddypress', 'BuddyPress is required to inspect the topics index.' );
    }
    try {
        $bp = buddypress();
        if ( empty( $bp->activity->table_name ) || empty( $bp->activity->table_name_meta ) ) {
            return new WP_Error( 'missing_activity_tables', 'BuddyPress activity tables are not available.' );
        }
        global $wpdb;
        $sql = iarf_topic_index_prepare( $wpdb, "
            SELECT DISTINCT m.meta_value as title, IF(a.component = 'groups', a.item_id, 0) as group_id
            FROM %i m
            JOIN %i a ON m.activity_id = a.id
            WHERE m.meta_key = 'iarf_topic_title' AND m.meta_value != ''
            AND a.type != 'activity_comment'
            AND a.is_spam = 0
            AND (a.component = 'groups' OR a.hide_sitewide = 0)
        ", $bp->activity->table_name_meta, $bp->activity->table_name );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $rows = $wpdb->get_results( $sql );
        if ( ! is_array( $rows ) || ! iarf_topic_index_database_clean( $wpdb ) ) {
            return iarf_topic_index_unavailable();
        }
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) || ! isset( $row->title, $row->group_id )
                || ! is_string( $row->title )
                || ! preg_match( '/^[0-9]+$/D', (string) $row->group_id ) ) {
                return iarf_topic_index_unavailable();
            }
        }
        return $rows;
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    }
}

function iarf_preview_topics_index_rebuild() {
    global $wpdb;
    $combinations = iarf_topic_index_source_combinations();
    if ( is_wp_error( $combinations ) ) return $combinations;
    if ( ! is_array( $combinations ) ) return iarf_topic_index_unavailable();

    try {
        $table = $wpdb->prefix . 'iarf_topics_index';
        $sql = iarf_topic_index_prepare( $wpdb, 'SELECT COUNT(*) FROM %i', $table );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $current = $wpdb->get_var( $sql );
        if ( ! iarf_topic_index_database_clean( $wpdb ) || ! preg_match( '/^[0-9]+$/D', (string) $current ) ) {
            return iarf_topic_index_unavailable();
        }
        return [
            'current_rows'             => (int) $current,
            'source_topic_scopes'      => count( $combinations ),
            'will_replace_index'       => true,
            'will_repair_meeting_meta' => true,
        ];
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    }
}

/**
 * Repair only missing meeting topic metadata after fresh resource/topic/root admission.
 *
 * @param mixed $m_act The activity and meeting tuple captured by rebuild discovery.
 * @return true|WP_Error
 */
function iarf_repair_meeting_topic_meta( $m_act ) {
    global $wpdb;
    try {
        if ( ! is_object( $m_act ) || ! isset( $m_act->id, $m_act->group_id, $m_act->meeting_id )
            || ! property_exists( $m_act, 'title' )
            || ! is_string( $m_act->title )
            || ! preg_match( '/^[1-9][0-9]*$/D', (string) $m_act->id )
            || ! preg_match( '/^[1-9][0-9]*$/D', (string) $m_act->group_id )
            || ! preg_match( '/^[1-9][0-9]*$/D', (string) $m_act->meeting_id ) ) {
            return iarf_topic_index_unavailable();
        }
        require_once __DIR__ . '/services/activity/class-resource-activity-service.php';
        if ( ! class_exists( 'IARF_Activity_Thread_Fence' )
            || ! class_exists( 'IARF_Activity_Mutation_Coordinator' )
            || ! class_exists( 'IARF_Resource_Activity_Service' ) ) {
            return iarf_topic_index_unavailable();
        }
        $bp = function_exists( 'buddypress' ) ? buddypress() : null;
        if ( ! is_object( $bp ) || empty( $bp->activity->table_name ) || empty( $bp->activity->table_name_meta ) ) {
            return iarf_topic_index_unavailable();
        }

        $activity_id = (int) $m_act->id;
        $group_id = (int) $m_act->group_id;
        $meeting_id = (int) $m_act->meeting_id;
        if ( $activity_id <= 0 || $group_id <= 0 || $meeting_id <= 0 ) return iarf_topic_index_unavailable();

        $fence = new IARF_Activity_Thread_Fence( $wpdb, $bp->activity->table_name );
        $held = $fence->hold_resource( 'new_group_meeting', $meeting_id );
        if ( is_wp_error( $held ) ) return $held;
        if ( true !== $held ) return iarf_topic_index_unavailable();

        $coordinator = new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
        $replacement_title = sanitize_text_field( $m_act->title );

        return $fence->run_resource( 'new_group_meeting', $meeting_id, function () use ( $wpdb, $bp, $coordinator, $activity_id, $group_id, $meeting_id, $m_act, $replacement_title ) {
            return $coordinator->run_for_activity( $activity_id, function () use ( $wpdb, $bp, $activity_id, $group_id, $meeting_id, $m_act ) {
                try {
                    $fresh_sql = iarf_topic_index_prepare( $wpdb, "
                        SELECT a.id, a.type, a.component, a.item_id, a.secondary_item_id, a.is_spam,
                            m.id AS meeting_id, m.group_id AS meeting_group_id, m.title
                        FROM %i a
                        JOIN %i m ON a.secondary_item_id = m.id
                        WHERE a.id = %d AND a.component = %s AND a.type = %s
                            AND a.is_spam = 0 AND a.secondary_item_id = %d AND m.id = %d
                            AND m.group_id = a.item_id
                        FOR UPDATE
                    ", $bp->activity->table_name, $wpdb->prefix . 'iarf_group_meetings',
                        $activity_id, 'groups', 'new_group_meeting', $meeting_id, $meeting_id );
                    $wpdb->last_error = '';
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
                    $rows = $wpdb->get_results( $fresh_sql, ARRAY_A );
                    if ( ! is_array( $rows ) || ! iarf_topic_index_database_clean( $wpdb ) ) {
                        return iarf_topic_index_unavailable();
                    }
                    if ( ! $rows ) {
                        return new WP_Error( 'topic_index_changed', 'The meeting source changed during repair. Retry the rebuild.', [ 'status' => 409, 'retryable' => false ] );
                    }
                    if ( count( $rows ) !== 1 ) return iarf_topic_index_unavailable();

                    $source = $rows[0];
                    $required = [ 'id', 'type', 'component', 'item_id', 'secondary_item_id', 'is_spam', 'meeting_id', 'meeting_group_id', 'title' ];
                    if ( ! is_array( $source ) || count( array_intersect( array_keys( $source ), $required ) ) !== count( $required )
                        || ! is_string( $source['type'] ) || ! is_string( $source['component'] )
                        || ! is_string( $source['title'] )
                        || ! preg_match( '/^[1-9][0-9]*$/D', (string) $source['id'] )
                        || ! preg_match( '/^[0-9]+$/D', (string) $source['item_id'] )
                        || ! preg_match( '/^[1-9][0-9]*$/D', (string) $source['secondary_item_id'] )
                        || ! preg_match( '/^[0-9]+$/D', (string) $source['is_spam'] )
                        || ! preg_match( '/^[1-9][0-9]*$/D', (string) $source['meeting_id'] )
                        || ! preg_match( '/^[0-9]+$/D', (string) $source['meeting_group_id'] ) ) {
                        return iarf_topic_index_unavailable();
                    }
                    if ( (int) $source['id'] !== $activity_id
                        || 'new_group_meeting' !== $source['type']
                        || 'groups' !== $source['component']
                        || (int) $source['item_id'] !== $group_id
                        || (int) $source['secondary_item_id'] !== $meeting_id
                        || 0 !== (int) $source['is_spam']
                        || (int) $source['meeting_id'] !== $meeting_id
                        || (int) $source['meeting_group_id'] !== $group_id
                        || $source['title'] !== $m_act->title ) {
                        return new WP_Error( 'topic_index_changed', 'The meeting source changed during repair. Retry the rebuild.', [ 'status' => 409, 'retryable' => false ] );
                    }

                    $existing_title = IARF_Resource_Activity_Service::read_meta( $activity_id, 'iarf_topic_title' );
                    if ( is_wp_error( $existing_title ) ) return $existing_title;
                    if ( ! is_string( $existing_title ) ) return iarf_topic_index_unavailable();

                    $existing_theme = IARF_Resource_Activity_Service::read_meta( $activity_id, 'iarf_theme_slug' );
                    if ( is_wp_error( $existing_theme ) ) return $existing_theme;
                    if ( ! is_string( $existing_theme ) ) return iarf_topic_index_unavailable();

                    $meetings_theme_slug = '';
                    if ( '' === $existing_theme ) {
                        if ( ! function_exists( 'groups_get_groupmeta' ) ) return iarf_topic_index_unavailable();
                        $forum_themes = groups_get_groupmeta( $group_id, 'iarf_forum_themes', true );
                        if ( is_wp_error( $forum_themes ) ) return $forum_themes;
                        if ( ! $forum_themes ) $forum_themes = [];
                        if ( ! is_array( $forum_themes ) ) return iarf_topic_index_unavailable();
                        foreach ( $forum_themes as $theme ) {
                            if ( ! is_array( $theme ) ) return iarf_topic_index_unavailable();
                            if ( ! array_key_exists( 'slug', $theme ) ) continue;
                            if ( ! is_string( $theme['slug'] ) ) return iarf_topic_index_unavailable();
                            if ( 'meetings' === $theme['slug'] || 'meeting' === $theme['slug'] ) {
                                $meetings_theme_slug = $theme['slug'];
                                break;
                            }
                        }
                    }

                    if ( '' === $existing_title ) {
                        $saved = IARF_Resource_Activity_Service::write_meta( $activity_id, 'iarf_topic_title', sanitize_text_field( $source['title'] ) );
                        if ( is_wp_error( $saved ) ) return $saved;
                        if ( true !== $saved ) return iarf_topic_index_unavailable();
                    }
                    if ( '' === $existing_theme && '' !== $meetings_theme_slug ) {
                        $saved = IARF_Resource_Activity_Service::write_meta( $activity_id, 'iarf_theme_slug', $meetings_theme_slug );
                        if ( is_wp_error( $saved ) ) return $saved;
                        if ( true !== $saved ) return iarf_topic_index_unavailable();
                    }
                    return true;
                } catch ( Throwable $error ) {
                    return iarf_topic_index_unavailable();
                }
            }, $replacement_title, true, true );
        } );
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    }
}

/**
 * Replace the topic projection after meeting metadata has been safely repaired.
 */
function iarf_rebuild_topics_index() {
    global $wpdb;

    if ( ! function_exists( 'buddypress' ) ) {
        return new WP_Error( 'missing_buddypress', 'BuddyPress is required to rebuild the topics index.' );
    }

    try {
        $bp = buddypress();
        if ( empty( $bp->activity ) || empty( $bp->activity->table_name ) || empty( $bp->activity->table_name_meta ) ) {
            return new WP_Error( 'missing_activity_tables', 'BuddyPress activity tables are not available.' );
        }

        // Ensure table exists before repairing metadata or replacing the projection.
        iarf_topics_index_install();

        $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
        $exists_sql = iarf_topic_index_prepare( $wpdb, 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meetings_table ) );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $meeting_table_found = $wpdb->get_var( $exists_sql );
        if ( ! iarf_topic_index_database_clean( $wpdb ) || false === $meeting_table_found
            || ( null !== $meeting_table_found && ! is_string( $meeting_table_found ) ) ) {
            return iarf_topic_index_unavailable();
        }

        if ( $meeting_table_found === $meetings_table ) {
            $meeting_sql = iarf_topic_index_prepare( $wpdb, "
                SELECT a.id, a.item_id AS group_id, m.title, m.id AS meeting_id
                FROM %i a
                JOIN %i m ON a.secondary_item_id = m.id
                WHERE a.type = %s AND a.component = %s AND a.is_spam = 0
            ", $bp->activity->table_name, $meetings_table, 'new_group_meeting', 'groups' );
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
            $meeting_activities = $wpdb->get_results( $meeting_sql );
            if ( ! is_array( $meeting_activities ) || ! iarf_topic_index_database_clean( $wpdb ) ) {
                return iarf_topic_index_unavailable();
            }
            foreach ( $meeting_activities as $m_act ) {
                if ( ! is_object( $m_act ) || ! isset( $m_act->id, $m_act->group_id, $m_act->meeting_id )
                    || ! property_exists( $m_act, 'title' ) || ! is_string( $m_act->title )
                    || ! preg_match( '/^[1-9][0-9]*$/D', (string) $m_act->id )
                    || ! preg_match( '/^[1-9][0-9]*$/D', (string) $m_act->group_id )
                    || ! preg_match( '/^[1-9][0-9]*$/D', (string) $m_act->meeting_id ) ) {
                    return iarf_topic_index_unavailable();
                }
            }
            foreach ( $meeting_activities as $m_act ) {
                $repaired = iarf_repair_meeting_topic_meta( $m_act );
                if ( is_wp_error( $repaired ) ) return $repaired;
            }
        }

        // Discover all scopes before the destructive replacement begins.
        $combinations = iarf_topic_index_source_combinations();
        if ( is_wp_error( $combinations ) ) return $combinations;
        if ( ! is_array( $combinations ) ) return iarf_topic_index_unavailable();

        $count = iarf_topic_index_replace_all( $combinations );
        if ( is_wp_error( $count ) ) return $count;

        return [
            'count' => $count,
            'total_combinations' => count( $combinations ),
        ];
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    }
}

/**
 * Replace every topic row in one transaction. Readers keep the old rows until COMMIT, and a failure
 * at any step rolls the projection back to the rows it held before.
 *
 * @param array $combinations Topic scopes discovered before the replacement.
 * @return int|WP_Error Number of scopes written.
 */
function iarf_topic_index_replace_all( array $combinations ) {
    global $wpdb;

    $started = false;
    $committed = false;
    try {
        $wpdb->last_error = '';
        $begun = $wpdb->query( 'START TRANSACTION' );
        if ( false === $begun || ! iarf_topic_index_database_clean( $wpdb ) ) {
            return new WP_Error( 'topic_index_rebuild_failed', 'The existing topic index could not be replaced.', [ 'status' => 503 ] );
        }
        $started = true;

        $delete_sql = iarf_topic_index_prepare( $wpdb, 'DELETE FROM %i', $wpdb->prefix . 'iarf_topics_index' );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Checked iarf_topic_index_prepare() binds fixed identifiers and scalar values before this query.
        $deleted = $wpdb->query( $delete_sql );
        if ( ! is_int( $deleted ) || $deleted < 0 || ! iarf_topic_index_database_clean( $wpdb ) ) {
            return new WP_Error( 'topic_index_rebuild_failed', 'The existing topic index could not be replaced.', [ 'status' => 503 ] );
        }

        $count = 0;
        foreach ( $combinations as $combo ) {
            $result = iarf_recalculate_topic_index( $combo->title, $combo->group_id );
            if ( is_wp_error( $result ) ) return $result;
            if ( true !== $result ) return iarf_topic_index_unavailable();
            $count++;
        }

        $wpdb->last_error = '';
        $finished = $wpdb->query( 'COMMIT' );
        if ( false === $finished || ! iarf_topic_index_database_clean( $wpdb ) ) {
            return new WP_Error( 'topic_index_rebuild_failed', 'The existing topic index could not be replaced.', [ 'status' => 503 ] );
        }
        $committed = true;
        return $count;
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    } finally {
        if ( $started && ! $committed ) {
            $wpdb->last_error = '';
            $wpdb->query( 'ROLLBACK' );
        }
    }
}

/**
 * 4. WP-CLI Command
 */
if ( defined('WP_CLI') && WP_CLI ) {
    add_action( 'cli_init', function() {
        WP_CLI::add_command( 'iarf rebuild-topics', function() {
            $result = iarf_rebuild_topics_index();

            if ( is_wp_error($result) ) {
                WP_CLI::error( $result->get_error_message() );
                return;
            }

            $count = (int) ($result['count'] ?? 0);
            WP_CLI::success( "Successfully rebuilt index for {$count} topics." );
        }, [
            'shortdesc' => 'Rebuilds the iarf_topics_index table from BuddyPress activity data.',
        ] );
    } );
}

/**
 * 5. Helper to find a topic from an Activity ID
 */

/**
 * The group a topic activity belongs to, 0 for the sitewide topics. A reply is filed under
 * component 'activity' with its post's id as item_id, so it takes the group from its post.
 *
 * @param object $activity BP_Activity_Activity or a row with type, component and item_id.
 */
function iarf_topic_index_group_id_for_activity( $activity ) {
    if ( 'activity_comment' === (string) $activity->type ) {
        $post = new BP_Activity_Activity( (int) $activity->item_id );
        return ( ! empty( $post->id ) && 'groups' === (string) $post->component ) ? (int) $post->item_id : 0;
    }
    return 'groups' === (string) $activity->component ? (int) $activity->item_id : 0;
}

function iarf_trigger_index_sync_for_activity( $activity_id ) {
    try {
        if ( ! class_exists( 'BP_Activity_Activity' ) ) return iarf_topic_index_unavailable();
        $activity = new BP_Activity_Activity( $activity_id );
        if ( empty( $activity->id ) ) return true;

        $group_id = iarf_topic_index_group_id_for_activity( $activity );

        // A reply has its post's topic.
        $topic_id = 'activity_comment' === $activity->type ? $activity->item_id : $activity->id;
        $topic_title = bp_activity_get_meta( $topic_id, 'iarf_topic_title', true );
        if ( is_wp_error( $topic_title ) ) return $topic_title;

        if ( ! $topic_title ) return true;
        $result = iarf_recalculate_topic_index( $topic_title, $group_id );
        if ( is_wp_error( $result ) ) return $result;
        return true === $result ? true : iarf_topic_index_unavailable();
    } catch ( Throwable $error ) {
        return iarf_topic_index_unavailable();
    }
}

/**
 * Recalculate, a few seconds on, the topics of activities about to be deleted. `$args` are those of
 * `bp_activity_delete()`. A reply is asked for explicitly (`display_comments`): BuddyPress leaves
 * replies out of `bp_activity_get()` otherwise, and a deleted reply must lower its topic's count.
 */
function iarf_schedule_topic_recalc_for_deleted_activities( $args ) {
    if ( ! is_array( $args ) ) return;

    $get_args = [ 'show_hidden' => true, 'display_comments' => 'stream' ];
    if ( ! empty( $args['id'] ) ) {
        $get_args['in'] = $args['id'];
    } elseif ( ! empty( $args['item_id'] ) || ! empty( $args['user_id'] ) ) {
        $get_args['filter'] = [
            'user_id'      => $args['user_id'] ?? false,
            'object'       => $args['component'] ?? false,
            'action'       => $args['type'] ?? false,
            'primary_id'   => $args['item_id'] ?? false,
            'secondary_id' => $args['secondary_item_id'] ?? false,
        ];
    } else {
        return;
    }

    $activities = bp_activity_get( $get_args );
    if ( empty( $activities['activities'] ) ) return;

    foreach ( $activities['activities'] as $act ) {
        // A reply has its post's topic (and group).
        $topic = bp_activity_get_meta( 'activity_comment' === $act->type ? $act->item_id : $act->id, 'iarf_topic_title', true );
        if ( $topic ) {
            wp_schedule_single_event( time() + 5, 'iarf_async_recalc_topic', [ $topic, iarf_topic_index_group_id_for_activity( $act ) ] );
        }
    }
}
