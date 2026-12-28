<?php
/**
 * Takes the replies away with the gathering they answer, with the place of a person in it, and with the access a person
 * had to a group's meetings and events. Each change names the gathering or person it touches; a missing or zero id removes
 * nothing. A failed removal is logged and does not undo the change that caused it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Attendance_Reply_Cleanup {
    public static function register_hooks(): void {
        add_action( 'iarf_group_meeting_changed', array( __CLASS__, 'group_meeting_changed' ), 10, 2 );
        add_action( 'iarf_personal_meeting_changed', array( __CLASS__, 'personal_meeting_changed' ), 10, 2 );
        add_action( 'iarf_calendar_event_changed', array( __CLASS__, 'calendar_event_changed' ), 10, 2 );
        add_action( 'iarf_group_meeting_participants_removed', array( __CLASS__, 'group_participants_removed' ), 10, 3 );
        add_action( 'iarf_personal_meeting_participants_removed', array( __CLASS__, 'personal_participants_removed' ), 10, 2 );
        add_action( 'iarf_group_member_access_ended', array( __CLASS__, 'group_access_ended' ), 10, 2 );
    }

    public static function group_meeting_changed( $meeting_id, $change ): void {
        if ( 'deleted' === $change ) self::gathering_deleted( 'meeting', $meeting_id );
    }

    public static function personal_meeting_changed( $meeting_id, $change ): void {
        if ( 'deleted' === $change ) self::gathering_deleted( 'private_meeting', $meeting_id );
    }

    /** An event that is deleted for good. A trashed event keeps its replies, so it can be restored. */
    public static function calendar_event_changed( $event_id, $change ): void {
        if ( 'deleted' === $change ) self::gathering_deleted( 'event', $event_id );
    }

    /**
     * A person taken off a group meeting loses the answer only once they can no longer see the meeting: a member of the
     * group who is not invited any more keeps it.
     */
    public static function group_participants_removed( $meeting_id, $group_id, $user_ids ): void {
        $meeting_id = absint( $meeting_id );
        $group_id   = absint( $group_id );
        if ( $meeting_id <= 0 || $group_id <= 0 ) return;

        $service = new IARF_Meetings_Service();
        $gone    = array();
        foreach ( (array) $user_ids as $user_id ) {
            $user_id = absint( $user_id );
            if ( $user_id > 0 && ! $service->can_view_meeting( $group_id, $meeting_id, $user_id ) ) $gone[] = $user_id;
        }
        self::attempt( static fn() => IARF_Attendance_Reply_Store::forget_users( 'meeting', $meeting_id, $gone ) );
    }

    /** A person taken off a private meeting has no place in it any more, so the answer goes. */
    public static function personal_participants_removed( $meeting_id, $user_ids ): void {
        $meeting_id = absint( $meeting_id );
        if ( $meeting_id <= 0 ) return;

        $removed = array_values( array_filter( array_map( 'absint', (array) $user_ids ) ) );
        self::attempt( static fn() => IARF_Attendance_Reply_Store::forget_users( 'private_meeting', $meeting_id, $removed ) );
    }

    /** A person whose access to a group's meetings and events really ends answers for none of them any more. */
    public static function group_access_ended( $group_id, $user_id ): void {
        $group_id = absint( $group_id );
        $user_id  = absint( $user_id );
        if ( $group_id <= 0 || $user_id <= 0 ) return;

        self::attempt( static fn() => IARF_Attendance_Reply_Store::forget_group_meetings( $group_id, $user_id ) );
        if ( ! class_exists( 'IARF_Events_Repository' ) ) return;
        self::attempt( static function () use ( $group_id, $user_id ): void {
            $answered = IARF_Attendance_Reply_Store::answered_event_ids( $user_id );
            IARF_Attendance_Reply_Store::forget_events( IARF_Events_Repository::events_of_group( $answered, $group_id ), $user_id );
        } );
    }

    private static function gathering_deleted( string $kind, $object_id ): void {
        $object_id = absint( $object_id );
        if ( $object_id <= 0 ) return;

        self::attempt( static fn() => IARF_Attendance_Reply_Store::forget_gathering( $kind, $object_id ) );
    }

    private static function attempt( callable $removal ): void {
        try {
            $removal();
        } catch ( RuntimeException $error ) {
            error_log( 'iarf-network: attendance replies could not be removed: ' . $error->getMessage() );
        }
    }
}
