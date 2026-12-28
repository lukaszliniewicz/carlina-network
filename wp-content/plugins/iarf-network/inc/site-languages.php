<?php
/**
 * The languages of the site, answered in one place.
 *
 * Four answers, each one filter with a default:
 *  - `iarf_network_interface_languages`: the languages people may choose for the interface and their account (the
 *    sign-up choice, the account language and the mail language). Default: the site's own language alone.
 *  - `iarf_network_prefix_languages`: the languages that may be a public address prefix (`/de/network/courses/`).
 *    Default: the interface languages other than the source, so a language people may choose for the interface may
 *    also be a prefix. The option `iarf_network_public_content_languages` still chooses which of them are public.
 *  - `iarf_network_source_language`: the language the site's content is written in. Default: the site's own language.
 *  - `iarf_network_account_locales`: the WordPress locale a language's account and mail use, keyed by language.
 *    Default: none, so a language takes the installed locale of its language.
 *
 * Every default follows the site's own language. A site that serves more languages than its own sets them through
 * these filters, and every value a filter returns replaces the default.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each language's name in its own language, for the choices that name a language. A code outside this list is shown
 * as its code until the site's filter names it; the list covers the languages the LMS registry ships.
 *
 * @return array<string, string>
 */
function iarf_network_language_names(): array {
	return array(
		'en' => 'English',
		'de' => 'Deutsch',
		'hi' => 'हिन्दी',
		'hu' => 'Magyar',
		'ja' => '日本語',
		'nl' => 'Nederlands',
		'pl' => 'Polski',
		'fr' => 'Français',
		'es' => 'Español',
		'it' => 'Italiano',
		'pt' => 'Português',
		'uk' => 'Українська',
		'ar' => 'العربية',
	);
}

/**
 * The site's own locale, as its setting names it (`en_GB`). An empty setting means `en_US`, as in WordPress. It does not
 * ask get_locale(), which answers with the recipient's language while a mail is written.
 */
function iarf_network_site_locale(): string {
	$locale = (string) get_option( 'WPLANG', '' );
	if ( '' === $locale && defined( 'WPLANG' ) ) {
		$locale = (string) WPLANG;
	}
	return '' !== $locale ? $locale : 'en_US';
}

/**
 * The primary subtag of the site's own language, as a lowercase code: `en` for `en_GB`, `de` for `de_DE_formal`.
 *
 * @return string
 */
function iarf_network_site_language(): string {
	$code = strtolower( (string) preg_split( '/[-_]/', iarf_network_site_locale() )[0] );
	return 1 === preg_match( '/^[a-z]{2,8}$/', $code ) ? $code : 'en';
}

/**
 * Turns a filtered list of language tags into unique primary subtags, in their given order. Anything that is not a
 * language code is dropped, so a filter cannot add a path segment or a regular expression.
 *
 * @param mixed $values The value a filter returned.
 * @return list<string>
 */
function iarf_network_language_codes( $values ): array {
	$codes = array();
	foreach ( is_array( $values ) ? $values : array() as $value ) {
		if ( ! is_string( $value ) ) {
			continue;
		}
		$code = strtolower( (string) preg_split( '/[-_]/', trim( $value ) )[0] );
		if ( 1 === preg_match( '/^[a-z]{2,8}$/', $code ) && ! in_array( $code, $codes, true ) ) {
			$codes[] = $code;
		}
	}
	return $codes;
}

/**
 * The language of the site's content. Items that name no language are written in it, and the content is translated
 * from it. A language outside the code rules is refused, so the default is kept.
 *
 * Needed by: feed translation and its review, course imports, the catalogue header and the alternates of the pages.
 * Filter: `iarf_network_source_language` (a language tag). Default: the site's own language.
 *
 * @return string
 */
function iarf_network_source_language(): string {
	$default = iarf_network_site_language();
	// The language the site's own content is written in, unless a filter names another.
	$codes   = iarf_network_language_codes( array( apply_filters( 'iarf_network_source_language', $default ) ) );
	return $codes[0] ?? $default;
}

/**
 * The languages people may choose for the interface, in the order the sign-up choice lists them. The source language
 * is always among them: it is the language the site's own content is in, and the fallback of every other.
 *
 * Needed by: the sign-up form and its route, the account language and the mail language.
 * Filter: `iarf_network_interface_languages` (a list of language tags). Default: the site's own language alone.
 *
 * @return list<string>
 */
function iarf_network_interface_languages(): array {
	$default = array( iarf_network_site_language() );
	// The languages people may choose for the interface, in the order the sign-up choice lists them.
	$codes   = iarf_network_language_codes( apply_filters( 'iarf_network_interface_languages', $default ) );
	$source  = iarf_network_source_language();
	if ( ! in_array( $source, $codes, true ) ) {
		array_unshift( $codes, $source );
	}
	return $codes;
}

/**
 * The choices of the sign-up language, each with the name the language gives itself. The filter names a language the
 * list above does not know, and the code stands in for it until then.
 *
 * @return list<array{value: string, label: string}>
 */
function iarf_network_interface_language_options(): array {
	$names   = iarf_network_language_names();
	$options = array();
	foreach ( iarf_network_interface_languages() as $code ) {
		$options[] = array(
			'value' => $code,
			'label' => $names[ $code ] ?? strtoupper( $code ),
		);
	}
	return $options;
}

/**
 * The languages that may be a public address prefix, in the order the address patterns list them. The source language
 * is never a prefix: its pages are the bare addresses.
 *
 * Needed by: the address patterns and rewrite rules of the public pages, the translated course addresses, and the
 * prefixes the calendar recognises.
 * Filter: `iarf_network_prefix_languages` (a list of language tags). Default: the interface languages other than the
 * source, which is none on a site with its own language alone.
 *
 * @return list<string>
 */
function iarf_network_prefix_languages(): array {
	$default = array_values( array_diff( iarf_network_interface_languages(), array( iarf_network_source_language() ) ) );
	// The languages that may be a public address prefix. The source language is never one of them.
	$codes   = iarf_network_language_codes( apply_filters( 'iarf_network_prefix_languages', $default ) );
	return array_values( array_filter( $codes, static fn( string $code ): bool => $code !== iarf_network_source_language() ) );
}

/**
 * The prefix languages as a regex alternation, for the rewrite rules, the calendar's prefixed routes and their request
 * checks. A site without prefix languages gets a pattern that matches nothing.
 *
 * @return string
 */
function iarf_network_prefix_language_pattern(): string {
	$languages = iarf_network_prefix_languages();
	if ( array() === $languages ) {
		return '(?!)';
	}
	return implode( '|', array_map( static fn ( $language ) => preg_quote( (string) $language, '#' ), $languages ) );
}

/**
 * The WordPress locale of each language's account and mail, keyed by language. A language missing here takes the
 * installed locale of its language, if one is installed.
 *
 * Needed by: the mail language of an account, the sign-up route and the Google sign-up.
 * Filter: `iarf_network_account_locales` (language => locale). Default: none.
 *
 * @return array<string, string>
 */
function iarf_network_account_locales(): array {
	$default = array();
	// The WordPress locale of each language's account and mail. A language missing here takes its installed locale.
	$locales = apply_filters( 'iarf_network_account_locales', $default );
	$table   = array();
	foreach ( is_array( $locales ) ? $locales : array() as $language => $locale ) {
		if ( ! is_string( $language ) || ! is_string( $locale ) ) {
			continue;
		}
		$code = iarf_network_language_codes( array( $language ) );
		if ( array() !== $code && '' !== $locale && preg_match( '/^[A-Za-z_]{2,20}$/', $locale ) ) {
			$table[ $code[0] ] = $locale;
		}
	}
	return $table;
}
