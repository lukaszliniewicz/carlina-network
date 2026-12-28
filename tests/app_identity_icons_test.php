<?php
/**
 * Behaviour test: the installed app's colour and icons, as the manifest, the page head and push messages give them.
 * A value stored in the identity comes first, then the site's own icon, then the neutral mark the build ships. A
 * value that is not a hex colour or an address is ignored, and a filter on the identity can supply the values.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t'] = array(
	'option'    => null,
	'filters'   => array(),
	'site_icon' => array(),
);

function get_option( string $name, mixed $fallback = false ): mixed {
	return $GLOBALS['t']['option'] ?? $fallback;
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['t']['filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function get_site_icon_url( int $size = 512 ): string {
	return $GLOBALS['t']['site_icon'][ $size ] ?? '';
}
function home_url( string $path = '' ): string {
	return 'https://example.test' . ( '' === $path || '/' === $path ? '/' : $path );
}
function plugins_url( string $path = '', string $plugin = '' ): string {
	return 'https://example.test/wp-content/plugins/iarf-network/' . ltrim( $path, '/' );
}
function get_bloginfo( string $show = '' ): string {
	return 'name' === $show ? 'Example Site' : '';
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}
function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}
function wp_strip_all_tags( string $text ): string {
	return trim( strip_tags( $text ) );
}
function wp_specialchars_decode( string $text, int $quotes ): string {
	return htmlspecialchars_decode( $text, $quotes );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/network-identity.php';

$failures = array();
$expect   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$dist      = '/wp-content/plugins/iarf-network/frontend/dist/';
$site_192 = 'https://example.test/uploads/site-192.png';
$site_512 = 'https://example.test/uploads/site-512.png';

// Nothing stored and no site icon: the neutral mark, with its maskable version and its badge.
$app = iarf_network_app_identity();
$expect( '#1F2937' === $app['theme_color'], 'a site that stores no colour gets the neutral colour' );
$expect( $dist . 'pwa-192.png' === $app['any'][192] && $dist . 'pwa-512.png' === $app['any'][512], 'a site that stores nothing gets the neutral app icons' );
$expect( $dist . 'pwa-maskable-192.png' === $app['maskable'][192] && $dist . 'pwa-maskable-512.png' === $app['maskable'][512], 'a site that stores nothing gets the neutral maskable icons' );
$expect( $dist . 'badge.png' === $app['badge'], 'a site that stores nothing gets the neutral badge' );

// A site icon and nothing stored: the site icon is the app icon, and the badge stays neutral because a site icon is not monochrome.
$GLOBALS['t']['site_icon'] = array( 192 => $site_192, 512 => $site_512 );
$app                       = iarf_network_app_identity();
$expect( $site_192 === $app['any'][192] && $site_512 === $app['any'][512], 'the site icon is the app icon when the site stores none' );
$expect( $site_192 === $app['maskable'][192] && $site_512 === $app['maskable'][512], 'the site icon is also the maskable icon when the site stores none' );
$expect( $dist . 'badge.png' === $app['badge'], 'the badge does not fall back to the site icon' );

// Stored values win over the site icon; a maskable icon with no value of its own uses the app icon.
$GLOBALS['t']['option'] = array(
	'theme_color'   => '#0A7C86',
	'icon_192'      => '/apps/icon-192.png',
	'icon_512'      => 'https://example.test/apps/icon-512.png',
	'maskable_192'  => '/apps/mask-192.png',
	'badge'         => '/apps/badge.png',
);
$app                    = iarf_network_app_identity();
$expect( '#0A7C86' === $app['theme_color'], 'a stored hex colour is used' );
$expect( '/apps/icon-192.png' === $app['any'][192] && 'https://example.test/apps/icon-512.png' === $app['any'][512], 'stored app icons win over the site icon' );
$expect( '/apps/mask-192.png' === $app['maskable'][192], 'a stored maskable icon is used' );
$expect( 'https://example.test/apps/icon-512.png' === $app['maskable'][512], 'a maskable icon with no value of its own uses the stored app icon' );
$expect( '/apps/badge.png' === $app['badge'], 'a stored badge is used' );

// Values that are not usable are ignored, one at a time, and the next step of the chain applies.
foreach ( array( 'teal', '#12345', '#GGGGGG', ' #0A7C86', '#0A7C86 ' ) as $colour ) {
	$GLOBALS['t']['option'] = array( 'theme_color' => $colour );
	$expect( '#1F2937' === iarf_network_app_identity()['theme_color'], "the colour '{$colour}' is not a hex colour and is ignored" );
}
$GLOBALS['t']['option'] = array(
	'icon_192'     => '//cdn.example.test/icon-192.png',
	'icon_512'     => 'javascript:alert(1)',
	'maskable_192' => 'https://',
	'badge'        => 42,
);
$app = iarf_network_app_identity();
$expect( $site_192 === $app['any'][192] && $site_512 === $app['any'][512], 'addresses that are not paths or http(s) addresses are ignored' );
$expect( $site_192 === $app['maskable'][192], 'an empty maskable address falls through to the next step' );
$expect( $dist . 'badge.png' === $app['badge'], 'a badge that is not an address is ignored' );

// A filter on the identity supplies the values, as the site's own settings file does.
$GLOBALS['t']['option']  = null;
$GLOBALS['t']['filters'] = array(
	'iarf_network_identity' => array( static fn( array $stored ): array => $stored + array( 'theme_color' => '#0A7C86', 'icon_192' => '/apps/filtered-192.png' ) ),
);
$app = iarf_network_app_identity();
$expect( '#0A7C86' === $app['theme_color'] && '/apps/filtered-192.png' === $app['any'][192], 'a filter on the identity can supply the colour and icons' );
$GLOBALS['t']['filters'] = array();

// The names come from the same stored values and do not carry the icon keys.
$GLOBALS['t']['option'] = array( 'name' => 'Example Network', 'theme_color' => '#0A7C86', 'icon_192' => '/apps/icon-192.png' );
$expect( array( 'name', 'short_name', 'site_label', 'description' ) === array_keys( iarf_network_identity() ), 'the names keep the same four keys' );
$expect( 'Example Network' === iarf_network_name(), 'the name is still read from the same setting' );

// The manifest takes the colour and the icons, and keeps its names and addresses.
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
			array( 'src' => $dist . 'pwa-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => $dist . 'pwa-maskable-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable' ),
			array( 'src' => $dist . 'pwa-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
			array( 'src' => $dist . 'pwa-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' ),
		),
	)
);
$GLOBALS['t']['option'] = array( 'name' => 'Example Network', 'theme_color' => '#0A7C86', 'icon_192' => '/apps/icon-192.png', 'icon_512' => '/apps/icon-512.png' );
$manifest               = json_decode( iarf_network_web_app_manifest( $built, '/', $dist ), true );
$expect( is_array( $manifest ), 'the manifest is still valid JSON' );
$expect( '#0A7C86' === ( $manifest['theme_color'] ?? null ), 'the manifest carries the stored colour' );
$expect( '/apps/icon-192.png' === ( $manifest['icons'][0]['src'] ?? null ), 'the any icon of 192 is the stored one' );
$expect( '/apps/icon-192.png' === ( $manifest['icons'][1]['src'] ?? null ), 'the maskable icon of 192 uses the stored app icon when it has none' );
$expect( '/apps/icon-512.png' === ( $manifest['icons'][2]['src'] ?? null ), 'the any icon of 512 is the stored one' );
$expect( '/apps/icon-512.png' === ( $manifest['icons'][3]['src'] ?? null ), 'the maskable icon of 512 uses the stored app icon when it has none' );
$expect( 'Example Network' === ( $manifest['name'] ?? null ) && '/network/' === ( $manifest['id'] ?? null ) && '/' === ( $manifest['scope'] ?? null ) && '/network/' === ( $manifest['start_url'] ?? null ), 'the manifest keeps its names and addresses' );

// A moved plugin folder moves the neutral fallbacks with it.
$GLOBALS['t']['option']    = null;
$GLOBALS['t']['site_icon'] = array();
$moved_dist                = '/content/plugins/iarf-network/frontend/dist/';
$moved                  = iarf_network_app_identity( $moved_dist );
$expect( $moved_dist . 'pwa-maskable-192.png' === $moved['maskable'][192] && $moved_dist . 'badge.png' === $moved['badge'], 'the neutral fallbacks follow a moved plugin folder' );

if ( $failures ) {
	fwrite( STDERR, "App identity icons test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "App identity icons test passed.\n";
