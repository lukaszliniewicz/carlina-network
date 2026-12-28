<?php
/**
 * The manifest address, over the real identity functions and stand-ins for WordPress: a browser may keep the
 * manifest for an hour, and a browser that holds the current copy gets 304 with no body. The validator follows
 * the site's names.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );

$GLOBALS['options'] = array();
function get_option( string $name, $default = false ) {
	return $GLOBALS['options'][ $name ] ?? $default;
}
function apply_filters( string $hook, $value, ...$args ) {
	return $value;
}
function get_bloginfo( string $show = '' ): string {
	return 'Readers';
}
function home_url( string $path = '' ): string {
	return 'https://example.test' . $path;
}
function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}
function wp_json_encode( $value, int $flags = 0 ) {
	return json_encode( $value, $flags );
}
function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}
function wp_specialchars_decode( string $text, int $flags = ENT_QUOTES ): string {
	return htmlspecialchars_decode( $text, $flags );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/network-identity.php';

$built    = (string) json_encode(
	array(
		'name'       => 'Packaged',
		'short_name' => 'Packaged',
		'start_url'  => '/network/',
		'display'    => 'standalone',
		'icons'      => array(),
	)
);
$failures = array();
$check    = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$first = iarf_network_web_app_manifest_response( $built, '' );
$etag  = $first['headers']['ETag'] ?? '';
$check( 200 === $first['status'], 'a first request is answered with the manifest' );
$check( 'public, max-age=3600' === ( $first['headers']['Cache-Control'] ?? '' ), 'any cache may keep the manifest for an hour' );
$check( 1 === preg_match( '/^"[0-9a-f]{32}"$/', $etag ), 'the validator is a strong ETag of the body' );
$check( str_contains( $first['body'], '"name":"Readers"' ), 'the site name replaces the packaged name' );
$check( ! str_contains( implode( ' ', $first['headers'] ), 'no-store' ), 'the manifest is not sent as no-store' );

$again = iarf_network_web_app_manifest_response( $built, $etag );
$check( 304 === $again['status'], 'a browser that holds the current copy is answered 304' );
$check( '' === $again['body'], 'a 304 carries no body' );
$check( $etag === ( $again['headers']['ETag'] ?? '' ), 'a 304 repeats the validator' );

$weak = iarf_network_web_app_manifest_response( $built, 'W/' . $etag );
$check( 304 === $weak['status'], 'a weak form of the current validator is accepted' );

$listed = iarf_network_web_app_manifest_response( $built, '"old", ' . $etag );
$check( 304 === $listed['status'], 'the current validator is found in a list of validators' );

$stale = iarf_network_web_app_manifest_response( $built, '"0123456789abcdef0123456789abcdef"' );
$check( 200 === $stale['status'], 'another validator gets the manifest again' );

$GLOBALS['options']['iarf_network_identity'] = array( 'name' => 'Harbour' );
$renamed = iarf_network_web_app_manifest_response( $built, $etag );
$check( 200 === $renamed['status'], 'a renamed network makes the old validator stale' );
$check( $renamed['headers']['ETag'] !== $etag, 'a renamed network has a new validator' );
$check( str_contains( $renamed['body'], '"name":"Harbour"' ), 'the renamed network is in the manifest' );

if ( $failures ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}
echo "web app manifest cache: ok\n";
