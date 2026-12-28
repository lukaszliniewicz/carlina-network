<?php

declare(strict_types=1);


if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class WP_REST_Request {
	public int $body_reads = 0;
	public int $header_reads = 0;
	public function __construct( private string $body, private array $headers = [] ) {}
	public function get_body(): string { $this->body_reads++; return $this->body; }
	public function get_header( string $name ) { $this->header_reads++; return $this->headers[ strtolower( $name ) ] ?? null; }
}

final class WP_REST_Response {
	private array $headers = [];
	public function __construct( private $data = null, private int $status = 200 ) {}
	public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
	public function get_data() { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function get_headers(): array { return $this->headers; }
}

function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
	$data = $error->get_error_data();
	$status = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 500;
	return new WP_REST_Response(
		[ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $data ],
		$status
	);
}

function rest_ensure_response( $result ): WP_REST_Response {
	return new WP_REST_Response( $result );
}

function get_current_user_id(): int { return (int) ( $GLOBALS['registration_controller_user_id'] ?? 0 ); }
function get_option( string $name, $default = false ) { return $GLOBALS['registration_controller_options'][ $name ] ?? $default; }
function get_locale(): string { return 'en_US'; }
function apply_filters( string $hook, $value, ...$args ) { return $GLOBALS['registration_controller_filters'][ $hook ] ?? $value; }
function wp_salt( string $scheme = 'auth' ): string { return 'registration-controller-fixture-auth-salt'; }

final class RegistrationControllerFixtureForms {
	public int $read_count = 0;
	public function __construct( private array $schema ) {}
	public function read_public_schema(): array { $this->read_count++; return $this->schema; }
}

final class RegistrationControllerFixtureRegistration {
	public function __construct( private RegistrationControllerFixtureModule $module ) {}
	public function submit( array $answers, string $revision, string $key, ?string $locale = null, array $challenge = [] ) {
		$this->module->submit_calls++;
		$this->module->challenges[] = $challenge;
		$this->module->submitted[] = [ 'answers' => $answers, 'revision' => $revision, 'key' => $key, 'locale' => $locale ];
		if ( $this->module->submit_exception instanceof Throwable ) {
			throw $this->module->submit_exception;
		}
		return $this->module->submit_result;
	}
}

final class RegistrationControllerFixtureModule {
	public int $forms_calls = 0;
	public int $registration_calls = 0;
	public int $submit_calls = 0;
	public array $submitted = [];
	public array $challenges = [];
	public $submit_result = [ 'success' => true, 'fixture' => 'accepted' ];
	public ?Throwable $submit_exception = null;
	private RegistrationControllerFixtureForms $forms_service;
	private RegistrationControllerFixtureRegistration $registration_service;
	public function __construct( ?array $schema = null ) {
		$this->forms_service = new RegistrationControllerFixtureForms( $schema ?? registration_controller_legacy_schema() );
		$this->registration_service = new RegistrationControllerFixtureRegistration( $this );
	}
	public function forms(): RegistrationControllerFixtureForms { $this->forms_calls++; return $this->forms_service; }
	public function registration(): RegistrationControllerFixtureRegistration { $this->registration_calls++; return $this->registration_service; }
	public function forms_read_count(): int { return $this->forms_service->read_count; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require_once __DIR__ . '/fixtures/example-profile-preset.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-registration-controller.php';

$GLOBALS['registration_controller_user_id'] = 0;
$GLOBALS['registration_controller_options'] = [];
$GLOBALS['registration_controller_assertions'] = 0;

function registration_controller_assert( bool $condition, string $message ): void {
	$GLOBALS['registration_controller_assertions']++;
	if ( ! $condition ) {
		throw new RuntimeException( 'Registration controller fixture failed: ' . $message );
	}
}

function registration_controller_schema_revision(): string { return str_repeat( 'a', 64 ); }

function registration_controller_legacy_schema(): array {
	$items = [];
	foreach ( [ 'username', 'email', 'password', 'confirm_password' ] as $key ) {
		$items[] = [ 'id' => 'account-' . $key, 'kind' => 'account', 'key' => $key ];
	}
	foreach ( [ 'name', 'country', 'pronouns', 'organisation', 'chapter', 'function', 'bio', 'profile_email', 'phone', 'apps' ] as $key ) {
		$items[] = [ 'id' => 'profile-' . $key, 'kind' => 'profile', 'key' => 'iarf.' . $key ];
	}
	$preset = Example_Profile_Preset::data();
	$control_choices = [
		'iarf.membership' => [ 'org', 'chapter', 'individual', 'invited' ],
		'iarf.organisation' => $preset['organisations'],
		'iarf.chapter' => $preset['chapters'],
	];
	foreach ( $control_choices as $key => $values ) {
		$items[] = [ 'id' => 'control-' . $key, 'kind' => 'control', 'key' => $key, 'choices' => array_map( static fn( string $value ): array => [ 'value' => $value, 'label' => $value ], $values ) ];
	}
	$items[] = [ 'id' => 'consent-newsletter', 'kind' => 'consent', 'key' => 'newsletter' ];
	return [ 'revision' => registration_controller_schema_revision(), 'sections' => [ [ 'items' => $items ] ] ];
}

/** Invoke the real request boundary and verify its cache privacy headers on every response. */
function registration_controller_call( string $body, ?string $idempotency_key = null, int $user_id = 0, ?RegistrationControllerFixtureModule $module = null ): array {
	$GLOBALS['registration_controller_user_id'] = $user_id;
	$headers = null === $idempotency_key ? [] : [ 'idempotency-key' => $idempotency_key ];
	$request = new WP_REST_Request( $body, $headers );
	$module = $module ?? new RegistrationControllerFixtureModule();
	$factory_calls = 0;
	$controller = new IARF_Registration_Controller(
		static function() use ( &$factory_calls, $module ): RegistrationControllerFixtureModule {
			$factory_calls++;
			return $module;
		}
	);
	$response = $controller->register_user( $request );
	registration_controller_assert( $response instanceof WP_REST_Response, 'Controller returns a REST response.' );
	registration_controller_assert( 'private, no-store, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? null ), 'Every response is private and non-cacheable.' );
	registration_controller_assert( 'Authorization, Cookie' === ( $response->get_headers()['Vary'] ?? null ), 'Every response varies on authorization and cookie.' );
	return [ $response, $request, $module, $factory_calls ];
}

function registration_controller_modern_body( $answers, ?string $revision = null, array $extra = [] ): string {
	$body = [ 'answers' => $answers ];
	if ( null !== $revision ) {
		$body['schema_revision'] = $revision;
	}
	return json_encode( array_merge( $body, $extra ), JSON_THROW_ON_ERROR );
}

function registration_controller_assert_error( WP_REST_Response $response, int $status, string $code ): array {
	$data = $response->get_data();
	registration_controller_assert( $status === $response->get_status(), 'Error status is ' . $status . '.' );
	registration_controller_assert( is_array( $data ) && $code === ( $data['code'] ?? null ), 'Error code is ' . $code . '.' );
	return $data;
}

// Authentication rejects before reading the request or constructing the module.
$logged_in_module = new RegistrationControllerFixtureModule();
[$logged_in, $logged_in_request, $logged_in_module, $logged_in_factory_calls] = registration_controller_call( '{malformed secret request}', null, 17, $logged_in_module );
registration_controller_assert_error( $logged_in, 409, 'registration_logged_in' );
registration_controller_assert( 0 === $logged_in_request->body_reads && 0 === $logged_in_factory_calls && 0 === $logged_in_module->submit_calls, 'Logged-in rejection precedes body parsing and module effects.' );

$deep_json = str_repeat( '{"x":', 34 ) . '0' . str_repeat( '}', 34 );
$oversized_json = str_repeat( ' ', 524289 );
$invalid_modern_requests = [
	'malformed-json' => [ '{not-json-secret', 'valid-registration-key-0001', 'registration_request_invalid' ],
	'deep-json' => [ $deep_json, 'valid-registration-key-0001', 'registration_request_invalid' ],
	'oversized-json' => [ $oversized_json, 'valid-registration-key-0001', 'registration_request_invalid' ],
	'empty-body' => [ '', 'valid-registration-key-0001', 'registration_request_invalid' ],
	'nonobject-array' => [ '[]', 'valid-registration-key-0001', 'registration_request_invalid' ],
	'nonobject-null' => [ 'null', 'valid-registration-key-0001', 'registration_request_invalid' ],
	'nonobject-string' => [ '"answers"', 'valid-registration-key-0001', 'registration_request_invalid' ],
	'unknown-key' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'role' => 'owner' ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'missing-answers' => [ json_encode( [ 'schema_revision' => registration_controller_schema_revision() ], JSON_THROW_ON_ERROR ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'missing-schema-revision' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'bad-schema-revision' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], strtoupper( registration_controller_schema_revision() ) ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'missing-idempotency-key' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision() ), null, 'registration_request_invalid' ],
	'bad-idempotency-key' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision() ), 'bad key', 'registration_request_invalid' ],
	'answers-array' => [ registration_controller_modern_body( [ 'x' ], registration_controller_schema_revision() ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'answers-null' => [ registration_controller_modern_body( null, registration_controller_schema_revision() ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'answers-over-128' => [ registration_controller_modern_body( (object) array_fill_keys( array_map( static fn( int $index ): string => 'answer-' . $index, range( 1, 129 ) ), 'x' ), registration_controller_schema_revision() ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'website-nonempty' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'website' => 'bot-secret' ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'website-number' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'website' => 7 ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'website-null' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'website' => null ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'website-array' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'website' => [] ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'website-object' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'website' => (object) [ 'proof' => 1 ] ] ), 'valid-registration-key-0001', 'registration_request_invalid' ],
	'guard-nonempty' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'iarf_registration_guard' => 'bot-secret' ] ), 'valid-registration-key-0001', 'registration_spam' ],
	'guard-number' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'iarf_registration_guard' => 7 ] ), 'valid-registration-key-0001', 'registration_spam' ],
	'guard-null' => [ registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'iarf_registration_guard' => null ] ), 'valid-registration-key-0001', 'registration_spam' ],
];

foreach ( $invalid_modern_requests as $case => [ $body, $key, $code ] ) {
	$module = new RegistrationControllerFixtureModule();
	[$response, , $module, $factory_calls] = registration_controller_call( $body, $key, 0, $module );
	registration_controller_assert( 400 === $response->get_status(), $case . ' returns a safe 400 response.' );
	registration_controller_assert_error( $response, 400, $code );
	registration_controller_assert( 0 === $factory_calls && 0 === $module->forms_calls && 0 === $module->registration_calls && 0 === $module->submit_calls, $case . ' rejects before module effects.' );
}

// Managed answers remain nested arrays and reach submit once with the caller's schema and key.
$managed_answers_object = (object) [
	'field-uuid-1' => [ 'nested' => [ 'yes', 0, false ] ],
	'field-uuid-2' => 0,
	'field-uuid-3' => null,
	'field-uuid-4' => [],
];
$managed_answers = [
	'field-uuid-1' => [ 'nested' => [ 'yes', 0, false ] ],
	'field-uuid-2' => 0,
	'field-uuid-3' => null,
	'field-uuid-4' => [],
];
$managed_key = 'valid-registration-key-2026';
$managed_module = new RegistrationControllerFixtureModule();
[$managed_response, , $managed_module, $managed_factory_calls] = registration_controller_call(
	registration_controller_modern_body( $managed_answers_object, registration_controller_schema_revision(), [ 'iarf_registration_guard' => '' ] ),
	$managed_key,
	0,
	$managed_module
);
registration_controller_assert( 200 === $managed_response->get_status() && [ 'success' => true, 'fixture' => 'accepted' ] === $managed_response->get_data(), 'Valid managed submission returns the collaborator response.' );
registration_controller_assert( 1 === $managed_factory_calls && 0 === $managed_module->forms_calls && 1 === $managed_module->registration_calls && 1 === $managed_module->submit_calls, 'Valid managed request constructs one module and submits once.' );
registration_controller_assert( [ 'answers' => $managed_answers, 'revision' => registration_controller_schema_revision(), 'key' => $managed_key, 'locale' => null ] === $managed_module->submitted[0], 'Managed answers and identifiers pass through exactly, with no account locale when language is absent.' );

// The hidden box is empty on a real submission, and a nested answer named website is a question answer,
// never a top-level field.
$guard_module = new RegistrationControllerFixtureModule();
[$guard_response, , $guard_module] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'website' => 'https://example.org' ], registration_controller_schema_revision(), [ 'iarf_registration_guard' => '' ] ),
	$managed_key,
	0,
	$guard_module
);
registration_controller_assert( 200 === $guard_response->get_status() && [ 'success' => true, 'fixture' => 'accepted' ] === $guard_response->get_data(), 'A renamed empty guard accepts a registration.' );
registration_controller_assert( [ 'answers' => [ 'website' => 'https://example.org' ], 'revision' => registration_controller_schema_revision(), 'key' => $managed_key, 'locale' => null ] === $guard_module->submitted[0], 'A nested website answer survives an empty top-level guard.' );

// TR-52b1: the sign-up language choice rides beside the answers, mapped
// to the account locale; anything else is refused before the module.
// A site that names no languages offers its own alone.
$own_language_module = new RegistrationControllerFixtureModule();
[$own_language_response, , $own_language_module] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'language' => 'en' ] ),
	$managed_key,
	0,
	$own_language_module
);
registration_controller_assert( 200 === $own_language_response->get_status() && 'en_US' === $own_language_module->submitted[0]['locale'], 'The site\'s own language reaches submit as its account locale.' );
[$unnamed_response, , $unnamed_module, $unnamed_factory_calls] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'language' => 'pl' ] ),
	$managed_key,
	0,
	new RegistrationControllerFixtureModule()
);
registration_controller_assert_error( $unnamed_response, 400, 'registration_request_invalid' );
registration_controller_assert( 0 === $unnamed_factory_calls && 0 === $unnamed_module->submit_calls, 'A language the site does not name is refused before the module runs.' );

// The fields of an anti-spam tool travel beside the answers: a few names with text, or nothing at all.
$token = str_repeat( 'x', 9000 );
foreach ( [ [ [], [] ], [ [ 'challenge' => (object) [] ], [] ], [ [ 'challenge' => (object) [ 'cf-turnstile-response' => $token ] ], [ 'cf-turnstile-response' => $token ] ] ] as [ $extra, $expected ] ) {
	[$challenge_response, , $challenge_module] = registration_controller_call(
		registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), $extra ),
		$managed_key,
		0,
		new RegistrationControllerFixtureModule()
	);
	registration_controller_assert( 200 === $challenge_response->get_status() && [ $expected ] === $challenge_module->challenges, 'The fields of an anti-spam tool reach the sign-up as they were sent.' );
}
foreach ( [ 'token', null, [ 'token' ], (object) [ 'a b' => 'x' ], (object) [ '1' => 'x' ], (object) [ 'token' => 7 ], (object) [ 'token' => (object) [ 'x' => 'y' ] ], (object) [ 'token' => str_repeat( 'x', 16385 ) ], (object) array_fill_keys( [ 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i' ], 'x' ) ] as $bad_challenge ) {
	[$bad_response, , $bad_module] = registration_controller_call(
		registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'challenge' => $bad_challenge ] ),
		$managed_key,
		0,
		new RegistrationControllerFixtureModule()
	);
	registration_controller_assert_error( $bad_response, 400, 'registration_request_invalid' );
	registration_controller_assert( 0 === $bad_module->submit_calls, 'Malformed fields of an anti-spam tool never reach the sign-up.' );
}

// This site names three languages and the locale of each.
$GLOBALS['registration_controller_filters'] = [
	'iarf_network_interface_languages' => [ 'en', 'de', 'pl' ],
	'iarf_network_account_locales' => [ 'en' => 'en_US', 'de' => 'de_DE_formal', 'pl' => 'pl_PL' ],
];
$language_module = new RegistrationControllerFixtureModule();
[$language_response, , $language_module] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'language' => 'pl' ] ),
	$managed_key,
	0,
	$language_module
);
registration_controller_assert( 200 === $language_response->get_status() && 'pl_PL' === $language_module->submitted[0]['locale'], 'language pl reaches submit as the pl_PL account locale.' );
$german_module = new RegistrationControllerFixtureModule();
[$german_response, , $german_module] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'language' => 'de' ] ),
	$managed_key,
	0,
	$german_module
);
registration_controller_assert( 200 === $german_response->get_status() && 'de_DE_formal' === $german_module->submitted[0]['locale'], 'language de reaches submit as the de_DE_formal account locale.' );
foreach ( [ 'xx', 'PL', 'polish', '', 7, null, [ 'pl' ] ] as $bad_language ) {
	$bad_module = new RegistrationControllerFixtureModule();
	[$bad_response, , $bad_module, $bad_factory_calls] = registration_controller_call(
		registration_controller_modern_body( (object) [ 'field-1' => 'x' ], registration_controller_schema_revision(), [ 'language' => $bad_language ] ),
		$managed_key,
		0,
		$bad_module
	);
	registration_controller_assert_error( $bad_response, 400, 'registration_request_invalid' );
	registration_controller_assert( 0 === $bad_factory_calls && 0 === $bad_module->submit_calls, 'An invalid language is refused before the module runs.' );
}

// Downstream WP_Error response status and data survive the public boundary.
$downstream_error = new WP_Error( 'native_validation_failed', 'One field needs attention.', [ 'status' => 422, 'errors' => [ 'field-uuid-1' => 'Invalid choice.' ], 'retryable' => false ] );
$error_module = new RegistrationControllerFixtureModule();
$error_module->submit_result = $downstream_error;
[$downstream_response, , $error_module, $error_factory_calls] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'field-uuid-1' => 'bad' ], registration_controller_schema_revision() ),
	$managed_key,
	0,
	$error_module
);
$downstream_data = registration_controller_assert_error( $downstream_response, 422, 'native_validation_failed' );
registration_controller_assert( [ 'status' => 422, 'errors' => [ 'field-uuid-1' => 'Invalid choice.' ], 'retryable' => false ] === $downstream_data['data'], 'Downstream WP_Error data is retained.' );
registration_controller_assert( 1 === $error_factory_calls && 1 === $error_module->submit_calls, 'Downstream validation is returned after one submit.' );

// Exceptions from a collaborator stay generic and contain neither raw input nor exception text.
$private_marker = 'raw-input-and-private-provider-detail-7e1a';
$throw_module = new RegistrationControllerFixtureModule();
$throw_module->submit_exception = new RuntimeException( 'provider failure ' . $private_marker );
[$throw_response, , $throw_module, $throw_factory_calls] = registration_controller_call(
	registration_controller_modern_body( (object) [ 'field-uuid-1' => $private_marker ], registration_controller_schema_revision() ),
	$managed_key,
	0,
	$throw_module
);
$throw_data = registration_controller_assert_error( $throw_response, 503, 'registration_unavailable' );
$throw_json = json_encode( $throw_data, JSON_THROW_ON_ERROR );
registration_controller_assert( 'Registration is unavailable. Please try again.' === $throw_data['message'] && [ 'status' => 503 ] === $throw_data['data'], 'Collaborator exception maps to the generic safe error.' );
registration_controller_assert( ! str_contains( $throw_json, $private_marker ) && 1 === $throw_factory_calls && 1 === $throw_module->submit_calls, 'Exception response leaks no raw input or exception detail.' );

// A flat browser payload from before the form release is refused, even while the optional preset is on.
$GLOBALS['registration_controller_options'][ 'iarf_profile_preset_v1' ] = '1';
$flat_module = new RegistrationControllerFixtureModule();
[$flat_response, , $flat_module, $flat_factory] = registration_controller_call(
	json_encode( [
		'username' => 'legacy-user',
		'email' => 'legacy@example.test',
		'password' => 'legacy-password',
		'name' => 'Legacy Member',
		'country' => 'Netherlands',
		'newsletter_subscribed' => true,
	], JSON_THROW_ON_ERROR ),
	null,
	0,
	$flat_module
);
registration_controller_assert_error( $flat_response, 400, 'registration_request_invalid' );
registration_controller_assert( 0 === $flat_factory && 0 === $flat_module->submit_calls, 'A flat payload never reaches the module.' );

echo 'Registration controller tests passed (' . $GLOBALS['registration_controller_assertions'] . " assertions).\n";
