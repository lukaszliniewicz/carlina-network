<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/fixtures/lms-publication-admission-probe.php';

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ?? '' );
}

function current_time( string $type, bool $gmt = false ): string {
    return '2026-07-22 10:00:00';
}

function wp_json_encode( $value, int $flags = 0 ) {
    return json_encode( $value, $flags );
}

function rest_url( string $path = '' ): string {
    return '/' . ltrim( $path, '/' );
}

function do_action(): void {}

function as_has_scheduled_action( string $hook, array $args, string $group ): bool {
    return (bool) ( $GLOBALS['fake_already_scheduled'] ?? false );
}

function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique = false ): int {
    $GLOBALS['wpdb']->scheduled[] = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
    return 123;
}

function wp_next_scheduled( string $hook, array $args = [] ) {
    return false;
}

function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
    $GLOBALS['wpdb']->scheduled[] = compact( 'timestamp', 'hook', 'args' );
    return true;
}

final class IARF_LMS_Localization_Service {
    public function assert_expected_revision( $course_id, $expected_revision, $lock = false ) {
        $course = $GLOBALS['wpdb']->courses[(int) $course_id] ?? null;
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( (int) $expected_revision !== (int) $course['content_revision'] ) {
            return new WP_Error( 'course_revision_conflict', 'The course changed.', [ 'status' => 409 ] );
        }
        return true;
    }
}

final class IARF_Course_Service {
    public function validate_publication_integrations( ...$args ) {
        return new WP_Error( 'unexpected_preflight', 'Preflight should not run during recovery.' );
    }
}

final class PublishRecoveryFakeDB {
	use IARF_Publication_Admission_Probe;

	/**
	 * Current diagnostic from the actual connection-state probe.
	 *
	 * @var string
	 */
	public string $last_error = '';

    public string $prefix = 'wp_';
    /** @var array<int,array<string,mixed>> */
    public array $courses = [];
    /** @var array<int,array<string,mixed>> */
    public array $revisions = [];
    /** @var array<int,array<string,mixed>> */
    public array $jobs = [];
    /** @var string[] */
    public array $queries = [];
    /** @var array<int,array{table:string,data:array,where:array}> */
    public array $updates = [];
    /** @var array<int,array<string,mixed>> */
    public array $scheduled = [];
    public bool $fail_start = false;
    /** @var array<int,array<string,mixed>>|null stale helper rows to simulate a race */
    public $stale_helper_jobs = null;
    /** @var array<string,mixed>|null post-race locked reads (retry_job FOR UPDATE) */
    public $locked_course_row = null;
    /** @var array<string,mixed>|null */
    public $locked_revision_row = null;
    /** @var array<string,mixed>|null */
    public $locked_job_row = null;
    /** @var array<string,mixed>|null fresh publication_status course (ARRAY_A) */
    public $status_course_row = null;
    /** @var array<string,mixed>|null fresh publication_status revision (ARRAY_A shape) */
    public $status_revision_row = null;
    /** @var array<int,array<string,mixed>>|null fresh publication_status job rows */
    public $status_job_rows = null;

	public function prepare( string $query, ...$args ) {
		if ( false !== strpos( $query, '%i' ) || false !== strpos( $query, 'information_schema.TABLES' ) ) {
			return $this->publication_probe_call( 'prepare', $query, ...$args );
		}
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[dfs]/',
                static function( array $match ) use ( $arg ): string {
                    if ( '%d' === $match[0] ) return (string) (int) $arg;
                    if ( '%f' === $match[0] ) return (string) (float) $arg;
                    return "'" . str_replace( "'", "''", (string) $arg ) . "'";
                },
                $query,
                1
            );
        }
        return $query;
    }

    public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return $this->publication_probe_call( 'get_row', $query, $output );
		}
        // Locked retry_job reads (post-race overrides win).
        if ( false !== strpos( $query, 'FOR UPDATE' ) ) {
            if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) && preg_match( '/id = (\d+) AND course_id = (\d+)/', $query, $m ) ) {
                if ( null !== $this->locked_job_row ) return (object) $this->locked_job_row;
                $job = $this->jobs[(int) $m[1]] ?? null;
                return $job ? (object) $job : null;
            }
            if ( false !== strpos( $query, 'iarf_lms_course_revisions' ) && preg_match( '/id = (\d+) AND course_id = (\d+)/', $query, $m ) ) {
                if ( null !== $this->locked_revision_row ) return (object) $this->locked_revision_row;
                $rev = $this->revisions[(int) $m[1]] ?? null;
                return $rev ? (object) $rev : null;
            }
            if ( false !== strpos( $query, 'iarf_lms_courses' ) && preg_match( '/id = (\d+)/', $query, $m ) ) {
                if ( null !== $this->locked_course_row ) return (object) $this->locked_course_row;
                $course = $this->courses[(int) $m[1]] ?? null;
                return $course ? (object) $course : null;
            }
            return null;
        }
        // publication_status revision (ARRAY_A, post-race override wins).
        if ( false !== strpos( $query, 'iarf_lms_course_revisions WHERE id =' ) && ARRAY_A === $output ) {
            if ( preg_match( '/id = (\d+) AND course_id = (\d+)/', $query, $m ) ) {
                $rev = $this->status_revision_row ?? $this->revisions[(int) $m[1]] ?? null;
                if ( ! $rev ) return null;
                return [
                    'id' => (int) $rev['id'],
                    'course_id' => (int) $rev['course_id'],
                    'content_revision' => (int) $rev['content_revision'],
                    'revision_state' => (string) $rev['revision_state'],
                    'checksum' => (string) $rev['checksum'],
                    'payload' => (string) $rev['payload'],
                    'failure_code' => (string) ( $rev['failure_code'] ?? '' ),
                    'failure_message' => $rev['failure_message'] ?? null,
                    'created_at' => '2026-07-22 09:00:00',
                    'published_at' => null,
                ];
            }
        }
        // publication_status course (ARRAY_A, post-race override wins).
        if ( false !== strpos( $query, 'FROM wp_iarf_lms_courses WHERE id =' ) && ARRAY_A === $output ) {
            if ( preg_match( '/id = (\d+)/', $query, $m ) ) {
                $course = $this->status_course_row ?? $this->courses[(int) $m[1]] ?? null;
                if ( ! $course ) return null;
                return [
                    'content_revision' => (int) $course['content_revision'],
                    'publication_state' => (string) $course['publication_state'],
                    'sync_state' => (string) $course['sync_state'],
                    'published_revision_id' => (int) $course['published_revision_id'],
                ];
            }
        }
        // request_publication initial course read.
        if ( false !== strpos( $query, 'iarf_lms_courses WHERE id =' ) && preg_match( '/id = (\d+)/', $query, $m ) ) {
            $course = $this->courses[(int) $m[1]] ?? null;
            return $course ? (object) $course : null;
        }
        // request_publication existing revision read.
        if ( false !== strpos( $query, 'iarf_lms_course_revisions WHERE course_id =' ) && preg_match( '/course_id = (\d+) AND content_revision = (\d+)/', $query, $m ) ) {
            foreach ( $this->revisions as $rev ) {
                if ( (int) $rev['course_id'] === (int) $m[1] && (int) $rev['content_revision'] === (int) $m[2] ) {
                    return (object) $rev;
                }
            }
            return null;
        }
        return null;
    }

    public function get_results( string $query, $output = null ): array {
        if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) && preg_match( '/revision_id = (\d+)/', $query, $m ) ) {
            $revision_id = (int) $m[1];
            // Optional race injection: helper query returns stale rows.
            if ( null !== $this->stale_helper_jobs && false !== strpos( $query, 'next_attempt_at' ) && false === strpos( $query, 'attempts' ) ) {
                return $this->stale_helper_jobs;
            }
            // Fresh status query (has attempts) uses post-race rows when set.
            if ( null !== $this->status_job_rows && false !== strpos( $query, 'attempts' ) ) {
                return $this->status_job_rows;
            }
            $rows = [];
            foreach ( $this->jobs as $job ) {
                if ( (int) $job['revision_id'] !== $revision_id ) continue;
                $rows[] = [
                    'id' => (string) $job['id'],
                    'job_type' => (string) $job['job_type'],
                    'job_order' => (string) $job['job_order'],
                    'job_status' => (string) $job['job_status'],
                    'attempts' => (string) ( $job['attempts'] ?? 0 ),
                    'next_attempt_at' => $job['next_attempt_at'] ?? null,
                    'last_error' => $job['last_error'] ?? null,
                    'completed_at' => $job['completed_at'] ?? null,
                ];
            }
            usort( $rows, static function( $a, $b ) {
                return [ (int) $a['job_order'], (int) $a['id'] ] <=> [ (int) $b['job_order'], (int) $b['id'] ];
            } );
            return $rows;
        }
        return [];
    }

    public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			return $this->publication_probe_call( 'get_var', $query );
		}
        if ( false !== strpos( $query, 'SELECT revision_state FROM' ) && preg_match( '/id = (\d+)/', $query, $m ) ) {
            if ( null !== $this->status_revision_row && (int) $m[1] === (int) $this->status_revision_row['id'] ) {
                return (string) $this->status_revision_row['revision_state'];
            }
            $rev = $this->revisions[(int) $m[1]] ?? null;
            return $rev ? (string) $rev['revision_state'] : null;
        }
        if ( false !== strpos( $query, 'SELECT payload FROM' ) && preg_match( '/id = (\d+)/', $query, $m ) ) {
            $job = $this->jobs[(int) $m[1]] ?? null;
            return $job ? (string) ( $job['payload'] ?? '' ) : null;
        }
        if ( false !== strpos( $query, 'SELECT published_revision_id FROM' ) && preg_match( '/id = (\d+)/', $query, $m ) ) {
            if ( null !== $this->status_course_row ) return (string) $this->status_course_row['published_revision_id'];
            $course = $this->courses[(int) $m[1]] ?? null;
            return $course ? (string) $course['published_revision_id'] : null;
        }
        return null;
    }

    public function query( string $query ) {
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT) `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) {
			return $this->publication_probe_call( 'query', $query );
		}
        $this->queries[] = $query;
        if ( 'START TRANSACTION' === $query ) {
            return $this->fail_start ? false : 1;
        }
        if ( 'COMMIT' === $query || 'ROLLBACK' === $query ) return 1;
        if ( false !== strpos( $query, "job_status = 'cancelled'" ) && false !== strpos( $query, 'job_order >' ) ) {
            if ( preg_match( '/revision_id = (\d+) AND job_order > (\d+)/', $query, $m ) ) {
                $revision_id = (int) $m[1];
                $order = (int) $m[2];
                $count = 0;
                foreach ( $this->jobs as &$job ) {
                    if ( (int) $job['revision_id'] === $revision_id && (int) $job['job_order'] > $order && 'cancelled' === $job['job_status'] ) {
                        $job['job_status'] = 'queued';
                        $job['attempts'] = 0;
                        $job['last_error'] = null;
                        $job['next_attempt_at'] = '2026-07-22 10:00:00';
                        $job['locked_at'] = null;
                        $job['lease_token'] = null;
                        $job['started_at'] = null;
                        $job['completed_at'] = null;
                        $job['duration_ms'] = 0;
                        $count++;
                    }
                }
                unset( $job );
                return $count;
            }
            return 0;
        }
        return 1;
    }

    public function update( string $table, array $data, array $where ) {
        $this->updates[] = compact( 'table', 'data', 'where' );
        if ( 'wp_iarf_lms_sync_jobs' === $table && isset( $where['id'] ) ) {
            $id = (int) $where['id'];
            if ( ! isset( $this->jobs[$id] ) ) return 0;
            foreach ( $data as $k => $v ) $this->jobs[$id][$k] = $v;
            return 1;
        }
        if ( 'wp_iarf_lms_course_revisions' === $table && isset( $where['id'] ) ) {
            $id = (int) $where['id'];
            if ( ! isset( $this->revisions[$id] ) ) return 0;
            foreach ( $data as $k => $v ) $this->revisions[$id][$k] = $v;
            return 1;
        }
        if ( 'wp_iarf_lms_courses' === $table && isset( $where['id'] ) ) {
            $id = (int) $where['id'];
            if ( ! isset( $this->courses[$id] ) ) return 0;
            if ( isset( $where['content_revision'] ) && (int) $where['content_revision'] !== (int) $this->courses[$id]['content_revision'] ) return 0;
            foreach ( $data as $k => $v ) $this->courses[$id][$k] = $v;
            return 1;
        }
        return 1;
    }
}

function recovery_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS publication publish recovery test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

function build_production_db( array $overrides = [] ): PublishRecoveryFakeDB {
    $db = new PublishRecoveryFakeDB();
    $payload = (string) json_encode( [ 'course' => [ 'id' => 63, 'content_revision' => 94 ], 'provider_ids' => [ 991, 992 ] ] );
    $db->courses[63] = [
        'id' => 63,
        'content_revision' => 94,
        'publication_state' => 'draft',
        'sync_state' => 'sync_failed',
        'published_revision_id' => 0,
        'status' => 'draft',
    ];
    $db->revisions[42] = [
        'id' => 42,
        'course_id' => 63,
        'content_revision' => 94,
        'revision_state' => 'failed',
        'payload' => $payload,
        'checksum' => hash( 'sha256', $payload ),
        'failure_code' => 'compensation_failed',
        'failure_message' => 'compensate failed',
        'author_user_id' => 7,
    ];
    $types = [ 98 => 'media_validate', 99 => 'caption_publish', 100 => 'calendar_zoom', 101 => 'library_stage' ];
    $order = 0;
    foreach ( $types as $id => $type ) {
        $db->jobs[$id] = [
            'id' => $id,
            'course_id' => 63,
            'revision_id' => 42,
            'job_type' => $type,
            'job_order' => $order++,
            'job_status' => 'succeeded',
            'attempts' => 1,
            'next_attempt_at' => null,
            'last_error' => null,
            'completed_at' => '2026-07-22 09:30:00',
            'payload' => (string) json_encode( [ 'content_revision' => 94, 'provider_ids' => [ 991 ] ] ),
        ];
    }
    $db->jobs[102] = [
        'id' => 102,
        'course_id' => 63,
        'revision_id' => 42,
        'job_type' => 'promote',
        'job_order' => 4,
        'job_status' => 'dead_letter',
        'attempts' => 6,
        'next_attempt_at' => null,
        'last_error' => '[caption_publish] failed',
        'completed_at' => '2026-07-22 09:45:00',
        'payload' => (string) json_encode( [ 'content_revision' => 94, 'provider_ids' => [ 991, 992 ] ] ),
    ];
    // Optional work must never select recovery and must stay untouched.
    $db->jobs[103] = [
        'id' => 103, 'course_id' => 63, 'revision_id' => 42, 'job_type' => 'caption_cleanup',
        'job_order' => 999, 'job_status' => 'failed', 'attempts' => 2,
        'next_attempt_at' => null, 'last_error' => 'cleanup failed', 'completed_at' => null,
        'payload' => '{}',
    ];
    $db->jobs[104] = [
        'id' => 104, 'course_id' => 63, 'revision_id' => 42, 'job_type' => 'caption_sync_deferred',
        'job_order' => 1000, 'job_status' => 'failed', 'attempts' => 1,
        'next_attempt_at' => null, 'last_error' => 'sync failed', 'completed_at' => null,
        'payload' => '{}',
    ];
    foreach ( $overrides as $key => $value ) $db->{$key} = $value;
    return $db;
}

$GLOBALS['fake_already_scheduled'] = false;

// 1. Current failed request resumes earliest unfinished required job.
$db = build_production_db();
$GLOBALS['wpdb'] = $db;
$service = new IARF_LMS_Publication_Service();
$before_payload = $db->revisions[42]['payload'];
$before_checksum = $db->revisions[42]['checksum'];
$before_provider_payload_98 = $db->jobs[98]['payload'];
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_array( $result ), 'current failed Publish did not resume' );
recovery_assert( 'resumed' === ( $result['recovery_action'] ?? '' ), 'resumed Publish lacks recovery_action=resumed' );
recovery_assert( 102 === (int) ( $result['resumed_job_id'] ?? 0 ), 'resumed Publish did not target the dead-letter promote job' );
recovery_assert( $before_payload === $db->revisions[42]['payload'], 'resume rewrote the immutable revision payload' );
recovery_assert( $before_checksum === $db->revisions[42]['checksum'], 'resume rewrote the immutable revision checksum' );
recovery_assert( $before_provider_payload_98 === $db->jobs[98]['payload'], 'resume rewrote a succeeded job provider payload' );
foreach ( [ 98, 99, 100, 101 ] as $id ) {
    recovery_assert( 'succeeded' === $db->jobs[$id]['job_status'], "succeeded job {$id} was disturbed by resume" );
}
recovery_assert( 'queued' === $db->jobs[102]['job_status'], 'dead-letter promote job was not requeued' );
recovery_assert( 0 === (int) $db->jobs[102]['attempts'], 'resume did not reset the attempt budget' );
recovery_assert( 'failed' === $db->jobs[103]['job_status'] && 'failed' === $db->jobs[104]['job_status'], 'optional caption work was disturbed by required recovery' );
recovery_assert( 'candidate' === $db->revisions[42]['revision_state'], 'failed revision was not reopened as candidate' );
recovery_assert( true === ( $result['current'] ?? false ) && false === ( $result['terminal'] ?? true ), 'resumed status is not the current non-terminal candidate' );
recovery_assert( 1 === count( $db->scheduled ) && 102 === (int) ( $db->scheduled[0]['args']['job_id'] ?? 0 ), 'causal job was not scheduled exactly once' );
recovery_assert( in_array( 'START TRANSACTION', $db->queries, true ) && in_array( 'COMMIT', $db->queries, true ), 'resume did not use a committed transaction' );

// 2. Earlier queued required work blocks a later failed job (also covers duplicate clicks).
$db = build_production_db();
$db->jobs[100]['job_status'] = 'queued';
$db->jobs[100]['next_attempt_at'] = '2026-07-22 10:00:00';
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_array( $result ), 'queued-earlier Publish did not return status' );
recovery_assert( 'recovery_wait' === ( $result['recovery_action'] ?? '' ), 'queued-earlier Publish did not signal recovery_wait' );
recovery_assert( 100 === (int) ( $result['resumed_job_id'] ?? 0 ), 'queued-earlier Publish did not identify the earliest unfinished job' );
recovery_assert( [] === $db->updates, 'queued-earlier Publish mutated state instead of waiting' );
recovery_assert( [] === $db->scheduled, 'queued-earlier Publish duplicated transport' );
recovery_assert( 'dead_letter' === $db->jobs[102]['job_status'], 'queued-earlier Publish skipped ahead to the later failed job' );

// 3. Expected-revision conflict is preserved.
$db = build_production_db();
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 93, 7 );
recovery_assert( is_wp_error( $result ), 'stale expected revision was not rejected' );
recovery_assert( 'course_revision_conflict' === $result->get_error_code(), 'expected-revision conflict returned the wrong code' );
recovery_assert( [] === $db->updates && [] === $db->scheduled, 'rejected expected revision mutated or scheduled work' );

// 4. Genuinely superseded revision stays a strict error.
$db = build_production_db();
$db->revisions[42]['revision_state'] = 'superseded';
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_wp_error( $result ), 'superseded revision was resumed' );
recovery_assert( 'publication_retry_required' === $result->get_error_code(), 'superseded revision returned the wrong strict code' );
recovery_assert( [] === $db->updates && [] === $db->scheduled, 'superseded retry mutated or scheduled work' );

// 5. No required recovery job stays a strict error.
$db = build_production_db();
foreach ( [ 98, 99, 100, 101, 102 ] as $id ) {
    $db->jobs[$id]['job_status'] = 'succeeded';
    $db->jobs[$id]['next_attempt_at'] = null;
}
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_wp_error( $result ), 'all-succeeded failure returned a resumed status' );
recovery_assert( 'publication_retry_required' === $result->get_error_code(), 'no-recovery case returned the wrong strict code' );
recovery_assert( [] === $db->scheduled, 'no-recovery case scheduled transport' );

// 6. Failed future-due cooldown polls instead of resetting the schedule.
$db = build_production_db();
$db->jobs[102]['job_status'] = 'failed';
$db->jobs[102]['next_attempt_at'] = gmdate( 'Y-m-d H:i:s', time() + 3600 );
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_array( $result ), 'future-due cooldown did not return status' );
recovery_assert( 'recovery_wait' === ( $result['recovery_action'] ?? '' ), 'future-due cooldown did not signal recovery_wait' );
recovery_assert( 102 === (int) ( $result['resumed_job_id'] ?? 0 ), 'future-due cooldown identified the wrong job' );
recovery_assert( 'failed' === $db->jobs[102]['job_status'], 'future-due cooldown reset the worker schedule' );
recovery_assert( [] === $db->scheduled, 'future-due cooldown duplicated transport' );

// 7. Earlier cancelled required work must not be skipped to a later failed job.
$db = build_production_db();
$db->jobs[100]['job_status'] = 'cancelled';
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_wp_error( $result ), 'cancelled-earlier Publish skipped to the later failed job' );
recovery_assert( 'publication_retry_required' === $result->get_error_code(), 'cancelled-earlier case returned the wrong strict code' );
recovery_assert( 'cancelled' === $db->jobs[100]['job_status'] && 'dead_letter' === $db->jobs[102]['job_status'], 'cancelled-earlier Publish mutated unrelated jobs' );
recovery_assert( [] === $db->scheduled, 'cancelled-earlier Publish scheduled the skipped job' );

// 8. Concurrent double-Publish after the first resume returns status without duplication.
// Stale pre-race reads see the failed revision/dead-letter job; the winner's
// post-race state (candidate + queued) is visible only to locked reads and
// the fresh status.
$db = build_production_db();
$db->stale_helper_jobs = [
    [ 'id' => '98', 'job_type' => 'media_validate', 'job_order' => '0', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '99', 'job_type' => 'caption_publish', 'job_order' => '1', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '100', 'job_type' => 'calendar_zoom', 'job_order' => '2', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '101', 'job_type' => 'library_stage', 'job_order' => '3', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '102', 'job_type' => 'promote', 'job_order' => '4', 'job_status' => 'dead_letter', 'attempts' => '6', 'next_attempt_at' => null, 'last_error' => 'stale', 'completed_at' => null ],
    [ 'id' => '103', 'job_type' => 'caption_cleanup', 'job_order' => '999', 'job_status' => 'failed', 'attempts' => '2', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
    [ 'id' => '104', 'job_type' => 'caption_sync_deferred', 'job_order' => '1000', 'job_status' => 'failed', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
];
$db->locked_job_row = array_merge( $db->jobs[102], [ 'job_status' => 'queued', 'next_attempt_at' => '2026-07-22 10:00:00' ] );
$db->locked_revision_row = array_merge( $db->revisions[42], [ 'revision_state' => 'candidate', 'failure_code' => '', 'failure_message' => null ] );
$db->locked_course_row = array_merge( $db->courses[63], [ 'publication_state' => 'candidate', 'sync_state' => 'queued' ] );
$db->status_revision_row = array_merge( $db->revisions[42], [ 'revision_state' => 'candidate', 'failure_code' => '', 'failure_message' => null ] );
$db->status_course_row = array_merge( $db->courses[63], [ 'publication_state' => 'candidate', 'sync_state' => 'queued' ] );
$db->status_job_rows = [
    [ 'id' => '98', 'job_type' => 'media_validate', 'job_order' => '0', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '99', 'job_type' => 'caption_publish', 'job_order' => '1', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '100', 'job_type' => 'calendar_zoom', 'job_order' => '2', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '101', 'job_type' => 'library_stage', 'job_order' => '3', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '102', 'job_type' => 'promote', 'job_order' => '4', 'job_status' => 'queued', 'attempts' => '0', 'next_attempt_at' => '2026-07-22 10:00:00', 'last_error' => null, 'completed_at' => null ],
    [ 'id' => '103', 'job_type' => 'caption_cleanup', 'job_order' => '999', 'job_status' => 'failed', 'attempts' => '2', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
    [ 'id' => '104', 'job_type' => 'caption_sync_deferred', 'job_order' => '1000', 'job_status' => 'failed', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
];
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_array( $result ), 'concurrent double-Publish did not return the existing status' );
recovery_assert( 'recovery_wait' === ( $result['recovery_action'] ?? '' ), 'concurrent double-Publish did not signal recovery_wait' );
recovery_assert( 'candidate' === ( $result['revision_state'] ?? '' ) && true === ( $result['current'] ?? false ), 'concurrent double-Publish did not return the current candidate status' );
$count_queued_102 = 0;
foreach ( $db->scheduled as $item ) {
    if ( 102 === (int) ( $item['args']['job_id'] ?? 0 ) ) $count_queued_102++;
}
recovery_assert( 0 === $count_queued_102, 'concurrent double-Publish duplicated the retry transport' );
recovery_assert( [] === $db->updates, 'concurrent double-Publish duplicated state writes' );

// 9. Failed transaction start performs no mutation.
$db = build_production_db();
$db->fail_start = true;
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_wp_error( $result ), 'failed transaction start did not return an error' );
recovery_assert( 'sync_job_retry_failed' === $result->get_error_code(), 'failed transaction start returned the wrong code' );
recovery_assert( [] === $db->updates, 'failed transaction start mutated state' );
recovery_assert( [] === $db->scheduled, 'failed transaction start scheduled transport' );
recovery_assert( 'failed' === $db->revisions[42]['revision_state'], 'failed transaction start changed the revision' );
recovery_assert( 'dead_letter' === $db->jobs[102]['job_status'], 'failed transaction start changed the causal job' );

// 10. Concurrent supersession after helper selection keeps the original error.
// Stale pre-race reads see failed revision/job 102 failed; a newer draft (95)
// supersedes revision 42 and cancels its failed work before the retry lock.
$db = build_production_db();
$db->jobs[102]['job_status'] = 'failed';
$db->jobs[102]['attempts'] = 6;
$db->jobs[102]['next_attempt_at'] = '2026-07-22 10:00:00';
$db->stale_helper_jobs = [
    [ 'id' => '98', 'job_type' => 'media_validate', 'job_order' => '0', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '99', 'job_type' => 'caption_publish', 'job_order' => '1', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '100', 'job_type' => 'calendar_zoom', 'job_order' => '2', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '101', 'job_type' => 'library_stage', 'job_order' => '3', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '102', 'job_type' => 'promote', 'job_order' => '4', 'job_status' => 'failed', 'attempts' => '6', 'next_attempt_at' => '2026-07-22 10:00:00', 'last_error' => 'stale', 'completed_at' => null ],
    [ 'id' => '103', 'job_type' => 'caption_cleanup', 'job_order' => '999', 'job_status' => 'failed', 'attempts' => '2', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
    [ 'id' => '104', 'job_type' => 'caption_sync_deferred', 'job_order' => '1000', 'job_status' => 'failed', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
];
$db->locked_job_row = array_merge( $db->jobs[102], [ 'job_status' => 'cancelled' ] );
$db->locked_revision_row = array_merge( $db->revisions[42], [ 'revision_state' => 'superseded', 'failure_code' => 'stale_revision', 'failure_message' => 'A newer draft superseded this publication candidate.' ] );
$db->locked_course_row = array_merge( $db->courses[63], [ 'content_revision' => 95, 'publication_state' => 'published', 'sync_state' => 'dirty', 'status' => 'published', 'published_revision_id' => 17 ] );
$db->status_revision_row = array_merge( $db->revisions[42], [ 'revision_state' => 'superseded', 'failure_code' => 'stale_revision', 'failure_message' => 'A newer draft superseded this publication candidate.' ] );
$db->status_course_row = array_merge( $db->courses[63], [ 'content_revision' => 95, 'publication_state' => 'published', 'sync_state' => 'dirty', 'published_revision_id' => 17 ] );
$db->status_job_rows = [
    [ 'id' => '98', 'job_type' => 'media_validate', 'job_order' => '0', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '99', 'job_type' => 'caption_publish', 'job_order' => '1', 'job_status' => 'succeeded', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => null, 'completed_at' => '2026-07-22 09:30:00' ],
    [ 'id' => '100', 'job_type' => 'calendar_zoom', 'job_order' => '2', 'job_status' => 'cancelled', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => 'superseded', 'completed_at' => '2026-07-22 09:50:00' ],
    [ 'id' => '101', 'job_type' => 'library_stage', 'job_order' => '3', 'job_status' => 'cancelled', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => 'superseded', 'completed_at' => '2026-07-22 09:50:00' ],
    [ 'id' => '102', 'job_type' => 'promote', 'job_order' => '4', 'job_status' => 'cancelled', 'attempts' => '6', 'next_attempt_at' => null, 'last_error' => 'superseded', 'completed_at' => '2026-07-22 09:50:00' ],
    [ 'id' => '103', 'job_type' => 'caption_cleanup', 'job_order' => '999', 'job_status' => 'failed', 'attempts' => '2', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
    [ 'id' => '104', 'job_type' => 'caption_sync_deferred', 'job_order' => '1000', 'job_status' => 'failed', 'attempts' => '1', 'next_attempt_at' => null, 'last_error' => 'x', 'completed_at' => null ],
];
$GLOBALS['wpdb'] = $db;
$result = $service->request_publication( 63, 94, 7 );
recovery_assert( is_wp_error( $result ), 'superseded race was claimed as recovery_wait' );
recovery_assert( 'sync_job_not_retryable' === $result->get_error_code(), 'superseded race did not return the original retry conflict' );
recovery_assert( [] === $db->updates, 'superseded race duplicated state writes' );
recovery_assert( [] === $db->scheduled, 'superseded race duplicated transport' );

echo "LMS publication publish recovery test passed.\n";
