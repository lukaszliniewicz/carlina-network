<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Repository test naming and standalone WP stubs.
/**
 * Actual source-subtitle finalizer acceptance with a synthetic transactional WPDB double.
 *
 * @package IARFNetworkTests
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone WP function/class stubs coexist with the owned database double.
declare(strict_types=1);

// Synthetic transactional WPDB double. Runs the repository method unchanged.
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
/** Minimal standalone WordPress error value. */
final class WP_Error {
	/**
	 * Initialize the synthetic fixture.
	 *
	 * @param string $code Synthetic test argument.
	 * @param string $message Synthetic test argument.
	 * @param array  $data Synthetic test argument.
	 */
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	/**
	 * Return the error code.
	 *
	 * @return mixed Modeled result.
	 */
	public function get_error_code(): string {
		return $this->code; }
	/**
	 * Return the structured error data.
	 *
	 * @return mixed Modeled result.
	 */
	public function get_error_data(): array {
		return $this->data; }
}
/**
 * Recognize the standalone error value.
 *
 * @param mixed $value Synthetic test argument.
 * @return mixed Modeled result.
 */
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error; }
/**
 * Provide the WordPress integer normalizer.
 *
 * @param mixed $value Synthetic test argument.
 * @return mixed Modeled result.
 */
function absint( $value ): int {
	return abs( (int) $value ); }
/**
 * Provide the WordPress key normalizer.
 *
 * @param mixed $value Synthetic test argument.
 * @return mixed Modeled result.
 */
function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
/**
 * Provide a deterministic committed timestamp.
 *
 * @param mixed $type Synthetic test argument.
 * @param mixed $gmt Synthetic test argument.
 * @return mixed Modeled result.
 */
function current_time( $type, $gmt = false ): string {
	unset( $type, $gmt );
	return '2026-10-05 12:00:00'; }

/** Transaction-aware synthetic database for actual finalizer calls. */
final class LMS_Source_Subtitle_Finalization_DB {
	/**
	 * Synthetic prefix state.
	 *
	 * @var mixed
	 */
	public string $prefix = 'wp_';
	/**
	 * Synthetic last error state.
	 *
	 * @var mixed
	 */
	public string $last_error = '';
	public int $legacy_demotions = 0;
	/**
	 * Synthetic network state.
	 *
	 * @var mixed
	 */
	public array $network;
	/**
	 * Synthetic library state.
	 *
	 * @var mixed
	 */
	public array $library;
	/**
	 * Synthetic events state.
	 *
	 * @var mixed
	 */
	public array $events = array();
	/**
	 * Synthetic snapshot state.
	 *
	 * @var mixed
	 */
	private ?array $snapshot = null;
	/**
	 * Synthetic library writes state.
	 *
	 * @var mixed
	 */
	public int $library_writes = 1;
	/**
	 * Synthetic connection transaction state.
	 *
	 * @var bool
	 */
	public bool $active = false;
	/**
	 * Synthetic unknown entry state.
	 *
	 * @var bool
	 */
	public bool $unknown = false;
	/**
	 * Current error suppression.
	 *
	 * @var bool
	 */
	public bool $suppressed = false;
	/**
	 * Independently observed probe SQL.
	 *
	 * @var array
	 */
	public array $probes = array();
	/**
	 * Exact admitted table names.
	 *
	 * @var array
	 */
	public array $admitted = array();
	/**
	 * Synthetic engines by exact table name.
	 *
	 * @var array
	 */
	public array $engines = array();
	/**
	 * Literal owned controls.
	 *
	 * @var array
	 */
	public array $controls = array();
	/**
	 * Independently injected control failures.
	 *
	 * @var array
	 */
	public array $control_faults = array();
	/**
	 * Unrelated borrowed caller sentinel.
	 *
	 * @var array
	 */
	public array $caller_sentinel = array();
	/**
	 * Unexpected SQL operation count.
	 *
	 * @var int
	 */
	public int $unexpected = 0;
	/**
	 * Last random savepoint name.
	 *
	 * @var string
	 */
	private string $savepoint = '';
	/**
	 * Synthetic savepoint error diagnostic.
	 *
	 * @var int|null
	 */
	private ?int $diagnostic = null;
	/**
	 * Initialize the synthetic fixture.
	 *
	 * @param string $fault Synthetic test argument.
	 * @param string $fault_mode Synthetic test argument.
	 */
	public function __construct( public string $fault = '', public string $fault_mode = 'false' ) {
		foreach ( self::footprint() as $suffix ) {
			$this->engines[ $this->prefix . $suffix ] = 'InnoDB';
		}
		$old_hash      = str_repeat( 'a', 64 );
		$audit         = array(
			'id'                         => 71,
			'course_id'                  => 5,
			'track_id'                   => 21,
			'media_source_id'            => 31,
			'library_item_id'            => 9,
			'predecessor_version_id'     => 11,
			'expected_source_hash'       => $old_hash,
			'request_hash'               => str_repeat( 'b', 64 ),
			'source_language_code'       => 'en',
			'timeline_group'             => 'original',
			'library_revision_key'       => 'iarf-lms-srcsub:' . str_repeat( 'c', 64 ),
			'state'                      => 'prepared',
			'successor_version_id'       => null,
			'new_source_hash'            => '',
			'resulting_content_revision' => null,
		);
		$this->network = array(
			'audit'         => array( 71 => $audit ),
			'sources'       => array(
				31 => array(
					'id'                 => 31,
					'track_id'           => 21,
					'library_version_id' => 11,
					'source_hash'        => $old_hash,
					'readiness_status'   => 'processing',
				),
			),
			'courses'       => array(
				5 => array(
					'id'                => 5,
					'content_revision'  => 7,
					'publication_state' => 'published',
					'sync_state'        => 'synced',
				),
			),
			'tracks'        => array(
				21 => array(
					'id'               => 21,
					'course_id'        => 5,
					'entity_type'      => 'syllabus',
					'entity_id'        => 41,
					'role'             => 'subtitle',
					'language_code'    => 'en',
					'timeline_group'   => 'original',
					'source_hash'      => $old_hash,
					'readiness_status' => 'ready',
				),
				22 => array(
					'id'               => 22,
					'course_id'        => 5,
					'entity_type'      => 'syllabus',
					'entity_id'        => 41,
					'role'             => 'subtitle',
					'language_code'    => 'pl',
					'timeline_group'   => 'original',
					'source_hash'      => $old_hash,
					'readiness_status' => 'ready',
				),
				23 => array(
					'id'               => 23,
					'course_id'        => 5,
					'entity_type'      => 'lesson',
					'entity_id'        => 45,
					'role'             => 'subtitle',
					'language_code'    => 'de',
					'timeline_group'   => 'independent',
					'source_hash'      => $old_hash,
					'readiness_status' => 'ready',
				),
			),
			'localizations' => array(
				51 => array(
					'id'              => 51,
					'course_id'       => 5,
					'language_code'   => 'pl',
					'source_hash'     => $old_hash,
					'is_stale'        => 0,
					'workflow_status' => 'ready',
				),
				52 => array(
					'id'              => 52,
					'course_id'       => 6,
					'language_code'   => 'pl',
					'source_hash'     => $old_hash,
					'is_stale'        => 0,
					'workflow_status' => 'ready',
				),
			),
			'syllabus'      => array(
				41 => array(
					'id'                  => 41,
					'course_id'           => 5,
					'subtitle_version_id' => 11,
				),
				42 => array(
					'id'                  => 42,
					'course_id'           => 6,
					'subtitle_version_id' => 11,
				),
			),
		);
		// Already independently committed before Network starts its transaction.
		$this->library = array(
			'receipt'         => array(
				'revision_key'           => $audit['library_revision_key'],
				'new_version_id'         => 12,
				'predecessor_version_id' => 11,
				'new_source_hash'        => str_repeat( 'd', 64 ),
			),
			'version_witness' => array(
				'item_id'        => 9,
				'version_id'     => 12,
				'state'          => 'ready',
				'predecessor_id' => 11,
			),
		);
	}
	/**
	 * Exact finalization footprint.
	 *
	 * @return array Required suffixes.
	 */
	public static function footprint(): array {
		return array( 'iarf_lms_media_sources', 'iarf_lms_media_tracks', 'iarf_lms_localizations', 'iarf_lms_syllabus', 'iarf_lms_courses', 'iarf_lms_source_subtitle_revisions' );
	}
	/**
	 * Model error suppression around portable probes.
	 *
	 * @param bool $suppress Desired suppression.
	 * @return bool Previous suppression.
	 */
	public function suppress_errors( $suppress = true ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = $suppress;
		return $previous;
	}
	/**
	 * Admit exactly the finite transactional footprint.
	 *
	 * @param string $sql Prepared schema inspection.
	 * @return array Engine rows.
	 * @throws RuntimeException On an unexpected fixture query.
	 */
	public function get_results( string $sql ): array {
		if ( preg_match( '/^SELECT \* FROM wp_iarf_lms_source_subtitle_revisions WHERE course_id = (\d+) AND state = \'prepared\' AND prepared_at <= \'([^\']+)\' ORDER BY id ASC$/D', $sql, $settle ) ) {
			$this->last_error = '';
			$due              = array();
			foreach ( $this->network['audit'] as $row ) {
				if ( (int) $row['course_id'] === (int) $settle[1] && 'prepared' === $row['state'] && isset( $row['prepared_at'] ) && (string) $row['prepared_at'] <= $settle[2] ) {
					$due[] = $row;
				}
			}
			return $due;
		}
		if ( ! preg_match( '/^SELECT TABLE_NAME AS table_name, ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME IN \((.+)\)$/D', $sql, $schema_match ) ) {
			++$this->unexpected;
			throw new RuntimeException( 'Unexpected schema query.' ); }
		preg_match_all( "/'([^']+)'/", $schema_match[1], $names );
		$this->admitted = $names[1];
		if ( array_map( static fn( $suffix ) => 'wp_' . $suffix, self::footprint() ) !== $this->admitted ) {
			throw new RuntimeException( 'Unexpected admission footprint.' );
		}
		$this->last_error = '';
		$rows             = array();
		foreach ( $this->admitted as $name ) {
			if ( isset( $this->engines[ $name ] ) ) {
				$rows[] = (object) array(
					'table_name'   => $name,
					'table_engine' => $this->engines[ $name ],
				);
			}
		}
		return $rows;
	}
	/**
	 * Expand placeholders for deterministic SQL matching.
	 *
	 * @param string $sql Synthetic test argument.
	 * @param mixed  ...$args Synthetic test argument.
	 * @return mixed Modeled result.
	 * @throws RuntimeException On an unexpected or injected fixture operation.
	 */
	public function prepare( string $sql, ...$args ): string {
		$bindings = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
		$i        = 0;
		$prepared = preg_replace_callback(
			'/%[dsi]/',
			static function ( $m ) use ( $bindings, &$i ) {
				if ( ! array_key_exists( $i, $bindings ) ) {
					throw new RuntimeException( 'Missing SQL binding.' );
				}
				$value = $bindings[ $i++ ];
				if ( '%i' === $m[0] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return '%d' === $m[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$sql
		);
		if ( ! is_string( $prepared ) || count( $bindings ) !== $i ) {
			throw new RuntimeException( 'Unexpected SQL bindings.' );
		}
		return $prepared;
	}
	/**
	 * Inject one configured database outcome.
	 *
	 * @param string $op Synthetic test argument.
	 * @return mixed Modeled result.
	 * @throws RuntimeException On an unexpected or injected fixture operation.
	 */
	private function fault( string $op ): bool {
		$this->last_error = '';
		if ( $op !== $this->fault ) {
			return false;
		}
		$this->last_error = str_starts_with( $this->fault_mode, 'revision_' ) || in_array( $this->fault_mode, array( 'false_empty', 'zero', 'two', 'wrong_id', 'wrong_course', 'malformed', 'missing', 'wrong_shape', 'fractional_id', 'leading_zero_id', 'malformed_id', 'missing_course', 'invalid_revision' ), true ) ? '' : 'Synthetic database failure at ' . $op;
		if ( 'whitespace' === $this->fault_mode ) {
			$this->last_error = ' ';
		}
		$this->events[] = array(
			'operation'  => $op,
			'failure'    => true,
			'last_error' => $this->last_error,
		);
		if ( 'throw' === $this->fault_mode ) {
			throw new RuntimeException( 'Synthetic owned body exception.' );
		}
		return true;
	}
	/**
	 * Return the configured synthetic write outcome.
	 *
	 * @return mixed Modeled result.
	 */
	private function fault_return() {
		return match ( $this->fault_mode ) {
			'zero'=>0, 'two'=>2, 'diagnostic'=>1, 'whitespace'=>1, default=>false }; }
	/**
	 * Execute a modeled write or transaction command.
	 *
	 * @param string $sql Synthetic test argument.
	 * @return mixed Modeled result.
	 * @throws RuntimeException If the fixture or assertion contract is violated.
	 */
	public function query( string $sql ) {
		$sql              = preg_replace( '/\s+/', ' ', trim( $sql ) );
		$this->last_error = '';
		if ( preg_match( '/^UPDATE wp_iarf_lms_media_tracks SET updated_at = CASE WHEN readiness_status=\'draft\' THEN updated_at ELSE UTC_TIMESTAMP\(\) END, readiness_status=\'draft\' WHERE course_id=\d+ AND entity_type=\'[^\']*\' AND entity_id=\d+ AND role=\'subtitle\' AND language_code<>\'[^\']*\' AND timeline_group=\'[^\']*\' AND \(source_hash=\'\' OR CHAR_LENGTH\(source_hash\)<>64\)$/D', $sql ) ) {
			++$this->legacy_demotions;
			return 0;
		}
		if ( preg_match( '/^(SAVEPOINT|RELEASE SAVEPOINT) `(iarf_course_lifecycle_probe_[a-f0-9]{32})`$/D', $sql, $probe ) ) {
			$this->probes[] = $sql;
			if ( ! $this->suppressed ) {
				throw new RuntimeException( 'Probe errors must be suppressed.' );
			}
			if ( 'SAVEPOINT' === $probe[1] ) {
				$this->savepoint = $probe[2];
				return 0; }
			if ( $this->savepoint !== $probe[2] ) {
				throw new RuntimeException( 'Probe name mismatch.' );
			}
			$this->savepoint = '';
			if ( $this->active ) {
				return 0;
			}
			$this->last_error = 'Synthetic missing savepoint.';
			$this->diagnostic = 1305;
			return false;
		}
		$control_names = array(
			'START TRANSACTION'                => 'START TRANSACTION',
			'COMMIT AND NO CHAIN NO RELEASE'   => 'COMMIT',
			'ROLLBACK AND NO CHAIN NO RELEASE' => 'ROLLBACK',
		);
		if ( isset( $control_names[ $sql ] ) ) {
			$operation        = $control_names[ $sql ];
			$this->controls[] = $sql;
			$this->events[]   = array( 'operation' => $operation );
			$control_mode     = $this->control_faults[ $operation ] ?? ( $operation === $this->fault ? $this->fault_mode : '' );
			if ( 'START TRANSACTION' === $operation ) {
				if ( $this->active ) {
					throw new RuntimeException( 'Nested transaction not admitted.' );
				}
				$this->snapshot = $this->network;
				$this->active   = true;
			}
			if ( '' !== $control_mode ) {
				$this->last_error = 'Synthetic control failure.';
				$this->events[]   = array(
					'operation' => $operation,
					'failure'   => true,
				);
				if ( 'throw' === $control_mode ) {
					throw new RuntimeException( 'Synthetic control exception.' );
				}
				if ( 'diagnostic' !== $control_mode ) {
					return false;
				}
			}
			if ( 'START TRANSACTION' !== $operation ) {
				if ( 'ROLLBACK' === $operation && $this->active ) {
					$this->network = $this->snapshot;
				}
				$this->active   = false;
				$this->snapshot = null;
			}
			return 0;
		}
		if ( str_starts_with( $sql, 'UPDATE wp_iarf_lms_media_sources ' ) ) {
			$op             = 'source_update';
			$this->events[] = array(
				'operation' => $op,
				'sql'       => $sql,
			);
			if ( $this->fault( $op ) ) {
				return $this->fault_return();
			}
			preg_match( "/library_version_id = (\d+), source_hash = '([a-f0-9]+)'.*WHERE id = (\d+) AND track_id = (\d+) AND library_version_id = (\d+) AND source_hash = '([a-f0-9]+)'/", $sql, $m );
			if ( ! $m ) {
				throw new RuntimeException( 'Unrecognized source SQL' );
			}
			$row =&$this->network['sources'][ (int) $m[3] ];
			if ( ! $row || $row['track_id'] !== (int) $m[4] || $row['library_version_id'] !== (int) $m[5] || $row['source_hash'] !== $m[6] || 'processing' !== $row['readiness_status'] ) {
				return 0;
			}
			$row['library_version_id'] = (int) $m[1];
			$row['source_hash']        = $m[2];
			$row['readiness_status']   = 'ready';
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE wp_iarf_lms_media_tracks ' ) ) {
			$op             = 'target_stale';
			$this->events[] = array(
				'operation' => $op,
				'sql'       => $sql,
			);
			if ( $this->fault( $op ) ) {
				return $this->fault_return();
			}
			preg_match( "/course_id=(\d+) AND role='subtitle' AND language_code<>'([^']+)' AND timeline_group='([^']+)' AND source_hash='([^']+)'/", $sql, $m );
			if ( ! $m ) {
				throw new RuntimeException( 'Unrecognized target SQL' );
			}
			$count = 0;
			foreach ( $this->network['tracks'] as &$row ) {
				if ( $row['course_id'] === (int) $m[1] && 'subtitle' === $row['role'] && $row['language_code'] !== $m[2] && $row['timeline_group'] === $m[3] && $row['source_hash'] === $m[4] && 'draft' !== $row['readiness_status'] ) {
					$row['readiness_status'] = 'draft';
					++$count; }
			}
			return $count;
		}
		if ( str_starts_with( $sql, 'UPDATE wp_iarf_lms_localizations ' ) ) {
			$op             = 'localization_stale';
			$this->events[] = array(
				'operation' => $op,
				'sql'       => $sql,
			);
			if ( $this->fault( $op ) ) {
				return $this->fault_return();
			}
			preg_match( "/course_id=(\d+) AND language_code<>'([^']+)' AND source_hash='([^']+)' AND is_stale=0/", $sql, $m );
			if ( ! $m ) {
				throw new RuntimeException( 'Unrecognized localization SQL' );
			}
			$count = 0;
			foreach ( $this->network['localizations'] as &$row ) {
				if ( $row['course_id'] === (int) $m[1] && $row['language_code'] !== $m[2] && $row['source_hash'] === $m[3] && 0 === $row['is_stale'] ) {
					$row['is_stale']        = 1;
					$row['workflow_status'] = 'draft';
					++$count; }
			}
			return $count;
		}
		if ( str_starts_with( $sql, 'UPDATE wp_iarf_lms_courses ' ) ) {
			$op             = 'course_update';
			$this->events[] = array(
				'operation' => $op,
				'sql'       => $sql,
			);
			if ( $this->fault( $op ) ) {
				return $this->fault_return();
			}
			preg_match( '/WHERE id = (\d+)/', $sql, $m );
			$id = (int) $m[1];
			if ( ! isset( $this->network['courses'][ $id ] ) ) {
				return 0;
			}
			++$this->network['courses'][ $id ]['content_revision'];
			$this->network['courses'][ $id ]['publication_state'] = 'dirty';
			$this->network['courses'][ $id ]['sync_state']        = 'idle';
			return 1;
		}
		++$this->unexpected;
		throw new RuntimeException( 'Unmodeled query' );
	}
	/**
	 * Read a modeled current row.
	 *
	 * @param string $sql Synthetic test argument.
	 * @param mixed  $output Synthetic test argument.
	 * @return mixed Modeled result.
	 * @throws RuntimeException If the fixture or assertion contract is violated.
	 */
	public function get_row( string $sql, $output = ARRAY_A ) {
		$normalized = trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
		if ( preg_match( '/^SELECT item_id,predecessor_version_id,successor_version_id,expected_source_hash,new_source_hash,language_code,timeline_group,revision_key FROM wp_free_library_lms_subtitle_revisions WHERE revision_key=\'([^\']+)\'$/D', $normalized, $receipt_match ) ) {
			$this->last_error = '';
			$receipt          = $this->library['receipt'];
			if ( $receipt_match[1] !== $receipt['revision_key'] ) {
				return null;
			}
			$audit = $this->network['audit'][71];
			return array(
				'item_id'                => (string) $audit['library_item_id'],
				'predecessor_version_id' => (string) $receipt['predecessor_version_id'],
				'successor_version_id'   => (string) $receipt['new_version_id'],
				'expected_source_hash'   => (string) $audit['expected_source_hash'],
				'new_source_hash'        => (string) $receipt['new_source_hash'],
				'language_code'          => (string) $audit['source_language_code'],
				'timeline_group'         => (string) $audit['timeline_group'],
				'revision_key'           => (string) $receipt['revision_key'],
			);
		}
		if ( 'SHOW ERRORS LIMIT 1' === $sql ) {
			$this->probes[] = $sql;
			if ( ! $this->suppressed || 1305 !== $this->diagnostic || ARRAY_A !== $output ) {
				throw new RuntimeException( 'Invalid SHOW diagnostic probe.' );
			}
			$this->last_error = '';
			return array( 'Code' => 1305 );
		}
		if ( ARRAY_A !== $output ) {
			throw new RuntimeException( 'Unsupported output mode' ); }
		if ( str_contains( $sql, 'wp_iarf_lms_source_subtitle_revisions' ) ) {
			$this->events[] = array( 'operation' => 'audit_lookup' );
			$failed         = $this->fault( 'audit_lookup' );
			if ( $failed && 'diagnostic' !== $this->fault_mode ) {
				return null;
			}
			preg_match( '/WHERE id\s*=\s*(\d+)/', $sql, $m );
			return $this->network['audit'][ (int) $m[1] ] ?? null;
		}
		if ( str_contains( $sql, 'wp_iarf_lms_media_tracks' ) || str_contains( $sql, 'wp_iarf_lms_syllabus' ) ) {
			$kind           = str_contains( $sql, 'wp_iarf_lms_media_tracks' ) ? 'tracks' : 'syllabus';
			$op             = 'tracks' === $kind ? 'track_lookup' : 'syllabus_lookup';
			$this->events[] = array(
				'operation' => $op,
				'sql'       => $sql,
			);
			$columns        = 'tracks' === $kind ? 'id,course_id,entity_type,entity_id' : 'id,course_id';
			if ( ! preg_match( '/^SELECT ' . $columns . ' FROM wp_iarf_lms_' . ( 'tracks' === $kind ? 'media_tracks' : 'syllabus' ) . ' WHERE id=(\d+) AND course_id=(\d+) FOR UPDATE$/D', $sql, $m ) ) {
				++$this->unexpected;
				throw new RuntimeException( 'Entity proof must use exact locked fields without flat media columns.' );
			}
			$failed = $this->fault( $op );
			$row = $this->network[ $kind ][ (int) $m[1] ] ?? null;
			if ( $failed ) {
				if ( 'diagnostic' === $this->fault_mode ) {
					return $row; }
				if ( 'wrong_id' === $this->fault_mode ) {
					return array_merge( $row, array( 'id' => 999 ) );
				}
				if ( 'wrong_course' === $this->fault_mode ) {
					return array_merge( $row, array( 'course_id' => 999 ) );
				}
				if ( 'wrong_shape' === $this->fault_mode ) {
					return (object) $row;
				}
				if ( 'missing_course' === $this->fault_mode ) {
					unset( $row['course_id'] );
					return $row;
				}
				if ( in_array( $this->fault_mode, array( 'fractional_id', 'leading_zero_id', 'malformed_id' ), true ) ) {
					return array_merge(
						$row,
						array(
							'id' => match ( $this->fault_mode ) {
								'fractional_id' => (float) $row['id'],
								'leading_zero_id' => '0' . $row['id'],
								default => $row['id'] . 'tail',
							},
						)
					);
				}
				if ( 'malformed' === $this->fault_mode ) {
					return array(
						'id'        => array(),
						'course_id' => null,
					);
				}
				return null;
			}
			if ( ! $row || $row['course_id'] !== (int) $m[2] ) {
				return null;
			}
			return array_intersect_key( $row, array_flip( 'tracks' === $kind ? array( 'id', 'course_id', 'entity_type', 'entity_id' ) : array( 'id', 'course_id' ) ) );
		}
		++$this->unexpected;
		throw new RuntimeException( 'Unmodeled get_row' );
	}
	/**
	 * Read the modeled resulting course revision.
	 *
	 * @param string $sql Synthetic test argument.
	 * @return mixed Modeled result.
	 * @throws RuntimeException On an unexpected or injected fixture operation.
	 */
	public function get_var( string $sql ) {
		if ( 'SELECT @@session.autocommit' === $sql ) {
			$this->probes[]   = $sql;
			$this->last_error = '';
			return $this->unknown ? null : 1;
		}
		if ( ! preg_match( '/^SELECT content_revision FROM wp_iarf_lms_courses WHERE id = [0-9]+$/D', $sql ) ) {
			++$this->unexpected;
			throw new RuntimeException( 'Unexpected scalar query.' ); }
		$this->events[] = array( 'operation' => 'revision_lookup' );
		if ( $this->fault( 'revision_lookup' ) ) {
			return match ( $this->fault_mode ) {
				'revision_zero' => 0,
				'revision_negative' => -1,
				'revision_float' => 8.0,
				'revision_fraction' => '8.0',
				'revision_whitespace' => ' 8',
				'revision_suffix' => '8tail',
				'revision_overflow' => (string) PHP_INT_MAX . '0',
				'revision_leading_zero' => '08',
				'revision_empty' => '',
				'invalid_revision' => array(),
				default => null,
			};
		}
		preg_match( '/WHERE id = (\d+)/', $sql, $m );
		return 'revision_decimal' === $this->fault_mode ? '8' : ( $this->network['courses'][ (int) $m[1] ]['content_revision'] ?? null );
	}
	/**
	 * Apply a modeled exact-row update.
	 *
	 * @param string $table Synthetic test argument.
	 * @param array  $data Synthetic test argument.
	 * @param array  $where Synthetic test argument.
	 * @return mixed Modeled result.
	 * @throws RuntimeException If the fixture or assertion contract is violated.
	 */
	public function update( string $table, array $data, array $where ) {
		if ( 'wp_iarf_lms_syllabus' === $table ) {
			++$this->unexpected;
			throw new RuntimeException( 'Source subtitle finalization must never write syllabus rows.' );
		}
		$kind = 'wp_iarf_lms_source_subtitle_revisions' === $table ? 'audit' : null;
		if ( null === $kind ) {
			throw new RuntimeException( 'Unmodeled update table' );
		}
		$op             = 'audit_update';
		$this->events[] = array( 'operation' => $op );
		if ( $this->fault( $op ) ) {
			return $this->fault_return();
		}
		$id = (int) $where['id'];
		if ( ! isset( $this->network[ $kind ][ $id ] ) ) {
			return 0;
		}
		$row =&$this->network[ $kind ][ $id ];
		foreach ( $where as $key => $value ) {
			if ( $row[ $key ] !== $value ) {
				return 0;
			}
		}
		$next = array_merge( $row, $data );
		if ( $next === $row ) {
			return 0;
		} $row = $next;
		return 1;
	}
}


$source_override = getenv( 'IARF_SUBTITLE_FINALIZER_SOURCE' );
$source          = $source_override ? realpath( $source_override ) : realpath( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-source-subtitle-revision-service.php' );
if ( ! $source ) {
	throw new RuntimeException( 'Finalizer source declaration unavailable' );
}
require_once $source;
$method = new ReflectionMethod( IARF_LMS_Source_Subtitle_Revision_Service::class, 'finalize' );
$method->setAccessible( true );
$cases = array();
$codes = array(
	'target_stale'          => 'source_subtitle_target_tracks_stale_failed',
	'localization_stale'    => 'source_subtitle_localizations_stale_failed',
	'course_update'         => 'source_subtitle_course_revision_failed',
	'audit_update'          => 'source_subtitle_audit_commit_failed',
);
foreach ( $codes as $operation => $code ) {
	foreach ( array( 'false', 'false_empty', 'diagnostic', 'whitespace' ) as $fault_mode ) {
		$cases[] = array(
			'name'   => $operation . '_' . $fault_mode,
			'fault'  => $operation,
			'mode'   => $fault_mode,
			'code'   => $code,
			'status' => 503,
		);
	}
}
foreach ( array( 'course_update', 'audit_update' ) as $operation ) {
	$cases[] = array(
		'name'   => $operation . '_zero',
		'fault'  => $operation,
		'mode'   => 'zero',
		'code'   => $codes[ $operation ],
		'status' => 503,
	);
}
foreach ( array( 'track_lookup', 'syllabus_lookup' ) as $operation ) {
	foreach ( array( 'false', 'diagnostic', 'whitespace', 'wrong_id', 'wrong_course', 'malformed', 'wrong_shape', 'fractional_id', 'leading_zero_id', 'malformed_id', 'missing_course' ) as $fault_mode ) {
		$cases[] = array(
			'name'   => $operation . '_' . $fault_mode,
			'fault'  => $operation,
			'mode'   => $fault_mode,
			'code'   => 'source_subtitle_legacy_projection_failed',
			'status' => 503,
		);
	}
}
foreach ( array( 'false', 'invalid_revision', 'revision_zero', 'revision_negative', 'revision_float', 'revision_fraction', 'revision_whitespace', 'revision_suffix', 'revision_overflow', 'revision_leading_zero', 'revision_empty', 'revision_null' ) as $fault_mode ) {
	$cases[] = array(
		'name'   => 'revision_lookup_' . $fault_mode,
		'fault'  => 'revision_lookup',
		'mode'   => $fault_mode,
		'code'   => 'source_subtitle_course_revision_failed',
		'status' => 503,
	);
}
$cases[] = array(
	'name' => 'healthy_revision_decimal',
	'mode' => 'revision_decimal',
);
$cases   = array_merge(
	$cases,
	array(
		array(
			'name'   => 'track_lookup_missing',
			'edit'   => 'track_missing',
			'code'   => 'source_subtitle_legacy_projection_conflict',
			'status' => 409,
		),
		array(
			'name'   => 'track_lookup_wrong_course_row',
			'edit'   => 'track_wrong_course',
			'code'   => 'source_subtitle_legacy_projection_conflict',
			'status' => 409,
		),
		array(
			'name'   => 'track_lookup_invalid_entity_type',
			'edit'   => 'invalid_entity_type',
			'code'   => 'source_subtitle_legacy_projection_failed',
			'status' => 503,
		),
		array(
			'name'   => 'track_lookup_invalid_entity_id',
			'edit'   => 'invalid_entity_id',
			'code'   => 'source_subtitle_legacy_projection_failed',
			'status' => 503,
		),
		array(
			'name'   => 'syllabus_lookup_missing_row',
			'edit'   => 'syllabus_missing',
			'code'   => 'source_subtitle_legacy_projection_conflict',
			'status' => 409,
		),
		array(
			'name'   => 'syllabus_lookup_wrong_course_row',
			'edit'   => 'syllabus_wrong_course',
			'code'   => 'source_subtitle_legacy_projection_conflict',
			'status' => 409,
		),
		array( 'name' => 'healthy_syllabus' ),
		array(
			'name' => 'healthy_non_syllabus',
			'edit' => 'non_syllabus',
		),
		array(
			'name' => 'healthy_unknown_valid_non_syllabus',
			'edit' => 'unknown_type',
		),
		array(
			'name' => 'healthy_syllabus_independent_flat_pointer',
			'edit' => 'same_pointer',
		),
		array(
			'name' => 'healthy_syllabus_without_flat_column',
			'edit' => 'no_flat_column',
		),
		array(
			'name' => 'healthy_syllabus_malformed_flat_column',
			'edit' => 'malformed_flat_column',
		),
		array(
			'name' => 'healthy_stale_updates_zero',
			'edit' => 'already_stale',
		),
		array(
			'name'   => 'healthy_committed_audit_replay',
			'edit'   => 'committed',
			'replay' => true,
		),
		array(
			'name'   => 'checked_commit_failure_control',
			'fault'  => 'COMMIT',
			'code'   => 'source_subtitle_finalize_commit_failed',
			'status' => 503,
		),
	)
);
/**
 * Require one material finalization invariant.
 *
 * @param bool   $condition Synthetic test argument.
 * @param string $message Synthetic test argument.
 * @return mixed Modeled result.
 * @throws RuntimeException If the fixture or assertion contract is violated.
 */
function finalization_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only synthetic assertion, never HTML output.
		throw new RuntimeException( 'Source subtitle finalization test failed: ' . $message );
	}
}
foreach ( $cases as $case ) {
	$db        = new LMS_Source_Subtitle_Finalization_DB( $case['fault'] ?? '', $case['mode'] ?? 'false' );
	$canonical = $db->network;
	switch ( $case['edit'] ?? '' ) {
		case 'track_missing':
			unset( $db->network['tracks'][21] );
			break;
		case 'track_wrong_course':
			$db->network['tracks'][21]['course_id'] = 6;
			break;
		case 'invalid_entity_type':
			$db->network['tracks'][21]['entity_type'] = array();
			break;
		case 'invalid_entity_id':
			$db->network['tracks'][21]['entity_id'] = 0;
			break;
		case 'syllabus_missing':
			unset( $db->network['syllabus'][41] );
			break;
		case 'syllabus_wrong_course':
			$db->network['syllabus'][41]['course_id'] = 6;
			break;
		case 'no_flat_column':
			unset( $db->network['syllabus'][41]['subtitle_version_id'] );
			break;
		case 'malformed_flat_column':
			$db->network['syllabus'][41]['subtitle_version_id'] = array( 'untouched legacy value' );
			break;
		case 'non_syllabus':
			$db->network['tracks'][21]['entity_type'] = 'lesson';
			$db->network['tracks'][21]['entity_id']   = 45;
			break;
		case 'unknown_type':
			$db->network['tracks'][21]['entity_type'] = 'unsupported';
			break;
		case 'same_pointer':
			$db->network['syllabus'][41]['subtitle_version_id'] = 12;
			break;
		case 'already_stale':
			$db->network['tracks'][22]['readiness_status']       = 'draft';
			$db->network['localizations'][51]['is_stale']        = 1;
			$db->network['localizations'][51]['workflow_status'] = 'draft';
			break;
		case 'committed':
			$db->network['audit'][71]                           = array_merge(
				$db->network['audit'][71],
				array(
					'state'                      => 'committed',
					'successor_version_id'       => 12,
					'new_source_hash'            => str_repeat( 'd', 64 ),
					'resulting_content_revision' => 8,
				)
			);
			$db->network['sources'][31]                         = array_merge(
				$db->network['sources'][31],
				array(
					'library_version_id' => 12,
					'source_hash'        => str_repeat( 'd', 64 ),
					'readiness_status'   => 'ready',
				)
			);
			$db->network['tracks'][22]['readiness_status']      = 'draft';
			$db->network['localizations'][51]['is_stale']       = 1;
			$db->network['syllabus'][41]['subtitle_version_id'] = 12;
			$db->network['courses'][5]['content_revision']      = 8;
			break;
	}
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required injection of standalone WPDB test double.
	$GLOBALS['wpdb'] = $db;
	$before          = $db->network;
	$library_before  = $db->library;
	$prepared        = $db->network['audit'][71];
	$value           = $method->invoke( new IARF_LMS_Source_Subtitle_Revision_Service(), $prepared, $db->library['receipt'], 8 );
	$operations      = array_column( $db->events, 'operation' );
	finalization_assert( 0 === $db->unexpected, $case['name'] . ': no syllabus DML or unexpected entity columns' );
	if ( isset( $case['code'] ) ) {
		finalization_assert( is_wp_error( $value ) && $value->get_error_code() === $case['code'] && $value->get_error_data()['status'] === $case['status'], $case['name'] . ': exact fail-closed error' );
		finalization_assert( $db->network === $before, $case['name'] . ': entire Network preimage rollback' );
		finalization_assert( 'START TRANSACTION' === $operations[0] && 'ROLLBACK' === end( $operations ), $case['name'] . ': owned rollback' );
		$failure_index = null;
		foreach ( $db->events as $i => $event ) {
			if ( $event['failure'] ?? false ) {
				$failure_index = $i;
				break; }
		}
		if ( null !== $failure_index ) {
			$later = array_slice( $operations, $failure_index + 1 );
			finalization_assert( ! array_intersect( $later, array( 'source_update', 'target_stale', 'localization_stale', 'course_update', 'audit_update', 'COMMIT' ) ), $case['name'] . ': no writes after fault' );
		}
		if ( in_array( $case['code'], array( 'source_subtitle_target_tracks_stale_failed', 'source_subtitle_localizations_stale_failed', 'source_subtitle_legacy_projection_failed', 'source_subtitle_legacy_projection_conflict' ), true ) ) {
			finalization_assert( ! array_intersect( $operations, array( 'course_update', 'audit_update', 'COMMIT' ) ), $case['name'] . ': helper failure never reaches later required writes' );
		}
		// Retry after a transient DB failure or an explicit synthetic topology repair.
		$db->fault      = '';
		$db->fault_mode = 'false';
		$db->events     = array();
		if ( in_array( $case['edit'] ?? '', array( 'track_missing', 'track_wrong_course', 'invalid_entity_type', 'invalid_entity_id' ), true ) ) {
			$db->network['tracks'][21] = $canonical['tracks'][21];
		}
		if ( in_array( $case['edit'] ?? '', array( 'syllabus_missing', 'syllabus_wrong_course' ), true ) ) {
			$db->network['syllabus'][41] = $canonical['syllabus'][41];
		}
		$retry_syllabus = $db->network['syllabus'];
		$value = $method->invoke( new IARF_LMS_Source_Subtitle_Revision_Service(), $prepared, $db->library['receipt'], 8 );
		finalization_assert( $retry_syllabus === $db->network['syllabus'] && 0 === $db->unexpected, $case['name'] . ': retry preserves every flat field without syllabus DML' );
		finalization_assert( ! is_wp_error( $value ) && 'committed' === $value['state'], $case['name'] . ': same receipt retry commits' );
		finalization_assert( 8 === $db->network['courses'][5]['content_revision'], $case['name'] . ': revision advances once after retry' );
	} elseif ( $case['replay'] ?? false ) {
		finalization_assert( ! is_wp_error( $value ) && $value === $before['audit'][71] && $db->network === $before, $case['name'] . ': committed replay unchanged' );
		finalization_assert( array( 'START TRANSACTION', 'audit_lookup', 'COMMIT' ) === $operations, $case['name'] . ': replay performs no writes' );
	} else {
		finalization_assert( ! is_wp_error( $value ) && 'committed' === $value['state'], $case['name'] . ': healthy commit' );
		finalization_assert( 12 === $db->network['sources'][31]['library_version_id'] && 'ready' === $db->network['sources'][31]['readiness_status'], $case['name'] . ': source updated' );
		finalization_assert( 'draft' === $db->network['tracks'][22]['readiness_status'] && 1 === $db->network['localizations'][51]['is_stale'], $case['name'] . ': target and localization stale' );
		finalization_assert( $before['syllabus'] === $db->network['syllabus'], $case['name'] . ': every syllabus row and flat field preserved' );
		$non_syllabus = in_array( $case['edit'] ?? '', array( 'non_syllabus', 'unknown_type' ), true );
		finalization_assert( ! in_array( 'syllabus_lookup', $operations, true ) === $non_syllabus, $case['name'] . ': syllabus entities always proved, other entities skipped' );
		finalization_assert( 8 === $db->network['courses'][5]['content_revision'], $case['name'] . ': revision advanced once' );
		if ( 'same_pointer' === ( $case['edit'] ?? '' ) ) {
			finalization_assert( in_array( 'syllabus_lookup', $operations, true ), $case['name'] . ': independent flat pointer still proves current entity' );
		}
	}
	$committed = $db->network;
	$replayed  = $method->invoke( new IARF_LMS_Source_Subtitle_Revision_Service(), $prepared, $db->library['receipt'], 8 );
	finalization_assert( ! is_wp_error( $replayed ) && $db->network === $committed && 8 === $db->network['courses'][5]['content_revision'], $case['name'] . ': same receipt replay leaves revision and state unchanged' );
	finalization_assert( $db->library === $library_before && 1 === $db->library_writes, $case['name'] . ': independent Library witness retained without second write' );
	foreach ( $db->events as $event ) {
		if ( in_array( $event['operation'], array( 'track_lookup', 'syllabus_lookup' ), true ) ) {
			finalization_assert( str_ends_with( $event['sql'], 'FOR UPDATE' ), $case['name'] . ': current identity read locked' );
			$columns = 'track_lookup' === $event['operation'] ? 'SELECT id,course_id,entity_type,entity_id' : 'SELECT id,course_id';
			finalization_assert( str_starts_with( $event['sql'], $columns ), $case['name'] . ': current exact identity fields selected' );
		}
	}
	foreach ( array(
		'tracks'        => 23,
		'localizations' => 52,
		'syllabus'      => 42,
	) as $table => $fixture_id ) {
		finalization_assert( $db->network[ $table ][ $fixture_id ] === $before[ $table ][ $fixture_id ], $case['name'] . ': unrelated row untouched' );
	}
}
echo 'Source subtitle finalization behavior test passed (' . count( $cases ) . " cases; synthetic transactional double, not native DB evidence).\n";

$control_cases = array(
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
		'name'   => 'audit_dirty',
		'fault'  => 'audit_lookup',
		'mode'   => 'diagnostic',
		'code'   => 'source_subtitle_audit_lookup_failed',
		'status' => 503,
	),
	array(
		'name'   => 'audit_missing',
		'edit'   => 'missing',
		'code'   => 'source_subtitle_audit_missing',
		'status' => 503,
	),
	array(
		'name'   => 'source_dirty',
		'fault'  => 'source_update',
		'mode'   => 'diagnostic',
		'code'   => 'source_subtitle_reconciliation_failed',
		'status' => 503,
	),
	array(
		'name'   => 'source_clean_conflict',
		'fault'  => 'source_update',
		'mode'   => 'zero',
		'code'   => 'source_subtitle_reconciliation_conflict',
		'status' => 409,
	),
	array(
		'name'   => 'body_throw',
		'fault'  => 'audit_update',
		'mode'   => 'throw',
		'code'   => 'source_subtitle_finalize_failed',
		'status' => 503,
	),
);
foreach ( array( 'false', 'throw', 'diagnostic' ) as $control_mode ) {
	foreach ( array( false, true ) as $uncertain ) {
		$control_cases[] = array(
			'name'            => 'start_' . $control_mode . ( $uncertain ? '_uncertain' : '' ),
			'controls'        => array( 'START TRANSACTION' => $control_mode ) + ( $uncertain ? array( 'ROLLBACK' => 'false' ) : array() ),
			'code'            => 'source_subtitle_finalize_transaction_failed',
			'status'          => 503,
			'uncertain_start' => $uncertain,
		);
	}
	foreach ( array( false, true ) as $replay ) {
		$control_cases[] = array(
			'name'      => 'commit_' . $control_mode . ( $replay ? '_replay' : '' ),
			'controls'  => array( 'COMMIT' => $control_mode ),
			'replay'    => $replay,
			'code'      => 'source_subtitle_finalize_commit_failed',
			'status'    => 503,
			'committed' => 'diagnostic' === $control_mode && ! $replay,
		);
	}
	foreach ( array( 'conflict', 'body' ) as $trigger ) {
		$control_cases[] = array(
			'name'            => 'rollback_' . $control_mode . '_' . $trigger,
			'controls'        => array( 'ROLLBACK' => $control_mode ),
			'fault'           => 'body' === $trigger ? 'audit_update' : '',
			'mode'            => 'false',
			'edit'            => 'conflict' === $trigger ? 'conflict' : '',
			'code'            => 'source_subtitle_finalize_rollback_failed',
			'status'          => 503,
			'uncertain_abort' => true,
			'partial'         => 'body' === $trigger && 'diagnostic' !== $control_mode,
		);
	}
}
foreach ( LMS_Source_Subtitle_Finalization_DB::footprint() as $suffix ) {
	foreach ( array( 'missing', 'MyISAM' ) as $engine ) {
		$control_cases[] = array(
			'name'   => $engine . ':' . $suffix,
			'table'  => $suffix,
			'engine' => $engine,
			'code'   => 'course_transaction_schema_unavailable',
			'status' => 503,
		);
	}
}
foreach ( $control_cases as $case ) {
	$db                 = new LMS_Source_Subtitle_Finalization_DB( $case['fault'] ?? '', $case['mode'] ?? 'false' );
	$db->control_faults = $case['controls'] ?? array();
	$prepared           = $db->network['audit'][71];
	if ( 'active' === $case['name'] ) {
		$db->active          = true;
		$db->caller_sentinel = array(
			'id'    => 9001,
			'value' => 'borrowed caller work',
		);
	}
	if ( 'unknown' === $case['name'] ) {
		$db->unknown = true;
	}
	if ( 'missing' === ( $case['edit'] ?? '' ) ) {
		unset( $db->network['audit'][71] );
	}
	if ( 'conflict' === ( $case['edit'] ?? '' ) ) {
		$db->network['audit'][71]['request_hash'] = str_repeat( 'e', 64 );
	}
	if ( $case['replay'] ?? false ) {
		$db->network['audit'][71]                            = array_merge(
			$db->network['audit'][71],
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
		$db->network['sources'][31]                          = array_merge(
			$db->network['sources'][31],
			array(
				'library_version_id' => 12,
				'source_hash'        => str_repeat( 'd', 64 ),
				'readiness_status'   => 'ready',
			)
		);
		$db->network['tracks'][22]['readiness_status']       = 'draft';
		$db->network['localizations'][51]['is_stale']        = 1;
		$db->network['localizations'][51]['workflow_status'] = 'draft';
		$db->network['syllabus'][41]['subtitle_version_id']  = 12;
		$db->network['courses'][5]['content_revision']       = 8;
		$db->network['courses'][5]['publication_state']      = 'dirty';
		$db->network['courses'][5]['sync_state']             = 'idle';
	}
	if ( isset( $case['table'] ) ) {
		if ( 'missing' === $case['engine'] ) {
			unset( $db->engines[ 'wp_' . $case['table'] ] );
		} else {
			$db->engines[ 'wp_' . $case['table'] ] = $case['engine'];
		}
	}
	$before          = $db->network;
	$library_before  = $db->library;
	$sentinel_before = $db->caller_sentinel;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database fixture.
	$GLOBALS['wpdb'] = $db;
	$value           = $method->invoke( new IARF_LMS_Source_Subtitle_Revision_Service(), $prepared, $db->library['receipt'], 8 );
	finalization_assert( is_wp_error( $value ) && $case['code'] === $value->get_error_code() && $case['status'] === $value->get_error_data()['status'], $case['name'] . ': exact control or diagnostic refusal.' );
	finalization_assert( 0 === $db->unexpected && ! $db->suppressed && $library_before === $db->library && 1 === $db->library_writes && $sentinel_before === $db->caller_sentinel, $case['name'] . ': strict SQL, suppression, independent witness and caller preservation.' );
	if ( in_array( $case['name'], array( 'active', 'unknown' ), true ) || isset( $case['table'] ) ) {
		finalization_assert( array() === $db->controls && array() === $db->events && $before === $db->network, $case['name'] . ': entry admission cannot reach controls or DML.' );
		if ( 'active' === $case['name'] ) {
			finalization_assert( $db->active, 'Borrowed caller transaction remains active.' );
		}
	}
	if ( isset( $case['uncertain_start'] ) ) {
		$expected_data = array(
			'status'    => 503,
			'retryable' => ! $case['uncertain_start'],
		);
		if ( $case['uncertain_start'] ) {
			$expected_data += array(
				'rollback_failed'         => true,
				'reconciliation_required' => true,
			);
		}
		finalization_assert( $expected_data === $value->get_error_data() && $db->active === $case['uncertain_start'] && $before === $db->network, $case['name'] . ': checked start cleanup metadata/state.' );
	}
	if ( $case['uncertain_abort'] ?? false ) {
		finalization_assert(
			array(
				'status'                  => 503,
				'retryable'               => false,
				'rollback_failed'         => true,
				'reconciliation_required' => true,
			) === $value->get_error_data(),
			$case['name'] . ': uncertain abort metadata.'
		);
		$control_mode = $db->control_faults['ROLLBACK'];
		finalization_assert( ( 'diagnostic' !== $control_mode ) === $db->active, $case['name'] . ': checked abort state witness.' );
	}
	if ( $case['committed'] ?? false ) {
		finalization_assert( ! $db->active && 'committed' === $db->network['audit'][71]['state'] && 12 === $db->network['sources'][31]['library_version_id'] && 8 === $db->network['courses'][5]['content_revision'], $case['name'] . ': idle rollback cannot undo diagnostic COMMIT.' );
	} elseif ( $case['partial'] ?? false ) {
		finalization_assert( $db->network !== $before && $db->active && 'prepared' === $db->network['audit'][71]['state'] && 12 === $db->network['sources'][31]['library_version_id'], $case['name'] . ': failed cleanup must not fabricate a preimage.' );
	} else {
		finalization_assert( $db->network === $before, $case['name'] . ': unchanged or verified rolled-back Network state.' );
	}
}
// An interrupted correction whose Library receipt exists is finalized on the next read, without its key.
$settle_db                                       = new LMS_Source_Subtitle_Finalization_DB();
$settle_db->network['audit'][71]['prepared_at']   = gmdate( 'Y-m-d H:i:s', time() - 3600 );
$settle_db->network['audit'][71]['actor_user_id'] = 29;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
$GLOBALS['wpdb'] = $settle_db;
$settled         = ( new IARF_LMS_Source_Subtitle_Revision_Service() )->settle_interrupted_replacements( 5 );
finalization_assert( true === $settled && 0 === $settle_db->unexpected && ! $settle_db->active, 'settling an interrupted correction with a Library receipt did not complete cleanly' );
finalization_assert( 1 === $settle_db->legacy_demotions, 'finalizing a correction did not fence the legacy translated captions in the same transaction' );
finalization_assert( 'committed' === $settle_db->network['audit'][71]['state'] && 12 === $settle_db->network['sources'][31]['library_version_id'] && str_repeat( 'd', 64 ) === $settle_db->network['sources'][31]['source_hash'] && 'ready' === $settle_db->network['sources'][31]['readiness_status'], 'settling with a Library receipt did not finalize the source to the receipt' );
// A journal row younger than the settlement window is left to the request that wrote it.
$young_db                                        = new LMS_Source_Subtitle_Finalization_DB();
$young_db->network['audit'][71]['prepared_at']   = gmdate( 'Y-m-d H:i:s' );
$young_db->network['audit'][71]['actor_user_id'] = 29;
$young_before                                    = $young_db->network;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject the strict standalone database double.
$GLOBALS['wpdb'] = $young_db;
finalization_assert( true === ( new IARF_LMS_Source_Subtitle_Revision_Service() )->settle_interrupted_replacements( 5 ) && $young_before === $young_db->network, 'a correction younger than the settlement window was settled while its request may still run' );
echo 'Source subtitle finalization control tests passed (' . count( $control_cases ) . " cases; synthetic portable probes, not native DB evidence).\n";
