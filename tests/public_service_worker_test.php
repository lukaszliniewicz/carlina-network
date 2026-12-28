<?php
/**
 * Which pages print the service worker client, and which pages must tell a shared cache that they differ by login.
 * The decision functions are the plugin's own; the login state and the kind of page are stand-ins.
 */

declare(strict_types=1);

$member = false;
$app    = false;
function is_user_logged_in(): bool {
	return $GLOBALS['member'];
}
function iarf_network_is_full_app_request() {
	return $GLOBALS['app'];
}

$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
foreach ( array( 'iarf_network_registers_service_worker', 'iarf_network_page_varies_by_login' ) as $function ) {
	if ( 1 !== preg_match( '/^function ' . $function . '\(.*?^}$/ms', $source, $match ) ) {
		throw new RuntimeException( "Missing {$function}" );
	}
	eval( $match[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- The plugin file cannot be loaded without WordPress.
}

$failures = array();
$check    = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$cases = array(
	'a visitor to a public page'  => array( false, false, false, true ),
	'a member on a public page'   => array( true, false, true, true ),
	'a visitor to an app page'    => array( false, true, true, false ),
	'a member on an app page'     => array( true, true, true, false ),
);
foreach ( $cases as $label => $expected ) {
	[ $is_member, $is_app, $registers, $varies ] = $expected;
	$GLOBALS['member'] = $is_member;
	$GLOBALS['app']    = $is_app;
	$check( $registers === iarf_network_registers_service_worker(), "{$label} is answered wrongly for the worker client" );
	$check( $varies === iarf_network_page_varies_by_login(), "{$label} is answered wrongly for the cache header" );
}

if ( $failures ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}
echo "public service worker: ok\n";
