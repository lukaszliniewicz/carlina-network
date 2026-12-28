<?php

declare( strict_types = 1 );

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin . '/vendor/autoload.php';
define( 'ABSPATH', $plugin . '/' );
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string { return $text; }
}
require_once $plugin . '/inc/class-library-fit.php';

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function is_email( mixed $value ): string|false { return is_string( $value ) && filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false; }
function get_transient( string $name ): mixed { return $GLOBALS['google_id_transients'][ $name ]['value'] ?? false; }
function set_transient( string $name, mixed $value, int $expiration = 0 ): bool {
	$GLOBALS['google_id_transients'][ $name ] = array( 'value' => $value, 'expiration' => $expiration );
	$GLOBALS['google_id_last_ttl'] = $expiration;
	return true;
}
function delete_transient( string $name ): bool { unset( $GLOBALS['google_id_transients'][ $name ] ); return true; }
function wp_remote_get( string $url, array $args = array() ): array|WP_Error {
	$GLOBALS['google_id_http_calls'][] = array( 'url' => $url, 'args' => $args );
	return array_shift( $GLOBALS['google_id_http_responses'] ) ?? new WP_Error( 'http_request_failed', 'private transport detail' );
}
function wp_remote_retrieve_response_code( array $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( array $response ): string { return (string) ( $response['body'] ?? '' ); }
function wp_remote_retrieve_header( array $response, string $name ): string {
	foreach ( $response['headers'] ?? array() as $header => $value ) {
		if ( 0 === strcasecmp( (string) $header, $name ) ) return (string) $value;
	}
	return '';
}

require $plugin . '/inc/identity/class-google-key-source.php';
require $plugin . '/inc/identity/class-google-id-token-validator.php';

$google_id_passes = 0;
$google_id_client = 'google-client.apps.exampleusercontent.com';
$google_id_nonce  = 'registration-nonce-0123456789';

function google_id_assert( bool $condition, string $message ): void {
	global $google_id_passes;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$google_id_passes;
}

function google_id_base64url( string $value ): string {
	return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
}

function google_id_make_key( int $bits = 2048 ): array {
	$key = openssl_pkey_new( array( 'private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
	if ( false === $key ) throw new RuntimeException( 'Unable to create RSA test key.' );
	$details = openssl_pkey_get_details( $key );
	if ( ! is_array( $details ) || ! isset( $details['rsa']['n'], $details['rsa']['e'] ) ) throw new RuntimeException( 'Unable to inspect RSA test key.' );
	return array(
		'private' => $key,
		'jwk'     => array(
			'kty' => 'RSA',
			'kid' => 'google-test-key',
			'n'   => google_id_base64url( $details['rsa']['n'] ),
			'e'   => google_id_base64url( $details['rsa']['e'] ),
		),
	);
}

function google_id_claims( array $overrides = array(), ?int $now = null ): array {
	global $google_id_client, $google_id_nonce;
	$now = $now ?? time();
	return array_merge(
		array(
			'iss'            => 'https://accounts.google.com',
			'sub'            => 'google-subject-001',
			'aud'            => $google_id_client,
			'exp'            => $now + 600,
			'iat'            => $now - 10,
			'nonce'          => $google_id_nonce,
			'email'          => 'person@example.org',
			'email_verified' => true,
			'name'           => '<b>Ada</b> Lovelace',
		),
		$overrides
	);
}

function google_id_token( array $key, array $claims, string $kid = 'google-test-key', string $algorithm = 'RS256' ): string {
	return Firebase\JWT\JWT::encode( $claims, $key['private'], $algorithm, $kid );
}

function google_id_signed_raw_token( array $key, array $claims, string $kid = 'google-test-key' ): string {
	$header  = google_id_base64url( json_encode( array( 'typ' => 'JWT', 'alg' => 'RS256', 'kid' => $kid ), JSON_THROW_ON_ERROR ) );
	$payload = google_id_base64url( json_encode( $claims, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) );
	$input   = $header . '.' . $payload;
	if ( ! openssl_sign( $input, $signature, $key['private'], OPENSSL_ALGO_SHA256 ) ) throw new RuntimeException( 'Unable to sign raw test token.' );
	return $input . '.' . google_id_base64url( $signature );
}

function google_id_raw_token( array $header, array $claims, string $signature = 'x' ): string {
	return google_id_base64url( json_encode( $header, JSON_THROW_ON_ERROR ) ) . '.'
		. google_id_base64url( json_encode( $claims, JSON_THROW_ON_ERROR ) ) . '.' . $signature;
}

function google_id_validator( array $jwks, ?callable $clock = null, ?array $refresh = null, ?array &$calls = null ): IARF_Google_ID_Token_Validator {
	global $google_id_client;
	$calls = array();
	$source = static function ( bool $forceRefresh = false ) use ( $jwks, $refresh, &$calls ): array|WP_Error {
		$calls[] = $forceRefresh;
		if ( $forceRefresh && null !== $refresh ) return $refresh;
		return $jwks;
	};
	return new IARF_Google_ID_Token_Validator( $google_id_client, $source, $clock );
}

function google_id_is_invalid( mixed $result, string $message ): void {
	google_id_assert( $result instanceof WP_Error && 'google_identity_invalid' === $result->get_error_code() && 401 === $result->get_error_data()['status'], $message );
}

function google_id_http_response( int $status, string $body, array $headers = array() ): array {
	return array( 'response' => array( 'code' => $status ), 'body' => $body, 'headers' => $headers );
}

function google_id_reset_http( array $responses ): void {
	$GLOBALS['google_id_http_calls']      = array();
	$GLOBALS['google_id_http_responses']  = $responses;
	$GLOBALS['google_id_transients']     = array();
	$GLOBALS['google_id_last_ttl']       = null;
}

$strongKey = google_id_make_key();
$wrongKey  = google_id_make_key();
$jwks      = array( 'keys' => array( $strongKey['jwk'] ) );
$now       = time();
$valid     = google_id_token( $strongKey, google_id_claims( array(), $now ) );
$validator = google_id_validator( $jwks );
$identity  = $validator->verify( $valid, $google_id_nonce );
google_id_assert( is_array( $identity ), 'a signed Google ID token is accepted' );
google_id_assert( array_keys( $identity ) === array( 'issuer', 'subject', 'email', 'email_authoritative', 'display_name', 'expires_at' ), 'the validator returns only the six approved identity fields' );
google_id_assert( $identity['issuer'] === 'https://accounts.google.com' && $identity['subject'] === 'google-subject-001' && $identity['expires_at'] === $now + 600, 'issuer is canonicalized and stable claims are preserved' );
google_id_assert( $identity['email'] === 'person@example.org' && false === $identity['email_authoritative'], 'a verified non-Gmail email without a hosted domain is returned as non-authoritative' );
google_id_assert( $identity['display_name'] === 'Ada Lovelace' && ! str_contains( $identity['display_name'], '<' ), 'display name is stripped of HTML tags' );

$gmail = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'email' => 'person@GMAIL.COM' ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $gmail ) && true === $gmail['email_authoritative'], 'Gmail address authority is case-insensitive' );
$googlemail = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'email' => 'person@googlemail.com' ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $googlemail ) && true === $googlemail['email_authoritative'], 'Googlemail addresses are Gmail addresses' );
$workspace = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'email' => 'person@Members.Example.org', 'hd' => 'members.example.org' ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $workspace ) && true === $workspace['email_authoritative'], 'a valid signed hosted domain makes an email on that domain authoritative' );
$otherDomain = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'hd' => 'members.example.org' ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $otherDomain ) && false === $otherDomain['email_authoritative'], 'a hosted domain does not vouch for an address on another domain' );
$lookalike = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'email' => 'person@gmail.com.example.org' ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $lookalike ) && false === $lookalike['email_authoritative'], 'a domain that only starts with gmail.com is not Gmail' );
$badHostedDomain = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'hd' => 'not a domain' ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $badHostedDomain ) && false === $badHostedDomain['email_authoritative'], 'an invalid hosted domain does not make an email authoritative' );

$otherIssuer = google_id_token( $strongKey, google_id_claims( array( 'iss' => 'https://evil.example' ), $now ) );
google_id_is_invalid( $validator->verify( $otherIssuer, $google_id_nonce ), 'a non-Google issuer is rejected' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'aud' => 'another-client' ), $now ) ), $google_id_nonce ), 'a token for another client is rejected' );
google_id_is_invalid( $validator->verify( $valid, 'wrong-registration-nonce-0001' ), 'a nonce mismatch is rejected' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'aud' => array( $google_id_client, 'second-client' ) ), $now ) ), $google_id_nonce ), 'multiple audiences require the authorized party claim' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'aud' => array( $google_id_client, 'second-client' ), 'azp' => 'second-client' ), $now ) ), $google_id_nonce ), 'a mismatched authorized party is rejected' );
$multiAudience = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'aud' => array( $google_id_client, 'second-client' ), 'azp' => $google_id_client ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $multiAudience ), 'multiple audiences are accepted when azp matches the configured client' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'azp' => 'another-client' ), $now ) ), $google_id_nonce ), 'a mismatched azp is rejected even for a single audience' );
$pastNotBefore = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'nbf' => $now - 1 ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $pastNotBefore ), 'an integer not-before value at or before now is accepted' );

google_id_is_invalid( $validator->verify( google_id_token( $wrongKey, google_id_claims( array(), $now ) ), $google_id_nonce ), 'a token signed by a different RSA key is rejected' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'exp' => $now - 1 ), $now ) ), $google_id_nonce ), 'an expired token is rejected' );
google_id_assert( is_array( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'iat' => $now + 30 ), $now ) ), $google_id_nonce ) ), 'a token issued 30 seconds ahead of this server is accepted for clock drift' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'iat' => $now + 90 ), $now ) ), $google_id_nonce ), 'a token issued more than a minute ahead is rejected' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'iat' => 0 ), $now ) ), $google_id_nonce ), 'a nonpositive issue time is rejected' );
google_id_assert( is_array( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'nbf' => $now + 30 ), $now ) ), $google_id_nonce ) ), 'a not-before time 30 seconds ahead is accepted for clock drift' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'nbf' => $now + 90 ), $now ) ), $google_id_nonce ), 'a not-before time more than a minute ahead is rejected' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'exp' => $now + 100, 'iat' => $now + 101 ), $now ) ), $google_id_nonce ), 'expiration must follow issue time' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'email_verified' => false ), $now ) ), $google_id_nonce ), 'unverified email is rejected' );
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'sub' => "unsafe\x00subject" ), $now ) ), $google_id_nonce ), 'a subject containing a control character is rejected' );
$longName = $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'name' => str_repeat( 'é', 201 ) ), $now ) ), $google_id_nonce );
google_id_assert( is_array( $longName ) && 200 === preg_match_all( '/./us', $longName['display_name'] ), 'display names are truncated to 200 Unicode characters' );

foreach ( array( 'iss', 'sub', 'aud', 'exp', 'iat', 'nonce', 'email', 'email_verified' ) as $requiredClaim ) {
	$claims = google_id_claims( array(), $now );
	unset( $claims[ $requiredClaim ] );
	google_id_is_invalid( $validator->verify( google_id_token( $strongKey, $claims ), $google_id_nonce ), "missing {$requiredClaim} is rejected" );
}
foreach ( array( true, (string) ( $now + 600 ), (float) ( $now + 600 ) ) as $badInteger ) {
	$claims = google_id_claims( array( 'exp' => $badInteger ), $now );
	$token = is_bool( $badInteger ) || is_float( $badInteger ) ? google_id_signed_raw_token( $strongKey, $claims ) : google_id_token( $strongKey, $claims );
	google_id_is_invalid( $validator->verify( $token, $google_id_nonce ), 'boolean, string, and floating timestamp claims are rejected' );
}
google_id_is_invalid( $validator->verify( google_id_token( $strongKey, google_id_claims( array( 'iat' => (string) ( $now - 10 ) ), $now ) ), $google_id_nonce ), 'string issue time is rejected' );
$floatNotBefore = google_id_claims( array( 'nbf' => (float) $now ), $now );
google_id_is_invalid( $validator->verify( google_id_signed_raw_token( $strongKey, $floatNotBefore ), $google_id_nonce ), 'floating not-before time is rejected' );

$otherKidJwk = $wrongKey['jwk'];
$otherKidJwk['kid'] = 'another-google-key';
$sourceCalls = null;
$unknownKidValidator = google_id_validator( array( 'keys' => array( $otherKidJwk ) ), null, $jwks, $sourceCalls );
$unknownKidResult = $unknownKidValidator->verify( $valid, $google_id_nonce );
google_id_assert( is_array( $unknownKidResult ) && $sourceCalls === array( false, true ), 'an unknown kid triggers exactly one forced key refresh' );
$stillUnknownCalls = null;
$stillUnknownValidator = google_id_validator( array( 'keys' => array( $otherKidJwk ) ), null, array( 'keys' => array( $otherKidJwk ) ), $stillUnknownCalls );
google_id_is_invalid( $stillUnknownValidator->verify( $valid, $google_id_nonce ), 'an unknown kid after one refresh is rejected' );
google_id_assert( $stillUnknownCalls === array( false, true ), 'a missing kid is never refreshed more than once' );

foreach ( array( array( 'alg' => 'PS256' ), array( 'alg' => null ), array( 'use' => 'enc' ), array( 'use' => null ) ) as $untrustedKeyFields ) {
	$untrustedKey = array_merge( $strongKey['jwk'], $untrustedKeyFields );
	$excludedCalls = null;
	$excludedValidator = google_id_validator( array( 'keys' => array( $untrustedKey ) ), null, array( 'keys' => array( $untrustedKey ) ), $excludedCalls );
	google_id_is_invalid( $excludedValidator->verify( $valid, $google_id_nonce ), 'a JWK with disallowed alg or use is excluded' );
	google_id_assert( $excludedCalls === array( false, true ), 'excluded JWK metadata cannot bypass the single unknown-kid refresh' );
}

$weakKey = google_id_make_key( 1024 );
$weakCalls = null;
$weakValidator = google_id_validator( array( 'keys' => array( $weakKey['jwk'] ) ), null, array( 'keys' => array( $weakKey['jwk'] ) ), $weakCalls );
google_id_is_invalid( $weakValidator->verify( google_id_signed_raw_token( $weakKey, google_id_claims( array(), $now ) ), $google_id_nonce ), 'RSA keys under 2048 bits are denied' );
google_id_assert( $weakCalls === array( false, true ), 'a rejected weak key follows the bounded unknown-kid refresh path' );
$duplicateKeys = array( 'keys' => array( $strongKey['jwk'], $strongKey['jwk'] ) );
$duplicateResult = google_id_validator( $duplicateKeys )->verify( $valid, $google_id_nonce );
google_id_assert( $duplicateResult instanceof WP_Error && 'google_identity_unavailable' === $duplicateResult->get_error_code(), 'duplicate key ids fail closed as a key-source failure' );

$sourceCalls = null;
$algorithmValidator = google_id_validator( $jwks, null, null, $sourceCalls );
$hsToken = Firebase\JWT\JWT::encode( google_id_claims( array(), $now ), 'attacker-controlled-shared-secret', 'HS256', 'google-test-key' );
google_id_is_invalid( $algorithmValidator->verify( $hsToken, $google_id_nonce ), 'HS256 is rejected before any key lookup' );
google_id_assert( array() === $sourceCalls, 'unsupported algorithms cannot trigger key parsing or refresh' );
$noneToken = google_id_raw_token( array( 'typ' => 'JWT', 'alg' => 'none', 'kid' => 'google-test-key' ), google_id_claims( array(), $now ), '' );
google_id_is_invalid( $algorithmValidator->verify( $noneToken, $google_id_nonce ), 'alg none is rejected before decode' );

$badHeader = google_id_base64url( '{"alg":"RS256","kid":"k"}' ) . '=.e30.x';
google_id_is_invalid( $algorithmValidator->verify( $badHeader, $google_id_nonce ), 'noncanonical base64url headers are rejected' );
google_id_is_invalid( $algorithmValidator->verify( str_repeat( 'x', 16385 ), $google_id_nonce ), 'oversized tokens are rejected' );
google_id_is_invalid( $algorithmValidator->verify( '', $google_id_nonce ), 'empty tokens are rejected' );
google_id_is_invalid( $algorithmValidator->verify( $valid, 'short' ), 'short nonces are rejected' );
google_id_is_invalid( $algorithmValidator->verify( $valid, str_repeat( 'n', 257 ) ), 'oversized nonces are rejected' );
$blankClientValidator = new IARF_Google_ID_Token_Validator( '   ', static fn(): array => $jwks );
google_id_is_invalid( $blankClientValidator->verify( $valid, $google_id_nonce ), 'a whitespace-only client id is rejected' );

$wrongClock = time() + 60;
$clockToken = google_id_token( $strongKey, google_id_claims( array( 'iat' => time() - 5, 'exp' => time() + 30 ), time() ) );
$clockValidator = google_id_validator( $jwks, static fn(): int => $wrongClock );
google_id_is_invalid( $clockValidator->verify( $clockToken, $google_id_nonce ), 'the injected clock independently rejects a token already expired at that clock' );

$safeErrorToken = google_id_token( $wrongKey, google_id_claims( array( 'email' => 'private.person@example.org' ), $now ) );
$safeError = $validator->verify( $safeErrorToken, $google_id_nonce );
$safeErrorProjection = json_encode( array( $safeError->get_error_code(), $safeError->get_error_message(), $safeError->get_error_data() ) );
$privatePem = '';
openssl_pkey_export( $wrongKey['private'], $privatePem );
google_id_assert( ! str_contains( $safeErrorProjection, $safeErrorToken ) && ! str_contains( $safeErrorProjection, 'private.person@example.org' ) && ! str_contains( $safeErrorProjection, $privatePem ), 'error data never serializes token, email, or signing material' );

google_id_assert( null === Firebase\JWT\JWT::$timestamp && 0 === Firebase\JWT\JWT::$leeway, 'verification does not mutate Firebase JWT static time settings' );

$jwksBody = json_encode( $jwks, JSON_THROW_ON_ERROR );
google_id_reset_http( array( google_id_http_response( 200, $jwksBody, array( 'cache-control' => 'public, max-age=5' ) ) ) );
$keySource = new IARF_Google_Key_Source();
$readKeys = $keySource->read();
google_id_assert( is_array( $readKeys ) && 60 === $GLOBALS['google_id_last_ttl'], 'JWKS cache lifetime has a 60 second floor' );
$request = $GLOBALS['google_id_http_calls'][0];
google_id_assert( $request['url'] === 'https://www.googleapis.com/oauth2/v3/certs' && 5 === $request['args']['timeout'] && 0 === $request['args']['redirection'] && true === $request['args']['sslverify'] && 65536 === $request['args']['limit_response_size'], 'JWKS fetch uses the fixed endpoint and bounded secure transport settings' );
$cachedKeys = $keySource->read();
google_id_assert( is_array( $cachedKeys ) && 1 === count( $GLOBALS['google_id_http_calls'] ), 'fresh transient data avoids another HTTP request' );
$keySource->read( true );
google_id_assert( 2 === count( $GLOBALS['google_id_http_calls'] ), 'forceRefresh always bypasses the transient' );

google_id_reset_http( array( google_id_http_response( 200, $jwksBody ) ) );
( new IARF_Google_Key_Source() )->read();
google_id_assert( 3600 === $GLOBALS['google_id_last_ttl'], 'missing max-age uses the bounded one hour default' );

google_id_reset_http( array( google_id_http_response( 200, $jwksBody, array( 'cache-control' => 'max-age=9999999' ) ) ) );
( new IARF_Google_Key_Source() )->read();
google_id_assert( 21600 === $GLOBALS['google_id_last_ttl'], 'JWKS cache lifetime has a six hour ceiling' );

$staleEntry = array( 'jwks' => $jwks, 'expires_at' => time() - 1 );
google_id_reset_http( array( new WP_Error( 'http_request_failed', 'private transport detail' ) ) );
$GLOBALS['google_id_transients']['iarf_google_openid_jwks_v1'] = array( 'value' => $staleEntry, 'expiration' => 21600 );
$staleResult = ( new IARF_Google_Key_Source() )->read();
google_id_assert( $staleResult instanceof WP_Error && 'google_identity_unavailable' === $staleResult->get_error_code() && 1 === count( $GLOBALS['google_id_http_calls'] ), 'expired cached keys are never reused after refresh fails' );

foreach ( array(
	google_id_http_response( 302, $jwksBody ),
	google_id_http_response( 200, '{"keys":[]}' ),
	google_id_http_response( 200, '{"keys":{},"unexpected":true}' ),
	google_id_http_response( 200, str_repeat( 'x', 65537 ) ),
) as $badResponse ) {
	google_id_reset_http( array( $badResponse ) );
	$badSourceResult = ( new IARF_Google_Key_Source() )->read();
	google_id_assert( $badSourceResult instanceof WP_Error && 'google_identity_unavailable' === $badSourceResult->get_error_code(), 'bad, redirected, malformed, or oversized JWKS responses fail closed' );
}

// A separate process preloads foreign Firebase namespace classes to prove that
// a global Composer collision cannot satisfy the plugin's dependency check.
$foreignPathScript = 'namespace Firebase\\JWT { class JWT {} class JWK {} } namespace { '
	. 'class WP_Error { private $code; private $message; private $data; public function __construct($c="",$m="",$d=[]){$this->code=$c;$this->message=$m;$this->data=$d;} public function get_error_code(){return $this->code;} public function get_error_data(){return $this->data;} } '
	. 'define( "ABSPATH", "/" ); function __( $text, $domain = "" ) { return $text; } '
	. 'require ' . var_export( $plugin . '/inc/class-library-fit.php', true ) . '; '
	. 'require ' . var_export( $plugin . '/inc/identity/class-google-id-token-validator.php', true ) . '; '
	. '$v=new IARF_Google_ID_Token_Validator("client", static fn($force=false)=>["keys"=>[]]); '
	. '$r=$v->verify("eyJhbGciOiJSUzI1NiIsImtpZCI6InQifQ.eyJ4IjoxfQ.x", "1234567890123456"); '
	. 'echo $r instanceof WP_Error ? $r->get_error_code() : "unexpected"; }';
$foreignProcess = proc_open( array( PHP_BINARY, '-r', $foreignPathScript ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $foreignPipes );
if ( is_resource( $foreignProcess ) ) {
	fclose( $foreignPipes[0] );
	$foreignOutput = stream_get_contents( $foreignPipes[1] );
	$foreignError  = stream_get_contents( $foreignPipes[2] );
	fclose( $foreignPipes[1] );
	fclose( $foreignPipes[2] );
	$foreignStatus = proc_close( $foreignProcess );
	google_id_assert( 0 === $foreignStatus && '' === $foreignError && 'google_identity_unavailable' === $foreignOutput, 'a foreign Firebase namespace collision fails closed' );
} else {
	google_id_assert( false, 'foreign namespace collision subprocess could not start' );
}

// Other plugins ship their own php-jwt, and PHP loads whichever copy autoloads first. Any whole 7.x
// copy is accepted, an older line is not.
function google_id_foreign_copy_trusted( string $plugin, string $version ): string {
	$root = sys_get_temp_dir() . '/iarf-jwt-copy-' . bin2hex( random_bytes( 6 ) );
	mkdir( $root . '/vendor/firebase/php-jwt/src', 0700, true );
	mkdir( $root . '/vendor/composer', 0700, true );
	foreach ( glob( $plugin . '/vendor/firebase/php-jwt/src/*.php' ) as $file ) {
		copy( $file, $root . '/vendor/firebase/php-jwt/src/' . basename( $file ) );
	}
	file_put_contents( $root . '/vendor/composer/installed.json', json_encode( array( 'packages' => array( array( 'name' => 'firebase/php-jwt', 'version' => 'v' . $version, 'version_normalized' => $version . '.0' ) ) ) ) );
	$script = <<<'SCRIPT'
<?php
spl_autoload_register( static function ( $class ) { $prefix = 'Firebase\\JWT\\'; if ( str_starts_with( $class, $prefix ) ) { $file = getenv( 'JWT_SRC' ) . '/' . substr( $class, strlen( $prefix ) ) . '.php'; if ( is_file( $file ) ) { require $file; } } } );
class WP_Error {}
define( 'ABSPATH', __DIR__ . '/' );
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html( string $text ): string { return $text; }
require getenv( 'LIBRARY_FIT' );
require getenv( 'VALIDATOR' );
echo var_export( ( new ReflectionMethod( 'IARF_Google_ID_Token_Validator', 'firebase_dependency_is_trusted' ) )->invoke( new IARF_Google_ID_Token_Validator( 'client' ) ), true );
SCRIPT;
	file_put_contents( $root . '/probe.php', $script );
	$env = array( 'JWT_SRC' => $root . '/vendor/firebase/php-jwt/src', 'VALIDATOR' => $plugin . '/inc/identity/class-google-id-token-validator.php', 'LIBRARY_FIT' => $plugin . '/inc/class-library-fit.php' );
	$process = proc_open( array( PHP_BINARY, $root . '/probe.php' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, $env );
	$output = is_resource( $process ) ? stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] ) : 'no process';
	if ( is_resource( $process ) ) {
		proc_close( $process );
	}
	foreach ( array_merge( glob( $root . '/vendor/firebase/php-jwt/src/*.php' ), array( $root . '/vendor/composer/installed.json', $root . '/probe.php' ) ) as $file ) {
		unlink( $file );
	}
	foreach ( array( '/vendor/firebase/php-jwt/src', '/vendor/firebase/php-jwt', '/vendor/firebase', '/vendor/composer', '/vendor', '' ) as $dir ) {
		rmdir( $root . $dir );
	}
	return $output;
}
google_id_assert( 'true' === google_id_foreign_copy_trusted( $plugin, '7.1.0' ), 'another plugin\'s whole php-jwt 7.x copy is accepted' );
google_id_assert( 'false' === google_id_foreign_copy_trusted( $plugin, '6.11.1' ), 'an older php-jwt line from another plugin is refused' );

$versionDir = sys_get_temp_dir() . '/iarf-jwt-installed-' . bin2hex( random_bytes( 6 ) );
mkdir( $versionDir, 0700 );
$versionCases = array(
	'composer2' => array( json_encode( array( 'packages' => array( array( 'name' => 'other/pkg', 'version_normalized' => '1.0.0.0' ), array( 'name' => 'firebase/php-jwt', 'version_normalized' => '7.2.1.0' ) ) ) ), '7.2.1.0' ),
	'composer1' => array( json_encode( array( array( 'name' => 'firebase/php-jwt', 'version_normalized' => '7.0.2.0' ) ) ), '7.0.2.0' ),
	'branch'    => array( json_encode( array( 'packages' => array( array( 'name' => 'firebase/php-jwt', 'version_normalized' => 'dev-main' ) ) ) ), null ),
	'absent'    => array( json_encode( array( 'packages' => array() ) ), null ),
	'malformed' => array( '{', null ),
);
foreach ( $versionCases as $name => $case ) {
	file_put_contents( $versionDir . '/' . $name . '.json', $case[0] );
	google_id_assert( $case[1] === IARF_Google_ID_Token_Validator::installed_php_jwt_version( $versionDir . '/' . $name . '.json' ), 'Composer php-jwt version read: ' . $name );
	unlink( $versionDir . '/' . $name . '.json' );
}
google_id_assert( null === IARF_Google_ID_Token_Validator::installed_php_jwt_version( $versionDir . '/missing.json' ), 'a missing Composer record gives no version' );
rmdir( $versionDir );

// Failures name the check that failed, for the exchange log, and nothing from the token.
$reasonOf = static fn( $result ): string => $result instanceof WP_Error ? (string) ( $result->get_error_data()['reason'] ?? '' ) : 'accepted';
google_id_assert( 'decode_SignatureInvalidException' === $reasonOf( $validator->verify( $safeErrorToken, $google_id_nonce ) ), 'a bad signature is logged as such' );
google_id_assert( 'nonce' === $reasonOf( $validator->verify( google_id_token( $strongKey, google_id_claims( array(), $now ) ), 'another-nonce-0123456789' ) ), 'a nonce mismatch is logged as such' );

fwrite( STDOUT, "PASS: {$google_id_passes} Google ID token/key-source assertions\n" );
