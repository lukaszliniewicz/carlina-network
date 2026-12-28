<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$single_id_hooks = [];
$single_id_mime = null;

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	global $single_id_hooks;
	$single_id_hooks[ $tag ][ $priority ][] = $callback;
}
function remove_action( $tag, $callback, $priority = 10 ) {
	global $single_id_hooks;
	foreach ( $single_id_hooks[ $tag ][ $priority ] ?? [] as $index => $registered ) {
		if ( $registered === $callback ) unset( $single_id_hooks[ $tag ][ $priority ][ $index ] );
	}
}
function do_action( $tag, ...$args ) {
	global $single_id_hooks;
	foreach ( $single_id_hooks[ $tag ] ?? [] as $callbacks ) {
		foreach ( $callbacks as $callback ) call_user_func_array( $callback, $args );
	}
}
function get_bloginfo( $show = '' ) { return 'Example Network'; }
function get_option( $key, $default = false ) { return $GLOBALS['single_id_options'][ $key ] ?? $default; }
$GLOBALS['single_id_options'] = [];
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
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

// Mirrors iarf_notification_current_message_id_header() in delivery.php.
function iarf_notification_current_message_id_header() {
	$context = $GLOBALS['iarf_notification_delivery_context'] ?? null;
	if ( ! is_array( $context ) || 'email' !== ( $context['channel'] ?? '' ) ) return '';
	$identity = implode( ':', [
		$context['source_type'] ?? '',
		(int) ( $context['source_id'] ?? 0 ),
		(int) ( $context['recipient_id'] ?? 0 ),
		'email',
	] );
	return 'Message-ID: <notification-' . hash( 'sha256', $identity ) . '@example.test>';
}

$php_mailer = dirname( __DIR__, 2 ) . '/ref/wordpress/wp-includes/PHPMailer/';
if ( file_exists( $php_mailer . 'PHPMailer.php' ) ) {
	require_once $php_mailer . 'Exception.php';
	require_once $php_mailer . 'PHPMailer.php';
}

// Stand-in for CI checkouts that do not include the WordPress reference tree.
if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) {
	class Single_Id_Test_Phpmailer {
		public $MessageID = '';
		public $AltBody = '';
		public $CharSet = 'UTF-8';
		public $ContentType = 'text/plain';
		public $Subject = '';
		public $Body = '';
		private $custom_headers = [];
		public function isMail() {}
		public function isHTML( $value ) {}
		public function setFrom( $address, $name = '', $auto = true ) {}
		public function addAddress( $address, $name = '' ) {}
		public function clearAllRecipients() {}
		public function clearAttachments() {}
		public function clearCustomHeaders() { $this->custom_headers = []; }
		public function clearReplyTos() {}
		public function addCustomHeader( $header ) { $this->custom_headers[] = $header; }
		public function preSend() {
			$id = '' !== $this->MessageID && preg_match( '/\A<[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+>\z/', $this->MessageID )
				? $this->MessageID
				: '<generated-' . bin2hex( random_bytes( 8 ) ) . '@example.test>';
			$this->mime = implode( "\r\n", array_merge( $this->custom_headers, [ 'Message-ID: ' . $id ] ) ) . "\r\n\r\n" . $this->Body;
			return true;
		}
		public function getSentMIMEMessage() { return $this->mime; }
	}
	class_alias( 'Single_Id_Test_Phpmailer', 'PHPMailer\\PHPMailer\\PHPMailer' );
}

function wp_mail( $to, $subject, $body, $headers = [], $attachments = [] ) {
	global $phpmailer, $single_id_mime;
	$mailer = 'PHPMailer\\PHPMailer\\PHPMailer';
	if ( ! ( $phpmailer instanceof $mailer ) ) $phpmailer = new $mailer( true );
	$phpmailer->clearAllRecipients();
	$phpmailer->clearAttachments();
	$phpmailer->clearCustomHeaders();
	$phpmailer->clearReplyTos();
	$phpmailer->Body = '';
	$phpmailer->AltBody = '';
	$phpmailer->Subject = $subject;
	$phpmailer->Body = $body;
	$phpmailer->setFrom( 'sender@example.test', 'Example Network', false );
	$phpmailer->addAddress( is_array( $to ) ? reset( $to ) : $to );
	foreach ( (array) $headers as $header ) {
		if ( str_contains( (string) $header, ':' ) ) $phpmailer->addCustomHeader( $header );
	}
	do_action( 'phpmailer_init', $phpmailer );
	$phpmailer->preSend();
	$single_id_mime = $phpmailer->getSentMIMEMessage();
	return true;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity-resolver.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-settings-store.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-settings-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-transport-result.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/interface-email-transport.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-wp-mail-transport.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-delivery-service.php';

function single_id_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Single Message-ID test failed: {$message}\n" );
		fwrite( STDERR, $GLOBALS['single_id_mime'] ?? '' );
		exit( 1 );
	}
}

$service = IARF_Email_Delivery_Service::instance();
$service->set_transport( new IARF_Wp_Mail_Transport() );
$identity = new IARF_Email_Identity( 'activity', 'Example Network', 'noreply@example.test', 'reply@example.test' );
$headers = [
	'In-Reply-To: <parent@example.test>',
	'References: <root@example.test> <parent@example.test>',
];
$email = new IARF_Outbound_Email( [
	'stream' => 'activity',
	'to' => 'person@example.test',
	'subject' => 'One identifier',
	'html' => '<p>Hello</p>',
	'headers' => $headers,
	'identity' => $identity,
] );

$GLOBALS['iarf_notification_delivery_context'] = [
	'channel' => 'email',
	'source_type' => 'activity',
	'source_id' => 12,
	'recipient_id' => 37,
];
$expected_first = str_replace( 'Message-ID: ', '', iarf_notification_current_message_id_header() );

$service->send( $email );
single_id_assert( 1 === preg_match_all( '/^Message-ID:/mi', $GLOBALS['single_id_mime'] ), 'first delivery must carry exactly one Message-ID header' );
single_id_assert( 1 === substr_count( $GLOBALS['single_id_mime'], $expected_first ), 'the delivered Message-ID must be the ledger identifier' );
single_id_assert( str_contains( $GLOBALS['single_id_mime'], 'In-Reply-To: <parent@example.test>' ), 'In-Reply-To must survive' );
single_id_assert( str_contains( $GLOBALS['single_id_mime'], 'References: <root@example.test> <parent@example.test>' ), 'References must survive' );

$service->send( $email );
single_id_assert( 1 === preg_match_all( '/^Message-ID:/mi', $GLOBALS['single_id_mime'] ), 'a retry must carry exactly one Message-ID header' );
single_id_assert( 1 === substr_count( $GLOBALS['single_id_mime'], $expected_first ), 'a retry must reuse the ledger identifier' );

$GLOBALS['iarf_notification_delivery_context'] = [
	'channel' => 'email',
	'source_type' => 'digest',
	'source_id' => 99,
	'recipient_id' => 37,
];
$expected_second = str_replace( 'Message-ID: ', '', iarf_notification_current_message_id_header() );
single_id_assert( $expected_first !== $expected_second, 'distinct deliveries must have distinct ledger identifiers' );
$service->send( $email );
single_id_assert( 1 === preg_match_all( '/^Message-ID:/mi', $GLOBALS['single_id_mime'] ), 'the next message must carry exactly one Message-ID header' );
single_id_assert( 1 === substr_count( $GLOBALS['single_id_mime'], $expected_second ), 'the next message must use its own ledger identifier, not the previous one' );

unset( $GLOBALS['iarf_notification_delivery_context'] );
$service->send( $email );
single_id_assert( 1 === preg_match_all( '/^Message-ID:/mi', $GLOBALS['single_id_mime'] ), 'a non-ledger message must still carry one Message-ID header' );
single_id_assert( ! str_contains( $GLOBALS['single_id_mime'], $expected_second ), 'a non-ledger message must not reuse the previous Message-ID' );

echo "notification email carries exactly one deterministic Message-ID\n";
