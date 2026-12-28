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
require $plugin_root . '/inc/services/class-media-image-normaliser.php';
require $plugin_root . '/inc/services/class-network-media-image-helper.php';

function svg_policy_fail( string $message ): void {
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
    exit( 1 );
}

function svg_policy_assert( bool $condition, string $message ): void {
    if ( ! $condition ) svg_policy_fail( $message );
}

/** Parse a serialised SVG and return its document, failing the test if it is not well formed. */
function svg_policy_document( string $svg, string $context ): DOMDocument {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors( true );
    $loaded = $document->loadXML( $svg, LIBXML_NONET );
    libxml_clear_errors();
    libxml_use_internal_errors( $previous );
    svg_policy_assert( $loaded, $context . ': the accepted SVG is not well formed' );
    return $document;
}

/**
 * Nothing in an accepted document may load a resource, run code or hide a
 * reference: no active elements, no event handlers, no href or src other than
 * an internal fragment or an embedded raster, and no url() outside #id.
 */
function svg_policy_assert_static( string $svg, string $context ): void {
    $document = svg_policy_document( $svg, $context );
    $forbidden = [ 'script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener', 'animate', 'animatecolor', 'animatemotion', 'animatetransform', 'set' ];
    foreach ( $document->getElementsByTagName( '*' ) as $element ) {
        $name = strtolower( (string) $element->localName );
        svg_policy_assert( ! in_array( $name, $forbidden, true ), $context . ': active element ' . $name . ' survived' );
        foreach ( $element->attributes as $attribute ) {
            $attribute_name = strtolower( (string) $attribute->nodeName );
            $value = trim( (string) $attribute->nodeValue );
            svg_policy_assert( 0 !== strpos( $attribute_name, 'on' ), $context . ': event handler ' . $attribute_name . ' survived' );
            if ( false !== strpos( $attribute_name, 'href' ) || 'src' === $attribute_name ) {
                $safe = (bool) preg_match( '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/', $value )
                    || (bool) preg_match( '#^data:image/(?:png|gif|jpe?g|webp);base64,#i', $value );
                svg_policy_assert( $safe, $context . ': reference ' . $attribute_name . '="' . $value . '" survived' );
            }
            if ( preg_match_all( '/url\s*\(\s*([^\)]*)\)/i', $value, $urls ) ) {
                foreach ( $urls[1] as $url ) {
                    $url = trim( trim( $url ), "\"'" );
                    svg_policy_assert( 0 === strpos( $url, '#' ), $context . ': url() reference ' . $url . ' survived' );
                }
            }
        }
    }
    svg_policy_assert( false === stripos( $svg, 'javascript:' ) && false === stripos( $svg, '@import' ), $context . ': active CSS survived' );
}

function svg_policy_result( string $svg ): array {
    $result = IARF_Network_Media_SVG_Helper::sanitize_string( $svg );
    if ( is_wp_error( $result ) ) return [ 'error' => $result->get_error_code() ];
    return [ 'svg' => (string) $result['svg'] ];
}

/** A hostile input must be refused, or accepted only in a form that passes the static checks. */
function svg_policy_assert_refused_or_static( string $svg, string $context ): array {
    $result = svg_policy_result( $svg );
    if ( isset( $result['svg'] ) ) svg_policy_assert_static( $result['svg'], $context );
    return $result;
}

$corpus = [
    'static_diagram' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 600" width="800" height="600"><defs><marker id="arrow"><path d="M0 0L10 5L0 10z"/></marker><linearGradient id="g"><stop offset="0" stop-color="#fff"/><stop offset="1" stop-color="#246FBD"/></linearGradient></defs><rect width="800" height="600" fill="url(#g)"/><path d="M50 50L750 550" stroke="#246FBD" marker-end="url(#arrow)"/><text x="60" y="90" font-family="Arial, sans-serif">Safe diagram</text></svg>',
    'css_root_tokens' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80"><style>svg { --paper: #faf8f2; --ink: #1f1d18; --accent: var(--ink); } .label { fill: var(--accent); }</style><rect width="120" height="80" fill="var(--paper)"/><text class="label" x="8" y="30">Resolved</text><path d="M8 45H112" stroke="var(--missing, #246FBD)"/></svg>',
    'css_style_attribute' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80" style="--brand: #0a7; --line: 2px"><rect width="120" height="80" style="fill: var(--brand)"/><path d="M0 40H120" style="stroke: var(--brand); stroke-width: var(--line)"/></svg>',
    'css_nested_three_levels' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--a:#123456;--b:var(--a);--c:var(--b)}</style><rect width="10" height="10" fill="var(--c)"/></svg>',
    'css_fallback_chain' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="var(--nope, var(--also-nope, #abcdef))"/></svg>',
    'css_font_stack_in_text_style' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 40"><style>:root{--font: "Helvetica Neue", Arial}.t{font-family: var(--font)}</style><text class="t" x="4" y="20">Fonts</text></svg>',
    'css_style_element_cdata' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style><![CDATA[ svg { --ink: #111; } .n { fill: var(--ink); } ]]></style><rect class="n" width="10" height="10"/></svg>',
    'xml_comments_and_title' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><!-- generated by a tool --><title>Plan</title><desc>Layout</desc><rect width="10" height="10" fill="#222"/></svg>',
    'uppercase_var_keyword' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--ink:#333}</style><rect width="10" height="10" fill="VAR(--ink)"/></svg>',
    'uppercase_root_selector' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>SVG{--ink:#333} :ROOT{--x:#444}</style><rect width="10" height="10" fill="var(--ink)"/></svg>',
    'comment_before_declaration' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{ /* palette */ --ink: #111; }</style><rect width="10" height="10" fill="var(--ink)"/></svg>',
    'escape_in_css_value' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x: \22 onload=\22}</style><rect width="10" height="10" fill="var(--x)"/></svg>',
    'breakout_quote_attribute' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x:red" href="/srv/private/a.png}</style><rect width="10" height="10" fill="var(--x)"/></svg>',
    'breakout_onload_attribute' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x:red" onload="alert(1)}</style><rect width="10" height="10" fill="var(--x)"/></svg>',
    'breakout_xlink_href_use' => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10"><style>:root{--x:none" xlink:href="/srv/private/b.png}</style><use fill="var(--x)" width="10" height="10"/></svg>',
    'breakout_text_script' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style><![CDATA[:root{--x:</text><script>alert(1)</script><text>}]]></style><text>var(--x)</text></svg>',
    'breakout_text_image' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style><![CDATA[:root{--x:</text><image href="/srv/private/c.png" width="10" height="10"/><text>}]]></style><text>var(--x)</text></svg>',
    'javascript_value_in_link' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x:javascript:alert(1)}</style><a href="#a"><rect width="10" height="10" fill="var(--x)"/></a></svg>',
    'url_value_in_fill' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x:url(/srv/private/d.svg#p)}</style><rect width="10" height="10" fill="var(--x)"/></svg>',
    'uppercase_keyword_breakout' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x:red" href="/srv/private/e.png}</style><rect width="10" height="10" fill="VAR(--x)"/></svg>',
    'bomb_fanout_five_levels' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--l0:xxxxxxxxxx;--l1:var(--l0) var(--l0) var(--l0) var(--l0) var(--l0) var(--l0) var(--l0) var(--l0) var(--l0) var(--l0);--l2:var(--l1) var(--l1) var(--l1) var(--l1) var(--l1) var(--l1) var(--l1) var(--l1) var(--l1) var(--l1);--l3:var(--l2) var(--l2) var(--l2) var(--l2) var(--l2) var(--l2) var(--l2) var(--l2) var(--l2) var(--l2);--l4:var(--l3) var(--l3) var(--l3) var(--l3) var(--l3) var(--l3) var(--l3) var(--l3) var(--l3) var(--l3);--l5:var(--l4) var(--l4) var(--l4) var(--l4) var(--l4) var(--l4) var(--l4) var(--l4) var(--l4) var(--l4)}</style><rect width="10" height="10" fill="var(--l5)"/></svg>',
    'bomb_doubling_chain' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--d0:0123456789abcdef0123456789abcdef;--d1:var(--d0) var(--d0);--d2:var(--d1) var(--d1);--d3:var(--d2) var(--d2);--d4:var(--d3) var(--d3);--d5:var(--d4) var(--d4);--d6:var(--d5) var(--d5);--d7:var(--d6) var(--d6);--d8:var(--d7) var(--d7);--d9:var(--d8) var(--d8);--d10:var(--d9) var(--d9);--d11:var(--d10) var(--d10);--d12:var(--d11) var(--d11);--d13:var(--d12) var(--d12);--d14:var(--d13) var(--d13);--d15:var(--d14) var(--d14);--d16:var(--d15) var(--d15)}</style><rect width="10" height="10" fill="var(--d16)"/></svg>',
    'bomb_many_references' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--c:#aabbcc}</style>' . str_repeat( '<rect width="1" height="1" fill="var(--c)"/>', 10050 ) . '</svg>',
];

$expected = [
    'static_diagram' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 600" width="800" height="600">
  <defs>
    <marker id="arrow">
      <path d="M0 0L10 5L0 10z"></path>
    </marker>
    <linearGradient id="g">
      <stop offset="0" stop-color="#fff"></stop>
      <stop offset="1" stop-color="#246FBD"></stop>
    </linearGradient>
  </defs>
  <rect width="800" height="600" fill="url(#g)"></rect>
  <path d="M50 50L750 550" stroke="#246FBD" marker-end="url(#arrow)"></path>
  <text x="60" y="90" font-family="Arial, sans-serif">Safe diagram</text>
</svg>
SVG_EXPECTED,
    'css_root_tokens' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80">
  <style>svg {    } .label { fill: #1f1d18; }</style>
  <rect width="120" height="80" fill="#faf8f2"></rect>
  <text class="label" x="8" y="30">Resolved</text>
  <path d="M8 45H112" stroke="#246FBD"></path>
</svg>
SVG_EXPECTED,
    'css_nested_three_levels' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <style>:root{}</style>
  <rect width="10" height="10" fill="#123456"></rect>
</svg>
SVG_EXPECTED,
    'css_fallback_chain' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <rect width="10" height="10" fill="#abcdef"></rect>
</svg>
SVG_EXPECTED,
    'css_font_stack_in_text_style' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 40">
  <style>:root{}.t{font-family: "Helvetica Neue", Arial}</style>
  <text class="t" x="4" y="20">Fonts</text>
</svg>
SVG_EXPECTED,
    'css_style_element_cdata' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <style>svg {  } .n { fill: #111; }</style>
  <rect class="n" width="10" height="10"></rect>
</svg>
SVG_EXPECTED,
    'xml_comments_and_title' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <title>Plan</title>
  <desc>Layout</desc>
  <rect width="10" height="10" fill="#222"></rect>
</svg>
SVG_EXPECTED,
    'uppercase_var_keyword' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <style>:root{}</style>
  <rect width="10" height="10" fill="#333"></rect>
</svg>
SVG_EXPECTED,
    'uppercase_root_selector' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <style>SVG{} :ROOT{}</style>
  <rect width="10" height="10" fill="#333"></rect>
</svg>
SVG_EXPECTED,
    'comment_before_declaration' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">
  <style>:root{ /* palette */  }</style>
  <rect width="10" height="10" fill="#111"></rect>
</svg>
SVG_EXPECTED,
    'css_style_attribute' => <<<'SVG_EXPECTED'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80">
  <rect width="120" height="80" style="fill: #0a7"></rect>
  <path d="M0 40H120" style="stroke: #0a7; stroke-width: 2px"></path>
</svg>
SVG_EXPECTED,
];

/* Ordinary diagrams keep their exact output, and applying the policy again leaves it unchanged. */
foreach ( [ 'static_diagram', 'css_root_tokens', 'css_nested_three_levels', 'css_fallback_chain', 'css_font_stack_in_text_style', 'css_style_element_cdata', 'xml_comments_and_title', 'uppercase_var_keyword', 'uppercase_root_selector', 'comment_before_declaration' ] as $name ) {
    $svg_result = svg_policy_result( $corpus[ $name ] );
    svg_policy_assert( isset( $svg_result['svg'] ) && $svg_result['svg'] === $expected[ $name ], 'an ordinary diagram changed: ' . $name );
    $again = IARF_Network_Media_SVG_Helper::apply_static_policy( $svg_result['svg'] );
    svg_policy_assert( ! is_wp_error( $again ) && $again['svg'] === $svg_result['svg'], 'stored output is not stable under the policy: ' . $name );
}

/* A style attribute on the root and on children resolves without losing content. */
$style_attribute = svg_policy_result( $corpus['css_style_attribute'] );
svg_policy_assert( isset( $style_attribute['svg'] ) && $style_attribute['svg'] === $expected['css_style_attribute'], 'root style attribute declarations removed the diagram body' );

/* Custom property values are text in the parsed tree: a quote cannot add an attribute. */
$breakout = svg_policy_result( $corpus['breakout_quote_attribute'] );
svg_policy_assert( isset( $breakout['svg'] ), 'a quote inside a custom property value is refused outright; it should stay text' );
$breakout_document = svg_policy_document( $breakout['svg'], 'quote breakout' );
svg_policy_assert( ! $breakout_document->getElementsByTagName( 'rect' )->item( 0 )->hasAttribute( 'href' ), 'a custom property value added an href attribute' );
svg_policy_assert_static( $breakout['svg'], 'quote breakout' );

foreach ( [ 'breakout_onload_attribute', 'breakout_xlink_href_use', 'breakout_text_script', 'breakout_text_image', 'javascript_value_in_link', 'url_value_in_fill', 'uppercase_keyword_breakout', 'escape_in_css_value' ] as $name ) {
    $outcome = svg_policy_assert_refused_or_static( $corpus[ $name ], $name );
    if ( isset( $outcome['svg'] ) ) {
        $document = svg_policy_document( $outcome['svg'], $name );
        foreach ( $document->getElementsByTagName( '*' ) as $element ) {
            svg_policy_assert( ! $element->hasAttribute( 'href' ) && ! $element->hasAttribute( 'xlink:href' ), $name . ': an href attribute survived' );
        }
    }
}

/* Stored SVGs written before this change are re-checked by the same policy. */
$stored = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="red" href="/srv/private/a.png"/><rect width="2" height="2" onload="alert(1)"/></svg>';
$rechecked = IARF_Network_Media_SVG_Helper::apply_static_policy( $stored );
svg_policy_assert( ! is_wp_error( $rechecked ), 'a stored SVG could not be re-checked' );
svg_policy_assert_static( $rechecked['svg'], 'stored re-check' );

/* Nested custom properties are bounded in size, number of references and depth. */
$fanout = svg_policy_result( $corpus['bomb_fanout_five_levels'] );
svg_policy_assert( ( $fanout['error'] ?? '' ) === 'svg_custom_property_too_large', 'a five-level fan-out was not refused as too large' );
$doubling = svg_policy_result( $corpus['bomb_doubling_chain'] );
svg_policy_assert( ( $doubling['error'] ?? '' ) === 'svg_custom_property_too_large', 'a doubling chain was not refused as too large' );
$many = svg_policy_result( $corpus['bomb_many_references'] );
// Many rectangles reach the node limit before the substitution limit, so either bound refuses the document.
svg_policy_assert( in_array( $many['error'] ?? '', [ 'svg_custom_property_too_large', 'svg_too_complex' ], true ), 'repeated references were not refused by a limit' );

$declarations = [ '--c0:#123456' ];
for ( $level = 1; $level <= 20; $level++ ) $declarations[] = '--c' . $level . ':var(--c' . ( $level - 1 ) . ')';
$deep = svg_policy_result( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{' . implode( ';', $declarations ) . '}</style><rect width="10" height="10" fill="var(--c20)"/></svg>' );
svg_policy_assert( ( $deep['error'] ?? '' ) === 'svg_custom_property_depth', 'a twenty-level chain was not refused by the depth limit' );

$wide = str_repeat( 'var(--c)', 10001 );
// Text content, not an attribute: an attribute over its length limit is removed before resolution.
$wide_result = svg_policy_result( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--c:0}</style><text>' . $wide . '</text></svg>' );
svg_policy_assert( ( $wide_result['error'] ?? '' ) === 'svg_custom_property_too_large', 'more than the substitution limit was accepted' );

/* Resolution fails closed on an unknown name and on a cycle. */
svg_policy_assert( ( svg_policy_result( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="var(--missing)"/></svg>' )['error'] ?? '' ) === 'svg_unresolved_custom_property', 'an undefined variable was not refused' );
svg_policy_assert( ( svg_policy_result( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>svg{--a:var(--b);--b:var(--a);}</style><rect width="10" height="10" fill="var(--a)"/></svg>' )['error'] ?? '' ) === 'svg_custom_property_cycle', 'a cycle was not refused' );

/* Declarations outside the global scope are still refused. */
svg_policy_assert( ( svg_policy_result( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>.node{--ink:#111}.node{fill:var(--ink)}</style><rect class="node" width="10" height="10"/></svg>' )['error'] ?? '' ) === 'svg_scoped_custom_property', 'a scoped declaration was not refused' );

/* Escapes and comments inside CSS values stay text and never reach a reference. */
foreach ( [
    '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10"><style>:root{--x: \\22 xlink:href=\\22/srv/private/f.png}</style><use fill="var(--x)" width="10" height="10"/></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x: red /* ; */ }</style><rect width="10" height="10" fill="var(--x)"/></svg>',
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>:root{--x:url(/srv/private/g.svg#p)}.a{fill:var(--x)}</style><rect class="a" width="10" height="10"/></svg>',
] as $index => $svg ) {
    svg_policy_assert_refused_or_static( $svg, 'escape or comment case ' . $index );
}

/* The rasterizer reads a policed copy alone in an empty directory, and nothing else is left behind. */
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iarf-svg-policy-' . bin2hex( random_bytes( 6 ) );
svg_policy_assert( mkdir( $work, 0700 ), 'the test directory could not be created' );

$write_png = static function( string $path ): void {
    $chunk = static function( string $type, string $data ): string {
        return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
    };
    $raw = '';
    for ( $y = 0; $y < 64; $y++ ) {
        $raw .= "\x00";
        for ( $x = 0; $x < 64; $x++ ) {
            $value = ( ( $x + $y ) % 2 ) ? 255 : 0;
            $raw .= chr( $value ) . chr( $value ) . chr( $value );
        }
    }
    file_put_contents( $path, "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', 64, 64, 8, 2, 0, 0, 0 ) ) . $chunk( 'IDAT', gzcompress( $raw, 9 ) ) . $chunk( 'IEND', '' ) );
};
$png = $work . DIRECTORY_SEPARATOR . 'fixture.png';
$write_png( $png );

$stub = $work . DIRECTORY_SEPARATOR . 'resvg-stub.sh';
file_put_contents( $stub, <<<'SH'
#!/bin/sh
if [ "$1" = "--version" ]; then echo "resvg 0.44.0"; exit 0; fi
last=""
input=""
for argument in "$@"; do input="$last"; last="$argument"; done
if [ -n "$IARF_TEST_RESVG_RECORD" ]; then
    cp "$input" "$IARF_TEST_RESVG_RECORD/input.svg"
    ls -A "$(dirname "$input")" > "$IARF_TEST_RESVG_RECORD/entries.txt"
fi
if [ -n "$IARF_TEST_RESVG_FAIL" ]; then echo "simulated renderer failure" >&2; exit 1; fi
cp "$IARF_TEST_RESVG_PNG" "$last"
exit 0

SH );
chmod( $stub, 0755 );
putenv( 'IARF_TEST_RESVG_PNG=' . $png );
putenv( 'IARF_TEST_RESVG_RECORD=' . $work );
define( 'IARF_RESVG_PATH', $stub );

$hostile_source = $work . DIRECTORY_SEPARATOR . 'stored-legacy.svg';
file_put_contents( $hostile_source, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="red" href="/srv/private/a.png"/><rect width="10" height="10" fill="#0a7"/></svg>' );
$derivatives = $work . DIRECTORY_SEPARATOR . 'derivatives';
svg_policy_assert( mkdir( $derivatives, 0700 ), 'the derivative directory could not be created' );

$profile = IARF_Network_Media_SVG_Helper::build_profile( $hostile_source, 'card', [ 'width' => 64 ], $derivatives, 'test SVG' );
svg_policy_assert( ! is_wp_error( $profile ), 'a stored SVG with a legacy reference could not be built into a profile' );
$record = (string) file_get_contents( $work . DIRECTORY_SEPARATOR . 'input.svg' );
svg_policy_assert( '' !== $record, 'the renderer did not read a copy of the source' );
svg_policy_assert_static( $record, 'renderer input' );
svg_policy_assert( false === strpos( $record, '/srv/private' ), 'the renderer read the legacy reference' );
$entries = trim( (string) file_get_contents( $work . DIRECTORY_SEPARATOR . 'entries.txt' ) );
svg_policy_assert( "source.svg" === $entries, 'the renderer did not run in a directory holding only its copy: ' . $entries );
$leftovers = array_values( array_filter( scandir( $derivatives ) ?: [], static fn( $entry ) => '.' !== $entry && '..' !== $entry && false !== strpos( $entry, 'svg-render-' ) ) );
svg_policy_assert( [] === $leftovers, 'the render directory was not removed' );

svg_policy_assert( 'resvg' === ( $profile['renderer'] ?? '' ), 'the rasterized profile was not built from the renderer output' );

putenv( 'IARF_TEST_RESVG_FAIL=1' );
$failed_source = $work . DIRECTORY_SEPARATOR . 'stored-failed.svg';
file_put_contents( $failed_source, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10" fill="red" href="/srv/private/b.png"/></svg>' );
$failed_derivatives = $work . DIRECTORY_SEPARATOR . 'failed';
svg_policy_assert( mkdir( $failed_derivatives, 0700 ), 'the failure directory could not be created' );
$fallback = IARF_Network_Media_SVG_Helper::build_profile( $failed_source, 'card', [ 'width' => 64 ], $failed_derivatives, 'test SVG' );
svg_policy_assert( ! is_wp_error( $fallback ) && ! empty( $fallback['vector_fallback'] ), 'a failed renderer did not fall back to the vector profile' );
$fallback_svg = (string) file_get_contents( $fallback['path'] );
svg_policy_assert( false === strpos( $fallback_svg, '/srv/private' ), 'the vector fallback carries the legacy reference' );
svg_policy_assert_static( $fallback_svg, 'vector fallback' );

foreach ( glob( $work . DIRECTORY_SEPARATOR . '*' ) ?: [] as $path ) {
    if ( is_dir( $path ) ) {
        foreach ( glob( $path . DIRECTORY_SEPARATOR . '*' ) ?: [] as $entry ) @unlink( $entry );
        foreach ( glob( $path . DIRECTORY_SEPARATOR . '.*' ) ?: [] as $entry ) if ( ! in_array( basename( $entry ), [ '.', '..' ], true ) ) @unlink( $entry );
        @rmdir( $path );
    } else {
        @unlink( $path );
    }
}
@rmdir( $work );

echo "Media SVG custom property policy test passed.\n";
