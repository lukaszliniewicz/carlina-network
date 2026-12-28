<?php
/**
 * An import whose Library item names no language takes the site's source language, not English.
 *
 * An installation that predates the site-language stamp keeps English; a new site takes its own source language.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['import_source'] = [
	'options' => [],
	'filters' => [],
	'locale'  => 'en_GB',
];

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['import_source']['filters'][ $hook ] = $callback;
	return true;
}
function add_action( ...$args ) {
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	$callback = $GLOBALS['import_source']['filters'][ $hook ] ?? null;
	return null === $callback ? $value : $callback( $value, ...$args );
}
function get_option( $name, $default = false ) {
	if ( 'WPLANG' === $name && ! isset( $GLOBALS['import_source']['options']['WPLANG'] ) ) return $GLOBALS['import_source']['locale'];
	return $GLOBALS['import_source']['options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['import_source']['options'][ $name ] = $value;
	return true;
}
function get_locale() {
	return $GLOBALS['import_source']['locale'];
}
function __( $text, $domain = '' ) {
	return $text;
}

function import_source_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Course import source language test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-languages.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-library-import-service.php';

$service = ( new ReflectionClass( IARF_LMS_Course_Library_Import_Service::class ) )->newInstanceWithoutConstructor();
$normalise = new ReflectionMethod( IARF_LMS_Course_Library_Import_Service::class, 'normalize_import_source_language' );

// A site with no filter: an undetermined language is its own language, which is English here.
import_source_assert( 'en' === $normalise->invoke( $service, 'und' ), 'an English site reads an undetermined language as English' );
import_source_assert( str_starts_with( (string) $normalise->invoke( $service, 'de-DE' ), 'de' ), 'a stated language is kept' );

// A French site: an undetermined language is French.
$GLOBALS['import_source']['locale']                                   = 'fr_FR';
import_source_assert( 'fr' === $normalise->invoke( $service, 'und' ), 'a French site reads an undetermined language as French' );
import_source_assert( str_starts_with( (string) $normalise->invoke( $service, 'de' ), 'de' ), 'a stated language is still kept on a French site' );

echo "Course import source language test passed.\n";
