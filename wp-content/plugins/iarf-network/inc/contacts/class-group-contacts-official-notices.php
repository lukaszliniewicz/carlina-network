<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * On-site notices about official groups: to site administrators, a steward's
 * new request to include a record and a member's or an individual's record
 * a steward included where the group lets stewards share such records; and
 * to the steward who asked, whether a site administrator approved or
 * declined that request.
 *
 * In the bell only, never by email or push. Each notice names its sharing
 * row (item_id) and group (secondary_item_id), and goes once the change is
 * committed, at most once per change and person (the delivery ledger). It is
 * removed when what it announces is settled, or when its row goes:
 * decided, withdrawn, removed, kept, replaced by another mode, or gone with
 * the official status or an erasure. Its text is built when it is read,
 * from the row as it is then.
 */
final class IARF_Group_Contacts_Official_Notices {
    public const REQUEST = 'contacts_request';
    public const STEWARD_SHARED = 'contacts_steward_shared';
    /** To the requesting steward, when a site administrator decides their request. */
    public const DECIDED = 'contacts_request_decided';
    public const KINDS = [ self::REQUEST, self::STEWARD_SHARED, self::DECIDED ];
    /** The kinds a site administrator is told of, as send() sends them. */
    private const ADMIN_KINDS = [ self::REQUEST, self::STEWARD_SHARED ];
    public const COMPONENT = 'groups';
    /** The most site administrators one notice goes to, besides super admins. */
    private const MAX_RECIPIENTS = 50;

    /**
     * Tell every site administrator but the actor of a committed change.
     *
     * @param int $change_id The change-log row of the change, which keys the
     *                       delivery ledger so that a retry sends nothing twice.
     * @return int How many notices were added or had been already.
     */
    public static function send( string $kind, int $sharing_id, int $group_id, int $change_id, int $actor_id ): int {
        if ( ! in_array( $kind, self::ADMIN_KINDS, true ) || $sharing_id <= 0 || $group_id <= 0 || $change_id <= 0 ) return 0;
        if ( ! function_exists( 'bp_notifications_add_notification' ) || ! function_exists( 'iarf_notification_deliver_once' ) ) return 0;
        $sent = 0;
        foreach ( self::recipients( $actor_id ) as $user_id ) {
            if ( self::deliver( $kind, $sharing_id, $group_id, $change_id, $user_id ) ) $sent++;
        }
        return $sent;
    }

    /**
     * Tell the steward who asked that a site administrator has decided their
     * request: the one person who made it, unless they decided it themself
     * or are no longer a steward of the group.
     *
     * @param int $change_id The change-log row of the decision, which keys the
     *                       delivery ledger so that a retry sends nothing twice.
     * @return int 1 when the notice was added or had been already, else 0.
     */
    public static function send_decided( int $sharing_id, int $group_id, int $change_id, int $decider_id ): int {
        if ( $sharing_id <= 0 || $group_id <= 0 || $change_id <= 0 ) return 0;
        if ( ! function_exists( 'bp_notifications_add_notification' ) || ! function_exists( 'iarf_notification_deliver_once' ) ) return 0;
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return 0;
        $row = IARF_Group_Contacts_Official_Store::sharing_row( $group_id, $sharing_id );
        if ( null === $row ) return 0;
        $recipient_id = $row['created_by'];
        if ( $recipient_id <= 0 || $recipient_id === $decider_id ) return 0;
        if ( ! IARF_Group_Contacts_Official_Service::is_steward( $group_id, $recipient_id ) ) return 0;
        return self::deliver( self::DECIDED, $sharing_id, $group_id, $change_id, $recipient_id ) ? 1 : 0;
    }

    /**
     * Add one notice to one person's bell, once per change, keyed by the
     * change-log row in the delivery ledger, and only when their in-app
     * transactional channel is on.
     */
    private static function deliver( string $kind, int $sharing_id, int $group_id, int $change_id, int $user_id ): bool {
        if ( ! function_exists( 'bp_notifications_add_notification' ) || ! function_exists( 'iarf_notification_deliver_once' ) ) return false;
        if ( function_exists( 'iarf_notification_channel_is_enabled' ) && ! iarf_notification_channel_is_enabled( $user_id, 'in_app', 0, 'transactional' ) ) return false;
        return (bool) iarf_notification_deliver_once( 'group_contacts_' . $kind, $change_id, $user_id, 'in_app', static function () use ( $kind, $sharing_id, $group_id, $user_id ) {
            return false !== bp_notifications_add_notification( [
                'user_id'           => $user_id,
                'item_id'           => $sharing_id,
                'secondary_item_id' => $group_id,
                'component_name'    => self::COMPONENT,
                'component_action'  => $kind,
                'date_notified'     => function_exists( 'bp_core_current_time' ) ? bp_core_current_time() : gmdate( 'Y-m-d H:i:s' ),
                'is_new'            => 1,
            ] );
        } );
    }

    /**
     * Remove every notice, of every kind, about these rows.
     *
     * @param int[] $sharing_ids
     */
    public static function clear( array $sharing_ids ): void {
        if ( ! function_exists( 'bp_notifications_delete_all_notifications_by_type' ) ) return;
        foreach ( array_unique( array_map( 'intval', $sharing_ids ) ) as $sharing_id ) {
            if ( $sharing_id <= 0 ) continue;
            foreach ( self::KINDS as $kind ) {
                bp_notifications_delete_all_notifications_by_type( $sharing_id, self::COMPONENT, $kind );
            }
        }
    }

    /**
     * Who a notice goes to: the site administrators, as is_site_admin()
     * decides, super admins on a multisite included, without the actor.
     *
     * @return int[]
     */
    public static function recipients( int $actor_id ): array {
        if ( ! function_exists( 'get_users' ) ) return [];
        $user_ids = array_map( 'intval', (array) get_users( [ 'capability' => 'manage_options', 'fields' => 'ID', 'number' => self::MAX_RECIPIENTS ] ) );
        if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_super_admins' ) ) {
            foreach ( (array) get_super_admins() as $login ) {
                $user = get_user_by( 'login', (string) $login );
                if ( is_object( $user ) && ! empty( $user->ID ) ) $user_ids[] = (int) $user->ID;
            }
        }
        $recipients = [];
        foreach ( array_unique( $user_ids ) as $user_id ) {
            if ( $user_id > 0 && $user_id !== $actor_id && IARF_Group_Contacts_Official_Locks::is_site_admin( $user_id ) ) $recipients[] = $user_id;
        }
        sort( $recipients );
        return $recipients;
    }

    /**
     * What a notice says to this reader: the steward, the record and the
     * group, while the reader is one the notice was sent to and the row is
     * still what the notice announced (a request, or a steward's include
     * waiting for review, to a site administrator; or the decision on their
     * request, to the steward who asked). Null otherwise, and the notice
     * reads as settled. For a decision the decider is the actor, and
     * 'decision' says whether it was approved or declined.
     *
     * @return array{actor:string,record:string,group:string,decision?:string}|null
     */
    public static function snapshot( string $kind, int $sharing_id, int $group_id, int $reader_id ): ?array {
        if ( ! in_array( $kind, self::KINDS, true ) || $sharing_id <= 0 || $group_id <= 0 ) return null;
        if ( ! IARF_Group_Contacts_Schema::is_current() ) return null;
        $row = IARF_Group_Contacts_Official_Store::sharing_row( $group_id, $sharing_id );
        if ( null === $row ) return null;
        $decision = null;
        if ( self::DECIDED === $kind ) {
            if ( $reader_id !== $row['created_by'] ) return null;
            if ( ! IARF_Group_Contacts_Official_Service::is_steward( $group_id, $reader_id ) ) return null;
            if ( $row['steward_shared'] || null === $row['approved_by'] || $row['approved_by'] <= 0 || $row['approved_by'] === $row['created_by'] ) return null;
            if ( IARF_Group_Contacts_Official_Store::INCLUDE === $row['mode'] ) {
                $decision = 'approved';
            } elseif ( IARF_Group_Contacts_Official_Store::DECLINED === $row['mode'] ) {
                $decision = 'declined';
            } else {
                return null;
            }
            $actor_id = $row['approved_by'];
        } elseif ( IARF_Group_Contacts_Official_Locks::is_site_admin( $reader_id ) ) {
            if ( self::REQUEST === $kind ) {
                if ( IARF_Group_Contacts_Official_Store::REQUEST !== $row['mode'] ) return null;
                $actor_id = $row['created_by'];
            } else {
                if ( IARF_Group_Contacts_Official_Store::INCLUDE !== $row['mode'] || ! $row['steward_shared'] || null !== $row['reviewed_at'] ) return null;
                $actor_id = $row['approved_by'] ?? $row['created_by'];
            }
        } else {
            return null;
        }
        $actor = IARF_Group_Contacts_Store::names( [ $actor_id ] )[ $actor_id ] ?? __( 'Someone', 'iarf-network' );
        $record = '' !== $row['display_name'] ? $row['display_name'] : $row['id_ext'];
        $snapshot = [ 'actor' => $actor, 'record' => $record, 'group' => IARF_Group_Contacts_Official_Service::group_name( $group_id ) ];
        if ( null !== $decision ) $snapshot['decision'] = $decision;
        return $snapshot;
    }
}
