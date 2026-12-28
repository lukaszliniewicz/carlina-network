<?php
declare( strict_types = 1 );

/** Exact REST envelopes. Browser/actor/domain proof belongs to the coordinator. */
final class IARF_Google_Identity_Controller {
	private const ISSUER = 'https://accounts.google.com';
	public function __construct( private $coordinator_factory = null ) {}

	public function register_routes(): void {
		foreach ( [ 'status', 'start', 'callback', 'session', 'verify-email' ] as $route ) {
			register_rest_route( 'iarf/v1', '/identity/google/' . $route, [ 'methods' => 'GET', 'callback' => [ $this, str_replace( '-', '_', $route ) ], 'permission_callback' => '__return_true' ] );
		}
		foreach ( [ 'enroll', 'complete', 'send-email', 'link', 'unlink' ] as $route ) {
			register_rest_route( 'iarf/v1', '/identity/google/' . $route, [ 'methods' => 'POST', 'callback' => [ $this, str_replace( '-', '_', $route ) ], 'permission_callback' => '__return_true' ] );
		}
	}

	public function status( WP_REST_Request $request ): WP_REST_Response { return $this->get( $request, 'status', [] ); }
	public function session( WP_REST_Request $request ): WP_REST_Response { return $this->get( $request, 'session', [] ); }
	public function start( WP_REST_Request $request ): WP_REST_Response {
		try {
			$params = $request->get_query_params();
			// `lang` is the language of the page that started the sign-up; the coordinator keeps it only when it is a launched one. `redirect_to` is the page the member wanted; the coordinator keeps it only when it is on this site.
			if ( array_diff( array_keys( $params ), [ 'intent', 'lang', 'redirect_to' ] ) || ( isset( $params['intent'] ) && 'signin' !== $params['intent'] ) || ( isset( $params['lang'] ) && ( ! is_string( $params['lang'] ) || strlen( $params['lang'] ) > 35 ) ) || ( isset( $params['redirect_to'] ) && ( ! is_string( $params['redirect_to'] ) || strlen( $params['redirect_to'] ) > 2048 ) ) ) { return $this->response( $this->invalid() ); }
			return $this->redirect_response( $this->coordinator()->start( 'signin', isset( $params['lang'] ) ? $params['lang'] : '', isset( $params['redirect_to'] ) ? $params['redirect_to'] : '' ), false );
		} catch ( Throwable $error ) { return $this->response( $this->unavailable() ); }
	}
	public function callback( WP_REST_Request $request ): WP_REST_Response {
		try {
			$p = $request->get_query_params();
			// Unrecognised response parameters are ignored (RFC 6749 4.1.2): Google adds iss, hd, authuser and others as it sees fit. An issuer, when sent, must be Google's (RFC 9207).
			if ( ( isset( $p['iss'] ) && self::ISSUER !== $p['iss'] ) || ! is_string( $p['state'] ?? null ) || ( isset( $p['code'] ) && ! is_string( $p['code'] ) ) || ( isset( $p['error'] ) && ! is_string( $p['error'] ) ) || ( isset( $p['code'], $p['error'] ) ) ) { return $this->redirect_response( $this->invalid(), true ); }
			return $this->redirect_response( $this->coordinator()->callback( $p['state'], $p['code'] ?? '', $p['error'] ?? '' ), true );
		} catch ( Throwable $error ) { return $this->redirect_response( $this->unavailable(), true ); }
	}
	public function verify_email( WP_REST_Request $request ): WP_REST_Response {
		try {
			$p = $request->get_query_params();
			if ( array_keys( $p ) !== [ 'token' ] || ! is_string( $p['token'] ) ) { return $this->redirect_response( $this->invalid(), true ); }
			$result = $this->coordinator()->verify_email( $p['token'] );
			// Mail apps often open links in their own browser, without the sign-in cookie: say so rather than show a bare login page.
			if ( $result instanceof WP_Error && 'google_identity_transaction_invalid' === $result->get_error_code() ) {
				error_log( 'iarf-network: Google sign-in failed: link_invalid' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed reason code only.
				$result = [ 'redirect_url' => IARF_Identity_Presentation::login_url( 'link_invalid' ) ];
			}
			return $this->redirect_response( $result, true );
		} catch ( Throwable $error ) { return $this->redirect_response( $this->unavailable(), true ); }
	}
	public function enroll( WP_REST_Request $request ): WP_REST_Response { return $this->answers( $request, 'enroll' ); }
	public function complete( WP_REST_Request $request ): WP_REST_Response { return $this->answers( $request, 'complete' ); }
	public function send_email( WP_REST_Request $request ): WP_REST_Response {
		$p = $this->body( $request, [] );
		if ( $p instanceof WP_Error ) { return $this->response( $p ); }
		try { return $this->response( $this->coordinator()->send_email_challenge( $request->get_header( 'x-network-identity-nonce' ) ?? '', $request->get_header( 'origin' ) ?? '' ) ); } catch ( Throwable $error ) { return $this->response( $this->unavailable() ); }
	}
	public function link( WP_REST_Request $request ): WP_REST_Response { return $this->password( $request, 'link' ); }
	public function unlink( WP_REST_Request $request ): WP_REST_Response { return $this->password( $request, 'unlink' ); }

	private function get( WP_REST_Request $request, string $operation, array $allowed ): WP_REST_Response {
		if ( array_diff( array_keys( $request->get_query_params() ), $allowed ) ) { return $this->response( $this->invalid() ); }
		try { return $this->response( $this->coordinator()->$operation() ); } catch ( Throwable $error ) { return $this->response( $this->unavailable() ); }
	}
	private function answers( WP_REST_Request $request, string $operation ): WP_REST_Response {
		$p = $this->body( $request, [ 'answers', 'context_revision' ] );
		if ( $p instanceof WP_Error ) { return $this->response( $p ); }
		if ( ! $p['answers'] instanceof stdClass || ! is_string( $p['context_revision'] ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $p['context_revision'] ) || count( get_object_vars( $p['answers'] ) ) > 128 ) { return $this->response( $this->invalid() ); }
		try {
			$decoded = json_decode( $request->get_body(), true, 32, JSON_THROW_ON_ERROR );
			return $this->response( $this->coordinator()->$operation( $decoded['answers'], $p['context_revision'], $request->get_header( 'x-network-identity-nonce' ) ?? '', $request->get_header( 'origin' ) ?? '' ) );
		} catch ( Throwable $error ) { return $this->response( $this->unavailable() ); }
	}
	private function password( WP_REST_Request $request, string $operation ): WP_REST_Response {
		$p = $this->body( $request, [ 'password' ] );
		if ( $p instanceof WP_Error ) { return $this->response( $p ); }
		if ( ! is_string( $p['password'] ) || '' === $p['password'] || strlen( $p['password'] ) > 4096 ) { return $this->response( $this->invalid() ); }
		try { return $this->response( $this->coordinator()->$operation( $p['password'], $request->get_header( 'x-wp-nonce' ) ?? '', $request->get_header( 'x-network-identity-nonce' ) ?? '', $request->get_header( 'origin' ) ?? '' ) ); } catch ( Throwable $error ) { return $this->response( $this->unavailable() ); }
	}
	private function body( WP_REST_Request $request, array $keys ): array|WP_Error {
		$raw = $request->get_body();
		if ( '' === $raw || strlen( $raw ) > 524288 ) { return $this->invalid(); }
		try {
			$object = json_decode( $raw, false, 32, JSON_THROW_ON_ERROR );
			if ( ! $object instanceof stdClass ) { return $this->invalid(); }
			$p = get_object_vars( $object ); $actual = array_keys( $p ); sort( $actual ); sort( $keys );
			return $keys === $actual ? $p : $this->invalid();
		} catch ( Throwable $error ) { return $this->invalid(); }
	}
	private function coordinator(): object {
		if ( null !== $this->coordinator_factory ) { return ( $this->coordinator_factory )(); }
		$config = new IARF_Google_Identity_Configuration();
		return new IARF_Google_Identity_Coordinator( $config, new IARF_Google_Identity_Transaction_Store(), new IARF_External_Identity_Repository(), new IARF_Google_OAuth_Provider( $config ) );
	}
	private function redirect_response( array|WP_Error $result, bool $callback ): WP_REST_Response {
		if ( $result instanceof WP_Error && ! $callback ) { return $this->response( $result ); }
		// A browser that comes back from Google and cannot finish is told so on the login page; the log keeps the reason code only.
		if ( $result instanceof WP_Error ) { error_log( 'iarf-network: Google sign-in failed: ' . $result->get_error_code() ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Reason codes only, no personal data.
		$url = $result instanceof WP_Error ? IARF_Identity_Presentation::login_url( 'failed' ) : ( $result['redirect_url'] ?? IARF_Identity_Presentation::login_url( 'failed' ) );
		$response = new WP_REST_Response( null, 302 ); $response->header( 'Location', $url ); return $this->no_store( $response );
	}
	private function response( array|WP_Error $result ): WP_REST_Response { return $this->no_store( $result instanceof WP_Error ? rest_convert_error_to_response( $result ) : rest_ensure_response( $result ) ); }
	private function no_store( WP_REST_Response $response ): WP_REST_Response { $response->header( 'Cache-Control', 'private, no-store, max-age=0' ); $response->header( 'Vary', 'Cookie, Authorization' ); $response->header( 'Referrer-Policy', 'no-referrer' ); return $response; }
	private function invalid(): WP_Error { return new WP_Error( 'google_identity_request_invalid', 'Identity request is invalid.', [ 'status' => 400 ] ); }
	private function unavailable(): WP_Error { return new WP_Error( 'google_identity_unavailable', 'Identity service is unavailable.', [ 'status' => 503 ] ); }
}
