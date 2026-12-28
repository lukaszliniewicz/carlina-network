<?php

/**
 * The content-language control owner reported to the frontend.
 *
 * The theme prints its released control after `wp`; its filter then returns an
 * owner array. Network reads that once at enqueue time and exposes only the
 * owner tag, so the app can give way to the global control.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['iarf_test_filters'] = array();

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['iarf_test_filters'][ $tag ][ (int) $priority ][] = $callback;
	return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function apply_filters( $tag, $value, ...$args ) {
	$callbacks = $GLOBALS['iarf_test_filters'][ $tag ] ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $by_priority ) {
		foreach ( $by_priority as $callback ) {
			$value = $callback( $value, ...$args );
		}
	}
	return $value;
}

function content_language_control_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Content language control test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';

content_language_control_assert(
	'' === iarf_network_content_language_control(),
	'an unfiltered page must leave the choice to the plugin'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_content_language_control', static fn() => array( 'owner' => 'iarf-theme', 'version' => 1, 'languages' => array( 'en', 'pl' ) ) );
content_language_control_assert(
	'theme' === iarf_network_content_language_control(),
	'the theme owner array must hand the choice to the theme'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_content_language_control', static fn() => array( 'owner' => 'free-library', 'version' => 1 ) );
content_language_control_assert(
	'' === iarf_network_content_language_control(),
	'another product must not hand the choice over'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_content_language_control', static fn() => array( 'owner' => array( 'iarf-theme' ) ) );
content_language_control_assert(
	'' === iarf_network_content_language_control(),
	'a non-string owner must not hand the choice over'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_content_language_control', static fn() => array() );
content_language_control_assert(
	'' === iarf_network_content_language_control(),
	'an ownerless array must not hand the choice over'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_content_language_control', static fn() => 'iarf-theme' );
content_language_control_assert(
	'' === iarf_network_content_language_control(),
	'a non-array value must not hand the choice over'
);

$GLOBALS['iarf_test_filters'] = array();
add_filter( 'iarf_content_language_control', static fn() => null );
content_language_control_assert(
	'' === iarf_network_content_language_control(),
	'a null filter result must leave the choice to the plugin'
);

/* The settings array that reaches the page carries the owner tag. */
$plugin = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
content_language_control_assert(
	1 === preg_match(
		"/'content_language_control'\s*=>\s*iarf_network_content_language_control\(\),/",
		$plugin
	),
	'the frontend settings array must expose content_language_control'
);

// Functional storage: without a consent tool the answer is null, which keeps the explicit choice; a consent tool gives its rule;
// a malformed answer keeps nothing.
$rule = array( 'name' => 'iarf_cookie_consent', 'version' => '1.0', 'key' => 'functional' );
$GLOBALS['iarf_test_filters']['iarf_functional_storage_consent_cookie'] = array();
if ( null !== iarf_network_functional_storage_consent_cookie() ) {
	throw new RuntimeException( 'without a consent tool the answer must be null, which keeps the explicit choice' );
}
add_filter( 'iarf_functional_storage_consent_cookie', static function () use ( $rule ) { return $rule; } );
if ( $rule !== iarf_network_functional_storage_consent_cookie() ) {
	throw new RuntimeException( 'a consent tool rule must reach the settings unchanged' );
}
foreach ( array(
	'yes',
	true,
	array( 'name' => 'bad name', 'version' => '1.0', 'key' => 'functional' ),
	array( 'name' => 'iarf_cookie_consent', 'version' => '1.0' ),
	array( 'name' => 'a;b', 'version' => '1.0', 'key' => 'functional' ),
) as $malformed ) {
	$GLOBALS['iarf_test_filters']['iarf_functional_storage_consent_cookie'] = array();
	add_filter( 'iarf_functional_storage_consent_cookie', static function () use ( $malformed ) { return $malformed; } );
	if ( array() !== iarf_network_functional_storage_consent_cookie() ) {
		throw new RuntimeException( 'a malformed consent answer must keep nothing' );
	}
}
// The answer printed on a cached page does not depend on the visitor's cookies, and the function never reads them.
$GLOBALS['iarf_test_filters']['iarf_functional_storage_consent_cookie'] = array();
add_filter( 'iarf_functional_storage_consent_cookie', static function () use ( $rule ) { return $rule; } );
$_COOKIE['iarf_cookie_consent'] = '{"version":"1.0","functional":true}';
$with_cookie = iarf_network_functional_storage_consent_cookie();
unset( $_COOKIE['iarf_cookie_consent'] );
if ( $with_cookie !== iarf_network_functional_storage_consent_cookie() ) {
	throw new RuntimeException( 'the answer on a cached page must not depend on the visitor cookie' );
}
$GLOBALS['iarf_test_filters']['iarf_functional_storage_consent_cookie'] = array();
$course_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php' );
if ( 1 !== preg_match( '/function iarf_network_functional_storage_consent_cookie\(\).*?\n\}\n/s', $course_source, $body ) || false !== strpos( $body[0], '_COOKIE' ) ) {
	throw new RuntimeException( 'the consent answer function must not read cookies' );
}
$plugin_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
if ( 1 !== preg_match( "/'functional_storage_consent'\s*=>\s*iarf_network_functional_storage_consent_cookie\(\),/", $plugin_source ) ) {
	throw new RuntimeException( 'the frontend settings must expose functional_storage_consent' );
}

echo "Content language control test passed.\n";
