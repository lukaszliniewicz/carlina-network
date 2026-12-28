<?php
declare( strict_types = 1 );
function iarf_network_name(): string { return 'IARF Network'; }

final class WP_Error { public function __construct( private string $code, private string $message, private array $data = [] ) {} public function get_error_code(): string { return $this->code; } public function get_error_message(): string { return $this->message; } public function get_error_data(): array { return $this->data; } }
final class WP_REST_Request { public function __construct( private string $body = '', private array $query = [], private array $headers = [] ) {} public function get_body(): string { return $this->body; } public function get_query_params(): array { return $this->query; } public function get_header( $name ): ?string { return $this->headers[ strtolower( $name ) ] ?? null; } }
final class WP_REST_Response { public array $headers = []; public function __construct( public mixed $data = null, public int $status = 200 ) {} public function header( $key, $value ): void { $this->headers[ $key ] = $value; } }
function rest_convert_error_to_response( WP_Error $e ): WP_REST_Response { return new WP_REST_Response( [ 'code' => $e->get_error_code(), 'message' => $e->get_error_message() ], $e->get_error_data()['status'] ?? 500 ); }
function rest_ensure_response( $r ): WP_REST_Response { return new WP_REST_Response( $r ); }
function home_url( $path ): string { return 'https://example.test' . $path; }
function __( $text, $domain = 'default' ): string { return $text; }
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( 'add_query_arg' ) ) { function add_query_arg( ...$a ): string { [ $params, $url ] = is_array( $a[0] ) ? [ $a[0], $a[1] ] : [ [ $a[0] => $a[1] ], $a[2] ]; $pairs = []; foreach ( $params as $k => $v ) { $pairs[] = $k . '=' . $v; } return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . implode( '&', $pairs ); } }
// The theme moves the login page; notices must follow wp_login_url(), not a hard-coded wp-login.php.
if ( ! function_exists( 'wp_login_url' ) ) { function wp_login_url( $redirect = '' ): string { $url = 'https://example.test/login/'; return '' === $redirect ? $url : add_query_arg( 'redirect_to', rawurlencode( $redirect ), $url ); } }
function register_rest_route( $namespace, $path, $config ): void { $GLOBALS['identity_routes'][] = [ $namespace, $path, $config ]; }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-google-identity-controller.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-identity-presentation.php';
$assertions = 0;
function identity_controller_assert( bool $ok, string $message ): void { global $assertions; if ( ! $ok ) { throw new RuntimeException( $message ); } ++$assertions; }
$domain = new class { public array $calls = []; public function __call( string $method, array $args ): array { $this->calls[] = [ $method, $args ]; return in_array( $method, [ 'start', 'callback', 'verify_email' ], true ) ? [ 'redirect_url' => 'https://example.test/network/' ] : [ 'success' => true ]; } };
$controller = new IARF_Google_Identity_Controller( static fn() => $domain );
identity_controller_assert( [] === $domain->calls, 'Controller construction performs no domain I/O.' );
$controller->register_routes(); identity_controller_assert( 10 === count( $GLOBALS['identity_routes'] ) && 5 === count( array_filter( $GLOBALS['identity_routes'], static fn( $route ) => 'POST' === $route[2]['methods'] ) ), 'Exact declared GET/POST route inventory.' );
$headers = [ 'x-network-identity-nonce' => 'private-csrf', 'origin' => 'https://example.test', 'x-wp-nonce' => 'rest-nonce' ];
$revision = str_repeat( 'a', 64 );
$good = $controller->enroll( new WP_REST_Request( json_encode( [ 'answers' => (object) [ 'field' => 'value' ], 'context_revision' => $revision ] ), [], $headers ) );
identity_controller_assert( 200 === $good->status && [ 'enroll', [ [ 'field' => 'value' ], $revision, 'private-csrf', 'https://example.test' ] ] === $domain->calls[0], 'Only exact profile answers/context reach internal domain API.' );
foreach ( [ 'user_id', 'identity', 'email', 'serverAccount', 'password', 'context', 'requiredKeys' ] as $forged ) { $bad = $controller->enroll( new WP_REST_Request( json_encode( [ 'answers' => (object) [], 'context_revision' => $revision, $forged => 'FORGED' ] ) ) ); identity_controller_assert( 400 === $bad->status && 1 === count( $domain->calls ), 'Caller cannot supply server account or claimed identity: ' . $forged ); }
foreach ( [ '[]', 'null', '{}', '{bad', json_encode( [ 'answers' => [], 'context_revision' => $revision ] ), json_encode( [ 'answers' => (object) [], 'context_revision' => 'bad' ] ) ] as $raw ) { identity_controller_assert( 400 === $controller->complete( new WP_REST_Request( $raw ) )->status, 'Malformed/incorrect answer envelope fails.' ); }
$sent = $controller->send_email( new WP_REST_Request( '{}', [], $headers ) ); identity_controller_assert( 200 === $sent->status && 'send_email_challenge' === $domain->calls[1][0], 'Explicit empty send envelope invokes mail command.' );
identity_controller_assert( 400 === $controller->send_email( new WP_REST_Request( '{"email":"attacker@example.test"}' ) )->status, 'Caller cannot replace challenge email.' );
$link = $controller->link( new WP_REST_Request( '{"password":"local-only"}', [], $headers ) ); identity_controller_assert( [ 'link', [ 'local-only', 'rest-nonce', 'private-csrf', 'https://example.test' ] ] === $domain->calls[2], 'Link forwards local proof and both nonce headers only.' );
$start = $controller->start( new WP_REST_Request() ); $callback = $controller->callback( new WP_REST_Request( '', [ 'state' => 'private-state', 'code' => 'private-code', 'scope' => 'openid' ] ) ); $verify = $controller->verify_email( new WP_REST_Request( '', [ 'token' => 'private-email-token' ] ) );
foreach ( [ $start, $callback, $verify ] as $response ) { identity_controller_assert( 302 === $response->status && 'https://example.test/network/' === $response->headers['Location'] && null === $response->data, 'HTTP callbacks redirect with no credentials/body.' ); }
foreach ( [ $good, $sent, $link, $start, $callback, $verify ] as $response ) { identity_controller_assert( str_contains( $response->headers['Cache-Control'], 'no-store' ) && 'no-referrer' === $response->headers['Referrer-Policy'], 'Identity responses disable cache and referrer propagation.' ); }
identity_controller_assert( 400 === $controller->start( new WP_REST_Request( '', [ 'return_url' => 'https://evil.test' ] ) )->status, 'Caller-controlled redirect rejects.' );
// A sign-up started on a language-prefixed page names its language; the domain decides whether it is launched.
$calls = count( $domain->calls );
$prefixed_start = $controller->start( new WP_REST_Request( '', [ 'lang' => 'pl' ] ) );
identity_controller_assert( 302 === $prefixed_start->status && [ 'start', [ 'signin', 'pl', '' ] ] === $domain->calls[ $calls ], 'The page language reaches the start command.' );
$controller->start( new WP_REST_Request( '', [ 'intent' => 'signin' ] ) );
identity_controller_assert( [ 'start', [ 'signin', '', '' ] ] === $domain->calls[ $calls + 1 ], 'A start without a language or wanted page passes neither.' );
foreach ( [ [ 'lang' => [ 'pl' ] ], [ 'lang' => str_repeat( 'p', 36 ) ], [ 'lang' => 'pl', 'return_url' => 'https://evil.test' ], [ 'lang' => 'pl', 'intent' => 'link' ] ] as $refused ) {
	identity_controller_assert( 400 === $controller->start( new WP_REST_Request( '', $refused ) )->status && $calls + 2 === count( $domain->calls ), 'A malformed language or another parameter is refused before the domain: ' . json_encode( $refused ) );
}
// The onboarding page keeps its protections under a launched language prefix, however early or late the app accepts it.
if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); } }
function iarf_network_request_path() { return $GLOBALS['onboarding_path']; }
if ( ! function_exists( 'iarf_network_public_content_languages' ) ) { function iarf_network_public_content_languages(): array { return [ 'de', 'pl' ]; } }
foreach ( [
	[ '/network/google-onboarding/', true, 'the bare onboarding page' ],
	[ '/network/google-onboarding', true, 'the bare onboarding page without the slash' ],
	[ '/pl/network/google-onboarding/', true, 'the onboarding page under a launched prefix' ],
	[ '/hu/network/google-onboarding/', false, 'a prefix that is not launched' ],
	[ '/pl/pl/network/google-onboarding/', false, 'a repeated prefix' ],
	[ '/pl/network/courses/', false, 'another prefixed page' ],
	[ '/network/google-onboarding-x/', false, 'a similar path' ],
] as [ $path, $expected, $what ] ) {
	$GLOBALS['onboarding_path'] = $path;
	identity_controller_assert( $expected === IARF_Identity_Presentation::is_onboarding(), 'Onboarding detection: ' . $what );
}
// Google's real callback carries iss (RFC 9207), and hd for Workspace accounts; unrecognised parameters are ignored (RFC 6749 4.1.2) and never reach the domain.
$calls = count( $domain->calls );
$google = $controller->callback( new WP_REST_Request( '', [ 'state' => 'state', 'iss' => 'https://accounts.google.com', 'code' => 'code', 'scope' => 'email profile openid', 'authuser' => '4', 'hd' => 'example.org', 'prompt' => 'consent', 'identity' => 'FORGED' ] ) );
identity_controller_assert( 302 === $google->status && 'https://example.test/network/' === $google->headers['Location'] && [ 'callback', [ 'state', 'code', '' ] ] === $domain->calls[ $calls ], 'Google\'s callback shape reaches the domain with state and code only.' );
foreach ( [ [ 'state' => 'state', 'code' => 'code', 'iss' => 'https://evil.test' ], [ 'state' => 'state', 'code' => 'code', 'iss' => [ 'https://accounts.google.com' ] ], [ 'code' => 'code' ], [ 'state' => 'state', 'code' => 'code', 'error' => 'access_denied' ] ] as $malformed ) {
	$response = $controller->callback( new WP_REST_Request( '', $malformed ) );
	identity_controller_assert( 302 === $response->status && 'https://example.test/login/?network_identity=failed' === $response->headers['Location'] && $calls + 1 === count( $domain->calls ), 'A malformed callback or another issuer explains itself on the login page without reaching the domain.' );
}
$stale = new class { public function verify_email( $token ): WP_Error { return new WP_Error( 'google_identity_transaction_invalid', 'private', [ 'status' => 401 ] ); } };
$broken = new class { public function verify_email( $token ): WP_Error { return new WP_Error( 'google_identity_unavailable', 'private', [ 'status' => 503 ] ); } };
identity_controller_assert( 'https://example.test/login/?network_identity=link_invalid' === ( new IARF_Google_Identity_Controller( static fn() => $stale ) )->verify_email( new WP_REST_Request( '', [ 'token' => 'other-browser' ] ) )->headers['Location'], 'An email link without its browser state explains itself on the login page.' );
identity_controller_assert( 'https://example.test/login/?network_identity=failed' === ( new IARF_Google_Identity_Controller( static fn() => $broken ) )->verify_email( new WP_REST_Request( '', [ 'token' => 'outage' ] ) )->headers['Location'], 'Service failures say so on the login page.' );
$failing = new class { public function callback( ...$args ): WP_Error { return new WP_Error( 'google_identity_conflict', 'private', [ 'status' => 409 ] ); } };
identity_controller_assert( 'https://example.test/login/?network_identity=failed' === ( new IARF_Google_Identity_Controller( static fn() => $failing ) )->callback( new WP_REST_Request( '', [ 'state' => 'state', 'code' => 'code' ] ) )->headers['Location'], 'A callback the domain refuses says so on the login page.' );
// The page the member wanted goes to the start command for the coordinator to check; a value beyond the limit is refused like other unknown input.
$wanted_calls = count( $domain->calls );
$wanted_start = $controller->start( new WP_REST_Request( '', [ 'redirect_to' => '/network/members/me/settings' ] ) );
identity_controller_assert( 302 === $wanted_start->status && [ 'start', [ 'signin', '', '/network/members/me/settings' ] ] === $domain->calls[ $wanted_calls ], 'The wanted page reaches the start command.' );
identity_controller_assert( 400 === $controller->start( new WP_REST_Request( '', [ 'redirect_to' => str_repeat( 'a', 2049 ) ] ) )->status && $wanted_calls + 1 === count( $domain->calls ), 'An over-long wanted page is refused without a start.' );

printf( "Google identity REST envelope fixtures passed (%d assertions).\n", $assertions );
