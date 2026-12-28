<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
final class WP_CLI {
	public static array $commands = [];
	public static function add_command( string $name, string $class ): void { self::$commands[ $name ] = $class; }
	public static function error( string $message ): never { throw new RuntimeException( $message ); }
	public static function line( string $message ): void { throw new RuntimeException( 'Unexpected output before admission.' ); }
}
$GLOBALS['maintenance_actor'] = 0;
$GLOBALS['maintenance_admin'] = false;
function get_current_user_id(): int { return $GLOBALS['maintenance_actor']; }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && $GLOBALS['maintenance_admin']; }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
$GLOBALS['maintenance_meta'] = [];
function get_user_meta( int $user_id, string $key = '', bool $single = false ): mixed { return $GLOBALS['maintenance_meta'][ $user_id ][ $key ] ?? ''; }
function get_userdata( int $user_id ): ?object { return 9 === $user_id ? (object) [ 'user_email' => 'member@example.org' ] : null; }
function is_email( string $email ): bool { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-maintenance-command.php';
$assertions = 0;
function maintenance_assert( bool $passed, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $passed ) throw new RuntimeException( $message );
}
function maintenance_refuses( callable $operation, string $message ): void {
	try { $operation(); } catch ( RuntimeException $error ) {
		maintenance_assert( str_contains( $error->getMessage(), $message ), 'Unexpected refusal: ' . $error->getMessage() );
		return;
	}
	throw new RuntimeException( 'Missing refusal: ' . $message );
}
$command = new IARF_Profile_Maintenance_Command();
IARF_Profile_Maintenance_Command::register_hooks();
maintenance_assert( WP_CLI::$commands === [ 'iarf profile' => IARF_Profile_Maintenance_Command::class ], 'Maintenance registration must not instantiate a module.' );
$compiled_revision = new ReflectionMethod( $command, 'compiled_revision' );
maintenance_assert( 'a' === $compiled_revision->invoke( $command, [ 'revision' => 'a' ] ), 'Form import previews retain their compiled revision.' );
maintenance_assert( null === $compiled_revision->invoke( $command, null ), 'Directory-only import previews report a null compiled revision.' );
maintenance_assert( null === $compiled_revision->invoke( $command, [ 'revision' => 123 ] ), 'Preview output ignores malformed compiled revisions.' );
foreach ( [ 'status', 'install', 'export', 'import_preview', 'import_apply', 'publish', 'close', 'open', 'recovery_preview', 'recovery_complete' ] as $method ) {
	maintenance_refuses( static fn() => $command->{$method}( [], [] ), 'Select an administrator' );
}
$GLOBALS['maintenance_actor'] = 7;
maintenance_refuses( static fn() => $command->install( [], [ 'yes' => true ] ), 'Select an administrator' );
$GLOBALS['maintenance_admin'] = true;
maintenance_refuses( static fn() => $command->install( [], [] ), 'Use --yes' );
maintenance_refuses( static fn() => $command->install( [], [ 'yes' => false ] ), 'Use --yes' );

$directory = sys_get_temp_dir() . '/iarf-profile-maintenance-' . bin2hex( random_bytes( 5 ) );
mkdir( $directory, 0700 );
$write = new ReflectionMethod( $command, 'write_private' );
$read = new ReflectionMethod( $command, 'read_private' );
try {
	$input = [ 'schema_version' => 1, 'original' => 'A value retained only in a private file' ];
	$path = $directory . '/recovery.json';
	$write->invoke( $command, $path, $input );
	maintenance_assert( ( fileperms( $path ) & 0777 ) === 0600, 'Recovery files are private.' );
	maintenance_assert( $read->invoke( $command, $path ) === $input, 'Private JSON round-trips exactly.' );
	$original = file_get_contents( $path );
	maintenance_refuses( static fn() => $write->invoke( $command, $path, [ 'replacement' => true ] ), 'existing recovery file' );
	maintenance_assert( $original === file_get_contents( $path ), 'Recovery originals cannot be overwritten.' );
	chmod( $path, 0644 );
	maintenance_refuses( static fn() => $read->invoke( $command, $path ), 'private regular JSON' );
	chmod( $path, 0600 );
	$link = $directory . '/link.json';
	symlink( $path, $link );
	maintenance_refuses( static fn() => $read->invoke( $command, $link ), 'private regular JSON' );
	unlink( $link );
	file_put_contents( $path, '{bad json' );
	maintenance_refuses( static fn() => $read->invoke( $command, $path ), 'JSON file is invalid' );
	maintenance_refuses( static fn() => $write->invoke( $command, __DIR__ . '/never-create.json', $input ), 'outside the WordPress' );
} finally {
	foreach ( glob( $directory . '/*' ) ?: [] as $path ) unlink( $path );
	rmdir( $directory );
}
$GLOBALS['maintenance_actor'] = 0;
$GLOBALS['maintenance_admin'] = false;
maintenance_refuses( static fn() => $command->unbind_missing( [], [] ), 'Select an administrator' );
maintenance_refuses( static fn() => $command->unbind_missing( [], [ 'apply' => true ] ), 'Select an administrator' );
maintenance_assert( str_contains( (string) ( new ReflectionMethod( IARF_Profile_Maintenance_Command::class, 'unbind_missing' ) )->getDocComment(), '@subcommand unbind-missing' ), 'The unbind command must be exposed under its hyphenated name.' );
$unbound = IARF_Profile_Maintenance_Command::without_fields(
	[ 'bindings' => [ 'profile.gone' => [ 'field_id' => 9 ], 'profile.kept' => [ 'field_id' => 1 ] ], 'policies' => [ 'profile.gone' => [ 'enabled' => true ], 'profile.kept' => [ 'enabled' => false ] ] ],
	[ 'profile.gone', 'profile.absent' ]
);
maintenance_assert( [ 'profile.kept' => [ 'field_id' => 1 ] ] === $unbound['bindings'] && [ 'profile.kept' => [ 'enabled' => false ] ] === $unbound['policies'], 'Unbinding removes only the named field and its policy.' );

// Recovery takes an interrupted sign-up that is pending, or approved by automatic approval, and leaves its status to the administrator.
$recoverable = new ReflectionMethod( $command, 'recoverable_account' );
$recoverable_for = static function ( string $status, string $mode, string $incomplete ) use ( $recoverable, $command ): bool {
	$GLOBALS['maintenance_meta'] = [ 9 => [ 'iarf_approval_status' => $status, 'iarf_registration_approval_mode' => $mode, 'iarf_registration_incomplete' => $incomplete ] ];
	return $recoverable->invoke( $command, 9 );
};
maintenance_assert( $recoverable_for( 'pending', 'manual', '1' ), 'A pending interrupted sign-up is recoverable.' );
maintenance_assert( $recoverable_for( 'approved', 'automatic', '1' ), 'An interrupted sign-up approved by automatic approval is recoverable.' );
maintenance_assert( ! $recoverable_for( 'approved', 'manual', '1' ), 'An account approved by an administrator under manual approval is not recovered here.' );
maintenance_assert( ! $recoverable_for( 'rejected', 'manual', '1' ), 'A rejected account is not recovered here.' );
maintenance_assert( ! $recoverable_for( 'approved', 'automatic', '0' ), 'A sign-up that is already complete is not recovered again.' );
maintenance_assert( ! $recoverable_for( 'pending', 'manual', '' ), 'An account without the interruption marker is not recovered.' );
// The account gate is the entry point's first step; past it the profile module is needed, which this harness does not load.
$GLOBALS['maintenance_meta'] = [ 9 => [ 'iarf_approval_status' => 'approved', 'iarf_registration_approval_mode' => 'automatic', 'iarf_registration_incomplete' => '1' ] ];
$witness = new ReflectionMethod( $command, 'recovery_witness' );
try {
	$witness->invoke( $command, 9 );
} catch ( Throwable $error ) {
	maintenance_assert( ! str_contains( $error->getMessage(), 'Select an interrupted' ), 'recovery-preview accepts an interrupted account approved automatically: ' . $error->getMessage() );
}

echo "Profile maintenance command tests passed ({$assertions} assertions).\n";
