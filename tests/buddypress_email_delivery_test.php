<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';

final class WP_Error {
    private $code;
    private $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

final class WP_User {
    public $ID;
    public function __construct( $id ) { $this->ID = (int) $id; }
}

interface BP_Email_Delivery {
    public function bp_email( BP_Email $email );
}

abstract class BP_Email_Participant {
    private $address;
    private $name;

    public function set_address( $address ) { $this->address = $address; }
    public function set_name( $name ) { $this->name = $name; }
    public function get_address() { return $this->address; }
    public function get_name() { return $this->name; }
}

final class BP_Email_Sender extends BP_Email_Participant {}

final class BP_Email_Recipient extends BP_Email_Participant {
    private $user;

    public function __construct( $address, $user = null, $name = '' ) {
        $this->set_address( $address );
        $this->set_name( $name );
        $this->user = $user;
    }

    public function get_user( $transform = 'raw' ) { unset( $transform ); return $this->user; }
}

final class BP_Email {
    public $calls = [];
    public $type;
    public $to = [];
    public $cc = [];
    public $bcc = [];
    public $headers = [];
    public $reply_to;
    public $subject = 'Resolved subject';
    public $template = '<html><body>Rendered HTML</body></html>';
    public $plain_text = "Rendered plain text\nPreferences: https://example.test/preferences";
    public $content_type = 'html';

    public function __construct( $type = 'custom-notice' ) { $this->type = $type; }
    public function get( $property, $transform = 'raw' ) {
        $this->calls[] = [ 'get', $property, $transform ];
        if ( 'type' === $property ) return $this->type;
        if ( 'template' === $property && 'add-content' === $transform ) return $this->template;
        return null;
    }
    public function get_subject( $transform = 'raw' ) {
        $this->calls[] = [ 'get_subject', $transform ];
        return $this->subject;
    }
    public function get_content_plaintext( $transform = 'raw' ) {
        $this->calls[] = [ 'get_content_plaintext', $transform ];
        return $this->plain_text;
    }
    public function get_content_type() { return $this->content_type; }
    public function get_reply_to() { return $this->reply_to; }
    public function get_to() { return $this->to; }
    public function get_cc() { return $this->cc; }
    public function get_bcc() { return $this->bcc; }
    public function get_headers( $transform = 'raw' ) {
        $this->calls[] = [ 'get_headers', $transform ];
        if ( 'raw' !== $transform ) throw new TypeError( 'The BuddyPress header getter expects the raw transform.' );
        return $this->headers;
    }
}

$GLOBALS['bp_mail_filters'] = [];
$GLOBALS['bp_mail_actions'] = [];
$GLOBALS['bp_recorded_mail'] = [];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __return_false() { return false; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function email_exists( $email ) { return false; }
function get_user_meta( $user_id, $key = '', $single = false ) { return $single ? '' : []; }
function is_email( $value ) { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function get_option( $key, $default = false ) { unset( $key ); return $default; }
function get_bloginfo( $show = '' ) { unset( $show ); return 'IARF Test Network'; }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function wp_specialchars_decode( $value, $flags = ENT_QUOTES ) { return html_entity_decode( (string) $value, $flags, 'UTF-8' ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['bp_mail_filters'][ $tag ][ $priority ][] = [ $callback, (int) $accepted_args ];
}
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['bp_mail_actions'][ $tag ][ $priority ][] = [ $callback, (int) $accepted_args ];
}
function remove_action( $tag, $callback, $priority = 10 ) {
    foreach ( $GLOBALS['bp_mail_actions'][ $tag ][ $priority ] ?? [] as $index => $entry ) {
        if ( $entry[0] === $callback ) unset( $GLOBALS['bp_mail_actions'][ $tag ][ $priority ][ $index ] );
    }
}
function apply_filters( $tag, $value, ...$args ) {
    foreach ( $GLOBALS['bp_mail_filters'][ $tag ] ?? [] as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            $call_args = array_slice( array_merge( [ $value ], $args ), 0, $entry[1] );
            $value = call_user_func_array( $entry[0], $call_args );
        }
    }
    return $value;
}
function do_kernel_action( $tag, ...$args ) {
    foreach ( $GLOBALS['bp_mail_actions'][ $tag ] ?? [] as $callbacks ) {
        foreach ( $callbacks as $entry ) call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
    }
}

final class IARF_Email_Media_Service {
    public static $begins = 0;
    public static $prepares = 0;
    public static $ends = 0;
    public static function begin_transport() { self::$begins++; return true; }
    public static function prepare_for_transport( IARF_Outbound_Email $email ) {
        self::$prepares++;
        return $email->html() . '<!-- media prepared -->';
    }
    public static function end_transport() { self::$ends++; }
}

function wp_mail( $to, $subject, $body, $headers = [], $attachments = [] ) {
    $mailer = new class {
        public $AltBody = '';
    };
    do_kernel_action( 'phpmailer_init', $mailer );

    $content_type = apply_filters( 'wp_mail_content_type', 'text/plain' );
    foreach ( (array) $headers as $header ) {
        if ( 0 === stripos( (string) $header, 'Content-Type:' ) ) {
            $content_type = trim( substr( (string) $header, strlen( 'Content-Type:' ) ) );
        }
    }
    $GLOBALS['bp_recorded_mail'][] = [
        'to' => $to,
        'subject' => $subject,
        'body' => $body,
        'headers' => $headers,
        'attachments' => $attachments,
        'altbody' => $mailer->AltBody,
        'content_type' => $content_type,
    ];
    return true;
}

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/';
foreach ( [
    'class-email-stream-registry.php',
    'class-email-identity.php',
    'class-email-identity-resolver.php',
    'class-outbound-email.php',
    'class-email-transport-result.php',
    'interface-email-transport.php',
    'class-email-delivery-service.php',
    'class-wp-mail-transport.php',
    'class-buddypress-email-delivery.php',
] as $file ) require_once $base . $file;

final class BuddyPress_Email_Recording_Transport implements IARF_Email_Transport {
    public $emails = [];
    public $results = [];
    public function key() { return 'buddypress-test'; }
    public function capabilities() { return []; }
    public function send( IARF_Outbound_Email $email ) {
        $this->emails[] = $email;
        return array_shift( $this->results ) ?? IARF_Email_Transport_Result::accepted();
    }
}

function buddypress_email_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "BuddyPress email delivery test failed: {$message}\n" );
        exit( 1 );
    }
}

$loader = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications.php' );
buddypress_email_assert( false !== strpos( $loader, "require_once \$email_kernel_path . 'class-buddypress-email-delivery.php';" ), 'notifications loader must include the adapter after the email kernel' );
buddypress_email_assert( false !== strpos( $loader, 'IARF_BuddyPress_Email_Delivery::register();' ), 'notifications loader must register the adapter' );
$adapter_source = file_get_contents( $base . 'class-buddypress-email-delivery.php' );
buddypress_email_assert( false !== $adapter_source && false === strpos( $adapter_source, 'wp_mail(' ), 'adapter must route through the central delivery service' );

IARF_BuddyPress_Email_Delivery::register();
IARF_BuddyPress_Email_Delivery::register();
buddypress_email_assert( count( $GLOBALS['bp_mail_filters']['bp_email_use_wp_mail'][100] ?? [] ) === 1, 'registration must install the wp_mail fallback override once' );
buddypress_email_assert( count( $GLOBALS['bp_mail_filters']['bp_send_email_delivery_class'][100] ?? [] ) === 1, 'registration must install the delivery class filter once' );
buddypress_email_assert( count( $GLOBALS['bp_mail_filters']['bp_email_validate'][100] ?? [] ) === 1, 'registration must install the validation filter once' );
buddypress_email_assert( false === apply_filters( 'bp_email_use_wp_mail', true ), 'BuddyPress fallback must be disabled' );
buddypress_email_assert( IARF_BuddyPress_Email_Delivery::class === apply_filters( 'bp_send_email_delivery_class', 'Other_Delivery' ), 'Network delivery class must be selected' );
buddypress_email_assert( empty( $GLOBALS['bp_mail_filters']['wp_mail_content_type'] ), 'adapter must not install a global content-type filter' );

foreach ( [
    'settings-verify-email-change' => 'security',
    'core-user-new-account' => 'account',
    'members-membership-request' => 'account',
    'members-membership-request-notify-admin' => 'account',
    'bp-members-invitation' => 'account',
    'bp-members-invitation-reminder' => 'account',
    'messages-unread' => 'conversation',
    'other-notification' => 'activity',
] as $type => $stream ) {
    buddypress_email_assert( $stream === IARF_BuddyPress_Email_Delivery::stream_for_type( $type ), 'stream mapping must be fixed for ' . $type );
}

$prior_error = new WP_Error( 'upstream_validation', 'Existing BuddyPress validation failure.' );
buddypress_email_assert( $prior_error === IARF_BuddyPress_Email_Delivery::validation( $prior_error, new BP_Email() ), 'existing WP_Error validation must be preserved by identity' );
$suppressed = [
    'activity-at-message',
    'activity-comment',
    'activity-comment-author',
    'groups-activity-new-update',
    'groups-at-message',
    'messages-unread',
];
foreach ( $suppressed as $type ) {
    $error = IARF_BuddyPress_Email_Delivery::validation( true, new BP_Email( $type ) );
    buddypress_email_assert( is_wp_error( $error ) && 'iarf_native_email_replaced' === $error->get_error_code(), 'the exact replacement type must be suppressed: ' . $type );
}
foreach ( [ 'activity-new', 'activity-comment-author-extra', 'messages-new-message', 'groups-activity-update' ] as $type ) {
    buddypress_email_assert( true === IARF_BuddyPress_Email_Delivery::validation( true, new BP_Email( $type ) ), 'neighboring email type must remain untouched: ' . $type );
}

$transport = new BuddyPress_Email_Recording_Transport();
IARF_Email_Delivery_Service::reset_for_tests();
IARF_Email_Delivery_Service::instance()->set_transport( $transport );
$email = new BP_Email( 'custom-notice' );
$email->to = [ new BP_Email_Recipient( 'Alice@example.test', new WP_User( 21 ) ), new BP_Email_Recipient( 'bob@example.test' ) ];
$email->cc = [ new BP_Email_Recipient( 'alice@EXAMPLE.test' ) ];
$email->bcc = [ new BP_Email_Recipient( 'carol@example.test' ), new BP_Email_Recipient( 'BOB@example.test' ) ];
$email->reply_to = new BP_Email_Sender();
$email->reply_to->set_address( 'reply@example.test' );
$email->reply_to->set_name( 'Custom Reply' );
$email->headers = [
    'X-Custom-Notice' => 'preserved',
    'From' => 'attacker@example.test',
    'To' => 'bypass@example.test',
    'Cc' => 'bypass@example.test',
    'Bcc' => 'bypass@example.test',
    'Reply-To' => 'attacker@example.test',
    'Content-Type' => 'text/plain',
    'MIME-Version' => '1.0',
];
buddypress_email_assert( true === ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $email ), 'valid multi-recipient mail must be accepted' );
buddypress_email_assert( 3 === count( $transport->emails ), 'to/cc/bcc recipients must fan out once per case-insensitive address' );
buddypress_email_assert( [ 'Alice@example.test', 'bob@example.test', 'carol@example.test' ] === array_map( static function( $item ) { return $item->to(); }, $transport->emails ), 'fanout order must preserve first occurrence across to/cc/bcc' );
buddypress_email_assert( 21 === $transport->emails[0]->recipient_user_id() && 0 === $transport->emails[1]->recipient_user_id(), 'recipient WP_User identity must be retained when available' );
buddypress_email_assert( 'security' === IARF_BuddyPress_Email_Delivery::stream_for_type( 'settings-verify-email-change' ), 'account security change remains on the security stream' );
$first = $transport->emails[0];
buddypress_email_assert( 'Resolved subject' === $first->subject(), 'resolved BuddyPress subject must be preserved' );
buddypress_email_assert( '<html><body>Rendered HTML</body></html>' === $first->html(), 'rendered BuddyPress HTML template must be preserved' );
buddypress_email_assert( strpos( $first->plain_text(), 'Preferences:' ) !== false, 'resolved BuddyPress plaintext must be retained' );
buddypress_email_assert( 'Custom Reply <reply@example.test>' === $first->reply_to(), 'explicit BuddyPress Reply-To must preserve its typed name and address' );
buddypress_email_assert( [ 'buddypress_email_type' => 'custom-notice' ] === $first->metadata(), 'metadata must contain only the bounded BuddyPress type' );
$first_headers = implode( "\n", $first->headers() );
buddypress_email_assert( false !== strpos( $first_headers, 'X-Custom-Notice: preserved' ), 'valid custom headers must be preserved' );
buddypress_email_assert( false === strpos( $first_headers, 'attacker@example.test' ) && false === strpos( $first_headers, 'bypass@example.test' ), 'typed identity and recipient headers must not pass through as custom headers' );
buddypress_email_assert( 1 === substr_count( strtolower( $first_headers ), 'content-type:' ) && false !== strpos( $first_headers, 'text/html; charset=UTF-8' ), 'adapter must set exactly one explicit HTML MIME header' );
buddypress_email_assert( in_array( [ 'get_subject', 'replace-tokens' ], $email->calls, true ) && in_array( [ 'get', 'template', 'add-content' ], $email->calls, true ) && in_array( [ 'get_content_plaintext', 'replace-tokens' ], $email->calls, true ), 'BuddyPress token and template rendering APIs must be used unchanged' );
buddypress_email_assert( in_array( [ 'get_headers', 'raw' ], $email->calls, true ), 'custom headers must use BuddyPress raw header access' );

$skipped_transport = new BuddyPress_Email_Recording_Transport();
$skipped_transport->results = [ IARF_Email_Transport_Result::skipped( 'suppressed' ) ];
IARF_Email_Delivery_Service::reset_for_tests();
IARF_Email_Delivery_Service::instance()->set_transport( $skipped_transport );
$skipped_email = new BP_Email( 'optional-notice' );
$skipped_email->to = [ new BP_Email_Recipient( 'skip@example.test' ) ];
buddypress_email_assert( true === ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $skipped_email ), 'terminal Network suppression must count as success' );

$invalid_recipient_transport = new BuddyPress_Email_Recording_Transport();
IARF_Email_Delivery_Service::reset_for_tests();
IARF_Email_Delivery_Service::instance()->set_transport( $invalid_recipient_transport );
$invalid_recipient_email = new BP_Email();
$invalid_recipient_email->to = [ new BP_Email_Recipient( 'first@example.test' ), new BP_Email_Recipient( "bad@example.test\r\nBcc: attacker@example.test" ) ];
$invalid_recipient_result = ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $invalid_recipient_email );
buddypress_email_assert( is_wp_error( $invalid_recipient_result ) && [] === $invalid_recipient_transport->emails, 'invalid recipients must fail before any central delivery' );
$empty_email = new BP_Email();
buddypress_email_assert( is_wp_error( ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $empty_email ) ), 'missing recipients must return WP_Error' );

$invalid_header_transport = new BuddyPress_Email_Recording_Transport();
IARF_Email_Delivery_Service::reset_for_tests();
IARF_Email_Delivery_Service::instance()->set_transport( $invalid_header_transport );
$invalid_header_email = new BP_Email();
$invalid_header_email->to = [ new BP_Email_Recipient( 'safe@example.test' ) ];
$invalid_header_email->headers = [ 'Bad Header Name' => 'value' ];
$invalid_header_result = ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $invalid_header_email );
buddypress_email_assert( is_wp_error( $invalid_header_result ) && [] === $invalid_header_transport->emails, 'invalid header names must be rejected by the central envelope policy before transport' );
$injected_header_email = new BP_Email();
$injected_header_email->to = [ new BP_Email_Recipient( 'safe@example.test' ) ];
$injected_header_email->headers = [ 'X-Test' => "ok\r\nBcc: attacker@example.test" ];
$injected_header_result = ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $injected_header_email );
buddypress_email_assert( is_wp_error( $injected_header_result ) && [] === $invalid_header_transport->emails, 'header CR/LF injection must be rejected before transport' );

$failure_transport = new BuddyPress_Email_Recording_Transport();
$failure_transport->results = [
    IARF_Email_Transport_Result::failed( 'transport_rejected', 'private transport detail' ),
    IARF_Email_Transport_Result::accepted(),
];
IARF_Email_Delivery_Service::reset_for_tests();
IARF_Email_Delivery_Service::instance()->set_transport( $failure_transport );
$failure_email = new BP_Email();
$failure_email->to = [ new BP_Email_Recipient( 'first-failure@example.test' ), new BP_Email_Recipient( 'second-success@example.test' ) ];
$mail_count_before_failure = count( $GLOBALS['bp_recorded_mail'] );
$failure = ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $failure_email );
buddypress_email_assert( is_wp_error( $failure ) && 'iarf_buddypress_email_delivery_failed' === $failure->get_error_code(), 'any central transport failure must become a bounded WP_Error' );
buddypress_email_assert( false === strpos( $failure->get_error_message(), 'private transport detail' ), 'private transport details must not leak to BuddyPress callers' );
buddypress_email_assert( 2 === count( $failure_transport->emails ), 'fanout must aggregate all recipient results without retrying' );
buddypress_email_assert( $mail_count_before_failure === count( $GLOBALS['bp_recorded_mail'] ), 'failed central delivery must not fall back to native wp_mail' );

$real_transport = new IARF_Wp_Mail_Transport();
$html_envelope = new IARF_Outbound_Email( [
    'stream' => 'activity',
    'to' => 'html@example.test',
    'subject' => 'HTML integration',
    'html' => '<p>HTML message</p>',
    'plain_text' => 'HTML fallback text',
    'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
    'identity' => new IARF_Email_Identity( 'notifications', 'IARF Test', 'notifications@example.test' ),
] );
$html_result = $real_transport->send( $html_envelope );
$html_message = end( $GLOBALS['bp_recorded_mail'] );
buddypress_email_assert( $html_result instanceof IARF_Email_Transport_Result && $html_result->is_success(), 'existing HTML transport path must accept mail' );
buddypress_email_assert( '<p>HTML message</p><!-- media prepared -->' === $html_message['body'] && 1 === IARF_Email_Media_Service::$begins && 1 === IARF_Email_Media_Service::$prepares && 1 === IARF_Email_Media_Service::$ends, 'HTML media preparation must remain active and close its transport scope' );
buddypress_email_assert( 'HTML fallback text' === $html_message['altbody'], 'HTML delivery must retain its temporary plaintext alternative' );
buddypress_email_assert( empty( $GLOBALS['bp_mail_actions']['phpmailer_init'][25] ) && empty( $GLOBALS['bp_mail_actions']['wp_mail_failed'][10] ), 'HTML transport hooks must be removed after send' );

$plain_envelope = new IARF_Outbound_Email( [
    'stream' => 'conversation',
    'to' => 'plain@example.test',
    'subject' => 'Plain integration',
    'html' => 'prepared text without preferences',
    'plain_text' => "Prepared text\nPreferences: https://example.test/network/settings/notifications",
    'headers' => [ 'Content-Type: text/plain; charset=UTF-8' ],
    'identity' => new IARF_Email_Identity( 'notifications', 'IARF Test', 'notifications@example.test' ),
] );
$media_counts_before_plain = [ IARF_Email_Media_Service::$begins, IARF_Email_Media_Service::$prepares, IARF_Email_Media_Service::$ends ];
$plain_result = $real_transport->send( $plain_envelope );
$plain_message = end( $GLOBALS['bp_recorded_mail'] );
buddypress_email_assert( $plain_result instanceof IARF_Email_Transport_Result && $plain_result->is_success(), 'plaintext transport path must accept mail' );
buddypress_email_assert( $plain_envelope->plain_text() === $plain_message['body'] && false !== strpos( $plain_message['body'], 'Preferences:' ) && false === strpos( $plain_message['body'], '<' ), 'explicit text/plain must submit the prepared plaintext body with its preference link' );
buddypress_email_assert( $media_counts_before_plain === [ IARF_Email_Media_Service::$begins, IARF_Email_Media_Service::$prepares, IARF_Email_Media_Service::$ends ], 'plaintext transport must skip HTML media preparation' );
buddypress_email_assert( $plain_envelope->plain_text() === $plain_message['altbody'], 'temporary AltBody hook must use the prepared plaintext' );
buddypress_email_assert( empty( $GLOBALS['bp_mail_actions']['phpmailer_init'][25] ) && empty( $GLOBALS['bp_mail_actions']['wp_mail_failed'][10] ), 'plaintext transport hooks must be removed after send' );

wp_mail( 'ordinary@example.test', 'Ordinary mail', 'ordinary plain message' );
$ordinary_message = end( $GLOBALS['bp_recorded_mail'] );
buddypress_email_assert( 'text/plain' === $ordinary_message['content_type'], 'later ordinary WordPress mail must retain the default plaintext type' );
buddypress_email_assert( empty( $GLOBALS['bp_mail_filters']['wp_mail_content_type'] ), 'no temporary or global content-type filter may remain' );

$comma_transport = new BuddyPress_Email_Recording_Transport();
IARF_Email_Delivery_Service::instance()->set_transport( $comma_transport );
$comma_reply = new BP_Email( 'custom-notice' );
$comma_reply->to = [ new BP_Email_Recipient( 'comma@example.test' ) ];
$comma_reply->reply_to = new BP_Email_Sender();
$comma_reply->reply_to->set_address( 'reply@example.test' );
$comma_reply->reply_to->set_name( 'Custom, Reply' );
buddypress_email_assert( true === ( new IARF_BuddyPress_Email_Delivery() )->bp_email( $comma_reply ), 'a BuddyPress reply name with a comma must be accepted' );
buddypress_email_assert( isset( $comma_transport->emails[0] ) && 'Custom Reply <reply@example.test>' === $comma_transport->emails[0]->reply_to(), 'a comma in a BuddyPress reply name must not split the Reply-To name' );

echo "BuddyPress email delivery test passed.\n";
