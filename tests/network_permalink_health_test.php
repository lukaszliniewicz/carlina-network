<?php
/**
 * Plain permalinks: Site Health says that the Network's addresses are not served, and an administrator on the dashboard
 * is told once, with a link to the setting. Everyone else, and every other screen, sees nothing.
 */

declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['permalink_test'] = [ 'option' => '', 'can_manage' => true, 'screen' => 'dashboard', 'filters' => [], 'actions' => [] ];

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['permalink_test']['filters'][ $hook ][] = $callback;
	return true;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['permalink_test']['actions'][ $hook ][] = $callback;
	return true;
}
function get_option( $name, $default = false ) {
	return 'permalink_structure' === $name ? $GLOBALS['permalink_test']['option'] : $default;
}
function current_user_can( $capability, ...$args ) {
	return 'manage_options' === $capability && $GLOBALS['permalink_test']['can_manage'];
}
function get_current_screen() {
	return (object) [ 'id' => $GLOBALS['permalink_test']['screen'] ];
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
}
function esc_url( $url ) {
	return (string) $url;
}
function esc_html__( $text, $domain = '' ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function wp_kses_post( $text ) {
	return (string) $text;
}
function __( $text, $domain = '' ) {
	return (string) $text;
}

$failures = [];
$check    = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/rewrites.php';

$health_test = null;
foreach ( $GLOBALS['permalink_test']['filters']['site_status_tests'] ?? [] as $filter ) {
	$tests = $filter( [] );
	$health_test = $tests['direct']['iarf_network_permalinks']['test'] ?? $health_test;
}
$check( is_string( $health_test ), 'Site Health gets a direct test for the Network addresses' );

$result = is_string( $health_test ) ? $health_test() : [];
$check( 'critical' === ( $result['status'] ?? '' ), 'plain permalinks are a critical Site Health result' );
$check( str_contains( (string) ( $result['description'] ?? '' ), 'Choose a structure other than Plain under' ), 'the Site Health result says what to change' );
$check( str_contains( (string) ( $result['actions'] ?? '' ), 'options-permalink.php' ), 'the Site Health result links to the Permalinks setting' );

$GLOBALS['permalink_test']['option'] = '/%postname%/';
$result = is_string( $health_test ) ? $health_test() : [];
$check( 'good' === ( $result['status'] ?? '' ) && '' === ( $result['actions'] ?? 'x' ), 'pretty permalinks are a good Site Health result with no action' );

$notice = $GLOBALS['permalink_test']['actions']['admin_notices'][0] ?? null;
$check( is_callable( $notice ), 'an admin notice is registered' );

$print = static function () use ( $notice ): string {
	ob_start();
	$notice();
	return (string) ob_get_clean();
};

$GLOBALS['permalink_test']['option'] = '';
$shown = is_callable( $notice ) ? $print() : '';
$check( str_contains( $shown, 'notice-error' ) && str_contains( $shown, 'options-permalink.php' ), 'an administrator on the dashboard is told once, with the link, while permalinks are plain' );

$GLOBALS['permalink_test']['screen'] = 'edit-post';
$check( '' === ( is_callable( $notice ) ? $print() : 'x' ), 'the notice is not printed on other screens' );

$GLOBALS['permalink_test']['screen'] = 'dashboard';
$GLOBALS['permalink_test']['can_manage'] = false;
$check( '' === ( is_callable( $notice ) ? $print() : 'x' ), 'a member who cannot change the setting is not told' );

$GLOBALS['permalink_test']['can_manage'] = true;
$GLOBALS['permalink_test']['option'] = '/%postname%/';
$check( '' === ( is_callable( $notice ) ? $print() : 'x' ), 'the notice goes once the structure is set' );

if ( $failures ) {
	fwrite( STDERR, "Network permalink health test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Network permalink health test passed.\n";
