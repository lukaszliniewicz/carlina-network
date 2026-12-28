<?php
/**
 * The hooks that close reports when the thing they are about goes, and the daily check that catches what the hooks missed.
 * A closed report of a thing that is gone is marked gone, never removed, so the record of what was reported stays until the
 * retention period ends.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Lifecycle {
    public const DAILY_HOOK = 'iarf_prune_reports';
    /** Open things the daily check reads in one run, so that a run stays short. */
    private const DAILY_BATCH = 200;

    public static function register_hooks(): void {
        add_action( 'bp_activity_deleted_activities', [ __CLASS__, 'activities_deleted' ] );
        add_action( 'iarf_chat_message_deleted', [ __CLASS__, 'message_deleted' ] );
        add_action( 'deleted_user', [ __CLASS__, 'user_deleted' ] );
        add_action( self::DAILY_HOOK, [ __CLASS__, 'daily' ] );
        add_action( 'init', [ __CLASS__, 'schedule' ], 30 );
    }

    /** @param int[] $ids Every activity a deletion removed, replies included. */
    public static function activities_deleted( $ids ): void {
        foreach ( (array) $ids as $id ) {
            IARF_Report_Service::close_gone( 'activity', (int) $id );
        }
    }

    public static function message_deleted( $message_id ): void {
        IARF_Report_Service::close_gone( 'message', (int) $message_id );
    }

    public static function user_deleted( $user_id ): void {
        IARF_Report_Service::close_gone( 'member', (int) $user_id );
    }

    /** Deletes the closed reports past the retention period, and closes what is open about a thing that has gone. */
    public static function daily(): void {
        IARF_Report_Store::delete_closed_before( IARF_Report_Service::utc( -IARF_Report_Store::RETENTION_DAYS * DAY_IN_SECONDS ) );
        foreach ( IARF_Report_Store::open_things( self::DAILY_BATCH ) as $thing ) {
            IARF_Report_Service::close_gone( $thing['kind'], $thing['object_id'] );
        }
    }

    public static function schedule(): void {
        if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
        }
    }
}
