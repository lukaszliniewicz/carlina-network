<?php

declare( strict_types = 1 );

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Verifies a Google OpenID Connect ID token for one configured client.
 */
final class IARF_Google_ID_Token_Validator {
	/** Seconds a token's issue and not-before times may run ahead of this server's clock. */
	private const CLOCK_LEEWAY = 60;

	private string $client_id;
	private \Closure $key_source;
	private ?\Closure $clock;

	public function __construct( string $clientID, ?callable $keySource = null, ?callable $clock = null ) {
		$this->client_id  = $clientID;
		$this->key_source = null === $keySource
			? static fn( bool $forceRefresh = false ): array|WP_Error => ( new IARF_Google_Key_Source() )->read( $forceRefresh )
			: \Closure::fromCallable( $keySource );
		$this->clock      = null === $clock ? null : \Closure::fromCallable( $clock );
	}

	/**
	 * @return array|WP_Error The minimal verified identity projection, or a safe error.
	 */
	public function verify( string $token, string $nonce ): array|WP_Error {
		if ( ! $this->valid_client_id() || '' === $token || strlen( $token ) > 16384 || ! $this->valid_nonce( $nonce ) ) {
			return $this->invalid( 'input' );
		}

		$header = $this->read_unverified_header( $token );
		if ( null === $header ) {
			return $this->invalid( 'header' );
		}
		if ( ! isset( $header->alg ) || ! is_string( $header->alg ) || 'RS256' !== $header->alg ) {
			return $this->invalid( 'alg' );
		}
		if ( ! isset( $header->kid ) || ! is_string( $header->kid ) || '' === $header->kid || strlen( $header->kid ) > 200 ) {
			return $this->invalid( 'kid' );
		}

		if ( ! $this->firebase_dependency_is_trusted() ) {
			return $this->unavailable( 'dependency' );
		}

		$jwks = $this->read_keys( false );
		if ( $jwks instanceof WP_Error ) {
			return $jwks;
		}

		$filtered = $this->filter_jwks( $jwks );
		if ( $filtered instanceof WP_Error ) {
			return $filtered;
		}
		if ( ! $this->jwks_has_kid( $filtered, $header->kid ) ) {
			$jwks = $this->read_keys( true );
			if ( $jwks instanceof WP_Error ) {
				return $jwks;
			}
			$filtered = $this->filter_jwks( $jwks );
			if ( $filtered instanceof WP_Error ) {
				return $filtered;
			}
			if ( ! $this->jwks_has_kid( $filtered, $header->kid ) ) {
				return $this->invalid( 'kid_unknown' );
			}
		}

		$keySet = $this->parse_key_set( $filtered );
		if ( $keySet instanceof WP_Error ) {
			return $keySet;
		}

		// The library reads its leeway from a static, so it is set for this decode only.
		$previous_leeway = JWT::$leeway;
		JWT::$leeway     = self::CLOCK_LEEWAY;
		try {
			$claims = JWT::decode( $token, $keySet );
		} catch ( Throwable $error ) {
			return $this->invalid( 'decode_' . ( new ReflectionClass( $error ) )->getShortName() );
		} finally {
			JWT::$leeway = $previous_leeway;
		}

		return $this->project_claims( $claims, $nonce );
	}

	private function valid_client_id(): bool {
		return '' !== trim( $this->client_id ) && strlen( $this->client_id ) <= 255;
	}

	private function valid_nonce( string $nonce ): bool {
		$length = strlen( $nonce );
		return $length >= 16 && $length <= 256;
	}

	private function read_unverified_header( string $token ): ?stdClass {
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) || '' === $parts[0] || strlen( $parts[0] ) > 4096 ) {
			return null;
		}

		$decoded = $this->decode_base64url( $parts[0] );
		if ( null === $decoded ) {
			return null;
		}

		try {
			$header = json_decode( $decoded, false, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			return null;
		}

		return $header instanceof stdClass ? $header : null;
	}

	private function decode_base64url( string $value ): ?string {
		if ( '' === $value || 1 === strlen( $value ) % 4 || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $value ) ) {
			return null;
		}

		$base64  = strtr( $value, '-_', '+/' );
		$padding = ( 4 - strlen( $base64 ) % 4 ) % 4;
		$decoded = base64_decode( $base64 . str_repeat( '=', $padding ), true );
		if ( ! is_string( $decoded ) || rtrim( strtr( base64_encode( $decoded ), '+/', '-_' ), '=' ) !== $value ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * The php-jwt copy PHP loads must fit this validator. The check, and the reason administrators are
	 * shown when it fails, live in IARF_Library_Fit.
	 */
	private function firebase_dependency_is_trusted(): bool {
		return '' === IARF_Library_Fit::php_jwt_problem();
	}

	/** The normalised php-jwt version a Composer vendor directory records, or null. */
	public static function installed_php_jwt_version( string $installedJson ): ?string {
		$size = is_file( $installedJson ) ? filesize( $installedJson ) : false;
		if ( false === $size || $size > 4194304 ) {
			return null;
		}
		$raw = file_get_contents( $installedJson ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local vendor file.
		if ( ! is_string( $raw ) ) {
			return null;
		}
		try {
			$installed = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			return null;
		}
		$packages = is_array( $installed ) && isset( $installed['packages'] ) && is_array( $installed['packages'] ) ? $installed['packages'] : $installed;
		if ( ! is_array( $packages ) ) {
			return null;
		}
		foreach ( $packages as $package ) {
			if ( is_array( $package ) && 'firebase/php-jwt' === ( $package['name'] ?? null ) && is_string( $package['version_normalized'] ?? null ) && 1 === preg_match( '/\A\d+\.\d+\.\d+\.\d+\z/D', $package['version_normalized'] ) ) {
				return $package['version_normalized'];
			}
		}
		return null;
	}

	private function read_keys( bool $forceRefresh ): array|WP_Error {
		try {
			$jwks = ( $this->key_source )( $forceRefresh );
		} catch ( Throwable $error ) {
			return $this->unavailable( 'keys_fetch' );
		}

		if ( $jwks instanceof WP_Error ) {
			return $this->unavailable( 'keys_fetch' );
		}
		if ( ! is_array( $jwks ) ) {
			return $this->unavailable( 'keys_fetch' );
		}

		return $jwks;
	}

	private function filter_jwks( array $jwks ): array|WP_Error {
		if ( 1 !== count( $jwks ) || ! isset( $jwks['keys'] ) || ! is_array( $jwks['keys'] ) || count( $jwks['keys'] ) < 1 || count( $jwks['keys'] ) > 20 || ! $this->is_list( $jwks['keys'] ) ) {
			return $this->unavailable( 'keys_format' );
		}

		$seenKids = array();
		$filtered = array();
		foreach ( $jwks['keys'] as $key ) {
			if ( ! is_array( $key ) ) {
				return $this->unavailable( 'keys_format' );
			}

			if ( isset( $key['kid'] ) && is_string( $key['kid'] ) && '' !== $key['kid'] ) {
				if ( isset( $seenKids[ $key['kid'] ] ) ) {
					return $this->unavailable( 'keys_format' );
				}
				$seenKids[ $key['kid'] ] = true;
			}

			if ( ! isset( $key['kty'] ) || 'RSA' !== $key['kty'] || ! isset( $key['kid'], $key['n'], $key['e'] ) || ! is_string( $key['kid'] ) || '' === $key['kid'] || strlen( $key['kid'] ) > 200 || ! is_string( $key['n'] ) || '' === $key['n'] || ! is_string( $key['e'] ) || '' === $key['e'] ) {
				continue;
			}
			if ( array_key_exists( 'alg', $key ) && ( ! is_string( $key['alg'] ) || 'RS256' !== $key['alg'] ) ) {
				continue;
			}
			if ( array_key_exists( 'use', $key ) && ( ! is_string( $key['use'] ) || 'sig' !== $key['use'] ) ) {
				continue;
			}

			try {
				$parsed = JWK::parseKey( $key, 'RS256' );
			} catch ( Throwable $error ) {
				continue;
			}
			if ( null === $parsed ) {
				continue;
			}

			$details = openssl_pkey_get_details( $parsed->getKeyMaterial() );
			if ( ! is_array( $details ) || ( $details['type'] ?? null ) !== OPENSSL_KEYTYPE_RSA || ( $details['bits'] ?? 0 ) < 2048 ) {
				continue;
			}

			$filtered[] = array(
				'kty' => 'RSA',
				'kid' => $key['kid'],
				'n'   => $key['n'],
				'e'   => $key['e'],
				'alg' => 'RS256',
			);
		}

		return array( 'keys' => $filtered );
	}

	private function parse_key_set( array $jwks ): array|WP_Error {
		if ( empty( $jwks['keys'] ) ) {
			return $this->invalid( 'keys_empty' );
		}

		try {
			return JWK::parseKeySet( $jwks, 'RS256' );
		} catch ( Throwable $error ) {
			return $this->unavailable( 'keys_parse' );
		}
	}

	private function jwks_has_kid( array $jwks, string $kid ): bool {
		foreach ( $jwks['keys'] as $key ) {
			if ( isset( $key['kid'] ) && $key['kid'] === $kid ) {
				return true;
			}
		}
		return false;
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

	private function project_claims( stdClass $claims, string $nonce ): array|WP_Error {
		if ( ! isset( $claims->iss ) || ! is_string( $claims->iss ) || ! in_array( $claims->iss, array( 'accounts.google.com', 'https://accounts.google.com' ), true ) ) {
			return $this->invalid( 'iss' );
		}
		if ( ! isset( $claims->sub ) || ! is_string( $claims->sub ) || strlen( $claims->sub ) > 255 || 1 !== preg_match( '/^[\x20-\x7E]+$/D', $claims->sub ) || '' === trim( $claims->sub ) ) {
			return $this->invalid( 'sub' );
		}
		if ( ! $this->valid_audience( $claims ) ) {
			return $this->invalid( 'aud' );
		}

		$now = $this->current_time();
		if ( null === $now ) {
			return $this->unavailable( 'clock' );
		}
		if ( ! isset( $claims->exp, $claims->iat ) || ! is_int( $claims->exp ) || ! is_int( $claims->iat ) || $claims->exp <= $now || $claims->iat > $now + self::CLOCK_LEEWAY || $claims->iat <= 0 || $claims->exp <= $claims->iat ) {
			return $this->invalid( 'time' );
		}
		if ( property_exists( $claims, 'nbf' ) && ( ! is_int( $claims->nbf ) || $claims->nbf > $now + self::CLOCK_LEEWAY ) ) {
			return $this->invalid( 'nbf' );
		}
		if ( ! isset( $claims->nonce ) || ! is_string( $claims->nonce ) || ! hash_equals( $nonce, $claims->nonce ) ) {
			return $this->invalid( 'nonce' );
		}

		if ( ! isset( $claims->email ) || ! is_string( $claims->email ) || strlen( $claims->email ) > 254 || ! function_exists( 'is_email' ) || ! is_email( $claims->email ) || ! isset( $claims->email_verified ) || true !== $claims->email_verified ) {
			return $this->invalid( 'email' );
		}

		$hd = isset( $claims->hd ) && is_string( $claims->hd ) ? $claims->hd : '';
		// Google is authoritative for Gmail, and for a Workspace address on the organisation's own domain.
		$emailAuthoritative = $this->is_gmail_address( $claims->email ) || ( $this->is_valid_domain( $hd ) && 0 === strcasecmp( $this->email_domain( $claims->email ), $hd ) );
		$name              = isset( $claims->name ) && is_string( $claims->name ) ? $this->sanitize_display_name( $claims->name ) : '';

		return array(
			'issuer'            => 'https://accounts.google.com',
			'subject'           => $claims->sub,
			'email'             => $claims->email,
			'email_authoritative' => $emailAuthoritative,
			'display_name'      => $name,
			'expires_at'        => $claims->exp,
		);
	}

	private function valid_audience( stdClass $claims ): bool {
		if ( ! property_exists( $claims, 'aud' ) ) {
			return false;
		}

		$multiple = false;
		if ( is_string( $claims->aud ) ) {
			if ( $claims->aud !== $this->client_id ) {
				return false;
			}
		} elseif ( is_array( $claims->aud ) && count( $claims->aud ) > 0 && $this->is_list( $claims->aud ) ) {
			$multiple = count( $claims->aud ) > 1;
			$containsClient = false;
			foreach ( $claims->aud as $audience ) {
				if ( ! is_string( $audience ) || '' === $audience ) {
					return false;
				}
				if ( $audience === $this->client_id ) {
					$containsClient = true;
				}
			}
			if ( ! $containsClient ) {
				return false;
			}
		} else {
			return false;
		}

		if ( property_exists( $claims, 'azp' ) && ( ! is_string( $claims->azp ) || $claims->azp !== $this->client_id ) ) {
			return false;
		}
		return ! $multiple || ( isset( $claims->azp ) && $claims->azp === $this->client_id );
	}

	private function current_time(): ?int {
		try {
			$now = null === $this->clock ? time() : ( $this->clock )();
		} catch ( Throwable $error ) {
			return null;
		}
		return is_int( $now ) ? $now : null;
	}

	private function is_gmail_address( string $email ): bool {
		return in_array( strtolower( $this->email_domain( $email ) ), array( 'gmail.com', 'googlemail.com' ), true );
	}

	private function email_domain( string $email ): string {
		$at = strrpos( $email, '@' );
		return false === $at ? '' : substr( $email, $at + 1 );
	}

	private function is_valid_domain( string $domain ): bool {
		if ( '' === $domain || strlen( $domain ) > 253 || false !== strpbrk( $domain, "\r\n\t /\\:@" ) ) {
			return false;
		}
		return false !== filter_var( $domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME );
	}

	private function sanitize_display_name( string $name ): string {
		$name = strip_tags( $name );
		if ( 1 !== preg_match( '//u', $name ) ) {
			return '';
		}
		$name = preg_replace( '/[\x00-\x1F\x7F]/u', '', $name );
		if ( ! is_string( $name ) ) {
			return '';
		}
		$name = trim( $name );
		if ( '' === $name ) {
			return '';
		}

		if ( 1 === preg_match( '/^.{0,200}/us', $name, $matches ) ) {
			return $matches[0];
		}
		return '';
	}

	/** The reason is a fixed code naming the failed check, for the exchange log; it never carries token content. */
	private function invalid( string $reason ): WP_Error {
		return new WP_Error(
			'google_identity_invalid',
			'Google identity token is invalid.',
			array( 'status' => 401, 'reason' => $reason )
		);
	}

	private function unavailable( string $reason ): WP_Error {
		return new WP_Error(
			'google_identity_unavailable',
			'Google identity verification is temporarily unavailable.',
			array( 'status' => 503, 'reason' => $reason )
		);
	}
}
