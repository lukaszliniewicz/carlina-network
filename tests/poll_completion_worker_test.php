<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( mixed $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ?? '' ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function add_action( mixed ...$args ): void {}

$GLOBALS['poll_completion_worker_scheduled'] = [];
function wp_next_scheduled( string $hook, array $args = [] ): false { return false; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
    $GLOBALS['poll_completion_worker_scheduled'][] = compact( 'timestamp', 'hook', 'args' );
    return true;
}

final class IARF_Meetings_Service {
    public static array $results = [];
    public static array $calls = [];

    public function process_scheduled_poll_completion_effect( $meeting_id, $effect, array $intent, $lease_guard = null ): mixed {
        self::$calls[] = compact( 'meeting_id', 'effect', 'intent' );
        if ( is_callable( $lease_guard ) && ! $lease_guard() ) return new WP_Error( 'completion_lease_lost', 'Lost lease.' );
        return self::$results[ $effect ] ?? [ 'status' => 'complete' ];
    }
}

final class Poll_Completion_Worker_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public ?array $next_dependency_fault = null;
    /** @var array<int,object> */
    public array $jobs = [];

    public function prepare( string $query, mixed ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback('/%[dfs]/', static function( array $match ) use ( $arg ): string {
                return '%d' === $match[0] ? (string) (int) $arg : "'" . str_replace( "'", "''", (string) $arg ) . "'";
            }, $query, 1 );
        }
        return $query;
    }

    public function get_row( string $query ): ?object {
        if ( preg_match( '/WHERE id = (\d+)/', $query, $match ) ) {
            $id = (int) $match[1];
            return isset( $this->jobs[ $id ] ) ? clone $this->jobs[ $id ] : null;
        }
        return null;
    }

    public function get_results( string $query ): mixed {
        $this->last_error = '';
        if ( str_contains( $query, 'WHERE call_identity = ' ) ) {
            if ( null !== $this->next_dependency_fault ) {
                $fault = $this->next_dependency_fault;
                $this->next_dependency_fault = null;
                $this->last_error = (string) ( $fault['error'] ?? '' );
                if ( ! empty( $fault['throw'] ) ) throw new RuntimeException( 'private prerequisite driver exception' );
                return $fault['result'] ?? null;
            }
            preg_match( "/WHERE call_identity = '([^']*)'/", $query, $match );
            return array_values( array_filter( $this->jobs, static fn( object $job ): bool => $job->call_identity === ( $match[1] ?? '' ) ) );
        }
        return [];
    }
    public function get_var( string $query ): int { return 1; }

    public function query( string $query ): int {
        if ( str_contains( $query, "SET state = 'running'") && preg_match( '/WHERE id = (\d+)/', $query, $id_match ) ) {
            $id = (int) $id_match[1];
            $job = $this->jobs[ $id ] ?? null;
            if ( ! $job || ! in_array( $job->state, [ 'queued', 'retryable' ], true ) ) return 0;
            preg_match( "/lease_token = '([a-f0-9]+)'/", $query, $lease_match );
            $job->state = 'running';
            $job->lease_token = $lease_match[1] ?? '';
            $job->attempts++;
            return 1;
        }
        if ( str_contains( $query, 'SET locked_at = UTC_TIMESTAMP()' ) ) return 1;
        return 1;
    }

    public function update( string $table, array $data, array $where ): int {
        $job = $this->jobs[ (int) ( $where['id'] ?? 0 ) ] ?? null;
        if ( ! $job ) return 0;
        foreach ( [ 'state', 'lease_token' ] as $key ) {
            if ( array_key_exists( $key, $where ) && $job->{$key} !== $where[ $key ] ) return 0;
        }
        foreach ( $data as $key => $value ) $job->{$key} = $value;
        return 1;
    }
}

function poll_completion_worker_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Poll completion worker test failed: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['poll_completion_worker_checks'] = ( $GLOBALS['poll_completion_worker_checks'] ?? 0 ) + 1;
}

$db = new Poll_Completion_Worker_Test_DB();
$db->jobs[ 100 ] = (object) [
    'id' => 100, 'poll_id' => 7, 'meeting_id' => 41, 'call_identity' => 'call-a', 'effect' => 'zoom',
    'requested' => 1,
    'intent' => json_encode( [ 'effect_identity' => str_repeat( 'a', 64 ) ] ),
    'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
];
$db->jobs[ 101 ] = (object) [
    'id' => 101, 'poll_id' => 7, 'meeting_id' => 41, 'call_identity' => 'call-a', 'effect' => 'activity',
    'requested' => 1,
    'intent' => json_encode( [ 'effect_identity' => str_repeat( 'b', 64 ) ] ),
    'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
];
$GLOBALS['wpdb'] = $db;
$poll_completion_worker_source = getenv( 'IARF_POLL_COMPLETION_SOURCE_PATH' );
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once $poll_completion_worker_source ?: dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-poll-completion-outbox.php';

IARF_Meetings_Service::$results = [
    'zoom' => [ 'status' => 'complete' ],
    'activity' => new WP_Error( 'provider_timeout', 'Temporary provider timeout.', [ 'retryable' => true ] ),
];
IARF_Poll_Completion_Outbox::process_scheduled_effect( 100 );
poll_completion_worker_assert(
    'succeeded' === $db->jobs[100]->state && 1 === $db->jobs[100]->attempts,
    'a successful effect must terminalize independently after its fenced provider call'
);
IARF_Poll_Completion_Outbox::process_scheduled_effect( 100 );
poll_completion_worker_assert(
    1 === count( array_filter( IARF_Meetings_Service::$calls, static fn( array $call ): bool => $call['effect'] === 'zoom' ) ),
    'a succeeded effect must never invoke its provider a second time'
);

IARF_Poll_Completion_Outbox::process_scheduled_effect( 101 );
poll_completion_worker_assert(
    'retryable' === $db->jobs[101]->state
        && 1 === $db->jobs[101]->attempts
        && ! empty( $GLOBALS['poll_completion_worker_scheduled'] ),
    'a transient failure must leave the successful sibling intact and schedule bounded retry work'
);

$db->jobs[101]->state = 'queued';
$db->jobs[101]->attempts = 5;
$db->jobs[101]->lease_token = '';
IARF_Poll_Completion_Outbox::process_scheduled_effect( 101 );
poll_completion_worker_assert(
    'dead_letter' === $db->jobs[101]->state && 6 === $db->jobs[101]->attempts,
    'a sixth failed provider attempt must terminalize as dead-letter after the five defined delays'
);

$db->jobs[102] = (object) [
    'id' => 102, 'poll_id' => 7, 'meeting_id' => 41, 'call_identity' => 'call-a', 'effect' => 'notification',
    'requested' => 1, 'intent' => json_encode( [ 'effect_identity' => str_repeat( 'c', 64 ) ] ),
    'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
];
IARF_Poll_Completion_Outbox::process_scheduled_effect( 102 );
poll_completion_worker_assert(
    'dead_letter' === $db->jobs[102]->state
        && 0 === $db->jobs[102]->attempts
        && 0 === count( array_filter( IARF_Meetings_Service::$calls, static fn( array $call ): bool => $call['effect'] === 'notification' ) ),
    'a notification must not publish incomplete occurrence details after a required activity or Zoom effect failed'
);

$db->jobs[103] = (object) [
    'id' => 103, 'poll_id' => 7, 'meeting_id' => 41, 'call_identity' => 'call-a', 'effect' => 'calendar',
    'requested' => 1,
    'intent' => json_encode( [ 'effect_identity' => str_repeat( 'd', 64 ), 'calendar' => [ 'share_zoom' => false ] ] ),
    'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
];
IARF_Poll_Completion_Outbox::process_scheduled_effect( 103 );
poll_completion_worker_assert(
    'succeeded' === $db->jobs[103]->state,
    'an independent calendar publication must proceed when it does not require the failed Zoom or activity effects'
);

$reflection = new ReflectionClass( IARF_Poll_Completion_Outbox::class );
$finish = $reflection->getMethod( 'finish' );
$finish->setAccessible( true );
poll_completion_worker_assert(
    false === $finish->invoke( null, 100, 'stale-fence', [ 'state' => 'succeeded' ] ),
    'a stale lease token must not write a completion outcome after another worker owns or finished it'
);

// Dependency SQL failures use the same fenced retry path and never dispatch an effect.
$dependency_faults = [
    [ 'result' => null, 'error' => 'private prerequisite SQL diagnostics' ],
    [ 'result' => false, 'error' => '' ],
    [ 'result' => [], 'error' => 'private prerequisite SQL diagnostics' ],
    [ 'result' => 'malformed', 'error' => '' ],
    [ 'throw' => true ],
];
$dependency_case_id = 200;
foreach ( [ 'calendar', 'notification' ] as $effect ) {
    foreach ( $dependency_faults as $fault ) {
        $job_id = $dependency_case_id++;
        $db->jobs[$job_id] = (object) [
            'id' => $job_id, 'poll_id' => 7, 'meeting_id' => 41,
            'call_identity' => 'dependency-' . $job_id, 'effect' => $effect,
            'requested' => 1, 'intent' => json_encode( [ 'calendar' => [ 'share_zoom' => true ] ] ),
            'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
        ];
        $db->next_dependency_fault = $fault;
        $calls_before = count( IARF_Meetings_Service::$calls );
        $scheduled_before = count( $GLOBALS['poll_completion_worker_scheduled'] );
        IARF_Poll_Completion_Outbox::process_scheduled_effect( $job_id );
        $failed = $db->jobs[$job_id];
        if ( $job_id === 200 && in_array( '--report-dependency-case', $argv, true ) ) {
            echo json_encode( [ 'dependency_fault_case' => $job_id, 'state' => $failed->state, 'new_effect_calls' => count( IARF_Meetings_Service::$calls ) - $calls_before ] ) . "\n";
        }
        poll_completion_worker_assert( $failed->state === 'retryable' && $failed->attempts === 1, 'dependency read failures retain retryable work rather than completing the effect' );
        poll_completion_worker_assert( $failed->last_error_code === 'completion_dependency_read_failed' && $failed->last_error === 'Could not load meeting follow-up prerequisites.', 'dependency SQL diagnostics and thrown messages remain private' );
        poll_completion_worker_assert( count( IARF_Meetings_Service::$calls ) === $calls_before, 'failed dependency reads dispatch no meeting/provider effect' );
        poll_completion_worker_assert( count( $GLOBALS['poll_completion_worker_scheduled'] ) === $scheduled_before + 1 && ! empty( $failed->next_attempt_at ) && $failed->lease_token === null, 'dependency read failure schedules one retry and releases its lease' );
        poll_completion_worker_assert( $db->jobs[100]->state === 'succeeded', 'dependency failure preserves successful sibling work' );

        // This isolated case has no requested prerequisite rows. Once its read
        // recovers, a genuine empty result is ready rather than another failure.
        $failed->next_attempt_at = gmdate( 'Y-m-d H:i:s', time() - 1 );
        $db->next_dependency_fault = [ 'result' => [], 'error' => '' ];
        IARF_Poll_Completion_Outbox::process_scheduled_effect( $job_id );
        poll_completion_worker_assert( $failed->state === 'succeeded' && $failed->attempts === 2 && count( IARF_Meetings_Service::$calls ) === $calls_before + 1, 'the same dependency job recovers on its second attempt and dispatches once' );
        IARF_Poll_Completion_Outbox::process_scheduled_effect( $job_id );
        poll_completion_worker_assert( count( IARF_Meetings_Service::$calls ) === $calls_before + 1, 'completed dependency recovery never dispatches the effect again' );
    }

    // Keep waiting/terminal prerequisite outcomes distinct from a read fault.
    foreach ( [ 'queued', 'dead_letter' ] as $prerequisite_state ) {
        $job_id = $dependency_case_id++;
        $identity = 'prerequisite-' . $job_id;
        $db->jobs[$job_id] = (object) [
            'id' => $job_id, 'poll_id' => 7, 'meeting_id' => 41, 'call_identity' => $identity,
            'effect' => $effect, 'requested' => 1,
            'intent' => json_encode( [ 'calendar' => [ 'share_zoom' => true ] ] ),
            'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
        ];
        $db->jobs[$job_id + 1000] = (object) [
            'id' => $job_id + 1000, 'call_identity' => $identity,
            'effect' => 'zoom', 'requested' => 1, 'state' => $prerequisite_state,
        ];
        $calls_before = count( IARF_Meetings_Service::$calls );
        IARF_Poll_Completion_Outbox::process_scheduled_effect( $job_id );
        poll_completion_worker_assert( $db->jobs[$job_id]->state === ( $prerequisite_state === 'queued' ? 'queued' : 'dead_letter' ) && $db->jobs[$job_id]->attempts === 0, 'waiting and failed prerequisites preserve the original budget and state semantics' );
        poll_completion_worker_assert( count( IARF_Meetings_Service::$calls ) === $calls_before, 'unsettled or failed prerequisites never dispatch their dependent effect' );
    }
}

$db->jobs[299] = (object) [
    'id' => 299, 'poll_id' => 7, 'meeting_id' => 41, 'call_identity' => 'dependency-budget',
    'effect' => 'calendar', 'requested' => 1,
    'intent' => json_encode( [ 'calendar' => [ 'share_zoom' => true ] ] ),
    'state' => 'queued', 'attempts' => 5, 'lease_token' => '',
];
$db->next_dependency_fault = [ 'result' => null, 'error' => 'private prerequisite SQL diagnostics' ];
$calls_before = count( IARF_Meetings_Service::$calls );
$scheduled_before = count( $GLOBALS['poll_completion_worker_scheduled'] );
IARF_Poll_Completion_Outbox::process_scheduled_effect( 299 );
poll_completion_worker_assert( $db->jobs[299]->state === 'dead_letter' && $db->jobs[299]->attempts === 6 && $db->jobs[299]->last_error_code === 'completion_dependency_read_failed', 'exhausted dependency-read retries retain the existing five-delay budget' );
poll_completion_worker_assert( count( IARF_Meetings_Service::$calls ) === $calls_before && count( $GLOBALS['poll_completion_worker_scheduled'] ) === $scheduled_before, 'exhausted dependency-read retries perform no effect or additional retry scheduling' );

echo "Poll completion worker test passed.\n";
echo json_encode( [ 'assertions' => $GLOBALS['poll_completion_worker_checks'], 'dependency_fault_cases' => count( $dependency_faults ) * 2 + 1, 'prerequisite_state_controls' => 4, 'healthy_empty_recoveries' => 10, 'retry_budget_controls' => 1 ] ) . "\n";
