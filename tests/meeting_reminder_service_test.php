<?php
/** Isolated SQLite acceptance of scheduler behavior and the real notification ledger. */
declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
const MINUTE_IN_SECONDS = 60;
const HOUR_IN_SECONDS = 3600;
final class WP_Error {
    public function __construct( public string $code, public string $message = '', public array $data = [] ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }
function wp_json_encode( $value ): string { return json_encode( $value, JSON_THROW_ON_ERROR ); }
function current_time( $type, $utc = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
function add_action( ...$args ): void { $GLOBALS['hooks'][] = $args; }
function add_filter( ...$args ): void { $GLOBALS['hooks'][] = $args; }
function get_option( $key ) { return $GLOBALS['options'][ $key ] ?? false; }
function update_option( $key, $value, ...$unused ): bool { $GLOBALS['options'][ $key ] = $value; $GLOBALS['option_autoload'][ $key ] = $unused[0] ?? null; return true; }
function dbDelta( $sql ): void { $GLOBALS['schema_sql'] = $sql; }
function wp_next_scheduled( $hook, $args = [] ) { return $GLOBALS['queue'][ $hook . json_encode( $args ) ] ?? false; }
function wp_schedule_single_event( $at, $hook, $args, $wp_error = false ) {
    if ( $GLOBALS['enqueue_error'] ) return $wp_error ? new WP_Error( 'schedule_failed', 'Disposable queue failure.' ) : false;
    if ( $GLOBALS['enqueue_fail'] ) return false;
    $GLOBALS['queue'][ $hook . json_encode( $args ) ] = $at;
    return true;
}
function wp_schedule_event( $at, $recurrence, $hook ): bool { $GLOBALS['recurrences'][ $hook ] = $recurrence; return wp_schedule_single_event( $at, $hook, [] ); }
function wp_clear_scheduled_hook( $hook, $args = [] ): void { unset( $GLOBALS['queue'][ $hook . json_encode( $args ) ] ); }
function groups_get_group_members( $args ): array { return [ 'members' => array_map( static fn( $id ) => (object) [ 'id' => $id ], $GLOBALS['members'][ $args['group_id'] ] ?? [] ) ]; }
function iarf_notification_user_is_active( $id ): bool { return ! in_array( $id, $GLOBALS['inactive'], true ); }
function iarf_user_is_approved( $id ): bool { return ! in_array( $id, $GLOBALS['unapproved'], true ); }
function iarf_meetings_user_can_view_group( $id, $group ): bool { return in_array( $id, $GLOBALS['members'][ $group ] ?? [], true ); }
function iarf_meetings_get_participant_user_ids( $id, $group = 0 ): array {
    global $wpdb;
    return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM wp_iarf_group_meeting_participants WHERE meeting_id=%d AND group_id=%d AND status IN ('invited','accepted','active')", $id, $group ) ) );
}
function iarf_meetings_user_is_participant( $user, $id, $group = 0 ): bool { return in_array( $user, iarf_meetings_get_participant_user_ids( $id, $group ), true ); }
function iarf_notification_channel_is_enabled( $id, $channel, $group = 0, $context = 'activity', $force = false ): bool {
    check( 'activity' === $context && false === $force, 'automatic reminder never bypasses preferences' );
    return $GLOBALS['preferences'][ $id ][ $channel ] ?? true;
}
function iarf_meeting_reminder_url( $meeting ): string { return 'https://example.test/network/groups/test/meetings/' . $meeting->id; }
function iarf_send_meeting_reminder_channel( $channel, $user, $meeting, $occurrence ): bool {
    $key = $user . ':' . $channel;
    $GLOBALS['dispatches'][] = $key;
    if ( ( $GLOBALS['transport_fail'][ $key ] ?? 0 ) > 0 ) { $GLOBALS['transport_fail'][ $key ]--; return false; }
    $GLOBALS['sent'][] = $key;
    if ( ! empty( $GLOBALS['during_send'] ) ) { $callback = $GLOBALS['during_send']; $GLOBALS['during_send'] = null; $callback( $occurrence ); }
    return true;
}

final class ReminderTestDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public bool $lock_busy = false;
    public bool $missing_column = false;
    public bool $missing_unique = false;
    public bool $read_failure = false;
    public bool $repair_read_failure = false;
    public PDO $pdo;
    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_group_meetings (id INTEGER PRIMARY KEY,group_id INTEGER,status TEXT,start_at TEXT,title TEXT,timezone TEXT,reminders_json TEXT,notification_audience TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_group_meeting_participants (meeting_id INTEGER,group_id INTEGER,user_id INTEGER,status TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_meeting_reminder_occurrences (id INTEGER PRIMARY KEY AUTOINCREMENT,meeting_id INTEGER,group_id INTEGER,start_at TEXT,notify_at TEXT,lead_days INTEGER,revision INTEGER,status TEXT,attempts INTEGER,last_error TEXT,config_hash TEXT,created_at TEXT,updated_at TEXT,UNIQUE(meeting_id,start_at,lead_days))' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_notification_deliveries (source_type TEXT,source_id INTEGER,recipient_id INTEGER,channel TEXT,status TEXT,attempts INTEGER,locked_at TEXT,created_at TEXT,updated_at TEXT,sent_at TEXT,last_error TEXT,UNIQUE(source_type,source_id,recipient_id,channel))' );
    }
    public function get_charset_collate(): string { return ''; }
    public function prepare( $sql, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%[sdi]/', function( $m ) use ( $args, &$i ) {
            $v = $args[ $i++ ];
            return '%d' === $m[0] ? (string) (int) $v : ( '%i' === $m[0] ? '"' . str_replace( '"', '""', $v ) . '"' : $this->pdo->quote( (string) $v ) );
        }, $sql );
    }
    public function query( $sql ) {
        $this->last_error = '';
        $sql = str_replace( 'INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql );
        try { return $this->pdo->exec( $sql ); } catch ( Throwable $e ) { $this->last_error = $e->getMessage(); return false; }
    }
    public function get_results( $sql ): array {
        $this->last_error = '';
        if ( $this->read_failure ) { $this->last_error = 'disposable injected read failure'; return []; }
        if ( $this->repair_read_failure && str_contains( $sql, 'SELECT id, reminders_json FROM' ) ) { $this->last_error = 'disposable injected repair scan failure'; return []; }
        if ( str_starts_with( $sql, 'SHOW INDEX' ) ) {
            $rows = [];
            foreach ( [ 'PRIMARY' => [ 'id' ], 'meeting_start_lead' => [ 'meeting_id', 'start_at', 'lead_days' ], 'due_status' => [ 'status', 'notify_at' ], 'meeting' => [ 'meeting_id' ] ] as $name => $columns ) {
                foreach ( $columns as $n => $column ) $rows[] = (object) [ 'Key_name' => $name, 'Seq_in_index' => $n + 1, 'Column_name' => $column, 'Non_unique' => in_array( $name, [ 'PRIMARY', 'meeting_start_lead' ], true ) && ! $this->missing_unique ? 0 : 1 ];
            }
            return $rows;
        }
        $sql = preg_replace( '/DATE_SUB\((\x27[^\x27]+\x27), INTERVAL CASE WHEN attempts = 1 THEN 60 WHEN attempts = 2 THEN 300 ELSE 900 END SECOND\)/', "datetime($1, '-' || CASE WHEN attempts = 1 THEN 60 WHEN attempts = 2 THEN 300 ELSE 900 END || ' seconds')", $sql );
        try { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ ); } catch ( Throwable $e ) { $this->last_error = $e->getMessage(); return []; }
    }
    public function get_row( $sql ) { return $this->get_results( $sql )[0] ?? null; }
    public function get_col( $sql, $index = 0 ): array {
        if ( str_starts_with( $sql, 'SHOW COLUMNS' ) ) {
            $columns = array_column( $this->pdo->query( 'PRAGMA table_info(wp_iarf_meeting_reminder_occurrences)' )->fetchAll( PDO::FETCH_ASSOC ), 'name' );
            return $this->missing_column ? array_diff( $columns, [ 'revision' ] ) : $columns;
        }
        return array_map( static fn( $row ) => array_values( (array) $row )[ $index ], $this->get_results( $sql ) );
    }
    public function get_var( $sql ) {
        $this->last_error = '';
        if ( str_contains( $sql, 'GET_LOCK' ) ) return $this->lock_busy ? 0 : 1;
        if ( str_contains( $sql, 'RELEASE_LOCK' ) ) return 1;
        return $this->get_col( $sql )[0] ?? null;
    }
    public function insert( $table, $data ) {
        $sql = 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $data ), '?' ) ) . ')';
        try { $this->pdo->prepare( $sql )->execute( array_values( $data ) ); $this->insert_id = (int) $this->pdo->lastInsertId(); return 1; } catch ( Throwable $e ) { $this->last_error = $e->getMessage(); return false; }
    }
    public function update( $table, $data, $where ) {
        $sql = 'UPDATE ' . $table . ' SET ' . implode( ',', array_map( static fn( $key ) => $key . '=?', array_keys( $data ) ) ) . ' WHERE ' . implode( ' AND ', array_map( static fn( $key ) => $key . '=?', array_keys( $where ) ) );
        try { $s = $this->pdo->prepare( $sql ); $s->execute( array_merge( array_values( $data ), array_values( $where ) ) ); $this->last_error = ''; return $s->rowCount(); } catch ( Throwable $e ) { $this->last_error = $e->getMessage(); return false; }
    }
}
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meeting-reminder-service.php';
function check( $condition, string $message ): void { if ( ! $condition ) throw new RuntimeException( $message ); }
require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
function reset_fixture(): void {
    $GLOBALS['wpdb'] = new ReminderTestDB();
    foreach ( [ 'queue', 'recurrences', 'options', 'option_autoload', 'transport_fail', 'dispatches', 'sent', 'inactive', 'unapproved', 'preferences', 'hooks' ] as $key ) $GLOBALS[ $key ] = [];
    $GLOBALS['enqueue_fail'] = false;
    $GLOBALS['enqueue_error'] = false;
    $GLOBALS['during_send'] = null;
    $GLOBALS['members'] = [ 10 => [ 1, 2 ] ];
}
function meeting_fixture( array $config = [], int $days = 5, string $status = 'scheduled' ): void {
    global $wpdb;
    $config = IARF_Meeting_Reminder_Service::normalize( array_merge( [ 'enabled' => true ], $config ) );
    check( ! is_wp_error( $config ), 'fixture config valid' );
    $wpdb->insert( 'wp_iarf_group_meetings', [ 'id' => 7, 'group_id' => 10, 'status' => $status, 'start_at' => gmdate( 'Y-m-d H:i:s', time() + $days * 86400 ), 'title' => 'Fixture', 'timezone' => 'Europe/Warsaw', 'reminders_json' => wp_json_encode( $config ), 'notification_audience' => 'group' ] );
    $wpdb->insert( 'wp_iarf_group_meeting_participants', [ 'meeting_id' => 7, 'group_id' => 10, 'user_id' => 3, 'status' => 'invited' ] );
}
function occurrences(): array { return $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_iarf_meeting_reminder_occurrences ORDER BY lead_days DESC' ); }
function set_due( $row ): object {
    global $wpdb;
    // Shift the canonical occurrence in the disposable DB, preserving its elapsed UTC lead.
    $start = time() + (int) $row->lead_days * 86400 - 2;
    $wpdb->update( 'wp_iarf_group_meetings', [ 'start_at' => gmdate( 'Y-m-d H:i:s', $start ) ], [ 'id' => 7 ] );
    $wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'start_at' => gmdate( 'Y-m-d H:i:s', $start ), 'notify_at' => gmdate( 'Y-m-d H:i:s', $start - (int) $row->lead_days * 86400 ) ], [ 'id' => $row->id ] );
    return $wpdb->get_row( 'SELECT * FROM wp_iarf_meeting_reminder_occurrences WHERE id=' . $row->id );
}

reset_fixture();
foreach ( [ null, false, 1, 'yes', [ 'enabled' => 1 ], [ 'days_before' => [ '3' ] ], [ 'days_before' => [ 0 ] ], [ 'days_before' => [ 366 ] ], [ 'days_before' => range( 1, 7 ) ], [ 'channels' => [ 'sms' ] ], [ 'audience' => 'public' ], [ 'enabled' => true, 'days_before' => [] ], [ 'enabled' => true, 'channels' => [] ], [ 'extra' => true ], [ 'channels' => [ 'email' => 'email' ] ], [ 'days_before' => [ 1.0 ] ], [ 'channels' => [ true ] ], [ 'enabled' => null ] ] as $invalid ) check( is_wp_error( IARF_Meeting_Reminder_Service::normalize( $invalid ) ), 'strict config rejection: ' . json_encode( $invalid ) );
$normalized = IARF_Meeting_Reminder_Service::normalize( [ 'days_before' => [ 1, 3, 1 ], 'channels' => [ 'push', 'email', 'push' ] ] );
check( [ 3, 1 ] === $normalized['days_before'] && [ 'email', 'push' ] === $normalized['channels'], 'deterministic unique lists' );
check( [] === IARF_Meeting_Reminder_Service::normalize( [ 'channels' => [], 'days_before' => [] ] )['channels'], 'disabled permits empty arrays' );
foreach ( [ null, '', '{bad', 'true', '[]', '{"enabled":1}', '{"enabled":true,"extra":1}' ] as $legacy ) check( ! IARF_Meeting_Reminder_Service::decode( $legacy )['enabled'], 'legacy data stays disabled' );
check( IARF_Meeting_Reminder_Service::schema() === json_decode( wp_json_encode( IARF_Meeting_Reminder_Service::schema() ), true ), 'shared REST and MCP schema is pure JSON data without executable callbacks' );
check( true === IARF_Meeting_Reminder_Service::normalize( [ 'enabled' => true ] )['enabled'], 'enabling reminders fills valid default lead times and channels' );
$wpdb->missing_column = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::install_schema() ) && ! get_option( 'iarf_meeting_reminder_db_version' ), 'missing column does not mark schema installed' );
$wpdb->missing_column = false; $wpdb->missing_unique = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::install_schema() ) && ! get_option( 'iarf_meeting_reminder_db_version' ), 'nonunique occurrence index does not mark schema installed' );
$wpdb->missing_unique = false;
check( true === IARF_Meeting_Reminder_Service::install_schema() && IARF_Meeting_Reminder_Service::DB_VERSION === get_option( 'iarf_meeting_reminder_db_version' ), 'verified schema marks version' );
IARF_Meeting_Reminder_Service::register_hooks(); IARF_Meeting_Reminder_Service::ensure_sweeper();
check( 300 === IARF_Meeting_Reminder_Service::cron_schedules( [] )['iarf_meeting_reminders_five_minutes']['interval'] && ! empty( $GLOBALS['recurrences'] ), 'five minute WP cron recovery installed' );

foreach ( [ [ false, 'scheduled' ], [ true, 'polling' ] ] as [ $enabled, $status ] ) {
    reset_fixture(); meeting_fixture( [ 'enabled' => $enabled ], 5, $status );
    check( 'disabled' === IARF_Meeting_Reminder_Service::reconcile( 7 )['status'] && [] === occurrences() && [] === $GLOBALS['queue'], 'disabled and polling never schedule' );
}
reset_fixture(); meeting_fixture();
date_default_timezone_set( 'Pacific/Auckland' );
check( 'scheduled' === IARF_Meeting_Reminder_Service::reconcile( 7 )['status'], 'schedule canonical dated meeting' );
$rows = occurrences();
check( 2 === count( $rows ) && 2 === count( $GLOBALS['queue'] ), 'two independent queue entries' );
foreach ( $rows as $row ) check( strtotime( $row->start_at . ' UTC' ) - strtotime( $row->notify_at . ' UTC' ) === $row->lead_days * 86400, 'exact elapsed UTC days regardless server timezone' );
IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 2 === count( occurrences() ) && 2 === count( $GLOBALS['queue'] ), 'reconciliation and exact queued arguments are idempotent' );
reset_fixture(); meeting_fixture( [], 2 ); IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 1 === count( occurrences() ) && 1 === (int) occurrences()[0]->lead_days, 'already passed three day lead is skipped' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 );
$row = occurrences()[0];
check( 'early' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'early action never sends' );
$wpdb->update( 'wp_iarf_group_meetings', [ 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 6 * 86400 ) ], [ 'id' => 7 ] );
check( 'cancelled' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'rescheduled queued occurrence is inert' );
IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 2 === count( occurrences() ), 'reschedule persists a distinct occurrence' );
$row = occurrences()[1]; $wpdb->query( 'DELETE FROM wp_iarf_group_meetings WHERE id=7' );
check( 'cancelled' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'deleted meeting cannot deliver' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$wpdb->update( 'wp_iarf_group_meetings', [ 'notification_audience' => 'selected' ], [ 'id' => 7 ] );
$wpdb->query( "UPDATE wp_iarf_group_meeting_participants SET status='revoked' WHERE user_id=3" );
$wpdb->insert( 'wp_iarf_group_meeting_participants', [ 'meeting_id' => 7, 'group_id' => 10, 'user_id' => 4, 'status' => 'accepted' ] );
$GLOBALS['preferences'][4]['email'] = false; $GLOBALS['preferences'][4]['push'] = false;
check( 'sent' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [ '4:in_app' ] === $GLOBALS['sent'], 'latest participants, selected policy cap and current channel preferences' );
check( is_wp_error( IARF_Meeting_Reminder_Service::notification_snapshot( $row->id, 1 ) ), 'snapshot denies meeting-policy excluded recipient' );
$snapshot = IARF_Meeting_Reminder_Service::notification_snapshot( $row->id, 4 );
check( [ 'title', 'url', 'start_at', 'timezone' ] === array_keys( $snapshot ), 'authorized snapshot exposes exactly formatter fields' );
IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 'sent' === occurrences()[0]->status && 1 === count( occurrences() ), 'terminal sent occurrence survives reconcile' );

reset_fixture(); meeting_fixture( [ 'audience' => 'selected', 'days_before' => [ 1 ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$wpdb->query( 'DELETE FROM wp_iarf_group_meeting_participants' );
check( 'cancelled' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'empty selected audience never falls back to group' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email', 'in_app' ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$GLOBALS['inactive'] = [ 2 ]; $GLOBALS['unapproved'] = [ 3 ];
$GLOBALS['transport_fail']['1:email'] = 1;
$identity = iarf_calendar_timed_delivery_identity( 'meeting', 7, $row->start_at, 1440 );
iarf_notification_deliver_once( $identity['source_type'], $identity['source_id'], 1, 'in_app', static function() { $GLOBALS['sent'][] = '1:in_app'; return true; } );
check( 'failed' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'], 'partial delivery fails durably' );
check( [ '1:in_app' ] === $GLOBALS['sent'] && 1 === (int) occurrences()[0]->attempts, 'shared personal ledger identity suppresses repeated successful channel' );
check( 'early' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'], 'retry respects persisted backoff' );
$wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 61 ) ], [ 'id' => $row->id ] );
check( 1 === IARF_Meeting_Reminder_Service::sweep_due(), 'sweep retrieves ready partial failure' );
check( 'sent' === occurrences()[0]->status && [ '1:in_app', '1:email' ] === $GLOBALS['sent'], 'retry sends only failed channel and dedupes successful channel' );
check( 'inert' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'], 'duplicate final worker is inert' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ], 'audience' => 'selected' ] );
$GLOBALS['enqueue_fail'] = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::reconcile( 7 ) ) && 1 === count( occurrences() ), 'queue failure preserves durable occurrence' );
$row = set_due( occurrences()[0] );
check( 1 === IARF_Meeting_Reminder_Service::sweep_due() && [ '3:email' ] === $GLOBALS['sent'], 'due sweep recovers without any queued action' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ] ] ); $GLOBALS['enqueue_error'] = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::reconcile( 7 ) ) && 1 === count( occurrences() ) && [] === $GLOBALS['queue'], 'WP_Error scheduling response remains a recoverable enqueue failure' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ], 'audience' => 'selected' ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$GLOBALS['transport_fail']['3:email'] = 10;
for ( $attempt = 1; $attempt <= 4; $attempt++ ) {
    $result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
    check( 'failed' === $result['status'] && $attempt === $result['attempts'], 'bounded retry attempt persisted' );
    $wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 1000 ) ], [ 'id' => $row->id ] );
}
check( 0 === IARF_Meeting_Reminder_Service::sweep_due() && 4 === count( $GLOBALS['dispatches'] ), 'initial plus three retries are bounded across repeated sweep' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$new_config = IARF_Meeting_Reminder_Service::normalize( [ 'enabled' => true, 'days_before' => [ 1 ], 'channels' => [ 'push' ] ] );
$wpdb->update( 'wp_iarf_group_meetings', [ 'reminders_json' => wp_json_encode( $new_config ) ], [ 'id' => 7 ] );
check( 'stale' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'config hash mismatch reconciles without sending stale payload' );
check( (int) occurrences()[0]->revision > (int) $row->revision && 'inert' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'], 'revision invalidates stale queue args' );
$wpdb->lock_busy = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::deliver( $row->id, occurrences()[0]->revision ) ) && [] === $GLOBALS['sent'], 'contended occurrence lock prevents concurrent delivery' );
$wpdb->lock_busy = false; $wpdb->read_failure = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::reconcile( 7 ) ), 'read failure is not misread as deleted meeting' );

reset_fixture(); meeting_fixture(); IARF_Meeting_Reminder_Service::reconcile( 7 );
$config = IARF_Meeting_Reminder_Service::normalize( [ 'enabled' => true, 'days_before' => [ 1 ] ] );
$wpdb->update( 'wp_iarf_group_meetings', [ 'reminders_json' => wp_json_encode( $config ) ], [ 'id' => 7 ] );
IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 'cancelled' === occurrences()[0]->status && 'active' === occurrences()[1]->status && 1 === count( $GLOBALS['queue'] ), 'removing a lead cancels only its obsolete action' );
$wpdb->update( 'wp_iarf_group_meetings', [ 'reminders_json' => null ], [ 'id' => 7 ] );
IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 'cancelled' === occurrences()[1]->status && [] === $GLOBALS['queue'], 'legacy NULL configuration cancels active reminders' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$GLOBALS['members'][10] = [ 5 ];
check( 'sent' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [ '3:email', '5:email' ] === $GLOBALS['sent'], 'current group members plus eligible external invitees, without removed members' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ], 'audience' => 'selected' ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$GLOBALS['preferences'][3]['email'] = false;
check( 'suppressed' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'all configured channels disabled produces no transport' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ], 'audience' => 'selected' ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'status' => 'failed', 'attempts' => 1, 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 61 ) ], [ 'id' => $row->id ] );
check( 1 === IARF_Meeting_Reminder_Service::sweep_due() && [ '3:email' ] === $GLOBALS['sent'], 'worker interrupted after durable attempt and before transport recovers' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$GLOBALS['during_send'] = static function() use ( $wpdb ) {
    $wpdb->update( 'wp_iarf_group_meetings', [ 'reminders_json' => null ], [ 'id' => 7 ] );
    IARF_Meeting_Reminder_Service::reconcile( 7 );
};
IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( [ '3:email' ] === $GLOBALS['sent'] && 'cancelled' === occurrences()[0]->status, 'mid-delivery edit invalidates subsequent recipient sends' );
$personal_sent = 0;
$identity = iarf_calendar_timed_delivery_identity( 'meeting', 7, $row->start_at, 1440 );
iarf_notification_deliver_once( $identity['source_type'], $identity['source_id'], 1, 'email', static function() use ( &$personal_sent ) { $personal_sent++; return true; } );
check( 1 === $personal_sent, 'cancelled unsent group delivery does not consume an explicit personal reminder' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$started = gmdate( 'Y-m-d H:i:s', time() - 1 );
$wpdb->update( 'wp_iarf_group_meetings', [ 'start_at' => $started ], [ 'id' => 7 ] );
$wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'start_at' => $started ], [ 'id' => $row->id ] );
check( 'expired' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && [] === $GLOBALS['sent'], 'started meeting expires without any message' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ] ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$wpdb->query( 'DELETE FROM wp_iarf_meeting_reminder_occurrences' );
for ( $n = 0; $n < 101; $n++ ) {
    $data = (array) $row; unset( $data['id'] ); $data['meeting_id'] = 100 + $n;
    $wpdb->insert( IARF_Meeting_Reminder_Service::table(), $data );
}
check( 100 === IARF_Meeting_Reminder_Service::sweep_due() && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_iarf_meeting_reminder_occurrences WHERE status='active'" ), 'due sweep is bounded to 100 indexed candidates' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email' ], 'audience' => 'selected' ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$identity = iarf_calendar_timed_delivery_identity( 'meeting', 7, $row->start_at, 1440 );
check( true === iarf_notification_claim_delivery( $identity['source_type'], $identity['source_id'], 3, 'email' ), 'claim real shared identity before any transport' );
$result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( 'failed' === $result['status'] && 0 === $result['attempts'] && IARF_Meeting_Reminder_Service::PROCESSING_MARKER === occurrences()[0]->last_error && [] === $GLOBALS['sent'], 'another processing ledger claim is pending, never sent, without consuming retry budget' );
// Age persisted check/claim timestamps to represent a worker returning after sixty-one seconds.
$wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 61 ) ], [ 'id' => $row->id ] );
$wpdb->query( "UPDATE wp_iarf_notification_deliveries SET updated_at='" . gmdate( 'Y-m-d H:i:s', time() - 61 ) . "'" );
check( 'early' === IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision )['status'] && 0 === IARF_Meeting_Reminder_Service::sweep_due() && 0 === (int) occurrences()[0]->attempts, 'clock plus61 remains pending beyond ordinary retry interval' );
// A still-fresh shared claim can be observed repeatedly without exhausting this occurrence.
for ( $n = 0; $n < 5; $n++ ) {
    $wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 902 ) ], [ 'id' => $row->id ] );
    check( 1 === IARF_Meeting_Reminder_Service::sweep_due() && 0 === (int) occurrences()[0]->attempts && 'failed' === occurrences()[0]->status, 'solely waiting for shared processing preserves all delivery attempts' );
}
$wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 902 ) ], [ 'id' => $row->id ] );
$wpdb->query( "UPDATE wp_iarf_notification_deliveries SET updated_at='" . gmdate( 'Y-m-d H:i:s', time() - 902 ) . "'" );
check( 1 === IARF_Meeting_Reminder_Service::sweep_due() && 'sent' === occurrences()[0]->status && [ '3:email' ] === $GLOBALS['sent'], 'stale shared processing claim eventually recovers and transports exactly once' );
IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( [ '3:email' ] === $GLOBALS['dispatches'], 'completed pending recovery never dispatches twice' );

reset_fixture(); meeting_fixture( [ 'days_before' => [ 1 ], 'channels' => [ 'email', 'in_app', 'push' ], 'audience' => 'selected' ] ); IARF_Meeting_Reminder_Service::reconcile( 7 ); $row = set_due( occurrences()[0] );
$identity = iarf_calendar_timed_delivery_identity( 'meeting', 7, $row->start_at, 1440 );
iarf_notification_claim_delivery( $identity['source_type'], $identity['source_id'], 3, 'email' );
$GLOBALS['transport_fail']['3:push'] = 10;
for ( $attempt = 1; $attempt <= 4; $attempt++ ) {
    $result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
    check( 'failed' === $result['status'] && $attempt === $result['attempts'] && IARF_Meeting_Reminder_Service::PROCESSING_MARKER === occurrences()[0]->last_error, 'pending plus genuine channel failure retains bounded actual failure attempts' );
    $wpdb->update( IARF_Meeting_Reminder_Service::table(), [ 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 902 ) ], [ 'id' => $row->id ] );
}
$wpdb->query( "UPDATE wp_iarf_notification_deliveries SET updated_at='" . gmdate( 'Y-m-d H:i:s', time() - 902 ) . "' WHERE channel='email'" );
check( 1 === IARF_Meeting_Reminder_Service::sweep_due() && 'failed' === occurrences()[0]->status && IARF_Meeting_Reminder_Service::PROCESSING_MARKER !== occurrences()[0]->last_error, 'pending channel recovers even after a different channel exhausts its actual attempts' );
check( [ '3:in_app', '3:email' ] === $GLOBALS['sent'] && 4 === count( array_filter( $GLOBALS['dispatches'], static fn( $key ) => '3:push' === $key ) ), 'pending recovery dedupes sent channels and never retries genuinely exhausted failed channel' );
check( 0 === IARF_Meeting_Reminder_Service::sweep_due(), 'completed pending recovery leaves exhausted real failure terminal' );

reset_fixture(); meeting_fixture();
$wpdb->read_failure = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::reconcile( 7 ) ), 'first hook reconciliation fails before creating any row' );
$wpdb->read_failure = false;
check( [] === occurrences() && 0 === IARF_Meeting_Reminder_Service::sweep_due() && 2 === count( occurrences() ) && 2 === count( $GLOBALS['queue'] ), 'bounded repair scan reconstructs reminders after missed initial reconciliation' );
check( false === $GLOBALS['option_autoload'][ IARF_Meeting_Reminder_Service::REPAIR_CURSOR_OPTION ], 'repair cursor explicitly disables autoload' );

reset_fixture(); meeting_fixture( [], 2 );
$wpdb->lock_busy = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::reconcile( 7 ) ) && [] === occurrences(), 'busy initial resource lock leaves no occurrence' );
$wpdb->lock_busy = false; IARF_Meeting_Reminder_Service::sweep_due();
check( 1 === count( occurrences() ) && 1 === (int) occurrences()[0]->lead_days, 'repair after busy hook preserves no backfill for passed lead' );

reset_fixture();
for ( $id = 1; $id <= 102; $id++ ) {
    $wpdb->insert( 'wp_iarf_group_meetings', [ 'id' => $id, 'group_id' => 10, 'status' => 'scheduled', 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 5 * 86400 ), 'title' => 'Repair page', 'timezone' => 'UTC', 'reminders_json' => wp_json_encode( IARF_Meeting_Reminder_Service::normalize( [ 'enabled' => true, 'days_before' => [ 1 ] ] ) ), 'notification_audience' => 'group' ] );
}
IARF_Meeting_Reminder_Service::sweep_due();
check( 100 === count( occurrences() ) && 100 === get_option( IARF_Meeting_Reminder_Service::REPAIR_CURSOR_OPTION ), 'repair page stops at100 and persists last meeting id cursor' );
$wpdb->repair_read_failure = true;
check( is_wp_error( IARF_Meeting_Reminder_Service::sweep_due() ) && 100 === get_option( IARF_Meeting_Reminder_Service::REPAIR_CURSOR_OPTION ), 'repair DB read failure preserves cursor without marking progress' );
$wpdb->repair_read_failure = false;
IARF_Meeting_Reminder_Service::sweep_due();
check( 102 === count( occurrences() ) && 0 === get_option( IARF_Meeting_Reminder_Service::REPAIR_CURSOR_OPTION ), 'next repair page advances after cursor and resets at end' );

// Define this optional API only now, so both queue implementations execute above/below.
if ( ! function_exists( 'as_schedule_single_action' ) ) {
    function as_has_scheduled_action( $hook, $args, $group ): bool { return isset( $GLOBALS['as_queue'][ $hook . $group . json_encode( $args ) ] ); }
    function as_schedule_single_action( $at, $hook, $args, $group, $unique ): int {
        check( false === $unique, 'Action Scheduler must not enforce bundled hook-wide uniqueness' );
        if ( $GLOBALS['enqueue_fail'] ) return 0;
        $GLOBALS['as_queue'][ $hook . $group . json_encode( $args ) ] = $at;
        return count( $GLOBALS['as_queue'] );
    }
    function as_unschedule_all_actions( $hook, $args, $group ): void { unset( $GLOBALS['as_queue'][ $hook . $group . json_encode( $args ) ] ); }
}
reset_fixture(); $GLOBALS['as_queue'] = []; meeting_fixture();
IARF_Meeting_Reminder_Service::reconcile( 7 ); IARF_Meeting_Reminder_Service::reconcile( 7 );
check( 2 === count( $GLOBALS['as_queue'] ) && [] === $GLOBALS['queue'], 'Action Scheduler exact argument dedupe keeps independent lead jobs' );
$wpdb->update( 'wp_iarf_group_meetings', [ 'reminders_json' => null ], [ 'id' => 7 ] ); IARF_Meeting_Reminder_Service::reconcile( 7 );
check( [] === $GLOBALS['as_queue'], 'Action Scheduler obsolete args are unscheduled' );
// Replies. Someone who said they cannot come to the present start is not reminded. A "no" for an earlier start of a moved
// meeting does not count. A "no" given while the reminders go out stops only that person's reminder, with no failed send.
$reply_config = array( 'days_before' => array( 1 ), 'channels' => array( 'email' ), 'audience' => 'selected' );
// The fixture replaces the database object on every reset, so these read it when they run.
$add_participant = static function ( int $user_id ) {
    $GLOBALS['wpdb']->insert( 'wp_iarf_group_meeting_participants', array( 'meeting_id' => 7, 'group_id' => 10, 'user_id' => $user_id, 'status' => 'accepted' ) );
};
$start_of_meeting = static function (): string {
    return (string) $GLOBALS['wpdb']->get_var( 'SELECT start_at FROM wp_iarf_group_meetings WHERE id = 7' );
};

// A person who said no for the present start is not reminded; the others are, and the occurrence ends as sent.
IARF_Attendance_Replies::$declined = array();
reset_fixture(); meeting_fixture( $reply_config ); $add_participant( 4 ); $add_participant( 5 ); IARF_Meeting_Reminder_Service::reconcile( 7 );
$row = set_due( occurrences()[0] );
IARF_Attendance_Replies::$declined[ 'meeting:7:4:' . $start_of_meeting() ] = true;
$result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( 'sent' === $result['status'] && array( '3:email', '5:email' ) === $GLOBALS['sent'], 'a person who said no for the present start is not reminded, and the others are: ' . json_encode( $GLOBALS['sent'] ) );
check( 'sent' === occurrences()[0]->status && '' === (string) occurrences()[0]->last_error, 'a no does not leave the occurrence failed' );

// A "no" for the old start of a meeting that has moved does not count: the new time is still reminded.
IARF_Attendance_Replies::$declined = array();
reset_fixture(); meeting_fixture( $reply_config ); $add_participant( 4 ); IARF_Meeting_Reminder_Service::reconcile( 7 );
IARF_Attendance_Replies::$declined[ 'meeting:7:4:' . $start_of_meeting() ] = true;
$GLOBALS['wpdb']->update( 'wp_iarf_group_meetings', array( 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 4 * 86400 ) ), array( 'id' => 7 ) );
IARF_Meeting_Reminder_Service::reconcile( 7 );
$active = array_values( array_filter( occurrences(), static fn( $occurrence ) => 'active' === $occurrence->status ) );
check( 1 === count( $active ), 'the moved meeting has one active occurrence' );
$row = set_due( $active[0] );
$result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( 'sent' === $result['status'] && in_array( '4:email', $GLOBALS['sent'], true ), 'after a move a no for the earlier start does not stop the reminder: ' . json_encode( $GLOBALS['sent'] ) );

// When everyone said no, the occurrence is cancelled, as when nobody is left to remind.
IARF_Attendance_Replies::$declined = array();
reset_fixture(); meeting_fixture( $reply_config ); $add_participant( 4 ); IARF_Meeting_Reminder_Service::reconcile( 7 );
$row = set_due( occurrences()[0] );
foreach ( array( 3, 4 ) as $user_id ) {
    IARF_Attendance_Replies::$declined[ 'meeting:7:' . $user_id . ':' . $start_of_meeting() ] = true;
}
$result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( 'cancelled' === $result['status'] && array() === $GLOBALS['sent'] && 'cancelled' === occurrences()[0]->status, 'when everyone said no the reminder is cancelled, not failed' );

// A "no" given while the reminders go out: the send to the first person runs the hook, which records a no for the second.
IARF_Attendance_Replies::$declined = array();
reset_fixture(); meeting_fixture( $reply_config ); $add_participant( 4 ); $add_participant( 5 ); IARF_Meeting_Reminder_Service::reconcile( 7 );
$row = set_due( occurrences()[0] );
$GLOBALS['during_send'] = static function () use ( $start_of_meeting ) {
    IARF_Attendance_Replies::$declined[ 'meeting:7:5:' . $start_of_meeting() ] = true;
};
$result = IARF_Meeting_Reminder_Service::deliver( $row->id, $row->revision );
check( 'sent' === $result['status'] && array( '3:email', '4:email' ) === $GLOBALS['sent'], 'a no given while the reminders go out stops only that person: ' . json_encode( $GLOBALS['sent'] ) );
check( 'sent' === occurrences()[0]->status, 'a no given during the send does not leave the occurrence failed' );

echo "meeting_reminder_service_test: passed\n";
