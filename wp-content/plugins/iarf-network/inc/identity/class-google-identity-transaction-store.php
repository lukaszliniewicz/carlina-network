<?php
declare( strict_types = 1 );

require_once __DIR__ . '/class-email-challenge.php';

/** Encrypted, browser-bound, raw-value CAS transactions in non-autoloaded options. */
final class IARF_Google_Identity_Transaction_Store {
	private const PREFIX = 'iarf_google_tx_v1_';
	private const PHASES = [ 'authorization', 'exchanging', 'enrollment', 'email_challenge', 'completion', 'completing', 'submitting', 'finished', 'failed' ];
	public function __construct( private ?object $database = null, private $salt = null, private $clock = null ) {}

	public static function random(): string {
		return IARF_Email_Challenge::token();
	}

	public function create( array $payload, int $ttl ): array|WP_Error {
		try {
			$id = self::random();
			$record = $this->record( $payload, $ttl );
			if ( $record instanceof WP_Error ) { return $record; }
			$raw = $this->encrypt( $id, $record );
			$db = $this->db();
			$name = $this->name( $id );
			return $this->quiet( $db, function() use ( $db, $name, $raw, $id, $record ) {
				$count = $db->query( $db->prepare( "INSERT IGNORE INTO {$db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $name, $raw ) );
				return 1 === $count && '' === $db->last_error && $this->raw( $db, $name ) === $raw ? [ 'id' => $id, 'revision' => $record['revision'] ] : $this->unavailable();
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function read( string $id, string $browser_secret ): array|WP_Error {
		try {
			$db = $this->db();
			return $this->quiet( $db, function() use ( $db, $id, $browser_secret ) {
				$raw = $this->raw( $db, $this->name( $id ) );
				return null === $raw ? $this->invalid() : $this->decode_bound( $id, $browser_secret, $raw );
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function replace( string $id, string $browser_secret, string $expected_revision, array $payload, int $ttl ): array|WP_Error {
		try {
			$db = $this->db();
			return $this->quiet( $db, function() use ( $db, $id, $browser_secret, $expected_revision, $payload, $ttl ) {
				$name = $this->name( $id );
				$old = $this->raw( $db, $name );
				if ( null === $old ) { return $this->invalid(); }
				$current = $this->decode_bound( $id, $browser_secret, $old );
				if ( $current instanceof WP_Error ) { return $current; }
				if ( ! hash_equals( $current['revision'], $expected_revision ) ) { return $this->conflict(); }
				if ( ( $payload['browser_secret_hash'] ?? null ) !== $current['browser_secret_hash'] ) { return $this->invalid(); }
				$record = $this->record( $payload, $ttl );
				if ( $record instanceof WP_Error ) { return $record; }
				$raw = $this->encrypt( $id, $record );
				$count = $db->query( $db->prepare( "UPDATE {$db->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $raw, $name, $old ) );
				if ( '' !== $db->last_error ) { return $this->unavailable(); }
				if ( 1 !== $count ) { return $this->conflict(); }
				$this->clear_cache( $name );
				return $this->raw( $db, $name ) === $raw ? [ 'id' => $id, 'revision' => $record['revision'] ] : $this->unavailable();
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	public function delete( string $id, string $browser_secret, string $expected_revision ): true|WP_Error {
		try {
			$db = $this->db();
			return $this->quiet( $db, function() use ( $db, $id, $browser_secret, $expected_revision ) {
				$name = $this->name( $id ); $raw = $this->raw( $db, $name );
				if ( null === $raw ) { return $this->invalid(); }
				$current = $this->decode_bound( $id, $browser_secret, $raw );
				if ( $current instanceof WP_Error ) { return $current; }
				if ( ! hash_equals( $current['revision'], $expected_revision ) ) { return $this->conflict(); }
				$count = $db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name=%s AND BINARY option_value=BINARY %s", $name, $raw ) );
				$this->clear_cache( $name );
				return '' === $db->last_error && 1 === $count && null === $this->raw( $db, $name ) ? true : $this->conflict();
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	/** Explicit maintenance only. Walk at most 50 ciphertext rows per invocation. */
	public function purge_expired( string $after = '', int $limit = 25 ): array|WP_Error {
		try {
			$db = $this->db(); $limit = max( 1, min( 50, $limit ) );
			if ( '' !== $after && 1 !== preg_match( '/\Aiarf_google_tx_v1_[a-f0-9]{64}\z/D', $after ) ) { return $this->invalid(); }
			return $this->quiet( $db, function() use ( $db, $after, $limit ) {
				if ( ! function_exists( 'openssl_decrypt' ) ) { return $this->unavailable(); }
				$this->key(); // Unavailable crypto must not be mistaken for invalid stored ciphertext.
				$rows = $db->get_results( $db->prepare( "SELECT option_name,option_value FROM {$db->options} WHERE option_name LIKE %s AND option_name>%s ORDER BY option_name LIMIT %d", $db->esc_like( self::PREFIX ) . '%', $after, $limit ), ARRAY_A );
				if ( '' !== $db->last_error || ! is_array( $rows ) ) { return $this->unavailable(); }
				$deleted = 0; $cursor = $after;
				foreach ( $rows as $row ) {
					$cursor = $row['option_name'];
					// AAD uses the stored handle hash so maintenance need not know browser handles.
					$record = $this->decrypt_name( $cursor, $row['option_value'] );
					if ( ! $record instanceof WP_Error && ( $record['expires_at'] ?? PHP_INT_MAX ) > $this->now() ) { continue; }
					$n = $db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name=%s AND BINARY option_value=BINARY %s", $cursor, $row['option_value'] ) );
					if ( '' !== $db->last_error ) { return $this->unavailable(); }
					$deleted += (int) $n; $this->clear_cache( $cursor );
				}
				return [ 'deleted' => $deleted, 'cursor' => count( $rows ) === $limit ? $cursor : '' ];
			} );
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}

	private function record( array $payload, int $ttl ): array|WP_Error {
		if ( $ttl < 1 || $ttl > 3600 || ! in_array( $payload['phase'] ?? null, self::PHASES, true ) || ! is_string( $payload['browser_secret_hash'] ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $payload['browser_secret_hash'] ) ) { return $this->invalid(); }
		$payload['expires_at'] = $this->now() + $ttl;
		$payload['revision'] = bin2hex( random_bytes( 32 ) );
		return $payload;
	}
	private function decode_bound( string $id, string $secret, string $raw ): array|WP_Error {
		$payload = $this->decrypt_name( $this->name( $id ), $raw );
		if ( $payload instanceof WP_Error || ! is_string( $payload['revision'] ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $payload['revision'] ) || ! is_int( $payload['expires_at'] ?? null ) || $payload['expires_at'] <= $this->now() || ! in_array( $payload['phase'] ?? null, self::PHASES, true ) || ! is_string( $payload['browser_secret_hash'] ?? null ) || 1 !== preg_match( '/\A[A-Za-z0-9_-]{43}\z/D', $secret ) || ! hash_equals( $payload['browser_secret_hash'], hash( 'sha256', $secret ) ) ) { return $this->invalid(); }
		return $payload;
	}
	private function encrypt( string $id, array $record ): string {
		$json = json_encode( $record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		if ( strlen( $json ) > 131072 ) { throw new RuntimeException(); }
		$iv = random_bytes( 12 ); $tag = '';
		$cipher = openssl_encrypt( $json, 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag, $this->name( $id ), 16 );
		if ( false === $cipher || 16 !== strlen( $tag ) ) { throw new RuntimeException(); }
		return 'v1.' . base64_encode( $iv . $tag . $cipher );
	}
	private function decrypt_name( string $name, string $raw ): array|WP_Error {
		if ( ! str_starts_with( $raw, 'v1.' ) || strlen( $raw ) > 180000 ) { return $this->invalid(); }
		$bytes = base64_decode( substr( $raw, 3 ), true );
		if ( false === $bytes || strlen( $bytes ) < 29 ) { return $this->invalid(); }
		$json = openssl_decrypt( substr( $bytes, 28 ), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr( $bytes, 0, 12 ), substr( $bytes, 12, 16 ), $name );
		if ( false === $json ) { return $this->invalid(); }
		try { $value = json_decode( $json, true, 64, JSON_THROW_ON_ERROR ); } catch ( Throwable $error ) { return $this->invalid(); }
		return is_array( $value ) ? $value : $this->invalid();
	}
	private function key(): string {
		if ( ! function_exists( 'openssl_encrypt' ) || ! in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) { throw new RuntimeException(); }
		$salt = null === $this->salt ? wp_salt( 'auth' ) : ( $this->salt )();
		if ( ! is_string( $salt ) || strlen( $salt ) < 32 ) { throw new RuntimeException(); }
		return hash_hkdf( 'sha256', $salt, 32, 'iarf/google/transaction/v1' );
	}
	private function name( string $id ): string {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{43}\z/D', $id ) ) { throw new RuntimeException(); }
		return self::PREFIX . hash( 'sha256', $id );
	}
	private function db(): object {
		$db = $this->database ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $db ) || ! is_string( $db->options ?? null ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $db->options ) ) { throw new RuntimeException(); }
		return $db;
	}
	private function raw( object $db, string $name ): ?string {
		$db->last_error = ''; $value = $db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name=%s", $name ) );
		if ( '' !== $db->last_error || ( null !== $value && ! is_string( $value ) ) ) { throw new RuntimeException(); }
		return $value;
	}
	private function now(): int { return null === $this->clock ? time() : ( $this->clock )(); }
	private function quiet( object $db, callable $callback ): mixed {
		$before = $db->suppress_errors( true );
		try { $db->last_error = ''; return $callback(); } finally { $db->suppress_errors( $before ); }
	}
	private function clear_cache( string $name ): void { if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( $name, 'options' ); wp_cache_delete( 'notoptions', 'options' ); } }
	private function invalid(): WP_Error { return new WP_Error( 'google_identity_transaction_invalid', 'Identity transaction is invalid or expired.', [ 'status' => 401 ] ); }
	private function conflict(): WP_Error { return new WP_Error( 'google_identity_conflict', 'Identity transaction has changed.', [ 'status' => 409 ] ); }
	private function unavailable(): WP_Error { return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] ); }
}
