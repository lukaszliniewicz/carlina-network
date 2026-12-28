<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one-time link of an e-mail challenge. The token is random and mailed once; only its SHA-256 hash and its expiry
 * are stored. The Google address challenge and the sign-up address confirmation both use it.
 */
final class IARF_Email_Challenge {
	/** A token is 32 random bytes in URL-safe base64 without padding. */
	public static function token(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	/** @return array{hash:string,expires_at:int} */
	public static function record( string $token, int $expires_at ): array {
		return [ 'hash' => hash( 'sha256', $token ), 'expires_at' => $expires_at ];
	}

	/** Whether the token is well formed, unexpired and the one stored in the record. */
	public static function accepts( string $token, mixed $record, int $now ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_-]{43}\z/D', $token )
			&& is_array( $record ) && is_string( $record['hash'] ?? null ) && is_int( $record['expires_at'] ?? null )
			&& $record['expires_at'] > $now
			&& hash_equals( $record['hash'], hash( 'sha256', $token ) );
	}
}
