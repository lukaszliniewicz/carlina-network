<?php
declare( strict_types = 1 );

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }

$GLOBALS['completion_gate_hooks'] = [];
$GLOBALS['completion_gate_meta'] = [];
$GLOBALS['completion_gate_status'] = [];
$GLOBALS['completion_gate_actor'] = 11;
$GLOBALS['completion_gate_cookie_actor'] = 11;
$GLOBALS['completion_gate_session'] = 'synthetic-session';
$GLOBALS['completion_gate_nonce'] = 'synthetic-nonce';
$GLOBALS['completion_gate_can_manage'] = false;
$GLOBALS['completion_gate_options'] = [];
$GLOBALS['completion_gate_option_autoload'] = [];
$GLOBALS['completion_gate_option_reads'] = [];
$GLOBALS['completion_gate_fail_option_write'] = false;
$GLOBALS['completion_gate_fail_option_name'] = '';
$GLOBALS['completion_gate_routes'] = [];
$GLOBALS['completion_gate_scheduled'] = false;
$GLOBALS['completion_gate_schedule_calls'] = [];
$GLOBALS['completion_gate_meta_reads'] = [];
$GLOBALS['completion_gate_meta_writes'] = [];
$GLOBALS['completion_gate_assertions'] = 0;

function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['completion_gate_hooks'][ $tag ][ $priority ][] = [ $callback, $accepted_args ];
	return true;
}
function add_action( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool { return add_filter( $tag, $callback, $priority, $accepted_args ); }
function apply_filters( string $tag, mixed $value, mixed ...$extra ): mixed {
	$hooks = $GLOBALS['completion_gate_hooks'][ $tag ] ?? [];
	ksort( $hooks );
	foreach ( $hooks as $entries ) { foreach ( $entries as [ $callback, $accepted ] ) { $value = $callback( ...array_slice( array_merge( [ $value ], $extra ), 0, $accepted ) ); } }
	return $value;
}
function do_action( string $tag, mixed ...$args ): void {
	$hooks = $GLOBALS['completion_gate_hooks'][ $tag ] ?? [];
	ksort( $hooks );
	foreach ( $hooks as $entries ) { foreach ( $entries as [ $callback, $accepted ] ) { $callback( ...array_slice( $args, 0, $accepted ) ); } }
}
function get_current_user_id(): int { return $GLOBALS['completion_gate_actor']; }
function iarf_user_approval_status( int $owner ): string { return $GLOBALS['completion_gate_status'][ $owner ] ?? 'approved'; }
function get_user_meta( int $owner, string $key, bool $single = true ): mixed {
	$GLOBALS['completion_gate_meta_reads'][] = [ $owner, $key ];
	return $GLOBALS['completion_gate_meta'][ $owner ][ $key ] ?? '';
}
function update_user_meta( int $owner, string $key, mixed $value ): bool {
	$GLOBALS['completion_gate_meta_writes'][] = [ $owner, $key, $value ];
	$GLOBALS['completion_gate_meta'][ $owner ][ $key ] = $value;
	return true;
}
function delete_user_meta( int $owner, string $key ): bool {
	unset( $GLOBALS['completion_gate_meta'][ $owner ][ $key ] );
	return true;
}
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && $GLOBALS['completion_gate_can_manage']; }
function wp_validate_auth_cookie( string $cookie = '', string $scheme = 'logged_in' ): int|false { return $GLOBALS['completion_gate_cookie_actor']; }
function wp_get_session_token(): string { return $GLOBALS['completion_gate_session']; }
function wp_verify_nonce( string $nonce, string $action ): int|false { return 'wp_rest' === $action && hash_equals( $GLOBALS['completion_gate_nonce'], $nonce ) ? 1 : false; }
function home_url( string $path = '/' ): string { return 'https://example.test/network/'; }
function get_option( string $name, mixed $default = false ): mixed {
	$GLOBALS['completion_gate_option_reads'][] = $name;
	return array_key_exists( $name, $GLOBALS['completion_gate_options'] ) ? $GLOBALS['completion_gate_options'][ $name ] : $default;
}
function add_option( string $name, mixed $value, string $deprecated = '', string|bool $autoload = 'yes' ): bool {
	if ( array_key_exists( $name, $GLOBALS['completion_gate_options'] ) ) { return false; }
	$GLOBALS['completion_gate_options'][ $name ] = $value;
	$GLOBALS['completion_gate_option_autoload'][ $name ] = is_bool( $autoload ) ? ( $autoload ? 'yes' : 'no' ) : $autoload;
	return true;
}
function update_option( string $name, mixed $value, ?bool $autoload = null ): bool {
	if ( $GLOBALS['completion_gate_fail_option_write'] || $name === $GLOBALS['completion_gate_fail_option_name'] ) { return false; }
	$GLOBALS['completion_gate_options'][ $name ] = $value;
	if ( null !== $autoload ) { $GLOBALS['completion_gate_option_autoload'][ $name ] = $autoload ? 'yes' : 'no'; }
	return true;
}
function register_rest_route( string $namespace, string $route, array $args ): bool { $GLOBALS['completion_gate_routes'][] = [ $namespace, $route, $args ]; return true; }
function wp_next_scheduled( string $hook ): int|false { return $GLOBALS['completion_gate_scheduled'] ? 1000 : false; }
function wp_schedule_event( int $timestamp, string $schedule, string $hook ): bool { $GLOBALS['completion_gate_scheduled'] = true; $GLOBALS['completion_gate_schedule_calls'][] = [ $timestamp, $schedule, $hook ]; return true; }

final class WP_REST_Request {
	public function __construct( private string $method, private string $route, private array $query = [], private string $body = '', private array $headers = [] ) {
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
	}
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_query_params(): array { return $this->query; }
	public function get_body(): string { return $this->body; }
	public function get_header( string $name ): mixed { return $this->headers[ strtolower( $name ) ] ?? null; }
}

final class WP_REST_Response {
	public array $headers = [];
	public function __construct( public mixed $data = null, public int $status = 200 ) {}
	public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
}
function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
	$data = $error->get_error_data();
	$status = is_array( $data ) ? (int) ( $data['status'] ?? 500 ) : 500;
	return new WP_REST_Response( [ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => [ 'status' => $status ] ], $status );
}
function rest_ensure_response( mixed $response ): WP_REST_Response { return $response instanceof WP_REST_Response ? $response : new WP_REST_Response( $response ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-google-identity-configuration.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-external-identity-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-profile-completion-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-profile-completion-gate.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-profile-completion-controller.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-google-identity-maintenance.php';

function completion_gate_assert( bool $condition, string $message ): void {
	$GLOBALS['completion_gate_assertions']++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}

function completion_gate_setup(): void {
	$GLOBALS['completion_gate_hooks'] = [];
	$GLOBALS['completion_gate_meta'] = [];
	$GLOBALS['completion_gate_status'] = [];
	$GLOBALS['completion_gate_actor'] = 11;
	$GLOBALS['completion_gate_cookie_actor'] = 11;
	$GLOBALS['completion_gate_session'] = 'synthetic-session';
	$GLOBALS['completion_gate_nonce'] = 'synthetic-nonce';
	$GLOBALS['completion_gate_can_manage'] = false;
	$GLOBALS['completion_gate_options'] = [];
	$GLOBALS['completion_gate_option_autoload'] = [];
	$GLOBALS['completion_gate_option_reads'] = [];
	$GLOBALS['completion_gate_fail_option_write'] = false;
	$GLOBALS['completion_gate_fail_option_name'] = '';
	$GLOBALS['completion_gate_routes'] = [];
	$GLOBALS['completion_gate_scheduled'] = false;
	$GLOBALS['completion_gate_schedule_calls'] = [];
	$GLOBALS['completion_gate_meta_reads'] = [];
	$GLOBALS['completion_gate_meta_writes'] = [];
	IARF_Profile_Completion_Gate::clear_decision( 11 );
	IARF_Profile_Completion_Gate::clear_decision( 12 );
}

final class Completion_Gate_Config_Double {
	public int $reads = 0;
	public array|WP_Error $settings = [ 'enabled' => false, 'apply_to_existing' => false, 'required_fields' => [] ];
	public function read(): array|WP_Error { $this->reads++; return $this->settings; }
}
final class Completion_Gate_Identity_Double {
	public int $reads = 0;
	public array|null|WP_Error $binding = null;
	public function for_user( int $owner ): array|null|WP_Error { $this->reads++; return $this->binding; }
}
final class Completion_Gate_Service_Double {
	public int $reads = 0;
	public int $completes = 0;
	public array $missing = [];
	public string $revision = '';
	public array $values = [ 'completion-field' => 'current' ];
	public array $schema = [ 'schema_version' => 2 ];
	public array $fields = [ 'private-field-key' => [ 'private' => 'do not project' ] ];
	/** No memo: every check reads the answer, as before the memo existed. */
	public function fingerprint( int $owner, array $keys ): string|WP_Error {
		return new WP_Error( 'no_memo', 'No memo in this double.' );
	}
	public function read( int $owner, array $keys ): array|WP_Error {
		$this->reads++;
		return [ 'schema' => $this->schema, 'answers' => $this->values, 'fields' => $this->fields, 'missing' => $this->missing, 'context_revision' => $this->revision, 'catalogue_revision' => str_repeat( 'c', 64 ), 'native_signature' => str_repeat( 'd', 64 ) ];
	}
	public function complete( int $owner, array $keys, array $answers, string $revision ): array|WP_Error {
		$this->completes++;
		if ( $revision !== $this->revision ) { return new WP_Error( 'profile_values_conflict', 'private conflict detail', [ 'status' => 409, 'field' => 'private-field-key' ] ); }
		$this->values = array_replace( $this->values, $answers );
		$this->missing = [];
		delete_user_meta( $owner, IARF_Profile_Completion_Service::MARKER );
		return [ 'success' => true, 'internal' => 'must not project' ];
	}
}

function completion_gate_fixture(): array {
	$config = new Completion_Gate_Config_Double();
	$identities = new Completion_Gate_Identity_Double();
	$identities->binding = [ 'user_id' => 11, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'synthetic' ];
	$completion = new Completion_Gate_Service_Double();
	$completion->revision = str_repeat( 'a', 64 );
	$factory_calls = (object) [ 'count' => 0 ];
	$gate = new IARF_Profile_Completion_Gate( $config, $identities, static function() use ( $factory_calls, $completion ) { $factory_calls->count++; return $completion; } );
	return [ $gate, $config, $identities, $completion, $factory_calls ];
}

completion_gate_setup();
[ $gate, $config, $identities, $completion, $factory_calls ] = completion_gate_fixture();
completion_gate_assert( false === $gate->required( 0 ) && 0 === $config->reads && 0 === $identities->reads && 0 === $factory_calls->count, 'owner zero returns false without configuration, identity, or completion I/O' );
completion_gate_assert( false === $gate->required( 11 ) && 1 === $config->reads && 0 === $identities->reads && 0 === $factory_calls->count, 'disabled and unflagged approved accounts do no identity or profile-value work' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$identities->binding = null;
completion_gate_assert( false === $gate->required( 11 ) && 1 === $identities->reads && 0 === $completion->reads, 'unlinked account remains unrestricted without reading profile values' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$GLOBALS['completion_gate_status'][11] = 'pending';
completion_gate_assert( false === $gate->required( 11 ) && 0 === $config->reads && 0 === $identities->reads && 0 === $completion->reads, 'pending accounts are left to the existing approval gate before configuration or identity reads' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$completion->missing = [ 'profile.name' ];
completion_gate_assert( true === $gate->required( 11 ) && '1' === get_user_meta( 11, IARF_Profile_Completion_Service::MARKER, true ), 'linked approved missing field is marked and gated' );
$calls = [ $config->reads, $identities->reads, $completion->reads ];
completion_gate_assert( true === $gate->required( 11 ) && $calls === [ $config->reads, $identities->reads, $completion->reads ], 'gate decision is memoized per actor for this request' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$completion->values = [ 'completion-field' => 'legacy-invalid-value' ];
$completion->missing = [ 'profile.name' ];
completion_gate_assert( true === $gate->required( 11 ) && '1' === get_user_meta( 11, IARF_Profile_Completion_Service::MARKER, true ), 'a linked account with a legacy-invalid current value becomes gated' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = new WP_Error( 'configuration_read_failed', 'private configuration error', [ 'status' => 503 ] );
$configuration_error = $gate->required( 11 );
completion_gate_assert( is_wp_error( $configuration_error ) && 503 === $configuration_error->get_error_data()['status'] && 0 === $identities->reads, 'configuration read failure fails closed before identity lookup' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$identities->binding = new WP_Error( 'database_failed', 'private SQL detail', [ 'status' => 503 ] );
$identity_error = $gate->required( 11 );
completion_gate_assert( is_wp_error( $identity_error ) && 503 === $identity_error->get_error_data()['status'] && 0 === $completion->reads, 'identity database errors fail closed without profile reads' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$GLOBALS['completion_gate_meta'][11][ IARF_Profile_Completion_Service::MARKER ] = 'legacy-invalid';
completion_gate_assert( true === $gate->required( 11 ) && 0 === $config->reads && 0 === $identities->reads, 'any existing nonempty marker gates immediately while Google is disabled' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$completion->missing = [];
completion_gate_assert( false === $gate->required( 11 ) && 1 === $completion->reads, 'linked approved account with currently valid required fields is not gated' );
completion_gate_assert( is_wp_error( $gate->context( 12 ) ) && is_wp_error( $gate->complete( 12, [], str_repeat( 'a', 64 ) ) ) && 1 === $completion->reads, 'cross-owner context and completion calls are denied before owner service access' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => false, 'apply_to_existing' => false, 'required_fields' => [ 'profile.name' ] ];
$GLOBALS['completion_gate_meta'][11][ IARF_Profile_Completion_Service::MARKER ] = '1';
$completion->missing = [ 'profile.name' ];
$context = $gate->context( 11 );
completion_gate_assert( is_array( $context ) && array_key_exists( 'fields', $context ) && 1 === $identities->reads, 'linked owner context uses stored fields with provider disabled and remains internal' );
$before_values = $completion->values;
$stale = $gate->complete( 11, [ 'completion-field' => 'changed' ], str_repeat( 'b', 64 ) );
completion_gate_assert( is_wp_error( $stale ) && $before_values === $completion->values && '1' === get_user_meta( 11, IARF_Profile_Completion_Service::MARKER, true ), 'stale revision leaves values and completion marker unchanged' );
$completed = $gate->complete( 11, [ 'completion-field' => 'changed' ], $completion->revision );
completion_gate_assert( is_array( $completed ) && '' === get_user_meta( 11, IARF_Profile_Completion_Service::MARKER, true ) && 'changed' === $completion->values['completion-field'], 'owned completion clears its marker while provider remains disabled' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$GLOBALS['completion_gate_cookie_actor'] = false;
$controller = new IARF_Profile_Completion_Controller( $gate );
$app_password = $controller->authorize( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( is_wp_error( $app_password ) && 403 === $app_password->get_error_data()['status'] && 0 === $completion->reads, 'App Password-only authentication cannot enter the owner completion route' );
$app_password_handler = $controller->read( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( 403 === $app_password_handler->status && 0 === $completion->reads, 'the handler independently rejects App Password-only authentication' );
$GLOBALS['completion_gate_cookie_actor'] = 12;
$mismatched_cookie = $controller->authorize( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( is_wp_error( $mismatched_cookie ) && 403 === $mismatched_cookie->get_error_data()['status'], 'a logged-in cookie belonging to another actor is rejected' );
$GLOBALS['completion_gate_cookie_actor'] = 11;
$GLOBALS['completion_gate_session'] = '';
$missing_session = $controller->authorize( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( is_wp_error( $missing_session ) && 403 === $missing_session->get_error_data()['status'], 'an empty WordPress session token is rejected' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$controller = new IARF_Profile_Completion_Controller( $gate );
$controller->register_routes();
completion_gate_assert( 1 === count( $GLOBALS['completion_gate_routes'] ) && [ 'GET', 'POST' ] === array_column( $GLOBALS['completion_gate_routes'][0][2], 'methods' ), 'controller registers only GET and POST profile-completion routes' );
$completion->missing = [ 'private-missing-key' ];
$read_response = $controller->read( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( $read_response instanceof WP_REST_Response && [ 'schema', 'answers', 'context_revision', 'catalogue_revision', 'native_signature' ] === array_keys( $read_response->data ) && $read_response->data['answers'] instanceof stdClass, 'GET projects only public schema, object answers, and three revisions' );
completion_gate_assert( ! str_contains( json_encode( $read_response->data ), 'private-field-key' ) && ! str_contains( json_encode( $read_response->data ), 'private-missing-key' ) && ! str_contains( json_encode( $read_response->data ), 'do not project' ) && ! array_key_exists( 'missing', $read_response->data ) && 'private, no-store' === $read_response->headers['Cache-Control'] && 'no-cache' === $read_response->headers['Pragma'] && 'no-referrer' === $read_response->headers['Referrer-Policy'], 'GET hides internal values/missing keys and applies all required privacy headers' );

// The completion form's text follows the member's language; values and revisions do not.
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-label-localiser.php';
// The gate asks the route policy which namespaces a site adds.
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security/class-route-policy-inventory.php';
$completion->schema = [ 'schema_version' => 2, 'title' => 'Pronouns', 'description' => '', 'revision' => str_repeat( 'e', 64 ), 'sections' => [ [ 'id' => 'completion-required', 'title' => 'Pronouns', 'description' => '', 'items' => [
	[ 'id' => 'completion-pronouns', 'kind' => 'profile', 'key' => 'iarf.pronouns', 'label' => 'Pronouns', 'help' => 'Optional.', 'choices' => [ [ 'value' => 'He', 'label' => 'He' ], [ 'value' => 'She', 'label' => 'She' ] ] ],
	[ 'id' => 'completion-country', 'kind' => 'profile', 'key' => 'iarf.country', 'label' => 'Country', 'help' => '', 'choices' => [ [ 'value' => 'Japan', 'label' => 'Japan' ] ] ],
] ] ] ];
$completion->fields = [ 'iarf.pronouns' => [ 'kind' => 'multi_choice', 'policy' => [] ], 'iarf.country' => [ 'kind' => 'text', 'policy' => [ 'choice_source' => [ 'kind' => 'catalogue', 'key' => 'core.countries' ] ] ] ];
$english_completion = $controller->read( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
$polish_completion = ( new IARF_Profile_Completion_Controller( $gate, new IARF_Profile_Label_Localiser( 'pl_PL', static fn( string $value ): string => [ 'Pronouns' => 'Zaimki', 'He' => 'On', 'Country' => 'Kraj', 'Japan' => 'Japonia' ][ $value ] ?? $value ) ) )->read( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
$translated_schema = $polish_completion->data['schema'];
completion_gate_assert( $completion->schema === $english_completion->data['schema'], 'an English completion read keeps the compiled schema' );
completion_gate_assert( 'Zaimki' === $translated_schema['title'] && 'Zaimki' === $translated_schema['sections'][0]['items'][0]['label'] && [ [ 'value' => 'He', 'label' => 'On' ], [ 'value' => 'She', 'label' => 'She' ] ] === $translated_schema['sections'][0]['items'][0]['choices'], 'a translated completion read shows labels and declared choices in the member language with stored values' );
completion_gate_assert( 'Kraj' === $translated_schema['sections'][0]['items'][1]['label'] && [ [ 'value' => 'Japan', 'label' => 'Japan' ] ] === $translated_schema['sections'][0]['items'][1]['choices'], 'country choices stay as stored for ICU names in the browser' );
completion_gate_assert( $english_completion->data['context_revision'] === $polish_completion->data['context_revision'] && $completion->schema['revision'] === $translated_schema['revision'] && array_keys( $english_completion->data ) === array_keys( $polish_completion->data ), 'translation changes no revision or projected key' );
$completion->schema = [ 'schema_version' => 2 ];
$completion->fields = [ 'private-field-key' => [ 'private' => 'do not project' ] ];

$query_read = $controller->read( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion', [ 'owner_id' => 12 ] ) );
completion_gate_assert( 400 === $query_read->status && 'Profile completion request is invalid.' === $query_read->data['message'], 'GET rejects query parameters without accepting an arbitrary owner' );
$wrong_method = $controller->complete( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( 400 === $wrong_method->status && 'Profile completion request is invalid.' === $wrong_method->data['message'], 'wrong completion handler method is classified as an invalid request' );
$body_read = $controller->read( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion', [], '{"owner_id":12}' ) );
completion_gate_assert( 400 === $body_read->status, 'GET rejects a request body' );
$post_headers = [ 'X-WP-Nonce' => 'synthetic-nonce', 'Origin' => 'https://example.test' ];
$body = json_encode( [ 'answers' => (object) [ 'completion-field' => 'changed' ], 'context_revision' => str_repeat( 'a', 64 ) ] );
$post_response = $controller->complete( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], $body, $post_headers ) );
completion_gate_assert( 200 === $post_response->status && [ 'success' => true ] === $post_response->data && 1 === $completion->completes, 'POST requires cookie, logged-in session, REST nonce, same origin, and exact envelope' );
$extra_owner = $controller->complete( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], json_encode( [ 'answers' => (object) [], 'context_revision' => str_repeat( 'a', 64 ), 'owner_id' => 12 ] ), $post_headers ) );
completion_gate_assert( 400 === $extra_owner->status && 1 === $completion->completes, 'POST rejects an arbitrary owner field before completion service access' );
$bad_origin = $controller->authorize( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], '{}', [ 'X-WP-Nonce' => 'synthetic-nonce', 'Origin' => 'https://attacker.test' ] ) );
completion_gate_assert( is_wp_error( $bad_origin ) && 403 === $bad_origin->get_error_data()['status'], 'POST rejects a mismatched present Origin' );
$empty_origin = $controller->authorize( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], '{}', [ 'X-WP-Nonce' => 'synthetic-nonce', 'Origin' => '' ] ) );
completion_gate_assert( true === $empty_origin, 'POST tolerates an empty Origin while requiring cookie and nonce proof' );
$bad_nonce = $controller->authorize( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], '{}', [ 'X-WP-Nonce' => 'wrong', 'Origin' => '' ] ) );
completion_gate_assert( is_wp_error( $bad_nonce ) && 403 === $bad_nonce->get_error_data()['status'], 'POST rejects an invalid REST nonce' );
$too_large = $controller->complete( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], str_repeat( 'x', 524289 ), $post_headers ) );
completion_gate_assert( 400 === $too_large->status, 'POST enforces the shared 524288-byte request bound' );
$too_many = [];
for ( $i = 0; $i < 129; $i++ ) { $too_many[ 'field-' . $i ] = 'x'; }
$too_many_response = $controller->complete( new WP_REST_Request( 'POST', '/iarf/v1/profile-completion', [], json_encode( [ 'answers' => (object) $too_many, 'context_revision' => str_repeat( 'a', 64 ) ] ), $post_headers ) );
completion_gate_assert( 400 === $too_many_response->status, 'POST rejects more than 128 answer entries' );
$permission_error = $controller->authorize( new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
$permission_response = $controller->no_store_route_response( $permission_error, null, new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( $permission_response instanceof WP_REST_Response && 'private, no-store' === $permission_response->headers['Cache-Control'] && 'no-cache' === $permission_response->headers['Pragma'] && 'no-referrer' === $permission_response->headers['Referrer-Policy'], 'permission-callback failures also receive private/no-store headers' );

completion_gate_setup();
[ $gate, $config, $identities, $completion ] = completion_gate_fixture();
$config->settings = [ 'enabled' => true, 'apply_to_existing' => true, 'required_fields' => [ 'profile.name' ] ];
$completion->missing = [ 'profile.name' ];
IARF_Profile_Completion_Gate::register_hooks();
$filter = $GLOBALS['completion_gate_hooks']['rest_request_before_callbacks'][5][0][0];
$reflection = new ReflectionProperty( IARF_Profile_Completion_Gate::class, 'hook_instance' );
$reflection->setAccessible( true );
$reflection->setValue( null, $gate );
$prior = new WP_Error( 'prior', 'preserve' );
completion_gate_assert( $prior === $filter( $prior, [], new WP_REST_Request( 'GET', '/buddypress/v1/members' ) ), 'REST gate preserves a prior WP_Error' );
$before_reads = $config->reads;
completion_gate_assert( null === $filter( null, [], new WP_REST_Request( 'OPTIONS', '/buddypress/v1/members' ) ) && $before_reads === $config->reads, 'REST gate leaves OPTIONS preflight untouched without a decision read' );
$blocked = $filter( null, [], new WP_REST_Request( 'GET', '/buddypress/v1/members' ) );
completion_gate_assert( is_wp_error( $blocked ) && 'profile_completion_required' === $blocked->get_error_code() && 403 === $blocked->get_error_data()['status'] && 'Please complete your profile before using member features.' === $blocked->get_error_message(), 'required completion blocks ordinary BuddyPress member routes' );
foreach ( [ [ 'GET', '/iarf/v1/me' ], [ 'GET', '/iarf/v1/registration-schema' ], [ 'GET', '/iarf/v1/profile-completion' ], [ 'POST', '/iarf/v1/profile-completion' ], [ 'GET', '/iarf/v1/identity/google/status' ] ] as [ $method, $route ] ) {
	completion_gate_assert( null === $filter( null, [], new WP_REST_Request( $method, $route ) ), 'documented own-recovery route stays available: ' . $method . ' ' . $route );
}
$before_exempt_config_reads = $config->reads;
completion_gate_assert( 1 === $identities->reads && $before_exempt_config_reads === $config->reads, 'recovery exemptions do not consult configuration or identity storage' );
$GLOBALS['completion_gate_can_manage'] = true;
completion_gate_assert( null === $filter( null, [], new WP_REST_Request( 'GET', '/iarf/v1/admin/profile-fields' ) ) && null === $filter( null, [], new WP_REST_Request( 'PUT', '/iarf/v1/admin/registration-policy' ) ) && null === $filter( null, [], new WP_REST_Request( 'PUT', '/iarf/v1/admin/google-identity' ) ), 'manage_options permits only the named admin recovery families through the gate' );
$GLOBALS['completion_gate_can_manage'] = false;
$admin_blocked = $filter( null, [], new WP_REST_Request( 'GET', '/iarf/v1/admin/profile-fields' ) );
$other_blocked = $filter( null, [], new WP_REST_Request( 'POST', '/iarf/v1/admin/other' ) );
completion_gate_assert( is_wp_error( $admin_blocked ) && is_wp_error( $other_blocked ), 'admin families are not exempt for non-admins and unrelated admin routes remain gated' );
foreach ( [ '/wp/v2/users/me', '/iarf-lms/v1/courses', '/iarf-cal/v1/events', '/free-library/v1/books', '/pandatask/v1/work' ] as $route ) {
	$blocked = $filter( null, [], new WP_REST_Request( 'GET', $route ) );
	completion_gate_assert( is_wp_error( $blocked ) && 'profile_completion_required' === $blocked->get_error_code(), 'completion gates community features across namespaces: ' . $route );
}
$before_privacy_reads = $config->reads;
foreach ( [ [ 'GET', '/iarf/v1/privacy/status' ], [ 'POST', '/iarf/v1/privacy/requests' ] ] as [ $method, $route ] ) {
	completion_gate_assert( null === $filter( null, [], new WP_REST_Request( $method, $route ) ), 'own privacy recovery remains reachable: ' . $route );
}
completion_gate_assert( $before_privacy_reads === $config->reads, 'privacy recovery does not consult completion state' );
$unmanaged = $filter( null, [], new WP_REST_Request( 'GET', '/unrelated/v1/status' ) );
completion_gate_assert( null === $unmanaged, 'unrelated REST namespaces remain outside this gate' );
$config->settings = new WP_Error( 'configuration_failed', 'private' );
unset( $GLOBALS['completion_gate_meta'][11][ IARF_Profile_Completion_Service::MARKER ] );
IARF_Profile_Completion_Gate::clear_decision( 11 );
$failed_managed = $filter( null, [], new WP_REST_Request( 'GET', '/buddypress/v1/members' ) );
$recovery_during_error = $filter( null, [], new WP_REST_Request( 'GET', '/iarf/v1/profile-completion' ) );
completion_gate_assert( is_wp_error( $failed_managed ) && 503 === $failed_managed->get_error_data()['status'] && 'Profile completion is unavailable.' === $failed_managed->get_error_message() && null === $recovery_during_error, 'ordinary managed routes fail safely while recovery stays reachable during configuration errors' );

// Maintenance advances independent opaque transaction/rate option-name pages.
completion_gate_setup();
$first_cursor = 'iarf_google_tx_v1_' . str_repeat( '1', 64 );
$next_cursor = 'iarf_google_tx_v1_' . str_repeat( '2', 64 );
$first_rate_cursor = 'iarf_google_rate_v1_3600_' . str_repeat( '3', 64 );
$next_rate_cursor = 'iarf_google_rate_v1_3600_' . str_repeat( '4', 64 );
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] = $first_cursor;
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ] = $first_rate_cursor;
$GLOBALS['completion_gate_option_autoload'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] = 'yes';
$GLOBALS['completion_gate_option_autoload'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ] = 'yes';
$store = new class( $next_cursor ) {
	public array $calls = [];
	public function __construct( private string $next ) {}
	public function purge_expired( string $cursor, int $limit ): array { $this->calls[] = [ $cursor, $limit ]; return [ 'deleted' => 3, 'cursor' => $this->next ]; }
};
$rate_limiter = new class( $next_rate_cursor ) {
	public array $calls = [];
	public function __construct( private string $next ) {}
	public function purge_expired( string $cursor, int $limit ): array { $this->calls[] = [ $cursor, $limit ]; return [ 'deleted' => 7, 'cursor' => $this->next ]; }
};
$maintenance = new IARF_Google_Identity_Maintenance( $store, $rate_limiter );
completion_gate_assert( [] === $store->calls && [] === $rate_limiter->calls, 'maintenance constructor does no store I/O' );
$purged = $maintenance->cleanup();
completion_gate_assert( [ [ $first_cursor, 50 ] ] === $store->calls && [ [ $first_rate_cursor, 50 ] ] === $rate_limiter->calls && 3 === $purged['transactions']['deleted'] && 7 === $purged['rate_limits']['deleted'], 'one cleanup run invokes exactly one bounded 50-row batch in each independent store' );
completion_gate_assert( $next_cursor === get_option( IARF_Google_Identity_Maintenance::CURSOR_OPTION ) && 'no' === $GLOBALS['completion_gate_option_autoload'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] && $next_rate_cursor === get_option( IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ) && 'no' === $GLOBALS['completion_gate_option_autoload'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ], 'both cleanup cursors advance in separate non-autoloaded options' );

completion_gate_setup();
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] = 'invalid-cursor';
$no_purge = new class { public int $calls = 0; public function purge_expired( string $cursor, int $limit ): array { $this->calls++; return [ 'deleted' => 0, 'cursor' => '' ]; } };
$rate_after_bad_transaction = new class( 'iarf_google_rate_v1_60_' . str_repeat( '5', 64 ) ) { public array $calls = []; public function __construct( private string $next ) {} public function purge_expired( string $cursor, int $limit ): array { $this->calls[] = [ $cursor, $limit ]; return [ 'deleted' => 1, 'cursor' => $this->next ]; } };
$invalid_cursor_result = ( new IARF_Google_Identity_Maintenance( $no_purge, $rate_after_bad_transaction ) )->cleanup();
completion_gate_assert( is_wp_error( $invalid_cursor_result ) && 0 === $no_purge->calls && [ [ '', 50 ] ] === $rate_after_bad_transaction->calls && 'invalid-cursor' === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] && 'iarf_google_rate_v1_60_' . str_repeat( '5', 64 ) === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ], 'malformed transaction cursor fails closed while the independent rate batch still advances' );

completion_gate_setup();
$tx_after_bad_rate = new class( 'iarf_google_tx_v1_' . str_repeat( '6', 64 ) ) { public function __construct( private string $next ) {} public function purge_expired( string $cursor, int $limit ): array { return [ 'deleted' => 1, 'cursor' => $this->next ]; } };
$bad_rate_cursor = 'malformed-rate-cursor';
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ] = $bad_rate_cursor;
$rate_not_called = new class { public int $calls = 0; public function purge_expired( string $cursor, int $limit ): array { $this->calls++; return [ 'deleted' => 0, 'cursor' => '' ]; } };
$rate_cursor_error = ( new IARF_Google_Identity_Maintenance( $tx_after_bad_rate, $rate_not_called ) )->cleanup();
completion_gate_assert( is_wp_error( $rate_cursor_error ) && 0 === $rate_not_called->calls && 'iarf_google_tx_v1_' . str_repeat( '6', 64 ) === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] && $bad_rate_cursor === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ], 'malformed rate cursor leaves only its lane unchanged while transaction cleanup advances' );

completion_gate_setup();
$cursor_before_error = 'iarf_google_tx_v1_' . str_repeat( '3', 64 );
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] = $cursor_before_error;
$error_store = new class { public int $calls = 0; public function purge_expired( string $cursor, int $limit ): WP_Error { $this->calls++; return new WP_Error( 'store_error', 'private' ); } };
$rate_after_store_error = new class( 'iarf_google_rate_v1_60_' . str_repeat( '6', 64 ) ) { public array $calls = []; public function __construct( private string $next ) {} public function purge_expired( string $cursor, int $limit ): array { $this->calls[] = [ $cursor, $limit ]; return [ 'deleted' => 2, 'cursor' => $this->next ]; } };
$store_error = ( new IARF_Google_Identity_Maintenance( $error_store, $rate_after_store_error ) )->cleanup();
completion_gate_assert( is_wp_error( $store_error ) && 1 === $error_store->calls && [ [ '', 50 ] ] === $rate_after_store_error->calls && $cursor_before_error === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] && 'iarf_google_rate_v1_60_' . str_repeat( '6', 64 ) === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ], 'transaction storage error leaves only its cursor unchanged while rate cleanup succeeds' );

completion_gate_setup();
$cursor_before_write_failure = 'iarf_google_tx_v1_' . str_repeat( '4', 64 );
$rate_cursor_before_write_failure = 'iarf_google_rate_v1_60_' . str_repeat( '7', 64 );
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] = $cursor_before_write_failure;
$GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ] = $rate_cursor_before_write_failure;
$GLOBALS['completion_gate_fail_option_name'] = IARF_Google_Identity_Maintenance::CURSOR_OPTION;
$next_for_failed_write = 'iarf_google_tx_v1_' . str_repeat( '5', 64 );
$next_rate_for_failed_write = 'iarf_google_rate_v1_60_' . str_repeat( '8', 64 );
$success_store = new class( $next_for_failed_write ) {
	public function __construct( private string $next ) {}
	public function purge_expired( string $cursor, int $limit ): array { return [ 'deleted' => 1, 'cursor' => $this->next ]; }
};
$rate_success_store = new class( $next_rate_for_failed_write ) { public function __construct( private string $next ) {} public function purge_expired( string $cursor, int $limit ): array { return [ 'deleted' => 1, 'cursor' => $this->next ]; } };
$write_error = ( new IARF_Google_Identity_Maintenance( $success_store, $rate_success_store ) )->cleanup();
completion_gate_assert( is_wp_error( $write_error ) && $cursor_before_write_failure === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::CURSOR_OPTION ] && $next_rate_for_failed_write === $GLOBALS['completion_gate_options'][ IARF_Google_Identity_Maintenance::RATE_CURSOR_OPTION ], 'cursor write failure retains only its old cursor while the other cursor advances' );

completion_gate_setup();
IARF_Google_Identity_Maintenance::register_hooks();
completion_gate_assert( [] === $GLOBALS['completion_gate_schedule_calls'], 'registering maintenance hooks does not schedule or run cleanup' );
$schedules = apply_filters( 'cron_schedules', [] );
completion_gate_assert( 900 === $schedules['iarf_google_identity_15_minutes']['interval'] && [] === $GLOBALS['completion_gate_schedule_calls'], 'cron schedule registers the 900-second interval without scheduling early' );
do_action( 'init' );
completion_gate_assert( 1 === count( $GLOBALS['completion_gate_schedule_calls'] ) && IARF_Google_Identity_Maintenance::HOOK === $GLOBALS['completion_gate_schedule_calls'][0][2], 'init schedules cleanup once independently of Google enabled state' );

// A refusal keeps the code of each field beside its sentence, and drops a code that is not one.
$completion_controller = new IARF_Profile_Completion_Controller();
$completion_refusal = ( new ReflectionMethod( $completion_controller, 'safe_error' ) )->invoke(
	$completion_controller,
	new WP_Error( 'profile_values_invalid', 'One or more profile values are invalid.', [ 'status' => 400, 'errors' => [ 'profile.name' => 'This field is required.', 'profile.bio' => 'Enter a valid value for this field.' ], 'codes' => [ 'profile.name' => 'profile_field_required', 'profile.bio' => 'Not A Code' ] ] )
);
completion_gate_assert( 'profile_values_invalid' === $completion_refusal->get_error_code() && 'profile_field_required' === ( $completion_refusal->get_error_data()['codes']['profile.name'] ?? null ) && ! array_key_exists( 'profile.bio', $completion_refusal->get_error_data()['codes'] ), 'A completion refusal keeps a valid field code and drops a malformed one.' );

// An archived required field does not block the member.
$ignored_catalogue = new class {
	public function snapshot(): array {
		return [ 'fields' => [ 'profile.old' => [ 'kind' => 'text', 'policy' => [ 'enabled' => true, 'archived' => true, 'edit_contexts' => [ 'profile' ] ], 'source' => [ 'provider' => 'buddypress', 'field_id' => 7 ] ] ], 'catalogue_revision' => 'rev-1', 'native_signature' => str_repeat( 'd', 64 ) ];
	}
	public function is_applicable( array $field, int $owner_id ): bool {
		return true;
	}
	public function allows_edit( array $field, string $context, int $owner_id ): bool {
		return false;
	}
};
$ignored_read = ( new IARF_Profile_Completion_Service( $ignored_catalogue, new stdClass(), new stdClass(), new stdClass() ) )->read( 12, [ 'profile.old' ] );
completion_gate_assert( is_array( $ignored_read ) && [] === $ignored_read['missing'], 'An archived required field does not block a member, so the read succeeds with nothing missing.' );

printf( "Profile completion gate/maintenance fixtures passed (%d assertions).\n", $GLOBALS['completion_gate_assertions'] );
