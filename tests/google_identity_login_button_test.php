<?php
declare( strict_types = 1 );

/** The Google button on a login page: it passes the page the member asked for to the local start route, and only a page on this site. */
define( 'ABSPATH', __DIR__ . '/' );
$passes = 0;

function button_assert( bool $ok, string $message ): void {
	global $passes;
	if ( ! $ok ) { throw new RuntimeException( $message ); }
	++$passes;
}

function __( string $text, string $domain = '' ): string { return $text; }
function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES ); }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function plugins_url( string $path = '', string $plugin = '' ): string { return 'https://example.test/wp-content/plugins/iarf-network/' . $path; }
function wp_unslash( $value ) { return stripslashes( $value ); }
function is_wp_error( $thing ): bool { return false; }
function add_query_arg( string $key, string $value, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value; } // As WordPress does: the caller encodes the value.
// WordPress's rule for same-site destinations: a path on this site or an address on example.test, anything else falls back.
function wp_validate_redirect( string $location, string $fallback = '' ): string { $host = parse_url( $location, PHP_URL_HOST ); return ( str_starts_with( $location, '/' ) && ! str_starts_with( $location, '//' ) ) || 'example.test' === $host ? $location : $fallback; }
class IARF_Google_Identity_Configuration {
	public function read(): array { return [ 'enabled' => true, 'start_url' => 'https://example.test/wp-json/iarf/v1/identity/google/start' ]; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-identity-presentation.php';

$start  = 'https://example.test/wp-json/iarf/v1/identity/google/start';
$wanted = 'https://example.test/network/members/me/settings';
$href   = static fn( string $button ): string => 1 === preg_match( '/href="([^"]*)"/', $button, $found ) ? $found[1] : '';
$button = static fn(): string => IARF_Identity_Presentation::google_button( 'Sign in with Google' );

$_GET = [];
button_assert( $start === $href( $button() ), 'Without a wanted page the button starts sign-in as before.' );
$_GET['redirect_to'] = $wanted;
button_assert( $start . '?redirect_to=' . rawurlencode( $wanted ) === $href( $button() ), 'A wanted page on this site rides to the start route.' );
$_GET['redirect_to'] = 'https://evil.example/phish';
button_assert( $start === $href( $button() ), 'A wanted page on another site is not carried.' );
$_GET['redirect_to'] = $wanted . '?pad=' . str_repeat( 'a', 2100 );
button_assert( $start === $href( $button() ), 'An over-long wanted page is not carried.' );

printf( "Google login button fixtures passed (%d assertions).\n", $passes );
