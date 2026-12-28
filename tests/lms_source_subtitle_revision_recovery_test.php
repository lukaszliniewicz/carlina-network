<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Repository standalone test naming and WP host doubles.
/**
 * Exact source-subtitle recovery and portable transaction control acceptance.
 *
 * @package IARFNetworkTests
 */
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- The standalone host functions/classes accompany the strict database double.
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
/** Standalone WordPress host or strict recovery database fixture. */
final class WP_Error {
	/**
	 * Initialize the standalone WordPress error value.
	 *
	 * @param string $code Synthetic fixture input.
	 * @param string $message Synthetic fixture input.
	 * @param array  $data Synthetic fixture input.
	 * @return void Modeled fixture result.
	 */
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	/**
	 * Return the exact finite error code.
	 *
	 * @return string Modeled fixture result.
	 */
	public function get_error_code(): string {
		return $this->code; }
	/**
	 * Return the finite error message.
	 *
	 * @return string Modeled fixture result.
	 */
	public function get_error_message(): string {
		return $this->message; }
	/**
	 * Return structured status and reconciliation metadata.
	 *
	 * @return array Modeled fixture result.
	 */
	public function get_error_data(): array {
		return $this->data; }
}
/**
 * Recognize the standalone WordPress error value.
 *
 * @param mixed $value Synthetic fixture input.
 * @return bool Modeled fixture result.
 */
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }
/**
 * Model the WordPress absolute integer normalizer.
 *
 * @param mixed $value Synthetic fixture input.
 * @return int Modeled fixture result.
 */
function absint( $value ): int {
	return abs( (int) $value ); }
/**
 * Model the WordPress internal key normalizer.
 *
 * @param mixed $value Synthetic fixture input.
 * @return string Modeled fixture result.
 */
function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }

/** Standalone WordPress host or strict recovery database fixture. */
final class LMS_Source_Subtitle_Recovery_DB {
	/**
	 * WordPress table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/**
	 * Diagnostic from the latest database operation.
	 *
	 * @var string
	 */
	public string $last_error = '';
	/**
	 * Native-style result envelope from the latest SELECT query.
	 *
	 * @var mixed
	 */
	public $last_result = array();
	/**
	 * Current exact Network subtitle journal row.
	 *
	 * @var array
	 */
	public array $audit = array();
	/**
	 * Current canonical Network source fence.
	 *
	 * @var array
	 */
	public array $source = array();
	/**
	 * Independent immutable Library commit receipt.
	 *
	 * @var array|null
	 */
	public ?array $library_receipt = null;
	/**
	 * Independent Library version witness.
	 *
	 * @var array
	 */
	public array $version_witness = array(
		'id'   => 11,
		'hash' => 'independent Library predecessor',
	);
	/**
	 * Business writes and literal transaction controls.
	 *
	 * @var array
	 */
	public array $queries = array();
	/**
	 * Portable state proof SQL observed separately.
	 *
	 * @var array
	 */
	public array $probes = array();
	/**
	 * Ordered semantic reads and writes observed by the strict fixture.
	 *
	 * @var array
	 */
	public array $steps = array();
	/**
	 * Exact table names submitted for engine admission.
	 *
	 * @var array
	 */
	public array $admitted = array();
	/**
	 * Engine by exact fixture table name.
	 *
	 * @var array
	 */
	public array $engines = array();
	/**
	 * Fault modes keyed by finite control operation.
	 *
	 * @var array
	 */
	public array $control_faults = array();
	/**
	 * Native query result shape for the locked Library receipt absence check.
	 *
	 * @var string
	 */
	public string $locked_receipt_state = 'absent';
	/**
	 * Borrowed caller work untouched by the service.
	 *
	 * @var array
	 */
	public array $caller_sentinel = array();
	/**
	 * Finite business operation selected for fault injection.
	 *
	 * @var string
	 */
	public string $fault = '';
	/**
	 * Outcome of the selected business fault.
	 *
	 * @var string
	 */
	public string $mode = 'false';
	/**
	 * Whether the synthetic connection has an open transaction.
	 *
	 * @var bool
	 */
	public bool $active = false;
	/**
	 * Whether autocommit admission returns unknown.
	 *
	 * @var bool
	 */
	public bool $unknown = false;
	/**
	 * Current error suppression state.
	 *
	 * @var bool
	 */
	public bool $suppressed = false;
	/**
	 * Successful Network business writes.
	 *
	 * @var int
	 */
	public int $writes = 0;
	/**
	 * Unrecognized fixture database operations.
	 *
	 * @var int
	 */
	public int $unexpected = 0;
	/**
	 * Owned audit and source rollback preimage.
	 *
	 * @var array
	 */
	private array $snapshot = array();
	/**
	 * Exact pending random probe savepoint name.
	 *
	 * @var string
	 */
	private string $savepoint = '';
	/**
	 * Synthetic SHOW ERRORS code for missing savepoints.
	 *
	 * @var int|null
	 */
	private ?int $diagnostic = null;
	/**
	 * Initialize engines for the exact three-table recovery footprint.
	 *
	 * @return void Modeled fixture result.
	 */
	public function __construct() {
		foreach ( self::footprint() as $suffix ) {
			$this->engines[ $this->prefix . $suffix ] = 'InnoDB';
		}
	}
	/**
	 * Return the exact two-table recovery footprint.
	 *
	 * @return array Modeled fixture result.
	 */
	public static function footprint(): array {
		return array( 'iarf_lms_media_sources', 'iarf_lms_source_subtitle_revisions', 'free_library_lms_subtitle_revisions' );
	}
	/**
	 * Reject and count an unrecognized fixture database operation.
	 *
	 * @return never Modeled fixture result.
	 * @throws RuntimeException On a forbidden or injected fixture operation.
	 */
	private function reject(): never {
		++$this->unexpected;
		throw new RuntimeException( 'Unrecognized recovery fixture database operation.' );
	}
	/**
	 * Set probe error suppression and return its prior state.
	 *
	 * @param mixed $suppress Synthetic fixture input.
	 * @return bool Modeled fixture result.
	 */
	public function suppress_errors( $suppress = true ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = $suppress;
		return $previous;
	}
	/**
	 * Expand exact typed placeholders with checked argument counts.
	 *
	 * @param string $query Synthetic fixture input.
	 * @param mixed  ...$args Synthetic fixture input.
	 * @return string Modeled fixture result.
	 * @throws RuntimeException On a forbidden or injected fixture operation.
	 */
	public function prepare( string $query, ...$args ): string {
		$bindings = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
		$index    = 0;
		$sql      = preg_replace_callback(
			'/%([dsi])/',
			static function ( $placeholder ) use ( &$index, $bindings ): string {
				if ( ! array_key_exists( $index, $bindings ) ) {
					throw new RuntimeException( 'Missing fixture binding.' );
				}
				$value = $bindings[ $index++ ];
				if ( 'd' === $placeholder[1] ) {
					return (string) (int) $value;
				}
				if ( 'i' === $placeholder[1] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$query
		);
		if ( ! is_string( $sql ) || count( $bindings ) !== $index ) {
			$this->reject();
		}
		return $sql;
	}
	/**
	 * Return the fixture autocommit state for passive admission.
	 *
	 * @param string $query Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' !== $query ) {
			$this->reject();
		}
		$this->probes[]   = $query;
		$this->last_error = '';
		return $this->unknown ? null : 1;
	}
	/**
	 * Return engine rows only for the exact recovery admission query.
	 *
	 * @param string $query Synthetic fixture input.
	 * @return array Modeled fixture result.
	 */
	public function get_results( string $query ): array {
		if ( preg_match( '/^SELECT \* FROM wp_iarf_lms_source_subtitle_revisions WHERE course_id = (\d+) AND state = \'prepared\' AND prepared_at <= \'([^\']+)\' ORDER BY id ASC$/D', $query, $settle ) ) {
			$this->last_error = '';
			$due              = isset( $this->audit['course_id'], $this->audit['prepared_at'] )
				&& (int) $this->audit['course_id'] === (int) $settle[1]
				&& 'prepared' === ( $this->audit['state'] ?? '' )
				&& (string) $this->audit['prepared_at'] <= $settle[2];
			return $due ? array( $this->audit ) : array();
		}
		$expected = "SELECT TABLE_NAME AS table_name, ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('wp_iarf_lms_media_sources', 'wp_iarf_lms_source_subtitle_revisions', 'wp_free_library_lms_subtitle_revisions')";
		if ( $expected !== $query ) {
			$this->reject();
		}
		$this->admitted   = array_map( static fn( $suffix ) => 'wp_' . $suffix, self::footprint() );
		$this->last_error = '';
		$rows             = array();
		foreach ( $this->admitted as $table ) {
			if ( isset( $this->engines[ $table ] ) ) {
				$rows[] = (object) array(
					'table_name'   => $table,
					'table_engine' => $this->engines[ $table ],
				);
			}
		}
		return $rows;
	}
	/**
	 * Inject one configured business diagnostic or exception.
	 *
	 * @param string $operation Synthetic fixture input.
	 * @return bool Modeled fixture result.
	 * @throws RuntimeException On a forbidden or injected fixture operation.
	 */
	private function inject( string $operation ): bool {
		$this->last_error = '';
		if ( $operation !== $this->fault ) {
			return false;
		}
		if ( 'throw' === $this->mode ) {
			throw new RuntimeException( 'Synthetic recovery body exception.' );
		}
		if ( 'zero' !== $this->mode ) {
			$this->last_error = 'Synthetic recovery database failure.';
		}
		return true;
	}
	/**
	 * Read the locked journal or immutable Library receipt.
	 *
	 * @param string $query Synthetic fixture input.
	 * @param mixed  $output Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 * @throws RuntimeException On a forbidden or injected fixture operation.
	 */
	public function get_row( string $query, $output = ARRAY_A ) {
		$this->last_error = '';
		if ( ARRAY_A !== $output ) {
			$this->reject();
		}
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->probes[] = $query;
			if ( ! $this->suppressed || 1305 !== $this->diagnostic ) {
				$this->reject();
			}
			return array( 'Code' => 1305 );
		}
		if ( 'SELECT * FROM wp_iarf_lms_source_subtitle_revisions WHERE id=71 FOR UPDATE' === $query ) {
			if ( ! $this->active ) {
				$this->reject();
			}
			$this->steps[] = 'network_audit_lock';
			$injected      = $this->inject( 'audit_lookup' );
			return $injected && 'diagnostic' !== $this->mode ? null : ( $this->audit ? $this->audit : null );
		}
		$receipt_sql            = "SELECT item_id,predecessor_version_id,successor_version_id,expected_source_hash,new_source_hash,language_code,timeline_group,revision_key FROM wp_free_library_lms_subtitle_revisions WHERE revision_key='iarf-lms-srcsub:" . str_repeat( 'c', 64 ) . "'";
				$normalized_sql = preg_replace( '/\s+/', ' ', trim( $query ) );
		if ( $receipt_sql === $normalized_sql ) {
			$this->steps[] = 'idle_library_receipt_lookup';
			return $this->library_receipt;
		}
		$this->reject();
	}
	/**
	 * Execute finite controls, portable probes or the exact source CAS.
	 *
	 * @param string $query Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 * @throws RuntimeException On a forbidden or injected fixture operation.
	 */
	public function query( string $query ) {
		$this->last_error = '';
		if ( preg_match( '/^(SAVEPOINT|RELEASE SAVEPOINT) `(iarf_course_lifecycle_probe_[a-f0-9]{32})`$/D', $query, $probe ) ) {
			$this->probes[] = $query;
			if ( ! $this->suppressed ) {
				$this->reject();
			}
			if ( 'SAVEPOINT' === $probe[1] ) {
				$this->savepoint = $probe[2];
				return 0; }
			if ( $this->savepoint !== $probe[2] ) {
				$this->reject();
			}
			$this->savepoint = '';
			if ( $this->active ) {
				return 0;
			}
			$this->last_error = 'Synthetic missing savepoint.';
			$this->diagnostic = 1305;
			return false;
		}
		$names = array(
			'START TRANSACTION'                => 'START',
			'COMMIT AND NO CHAIN NO RELEASE'   => 'COMMIT',
			'ROLLBACK AND NO CHAIN NO RELEASE' => 'ROLLBACK',
		);
		if ( isset( $names[ $query ] ) ) {
			$operation       = $names[ $query ];
			$this->queries[] = $query;
			if ( 'START' === $operation ) {
				if ( $this->active ) {
					$this->reject();
				}
				$this->snapshot = array( $this->audit, $this->source );
				$this->active   = true;
			}
			$control_mode = $this->control_faults[ $operation ] ?? '';
			if ( '' !== $control_mode ) {
				$this->last_error = 'Synthetic recovery control failure.';
				if ( 'throw' === $control_mode ) {
					throw new RuntimeException( 'Synthetic recovery control exception.' );
				}
				if ( 'diagnostic' !== $control_mode ) {
					return false;
				}
			}
			if ( 'START' !== $operation ) {
				if ( 'ROLLBACK' === $operation && $this->active ) {
					list( $this->audit, $this->source ) = $this->snapshot;
				}
				$this->active = false;
			}
			return 0;
		}
		$library_receipt_sql = "SELECT revision_key FROM `wp_free_library_lms_subtitle_revisions` WHERE revision_key='iarf-lms-srcsub:" . str_repeat( 'c', 64 ) . "' LIMIT 1 FOR UPDATE";
		if ( $library_receipt_sql === $query ) {
			$this->queries[]   = $query;
			$this->steps[]     = 'locked_library_receipt_check';
			$this->last_result = array();
			switch ( $this->locked_receipt_state ) {
				case 'present':
					$this->last_result = array( (object) array( 'revision_key' => 'iarf-lms-srcsub:' . str_repeat( 'c', 64 ) ) );
					return 1;
				case 'count_string':
					return '0';
				case 'nonempty_rows':
					$this->last_result = array( (object) array( 'revision_key' => 'malformed-envelope' ) );
					return 0;
				case 'malformed_rows':
					$this->last_result = null;
					return 0;
				case 'query_error':
					$this->last_error = 'Synthetic locked receipt query failure.';
					return 0;
				case 'absent':
					return 0;
				default:
					$this->reject();
			}
		}
		$sql        = preg_replace( '/\s+/', ' ', trim( $query ) );
		$source_sql = "UPDATE wp_iarf_lms_media_sources SET updated_at = UTC_TIMESTAMP(), readiness_status='ready', source_hash='" . str_repeat( 'a', 64 ) . "' WHERE id=31 AND track_id=21 AND library_version_id=11 AND source_hash='" . str_repeat( 'a', 64 ) . "' AND readiness_status='processing'";
		if ( $source_sql !== $sql || ! $this->active ) {
			$this->reject();
		}
		$this->queries[] = $sql;
		$this->steps[]   = 'source_restore';
		$injected        = $this->inject( 'source_update' );
		if ( $injected ) {
			return 'diagnostic' === $this->mode ? 1 : ( 'zero' === $this->mode ? 0 : false );
		}
		if ( array(
			'id'                 => 31,
			'track_id'           => 21,
			'library_version_id' => 11,
			'source_hash'        => str_repeat( 'a', 64 ),
			'readiness_status'   => 'processing',
		) !== $this->source ) {
			return 0;
		}
		$this->source['readiness_status'] = 'ready';
		++$this->writes;
		return 1;
	}
	/**
	 * Apply the finite terminal journal transition under owned admission.
	 *
	 * @param string $table Synthetic fixture input.
	 * @param array  $data Synthetic fixture input.
	 * @param array  $where Synthetic fixture input.
	 * @return mixed Modeled fixture result.
	 */
	public function update( string $table, array $data, array $where ) {
		if ( 'wp_iarf_lms_source_subtitle_revisions' !== $table || array_keys( $data ) !== array( 'state', 'failure_code' ) || ! in_array( $data['state'], array( 'failed', 'cancelled' ), true ) || array(
			'id'    => 71,
			'state' => 'prepared',
		) !== $where || ! $this->active ) {
			$this->reject();
		}
		$injected = $this->inject( 'audit_update' );
		if ( $injected ) {
			return 'diagnostic' === $this->mode ? 1 : false;
		}
		if ( 'prepared' !== $this->audit['state'] ) {
			return 0;
		}
		$this->audit   = array_merge( $this->audit, $data );
		$this->steps[] = 'audit_transition';
		++$this->writes;
		return 1;
	}
}
/**
 * Require one recovery state or authority invariant.
 *
 * @param bool   $condition Synthetic fixture input.
 * @param string $message Synthetic fixture input.
 * @return void Modeled fixture result.
 * @throws RuntimeException On a forbidden or injected fixture operation.
 */
function recovery_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI assertion with no HTML consumer.
		throw new RuntimeException( 'Source subtitle recovery test failed: ' . $message );
	}
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-source-subtitle-revision-service.php';
$hash     = str_repeat( 'a', 64 );
$prepared = array(
	'id'                     => 71,
	'request_hash'           => str_repeat( 'b', 64 ),
	'library_revision_key'   => 'iarf-lms-srcsub:' . str_repeat( 'c', 64 ),
	'library_item_id'        => 9,
	'predecessor_version_id' => 11,
	'expected_source_hash'   => $hash,
	'source_language_code'   => 'en',
	'timeline_group'         => 'original',
	'media_source_id'        => 31,
	'track_id'               => 21,
);
$source   = array(
	'id'                 => 31,
	'track_id'           => 21,
	'library_version_id' => 11,
	'source_hash'        => $hash,
	'readiness_status'   => 'processing',
);
$service  = new IARF_LMS_Source_Subtitle_Revision_Service();
$recover  = new ReflectionMethod( $service, 'recover_definitive_library_failure' );
$recover->setAccessible( true );
$abort = new ReflectionMethod( $service, 'recover_pre_library_abort' );
$abort->setAccessible( true );
$cases = array(
	array(
		'name'  => 'healthy_failed',
		'state' => 'failed',
	),
	array(
		'name'  => 'healthy_cancelled',
		'state' => 'cancelled',
	),
	array(
		'name'   => 'active',
		'code'   => 'course_transaction_active',
		'status' => 409,
	),
	array(
		'name'   => 'unknown',
		'code'   => 'course_transaction_state_unknown',
		'status' => 503,
	),
	array(
		'name'   => 'committed_replay',
		'edit'   => 'committed',
		'code'   => 'source_subtitle_recovery_conflict',
		'status' => 409,
	),
	array(
		'name'   => 'failed_terminal_conflict',
		'edit'   => 'failed',
		'code'   => 'source_subtitle_recovery_conflict',
		'status' => 409,
	),
	array(
		'name'   => 'cancelled_terminal_conflict',
		'edit'   => 'cancelled',
		'code'   => 'source_subtitle_recovery_conflict',
		'status' => 409,
	),
	array(
		'name'   => 'audit_dirty',
		'fault'  => 'audit_lookup',
		'mode'   => 'diagnostic',
		'code'   => 'source_subtitle_recovery_failed',
		'status' => 503,
	),
	array(
		'name'            => 'library_receipt_present',
		'locked_receipt'  => 'present',
		'receipt_refusal' => true,
		'code'            => 'source_subtitle_reconciliation_pending',
		'status'          => 503,
	),
	array(
		'name'            => 'library_receipt_count_malformed',
		'locked_receipt'  => 'count_string',
		'receipt_refusal' => true,
		'code'            => 'source_subtitle_reconciliation_pending',
		'status'          => 503,
	),
	array(
		'name'            => 'library_receipt_envelope_nonempty',
		'locked_receipt'  => 'nonempty_rows',
		'receipt_refusal' => true,
		'code'            => 'source_subtitle_reconciliation_pending',
		'status'          => 503,
	),
	array(
		'name'            => 'library_receipt_envelope_malformed',
		'locked_receipt'  => 'malformed_rows',
		'receipt_refusal' => true,
		'code'            => 'source_subtitle_reconciliation_pending',
		'status'          => 503,
	),
	array(
		'name'            => 'library_receipt_query_error',
		'locked_receipt'  => 'query_error',
		'receipt_refusal' => true,
		'code'            => 'source_subtitle_reconciliation_pending',
		'status'          => 503,
	),
	array(
		'name'   => 'source_dirty',
		'fault'  => 'source_update',
		'mode'   => 'diagnostic',
		'code'   => 'source_subtitle_recovery_failed',
		'status' => 503,
	),
	array(
		'name'   => 'source_clean_conflict',
		'fault'  => 'source_update',
		'mode'   => 'zero',
		'code'   => 'source_subtitle_recovery_conflict',
		'status' => 409,
	),
	array(
		'name'   => 'audit_update_dirty',
		'fault'  => 'audit_update',
		'mode'   => 'diagnostic',
		'code'   => 'source_subtitle_recovery_failed',
		'status' => 503,
	),
	array(
		'name'   => 'body_throw',
		'fault'  => 'audit_update',
		'mode'   => 'throw',
		'code'   => 'source_subtitle_recovery_failed',
		'status' => 503,
	),
);
foreach ( array( 'false', 'throw', 'diagnostic' ) as $control_mode ) {
	foreach ( array( false, true ) as $uncertain ) {
		$cases[] = array(
			'name'            => 'start_' . $control_mode . ( $uncertain ? '_uncertain' : '' ),
			'controls'        => array( 'START' => $control_mode ) + ( $uncertain ? array( 'ROLLBACK' => 'false' ) : array() ),
			'code'            => 'source_subtitle_recovery_transaction_failed',
			'status'          => 503,
			'uncertain_start' => $uncertain,
		);
	}
	$cases[] = array(
		'name'      => 'commit_' . $control_mode,
		'controls'  => array( 'COMMIT' => $control_mode ),
		'code'      => 'source_subtitle_recovery_failed',
		'status'    => 503,
		'committed' => 'diagnostic' === $control_mode,
	);
	foreach ( array( 'conflict', 'body' ) as $trigger ) {
		$cases[] = array(
			'name'            => 'rollback_' . $control_mode . '_' . $trigger,
			'controls'        => array( 'ROLLBACK' => $control_mode ),
			'fault'           => 'body' === $trigger ? 'audit_update' : '',
			'mode'            => 'false',
			'edit'            => 'conflict' === $trigger ? 'conflict' : '',
			'code'            => 'source_subtitle_recovery_rollback_failed',
			'status'          => 503,
			'uncertain_abort' => true,
			'partial'         => 'body' === $trigger && 'diagnostic' !== $control_mode,
		);
	}
}
foreach ( LMS_Source_Subtitle_Recovery_DB::footprint() as $suffix ) {
	foreach ( array( 'missing', 'MyISAM' ) as $engine ) {
		$cases[] = array(
			'name'   => $engine . ':' . $suffix,
			'table'  => $suffix,
			'engine' => $engine,
			'code'   => 'course_transaction_schema_unavailable',
			'status' => 503,
		);
	}
}
foreach ( $cases as $case ) {
	$db                       = new LMS_Source_Subtitle_Recovery_DB();
	$db->audit                = $prepared + array( 'state' => 'prepared' );
	$db->source               = $source;
	$db->fault                = $case['fault'] ?? '';
	$db->mode                 = $case['mode'] ?? 'false';
	$db->control_faults       = $case['controls'] ?? array();
	$db->locked_receipt_state = $case['locked_receipt'] ?? 'absent';
	if ( 'active' === $case['name'] ) {
		$db->active          = true;
		$db->caller_sentinel = array(
			'id'    => 9001,
			'value' => 'borrowed caller work',
		); }
	if ( 'unknown' === $case['name'] ) {
		$db->unknown = true;
	}
	if ( 'committed' === ( $case['edit'] ?? '' ) ) {
		$db->audit           = array_merge(
			$db->audit,
			array(
				'state'                      => 'committed',
				'successor_version_id'       => 12,
				'new_source_hash'            => str_repeat( 'd', 64 ),
				'resulting_content_revision' => 8,
				'failure_code'               => '',
				'library_committed_at'       => '2026-10-05 12:00:00',
				'committed_at'               => '2026-10-05 12:00:00',
			)
		);
		$db->source          = array_merge(
			$db->source,
			array(
				'library_version_id' => 12,
				'source_hash'        => str_repeat( 'd', 64 ),
				'readiness_status'   => 'ready',
			)
		);
		$db->library_receipt = array(
			'item_id'                => 9,
			'predecessor_version_id' => 11,
			'successor_version_id'   => 12,
			'expected_source_hash'   => $hash,
			'new_source_hash'        => str_repeat( 'd', 64 ),
			'language_code'          => 'en',
			'timeline_group'         => 'original',
			'revision_key'           => $prepared['library_revision_key'],
		);
		$db->version_witness = array(
			'id'               => 12,
			'predecessor_id'   => 11,
			'hash'             => str_repeat( 'd', 64 ),
			'readiness_status' => 'ready',
		);
	}
	if ( in_array( $case['edit'] ?? '', array( 'failed', 'cancelled' ), true ) ) {
		$db->audit['state']             = $case['edit'];
		$db->audit['failure_code']      = 'failed' === $case['edit'] ? 'lms_source_subtitle_revision_identity_invalid' : 'authorization_source_subtitle_grant_required';
		$db->source['readiness_status'] = 'ready';
	}

	if ( 'conflict' === ( $case['edit'] ?? '' ) ) {
		$db->audit['request_hash'] = str_repeat( 'e', 64 );
	}
	if ( isset( $case['table'] ) ) {
		if ( 'missing' === $case['engine'] ) {
			unset( $db->engines[ 'wp_' . $case['table'] ] );
		} else {
			$db->engines[ 'wp_' . $case['table'] ] = $case['engine'];
		}
	}
	$before         = array( $db->audit, $db->source );
	$witness_before = array( $db->library_receipt, $db->version_witness, $db->caller_sentinel );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
	$GLOBALS['wpdb'] = $db;
	$value           = 'healthy_failed' === $case['name'] ? $recover->invoke( $service, $prepared, 'lms_source_subtitle_revision_identity_invalid' ) : $abort->invoke( $service, $prepared, 'authorization_source_subtitle_grant_required', $case['state'] ?? 'failed' );
	if ( isset( $case['code'] ) ) {
		recovery_assert( is_wp_error( $value ) && $case['code'] === $value->get_error_code() && $case['status'] === $value->get_error_data()['status'], $case['name'] . ': exact finite error.' );
		if ( isset( $case['uncertain_start'] ) ) {
			$expected = array(
				'status'    => 503,
				'retryable' => ! $case['uncertain_start'],
			);
			if ( $case['uncertain_start'] ) {
				$expected += array(
					'rollback_failed'         => true,
					'reconciliation_required' => true,
				);
			}
			recovery_assert( $expected === $value->get_error_data() && $db->active === $case['uncertain_start'], $case['name'] . ': start cleanup metadata and state.' );
		}
		if ( $case['uncertain_abort'] ?? false ) {
			recovery_assert(
				array(
					'status'                  => 503,
					'retryable'               => false,
					'rollback_failed'         => true,
					'reconciliation_required' => true,
				) === $value->get_error_data() && ( 'diagnostic' !== $db->control_faults['ROLLBACK'] ) === $db->active,
				$case['name'] . ': checked abort uncertainty.'
			);
		}
		if ( $case['receipt_refusal'] ?? false ) {
			recovery_assert(
				array( $db->audit, $db->source ) === $before && 0 === $db->writes && ! $db->active
				&& 'network_audit_lock' === $db->steps[0] && 'locked_library_receipt_check' === $db->steps[1]
				&& 'ROLLBACK AND NO CHAIN NO RELEASE' === $db->queries[2],
				$case['name'] . ': any non-exact absence refuses before source or audit writes and rolls back the owned transaction.'
			);
		}
		if ( in_array( $case['name'], array( 'active', 'unknown' ), true ) || isset( $case['table'] ) ) {
			recovery_assert( array() === $db->queries && 0 === $db->writes, $case['name'] . ': no controls or DML on failed admission.' );
		}
		if ( 'active' === $case['name'] ) {
			recovery_assert( $db->active, 'Caller transaction remains active.' );
		}
		if ( $case['committed'] ?? false ) {
			recovery_assert( ! $db->active && 'failed' === $db->audit['state'] && 'ready' === $db->source['readiness_status'], 'Diagnostic COMMIT remains committed despite checked failure.' );
		} elseif ( $case['partial'] ?? false ) {
			recovery_assert( $db->active && 'prepared' === $db->audit['state'] && 'ready' === $db->source['readiness_status'], 'Failed rollback retains partial state without fabricated preimage.' );
		} else {
			recovery_assert( array( $db->audit, $db->source ) === $before, $case['name'] . ': unchanged or verified rollback preimage.' );
		}
	} else {
		recovery_assert( true === $value && ! $db->active && $case['state'] === $db->audit['state'] && 'ready' === $db->source['readiness_status'], $case['name'] . ': atomic exact source/journal recovery.' );
		recovery_assert( ( 'healthy_failed' === $case['name'] ? 'lms_source_subtitle_revision_identity_invalid' : 'authorization_source_subtitle_grant_required' ) === $db->audit['failure_code'], 'Exact audit failure classification retained.' );
		recovery_assert( array( 'START TRANSACTION', $db->queries[1], $db->queries[2], 'COMMIT AND NO CHAIN NO RELEASE' ) === $db->queries, 'Checked controls surround the locked receipt absence proof and exact source write.' );
		recovery_assert( array( 'network_audit_lock', 'locked_library_receipt_check', 'source_restore', 'audit_transition' ) === $db->steps, 'Locked Library absence precedes source restoration and terminal journal mutation.' );
	}
	recovery_assert( 0 === $db->unexpected && ! $db->suppressed && array( $db->library_receipt, $db->version_witness, $db->caller_sentinel ) === $witness_before, $case['name'] . ': strict SQL, suppression, caller and independent Library witness preservation.' );
}
$db         = new LMS_Source_Subtitle_Recovery_DB();
$db->audit  = $prepared + array( 'state' => 'prepared' );
$db->source = $source;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
$GLOBALS['wpdb'] = $db;
$lookup          = new ReflectionMethod( $service, 'library_receipt_for_revision_key' );
$lookup->setAccessible( true );
$earlier_absence = $lookup->invoke( $service, $prepared );
recovery_assert( false === $earlier_absence && array( 'idle_library_receipt_lookup' ) === $db->steps, 'Earlier idle receipt lookup confirms only the original absence.' );
$db->locked_receipt_state = 'present';
$before                   = array( $db->audit, $db->source );
$raced_recovery           = $abort->invoke( $service, $prepared, 'authorization_source_subtitle_grant_required', 'cancelled' );
recovery_assert(
	is_wp_error( $raced_recovery ) && 'source_subtitle_reconciliation_pending' === $raced_recovery->get_error_code()
	&& 503 === $raced_recovery->get_error_data()['status'] && array( $db->audit, $db->source ) === $before
	&& 0 === $db->writes && ! $db->active
	&& array( 'idle_library_receipt_lookup', 'network_audit_lock', 'locked_library_receipt_check' ) === $db->steps
	&& 'ROLLBACK AND NO CHAIN NO RELEASE' === $db->queries[2],
	'Receipt committed after earlier idle absence is detected under the Network lock and retained for reconciliation.'
);
$db         = new LMS_Source_Subtitle_Recovery_DB();
$db->audit  = $prepared + array( 'state' => 'prepared' );
$db->source = $source;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
$GLOBALS['wpdb'] = $db;
$lookup          = new ReflectionMethod( $service, 'library_receipt_for_revision_key' );
$lookup->setAccessible( true );
$unknown = $lookup->invoke( $service, $prepared );
recovery_assert( false === $unknown && 'processing' === $db->source['readiness_status'] && 'prepared' === $db->audit['state'], 'Unknown Library outcome retains the exact source fence.' );
$db->library_receipt = array(
	'item_id'                => 9,
	'predecessor_version_id' => 11,
	'successor_version_id'   => 12,
	'expected_source_hash'   => $hash,
	'new_source_hash'        => str_repeat( 'd', 64 ),
	'language_code'          => 'en',
	'timeline_group'         => 'original',
	'revision_key'           => $prepared['library_revision_key'],
);
$committed           = $lookup->invoke( $service, $prepared );
recovery_assert( is_array( $committed ) && 12 === $committed['new_version_id'] && ! array_key_exists( 'source_value', $committed ), 'Same-key receipt safely resumes without storage data.' );
$definitive = new ReflectionMethod( $service, 'is_definitive_library_error' );
$definitive->setAccessible( true );
recovery_assert( true === $definitive->invoke( $service, new WP_Error( 'bad_upload', '', array( 'status' => 422 ) ) ), 'Definitive rejection remains classified recoverable.' );
recovery_assert( false === $definitive->invoke( $service, new WP_Error( 'timeout', '', array( 'status' => 503 ) ) ), 'Ambiguous Library outcome remains fail-closed.' );
// An interrupted correction with no Library receipt is cancelled on the next read, and its predecessor fence is restored.
$settle_db         = new LMS_Source_Subtitle_Recovery_DB();
$settle_db->audit  = $prepared + array( 'state' => 'prepared', 'course_id' => 5, 'prepared_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ), 'actor_user_id' => 29 );
$settle_db->source = $source;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
$GLOBALS['wpdb'] = $settle_db;
$settled         = $service->settle_interrupted_replacements( 5 );
recovery_assert( true === $settled && 0 === $settle_db->unexpected && ! $settle_db->suppressed, 'settling an interrupted correction without a receipt did not complete cleanly' );
recovery_assert( 'cancelled' === $settle_db->audit['state'] && 'ready' === $settle_db->source['readiness_status'] && $hash === $settle_db->source['source_hash'], 'settling without a receipt did not restore the predecessor fence and cancel the journal row' );
// A journal row younger than the settlement window may belong to a request still in its Library call, so it is left alone.
$young_db         = new LMS_Source_Subtitle_Recovery_DB();
$young_db->audit  = $prepared + array( 'state' => 'prepared', 'course_id' => 5, 'prepared_at' => gmdate( 'Y-m-d H:i:s' ), 'actor_user_id' => 29 );
$young_db->source = $source;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
$GLOBALS['wpdb'] = $young_db;
$young_before    = array( $young_db->audit, $young_db->source );
recovery_assert( true === $service->settle_interrupted_replacements( 5 ) && $young_before === array( $young_db->audit, $young_db->source ) && 0 === $young_db->writes, 'a correction younger than the settlement window was settled' );
echo 'Source subtitle recovery behavior test passed (' . count( $cases ) . " cases plus locked-race and retained receipt/classification checks; synthetic double, not native DB evidence).\n";
