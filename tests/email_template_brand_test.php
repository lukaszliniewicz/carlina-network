<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
function get_bloginfo( string $field = '' ): string { return 'language' === $field ? 'en' : 'Generic Site'; }
function get_option( $key, $default = false ) { return 'admin_email' === $key ? 'support@example.test' : $default; }
function is_email( $value ): bool { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function get_theme_mod( string $key ) { return 0; }
function wp_parse_args( array $args, array $defaults ): array { return array_merge( $defaults, $args ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ): string { return (string) $value; }
function esc_attr( $value ): string { return esc_html( $value ); }
function wp_kses_post( $value ): string { return (string) $value; }
function wp_specialchars_decode( $value, int $flags = ENT_QUOTES ): string { return html_entity_decode( (string) $value, $flags, 'UTF-8' ); }

final class IARF_Email_Brand {
    public static function accent_colour(): string {
        return '#246FBD';
    }

    public static function effective(): array {
        return [
            'organisation_name' => 'Configured Organisation',
            'legal_name' => 'Configured Legal Entity',
            'postal_address' => "1 Example Street\nExample City",
            'logo_url' => 'https://example.test/logo.png',
            'support_email' => 'help@example.test',
            'preference_center_url' => 'https://example.test/preferences',
        ];
    }
}

function assert_email_brand( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Email template brand test failed: {$message}\n" );
        exit( 1 );
    }
}

$source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php' );
assert_email_brand( false === strpos( $source, "alt='IARF'" ), 'template must not hardcode the old logo alt text' );
assert_email_brand( false === strpos( $source, ">IARF</span>" ), 'template must not hardcode the old text logo' );
assert_email_brand( false === strpos( $source, 'noreply@example.org' ), 'template must not hardcode the old sender address' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
$html = iarf_get_email_template( [ 'title' => 'Test', 'content' => '<p>Body</p>' ] );
assert_email_brand( false !== strpos( $html, 'Configured Organisation' ), 'configured organisation must appear in the template' );
assert_email_brand( false !== strpos( $html, 'https://example.test/logo.png' ), 'configured logo must be used' );
assert_email_brand( false !== strpos( $html, '1 Example Street' ), 'configured postal address must be rendered' );

echo "Email template brand test passed.\n";
