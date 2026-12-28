<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
}

$GLOBALS['safe_http_transport_calls'] = [];
$GLOBALS['safe_http_response'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'text/html; charset=UTF-8' ],
    'body' => '<html><head><title>Fixture &amp; title</title><meta property="og:description" content="Fixture description"><meta property="og:image" content="https://cdn.example.test/image.jpg"></head></html>',
    'duration_ms' => 12,
];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function esc_url_raw( $url, $protocols = null ): string {
    if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) return '';
    $scheme = parse_url( $url, PHP_URL_SCHEME );
    if ( is_array( $protocols ) && ! in_array( $scheme, $protocols, true ) ) return '';
    return (string) $url;
}
function wp_http_validate_url( $url ): bool {
    $host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
    if ( in_array( $host, [ 'localhost', '127.0.0.1', '169.254.169.254' ], true ) ) return false;
    return ! str_ends_with( $host, '.internal' );
}
function iarf_safe_http_resolve_host( $host ) {
    if ( $host === 'rebinding.test' ) return new WP_Error( 'unsafe_url' );
    return [ '203.0.113.10' ];
}
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function rest_ensure_response( $value ) { return $value; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-safe-http-client.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/safe-http-core.php';

function safe_http_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

foreach ( [
    'file:///etc/passwd',
    'http://127.0.0.1/admin',
    'http://169.254.169.254/latest/meta-data',
    'https://rebinding.test/',
    'https://user:password@example.test/',
] as $unsafe_url ) {
    safe_http_assert( is_wp_error( iarf_normalize_public_http_url( $unsafe_url ) ), "unsafe URL is rejected: {$unsafe_url}" );
}
safe_http_assert( $GLOBALS['safe_http_transport_calls'] === [], 'unsafe URLs cause no outbound request' );

$unavailable = iarf_get_safe_link_preview( 'https://example.test/article' );
safe_http_assert( is_wp_error( $unavailable ) && $unavailable->get_error_code() === 'safe_http_unavailable', 'link previews fail closed without the safe client' );
safe_http_assert( $GLOBALS['safe_http_transport_calls'] === [], 'without the safe client no outbound request is made' );

$cache = [];
$transport = static function( string $url, array $addresses, array $options ) {
    $GLOBALS['safe_http_transport_calls'][] = [ $url, $addresses, $options ];
    return $GLOBALS['safe_http_response'];
};
$GLOBALS['iarf_safe_http_client'] = new IARF_Safe_HTTP_Client(
    static fn( string $host ): array => [ '93.184.216.34' ],
    $transport,
    static function( string $key ) use ( &$cache ) {
        return $cache[ $key ] ?? null;
    },
    static function( string $key, array $value, int $ttl ) use ( &$cache ): bool {
        $cache[ $key ] = $value;
        return true;
    },
    static function( array $event ): void {}
);

$preview = iarf_get_safe_link_preview( 'https://example.test/article' );
safe_http_assert( ! is_wp_error( $preview ), 'public HTML URL is fetched through the safe client' );
safe_http_assert( count( $GLOBALS['safe_http_transport_calls'] ) === 1, 'one bounded outbound request is made' );
safe_http_assert( $preview['title'] === 'Fixture & title', 'title metadata is decoded and sanitized' );
safe_http_assert( $preview['domain'] === 'example.test', 'response exposes a normalized domain' );

$cached = iarf_get_safe_link_preview( 'https://example.test/article' );
safe_http_assert( $cached === $preview && count( $GLOBALS['safe_http_transport_calls'] ) === 1, 'safe metadata is cached by normalized URL' );

$GLOBALS['safe_http_response'] = [
    'status' => 200,
    'headers' => [ 'content-type' => 'application/octet-stream' ],
    'body' => 'binary',
    'duration_ms' => 12,
];
$not_html = iarf_get_safe_link_preview( 'https://example.test/file' );
safe_http_assert( is_wp_error( $not_html ) && $not_html->get_error_code() === 'link_preview_not_html', 'non-HTML response is rejected' );

echo "Stage 1 safe HTTP tests passed.\n";
