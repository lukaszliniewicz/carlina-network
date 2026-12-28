<?php
/**
 * Network-owned persistence boundary for Calendar events and scheduling data.
 *
 * Historical table names remain unchanged, but callers outside the Events
 * module must use this repository instead of depending on their schema.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Events_Repository {
    /** @var array<string,bool> Request-local table availability cache. */
    private static $table_exists_cache = [];

    private static function table( $suffix ) {
        global $wpdb;
        return $wpdb->prefix . 'iarf_cal_' . sanitize_key( (string) $suffix );
    }

    private static function table_exists( $suffix ) {
        global $wpdb;
        $table = self::table( $suffix );
        if ( ! array_key_exists( $table, self::$table_exists_cache ) ) {
            self::$table_exists_cache[ $table ] = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        }
        return self::$table_exists_cache[ $table ];
    }

    /**
     * Match a participant ID in wp_json_encode() output without prefix
     * collisions (for example, actor 1178 must not match actor 11780).
     */
    private static function participant_identity_pattern( $user_id ) {
        return '"id"[[:space:]]*:[[:space:]]*"?' . absint( $user_id ) . '"?[[:space:]]*[,}]';
    }

    public static function event_count() {
        if ( ! self::table_exists( 'events' ) ) return null;
        global $wpdb;
        $table = self::table( 'events' );
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
    }

    public static function event_resource( $event_id ) {
        $event_id = absint( $event_id );
        if ( ! $event_id || ! self::table_exists( 'events' ) ) return null;
        global $wpdb;
        $table = self::table( 'events' );
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id, created_by, working_group_id, status, allowed_users
             FROM {$table} WHERE id = %d LIMIT 1",
            $event_id
        ) );
    }

    public static function event_start_date( $event_id ) {
        $event_id = absint( $event_id );
        if ( ! $event_id ) return '';
        $dates = self::event_start_dates( [ $event_id ] );
        return isset( $dates[ $event_id ] ) ? $dates[ $event_id ] : '';
    }

    /**
     * Which of these events belong to a group.
     *
     * @param int[] $event_ids Event identifiers.
     * @return int[]
     */
    public static function events_of_group( array $event_ids, int $group_id ): array {
        $event_ids = array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) );
        if ( ! $event_ids || $group_id <= 0 || ! self::table_exists( 'events' ) ) return [];

        global $wpdb;
        $table = self::table( 'events' );
        $placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE working_group_id = %d AND id IN ({$placeholders})",
            $group_id,
            ...$event_ids
        ) ) );
    }

    /** Read source identity through the Events persistence boundary. */
    public static function event_source( $event_id ) {
        $event_id = absint( $event_id );
        if ( ! $event_id || ! self::table_exists( 'events' ) ) return null;
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            'SELECT source_type, source_id, source_sub_id FROM %i WHERE id = %d LIMIT 1',
            self::table( 'events' ),
            $event_id
        ) );
    }

    /**
     * Fetch Calendar start dates in one query for cross-module projections.
     *
     * @param int[] $event_ids Event identifiers.
     * @return array<int,string> Start dates keyed by event identifier.
     */
    public static function event_start_dates( $event_ids ) {
        $event_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $event_ids ) ) ) );
        if ( empty( $event_ids ) || ! self::table_exists( 'events' ) ) return [];

        global $wpdb;
        $table = self::table( 'events' );
        $placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, start_date FROM {$table} WHERE id IN ({$placeholders})",
            ...$event_ids
        ) );
        $dates = [];
        foreach ( (array) $rows as $row ) {
            $dates[ (int) $row->id ] = (string) $row->start_date;
        }
        return $dates;
    }

    public static function find_event_by_source_revision( $source_type, $source_id, $source_sub_id, $source_revision ) {
        $source_type = sanitize_key( (string) $source_type );
        $source_id = absint( $source_id );
        $source_sub_id = absint( $source_sub_id );
        $source_revision = sanitize_text_field( (string) $source_revision );
        if ( ! $source_type || ! $source_id || ! $source_sub_id || ! $source_revision || ! self::table_exists( 'events' ) ) {
            return 0;
        }
        global $wpdb;
        $table = self::table( 'events' );
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE source_type = %s AND source_id = %d AND source_sub_id = %d
               AND source_revision = %s AND parent_id = 0
             ORDER BY id ASC LIMIT 1",
            $source_type,
            $source_id,
            $source_sub_id,
            $source_revision
        ) );
    }

    /** Resolve the canonical root event owned by another Network domain. */
    public static function find_event_by_source( $source_type, $source_id, $source_sub_id, $event_id = 0 ) {
        $source_type = sanitize_key( (string) $source_type );
        $source_id = absint( $source_id );
        $source_sub_id = absint( $source_sub_id );
        $event_id = absint( $event_id );
        if ( ! $source_type || ! $source_id || ! $source_sub_id ) return 0;
        global $wpdb;
        $table = self::table( 'events' );
        try {
            if ( $event_id > 0 ) {
                $value = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$table}
                     WHERE id = %d AND source_type = %s AND source_id = %d AND source_sub_id = %d AND parent_id = 0
                     ORDER BY id ASC LIMIT 1",
                    $event_id,
                    $source_type,
                    $source_id,
                    $source_sub_id
                ) );
            } else {
                $value = $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM {$table}
                     WHERE source_type = %s AND source_id = %d AND source_sub_id = %d AND parent_id = 0
                     ORDER BY id ASC LIMIT 1",
                    $source_type,
                    $source_id,
                    $source_sub_id
                ) );
            }
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'calendar_source_read_failed', 'Could not resolve the calendar event source.', [ 'status' => 503, 'retryable' => true ] );
        }

        if ( ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'calendar_source_read_failed', 'Could not resolve the calendar event source.', [ 'status' => 503, 'retryable' => true ] );
        }
        if ( null === $value ) return 0;
        if ( is_int( $value ) && $value >= 0 ) return $value;
        if ( is_string( $value ) && ctype_digit( $value ) ) return (int) $value;

        return new WP_Error( 'calendar_source_read_failed', 'Could not resolve the calendar event source.', [ 'status' => 503, 'retryable' => true ] );
    }

    public static function roster_resource( $roster_id ) {
        $roster_id = absint( $roster_id );
        if ( ! $roster_id || ! self::table_exists( 'rosters' ) ) return null;
        global $wpdb;
        $table = self::table( 'rosters' );
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id, group_id FROM {$table} WHERE id = %d LIMIT 1",
            $roster_id
        ) );
    }

    public static function group_roster_record( $group_id, $roster_id ) {
        $group_id = absint( $group_id );
        $roster_id = absint( $roster_id );
        if ( ! $group_id || ! $roster_id || ! self::table_exists( 'rosters' ) ) return null;
        global $wpdb;
        $table = self::table( 'rosters' );
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id, group_id FROM {$table} WHERE id = %d AND group_id = %d LIMIT 1",
            $roster_id,
            $group_id
        ) );
    }

    public static function roster_item_resource( $item_id ) {
        $item_id = absint( $item_id );
        if ( ! $item_id || ! self::table_exists( 'roster_items' ) || ! self::table_exists( 'rosters' ) ) return null;
        global $wpdb;
        $items = self::table( 'roster_items' );
        $rosters = self::table( 'rosters' );
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT i.id, i.manager_id, r.group_id
             FROM {$items} i
             INNER JOIN {$rosters} r ON r.id = i.roster_id
             WHERE i.id = %d LIMIT 1",
            $item_id
        ) );
    }

    public static function roster_items_due_for_reminders() {
        if ( ! self::table_exists( 'roster_items' ) || ! self::table_exists( 'rosters' ) ) return array();
        global $wpdb;
        $items = self::table( 'roster_items' );
        $rosters = self::table( 'rosters' );
        return (array) $wpdb->get_results(
            "SELECT i.id, i.roster_id, i.name AS item_name, i.date AS item_date,
                    i.end_date AS item_end_date, i.timezone, i.participants,
                    r.name AS roster_name, r.group_id, r.item_name_singular,
                    r.reminder_hours_before, r.container_type
             FROM {$items} i
             INNER JOIN {$rosters} r ON i.roster_id = r.id
             WHERE (i.date > UTC_TIMESTAMP() OR (i.end_date IS NOT NULL AND i.end_date > UTC_TIMESTAMP()))
               AND i.participants IS NOT NULL
               AND i.participants != ''
               AND i.participants != '{}'
               AND i.status != 'Cancelled'"
        );
    }

    /**
     * Marks duties as notified for the start they were reminded for. The participants are read
     * again just before the write, and only roles still held by the person who was reminded are
     * marked. The write also requires the item's updated_at to be the value just read, as the
     * sign-up does. A change in between leaves the marks to the next run; the delivery ledger
     * keeps that run from sending again.
     *
     * @param array<string,int> $roles Role name => user id that was reminded.
     */
    public static function mark_roster_roles_notified( $item_id, array $roles, $start_key ) {
        $item_id = absint( $item_id );
        if ( ! $item_id || empty( $roles ) || ! self::table_exists( 'roster_items' ) ) return false;
        global $wpdb;
        $table = self::table( 'roster_items' );
        $item = $wpdb->get_row( $wpdb->prepare( "SELECT participants, updated_at FROM {$table} WHERE id = %d", $item_id ) );
        if ( ! $item ) return false;

        $participants = json_decode( (string) $item->participants, true );
        if ( ! is_array( $participants ) ) return false;
        $marked = false;
        foreach ( $roles as $role => $user_id ) {
            $held = $participants[ $role ] ?? null;
            if ( ! is_array( $held ) || (int) ( $held['id'] ?? 0 ) !== (int) $user_id ) continue;
            $participants[ $role ]['notified'] = true;
            $participants[ $role ]['notified_for'] = (string) $start_key;
            $marked = true;
        }
        if ( ! $marked ) return true;

        return false !== $wpdb->update(
            $table,
            array( 'participants' => wp_json_encode( $participants ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
            array( 'id' => $item_id, 'updated_at' => (string) $item->updated_at ),
            array( '%s', '%s' ),
            array( '%d', '%s' )
        );
    }

    public static function update_roster_item_participants( $item_id, array $participants ) {
        $item_id = absint( $item_id );
        if ( ! $item_id || ! self::table_exists( 'roster_items' ) ) return false;
        global $wpdb;
        return false !== $wpdb->update(
            self::table( 'roster_items' ),
            array( 'participants' => wp_json_encode( $participants ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
            array( 'id' => $item_id ),
            array( '%s', '%s' ),
            array( '%d' )
        );
    }

    public static function personal_event_rows(
        array $group_ids,
        array $saved_ids,
        array $course_ids,
        array $linked_event_ids,
        $from_mysql,
        $to_mysql
    ) {
        if ( ! self::table_exists( 'events' ) || ! self::table_exists( 'categories' ) ) return array();
        $group_ids = array_values( array_unique( array_filter( array_map( 'absint', $group_ids ) ) ) );
        $saved_ids = array_values( array_unique( array_filter( array_map( 'absint', $saved_ids ) ) ) );
        $course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
        $linked_event_ids = array_values( array_unique( array_filter( array_map( 'absint', $linked_event_ids ) ) ) );
        $conditions = array();
        if ( $group_ids ) $conditions[] = 'e.working_group_id IN (' . implode( ',', $group_ids ) . ')';
        if ( $saved_ids ) $conditions[] = 'e.id IN (' . implode( ',', $saved_ids ) . ')';
        if ( $linked_event_ids ) $conditions[] = 'e.id IN (' . implode( ',', $linked_event_ids ) . ')';
        if ( $course_ids ) {
            $conditions[] = "(e.source_type = 'iarf_lms' AND e.source_id IN (" . implode( ',', $course_ids ) . '))';
        }
        if ( ! $conditions ) return array();

        global $wpdb;
        $events = self::table( 'events' );
        $categories = self::table( 'categories' );
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT e.*, COALESCE(c.category_name, 'Uncategorized') AS category_name
             FROM {$events} e
             LEFT JOIN {$categories} c ON c.id = e.category_id
             WHERE e.status = 'approved'
               AND (e.event_type IS NULL OR e.event_type != 'session')
               AND NOT (
                   e.source_type = 'iarf_lms'
                   AND e.event_type = 'parent'
                   AND EXISTS (
                       SELECT 1
                       FROM {$events} occurrence
                       WHERE occurrence.parent_id = e.id
                         AND occurrence.event_type = 'session'
                   )
               )
               AND e.start_date IS NOT NULL
               AND e.start_date < %s
               AND COALESCE(e.end_date, TIMESTAMPADD(HOUR, 1, e.start_date)) >= %s
               AND (" . implode( ' OR ', $conditions ) . ")
             ORDER BY e.start_date ASC
             LIMIT 2000",
            (string) $to_mysql,
            (string) $from_mysql
        ) );
    }

    /**
     * Keep Events-owned subscription presentation aligned with an explicit
     * Network actor timezone without exposing table ownership to consumers.
     */
    public static function sync_actor_subscription_timezone( $user_id, $email, $timezone ) {
        $user_id = absint( $user_id );
        $email = sanitize_email( (string) $email );
        $timezone = sanitize_text_field( (string) $timezone );
        if ( ! $user_id || ! is_email( $email ) || '' === $timezone ) return false;

        global $wpdb;
        $updated = false;
        foreach ( array( 'subscriptions', 'reminder_subscriptions' ) as $suffix ) {
            if ( ! self::table_exists( $suffix ) ) continue;
            $table = self::table( $suffix );
            $count = $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET updated_at = CASE WHEN timezone = %s THEN updated_at ELSE UTC_TIMESTAMP() END, timezone = %s
                 WHERE user_id = %d OR email = %s",
                $timezone,
                $timezone,
                $user_id,
                $email
            ) );
            $updated = false !== $count || $updated;
        }
        return $updated;
    }

    /**
     * Return pending Events reminder coverage for one actor and a bounded set
     * of already-authorized event IDs.
     */
    public static function actor_notification_coverage( $user_id, $email, array $event_ids ) {
        $user_id = absint( $user_id );
        $email = sanitize_email( (string) $email );
        $event_ids = array_slice(
            array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) ),
            0,
            2000
        );
        if (
            ! $user_id
            || ! is_email( $email )
            || empty( $event_ids )
            || ! self::table_exists( 'notifications' )
        ) {
            return array();
        }

        global $wpdb;
        $table = self::table( 'notifications' );
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, event_id, type, remind_before, notify_at
             FROM {$table}
             WHERE (user_id = %d OR email = %s) AND status = %s
               AND event_id IN (" . implode( ',', $event_ids ) . ')
             ORDER BY remind_before ASC, id ASC',
            $user_id,
            $email,
            'pending'
        ) );
    }

    public static function personal_data_rows( $user_id, $email, $limit, $offset ) {
        $user_id = absint( $user_id );
        $email = sanitize_email( (string) $email );
        $limit = max( 1, absint( $limit ) );
        $offset = max( 0, absint( $offset ) );
        $result = array(
            'events' => array(),
            'subscriptions' => array(),
            'reminders' => array(),
            'notifications' => array(),
            'roster_items' => array(),
        );
        if ( ! $user_id ) return $result;

        global $wpdb;
        if ( self::table_exists( 'events' ) ) {
            $events = self::table( 'events' );
            $result['events'] = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT id, title, status, start_date, end_date, event_timezone,
                        login_not_required, working_group_id, created_by, contact_user_id,
                        IF(FIND_IN_SET(%d, COALESCE(allowed_users, '')) > 0, 1, 0) AS explicitly_allowed,
                        created_at, updated_at
                 FROM {$events}
                 WHERE created_by = %d OR contact_user_id = %d
                    OR FIND_IN_SET(%d, COALESCE(allowed_users, '')) > 0
                 ORDER BY id ASC LIMIT %d OFFSET %d",
                $user_id,
                $user_id,
                $user_id,
                $user_id,
                $limit,
                $offset
            ), ARRAY_A );
        }

        $identity_queries = array(
            'subscriptions' => array(
                'table' => 'subscriptions',
                'columns' => 'id, email, categories, organisers, status, timezone, created_at, updated_at',
                'where' => 'email = %s OR user_id = %d',
                'args' => array( $email, $user_id ),
            ),
            'reminders' => array(
                'table' => 'reminder_subscriptions',
                'columns' => 'id, email, user_id, categories, organisers, remind_before, status, created_at, updated_at',
                'where' => 'email = %s OR user_id = %d',
                'args' => array( $email, $user_id ),
            ),
            'notifications' => array(
                'table' => 'notifications',
                'columns' => 'id, event_id, email, user_id, notify_at, status, type, created_at',
                'where' => 'email = %s OR user_id = %d',
                'args' => array( $email, $user_id ),
            ),
        );
        foreach ( $identity_queries as $key => $query ) {
            if ( ! self::table_exists( $query['table'] ) ) continue;
            $table = self::table( $query['table'] );
            $result[ $key ] = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT {$query['columns']} FROM {$table}
                 WHERE {$query['where']} ORDER BY id ASC LIMIT %d OFFSET %d",
                ...array_merge( $query['args'], array( $limit, $offset ) )
            ), ARRAY_A );
        }

        if ( self::table_exists( 'roster_items' ) ) {
            $items = self::table( 'roster_items' );
            $participant_pattern = self::participant_identity_pattern( $user_id );
            $result['roster_items'] = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT id, roster_id, name, date, end_date, timezone, manager_id, participants,
                        status, created_by, created_at, updated_at
                 FROM {$items}
                 WHERE created_by = %d OR manager_id = %d OR participants REGEXP %s
                 ORDER BY id ASC LIMIT %d OFFSET %d",
                $user_id,
                $user_id,
                $participant_pattern,
                $limit,
                $offset
            ), ARRAY_A );
        }
        return $result;
    }

    public static function erase_personal_data( $user_id, $email ) {
        $user_id = absint( $user_id );
        $email = sanitize_email( (string) $email );
        $removed = false;
        $retained = false;
        if ( ! $user_id ) return array( 'removed' => false, 'retained' => false );
        global $wpdb;

        foreach ( array(
            array( 'subscriptions', 'email = %s OR user_id = %d', array( $email, $user_id ) ),
            array( 'reminder_subscriptions', 'email = %s OR user_id = %d', array( $email, $user_id ) ),
            array( 'notifications', 'email = %s OR user_id = %d', array( $email, $user_id ) ),
        ) as $identity ) {
            if ( ! self::table_exists( $identity[0] ) ) continue;
            $table = self::table( $identity[0] );
            $count = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$identity[1]}", ...$identity[2] ) );
            $removed = (int) $count > 0 || $removed;
        }

        if ( self::table_exists( 'events' ) ) {
            $events = self::table( 'events' );
            foreach ( array( 'created_by', 'contact_user_id' ) as $column ) {
                $count = $wpdb->update( $events, array( $column => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( $column => $user_id ), array( '%d', '%s' ), array( '%d' ) );
                if ( (int) $count > 0 ) {
                    $removed = true;
                    $retained = true;
                }
            }
            $allowed_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, allowed_users FROM {$events}
                 WHERE FIND_IN_SET(%d, COALESCE(allowed_users, '')) > 0",
                $user_id
            ), ARRAY_A );
            foreach ( (array) $allowed_rows as $row ) {
                $ids = array_values( array_diff(
                    array_values( array_filter( array_map( 'absint', explode( ',', (string) $row['allowed_users'] ) ) ) ),
                    array( $user_id )
                ) );
                $wpdb->update(
                    $events,
                    array( 'allowed_users' => implode( ',', $ids ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
                    array( 'id' => (int) $row['id'] ),
                    array( '%s', '%s' ),
                    array( '%d' )
                );
                $removed = true;
                $retained = true;
            }
        }

        if ( self::table_exists( 'roster_items' ) ) {
            $items = self::table( 'roster_items' );
            foreach ( array( 'created_by', 'manager_id' ) as $column ) {
                $count = $wpdb->update( $items, array( $column => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( $column => $user_id ), array( '%d', '%s' ), array( '%d' ) );
                if ( (int) $count > 0 ) {
                    $removed = true;
                    $retained = true;
                }
            }
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, participants FROM {$items} WHERE participants REGEXP %s",
                self::participant_identity_pattern( $user_id )
            ), ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $participants = json_decode( (string) $row['participants'], true );
                if ( ! is_array( $participants ) ) continue;
                $changed = false;
                foreach ( $participants as $role => $participant ) {
                    if ( (int) ( $participant['id'] ?? 0 ) === $user_id ) {
                        unset( $participants[ $role ] );
                        $changed = true;
                    }
                }
                if ( $changed ) {
                    self::update_roster_item_participants( (int) $row['id'], $participants );
                    $removed = true;
                    $retained = true;
                }
            }
        }

        if ( self::table_exists( 'rosters' ) ) {
            $count = $wpdb->update(
                self::table( 'rosters' ),
                array( 'contact_email' => null, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
                array( 'contact_email' => $email ),
                array( '%s', '%s' ),
                array( '%s' )
            );
            if ( (int) $count > 0 ) {
                $removed = true;
                $retained = true;
            }
        }
        return array( 'removed' => $removed, 'retained' => $retained );
    }

    /**
     * The event texts where a file can be named, as [ table, primary key, text column, author column ]. Media privacy reads
     * them here, because the Calendar tables are read only by the Events module.
     */
    public static function media_text_sources(): array {
        global $wpdb;
        $events = $wpdb->prefix . 'iarf_cal_events';
        return [
            [ $events, [ 'id' => '%d' ], 'description', null ],
            [ $events, [ 'id' => '%d' ], 'image_url', null ],
        ];
    }
}
