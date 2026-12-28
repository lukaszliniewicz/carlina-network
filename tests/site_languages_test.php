<?php
/**
 * The site's languages with no filter set: its own language alone, with no address prefixes and no account locales.
 * A filter sets more, and every value a filter returns is sanitised. The sign-up route's language enum is read from the
 * real member controller.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['site_languages'] = [
	'options' => [],
	'filters' => [],
	'locale'  => 'en_US',
	'routes'  => [],
];

function get_option( $name, $default = false ) {
	return $GLOBALS['site_languages']['options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['site_languages']['options'][ $name ] = $value;
	return true;
}
function get_locale() {
	return $GLOBALS['site_languages']['locale'];
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['site_languages']['filters'][ $hook ] = $callback;
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['site_languages']['filters'][ $hook ] ?? null;
	return null === $callback ? $value : $callback( $value, ...$args );
}
function register_rest_route( $namespace, $route, $args = [], $override = false ) {
	$GLOBALS['site_languages']['routes'][ $namespace . $route ] = $args;
	return true;
}
function __( $text, $domain = 'default' ) {
	return $text;
}

function site_languages_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Site languages test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-languages.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';

/** Sets what the next call sees: the site's locale and a filter's value (or none). */
function site_languages_reset( string $locale, ?callable $filter = null, string $hook = '' ): void {
	$GLOBALS['site_languages']['locale']  = $locale;
	$GLOBALS['site_languages']['options'] = [ 'WPLANG' => $locale ];
	$GLOBALS['site_languages']['filters'] = [];
	if ( null !== $filter && '' !== $hook ) {
		add_filter( $hook, $filter );
	}
}

// A site with no filter answers with its own language alone.
site_languages_reset( 'fr_FR' );
site_languages_assert( [ 'fr' ] === iarf_network_interface_languages(), 'a site with no filter offers its own language alone' );
site_languages_assert( [] === iarf_network_prefix_languages(), 'a site with no filter has no address prefixes' );
site_languages_assert( 'fr' === iarf_network_source_language(), 'a site with no filter writes its content in its own language' );
site_languages_assert( [] === iarf_network_account_locales(), 'a site with no filter takes the installed locale of each language' );
site_languages_assert( '(?!)' === iarf_network_prefix_language_pattern(), 'a site with no prefixes matches no prefix' );
site_languages_assert(
	[ [ 'value' => 'fr', 'label' => 'Français' ] ] === iarf_network_interface_language_options(),
	'a site names its own language in that language'
);

// The site's own setting names its language, also while the request or a mail runs in another one.
site_languages_reset( 'en_GB' );
site_languages_assert( 'en' === iarf_network_site_language(), 'a site set to en_GB has the code en' );
site_languages_reset( 'en_US' );
$GLOBALS['site_languages']['options'] = [];
$GLOBALS['site_languages']['locale']  = 'pl_PL';
site_languages_assert( [ 'en' ] === iarf_network_interface_languages(), 'an empty setting means English, also while a Polish mail is written' );
$GLOBALS['site_languages']['options']['WPLANG'] = 'de_DE';
site_languages_assert( 'de' === iarf_network_site_language(), 'the site setting names the language' );
site_languages_assert( [ 'de' ] === iarf_network_interface_languages(), 'the site setting names the interface language' );

// The sign-up route's language enum is the list of the interface languages, from the real controller.
site_languages_reset( 'en_US' );
$controller = ( new ReflectionClass( 'IARF_Member_Controller' ) )->newInstanceWithoutConstructor();
$controller->register_routes();
$register = [];
foreach ( $GLOBALS['site_languages']['routes'] as $route => $args ) {
	if ( str_ends_with( (string) $route, '/register' ) ) {
		$register = $args;
	}
}
site_languages_assert( [ 'en' ] === ( $register['args']['language']['enum'] ?? null ), 'the sign-up route offers the site language alone' );

// Filters: codes are sanitised, duplicates dropped, and the source language is always offered.
site_languages_reset( 'en_US', static fn( $value ) => [ 'de', 'DE-de', 'fr-FR', '../x', 'ß', 'toolongcodeeeeee', 42, 'de' ], 'iarf_network_interface_languages' );
site_languages_assert( [ 'en', 'de', 'fr' ] === iarf_network_interface_languages(), 'a filter adds the valid codes, and the source language stays on the list' );

site_languages_reset( 'en_US', static fn( $value ) => [ 'en', 'de', 'fr' ], 'iarf_network_prefix_languages' );
site_languages_assert( [ 'de', 'fr' ] === iarf_network_prefix_languages(), 'the source language is never a prefix' );
site_languages_assert( 'de|fr' === iarf_network_prefix_language_pattern(), 'the prefixes form the pattern in their order' );

site_languages_reset( 'en_US', static fn( $value ) => 'pl-PL', 'iarf_network_source_language' );
site_languages_assert( 'pl' === iarf_network_source_language(), 'a source language is read as its primary code' );

site_languages_reset( 'en_US', static fn( $value ) => '', 'iarf_network_source_language' );
site_languages_assert( 'en' === iarf_network_source_language(), 'an empty source language keeps the default' );

site_languages_reset( 'en_US', static fn( $value ) => [ 'de' => 'de_DE', 'xx yy' => 'bad', 'fr' => 'fr_FR; DROP', 'hu' => 7 ], 'iarf_network_account_locales' );
site_languages_assert( [ 'de' => 'de_DE' ] === iarf_network_account_locales(), 'an account locale must be a code and a locale name' );

site_languages_reset( 'en_US', static fn( $value ) => [ 'de' => 'de_DE_formal' ], 'iarf_network_account_locales' );
site_languages_assert( [ 'de' => 'de_DE_formal' ] === iarf_network_account_locales(), 'a filter names the account locale of a language' );

site_languages_reset( 'en_US' );
echo "Site languages test passed.\n";
