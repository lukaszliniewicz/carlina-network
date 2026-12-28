<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Thin transport boundary for directory reads and guarded profile-owned settings. */
final class IARF_Directory_Controller {
	private $module_factory;
	private $module = null;

	public function __construct( ?callable $module_factory = null ) { $this->module_factory = $module_factory; }

	public function register_routes(): void {
		// Member data is for signed-in, approved members only.
		$members = [ 'permission_callback' => 'iarf_rest_require_approved_user' ];
		$admin = [ 'permission_callback' => [ $this, 'authorize_admin' ] ];
		register_rest_route( 'iarf/v1', '/directory/schema', [ 'methods' => 'GET', 'callback' => [ $this, 'schema' ] ] + $members );
		register_rest_route( 'iarf/v1', '/directory/members', [ 'methods' => 'GET', 'callback' => [ $this, 'members' ], 'args' => IARF_Directory_Request_Schemas::member_args() ] + $members );
		register_rest_route( 'iarf/v1', '/admin/directory', [
			[ 'methods' => 'GET', 'callback' => [ $this, 'read_settings' ] ] + $admin,
			[ 'methods' => 'PUT', 'callback' => [ $this, 'save_settings' ], 'args' => IARF_Directory_Request_Schemas::admin_args( true ) ] + $admin,
		] );
		register_rest_route( 'iarf/v1', '/admin/directory/preview', [ 'methods' => 'POST', 'callback' => [ $this, 'preview_settings' ], 'args' => IARF_Directory_Request_Schemas::admin_args( false ) ] + $admin );
	}

	public function authorize_admin() { return ( new IARF_Profile_Manager_Controller() )->authorize_admin(); }

	public function schema( $request ) { return $this->invoke( fn() => $this->module()->directory()->schema() ); }
	public function members( $request ) {
		return $this->invoke( fn() => $this->module()->directory()->members( $request->get_query_params() ) );
	}
	public function read_settings( $request ) {
		return $this->invoke( function() {
			$allowed = $this->authorize_admin();
			return is_wp_error( $allowed ) ? $allowed : $this->module()->directory_settings()->read_admin_state();
		} );
	}
	public function preview_settings( $request ) { return $this->command( $request, false ); }
	public function save_settings( $request ) { return $this->command( $request, true ); }

	private function command( $request, bool $save ) {
		return $this->invoke( function() use ( $request, $save ) {
			$allowed = $this->authorize_admin();
			if ( is_wp_error( $allowed ) ) return $allowed;
			$body = $this->body( $request, $save );
			if ( is_wp_error( $body ) ) return $body;
			$service = $this->module()->directory_settings();
			if ( ! $save ) return $service->preview( $body['composition'], $body['configuration_revision'], $body['native_signature'] );
			$key = IARF_Request_Idempotency_Store::key_from_request( $request, [] );
			if ( is_wp_error( $key ) ) return $key;
			if ( ! is_string( $key ) || '' === $key ) return new WP_Error( 'idempotency_required', 'A stable Idempotency-Key is required.', [ 'status' => 400 ] );
			return $service->save( $body['composition'], $body['configuration_revision'], $body['native_signature'], $body['impact_token'], (int) get_current_user_id(), $key );
		} );
	}

	private function body( $request, bool $save ): array|WP_Error {
		$raw = $request->get_body();
		if ( ! is_string( $raw ) || strlen( $raw ) > 262144 ) return $this->invalid();
		$json = json_decode( $raw );
		$body = json_decode( $raw, true );
		$expected = [ 'composition', 'configuration_revision', 'native_signature' ];
		if ( $save ) $expected[] = 'impact_token';
		if ( ! $json instanceof stdClass || ! is_array( $body ) || count( $body ) !== count( $expected ) || array_diff( array_keys( $body ), $expected ) || ! ( $json->composition ?? null ) instanceof stdClass ) return $this->invalid();
		foreach ( [ 'configuration_revision', 'native_signature', ...( $save ? [ 'impact_token' ] : [] ) ] as $key ) {
			if ( ! is_string( $body[ $key ] ?? null ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $body[ $key ] ) ) return $this->invalid();
		}
		// An object/list mismatch (including {} in place of []) must survive admission.
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
		if ( json_encode( $json->composition, $flags ) !== json_encode( $body['composition'], $flags ) || [] !== IARF_Directory_Configuration::validate( $body['composition'] ) ) return $this->invalid();
		return $body;
	}

	private function module() {
		return $this->module ??= ( $this->module_factory ? ( $this->module_factory )() : new IARF_Profile_Manager_Module() );
	}
	private function invoke( callable $operation ) {
		try { $result = $operation(); }
		catch ( Throwable $error ) { $result = new WP_Error( 'directory_unavailable', 'The directory is unavailable. Please try again.', [ 'status' => 503 ] ); }
		if ( is_wp_error( $result ) ) return $result;
		$response = rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Vary', 'Cookie, Authorization' );
		return $response;
	}
	private function invalid(): WP_Error { return new WP_Error( 'directory_configuration_invalid', 'Directory settings are invalid.', [ 'status' => 400 ] ); }
}
