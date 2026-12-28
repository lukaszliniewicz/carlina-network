<?php
/**
 * Optional Library byte delegation for composed course upload initiation.
 *
 * @package IARF\Network
 */
// phpcs:ignoreFile WordPress.Files.FileName.InvalidClassFileName -- Match the existing LMS service filename convention.

/** Keep provider session URLs inside the existing Library delegation service. */
final class IARF_LMS_Library_Upload_Delegation {

	/**
	 * Reserve the original OAuth authority before any provider initiation.
	 *
	 * Native browser and Application Password requests keep their existing path.
	 *
	 * @param string               $path Exact native Library route.
	 * @param array<string, mixed> $input Native upload fields.
	 * @return array{reservation:string,provider:string}|WP_Error|null
	 */
	public static function prepare( string $path, array $input ): array|WP_Error|null {
		$providers = array(
			'/free-library/v1/uploads/gdrive-url'  => 'drive',
			'/free-library/v1/uploads/youtube-url' => 'youtube',
		);
		if ( ! isset( $providers[ $path ] ) || ! class_exists( \WpMcpConnect\WordPress\Plugin::class ) ) {
			return null;
		}
		try {
			$plugin = \WpMcpConnect\WordPress\Plugin::instance();
			if ( null === $plugin ) {
				return null;
			}
			if ( ! in_array( 'currentContext', get_class_methods( $plugin ), true ) ) {
				// Network OAuth registration requires this API; retain older native hosts.
				return null;
			}
			$context = $plugin->currentContext();
			if ( ! $context instanceof \WpMcpConnect\Contracts\VerifiedRequestContextV1 ) {
				return null;
			}
			if ( $context->actorId() < 1 || get_current_user_id() !== $context->actorId() ) {
				return self::unavailable();
			}
			$total = $input['file_size'] ?? null;
			$mime  = $input['file_type'] ?? null;
			if ( ! is_int( $total ) || $total < 1 || ! is_string( $mime ) || '' === $mime ) {
				return new WP_Error( 'network_upload_declaration_required', 'OAuth provider uploads require file_size and file_type.', array( 'status' => 400 ) );
			}
			if ( ! class_exists( 'Free_Library_Delegated_Upload_Authority' ) || ! class_exists( 'Free_Library_Delegated_Upload_Service' ) ) {
				return self::unavailable();
			}
			$provider = $providers[ $path ];
			$target   = Free_Library_Delegated_Upload_Authority::target( $provider, false, $input, $context->actorId() );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$reservation = ( new Free_Library_Delegated_Upload_Service() )->begin( $provider, $total, $mime, $target );
			if ( is_wp_error( $reservation ) ) {
				return $reservation;
			}
			if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $reservation ) ) {
				return self::unavailable();
			}
			return array( 'reservation' => $reservation, 'provider' => $provider );
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
	}

	/**
	 * Replace a successful native provider URL before its caller serializes it.
	 *
	 * @param array{reservation:string,provider:string}|null $delegation Internal reservation.
	 * @param array<string, mixed>                          $data Native canonical stage.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function complete( ?array $delegation, array $data ): array|WP_Error {
		if ( null === $delegation ) {
			return $data;
		}
		try {
			if ( ! is_string( $data['upload_url'] ?? null ) ) {
				return self::unavailable();
			}
			$identity = Free_Library_Delegated_Upload_Authority::identity( $delegation['provider'], $data );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			$local = ( new Free_Library_Delegated_Upload_Service() )->finish( $delegation['reservation'], $data['upload_url'], $identity );
			return is_wp_error( $local ) ? $local : array_merge( $data, $local );
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
	}

	/**
	 * Return a safe failure without exposing provider or credential diagnostics.
	 *
	 * @return WP_Error
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'network_upload_delegation_unavailable', 'Course upload authorization is unavailable.', array( 'status' => 503 ) );
	}
}
