<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['iarf_mermaid_shortcodes'] = [];

function add_shortcode( $tag, $callback ) {
    $GLOBALS['iarf_mermaid_shortcodes'][ $tag ] = $callback;
}
function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
    return array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) );
}
function sanitize_textarea_field( $value ) {
    return trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', strip_tags( (string) $value ) ) );
}
function wp_strip_all_tags( $value, $remove_breaks = false ) {
    $value = strip_tags( (string) $value );
    return $remove_breaks ? preg_replace( '/[\r\n\t ]+/', ' ', $value ) : $value;
}
function esc_html( $value ) {
    return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/mermaid-core.php';

function assert_mermaid( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Mermaid editorial contract test failed: {$message}\n" );
        exit( 1 );
    }
}

assert_mermaid(
    isset( $GLOBALS['iarf_mermaid_shortcodes']['iarf_mermaid'] ),
    'namespaced shortcode was not registered'
);
assert_mermaid(
    ! isset( $GLOBALS['iarf_mermaid_shortcodes']['mermaid'] ),
    'generic collision-prone shortcode was registered'
);

$html = iarf_network_mermaid_shortcode(
    [
        'title' => 'Application & "Review"',
        'caption' => 'Editorial context',
        'description' => 'Application moves from submission to decision.',
    ],
    "<p>flowchart LR<br />A[Application] --&gt; B{Review}</p><p>B --&gt; C[Decision]</p>"
);

assert_mermaid( strpos( $html, '<figure class="iarf-mermaid">' ) === 0, 'canonical figure wrapper is missing' );
assert_mermaid( strpos( $html, 'class="iarf-mermaid-source"' ) !== false, 'canonical source element is missing' );
assert_mermaid( strpos( $html, 'class="language-mermaid"' ) !== false, 'Mermaid language marker is missing' );
assert_mermaid( strpos( $html, 'Application &amp; &quot;Review&quot;' ) !== false, 'title was not escaped' );
assert_mermaid( strpos( $html, "flowchart LR\nA[Application] --&gt; B{Review}\n\nB --&gt; C[Decision]" ) !== false, 'WordPress paragraph formatting was not normalized' );
assert_mermaid( strpos( $html, '<script' ) === false && strpos( $html, '<svg' ) === false, 'shortcode persisted executable or generated output' );
assert_mermaid( strpos( $html, 'iarf-mermaid-description' ) !== false, 'accessible description was omitted' );
assert_mermaid( strpos( $html, 'iarf-mermaid-caption' ) !== false, 'caption was omitted' );

$empty = iarf_network_mermaid_shortcode( [], '' );
assert_mermaid( strpos( $empty, 'role="alert"' ) !== false, 'empty source has no readable fallback error' );

$bounded = iarf_network_mermaid_normalize_source( str_repeat( 'A', 51000 ) );
assert_mermaid( strlen( $bounded ) === 50000, 'source length was not bounded' );

echo "Mermaid editorial contract test passed.\n";
