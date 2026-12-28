<?php
/**
 * The admin bar stays off the Network's own pages. Elsewhere WordPress decides, unless the site hides it everywhere.
 *
 * Runs the real rule in app-chrome.php over the stand-ins in tests/support/site-value-stand-ins.php.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';

// The Network's own app-page check is defined in the main plugin file; this test sets its answer.
$GLOBALS['admin_bar_test'] = array( 'app_page' => false );
function iarf_network_is_full_app_request(): bool {
	return (bool) $GLOBALS['admin_bar_test']['app_page'];
}

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $plugin_inc . 'site-values.php';
require_once $plugin_inc . 'app-chrome.php';

function admin_bar_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Admin bar test failed: {$message}\n" );
		exit( 1 );
	}
}

function admin_bar_test_shows( bool $app_page, bool $wordpress_shows ): bool {
	$GLOBALS['admin_bar_test']['app_page'] = $app_page;
	return (bool) apply_filters( 'show_admin_bar', $wordpress_shows );
}

// A site that sets nothing: the Network's pages have no bar, and other pages follow WordPress.
admin_bar_test_assert( true === admin_bar_test_shows( false, true ), 'an ordinary page must keep the bar WordPress gives it' );
admin_bar_test_assert( false === admin_bar_test_shows( false, false ), 'an ordinary page must not show a bar WordPress hides' );
admin_bar_test_assert( false === admin_bar_test_shows( true, true ), 'a Network app page must have no admin bar' );

// A site that hides the bar on every page.
add_filter( 'iarf_network_admin_bar_hidden_everywhere', static fn() => true );
admin_bar_test_assert( false === admin_bar_test_shows( false, true ), 'a site that hides the bar everywhere must hide it on an ordinary page' );
admin_bar_test_assert( false === admin_bar_test_shows( true, true ), 'a site that hides the bar everywhere must hide it on app pages' );

echo "Admin bar test passed\n";
