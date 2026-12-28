<?php
/**
 * Optional OAuth boundary for Network's native MCP endpoint.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Bridges verified Connect identities into the existing Network policy kernel. */
final class IARF_MCP_Connect_Adapter {
	private const RESOURCE_ID    = 'network';
	private const RESOURCE_ROUTE = '/iarf-mcp/v1/mcp';
	private const PROFILE        = 'default';

	private static ?self $instance = null;
	private bool $registered      = false;
	/** @var \WeakMap<\WP_REST_Request,IARF_MCP_Connect_Denial> */
	private \WeakMap $failures;
	private ?\WP_REST_Request $request = null;
	private ?\WpMcpConnect\WordPress\Runtime $runtime = null;
	private ?\WpMcpConnect\Contracts\AuthenticatedContextV1 $context = null;

	private function __construct() {
		$this->failures = new \WeakMap();
	}

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/** Add the optional resource hook once, before Connect collects resources. */
	public function register(): void {
		if ( $this->registered || ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( 'wp_mcp_connect_resources', [ $this, 'register_resource' ] );
		$this->registered = true;
	}

	/** Register Network's exact native MCP resource and reviewed operation map. */
	public function register_resource( \WpMcpConnect\WordPress\ResourceCatalog $catalog ): void {
		$plugin = class_exists( '\WpMcpConnect\WordPress\Plugin' )
			? \WpMcpConnect\WordPress\Plugin::instance()
			: null;
		if ( ! $plugin instanceof \WpMcpConnect\WordPress\Plugin
			|| ! in_array( 'currentContext', get_class_methods( $plugin ), true )
			|| ! class_exists( 'IARF_MCP_Connect_Manifest' )
		) {
			throw new LogicException( 'MCP Connect resource registration is unavailable.' );
		}

		$configuration = $plugin->settings()->configuration;
		$manifest      = new IARF_MCP_Connect_Manifest();
		$operations    = [];
		foreach ( $manifest->operations() as $name => $definition ) {
			$base        = $definition['base_scopes'];
			$conditional = $definition['conditional_scopes'];
			$admin       = $definition['admin'];
			$additional  = [] === $conditional
				? null
				: static function ( int $actor, array $normalized ) use ( $manifest, $name, $base ): array {
					return array_values( array_diff( $manifest->required_scopes( $name, $normalized ), $base ) );
				};

			$operations[] = new \WpMcpConnect\Contracts\OperationDefinitionV1(
				$name,
				$base,
				$conditional,
				$definition['profiles'],
				static fn( int $actor ): bool => self::account_eligible( $actor )
					&& ( ! $admin || self::is_admin( $actor ) ),
				$additional
			);
		}

		$catalog->register(
			new \WpMcpConnect\Contracts\ResourceDefinitionV1(
				self::RESOURCE_ID,
				rtrim( (string) $configuration->siteUrl, '/' ) . '/wp-json' . self::RESOURCE_ROUTE,
				self::RESOURCE_ROUTE,
				'local',
				$manifest->scopes(),
				$manifest->initial_scopes(),
				$operations,
			static fn( int $actor ): bool => self::account_eligible( $actor ),
			static fn( int $actor, string $scope ): bool => self::account_eligible( $actor )
				&& ( 'network.admin' !== $scope || self::is_admin( $actor ) )
			)
		);
	}

	/** Enter independently for the permission callback and the request handler. */
	public function run( \WP_REST_Request $request, callable $operation ): mixed {
		unset( $this->failures[ $request ] );

		$companion_present = self::companion_present();
		$runtime           = null;
		if ( $companion_present ) {
			try {
				$plugin  = \WpMcpConnect\WordPress\Plugin::instance();
				$runtime = $plugin instanceof \WpMcpConnect\WordPress\Plugin ? $plugin->runtime() : null;
			} catch ( Throwable ) {
				$runtime = null;
			}
		}

		if ( null === $runtime ) {
			if ( null !== $this->request || null !== $this->runtime || null !== $this->context ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
				throw $this->remember( $request, new IARF_MCP_Connect_Denial( $companion_present ? 503 : 401 ) );
			}
			if ( self::native_application_password_allowed( $request ) ) {
				return $operation();
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, new IARF_MCP_Connect_Denial( $companion_present ? 503 : 401 ) );
		}

		try {
			return $runtime->bridge->run(
				$request,
				function ( \WpMcpConnect\Contracts\AuthenticatedContextV1 $context ) use ( $request, $operation, $runtime ): mixed {
					$prior_request = $this->request;
					$prior_runtime = $this->runtime;
					$prior_context = $this->context;
					try {
						$this->request = $request;
						$this->runtime = $runtime;
						$this->context = $context;
						return $operation();
					} finally {
						$this->request = $prior_request;
						$this->runtime = $prior_runtime;
						$this->context = $prior_context;
					}
				}
			);
		} catch ( \WpMcpConnect\Contracts\AuthorizationFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, $this->classify( $runtime, $request, $failure ) );
		}
	}

	/** Admit a resolved native selector before any native or replay side effect. */
	public function admit( string $name, array $normalized ): void {
		$context = $this->context;
		if ( ! $context instanceof \WpMcpConnect\Contracts\VerifiedRequestContextV1 ) {
			return;
		}

		$request = $this->request;
		$runtime = $this->runtime;
		if ( null === $request ) {
			throw new IARF_MCP_Connect_Denial( 503 );
		}
		if ( null === $runtime ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, new IARF_MCP_Connect_Denial( 503 ) );
		}
		try {
			$this->assert_current_boundary();

			$actor = $context->actorId();
			if ( ! self::account_eligible( $actor ) ) {
				throw new \WpMcpConnect\Contracts\AuthorizationFailure( 'resource_account_denied', 403 );
			}

			$manifest   = new IARF_MCP_Connect_Manifest();
			$definition = $manifest->operations()[ $name ] ?? null;
			if ( null === $definition ) {
				throw new \WpMcpConnect\Contracts\AuthorizationFailure( 'unregistered_operation', 403 );
			}
			if ( $definition['admin'] && ! self::is_admin( $actor ) ) {
				throw new \WpMcpConnect\Contracts\AuthorizationFailure( 'operation_account_denied', 403 );
			}
			// Base-only operations still validate their normalized native method.
			$manifest->required_scopes( $name, $normalized );

			$runtime->registry->admitOperation( $context, $name, $normalized, self::PROFILE );
		} catch ( \WpMcpConnect\Contracts\AuthorizationFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, $this->classify( $runtime, $request, $failure ) );
		} catch ( Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, new IARF_MCP_Connect_Denial( 503 ) );
		}
	}

	/** Return eligible IDs without filtering on the token's current scopes. */
	public function discover(): ?array {
		$context = $this->context;
		if ( ! $context instanceof \WpMcpConnect\Contracts\VerifiedRequestContextV1 ) {
			return null;
		}

		$request = $this->request;
		$runtime = $this->runtime;
		if ( null === $request ) {
			throw new IARF_MCP_Connect_Denial( 503 );
		}
		if ( null === $runtime ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, new IARF_MCP_Connect_Denial( 503 ) );
		}
		try {
			$this->assert_current_boundary();
			if ( ! self::account_eligible( $context->actorId() ) ) {
				return [];
			}

			$operations = $runtime->registry->discover( self::RESOURCE_ID, $context->actorId(), self::PROFILE );
			return array_map(
				static fn( \WpMcpConnect\Contracts\OperationDefinitionV1 $operation ): string => $operation->name,
				$operations
			);
		} catch ( \WpMcpConnect\Contracts\AuthorizationFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, $this->classify( $runtime, $request, $failure ) );
		} catch ( Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, new IARF_MCP_Connect_Denial( 503 ) );
		}
	}

	/** Whether this callback carries a verified OAuth identity; admission checks the boundary. */
	public function is_oauth(): bool {
		return $this->context instanceof \WpMcpConnect\Contracts\VerifiedRequestContextV1;
	}

	/** Return the admitted Network resource identity for a durable translation run. */
	public function translation_resource_key(): string {
		if ( null === $this->request && null === $this->runtime && null === $this->context ) {
			return rest_url( ltrim( self::RESOURCE_ROUTE, '/' ) );
		}

		try {
			$this->assert_current_boundary();
			$runtime = $this->runtime;
			if ( null === $runtime ) {
				throw new RuntimeException( 'MCP Connect is unavailable.' );
			}
			$resource = $runtime->registry->byId( self::RESOURCE_ID );
			if ( ! $resource instanceof \WpMcpConnect\Contracts\ResourceDefinitionV1 ) {
				throw new RuntimeException( 'MCP Connect resource is unavailable.' );
			}
			return $resource->uri;
		} catch ( \WpMcpConnect\Contracts\AuthorizationFailure $failure ) {
			if ( null !== $this->request && null !== $this->runtime ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Canonical denial is serialized, never rendered as HTML.
				throw $this->remember( $this->request, $this->classify( $this->runtime, $this->request, $failure ) );
			}
			throw new IARF_MCP_Connect_Denial( 503 );
		} catch ( RuntimeException $failure ) {
			throw new IARF_MCP_Connect_Denial( 503 );
		}
	}

	/** Dispatch a fixed native REST request inside the identity bridge when active. */
	public function dispatch_native( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$boundary_request = $this->request;
		$runtime          = $this->runtime;
		if ( null === $boundary_request && null === $runtime && null === $this->context ) {
			return rest_do_request( $request );
		}
		if ( null === $boundary_request || null === $runtime ) {
			$denial = new IARF_MCP_Connect_Denial( 503 );
			throw null === $boundary_request ? $denial : $this->remember( $boundary_request, $denial );
		}

		try {
			$this->assert_current_boundary();
			return $runtime->bridge->dispatchNative( $request );
		} catch ( \WpMcpConnect\Contracts\AuthorizationFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $boundary_request, $this->classify( $runtime, $boundary_request, $failure ) );
		}
	}

	/** Return the only additional native proof: the fixed settings command. */
	public function authorize_admin_command(): bool {
		if ( ! $this->context instanceof \WpMcpConnect\Contracts\VerifiedRequestContextV1 ) {
			return false;
		}
		if ( ! $this->current_boundary_matches() ) {
			$request = $this->request;
			$runtime = $this->runtime;
			$failure = new \WpMcpConnect\Contracts\AuthorizationFailure( 'resource_binding_mismatch', 401 );
			if ( null === $request || null === $runtime ) {
				throw new IARF_MCP_Connect_Denial( 503 );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe denial is serialized to JSON and canonical HTTP headers, never rendered as HTML.
			throw $this->remember( $request, $this->classify( $runtime, $request, $failure ) );
		}

		$this->admit( 'network.lms_settings.command', [] );
		return true;
	}

	/** Convert a denial to the WordPress permission callback shape. */
	public function permission_error( IARF_MCP_Connect_Denial $denial ): \WP_Error {
		$data = [ 'status' => $denial->status ];
		if ( null !== $denial->challenge ) {
			$data['headers'] = [ 'WWW-Authenticate' => $denial->challenge ];
		}
		return new \WP_Error( IARF_MCP_Connect_Denial::ERROR_CODE, IARF_MCP_Connect_Denial::SAFE_MESSAGE, $data );
	}

	/** Convert a denial to an MCP tool result without provider diagnostics. */
	public function tool_error( IARF_MCP_Connect_Denial $denial ): array {
		$result = [
			'isError' => true,
			'content' => [
				[ 'type' => 'text', 'text' => IARF_MCP_Connect_Denial::SAFE_MESSAGE ],
			],
		];
		if ( null !== $denial->challenge ) {
			$result['_meta'] = [ 'mcp/www_authenticate' => [ $denial->challenge ] ];
		}
		return $result;
	}

	/** Preserve denial status/challenge, including policy-time 401 challenges. */
	public function response( \WP_REST_Request $request, \WP_REST_Response $response ): \WP_REST_Response {
		$denial = $this->failures[ $request ] ?? null;
		if ( $denial instanceof IARF_MCP_Connect_Denial ) {
			$response->set_status( $denial->status );
			if ( null !== $denial->challenge ) {
				$response->header( 'WWW-Authenticate', $denial->challenge );
			} else {
				self::remove_authenticate_header( $response );
			}
			return $response;
		}

		if (
			401 !== $response->get_status() || self::RESOURCE_ROUTE !== $request->get_route()
			|| ! self::has_bearer_or_empty_authorization( $request )
		) {
			return $response;
		}
		if ( ! self::companion_present() ) {
			return $response;
		}

		try {
			$runtime = self::runtime_from_plugin();
			if ( null === $runtime ) {
				throw new RuntimeException( 'MCP Connect is unavailable.' );
			}
			$authorization = trim( (string) $request->get_header( 'authorization' ) );
			$reason        = '' === $authorization ? 'credentials_required' : 'invalid_credentials';
			$failure       = new \WpMcpConnect\Contracts\AuthorizationFailure( $reason, 401 );
			$challenge     = self::canonical_challenge( $runtime, $request, $failure );
			if ( null === $challenge ) {
				throw new RuntimeException( 'MCP Connect challenge is unavailable.' );
			}
			$response->header( 'WWW-Authenticate', $challenge );
		} catch ( Throwable ) {
			$response->set_status( 503 );
			$response->set_data(
				[
					'code'    => IARF_MCP_Connect_Denial::ERROR_CODE,
					'message' => IARF_MCP_Connect_Denial::SAFE_MESSAGE,
					'data'    => [ 'status' => 503 ],
				]
			);
			self::remove_authenticate_header( $response );
		}

		return $response;
	}

	/** Explicit account predicate shared by resource and operation eligibility. */
	public static function account_eligible( int $actor ): bool {
		if (
			$actor < 1 || ! function_exists( 'get_user_by' )
			|| ! function_exists( 'iarf_user_approval_status' )
		) {
			return false;
		}

		try {
			$user = get_user_by( 'id', $actor );
			return $user instanceof \WP_User
				&& (int) $user->ID === $actor
				&& 'approved' === iarf_user_approval_status( $actor );
		} catch ( Throwable ) {
			return false;
		}
	}

	/** Explicit native administrator predicate for a supplied actor ID. */
	public static function is_admin( int $actor ): bool {
		if ( $actor < 1 ) {
			return false;
		}
		try {
			return ( function_exists( 'user_can' ) && user_can( $actor, 'manage_options' ) )
				|| ( function_exists( 'is_super_admin' ) && is_super_admin( $actor ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	private static function companion_present(): bool {
		return class_exists( \WpMcpConnect\WordPress\Plugin::class );
	}

	private static function runtime_from_plugin(): ?\WpMcpConnect\WordPress\Runtime {
		if ( ! self::companion_present() ) {
			return null;
		}
		$plugin = \WpMcpConnect\WordPress\Plugin::instance();
		return $plugin instanceof \WpMcpConnect\WordPress\Plugin ? $plugin->runtime() : null;
	}

	private static function native_application_password_allowed( \WP_REST_Request $request ): bool {
		$authorization = (string) $request->get_header( 'authorization' );
		$basic         = '' === $authorization || 1 === preg_match( '/^Basic [A-Za-z0-9+\/=]+$/iD', $authorization );
		if ( ! $basic || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}

		$uuid = null;
		if ( function_exists( 'rest_get_authenticated_app_password' ) ) {
			$uuid = rest_get_authenticated_app_password();
		} elseif ( ! empty( $GLOBALS['wp_rest_application_password_uuid'] ) ) {
			$uuid = $GLOBALS['wp_rest_application_password_uuid'];
		}
		return is_string( $uuid ) && '' !== $uuid;
	}

	private function current_boundary_matches(): bool {
		if (
			null === $this->request || null === $this->runtime
			|| ! $this->context instanceof \WpMcpConnect\Contracts\AuthenticatedContextV1
		) {
			return false;
		}

		try {
			$resource = $this->runtime->registry->byId( self::RESOURCE_ID );
			return $this->runtime->bridge->current() === $this->context
				&& $resource instanceof \WpMcpConnect\Contracts\ResourceDefinitionV1
				&& self::RESOURCE_ROUTE === $this->request->get_route()
				&& self::RESOURCE_ROUTE === $resource->restRoute
				&& $this->runtime->registry->byRoute( $this->request->get_route() ) === $resource
				&& $this->context->actorId() > 0
				&& $this->context->actorId() === (int) get_current_user_id()
				&& ( ! $this->context instanceof \WpMcpConnect\Contracts\VerifiedRequestContextV1
					|| $this->context->resourceUri === $resource->uri );
		} catch ( Throwable ) {
			return false;
		}
	}

	private function assert_current_boundary(): void {
		if ( ! $this->current_boundary_matches() ) {
			throw new \WpMcpConnect\Contracts\AuthorizationFailure( 'resource_binding_mismatch', 401 );
		}
	}

	private function classify(
		\WpMcpConnect\WordPress\Runtime $runtime,
		\WP_REST_Request $request,
		\WpMcpConnect\Contracts\AuthorizationFailure $failure
	): IARF_MCP_Connect_Denial {
		if ( 503 === $failure->status ) {
			return new IARF_MCP_Connect_Denial( 503 );
		}
		try {
			$challenge = self::canonical_challenge( $runtime, $request, $failure );
			return null === $challenge
				? new IARF_MCP_Connect_Denial( 503 )
				: new IARF_MCP_Connect_Denial( $failure->status, $challenge );
		} catch ( Throwable ) {
			return new IARF_MCP_Connect_Denial( 503 );
		}
	}

	private static function canonical_challenge(
		\WpMcpConnect\WordPress\Runtime $runtime,
		\WP_REST_Request $request,
		\WpMcpConnect\Contracts\AuthorizationFailure $failure
	): ?string {
		$resource = $runtime->registry->byId( self::RESOURCE_ID );
		if (
			! $resource instanceof \WpMcpConnect\Contracts\ResourceDefinitionV1
			|| self::RESOURCE_ROUTE !== $resource->restRoute
			|| self::RESOURCE_ROUTE !== $request->get_route()
			|| $runtime->registry->byRoute( $request->get_route() ) !== $resource
		) {
			return null;
		}

		return \WpMcpConnect\WordPress\Challenge::forFailure(
			$runtime->settings->configuration,
			$resource,
			$failure
		);
	}

	private function remember( \WP_REST_Request $request, IARF_MCP_Connect_Denial $denial ): IARF_MCP_Connect_Denial {
		$this->failures[ $request ] = $denial;
		return $denial;
	}

	private static function has_bearer_or_empty_authorization( \WP_REST_Request $request ): bool {
		$authorization = trim( (string) $request->get_header( 'authorization' ) );
		return '' === $authorization || 1 === preg_match( '/^Bearer(?:\s|$)/i', $authorization );
	}

	private static function remove_authenticate_header( \WP_REST_Response $response ): void {
		$headers = $response->get_headers();
		foreach ( array_keys( $headers ) as $name ) {
			if ( 0 === strcasecmp( (string) $name, 'WWW-Authenticate' ) ) {
				unset( $headers[ $name ] );
			}
		}
		$response->set_headers( $headers );
	}
}
