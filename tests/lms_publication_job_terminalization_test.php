<?php
/**
 * Exercise failed and superseded publication delivery through the real worker.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );

require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/fixtures/lms-publication-admission-probe.php';

/** Record business effects separately from the SQL-aware connection probe. */
final class IARF_Terminalization_Test_DB {
	use IARF_Publication_Admission_Probe;

	/** Table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/** Connection diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/** Business mutation SQL.
	 *
	 * @var string[]
	 */
	public array $queries = array();
	/** Business row reads.
	 *
	 * @var string[]
	 */
	public array $business_reads = array();
	/** Compare-and-set writes.
	 *
	 * @var array<int,array{table:string,data:array,where:array}>
	 */
	public array $updates = array();
	/** Ordered probe and business events.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $events = array();
	/** Connection-state operations.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $probe_events = array();

	/**
	 * Initialize fixed probe inputs.
	 *
	 * @param array $probe_options Native-shaped state descriptors.
	 */
	public function __construct( array $probe_options = array() ) {
		$this->publication_probe_options = $probe_options;
		$this->transaction_open          = ! empty( $probe_options['transaction_open'] );
	}

	/**
	 * Record one connection-state operation.
	 *
	 * @param string $method Database operation.
	 * @param string $query Probe SQL.
	 * @param mixed  $value Suppression state.
	 * @return void
	 */
	private function record_probe_event( string $method, string $query = '', $value = null ): void {
		$event = array(
			'kind'   => 'probe',
			'method' => $method,
		);
		if ( '' !== $query ) {
			$event['sql'] = $query;
		}
		if ( 'suppress_errors' === $method ) {
			$event['value'] = $value;
		}
		$this->probe_events[] = $event;
		$this->events[]       = $event;
	}

	/**
	 * Record one business operation.
	 *
	 * @param string $method Database operation.
	 * @param string $query Business SQL.
	 * @return void
	 */
	private function record_business_event( string $method, string $query ): void {
		$this->events[] = array(
			'kind'   => 'business_query',
			'method' => $method,
			'sql'    => $query,
		);
	}

	/**
	 * Substitute scalar and identifier placeholders used by the real worker.
	 *
	 * @param string $query SQL template.
	 * @param mixed  ...$args Bindings.
	 * @return string Prepared SQL.
	 */
	public function prepare( string $query, ...$args ): string {
		foreach ( $args as $arg ) {
			$query = (string) preg_replace_callback(
				'/%[dfsi]/',
				static function ( array $placeholder ) use ( $arg ): string {
					if ( '%d' === $placeholder[0] ) {
						return (string) (int) $arg;
					}
					if ( '%f' === $placeholder[0] ) {
						return (string) (float) $arg;
					}
					if ( '%i' === $placeholder[0] ) {
						return '`' . str_replace( '`', '``', (string) $arg ) . '`';
					}
					return "'" . str_replace( "'", "''", (string) $arg ) . "'";
				},
				$query,
				1
			);
		}
		return $query;
	}

	/**
	 * Forward connection diagnostics or return fixed business preimages.
	 *
	 * @param string $query SQL query.
	 * @param mixed  $output Native result format.
	 * @return object|array|null Fixture row.
	 */
	public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->record_probe_event( 'get_row', $query );
			return $this->publication_probe_call( 'get_row', $query, $output );
		}
		$this->business_reads[] = $query;
		$this->record_business_event( 'get_row', $query );
		if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) ) {
			return (object) array(
				'id'          => 44,
				'course_id'   => 5,
				'revision_id' => 9,
				'job_type'    => 'promote',
				'job_order'   => 1,
				'job_status'  => 'queued',
			);
		}
		if ( false !== strpos( $query, 'iarf_lms_course_revisions' ) ) {
			return (object) array(
				'id'               => 9,
				'course_id'        => 5,
				'content_revision' => 2,
				'revision_state'   => 'failed',
			);
		}
		if ( false !== strpos( $query, 'iarf_lms_courses' ) ) {
			return (object) array(
				'id'                    => 5,
				'content_revision'      => 2,
				'published_revision_id' => 0,
			);
		}
		return null;
	}

	/**
	 * Exercise real state probes and record scoped publication mutations.
	 *
	 * @param string $query SQL query.
	 * @return int|false Native-shaped result.
	 */
	public function query( string $query ) {
		if ( preg_match( '/^(?:SAVEPOINT|RELEASE SAVEPOINT) `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $query ) ) {
			$this->record_probe_event( 'query', $query );
			return $this->publication_probe_call( 'query', $query );
		}
		$this->queries[] = $query;
		$this->record_business_event( 'query', $query );
		if ( false !== strpos( $query, "SET job_status = 'running', lease_token =" ) && array_key_exists( 'claim_result', $this->publication_probe_options ) ) {
			return $this->publication_probe_options['claim_result'];
		}
		return 1;
	}

	/**
	 * Forward autocommit evidence or return the superseded revision state.
	 *
	 * @param string $query SQL query.
	 * @return mixed Fixture scalar.
	 */
	public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			$this->record_probe_event( 'get_var', $query );
			return $this->publication_probe_call( 'get_var', $query );
		}
		$this->queries[] = $query;
		$this->record_business_event( 'get_var', $query );
		return false !== strpos( $query, 'revision_state' ) ? 'superseded' : 1;
	}

	/**
	 * Exercise and record the shared probe suppression protocol.
	 *
	 * @param bool $suppress Requested suppression state.
	 * @return bool Prior state.
	 */
	public function suppress_errors( $suppress = true ): bool {
		$this->record_probe_event( 'suppress_errors', '', (bool) $suppress );
		return $this->publication_probe_call( 'suppress_errors', $suppress );
	}

	/**
	 * Record exact business compare-and-set data and predicates.
	 *
	 * @param string $table Target table.
	 * @param array  $data Supplied fields.
	 * @param array  $where Exact predicates.
	 * @return int Changed-row count.
	 */
	public function update( string $table, array $data, array $where ): int {
		$this->updates[] = array(
			'table' => $table,
			'data'  => $data,
			'where' => $where,
		);
		$this->events[]  = array(
			'kind'  => 'business_update',
			'table' => $table,
		);
		return 1;
	}
}

/**
 * Check the fixed protocol in the terminal.
 *
 * @param bool   $condition Required invariant.
 * @param string $message Failure description.
 * @return void
 */
function terminalization_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS publication terminalization test failed: {$message}\n" );
		exit( 1 );
	}
}

/** The scheduler runs a job without a signed-in user. */
function get_current_user_id(): int {
	return 0;
}

/**
 * Return deterministic time and record the requested format.
 *
 * @param string $type Requested format.
 * @param bool   $gmt Requested timezone.
 * @return string Fixed timestamp.
 */
function current_time( string $type, bool $gmt = false ): string {
	$GLOBALS['terminalization_time_inputs'][] = array( $type, $gmt );
	return '2026-07-27 10:00:00';
}

$GLOBALS['terminalization_unscheduled'] = array();
$GLOBALS['terminalization_scheduled']   = array();
$GLOBALS['terminalization_transport']   = array();

/** Nothing is scheduled before the run, so a refused run stores its own wake-up. */
function wp_next_scheduled( string $hook, array $args = array() ) {
	return false;
}

/**
 * Record unscheduling without external transport.
 *
 * @param string $hook Hook name.
 * @param array  $args Job identity.
 * @return void
 */
function wp_clear_scheduled_hook( string $hook, array $args ): void {
	$GLOBALS['terminalization_unscheduled'][] = compact( 'hook', 'args' );
	$GLOBALS['terminalization_transport'][]   = array(
		'kind' => 'clear',
		'hook' => $hook,
		'args' => $args,
	);
}

/**
 * Record scheduling without external transport.
 *
 * @param int    $timestamp Due time.
 * @param string $hook Hook name.
 * @param array  $args Job identity.
 * @param bool   $wp_error Native error-result flag.
 * @return bool Fixed transport admission.
 */
function wp_schedule_single_event( $timestamp, string $hook, array $args = array(), bool $wp_error = false ): bool {
	$GLOBALS['terminalization_scheduled'][] = array(
		'timestamp' => $timestamp,
		'hook'      => $hook,
		'args'      => $args,
		'wp_error'  => $wp_error,
	);
	$GLOBALS['terminalization_transport'][] = array(
		'kind'      => 'schedule',
		'timestamp' => $timestamp,
		'hook'      => $hook,
		'args'      => $args,
	);
	return true;
}

$GLOBALS['wpdb'] = new IARF_Terminalization_Test_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$service = new IARF_LMS_Publication_Service();
$service->process_job( 44 );

$claim  = $GLOBALS['wpdb']->queries[0] ?? '';
$single = $GLOBALS['wpdb']->queries[1] ?? '';
terminalization_assert( false !== strpos( $claim, "SET job_status = 'running', lease_token =" ), 'stale delivery was not fenced before terminalization' );
$claim_event_index       = null;
$probe_seen_before_claim = false;
foreach ( $GLOBALS['wpdb']->events as $event_index => $event ) {
	if ( 'business_query' === ( $event['kind'] ?? '' ) && 'query' === ( $event['method'] ?? '' ) && false !== strpos( $event['sql'] ?? '', "SET job_status = 'running', lease_token =" ) ) {
		$claim_event_index = $event_index;
		break;
	}
	if ( 'probe' === ( $event['kind'] ?? '' ) ) {
		$probe_seen_before_claim = true;
	}
}
terminalization_assert( null !== $claim_event_index && $probe_seen_before_claim, 'the production idle guard was not exercised before the job claim' );
terminalization_assert( 'SELECT @@session.autocommit' === ( $GLOBALS['wpdb']->probe_events[0]['sql'] ?? '' ), 'the production idle guard did not inspect autocommit first' );
terminalization_assert( false !== strpos( $single, "SET job_status = 'cancelled'" ), 'a delivery for a failed revision was not cancelled' );
terminalization_assert( false !== strpos( $single, 'WHERE id = 44' ), 'the stale-delivery update is not scoped to the exact job' );
terminalization_assert( false !== strpos( $single, 'lease_token =' ) && false !== strpos( $single, "job_status = 'running'" ), 'terminal write is not compare-and-set against the active lease' );
terminalization_assert( false !== strpos( $single, 'next_attempt_at = NULL' ) && false !== strpos( $single, 'completed_at = COALESCE' ), 'cancelled delivery remains schedulable or has no terminal timestamp' );

$method = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'cancel_runnable_revision_jobs' );
$method->invoke( $service, 9, 'candidate failed' );
$later = $GLOBALS['wpdb']->queries[2] ?? '';
terminalization_assert( false !== strpos( $later, 'WHERE revision_id = 9' ), 'candidate cleanup is not revision-scoped' );
terminalization_assert( false !== strpos( $later, "job_status IN ('queued','failed')" ), 'candidate cleanup does not target later runnable jobs' );
terminalization_assert( false === strpos( $later, "job_status IN ('queued','failed','succeeded')" ), 'candidate cleanup can overwrite succeeded audit history' );

$running   = new ReflectionMethod( IARF_LMS_Publication_Service::class, 'terminalize_superseded_running_job' );
$cancelled = $running->invoke( $service, 9, 44, 'lease-token', 125 );
terminalization_assert( true === $cancelled, 'a worker that finished after supersession was allowed to recreate a retry' );
$running_update = $GLOBALS['wpdb']->updates[0] ?? array();
terminalization_assert( 'cancelled' === ( $running_update['data']['job_status'] ?? '' ), 'superseded running work did not converge to cancelled' );
terminalization_assert( array_key_exists( 'next_attempt_at', $running_update['data'] ?? array() ) && null === $running_update['data']['next_attempt_at'], 'superseded running work retained a retry time' );
terminalization_assert(
	array(
		'id'          => 44,
		'lease_token' => 'lease-token',
		'job_status'  => 'running',
	) === ( $running_update['where'] ?? array() ),
	'superseded running work lacks a lease compare-and-set'
);
terminalization_assert(
	array(
		array(
			'hook' => IARF_LMS_Publication_Service::ACTION_HOOK,
			'args' => array( 'job_id' => 44 ),
		),
	) === $GLOBALS['terminalization_unscheduled'],
	'superseded running work left a transport retry scheduled'
);

$source     = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$fail_start = strpos( $source, 'private function fail_revision' );
$fail_end   = strpos( $source, 'private function cancel_stale_revision', $fail_start );
$fail_body  = false === $fail_start || false === $fail_end ? '' : substr( $source, $fail_start, $fail_end - $fail_start );
terminalization_assert( false !== strpos( $fail_body, 'cancel_runnable_revision_jobs' ), 'dead-lettering a required job does not cancel later runnable work' );

/**
 * Reset the disposable connection and dispatch through the actual worker.
 *
 * @param array $probe_options State and claim descriptors.
 * @return IARF_Terminalization_Test_DB Observed database.
 */
function terminalization_process_fixture( array $probe_options ): IARF_Terminalization_Test_DB {
	$db                            = $GLOBALS['wpdb'];
	$db->publication_probe_options = $probe_options;
	$db->transaction_open          = ! empty( $probe_options['transaction_open'] );
	$db->last_error                = '';
	foreach ( array( 'queries', 'business_reads', 'updates', 'events', 'probe_events' ) as $field ) {
		$db->{$field} = array();
	}
	$GLOBALS['terminalization_unscheduled'] = array();
	$GLOBALS['terminalization_scheduled']   = array();
	$GLOBALS['terminalization_transport']   = array();
	$service                                = new IARF_LMS_Publication_Service();
	$service->process_job( 44 );
	return $GLOBALS['wpdb'];
}

/**
 * Prove connection refusal happens before business effects, and that the run stores one wake-up for its job.
 *
 * @param IARF_Terminalization_Test_DB $db Observed database.
 * @param string                       $scenario Case description.
 * @return void
 */
function terminalization_assert_wake_up_only( IARF_Terminalization_Test_DB $db, string $scenario ): void {
	terminalization_assert( array() === $db->queries && array() === $db->business_reads && array() === $db->updates, $scenario . ' touched publication business data' );
	$transport = $GLOBALS['terminalization_transport'];
	terminalization_assert(
		1 === count( $transport ) && 'schedule' === ( $transport[0]['kind'] ?? '' ) && IARF_LMS_Publication_Service::ACTION_HOOK === ( $transport[0]['hook'] ?? '' ) && array( 'job_id' => 44 ) === ( $transport[0]['args'] ?? null ) && abs( (int) ( $transport[0]['timestamp'] ?? 0 ) - ( time() + 60 ) ) <= 2,
		$scenario . ' did not store exactly one wake-up for this job a minute later'
	);
}

$active = terminalization_process_fixture( array( 'transaction_open' => true ) );
terminalization_assert_wake_up_only( $active, 'active connection refusal' );
terminalization_assert( true === $active->transaction_open, 'active connection refusal changed the caller transaction state' );
terminalization_assert(
	in_array(
		'SAVEPOINT',
		array_map(
			static function ( array $event ): string {
				$operation = strtok( $event['sql'] ?? '', ' ' );
				return false === $operation ? '' : $operation;
			},
			$active->probe_events
		),
		true
	),
	'active connection refusal did not exercise the savepoint probe'
);

$unknown = terminalization_process_fixture( array( 'autocommit' => 0 ) );
terminalization_assert_wake_up_only( $unknown, 'unknown connection-state refusal' );
terminalization_assert( 'SELECT @@session.autocommit' === ( $unknown->probe_events[0]['sql'] ?? '' ), 'unknown-state refusal did not use the configured autocommit probe' );

$failed_claim     = terminalization_process_fixture( array( 'claim_result' => 0 ) );
$failed_claim_sql = $failed_claim->queries[0] ?? '';
terminalization_assert( false !== strpos( $failed_claim_sql, "SET job_status = 'running', lease_token =" ), 'failed-claim case did not attempt the active-lease claim' );
terminalization_assert( false === strpos( implode( "\n", $failed_claim->queries ), "SET job_status = 'cancelled'" ), 'a zero-row claim was followed by cancellation' );
terminalization_assert( array() === $failed_claim->updates, 'a zero-row claim performed a business update' );
terminalization_assert( array() === $GLOBALS['terminalization_transport'], 'a zero-row claim touched scheduled transport' );

echo "LMS publication job terminalization test passed.\n";
