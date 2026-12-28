<?php
declare( strict_types = 1 );

/** Bounded, provider-independent cleanup for expired Google identity transactions. */
final class IARF_Google_Identity_Maintenance {
	public const HOOK = 'iarf_google_identity_cleanup';
	public const CURSOR_OPTION = 'iarf_google_identity_cleanup_cursor_v1';
	public const RATE_CURSOR_OPTION = 'iarf_google_rate_cleanup_cursor_v1';
	private const SCHEDULE = 'iarf_google_identity_15_minutes';
	private ?object $transactions;
	private ?object $rate_limiter;
	private $cursor_reader;
	private $cursor_writer;

	/** Optional storage seams are retained only; construction performs no I/O. */
	public function __construct( ?object $transactions = null, ?object $rate_limiter = null, ?callable $cursor_reader = null, ?callable $cursor_writer = null ) {
		$this->transactions = $transactions;
		$this->rate_limiter = $rate_limiter;
		$this->cursor_reader = $cursor_reader;
		$this->cursor_writer = $cursor_writer;
	}

	public static function register_hooks(): void {
		add_filter( 'cron_schedules', [ self::class, 'cron_schedules' ], 10, 1 );
		add_action( 'init', [ self::class, 'schedule_if_missing' ], 20, 0 );
		add_action( self::HOOK, [ self::class, 'run_scheduled_cleanup' ], 10, 0 );
	}

	public static function cron_schedules( mixed $schedules ): array {
		if ( ! is_array( $schedules ) ) {
			$schedules = [];
		}
		$schedules[ self::SCHEDULE ] = [ 'interval' => 900, 'display' => 'Every 15 minutes' ];
		return $schedules;
	}

	/** Scheduling is deferred until init; registration and construction do no cron I/O. */
	public static function schedule_if_missing(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) || ! function_exists( 'time' ) ) {
			return;
		}
		try {
			if ( false === wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + 900, self::SCHEDULE, self::HOOK );
			}
		} catch ( Throwable $error ) {
			// A later init retries scheduling; no request path performs cleanup.
		}
	}

	public static function run_scheduled_cleanup(): void {
		( new self() )->cleanup();
	}

	/** Run one bounded transaction batch and one bounded rate-limit batch independently. */
	public function cleanup(): array|WP_Error {
		try {
			$transactions = $this->run_batch( $this->transactions(), self::CURSOR_OPTION, '/\Aiarf_google_tx_v1_[a-f0-9]{64}\z/D' );
		} catch ( Throwable $error ) {
			$transactions = $this->unavailable();
		}
		// Always attempt the independent rate-limit batch, even if transaction storage failed.
		try {
			$rate_limits = $this->run_batch( $this->rate_limiter(), self::RATE_CURSOR_OPTION, '/\Aiarf_google_rate_v1_(?:60|3600)_[a-f0-9]{64}\z/D' );
		} catch ( Throwable $error ) {
			$rate_limits = $this->unavailable();
		}
		if ( is_wp_error( $transactions ) || is_wp_error( $rate_limits ) ) {
			return $this->unavailable();
		}
		return [ 'transactions' => $transactions, 'rate_limits' => $rate_limits ];
	}

	private function transactions(): object {
		return $this->transactions ??= new IARF_Google_Identity_Transaction_Store();
	}

	private function rate_limiter(): object {
		return $this->rate_limiter ??= new IARF_Google_Email_Challenge_Limiter();
	}

	/** A failed lane leaves only that lane's cursor unchanged. */
	private function run_batch( object $worker, string $option, string $cursor_pattern ): array|WP_Error {
		try {
			$cursor = $this->read_cursor( $option );
			if ( is_wp_error( $cursor ) || ( '' !== $cursor && 1 !== preg_match( $cursor_pattern, $cursor ) ) ) {
				return $this->unavailable();
			}
			if ( ! is_callable( [ $worker, 'purge_expired' ] ) ) {
				return $this->unavailable();
			}
			$result = $worker->purge_expired( $cursor, 50 );
			if ( is_wp_error( $result ) || ! is_array( $result ) || ! is_int( $result['deleted'] ?? null ) || $result['deleted'] < 0 || $result['deleted'] > 50
				|| ! is_string( $result['cursor'] ?? null )
				|| ( '' !== $result['cursor'] && 1 !== preg_match( $cursor_pattern, $result['cursor'] ) )
				|| ( '' !== $result['cursor'] && '' !== $cursor && strcmp( $result['cursor'], $cursor ) <= 0 )
			) {
				return $this->unavailable();
			}
			$saved = $this->write_cursor( $option, $result['cursor'] );
			return is_wp_error( $saved ) ? $saved : [ 'deleted' => $result['deleted'], 'cursor' => $result['cursor'] ];
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	private function read_cursor( string $option ): string|WP_Error {
		if ( is_callable( $this->cursor_reader ) ) {
			$value = ( $this->cursor_reader )( $option );
		} else {
			$value = get_option( $option, '' );
		}
		return is_string( $value ) ? $value : $this->unavailable();
	}

	private function write_cursor( string $option, string $cursor ): true|WP_Error {
		if ( is_callable( $this->cursor_writer ) ) {
			$result = ( $this->cursor_writer )( $option, $cursor );
			return true === $result ? true : $this->unavailable();
		}
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) || ! function_exists( 'update_option' ) ) {
			return $this->unavailable();
		}
		$missing = new stdClass();
		$current = get_option( $option, $missing );
		if ( $current === $missing ) {
			if ( ! add_option( $option, $cursor, '', false ) ) {
				$current = get_option( $option, $missing );
				if ( $current !== $missing ) {
					update_option( $option, $cursor, false );
				}
			}
		} else {
			// Reassert non-autoload storage even when the value did not change.
			update_option( $option, $cursor, false );
		}
		return get_option( $option, $missing ) === $cursor ? true : $this->unavailable();
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] );
	}
}
