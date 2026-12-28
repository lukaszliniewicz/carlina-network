<?php
declare( strict_types = 1 );

require_once dirname( __DIR__ ) . '/security/client-address.php';

/** One fixed-hour email/IP budget, acquired with raw-value SQL CAS. */
final class IARF_Google_Email_Challenge_Limiter {
	public function __construct( private ?object $database = null, private $clock = null ) {}
	public function acquire( string $email, string $ip ): true|WP_Error {
		return $this->acquire_bucket( 'email|' . strtolower( $email ) . '|' . iarf_rate_limit_address( $ip ), 3600, 5 );
	}

	/** Internal CAS budget shared by email delivery and transaction issuance. */
	public function acquire_bucket( string $bucket, int $window_seconds, int $limit ): true|WP_Error {
		if ( ! in_array( $window_seconds, [ 60, 3600 ], true ) || ! in_array( $limit, [ 5, 30, 120 ], true ) || '' === $bucket || strlen( $bucket ) > 512 ) { return $this->unavailable(); }
		try {
			$db = $this->database ?? ( $GLOBALS['wpdb'] ?? null );
			if ( ! is_object( $db ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $db->options ?? '' ) ) { return $this->unavailable(); }
			$salt = wp_salt( 'auth' ); if ( strlen( $salt ) < 32 ) { return $this->unavailable(); }
			$name = 'iarf_google_rate_v1_' . $window_seconds . '_' . hash_hmac( 'sha256', $window_seconds . '|' . $limit . '|' . $bucket, $salt );
			$hour = intdiv( null === $this->clock ? time() : ( $this->clock )(), $window_seconds );
			$before = $db->suppress_errors( true );
			try {
				$db->last_error = '';
				$old = $db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name=%s", $name ) );
				if ( '' !== $db->last_error ) { return $this->unavailable(); }
				$count = 0;
				if ( null !== $old ) {
					if ( ! is_string( $old ) || 1 !== preg_match( '/\A([0-9]+):([0-9]+)\z/D', $old, $parts ) ) { return $this->unavailable(); }
					if ( (int) $parts[2] < 1 || (int) $parts[2] > $limit ) { return $this->unavailable(); }
					if ( (int) $parts[1] > $hour ) { return $this->limited(); }
					if ( (int) $parts[1] === $hour ) { $count = (int) $parts[2]; }
				}
				if ( $count >= $limit ) { return $this->limited(); }
				$next = $hour . ':' . ( $count + 1 );
				$sql = null === $old ? $db->prepare( "INSERT IGNORE INTO {$db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $name, $next ) : $db->prepare( "UPDATE {$db->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $next, $name, $old );
				$changed = $db->query( $sql );
				if ( '' !== $db->last_error ) { return $this->unavailable(); }
				if ( 1 !== $changed ) { return $this->limited(); }
				$readback = $db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name=%s", $name ) );
				return '' === $db->last_error && $next === $readback ? true : $this->unavailable();
			} finally { $db->suppress_errors( $before ); }
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}
	/** Explicit bounded maintenance; current/previous windows are retained. */
	public function purge_expired( string $after = '', int $limit = 25 ): array|WP_Error {
		$pattern = '^iarf_google_rate_v1_(60|3600)_[a-f0-9]{64}$';
		if ( '' !== $after && 1 !== preg_match( '/' . $pattern . '/D', $after ) ) { return $this->unavailable(); }
		try {
			$db = $this->database ?? ( $GLOBALS['wpdb'] ?? null );
			if ( ! is_object( $db ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $db->options ?? '' ) ) { return $this->unavailable(); }
			$limit = max( 1, min( 50, $limit ) ); $now = null === $this->clock ? time() : ( $this->clock )();
			$before = $db->suppress_errors( true );
			try {
				$db->last_error = '';
				$rows = $db->get_results( $db->prepare( "SELECT option_name,option_value FROM {$db->options} WHERE option_name REGEXP %s AND option_name>%s ORDER BY option_name LIMIT %d", $pattern, $after, $limit ), ARRAY_A );
				if ( '' !== $db->last_error || ! is_array( $rows ) ) { return $this->unavailable(); }
				$deleted = 0; $cursor = $after;
				foreach ( $rows as $row ) {
					$name = $row['option_name'] ?? null; $raw = $row['option_value'] ?? null;
					if ( ! is_string( $name ) || 1 !== preg_match( '/' . $pattern . '/D', $name, $parts ) || ! is_string( $raw ) ) { return $this->unavailable(); }
					$cursor = $name; $window = (int) $parts[1]; $current = intdiv( $now, $window );
					$epoch = $this->counter_epoch( $raw, $window );
					if ( null === $epoch ) { return $this->unavailable(); }
					if ( $epoch >= $current - 1 ) { continue; }
					$n = $db->query( $db->prepare( "DELETE FROM {$db->options} WHERE option_name=%s AND BINARY option_value=BINARY %s", $name, $raw ) );
					if ( '' !== $db->last_error || ! in_array( $n, [ 0, 1 ], true ) ) { return $this->unavailable(); }
					if ( 0 === $n ) { continue; }
					$readback = $db->get_var( $db->prepare( "SELECT option_value FROM {$db->options} WHERE option_name=%s", $name ) );
					if ( '' !== $db->last_error ) { return $this->unavailable(); }
					if ( null !== $readback ) {
						$new_epoch = is_string( $readback ) ? $this->counter_epoch( $readback, $window ) : null;
						if ( null === $new_epoch || $new_epoch < $current - 1 || $raw === $readback ) { return $this->unavailable(); }
					}
					++$deleted;
					if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( $name, 'options' ); wp_cache_delete( 'notoptions', 'options' ); }
				}
				return [ 'deleted' => $deleted, 'cursor' => count( $rows ) === $limit ? $cursor : '' ];
			} finally { $db->suppress_errors( $before ); }
		} catch ( Throwable $error ) { return $this->unavailable(); }
	}
	private function counter_epoch( string $raw, int $window ): ?int {
		if ( 1 !== preg_match( '/\A([0-9]+):([0-9]+)\z/D', $raw, $parts ) ) { return null; }
		$epoch = filter_var( $parts[1], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		$count = filter_var( $parts[2], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1, 'max_range' => 60 === $window ? 30 : 120 ] ] );
		return false === $epoch || false === $count ? null : $epoch;
	}
	private function limited(): WP_Error { return new WP_Error( 'google_identity_rate_limited', 'Please wait before requesting another email.', [ 'status' => 429 ] ); }
	private function unavailable(): WP_Error { return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] ); }
}
