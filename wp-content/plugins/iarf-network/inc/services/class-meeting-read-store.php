<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Prepared reads for canonical meeting rows and collections.
 *
 * This store owns SQL and read-failure classification only. Authorization,
 * caching, formatting, and side effects remain in the meeting service.
 */
final class IARF_Meeting_Read_Store {
    /** Meetings run over: one stays with the upcoming ones, and can be joined, this long after its planned end. */
    public const OVERRUN_MINUTES = 60;

    /**
     * Read one bounded collection page before service formatting.
     *
     * @return array{rows:array,has_more:bool,page:int,per_page:int}|WP_Error
     */
    public function page( $group_id, $params = [] ) {
        global $wpdb;

        $group_id = (int) $group_id;
        $scope = isset( $params['scope'] ) ? sanitize_key( $params['scope'] ) : 'all';
        $type_id = isset( $params['type_id'] ) ? (int) $params['type_id'] : 0;
        $per_page = isset( $params['per_page'] ) ? max( 1, min( 100, (int) $params['per_page'] ) ) : 25;
        $page = max( 1, (int) ( $params['page'] ?? 1 ) );
        $now = gmdate( 'Y-m-d H:i:s' );

        $where = [ $wpdb->prepare( 'm.group_id = %d', $group_id ) ];
        // A meeting that is running, or running over, is listed with the upcoming meetings.
        if ( $scope === 'upcoming' ) {
            $where[] = $wpdb->prepare( '(m.start_at IS NULL OR TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1) + %d, m.start_at) > %s)', self::OVERRUN_MINUTES, $now );
        } elseif ( $scope === 'past' ) {
            $where[] = $wpdb->prepare( 'm.start_at IS NOT NULL AND TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1) + %d, m.start_at) <= %s', self::OVERRUN_MINUTES, $now );
        }
        if ( $type_id > 0 ) {
            $where[] = $wpdb->prepare( 'm.type_id = %d', $type_id );
        }

        $order = $scope === 'past' ? 'm.start_at DESC' : "CASE WHEN m.start_at IS NULL THEN 0 ELSE 1 END ASC, m.start_at ASC";
        $limit_sql = $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page + 1, ( $page - 1 ) * $per_page );
        $sql = "
            SELECT m.*, t.name AS type_name, t.color AS type_color, t.slug AS type_slug
            FROM {$wpdb->prefix}iarf_group_meetings m
            LEFT JOIN {$wpdb->prefix}iarf_group_meeting_types t ON t.id = m.type_id
            WHERE " . implode( ' AND ', $where ) . "
            ORDER BY {$order}, m.id DESC
        " . $limit_sql;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every predicate and the numeric limit/offset are prepared above; table prefixes and both ORDER BY alternatives are trusted constants.
        $rows = $wpdb->get_results( $sql );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'meeting_list_read_failed', __( 'Could not load meetings for this group.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        $has_more = count( $rows ) > $per_page;
        if ( $has_more ) $rows = array_slice( $rows, 0, $per_page );

        return [
            'rows' => $rows,
            'has_more' => $has_more,
            'page' => $page,
            'per_page' => $per_page,
        ];
    }

    /**
     * Search canonical meeting rows for one already-authorized group.
     *
     * @return array|WP_Error
     */
    public function search( $group_id, $term, $limit = 40 ) {
        global $wpdb;

        $group_id = (int) $group_id;
        $term = trim( sanitize_text_field( (string) $term ) );
        if ( $term === '' ) return [];
        $limit = max( 1, min( 120, (int) $limit ) );
        $like = '%' . $wpdb->esc_like( $term ) . '%';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.*, t.name AS type_name, t.color AS type_color, t.slug AS type_slug
             FROM {$wpdb->prefix}iarf_group_meetings m
             LEFT JOIN {$wpdb->prefix}iarf_group_meeting_types t ON t.id = m.type_id
             WHERE m.group_id = %d
               AND (
                    m.title LIKE %s
                    OR COALESCE(m.description, '') LIKE %s
                    OR COALESCE(t.name, '') LIKE %s
               )
             ORDER BY
                CASE WHEN m.start_at IS NULL THEN 0 ELSE 1 END ASC,
                m.start_at ASC,
                m.updated_at DESC,
                m.id DESC
             LIMIT %d",
            $group_id,
            $like,
            $like,
            $like,
            $limit
        ) );
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'meeting_search_read_failed', __( 'Could not search meetings for this group.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        return $rows;
    }

    /** Read a type-joined row only within its supplied group. */
    public function find_for_group( $group_id, $meeting_id, $for_update = false ) {
        global $wpdb;
        if ( true === $for_update ) {
            $meeting = $wpdb->get_row( $wpdb->prepare(
                "SELECT m.*, t.name AS type_name, t.color AS type_color, t.slug AS type_slug
                 FROM {$wpdb->prefix}iarf_group_meetings m
                 LEFT JOIN {$wpdb->prefix}iarf_group_meeting_types t ON t.id = m.type_id
                 WHERE m.id = %d AND m.group_id = %d FOR UPDATE",
                (int) $meeting_id,
                (int) $group_id
            ) );
        } else {
            $meeting = $wpdb->get_row( $wpdb->prepare(
                "SELECT m.*, t.name AS type_name, t.color AS type_color, t.slug AS type_slug
                 FROM {$wpdb->prefix}iarf_group_meetings m
                 LEFT JOIN {$wpdb->prefix}iarf_group_meeting_types t ON t.id = m.type_id
                 WHERE m.id = %d AND m.group_id = %d",
                (int) $meeting_id,
                (int) $group_id
            ) );
        }

        return $this->classify_meeting_row( $meeting, $wpdb );
    }

    /** Read the raw canonical row, optionally holding the caller's SQL lock. */
    public function find( $meeting_id, $for_update = false ) {
        global $wpdb;
        if ( true === $for_update ) {
            $meeting = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meetings WHERE id = %d FOR UPDATE",
                (int) $meeting_id
            ) );
        } else {
            $meeting = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meetings WHERE id = %d",
                (int) $meeting_id
            ) );
        }

        return $this->classify_meeting_row( $meeting, $wpdb );
    }

    private function classify_meeting_row( $meeting, $wpdb ) {
        if ( ! empty( $wpdb->last_error ) || ( null !== $meeting && ! is_object( $meeting ) ) ) {
            return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }
        if ( null === $meeting ) {
            return new WP_Error( 'meeting_not_found', __( 'Meeting not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        return $meeting;
    }
}
