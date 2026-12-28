<?php
declare( strict_types = 1 );

/** Restricts managed routes until an approved, linked owner completes required fields. */
final class IARF_Profile_Completion_Gate {
	private const ADMIN_ROUTE = '~\A/iarf/v1/admin/(?:profile-fields(?:/.*)?|registration-form(?:/.*)?|registration-policy(?:/.*)?|google-identity(?:/.*)?)\z~D';
	private const COMMUNITY_PREFIXES = [ '/iarf/', '/buddypress/', '/iarf-lms/', '/iarf-cal/', '/iarf-calendar/', '/iarf-polls/', '/iarf-docs/', '/pandatask/', '/community-tour/', '/free-library/', '/postlib25/', '/wp/v2/' ];
	private static array $decision_memo = [];
	private static ?self $hook_instance = null;
	private ?object $configuration;
	private ?object $identities;
	private $completion_factory;
	private $module_factory;
	private ?object $completion_service = null;

	/** Optional collaborators are retained only; construction performs no I/O. */
	public function __construct( ?object $configuration = null, ?object $identities = null, ?callable $completion_factory = null, ?callable $module_factory = null ) {
		$this->configuration = $configuration;
		$this->identities = $identities;
		$this->completion_factory = $completion_factory;
		$this->module_factory = $module_factory;
	}

	public static function register_hooks(): void {
		add_filter( 'rest_request_before_callbacks', [ self::class, 'before_callbacks' ], 5, 3 );
	}

	/** REST pre-callback filter. Previous errors and preflight requests pass through unchanged. */
	public static function before_callbacks( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( is_wp_error( $response ) || ! is_object( $request ) || ! is_callable( [ $request, 'get_method' ] ) ) {
			return $response;
		}
		if ( 'OPTIONS' === strtoupper( (string) $request->get_method() ) ) {
			return $response;
		}
		if ( null === self::$hook_instance ) {
			self::$hook_instance = new self();
		}
		return self::$hook_instance->filter_request( $response, $request );
	}

	/** @return bool|WP_Error */
	public function required( int $owner_id ): bool|WP_Error {
		if ( 0 === $owner_id ) {
			return false;
		}
		if ( $owner_id < 0 || $owner_id !== $this->current_actor_id() ) {
			return $this->forbidden();
		}
		if ( array_key_exists( $owner_id, self::$decision_memo ) ) {
			return self::$decision_memo[ $owner_id ];
		}

		try {
			$approved = $this->approved( $owner_id );
			if ( $approved instanceof WP_Error || ! $approved ) {
				return self::$decision_memo[ $owner_id ] = $approved;
			}
			$marker = get_user_meta( $owner_id, IARF_Profile_Completion_Service::MARKER, true );
			if ( '' !== $marker && null !== $marker && false !== $marker ) {
				return self::$decision_memo[ $owner_id ] = true;
			}

			$settings = $this->configuration()->read();
			if ( is_wp_error( $settings ) || ! is_array( $settings ) || ! is_array( $settings['required_fields'] ?? null ) || ! array_is_list( $settings['required_fields'] ) ) {
				return self::$decision_memo[ $owner_id ] = $this->unavailable();
			}
			if ( true !== ( $settings['enabled'] ?? null ) || true !== ( $settings['apply_to_existing'] ?? null ) || [] === $settings['required_fields'] ) {
				return self::$decision_memo[ $owner_id ] = false;
			}

			$binding = $this->identities()->for_user( $owner_id );
			if ( is_wp_error( $binding ) ) {
				return self::$decision_memo[ $owner_id ] = $this->unavailable();
			}
			if ( null === $binding ) {
				return self::$decision_memo[ $owner_id ] = false;
			}
			if ( ! is_array( $binding ) || $owner_id !== ( $binding['user_id'] ?? null ) || IARF_External_Identity_Repository::GOOGLE_ISSUER !== ( $binding['issuer'] ?? null ) ) {
				return self::$decision_memo[ $owner_id ] = $this->unavailable();
			}

			$service = $this->completion_service();
			// A member who was complete on exactly these inputs stays complete until one of them changes.
			$fingerprint = $service->fingerprint( $owner_id, $settings['required_fields'] );
			if ( is_string( $fingerprint ) && hash_equals( $fingerprint, (string) get_user_meta( $owner_id, IARF_Profile_Completion_Service::COMPLETE_MEMO, true ) ) ) {
				return self::$decision_memo[ $owner_id ] = false;
			}
			$context = $service->read( $owner_id, $settings['required_fields'] );
			if ( is_wp_error( $context ) || ! is_array( $context ) || ! is_array( $context['missing'] ?? null ) || ! array_is_list( $context['missing'] ) ) {
				return self::$decision_memo[ $owner_id ] = $this->unavailable();
			}
			if ( [] === $context['missing'] ) {
				if ( is_string( $context['memo'] ?? null ) ) {
					update_user_meta( $owner_id, IARF_Profile_Completion_Service::COMPLETE_MEMO, $context['memo'] );
				}
				return self::$decision_memo[ $owner_id ] = false;
			}

			foreach ( $context['missing'] as $field_key ) {
				if ( ! is_string( $field_key ) || '' === $field_key ) {
					return self::$decision_memo[ $owner_id ] = $this->unavailable();
				}
			}
			update_user_meta( $owner_id, IARF_Profile_Completion_Service::MARKER, '1' );
			if ( '1' !== get_user_meta( $owner_id, IARF_Profile_Completion_Service::MARKER, true ) ) {
				return self::$decision_memo[ $owner_id ] = $this->unavailable();
			}
			return self::$decision_memo[ $owner_id ] = true;
		} catch ( Throwable $error ) {
			return self::$decision_memo[ $owner_id ] = $this->unavailable();
		}
	}

	/** Internal context is returned only to the owner-scoped REST controller. */
	public function context( int $owner_id ): array|WP_Error {
		$required = $this->owner_context( $owner_id );
		if ( is_wp_error( $required ) ) {
			return $required;
		}
		try {
			$result = $this->completion_service()->read( $owner_id, $required['required_fields'] );
			if ( is_array( $result ) ) { unset( $result['memo'] ); }
			return is_array( $result ) ? $result : $this->unavailable();
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	public function complete( int $owner_id, array $answers, string $revision ): array|WP_Error {
		try {
			$required = $this->owner_context( $owner_id );
			if ( is_wp_error( $required ) ) {
				return $required;
			}
			$result = $this->completion_service()->complete( $owner_id, $required['required_fields'], $answers, $revision );
			return is_array( $result ) ? $result : $this->safe_service_error( $result );
		} catch ( Throwable $error ) {
			return $this->unavailable();
		} finally {
			unset( self::$decision_memo[ $owner_id ] );
		}
	}

	/** Clear one actor's cached gate decision after a completion attempt. */
	public static function clear_decision( int $owner_id ): void {
		unset( self::$decision_memo[ $owner_id ] );
	}

	private function filter_request( mixed $response, object $request ): mixed {
		$route = is_callable( [ $request, 'get_route' ] ) ? (string) $request->get_route() : '';
		if ( ! self::is_community_route( $route ) ) {
			return $response;
		}
		$owner_id = $this->current_actor_id();
		if ( $owner_id <= 0 ) {
			return $response;
		}
		if ( $this->route_is_exempt( $route, strtoupper( (string) $request->get_method() ) ) ) {
			return $response;
		}
		$required = $this->required( $owner_id );
		if ( is_wp_error( $required ) ) {
			return $this->unavailable();
		}
		if ( ! $required ) {
			return $response;
		}
		return new WP_Error( 'profile_completion_required', 'Please complete your profile before using member features.', [ 'status' => 403 ] );
	}

	/** The Network's own prefixes, and the namespaces a site adds to the route policy. */
	private static function is_community_route( string $route ): bool {
		foreach ( self::COMMUNITY_PREFIXES as $prefix ) {
			if ( str_starts_with( $route, $prefix ) ) {
				return true;
			}
		}
		foreach ( IARF_Route_Policy_Inventory::site_namespaces() as $namespace ) {
			if ( str_starts_with( $route . '/', '/' . $namespace . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	private function route_is_exempt( string $route, string $method ): bool {
		if ( ( 'GET' === $method && '/iarf/v1/privacy/status' === $route ) || ( 'POST' === $method && '/iarf/v1/privacy/requests' === $route ) ) { return true; }
		if ( 'GET' === $method && in_array( $route, [ '/iarf/v1/me', '/iarf/v1/registration-schema' ], true ) ) {
			return true;
		}
		if ( in_array( $route, [ '/iarf/v1/profile-completion' ], true ) && in_array( $method, [ 'GET', 'POST' ], true ) ) {
			return true;
		}
		if ( str_starts_with( $route, '/iarf/v1/identity/google/' ) ) {
			return true;
		}
		if ( 1 === preg_match( self::ADMIN_ROUTE, $route ) ) {
			try {
				return function_exists( 'current_user_can' ) && true === current_user_can( 'manage_options' );
			} catch ( Throwable $error ) {
				return false;
			}
		}
		return false;
	}

	private function owner_context( int $owner_id ): array|WP_Error {
		if ( $owner_id <= 0 || $owner_id !== $this->current_actor_id() ) {
			return $this->forbidden();
		}
		$approved = $this->approved( $owner_id );
		if ( is_wp_error( $approved ) ) {
			return $this->unavailable();
		}
		if ( ! $approved ) {
			return $this->forbidden();
		}
		try {
			$binding = $this->identities()->for_user( $owner_id );
			if ( is_wp_error( $binding ) ) {
				return $this->unavailable();
			}
			if ( ! is_array( $binding ) || $owner_id !== ( $binding['user_id'] ?? null ) || IARF_External_Identity_Repository::GOOGLE_ISSUER !== ( $binding['issuer'] ?? null ) ) {
				return $this->forbidden();
			}
			$settings = $this->configuration()->read();
			if ( is_wp_error( $settings ) || ! is_array( $settings ) || ! is_array( $settings['required_fields'] ?? null ) || ! array_is_list( $settings['required_fields'] ) ) {
				return $this->unavailable();
			}
			return [ 'required_fields' => $settings['required_fields'] ];
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	private function approved( int $owner_id ): bool|WP_Error {
		if ( ! function_exists( 'iarf_user_approval_status' ) || ! function_exists( 'get_user_meta' ) ) {
			return $this->unavailable();
		}
		try {
			if ( 'approved' !== iarf_user_approval_status( $owner_id ) ) {
				return false;
			}
			return in_array( get_user_meta( $owner_id, 'iarf_registration_incomplete', true ), [ '', '0' ], true );
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	private function current_actor_id(): int {
		if ( ! function_exists( 'get_current_user_id' ) ) {
			return 0;
		}
		try {
			$actor_id = get_current_user_id();
			return $actor_id > 0 ? $actor_id : 0;
		} catch ( Throwable $error ) {
			return 0;
		}
	}

	private function configuration(): object {
		return $this->configuration ??= new IARF_Google_Identity_Configuration();
	}

	private function identities(): object {
		return $this->identities ??= new IARF_External_Identity_Repository();
	}

	private function completion_service(): object {
		if ( null !== $this->completion_service ) {
			return $this->completion_service;
		}
		if ( is_callable( $this->completion_factory ) ) {
			$service = ( $this->completion_factory )();
			if ( ! is_object( $service ) || ! is_callable( [ $service, 'read' ] ) || ! is_callable( [ $service, 'complete' ] ) ) {
				throw new RuntimeException();
			}
			return $this->completion_service = $service;
		}
		$module = is_callable( $this->module_factory ) ? ( $this->module_factory )() : new IARF_Profile_Manager_Module();
		if ( ! is_object( $module ) || ! is_callable( [ $module, 'catalogue' ] ) ) {
			throw new RuntimeException();
		}
		$catalogue = $module->catalogue();
		$adapter = new IARF_BuddyPress_Field_Adapter();
		$validator = new IARF_Profile_Value_Validator( $adapter );
		$values = new IARF_Profile_Value_Service( $catalogue, $adapter, $validator );
		return $this->completion_service = new IARF_Profile_Completion_Service( $catalogue, $adapter, $validator, $values );
	}

	private function safe_service_error( mixed $result ): WP_Error {
		return is_wp_error( $result ) ? $result : $this->unavailable();
	}

	private function forbidden(): WP_Error {
		return new WP_Error( 'profile_completion_required', 'Profile completion requires your signed-in account.', [ 'status' => 403 ] );
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'profile_completion_unavailable', 'Profile completion is unavailable.', [ 'status' => 503 ] );
	}
}
