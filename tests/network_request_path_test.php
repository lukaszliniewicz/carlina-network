<?php
/** The request path keeps percent-encoded characters, so a non-Latin address survives routing and login redirects. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
// A root site: its home path is empty, so the request path is the raw path.
function home_url( $path = '', $scheme = null ) { return 'https://example.test' . ( '' === $path ? '/' : $path ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/course-equivalents.php';

function request_path_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$_SERVER['REQUEST_URI'] = '/network/groups/%D0%BF%D1%80%D0%B0%D0%B2%D0%BE/tasks/?view=list';
request_path_check(
    '/network/groups/%D0%BF%D1%80%D0%B0%D0%B2%D0%BE/tasks/' === iarf_network_request_path(),
    'the request path keeps its percent-encoded characters and drops the query'
);

$_SERVER['REQUEST_URI'] = '/de/network/courses/M%C3%BCller-Kurs/';
request_path_check(
    '/de/network/courses/M%C3%BCller-Kurs/' === iarf_network_request_path(),
    'a percent-encoded course address is kept as sent'
);

unset( $_SERVER['REQUEST_URI'] );
request_path_check( '' === iarf_network_request_path(), 'a request without a path gives an empty path' );

echo "Network request path tests passed.\n";
