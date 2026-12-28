<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-pending-action.php';

/**
 * Durable, retryable deletion of provider meetings detached from private meetings, and since
 * 29 Nov 2026 from deleted group meetings when Zoom could not be reached at deletion time.
 */
final class IARF_Personal_Meeting_Zoom_Cleanup_Service {
    public const ACTION_HOOK = 'iarf_personal_meeting_zoom_cleanup';
    public const SWEEP_HOOK = 'iarf_personal_meeting_zoom_cleanup_sweep';
    private const ACTION_GROUP = 'iarf-personal-meetings';
    private const MAX_ATTEMPTS = 10;
    private const PROCESSING_LEASE = 600;

    public static function register_hooks() {
        add_action( self::ACTION_HOOK, [ __CLASS__, 'process' ], 10, 1 );
        add_action( self::SWEEP_HOOK, [ __CLASS__, 'sweep' ] );
        add_action( 'init', static function() {
            if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
                wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
            }
        }, 11 );
    }

    /** Persist cleanup identity before local data is discarded. */
    public static function enqueue( $zoom_meeting_id, $reason, $zoom_effect_key = '' ) {
        $zoom_meeting_id = sanitize_text_field( (string) $zoom_meeting_id );
        $zoom_effect_key = sanitize_text_field( (string) $zoom_effect_key );
        if ( '' === $zoom_effect_key ) $zoom_effect_key = null;
        $reason = substr( sanitize_key( (string) $reason ), 0, 60 );
        if ( '' === $zoom_meeting_id || ! IARF_Personal_Meetings_Migration::schema_ready() ) return false;
        global $wpdb;
        $table = IARF_Personal_Meetings_Migration::tables()['zoom_cleanup'];
        $now = current_time( 'mysql', true );
        $first_attempt = gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS );
        $written = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (zoom_meeting_id,zoom_effect_key,state,reason,attempts,claim_token,last_error_code,next_attempt_at,created_at,updated_at)
             VALUES (%s,NULLIF(%s,''),'pending',%s,0,'','',%s,%s,%s)
             ON DUPLICATE KEY UPDATE
                zoom_meeting_id=IF(state='processing',zoom_meeting_id,VALUES(zoom_meeting_id)),
                zoom_effect_key=IF(state='processing',zoom_effect_key,VALUES(zoom_effect_key)),
                reason=IF(state='processing',reason,VALUES(reason)),
                attempts=IF(state='processing',attempts,0),
                claim_token=IF(state='processing',claim_token,''),
                last_error_code=IF(state='processing',last_error_code,''),
                next_attempt_at=IF(state='processing',next_attempt_at,VALUES(next_attempt_at)),
                updated_at=IF(state='processing',updated_at,VALUES(updated_at)),
                state=IF(state='processing',state,'pending')",
            $zoom_meeting_id,
            $zoom_effect_key,
            $reason,
            $first_attempt,
            $now,
            $now
        ) );
        if ( false === $written ) return false;
        $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE zoom_meeting_id=%s LIMIT 1", $zoom_meeting_id ) );
        if ( $id <= 0 ) return false;
        // Give the surrounding request time to commit or roll back its local
        // transaction before a worker checks whether this Zoom ID is in use.
        self::schedule( $id, MINUTE_IN_SECONDS );
        return $id;
    }

    public static function process( $cleanup_id ) {
        $cleanup_id = absint( $cleanup_id );
        if ( $cleanup_id <= 0 || ! IARF_Personal_Meetings_Migration::schema_ready() ) return false;
        global $wpdb;
        $lock_name = 'iarf_pm_zoom_cleanup_' . $cleanup_id;
        $locked = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock_name ) );
        if ( 1 !== $locked ) return false;
        try {
        $tables = IARF_Personal_Meetings_Migration::tables();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables['zoom_cleanup']} WHERE id=%d LIMIT 1", $cleanup_id ) );
        if ( ! $row || ! in_array( (string) $row->state, [ 'pending', 'processing' ], true ) ) return true;
        $now = current_time( 'mysql', true );
        // An early delivery (an earlier request replaced a later one) must not run a row before its backoff ends.
        if ( 'pending' === (string) $row->state && ! empty( $row->next_attempt_at ) && (string) $row->next_attempt_at > $now ) {
            self::schedule( $cleanup_id, strtotime( (string) $row->next_attempt_at . ' UTC' ) - time() );
            return true;
        }
        $stale_before = gmdate( 'Y-m-d H:i:s', time() - self::PROCESSING_LEASE );
        if ( 'processing' === (string) $row->state && (string) $row->updated_at > $stale_before ) return false;

        if ( (int) $row->attempts >= self::MAX_ATTEMPTS ) {
            return false !== $wpdb->update( $tables['zoom_cleanup'], [
                'state' => 'failed',
                'claim_token' => '',
                'updated_at' => $now,
            ], [
                'id' => $cleanup_id,
                'state' => (string) $row->state,
                'updated_at' => (string) $row->updated_at,
            ], [ '%s', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        }

        $attempts = (int) $row->attempts + 1;
        $token = hash( 'sha256', wp_generate_uuid4() . '|' . microtime( true ) );
        $claimed = $wpdb->update( $tables['zoom_cleanup'], [
            'state' => 'processing',
            'attempts' => $attempts,
            'claim_token' => $token,
            'updated_at' => $now,
        ], [
            'id' => $cleanup_id,
            'state' => (string) $row->state,
            'updated_at' => (string) $row->updated_at,
        ], [ '%s', '%d', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        if ( 1 !== $claimed ) return false;

        // Creation consults this cleanup row as a durable effect tombstone.
        // Claim before checking references so a later enqueue or stale worker
        // cannot overwrite this worker's result.
        $referenced = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$tables['meetings']} WHERE zoom_meeting_id=%s AND zoom_created=1",
            (string) $row->zoom_meeting_id
        ) ) + (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_group_meetings WHERE zoom_meeting_id=%s AND zoom_created=1",
            (string) $row->zoom_meeting_id
        ) );
        if ( $referenced > 0 ) {
            return false !== $wpdb->update( $tables['zoom_cleanup'], [
                'state' => 'cancelled',
                'claim_token' => '',
                'updated_at' => current_time( 'mysql', true ),
            ], [ 'id' => $cleanup_id, 'state' => 'processing', 'claim_token' => $token ], [ '%s', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        }

        $result = class_exists( 'IARF_LMS_Zoom_Service' )
            ? ( new IARF_LMS_Zoom_Service() )->delete_meeting( (string) $row->zoom_meeting_id )
            : new WP_Error( 'zoom_cleanup_unavailable', __( 'Zoom cleanup is unavailable.', 'iarf-network' ) );
        if ( ! is_wp_error( $result ) ) {
            return false !== $wpdb->update( $tables['zoom_cleanup'], [
                'state' => 'completed',
                'claim_token' => '',
                'last_error_code' => '',
                'next_attempt_at' => null,
                'updated_at' => current_time( 'mysql', true ),
            ], [ 'id' => $cleanup_id, 'state' => 'processing', 'claim_token' => $token ], [ '%s', '%s', '%s', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        }

        $terminal = $attempts >= self::MAX_ATTEMPTS;
        $delay = min( DAY_IN_SECONDS, max( MINUTE_IN_SECONDS, ( 2 ** min( $attempts, 8 ) ) * MINUTE_IN_SECONDS ) );
        $next = gmdate( 'Y-m-d H:i:s', time() + $delay );
        $updated = $wpdb->update( $tables['zoom_cleanup'], [
            'state' => $terminal ? 'failed' : 'pending',
            'attempts' => $attempts,
            'claim_token' => '',
            'last_error_code' => substr( sanitize_key( (string) $result->get_error_code() ), 0, 80 ),
            'next_attempt_at' => $next,
            'updated_at' => current_time( 'mysql', true ),
        ], [ 'id' => $cleanup_id, 'state' => 'processing', 'claim_token' => $token ], [ '%s', '%d', '%s', '%s', '%s', '%s' ], [ '%d', '%s', '%s' ] );
        if ( ! $terminal && false !== $updated ) self::schedule( $cleanup_id, $delay );
        return false;
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    public static function sweep() {
        if ( ! IARF_Personal_Meetings_Migration::schema_ready() ) return;
        global $wpdb;
        $table = IARF_Personal_Meetings_Migration::tables()['zoom_cleanup'];
        $now = current_time( 'mysql', true );
        $stale_before = gmdate( 'Y-m-d H:i:s', time() - self::PROCESSING_LEASE );
        $ids = (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE (state='pending' AND (next_attempt_at IS NULL OR next_attempt_at<=%s)) OR (state='processing' AND updated_at<=%s) ORDER BY id ASC LIMIT 20",
            $now,
            $stale_before
        ) );
        foreach ( $ids as $id ) self::process( (int) $id );
    }

    private static function schedule( $cleanup_id, $delay ) {
        $timestamp = time() + max( 0, (int) $delay );
        $args = [ (int) $cleanup_id ];
        // process() takes a named lock without waiting, so a second run for the same row returns at once.
        // One pending delivery per row is enough.
        if ( false !== IARF_Pending_Action::schedule( self::ACTION_HOOK, $args, self::ACTION_GROUP, $timestamp ) ) return;
        if ( function_exists( 'wp_schedule_single_event' ) ) wp_schedule_single_event( $timestamp, self::ACTION_HOOK, $args, true );
    }
}
