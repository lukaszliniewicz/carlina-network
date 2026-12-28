<?php

declare(strict_types=1);

namespace IARF_Network_Tests\ConnectAdmission {
	final class FixtureState {
		public static bool $loggedIn = true;
		public static ?string $appPasswordUuid = null;
		public static int $principalId = 13;
		public static int $loggedInCalls = 0;
		public static int $appPasswordCalls = 0;
		public static int $currentUserCalls = 0;
		public static int $setCurrentUserCalls = 0;
		public static int $nativeOperationCalls = 0;
		public static int $completedCases = 0;

		public static function reset_native_state( bool $loggedIn, ?string $appPasswordUuid ): void {
			self::$loggedIn             = $loggedIn;
			self::$appPasswordUuid      = $appPasswordUuid;
			self::$principalId          = 13;
			self::$loggedInCalls        = 0;
			self::$appPasswordCalls     = 0;
			self::$currentUserCalls     = 0;
			self::$setCurrentUserCalls  = 0;
			self::$nativeOperationCalls = 0;
		}
	}

	final class RequestStub {
		/** @param array<string,string> $headers */
		public function __construct( private array $headers = [] ) {}

		public function get_header( string $name ): ?string {
			foreach ( $this->headers as $key => $value ) {
				if ( 0 === strcasecmp( $key, $name ) ) {
					return $value;
				}
			}

			return null;
		}
	}

	final class ResourceCatalogStub {
		public int $registerCalls = 0;

		public function register( object $definition ): void {
			++$this->registerCalls;
		}
	}

	final class ManifestStub {
		public static int $constructorCalls = 0;

		public function __construct() {
			++self::$constructorCalls;
		}
	}

	final class LegacyPluginHost {
		public const SETTINGS_FAILURE = 'Synthetic Connect settings unavailable.';
		public const RUNTIME_FAILURE  = 'Synthetic Connect runtime unavailable.';

		public static int $instanceCalls = 0;
		public static int $settingsCalls = 0;
		public static int $runtimeCalls  = 0;

		private static ?self $singleton = null;

		public static function instance(): self {
			++self::$instanceCalls;
			return self::$singleton ??= new self();
		}

		public function settings(): object {
			++self::$settingsCalls;
			throw new \RuntimeException( self::SETTINGS_FAILURE );
		}

		public function runtime(): object {
			++self::$runtimeCalls;
			throw new \RuntimeException( self::RUNTIME_FAILURE );
		}
	}

	final class UnavailablePluginHost {
		public const SETTINGS_FAILURE = 'Synthetic Connect settings unavailable.';
		public const RUNTIME_FAILURE  = 'Synthetic Connect runtime unavailable.';

		public static int $instanceCalls = 0;
		public static int $settingsCalls = 0;
		public static int $runtimeCalls  = 0;
		public static int $contextCalls  = 0;

		private static ?self $singleton = null;

		public static function instance(): self {
			++self::$instanceCalls;
			return self::$singleton ??= new self();
		}

		public function settings(): object {
			++self::$settingsCalls;
			throw new \RuntimeException( self::SETTINGS_FAILURE );
		}

		public function runtime(): object {
			++self::$runtimeCalls;
			throw new \RuntimeException( self::RUNTIME_FAILURE );
		}

		public function currentContext(): null {
			++self::$contextCalls;
			return null;
		}
	}

	final class TestFailure extends \RuntimeException {
		public function __construct( public string $label ) {
			parent::__construct( $label );
		}
	}

	/** @phpstan-assert true $condition */
	function assert_test( bool $condition, string $label ): void {
		if ( ! $condition ) {
			throw new TestFailure( $label );
		}
	}

	function pass_case( string $mode, string $label ): void {
		++FixtureState::$completedCases;
		fwrite( STDOUT, 'PASS mode=' . $mode . ' case=' . $label . "\n" );
	}

	function assert_native_context( \IARF_MCP_Connect_Adapter $adapter, string $label ): void {
		assert_test( 13 === FixtureState::$principalId, $label . '_principal' );
		assert_test( ! $adapter->is_oauth(), $label . '_oauth' );
	}

	/** @param array<string,string> $headers */
	function run_native_success_case(
		\IARF_MCP_Connect_Adapter $adapter,
		string $mode,
		string $label,
		array $headers
	): void {
		FixtureState::reset_native_state( true, '123e4567-e89b-12d3-a456-426614174000' );
		$result  = new \stdClass();
		$request = new \WP_REST_Request( $headers );
		$actual  = $adapter->run(
			$request,
			static function () use ( $adapter, $result ): object {
				++FixtureState::$nativeOperationCalls;
				assert_native_context( $adapter, 'native_callback' );
				return $result;
			}
		);

		assert_test( $result === $actual, $label . '_result_preserved' );
		assert_test( 1 === FixtureState::$nativeOperationCalls, $label . '_callback_once' );
		assert_native_context( $adapter, $label );
		assert_test( FixtureState::$loggedInCalls > 0, $label . '_login_probe' );
		assert_test( FixtureState::$appPasswordCalls > 0, $label . '_uuid_probe' );
		assert_test( 0 === FixtureState::$setCurrentUserCalls, $label . '_no_user_switch' );
		pass_case( $mode, $label );
	}

	function run_native_domain_denial_case( \IARF_MCP_Connect_Adapter $adapter, string $mode ): void {
		FixtureState::reset_native_state( true, '123e4567-e89b-12d3-a456-426614174000' );
		$request = new \WP_REST_Request( [ 'authorization' => 'Basic dXNlcjpwYXNz' ] );
		$denial  = new \LogicException( 'Synthetic native domain denial.' );
		$seen    = null;

		try {
			$adapter->run(
				$request,
				static function () use ( $adapter, $denial ): never {
					++FixtureState::$nativeOperationCalls;
					assert_native_context( $adapter, 'native_domain_denial_callback' );
					throw $denial;
				}
			);
		} catch ( \Throwable $exception ) {
			$seen = $exception;
		}

		assert_test( $denial === $seen, 'native_domain_denial_identity' );
		assert_test( 1 === FixtureState::$nativeOperationCalls, 'native_domain_denial_callback_once' );
		assert_native_context( $adapter, 'native_domain_denial_after' );
		assert_test( FixtureState::$loggedInCalls > 0, 'native_domain_denial_login_probe' );
		assert_test( FixtureState::$appPasswordCalls > 0, 'native_domain_denial_uuid_probe' );
		assert_test( 0 === FixtureState::$setCurrentUserCalls, 'native_domain_denial_no_user_switch' );
		pass_case( $mode, 'native_domain_denial_identity' );
	}

	/**
	 * @param array<string,string> $headers
	 * @param 0|1                $expectedLoggedInCalls
	 * @param 0|1                $expectedAppPasswordCalls
	 */
	function run_denial_case(
		\IARF_MCP_Connect_Adapter $adapter,
		string $mode,
		string $label,
		array $headers,
		bool $loggedIn,
		?string $appPasswordUuid,
		int $expectedLoggedInCalls,
		int $expectedAppPasswordCalls
	): void {
		FixtureState::reset_native_state( $loggedIn, $appPasswordUuid );
		$request = new \WP_REST_Request( $headers );
		$denial  = null;

		try {
			$adapter->run(
				$request,
				static function () use ( $adapter ): never {
					++FixtureState::$nativeOperationCalls;
					assert_native_context( $adapter, 'denial_callback_unexpected' );
					throw new TestFailure( 'denial_callback_unexpected' );
				}
			);
		} catch ( \IARF_MCP_Connect_Denial $exception ) {
			$denial = $exception;
		}

		$expectedStatus = 'absent' === $mode ? 401 : 503;
		assert_test( $denial instanceof \IARF_MCP_Connect_Denial, $label . '_denial_type' );
		assert_test( $expectedStatus === $denial->status, $label . '_denial_status' );
		assert_test( null === $denial->challenge, $label . '_no_challenge' );
		assert_test( 0 === FixtureState::$nativeOperationCalls, $label . '_callback_not_entered' );
		assert_test(
			$expectedLoggedInCalls > 0
				? FixtureState::$loggedInCalls > 0
				: 0 === FixtureState::$loggedInCalls,
			$label . '_login_probe'
		);
		assert_test(
			$expectedAppPasswordCalls > 0
				? FixtureState::$appPasswordCalls > 0
				: 0 === FixtureState::$appPasswordCalls,
			$label . '_uuid_probe'
		);
		assert_test( 0 === FixtureState::$setCurrentUserCalls, $label . '_no_user_switch' );
		assert_native_context( $adapter, $label );
		pass_case( $mode, $label );
	}

	function run_registration_case( \IARF_MCP_Connect_Adapter $adapter, string $mode ): void {
		$catalog = new \WpMcpConnect\WordPress\ResourceCatalog();
		$exception = null;

		try {
			$adapter->register_resource( $catalog );
		} catch ( \Throwable $caught ) {
			$exception = $caught;
		}

		if ( 'unavailable' === $mode ) {
			assert_test( $exception instanceof \RuntimeException, 'registration_settings_exception_type' );
			assert_test(
				UnavailablePluginHost::SETTINGS_FAILURE === $exception->getMessage(),
				'registration_settings_exception_fixed'
			);
			assert_test( UnavailablePluginHost::$settingsCalls > 0, 'registration_settings_called' );
			assert_test( 0 === UnavailablePluginHost::$contextCalls, 'unavailable_context_accessor_not_called' );
		} elseif ( 'legacy' === $mode ) {
			assert_test( $exception instanceof \LogicException, 'registration_legacy_logic_exception' );
			assert_test( 0 === LegacyPluginHost::$settingsCalls, 'legacy_settings_not_called' );
		} else {
			assert_test( $exception instanceof \LogicException, 'registration_absent_logic_exception' );
		}

		assert_test( 0 === ManifestStub::$constructorCalls, 'manifest_not_constructed' );
		assert_test( 0 === $catalog->registerCalls, 'catalog_not_registered' );
		pass_case( $mode, 'resource_registration_guard' );
	}
}

namespace {
	use IARF_Network_Tests\ConnectAdmission\FixtureState;
	use IARF_Network_Tests\ConnectAdmission\LegacyPluginHost;
	use IARF_Network_Tests\ConnectAdmission\ManifestStub;
	use IARF_Network_Tests\ConnectAdmission\RequestStub;
	use IARF_Network_Tests\ConnectAdmission\ResourceCatalogStub;
	use IARF_Network_Tests\ConnectAdmission\TestFailure;
	use IARF_Network_Tests\ConnectAdmission\UnavailablePluginHost;
	use function IARF_Network_Tests\ConnectAdmission\assert_test;
	use function IARF_Network_Tests\ConnectAdmission\run_denial_case;
	use function IARF_Network_Tests\ConnectAdmission\run_native_domain_denial_case;
	use function IARF_Network_Tests\ConnectAdmission\run_native_success_case;
	use function IARF_Network_Tests\ConnectAdmission\run_registration_case;

	$arguments = $GLOBALS['argv'] ?? null;
	if (
		! is_array( $arguments )
		|| ! array_is_list( $arguments )
		|| 2 !== count( $arguments )
		|| ! is_string( $arguments[1] )
		|| 1 !== preg_match( '/^--mode=(absent|legacy|unavailable)$/D', $arguments[1], $matches )
	) {
		fwrite( STDERR, "FAIL arguments\n" );
		exit( 2 );
	}
	$mode = $matches[1];

	try {
		$loadedClasses = [
			'WpMcpConnect\\WordPress\\Plugin',
			'WpMcpConnect\\WordPress\\ResourceCatalog',
			'IARF_MCP_Connect_Manifest',
			'WP_REST_Request',
			'IARF_MCP_Connect_Adapter',
			'IARF_MCP_Connect_Denial',
		];
		foreach ( $loadedClasses as $className ) {
			if ( class_exists( $className, false ) ) {
				throw new TestFailure( 'class_preloaded' );
			}
		}

		$loadedFunctions = [
			'is_user_logged_in',
			'rest_get_authenticated_app_password',
			'get_current_user_id',
			'wp_set_current_user',
		];
		foreach ( $loadedFunctions as $functionName ) {
			if ( function_exists( $functionName ) ) {
				throw new TestFailure( 'wordpress_function_preloaded' );
			}
		}
		if ( defined( 'ABSPATH' ) ) {
			throw new TestFailure( 'wordpress_constant_preloaded' );
		}
		define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

		if ( ! class_alias( RequestStub::class, 'WP_REST_Request', false ) ) {
			throw new TestFailure( 'request_stub_alias' );
		}
		if ( ! class_alias( ResourceCatalogStub::class, 'WpMcpConnect\\WordPress\\ResourceCatalog', false ) ) {
			throw new TestFailure( 'catalog_stub_alias' );
		}
		if ( ! class_alias( ManifestStub::class, 'IARF_MCP_Connect_Manifest', false ) ) {
			throw new TestFailure( 'manifest_stub_alias' );
		}

		if ( 'legacy' === $mode ) {
			if ( ! class_alias( LegacyPluginHost::class, 'WpMcpConnect\\WordPress\\Plugin', false ) ) {
				throw new TestFailure( 'legacy_host_alias' );
			}
			assert_test(
				! in_array( 'currentContext', get_class_methods( 'WpMcpConnect\\WordPress\\Plugin' ), true ),
				'legacy_host_surface'
			);
		} elseif ( 'unavailable' === $mode ) {
			if ( ! class_alias( UnavailablePluginHost::class, 'WpMcpConnect\\WordPress\\Plugin', false ) ) {
				throw new TestFailure( 'unavailable_host_alias' );
			}
		}

		if ( ! class_exists( 'WpMcpConnect\\WordPress\\ResourceCatalog', false ) ) {
			throw new TestFailure( 'catalog_stub_missing' );
		}
		if ( 'absent' === $mode && class_exists( 'WpMcpConnect\\WordPress\\Plugin', false ) ) {
			throw new TestFailure( 'absent_host_present' );
		}
		if ( 'absent' !== $mode && ! class_exists( 'WpMcpConnect\\WordPress\\Plugin', false ) ) {
			throw new TestFailure( 'host_alias_missing' );
		}

		if ( ! function_exists( 'is_user_logged_in' ) ) {
			function is_user_logged_in(): bool {
				++FixtureState::$loggedInCalls;
				return FixtureState::$loggedIn;
			}
		}
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			function rest_get_authenticated_app_password(): ?string {
				++FixtureState::$appPasswordCalls;
				return FixtureState::$appPasswordUuid;
			}
		}
		if ( ! function_exists( 'get_current_user_id' ) ) {
			function get_current_user_id(): int {
				++FixtureState::$currentUserCalls;
				return FixtureState::$principalId;
			}
		}
		if ( ! function_exists( 'wp_set_current_user' ) ) {
			function wp_set_current_user( int $actor ): void {
				++FixtureState::$setCurrentUserCalls;
				FixtureState::$principalId = $actor;
			}
		}

		require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/mcp/class-connect-denial.php';
		require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/mcp/class-connect-adapter.php';

		$adapter = \IARF_MCP_Connect_Adapter::instance();
		run_native_success_case( $adapter, $mode, 'native_basic', [ 'authorization' => 'Basic dXNlcjpwYXNz' ] );
		run_native_success_case( $adapter, $mode, 'native_empty_authorization', [ 'authorization' => '' ] );
		run_native_domain_denial_case( $adapter, $mode );
		run_denial_case(
			$adapter,
			$mode,
			'bearer_with_native_uuid',
			[ 'authorization' => 'Bearer token' ],
			true,
			'123e4567-e89b-12d3-a456-426614174000',
			0,
			0
		);
		run_denial_case(
			$adapter,
			$mode,
			'malformed_basic_with_native_uuid',
			[ 'authorization' => 'Basic ???' ],
			true,
			'123e4567-e89b-12d3-a456-426614174000',
			0,
			0
		);
		run_denial_case( $adapter, $mode, 'cookie_only', [ 'authorization' => '' ], true, null, 1, 1 );
		run_denial_case(
			$adapter,
			$mode,
			'anonymous_basic',
			[ 'authorization' => 'Basic dXNlcjpwYXNz' ],
			false,
			'123e4567-e89b-12d3-a456-426614174000',
			1,
			0
		);
		run_denial_case(
			$adapter,
			$mode,
			'basic_without_app_password_uuid',
			[ 'authorization' => 'Basic dXNlcjpwYXNz' ],
			true,
			null,
			1,
			1
		);
		run_denial_case(
			$adapter,
			$mode,
			'basic_with_empty_app_password_uuid',
			[ 'authorization' => 'Basic dXNlcjpwYXNz' ],
			true,
			'',
			1,
			1
		);
		run_registration_case( $adapter, $mode );

		assert_test( 10 === FixtureState::$completedCases, 'case_total' );
		fwrite( STDOUT, 'PASS mode=' . $mode . " total=10 profile=pure-backend\n" );
	} catch ( TestFailure $failure ) {
		fwrite( STDERR, 'FAIL ' . $failure->label . "\n" );
		exit( 1 );
	} catch ( \Throwable $exception ) {
		fwrite(
			STDERR,
			'FAIL unexpected class=' . get_class( $exception ) . ' source=' . basename( $exception->getFile() ) . ':' . $exception->getLine() . "\n"
		);
		exit( 1 );
	}
}
