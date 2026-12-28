<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Keep the standalone fixture with the existing test filename family.
/**
 * Prove LMS media and publication methods refuse active or unknown caller transactions first.
 *
 * The SQL-aware connection fixture models probe responses; it does not prove
 * native database lock behavior.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Keep the required global WordPress hook stub beside this single-class CLI assertion fixture.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-media-variant-writer.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

/** Count hook calls if a refused operation reaches the post-commit path.
 *
 * @param mixed ...$args Hook name and arguments.
 * @return void
 */
function do_action( ...$args ): void {
	$GLOBALS['media_admission_hooks'][] = $args; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Record forbidden hook calls in this isolated CLI fixture.
}

/** Admission assertions for actual LMS media and publication callers. */
final class IARF_LMS_Media_Admission_Test {
	/**
	 * Run the finite active and unknown transaction cases for the selected public methods.
	 *
	 * @return int Process exit status.
	 */
	public static function run(): int {
		$operations = self::operations();
		$unknowns   = self::unknown_states();
		$checks     = 0;
		$failures   = array();

		foreach ( $operations as $operation_name => $operation ) {
			$refusal = self::refusal_contract( $operation['refusal_domain'] );
			++$checks;
			try {
				self::exercise_refusal( $operation, 'active_caller_transaction', array( 'transaction_open' => true ), $refusal['active'] );
			} catch ( Throwable $error ) {
				$failures[] = $operation_name . '/active: ' . $error->getMessage();
			}

			foreach ( $unknowns as $case_name => $options ) {
				++$checks;
				try {
					self::exercise_refusal( $operation, $case_name, array_merge( array( 'transaction_open' => true ), $options ), $refusal['unknown'] );
				} catch ( Throwable $error ) {
					$failures[] = $operation_name . '/' . $case_name . ': ' . $error->getMessage();
				}
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI counters are integers and failure labels are fixed fixture names.
		printf( "LMS caller transaction admission: %d passed, %d failed.\n", $checks - count( $failures ), count( $failures ) );
		foreach ( $failures as $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Finite CLI diagnostics contain fixture names and assertion messages only.
			echo $failure . "\n";
		}

		return empty( $failures ) ? 0 : 1;
	}

	/**
	 * Get public operations with deliberately unusable business arguments.
	 *
	 * @return array<string, array{class:string,method:string,args:array,refusal_domain:string}>
	 */
	private static function operations(): array {
		return array(
			'save'                         => array(
				'class'          => IARF_LMS_Media_Variant_Writer::class,
				'method'         => 'save_media_track',
				'args'           => array( 'invalid-course', 'invalid-track', null ),
				'refusal_domain' => 'media',
			),
			'delete'                       => array(
				'class'          => IARF_LMS_Media_Variant_Writer::class,
				'method'         => 'delete_media_track',
				'args'           => array( 'invalid-course', 'invalid-track', null ),
				'refusal_domain' => 'media',
			),
			'request_publication'          => array(
				'class'          => IARF_LMS_Publication_Service::class,
				'method'         => 'request_publication',
				'args'           => array( 'invalid-course', null, 0, null ),
				'refusal_domain' => 'course',
			),
		);
	}

	/**
	 * Get the exact refusal contract for one caller family.
	 *
	 * @param string $domain Media or course admission error family.
	 * @return array{active:array{code:string,status:int,message:string},unknown:array{code:string,status:int,message:string}}
	 * @throws InvalidArgumentException When the descriptor names an unsupported refusal family.
	 */
	private static function refusal_contract( string $domain ): array {
		if ( 'media' === $domain ) {
			return array(
				'active'  => array(
					'code'    => 'media_track_transaction_active',
					'status'  => 409,
					'message' => 'Media track operations require an idle database connection.',
				),
				'unknown' => array(
					'code'    => 'media_track_transaction_state_unknown',
					'status'  => 503,
					'message' => 'Could not verify the media track transaction state.',
				),
			);
		}

		if ( 'course' === $domain ) {
			return array(
				'active'  => array(
					'code'    => 'course_transaction_active',
					'status'  => 409,
					'message' => 'Course operations require an idle database connection.',
				),
				'unknown' => array(
					'code'    => 'course_transaction_state_unknown',
					'status'  => 503,
					'message' => 'Could not verify the database transaction state.',
				),
			);
		}

		throw new InvalidArgumentException( 'The fixture operation selected an unknown refusal family.' );
	}

	/**
	 * Get the shared transaction helper's supported unknown-state options.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function unknown_states(): array {
		return array(
			'autocommit_disabled'          => array( 'autocommit' => 0 ),
			'autocommit_noncanonical'      => array( 'autocommit' => '1.0' ),
			'savepoint_false'              => array( 'savepoint_result' => false ),
			'savepoint_diagnostic'         => array( 'savepoint_error' => 'Simulated SAVEPOINT diagnostic.' ),
			'malformed_prepare'            => array( 'malformed_prepare' => true ),
			'release_unrelated_error'      => array(
				'release_result'     => false,
				'release_error'      => 'Unrelated release failure.',
				'release_error_code' => 1105,
			),
			'suppression_restoration_fail' => array( 'restore_suppression_failure' => true ),
		);
	}

	/**
	 * Assert an exact finite refusal without business reads, writes, controls or hooks.
	 *
	 * @param array{class:string,method:string,args:array,refusal_domain:string} $operation Selected owner method and arguments.
	 * @param string                                                             $case_name Finite case label.
	 * @param array<string, mixed>                                               $options Shared fixture response options.
	 * @param array{code:string,status:int,message:string}                       $expected Expected finite refusal contract.
	 * @return void
	 * @throws RuntimeException When the owner or probe violates the refusal contract.
	 */
	private static function exercise_refusal( array $operation, string $case_name, array $options, array $expected ): void {
		$database                         = new IARF_Course_Lifecycle_Transaction_Test_DB( $options );
		$GLOBALS['wpdb']                  = $database; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind the actual writer to its disposable WordPress database double.
		$GLOBALS['media_admission_hooks'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the isolated forbidden-hook receipt.
		$GLOBALS['current_user']          = (object) array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Supply a stable disposable current principal.
			'ID'    => 7419,
			'roles' => array( 'administrator' ),
		);
		$principal                        = $GLOBALS['current_user'];
		$principal_id                     = spl_object_id( $principal );
		$principal_snapshot               = array(
			'ID'    => $principal->ID,
			'roles' => $principal->roles,
		);
		$transaction_open                 = $database->transaction_open;
		$owner_class                      = new ReflectionClass( $operation['class'] );
		$owner                            = $owner_class->newInstanceWithoutConstructor();
		$result                           = $owner->{$operation['method']}( ...$operation['args'] );

		self::check( is_wp_error( $result ), $case_name . ': result was not WP_Error.' );
		self::check( $expected['code'] === $result->get_error_code(), $case_name . ': error code differed.' );
		self::check( $expected['message'] === $result->get_error_message(), $case_name . ': error message differed.' );
		self::check(
			array(
				'status'    => $expected['status'],
				'retryable' => false,
			) === $result->get_error_data(),
			$case_name . ': status/retryable data differed.'
		);
		self::check( $transaction_open === $database->transaction_open, $case_name . ': caller transaction state changed.' );
		self::check( hash_equals( (string) $principal_id, (string) spl_object_id( $GLOBALS['current_user'] ) ), $case_name . ': current principal identity changed.' );
		self::check(
			array(
				'ID'    => $GLOBALS['current_user']->ID,
				'roles' => $GLOBALS['current_user']->roles,
			) === $principal_snapshot,
			$case_name . ': current principal fields changed.'
		);
		self::check( array() === $GLOBALS['media_admission_hooks'], $case_name . ': a post-commit hook ran.' );
		self::check( self::only_probe_calls( $database->calls ), $case_name . ': a business database method was reached.' );
		self::check( ! self::has_transaction_control( $database->calls ), $case_name . ': a transaction control statement was issued.' );
	}

	/**
	 * Check that recorded calls are limited to the shared connection-state probe.
	 *
	 * @param array<int, array<string, mixed>> $calls Shared adapter call receipt.
	 * @return bool Whether every recorded operation is an allowed probe operation.
	 */
	private static function only_probe_calls( array $calls ): bool {
		foreach ( $calls as $call ) {
			$kind = $call['kind'] ?? '';
			$sql  = $call['sql'] ?? '';
			if ( 'get_var' === $kind && 'SELECT @@session.autocommit' === $sql ) {
				continue;
			}
			if ( 'prepare' === $kind && in_array( $sql, array( 'SAVEPOINT %i', 'RELEASE SAVEPOINT %i' ), true ) ) {
				continue;
			}
			if ( 'query' === $kind && preg_match( '/^(?:SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?|RELEASE SAVEPOINT `?iarf_course_lifecycle_probe_[a-f0-9]+`?)$/', $sql ) ) {
				continue;
			}
			if ( 'get_row' === $kind && 'SHOW ERRORS LIMIT 1' === $sql ) {
				continue;
			}
			return false;
		}

		return true;
	}

	/**
	 * Detect forbidden caller transaction controls among recorded adapter queries.
	 *
	 * @param array<int, array<string, mixed>> $calls Shared adapter call receipt.
	 * @return bool Whether a START, COMMIT or ROLLBACK control was recorded.
	 */
	private static function has_transaction_control( array $calls ): bool {
		foreach ( $calls as $call ) {
			if ( 'query' === ( $call['kind'] ?? '' ) && preg_match( '/^(?:START TRANSACTION|COMMIT\\b|ROLLBACK\\b)/i', (string) ( $call['sql'] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Fail one finite acceptance assertion.
	 *
	 * @param bool   $condition Assertion result.
	 * @param string $message Fixed diagnostic message.
	 * @return void
	 * @throws RuntimeException When the assertion is false.
	 */
	private static function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Private CLI assertion text is not rendered as web output.
		}
	}
}

if ( 0 !== IARF_LMS_Media_Admission_Test::run() ) {
	exit( 1 );
}
exit;
// phpcs:enable Universal.Files.SeparateFunctionsFromOO.Mixed
