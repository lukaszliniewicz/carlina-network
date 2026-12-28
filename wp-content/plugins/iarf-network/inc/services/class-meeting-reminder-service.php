<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-resource-lock.php';
require_once __DIR__ . '/class-meeting-notification-policy.php';

/** Durable, preference-respecting reminders for canonical group meetings. */
final class IARF_Meeting_Reminder_Service {
    const DB_VERSION = '1.0.0';
    const ACTION_HOOK = 'iarf_meeting_reminder_deliver';
    const ACTION_GROUP = 'iarf-meeting-reminders';
    const SWEEP_HOOK = 'iarf_meeting_reminder_sweep';
    const MAX_ATTEMPTS = 4; // Initial delivery plus three retries.
    const RETRY_DELAYS = [ 60, 300, 900 ];
    const PROCESSING_MARKER = 'waiting_for_shared_delivery';
    const PROCESSING_WAIT = 901; // Shared ledger processing claims expire after fifteen minutes.
    const REPAIR_CURSOR_OPTION = 'iarf_meeting_reminder_repair_cursor';

    public static function defaults(): array {
        return [ 'enabled' => false, 'days_before' => [ 3, 1 ], 'audience' => 'group', 'channels' => [ 'email', 'in_app', 'push' ] ];
    }

    public static function normalize( $value ) {
        if ( $value instanceof stdClass ) $value = (array) $value;
        if ( ! is_array( $value ) || ( $value && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) return self::config_error();
        $defaults = self::defaults();
        if ( array_diff( array_keys( $value ), array_keys( $defaults ) ) ) return self::config_error();
        $config = array_merge( $defaults, $value );
        if ( ! is_bool( $config['enabled'] ) || ! is_string( $config['audience'] ) || ! in_array( $config['audience'], [ 'group', 'selected' ], true ) ) return self::config_error();
        if ( ! is_array( $config['days_before'] ) || array_values( $config['days_before'] ) !== $config['days_before'] || count( $config['days_before'] ) > 6 ) return self::config_error();
        foreach ( $config['days_before'] as $days ) {
            if ( ! is_int( $days ) || $days < 1 || $days > 365 ) return self::config_error();
        }
        $config['days_before'] = array_values( array_unique( $config['days_before'] ) );
        rsort( $config['days_before'], SORT_NUMERIC );
        if ( ! is_array( $config['channels'] ) || array_values( $config['channels'] ) !== $config['channels'] || count( $config['channels'] ) > 3 ) return self::config_error();
        foreach ( $config['channels'] as $channel ) {
            if ( ! is_string( $channel ) || ! in_array( $channel, $defaults['channels'], true ) ) return self::config_error();
        }
        $config['channels'] = array_values( array_intersect( $defaults['channels'], $config['channels'] ) );
        if ( $config['enabled'] && ( ! $config['days_before'] || ! $config['channels'] ) ) return self::config_error();
        return $config;
    }

    private static function config_error() {
        return new WP_Error( 'meeting_reminders_invalid', __( 'Invalid meeting reminder configuration.', 'iarf-network' ), [ 'status' => 400, 'path' => '/reminders' ] );
    }

    public static function schema(): array {
        return [
            'type' => 'object', 'additionalProperties' => false,
            'properties' => [
                'enabled' => [ 'type' => 'boolean', 'default' => false ],
                'days_before' => [ 'type' => 'array', 'maxItems' => 6, 'items' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 365 ], 'default' => [ 3, 1 ] ],
                'audience' => [ 'type' => 'string', 'enum' => [ 'group', 'selected' ], 'default' => 'group' ],
                'channels' => [ 'type' => 'array', 'maxItems' => 3, 'items' => [ 'type' => 'string', 'enum' => [ 'email', 'in_app', 'push' ] ], 'default' => [ 'email', 'in_app', 'push' ] ],
            ],
        ];
    }

    /** Legacy NULL, corrupt JSON and invalid shapes always remain disabled. */
    public static function decode( $json ): array {
        if ( ! is_string( $json ) || '' === $json ) return self::defaults();
        $decoded = json_decode( $json );
        if ( ! $decoded instanceof stdClass ) return self::defaults();
        $config = self::normalize( $decoded );
        return is_wp_error( $config ) ? self::defaults() : $config;
    }

    public static function register_hooks(): void {
        add_action( 'init', [ __CLASS__, 'install_schema' ], 6 );
        add_action( 'init', [ __CLASS__, 'ensure_sweeper' ], 7 );
        add_action( 'iarf_group_meeting_changed', [ __CLASS__, 'meeting_changed' ], 10, 2 );
        add_action( self::ACTION_HOOK, [ __CLASS__, 'deliver' ], 10, 2 );
        add_action( self::SWEEP_HOOK, [ __CLASS__, 'sweep_due' ] );
        add_filter( 'cron_schedules', [ __CLASS__, 'cron_schedules' ] );
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'iarf_meeting_reminder_occurrences';
    }

    public static function install_schema() {
        if ( get_option( 'iarf_meeting_reminder_db_version' ) === self::DB_VERSION ) return true;
        global $wpdb;
        if ( ! function_exists( 'dbDelta' ) ) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            meeting_id bigint(20) unsigned NOT NULL,
            group_id bigint(20) unsigned NOT NULL,
            start_at datetime NOT NULL,
            notify_at datetime NOT NULL,
            lead_days smallint(5) unsigned NOT NULL,
            revision int(10) unsigned NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'active',
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            last_error text DEFAULT NULL,
            config_hash varchar(64) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY meeting_start_lead (meeting_id, start_at, lead_days),
            KEY due_status (status, notify_at),
            KEY meeting (meeting_id)
        ) {$collate};" );
        $columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 );
        if ( ! empty( $wpdb->last_error ) || array_diff( [ 'id', 'meeting_id', 'group_id', 'start_at', 'notify_at', 'lead_days', 'revision', 'status', 'attempts', 'last_error', 'config_hash', 'created_at', 'updated_at' ], (array) $columns ) ) return self::error( 'schema_failed' );
        $indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ) );
        if ( ! empty( $wpdb->last_error ) ) return self::error( 'schema_failed' );
        $keys = [];
        $unique = [];
        foreach ( (array) $indexes as $index ) {
            $keys[ $index->Key_name ][ (int) $index->Seq_in_index ] = $index->Column_name;
            $unique[ $index->Key_name ] = 0 === (int) $index->Non_unique;
        }
        foreach ( $keys as &$key ) { ksort( $key ); $key = array_values( $key ); }
        unset( $key );
        if ( ( $keys['PRIMARY'] ?? [] ) !== [ 'id' ] || ( $keys['meeting_start_lead'] ?? [] ) !== [ 'meeting_id', 'start_at', 'lead_days' ] || empty( $unique['meeting_start_lead'] ) || ( $keys['due_status'] ?? [] ) !== [ 'status', 'notify_at' ] || ( $keys['meeting'] ?? [] ) !== [ 'meeting_id' ] ) return self::error( 'schema_failed' );
        update_option( 'iarf_meeting_reminder_db_version', self::DB_VERSION, false );
        return true;
    }

    public static function cron_schedules( $schedules ): array {
        $schedules['iarf_meeting_reminders_five_minutes'] = [ 'interval' => 300, 'display' => 'Meeting reminder recovery' ];
        return $schedules;
    }

    public static function ensure_sweeper(): void {
        if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) wp_schedule_event( time() + 300, 'iarf_meeting_reminders_five_minutes', self::SWEEP_HOOK );
    }

    public static function meeting_changed( $meeting_id, $action = '' ) {
        unset( $action );
        return self::reconcile( $meeting_id );
    }

    private static function error( $suffix ) {
        return new WP_Error( 'meeting_reminder_' . $suffix, __( 'Meeting reminder operation failed.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
    }

    private static function meeting( $meeting_id, $group_id = 0 ) {
        global $wpdb;
        if ( $group_id > 0 ) {
            $row = $wpdb->get_row( $wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d AND group_id = %d LIMIT 1',
                $wpdb->prefix . 'iarf_group_meetings', (int) $meeting_id, (int) $group_id
            ) );
        } else {
            $row = $wpdb->get_row( $wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d LIMIT 1',
                $wpdb->prefix . 'iarf_group_meetings', (int) $meeting_id
            ) );
        }
        return ! empty( $wpdb->last_error ) ? self::error( 'read_failed' ) : $row;
    }

    private static function occurrence( $id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', self::table(), (int) $id ) );
        return ! empty( $wpdb->last_error ) ? self::error( 'read_failed' ) : $row;
    }

    private static function timestamp( $mysql ): int {
        if ( ! is_string( $mysql ) ) return 0;
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $mysql, new DateTimeZone( 'UTC' ) );
        return $date && $date->format( 'Y-m-d H:i:s' ) === $mysql ? $date->getTimestamp() : 0;
    }

    private static function hash( array $config ): string {
        return hash( 'sha256', wp_json_encode( $config ) );
    }

    public static function reconcile( $meeting_id ) {
        return IARF_Meeting_Resource_Lock::run( 'meeting-reminder-reconcile', (int) $meeting_id, static function() use ( $meeting_id ) {
            global $wpdb;
            $meeting = self::meeting( $meeting_id );
            if ( is_wp_error( $meeting ) ) return $meeting;
            $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meeting_id = %d ORDER BY id ASC', self::table(), (int) $meeting_id ) );
            if ( ! empty( $wpdb->last_error ) ) return self::error( 'read_failed' );
            $config = self::decode( $meeting->reminders_json ?? null );
            $now = time();
            $start = self::timestamp( $meeting->start_at ?? null );
            $enabled = $meeting && (int) $meeting->group_id > 0 && 'scheduled' === (string) $meeting->status && $start > $now && $config['enabled'];
            $hash = self::hash( $config );
            $existing = [];
            foreach ( (array) $rows as $row ) {
                if ( 'sent' === $row->status ) {
                    if ( $meeting && (string) $row->start_at === (string) $meeting->start_at ) $existing[ (int) $row->lead_days ] = $row;
                    continue;
                }
                $keep = $enabled && (int) $row->group_id === (int) $meeting->group_id && (string) $row->start_at === (string) $meeting->start_at && in_array( (int) $row->lead_days, $config['days_before'], true );
                if ( ! $keep ) {
                    if ( in_array( $row->status, [ 'active', 'failed' ], true ) && ! self::cancel( $row ) ) return self::error( 'save_failed' );
                    continue;
                }
                $existing[ (int) $row->lead_days ] = $row;
            }
            if ( ! $enabled ) return [ 'status' => 'disabled', 'occurrence_ids' => [] ];
            $ids = [];
            $schedule_failed = false;
            foreach ( $config['days_before'] as $days ) {
                $row = $existing[ $days ] ?? null;
                if ( $row && 'sent' === $row->status ) { $ids[] = (int) $row->id; continue; }
                $notify = $start - $days * 86400;
                $active = $row && in_array( $row->status, [ 'active', 'failed' ], true );
                if ( $notify <= $now && ! $active ) continue; // Never backfill a newly enabled lead.
                $data = [ 'meeting_id' => (int) $meeting_id, 'group_id' => (int) $meeting->group_id, 'start_at' => $meeting->start_at, 'notify_at' => gmdate( 'Y-m-d H:i:s', $notify ), 'lead_days' => $days, 'config_hash' => $hash, 'status' => 'active', 'attempts' => 0, 'last_error' => null, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
                if ( $row ) {
                    if ( $row->config_hash !== $hash || ! $active ) {
                        $data['revision'] = (int) $row->revision + 1;
                        if ( 1 !== $wpdb->update( self::table(), $data, [ 'id' => (int) $row->id, 'revision' => (int) $row->revision ] ) ) return self::error( 'save_failed' );
                        self::unschedule( $row );
                        $row = self::occurrence( $row->id );
                    }
                } else {
                    $data['revision'] = 1;
                    $data['created_at'] = $data['updated_at'];
                    if ( ! $wpdb->insert( self::table(), $data ) ) return self::error( 'save_failed' );
                    $row = self::occurrence( $wpdb->insert_id );
                }
                if ( is_wp_error( $row ) || ! $row ) return self::error( 'read_failed' );
                $ids[] = (int) $row->id;
                if ( (int) $row->attempts < self::MAX_ATTEMPTS && ! self::schedule( $row ) ) $schedule_failed = true;
            }
            if ( $schedule_failed ) return self::error( 'schedule_failed' );
            return [ 'status' => 'scheduled', 'occurrence_ids' => $ids ];
        } );
    }

    private static function ready_at( $row ): int {
        $due = self::timestamp( $row->notify_at );
        if ( self::PROCESSING_MARKER === (string) $row->last_error ) return max( $due, self::timestamp( $row->updated_at ) + self::PROCESSING_WAIT );
        if ( (int) $row->attempts > 0 ) $due = max( $due, self::timestamp( $row->updated_at ) + self::RETRY_DELAYS[ min( 2, (int) $row->attempts - 1 ) ] );
        return $due;
    }

    private static function schedule( $row ): bool {
        $args = [ (int) $row->id, (int) $row->revision ];
        $at = max( time() + 1, self::ready_at( $row ) );
        try {
            if ( function_exists( 'as_schedule_single_action' ) ) {
                if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::ACTION_HOOK, $args, self::ACTION_GROUP ) ) return true;
                // Bundled AS uniqueness is hook/group-wide: dedupe exact arguments instead.
                return (bool) as_schedule_single_action( $at, self::ACTION_HOOK, $args, self::ACTION_GROUP, false );
            }
            if ( wp_next_scheduled( self::ACTION_HOOK, $args ) ) return true;
            $result = wp_schedule_single_event( $at, self::ACTION_HOOK, $args, true );
            return true === $result;
        } catch ( Throwable $error ) { return false; }
    }

    private static function unschedule( $row ): void {
        $args = [ (int) $row->id, (int) $row->revision ];
        if ( function_exists( 'as_unschedule_all_actions' ) ) as_unschedule_all_actions( self::ACTION_HOOK, $args, self::ACTION_GROUP );
        wp_clear_scheduled_hook( self::ACTION_HOOK, $args );
    }

    private static function cancel( $row, $status = 'cancelled' ): bool {
        global $wpdb;
        $saved = $wpdb->update( self::table(), [ 'status' => $status, 'revision' => (int) $row->revision + 1, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $row->id, 'revision' => (int) $row->revision ] );
        if ( 1 !== $saved ) return false;
        self::unschedule( $row );
        return true;
    }

    public static function sweep_due() {
        global $wpdb;
        // notify_at is the immutable occurrence due time; updated_at controls retry backoff.
        $now = time();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, revision FROM %i WHERE status IN ('active', 'failed') AND notify_at <= %s AND (attempts < %d OR last_error = %s) AND ((last_error = %s AND updated_at <= %s) OR (COALESCE(last_error, '') <> %s AND (attempts = 0 OR (attempts = 1 AND updated_at <= %s) OR (attempts = 2 AND updated_at <= %s) OR (attempts >= 3 AND updated_at <= %s)))) ORDER BY notify_at ASC, id ASC LIMIT 100",
            self::table(), gmdate( 'Y-m-d H:i:s', $now ), self::MAX_ATTEMPTS, self::PROCESSING_MARKER,
            self::PROCESSING_MARKER, gmdate( 'Y-m-d H:i:s', $now - self::PROCESSING_WAIT ), self::PROCESSING_MARKER,
            gmdate( 'Y-m-d H:i:s', $now - 60 ), gmdate( 'Y-m-d H:i:s', $now - 300 ), gmdate( 'Y-m-d H:i:s', $now - 900 )
        ) );
        if ( ! empty( $wpdb->last_error ) ) return self::error( 'read_failed' );
        foreach ( (array) $rows as $row ) self::deliver( $row->id, $row->revision );
        $repair = self::repair_missing_occurrences();
        if ( is_wp_error( $repair ) ) return $repair;
        return count( (array) $rows );
    }

    /** Recover hooks which failed before they could persist their first occurrence. */
    private static function repair_missing_occurrences() {
        global $wpdb;
        $cursor = max( 0, (int) get_option( self::REPAIR_CURSOR_OPTION ) );
        $meetings = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, reminders_json FROM %i WHERE id > %d AND status = 'scheduled' AND start_at > %s AND reminders_json IS NOT NULL ORDER BY id ASC LIMIT 100",
            $wpdb->prefix . 'iarf_group_meetings', $cursor, gmdate( 'Y-m-d H:i:s' )
        ) );
        if ( ! empty( $wpdb->last_error ) ) return self::error( 'repair_read_failed' );
        foreach ( (array) $meetings as $meeting ) {
            if ( ! self::decode( $meeting->reminders_json )['enabled'] ) continue;
            $result = self::reconcile( $meeting->id );
            // A failed page must remain eligible on the next pass.
            if ( is_wp_error( $result ) ) return $result;
        }
        $next_cursor = count( (array) $meetings ) < 100 ? 0 : (int) end( $meetings )->id;
        update_option( self::REPAIR_CURSOR_OPTION, $next_cursor, false );
        return count( (array) $meetings );
    }

    private static function can_access( $meeting, $user_id ): bool {
        if ( ! function_exists( 'iarf_notification_user_is_active' ) || ! iarf_notification_user_is_active( $user_id ) ) return false;
        if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) return false;
        return iarf_meetings_user_can_view_group( $user_id, (int) $meeting->group_id ) || iarf_meetings_user_is_participant( $user_id, (int) $meeting->id, (int) $meeting->group_id );
    }

    private static function recipients( $meeting, array $config ): array {
        $ids = iarf_meetings_get_participant_user_ids( (int) $meeting->id, (int) $meeting->group_id );
        if ( 'group' === $config['audience'] && function_exists( 'groups_get_group_members' ) ) {
            $members = groups_get_group_members( [ 'group_id' => (int) $meeting->group_id, 'per_page' => -1, 'exclude_admins_mods' => false ] );
            foreach ( (array) ( $members['members'] ?? [] ) as $member ) $ids[] = (int) $member->id;
        }
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function( $id ) { return $id > 0; } ) ) );
        $ids = IARF_Meeting_Notification_Policy::filter( (int) $meeting->id, $ids, (int) $meeting->group_id );
        // Someone who said they cannot come to this start is not reminded of it.
        return array_values( array_filter( $ids, static function( $id ) use ( $meeting ) {
            return self::can_access( $meeting, $id ) && ! IARF_Attendance_Replies::declined( 'meeting', (int) $meeting->id, (int) $id, (string) $meeting->start_at );
        } ) );
    }

    public static function deliver( $id, $revision ) {
        return IARF_Meeting_Resource_Lock::run( 'meeting-reminder-delivery', (int) $id, static function() use ( $id, $revision ) {
            global $wpdb;
            $row = self::occurrence( $id );
            if ( is_wp_error( $row ) ) return $row;
            if ( ! $row || (int) $row->revision !== (int) $revision || ! in_array( $row->status, [ 'active', 'failed' ], true ) || ( (int) $row->attempts >= self::MAX_ATTEMPTS && self::PROCESSING_MARKER !== (string) $row->last_error ) ) return [ 'status' => 'inert' ];
            $meeting = self::meeting( $row->meeting_id, $row->group_id );
            if ( is_wp_error( $meeting ) ) return $meeting;
            $config = self::decode( $meeting->reminders_json ?? null );
            if ( ! $meeting || 'scheduled' !== (string) $meeting->status || ! $config['enabled'] || (string) $meeting->start_at !== (string) $row->start_at || ! in_array( (int) $row->lead_days, $config['days_before'], true ) ) {
                return self::cancel( $row ) ? [ 'status' => 'cancelled' ] : self::error( 'save_failed' );
            }
            if ( self::timestamp( $row->start_at ) <= time() ) return self::cancel( $row, 'expired' ) ? [ 'status' => 'expired' ] : self::error( 'save_failed' );
            if ( self::hash( $config ) !== $row->config_hash ) {
                $result = self::reconcile( $row->meeting_id );
                return is_wp_error( $result ) ? $result : [ 'status' => 'stale' ];
            }
            if ( self::ready_at( $row ) > time() ) { self::schedule( $row ); return [ 'status' => 'early' ]; }
            $ids = self::recipients( $meeting, $config );
            if ( ! $ids ) return self::cancel( $row ) ? [ 'status' => 'cancelled' ] : self::error( 'save_failed' );
            if ( ! function_exists( 'iarf_calendar_timed_delivery_identity' ) || ! function_exists( 'iarf_notification_deliver_once' ) || ! function_exists( 'iarf_notification_delivery_table' ) || ! function_exists( 'iarf_notification_delivery_attempts_exhausted' ) || ! function_exists( 'iarf_send_meeting_reminder_channel' ) ) return self::error( 'delivery_unavailable' );
            // Persist the attempt before transport: crashed workers remain recoverable and bounded.
            $attempts = min( self::MAX_ATTEMPTS, (int) $row->attempts + 1 );
            $updated = gmdate( 'Y-m-d H:i:s' );
            if ( 1 !== $wpdb->update( self::table(), [ 'status' => 'failed', 'attempts' => $attempts, 'updated_at' => $updated, 'last_error' => 'Delivery interrupted or incomplete.' ], [ 'id' => (int) $id, 'revision' => (int) $revision ] ) ) return self::error( 'save_failed' );
            $identity = iarf_calendar_timed_delivery_identity( 'meeting', (int) $meeting->id, $row->start_at, (int) $row->lead_days * 1440 );
            $failed = false;
            $pending = false;
            $eligible_channels = 0;
            foreach ( $ids as $user_id ) {
                // Read again at the moment of sending: a "no" given since the list was made stops this person's reminder.
                // It is checked here, not in the send closure, because a closure that returns false is a failed send.
                if ( IARF_Attendance_Replies::declined( 'meeting', (int) $meeting->id, (int) $user_id, (string) $meeting->start_at ) ) continue;
                foreach ( $config['channels'] as $channel ) {
                    if ( ! iarf_notification_channel_is_enabled( $user_id, $channel, (int) $meeting->group_id, 'activity', false ) ) continue;
                    $eligible_channels++;
                    if ( iarf_notification_delivery_attempts_exhausted( $identity['source_type'], $identity['source_id'], $user_id, $channel, self::MAX_ATTEMPTS ) ) { $failed = true; continue; }
                    iarf_notification_deliver_once( $identity['source_type'], $identity['source_id'], $user_id, $channel, static function() use ( $channel, $user_id, $meeting, $row ) {
                        // A hook may invalidate the occurrence while an earlier recipient is sending.
                        $current = self::occurrence( $row->id );
                        $latest = self::meeting( $meeting->id, $meeting->group_id );
                        if ( is_wp_error( $current ) || is_wp_error( $latest ) ) return false;
                        if ( ! $current || ! $latest || (int) $current->revision !== (int) $row->revision || ! in_array( $current->status, [ 'active', 'failed' ], true ) ) return false;
                        $config = self::decode( $latest->reminders_json ?? null );
                        // An unsent automatic reminder must not consume a personal reminder's identity.
                        if ( ! $config['enabled'] || self::hash( $config ) !== $row->config_hash || 'scheduled' !== (string) $latest->status || (string) $latest->start_at !== (string) $row->start_at || self::timestamp( $latest->start_at ) <= time() ) return false;
                        if ( 'selected' === $config['audience'] && ! iarf_meetings_user_is_participant( $user_id, (int) $latest->id, (int) $latest->group_id ) ) return false;
                        if ( ! self::can_access( $latest, $user_id ) || ! IARF_Meeting_Notification_Policy::allows( (int) $latest->id, $user_id, (int) $latest->group_id ) || ! iarf_notification_channel_is_enabled( $user_id, $channel, (int) $latest->group_id, 'activity', false ) ) return false;
                        return iarf_send_meeting_reminder_channel( $channel, $user_id, $latest, $current );
                    } );
                    // The shared wrapper also returns true for an already-processing claim.
                    // Only a checked terminal ledger state proves this channel completed.
                    $delivery = $wpdb->get_row( $wpdb->prepare(
                        'SELECT status FROM %i WHERE source_type = %s AND source_id = %d AND recipient_id = %d AND channel = %s LIMIT 1',
                        iarf_notification_delivery_table(), $identity['source_type'], $identity['source_id'], $user_id, $channel
                    ) );
                    if ( ! empty( $wpdb->last_error ) ) return self::error( 'ledger_read_failed' );
                    if ( $delivery && 'processing' === $delivery->status ) $pending = true;
                    elseif ( ! $delivery || ! in_array( $delivery->status, [ 'sent', 'skipped' ], true ) ) $failed = true;
                }
            }
            if ( $pending && ! $failed ) $attempts = (int) $row->attempts;
            $status = ( $failed || $pending ) ? 'failed' : ( $eligible_channels ? 'sent' : 'suppressed' );
            $last_error = $pending ? self::PROCESSING_MARKER : ( $failed ? 'One or more reminder channels failed.' : null );
            if ( 1 !== $wpdb->update( self::table(), [ 'status' => $status, 'attempts' => $attempts, 'last_error' => $last_error ], [ 'id' => (int) $id, 'revision' => (int) $revision ] ) ) return self::error( 'save_failed' );
            if ( $pending || ( $failed && $attempts < self::MAX_ATTEMPTS ) ) {
                $retry = clone $row;
                $retry->attempts = $attempts;
                $retry->updated_at = $updated;
                $retry->last_error = $last_error;
                self::unschedule( $row );
                self::schedule( $retry );
            }
            return [ 'status' => $status, 'attempts' => $attempts ];
        } );
    }

    /** Minimal recipient-authorized data for the parent-owned channel formatter. */
    public static function notification_snapshot( $occurrence_id, $recipient_id ) {
        $row = self::occurrence( $occurrence_id );
        if ( is_wp_error( $row ) ) return $row;
        if ( ! $row ) return self::error( 'not_found' );
        $meeting = self::meeting( $row->meeting_id, $row->group_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $meeting || (string) $meeting->start_at !== (string) $row->start_at || ! self::can_access( $meeting, (int) $recipient_id ) || ! IARF_Meeting_Notification_Policy::allows( (int) $meeting->id, (int) $recipient_id, (int) $meeting->group_id ) ) return new WP_Error( 'meeting_reminder_forbidden', __( 'Meeting reminder is unavailable.', 'iarf-network' ), [ 'status' => 403 ] );
        if ( ! function_exists( 'iarf_meeting_reminder_url' ) ) return self::error( 'link_unavailable' );
        return [ 'title' => (string) $meeting->title, 'url' => iarf_meeting_reminder_url( $meeting ), 'start_at' => (string) $meeting->start_at, 'timezone' => (string) ( $meeting->timezone ?? 'UTC' ) ];
    }
}
