<?php
/**
 * Safe authorization failure for the optional MCP Connect boundary.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/** Carries only a fixed message and canonical transport classification. */
final class IARF_MCP_Connect_Denial extends RuntimeException {
	public const SAFE_MESSAGE = 'Network MCP authorization failed.';
	public const ERROR_CODE = 'network_mcp_authorization';

	public readonly int $status;
	public readonly ?string $challenge;

	public function __construct( int $status, ?string $challenge = null ) {
		if ( ! in_array( $status, [ 401, 403, 503 ], true ) ) {
			throw new InvalidArgumentException( 'Invalid Network MCP authorization status.' );
		}
		if ( null !== $challenge && ( '' === trim( $challenge ) || 1 === preg_match( '/[\r\n]/', $challenge ) ) ) {
			throw new InvalidArgumentException( 'Invalid Network MCP authorization challenge.' );
		}

		$this->status    = $status;
		$this->challenge = $challenge;
		parent::__construct( self::SAFE_MESSAGE );
	}
}
