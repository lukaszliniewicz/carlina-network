<?php
/**
 * What the site calls its network: the stored names, the fallback to the
 * WordPress title, and the web app manifest built from them.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['test_option']  = null;
$GLOBALS['test_filter']  = null;
$GLOBALS['test_site']    = [ 'name' => 'Riverside &amp; Hill <em>Community</em>', 'description' => 'Neighbours &#039;online&#039;' ];
$GLOBALS['test_address'] = 'https://www.riverside.example/community';

function get_option( string $name, mixed $fallback = false ): mixed {
	return 'iarf_network_identity' === $name && null !== $GLOBALS['test_option'] ? $GLOBALS['test_option'] : $fallback;
}
function apply_filters( string $hook, mixed $value ): mixed {
	return 'iarf_network_identity' === $hook && $GLOBALS['test_filter'] ? ( $GLOBALS['test_filter'] )( $value ) : $value;
}
function get_bloginfo( string $field ): string { return $GLOBALS['test_site'][ $field ] ?? ''; }
function home_url(): string { return $GLOBALS['test_address']; }
function wp_parse_url( string $url, int $part ): mixed { return parse_url( $url, $part ); }
function wp_strip_all_tags( string $text ): string { return trim( strip_tags( $text ) ); }
function wp_specialchars_decode( string $text, int $quotes ): string { return htmlspecialchars_decode( $text, $quotes ); }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }

$failures = 0;
function check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/network-identity.php';

// Nothing stored: the WordPress title, in plain text, serves for every name.
$fallback = [
	'name'        => 'Riverside & Hill Community',
	'short_name'  => 'Riverside & Hill Community',
	'site_label'  => 'riverside.example',
	'description' => "Neighbours 'online'",
];
check( $fallback === iarf_network_identity(), 'a site that stores nothing uses its title, address and tagline' );
foreach ( [ 'text', [ 'name' => '  ', 'short_name' => [ 'no' ] ], 7 ] as $unusable ) {
	$GLOBALS['test_option'] = $unusable;
	check( $fallback === iarf_network_identity(), 'an unusable stored value falls back' );
}

// One stored name fills the short name too.
$GLOBALS['test_option'] = [ 'name' => " Riverside\nOnline " ];
check( 'Riverside Online' === iarf_network_name(), 'the stored name is one line of text' );
check( 'Riverside Online' === iarf_network_short_name(), 'the short name falls back to the stored name' );

// The names IARF stores give its site the wording it had when they were in the code.
$iarf                   = [
	'name'        => 'IARF Network',
	'short_name'  => 'IARF',
	'site_label'  => 'example.org',
	'description' => 'International Association for Religious Freedom Community',
];
$GLOBALS['test_option'] = $iarf;
check( $iarf === iarf_network_identity(), 'every stored name is used as it is' );

$built    = '{"name":"Network","short_name":"Network","start_url":"/network/","lang":"en","id":"/network/","icons":[{"src":"/wp-content/a.png"}]}';
$manifest = json_decode( iarf_network_web_app_manifest( $built ), true );
ksort( $manifest );
$expected = json_decode( $built, true );
$expected = array_merge( $expected, [ 'name' => 'IARF Network', 'short_name' => 'IARF', 'description' => $iarf['description'], 'theme_color' => '#1F2937' ] );
ksort( $expected );
check( $expected === $manifest, 'the manifest takes the stored names and keeps everything else' );

$GLOBALS['test_filter'] = static fn( array $stored ): array => [ 'name' => 'Filtered' ] + $stored;
check( 'Filtered' === iarf_network_name() && 'IARF' === iarf_network_short_name(), 'the filter can replace one name' );
$GLOBALS['test_filter'] = static fn(): string => 'broken';
check( $fallback === iarf_network_identity(), 'a filter that returns no array falls back' );

// Nothing anywhere.
$GLOBALS['test_filter']  = null;
$GLOBALS['test_option']  = null;
$GLOBALS['test_site']    = [];
$GLOBALS['test_address'] = '';
check( [ 'name' => 'Network', 'short_name' => 'Network', 'site_label' => 'Network', 'description' => '' ] === iarf_network_identity(), 'a site without a title is called Network' );
check( ! str_contains( iarf_network_web_app_manifest( $built ), 'description' ), 'an empty description is left out of the manifest' );
check( 'not json' === iarf_network_web_app_manifest( 'not json' ), 'an unreadable manifest is passed on as it is' );

if ( $failures ) {
	fwrite( STDERR, "Network identity test failed with {$failures} assertion(s).\n" );
	exit( 1 );
}
echo "Network identity test passed.\n";
