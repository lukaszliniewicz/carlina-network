<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_ACTIVITY_POLLS_DB_VERSION = '1.6.0';

function iarf_polls_available() {
    return class_exists( 'IARF_Polls_Service' );
}

/**
 * Remove inline opinion-poll data after BuddyPress successfully deletes its
 * owning activity. The activity meta link is still available at this hook.
 *
 * @param array $activities Deleted BuddyPress activity objects.
 */
function iarf_cleanup_deleted_activity_polls( $activities ) {
    if ( ! is_array( $activities ) || ! function_exists( 'bp_activity_get_meta' ) ) return;

    $poll_ids = [];
    foreach ( $activities as $activity ) {
        if ( ! is_object( $activity ) || ( $activity->type ?? null ) !== 'iarf_poll' ) continue;

        $activity_id = (int) ( $activity->id ?? 0 );
        if ( $activity_id <= 0 ) continue;

        $poll_id = (int) bp_activity_get_meta( $activity_id, 'iarf_poll_id', true );
        if ( $poll_id > 0 ) {
            $poll_ids[ $poll_id ] = true;
        }
    }

    if ( empty( $poll_ids ) ) return;

    global $wpdb;
    foreach ( array_keys( $poll_ids ) as $poll_id ) {
        $votes_deleted = $wpdb->delete(
            $wpdb->prefix . 'iarf_activity_poll_votes',
            [ 'poll_id' => $poll_id ],
            [ '%d' ]
        );
        $tracking_deleted = $wpdb->delete(
            $wpdb->prefix . 'iarf_activity_poll_tracking',
            [ 'poll_id' => $poll_id ],
            [ '%d' ]
        );
        $options_deleted = $wpdb->delete(
            $wpdb->prefix . 'iarf_activity_poll_options',
            [ 'poll_id' => $poll_id ],
            [ '%d' ]
        );

        if ( false === $votes_deleted || false === $tracking_deleted || false === $options_deleted ) {
            error_log( sprintf( 'iarf-network: activity poll child cleanup failed for poll %d.', $poll_id ) );
            continue;
        }

        if ( false === $wpdb->delete(
            $wpdb->prefix . 'iarf_activity_polls',
            [ 'id' => $poll_id ],
            [ '%d' ]
        ) ) {
            error_log( sprintf( 'iarf-network: activity poll cleanup failed for poll %d.', $poll_id ) );
        }
    }
}

add_action( 'bp_activity_after_delete', 'iarf_cleanup_deleted_activity_polls', 10, 1 );

function iarf_polls_install() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    // 1. Polls Table (Metadata)
    $table_polls = $wpdb->prefix . 'iarf_activity_polls';
    $sql_polls = "CREATE TABLE $table_polls (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        user_id bigint(20) NOT NULL,
        question text NOT NULL,
        is_anonymous tinyint(1) DEFAULT 0,
        is_multiple tinyint(1) DEFAULT 0,
        max_choices int(11) DEFAULT 0,
        allow_vote_change tinyint(1) DEFAULT 0,
        show_results_to_voters tinyint(1) DEFAULT 1,
        expires_at datetime DEFAULT NULL,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY user_created (user_id, created_at),
        KEY expires_at (expires_at)
    ) ENGINE=InnoDB $charset_collate;";
    dbDelta( $sql_polls );

    // 2. Options Table
    $table_options = $wpdb->prefix . 'iarf_activity_poll_options';
    $sql_options = "CREATE TABLE $table_options (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        poll_id bigint(20) NOT NULL,
        text text NOT NULL,
        vote_count int(11) DEFAULT 0,
        sort_order int(11) DEFAULT 0,
        PRIMARY KEY  (id),
        KEY poll_id (poll_id)
    ) ENGINE=InnoDB $charset_collate;";
    dbDelta( $sql_options );

    // 3. Votes Table (Links User -> Option)
    // For Anonymous polls, user_id will be 0 here.
    $table_votes = $wpdb->prefix . 'iarf_activity_poll_votes';
    $sql_votes = "CREATE TABLE $table_votes (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        poll_id bigint(20) NOT NULL,
        option_id bigint(20) NOT NULL,
        user_id bigint(20) DEFAULT 0,
        voted_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        KEY poll_option (poll_id, option_id),
        KEY poll_user (poll_id, user_id),
        KEY option_voted (option_id, voted_at),
        KEY user_id (user_id)
    ) ENGINE=InnoDB $charset_collate;";
    dbDelta( $sql_votes );

    // 4. Tracking Table (Only checks IF a user voted on a poll)
    // Used specifically for Anonymous polls to prevent double voting
    // without revealing WHICH option they chose.
    $table_tracking = $wpdb->prefix . 'iarf_activity_poll_tracking';
    $sql_tracking = "CREATE TABLE $table_tracking (
        poll_id bigint(20) NOT NULL,
        user_id bigint(20) NOT NULL,
        PRIMARY KEY  (poll_id, user_id)
    ) ENGINE=InnoDB $charset_collate;";
    dbDelta( $sql_tracking );

    // 5. Durable scheduling-poll organiser notification events. Availability
    // choices are deliberately not duplicated here; this is an event/outbox
    // snapshot only for create/update/remove notifications and email roll-ups.
    $table_scheduler_events = $wpdb->prefix . 'iarf_scheduling_poll_response_events';
    $sql_scheduler_events = "CREATE TABLE $table_scheduler_events (
        event_id bigint(20) NOT NULL AUTO_INCREMENT,
        poll_id bigint(20) NOT NULL,
        response_id bigint(20) DEFAULT 0,
        organizer_user_id bigint(20) NOT NULL,
        actor_user_id bigint(20) DEFAULT 0,
        participant_user_id bigint(20) DEFAULT 0,
        participant_name varchar(191) NOT NULL DEFAULT '',
        poll_title text NOT NULL,
        bp_group_id bigint(20) DEFAULT 0,
        meeting_id bigint(20) DEFAULT 0,
        event_type varchar(20) NOT NULL,
        response_count int(11) DEFAULT 0,
        immediate_dispatched_at datetime DEFAULT NULL,
        email_due_at datetime NOT NULL,
        email_batched_at datetime DEFAULT NULL,
        occurred_at datetime NOT NULL,
        PRIMARY KEY  (event_id),
        KEY poll_event (poll_id, event_id),
        KEY actor_user (actor_user_id, event_id),
        KEY participant_user (participant_user_id, event_id),
        KEY immediate_pending (immediate_dispatched_at, event_id),
        KEY organizer_poll_pending (organizer_user_id, poll_id, email_batched_at, event_id),
        KEY email_due (email_batched_at, email_due_at)
    ) ENGINE=InnoDB $charset_collate;";
    dbDelta( $sql_scheduler_events );

    $table_scheduler = $wpdb->prefix . 'iarf_polls';
    $sql_scheduler = "CREATE TABLE $table_scheduler (
        poll_id bigint(20) NOT NULL AUTO_INCREMENT,
        title text NOT NULL,
        description longtext,
        poll_options longtext,
        settings longtext,
        bp_group_id bigint(20) DEFAULT 0,
        meeting_id bigint(20) DEFAULT 0,
        timezone varchar(80) DEFAULT 'UTC',
        slug varchar(191) DEFAULT '',
        token varchar(80) DEFAULT '',
        status varchar(30) DEFAULT 'open',
        selected_option text,
        selected_start_at datetime DEFAULT NULL,
        created_by bigint(20) DEFAULT 0,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (poll_id),
        KEY group_id (bp_group_id),
        KEY group_created (bp_group_id, created_at),
        KEY group_status_created (bp_group_id, status, created_at),
        KEY meeting_id (meeting_id),
        KEY slug_token (slug, token),
        UNIQUE KEY token (token),
        KEY status (status)
    ) $charset_collate;";
    dbDelta( $sql_scheduler );

    $table_responses = $wpdb->prefix . 'iarf_poll_responses';
    $sql_responses = "CREATE TABLE $table_responses (
        response_id bigint(20) NOT NULL AUTO_INCREMENT,
        poll_id bigint(20) NOT NULL,
        user_id bigint(20) DEFAULT 0,
        participant_key varchar(191) DEFAULT '',
        participant_name varchar(191) DEFAULT '',
        selected_options longtext,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (response_id),
        KEY poll_id (poll_id),
        KEY poll_participant (poll_id, participant_key),
        KEY poll_user (poll_id, user_id),
        KEY poll_created (poll_id, created_at),
        KEY user_id (user_id),
        KEY participant_key (participant_key)
    ) $charset_collate;";
    dbDelta( $sql_responses );

    // One durable row exists for each immutable follow-up effect of a called
    // meeting poll.  The unique call/effect key is deliberately separate from
    // mutable meeting data: retries must replay the original intent, never a
    // later browser request or an edited meeting form.
    $table_completion_outbox = $wpdb->prefix . 'iarf_poll_completion_outbox';
    $sql_completion_outbox = "CREATE TABLE $table_completion_outbox (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        call_identity char(64) NOT NULL,
        poll_id bigint(20) NOT NULL,
        meeting_id bigint(20) NOT NULL,
        selected_option varchar(191) NOT NULL,
        selected_start_at datetime NOT NULL,
        effect varchar(32) NOT NULL,
        effect_identity char(64) NOT NULL,
        intent longtext NOT NULL,
        requested tinyint(1) NOT NULL DEFAULT 0,
        state varchar(20) NOT NULL DEFAULT 'queued',
        attempts int(11) NOT NULL DEFAULT 0,
        next_attempt_at datetime DEFAULT NULL,
        locked_at datetime DEFAULT NULL,
        lease_token char(64) DEFAULT NULL,
        last_error_code varchar(80) DEFAULT '',
        last_error varchar(1000) DEFAULT '',
        completed_at datetime DEFAULT NULL,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY call_effect (call_identity, effect),
        KEY due_work (state, next_attempt_at),
        KEY stale_lease (state, locked_at),
        KEY poll_meeting (poll_id, meeting_id),
        KEY effect_identity (effect_identity)
    ) ENGINE=InnoDB $charset_collate;";
    dbDelta( $sql_completion_outbox );
}

add_action( 'plugins_loaded', function() {
    if ( get_option( 'iarf_activity_polls_db_version' ) !== IARF_ACTIVITY_POLLS_DB_VERSION ) {
        iarf_polls_install();
        global $wpdb;

        // Anonymous ballots rely on a real database transaction: the
        // participation row is the duplicate-vote fence and the option counts
        // plus anonymous vote rows must commit or roll back with it. The same
        // migration also verifies the durable scheduling-poll notification
        // event table installed for this schema version.
        $transaction_tables = [
            $wpdb->prefix . 'iarf_activity_polls',
            $wpdb->prefix . 'iarf_activity_poll_options',
            $wpdb->prefix . 'iarf_activity_poll_votes',
            $wpdb->prefix . 'iarf_activity_poll_tracking',
            $wpdb->prefix . 'iarf_scheduling_poll_response_events',
        ];
        $transaction_tables_ready = true;
        foreach ( $transaction_tables as $transaction_table ) {
            $transaction_table_installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $transaction_table ) ) );
            $transaction_table_status = $transaction_table_installed === $transaction_table
                ? $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $transaction_table ) ) )
                : null;
            if ( $transaction_table_status && strcasecmp( (string) ( $transaction_table_status->Engine ?? '' ), 'InnoDB' ) !== 0 ) {
                $wpdb->query( "ALTER TABLE {$transaction_table} ENGINE=InnoDB" );
                $transaction_table_status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $transaction_table ) ) );
            }
            if ( ! $transaction_table_status || strcasecmp( (string) ( $transaction_table_status->Engine ?? '' ), 'InnoDB' ) !== 0 ) {
                $transaction_tables_ready = false;
            }
        }

        $outbox_table = $wpdb->prefix . 'iarf_poll_completion_outbox';
        $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $outbox_table ) ) );
        $status = $installed === $outbox_table
            ? $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $outbox_table ) ) )
            : null;
        if ( $status && strcasecmp( (string) ( $status->Engine ?? '' ), 'InnoDB' ) !== 0 ) {
            $wpdb->query( "ALTER TABLE {$outbox_table} ENGINE=InnoDB" );
            $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $outbox_table ) ) );
        }
        $call_effect_index = $installed === $outbox_table
            ? (array) $wpdb->get_results( "SHOW INDEX FROM {$outbox_table} WHERE Key_name = 'call_effect'" )
            : [];
        usort( $call_effect_index, static function( $left, $right ) {
            return (int) ( $left->Seq_in_index ?? 0 ) <=> (int) ( $right->Seq_in_index ?? 0 );
        } );
        $unique_fence_ready = count( $call_effect_index ) === 2
            && (int) ( $call_effect_index[0]->Non_unique ?? 1 ) === 0
            && (string) ( $call_effect_index[0]->Column_name ?? '' ) === 'call_identity'
            && (string) ( $call_effect_index[1]->Column_name ?? '' ) === 'effect';
        if ( $transaction_tables_ready && $installed === $outbox_table && $status && strcasecmp( (string) ( $status->Engine ?? '' ), 'InnoDB' ) === 0 && $unique_fence_ready ) {
            update_option( 'iarf_activity_polls_db_version', IARF_ACTIVITY_POLLS_DB_VERSION );
        } else {
            error_log( 'iarf-network: poll schema, transaction tables, or completion outbox fence installation failed; migration will retry.' );
        }
    }
});
