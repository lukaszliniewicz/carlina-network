<?php
/** The unsubscribe page names the kind of mail it stops, offers the button only for a link that can still be used, and is written for the recipient. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function home_url( $path = '/' ) { return 'https://iarf.test' . $path; }
function rest_url( $path = '' ) { return 'https://iarf.test/wp-json/' . $path; }
function get_bloginfo( $show = '' ) { return 'IARF Network'; }
function get_locale() { return 'en_GB'; }

final class IARF_Mail_Locale {
    public static $calls = array();
    public static function in_locale( int $user_id, callable $callback ) {
        self::$calls[] = $user_id;
        return $callback();
    }
}

/** Token states as the token store reports them: a live link for a digest, a used link and an expired one. */
final class IARF_Email_Subscription_Service {
    public static function instance() { return new self(); }
    public function token_status( $raw ) {
        if ( str_repeat( 'a', 64 ) === $raw ) {
            return array( 'status' => 'valid', 'record' => array( 'user_id' => 7, 'scope' => 'stream:digest', 'stream' => 'digest' ) );
        }
        if ( str_repeat( 'b', 64 ) === $raw ) return array( 'status' => 'replay' );
        if ( str_repeat( 'd', 64 ) === $raw ) {
            return array( 'status' => 'valid', 'record' => array( 'user_id' => 7, 'scope' => 'stream:coursework', 'stream' => 'coursework' ) );
        }
        return array( 'status' => 'expired' );
    }
}

final class Stub_Request {
    private $method;
    private $token;
    public function __construct( string $method, string $token ) {
        $this->method = $method;
        $this->token = $token;
    }
    public function get_route() { return '/iarf/v1/email/unsubscribe'; }
    public function get_method() { return $this->method; }
    public function get_header( $name ) { return 'text/html,application/xhtml+xml'; }
    public function get_param( $name ) { return $this->token; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-unsubscribe-controller.php';

function unsubscribe_page_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function browser_page( string $method, string $token, $result = null ): string {
    ob_start();
    IARF_Email_Unsubscribe_Controller::serve_browser_response( false, $result, new Stub_Request( $method, $token ) );
    return (string) ob_get_clean();
}

$live = str_repeat( 'a', 64 );
$used = str_repeat( 'b', 64 );
$expired = str_repeat( 'c', 64 );
$coursework_live = str_repeat( 'd', 64 );

$valid = browser_page( 'GET', $live );
unsubscribe_page_check( str_contains( $valid, '<h1>Stop the summary email</h1>' ), 'a live link names the kind of mail it stops' );
unsubscribe_page_check( str_contains( $valid, '<form method="post"' ) && str_contains( $valid, '<button type="submit">Unsubscribe</button>' ), 'a live link keeps the button' );
unsubscribe_page_check( str_contains( $valid, '<html lang="en-GB">' ), 'the page declares the language it is written in' );
unsubscribe_page_check( str_contains( $valid, '<style>' ), 'the page carries its own readable styling' );
unsubscribe_page_check( array( 7 ) === IARF_Mail_Locale::$calls, 'the page is written in the language of the recipient named by the link' );
$coursework_page = browser_page( 'GET', $coursework_live );
unsubscribe_page_check( str_contains( $coursework_page, '<h1>Stop the coursework email</h1>' ), 'a live coursework link names the coursework email' );

$replay = browser_page( 'GET', $used );
unsubscribe_page_check( str_contains( $replay, '<h1>This link has already been used</h1>' ), 'a used link says so' );
unsubscribe_page_check( ! str_contains( $replay, '<form' ), 'a used link offers no button' );
unsubscribe_page_check( str_contains( $replay, 'https://iarf.test/network/members/me/settings/notifications' ), 'a used link points to the preference centre' );

$gone = browser_page( 'GET', $expired );
unsubscribe_page_check( str_contains( $gone, '<h1>This link has expired</h1>' ) && ! str_contains( $gone, '<form' ), 'an expired link says so, without a button' );

$done = browser_page( 'POST', $live, array( 'success' => true ) );
unsubscribe_page_check( str_contains( $done, '<h1>Email preferences updated</h1>' ) && ! str_contains( $done, '<form' ), 'a completed unsubscribe says so' );

echo "Email unsubscribe page tests passed.\n";
