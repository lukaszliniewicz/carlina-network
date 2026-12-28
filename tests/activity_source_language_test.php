<?php
/**
 * The activity translation source and default target come from the site's languages, not from English and Polish.
 *
 * A site takes its source from its own language and its default target from the languages it launches. A filter may
 * name another default target.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['activity_source'] = [
	'options'  => [],
	'filters'  => [],
	'locale'   => 'en_GB',
	'registry' => [ 'en', 'de', 'hi', 'hu', 'ja', 'nl', 'pl' ],
];

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['activity_source']['filters'][ $hook ] = $callback;
	return true;
}
function add_action( ...$args ) {
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['activity_source']['filters'][ $hook ] ?? null;
	return null === $callback ? $value : $callback( $value, ...$args );
}
function get_option( $name, $default = false ) {
	if ( 'WPLANG' === $name && ! isset( $GLOBALS['activity_source']['options']['WPLANG'] ) ) return $GLOBALS['activity_source']['locale'];
	return $GLOBALS['activity_source']['options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['activity_source']['options'][ $name ] = $value;
	return true;
}
function get_locale() {
	return $GLOBALS['activity_source']['locale'];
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
	return true;
}
function is_rtl() {
	return false;
}
function __( $text, $domain = '' ) {
	return $text;
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class WP_Error {
	public string $code;
	public string $message;

	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
	}
}

/** The registry's enabled languages, as the LMS language table answers them. */
class IARF_LMS_Localization_Service {
	public function get_languages( $enabled_only = false ) {
		return array_map( static fn( string $code ): array => [ 'language' => $code ], $GLOBALS['activity_source']['registry'] );
	}
	public static function normalize_language( $language ) {
		return strtolower( trim( (string) $language ) );
	}
}

function activity_source_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Activity source language test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Sets the stored settings and filters for the next checks, and forgets the launch set memoised before. */
function activity_source_reset( string $locale, array $options, array $filters = [] ): void {
	$GLOBALS['activity_source']['locale']  = $locale;
	$GLOBALS['activity_source']['options'] = $options;
	$GLOBALS['activity_source']['filters'] = [];
	foreach ( $filters as $hook => $value ) {
		add_filter( $hook, static fn( $current ) => $value );
	}
	unset( $GLOBALS['iarf_network_declared_content_languages_cache'], $GLOBALS['iarf_network_public_content_languages_cache'] );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-languages.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-language-policy.php';

$policy = IARF_Translation_Language_Policy::class;

// A site with no filter: its own language is the source, and with no launched language there is no default target.
activity_source_reset( 'en_GB', [] );
activity_source_assert( 'en' === $policy::source_language(), 'a site with no filter takes its source from its own language' );
activity_source_assert( '' === $policy::default_target(), 'a site with no filter and no launched language has no default target' );
activity_source_assert( true === $policy::activity_pair( 'en-GB', 'de' ), 'an English activity may go to an enabled language' );
activity_source_assert( is_wp_error( $policy::activity_pair( 'fr', 'de' ) ), 'an activity not in the site\'s source language is refused' );

// A filter names the default target, as the site's own file does for the Polish default.
activity_source_reset( 'en_GB', [], [ 'iarf_network_default_target_language' => 'pl' ] );
activity_source_assert( 'pl' === $policy::default_target(), 'a filter names the default target' );
activity_source_reset( 'en_GB', [], [ 'iarf_network_default_target_language' => '' ] );
activity_source_assert( '' === $policy::default_target(), 'an empty filter answer leaves no default target' );

// A French site: French is the source, its activities go to the languages it launches, and English is no source.
activity_source_reset(
	'fr_FR',
	[ 'iarf_network_public_content_languages' => [ 'de', 'en' ] ],
	[
		'iarf_network_prefix_languages' => [ 'de', 'en' ],
	]
);
$GLOBALS['activity_source']['registry'] = [ 'fr', 'de', 'en' ];
activity_source_assert( 'fr' === $policy::source_language(), 'a French site takes French from its own setting' );
activity_source_assert( true === $policy::activity_pair( 'fr-FR', 'de' ), 'a French activity may go to an enabled language' );
activity_source_assert( is_wp_error( $policy::activity_pair( 'en', 'de' ) ), 'an English activity is not a source on a French site' );
activity_source_assert( 'de' === $policy::default_target(), 'a French site defaults to its first launched language' );

// A French site that launches nothing has no default target, so a request must name one.
activity_source_reset( 'fr_FR', [] );
$GLOBALS['activity_source']['registry'] = [ 'fr' ];
activity_source_assert( '' === $policy::default_target(), 'a site that launches no other language has no default target' );

echo "Activity source language test passed.\n";
