<?php
declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code, private string $message, private array $data ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}
final class WP_REST_Response {
	private array $headers = [];
	public function __construct( private array $data, private int $status = 200 ) {}
	public function get_data(): array { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function header( string $name, string $value ): void { $this->headers[$name] = $value; }
	public function get_headers(): array { return $this->headers; }
}
final class WP_REST_Request implements ArrayAccess {
	public function __construct( private string $body, private $id = '7' ) {}
	public function get_body(): string { return $this->body; }
	public function offsetGet( mixed $offset ): mixed { return 'id' === $offset ? $this->id : null; }
	public function offsetExists( mixed $offset ): bool { return 'id' === $offset; }
	public function offsetSet( mixed $offset, mixed $value ): void { throw new LogicException( 'Unexpected request mutation.' ); }
	public function offsetUnset( mixed $offset ): void { throw new LogicException( 'Unexpected request mutation.' ); }
}
function is_wp_error( $result ): bool { return $result instanceof WP_Error; }
function rest_ensure_response( array $result ): WP_REST_Response { return new WP_REST_Response( $result ); }
function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
	return new WP_REST_Response( [ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $error->get_error_data() ], $error->get_error_data()['status'] );
}
function get_current_user_id(): int { return $GLOBALS['value_controller_actor']; }
function current_user_can( string $cap ): bool { return in_array( $cap, $GLOBALS['value_controller_caps'], true ); }
function iarf_rest_require_approved_user(): bool|WP_Error { return $GLOBALS['value_controller_admission']; }

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-profile-value-controller.php';
$GLOBALS['value_controller_actor'] = 7;
$GLOBALS['value_controller_caps'] = [];
$GLOBALS['value_controller_admission'] = true;
$calls = [];
$factory_calls = 0;
$outcome = [ 'success' => true, 'updated' => [ 10 ], 'errors' => [] ];
$service = new class( $calls, $outcome ) {
	public function __construct( private array &$calls, private mixed &$outcome ) {}
	public function update_values( ...$args ) { $this->calls[] = $args; return $this->outcome; }
};
$controller = new IARF_Profile_Value_Controller( static function() use ( &$factory_calls, $service ) { $factory_calls++; return $service; } );
$assertions = 0;
function value_controller_assert( bool $ok, string $message ): void {
	global $assertions;
	$assertions++;
	if ( ! $ok ) throw new RuntimeException( $message );
}
function value_controller_response( WP_REST_Response $response, int $status, ?string $code = null ): void {
	value_controller_assert( $status === $response->get_status(), 'Wrong response status.' );
	if ( null !== $code ) value_controller_assert( $code === ( $response->get_data()['code'] ?? null ), 'Wrong REST error representation.' );
	value_controller_assert( 'private, no-store, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? null ), 'Private/no-store header missing.' );
	value_controller_assert( 'Authorization, Cookie' === ( $response->get_headers()['Vary'] ?? null ), 'Authorization cache variation missing.' );
}
value_controller_assert( 0 === $factory_calls, 'Construction must not build services.' );
$request = static fn( string $body, $id = '7' ) => new WP_REST_Request( $body, $id );
$valid = '{"fields":{"10":"A value"}}';
$GLOBALS['value_controller_actor'] = 0;
value_controller_response( $controller->update_member_profile( $request( $valid ) ), 401, 'rest_not_logged_in' );
$GLOBALS['value_controller_actor'] = 7;
$GLOBALS['value_controller_admission'] = new WP_Error( 'pending_approval', 'Pending.', [ 'status' => 403 ] );
value_controller_response( $controller->update_member_profile( $request( $valid ) ), 403, 'pending_approval' );
$GLOBALS['value_controller_admission'] = true;
// Strict approval never treats a false non-error result as admitted.
$GLOBALS['value_controller_admission'] = false;
value_controller_response( $controller->update_member_profile( $request( $valid ) ), 403, 'rest_forbidden' );
$GLOBALS['value_controller_admission'] = true;
value_controller_response( $controller->update_member_profile( $request( $valid, '8' ) ), 403, 'rest_forbidden' );
foreach ( [ '0', '-7', '07', '7x', 0, null ] as $id ) value_controller_response( $controller->update_member_profile( $request( $valid, $id ) ), 403, 'rest_forbidden' );
value_controller_assert( 0 === $factory_calls && [] === $calls, 'Admission failure must not construct/read a service.' );

$hash = str_repeat( 'a', 64 );
foreach ( [ '', '{', '[]', 'null', '{"fields":[]}', '{"fields":null}', '{"fields":{}}', '{"fields":{"10":"value"},"role":"administrator"}', '{"fields":{"10":"value"},"catalogue_revision":"' . $hash . '"}', '{"fields":{"10":"value"},"native_signature":"' . $hash . '"}', '{"fields":{"10":"value"},"catalogue_revision":null,"native_signature":null}', json_encode( [ 'fields' => (object) [ 10 => 'value' ], 'catalogue_revision' => $hash . "\n", 'native_signature' => $hash ] ), json_encode( [ 'fields' => (object) array_fill_keys( range( 1, 129 ), 'value' ) ] ), '{"fields":{"10":"' . str_repeat( 'x', 524288 ) . '"}}' ] as $body ) {
	value_controller_response( $controller->update_member_profile( $request( $body ) ), 400, 'profile_values_invalid' );
}
value_controller_assert( 0 === $factory_calls && [] === $calls, 'Invalid envelopes must not construct a service.' );
value_controller_response( $controller->update_member_profile( $request( $valid ) ), 200 );
value_controller_assert( [ 7, [ 10 => 'A value' ], null, null ] === $calls[0], 'Legacy numeric patch must keep its values and omit tokens.' );
$tokens = json_encode( [ 'fields' => (object) [ 'profile.number' => 0, 'profile.choices' => [ 'One', 'Two' ], 'profile.clear' => null ], 'catalogue_revision' => $hash, 'native_signature' => $hash ] );
$GLOBALS['value_controller_caps'] = [ 'bp_moderate' ];
value_controller_response( $controller->update_member_profile( $request( $tokens, '8' ) ), 200 );
value_controller_assert( [ 8, [ 'profile.number' => 0, 'profile.choices' => [ 'One', 'Two' ], 'profile.clear' => null ], $hash, $hash ] === $calls[1], 'Stable-key envelope must retain zero, lists, null and exact tokens.' );
$outcome = [ 'success' => false, 'status' => 'partial_failure', 'persisted' => [ 'profile.number' ], 'failed' => [ 'profile.choices' ], 'pending' => [], 'updated' => [ 10 ], 'errors' => [ 11 ] ];
$response = $controller->update_member_profile( $request( $valid ) );
value_controller_response( $response, 200 );
value_controller_assert( $response->get_data() === $outcome, 'Partial storage must not be turned into success.' );
$outcome = new WP_Error( 'profile_values_invalid', 'Invalid fields.', [ 'status' => 400, 'errors' => [ 'profile.number' => 'This field is required.' ] ] );
value_controller_response( $controller->update_member_profile( $request( $valid ) ), 400, 'profile_values_invalid' );
$throwing = new IARF_Profile_Value_Controller( static function() { throw new RuntimeException( 'Sensitive internal detail.' ); } );
$response = $throwing->update_member_profile( $request( $valid ) );
value_controller_response( $response, 503, 'profile_values_unavailable' );
value_controller_assert( ! str_contains( json_encode( $response->get_data() ), 'Sensitive' ), 'Exception detail must remain private.' );
echo 'profile value controller fixtures passed (' . $assertions . " assertions)\n";
