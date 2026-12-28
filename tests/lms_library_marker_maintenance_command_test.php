<?php
/**
 * Bounded CLI transport behavior with the actual paired kernel and file helper.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Standalone behavioral fixture and recorder.
 * phpcs:disable WordPress.WP.AlternativeFunctions -- Actual disposable native POSIX fixtures prove the file transport.
 * phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated harness installs its synthetic database, never a WordPress runtime.
 * phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Harness exception fields are internal assertion/exit data, never command output.
 * phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Exact WordPress uploads provider signature.
 */

declare(strict_types=1);

$missing = '--library-missing' === ( $argv[1] ?? '' );
if ( $missing ) {
	define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
	require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
	class_alias( IARF_Course_Lifecycle_Transaction_Test_DB::class, 'wpdb' );
	/**
	 * Return the fixture principal.
	 *
	 * @return int
	 */
	function get_current_user_id(): int {
		return 7; }
} else {
	if ( defined( 'IARF_ALIAS_CLI_FIXTURE' ) && IARF_ALIAS_CLI_FIXTURE ) {
		define( 'IARF_ALIAS_FIXTURE_LIBRARY_ONLY', true );
		require_once __DIR__ . '/lms_library_youtube_alias_retirement_test.php';
	} else {
		define( 'IARF_MARKER_FIXTURE_LIBRARY_ONLY', true );
		require_once __DIR__ . '/lms_library_marker_maintenance_test.php';
	}
	$library_root = getenv( 'IARF_FREE_LIBRARY_ROOT' );
	if ( ! is_string( $library_root ) || '' === $library_root ) {
		throw new RuntimeException( 'Owned marker maintenance needs IARF_FREE_LIBRARY_ROOT, the Library checkout.' );
	}
	if ( realpath( $library_root ) !== $library_root || ! is_dir( $library_root ) ) {
		throw new RuntimeException( 'Invalid explicit Library fixture root.' );
	}
	require_once $library_root . '/free-library/includes/services/class-free-library-private-maintenance-manifest-file.php';
}

/** Owned harness halt; never interpreted as a command transport exception. */
final class Marker_CLI_Halt extends RuntimeException {}
/** Records the real registration, finite output and failure exit code. */
final class WP_CLI {
	/**
	 * Recorded command registrations.
	 *
	 * @var array
	 */
	public static array $commands = array();
	/**
	 * Recorded finite output lines.
	 *
	 * @var array
	 */
	public static array $lines = array();
	/**
	 * Record native command registration.
	 *
	 * @param string $name Command name.
	 * @param mixed  $handler Command handler.
	 */
	public static function add_command( $name, $handler ): void {
		self::$commands[ $name ] = $handler; }
	/**
	 * Record a native command output line.
	 *
	 * @param string $message Finite line.
	 */
	public static function line( $message = '' ): void {
		self::$lines[] = $message; }
	/**
	 * Terminate an invocation through the owned harness boundary.
	 *
	 * @param int $return_code Exact exit code.
	 * @throws Marker_CLI_Halt On every halt.
	 */
	public static function halt( $return_code ): never {
		throw new Marker_CLI_Halt( 'owned halt', $return_code ); }
}
/**
 * Return a public uploads root without creating it.
 *
 * @param mixed $time Unused WordPress argument.
 * @param bool  $create Requested creation flag, always false for helper reads.
 * @return array
 */
function wp_upload_dir( $time = null, $create = true ): array {
	return array( 'basedir' => ABSPATH . 'uploads' );
}
define( 'WP_CLI', true );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-library-owned-marker-command.php';

/**
 * Require one persisted assertion without printing private content.
 *
 * @param bool   $condition Expected truth.
 * @param string $message Finite internal assertion text.
 * @throws RuntimeException On an assertion failure.
 */
function marker_cli_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
/**
 * Invoke the real command and inspect its redacted single-line receipt.
 *
 * @param array $args Positional arguments.
 * @param array $assoc Exact CLI flags.
 * @param int   $expected_exit Exact expected exit code.
 * @return array
 */
function marker_cli_run( array $args, array $assoc, int $expected_exit = 0 ): array {
	WP_CLI::$lines = array();
	$exit_code     = 0;
	try {
		$command = defined( 'IARF_ALIAS_CLI_FIXTURE' ) && IARF_ALIAS_CLI_FIXTURE ? new IARF_LMS_Library_Owned_YouTube_Alias_Command() : new IARF_LMS_Library_Owned_Marker_Command();
		$command( $args, $assoc );
	} catch ( Marker_CLI_Halt $halt ) {
		$exit_code = $halt->getCode();
	}
	marker_cli_assert( $expected_exit === $exit_code && 1 === count( WP_CLI::$lines ), 'Wrong exit or receipt count' );
	$line = WP_CLI::$lines[0];
	marker_cli_assert( is_string( $line ) && ! str_contains( $line, "\n" ), 'Multiline output' );
	$receipt = json_decode( $line, true, 16, JSON_THROW_ON_ERROR );
	marker_cli_assert( is_array( $receipt ), 'Malformed receipt' );
	$allowed = array( 'status', 'code', 'selected_count', 'changed_count', 'verified_readback', 'cache_refreshed', 'committed', 'plan_sha256' );
	marker_cli_assert( array() === array_diff( array_keys( $receipt ), $allowed ), 'Private or arbitrary receipt fields' );
	foreach ( array( 'Synthetic', 'https:', 'extra_data', 'actor_id', 'item_id', 'course_id', '/var/tmp/', 'native diagnostic' ) as $private ) {
		marker_cli_assert( ! str_contains( $line, $private ), 'Private receipt content' );
	}
	return $receipt;
}

marker_cli_assert( 'IARF_LMS_Library_Owned_Marker_Command' === ( WP_CLI::$commands['iarf-lms library-owned-markers'] ?? null ), 'Command not registered' );
if ( $missing ) {
	$GLOBALS['wpdb'] = new wpdb();
	marker_cli_assert( ! class_exists( 'Free_Library_Private_Maintenance_Manifest_File', false ) && ! class_exists( 'Free_Library_LMS_Projection_Classifier', false ), 'Missing mode loaded sibling Library' );
	$result = marker_cli_run(
		array( 'plan' ),
		array(
			'plan'          => '/var/tmp/iarf-owned-marker-cli-sol61/absent.json',
			'bindings'      => '[{"item_id":101,"course_id":11,"entity_type":"course","entity_id":11}]',
			'expected-home' => 'https://example.org',
		),
		1
	);
	marker_cli_assert(
		array(
			'status'    => 'error',
			'code'      => 'unavailable',
			'committed' => false,
		) === $result && array() === $GLOBALS['wpdb']->calls && ! file_exists( '/var/tmp/iarf-owned-marker-cli-sol61/absent.json' ),
		'Missing Library touched state or misreported'
	);
	echo "PASS owned-marker CLI Library missing\n";
	return;
}

$alias_cli = defined( 'IARF_ALIAS_CLI_FIXTURE' ) && IARF_ALIAS_CLI_FIXTURE;
$base      = $alias_cli ? sys_get_temp_dir() . '/iarf-owned-alias-cli' : '/var/tmp/iarf-owned-marker-cli-sol61';
if ( ! is_dir( $base ) ) {
	marker_cli_assert( mkdir( $base, 0700 ), 'Private base creation failed' );
}
marker_cli_assert( realpath( $base ) === $base && 0700 === ( fileperms( $base ) & 07777 ), 'Private base not canonical/private' );
$directory = $base . '/fixture-' . bin2hex( random_bytes( 8 ) );
marker_cli_assert( mkdir( $directory, 0700 ), 'Owned fixture creation failed' );
$owned = array();
try {
	list( $db, $service, $selection ) = $alias_cli ? alias_fixture() : marker_fixture();
	$GLOBALS['wpdb']                  = $db;
	$path                             = $directory . '/plan.json';
	$owned[]                          = $path;
	$assoc                            = array(
		'plan'          => $path,
		'bindings'      => json_encode( $selection, JSON_THROW_ON_ERROR ),
		'expected-home' => 'https://example.org',
	);
	$before                           = $db->tables;
	$planned                          = marker_cli_run( array( 'plan' ), $assoc );
	marker_cli_assert( 'planned' === $planned['status'] && 3 === $planned['selected_count'] && 3 === $planned['changed_count'] && false === $planned['verified_readback'] && false === $planned['cache_refreshed'] && false === $planned['committed'], 'Plan summary' );
	marker_cli_assert( $before === $db->tables && 0 === $db->writes && 0 === $GLOBALS['marker_cache'] && ! iarf_lifecycle_tx_has_transaction_control( $db->query_names( 'query' ) ), 'Plan mutated state' );
	marker_cli_assert( 0600 === ( fileperms( $path ) & 07777 ) && hash_file( 'sha256', $path ) === $planned['plan_sha256'], 'Private file mode or exact digest' );
	$input = array(
		'plan'        => $path,
		'plan-sha256' => $planned['plan_sha256'],
	);
	$apply = $input + array( 'yes' => true );
	marker_cli_assert( 'applied' === marker_cli_run( array( 'apply' ), $apply )['status'], 'Apply failed' );
	$writes = $db->writes;
	marker_cli_assert( 'already_applied' === marker_cli_run( array( 'apply' ), $apply )['status'] && $writes === $db->writes, 'Replay DML' );
	$calls = count( $db->query_names( 'query' ) );
	$cache = $GLOBALS['marker_cache'];
	$check = marker_cli_run( array( 'verify' ), $input );
	marker_cli_assert( 'already_applied' === $check['status'] && false === $check['committed'] && false === $check['cache_refreshed'] && $cache === $GLOBALS['marker_cache'] && ( $alias_cli ? ! iarf_lifecycle_tx_has_transaction_control( array_slice( $db->query_names( 'query' ), $calls ) ) : count( $db->query_names( 'query' ) ) === $calls ), 'Verify mutated state' );
	marker_cli_assert( 'restored' === marker_cli_run( array( 'restore' ), $apply )['status'] && $before === $db->tables, 'Inverse exactness' );
	marker_cli_assert( 'already_restored' === marker_cli_run( array( 'restore' ), $apply )['status'], 'Inverse replay' );
	marker_cli_assert( 'already_restored' === marker_cli_run( array( 'verify' ), $input + array( 'restored' => true ) )['status'], 'Inverse verify' );

	$writes  = $db->writes;
	$invalid = array(
		array( array( 'apply' ), $input ),
		array( array( 'restore' ), $input + array( 'yes' => 'true' ) ),
		array( array( 'verify' ), $input + array( 'yes' => true ) ),
		array( array( 'verify' ), $input + array( 'restored' => 1 ) ),
		array( array( 'apply' ), $apply + array( 'unknown' => true ) ),
		array( array( 'plan', 'apply' ), $assoc ),
		array( array( 'plan' ), $assoc + array( 'yes' => true ) ),
		array( array( 'apply' ), array_replace( $apply, array( 'plan-sha256' => str_repeat( '0', 64 ) ) ) ),
		array( array( 'plan' ), array_replace( $assoc, array( 'bindings' => '{}' ) ) ),
		array( array( 'plan' ), array_replace( $assoc, array( 'bindings' => str_repeat( ' ', 8193 ) ) ) ),
		array( array( 'plan' ), array_replace( $assoc, array( 'bindings' => '[' ) ) ),
	);
	foreach ( $invalid as list( $args, $flags ) ) {
		$result = marker_cli_run( $args, $flags, 1 );
		marker_cli_assert( false === $result['committed'] && $writes === $db->writes, 'Invalid input mutation' );
	}
	$private_sha = hash_file( 'sha256', $path );
	marker_cli_run( array( 'plan' ), $assoc, 1 );
	marker_cli_assert( hash_file( 'sha256', $path ) === $private_sha, 'Existing plan overwritten' );
	foreach ( array( '7', 7.0, true, 0 ) as $actor ) {
		$GLOBALS['marker_actor'] = $actor;
		marker_cli_assert( 'forbidden' === marker_cli_run( array( 'apply' ), $apply, 1 )['code'] && $writes === $db->writes, 'Coerced actor' );
	}
	$GLOBALS['marker_actor'] = 8;
	marker_cli_assert( 'forbidden' === marker_cli_run( array( 'apply' ), $apply, 1 )['code'], 'Foreign actor' );
	$GLOBALS['marker_actor'] = 7;
	$GLOBALS['marker_admin'] = false;
	marker_cli_assert( 'forbidden' === marker_cli_run( array( 'apply' ), $apply, 1 )['code'], 'Nonadministrator' );
	$GLOBALS['marker_admin'] = true;
	$wrong_home              = $directory . '/wrong-home.json';
	$owned[]                 = $wrong_home;
	marker_cli_assert(
		'forbidden' === marker_cli_run(
			array( 'plan' ),
			array_replace(
				$assoc,
				array(
					'plan'          => $wrong_home,
					'expected-home' => 'https://foreign.example.org',
				)
			),
			1
		)['code'] && ! file_exists( $wrong_home ),
		'Foreign home'
	);
	$coerced               = $selection;
	$coerced[0]['item_id'] = '101';
	marker_cli_run(
		array( 'plan' ),
		array_replace(
			$assoc,
			array(
				'plan'     => $wrong_home,
				'bindings' => json_encode( $coerced, JSON_THROW_ON_ERROR ),
			)
		),
		1
	);
	marker_cli_assert( ! file_exists( $wrong_home ) && $writes === $db->writes, 'Coerced tuple wrote state' );
	foreach ( array(
		'actor_id'      => 8,
		'expected_home' => 'https://foreign.example.org',
	) as $field => $foreign ) {
		$foreign_plan           = Free_Library_Private_Maintenance_Manifest_File::read( $path, $private_sha );
		$foreign_plan[ $field ] = $foreign;
		$foreign_path           = $directory . '/foreign-' . $field . '.json';
		$owned[]                = $foreign_path;
		$foreign_sha            = Free_Library_Private_Maintenance_Manifest_File::persist( $foreign_path, json_encode( $foreign_plan, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) );
		marker_cli_assert( is_string( $foreign_sha ), 'Foreign fixture persistence' );
		marker_cli_assert(
			'forbidden' === marker_cli_run(
				array( 'apply' ),
				array(
					'plan'        => $foreign_path,
					'plan-sha256' => $foreign_sha,
					'yes'         => true,
				),
				1
			)['code'] && $writes === $db->writes,
			'Foreign plan authority reused'
		);
	}
	if ( $alias_cli ) {
		marker_cli_assert( 'IARF_LMS_Library_Owned_YouTube_Alias_Command' === ( WP_CLI::$commands['iarf-lms library-owned-youtube-aliases'] ?? null ), 'Alias command not registered' );
		$original_plan = Free_Library_Private_Maintenance_Manifest_File::read( $path, $private_sha );
		foreach ( array( 'family', 'extra', 'after', 'before', 'digest' ) as $malformed ) {
			$bad = $original_plan;
			if ( 'family' === $malformed ) {
				$bad['family'] = 'lms_owned_identity_markers';
			} elseif ( 'extra' === $malformed ) {
				$bad['rows'][0]['before_extra_data'] = '{}';
			} elseif ( 'after' === $malformed ) {
				$bad['rows'][0]['after_youtube_id'] = 'arbitrary';
			} elseif ( 'before' === $malformed ) {
				$bad['rows'][0]['before_youtube_id'] = 123;
			} else {
				$bad['rows'][0]['versions_hash'] = str_repeat( 'A', 64 );
			}
			$bad_path = $directory . '/malformed-' . $malformed . '.json';
			$owned[]  = $bad_path;
			$bad_sha  = Free_Library_Private_Maintenance_Manifest_File::persist( $bad_path, json_encode( $bad, JSON_THROW_ON_ERROR ) );
			marker_cli_assert(
				'invalid' === marker_cli_run(
					array( 'apply' ),
					array(
						'plan'        => $bad_path,
						'plan-sha256' => $bad_sha,
						'yes'         => true,
					),
					1
				)['code'] && $writes === $db->writes,
				'Malformed alias manifest dispatched'
			);
		}
		WP_CLI::$lines = array();
		try {
			( new IARF_LMS_Library_Owned_Marker_Command() )( array( 'apply' ), $apply );
		} catch ( Marker_CLI_Halt $halt ) {
			marker_cli_assert( 1 === $halt->getCode(), 'Cross-family marker exit' );
		}
		marker_cli_assert( 'invalid' === json_decode( WP_CLI::$lines[0], true )['code'] && $writes === $db->writes, 'Alias plan reached marker family' );
	}
	$db->tables['wp_free_library_items'][101]['title'] = 'stale';
	marker_cli_assert( 'conflict' === marker_cli_run( array( 'apply' ), $apply, 1 )['code'] && $writes === $db->writes, 'Stale preimage accepted' );

	$open_directory = $directory . '/open';
	marker_cli_assert( mkdir( $open_directory, 0755 ), 'Open directory creation failed' );
	marker_cli_assert( chmod( $open_directory, 0755 ), 'Open directory mode setup failed' );
	marker_cli_run( array( 'plan' ), array_replace( $assoc, array( 'plan' => $open_directory . '/plan.json' ) ), 1 );
	marker_cli_assert( ! file_exists( $open_directory . '/plan.json' ), 'Nonprivate plan created' );
	marker_cli_assert( rmdir( $open_directory ), 'Owned directory cleanup' );

	if ( $alias_cli ) {
		list( $db, $service, $selection )                       = alias_fixture();
		$db->tables['wp_free_library_items'][101]['youtube_id'] = '0';
		$debt_path = $directory . '/conversion-required.json';
		$owned[]   = $debt_path;
		$result    = marker_cli_run( array( 'plan' ), array_replace( $assoc, array( 'plan' => $debt_path ) ), 1 );
		marker_cli_assert( 'conversion_required' === $result['code'] && false === $result['committed'] && ! file_exists( $debt_path ), 'Unaccounted alias CLI receipt/persistence' );
	}
	foreach ( array( 'cache_pending', 'commit_unknown' ) as $fault ) {
		$options                          = 'commit_unknown' === $fault ? array(
			'commit_result'        => false,
			'commit_unknown_state' => true,
		) : array();
		list( $db, $service, $selection ) = $alias_cli ? alias_fixture( $options ) : marker_fixture( $options );
		$GLOBALS['wpdb']                  = $db;
		$fault_path                       = $directory . '/' . $fault . '.json';
		$owned[]                          = $fault_path;
		$planned                          = marker_cli_run( array( 'plan' ), array_replace( $assoc, array( 'plan' => $fault_path ) ) );
		$GLOBALS['marker_cache_throw']    = 'cache_pending' === $fault;
		$result                           = marker_cli_run(
			array( 'apply' ),
			array(
				'plan'        => $fault_path,
				'plan-sha256' => $planned['plan_sha256'],
				'yes'         => true,
			),
			1
		);
		marker_cli_assert( $fault === $result['code'] && ( 'cache_pending' === $fault ? true : 'unknown' ) === $result['committed'] && $db->writes > 0, 'Untruthful uncertain receipt' );
	}
	foreach ( $alias_cli ? array( 'root_witness', 'container_witness' ) : array( 'root_witness' ) as $shape ) {
		list( $db, $service, $selection ) = $alias_cli ? alias_fixture( array( $shape => true ) ) : marker_fixture();
		if ( ! $alias_cli ) {
			$selection = marker_root_witness( $db, $selection );
		}
		$GLOBALS['wpdb'] = $db;
		$shape_before    = $db->tables;
		$shape_path      = $directory . '/' . $shape . '.json';
		$owned[]         = $shape_path;
		$shape_plan      = marker_cli_run(
			array( 'plan' ),
			array(
				'plan'          => $shape_path,
				'bindings'      => json_encode( $selection, JSON_THROW_ON_ERROR ),
				'expected-home' => 'https://example.org',
			)
		);
		$shape_input     = array(
			'plan'        => $shape_path,
			'plan-sha256' => $shape_plan['plan_sha256'],
			'yes'         => true,
		);
		marker_cli_assert( 'applied' === marker_cli_run( array( 'apply' ), $shape_input )['status'], 'Witness CLI apply' );
		marker_cli_assert( 'already_applied' === marker_cli_run( array( 'apply' ), $shape_input )['status'], 'Witness CLI replay' );
		marker_cli_assert( 'restored' === marker_cli_run( array( 'restore' ), $shape_input )['status'] && $shape_before === $db->tables, 'Witness CLI inverse' );
		$manifest                         = json_decode( file_get_contents( $shape_path ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['rows'][0]['entity_id'] = 99;
		if ( ! $alias_cli ) {
			$manifest['rows'][0]['entity_type'] = 'source_container';
			$manifest['rows'][0]['entity_id']   = 11;
		}
		$forged_path = $directory . '/forged-' . $shape . '.json';
		$owned[]     = $forged_path;
		file_put_contents( $forged_path, json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		chmod( $forged_path, 0600 );
		marker_cli_assert(
			'invalid' === marker_cli_run(
				array( 'apply' ),
				array(
					'plan'        => $forged_path,
					'plan-sha256' => hash_file( 'sha256', $forged_path ),
					'yes'         => true,
				),
				1
			)['code'],
			'Forged witness tuple admitted'
		);
	}
	if ( ! $alias_cli ) {
		list( $db, $service, $selection ) = marker_fixture();
		$GLOBALS['wpdb']                  = $db;
		$selection[0]['entity_type']      = 'source_container';
		$rejected_path                    = $directory . '/marker-container.json';
		marker_cli_assert(
			'invalid' === marker_cli_run(
				array( 'plan' ),
				array(
					'plan'          => $rejected_path,
					'bindings'      => json_encode( $selection, JSON_THROW_ON_ERROR ),
					'expected-home' => 'https://example.org',
				),
				1
			)['code'] && ! file_exists( $rejected_path ),
			'Marker CLI admitted container'
		);
	}
	echo $alias_cli ? "PASS owned-alias CLI paired transport\n" : "PASS owned-marker CLI paired transport\n";
} finally {
	foreach ( $owned as $owned_path ) {
		if ( is_file( $owned_path ) ) {
			unlink( $owned_path );
		}
	}
	rmdir( $directory );
}
