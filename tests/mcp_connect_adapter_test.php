<?php

declare(strict_types=1);

/** Pure adapter fixture; all Connect-shaped types below are test-only doubles. */
namespace WpMcpConnect\Contracts {
	interface AuthenticatedContextV1 {
		public function actorId(): int;
	}

	final class VerifiedRequestContextV1 implements AuthenticatedContextV1 {
		/** @param list<string> $scopes */
		public function __construct(
			public int $wpUserId,
			public string $resourceUri,
			public array $scopes
		) {}

		public function actorId(): int {
			return $this->wpUserId;
		}
	}

	final class ApplicationPasswordContextV1 implements AuthenticatedContextV1 {
		public function __construct( private int $actor ) {}

		public function actorId(): int {
			return $this->actor;
		}
	}

	final class AuthorizationFailure extends \RuntimeException {
		/** @param list<string> $requiredScopes */
		public function __construct(
			public string $reason,
			public int $status,
			public array $requiredScopes = []
		) {
			parent::__construct( $reason );
		}
	}

	final class OperationDefinitionV1 {
		private \Closure $eligible;
		private ?\Closure $additionalScopes;

		/** @param list<string> $baseScopes
		 * @param list<string> $conditionalScopes
		 * @param list<string> $profiles
		 */
		public function __construct(
			public string $name,
			private array $baseScopes,
			private array $conditionalScopes,
			public array $profiles,
			callable $eligible,
			?callable $additionalScopes = null
		) {
			$this->eligible        = \Closure::fromCallable( $eligible );
			$this->additionalScopes = null === $additionalScopes ? null : \Closure::fromCallable( $additionalScopes );
		}

		public function eligibleFor( int $actor ): bool {
			return ( $this->eligible )( $actor );
		}

		/** @return list<string> */
		public function requiredScopes( int $actor, array $normalized ): array {
			$additional = null === $this->additionalScopes ? [] : ( $this->additionalScopes )( $actor, $normalized );
			return array_values( array_unique( array_merge( $this->baseScopes, $additional ), SORT_STRING ) );
		}
	}

	final class ResourceDefinitionV1 {
		public array $operations = [];
		private \Closure $admission;

		/** @param list<string> $scopes
		 * @param list<string> $initialScopes
		 * @param list<OperationDefinitionV1> $operations
		 */
		public function __construct(
			public string $id,
			public string $uri,
			public string $restRoute,
			public string $providerId,
			public array $scopes,
			public array $initialScopes,
			array $operations,
			callable $admission,
			callable $scopeEligibility
		) {
			foreach ( $operations as $operation ) {
				$this->operations[ $operation->name ] = $operation;
			}
			$this->admission = \Closure::fromCallable( $admission );
		}

		public function admits( int $actor ): bool {
			return ( $this->admission )( $actor );
		}
	}
}

namespace WpMcpConnect\Resource {
	use WpMcpConnect\Contracts\AuthorizationFailure;
	use WpMcpConnect\Contracts\ResourceDefinitionV1;
	use WpMcpConnect\Contracts\VerifiedRequestContextV1;

	final class Registry {
		/** @var array<string,ResourceDefinitionV1> */
		private array $resources = [];
		/** @var list<array{name:string,input:array,profile:string}> */
		public array $admissionCalls = [];

		public function registerResource( ResourceDefinitionV1 $resource ): void {
			$this->resources[ $resource->id ] = $resource;
		}

		public function byId( string $id ): ?ResourceDefinitionV1 {
			return $this->resources[ $id ] ?? null;
		}

		public function byRoute( string $route ): ?ResourceDefinitionV1 {
			foreach ( $this->resources as $resource ) {
				if ( $resource->restRoute === $route ) {
					return $resource;
				}
			}
			return null;
		}

		public function admitOperation( VerifiedRequestContextV1 $context, string $name, array $input, string $profile ): void {
			$this->admissionCalls[] = [ 'name' => $name, 'input' => $input, 'profile' => $profile ];
			$resource = $this->byId( 'network' );
			$operation = $resource?->operations[ $name ] ?? null;
			if ( null === $operation || ! in_array( $profile, $operation->profiles, true ) ) {
				throw new AuthorizationFailure( 'unregistered_operation', 403 );
			}
			$required = $operation->requiredScopes( $context->actorId(), $input );
			if ( [] !== array_diff( $required, $context->scopes ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only classification never reaches HTML output.
				throw new AuthorizationFailure( 'insufficient_scope', 403, $required );
			}
		}

		/** @return list<\WpMcpConnect\Contracts\OperationDefinitionV1> */
		public function discover( string $resourceId, int $actor, string $profile ): array {
			$resource = $this->byId( $resourceId );
			if ( null === $resource || ! $resource->admits( $actor ) ) {
				return [];
			}
			return array_values(
				array_filter(
					$resource->operations,
					static fn( $operation ): bool => in_array( $profile, $operation->profiles, true ) && $operation->eligibleFor( $actor )
				)
			);
		}
	}
}

namespace WpMcpConnect\WordPress {
	use WpMcpConnect\Contracts\AuthenticatedContextV1;
	use WpMcpConnect\Contracts\ApplicationPasswordContextV1;
	use WpMcpConnect\Contracts\AuthorizationFailure;
	use WpMcpConnect\Contracts\ResourceDefinitionV1;
	use WpMcpConnect\Contracts\VerifiedRequestContextV1;
	use WpMcpConnect\Resource\Registry;

	final class Configuration {
		public function __construct( public string $siteUrl ) {}

		public function resourceMetadataUrl( ResourceDefinitionV1 $resource ): string {
			return $this->siteUrl . '/wp-json/mcp-connect/v1/resources/' . $resource->id;
		}
	}

	final class ResourceCatalog {
		/** @var list<ResourceDefinitionV1> */
		public array $resources = [];

		public function register( ResourceDefinitionV1 $resource ): void {
			$this->resources[] = $resource;
		}
	}

	final class Runtime {
		public function __construct(
			public Registry $registry,
			public IdentityBridge $bridge,
			public object $settings
		) {}
	}

	final class Plugin {
		private static ?self $instance = null;
		public bool $unavailable = false;

		public function __construct( private Runtime $currentRuntime, private object $currentSettings ) {}

		public static function set_instance( ?self $instance ): void {
			self::$instance = $instance;
		}

		public static function instance(): ?self {
			return self::$instance;
		}

		public function settings(): object {
			return $this->currentSettings;
		}

		public function runtime(): Runtime {
			if ( $this->unavailable ) {
				throw new \RuntimeException( 'Synthetic provider diagnostic must never escape.' );
			}
			return $this->currentRuntime;
		}

		public function currentContext(): ?AuthenticatedContextV1 {
			return $this->currentRuntime->bridge->current();
		}
	}

	final class IdentityBridge {
		private ?AuthenticatedContextV1 $context = null;
		private \SplObjectStorage $contexts;
		public int $dispatchCount = 0;
		public ?AuthorizationFailure $nextFailure = null;

		public function __construct( private Registry $registry ) {
			$this->contexts = new \SplObjectStorage();
		}

		public function set_context( \WP_REST_Request $request, AuthenticatedContextV1 $context ): void {
			$this->contexts[ $request ] = $context;
		}

		public function current(): ?AuthenticatedContextV1 {
			return $this->context;
		}

		public function force_current_context( ?AuthenticatedContextV1 $context ): void {
			$this->context = $context;
		}

		public function run( \WP_REST_Request $request, callable $operation ): mixed {
			if ( null !== $this->nextFailure ) {
				$failure = $this->nextFailure;
				$this->nextFailure = null;
				throw $failure;
			}
			if ( ! $this->contexts->contains( $request ) ) {
				throw new AuthorizationFailure( 'credentials_required', 401 );
			}
			$context = $this->contexts[ $request ];
			if ( $context instanceof VerifiedRequestContextV1 ) {
				$resource = $this->registry->byRoute( $request->get_route() );
				if ( null === $resource || $context->resourceUri !== $resource->uri ) {
					throw new AuthorizationFailure( 'resource_binding_mismatch', 401 );
				}
				if ( ! $resource->admits( $context->actorId() ) ) {
					throw new AuthorizationFailure( 'resource_account_denied', 403 );
				}
			}

			$priorContext = $this->context;
			$priorUser    = \get_current_user_id();
			$this->context = $context;
			\wp_set_current_user( $context->actorId() );
			try {
				return $operation( $context );
			} finally {
				$this->context = $priorContext;
				\wp_set_current_user( $priorUser );
			}
		}

		public function dispatchNative( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
			++$this->dispatchCount;
			return \rest_do_request( $request );
		}
	}

	final class Challenge {
		public static function forFailure( Configuration $configuration, ResourceDefinitionV1 $resource, AuthorizationFailure $failure ): ?string {
			if ( 503 === $failure->status ) {
				return null;
			}
			$challenge = 'Bearer resource_metadata="' . $configuration->resourceMetadataUrl( $resource ) . '"';
			if ( 401 === $failure->status ) {
				return 'credentials_required' === $failure->reason
					? $challenge . ', scope="network.read"'
					: $challenge . ', error="invalid_token"';
			}
			if ( 'insufficient_scope' === $failure->reason ) {
				return $challenge . ', error="insufficient_scope", scope="' . implode( ' ', $failure->requiredScopes ) . '"';
			}
			return $challenge;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/mcp/class-connect-manifest.php';
	require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/mcp/class-connect-denial.php';
	require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/mcp/class-connect-adapter.php';

	final class WP_User {
		/** @param array<string,bool> $capabilities */
		public function __construct( public int $ID, public array $capabilities ) {}
	}

	final class WP_REST_Request {
		/** @param array<string,string> $headers */
		public function __construct( private string $route, private array $headers = [] ) {}

		public function get_route(): string {
			return $this->route;
		}

		public function get_header( string $name ): ?string {
			foreach ( $this->headers as $key => $value ) {
				if ( 0 === strcasecmp( $key, $name ) ) {
					return $value;
				}
			}
			return null;
		}

		public function set_header( string $name, string $value ): void {
			$this->headers[ $name ] = $value;
		}
	}

	final class WP_REST_Response {
		/** @param array<string,mixed> $data
		 * @param array<string,string> $headers
		 */
		public function __construct( private mixed $data = null, private int $status = 200, private array $headers = [] ) {}

		public function get_status(): int {
			return $this->status;
		}

		public function set_status( int $status ): void {
			$this->status = $status;
		}

		public function get_data(): mixed {
			return $this->data;
		}

		public function set_data( mixed $data ): void {
			$this->data = $data;
		}

		public function get_headers(): array {
			return $this->headers;
		}

		public function set_headers( array $headers ): void {
			$this->headers = $headers;
		}

		public function header( string $name, string $value ): void {
			foreach ( array_keys( $this->headers ) as $key ) {
				if ( 0 === strcasecmp( $key, $name ) ) {
					unset( $this->headers[ $key ] );
				}
			}
			$this->headers[ $name ] = $value;
		}
	}

	final class WP_Error {
		public function __construct( private string $code, private string $message, private array $data = [] ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): array {
			return $this->data;
		}
	}

	$GLOBALS['connect_adapter_actions'] = [];
	$GLOBALS['connect_adapter_users'] = [];
	$GLOBALS['connect_adapter_approval'] = [];
	$GLOBALS['connect_adapter_super_admins'] = [];
	$GLOBALS['connect_adapter_user_id'] = 0;
	$GLOBALS['connect_adapter_app_password_uuid'] = null;
	$GLOBALS['connect_adapter_native_result'] = null;
	$GLOBALS['connect_adapter_native_calls'] = 0;

	function add_action( string $hook, callable $callback ): void {
		$GLOBALS['connect_adapter_actions'][ $hook ][] = $callback;
	}

	function get_user_by( string $field, int $actor ): WP_User|false {
		return 'id' === $field ? ( $GLOBALS['connect_adapter_users'][ $actor ] ?? false ) : false;
	}

	function user_can( int|WP_User $user, string $capability ): bool {
		$actor = $user instanceof WP_User ? $user->ID : $user;
		return ! empty( $GLOBALS['connect_adapter_users'][ $actor ]->capabilities[ $capability ] );
	}

	function is_super_admin( int $actor ): bool {
		return in_array( $actor, $GLOBALS['connect_adapter_super_admins'], true );
	}

	function iarf_user_approval_status( int $actor ): string {
		return $GLOBALS['connect_adapter_approval'][ $actor ] ?? 'pending';
	}

	function get_current_user_id(): int {
		return (int) $GLOBALS['connect_adapter_user_id'];
	}

	function wp_set_current_user( int $actor ): void {
		$GLOBALS['connect_adapter_user_id'] = $actor;
	}

	function is_user_logged_in(): bool {
		return get_current_user_id() > 0;
	}

	function rest_get_authenticated_app_password(): ?string {
		return $GLOBALS['connect_adapter_app_password_uuid'];
	}

	function rest_do_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		++$GLOBALS['connect_adapter_native_calls'];
		return $GLOBALS['connect_adapter_native_result'];
	}

	function adapter_assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only assertion text never reaches HTML output.
			throw new RuntimeException( $message );
		}
	}

	function adapter_expect_denial( callable $operation, int $status ): IARF_MCP_Connect_Denial {
		try {
			$operation();
		} catch ( IARF_MCP_Connect_Denial $denial ) {
			adapter_assert( $status === $denial->status, 'Unexpected denial status.' );
			adapter_assert( IARF_MCP_Connect_Denial::SAFE_MESSAGE === $denial->getMessage(), 'Denial exposed a non-fixed message.' );
			return $denial;
		}
		throw new RuntimeException( 'Expected a safe Connect denial.' );
	}

	function adapter_context( int $actor, string $resourceUri, array $scopes ): \WpMcpConnect\Contracts\VerifiedRequestContextV1 {
		return new \WpMcpConnect\Contracts\VerifiedRequestContextV1( $actor, $resourceUri, $scopes );
	}

	$users = [
		10 => new WP_User( 10, [ 'read' => true ] ),
		11 => new WP_User( 11, [ 'read' => true, 'manage_options' => true ] ),
		12 => new WP_User( 12, [ 'read' => true, 'manage_options' => true ] ),
		13 => new WP_User( 13, [ 'edit_posts' => true ] ),
		14 => new WP_User( 14, [ 'read' => true ] ),
	];
	$GLOBALS['connect_adapter_users'] = $users;
	$GLOBALS['connect_adapter_approval'] = [ 10 => 'approved', 11 => 'approved', 12 => 'pending', 13 => 'approved', 14 => 'approved' ];
	$GLOBALS['connect_adapter_super_admins'] = [ 14 ];

	$adapter = IARF_MCP_Connect_Adapter::instance();
	$adapter->register();
	$adapter->register();
	adapter_assert( 1 === count( $GLOBALS['connect_adapter_actions']['wp_mcp_connect_resources'] ?? [] ), 'Resource hook was registered more than once.' );

	$configuration = new \WpMcpConnect\WordPress\Configuration( 'https://network.example' );
	$settings      = (object) [ 'configuration' => $configuration ];
	$registry      = new \WpMcpConnect\Resource\Registry();
	$bridge        = new \WpMcpConnect\WordPress\IdentityBridge( $registry );
	$runtime       = new \WpMcpConnect\WordPress\Runtime( $registry, $bridge, $settings );
	\WpMcpConnect\WordPress\Plugin::set_instance( new \WpMcpConnect\WordPress\Plugin( $runtime, $settings ) );

	$catalog = new \WpMcpConnect\WordPress\ResourceCatalog();
	$adapter->register_resource( $catalog );
	adapter_assert( 1 === count( $catalog->resources ), 'Network resource was not registered exactly once.' );
	$resource = $catalog->resources[0];
	$registry->registerResource( $resource );
	$manifest = new IARF_MCP_Connect_Manifest();
	adapter_assert( 'network' === $resource->id && 'local' === $resource->providerId, 'Resource identity or provider changed.' );
	adapter_assert( 'https://network.example/wp-json/iarf-mcp/v1/mcp' === $resource->uri, 'Resource URI was not derived from configured site URL.' );
	adapter_assert( '/iarf-mcp/v1/mcp' === $resource->restRoute, 'Resource REST route changed.' );
	adapter_assert( [ 'network.read' ] === $resource->initialScopes, 'Initial scope must remain read only.' );
	adapter_assert( $manifest->scopes() === $resource->scopes, 'Resource scope vocabulary differs from the manifest.' );
	adapter_assert( array_keys( $manifest->operations() ) === array_keys( $resource->operations ), 'Registered operation IDs differ from the manifest.' );

	adapter_assert( IARF_MCP_Connect_Adapter::account_eligible( 10 ), 'Approved reader was not eligible.' );
	adapter_assert( ! IARF_MCP_Connect_Adapter::account_eligible( 12 ), 'Pending administrator bypassed explicit approval.' );
	adapter_assert( IARF_MCP_Connect_Adapter::account_eligible( 13 ), 'Approved customized account without dashboard read was ineligible.' );
	adapter_assert( ! IARF_MCP_Connect_Adapter::account_eligible( 99 ), 'Missing WordPress account was eligible.' );
	adapter_assert( IARF_MCP_Connect_Adapter::is_admin( 11 ), 'manage_options administrator was not recognized.' );
	adapter_assert( IARF_MCP_Connect_Adapter::is_admin( 14 ), 'WordPress super administrator was not recognized.' );
	adapter_assert( ! IARF_MCP_Connect_Adapter::is_admin( 10 ), 'Ordinary reader was treated as an administrator.' );

	// Native Application Password compatibility stays separate from OAuth scope checks.
	$basicRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Basic dXNlcjpwYXNz' ] );
	$bridge->set_context( $basicRequest, new \WpMcpConnect\Contracts\ApplicationPasswordContextV1( 10 ) );
\wp_set_current_user( 99 );
$GLOBALS['connect_adapter_app_password_uuid'] = 'native-uuid';
	$nativeError = new WP_Error( 'native_domain_error', 'Native REST error.' );
	$GLOBALS['connect_adapter_native_result'] = $nativeError;
	$nativeResult = $adapter->run(
		$basicRequest,
		static function () use ( $adapter, $basicRequest ): mixed {
			adapter_assert( ! $adapter->is_oauth(), 'Application Password entered OAuth mode.' );
			$before = count( \WpMcpConnect\WordPress\Plugin::instance()->runtime()->registry->admissionCalls );
			$adapter->admit( 'network.lms_courses.create', [ 'method' => 'POST' ] );
			adapter_assert( $before === count( \WpMcpConnect\WordPress\Plugin::instance()->runtime()->registry->admissionCalls ), 'Native Basic unexpectedly required an OAuth scope.' );
			adapter_assert( ! $adapter->authorize_admin_command(), 'Native Basic received the OAuth command proof.' );
			return $adapter->dispatch_native( $basicRequest );
		}
	);
	adapter_assert( $nativeError === $nativeResult, 'Native REST error was rewritten.' );
	adapter_assert( 1 === $bridge->dispatchCount, 'Active native boundary did not use IdentityBridge::dispatchNative.' );
	adapter_assert( 99 === \get_current_user_id() && ! $adapter->is_oauth(), 'Identity or adapter context was not restored after Basic.' );

	// An unavailable companion preserves only an authenticated Application Password path.
	$plugin = \WpMcpConnect\WordPress\Plugin::instance();
	$plugin->unavailable = true;
$fallback = $adapter->run( new WP_REST_Request( '/iarf-mcp/v1/mcp' ), static fn(): string => 'native-fallback' );
	adapter_assert( 'native-fallback' === $fallback, 'Authenticated empty-header Application Password fallback failed.' );
	adapter_expect_denial(
		static fn() => $adapter->run( new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer expired' ] ), static fn(): string => 'unexpected' ),
		503
	);
	$plugin->unavailable = false;
$GLOBALS['connect_adapter_app_password_uuid'] = null;

	// A verified ordinary account can discover a permitted write for step-up while holding read only.
	$outerRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer ordinary-token' ] );
	$outerContext = adapter_context( 10, $resource->uri, [ 'network.read' ] );
	$bridge->set_context( $outerRequest, $outerContext );
	\wp_set_current_user( 99 );
	$ordinaryReturn = $adapter->run(
		$outerRequest,
		function () use ( $adapter, $outerRequest, $resource, $registry, $plugin ): string {
			adapter_assert( $adapter->is_oauth(), 'Verified Bearer context was not detected.' );
			adapter_assert( 10 === \get_current_user_id(), 'Bridge did not install the verified actor for native checks.' );
			$GLOBALS['connect_adapter_app_password_uuid'] = 'native-uuid';
			$plugin->unavailable = true;
			$nestedFallbackInvoked = false;
			adapter_expect_denial(
				static fn() => $adapter->run(
					new WP_REST_Request( '/iarf-mcp/v1/mcp' ),
					static function () use ( &$nestedFallbackInvoked ): string {
						$nestedFallbackInvoked = true;
						return 'unexpected-fallback';
					}
				),
				503
			);
			adapter_assert( ! $nestedFallbackInvoked, 'Unavailable nested runtime downgraded an active OAuth boundary to native Application Password.' );
			$plugin->unavailable = false;
			$GLOBALS['connect_adapter_app_password_uuid'] = null;

			$visible = $adapter->discover();
			adapter_assert( is_array( $visible ) && in_array( 'network.lms_courses.create', $visible, true ), 'Eligible write operation disappeared before scope step-up.' );
			adapter_assert( ! in_array( 'network.lms_global_authors.list', $visible, true ), 'Admin operation was discovered to an ordinary account.' );
			$adapter->admit( 'network.lms_courses.list', [ 'method' => 'GET' ] );
			$beforeMethodDrift = count( $registry->admissionCalls );
			$methodDrift = adapter_expect_denial(
				static fn() => $adapter->admit( 'network.lms_courses.list', [ 'method' => 'POST' ] ),
				503
			);
			adapter_assert( $beforeMethodDrift === count( $registry->admissionCalls ), 'A read-only operation with a changed native method reached scope admission.' );
			adapter_assert( null === $methodDrift->challenge, 'A changed native method produced an authentication challenge.' );

			$denial = adapter_expect_denial(
				static fn() => $adapter->admit( 'network.lms_courses.create', [ 'method' => 'POST' ] ),
				403
			);
			adapter_assert( str_contains( (string) $denial->challenge, 'scope="network.read network.write"' ), 'Write step-up challenge did not contain the exact missing scope.' );
			// The lean translation run tool keeps the same pre-call step-up ceiling.
			$runDenial = adapter_expect_denial(
				static fn() => $adapter->admit( 'network.translation_runs.submit', [ 'method' => 'POST' ] ),
				403
			);
			adapter_assert( str_contains( (string) $runDenial->challenge, 'network.publish' ), 'Translation run submit did not request its publication ceiling before the call.' );
			$runToolError = $adapter->tool_error( $runDenial );
			adapter_assert( true === $runToolError['isError'] && [ $runDenial->challenge ] === $runToolError['_meta']['mcp/www_authenticate'], 'Translation run step-up lost its canonical challenge.' );
			$toolError = $adapter->tool_error( $denial );
			adapter_assert( true === $toolError['isError'] && $toolError['content'][0]['text'] === IARF_MCP_Connect_Denial::SAFE_MESSAGE, 'Tool denial did not use its fixed safe message.' );
			adapter_assert( [ $denial->challenge ] === $toolError['_meta']['mcp/www_authenticate'], 'Tool result omitted the canonical challenge.' );
			$permissionError = $adapter->permission_error( $denial );
			adapter_assert( IARF_MCP_Connect_Denial::ERROR_CODE === $permissionError->get_error_code(), 'Permission error code changed.' );
			adapter_assert( [ 'status' => 403, 'headers' => [ 'WWW-Authenticate' => $denial->challenge ] ] === $permissionError->get_error_data(), 'Permission error lost its challenge.' );

			$before = count( $registry->admissionCalls );
			$adminDenial = adapter_expect_denial(
				static fn() => $adapter->admit( 'network.lms_global_authors.list', [ 'method' => 'GET' ] ),
				403
			);
			adapter_assert( $before === count( $registry->admissionCalls ), 'Ineligible actor reached scope admission.' );
			adapter_assert( ! str_contains( (string) $adminDenial->challenge, 'scope=' ), 'Ineligible actor received an administrator escalation challenge.' );
			return 'ordinary';
		}
	);
	adapter_assert( 'ordinary' === $ordinaryReturn && 99 === \get_current_user_id() && ! $adapter->is_oauth(), 'OAuth boundary did not restore the prior principal and context.' );

	$scopedResponse = $adapter->response( $outerRequest, new WP_REST_Response( [ 'ok' => true ], 200 ) );
	adapter_assert( 403 === $scopedResponse->get_status(), 'Remembered scope denial did not restore the HTTP status.' );
	adapter_assert( isset( $scopedResponse->get_headers()['WWW-Authenticate'] ), 'Remembered scope denial lost the Bearer challenge.' );

	// Reentry clears a previous request-local failure and nested boundaries restore their parent.
	$outerContextWithWrite = adapter_context( 10, $resource->uri, [ 'network.read', 'network.write' ] );
	$bridge->set_context( $outerRequest, $outerContextWithWrite );
	$innerRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer admin-token' ] );
	$innerContext = adapter_context( 11, $resource->uri, [ 'network.read' ] );
	$bridge->set_context( $innerRequest, $innerContext );
	$adapter->run(
		$outerRequest,
		function () use ( $adapter, $outerRequest, $innerRequest, $innerContext, $resource ): void {
			adapter_assert( $adapter->is_oauth() && 10 === \get_current_user_id(), 'Outer verified boundary was not active.' );
			$adapter->run(
				$innerRequest,
				function () use ( $adapter, $innerContext, $resource ): void {
					adapter_assert( $adapter->is_oauth() && 11 === \get_current_user_id(), 'Nested boundary did not bind its own actor.' );
					$visible = $adapter->discover();
					adapter_assert( is_array( $visible ) && in_array( 'network.lms_global_authors.list', $visible, true ), 'Eligible administrator could not discover a step-up operation.' );
					$denial = adapter_expect_denial( fn() => $adapter->authorize_admin_command(), 403 );
					adapter_assert( str_contains( (string) $denial->challenge, 'network.admin network.read network.write' ), 'Fixed settings command did not request its exact scope union.' );
				}
			);
			adapter_assert( $adapter->is_oauth() && 10 === \get_current_user_id(), 'Nested boundary did not restore the parent request context.' );
			$adapter->admit( 'network.lms_courses.create', [ 'method' => 'POST' ] );
		}
	);
	$adminCommandRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer full-admin-token' ] );
	$bridge->set_context( $adminCommandRequest, adapter_context( 11, $resource->uri, [ 'network.admin', 'network.read', 'network.write' ] ) );
	$commandAllowed = $adapter->run( $adminCommandRequest, static fn() => $adapter->authorize_admin_command() );
	adapter_assert( true === $commandAllowed, 'Fixed settings command was not admitted with its exact scope union.' );
	$adminDeniedRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer ordinary-token' ] );
	$bridge->set_context( $adminDeniedRequest, adapter_context( 10, $resource->uri, [ 'network.read' ] ) );
	$adminDenied = $adapter->run(
		$adminDeniedRequest,
		static fn() => adapter_expect_denial( static fn() => $adapter->authorize_admin_command(), 403 )
	);
	adapter_assert( ! str_contains( (string) $adminDenied->challenge, 'scope=' ), 'Ordinary account received a settings administrator challenge.' );

	// Actor disagreement and post-verification approval loss fail before Registry admission.
	$mismatchRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer mismatch-token' ] );
	$bridge->set_context( $mismatchRequest, adapter_context( 10, $resource->uri, [ 'network.read' ] ) );
	$mismatchNativeRequest = new WP_REST_Request( '/iarf/v1/lms/courses' );
	$adapter->run(
		$mismatchRequest,
		static function () use ( $adapter, $mismatchNativeRequest, $registry, $bridge ): void {
			adapter_assert( $adapter->is_oauth(), 'Ambient actor drift incorrectly hid the verified OAuth identity.' );
			\wp_set_current_user( 11 );
			$admissions = count( $registry->admissionCalls );
			$admitDenial = adapter_expect_denial( static fn() => $adapter->admit( 'network.lms_courses.list', [ 'method' => 'GET' ] ), 401 );
			adapter_assert( $admissions === count( $registry->admissionCalls ), 'Ambient actor drift reached scope admission.' );
			adapter_assert( str_starts_with( (string) $admitDenial->challenge, 'Bearer resource_metadata=' ), 'Ambient actor denial lost its canonical challenge.' );
			$rawCalls = $GLOBALS['connect_adapter_native_calls'];
			$bridgeCalls = $bridge->dispatchCount;
			$dispatchDenial = adapter_expect_denial( static fn() => $adapter->dispatch_native( $mismatchNativeRequest ), 401 );
			adapter_assert( str_starts_with( (string) $dispatchDenial->challenge, 'Bearer resource_metadata=' ), 'Ambient actor dispatch denial lost its canonical challenge.' );
			adapter_assert( $rawCalls === $GLOBALS['connect_adapter_native_calls'] && $bridgeCalls === $bridge->dispatchCount, 'Ambient actor drift dispatched native REST.' );
		}
	);

	// The adapter retains OAuth classification when IdentityBridge's current identity drifts.
	$bridgeDriftRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer bridge-drift-token' ] );
	$bridgeDriftContext = adapter_context( 10, $resource->uri, [ 'network.read' ] );
	$bridge->set_context( $bridgeDriftRequest, $bridgeDriftContext );
	$bridgeDriftNativeRequest = new WP_REST_Request( '/iarf/v1/lms/courses' );
	$adapter->run(
		$bridgeDriftRequest,
		static function () use ( $adapter, $bridge, $bridgeDriftContext, $bridgeDriftNativeRequest, $registry ): void {
			adapter_assert( $adapter->is_oauth(), 'Verified OAuth identity disappeared before bridge-current validation.' );
			$bridge->force_current_context( adapter_context( 10, $bridgeDriftContext->resourceUri, [ 'network.read' ] ) );
			$admissions = count( $registry->admissionCalls );
			$admitDenial = adapter_expect_denial( static fn() => $adapter->admit( 'network.lms_courses.list', [ 'method' => 'GET' ] ), 401 );
			adapter_assert( $admissions === count( $registry->admissionCalls ), 'Bridge-current drift reached scope admission.' );
			adapter_assert( str_starts_with( (string) $admitDenial->challenge, 'Bearer resource_metadata=' ), 'Bridge-current denial lost its canonical challenge.' );
			$rawCalls = $GLOBALS['connect_adapter_native_calls'];
			$bridgeCalls = $bridge->dispatchCount;
			$dispatchDenial = adapter_expect_denial( static fn() => $adapter->dispatch_native( $bridgeDriftNativeRequest ), 401 );
			adapter_assert( str_starts_with( (string) $dispatchDenial->challenge, 'Bearer resource_metadata=' ), 'Bridge-current dispatch denial lost its canonical challenge.' );
			adapter_assert( $rawCalls === $GLOBALS['connect_adapter_native_calls'] && $bridgeCalls === $bridge->dispatchCount, 'Bridge-current drift dispatched native REST.' );
		}
	);

	// A changed verified resource URI remains OAuth-classified and cannot fall through to native REST.
	$resourceDriftRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer resource-drift-token' ] );
	$resourceDriftContext = adapter_context( 10, $resource->uri, [ 'network.read' ] );
	$bridge->set_context( $resourceDriftRequest, $resourceDriftContext );
	$resourceDriftNativeRequest = new WP_REST_Request( '/iarf/v1/lms/courses' );
	$adapter->run(
		$resourceDriftRequest,
		static function () use ( $adapter, $bridge, $resourceDriftContext, $resourceDriftNativeRequest, $registry ): void {
			adapter_assert( $adapter->is_oauth(), 'Verified OAuth identity disappeared before resource validation.' );
			$resourceDriftContext->resourceUri = 'https://other.example/wp-json/iarf-mcp/v1/mcp';
			$admissions = count( $registry->admissionCalls );
			$admitDenial = adapter_expect_denial( static fn() => $adapter->admit( 'network.lms_courses.list', [ 'method' => 'GET' ] ), 401 );
			adapter_assert( $admissions === count( $registry->admissionCalls ), 'Resource binding drift reached scope admission.' );
			adapter_assert( str_starts_with( (string) $admitDenial->challenge, 'Bearer resource_metadata=' ), 'Resource binding denial lost its canonical challenge.' );
			$rawCalls = $GLOBALS['connect_adapter_native_calls'];
			$bridgeCalls = $bridge->dispatchCount;
			$dispatchDenial = adapter_expect_denial( static fn() => $adapter->dispatch_native( $resourceDriftNativeRequest ), 401 );
			adapter_assert( str_starts_with( (string) $dispatchDenial->challenge, 'Bearer resource_metadata=' ), 'Resource binding dispatch denial lost its canonical challenge.' );
			adapter_assert( $rawCalls === $GLOBALS['connect_adapter_native_calls'] && $bridgeCalls === $bridge->dispatchCount, 'Resource binding drift dispatched native REST.' );
		}
	);
	$lossRequest = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer approval-loss-token' ] );
	$bridge->set_context( $lossRequest, adapter_context( 10, $resource->uri, [ 'network.read' ] ) );
	$adapter->run(
		$lossRequest,
		static function () use ( $adapter ): void {
			$GLOBALS['connect_adapter_approval'][10] = 'suspended';
			adapter_expect_denial( static fn() => $adapter->admit( 'network.lms_courses.list', [ 'method' => 'GET' ] ), 403 );
			$GLOBALS['connect_adapter_approval'][10] = 'approved';
		}
	);

	// A response filter repairs a policy-time 401 and never replaces native Basic challenges.
	$policyBearer = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer revoked-token' ] );
	$policyResponse = $adapter->response( $policyBearer, new WP_REST_Response( [ 'code' => 'rest_forbidden' ], 401, [ 'WWW-Authenticate' => 'Basic realm="native"' ] ) );
	$policyChallenge = $policyResponse->get_headers()['WWW-Authenticate'] ?? '';
	adapter_assert( 401 === $policyResponse->get_status() && str_starts_with( $policyChallenge, 'Bearer resource_metadata=' ), 'Policy-time Bearer 401 did not receive a canonical challenge.' );
	adapter_assert( ! str_contains( $policyChallenge, 'Basic' ), 'A stale Basic challenge overwrote the Bearer challenge.' );
	$emptyAuthorization = new WP_REST_Request( '/iarf-mcp/v1/mcp' );
	$emptyResponse = $adapter->response( $emptyAuthorization, new WP_REST_Response( [ 'code' => 'rest_forbidden' ], 401 ) );
	adapter_assert( str_contains( $emptyResponse->get_headers()['WWW-Authenticate'] ?? '', 'scope="network.read"' ), 'Empty-header policy 401 omitted initial discovery scope.' );
	$basic401 = new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Basic dXNlcjpwYXNz' ] );
	$basic401Response = $adapter->response( $basic401, new WP_REST_Response( [ 'code' => 'rest_forbidden' ], 401, [ 'WWW-Authenticate' => 'Basic realm="native"' ] ) );
	adapter_assert( 'Basic realm="native"' === $basic401Response->get_headers()['WWW-Authenticate'], 'Native Basic challenge was modified.' );
	$native403 = $adapter->response( new WP_REST_Request( '/iarf-mcp/v1/mcp', [ 'authorization' => 'Bearer token' ] ), new WP_REST_Response( [ 'code' => 'rest_forbidden' ], 403 ) );
	adapter_assert( 403 === $native403->get_status() && [] === $native403->get_headers(), 'Native 403 was turned into a scope challenge.' );

	$plugin->unavailable = true;
	$unavailableResponse = $adapter->response(
		$policyBearer,
		new WP_REST_Response( [ 'code' => 'rest_forbidden' ], 401, [ 'WWW-Authenticate' => 'Basic realm="stale"' ] )
	);
	adapter_assert( 503 === $unavailableResponse->get_status(), 'Unavailable companion did not fail closed with 503.' );
	adapter_assert( ! isset( $unavailableResponse->get_headers()['WWW-Authenticate'] ), 'Unavailable companion leaked a stale challenge.' );
	adapter_assert( IARF_MCP_Connect_Denial::SAFE_MESSAGE === $unavailableResponse->get_data()['message'], 'Unavailable companion exposed provider diagnostics.' );
	$plugin->unavailable = false;

	// Without an active bridge boundary native REST dispatch remains unchanged.
	$GLOBALS['connect_adapter_native_result'] = $nativeError;
	$beforeNative = $GLOBALS['connect_adapter_native_calls'];
	adapter_assert( $nativeError === $adapter->dispatch_native( new WP_REST_Request( '/iarf/v1/lms/courses' ) ), 'Native REST fallback rewrote its result.' );
	adapter_assert( $beforeNative + 1 === $GLOBALS['connect_adapter_native_calls'], 'Native REST fallback did not dispatch.' );

	echo "mcp_connect_adapter_test: all assertions passed\n";
}
