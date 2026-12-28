<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Isolated CLI fixture supplies multiple finite WordPress boundary types.
/**
 * Exercise actual group-Library enrollment and its settings composition.
 *
 * @package IARFNetwork
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Isolated CLI boundary fixture supplies the finite WordPress types and functions it consumes.

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

/** Selected WordPress error with no storage implementation. */
final class WP_Error {
	/**
	 * Store one selected boundary outcome.
	 *
	 * @param string $code Error code.
	 * @param string $message Error text.
	 * @param mixed  $data Error data.
	 */
	public function __construct( private string $code, private string $message, private mixed $data ) {}
	/** Return the selected code.
	 *
	 * @return string
	 */
	public function get_error_code(): string {
		return $this->code;
	}
	/** Return the selected text.
	 *
	 * @return string
	 */
	public function get_error_message(): string {
		return $this->message;
	}
	/** Return the selected data.
	 *
	 * @return mixed
	 */
	public function get_error_data(): mixed {
		return $this->data;
	}
}

/** Minimal native request transport. */
final class WP_REST_Request {
	/** Submitted parameters.
	 *
	 * @var array<string,mixed>
	 */
	public array $params = array();
	/**
	 * Capture the actual method and path.
	 *
	 * @param string $method HTTP method.
	 * @param string $route REST route.
	 */
	public function __construct( public string $method, public string $route ) {}
	/**
	 * Capture one parameter.
	 *
	 * @param string $name Parameter name.
	 * @param mixed  $value Submitted value.
	 * @return void
	 */
	public function set_param( string $name, mixed $value ): void {
		$this->params[ $name ] = $value;
	}
}

/** Response shape only; no Library implementation is reproduced here. */
final class WP_REST_Response {
	/**
	 * Select transport status and body independently.
	 *
	 * @param mixed $data Response data.
	 * @param int   $status HTTP status.
	 * @param bool  $error Optional error classification.
	 */
	public function __construct( private mixed $data, private int $status = 200, private bool $error = false ) {}
	/** Return selected status.
	 *
	 * @return int
	 */
	public function get_status(): int {
		return $this->status;
	}
	/** Return selected data.
	 *
	 * @return mixed
	 */
	public function get_data(): mixed {
		return $this->data;
	}
	/** Require the status or explicitly selected error classification.
	 *
	 * @return bool
	 */
	public function is_error(): bool {
		return $this->error || $this->status >= 400;
	}
}

/** Select only the unrelated hierarchy follow-up for settings composition. */
final class IARF_Group_Hierarchy_Service {
	/** Obtain the selected seam.
	 *
	 * @return self
	 */
	public static function instance(): self {
		return new self();
	}
	/**
	 * Return the unchanged settings response's hierarchy.
	 *
	 * @param int $group_id Group identity.
	 * @return array
	 */
	public function get_hierarchy_data( int $group_id ): array {
		return array( 'group' => $group_id );
	}
}

/**
 * Assert one observable boundary invariant.
 *
 * @param bool   $condition Required fact.
 * @param string $message Fixed assertion label.
 * @return void
 */
function enrollment_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Fixed assertion labels go to the owned CLI error stream.
		fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
		exit( 1 );
	}
	++$GLOBALS['enrollment_assertions'];
}

/**
 * Identify the selected native error.
 *
 * @param mixed $value Candidate error.
 * @return bool
 */
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

/** Current explicit fixture principal.
 *
 * @return int
 */
function get_current_user_id(): int {
	return $GLOBALS['enrollment_actor'];
}

/**
 * Preserve neutral translated strings without bootstrapping presentation.
 *
 * @param string $text Literal text.
 * @param string $domain Text domain.
 * @return string
 */
function __( string $text, string $domain ): string {
	unset( $domain );
	return $text;
}

/**
 * Select only the group identity/name returned by the external provider.
 *
 * @param array $arguments Existing BuddyPress arguments.
 * @return mixed
 * @throws Throwable On a selected provider fault.
 */
function groups_get_group( array $arguments ): mixed {
	$GLOBALS['enrollment_group_reads'][] = $arguments;
	$selected                            = array() !== $GLOBALS['enrollment_groups'] ? array_shift( $GLOBALS['enrollment_groups'] ) : (object) array(
		'id'   => 23,
		'name' => 'Study circle',
	);
	if ( $selected instanceof Closure ) {
		return $selected();
	}
	if ( $selected instanceof Throwable ) {
		throw $selected;
	}
	return $selected;
}

/**
 * Read selected existing settings only.
 *
 * @param int    $group_id Group identity.
 * @param string $key Metadata name.
 * @param bool   $single Return one value.
 * @return mixed
 */
function groups_get_groupmeta( int $group_id, string $key, bool $single ): mixed {
	unset( $group_id, $single );
	return $GLOBALS['enrollment_meta'][ $key ] ?? '';
}

/**
 * Preserve the existing settings writer's observable work.
 *
 * @param int    $group_id Group identity.
 * @param string $key Metadata name.
 * @param mixed  $value Submitted value.
 * @return bool
 */
function groups_update_groupmeta( int $group_id, string $key, mixed $value ): bool {
	$GLOBALS['enrollment_meta'][ $key ] = $value;
	return true;
}

/**
 * Keep the fixture's selected display name finite.
 *
 * @param string $text Raw text.
 * @return string
 */
function sanitize_text_field( string $text ): string {
	return $text;
}

/**
 * Select the settings feature key without reproducing unrelated policy.
 *
 * @param string $key Input key.
 * @return string
 */
function sanitize_key( string $key ): string {
	return strtolower( $key );
}

/**
 * Dispatch only selected REST results; never invent a healthy default response.
 *
 * @param WP_REST_Request $request Actual enrollment request.
 * @return mixed
 * @throws RuntimeException On a selected or unexpected transport call.
 */
function rest_do_request( WP_REST_Request $request ): mixed {
	$GLOBALS['enrollment_requests'][] = clone $request;
	if ( array() === $GLOBALS['enrollment_responses'] ) {
		throw new RuntimeException( 'secret unexpected request' );
	}
	$response = array_shift( $GLOBALS['enrollment_responses'] );
	if ( $response instanceof Closure ) {
		return $response();
	}
	if ( $response instanceof Throwable ) {
		throw $response;
	}
	return $response;
}

/** Reset host selections independently of production enrollment behavior.
 *
 * @return void
 */
function enrollment_reset(): void {
	$GLOBALS['enrollment_actor']       = 7;
	$GLOBALS['enrollment_requests']    = array();
	$GLOBALS['enrollment_responses']   = array();
	$GLOBALS['enrollment_groups']      = array();
	$GLOBALS['enrollment_group_reads'] = array();
	$GLOBALS['enrollment_meta']        = array();
}

/**
 * Require neutral incomplete outcome without guessed identity or rollback.
 *
 * @param mixed $result Actual enrollment result.
 * @param bool  $submitted Whether a creation was dispatched.
 * @return void
 */
function enrollment_error( mixed $result, bool $submitted = false ): void {
	enrollment_assert( $result instanceof WP_Error, 'An incomplete boundary returns an error.' );
	enrollment_assert( ( $submitted ? 'group_library_creation_unverified' : 'group_library_unavailable' ) === $result->get_error_code(), 'The error distinguishes unavailable discovery and uncertain creation.' );
	enrollment_assert( array( 'status' => $submitted ? 500 : 503 ) === $result->get_error_data(), 'Uncertainty claims neither identity nor rollback.' );
	enrollment_assert( ! str_contains( $result->get_error_message(), 'secret' ), 'Host diagnostics remain private.' );
}

// The group Library enrolment is the live path, so the Library is declared present here.
if ( ! class_exists( 'Free_Library', false ) ) {
	require_once __DIR__ . '/stubs/free_library_stub.php';
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-library-enrollment.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$GLOBALS['enrollment_assertions'] = 0;
enrollment_reset();
$GLOBALS['enrollment_responses'][] = new WP_REST_Response(
	array(
		array(
			'id'          => '17',
			'bp_group_id' => '23',
		),
		array(
			'id'          => 19,
			'bp_group_id' => 23,
		),
	)
);
enrollment_assert( 17 === IARF_Group_Library_Enrollment::ensure( 23, 7 ), 'Existing matching collections are reused.' );
enrollment_assert( 1 === count( $GLOBALS['enrollment_requests'] ) && array() === $GLOBALS['enrollment_group_reads'], 'Existing discovery never falls through to provider lookup or creation.' );

foreach ( array(
	null,
	false,
	array( 'code' => 'db_error' ),
	array( false ),
	array( array( 'id' => 17 ) ),
	array(
		array(
			'id'          => 17,
			'bp_group_id' => 24,
		),
	),
	array(
		array(
			'id'          => '017',
			'bp_group_id' => 23,
		),
	),
	array(
		array(
			'id'          => true,
			'bp_group_id' => 23,
		),
	),
	array(
		array(
			'id'          => 17.5,
			'bp_group_id' => 23,
		),
	),
	array(
		array(
			'id'          => (string) PHP_INT_MAX . '0',
			'bp_group_id' => 23,
		),
	),
	array(
		array(
			'id'          => 17,
			'bp_group_id' => 23,
		),
		array(
			'id'          => 17,
			'bp_group_id' => 23,
		),
	),
	array(
		array(
			'id'          => 17,
			'bp_group_id' => 23,
		),
		array( 'id' => null ),
	),
	array_fill(
		0,
		101,
		array(
			'id'          => 17,
			'bp_group_id' => 23,
		)
	),
) as $bad_list ) {
	enrollment_reset();
	$GLOBALS['enrollment_responses'][] = new WP_REST_Response( $bad_list );
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ) );
	enrollment_assert( 1 === count( $GLOBALS['enrollment_requests'] ) && array() === $GLOBALS['enrollment_group_reads'], 'Malformed lists cannot imply absence or trigger a second request.' );
}
foreach ( array( new WP_REST_Response( array(), 500 ), new WP_REST_Response( array(), 403 ), new WP_REST_Response( array(), 201 ), new WP_REST_Response( array(), 200, true ), new WP_Error( 'db_error', 'secret list fault', array( 'status' => 500 ) ), new RuntimeException( 'secret list throw' ), null ) as $list_failure ) {
	enrollment_reset();
	$GLOBALS['enrollment_responses'][] = $list_failure;
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ) );
	enrollment_assert( 1 === count( $GLOBALS['enrollment_requests'] ), 'Failed discovery never submits creation.' );
}
foreach ( array(
	false,
	(object) array(
		'id'   => 0,
		'name' => 'Absent',
	),
	(object) array(
		'id'   => 24,
		'name' => 'Wrong',
	),
	(object) array(
		'id'   => 23,
		'name' => '',
	),
	(object) array(
		'id'   => 23,
		'name' => array(),
	),
	new RuntimeException( 'secret group fault' ),
) as $group_failure ) {
	enrollment_reset();
	$GLOBALS['enrollment_responses'][] = new WP_REST_Response( array() );
	$GLOBALS['enrollment_groups'][]    = $group_failure;
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ) );
	enrollment_assert( 1 === count( $GLOBALS['enrollment_requests'] ), 'Absent or malformed groups have no fabricated fallback creation.' );
}

enrollment_reset();
$GLOBALS['enrollment_responses'] = array(
	new WP_REST_Response( array() ),
	new WP_REST_Response(
		array(
			'id'          => 31,
			'bp_group_id' => '23',
		),
		201
	),
);
enrollment_assert( 31 === IARF_Group_Library_Enrollment::ensure( 23, 7 ), 'Only proven empty discovery submits one acknowledged creation.' );
enrollment_assert(
	array(
		'bp_group_id' => 23,
		'per_page'    => 100,
	) === $GLOBALS['enrollment_requests'][0]->params,
	'Discovery is bounded and group scoped.'
);
enrollment_assert(
	'POST' === $GLOBALS['enrollment_requests'][1]->method && '/free-library/v1/collections' === $GLOBALS['enrollment_requests'][1]->route && array(
		'title'        => 'Study circle Library',
		'description'  => 'Private resources for members of Study circle.',
		'bp_group_id'  => 23,
		'visibility'   => 'private',
		'display_mode' => 'items',
	) === $GLOBALS['enrollment_requests'][1]->params,
	'Creation retains canonical private group input without raw tokens or inferred membership.'
);

foreach ( array(
	null,
	false,
	array(),
	array(
		'id'          => '31',
		'bp_group_id' => 23,
	),
	array(
		'id'          => 0,
		'bp_group_id' => 23,
	),
	array(
		'id'          => 31,
		'bp_group_id' => 24,
	),
	array(
		'id'          => 31,
		'bp_group_id' => 23,
		'code'        => 'db_error',
	),
	array(
		'id'                  => 31,
		'bp_group_id'         => 23,
		'transaction_outcome' => 'unverified',
	),
) as $bad_creation ) {
	enrollment_reset();
	$GLOBALS['enrollment_responses'] = array( new WP_REST_Response( array() ), new WP_REST_Response( $bad_creation, 201 ) );
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ), true );
	enrollment_assert( 2 === count( $GLOBALS['enrollment_requests'] ), 'An unverified acknowledgement never retries the write or assumes rollback.' );
}
foreach ( array(
	new RuntimeException( 'secret create throw' ),
	new WP_Error( 'db_error', 'secret create fault', array( 'status' => 500 ) ),
	null,
	new WP_REST_Response(
		array(
			'id'          => 31,
			'bp_group_id' => 23,
		),
		200
	),
) as $create_failure ) {
	enrollment_reset();
	$GLOBALS['enrollment_responses'] = array( new WP_REST_Response( array() ), $create_failure );
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ), true );
	enrollment_assert( 2 === count( $GLOBALS['enrollment_requests'] ), 'Transport failure after dispatch remains unverified without retry.' );
}
foreach ( array( 'collection_creation_committed_cache_failed', 'collection_creation_committed_read_failed' ) as $code ) {
	enrollment_reset();
	$receipt                         = array(
		'status'             => 500,
		'creation_committed' => true,
		'id'                 => 31,
	);
	$GLOBALS['enrollment_responses'] = array(
		new WP_REST_Response( array() ),
		new WP_REST_Response(
			array(
				'code' => $code,
				'data' => $receipt,
			),
			500
		),
	);
	$result                          = IARF_Group_Library_Enrollment::ensure( 23, 7 );
	enrollment_assert( $result instanceof WP_Error && $code === $result->get_error_code() && $receipt === $result->get_error_data(), 'Exact committed follow-up receipts retain their identity and incomplete outcome.' );
}
foreach ( array(
	array(
		'status'             => 500,
		'creation_committed' => true,
		'id'                 => '31',
	),
	array(
		'status'             => 500,
		'creation_committed' => false,
		'id'                 => 31,
	),
	array(
		'status'             => 503,
		'creation_committed' => true,
		'id'                 => 31,
	),
	array(
		'status'              => 500,
		'creation_committed'  => true,
		'id'                  => 31,
		'transaction_outcome' => 'unverified',
	),
) as $bad_receipt ) {
	enrollment_reset();
	$GLOBALS['enrollment_responses'] = array(
		new WP_REST_Response( array() ),
		new WP_REST_Response(
			array(
				'code' => 'collection_creation_committed_cache_failed',
				'data' => $bad_receipt,
			),
			500
		),
	);
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ), true );
}
foreach ( array( 'entry', 'read', 'group', 'write' ) as $replacement ) {
	enrollment_reset();
	if ( 'entry' === $replacement ) {
		$GLOBALS['enrollment_actor'] = 8;
	} else {
		$GLOBALS['enrollment_responses'][] = static function () use ( $replacement ) {
			if ( 'read' === $replacement ) {
				$GLOBALS['enrollment_actor'] = 8;
			}
			return new WP_REST_Response( array() );
		};
		if ( 'group' === $replacement ) {
			$GLOBALS['enrollment_groups'][] = static function () {
				$GLOBALS['enrollment_actor'] = 8;
				return (object) array(
					'id'   => 23,
					'name' => 'Study circle',
				);
			};
		}
		$GLOBALS['enrollment_responses'][] = static function () {
			$GLOBALS['enrollment_actor'] = 8;
			return new WP_REST_Response(
				array(
					'id'          => 31,
					'bp_group_id' => 23,
				),
				201
			);
		};
	}
	enrollment_error( IARF_Group_Library_Enrollment::ensure( 23, 7 ), 'write' === $replacement );
	enrollment_assert( count( $GLOBALS['enrollment_requests'] ) === ( 'entry' === $replacement ? 0 : ( 'write' === $replacement ? 2 : 1 ) ), 'Superseded actors stop before another request and receive no old identity.' );
}

enrollment_reset();
$GLOBALS['enrollment_meta']['iarf_library_enabled'] = '1';
$GLOBALS['enrollment_responses'][]                  = new WP_REST_Response( array(), 500 );
$result = ( new IARF_Group_Service() )->update_group_settings(
	23,
	array(
		'features' => array(
			array(
				'id'    => 'calendar',
				'value' => true,
			),
		),
	)
);
enrollment_error( $result );
enrollment_assert( '1' === $GLOBALS['enrollment_meta']['iarf_cal_enabled'], 'Enrollment failure does not pretend previous settings writes rolled back.' );

enrollment_reset();
$GLOBALS['enrollment_meta']['iarf_library_enabled'] = '0';
$result = ( new IARF_Group_Service() )->update_group_settings( 23, array() );
enrollment_assert(
	array(
		'success'   => true,
		'hierarchy' => array( 'group' => 23 ),
	) === $result && array() === $GLOBALS['enrollment_requests'],
	'Disabled Library preserves the existing settings response without resolving Library.'
);

enrollment_reset();
$GLOBALS['enrollment_meta']['iarf_library_enabled'] = '1';
$GLOBALS['enrollment_responses'][]                  = new WP_REST_Response(
	array(
		array(
			'id'          => 17,
			'bp_group_id' => 23,
		),
	)
);
$result = ( new IARF_Group_Service() )->update_group_settings( 23, array() );
enrollment_assert(
	array(
		'success'   => true,
		'hierarchy' => array( 'group' => 23 ),
	) === $result && 1 === count( $GLOBALS['enrollment_requests'] ),
	'Existing enrollment preserves successful settings composition.'
);

enrollment_reset();
$GLOBALS['enrollment_meta']['iarf_library_enabled'] = '1';
$GLOBALS['enrollment_groups'][]                     = static function () {
	$GLOBALS['enrollment_actor'] = 8;
	return (object) array(
		'id'   => 23,
		'name' => 'Study circle',
	);
};
$result = ( new IARF_Group_Service() )->update_group_settings( 23, array() );
enrollment_error( $result );
enrollment_assert( array() === $GLOBALS['enrollment_requests'], 'Settings captures its actor before host callbacks, rather than adopting the replacement actor at enrollment.' );

echo 'Group Library enrollment assertions: ' . (int) $GLOBALS['enrollment_assertions'] . PHP_EOL;
