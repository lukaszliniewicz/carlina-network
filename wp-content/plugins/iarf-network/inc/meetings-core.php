<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_GROUP_MEETINGS_DB_VERSION = '1.1.10';
const IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH = 5000;
const IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH = 160;

function iarf_group_meetings_install() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    $meetings = $wpdb->prefix . 'iarf_group_meetings';
    $sql_meetings = "CREATE TABLE $meetings (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        group_id bigint(20) NOT NULL,
        type_id bigint(20) DEFAULT 0,
        title text NOT NULL,
        description longtext,
        announcement longtext,
        status varchar(30) DEFAULT 'scheduled',
        start_at datetime DEFAULT NULL,
        timezone varchar(80) DEFAULT 'UTC',
        duration_minutes int(11) DEFAULT 60,
        scheduling_poll_id bigint(20) DEFAULT 0,
        scheduled_poll_option text,
        zoom_meeting_id varchar(80) DEFAULT '',
        zoom_join_url text,
        zoom_start_url text,
        zoom_passcode varchar(80) DEFAULT '',
        zoom_created tinyint(1) DEFAULT 0,
        storage_provider varchar(20) DEFAULT 'local',
        gdrive_parent_id varchar(255) DEFAULT '',
        gdrive_folder_id varchar(255) DEFAULT '',
        gdrive_folder_name varchar(255) DEFAULT '',
        local_storage_key varchar(191) DEFAULT '',
        activity_id bigint(20) DEFAULT 0,
        calendar_event_id bigint(20) DEFAULT 0,
        calendar_category_id bigint(20) DEFAULT 0,
        export_to_calendar tinyint(1) DEFAULT 0,
        calendar_audience varchar(30) DEFAULT 'network_members',
        share_zoom_with_calendar tinyint(1) DEFAULT 1,
        notify_all tinyint(1) DEFAULT 0,
        notification_audience varchar(20) NOT NULL DEFAULT 'group',
        reminders_json longtext,
        publish_activity tinyint(1) DEFAULT 1,
        created_by bigint(20) DEFAULT 0,
        updated_by bigint(20) DEFAULT 0,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY group_start (group_id, start_at),
        KEY type_id (type_id),
        KEY scheduling_poll_id (scheduling_poll_id),
        KEY zoom_meeting_id (zoom_meeting_id),
        KEY calendar_event_id (calendar_event_id)
    ) $charset_collate;";
    dbDelta( $sql_meetings );

    $artifacts = $wpdb->prefix . 'iarf_group_meeting_artifacts';
    $sql_artifacts = "CREATE TABLE $artifacts (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        meeting_id bigint(20) NOT NULL,
        group_id bigint(20) NOT NULL,
        kind varchar(30) DEFAULT 'other',
        title text NOT NULL,
        provider varchar(20) DEFAULT 'local',
        origin varchar(40) DEFAULT '',
        file_id varchar(255) DEFAULT '',
        file_name text,
        mime_type varchar(191) DEFAULT '',
        url text,
        path text,
        size bigint(20) DEFAULT 0,
        media_object_uuid char(36) DEFAULT '',
        media_job_attempt int(11) DEFAULT 0,
        media_job_reason varchar(80) DEFAULT '',
        derivative_status varchar(20) DEFAULT '',
        derivative_error text,
        derivative_registry longtext,
        derivative_updated_at datetime DEFAULT NULL,
        shared_with_calendar tinyint(1) DEFAULT 0,
        sort_order int(11) DEFAULT 0,
        created_by bigint(20) DEFAULT 0,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY meeting_sort (meeting_id, sort_order, id),
        KEY group_id (group_id),
        KEY kind (kind),
        KEY media_object_uuid (media_object_uuid)
    ) $charset_collate;";
    dbDelta( $sql_artifacts );

    $participants = $wpdb->prefix . 'iarf_group_meeting_participants';
    $sql_participants = "CREATE TABLE $participants (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        meeting_id bigint(20) NOT NULL,
        group_id bigint(20) NOT NULL,
        user_id bigint(20) NOT NULL,
        role varchar(30) NOT NULL DEFAULT 'invitee',
        status varchar(30) NOT NULL DEFAULT 'invited',
        invited_by bigint(20) DEFAULT 0,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY meeting_user (meeting_id, user_id),
        KEY group_meeting (group_id, meeting_id),
        KEY user_status (user_id, status)
    ) $charset_collate;";
    dbDelta( $sql_participants );

    $types = $wpdb->prefix . 'iarf_group_meeting_types';
    $sql_types = "CREATE TABLE $types (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        group_id bigint(20) NOT NULL,
        name varchar(191) NOT NULL,
        slug varchar(100) NOT NULL,
        color varchar(20) DEFAULT '#246FBD',
        description text,
        default_export_to_calendar tinyint(1) DEFAULT 0,
        default_calendar_audience varchar(30) DEFAULT 'network_members',
        default_calendar_category_id bigint(20) DEFAULT 0,
        default_share_zoom tinyint(1) DEFAULT 1,
        default_shared_artifacts longtext,
        sort_order int(11) DEFAULT 0,
        created_by bigint(20) DEFAULT 0,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY group_slug (group_id, slug)
    ) $charset_collate;";
    dbDelta( $sql_types );
}

function iarf_group_meetings_ensure_start_at_nullable() {
    global $wpdb;

    $table = $wpdb->prefix . 'iarf_group_meetings';
    $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
    if ( $exists !== $table ) return;

    $quoted_table = '`' . str_replace( '`', '``', $table ) . '`';
    $column = $wpdb->get_row(
        $wpdb->prepare( "SHOW COLUMNS FROM {$quoted_table} LIKE %s", 'start_at' ),
        ARRAY_A
    );
    if ( ! is_array( $column ) || empty( $column ) ) return;

    $is_nullable = isset( $column['Null'] ) && strtoupper( (string) $column['Null'] ) === 'YES';
    $has_null_default = array_key_exists( 'Default', $column ) && $column['Default'] === null;
    if ( $is_nullable && $has_null_default ) return;

    $wpdb->query( "ALTER TABLE {$quoted_table} MODIFY start_at datetime NULL DEFAULT NULL" );
}

function iarf_group_meetings_backfill_poll_links() {
    global $wpdb;

    $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
    $polls_table = $wpdb->prefix . 'iarf_polls';

    $meetings_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $meetings_table ) );
    $polls_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $polls_table ) );
    if ( $meetings_exists !== $meetings_table || $polls_exists !== $polls_table ) return;

    $quoted_meetings = '`' . str_replace( '`', '``', $meetings_table ) . '`';
    $quoted_polls = '`' . str_replace( '`', '``', $polls_table ) . '`';
    $wpdb->query(
        "UPDATE {$quoted_meetings} m
         INNER JOIN {$quoted_polls} p ON p.meeting_id = m.id
         SET m.scheduling_poll_id = p.poll_id, m.updated_at = UTC_TIMESTAMP()
         WHERE (m.scheduling_poll_id IS NULL OR m.scheduling_poll_id = 0) AND p.meeting_id > 0"
    );
}

/** Do not mark an additive audience migration installed without its readback. */
function iarf_group_meetings_notification_audience_ready() {
    global $wpdb;
    $wpdb->last_error = '';
    $column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'iarf_group_meetings', 'notification_audience' ), ARRAY_A );
    return empty( $wpdb->last_error ) && is_array( $column )
        && 'notification_audience' === ( $column['Field'] ?? '' )
        && 'varchar(20)' === strtolower( $column['Type'] ?? '' )
        && 'NO' === strtoupper( $column['Null'] ?? '' )
        && 'group' === ( $column['Default'] ?? null );
}

function iarf_group_meetings_reminders_ready() {
    global $wpdb;
    $wpdb->last_error = '';
    $column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'iarf_group_meetings', 'reminders_json' ), ARRAY_A );
    return empty( $wpdb->last_error ) && is_array( $column )
        && 'reminders_json' === ( $column['Field'] ?? '' )
        && 'longtext' === strtolower( $column['Type'] ?? '' )
        && 'YES' === strtoupper( $column['Null'] ?? '' );
}

add_action( 'plugins_loaded', function() {
    if ( get_option( 'iarf_group_meetings_db_version' ) !== IARF_GROUP_MEETINGS_DB_VERSION ) {
        iarf_group_meetings_install();
        iarf_group_meetings_ensure_start_at_nullable();
        iarf_group_meetings_backfill_poll_links();

        if ( iarf_group_meetings_notification_audience_ready() && iarf_group_meetings_reminders_ready() ) update_option( 'iarf_group_meetings_db_version', IARF_GROUP_MEETINGS_DB_VERSION );
    }
});

add_action( 'init', function() {
    IARF_Meetings_Service::register_artifact_media_hooks();
} );
add_action( 'bp_activity_after_delete', [ 'IARF_Meeting_Activity_Service', 'forget_deleted_activities' ], 10, 1 );

/**
 * SQL condition that drops an invitation row whose person is banned from the row's group.
 * Banned people keep no meeting access even when the invitation row was left behind.
 *
 * @param string $alias Alias of the participants table in the enclosing query.
 */
function iarf_meetings_not_banned_sql( $alias ) {
    global $wpdb;
    $bp = function_exists( 'buddypress' ) ? buddypress() : null;
    $members = isset( $bp->groups->table_name_members ) ? $bp->groups->table_name_members : $wpdb->prefix . 'bp_groups_members';
    return "NOT EXISTS (
        SELECT 1 FROM {$members} bm
        WHERE bm.group_id = {$alias}.group_id
          AND bm.user_id = {$alias}.user_id
          AND bm.is_banned = 1
    )";
}

function iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id = 0 ) {
    $user_id = (int) $user_id;
    $meeting_id = (int) $meeting_id;
    $group_id = (int) $group_id;
    if ( $user_id <= 0 || $meeting_id <= 0 ) return false;

    global $wpdb;
    $table = $wpdb->prefix . 'iarf_group_meeting_participants';
    $where_group = $group_id > 0 ? $wpdb->prepare( ' AND p.group_id = %d', $group_id ) : '';
    $found = $wpdb->get_var( $wpdb->prepare(
        "SELECT 1 FROM {$table} p
         WHERE p.meeting_id = %d
           AND p.user_id = %d
           AND p.status IN ('invited', 'accepted', 'active'){$where_group}
           AND " . iarf_meetings_not_banned_sql( 'p' ) . "
         LIMIT 1",
        $meeting_id,
        $user_id
    ) );
    return (bool) $found;
}

/**
 * Remove one person's invitations to the meetings of one group. Used when they are
 * banned, removed or leave; a later invitation simply creates a new row.
 */
function iarf_meetings_remove_user_invitations( $group_id, $user_id ) {
    $group_id = (int) $group_id;
    $user_id = (int) $user_id;
    if ( $group_id <= 0 || $user_id <= 0 ) return false;

    global $wpdb;
    $table = $wpdb->prefix . 'iarf_group_meeting_participants';
    return false !== $wpdb->delete( $table, [ 'group_id' => $group_id, 'user_id' => $user_id ], [ '%d', '%d' ] );
}

function iarf_meetings_get_participant_user_ids( $meeting_id, $group_id = 0 ) {
    $meeting_id = (int) $meeting_id;
    $group_id = (int) $group_id;
    if ( $meeting_id <= 0 ) return [];

    global $wpdb;
    $table = $wpdb->prefix . 'iarf_group_meeting_participants';
    $where_group = $group_id > 0 ? $wpdb->prepare( ' AND group_id = %d', $group_id ) : '';
    return array_values( array_unique( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
        "SELECT user_id FROM {$table}
         WHERE meeting_id = %d
           AND status IN ('invited', 'accepted', 'active'){$where_group}
         ORDER BY id ASC",
        $meeting_id
    ) ) ) ) );
}

function iarf_meetings_sanitize_audience( $audience ) {
    $audience = sanitize_key( (string) $audience );
    return in_array( $audience, [ 'network_members', 'public' ], true ) ? $audience : 'network_members';
}

/**
 * Announcement text is activity and notification copy, deliberately separate
 * from the stable factual meeting description used by calendar exports.
 */
function iarf_meetings_sanitize_announcement( $announcement ) {
    return trim( wp_kses_post( (string) $announcement ) );
}

function iarf_meetings_announcement_is_valid( $announcement ) {
    if ( ! is_string( $announcement ) ) return false;
    $length = function_exists( 'mb_strlen' ) ? mb_strlen( $announcement, 'UTF-8' ) : strlen( $announcement );
    return $length <= IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH;
}

/**
 * Normalize an optional per-send meeting email subject override.
 *
 * Mirrors the activity notification_subject contract: plain text, at most 160
 * Unicode characters, sanitized with sanitize_text_field. A blank value means
 * the normal generated subject is used. The subject never changes the meeting
 * title, announcement, or description; it only affects the email subject of
 * the send that carries it.
 *
 * @return string|WP_Error Sanitized subject (possibly '') or a 400 error.
 */
function iarf_normalize_meeting_notification_subject( $subject ) {
    if ( ! is_string( $subject ) ) {
        return new WP_Error(
            'invalid_notification_subject',
            __( 'notification_subject must be a string.', 'iarf-network' ),
            [ 'status' => 400, 'path' => '/notification_subject' ]
        );
    }
    $subject = sanitize_text_field( $subject );
    $max_length = defined( 'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH' )
        ? IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH
        : 160;
    $length = function_exists( 'mb_strlen' ) ? mb_strlen( $subject, 'UTF-8' ) : strlen( $subject );
    if ( $length > $max_length ) {
        return new WP_Error(
            'notification_subject_too_long',
            sprintf( __( 'notification_subject may contain at most %d characters.', 'iarf-network' ), $max_length ),
            [ 'status' => 400, 'path' => '/notification_subject' ]
        );
    }
    return $subject;
}

function iarf_meetings_sanitize_artifact_kind( $kind ) {
    $kind = sanitize_key( (string) $kind );
    return in_array( $kind, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true ) ? $kind : 'other';
}

/** Whether a meeting type shares documents of this kind with the calendar unless somebody says otherwise. */
function iarf_meetings_type_shares_artifact( $group_id, $type_id, $kind ): bool {
    global $wpdb;
    if ( (int) $type_id < 1 ) return false;
    $shared = $wpdb->get_var( $wpdb->prepare(
        "SELECT default_shared_artifacts FROM {$wpdb->prefix}iarf_group_meeting_types WHERE id = %d AND group_id = %d",
        (int) $type_id,
        (int) $group_id
    ) );
    return in_array( iarf_meetings_sanitize_artifact_kind( $kind ), (array) json_decode( (string) $shared, true ), true );
}

function iarf_meetings_gdrive_folder_url( $folder_id ) {
    $folder_id = sanitize_text_field( (string) $folder_id );
    return $folder_id ? 'https://drive.google.com/drive/folders/' . rawurlencode( $folder_id ) : '';
}

function iarf_meetings_user_can_view_group( $user_id, $group_id ) {
    $user_id = (int) $user_id;
    $group_id = (int) $group_id;
    if ( ! $user_id || ! $group_id ) return false;
    return groups_is_user_member( $user_id, $group_id )
        || groups_is_user_admin( $user_id, $group_id )
        || ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id ) )
        || is_super_admin( $user_id );
}

function iarf_meetings_user_can_manage_group( $user_id, $group_id ) {
    $user_id = (int) $user_id;
    $group_id = (int) $group_id;
    if ( ! $user_id || ! $group_id ) return false;
    return groups_is_user_admin( $user_id, $group_id )
        || ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id ) )
        || is_super_admin( $user_id );
}

function iarf_meetings_get_activity_card_data( $meeting_id ) {
    global $wpdb;
    $meeting_id = (int) $meeting_id;
    if ( $meeting_id <= 0 ) return null;

    $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
    $artifacts_table = $wpdb->prefix . 'iarf_group_meeting_artifacts';
    $types_table = $wpdb->prefix . 'iarf_group_meeting_types';

    $meeting = $wpdb->get_row( $wpdb->prepare(
        "SELECT m.*, t.name AS type_name, t.color AS type_color
         FROM {$meetings_table} m
         LEFT JOIN {$types_table} t ON t.id = m.type_id
         WHERE m.id = %d",
        $meeting_id
    ) );

    if ( ! $meeting ) return null;

    $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
    $artifacts = $wpdb->get_results( $wpdb->prepare(
        "SELECT *
         FROM {$artifacts_table}
         WHERE meeting_id = %d
         ORDER BY sort_order ASC, id ASC",
        $meeting_id
    ) );

    $artifact_data = [];
    $service = new IARF_Meetings_Service();
    foreach ( (array) $artifacts as $artifact ) {
        $artifact_data[] = $service->get_artifact_payload( $artifact );
    }

    return [
        'id' => (int) $meeting->id,
        'group_id' => (int) $meeting->group_id,
        'group_slug' => ( $group && ! empty( $group->slug ) ) ? $group->slug : '',
        'title' => $meeting->title,
        'description' => $meeting->description,
        'announcement' => $meeting->announcement ?? '',
        'status' => $meeting->status ?: ( empty( $meeting->start_at ) ? 'polling' : 'scheduled' ),
        'start_at' => ! empty( $meeting->start_at ) ? gmdate( 'c', strtotime( $meeting->start_at ) ) : null,
        'timezone' => $meeting->timezone,
        'duration_minutes' => (int) $meeting->duration_minutes,
        'scheduling_poll_id' => (int) $meeting->scheduling_poll_id,
        'scheduled_poll_option' => $meeting->scheduled_poll_option ?: '',
        'type_name' => $meeting->type_name ?: '',
        'type_color' => $meeting->type_color ?: '',
        'zoom_join_url' => $meeting->zoom_join_url ?: '',
        'zoom_passcode' => $meeting->zoom_passcode ?: '',
        'gdrive_folder_id' => $meeting->gdrive_folder_id ?: '',
        'gdrive_folder_name' => $meeting->gdrive_folder_name ?: '',
        'gdrive_folder_url' => function_exists( 'iarf_meetings_gdrive_folder_url' ) ? iarf_meetings_gdrive_folder_url( $meeting->gdrive_folder_id ) : '',
        'calendar_event_id' => (int) $meeting->calendar_event_id,
        'export_to_calendar' => (bool) $meeting->export_to_calendar,
        'notification_audience' => property_exists( $meeting, 'notification_audience' ) ? $meeting->notification_audience : 'group',
        'artifacts' => $artifact_data,
    ];
}

function iarf_meetings_handle_zoom_recording_completed( $meeting_id, $recording_url ) {
    global $wpdb;
    $meeting_id = sanitize_text_field( (string) $meeting_id );
    $recording_url = esc_url_raw( (string) $recording_url );
    if ( $meeting_id === '' || $recording_url === '' ) return;

    $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
    $artifacts_table = $wpdb->prefix . 'iarf_group_meeting_artifacts';

    $meeting = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$meetings_table} WHERE zoom_meeting_id = %s LIMIT 1",
        $meeting_id
    ) );
    if ( ! $meeting ) return;

    // One row per recording: a repeated event for the same file changes nothing, so a title or
    // calendar choice a manager has made stays as it is.
    $existing_id = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$artifacts_table} WHERE meeting_id = %d AND kind = 'recording' AND origin = 'zoom_webhook' AND url = %s LIMIT 1",
        (int) $meeting->id,
        $recording_url
    ) );
    if ( $existing_id > 0 ) return;

    $wpdb->insert( $artifacts_table, [
        'meeting_id' => (int) $meeting->id,
        'group_id' => (int) $meeting->group_id,
        'kind' => 'recording',
        'title' => 'Zoom Recording',
        'provider' => 'external',
        'origin' => 'zoom_webhook',
        'url' => $recording_url,
        'shared_with_calendar' => 0,
        'created_by' => 0,
        'created_at' => current_time( 'mysql', true ),
        'updated_at' => current_time( 'mysql', true ),
    ] );
}
