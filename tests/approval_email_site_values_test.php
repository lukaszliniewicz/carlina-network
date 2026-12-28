<?php
/**
 * The two sentences about the network in the approval e-mail come from the site's values. A site that sets no intro gets
 * no paragraph about the organisation, and its guide sentence stays neutral.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-values.php';

function approval_site_values_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Approval e-mail site values test failed: {$message}\n" );
		exit( 1 );
	}
}

approval_site_values_assert( '' === iarf_network_approval_intro(), 'a site that sets no intro must leave the paragraph out' );
approval_site_values_assert(
	'The %s shows how the Network works, one short video at a time.' === iarf_network_approval_guide_sentence(),
	'the neutral guide sentence must keep its link placeholder'
);

add_filter( 'iarf_network_approval_intro', static fn( $text ) => 'Example intro for members.' );
add_filter( 'iarf_network_approval_guide_sentence', static fn( $sentence ) => 'Read the %s first.' );
approval_site_values_assert( 'Example intro for members.' === iarf_network_approval_intro(), 'the site intro must be used' );
approval_site_values_assert( 'Read the %s first.' === iarf_network_approval_guide_sentence(), 'the site guide sentence must be used' );

echo "Approval e-mail site values test passed\n";
