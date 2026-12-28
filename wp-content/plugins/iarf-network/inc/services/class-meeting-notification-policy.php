<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Restrict meeting activity recipients to the meeting's configured audience.
 */
final class IARF_Meeting_Notification_Policy {
    /**
     * Apply the canonical meeting notification audience to candidate users.
     */
    public static function filter( int $meetingId, array $candidateIds, int $groupId = 0 ): array {
        $candidateIds = self::normalize_ids( $candidateIds );
        $meetingId = (int) $meetingId;
        $groupId = (int) $groupId;
        if ( $meetingId <= 0 ) return $candidateIds;

        global $wpdb;
        if ( ! is_object( $wpdb ) || ! is_callable( [ $wpdb, 'prepare' ] ) || ! is_callable( [ $wpdb, 'get_row' ] ) ) {
            return [];
        }

        $meetings_table = $wpdb->prefix . 'iarf_group_meetings';
        if ( $groupId > 0 ) {
            $meeting = $wpdb->get_row( $wpdb->prepare(
                'SELECT id, group_id, notification_audience FROM %i WHERE id = %d AND group_id = %d LIMIT 1',
                $meetings_table,
                $meetingId,
                $groupId
            ) );
        } else {
            $meeting = $wpdb->get_row( $wpdb->prepare(
                'SELECT id, group_id, notification_audience FROM %i WHERE id = %d LIMIT 1',
                $meetings_table,
                $meetingId
            ) );
        }
        if ( ! empty( $wpdb->last_error ) || ! is_object( $meeting ) ) return [];
        if ( (int) ( $meeting->id ?? 0 ) !== $meetingId ) return [];

        $meeting_group_id = (int) ( $meeting->group_id ?? 0 );
        if ( $meeting_group_id <= 0 || ( $groupId > 0 && $meeting_group_id !== $groupId ) ) return [];

        $mode = strtolower( trim( (string) ( $meeting->notification_audience ?? 'group' ) ) );
        if ( '' === $mode || 'group' === $mode ) return $candidateIds;
        if ( 'selected' !== $mode ) return [];

        if ( ! is_callable( [ $wpdb, 'get_col' ] ) ) return [];
        $participants_table = $wpdb->prefix . 'iarf_group_meeting_participants';
        $participant_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM %i
             WHERE meeting_id = %d
               AND group_id = %d
               AND LOWER(COALESCE(status, '')) IN ('invited', 'accepted', 'active')",
            $participants_table,
            $meetingId,
            $meeting_group_id
        ) );
        if ( ! empty( $wpdb->last_error ) || ! is_array( $participant_ids ) ) return [];

        $eligible = [];
        foreach ( $participant_ids as $participant_id ) {
            $participant_id = (int) $participant_id;
            if ( $participant_id > 0 ) $eligible[ $participant_id ] = true;
        }

        return array_values( array_filter(
            $candidateIds,
            static function ( $candidate_id ) use ( $eligible ) {
                return isset( $eligible[ $candidate_id ] );
            }
        ) );
    }

    /**
     * Check whether one user belongs to the meeting's configured audience.
     */
    public static function allows( int $meetingId, int $userId, int $groupId = 0 ): bool {
        if ( $userId <= 0 ) return false;
        return in_array( $userId, self::filter( $meetingId, [ $userId ], $groupId ), true );
    }

    /**
     * Apply the policy to an activity, resolving replies to their root event.
     */
    public static function filter_for_activity( int $activityId, array $candidateIds ): array {
        if ( $activityId <= 0 || ! function_exists( 'bp_activity_get_meta' ) ) return $candidateIds;

        $root_id = $activityId;
        $group_id = 0;
        if ( function_exists( 'iarf_notification_activity_scope' ) ) {
            $scope = iarf_notification_activity_scope( $activityId );
            if ( ! is_array( $scope ) ) return $candidateIds;
            $root_id = (int) ( $scope['root_id'] ?? $activityId );
            $group_id = max( 0, (int) ( $scope['group_id'] ?? 0 ) );
            if ( $root_id <= 0 ) $root_id = $activityId;
        }

        $meeting_id = (int) bp_activity_get_meta( $root_id, 'iarf_meeting_id', true );
        if ( $meeting_id <= 0 ) return $candidateIds;

        return self::filter( $meeting_id, $candidateIds, $group_id );
    }

    /**
     * Normalize positive user IDs while preserving first-seen order.
     */
    private static function normalize_ids( array $ids ): array {
        $normalized = [];
        $seen = [];
        foreach ( $ids as $id ) {
            $id = (int) $id;
            if ( $id <= 0 || isset( $seen[ $id ] ) ) continue;
            $seen[ $id ] = true;
            $normalized[] = $id;
        }
        return $normalized;
    }
}
