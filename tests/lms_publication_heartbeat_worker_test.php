<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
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
function current_time( string $type = 'mysql', bool $gmt = false ): string { return '2026-10-03 12:00:00'; }
function sanitize_key( $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function wp_json_encode( $value, int $options = 0 ): string|false { return json_encode( $value, $options ); }
function get_current_user_id(): int { return 0; }
function wp_set_current_user( int $user_id ): void {}
function do_action(): void {}
function as_has_scheduled_action( string $hook, array $args, string $group ): bool { return false; }
function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique = false ): int {
    $GLOBALS['publication_heartbeat_worker_scheduled'][] = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
    return 1;
}
function wp_next_scheduled( string $hook, array $args = [] ): bool { return false; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args ): void {
    $GLOBALS['publication_heartbeat_worker_scheduled'][] = compact( 'timestamp', 'hook', 'args' );
}

final class IARF_LMS_Metrics_Service {
    public static array $records = [];
    public static function elapsed_ms( float $started_at ): int { return 1; }
    public static function record( string $name, int $duration_ms, int $course_id, array $dimensions = [] ): void {
        self::$records[] = compact( 'name', 'duration_ms', 'course_id', 'dimensions' );
    }
}

final class Free_Library_LMS_Projection_Service {
    public static int $stages = 0;
    public function stage_projection() { self::$stages++; return true; }
}

final class IARF_Publication_Heartbeat_Worker_DB {
	use IARF_Publication_Admission_Probe;

	/**
	 * Connection diagnostic used by the real idle probe.
	 *
	 * @var string
	 */
	public string $last_error       = '';
    public string $prefix = 'wp_';
    public string $active_token = '';
    public array $heartbeat_results = [ 1, false, 1 ];
    public int $heartbeat_calls = 0;
    public array $queries = [];
    public array $updates = [];
    public object $job;
    public object $revision;
    public object $course;

    public function __construct() {
        $payload = wp_json_encode( [ 'course' => [ 'id' => 5, 'title' => 'Lease guard fixture' ] ] );
        $this->job = (object) [
            'id' => 44,
            'course_id' => 5,
            'revision_id' => 9,
            'job_type' => 'library_stage',
            'job_order' => 1,
            'job_status' => 'queued',
            'attempts' => 0,
            'next_attempt_at' => null,
            'payload' => null,
        ];
        $this->revision = (object) [
            'id' => 9,
            'course_id' => 5,
            'content_revision' => 2,
            'revision_state' => 'candidate',
            'author_user_id' => 0,
            'payload' => $payload,
            'checksum' => hash( 'sha256', $payload ),
        ];
        $this->course = (object) [ 'id' => 5, 'content_revision' => 2 ];
    }

    public function prepare( string $query, ...$arguments ): string {
		if ( false !== strpos( $query, '%i' ) ) {
			return $this->publication_probe_call( 'prepare', $query, ...$arguments );
		}
        foreach ( $arguments as $argument ) {
            $query = (string) preg_replace_callback( '/%[dfs]/', static function ( array $match ) use ( $argument ): string {
                if ( '%d' === $match[0] ) return (string) (int) $argument;
                if ( '%f' === $match[0] ) return (string) (float) $argument;
                return "'" . str_replace( "'", "''", (string) $argument ) . "'";
            }, $query, 1 );
        }
        return $query;
    }

    public function query( string $query ) {
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT)/', $query ) ) {
			return $this->publication_probe_call( 'query', $query );
		}
        $this->queries[] = $query;
        if ( false !== strpos( $query, "SET job_status = 'running', lease_token =" ) ) {
            if ( preg_match( "/lease_token = '([^']+)'/", $query, $matches ) ) $this->active_token = $matches[1];
            return 1;
        }
        if ( false !== strpos( $query, 'SET locked_at = UTC_TIMESTAMP()' ) ) {
            $result = $this->heartbeat_results[$this->heartbeat_calls] ?? 1;
            ++$this->heartbeat_calls;
            return $result;
        }
        return 1;
    }

	/**
	 * Retrieves a fixture row or forwards the probe query.
	 *
	 * @param string $query  Query issued to the fixture database.
	 * @param mixed  $output Requested row format.
	 * @return mixed The matching fixture row or probe result.
	 */
	public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return $this->publication_probe_call( 'get_row', $query, $output );
		}
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_sync_jobs WHERE id = 44' ) ) return clone $this->job;
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_course_revisions WHERE id = 9' ) ) return clone $this->revision;
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses WHERE id = 5' ) ) return clone $this->course;
        return null;
    }

    public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			return $this->publication_probe_call( 'get_var', $query );
		}
        if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) return 'wp_free_library_lms_projection_revisions';
        if ( false !== strpos( $query, 'lms_revision_id' ) ) return 0;
        if ( false !== strpos( $query, 'job_order <' ) ) return 0;
        if ( false !== strpos( $query, 'job_order >' ) ) return 0;
        if ( false !== strpos( $query, 'SELECT COUNT(*)' ) && false !== strpos( $query, 'lease_token' ) ) {
            return false !== strpos( $query, "lease_token = '{$this->active_token}'" ) ? 1 : 0;
        }
        return 0;
    }

    public function update( string $table, array $data, array $where ): int {
        $this->updates[] = compact( 'table', 'data', 'where' );
        return 1;
    }
}

function publication_heartbeat_worker_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS publication heartbeat worker test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$GLOBALS['publication_heartbeat_worker_scheduled'] = [];
IARF_LMS_Metrics_Service::$records = [];
Free_Library_LMS_Projection_Service::$stages = 0;
$db = new IARF_Publication_Heartbeat_Worker_DB();
$GLOBALS['wpdb'] = $db;
( new IARF_LMS_Publication_Service() )->process_job( 44 );

publication_heartbeat_worker_assert( 2 === $db->heartbeat_calls, 'process_job did not stop after exactly two heartbeats at the transient renewal error.' );
publication_heartbeat_worker_assert( 1 === ( $db->heartbeat_results[2] ?? null ), 'fixture did not leave a later healthy heartbeat response available.' );
$job_updates = array_values( array_filter( $db->updates, static function ( array $update ): bool {
    return 'wp_iarf_lms_sync_jobs' === $update['table'];
} ) );
publication_heartbeat_worker_assert( [] === $job_updates, 'process_job finished, failed, or dead-lettered the job after the heartbeat guard error.' );
publication_heartbeat_worker_assert( 0 === Free_Library_LMS_Projection_Service::$stages, 'process_job entered Library staging after the heartbeat guard error.' );
publication_heartbeat_worker_assert( [] === $GLOBALS['publication_heartbeat_worker_scheduled'], 'process_job scheduled a retry after the heartbeat guard error.' );
publication_heartbeat_worker_assert( [] === IARF_LMS_Metrics_Service::$records, 'process_job recorded a completion or retry after the heartbeat guard error.' );
publication_heartbeat_worker_assert( 1 === count( $db->updates ) && 'wp_iarf_lms_courses' === $db->updates[0]['table'] && [ 'sync_state' => 'running' ] === array_diff_key( $db->updates[0]['data'], [ 'updated_at' => true ] ) && abs( strtotime( (string) ( $db->updates[0]['data']['updated_at'] ?? '' ) . ' UTC' ) - time() ) < 120, 'process_job performed an unexpected state update before stopping at the guard.' );

echo "LMS publication heartbeat worker test passed.\n";
