<?php
declare( strict_types = 1 );

/*
 * Without a persistent object cache every count is a transient, which is a write to wp_options. A
 * signed-in person's reads are not counted then, so a page load costs no write. Their writes and
 * anonymous requests are still counted and limited, and a persistent cache counts everything as before.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

$GLOBALS['rl_stub'] = [ 'persistent' => false, 'transients' => [], 'writes' => 0, 'cache' => [] ];

function get_user_meta( $user_id, $key = '', $single = false ) {
    return '';
}
function get_option( $name, $default = false ) {
    return $default;
}
function get_userdata( $user_id ) {
    return false;
}
function user_can( $user_id, $capability ) {
    return false;
}
function is_super_admin( $user_id ) {
    return false;
}
function sanitize_key( $key ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    return true;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    return true;
}
function wp_using_ext_object_cache(): bool {
    return $GLOBALS['rl_stub']['persistent'];
}
function get_transient( $key ) {
    return $GLOBALS['rl_stub']['transients'][ $key ] ?? false;
}
function set_transient( $key, $value, $ttl = 0 ): bool {
    ++$GLOBALS['rl_stub']['writes'];
    $GLOBALS['rl_stub']['transients'][ $key ] = $value;
    return true;
}
function wp_cache_add( $key, $data, $group = '', $expire = 0 ): bool {
    if ( array_key_exists( $key, $GLOBALS['rl_stub']['cache'] ) ) {
        return false;
    }
    $GLOBALS['rl_stub']['cache'][ $key ] = $data;
    return true;
}
function wp_cache_incr( $key, $offset = 1, $group = '' ) {
    $GLOBALS['rl_stub']['cache'][ $key ] = (int) $GLOBALS['rl_stub']['cache'][ $key ] + $offset;
    return $GLOBALS['rl_stub']['cache'][ $key ];
}

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string {
        return $this->code;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php';

$failures = [];
$expect   = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

// Four requests against a limit of two in one window; the third and fourth are refused when counted.
$run = static function ( bool $persistent, string $method, string $identity ): array {
    $GLOBALS['rl_stub'] = [ 'persistent' => $persistent, 'transients' => [], 'writes' => 0, 'cache' => [] ];
    $_SERVER['REQUEST_METHOD'] = $method;
    $limited = 0;
    for ( $i = 0; $i < 4; $i++ ) {
        $answer = iarf_rate_limit_identity( 'probe', $identity, 2, 60 );
        if ( $answer instanceof WP_Error ) {
            ++$limited;
        }
    }
    return [ 'writes' => $GLOBALS['rl_stub']['writes'], 'limited' => $limited ];
};

// A signed-in person reading a page, with no persistent cache: not counted, so no write.
$reads = $run( false, 'GET', 'user:7' );
$expect( 0 === $reads['writes'] && 0 === $reads['limited'], "signed-in reads without a persistent cache wrote {$reads['writes']} times and were limited {$reads['limited']} times; expected 0 and 0" );

// A signed-in person writing, with no persistent cache: counted and limited as before.
$writes = $run( false, 'POST', 'user:7' );
$expect( 4 === $writes['writes'] && 2 === $writes['limited'], "signed-in writes without a persistent cache wrote {$writes['writes']} times and were limited {$writes['limited']} times; expected 4 and 2" );

// An anonymous reader, with no persistent cache: still counted and limited.
$anonymous = $run( false, 'GET', 'ip:203.0.113.5' );
$expect( 4 === $anonymous['writes'] && 2 === $anonymous['limited'], "anonymous reads without a persistent cache wrote {$anonymous['writes']} times and were limited {$anonymous['limited']} times; expected 4 and 2" );

// A signed-in person reading with a persistent cache: counted in the cache, so no option write, and limited.
$cached = $run( true, 'GET', 'user:7' );
$expect( 0 === $cached['writes'] && 2 === $cached['limited'], "signed-in reads with a persistent cache wrote {$cached['writes']} options and were limited {$cached['limited']} times; expected 0 and 2" );

if ( [] !== $failures ) {
    fwrite( STDERR, "Rate limit fallback fast path failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Rate limit fallback fast path passed.\n";
