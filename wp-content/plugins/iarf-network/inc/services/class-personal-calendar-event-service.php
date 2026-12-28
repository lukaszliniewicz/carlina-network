<?php
/**
 * Actor-owned private events for the personal calendar.
 *
 * These records deliberately do not use the Network Events storage model. The
 * only owner boundary is the user_id supplied by the authenticated transport.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Calendar_Event_Service {
    const DB_VERSION = '1.0.0';
    const ACTION_HOOK = 'iarf_personal_calendar_event_changed';
    const MAX_TITLE_LENGTH = 255;
    const MAX_DESCRIPTION_LENGTH = 10000;
    const MAX_LOCATION_LENGTH = 500;
    const MAX_TIMEZONE_LENGTH = 100;
    const MAX_IDEMPOTENCY_KEY_LENGTH = 128;
    const MIN_IDEMPOTENCY_KEY_LENGTH = 16;

    /** Register only the schema hook; lifecycle consumers subscribe separately. */
    public static function register_hooks() {
        add_action( 'init', array( __CLASS__, 'install_schema' ), 5 );
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_personal_calendar_events';
    }

    public static function install_schema() {
        if ( get_option( 'iarf_personal_calendar_event_db_version' ) === self::DB_VERSION ) return;

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            title varchar(255) NOT NULL,
            description text NOT NULL,
            location varchar(500) NOT NULL DEFAULT '',
            all_day tinyint(1) unsigned NOT NULL DEFAULT 0,
            starts_at datetime DEFAULT NULL,
            ends_at datetime DEFAULT NULL,
            start_date date DEFAULT NULL,
            end_date date DEFAULT NULL,
            timezone varchar(100) NOT NULL DEFAULT 'UTC',
            revision int(10) unsigned NOT NULL DEFAULT 1,
            idempotency_key varchar(128) NOT NULL,
            request_hash char(64) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY actor_idempotency (user_id, idempotency_key),
            KEY actor_timed_range (user_id, starts_at, ends_at),
            KEY actor_all_day_range (user_id, start_date, end_date),
            KEY actor_revision (user_id, revision)
        ) {$charset_collate};";

        dbDelta( $sql );
        $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $installed === $table ) {
            update_option( 'iarf_personal_calendar_event_db_version', self::DB_VERSION, false );
        } else {
            error_log( 'iarf-network: personal calendar event schema installation failed.' );
        }
    }

    /**
     * Return actor-owned events overlapping a UTC MySQL range. Both timed and
     * all-day comparisons are half-open, so all-day end_date remains exclusive.
     */
    public function list_for_range( $user_id, $from_mysql, $to_mysql ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return self::error( 'calendar_auth_required', 'Sign in to view private calendar events.', 401 );

        $utc = new DateTimeZone( 'UTC' );
        $now = new DateTimeImmutable( 'now', $utc );
        if ( '' === trim( (string) $from_mysql ) ) $from_mysql = $now->modify( '-90 days' )->format( 'Y-m-d H:i:s' );
        if ( '' === trim( (string) $to_mysql ) ) $to_mysql = $now->modify( '+365 days' )->format( 'Y-m-d H:i:s' );
        $from = self::normalize_mysql_datetime( $from_mysql );
        $to = self::normalize_mysql_datetime( $to_mysql );
        if ( is_wp_error( $from ) || is_wp_error( $to ) ) return self::error( 'calendar_range_invalid', 'Use UTC MySQL datetimes for the calendar range.', 422 );
        if ( strcmp( $to, $from ) <= 0 ) return self::error( 'calendar_range_invalid', 'The calendar end must be after its start.', 422 );

        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . '
             WHERE user_id = %d AND (
                 (all_day = 0 AND starts_at IS NOT NULL AND ends_at IS NOT NULL AND starts_at < %s AND ends_at > %s)
                 OR
                 (all_day = 1 AND start_date IS NOT NULL AND end_date IS NOT NULL AND CONCAT(start_date, \' 00:00:00\') < %s AND CONCAT(end_date, \' 00:00:00\') > %s)
             )
             ORDER BY COALESCE(starts_at, CONCAT(start_date, \' 00:00:00\')) ASC, id ASC',
            $user_id,
            $to,
            $from,
            $to,
            $from
        ) );

        $events = array();
        foreach ( (array) $rows as $row ) $events[] = self::format_row( $row );
        return $events;
    }

    public function get( $user_id, $id ) {
        $row = $this->get_row( $user_id, $id );
        if ( is_wp_error( $row ) ) return $row;
        return self::format_row( $row );
    }

    /** Validate a create or PATCH payload without writing anything. */
    public function preview( $user_id, array $payload, $existing = null ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return self::error( 'calendar_auth_required', 'Sign in to preview a private calendar event.', 401 );

        $existing_row = null;
        if ( null !== $existing ) {
            if ( is_numeric( $existing ) ) {
                $existing_row = $this->get_row( $user_id, $existing );
                if ( is_wp_error( $existing_row ) ) return $existing_row;
            } elseif ( is_object( $existing ) || is_array( $existing ) ) {
                $existing_row = $existing;
                if ( absint( self::row_value( $existing_row, 'user_id' ) ) !== $user_id ) return self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
            } else {
                return self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
            }
        }

        $base = $existing_row ? self::row_payload( $existing_row ) : null;
        $normalized = $this->normalize_payload( $payload, (bool) $existing_row, $base, false );
        if ( is_wp_error( $normalized ) ) return $normalized;

        if ( $existing_row ) {
            $event = self::format_row( $existing_row );
            $event = array_merge( $event, self::public_payload( $normalized ) );
            $event['id'] = (int) self::row_value( $existing_row, 'id' );
            $event['user_id'] = $user_id;
            $event['revision'] = (int) self::row_value( $existing_row, 'revision', 1 );
        } else {
            $event = self::public_payload( $normalized );
            $event['id'] = 0;
            $event['user_id'] = $user_id;
            $event['revision'] = 0;
            $event['created_at'] = '';
            $event['updated_at'] = '';
        }

        $event['preview'] = true;
        $event['idempotency_replay'] = false;
        $event['replayed'] = false;
        if ( ! $existing_row ) {
            $candidate = $this->find_by_idempotency_key( $user_id, $normalized['idempotency_key'] );
            if ( $candidate && hash_equals( (string) self::row_value( $candidate, 'request_hash' ), $normalized['request_hash'] ) ) {
                $event = self::format_row( $candidate );
                $event['preview'] = true;
                $event['idempotency_replay'] = true;
                $event['replayed'] = true;
            }
        }
        return $event;
    }

    public function create( $user_id, array $payload ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return self::error( 'calendar_auth_required', 'Sign in to create a private calendar event.', 401 );

        $normalized = $this->normalize_payload( $payload, false, null, true );
        if ( is_wp_error( $normalized ) ) return $normalized;

        $existing = $this->find_by_idempotency_key( $user_id, $normalized['idempotency_key'] );
        if ( $existing ) return $this->replay_or_conflict( $existing, $normalized['request_hash'] );

        global $wpdb;
        $now = self::now_mysql();
        $data = array(
            'user_id'         => $user_id,
            'title'           => $normalized['title'],
            'description'     => $normalized['description'],
            'location'        => $normalized['location'],
            'all_day'         => $normalized['all_day'] ? 1 : 0,
            'starts_at'       => $normalized['starts_at'],
            'ends_at'         => $normalized['ends_at'],
            'start_date'      => $normalized['start_date'],
            'end_date'        => $normalized['end_date'],
            'timezone'        => $normalized['timezone'],
            'revision'        => 1,
            'idempotency_key' => $normalized['idempotency_key'],
            'request_hash'    => $normalized['request_hash'],
            'created_at'      => $now,
            'updated_at'      => $now,
        );
        $formats = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' );
        $inserted = $wpdb->insert( self::table(), $data, $formats );
        if ( false === $inserted ) {
            // A concurrent insert may have won the unique-key race.
            $raced = $this->find_by_idempotency_key( $user_id, $normalized['idempotency_key'] );
            if ( $raced ) return $this->replay_or_conflict( $raced, $normalized['request_hash'] );
            return self::error( 'calendar_event_create_failed', 'The private calendar event could not be created.', 500 );
        }

        $id = absint( $wpdb->insert_id );
        $row = $id > 0 ? $this->get_row_object( $user_id, $id ) : null;
        if ( ! $row ) $row = $this->find_by_idempotency_key( $user_id, $normalized['idempotency_key'] );
        if ( ! $row ) return self::error( 'calendar_event_create_failed', 'The private calendar event could not be read back.', 500 );
        $event = self::format_row( $row );
        $event['idempotency_replay'] = false;
        $event['replayed'] = false;
        /** Fires after a private calendar event has been created, updated or deleted. */
        do_action( self::ACTION_HOOK, (int) $event['id'], 'created', $user_id );
        return $event;
    }

    public function update( $user_id, $id, array $payload ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return self::error( 'calendar_auth_required', 'Sign in to update a private calendar event.', 401 );
        if ( ! array_key_exists( 'expected_revision', $payload ) ) return self::error( 'calendar_event_revision_required', 'expected_revision is required for private calendar updates.', 428 );
        $expected_revision = absint( $payload['expected_revision'] );
        if ( $expected_revision < 1 ) return self::error( 'calendar_event_revision_invalid', 'expected_revision must be a positive integer.', 422 );

        $row = $this->get_row_object( $user_id, $id );
        if ( ! $row ) return self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
        $normalized = $this->normalize_payload( $payload, true, self::row_payload( $row ), false );
        if ( is_wp_error( $normalized ) ) return $normalized;

        global $wpdb;
        $set = array();
        $args = array();
        self::append_sql_value( $set, $args, 'title', $normalized['title'] );
        self::append_sql_value( $set, $args, 'description', $normalized['description'] );
        self::append_sql_value( $set, $args, 'location', $normalized['location'] );
        $set[] = 'all_day = %d';
        $args[] = $normalized['all_day'] ? 1 : 0;
        self::append_sql_value( $set, $args, 'starts_at', $normalized['starts_at'] );
        self::append_sql_value( $set, $args, 'ends_at', $normalized['ends_at'] );
        self::append_sql_value( $set, $args, 'start_date', $normalized['start_date'] );
        self::append_sql_value( $set, $args, 'end_date', $normalized['end_date'] );
        self::append_sql_value( $set, $args, 'timezone', $normalized['timezone'] );
        $set[] = 'revision = revision + 1';
        self::append_sql_value( $set, $args, 'updated_at', self::now_mysql() );
        $args[] = absint( $id );
        $args[] = $user_id;
        $args[] = $expected_revision;
        $sql = 'UPDATE ' . self::table() . ' SET ' . implode( ', ', $set ) . ' WHERE id = %d AND user_id = %d AND revision = %d';
        $updated = $wpdb->query( $wpdb->prepare( $sql, $args ) );
        if ( false === $updated ) return self::error( 'calendar_event_update_failed', 'The private calendar event could not be updated.', 500 );
        if ( 0 === (int) $updated ) {
            $current = $this->get_row_object( $user_id, $id );
            if ( ! $current ) return self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
            return self::error( 'calendar_event_revision_conflict', 'The private calendar event changed in another session. Refresh and try again.', 409, array( 'current' => self::format_row( $current ) ) );
        }

        $updated_row = $this->get_row_object( $user_id, $id );
        if ( ! $updated_row ) return self::error( 'calendar_event_update_failed', 'The updated private calendar event could not be read back.', 500 );
        $event = self::format_row( $updated_row );
        $event['idempotency_replay'] = false;
        $event['replayed'] = false;
        do_action( self::ACTION_HOOK, (int) $event['id'], 'updated', $user_id );
        return $event;
    }

    public function delete( $user_id, $id, $expected_revision ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return self::error( 'calendar_auth_required', 'Sign in to delete a private calendar event.', 401 );
        $expected_revision = absint( $expected_revision );
        if ( $expected_revision < 1 ) return self::error( 'calendar_event_revision_invalid', 'expected_revision must be a positive integer.', 422 );

        $row = $this->get_row_object( $user_id, $id );
        if ( ! $row ) return self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
        $event = self::format_row( $row );
        global $wpdb;
        $deleted = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE id = %d AND user_id = %d AND revision = %d',
            absint( $id ), $user_id, $expected_revision
        ) );
        if ( false === $deleted ) return self::error( 'calendar_event_delete_failed', 'The private calendar event could not be deleted.', 500 );
        if ( 0 === (int) $deleted ) {
            $current = $this->get_row_object( $user_id, $id );
            if ( ! $current ) return self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
            return self::error( 'calendar_event_revision_conflict', 'The private calendar event changed in another session. Refresh and try again.', 409, array( 'current' => self::format_row( $current ) ) );
        }
        $event['deleted'] = true;
        $event['idempotency_replay'] = false;
        $event['replayed'] = false;
        do_action( self::ACTION_HOOK, (int) $event['id'], 'deleted', $user_id );
        return $event;
    }

    /** Delete all private events for a user and emit cancellation lifecycle actions. */
    public function erase_user( $user_id ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) return self::error( 'calendar_auth_required', 'A valid user is required for erasure.', 401 );
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id ASC', $user_id ) );
        $ids = array();
        foreach ( (array) $rows as $row ) $ids[] = absint( self::row_value( $row, 'id' ) );
        $ids = array_values( array_filter( array_unique( $ids ) ) );
        if ( empty( $ids ) ) return array( 'removed' => 0, 'ids' => array() );
        $deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE user_id = %d', $user_id ) );
        if ( false === $deleted ) return self::error( 'calendar_event_erasure_failed', 'Private calendar events could not be erased.', 500 );
        foreach ( $ids as $id ) do_action( self::ACTION_HOOK, $id, 'deleted', $user_id );
        return array( 'removed' => (int) $deleted, 'ids' => $ids );
    }

    /** Export only the subject's rows, omitting internal request_hash and owner. */
    public function export_rows( $user_id, $limit = 100, $offset = 0 ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 || ! self::table_exists() ) return array();
        $limit = min( 100, max( 1, absint( $limit ) ) );
        $offset = max( 0, absint( $offset ) );
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT id, title, description, location, all_day, starts_at, ends_at,
                    start_date, end_date, timezone, revision, idempotency_key,
                    created_at, updated_at
             FROM ' . self::table() . ' WHERE user_id = %d
             ORDER BY id ASC LIMIT %d OFFSET %d',
            $user_id, $limit, $offset
        ), ARRAY_A );
    }

    private function normalize_payload( array $payload, $partial, $base, $require_idempotency ) {
        $payload = self::canonicalize_time_aliases( $payload );
        if ( is_wp_error( $payload ) ) return $payload;
        $input = $payload;
        unset( $input['expected_revision'] );
        if ( $partial && is_array( $base ) ) $input = self::merge_partial_payload( $base, $input );

        $title = self::text( $input['title'] ?? '', false );
        if ( '' === $title ) return self::error( 'calendar_event_title_required', 'Give the private calendar event a title.', 422 );
        if ( self::length( $title ) > self::MAX_TITLE_LENGTH ) return self::error( 'calendar_event_title_too_long', 'The private calendar event title is too long.', 422 );
        $description = self::text( $input['description'] ?? '', true );
        if ( self::length( $description ) > self::MAX_DESCRIPTION_LENGTH ) return self::error( 'calendar_event_description_too_long', 'The private calendar event description is too long.', 422 );
        $location = self::text( $input['location'] ?? '', false );
        if ( self::length( $location ) > self::MAX_LOCATION_LENGTH ) return self::error( 'calendar_event_location_too_long', 'The private calendar event location is too long.', 422 );

        $timezone = iarf_canonical_iana_timezone( self::text( $input['timezone'] ?? '', false ) );
        if ( '' === $timezone || self::length( $timezone ) > self::MAX_TIMEZONE_LENGTH ) return self::error( 'calendar_timezone_invalid', 'Choose a valid IANA time zone.', 422 );

        $timed_start = self::first_present( $input, array( 'starts_at', 'start_at', 'start' ) );
        $timed_end = self::first_present( $input, array( 'ends_at', 'end_at', 'end' ) );
        $date_start = self::first_present( $input, array( 'start_date' ) );
        $date_end = self::first_present( $input, array( 'end_date' ) );
        $has_timed = null !== $timed_start || null !== $timed_end;
        $has_dates = null !== $date_start || null !== $date_end;
        $all_day = array_key_exists( 'all_day', $input ) ? self::normalize_boolean( $input['all_day'] ) : ( $has_dates && ! $has_timed ? true : false );
        if ( is_wp_error( $all_day ) ) return $all_day;
        if ( $has_timed && $has_dates ) return self::error( 'calendar_event_time_shape_mixed', 'Use timed starts_at/ends_at or all-day start_date/end_date, not both.', 422 );
        if ( $all_day && $has_timed ) return self::error( 'calendar_event_time_shape_invalid', 'All-day events require start_date and end_date.', 422 );
        if ( ! $all_day && $has_dates ) return self::error( 'calendar_event_time_shape_invalid', 'Timed events require starts_at and ends_at.', 422 );

        $starts_at = null;
        $ends_at = null;
        $start_date = null;
        $end_date = null;
        if ( $all_day ) {
            if ( null === $date_start || null === $date_end || '' === trim( (string) $date_start ) || '' === trim( (string) $date_end ) ) return self::error( 'calendar_event_dates_required', 'All-day events require start_date and end_date.', 422 );
            $start_date = self::normalize_date( $date_start, 'start_date' );
            $end_date = self::normalize_date( $date_end, 'end_date' );
            if ( is_wp_error( $start_date ) ) return $start_date;
            if ( is_wp_error( $end_date ) ) return $end_date;
            if ( strcmp( $end_date, $start_date ) <= 0 ) return self::error( 'calendar_event_date_order_invalid', 'The all-day end date must be later than the start date.', 422 );
        } else {
            if ( null === $timed_start || null === $timed_end || '' === trim( (string) $timed_start ) || '' === trim( (string) $timed_end ) ) return self::error( 'calendar_event_times_required', 'Timed events require starts_at and ends_at.', 422 );
            $starts_at = self::normalize_instant( $timed_start, 'starts_at' );
            $ends_at = self::normalize_instant( $timed_end, 'ends_at' );
            if ( is_wp_error( $starts_at ) ) return $starts_at;
            if ( is_wp_error( $ends_at ) ) return $ends_at;
            if ( strcmp( $ends_at, $starts_at ) <= 0 ) return self::error( 'calendar_event_time_order_invalid', 'The event end must be after its start.', 422 );
        }

        $idempotency_key = array_key_exists( 'idempotency_key', $input ) ? trim( (string) $input['idempotency_key'] ) : (string) ( $base['idempotency_key'] ?? '' );
        if ( ( $require_idempotency || '' !== $idempotency_key ) && ! preg_match( '/^[A-Za-z0-9_.:-]{' . self::MIN_IDEMPOTENCY_KEY_LENGTH . ',' . self::MAX_IDEMPOTENCY_KEY_LENGTH . '}$/', $idempotency_key ) ) return self::error( 'calendar_event_idempotency_invalid', 'idempotency_key must contain 16-128 safe characters.', 422 );
        if ( $partial && is_array( $base ) && array_key_exists( 'idempotency_key', $payload ) && $idempotency_key !== (string) $base['idempotency_key'] ) return self::error( 'calendar_event_idempotency_immutable', 'idempotency_key cannot be changed on an existing private event.', 422 );

        $normalized = array(
            'title' => $title, 'description' => $description, 'location' => $location,
            'all_day' => (bool) $all_day, 'starts_at' => $starts_at, 'ends_at' => $ends_at,
            'start_date' => $start_date, 'end_date' => $end_date, 'timezone' => $timezone,
            'idempotency_key' => $idempotency_key,
        );
        $canonical = array(
            'title' => $normalized['title'], 'description' => $normalized['description'],
            'location' => $normalized['location'], 'all_day' => $normalized['all_day'],
            'starts_at' => $normalized['starts_at'], 'ends_at' => $normalized['ends_at'],
            'start_date' => $normalized['start_date'], 'end_date' => $normalized['end_date'],
            'timezone' => $normalized['timezone'],
        );
        $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : json_encode( $canonical );
        $normalized['request_hash'] = hash( 'sha256', (string) $json );
        return $normalized;
    }

    private function get_row( $user_id, $id ) {
        $row = $this->get_row_object( $user_id, $id );
        return $row ? $row : self::error( 'calendar_event_not_found', 'Private calendar event not found.', 404 );
    }

    private function get_row_object( $user_id, $id ) {
        $user_id = absint( $user_id );
        $id = absint( $id );
        if ( $user_id <= 0 || $id <= 0 ) return null;
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND id = %d', $user_id, $id ) );
    }

    private function find_by_idempotency_key( $user_id, $key ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND idempotency_key = %s', absint( $user_id ), (string) $key ) );
    }

    private function replay_or_conflict( $row, $request_hash ) {
        $existing_hash = (string) self::row_value( $row, 'request_hash' );
        if ( '' !== $existing_hash && hash_equals( $existing_hash, (string) $request_hash ) ) {
            $event = self::format_row( $row );
            $event['idempotency_replay'] = true;
            $event['replayed'] = true;
            return $event;
        }
        return self::error( 'calendar_event_idempotency_conflict', 'idempotency_key has already been used for a different private calendar event.', 409, array( 'current' => self::format_row( $row ) ) );
    }

    private static function format_row( $row ) {
        $all_day = (bool) self::row_value( $row, 'all_day' );
        return array(
            'id' => absint( self::row_value( $row, 'id' )), 'user_id' => absint( self::row_value( $row, 'user_id' )),
            'title' => (string) self::row_value( $row, 'title' ), 'description' => (string) self::row_value( $row, 'description' ),
            'location' => (string) self::row_value( $row, 'location' ), 'all_day' => $all_day,
            'starts_at' => $all_day ? null : self::mysql_to_iso( self::row_value( $row, 'starts_at' )),
            'ends_at' => $all_day ? null : self::mysql_to_iso( self::row_value( $row, 'ends_at' )),
            'start_date' => $all_day ? (string) self::row_value( $row, 'start_date' ) : null,
            'end_date' => $all_day ? (string) self::row_value( $row, 'end_date' ) : null,
            'start' => $all_day ? (string) self::row_value( $row, 'start_date' ) : self::mysql_to_iso( self::row_value( $row, 'starts_at' )),
            'end' => $all_day ? (string) self::row_value( $row, 'end_date' ) : self::mysql_to_iso( self::row_value( $row, 'ends_at' )),
            'timezone' => (string) self::row_value( $row, 'timezone', 'UTC' ),
            'revision' => max( 1, (int) self::row_value( $row, 'revision', 1 )),
            'idempotency_key' => (string) self::row_value( $row, 'idempotency_key' ),
            'created_at' => self::mysql_to_iso( self::row_value( $row, 'created_at' )),
            'updated_at' => self::mysql_to_iso( self::row_value( $row, 'updated_at' )),
            'idempotency_replay' => false,
            'replayed' => false,
        );
    }

    private static function public_payload( array $normalized ) {
        $event = $normalized;
        unset( $event['request_hash'] );
        $event['starts_at'] = $event['starts_at'] ? self::mysql_to_iso( $event['starts_at'] ) : null;
        $event['ends_at'] = $event['ends_at'] ? self::mysql_to_iso( $event['ends_at'] ) : null;
        $event['start'] = $event['all_day'] ? $event['start_date'] : $event['starts_at'];
        $event['end'] = $event['all_day'] ? $event['end_date'] : $event['ends_at'];
        $event['revision'] = 0;
        $event['idempotency_replay'] = false;
        $event['replayed'] = false;
        return $event;
    }

    private static function row_payload( $row ) {
        $all_day = (bool) self::row_value( $row, 'all_day' );
        $row_start = self::row_value( $row, 'starts_at' );
        $row_end = self::row_value( $row, 'ends_at' );
        $row_start_date = self::row_value( $row, 'start_date' );
        $row_end_date = self::row_value( $row, 'end_date' );
        if ( ! $row_start ) $row_start = self::row_value( $row, 'start' );
        if ( ! $row_end ) $row_end = self::row_value( $row, 'end' );
        if ( ! $row_start_date ) $row_start_date = self::row_value( $row, 'start' );
        if ( ! $row_end_date ) $row_end_date = self::row_value( $row, 'end' );
        return array(
            'title' => (string) self::row_value( $row, 'title' ), 'description' => (string) self::row_value( $row, 'description' ),
            'location' => (string) self::row_value( $row, 'location' ), 'all_day' => $all_day,
            'starts_at' => $all_day ? null : self::mysql_to_iso( $row_start ),
            'ends_at' => $all_day ? null : self::mysql_to_iso( $row_end ),
            'start_date' => $all_day ? (string) $row_start_date : null,
            'end_date' => $all_day ? (string) $row_end_date : null,
            'timezone' => (string) self::row_value( $row, 'timezone', 'UTC' ),
            'idempotency_key' => (string) self::row_value( $row, 'idempotency_key' ),
        );
    }

    private static function append_sql_value( array &$set, array &$args, $column, $value ) {
        if ( null === $value ) { $set[] = $column . ' = NULL'; return; }
        $set[] = $column . ' = %s';
        $args[] = (string) $value;
    }

    private static function normalize_instant( $value, $field ) {
        $value = trim( (string) $value );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) return self::error( 'calendar_event_instant_invalid', $field . ' must be an RFC3339 instant with an offset.', 422 );
        try {
            $date = new DateTimeImmutable( $value );
            $errors = DateTimeImmutable::getLastErrors();
            if ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) throw new Exception( 'invalid date' );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Exception $error ) {
            return self::error( 'calendar_event_instant_invalid', $field . ' must be a valid RFC3339 instant.', 422 );
        }
    }

    private static function normalize_date( $value, $field ) {
        $value = trim( (string) $value );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) return self::error( 'calendar_event_date_invalid', $field . ' must use YYYY-MM-DD.', 422 );
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );
        $errors = DateTimeImmutable::getLastErrors();
        if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) || $date->format( 'Y-m-d' ) !== $value ) return self::error( 'calendar_event_date_invalid', $field . ' must be a valid YYYY-MM-DD date.', 422 );
        return $value;
    }

    private static function normalize_mysql_datetime( $value ) {
        $value = trim( (string) $value );
        if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
            $date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
            $errors = DateTimeImmutable::getLastErrors();
            return ( $date && ( ! is_array( $errors ) || ( ! $errors['warning_count'] && ! $errors['error_count'] ) ) && $date->format( 'Y-m-d H:i:s' ) === $value ) ? $value : new WP_Error( 'invalid_datetime' );
        }
        $normalized = self::normalize_instant( $value, 'range' );
        return is_wp_error( $normalized ) ? new WP_Error( 'invalid_datetime' ) : $normalized;
    }

    private static function normalize_boolean( $value ) {
        if ( is_bool( $value ) ) return $value;
        if ( is_int( $value ) || ctype_digit( (string) $value ) ) {
            if ( 0 === (int) $value ) return false;
            if ( 1 === (int) $value ) return true;
        }
        $value = strtolower( trim( (string) $value ) );
        if ( 'false' === $value ) return false;
        if ( 'true' === $value ) return true;
        return self::error( 'calendar_event_all_day_invalid', 'all_day must be boolean.', 422 );
    }

    private static function first_present( array $payload, array $keys ) {
        $found = null;
        foreach ( $keys as $key ) {
            if ( ! array_key_exists( $key, $payload ) ) continue;
            if ( null !== $found && (string) $found !== (string) $payload[ $key ] ) return null;
            $found = $payload[ $key ];
        }
        return $found;
    }

    private static function canonicalize_time_aliases( array $payload ) {
        foreach ( array( array( 'start', 'starts_at' ), array( 'end', 'ends_at' ) ) as $aliases ) {
            list( $public_key, $canonical_key ) = $aliases;
            if ( ! array_key_exists( $public_key, $payload ) ) continue;
            if ( array_key_exists( $canonical_key, $payload ) && (string) $payload[ $public_key ] !== (string) $payload[ $canonical_key ] ) {
                return self::error( 'calendar_event_time_shape_mixed', 'Use one start/end field shape, not conflicting aliases.', 422 );
            }
            $payload[ $canonical_key ] = $payload[ $public_key ];
            unset( $payload[ $public_key ] );
        }
        return $payload;
    }

    /**
     * A partial update merges into the stored event. The time shape it sets replaces the stored times of
     * the other shape, so a change from timed to all-day, or back, is not refused as a mix of both.
     */
    private static function merge_partial_payload( array $base, array $payload ) {
        $sets_timed = self::has_any_key( $payload, array( 'starts_at', 'start_at', 'start', 'ends_at', 'end_at', 'end' ) );
        $sets_dates = self::has_any_key( $payload, array( 'start_date', 'end_date' ) );
        if ( $sets_timed !== $sets_dates ) {
            $other_shape = $sets_timed ? array( 'start_date', 'end_date' ) : array( 'starts_at', 'ends_at' );
            foreach ( $other_shape as $key ) unset( $base[ $key ] );
            if ( ! array_key_exists( 'all_day', $payload ) ) $base['all_day'] = $sets_dates;
        }
        return array_merge( $base, $payload );
    }

    private static function has_any_key( array $payload, array $keys ) {
        foreach ( $keys as $key ) {
            if ( array_key_exists( $key, $payload ) ) return true;
        }
        return false;
    }

    private static function text( $value, $textarea ) {
        if ( $textarea && function_exists( 'sanitize_textarea_field' ) ) return sanitize_textarea_field( (string) $value );
        return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $value ) : trim( strip_tags( (string) $value ) );
    }

    private static function length( $value ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
    }

    private static function mysql_to_iso( $value ) {
        if ( empty( $value ) ) return null;
        try { return ( new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ); } catch ( Exception $error ) { return null; }
    }

    private static function now_mysql() {
        return function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
    }

    private static function row_value( $row, $field, $default = '' ) {
        if ( is_object( $row ) && isset( $row->{$field} ) ) return $row->{$field};
        if ( is_array( $row ) && array_key_exists( $field, $row ) ) return $row[ $field ];
        return $default;
    }

    private static function table_exists() {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
    }

    private static function error( $code, $message, $status, array $extra = array() ) {
        return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
    }
}
