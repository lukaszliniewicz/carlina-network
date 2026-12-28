<?php
/**
 * Behaviour test: the web app's scope, addresses and icons, and the statement that tells the worker where the site's
 * root and the built files are, for a site at the root of its domain, a site in a subdirectory and a moved wp-content.
 * A root site with the plugin in its default place gets the built values back, and no statement for the worker.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/' );

$GLOBALS['web_app_paths'] = array(
	'home'    => 'https://example.test',
	'plugins' => 'https://example.test/wp-content/plugins/',
);

function home_url( $path = '', $scheme = null ) {
	$base = $GLOBALS['web_app_paths']['home'];
	if ( '' === $path || '/' === $path ) {
		return $base . '/';
	}
	return $base . ( str_starts_with( $path, '/' ) ? '' : '/' ) . $path;
}
function plugins_url( $path = '', $plugin = '' ) {
	return $GLOBALS['web_app_paths']['plugins'] . 'iarf-network/' . ltrim( (string) $path, '/' );
}
function get_option( $name, $default = false ) { return $GLOBALS['web_app_paths']['options'][ $name ] ?? $default; }
function get_bloginfo( $show = '' ) { return 'name' === $show ? 'Readers' : ''; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function add_rewrite_rule( ...$args ) { return true; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function wp_specialchars_decode( $text, $quotes = 3 ) { return htmlspecialchars_decode( (string) $text, $quotes ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/network-identity.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';

// The manifest as the frontend build writes it (frontend/vite.config.js), before PHP names the site.
$built = (string) json_encode(
	array(
		'name'             => 'Network',
		'short_name'       => 'Network',
		'id'               => '/network/',
		'theme_color'      => '#1F2937',
		'background_color' => '#ffffff',
		'display'          => 'standalone',
		'scope'            => '/',
		'start_url'        => '/network/',
		'icons'            => array(
			array( 'src' => '/wp-content/plugins/iarf-network/frontend/dist/pwa-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => '/wp-content/plugins/iarf-network/frontend/dist/pwa-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
		),
	)
);

$failures = array();
$expect   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

/** Sets where the site and its plugin are, and returns what the web app and the worker are told. */
$arrange = static function ( string $home, string $plugins ) use ( $built ): array {
	$GLOBALS['web_app_paths']['home']    = $home;
	$GLOBALS['web_app_paths']['plugins'] = $plugins;
	$site                                = iarf_network_site_path_prefix();
	$dist                                = function_exists( 'iarf_network_web_app_dist_path' ) ? iarf_network_web_app_dist_path() : '';
	$manifest                            = json_decode( iarf_network_web_app_manifest( $built, $site, '' === $dist ? null : $dist ), true );
	$worker                              = function_exists( 'iarf_network_worker_config_script' ) ? iarf_network_worker_config_script( $site, $dist ) : '(not defined)';
	return array(
		'site'     => $site,
		'dist'     => $dist,
		'manifest' => is_array( $manifest ) ? $manifest : array(),
		'worker'   => $worker,
	);
};

// A site at the root of its domain, with the plugin in its default place: the built values.
$root = $arrange( 'https://example.test', 'https://example.test/wp-content/plugins/' );
$expect( '/' === $root['site'], 'a root site has / as its root path' );
$expect( '/' === ( $root['manifest']['scope'] ?? null ), 'a root site keeps / as the manifest scope' );
$expect( '/network/' === ( $root['manifest']['id'] ?? null ) && '/network/' === ( $root['manifest']['start_url'] ?? null ), 'a root site keeps /network/ as the manifest id and start address' );
$expect( '/wp-content/plugins/iarf-network/frontend/dist/pwa-192.png' === ( $root['manifest']['icons'][0]['src'] ?? null ), 'a root site keeps the built icon addresses' );
$expect( '' === $root['worker'], 'a root site needs no statement for the worker' );

// wp-content moved to another folder on a root site: the worker and the icons follow the files, the scope stays at /.
$moved = $arrange( 'https://example.test', 'https://example.test/content/plugins/' );
$expect( '/content/plugins/iarf-network/frontend/dist/' === $moved['dist'], 'a moved wp-content gives the plugin files their own path' );
$expect( '/content/plugins/iarf-network/frontend/dist/pwa-192.png' === ( $moved['manifest']['icons'][0]['src'] ?? null ), 'a moved wp-content gives the manifest icons their own path' );
$expect( '/' === ( $moved['manifest']['scope'] ?? null ), 'a moved wp-content keeps / as the scope of a root site' );
$expect( 'self.IARF_WORKER_CONFIG = {"siteBase":"/","distBase":"/content/plugins/iarf-network/frontend/dist/"};' . "\n" === $moved['worker'], 'a moved wp-content tells the worker where its files are' );

// A site in /blog: its own root, folder, scope, start address and icons.
$blog = $arrange( 'https://example.test/blog', 'https://example.test/blog/wp-content/plugins/' );
$expect( '/blog/' === $blog['site'], 'a site in /blog has /blog/ as its root path' );
$expect( '/blog/' === ( $blog['manifest']['scope'] ?? null ), 'a site in /blog scopes its manifest to /blog/' );
$expect( '/blog/network/' === ( $blog['manifest']['id'] ?? null ) && '/blog/network/' === ( $blog['manifest']['start_url'] ?? null ), 'a site in /blog starts its app at /blog/network/' );
$expect( '/blog/wp-content/plugins/iarf-network/frontend/dist/pwa-192.png' === ( $blog['manifest']['icons'][0]['src'] ?? null ), 'a site in /blog gives the icons its own path' );
$expect( '/blog/wp-content/plugins/iarf-network/frontend/dist/pwa-512.png' === ( $blog['manifest']['icons'][1]['src'] ?? null ), 'a site in /blog gives every icon its own path' );
$expect( '#1F2937' === ( $blog['manifest']['theme_color'] ?? null ), 'a site that sets no colour gets the neutral one the build writes' );
$expect( 'self.IARF_WORKER_CONFIG = {"siteBase":"/blog/","distBase":"/blog/wp-content/plugins/iarf-network/frontend/dist/"};' . "\n" === $blog['worker'], 'a site in /blog tells the worker its root and its files' );

// A site that names its own app icon and badge: the manifest and the worker both take them from the identity.
$GLOBALS['web_app_paths']['options'] = array(
	'iarf_network_identity' => array(
		'icon_192' => '/wp-content/mu-plugins/iarf-network-site/pwa-192.png',
		'badge'    => '/wp-content/mu-plugins/iarf-network-site/badge.png',
	),
);
$named = $arrange( 'https://example.test', 'https://example.test/wp-content/plugins/' );
$expect( '/wp-content/mu-plugins/iarf-network-site/pwa-192.png' === ( $named['manifest']['icons'][0]['src'] ?? null ), 'a site that names its own app icon gives the manifest that address' );
$expect( 'self.IARF_WORKER_CONFIG = {"siteBase":"/","distBase":"/wp-content/plugins/iarf-network/frontend/dist/","appIcon":"/wp-content/mu-plugins/iarf-network-site/pwa-192.png","appBadge":"/wp-content/mu-plugins/iarf-network-site/badge.png"};' . "\n" === $named['worker'], 'a site that names its own app icon and badge tells the worker both' );
$GLOBALS['web_app_paths']['options'] = array();

// The response carries the same body as the function, with the scope it was given.
if ( function_exists( 'iarf_network_web_app_dist_path' ) ) {
	$GLOBALS['web_app_paths']['home']    = 'https://example.test/blog';
	$GLOBALS['web_app_paths']['plugins'] = 'https://example.test/blog/wp-content/plugins/';
	$response                            = iarf_network_web_app_manifest_response( $built, '', '/blog/', iarf_network_web_app_dist_path() );
	$response_manifest                   = json_decode( $response['body'], true );
	$expect( is_array( $response_manifest ) && '/blog/' === ( $response_manifest['scope'] ?? null ), 'the manifest response carries the scope of the site it serves' );
}

if ( $failures ) {
	fwrite( STDERR, "Web app paths test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Web app paths test passed.\n";
