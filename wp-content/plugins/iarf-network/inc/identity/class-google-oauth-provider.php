<?php
declare( strict_types = 1 );

/** Fixed-endpoint authorization-code adapter. It never persists exchanged tokens. */
final class IARF_Google_OAuth_Provider {
	public const AUTHORIZATION_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
	public const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
	public function __construct( private IARF_Google_Identity_Configuration $configuration, private $validator = null, private $http = null ) {}

	public function authorization_url( string $state, string $nonce, string $verifier ): string|WP_Error {
		$config = $this->configuration->server_configuration();
		if ( $config instanceof WP_Error || ! $this->valid_random( $state ) || ! $this->valid_random( $nonce ) || ! $this->valid_verifier( $verifier ) ) {
			return $this->unavailable();
		}
		return self::AUTHORIZATION_ENDPOINT . '?' . http_build_query( [
			'client_id' => $config['client_id'], 'redirect_uri' => $config['redirect_uri'],
			'response_type' => 'code', 'scope' => 'openid email profile', 'state' => $state,
			'nonce' => $nonce, 'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ),
			'code_challenge_method' => 'S256', 'prompt' => 'select_account',
		], '', '&', PHP_QUERY_RFC3986 );
	}

	public function exchange( string $code, string $nonce, string $verifier ): array|WP_Error {
		$config = $this->configuration->server_configuration();
		if ( $config instanceof WP_Error || '' === $code || strlen( $code ) > 4096 || ! $this->valid_random( $nonce ) || ! $this->valid_verifier( $verifier ) ) {
			return $this->invalid( $config instanceof WP_Error ? 'configuration' : 'request' );
		}
		try {
			$options = [ 'timeout' => 10, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 65537,
				'body' => [ 'code' => $code, 'client_id' => $config['client_id'], 'client_secret' => $config['client_secret'], 'redirect_uri' => $config['redirect_uri'], 'grant_type' => 'authorization_code', 'code_verifier' => $verifier ] ];
			$response = null === $this->http ? wp_remote_post( self::TOKEN_ENDPOINT, $options ) : ( $this->http )( self::TOKEN_ENDPOINT, $options );
			if ( $response instanceof WP_Error || ! is_array( $response ) ) {
				return $this->invalid( 'token_request' );
			}
			$status = (int) ( $response['response']['code'] ?? 0 );
			if ( 200 !== $status || ! is_string( $response['body'] ?? null ) || strlen( $response['body'] ) > 65536 ) {
				$error = is_string( $response['body'] ?? null ) ? json_decode( $response['body'], true, 4 ) : null;
				$code = is_array( $error ) && is_string( $error['error'] ?? null ) && 1 === preg_match( '/\A[a-z_]{1,64}\z/D', $error['error'] ) ? $error['error'] : 'unknown';
				return $this->invalid( 'token_status_' . $status . '_' . $code );
			}
			$body = json_decode( $response['body'], true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $body ) || ! is_string( $body['id_token'] ?? null ) ) {
				return $this->invalid( 'no_id_token' );
			}
			$validator = $this->validator ?? new IARF_Google_ID_Token_Validator( $config['client_id'] );
			$result = $validator->verify( $body['id_token'], $nonce );
			unset( $body, $response, $options, $config );
			if ( $result instanceof WP_Error ) {
				$data = $result->get_error_data();
				$reason = is_array( $data ) && is_string( $data['reason'] ?? null ) ? $data['reason'] : 'unknown';
				return $this->invalid( 'id_token_' . $reason );
			}
			return $result;
		} catch ( Throwable $error ) {
			error_log( 'iarf-network: Google token exchange failed: ' . get_class( $error ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Exception class only.
			return $this->unavailable();
		}
	}

	private function valid_random( string $value ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_-]{32,256}\z/D', $value );
	}
	private function valid_verifier( string $value ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9._~-]{43,128}\z/D', $value );
	}
	/** A failed exchange logs its fixed reason code (never the code, token or address) so a broken sign-in can be traced. */
	private function invalid( string $reason = '' ): WP_Error {
		if ( '' !== $reason ) { error_log( 'iarf-network: Google token exchange failed: ' . $reason ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed reason codes only.
		return new WP_Error( 'google_identity_invalid', 'Identity authorization is invalid.', [ 'status' => 401 ] );
	}
	private function unavailable(): WP_Error {
		return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] );
	}
}
