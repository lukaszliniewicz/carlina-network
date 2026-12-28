<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/notifications/class-mail-locale.php';

/** Exact public request boundary; dynamic admission belongs to the active form. */
final class IARF_Registration_Controller {
	private const MAX_BODY_BYTES = 524288;
	private const MAX_CHALLENGE_FIELDS = 8;
	private const MAX_CHALLENGE_BYTES = 16384;
	/** Hidden anti-spam box name. */
	private const SPAM_FIELDS = [ 'iarf_registration_guard' ];
	private $module_factory;

	public function __construct( ?callable $module_factory = null ) {
		$this->module_factory = $module_factory ?? static fn() => new IARF_Profile_Manager_Module();
	}

	public function register_user( WP_REST_Request $request ): WP_REST_Response {
		if ( get_current_user_id() > 0 ) {
			return $this->response( $this->error( 'registration_logged_in', 'You already have an account. Sign out before registering another account.', 409 ) );
		}
		$body = $request->get_body();
		if ( '' === $body || strlen( $body ) > self::MAX_BODY_BYTES ) {
			return $this->response( $this->invalid() );
		}
		try {
			$decoded = json_decode( $body, false, 32, JSON_THROW_ON_ERROR );
			if ( ! $decoded instanceof stdClass ) {
				return $this->response( $this->invalid() );
			}
			$params = get_object_vars( $decoded );
			foreach ( self::SPAM_FIELDS as $field ) {
				if ( array_key_exists( $field, $params ) && ( ! is_string( $params[ $field ] ) || '' !== $params[ $field ] ) ) {
					return $this->response( $this->error( 'registration_spam', 'This registration request is invalid.', 400 ) );
				}
			}
			$key = $request->get_header( 'idempotency-key' );
			$key = null === $key ? '' : $key;
			$account_locale = null;
			if ( array_diff( array_keys( $params ), [ 'answers', 'schema_revision', 'iarf_registration_guard', 'language', 'challenge' ] )
				|| ! ( $params['answers'] ?? null ) instanceof stdClass
				|| ! is_string( $params['schema_revision'] ?? null )
				|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $params['schema_revision'] )
				|| 1 !== preg_match( '/\A[A-Za-z0-9_.:-]{16,128}\z/D', $key )
			) {
				return $this->response( $this->invalid() );
			}
			// The sign-up language choice (TR-52b1): beside the answers,
			// never a profile question. One of the site's served
			// languages, mapped to its account locale by the one map;
			// anything else is refused here. Absent stores nothing.
			if ( array_key_exists( 'language', $params ) ) {
				$account_locale = is_string( $params['language'] )
					? IARF_Mail_Locale::account_locale_for_language( $params['language'] )
					: null;
				if ( null === $account_locale ) {
					return $this->response( $this->invalid() );
				}
			}
			$associative = json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
			$challenge = $associative['challenge'] ?? [];
			if ( array_key_exists( 'challenge', $params ) && ! $this->valid_challenge( $params['challenge'] ) ) {
				return $this->response( $this->invalid() );
			}
			$answers = $associative['answers'];
			$revision = $params['schema_revision'];
			if ( count( $answers ) > 128 ) {
				return $this->response( $this->invalid() );
			}
			$module = ( $this->module_factory )();
			$result = $module->registration()->submit( $answers, $revision, $key, $account_locale, $challenge );
		} catch ( JsonException $error ) {
			$result = $this->invalid();
		} catch ( Throwable $error ) {
			$result = $this->error( 'registration_unavailable', 'Registration is unavailable. Please try again.', 503 );
		}
		return $this->response( $result );
	}

	/** The fields of an anti-spam tool: a few names with text. A CAPTCHA's token can be some thousand characters long. */
	private function valid_challenge( mixed $challenge ): bool {
		if ( ! $challenge instanceof stdClass ) {
			return false;
		}
		$fields = get_object_vars( $challenge );
		if ( count( $fields ) > self::MAX_CHALLENGE_FIELDS ) {
			return false;
		}
		foreach ( $fields as $name => $value ) {
			if ( 1 !== preg_match( '/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D', (string) $name ) || ! is_string( $value ) || strlen( $value ) > self::MAX_CHALLENGE_BYTES ) {
				return false;
			}
		}
		return true;
	}

	private function response( array|WP_Error $result ): WP_REST_Response {
		$response = is_wp_error( $result ) ? rest_convert_error_to_response( $result ) : rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Vary', 'Authorization, Cookie' );
		return $response;
	}

	private function invalid(): WP_Error {
		return $this->error( 'registration_request_invalid', __( 'This registration request is no longer valid. Reload the form and try again.', 'iarf-network' ), 400 );
	}

	private function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
