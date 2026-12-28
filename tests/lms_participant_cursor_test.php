<?php
/**
 * Learning participant cursor codec tests using native OpenSSL.
 *
 * @package IARF\Network\Tests
 */
// phpcs:ignoreFile WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- These exact paths are fixed by the integration and test contracts.
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone tests define the minimal WordPress shims they need.
declare( strict_types = 1 );

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal error value used by this standalone test.
	 */
	final class WP_Error {
		/**
		 * Error code.
		 *
		 * @var string
		 */
		private string $code;
		/**
		 * Error message.
		 *
		 * @var string
		 */
		private string $message;
		/**
		 * Error data.
		 *
		 * @var array
		 */
		private array $data;

		/**
		 * Create a test error value.
		 *
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 * @param array  $data    Error data.
		 */
		public function __construct( string $code = '', string $message = '', array $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		/**
		 * Read the error code.
		 *
		 * @return string Error code.
		 */
		public function get_error_code(): string {
			return $this->code;
		}

		/**
		 * Read the error message.
		 *
		 * @return string Error message.
		 */
		public function get_error_message(): string {
			return $this->message;
		}

		/**
		 * Read the error data.
		 *
		 * @return array Error data.
		 */
		public function get_error_data(): array {
			return $this->data;
		}
	}
}

$GLOBALS['participant_cursor_salt'] = 'synthetic-private-auth-salt-for-cursor-tests';

if ( ! function_exists( 'wp_salt' ) ) {
	/**
	 * Supply a mutable test auth salt.
	 *
	 * @param string $scheme Salt scheme.
	 * @return string Test auth salt.
	 * @throws RuntimeException When the requested scheme is not auth.
	 */
	function wp_salt( string $scheme ): string {
		if ( 'auth' !== $scheme ) {
			throw new RuntimeException( 'Unexpected salt scheme.' );
		}
		return $GLOBALS['participant_cursor_salt'];
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Supply JSON encoding for the standalone runtime test.
	 *
	 * @param mixed $value   Value to encode.
	 * @param int   $options Encoding options.
	 * @param int   $depth   Maximum encoding depth.
	 * @return string|false JSON text or failure.
	 */
	function wp_json_encode( $value, int $options = 0, int $depth = 512 ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This is a standalone shim for WordPress wp_json_encode().
		return json_encode( $value, $options | JSON_THROW_ON_ERROR, $depth );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-participant-cursor.php';

$assertions   = 0;
$assert       = static function ( bool $condition, string $message ) use ( &$assertions ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception is a local CLI test failure, not rendered output.
		throw new RuntimeException( $message );
	}
	++$assertions;
};
$assert_error = static function ( $result, string $code, int $status, string $message ) use ( $assert ): void {
	$assert( $result instanceof WP_Error, $message . ': result was not a WP_Error' );
	$assert( $code === $result->get_error_code(), $message . ': wrong error code' );
	$assert( $status === ( $result->get_error_data()['status'] ?? null ), $message . ': wrong HTTP status' );
};
$seal         = static function ( array $envelope, string $binding ): string {
	$plaintext = wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	if ( ! is_string( $plaintext ) ) {
		throw new RuntimeException( 'Test envelope encoding failed.' );
	}
	$iv         = random_bytes( 12 );
	$tag        = '';
	$key        = hash_hkdf( 'sha256', $GLOBALS['participant_cursor_salt'], 32, 'iarf/lms/participants/cursor/v1' );
	$ciphertext = openssl_encrypt(
		$plaintext,
		'aes-256-gcm',
		$key,
		OPENSSL_RAW_DATA,
		$iv,
		$tag,
		"iarf/lms/participants/cursor/v1\0" . $binding,
		16
	);
	if ( ! is_string( $ciphertext ) || 16 !== strlen( $tag ) ) {
		throw new RuntimeException( 'OpenSSL could not seal a test envelope.' );
	}
	$bytes = $iv . $tag . $ciphertext;
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url is required to construct authenticated test cursors.
	return 'p1.' . rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
};
$pack_bytes   = static function ( string $bytes ): string {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url is required to build tampered test cursors.
	return 'p1.' . rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
};

$now      = 2_000_000_000;
$clock    = static function () use ( &$now ): int {
	return $now;
};
$cursor   = new IARF_LMS_Learning_Participant_Cursor( $clock );
$binding  = hash( 'sha256', 'course=77|user=41|sort=last_activity' );
$position = array(
	'id'    => 821734915,
	'value' => 'opaque-participant-position-value',
);
$token    = $cursor->encode( $position, $binding );
$assert( is_string( $token ), 'A valid position should encode.' );
$assert( str_starts_with( $token, 'p1.' ) && ! str_contains( $token, '=' ), 'Tokens use the p1 prefix and unpadded base64url.' );
$assert( ! str_contains( $token, (string) $position['id'] ) && ! str_contains( $token, $position['value'] ), 'The token does not expose the raw position.' );
$assert( $position === $cursor->decode( $token, $binding ), 'A valid position round-trips with the same types and values.' );
$token_repeat = $cursor->encode( $position, $binding );
$assert( is_string( $token_repeat ) && $token !== $token_repeat, 'Fresh IVs make repeated encodings distinct.' );
$assert( $position === $cursor->decode( $token_repeat, $binding ), 'A randomized token remains decodable.' );

$empty_value_position = array(
	'id'    => PHP_INT_MAX,
	'value' => '',
);
$empty_value_token    = $cursor->encode( $empty_value_position, $binding );
$assert( is_string( $empty_value_token ), 'An empty value and maximum positive integer ID are valid.' );
$assert( $empty_value_position === $cursor->decode( $empty_value_token, $binding ), 'Empty string and integer ID types are preserved.' );
$assert( null === $cursor->decode( null, $binding ) && null === $cursor->decode( '', $binding ), 'Null and empty tokens mean no cursor.' );

$other_course_binding = hash( 'sha256', 'course=78|user=41|sort=last_activity' );
$other_user_binding   = hash( 'sha256', 'course=77|user=42|sort=last_activity' );
$assert_error( $cursor->decode( $token, $other_course_binding ), 'learning_cursor_invalid', 400, 'A cursor is bound to its course context' );
$assert_error( $cursor->decode( $token, $other_user_binding ), 'learning_cursor_invalid', 400, 'A cursor is bound to its user context' );
$assert_error( $cursor->decode( $token, '' ), 'learning_cursor_invalid', 400, 'An empty binding is rejected' );

// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The test inspects real token bytes before tampering with authenticated fields.
$payload = base64_decode( strtr( substr( $token, 3 ), '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( substr( $token, 3 ) ) % 4 ) % 4 ), true );
$assert( is_string( $payload ) && strlen( $payload ) > 32, 'The generated token contains a complete GCM payload.' );
foreach ( array( 0, 12, 28 ) as $offset ) {
	$tampered            = $payload;
	$tampered[ $offset ] = chr( ord( $tampered[ $offset ] ) ^ 1 );
	$assert_error( $cursor->decode( $pack_bytes( $tampered ), $binding ), 'learning_cursor_invalid', 400, 'Tampered IV, tag, or ciphertext is rejected' );
}
$truncated = substr( $payload, 0, -4 );
$assert_error( $cursor->decode( $pack_bytes( $truncated ), $binding ), 'learning_cursor_invalid', 400, 'A truncated authenticated payload is rejected' );
$assert_error( $cursor->decode( 'p1.***', $binding ), 'learning_cursor_invalid', 400, 'Malformed base64url is rejected' );
$assert_error( $cursor->decode( 'p1.' . substr( $token, 3 ) . '=', $binding ), 'learning_cursor_invalid', 400, 'Padded base64url is rejected' );
$assert_error( $cursor->decode( 'q1.' . substr( $token, 3 ), $binding ), 'learning_cursor_invalid', 400, 'An unexpected token version is rejected' );
$assert_error( $cursor->decode( 'p1.' . str_repeat( 'A', 8190 ), $binding ), 'learning_cursor_invalid', 400, 'Tokens over 8192 bytes are rejected' );
$assert_error( $cursor->decode( 42, $binding ), 'learning_cursor_invalid', 400, 'A non-string token is rejected' );
$assert_error( $cursor->decode( false, $binding ), 'learning_cursor_invalid', 400, 'A boolean token is rejected' );
$assert_error( $cursor->decode( array(), $binding ), 'learning_cursor_invalid', 400, 'An array token is rejected' );

$canonical_source = null;
foreach ( array( $token, $empty_value_token ) as $candidate ) {
	$candidate_encoded = substr( $candidate, 3 );
	if ( 0 !== strlen( $candidate_encoded ) % 4 ) {
		$canonical_source = $candidate_encoded;
		break;
	}
}
$assert( is_string( $canonical_source ), 'A test token has unused base64url tail bits.' );
$alphabet      = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
$last_index    = strpos( $alphabet, substr( $canonical_source, -1 ) );
$changed_index = $last_index | 1;
$noncanonical  = substr( $canonical_source, 0, -1 ) . $alphabet[ $changed_index ];
$assert_error( $cursor->decode( 'p1.' . $noncanonical, $binding ), 'learning_cursor_invalid', 400, 'Noncanonical base64url tail bits are rejected' );

// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- This constructs a legacy plaintext token fixture that the codec must reject.
$old_json_token = 'p1.' . rtrim(
	strtr(
		base64_encode(
			wp_json_encode(
				array(
					'v'        => 1,
					'exp'      => $now + 1800,
					'position' => $position,
				)
			)
		),
		'+/',
		'-_'
	),
	'='
);
$assert_error( $cursor->decode( $old_json_token, $binding ), 'learning_cursor_invalid', 400, 'A base64 JSON payload without authenticated encryption is rejected' );

$malformed_envelopes = array(
	array(
		'v'        => '1',
		'exp'      => $now + 1800,
		'position' => $position,
	),
	array(
		'v'        => 1,
		'exp'      => (float) ( $now + 1800 ),
		'position' => $position,
	),
	array(
		'v'        => 1,
		'exp'      => $now + 1800,
		'position' => $position,
		'extra'    => true,
	),
	array(
		'v'        => 1,
		'exp'      => $now + 1800,
		'position' => array( 'id' => 1 ),
	),
	array(
		'v'        => 1,
		'exp'      => $now + 1800,
		'position' => array(
			'id'    => '1',
			'value' => 'name',
		),
	),
	array(
		'v'        => 1,
		'exp'      => $now + 1800,
		'position' => array(
			'id'    => 1,
			'value' => array( 'name' ),
		),
	),
	array(
		'v'        => 1,
		'exp'      => $now + 1800,
		'position' => array(
			'id'    => 1,
			'value' => str_repeat( 'x', 2049 ),
		),
	),
);
foreach ( $malformed_envelopes as $index => $envelope ) {
	$assert_error( $cursor->decode( $seal( $envelope, $binding ), $binding ), 'learning_cursor_invalid', 400, 'Malformed authenticated envelope ' . $index . ' is rejected' );
}

$future_token = $seal(
	array(
		'v'        => 1,
		'exp'      => $now + 1801,
		'position' => $position,
	),
	$binding
);
$assert_error( $cursor->decode( $future_token, $binding ), 'learning_cursor_invalid', 400, 'An authenticated expiration beyond the maximum TTL is rejected' );

$now += 1800;
$assert_error( $cursor->decode( $token, $binding ), 'learning_cursor_invalid', 400, 'A cursor expires at its exact expiration second' );
$now -= 1801;
$assert_error( $cursor->decode( $token, $binding ), 'learning_cursor_invalid', 400, 'A cursor more than 1800 seconds ahead of the clock is rejected' );
$now += 1801;

$invalid_positions = array(
	array(
		'id'    => 0,
		'value' => 'name',
	),
	array(
		'id'    => -1,
		'value' => 'name',
	),
	array(
		'id'    => '1',
		'value' => 'name',
	),
	array(
		'id'    => 1.0,
		'value' => 'name',
	),
	array(
		'id'    => 1,
		'value' => array( 'name' ),
	),
	array(
		'id'    => 1,
		'value' => str_repeat( 'x', 2049 ),
	),
	array(
		'id'    => 1,
		'value' => 'name',
		'extra' => true,
	),
	array( 'value' => 'name' ),
);
foreach ( $invalid_positions as $invalid_position ) {
	$assert_error( $cursor->encode( $invalid_position, $binding ), 'learning_cursor_invalid', 400, 'An invalid position is rejected before encoding' );
}

$oversized_encoded_value = $cursor->encode(
	array(
		'id'    => 1,
		'value' => str_repeat( "\0", 2048 ),
	),
	$binding
);
$assert_error( $oversized_encoded_value, 'learning_cursor_unavailable', 503, 'A valid value whose JSON escaping would exceed the token limit fails safely' );

$GLOBALS['participant_cursor_salt'] = 'different-valid-auth-salt-for-cursor-tests';
$assert_error( $cursor->decode( $token, $binding ), 'learning_cursor_invalid', 400, 'A different valid salt cannot decrypt the cursor' );
$GLOBALS['participant_cursor_salt'] = 'short-salt';
$assert_error( $cursor->encode( $position, $binding ), 'learning_cursor_unavailable', 503, 'A short auth salt makes encoding unavailable' );
$assert_error( $cursor->decode( $token, $binding ), 'learning_cursor_unavailable', 503, 'A short auth salt makes decoding unavailable' );
$GLOBALS['participant_cursor_salt'] = 'synthetic-private-auth-salt-for-cursor-tests';

$bad_clock_cursor = new IARF_LMS_Learning_Participant_Cursor(
	static function (): string {
		return 'not-an-integer';
	}
);
$assert_error( $bad_clock_cursor->encode( $position, $binding ), 'learning_cursor_unavailable', 503, 'A non-integer clock result makes encoding unavailable' );
$throwing_clock_cursor = new IARF_LMS_Learning_Participant_Cursor(
	static function (): int {
		throw new RuntimeException( 'Private clock failure.' );
	}
);
$clock_error           = $throwing_clock_cursor->encode( $position, $binding );
$assert_error( $clock_error, 'learning_cursor_unavailable', 503, 'A throwing clock makes encoding unavailable' );
$assert( 'Learning participant pagination is unavailable.' === $clock_error->get_error_message(), 'Unavailable errors do not expose internal failure details.' );

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- This is the plain CLI test result.
echo "PASS learning participant cursor ({$assertions} assertions)\n";
