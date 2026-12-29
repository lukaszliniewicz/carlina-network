<?php
/**
 * Addresses of pages and services that the plugin links to but does not provide.
 *
 * A site sets each address through its filter. Until it does, the address is empty and the app shows no link for it,
 * so a new site links to nothing it does not have. See docs/NETWORK_IDENTITY.md.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One address from a filter: a path on this site or an https address. Anything else is empty.
 *
 * @param string $filter  The filter the site sets the address with.
 * @param string $default The address when nothing sets it.
 * @param mixed  ...$args Values the filter needs to build the address, after the default.
 * @return string
 */
function iarf_network_site_link( string $filter, string $default = '', mixed ...$args ): string {
	$url = apply_filters( $filter, $default, ...array_values( $args ) );
	$url = is_string( $url ) ? trim( $url ) : '';
	return 1 === preg_match( '#^(https://\S+|/(?!/)\S*)$#', $url ) ? $url : '';
}

/**
 * The addresses that this network links to but does not provide itself.
 *
 * - `iarf_events_page_url`: the public events page; the app's "Browse public events" links use it.
 * - `iarf_donation_url`: where visitors to the course catalogue can give; the block is left out without it.
 *
 * The Library's page address comes from `iarf_library_page_url`, applied in iarf-network.php to the Library's own page.
 *
 * @return array{events_page_url: string, donation_url: string}
 */
function iarf_network_site_links(): array {
	return array(
		'events_page_url' => iarf_network_site_link( 'iarf_events_page_url' ),
		'donation_url'    => iarf_network_site_link( 'iarf_donation_url' ),
	);
}
