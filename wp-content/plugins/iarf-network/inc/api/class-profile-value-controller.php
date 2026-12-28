<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Exact request boundary for the existing member profile patch route. */
final class IARF_Profile_Value_Controller {
	private const MAX_BODY_BYTES = 524288;
	private const REVISION_PATTERN = '/\A[a-f0-9]{64}\z/D';
	private $service_factory;

	public function __construct( ?callable $service_factory = null ) {
		$this->service_factory = $service_factory ?? static function() {
			return ( new IARF_Profile_Manager_Module() )->values();
		};
	}

	public function update_member_profile( WP_REST_Request $request ): WP_REST_Response {
		$actor_id = get_current_user_id();
		$target = $request['id'];
		$owner_id = is_int( $target ) ? $target : ( is_string( $target ) && preg_match( '/\A[1-9][0-9]*\z/D', $target ) === 1 ? (int) $target : 0 );
		if ( $actor_id <= 0 ) {
			return $this->response( $this->error( 'rest_not_logged_in', __( 'Authentication is required.', 'iarf-network' ), 401 ) );
		}
		if ( ! function_exists( 'iarf_rest_require_approved_user' ) ) {
			return $this->response( $this->unavailable() );
		}
		$admission = iarf_rest_require_approved_user();
		if ( true !== $admission ) {
			return $this->response( is_wp_error( $admission ) ? $admission : $this->error( 'rest_forbidden', __( 'You cannot edit this profile.', 'iarf-network' ), 403 ) );
		}
		if ( $owner_id <= 0 || ( $actor_id !== $owner_id && ! current_user_can( 'bp_moderate' ) && ! current_user_can( 'manage_options' ) ) ) {
			return $this->response( $this->error( 'rest_forbidden', __( 'You cannot edit this profile.', 'iarf-network' ), 403 ) );
		}

		$body = $request->get_body();
		if ( '' === $body || strlen( $body ) > self::MAX_BODY_BYTES ) {
			return $this->response( $this->invalid_request() );
		}
		try {
			$decoded = json_decode( $body, false, 32, JSON_THROW_ON_ERROR );
		} catch ( Throwable $error ) {
			return $this->response( $this->invalid_request() );
		}
		if ( ! $decoded instanceof stdClass ) {
			return $this->response( $this->invalid_request() );
		}
		$params = get_object_vars( $decoded );
		$has_visibility = array_key_exists( 'visibility', $params );
		if ( $has_visibility && $actor_id !== $owner_id ) {
			return $this->response( $this->error( 'profile_visibility_owner_only', __( 'Only the profile owner can change profile field visibility.', 'iarf-network' ), 403 ) );
		}
		if ( ! isset( $decoded->fields ) || ! $decoded->fields instanceof stdClass ) {
			return $this->response( $this->invalid_request() );
		}
		if ( array_diff( array_keys( $params ), [ 'fields', 'visibility', 'catalogue_revision', 'native_signature' ] ) ) {
			return $this->response( $this->invalid_request() );
		}
		$has_revision = array_key_exists( 'catalogue_revision', $params );
		$has_signature = array_key_exists( 'native_signature', $params );
		if ( $has_revision !== $has_signature ) {
			return $this->response( $this->invalid_request() );
		}
		if ( $has_revision && ( ! is_string( $params['catalogue_revision'] ) || ! is_string( $params['native_signature'] ) || preg_match( self::REVISION_PATTERN, $params['catalogue_revision'] ) !== 1 || preg_match( self::REVISION_PATTERN, $params['native_signature'] ) !== 1 ) ) {
			return $this->response( $this->invalid_request() );
		}
		$fields = get_object_vars( $decoded->fields );
		if ( ( [] === $fields && ! $has_visibility ) || count( $fields ) > 128 ) {
			return $this->response( $this->invalid_request() );
		}
		if ( $has_visibility && ( ! $params['visibility'] instanceof stdClass || count( get_object_vars( $params['visibility'] ) ) > 128 ) ) {
			return $this->response( $this->invalid_request() );
		}
		// Decode nested values as lists/primitives, after checking object envelopes.
		$associative = json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
		try {
			$service = ( $this->service_factory )();
			$arguments = [
				$owner_id,
				$associative['fields'],
				$has_revision ? $params['catalogue_revision'] : null,
				$has_signature ? $params['native_signature'] : null,
			];
			if ( $has_visibility ) {
				$arguments[] = $associative['visibility'];
			}
			$result = $service->update_values( ...$arguments );
		} catch ( Throwable $error ) {
			$result = $this->unavailable();
		}
		return $this->response( $result );
	}

	private function response( array|WP_Error $result ): WP_REST_Response {
		$response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Vary', 'Authorization, Cookie' );
		return $response;
	}

	private function invalid_request(): WP_Error {
		return $this->error( 'profile_values_invalid', __( 'Provide a valid profile field patch.', 'iarf-network' ), 400 );
	}

	private function unavailable(): WP_Error {
		return $this->error( 'profile_values_unavailable', __( 'Profile values are unavailable. Please try again.', 'iarf-network' ), 503 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
