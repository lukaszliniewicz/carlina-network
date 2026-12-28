<?php
/**
 * The Network's SEO output comes from the site's own values. A site that sets none gets neutral output.
 *
 * Runs the real SEO handler over the stand-ins in tests/support/site-value-stand-ins.php.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require __DIR__ . '/support/site-value-stand-ins.php';

$plugin_inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $plugin_inc . 'network-identity.php';
require_once $plugin_inc . 'site-values.php';
require_once $plugin_inc . 'seo-handler.php';

function site_values_seo_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "SEO site values test failed: {$message}\n" );
		exit( 1 );
	}
}

function site_values_seo_request( string $uri ): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = $uri;
}

function site_values_seo_redirect_of( string $uri ): ?StandInRedirect {
	site_values_seo_request( $uri );
	try {
		iarf_site_redirect_legacy_public_pages();
	} catch ( StandInRedirect $redirect ) {
		return $redirect;
	}
	return null;
}

function site_values_seo_document( string $uri ): array {
	site_values_seo_request( $uri );
	return iarf_site_filter_seo_document(
		array(
			'title'          => 'Page',
			'document_title' => 'Page – Example Network',
			'description'    => 'Page description',
			'canonical'      => 'https://example.org/page/',
			'robots'         => array(
				'noindex'  => false,
				'nofollow' => false,
			),
		)
	);
}

$GLOBALS['stand_in']['pages'] = array(
	'donate'  => 101,
	'newsletter' => 102,
);
$course                       = (object) array(
	'title'       => 'Course title',
	'description' => '',
);

// A site that sets no values: no redirects, no exclusions, no overrides, and WordPress's own robots text.
site_values_seo_assert( null === site_values_seo_redirect_of( '/donate/' ), 'a site without values must not redirect /donate/' );
site_values_seo_assert(
	array( 'post__not_in' => array( 7 ) ) === iarf_site_filter_page_sitemap_query_args( array( 'post__not_in' => array( 7 ) ), 'page' ),
	'a site without values must leave the page sitemap query unchanged'
);
site_values_seo_assert( false === site_values_seo_document( '/donate/' )['robots']['noindex'], 'a site without values must not noindex /donate/' );
site_values_seo_assert( 'Page' === site_values_seo_document( '/newsletter/' )['title'], 'a site without values must keep the page title' );
site_values_seo_assert(
	"WordPress text\n" === iarf_site_filter_robots_txt( "WordPress text\n", true ),
	'a site without values must keep WordPress robots text'
);
site_values_seo_assert(
	'Explore “Course title”, a learning opportunity from the Example Network.' === iarf_lms_seo_description( $course, 170 ),
	'a site without values must name its own network in the course description'
);

// A site that sets its values through the filters.
add_filter(
	'iarf_network_legacy_redirects',
	static fn() => array(
		'reason' => 'Example reason',
		'paths'  => array( 'donate' => '/support-us/' ),
	)
);
add_filter( 'iarf_network_nonindexable_paths', static fn() => array( 'donate' ) );
add_filter(
	'iarf_network_seo_title_overrides',
	static fn() => array(
		'newsletter' => array(
			'title'       => 'Example Newsletter',
			'description' => 'News from the example.',
		),
	)
);
add_filter( 'iarf_network_robots_text', static fn( $text, bool $public ) => "User-agent: *\nDisallow:\n", 10, 2 );
add_filter( 'iarf_network_organisation_name', static fn() => 'Example Association' );

$redirect = site_values_seo_redirect_of( '/donate/' );
site_values_seo_assert( null !== $redirect, 'a site value must redirect /donate/' );
site_values_seo_assert( 'https://example.org/support-us/' === $redirect->location, 'the redirect must go to the path the site set' );
site_values_seo_assert( 301 === $redirect->status && 'Example reason' === $redirect->reason, 'the redirect must be permanent and carry the site reason' );

site_values_seo_assert(
	array( 'post__not_in' => array( 7, 101 ) ) === iarf_site_filter_page_sitemap_query_args( array( 'post__not_in' => array( 7 ) ), 'page' ),
	'the page sitemap must leave out the pages the site lists'
);
site_values_seo_assert( true === site_values_seo_document( '/donate/' )['robots']['noindex'], 'a listed page must be noindex' );

$newsletter = site_values_seo_document( '/newsletter/' );
site_values_seo_assert( 'Example Newsletter' === $newsletter['title'], 'the site title override must apply' );
site_values_seo_assert( 'Example Newsletter – Example Network' === $newsletter['document_title'], 'the document title must follow the override' );
site_values_seo_assert( 'News from the example.' === $newsletter['description'], 'the site description override must apply' );

site_values_seo_assert(
	"User-agent: *\nDisallow:\n" === iarf_site_filter_robots_txt( "WordPress text\n", true ),
	'the site robots text must replace WordPress text'
);
site_values_seo_assert(
	'Explore “Course title”, a learning opportunity from the Example Association.' === iarf_lms_seo_description( $course, 170 ),
	'the course description must name the organisation the site sets'
);

echo "SEO site values test passed\n";
