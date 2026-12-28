<?php

// A member's picture uploaded through the BuddyPress REST route, which the app uses, queues the derivative job for
// that member, as the classic upload does. The real user avatar service and dispatcher run over a real picture
// in the avatar folder; the WordPress actions and scheduler are small stand-ins.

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
	$GLOBALS['user_avatar_test_actions'][ $hook ][] = [ $callback, (int) $accepted_args ];
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $accepted_args );
}

function do_action( $hook, ...$args ): void {
	foreach ( $GLOBALS['user_avatar_test_actions'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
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

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

function wp_normalize_path( $path ): string {
	return str_replace( '\\', '/', (string) $path );
}

function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000001';
}

function get_option( $name, $default = false ) {
	return $default;
}

function bp_core_avatar_upload_path(): string {
	return $GLOBALS['user_avatar_test_uploads'];
}

function get_user_meta( $user_id, $key, $single = false ) {
	return $GLOBALS['user_avatar_test_meta'][ (int) $user_id ][ $key ] ?? '';
}

function update_user_meta( $user_id, $key, $value ): bool {
	$GLOBALS['user_avatar_test_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}

function delete_user_meta( $user_id, $key ): bool {
	unset( $GLOBALS['user_avatar_test_meta'][ (int) $user_id ][ $key ] );
	return true;
}

function as_has_scheduled_action( $hook, $args = null, $group = '' ): bool {
	return false;
}

function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '', $unique = false ): int {
	$GLOBALS['user_avatar_test_scheduled'][] = [ $hook, $args ];
	return count( $GLOBALS['user_avatar_test_scheduled'] );
}

function as_unschedule_all_actions( $hook, $args = null, $group = '' ): void {
	unset( $hook, $args, $group );
}

/** The request the BuddyPress REST route passes on: the member comes from its URL parameters. */
final class User_Avatar_Test_Request implements ArrayAccess {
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
require_once $services . 'class-media-job-dispatcher.php';
require_once $services . 'class-network-media-image-helper.php';
require_once $services . 'class-user-avatar-media-service.php';

$GLOBALS['user_avatar_test_uploads'] = sys_get_temp_dir() . '/iarf-user-avatar-' . bin2hex( random_bytes( 6 ) );
$avatar_dir = $GLOBALS['user_avatar_test_uploads'] . '/avatars/42';
mkdir( $avatar_dir, 0700, true );
$picture = imagecreatetruecolor( 60, 60 );
imagepng( $picture, $avatar_dir . '/4f3c2b1a-bpfull.png' );
imagedestroy( $picture );

$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

IARF_User_Avatar_Media_Service::register_hooks();

$scheduled_for_user = static function (): bool {
	foreach ( $GLOBALS['user_avatar_test_scheduled'] ?? [] as [ $hook, $args ] ) {
		if ( IARF_Media_Job_Dispatcher::USER_AVATAR_HOOK === $hook && [ 42 ] === $args ) {
			return true;
		}
	}
	return false;
};

// The app uploads through the BuddyPress REST route: its action gets the new picture, its response and the request.
$GLOBALS['user_avatar_test_scheduled'] = [];
do_action( 'bp_rest_attachments_member_avatar_create_item', (object) [ 'id' => 42 ], null, new User_Avatar_Test_Request( [ 'user_id' => 42 ] ) );
$check( $scheduled_for_user(), 'a picture uploaded through the BuddyPress REST route must queue the derivatives of that member' );

// The classic upload action keeps its handling.
$GLOBALS['user_avatar_test_scheduled'] = [];
do_action( 'bp_members_avatar_uploaded', 42 );
$check( $scheduled_for_user(), 'a picture uploaded through the classic action must still queue the derivatives' );

if ( $failures ) {
	fwrite( STDERR, "User avatar REST upload test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "User avatar REST upload test passed ({$checks} checks).\n";
