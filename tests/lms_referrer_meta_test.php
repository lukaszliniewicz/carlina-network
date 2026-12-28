<?php
/**
 * The LMS prints a referrer policy for the page, unless a site switches it off.
 *
 * YouTube refuses an embedded video when the request carries no referrer. The tag gives every page
 * a referrer policy whatever the server sends, and the iarf_network_print_referrer_meta filter
 * switches it off.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['referrer_test_hooks']   = [];
$GLOBALS['referrer_test_filters'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	$GLOBALS['referrer_test_hooks'][] = [ (string) $hook, $callback ];
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	$GLOBALS['referrer_test_filters'][ (string) $hook ][] = $callback;
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['referrer_test_filters'][ (string) $hook ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/class-lms-hooks.php';

IARF_LMS_Hooks::init();

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

/** What the wp_head callbacks print on a page. */
$head_output = static function (): string {
	$head = '';
	foreach ( $GLOBALS['referrer_test_hooks'] as [ $hook, $callback ] ) {
		if ( 'wp_head' !== $hook ) {
			continue;
		}
		ob_start();
		call_user_func( $callback );
		$head .= ob_get_clean();
	}
	return $head;
};

$assert(
	'<meta name="referrer" content="strict-origin-when-cross-origin" />' === trim( $head_output() ),
	'The page prints no referrer policy by default, so YouTube refuses embedded videos that send no referrer.'
);

add_filter( 'iarf_network_print_referrer_meta', static fn() => false );
$assert( '' === trim( $head_output() ), 'The referrer policy is still printed after the filter switches it off.' );

echo "LMS referrer meta checks passed: {$assertion_count}\n";
