<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The notices a private meeting sends beside its invitation: moved and cancelled. Each one keeps the
 * meeting's title and start in BuddyPress meta, because a cancelled meeting no longer exists to be read.
 * BuddyPress does not remove that meta with its notification, so it is removed here before the rows go.
 */
final class IARF_Personal_Meeting_Notices {
    public const INVITED   = 'personal_meeting_invited';
    public const MOVED     = 'personal_meeting_moved';
    public const CANCELLED = 'personal_meeting_cancelled';

    private const COMPONENT  = 'members';
    private const META_TITLE = 'iarf_meeting_title';
    private const META_START = 'iarf_meeting_start';

    /**
     * A meeting moved to a new time. Each person still invited gets one notice; the newest move
     * replaces any earlier moved notice for the same meeting.
     */
    public static function moved( int $meeting_id, array $user_ids, int $actor_id, string $title, string $start_utc ): void {
        foreach ( self::unique_ids( $user_ids ) as $user_id ) {
            self::delete_matching( [ 'item_id' => $meeting_id, 'component_action' => self::MOVED ], [ $user_id ] );
            self::add( $user_id, self::MOVED, $meeting_id, $actor_id, $title, $start_utc );
        }
    }

    /** A meeting cancelled before it ended. Each person still invited is told the start it was planned for. */
    public static function cancelled( int $meeting_id, array $user_ids, int $actor_id, string $title, string $start_utc ): void {
        foreach ( self::unique_ids( $user_ids ) as $user_id ) {
            self::add( $user_id, self::CANCELLED, $meeting_id, $actor_id, $title, $start_utc );
        }
    }

    /**
     * Removes the unread invitations and moved notices of a meeting, for everyone or only for the people
     * given. Notices that were already read stay as they are.
     */
    public static function clear_unread( int $meeting_id, array $user_ids = [] ): void {
        self::delete_matching( [ 'item_id' => $meeting_id, 'component_action' => [ self::INVITED, self::MOVED ], 'is_new' => 1 ], $user_ids );
    }

    /** The title and start a notice carries, or null when it carries none. */
    public static function details( int $notification_id ): ?array {
        if ( $notification_id <= 0 || ! function_exists( 'bp_notifications_get_meta' ) ) return null;
        $title = (string) bp_notifications_get_meta( $notification_id, self::META_TITLE, true );
        $start = (string) bp_notifications_get_meta( $notification_id, self::META_START, true );
        return '' === $title || '' === $start ? null : [ 'title' => $title, 'start' => $start ];
    }

    /** A UTC start written in the reader's own time zone, with the zone named. */
    public static function format_start( string $start_utc, int $reader_id ): string {
        $zone   = iarf_digest_user_timezone( $reader_id );
        $moment = new DateTimeImmutable( $start_utc, new DateTimeZone( 'UTC' ) );
        return wp_date( 'l j F Y, H:i', $moment->getTimestamp(), $zone ) . ' (' . $zone->getName() . ')';
    }

    /** BuddyPress is about to delete these notifications: the meeting meta they carry goes first. */
    public static function forget_meta_before_delete( $args ): void {
        if ( ! class_exists( 'BP_Notifications_Notification' ) || ! function_exists( 'bp_notifications_delete_meta' ) ) return;
        $query = array_intersect_key( (array) $args, array_flip( [ 'id', 'user_id', 'item_id', 'secondary_item_id', 'component_name', 'component_action', 'is_new' ] ) );
        // An empty id list would match every notification, so it removes nothing here.
        if ( ! $query || ( array_key_exists( 'id', $query ) && ! array_filter( array_map( 'intval', (array) $query['id'] ) ) ) ) return;
        $found = BP_Notifications_Notification::get( $query );
        foreach ( is_array( $found ) ? $found : [] as $notification ) {
            bp_notifications_delete_meta( (int) $notification->id, self::META_TITLE );
            bp_notifications_delete_meta( (int) $notification->id, self::META_START );
        }
    }

    /** Account erasure: the titles and starts kept with the member's meeting notices. */
    public static function erase_notification_details( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        if ( $user_id <= 0 || $page > 1 || ! function_exists( 'bp_notifications_add_notification' ) || ! is_object( $wpdb ) ) {
            return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        }
        [ $meta_table, $notifications_table ] = self::tables();
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE FROM %i WHERE meta_key IN (%s, %s) AND notification_id IN (SELECT id FROM %i WHERE user_id = %d)',
            $meta_table,
            self::META_TITLE,
            self::META_START,
            $notifications_table,
            $user_id
        ) );
        if ( false === $deleted ) {
            return IARF_Personal_Data_Support::erase_result( false, true, [ __( 'Private meeting notices could not be erased.', 'iarf-network' ) ], true );
        }
        return IARF_Personal_Data_Support::erase_result( (int) $deleted > 0, false, [], true );
    }

    /** Account export: the meeting title and planned start kept with each of the member's meeting notices. */
    public static function export_notification_details( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        if ( $user_id <= 0 || ! function_exists( 'bp_notifications_get_meta' ) || ! is_object( $wpdb ) ) {
            return IARF_Personal_Data_Support::export_result( [], true );
        }
        [ , $notifications_table ] = self::tables();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, component_action, date_notified FROM %i WHERE user_id = %d AND component_name = %s AND component_action IN (%s, %s) ORDER BY id ASC LIMIT %d OFFSET %d',
            $notifications_table,
            $user_id,
            self::COMPONENT,
            self::MOVED,
            self::CANCELLED,
            IARF_Personal_Data_Register::PAGE_SIZE,
            ( max( 1, $page ) - 1 ) * IARF_Personal_Data_Register::PAGE_SIZE
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) throw new RuntimeException( __( 'Private meeting notices could not be read.', 'iarf-network' ) );
        foreach ( $rows as $index => $row ) {
            $details = self::details( (int) $row['id'] );
            $rows[ $index ]['meeting_title'] = $details['title'] ?? '';
            $rows[ $index ]['meeting_start'] = $details['start'] ?? '';
        }
        $items = [];
        $done  = true;
        IARF_Personal_Data_Support::append_export_rows( $items, $done, $rows, 'iarf-network-collaboration', __( 'Private meeting notices', 'iarf-network' ), 'personal-meeting-notice-' );
        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    private static function add( int $user_id, string $action, int $meeting_id, int $actor_id, string $title, string $start_utc ): void {
        if ( ! function_exists( 'bp_notifications_add_notification' ) ) return;
        $notification_id = bp_notifications_add_notification( [
            'user_id'           => $user_id,
            'item_id'           => $meeting_id,
            'secondary_item_id' => $actor_id,
            'component_name'    => self::COMPONENT,
            'component_action'  => $action,
            'date_notified'     => function_exists( 'bp_core_current_time' ) ? bp_core_current_time() : current_time( 'mysql', true ),
            'is_new'            => 1,
        ] );
        if ( ! $notification_id ) return;
        bp_notifications_add_meta( (int) $notification_id, self::META_TITLE, $title, true );
        bp_notifications_add_meta( (int) $notification_id, self::META_START, $start_utc, true );
    }

    /** Deletes this component's notifications matching a query, for each person given or for everyone when none is. */
    private static function delete_matching( array $query, array $user_ids ): void {
        if ( ! class_exists( 'BP_Notifications_Notification' ) || ! function_exists( 'bp_notifications_delete_notifications_by_ids' ) ) return;
        $scopes = $user_ids ? array_map( static fn( int $user_id ): array => [ 'user_id' => $user_id ], self::unique_ids( $user_ids ) ) : [ [] ];
        foreach ( $scopes as $scope ) {
            $found = BP_Notifications_Notification::get( $query + $scope + [ 'component_name' => self::COMPONENT ] );
            $ids   = array_map( static fn( $notification ): int => (int) $notification->id, is_array( $found ) ? $found : [] );
            if ( $ids ) bp_notifications_delete_notifications_by_ids( $ids );
        }
    }

    /** @return array{0: string, 1: string} The BuddyPress meta and notifications tables. */
    private static function tables(): array {
        global $wpdb;
        $meta  = '';
        $table = '';
        if ( function_exists( 'buddypress' ) ) {
            $bp    = buddypress();
            $meta  = is_object( $bp ) && isset( $bp->notifications->table_name_meta ) ? (string) $bp->notifications->table_name_meta : '';
            $table = is_object( $bp ) && isset( $bp->notifications->table_name ) ? (string) $bp->notifications->table_name : '';
        }
        $prefix = is_string( $wpdb->prefix ?? null ) ? $wpdb->prefix : '';
        return [ '' !== $meta ? $meta : $prefix . 'bp_notifications_meta', '' !== $table ? $table : $prefix . 'bp_notifications' ];
    }

    /** @return int[] */
    private static function unique_ids( array $ids ): array {
        return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
    }
}
