<?php
/**
 * The hosts course texts may embed, as the server sees them: the vocabulary file's own, and the hosts a site
 * adds through the iarf_lms_embed_hosts filter. It applies the cases in tests/fixtures/lms-page/site-embed-cases.json,
 * which frontend/tests/lms-page-embed-hosts.test.mjs applies to the browser, so both allow the same embeds.
 *
 *   php tests/lms_page_embed_hosts_test.php
 */

declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/' );
}

// A small filter registry, so the site's filter is added and applied as WordPress applies it.
$GLOBALS['iarf_test_filters'] = array();
function add_filter( string $hook, $callback, int $priority = 10, int $accepted = 1 ): bool {
	$GLOBALS['iarf_test_filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['iarf_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-page-normalizer.php';

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
};

$vocabulary = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/lms-page-vocabulary.json' ), true );
$shared     = json_decode( (string) file_get_contents( $root . '/tests/fixtures/lms-page/site-embed-cases.json' ), true );
$file_hosts = array_map( 'strtolower', $vocabulary['embed_hosts'] );

// Without a site filter the list is the vocabulary file's own.
$check( IARF_LMS_Page_Normalizer::embed_hosts() === $file_hosts, 'without a site filter the list is the vocabulary file\'s' );
$check( ! IARF_LMS_Page_Normalizer::is_embed_url( 'https://video.example.org/embed/abc' ), 'a site host is refused before the site adds it' );

// The site adds its host, the same host in capitals, and entries that are not bare host names; the last three are
// dropped. The filter's list is also given a non-string, which is dropped as well.
add_filter(
	'iarf_lms_embed_hosts',
	static function ( $hosts ) use ( $shared ): array {
		return array_merge(
			(array) $hosts,
			$shared['site_hosts'],
			array( '  Video.Example.ORG  ' ),
			$shared['invalid_site_hosts'],
			array( 42, null )
		);
	}
);
IARF_LMS_Page_Normalizer::reset_cache();

$check(
	IARF_LMS_Page_Normalizer::embed_hosts() === array_merge( $file_hosts, $shared['site_hosts'] ),
	'the site adds its valid host once, after the vocabulary file\'s hosts, and drops every entry that is not a bare name'
);

foreach ( $shared['cases'] as $case ) {
	$check(
		IARF_LMS_Page_Normalizer::is_embed_url( $case['src'] ) === $case['accepted'],
		$case['note'] . ': ' . $case['src'] . ' should be ' . ( $case['accepted'] ? 'allowed' : 'refused' )
	);
}

// The schema read a page editor gets carries the same list that the checks use.
$raw = IARF_LMS_Page_Normalizer::raw_vocabulary();
$check( is_array( $raw ) && $raw['embed_hosts'] === IARF_LMS_Page_Normalizer::embed_hosts(), 'the schema read lists the hosts the checks use' );

echo "LMS page embed hosts: {$checks} checks passed.\n";
