<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_NOTIFICATION_DELIVERY_DB_VERSION = '1.0.1';
const IARF_NOTIFICATION_PUBLICATION_QUIET_WINDOW = 60;
const IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META = '_iarf_notification_not_before';

/**
 * Return an activity's persisted plain-text email subject override.
 *
 * The lookup is intentionally activity-local. A reply, share, or other
 * derived notification must never inherit a subject from its root/original.
 */
function iarf_notification_activity_email_subject( $activity_id, $fallback ) {
    $fallback = (string) $fallback;
    $activity_id = (int) $activity_id;
    if ( $activity_id <= 0 || ! function_exists( 'bp_activity_get_meta' ) ) return $fallback;

    $raw = bp_activity_get_meta( $activity_id, 'iarf_notification_subject', true );
    if ( ! is_string( $raw ) || '' === $raw ) return $fallback;

    $control_check = preg_match( '/\p{Cc}/u', $raw );
    if ( false === $control_check || 1 === $control_check ) return $fallback;

    $subject = sanitize_text_field( $raw );
    if ( ! is_string( $subject ) || '' === $subject ) return $fallback;
    $subject_control_check = preg_match( '/\p{Cc}/u', $subject );
    if ( false === $subject_control_check || 1 === $subject_control_check ) return $fallback;

    $length = function_exists( 'mb_strlen' )
        ? mb_strlen( $subject, 'UTF-8' )
        : strlen( $subject );
    if ( $length > 160 ) return $fallback;

    return $subject;
}

/**
 * Return a meeting notification occurrence's per-send plain-text email subject
 * override, or an empty string when the generated subject (or the
 * activity-local fallback) should be used instead.
 *
 * The lookup is intentionally occurrence-local: a custom subject only applies
 * to the send that carries it and is never persisted on the meeting or its
 * activity card. Blank, missing, non-string, over-long, or control-character
 * values all mean "use the normal subject".
 */
function iarf_meeting_occurrence_notification_subject( $occurrence_context ) {
    if ( ! is_array( $occurrence_context ) || ! array_key_exists( 'notification_subject', $occurrence_context ) ) return '';
    $raw = $occurrence_context['notification_subject'];
    if ( ! is_string( $raw ) || '' === trim( $raw ) ) return '';

    $max_length = defined( 'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH' )
        ? IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH
        : 160;
    $control_check = preg_match( '/\p{Cc}/u', $raw );
    if ( false === $control_check || 1 === $control_check ) return '';

    $subject = function_exists( 'sanitize_text_field' )
        ? sanitize_text_field( $raw )
        : trim( strip_tags( $raw ) );
    if ( ! is_string( $subject ) || '' === $subject ) return '';
    $subject_control_check = preg_match( '/\p{Cc}/u', $subject );
    if ( false === $subject_control_check || 1 === $subject_control_check ) return '';

    $length = function_exists( 'mb_strlen' )
        ? mb_strlen( $subject, 'UTF-8' )
        : strlen( $subject );
    if ( $length > $max_length ) return '';

    return $subject;
}

/**
 * Resolve the email subject for one meeting notification delivery.
 *
 * Precedence is occurrence-local only: the per-send override travelling
 * immutably with the queued occurrence, else the generated subject. The
 * activity-local helper is deliberately NOT consulted here, so a custom
 * subject from an earlier send can never leak into a later send whose
 * subject was left blank or omitted. Push titles and the email body heading
 * are intentionally untouched: only the inbox subject is overridden.
 */
function iarf_notification_meeting_email_subject( $occurrence_context, $activity_id, $fallback ) {
    $fallback = (string) $fallback;
    $occurrence_subject = iarf_meeting_occurrence_notification_subject( $occurrence_context );
    if ( '' !== $occurrence_subject ) return $occurrence_subject;

    return $fallback;
}

/** Return the epoch used by publication notification scheduling. */
function iarf_notification_now() {
    $now = time();
    /** @internal Clock that the notification scheduling tests stub. */
    return function_exists( 'apply_filters' )
        ? (int) apply_filters( 'iarf_notification_now', $now )
        : $now;
}

/**
 * Return whether this activity belongs to the publication notification flow.
 * Meeting activity keeps its existing timing because it is not a publication
 * notification and may be driven by a separate meeting occurrence.
 */
function iarf_notification_activity_uses_publication_quiet_window( $activity ) {
    if ( is_numeric( $activity ) ) {
        $activity = class_exists( 'BP_Activity_Activity' )
            ? new BP_Activity_Activity( (int) $activity )
            : null;
    }
    if ( ! is_object( $activity ) || empty( $activity->id ) ) return false;

    return ! in_array(
        (string) ( $activity->type ?? '' ),
        [ 'new_group_meeting', 'iarf_cal_new_event' ],
        true
    );
}

function iarf_notification_activity_quiet_window_deadline( $activity_id ) {
    if ( ! function_exists( 'bp_activity_get_meta' ) ) return 0;
    return (int) bp_activity_get_meta(
        (int) $activity_id,
        IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META,
        true
    );
}

function iarf_notification_mark_activity_publication_quiet( $activity_id, $not_before = null ) {
    $activity_id = (int) $activity_id;
    if ( $activity_id <= 0 || ! function_exists( 'bp_activity_update_meta' ) ) return false;

    $not_before = null === $not_before
        ? iarf_notification_now() + IARF_NOTIFICATION_PUBLICATION_QUIET_WINDOW
        : max( 0, (int) $not_before );
    return false !== bp_activity_update_meta(
        $activity_id,
        IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META,
        $not_before
    );
}

/** Keep new-object classification local to this request without mutating BP objects. */
function iarf_notification_new_activity_save_tracker() {
    static $tracker = null;
    if ( null === $tracker && class_exists( 'WeakMap' ) ) {
        $tracker = new WeakMap();
    }
    return $tracker;
}

function iarf_notification_track_activity_before_save( $activity ) {
    if ( ! is_object( $activity ) ) return;
    $tracker = iarf_notification_new_activity_save_tracker();
    if ( null === $tracker ) return;
    $tracker[$activity] = empty( $activity->id );
}
add_action( 'bp_activity_before_save', 'iarf_notification_track_activity_before_save', 5, 1 );

/** Initialize the marker only for an object confirmed new before its save. */
function iarf_notification_initialize_activity_publication_quiet( $activity ) {
    if ( ! is_object( $activity ) ) return;
    $tracker = iarf_notification_new_activity_save_tracker();
    if ( null === $tracker || ! isset( $tracker[$activity] ) ) return;

    $is_new = (bool) $tracker[$activity];
    unset( $tracker[$activity] );
    if ( ! $is_new ) return;

    $activity_id = (int) ( $activity->id ?? 0 );
    if ( $activity_id <= 0 || ! function_exists( 'bp_activity_get_meta' ) ) return;

    $marker = bp_activity_get_meta( $activity_id, IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META, true );
    if ( null !== $marker && false !== $marker && '' !== $marker ) return;
    iarf_notification_mark_activity_publication_quiet( $activity_id );
}
add_action( 'bp_activity_after_save', 'iarf_notification_initialize_activity_publication_quiet', 5, 1 );

/**
 * Gate a queued publication notification on the latest activity row.
 *
 * Returns `ready`, `deferred`, or `missing`. A future marker is scheduled with
 * the existing argument-aware deduplicating scheduler, and no caller side
 * effect should run until it receives `ready`.
 */
function iarf_notification_defer_until_activity_quiet( $activity_id, $hook, $args = [] ) {
    $activity_id = (int) $activity_id;
    if (
        $activity_id <= 0
        || ! class_exists( 'BP_Activity_Activity' )
    ) {
        return 'missing';
    }

    $activity = new BP_Activity_Activity( $activity_id );
    if ( empty( $activity->id ) ) return 'missing';
    if ( ! iarf_notification_activity_uses_publication_quiet_window( $activity ) ) return 'ready';

    $deadline = iarf_notification_activity_quiet_window_deadline( $activity_id );
    if ( $deadline <= 0 ) return 'ready';

    $delay = $deadline - iarf_notification_now();
    if ( $delay <= 0 ) return 'ready';

    iarf_notification_schedule_action( $hook, (array) $args, $delay );
    return 'deferred';
}

function iarf_notification_delivery_table() {
    global $wpdb;
    return $wpdb->prefix . 'iarf_notification_deliveries';
}

/**
 * Return the shared delivery-ledger identity for a timed calendar reminder.
 *
 * A reminder's meaning is the tuple (canonical source, source id, start
 * instant, lead time). The start instant is intentionally part of the key:
 * changing an event's schedule creates a new legitimate reminder, while
 * duplicate schedulers for the same occurrence converge on one delivery.
 */
function iarf_calendar_timed_delivery_identity( $source_kind, $source_id, $start_at, $lead_minutes ) {
    $source_kind = sanitize_key( (string) $source_kind );
    $source_id = absint( $source_id );
    $lead_minutes = max( 1, absint( $lead_minutes ) );

    try {
        $start = new DateTimeImmutable( (string) $start_at, new DateTimeZone( 'UTC' ) );
        $start_key = $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
    } catch ( Exception $error ) {
        $start_key = sanitize_text_field( (string) $start_at );
    }

    if ( function_exists( 'apply_filters' ) ) {
        /**
         * Filters the source a timed reminder is counted against, so that two schedulers for one occurrence send it
         * once. Return an array with a kind and an id; returned unchanged, the source stays as it is.
         */
        $source = apply_filters(
            'iarf_calendar_timed_delivery_source',
            array( 'kind' => $source_kind, 'id' => $source_id ),
            $start_key
        );
        if ( is_array( $source ) && ! empty( $source['kind'] ) && ! empty( $source['id'] ) ) {
            $source_kind = sanitize_key( (string) $source['kind'] );
            $source_id = absint( $source['id'] );
        }
    }

    $raw = implode( '|', array( $source_kind, $source_id, $start_key, $lead_minutes ) );
    // Fifteen hexadecimal digits fit safely in a signed 64-bit PHP integer
    // while retaining 60 bits of collision resistance for the bigint ledger.
    $ledger_id = hexdec( substr( hash( 'sha256', $raw ), 0, 15 ) );

    return array(
        'source_type' => 'calendar_reminder',
        'source_id'   => (int) $ledger_id,
        'canonical'   => $raw,
    );
}

/** Keep reminders already due at an operator-approved recovery cutoff suppressed. */
function iarf_reminder_is_suppressed_by_recovery( $notify_at ) {
    $cutoff = (int) get_option( 'iarf_reminders_resume_after', 0 );
    if ( $cutoff <= 0 ) return false;

    try {
        $due = new DateTimeImmutable( (string) $notify_at, new DateTimeZone( 'UTC' ) );
    } catch ( Exception $error ) {
        return true;
    }

    return $due->getTimestamp() <= $cutoff;
}

/**
 * Return the delivery-ledger identity for one announced meeting schedule.
 *
 * A meeting activity card can be published before its scheduling poll closes.
 * Calling the poll later is a distinct notification occurrence, even though it
 * updates the same BuddyPress activity. The canonical UTC start instant keeps
 * retries idempotent and makes a genuine reschedule deliverable.
 */
function iarf_normalize_meeting_announcement_snapshot( $announcement ) {
    $announcement = is_string( $announcement ) ? $announcement : '';
    $max_length = defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' )
        ? IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH
        : 5000;
    $length = function_exists( 'mb_strlen' ) ? mb_strlen( $announcement, 'UTF-8' ) : strlen( $announcement );
    if ( $length > $max_length ) {
        $announcement = function_exists( 'mb_substr' )
            ? mb_substr( $announcement, 0, $max_length, 'UTF-8' )
            : substr( $announcement, 0, $max_length );
    }

    return function_exists( 'iarf_meetings_sanitize_announcement' )
        ? iarf_meetings_sanitize_announcement( $announcement )
        : trim( wp_kses_post( $announcement ) );
}

/**
 * Return the delivery-ledger identity for one explicit meeting invitation.
 *
 * The participant row is recreated after a participant is removed and later
 * invited again, so its primary key is a durable occurrence identifier: normal
 * retries reuse it, while a deliberate re-invitation gets a fresh identity.
 */
function iarf_meeting_invitation_delivery_identity( $meeting_id, $participant_record_id ) {
    $meeting_id = absint( $meeting_id );
    $participant_record_id = absint( $participant_record_id );
    if ( $meeting_id <= 0 || $participant_record_id <= 0 ) return null;

    return array(
        'source_type'     => 'meeting_invite',
        'source_id'       => $participant_record_id,
        'canonical'       => implode( '|', array( 'meeting_invite', $meeting_id, $participant_record_id ) ),
        'occurrence_kind' => 'meeting_invite',
        'meeting_id'      => $meeting_id,
        'participant_record_id' => $participant_record_id,
    );
}

/**
 * Return the delivery-ledger identity for a schedule e-mail. A deliberate
 * send carries its own occurrence key, so a later send for the same start
 * time is a new occurrence; retries of that send reuse the key and converge.
 */
function iarf_meeting_schedule_delivery_identity( $meeting_id, $start_at, $announcement = null, $occurrence_key = '' ) {
    $meeting_id = absint( $meeting_id );
    $occurrence_key = iarf_normalize_meeting_republish_occurrence_key( $occurrence_key );
    $keyed = '' !== $occurrence_key;
    $has_announcement_snapshot = $keyed || func_num_args() >= 3;

    try {
        $start = new DateTimeImmutable( (string) $start_at, new DateTimeZone( 'UTC' ) );
        $start_key = $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
    } catch ( Exception $error ) {
        $start_key = sanitize_text_field( (string) $start_at );
    }

    $announcement_snapshot = $has_announcement_snapshot
        ? iarf_normalize_meeting_announcement_snapshot( $announcement )
        : '';
    $raw = $keyed
        ? implode( '|', array( 'meeting_schedule', 'v3', $meeting_id, $start_key, hash( 'sha256', $announcement_snapshot ), $occurrence_key ) )
        : ( $has_announcement_snapshot
            ? implode( '|', array( 'meeting_schedule', 'v2', $meeting_id, $start_key, hash( 'sha256', $announcement_snapshot ) ) )
            : implode( '|', array( 'meeting_schedule', $meeting_id, $start_key ) ) );
    // Fifteen hexadecimal digits fit safely in a signed 64-bit PHP integer
    // while retaining 60 bits of collision resistance for the bigint ledger.
    $ledger_id = hexdec( substr( hash( 'sha256', $raw ), 0, 15 ) );

    $identity = array(
        'source_type' => 'meeting_schedule',
        'source_id'   => (int) $ledger_id,
        'canonical'   => $raw,
        'occurrence_kind' => 'meeting_schedule',
        'occurrence_version' => $has_announcement_snapshot ? 2 : 1,
        // These immutable fields travel with the queued job. The worker must
        // not infer an occurrence from mutable activity metadata on retry.
        'meeting_id'  => $meeting_id,
        'start_at'    => $start_key,
    );
    if ( $has_announcement_snapshot ) {
        // The raw snapshot never enters canonical/ledger identity; it only
        // travels with this queued occurrence to render a stable email body.
        $identity['announcement_snapshot'] = $announcement_snapshot;
        $identity['announcement_snapshot_version'] = 1;
    }
    if ( $keyed ) $identity['occurrence_key'] = $occurrence_key;

    return $identity;
}

function iarf_normalize_meeting_republish_occurrence_key( $occurrence_key ) {
    if ( ! is_string( $occurrence_key ) ) return '';

    $occurrence_key = trim( $occurrence_key );
    if (
        strlen( $occurrence_key ) < 16
        || strlen( $occurrence_key ) > 128
        || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/', $occurrence_key )
    ) {
        return '';
    }

    return $occurrence_key;
}

/**
 * Return the delivery-ledger identity for one deliberate meeting republish.
 * The browser-generated occurrence key is immutable request context: retries
 * reuse it, while every later republish click creates a distinct occurrence.
 */
function iarf_meeting_republish_delivery_identity( $meeting_id, $occurrence_key, $announcement = null ) {
    $meeting_id = absint( $meeting_id );
    $has_announcement_snapshot = func_num_args() >= 3;
    $occurrence_key = iarf_normalize_meeting_republish_occurrence_key( $occurrence_key );
    if ( $meeting_id <= 0 || '' === $occurrence_key ) return null;

    $raw = implode( '|', array( 'meeting_republish', $meeting_id, $occurrence_key ) );
    // Fifteen hexadecimal digits fit safely in a signed 64-bit PHP integer
    // while retaining 60 bits of collision resistance for the bigint ledger.
    $ledger_id = hexdec( substr( hash( 'sha256', $raw ), 0, 15 ) );

    $identity = array(
        'source_type'     => 'meeting_republish',
        'source_id'       => (int) $ledger_id,
        'canonical'       => $raw,
        'occurrence_kind' => 'meeting_republish',
        'meeting_id'      => $meeting_id,
        'occurrence_key'  => $occurrence_key,
    );
    if ( $has_announcement_snapshot ) {
        // Republish idempotency remains keyed solely by the browser key.
        $identity['announcement_snapshot'] = iarf_normalize_meeting_announcement_snapshot( $announcement );
        $identity['announcement_snapshot_version'] = 1;
    }

    return $identity;
}

/**
 * Resolve a queued meeting notification occurrence only when it belongs to
 * the meeting linked by the target activity. This is intentionally side-effect
 * free so workers can reject stale or malformed queue arguments safely.
 */
function iarf_resolve_meeting_notification_occurrence_identity( $occurrence_context, $activity_meeting_id ) {
    if ( ! is_array( $occurrence_context ) ) return null;

    $context_meeting_id = absint( $occurrence_context['meeting_id'] ?? 0 );
    $activity_meeting_id = absint( $activity_meeting_id );
    if (
        $context_meeting_id <= 0
        || $activity_meeting_id <= 0
        || $context_meeting_id !== $activity_meeting_id
    ) {
        return null;
    }

    $occurrence_kind = sanitize_key( (string) ( $occurrence_context['occurrence_kind'] ?? '' ) );
    if ( 'meeting_republish' === $occurrence_kind ) {
        $has_announcement_snapshot = array_key_exists( 'announcement_snapshot', $occurrence_context );
        if ( ! $has_announcement_snapshot && ! empty( $occurrence_context['announcement_snapshot_version'] ) ) return null;
        $identity = $has_announcement_snapshot
            ? iarf_meeting_republish_delivery_identity( $context_meeting_id, $occurrence_context['occurrence_key'] ?? '', $occurrence_context['announcement_snapshot'] )
            : iarf_meeting_republish_delivery_identity( $context_meeting_id, $occurrence_context['occurrence_key'] ?? '' );
        return iarf_meeting_occurrence_identity_with_subject( $identity, $occurrence_context );
    }

    // Existing queued schedule jobs predate occurrence_kind. Their immutable
    // start_at field remains enough to identify them as schedule occurrences.
    $start_at = trim( (string) ( $occurrence_context['start_at'] ?? '' ) );
    if ( 'meeting_schedule' === $occurrence_kind || ( '' === $occurrence_kind && '' !== $start_at ) ) {
        if ( '' === $start_at ) return null;
        $has_announcement_snapshot = array_key_exists( 'announcement_snapshot', $occurrence_context );
        if ( ! $has_announcement_snapshot && (int) ( $occurrence_context['occurrence_version'] ?? 1 ) >= 2 ) return null;
        $identity = $has_announcement_snapshot
            ? iarf_meeting_schedule_delivery_identity( $context_meeting_id, $start_at, $occurrence_context['announcement_snapshot'], (string) ( $occurrence_context['occurrence_key'] ?? '' ) )
            : iarf_meeting_schedule_delivery_identity( $context_meeting_id, $start_at );
        return iarf_meeting_occurrence_identity_with_subject( $identity, $occurrence_context );
    }

    return null;
}

/**
 * Carry a per-send email subject through occurrence resolution without
 * letting it affect ledger identity. The canonical/ledger key stays a pure
 * function of meeting + instant (or browser key), so retries converge on one
 * delivery while the queued subject travels with the job arguments.
 */
function iarf_meeting_occurrence_identity_with_subject( $identity, $occurrence_context ) {
    if ( ! is_array( $identity ) ) return $identity;
    if ( is_array( $occurrence_context ) && array_key_exists( 'notification_subject', $occurrence_context ) ) {
        $identity['notification_subject'] = $occurrence_context['notification_subject'];
    }
    return $identity;
}

/**
 * Backward-compatible schedule-only resolver for callers that only accept a
 * captured start instant.
 */
function iarf_resolve_meeting_schedule_occurrence_identity( $occurrence_context, $activity_meeting_id ) {
    $identity = iarf_resolve_meeting_notification_occurrence_identity( $occurrence_context, $activity_meeting_id );
    return is_array( $identity ) && 'meeting_schedule' === ( $identity['occurrence_kind'] ?? '' )
        ? $identity
        : null;
}

function iarf_notification_install_delivery_schema() {
    global $wpdb;
    if ( IARF_Schema_Version::is_current( 'iarf_notification_delivery_db_version', IARF_NOTIFICATION_DELIVERY_DB_VERSION ) ) return;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = iarf_notification_delivery_table();
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table} (
        source_type varchar(64) NOT NULL,
        source_id bigint(20) unsigned NOT NULL,
        recipient_id bigint(20) unsigned NOT NULL,
        channel varchar(16) NOT NULL,
        status varchar(16) NOT NULL DEFAULT 'processing',
        attempts smallint(5) unsigned NOT NULL DEFAULT 1,
        locked_at datetime DEFAULT NULL,
        sent_at datetime DEFAULT NULL,
        last_error text DEFAULT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (source_type, source_id, recipient_id, channel),
        KEY status_updated (status, updated_at),
        KEY recipient_sent (recipient_id, sent_at)
    ) {$charset_collate};";

    dbDelta( $sql );
    $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
    if ( $installed === $table ) {
        update_option( 'iarf_notification_delivery_db_version', IARF_NOTIFICATION_DELIVERY_DB_VERSION, true );
    } else {
        error_log( 'iarf-network: notification delivery ledger installation failed.' );
    }
}
add_action( 'init', 'iarf_notification_install_delivery_schema', 5 );

function iarf_notification_schedule_delivery_cleanup() {
    $hook = 'iarf_notification_cleanup_deliveries';
    $group = 'iarf-notifications';
    if ( IARF_Recurring_Job_Check::fresh( 'notification_delivery_cleanup' ) ) return;
    IARF_Recurring_Job_Check::mark( 'notification_delivery_cleanup' );

    if ( function_exists( 'as_schedule_recurring_action' ) ) {
        if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( $hook, [], $group ) ) {
            as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, $hook, [], $group, true );
        }
        return;
    }

    if ( ! wp_next_scheduled( $hook ) ) {
        wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', $hook );
    }
}
add_action( 'init', 'iarf_notification_schedule_delivery_cleanup', 25 );

function iarf_notification_cleanup_deliveries() {
    global $wpdb;
    $table = iarf_notification_delivery_table();
    $terminal_before = gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS );
    $failed_before = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );

    // Keep the ledger bounded without retaining recipient delivery metadata
    // indefinitely. Sent and skipped outcomes are both terminal idempotency
    // records, so retain them for the same window. LIMIT prevents a cleanup
    // run from monopolizing MySQL.
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$table}
         WHERE (status = 'sent' AND sent_at < %s)
            OR (status = 'skipped' AND updated_at < %s)
            OR (status = 'failed' AND updated_at < %s)
         LIMIT 5000",
        $terminal_before,
        $terminal_before,
        $failed_before
    ) );
}
add_action( 'iarf_notification_cleanup_deliveries', 'iarf_notification_cleanup_deliveries' );

function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ) {
    $delay = max( 0, (int) $delay );
    if ( function_exists( 'as_schedule_single_action' ) ) {
        // as_has_scheduled_action() also matches the currently running job.
        // A worker deferring itself (e.g. for the publication quiet window)
        // must not mistake that running job for its pending successor.
        if ( function_exists( 'as_get_scheduled_actions' ) ) {
            $pending = as_get_scheduled_actions( [
                'hook'     => $hook,
                'args'     => $args,
                'group'    => $group,
                'status'   => 'pending',
                'per_page' => 1,
                'orderby'  => 'none',
            ], 'ids' );
            if ( ! empty( $pending ) ) return true;
        }

        // Keep hook-level uniqueness off: exact pending arguments above are
        // the deduplication boundary. If queue inspection is unavailable,
        // prefer a duplicate job (protected by the delivery ledger) to loss.
        return as_schedule_single_action( time() + $delay, $hook, $args, $group, false );
    }

    if ( wp_next_scheduled( $hook, $args ) ) return true;
    return wp_schedule_single_event( time() + max( 1, $delay ), $hook, $args );
}

function iarf_notification_claim_delivery( $source_type, $source_id, $recipient_id, $channel ) {
    global $wpdb;
    $table = iarf_notification_delivery_table();
    $now = current_time( 'mysql', true );

    $inserted = $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$table}
            (source_type, source_id, recipient_id, channel, status, attempts, locked_at, created_at, updated_at)
         VALUES (%s, %d, %d, %s, 'processing', 1, %s, %s, %s)",
        sanitize_key( $source_type ),
        (int) $source_id,
        (int) $recipient_id,
        sanitize_key( $channel ),
        $now,
        $now,
        $now
    ) );
    if ( 1 === (int) $inserted ) return true;
    if ( false === $inserted ) {
        return new WP_Error( 'notification_delivery_claim_failed', 'Could not write the notification delivery ledger.' );
    }

    $stale_before = gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS );
    $reclaimed = $wpdb->query( $wpdb->prepare(
        "UPDATE {$table}
         SET status = 'processing', attempts = attempts + 1, locked_at = %s, updated_at = %s, last_error = NULL
         WHERE source_type = %s AND source_id = %d AND recipient_id = %d AND channel = %s
           AND (status = 'failed' OR (status = 'processing' AND updated_at < %s))",
        $now,
        $now,
        sanitize_key( $source_type ),
        (int) $source_id,
        (int) $recipient_id,
        sanitize_key( $channel ),
        $stale_before
    ) );

    if ( false === $reclaimed ) {
        return new WP_Error( 'notification_delivery_reclaim_failed', 'Could not reclaim the notification delivery ledger row.' );
    }
    return 1 === (int) $reclaimed;
}

/**
 * Report whether a failed ledger identity has exhausted its bounded transport
 * attempts. Callers with a periodic scanner can use this as a dead-letter
 * ceiling instead of reclaiming the same failed row forever.
 */
function iarf_notification_delivery_attempts_exhausted( $source_type, $source_id, $recipient_id, $channel, $maximum_attempts = 5 ) {
    global $wpdb;
    if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'prepare' ) ) return false;

    $maximum_attempts = max( 1, min( 100, (int) $maximum_attempts ) );
    $row = $wpdb->get_row( $wpdb->prepare(
        'SELECT status, attempts FROM ' . iarf_notification_delivery_table() . '
         WHERE source_type = %s AND source_id = %d AND recipient_id = %d AND channel = %s
         LIMIT 1',
        sanitize_key( $source_type ),
        (int) $source_id,
        (int) $recipient_id,
        sanitize_key( $channel )
    ) );

    return is_object( $row )
        && 'failed' === sanitize_key( (string) ( $row->status ?? '' ) )
        && (int) ( $row->attempts ?? 0 ) >= $maximum_attempts;
}

function iarf_notification_finish_delivery( $source_type, $source_id, $recipient_id, $channel, $success, $error = '', $status_override = '' ) {
    global $wpdb;
    $now = current_time( 'mysql', true );
    $status = sanitize_key( (string) $status_override );
    if ( ! in_array( $status, [ 'sent', 'failed', 'skipped' ], true ) ) {
        $status = $success ? 'sent' : 'failed';
    }

    $detail = trim( (string) $error );
    $detail = $detail === ''
        ? null
        : ( function_exists( 'mb_substr' ) ? mb_substr( $detail, 0, 2000 ) : substr( $detail, 0, 2000 ) );

    $data = [
        'status'     => $status,
        'updated_at' => $now,
        'locked_at'  => null,
        'sent_at'    => 'sent' === $status ? $now : null,
        // Existing schema has one bounded detail column. For skipped rows it
        // stores the machine-readable terminal reason rather than an error.
        'last_error' => 'sent' === $status ? null : $detail,
    ];

    $wpdb->update(
        iarf_notification_delivery_table(),
        $data,
        [
            'source_type' => sanitize_key( $source_type ),
            'source_id' => (int) $source_id,
            'recipient_id' => (int) $recipient_id,
            'channel' => sanitize_key( $channel ),
        ]
    );
}

/**
 * Return a terminal push-delivery skip reason, or an empty string when the
 * transport should be attempted. Direct push callers remain unchanged; this
 * preflight is only used by ledger-managed deliveries.
 */
function iarf_notification_push_delivery_skip_reason( $recipient_id ) {
    $recipient_id = (int) $recipient_id;
    if ( $recipient_id <= 0 || ! class_exists( 'IARF_Push_Device_Service' ) ) return '';
    if ( IARF_Account_Suspension::is_suspended( $recipient_id ) ) return 'account_suspended';

    $devices = ( new IARF_Push_Device_Service() )->transport_devices( $recipient_id );
    return empty( $devices ) ? 'no_push_device' : '';
}

/**
 * Prove a persisted terminal result before acknowledging a separate domain queue.
 * A busy or unavailable ledger is not evidence that its transport ran.
 */
function iarf_notification_delivery_is_terminal( $source_type, $source_id, $recipient_id, $channel ): bool {
    $db = $GLOBALS['wpdb'] ?? null;
    if ( ! is_object( $db ) || ! method_exists( $db, 'suppress_errors' ) || ! method_exists( $db, 'prepare' ) || ! method_exists( $db, 'get_row' ) ) return false;
    $previous = null;
    try {
        $previous = $db->suppress_errors( true );
        if ( ! is_bool( $previous ) ) return false;
        $db->last_error = '';
        $sql = $db->prepare(
            'SELECT status FROM %i WHERE source_type = %s AND source_id = %d AND recipient_id = %d AND channel = %s LIMIT 1',
            iarf_notification_delivery_table(), sanitize_key( $source_type ), (int) $source_id, (int) $recipient_id, sanitize_key( $channel )
        );
        if ( ! is_string( $sql ) || '' !== $db->last_error || ( $GLOBALS['wpdb'] ?? null ) !== $db ) return false;
        $row = $db->get_row( $sql );
        return '' === $db->last_error && ( $GLOBALS['wpdb'] ?? null ) === $db && is_object( $row ) && in_array( $row->status ?? null, [ 'sent', 'skipped' ], true );
    } catch ( Throwable $error ) {
        return false;
    } finally {
        if ( is_bool( $previous ) ) {
            try {
                $restored = $db->suppress_errors( $previous );
                if ( ! is_bool( $restored ) || '' !== $db->last_error || ( $GLOBALS['wpdb'] ?? null ) !== $db ) return false;
            } catch ( Throwable $error ) {
                return false;
            }
        }
    }
}

/**
 * Execute one channel delivery at most once. Failed rows are reclaimable by a
 * retried source action; sent and skipped rows are terminal idempotency records.
 */
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) {
    $claim = iarf_notification_claim_delivery( $source_type, $source_id, $recipient_id, $channel );
    if ( is_wp_error( $claim ) ) {
        error_log( sprintf(
            'iarf-network: notification ledger claim failed: %s:%d user=%d channel=%s error=%s',
            sanitize_key( $source_type ),
            (int) $source_id,
            (int) $recipient_id,
            sanitize_key( $channel ),
            $claim->get_error_message()
        ) );
        return false;
    }
    if ( ! $claim ) {
        return true;
    }

    $channel_key = sanitize_key( $channel );
    if ( 'push' === $channel_key ) {
        $skip_reason = iarf_notification_push_delivery_skip_reason( $recipient_id );
        if ( '' !== $skip_reason ) {
            iarf_notification_finish_delivery(
                $source_type,
                $source_id,
                $recipient_id,
                $channel,
                true,
                $skip_reason,
                'skipped'
            );
            return true;
        }
    }

    try {
        $previous_context = $GLOBALS['iarf_notification_delivery_context'] ?? null;
        $GLOBALS['iarf_notification_delivery_context'] = [
            'source_type'  => sanitize_key( $source_type ),
            'source_id'    => (int) $source_id,
            'recipient_id' => (int) $recipient_id,
            'channel'      => $channel_key,
        ];
        $result = call_user_func( $callback );
        $delivery_context = $GLOBALS['iarf_notification_delivery_context'] ?? [];
        $email_result = is_array( $delivery_context ) ? (array) ( $delivery_context['email_delivery_result'] ?? [] ) : [];
        $skip_reason = is_array( $delivery_context ) ? sanitize_key( (string) ( $delivery_context['email_skip_reason'] ?? '' ) ) : '';
        if ( null === $previous_context ) {
            unset( $GLOBALS['iarf_notification_delivery_context'] );
        } else {
            $GLOBALS['iarf_notification_delivery_context'] = $previous_context;
        }
        $success = ( false !== $result );
        if ( 'email' === $channel_key && ! empty( $email_result['skipped'] ) ) {
            iarf_notification_finish_delivery( $source_type, $source_id, $recipient_id, $channel, true, $skip_reason ?: 'suppressed', 'skipped' );
        } else {
            iarf_notification_finish_delivery( $source_type, $source_id, $recipient_id, $channel, $success, $success ? '' : 'Transport returned false.' );
        }
        return $success;
    } catch ( Throwable $error ) {
        if ( isset( $previous_context ) && null !== $previous_context ) {
            $GLOBALS['iarf_notification_delivery_context'] = $previous_context;
        } else {
            unset( $GLOBALS['iarf_notification_delivery_context'] );
        }
        iarf_notification_finish_delivery( $source_type, $source_id, $recipient_id, $channel, false, $error->getMessage() );
        error_log( sprintf(
            'iarf-network: notification delivery failed: %s:%d user=%d channel=%s error=%s',
            sanitize_key( $source_type ),
            (int) $source_id,
            (int) $recipient_id,
            sanitize_key( $channel ),
            $error->getMessage()
        ) );
        return false;
    }
}

function iarf_notification_current_message_id_header() {
    $context = $GLOBALS['iarf_notification_delivery_context'] ?? null;
    if ( ! is_array( $context ) || 'email' !== ( $context['channel'] ?? '' ) ) return '';

    $host = defined( 'IARF_EMAIL_MESSAGE_ID_DOMAIN' )
        ? (string) constant( 'IARF_EMAIL_MESSAGE_ID_DOMAIN' )
        : '';
    if ( ! iarf_notification_valid_message_id_host( $host ) ) {
        $home = function_exists( 'home_url' ) ? home_url() : '';
        $host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $home, PHP_URL_HOST ) : parse_url( $home, PHP_URL_HOST );
    }
    if ( ! iarf_notification_valid_message_id_host( $host ) ) $host = 'invalid.invalid';
    $host = strtolower( trim( (string) $host ) );
    $identity = implode( ':', [
        $context['source_type'] ?? '',
        (int) ( $context['source_id'] ?? 0 ),
        (int) ( $context['recipient_id'] ?? 0 ),
        'email',
    ] );
    return 'Message-ID: <notification-' . hash( 'sha256', $identity ) . '@' . $host . '>';
}

function iarf_notification_valid_message_id_host( $host ) {
    $host = strtolower( trim( (string) $host ) );
    if ( '' === $host || strlen( $host ) > 253 || false !== strpos( $host, '..' ) ) return false;
    if ( ! preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/i', $host ) ) return false;
    return false === strpos( $host, "\r" ) && false === strpos( $host, "\n" );
}

function iarf_notification_schedule_retry( $hook, $args, $attempt ) {
    $attempt = (int) $attempt;
    if ( $attempt >= 5 ) return false;
    $delay = min( HOUR_IN_SECONDS, 30 * ( 2 ** $attempt ) );
    return iarf_notification_schedule_action( $hook, $args, $delay );
}

/**
 * A batch job (fifty members of one message, or the fan-out of one post) queues its own watchdog while it
 * runs: the same job, due later. A run that dies before it returns is taken up again when the watchdog
 * fires, and the ledger keeps the recipients the dead run already reached from being sent the message
 * again. A run that returns normally removes its watchdog. The delay is longer than the ledger's
 * stale-claim window (15 minutes), so a recipient that the dead run left in progress can be claimed again.
 */
const IARF_NOTIFICATION_BATCH_WATCHDOG_DELAY = 1200;

/**
 * Returns true only when this call queued the watchdog. A pending twin makes the scheduler return true too, and
 * that run did not queue it, so it must not remove it when it finishes.
 */
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) {
    $id = iarf_notification_schedule_action( $hook, $args, IARF_NOTIFICATION_BATCH_WATCHDOG_DELAY, $group );
    return is_int( $id ) && $id > 0;
}

function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {
    if ( function_exists( 'as_unschedule_action' ) ) {
        as_unschedule_action( $hook, $args, $group );
    }
}
