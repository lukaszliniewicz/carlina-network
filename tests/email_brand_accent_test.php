<?php
/**
 * The accent colour of the e-mails comes from the brand: the site's own colour when the brand sets none,
 * the brand's hex colour when it sets one, and the site's colour again when what it sets is not a hex colour.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/network-identity.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';

function email_brand_accent_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "E-mail brand accent test failed: {$message}\n" );
		exit( 1 );
	}
}

email_brand_accent_assert( iarf_network_theme_colour() === IARF_Email_Brand::accent_colour(), 'a brand that sets no accent must take the site\'s own colour' );

add_filter( 'iarf_email_brand_override', static fn( $brand ) => array_merge( $brand, array( 'accent_colour' => '#0A7A4B' ) ) );
email_brand_accent_assert( '#0A7A4B' === IARF_Email_Brand::accent_colour(), 'a site accent must be used' );

add_filter( 'iarf_email_brand_override', static fn( $brand ) => array_merge( $brand, array( 'accent_colour' => 'red' ) ) );
email_brand_accent_assert( iarf_network_theme_colour() === IARF_Email_Brand::accent_colour(), 'a value that is not a hex colour must give the site\'s own colour' );
email_brand_accent_assert( '#1F2937' === iarf_network_theme_colour(), 'a site that names no colour gets the neutral one' );

echo "E-mail brand accent test passed\n";
