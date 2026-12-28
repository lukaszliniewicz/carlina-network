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

function assert_svg_error( string $svg, string $expected_code ): void {
    $result = IARF_Network_Media_SVG_Helper::sanitize_string( $svg );
    if ( ! is_wp_error( $result ) || $result->get_error_code() !== $expected_code ) {
        $actual = is_wp_error( $result ) ? $result->get_error_code() : 'accepted';
        fwrite( STDERR, "Expected SVG error {$expected_code}; received {$actual}.\n" );
        exit( 1 );
    }
}

$safe = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 600" width="800" height="600">
  <defs><marker id="arrow"><path d="M0 0L10 5L0 10z"/></marker></defs>
  <rect width="800" height="600" fill="#fff"/>
  <path d="M50 50L750 550" stroke="#246FBD" marker-end="url(#arrow)"/>
  <text x="60" y="90">Safe diagram</text>
</svg>
SVG;
$result = IARF_Network_Media_SVG_Helper::sanitize_string( $safe );
if ( is_wp_error( $result ) || (int) $result['width'] !== 800 || (int) $result['height'] !== 600 || $result['view_box'] !== '0 0 800 600' ) {
    fwrite( STDERR, "A valid static SVG diagram was not accepted with its dimensions.\n" );
    exit( 1 );
}
if ( stripos( $result['svg'], '<script' ) !== false || stripos( $result['svg'], 'javascript:' ) !== false ) {
    fwrite( STDERR, "Active content survived safe SVG processing.\n" );
    exit( 1 );
}

$css_variables = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80">
  <style>
    svg { --paper: #faf8f2; --ink: #1f1d18; --accent: var(--ink); }
    .label { fill: var(--accent); }
  </style>
  <rect width="120" height="80" fill="var(--paper)"/>
  <text class="label" x="8" y="30">Resolved</text>
  <path d="M8 45H112" stroke="var(--missing, #246FBD)"/>
</svg>
SVG;
$css_result = IARF_Network_Media_SVG_Helper::sanitize_string( $css_variables );
if ( is_wp_error( $css_result )
    || stripos( $css_result['svg'], 'var(' ) !== false
    || strpos( $css_result['svg'], '#faf8f2' ) === false
    || strpos( $css_result['svg'], '#1f1d18' ) === false
    || strpos( $css_result['svg'], '#246FBD' ) === false
) {
    fwrite( STDERR, "Static SVG CSS custom properties were not expanded into renderer-safe literals.\n" );
    exit( 1 );
}

assert_svg_error(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="var(--missing)"/></svg>',
    'svg_unresolved_custom_property'
);
assert_svg_error(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>svg{--a:var(--b);--b:var(--a);}</style><rect width="10" height="10" fill="var(--a)"/></svg>',
    'svg_custom_property_cycle'
);
assert_svg_error(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>.node{--ink:#111}.node{fill:var(--ink)}</style><rect class="node" width="10" height="10"/></svg>',
    'svg_scoped_custom_property'
);

if ( IARF_Network_Media_SVG_Helper::is_supported_resvg_version( '0.8.0' )
    || ! IARF_Network_Media_SVG_Helper::is_supported_resvg_version( '0.44.0' )
) {
    fwrite( STDERR, "The resvg minimum-version policy is incorrect.\n" );
    exit( 1 );
}

$font_families = IARF_Network_Media_SVG_Helper::resvg_font_families();
$font_arguments = IARF_Network_Media_SVG_Helper::resvg_font_arguments();
foreach ( [ 'default', 'sans_serif', 'serif', 'monospace' ] as $font_role ) {
    if ( empty( $font_families[ $font_role ] ) || strpos( $font_arguments, escapeshellarg( $font_families[ $font_role ] ) ) === false ) {
        fwrite( STDERR, "The resvg fallback-font policy is incomplete.\n" );
        exit( 1 );
    }
}

assert_svg_error( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><script>alert(1)</script></svg>', 'svg_active_content' );
assert_svg_error( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><foreignObject><p>HTML</p></foreignObject></svg>', 'svg_foreign_object' );
assert_svg_error( '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><text>&xxe;</text></svg>', 'svg_unsafe_xml' );
assert_svg_error( '<evil:svg xmlns:evil="https://example.test/not-svg" viewBox="0 0 10 10"/>', 'svg_parse_failed' );
assert_svg_error( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" width="1000000" height="10"/>', 'svg_invalid_dimensions' );

// Diagram labels are text, not event handlers: a word that starts with "on" and is followed by "=" is accepted.
$labelled = IARF_Network_Media_SVG_Helper::sanitize_string(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100" width="200" height="100">'
    . '<text x="10" y="30">Phase one = planning</text><text x="10" y="60">on = yes</text></svg>'
);
if ( is_wp_error( $labelled ) || strpos( $labelled['svg'], 'Phase one = planning' ) === false || strpos( $labelled['svg'], 'on = yes' ) === false ) {
    fwrite( STDERR, "A diagram label with \"on =\" text was refused or altered.\n" );
    exit( 1 );
}
// Event handlers on a start tag are still refused, also after a quoted value that contains ">".
assert_svg_error( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" onload="alert(1)"/>', 'svg_active_content' );
assert_svg_error( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect title="a > b" onclick="alert(1)" width="5" height="5"/></svg>', 'svg_active_content' );

$remote = IARF_Network_Media_SVG_Helper::sanitize_string(
    '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 20 20"><image href="https://example.test/pixel.png" xlink:href="https://example.test/pixel-alias.png" width="20" height="20"/><image HREF="https://example.test/case.png" width="20" height="20"/><a href="https://example.test/"><text x="1" y="10">link</text></a></svg>'
);
if ( is_wp_error( $remote ) || stripos( $remote['svg'], 'https://example.test' ) !== false ) {
    fwrite( STDERR, "Remote SVG references were not removed.\n" );
    exit( 1 );
}

$encoded_active = IARF_Network_Media_SVG_Helper::sanitize_string(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><a href="java&#x73;cript:alert(1)"><text x="1" y="10">unsafe</text></a><rect width="20" height="20" fill="url(https://example.test/fill.svg#paint)"/></svg>'
);
if ( is_wp_error( $encoded_active )
    || stripos( $encoded_active['svg'], 'javascript:' ) !== false
    || stripos( $encoded_active['svg'], 'https://example.test' ) !== false
) {
    fwrite( STDERR, "Encoded active or remote SVG attributes survived sanitization.\n" );
    exit( 1 );
}

$xml_base = IARF_Network_Media_SVG_Helper::sanitize_string(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" xml:base="https://example.test/"><defs><path id="shape" d="M0 0h10v10z"/></defs><use href="#shape"/></svg>'
);
if ( is_wp_error( $xml_base ) || stripos( $xml_base['svg'], 'xml:base' ) !== false || stripos( $xml_base['svg'], 'https://example.test' ) !== false ) {
    fwrite( STDERR, "SVG XML base references were not removed: " . ( is_wp_error( $xml_base ) ? $xml_base->get_error_code() : $xml_base['svg'] ) . "\n" );
    exit( 1 );
}

$animated = IARF_Network_Media_SVG_Helper::sanitize_string(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><circle cx="10" cy="10" r="5"><animate attributeName="r" from="1" to="9" dur="1s"/></circle></svg>'
);
if ( is_wp_error( $animated ) || stripos( $animated['svg'], '<animate' ) !== false ) {
    fwrite( STDERR, "SVG animation was not reduced to static content.\n" );
    exit( 1 );
}

$temp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iarf-svg-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $temp_dir, 0700 ) && ! is_dir( $temp_dir ) ) {
    fwrite( STDERR, "Could not create the SVG helper test directory.\n" );
    exit( 1 );
}

$write_test_png = static function( string $path, int $width, int $height, bool $varied ): void {
    $chunk = static function( string $type, string $data ): string {
        return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
    };
    $raw = '';
    for ( $y = 0; $y < $height; $y++ ) {
        $raw .= "\x00";
        for ( $x = 0; $x < $width; $x++ ) {
            $value = $varied && ( ( $x + $y ) % 2 ) ? 255 : 0;
            $raw .= chr( $value ) . chr( $value ) . chr( $value );
        }
    }
    $png = "\x89PNG\r\n\x1a\n"
        . $chunk( 'IHDR', pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 ) )
        . $chunk( 'IDAT', gzcompress( $raw, 9 ) )
        . $chunk( 'IEND', '' );
    file_put_contents( $path, $png );
};
$complex_svg = '<svg><rect/><rect/><path/><text>Diagram</text></svg>';
$uniform_png = $temp_dir . DIRECTORY_SEPARATOR . 'uniform.png';
$varied_png = $temp_dir . DIRECTORY_SEPARATOR . 'varied.png';
$write_test_png( $uniform_png, 64, 64, false );
$write_test_png( $varied_png, 64, 64, true );
$uniform_result = IARF_Network_Media_SVG_Helper::validate_rasterized_png( $uniform_png, $complex_svg );
$varied_result = IARF_Network_Media_SVG_Helper::validate_rasterized_png( $varied_png, $complex_svg );
if ( ! is_wp_error( $uniform_result ) || $uniform_result->get_error_code() !== 'svg_raster_near_uniform' || true !== $varied_result ) {
    fwrite( STDERR, "The SVG raster quality gate did not distinguish a uniform failure from varied output.\n" );
    exit( 1 );
}
$upload_path = $temp_dir . DIRECTORY_SEPARATOR . 'diagram.svg';
file_put_contents( $upload_path, $animated['svg'] );
$upload_result = IARF_Network_Media_SVG_Helper::sanitize_upload( $upload_path );
$stored_svg = file_get_contents( $upload_path );
if ( is_wp_error( $upload_result ) || ! is_string( $stored_svg ) || stripos( $stored_svg, '<svg' ) === false ) {
    fwrite( STDERR, "SVG upload sanitization did not replace the temporary upload with safe SVG.\n" );
    exit( 1 );
}

if ( ! IARF_Network_Media_SVG_Helper::detect_resvg_binary() ) {
    $profile = IARF_Network_Media_SVG_Helper::build_profile( $upload_path, 'card', [ 'width' => 1200 ], $temp_dir, 'test SVG' );
    if ( is_wp_error( $profile ) || ( $profile['mime_type'] ?? '' ) !== 'image/svg+xml' || empty( $profile['vector_fallback'] ) || ! is_file( $profile['path'] ?? '' ) ) {
        fwrite( STDERR, "SVG vector derivative fallback was not created.\n" );
        exit( 1 );
    }
    @unlink( $profile['path'] );
}
@unlink( $upload_path );
@unlink( $uniform_png );
@unlink( $varied_png );
@rmdir( $temp_dir );

echo "Media SVG helper test passed.\n";
