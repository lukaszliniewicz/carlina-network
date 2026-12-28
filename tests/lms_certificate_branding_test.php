<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function home_url( $path = '/' ) { return 'https://iarf.test' . $path; }
function rest_url( $path = '' ) { return 'https://iarf.test/wp-json/' . ltrim( (string) $path, '/' ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return filter_var( (string) $value, FILTER_VALIDATE_URL ) ? (string) $value : ''; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function get_option( $name ) { return 'F j, Y'; }
function mysql2date( $format, $date, $translate = true ) { return 'August 2, 2026'; }
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( $string, $format = 'Y-m-d H:i:s' ) { return (string) $string; }
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string { return $text; }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) { return $value; }
}
function iarf_network_name(): string { return 'Example Network'; }
function iarf_network_short_name(): string { return 'Example'; }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-renderer.php';

function assert_certificate_branding( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Certificate branding test failed: {$message}\n" );
        exit( 1 );
    }
}

$template = IARF_LMS_Certificate_Renderer::default_template();
assert_certificate_branding( strpos( $template['template_html'], '{{issuer_logo}}' ) !== false, 'starter template omits the optional logo block' );
assert_certificate_branding( strpos( $template['template_html'], '{{signature_block}}' ) !== false, 'starter template omits the optional signature block' );
assert_certificate_branding( isset( $template['issuer_snapshot']['logo']['attachment_id'], $template['issuer_snapshot']['signature']['attachment_id'], $template['issuer_snapshot']['signatory_name'] ), 'starter issuer snapshot omits optional branding fields' );

$award = [
    'recipient_name_snapshot' => 'Alex Morgan',
    'course_title_snapshot' => 'Interfaith Leadership',
    'credential_mode' => 'completion',
    'issued_at' => '2026-08-02 12:00:00',
    'public_code' => str_repeat( 'a', 32 ),
    'evidence_snapshot' => [ 'issuer' => $template['issuer_snapshot'] ],
];
$plain = IARF_LMS_Certificate_Renderer::render( $template, $award );
assert_certificate_branding( strpos( $plain, '<img class="certificate-logo"' ) === false, 'empty optional logo rendered a broken image' );
assert_certificate_branding( strpos( $plain, '<div class="certificate-signature">' ) === false, 'empty optional signature rendered blank layout' );
assert_certificate_branding( strpos( $plain, '{{' ) === false, 'starter render left unresolved tokens' );
assert_certificate_branding( str_contains( $plain, 'https://iarf.test/certificate/' . str_repeat( 'a', 32 ) . '/' ) && ! str_contains( $plain, 'wp-json' ), 'the certificate names the page that verifies it' );

$branded_template = $template;
$branded_template['issuer_snapshot']['logo'] = [
    'attachment_id' => 11,
    'url' => 'https://iarf.test/uploads/logo.png',
    'alt' => 'IARF <logo>',
];
$branded_template['issuer_snapshot']['signature'] = [
    'attachment_id' => 12,
    'url' => 'https://iarf.test/uploads/signature.png',
    'alt' => '',
];
$branded_template['issuer_snapshot']['signatory_name'] = 'Dr <Example>';
$award['evidence_snapshot']['issuer'] = $branded_template['issuer_snapshot'];
$branded = IARF_LMS_Certificate_Renderer::render( $branded_template, $award );
assert_certificate_branding( strpos( $branded, 'src="https://iarf.test/uploads/logo.png"' ) !== false, 'logo URL was not rendered' );
assert_certificate_branding( strpos( $branded, 'src="https://iarf.test/uploads/signature.png"' ) !== false, 'signature URL was not rendered' );
assert_certificate_branding( strpos( $branded, 'Dr &lt;Example&gt;' ) !== false, 'signatory name was not safely escaped' );
assert_certificate_branding( strpos( $branded, 'IARF &lt;logo&gt;' ) !== false, 'logo alternative text was not safely escaped' );

// The narrow-screen sizes follow the stored styles, so they win on a phone, and print does not see them.
$narrow = strpos( $branded, '@media screen and (max-width:640px)' );
assert_certificate_branding( false !== $narrow && $narrow > strpos( $branded, '.certificate h1{font-size:48px' ), 'the narrow-screen sizes do not follow the template styles' );

echo "LMS certificate branding test passed.\n";
