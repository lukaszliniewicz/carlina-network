<?php
declare( strict_types = 1 );

/** Reads opt-in settings; credential material is retained only in a server operation. */
final class IARF_Google_Identity_Configuration {
	public const OPTION = 'iarf_google_identity_v1';
	public function __construct( private $settings_reader = null, private $credential_reader = null, private $url_reader = null, private $library_reader = null ) {}

	public function read(): array|WP_Error {
		try {
			$settings = null === $this->settings_reader ? get_option( self::OPTION, self::defaults() ) : ( $this->settings_reader )();
			if ( is_string( $settings ) ) {
				if ( strlen( $settings ) > 32768 ) { return $this->unavailable(); }
				$settings = json_decode( $settings, true, 8, JSON_THROW_ON_ERROR );
			}
			if ( ! is_array( $settings ) || ! self::valid_settings( $settings ) ) {
				return $this->unavailable();
			}
			$urls = null === $this->url_reader ? [ 'site' => home_url( '/' ), 'callback' => rest_url( 'iarf/v1/identity/google/callback' ), 'start' => rest_url( 'iarf/v1/identity/google/start' ) ] : ( $this->url_reader )();
			$credentials = $this->credentials();
			$configured = is_array( $credentials ) && self::valid_credentials( $credentials ) && $this->valid_urls( $urls );
			// Only switched-on sign-in loads the library; a copy that does not fit switches it off, with the reason kept for administrators.
			$library = $settings['enabled'] ? ( null === $this->library_reader ? IARF_Library_Fit::php_jwt_problem() : (string) ( $this->library_reader )() ) : '';
			return [ 'schema_version' => 1, 'enabled' => $settings['enabled'] && $configured && '' === $library, 'configured' => $configured, 'library_problem' => $library, 'required_fields' => $settings['required_fields'], 'apply_to_existing' => $settings['apply_to_existing'], 'start_url' => $this->valid_urls( $urls ) ? $urls['start'] : '', 'callback_url' => $this->valid_urls( $urls ) ? $urls['callback'] : '' ];
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	/** Internal server API. Call only while constructing/executing an enabled provider. */
	public function server_configuration(): array|WP_Error {
		$public = $this->read();
		if ( $public instanceof WP_Error || ! $public['enabled'] ) {
			return $this->unavailable();
		}
		try {
			$credentials = $this->credentials();
			return is_array( $credentials ) && self::valid_credentials( $credentials ) ? $credentials + [ 'redirect_uri' => $public['callback_url'] ] : $this->unavailable();
		} catch ( Throwable $error ) {
			return $this->unavailable();
		}
	}

	public static function defaults(): array {
		return [ 'schema_version' => 1, 'enabled' => false, 'required_fields' => [], 'apply_to_existing' => false ];
	}

	/** Pure public-option validation; never reads or writes credential material. */
	public static function validate_settings( array $settings ): array|WP_Error {
		return self::valid_settings( $settings ) ? $settings : new WP_Error( 'google_identity_configuration_invalid', 'Identity configuration is invalid.', [ 'status' => 400 ] );
	}

	public static function valid_settings( array $settings ): bool {
		$keys = array_keys( $settings );
		sort( $keys );
		if ( $keys !== [ 'apply_to_existing', 'enabled', 'required_fields', 'schema_version' ] || 1 !== $settings['schema_version'] || ! is_bool( $settings['enabled'] ) || ! is_bool( $settings['apply_to_existing'] ) || ! is_array( $settings['required_fields'] ) || ! array_is_list( $settings['required_fields'] ) || count( $settings['required_fields'] ) > 128 ) {
			return false;
		}
		$seen = [];
		foreach ( $settings['required_fields'] as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/\A[a-z][a-z0-9_.:-]{0,127}\z/D', $key ) || isset( $seen[ $key ] ) ) {
				return false;
			}
			$seen[ $key ] = true;
		}
		return true;
	}

	private function credentials(): mixed {
		return null === $this->credential_reader ? [ 'client_id' => defined( 'IARF_GOOGLE_CLIENT_ID' ) ? IARF_GOOGLE_CLIENT_ID : '', 'client_secret' => defined( 'IARF_GOOGLE_CLIENT_SECRET' ) ? IARF_GOOGLE_CLIENT_SECRET : '' ] : ( $this->credential_reader )();
	}

	private static function valid_credentials( array $credentials ): bool {
		foreach ( [ 'client_id', 'client_secret' ] as $key ) {
			if ( ! is_string( $credentials[ $key ] ?? null ) || '' === trim( $credentials[ $key ] ) || strlen( $credentials[ $key ] ) > 4096 || false !== strpbrk( $credentials[ $key ], "\r\n\0" ) ) {
				return false;
			}
		}
		return count( $credentials ) === 2;
	}

	private function valid_urls( mixed $urls ): bool {
		if ( ! is_array( $urls ) ) {
			return false;
		}
		$origin = null;
		foreach ( [ 'site', 'callback', 'start' ] as $key ) {
			$url = $urls[ $key ] ?? null;
			$parts = is_string( $url ) ? parse_url( $url ) : false;
			if ( ! is_array( $parts ) || ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) || isset( $parts['fragment'] ) || ! isset( $parts['scheme'], $parts['host'] ) || ! ( 'https' === $parts['scheme'] || ( 'http' === $parts['scheme'] && in_array( $parts['host'], [ 'localhost', '127.0.0.1' ], true ) ) ) ) {
				return false;
			}
			$current = [ $parts['scheme'], strtolower( $parts['host'] ), $parts['port'] ?? ( 'https' === $parts['scheme'] ? 443 : 80 ) ];
			if ( null !== $origin && $origin !== $current ) {
				return false;
			}
			$origin = $current;
		}
		return true;
	}

	private function unavailable(): WP_Error {
		return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] );
	}
}
