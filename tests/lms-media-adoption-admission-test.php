<?php
// phpcs:ignoreFile WordPress.Files.FileName.InvalidClassFileName -- Standalone behavioral fixture with one SQL test double.
/**
 * Exercise canonical media adoption against the actual admission helper.
 *
 * This SQL-aware fixture covers query ordering and finite decisions. It does
 * not prove native InnoDB lock behavior or the real Free Library policy.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- WordPress requires global API stubs alongside this standalone SQL fixture.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY' ) ) {
	define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
}

require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';

$GLOBALS['media_adoption_current_user_id'] = 7;
$GLOBALS['media_adoption_admin_users']    = array();
$GLOBALS['media_adoption_approval_status'] = array();
$GLOBALS['media_adoption_capability_reads'] = array();
$GLOBALS['media_adoption_meta_reads']      = array();
$GLOBALS['media_adoption_policy_calls']    = array();
$GLOBALS['media_adoption_policy_options']  = array();
$GLOBALS['media_adoption_provider_calls']  = array();

/** Return the fixture's current WordPress principal. */
function get_current_user_id(): int {
	return (int) ( $GLOBALS['media_adoption_current_user_id'] ?? 0 );
}

/**
 * Model only the management capability used by the real LMS access policy.
 *
 * @param string $capability Requested WordPress capability.
 * @param mixed  ...$arguments Capability object arguments.
 * @return bool Whether the fixture actor has the requested capability.
 */
function current_user_can( $capability, ...$arguments ): bool {
	$GLOBALS['media_adoption_capability_reads'][] = array( $capability, $arguments, get_current_user_id() );
	return 'manage_options' === $capability && in_array( get_current_user_id(), $GLOBALS['media_adoption_admin_users'], true );
}

/**
 * Model the management capability for an explicitly supplied principal.
 *
 * @param mixed  $user_id Explicit WordPress principal.
 * @param string $capability Requested WordPress capability.
 * @param mixed  ...$arguments Capability object arguments.
 * @return bool Whether the explicit principal has the requested capability.
 */
function user_can( $user_id, $capability, ...$arguments ): bool {
	$principal = (int) $user_id;
	$GLOBALS['media_adoption_capability_reads'][] = array( $capability, $arguments, $principal );
	return 'manage_options' === $capability && in_array( $principal, $GLOBALS['media_adoption_admin_users'], true );
}

/**
 * Model the actual approval-status read used by IARF_LMS_Access_Policy.
 *
 * @param int    $user_id WordPress principal.
 * @param string $key Metadata key.
 * @param bool   $single Whether to return one metadata value.
 * @return mixed Fixture metadata.
 */
function get_user_meta( $user_id, $key = '', $single = false ) {
	$GLOBALS['media_adoption_meta_reads'][] = array( (int) $user_id, $key, $single );
	return 'iarf_approval_status' === $key ? ( $GLOBALS['media_adoption_approval_status'][ (int) $user_id ] ?? 'approved' ) : '';
}

/**
 * Record unexpected hook-based provider access in this standalone fixture.
 *
 * @param string $hook_name Hook name.
 * @param mixed  $value Filter input.
 * @param mixed  ...$arguments Additional hook arguments.
 * @return mixed The unchanged filter value.
 */
function apply_filters( $hook_name, $value, ...$arguments ) {
	$GLOBALS['media_adoption_provider_calls'][] = array( 'filter' => $hook_name, 'arguments' => $arguments );
	return $value;
}

/**
 * Record unexpected hook-based provider access in this standalone fixture.
 *
 * @param string $hook_name Hook name.
 * @param mixed  ...$arguments Additional hook arguments.
 * @return void
 */
function do_action( $hook_name, ...$arguments ): void {
	$GLOBALS['media_adoption_provider_calls'][] = array( 'action' => $hook_name, 'arguments' => $arguments );
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-media-adoption-admission.php';

/** SQL-aware connection for the actual admission helper and shared tx probe. */
final class IARF_LMS_Media_Adoption_Admission_Test_DB extends IARF_Course_Lifecycle_Transaction_Test_DB {
	private const VERSION_DISCOVERY_SQL = 'SELECT id,item_id FROM %i WHERE id=%d';
	private const ITEM_LOCK_SQL         = 'SELECT * FROM %i WHERE id=%d LOCK IN SHARE MODE';
	private const VERSION_LOCK_SQL      = 'SELECT * FROM %i WHERE id=%d LOCK IN SHARE MODE';
	private const COURSE_LOCK_SQL       = 'SELECT * FROM %i WHERE id=%d LOCK IN SHARE MODE';
	private const PIN_LOCK_SQL          = 'SELECT s.id AS source_id,t.id AS track_id,t.course_id,s.library_version_id FROM %i s INNER JOIN %i t ON t.id=s.track_id WHERE t.course_id=%d AND s.library_version_id=%d LIMIT 1 LOCK IN SHARE MODE';

	/**
	 * Native wpdb row count consumed by the helper.
	 *
	 * @var int|null
	 */
	public $num_rows = 0;

	/**
	 * Canonical reads performed by the helper.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $media_reads = array();

	/**
	 * Calls that would mutate persistent database state.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $write_calls = array();

	/**
	 * Calls that would contact a provider.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $provider_calls = array();

	/**
	 * Fixture-specific rows and finite read/prepare faults.
	 *
	 * @var array<string,mixed>
	 */
	private array $fixture_options;

	/**
	 * Return a configured policy envelope for one locked Library item.
	 *
	 * The class alias below gives the actual admission helper its expected
	 * optional service name. This fixed stub never evaluates real Library policy.
	 *
	 * @param object $item Locked Library item.
	 * @return mixed Configured untrusted service result.
	 * @throws RuntimeException When the fixture requests a policy exception.
	 */
	public static function decide_item_content_read( object $item ): mixed {
		$GLOBALS['media_adoption_policy_calls'][] = (int) ( $item->id ?? 0 );
		$options                                 = $GLOBALS['media_adoption_policy_options'];
		if ( ! empty( $options['throw'] ) ) {
			throw new RuntimeException( 'Configured Library policy failure.' );
		}
		if ( isset( $options['driver_error'] ) && is_object( $GLOBALS['wpdb'] ?? null ) ) {
			$GLOBALS['wpdb']->last_error = (string) $options['driver_error'];
		}
		if ( array_key_exists( 'decision', $options ) ) {
			return $options['decision'];
		}
		return array(
			'schema_version' => 1,
			'operation'      => 'content.read',
			'subject'        => array(
				'kind' => 'item',
				'id'   => (int) ( $item->id ?? 0 ),
			),
			'principal'      => array( 'kind' => 'wp_user' ),
			'authority'      => 'canonical_policy_service.item_access',
			'allowed'        => $options['allowed'] ?? true,
		);
	}

	/**
	 * Configure canonical records and share transaction mechanics with the base fixture.
	 *
	 * @param array<string,mixed> $options Fixture records, probe state, and finite faults.
	 */
	public function __construct( array $options = array() ) {
		$transaction_options = $options['transaction'] ?? array();
		if ( ! array_key_exists( 'transaction_open', $transaction_options ) ) {
			$transaction_options['transaction_open'] = true;
		}
		parent::__construct( $transaction_options );
		$this->fixture_options = $options;
	}

	/**
	 * Inject a bounded failure only on a canonical helper read.
	 *
	 * @param string $query Fixed SQL template.
	 * @param mixed  ...$arguments Canonical bindings.
	 * @return mixed Prepared SQL or a configured failure value.
	 * @throws RuntimeException When the fixture selects an exception response.
	 */
	public function prepare( string $query, ...$arguments ) {
		$bindings = self::normalize_bindings( $arguments );
		$key      = self::read_key( $query, $bindings );
		$fault    = null === $key ? null : ( $this->fixture_options['prepare_faults'][ $key ] ?? null );
		$prepared = parent::prepare( $query, ...$arguments );
		if ( 'throw' === $fault ) {
			throw new RuntimeException( 'Configured media-adoption prepare exception.' );
		}
		if ( 'diagnostic' === $fault ) {
			$this->last_error = 'Configured media-adoption prepare diagnostic.';
		}
		return 'false' === $fault ? false : $prepared;
	}

	/**
	 * Return shared probe diagnostics or a native-shaped canonical row.
	 *
	 * @param string $query Prepared SQL.
	 * @param mixed  $output Requested row format.
	 * @return mixed Native row or configured malformed result.
	 * @throws RuntimeException When the fixture selects an exception response.
	 */
	public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			return parent::get_row( $query, $output );
		}

		$this->last_error = '';
		$prepared         = $this->consume( $query );
		$key              = self::read_key( $prepared['sql'], $prepared['bindings'] );
		if ( null === $key ) {
			throw new RuntimeException( 'Unexpected media-adoption SQL template.' );
		}
		$this->calls[]       = array( 'kind' => 'get_row', 'sql' => $query, 'output' => $output );
		$this->media_reads[] = array(
			'key'      => $key,
			'template' => $prepared['sql'],
			'bindings' => $prepared['bindings'],
			'output'   => $output,
		);

		$fault = $this->fixture_options['read_faults'][ $key ] ?? null;
		if ( 'throw' === $fault ) {
			throw new RuntimeException( 'Configured media-adoption read exception.' );
		}
		if ( 'false' === $fault ) {
			$this->num_rows = 1;
			return false;
		}

		$row = $this->row_for( $key, $prepared['bindings'] );
		if ( 'diagnostic' === $fault ) {
			$this->last_error = 'Configured media-adoption read diagnostic.';
		}
		if ( 'scalar' === $fault ) {
			$row = 'malformed-fixture-row';
		}
		$this->num_rows = null === $row ? 0 : 1;
		if ( $key === ( $this->fixture_options['count_mismatch_key'] ?? null ) ) {
			$this->num_rows = 2;
		}
		return $row;
	}

	/** Record forbidden persistence if the helper ever attempts it. */
	public function insert( ...$arguments ) {
		$this->write_calls[] = array( 'method' => 'insert', 'arguments' => $arguments );
		return false;
	}

	/** Record forbidden persistence if the helper ever attempts it. */
	public function update( ...$arguments ) {
		$this->write_calls[] = array( 'method' => 'update', 'arguments' => $arguments );
		return false;
	}

	/** Record forbidden persistence if the helper ever attempts it. */
	public function delete( ...$arguments ) {
		$this->write_calls[] = array( 'method' => 'delete', 'arguments' => $arguments );
		return false;
	}

	/**
	 * Resolve a native row or its configured one-read replacement.
	 *
	 * @param string              $key Fixed table/operation and identity.
	 * @param array<int,mixed>    $bindings Prepared SQL bindings.
	 * @return mixed Native row or null.
	 */
	private function row_for( string $key, array $bindings ) {
		if ( array_key_exists( $key, $this->fixture_options['rows'] ?? array() ) ) {
			return $this->fixture_options['rows'][ $key ];
		}

		if ( str_starts_with( $key, 'version.discovery:' ) ) {
			$id      = (int) $bindings[1];
			$version = $this->fixture_options['versions'][ $id ] ?? null;
			if ( null === $version ) {
				return null;
			}
			$owner_drift = $this->fixture_options['owner_drift'] ?? array();
			$owner       = (int) ( $version['item_id'] ?? 0 );
			if ( $id === ( $owner_drift['version_id'] ?? null ) ) {
				$owner = (int) $owner_drift['discovery_owner'];
			}
			return array( 'id' => $version['id'] ?? $id, 'item_id' => $owner );
		}

		if ( str_starts_with( $key, 'item.lock:' ) ) {
			$id = (int) $bindings[1];
			return $this->fixture_options['items'][ $id ] ?? media_adoption_fixture_item( $id );
		}

		if ( str_starts_with( $key, 'version.lock:' ) ) {
			$id      = (int) $bindings[1];
			$version = $this->fixture_options['versions'][ $id ] ?? null;
			if ( null === $version ) {
				return null;
			}
			$owner_drift = $this->fixture_options['owner_drift'] ?? array();
			if ( $id === ( $owner_drift['version_id'] ?? null ) ) {
				$version['item_id'] = $owner_drift['locked_owner'];
			}
			return $version;
		}

		if ( str_starts_with( $key, 'course.lock:' ) ) {
			$id = (int) $bindings[1];
			return $this->fixture_options['courses'][ $id ] ?? media_adoption_fixture_course( $id );
		}

		if ( str_starts_with( $key, 'pin:' ) ) {
			return $this->fixture_options['pin_rows'][ $key ] ?? null;
		}

		throw new RuntimeException( 'Unknown media-adoption read key.' );
	}

	/**
	 * Identify one fixed helper SQL statement and its target identity.
	 *
	 * @param string           $query Fixed SQL template.
	 * @param array<int,mixed> $bindings Normalized bindings.
	 * @return string|null Read key, or null for transaction-probe SQL.
	 */
	private static function read_key( string $query, array $bindings ): ?string {
		if ( self::VERSION_DISCOVERY_SQL === $query ) {
			return 'version.discovery:' . (int) ( $bindings[1] ?? 0 );
		}
		if ( self::ITEM_LOCK_SQL === $query && str_ends_with( (string) ( $bindings[0] ?? '' ), 'free_library_items' ) ) {
			return 'item.lock:' . (int) ( $bindings[1] ?? 0 );
		}
		if ( self::VERSION_LOCK_SQL === $query && str_ends_with( (string) ( $bindings[0] ?? '' ), 'free_library_item_versions' ) ) {
			return 'version.lock:' . (int) ( $bindings[1] ?? 0 );
		}
		if ( self::COURSE_LOCK_SQL === $query && str_ends_with( (string) ( $bindings[0] ?? '' ), 'iarf_lms_courses' ) ) {
			return 'course.lock:' . (int) ( $bindings[1] ?? 0 );
		}
		if ( self::PIN_LOCK_SQL === $query ) {
			return 'pin:' . (int) ( $bindings[2] ?? 0 ) . ':' . (int) ( $bindings[3] ?? 0 );
		}
		return null;
	}

	/**
	 * Flatten the shared database fixture's variadic binding shape.
	 *
	 * @param array<int,mixed> $arguments Database method arguments.
	 * @return array<int,mixed> Positional bindings.
	 */
	private static function normalize_bindings( array $arguments ): array {
		return 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
	}
}

class_alias( IARF_LMS_Media_Adoption_Admission_Test_DB::class, 'Free_Library_Policy_Service' );

/**
 * Reset deterministic WordPress and policy stub state between cases.
 *
 * @return void
 */
function media_adoption_fixture_reset(): void {
	$GLOBALS['media_adoption_current_user_id']  = 7;
	$GLOBALS['media_adoption_admin_users']     = array();
	$GLOBALS['media_adoption_approval_status'] = array();
	$GLOBALS['media_adoption_capability_reads'] = array();
	$GLOBALS['media_adoption_meta_reads']      = array();
	$GLOBALS['media_adoption_policy_calls']    = array();
	$GLOBALS['media_adoption_policy_options']  = array();
	$GLOBALS['media_adoption_provider_calls']  = array();
}

/**
 * Return a well-formed native Library version row.
 *
 * @param int $id Version identity.
 * @param int $item_id Owning item identity, or zero for staged media.
 * @param int $author_id WordPress creator identity.
 * @return array<string,mixed> Native version row.
 */
function media_adoption_fixture_version( int $id, int $item_id = 0, int $author_id = 7 ): array {
	return array(
		'id'        => $id,
		'item_id'   => $item_id,
		'author_id' => $author_id,
	);
}

/**
 * Return a full native Library item row required by the helper.
 *
 * @param int $id Item identity.
 * @return array<string,mixed> Native item row.
 */
function media_adoption_fixture_item( int $id ): array {
	return array(
		'id'           => $id,
		'author_id'    => 22,
		'visibility'   => 'private',
		'access_level' => 'private',
		'extra_data'   => '{}',
		'lms_mode'     => 'private',
	);
}

/**
 * Return a native LMS course whose real manager is the fixture principal.
 *
 * @param int $id Course identity.
 * @return array<string,mixed> Native course row.
 */
function media_adoption_fixture_course( int $id ): array {
	return array(
		'id'              => $id,
		'manager_user_id' => 7,
		'instructor_id'   => 99,
		'status'          => 'draft',
	);
}

/**
 * Bind a fixture connection as the WordPress database and admission connection.
 *
 * @param array<string,mixed> $options Finite SQL fixture configuration.
 * @return array{0:IARF_LMS_Media_Adoption_Admission_Test_DB,1:IARF_LMS_Media_Adoption_Admission}
 */
function media_adoption_fixture_context( array $options = array() ): array {
	$database = new IARF_LMS_Media_Adoption_Admission_Test_DB( $options );
	$GLOBALS['wpdb'] = $database;
	return array( $database, new IARF_LMS_Media_Adoption_Admission( $database ) );
}

/**
 * Require one exact finite helper error.
 *
 * @param mixed  $result Helper result.
 * @param string $code Expected code.
 * @param int    $status Expected status.
 */
function media_adoption_fixture_error( $result, string $code, int $status ): void {
	$messages = array(
		'library_version_not_found'           => 'Referenced Library version not found.',
		'library_media_adoption_unavailable'  => 'Library media authority could not be verified.',
		'library_media_adoption_forbidden'    => 'You cannot attach this Library media to the course.',
		'library_media_adoption_conflict'     => 'Library media ownership changed. Reload before saving.',
	);
	media_adoption_fixture_check( is_wp_error( $result ), 'Expected one finite WP_Error result.' );
	media_adoption_fixture_check( $code === $result->get_error_code(), 'Helper error code differed.' );
	media_adoption_fixture_check( ( $messages[ $code ] ?? null ) === $result->get_error_message(), 'Helper error message differed.' );
	media_adoption_fixture_check( array( 'status' => $status ) === $result->get_error_data(), 'Helper error data differed.' );
}

/**
 * Assert that read-only admission preserved transaction and ambient state.
 *
 * @param IARF_LMS_Media_Adoption_Admission_Test_DB $database Fixture database.
 * @param bool                                      $transaction_open Expected caller transaction state.
 * @param bool                                      $error_suppression Expected caller suppression state.
 */
function media_adoption_fixture_no_side_effects( IARF_LMS_Media_Adoption_Admission_Test_DB $database, bool $transaction_open, bool $error_suppression ): void {
	media_adoption_fixture_check( array() === $database->write_calls, 'Admission attempted a persistent write.' );
	media_adoption_fixture_check( array() === $database->provider_calls, 'Admission attempted provider access.' );
	media_adoption_fixture_check( array() === $GLOBALS['media_adoption_provider_calls'], 'Admission attempted hook-based provider access.' );
	media_adoption_fixture_check( $transaction_open === $database->transaction_open, 'Admission changed caller transaction ownership.' );
	media_adoption_fixture_check( $error_suppression === $database->error_suppression, 'Admission leaked database error-suppression state.' );
	media_adoption_fixture_check( 7 === get_current_user_id(), 'Admission changed the ambient WordPress principal.' );
	foreach ( $database->query_names( 'query' ) as $query ) {
		media_adoption_fixture_check( 1 !== preg_match( '/^(?:START TRANSACTION|COMMIT\b|ROLLBACK\b)/', $query ), 'Admission issued caller transaction control.' );
	}
}

/** Throw a clear fixture failure at the CLI case boundary. */
function media_adoption_fixture_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$cases = array();

$cases['provider_only_sources_skip_library_and_policy'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context( array( 'transaction' => array( 'transaction_open' => false ) ) );
	$held = $admission->lock_versions(
		array(
			array( 'provider' => 'youtube', 'provider_id' => 'opaque-fixture-id' ),
			array( 'provider' => 'gdrive', 'provider_id' => 'another-fixture-id' ),
		)
	);
	media_adoption_fixture_check( array() === $held, 'Provider-only source list did not return an empty lock set.' );
	media_adoption_fixture_check( true === $admission->authorize( 41, array(), 7 ), 'Provider-only draft required Library authority.' );
	media_adoption_fixture_check( array() === $database->calls && array() === $database->media_reads, 'Provider-only sources reached the database.' );
	media_adoption_fixture_check( array() === $GLOBALS['media_adoption_policy_calls'], 'Provider-only sources reached Library policy.' );
	media_adoption_fixture_no_side_effects( $database, false, false );
};

$cases['item_locks_precede_sorted_deduplicated_version_locks'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions' => array(
				70 => media_adoption_fixture_version( 70, 9 ),
				80 => media_adoption_fixture_version( 80, 2 ),
				90 => media_adoption_fixture_version( 90, 9 ),
			),
		)
	);
	$held = $admission->lock_versions(
		array(
			array( 'library_version_id' => 90 ),
			array( 'library_version_id' => 70 ),
			array( 'library_version_id' => 90 ),
			array( 'library_version_id' => 80 ),
		)
	);
	media_adoption_fixture_check( ! is_wp_error( $held ) && array( 70, 80, 90 ) === array_keys( $held ), 'Canonical versions were not deduplicated and sorted.' );
	$observed = array();
	foreach ( $database->media_reads as $read ) {
		if ( str_starts_with( $read['key'], 'item.lock:' ) ) {
			$observed[] = array( 'item', (int) $read['bindings'][1] );
		} elseif ( str_starts_with( $read['key'], 'version.lock:' ) ) {
			$observed[] = array( 'version', (int) $read['bindings'][1] );
		}
	}
	media_adoption_fixture_check(
		array(
			array( 'item', 2 ),
			array( 'item', 9 ),
			array( 'version', 70 ),
			array( 'version', 80 ),
			array( 'version', 90 ),
		) === $observed,
		'Item locks did not precede sorted version locks.'
	);
	media_adoption_fixture_no_side_effects( $database, true, false );
};

$cases['canonical_references_require_active_caller_transaction'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'transaction' => array( 'transaction_open' => false ),
			'versions'    => array( 51 => media_adoption_fixture_version( 51 ) ),
		)
	);
	media_adoption_fixture_error( $admission->lock_versions( array( array( 'library_version_id' => 51 ) ) ), 'library_media_adoption_unavailable', 503 );
	media_adoption_fixture_check( array() === $database->media_reads, 'Idle connection reached canonical references.' );
	media_adoption_fixture_no_side_effects( $database, false, false );
};

$cases['discovery_owner_drift_conflicts_without_locking_new_owner'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions'     => array( 55 => media_adoption_fixture_version( 55, 10, 8 ) ),
			'owner_drift'  => array( 'version_id' => 55, 'discovery_owner' => 10, 'locked_owner' => 11 ),
		)
	);
	media_adoption_fixture_error( $admission->lock_versions( array( array( 'library_version_id' => 55 ) ) ), 'library_media_adoption_conflict', 409 );
	$locked_items = array_values(
		array_map(
			static fn( array $read ): int => (int) $read['bindings'][1],
			array_filter( $database->media_reads, static fn( array $read ): bool => str_starts_with( $read['key'], 'item.lock:' ) )
		)
	);
	media_adoption_fixture_check( array( 10 ) === $locked_items, 'Ownership drift locked an unexpected new item owner.' );
	media_adoption_fixture_no_side_effects( $database, true, false );
};

$cases['missing_and_malformed_item_or_version_rows_fail_closed'] = static function (): void {
	$cases = array(
		array(
			array( 'rows' => array( 'version.discovery:51' => null ) ),
			'library_version_not_found',
			404,
		),
		array(
			array( 'versions' => array( 51 => media_adoption_fixture_version( 51 ) ), 'rows' => array( 'version.discovery:51' => array( 'item_id' => 0 ) ) ),
			'library_media_adoption_unavailable',
			503,
		),
		array(
			array( 'versions' => array( 51 => media_adoption_fixture_version( 51, 31 ) ), 'rows' => array( 'item.lock:31' => null ) ),
			'library_media_adoption_conflict',
			409,
		),
		array(
			array( 'versions' => array( 51 => media_adoption_fixture_version( 51, 31 ) ), 'rows' => array( 'item.lock:31' => array( 'id' => 'bad', 'author_id' => 22, 'visibility' => 'private', 'access_level' => 'private', 'extra_data' => '{}', 'lms_mode' => 'private' ) ) ),
			'library_media_adoption_unavailable',
			503,
		),
		array(
			array( 'versions' => array( 51 => media_adoption_fixture_version( 51 ) ), 'rows' => array( 'version.lock:51' => null ) ),
			'library_media_adoption_conflict',
			409,
		),
		array(
			array( 'versions' => array( 51 => media_adoption_fixture_version( 51 ) ), 'rows' => array( 'version.lock:51' => array( 'id' => 51, 'item_id' => 0, 'author_id' => 'bad' ) ) ),
			'library_media_adoption_unavailable',
			503,
		),
	);
	foreach ( $cases as $case ) {
		media_adoption_fixture_reset();
		list( $database, $admission ) = media_adoption_fixture_context( $case[0] );
		media_adoption_fixture_error( $admission->lock_versions( array( array( 'library_version_id' => 51 ) ) ), $case[1], $case[2] );
		media_adoption_fixture_no_side_effects( $database, true, false );
	}
};

$cases['prepare_read_and_native_count_failures_are_unavailable'] = static function (): void {
	$cases = array(
		array( array( 'prepare_faults' => array( 'version.discovery:51' => 'false' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'prepare_faults' => array( 'version.discovery:51' => 'throw' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'prepare_faults' => array( 'version.discovery:51' => 'diagnostic' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'read_faults' => array( 'version.discovery:51' => 'false' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'read_faults' => array( 'version.discovery:51' => 'throw' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'read_faults' => array( 'version.discovery:51' => 'diagnostic' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'read_faults' => array( 'version.discovery:51' => 'scalar' ) ), 'library_media_adoption_unavailable', 503 ),
		array( array( 'count_mismatch_key' => 'version.discovery:51' ), 'library_media_adoption_unavailable', 503 ),
	);
	foreach ( $cases as $case ) {
		media_adoption_fixture_reset();
		$options             = $case[0];
		$options['versions'] = array( 51 => media_adoption_fixture_version( 51 ) );
		list( $database, $admission ) = media_adoption_fixture_context( $options );
		media_adoption_fixture_error( $admission->lock_versions( array( array( 'library_version_id' => 51 ) ) ), $case[1], $case[2] );
		media_adoption_fixture_no_side_effects( $database, true, false );
	}
};

$cases['attached_content_denial_overrides_creator_and_existing_course_pin'] = static function (): void {
	media_adoption_fixture_reset();
	$GLOBALS['media_adoption_policy_options'] = array( 'allowed' => false );
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions'  => array( 61 => media_adoption_fixture_version( 61, 31, 7 ) ),
			'items'     => array( 31 => media_adoption_fixture_item( 31 ) ),
			'pin_rows'  => array( 'pin:41:61' => array( 'source_id' => 601, 'track_id' => 602, 'course_id' => 41, 'library_version_id' => 61 ) ),
		)
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 61 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Attached Library version did not lock.' );
	media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), 'library_media_adoption_forbidden', 403 );
	media_adoption_fixture_check( array( 31 ) === $GLOBALS['media_adoption_policy_calls'], 'Attached version skipped its current item content policy.' );
	media_adoption_fixture_check( 0 === count( array_filter( $database->media_reads, static fn( array $read ): bool => str_starts_with( $read['key'], 'pin:' ) ) ), 'Attached policy denial was bypassed through an existing course pin.' );
	media_adoption_fixture_no_side_effects( $database, true, false );
};

$cases['exact_attached_policy_allow_preserves_principal_and_suppression'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'transaction' => array( 'error_suppression' => true ),
			'versions'    => array( 62 => media_adoption_fixture_version( 62, 32, 99 ) ),
			'items'       => array( 32 => media_adoption_fixture_item( 32 ) ),
		)
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 62 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Attached Library version did not lock.' );
	media_adoption_fixture_check( true === $admission->authorize( 41, $held, 7 ), 'Exact attached policy allow was rejected.' );
	media_adoption_fixture_check( array( 32 ) === $GLOBALS['media_adoption_policy_calls'], 'Exact policy was not evaluated once for the locked item.' );
	media_adoption_fixture_check( array( 7, 'iarf_approval_status', true ) === end( $GLOBALS['media_adoption_meta_reads'] ), 'The actual LMS manager policy did not read the explicit manager membership.' );
	media_adoption_fixture_no_side_effects( $database, true, true );
};

$cases['malformed_policy_envelopes_exceptions_and_diagnostics_fail_closed'] = static function (): void {
	$decisions = array(
		array( 'schema_version' => 1, 'operation' => 'content.read', 'subject' => array( 'kind' => 'item', 'id' => 33 ), 'principal' => array( 'kind' => 'wp_user' ), 'authority' => 'canonical_policy_service.item_access' ),
		array( 'schema_version' => 1, 'operation' => 'content.read', 'subject' => array( 'kind' => 'item', 'id' => 34 ), 'principal' => array( 'kind' => 'wp_user' ), 'authority' => 'canonical_policy_service.item_access', 'allowed' => true ),
		array( 'schema_version' => 1, 'operation' => 'content.read', 'subject' => array( 'kind' => 'item', 'id' => 33 ), 'principal' => array( 'kind' => 'wp_user' ), 'authority' => 'canonical_policy_service.item_access', 'allowed' => 'true' ),
	);
	foreach ( $decisions as $decision ) {
		media_adoption_fixture_reset();
		$GLOBALS['media_adoption_policy_options'] = array( 'decision' => $decision );
		list( $database, $admission ) = media_adoption_fixture_context(
			array(
				'versions' => array( 63 => media_adoption_fixture_version( 63, 33, 7 ) ),
				'items'    => array( 33 => media_adoption_fixture_item( 33 ) ),
			)
		);
		$held = $admission->lock_versions( array( array( 'library_version_id' => 63 ) ) );
		media_adoption_fixture_check( ! is_wp_error( $held ), 'Malformed-envelope fixture version did not lock.' );
		media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), 'library_media_adoption_unavailable', 503 );
		media_adoption_fixture_no_side_effects( $database, true, false );
	}

	media_adoption_fixture_reset();
	$GLOBALS['media_adoption_policy_options'] = array( 'throw' => true );
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions' => array( 64 => media_adoption_fixture_version( 64, 34, 7 ) ),
			'items'    => array( 34 => media_adoption_fixture_item( 34 ) ),
		)
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 64 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Throwing-policy fixture version did not lock.' );
	media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), 'library_media_adoption_unavailable', 503 );
	media_adoption_fixture_no_side_effects( $database, true, false );

	media_adoption_fixture_reset();
	$GLOBALS['media_adoption_policy_options'] = array( 'driver_error' => 'Configured policy diagnostic.' );
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions' => array( 65 => media_adoption_fixture_version( 65, 35, 7 ) ),
			'items'    => array( 35 => media_adoption_fixture_item( 35 ) ),
		)
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 65 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Policy-diagnostic fixture version did not lock.' );
	media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), 'library_media_adoption_unavailable', 503 );
	media_adoption_fixture_no_side_effects( $database, true, false );
};

$cases['actor_mismatch_and_course_management_denial_are_forbidden'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array( 'versions' => array( 66 => media_adoption_fixture_version( 66 ) ) )
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 66 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Staged fixture version did not lock.' );
	media_adoption_fixture_error( $admission->authorize( 41, $held, 8 ), 'library_media_adoption_forbidden', 403 );
	media_adoption_fixture_check( 0 === count( array_filter( $database->media_reads, static fn( array $read ): bool => str_starts_with( $read['key'], 'course.lock:' ) ) ), 'Actor mismatch reached course policy.' );
	media_adoption_fixture_no_side_effects( $database, true, false );

	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions' => array( 67 => media_adoption_fixture_version( 67 ) ),
			'courses'  => array( 41 => array( 'id' => 41, 'manager_user_id' => 99, 'instructor_id' => 98, 'status' => 'draft' ) ),
		)
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 67 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Course-denial fixture version did not lock.' );
	media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), 'library_media_adoption_forbidden', 403 );
	media_adoption_fixture_check( array() === $GLOBALS['media_adoption_policy_calls'], 'Course-management denial continued into content policy.' );
	media_adoption_fixture_no_side_effects( $database, true, false );
};

$cases['staged_creator_and_exact_same_course_pin_are_the_only_grants'] = static function (): void {
	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array( 'versions' => array( 68 => media_adoption_fixture_version( 68, 0, 7 ) ) )
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 68 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Creator fixture version did not lock.' );
	media_adoption_fixture_check( true === $admission->authorize( 41, $held, 7 ), 'Own staged upload was rejected for the real course manager.' );
	media_adoption_fixture_check( 0 === count( array_filter( $database->media_reads, static fn( array $read ): bool => str_starts_with( $read['key'], 'pin:' ) ) ), 'Staged creator unexpectedly required a pin.' );
	media_adoption_fixture_no_side_effects( $database, true, false );

	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array( 'versions' => array( 69 => media_adoption_fixture_version( 69, 0, 8 ) ) )
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 69 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Foreign staged fixture version did not lock.' );
	media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), 'library_media_adoption_forbidden', 403 );
	media_adoption_fixture_no_side_effects( $database, true, false );

	media_adoption_fixture_reset();
	list( $database, $admission ) = media_adoption_fixture_context(
		array(
			'versions'  => array( 70 => media_adoption_fixture_version( 70, 0, 8 ) ),
			'pin_rows'  => array( 'pin:41:70' => array( 'source_id' => 701, 'track_id' => 702, 'course_id' => 41, 'library_version_id' => 70 ) ),
		)
	);
	$held = $admission->lock_versions( array( array( 'library_version_id' => 70 ) ) );
	media_adoption_fixture_check( ! is_wp_error( $held ), 'Pinned staged fixture version did not lock.' );
	media_adoption_fixture_check( true === $admission->authorize( 41, $held, 7 ), 'Exact same-course pin did not allow the real course manager.' );
	media_adoption_fixture_no_side_effects( $database, true, false );
};

$cases['foreign_or_malformed_staged_pin_fails_closed'] = static function (): void {
	$cases = array(
		array( null, 'library_media_adoption_forbidden', 403 ),
		array( array( 'source_id' => 801, 'track_id' => 802, 'course_id' => 42, 'library_version_id' => 71 ), 'library_media_adoption_unavailable', 503 ),
	);
	foreach ( $cases as $index => $case ) {
		media_adoption_fixture_reset();
		$pin_rows = null === $case[0] ? array() : array( 'pin:41:71' => $case[0] );
		list( $database, $admission ) = media_adoption_fixture_context(
			array(
				'versions' => array( 71 => media_adoption_fixture_version( 71, 0, 8 ) ),
				'pin_rows' => $pin_rows,
			)
		);
		$held = $admission->lock_versions( array( array( 'library_version_id' => 71 ) ) );
		media_adoption_fixture_check( ! is_wp_error( $held ), 'Pin-failure fixture version did not lock.' );
		media_adoption_fixture_error( $admission->authorize( 41, $held, 7 ), $case[1], $case[2] );
		media_adoption_fixture_no_side_effects( $database, true, false );
	}
};

$failed = 0;
foreach ( $cases as $name => $case ) {
	try {
		$case();
		echo 'PASS ' . $name . "\n";
	} catch ( Throwable $error ) {
		++$failed;
		echo 'FAIL ' . $name . ': ' . $error->getMessage() . "\n";
	}
}

if ( 0 !== $failed ) {
	exit( 1 );
}

echo 'Media adoption admission fixture passed (' . count( $cases ) . " cases).\n";
