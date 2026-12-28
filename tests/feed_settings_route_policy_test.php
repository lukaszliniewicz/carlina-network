<?php
/**
 * Sitewide discussion themes are a member read; changing them stays administrative.
 *
 * The route lives under /admin/, and the inventory builder once classed its GET
 * as administrator-only for that reason. Every member's feed then received 404
 * and showed "General" alone.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem or JSON wrappers.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$root           = dirname( __DIR__ );
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$security_path  = $root . '/wp-content/plugins/iarf-network/inc/security/';
foreach (
	array(
		'class-policy-action.php',
		'class-access-context.php',
		'class-resource-reference.php',
		'class-policy-decision.php',
		'class-policy-kernel.php',
		'class-route-policy-inventory.php',
	) as $file
) {
	require_once $security_path . $file;
}

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};
$assert_same     = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};

$path   = '/iarf/v1/admin/settings/global';
$routes = array(
	'read'  => array(
		'namespace'           => 'iarf/v1',
		'path'                => $path,
		'methods'             => array( 'GET' ),
		'callback'            => 'IARF_System_Controller::get_global_settings',
		'permission_callback' => 'Closure',
		'args'                => array(),
	),
	'write' => array(
		'namespace'           => 'iarf/v1',
		'path'                => $path,
		'methods'             => array( 'POST' ),
		'callback'            => 'IARF_System_Controller::update_global_settings',
		'permission_callback' => 'Closure',
	),
);

$decide = static function ( array $entry, IARF_Access_Context $actor ): IARF_Policy_Decision {
	$resource = new IARF_Resource_Reference(
		$entry['resource']['type'],
		0,
		array(
			'auth_class'          => $entry['auth_class'],
			'data_class'          => $entry['data_class'],
			'projection'          => $entry['projection'],
			'cache_policy'        => $entry['cache_policy'],
			'required_capability' => (string) ( $entry['required_capability'] ?? '' ),
			'visibility'          => 'member',
		)
	);
	return ( new IARF_Policy_Kernel() )->decide( $actor, $resource, $entry['action'] );
};

$runtime_path = sys_get_temp_dir() . '/feed-settings-route-policy-' . bin2hex( random_bytes( 8 ) ) . '.json';
$failure      = null;
try {
	$inventory_document = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
	$inventory          = IARF_Route_Policy_Inventory::from_file( $inventory_path );
	$read               = $inventory->find( 'GET', $path );
	$write              = $inventory->find( 'POST', $path );
	$assert( is_array( $read ) && is_array( $write ), 'Both global settings registrations must be in the reviewed inventory.' );

	$assert_same( 'approved_member', $read['auth_class'] ?? null, 'Reading the sitewide themes must be open to approved members.' );
	$assert( array_key_exists( 'required_capability', $read ) && null === $read['required_capability'], 'Reading the sitewide themes must not require a capability.' );
	$assert_same( 'member', $read['data_class'] ?? null, 'The themes list is member data.' );
	$assert_same( 'role_capability', $write['auth_class'] ?? null, 'Changing the sitewide themes must stay administrative.' );
	$assert_same( 'manage_options', $write['required_capability'] ?? null, 'Changing the sitewide themes must require manage_options.' );

	$member        = new IARF_Access_Context( 42, 'approved' );
	$administrator = new IARF_Access_Context( 7, 'approved', array( 'manage_options' ) );
	$assert( $decide( $read, $member )->is_allowed(), 'An ordinary member must be allowed to read the sitewide themes.' );
	$assert( $decide( $read, $administrator )->is_allowed(), 'An administrator must be allowed to read the sitewide themes.' );
	$assert( ! $decide( $read, new IARF_Access_Context( 43, 'pending' ) )->is_allowed(), 'An account awaiting approval must not read the sitewide themes.' );
	$assert( ! $decide( $read, new IARF_Access_Context( 0, 'anonymous' ) )->is_allowed(), 'A signed-out visitor must not read the sitewide themes.' );
	$assert( ! $decide( $write, $member )->is_allowed(), 'An ordinary member must not change the sitewide themes.' );
	$assert( $decide( $write, $administrator )->is_allowed(), 'An administrator must be allowed to change the sitewide themes.' );

	// The generator must agree, or the next inventory refresh would close the read again.
	$write_args             = (array) ( $write['schema']['request'] ?? array() );
	$routes['write']['args'] = $write_args;
	if ( file_put_contents( $runtime_path, json_encode( array( 'routes' => array_values( $routes ) ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ) === false ) {
		throw new RuntimeException( 'Could not write the synthetic route export.' );
	}
	$output = array();
	$status = 1;
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute the fixed local builder against this owned synthetic export.
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $runtime_path ) . ' 2>&1', $output, $status );
	$generated = json_decode( implode( PHP_EOL, $output ), true );
	$assert( 0 === $status && is_array( $generated ), 'The inventory builder must accept the two registrations.' );
	$by_method = array();
	foreach ( (array) ( $generated['routes'] ?? array() ) as $entry ) {
		$by_method[ implode( ',', (array) $entry['methods'] ) ] = $entry;
	}
	$committed = array();
	foreach ( (array) $inventory_document['routes'] as $entry ) {
		if ( ( $entry['path'] ?? '' ) === $path ) {
			$committed[ implode( ',', (array) $entry['methods'] ) ] = $entry;
		}
	}
	$assert_same( $committed['GET'] ?? null, $by_method['GET'] ?? false, 'The reviewed read row must equal the builder output.' );
	$assert_same( 'role_capability', $by_method['POST']['auth_class'] ?? null, 'The builder must keep the write administrative.' );
	$assert_same( 'manage_options', $by_method['POST']['required_capability'] ?? null, 'The builder must keep manage_options on the write.' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	if ( is_file( $runtime_path ) ) {
		unlink( $runtime_path );
	}
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL: ' . $failure->getMessage() . PHP_EOL );
	exit( 1 );
}

echo "Feed settings route policy test passed ({$assertion_count} assertions).\n";
