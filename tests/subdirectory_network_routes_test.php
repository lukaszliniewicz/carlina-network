<?php
/**
 * Behaviour test: the Network's addresses on a site at the root of its domain and on a site in a subdirectory (/blog).
 * The routes, the register page, the public poll, the return address and the router base are the same below the
 * home path as at the root; a path that only starts with the same letters is not under it.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/' );

$GLOBALS['subdir_routes'] = [ 'home' => 'https://example.test', 'query' => [] ];

function home_url( $path = '', $scheme = null ) {
    $base = $GLOBALS['subdir_routes']['home'];
    if ( '' === $path || '/' === $path ) {
        return $base . '/';
    }
    return $base . ( str_starts_with( $path, '/' ) ? '' : '/' ) . $path;
}
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function get_query_var( $name, $default = '' ) { return $GLOBALS['subdir_routes']['query'][ $name ] ?? $default; }
function is_user_logged_in() { return false; }
function is_admin() { return false; }
function esc_url( $url, $protocols = null ) { return (string) $url; }
function esc_url_raw( $url, $protocols = null ) { return (string) $url; }
function esc_attr( $text ) { return (string) $text; }
function esc_html( $text ) { return (string) $text; }
function add_query_arg( $key, $value, $url ) { $sep = str_contains( (string) $url, '?' ) ? '&' : '?'; return $url . $sep . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value ); }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function do_action( ...$args ) { return null; }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function add_rewrite_rule( ...$args ) { return true; }
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { return $text; }
function _n( $single, $plural, $number, $domain = '' ) { return 1 === (int) $number ? $single : $plural; }
function get_option( $name, $default = false ) { return $default; }
function get_locale() { return 'en_US'; }
function plugins_url( $path = '', $plugin = '' ) { return 'https://example.test/wp-content/plugins/iarf-network/' . ltrim( (string) $path, '/' ); }
function plugin_dir_url( $file ) { return 'https://example.test/wp-content/plugins/iarf-network/'; }
function current_user_can( $capability, ...$args ) { return false; }
function get_current_user_id() { return 0; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/equivalents-v1/class-public-equivalents-v1.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/app-chrome.php';

// The public route predicates live in the entry file, which cannot load without WordPress; their source is evaluated
// unchanged, as the other route tests do.
$entry = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
foreach ( [ 'iarf_network_is_register_page', 'iarf_network_is_public_poll_route' ] as $function ) {
    if ( 1 !== preg_match( '/^function ' . $function . '\(.*?^}$/ms', $entry, $match ) ) {
        throw new RuntimeException( "The route predicate {$function} is missing." );
    }
    eval( $match[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Only the predicate is taken; the entry file needs WordPress to load.
}

$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};

/** Sets the site and the address the visitor asked for, and returns what the Network's routes make of it. */
$visit = static function ( string $home, string $request_uri ): array {
    $GLOBALS['subdir_routes']['home'] = $home;
    $_SERVER['REQUEST_URI'] = $request_uri;
    return [
        'path'        => iarf_network_request_path(),
        'register'    => iarf_network_is_register_page(),
        'poll'        => iarf_network_is_public_poll_route(),
        'translation' => iarf_network_is_translations_route(),
        'return'      => iarf_network_return_url(),
        'base'        => function_exists( 'iarf_network_router_base_path' ) ? iarf_network_router_base_path() : null,
    ];
};

// The root site: its addresses are what they have always been.
$root = 'https://example.test';
$v = $visit( $root, '/network/poll/a/b' );
$check( '/network/poll/a/b' === $v['path'] && true === $v['poll'], 'the root site serves a public poll at /network/poll' );
$v = $visit( $root, '/register' );
$check( true === $v['register'], 'the root site serves the register page' );
$v = $visit( $root, '/network/translations' );
$check( true === $v['translation'], 'the root site serves the translations page' );
$v = $visit( $root, '/network/courses/intro?ref=a' );
$check( 'https://example.test/network/courses/intro?ref=a' === $v['return'], 'the root site returns to the address with its query' );
$check( '/' === $v['base'], 'the root site routes its app from /' );

// A site in /blog: the same addresses below the home path.
$blog = 'https://example.test/blog';
$v = $visit( $blog, '/blog/network/poll/a/b' );
$check( '/network/poll/a/b' === $v['path'] && true === $v['poll'], 'a site in /blog serves a public poll at /blog/network/poll' );
$v = $visit( $blog, '/blog/register' );
$check( true === $v['register'], 'a site in /blog serves the register page at /blog/register' );
$v = $visit( $blog, '/blog/network/translations' );
$check( true === $v['translation'], 'a site in /blog serves the translations page' );
$v = $visit( $blog, '/blog/network/courses/intro?ref=a' );
$check( 'https://example.test/blog/network/courses/intro?ref=a' === $v['return'], 'a site in /blog returns to its own address, once' );
$check( '/blog' === $v['base'], 'a site in /blog routes its app from /blog' );

// Paths outside the home path, or sharing only its letters, are not the Network's addresses on that site.
$v = $visit( $blog, '/network/poll/a/b' );
$check( false === $v['poll'], 'a site in /blog does not serve the Network from outside its home path' );
$v = $visit( $blog, '/blogger/network/poll/a/b' );
$check( false === $v['poll'] && '' === $v['path'], 'a path that only starts with the home path is not under it' );

if ( $failures ) {
    fwrite( STDERR, "Subdirectory Network routes test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Subdirectory Network routes test passed.\n";
