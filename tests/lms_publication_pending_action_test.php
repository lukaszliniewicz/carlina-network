<?php
declare( strict_types = 1 );

/*
 * One pending Action Scheduler action per job, found by its own hook, group and arguments, for the publication,
 * zoom cleanup, poll outbox and meeting creation schedulers. The fake store follows the vendored Action Scheduler
 * 4.2.0 rules that matter here: the unique key covers hook, arguments and group, a running action keeps its key,
 * unscheduling cancels pending actions only, and an async action has no date. Each running action is created by
 * the service under test and then marked running, as Action Scheduler does when it claims an action.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'OBJECT' ) ) { define( 'OBJECT', 'OBJECT' ); }
if ( ! defined( 'ARRAY_A' ) ) { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! class_exists( 'WP_Error' ) ) { class WP_Error {} }
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; } }
if ( ! function_exists( '__' ) ) { function __( string $text, $domain = null ): string { return $text; } }
if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id(): int { return 0; } }
if ( ! function_exists( 'absint' ) ) { function absint( $maybeint ): int { return abs( (int) $maybeint ); } }
if ( ! function_exists( 'wp_generate_uuid4' ) ) { function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000001'; } }
if ( ! function_exists( 'current_time' ) ) { function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); } }

$GLOBALS['pa'] = [ 'rows' => [], 'next' => 1, 'fallback' => 0 ];

final class IARF_Personal_Meetings_Migration {
    public static function schema_ready(): bool { return true; }
    public static function tables(): array { return [ 'zoom_cleanup' => 'wp_iarf_personal_meeting_zoom_cleanup' ]; }
}

final class PaTestSchedule {
    public function __construct( private array $row ) {}

    public function get_date(): ?DateTime {
        return $this->row['dated'] ? new DateTime( '@' . $this->row['when'] ) : null;
    }
}

final class PaTestAction {
    public function __construct( private array $row ) {}

    public function get_schedule(): PaTestSchedule {
        return new PaTestSchedule( $this->row );
    }
}

/** Ends a run at its lease claim, so a test can see that the job got that far without running the publication work. */
final class PaTestStop extends RuntimeException {}

final class PaTestWpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public bool $suppressed = false;
    public bool $transaction_open = false;
    public int $claims = 0;
    public bool $stop_at_claim = false;

    public function __construct( private array $rows = [] ) {}

    /** Keeps the table name in the query text so the fake can answer by table. */
    public function prepare( string $query, ...$args ): string {
        return $query . ' | ' . implode( ',', array_map( 'strval', $args ) );
    }

    public function suppress_errors( bool $suppress = true ): bool {
        $previous = $this->suppressed;
        $this->suppressed = $suppress;
        return $previous;
    }

    /** Named locks are granted; the idle-connection probe sees autocommit on and no savepoint to release. */
    public function get_var( string $query ) {
        if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) return 1;
        return str_contains( $query, '@@session.autocommit' ) ? 1 : 0;
    }

    public function get_row( string $query, $output = null ) {
        if ( str_starts_with( $query, 'SHOW ERRORS' ) ) return [ 'Code' => 1305 ];
        if ( str_contains( $query, 'iarf_personal_meeting_zoom_cleanup' ) ) return $this->rows['zoom'] ?? null;
        if ( str_contains( $query, 'iarf_lms_sync_jobs' ) ) return $this->rows['job'] ?? null;
        if ( str_contains( $query, 'iarf_lms_course_revisions' ) ) return (object) [ 'id' => 1, 'revision_state' => 'candidate', 'content_revision' => 1 ];
        if ( str_contains( $query, 'iarf_lms_courses' ) ) return (object) [ 'id' => 1, 'content_revision' => 1 ];
        return null;
    }

    /** A claim that is refused: the zoom worker stops before any provider work. */
    public function update( string $table, array $data, array $where, $format = null, $where_format = null ): int {
        return 0;
    }

    public function get_results( string $query ): array {
        return [];
    }

    public function query( string $query ) {
        $this->last_error = '';
        if ( str_starts_with( $query, 'RELEASE SAVEPOINT' ) ) {
            // The savepoint survives only inside an open transaction, so its release succeeds there alone.
            if ( $this->transaction_open ) return 0;
            $this->last_error = 'SAVEPOINT does not exist';
            return false;
        }
        if ( str_contains( $query, "job_status = 'running', lease_token" ) ) {
            $this->claims++;
            if ( $this->stop_at_claim ) throw new PaTestStop( 'claimed' );
        }
        return 0;
    }
}

function pa_key( string $hook, array $args, string $group ): string {
    return 'v1:' . hash( 'sha256', json_encode( [ 'hook' => $hook, 'args' => $args, 'group' => $group ] ) );
}

function pa_insert( int $when, string $hook, array $args, string $group, bool $unique, bool $dated ): int {
    $key = $unique ? pa_key( $hook, $args, $group ) : null;
    if ( null !== $key ) {
        foreach ( $GLOBALS['pa']['rows'] as $row ) {
            // A pending or running row keeps its unique key; a duplicate insert is a no-op that returns no ID.
            if ( $row['unique_key'] === $key && in_array( $row['status'], [ 'pending', 'running' ], true ) ) return 0;
        }
    }
    $id = $GLOBALS['pa']['next']++;
    $GLOBALS['pa']['rows'][ $id ] = [
        'id' => $id, 'hook' => $hook, 'args' => $args, 'group' => $group,
        'when' => $when, 'dated' => $dated, 'status' => 'pending', 'unique_key' => $key,
    ];
    return $id;
}

function pa_matches( array $row, ?string $hook, ?array $args, string $group ): bool {
    if ( null !== $hook && $row['hook'] !== $hook ) return false;
    if ( '' !== $group && $row['group'] !== $group ) return false;
    if ( null !== $args && json_encode( $row['args'] ) !== json_encode( $args ) ) return false;
    return true;
}

function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '', $unique = false, $priority = 10 ) {
    return pa_insert( (int) $timestamp, (string) $hook, (array) $args, (string) $group, (bool) $unique, true );
}

function as_enqueue_async_action( $hook, $args = [], $group = '', $unique = false, $priority = 10 ) {
    return pa_insert( 0, (string) $hook, (array) $args, (string) $group, (bool) $unique, false );
}

function as_has_scheduled_action( $hook, $args = null, $group = '' ): bool {
    foreach ( $GLOBALS['pa']['rows'] as $row ) {
        if ( in_array( $row['status'], [ 'pending', 'running' ], true ) && pa_matches( $row, $hook, $args, (string) $group ) ) return true;
    }
    return false;
}

function as_get_scheduled_actions( $args = [], $return_format = OBJECT ) {
    $rows = [];
    foreach ( $GLOBALS['pa']['rows'] as $row ) {
        if ( isset( $args['status'] ) && $row['status'] !== $args['status'] ) continue;
        if ( ! pa_matches( $row, $args['hook'] ?? null, $args['args'] ?? null, (string) ( $args['group'] ?? '' ) ) ) continue;
        $rows[] = $row;
    }
    usort( $rows, static fn( array $a, array $b ): int => [ $a['when'], $a['id'] ] <=> [ $b['when'], $b['id'] ] );
    $rows = array_slice( $rows, 0, (int) ( $args['per_page'] ?? 5 ) );
    if ( 'ids' === $return_format ) return array_column( $rows, 'id' );
    $out = [];
    foreach ( $rows as $row ) $out[ $row['id'] ] = new PaTestAction( $row );
    return $out;
}

function as_unschedule_all_actions( $hook, $args = [], $group = '' ): void {
    foreach ( $GLOBALS['pa']['rows'] as $id => $row ) {
        if ( 'pending' !== $row['status'] || ! pa_matches( $row, $hook, empty( $args ) ? null : $args, (string) $group ) ) continue;
        $GLOBALS['pa']['rows'][ $id ]['status'] = 'canceled';
        $GLOBALS['pa']['rows'][ $id ]['unique_key'] = null;
    }
}

function wp_next_scheduled( $hook, $args = [] ) {
    return false;
}

function wp_schedule_single_event( $timestamp, $hook, $args = [], $wp_error = false ) {
    $GLOBALS['pa']['fallback']++;
    return true;
}

/** Marks the pending action for these arguments as claimed, as Action Scheduler does when it runs it. */
function pa_mark_running( string $hook, array $args, string $group ): int {
    foreach ( $GLOBALS['pa']['rows'] as $id => $row ) {
        if ( 'pending' === $row['status'] && pa_matches( $row, $hook, $args, $group ) ) {
            $GLOBALS['pa']['rows'][ $id ]['status'] = 'running';
            return $id;
        }
    }
    throw new RuntimeException( 'No pending action to claim for ' . $hook );
}

/** Seconds from now of each pending action for these arguments, earliest first. */
function pa_pending_offsets( string $hook, array $args, string $group ): array {
    $offsets = [];
    foreach ( as_get_scheduled_actions( [ 'hook' => $hook, 'args' => $args, 'group' => $group, 'status' => 'pending', 'per_page' => 50 ], 'ids' ) as $id ) {
        $offsets[] = $GLOBALS['pa']['rows'][ $id ]['when'] - time();
    }
    return $offsets;
}

function pa_reset(): void {
    $GLOBALS['pa'] = [ 'rows' => [], 'next' => 1, 'fallback' => 0 ];
}

$checks = 0;
$failed = [];
function pa_assert( bool $ok, string $label ): void {
    global $checks, $failed;
    $checks++;
    if ( ! $ok ) $failed[] = $label;
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $inc . 'lms/services/class-publication-service.php';
require $inc . 'services/class-personal-meeting-zoom-cleanup-service.php';
require $inc . 'services/class-poll-completion-outbox.php';
require $inc . 'services/class-meeting-creation-service.php';

$publication = new IARF_LMS_Publication_Service();
$publication_schedule = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'schedule_job' );
$publication_hook = IARF_LMS_Publication_Service::ACTION_HOOK;
$publication_group = IARF_LMS_Publication_Service::ACTION_GROUP;
$job = static fn( int $id ): array => [ 'job_id' => $id ];

// Two courses: the second course is queued while the first one runs.
pa_reset();
$publication_schedule->invoke( $publication, 101, 0, false );
$first = pa_mark_running( $publication_hook, $job( 101 ), $publication_group );
$publication_schedule->invoke( $publication, 102, 0, false );
pa_assert( 1 === count( pa_pending_offsets( $publication_hook, $job( 102 ), $publication_group ) ), 'two courses: the second job is queued while the first runs' );
pa_assert( 'running' === $GLOBALS['pa']['rows'][ $first ]['status'], 'two courses: the first job keeps running' );

// The same course twice: one pending job.
pa_reset();
$publication_schedule->invoke( $publication, 101, 0, false );
$publication_schedule->invoke( $publication, 101, 0, true );
pa_assert( 1 === count( pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group ) ), 'same course twice: one pending job' );

// A running job plans its own retry: the retry is stored at its delay.
pa_reset();
$publication_schedule->invoke( $publication, 101, 0, false );
pa_mark_running( $publication_hook, $job( 101 ), $publication_group );
$publication_schedule->invoke( $publication, 101, 30, true );
$offsets = pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group );
pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 30 ) <= 2, 'a running job plans its own retry: the retry is stored' );

// An earlier request replaces a later pending one.
pa_reset();
$publication_schedule->invoke( $publication, 101, 600, false );
$publication_schedule->invoke( $publication, 101, 30, false );
$offsets = pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group );
pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 30 ) <= 2, 'an earlier request moves the pending job forward' );

// A later request leaves an earlier pending one in place.
pa_reset();
$publication_schedule->invoke( $publication, 101, 30, false );
$publication_schedule->invoke( $publication, 101, 600, false );
$offsets = pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group );
pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 30 ) <= 2, 'a later request leaves the earlier pending job in place' );

// An early wake-up for a job that is not yet due schedules again for its due time.
$due_at = gmdate( 'Y-m-d H:i:s', time() + 600 );
$GLOBALS['wpdb'] = new PaTestWpdb( [
    'job' => (object) [
        'id' => 101, 'job_status' => 'queued', 'job_order' => 1, 'job_type' => 'promote',
        'revision_id' => 1, 'course_id' => 1, 'attempts' => 0, 'next_attempt_at' => $due_at,
    ],
] );
pa_reset();
$publication_schedule->invoke( $publication, 101, 0, false );
pa_mark_running( $publication_hook, $job( 101 ), $publication_group );
$publication->process_job( 101 );
$offsets = pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group );
pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 600 ) <= 2, 'an early wake-up schedules again for the due time' );

// An open course transaction: the job does not run and is scheduled again for a minute later. The deferred caption
// sync is reached only through the same guard, so both job types are checked.
foreach ( [ 'promote', IARF_LMS_Publication_Service::DEFERRED_CAPTION_JOB_TYPE ] as $type ) {
    pa_reset();
    $GLOBALS['wpdb'] = new PaTestWpdb( [
        'job' => (object) [
            'id' => 101, 'job_status' => 'queued', 'job_order' => 1, 'job_type' => $type,
            'revision_id' => 1, 'course_id' => 1, 'attempts' => 0, 'next_attempt_at' => null,
        ],
    ] );
    $GLOBALS['wpdb']->transaction_open = true;
    $publication_schedule->invoke( $publication, 101, 0, false );
    pa_mark_running( $publication_hook, $job( 101 ), $publication_group );
    $publication->process_job( 101 );
    $offsets = pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group );
    pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 60 ) <= 2, "open transaction ({$type}): one pending job for about a minute later" );
    pa_assert( 0 === $GLOBALS['wpdb']->claims, "open transaction ({$type}): the job is not claimed" );
}

// A closed course transaction: the job reaches its lease claim once, where its work starts, and the guard adds no
// pending job. The fake ends the run at the claim, so the publication work itself is not exercised here.
pa_reset();
$GLOBALS['wpdb'] = new PaTestWpdb( [
    'job' => (object) [
        'id' => 101, 'job_status' => 'queued', 'job_order' => 1, 'job_type' => 'promote',
        'revision_id' => 1, 'course_id' => 1, 'attempts' => 0, 'next_attempt_at' => null,
    ],
] );
$GLOBALS['wpdb']->stop_at_claim = true;
$publication_schedule->invoke( $publication, 101, 0, false );
pa_mark_running( $publication_hook, $job( 101 ), $publication_group );
$stopped = false;
try {
    $publication->process_job( 101 );
} catch ( PaTestStop $stop ) {
    $stopped = true;
}
pa_assert( $stopped && 1 === $GLOBALS['wpdb']->claims, 'closed transaction: the job reaches its claim once' );
pa_assert( 0 === count( pa_pending_offsets( $publication_hook, $job( 101 ), $publication_group ) ), 'closed transaction: the guard adds no pending job' );

// Zoom cleanup: a running row stores its own retry; one pending delivery per row.
$zoom = IARF_Personal_Meeting_Zoom_Cleanup_Service::class;
$zoom_schedule = new ReflectionMethod( $zoom, 'schedule' );
$zoom_hook = IARF_Personal_Meeting_Zoom_Cleanup_Service::ACTION_HOOK;
$zoom_group = ( new ReflectionClassConstant( $zoom, 'ACTION_GROUP' ) )->getValue();
pa_reset();
$zoom_schedule->invoke( null, 7, 0 );
pa_mark_running( $zoom_hook, [ 7 ], $zoom_group );
$zoom_schedule->invoke( null, 7, 30 );
$offsets = pa_pending_offsets( $zoom_hook, [ 7 ], $zoom_group );
pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 30 ) <= 2, 'zoom cleanup: a running row stores its own retry' );
pa_reset();
$zoom_schedule->invoke( null, 7, 0 );
$zoom_schedule->invoke( null, 7, 30 );
pa_assert( 1 === count( pa_pending_offsets( $zoom_hook, [ 7 ], $zoom_group ) ), 'zoom cleanup: one pending delivery per row' );

// Zoom cleanup: an early delivery for a row in backoff schedules again for the backoff's due time.
pa_reset();
$GLOBALS['wpdb'] = new PaTestWpdb( [
    'zoom' => (object) [
        'id' => 7, 'state' => 'pending', 'attempts' => 1, 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 600 ),
    ],
] );
$zoom_schedule->invoke( null, 7, 0 );
pa_mark_running( $zoom_hook, [ 7 ], $zoom_group );
IARF_Personal_Meeting_Zoom_Cleanup_Service::process( 7 );
$offsets = pa_pending_offsets( $zoom_hook, [ 7 ], $zoom_group );
pa_assert( 1 === count( $offsets ) && abs( $offsets[0] - 600 ) <= 2, 'zoom cleanup: an early delivery schedules again for the backoff' );

// Poll outbox: a running effect stores its own retry; a forced effect is still stored beside a pending one.
$outbox = IARF_Poll_Completion_Outbox::class;
$outbox_schedule = new ReflectionMethod( $outbox, 'schedule_effect' );
$outbox_hook = IARF_Poll_Completion_Outbox::ACTION_HOOK;
$outbox_group = IARF_Poll_Completion_Outbox::ACTION_GROUP;
pa_reset();
$outbox_schedule->invoke( null, 9, 0, false );
pa_mark_running( $outbox_hook, [ 9 ], $outbox_group );
$outbox_schedule->invoke( null, 9, 30, false );
pa_assert( 1 === count( pa_pending_offsets( $outbox_hook, [ 9 ], $outbox_group ) ), 'poll outbox: a running effect stores its own retry' );
pa_reset();
$outbox_schedule->invoke( null, 9, 600, false );
$outbox_schedule->invoke( null, 9, 0, true );
pa_assert( 2 === count( pa_pending_offsets( $outbox_hook, [ 9 ], $outbox_group ) ), 'poll outbox: a forced effect is stored even when one is pending' );

// Meeting creation: a request made while the operation runs is queued; one pending job per operation.
pa_reset();
IARF_Meeting_Creation_Service::enqueue( 'op-1' );
pa_mark_running( 'iarf_meeting_creation_run', [ 'op-1' ], 'iarf-meetings' );
IARF_Meeting_Creation_Service::enqueue( 'op-1' );
pa_assert( 1 === count( pa_pending_offsets( 'iarf_meeting_creation_run', [ 'op-1' ], 'iarf-meetings' ) ), 'meeting creation: a request made while the operation runs is queued' );
pa_reset();
IARF_Meeting_Creation_Service::enqueue( 'op-2' );
IARF_Meeting_Creation_Service::enqueue( 'op-2' );
pa_assert( 1 === count( pa_pending_offsets( 'iarf_meeting_creation_run', [ 'op-2' ], 'iarf-meetings' ) ), 'meeting creation: one pending job per operation' );

if ( $failed ) {
    foreach ( $failed as $label ) echo 'FAIL ' . $label . PHP_EOL;
    echo count( $failed ) . ' of ' . $checks . ' checks failed' . PHP_EOL;
    exit( 1 );
}
echo $checks . ' checks passed' . PHP_EOL;
