<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/fixtures/lms-publication-admission-probe.php';
function current_time( string $type = 'mysql', bool $gmt = false ): string { return '2026-07-22 12:00:00'; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ?? '' ); }
function do_action(): void {}

final class IARF_Course_Service {
    public static int $constructed = 0;
    public static int $compensations = 0;
    public static int $journal_resets = 0;
    public static $compensation_result = true;
    public function __construct() { self::$constructed++; }
    public function mark_publication_integration_journal_compensating() { return true; }
    public function publication_integration_state_from_journal() { return [ 'calendar:upsert:7' => [ 'status' => 'completed', 'provider_id' => 991 ] ]; }
    public function compensate_publication_integrations() { self::$compensations++; return self::$compensation_result; }
    public function reset_publication_integration_journal() { self::$journal_resets++; return true; }
}

final class Free_Library_LMS_Projection_Service {
    public static int $caption_compensations = 0;
    public function compensate_staged_captions() { self::$caption_compensations++; return true; }
}

final class IARF_Fencing_Test_DB {
    use IARF_Publication_Admission_Probe;
    public string $last_error = '';
    public string $prefix = 'wp_';
    public string $active_token = 'active-lease';
    public bool $promote_has_operations = false;
    public int $caption_publish_jobs = 0;
    public array $queries = [];
    public array $updates = [];

    public function prepare( string $query, ...$args ): string {
        if ( false !== strpos( $query, '%i' ) ) return $this->publication_probe_call( 'prepare', $query, ...$args );
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback( '/%[dfs]/', static function ( array $match ) use ( $arg ): string {
                if ( '%d' === $match[0] ) return (string) (int) $arg;
                if ( '%f' === $match[0] ) return (string) (float) $arg;
                return "'" . str_replace( "'", "''", (string) $arg ) . "'";
            }, $query, 1 );
        }
        return $query;
    }

    public function query( string $query ) {
        if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT)/', $query ) ) return $this->publication_probe_call( 'query', $query );
        $this->queries[] = $query;
        if ( false !== strpos( $query, 'SET locked_at = UTC_TIMESTAMP()' ) ) {
            return false !== strpos( $query, "lease_token = '{$this->active_token}'" ) ? 1 : 0;
        }
        return 1;
    }

    public function get_var( string $query ) {
        if ( 'SELECT @@session.autocommit' === $query ) return $this->publication_probe_call( 'get_var', $query );
        if ( false !== strpos( $query, 'SELECT COUNT(*)' ) && false !== strpos( $query, 'lease_token' ) ) {
            return false !== strpos( $query, "lease_token = '{$this->active_token}'" ) ? 1 : 0;
        }
        if ( false !== strpos( $query, 'job_type = \'caption_publish\'' ) ) return $this->caption_publish_jobs;
        if ( false !== strpos( $query, 'FOR UPDATE' ) && false !== strpos( $query, 'lease_token' ) ) {
            return false !== strpos( $query, "lease_token = '{$this->active_token}'" ) ? 44 : 0;
        }
        return 0;
    }

    public function get_row( string $query, $output = null ) {
        if ( 'SHOW ERRORS LIMIT 1' === $query ) return $this->publication_probe_call( 'get_row', $query, $output );
        if ( false !== strpos( $query, "job_type = 'promote'" ) ) {
            $operations = $this->promote_has_operations ? [
                'calendar:upsert:7' => [ 'status' => 'completed', 'provider_id' => 991 ],
            ] : [];
            return (object) [
                'id' => $this->promote_has_operations ? 44 : 55,
                'before_state' => json_encode( [ 'integration_operations' => $operations ] ),
            ];
        }
        if ( false !== strpos( $query, 'published_revision_id' ) ) return (object) [ 'published_revision_id' => 818 ];
        return null;
    }

    public function update( string $table, array $data, array $where ): int {
        $this->updates[] = compact( 'table', 'data', 'where' );
        if ( isset( $where['lease_token'] ) && $where['lease_token'] !== $this->active_token ) return 0;
        return 1;
    }
}

function fencing_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "LMS publication fencing test failed: {$message}\n" ); exit( 1 ); }
}

function fencing_new_compensation_case( WP_Error $error ): array {
    IARF_Course_Service::$constructed = 0;
    IARF_Course_Service::$compensations = 0;
    IARF_Course_Service::$journal_resets = 0;
    IARF_Course_Service::$compensation_result = $error;
    Free_Library_LMS_Projection_Service::$caption_compensations = 0;
    $db = new IARF_Fencing_Test_DB();
    $db->promote_has_operations = true;
    $db->caption_publish_jobs = 1;
    $GLOBALS['wpdb'] = $db;
    $service = new IARF_LMS_Publication_Service();
    $snapshot = json_encode( [ 'course' => [ 'id' => 5 ] ] );
    $revision = (object) [
        'id' => 9,
        'course_id' => 5,
        'content_revision' => 2,
        'payload' => $snapshot,
        'checksum' => hash( 'sha256', $snapshot ),
    ];
    return [ $db, $service, $revision ];
}

function fencing_heartbeat_query_count( IARF_Fencing_Test_DB $db ): int {
    return count( array_filter( $db->queries, static function ( string $query ): bool {
        return false !== strpos( $query, 'SET locked_at = UTC_TIMESTAMP()' );
    } ) );
}

function fencing_assert_stopped_after_integration_error( IARF_Fencing_Test_DB $db, $result, WP_Error $expected, string $case ): void {
    fencing_assert( $expected === $result, "{$case} did not propagate the exact heartbeat error returned by integration compensation." );
    // One guard precedes compensation and one guards the journaled provider work.
    // Any later call would be healthy in this fixture, so the count proves the
    // service stopped at the transient error instead of relying on lease loss.
    fencing_assert( 2 === fencing_heartbeat_query_count( $db ), "{$case} attempted another heartbeat after integration compensation failed." );
    fencing_assert( 0 === Free_Library_LMS_Projection_Service::$caption_compensations, "{$case} continued into caption compensation." );
    fencing_assert( [] === $db->updates, "{$case} mutated publication state after integration compensation failed." );
    fencing_assert( ! in_array( 'START TRANSACTION', $db->queries, true ), "{$case} opened a state transaction after integration compensation failed." );
    fencing_assert( 0 === IARF_Course_Service::$journal_resets, "{$case} reset the integration journal after compensation failed." );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new IARF_Fencing_Test_DB();
$GLOBALS['wpdb'] = $db;
$service = new IARF_LMS_Publication_Service();
$revision = (object) [ 'id' => 9, 'course_id' => 5, 'content_revision' => 2 ];

// A pre-promote media failure owns job 44 while the untouched promote job is
// 55. Existing provider IDs must not be inferred from the candidate and
// deleted as compensation.
$fail = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'fail_revision' );
$fail->setAccessible( true );
$failed = $fail->invoke( $service, $revision, 'media_validate', 'invalid media', 44, 'active-lease' );
fencing_assert( true === $failed, 'pre-promote failure did not reach a stable failed state' );
fencing_assert( 0 === IARF_Course_Service::$constructed && 0 === IARF_Course_Service::$compensations, 'pre-promote failure invoked Calendar/Zoom compensation without an executed promote journal' );

// Simulate expiry/reclaim: an old worker retains stale-lease while the row now
// carries active-lease. It cannot heartbeat, acknowledge, promote, or begin
// compensation.
$heartbeat = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'heartbeat_job_lease' );
$heartbeat->setAccessible( true );
$lost = $heartbeat->invoke( $service, 44, 'stale-lease' );
fencing_assert( is_wp_error( $lost ) && 'publication_job_lease_lost' === $lost->get_error_code(), 'stale worker still passes the lease heartbeat' );

$finish = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'finish_leased_job' );
$finish->setAccessible( true );
$acknowledged = $finish->invoke( $service, 44, 'stale-lease', [ 'job_status' => 'succeeded', 'lease_token' => null ] );
fencing_assert( false === $acknowledged, 'stale worker overwrote the active worker status' );

$promote = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'promote_revision' );
$promote->setAccessible( true );
$promote_result = $promote->invoke( $service, (object) [ 'id' => 5 ], $revision, (object) [ 'id' => 44 ], 'stale-lease' );
fencing_assert( is_wp_error( $promote_result ) && 'publication_job_lease_lost' === $promote_result->get_error_code(), 'stale worker entered promotion' );
fencing_assert( 0 === IARF_Course_Service::$constructed, 'stale promotion reached provider reconciliation' );

$db->promote_has_operations = true;
$compensate = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'compensate_revision_integrations' );
$compensate->setAccessible( true );
$compensation_result = $compensate->invoke( $service, $revision, 44, 'stale-lease' );
fencing_assert( is_wp_error( $compensation_result ) && 'publication_job_lease_lost' === $compensation_result->get_error_code(), 'stale worker entered journal compensation' );
fencing_assert( 0 === IARF_Course_Service::$compensations, 'stale worker reached a compensating provider mutation' );

$transient_heartbeat_error = new WP_Error( 'publication_job_heartbeat_failed', 'The publication worker could not renew its lease.', [ 'status' => 503, 'retryable' => true ] );
$heartbeat_case = $argv[1] ?? 'all';
if ( ! in_array( $heartbeat_case, [ 'all', 'fail_revision', 'cancel_stale_revision' ], true ) ) {
    fwrite( STDERR, "Unknown fencing heartbeat case: {$heartbeat_case}\n" );
    exit( 2 );
}

if ( in_array( $heartbeat_case, [ 'all', 'fail_revision' ], true ) ) {
    [ $case_db, $case_service, $case_revision ] = fencing_new_compensation_case( $transient_heartbeat_error );
    $failed = $fail->invoke( $case_service, $case_revision, 'media_validate', 'invalid media', 44, 'active-lease' );
    fencing_assert_stopped_after_integration_error( $case_db, $failed, $transient_heartbeat_error, 'fail_revision' );
}

if ( in_array( $heartbeat_case, [ 'all', 'cancel_stale_revision' ], true ) ) {
    [ $case_db, $case_service, $case_revision ] = fencing_new_compensation_case( $transient_heartbeat_error );
    $cancel_stale = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'cancel_stale_revision' );
    $cancel_stale->setAccessible( true );
    $cancelled = $cancel_stale->invoke( $case_service, $case_revision, 'newer draft superseded this candidate', 44, 'active-lease' );
    fencing_assert_stopped_after_integration_error( $case_db, $cancelled, $transient_heartbeat_error, 'cancel_stale_revision' );
}

echo "LMS publication fencing/compensation test passed.\n";
