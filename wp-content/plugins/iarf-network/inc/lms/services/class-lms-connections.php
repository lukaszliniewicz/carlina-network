<?php
/**
 * What the site has connected for courses and groups, answered by each provider's own check.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-database-transaction-control.php';

/**
 * Screens leave out what is not connected, so nobody has to guess from an error.
 * Checks are local: none of them calls a provider.
 */
final class IARF_LMS_Connections {
	/**
	 * Whether the Library plugin is loaded. The Network reaches the Library only through its classes.
	 */
	public static function library(): bool {
		return class_exists( 'Free_Library', false );
	}

	/**
	 * Transaction state from the Network's own savepoint probe, for a site without the Library.
	 *
	 * Callers use the Library's probe whenever it exists, so this answers only when the Library is
	 * absent. With the Library present and no probe, the state is unknown.
	 *
	 * @param object $database The connection the caller's transaction runs on.
	 * @return bool|null True active, false idle, null unknown.
	 */
	public static function network_transaction_state( $database ) {
		if ( self::library() ) {
			return null;
		}
		return ( new IARF_Database_Transaction_Control( $database ) )->transaction_state();
	}

	/**
	 * Every connection as one answer for the LMS settings, the course editor and group settings.
	 *
	 * @return array{library: bool, google_drive: bool, zoom: bool, youtube_upload: bool}
	 */
	public static function all(): array {
		return array(
			'library'        => self::library(),
			'google_drive'   => self::google_drive(),
			'zoom'           => self::zoom(),
			'youtube_upload' => self::youtube_upload(),
		);
	}

	/**
	 * Google Drive is the Library's Google connection, so it is never available without the Library.
	 */
	public static function google_drive(): bool {
		if ( ! self::library() || ! class_exists( 'Free_Library_Google_Drive_API' ) ) {
			return false;
		}
		// The Library's own authorisation answer only: building the Drive client here could refresh a token on every settings read.
		try {
			return (bool) Free_Library_Google_Drive_API::instance()->is_authorized();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Zoom is configured when its account, client and stored secret are present. The API is not called.
	 */
	public static function zoom(): bool {
		if ( ! class_exists( 'IARF_LMS_Zoom_Service' ) ) {
			return false;
		}
		$settings = ( new IARF_LMS_Zoom_Service() )->get_settings();
		return '' !== (string) ( $settings['account_id'] ?? '' )
			&& '' !== (string) ( $settings['client_id'] ?? '' )
			&& true === ( $settings['client_secret_configured'] ?? false );
	}

	/**
	 * Recordings are uploaded to YouTube by the Library, so this follows the Library.
	 */
	public static function youtube_upload(): bool {
		return self::library();
	}
}
