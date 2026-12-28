<?php

/**
 * A rate limit counts with any object cache.
 *
 * The site's own Redis drop-in packs what it stores, and Redis cannot add to a packed number:
 * wp_cache_incr() answers false and leaves false in the request's own copy. The limiter then
 * took every request for the first one, and no limit was ever reached.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['rate_cache'] = [ 'mode' => 'counts', 'server' => [], 'local' => [], 'transients' => [] ];

function sanitize_key( $key ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function wp_using_ext_object_cache() {
    return 'none' !== $GLOBALS['rate_cache']['mode'];
}
function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
    if ( isset( $GLOBALS['rate_cache']['server'][ $key ] ) ) return false;
    return wp_cache_set( $key, $data, $group, $expire );
}
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
    $GLOBALS['rate_cache']['server'][ $key ] = $data;
    $GLOBALS['rate_cache']['local'][ $key ]  = $data;
    return true;
}
function wp_cache_get( $key, $group = '', $force = false ) {
    return $GLOBALS['rate_cache'][ $force ? 'server' : 'local' ][ $key ] ?? false;
}
function wp_cache_incr( $key, $offset = 1, $group = '' ) {
    if ( 'packs' === $GLOBALS['rate_cache']['mode'] ) {
        return $GLOBALS['rate_cache']['local'][ $key ] = false;
    }
    return $GLOBALS['rate_cache']['local'][ $key ] = $GLOBALS['rate_cache']['server'][ $key ] += $offset;
}
function get_transient( $key ) {
    return $GLOBALS['rate_cache']['transients'][ $key ] ?? false;
}
function set_transient( $key, $value, $expire = 0 ) {
    $GLOBALS['rate_cache']['transients'][ $key ] = $value;
    return true;
}
final class WP_Error {
    public function __construct( public string $code, public string $message, public array $data ) {}
}

// The function alone: the file around it registers hooks and needs WordPress.
$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php' );
$start  = strpos( $source, 'function iarf_rate_limit_identity(' );
$end    = strpos( $source, "\n}\n", (int) $start );
eval( substr( $source, (int) $start, $end - $start + 3 ) );

foreach ( [ 'counts', 'packs', 'none' ] as $mode ) {
    $GLOBALS['rate_cache'] = [ 'mode' => $mode, 'server' => [], 'local' => [], 'transients' => [] ];
    // A day is one window, so that the test cannot run across the end of one.
    $answers = [];
    for ( $i = 0; $i < 7; $i++ ) {
        $GLOBALS['rate_cache']['local'] = []; // The next request has no copy of its own.
        $answers[] = iarf_rate_limit_identity( 'example', 'user:7', 5, 86400 );
    }
    $limited = array_map( static fn( $answer ) => $answer instanceof WP_Error, $answers );
    if ( [ false, false, false, false, false, true, true ] !== $limited ) {
        fwrite( STDERR, "FAIL: a limit of five lets five through and refuses the sixth ({$mode}): " . json_encode( $limited ) . "\n" );
        exit( 1 );
    }
    if ( false !== iarf_rate_limit_identity( 'example', 'user:8', 5, 86400 ) || 429 !== $answers[5]->data['status'] ) {
        fwrite( STDERR, "FAIL: each person has a count of their own, and a refusal answers 429 ({$mode})\n" );
        exit( 1 );
    }
}

echo "Rate limit counter passed.\n";
