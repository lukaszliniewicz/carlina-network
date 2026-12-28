<?php
/**
 * The network's outbound requests identify themselves with a user agent that names the product and the site's own address;
 * the site may set another.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-values.php';

function http_user_agent_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Outbound user agent test failed: {$message}\n" );
		exit( 1 );
	}
}

$address = untrailingslashit( home_url() );
http_user_agent_assert(
	'SafeHTTP/3.0 (+' . $address . ')' === iarf_network_http_user_agent(),
	'a site that sets no user agent must identify itself by its own address'
);

add_filter( 'iarf_network_http_user_agent', static fn( $agent ) => 'Example-Client/1.0 (+https://example.org)' );
http_user_agent_assert(
	'Example-Client/1.0 (+https://example.org)' === iarf_network_http_user_agent(),
	'the site user agent must be used'
);

echo "Outbound user agent test passed\n";
