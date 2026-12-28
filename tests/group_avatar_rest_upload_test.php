<?php

// A group picture uploaded through the BuddyPress REST route, which the app uses, reaches the same handler as an
// upload through the classic route. The real group avatar service registers its hooks; the WordPress actions are a
// small dispatcher, and the request is an array-like object, as WP_REST_Request is.

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	$GLOBALS['avatar_test_actions'][ $hook ][] = [ $callback, (int) $accepted_args ];
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $accepted_args );
}

function do_action( $hook, ...$args ): void {
	foreach ( $GLOBALS['avatar_test_actions'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
		call_user_func_array( $callback, array_slice( $args, 0, $accepted ) );
	}
}

function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}

function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_textarea_field( $value ): string {
	return trim( (string) $value );
}

function wp_normalize_path( $path ): string {
	return str_replace( '\\', '/', (string) $path );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000000';
}

function get_option( $name, $default = false ) {
	return $default;
}

function groups_get_group( $args = [] ) {
	$id = is_array( $args ) ? (int) ( $args['group_id'] ?? 0 ) : (int) $args;
	return 77 === $id ? (object) [ 'id' => 77, 'status' => 'private' ] : false;
}

function groups_get_groupmeta( $group_id, $key, $single = true ) {
	return $GLOBALS['avatar_test_groupmeta'][ (int) $group_id ][ $key ] ?? '';
}

function groups_update_groupmeta( $group_id, $key, $value ): bool {
	$GLOBALS['avatar_test_groupmeta'][ (int) $group_id ][ $key ] = $value;
	return true;
}

function groups_delete_groupmeta( $group_id, $key ): bool {
	unset( $GLOBALS['avatar_test_groupmeta'][ (int) $group_id ][ $key ] );
	return true;
}

/** BuddyPress keeps legacy group avatars under this folder; the group in this test has none. */
function bp_core_avatar_upload_path(): string {
	return $GLOBALS['avatar_test_uploads'];
}

/** The request the BuddyPress REST route passes on: the group comes from its URL parameters. */
final class Avatar_Test_Request implements ArrayAccess {
	public function __construct( private array $params ) {}

	public function offsetExists( mixed $offset ): bool {
		return isset( $this->params[ $offset ] );
	}

	public function offsetGet( mixed $offset ): mixed {
		return $this->params[ $offset ] ?? null;
	}

	public function offsetSet( mixed $offset, mixed $value ): void {
		$this->params[ $offset ] = $value;
	}

	public function offsetUnset( mixed $offset ): void {
		unset( $this->params[ $offset ] );
	}
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-group-avatar-derivative-service.php';

$GLOBALS['avatar_test_uploads'] = sys_get_temp_dir() . '/iarf-avatar-uploads-' . bin2hex( random_bytes( 6 ) );
mkdir( $GLOBALS['avatar_test_uploads'], 0700 );

$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

IARF_Group_Avatar_Derivative_Service::register_hooks();

$generation = static fn(): int => (int) groups_get_groupmeta( 77, IARF_Group_Avatar_Derivative_Service::GROUPMETA_POLICY_GENERATION, true );

// The app uploads through the BuddyPress REST route: its action gets the new picture, its response and the request.
$before = $generation();
do_action( 'bp_rest_attachments_group_avatar_create_item', (object) [ 'id' => 77 ], null, new Avatar_Test_Request( [ 'group_id' => 77 ] ) );
$check( $generation() > $before, 'an avatar uploaded through the BuddyPress REST route must be handled for the group in its request' );

// The classic upload action keeps its handling.
$before = $generation();
do_action( 'groups_avatar_uploaded', 77 );
$check( $generation() > $before, 'an avatar uploaded through the classic action must still be handled' );

// A REST upload without a group in its request is not handled for any group.
$before = $generation();
do_action( 'bp_rest_attachments_group_avatar_create_item', (object) [ 'id' => 0 ], null, new Avatar_Test_Request( [] ) );
$check( $generation() === $before, 'a REST upload without a group must not change any group' );

rmdir( $GLOBALS['avatar_test_uploads'] );

if ( $failures ) {
	fwrite( STDERR, "Group avatar REST upload test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Group avatar REST upload test passed ({$checks} checks).\n";
