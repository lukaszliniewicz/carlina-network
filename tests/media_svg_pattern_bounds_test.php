<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
    private string $code;
    private string $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function apply_filters( $hook, $value ) { unset( $hook ); return $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . DIRECTORY_SEPARATOR; }

$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin_root . '/vendor/autoload.php';
require $plugin_root . '/inc/services/class-network-media-svg-helper.php';

function pattern_bounds_fail( string $message ): void {
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
    exit( 1 );
}

function pattern_bounds_assert( bool $condition, string $message ): void {
    if ( ! $condition ) pattern_bounds_fail( $message );
}

const PATTERN_BOUNDS_SIZE = 1048576;
const PATTERN_BOUNDS_MAX_SECONDS = 5.0;

/** Sanitise one document, returning the result and the seconds it took. */
function pattern_bounds_run( string $svg ): array {
    $started = microtime( true );
    $result = IARF_Network_Media_SVG_Helper::sanitize_string( $svg );
    return [ $result, microtime( true ) - $started ];
}

$open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">';
$checks = 0;

// A var() whose fallback never closes is the worst case for the fallback pattern: a run of
// whitespace matched by two overlapping parts of the expression. It is refused promptly.
[ $result, $elapsed ] = pattern_bounds_run( $open . '<rect fill="var(--x,' . str_repeat( "\t", PATTERN_BOUNDS_SIZE ) . '()"/></svg>' );
// The policy removes the attribute, which is over its length limit; nothing unresolved is kept.
pattern_bounds_assert( is_wp_error( $result ) || ! str_contains( (string) $result['svg'], 'var(' ), 'An unclosed var() fallback of 1 MB is not kept.' );
pattern_bounds_assert( $elapsed < PATTERN_BOUNDS_MAX_SECONDS, 'An unclosed var() fallback of 1 MB is refused within 5 s (took ' . round( $elapsed, 2 ) . ' s).' );
$checks += 2;

// A long run of selector text with no block is read once, not once from every position.
[ $result, $elapsed ] = pattern_bounds_run( $open . '<style>' . str_repeat( 'a', PATTERN_BOUNDS_SIZE ) . '</style></svg>' );
pattern_bounds_assert( ! is_wp_error( $result ), 'A style element with selector text and no block is accepted.' );
pattern_bounds_assert( $elapsed < PATTERN_BOUNDS_MAX_SECONDS, 'A 1 MB selector run is read within 5 s (took ' . round( $elapsed, 2 ) . ' s).' );
$checks += 2;

// A long whitespace run around a custom property declaration is read within the bound too.
[ $result, $elapsed ] = pattern_bounds_run( $open . '<style>:root{--paper' . str_repeat( "\t", PATTERN_BOUNDS_SIZE ) . ':#fff}</style><rect fill="var(--paper)"/></svg>' );
pattern_bounds_assert( $elapsed < PATTERN_BOUNDS_MAX_SECONDS, 'A 1 MB whitespace run in a declaration is read within 5 s (took ' . round( $elapsed, 2 ) . ' s).' );
$checks++;

// When the pattern engine gives up, the document is refused rather than read as having no
// custom properties. The probe confirms that this PHP build honours the backtrack limit.
$previous = (string) ini_get( 'pcre.backtrack_limit' );
ini_set( 'pcre.backtrack_limit', '1' );
$probe = preg_match_all( '/(--[a-z]+)\s*:\s*([^;{}]+)/', ':root{--x:red}', $probeMatches );
if ( false === $probe ) {
    [ $result ] = pattern_bounds_run( $open . '<style>:root{--paper:#fff}</style><rect/></svg>' );
    ini_set( 'pcre.backtrack_limit', $previous );
    pattern_bounds_assert( is_wp_error( $result ), 'A custom property check the engine cannot finish is refused, not read as absent.' );
    $checks++;
} else {
    ini_set( 'pcre.backtrack_limit', $previous );
    echo "Note: this PHP build does not honour pcre.backtrack_limit; the engine-failure case was not run.\n";
}

echo "SVG pattern bounds tests passed ({$checks} assertions).\n";
