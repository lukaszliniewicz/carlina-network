<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Administrator configuration; provider credentials always stay outside REST. */
final class IARF_Registration_Settings_Controller {
	public function register_routes(): void {
		foreach ( [ 'registration-policy' => 'policy', 'google-identity' => 'google' ] as $path => $kind ) {
			register_rest_route( 'iarf/v1', '/admin/' . $path, [
				[ 'methods' => 'GET', 'callback' => fn( $request ) => $this->read( $kind ), 'permission_callback' => [ $this, 'authorize' ] ],
				[ 'methods' => 'PUT', 'callback' => fn( $request ) => $this->write( $kind, $request ), 'permission_callback' => [ $this, 'authorize' ] ],
			] );
		}
	}

	public function authorize(): true|WP_Error {
		return get_current_user_id() > 0 && current_user_can( 'manage_options' ) ? true : new WP_Error( 'registration_settings_forbidden', 'Administrator access is required.', [ 'status' => 403 ] );
	}

	public function read( string $kind ): array|WP_Error {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$stored = ( new IARF_Revisioned_JSON_Option() )->read( $this->option( $kind ) );
		if ( is_wp_error( $stored ) ) { return $stored; }
		$settings = 'policy' === $kind ? IARF_Registration_Policy::read() : $this->google_settings();
		if ( is_wp_error( $settings ) ) { return $settings; }
		if ( 'policy' === $kind ) { $settings['confirm_email'] = IARF_Registration_Access_Policy::confirms_email(); }
		$result = [ 'settings' => $settings, 'revision' => $stored['revision'] ];
		if ( 'google' === $kind ) {
			$status = ( new IARF_Google_Identity_Configuration() )->read();
			if ( is_wp_error( $status ) ) { return $status; }
			$result['provider'] = array_intersect_key( $status, array_flip( [ 'configured', 'start_url', 'callback_url' ] ) );
		}
		return $result;
	}

	public function write( string $kind, $request ): array|WP_Error {
		$allowed = $this->authorize();
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || count( $body ) !== 2 || ! isset( $body['settings'], $body['revision'] ) || ! is_array( $body['settings'] ) || ! is_string( $body['revision'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $body['revision'] ) ) { return $this->invalid(); }
		$confirm_email = null;
		if ( 'policy' === $kind && array_key_exists( 'confirm_email', $body['settings'] ) ) {
			if ( ! is_bool( $body['settings']['confirm_email'] ) ) { return $this->invalid(); }
			$confirm_email = $body['settings']['confirm_email'];
			$body['settings'] = array_diff_key( $body['settings'], [ 'confirm_email' => true ] );
		}
		$settings = 'policy' === $kind ? IARF_Registration_Policy::validate( $body['settings'] ) : IARF_Google_Identity_Configuration::validate_settings( $body['settings'] );
		if ( is_wp_error( $settings ) ) { return $settings; }
		if ( 'google' === $kind ) {
			if ( ! $this->required_fields_are_eligible( $settings['required_fields'] ) ) { return $this->invalid(); }
			if ( $settings['enabled'] ) {
				$current = ( new IARF_Revisioned_JSON_Option() )->read( $this->option( $kind ) );
				if ( is_wp_error( $current ) ) { return $current; }
				if ( ! hash_equals( $current['revision'], $body['revision'] ) ) { return new WP_Error( 'registration_settings_conflict', 'Settings changed. Reload before saving.', [ 'status' => 409 ] ); }
				$status = ( new IARF_Google_Identity_Configuration() )->read();
				if ( is_wp_error( $status ) || ! $status['configured'] ) { return new WP_Error( 'google_identity_not_configured', 'Configure the Google OAuth client before enabling sign-in.', [ 'status' => 400 ] ); }
				$ready = ( new IARF_External_Identity_Repository() )->install_schema();
				if ( is_wp_error( $ready ) ) { return $ready; }
			}
		}
		$saved = ( new IARF_Revisioned_JSON_Option() )->write( $this->option( $kind ), $body['revision'], $settings );
		if ( is_wp_error( $saved ) ) { return $saved; }
		// Stored after the settings, so a refused settings save leaves the switch as it was.
		if ( null !== $confirm_email && ! $this->store_confirm_email( $confirm_email ) ) { return new WP_Error( 'registration_settings_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] ); }
		return $this->read( $kind );
	}

	/** An absent switch keeps today's sign-up behaviour; a save that leaves it out never changes it. */
	private function store_confirm_email( bool $on ): bool {
		$value = $on ? '1' : '0';
		update_option( IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION, $value, false );
		return $value === (string) get_option( IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION, '' );
	}

	private function google_settings(): array|WP_Error {
		try {
			$settings = get_option( IARF_Google_Identity_Configuration::OPTION, IARF_Google_Identity_Configuration::defaults() );
			if ( is_string( $settings ) && strlen( $settings ) <= 32768 ) { $settings = json_decode( $settings, true, 8, JSON_THROW_ON_ERROR ); }
			return is_array( $settings ) ? IARF_Google_Identity_Configuration::validate_settings( $settings ) : $this->invalid();
		} catch ( Throwable $error ) { return $this->invalid(); }
	}

	private function required_fields_are_eligible( array $keys ): bool {
		if ( [] === $keys ) { return true; }
		$snapshot = ( new IARF_Profile_Manager_Module() )->catalogue()->snapshot();
		if ( is_wp_error( $snapshot ) ) { return false; }
		foreach ( $keys as $key ) {
			$field = $snapshot['fields'][ $key ] ?? null;
			if ( ! is_array( $field ) || ! in_array( $field['kind'] ?? null, [ 'text', 'textarea', 'phone', 'url', 'number', 'date', 'single_choice', 'multi_choice' ], true ) || ! ( $field['policy']['enabled'] ?? false ) || ( $field['policy']['archived'] ?? true ) || ! in_array( 'registration', $field['policy']['edit_contexts'] ?? [], true ) || ! in_array( 'profile', $field['policy']['edit_contexts'] ?? [], true ) || ( [] !== ( $field['member_types'] ?? [] ) && ! in_array( 'null', $field['member_types'], true ) ) ) { return false; }
		}
		return true;
	}

	private function option( string $kind ): string { return 'policy' === $kind ? IARF_Registration_Policy::OPTION : 'iarf_google_identity_v1'; }
	private function invalid(): WP_Error { return new WP_Error( 'registration_settings_invalid', 'These registration settings are invalid.', [ 'status' => 400 ] ); }
}
