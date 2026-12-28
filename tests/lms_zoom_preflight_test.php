<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
    private string $code;
    private string $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

$GLOBALS['zoom_test_options'] = [];
$GLOBALS['zoom_test_secret'] = '';
$GLOBALS['zoom_test_response'] = null;

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $key ) { return $GLOBALS['zoom_test_options'][$key] ?? ''; }
function iarf_get_config_secret( $key ) { return $GLOBALS['zoom_test_secret']; }
function get_transient( $key ) { return false; }
function set_transient( $key, $value, $ttl ) { return true; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_remote_post( $url, $args ) { return $GLOBALS['zoom_test_response']; }
function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) ? (int) ( $response['status'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $response ) { return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : ''; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';

function assert_zoom_preflight( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS Zoom preflight test failed: {$message}\n" );
        exit( 1 );
    }
}

$missing = ( new IARF_LMS_Zoom_Service() )->preflight();
assert_zoom_preflight( is_wp_error( $missing ) && $missing->get_error_code() === 'zoom_auth_required', 'missing credentials were not classified canonically' );
assert_zoom_preflight( $missing->get_error_data()['retryable'] === false, 'missing credentials were marked retryable' );
assert_zoom_preflight( ! empty( $missing->get_error_data()['remediation'] ), 'missing credentials did not include remediation' );

$GLOBALS['zoom_test_options'] = [
    'iarf_zoom_account_id' => 'account',
    'iarf_zoom_client_id' => 'client',
];
$GLOBALS['zoom_test_secret'] = 'secret';
$GLOBALS['zoom_test_response'] = [
    'status' => 400,
    'body' => json_encode( [ 'error' => 'invalid_client' ] ),
];
$invalid = ( new IARF_LMS_Zoom_Service() )->preflight();
assert_zoom_preflight( is_wp_error( $invalid ) && $invalid->get_error_code() === 'zoom_auth_required', 'provider credential rejection was not classified canonically' );
assert_zoom_preflight( $invalid->get_error_data()['source_code'] === 'zoom_auth_failed' && $invalid->get_error_data()['retryable'] === false, 'provider credential rejection retained incorrect retry semantics' );

$GLOBALS['zoom_test_response'] = new WP_Error( 'http_request_failed', 'Network unavailable.' );
$unavailable = ( new IARF_LMS_Zoom_Service() )->preflight();
assert_zoom_preflight( is_wp_error( $unavailable ) && $unavailable->get_error_code() === 'zoom_preflight_unavailable', 'transport outage was misclassified as an authentication failure' );
assert_zoom_preflight( $unavailable->get_error_data()['retryable'] === true, 'transport outage was marked non-retryable' );

echo "LMS Zoom preflight test passed.\n";
