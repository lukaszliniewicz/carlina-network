<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public array $errors;
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {
		$this->errors = [ $code => [ $message ] ];
	}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
	public function get_all_error_data( $code = '' ): array { return [ $this->data ]; }
}

final class WP_REST_Response {
	private array $headers = [];
	public function __construct( private $data = null, private int $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function set_data( $data ): void { $this->data = $data; }
	public function get_status(): int { return $this->status; }
	public function header( $name, $value ): void { $this->headers[(string) $name] = (string) $value; }
	public function get_headers(): array { return $this->headers; }
}

final class Profile_Manager_Test_Request {
	public function __construct(
		private string $method,
		private string $route,
		private ?string $body = '',
		private array $headers = [],
		private array $url_params = [],
		private array $query = []
	) {}
	public function get_param( $name ) { return $this->query[ $name ] ?? null; }
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_body(): ?string { return $this->body; }
	public function get_url_params(): array { return $this->url_params; }
	public function get_header( $name ): string {
		foreach ( $this->headers as $header_name => $value ) {
			if ( 0 === strcasecmp( (string) $header_name, (string) $name ) ) {
				return (string) $value;
			}
		}
		return '';
	}
}

final class Profile_Manager_Test_Fields {
	public array $calls = [];
	public function read_admin_state() { return $this->record( 'read_admin_state', [] ); }
	public function read_field( $key ) { return $this->record( 'read_field', [ $key ] ); }
	public function preview_update( $key, $patch, $configuration_revision, $native_signature ) { return $this->record( 'preview_update', func_get_args() ); }
	public function create_field( $input, $configuration_revision, $native_signature, $actor_id, $idempotency_key ) { return $this->record( 'create_field', func_get_args() ); }
	public function update_field( $key, $patch, $configuration_revision, $native_signature, $impact_token, $actor_id, $idempotency_key ) { return $this->record( 'update_field', func_get_args() ); }
	private function record( string $name, array $arguments ): array { $this->calls[] = [ $name, $arguments ]; return [ 'operation' => $name, 'arguments' => $arguments ]; }
}

final class Profile_Manager_Test_Forms {
	public array $calls = [];
	public $public_result = null;
	public $test_result = null;
	public $operations_result = null;
	public $integration_preview_result = null;
	public $integration_save_result = null;
	public array $integration_read_result = [
		'configuration_revision' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
		'native_signature' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
		'source' => 'fixture',
		'integrations' => [ 'controls' => [], 'consents' => [], 'transforms' => [] ],
	];
	public $submission_context = null;
	public function read_public_schema() { return null !== $this->public_result ? $this->public_result : $this->record( 'read_public_schema', [] ); }
	public function read_submission_context() { $this->record( 'read_submission_context', [] ); return $this->submission_context; }
	public function read_public_form() { $this->record( 'read_public_form', [] ); return $this->submission_context; }
	public function read_admin_state() { return $this->record( 'read_admin_state', [] ); }
	public function read_integration_configuration() { $this->record( 'read_integration_configuration', [] ); return $this->integration_read_result; }
	public function preview_integration_configuration( $integrations, $configuration_revision, $native_signature ) { $result = $this->record( 'preview_integration_configuration', func_get_args() ); return null !== $this->integration_preview_result ? $this->integration_preview_result : $result; }
	public function save_integration_configuration( $integrations, $configuration_revision, $native_signature, $impact_token ) { $result = $this->record( 'save_integration_configuration', func_get_args() ); return null !== $this->integration_save_result ? $this->integration_save_result : $result; }
	public function preview_draft( $composition, $configuration_revision, $native_signature ) { return $this->record( 'preview_draft', func_get_args() ); }
	public function test_draft( $composition, $answers, $configuration_revision, $native_signature ) { $result = $this->record( 'test_draft', func_get_args() ); return null !== $this->test_result ? $this->test_result : $result; }
	public function apply_draft_operations( $operations, $configuration_revision, $native_signature ) { $result = $this->record( 'apply_draft_operations', func_get_args() ); return null !== $this->operations_result ? $this->operations_result : $result; }
	public function preview_draft_operations( $operations, $configuration_revision, $native_signature ) { return $this->record( 'preview_draft_operations', func_get_args() ); }
	public function save_draft( $composition, $configuration_revision, $native_signature ) { return $this->record( 'save_draft', func_get_args() ); }
	public function publish( $configuration_revision, $native_signature, $actor_id ) { return $this->record( 'publish', func_get_args() ); }
	public function restore( $revision, $configuration_revision, $native_signature, $actor_id ) { return $this->record( 'restore', func_get_args() ); }
	public function set_enabled( $enabled, $configuration_revision, $native_signature ) { return $this->record( 'set_enabled', func_get_args() ); }
	private function record( string $name, array $arguments ): array { $this->calls[] = [ $name, $arguments ]; return [ 'operation' => $name, 'arguments' => $arguments ]; }
}

final class Profile_Manager_Test_Module {
	public function __construct( public Profile_Manager_Test_Forms $form_service, public Profile_Manager_Test_Fields $field_service ) {}
	public function forms(): Profile_Manager_Test_Forms { return $this->form_service; }
	public function fields(): Profile_Manager_Test_Fields { return $this->field_service; }
}

$GLOBALS['profile_manager_routes'] = [];
$GLOBALS['profile_manager_actor_id'] = 0;
$GLOBALS['profile_manager_can_manage'] = false;
$GLOBALS['profile_manager_registry_result'] = null;

function get_privacy_policy_url(): string { return 'https://example.test/privacy/'; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
/** Mirrors WordPress 7.0.7 error conversion for this fixture's single-error cases. */
function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
	$status = array_reduce(
		$error->get_all_error_data(),
		static function( int $status, $error_data ): int {
			if ( is_array( $error_data ) && isset( $error_data['status'] ) && is_numeric( $error_data['status'] ) ) {
				$status = (int) $error_data['status'];
			}
			return $status;
		},
		500
	);
	$errors = [];
	foreach ( (array) $error->errors as $code => $messages ) {
		$all_data = $error->get_all_error_data( $code );
		$last_data = array_pop( $all_data );
		foreach ( (array) $messages as $message ) {
			$formatted = [ 'code' => $code, 'message' => $message, 'data' => $last_data ];
			if ( $all_data ) {
				$formatted['additional_data'] = $all_data;
			}
			$errors[] = $formatted;
		}
	}
	$data = $errors[0];
	if ( count( $errors ) > 1 ) {
		array_shift( $errors );
		$data['additional_errors'] = $errors;
	}
	return new WP_REST_Response( $data, $status );
}
function get_current_user_id(): int { return (int) $GLOBALS['profile_manager_actor_id']; }
function current_user_can( $capability ): bool { return 'manage_options' === $capability && (bool) $GLOBALS['profile_manager_can_manage']; }
function __return_true(): bool { return true; }
function apply_filters( $hook, $value ) {
	if ( 'iarf_registration_integrations' === $hook && null !== $GLOBALS['profile_manager_registry_result'] ) {
		return $GLOBALS['profile_manager_registry_result'];
	}
	return $value;
}
function register_rest_route( $namespace, $route, $definitions ): void {
	$endpoints = isset( $definitions['methods'] ) ? [ $definitions ] : $definitions;
	foreach ( $endpoints as $definition ) {
		$GLOBALS['profile_manager_routes'][] = [ $namespace, $route, $definition ];
	}
}
function iarf_rate_limit_identity( $bucket, $identity, $limit, $window_seconds ) { return false; }
function sanitize_text_field( $value ): string { return (string) $value; }
function wp_unslash( $value ) { return $value; }

foreach ( [
	'class-policy-action.php',
	'class-access-context.php',
	'class-resource-reference.php',
	'class-policy-decision.php',
	'class-policy-kernel.php',
	'class-route-policy-inventory.php',
	'class-service-authentication-context.php',
	'class-policy-repository.php',
	'class-projection-registry.php',
	'class-cache-classification-matrix.php',
	'class-rest-policy-enforcer.php',
] as $security_file ) {
	require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/' . $security_file;
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/client-address.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-manager-module.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-profile-manager-controller.php';

function profile_manager_assert( bool $condition, string $message ): void {
	static $passes = 0;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	$GLOBALS['profile_manager_passes'] = ++$passes;
}

function profile_manager_assert_error( $response, string $code, string $message, int $status, string $context ): void {
	profile_manager_assert( $response instanceof WP_REST_Response, "{$context} returns a REST response" );
	if ( ! $response instanceof WP_REST_Response ) {
		return;
	}
	profile_manager_assert( $status === $response->get_status(), "{$context} has HTTP status {$status}" );
	profile_manager_assert(
		[ 'code' => $code, 'message' => $message, 'data' => [ 'status' => $status ] ] === $response->get_data(),
		"{$context} uses the standard REST error body"
	);
	profile_manager_assert(
		'no-store, private' === ( $response->get_headers()['Cache-Control'] ?? null )
		&& 'Authorization, Cookie' === ( $response->get_headers()['Vary'] ?? null ),
		"{$context} carries canonical no-store response headers"
	);
}

function profile_manager_json( array $value ): string { return (string) json_encode( $value, JSON_UNESCAPED_SLASHES ); }
function profile_manager_callback_name( $callback ): string {
	return is_array( $callback ) && is_object( $callback[0] ?? null )
		? get_class( $callback[0] ) . '::' . (string) ( $callback[1] ?? '' )
		: (string) $callback;
}

$root = dirname( __DIR__ );
$fields = new Profile_Manager_Test_Fields();
$forms = new Profile_Manager_Test_Forms();
$module = new Profile_Manager_Test_Module( $forms, $fields );
$factory_calls = 0;
$controller = new IARF_Profile_Manager_Controller( static function() use ( &$factory_calls, $module ) {
	$factory_calls++;
	return $module;
} );
$controller->register_routes();

$expected_routes = [
	[ 'GET', '/registration-schema', 'registration_schema', '__return_true' ],
	[ 'GET', '/admin/profile-fields', 'read_profile_fields', 'authorize_admin' ],
	[ 'POST', '/admin/profile-fields', 'create_profile_field', 'authorize_admin' ],
	[ 'GET', '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', 'read_profile_field', 'authorize_admin' ],
	[ 'PUT', '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})', 'update_profile_field', 'authorize_admin' ],
	[ 'POST', '/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})/preview', 'preview_profile_field', 'authorize_admin' ],
	[ 'GET', '/admin/registration-form', 'read_registration_form', 'authorize_admin' ],
	[ 'POST', '/admin/registration-form/preview', 'preview_registration_form', 'authorize_admin' ],
	[ 'POST', '/admin/registration-form/test', 'test_registration_form', 'authorize_admin' ],
	[ 'PATCH', '/admin/registration-form/operations', 'apply_registration_form_operations', 'authorize_admin' ],
	[ 'POST', '/admin/registration-form/operations/preview', 'preview_registration_form_operations', 'authorize_admin' ],
	[ 'PUT', '/admin/registration-form/draft', 'save_registration_form_draft', 'authorize_admin' ],
	[ 'POST', '/admin/registration-form/publish', 'publish_registration_form', 'authorize_admin' ],
	[ 'POST', '/admin/registration-form/restore', 'restore_registration_form', 'authorize_admin' ],
	[ 'POST', '/admin/registration-form/enabled', 'set_registration_enabled', 'authorize_admin' ],
	[ 'GET', '/admin/registration-integrations', 'read_registration_integrations', 'authorize_admin' ],
	[ 'PUT', '/admin/registration-integrations', 'save_registration_integrations', 'authorize_admin' ],
	[ 'POST', '/admin/registration-integrations/preview', 'preview_registration_integrations', 'authorize_admin' ],
];
profile_manager_assert( 18 === count( $GLOBALS['profile_manager_routes'] ), 'all eighteen REST endpoint variants are registered' );
foreach ( $expected_routes as [ $method, $path, $callback, $permission ] ) {
	$found = false;
	foreach ( $GLOBALS['profile_manager_routes'] as [ $namespace, $registered_path, $definition ] ) {
		$callback_name = profile_manager_callback_name( $definition['callback'] ?? null );
		$permission_name = profile_manager_callback_name( $definition['permission_callback'] ?? null );
		if ( 'iarf/v1' === $namespace && $path === $registered_path && $method === $definition['methods'] && str_ends_with( $callback_name, '::' . $callback ) ) {
			$found = '__return_true' === $permission
				? '__return_true' === $permission_name
				: str_ends_with( $permission_name, '::' . $permission );
			profile_manager_assert( $found, "{$method} {$path} has its required permission callback" );
			profile_manager_assert( is_callable( $definition['callback'] ), "{$method} {$path} callback is callable" );
			break;
		}
	}
	profile_manager_assert( $found, "{$method} {$path} is registered with the expected handler" );
}

$admin_body = profile_manager_json( [
	'definition' => [ 'name' => 'Preferred name' ],
	'policy' => [ 'enabled' => true ],
	'configuration_revision' => str_repeat( 'a', 64 ),
	'native_signature' => str_repeat( 'b', 64 ),
] );
$GLOBALS['profile_manager_actor_id'] = 0;
$GLOBALS['profile_manager_can_manage'] = false;
$permission_error = $controller->authorize_admin( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/profile-fields' ) );
profile_manager_assert( is_wp_error( $permission_error ) && 'profile_management_forbidden' === $permission_error->get_error_code(), 'permission callback denies anonymous actor' );
$direct_denied = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', $admin_body ) );
profile_manager_assert_error( $direct_denied, 'profile_management_forbidden', 'Profile management requires administrator access.', 403, 'direct forbidden response' );
$denied_form_test = $controller->test_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test', '{}' ) );
profile_manager_assert_error( $denied_form_test, 'profile_management_forbidden', 'Profile management requires administrator access.', 403, 'form test forbidden response' );
$denied_form_operations = $controller->apply_registration_form_operations( new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations', '{}' ) );
profile_manager_assert_error( $denied_form_operations, 'profile_management_forbidden', 'Profile management requires administrator access.', 403, 'form operations forbidden response' );
$denied_integrations = $controller->read_registration_integrations( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/registration-integrations', null ) );
profile_manager_assert_error( $denied_integrations, 'profile_management_forbidden', 'Profile management requires administrator access.', 403, 'integration read forbidden response' );
$denied_integration_preview = $controller->preview_registration_integrations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-integrations/preview', '{}' ) );
profile_manager_assert_error( $denied_integration_preview, 'profile_management_forbidden', 'Profile management requires administrator access.', 403, 'integration preview forbidden response' );
profile_manager_assert( 0 === $factory_calls && [] === $fields->calls && [] === $forms->calls, 'unauthorized permission and direct calls do not construct services or invoke operations' );
$GLOBALS['profile_manager_actor_id'] = 41;
$GLOBALS['profile_manager_can_manage'] = false;
$capability_denied = $controller->read_profile_fields( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/profile-fields' ) );
profile_manager_assert_error( $capability_denied, 'profile_management_forbidden', 'Profile management requires administrator access.', 403, 'capability forbidden response' );
profile_manager_assert( 0 === $factory_calls, 'positive actor without manage_options is denied before service construction' );

$GLOBALS['profile_manager_actor_id'] = 41;
$GLOBALS['profile_manager_can_manage'] = true;
$unknown_body = profile_manager_json( [
	'definition' => [ 'name' => 'Preferred name' ],
	'policy' => [ 'enabled' => true ],
	'configuration_revision' => str_repeat( 'a', 64 ),
	'native_signature' => str_repeat( 'b', 64 ),
	'actor_id' => 99,
] );
$invalid = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', $unknown_body ) );
profile_manager_assert_error( $invalid, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'invalid envelope response' );
$invalid_list = $controller->save_registration_form_draft( new Profile_Manager_Test_Request( 'PUT', '/iarf/v1/admin/registration-form/draft', '[]' ) );
profile_manager_assert_error( $invalid_list, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'invalid list response' );
$oversized = $controller->save_registration_form_draft( new Profile_Manager_Test_Request( 'PUT', '/iarf/v1/admin/registration-form/draft', str_repeat( ' ', 524289 ) ) );
profile_manager_assert_error( $oversized, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'oversized body response' );
foreach ( [ 'configuration_revision', 'native_signature' ] as $token_key ) {
	$bad_tokens = [ 'definition' => [ 'name' => 'Preferred name' ], 'policy' => [ 'enabled' => true ], 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ];
	$bad_tokens[ $token_key ] .= "\n";
	$bad_token = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', profile_manager_json( $bad_tokens ) ) );
	profile_manager_assert_error( $bad_token, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'newline token response' );
}
profile_manager_assert( 0 === $factory_calls && [] === $fields->calls && [] === $forms->calls, 'invalid and oversized requests do not construct services or invoke operations' );

$key = 'stable-key-123456789';
$created = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', $admin_body, [ 'Idempotency-Key' => $key ] ) );
profile_manager_assert( $created instanceof WP_REST_Response && 201 === $created->get_status(), 'successful field creation returns 201' );
profile_manager_assert( [ 'operation' => 'create_field', 'arguments' => [ [ 'definition' => [ 'name' => 'Preferred name' ], 'policy' => [ 'enabled' => true ] ], str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), 41, $key ] ] === $created->get_data(), 'create forwards exact split input, runtime actor and caller key' );
profile_manager_assert( 'no-store, private' === $created->get_headers()['Cache-Control'] && 'Authorization, Cookie' === $created->get_headers()['Vary'], 'success uses canonical no-store response headers' );
profile_manager_assert( 1 === $factory_calls, 'first valid request creates one request-local service bundle' );

$route_key = 'favorite_color';
$field_params = [ 'field_key' => $route_key ];
$preview_body = profile_manager_json( [
	'definition' => null,
	'policy' => [ 'enabled' => true ],
	'configuration_revision' => str_repeat( 'c', 64 ),
	'native_signature' => str_repeat( 'd', 64 ),
] );
$preview = $controller->preview_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields/' . $route_key . '/preview', $preview_body, [ 'Idempotency-Key' => 'invalid key deliberately ignored' ], $field_params ) );
profile_manager_assert( $preview instanceof WP_REST_Response && 200 === $preview->get_status(), 'field preview returns 200 and ignores the caller idempotency header' );
profile_manager_assert( [ 'preview_update', [ $route_key, [ 'definition' => null, 'policy' => [ 'enabled' => true ] ], str_repeat( 'c', 64 ), str_repeat( 'd', 64 ) ] ] === end( $fields->calls ), 'field preview forwards the route key and tokens unchanged' );
profile_manager_assert( 1 === count( array_filter( $fields->calls, static fn( $call ) => in_array( $call[0], [ 'create_field', 'update_field' ], true ) ) ), 'preview does not invoke a field mutation' );

$update_body = profile_manager_json( [
	'definition' => null,
	'policy' => [ 'enabled' => false ],
	'configuration_revision' => str_repeat( 'e', 64 ),
	'native_signature' => str_repeat( 'f', 64 ),
	'impact_token' => str_repeat( '1', 64 ),
] );
$updated = $controller->update_profile_field( new Profile_Manager_Test_Request( 'PUT', '/iarf/v1/admin/profile-fields/' . $route_key, $update_body, [ 'Idempotency-Key' => $key ], $field_params ) );
profile_manager_assert( $updated instanceof WP_REST_Response && 200 === $updated->get_status(), 'successful field update returns 200' );
profile_manager_assert( [ 'update_field', [ $route_key, [ 'definition' => null, 'policy' => [ 'enabled' => false ] ], str_repeat( 'e', 64 ), str_repeat( 'f', 64 ), str_repeat( '1', 64 ), 41, $key ] ] === end( $fields->calls ), 'update forwards exact patch, impact token, runtime actor and caller key' );

$publish_body = profile_manager_json( [ 'configuration_revision' => str_repeat( '2', 64 ), 'native_signature' => str_repeat( '3', 64 ) ] );
$published = $controller->publish_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/publish', $publish_body ) );
profile_manager_assert( $published instanceof WP_REST_Response && 200 === $published->get_status(), 'form publish returns 200' );
profile_manager_assert( [ 'publish', [ str_repeat( '2', 64 ), str_repeat( '3', 64 ), 41 ] ] === end( $forms->calls ), 'publish actor is sourced from the authenticated runtime' );

$composition = [ 'schema_version' => 1, 'form_key' => 'main', 'title' => 'Join', 'description' => '', 'sections' => [] ];
$preview_form_body = profile_manager_json( [ 'composition' => $composition, 'configuration_revision' => str_repeat( '4', 64 ), 'native_signature' => str_repeat( '5', 64 ) ] );
$form_mutations_before_preview = count( array_filter( $forms->calls, static fn( $call ) => in_array( $call[0], [ 'save_draft', 'publish', 'restore', 'set_enabled' ], true ) ) );
$form_preview = $controller->preview_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/preview', $preview_form_body ) );
profile_manager_assert( $form_preview instanceof WP_REST_Response && 200 === $form_preview->get_status(), 'registration preview returns 200' );
profile_manager_assert( [ 'preview_draft', [ $composition, str_repeat( '4', 64 ), str_repeat( '5', 64 ) ] ] === end( $forms->calls ), 'registration preview invokes only the declared preview interface with unchanged tokens' );
profile_manager_assert( $form_mutations_before_preview === count( array_filter( $forms->calls, static fn( $call ) => in_array( $call[0], [ 'save_draft', 'publish', 'restore', 'set_enabled' ], true ) ) ), 'preview does not invoke a form mutation' );

$test_answers = [ 'profile-count' => '12' ];
$test_form_body = profile_manager_json( [
	'composition' => $composition,
	'answers' => $test_answers,
	'configuration_revision' => str_repeat( '8', 64 ),
	'native_signature' => str_repeat( '9', 64 ),
] );
$form_test = $controller->test_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test', $test_form_body ) );
profile_manager_assert( $form_test instanceof WP_REST_Response && 200 === $form_test->get_status(), 'registration test returns 200' );
profile_manager_assert( [ 'test_draft', [ $composition, $test_answers, str_repeat( '8', 64 ), str_repeat( '9', 64 ) ] ] === end( $forms->calls ), 'registration test forwards only the exact composition, synthetic answers and revision guards' );
$forms->test_result = new WP_Error( 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', [ 'status' => 409 ] );
$test_conflict = $controller->test_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test', $test_form_body ) );
profile_manager_assert_error( $test_conflict, 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', 409, 'registration test conflict response' );
$forms->test_result = null;

$operations = [ [ 'op' => 'update_section', 'section_id' => 'main', 'patch' => [ 'title' => 'Updated' ] ] ];
$operations_body = profile_manager_json( [
	'operations' => $operations,
	'configuration_revision' => str_repeat( 'a', 64 ),
	'native_signature' => str_repeat( 'b', 64 ),
] );
$form_operations = $controller->apply_registration_form_operations( new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations', $operations_body ) );
profile_manager_assert( $form_operations instanceof WP_REST_Response && 200 === $form_operations->get_status(), 'registration operations return 200' );
profile_manager_assert( [ 'apply_draft_operations', [ $operations, str_repeat( 'a', 64 ), str_repeat( 'b', 64 ) ] ] === end( $forms->calls ), 'registration operations forward the exact operation list and revision guards' );
$forms->operations_result = new WP_Error( 'registration_draft_operation_invalid', 'Registration draft operation is invalid.', [ 'status' => 400 ] );
$operations_error = $controller->apply_registration_form_operations( new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations', $operations_body ) );
profile_manager_assert_error( $operations_error, 'registration_draft_operation_invalid', 'Registration draft operation is invalid.', 400, 'registration operations validation response' );
$forms->operations_result = null;

$form_operations_preview = $controller->preview_registration_form_operations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/operations/preview', $operations_body ) );
profile_manager_assert( $form_operations_preview instanceof WP_REST_Response && 200 === $form_operations_preview->get_status(), 'registration operation preview returns 200' );
profile_manager_assert( [ 'preview_draft_operations', [ $operations, str_repeat( 'a', 64 ), str_repeat( 'b', 64 ) ] ] === end( $forms->calls ), 'registration operation preview forwards the exact operation list and revision guards' );
$invalid_operations_preview = $controller->preview_registration_form_operations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/operations/preview', '{"operations":{},"configuration_revision":"' . str_repeat( 'a', 64 ) . '","native_signature":"' . str_repeat( 'b', 64 ) . '"}' ) );
profile_manager_assert_error( $invalid_operations_preview, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'invalid operation preview JSON shape response' );

$factory_before_bad_answers = $factory_calls;
$invalid_answer_shape = $controller->test_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test', '{"composition":{},"answers":{"profile-count":{}},"configuration_revision":"' . str_repeat( '8', 64 ) . '","native_signature":"' . str_repeat( '9', 64 ) . '"}' ) );
profile_manager_assert_error( $invalid_answer_shape, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'invalid answer JSON shape response' );
profile_manager_assert( $factory_before_bad_answers === $factory_calls, 'malformed answer types are rejected before constructing the service bundle' );
$unexpected_test_body = profile_manager_json( [ 'composition' => $composition, 'answers' => $test_answers, 'configuration_revision' => str_repeat( '8', 64 ), 'native_signature' => str_repeat( '9', 64 ), 'actor_id' => 99 ] );
$unexpected_test_envelope = $controller->test_registration_form( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test', $unexpected_test_body ) );
profile_manager_assert_error( $unexpected_test_envelope, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'unexpected test envelope key response' );
profile_manager_assert( $factory_before_bad_answers === $factory_calls, 'unexpected test fields are rejected before constructing the service bundle' );

$factory_before_bad_operations = $factory_calls;
$invalid_operations_shape = $controller->apply_registration_form_operations( new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations', '{"operations":{},"configuration_revision":"' . str_repeat( 'a', 64 ) . '","native_signature":"' . str_repeat( 'b', 64 ) . '"}' ) );
profile_manager_assert_error( $invalid_operations_shape, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'invalid operations JSON shape response' );
profile_manager_assert( $factory_before_bad_operations === $factory_calls, 'non-list operation payloads are rejected before constructing the service bundle' );
$unexpected_operations_body = profile_manager_json( [ 'operations' => $operations, 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ), 'actor_id' => 99 ] );
$unexpected_operations_envelope = $controller->apply_registration_form_operations( new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations', $unexpected_operations_body ) );
profile_manager_assert_error( $unexpected_operations_envelope, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'unexpected operations envelope key response' );
profile_manager_assert( $factory_before_bad_operations === $factory_calls, 'unexpected operation fields are rejected before constructing the service bundle' );

$strict_bool = $controller->set_registration_enabled( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/enabled', profile_manager_json( [ 'enabled' => 'false', 'configuration_revision' => str_repeat( '6', 64 ), 'native_signature' => str_repeat( '7', 64 ) ] ) ) );
profile_manager_assert_error( $strict_bool, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'invalid boolean response' );
$enabled = $controller->set_registration_enabled( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/enabled', profile_manager_json( [ 'enabled' => false, 'configuration_revision' => str_repeat( '6', 64 ), 'native_signature' => str_repeat( '7', 64 ) ] ) ) );
profile_manager_assert( $enabled instanceof WP_REST_Response && [ 'set_enabled', [ false, str_repeat( '6', 64 ), str_repeat( '7', 64 ) ] ] === end( $forms->calls ), 'strict JSON boolean and revision values reach the domain unchanged' );

$integration_data = [
	'controls' => [ 'membership.kind' => [ 'kind' => 'single_choice', 'label' => 'Membership', 'help' => '', 'choices' => [] ] ],
	'consents' => [],
	'transforms' => [],
];
$integration_preview_body = [ 'integrations' => $integration_data, 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ];
$integration_read = $controller->read_registration_integrations( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/registration-integrations', null ) );
$integration_read_json = $integration_read instanceof WP_REST_Response ? json_encode( $integration_read->get_data() ) : false;
profile_manager_assert( $integration_read instanceof WP_REST_Response && [ 'read_integration_configuration', [] ] === end( $forms->calls ), 'integration GET maps to the guarded form service read' );
profile_manager_assert( is_string( $integration_read_json ) && false !== strpos( $integration_read_json, '"controls":{}' ) && false !== strpos( $integration_read_json, '"consents":{}' ) && false !== strpos( $integration_read_json, '"transforms":{}' ), 'empty integration maps serialize as JSON objects reusable by typed preview requests' );
$integration_preview = $controller->preview_registration_integrations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-integrations/preview', profile_manager_json( $integration_preview_body ) ) );
profile_manager_assert( $integration_preview instanceof WP_REST_Response && [ 'preview_integration_configuration', [ $integration_data, str_repeat( 'a', 64 ), str_repeat( 'b', 64 ) ] ] === end( $forms->calls ), 'integration preview forwards the exact portable configuration and revision guards' );
$integration_save_body = $integration_preview_body + [ 'impact_token' => str_repeat( 'c', 64 ) ];
$integration_save = $controller->save_registration_integrations( new Profile_Manager_Test_Request( 'PUT', '/iarf/v1/admin/registration-integrations', profile_manager_json( $integration_save_body ) ) );
profile_manager_assert( $integration_save instanceof WP_REST_Response && [ 'save_integration_configuration', [ $integration_data, str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), str_repeat( 'c', 64 ) ] ] === end( $forms->calls ), 'integration save forwards the CAS impact token without requiring a field idempotency header' );
$calls_before_bad_integration = count( $forms->calls );
$unknown_integration_envelope = $integration_preview_body + [ 'ignored' => true ];
$unknown_integration = $controller->preview_registration_integrations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-integrations/preview', profile_manager_json( $unknown_integration_envelope ) ) );
profile_manager_assert_error( $unknown_integration, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'unknown integration envelope response' );
profile_manager_assert( $calls_before_bad_integration === count( $forms->calls ), 'unknown integration envelope keys are rejected before service access' );
$invalid_integration_shape = $controller->preview_registration_integrations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-integrations/preview', '{"integrations":[],"configuration_revision":"' . str_repeat( 'a', 64 ) . '","native_signature":"' . str_repeat( 'b', 64 ) . '"}' ) );
profile_manager_assert_error( $invalid_integration_shape, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'array integration envelope response' );
$forms->integration_preview_result = new WP_Error( 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', [ 'status' => 409 ] );
$stale_integration_preview = $controller->preview_registration_integrations( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-integrations/preview', profile_manager_json( $integration_preview_body ) ) );
profile_manager_assert_error( $stale_integration_preview, 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', 409, 'stale integration preview response' );
$forms->integration_preview_result = null;
$forms->integration_save_result = new WP_Error( 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', [ 'status' => 409 ] );
$stale_integration_save = $controller->save_registration_integrations( new Profile_Manager_Test_Request( 'PUT', '/iarf/v1/admin/registration-integrations', profile_manager_json( $integration_save_body ) ) );
profile_manager_assert_error( $stale_integration_save, 'registration_configuration_conflict', 'Registration configuration changed. Reload and try again.', 409, 'stale integration save response' );
$forms->integration_save_result = null;

$missing_key = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', $admin_body ) );
profile_manager_assert_error( $missing_key, 'idempotency_required', 'A stable Idempotency-Key is required.', 400, 'missing idempotency key response' );
$create_calls_before = count( array_filter( $fields->calls, static fn( $call ) => 'create_field' === $call[0] ) );
$null_definition = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', profile_manager_json( [
	'definition' => null,
	'policy' => [ 'enabled' => true ],
	'configuration_revision' => str_repeat( 'a', 64 ),
	'native_signature' => str_repeat( 'b', 64 ),
] ), [ 'Idempotency-Key' => $key ] ) );
profile_manager_assert_error( $null_definition, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'null definition response' );
profile_manager_assert( $create_calls_before === count( array_filter( $fields->calls, static fn( $call ) => 'create_field' === $call[0] ) ), 'creation requires a JSON definition object before any domain call' );

$domain_error = new WP_Error( 'registration_closed', 'Registration is closed.', [ 'status' => 403 ] );
$internal_public = $controller->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema', null ) );
profile_manager_assert( 200 === $internal_public->get_status(), 'internal WordPress GET accepts its default null body' );
$internal_fields = $controller->read_profile_fields( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/profile-fields', null ) );
profile_manager_assert( 200 === $internal_fields->get_status(), 'authorized internal field GET accepts its default null body' );
$mutations_before_null = count( array_filter( $fields->calls, static fn( $call ) => 'create_field' === $call[0] ) );
$null_mutation = $controller->create_profile_field( new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/profile-fields', null, [ 'Idempotency-Key' => $key ] ) );
profile_manager_assert_error( $null_mutation, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'null mutation body' );
profile_manager_assert( $mutations_before_null === count( array_filter( $fields->calls, static fn( $call ) => 'create_field' === $call[0] ) ), 'null mutation body cannot invoke the field writer' );
$unexpected_read_body = $controller->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema', '{"unexpected":true}' ) );
profile_manager_assert_error( $unexpected_read_body, 'profile_request_invalid', 'Profile settings are invalid.', 400, 'unexpected read body' );
$forms->public_result = $domain_error;
$public = $controller->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' ) );
profile_manager_assert_error( $public, 'registration_closed', 'Registration is closed.', 403, 'domain error response' );

$forms->public_result = null;
$registration_reads = static fn() => array_values( array_filter( array_column( $forms->calls, 0 ), static fn( $name ) => str_starts_with( $name, 'read_' ) ) );
$forms->calls = [];
$english_public = ( new IARF_Profile_Manager_Controller( static fn() => $module, new IARF_Profile_Label_Localiser( 'en_GB', static function() { throw new RuntimeException( 'English must not look anything up.' ); } ) ) )->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' ) );
profile_manager_assert( 200 === $english_public->get_status() && [ 'read_public_schema' ] === $registration_reads(), 'an English registration read keeps the public schema path' );
$registration_schema = [
	'schema_version' => 2,
	'title' => 'Join us',
	'description' => '',
	'revision' => str_repeat( 'e', 64 ),
	'sections' => [ [ 'id' => 'connection', 'title' => 'Your connection', 'description' => '', 'items' => [
		[ 'id' => 'membership', 'kind' => 'control', 'key' => 'iarf.membership', 'label' => 'Membership', 'help' => '', 'choices' => [ [ 'value' => 'org', 'label' => 'Member organisation' ] ] ],
	] ] ],
];
$forms->submission_context = [ 'schema' => $registration_schema, 'catalogue' => [ 'fields' => [] ], 'composition' => [ 'private' => true ], 'registry' => [ 'private' => true ], 'profile_outputs' => [ 'private' => true ] ];
$polish_registration = new IARF_Profile_Manager_Controller( static fn() => $module, new IARF_Profile_Label_Localiser( 'pl_PL', static fn( string $value ) => [ 'Join us' => 'Dołącz do nas', 'Membership' => 'Członkostwo', 'Member organisation' => 'Organizacja członkowska', 'org' => 'never a value' ][ $value ] ?? $value ) );
$forms->calls = [];
$polish_public = $polish_registration->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' ) );
$polish_data = $polish_public->get_data();
profile_manager_assert( 200 === $polish_public->get_status() && [ 'read_public_form' ] === $registration_reads(), 'a translated registration read uses the public form for the catalogue' );
profile_manager_assert( array_merge( array_keys( $registration_schema ), [ 'privacy_policy_url' ] ) === array_keys( $polish_data ) && ! isset( $polish_data['composition'], $polish_data['registry'], $polish_data['profile_outputs'], $polish_data['catalogue'] ), 'a translated registration read projects only the public schema' );
profile_manager_assert( 'https://example.test/privacy/' === $polish_data['privacy_policy_url'], 'The sign-up schema carries the link to the privacy policy page.' );
profile_manager_assert( 'Dołącz do nas' === $polish_data['title'] && 'Członkostwo' === $polish_data['sections'][0]['items'][0]['label'] && [ [ 'value' => 'org', 'label' => 'Organizacja członkowska' ] ] === $polish_data['sections'][0]['items'][0]['choices'], 'registration text is translated with choice values kept' );
profile_manager_assert( $registration_schema['revision'] === $polish_data['revision'] && 'Your connection' === $polish_data['sections'][0]['title'], 'the revision and untranslated text stay as published' );
profile_manager_assert( 'no-store, private' === ( $polish_public->get_headers()['Cache-Control'] ?? null ), 'a translated registration read is never cached' );
$forms->submission_context = $domain_error;
profile_manager_assert_error( $polish_registration->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' ) ), 'registration_closed', 'Registration is closed.', 403, 'translated domain error response' );
$forms->submission_context = [ 'schema' => $registration_schema ];
profile_manager_assert_error( $polish_registration->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' ) ), 'profile_configuration_unavailable', 'Profile configuration is unavailable.', 503, 'translated read without a catalogue' );

// A language-prefixed page names its language (`lang`), because REST carries no prefix: a launched
// language translates, and anything else reads English like a guest without a language.
if ( ! function_exists( 'iarf_network_public_content_languages' ) ) {
	function iarf_network_public_content_languages(): array { return [ 'de', 'pl' ]; }
}
$forms->submission_context = [ 'schema' => $registration_schema, 'catalogue' => [ 'fields' => [] ] ];
$read_in = static function ( $lang ) use ( $module, $forms, $registration_reads ): array {
	$forms->calls = [];
	$response = ( new IARF_Profile_Manager_Controller( static fn() => $module ) )->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema', null, [], [], null === $lang ? [] : [ 'lang' => $lang ] ) );
	return [ $response->get_status(), $registration_reads() ];
};
foreach ( [ 'pl', 'PL', 'pl-PL', 'de' ] as $launched ) {
	profile_manager_assert( [ 200, [ 'read_public_form' ] ] === $read_in( $launched ), "a launched page language is served translated: {$launched}" );
}
foreach ( [ null, '', 'en', 'en-GB', 'hu', 'xx', '../pl', 'pl<b>', [ 'pl' ], str_repeat( 'p', 80 ) ] as $other ) {
	profile_manager_assert( [ 200, [ 'read_public_schema' ] ] === $read_in( $other ), 'an English, unlaunched or malformed page language is served in English: ' . json_encode( $other ) );
}
$forms->submission_context = null;

$GLOBALS['profile_manager_registry_result'] = 'not-an-array';
$invalid_registry_controller = new IARF_Profile_Manager_Controller();
$invalid_registry_response = $invalid_registry_controller->registration_schema( new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' ) );
profile_manager_assert_error( $invalid_registry_response, 'profile_configuration_unavailable', 'Profile configuration is unavailable.', 503, 'unavailable configuration response' );
$GLOBALS['profile_manager_registry_result'] = null;

$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$inventory = IARF_Route_Policy_Inventory::from_file( $inventory_path );
$declared_inventory = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );
profile_manager_assert( $declared_inventory['route_count'] === $inventory->count() && $declared_inventory['policy_version'] === $inventory->policy_version() && [] === $inventory->validate(), 'complete route inventory validates at its declared version and count' );
$matrix = IARF_Cache_Classification_Matrix::from_file( $root . '/wp-content/plugins/iarf-network/config/cache-classification-matrix.json' );
profile_manager_assert( [] === $matrix->validate_inventory( $inventory ), 'cache matrix covers the complete new inventory' );
$expected_inventory = [
	[ 'GET', '/iarf/v1/registration-schema', 'registration_schema' ],
	[ 'GET', '/iarf/v1/admin/profile-fields', 'read_profile_fields' ],
	[ 'POST', '/iarf/v1/admin/profile-fields', 'create_profile_field' ],
	[ 'GET', '/iarf/v1/admin/profile-fields/favorite_color', 'read_profile_field' ],
	[ 'PUT', '/iarf/v1/admin/profile-fields/favorite_color', 'update_profile_field' ],
	[ 'POST', '/iarf/v1/admin/profile-fields/favorite_color/preview', 'preview_profile_field' ],
	[ 'GET', '/iarf/v1/admin/registration-form', 'read_registration_form' ],
	[ 'POST', '/iarf/v1/admin/registration-form/preview', 'preview_registration_form' ],
	[ 'POST', '/iarf/v1/admin/registration-form/test', 'test_registration_form' ],
	[ 'PATCH', '/iarf/v1/admin/registration-form/operations', 'apply_registration_form_operations' ],
	[ 'POST', '/iarf/v1/admin/registration-form/operations/preview', 'preview_registration_form_operations' ],
	[ 'PUT', '/iarf/v1/admin/registration-form/draft', 'save_registration_form_draft' ],
	[ 'POST', '/iarf/v1/admin/registration-form/publish', 'publish_registration_form' ],
	[ 'POST', '/iarf/v1/admin/registration-form/restore', 'restore_registration_form' ],
	[ 'POST', '/iarf/v1/admin/registration-form/enabled', 'set_registration_enabled' ],
	[ 'GET', '/iarf/v1/admin/registration-integrations', 'read_registration_integrations' ],
	[ 'PUT', '/iarf/v1/admin/registration-integrations', 'save_registration_integrations' ],
	[ 'POST', '/iarf/v1/admin/registration-integrations/preview', 'preview_registration_integrations' ],
];
foreach ( $expected_inventory as [ $method, $route, $handler ] ) {
	$entry = $inventory->find( $method, $route );
	profile_manager_assert( is_array( $entry ) && 'IARF_Profile_Manager_Controller::' . $handler === $entry['callback'], "inventory exactly matches {$method} {$route}" );
}

$policy_state = [ 'actor_id' => 0, 'capabilities' => [] ];
$repository = new IARF_Policy_Repository( [
	'current_user_id' => static function() use ( &$policy_state ) { return $policy_state['actor_id']; },
	'account_state' => static function( $actor_id ) { return (int) $actor_id > 0 ? 'approved' : 'anonymous'; },
	'capabilities' => static function( $actor_id ) use ( &$policy_state ) { return $policy_state['capabilities'][(int) $actor_id] ?? []; },
] );
$enforcer = new IARF_REST_Policy_Enforcer( $inventory, $repository, new IARF_Policy_Kernel(), new IARF_Projection_Registry(), $matrix );
$public_request = new Profile_Manager_Test_Request( 'GET', '/iarf/v1/registration-schema' );
profile_manager_assert( null === $enforcer->authorize( null, $public_request, $public_request->get_route(), [] ), 'real policy kernel/enforcer admits the public schema read' );
$admin_request = new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/profile-fields' );
profile_manager_assert( is_wp_error( $enforcer->authorize( null, $admin_request, $admin_request->get_route(), [] ) ), 'real policy kernel/enforcer denies admin read without manage_options' );
$test_policy_request = new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test' );
$operations_policy_request = new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations' );
profile_manager_assert( is_wp_error( $enforcer->authorize( null, $test_policy_request, $test_policy_request->get_route(), [] ) ) && is_wp_error( $enforcer->authorize( null, $operations_policy_request, $operations_policy_request->get_route(), [] ) ), 'new registration commands are denied without manage_options by the route policy enforcer' );
$policy_state = [ 'actor_id' => 41, 'capabilities' => [ 41 => [ 'manage_options' ] ] ];
$admin_request = new Profile_Manager_Test_Request( 'GET', '/iarf/v1/admin/profile-fields' );
profile_manager_assert( null === $enforcer->authorize( null, $admin_request, $admin_request->get_route(), [] ), 'real policy kernel/enforcer admits the administrator capability' );
$test_policy_request = new Profile_Manager_Test_Request( 'POST', '/iarf/v1/admin/registration-form/test' );
$operations_policy_request = new Profile_Manager_Test_Request( 'PATCH', '/iarf/v1/admin/registration-form/operations' );
profile_manager_assert( null === $enforcer->authorize( null, $test_policy_request, $test_policy_request->get_route(), [] ) && null === $enforcer->authorize( null, $operations_policy_request, $operations_policy_request->get_route(), [] ), 'new registration commands admit the administrator capability through the route policy enforcer' );

fwrite( STDOUT, 'PASS: ' . (int) $GLOBALS['profile_manager_passes'] . " profile manager controller assertions\n" );
