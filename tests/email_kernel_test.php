<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_kernel_options'] = [];
$GLOBALS['iarf_kernel_hooks'] = [];
$GLOBALS['iarf_kernel_mail'] = null;

function get_bloginfo( $show = '' ) { return 'Example Network'; }
function get_option( $key, $default = false ) { return $GLOBALS['iarf_kernel_options'][ $key ] ?? $default; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['iarf_kernel_hooks'][ $tag ][ $priority ][] = $callback; }
function remove_action( $tag, $callback, $priority = 10 ) {
    foreach ( $GLOBALS['iarf_kernel_hooks'][ $tag ][ $priority ] ?? [] as $index => $registered ) {
        if ( $registered === $callback ) unset( $GLOBALS['iarf_kernel_hooks'][ $tag ][ $priority ][ $index ] );
    }
}
function do_kernel_action( $tag, ...$args ) {
    foreach ( $GLOBALS['iarf_kernel_hooks'][ $tag ] ?? [] as $callbacks ) {
        foreach ( $callbacks as $callback ) call_user_func_array( $callback, $args );
    }
}
function wp_mail( $to, $subject, $body, $headers = [], $attachments = [] ) {
    $mailer = new class {
        public $AltBody = '';
        public function addEmbeddedImage() {}
    };
    do_kernel_action( 'phpmailer_init', $mailer );
    $GLOBALS['iarf_kernel_mail'] = [
        'to' => $to,
        'subject' => $subject,
        'body' => $body,
        'headers' => $headers,
        'attachments' => $attachments,
        'altbody' => $mailer->AltBody,
    ];
    return true;
}
function wp_parse_args( $args, $defaults = [] ) { return array_merge( $defaults, is_array( $args ) ? $args : [] ); }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function apply_filters( $tag, $value ) { return $value; }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function wp_kses_post( $value ) { return (string) $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return (string) $value; }
function wp_specialchars_decode( $value, $flags = ENT_QUOTES ) { return html_entity_decode( (string) $value, $flags, 'UTF-8' ); }
function get_theme_mod( $key ) { return 0; }
function __( $value, $domain = '' ) { return $value; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity-resolver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-settings-store.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-settings-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-email-media-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-transport-result.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/interface-email-transport.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-wp-mail-transport.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-delivery-service.php';

function assert_email_kernel( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Email kernel test failed: {$message}\n" );
        exit( 1 );
    }
}

$expected_keys = [ 'account', 'security', 'conversation', 'activity', 'library_share', 'coursework', 'reminder', 'scheduling_poll', 'digest', 'calendar_subscription', 'newsletter', 'operational_roster' ];
assert_email_kernel( IARF_Email_Stream_Registry::keys() === $expected_keys, 'registry keys must be stable and complete' );
assert_email_kernel( IARF_Email_Stream_Registry::get( 'digest' )['one_click'] === true, 'digest must require one-click policy' );
assert_email_kernel( IARF_Email_Stream_Registry::get( 'scheduling_poll' )['one_click'] === true, 'scheduling poll summaries must require one-click policy' );
assert_email_kernel( IARF_Email_Stream_Registry::get( 'coursework' ) === [ 'key' => 'coursework', 'identity' => 'notifications', 'optional' => true, 'reply_mode' => 'fixed', 'one_click' => true ], 'coursework is an optional notifications stream with one-click policy' );
assert_email_kernel( IARF_Email_Stream_Registry::get( 'scheduling_poll' )['identity'] === 'updates', 'scheduling poll summaries must use the updates identity' );
assert_email_kernel( IARF_Email_Stream_Registry::get( 'conversation' )['reply_mode'] === 'capability', 'conversation must preserve capability replies' );
$kernel_defaults = IARF_Email_Settings_Service::default_settings();
assert_email_kernel( $kernel_defaults['streams']['newsletter']['enabled'] === false, 'newsletter is disabled by default until consent/campaign integration exists' );

$identity = IARF_Email_Identity_Resolver::resolve( 'activity' );
assert_email_kernel( $identity instanceof IARF_Email_Identity, 'default identity must resolve' );
assert_email_kernel( $identity->from_name() === 'Example Network', 'default From name must use site name' );
assert_email_kernel( $identity->from_address() === 'wordpress@example.test', 'generic default From address must derive from the site host' );
assert_email_kernel( false === IARF_Email_Identity_Resolver::resolve( 'unknown-stream' ), 'unknown stream keys must be rejected' );
$invalid = IARF_Email_Identity::validate( 'activity', [ 'from_name' => "Bad\nName", 'from_address' => 'alerts@example.test', 'unknown' => 'x' ] );
assert_email_kernel( isset( $invalid['from_name'], $invalid['unknown'] ), 'identity validation must reject line breaks and unknown fields' );
$disallowed = IARF_Email_Identity::validate( 'activity', [ 'from_name' => 'Example', 'from_address' => 'alerts@example.test' ], [ 'allowed_domains' => [ 'example.org' ] ] );
assert_email_kernel( isset( $disallowed['from_address'] ), 'identity validation must enforce configured domain allowlists' );
$list_identity = IARF_Email_Identity::from_array( 'updates', [
    'from_name' => 'Example',
    'from_address' => 'updates@example.org',
    'fixed_reply_to' => 'support@example.org',
    'list_id' => '<digest.example.org>',
], [ 'allowed_domains' => [ 'example.org' ] ] );
assert_email_kernel( $list_identity instanceof IARF_Email_Identity && $list_identity->list_id() === 'digest.example.org', 'RFC 2919 List-ID must use a canonical domain-style identifier' );
$bad_list_identity = IARF_Email_Identity::validate( 'updates', [
    'from_name' => 'Example',
    'from_address' => 'updates@example.org',
    'list_id' => 'digest.example.test',
], [ 'allowed_domains' => [ 'example.org' ] ] );
assert_email_kernel( isset( $bad_list_identity['list_id'] ), 'List-ID namespace must respect the configured domain allowlist' );

$envelope = new IARF_Outbound_Email( [
    'stream' => 'conversation',
    'to' => 'person@example.test',
    'subject' => 'A <message>',
    'html' => '<p>Hello <strong>there</strong>.</p><p>Reply below.</p>',
    'reply_to' => 'member3@example.org',
] );
assert_email_kernel( strpos( $envelope->plain_text(), 'Hello there.' ) !== false && strpos( $envelope->plain_text(), "\n" ) !== false, 'plain text fallback must be readable' );
$invalid_envelope = new IARF_Outbound_Email( [ 'to' => 'person@example.test', 'subject' => 'Invalid', 'html' => '<p>Body</p>', 'headers' => [ "X-Test: ok\r\nBcc: attacker@example.test" ] ] );
assert_email_kernel( ! $invalid_envelope->is_valid(), 'envelope must reject CR/LF header injection' );
$invalid_subject = new IARF_Outbound_Email( [ 'to' => 'person@example.test', 'subject' => "Bad\r\nBcc: attacker@example.test", 'html' => '<p>Body</p>' ] );
assert_email_kernel( ! $invalid_subject->is_valid(), 'envelope must reject CR/LF subject injection' );
$invalid_recipient = new IARF_Outbound_Email( [ 'to' => "person@example.test\r\nBcc: attacker@example.test", 'subject' => 'Invalid', 'html' => '<p>Body</p>' ] );
assert_email_kernel( ! $invalid_recipient->has_valid_recipients(), 'envelope must reject recipient header injection' );
$result = IARF_Email_Transport_Result::accepted( [ 'test' => true ] );
assert_email_kernel( $result->is_success() && $result->to_array()['metadata']['test'] === true, 'transport result must normalize acceptance' );

IARF_Email_Delivery_Service::reset_for_tests();
$service = IARF_Email_Delivery_Service::instance();
$service->set_transport( new IARF_Wp_Mail_Transport() );
assert_email_kernel( $service->send( $envelope ) === true, 'WordPress transport must accept a valid message' );
assert_email_kernel( count( $GLOBALS['iarf_kernel_hooks']['phpmailer_init'][20] ?? [] ) === 0, 'CID embedding hook must be removed after delivery' );
assert_email_kernel( count( $GLOBALS['iarf_kernel_hooks']['phpmailer_init'][25] ?? [] ) === 0, 'AltBody hook must be removed after delivery' );
assert_email_kernel( count( $GLOBALS['iarf_kernel_hooks']['wp_mail_failed'][10] ?? [] ) === 0, 'failure hook must be removed after delivery' );
assert_email_kernel( $GLOBALS['iarf_kernel_mail']['altbody'] === "Hello there.\nReply below.", 'AltBody must contain the readable fallback' );
$reply_headers = implode( "\n", $GLOBALS['iarf_kernel_mail']['headers'] );
assert_email_kernel( substr_count( strtolower( $reply_headers ), 'reply-to:' ) === 1 && strpos( $reply_headers, 'member3@example.org' ) !== false, 'explicit capability Reply-To must be preserved' );
assert_email_kernel( false !== strpos( $reply_headers, 'Reply-To: Example Network <member3@example.org>' ), 'Reply-To display names must be passed to WordPress without pre-quoting' );
assert_email_kernel( false === strpos( $reply_headers, 'Reply-To: "Example Network" <member3@example.org>' ), 'Reply-To headers must not contain literal quote delimiters' );

$production_identity = new IARF_Email_Identity( 'account', 'IARF', 'member4@example.org', 'member5@example.org' );
$production_headers_email = new IARF_Outbound_Email( [
    'stream' => 'account',
    'to' => 'person@example.test',
    'subject' => 'Parser-facing identity headers',
    'html' => '<p>Body</p>',
    'identity' => $production_identity,
] );
assert_email_kernel( $service->send( $production_headers_email ) === true, 'identity header regression message must be accepted' );
$production_headers = implode( "\n", $GLOBALS['iarf_kernel_mail']['headers'] );
assert_email_kernel( false !== strpos( $production_headers, 'From: IARF <member4@example.org>' ), 'From display name must reach WordPress without pre-quoting' );
assert_email_kernel( false !== strpos( $production_headers, 'Reply-To: IARF <member5@example.org>' ), 'fixed Reply-To display name must reach WordPress without pre-quoting' );
assert_email_kernel( false === strpos( $production_headers, 'From: "IARF" <member4@example.org>' ), 'From header must not contain literal quote delimiters' );

$comma_identity = new IARF_Email_Identity( 'account', 'IARF, Lisbon office', 'member4@example.org', 'member5@example.org' );
$comma_reply_email = new IARF_Outbound_Email( [
    'stream' => 'account',
    'to' => 'person@example.test',
    'subject' => 'Reply name with a comma',
    'html' => '<p>Body</p>',
    'identity' => $comma_identity,
] );
assert_email_kernel( $service->send( $comma_reply_email ) === true, 'a sender name with a comma must be accepted' );
$comma_headers = implode( "\n", $GLOBALS['iarf_kernel_mail']['headers'] );
assert_email_kernel( false !== strpos( $comma_headers, 'Reply-To: IARF Lisbon office <member5@example.org>' ), 'a comma in the sender name must not split the Reply-To display name' );
$typed_comma_email = new IARF_Outbound_Email( [
    'stream' => 'conversation',
    'to' => 'person@example.test',
    'subject' => 'Typed reply name with a comma',
    'html' => '<p>Body</p>',
    'reply_to' => 'Congress, Team <member6@example.org>',
] );
assert_email_kernel( $service->send( $typed_comma_email ) === true, 'a typed Reply-To name with a comma must be accepted' );
assert_email_kernel( false !== strpos( implode( "\n", $GLOBALS['iarf_kernel_mail']['headers'] ), 'Reply-To: Congress Team <member6@example.org>' ), 'a comma in a typed Reply-To name must not split it' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
assert_email_kernel( iarf_send_notification_email( [
    'stream' => 'conversation',
    'to' => 'person@example.test',
    'subject' => 'Legacy helper compatibility',
    'content' => '<p>Legacy call remains supported.</p>',
    'reply_to' => 'member7@example.org',
    'show_author_header' => false,
] ) === true, 'named legacy helper must remain callable through the central service' );
assert_email_kernel( strpos( implode( "\n", $GLOBALS['iarf_kernel_mail']['headers'] ), 'member7@example.org' ) !== false, 'legacy helper must preserve explicit Reply-To' );

$service_result = $service->deliver( $invalid_recipient );
assert_email_kernel( $service_result->is_failure() && $service_result->code() === 'invalid_recipient', 'delivery must reject an invalid recipient before transport submission' );

$forged_headers = new IARF_Outbound_Email( [
    'stream' => 'activity',
    'to' => 'person@example.test',
    'subject' => 'Identity policy',
    'html' => '<p>Body</p>',
    'headers' => [
        'From: attacker@example.test',
        'Reply-To: attacker@example.test',
        'List-ID: <attacker.example.test>',
        'Message-ID: <attacker@example.test>',
    ],
] );
assert_email_kernel( $service->send( $forged_headers ) === true, 'reserved caller headers must be replaced by kernel policy' );
$policy_headers = implode( "\n", $GLOBALS['iarf_kernel_mail']['headers'] );
assert_email_kernel( false === strpos( $policy_headers, 'attacker@example.test' ), 'caller identity headers must not reach the transport' );
assert_email_kernel( 1 === substr_count( strtolower( $policy_headers ), 'from:' ), 'kernel must emit exactly one resolved From header' );

$extra_recipient = new IARF_Outbound_Email( [
    'stream' => 'activity',
    'to' => 'person@example.test',
    'subject' => 'Recipient policy',
    'html' => '<p>Body</p>',
    'headers' => [ 'Bcc: attacker@example.test' ],
] );
$extra_recipient_result = $service->deliver( $extra_recipient );
assert_email_kernel( $extra_recipient_result->is_failure() && 'recipient_header_unsupported' === $extra_recipient_result->code(), 'Cc/Bcc headers must not bypass recipient suppression policy' );

$linked = new IARF_Outbound_Email( [
    'stream' => 'activity',
    'to' => 'person@example.test',
    'subject' => 'Links',
    'html' => '<p>Read <a href="https://example.test/items/42?x=1&amp;y=2">the new item</a>, then <a href="https://example.test/home">https://example.test/home</a>.</p><p><a href="mailto:office@example.test">office@example.test</a> or <a name="top">the top</a>.</p><p><a href="#">Back</a> and <a href="https://example.test/bold"><strong>bold label</strong></a>.</p>',
] );
assert_email_kernel( strpos( $linked->plain_text(), 'the new item (https://example.test/items/42?x=1&y=2)' ) !== false, 'plain text must keep the address of a labelled link, with its query decoded' );
assert_email_kernel( strpos( $linked->plain_text(), 'then https://example.test/home.' ) !== false && false === strpos( $linked->plain_text(), '(https://example.test/home)' ), 'a link whose label is its own address must not repeat it' );
assert_email_kernel( strpos( $linked->plain_text(), 'office@example.test or the top.' ) !== false, 'mailto links and anchor-only links keep their readable text' );
assert_email_kernel( strpos( $linked->plain_text(), 'bold label (https://example.test/bold)' ) !== false, 'a link label with inline markup keeps its address' );
assert_email_kernel( strpos( $linked->plain_text(), 'Back and bold' ) !== false, 'an in-page link keeps its label without an address' );

echo "Email kernel test passed.\n";
