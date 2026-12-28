<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Executable finite CLI contract fixture follows the existing test filename family.
/**
 * Actual attachment reference owner tested with a finite native-free database double.
 *
 * This models fixed responses and exact SQL requests, never native lock behavior.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

/** Minimal CLI error fixture with inspectable finite payload. */
final class WP_Error {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	private string $code;
	/**
	 * Error message.
	 *
	 * @var string
	 */
	private string $message;
	/**
	 * Error payload.
	 *
	 * @var mixed
	 */
	private mixed $data;

	/**
	 * Store the owner's unchanged finite error.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param mixed  $data Error data.
	 */
	public function __construct( string $code, string $message, mixed $data ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	/**
	 * Inspect exact finite error fields.
	 *
	 * @return array
	 */
	public function fields(): array {
		return array( $this->code, $this->message, $this->data );
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Self-contained executable test carries only finite collaborators.
/** Finite double: no transaction, write, cache, or provider methods exist. */
final class IARF_Attachment_Reference_Test_DB {
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Canonical test prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'fixture_';
	/**
	 * Mutable driver diagnostic.
	 *
	 * @var mixed
	 */
	public mixed $last_error = '';
	/**
	 * Recorded preparation and read events.
	 *
	 * @var array
	 */
	public array $events = array();
	/**
	 * Fixed rows and selected fault.
	 *
	 * @var array
	 */
	public array $fixture;
	/**
	 * Executed read ordinal.
	 *
	 * @var int
	 */
	private int $reads = 0;

	/**
	 * Use fixed rows without supplying any mutation API.
	 *
	 * @param array $fixture Finite responses and faults.
	 */
	public function __construct( array $fixture ) {
		$this->fixture = $fixture;
	}

	/**
	 * Record the exact template and scalar bindings, without interpreting SQL.
	 *
	 * @param string $sql SQL template.
	 * @param mixed  ...$bindings Exact bindings.
	 * @return array Finite prepared token.
	 * @throws RuntimeException On the selected finite fault or unexpected query.
	 */
	public function prepare( string $sql, mixed ...$bindings ): array {
		$this->events[] = array( 'prepare', $sql, $bindings );
		if ( ! empty( $this->fixture['prepare_throw'] ) ) {
			throw new RuntimeException( 'Finite prepare fault.' );
		}
		return array( $sql, $bindings );
	}

	/**
	 * Read only an exact current schema query.
	 *
	 * @param array $query Prepared token.
	 * @return mixed Finite engine evidence.
	 * @throws RuntimeException On the selected finite fault or unexpected query.
	 */
	public function get_var( array $query ): mixed {
		$this->events[] = array( 'engine', $query );
		if ( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s' !== $query[0] || count( $query[1] ) !== 1 ) {
			throw new RuntimeException( 'Unknown schema request.' );
		}
		$table = $query[1][0];
		if ( ! in_array( $table, array( 'fixture_free_library_items', 'fixture_free_library_item_versions' ), true ) ) {
			throw new RuntimeException( 'Unknown schema binding.' );
		}
		return $this->response( $this->fixture['engines'][ $table ] ?? 'InnoDB' );
	}

	/**
	 * Read only exact item/version shared current identity queries.
	 *
	 * @param array  $query Prepared token.
	 * @param string $format Required associative result format.
	 * @return mixed Finite row evidence.
	 * @throws RuntimeException On the selected finite fault or unexpected query.
	 */
	public function get_row( array $query, string $format ): mixed {
		$this->events[] = array( 'row', $query, $format );
		if ( ARRAY_A !== $format || count( $query[1] ) !== 2 || ! is_int( $query[1][1] ) || $query[1][1] < 1 ) {
			throw new RuntimeException( 'Unknown row binding or format.' );
		}
		if ( 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE' === $query[0] && 'fixture_free_library_items' === $query[1][0] ) {
			return $this->response( $this->fixture['items'][ $query[1][1] ] ?? null );
		}
		if ( 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE' === $query[0] && 'fixture_free_library_item_versions' === $query[1][0] ) {
			return $this->response( $this->fixture['versions'][ $query[1][1] ] ?? null );
		}
		throw new RuntimeException( 'Unknown row request.' );
	}

	/**
	 * Model one selected evidence fault without native database claims.
	 *
	 * @param mixed $healthy Healthy response.
	 * @return mixed Selected response.
	 * @throws RuntimeException On the selected finite fault or unexpected query.
	 */
	private function response( mixed $healthy ): mixed {
		++$this->reads;
		if ( ( $this->fixture['fault_at'] ?? 0 ) !== $this->reads ) {
			return $healthy;
		}
		if ( ! empty( $this->fixture['throw'] ) ) {
			throw new RuntimeException( 'Finite selected read fault.' );
		}
		$this->last_error = array_key_exists( 'diagnostic', $this->fixture ) ? $this->fixture['diagnostic'] : '';
		return array_key_exists( 'response', $this->fixture ) ? $this->fixture['response'] : $healthy;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-library-attachment-reference-admission.php';

$GLOBALS['iarf_reference_test_count']       = 0;
$GLOBALS['iarf_reference_test_failures']    = array();
$GLOBALS['iarf_reference_test_state_calls'] = 0;
$GLOBALS['iarf_reference_test_state']       = true;

/**
 * Assert one exact result and unchanged inputs, returning the recorded double.
 *
 * @param string $name Case name.
 * @param array  $attachment Actual prepared fixture.
 * @param array  $options Normalized options fixture.
 * @param array  $fixture Finite database fixture.
 * @param int    $status Expected status, zero means true.
 * @return IARF_Attachment_Reference_Test_DB
 */
function iarf_reference_test_case( string $name, array $attachment, array $options, array $fixture = array(), int $status = 0 ): IARF_Attachment_Reference_Test_DB { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- Executable CLI assertions accompany their finite collaborator fixtures.
	global $wpdb;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberately bind the actual owner to the finite CLI connection.
	$wpdb   = new IARF_Attachment_Reference_Test_DB( $fixture );
	$before = array( $attachment, $options );
	$result = IARF_LMS_Library_Attachment_Reference_Admission::admit( $attachment, $options );
	$expect = 409 === $status
		? array( 'syllabus_library_reference_changed', 'Course material Library references changed.', array( 'status' => 409 ) )
		: array( 'syllabus_library_reference_unavailable', 'Course material Library references are unavailable.', array( 'status' => 503 ) );
	$passed = 0 === $status ? true === $result : $result instanceof WP_Error && $result->fields() === $expect;
	iarf_reference_test_assert( $name, $passed && array( $attachment, $options ) === $before );
	return $wpdb;
}

/**
 * Accumulate finite checks without throwing before the complete report.
 *
 * @param string $name Check name.
 * @param bool   $passed Exact check result.
 * @return void
 */
function iarf_reference_test_assert( string $name, bool $passed ): void {
	++$GLOBALS['iarf_reference_test_count'];
	if ( ! $passed ) {
		$GLOBALS['iarf_reference_test_failures'][] = $name;
	}
}

$neutral = array(
	'library_item_id'       => '000',
	'file_version_id'       => 'invalid ignored alias',
	'ignored_submitted_pin' => 'invalid',
);
$db      = iarf_reference_test_case( 'neutral_without_helper', $neutral, array() );
iarf_reference_test_assert( 'neutral_no_calls_without_helper', array() === $db->events && 0 === $GLOBALS['iarf_reference_test_state_calls'] );
$db = iarf_reference_test_case(
	'positive_without_helper',
	array(
		'library_item_id' => 2,
	),
	array(),
	array(),
	503
);
iarf_reference_test_assert( 'missing_helper_no_queries', array() === $db->events );

// Conditional declaration executes only after the absent-helper cases above.
if ( ! class_exists( 'Free_Library_Transaction_State', false ) ) {
	// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Conditional optional helper fixture must be absent for the initial cases.
	/** Optional active-proof fixture; no transaction controls are provided. */
	final class Free_Library_Transaction_State {
	// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
		/**
		 * Return exact configured active evidence or the selected exception.
		 *
		 * @param mixed $database Actual caller double.
		 * @return mixed Active proof.
		 * @throws RuntimeException On the selected finite fault or unexpected query.
		 */
		public static function is_active( mixed $database ): mixed {
			++$GLOBALS['iarf_reference_test_state_calls'];
			if ( 'throw' === $GLOBALS['iarf_reference_test_state'] ) {
				throw new RuntimeException( 'Finite active proof fault.' );
			}
			if ( $database !== $GLOBALS['wpdb'] ) {
				throw new RuntimeException( 'Wrong active proof principal.' );
			}
			return $GLOBALS['iarf_reference_test_state'];
		}
	}
}

$attachment = array(
	'library_item_id'   => '09',
	'file_version_id'   => 'invalid ignored alias',
	'physical_metadata' => array( 'retained' => true ),
);
$options    = array(
	array(
		'library_item_id' => '3',
		'version_ids'     => array( '12', 11, '012' ),
		'metadata'        => array( 'ignored' => new stdClass() ),
	),
	array(
		'library_item_id' => 2,
		'version_ids'     => array(),
	),
	array(
		'library_item_id' => 3,
		'version_ids'     => array( 11 ),
	),
);
$fixture    = array(
	'items'    => array(
		2 => array( 'id' => '2' ),
		3 => array( 'id' => 3 ),
		9 => array( 'id' => '0009' ),
	),
	'versions' => array(
		11 => array(
			'id'      => '11',
			'item_id' => '3',
		),
		12 => array(
			'id'      => 12,
			'item_id' => 3,
		),
		42 => array(
			'id'      => 42,
			'item_id' => 777,
		),
	),
);
$db         = iarf_reference_test_case( 'healthy_sorted_root_and_catalogue_options_ignores_alias', $attachment, $options, $fixture );
$expected   = array();
foreach ( array( 'fixture_free_library_items', 'fixture_free_library_item_versions' ) as $table ) {
	$token      = array( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', array( $table ) );
	$expected[] = array( 'prepare', $token[0], $token[1] );
	$expected[] = array( 'engine', $token );
}
foreach ( array(
	'fixture_free_library_items'         => array( 2, 3, 9 ),
	'fixture_free_library_item_versions' => array( 11, 12 ),
) as $table => $ids ) {
	foreach ( $ids as $reference_id ) {
		$sql        = 'fixture_free_library_items' === $table ? 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE' : 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE';
		$token      = array( $sql, array( $table, $reference_id ) );
		$expected[] = array( 'prepare', $sql, $token[1] );
		$expected[] = array( 'row', $token, ARRAY_A );
	}
}
iarf_reference_test_assert( 'exact_deduplicated_sorted_items_then_versions_and_engines', $expected === $db->events );

foreach ( array( false, null, 1, '1', 'throw' ) as $state ) {
	$GLOBALS['iarf_reference_test_state'] = $state;
	$db                                   = iarf_reference_test_case( 'bad_active_proof_' . get_debug_type( $state ), $attachment, $options, $fixture, 503 );
	iarf_reference_test_assert( 'bad_active_no_queries', array() === $db->events );
}
$GLOBALS['iarf_reference_test_state'] = true;
$before_calls                         = $GLOBALS['iarf_reference_test_state_calls'];
$db                                   = iarf_reference_test_case( 'neutral_with_helper', $neutral, array() );
iarf_reference_test_assert( 'neutral_no_state_or_queries', $before_calls === $GLOBALS['iarf_reference_test_state_calls'] && array() === $db->events );

$db = iarf_reference_test_case(
	'primary_only',
	array(
		'library_item_id' => 9,
	),
	array(),
	$fixture
);
iarf_reference_test_assert( 'primary_only_consumed_table', 4 === count( $db->events ) && 'fixture_free_library_items' === $db->events[1][1][1][0] );
foreach ( array( 42, 999, 'invalid', null, array(), new stdClass() ) as $ignored_alias ) {
	$db = iarf_reference_test_case(
		'ignored_alias_without_root_or_options',
		array(
			'library_item_id' => 0,
			'file_version_id' => $ignored_alias,
		),
		array(),
		$fixture
	);
	iarf_reference_test_assert( 'ignored_alias_no_state_or_queries', array() === $db->events );
	$db = iarf_reference_test_case(
		'ignored_alias_with_current_root_and_options',
		array(
			'library_item_id' => 9,
			'file_version_id' => $ignored_alias,
		),
		$options,
		$fixture
	);
	iarf_reference_test_assert( 'ignored_alias_does_not_change_locks', $expected === $db->events );
}
iarf_reference_test_case(
	'option_without_primary',
	array(
		'library_item_id' => 0,
	),
	array( $options[0] ),
	$fixture
);

foreach ( array(
	'items'    => array( 2, 3, 9 ),
	'versions' => array( 11, 12 ),
) as $kind => $ids ) {
	foreach ( $ids as $reference_id ) {
		$missing = $fixture;
		unset( $missing[ $kind ][ $reference_id ] );
		iarf_reference_test_case( 'missing_' . $kind . '_' . $reference_id, $attachment, $options, $missing, 409 );
	}
}
$foreign                            = $fixture;
$foreign['versions'][11]['item_id'] = 2;
iarf_reference_test_case( 'foreign_option_version', $attachment, $options, $foreign, 409 );
$conflict                   = $options;
$conflict[1]['version_ids'] = array( 11 );
iarf_reference_test_case( 'same_pin_conflicting_option_owners', $attachment, $conflict, $fixture, 409 );

foreach ( array( true, false, 1.0, -1, '-1', '1e2', '1.0', '', ' 1', '1 ', '+1', null, array(), new stdClass(), (string) PHP_INT_MAX . '0' ) as $bad ) {
	foreach ( array( 'library_item_id' ) as $field ) {
		$invalid           = $attachment;
		$invalid[ $field ] = $bad;
		$db                = iarf_reference_test_case( 'malformed_attachment_' . $field, $invalid, $options, $fixture, 503 );
		iarf_reference_test_assert( 'malformed_attachment_no_queries', array() === $db->events );
	}
	$invalid                       = $options;
	$invalid[0]['library_item_id'] = $bad;
	iarf_reference_test_case( 'malformed_option_item', $attachment, $invalid, $fixture, 503 );
	$invalid                   = $options;
	$invalid[0]['version_ids'] = array( $bad );
	iarf_reference_test_case( 'malformed_option_version', $attachment, $invalid, $fixture, 503 );
}
foreach ( array( 'library_item_id' ) as $field ) {
	$invalid = $attachment;
	unset( $invalid[ $field ] );
	iarf_reference_test_case( 'missing_attachment_field', $invalid, $options, $fixture, 503 );
}
foreach ( array(
	array(
		'library_item_id' => 0,
		'version_ids'     => array(),
	),
	array(
		'library_item_id' => 3,
		'version_ids'     => array( 0 ),
	),
	array( 'library_item_id' => 3 ),
	array( 'version_ids' => array() ),
	array(
		'library_item_id' => 3,
		'version_ids'     => array( 1 => 11 ),
	),
	array(
		'library_item_id' => 3,
		'version_ids'     => '11',
	),
	false,
) as $bad_option ) {
	iarf_reference_test_case( 'malformed_option_shape', $attachment, array( $bad_option ), $fixture, 503 );
}
iarf_reference_test_case( 'nonlist_options', $attachment, array( 1 => $options[0] ), $fixture, 503 );

// Every engine and selected item/version read is faulted independently.
foreach ( range( 1, 7 ) as $ordinal ) {
	foreach ( array( array( 'diagnostic' => 'driver fault' ), array( 'diagnostic' => false ), array( 'diagnostic' => null ), array( 'diagnostic' => array() ), array( 'throw' => true ) ) as $fault ) {
		iarf_reference_test_case( 'selected_fault_' . $ordinal, $attachment, $options, array_merge( $fixture, $fault, array( 'fault_at' => $ordinal ) ), 503 );
	}
	$bad_rows = $ordinal < 3 ? array( null, false, 1, array(), 'MyISAM', 'innodb', '' ) : array( false, 'row', new stdClass(), array(), array( 'id' => 0 ), array( 'id' => 999 ), array( 'id' => true ), array( 'id' => '1e2' ), array( 'id' => (string) PHP_INT_MAX . '0' ) );
	foreach ( $bad_rows as $bad_row ) {
		iarf_reference_test_case(
			'malformed_selected_evidence_' . $ordinal,
			$attachment,
			$options,
			array_merge(
				$fixture,
				array(
					'fault_at' => $ordinal,
					'response' => $bad_row,
				)
			),
			503
		);
	}
}
foreach ( array( 11, 12 ) as $reference_id ) {
	foreach ( array( null, 0, -1, true, false, 1.0, '1e2', (string) PHP_INT_MAX . '0', array(), new stdClass() ) as $bad_owner ) {
		$malformed = $fixture;
		$malformed['versions'][ $reference_id ]['item_id'] = $bad_owner;
		iarf_reference_test_case( 'malformed_version_owner_' . $reference_id, $attachment, $options, $malformed, 503 );
	}
	$malformed = $fixture;
	unset( $malformed['versions'][ $reference_id ]['item_id'] );
	iarf_reference_test_case( 'missing_version_owner_' . $reference_id, $attachment, $options, $malformed, 503 );
}
iarf_reference_test_case( 'prepare_throw', $attachment, $options, array_merge( $fixture, array( 'prepare_throw' => true ) ), 503 );

// The double exposes no write/control/cache/provider methods; exact healthy events
// and finite failure families above prove this owner's selected requests only.
$failures = $GLOBALS['iarf_reference_test_failures'];
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI numeric summary and fixed test names, never HTML or user content.
printf( "Attachment reference admission: %d checks passed, %d failed.\n", $GLOBALS['iarf_reference_test_count'] - count( $failures ), count( $failures ) );
foreach ( $failures as $failure ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed finite CLI check names only.
	echo $failure . "\n";
}
exit( empty( $failures ) ? 0 : 1 );
