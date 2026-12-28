<?php
declare( strict_types = 1 );

/** Same-owner cookie-authenticated REST boundary for required profile completion. */
final class IARF_Profile_Completion_Controller {
	private const ROUTE = '/iarf/v1/profile-completion';
	private const MAX_BODY_BYTES = 524288;
	private ?IARF_Profile_Completion_Gate $gate;
	private ?IARF_Profile_Label_Localiser $localiser;

	public function __construct( ?IARF_Profile_Completion_Gate $gate = null, ?IARF_Profile_Label_Localiser $localiser = null ) {
		$this->gate = $gate;
		$this->localiser = $localiser;
	}

	public function register_routes(): void {
		register_rest_route( 'iarf/v1', '/profile-completion', [
			[ 'methods' => 'GET', 'callback' => [ $this, 'read' ], 'permission_callback' => [ $this, 'authorize' ] ],
			[ 'methods' => 'POST', 'callback' => [ $this, 'complete' ], 'permission_callback' => [ $this, 'authorize' ] ],
		] );
		add_filter( 'rest_post_dispatch', [ $this, 'no_store_route_response' ], PHP_INT_MAX, 3 );
	}

	/** Both permission and handler paths independently establish cookie proof. */
	public function authorize( WP_REST_Request $request ): true|WP_Error {
		$actor = $this->authenticated_actor();
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		if ( 'POST' === strtoupper( $request->get_method() ) && ! $this->valid_post_proof( $request ) ) {
			return $this->forbidden();
		}
		return true;
	}

	public function read( WP_REST_Request $request ): WP_REST_Response {
		$actor = $this->authenticated_actor();
		if ( is_wp_error( $actor ) ) {
			return $this->response( $actor );
		}
		if ( 'GET' !== strtoupper( $request->get_method() ) || ! $this->empty_query( $request ) || '' !== $this->body_text( $request ) ) {
			return $this->response( $this->invalid() );
		}
		try {
			$context = $this->gate()->context( $actor );
			if ( is_wp_error( $context ) ) {
				return $this->response( $context );
			}
			$projected = $this->public_context( $context );
			return $this->response( $projected );
		} catch ( Throwable $error ) {
			return $this->response( $this->unavailable() );
		}
	}

	public function complete( WP_REST_Request $request ): WP_REST_Response {
		$actor = $this->authenticated_actor();
		if ( is_wp_error( $actor ) ) {
			return $this->response( $actor );
		}
		if ( 'POST' !== strtoupper( $request->get_method() ) ) {
			return $this->response( $this->invalid() );
		}
		if ( ! $this->valid_post_proof( $request ) ) {
			return $this->response( $this->forbidden() );
		}
		$payload = $this->post_payload( $request );
		if ( is_wp_error( $payload ) ) {
			return $this->response( $payload );
		}
		try {
			$result = $this->gate()->complete( $actor, $payload['answers'], $payload['context_revision'] );
			if ( is_wp_error( $result ) ) {
				return $this->response( $result );
			}
			return $this->response( [ 'success' => true ] );
		} catch ( Throwable $error ) {
			return $this->response( $this->unavailable() );
		}
	}

	/** Add private/no-store headers even to WordPress permission-callback errors. */
	public function no_store_route_response( mixed $response, mixed $server, mixed $request ): mixed {
		if ( ! is_object( $request ) || ! is_callable( [ $request, 'get_route' ] ) || self::ROUTE !== $request->get_route() ) {
			return $response;
		}
		if ( is_wp_error( $response ) ) {
			$response = rest_convert_error_to_response( $this->safe_error( $response ) );
		} elseif ( ! $response instanceof WP_REST_Response ) {
			$response = rest_ensure_response( $response );
		}
		return $this->no_store( $response );
	}

	private function authenticated_actor(): int|WP_Error {
		try {
			$actor = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
			$cookie_actor = function_exists( 'wp_validate_auth_cookie' ) ? wp_validate_auth_cookie( '', 'logged_in' ) : false;
			$session = function_exists( 'wp_get_session_token' ) ? wp_get_session_token() : '';
			if ( $actor <= 0 || ! is_int( $cookie_actor ) || $actor !== $cookie_actor || '' === $session ) {
				return $this->forbidden();
			}
			return $actor;
		} catch ( Throwable $error ) {
			return $this->forbidden();
		}
	}

	private function valid_post_proof( WP_REST_Request $request ): bool {
		try {
			$nonce = $request->get_header( 'x-wp-nonce' );
			if ( ! is_string( $nonce ) || '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return false;
			}
			$origin = $request->get_header( 'origin' );
			if ( null === $origin ) {
				return true;
			}
			return '' === trim( $origin ) || $this->same_home_origin( trim( $origin ) );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function same_home_origin( string $origin ): bool {
		if ( ! function_exists( 'home_url' ) ) {
			return false;
		}
		$expected = $this->origin_parts( home_url( '/' ), true );
		$actual = $this->origin_parts( $origin, false );
		return is_array( $expected ) && is_array( $actual ) && $expected === $actual;
	}

	private function origin_parts( mixed $url, bool $home ): array|false {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true )
			|| ( ! $home && isset( $parts['path'] ) && '' !== $parts['path'] )
		) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host = strtolower( $parts['host'] );
		$port = $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 );
		return [ $scheme, $host, (int) $port ];
	}

	private function post_payload( WP_REST_Request $request ): array|WP_Error {
		if ( ! $this->empty_query( $request ) ) {
			return $this->invalid();
		}
		$raw = $this->body_text( $request );
		if ( '' === $raw || strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return $this->invalid();
		}
		try {
			$object = json_decode( $raw, false, 32, JSON_THROW_ON_ERROR );
			if ( ! $object instanceof stdClass ) {
				return $this->invalid();
			}
			$payload = get_object_vars( $object );
			$keys = array_keys( $payload );
			sort( $keys, SORT_STRING );
			if ( [ 'answers', 'context_revision' ] !== $keys || ! $payload['answers'] instanceof stdClass || count( get_object_vars( $payload['answers'] ) ) > 128
				|| ! is_string( $payload['context_revision'] ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $payload['context_revision'] )
			) {
				return $this->invalid();
			}
			return [ 'answers' => get_object_vars( $payload['answers'] ), 'context_revision' => $payload['context_revision'] ];
		} catch ( Throwable $error ) {
			return $this->invalid();
		}
	}

	private function public_context( array $context ): array|WP_Error {
		$revision_pattern = '/\A[a-f0-9]{64}\z/D';
		if ( ( null !== ( $context['schema'] ?? null ) && ! is_array( $context['schema'] ) )
			|| ! is_array( $context['answers'] ?? null )
			|| ! is_string( $context['context_revision'] ?? null ) || 1 !== preg_match( $revision_pattern, $context['context_revision'] )
			|| ! is_string( $context['catalogue_revision'] ?? null ) || 1 !== preg_match( $revision_pattern, $context['catalogue_revision'] )
			|| ! is_string( $context['native_signature'] ?? null ) || 1 !== preg_match( $revision_pattern, $context['native_signature'] )
		) {
			return $this->unavailable();
		}
		$schema = $context['schema'];
		$localiser = $this->localiser ?? ( class_exists( 'IARF_Profile_Label_Localiser' ) ? IARF_Profile_Label_Localiser::for_request() : null );
		if ( is_array( $schema ) && null !== $localiser ) {
			// The form's text in the member's language; ids, values and revisions stay as compiled.
			$fields = is_array( $context['fields'] ?? null ) ? $context['fields'] : [];
			$schema = $localiser->registration_schema( $schema, [ 'fields' => $fields ] );
		}
		return [
			'schema' => $schema,
			'answers' => (object) $context['answers'],
			'context_revision' => $context['context_revision'],
			'catalogue_revision' => $context['catalogue_revision'],
			'native_signature' => $context['native_signature'],
		];
	}

	private function empty_query( WP_REST_Request $request ): bool {
		try {
			$params = $request->get_query_params();
			return [] === $params;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private function body_text( WP_REST_Request $request ): string {
		try {
			$body = $request->get_body();
			return $body;
		} catch ( Throwable $error ) {
			return '';
		}
	}

	private function gate(): IARF_Profile_Completion_Gate {
		return $this->gate ??= new IARF_Profile_Completion_Gate();
	}

	private function response( array|WP_Error $result ): WP_REST_Response {
		if ( is_wp_error( $result ) ) {
			return $this->no_store( rest_convert_error_to_response( $this->safe_error( $result ) ) );
		}
		return $this->no_store( rest_ensure_response( $result ) );
	}

	private function safe_error( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 503 ) : 503;
		if ( 403 === $status || 'profile_completion_required' === $error->get_error_code() ) {
			return $this->forbidden();
		}
		if ( 409 === $status ) { return new WP_Error( 'profile_values_conflict', __( 'Profile fields have changed. Reload before saving.', 'iarf-network' ), [ 'status' => 409 ] ); }
		if ( 400 === $status && 'profile_values_invalid' === $error->get_error_code() && is_array( $data['errors'] ?? null ) ) {
			$errors = array_filter( $data['errors'], static fn( $message, $key ) => is_string( $key ) && is_string( $message ) && strlen( $message ) <= 512, ARRAY_FILTER_USE_BOTH );
			$codes = array_filter( is_array( $data['codes'] ?? null ) ? $data['codes'] : [], static fn( $code, $key ) => is_string( $key ) && is_string( $code ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $code ), ARRAY_FILTER_USE_BOTH );
			return new WP_Error( 'profile_values_invalid', __( 'Check the highlighted fields.', 'iarf-network' ), [ 'status' => 400, 'errors' => $errors, 'codes' => $codes ] );
		}
		if ( 400 === $status ) {
			return $this->invalid();
		}
		return $this->unavailable();
	}

	private function no_store( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}

	private function forbidden(): WP_Error {
		return new WP_Error( 'profile_completion_forbidden', __( 'Profile completion requires your signed-in account.', 'iarf-network' ), [ 'status' => 403 ] );
	}

	private function invalid(): WP_Error {
		return new WP_Error( 'profile_completion_request_invalid', __( 'Profile completion request is invalid.', 'iarf-network' ), [ 'status' => 400 ] );
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'profile_completion_unavailable', __( 'Profile completion is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
	}
}
