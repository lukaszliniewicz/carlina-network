<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What a deleted group takes with it: its meetings, through the normal meeting deletion
 * (with their drafts, types and reminders), its guest access and topic index, and its
 * calendar events, rosters and scheduling polls. Events that belong to another group or to
 * the whole network stay. Files in the group's Google Drive folder stay in Google.
 *
 * The hook is groups_delete_group. BuddyPress fires it only after its own delete has
 * succeeded, so a group that still exists never loses its records here. Guest access, the
 * topic index and the meeting drafts, types and reminders go at once. Meetings, calendar
 * events, rosters and polls are deleted in batches within a time budget, and the rest is
 * queued as an Action Scheduler action keyed by the group's id. Every batch names the group,
 * so a queued run that repeats finds nothing left to delete.
 */
final class IARF_Group_Deletion_Service {
    public const JOB_HOOK = 'iarf_network_group_deletion_remainder';
    private const JOB_GROUP = 'iarf-network-groups';
    private const MAX_ATTEMPTS = 3;

    /** Seconds one run may spend before it queues the rest. */
    public static int $time_budget = 15;

    /** The steps in order; a batch that comes back short moves on to the next step. */
    private const STEPS = [ 'meetings', 'events', 'rosters', 'polls' ];
    private const BATCH_SIZE = [ 'meetings' => 5, 'events' => 50, 'rosters' => 50, 'polls' => 50 ];

    private const MEETING_RECORD_TABLES = [
        'iarf_group_meeting_drafts',
        'iarf_meeting_creation_operations',
        'iarf_group_meeting_types',
        'iarf_meeting_reminder_occurrences',
    ];

    public static function register_hooks(): void {
        add_action( 'groups_delete_group', [ __CLASS__, 'on_group_deleted' ], 40, 1 );
        add_action( self::JOB_HOOK, [ __CLASS__, 'run_remainder' ], 10, 4 );
    }

    public static function on_group_deleted( $group_id ): void {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) return;
        self::delete_at_once( $group_id );
        self::drain( $group_id, 'meetings', 0, 0 );
    }

    /** The queued action: one run of what is left for this group, from where the last run stopped. */
    public static function run_remainder( $group_id, $step = 'meetings', $after = 0, $attempt = 0 ): void {
        $group_id = (int) $group_id;
        if ( $group_id <= 0 ) return;
        self::delete_at_once( $group_id );
        self::drain( $group_id, (string) $step, (int) $after, (int) $attempt );
    }

    /**
     * What deleting the group takes along, counted over the rows the deletion removes. Each count
     * reads the scope the deletion reads; guests are the people who have access now. Events still to
     * come start at or after the current UTC time.
     */
    public static function impact( int $group_id ): array {
        if ( $group_id <= 0 ) {
            return [ 'meetings' => 0, 'events' => 0, 'events_to_come' => 0, 'rosters' => 0, 'polls' => 0, 'guests' => 0 ];
        }
        $events = IARF_Cal_Database::group_event_counts( $group_id, current_time( 'mysql', true ) );
        return [
            'meetings' => self::count_rows( 'meetings', $group_id ),
            'events' => $events['total'],
            'events_to_come' => $events['to_come'],
            'rosters' => IARF_Cal_Database::group_roster_count( $group_id ),
            'polls' => self::count_rows( 'polls', $group_id ),
            'guests' => self::count_guests( $group_id ),
        ];
    }

    /** Guest access and meeting records decide who can read or act on what, so they go before anything waits for the queue. */
    private static function delete_at_once( int $group_id ): void {
        global $wpdb;
        foreach ( self::MEETING_RECORD_TABLES as $table ) {
            self::check( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $wpdb->prefix . $table, $group_id ) ), $table, $group_id );
        }
        self::check( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $wpdb->prefix . 'iarf_topics_index', $group_id ) ), 'the topic index', $group_id );
        self::check( iarf_topic_access_remove_guests( $group_id ), 'guest access', $group_id );
    }

    /**
     * Work through the steps from the given place until the time budget is spent, then queue
     * the rest. When everything is done, a meeting whose own row is still there is tried again.
     */
    private static function drain( int $group_id, string $step, int $after, int $attempt ): void {
        if ( ! in_array( $step, self::STEPS, true ) ) return;
        $started = microtime( true );
        $position = [ $step, $after ];
        do {
            $next = self::delete_batch( $group_id, $position[0], $position[1] );
            if ( null === $next ) {
                self::retry_meetings_left( $group_id, $attempt );
                return;
            }
            $position = $next;
        } while ( microtime( true ) - $started < self::$time_budget );

        self::queue( $group_id, $position[0], $position[1], $attempt );
    }

    /** Delete one batch of a step and return where the next batch starts, or null when the steps are finished. */
    private static function delete_batch( int $group_id, string $step, int $after ): ?array {
        $size = self::BATCH_SIZE[ $step ];
        $ids = self::ids_after( $step, $group_id, $after, $size );
        foreach ( $ids as $id ) {
            self::delete_row( $step, $group_id, $id );
        }
        if ( count( $ids ) === $size ) {
            return [ $step, end( $ids ) ];
        }
        $index = array_search( $step, self::STEPS, true );
        return isset( self::STEPS[ $index + 1 ] ) ? [ self::STEPS[ $index + 1 ], 0 ] : null;
    }

    /**
     * The table, the column that names the group, and the key column for a step's own rows. The
     * deletion and the count both read a step through this, so they cannot disagree.
     */
    private static function scope( string $step ): array {
        return match ( $step ) {
            'meetings' => [ 'iarf_group_meetings', 'group_id', 'id' ],
            'polls' => [ 'iarf_polls', 'bp_group_id', 'poll_id' ],
        };
    }

    /** @return int[] The step's rows that belong to this group and come after the cursor, in order. */
    private static function ids_after( string $step, int $group_id, int $after, int $limit ): array {
        $ids = match ( $step ) {
            'meetings', 'polls' => self::scoped_ids( $step, $group_id, $after, $limit ),
            'events' => IARF_Cal_Database::group_event_ids_after( $group_id, $after, $limit ),
            'rosters' => IARF_Cal_Database::group_roster_ids_after( $group_id, $after, $limit ),
        };
        return array_map( 'intval', (array) $ids );
    }

    private static function scoped_ids( string $step, int $group_id, int $after, int $limit ): array {
        global $wpdb;
        [ $table, $group_column, $key ] = self::scope( $step );
        return (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT {$key} FROM %i WHERE {$group_column} = %d AND {$key} > %d ORDER BY {$key} ASC LIMIT %d",
            $wpdb->prefix . $table,
            $group_id,
            $after,
            $limit
        ) );
    }

    private static function count_rows( string $step, int $group_id ): int {
        global $wpdb;
        [ $table, $group_column ] = self::scope( $step );
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE {$group_column} = %d",
            $wpdb->prefix . $table,
            $group_id
        ) );
    }

    /** The people who have guest access to a discussion of the group, each counted once. */
    private static function count_guests( int $group_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT user_id) FROM %i WHERE group_id = %d AND status = 'active'",
            iarf_topic_access_get_table_name(),
            $group_id
        ) );
    }

    private static function delete_row( string $step, int $group_id, int $id ): void {
        match ( $step ) {
            'meetings' => self::delete_meeting( $group_id, $id ),
            'events' => self::delete_event( $group_id, $id ),
            'rosters' => self::delete_roster( $group_id, $id ),
            'polls' => self::delete_poll( $group_id, $id ),
        };
    }

    private static function delete_meeting( int $group_id, int $meeting_id ): void {
        // The same read the meeting deletion uses, so the deletion receives the same shape of meeting.
        $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) {
            if ( 'meeting_not_found' !== $meeting->get_error_code() ) {
                self::report( "meeting {$meeting_id}", $group_id, $meeting->get_error_code() );
            }
            return;
        }

        $result = ( new IARF_Meetings_Service() )->delete_meeting_of_deleted_group( $meeting );
        if ( is_wp_error( $result ) ) {
            self::report( "meeting {$meeting_id}", $group_id, $result->get_error_code() );
        }
    }

    private static function delete_event( int $group_id, int $event_id ): void {
        self::check( IARF_Cal_Database::delete_group_event( $group_id, $event_id ), "event {$event_id}", $group_id );
    }

    private static function delete_roster( int $group_id, int $roster_id ): void {
        self::check( IARF_Cal_Database::delete_group_roster( $group_id, $roster_id ), "roster {$roster_id}", $group_id );
    }

    /** The scheduling poll row goes first, scoped to the group; its responses follow only once that row is gone. */
    private static function delete_poll( int $group_id, int $poll_id ): void {
        global $wpdb;
        $deleted = $wpdb->delete( $wpdb->prefix . 'iarf_polls', [ 'poll_id' => $poll_id, 'bp_group_id' => $group_id ], [ '%d', '%d' ] );
        self::check( $deleted, "poll {$poll_id}", $group_id );
        if ( 1 !== $deleted ) return;

        foreach ( [ 'iarf_poll_responses', 'iarf_scheduling_poll_response_events', 'iarf_poll_completion_outbox' ] as $table ) {
            self::check( $wpdb->delete( $wpdb->prefix . $table, [ 'poll_id' => $poll_id ], [ '%d' ] ), "{$table} of poll {$poll_id}", $group_id );
        }
    }

    /** A meeting whose own row is still there failed to delete: try the meetings again, a few times, then report them. */
    private static function retry_meetings_left( int $group_id, int $attempt ): void {
        global $wpdb;
        $left = (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE group_id = %d',
            $wpdb->prefix . 'iarf_group_meetings',
            $group_id
        ) );
        if ( $left <= 0 ) return;
        if ( $attempt + 1 < self::MAX_ATTEMPTS ) {
            self::queue( $group_id, 'meetings', 0, $attempt + 1 );
            return;
        }
        self::report( "{$left} meeting(s)", $group_id, 'still there after ' . self::MAX_ATTEMPTS . ' attempts' );
    }

    private static function queue( int $group_id, string $step, int $after, int $attempt ): void {
        $args = [ $group_id, $step, $after, $attempt ];
        if ( function_exists( 'as_schedule_single_action' ) ) {
            // Every run is keyed by the group and safe to repeat, so a duplicate queued run finds nothing left to do.
            as_schedule_single_action( time(), self::JOB_HOOK, $args, self::JOB_GROUP, false );
            return;
        }
        wp_schedule_single_event( time(), self::JOB_HOOK, $args );
    }

    private static function check( $result, string $what, int $group_id ): void {
        if ( false === $result ) {
            self::report( $what, $group_id, 'refused or failed' );
        }
    }

    private static function report( string $what, int $group_id, string $reason ): void {
        error_log( sprintf( 'iarf-network: group deletion: %s of group %d needs attention (%s).', $what, $group_id, $reason ) );
    }
}
