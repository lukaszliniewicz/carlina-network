<?php
declare( strict_types = 1 );

require_once dirname( __DIR__ ) . '/security/client-address.php';

/** Fixed server-address budgets for new browser transaction issuance only. */
final class IARF_Google_Identity_Issuance_Limiter {
	public function __construct( private ?object $database = null, private $clock = null ) {}
	public function acquire( string $server_address ): true|WP_Error {
		$ip = iarf_rate_limit_address( $server_address );
		$limiter = new IARF_Google_Email_Challenge_Limiter( $this->database, $this->clock );
		$minute = $limiter->acquire_bucket( 'issuance-ip|' . $ip, 60, 30 );
		$result = $minute instanceof WP_Error ? $minute : $limiter->acquire_bucket( 'issuance-ip|' . $ip, 3600, 120 );
		return $result instanceof WP_Error && 'google_identity_rate_limited' === $result->get_error_code() ? new WP_Error( 'google_identity_rate_limited', 'Identity request could not be completed.', [ 'status' => 429 ] ) : $result;
	}
}
