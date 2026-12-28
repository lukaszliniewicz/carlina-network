<?php
/**
 * Who may see a gathering (a group meeting, a private meeting or a calendar event), who is asked to answer it, who
 * organises it and whether it is still open. The answers are kept by IARF_Attendance_Reply_Store and served by
 * IARF_Attendance_Controller.
 *
 * An event published from a group meeting is that meeting: its replies, and who may see them, are the meeting's.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Attendance_Replies {
    public const KINDS   = [ 'meeting', 'private_meeting', 'event' ];
    public const ANSWERS = [ 'yes', 'maybe', 'no' ];

    /** The gathering an event stands for, or null when the event takes no replies. $event is a row of the calendar's events. */
    public static function gathering_of_event( object $event ): ?array {
        $source_type = (string) ( $event->source_type ?? '' );
        if ( 'iarf_meeting' === $source_type ) {
            $meeting_id = (int) ( $event->source_id ?? 0 );
            return $meeting_id > 0 ? [ 'kind' => 'meeting', 'id' => $meeting_id ] : null;
        }
        if ( 'iarf_lms' === $source_type ) return null;

        $event_id = (int) ( $event->id ?? 0 );
        $asked    = 1 === (int) ( $event->ask_attendance ?? 0 )
            && 'single' === (string) ( $event->event_type ?? '' )
            && 0 === (int) ( $event->parent_id ?? 0 )
            && empty( $event->recurrence_id );
        return $asked && $event_id > 0 ? [ 'kind' => 'event', 'id' => $event_id ] : null;
    }

    /** True only for a "no" given for this very start. A failed read is false: one reminder too many is better than one missing. */
    public static function declined( string $kind, int $object_id, int $user_id, string $start_utc ): bool {
        $start = self::moment( $start_utc );
        if ( null === $start || ! in_array( $kind, self::KINDS, true ) || $object_id <= 0 || $user_id <= 0 ) return false;
        try {
            $row = IARF_Attendance_Reply_Store::own( $kind, $object_id, $user_id );
        } catch ( RuntimeException $error ) {
            return false;
        }
        return null !== $row && 'no' === (string) $row->answer && self::moment( (string) $row->start_at ) === $start;
    }

    /** The same for an event row: asks the gathering the event stands for, for the event's own start. */
    public static function declined_event( object $event, int $user_id ): bool {
        $gathering = self::gathering_of_event( $event );
        if ( null === $gathering ) return false;
        return self::declined( $gathering['kind'], $gathering['id'], $user_id, (string) ( $event->start_date ?? '' ) );
    }

    /** May this person answer now: the gathering is open and the person is asked. */
    public static function can_answer( string $kind, int $object_id, int $user_id ): bool {
        try {
            $gathering = self::resolve( $kind, $object_id, $user_id );
        } catch ( RuntimeException $error ) {
            return false;
        }
        return null !== $gathering && $gathering['open'] && $gathering['may_answer'];
    }

    /**
     * What the person may know about a gathering, with the rules that apply to them. Null when they may not see it or it takes no
     * replies: an unknown gathering gets the same answer. Throws RuntimeException when a read fails.
     *
     * @return array{kind:string,id:int,group_id:int,audience:string,owner:int,allowed:int[],start_ts:int,start_utc:string,open:bool,may_answer:bool,organiser:bool}|null
     */
    public static function resolve( string $kind, int $object_id, int $user_id ): ?array {
        if ( ! in_array( $kind, self::KINDS, true ) || $object_id <= 0 || $user_id <= 0 ) return null;
        if ( 'meeting' === $kind ) return self::resolve_meeting( $object_id, $user_id );
        if ( 'private_meeting' === $kind ) return self::resolve_private_meeting( $object_id, $user_id );
        return self::resolve_event( $object_id, $user_id );
    }

    /**
     * The answers of the people an event still asks. An event can move to another group, and its list of people can change,
     * after somebody answered: their answer then counts nowhere and their name reaches nobody. Meetings stay in their group,
     * and an answer to them goes with the person's place in it.
     *
     * @param object[] $answers Rows with a user_id.
     * @return object[]
     */
    public static function still_asked( array $gathering, array $answers ): array {
        if ( 'event' !== $gathering['kind'] || ! $answers ) return $answers;

        cache_users( array_map( static fn( object $row ): int => (int) $row->user_id, $answers ) );
        $members = $gathering['group_id'] > 0 ? self::group_member_ids( $gathering['group_id'] ) : null;
        return array_values( array_filter( $answers, static function ( object $row ) use ( $gathering, $members ): bool {
            $user_id = (int) $row->user_id;
            return ( null === $members || in_array( $user_id, $members, true ) )
                && ( ! $gathering['allowed'] || in_array( $user_id, $gathering['allowed'], true ) )
                && IARF_Cal_Database::user_has_member_access( $user_id );
        } ) );
    }

    /** The people asked to answer, for the organisers' count of those who have not. Null where nobody can say who was asked. */
    public static function asked_user_ids( array $gathering ): ?array {
        if ( 'meeting' === $gathering['kind'] ) {
            $ids = iarf_meetings_get_participant_user_ids( $gathering['id'], $gathering['group_id'] );
            IARF_Attendance_Reply_Store::read_checked();
            if ( 'selected' !== $gathering['audience'] ) {
                $ids = array_merge( $ids, self::group_member_ids( $gathering['group_id'] ) );
            }
        } elseif ( 'private_meeting' === $gathering['kind'] ) {
            $ids = array_diff( self::private_participant_ids( $gathering['id'] ), [ $gathering['owner'] ] );
        } else {
            return null;
        }
        return array_values( array_unique( array_map( 'intval', $ids ) ) );
    }

    private static function resolve_meeting( int $meeting_id, int $user_id ): ?array {
        global $wpdb;
        $meeting = $wpdb->get_row( $wpdb->prepare(
            'SELECT id, group_id, status, start_at, notification_audience FROM ' . $wpdb->prefix . 'iarf_group_meetings WHERE id = %d',
            $meeting_id
        ) );
        IARF_Attendance_Reply_Store::read_checked();
        if ( ! is_object( $meeting ) ) return null;

        $group_id = (int) $meeting->group_id;
        $status   = '' === (string) $meeting->status ? ( empty( $meeting->start_at ) ? 'polling' : 'scheduled' ) : (string) $meeting->status;
        // A meeting without a date, and one whose date poll is still open, asks nobody yet: the poll asks the same people.
        $start = empty( $meeting->start_at ) ? null : self::moment( (string) $meeting->start_at );
        if ( null === $start || ! in_array( $status, [ 'scheduled', 'cancelled' ], true ) ) return null;

        $visible = ( new IARF_Meetings_Service() )->can_view_meeting( $group_id, $meeting_id, $user_id );
        IARF_Attendance_Reply_Store::read_checked();
        if ( ! $visible ) return null;

        $invited = iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id );
        IARF_Attendance_Reply_Store::read_checked();
        $organiser = iarf_meetings_user_can_manage_group( $user_id, $group_id );

        return [
            'kind'       => 'meeting',
            'id'         => $meeting_id,
            'group_id'   => $group_id,
            'audience'   => 'selected' === (string) $meeting->notification_audience ? 'selected' : 'group',
            'owner'      => 0,
            'allowed'    => [],
            'start_ts'   => $start,
            'start_utc'  => gmdate( 'Y-m-d H:i:s', $start ),
            'open'       => 'cancelled' !== $status && $start > time(),
            'may_answer' => $invited || self::group_role( $user_id, $group_id ),
            'organiser'  => $organiser,
        ];
    }

    private static function resolve_private_meeting( int $meeting_id, int $user_id ): ?array {
        global $wpdb;
        $tables  = IARF_Personal_Meetings_Migration::tables();
        $meeting = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, owner_user_id, status, start_at FROM {$tables['meetings']} WHERE id = %d",
            $meeting_id
        ) );
        IARF_Attendance_Reply_Store::read_checked();
        if ( ! is_object( $meeting ) || ! in_array( (string) $meeting->status, [ 'scheduled', 'completed' ], true ) ) return null;
        $start = self::moment( (string) $meeting->start_at );
        if ( null === $start ) return null;

        $visible = ( new IARF_Personal_Meetings_Service() )->can_view( $meeting_id, $user_id );
        IARF_Attendance_Reply_Store::read_checked();
        if ( ! $visible ) return null;

        $owner = (int) $meeting->owner_user_id;
        return [
            'kind'       => 'private_meeting',
            'id'         => $meeting_id,
            'group_id'   => 0,
            'audience'   => '',
            'owner'      => $owner,
            'allowed'    => [],
            'start_ts'   => $start,
            'start_utc'  => gmdate( 'Y-m-d H:i:s', $start ),
            'open'       => 'scheduled' === (string) $meeting->status && $start > time(),
            'may_answer' => $user_id !== $owner && in_array( $user_id, self::private_participant_ids( $meeting_id ), true ),
            'organiser'  => $user_id === $owner,
        ];
    }

    private static function resolve_event( int $event_id, int $user_id ): ?array {
        if ( ! class_exists( 'IARF_Cal_Database' ) ) return null;
        $event = IARF_Cal_Database::get_event( $event_id );
        IARF_Attendance_Reply_Store::read_checked();
        $gathering = is_object( $event ) ? self::gathering_of_event( $event ) : null;
        if ( null === $gathering || ! IARF_Cal_Database::user_can_view_event( $event, $user_id ) ) return null;
        if ( 'meeting' === $gathering['kind'] ) {
            // The meeting's own rules decide the replies, and the event's visibility has been checked above.
            return self::resolve_meeting( $gathering['id'], $user_id );
        }
        // An event that is not published has nobody asked yet, however its organisers may see it.
        if ( 'approved' !== (string) $event->status || empty( $event->start_date ) ) return null;
        $start = self::moment( (string) $event->start_date );
        if ( null === $start ) return null;

        $author   = (int) $event->created_by;
        $group_id = (int) ( $event->working_group_id ?? 0 );
        $allowed  = array_values( array_filter( array_map( 'absint', explode( ',', (string) ( $event->allowed_users ?? '' ) ) ) ) );
        if ( $allowed ) $allowed[] = $author;
        $in_group = $group_id <= 0 || ( function_exists( 'groups_is_user_member' ) && groups_is_user_member( $user_id, $group_id ) );

        return [
            'kind'       => 'event',
            'id'         => $event_id,
            'group_id'   => $group_id,
            'audience'   => '',
            'owner'      => 0,
            'allowed'    => $allowed,
            'start_ts'   => $start,
            'start_utc'  => gmdate( 'Y-m-d H:i:s', $start ),
            'open'       => $start > time(),
            'may_answer' => IARF_Cal_Database::user_has_member_access( $user_id )
                && $in_group
                && ( ! $allowed || in_array( $user_id, $allowed, true ) ),
            'organiser'  => $user_id === $author
                || ( $group_id > 0 && self::group_manager( $user_id, $group_id ) )
                || user_can( $user_id, 'manage_options' ),
        ];
    }

    /** Members, moderators and administrators of the group, as such: a site administrator who is none of these is not. */
    private static function group_role( int $user_id, int $group_id ): bool {
        return ( function_exists( 'groups_is_user_member' ) && groups_is_user_member( $user_id, $group_id ) )
            || self::group_manager( $user_id, $group_id );
    }

    private static function group_manager( int $user_id, int $group_id ): bool {
        return ( function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $user_id, $group_id ) )
            || ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $user_id, $group_id ) );
    }

    /** Confirmed members of the group who are not banned. */
    private static function group_member_ids( int $group_id ): array {
        global $wpdb;
        $members = buddypress()->groups->table_name_members;
        $rows    = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$members} WHERE group_id = %d AND is_confirmed = 1 AND is_banned = 0",
            $group_id
        ) );
        IARF_Attendance_Reply_Store::read_checked();
        return array_map( 'intval', (array) $rows );
    }

    private static function private_participant_ids( int $meeting_id ): array {
        global $wpdb;
        $tables = IARF_Personal_Meetings_Migration::tables();
        $rows   = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$tables['participants']} WHERE meeting_id = %d AND status IN ('invited','accepted','active')",
            $meeting_id
        ) );
        IARF_Attendance_Reply_Store::read_checked();
        return array_map( 'intval', (array) $rows );
    }

    /** A 'Y-m-d H:i:s' UTC time as a timestamp, or null when the text is not one. */
    private static function moment( string $utc ): ?int {
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );
        return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $utc ? $date->getTimestamp() : null;
    }
}
