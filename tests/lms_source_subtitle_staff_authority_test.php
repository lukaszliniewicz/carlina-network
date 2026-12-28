<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Filename is fixed by the task contract.
/**
 * Prepared-source staff authority uses a fresh current staff row.
 *
 * @package IARFNetworkTests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone WordPress host doubles accompany the strict wpdb fixture.
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

/** Return the explicit synthetic WordPress capability for one user.
 *
 * @param int    $user_id User identity.
 * @param string $capability Requested capability.
 * @return bool Whether the synthetic user has the capability.
 */
function user_can( $user_id, $capability ): bool {
	return 'manage_options' === $capability && ! empty( $GLOBALS['staff_authority_admins'][ (int) $user_id ] );
}

/** Return synthetic approval metadata used by the real access policy.
 *
 * @param int    $user_id User identity.
 * @param string $key Metadata key.
 * @param bool   $single Whether a single value was requested.
 * @return mixed Synthetic metadata value.
 */
function get_user_meta( $user_id, $key, $single ) {
	unset( $single );
	if ( 'iarf_approval_status' !== $key ) {
		return '';
	}
	return $GLOBALS['staff_authority_approval'][ (int) $user_id ] ?? 'approved';
}

/** Convert finite test identifiers with WordPress semantics.
 *
 * @param mixed $value Synthetic identifier.
 * @return int Absolute identifier.
 */
function absint( $value ): int {
	return abs( (int) $value );
}

/** Strict read-only wpdb double for the real staff repository. */
final class Source_Subtitle_Staff_Authority_DB {
	/** Synthetic WordPress table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/** Last database diagnostic.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/** Current synthetic staff rows keyed by course and user.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $rows = array();
	/** Prepared availability queries.
	 *
	 * @var array<int,string>
	 */
	public array $availability_queries = array();
	/** Prepared relationship reads.
	 *
	 * @var array<int,string>
	 */
	public array $row_queries = array();
	/** Forbidden transaction-control or DML calls.
	 *
	 * @var array<int,string>
	 */
	public array $mutation_calls = array();
	/** Unknown SQL attempts rejected by the strict fixture.
	 *
	 * @var array<int,string>
	 */
	public array $unknown_sql = array();
	/** Whether the additive staff table is present.
	 *
	 * @var bool
	 */
	public bool $table_exists = true;
	/** Diagnostic to attach to the next staff read.
	 *
	 * @var string
	 */
	public string $next_row_error = '';
	/** Whether a caller-owned transaction remains active.
	 *
	 * @var bool
	 */
	public bool $caller_transaction_active = true;

	/** Expand only the `%s` and `%d` placeholders used by this repository.
	 *
	 * @param string $query SQL template.
	 * @param mixed  ...$arguments SQL binding values.
	 * @return string Prepared SQL.
	 * @throws RuntimeException When the fixture bindings are malformed.
	 */
	public function prepare( string $query, ...$arguments ): string {
		if ( 1 === count( $arguments ) && is_array( $arguments[0] ) ) {
			$arguments = $arguments[0];
		}
		$index    = 0;
		$prepared = preg_replace_callback(
			'/%[ds]/',
			static function ( array $placeholder ) use ( $arguments, &$index ): string {
				if ( ! array_key_exists( $index, $arguments ) ) {
					throw new RuntimeException( 'Fixture SQL binding is missing.' );
				}
				$value = $arguments[ $index++ ];
				if ( '%d' === $placeholder[0] ) {
					return (string) (int) $value;
				}
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$query
		);
		if ( ! is_string( $prepared ) || count( $arguments ) !== $index ) {
			throw new RuntimeException( 'Fixture SQL binding shape is invalid.' );
		}
		return $prepared;
	}

	/** Answer the repository's exact prepared table-availability probe.
	 *
	 * @param string $query Prepared availability SQL.
	 * @return string|null Matching table name or absence.
	 * @throws RuntimeException When SQL differs from the exact fixture query.
	 */
	public function get_var( string $query ) {
		$expected = "SHOW TABLES LIKE '" . $this->prefix . "iarf_lms_course_staff'";
		if ( $expected !== $query ) {
			$this->reject_unknown_sql( $query );
		}
		$this->availability_queries[] = $query;
		$this->last_error             = '';
		return $this->table_exists ? $this->prefix . 'iarf_lms_course_staff' : null;
	}

	/** Return one row only for the exact active staff point-read contract.
	 *
	 * @param string $query Prepared relationship SELECT.
	 * @param mixed  $output Requested wpdb output format.
	 * @return array<string,mixed>|null Current active row or absence.
	 * @throws RuntimeException On malformed or out-of-contract SQL.
	 */
	public function get_row( string $query, $output = null ) {
		if ( ARRAY_A !== $output || 1 !== preg_match( "/^SELECT \\* FROM wp_iarf_lms_course_staff WHERE course_id = ([1-9][0-9]*) AND user_id = ([1-9][0-9]*) AND status = 'active' LIMIT 1( FOR UPDATE)?$/D", $query, $matches ) ) {
			$this->reject_unknown_sql( $query );
		}
		$this->row_queries[] = $query;
		if ( '' !== $this->next_row_error ) {
			$this->last_error     = $this->next_row_error;
			$this->next_row_error = '';
			return null;
		}
		$this->last_error = '';
		$key              = (int) $matches[1] . ':' . (int) $matches[2];
		$row              = $this->rows[ $key ] ?? null;
		return is_array( $row ) && 'active' === ( $row['status'] ?? null ) ? $row : null;
	}

	/** Reject every SQL control or data mutation path used by wpdb.
	 *
	 * @param string $query SQL statement.
	 * @throws RuntimeException Always; writes and transaction controls are forbidden.
	 */
	public function query( string $query ) {
		$this->mutation_calls[] = $query;
		throw new RuntimeException( 'SQL transaction control and mutation are forbidden in this fixture.' );
	}

	/** Reject an unexpected insert.
	 *
	 * @param mixed ...$arguments Insert arguments.
	 * @throws RuntimeException Always; this authority read cannot insert rows.
	 */
	public function insert( ...$arguments ) {
		unset( $arguments );
		$this->mutation_calls[] = 'insert';
		throw new RuntimeException( 'SQL mutation is forbidden in this fixture.' );
	}

	/** Reject an unexpected update.
	 *
	 * @param mixed ...$arguments Update arguments.
	 * @throws RuntimeException Always; this authority read cannot update rows.
	 */
	public function update( ...$arguments ) {
		unset( $arguments );
		$this->mutation_calls[] = 'update';
		throw new RuntimeException( 'SQL mutation is forbidden in this fixture.' );
	}

	/** Reject an unexpected delete.
	 *
	 * @param mixed ...$arguments Delete arguments.
	 * @throws RuntimeException Always; this authority read cannot delete rows.
	 */
	public function delete( ...$arguments ) {
		unset( $arguments );
		$this->mutation_calls[] = 'delete';
		throw new RuntimeException( 'SQL mutation is forbidden in this fixture.' );
	}

	/** Reject any database method not explicitly modeled by this fixture.
	 *
	 * @param string           $method Unexpected database method.
	 * @param array<int,mixed> $arguments Method arguments.
	 * @throws RuntimeException Always; unknown database calls are out of scope.
	 */
	public function __call( string $method, array $arguments ) {
		$this->reject_unknown_sql( $method . '(' . count( $arguments ) . ')' );
	}

	/** Fail visibly when a query does not match the fixture's exact SQL contract.
	 *
	 * @param string $query Unexpected SQL text or method description.
	 * @throws RuntimeException Always; the fixture must never accept unknown SQL.
	 */
	private function reject_unknown_sql( string $query ): never {
		$this->unknown_sql[] = $query;
		throw new RuntimeException( 'Unexpected SQL reached the strict staff-authority fixture.' );
	}
}

/**
 * Assert one focused staff-authority invariant.
 *
 * @param bool   $condition Whether the assertion passed.
 * @param string $message Failure message.
 */
function source_subtitle_staff_authority_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Source-subtitle staff authority failed: {$message}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI assertion output.
		exit( 1 );
	}
}

/** Create one complete synthetic course-staff row.
 *
 * @param int    $course_id Course identity.
 * @param int    $user_id User identity.
 * @param string $role Staff role.
 * @param string $status Current relationship state.
 * @param int    $can_edit Whether content editing is enabled.
 * @return array<string,string> Raw database-shaped staff row.
 */
function source_subtitle_staff_authority_row( int $course_id, int $user_id, string $role, string $status, int $can_edit ): array {
	return array(
		'id'                            => '4',
		'course_id'                     => (string) $course_id,
		'user_id'                       => (string) $user_id,
		'role'                          => $role,
		'status'                        => $status,
		'can_edit_course_content'       => (string) $can_edit,
		'can_manage_course_staff'       => '0',
		'can_manage_assessments'        => '0',
		'can_view_learning_analytics'   => '0',
		'can_view_participant_identity' => '0',
		'can_grade_assessments'         => '0',
		'can_manage_completion_rules'   => '0',
		'can_manage_certificates'       => '0',
		'can_export_learning_data'      => '0',
		'receive_notifications'         => '0',
	);
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';

$GLOBALS['staff_authority_admins']   = array();
$GLOBALS['staff_authority_approval'] = array();
$database                            = new Source_Subtitle_Staff_Authority_DB();
$GLOBALS['wpdb']                     = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test supplies a synthetic wpdb object only.
$repository                          = new IARF_LMS_Course_Staff_Repository();
$peer                                = new IARF_LMS_Course_Staff_Repository();
$course                              = (object) array(
	'id'              => 71,
	'manager_user_id' => 99,
	'instructor_id'   => 100,
);

// Prove the strict database double rejects an unknown query rather than
// returning a plausible empty row that could hide a runtime query change.
$unknown_database = new Source_Subtitle_Staff_Authority_DB();
$unknown_rejected = false;
try {
	$unknown_database->get_row( 'SELECT 1', ARRAY_A );
} catch ( RuntimeException $error ) {
	$unknown_rejected = true;
}
source_subtitle_staff_authority_assert( $unknown_rejected && 1 === count( $unknown_database->unknown_sql ), 'unknown fixture SQL fails visibly' );

// In a scoped ordinary read, a previously cached active staff row remains an
// ordinary snapshot. The authority call must bypass it and inspect current DB.
$database->rows['71:8'] = source_subtitle_staff_authority_row( 71, 8, 'analyst', 'active', 1 );
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$ordinary_snapshot = $repository->get( 71, 8, true );
$same_snapshot     = $peer->get( 71, 8, true );
source_subtitle_staff_authority_assert( true === $ordinary_snapshot['can_edit_course_content'] && $ordinary_snapshot === $same_snapshot, 'ordinary active staff read is shared inside the scope' );
source_subtitle_staff_authority_assert( 1 === count( $database->row_queries ) && false === str_ends_with( end( $database->row_queries ), ' FOR UPDATE' ), 'ordinary staff snapshot uses one nonlocking point read' );

$database->rows['71:8']['status']                  = 'inactive';
$database->rows['71:8']['can_edit_course_content'] = '0';
$ordinary_policy                                   = IARF_LMS_Access_Policy::can_manage( $course, 8 );
source_subtitle_staff_authority_assert( $ordinary_policy, 'default policy still sees its scoped ordinary snapshot' );
$locked_policy = IARF_LMS_Access_Policy::can_manage( $course, 8, true );
source_subtitle_staff_authority_assert( ! $locked_policy, 'current inactive row denies a staff-only actor despite the cached active snapshot' );
$locked_query = end( $database->row_queries );
source_subtitle_staff_authority_assert( "SELECT * FROM wp_iarf_lms_course_staff WHERE course_id = 71 AND user_id = 8 AND status = 'active' LIMIT 1 FOR UPDATE" === $locked_query, 'lock flag issues the exact course/user active SELECT with FOR UPDATE' );
source_subtitle_staff_authority_assert( true === IARF_LMS_Access_Policy::can_manage( $course, 8 ), 'locked read does not overwrite the ordinary scoped snapshot' );
source_subtitle_staff_authority_assert( 2 === count( $database->row_queries ), 'cache hit and current lock read use exactly two relationship reads' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

// A lock-only lookup must not seed the ordinary scoped snapshot either.
$database->rows['71:8'] = source_subtitle_staff_authority_row( 71, 8, 'analyst', 'active', 1 );
IARF_LMS_Course_Staff_Repository::begin_read_scope();
$lock_only_reads = count( $database->row_queries );
source_subtitle_staff_authority_assert( IARF_LMS_Access_Policy::can_manage( $course, 8, true ), 'current active capability grants authority through the lock path' );
$database->rows['71:8']['status'] = 'inactive';
source_subtitle_staff_authority_assert( ! IARF_LMS_Access_Policy::can_manage( $course, 8 ), 'lock-only read does not seed the ordinary scoped cache' );
source_subtitle_staff_authority_assert( count( $database->row_queries ) === $lock_only_reads + 2, 'lock-only then ordinary read each consult their own current path' );
IARF_LMS_Course_Staff_Repository::end_read_scope();

// An active manager role remains sufficient even without the edit capability.
$database->rows['71:9'] = source_subtitle_staff_authority_row( 71, 9, 'course_manager', 'active', 0 );
source_subtitle_staff_authority_assert( IARF_LMS_Access_Policy::can_manage( $course, 9, true ), 'current active course_manager role still grants authority' );

// Explicit legacy course-row ownership and site-admin bypass remain intact.
$legacy_course                  = clone $course;
$legacy_course->manager_user_id = 99;
source_subtitle_staff_authority_assert( IARF_LMS_Access_Policy::can_manage( $legacy_course, 99, true ), 'explicit legacy manager from the current course row remains allowed' );
$admin_rows_before                     = count( $database->row_queries );
$GLOBALS['staff_authority_admins'][20] = true;
source_subtitle_staff_authority_assert( IARF_LMS_Access_Policy::can_manage( $course, 20, true ), 'site administrator bypass remains allowed' );
source_subtitle_staff_authority_assert( count( $database->row_queries ) === $admin_rows_before, 'site administrator bypass does not query staff authority' );
$GLOBALS['staff_authority_admins'] = array();

// An absent current relationship denies an actor with no course-row fallback.
unset( $database->rows['71:8'] );
source_subtitle_staff_authority_assert( ! IARF_LMS_Access_Policy::can_manage( $course, 8, true ), 'missing current staff row denies a staff-only actor' );
source_subtitle_staff_authority_assert( str_ends_with( end( $database->row_queries ), ' FOR UPDATE' ), 'missing staff authority was checked with a current lock read' );

// Keep a failed relationship diagnostic available to the prepared authority
// caller, which captures wpdb->last_error immediately after can_manage().
$database->next_row_error = 'synthetic current staff query diagnostic';
source_subtitle_staff_authority_assert( ! IARF_LMS_Access_Policy::can_manage( $course, 8, true ), 'failed current staff read does not grant authority' );
source_subtitle_staff_authority_assert( 'synthetic current staff query diagnostic' === $database->last_error, 'staff policy preserves the diagnostic for the authority caller' );

source_subtitle_staff_authority_assert( array() === $database->mutation_calls, 'no transaction control or DML was issued' );
source_subtitle_staff_authority_assert( $database->caller_transaction_active, 'caller transaction sentinel was untouched' );
source_subtitle_staff_authority_assert( array() === $database->unknown_sql, 'runtime SQL stayed within the exact synthetic read contract' );

echo "Prepared source-subtitle staff authority fixture passed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain standalone CLI result.
