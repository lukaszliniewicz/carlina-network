<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private string $code;
		private string $message;
		private $data;
		public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-lifecycle-transaction.php';

class IARF_Course_Lifecycle_Transaction_Test_DB {
	public string $prefix = 'wp_';
	public $last_error = '';
	public $autocommit = 1;
	public bool $error_suppression = false;
	public bool $transaction_open = false;
	public array $calls = array();
	public array $admission_queries = array();
	public array $transaction_state_events = array();
	public array $engines = array();
	public array $options;
	private $diagnostic_code = null;
	private $pending_prepare = null;

	public function __construct( array $options = array() ) {
		$this->options = $options;
		$this->autocommit = $options['autocommit'] ?? 1;
		$this->transaction_open = ! empty( $options['transaction_open'] );
		$this->error_suppression = ! empty( $options['error_suppression'] );
		foreach ( array_merge( self::base_suffixes(), self::optional_suffixes() ) as $suffix ) {
			$this->engines[ $this->prefix . $suffix ] = 'InnoDB';
		}
	}

	public static function base_suffixes(): array {
		return array(
			'iarf_lms_media_sources', 'iarf_lms_attachments', 'iarf_lms_syllabus_contributors', 'iarf_lms_course_contributors',
			'iarf_lms_enrollment', 'iarf_lms_localizations', 'iarf_lms_course_languages', 'iarf_lms_translation_grants',
			'iarf_lms_translation_invites', 'iarf_lms_source_subtitle_revisions', 'iarf_lms_media_tracks', 'iarf_lms_sync_jobs',
			'iarf_lms_course_revisions', 'iarf_lms_metrics', 'iarf_lms_syllabus', 'iarf_lms_courses',
		);
	}

	public static function optional_suffixes(): array {
		return array(
			'iarf_lms_assessment_artifacts', 'iarf_lms_assessment_rubric_scores', 'iarf_lms_assessment_responses',
			'iarf_lms_assessment_item_options', 'iarf_lms_assessment_items', 'iarf_lms_assessment_revisions',
			'iarf_lms_learning_audit_events', 'iarf_lms_certificate_awards', 'iarf_lms_completion_rule_sets',
			'iarf_lms_assessment_attempts', 'iarf_lms_assessment_placements', 'iarf_lms_assessments',
			'iarf_lms_course_daily_rollups', 'iarf_lms_participant_rollups', 'iarf_lms_learner_media_progress',
			'iarf_lms_learner_item_progress', 'iarf_lms_learning_events', 'iarf_lms_learning_profiles', 'iarf_lms_course_staff',
		);
	}

	public function suppress_errors( $suppress = true ): bool {
		$previous = $this->error_suppression;
		if ( ! ( ! empty( $this->options['restore_suppression_failure'] ) && false === $suppress ) ) {
			$this->error_suppression = (bool) $suppress;
		}
		return $previous;
	}

	public function prepare( string $query, ...$arguments ) {
		$this->calls[] = array( 'kind' => 'prepare', 'sql' => $query );
		if ( ! empty( $this->options['prepare_diagnostic'] ) ) {
			$this->last_error = $this->options['prepare_diagnostic'];
		}
		if ( ! empty( $this->options['malformed_prepare'] ) ) return false;
		$bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
		$index = 0;
		$prepared = preg_replace_callback(
			'/%([sid])/',
			static function( array $match ) use ( $bindings, &$index ): string {
				if ( ! array_key_exists( $index, $bindings ) ) throw new RuntimeException( 'Missing fixture binding.' );
				$value = (string) $bindings[ $index++ ];
				if ( 'd' === $match[1] ) return (string) (int) $value;
				return 'i' === $match[1] ? '`' . str_replace( '`', '``', $value ) . '`' : "'" . str_replace( "'", "''", $value ) . "'";
			},
			$query
		);
		if ( ! is_string( $prepared ) || $index !== count( $bindings ) ) throw new RuntimeException( 'Malformed fixture preparation.' );
		$this->pending_prepare = array( 'sql' => $query, 'prepared' => $prepared, 'bindings' => $bindings );
		return $prepared;
	}

	protected function consume( string $query ): array {
		if ( ! is_array( $this->pending_prepare ) ) throw new RuntimeException( 'Unexpected prepared-query consumer.' );
		$prepared = $this->pending_prepare;
		$this->pending_prepare = null;
		if ( $prepared['prepared'] !== $query ) throw new RuntimeException( 'Prepared query changed before execution.' );
		return $prepared;
	}

	public function get_var( string $query ) {
		$this->last_error = '';
		$this->calls[] = array( 'kind' => 'get_var', 'sql' => $query );
		if ( 'SELECT @@session.autocommit' !== $query ) throw new RuntimeException( 'Unexpected scalar query.' );
		if ( array_key_exists( 'autocommit_error', $this->options ) ) $this->last_error = $this->options['autocommit_error'];
		$this->transaction_state_events[] = array( 'kind' => 'autocommit', 'value' => $this->autocommit, 'diagnostic' => $this->last_error );
		return $this->autocommit;
	}

	public function get_results( string $query, $output = null ) {
		$this->last_error = '';
		$prepared = $this->consume( $query );
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			$names = array_map( 'strval', $prepared['bindings'] );
			$rows = array();
			foreach ( $names as $name ) {
				if ( ! array_key_exists( $name, $this->engines ) ) continue;
				if ( ( $this->options['omit'] ?? null ) === $name || ( $this->options['omit'] ?? null ) === substr( $name, strlen( $this->prefix ) ) ) continue;
				$engine = $this->options['engine_overrides'][ $name ] ?? $this->options['engine_overrides'][ substr( $name, strlen( $this->prefix ) ) ] ?? $this->engines[ $name ];
				$rows[] = ! empty( $this->options['array_rows'] ) ? array( 'table_name' => $name, 'table_engine' => $engine ) : (object) array( 'table_name' => $name, 'table_engine' => $engine );
			}
			if ( ! empty( $this->options['duplicate'] ) && $rows ) $rows[] = clone $rows[0];
			if ( isset( $this->options['unexpected'] ) ) $rows[] = (object) array( 'table_name' => $this->options['unexpected'], 'table_engine' => 'InnoDB' );
			if ( ! empty( $this->options['malformed_row'] ) ) {
				$rows = array( 'scalar' === $this->options['malformed_row'] ? 'bad row' : (object) array( 'table_name' => $names[0] ?? null ) );
			}
			if ( ! empty( $this->options['schema_diagnostic'] ) ) $this->last_error = $this->options['schema_diagnostic'];
			$this->admission_queries[] = array( 'sql' => $prepared['sql'], 'bindings' => $names, 'rows' => $rows );
			return $rows;
		}
		throw new RuntimeException( 'Unexpected result query.' );
	}

	public function query( string $query ) {
		$this->last_error = '';
		$this->diagnostic_code = null;
		$this->calls[] = array( 'kind' => 'query', 'sql' => $query );
		$sql = $query;
		if ( null !== $this->pending_prepare ) {
			$prepared = $this->consume( $query );
			$sql = $prepared['prepared'];
		}

		if ( preg_match( '/^SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) {
			$result = array_key_exists( 'savepoint_result', $this->options ) ? $this->options['savepoint_result'] : 0;
			if ( array_key_exists( 'savepoint_error', $this->options ) ) $this->last_error = $this->options['savepoint_error'];
			$this->transaction_state_events[] = array( 'kind' => 'savepoint', 'active' => $this->transaction_open, 'result' => $result );
			return $result;
		}
		if ( preg_match( '/^RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?$/', $sql ) ) {
			if ( ! $this->transaction_open && ! array_key_exists( 'release_result', $this->options ) ) {
				$this->last_error = 'No active transaction for fixture savepoint.';
				$this->diagnostic_code = $this->options['release_error_code'] ?? 1305;
				return false;
			}
			$result = array_key_exists( 'release_result', $this->options ) ? $this->options['release_result'] : 0;
			if ( array_key_exists( 'release_error', $this->options ) ) $this->last_error = $this->options['release_error'];
			if ( ! empty( $this->options['release_stale_code'] ) ) $this->diagnostic_code = 1305;
			if ( false === $result || '' !== $this->last_error ) $this->diagnostic_code = $this->options['release_error_code'] ?? 1105;
			$this->transaction_state_events[] = array( 'kind' => 'release', 'active' => $this->transaction_open, 'result' => $result );
			return $result;
		}
		if ( 'START TRANSACTION' === $sql ) {
			$result = array_key_exists( 'start_result', $this->options ) ? $this->options['start_result'] : 0;
			if ( ! empty( $this->options['start_diagnostic'] ) ) $this->last_error = 'START diagnostic.';
			if ( ! empty( $this->options['start_opens'] ) || ( ! array_key_exists( 'start_result', $this->options ) && false === $result ) ) $this->transaction_open = true;
			elseif ( is_int( $result ) && $result >= 0 && '' === $this->last_error ) $this->transaction_open = true;
			if ( ! empty( $this->options['start_throw'] ) ) {
				throw new RuntimeException( 'Configured start control exception.' );
			}
			return $result;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $sql ) {
			$result = array_key_exists( 'commit_result', $this->options ) ? $this->options['commit_result'] : 0;
			if ( ! empty( $this->options['commit_diagnostic'] ) ) $this->last_error = 'COMMIT diagnostic.';
			if ( empty( $this->options['commit_stays_active'] ) ) $this->transaction_open = false;
			if ( ! empty( $this->options['commit_throw'] ) ) {
				throw new RuntimeException( 'Configured commit control exception.' );
			}
			return $result;
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql ) {
			$result = array_key_exists( 'rollback_result', $this->options ) ? $this->options['rollback_result'] : 0;
			if ( ! empty( $this->options['rollback_diagnostic'] ) ) $this->last_error = 'ROLLBACK diagnostic.';
			if ( false === $result && empty( $this->options['rollback_false_but_idle'] ) || ! empty( $this->options['rollback_stays_active'] ) ) {
				$this->transaction_open = true;
			} else {
				$this->transaction_open = false;
			}
			if ( ! empty( $this->options['rollback_throw'] ) ) {
				throw new RuntimeException( 'Configured rollback control exception.' );
			}
			return $result;
		}
		if ( 'COMMIT' === $sql ) {
			$this->transaction_open = true;
			return 0;
		}
		if ( 'ROLLBACK' === $sql ) {
			$this->transaction_open = true;
			return 0;
		}
		throw new RuntimeException( 'Unexpected control query: ' . $sql );
	}

	public function get_row( string $query, $output = null ) {
		$this->last_error = '';
		$this->calls[] = array( 'kind' => 'get_row', 'sql' => $query, 'output' => $output );
		if ( 'SHOW ERRORS LIMIT 1' !== $query ) throw new RuntimeException( 'Unexpected row query.' );
		if ( ! empty( $this->options['show_errors_diagnostic'] ) ) {
			$this->last_error = 'SHOW ERRORS diagnostic.';
			return array( 'Code' => 1305 );
		}
		if ( array_key_exists( 'show_errors_result', $this->options ) ) return $this->options['show_errors_result'];
		return null === $this->diagnostic_code ? array() : array( 'Code' => $this->diagnostic_code );
	}

	public function query_names( string $kind ): array {
		return array_values( array_map( static function( $call ) { return $call['sql']; }, array_filter( $this->calls, static function( $call ) use ( $kind ): bool { return $kind === ( $call['kind'] ?? '' ); } ) ) );
	}
}

function iarf_lifecycle_tx_check( bool $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( $message );
}

function iarf_lifecycle_tx_has_transaction_control( array $queries ): bool {
	foreach ( $queries as $query ) {
		if ( preg_match( '/^(?:START TRANSACTION|COMMIT\b|ROLLBACK\b)/', $query ) ) return true;
	}
	return false;
}

function iarf_lifecycle_tx_case( string $name, callable $case ): array {
	try {
		$case();
		return array( 'name' => $name, 'passed' => true, 'detail' => 'accepted' );
	} catch ( Throwable $error ) {
		return array( 'name' => $name, 'passed' => false, 'detail' => $error->getMessage() );
	}
}

// Reuse the SQL-aware adapter without executing its standalone cases.
if ( defined( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY' ) && IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY ) return;

$tests = array();
$tests[] = iarf_lifecycle_tx_case( 'healthy_create_and_commit_no_chain', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$result = $transaction->start( 'create' );
	iarf_lifecycle_tx_check( true === $result, 'healthy create did not start' );
	iarf_lifecycle_tx_check( 3 === count( $db->admission_queries[0]['bindings'] ), 'create admission did not use its three required tables' );
	iarf_lifecycle_tx_check( true === $transaction->commit(), 'healthy commit did not prove idle' );
	iarf_lifecycle_tx_check( in_array( 'COMMIT AND NO CHAIN NO RELEASE', $db->query_names( 'query' ), true ), 'commit omitted explicit no-chain control' );
	iarf_lifecycle_tx_check( false === $db->transaction_open, 'commit left the connection active' );
} );
$tests[] = iarf_lifecycle_tx_case( 'healthy_delete_and_rollback_no_chain', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	iarf_lifecycle_tx_check( true === $transaction->start( 'delete' ), 'healthy delete did not start' );
	iarf_lifecycle_tx_check( true === $transaction->learning_schema_ready(), 'complete staff schema was not admitted' );
	// 35 lifecycle tables plus the optional course-structure text pair (P2), text translations (P5), the section set (P7)
	// and the session register pair.
	iarf_lifecycle_tx_check( 43 === count( $db->admission_queries[0]['bindings'] ), 'delete admission did not contain all 43 tables' );
	iarf_lifecycle_tx_check( true === $transaction->rollback(), 'healthy rollback did not prove idle' );
	iarf_lifecycle_tx_check( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->query_names( 'query' ), true ), 'rollback omitted explicit no-chain control' );
} );
$tests[] = iarf_lifecycle_tx_case( 'active_caller_transaction_untouched', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'transaction_open' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$error = $transaction->start( 'delete' );
	iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_active' === $error->get_error_code(), 'active transaction error missing' );
	iarf_lifecycle_tx_check( array( 'status' => 409, 'retryable' => false ) === $error->get_error_data(), 'active transaction error data changed' );
	iarf_lifecycle_tx_check( true === $db->transaction_open, 'caller transaction was altered' );
	iarf_lifecycle_tx_check( array() === $db->admission_queries, 'engine admission ran while caller transaction was active' );
	iarf_lifecycle_tx_check( ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'caller transaction received a control statement' );
} );
$tests[] = iarf_lifecycle_tx_case( 'unknown_autocommit_and_probe_shapes_fail_closed', static function(): void {
	foreach ( array( array( 'autocommit' => 0 ), array( 'autocommit' => '1 ', ), array( 'autocommit_error' => false ), array( 'savepoint_result' => '0' ), array( 'release_result' => false, 'release_error_code' => 999 ), array( 'release_result' => '0', 'release_stale_code' => true ) ) as $options ) {
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
		$error = $transaction->start( 'create' );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_state_unknown' === $error->get_error_code(), 'malformed connection probe was not unknown' );
		iarf_lifecycle_tx_check( array() === $db->admission_queries, 'unknown connection reached engine admission' );
		iarf_lifecycle_tx_check( ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'unknown connection received a transaction control' );
	}
} );
$tests[] = iarf_lifecycle_tx_case( 'initial_suppression_true_is_restored', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'error_suppression' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$error = $transaction->start( 'create' );
	iarf_lifecycle_tx_check( true === $error, 'healthy transaction did not start' );
	iarf_lifecycle_tx_check( true === $db->error_suppression, 'initial true suppression was not restored' );
	iarf_lifecycle_tx_check( true === $transaction->rollback(), 'cleanup after suppression check failed' );
} );
$tests[] = iarf_lifecycle_tx_case( 'suppression_restoration_failure_makes_state_unknown', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'restore_suppression_failure' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$error = $transaction->start( 'create' );
	iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_state_unknown' === $error->get_error_code(), 'suppression restoration failure was not unknown' );
	iarf_lifecycle_tx_check( array() === $db->admission_queries, 'suppression restoration failure reached schema admission' );
} );
$tests[] = iarf_lifecycle_tx_case( 'schema_diagnostics_and_bad_diagnostic_rows_fail_closed', static function(): void {
	foreach ( array( array( 'schema_diagnostic' => 'storage diagnostic' ), array( 'release_error_code' => 1305, 'show_errors_diagnostic' => true ), array( 'release_error_code' => 1305, 'show_errors_result' => (object) array( 'Code' => 1305 ) ) ) as $options ) {
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
		$error = $transaction->start( 'create' );
		$expected = isset( $options['schema_diagnostic'] ) ? 'course_transaction_schema_unavailable' : 'course_transaction_state_unknown';
		iarf_lifecycle_tx_check( is_wp_error( $error ) && $expected === $error->get_error_code(), 'fresh diagnostic or malformed SHOW ERRORS row was accepted' );
	}
} );
$tests[] = iarf_lifecycle_tx_case( 'required_schema_missing_duplicate_unexpected_malformed_and_noninnodb', static function(): void {
	$cases = array(
		array( 'omit' => 'wp_iarf_lms_courses' ),
		array( 'duplicate' => true ),
		array( 'unexpected' => 'wp_iarf_lms_intruder' ),
		array( 'malformed_row' => 'scalar' ),
		array( 'malformed_row' => 'missing_field' ),
		array( 'engine_overrides' => array( 'wp_iarf_lms_enrollment' => 'MyISAM' ) ),
	);
	foreach ( $cases as $options ) {
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
		$error = $transaction->start( 'create' );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), 'invalid required schema was accepted' );
		iarf_lifecycle_tx_check( ! in_array( 'START TRANSACTION', $db->query_names( 'query' ), true ), 'schema rejection started a transaction' );
	}
} );
$tests[] = iarf_lifecycle_tx_case( 'array_schema_rows_are_rejected', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'array_rows' => true, 'engine_overrides' => array( 'wp_iarf_lms_courses' => 'iNnOdB' ) ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$error = $transaction->start( 'create' );
	iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), 'array schema rows were accepted as default-object results' );
} );
$tests[] = iarf_lifecycle_tx_case( 'optional_schema_absent_skips_partial_learning_tables', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'omit' => 'wp_iarf_lms_course_staff' ) );
	$db->engines['wp_iarf_lms_assessments'] = 'MyISAM';
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	iarf_lifecycle_tx_check( true === $transaction->start( 'delete' ), 'partial optional schema was not skipped without staff table' );
	iarf_lifecycle_tx_check( false === $transaction->learning_schema_ready(), 'absent staff table did not cache false' );
	iarf_lifecycle_tx_check( true === $transaction->commit(), 'delete commit failed after optional-schema skip' );
} );
$tests[] = iarf_lifecycle_tx_case( 'optional_schema_present_requires_all_innodb', static function(): void {
	foreach ( array( array( 'omit' => 'wp_iarf_lms_assessment_artifacts' ), array( 'engine_overrides' => array( 'wp_iarf_lms_assessment_responses' => 'MyISAM' ) ) ) as $options ) {
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
		$error = $transaction->start( 'delete' );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), 'incomplete learning schema was accepted' );
	}
} );
$tests[] = iarf_lifecycle_tx_case( 'failed_start_cleanup_idle_is_retryable_even_if_rollback_result_bad', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'start_result' => false, 'rollback_result' => false, 'rollback_false_but_idle' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$error = $transaction->start( 'create' );
	iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_failed' === $error->get_error_code(), 'failed start error missing' );
	iarf_lifecycle_tx_check( array( 'status' => 503, 'retryable' => true ) === $error->get_error_data(), 'idle cleanup did not remain retryable' );
	iarf_lifecycle_tx_check( in_array( 'START TRANSACTION', $db->query_names( 'query' ), true ), 'start control was not issued' );
	iarf_lifecycle_tx_check( false === $db->transaction_open, 'failed start cleanup did not leave idle connection' );
} );
$tests[] = iarf_lifecycle_tx_case( 'failed_start_cleanup_active_reports_rollback_failure', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'start_result' => false, 'start_opens' => true, 'rollback_result' => false, 'rollback_stays_active' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$error = $transaction->start( 'delete' );
	iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_failed' === $error->get_error_code(), 'failed start error missing' );
	iarf_lifecycle_tx_check( array( 'status' => 503, 'retryable' => false, 'rollback_failed' => true, 'reconciliation_required' => true ) === $error->get_error_data(), 'unverified cleanup flags differ' );
} );
$tests[] = iarf_lifecycle_tx_case( 'commit_idle_proof_failure_retains_owner_for_rollback', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'commit_stays_active' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	iarf_lifecycle_tx_check( true === $transaction->start( 'create' ), 'transaction did not start' );
	iarf_lifecycle_tx_check( false === $transaction->commit(), 'active post-commit state was accepted' );
	$db->options['commit_stays_active'] = false;
	iarf_lifecycle_tx_check( true === $transaction->rollback(), 'commit failure did not retain rollback ownership' );
} );
$tests[] = iarf_lifecycle_tx_case( 'commit_false_after_idle_retains_owner_for_verified_rollback', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'commit_result' => false ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	iarf_lifecycle_tx_check( true === $transaction->start( 'create' ), 'transaction did not start' );
	iarf_lifecycle_tx_check( false === $transaction->commit(), 'false COMMIT result was accepted after idle proof' );
	iarf_lifecycle_tx_check( false === $db->transaction_open, 'failed COMMIT fixture did not leave idle state' );
	iarf_lifecycle_tx_check( true === $transaction->rollback(), 'false COMMIT result lost rollback ownership' );
	iarf_lifecycle_tx_check( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->query_names( 'query' ), true ), 'rollback after unconfirmed commit was not issued' );
} );
$tests[] = iarf_lifecycle_tx_case( 'rollback_idle_proof_failure_retains_owner', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'rollback_stays_active' => true ) );
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	iarf_lifecycle_tx_check( true === $transaction->start( 'delete' ), 'transaction did not start' );
	iarf_lifecycle_tx_check( false === $transaction->rollback(), 'active post-rollback state was accepted' );
	$db->options['rollback_stays_active'] = false;
	iarf_lifecycle_tx_check( true === $transaction->rollback(), 'failed rollback did not retain ownership' );
} );
$tests[] = iarf_lifecycle_tx_case( 'no_owner_controls_and_repeated_start_fail_closed', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	iarf_lifecycle_tx_check( false === $transaction->commit() && false === $transaction->rollback(), 'control without owner succeeded' );
	iarf_lifecycle_tx_check( true === $transaction->start( 'create' ), 'first start failed' );
	$queries_before = count( $db->query_names( 'query' ) );
	$error = $transaction->start( 'create' );
	iarf_lifecycle_tx_check( is_wp_error( $error ), 'repeated start did not fail' );
	iarf_lifecycle_tx_check( $queries_before === count( $db->query_names( 'query' ) ), 'repeated start issued a control' );
	iarf_lifecycle_tx_check( true === $transaction->rollback(), 'owner was lost after repeated-start rejection' );
} );
$tests[] = iarf_lifecycle_tx_case( 'invalid_operation_is_programmer_error_before_database_access', static function(): void {
	$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
	$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
	$thrown = false;
	try { $transaction->start( 'update' ); } catch ( InvalidArgumentException $error ) { $thrown = true; }
	iarf_lifecycle_tx_check( $thrown && array() === $db->calls, 'invalid operation reached the database' );
} );
$tests[] = iarf_lifecycle_tx_case( 'writer_operations_admit_literal_table_footprints', static function(): void {
	$footprints = array(
		'update_course' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages' ),
		'update_course_relationships' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_course_contributors', 'iarf_lms_enrollment' ),
		'update_source_course' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages' ),
		'update_source_syllabus' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_syllabus' ),
		'update_source_attachment' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_attachments' ),
		'update_syllabus' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_syllabus_contributors', 'iarf_lms_media_sources' ),
	);
	foreach ( $footprints as $operation => $suffixes ) {
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
		$started = $transaction->start( $operation );
		$expected_tables = array_map( static function( $suffix ): string { return 'wp_' . $suffix; }, $suffixes );
		iarf_lifecycle_tx_check( true === $started, $operation . ' was not admitted' );
		iarf_lifecycle_tx_check( 1 === count( $db->admission_queries ), $operation . ' did not use one engine batch' );
		$actual_tables = $db->admission_queries[0]['bindings'] ?? array();
		iarf_lifecycle_tx_check( $expected_tables === $actual_tables, $operation . ' engine footprint differs' );
		iarf_lifecycle_tx_check( false === $transaction->learning_schema_ready(), $operation . ' reported optional learning schema admission' );
		iarf_lifecycle_tx_check( true === $transaction->rollback(), $operation . ' rollback did not close the connection' );
	}
} );
$tests[] = iarf_lifecycle_tx_case(
	'media_operations_admit_exact_required_and_optional_footprints',
	static function (): void {
		$footprints = array(
			'save_media_track'   => array( 'iarf_lms_courses', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_localizations', 'iarf_lms_syllabus', 'iarf_lms_attachments' ),
			'delete_media_track' => array( 'iarf_lms_courses', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_syllabus', 'iarf_lms_attachments' ),
		);
		foreach ( $footprints as $operation => $required ) {
			$census   = 'save_media_track' === $operation ? array_merge( $required, array( 'free_library_items', 'free_library_item_versions' ) ) : $required;
			$expected = array_map( static fn( string $suffix ): string => 'wp_' . $suffix, $census );
			foreach ( array( null, 'InnoDB', 'MyISAM' ) as $library_item_engine ) {
				foreach ( array( null, 'InnoDB', 'MyISAM' ) as $library_engine ) {
					$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
					if ( null !== $library_engine ) {
						$db->engines['wp_free_library_item_versions'] = $library_engine;
					}
					if ( null !== $library_item_engine ) {
						$db->engines['wp_free_library_items'] = $library_item_engine;
					}
					$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $db );
					$result      = $transaction->start( $operation );
					$refused     = 'save_media_track' === $operation && ( 'MyISAM' === $library_engine || 'MyISAM' === $library_item_engine );
					iarf_lifecycle_tx_check( $expected === $db->admission_queries[0]['bindings'], $operation . ' census differs' );
					iarf_lifecycle_tx_check( $refused ? is_wp_error( $result ) && 'course_transaction_schema_unavailable' === $result->get_error_code() : true === $result, $operation . ' optional Library engine admission differs' );
					if ( ! $refused ) {
						iarf_lifecycle_tx_check( true === $transaction->rollback(), $operation . ' cleanup failed' );
					}
				}
			}
			foreach ( $required as $suffix ) {
				foreach ( array( array( 'omit' => $suffix ), array( 'engine_overrides' => array( $suffix => 'MyISAM' ) ) ) as $options ) {
					$db     = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
					$result = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( $operation );
					iarf_lifecycle_tx_check( is_wp_error( $result ) && 'course_transaction_schema_unavailable' === $result->get_error_code(), $operation . ' admitted an unsafe required table' );
					iarf_lifecycle_tx_check( ! in_array( 'START TRANSACTION', $db->query_names( 'query' ), true ), $operation . ' started after schema refusal' );
				}
			}
		}
	}
);
$tests[] = iarf_lifecycle_tx_case( 'writer_operation_footprints_reject_missing_and_noninnodb_members', static function(): void {
	$footprints = array(
		'update_course' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages' ),
		'update_course_relationships' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_course_contributors', 'iarf_lms_enrollment' ),
		'update_source_course' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages' ),
		'update_source_syllabus' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_syllabus' ),
		'update_source_attachment' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_attachments' ),
		'update_syllabus' => array( 'iarf_lms_courses', 'iarf_lms_localizations', 'iarf_lms_media_tracks', 'iarf_lms_course_languages', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_syllabus_contributors', 'iarf_lms_media_sources' ),
	);
	foreach ( $footprints as $operation => $suffixes ) {
		$missing = 'wp_' . $suffixes[0];
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'omit' => $missing ) );
		$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( $operation );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), $operation . ' accepted a missing required table' );
		$query_names = $db->query_names( 'query' );
		$start_count = count( array_filter( $query_names, static function( $query ): bool { return 'START TRANSACTION' === $query; } ) );
		iarf_lifecycle_tx_check( 0 === $start_count, $operation . ' started after missing-table rejection' );

		$noninnodb = 'wp_' . $suffixes[ count( $suffixes ) - 1 ];
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'engine_overrides' => array( $noninnodb => 'MyISAM' ) ) );
		$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( $operation );
		$start_count = count( array_filter( $db->query_names( 'query' ), static function( $query ): bool { return 'START TRANSACTION' === $query; } ) );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && 'course_transaction_schema_unavailable' === $error->get_error_code(), $operation . ' accepted a non-InnoDB required table' );
		iarf_lifecycle_tx_check( 0 === $start_count, $operation . ' started after non-InnoDB rejection' );
	}
} );
$tests[] = iarf_lifecycle_tx_case( 'writer_operations_return_domain_start_errors', static function(): void {
	$errors = array(
		'update_course' => array( 'course_transaction_failed', 'Could not start the course update transaction.' ),
		'update_course_relationships' => array( 'course_transaction_failed', 'Could not start the course update transaction.' ),
		'update_source_course' => array( 'translation_source_transaction_failed', 'Could not start the source-text update transaction.' ),
		'update_source_syllabus' => array( 'translation_source_transaction_failed', 'Could not start the source-text update transaction.' ),
		'update_source_attachment' => array( 'translation_source_transaction_failed', 'Could not start the source-text update transaction.' ),
		'update_syllabus' => array( 'syllabus_transaction_failed', 'Could not start the syllabus update transaction.' ),
	);
	foreach ( $errors as $operation => $expected ) {
		$db = new IARF_Course_Lifecycle_Transaction_Test_DB( array( 'start_result' => false ) );
		$error = ( new IARF_LMS_Course_Lifecycle_Transaction( $db ) )->start( $operation );
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;
		$start_controls = count( array_filter( $db->query_names( 'query' ), static function( $query ): bool { return 'START TRANSACTION' === $query; } ) );
		$rollback_controls = count( array_filter( $db->query_names( 'query' ), static function( $query ): bool { return 'ROLLBACK AND NO CHAIN NO RELEASE' === $query; } ) );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && $expected[0] === $error->get_error_code(), $operation . ' start error code differs' );
		iarf_lifecycle_tx_check( is_wp_error( $error ) && $expected[1] === $error->get_error_message(), $operation . ' start error message differs' );
		iarf_lifecycle_tx_check( array( 'status' => 503, 'retryable' => true ) === $data, $operation . ' start cleanup flags differ' );
		iarf_lifecycle_tx_check( 1 === $start_controls && 1 === $rollback_controls, $operation . ' failed START cleanup controls differ' );
	}
} );

$passed = count( array_filter( $tests, static function( $test ): bool { return $test['passed']; } ) );
foreach ( $tests as $test ) {
	if ( ! $test['passed'] ) fwrite( STDERR, $test['name'] . ': ' . $test['detail'] . "\n" );
}
echo sprintf( "Course lifecycle transaction helper: %d passed, %d failed.\n", $passed, count( $tests ) - $passed );
exit( count( $tests ) === $passed ? 0 : 1 );
