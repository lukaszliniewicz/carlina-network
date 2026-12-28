<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function __( string $text, string $domain = '' ): string { unset( $domain ); return $text; }
function wp_parse_args( array $args, array $defaults ): array { return array_merge( $defaults, $args ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ): string { return (string) $value; }
function esc_attr( $value ): string { return esc_html( $value ); }
function wp_kses_post( $value ): string { return (string) $value; }
function wp_specialchars_decode( $value, int $flags = ENT_QUOTES ): string { return html_entity_decode( (string) $value, $flags, 'UTF-8' ); }
function get_bloginfo( string $field = '' ): string { return 'language' === $field ? 'en' : 'IARF'; }
function get_theme_mod( string $key ) { return 0; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }

final class IARF_Outbound_Email {
    public static array $last = [];

    public function __construct( array $args ) {
        self::$last = $args;
    }
}

final class IARF_Email_Delivery_Service {
    public static function dispatch( IARF_Outbound_Email $email ): bool {
        return true;
    }
}

final class IARF_Email_Media_Service {
    public static string $html = '';

    public static function send( $to, $subject, $html ): bool {
        self::$html = (string) $html;
        return true;
    }
}

function meeting_announcement_email_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting announcement email layout test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

iarf_send_notification_email( [
    'to' => 'member@example.test',
    'subject' => 'Meeting scheduled: Long meeting title (Test)',
    'display_title' => 'Meeting scheduled',
    'header_label' => 'Meeting',
    'preheader' => 'Long meeting title is scheduled.',
    'author_name' => 'Meeting host',
    'content' => '<div id="announcement">Announcement snapshot</div><div id="meeting-card">Meeting detail card</div>',
    'link' => 'https://example.test/meeting',
    'button_text' => 'View Meeting',
    'show_author_header' => false,
    'secondary_button' => [ 'text' => 'Join Meeting', 'link' => 'https://example.test/join' ],
    'cta_placement' => 'bottom',
] );

$meeting_html = IARF_Outbound_Email::$last['html'] ?? '';
$title_at = strpos( $meeting_html, 'Meeting scheduled</h2>' );
$announcement_at = strpos( $meeting_html, 'Announcement snapshot' );
$card_at = strpos( $meeting_html, 'Meeting detail card' );
$cta_at = strpos( $meeting_html, "class='iarf-email-cta-row'" );
meeting_announcement_email_assert(
    false !== $title_at && false !== $announcement_at && false !== $card_at && false !== $cta_at
    && $title_at < $announcement_at && $announcement_at < $card_at && $card_at < $cta_at,
    'meeting CTA must follow the announcement and meeting detail card'
);
meeting_announcement_email_assert(
    false !== strpos( $meeting_html, 'View Meeting' ) && false !== strpos( $meeting_html, 'Join Meeting' ),
    'meeting CTA row must retain its primary and secondary actions'
);
meeting_announcement_email_assert(
    false === strpos( $meeting_html, 'Meeting host</span>' ),
    'meeting email must suppress the generic author-posted header'
);

iarf_send_html_email(
    'member@example.test',
    'General update',
    'Author',
    '<div id="default-content">Default body</div>',
    'https://example.test/post',
    'View Post'
);
$default_html = IARF_Outbound_Email::$last['html'] ?? '';
meeting_announcement_email_assert(
    strpos( $default_html, 'Default body' ) < strpos( $default_html, "class='iarf-email-cta-row'" ),
    'non-meeting emails must keep their CTA row after content'
);

echo "Meeting announcement email layout test passed.\n";
