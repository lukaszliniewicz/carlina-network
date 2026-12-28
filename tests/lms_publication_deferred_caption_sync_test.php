<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
    public function add_data( $data, $code = '' ): void { $this->data = $data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/fixtures/lms-publication-admission-probe.php';
function current_time( string $type, bool $gmt = false ): string { return '2026-09-26 12:00:00'; }
function sanitize_key( $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function wp_json_encode( $data, int $options = 0 ): string|false { return json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
function do_action(): void {}
function get_current_user_id(): int { return 7; }
function wp_set_current_user( int $id ): void { $GLOBALS['deferred_actor_changes'][] = $id; }
function rest_url( string $path = '' ): string { return '/' . ltrim( $path, '/' ); }
function wp_next_scheduled( string $hook, array $args = [] ): bool { return false; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args ): void {}
function mb_substr_fallback_check(): void {}

if ( ! function_exists( 'mb_substr' ) ) {
    function mb_substr( string $string, int $start, ?int $length = null ): string {
        return null === $length ? substr( $string, $start ) : substr( $string, $start, $length );
    }
}

final class IARF_LMS_Metrics_Service {
    public static function elapsed_ms( float $start ): int { return 5; }
    public static function record( string $name, int $ms, int $course_id, array $context = [] ): void {}
}

final class IARF_Course_Service {
    public function __construct() {}
}

final class Free_Library_LMS_Projection_Service {
    public static bool $supports = false;
    /** @var true|array|WP_Error */
    public static $validate = true;
    /** @var array */
    public static array $calls = [];
    /** @var true|WP_Error */
    public static $sync_result = true;
    /** @var callable|null */
    public static $sync_hook = null;
    /** @var true|WP_Error */
    public static $publish_result = true;
    public function supports_deferred_captions(): bool { self::$calls[] = 'supports'; return self::$supports; }
    public function validate_deferred_caption_delivery( int $course_id, int $revision_id ) {
        self::$calls[] = 'validate';
        return self::$validate;
    }
    public function publish_staged_captions( int $course_id, int $revision_id ) { self::$calls[] = 'publish_staged'; return self::$publish_result; }
    public function activate_staged_captions( int $course_id, int $revision_id ) { self::$calls[] = 'activate'; return true; }
    public function compensate_staged_captions( int $course_id, int $revision_id ) { self::$calls[] = 'compensate'; return true; }
    public function promote_projection( int $course_id, int $revision_id, array $options = [] ) {
        self::$calls[] = [ 'promote', $options ];
        return [ 'entities' => [] ];
    }
    public function synchronize_published_captions( int $course_id, int $revision_id, $lease_guard = null ) {
        self::$calls[] = 'synchronize';
        if ( is_callable( self::$sync_hook ) ) return call_user_func( self::$sync_hook, $course_id, $revision_id, $lease_guard );
        return self::$sync_result;
    }
}

final class Deferred_Test_DB {
    use IARF_Publication_Admission_Probe;
    public string $prefix = 'wp_';
    /** @var string[] */
    public array $queries = [];
    /** @var array */
    public array $updates = [];
    /** @var array<int,array> */
    public array $jobs = [];
    /** @var array<int,array> */
    public array $courses = [];
    /** @var array<int,array> */
    public array $revisions = [];
    public int $insert_id = 900;
    public string $last_error = '';
    public int $working_revision_id = 0;
    public bool $fail_insert = false;
    public int $heartbeat_count = 0;
    public int $fail_heartbeat_at = 0;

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
        if ( false !== strpos( $query, "SET locked_at = UTC_TIMESTAMP()" ) ) {
            $this->heartbeat_count++;
            if ( $this->heartbeat_count === $this->fail_heartbeat_at ) return false;
        }
        if ( false !== strpos( $query, "SET job_status = 'running', lease_token" ) ) {
            if ( ! preg_match( '/WHERE id = (\d+)/', $query, $match ) ) return 0;
            $id = (int) $match[1];
            $job = $this->jobs[$id] ?? null;
            if ( ! $job || ! in_array( $job['job_status'], [ 'queued', 'failed' ], true ) ) return 0;
            if ( false !== strpos( $query, 'next_attempt_at' ) && ! empty( $job['next_attempt_at'] ) ) {
                $due = strtotime( (string) $job['next_attempt_at'] . ' UTC' );
                if ( $due && $due > time() + 1 ) return 0;
            }
            $this->jobs[$id]['job_status'] = 'running';
            $this->jobs[$id]['attempts'] = (int) $job['attempts'] + 1;
            if ( preg_match( "/lease_token = '([a-f0-9]+)'/", $query, $token ) ) {
                $this->jobs[$id]['lease_token'] = $token[1];
            }
            return 1;
        }
        if ( false !== strpos( $query, 'START TRANSACTION' ) || false !== strpos( $query, 'COMMIT' ) || false !== strpos( $query, 'ROLLBACK' ) ) {
            return 1;
        }
        if ( false !== strpos( $query, "SET job_status = 'cancelled'" ) && preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
            $id = (int) $match[1];
            if ( isset( $this->jobs[$id] ) ) {
                $this->jobs[$id]['job_status'] = 'cancelled';
                $this->jobs[$id]['lease_token'] = null;
                $this->jobs[$id]['next_attempt_at'] = null;
            }
            return 1;
        }
        return 1;
    }

    public function get_row( string $query, $output = null ) {
        if ( 'SHOW ERRORS LIMIT 1' === $query ) return $this->publication_probe_call( 'get_row', $query, $output );
        $as_array = defined( 'ARRAY_A' ) && ARRAY_A === $output;
        $wrap = static function ( $row ) use ( $as_array ) {
            if ( null === $row ) return null;
            return $as_array ? (array) $row : (object) $row;
        };
        if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) && false !== strpos( $query, 'WHERE id =' ) ) {
            if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                $job = $this->jobs[(int) $match[1]] ?? null;
                return $wrap( $job );
            }
        }
        if ( false !== strpos( $query, 'iarf_lms_courses' ) && false !== strpos( $query, 'WHERE id =' ) ) {
            if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                $course = $this->courses[(int) $match[1]] ?? null;
                return $wrap( $course );
            }
        }
        if ( false !== strpos( $query, 'iarf_lms_course_revisions' ) && false !== strpos( $query, 'WHERE id =' ) ) {
            if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                $revision = $this->revisions[(int) $match[1]] ?? null;
                return $wrap( $revision );
            }
        }
        if ( false !== strpos( $query, 'idempotency_key' ) ) {
            if ( preg_match( "/idempotency_key = '([a-f0-9]+)'/", $query, $match ) ) {
                foreach ( $this->jobs as $job ) {
                    if ( ( $job['idempotency_key'] ?? '' ) === $match[1] ) {
                        return (object) [ 'id' => (int) $job['id'], 'job_status' => (string) $job['job_status'] ];
                    }
                }
            }
            return null;
        }
        return null;
    }

    public function get_var( string $query ) {
        if ( 'SELECT @@session.autocommit' === $query ) return $this->publication_probe_call( 'get_var', $query );
        $this->queries[] = $query;
        if ( false !== strpos( $query, 'COUNT(*)' ) && false !== strpos( $query, 'lease_token' ) ) {
            return 1;
        }
        if ( false !== strpos( $query, 'job_type = \'caption_publish\'' ) || false !== strpos( $query, 'job_type = \'library_stage\'' ) ) {
            return 1;
        }
        if ( false !== strpos( $query, 'SELECT COUNT(*)' ) && false !== strpos( $query, 'iarf_lms_sync_jobs' ) && false !== strpos( $query, 'revision_id' ) ) {
            return 0;
        }
        if ( false !== strpos( $query, 'SELECT payload FROM' ) && false !== strpos( $query, 'iarf_lms_sync_jobs' ) ) {
            if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                return (string) ( $this->jobs[(int) $match[1]]['payload'] ?? '{}' );
            }
            return '{}';
        }
        if ( false !== strpos( $query, 'SELECT revision_state FROM' ) ) {
            if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                return (string) ( $this->revisions[(int) $match[1]]['revision_state'] ?? '' );
            }
        }
        if ( false !== strpos( $query, 'SELECT published_revision_id FROM' ) ) {
            if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
                return (int) ( $this->courses[(int) $match[1]]['published_revision_id'] ?? 0 );
            }
        }
        if ( false !== strpos( $query, 'SELECT id FROM' ) && false !== strpos( $query, 'iarf_lms_course_revisions' ) ) {
            return $this->working_revision_id;
        }
        return null;
    }

    public function get_col( string $query ): array { return []; }

    public function get_results( string $query, $output = null ): array {
        if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) && preg_match( '/WHERE revision_id = (\d+)/', $query, $match ) ) {
            $rows = [];
            foreach ( $this->jobs as $job ) {
                if ( (int) ( $job['revision_id'] ?? 0 ) === (int) $match[1] ) $rows[] = $job;
            }
            return $rows;
        }
        return [];
    }

    public function update( string $table, array $data, array $where ): int {
        $this->updates[] = compact( 'table', 'data', 'where' );
        if ( false !== strpos( $table, 'iarf_lms_sync_jobs' ) && isset( $where['id'] ) ) {
            $id = (int) $where['id'];
            if ( isset( $this->jobs[$id] ) ) {
                foreach ( $data as $key => $value ) $this->jobs[$id][$key] = $value;
            }
        }
        return 1;
    }

    public function insert( string $table, array $data ): bool {
        if ( $this->fail_insert ) return false;
        $this->insert_id++;
        $this->jobs[$this->insert_id] = array_merge( [ 'id' => $this->insert_id ], $data );
        return true;
    }

    public function __get( string $name ) {
        if ( 'insert_id' === $name ) return $this->insert_id;
        return null;
    }
}

function deferred_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "LMS deferred caption sync test failed: {$message}\n" ); exit( 1 ); }
}

$GLOBALS['deferred_scheduled'] = [];
function as_has_scheduled_action( string $hook, array $args, string $group ): bool {
    return (bool) ( $GLOBALS['deferred_has_scheduled'] ?? false );
}
function as_get_scheduled_actions( array $args = [], $return_format = 'OBJECT' ): array {
    // A delivery already pending for this job is due now, so a later retry is not stored again.
    if ( ! ( $GLOBALS['deferred_has_scheduled'] ?? false ) ) return [];
    $schedule = new class { public function get_date(): DateTime { return new DateTime(); } };
    $action = new class( $schedule ) { public function __construct( private object $schedule ) {} public function get_schedule(): object { return $this->schedule; } };
    return [ 1 => $action ];
}
function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique = false ): int {
    $GLOBALS['deferred_scheduled'][] = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
    return 1;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$service = new IARF_LMS_Publication_Service();
$ref = new ReflectionClass( IARF_LMS_Publication_Service::class );
$call = static function ( string $method, ...$args ) use ( $service ) {
    $m = new ReflectionMethod( IARF_LMS_Publication_Service::class, $method );
    $m->setAccessible( true );
    return $m->invoke( $service, ...$args );
};

// 1. Atomic claim respects due times; stale convergence bypasses them.
$db = new Deferred_Test_DB();
$db->jobs[44] = [ 'id' => 44, 'course_id' => 5, 'revision_id' => 9, 'job_type' => 'media_validate', 'job_order' => 1, 'job_status' => 'failed', 'attempts' => 2, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'payload' => '{}', 'lease_token' => null ];
$GLOBALS['wpdb'] = $db;
$early = $call( 'claim_job', (object) $db->jobs[44], true );
deferred_assert( null === $early, 'an early duplicate delivery claimed the job despite a future next_attempt_at' );
deferred_assert( 2 === (int) $db->jobs[44]['attempts'], 'an early duplicate delivery incremented attempts' );
$claim_sql = $db->queries[0] ?? '';
deferred_assert( false !== strpos( $claim_sql, 'next_attempt_at' ) && false !== strpos( $claim_sql, 'UTC_TIMESTAMP()' ), 'the runnable claim does not gate on next_attempt_at atomically' );
$stale = $call( 'claim_job', (object) $db->jobs[44], false );
deferred_assert( is_string( $stale ), 'stale/terminal convergence could not claim past a future retry time' );
deferred_assert( false === strpos( $db->queries[1] ?? '', 'next_attempt_at' ), 'stale convergence should not be blocked by due times' );

// 2. Forced scheduling never duplicates transport deliveries.
$GLOBALS['deferred_has_scheduled'] = true;
$GLOBALS['deferred_scheduled'] = [];
$call( 'schedule_job', 44, 60, true );
deferred_assert( [] === $GLOBALS['deferred_scheduled'], 'a forced retry created a duplicate scheduled delivery' );
$GLOBALS['deferred_has_scheduled'] = false;
$GLOBALS['deferred_scheduled'] = [];
$call( 'schedule_job', 44, 60, true );
deferred_assert( 1 === count( $GLOBALS['deferred_scheduled'] ), 'an unscheduled retry was not scheduled exactly once' );
deferred_assert( false === ( $GLOBALS['deferred_scheduled'][0]['unique'] ?? true ), 'the pending check dedupes, so the action is stored without the unique flag' );

// 3. Ordinary retryable errors are not treated as daily quota pauses.
$ordinary = $call( 'quota_pause_plan', (object) [ 'id' => 44, 'payload' => '{}' ], 'youtube_transient_error', [ 'provider' => 'youtube', 'retryable' => true ] );
deferred_assert( null === $ordinary, 'an ordinary transient error was mistaken for a daily quota pause' );
$no_reset = $call( 'quota_pause_plan', (object) [ 'id' => 44, 'payload' => '{}' ], 'youtube_quota_exceeded', [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'retryable' => true ] );
deferred_assert( null === $no_reset, 'a quota error without a future reset must fall back to ordinary retries rather than pretending a reset' );

// 4. Daily quota waits until reset+cushion and survives reload; bound after 7 distinct resets.
$reset = time() + 20 * 3600;
$job = (object) [ 'id' => 77, 'payload' => '{}' ];
$plan = $call( 'quota_pause_plan', $job, 'youtube_quota_exceeded', [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'retryable' => true, 'reset_at' => $reset, 'retry_at_source' => 'daily_reset_policy' ] );
deferred_assert( is_array( $plan ) && false === (bool) $plan['exhausted'], 'the first daily quota pause was exhausted immediately' );
deferred_assert( $plan['delay'] >= 20 * 3600 && $plan['delay'] <= 20 * 3600 + 600, 'a daily quota wait must target reset+cushion, not a rapid retry' );
$stored = json_decode( (string) $plan['payload'], true );
deferred_assert( 'youtube' === ( $stored['caption_sync']['provider'] ?? '' ) && 'quotaExceeded' === ( $stored['caption_sync']['reason'] ?? '' ), 'structured provider status was not persisted in the job payload' );
deferred_assert( 1 === (int) ( $stored['caption_sync']['daily_defers'] ?? 0 ), 'the first distinct reset cycle was not counted' );
// Same reset reloaded: no double count.
$reloaded = $call( 'quota_pause_plan', (object) [ 'id' => 77, 'payload' => (string) $plan['payload'] ], 'youtube_quota_exceeded', [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'retryable' => true, 'reset_at' => $reset, 'retry_at_source' => 'daily_reset_policy' ] );
$reloaded_stored = json_decode( (string) $reloaded['payload'], true );
deferred_assert( 1 === (int) ( $reloaded_stored['caption_sync']['daily_defers'] ?? 0 ), 'reloading the same reset cycle incremented the defer count' );
// Distinct resets accumulate to the bound, then fail visibly.
$payload = (string) $plan['payload'];
$last = $plan;
for ( $i = 2; $i <= 8; $i++ ) {
    $next_reset = $reset + $i * 86400;
    $last = $call( 'quota_pause_plan', (object) [ 'id' => 77, 'payload' => $payload ], 'youtube_quota_exceeded', [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'retryable' => true, 'reset_at' => $next_reset, 'retry_at_source' => 'daily_reset_policy' ] );
    $payload = (string) $last['payload'];
}
deferred_assert( true === (bool) $last['exhausted'], 'daily quota deferrals did not bound after repeated distinct reset cycles' );

// 5. Strict fallback when the Library cannot defer: provider work still runs.
Free_Library_LMS_Projection_Service::$calls = [];
Free_Library_LMS_Projection_Service::$supports = false;
Free_Library_LMS_Projection_Service::$validate = true;
$course = (object) [ 'id' => 5 ];
$revision = (object) [ 'id' => 9, 'course_id' => 5 ];
$eligible_strict = $call( 'is_deferred_caption_candidate', $course, $revision );
deferred_assert( false === $eligible_strict, 'an unavailable deferred capability was treated as eligible' );
$call( 'publish_staged_captions', $course, $revision );
deferred_assert( in_array( 'publish_staged', Free_Library_LMS_Projection_Service::$calls, true ), 'the strict fallback skipped the required provider caption call' );

// 6. Drive-first eligible candidate: no provider call before commit.
Free_Library_LMS_Projection_Service::$calls = [];
Free_Library_LMS_Projection_Service::$supports = true;
Free_Library_LMS_Projection_Service::$validate = true;
$eligible = $call( 'is_deferred_caption_candidate', $course, $revision );
deferred_assert( true === $eligible, 'a verified Drive-first candidate was not detected automatically' );
Free_Library_LMS_Projection_Service::$calls = [];
$call( 'publish_staged_captions', $course, $revision );
$call( 'activate_revision_captions', $course, $revision, static function () { return true; } );
$call( 'compensate_revision_captions', $course, $revision );
foreach ( [ 'publish_staged', 'activate', 'compensate' ] as $provider_call ) {
    deferred_assert( ! in_array( $provider_call, Free_Library_LMS_Projection_Service::$calls, true ), 'Drive-first publish performed provider work before commit' );
}
// A Library validation failure stays strict and never fatals.
Free_Library_LMS_Projection_Service::$calls = [];
Free_Library_LMS_Projection_Service::$validate = new WP_Error( 'no_native_playback', 'needs provider work' );
deferred_assert( false === $call( 'is_deferred_caption_candidate', $course, $revision ), 'a failed deferred validation was treated as eligible' );
Free_Library_LMS_Projection_Service::$validate = true;

// 7. Optional sync never republishes, notifies, or touches course lifecycle.
$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$run_start = strpos( $source, 'private function run_deferred_caption_sync' );
$run_end = strpos( $source, 'public function quota_pause_plan', $run_start );
$run_body = false === $run_start || false === $run_end ? '' : substr( $source, $run_start, $run_end - $run_start );
deferred_assert( '' !== $run_body, 'the deferred sync runner is missing' );
deferred_assert( false !== strpos( $run_body, 'synchronize_published_captions' ), 'the deferred sync does not call the Library synchronize contract' );
foreach ( [ 'promote_projection', 'reconcile_publication_integrations', 'sync_publication_activity', 'resync_publication_activity', 'emit_recording_activity' ] as $forbidden ) {
    deferred_assert( false === strpos( $run_body, $forbidden ), 'the optional caption sync can replay ' . $forbidden );
}
$process_start = strpos( $source, 'public function process_deferred_caption_sync' );
$process_end = strpos( $source, 'private function run_deferred_caption_sync', $process_start );
$process_body = false === $process_start || false === $process_end ? '' : substr( $source, $process_start, $process_end - $process_start );
deferred_assert( '' !== $process_body, 'the deferred sync driver is missing' );
deferred_assert( false === strpos( $process_body, "'sync_state' => 'running'" ), 'the optional sync marks the published course running' );
deferred_assert( false === strpos( $process_body, 'fail_revision' ), 'the optional sync can fail the published revision' );
deferred_assert( false !== strpos( $process_body, 'published_revision_id' ), 'the deferred sync lacks the published-pointer fence' );

// 8. Superseded published pointer cancels the stale sync without mutation.
Free_Library_LMS_Projection_Service::$calls = [];
Free_Library_LMS_Projection_Service::$sync_result = true;
$db2 = new Deferred_Test_DB();
$db2->jobs[81] = [ 'id' => 81, 'course_id' => 5, 'revision_id' => 9, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db2->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 10, 'content_revision' => 4 ];
$db2->revisions[9] = [ 'id' => 9, 'course_id' => 5, 'content_revision' => 3, 'revision_state' => 'superseded', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db2;
$service->process_deferred_caption_sync( (object) $db2->jobs[81], (object) $db2->courses[5], (object) $db2->revisions[9] );
deferred_assert( ! in_array( 'synchronize', Free_Library_LMS_Projection_Service::$calls, true ), 'a superseded revision sync mutated provider state' );
deferred_assert( 'cancelled' === (string) ( $db2->jobs[81]['job_status'] ?? '' ), 'a superseded sync did not converge to cancelled' );

// 9. Due-future deferred duplicate delivery does not claim or call the provider.
Free_Library_LMS_Projection_Service::$calls = [];
$db3 = new Deferred_Test_DB();
$db3->jobs[82] = [ 'id' => 82, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'failed', 'attempts' => 3, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 7200 ), 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db3->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
$db3->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db3;
$service->process_deferred_caption_sync( (object) $db3->jobs[82], (object) $db3->courses[5], (object) $db3->revisions[11] );
deferred_assert( 3 === (int) $db3->jobs[82]['attempts'], 'a due-future duplicate sync delivery incremented attempts' );
deferred_assert( ! in_array( 'synchronize', Free_Library_LMS_Projection_Service::$calls, true ), 'a due-future duplicate sync delivery called the provider' );

// 10. Status contract: quota_wait with ISO8601 times, retry flags, and job next_attempt_at.
$db4 = new Deferred_Test_DB();
$reset_iso = time() + 3600;
$db4->jobs[83] = [ 'id' => 83, 'course_id' => 5, 'revision_id' => 12, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'failed', 'attempts' => 1, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $reset_iso ), 'last_error' => '[youtube_quota_exceeded] quota', 'payload' => (string) json_encode( [ 'caption_sync' => [ 'status' => 'quota_wait', 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'reset_at' => $reset_iso, 'retry_at_source' => 'daily_reset_policy' ] ] ) ];
$GLOBALS['wpdb'] = $db4;
$summary = $call( 'caption_sync_summary', 5, 12, [ [ 'id' => 83, 'job_type' => 'caption_sync_deferred', 'job_status' => 'failed', 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $reset_iso ), 'last_error' => '[youtube_quota_exceeded] quota' ] ], true );
deferred_assert( is_array( $summary ) && 'quota_wait' === $summary['status'], 'quota-wait sync did not surface quota_wait' );
deferred_assert( 'youtube' === ( $summary['provider'] ?? '' ) && 'quotaExceeded' === ( $summary['reason'] ?? '' ), 'provider status fields are missing from caption_sync' );
deferred_assert( false !== strtotime( (string) ( $summary['reset_at'] ?? '' ) ) && false !== strtotime( (string) ( $summary['next_attempt_at'] ?? '' ) ), 'reset/next attempt times are not ISO8601 UTC' );
deferred_assert( 'daily_reset_policy' === ( $summary['retry_at_source'] ?? '' ), 'retry_at_source is missing; the reset must not be pretended from the response' );
deferred_assert( true === (bool) ( $summary['automatic_retry_scheduled'] ?? false ) && 83 === (int) ( $summary['job_id'] ?? 0 ), 'retry scheduling metadata is missing from caption_sync' );
deferred_assert( false === (bool) ( $summary['can_retry'] ?? true ), 'manual retry is offered while the automatic cooldown still owns the next attempt' );

// 11. Idempotent promotion recovery preserves durable sync state.
foreach ( [ 'failed', 'dead_letter', 'cancelled', 'succeeded', 'queued' ] as $existing_status ) {
    $db5 = new Deferred_Test_DB();
    $key5 = hash( 'sha256', implode( '|', [ 5, 13, 3, 'caption_sync_deferred' ] ) );
    $payload5 = (string) json_encode( [ 'content_revision' => 3, 'caption_sync' => [ 'status' => 'quota_wait', 'provider' => 'youtube', 'daily_defers' => 2, 'last_reset_at' => 111, 'reset_at' => 111 ] ] );
    $db5->jobs[91] = [ 'id' => 91, 'course_id' => 5, 'revision_id' => 13, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => $existing_status, 'attempts' => 4, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'payload' => $payload5, 'last_error' => '[youtube_quota_exceeded] quota', 'idempotency_key' => $key5 ];
    $GLOBALS['wpdb'] = $db5;
    $insert_before = $db5->insert_id;
    $recovered = $service->schedule_deferred_caption_sync( (object) [ 'id' => 5 ], (object) [ 'id' => 13, 'content_revision' => 3 ] );
    deferred_assert( 91 === $recovered, 'idempotent recovery did not return the existing sync job' );
    deferred_assert( $existing_status === (string) $db5->jobs[91]['job_status'], 'recovery rewrote a settled sync job status' );
    deferred_assert( 4 === (int) $db5->jobs[91]['attempts'] && $payload5 === (string) $db5->jobs[91]['payload'], 'recovery reset durable sync payload/cooldown state' );
    deferred_assert( $insert_before === $db5->insert_id, 'recovery inserted a duplicate sync job' );
    foreach ( $db5->updates as $update ) {
        deferred_assert( 91 !== (int) ( $update['where']['id'] ?? 0 ), 'recovery mutated the existing sync row; explicit retry is separate' );
    }
}

// 12. A provider Retry-After later than the daily reset wins; reset_at is never overwritten.
$reset12 = time() + 3600;
$retry12 = $reset12 + 7200;
$plan12 = $call( 'quota_pause_plan', (object) [ 'id' => 77, 'payload' => '{}' ], 'youtube_quota_exceeded', [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'retryable' => true, 'reset_at' => $reset12, 'retry_at' => $retry12, 'retry_at_source' => 'provider' ] );
deferred_assert( is_array( $plan12 ), 'a quota pause with both reset and Retry-After was ignored' );
deferred_assert( $plan12['delay'] >= 10800 && $plan12['delay'] <= 10800 + 120, 'the later provider Retry-After did not set the next attempt' );
$stored12 = json_decode( (string) $plan12['payload'], true );
deferred_assert( $reset12 === (int) ( $stored12['caption_sync']['reset_at'] ?? 0 ), 'reset_at was overwritten with the Retry-After instant' );
deferred_assert( $retry12 === (int) ( $stored12['caption_sync']['retry_at'] ?? 0 ), 'the provider retry_at was discarded' );
// An earlier Retry-After keeps reset+cushion without extra cushioning on top.
$plan12b = $call( 'quota_pause_plan', (object) [ 'id' => 77, 'payload' => '{}' ], 'youtube_quota_exceeded', [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'retryable' => true, 'reset_at' => $reset12, 'retry_at' => $reset12 - 100, 'retry_at_source' => 'provider' ] );
deferred_assert( $plan12b['delay'] >= 3600 && $plan12b['delay'] <= 3600 + 600, 'reset+cushion was not used when the Retry-After is earlier' );

// 13. Manual retry during an armed cooldown is rejected on server and hidden in summary.
$db6 = new Deferred_Test_DB();
$db6->jobs[92] = [ 'id' => 92, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'failed', 'attempts' => 1, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'payload' => '{}', 'lease_token' => null, 'last_error' => 'quota', 'started_at' => null, 'completed_at' => null, 'duration_ms' => 0 ];
$db6->courses[5] = [ 'id' => 5, 'content_revision' => 5, 'published_revision_id' => 11, 'status' => 'published' ];
$db6->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db6;
$cooling = $service->retry_job( 5, 92 );
deferred_assert( is_wp_error( $cooling ) && 'sync_job_cooling_down' === $cooling->get_error_code(), 'a manual retry forked an armed sync cooldown' );
deferred_assert( 'failed' === (string) $db6->jobs[92]['job_status'], 'a rejected cooldown retry mutated the sync job' );

// 14. Only true / explicit ['eligible' => true] defers; arbitrary arrays stay strict.
Free_Library_LMS_Projection_Service::$supports = true;
foreach ( [ [ 'foo' => 'bar' ], [ 'eligible' => 1 ], [ 'eligible' => 'yes' ], [ 'defer_captions' => true ], [ 'deferred' => true ], 1, 'yes' ] as $shape ) {
    Free_Library_LMS_Projection_Service::$validate = $shape;
    deferred_assert( false === $call( 'is_deferred_caption_candidate', $course, $revision ), 'an arbitrary validation shape was treated as defer-eligible' );
}
Free_Library_LMS_Projection_Service::$validate = [ 'eligible' => true ];
deferred_assert( true === $call( 'is_deferred_caption_candidate', $course, $revision ), 'an explicit eligible flag was not accepted' );
Free_Library_LMS_Projection_Service::$validate = true;

// 15. The published sync stays visible while a newer working draft is open.
$db7 = new Deferred_Test_DB();
$db7->courses[5] = [ 'content_revision' => 6, 'publication_state' => 'published', 'sync_state' => 'dirty', 'published_revision_id' => 12 ];
$db7->revisions[12] = [ 'id' => 12, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'checksum' => '', 'payload' => '{}', 'failure_code' => '', 'failure_message' => null, 'created_at' => '2026-09-26 10:00:00', 'published_at' => '2026-09-26 11:00:00' ];
$db7->jobs[93] = [ 'id' => 93, 'course_id' => 5, 'revision_id' => 12, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => null, 'payload' => '{}' ];
$db7->working_revision_id = 0;
$GLOBALS['wpdb'] = $db7;
$published_status = $service->publication_status( 5, 12 );
deferred_assert( is_array( $published_status ) && is_array( $published_status['caption_sync'] ?? null ), 'the published sync vanished once a newer draft advanced content_revision' );
deferred_assert( 'pending' === ( $published_status['caption_sync']['status'] ?? '' ) && 93 === (int) ( $published_status['caption_sync']['job_id'] ?? 0 ), 'the published sync summary is wrong under a newer draft' );
deferred_assert( 2 === (int) ( $published_status['poll_after'] ?? 0 ), 'a pending published sync does not keep the UI polling under a newer draft' );
deferred_assert( [] === $published_status['blocking_jobs'] && 1 === count( $published_status['background_jobs'] ) && false === $published_status['required_jobs'][0]['blocks_publication'], 'Optional caption sync was classified as a blocking publication job.' );
$db7->jobs[93]['job_status'] = 'failed';
$db7->jobs[93]['payload'] = json_encode( [ 'caption_sync' => [ 'status' => 'quota_wait' ] ] );
$quota_status = $service->publication_status( 5, 12 );
deferred_assert( 'failed' === $quota_status['required_jobs'][0]['job_status'] && 'quota_wait' === $quota_status['background_jobs'][0]['effective_status'] && 'quota_wait' === $quota_status['caption_sync']['status'], 'Background status lost raw failure or effective quota wait.' );
$db7->jobs[94] = array_merge( $db7->jobs[93], [ 'id' => 94, 'job_type' => 'promote', 'job_order' => 3, 'job_status' => 'succeeded' ] );
$db7->jobs[95] = array_merge( $db7->jobs[93], [ 'id' => 95, 'job_type' => 'caption_cleanup', 'job_order' => 1001 ] );
$split_status = $service->publication_status( 5, 12 );
deferred_assert( 1 === count( $split_status['blocking_jobs'] ) && true === $split_status['blocking_jobs'][0]['blocks_publication'] && 2 === count( $split_status['background_jobs'] ), 'Blocking and background job arrays are incorrect.' );
unset( $db7->jobs[94], $db7->jobs[95] );
$db7->jobs[93]['job_status'] = 'queued';
$db7->jobs[93]['payload'] = '{}';
$current_status = $service->current_publication_status( 5 );
deferred_assert( is_array( $current_status ) && is_array( $current_status['caption_sync'] ?? null ), 'the current endpoint hides the published sync while a draft is open' );
deferred_assert( 'pending' === ( $current_status['caption_sync']['status'] ?? '' ) && 12 === (int) ( $current_status['caption_sync']['revision_id'] ?? 0 ), 'the current endpoint published sync summary is wrong' );
deferred_assert( ! array_key_exists( 'published_caption_sync', $current_status ), 'the dead published_caption_sync field is still exposed' );

// 16. Guard rechecks the published pointer on every invocation: a status
// flip after the first provider operation denies the next guard call and
// stops further provider mutations. A newer working draft alone never
// denies the guard.
$db8 = new Deferred_Test_DB();
$db8->jobs[94] = [ 'id' => 94, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'running', 'attempts' => 1, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => 'lease-94', 'last_error' => null ];
$db8->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
$GLOBALS['wpdb'] = $db8;
$mutations = 0;
Free_Library_LMS_Projection_Service::$sync_hook = static function ( $course_id, $revision_id, $lease_guard ) use ( $db8, &$mutations ) {
    $guard = call_user_func( $lease_guard );
    if ( is_wp_error( $guard ) ) return $guard;
    $mutations++;
    // Unpublish lands after the first provider mutation.
    $db8->courses[5]['status'] = 'draft';
    $db8->courses[5]['published_revision_id'] = 0;
    $guard = call_user_func( $lease_guard );
    if ( is_wp_error( $guard ) ) return $guard;
    $mutations++;
    return true;
};
$run_result = $call( 'run_deferred_caption_sync', (object) [ 'id' => 5 ], (object) [ 'id' => 11 ], (object) $db8->jobs[94], 'lease-94' );
Free_Library_LMS_Projection_Service::$sync_hook = null;
deferred_assert( 1 === $mutations, 'provider mutations continued after the course was unpublished mid-sync' );
deferred_assert( is_wp_error( $run_result ) && 'publication_job_lease_lost' === $run_result->get_error_code(), 'a guard denied mid-sync did not surface lease loss' );
// Working-draft advance alone: pointer still published at this revision.
$db8->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 9 ];
$guard_again = $call( 'deferred_caption_lease_guard', (object) $db8->jobs[94], 'lease-94', 5, 11 );
deferred_assert( true === $guard_again, 'a newer working draft denied the published sync guard' );

// 17. Outbox durability: the insert helper never schedules transport, and
// an insert failure returns 0 without an outbox row or a delivery, so
// promotion (which zero-checks inside its transaction) rolls back instead
// of succeeding silently.
$db9 = new Deferred_Test_DB();
$GLOBALS['wpdb'] = $db9;
$GLOBALS['deferred_has_scheduled'] = false;
$GLOBALS['deferred_scheduled'] = [];
$inserted_id = $service->insert_deferred_caption_sync_job( (object) [ 'id' => 5 ], (object) [ 'id' => 13, 'content_revision' => 3 ] );
deferred_assert( $inserted_id > 0, 'the durable outbox insert did not return a job id' );
deferred_assert( [] === $GLOBALS['deferred_scheduled'], 'the durable insert scheduled transport inside the insert path' );
deferred_assert( 'queued' === (string) ( $db9->jobs[$inserted_id]['job_status'] ?? '' ), 'the inserted sync row is not queued' );
$db10 = new Deferred_Test_DB();
$db10->fail_insert = true;
$GLOBALS['wpdb'] = $db10;
$GLOBALS['deferred_scheduled'] = [];
$failed_insert = $service->insert_deferred_caption_sync_job( (object) [ 'id' => 5 ], (object) [ 'id' => 13, 'content_revision' => 3 ] );
deferred_assert( 0 === $failed_insert, 'a failed outbox insert did not return 0' );
deferred_assert( [] === $db10->jobs, 'a failed outbox insert left a phantom row' );
deferred_assert( [] === $GLOBALS['deferred_scheduled'], 'a failed outbox insert scheduled transport' );
$failed_schedule = $service->schedule_deferred_caption_sync( (object) [ 'id' => 5 ], (object) [ 'id' => 13, 'content_revision' => 3 ] );
deferred_assert( 0 === $failed_schedule, 'the schedule wrapper hid an outbox insert failure' );
deferred_assert( [] === $GLOBALS['deferred_scheduled'], 'the schedule wrapper scheduled transport without an outbox row' );
// Promotion propagates the failure: the in-transaction insert is
// zero-checked with a throw before COMMIT, so the candidate survives.
// The shared actual promotion protocol verifies outbox insertion, exact native
// readback, rollback on refusal and postcommit scheduling without source checks.
$promotion_process = proc_open(
    array( PHP_BINARY, '-r', "define( 'IARF_PROMOTION_MATRIX_SLICE', 'outbox' ); require " . var_export( __DIR__ . '/lms-publication-promotion-completion-test.php', true ) . ';' ),
    array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
    $promotion_pipes
);
deferred_assert( is_resource( $promotion_process ), 'the owned promotion outbox protocol did not start' );
$promotion_output = stream_get_contents( $promotion_pipes[1] );
$promotion_errors = stream_get_contents( $promotion_pipes[2] );
fclose( $promotion_pipes[1] );
fclose( $promotion_pipes[2] );
deferred_assert( 0 === proc_close( $promotion_process ), 'the owned promotion outbox protocol failed: ' . $promotion_output . $promotion_errors );

// 18. Ordinary retries honor a structured provider retry_at (even nested
// under a Library wrapper) instead of firing early on RETRY_DELAYS.
$nested_retry = time() + 1800;
$directed = $call( 'provider_directed_retry_delay', [ 'provider_error' => [ 'provider' => 'youtube', 'reason' => 'backendError', 'retry_at' => $nested_retry ] ], 30 );
deferred_assert( $directed['delay'] >= 1790 && $directed['delay'] <= 1810, 'a nested provider retry_at did not set the retry delay' );
deferred_assert( 'provider' === ( $directed['retry_at_source'] ?? '' ), 'an unsourced provider retry_at was misattributed' );
$past_directed = $call( 'provider_directed_retry_delay', [ 'retry_at' => time() - 60 ], 30 );
deferred_assert( 30 === (int) $past_directed['delay'] && 0 === (int) $past_directed['retry_at'], 'a stale retry_at overrode the local backoff' );
// Nested daily quota fields still reach the pause plan through the wrapper.
$reset18 = time() + 3600;
$nested_plan = $call( 'quota_pause_plan', (object) [ 'id' => 77, 'payload' => '{}' ], 'youtube_quota_exceeded', [ 'provider_error' => [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'reset_at' => $reset18, 'retry_at_source' => 'backoff' ] ] );
deferred_assert( is_array( $nested_plan ), 'a nested daily quota pause was ignored' );
$nested_stored = json_decode( (string) $nested_plan['payload'], true );
deferred_assert( 'backoff' === ( $nested_stored['caption_sync']['retry_at_source'] ?? '' ), 'the backoff retry_at_source enum was not preserved' );
// Strict ordinary branch end to end: 5xx with nested Retry-After waits.
Free_Library_LMS_Projection_Service::$calls = [];
Free_Library_LMS_Projection_Service::$supports = false;
Free_Library_LMS_Projection_Service::$publish_result = new WP_Error( 'youtube_backend_error', 'backend 5xx', [ 'provider_error' => [ 'provider' => 'youtube', 'reason' => 'backendError', 'retry_at' => $nested_retry, 'retryable' => true ] ] );
$db11 = new Deferred_Test_DB();
$db11->jobs[95] = [ 'id' => 95, 'course_id' => 5, 'revision_id' => 9, 'job_type' => 'caption_publish', 'job_order' => 2, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db11->courses[5] = [ 'id' => 5, 'content_revision' => 2, 'publication_state' => 'candidate', 'sync_state' => 'queued', 'published_revision_id' => 0, 'status' => 'draft' ];
$db11->revisions[9] = [ 'id' => 9, 'course_id' => 5, 'content_revision' => 2, 'revision_state' => 'candidate', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db11;
$GLOBALS['deferred_has_scheduled'] = false;
$GLOBALS['deferred_scheduled'] = [];
$service->process_job( 95 );
deferred_assert( 1 === (int) $db11->jobs[95]['attempts'], 'the strict retry did not claim exactly once' );
deferred_assert( 'failed' === (string) $db11->jobs[95]['job_status'], 'a retryable 5xx did not stay retryable' );
deferred_assert( gmdate( 'Y-m-d H:i:s', $nested_retry ) === (string) $db11->jobs[95]['next_attempt_at'], 'the strict retry persisted the backoff instead of the provider retry_at' );
$strict_stored = json_decode( (string) $db11->jobs[95]['payload'], true );
deferred_assert( $nested_retry === (int) ( $strict_stored['provider_retry']['retry_at'] ?? 0 ), 'the strict retry dropped the provider retry_at diagnostic' );
deferred_assert( 1 === count( $GLOBALS['deferred_scheduled'] ), 'the strict retry was not scheduled exactly once' );
deferred_assert( abs( (int) ( $GLOBALS['deferred_scheduled'][0]['timestamp'] ?? 0 ) - $nested_retry ) <= 5, 'the strict transport was scheduled for the backoff instead of the provider retry_at' );
Free_Library_LMS_Projection_Service::$publish_result = true;
// Deferred ordinary branch end to end: same nested shape, same wait.
Free_Library_LMS_Projection_Service::$calls = [];
Free_Library_LMS_Projection_Service::$sync_result = new WP_Error( 'youtube_backend_error', 'backend 5xx', [ 'provider_error' => [ 'provider' => 'youtube', 'reason' => 'backendError', 'retry_at' => $nested_retry, 'retryable' => true ] ] );
$db12 = new Deferred_Test_DB();
$db12->jobs[96] = [ 'id' => 96, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db12->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
$db12->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db12;
$GLOBALS['deferred_scheduled'] = [];
$service->process_deferred_caption_sync( (object) $db12->jobs[96], (object) $db12->courses[5], (object) $db12->revisions[11] );
deferred_assert( 'failed' === (string) $db12->jobs[96]['job_status'], 'a retryable deferred 5xx did not stay retryable' );
deferred_assert( gmdate( 'Y-m-d H:i:s', $nested_retry ) === (string) $db12->jobs[96]['next_attempt_at'], 'the deferred retry persisted the backoff instead of the provider retry_at' );
$deferred_stored = json_decode( (string) $db12->jobs[96]['payload'], true );
deferred_assert( $nested_retry === (int) ( $deferred_stored['caption_sync']['retry_at'] ?? 0 ), 'the deferred retry dropped the provider retry_at' );
deferred_assert( abs( (int) ( $GLOBALS['deferred_scheduled'][0]['timestamp'] ?? 0 ) - $nested_retry ) <= 5, 'the deferred transport was scheduled for the backoff instead of the provider retry_at' );
Free_Library_LMS_Projection_Service::$sync_result = true;

// 19. Exact Library envelope: data['failures'] = [['code', 'message',
// 'data' => structured]]. Nested structured fields must surface for
// daily quota (quota_wait, attempt after reset), rate Retry-After, and
// auth with retryable=false. Top-level explicit fields always win.
$env_reset = time() + 3600;
$env_retry = $env_reset + 600;
$daily_envelope = [ 'failures' => [ [ 'code' => 'quotaExceeded', 'message' => 'Daily limit exceeded', 'data' => [ 'provider' => 'youtube', 'reason' => 'quotaExceeded', 'quota_kind' => 'daily', 'retry_at' => $env_retry, 'reset_at' => $env_reset ] ] ] ];
$env_plan = $call( 'quota_pause_plan', (object) [ 'id' => 77, 'payload' => '{}' ], 'youtube_quota_exceeded', $daily_envelope );
deferred_assert( is_array( $env_plan ) && false === (bool) $env_plan['exhausted'], 'the exact-envelope daily quota pause was ignored' );
$env_stored = json_decode( (string) $env_plan['payload'], true );
deferred_assert( 'quota_wait' === ( $env_stored['caption_sync']['status'] ?? '' ), 'the exact-envelope daily pause did not surface quota_wait' );
deferred_assert( $env_reset === (int) ( $env_stored['caption_sync']['reset_at'] ?? 0 ) && $env_retry === (int) ( $env_stored['caption_sync']['retry_at'] ?? 0 ), 'the exact-envelope reset/retry instants were lost or overwritten' );
deferred_assert( gmdate( 'Y-m-d H:i:s', max( $env_reset + 300, $env_retry ) ) === (string) $env_plan['next_attempt_at'], 'the exact-envelope next attempt is not after the reset' );
// Top-level explicit fields win over the envelope entries.
$precedence = $call( 'flatten_provider_error_data', [ 'reason' => 'customReason', 'failures' => [ [ 'code' => 'quotaExceeded', 'data' => [ 'reason' => 'quotaExceeded', 'retry_at' => $env_retry ] ] ] ] );
deferred_assert( 'customReason' === ( $precedence['reason'] ?? '' ), 'a top-level explicit field lost to an envelope entry' );
deferred_assert( $env_retry === (int) ( $precedence['retry_at'] ?? 0 ), 'a missing top-level field was not hoisted from the envelope entry' );
// Daily envelope end to end through the deferred driver.
Free_Library_LMS_Projection_Service::$sync_result = new WP_Error( 'youtube_quota_exceeded', 'Daily limit exceeded', $daily_envelope );
$db13 = new Deferred_Test_DB();
$db13->jobs[98] = [ 'id' => 98, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db13->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
$db13->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db13;
$GLOBALS['deferred_has_scheduled'] = false;
$GLOBALS['deferred_scheduled'] = [];
$service->process_deferred_caption_sync( (object) $db13->jobs[98], (object) $db13->courses[5], (object) $db13->revisions[11] );
deferred_assert( 'failed' === (string) $db13->jobs[98]['job_status'], 'the exact-envelope daily quota did not pause retryably' );
deferred_assert( gmdate( 'Y-m-d H:i:s', max( $env_reset + 300, $env_retry ) ) === (string) $db13->jobs[98]['next_attempt_at'], 'the exact-envelope daily retry was not scheduled after the reset' );
$env_job_stored = json_decode( (string) $db13->jobs[98]['payload'], true );
deferred_assert( 'quota_wait' === ( $env_job_stored['caption_sync']['status'] ?? '' ), 'the exact-envelope daily payload lost quota_wait' );
deferred_assert( 1 === count( $GLOBALS['deferred_scheduled'] ), 'the exact-envelope daily pause scheduled no transport' );
Free_Library_LMS_Projection_Service::$sync_result = true;
// Rate envelope end to end: Retry-After honored, no daily counter.
$rate_retry = time() + 900;
$rate_envelope = [ 'failures' => [ [ 'code' => 'rateLimitExceeded', 'message' => 'Rate limit exceeded', 'data' => [ 'provider' => 'youtube', 'reason' => 'rateLimitExceeded', 'retry_at' => $rate_retry, 'retryable' => true ] ] ] ];
Free_Library_LMS_Projection_Service::$sync_result = new WP_Error( 'youtube_rate_limited', 'Rate limit exceeded', $rate_envelope );
$db14 = new Deferred_Test_DB();
$db14->jobs[97] = [ 'id' => 97, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db14->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
$db14->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db14;
$GLOBALS['deferred_scheduled'] = [];
$service->process_deferred_caption_sync( (object) $db14->jobs[97], (object) $db14->courses[5], (object) $db14->revisions[11] );
deferred_assert( 'failed' === (string) $db14->jobs[97]['job_status'], 'the exact-envelope rate limit did not stay retryable' );
deferred_assert( gmdate( 'Y-m-d H:i:s', $rate_retry ) === (string) $db14->jobs[97]['next_attempt_at'], 'the exact-envelope rate Retry-After was ignored for the next attempt' );
$rate_stored = json_decode( (string) $db14->jobs[97]['payload'], true );
deferred_assert( $rate_retry === (int) ( $rate_stored['caption_sync']['retry_at'] ?? 0 ), 'the exact-envelope rate retry_at was dropped from the payload' );
deferred_assert( 0 === (int) ( $rate_stored['caption_sync']['daily_defers'] ?? 0 ), 'a rate pause incremented the daily defer counter' );
Free_Library_LMS_Projection_Service::$sync_result = true;
// Auth envelope end to end: nested retryable=false dead-letters visibly
// with no further transport, and the publication itself is untouched.
$auth_envelope = [ 'failures' => [ [ 'code' => 'authError', 'message' => 'Invalid credentials', 'data' => [ 'provider' => 'youtube', 'reason' => 'authError', 'retryable' => false ] ] ] ];
Free_Library_LMS_Projection_Service::$sync_result = new WP_Error( 'youtube_auth_error', 'Invalid credentials', $auth_envelope );
$db15 = new Deferred_Test_DB();
$db15->jobs[99] = [ 'id' => 99, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
$db15->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
$db15->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 7, 'payload' => '{}', 'checksum' => '' ];
$GLOBALS['wpdb'] = $db15;
$GLOBALS['deferred_scheduled'] = [];
$service->process_deferred_caption_sync( (object) $db15->jobs[99], (object) $db15->courses[5], (object) $db15->revisions[11] );
deferred_assert( 'dead_letter' === (string) $db15->jobs[99]['job_status'], 'nested retryable=false did not terminate the sync visibly' );
deferred_assert( [] === $GLOBALS['deferred_scheduled'], 'a terminal auth failure scheduled further transport' );
deferred_assert( 'published' === (string) $db15->courses[5]['status'] && 'published' === (string) $db15->revisions[11]['revision_state'], 'an auth sync failure touched the publication lifecycle' );
Free_Library_LMS_Projection_Service::$sync_result = true;
// Duplicate-race insert: a lost insert that finds the winner's exact
// idempotency key adopts its id; a genuine failure still returns 0.
$db16 = new Deferred_Test_DB();
$race_key = hash( 'sha256', implode( '|', [ 5, 13, 3, 'caption_sync_deferred' ] ) );
$db16->jobs[101] = [ 'id' => 101, 'course_id' => 5, 'revision_id' => 13, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 0, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 30 ), 'payload' => '{}', 'last_error' => null, 'idempotency_key' => $race_key ];
$db16->fail_insert = true;
$GLOBALS['wpdb'] = $db16;
$adopted = $service->insert_deferred_caption_sync_job( (object) [ 'id' => 5 ], (object) [ 'id' => 13, 'content_revision' => 3 ] );
deferred_assert( 101 === $adopted, 'a duplicate-race insert did not adopt the existing outbox id' );
$db17 = new Deferred_Test_DB();
$db17->fail_insert = true;
$GLOBALS['wpdb'] = $db17;
deferred_assert( 0 === $service->insert_deferred_caption_sync_job( (object) [ 'id' => 5 ], (object) [ 'id' => 13, 'content_revision' => 3 ] ), 'a genuine insert failure did not return 0 for rollback' );

// 20. Revision-specific status for a newer failed candidate still exposes
// the live published sync under caption_sync (with its own revision_id
// for clarity), including can_retry — without altering the working
// revision identity or its expected-revision retry path.
$db18 = new Deferred_Test_DB();
$db18->courses[5] = [ 'content_revision' => 7, 'publication_state' => 'published', 'sync_state' => 'sync_failed', 'published_revision_id' => 12 ];
$db18->revisions[14] = [ 'id' => 14, 'course_id' => 5, 'content_revision' => 7, 'revision_state' => 'failed', 'checksum' => '', 'payload' => '{}', 'failure_code' => 'media_delivery_incomplete', 'failure_message' => 'media failed', 'created_at' => '2026-09-26 10:00:00', 'published_at' => null ];
$db18->revisions[12] = [ 'id' => 12, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'checksum' => '', 'payload' => '{}', 'failure_code' => '', 'failure_message' => null, 'created_at' => '2026-09-26 09:00:00', 'published_at' => '2026-09-26 09:30:00' ];
$db18->jobs[102] = [ 'id' => 102, 'course_id' => 5, 'revision_id' => 14, 'job_type' => 'media_validate', 'job_order' => 1, 'job_status' => 'failed', 'attempts' => 6, 'next_attempt_at' => null, 'last_error' => '[media_delivery_incomplete] media failed', 'completed_at' => null ];
$db18->jobs[103] = [ 'id' => 103, 'course_id' => 5, 'revision_id' => 12, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'failed', 'attempts' => 1, 'next_attempt_at' => null, 'last_error' => '[youtube_transient_error] blip', 'completed_at' => null, 'payload' => '{}' ];
$GLOBALS['wpdb'] = $db18;
$failed_status = $service->publication_status( 5, 14 );
deferred_assert( is_array( $failed_status ), 'revision-specific status failed for the newer failed candidate' );
deferred_assert( 14 === (int) ( $failed_status['revision_id'] ?? 0 ) && 'failed' === ( $failed_status['revision_state'] ?? '' ), 'the working revision identity was altered by the sync fallback' );
deferred_assert( ! array_key_exists( 'published_caption_sync', $failed_status ), 'the dead published_caption_sync field is still exposed' );
$live_sync = $failed_status['caption_sync'] ?? null;
deferred_assert( is_array( $live_sync ), 'the newer failed candidate hides the live published sync' );
deferred_assert( 12 === (int) ( $live_sync['revision_id'] ?? 0 ) && 103 === (int) ( $live_sync['job_id'] ?? 0 ), 'the surfaced sync is not the live published revision summary' );
deferred_assert( true === (bool) ( $live_sync['can_retry'] ?? false ), 'the live published sync lost can_retry on the failed-candidate response' );
deferred_assert( 2 === (int) ( $failed_status['poll_after'] ?? 0 ), 'the failed-candidate response does not keep polling the active published sync' );

// A wrapped or thrown renewal error must not reopen this delivery after a
// later healthy heartbeat. Repeated callbacks retain the original denial.
foreach ( [ 'wrapped', 'throw' ] as $failure_mode ) {
    $renewal_db = new Deferred_Test_DB();
    $renewal_db->fail_heartbeat_at = 3;
    $renewal_db->jobs[104] = [ 'id' => 104, 'course_id' => 5, 'revision_id' => 11, 'job_type' => 'caption_sync_deferred', 'job_order' => 1000, 'job_status' => 'queued', 'attempts' => 2, 'next_attempt_at' => null, 'payload' => '{}', 'lease_token' => null, 'last_error' => null ];
    $renewal_db->courses[5] = [ 'id' => 5, 'status' => 'published', 'published_revision_id' => 11, 'content_revision' => 5 ];
    $renewal_db->revisions[11] = [ 'id' => 11, 'course_id' => 5, 'content_revision' => 5, 'revision_state' => 'published', 'author_user_id' => 23, 'payload' => '{}', 'checksum' => '' ];
    $GLOBALS['wpdb'] = $renewal_db;
    $GLOBALS['deferred_actor_changes'] = [];
    $GLOBALS['deferred_scheduled'] = [];
    $provider_mutations = 0;
    Free_Library_LMS_Projection_Service::$sync_hook = static function ( $course_id, $revision_id, $lease_guard ) use ( $failure_mode, &$provider_mutations ) {
        $first = $lease_guard();
        deferred_assert( is_wp_error( $first ) && 'publication_job_heartbeat_failed' === $first->get_error_code(), 'renewal failure did not reach the Library guard' );
        $second = $lease_guard();
        if ( ! is_wp_error( $second ) ) $provider_mutations++;
        deferred_assert( $first === $second, 'a later healthy renewal reopened the failed delivery' );
        if ( 'throw' === $failure_mode ) throw new RuntimeException( 'Library sync interrupted after guard failure' );
        return new WP_Error( 'library_projection_published_caption_sync_pending', 'Wrapped guard failure', [ 'status' => 502, 'failures' => [ [ 'code' => $first->get_error_code(), 'data' => $first->get_error_data() ] ] ] );
    };
    $service->process_deferred_caption_sync( (object) $renewal_db->jobs[104], (object) $renewal_db->courses[5], (object) $renewal_db->revisions[11] );
    Free_Library_LMS_Projection_Service::$sync_hook = null;
    deferred_assert( 0 === $provider_mutations && 3 === $renewal_db->heartbeat_count, 'deferred processing continued after failed renewal' );
    deferred_assert( 'running' === $renewal_db->jobs[104]['job_status'] && [] === $renewal_db->updates && [] === $GLOBALS['deferred_scheduled'], 'failed renewal acknowledged/dead-lettered/scheduled the delivery' );
    deferred_assert( 'published' === $renewal_db->courses[5]['status'] && 'published' === $renewal_db->revisions[11]['revision_state'], 'failed optional renewal altered publication' );
    deferred_assert( [ 23, 7 ] === $GLOBALS['deferred_actor_changes'], 'deferred guard exit did not restore the caller identity' );
}

echo "LMS deferred caption sync + due-time test passed.\n";
