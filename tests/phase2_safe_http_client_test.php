<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ): string { return trim( strip_tags( (string) $value ) ); }

if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) { return $value; }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url( string $path = '', ?string $scheme = null ): string { return 'https://example.test' . $path; }
}
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-safe-http-client.php';

function phase2_http_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['phase2_http_passes'] = $passes;
}

$dns = [
    'example.test' => [ '93.184.216.34' ],
    'cdn.example.test' => [ '93.184.216.35' ],
    'redirect.test' => [ '93.184.216.36' ],
    'private.test' => [ '10.0.0.8' ],
    'mixed.test' => [ '93.184.216.34', '127.0.0.1' ],
    'v6-private.test' => [ 'fd00::1' ],
    'cgnat.test' => [ '100.64.0.1' ],
    'protocol.test' => [ '192.0.0.1' ],
    'benchmark.test' => [ '198.18.0.1' ],
    'multicast.test' => [ '224.0.0.1' ],
    'documentation-v6.test' => [ '2001:db8::1' ],
    'mapped-v6.test' => [ '::ffff:93.184.216.34' ],
    'nat64.test' => [ '64:ff9b::5db8:d822' ],
    'rebind.test' => [ '93.184.216.37' ],
];
$dns_calls = [];
$transport_calls = [];
$responses = [];
$cache = [];
$metrics = [];

$resolver = static function( string $host ) use ( &$dns, &$dns_calls ) {
    $dns_calls[] = $host;
    return $dns[$host] ?? [];
};
$transport = static function( string $url, array $addresses, array $options ) use ( &$responses, &$transport_calls ) {
    $transport_calls[] = compact( 'url', 'addresses', 'options' );
    return $responses[$url] ?? [
        'status' => 200,
        'headers' => [ 'content-type' => 'text/html; charset=UTF-8' ],
        'body' => '<html><head><title>Fixture title</title></head></html>',
        'duration_ms' => 12,
    ];
};
$cache_get = static fn( string $key ) => $GLOBALS['phase2_http_cache'][$key] ?? null;
$cache_set = static function( string $key, array $value, int $ttl ): bool {
    $GLOBALS['phase2_http_cache'][$key] = $value;
    return true;
};
$metric = static function( array $event ) use ( &$metrics ): void { $metrics[] = $event; };
$GLOBALS['phase2_http_cache'] =& $cache;

$client = new IARF_Safe_HTTP_Client( $resolver, $transport, $cache_get, $cache_set, $metric );

foreach ( [
    'file:///etc/passwd',
    'http://127.0.0.1/',
    'http://[::1]/',
    'http://2130706433/',
    'http://0x7f000001/',
    'https://user:pass@example.test/',
    'https://example.test:444/',
    "https://example.test/\r\nX-Test: injected",
    'https:\\example.test\\path',
    'https://private.test/',
    'https://mixed.test/',
    'https://v6-private.test/',
    'https://cgnat.test/',
    'https://protocol.test/',
    'https://benchmark.test/',
    'https://multicast.test/',
    'https://documentation-v6.test/',
    'https://mapped-v6.test/',
    'https://nat64.test/',
] as $unsafe ) {
    phase2_http_assert( is_wp_error( $client->normalize( $unsafe ) ), "unsafe URL is rejected: {$unsafe}" );
}
phase2_http_assert( $transport_calls === [], 'rejected URLs cause no transport call' );

$normalized = $client->normalize( 'HTTPS://EXAMPLE.TEST:443/a/../article#fragment' );
phase2_http_assert( $normalized === 'https://example.test/article', 'canonical URL removes default port, dot segments, case, and fragment' );

$responses['https://example.test/start'] = [
    'status' => 302,
    'headers' => [ 'location' => 'https://cdn.example.test/final' ],
    'body' => '',
    'duration_ms' => 4,
];
$responses['https://cdn.example.test/final'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'text/html', 'content-length' => '95' ],
    'body' => '<html><head><title>Redirected</title><meta name="description" content="Safe"></head></html>',
    'duration_ms' => 7,
];
$result = $client->get_link_preview( 'https://example.test/start' );
phase2_http_assert( ! is_wp_error( $result ) && $result['title'] === 'Redirected', 'validated redirect returns bounded metadata' );
phase2_http_assert( count( $transport_calls ) === 2, 'redirects are followed manually one hop at a time' );
phase2_http_assert(
    $transport_calls[0]['addresses'] === [ '93.184.216.34' ]
        && $transport_calls[1]['addresses'] === [ '93.184.216.35' ],
    'each hop receives newly validated DNS addresses for transport pinning'
);
phase2_http_assert(
    $transport_calls[0]['options']['redirection'] === 0
        && $transport_calls[0]['options']['maximum_bytes'] === 262144,
    'the transport receives strict redirect and decompressed-byte limits'
);

$before = count( $transport_calls );
$cached = $client->get_link_preview( 'HTTPS://EXAMPLE.TEST:443/start#other' );
phase2_http_assert( $cached === $result && count( $transport_calls ) === $before, 'canonical cache keys coalesce equivalent URLs' );

$responses['https://redirect.test/private'] = [
    'status' => 302,
    'headers' => [ 'location' => 'https://private.test/admin' ],
    'body' => '',
];
$result = $client->get_link_preview( 'https://redirect.test/private' );
phase2_http_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'unsafe_url',
    'a redirect to a private network is denied before the second request'
);

$responses['https://redirect.test/rebind'] = [
    'status' => 302,
    'headers' => [ 'location' => 'https://rebind.test/final' ],
    'body' => '',
];
$dns['rebind.test'] = [ '127.0.0.1' ];
$result = $client->get_link_preview( 'https://redirect.test/rebind' );
phase2_http_assert( is_wp_error( $result ), 'DNS rebinding to a reserved address fails closed on the redirected hop' );

$responses['https://example.test/binary'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'application/octet-stream' ],
    'body' => 'binary',
];
$result = $client->get_link_preview( 'https://example.test/binary' );
phase2_http_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'link_preview_not_html',
    'unexpected response content types are rejected'
);

$responses['https://example.test/large'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'text/html', 'content-length' => '999999' ],
    'body' => '<html><head><title>Large prefix title</title></head></html>',
    'duration_ms' => 9,
];
$result = $client->get_link_preview( 'https://example.test/large' );
phase2_http_assert(
    ! is_wp_error( $result ) && $result['title'] === 'Large prefix title',
    'preview keeps bounded prefix despite large declared Content-Length'
);
$large_call = end( $transport_calls );
phase2_http_assert(
    is_array( $large_call )
        && ( $large_call['options']['allow_truncated_preview'] ?? false ) === true
        && (int) $large_call['options']['maximum_bytes'] === 262144,
    'preview transport requests bounded-prefix truncation mode with strict cap'
);

$responses['https://example.test/large-truncated'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'text/html', 'content-length' => '999999' ],
    'body' => '<html><head><title>Truncated prefix</title></head></html>',
    'duration_ms' => 9,
    'truncated' => true,
];
$result = $client->get_link_preview( 'https://example.test/large-truncated' );
phase2_http_assert(
    ! is_wp_error( $result ) && $result['title'] === 'Truncated prefix',
    'preview accepts deliberately truncated bounded prefix from transport'
);

$responses['https://example.test/oversize-body'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'text/html' ],
    'body' => str_repeat( 'x', 262145 ),
    'duration_ms' => 9,
];
$result = $client->get_link_preview( 'https://example.test/oversize-body' );
phase2_http_assert(
    is_wp_error( $result ) && $result->get_error_code() === 'link_preview_too_large',
    'misbehaving transports returning over-cap bodies are still rejected'
);

// Deterministic bounded-prefix byte handling (mirrors cURL write callback).
$prefix_body = '';
$append_result = IARF_Safe_HTTP_Client::append_bounded_prefix( $prefix_body, 'abc', 5 );
phase2_http_assert(
    $append_result['truncated'] === false && $prefix_body === 'abc',
    'bounded prefix appends in-cap chunks without truncation'
);
$append_result = IARF_Safe_HTTP_Client::append_bounded_prefix( $prefix_body, 'defg', 5 );
phase2_http_assert(
    $append_result['truncated'] === true && $prefix_body === 'abcde' && strlen( $prefix_body ) === 5,
    'bounded prefix keeps at most the byte cap and flags truncation'
);
$append_result = IARF_Safe_HTTP_Client::append_bounded_prefix( $prefix_body, 'z', 5 );
phase2_http_assert(
    $append_result['truncated'] === true && $prefix_body === 'abcde',
    'bounded prefix at cap appends nothing further'
);

$responses['https://example.test/media'] = [
    'status' => 302,
    'headers' => [ 'location' => 'https://cdn.example.test/photo.jpg' ],
    'body' => '',
    'duration_ms' => 3,
];
$responses['https://cdn.example.test/photo.jpg'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'image/jpeg', 'content-length' => '8' ],
    'body' => 'JPEGDATA',
    'duration_ms' => 5,
];
$resource = $client->get_public_resource( 'https://example.test/media', [
    'maximum_bytes' => 16,
    'content_types' => [ 'image/*', 'video/*' ],
] );
phase2_http_assert(
    ! is_wp_error( $resource )
        && $resource['body'] === 'JPEGDATA'
        && $resource['content_type'] === 'image/jpeg'
        && $resource['url'] === 'https://cdn.example.test/photo.jpg',
    'bounded public-resource fetches revalidate redirects and return typed bytes'
);

$responses['https://example.test/media-too-large'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'image/jpeg', 'content-length' => '17' ],
    'body' => 'short-fixture',
];
$resource = $client->get_public_resource( 'https://example.test/media-too-large', [
    'maximum_bytes' => 16,
    'content_types' => [ 'image/*' ],
] );
phase2_http_assert(
    is_wp_error( $resource ) && $resource->get_error_code() === 'safe_http_response_too_large',
    'public-resource downloads reject declared sizes before accepting a body'
);

$responses['https://example.test/media-wrong-type'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'text/html' ],
    'body' => '<html></html>',
];
$resource = $client->get_public_resource( 'https://example.test/media-wrong-type', [
    'maximum_bytes' => 32,
    'content_types' => [ 'image/*' ],
] );
phase2_http_assert(
    is_wp_error( $resource ) && $resource->get_error_code() === 'safe_http_content_type_rejected',
    'public-resource downloads enforce a trusted content-type allowlist'
);

$responses['https://example.test/media-body-too-large'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'image/jpeg' ],
    'body' => '12345678901234567',
];
$resource = $client->get_public_resource( 'https://example.test/media-body-too-large', [
    'maximum_bytes' => 16,
    'content_types' => [ 'image/*' ],
] );
phase2_http_assert(
    is_wp_error( $resource ) && $resource->get_error_code() === 'safe_http_response_too_large',
    'public-resource downloads still reject over-cap bodies exactly as before'
);
$media_call = end( $transport_calls );
phase2_http_assert(
    is_array( $media_call ) && empty( $media_call['options']['allow_truncated_preview'] ),
    'generic resource transport never opts into preview truncation'
);

phase2_http_assert(
    $metrics !== []
        && ! str_contains( json_encode( $metrics ), '/start' )
        && ! str_contains( json_encode( $metrics ), 'example.test' ),
    'metrics contain result/timing classes without full hosts or paths'
);

$client_source = (string) file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-safe-http-client.php'
);
phase2_http_assert(
    str_contains( $client_source, "\$options['content_types']" )
        && preg_match( '/Accept:\\s*[\'"]?\\s*\\.\\s*implode\\s*\\(/', $client_source ) === 1,
    'the cURL transport advertises the caller content-type allowlist'
);

// An encoded address in the query string is ordinary; an encoded path step is not.
foreach ( [
    'https://example.test/image?url=https%3A%2F%2Fimages.example.test%2Fa.jpg&w=640',
    'https://example.test/login?next=%2Fpages%2F..%2Fnews',
] as $encoded_query ) {
    phase2_http_assert( $client->normalize( $encoded_query ) === $encoded_query, "an encoded query string is kept as it is: {$encoded_query}" );
}
foreach ( [
    'https://example.test/files%2Fsecret?a=1',
    'https://example.test/%2e%2e/secret',
    'https://example.test%2Fother.test/a',
    'https://example.test/a?next=%0d%0aX-Header:1',
    'https://example.test/a?next=%5Cother.test',
] as $encoded_step ) {
    phase2_http_assert( is_wp_error( $client->normalize( $encoded_step ) ), "an encoded path step, line break or backslash is refused: {$encoded_step}" );
}
$responses['https://example.test/encoded-redirect'] = [ 'status' => 302, 'headers' => [ 'location' => '/consent?return=https%3A%2F%2Fexample.test%2Farticle' ], 'body' => '', 'duration_ms' => 1 ];
$responses['https://example.test/consent?return=https%3A%2F%2Fexample.test%2Farticle'] = [
    'status'      => 200,
    'headers'     => [ 'content-type' => 'text/html' ],
    'body'        => '<title>Kept</title><meta property="og:image" content="/_next/image?url=%2Fcover.jpg&amp;w=1200">',
    'duration_ms' => 1,
];
$encoded_redirect = $client->get_link_preview( 'https://example.test/encoded-redirect' );
phase2_http_assert(
    ! is_wp_error( $encoded_redirect ) && 'Kept' === $encoded_redirect['title'] && str_contains( $encoded_redirect['image'], '/_next/image?url=%2Fcover.jpg' ),
    'a redirect and a preview image may carry an encoded address in the query string'
);

// Every checked address is tried: nothing listens on 127.0.0.9, the server is on 127.0.0.1.
$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
$port = (int) substr( strrchr( (string) stream_socket_get_name( $probe, false ), ':' ), 1 );
fclose( $probe );
$root = sys_get_temp_dir() . '/iarf-safe-http-' . getmypid();
mkdir( $root );
file_put_contents( $root . '/page.html', 'reached' );
$server = proc_open( [ PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root ], [ [ 'file', '/dev/null', 'r' ], [ 'file', '/dev/null', 'w' ], [ 'file', '/dev/null', 'w' ] ], $pipes );
for ( $wait = 0; $wait < 50 && ! ( $socket = @fsockopen( '127.0.0.1', $port ) ); $wait++ ) usleep( 100000 );
if ( ! empty( $socket ) ) fclose( $socket );
$reached = $client->curl_transport( "http://two-addresses.test:{$port}/page.html", [ '127.0.0.1', '127.0.0.9' ], [] );
$refused = $client->curl_transport( "http://two-addresses.test:{$port}/page.html", [ '127.0.0.9' ], [] );
proc_terminate( $server );
proc_close( $server );
unlink( $root . '/page.html' );
rmdir( $root );
phase2_http_assert( ! is_wp_error( $reached ) && 'reached' === $reached['body'], 'a second address is tried when one refuses the connection' );
phase2_http_assert( is_wp_error( $refused ), 'only the addresses given are tried' );

echo 'Phase 2 safe-HTTP client tests passed (' . (int) $GLOBALS['phase2_http_passes'] . " assertions).\n";
