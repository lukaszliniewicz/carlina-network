<?php
/**
 * The calendar's sign-in dialog sends a visitor to the site's own sign-in, and shows the membership block only when the
 * site writes one.
 *
 * Both copies of the dialog are rendered from the calendar's template, over the stand-ins in tests/support.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';

// The Network's own addresses for the return page and for registration are defined in course-equivalents.php.
function iarf_network_return_url(): string {
	return home_url( '/event/example-session/' );
}
function iarf_network_register_url(): string {
	return home_url( '/register' );
}

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $plugin_inc . 'network-identity.php';
require_once $plugin_inc . 'site-values.php';

function signin_dialog_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Sign-in dialog test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Renders one copy of the dialog, as the calendar's template holds it: 1 is the listing's copy, 2 the event page's. */
function signin_dialog_render( int $occurrence ): string {
	$file = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-display.php';
	$src  = (string) file_get_contents( $file );
	$pos  = -1;
	for ( $i = 0; $i < $occurrence; $i++ ) {
		$pos = strpos( $src, '<!-- Login Required Modal -->', $pos + 1 );
	}
	$start      = strrpos( substr( $src, 0, $pos ), "\n" ) + 1;
	$end_marker = strpos( $src, '<div id="iarf-cal-login-modal-course-info"', $pos );
	$end        = strrpos( substr( $src, 0, $end_marker ), "\n" ) + 1;
	$fragment = substr( $src, $start, $end - $start );
	$_SERVER['REQUEST_URI'] = '/event/example-session/';
	ob_start();
	eval( '?>' . $fragment );
	return (string) ob_get_clean();
}

$return_url = home_url( '/event/example-session/' );
$login_href = 'href="' . wp_login_url( $return_url ) . '"';
$signup_href = 'href="' . home_url( '/register' ) . '"';

// A site that sets nothing: its own sign-in, its own registration, and no membership block.
foreach ( array( 1, 2 ) as $copy ) {
	$html = signin_dialog_render( $copy );
	signin_dialog_assert( ! preg_match( '#https?://(?!' . preg_quote( (string) parse_url( home_url( '/' ), PHP_URL_HOST ), '#' ) . '[/"?])#', $html ), "copy {$copy} must not send visitors to another site" );
	signin_dialog_assert( str_contains( $html, $login_href ), "copy {$copy} must log in on this site, returning to the event" );
	signin_dialog_assert( str_contains( $html, $signup_href ), "copy {$copy} must register on this site" );
	signin_dialog_assert( ! str_contains( $html, 'Membership Information' ), "copy {$copy} must leave out the membership block" );
}

// A site that sets its links and its membership paragraphs.
add_filter( 'iarf_network_signin_login_url', static fn( $url ) => 'https://example.org/login' );
add_filter( 'iarf_network_signin_register_url', static fn( $url ) => 'https://example.org/join' );
add_filter(
	'iarf_network_membership_paragraphs',
	static fn( $paragraphs ) => array( 'Join <a href="https://example.org/membership">the members</a>.' )
);
foreach ( array( 1, 2 ) as $copy ) {
	$html = signin_dialog_render( $copy );
	signin_dialog_assert( str_contains( $html, 'href="https://example.org/login"' ), "copy {$copy} must use the login address the site sets" );
	signin_dialog_assert( str_contains( $html, 'href="https://example.org/join"' ), "copy {$copy} must use the registration address the site sets" );
	signin_dialog_assert( str_contains( $html, 'Membership Information' ), "copy {$copy} must show the membership block when the site sets one" );
	signin_dialog_assert(
		str_contains( $html, '<p>Join <a href="https://example.org/membership">the members</a>.</p>' ),
		"copy {$copy} must print the membership paragraph the site sets"
	);
}

echo "Sign-in dialog test passed\n";
