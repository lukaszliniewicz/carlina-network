<?php
declare( strict_types = 1 );

/** Members cannot change their own email or password through core's user routes or wp-admin. */
final class WP_Error {
	private array $errors = [];
	public function __construct( private string $code = '', string $message = '', private array $data = [] ) { if ( '' !== $code ) { $this->errors[ $code ] = $message; } }
	public function add( string $code, string $message ): void { $this->errors[ $code ] = $message; }
	public function get_error_code(): string { return (string) array_key_first( $this->errors ); }
	public function get_error_messages(): array { return array_values( $this->errors ); }
	public function get_error_data(): array { return $this->data; }
	public function has_errors(): bool { return [] !== $this->errors; }
}
final class WP_REST_Request implements ArrayAccess {
	public function __construct( private string $method, private array $params = [] ) {}
	public function get_method(): string { return $this->method; }
	public function offsetExists( mixed $key ): bool { return isset( $this->params[ $key ] ); }
	public function offsetGet( mixed $key ): mixed { return $this->params[ $key ] ?? null; }
	public function offsetSet( mixed $key, mixed $value ): void { $this->params[ $key ] = $value; }
	public function offsetUnset( mixed $key ): void { unset( $this->params[ $key ] ); }
}
class WP_REST_Users_Controller {}
final class BP_REST_Members_Endpoint extends WP_REST_Users_Controller {}
final class WP_REST_Posts_Controller {}
function __( $text, $domain = 'default' ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function is_user_logged_in(): bool { return $GLOBALS['actor'] > 0; }
function get_current_user_id(): int { return $GLOBALS['actor']; }
function current_user_can( $cap ): bool { return 'edit_users' === $cap && 1 === $GLOBALS['actor']; }
function wp_get_current_user(): object { return (object) [ 'ID' => $GLOBALS['actor'], 'user_email' => 'ada@example.org', 'user_nicename' => 'ada' ]; }
function home_url( $path ): string { return 'https://example.test' . $path; }
function esc_url( $url ): string { return $url; }
function add_filter( ...$args ): void {}
function add_action( ...$args ): void {}
function remove_action( $hook, $callback ): void { $GLOBALS['removed'][] = [ $hook, $callback ]; }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-account-credentials-guard.php';

$passes = 0;
function guard_assert( bool $ok, string $message ): void { global $passes; if ( ! $ok ) { throw new RuntimeException( $message ); } ++$passes; }
function guard_rest( string $method, array $params, object $controller = new WP_REST_Users_Controller(), string $callback = 'update_current_item' ): mixed {
	return IARF_Account_Credentials_Guard::guard_rest( null, [ 'callback' => [ $controller, $callback ] ], new WP_REST_Request( $method, $params ) );
}
function guard_refused( mixed $result ): bool { return $result instanceof WP_Error && 'account_credentials_elsewhere' === $result->get_error_code() && 403 === $result->get_error_data()['status']; }

$GLOBALS['actor'] = 5;
guard_assert( guard_refused( guard_rest( 'POST', [ 'password' => 'taken-over' ] ) ), 'A member cannot set a new password through /wp/v2/users/me.' );
guard_assert( guard_refused( guard_rest( 'PUT', [ 'email' => 'thief@example.org' ] ) ), 'A member cannot move their address through /wp/v2/users/me.' );
guard_assert( guard_refused( guard_rest( 'PATCH', [ 'id' => 5, 'password' => 'taken-over' ], new WP_REST_Users_Controller(), 'update_item' ) ), 'Nor through /wp/v2/users/5.' );
guard_assert( guard_refused( guard_rest( 'POST', [ 'id' => 5, 'email' => 'thief@example.org' ], new BP_REST_Members_Endpoint(), 'update_item' ) ), 'Nor through a controller built on the core users controller.' );
guard_assert( null === guard_rest( 'POST', [ 'email' => 'ADA@example.org', 'description' => 'Hello' ] ), 'The unchanged address (any case) and other fields still save.' );
guard_assert( null === guard_rest( 'GET', [ 'password' => 'ignored' ] ), 'Reads are untouched.' );
guard_assert( null === guard_rest( 'POST', [ 'id' => 6, 'password' => 'x' ], new WP_REST_Users_Controller(), 'update_item' ), 'Another account is left to core permissions.' );
guard_assert( null === guard_rest( 'POST', [ 'password' => 'x' ], new WP_REST_Posts_Controller(), 'update_item' ), 'Other controllers are untouched.' );
$earlier = new WP_Error( 'rest_forbidden', 'No.', [ 'status' => 403 ] );
guard_assert( $earlier === IARF_Account_Credentials_Guard::guard_rest( $earlier, [ 'callback' => [ new WP_REST_Users_Controller(), 'update_current_item' ] ], new WP_REST_Request( 'POST', [ 'password' => 'x' ] ) ), 'An earlier refusal is kept.' );
$GLOBALS['actor'] = 1;
guard_assert( null === guard_rest( 'POST', [ 'password' => 'admin-change' ] ), 'People who can edit users keep core behaviour.' );
$GLOBALS['actor'] = 0;
guard_assert( null === guard_rest( 'POST', [ 'password' => 'x' ] ), 'Signed-out requests are left to core authentication.' );

$GLOBALS['actor'] = 5; $GLOBALS['removed'] = [];
IARF_Account_Credentials_Guard::skip_core_email_confirmation();
guard_assert( [ [ 'personal_options_update', 'send_confirmation_on_profile_email' ] ] === $GLOBALS['removed'], "Core's profile-page email link, which needs no password, is skipped for members." );
$errors = new WP_Error();
IARF_Account_Credentials_Guard::guard_profile( $errors, true, (object) [ 'ID' => 5, 'user_email' => 'ada@example.org', 'user_pass' => 'taken-over' ] );
guard_assert( 'account_credentials_elsewhere' === $errors->get_error_code() && str_contains( $errors->get_error_messages()[0], 'https://example.test/network/members/ada/settings' ), 'A password set on the profile page is refused with a link to the account settings.' );
$errors = new WP_Error();
IARF_Account_Credentials_Guard::guard_profile( $errors, true, (object) [ 'ID' => 5, 'user_email' => 'thief@example.org' ] );
guard_assert( $errors->has_errors(), 'A new address on the profile page is refused.' );
$errors = new WP_Error();
IARF_Account_Credentials_Guard::guard_profile( $errors, true, (object) [ 'ID' => 5, 'user_email' => 'Ada@Example.org', 'first_name' => 'Ada' ] );
guard_assert( ! $errors->has_errors(), 'Other profile fields still save.' );
$GLOBALS['actor'] = 1; $GLOBALS['removed'] = [];
IARF_Account_Credentials_Guard::skip_core_email_confirmation();
$errors = new WP_Error();
IARF_Account_Credentials_Guard::guard_profile( $errors, true, (object) [ 'ID' => 1, 'user_email' => 'new-admin@example.org', 'user_pass' => 'admin-change' ] );
guard_assert( [] === $GLOBALS['removed'] && ! $errors->has_errors(), 'Administrators keep the profile page as it is.' );

$GLOBALS['actor'] = 5; $GLOBALS['removed'] = [];
IARF_Account_Credentials_Guard::skip_buddypress_general_settings();
guard_assert( [ [ 'bp_actions', 'bp_settings_action_general' ], [ 'bp_actions', 'bp_settings_verify_email_change' ] ] === $GLOBALS['removed'], "BuddyPress's own email and password form and its emailed confirmation are closed to members." );
$GLOBALS['actor'] = 1; $GLOBALS['removed'] = [];
IARF_Account_Credentials_Guard::skip_buddypress_general_settings();
guard_assert( [] === $GLOBALS['removed'], 'Administrators keep BuddyPress general settings.' );

printf( "Account credentials guard fixtures passed (%d assertions).\n", $passes );
