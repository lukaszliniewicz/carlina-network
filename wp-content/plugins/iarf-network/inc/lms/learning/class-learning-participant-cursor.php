<?php
/**
 * Learning participant cursor codec.
 *
 * @package IARF\Network
 */
// phpcs:ignoreFile WordPress.Files.FileName.InvalidClassFileName -- The integration contract fixes this class file path.
declare( strict_types = 1 );

/** Authenticated, context-bound pagination cursors for learning participants. */
final class IARF_LMS_Learning_Participant_Cursor {
	private const TTL        = 1800;
	private const PREFIX     = 'p1.';
	private const HKDF_INFO  = 'iarf/lms/participants/cursor/v1';
	private const AAD_PREFIX = "iarf/lms/participants/cursor/v1\0";

	/**
	 * Clock callback returning a Unix timestamp.
	 *
	 * @var Closure|null
	 */
	private ?Closure $clock;

	/**
	 * Create a cursor codec.
	 *
	 * @param callable|null $clock Optional callback returning a Unix timestamp.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock = null === $clock ? null : Closure::fromCallable( $clock );
	}

	/**
	 * Encrypt a validated participant position.
	 *
	 * @param array  $position Exact ID and value fields for the next row.
	 * @param string $binding  Opaque context digest authenticated with the token.
	 * @return string|WP_Error Encoded token or a safe error.
	 */
	public function encode( array $position, string $binding ): string|WP_Error {
		if ( ! $this->valid_position( $position ) || '' === $binding ) {
			return $this->invalid();
		}

		try {
			$now = $this->now();
			if ( $now > PHP_INT_MAX - self::TTL ) {
				return $this->unavailable();
			}

			if ( ! function_exists( 'wp_json_encode' ) ) {
				return $this->unavailable();
			}

			$plaintext = wp_json_encode(
				array(
					'v'        => 1,
					'exp'      => $now + self::TTL,
					'position' => $position,
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			if ( ! is_string( $plaintext ) ) {
				return $this->unavailable();
			}

			$iv  = random_bytes( 12 );
			$tag = '';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- OpenSSL warnings can expose provider details; callers receive a safe WP_Error.
			$ciphertext = @openssl_encrypt(
				$plaintext,
				'aes-256-gcm',
				$this->key(),
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				$this->aad( $binding ),
				16
			);
			if ( ! is_string( $ciphertext ) || 16 !== strlen( $tag ) ) {
				return $this->unavailable();
			}

			$token = self::PREFIX . self::base64url_encode( $iv . $tag . $ciphertext );
			return strlen( $token ) <= 8192 ? $token : $this->unavailable();
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	/**
	 * Decrypt a cursor and return its inner position.
	 *
	 * @param mixed  $token   Supplied encoded cursor.
	 * @param string $binding Opaque context digest expected for this cursor.
	 * @return array|WP_Error|null Position, safe error, or null when no cursor was supplied.
	 */
	public function decode( $token, string $binding ): array|WP_Error|null {
		if ( null === $token || '' === $token ) {
			return null;
		}
		if ( ! is_string( $token ) || strlen( $token ) > 8192 || '' === $binding || ! str_starts_with( $token, self::PREFIX ) ) {
			return $this->invalid();
		}

		$encoded = substr( $token, strlen( self::PREFIX ) );
		if ( '' === $encoded || 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/D', $encoded ) || 1 === strlen( $encoded ) % 4 ) {
			return $this->invalid();
		}

		$padding = ( 4 - strlen( $encoded ) % 4 ) % 4;
		$base64  = strtr( $encoded, '-_', '+/' ) . str_repeat( '=', $padding );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Strict base64url decoding is required by the cursor token format.
		$bytes = base64_decode( $base64, true );
		if ( ! is_string( $bytes ) || self::base64url_encode( $bytes ) !== $encoded || strlen( $bytes ) < 29 ) {
			return $this->invalid();
		}

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- OpenSSL warnings can expose provider details; callers receive a safe WP_Error.
			$plaintext = @openssl_decrypt(
				substr( $bytes, 28 ),
				'aes-256-gcm',
				$this->key(),
				OPENSSL_RAW_DATA,
				substr( $bytes, 0, 12 ),
				substr( $bytes, 12, 16 ),
				$this->aad( $binding )
			);
			if ( ! is_string( $plaintext ) ) {
				return $this->invalid();
			}

			try {
				$envelope = json_decode( $plaintext, false, 16, JSON_THROW_ON_ERROR );
			} catch ( JsonException $error ) {
				return $this->invalid();
			}
			if ( ! $envelope instanceof stdClass ) {
				return $this->invalid();
			}

			$envelope_values = get_object_vars( $envelope );
			if ( ! $this->has_exact_keys( $envelope_values, array( 'v', 'exp', 'position' ) )
				|| ! is_int( $envelope_values['v'] )
				|| 1 !== $envelope_values['v']
				|| ! is_int( $envelope_values['exp'] )
				|| ! $envelope_values['position'] instanceof stdClass
			) {
				return $this->invalid();
			}

			$position = get_object_vars( $envelope_values['position'] );
			if ( ! $this->valid_position( $position ) ) {
				return $this->invalid();
			}

			$now = $this->now();
			if ( $now > PHP_INT_MAX - self::TTL ) {
				return $this->unavailable();
			}
			if ( $envelope_values['exp'] <= $now || $envelope_values['exp'] > $now + self::TTL ) {
				return $this->invalid();
			}

			return $position;
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	/**
	 * Check the exact cursor position shape and bounds.
	 *
	 * @param array $position Candidate position.
	 * @return bool Whether the position is valid.
	 */
	private function valid_position( array $position ): bool {
		return $this->has_exact_keys( $position, array( 'id', 'value' ) )
			&& is_int( $position['id'] )
			&& $position['id'] > 0
			&& is_string( $position['value'] )
			&& strlen( $position['value'] ) <= 2048;
	}

	/**
	 * Check that an array contains exactly the requested keys.
	 *
	 * @param array $value Candidate fields.
	 * @param array $keys  Required field names.
	 * @return bool Whether the key sets match.
	 */
	private function has_exact_keys( array $value, array $keys ): bool {
		if ( count( $value ) !== count( $keys ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Derive the cursor encryption key from the WordPress auth salt.
	 *
	 * @return string Derived AES-256 key.
	 * @throws RuntimeException When the required crypto environment is unavailable.
	 */
	private function key(): string {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_decrypt' )
			|| ! function_exists( 'openssl_get_cipher_methods' ) || ! function_exists( 'hash_hkdf' )
			|| ! function_exists( 'wp_salt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true )
		) {
			throw new RuntimeException();
		}

		$salt = wp_salt( 'auth' );
		if ( strlen( $salt ) < 32 ) {
			throw new RuntimeException();
		}

		$key = hash_hkdf( 'sha256', $salt, 32, self::HKDF_INFO );
		if ( 32 !== strlen( $key ) ) {
			throw new RuntimeException();
		}
		return $key;
	}

	/**
	 * Read and validate the configured clock.
	 *
	 * @return int Unix timestamp.
	 * @throws RuntimeException When the clock does not return an integer.
	 */
	private function now(): int {
		$now = null === $this->clock ? time() : ( $this->clock )();
		if ( ! is_int( $now ) ) {
			throw new RuntimeException();
		}
		return $now;
	}

	/**
	 * Build authenticated data for this cursor domain and context.
	 *
	 * @param string $binding Opaque context digest.
	 * @return string Authenticated additional data.
	 */
	private function aad( string $binding ): string {
		return self::AAD_PREFIX . $binding;
	}

	/**
	 * Encode binary data as unpadded canonical base64url.
	 *
	 * @param string $bytes Binary input.
	 * @return string Base64url output.
	 */
	private static function base64url_encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url is the cursor token transport encoding.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Create a generic invalid-cursor error.
	 *
	 * @return WP_Error Safe client error.
	 */
	private function invalid(): WP_Error {
		return new WP_Error( 'learning_cursor_invalid', 'Learning participant cursor is invalid or expired.', array( 'status' => 400 ) );
	}

	/**
	 * Create a generic unavailable-cursor error.
	 *
	 * @return WP_Error Safe server error.
	 */
	private function unavailable(): WP_Error {
		return new WP_Error( 'learning_cursor_unavailable', 'Learning participant pagination is unavailable.', array( 'status' => 503 ) );
	}
}
