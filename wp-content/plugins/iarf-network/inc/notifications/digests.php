<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/member-view.php';
require_once __DIR__ . '/../class-course-tags.php';
require_once dirname( __DIR__ ) . '/services/class-messaging-notice.php';
require_once __DIR__ . '/class-mail-locale.php';

const IARF_DIGEST_SCHEDULE_VERSION = 2;
const IARF_DIGEST_BATCH_SIZE = 50;
const IARF_DIGEST_RUN_LOCK_TTL = 6 * HOUR_IN_SECONDS;
/** Seconds one chunk of members may work before it hands the rest of the run to the next chunk. */
const IARF_DIGEST_CHUNK_TIME_BUDGET = 45;

add_action( 'init', 'iarf_digest_ensure_schedules', 30 );
add_action( 'iarf_digest_daily_trigger', 'iarf_digest_run_daily_trigger' );
add_action( 'iarf_digest_weekly_trigger', 'iarf_digest_run_weekly_trigger' );
add_action( 'iarf_digest_threedays_trigger', 'iarf_digest_run_threedays_trigger' );
add_action( 'iarf_process_digest_chunk', 'iarf_process_digest_chunk_logic', 10, 4 );
add_action( 'iarf_async_digest_chunk_retry', 'iarf_process_digest_chunk_logic', 10, 4 );
add_action( 'iarf_async_digest_user', 'iarf_process_digest_user_retry', 10, 4 );

/**
 * Keep digest diagnostics free of message bodies, addresses, and other content.
 */
function iarf_digest_log( $message, $context = [] ) {
    $safe_context = [];
    foreach ( (array) $context as $key => $value ) {
        if ( ! is_scalar( $value ) && null !== $value ) continue;
        $safe_context[ sanitize_key( (string) $key ) ] = null === $value
            ? null
            : sanitize_text_field( (string) $value );
    }

    error_log( '[IARF digest] ' . sanitize_text_field( (string) $message ) . ( $safe_context ? ' ' . wp_json_encode( $safe_context ) : '' ) );
}

function iarf_digest_email_organisation_name() {
    if ( function_exists( 'iarf_email_effective_brand' ) ) {
        $brand = iarf_email_effective_brand();
        if ( ! empty( $brand['organisation_name'] ) ) return (string) $brand['organisation_name'];
    }
    return function_exists( 'get_bloginfo' ) && trim( (string) get_bloginfo( 'name' ) )
        ? trim( (string) get_bloginfo( 'name' ) )
        : 'Network';
}

function iarf_digest_news_section_title() {
    // Stable payload key for the news section. Displayed titles go
    // through iarf_digest_section_display_title() at render time, in
    // the recipient's language, so payload keys and the digest-sent
    // hook keep one shape in every language.
    return iarf_digest_email_organisation_name() . ' news';
}

function iarf_digest_news_display_title() {
    /* translators: %s: organisation name. */
    return sprintf( __( '%s news', 'iarf-network' ), iarf_digest_email_organisation_name() );
}

function iarf_digest_section_display_title( $key ) {
    switch ( (string) $key ) {
        case 'Unread Messages':
            return __( 'Unread Messages', 'iarf-network' );
        case 'Upcoming Group Meetings':
            return __( 'Upcoming Group Meetings', 'iarf-network' );
        case 'Upcoming Course Sessions':
            return __( 'Upcoming Course Sessions', 'iarf-network' );
        case 'Main Feed Activity':
            return __( 'Main Feed Activity', 'iarf-network' );
        case 'Group Activity':
            return __( 'Group Activity', 'iarf-network' );
        case 'Course Activity':
            return __( 'Course Activity', 'iarf-network' );
        case 'New Members':
            return __( 'New Members', 'iarf-network' );
        case 'New Courses':
            return __( 'New Courses', 'iarf-network' );
        case 'New Events':
            return __( 'New Events', 'iarf-network' );
        case 'New Library Items':
            return __( 'New Library Items', 'iarf-network' );
        case 'New Website Posts':
            return __( 'New Website Posts', 'iarf-network' );
        default:
            return (string) $key === iarf_digest_news_section_title()
                ? iarf_digest_news_display_title()
                : (string) $key;
    }
}

function iarf_digest_frequency_config() {
    return [
        'daily' => [
            'hook' => 'iarf_digest_daily_trigger',
            'interval' => DAY_IN_SECONDS,
            'hour' => 8,
        ],
        'threedays' => [
            'hook' => 'iarf_digest_threedays_trigger',
            'interval' => 3 * DAY_IN_SECONDS,
            'hour' => 9,
        ],
        'weekly' => [
            'hook' => 'iarf_digest_weekly_trigger',
            'interval' => WEEK_IN_SECONDS,
            'hour' => 8,
        ],
    ];
}

function iarf_digest_is_valid_frequency( $frequency ) {
    return isset( iarf_digest_frequency_config()[ sanitize_key( (string) $frequency ) ] );
}

function iarf_get_digest_frequency_interval( $frequency ) {
    $frequency = sanitize_key( (string) $frequency );
    $config = iarf_digest_frequency_config();
    return isset( $config[ $frequency ] ) ? (int) $config[ $frequency ]['interval'] : WEEK_IN_SECONDS;
}

/**
 * Calculate a wall-clock schedule in the WordPress timezone. Single events are
 * used so daily and weekly digests do not drift by an hour across DST changes.
 */
function iarf_digest_next_local_slot( $frequency, $after_timestamp = null, $timezone = null, $threeday_anchor = null, $persist_anchor = true ) {
    $frequency = sanitize_key( (string) $frequency );
    if ( ! iarf_digest_is_valid_frequency( $frequency ) ) return 0;

    $after_timestamp = null === $after_timestamp ? time() : (int) $after_timestamp;
    $timezone = $timezone instanceof DateTimeZone
        ? $timezone
        : ( function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) );
    $after = ( new DateTimeImmutable( '@' . $after_timestamp ) )->setTimezone( $timezone );
    $hour = (int) iarf_digest_frequency_config()[ $frequency ]['hour'];

    if ( 'daily' === $frequency ) {
        $candidate = $after->setTime( $hour, 0, 0 );
        if ( $candidate->getTimestamp() <= $after_timestamp ) $candidate = $candidate->modify( '+1 day' )->setTime( $hour, 0, 0 );
        return $candidate->getTimestamp();
    }

    if ( 'weekly' === $frequency ) {
        $days_since_monday = max( 0, (int) $after->format( 'N' ) - 1 );
        $candidate = $after->modify( '-' . $days_since_monday . ' days' )->setTime( $hour, 0, 0 );
        if ( $candidate->getTimestamp() <= $after_timestamp ) $candidate = $candidate->modify( '+7 days' )->setTime( $hour, 0, 0 );
        return $candidate->getTimestamp();
    }

    $anchor_timestamp = null === $threeday_anchor
        ? (int) get_option( 'iarf_digest_threedays_anchor', 0 )
        : (int) $threeday_anchor;
    if ( $anchor_timestamp <= 0 ) {
        $anchor = $after->modify( '+1 day' )->setTime( $hour, 0, 0 );
        $anchor_timestamp = $anchor->getTimestamp();
        if ( null === $threeday_anchor && $persist_anchor ) {
            if ( ! add_option( 'iarf_digest_threedays_anchor', $anchor_timestamp, '', false ) ) {
                update_option( 'iarf_digest_threedays_anchor', $anchor_timestamp, false );
            }
        }
    }

    $candidate = ( new DateTimeImmutable( '@' . $anchor_timestamp ) )->setTimezone( $timezone )->setTime( $hour, 0, 0 );
    if ( $candidate->getTimestamp() <= $after_timestamp ) {
        $difference = $candidate->diff( $after );
        $days = false === $difference->days ? 0 : (int) $difference->days;
        $steps = max( 0, intdiv( $days, 3 ) );
        if ( $steps ) $candidate = $candidate->modify( '+' . ( $steps * 3 ) . ' days' )->setTime( $hour, 0, 0 );
        while ( $candidate->getTimestamp() <= $after_timestamp ) {
            $candidate = $candidate->modify( '+3 days' )->setTime( $hour, 0, 0 );
        }
    }

    return $candidate->getTimestamp();
}

function iarf_digest_schedule_next_event( $frequency, $after_timestamp = null ) {
    $frequency = sanitize_key( (string) $frequency );
    $config = iarf_digest_frequency_config();
    if ( ! isset( $config[ $frequency ] ) ) return false;

    $hook = $config[ $frequency ]['hook'];
    // A pending event is the next occurrence even once it is due: cron removes
    // it before its handler runs, and the handler schedules the one after it.
    // Treating a due event as missing made every request until the runner
    // reached it re-add the following slot (duplicate_event, racing cron writes).
    if ( wp_next_scheduled( $hook ) ) return true;

    $timestamp = iarf_digest_next_local_slot( $frequency, null === $after_timestamp ? time() : (int) $after_timestamp );
    if ( $timestamp <= time() ) $timestamp = time() + MINUTE_IN_SECONDS;
    $scheduled = wp_schedule_single_event( $timestamp, $hook, [], true );
    if ( is_wp_error( $scheduled ) ) {
        iarf_digest_log( 'Could not schedule the next trigger.', [
            'frequency' => $frequency,
            'timestamp' => $timestamp,
            'error_code' => $scheduled->get_error_code(),
        ] );
        return false;
    }
    if ( ! $scheduled ) iarf_digest_log( 'Could not schedule the next trigger.', [ 'frequency' => $frequency, 'timestamp' => $timestamp ] );
    return (bool) $scheduled;
}

function iarf_digest_ensure_schedules() {
    if ( (int) get_option( 'iarf_digest_schedule_version', 0 ) < IARF_DIGEST_SCHEDULE_VERSION ) {
        // Preserve the calendar date of the old three-day event while moving it
        // to the configured site-local wall clock. Otherwise a deployment could
        // unexpectedly pull the next three-day digest forward by two days.
        if ( (int) get_option( 'iarf_digest_threedays_anchor', 0 ) <= 0 ) {
            $legacy_next = wp_next_scheduled( 'iarf_digest_threedays_trigger' );
            if ( $legacy_next && $legacy_next > time() ) {
                $timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
                $local = ( new DateTimeImmutable( '@' . (int) $legacy_next ) )->setTimezone( $timezone )->setTime( 9, 0, 0 );
                add_option( 'iarf_digest_threedays_anchor', $local->getTimestamp(), '', false );
            }
        }

        $migration_failed = false;
        foreach ( iarf_digest_frequency_config() as $settings ) {
            $cleared = wp_clear_scheduled_hook( $settings['hook'], [], true );
            if ( is_wp_error( $cleared ) ) {
                $migration_failed = true;
                iarf_digest_log( 'Could not clear a legacy digest schedule.', [
                    'hook' => $settings['hook'],
                    'error_code' => $cleared->get_error_code(),
                ] );
            }
        }
        if ( ! $migration_failed ) update_option( 'iarf_digest_schedule_version', IARF_DIGEST_SCHEDULE_VERSION, false );
    }

    foreach ( array_keys( iarf_digest_frequency_config() ) as $frequency ) {
        iarf_digest_schedule_next_event( $frequency );
    }
}

function iarf_digest_run_daily_trigger() {
    iarf_digest_handle_scheduled_trigger( 'daily' );
}

function iarf_digest_run_weekly_trigger() {
    iarf_digest_handle_scheduled_trigger( 'weekly' );
}

function iarf_digest_run_threedays_trigger() {
    iarf_digest_handle_scheduled_trigger( 'threedays' );
}

function iarf_digest_handle_scheduled_trigger( $frequency ) {
    // Repair the next occurrence before queueing work so a worker failure cannot
    // silently stop the cadence.
    iarf_digest_schedule_next_event( $frequency, time() + MINUTE_IN_SECONDS );
    iarf_trigger_digest_batch( $frequency );
}

function iarf_digest_run_option_name( $frequency ) {
    return 'iarf_digest_active_run_' . sanitize_key( (string) $frequency );
}

function iarf_digest_release_run( $frequency, $run_timestamp ) {
    $key = iarf_digest_run_option_name( $frequency );
    $state = get_option( $key, [] );
    if ( is_array( $state ) && (int) ( $state['run_timestamp'] ?? 0 ) === (int) $run_timestamp ) {
        delete_option( $key );
        delete_option( iarf_digest_progress_option_name( $frequency ) );
    }
}

/** Seconds one chunk of members may work, adjustable for an operator or a test. */
function iarf_digest_chunk_time_budget() {
    /** Sets how many seconds one chunk of a digest run may spend on members before the next chunk takes over. */
    return max( 0, (int) apply_filters( 'iarf_digest_chunk_time_budget', IARF_DIGEST_CHUNK_TIME_BUDGET ) );
}

function iarf_digest_progress_option_name( $frequency ) {
    return 'iarf_digest_progress_' . sanitize_key( (string) $frequency );
}

/** The last member whose digest is finished in this run, or null when this run has none recorded. */
function iarf_digest_run_progress( $frequency, $run_timestamp ) {
    $progress = get_option( iarf_digest_progress_option_name( $frequency ), [] );
    if ( ! is_array( $progress ) || (int) ( $progress['run_timestamp'] ?? 0 ) !== (int) $run_timestamp ) return null;
    return (int) ( $progress['user_id'] ?? 0 );
}

/** Records a finished member. The record only moves forward, so a late chunk cannot move the run back. */
function iarf_digest_record_progress( $frequency, $run_timestamp, $user_id ) {
    $current = iarf_digest_run_progress( $frequency, $run_timestamp );
    if ( null !== $current && (int) $user_id <= $current ) return;
    update_option( iarf_digest_progress_option_name( $frequency ), [ 'run_timestamp' => (int) $run_timestamp, 'user_id' => (int) $user_id ], false );
}

/** Names the cursor of the one chunk the run expects next. A chunk queued under any other cursor does nothing. */
function iarf_digest_set_next_cursor( $frequency, $run_timestamp, $cursor ) {
    $key = iarf_digest_run_option_name( $frequency );
    $state = get_option( $key, [] );
    if ( ! is_array( $state ) || (int) ( $state['run_timestamp'] ?? 0 ) !== (int) $run_timestamp ) return;
    $state['next_cursor'] = (int) $cursor;
    update_option( $key, $state, false );
}

function iarf_digest_chunk_is_live( $frequency, $cursor ) {
    $state = get_option( iarf_digest_run_option_name( $frequency ), [] );
    return ! is_array( $state ) || ! array_key_exists( 'next_cursor', $state ) || (int) $state['next_cursor'] === (int) $cursor;
}

function iarf_digest_run_is_current( $frequency, $run_timestamp ) {
    $state = get_option( iarf_digest_run_option_name( $frequency ), [] );
    return is_array( $state ) && (int) ( $state['run_timestamp'] ?? 0 ) === (int) $run_timestamp;
}

/**
 * Start one durable keyset-paginated run. add_option() is the atomic run lock.
 */
function iarf_trigger_digest_batch( $frequency ) {
    $frequency = sanitize_key( (string) $frequency );
    if ( ! iarf_digest_is_valid_frequency( $frequency ) ) {
        iarf_digest_log( 'Rejected an invalid frequency.', [ 'frequency' => $frequency ] );
        return false;
    }

    $now = time();
    $key = iarf_digest_run_option_name( $frequency );
    $state = get_option( $key, [] );
    if ( is_array( $state ) && (int) ( $state['started_at'] ?? 0 ) > $now - IARF_DIGEST_RUN_LOCK_TTL ) return true;
    if ( $state ) delete_option( $key );

    $state = [ 'run_timestamp' => $now, 'started_at' => $now ];
    if ( ! add_option( $key, $state, '', false ) ) return true;

    if ( ! iarf_notification_schedule_action( 'iarf_process_digest_chunk', [ 0, $frequency, $now, 0 ] ) ) {
        iarf_digest_release_run( $frequency, $now );
        iarf_digest_log( 'Could not queue the first user chunk.', [ 'frequency' => $frequency ] );
        return false;
    }

    return true;
}

function iarf_digest_schedule_chunk_retry( $cursor, $frequency, $run_timestamp, $attempt, $reason ) {
    $scheduled = iarf_notification_schedule_retry(
        'iarf_async_digest_chunk_retry',
        [ (int) $cursor, sanitize_key( (string) $frequency ), (int) $run_timestamp, (int) $attempt + 1 ],
        (int) $attempt
    );
    if ( ! $scheduled ) {
        iarf_digest_release_run( $frequency, $run_timestamp );
        iarf_digest_log( 'Chunk retries exhausted.', [
            'frequency' => $frequency,
            'cursor' => $cursor,
            'attempt' => $attempt,
            'reason' => $reason,
        ] );
    }
    return $scheduled;
}

/**
 * Process users by immutable ID cursor so deletions cannot shift an offset and
 * cause recipients to be skipped.
 */
function iarf_process_digest_chunk_logic( $cursor, $frequency, $run_timestamp = 0, $attempt = 0 ) {
    global $wpdb;

    $cursor = max( 0, (int) $cursor );
    $frequency = sanitize_key( (string) $frequency );
    $run_timestamp = $run_timestamp > 0 ? (int) $run_timestamp : time();
    $attempt = max( 0, (int) $attempt );
    if ( ! iarf_digest_is_valid_frequency( $frequency ) || ! iarf_digest_run_is_current( $frequency, $run_timestamp ) ) return;
    if ( ! iarf_digest_chunk_is_live( $frequency, $cursor ) ) return;

    // Resume after the last member whose digest is finished, so a chunk that died part way leaves nobody out.
    $progress = iarf_digest_run_progress( $frequency, $run_timestamp );
    $start = null === $progress ? $cursor : $progress;
    $user_ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT ID FROM {$wpdb->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d",
        $start,
        IARF_DIGEST_BATCH_SIZE
    ) );
    if ( $wpdb->last_error ) {
        iarf_digest_schedule_chunk_retry( $cursor, $frequency, $run_timestamp, $attempt, 'user_query_failed' );
        return;
    }

    $user_ids = array_values( array_filter( array_map( 'intval', (array) $user_ids ) ) );
    if ( empty( $user_ids ) ) {
        iarf_digest_release_run( $frequency, $run_timestamp );
        return;
    }

    // The next chunk is queued before this one works, so a chunk that dies cannot end the run. After a full chunk
    // it carries the run on. After the last chunk it finds the run released, unless this chunk died; then it
    // resumes after the last finished member and releases the run once none are left. It is queued after the time
    // budget, so the two do not overlap in the normal case.
    $next_cursor = max( $user_ids );
    $is_full = count( $user_ids ) >= IARF_DIGEST_BATCH_SIZE;
    iarf_digest_set_next_cursor( $frequency, $run_timestamp, $next_cursor );
    if ( ! iarf_notification_schedule_action( 'iarf_process_digest_chunk', [ $next_cursor, $frequency, $run_timestamp, 0 ], iarf_digest_chunk_time_budget() + 15 ) ) {
        iarf_digest_schedule_chunk_retry( $next_cursor, $frequency, $run_timestamp, 0, 'next_chunk_schedule_failed' );
    }

    $deadline = microtime( true ) + iarf_digest_chunk_time_budget();
    $finished = 0;
    foreach ( $user_ids as $user_id ) {
        // A chunk always finishes at least one member, so the run moves on even with no budget.
        if ( $finished > 0 && microtime( true ) >= $deadline ) break;
        try {
            $sent = iarf_compile_and_send_digest( $user_id, $frequency, $run_timestamp );
        } catch ( Throwable $error ) {
            iarf_digest_log( 'Recipient compilation threw an exception.', [
                'user_id' => $user_id,
                'frequency' => $frequency,
                'exception' => get_class( $error ),
                'exception_code' => $error->getCode(),
            ] );
            $sent = false;
        }

        if ( false === $sent ) {
            $scheduled = iarf_notification_schedule_retry(
                'iarf_async_digest_user',
                [ $user_id, $frequency, $run_timestamp, 1 ],
                0
            );
            if ( ! $scheduled ) iarf_digest_log( 'Could not queue a recipient retry.', [ 'user_id' => $user_id, 'frequency' => $frequency ] );
        }

        iarf_digest_record_progress( $frequency, $run_timestamp, $user_id );
        $finished++;
    }

    if ( $finished < count( $user_ids ) ) {
        // The time budget ended this chunk. The members after the last one finished belong to a new chunk
        // under that cursor, which also makes the chunk queued above stale.
        $last_finished = $user_ids[ $finished - 1 ];
        iarf_digest_set_next_cursor( $frequency, $run_timestamp, $last_finished );
        if ( ! iarf_notification_schedule_action( 'iarf_process_digest_chunk', [ $last_finished, $frequency, $run_timestamp, 0 ], 10 ) ) {
            iarf_digest_schedule_chunk_retry( $last_finished, $frequency, $run_timestamp, 0, 'continuation_schedule_failed' );
        }
        return;
    }

    if ( ! $is_full ) iarf_digest_release_run( $frequency, $run_timestamp );
}

function iarf_process_digest_user_retry( $user_id, $frequency, $run_timestamp, $attempt = 0 ) {
    try {
        $sent = iarf_compile_and_send_digest( (int) $user_id, $frequency, (int) $run_timestamp );
    } catch ( Throwable $error ) {
        iarf_digest_log( 'Recipient retry threw an exception.', [
            'user_id' => $user_id,
            'frequency' => $frequency,
            'attempt' => $attempt,
            'exception' => get_class( $error ),
            'exception_code' => $error->getCode(),
        ] );
        $sent = false;
    }

    if ( false !== $sent ) return;
    $scheduled = iarf_notification_schedule_retry(
        'iarf_async_digest_user',
        [ (int) $user_id, sanitize_key( (string) $frequency ), (int) $run_timestamp, (int) $attempt + 1 ],
        (int) $attempt
    );
    if ( ! $scheduled ) iarf_digest_log( 'Recipient retries exhausted.', [ 'user_id' => $user_id, 'frequency' => $frequency, 'attempt' => $attempt ] );
}

function iarf_digest_get_window_start( $user_id, $frequency, $now ) {
    $checkpoint = (int) get_user_meta( $user_id, 'iarf_digest_checkpoint_' . $frequency, true );
    if ( $checkpoint > 0 && $checkpoint <= $now ) return $checkpoint;

    $interval = iarf_get_digest_frequency_interval( $frequency );
    $legacy = (int) get_user_meta( $user_id, 'iarf_last_digest_sent_' . $frequency, true );
    // Old empty runs never advanced the legacy value. Only trust a recent
    // legacy send; otherwise start with one cadence instead of months of mail.
    if ( $legacy > 0 && $legacy <= $now && $legacy >= $now - ( 2 * $interval ) ) return $legacy;
    return $now - $interval;
}

function iarf_digest_window( $user_id, $frequency, $now ) {
    $start = iarf_digest_get_window_start( $user_id, $frequency, $now );
    return [
        'start' => $start,
        'end' => $now,
        'start_sql' => gmdate( 'Y-m-d H:i:s', $start ),
        'end_sql' => gmdate( 'Y-m-d H:i:s', $now ),
        'end_exclusive_sql' => gmdate( 'Y-m-d H:i:s', $now + 1 ),
        'start_iso' => gmdate( 'c', $start ),
        'end_iso' => gmdate( 'c', $now ),
    ];
}

function iarf_digest_date_query( $window, $column = '' ) {
    $query = [
        'after' => $window['start_sql'],
        'before' => $window['end_exclusive_sql'],
        'inclusive' => false,
    ];
    if ( $column ) $query['column'] = $column;
    return [ $query ];
}

function iarf_digest_preferred_frequency( $frequencies ) {
    $valid = [];
    foreach ( (array) $frequencies as $frequency ) {
        $frequency = sanitize_key( (string) $frequency );
        if ( iarf_digest_is_valid_frequency( $frequency ) ) $valid[ $frequency ] = iarf_get_digest_frequency_interval( $frequency );
    }
    if ( empty( $valid ) ) return '';
    asort( $valid, SORT_NUMERIC );
    return (string) array_key_first( $valid );
}

/**
 * Choose one cadence for course-session reminders, preventing a session from
 * appearing in both a Network digest and a course-specific digest.
 */
function iarf_digest_course_session_frequency( $preferences, $course_id ) {
    $course_frequency = function_exists( 'iarf_notification_get_course_frequency' )
        ? iarf_notification_get_course_frequency( $preferences, $course_id )
        : ( $preferences['courses'][ $course_id ] ?? 'all_posts' );
    if ( 'none' === $course_frequency ) return '';

    $frequencies = [];
    if ( iarf_digest_is_valid_frequency( $preferences['network_digest_frequency'] ?? '' ) ) {
        $frequencies[] = $preferences['network_digest_frequency'];
    }
    if ( 'none' !== ( $preferences['email_frequency'] ?? 'none' ) && iarf_digest_is_valid_frequency( $course_frequency ) ) {
        $frequencies[] = $course_frequency;
    }
    return iarf_digest_preferred_frequency( $frequencies );
}

function iarf_get_next_digest_timestamp( $frequency, $now = null ) {
    $now = null === $now ? time() : (int) $now;
    $frequency = sanitize_key( (string) $frequency );
    // Base the inclusion cutoff on this run, not the current global cron state.
    // A delayed retry can execute after a later trigger has already rescheduled
    // the hook, but it must retain its original reminder window.
    return iarf_digest_next_local_slot( $frequency, $now, null, null, false );
}

function iarf_digest_courses_for_user( $user_id ) {
    global $wpdb;
    if ( class_exists( 'IARF_LMS_Access_Policy' ) && method_exists( 'IARF_LMS_Access_Policy', 'calendar_courses_for_user' ) ) {
        $courses = (array) IARF_LMS_Access_Policy::calendar_courses_for_user( (int) $user_id );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_course_query_failed', 'Could not query the recipient courses.' );
        return $courses;
    }

    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT DISTINCT c.*
         FROM {$wpdb->prefix}iarf_lms_courses c
         LEFT JOIN {$wpdb->prefix}iarf_lms_enrollment e
           ON e.course_id = c.id AND e.user_id = %d AND e.status IN ('active', 'completed')
         WHERE e.user_id IS NOT NULL OR c.instructor_id = %d OR c.manager_user_id = %d",
        $user_id,
        $user_id,
        $user_id
    ) );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_course_query_failed', 'Could not query the recipient courses.' );
    $courses = [];
    foreach ( (array) $rows as $course ) $courses[ (int) $course->id ] = $course;
    return $courses;
}

function iarf_digest_add_section( &$sections, $title, $result ) {
    if ( is_wp_error( $result ) ) return $result;
    if ( is_string( $result ) && trim( $result ) !== '' ) $sections[ $title ] = $result;
    return true;
}

/**
 * Build a side-effect-free payload. This is also the production smoke-test
 * boundary: it exercises queries and rendering without sending an email.
 *
 * Every section is read as the recipient. A job can run inside another user's
 * request, and the Library read filters by the current user, so the recipient is
 * made current for the build and the job's user is restored afterwards, even
 * when the build throws.
 */
function iarf_build_digest_payload( $user_id, $run_frequency, $run_timestamp = 0 ) {
    $user_id = (int) $user_id;
    $previous_user_id = (int) get_current_user_id();
    if ( $user_id <= 0 || $previous_user_id === $user_id ) {
        return iarf_build_digest_payload_as_recipient( $user_id, $run_frequency, $run_timestamp );
    }

    wp_set_current_user( $user_id );
    try {
        return iarf_build_digest_payload_as_recipient( $user_id, $run_frequency, $run_timestamp );
    } finally {
        wp_set_current_user( $previous_user_id );
    }
}

function iarf_build_digest_payload_as_recipient( $user_id, $run_frequency, $run_timestamp = 0 ) {
    global $wpdb;

    $user_id = (int) $user_id;
    $run_frequency = sanitize_key( (string) $run_frequency );
    $now = $run_timestamp > 0 ? (int) $run_timestamp : time();
    if ( $user_id <= 0 || ! iarf_digest_is_valid_frequency( $run_frequency ) ) {
        return new WP_Error( 'invalid_digest_request', 'The digest user or frequency is invalid.' );
    }

    $user = get_userdata( $user_id );
    if ( ! $user ) return new WP_Error( 'digest_user_not_found', 'The digest user no longer exists.' );
    if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) {
        return [ 'relevant' => false, 'sections' => [], 'user' => $user, 'run_frequency' => $run_frequency, 'run_timestamp' => $now ];
    }

    $preferences = iarf_notification_get_preferences( $user_id, false );
    $window = iarf_digest_window( $user_id, $run_frequency, $now );
    $sections = [];
    $relevant = false;

    $include_network = ( $preferences['network_digest_frequency'] ?? 'never' ) === $run_frequency;
    $include_messages = ( $preferences['messages']['email_frequency'] ?? 'none' ) === $run_frequency;
    if ( $include_network || $include_messages ) $relevant = true;

    if ( $include_messages ) {
        $added = iarf_digest_add_section( $sections, 'Unread Messages', iarf_render_digest_unread_messages( $user_id, $window ) );
        if ( is_wp_error( $added ) ) return $added;
    }

    $group_ids = [];
    $global_email_frequency = $preferences['email_frequency'] ?? 'none';
    $may_include_groups = 'none' !== $global_email_frequency && $global_email_frequency === $run_frequency;
    if ( ! $may_include_groups && 'none' !== $global_email_frequency ) {
        foreach ( (array) ( $preferences['groups'] ?? [] ) as $group_override ) {
            if ( ( $group_override['email_frequency'] ?? 'inherit' ) === $run_frequency ) {
                $may_include_groups = true;
                break;
            }
        }
    }
    if ( $may_include_groups && ! function_exists( 'groups_get_user_groups' ) ) {
        return new WP_Error( 'digest_groups_unavailable', 'BuddyPress groups are unavailable.' );
    }
    if ( $may_include_groups ) {
        $wpdb->last_error = '';
        $group_result = groups_get_user_groups( $user_id );
        if ( is_wp_error( $group_result ) || $wpdb->last_error ) {
            return new WP_Error( 'digest_group_membership_query_failed', 'Could not query the recipient groups.' );
        }
        foreach ( (array) ( $group_result['groups'] ?? [] ) as $group_id ) {
            $channels = function_exists( 'iarf_notification_resolve_channel_preferences_from_preferences' )
                ? iarf_notification_resolve_channel_preferences_from_preferences( $preferences, (int) $group_id )
                : iarf_notification_resolve_channel_preferences( $user_id, (int) $group_id );
            if ( ( $channels['email_frequency'] ?? 'none' ) === $run_frequency ) $group_ids[] = (int) $group_id;
        }
    }
    $group_ids = array_values( array_unique( array_filter( $group_ids ) ) );
    if ( $group_ids ) {
        $relevant = true;
        $added = iarf_digest_add_section( $sections, 'Upcoming Group Meetings', iarf_render_digest_upcoming_group_meetings( $group_ids, $user_id, $now, iarf_get_next_digest_timestamp( $run_frequency, $now ) ) );
        if ( is_wp_error( $added ) ) return $added;
        $added = iarf_digest_add_section( $sections, 'Group Activity', iarf_render_digest_group_activity( $group_ids, $user_id, $window ) );
        if ( is_wp_error( $added ) ) return $added;
    }

    $may_include_courses = $include_network || (
        'none' !== $global_email_frequency
        && in_array( $run_frequency, (array) ( $preferences['courses'] ?? [] ), true )
    );
    $courses = $may_include_courses ? iarf_digest_courses_for_user( $user_id ) : [];
    if ( is_wp_error( $courses ) ) return $courses;
    $course_digest_ids = [];
    $upcoming_course_ids = [];
    foreach ( $courses as $course_id => $course ) {
        $course_id = (int) $course_id;
        $course_preference = function_exists( 'iarf_notification_get_course_frequency' )
            ? iarf_notification_get_course_frequency( $preferences, $course_id )
            : ( $preferences['courses'][ $course_id ] ?? 'all_posts' );
        if ( 'none' !== ( $preferences['email_frequency'] ?? 'none' ) && $course_preference === $run_frequency ) {
            $course_digest_ids[] = $course_id;
        }
        if ( iarf_digest_course_session_frequency( $preferences, $course_id ) === $run_frequency ) {
            $upcoming_course_ids[] = $course_id;
        }
    }
    if ( $course_digest_ids || $upcoming_course_ids ) $relevant = true;

    if ( $upcoming_course_ids ) {
        $added = iarf_digest_add_section( $sections, 'Upcoming Course Sessions', iarf_render_digest_upcoming_course_sessions( $upcoming_course_ids, $user_id, $now, iarf_get_next_digest_timestamp( $run_frequency, $now ) ) );
        if ( is_wp_error( $added ) ) return $added;
    }
    if ( $course_digest_ids ) {
        $added = iarf_digest_add_section( $sections, 'Course Activity', iarf_render_digest_course_activity( $course_digest_ids, $courses, $user_id, $window ) );
        if ( is_wp_error( $added ) ) return $added;
    }

    if ( $include_network ) {
        $network_sources = [
            'Main Feed Activity' => 'iarf_render_digest_main_activity',
            'New Members' => 'iarf_render_digest_new_users',
            'New Courses' => 'iarf_render_digest_new_courses',
            'New Events' => 'iarf_render_digest_new_events',
            'New Library Items' => 'iarf_render_digest_library_items',
            'New Website Posts' => 'iarf_render_digest_website_posts',
            iarf_digest_news_section_title() => 'iarf_render_digest_news_items',
        ];
        foreach ( $network_sources as $title => $callback ) {
            $result = in_array( $title, [ 'New Library Items', 'New Website Posts', iarf_digest_news_section_title() ], true )
                ? $callback( $window )
                : $callback( $user_id, $window );
            $added = iarf_digest_add_section( $sections, $title, $result );
            if ( is_wp_error( $added ) ) return $added;
        }
    }

    $order = [
        'Unread Messages',
        'Upcoming Group Meetings',
        'Upcoming Course Sessions',
        'Main Feed Activity',
        'Group Activity',
        'Course Activity',
        'New Members',
        'New Courses',
        'New Events',
        'New Library Items',
        'New Website Posts',
        iarf_digest_news_section_title(),
    ];
    $ordered_sections = [];
    foreach ( $order as $title ) if ( isset( $sections[ $title ] ) ) $ordered_sections[ $title ] = $sections[ $title ];

    return [
        'relevant' => $relevant,
        'sections' => $ordered_sections,
        'user' => $user,
        'preferences' => $preferences,
        'window' => $window,
        'run_frequency' => $run_frequency,
        'run_timestamp' => $now,
    ];
}

function iarf_digest_frequency_label( $frequency ) {
    $frequency = sanitize_key( (string) $frequency );
    if ( 'threedays' === $frequency ) return __( '3-Day', 'iarf-network' );
    if ( 'daily' === $frequency ) return __( 'Daily', 'iarf-network' );
    if ( 'weekly' === $frequency ) return __( 'Weekly', 'iarf-network' );
    return ucfirst( $frequency );
}

function iarf_render_digest_email( $payload ) {
    $user = $payload['user'];
    $frequency = $payload['run_frequency'];
    /* translators: 1: organisation name, 2: digest frequency such as Daily. */
    $subject = sprintf( __( 'Your %1$s summary (%2$s)', 'iarf-network' ), iarf_digest_email_organisation_name(), iarf_digest_frequency_label( $frequency ) );
    $brand = function_exists( 'iarf_email_effective_brand' ) ? iarf_email_effective_brand() : [];
    $settings_url = esc_url( ! empty( $brand['preference_center_url'] )
        ? $brand['preference_center_url']
        : home_url( '/network/members/me/settings/notifications' ) );
    $display_name = esc_html( $user->display_name ?: $user->user_login );
    $settings_link_text = "<a href='{$settings_url}' style='color:#1D4ED8; font-weight:700; text-decoration:underline;'>" . esc_html( __( 'Notification Settings', 'iarf-network' ) ) . '</a>';
    /* translators: %s: the Notification Settings link. */
    $about_text = sprintf( __( 'Its sections follow your Network, group, course, and message preferences. Change how often you receive these at any time in %s.', 'iarf-network' ), $settings_link_text );
    /* translators: %s: recipient display name. */
    $greeting = sprintf( __( 'Hi %s, here are your latest updates and upcoming commitments.', 'iarf-network' ), $display_name );
    $body_html = "
        <div style='background-color:#EFF6FF; border-left:4px solid #3B82F6; padding:14px 16px; margin:0 0 24px; color:#1E3A8A; font-size:14px; line-height:1.55;'>
            <strong>" . esc_html( __( 'About this digest:', 'iarf-network' ) ) . "</strong> {$about_text}
        </div>
        <p style='font-size:16px; color:#374151; margin:0 0 22px;'>{$greeting}</p>";

    foreach ( $payload['sections'] as $title => $content ) {
        $section_title = esc_html( iarf_digest_section_display_title( $title ) );
        $body_html .= "
            <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='width:100%; border-collapse:separate; margin:0 0 20px; background:#ffffff; border:1px solid #E5E7EB; border-radius:8px;'>
                <tr>
                    <td style='padding:20px;'>
                        <h2 style='margin:0 0 16px; padding:0 0 8px; font-size:16px; line-height:1.3; color:#111827; border-bottom:2px solid " . IARF_Email_Brand::accent_colour() . ";'>{$section_title}</h2>
                        {$content}
                    </td>
                </tr>
            </table>";
    }

    $full_html = iarf_get_email_template( [
        'title' => $subject,
        /* translators: %s: organisation name. */
        'preheader' => sprintf( __( 'Unread messages, upcoming commitments, and new %s updates.', 'iarf-network' ), iarf_digest_email_organisation_name() ),
        'header_label' => __( 'Network summary', 'iarf-network' ),
        'content' => $body_html,
        'footer_link' => $settings_url,
        'footer_text' => __( 'Manage Notification Settings', 'iarf-network' ),
    ] );

    return [ 'subject' => $subject, 'html' => $full_html ];
}

function iarf_digest_update_monotonic_user_timestamp( $user_id, $key, $timestamp ) {
    $user_id = (int) $user_id;
    $key = sanitize_key( (string) $key );
    $timestamp = (int) $timestamp;
    $maximum_reasonable_timestamp = time() + ( 5 * MINUTE_IN_SECONDS );
    if ( $user_id <= 0 || '' === $key || $timestamp <= 0 || $timestamp > $maximum_reasonable_timestamp ) return false;

    // Conditional metadata updates prevent an older delayed retry from
    // overwriting the checkpoint written by a newer digest run.
    for ( $attempt = 0; $attempt < 3; $attempt++ ) {
        $current_raw = get_user_meta( $user_id, $key, true );
        $current = (int) $current_raw;

        // Repair a checkpoint made unusable by clock skew or corrupt metadata.
        // The compare-and-swap keeps this safe when another worker advances it.
        if ( $current > $maximum_reasonable_timestamp ) {
            if ( false !== update_user_meta( $user_id, $key, $timestamp, $current_raw ) ) return true;
            continue;
        }

        if ( $current >= $timestamp ) return true;

        if ( '' === $current_raw ) {
            if ( add_user_meta( $user_id, $key, $timestamp, true ) ) return true;
        } elseif ( false !== update_user_meta( $user_id, $key, $timestamp, $current_raw ) ) {
            return (int) get_user_meta( $user_id, $key, true ) >= $timestamp;
        }
    }

    return (int) get_user_meta( $user_id, $key, true ) >= $timestamp;
}

function iarf_digest_update_checkpoint( $user_id, $frequency, $timestamp ) {
    return iarf_digest_update_monotonic_user_timestamp(
        $user_id,
        'iarf_digest_checkpoint_' . sanitize_key( (string) $frequency ),
        $timestamp
    );
}

/**
 * Compile and deliver one recipient email. Return values intentionally match
 * the worker contract: true=complete, null=no mail required, false=retry.
 */
function iarf_compile_and_send_digest( $user_id, $run_frequency, $run_timestamp = 0 ) {
    return IARF_Mail_Locale::in_locale( (int) $user_id, static function() use ( $user_id, $run_frequency, $run_timestamp ) {
        $payload = iarf_build_digest_payload( $user_id, $run_frequency, $run_timestamp );
        if ( is_wp_error( $payload ) ) {
            iarf_digest_log( 'Payload construction failed.', [
                'user_id' => $user_id,
                'frequency' => $run_frequency,
                'error_code' => $payload->get_error_code(),
            ] );
            return false;
        }
        if ( empty( $payload['relevant'] ) ) return null;

        $now = (int) $payload['run_timestamp'];
        if ( empty( $payload['sections'] ) ) {
            return iarf_digest_update_checkpoint( $user_id, $run_frequency, $now ) ? null : false;
        }

        $user = $payload['user'];
        if ( ! is_email( $user->user_email ) ) {
            iarf_digest_log( 'Recipient has no valid email address.', [ 'user_id' => $user_id, 'frequency' => $run_frequency ] );
            return null;
        }

        $rendered = iarf_render_digest_email( $payload );
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
        // The immutable run timestamp is shared by every retry but remains unique
        // if an operator intentionally starts a second run on the same date.
        $source_id = $now;

        $sent = iarf_notification_deliver_once(
            'digest_' . sanitize_key( $run_frequency ),
            $source_id,
            (int) $user_id,
            'email',
            function() use ( $user, $rendered, $headers, $user_id ) {
                if ( ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) {
                    error_log( 'Email delivery kernel unavailable; digest was not submitted.' );
                    return false;
                }
                return IARF_Email_Delivery_Service::dispatch( new IARF_Outbound_Email( [
                    'stream' => 'digest',
                    'to' => $user->user_email,
                    'subject' => $rendered['subject'],
                    'html' => $rendered['html'],
                    'headers' => $headers,
                    'recipient_user_id' => (int) $user_id,
                    'media' => [ 'digest' => true ],
                ] ) );
            }
        );
        if ( ! $sent ) return false;

        if ( ! iarf_digest_update_checkpoint( $user_id, $run_frequency, $now ) ) {
            iarf_digest_log( 'Delivery succeeded but its checkpoint could not be persisted.', [ 'user_id' => $user_id, 'frequency' => $run_frequency ] );
            return false;
        }
        iarf_digest_update_monotonic_user_timestamp( $user_id, 'iarf_last_digest_sent_' . sanitize_key( $run_frequency ), $now );
        iarf_digest_update_monotonic_user_timestamp( $user_id, 'iarf_last_digest_sent', $now );
        /** Fires after a digest e-mail has been sent to a member. */
        do_action( 'iarf_digest_sent', (int) $user_id, $run_frequency, array_keys( $payload['sections'] ), $now );
        return true;
    } );
}

/**
 * Convert rich HTML to excerpt text without gluing adjacent paragraphs, list
 * items, table cells, or headings together.
 */
function iarf_digest_plain_text( $content ) {
    $content = (string) $content;
    if ( function_exists( 'wp_unslash' ) ) $content = wp_unslash( $content );
    if ( function_exists( 'strip_shortcodes' ) ) $content = strip_shortcodes( $content );
    $content = preg_replace( '/<\s*br\s*\/?\s*>/iu', ' ', $content );
    $content = preg_replace( '/<\/?(?:p|div|li|ul|ol|h[1-6]|blockquote|tr|td|th|section|article|figure|figcaption)\b[^>]*>/iu', ' ', $content );
    $content = wp_strip_all_tags( (string) $content, true );
    $content = html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $content = str_replace( [ '&nbsp;', "\xC2\xA0" ], ' ', $content );
    $normalized = preg_replace( '/[\s\p{Z}]+/u', ' ', $content );
    return trim( null === $normalized ? $content : $normalized );
}

function iarf_digest_excerpt( $content, $limit = 250 ) {
    $text = iarf_digest_plain_text( $content );
    $limit = max( 20, (int) $limit );
    $length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
    if ( $length <= $limit ) return $text;

    $excerpt = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
    $space = function_exists( 'mb_strrpos' ) ? mb_strrpos( $excerpt, ' ' ) : strrpos( $excerpt, ' ' );
    if ( false !== $space && $space >= (int) ( $limit * 0.65 ) ) {
        $excerpt = function_exists( 'mb_substr' ) ? mb_substr( $excerpt, 0, $space ) : substr( $excerpt, 0, $space );
    }
    return rtrim( $excerpt, " \t\n\r\0\x0B.,;:-" ) . '…';
}

/** The recipient's zone for message times (Calendar, last visit, else UTC). */
function iarf_digest_user_timezone( $user_id ) {
    $name = function_exists( 'iarf_member_message_timezone' )
        ? iarf_member_message_timezone( (int) $user_id )['zone']
        : 'UTC';
    try {
        return new DateTimeZone( $name );
    } catch ( Exception $error ) {
        return new DateTimeZone( 'UTC' );
    }
}

function iarf_format_digest_time( $utc_value, $user_id ) {
    try {
        $utc = new DateTimeImmutable( (string) $utc_value, new DateTimeZone( 'UTC' ) );
        $local = $utc->setTimezone( iarf_digest_user_timezone( $user_id ) );
        $format = function_exists( '_x' )
            ? _x( 'D, M j, Y g:i A T', 'digest date and time', 'iarf-network' )
            : 'D, M j, Y g:i A T';
        $label = function_exists( 'wp_date' )
            ? wp_date( $format, $local->getTimestamp(), $local->getTimezone() )
            : $local->format( $format );
        if ( 'UTC' !== $local->getTimezone()->getName() ) {
            $utc_format = function_exists( '_x' )
                ? _x( 'g:i A', 'digest time shown beside UTC', 'iarf-network' )
                : 'g:i A';
            $utc_label = function_exists( 'wp_date' )
                ? wp_date( $utc_format, $utc->getTimestamp(), new DateTimeZone( 'UTC' ) )
                : $utc->format( $utc_format );
            $label .= ' (' . $utc_label . ' UTC)';
        }
        return $label;
    } catch ( Exception $error ) {
        return sanitize_text_field( (string) $utc_value ) . ' UTC';
    }
}

function iarf_render_digest_subsection( $title, $content ) {
    if ( empty( $content ) ) return '';
    $title = esc_html( $title ?: __( 'Updates', 'iarf-network' ) );
    return "
        <div style='margin:0 0 22px;'>
            <div style='font-size:14px; font-weight:700; color:#111827; margin:0 0 12px; padding:0 0 6px; border-bottom:1px solid #E5E7EB;'>{$title}</div>
            {$content}
        </div>";
}

/**
 * Render a compact, email-client-safe continuation link for a truncated
 * digest section. Counts must describe only items already proven visible to
 * the recipient. When the source query was itself capped, the copy explicitly
 * identifies the count as a lower bound.
 */
function iarf_render_digest_more_link( $hidden_count, $url, $link_label, $is_lower_bound = false ) {
    $hidden_count = max( 0, (int) $hidden_count );
    if ( 0 === $hidden_count ) return '';

    $url = esc_url( (string) $url );
    $link_label = esc_html( (string) $link_label );
    $count_label = function_exists( 'number_format_i18n' ) ? number_format_i18n( $hidden_count ) : number_format( $hidden_count );
    /* translators: %s: formatted count of hidden items. */
    $more_label = $is_lower_bound
        ? sprintf( _n( 'And at least %s more', 'And at least %s more', $hidden_count, 'iarf-network' ), $count_label )
        : sprintf( _n( 'And %s more', 'And %s more', $hidden_count, 'iarf-network' ), $count_label );
    $link_html = $url && $link_label
        ? " <a href='{$url}' style='color:" . IARF_Email_Brand::accent_colour() . "; font-weight:700; text-decoration:none;'>{$link_label} &rarr;</a>"
        : '';

    return "<div style='margin:4px 0 14px; padding:10px 12px; background:#EFF6FF; border-radius:6px; color:#374151; font-size:13px; line-height:1.45;'><strong>{$more_label}</strong>{$link_html}</div>";
}

function iarf_render_digest_item_card( $args ) {
    $title = esc_html( (string) ( $args['title'] ?? '' ) );
    $url = esc_url( (string) ( $args['url'] ?? '' ) );
    $badge = esc_html( (string) ( $args['badge'] ?? '' ) );
    $meta = esc_html( (string) ( $args['meta'] ?? '' ) );
    $excerpt = esc_html( (string) ( $args['excerpt'] ?? '' ) );
    $image_url = esc_url( (string) ( $args['image_url'] ?? '' ) );
    $attachment_id = absint( $args['attachment_id'] ?? 0 );
    $attachment_attr = $attachment_id ? " data-iarf-attachment-id='{$attachment_id}'" : '';
    $crop = $args['image_position'] ?? null;
    $crop_style = '';
    if ( is_array( $crop ) ) {
        $crop_x = min( 100, max( 0, (float) ( $crop['x'] ?? 50 ) ) );
        $crop_y = min( 100, max( 0, (float) ( $crop['y'] ?? 50 ) ) );
        $crop_style = " object-position:{$crop_x}% {$crop_y}%;";
    }
    $title_html = $url
        ? "<a href='{$url}' style='color:#111827; text-decoration:none; font-weight:700;'>{$title}</a>"
        : "<span style='color:#111827; font-weight:700;'>{$title}</span>";
    $badge_html = $badge ? "<div style='font-size:10px; color:#1E40AF; text-transform:uppercase; letter-spacing:0.35px; font-weight:700; margin:0 0 4px;'>{$badge}</div>" : '';
    $meta_html = $meta ? "<div style='font-size:12px; color:#6B7280; margin-top:4px;'>{$meta}</div>" : '';
    $excerpt_html = $excerpt ? "<div style='font-size:13px; color:#4B5563; line-height:1.5; margin-top:8px;'>{$excerpt}</div>" : '';
    $link_html = $url ? "<div style='font-size:12px; margin-top:8px;'><a href='{$url}' style='color:" . IARF_Email_Brand::accent_colour() . "; text-decoration:none; font-weight:700;'>" . esc_html( __( 'Open', 'iarf-network' ) ) . " &rarr;</a></div>" : '';
    $image_html = '';
    if ( $image_url ) {
        $image_open = $url ? "<a href='{$url}' style='display:block; text-decoration:none;'>" : '';
        $image_close = $url ? '</a>' : '';
        $image_html = "
            <td width='96' valign='top' style='width:96px; padding-left:14px;'>
                {$image_open}
                    <img{$attachment_attr} src='{$image_url}' width='96' alt='' style='display:block; width:96px; max-width:96px; height:auto; max-height:96px; border:0; border-radius:6px; object-fit:cover;{$crop_style}' />
                {$image_close}
            </td>";
    }

    return "
        <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='width:100%; border-collapse:collapse; margin:0 0 14px; padding:0 0 14px; border-bottom:1px solid #E5E7EB;'>
            <tr>
                <td valign='top' style='padding:0;'>
                    {$badge_html}
                    <div style='font-size:15px; line-height:1.35;'>{$title_html}</div>
                    {$meta_html}{$excerpt_html}{$link_html}
                </td>
                {$image_html}
            </tr>
        </table>";
}

function iarf_render_digest_unread_messages( $user_id, $window ) {
    global $wpdb;
    $messages = $wpdb->get_results( $wpdb->prepare(
        "SELECT m.id, m.thread_id, m.sender_id, m.content, m.type, m.created_at, u.display_name AS sender_name, t.subject
         FROM {$wpdb->prefix}iarf_chat_participants p
         INNER JOIN {$wpdb->prefix}iarf_chat_messages m ON m.thread_id = p.thread_id
         LEFT JOIN {$wpdb->users} u ON u.ID = m.sender_id
         INNER JOIN {$wpdb->prefix}iarf_chat_threads t ON t.id = m.thread_id
         WHERE p.user_id = %d
           AND COALESCE(p.is_deleted, 0) = 0
           AND m.sender_id <> %d
           AND m.created_at > COALESCE(NULLIF(p.last_read_at, '0000-00-00 00:00:00'), '1970-01-01 00:00:00')
           AND m.created_at > %s
           AND m.created_at <= %s
         ORDER BY m.created_at DESC, m.id DESC
         LIMIT %d",
        $user_id,
        $user_id,
        $window['start_sql'],
        $window['end_sql'],
        60
    ) );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_message_query_failed', 'Could not query unread messages.' );
    if ( empty( $messages ) ) return null;

    $threads = [];
    $thread_order = [];
    foreach ( $messages as $message ) {
        $thread_id = (int) $message->thread_id;
        if ( ! isset( $threads[ $thread_id ] ) ) {
            $threads[ $thread_id ] = [];
            $thread_order[] = $thread_id;
        }
        $threads[ $thread_id ][] = $message;
    }

    $html = '';
    $rendered_messages = 0;
    $show_text = iarf_member_shows_message_text( $user_id );
    foreach ( array_slice( $thread_order, 0, 8 ) as $thread_id ) {
        $thread_messages = array_reverse( $threads[ $thread_id ] );
        $first = reset( $thread_messages );
        $thread_title = iarf_digest_excerpt( $first->subject ?: __( 'Conversation', 'iarf-network' ), 120 );
        $thread_title = esc_html( $thread_title ?: __( 'Conversation', 'iarf-network' ) );
        $link = esc_url( add_query_arg( 'thread_id', $thread_id, home_url( '/network/messages/' ) ) );
        $html .= "<div style='margin:0 0 20px;'><div style='font-size:13px; font-weight:700; margin:0 0 10px;'><a href='{$link}' style='color:" . IARF_Email_Brand::accent_colour() . "; text-decoration:none;'>{$thread_title} &rarr;</a></div>";

        foreach ( array_slice( $thread_messages, -3 ) as $message ) {
            $sender = esc_html( iarf_digest_plain_text( $message->sender_name ) ?: __( 'Member', 'iarf-network' ) );
            $time = esc_html( iarf_format_digest_time( $message->created_at, $user_id ) );
            $content_text = $show_text ? ( IARF_Messaging_Notice::plain_row( (string) $message->type, $message->content ) ?? iarf_digest_excerpt( IARF_Quote_Heading::for_mail( (string) $message->content ), 500 ) ) : '';
            if ( '' === $content_text ) $content_text = 'text' === (string) $message->type ? __( 'Open the conversation to read this message.', 'iarf-network' ) : __( 'Sent an attachment.', 'iarf-network' );
            $content = esc_html( $content_text );
            $html .= "
                <div style='background:#F9FAFB; border-left:3px solid #D1D5DB; padding:12px 14px; margin:0 0 8px;'>
                    <div style='font-size:12px; font-weight:700; color:#111827; margin:0 0 4px;'>{$sender} <span style='font-weight:400; color:#4B5563;'>&bull; {$time}</span></div>
                    <div style='font-size:14px; color:#374151; line-height:1.5;'>{$content}</div>
                </div>";
            $rendered_messages++;
        }
        $html .= '</div>';
    }
    if ( count( $messages ) > $rendered_messages ) {
        $inbox = esc_url( home_url( '/network/messages/' ) );
        $html .= iarf_render_digest_more_link(
            count( $messages ) - $rendered_messages,
            $inbox,
            __( 'Open your inbox', 'iarf-network' ),
            count( $messages ) >= 60
        );
    }
    return $html;
}

function iarf_digest_query_activities( $args, $window, &$query_meta = null ) {
    global $wpdb;
    if ( ! function_exists( 'bp_activity_get' ) ) return new WP_Error( 'digest_activity_unavailable', 'BuddyPress activity is unavailable.' );
    $args['date_query'] = iarf_digest_date_query( $window );
    $wpdb->last_error = '';
    // What an approved member can see, whoever runs the digest job.
    $result = iarf_notification_read_as_member( static fn() => bp_activity_get( $args ) );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_activity_query_failed', 'Could not query activity.' );
    if ( ! is_array( $result ) || ! isset( $result['activities'] ) ) return new WP_Error( 'digest_activity_query_failed', 'Could not query activity.' );
    $activities = (array) $result['activities'];
    $loaded = count( $activities );
    $total = isset( $result['total'] ) && is_numeric( $result['total'] )
        ? max( $loaded, (int) $result['total'] )
        : null;
    $requested_page_size = max( 0, (int) ( $args['per_page'] ?? 0 ) );
    $has_more = ! empty( $result['has_more_items'] )
        || ( null !== $total && $total > $loaded )
        || ( null === $total && $requested_page_size > 0 && $loaded >= $requested_page_size );
    $query_meta = [
        'loaded' => $loaded,
        'total' => $total,
        'complete' => ! $has_more,
    ];
    return $activities;
}

function iarf_render_digest_main_activity( $user_id, $window ) {
    $query_meta = [];
    $activities = iarf_digest_query_activities( [
        'per_page' => 50,
        'show_hidden' => false,
        'filter' => [
            'object' => [ 'activity', 'profile' ],
            'action' => [ 'activity_update', 'new_scheduling_poll', 'iarf_poll', 'activity_share' ],
        ],
    ], $window, $query_meta );
    if ( is_wp_error( $activities ) ) return $activities;
    return iarf_render_digest_activity_list( $activities, $user_id, [
        'exclude_course_activity' => true,
        'limit' => 10,
        'more_url' => home_url( '/network/activity/' ),
        'more_label' => __( 'Open the feed', 'iarf-network' ),
        'source_complete' => ! empty( $query_meta['complete'] ),
    ] );
}

function iarf_render_digest_group_activity( $group_ids, $user_id, $window ) {
    global $wpdb;

    $group_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $group_ids ) ) ) );
    if ( empty( $group_ids ) ) return null;

    $query_meta = [];
    $activities = iarf_digest_query_activities( [
        'per_page' => 100,
        'show_hidden' => true,
        'filter' => [
            'object' => 'groups',
            'primary_id' => $group_ids,
            'action' => [ 'activity_update', 'activity_share', 'new_scheduling_poll', 'iarf_poll', 'iarf_cal_new_event' ],
        ],
    ], $window, $query_meta );
    if ( is_wp_error( $activities ) ) return $activities;

    $by_group = [];
    $group_order = [];
    $allowed_groups = array_fill_keys( $group_ids, true );
    foreach ( $activities as $activity ) {
        $group_id = (int) $activity->item_id;
        if ( ! isset( $allowed_groups[ $group_id ] ) ) continue;
        $is_projection = iarf_digest_activity_is_occurrence_projection( $activity );
        if ( is_wp_error( $is_projection ) ) return $is_projection;
        if ( $is_projection ) continue;
        if ( ! isset( $by_group[ $group_id ] ) ) {
            $by_group[ $group_id ] = [];
            $group_order[] = $group_id;
        }
        $by_group[ $group_id ][] = $activity;
    }

    $subsections = [];
    foreach ( $group_order as $group_id ) {
        $wpdb->last_error = '';
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_group_query_failed', 'Could not query a digest group.' );
        if ( ! $group || empty( $group->id ) ) continue;
        $group_url = home_url( '/network/groups/' . rawurlencode( $group->slug ) . '/' );
        $content = iarf_render_digest_activity_list( $by_group[ $group_id ], $user_id, [
            'limit' => 4,
            'more_url' => $group_url,
            'more_label' => __( 'Open the group', 'iarf-network' ),
            'source_complete' => ! empty( $query_meta['complete'] ),
        ] );
        if ( is_wp_error( $content ) ) return $content;
        if ( ! $content ) continue;
        $subsections[] = iarf_render_digest_subsection( $group->name, $content );
    }

    $html = implode( '', array_slice( $subsections, 0, 8 ) );
    $html .= iarf_render_digest_more_link(
        max( 0, count( $subsections ) - 8 ),
        home_url( '/network/groups/' ),
        __( 'Open your groups', 'iarf-network' ),
        empty( $query_meta['complete'] )
    );
    return $html ?: null;
}

function iarf_digest_activity_course_ids( $activity_id ) {
    global $wpdb;
    $wpdb->last_error = '';
    $course_ids = IARF_Course_Tags::course_ids( bp_activity_get_meta( (int) $activity_id, 'iarf_activity_tags', true ) );
    return array_values( array_filter( $course_ids ) );
}

function iarf_digest_activity_has_course_tag( $activity_id ) {
    return ! empty( iarf_digest_activity_course_ids( $activity_id ) );
}

function iarf_digest_activity_is_occurrence_projection( $activity ) {
    global $wpdb;
    if ( ! $activity || ! in_array( (string) ( $activity->type ?? '' ), [ 'iarf_cal_new_event', 'iarf_cal_new_event_sitewide' ], true ) ) return false;
    if ( ! class_exists( 'IARF_Cal_Database' ) ) return false;

    $event_id = (int) ( $activity->secondary_item_id ?? 0 );
    if ( $event_id <= 0 ) return false;
    $event = IARF_Cal_Database::get_event( $event_id );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_event_query_failed', 'Could not query an activity event.' );
    return $event && in_array( (string) ( $event->source_type ?? '' ), [ 'iarf_lms', 'iarf_meeting' ], true );
}

function iarf_render_digest_course_activity( $course_ids, $courses, $user_id, $window ) {
    global $wpdb;
    $course_ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ) ) ) );
    if ( empty( $course_ids ) ) return null;
    $pattern = '(^|,)course-(' . implode( '|', $course_ids ) . ')(,|$)';
    $query_meta = [];
    $activities = iarf_digest_query_activities( [
        'per_page' => 100,
        'show_hidden' => true,
        'meta_query' => [
            [ 'key' => 'iarf_activity_tags', 'value' => $pattern, 'compare' => 'REGEXP' ],
        ],
    ], $window, $query_meta );
    if ( is_wp_error( $activities ) ) return $activities;
    if ( $wpdb->last_error ) return new WP_Error( 'digest_course_activity_query_failed', 'Could not query course activity.' );

    $allowed = array_fill_keys( $course_ids, true );
    $by_course = [];
    $order = [];
    foreach ( $activities as $activity ) {
        $is_projection = iarf_digest_activity_is_occurrence_projection( $activity );
        if ( is_wp_error( $is_projection ) ) return $is_projection;
        if ( $is_projection ) continue;
        $activity_course_ids = iarf_digest_activity_course_ids( $activity->id );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_course_tag_query_failed', 'Could not query course activity tags.' );
        foreach ( $activity_course_ids as $course_id ) {
            if ( ! isset( $allowed[ $course_id ] ) ) continue;
            if ( ! isset( $by_course[ $course_id ] ) ) {
                $by_course[ $course_id ] = [];
                $order[] = $course_id;
            }
            $by_course[ $course_id ][] = $activity;
        }
    }

    $subsections = [];
    foreach ( $order as $course_id ) {
        $course = $courses[ $course_id ] ?? null;
        $title = $course && ! empty( $course->title ) ? $course->title : __( 'Course updates', 'iarf-network' );
        $course_url = class_exists( 'IARF_LMS_Permalink_Service' ) && $course
            ? IARF_LMS_Permalink_Service::course_url( $course )
            : home_url( '/network/courses/' . $course_id . '/' );
        $content = iarf_render_digest_activity_list( $by_course[ $course_id ], $user_id, [
            'limit' => 4,
            'more_url' => $course_url,
            'more_label' => __( 'Open the course', 'iarf-network' ),
            'source_complete' => ! empty( $query_meta['complete'] ),
        ] );
        if ( is_wp_error( $content ) ) return $content;
        if ( ! $content ) continue;
        $subsections[] = iarf_render_digest_subsection( $title, $content );
    }

    $html = implode( '', array_slice( $subsections, 0, 8 ) );
    $html .= iarf_render_digest_more_link(
        max( 0, count( $subsections ) - 8 ),
        home_url( '/network/courses/' ),
        __( 'Open your courses', 'iarf-network' ),
        empty( $query_meta['complete'] )
    );
    return $html ?: null;
}

function iarf_render_digest_new_users( $viewer_id, $window ) {
    global $wpdb;
    $users = $wpdb->get_results( $wpdb->prepare(
        "SELECT u.ID, u.user_login, u.user_nicename, u.user_registered, u.display_name,
                NULLIF(approved.meta_value, '') AS approved_at,
                COALESCE(NULLIF(approved.meta_value, ''), u.user_registered) AS member_since
         FROM {$wpdb->users} u
         LEFT JOIN {$wpdb->usermeta} approval_status
           ON approval_status.umeta_id = (
                SELECT MAX(status_meta.umeta_id)
                FROM {$wpdb->usermeta} status_meta
                WHERE status_meta.user_id = u.ID AND status_meta.meta_key = %s
           )
         LEFT JOIN {$wpdb->usermeta} approved
           ON approved.umeta_id = (
                SELECT MAX(approved_meta.umeta_id)
                FROM {$wpdb->usermeta} approved_meta
                WHERE approved_meta.user_id = u.ID AND approved_meta.meta_key = %s
           )
         WHERE u.ID <> %d
           AND u.user_status = 0
           AND COALESCE(NULLIF(approval_status.meta_value, ''), 'approved') = 'approved'
           AND (
                (NULLIF(approved.meta_value, '') IS NOT NULL AND approved.meta_value > %s AND approved.meta_value <= %s)
                OR
                (NULLIF(approved.meta_value, '') IS NULL AND u.user_registered > %s AND u.user_registered <= %s)
           )
         ORDER BY member_since DESC, u.ID DESC
         LIMIT %d",
        'iarf_approval_status',
        'iarf_approved_at',
        (int) $viewer_id,
        $window['start_sql'],
        $window['end_sql'],
        $window['start_sql'],
        $window['end_sql'],
        50
    ) );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_new_member_query_failed', 'Could not query new members.' );
    if ( empty( $users ) ) return null;

    $html = "<p style='margin:0 0 14px; color:#4B5563; font-size:14px;'>" . esc_html( __( 'New members since your last summary email.', 'iarf-network' ) ) . "</p>";
    $html .= "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='width:100%; border-collapse:collapse;'>";
    foreach ( array_slice( $users, 0, 6 ) as $user ) {
        $name_raw = $user->display_name ?: $user->user_login;
        $name = esc_html( $name_raw );
        $joined_timestamp = strtotime( $user->member_since . ' UTC' );
        $joined = esc_html( wp_date( get_option( 'date_format' ), $joined_timestamp, iarf_digest_user_timezone( $viewer_id ) ) );
        $joined_label = $user->approved_at ? __( 'Approved', 'iarf-network' ) : __( 'Joined', 'iarf-network' );
        $profile_url = esc_url( home_url( '/network/members/' . rawurlencode( $user->user_nicename ) . '/' ) );
        $avatar_url = esc_url( get_avatar_url( $user->ID, [ 'size' => 80 ] ) );
        $html .= "
            <tr>
                <td width='48' valign='top' style='width:48px; padding:0 12px 12px 0;'><a href='{$profile_url}'><img src='{$avatar_url}' width='40' height='40' alt='' style='display:block; width:40px; height:40px; border-radius:20px; border:0;' /></a></td>
                <td valign='top' style='padding:0 0 12px; border-bottom:1px solid #F3F4F6;'>
                    <div style='font-size:14px; font-weight:700; color:#111827;'>{$name}</div>
                    <div style='font-size:12px; color:#6B7280; margin-top:2px;'>{$joined_label} {$joined}</div>
                    <div style='font-size:12px; margin-top:4px;'><a href='{$profile_url}' style='color:" . IARF_Email_Brand::accent_colour() . "; font-weight:700;'>" . esc_html( __( 'View profile', 'iarf-network' ) ) . " &rarr;</a></div>
                </td>
            </tr>";
    }
    $html .= '</table>';
    if ( count( $users ) > 6 ) {
        $directory_url = esc_url( home_url( '/network/members/' ) );
        $html .= iarf_render_digest_more_link(
            count( $users ) - 6,
            $directory_url,
            __( 'Open the member directory', 'iarf-network' ),
            count( $users ) >= 50
        );
    }
    return $html;
}

function iarf_render_digest_new_courses( $viewer_id, $window ) {
    global $wpdb;
    $query_meta = [];
    $activities = iarf_digest_query_activities( [
        'per_page' => 30,
        'show_hidden' => false,
        'filter' => [ 'object' => 'iarf_rich_media', 'action' => 'new_course' ],
    ], $window, $query_meta );
    if ( is_wp_error( $activities ) ) return $activities;

    $activity_by_course = [];
    foreach ( $activities as $activity ) {
        $course_id = (int) $activity->secondary_item_id;
        if ( $course_id > 0 && ! isset( $activity_by_course[ $course_id ] ) ) $activity_by_course[ $course_id ] = $activity;
    }
    if ( empty( $activity_by_course ) ) return null;

    $course_ids = array_keys( $activity_by_course );
    $placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
    $courses = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id IN ({$placeholders}) AND status = 'published'",
        $course_ids
    ) );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_new_course_query_failed', 'Could not query new courses.' );
    $course_by_id = [];
    foreach ( (array) $courses as $course ) $course_by_id[ (int) $course->id ] = $course;

    $html = '';
    $eligible_count = 0;
    $rendered_count = 0;
    foreach ( $activity_by_course as $course_id => $activity ) {
        $course = $course_by_id[ $course_id ] ?? null;
        if ( ! $course ) continue;
        $can_view_course = ! class_exists( 'IARF_LMS_Access_Policy' ) || IARF_LMS_Access_Policy::can_view_overview( $course, $viewer_id );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_course_access_query_failed', 'Could not verify course access.' );
        if ( ! $can_view_course ) continue;
        // Public cards render the immutable published snapshot, never the
        // working draft. A draft-only title, description, or catalogue
        // image swap must not leak through email before publication, and a
        // course without a published revision is never announced.
        $snapshot_course = null;
        if ( ! empty( $course->published_revision_id ) && class_exists( 'IARF_LMS_Publication_Service' ) ) {
            $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course_id );
            if ( ! empty( $snapshot['course'] ) ) $snapshot_course = (array) $snapshot['course'];
        }
        if ( null === $snapshot_course ) continue;
        // Snapshots predating the catalogue-image scope carry no catalogue
        // keys; they fall back to their own legacy cover fields, never to
        // the working draft.
        $card_image_url = trim( (string) ( $snapshot_course['catalogue_image_url'] ?? '' ) );
        if ( '' === $card_image_url ) $card_image_url = (string) ( $snapshot_course['image_url'] ?? '' );
        $card_attachment_id = (int) ( $snapshot_course['catalogue_image_attachment_id'] ?? 0 );
        if ( $card_attachment_id < 1 ) $card_attachment_id = (int) ( $snapshot_course['image_attachment_id'] ?? 0 );
        $card_crop = [
            'x' => $snapshot_course['catalogue_image_position_x'] ?? $snapshot_course['image_position_x'] ?? 50,
            'y' => $snapshot_course['catalogue_image_position_y'] ?? $snapshot_course['image_position_y'] ?? 50,
        ];
        $eligible_count++;
        if ( $rendered_count >= 6 ) continue;
        $url = class_exists( 'IARF_LMS_Permalink_Service' ) ? IARF_LMS_Permalink_Service::course_url( (object) $snapshot_course ) : home_url( '/network/courses/' . $snapshot_course['slug'] . '/' );
        $html .= iarf_render_digest_item_card( [
            'title' => (string) ( $snapshot_course['title'] ?? $course->title ),
            'url' => $url,
            'badge' => __( 'New course', 'iarf-network' ),
            /* translators: %s: publication date. */
            'meta' => sprintf( __( 'Published %s', 'iarf-network' ), wp_date( get_option( 'date_format' ), strtotime( $activity->date_recorded . ' UTC' ), iarf_digest_user_timezone( $viewer_id ) ) ),
            'excerpt' => iarf_digest_excerpt( (string) ( $snapshot_course['description'] ?? $course->description ), 220 ),
            'image_url' => $card_image_url,
            'attachment_id' => $card_attachment_id,
            'image_position' => $card_crop,
        ] );
        $rendered_count++;
    }
    $html .= iarf_render_digest_more_link(
        max( 0, $eligible_count - $rendered_count ),
        home_url( '/network/courses/' ),
        __( 'Open the course catalogue', 'iarf-network' ),
        empty( $query_meta['complete'] )
    );
    return $html ?: null;
}

function iarf_render_digest_new_events( $viewer_id, $window ) {
    global $wpdb;
    if ( ! class_exists( 'IARF_Cal_Database' ) ) return null;
    $query_meta = [];
    $activities = iarf_digest_query_activities( [
        'per_page' => 30,
        'show_hidden' => false,
        'filter' => [ 'object' => 'activity', 'action' => 'iarf_cal_new_event_sitewide' ],
    ], $window, $query_meta );
    if ( is_wp_error( $activities ) ) return $activities;

    $html = '';
    $seen = [];
    $eligible_count = 0;
    $rendered_count = 0;
    foreach ( $activities as $activity ) {
        $event_id = (int) $activity->secondary_item_id;
        if ( $event_id <= 0 && function_exists( 'iarf_notification_get_calendar_event_id' ) ) $event_id = iarf_notification_get_calendar_event_id( $activity->content );
        if ( $event_id <= 0 || isset( $seen[ $event_id ] ) ) continue;
        $seen[ $event_id ] = true;
        $event = IARF_Cal_Database::get_event( $event_id );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_event_query_failed', 'Could not query new events.' );
        if ( ! $event || 'approved' !== $event->status ) continue;
        if ( in_array( (string) ( $event->source_type ?? '' ), [ 'iarf_lms', 'iarf_meeting' ], true ) ) continue;
        $can_view_event = ! method_exists( 'IARF_Cal_Database', 'user_can_view_event' ) || IARF_Cal_Database::user_can_view_event( $event, $viewer_id );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_event_access_query_failed', 'Could not verify event access.' );
        if ( ! $can_view_event ) continue;
        $eligible_count++;
        if ( $rendered_count >= 6 ) continue;
        $url = class_exists( 'IARF_Cal_Helpers' ) ? IARF_Cal_Helpers::get_event_url( $event ) : home_url( '/events/' . $event->slug . '/' );
        $meta = ! empty( $event->start_date ) ? iarf_format_digest_time( $event->start_date, $viewer_id ) : __( 'Date to be announced', 'iarf-network' );
        $location = trim( iarf_notification_format_calendar_event_location( $event ) );
        if ( $location ) $meta .= ' · ' . $location;
        $html .= iarf_render_digest_item_card( [
            'title' => $event->title,
            'url' => $url,
            'badge' => __( 'New event', 'iarf-network' ),
            'meta' => $meta,
            'excerpt' => iarf_digest_excerpt( $event->description, 220 ),
            'image_url' => $event->image_url,
            'attachment_id' => $event->image_id,
        ] );
        $rendered_count++;
    }
    $html .= iarf_render_digest_more_link(
        max( 0, $eligible_count - $rendered_count ),
        home_url( '/network/members/me/calendar' ),
        __( 'Open your calendar', 'iarf-network' ),
        empty( $query_meta['complete'] )
    );
    return $html ?: null;
}

function iarf_render_digest_library_items( $window ) {
    if ( ! class_exists( 'Free_Library_REST_Digest_Controller' ) || ! class_exists( 'WP_REST_Request' ) ) {
        // The legacy helper has no upper-bound parameter, so it cannot honor a
        // closed digest window during a long-running batch. Skip an unavailable
        // optional companion instead of risking duplicates.
        return null;
    }

    $controller = new Free_Library_REST_Digest_Controller();
    $html = '';
    $eligible_count = 0;
    $rendered_count = 0;
    $reached_start = false;
    for ( $page = 1; $page <= 5 && ! $reached_start; $page++ ) {
        $request = new WP_REST_Request( 'GET', '/free-library/v1/digest' );
        $request->set_param( 'after', $window['start_iso'] );
        $request->set_param( 'page', $page );
        $request->set_param( 'per_page', 20 );
        $response = $controller->get_digest_items( $request );
        if ( is_wp_error( $response ) ) return new WP_Error( 'digest_library_query_failed', $response->get_error_message() );
        if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) return new WP_Error( 'digest_library_response_invalid', 'The Library digest response is invalid.' );
        $items = (array) $response->get_data();
        if ( empty( $items ) ) break;

        foreach ( $items as $item ) {
            if ( ! is_array( $item ) || empty( $item['date_created'] ) ) return new WP_Error( 'digest_library_response_invalid', 'A Library digest item is invalid.' );
            $created = strtotime( (string) $item['date_created'] );
            if ( false === $created ) return new WP_Error( 'digest_library_response_invalid', 'A Library digest date is invalid.' );
            if ( $created > $window['end'] ) continue;
            if ( $created <= $window['start'] ) {
                $reached_start = true;
                break;
            }

            $eligible_count++;
            if ( $rendered_count >= 5 ) continue;

            $thumbnail = (string) ( $item['thumbnail_url'] ?? '' );
            $attachment_id = $thumbnail && function_exists( 'iarf_resolve_email_attachment_id' ) ? iarf_resolve_email_attachment_id( $thumbnail ) : 0;
            $meta = (string) ( $item['type'] ?? __( 'Resource', 'iarf-network' ) );
            if ( ! empty( $item['author_text'] ) ) $meta .= ' · ' . iarf_digest_plain_text( $item['author_text'] );
            $html .= iarf_render_digest_item_card( [
                'title' => $item['title'] ?? __( 'Library item', 'iarf-network' ),
                'url' => $item['permalink'] ?? '',
                'badge' => ! empty( $item['is_recommendation'] ) ? __( 'Member recommendation', 'iarf-network' ) : __( 'Library item', 'iarf-network' ),
                'meta' => $meta,
                'excerpt' => iarf_digest_excerpt( $item['description'] ?? '', 220 ),
                'image_url' => $thumbnail,
                'attachment_id' => $attachment_id,
            ] );
            $rendered_count++;
        }
    }
    $library_page_id = (int) get_option( 'free_library_page_id', 0 );
    $library_url = $library_page_id > 0 ? get_permalink( $library_page_id ) : home_url( '/' );
    if ( ! $library_url ) $library_url = home_url( '/' );
    $html .= iarf_render_digest_more_link(
        max( 0, $eligible_count - $rendered_count ),
        $library_url,
        __( 'Open the library', 'iarf-network' ),
        true
    );
    return $html ?: null;
}

function iarf_render_digest_website_posts( $window ) {
    global $wpdb;
    $posts = get_posts( [
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => 50,
        'orderby' => 'date',
        'order' => 'DESC',
        'has_password' => false,
        'ignore_sticky_posts' => true,
        'suppress_filters' => false,
        'date_query' => iarf_digest_date_query( $window, 'post_date_gmt' ),
    ] );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_website_post_query_failed', 'Could not query website posts.' );
    if ( empty( $posts ) ) return null;

    $html = '';
    foreach ( array_slice( $posts, 0, 6 ) as $post ) {
        $image_id = (int) get_post_thumbnail_id( $post );
        $image_url = $image_id ? (string) get_the_post_thumbnail_url( $post, 'medium' ) : '';
        $content = $post->post_excerpt ?: $post->post_content;
        $html .= iarf_render_digest_item_card( [
            'title' => get_the_title( $post ),
            'url' => get_permalink( $post ),
            'badge' => __( 'Website post', 'iarf-network' ),
            'meta' => get_the_date( get_option( 'date_format' ), $post ),
            'excerpt' => iarf_digest_excerpt( $content, 220 ),
            'image_url' => $image_url,
            'attachment_id' => $image_id,
        ] );
    }
    $html .= iarf_render_digest_more_link(
        max( 0, count( $posts ) - 6 ),
        home_url( '/' ),
        __( 'Open the website', 'iarf-network' ),
        count( $posts ) >= 50
    );
    return $html;
}

function iarf_render_digest_news_items( $window ) {
    global $wpdb;
    if ( ! class_exists( 'PostLib25_Digest_Controller' ) || ! class_exists( 'PostLib25_Collection_Service' ) ) return null;
    $response = ( new PostLib25_Digest_Controller() )->get_digest();
    if ( is_wp_error( $response ) ) return new WP_Error( 'digest_news_query_failed', $response->get_error_message() );
    if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) return new WP_Error( 'digest_news_response_invalid', 'The News Digest response is invalid.' );
    $digest = (array) $response->get_data();
    $collection = PostLib25_Collection_Service::get_collection( (int) ( $digest['id'] ?? 0 ) );
    if ( ! $collection ) return new WP_Error( 'digest_news_collection_missing', 'The News Digest collection is unavailable.' );

    $args = PostLib25_Collection_Service::get_scope_args( $collection->settings, [
        'post_status' => 'publish',
        'posts_per_page' => 8,
        'date_query' => iarf_digest_date_query( $window, 'post_modified_gmt' ),
    ] );
    $query = PostLib25_Collection_Service::query( $args, $collection->id, $collection->settings, true );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_news_collection_query_failed', 'The News Digest collection query failed.' );
    if ( ! $query instanceof WP_Query ) return new WP_Error( 'digest_news_collection_query_failed', 'The News Digest collection query failed.' );
    if ( empty( $query->posts ) ) {
        wp_reset_postdata();
        return null;
    }

    $html = "<p style='margin:0 0 12px; color:#4B5563; font-size:13px;'>" . esc_html( __( 'A compact list of Digest resources added or updated since your last email.', 'iarf-network' ) ) . "</p>";
    $html .= "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='width:100%; border-collapse:collapse;'>";
    foreach ( $query->posts as $post ) {
        $title = esc_html( get_the_title( $post ) );
        $url = esc_url( (string) get_post_meta( $post->ID, '_postlib25_resource_url', true ) );
        if ( ! $url ) $url = esc_url( (string) ( $digest['canonical_url'] ?? home_url( '/news-digest/' ) ) );
        $publisher = iarf_digest_plain_text( get_post_meta( $post->ID, '_postlib25_source_publisher', true ) );
        if ( ! $publisher ) $publisher = (string) wp_parse_url( $url, PHP_URL_HOST );
        $publisher = esc_html( $publisher ?: __( 'External source', 'iarf-network' ) );
        $date = esc_html( get_the_modified_date( get_option( 'date_format' ), $post ) );
        $html .= "
            <tr>
                <td width='18' valign='top' style='width:18px; padding:3px 8px 12px 0; color:" . IARF_Email_Brand::accent_colour() . ";'>&bull;</td>
                <td valign='top' style='padding:0 0 12px; border-bottom:1px solid #F3F4F6;'>
                    <div style='font-size:14px; line-height:1.4;'><a href='{$url}' style='color:#111827; font-weight:700; text-decoration:none;'>{$title}</a></div>
                    <div style='font-size:11px; color:#6B7280; margin-top:3px;'>{$publisher} &bull; {$date}</div>
                </td>
            </tr>";
    }
    $html .= '</table>';
    $canonical = esc_url( (string) ( $digest['canonical_url'] ?? home_url( '/news-digest/' ) ) );
    $hidden_count = max( 0, (int) $query->found_posts - count( $query->posts ) );
    if ( $hidden_count > 0 ) {
        /* translators: %s: news section title. */
        $html .= iarf_render_digest_more_link( $hidden_count, $canonical, sprintf( __( 'Open the full %s', 'iarf-network' ), iarf_digest_news_display_title() ) );
    } else {
        /* translators: %s: news section title. */
        $html .= "<div style='font-size:12px; margin-top:10px;'><a href='{$canonical}' style='color:" . IARF_Email_Brand::accent_colour() . "; font-weight:700;'>" . esc_html( sprintf( __( 'Open the full %s', 'iarf-network' ), iarf_digest_news_display_title() ) ) . " &rarr;</a></div>";
    }
    wp_reset_postdata();
    return $html;
}

function iarf_render_digest_upcoming_group_meetings( $group_ids, $user_id, $now, $next_digest_timestamp ) {
    global $wpdb;
    $group_ids = array_values( array_unique( array_filter( array_map( 'intval', $group_ids ) ) ) );
    $wpdb->last_error = '';
    if ( class_exists( 'IARF_Meetings_Service' ) ) {
        $service = new IARF_Meetings_Service();
        $group_ids = array_values( array_filter( $group_ids, static function( $group_id ) use ( $service, $user_id ) {
            return $service->can_view_group_meetings( (int) $group_id, (int) $user_id );
        } ) );
    } elseif ( function_exists( 'iarf_meetings_user_can_view_group' ) ) {
        $group_ids = array_values( array_filter( $group_ids, static function( $group_id ) use ( $user_id ) {
            return iarf_meetings_user_can_view_group( (int) $user_id, (int) $group_id );
        } ) );
    }
    if ( $wpdb->last_error ) return new WP_Error( 'digest_meeting_access_query_failed', 'Could not verify meeting access.' );
    if ( empty( $group_ids ) || $next_digest_timestamp <= $now ) return null;
    $placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
    $params = array_merge( $group_ids, [ gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $next_digest_timestamp ), (int) $user_id, 50 ] );
    $meetings = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, group_id, title, description, status, start_at, timezone, duration_minutes
         FROM {$wpdb->prefix}iarf_group_meetings
         WHERE group_id IN ({$placeholders})
           AND start_at IS NOT NULL
           AND start_at > %s
           AND start_at <= %s
           AND status NOT IN ('cancelled', 'draft', 'trash')
           AND (notification_audience = 'group' OR (
               notification_audience = 'selected' AND EXISTS (
                   SELECT 1 FROM {$wpdb->prefix}iarf_group_meeting_participants recipient
                   WHERE recipient.meeting_id = {$wpdb->prefix}iarf_group_meetings.id
                     AND recipient.group_id = {$wpdb->prefix}iarf_group_meetings.group_id
                     AND recipient.user_id = %d
                     AND recipient.status IN ('invited', 'accepted', 'active')
               )
           ))
         ORDER BY start_at ASC
         LIMIT %d",
        $params
    ) );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_meeting_query_failed', 'Could not query upcoming group meetings.' );
    if ( empty( $meetings ) ) return null;

    $html = "<p style='margin:0 0 14px; color:#4B5563; font-size:14px;'>" . esc_html( __( 'Coming up before your next summary email.', 'iarf-network' ) ) . "</p>";
    $eligible_count = 0;
    $rendered_count = 0;
    foreach ( $meetings as $meeting ) {
        $wpdb->last_error = '';
        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_meeting_group_query_failed', 'Could not query a meeting group.' );
        if ( ! $group || empty( $group->id ) ) continue;
        $eligible_count++;
        if ( $rendered_count >= 10 ) continue;
        $url = home_url( '/network/groups/' . $group->slug . '/meetings/' . (int) $meeting->id );
        $html .= iarf_render_digest_item_card( [
            'title' => $meeting->title,
            'url' => $url,
            'badge' => __( 'Upcoming group meeting', 'iarf-network' ),
            'meta' => $group->name . ' · ' . iarf_format_digest_time( $meeting->start_at, $user_id ),
            'excerpt' => iarf_digest_excerpt( $meeting->description, 200 ),
        ] );
        $rendered_count++;
    }
    $html .= iarf_render_digest_more_link(
        max( 0, $eligible_count - $rendered_count ),
        home_url( '/network/members/me/meetings' ),
        __( 'Open your meetings', 'iarf-network' ),
        count( $meetings ) >= 50
    );
    return $html;
}

/**
 * Enrolled-course sessions that start before the member's next digest.
 *
 * Read from each course's published snapshot, one card per time slot: an
 * editor's unpublished change never reaches the email, and a repeated session
 * lists its occurrences, never its parent row. An occurrence carries its
 * session's title and, when it has none of its own, the session description.
 */
function iarf_render_digest_upcoming_course_sessions( $course_ids, $user_id, $now, $next_digest_timestamp ) {
    global $wpdb;
    $course_ids = array_values( array_unique( array_filter( array_map( 'intval', $course_ids ) ) ) );
    if ( empty( $course_ids ) || $next_digest_timestamp <= $now ) return null;
    if ( ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) return null;
    $wpdb->last_error = '';
    // Archived courses keep their sessions in the email, as before snapshots.
    $snapshots = ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( $course_ids, true );
    if ( $wpdb->last_error ) return new WP_Error( 'digest_session_query_failed', 'Could not query upcoming course sessions.' );

    $sessions = [];
    foreach ( $course_ids as $course_id ) {
        $snapshot = $snapshots[ $course_id ] ?? null;
        $course = is_array( $snapshot ) && is_array( $snapshot['course'] ?? null ) ? $snapshot['course'] : null;
        if ( ! $course ) continue;
        $rows_by_id = [];
        foreach ( (array) ( $snapshot['syllabus'] ?? [] ) as $row ) {
            if ( is_array( $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) $rows_by_id[ (int) $row['id'] ] = $row;
        }
        foreach ( IARF_LMS_Published_Snapshot_Reader::leaf_rows( $snapshot ) as $row ) {
            $start = IARF_LMS_Published_Snapshot_Reader::start_timestamp( $row['start_date'] ?? null );
            if ( $start <= $now || $start > $next_digest_timestamp ) continue;
            $parent = $rows_by_id[ (int) ( $row['parent_id'] ?? 0 ) ] ?? null;
            $parent_title = $parent ? trim( (string) ( $parent['title'] ?? '' ) ) : '';
            $description = (string) ( $row['description'] ?? '' );
            if ( $parent && '' === trim( wp_strip_all_tags( $description ) ) ) $description = (string) ( $parent['description'] ?? '' );
            $sessions[] = (object) [
                'id' => (int) $row['id'],
                'course_id' => $course_id,
                'course_slug' => (string) ( $course['slug'] ?? '' ),
                'course_title' => (string) ( $course['title'] ?? '' ),
                'slug' => (string) ( $row['slug'] ?? '' ),
                'title' => '' !== $parent_title ? $parent_title : (string) ( $row['title'] ?? '' ),
                'description' => $description,
                'start_date' => (string) $row['start_date'],
                '_start' => $start,
            ];
        }
    }
    if ( empty( $sessions ) ) return null;
    usort( $sessions, static function( $left, $right ) {
        return [ $left->_start, $left->id ] <=> [ $right->_start, $right->id ];
    } );

    $html = "<p style='margin:0 0 14px; color:#4B5563; font-size:14px;'>" . esc_html( __( 'Course sessions coming up before your next summary email.', 'iarf-network' ) ) . "</p>";
    foreach ( array_slice( $sessions, 0, 10 ) as $session ) {
        $url = class_exists( 'IARF_LMS_Permalink_Service' ) && '' !== $session->course_slug
            ? IARF_LMS_Permalink_Service::course_url( (object) [ 'id' => $session->course_id, 'slug' => $session->course_slug ], 'content', $session )
            : home_url( '/network/courses/' );
        $html .= iarf_render_digest_item_card( [
            'title' => $session->title,
            'url' => $url,
            'badge' => __( 'Upcoming course session', 'iarf-network' ),
            'meta' => $session->course_title . ' · ' . iarf_format_digest_time( $session->start_date, $user_id ),
            'excerpt' => iarf_digest_excerpt( $session->description, 200 ),
        ] );
    }
    $html .= iarf_render_digest_more_link(
        max( 0, count( $sessions ) - 10 ),
        home_url( '/network/courses/' ),
        __( 'Open your courses', 'iarf-network' )
    );
    return $html;
}

function iarf_digest_absolute_url( $url ) {
    $url = trim( (string) $url );
    if ( '' === $url ) return '';
    if ( 0 === strpos( $url, '//' ) ) return ( is_ssl() ? 'https:' : 'http:' ) . $url;
    if ( 0 === strpos( $url, '/' ) ) return home_url( $url );
    return $url;
}

function iarf_get_digest_activity_image( $activity, $attachments = null ) {
    $attachments = null === $attachments
        ? ( function_exists( 'iarf_get_activity_attachments' ) ? iarf_get_activity_attachments( $activity->id ) : [] )
        : $attachments;
    if ( is_array( $attachments ) ) {
        foreach ( $attachments as $attachment ) {
            $type = (string) ( $attachment['type'] ?? '' );
            if ( false === strpos( $type, 'image' ) ) continue;
            $url = '';
            if ( ! empty( $attachment['attachment_id'] ) ) {
                $thumbnail = wp_get_attachment_image_src( (int) $attachment['attachment_id'], 'thumbnail' );
                if ( $thumbnail && ! empty( $thumbnail[0] ) ) $url = $thumbnail[0];
            }
            if ( ! $url ) $url = $attachment['thumbnail'] ?? ( $attachment['url'] ?? '' );
            $url = iarf_digest_absolute_url( $url );
            if ( $url ) return [
                'url' => $url,
                'alt' => $attachment['name'] ?? __( 'Attached image', 'iarf-network' ),
                'attachment_id' => (int) ( $attachment['attachment_id'] ?? 0 ),
            ];
        }
    }

    if ( ! empty( $activity->content ) && preg_match( '~<img[^>]+src=["\']([^"\']+)["\']~i', $activity->content, $matches ) ) {
        $url = iarf_digest_absolute_url( html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( $url ) return [
            'url' => $url,
            'alt' => __( 'Post image', 'iarf-network' ),
            'attachment_id' => function_exists( 'iarf_resolve_email_attachment_id' ) ? iarf_resolve_email_attachment_id( $url ) : 0,
        ];
    }
    return null;
}

function iarf_render_digest_image_thumbnail( $image, $link ) {
    if ( empty( $image['url'] ) ) return '';
    $url = esc_url( $image['url'] );
    $alt = esc_attr( $image['alt'] ?? __( 'Post image', 'iarf-network' ) );
    $link = esc_url( $link );
    $attachment_attr = ! empty( $image['attachment_id'] ) ? " data-iarf-attachment-id='" . (int) $image['attachment_id'] . "'" : '';
    return "
        <table role='presentation' width='124' cellpadding='0' cellspacing='0' border='0' style='width:124px; border-collapse:collapse;'>
            <tr><td width='124' height='93' align='center' valign='middle' style='width:124px; height:93px; background:#F3F4F6; border:1px solid #E5E7EB; border-radius:8px; line-height:0; font-size:0; overflow:hidden;'>
                <a href='{$link}' style='display:block; text-decoration:none;'><img{$attachment_attr} src='{$url}' alt='{$alt}' style='display:inline-block; max-width:122px; max-height:91px; width:auto; height:auto; border:0;' /></a>
            </td></tr>
        </table>";
}

function iarf_render_digest_activity_list( $activities, $viewer_id, $args = [] ) {
    global $wpdb;

    $args = wp_parse_args( $args, [
        'exclude_course_activity' => false,
        'limit' => 10,
        'more_url' => '',
        'more_label' => __( 'Open all updates', 'iarf-network' ),
        'source_complete' => true,
    ] );
    $html = '';
    $eligible_count = 0;
    $rendered_count = 0;
    foreach ( (array) $activities as $activity ) {
        if ( (int) $activity->user_id === (int) $viewer_id ) continue;
        if ( $args['exclude_course_activity'] ) {
            $has_course_tag = iarf_digest_activity_has_course_tag( $activity->id );
            if ( $wpdb->last_error ) return new WP_Error( 'digest_course_tag_query_failed', 'Could not query activity tags.' );
            if ( $has_course_tag ) continue;
        }
        $wpdb->last_error = '';
        $force_notify_all = iarf_notification_activity_is_force_notify_all( $activity );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_activity_access_query_failed', 'Could not verify activity access.' );
        $allowed = iarf_notification_filter_audience_candidates( $activity->id, [ (int) $viewer_id ], $force_notify_all, false );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_activity_access_query_failed', 'Could not verify activity access.' );
        if ( empty( $allowed ) ) continue;
        $can_view_activity = iarf_notification_recipient_can_view_activity( $viewer_id, $activity );
        if ( $wpdb->last_error ) return new WP_Error( 'digest_activity_access_query_failed', 'Could not verify activity access.' );
        if ( ! $can_view_activity ) continue;

        $eligible_count++;
        if ( $rendered_count >= (int) $args['limit'] ) continue;

        $author_name = (int) $activity->user_id > 0 ? bp_core_get_user_displayname( $activity->user_id ) : iarf_digest_email_organisation_name();
        $author = esc_html( $author_name ?: iarf_digest_email_organisation_name() );
        $rendered_content = function_exists( 'iarf_render_notification_activity_content' )
            ? iarf_render_notification_activity_content( $activity->content, $activity->id, $activity, (int) $viewer_id )
            : $activity->content;
        if ( function_exists( 'iarf_strip_notification_card_shortcodes' ) ) $rendered_content = iarf_strip_notification_card_shortcodes( $rendered_content );
        $shared_payload = 'activity_share' === $activity->type
            ? iarf_shared_post_notification_payload( $activity, $viewer_id, false )
            : null;
        if ( null !== $shared_payload ) $rendered_content = $shared_payload['text'];
        $snippet = iarf_digest_excerpt( IARF_Quote_Heading::without_quotes( (string) $rendered_content ), 400 );

        $link = function_exists( 'bp_activity_get_permalink' )
            ? bp_activity_get_permalink( $activity->id, $activity )
            : home_url( '/network/activity/' . $activity->id . '/' );
        $link = esc_url( $link );
        $type_text = _x( 'Post', 'noun: a forum post in an activity list', 'iarf-network' );
        if ( 'new_course' === $activity->type ) $type_text = __( 'New Course', 'iarf-network' );
        elseif ( 'new_scheduling_poll' === $activity->type || 'iarf_poll' === $activity->type ) $type_text = __( 'Poll', 'iarf-network' );
        elseif ( 'activity_share' === $activity->type ) $type_text = __( 'Shared Post', 'iarf-network' );
        elseif ( 'new_group_meeting' === $activity->type ) $type_text = __( 'Meeting', 'iarf-network' );
        elseif ( false !== strpos( $activity->type, 'recommend' ) ) $type_text = __( 'Recommendation', 'iarf-network' );
        elseif ( 0 === strpos( $activity->type, 'iarf_cal_new_event' ) ) $type_text = __( 'Event', 'iarf-network' );

        $attachments = null !== $shared_payload
            ? $shared_payload['attachments']
            : ( function_exists( 'iarf_get_activity_attachments' ) ? iarf_get_activity_attachments( $activity->id ) : [] );
        $preview_activity = null !== $shared_payload ? $shared_payload['preview_activity'] : $activity;
        $image = $preview_activity ? iarf_get_digest_activity_image( $preview_activity, $attachments ) : null;
        $is_video = false;
        $is_diagram = false;
        foreach ( (array) $attachments as $attachment ) {
            $type = (string) ( $attachment['type'] ?? '' );
            if ( false !== strpos( $type, 'video' ) ) $is_video = true;
            if ( 'diagram' === ( $attachment['media_kind'] ?? '' ) || 'image/svg+xml' === $type ) $is_diagram = true;
        }
        if ( '' === $snippet ) {
            $fallback = function_exists( 'iarf_notification_card_shortcode_fallback_label' ) ? iarf_notification_card_shortcode_fallback_label( $activity->content ) : '';
            if ( $fallback ) $snippet = ucfirst( $fallback );
            elseif ( $is_video ) $snippet = __( 'Shared a video', 'iarf-network' );
            elseif ( $is_diagram ) $snippet = __( 'Shared a diagram', 'iarf-network' );
            elseif ( $image ) $snippet = __( 'Shared a photo', 'iarf-network' );
            else $snippet = __( 'Shared an update', 'iarf-network' );
        }

        $snippet = esc_html( $snippet );
        $type_text = esc_html( $type_text );
        $time = ! empty( $activity->date_recorded ) ? esc_html( iarf_format_digest_time( $activity->date_recorded, $viewer_id ) ) : '';
        $time_html = $time ? "<span style='color:#4B5563;'>&bull; {$time}</span>" : '';
        $snippet_html = "<div style='margin:4px 0 12px; color:#374151; font-size:14px; line-height:1.55;'>&quot;{$snippet}&quot;</div>";
        $media_html = '';
        if ( $is_video ) {
            $media_html = "<a href='{$link}' style='display:block; margin:10px 0; text-decoration:none;'><div style='background:#F3F4F6; border:1px solid #E5E7EB; color:#374151; padding:14px 16px; border-radius:6px; text-align:center;'><strong style='font-size:14px;'>" . esc_html( __( 'Video attached', 'iarf-network' ) ) . "</strong><div style='font-size:12px; color:#6B7280;'>" . esc_html( __( 'Open the post to watch it.', 'iarf-network' ) ) . "</div></div></a>";
        }
        if ( $image ) {
            $thumbnail = iarf_render_digest_image_thumbnail( $image, $link );
            $content_body = "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='width:100%; border-collapse:collapse; margin-bottom:12px;'><tr><td valign='top' style='padding-right:16px;'>{$snippet_html}</td><td valign='top' width='124' style='width:124px;'>{$thumbnail}</td></tr></table>";
        } else {
            $content_body = $snippet_html . $media_html;
        }

        $html .= "
            <div style='margin:0 0 20px; padding:0 0 20px; border-bottom:1px solid #E5E7EB;'>
                <div style='font-size:12px; color:#6B7280; margin:0 0 8px; line-height:1.45;'>
                    <strong style='color:#111827;'>{$author}</strong> <span style='color:#4B5563;'>&bull;</span>
                    <span style='font-size:10px; letter-spacing:0.4px; text-transform:uppercase; font-weight:700;'>{$type_text}</span> {$time_html}
                </div>
                {$content_body}
                <a href='{$link}' style='font-size:13px; color:" . IARF_Email_Brand::accent_colour() . "; font-weight:700; text-decoration:none;'>" . esc_html( __( 'View full post', 'iarf-network' ) ) . " &rarr;</a>
            </div>";
        $rendered_count++;
    }
    if ( 0 === $rendered_count ) return null;

    $hidden_count = max( 0, $eligible_count - $rendered_count );
    $html .= iarf_render_digest_more_link(
        $hidden_count,
        $args['more_url'],
        $args['more_label'],
        empty( $args['source_complete'] )
    );
    return $html;
}
