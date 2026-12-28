<?php

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['ssr_partner_enabled'] = true;
function get_option( $name, $default = false ) {
    if ( 'iarf_lms_partner_learning_enabled' === $name ) return $GLOBALS['ssr_partner_enabled'] ? '1' : '0';
    if ( 'iarf_lms_partner_learning_collection_id' === $name ) return 10;
    return $default;
}
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }

function add_filter( $hook, $callback, $priority = 10 ) { return true; }
function add_action( $hook, $callback, $priority = 10 ) { return true; }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html_e( string $text, string $domain = '' ): void { echo htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_url( $url ): string { return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : ''; }
function home_url( string $path = '/' ): string { return 'https://network.test' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function untrailingslashit( string $value ): string { return rtrim( $value, '/' ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/' ) . '/'; }
function wp_strip_all_tags( string $value, bool $remove_breaks = false ): string { return strip_tags( $value ); }
function wp_html_excerpt( string $value, int $length, string $more = '' ): string { return strlen( $value ) > $length ? substr( $value, 0, $length ) . $more : $value; }

final class IARF_LMS_Partner_Learning_Service {
    public function projection(): array { throw new RuntimeException('SSR must not fetch hidden partner courses.'); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/seo-handler.php';

$html = iarf_lms_render_public_catalogue_ssr();
if (
    ! str_contains( $html, 'Learn with our partners' )
    || ! str_contains( $html, 'Running Series' )
    || ! str_contains( $html, 'href="https://network.test/library/"' )
    || ! str_contains( $html, 'id="partner-learning-heading"' )
    || str_contains( $html, 'No learning opportunities are available' )
) { fwrite( STDERR, "Partner Learning SSR discovery test failed.\n" ); exit( 1 ); }
$GLOBALS['ssr_partner_enabled'] = false;
$html = iarf_lms_render_public_catalogue_ssr();
if ( str_contains( $html, 'Learn with our partners' ) || ! str_contains( $html, 'No learning opportunities are available' ) ) {
    fwrite( STDERR, "Disabled Partner Learning SSR test failed.\n" ); exit( 1 );
}
echo "LMS Partner Learning lazy SSR tests passed.\n";
