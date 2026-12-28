<?php
/**
 * Stateful contributor enrollment persistence and transaction fault census.
 *
 * @package IARF_Network_Tests
 */

// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO -- Standalone fixture matches existing test names and co-locates its fake and assertions.
declare(strict_types=1);

define( 'IARF_INSTRUCTOR_FIXTURE_LIBRARY_ONLY', true );
if ( in_array( '--absent-probe', $argv, true ) ) {
	define( 'IARF_ENROLLMENT_ABSENT_PROBE', true );
}
/** Whoever is signed in while the course is saved. */
function get_current_user_id(): int {
	return $GLOBALS['enrollment_actor'] ?? 2;
}
/** Keeps what the service asks to have recorded, or refuses to. */
final class IARF_LMS_Learning_Audit_Service {
	/** Recorded events.
	 *
	 * @var array
	 */
	public static array $events = array();
	/** Whether the record can be written.
	 *
	 * @var bool
	 */
	public static bool $works = true;
	/**
	 * Record one event.
	 *
	 * @param mixed ...$event The event's parts.
	 * @return bool
	 */
	public static function record( ...$event ): bool {
		self::$events[] = $event;
		return self::$works;
	}
}
require __DIR__ . '/lms_instructor_projection_test.php';

/** Stateful finite database fake; unknown query shapes throw. */
class IARF_Contributor_Enrollment_DB extends IARF_Instructor_Projection_DB {
	/** Number of transaction state proofs.
	 *
	 * @var int
	 */
	public int $probe_calls = 0;
	/** Required status-only updates.
	 *
	 * @var int
	 */
	public int $enrollment_updates = 0;
	/** Ordered SQL for lock/control acceptance.
	 *
	 * @var array
	 */
	public array $sql = array();

	/**
	 * Read configured transaction proof.
	 *
	 * @return bool|null|string
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function transaction_state() {
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 3 );
		if ( 'IARF_LMS_Contributor_Classification_Admission' === ( $trace[2]['class'] ?? '' ) ) {
			$mode = $this->config['classification_probe'] ?? 'normal';
			if ( 'throw' === $mode ) {
				throw new RuntimeException( 'Fixture classification probe failure.' );
			}
			return 'normal' === $mode ? $this->transaction_open : ( 'idle' === $mode ? false : null );
		}
		if ( ! empty( $this->config['caller_profile_admission'] ) ) {
			return $this->transaction_open;
		}
		++$this->probe_calls;
		$mode = $this->config['probe'][ $this->probe_calls ] ?? 'normal';
		if ( 'throw' === $mode ) {
			throw new RuntimeException( 'Fixture probe failure.' );
		}
		if ( 'unknown' === $mode ) {
			return null;
		}
		if ( 'invalid' === $mode ) {
			return 'active';
		}
		if ( 'ended' === $mode ) {
			$this->query( 'COMMIT', 'caller' );
			return false;
		}
		return $this->transaction_open;
	}

	/**
	 * Read one finite fault mode.
	 *
	 * @param string $key Finite fault key.
	 * @return string
	 */
	private function fault( string $key ): string {
		return (string) ( $this->config[ $key ] ?? '' );
	}

	/**
	 * Inject the configured driver diagnostic.
	 *
	 * @param string $mode Injected fault mode.
	 * @return void
	 */
	private function diagnostic( string $mode ): void {
		if ( 'diagnostic' === $mode ) {
			$this->last_error = 'Fixture enrollment diagnostic.';
		}
	}

	/**
	 * Execute the required course lock shape.
	 *
	 * @param string $query Expected SQL shape.
	 * @return mixed
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function get_var( string $query ) {
		$this->sql[] = $query;
		if ( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='wp_free_library_authors'" === $query ) {
			return parent::get_var( $query );
		}
		if ( str_starts_with( $query, 'SELECT ENGINE FROM information_schema.TABLES' ) ) {
			$result = parent::get_var( $query );
			$table  = $this->engine_tables[ count( $this->engine_tables ) - 1 ];
			$mode   = $this->config['engines'][ $table ] ?? '';
			if ( 'throw' === $mode ) {
				throw new RuntimeException( 'Fixture engine read failure.' );
			}
			if ( 'missing' === $mode ) {
				return null;
			}
			if ( 'non_innodb' === $mode ) {
				return 'MyISAM';
			}
			if ( 'malformed_engine' === $mode ) {
				return array( 'ENGINE' => 'InnoDB' );
			}
			if ( 'read_error' === $mode ) {
				$this->last_error = 'Fixture engine diagnostic.';
				return null;
			}
			if ( 'diagnostic' === $mode ) {
				$this->last_error = 'Fixture engine diagnostic.';
			}
			if ( 'diagnostic_false' === $mode ) {
				$this->last_error = false;
			}
			if ( 'diagnostic_null' === $mode ) {
				$this->last_error = null;
			}
			if ( 'diagnostic_zero' === $mode ) {
				$this->last_error = 0;
			}
			return $result;
		}

		$mode = $this->fault( 'course_lock' );
		if ( 'throw' === $mode ) {
			throw new RuntimeException( 'Fixture lock failure.' );
		}
		$result = parent::get_var( $query );
		$this->diagnostic( $mode );
		if ( 'missing' === $mode ) {
			return null;
		}
		if ( 'mismatch' === $mode ) {
			return 8;
		}
		if ( 'malformed' === $mode ) {
			return '7junk';
		}
		return $result;
	}

	/**
	 * Execute enrollment current reads with finite injected faults.
	 *
	 * @param string $query Expected SQL shape.
	 * @param mixed  $output wpdb output format.
	 * @return mixed
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function get_row( string $query, $output = null ) {
		$this->sql[] = $query;
		if ( ! str_contains( str_replace( '`', '', $query ), 'FROM wp_iarf_lms_enrollment WHERE' ) ) {
			return parent::get_row( $query, $output );
		}
		if ( ! preg_match( '/course_id = 7 AND user_id = 44 LIMIT 1(?: FOR UPDATE)?$/', trim( $query ) ) ) {
			throw new RuntimeException( 'Fixture enrollment lookup unsupported.' );
		}
		if ( count( $this->sql ) > 100 ) {
			throw new RuntimeException( 'Fixture query budget exceeded.' );
		}
		$this->last_error = '';
		++$this->enrollment_reads;
		if ( str_contains( $query, 'FOR UPDATE' ) ) {
			++$this->enrollment_required_reads;
		}
		$mode = $this->fault( 'read' . $this->enrollment_reads );
		if ( 'throw' === $mode ) {
			throw new RuntimeException( 'Fixture enrollment read failure.' );
		}
		$this->diagnostic( $mode );
		if ( 'false' === $mode ) {
			return false;
		}
		if ( 'missing' === $mode ) {
			return null;
		}
		if ( 'scalar' === $mode ) {
			return 'bad row';
		}
		$row = $this->enrollment[44] ?? null;
		if ( is_array( $row ) ) {
			if ( 'missing_key' === $mode ) {
				unset( $row['progress'] );
			}
			if ( 'bad_id' === $mode ) {
				$row['id'] = '701junk';
			}
			if ( 'float_id' === $mode ) {
				$row['id'] = 701.0;
			}
			if ( 'zero_id' === $mode ) {
				$row['id'] = 0;
			}
			if ( 'wrong_user' === $mode ) {
				$row['user_id'] = 45;
			}
			if ( 'wrong_course' === $mode ) {
				$row['course_id'] = 8;
			}
			if ( 'id_mismatch' === $mode ) {
				$row['id'] = 999;
			}
			if ( 'progress_mismatch' === $mode ) {
				$row['progress'] = 'changed';
			}
			if ( 'date_mismatch' === $mode ) {
				$row['date_enrolled'] = 'changed';
			}
			if ( 'status_mismatch' === $mode ) {
				$row['status'] = 'pending';
			}
			if ( 'bad_status' === $mode ) {
				$row['status'] = 1;
			}
			if ( 'bad_progress' === $mode ) {
				$row['progress'] = array();
			}
			if ( 'bad_date' === $mode ) {
				$row['date_enrolled'] = false;
			}
		}
		return null === $row || ARRAY_A === $output ? $row : (object) $row;
	}

	/**
	 * Execute roster reads with finite sync-stage faults.
	 *
	 * @param string $query Expected SQL shape.
	 * @return mixed
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function get_results( string $query ) {
		$this->sql[] = $query;
		if ( 1 === $this->roster_reads ) {
			if ( 'false' === $this->fault( 'sync_roster' ) ) {
				++$this->roster_reads;
				return false;
			}
			if ( 'diagnostic' === $this->fault( 'sync_roster' ) ) {
				++$this->roster_reads;
				$this->last_error = 'Fixture sync roster failure.';
				return array();
			}
			if ( 'provider_throw' === $this->fault( 'sync_roster' ) ) {
				$this->config['provider_exception'] = true;
			}
		}
		return parent::get_results( $query );
	}

	/**
	 * Apply the exact status-only enrollment update.
	 *
	 * @param string $table Exact table.
	 * @param array  $data Required data.
	 * @param array  $where Exact row selector.
	 * @param mixed  $format Data formats.
	 * @param mixed  $where_format Selector formats.
	 * @return int|false
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
		if ( 'wp_iarf_lms_enrollment' !== $table ) {
			return parent::update( $table, $data, $where, $format, $where_format );
		}
		if ( array( 'status' => 'active' ) !== $data || (int) ( $this->enrollment[44]['id'] ?? 0 ) !== (int) ( $where['id'] ?? 0 ) ) {
			throw new RuntimeException( 'Fixture enrollment update unsupported.' );
		}
		++$this->enrollment_updates;
		$this->sql[]      = 'UPDATE enrollment status ONLY';
		$this->last_error = '';
		$mode             = $this->fault( 'enrollment_update' );
		if ( 'throw' === $mode ) {
			throw new RuntimeException( 'Fixture enrollment update failure.' );
		}
		if ( 'false' === $mode ) {
			return false;
		}
		if ( 'drop' !== $mode ) {
			$this->enrollment[44]['status'] = 'active';
		}
		$this->diagnostic( $mode );
		return in_array( $mode, array( 'drop', 'zero' ), true ) ? 0 : 1;
	}

	/**
	 * Execute fixed transaction controls and the enrollment upsert.
	 *
	 * @param string $query Expected SQL shape.
	 * @param string $actor Control owner.
	 * @return int|false
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function query( string $query, string $actor = 'service' ): int|false {
		$this->sql[] = $query;
		$sql         = strtoupper( trim( preg_replace( '/\s+/', ' ', $query ) ) );
		$command     = str_starts_with( $sql, 'START TRANSACTION' ) ? 'start' : ( str_starts_with( $sql, 'COMMIT' ) ? 'commit' : ( str_starts_with( $sql, 'ROLLBACK' ) ? 'rollback' : '' ) );
		if ( '' !== $command && 'service' === $actor ) {
			$mode = $this->fault( $command );
			if ( in_array( $mode, array( 'false', 'throw', 'drop' ), true ) ) {
				$this->transaction_records[] = array(
					'command' => 'transaction_' . $command,
					'actor'   => $actor,
				);
				$this->last_error            = '';
				if ( 'throw' === $mode ) {
					throw new RuntimeException( 'Fixture control failure.' );
				}
				return 'false' === $mode ? false : 0;
			}
			// Native MySQL accepts an idle ROLLBACK and returns zero.
			if ( 'rollback' === $command && ! $this->transaction_open ) {
				$this->transaction_records[] = array(
					'command' => 'transaction_rollback',
					'actor'   => $actor,
				);
				$this->last_error            = '';
				$result                      = 0;
			} else {
				$result = parent::query( $query, $actor );
			}
			$this->diagnostic( $mode );
			if ( 'throw_after' === $mode ) {
				throw new RuntimeException( 'Fixture control failure after execution.' );
			}
			return 'zero' === $mode ? 0 : $result;
		}
		if ( str_starts_with( str_replace( '`', '', $sql ), 'INSERT INTO WP_IARF_LMS_ENROLLMENT' ) ) {
			if ( ! str_contains( $query, "status = IF(status IN ('completed', 'withdrawn', 'withdrawn_completed'), status, 'active')" ) ) {
				throw new RuntimeException( 'Fixture unique enrollment upsert shape unsupported.' );
			}
			$normalized = trim( preg_replace( '/\s+/', ' ', $query ) );
			if ( ! preg_match( "/VALUES \\(7, 44, 'active', '([^']*)', '([^']*)'\\)/", $normalized, $values ) ) {
				throw new RuntimeException( 'Fixture enrollment upsert values unsupported.' );
			}
			$this->last_error = '';
			++$this->enrollment_inserts;
			$mode = $this->fault( 'enrollment_insert' );
			if ( 'throw' === $mode ) {
				throw new RuntimeException( 'Fixture enrollment insert failure.' );
			}
			if ( 'false' === $mode ) {
				return false;
			}
			if ( 'drop' === $mode ) {
				return 1;
			}
			if ( isset( $this->config['duplicate'] ) ) {
				$this->enrollment[44] = $this->config['duplicate'];
				if ( ! in_array( $this->enrollment[44]['status'], array( 'completed', 'withdrawn', 'withdrawn_completed' ), true ) ) {
					$this->enrollment[44]['status'] = 'active';
				}
				$this->diagnostic( $mode );
				return (int) ( $this->config['duplicate_result'] ?? 2 );
			}
			$this->enrollment[44] = enrollment_row( 'active', $values[1], $values[2] );
			$this->diagnostic( $mode );
			return 1;
		}
		if ( str_starts_with( str_replace( '`', '', $sql ), 'DELETE FROM WP_IARF_LMS_COURSE_CONTRIBUTORS' ) ) {
			$result = parent::query( $query, $actor );
			$mode   = $this->fault( 'contributor_delete' );
			$this->diagnostic( $mode );
			return 'false' === $mode ? false : $result;
		}
		return parent::query( $query, $actor );
	}

	/**
	 * Apply the existing organiser replacement with injected faults.
	 *
	 * @param string $table Exact table.
	 * @param array  $where Exact row selector.
	 * @param mixed  $where_format Selector formats.
	 * @return int|false
	 * @throws RuntimeException For injected failures or unsupported shapes.
	 */
	public function delete( string $table, array $where, $where_format = null ): int|false {
		$result = parent::delete( $table, $where, $where_format );
		$mode   = $this->fault( 'organiser_delete' );
		$this->diagnostic( $mode );
		return 'false' === $mode ? false : $result;
	}
}

/**
 * Build an exact enrollment fixture row.
 *
 * @param string|null $status Stored enrollment status.
 * @param string|null $progress Stored progress.
 * @param string|null $date Stored enrollment date.
 * @return array
 */
function enrollment_row( ?string $status = 'pending', ?string $progress = '[{"lesson":3}]', ?string $date = '2021-06-07 08:09:10' ): array {
	return array(
		'id'            => 701,
		'user_id'       => 44,
		'course_id'     => 7,
		'status'        => $status,
		'progress'      => $progress,
		'date_enrolled' => $date,
	);
}

$GLOBALS['enrollment_assertions'] = 0;
$GLOBALS['enrollment_failures']   = array();
$GLOBALS['enrollment_receipts']   = array();
/**
 * Collect one acceptance assertion.
 *
 * @param bool   $condition Acceptance condition.
 * @param string $label Finite case name.
 * @return void
 */
function enrollment_check( bool $condition, string $label ): void {
	++$GLOBALS['enrollment_assertions'];
	if ( ! $condition ) {
		$GLOBALS['enrollment_failures'][] = $label;
	}
}
/**
 * Capture the entire before/after persisted state for one save.
 *
 * @param string     $label Finite case name.
 * @param array      $config Finite injected faults.
 * @param array|null $existing Initial enrollment row.
 * @param bool       $owned Service owns transaction controls.
 * @param bool       $caller Caller starts an outer transaction.
 * @param array|null $contributors Replacement contributors.
 * @param array|null $organisers Replacement organisers.
 * @return array
 */
function enrollment_run( string $label, array $config = array(), ?array $existing = null, bool $owned = true, bool $caller = false, ?array $contributors = null, ?array $organisers = null ): array {
	$GLOBALS['iarf_instructor_metrics'] = array(
		'formatted_rows'    => 0,
		'get_userdata'      => 0,
		'xprofile'          => 0,
		'avatar'            => 0,
		'cache_clean_calls' => 0,
	);
	$db                                 = new IARF_Contributor_Enrollment_DB( $config );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone fake deliberately supplies the WordPress database global.
	$GLOBALS['wpdb'] = $db;
	if ( null !== $existing ) {
		$db->enrollment[44] = $existing;
	}
	if ( $caller ) {
		$db->query( 'START TRANSACTION', 'caller' );
	}
	$service = new IARF_LMS_Contributor_Service();
	$profiles = null;
	if ( ! $owned && $caller && method_exists( $service, 'admit_course_profiles' ) ) {
		$db->config['caller_profile_admission'] = true;
		$profiles = $service->admit_course_profiles( $contributors ?? array( array( 'library_author_id' => 44 ) ), $organisers );
		$db->config['caller_profile_admission'] = false;
	}
	$before = $db->persisted_state();
	try {
		$result = $service->save_for_course( 7, $contributors ?? array( array( 'library_author_id' => 44 ) ), $organisers, $owned, $profiles );
	} catch ( Throwable $error ) {
		$result = $error;
	}
	$run                                      = array(
		'db'     => $db,
		'before' => $before,
		'result' => $result,
		'cache'  => $GLOBALS['iarf_instructor_metrics']['cache_clean_calls'],
	);
	$GLOBALS['enrollment_receipts'][ $label ] = array(
		'before'        => $before,
		'after'         => $db->persisted_state(),
		'controls'      => $db->transaction_records,
		'engine_tables' => $db->engine_tables,
		'active'        => $db->transaction_open,
		'cache'         => $run['cache'],
		'result'        => is_wp_error( $result ) ? $result->get_error_code() : ( true === $result ? 'true' : get_debug_type( $result ) ),
	);
	return $run;
}
/**
 * Require successful persistence and transaction ownership.
 *
 * @param array  $run Captured run.
 * @param string $label Finite case name.
 * @param bool   $owned Service owns transaction controls.
 * @return void
 */
function enrollment_success( array $run, string $label, bool $owned = true ): void {
	enrollment_check( true === $run['result'], $label . ': success' );
	enrollment_check( $owned !== $run['db']->transaction_open, $label . ': transaction ownership' );
	enrollment_check( 1 === $run['cache'], $label . ': cache once' );
}
/**
 * Require a finite failure and the specified persistence boundary.
 *
 * @param array  $run Captured run.
 * @param string $label Finite case name.
 * @param string $code Expected finite error code.
 * @param bool   $restored Require the exact preimage to be restored.
 * @param bool   $owned Service owns transaction controls.
 * @return void
 */
function enrollment_failure( array $run, string $label, string $code = 'contributors_save_failed', bool $restored = true, bool $owned = true ): void {
	enrollment_check( is_wp_error( $run['result'] ) && $code === $run['result']->get_error_code(), $label . ': finite failure ' . $code );
	if ( is_wp_error( $run['result'] ) ) {
		enrollment_check( ( 'contributors_save_failed' === $code ? 500 : 503 ) === $run['result']->get_error_data()['status'], $label . ': status' );
	}
	enrollment_check( 0 === $run['cache'], $label . ': no cache' );
	if ( $restored ) {
		enrollment_check( $run['before'] === $run['db']->persisted_state(), $label . ': whole persisted state restored' );
	}
	if ( $owned && 'contributors_rollback_failed' !== $code ) {
		enrollment_check( ! $run['db']->transaction_open, $label . ': idle' );
	}
	if ( ! $owned ) {
		enrollment_check( ! array_filter( $run['db']->transaction_records, static fn ( array $row ): bool => 'service' === $row['actor'] ), $label . ': no service controls' );
	}
}

if ( defined( 'IARF_ENROLLMENT_FIXTURE_LIBRARY_ONLY' ) ) {
	return;
}
$legacy_only = in_array( '--legacy-only', $argv, true );
$repair_only = in_array( '--repair-only', $argv, true );
if ( $legacy_only && $repair_only ) {
	throw new RuntimeException( 'Choose one fixture selector.' );
}
if ( defined( 'IARF_ENROLLMENT_ABSENT_PROBE' ) ) {
	$absent = enrollment_run( 'absent probe' );
	enrollment_failure( $absent, 'absent probe', 'contributors_transaction_unavailable' );
	enrollment_check( array() === $absent['db']->transaction_records, 'absent probe has no controls' );
} else {
	if ( ! $repair_only ) {
		$new = enrollment_run( 'new enrollment' );
		enrollment_success( $new, 'new enrollment' );
		enrollment_check( enrollment_row( 'active', '[]', current_time( 'mysql' ) ) === ( $new['db']->enrollment[44] ?? null ), 'new enrollment fields' );
		$recorded = IARF_LMS_Learning_Audit_Service::$events;
		enrollment_check( 1 === count( $recorded ) && array( 'participant_added', 'enrollment', 2 ) === array( $recorded[0][0], $recorded[0][2], $recorded[0][8] ) && $recorded[0][3] > 0, 'somebody named by another person is recorded as added, so their address stays theirs' );
		$GLOBALS['enrollment_actor'] = 44;
		enrollment_success( enrollment_run( 'naming oneself' ), 'naming oneself' );
		enrollment_check( 1 === count( IARF_LMS_Learning_Audit_Service::$events ), 'naming oneself is no addition by somebody else' );
		$GLOBALS['enrollment_actor']            = 2;
		IARF_LMS_Learning_Audit_Service::$works = false;
		$unrecorded                             = enrollment_run( 'addition not recorded' );
		enrollment_check( ! isset( $unrecorded['db']->enrollment[44] ), 'without the record nobody is enrolled' );
		IARF_LMS_Learning_Audit_Service::$works  = true;
		IARF_LMS_Learning_Audit_Service::$events = array();
		foreach ( array( 'active', 'completed', 'pending', 'dropped', 'withdrawn', 'withdrawn_completed' ) as $enrollment_status ) {
			$original = enrollment_row( $enrollment_status );
			$run      = enrollment_run( 'existing ' . $enrollment_status, array(), $original );
			enrollment_success( $run, 'existing ' . $enrollment_status );
			enrollment_check( array() === IARF_LMS_Learning_Audit_Service::$events, 'existing ' . $enrollment_status . ' is not recorded as added' );
			$expected = $original;
			if ( in_array( $enrollment_status, array( 'pending', 'dropped' ), true ) ) {
				$expected['status'] = 'active';
			}
			enrollment_check( $expected === $run['db']->enrollment[44], 'existing ' . $enrollment_status . ' preserves row/progress/date' );
			enrollment_check( 0 === $run['db']->enrollment_inserts, 'existing ' . $enrollment_status . ' never inserts' );
			enrollment_check( ( in_array( $enrollment_status, array( 'pending', 'dropped' ), true ) ? 1 : 0 ) === $run['db']->enrollment_updates, 'existing ' . $enrollment_status . ' required status-only DML count' );
		}
		foreach ( array(
			array( array( 'library_author_id' => 11 ) ),
			array(
				array(
					'library_author_id' => 44,
					'grant_access'      => false,
				),
			),
		) as $index => $rows ) {
			$run = enrollment_run( 'skip ' . $index, array(), null, true, false, $rows );
			enrollment_success( $run, 'skip ' . $index );
			enrollment_check( 0 === $run['db']->enrollment_reads && 0 === $run['db']->enrollment_inserts, 'skip ' . $index . ' no enrollment SQL' );
		}
		$unlinked = enrollment_run(
			'no-user Network skip',
			array(),
			null,
			true,
			false,
			array(
				array(
					'library_author_id' => 45,
					'grant_access'      => true,
				),
			)
		);
		enrollment_success( $unlinked, 'no-user Network skip' );
		enrollment_check( 0 === $unlinked['db']->enrollment_reads && 0 === $unlinked['db']->enrollment_inserts, 'no-user Network identity receives no enrollment SQL' );
		$org = enrollment_run(
			'organiser skip',
			array(),
			null,
			true,
			false,
			array(),
			array(
				array(
					'library_author_id' => 44,
					'grant_access'      => true,
				),
			)
		);
		enrollment_success( $org, 'organiser skip' );
		enrollment_check( 0 === $org['db']->enrollment_reads, 'organisers excluded despite explicit grant' );
		$multiple = enrollment_run(
			'multiple roles',
			array(),
			null,
			true,
			false,
			array(
				array(
					'library_author_id' => 44,
					'role'              => 'speaker',
				),
				array(
					'library_author_id' => 44,
					'role'              => 'host',
				),
			)
		);
		enrollment_success( $multiple, 'multiple roles' );
		enrollment_check( 1 === $multiple['db']->enrollment_inserts && 1 === count( $multiple['db']->enrollment ), 'same user roles idempotent' );
	}
	if ( ! $legacy_only ) {

		$engine_tables = array( 'wp_iarf_lms_courses', 'wp_iarf_lms_course_contributors', 'wp_iarf_lms_enrollment' );
		foreach ( $engine_tables as $table_index => $engine_table ) {
			foreach ( array( 'missing', 'non_innodb', 'read_error', 'throw', 'malformed_engine', 'diagnostic', 'diagnostic_false', 'diagnostic_null', 'diagnostic_zero' ) as $fault_mode ) {
				foreach ( array( true, false ) as $owned ) {
					$label = $engine_table . ' engine ' . $fault_mode . ( $owned ? ' owned' : ' borrowed' );
					$run   = enrollment_run( $label, array( 'engines' => array( $engine_table => $fault_mode ) ), null, $owned, ! $owned );
					enrollment_failure( $run, $label, 'contributors_transaction_unavailable', true, $owned );
					enrollment_check( ! array_filter( $run['db']->transaction_records, static fn ( array $row ): bool => 'service' === $row['actor'] ), $label . ': no helper controls' );
					enrollment_check( 0 === $run['db']->roster_reads && 0 === $run['db']->projection_update_calls && 0 === $run['db']->enrollment_reads, $label . ': no relationship/projection/enrollment work' );
					enrollment_check( array_slice( $engine_tables, 0, $table_index + 1 ) === $run['db']->engine_tables, $label . ': exact tables and early stop' );
					enrollment_check( array_fill( 0, $table_index + 1, '' ) === $run['db']->engine_diagnostic_at_entry, $label . ': diagnostics cleared before every engine read' );
					if ( ! $owned ) {
						enrollment_check( $run['db']->transaction_open, $label . ': caller active retained' );
					}
				}
			}
		}
		$invalid_sync   = enrollment_run( 'empty course sync baseline' );
		$invalid_before = $invalid_sync['db']->persisted_state();
		$invalid_reads  = $invalid_sync['db']->enrollment_reads;
		try {
			( new IARF_LMS_Contributor_Service() )->sync_contributor_access( 0 );
			enrollment_check( $invalid_before === $invalid_sync['db']->persisted_state() && $invalid_reads === $invalid_sync['db']->enrollment_reads, 'empty course sync remains a no-op' );
		} catch ( Throwable $error ) {
			enrollment_check( false, 'empty course sync remains a no-op' );
		}
		$nullable = enrollment_run( 'nullable progress/date', array(), enrollment_row( null, null, null ) );
		enrollment_success( $nullable, 'nullable progress/date' );
		enrollment_check( enrollment_row( 'active', null, null ) === $nullable['db']->enrollment[44], 'NULL values preserved' );
		$zero = enrollment_run( 'zero update proof', array( 'enrollment_update' => 'zero' ), enrollment_row() );
		enrollment_success( $zero, 'zero update proof' );
		foreach ( array( 'false', 'diagnostic', 'throw', 'scalar', 'missing_key', 'bad_id', 'float_id', 'zero_id', 'wrong_user', 'wrong_course', 'bad_status', 'bad_progress', 'bad_date' ) as $fault_mode ) {
			$label = 'initial read ' . $fault_mode;
			$run   = enrollment_run( $label, array( 'read1' => $fault_mode ), enrollment_row() );
			enrollment_failure( $run, $label );
			enrollment_check( 0 === $run['db']->enrollment_inserts && 0 === $run['db']->enrollment_updates, $label . ': no enrollment writes' );
		}
		foreach ( array( 'false', 'diagnostic', 'throw', 'drop' ) as $fault_mode ) {
			$label = 'update ' . $fault_mode;
			enrollment_failure( enrollment_run( $label, array( 'enrollment_update' => $fault_mode ), enrollment_row() ), $label );
		}
		foreach ( array( 'false', 'diagnostic', 'throw', 'missing', 'id_mismatch', 'wrong_user', 'wrong_course', 'status_mismatch', 'progress_mismatch', 'date_mismatch', 'missing_key' ) as $fault_mode ) {
			$label = 'update readback ' . $fault_mode;
			enrollment_failure( enrollment_run( $label, array( 'read2' => $fault_mode ), enrollment_row() ), $label );
		}
		foreach ( array( 'false', 'diagnostic', 'throw', 'drop' ) as $fault_mode ) {
			$label = 'insert ' . $fault_mode;
			enrollment_failure( enrollment_run( $label, array( 'enrollment_insert' => $fault_mode ) ), $label );
		}
		foreach ( array( 'false', 'diagnostic', 'throw', 'missing', 'status_mismatch', 'progress_mismatch', 'date_mismatch', 'missing_key', 'wrong_user', 'wrong_course' ) as $fault_mode ) {
			$label = 'insert readback ' . $fault_mode;
			enrollment_failure( enrollment_run( $label, array( 'read2' => $fault_mode ) ), $label );
		}
		foreach ( array( 'completed', 'active', 'pending', 'dropped', 'withdrawn', 'withdrawn_completed' ) as $enrollment_status ) {
			foreach ( array( 0, 2 ) as $affected ) {
				$label  = 'duplicate ' . $enrollment_status . ' result ' . $affected;
				$winner = enrollment_row( $enrollment_status, null, null );
				$run    = enrollment_run(
					$label,
					array(
						'duplicate'        => $winner,
						'duplicate_result' => $affected,
					)
				);
				enrollment_success( $run, $label );
				if ( ! in_array( $enrollment_status, array( 'completed', 'withdrawn', 'withdrawn_completed' ), true ) ) {
					$winner['status'] = 'active';
				}
				enrollment_check( $winner === $run['db']->enrollment[44], $label . ': winner progress/date/ID preserved' );
			}
		}
		foreach ( array( 'false', 'diagnostic', 'provider_throw' ) as $fault_mode ) {
			$label = 'sync roster ' . $fault_mode;
			enrollment_failure( enrollment_run( $label, array( 'sync_roster' => $fault_mode ) ), $label );
		}
		foreach ( array( 'missing', 'mismatch', 'malformed', 'diagnostic', 'throw' ) as $fault_mode ) {
			$label = 'course lock ' . $fault_mode;
			$run   = enrollment_run( $label, array( 'course_lock' => $fault_mode ) );
			enrollment_failure( $run, $label );
			enrollment_check( 0 === $run['db']->projection_update_calls && 0 === $run['db']->roster_reads, $label . ': stops before roster' );
		}
		foreach ( array( 'contributor_delete', 'organiser_delete' ) as $key ) {
			foreach ( array( 'false', 'diagnostic' ) as $fault_mode ) {
				$label = $key . ' ' . $fault_mode;
				enrollment_failure( enrollment_run( $label, array( $key => $fault_mode ), null, true, false, null, array( array( 'library_author_id' => 13 ) ) ), $label );
			}
		}
		foreach ( array( 'unknown', 'throw', 'invalid' ) as $fault_mode ) {
			foreach ( array( true, false ) as $owned ) {
				$label = 'entry probe ' . $fault_mode . ( $owned ? ' owned' : ' borrowed' );
				$run   = enrollment_run( $label, array( 'probe' => array( 1 => $fault_mode ) ), null, $owned, ! $owned );
				enrollment_failure( $run, $label, 'contributors_transaction_unavailable', true, $owned );
				enrollment_check( ! array_filter( $run['db']->transaction_records, static fn ( array $row ): bool => 'service' === $row['actor'] ), $label . ': no controls' );
			}
		}
		$nested = enrollment_run( 'nested owned refused', array(), null, true, true );
		enrollment_failure( $nested, 'nested owned refused', 'contributors_transaction_unavailable', true, false );
		enrollment_check( $nested['db']->transaction_open, 'nested caller remains active' );
		$missing = enrollment_run( 'borrowed idle refused', array(), null, false );
		enrollment_failure( $missing, 'borrowed idle refused', 'contributors_transaction_unavailable', true, false );
		foreach ( array( 'ended', 'unknown' ) as $fault_mode ) {
			$label = 'borrowed after-work proof ' . $fault_mode;
			$run   = enrollment_run( $label, array( 'probe' => array( 2 => $fault_mode ) ), null, false, true );
			enrollment_failure( $run, $label, 'contributors_transaction_unavailable', false, false );
		}
		$borrowed = enrollment_run( 'borrowed success', array(), null, false, true );
		enrollment_success( $borrowed, 'borrowed success', false );
		enrollment_check(
			array(
				array(
					'command' => 'transaction_start',
					'actor'   => 'caller',
				),
			) === $borrowed['db']->transaction_records,
			'borrowed success no service controls'
		);
		$failed = enrollment_run( 'borrowed enrollment failure', array( 'enrollment_insert' => 'diagnostic' ), null, false, true );
		enrollment_failure( $failed, 'borrowed enrollment failure', 'contributors_save_failed', false, false );
		enrollment_check( $failed['db']->transaction_open && $failed['before'] !== $failed['db']->persisted_state(), 'borrowed failure leaves tentative changes' );
		$failed['db']->query( 'ROLLBACK', 'caller' );
		enrollment_check( $failed['before'] === $failed['db']->persisted_state(), 'caller rollback restores full borrowed state' );
		foreach ( array( 'false', 'throw', 'drop', 'diagnostic', 'throw_after' ) as $fault_mode ) {
			$label = 'start ' . $fault_mode;
			$run   = enrollment_run( $label, array( 'start' => $fault_mode ) );
			enrollment_failure( $run, $label, 'contributors_transaction_unavailable' );
			enrollment_check( 0 === $run['db']->roster_reads, $label . ': no roster DML' );
			$expected = in_array( $fault_mode, array( 'diagnostic', 'throw_after' ), true ) ? array( 'transaction_start', 'transaction_rollback' ) : array( 'transaction_start' );
			enrollment_check( array_column( $run['db']->transaction_records, 'command' ) === $expected, $label . ': bounded cleanup' );
		}
		foreach ( array( 'false', 'throw', 'drop', 'diagnostic', 'throw_after' ) as $fault_mode ) {
			$label = 'commit ' . $fault_mode;
			$run   = enrollment_run( $label, array( 'commit' => $fault_mode ) );
			enrollment_failure( $run, $label, 'contributors_commit_failed', ! in_array( $fault_mode, array( 'diagnostic', 'throw_after' ), true ) );
			enrollment_check( array( 'transaction_start', 'transaction_commit', 'transaction_rollback' ) === array_column( $run['db']->transaction_records, 'command' ), $label . ': exactly one cleanup' );
		}
		foreach ( array( 'false', 'throw', 'drop', 'diagnostic', 'throw_after' ) as $fault_mode ) {
			$label = 'rollback ' . $fault_mode;
			$run   = enrollment_run(
				$label,
				array(
					'enrollment_insert' => 'false',
					'rollback'          => $fault_mode,
				)
			);
			enrollment_failure( $run, $label, 'contributors_rollback_failed', in_array( $fault_mode, array( 'diagnostic', 'throw_after' ), true ) );
			enrollment_check( array( 'transaction_start', 'transaction_rollback' ) === array_column( $run['db']->transaction_records, 'command' ), $label . ': one rollback only' );
		}
		foreach ( array( array( 2 => 'unknown' ), array( 3 => 'unknown' ) ) as $index => $probes ) {
			$label = 'active proof unavailable ' . $index;
			$run   = enrollment_run( $label, array( 'probe' => $probes ) );
			enrollment_failure( $run, $label, 'contributors_transaction_unavailable' );
			enrollment_check( array( 'transaction_start', 'transaction_rollback' ) === array_column( $run['db']->transaction_records, 'command' ), $label . ': one cleanup, no commit' );
		}
		$uncertain = enrollment_run( 'idle commit proof unknown', array( 'probe' => array( 4 => 'unknown' ) ) );
		enrollment_failure( $uncertain, 'idle commit proof unknown', 'contributors_commit_failed', false );
		$unproved = enrollment_run(
			'idle rollback proof unknown',
			array(
				'enrollment_insert' => 'false',
				'probe'             => array( 3 => 'unknown' ),
			)
		);
		enrollment_failure( $unproved, 'idle rollback proof unknown', 'contributors_rollback_failed' );
		$ended = enrollment_run( 'transaction unexpectedly ended', array( 'probe' => array( 3 => 'ended' ) ) );
		enrollment_failure( $ended, 'transaction unexpectedly ended', 'contributors_transaction_unavailable', false );
		$cache = enrollment_run( 'cache throw after commit', array( 'cache_exception' => true ) );
		enrollment_check( $cache['result'] instanceof RuntimeException && 'Fixture cache failure.' === $cache['result']->getMessage(), 'cache throw propagates after successful required work' );
		enrollment_check( array( 'transaction_start', 'transaction_commit' ) === array_column( $cache['db']->transaction_records, 'command' ) && ! $cache['db']->transaction_open && isset( $cache['db']->enrollment[44] ), 'cache throw causes no post-commit rollback' );
		$allzero = enrollment_run(
			'zero transaction controls',
			array(
				'start'  => 'zero',
				'commit' => 'zero',
			)
		);
		enrollment_success( $allzero, 'zero transaction controls' );
		$rollbackzero = enrollment_run(
			'zero rollback',
			array(
				'rollback'          => 'zero',
				'enrollment_insert' => 'false',
			)
		);
		enrollment_failure( $rollbackzero, 'zero rollback' );
		$ordered_run = enrollment_run( 'course-first order' );
		enrollment_success( $ordered_run, 'course-first order' );
		$sql = implode( "\n", $ordered_run['db']->sql );
		enrollment_check( strpos( $sql, 'FOR UPDATE' ) < strpos( $sql, 'DELETE FROM' ) && strpos( $sql, 'DELETE FROM' ) < strpos( $sql, 'FROM `wp_iarf_lms_enrollment`' ), 'course lock before roster before enrollment locks' );
		enrollment_check( str_contains( $sql, 'COMMIT AND NO CHAIN NO RELEASE' ), 'commit prevents session chaining/release' );
	}
}
$receipt = getenv( 'IARF_ENROLLMENT_RECEIPT' );
if ( is_string( $receipt ) && '' !== $receipt ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone synthetic-state receipt; WordPress filesystem is unavailable.
	file_put_contents( $receipt, json_encode( $GLOBALS['enrollment_receipts'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
}
if ( $GLOBALS['enrollment_failures'] ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI fixture diagnostics.
	fwrite( STDERR, 'LMS contributor enrollment fixture failed (' . count( $GLOBALS['enrollment_failures'] ) . ' of ' . $GLOBALS['enrollment_assertions'] . " assertions):\n- " . implode( "\n- ", $GLOBALS['enrollment_failures'] ) . "\n" );
	exit( 1 );
}
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output contains integer counters only.
echo 'LMS contributor enrollment fixture passed: ' . $GLOBALS['enrollment_assertions'] . ' assertions, ' . count( $GLOBALS['enrollment_receipts'] ) . " state receipts.\n";
