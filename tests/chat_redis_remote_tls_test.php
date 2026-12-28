<?php
/**
 * Behaviour test: live chat updates with a Redis server on another machine. The connection uses TLS with the certificate
 * verified. A server that refuses the connection is reported by Site Health and written to the log once an hour; the
 * hourly check is the only place that writes it.
 */

declare(strict_types=1);

namespace Predis {
    class Client {
        public static $made = [];
        public static $refuse = false;
        public function __construct( array $parameters ) { self::$made[] = $parameters; }
        public function connect() {
            if ( self::$refuse ) throw new \RuntimeException( 'connection refused' );
        }
        public function disconnect() {}
    }
}

namespace {
function iarf_network_name(): string { return 'IARF Network'; }
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
    define( 'HOUR_IN_SECONDS', 3600 );
    define( 'IARF_SOCKET_REDIS_HOST', 'redis.example.test' );
    define( 'IARF_SOCKET_REDIS_PORT', 6380 );
    define( 'IARF_SOCKET_REDIS_DATABASE', 2 );
    define( 'IARF_SOCKET_REDIS_PUBLISH_USERNAME', 'publisher' );
    define( 'IARF_SOCKET_REDIS_CHANNEL', 'iarf:socket' );
    
$GLOBALS['redis_remote'] = [ 'next_scheduled' => false, 'scheduled' => [] ];

    function iarf_get_config_secret( $constant_name, $minimum_bytes = 32 ) { return 'a-publisher-password-of-some-length'; }
    function apply_filters( $tag, $value, ...$arguments ) { return $value; }
    function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
    function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {}
    function is_wp_error( $value ) { return false; }
    function __( $text, $domain = '' ) { return (string) $text; }
    function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
    function wp_next_scheduled( $hook ) { return $GLOBALS['redis_remote']['next_scheduled']; }
    function wp_schedule_event( $timestamp, $recurrence, $hook ) {
        $GLOBALS['redis_remote']['scheduled'][] = [ $recurrence, $hook ];
        $GLOBALS['redis_remote']['next_scheduled'] = $timestamp;
        return true;
    }

    require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/chat-core.php';

    $failures = [];
    $check = static function ( bool $condition, string $message ) use ( &$failures ): void {
        if ( ! $condition ) $failures[] = $message;
    };

    // The client: a server on another machine is reached over TLS, and its certificate must match its name.
    $client = iarf_get_redis();
    $check( $client instanceof Predis\Client, 'a Redis server on another machine gets a client' );
    $made = Predis\Client::$made[0] ?? [];
    $check( 'tls' === ( $made['scheme'] ?? null ), 'a Redis server on another machine is reached over TLS' );
    $check(
        true === ( $made['ssl']['verify_peer'] ?? null ) && true === ( $made['ssl']['verify_peer_name'] ?? null ),
        'the certificate of a Redis server on another machine is verified'
    );
    $check(
        'redis.example.test' === ( $made['host'] ?? null ) && 6380 === ( $made['port'] ?? null ) && 2 === ( $made['database'] ?? null ),
        'the host, port and database of the configuration are passed to the client'
    );

    // Host names and addresses are accepted; anything that is not one is refused before a connection is attempted.
    if ( function_exists( 'iarf_socket_redis_host_valid' ) ) {
        foreach ( [ 'redis.example.test', '10.0.0.5', '2001:db8::1', '127.0.0.1', 'localhost' ] as $host ) {
            $check( iarf_socket_redis_host_valid( $host ), "the host $host is accepted" );
        }
        foreach ( [ 'bad host!', 'http://redis.example.test', 'redis.example.test:6379', '-bad.example.test', 'a..example.test' ] as $host ) {
            $check( ! iarf_socket_redis_host_valid( $host ), "the host $host is refused" );
        }
    } else {
        $failures[] = 'the host rules exist';
    }

    if ( function_exists( 'iarf_socket_redis_status' ) ) {
        // A server that accepts the connection is ready: Site Health is good and nothing is written.
        $ready = iarf_socket_redis_status();
        $check( 'ready' === $ready['state'], 'a server that accepts the connection is ready' );
        $health = iarf_socket_redis_site_health();
        $check( 'good' === $health['status'], 'Site Health is good while the server accepts the connection' );

        $written = [];
        iarf_socket_redis_hourly_log( static function ( $line ) use ( &$written ) { $written[] = $line; } );
        $check( [] === $written, 'the hourly check writes nothing while the server works' );

        // A server that refuses the connection: Site Health is critical and the hourly check writes one line.
        Predis\Client::$refuse = true;
        $refused = iarf_socket_redis_status();
        $check( 'unreachable' === $refused['state'] && str_contains( $refused['message'], 'did not accept' ), 'a refused connection is reported as unreachable' );
        $health = iarf_socket_redis_site_health();
        $check( 'critical' === $health['status'], 'Site Health is critical while the server refuses the connection' );
        $check( str_contains( $health['description'], 'did not accept' ), 'the Site Health description says why' );

        $written = [];
        iarf_socket_redis_hourly_log( static function ( $line ) use ( &$written ) { $written[] = $line; } );
        $check( 1 === count( $written ) && str_contains( $written[0], 'iarf-network: live chat updates' ), 'the hourly check writes one line while the server refuses the connection' );
        Predis\Client::$refuse = false;

        // The hourly check is scheduled once, when it is missing.
        $GLOBALS['redis_remote']['next_scheduled'] = false;
        iarf_socket_redis_schedule_hourly();
        iarf_socket_redis_schedule_hourly();
        $check( 1 === count( $GLOBALS['redis_remote']['scheduled'] ) && [ 'hourly', 'iarf_socket_redis_hourly' ] === $GLOBALS['redis_remote']['scheduled'][0], 'the hourly check is scheduled once' );
    } else {
        $failures[] = 'the live updates status exists';
    }

    if ( $failures ) {
        fwrite( STDERR, "Chat Redis remote TLS test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
        exit( 1 );
    }
    echo "Chat Redis remote TLS test passed.\n";
}
