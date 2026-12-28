<?php
// phpcs:ignoreFile WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- The requested fixture path follows this repository's established test filename convention.
/**
 * Focused tests for the current-schema LMS migration retirement guard.
 *
 * @package IARFNetwork
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );

$GLOBALS['lms_current_retirement_probe'] = array(
	'option_present' => false,
	'option_value' => null,
	'option_reads' => 0,
	'option_writes' => 0,
);

$test_doubles = new class() {
	/**
	 * Captured CLI errors.
	 *
	 * @var array<int, string>
	 */
	public static array $errors = array();

	/**
	 * Whether the CLI error stub returns normally.
	*
	* @var bool
	*/
	public static bool $return_from_error = false;

	/**
	 * Number of calls to the synthetic Drive provider.
	*
	* @var int
	*/
	public static int $provider_calls = 0;

	/**
	 * Database prefix used by the loaded LMS command.
	*
	* @var string
	*/
	public string $prefix = 'wp_';

	/**
	 * Database calls observed by this fixture.
	*
	* @var array<int, string>
	*/
	public array $events = array();

	/**
	 * Register a WP-CLI command stub.
	 *
	 * @return void
	 */
	public static function add_command(): void {}

	/**
	 * Record or throw a WP-CLI error.
	 *
	 * @param string $message Error text supplied by the command.
	* @return void
	 */
	public static function error( $message ): void {
		self::$errors[] = (string) $message;
		if ( ! self::$return_from_error ) {
			throw new RuntimeException( 'WP_CLI_ERROR_SENTINEL' );
		}
	}

	/**
	 * Mark the first prepared database query.
	 *
	 * @param string $query SQL query to prepare.
	 * @param mixed  ...$args Preparation arguments.
	 * @return string
	 */
	public function prepare( string $query, ...$args ): string {
		unset( $args );
		$this->events[] = 'prepare';
		return $query;
	}

	/**
	 * Stop at the first audit read.
	 *
	 * @param string|null $query SQL query to inspect.
	 * @param int          $column Result column.
	 * @param int          $row Result row.
	 * @return mixed
	 */
	public function get_var( ?string $query = null, int $column = 0, int $row = 0 ): mixed {
		unset( $query, $column, $row );
		$this->events[] = 'get_var';
		throw new RuntimeException( 'FIRST_AUDIT_READ_SENTINEL' );
	}

	/**
	 * Fail closed on any database method outside the first-read protocol.
	 *
	 * @param string $method Database method name.
	 * @param array  $arguments Supplied arguments.
	 * @return never
	 */
	public function __call( string $method, array $arguments ): never {
		unset( $arguments );
		$this->events[] = $method;
		throw new RuntimeException( 'UNEXPECTED_DATABASE_ACCESS' );
	}

	/**
	 * Record construction of the synthetic Drive provider.
	 *
	 * @return void
	 */
	public function __construct() {
		++self::$provider_calls;
	}

	/**
	 * Record the provider authorization probe.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		++self::$provider_calls;
		return true;
	}

	/**
	 * Record a provider metadata lookup.
	 *
	 * @param string $file_id Provider file identifier.
	 * @return null
	 */
	public function get_file_metadata( string $file_id ) {
		unset( $file_id );
		++self::$provider_calls;
		return null;
	}
};

class_alias( get_class( $test_doubles ), 'WP_CLI' );
class_alias( get_class( $test_doubles ), 'IARF_GDrive_Service' );

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This standalone fixture installs its isolated wpdb double into WordPress's database slot.
$GLOBALS['wpdb'] = $test_doubles;

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The fixture needs standalone WordPress function stubs alongside its database double.
/**
 * Read the fixture's controlled LMS schema version.
 *
 * @param string $option_name Option name.
 * @param mixed  $default_value Default returned for an absent option.
 * @return mixed
 */
function get_option( string $option_name, mixed $default_value = false ): mixed {
	if ( 'iarf_lms_db_version' !== $option_name ) {
		return $default_value;
	}

	++$GLOBALS['lms_current_retirement_probe']['option_reads'];
	if ( ! $GLOBALS['lms_current_retirement_probe']['option_present'] ) {
		return $default_value;
	}

	return $GLOBALS['lms_current_retirement_probe']['option_value'];
}

/**
 * Count a fixture option update.
 *
 * @param string $option_name Option name.
 * @param mixed  $value Option value.
 * @param bool   $autoload Whether to autoload the option.
 * @return bool
 */
function update_option( string $option_name, mixed $value, $autoload = null ): bool {
	unset( $option_name, $value, $autoload );
	++$GLOBALS['lms_current_retirement_probe']['option_writes'];
	return true;
}

/**
 * Count a fixture option insertion.
 *
 * @param string $option_name Option name.
 * @param mixed  $value Option value.
 * @param string $deprecated Deprecated argument.
 * @param string $autoload Whether to autoload the option.
 * @return bool
 */
function add_option( string $option_name, mixed $value, string $deprecated = '', $autoload = 'yes' ): bool {
	unset( $option_name, $value, $deprecated, $autoload );
	++$GLOBALS['lms_current_retirement_probe']['option_writes'];
	return true;
}

/**
 * Count a fixture option deletion.
 *
 * @param string $option_name Option name.
 * @return bool
 */
function delete_option( string $option_name ): bool {
	unset( $option_name );
	++$GLOBALS['lms_current_retirement_probe']['option_writes'];
	return true;
}

/**
 * Escape fixture assertion text for the exception message.
 *
 * @param string $text Assertion text.
 * @return string
 */
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Fail a current-schema migration retirement assertion.
 *
 * @param bool   $condition Whether the condition passed.
 * @param string $message Failure detail.
 * @return void
 */
function lms_current_retirement_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

/**
 * Run one public apply call with the configured fixture state.
 *
 * @param bool       $option_present Whether the LMS version option exists.
 * @param mixed      $option_value Stored option value.
 * @param array      $assoc_args WP-CLI arguments.
 * @param bool       $return_from_error Whether the CLI error stub returns.
 * @return array
 */
function lms_current_retirement_run( bool $option_present, mixed $option_value, array $assoc_args, bool $return_from_error = false ): array {
	global $wpdb;

	$GLOBALS['lms_current_retirement_probe']['option_present'] = $option_present;
	$GLOBALS['lms_current_retirement_probe']['option_value'] = $option_value;
	$GLOBALS['lms_current_retirement_probe']['option_reads'] = 0;
	$GLOBALS['lms_current_retirement_probe']['option_writes'] = 0;
	$wpdb->events = array();
	WP_CLI::$errors = array();
	WP_CLI::$return_from_error = $return_from_error;
	WP_CLI::$provider_calls = 0;

	$outcome = 'returned';
	try {
		$command = new IARF_LMS_Migration_Command();
		$command->apply( array(), $assoc_args );
	} catch ( RuntimeException $error ) {
		if ( 'WP_CLI_ERROR_SENTINEL' === $error->getMessage() ) {
			$outcome = 'cli_error';
		} elseif ( in_array( $error->getMessage(), array( 'FIRST_AUDIT_READ_SENTINEL', 'UNEXPECTED_DATABASE_ACCESS' ), true ) ) {
			$outcome = 'audit_read';
		} else {
			throw $error;
		}
	}

	return array(
		'outcome' => $outcome,
		'option_reads' => $GLOBALS['lms_current_retirement_probe']['option_reads'],
		'option_writes' => $GLOBALS['lms_current_retirement_probe']['option_writes'],
		'provider_calls' => WP_CLI::$provider_calls,
		'db_events' => $wpdb->events,
		'cli_errors' => WP_CLI::$errors,
	);
}

$migration_path = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-migration-command.php';
require_once $migration_path;

$refusal_cases = array(
	array(
		'label' => 'current 1.14.0',
		'present' => true,
		'value' => '1.14.0',
	),
	array(
		'label' => 'current 1.14.1',
		'present' => true,
		'value' => '1.14.1',
	),
	array(
		'label' => 'current 1.15.0',
		'present' => true,
		'value' => '1.15.0',
	),
	array(
		'label' => 'future 1.999.0',
		'present' => true,
		'value' => '1.999.0',
	),
	array(
		'label' => 'absent option',
		'present' => false,
		'value' => null,
	),
	array(
		'label' => 'false option',
		'present' => true,
		'value' => false,
	),
	array(
		'label' => 'integer option',
		'present' => true,
		'value' => 11400,
	),
	array(
		'label' => 'array option',
		'present' => true,
		'value' => array( '1.13.9' ),
	),
	array(
		'label' => 'malformed version',
		'present' => true,
		'value' => '1.14.0.0',
	),
	array(
		'label' => 'empty version',
		'present' => true,
		'value' => '',
	),
	array(
		'label' => 'leading zero version',
		'present' => true,
		'value' => '01.14.0',
	),
	array(
		'label' => 'oversize version',
		'present' => true,
		'value' => '1.' . str_repeat( '9', 30 ) . '.0',
	),
);

foreach ( $refusal_cases as $case ) {
	$result = lms_current_retirement_run( $case['present'], $case['value'], array( 'yes' => true, 'check-gdrive' => true ) );
	lms_current_retirement_assert( 'cli_error' === $result['outcome'], 'A current or unsupported baseline did not refuse apply: ' . $case['label'] );
	lms_current_retirement_assert( 1 === $result['option_reads'], 'The apply guard did not read the stored LMS version exactly once.' );
	lms_current_retirement_assert( 0 === $result['option_writes'], 'A refused apply mutated an option.' );
	lms_current_retirement_assert( array() === $result['db_events'], 'A refused apply reached the database.' );
	lms_current_retirement_assert( 0 === $result['provider_calls'], 'A refused apply reached a provider.' );
	lms_current_retirement_assert( 1 === count( $result['cli_errors'] ), 'A refused apply did not issue one finite CLI error.' );
}

$returning_error_cases = array(
	array(
		'present' => true,
		'value' => '1.14.0',
	),
	array(
		'present' => true,
		'value' => '1.14.0.0',
	),
	array(
		'present' => false,
		'value' => null,
	),
);
foreach ( $returning_error_cases as $case ) {
	$result = lms_current_retirement_run( $case['present'], $case['value'], array( 'yes' => true, 'check-gdrive' => true ), true );
	lms_current_retirement_assert( 'returned' === $result['outcome'], 'A returning CLI error continued past the current/invalid baseline guard.' );
	lms_current_retirement_assert( 0 === $result['option_writes'] && array() === $result['db_events'], 'A returning CLI error allowed work after refusal.' );
	lms_current_retirement_assert( 0 === $result['provider_calls'], 'A returning CLI error allowed provider work after refusal.' );
	lms_current_retirement_assert( 1 === count( $result['cli_errors'] ), 'The returning CLI error path did not issue exactly one error.' );
}

$missing_confirmation = lms_current_retirement_run( true, '1.14.0', array( 'check-gdrive' => true ) );
lms_current_retirement_assert( 'cli_error' === $missing_confirmation['outcome'], 'Apply without --yes did not preserve its existing refusal.' );
lms_current_retirement_assert( 0 === $missing_confirmation['option_reads'], 'Apply read the database version before checking --yes.' );
lms_current_retirement_assert( array() === $missing_confirmation['db_events'], 'Apply without --yes reached the database.' );

$returning_missing_confirmation = lms_current_retirement_run( true, '1.13.9', array( 'check-gdrive' => true ), true );
lms_current_retirement_assert( 'returned' === $returning_missing_confirmation['outcome'], 'Apply without --yes continued after a returning CLI error.' );
lms_current_retirement_assert( 0 === $returning_missing_confirmation['option_reads'], 'Apply without --yes read its version after a returning CLI error.' );
lms_current_retirement_assert( 0 === $returning_missing_confirmation['option_writes'] && 0 === $returning_missing_confirmation['provider_calls'] && array() === $returning_missing_confirmation['db_events'], 'Apply without --yes reached a mutation, provider or database path after a returning CLI error.' );

$historical_cases = array( '1.13.9', '1.10.0' );
foreach ( $historical_cases as $version ) {
	$result = lms_current_retirement_run( true, $version, array( 'yes' => true, 'check-gdrive' => true ) );
	lms_current_retirement_assert( 'audit_read' === $result['outcome'], 'A supported historical baseline did not reach the first audit read.' );
	lms_current_retirement_assert( array( 'prepare', 'get_var' ) === $result['db_events'], 'The historical baseline did not stop at the first SQL read.' );
	lms_current_retirement_assert( 1 === $result['option_reads'], 'The historical baseline did not read its version exactly once before audit.' );
	lms_current_retirement_assert( 0 === $result['option_writes'], 'The bounded audit sentinel path mutated an option.' );
	lms_current_retirement_assert( 0 === $result['provider_calls'], 'The bounded audit sentinel path reached a provider.' );
	lms_current_retirement_assert( array() === $result['cli_errors'], 'The historical baseline was refused before the audit sentinel.' );
}

echo "LMS current-schema migration retirement guard tests passed.\n";
