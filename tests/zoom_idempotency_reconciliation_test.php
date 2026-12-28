<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function get_option( string $key ): string { return 'configured'; }
function iarf_get_config_secret( string $key ): string { return 'secret'; }
function get_transient( string $key ): string { return 'access-token'; }
function set_transient( mixed ...$args ): void {}
function delete_transient( mixed ...$args ): void {}
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }

$GLOBALS['zoom_reconciliation_responses'] = [];
$GLOBALS['zoom_reconciliation_urls'] = [];
function wp_remote_get( string $url, array $args = [] ): array|WP_Error {
    $GLOBALS['zoom_reconciliation_urls'][] = $url;
    return array_shift( $GLOBALS['zoom_reconciliation_responses'] ) ?? new WP_Error( 'missing_fixture', 'Missing response fixture.' );
}
function wp_remote_retrieve_response_code( array $response ): int { return (int) ( $response['status'] ?? 0 ); }
function wp_remote_retrieve_body( array $response ): string { return (string) ( $response['body'] ?? '' ); }

function zoom_reconciliation_response( array $body, int $status = 200 ): array {
    return [ 'status' => $status, 'body' => json_encode( $body ) ];
}
function zoom_reconciliation_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Zoom reconciliation test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';

$service = new IARF_LMS_Zoom_Service();
$key = str_repeat( 'a', 64 );
$marker = 'IARF-PUBLISH:' . $key;
$GLOBALS['zoom_reconciliation_responses'] = [
    zoom_reconciliation_response( [
        'meetings' => [],
        'next_page_token' => 'page-two',
    ] ),
    zoom_reconciliation_response( [
        'meetings' => [ [ 'id' => '987654321', 'agenda' => $marker ] ],
        'next_page_token' => '',
    ] ),
    zoom_reconciliation_response( [
        'id' => '987654321',
        'agenda' => $marker,
        'join_url' => 'https://zoom.example/join',
        'start_url' => 'https://zoom.example/start',
        'password' => '1234',
    ] ),
];
$GLOBALS['zoom_reconciliation_urls'] = [];
$adopted = $service->find_meeting_by_idempotency_key( $key );
zoom_reconciliation_assert(
    is_array( $adopted )
        && '987654321' === ( $adopted['id'] ?? '' )
        && 3 === count( $GLOBALS['zoom_reconciliation_urls'] )
        && str_contains( $GLOBALS['zoom_reconciliation_urls'][1], 'next_page_token=page-two' )
        && str_ends_with( $GLOBALS['zoom_reconciliation_urls'][2], '/meetings/987654321' ),
    'lookup must exhaust pagination and verify the authoritative matched resource'
);

$GLOBALS['zoom_reconciliation_responses'] = [ [ 'status' => 200, 'body' => '<html>not json</html>' ] ];
$invalid = $service->find_meeting_by_idempotency_key( $key );
zoom_reconciliation_assert(
    is_wp_error( $invalid )
        && 'zoom_idempotency_lookup_invalid_response' === $invalid->get_error_code()
        && true === ( $invalid->get_error_data()['retryable'] ?? false ),
    'a malformed successful list response must fail closed and remain retryable'
);

$GLOBALS['zoom_reconciliation_responses'] = [
    zoom_reconciliation_response( [
        'meetings' => [
            [ 'id' => '111', 'agenda' => $marker ],
            [ 'id' => '222', 'agenda' => $marker ],
        ],
        'next_page_token' => '',
    ] ),
];
$ambiguous = $service->find_meeting_by_idempotency_key( $key );
zoom_reconciliation_assert(
    is_wp_error( $ambiguous )
        && 'zoom_idempotency_lookup_ambiguous' === $ambiguous->get_error_code()
        && false === ( $ambiguous->get_error_data()['retryable'] ?? true ),
    'multiple exact marker matches must never be adopted arbitrarily'
);

echo "Zoom idempotency reconciliation test passed.\n";
