<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
$actor = 7;
function get_current_user_id(): int { return $GLOBALS['actor']; }
function current_user_can( string $capability ): bool { return 7 === get_current_user_id() && 'manage_options' === $capability; }
class DirectoryControllerResponse {
	public array $headers = [];
	public function __construct( public array $data ) {}
	public function header( string $key, string $value ): void { $this->headers[ $key ] = $value; }
}
function rest_ensure_response( $data ) { return is_wp_error( $data ) ? $data : new DirectoryControllerResponse( $data ); }
$routes = [];
function register_rest_route( $namespace, $path, $arguments ): void { $GLOBALS['routes'][ '/' . $namespace . $path ] = $arguments; }

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $base . 'directory/class-directory-configuration.php';
require $base . 'directory/class-directory-request-schemas.php';
require $base . 'services/class-request-idempotency-store.php';
require $base . 'api/class-profile-manager-controller.php';
require $base . 'api/class-directory-controller.php';

$calls = [];
$service = new class {
	public function read_admin_state(): array { $GLOBALS['calls'][] = 'read'; return [ 'source' => 'default' ]; }
	public function preview( ...$args ): array { $GLOBALS['calls'][] = $args; return [ 'compatible' => true ]; }
	public function save( ...$args ): array { $GLOBALS['calls'][] = $args; return [ 'success' => true ]; }
	public function schema(): array { return [ 'filters' => [] ]; }
	public function members( array $args ): array { return [ 'items' => [], 'page' => $args['page'] ?? 1 ]; }
};
$module = new class( $service ) {
	public function __construct( private object $service ) {}
	public function directory_settings(): object { return $this->service; }
	public function directory(): object { return $this->service; }
};
$controller = new IARF_Directory_Controller( static fn() => $module );
$controller->register_routes();
$passes = 0;
function check( bool $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( $message );
	$GLOBALS['passes']++;
}
$hash = str_repeat( 'a', 64 );
$body = [ 'composition' => IARF_Directory_Configuration::empty(), 'configuration_revision' => $hash, 'native_signature' => $hash ];
$request = new class {
	public string $raw = '';
	public string $key = '';
	public function get_body(): string { return $this->raw; }
	public function get_header( string $name ): string { return $this->key; }
	public function get_query_params(): array { return [ 'page' => '2' ]; }
};
$request->raw = json_encode( $body );
check( count( $routes ) === 4, 'Directory routes are registered once.' );
check( true === $controller->authorize_admin(), 'The existing profile admin authority is reused.' );
$actor = 9;
check( is_wp_error( $controller->read_settings( $request ) ) && [] === $calls, 'Denied callback performs no settings read.' );
check( is_wp_error( $controller->save_settings( $request ) ) && [] === $calls, 'Denied callback performs no settings write.' );
$schema = $controller->schema( $request );
check( $schema instanceof DirectoryControllerResponse && 'private, no-store' === $schema->headers['Cache-Control'], 'Public viewer projection is not shared-cacheable.' );
$actor = 7;
check( $controller->preview_settings( $request ) instanceof DirectoryControllerResponse, 'Exact typed preview reaches service.' );
check( $calls[0][0] === $body['composition'], 'Composition is passed without reinterpretation.' );
$body['composition']['filters'] = new stdClass();
$request->raw = json_encode( $body );
check( is_wp_error( $controller->preview_settings( $request ) ), 'Empty object cannot impersonate an empty list.' );
$body['composition'] = IARF_Directory_Configuration::empty();
$body['extra'] = true;
$request->raw = json_encode( $body );
check( is_wp_error( $controller->preview_settings( $request ) ), 'Unknown body keys are rejected.' );
unset( $body['extra'] );
$body['impact_token'] = $hash;
$request->raw = json_encode( $body );
check( 'idempotency_required' === $controller->save_settings( $request )->get_error_code(), 'A stable save key is mandatory.' );
$request->key = 'directory-controller-fixture-1234';
check( $controller->save_settings( $request ) instanceof DirectoryControllerResponse, 'Guarded save reaches settings service.' );
check( 7 === $calls[1][4] && $request->key === $calls[1][5], 'Actor and stable request key reach domain service.' );
$args = IARF_Directory_Request_Schemas::admin_args( true );
check( true === $args['composition']['required'] && isset( $args['composition']['allOf'][0]['required'] ), 'REST envelope separates argument presence from object required properties.' );
$pattern = $args['composition']['properties']['value_rules']['items']['properties']['badges']['items']['properties']['id']['pattern'];
check( 1 === preg_match( '~' . $pattern . '~D', '9member' ), 'REST accepts the domain-valid numeric-leading badge ID.' );
check( 200 === $args['composition']['properties']['member_types']['items']['properties']['slug']['maxLength'], 'Native member-type slug limits round-trip.' );
$blank_label = IARF_Directory_Configuration::empty();
$blank_label['value_rules'] = [ [ 'field_key' => 'custom.region', 'excluded_values' => [], 'labels' => [ [ 'value' => 'north', 'label' => '' ] ], 'badges' => [] ] ];
check( [] !== IARF_Directory_Configuration::validate( $blank_label ), 'Value mappings require a readable label in domain and REST admission.' );
$member_args = IARF_Directory_Request_Schemas::member_args();
check( isset( $member_args['include'] ) && 'string' === $member_args['include']['type'] && [ 'schema' ] === $member_args['include']['enum'], 'The members route declares include=schema.' );
$filter_answers = $member_args['filters']['additionalProperties']['anyOf'] ?? [];
// WordPress also reads one string as a list, so with oneOf it would match both and be refused.
check( 2 === count( $filter_answers ) && 'string' === ( $filter_answers[0]['type'] ?? null ) && 200 === ( $filter_answers[0]['maxLength'] ?? null ), 'A filter answer still accepts one bounded string.' );
check( 'array' === ( $filter_answers[1]['type'] ?? null ) && 20 === ( $filter_answers[1]['maxItems'] ?? null ) && 1 === ( $filter_answers[1]['items']['minLength'] ?? null ) && 200 === ( $filter_answers[1]['items']['maxLength'] ?? null ), 'A filter answer accepts a bounded answer list.' );
echo "Directory controller tests passed ({$passes} assertions).\n";
