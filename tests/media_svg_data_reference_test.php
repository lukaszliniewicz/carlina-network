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

function data_reference_fail( string $message ): void {
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
    exit( 1 );
}

function data_reference_assert( bool $condition, string $message ): void {
    if ( ! $condition ) data_reference_fail( $message );
}

$open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"';
$payload = base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1" fill="red"/></svg>' );
$checks = 0;

// A space inside the type of a data address is refused. The renderer does not strip it, so
// "image/jpe g" is a different type there from the type that this check reads.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '><image href="data:image/jpe g;base64,' . $payload . '" width="10" height="10"/></svg>' );
data_reference_assert( is_wp_error( $result ) || ! str_contains( (string) $result['svg'], 'jpe g' ), 'A data address with a space in its type is refused.' );
$checks++;

$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '><image href="data:image/jpe&#x9;g;base64,' . $payload . '" width="10" height="10"/></svg>' );
data_reference_assert( is_wp_error( $result ) || ! str_contains( (string) $result['svg'], 'jpe' ), 'A data address with a tab in its type is refused.' );
$checks++;

// A data address with no whitespace before its comma is still read as an image.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '><image href="data:image/png;base64,' . $payload . '" width="10" height="10"/></svg>' );
data_reference_assert( ! is_wp_error( $result ) && str_contains( (string) $result['svg'], 'data:image/png;base64,' ), 'A data address with a plain PNG type is kept.' );
$checks++;

echo "SVG data reference tests passed ({$checks} assertions).\n";
