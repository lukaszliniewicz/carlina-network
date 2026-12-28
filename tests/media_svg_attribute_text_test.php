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

function attribute_text_fail( string $message ): void {
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
    exit( 1 );
}

function attribute_text_assert( bool $condition, string $message ): void {
    if ( ! $condition ) attribute_text_fail( $message );
}

/** An entity that is decoded once is text: a second decode would turn it into a url() reference. */
function attribute_text_no_url( $result, string $message ): void {
    attribute_text_assert( is_wp_error( $result ) || ! str_contains( (string) $result['svg'], 'url(' ), $message );
}

$open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"';
$checks = 0;

$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '><rect style="fill:&amp;#x75;rl(http://evil.example/a.svg#b)" width="10" height="10"/></svg>' );
attribute_text_no_url( $result, 'An inline style is stored as written, not decoded a second time.' );
$checks++;

$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . ' style="--a:1;fill:&amp;#x75;rl(http://evil.example/a.svg#b)"><rect fill="var(--a)" width="10" height="10"/></svg>' );
attribute_text_no_url( $result, 'A root style keeps its text when a custom property is removed from it.' );
$checks++;

$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '><style>:root{--e:&amp;#x75;rl(http://evil.example/a.svg#b)}</style><rect fill="var(--e)" width="10" height="10"/></svg>' );
attribute_text_no_url( $result, 'A resolved custom property value is stored as text.' );
$checks++;

// A quote and an ampersand in a font family stay text, so the stored document is still well-formed.
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $open . '><text style="font-family:\'A&amp;B\'" x="1" y="1">x</text></svg>' );
attribute_text_assert( ! is_wp_error( $result ), 'A font family with an ampersand is accepted.' );
$document = new DOMDocument();
attribute_text_assert( true === $document->loadXML( (string) $result['svg'] ), 'A font family with an ampersand is stored as well-formed XML.' );
$text = $document->getElementsByTagName( 'text' )->item( 0 );
attribute_text_assert( $text instanceof DOMElement && "font-family:'A&B'" === $text->getAttribute( 'style' ), 'A font family with an ampersand keeps its value.' );
$checks += 3;

echo "SVG attribute text tests passed ({$checks} assertions).\n";
