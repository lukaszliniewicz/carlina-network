<?php
/**
 * A certificate template that sets no title and no issuer takes both from the site: the network's name and its short
 * name, unless the site's own values say otherwise.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $plugin_inc . 'network-identity.php';
require_once $plugin_inc . 'site-values.php';
require_once $plugin_inc . 'lms/certificates/class-certificate-renderer.php';

function certificate_site_values_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Certificate site values test failed: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['stand_in']['options']['iarf_network_identity'] = array( 'name' => 'Example Network', 'short_name' => 'Example' );

$template = IARF_LMS_Certificate_Renderer::default_template();
certificate_site_values_assert( 'Example Learning Certificate' === $template['title'], 'the default title must name the site' );
certificate_site_values_assert( 'Example Network' === $template['issuer_snapshot']['name'], 'the default issuer must be the site' );

add_filter( 'iarf_network_certificate_title', static fn( $title ) => 'Certificate of Study' );
add_filter( 'iarf_network_organisation_name', static fn( $name ) => 'Example Institute' );
$template = IARF_LMS_Certificate_Renderer::default_template();
certificate_site_values_assert( 'Certificate of Study' === $template['title'], 'the site title must be used' );
certificate_site_values_assert( 'Example Institute' === $template['issuer_snapshot']['name'], 'the site organisation must be the issuer' );

echo "Certificate site values test passed\n";
