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

function policy_order_fail( string $message ): void {
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
    exit( 1 );
}

function policy_order_assert( bool $condition, string $message ): void {
    if ( ! $condition ) policy_order_fail( $message );
}

$open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">';
$checks = 0;

// A dark-mode block must not replace the light value: the policy drops the @media block,
// so the only declaration left is the light one.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '<style>:root{--bg:#fff}@media (prefers-color-scheme:dark){:root{--bg:#000}}</style><rect fill="var(--bg)" width="10" height="10"/></svg>' );
policy_order_assert( ! is_wp_error( $result ), 'A light value with a dark-mode block is accepted.' );
policy_order_assert( str_contains( (string) $result['svg'], 'fill="#fff"' ) && ! str_contains( (string) $result['svg'], '#000' ), 'A dark-mode block does not replace the light value.' );
$checks += 2;

// A custom property declared inside an @keyframes block is removed with the block, so it is not
// a refusal of a document that uses the light token next to it.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '<style>:root{--accent:#246fbd}@keyframes pulse{from{--t:0}to{--t:1}}</style><rect fill="var(--accent)" width="10" height="10"/></svg>' );
policy_order_assert( ! is_wp_error( $result ) && str_contains( (string) $result['svg'], 'fill="#246fbd"' ), 'A keyframe token inside an @keyframes block does not refuse the document.' );
$checks++;

// Data attributes are removed by the policy, so a value in one that looks like a variable
// reference is not resolved and refused.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '<rect data-note="var(--missing" fill="red" width="10" height="10"/></svg>' );
policy_order_assert( ! is_wp_error( $result ) && ! str_contains( (string) $result['svg'], 'data-note' ), 'A data attribute with var( in it is dropped, not refused.' );
$checks++;

// The last step is the policy: a value that resolves to an external reference is removed.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '<style>:root{--ref:url(http://evil.example/a.svg#b)}</style><rect fill="var(--ref)" width="10" height="10"/></svg>' );
policy_order_assert( is_wp_error( $result ) || ! str_contains( (string) $result['svg'], 'evil.example' ), 'A resolved value with an external reference never reaches storage.' );
$checks++;

echo "SVG policy order tests passed ({$checks} assertions).\n";
