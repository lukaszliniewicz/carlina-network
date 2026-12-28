<?php
/**
 * The catalogue header's default title and the language its stored text is tagged with come from the site's languages.
 *
 * A site with no filter shows its own name as the default title, and tags the stored text with its source language. A
 * filter names another default title; an empty answer keeps the site's name.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['header_languages'] = [
	'options' => [],
	'filters' => [],
	'locale'  => 'en_GB',
	'name'    => 'Example Network',
];

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['header_languages']['filters'][ $hook ] = $callback;
	return true;
}
function add_action( ...$args ) {
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['header_languages']['filters'][ $hook ] ?? null;
	return null === $callback ? $value : $callback( $value, ...$args );
}
function get_option( $name, $default = false ) {
	if ( 'WPLANG' === $name && ! isset( $GLOBALS['header_languages']['options']['WPLANG'] ) ) return $GLOBALS['header_languages']['locale'];
	return $GLOBALS['header_languages']['options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['header_languages']['options'][ $name ] = $value;
	return true;
}
function get_locale() {
	return $GLOBALS['header_languages']['locale'];
}
function get_bloginfo( $field = 'name' ) {
	return $GLOBALS['header_languages']['name'];
}
function __( $text, $domain = '' ) {
	return $text;
}

function header_languages_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Catalogue header languages test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-languages.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-catalogue-header-service.php';

$display = new ReflectionMethod( IARF_LMS_Catalogue_Header_Service::class, 'display_projection' );

// A site with no filter shows its own name, and tags its stored text with its own language, English here.
header_languages_assert( 'Example Network' === IARF_LMS_Catalogue_Header_Service::default_title(), 'a site with no filter shows its own name as the default title' );
$english = $display->invoke( null, 'Title', '<p>Text</p>' );
header_languages_assert( 'en' === $english['catalogue_title_language'] && 'en' === $english['intro_language'], 'an English site tags its stored text as English' );

// A site with no name falls back to the Network's default title.
$GLOBALS['header_languages']['name'] = '';
header_languages_assert( 'E-Learning Platform' === IARF_LMS_Catalogue_Header_Service::default_title(), 'a site with no name falls back to the Network default title' );
$GLOBALS['header_languages']['name'] = 'Example Network';

// A filter names the default title; an empty answer keeps the site's name.
add_filter( 'iarf_network_default_catalogue_title', static fn( $value ) => 'Example Courses' );
header_languages_assert( 'Example Courses' === IARF_LMS_Catalogue_Header_Service::default_title(), 'a filter names the default title' );
add_filter( 'iarf_network_default_catalogue_title', static fn( $value ) => '  ' );
header_languages_assert( 'Example Network' === IARF_LMS_Catalogue_Header_Service::default_title(), 'an empty filter answer keeps the site name' );
$GLOBALS['header_languages']['filters'] = [];

// A French site tags its stored text as French.
$GLOBALS['header_languages']['locale'] = 'fr_FR';
$GLOBALS['header_languages']['name']   = 'Réseau d\'exemple';
$french = $display->invoke( null, 'Titre', '<p>Texte</p>' );
header_languages_assert( 'fr' === $french['catalogue_title_language'] && 'fr' === $french['intro_language'], 'a French site tags its stored text as French' );

echo "Catalogue header languages test passed.\n";
