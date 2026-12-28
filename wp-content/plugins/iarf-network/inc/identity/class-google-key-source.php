<?php

declare( strict_types = 1 );

/**
 * Reads and caches Google's public OpenID signing keys.
 */
final class IARF_Google_Key_Source {
	private const URL = 'https://www.googleapis.com/oauth2/v3/certs';
	private const TRANSIENT = 'iarf_google_openid_jwks_v1';
	private const MAXIMUM_RESPONSE_BYTES = 65536;
	private const DEFAULT_TTL = 3600;
	private const MINIMUM_TTL = 60;
	private const MAXIMUM_TTL = 21600;

	/**
	 * @return array|WP_Error Public JSON Web Key Set data, or a safe availability error.
	 */
	public function read( bool $forceRefresh = false ): array|WP_Error {
		if ( ! $forceRefresh && function_exists( 'get_transient' ) ) {
			$cached = get_transient( self::TRANSIENT );
			if ( $this->is_fresh_cache_entry( $cached ) ) {
				return $cached['jwks'];
			}
		}

		if ( ! function_exists( 'wp_remote_get' ) ) {
			return $this->unavailable();
		}

		try {
			$response = wp_remote_get(
				self::URL,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => self::MAXIMUM_RESPONSE_BYTES,
				)
			);
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}

		return $this->accept_response( $response );
	}

	/** Validate the raw HTTP boundary, including WordPress pre_http_request overrides. */
	private function accept_response( mixed $response ): array|WP_Error {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return $this->unavailable();
		}

		$status = $response['response']['code'] ?? null;
		if ( 200 !== $status ) {
			return $this->unavailable();
		}

		$body = $response['body'] ?? null;
		if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::MAXIMUM_RESPONSE_BYTES ) {
			return $this->unavailable();
		}

		$jwks = $this->decode_jwks( $body );
		if ( null === $jwks ) {
			return $this->unavailable();
		}

		$now       = time();
		$expiresAt = $now + $this->cache_ttl( $response );
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::TRANSIENT,
				array(
					'jwks'       => $jwks,
					'expires_at' => $expiresAt,
				),
				$expiresAt - $now
			);
		}

		return $jwks;
	}

	private function is_fresh_cache_entry( mixed $cached ): bool {
		return is_array( $cached )
			&& isset( $cached['jwks'], $cached['expires_at'] )
			&& is_array( $cached['jwks'] )
			&& is_int( $cached['expires_at'] )
			&& $cached['expires_at'] > time()
			&& $this->is_valid_jwks_shape( $cached['jwks'] );
	}

	private function decode_jwks( string $body ): ?array {
		try {
			$document = json_decode( $body, false, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			return null;
		}

		if ( ! $document instanceof stdClass ) {
			return null;
		}

		$properties = get_object_vars( $document );
		if ( 1 !== count( $properties ) || ! array_key_exists( 'keys', $properties ) || ! is_array( $properties['keys'] ) ) {
			return null;
		}

		$keys = $properties['keys'];
		if ( count( $keys ) < 1 || count( $keys ) > 20 || ! $this->is_list( $keys ) ) {
			return null;
		}

		$normalized = array();
		foreach ( $keys as $key ) {
			if ( ! $key instanceof stdClass ) {
				return null;
			}
			$normalized[] = get_object_vars( $key );
		}

		return array( 'keys' => $normalized );
	}

	private function is_valid_jwks_shape( array $jwks ): bool {
		return 1 === count( $jwks )
			&& isset( $jwks['keys'] )
			&& is_array( $jwks['keys'] )
			&& count( $jwks['keys'] ) >= 1
			&& count( $jwks['keys'] ) <= 20
			&& $this->is_list( $jwks['keys'] );
	}

	private function is_list( array $items ): bool {
		$expected = 0;
		foreach ( $items as $key => $_value ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}
		return true;
	}

	private function cache_ttl( array $response ): int {
		$cacheControl = function_exists( 'wp_remote_retrieve_header' )
			? wp_remote_retrieve_header( $response, 'cache-control' )
			: ( $response['headers']['cache-control'] ?? '' );
		if ( ! is_string( $cacheControl ) || ! preg_match( '/(?:^|,)\s*max-age\s*=\s*"?([0-9]+)"?\s*(?=,|$)/i', $cacheControl, $matches ) ) {
			return self::DEFAULT_TTL;
		}

		$seconds = (int) $matches[1];
		return max( self::MINIMUM_TTL, min( self::MAXIMUM_TTL, $seconds ) );
	}

	private function unavailable(): WP_Error {
		return new WP_Error(
			'google_identity_unavailable',
			'Google identity verification is temporarily unavailable.',
			array( 'status' => 503 )
		);
	}
}
