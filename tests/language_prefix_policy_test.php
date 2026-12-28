<?php
/**
 * Which languages may be a public address prefix, and what the vendored contract and the rewrite rules do with them.
 *
 * The configured prefix languages come from the site's filter, and the source language from its own setting. A
 * language outside the contract's own table must be served as a prefix, its pages must name the site's source
 * language in their alternates, and a site without prefixes must register no prefixed rules.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['prefix_policy'] = [
	'options'   => [],
	'filters'   => [],
	'locale'    => 'en_US',
	'rewrites'  => [],
	'registry'  => [ 'en' ],
];

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['prefix_policy']['filters'][ $hook ] = $callback;
	return true;
}
function add_action( ...$args ) {
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['prefix_policy']['filters'][ $hook ] ?? null;
	return null === $callback ? $value : $callback( $value, ...$args );
}
function get_option( $name, $default = false ) {
	if ( 'WPLANG' === $name && ! isset( $GLOBALS['prefix_policy']['options']['WPLANG'] ) ) return $GLOBALS['prefix_policy']['locale'];
	return $GLOBALS['prefix_policy']['options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['prefix_policy']['options'][ $name ] = $value;
	return true;
}
function get_locale() {
	return $GLOBALS['prefix_policy']['locale'];
}
function home_url( $path = '' ) {
	return 'https://example.org' . $path;
}
function trailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' ) . '/';
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
function add_rewrite_rule( $regex, $query, $after = 'bottom' ) {
	$GLOBALS['prefix_policy']['rewrites'][] = $regex;
}
function is_rtl() {
	return false;
}

/** The registry's enabled languages, as the LMS language table answers them. */
class IARF_LMS_Localization_Service {
	public function get_languages( $enabled_only = false ) {
		return array_map( static fn( string $code ): array => [ 'language' => $code ], $GLOBALS['prefix_policy']['registry'] );
	}
	public static function normalize_language( $language ) {
		return strtolower( trim( (string) $language ) );
	}
}

function prefix_policy_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Language prefix policy test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Sets the stored settings and filters for the next checks, and forgets the launch sets memoised before. */
function prefix_policy_reset( string $locale, array $options, array $filters = [] ): void {
	$GLOBALS['prefix_policy']['locale']  = $locale;
	$GLOBALS['prefix_policy']['options'] = $options;
	$GLOBALS['prefix_policy']['filters'] = [];
	foreach ( $filters as $hook => $value ) {
		add_filter( $hook, static fn( $current ) => $value );
	}
	unset( $GLOBALS['iarf_network_declared_content_languages_cache'], $GLOBALS['iarf_network_public_content_languages_cache'] );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/equivalents-v1/class-public-equivalents-v1.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-languages.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/rewrites.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-equivalents.php';

// A site that lists French among its prefixes, as a site set up for French would, gets French addresses.
prefix_policy_reset(
	'en_US',
	[ 'iarf_network_public_content_languages' => [ 'de', 'fr', 'pl' ] ],
	[ 'iarf_network_prefix_languages' => [ 'de', 'fr', 'pl' ] ]
);
$GLOBALS['prefix_policy']['registry'] = [ 'en', 'de', 'fr', 'pl' ];
prefix_policy_assert( iarf_network_equivalents_helper_ready(), 'the contract serves a site with prefixes' );
prefix_policy_assert( [ 'de', 'fr', 'pl' ] === iarf_network_public_content_languages(), 'French is served as a prefix when the site lists it and the registry enables it' );
prefix_policy_assert( 'de|fr|pl' === iarf_network_prefix_language_pattern(), 'the address pattern names the configured prefixes' );
prefix_policy_assert( [ 'fr' ] === IARF_Public_Equivalents_V1::normalize_launch_set( [ 'fr', 'xx' ] ), 'the vendored contract takes the configured prefixes too' );
prefix_policy_assert( '6:de,fr,pl' === iarf_network_rewrite_rules_signature(), 'a changed list of prefixes changes the rules version, so the rules are flushed once' );

// The source language is never a prefix, and the alternates name the site's source language.
prefix_policy_reset( 'en_US', [], [ 'iarf_network_prefix_languages' => [ 'en', 'de' ] ] );
prefix_policy_assert( [ 'de' ] === iarf_network_prefix_languages(), 'the source language is never a prefix' );

prefix_policy_reset( 'fr_FR', [], [ 'iarf_network_prefix_languages' => [ 'de' ] ] );
$GLOBALS['prefix_policy']['registry'] = [ 'fr', 'de' ];
// The gate declares the contract's profile for the request; every use of the contract in the Network sits behind it.
prefix_policy_assert( iarf_network_equivalents_helper_ready(), 'the gate declares the profile' );
$alternates = IARF_Public_Equivalents_V1::alternates(
	iarf_network_source_language(),
	'https://example.org/network/courses/sample/',
	[ 'de' => 'https://example.org/de/network/courses/sample/' ]
);
prefix_policy_assert( [ 'fr', 'de', 'x-default' ] === array_keys( $alternates ), 'the alternates of a French site name French as the source, not English' );
prefix_policy_assert( 'fr-FR' === IARF_Public_Equivalents_V1::language_meta( 'fr' )['html_lang'], 'the site\'s own language is tagged with its region' );

// A language a site offers in its interface may be a prefix; the public option still chooses which are public.
prefix_policy_reset( 'en_US', [], [ 'iarf_network_interface_languages' => [ 'en', 'fr' ] ] );
prefix_policy_assert( [ 'fr' ] === iarf_network_prefix_languages(), 'an interface language other than the source may be a prefix' );

// A site with no prefixes has no equivalents: the contract refuses an empty profile, so no prefixed rule is registered.
prefix_policy_reset( 'en_US', [] );
$GLOBALS['prefix_policy']['registry'] = [ 'en' ];
prefix_policy_assert( ! iarf_network_equivalents_helper_ready(), 'a site without prefixes switches the equivalents off' );
prefix_policy_assert( '(?!)' === iarf_network_prefix_language_pattern(), 'an empty prefix list matches no prefix' );
$GLOBALS['prefix_policy']['rewrites'] = [];
iarf_network_register_rewrite_rules();
prefix_policy_assert( 4 === count( $GLOBALS['prefix_policy']['rewrites'] ), 'only the Network\'s own rules are registered on a site without prefixes' );

// A site that names six prefixes through the filter keeps their nine rules, pattern and signature.
prefix_policy_reset( 'en_GB', [], [ 'iarf_network_prefix_languages' => [ 'de', 'hi', 'hu', 'ja', 'nl', 'pl' ] ] );
$GLOBALS['prefix_policy']['registry'] = [ 'en', 'de', 'hi', 'hu', 'ja', 'nl', 'pl' ];
$GLOBALS['prefix_policy']['rewrites'] = [];
iarf_network_register_rewrite_rules();
prefix_policy_assert( 9 === count( $GLOBALS['prefix_policy']['rewrites'] ), 'a site with six prefixes registers its nine rules' );
prefix_policy_assert( 'de|hi|hu|ja|nl|pl' === iarf_network_prefix_language_pattern(), 'a site with six prefixes matches exactly those six' );
prefix_policy_assert( '6:de,hi,hu,ja,nl,pl' === iarf_network_rewrite_rules_signature(), 'the stored rules signature names the rules version and the prefixes' );

// The calendar's prefixed routes read the same prefixes: the six give the rule its text.
prefix_policy_reset( 'en_GB', [], [ 'iarf_network_prefix_languages' => [ 'de', 'hi', 'hu', 'ja', 'nl', 'pl' ] ] );
prefix_policy_assert( '^(de|hi|hu|ja|nl|pl)/calendar/event/([^/]+)/?$' === iarf_cal_prefixed_event_rule( 'calendar', 'event' ), 'the calendar rule names the six prefixes' );
// French is this site's source, so its own addresses stay bare; English is a prefix here.
prefix_policy_reset( 'fr_FR', [], [ 'iarf_network_prefix_languages' => [ 'de', 'en' ] ] );
$french_rule = iarf_cal_prefixed_event_rule( 'calendar', 'event' );
prefix_policy_assert( '^(de|en)/calendar/event/([^/]+)/?$' === $french_rule, 'the calendar rule names the site\'s own prefixes' );
prefix_policy_assert( 1 === preg_match( '#' . $french_rule . '#', 'en/calendar/event/open-day/' ), 'an English address matches the calendar route' );
prefix_policy_assert( 0 === preg_match( '#' . $french_rule . '#', 'fr/calendar/event/open-day/' ), 'the source language keeps its bare address, not a prefix' );
prefix_policy_assert( 0 === preg_match( '#' . $french_rule . '#', 'hi/calendar/event/open-day/' ), 'a prefix the site does not serve matches no calendar route' );
prefix_policy_reset( 'en_US', [] );
prefix_policy_assert( '(?!)' === iarf_cal_prefix_language_pattern(), 'a site without prefixes matches no calendar route' );

echo "Language prefix policy test passed.\n";
