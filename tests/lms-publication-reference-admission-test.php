<?php
/**
 * Exercise publication reference admission against the actual helper and shared transaction probe.
 *
 * This SQL-aware fixture verifies query shape and decisions; it does not prove
 * native InnoDB lock behavior.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY' ) ) {
	define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
}

/**
 * Escape assertion text at the CLI exception boundary without WordPress runtime.
 *
 * @param string $text Fixed assertion message.
 * @return string Escaped assertion message.
 */
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-publication-reference-admission.php';

/** SQL-aware adapter that reuses the existing connection-state fixture. */
$publication_reference_fixture = new class() extends IARF_Course_Lifecycle_Transaction_Test_DB {
	/**
	 * Number of rows returned by the most recent fixture read.
	 *
	 * @var mixed
	 */
	public $num_rows = 0;

	/**
	 * Canonical reads consumed by the actual admission helper.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $reference_reads = array();

	/**
	 * Calls that would represent forbidden persistence.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $write_calls = array();

	/**
	 * Calls that would represent forbidden provider access.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $provider_calls = array();

	/**
	 * Fixture-only response configuration, separate from transaction probe options.
	 *
	 * @var array<string,mixed>
	 */
	private array $fixture_options;

	/**
	 * Bind fixture responses and delegate transaction mechanics to the shared adapter.
	 *
	 * @param array<string,mixed> $options Finite transaction and read responses.
	 */
	public function __construct( array $options = array() ) {
		$this->fixture_options = $options;
		$probe_keys            = array(
			'autocommit',
			'autocommit_error',
			'error_suppression',
			'restore_suppression_failure',
			'release_result',
			'release_error',
			'release_error_code',
			'release_stale_code',
			'savepoint_result',
			'savepoint_error',
			'show_errors_diagnostic',
			'show_errors_result',
			'transaction_open',
		);
		$probe_options         = array_intersect_key( $options, array_fill_keys( $probe_keys, true ) );
		parent::__construct( $probe_options );
	}

	/**
	 * Prepare only known Library reads with a bounded malformed-response override.
	 *
	 * @param string $query Fixed helper template.
	 * @param mixed  ...$arguments Canonical bindings.
	 * @return mixed Native or fault-injected prepared result.
	 * @throws RuntimeException When the fixture selects an exception response.
	 */
	public function prepare( string $query, ...$arguments ) {
		if ( ! self::is_reference_template( $query ) || ! $this->matches_table( $arguments[0] ?? null, 'prepare_table' ) ) {
			return parent::prepare( $query, ...$arguments );
		}

		$fault = $this->fixture_options['prepare_fault'] ?? '';
		if ( 'throw' === $fault ) {
			$this->calls[] = array(
				'kind' => 'prepare',
				'sql'  => $query,
			);
			throw new RuntimeException( 'Configured reference prepare exception.' );
		}

		$prepared = parent::prepare( $query, ...$arguments );
		if ( 'diagnostic' === $fault ) {
			$this->last_error = 'Configured reference prepare diagnostic.';
		}
		if ( 'false' === $fault ) {
			return false;
		}
		if ( 'empty' === $fault ) {
			return '';
		}
		if ( 'boolean' === $fault ) {
			return true;
		}
		return $prepared;
	}

	/**
	 * Return shared-probe diagnostics or one finite publication-reference row.
	 *
	 * @param string $query Prepared SQL or shared diagnostic query.
	 * @param mixed  $output Requested row format.
	 * @return mixed Fault-injected or native-shaped row.
	 * @throws RuntimeException When the query or fixture response is invalid.
	 */
	public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return parent::get_row( $query, $output );
		}

		$this->last_error = '';
		$this->calls[]    = array(
			'kind'   => 'get_row',
			'sql'    => $query,
			'output' => $output,
		);
		$prepared         = $this->consume( $query );
		$template         = $prepared['sql'];
		$bindings         = $prepared['bindings'];
		$is_schema        = self::schema_template() === $template;
		$is_item          = self::item_template() === $template;
		$is_version       = self::version_template() === $template;
		if ( ! $is_schema && ! $is_item && ! $is_version ) {
			throw new RuntimeException( 'Unexpected publication reference template.' );
		}

		$table  = (string) ( $bindings[0] ?? '' );
		$suffix = self::table_suffix( $table );
		$fault  = $is_schema ? ( $this->fixture_options['schema_fault'] ?? '' ) : ( $this->fixture_options['read_fault'] ?? '' );
		$target = $is_schema ? 'schema_table' : 'read_table';
		if ( ! $this->matches_table( $table, $target ) ) {
			$fault = '';
		}

		$this->reference_reads[] = array(
			'template' => $template,
			'bindings' => $bindings,
			'output'   => $output,
			'fault'    => $fault,
		);
		if ( 'throw' === $fault ) {
			throw new RuntimeException( 'Configured publication reference read exception.' );
		}

		$row = null;
		if ( $is_schema ) {
			if ( 'missing' !== $fault ) {
				$row = array(
					'TABLE_NAME' => 'wrong_echo' === $fault ? 'wp_unknown_library_table' : $table,
					'ENGINE'     => 'myisam' === $fault ? 'MyISAM' : 'InnoDB',
				);
				if ( 'missing_key' === $fault ) {
					unset( $row['ENGINE'] );
				}
				if ( 'extra_key' === $fault ) {
					$row['unexpected'] = true;
				}
				if ( 'object' === $fault ) {
					$row = (object) $row;
				}
				if ( 'scalar' === $fault ) {
					$row = 'unexpected-schema-row';
				}
			}
		} else {
			$id  = (int) ( $bindings[1] ?? 0 );
			$key = $suffix . ':' . $id;
			if ( array_key_exists( $key, $this->fixture_options['rows'] ?? array() ) ) {
				$row = $this->fixture_options['rows'][ $key ];
			} elseif ( $is_item ) {
				$row = array( 'id' => $id );
			} else {
				$row = array(
					'id'      => $id,
					'item_id' => null,
				);
			}
			$row = $this->apply_read_fault( $fault, $row, $id, $is_item );
		}

		$this->num_rows = null === $row ? 0 : 1;
		if ( 'duplicate_count' === $fault || 'num_rows_two' === $fault ) {
			$this->num_rows = 2;
		} elseif ( 'num_rows_boolean' === $fault ) {
			$this->num_rows = true;
		} elseif ( 'num_rows_string' === $fault ) {
			$this->num_rows = '1';
		}
		if ( 'diagnostic' === $fault ) {
			$this->last_error = 'Configured publication reference read diagnostic.';
		}
		return $row;
	}

	/**
	 * Record unexpected persistence calls if a future helper starts using them.
	 *
	 * @param mixed ...$arguments Database write arguments.
	 */
	public function insert( ...$arguments ) {
		$this->write_calls[] = array(
			'method'    => 'insert',
			'arguments' => $arguments,
		);
		return false;
	}

	/**
	 * Record unexpected persistence calls if a future helper starts using them.
	 *
	 * @param mixed ...$arguments Database write arguments.
	 */
	public function update( ...$arguments ) {
		$this->write_calls[] = array(
			'method'    => 'update',
			'arguments' => $arguments,
		);
		return false;
	}

	/**
	 * Record unexpected persistence calls if a future helper starts using them.
	 *
	 * @param mixed ...$arguments Database write arguments.
	 */
	public function delete( ...$arguments ) {
		$this->write_calls[] = array(
			'method'    => 'delete',
			'arguments' => $arguments,
		);
		return false;
	}

	/**
	 * Apply one row-shape or scalar-result fault.
	 *
	 * @param string $fault Selected read fault.
	 * @param mixed  $row Default or explicitly configured row.
	 * @param int    $id Bound identity.
	 * @param bool   $is_item Whether the current row is an item.
	 * @return mixed Result returned by get_row().
	 */
	private function apply_read_fault( string $fault, $row, int $id, bool $is_item ) {
		if ( 'missing' === $fault || 'false' === $fault ) {
			return 'false' === $fault ? false : null;
		}
		if ( 'object' === $fault ) {
			return (object) $row;
		}
		if ( 'scalar' === $fault ) {
			return 'unexpected-row';
		}
		if ( 'extra_key' === $fault && is_array( $row ) ) {
			$row['unexpected'] = true;
		}
		if ( 'missing_key' === $fault ) {
			$row = $is_item ? array() : array( 'id' => $id );
		}
		if ( 'mismatched_id' === $fault && is_array( $row ) ) {
			$row['id'] = $id + 1;
		}
		if ( 'negative_owner' === $fault && ! $is_item && is_array( $row ) ) {
			$row['item_id'] = -1;
		}
		if ( 'overflow_owner' === $fault && ! $is_item && is_array( $row ) ) {
			$row['item_id'] = (string) PHP_INT_MAX . '0';
		}
		return $row;
	}

	/**
	 * Match one of the three fixed library SQL templates.
	 *
	 * @param string $template Candidate statement.
	 * @return bool Whether the statement belongs to this helper.
	 */
	private static function is_reference_template( string $template ): bool {
		return in_array( $template, array( self::schema_template(), self::item_template(), self::version_template() ), true );
	}

	/**
	 * Return the fixed consumed-table template.
	 *
	 * @return string Fixed consumed-table template.
	 */
	private static function schema_template(): string {
		return 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s';
	}

	/**
	 * Return the fixed current-item lock template.
	 *
	 * @return string Fixed current-item lock template.
	 */
	private static function item_template(): string {
		return 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE';
	}

	/**
	 * Return the fixed current-version lock template.
	 *
	 * @return string Fixed current-version lock template.
	 */
	private static function version_template(): string {
		return 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE';
	}

	/**
	 * Check whether a table-scoped fault targets this binding.
	 *
	 * @param mixed  $table Fully prefixed or suffix binding.
	 * @param string $option Fault target option.
	 * @return bool Whether the selected target matches.
	 */
	private function matches_table( $table, string $option ): bool {
		$target = $this->fixture_options[ $option ] ?? '';
		return '' === $target || ( is_string( $table ) && ( $table === $target || self::table_suffix( $table ) === $target ) );
	}

	/**
	 * Return the stable suffix from one fixed table binding.
	 *
	 * @param string $table Fully prefixed table name.
	 * @return string Table suffix.
	 */
	private static function table_suffix( string $table ): string {
		return str_starts_with( $table, 'wp_' ) ? substr( $table, 3 ) : $table;
	}

	/**
	 * Run the finite success, refusal, shape, and ordering cases.
	 *
	 * @return int Process exit status.
	 */
	public static function run(): int {
		$tests = array(
			'no_refs_skip_sql_on_idle_connection_without_library_tables' => static function (): void {
				$snapshot = self::snapshot();
				$snapshot['course'] = array(
					'library_item_id'    => null,
					'library_version_id' => 0,
					'document_options'   => null,
				);
				$snapshot['syllabus'][] = array( 'library_version_id' => null );
				$snapshot['attachments'][] = array(
					'library_version_id' => 0,
					'document_options'   => null,
				);
				$snapshot['media_tracks'][] = array(
					'library_item_id' => null,
					'sources'         => array( array( 'library_version_id' => 0 ) ),
				);
				$db     = new self();
				$result = self::retain( $snapshot, $db );
				self::check( true === $result, 'empty reference set did not succeed' );
				self::check( array() === $db->calls && array() === $db->reference_reads, 'empty reference set issued SQL' );
				self::assert_no_side_effects( $db );
			},
			'flat_only_positive_and_malformed_pins_skip_all_sql' => static function (): void {
				foreach ( array( 9001, -1, true, 1.5, 'broken', array( 1 ), (string) PHP_INT_MAX . '0' ) as $flat ) {
					$snapshot = self::snapshot();
					$snapshot['course']['file_version_id'] = $flat;
					$snapshot['syllabus'][] = array( 'subtitle_version_id' => $flat );
					$snapshot['attachments'][] = array( 'file_version_id' => $flat );
					$snapshot['media_tracks'][] = array(
						'subtitle_version_id' => $flat,
						'sources'             => array(
							array(
								'file_version_id'     => $flat,
								'subtitle_version_id' => $flat,
							),
						),
					);
					$db = new self();
					self::check( true === self::retain( $snapshot, $db ), 'flat-only snapshot was rejected on an idle no-Library connection' );
					self::check( array() === $db->calls && array() === $db->reference_reads, 'inert flat pins issued SQL' );
					self::assert_no_side_effects( $db );
				}
			},
			'flat_disagreement_never_changes_canonical_or_option_locks' => static function (): void {
				$snapshot = self::snapshot();
				$snapshot['course'] = array(
					'library_item_id'     => 31,
					'file_version_id'     => 999,
					'subtitle_version_id' => array( 'malformed' ),
					'document_options'    => array(
						array(
							'library_item_id' => 31,
							'version_ids'     => array( 41 ),
						),
					),
				);
				$snapshot['media_tracks'][] = array(
					'sources' => array(
						array(
							'library_version_id'  => 42,
							'file_version_id'     => 998,
							'subtitle_version_id' => 'broken',
						),
					),
				);
				$db = new self(
					array(
						'transaction_open' => true,
						'rows'             => array(
							'free_library_item_versions:41' => array(
								'id'      => 41,
								'item_id' => 31,
							),
						),
					)
				);
				self::check( true === self::retain( $snapshot, $db ), 'flat disagreement changed current admission' );
				self::check( array( 31 ) === self::locked_ids( $db, self::item_template_for_test() ) && array( 41, 42 ) === self::locked_ids( $db, self::version_template_for_test() ), 'flat disagreement altered the exact canonical lock set' );
				self::assert_no_side_effects( $db );
			},
			'provider_only_media_needs_no_library_or_connection_probe' => static function (): void {
				$snapshot                       = self::snapshot();
				$snapshot['media_tracks'][]      = array(
					'provider' => 'youtube',
					'sources'  => array(
						array(
							'provider'    => 'youtube',
							'provider_id' => 'opaque-fixture-id',
						),
					),
				);
				$db     = new self();
				$result = self::retain( $snapshot, $db );
				self::check( true === $result, 'provider-only snapshot did not succeed' );
				self::check( array() === $db->calls && array() === $db->reference_reads, 'provider-only snapshot issued Library SQL' );
				self::assert_no_side_effects( $db );
			},
			'canonical_pins_remain_independent_and_unowned_staged_versions_are_kept' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']           = array(
					'library_item_id'    => 71,
					'library_version_id' => 81,
				);
				$snapshot['attachments'][]    = array(
					'library_version_id' => 82,
					'document_options'   => null,
				);
				$snapshot['syllabus'][]       = array( 'library_version_id' => 83 );
				$db                           = new self(
					array(
						'transaction_open' => true,
						'rows'             => array(
							'free_library_item_versions:81' => array(
								'id'      => 81,
								'item_id' => 900,
							),
							'free_library_item_versions:82' => array(
								'id'      => 82,
								'item_id' => null,
							),
							'free_library_item_versions:83' => array(
								'id'      => 83,
								'item_id' => 0,
							),
						),
					)
				);
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'independent canonical pins or staged versions were rejected' );
				self::check( self::locked_ids( $db, self::item_template_for_test() ) === array( 71 ), 'primary item pin was not independently locked' );
				self::check( self::locked_ids( $db, self::version_template_for_test() ) === array( 81, 82, 83 ), 'canonical versions were not locked independently' );
				self::assert_no_side_effects( $db );
			},
			'all_reference_id_fields_are_collected_from_each_schema_two_shape' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']           = array(
					'library_item_id'    => 101,
					'library_version_id' => 201,
				);
				$snapshot['syllabus'][]       = array(
					'library_item_id'    => 102,
					'library_version_id' => 202,
				);
				$snapshot['attachments'][]    = array(
					'library_item_id'    => 103,
					'library_version_id' => 203,
				);
				$snapshot['media_tracks'][]   = array(
					'library_item_id'    => 104,
					'library_version_id' => 204,
					'sources'            => array(
						array(
							'library_item_id'    => 105,
							'library_version_id' => 205,
						),
						array(
							'library_version_id' => 206,
						),
					),
				);
				$db                           = new self( array( 'transaction_open' => true ) );
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'a supported schema-two location or ID field was missed' );
				self::check( self::locked_ids( $db, self::item_template_for_test() ) === array( 101, 102, 103, 104, 105 ), 'item IDs differ across schema-two locations' );
				self::check( self::locked_ids( $db, self::version_template_for_test() ) === array( 201, 202, 203, 204, 205, 206 ), 'version IDs differ across schema-two fields' );
				self::assert_no_side_effects( $db );
			},
			'complete_decimal_string_ids_are_normalized_to_canonical_integers' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']           = array(
					'library_item_id'    => '00021',
					'library_version_id' => '00011',
				);
				$db                           = new self( array( 'transaction_open' => true ) );
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'complete decimal-string identities were rejected' );
				self::check( array( 21 ) === self::locked_ids( $db, self::item_template_for_test() ), 'item decimal string was not normalized' );
				self::check( array( 11 ) === self::locked_ids( $db, self::version_template_for_test() ), 'version decimal string was not normalized' );
				self::assert_no_side_effects( $db );
			},
			'array_membership_pin_requires_and_accepts_exact_owner' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']['document_options'] = array(
					array(
						'library_item_id' => 31,
						'version_ids'     => array( 41, 42 ),
					),
				);
				$db                           = new self(
					array(
						'transaction_open' => true,
						'rows'             => array(
							'free_library_items:31' => array( 'id' => 31 ),
							'free_library_item_versions:41' => array(
								'id'      => 41,
								'item_id' => 31,
							),
							'free_library_item_versions:42' => array(
								'id'      => 42,
								'item_id' => 31,
							),
						),
					)
				);
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'exact array-backed membership was rejected' );
				self::assert_no_side_effects( $db );
			},
			'stored_json_membership_pin_requires_and_accepts_exact_owner' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['attachments'][]    = array(
					'document_options' => '[{"library_item_id":51,"version_ids":[61]}]',
				);
				$db                           = new self(
					array(
						'transaction_open' => true,
						'rows'             => array(
							'free_library_items:51' => array( 'id' => 51 ),
							'free_library_item_versions:61' => array(
								'id'      => 61,
								'item_id' => 51,
							),
						),
					)
				);
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'stored JSON membership pins were rejected' );
				self::assert_no_side_effects( $db );
			},
			'duplicate_ids_lock_in_sorted_item_then_version_order' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']           = array(
					'library_item_id'    => 30,
					'library_version_id' => 90,
				);
				$snapshot['syllabus'][]       = array(
					'library_item_id'    => 20,
					'library_version_id' => 80,
				);
				$snapshot['attachments'][]    = array(
					'library_item_id'    => 30,
					'library_version_id' => 90,
				);
				$snapshot['media_tracks'][]   = array(
					'library_item_id' => 20,
					'sources'         => array(
						array(
							'library_item_id'    => 30,
							'library_version_id' => 80,
						),
					),
				);
				$db                           = new self( array( 'transaction_open' => true ) );
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'duplicate reference set was rejected' );
				$lock_order                   = array_values(
					array_map(
						static function ( array $read ): array {
							return array( $read['template'], $read['bindings'] );
						},
						array_filter(
							$db->reference_reads,
							static function ( array $read ): bool {
								return self::item_template_for_test() === $read['template'] || self::version_template_for_test() === $read['template'];
							}
						)
					)
				);
				$schema_order = array_values(
					array_map(
						static function ( array $read ): array {
							return array( $read['template'], $read['bindings'] );
						},
						array_filter(
							$db->reference_reads,
							static function ( array $read ): bool {
								return 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s' === $read['template'];
							}
						)
					)
				);
				self::check(
					array(
						array( 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', array( 'wp_free_library_items' ) ),
						array( 'SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', array( 'wp_free_library_item_versions' ) ),
					) === $schema_order,
					'consumed-table schema reads were not ordered and bound canonically'
				);
				foreach ( $db->reference_reads as $read ) {
					self::check( ARRAY_A === $read['output'], 'read did not request the native associative-row shape' );
				}
				$expected                     = array(
					array( self::item_template_for_test(), array( 'wp_free_library_items', 20 ) ),
					array( self::item_template_for_test(), array( 'wp_free_library_items', 30 ) ),
					array( self::version_template_for_test(), array( 'wp_free_library_item_versions', 80 ) ),
					array( self::version_template_for_test(), array( 'wp_free_library_item_versions', 90 ) ),
				);
				self::check( $expected === $lock_order, 'canonical bindings were not deduplicated and sorted by table then ID' );
				self::assert_no_side_effects( $db );
			},
			'missing_current_item_and_version_are_clean_conflicts' => static function (): void {
				$item_snapshot                    = self::snapshot();
				$item_snapshot['course']['library_item_id'] = 111;
				$item_db                          = new self(
					array(
						'transaction_open' => true,
						'rows'             => array( 'free_library_items:111' => null ),
					)
				);
				self::assert_error( self::retain( $item_snapshot, $item_db ), 'publication_library_reference_changed', 409 );
				self::assert_no_side_effects( $item_db );

				$version_snapshot                    = self::snapshot();
				$version_snapshot['course']['library_version_id'] = 112;
				$version_db                          = new self(
					array(
						'transaction_open' => true,
						'rows'             => array( 'free_library_item_versions:112' => null ),
					)
				);
				self::assert_error( self::retain( $version_snapshot, $version_db ), 'publication_library_reference_changed', 409 );
				self::assert_no_side_effects( $version_db );
			},
			'explicit_option_owner_mismatch_null_and_zero_are_conflicts' => static function (): void {
				foreach ( array( 999, null, 0 ) as $owner ) {
					$snapshot                    = self::snapshot();
					$snapshot['course']['document_options'] = array(
						array(
							'library_item_id' => 121,
							'version_ids'     => array( 122 ),
						),
					);
					$db                           = new self(
						array(
							'transaction_open' => true,
							'rows'             => array(
								'free_library_items:121' => array( 'id' => 121 ),
								'free_library_item_versions:122' => array(
									'id'      => 122,
									'item_id' => $owner,
								),
							),
						)
					);
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_changed', 409 );
					self::assert_no_side_effects( $db );
				}
			},
			'malformed_snapshot_lists_rows_options_json_and_ids_fail_closed' => static function (): void {
				$invalid = array();
				$invalid['wrong_schema'] = array_merge( self::snapshot(), array( 'schema' => '2' ) );
				$missing_section        = self::snapshot();
				unset( $missing_section['attachments'] );
				$invalid['missing_section'] = $missing_section;
				$invalid['nonlist_section'] = self::snapshot();
				$invalid['nonlist_section']['syllabus'] = array( 'named' => array() );
				$invalid['scalar_row'] = self::snapshot();
				$invalid['scalar_row']['attachments'] = array( 'bad-row' );
				$invalid['missing_sources'] = self::snapshot();
				$invalid['missing_sources']['media_tracks'] = array( array() );
				$invalid['nonlist_sources'] = self::snapshot();
				$invalid['nonlist_sources']['media_tracks'] = array( array( 'sources' => array( 'named' => array() ) ) );
				$invalid['scalar_source'] = self::snapshot();
				$invalid['scalar_source']['media_tracks'] = array( array( 'sources' => array( 'bad-source' ) ) );
				$invalid['invalid_json'] = self::snapshot();
				$invalid['invalid_json']['course']['document_options'] = '{broken';
				$invalid['json_null'] = self::snapshot();
				$invalid['json_null']['course']['document_options'] = 'null';
				$invalid['json_object'] = self::snapshot();
				$invalid['json_object']['course']['document_options'] = '{"library_item_id":1,"version_ids":[2]}';
				$invalid['scalar_option'] = self::snapshot();
				$invalid['scalar_option']['course']['document_options'] = array( 'bad-option' );
				$invalid['missing_version_list'] = self::snapshot();
				$invalid['missing_version_list']['course']['document_options'] = array( array( 'library_item_id' => 1 ) );
				$invalid['nonlist_versions'] = self::snapshot();
				$invalid['nonlist_versions']['course']['document_options'] = array(
					array(
						'library_item_id' => 1,
						'version_ids'     => array( 'named' => 2 ),
					),
				);
				$invalid['missing_option_item'] = self::snapshot();
				$invalid['missing_option_item']['course']['document_options'] = array( array( 'version_ids' => array( 2 ) ) );
				$invalid['zero_option_item'] = self::snapshot();
				$invalid['zero_option_item']['course']['document_options'] = array(
					array(
						'library_item_id' => 0,
						'version_ids'     => array( 2 ),
					),
				);
				$invalid['zero_option_version'] = self::snapshot();
				$invalid['zero_option_version']['course']['document_options'] = array(
					array(
						'library_item_id' => 1,
						'version_ids'     => array( 0 ),
					),
				);
				foreach ( array( -1, 1.5, true, '1x', (string) PHP_INT_MAX . '0' ) as $index => $bad_id ) {
					$case             = self::snapshot();
					$case['course']['library_item_id'] = $bad_id;
					$invalid[ 'bad_id_' . $index ] = $case;
				}
				foreach ( $invalid as $snapshot ) {
					$db = new self();
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_unavailable', 503 );
					self::check( array() === $db->calls, 'malformed snapshot reached the database' );
					self::assert_no_side_effects( $db );
				}
			},
			'positive_references_require_proven_active_transaction_state' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']['library_item_id'] = 131;
				$cases                       = array(
					array( array( 'transaction_open' => false ), 'idle' ),
					array(
						array(
							'autocommit'       => 0,
							'transaction_open' => true,
						),
						'autocommit_disabled',
					),
					array(
						array(
							'release_result'   => '0',
							'transaction_open' => true,
						),
						'unknown_probe_shape',
					),
				);
				foreach ( $cases as $case ) {
					$db = new self( $case[0] );
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_unavailable', 503 );
					self::check( array() === $db->reference_reads, 'transaction-state refusal reached Library rows' );
					self::assert_no_side_effects( $db );
				}
			},
			'consumed_tables_must_exist_be_innodb_and_echo_exactly_once_cleanly' => static function (): void {
				$cases = array(
					array(
						array(
							'schema_fault'     => 'missing',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'missing_item_table',
					),
					array(
						array(
							'schema_fault'     => 'myisam',
							'schema_table'     => 'free_library_item_versions',
							'transaction_open' => true,
						),
						'nontransactional_version_table',
					),
					array(
						array(
							'schema_fault'     => 'wrong_echo',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'wrong_table_echo',
					),
					array(
						array(
							'schema_fault'     => 'missing_key',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'schema_missing_key',
					),
					array(
						array(
							'schema_fault'     => 'extra_key',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'schema_extra_key',
					),
					array(
						array(
							'schema_fault'     => 'object',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'schema_object',
					),
					array(
						array(
							'schema_fault'     => 'scalar',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'schema_scalar',
					),
					array(
						array(
							'schema_fault'     => 'duplicate_count',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'duplicate_schema_row',
					),
					array(
						array(
							'schema_fault'     => 'diagnostic',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'schema_diagnostic',
					),
					array(
						array(
							'schema_fault'     => 'throw',
							'schema_table'     => 'free_library_items',
							'transaction_open' => true,
						),
						'schema_exception',
					),
				);
				foreach ( $cases as $case ) {
					$snapshot                    = self::snapshot();
					$snapshot['course']           = array(
						'library_item_id'    => 141,
						'library_version_id' => 142,
					);
					$db                           = new self( $case[0] );
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_unavailable', 503 );
					self::assert_no_side_effects( $db );
				}
			},
			'prepare_false_empty_boolean_diagnostic_and_exception_fail_closed' => static function (): void {
				foreach ( array( 'false', 'empty', 'boolean', 'diagnostic', 'throw' ) as $fault ) {
					$snapshot                    = self::snapshot();
					$snapshot['course']['library_item_id'] = 151;
					$db                           = new self(
						array(
							'prepare_fault'    => $fault,
							'transaction_open' => true,
						)
					);
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_unavailable', 503 );
					self::assert_no_side_effects( $db );
				}
			},
			'read_false_object_scalar_bad_counts_diagnostics_and_exceptions_fail_closed' => static function (): void {
				$faults = array( 'false', 'object', 'scalar', 'num_rows_boolean', 'num_rows_string', 'num_rows_two', 'diagnostic', 'throw', 'extra_key', 'missing_key', 'mismatched_id' );
				foreach ( $faults as $fault ) {
					$snapshot                    = self::snapshot();
					$snapshot['course']['library_item_id'] = 161;
					$db                           = new self(
						array(
							'read_fault'       => $fault,
							'transaction_open' => true,
						)
					);
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_unavailable', 503 );
					self::assert_no_side_effects( $db );
				}
			},
			'version_owner_negative_and_overflow_are_unavailable_even_for_canonical_pins' => static function (): void {
				foreach ( array( 'negative_owner', 'overflow_owner' ) as $fault ) {
					$snapshot                    = self::snapshot();
					$snapshot['course']['library_version_id'] = 171;
					$db                           = new self(
						array(
							'read_fault'       => $fault,
							'transaction_open' => true,
						)
					);
					self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_unavailable', 503 );
					self::assert_no_side_effects( $db );
				}
			},
			'only_null_row_with_zero_count_is_a_clean_missing_reference' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']['library_item_id'] = 181;
				$db                           = new self(
					array(
						'read_fault'       => 'missing',
						'transaction_open' => true,
					)
				);
				self::assert_error( self::retain( $snapshot, $db ), 'publication_library_reference_changed', 409 );
				self::assert_no_side_effects( $db );
			},
			'active_transaction_principal_and_error_suppression_remain_unchanged' => static function (): void {
				$snapshot                    = self::snapshot();
				$snapshot['course']['library_item_id'] = 191;
				$db                           = new self(
					array(
						'error_suppression' => true,
						'transaction_open'  => true,
					)
				);
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated unchanged-principal sentinel.
				$GLOBALS['current_user']      = (object) array(
					'ID'    => 7441,
					'roles' => array( 'administrator' ),
				);
				$principal                    = $GLOBALS['current_user'];
				$principal_id                 = spl_object_id( $principal );
				$principal_snapshot           = array(
					'ID'    => $principal->ID,
					'roles' => $principal->roles,
				);
				$result                       = self::retain( $snapshot, $db );
				self::check( true === $result, 'active proof did not allow a valid reference' );
				self::check( true === $db->transaction_open, 'caller transaction state changed' );
				self::check( true === $db->error_suppression, 'caller error suppression changed' );
				self::check( hash_equals( (string) $principal_id, (string) spl_object_id( $GLOBALS['current_user'] ) ), 'current principal identity changed' );
				self::check(
					array(
						'ID'    => $GLOBALS['current_user']->ID,
						'roles' => $GLOBALS['current_user']->roles,
					) === $principal_snapshot,
					'current principal fields changed'
				);
				self::assert_no_side_effects( $db );
			},
		);

		$failures = array();
		foreach ( $tests as $name => $test ) {
			try {
				$test();
			} catch ( Throwable $error ) {
				$failures[] = $name . ': ' . $error->getMessage();
			}
		}

		$passed = count( $tests ) - count( $failures );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI counters and fixed fixture labels only.
		printf( "Publication reference admission: %d passed, %d failed.\n", $passed, count( $failures ) );
		foreach ( $failures as $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed case labels and assertion messages only.
			echo htmlspecialchars( $failure, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . "\n";
		}
		return empty( $failures ) ? 0 : 1;
	}

	/**
	 * Invoke the actual helper with the fixture database connection.
	 *
	 * @param array<string,mixed>                       $snapshot Prepared schema-two fixture.
	 * @param IARF_Course_Lifecycle_Transaction_Test_DB $database SQL-aware test connection.
	 * @return true|WP_Error Actual helper result.
	 */
	private static function retain( array $snapshot, IARF_Course_Lifecycle_Transaction_Test_DB $database ): true|WP_Error {
		return ( new IARF_LMS_Publication_Reference_Admission( $database ) )->retain( $snapshot );
	}

	/**
	 * Return a small valid schema-two snapshot.
	 *
	 * @return array<string,mixed> Valid schema-two snapshot.
	 */
	private static function snapshot(): array {
		return array(
			'schema'       => 2,
			'course'       => array(),
			'syllabus'     => array(),
			'attachments'  => array(),
			'media_tracks' => array(),
		);
	}

	/**
	 * Assert an exact finite error payload with no reference identity leakage.
	 *
	 * @param mixed  $result Helper result.
	 * @param string $code Expected error code.
	 * @param int    $status Expected HTTP-like status.
	 */
	private static function assert_error( $result, string $code, int $status ): void {
		self::check( is_wp_error( $result ), 'expected a finite WP_Error result' );
		self::check( $code === $result->get_error_code(), 'error code differs' );
		$messages = array(
			'publication_library_reference_changed'     => 'Publication Library references changed.',
			'publication_library_reference_unavailable' => 'Publication Library references are unavailable.',
		);
		self::check( ( $messages[ $code ] ?? null ) === $result->get_error_message(), 'error message differs or is not finite' );
		self::check( array( 'status' => $status ) === $result->get_error_data(), 'error data differs or carries extra reference details' );
	}

	/**
	 * Assert no writes, provider calls, or transaction controls were issued.
	 *
	 * @param IARF_Course_Lifecycle_Transaction_Test_DB $database SQL-aware test connection.
	 */
	private static function assert_no_side_effects( IARF_Course_Lifecycle_Transaction_Test_DB $database ): void {
		self::check( array() === $database->write_calls, 'helper attempted persistent writes' );
		self::check( array() === $database->provider_calls, 'helper attempted provider access' );
		self::check( array() === $database->admission_queries, 'helper bypassed finite read adapter' );
		foreach ( $database->query_names( 'query' ) as $query ) {
			self::check( ! preg_match( '/^(?:START TRANSACTION|COMMIT\b|ROLLBACK\b)/', $query ), 'helper issued transaction control' );
		}
	}

	/**
	 * Extract ordered identities from one exact lock template.
	 *
	 * @param IARF_Course_Lifecycle_Transaction_Test_DB $database SQL-aware test connection.
	 * @param string                                    $template Fixed lock SQL template.
	 * @return array<int,int> IDs in observed lock order.
	 */
	private static function locked_ids( IARF_Course_Lifecycle_Transaction_Test_DB $database, string $template ): array {
		$ids = array();
		foreach ( $database->reference_reads as $read ) {
			if ( $template === $read['template'] ) {
				$ids[] = $read['bindings'][1];
			}
		}
		return $ids;
	}

	/**
	 * Return the exact item lock template for assertions.
	 *
	 * @return string Exact item lock template.
	 */
	private static function item_template_for_test(): string {
		return 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE';
	}

	/**
	 * Return the exact version lock template for assertions.
	 *
	 * @return string Exact version lock template.
	 */
	private static function version_template_for_test(): string {
		return 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE';
	}

	/**
	 * Throw a bounded failure when an acceptance assertion is false.
	 *
	 * @param bool   $condition Assertion condition.
	 * @param string $message Fixed fixture failure text.
	 * @throws RuntimeException When the assertion is false.
	 */
	private static function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( esc_html( $message ) );
		}
	}
};

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Return the standalone fixture's numeric process status only.
exit( $publication_reference_fixture::run() );
