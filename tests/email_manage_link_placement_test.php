<?php
/** The preference link of an optional mail sits in the body once, and is not added where the footer already has it. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function __( $text, $domain = '' ) { return $text; }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-subscription-service.php';

function manage_link_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$service = ( new ReflectionClass( IARF_Email_Subscription_Service::class ) )->newInstanceWithoutConstructor();
$append = new ReflectionMethod( IARF_Email_Subscription_Service::class, 'append_html_link' );
$append->setAccessible( true );
$uri = 'https://iarf.test/network/members/me/settings/notifications';

$document = "<!doctype html><html><body><table><tr><td>The card</td></tr></table>\n</body></html>";
$with_link = (string) $append->invoke( $service, $document, $uri, 'Manage email preferences', 'manage' );
manage_link_check( str_ends_with( $with_link, '</html>' ), 'the document still ends with its closing html tag' );
manage_link_check( 1 === substr_count( $with_link, 'class="iarf-email-manage"' ), 'the preference link appears once' );
manage_link_check( strpos( $with_link, 'iarf-email-manage' ) < strpos( $with_link, '</body>' ), 'the preference link sits inside the body, under the card' );

$footer = "<!doctype html><html><body><p><a href=\"{$uri}\">Preferences</a></p></body></html>";
manage_link_check( $footer === (string) $append->invoke( $service, $footer, $uri, 'Manage email preferences', 'manage' ), 'no second preference link where the footer already has the address' );

echo "Email manage link placement tests passed.\n";
