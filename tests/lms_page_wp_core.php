<?php
/**
 * Load the pinned WordPress HTML pieces the text normaliser uses (wp_kses,
 * remove_accents, WP_HTML_Tag_Processor) without booting WordPress.
 *
 * WordPress core is found at WP_CORE_PATH, then ~/.cache/iarf-wp-core/7.1.3,
 * then /var/www/html (as tests/topic_delete_request_test.php does), then
 * /usr/src/wordpress, where the wordpress:7.1.3 image the local gate runs PHP 8.2
 * in keeps core (its /var/www/html stays empty without the entrypoint). Returns the
 * core path, or '' when none is present; callers fail (tests) or exit 3 (the CLI).
 * Only the functions those files need are shimmed here, each guarded.
 */

declare(strict_types=1);

if ( ! function_exists( 'iarf_lms_page_wp_core' ) ) {
	function iarf_lms_page_wp_core(): string {
		static $loaded = null;
		if ( null !== $loaded ) {
			return $loaded;
		}
		$core = '';
		foreach ( array( (string) getenv( 'WP_CORE_PATH' ), (string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress' ) as $candidate ) {
			$candidate = rtrim( $candidate, '/' );
			if ( str_ends_with( $candidate, '/wp-includes' ) ) {
				$candidate = substr( $candidate, 0, -strlen( '/wp-includes' ) );
			}
			if ( '' !== $candidate && is_file( $candidate . '/wp-includes/kses.php' ) && is_file( $candidate . '/wp-includes/html-api/class-wp-html-tag-processor.php' ) ) {
				$core = $candidate;
				break;
			}
		}
		if ( '' === $core ) {
			return $loaded = '';
		}
		if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
		if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $hook, $value, ...$args ) {
			// Core hooks wp_sprintf_l onto the wp_sprintf filter (default-filters.php); no other filter is applied here.
			return 'wp_sprintf' === $hook && function_exists( 'wp_sprintf_l' ) ? wp_sprintf_l( $value, $args[0] ?? null ) : $value;
		} }
		if ( ! function_exists( 'did_action' ) ) { function did_action( $hook ) { return 1; } }
		if ( ! function_exists( '_doing_it_wrong' ) ) { function _doing_it_wrong( ...$args ) {} }
		if ( ! function_exists( '__' ) ) { function __( $text, $domain = 'default' ) { return $text; } }
		if ( ! function_exists( 'wp_allowed_protocols' ) ) { function wp_allowed_protocols() { return array( 'http', 'https', 'mailto' ); } }
		if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return 'blog_charset' === $name ? 'UTF-8' : ( $GLOBALS['iarf_test_options'][ $name ] ?? $default ); } }
		if ( ! function_exists( 'get_locale' ) ) { function get_locale() { return 'en_US'; } }
		if ( ! function_exists( 'is_utf8_charset' ) ) { function is_utf8_charset( $charset = null ) { return true; } }
		// PHP 8.4 array functions that kses calls; WordPress polyfills them in
		// compat.php, which this loader does not boot (the declared floor is PHP 8.3).
		if ( ! function_exists( 'array_any' ) ) { function array_any( array $array, callable $callback ): bool { foreach ( $array as $key => $value ) { if ( $callback( $value, $key ) ) return true; } return false; } }
		if ( ! function_exists( 'array_all' ) ) { function array_all( array $array, callable $callback ): bool { foreach ( $array as $key => $value ) { if ( ! $callback( $value, $key ) ) return false; } return true; } }
		if ( ! function_exists( 'array_find' ) ) { function array_find( array $array, callable $callback ) { foreach ( $array as $key => $value ) { if ( $callback( $value, $key ) ) return $value; } return null; } }
		if ( ! function_exists( 'array_find_key' ) ) { function array_find_key( array $array, callable $callback ) { foreach ( $array as $key => $value ) { if ( $callback( $value, $key ) ) return $key; } return null; } }
		spl_autoload_register(
			static function ( string $class ) use ( $core ): void {
				if ( str_starts_with( $class, 'WP_HTML_' ) ) {
					$file = $core . '/wp-includes/html-api/class-' . str_replace( '_', '-', strtolower( $class ) ) . '.php';
					if ( is_file( $file ) ) require_once $file;
				}
			}
		);
		foreach ( array( 'class-wp-token-map.php', 'html-api/html5-named-character-references.php', 'kses.php', 'utf8.php', 'formatting.php' ) as $file ) {
			if ( is_file( $core . '/wp-includes/' . $file ) ) require_once $core . '/wp-includes/' . $file;
		}
		return $loaded = $core;
	}
}
