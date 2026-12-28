<?php
/**
 * Synthetic SQL-aware marker-maintenance acceptance and faults.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName.StartWithCapital -- One CLI fixture owns the wpdb and isolated authority stand-ins.
 */

declare(strict_types=1);

define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';

$GLOBALS['marker_actor']       = 7;
$GLOBALS['marker_admin']       = true;
$GLOBALS['marker_cache']       = 0;
$GLOBALS['marker_cache_throw'] = false;
/**
 * Return the synthetic authenticated actor.
 *
 * @return mixed
 */
function get_current_user_id() {
	return $GLOBALS['marker_actor']; }
/**
 * Return the synthetic capability decision.
 *
 * @param string $capability Requested capability.
 * @return mixed
 */
function current_user_can( $capability ) {
	return 'manage_options' === $capability ? $GLOBALS['marker_admin'] : false; }
/**
 * Bind the fixture's capability data to its exact authenticated actor.
 *
 * @param int    $user_id Explicit principal.
 * @param string $capability Requested capability.
 * @return mixed
 */
function user_can( $user_id, $capability ) {
	return (int) $user_id > 0 && (int) $user_id === (int) $GLOBALS['marker_actor'] && 'manage_options' === $capability ? $GLOBALS['marker_admin'] : false;
}
/**
 * Return the synthetic installation identity.
 *
 * @param string $name Option name.
 * @return string|null
 */
function get_option( $name ) {
	return 'home' === $name ? 'https://example.org' : null; }
if ( 'cache_missing' !== ( $argv[1] ?? '' ) ) {
	/**
	 * Count the permitted cache integration and optionally fail.
	 *
	 * @throws RuntimeException On the selected synthetic fault.
	 */
	function free_library_bump_public_cache_version(): void {
		++$GLOBALS['marker_cache'];
		if ( $GLOBALS['marker_cache_throw'] ) {
			throw new RuntimeException( 'synthetic cache fault' );
		}
	}

}

$marker_mode = $argv[1] ?? '';
if ( in_array( $marker_mode, array( 'policy_throw', 'policy_malformed' ), true ) ) {
	/** Isolated fault-only authority; healthy fixtures load the real policy. */
	class IARF_LMS_Access_Policy {
		/**
		 * Exercise isolated malformed/throwing authority behavior.
		 *
		 * @param object $course Current course.
		 * @param int    $actor Explicit principal.
		 * @return mixed
		 * @throws RuntimeException On the selected synthetic fault.
		 */
		public static function can_manage( $course, $actor ) {
			if ( ! is_object( $course ) || 7 !== $actor ) {
				return false;
			}
			if ( 'policy_throw' === $GLOBALS['marker_mode'] ) {
				throw new RuntimeException( 'synthetic policy fault' );
			}
			return 'yes';
		}
	}
} elseif ( 'policy_missing' !== $marker_mode ) {
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
}
if ( in_array( $marker_mode, array( 'classifier_malformed', 'classifier_throw' ), true ) ) {
	/** Isolated unhealthy classifier; healthy fixtures load actual Library code. */
	class Free_Library_LMS_Projection_Classifier {
		/**
		 * Return a malformed consumed shape or throw without healthy authority.
		 *
		 * @param array $item Synthetic item counted only for malformed output.
		 * @return mixed
		 * @throws RuntimeException On the selected synthetic classifier fault.
		 */
		public static function classify( $item ) {
			if ( 'classifier_throw' === $GLOBALS['marker_mode'] ) {
				throw new RuntimeException( 'synthetic classifier fault' );
			}
			return array(
				'kind'   => count( $item ),
				'reason' => null,
			);
		}
	}
} elseif ( 'classifier_missing' !== $marker_mode ) {
	$marker_library_root = getenv( 'IARF_FREE_LIBRARY_ROOT' );
	if ( ! is_string( $marker_library_root ) || '' === $marker_library_root ) {
		throw new RuntimeException( 'Owned marker maintenance needs IARF_FREE_LIBRARY_ROOT, the Library checkout.' );
	}
	if ( realpath( $marker_library_root ) !== $marker_library_root || ! is_dir( $marker_library_root ) ) {
		throw new RuntimeException( 'Invalid explicit Library fixture root.' );
	}
	require_once $marker_library_root . '/free-library/includes/core/class-free-library-lms-projection-classifier.php';
}

/** Reuses actual transaction state/admission/control fixtures, adding business SQL. */
class wpdb extends IARF_Course_Lifecycle_Transaction_Test_DB {
	/**
	 * Synthetic four-table business rows.
	 *
	 * @var array
	 */
	public array $tables = array();
	/**
	 * Checked prepared business reads.
	 *
	 * @var array
	 */
	public array $reads = array();
	/**
	 * Attempted marker updates.
	 *
	 * @var int
	 */
	public int $writes = 0;
	/**
	 * Reserved fixture measurements.
	 *
	 * @var array
	 */
	public array $snapshots = array();
	/**
	 * Owned transaction preimage.
	 *
	 * @var array|null
	 */
	public ?array $snapshot = null;

	/**
	 * Initialize synthetic business and transaction storage.
	 *
	 * @param array $options Finite fault configuration.
	 */
	public function __construct( array $options = array() ) {
		parent::__construct( $options );
		$this->engines['wp_free_library_items'] = 'InnoDB';
		$this->tables                           = array(
			'wp_free_library_items'   => array(),
			'wp_iarf_lms_courses'     => array(),
			'wp_iarf_lms_syllabus'    => array(),
			'wp_iarf_lms_attachments' => array(),
		);
	}

	/**
	 * Execute bounded business reads or delegate table admission.
	 *
	 * @param string $query Prepared statement.
	 * @param mixed  $output WordPress row format.
	 * @return array
	 * @throws RuntimeException On the selected synthetic fault.
	 */
	public function get_results( string $query, $output = null ) {
		if ( false !== strpos( $query, 'information_schema.TABLES' ) ) {
			return parent::get_results( $query, $output );
		}
		$prepared      = $this->consume( $query );
		$this->reads[] = $prepared;
		if ( ! preg_match( '/^SELECT \* FROM %i WHERE %i = %d LIMIT 2(?: FOR UPDATE)?$/', $prepared['sql'] ) || ARRAY_A !== $output ) {
			throw new RuntimeException( 'Unexpected business SQL' );
		}
		list( $table, $field, $id ) = $prepared['bindings'];
		$rows                       = array_values(
			array_filter(
				$this->tables[ $table ],
				static function ( array $row ) use ( $field, $id ): bool {
					return isset( $row[ $field ] ) && (string) $row[ $field ] === (string) $id;
				}
			)
		);
		$rows                       = array_slice( $rows, 0, 2 );
		if ( ! empty( $this->options['read_diagnostic'] ) || ( $this->options['read_fault_after_write'] ?? -1 ) === $this->writes ) {
			$this->last_error = 'synthetic read fault';
		}
		if ( ! empty( $this->options['readback_wrong'] ) && $this->writes > 0 && 'wp_free_library_items' === $table && $rows ) {
			$rows[0]['title'] = 'unexpected persisted field';
		}
		if ( ! empty( $this->options['read_throw'] ) ) {
			throw new RuntimeException( 'synthetic read throw' );
		}
		if ( ! empty( $this->options['read_malformed'] ) ) {
			return array( 'malformed' );
		}
		return $rows;
	}

	/**
	 * Apply marker DML or actual lifecycle control with snapshot semantics.
	 *
	 * @param string $query Prepared statement or literal control.
	 * @return int|false
	 * @throws RuntimeException On the selected synthetic fault.
	 */
	public function query( string $query ) {
		if ( str_starts_with( $query, 'UPDATE ' ) ) {
			$prepared = $this->consume( $query );
			if ( 'UPDATE %i SET extra_data = %s WHERE id = %d AND BINARY extra_data = BINARY %s' !== $prepared['sql'] ) {
				throw new RuntimeException( 'Unexpected DML' );
			}
			list( $table, $target, $id, $before ) = $prepared['bindings'];
			if ( 'wp_free_library_items' !== $table || ! $this->transaction_open ) {
				throw new RuntimeException( 'DML outside owned boundary' );
			}
			++$this->writes;
			if ( ( $this->options['write_false'] ?? -1 ) === $this->writes ) {
				return false;
			}
			if ( ( $this->options['write_throw'] ?? -1 ) === $this->writes ) {
				throw new RuntimeException( 'synthetic write throw' );
			}
			$result = 0;
			if ( empty( $this->options['write_zero'] ) && $this->tables[ $table ][ $id ]['extra_data'] === $before ) {
				$this->tables[ $table ][ $id ]['extra_data'] = $target;
				$result                                      = 1;
			}
			if ( ( $this->options['write_diagnostic'] ?? -1 ) === $this->writes ) {
				$this->last_error = 'synthetic write diagnostic';
			}
			return $result;
		}
		if ( 'START TRANSACTION' === $query ) {
			if ( ! empty( $this->options['start_authority_drift'] ) ) {
				$GLOBALS['marker_actor'] = 8;
			}
			$this->snapshot = $this->tables;
			if ( isset( $this->options['start_drift'] ) ) {
				$this->tables['wp_free_library_items'][101]['title'] = 'concurrent change';
			}
		}
		$result = parent::query( $query );
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $query && ! empty( $this->options['commit_unknown_state'] ) ) {
			$this->options['autocommit_error'] = 'synthetic uncertain connection';
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $query && ! $this->transaction_open && null !== $this->snapshot ) {
			$this->tables   = $this->snapshot;
			$this->snapshot = null;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $query && ! $this->transaction_open ) {
			$this->snapshot = null;
		}
		return $result;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-marker-maintenance-service.php';

/**
 * Build synthetic reciprocal identities and a real service.
 *
 * @param array $options Finite fault configuration.
 * @return array
 */
function marker_fixture( array $options = array() ): array {
	$GLOBALS['marker_actor']       = 7;
	$GLOBALS['marker_admin']       = true;
	$GLOBALS['marker_cache']       = 0;
	$GLOBALS['marker_cache_throw'] = false;
	$db                            = new wpdb( $options );
	$selection                     = array();
	foreach ( array( 'course', 'syllabus', 'attachment' ) as $index => $type ) {
		$item_id   = 101 + $index;
		$entity_id = 'course' === $type ? 11 : 21 + $index;
		$extra     = '{"lms_sync_mode":"owned","lms_source_id":' . $entity_id . ',"lms_entity_type":"' . $type . '","lms_revision_id":17,"nested":{"empty_object":{},"empty_array":[],"fraction":1.0},"edit_url":"https://example.org/edit","approval":false}';
		$db->tables['wp_free_library_items'][ $item_id ] = array(
			'id'               => (string) $item_id,
			'extra_data'       => $extra,
			'lms_mode'         => '1',
			'title'            => 'Synthetic item',
			'author_id'        => '7',
			'permission_group' => 'private',
			'content'          => 'Synthetic body',
			'revision'         => '6',
			'media_id'         => '5',
			'calendar_id'      => null,
		);
		$table                              = array(
			'course'     => 'wp_iarf_lms_courses',
			'syllabus'   => 'wp_iarf_lms_syllabus',
			'attachment' => 'wp_iarf_lms_attachments',
		)[ $type ];
		$db->tables[ $table ][ $entity_id ] = array(
			'id'                    => (string) $entity_id,
			'course_id'             => '11',
			'library_item_id'       => (string) $item_id,
			'library_sync_mode'     => 'owned',
			'published_revision_id' => '17',
			'content'               => 'Synthetic source',
		);
		$selection[]                        = array(
			'item_id'     => $item_id,
			'course_id'   => 11,
			'entity_type' => $type,
			'entity_id'   => $entity_id,
		);
	}
	return array( $db, new IARF_LMS_Library_Marker_Maintenance_Service( $db ), $selection );
}
/**
 * Add the finite historical top-level root placement.
 *
 * @param wpdb  $db Synthetic connection.
 * @param array $selection Existing three-item selection.
 * @return array
 */
function marker_root_witness( wpdb $db, array $selection ): array {
	$selection[0]['entity_type']                            = 'course_root_alias';
	$db->tables['wp_free_library_items'][101]['extra_data'] = '{"lms_course_id":11,"lms_entity_type":"course","lms_sync_mode":"owned","lms_entity_id":0,"lms_source_id":"0","nested":{"empty":{},"fraction":1.0}}';
	$db->tables['wp_iarf_lms_syllabus'][31]                 = array(
		'id'                => '31',
		'course_id'         => '11',
		'library_item_id'   => '101',
		'library_sync_mode' => 'owned',
		'parent_id'         => '0',
		'title'             => 'Synthetic historical placement',
	);
	return $selection;
}
/**
 * Require a persisted behavioral assertion.
 *
 * @param bool   $condition Expected truth.
 * @param string $message Finite fixture explanation.
 */
function marker_assert( bool $condition, string $message ): void {
	iarf_lifecycle_tx_check( $condition, $message ); }
/**
 * Require an exact finite service refusal.
 *
 * @param mixed  $result Service result.
 * @param string $code Expected finite error code.
 */
function marker_error( $result, string $code ): void {
	marker_assert( is_wp_error( $result ) && $code === $result->get_error_code(), 'Expected finite ' . $code ); }
/**
 * Prepare a successful private synthetic plan.
 *
 * @param IARF_LMS_Library_Marker_Maintenance_Service $service Actual maintenance kernel.
 * @param array                                       $selection Synthetic identity selection.
 * @return array
 */
function marker_plan( $service, array $selection ): array {
	$plan = $service->plan( $selection, 7, 'https://example.org' );
	marker_assert( is_array( $plan ), 'Plan refused' );
	return $plan;
}

if ( defined( 'IARF_MARKER_FIXTURE_LIBRARY_ONLY' ) && IARF_MARKER_FIXTURE_LIBRARY_ONLY ) {
	return;
}

if ( '' !== $marker_mode ) {
	list( $db, $service, $selection ) = marker_fixture();
	$result                           = $service->plan( $selection, 7, 'https://example.org' );
	if ( 'cache_missing' === $marker_mode ) {
		$result = $service->apply( $result, 7 );
	}
	marker_error( $result, 'policy_malformed' === $marker_mode ? 'forbidden' : 'unavailable' );
	marker_assert( 0 === $db->writes && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Authority failure controlled database' );
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Finite CLI-only fixture result.
	echo 'PASS ' . $marker_mode . PHP_EOL;
	exit( 0 );
}

$tests   = array();
$tests[] = iarf_lifecycle_tx_case(
	'three_kinds_exact_preservation_inverse_and_noop',
	static function (): void {
		list( $db, $service, $selection ) = marker_fixture();
		$before                           = $db->tables;
		$plan                             = marker_plan( $service, array_reverse( $selection ) );
		marker_assert( 101 === $plan['rows'][0]['item_id'], 'Plan order' );
		marker_assert( ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Plan controls' );
		marker_error( $service->verify( $plan, 7 ), 'conflict' );
		$result = $service->apply( $plan, 7 );
		marker_assert( is_array( $result ) && 'applied' === $result['status'] && 3 === $result['changed_count'] && $result['committed'], 'Apply summary' );
		marker_assert( 4 === count( $db->admission_queries[0]['bindings'] ), 'Wrong footprint' );
		foreach ( $plan['rows'] as $row ) {
			$actual = $db->tables['wp_free_library_items'][ $row['item_id'] ];
			$extra  = json_decode( $actual['extra_data'] );
			marker_assert( $extra->nested->empty_object instanceof stdClass && array() === $extra->nested->empty_array && 1.0 === $extra->nested->fraction && 17 === $extra->lms_revision_id && false === $extra->approval, 'Metadata value/type loss' );
			$actual['extra_data'] = $row['before_extra_data'];
			marker_assert( $actual === $before['wp_free_library_items'][ $row['item_id'] ], 'Unrelated item mutation' );
		}
		marker_assert( is_array( $service->verify( $plan, 7 ) ), 'Read-only desired verification' );
		$writes = $db->writes;
		marker_assert( 'already_applied' === $service->apply( $plan, 7 )['status'] && $writes === $db->writes, 'Replay wrote' );
		marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'] && $before === $db->tables, 'Inverse not exact' );
		marker_assert( 'already_restored' === $service->apply( $plan, 7, true )['status'], 'Inverse replay' );
		marker_assert( is_array( $service->verify( $plan, 7, true ) ), 'Before verify' );
		marker_assert( 4 === $GLOBALS['marker_cache'], 'Cache count' );
		$service->apply( $plan, 7 );
		foreach ( $selection as $identity ) {
			$db->tables['wp_free_library_items'][ $identity['item_id'] ]['extra_data'] = " \n" . $db->tables['wp_free_library_items'][ $identity['item_id'] ]['extra_data'] . ' ';
		}
		$canonical = marker_plan( $service, $selection );
		foreach ( $canonical['rows'] as $row ) {
			marker_assert( $row['before_extra_data'] === $row['after_extra_data'], 'Canonical formatting churn' );
		}
		$writes = $db->writes;
		marker_assert( 0 === $service->apply( $canonical, 7 )['changed_count'] && $writes === $db->writes, 'Noop DML' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'authority_before_database_and_fresh_after_lock',
	static function (): void {
		foreach ( array( 'principal', 'capability', 'home' ) as $fault ) {
			list( $db, $service, $selection ) = marker_fixture();
			if ( 'principal' === $fault ) {
				$GLOBALS['marker_actor'] = 8;
			}
			if ( 'capability' === $fault ) {
				$GLOBALS['marker_admin'] = false;
			}
			marker_error( $service->plan( $selection, 7, 'home' === $fault ? 'https://other.example.org' : 'https://example.org' ), 'forbidden' );
			marker_assert( array() === $db->calls && array() === $db->reads, 'Denied plan touched database' );
		}
		list( $db, $service, $selection ) = marker_fixture();
		$plan                             = marker_plan( $service, $selection );
		$GLOBALS['marker_admin']          = 'truthy';
		$calls                            = count( $db->calls );
		marker_error( $service->apply( $plan, 7 ), 'forbidden' );
		marker_assert( count( $db->calls ) === $calls, 'Denied apply touched database' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'strict_finite_selection_and_plan',
	static function (): void {
		list( $db, $service, $selection ) = marker_fixture();
		foreach ( array( array(), array_merge( $selection, array( $selection[0] ) ), array_fill( 0, 33, $selection[0] ), array( array_merge( $selection[0], array( 'unexpected' => 1 ) ) ), array( array_replace( $selection[0], array( 'item_id' => '101' ) ) ), array( array_replace( $selection[0], array( 'entity_id' => 12 ) ) ) ) as $bad ) {
			marker_error( $service->plan( $bad, 7, 'https://example.org' ), 'invalid' );
		}
		$plan = marker_plan( $service, $selection );
		foreach ( array( 'extra_key', 'digest', 'after', 'before' ) as $fault ) {
			$bad = $plan;
			if ( 'extra_key' === $fault ) {
				$bad['rows'][0]['unexpected'] = 1;
			}
			if ( 'digest' === $fault ) {
				$bad['rows'][0]['before_item_hash'] = 'x';
			}
			if ( 'after' === $fault ) {
				$bad['rows'][0]['after_extra_data'] = str_replace( 'Synthetic', 'forged', $bad['rows'][0]['after_extra_data'] ) . ' ';
			}
			if ( 'before' === $fault ) {
				$bad['rows'][0]['before_extra_data'] = '{"lms_sync_mode":"owned","lms_source_id":11,"secret":"forged"}';
			}
			marker_error( $service->apply( $bad, 7 ), in_array( $fault, array( 'extra_key', 'digest' ), true ) ? 'invalid' : 'conflict' );
		}
		marker_assert( 0 === $db->writes, 'Forged plan wrote' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'binding_and_full_snapshot_drift',
	static function (): void {
		foreach ( array( 'item', 'course', 'binding', 'linked', 'multiple', 'foreign', 'start_drift' ) as $fault ) {
			list( $db, $service, $selection ) = marker_fixture();
			$plan                             = marker_plan( $service, $selection );
			if ( 'item' === $fault ) {
				$db->tables['wp_free_library_items'][101]['revision'] = '7';
			}
			if ( 'course' === $fault ) {
				$db->tables['wp_iarf_lms_courses'][11]['content'] = 'changed';
			}
			if ( 'binding' === $fault ) {
				$db->tables['wp_iarf_lms_syllabus'][22]['content'] = 'changed';
			}
			if ( 'linked' === $fault ) {
				$db->tables['wp_iarf_lms_syllabus'][22]['library_sync_mode'] = 'linked';
			}
			if ( 'multiple' === $fault ) {
				$db->tables['wp_iarf_lms_attachments'][50] = array_replace(
					$db->tables['wp_iarf_lms_attachments'][23],
					array(
						'id'              => '50',
						'library_item_id' => '102',
					)
				);
			}
			if ( 'foreign' === $fault ) {
				$db->tables['wp_iarf_lms_syllabus'][22]['course_id'] = '12';
			}
			if ( 'start_drift' === $fault ) {
				$db->options['start_drift'] = true;
			}
			$before = $db->tables;
			marker_error( $service->apply( $plan, 7 ), 'conflict' );
			marker_assert( 0 === $db->writes && $before === $db->tables && 0 === $GLOBALS['marker_cache'], 'Stale wrote or cache' );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'unsafe_metadata_refused_and_explicit_missing_sync_mode_completed',
	static function (): void {
		foreach ( array( '{"lms_course_id":11,"lms_sync_mode":"linked"}', '{"lms_course_id":12,"lms_sync_mode":"owned"}', '{"lms_sync_mode":"owned","lms_source_id":true}', '{"lms_course_id":11,"lms_entity_id":-2}', '{"lms_course_id":11,"lms_entity_id":1.5}', '{"lms_course_id":11,"lms_entity_type":[]}', '{"lms_course_id":11,"x":90071992547409930001}', '{"lms_course_id":11,"x":1,"x":2}', '{"lms_course_id":11,"x":1e1}', '[]' ) as $extra ) {
			list( $db, $service, $selection )                       = marker_fixture();
			$db->tables['wp_free_library_items'][101]['extra_data'] = $extra;
			marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'conflict' );
		}
		list( $db, $service, $selection )                       = marker_fixture();
		$db->tables['wp_free_library_items'][101]['extra_data'] = '{"lms_course_id":12,"lms_entity_id":11,"lms_entity_type":"course","lms_source_id":11}';
		marker_error( $service->plan( array( $selection[0] ), 7, 'https://example.org' ), 'conflict' );
		$legacy_metadata = array(
			'absent_both' => '{"lms_course_id":11,"unknown_nested":{"status":"kept","deep":{"flag":true,"values":[1,2]}}}',
			'string_course_id' => '{"lms_course_id":"11","unknown_nested":{"status":"kept","deep":{"flag":true,"values":[1,2]}}}',
			'absent_type' => '{"lms_course_id":11,"lms_sync_mode":"","unknown_nested":{"status":"kept","deep":{"flag":true,"values":[1,2]}}}',
			'absent_sync' => '{"lms_course_id":11,"lms_entity_type":"","unknown_nested":{"status":"kept","deep":{"flag":true,"values":[1,2]}}}',
			'empty_both'  => '{"lms_course_id":11,"lms_entity_type":"","lms_sync_mode":"","unknown_nested":{"status":"kept","deep":{"flag":true,"values":[1,2]}}}',
		);
		foreach ( $legacy_metadata as $case => $raw ) {
			list( $db, $service, $selection )                       = marker_fixture();
			$db->tables['wp_free_library_items'][101]['extra_data'] = $raw;
			$before                                             = $db->tables;
			$plan                                               = marker_plan( $service, array( $selection[0] ) );
			$extra                                              = json_decode( $plan['rows'][0]['after_extra_data'] );
			$markers                                            = array();
			foreach ( get_object_vars( $extra ) as $key => $value ) {
				if ( 0 === strpos( $key, 'lms_' ) ) {
					$markers[ $key ] = $value;
				}
			}
			$expected_markers = array(
				'lms_course_id'   => 11,
				'lms_entity_id'   => 11,
				'lms_entity_type' => 'course',
				'lms_source_id'   => 11,
				'lms_sync_mode'   => 'owned',
			);
			ksort( $markers );
			ksort( $expected_markers );
			marker_assert( $expected_markers === $markers, 'Wrong canonical markers for ' . $case );
			marker_assert( ! property_exists( $extra, 'lms_revision_id' ), 'Legacy revision fabricated for ' . $case );
			marker_assert(
				is_object( $extra->unknown_nested ?? null )
				&& 'kept' === ( $extra->unknown_nested->status ?? null )
				&& true === ( $extra->unknown_nested->deep->flag ?? null )
				&& array( 1, 2 ) === ( $extra->unknown_nested->deep->values ?? null ),
				'Unknown nested metadata lost for ' . $case
			);
			marker_assert( 'applied' === $service->apply( $plan, 7 )['status'], 'Legacy course completion failed for ' . $case );
			$expected_tables = $before;
			$expected_tables['wp_free_library_items'][101]['extra_data'] = $plan['rows'][0]['after_extra_data'];
			marker_assert( $expected_tables === $db->tables, 'Completion changed a non-extra_data table value for ' . $case );
			$writes = $db->writes;
			$cache  = $GLOBALS['marker_cache'];
			$tables = $db->tables;
			marker_assert( is_array( $service->verify( $plan, 7 ) ), 'Applied state did not verify for ' . $case );
			marker_assert( $writes === $db->writes && $cache === $GLOBALS['marker_cache'] && $tables === $db->tables, 'Verify wrote or invalidated cache for ' . $case );
			marker_assert( 'already_applied' === $service->apply( $plan, 7 )['status'], 'Replay failed for ' . $case );
			marker_assert( $writes === $db->writes && $tables === $db->tables, 'Replay issued item/course/binding DML or changed table witnesses for ' . $case );
			marker_assert( $cache + 1 === $GLOBALS['marker_cache'], 'Replay did not make exactly one normal cache refresh attempt for ' . $case );
			marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'], 'Exact restore failed for ' . $case );
			marker_assert( $before === $db->tables, 'Inverse did not restore raw preimage for ' . $case );
			marker_assert( is_array( $service->verify( $plan, 7, true ) ), 'Restored state did not verify for ' . $case );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'finite_missing_sync_mode_repair_preserves_ordinary_families',
	static function (): void {
		$cases     = array(
			'course'     => 'absent',
			'syllabus'   => 'null',
			'attachment' => 'empty',
		);
		$positions = array(
			'course'     => 0,
			'syllabus'   => 1,
			'attachment' => 2,
		);
		foreach ( $cases as $entity_type => $sync_mode_shape ) {
			list( $db, $service, $selection ) = marker_fixture();

			$identity = $selection[ $positions[ $entity_type ] ];
			$extra    = json_decode( $db->tables['wp_free_library_items'][ $identity['item_id'] ]['extra_data'] );

			$extra->lms_course_id = $identity['course_id'];
			$extra->lms_entity_id = $identity['entity_id'];
			if ( 'absent' === $sync_mode_shape ) {
				unset( $extra->lms_sync_mode );
			} else {
				$extra->lms_sync_mode = 'null' === $sync_mode_shape ? null : '';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Synthetic metadata for the isolated SQL-aware fixture.
			$raw = json_encode( $extra, JSON_PRESERVE_ZERO_FRACTION );
			marker_assert( is_string( $raw ), 'Synthetic missing-mode metadata did not encode' );
			$db->tables['wp_free_library_items'][ $identity['item_id'] ]['extra_data'] = $raw;
			$classification = Free_Library_LMS_Projection_Classifier::classify( $db->tables['wp_free_library_items'][ $identity['item_id'] ] );
			marker_assert( 'ambiguous' === $classification['kind'] && 'missing_lms_sync_mode' === $classification['reason'], 'Missing-mode classifier state changed for ' . $entity_type );

			$before = $db->tables;
			$plan   = marker_plan( $service, array( $identity ) );
			marker_assert( 'applied' === $service->apply( $plan, 7 )['status'], 'Missing-mode marker completion failed for ' . $entity_type );
			$expected = $before;
			$expected['wp_free_library_items'][ $identity['item_id'] ]['extra_data'] = $plan['rows'][0]['after_extra_data'];
			marker_assert( $expected === $db->tables, 'Completion changed unrelated state for ' . $entity_type );
			$writes = $db->writes;
			$cache  = $GLOBALS['marker_cache'];
			marker_assert( is_array( $service->verify( $plan, 7 ) ), 'Missing-mode after-state did not verify for ' . $entity_type );
			marker_assert( $writes === $db->writes && $cache === $GLOBALS['marker_cache'] && $expected === $db->tables, 'Missing-mode verification wrote or refreshed cache for ' . $entity_type );
			marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'], 'Missing-mode inverse failed for ' . $entity_type );
			marker_assert( $before === $db->tables, 'Missing-mode inverse did not preserve exact preimage for ' . $entity_type );
			marker_assert( is_array( $service->verify( $plan, 7, true ) ), 'Missing-mode before-state did not verify for ' . $entity_type );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'native_zero_completion_respects_real_classifier',
	static function (): void {
		foreach ( array( 0, '0' ) as $zero ) {
			list( $db, $service, $selection ) = marker_fixture();
			$extra                            = array(
				'lms_course_id' => 11,
				'lms_sync_mode' => 'owned',
				'lms_entity_id' => $zero,
				'lms_source_id' => $zero,
			);
		 // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Synthetic CLI metadata without WordPress runtime.
			$db->tables['wp_free_library_items'][101]['extra_data'] = json_encode( $extra );
			$plan = marker_plan( $service, array( $selection[0] ) );
			marker_assert( 'applied' === $service->apply( $plan, 7 )['status'], 'Admitted zero entity/source not completed' );
			marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'], 'Zero preimage inverse not exact' );
		}
		list( $db, $service, $selection )                       = marker_fixture();
		$db->tables['wp_free_library_items'][102]['extra_data'] = '{"lms_course_id":0,"lms_sync_mode":"owned","lms_source_id":22,"lms_entity_id":0}';
		marker_assert( is_array( $service->apply( marker_plan( $service, array( $selection[1] ) ), 7 ) ), 'Native zero course refused' );
		list( $db, $service, $selection )                       = marker_fixture();
		$db->tables['wp_free_library_items'][102]['extra_data'] = '{"lms_course_id":"0","lms_sync_mode":"owned","lms_source_id":22}';
		marker_error( $service->plan( array( $selection[1] ), 7, 'https://example.org' ), 'conflict' );
		foreach ( array( '{"lms_course_id":0,"lms_sync_mode":"owned","lms_source_id":0}', '{"lms_course_id":11,"lms_entity_id":"00"}', '{"lms_course_id":11,"lms_entity_id":0.0}', '{"lms_course_id":11,"lms_entity_id":false}' ) as $extra ) {
			list( $db, $service, $selection )                       = marker_fixture();
			$db->tables['wp_free_library_items'][101]['extra_data'] = $extra;
			marker_error( $service->plan( array( $selection[0] ), 7, 'https://example.org' ), 'conflict' );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'batch_faults_roll_back_first_write',
	static function (): void {
		foreach ( array( array( 'write_false' => 2 ), array( 'write_throw' => 2 ), array( 'write_diagnostic' => 2 ), array( 'read_fault_after_write' => 3 ), array( 'readback_wrong' => true ), array( 'write_zero' => true ) ) as $options ) {
			list( $db, $service, $selection ) = marker_fixture( $options );
			$before                           = $db->tables;
			$plan                             = marker_plan( $service, $selection );
			$result                           = $service->apply( $plan, 7 );
			marker_assert( is_wp_error( $result ) && $before === $db->tables && ! $db->transaction_open && 0 === $GLOBALS['marker_cache'], 'Precommit fault not restored' );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'admission_borrowed_unknown_noninnodb',
	static function (): void {
		foreach ( array( array( 'transaction_open' => true ), array( 'autocommit' => 0 ), array( 'autocommit' => null ), array( 'engine_overrides' => array( 'free_library_items' => 'MyISAM' ) ), array( 'omit' => 'iarf_lms_syllabus' ), array( 'schema_diagnostic' => 'synthetic' ) ) as $options ) {
			list( $db, $service, $selection ) = marker_fixture( $options );
			$plan                             = marker_plan( $service, $selection );
			if ( array_key_exists( 'autocommit', $options ) ) {
				$db->autocommit = $options['autocommit'];
			}
			marker_error( $service->apply( $plan, 7 ), 'unavailable' );
			marker_assert( 0 === $db->writes && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Rejected admission controlled transaction' );
		}
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'false_commit_pending_vs_applied_and_cleanup_uncertainty',
	static function (): void {
		foreach ( array( false, true ) as $pending ) {
			list( $db, $service, $selection ) = marker_fixture(
				array(
					'commit_result'       => false,
					'commit_stays_active' => $pending,
				)
			);
			$before                           = $db->tables;
			$plan                             = marker_plan( $service, $selection );
			marker_error( $service->apply( $plan, 7 ), 'commit_unknown' );
			marker_assert( ( $before === $db->tables ) === $pending && 0 === $GLOBALS['marker_cache'], 'Commit uncertainty compensated applied data or cached' );
			marker_assert( in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->query_names( 'query' ), true ) === $pending, 'Wrong false-commit rollback' );
		}
		list( $db, $service, $selection ) = marker_fixture(
			array(
				'write_false'     => 2,
				'rollback_result' => false,
			)
		);
		marker_error( $service->apply( marker_plan( $service, $selection ), 7 ), 'rollback_unverified' );
		marker_assert( 0 === $GLOBALS['marker_cache'], 'Uncertain rollback cached' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'cache_pending_zero_dml_replay_and_inverse_stale',
	static function (): void {
		list( $db, $service, $selection ) = marker_fixture();
		$before                           = $db->tables;
		$plan                             = marker_plan( $service, $selection );
		$GLOBALS['marker_cache_throw']    = true;
		$error                            = $service->apply( $plan, 7 );
		marker_error( $error, 'cache_pending' );
		marker_assert( true === $error->get_error_data()['committed'] && $before !== $db->tables && ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->query_names( 'query' ), true ), 'Cache fault compensated' );
		$GLOBALS['marker_cache_throw'] = false;
		$writes                        = $db->writes;
		marker_assert( 'already_applied' === $service->apply( $plan, 7 )['status'] && $writes === $db->writes && 2 === $GLOBALS['marker_cache'], 'Cache replay not exact' );
		$db->tables['wp_free_library_items'][102]['title'] = 'later edit';
		$state = $db->tables;
		marker_error( $service->apply( $plan, 7, true ), 'conflict' );
		marker_assert( $state === $db->tables, 'Stale inverse restored' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'mixed_changed_state_refused',
	static function (): void {
		list( $db, $service, $selection ) = marker_fixture();
		$plan                             = marker_plan( $service, $selection );
		$db->tables['wp_free_library_items'][101]['extra_data'] = $plan['rows'][0]['after_extra_data'];
		$before = $db->tables;
		marker_error( $service->apply( $plan, 7 ), 'conflict' );
		marker_assert( 0 === $db->writes && $before === $db->tables, 'Mixed state finished batch' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'fresh_authority_prepare_read_start_and_unknown_commit_faults',
	static function (): void {
		foreach ( array(
			array( 'start_authority_drift' => true ),
			array( 'start_diagnostic' => true ),
			array(
				'start_result' => false,
				'start_opens'  => true,
			),
			array( 'start_throw' => true ),
			array( 'readback_wrong' => true ),
		) as $options ) {
			list( $db, $service, $selection ) = marker_fixture( $options );
			$plan                             = marker_plan( $service, $selection );
			$before                           = $db->tables;
			marker_assert( is_wp_error( $service->apply( $plan, 7 ) ) && $before === $db->tables && 0 === $GLOBALS['marker_cache'], 'Start/authority fault changed state' );
		}
		foreach ( array( 'prepare_diagnostic', 'malformed_prepare', 'read_diagnostic', 'read_throw', 'read_malformed' ) as $fault ) {
			list( $db, $service, $selection ) = marker_fixture();
			$db->options[ $fault ]            = true;
			marker_error( $service->plan( $selection, 7, 'https://example.org' ), 'unavailable' );
			marker_assert( 0 === $db->writes && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Planning diagnostic controlled database' );
		}
		list( $db, $service, $selection ) = marker_fixture(
			array(
				'commit_result'        => false,
				'commit_unknown_state' => true,
			)
		);
		$before                           = $db->tables;
		$plan                             = marker_plan( $service, $selection );
		marker_error( $service->apply( $plan, 7 ), 'commit_unknown' );
		marker_assert( $before !== $db->tables && 0 === $GLOBALS['marker_cache'] && ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->query_names( 'query' ), true ), 'Unknown postcommit state compensated or cached' );
	}
);
foreach ( array( 'policy_throw', 'policy_malformed', 'policy_missing', 'classifier_missing', 'classifier_malformed', 'classifier_throw', 'cache_missing' ) as $fault ) {
	$tests[] = iarf_lifecycle_tx_case(
		$fault,
		static function () use ( $fault ): void {
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Isolated PHP fixture of missing/throwing/malformed class authority.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $fault ), $output, $status );
			marker_assert( 0 === $status, 'Authority subprocess failed' );
		}
	);
}
$tests[] = iarf_lifecycle_tx_case(
	'finite_root_marker_repair_and_exact_inverse',
	static function (): void {
		list( $db, $service, $selection ) = marker_fixture();
		$selection                        = marker_root_witness( $db, $selection );
		$before                           = $db->tables;
		$ordinary                         = $selection;
		$ordinary[0]['entity_type']       = 'course';
		marker_error( $service->plan( $ordinary, 7, 'https://example.org' ), 'conflict' );
		$plan  = marker_plan( $service, $selection );
		$extra = json_decode( $plan['rows'][0]['after_extra_data'] );
		marker_assert( 'course' === $extra->lms_entity_type && 11 === $extra->lms_entity_id && 11 === $extra->lms_source_id, 'Witness leaked into markers' );
		marker_assert( 'applied' === $service->apply( $plan, 7 )['status'], 'Root marker apply' );
		marker_assert( 'already_applied' === $service->apply( $plan, 7 )['status'], 'Root marker replay' );
		marker_assert( 'restored' === $service->apply( $plan, 7, true )['status'] && $before === $db->tables, 'Root marker inverse' );
	}
);
$tests[] = iarf_lifecycle_tx_case(
	'root_witness_refuses_other_claims_and_marker_contradictions',
	static function (): void {
		foreach ( array( 'extra', 'foreign', 'nested', 'linked', 'course', 'type', 'sync', 'sync_absent', 'sync_null', 'sync_empty', 'entity', 'source', 'json', 'tuple', 'container' ) as $fault ) {
			list( $db, $service, $selection ) = marker_fixture();
			$selection                        = marker_root_witness( $db, $selection );
			if ( 'extra' === $fault ) {
				$db->tables['wp_iarf_lms_attachments'][41] = $db->tables['wp_iarf_lms_syllabus'][31];
			} elseif ( in_array( $fault, array( 'foreign', 'nested', 'linked' ), true ) ) {
				$key = array(
					'foreign' => 'course_id',
					'nested'  => 'parent_id',
					'linked'  => 'library_sync_mode',
				)[ $fault ];
				$db->tables['wp_iarf_lms_syllabus'][31][ $key ] = 'linked' === $fault ? 'linked' : '99';
			} elseif ( 'tuple' === $fault ) {
				$selection[0]['entity_id'] = 99;
			} elseif ( 'container' === $fault ) {
				$selection[0]['entity_type'] = 'source_container';
			} else {
				$raw = &$db->tables['wp_free_library_items'][101]['extra_data'];
				$raw = match ( $fault ) {
					'course' => str_replace( '"lms_course_id":11', '"lms_course_id":0', $raw ),
					'type' => str_replace( '"course"', '"syllabus"', $raw ),
					'sync' => str_replace( '"owned"', '"linked"', $raw ),
					'sync_absent' => str_replace( '"lms_sync_mode":"owned",', '', $raw ),
					'sync_null' => str_replace( '"lms_sync_mode":"owned"', '"lms_sync_mode":null', $raw ),
					'sync_empty' => str_replace( '"lms_sync_mode":"owned"', '"lms_sync_mode":""', $raw ),
					'entity' => str_replace( '"lms_entity_id":0', '"lms_entity_id":99', $raw ),
					'source' => str_replace( '"lms_source_id":"0"', '"lms_source_id":99', $raw ),
					'json' => str_replace( '"lms_course_id":11', '"lms_course_id":11,"lms_course_id":11', $raw ),
				};
				unset( $raw );
			}
			marker_assert( is_wp_error( $service->plan( $selection, 7, 'https://example.org' ) ) && 0 === $db->writes, 'Unsafe root witness admitted: ' . $fault );
		}
	}
);
$failed  = array_filter(
	$tests,
	static function ( array $test ): bool {
		return ! $test['passed'];
	}
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- CLI-only fixture; WordPress runtime is not loaded.
echo json_encode(
	array(
		'passed' => count( $tests ) - count( $failed ),
		'failed' => count( $failed ),
		'tests'  => $tests,
	),
	JSON_PRETTY_PRINT
) . PHP_EOL;
exit( $failed ? 1 : 0 );
