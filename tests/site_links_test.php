<?php
/**
 * Behaviour test: the addresses a site links to that the plugin does not provide. Each one is empty until a site's
 * filter sets it, an address that is not a path on the site or an https address is refused, and the Library's
 * address keeps the page's own address unless the filter replaces it.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['links_filters'] = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['links_filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['links_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-links.php';

$failures = array();
$expect   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

// Nothing set: no events page, no donation address.
$expect( array( 'events_page_url' => '', 'donation_url' => '' ) === iarf_network_site_links(), 'a site that sets nothing links to no events page and takes no donations' );

// A path on the site and an https address are used as they are, with the spaces at the ends removed.
add_filter( 'iarf_events_page_url', static fn(): string => ' /events/ ' );
add_filter( 'iarf_donation_url', static fn(): string => 'https://donate.example.org/give' );
$expect( '/events/' === iarf_network_site_links()['events_page_url'], 'a path on the site is kept as the events page' );
$expect( 'https://donate.example.org/give' === iarf_network_site_links()['donation_url'], 'an https address is kept as the donation address' );

// Anything else is refused: a protocol-relative address, a script address, a bare scheme, and a value that is not text.
foreach ( array( '//elsewhere.example.org/', 'javascript:alert(1)', 'https://', 'mailto:someone@example.org' ) as $unsafe ) {
	$GLOBALS['links_filters']                  = array();
	add_filter( 'iarf_donation_url', static fn(): string => $unsafe );
	$expect( '' === iarf_network_site_links()['donation_url'], "the address '{$unsafe}' is refused" );
}
$GLOBALS['links_filters'] = array();
add_filter( 'iarf_events_page_url', static fn(): array => array( '/events/' ) );
$expect( '' === iarf_network_site_links()['events_page_url'], 'a value that is not text is refused' );

// The Library's address: the page's own address stands unless the filter gives another; an empty page address
// falls back to what the filter gives, which is how a site without a Library page of its own names its address.
$GLOBALS['links_filters'] = array();
$expect( '/library-page/' === iarf_network_site_link( 'iarf_library_page_url', '/library-page/' ), 'the Library page address is kept when nothing replaces it' );
$expect( '' === iarf_network_site_link( 'iarf_library_page_url', '' ), 'the Library address is empty when there is no page and no filter' );
add_filter( 'iarf_library_page_url', static fn( string $url ): string => '' !== $url ? $url : '/library/' );
$expect( '/library/' === iarf_network_site_link( 'iarf_library_page_url', '' ), 'a filter can name the Library when the site has no page for it' );
$expect( '/library-page/' === iarf_network_site_link( 'iarf_library_page_url', '/library-page/' ), 'a filter that falls back keeps the Library page where there is one' );

if ( $failures ) {
	fwrite( STDERR, "Site links test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Site links test passed.\n";
