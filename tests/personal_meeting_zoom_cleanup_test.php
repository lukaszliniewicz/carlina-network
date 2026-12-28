<?php
/** Executable contract for durable cleanup of generated private-meeting Zoom rooms. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( private string $code ) {}
    public function get_error_code(): string { return $this->code; }
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function current_time( string $type, bool $gmt = false ): string { unset( $type, $gmt ); return gmdate( 'Y-m-d H:i:s' ); }
function wp_generate_uuid4(): string { static $i = 0; return '00000000-0000-4000-8000-' . str_pad( (string) ++$i, 12, '0', STR_PAD_LEFT ); }
function add_action( mixed ...$args ): void {}
function wp_next_scheduled( string $hook ): bool { unset( $hook ); return false; }
function wp_schedule_event( mixed ...$args ): bool { return true; }
function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique ): void {
    $GLOBALS['personal_cleanup_scheduled'][] = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
}

final class IARF_Personal_Meetings_Migration {
    public static function schema_ready(): bool { return true; }
    public static function tables(): array { return [ 'meetings' => 'wp_iarf_personal_meetings', 'zoom_cleanup' => 'wp_iarf_personal_meeting_zoom_cleanup' ]; }
}

final class Personal_Cleanup_Test_WPDB {
    public string $prefix = 'wp_';
    public array $rows = [];
    public array $meeting_refs = [];
    public array $group_meeting_refs = [];
    private int $next_id = 1;

    public function prepare( string $query, mixed ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
    public function query( mixed $prepared ): int|false {
        if ( ! is_array( $prepared ) || ! str_starts_with( ltrim( $prepared['query'] ), 'INSERT INTO' ) ) return false;
        [ $zoom_id, $effect_key, $reason, $next_attempt, $created, $updated ] = $prepared['args'];
        foreach ( $this->rows as $id => $row ) {
            if ( $row['zoom_meeting_id'] === $zoom_id || ( '' !== (string) $effect_key && $row['zoom_effect_key'] === $effect_key ) ) {
                if ( 'processing' !== $row['state'] ) $this->rows[ $id ] = array_merge( $row, [ 'zoom_meeting_id' => $zoom_id, 'zoom_effect_key' => $effect_key ?: null, 'state' => 'pending', 'reason' => $reason, 'attempts' => 0, 'claim_token' => '', 'last_error_code' => '', 'next_attempt_at' => $next_attempt, 'updated_at' => $updated ] );
                return 2;
            }
        }
        $id = $this->next_id++;
        $this->rows[ $id ] = [
            'id' => $id, 'zoom_meeting_id' => $zoom_id, 'zoom_effect_key' => $effect_key ?: null, 'state' => 'pending', 'reason' => $reason,
            'attempts' => 0, 'claim_token' => '', 'last_error_code' => '', 'next_attempt_at' => $next_attempt,
            'created_at' => $created, 'updated_at' => $updated,
        ];
        return 1;
    }
    public function get_var( mixed $prepared ): int {
        $query = $prepared['query']; $args = $prepared['args'];
        if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) return 1;
        if ( str_contains( $query, 'SELECT COUNT(*)' ) ) {
            $refs = str_contains( $query, 'wp_iarf_group_meetings' ) ? $this->group_meeting_refs : $this->meeting_refs;
            return in_array( (string) $args[0], $refs, true ) ? 1 : 0;
        }
        foreach ( $this->rows as $row ) if ( $row['zoom_meeting_id'] === (string) $args[0] ) return (int) $row['id'];
        return 0;
    }
    public function get_row( mixed $prepared ): ?object { $id = (int) $prepared['args'][0]; return isset( $this->rows[ $id ] ) ? (object) $this->rows[ $id ] : null; }
    public function update( string $table, array $data, array $where, array $format = [], array $where_format = [] ): int|false {
        unset( $table, $format, $where_format ); $id = (int) ( $where['id'] ?? 0 );
        if ( ! isset( $this->rows[ $id ] ) ) return 0;
        foreach ( $where as $key => $value ) if ( 'id' !== $key && (string) $this->rows[ $id ][ $key ] !== (string) $value ) return 0;
        $this->rows[ $id ] = array_merge( $this->rows[ $id ], $data ); return 1;
    }
    public function get_col( mixed $prepared ): array {
        $args = $prepared['args']; $now = (string) ( $args[0] ?? '' ); $stale = (string) ( $args[1] ?? '' ); $ids = [];
        foreach ( $this->rows as $row ) {
            $pending_due = 'pending' === $row['state'] && ( null === $row['next_attempt_at'] || (string) $row['next_attempt_at'] <= $now );
            $processing_stale = 'processing' === $row['state'] && (string) $row['updated_at'] <= $stale;
            if ( $pending_due || $processing_stale ) $ids[] = (int) $row['id'];
        }
        return array_slice( $ids, 0, 20 );
    }
}

class IARF_LMS_Zoom_Service {
    public static array $responses = [];
    public static array $calls = [];
    public function delete_meeting( string $meeting_id ): mixed {
        self::$calls[] = $meeting_id;
        return array_shift( self::$responses );
    }
}

$GLOBALS['wpdb'] = new Personal_Cleanup_Test_WPDB();
$GLOBALS['personal_cleanup_scheduled'] = [];
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-meeting-zoom-cleanup-service.php';

function cleanup_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Private Zoom cleanup test failed: {$message}\n" ); exit( 1 ); }
}

$scheduled_before = time();
$adopted_id = IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-adopted', 'Rollback With Spaces', 'effect-adopted' );
cleanup_assert( is_int( $adopted_id ) && 'rollbackwithspaces' === $GLOBALS['wpdb']->rows[ $adopted_id ]['reason'], 'enqueue stores only a bounded sanitized reason token' );
$first_schedule = $GLOBALS['personal_cleanup_scheduled'][0] ?? [];
cleanup_assert( (int) ( $first_schedule['timestamp'] ?? 0 ) >= $scheduled_before + MINUTE_IN_SECONDS, 'first worker is delayed until the surrounding local transaction settles' );
$GLOBALS['wpdb']->rows[ $adopted_id ]['state'] = 'processing';
$GLOBALS['wpdb']->rows[ $adopted_id ]['attempts'] = 3;
$GLOBALS['wpdb']->rows[ $adopted_id ]['claim_token'] = 'active-worker-token';
$processing_updated_at = $GLOBALS['wpdb']->rows[ $adopted_id ]['updated_at'];
IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-adopted', 'duplicate_delete', 'effect-adopted' );
cleanup_assert( 'processing' === $GLOBALS['wpdb']->rows[ $adopted_id ]['state'] && 3 === $GLOBALS['wpdb']->rows[ $adopted_id ]['attempts'] && 'active-worker-token' === $GLOBALS['wpdb']->rows[ $adopted_id ]['claim_token'] && $processing_updated_at === $GLOBALS['wpdb']->rows[ $adopted_id ]['updated_at'], 'enqueue never demotes or resets a currently owned cleanup attempt' );
$GLOBALS['wpdb']->rows[ $adopted_id ]['state'] = 'pending';
$GLOBALS['wpdb']->rows[ $adopted_id ]['claim_token'] = '';
$GLOBALS['wpdb']->meeting_refs[] = 'zoom-adopted';
// The first attempt of a new row is due a minute after it is queued; this check runs the row once that time has passed.
$GLOBALS['wpdb']->rows[ $adopted_id ]['next_attempt_at'] = null;
cleanup_assert( IARF_Personal_Meeting_Zoom_Cleanup_Service::process( $adopted_id ), 'a provider meeting adopted by a same-key retry is handled safely' );
cleanup_assert( 'cancelled' === $GLOBALS['wpdb']->rows[ $adopted_id ]['state'] && [] === IARF_LMS_Zoom_Service::$calls, 'adopted provider meeting is never deleted' );

// A new row is due a minute after it is queued; these checks run each row at once.
$group_id = IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-group-in-use', 'group_meeting_deleted' );
$GLOBALS['wpdb']->rows[ $group_id ]['next_attempt_at'] = null;
$GLOBALS['wpdb']->group_meeting_refs[] = 'zoom-group-in-use';
cleanup_assert( IARF_Personal_Meeting_Zoom_Cleanup_Service::process( $group_id ), 'a provider meeting still used by a group meeting is handled safely' );
cleanup_assert( 'cancelled' === $GLOBALS['wpdb']->rows[ $group_id ]['state'] && [] === IARF_LMS_Zoom_Service::$calls, 'a provider meeting a group meeting still uses is never deleted' );

$delete_id = IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-delete', 'meeting_deleted' );
$GLOBALS['wpdb']->rows[ $delete_id ]['next_attempt_at'] = null;
IARF_LMS_Zoom_Service::$responses[] = true;
cleanup_assert( IARF_Personal_Meeting_Zoom_Cleanup_Service::process( $delete_id ), 'confirmed provider deletion completes cleanup' );
cleanup_assert( 'completed' === $GLOBALS['wpdb']->rows[ $delete_id ]['state'] && [ 'zoom-delete' ] === IARF_LMS_Zoom_Service::$calls, 'cleanup calls the provider exactly once and records completion' );

$retry_id = IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-retry', 'participant_write_failed' );
$GLOBALS['wpdb']->rows[ $retry_id ]['next_attempt_at'] = null;
IARF_LMS_Zoom_Service::$responses[] = new WP_Error( 'http_request_failed_secret_detail' );
$scheduled_count = count( $GLOBALS['personal_cleanup_scheduled'] );
cleanup_assert( ! IARF_Personal_Meeting_Zoom_Cleanup_Service::process( $retry_id ), 'provider failure remains pending for retry' );
$retry = $GLOBALS['wpdb']->rows[ $retry_id ];
cleanup_assert( 'pending' === $retry['state'] && 1 === $retry['attempts'] && 'http_request_failed_secret_detail' === $retry['last_error_code'], 'retry stores only the provider error code and increments its bounded attempt counter' );
cleanup_assert( count( $GLOBALS['personal_cleanup_scheduled'] ) === $scheduled_count + 1, 'retryable provider failure schedules one later attempt' );

$failed_id = IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-terminal', 'privacy_erasure' );
$GLOBALS['wpdb']->rows[ $failed_id ]['next_attempt_at'] = null;
$GLOBALS['wpdb']->rows[ $failed_id ]['attempts'] = 9;
IARF_LMS_Zoom_Service::$responses[] = new WP_Error( 'zoom_unavailable' );
$scheduled_count = count( $GLOBALS['personal_cleanup_scheduled'] );
cleanup_assert( ! IARF_Personal_Meeting_Zoom_Cleanup_Service::process( $failed_id ), 'terminal failure reports incomplete cleanup' );
cleanup_assert( 'failed' === $GLOBALS['wpdb']->rows[ $failed_id ]['state'] && 10 === $GLOBALS['wpdb']->rows[ $failed_id ]['attempts'], 'cleanup becomes visibly terminal after the bounded attempt limit' );
cleanup_assert( count( $GLOBALS['personal_cleanup_scheduled'] ) === $scheduled_count, 'terminal cleanup is not scheduled forever' );

$crashed_id = IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( 'zoom-worker-crash', 'worker_crash' );
$GLOBALS['wpdb']->rows[ $crashed_id ]['state'] = 'processing';
$GLOBALS['wpdb']->rows[ $crashed_id ]['attempts'] = 1;
$GLOBALS['wpdb']->rows[ $crashed_id ]['updated_at'] = '2000-01-01 00:00:00';
IARF_LMS_Zoom_Service::$responses[] = true;
IARF_Personal_Meeting_Zoom_Cleanup_Service::sweep();
cleanup_assert( 'completed' === $GLOBALS['wpdb']->rows[ $crashed_id ]['state'], 'hourly sweep reclaims a stale processing row left by a crashed worker' );
cleanup_assert( 2 === $GLOBALS['wpdb']->rows[ $crashed_id ]['attempts'], 'a reclaimed worker attempt remains bounded and auditable' );

echo "Private meeting Zoom cleanup tests passed.\n";
