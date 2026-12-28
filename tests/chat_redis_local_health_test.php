<?php
/**
 * Behaviour test: live chat updates with no Redis server named, and with one on this machine. A site that names no server
 * is recommended to name one and is not logged at. A server on this machine stays on plain TCP, as before, and a missing
 * password is reported by the hourly check.
 */

declare(strict_types=1);

namespace Predis {
    class Client {
        public static $made = [];
        public function __construct( array $parameters ) { self::$made[] = $parameters; }
        public function connect() {}
        public function disconnect() {}
    }
}

namespace {
function iarf_network_name(): string { return 'IARF Network'; }
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
    define( 'HOUR_IN_SECONDS', 3600 );

    class WP_Error {}

    $GLOBALS['redis_local'] = [ 'secret_missing' => false, 'next_scheduled' => false, 'scheduled' => 0 ];

    function iarf_get_config_secret( $constant_name, $minimum_bytes = 32 ) {
        return $GLOBALS['redis_local']['secret_missing'] ? new WP_Error() : 'a-publisher-password-of-some-length';
    }
    function is_wp_error( $value ) { return $value instanceof WP_Error; }
    function apply_filters( $tag, $value, ...$arguments ) { return $value; }
    function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
    function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {}
    function __( $text, $domain = '' ) { return (string) $text; }
    function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
    function wp_next_scheduled( $hook ) { return $GLOBALS['redis_local']['next_scheduled']; }
    function wp_schedule_event( $timestamp, $recurrence, $hook ) {
        $GLOBALS['redis_local']['scheduled']++;
        $GLOBALS['redis_local']['next_scheduled'] = $timestamp;
        return true;
    }

    require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/chat-core.php';

    $failures = [];
    $check = static function ( bool $condition, string $message ) use ( &$failures ): void {
        if ( ! $condition ) $failures[] = $message;
    };
    $written_by_hourly_check = static function () {
        $written = [];
        iarf_socket_redis_hourly_log( static function ( $line ) use ( &$written ) { $written[] = $line; } );
        return $written;
    };

    // No server is named: live updates are off. Site Health recommends naming one, nothing is logged and nothing is scheduled.
    if ( function_exists( 'iarf_socket_redis_status' ) ) {
        $check( 'not_configured' === iarf_socket_redis_status()['state'], 'live updates are off while no Redis server is named' );
        $check( 'recommended' === iarf_socket_redis_site_health()['status'], 'Site Health recommends a Redis server while none is named' );
        $check( [] === $written_by_hourly_check(), 'a site that names no Redis server gets no hourly line' );
        iarf_socket_redis_schedule_hourly();
        $check( 0 === $GLOBALS['redis_local']['scheduled'], 'the hourly check is not scheduled while no Redis server is named' );
    } else {
        $failures[] = 'the live updates status exists';
    }

    // A server on this machine stays on plain TCP, on the default port and database.
    define( 'IARF_SOCKET_REDIS_HOST', '127.0.0.1' );
    define( 'IARF_SOCKET_REDIS_PUBLISH_USERNAME', 'publisher' );
    $client = iarf_get_redis();
    $check( $client instanceof Predis\Client, 'a server on this machine gets a client' );
    $made = Predis\Client::$made[0] ?? [];
    $check( 'tcp' === ( $made['scheme'] ?? null ) && ! array_key_exists( 'ssl', $made ), 'a server on this machine stays on plain TCP' );
    $check( 6379 === ( $made['port'] ?? null ) && 0 === ( $made['database'] ?? null ), 'the default port and database are unchanged' );

    if ( function_exists( 'iarf_socket_redis_status' ) ) {
        $check( 'ready' === iarf_socket_redis_status()['state'], 'a server on this machine is ready' );
        $check( [] === $written_by_hourly_check(), 'the hourly check writes nothing while a server on this machine works' );
        iarf_socket_redis_schedule_hourly();
        $check( 1 === $GLOBALS['redis_local']['scheduled'], 'the hourly check is scheduled once a server is named' );

        // A missing password is reported, and the hourly check writes one line for it.
        $GLOBALS['redis_local']['secret_missing'] = true;
        $missing = iarf_socket_redis_status();
        $check( 'misconfigured' === $missing['state'] && str_contains( $missing['message'], 'password' ), 'a missing password is reported as a configuration problem' );
        $lines = $written_by_hourly_check();
        $check( 1 === count( $lines ) && str_contains( $lines[0], 'password' ), 'the hourly check writes one line for a missing password' );
    } else {
        $failures[] = 'the live updates status exists';
    }

    if ( $failures ) {
        fwrite( STDERR, "Chat Redis local health test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
        exit( 1 );
    }
    echo "Chat Redis local health test passed.\n";
}
