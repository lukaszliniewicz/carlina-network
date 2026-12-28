<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-tags.php';
require_once __DIR__ . '/topic-access-title-rule.php';

function iarf_topic_access_get_table_name() {
    global $wpdb;
    return $wpdb->prefix . 'iarf_topic_access';
}

const IARF_TOPIC_ACCESS_DB_VERSION = '1.0.0';

/** Installs the table when the stored version is not the code's. The version is stored only once the table is there. */
function iarf_topic_access_ensure_schema() {
    if ( get_option( 'iarf_topic_access_db_version' ) === IARF_TOPIC_ACCESS_DB_VERSION ) {
        return true;
    }
    iarf_topic_access_install();
    if ( ! IARF_Schema_Migrator::tables_exist( iarf_topic_access_get_table_name() ) ) {
        error_log( 'iarf-network: topic access table could not be created.' );
        return false;
    }
    update_option( 'iarf_topic_access_db_version', IARF_TOPIC_ACCESS_DB_VERSION );
    return true;
}

function iarf_topic_access_install() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    $table = iarf_topic_access_get_table_name();

    $sql = "CREATE TABLE $table (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        group_id bigint(20) NOT NULL,
        topic_title varchar(255) NOT NULL,
        user_id bigint(20) NOT NULL,
        granted_by bigint(20) DEFAULT 0,
        source_activity_id bigint(20) DEFAULT 0,
        status varchar(20) NOT NULL DEFAULT 'active',
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY unique_topic_user (group_id, topic_title(191), user_id),
        KEY idx_user_status (user_id, status, updated_at),
        KEY idx_group_topic_status (group_id, topic_title(191), status),
        KEY idx_source_activity (source_activity_id)
    ) $charset_collate;";

    dbDelta( $sql );
}

add_action( 'init', 'iarf_topic_access_ensure_schema' );

function iarf_topic_access_normalize_title( $topic_title ) {
    return trim( sanitize_text_field( (string) $topic_title ) );
}

function iarf_topic_access_is_site_admin( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return false;

    if ( user_can( $user_id, 'manage_options' ) ) {
        return true;
    }

    if ( function_exists( 'is_super_admin' ) ) {
        return is_super_admin( $user_id );
    }

    return false;
}

function iarf_user_has_full_group_access( $user_id, $group_id ) {
    $group_id = (int) $group_id;
    $user_id  = (int) $user_id;
    if ( $group_id <= 0 ) return false;

    $group = groups_get_group( [ 'group_id' => $group_id ] );
    if ( empty( $group ) || empty( $group->id ) ) return false;

    if ( $group->status === 'public' ) {
        return true;
    }

    if ( iarf_topic_access_is_site_admin( $user_id ) ) {
        return true;
    }

    if ( ! $user_id ) {
        return false;
    }

    return groups_is_user_admin( $user_id, $group_id )
        || groups_is_user_mod( $user_id, $group_id )
        || groups_is_user_member( $user_id, $group_id );
}

function iarf_user_can_post_to_group( $user_id, $group_id ) {
    $group_id = (int) $group_id;
    $user_id  = (int) $user_id;
    if ( $group_id <= 0 || $user_id <= 0 ) return false;

    if ( iarf_topic_access_is_site_admin( $user_id ) ) {
        return true;
    }

    return groups_is_user_admin( $user_id, $group_id )
        || groups_is_user_mod( $user_id, $group_id )
        || groups_is_user_member( $user_id, $group_id );
}

/**
 * SQL that keeps only grant rows whose person is not banned from the row's group. A ban leaves the
 * grant row in place, so every check that opens a discussion to a guest asks for this as well.
 */
function iarf_topic_access_not_banned_sql( $alias ) {
    global $wpdb;
    $members = $wpdb->prefix . 'bp_groups_members';
    return "NOT EXISTS (
        SELECT 1 FROM {$members} bm
        WHERE bm.group_id = {$alias}.group_id
          AND bm.user_id = {$alias}.user_id
          AND bm.is_banned = 1
    )";
}

function iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title = '' ) {
    $group_id = (int) $group_id;
    $user_id  = (int) $user_id;

    if ( $group_id <= 0 ) {
        return 'none';
    }

    if ( iarf_user_has_full_group_access( $user_id, $group_id ) ) {
        return 'full_group';
    }

    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    if ( ! $user_id || $topic_title === '' ) {
        return 'none';
    }

    global $wpdb;
    $table = iarf_topic_access_get_table_name();

    $allowed = $wpdb->get_var( $wpdb->prepare(
        "SELECT 1
         FROM {$table} t
         WHERE t.group_id = %d
           AND t.topic_title = %s
           AND t.user_id = %d
           AND t.status = 'active'
           AND " . iarf_topic_access_not_banned_sql( 't' ) . "
         LIMIT 1",
        $group_id,
        $topic_title,
        $user_id
    ) );

    return $allowed ? 'topic_guest' : 'none';
}

function iarf_can_view_group_topic( $user_id, $group_id, $topic_title ) {
    $mode = iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title );
    return in_array( $mode, [ 'full_group', 'topic_guest' ], true );
}

function iarf_can_reply_group_topic( $user_id, $group_id, $topic_title ) {
    $mode = iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title );
    return in_array( $mode, [ 'full_group', 'topic_guest' ], true );
}

function iarf_user_is_explicit_group_participant( $user_id, $group_id ) {
    $user_id = (int) $user_id;
    $group_id = (int) $group_id;
    if ( $user_id <= 0 || $group_id <= 0 ) return false;
    if ( iarf_topic_access_is_site_admin( $user_id ) ) return true;

    return groups_is_user_admin( $user_id, $group_id )
        || groups_is_user_mod( $user_id, $group_id )
        || groups_is_user_member( $user_id, $group_id );
}

function iarf_activity_root_object( $activity ) {
    if ( is_numeric( $activity ) ) {
        $activity = new BP_Activity_Activity( (int) $activity );
    } elseif ( is_array( $activity ) && ! empty( $activity['id'] ) ) {
        $activity = new BP_Activity_Activity( (int) $activity['id'] );
    }

    if ( ! is_object( $activity ) || empty( $activity->id ) ) return null;
    if ( (string) $activity->type !== 'activity_comment' ) return $activity;

    $root_id = (int) $activity->item_id;
    if ( $root_id <= 0 ) return null;
    $root = new BP_Activity_Activity( $root_id );
    return ! empty( $root->id ) ? $root : null;
}

/**
 * Conservative Stage 1 activity projection guard.
 *
 * Public activity is visible anonymously. Hidden site activity and activity
 * in private/hidden groups needs an explicit relationship to the resource.
 */
function iarf_user_can_view_activity( $activity, $user_id = null ) {
    $root = iarf_activity_root_object( $activity );
    if ( ! $root || ! empty( $root->is_spam ) ) return false;

    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;

    if ( function_exists( 'iarf_activity_owner_is_visible' ) ) {
        $owner_id = filter_var( $root->user_id ?? null, FILTER_VALIDATE_INT );
        if ( false === $owner_id || ! iarf_activity_owner_is_visible( (int) $owner_id, $user_id ) ) return false;
    }

    // Course discussions are hidden sitewide, not hidden from their participants.
    // Recheck course access even for the author, since enrollment can be revoked.
    $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( (int) $root->id, 'iarf_activity_tags', true ) );
    if ( $course_ids ) {
        if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) return false;
        foreach ( $course_ids as $course_id ) {
            $course = IARF_LMS_Access_Policy::course( $course_id );
            if ( ! $course || ! IARF_LMS_Access_Policy::can_read_discussion( $course, $user_id ) ) return false;
        }
        if ( (string) $root->component !== 'groups' ) return true;
    }

    if ( $user_id > 0 && ( iarf_topic_access_is_site_admin( $user_id ) || (int) $root->user_id === $user_id ) ) {
        return true;
    }

    $hide_sitewide = ! empty( $root->hide_sitewide );
    if ( (string) $root->component !== 'groups' ) {
        return ! $hide_sitewide;
    }

    $group_id = (int) $root->item_id;
    $group = groups_get_group( [ 'group_id' => $group_id ] );
    if ( ! $group || empty( $group->id ) ) return false;
    if ( (string) $group->status === 'public' && ! $hide_sitewide ) return true;
    if ( iarf_user_is_explicit_group_participant( $user_id, $group_id ) ) return true;

    $meeting_id = (int) bp_activity_get_meta( (int) $root->id, 'iarf_meeting_id', true );
    if (
        $user_id > 0
        && $meeting_id > 0
        && function_exists( 'iarf_meetings_user_is_participant' )
        && iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id )
    ) {
        return true;
    }

    $topic_title = bp_activity_get_meta( (int) $root->id, 'iarf_topic_title', true );
    return $user_id > 0
        && $topic_title !== ''
        && iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title ) === 'topic_guest';
}

/**
 * Course participation rule only: for a root tagged `course-<id>`, every tagged
 * course must allow this user to join its discussion (staff analysts read but
 * do not take part). Anything not course-tagged returns true; every other gate
 * (visibility, approval, group membership, ...) still applies separately.
 */
function iarf_user_can_participate_in_activity( $activity, $user_id = null ): bool {
    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;

    $root = iarf_activity_root_object( $activity );
    if ( ! $root ) return false;

    $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( (int) $root->id, 'iarf_activity_tags', true ) );
    if ( empty( $course_ids ) ) {
        return true;
    }
    if ( ! class_exists( 'IARF_LMS_Access_Policy' ) ) return false;
    foreach ( $course_ids as $course_id ) {
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course || ! IARF_LMS_Access_Policy::can_join_discussion( $course, $user_id ) ) return false;
    }
    return true;
}

/**
 * A person invited to a meeting takes part in its group's discussion only while not banned from that
 * group. The invitation row stays after a ban, so the ban is checked here as well.
 */
function iarf_topic_access_meeting_invitee( $user_id, $meeting_id, $group_id ) {
    if ( ! function_exists( 'iarf_meetings_user_is_participant' ) ) return false;
    if ( ! iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id ) ) return false;

    global $wpdb;
    $members = $wpdb->prefix . 'bp_groups_members';
    $banned  = $wpdb->get_var( $wpdb->prepare(
        "SELECT 1 FROM {$members} WHERE group_id = %d AND user_id = %d AND is_banned = 1 LIMIT 1",
        (int) $group_id,
        (int) $user_id
    ) );
    return ! $banned;
}

function iarf_user_can_reply_to_activity( $activity, $user_id = null ) {
    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;
    if ( $user_id <= 0 || ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) ) {
        return false;
    }

    $root = iarf_activity_root_object( $activity );
    if ( ! $root || ! iarf_user_can_view_activity( $root, $user_id ) ) return false;

    // Viewing a course discussion no longer implies posting in it (staff
    // analysts read only), so course-tagged replies recheck the posting right.
    if ( ! iarf_user_can_participate_in_activity( $root, $user_id ) ) return false;

    if ( (string) $root->component !== 'groups' ) return true;

    $group_id = (int) $root->item_id;
    if ( iarf_user_is_explicit_group_participant( $user_id, $group_id ) ) return true;
    $meeting_id = (int) bp_activity_get_meta( (int) $root->id, 'iarf_meeting_id', true );
    if ( $meeting_id > 0 && iarf_topic_access_meeting_invitee( $user_id, $meeting_id, $group_id ) ) return true;
    $topic_title = bp_activity_get_meta( (int) $root->id, 'iarf_topic_title', true );
    return $topic_title !== ''
        && iarf_get_group_topic_access_mode( $user_id, $group_id, $topic_title ) === 'topic_guest';
}

function iarf_activity_liker_identities_visible( $activity, $user_id = null ) {
    $user_id = $user_id === null ? get_current_user_id() : (int) $user_id;
    return $user_id > 0
        && ( ! function_exists( 'iarf_user_is_approved' ) || iarf_user_is_approved( $user_id ) )
        && iarf_user_can_view_activity( $activity, $user_id );
}

function iarf_can_invite_external_to_topic( $user_id, $group_id ) {
    $group_id = (int) $group_id;
    $user_id  = (int) $user_id;

    if ( $group_id <= 0 || $user_id <= 0 ) return false;

    if ( iarf_topic_access_is_site_admin( $user_id ) ) {
        return true;
    }

    return groups_is_user_admin( $user_id, $group_id ) || groups_is_user_mod( $user_id, $group_id );
}

function iarf_topic_access_grant( $group_id, $topic_title, $target_user_id, $granted_by = 0, $source_activity_id = 0 ) {
    $group_id        = (int) $group_id;
    $target_user_id  = (int) $target_user_id;
    $granted_by      = (int) $granted_by;
    $source_activity = (int) $source_activity_id;
    $topic_title     = iarf_topic_access_normalize_title( $topic_title );

    if ( $group_id <= 0 || $target_user_id <= 0 || $topic_title === '' ) {
        return false;
    }

    global $wpdb;
    $table = iarf_topic_access_get_table_name();
    $now   = current_time( 'mysql' );

    $result = $wpdb->query( $wpdb->prepare(
        "INSERT INTO {$table}
            (group_id, topic_title, user_id, granted_by, source_activity_id, status, created_at, updated_at)
         VALUES
            (%d, %s, %d, %d, %d, 'active', %s, %s)
         ON DUPLICATE KEY UPDATE
            granted_by = VALUES(granted_by),
            source_activity_id = CASE WHEN VALUES(source_activity_id) > 0 THEN VALUES(source_activity_id) ELSE source_activity_id END,
            status = 'active',
            updated_at = VALUES(updated_at)",
        $group_id,
        $topic_title,
        $target_user_id,
        $granted_by,
        $source_activity,
        $now,
        $now
    ) );

    return $result !== false;
}

function iarf_topic_access_revoke( $group_id, $topic_title, $target_user_id ) {
    $group_id       = (int) $group_id;
    $target_user_id = (int) $target_user_id;
    $topic_title    = iarf_topic_access_normalize_title( $topic_title );

    if ( $group_id <= 0 || $target_user_id <= 0 || $topic_title === '' ) {
        return false;
    }

    global $wpdb;
    $table = iarf_topic_access_get_table_name();

    $updated = $wpdb->update(
        $table,
        [
            'status' => 'revoked',
            'updated_at' => current_time( 'mysql' ),
        ],
        [
            'group_id' => $group_id,
            'topic_title' => $topic_title,
            'user_id' => $target_user_id,
        ],
        [ '%s', '%s' ],
        [ '%d', '%s', '%d' ]
    );

    return $updated !== false;
}

/**
 * Delete guest access to a group's discussions: one person's, when a removed, banned
 * or departed member loses it, or every guest of the group when the group is deleted.
 * The group is always named; an invalid person id deletes nothing.
 */
function iarf_topic_access_remove_guests( $group_id, $user_id = null ) {
    $group_id = (int) $group_id;
    if ( $group_id <= 0 ) return false;

    $where = [ 'group_id' => $group_id ];
    if ( null !== $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;
        $where['user_id'] = $user_id;
    }

    global $wpdb;
    return false !== $wpdb->delete(
        iarf_topic_access_get_table_name(),
        $where,
        array_fill( 0, count( $where ), '%d' )
    );
}

function iarf_get_topic_guest_user_ids( $group_id, $topic_title ) {
    $group_id    = (int) $group_id;
    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    if ( $group_id <= 0 || $topic_title === '' ) return [];

    global $wpdb;
    $table = iarf_topic_access_get_table_name();

    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT t.user_id
         FROM {$table} t
         WHERE t.group_id = %d
           AND t.topic_title = %s
           AND t.status = 'active'
           AND " . iarf_topic_access_not_banned_sql( 't' ),
        $group_id,
        $topic_title
    ) );

    return array_map( 'intval', $ids );
}

/**
 * Keeps the author's answer to the guest question on a post for the mention scan to read. An answer that
 * is not yes clears the mark, so an edit without the answer grants nothing new. Grants already made are
 * rows of their own and stay in place.
 */
function iarf_topic_access_remember_guest_answer( int $activity_id, bool $granted ): void {
    if ( $granted ) {
        bp_activity_update_meta( $activity_id, '_iarf_grant_guest_access', 1 );
    } else {
        bp_activity_delete_meta( $activity_id, '_iarf_grant_guest_access' );
    }
}

/** Active guests of one topic, oldest grant first, with the time each got access. */
function iarf_topic_access_guest_list( $group_id, $topic_title ) {
    $group_id    = (int) $group_id;
    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    if ( $group_id <= 0 || $topic_title === '' ) return [];

    global $wpdb;
    $table = iarf_topic_access_get_table_name();

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT t.user_id, t.created_at
         FROM {$table} t
         WHERE t.group_id = %d
           AND t.topic_title = %s
           AND t.status = 'active'
           AND " . iarf_topic_access_not_banned_sql( 't' ) . "
         ORDER BY t.created_at ASC, t.user_id ASC",
        $group_id,
        $topic_title
    ) );

    $guests = [];
    foreach ( (array) $rows as $row ) {
        $user_id  = (int) $row->user_id;
        $guests[] = [
            'user_id'      => $user_id,
            'display_name' => bp_core_get_user_displayname( $user_id ),
            // The name a mention carries in a post, so the composer can tell who is already a guest.
            'mention_name' => function_exists( 'bp_activity_get_user_mentionname' ) ? (string) bp_activity_get_user_mentionname( $user_id ) : '',
            'since'        => (string) $row->created_at,
        ];
    }
    return $guests;
}

/**
 * Stops a former guest from being notified about the topic's posts: removes the user from the
 * follower list of every root post of this topic in this group.
 */
function iarf_topic_access_unfollow_topic( $group_id, $topic_title, $user_id ) {
    $group_id    = (int) $group_id;
    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    $user_id     = (int) $user_id;
    if ( $group_id <= 0 || $topic_title === '' || $user_id <= 0 ) return false;

    global $wpdb;
    $bp = buddypress();
    $root_ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT a.id
         FROM {$bp->activity->table_name} a
         JOIN {$bp->activity->table_name_meta} m
           ON a.id = m.activity_id
         WHERE a.component = 'groups'
           AND a.item_id = %d
           AND a.type != 'activity_comment'
           AND m.meta_key = 'iarf_topic_title'
           AND m.meta_value = %s",
        $group_id,
        $topic_title
    ) );

    foreach ( array_map( 'intval', (array) $root_ids ) as $root_id ) {
        $subscribers = bp_activity_get_meta( $root_id, 'iarf_activity_subscribers', true );
        if ( ! is_array( $subscribers ) ) continue;
        $kept = array_values( array_filter( $subscribers, static fn( $id ) => (int) $id !== $user_id ) );
        if ( count( $kept ) === count( $subscribers ) ) continue;
        bp_activity_update_meta( $root_id, 'iarf_activity_subscribers', $kept );
    }
    return true;
}

function iarf_topic_access_delete_topic( $group_id, $topic_title ) {
    $group_id    = (int) $group_id;
    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    if ( $group_id <= 0 || $topic_title === '' ) return false;

    global $wpdb;
    $table = iarf_topic_access_get_table_name();

    $deleted = $wpdb->delete(
        $table,
        [ 'group_id' => $group_id, 'topic_title' => $topic_title ],
        [ '%d', '%s' ]
    );

    return $deleted !== false;
}

/**
 * Fresh mutable database diagnostic, including deliberately malformed diagnostics.
 * @phpstan-impure
 */
function iarf_topic_access_database_clean( $database ) {
    return isset( $database->last_error ) && is_string( $database->last_error ) && '' === $database->last_error;
}

/** The grant rows of one title in one group, read for update. Null when the read cannot be trusted. */
function iarf_topic_access_locked_title_rows( $group_id, $topic_title ) {
    global $wpdb;
    $table = iarf_topic_access_get_table_name();
    $wpdb->last_error = '';
    $sql = $wpdb->prepare( 'SELECT id,user_id,granted_by,source_activity_id,status,topic_title FROM %i WHERE group_id=%d AND topic_title=%s FOR UPDATE', $table, (int) $group_id, $topic_title );
    if ( ! is_string( $sql ) || ! iarf_topic_access_database_clean( $wpdb ) ) return null;
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed current read binds table and scope immediately above.
    $rows = $wpdb->get_results( $sql );
    return is_array( $rows ) && iarf_topic_access_database_clean( $wpdb ) ? $rows : null;
}

/**
 * Two title reads that return the same grant rows: the table's collation makes the two
 * spellings one title. An empty read never matches.
 */
function iarf_topic_access_same_grant_ids( array $first, array $second ): bool {
    if ( ! $first ) return false;
    $ids = static fn( array $rows ): array => array_map( static fn( $row ): int => (int) $row->id, $rows );
    $a = $ids( $first );
    $b = $ids( $second );
    sort( $a, SORT_NUMERIC );
    sort( $b, SORT_NUMERIC );
    return $a === $b;
}

/** Gives the same grant rows the new spelling in place, so no guest is copied or removed. */
function iarf_topic_access_respell_grants( $group_id, $old_topic, $new_topic, array $rows ): bool {
    global $wpdb;
    $table = iarf_topic_access_get_table_name();
    $wpdb->last_error = '';
    $sql = $wpdb->prepare( 'UPDATE %i SET topic_title=%s WHERE group_id=%d AND topic_title=%s', $table, $new_topic, (int) $group_id, $old_topic );
    if ( ! is_string( $sql ) || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed update binds table and both spellings immediately above.
    $updated = $wpdb->query( $sql );
    if ( ! is_int( $updated ) || $updated < 0 || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
    $after = iarf_topic_access_locked_title_rows( $group_id, $new_topic );
    if ( null === $after || ! iarf_topic_access_same_grant_ids( $rows, $after ) ) return false;
    foreach ( $after as $row ) {
        if ( $new_topic !== (string) $row->topic_title ) return false;
    }
    return true;
}

/**
 * Copies the active grants of the old title to a new title that no discussion holds yet, and reads
 * the copies back.
 */
function iarf_topic_access_copy_grants( $group_id, $new_topic, array $rows ): bool {
    global $wpdb;
    $table = iarf_topic_access_get_table_name();
    $expected = [];
    foreach ( $rows as $row ) {
        if ( ! is_object( $row ) || ! isset( $row->status, $row->user_id, $row->granted_by, $row->source_activity_id ) ) return false;
        if ( 'active' !== $row->status ) continue;
        $wpdb->last_error = '';
        $granted = iarf_topic_access_grant( $group_id, $new_topic, (int) $row->user_id, (int) $row->granted_by, (int) $row->source_activity_id );
        if ( true !== $granted || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
        $expected[(int) $row->user_id] = $row;
    }
    if ( ! $expected ) return true;
    $sql = $wpdb->prepare( 'SELECT user_id,granted_by,source_activity_id,status FROM %i WHERE group_id=%d AND topic_title=%s FOR UPDATE', $table, $group_id, $new_topic );
    if ( ! is_string( $sql ) || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- One current destination read binds table and exact scope above.
    $saved = $wpdb->get_results( $sql );
    if ( ! is_array( $saved ) || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
    $seen = [];
    foreach ( $saved as $grant ) {
        if ( ! is_object( $grant ) || ! isset( $grant->status, $grant->user_id, $grant->granted_by, $grant->source_activity_id ) ) return false;
        $user_id = (int) $grant->user_id;
        if ( ! isset( $expected[$user_id] ) ) continue;
        $row = $expected[$user_id];
        if ( isset( $seen[$user_id] ) || 'active' !== $grant->status || (int) $grant->granted_by !== (int) $row->granted_by || ( (int) $row->source_activity_id > 0 && (int) $grant->source_activity_id !== (int) $row->source_activity_id ) ) return false;
        $seen[$user_id] = true;
    }
    return count( $seen ) === count( $expected );
}

/**
 * Whether a root post of the group other than $root_id carries this title, read the way the topic
 * lookups read it. A failed read throws, so no grant moves on a guess.
 */
function iarf_topic_access_title_has_other_root( $group_id, $topic_title, $root_id ): bool {
    global $wpdb;
    $bp = buddypress();
    $wpdb->last_error = '';
    $sql = $wpdb->prepare(
        "SELECT a.id
         FROM {$bp->activity->table_name} a
         JOIN {$bp->activity->table_name_meta} m
           ON a.id = m.activity_id
         WHERE a.component = 'groups'
           AND a.item_id = %d
           AND a.type != 'activity_comment'
           AND a.id != %d
           AND m.meta_key = 'iarf_topic_title'
           AND m.meta_value = %s
         LIMIT 1",
        (int) $group_id,
        (int) $root_id,
        $topic_title
    );
    if ( ! is_string( $sql ) || ! iarf_topic_access_database_clean( $wpdb ) ) throw new RuntimeException( 'Topic root check failed.' );
    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The root lookup binds the group, the post and the title above.
    $found = $wpdb->get_var( $sql );
    if ( ! iarf_topic_access_database_clean( $wpdb ) ) throw new RuntimeException( 'Topic root check failed.' );
    return null !== $found;
}

/**
 * Moves the grants of a topic when a root post leaves its title (see iarf_topic_access_title_change_plan()).
 * $renamed_root_id is that post; it already carries the new title, so it does not count as another post.
 */
function iarf_topic_access_rename_topic( $group_id, $old_topic_title, $new_topic_title, $renamed_root_id = 0 ) {
    $group_id = (int) $group_id;
    $old_topic = iarf_topic_access_normalize_title( $old_topic_title );
    $new_topic = iarf_topic_access_normalize_title( $new_topic_title );
    $renamed_root_id = (int) $renamed_root_id;
    if ( $group_id <= 0 || '' === $old_topic ) return false;
    if ( $new_topic === $old_topic ) return true;
    global $wpdb;
    $table = iarf_topic_access_get_table_name();
    try {
        $rows = iarf_topic_access_locked_title_rows( $group_id, $old_topic );
        if ( null === $rows ) return false;
        $new_rows = '' === $new_topic ? [] : iarf_topic_access_locked_title_rows( $group_id, $new_topic );
        if ( null === $new_rows ) return false;
        // Capitals and accents: the table's collation reads both spellings as one title, so the rows stay.
        if ( iarf_topic_access_same_grant_ids( $rows, $new_rows ) ) return iarf_topic_access_respell_grants( $group_id, $old_topic, $new_topic, $rows );
        $plan = iarf_topic_access_title_change_plan(
            iarf_topic_access_title_has_other_root( $group_id, $old_topic, $renamed_root_id ),
            '' !== $new_topic && ! $new_rows && ! iarf_topic_access_title_has_other_root( $group_id, $new_topic, $renamed_root_id )
        );
        if ( 'keep' === $plan ) return true;
        if ( 'carry' === $plan && ! iarf_topic_access_copy_grants( $group_id, $new_topic, $rows ) ) return false;
        if ( $rows ) {
            // A failed copy/read never reaches this destructive step. No rollback of earlier copies is implied.
            $ids = array_map( static fn( $row ): int => (int) $row->id, $rows );
            $wpdb->last_error = '';
            $sql = $wpdb->prepare( 'DELETE FROM %i WHERE group_id=%d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...array_merge( [ $table, $group_id ], $ids ) );
            if ( ! is_string( $sql ) || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The delete binds the group and exactly the rows read above.
            $deleted = $wpdb->query( $sql );
            if ( ! is_int( $deleted ) || $deleted < 0 || ! iarf_topic_access_database_clean( $wpdb ) ) return false;
        }
        $remaining = iarf_topic_access_locked_title_rows( $group_id, $old_topic );
        return is_array( $remaining ) && [] === $remaining;
    } catch ( Throwable $error ) { return false; }
}

function iarf_topic_access_subscribe_user_to_root( $root_activity_id, $user_id ) {
    $root_activity_id = (int) $root_activity_id;
    $user_id          = (int) $user_id;
    if ( $root_activity_id <= 0 || $user_id <= 0 ) return;

    $subscribers = bp_activity_get_meta( $root_activity_id, 'iarf_activity_subscribers', true );
    if ( ! is_array( $subscribers ) ) {
        $subscribers = [];
    }

    if ( ! in_array( $user_id, $subscribers, true ) ) {
        $subscribers[] = $user_id;
        bp_activity_update_meta( $root_activity_id, 'iarf_activity_subscribers', array_values( array_unique( $subscribers ) ) );
    }
}

/**
 * The topic's first post. Replies move a post's `date_recorded` to their own time and keep the
 * original in `iarf_created_at`, so the order uses that.
 *
 * @param int[] $hidden_owner_ids Skip posts by these owners (`iarf_activity_hidden_owner_ids()`),
 *                                so a reader gets the first post they can see.
 */
function iarf_topic_access_get_root_activity_id( $group_id, $topic_title, array $hidden_owner_ids = [] ) {
    $group_id    = (int) $group_id;
    $topic_title = iarf_topic_access_normalize_title( $topic_title );
    if ( $group_id <= 0 || $topic_title === '' ) return 0;

    global $wpdb;
    $bp = buddypress();
    $hidden_ids = array_values( array_filter( array_map( 'intval', $hidden_owner_ids ), static fn( $id ) => $id > 0 ) );
    $owner_sql = $hidden_ids ? 'AND a.user_id NOT IN (' . implode( ',', $hidden_ids ) . ')' : '';

    $root_id = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT a.id
         FROM {$bp->activity->table_name} a
         JOIN {$bp->activity->table_name_meta} m
           ON a.id = m.activity_id
         LEFT JOIN {$bp->activity->table_name_meta} created_meta
           ON a.id = created_meta.activity_id AND created_meta.meta_key = 'iarf_created_at'
         WHERE a.component = 'groups'
            AND a.item_id = %d
            AND a.type != 'activity_comment'
            AND a.is_spam = 0
            AND m.meta_key = 'iarf_topic_title'
            AND m.meta_value = %s
            $owner_sql
         ORDER BY COALESCE(created_meta.meta_value, a.date_recorded) ASC, a.id ASC
         LIMIT 1",
        $group_id,
        $topic_title
    ) );

    return $root_id;
}
